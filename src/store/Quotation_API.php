<?php
// Quotation_API.php
session_start();
// session 防被 GC 誤刪（同 _config.php 2026-08-21 的做法）：本 API 不載入 _config.php，
// Apache 的 gc_maxlifetime 只有 24 分，編輯報價單閒置/連續輸入超過 24 分鐘時 session 檔會被清掉
// → 儲存時變成「未登入」。每次請求（含 5 分鐘一次的編輯心跳）把 session 檔 mtime 推到現在，只動時間不重寫內容。
(function () {
    $sp = (string)session_save_path();
    if ($sp !== '' && ($pos = strrpos($sp, ';')) !== false) $sp = substr($sp, $pos + 1);
    if ($sp !== '' && session_id() !== '') {
        $sf = rtrim($sp, "\\/") . DIRECTORY_SEPARATOR . 'sess_' . session_id();
        if (is_file($sf)) @touch($sf);
    }
})();
require_once __DIR__ . '/../common/api_guard.php';   // 在職狀態守門（離職/留停者一律 403）
header('Content-Type: application/json');

require_once __DIR__ . '/../common/DBConnection.php';   // 2026-08-24 改 require_once＋__DIR__：api_guard 已先載入過，用 include 會二次宣告 class 直接 500
require_once '../common/quotation_approval.php';
require_once '../common/asdoc_lib.php';
require_once __DIR__ . '/../common/quote_customer_lib.php';   // 整張報價單變更客戶（唯一實作）
require_once __DIR__ . '/../common/quote_kw_rule_lib.php';    // 依規格關鍵字自動建議製程標籤（唯一實作）
require_once __DIR__ . '/../common/gear_spec_lib.php';        // 齒輪規格顯示字串（唯一實作，與主檔/訂單追蹤/出貨單同一份）
require_once __DIR__ . '/../common/gear_save_lib.php';        // 存齒輪時不要洗掉本表單沒管到的欄位（唯一實作）
require_once __DIR__ . '/../common/part_label_lib.php';       // 讀寫料號標籤上的數值（工件總長，唯一實作）

$db  = new DBConnection();
$pdo = $db->getPDO();
$response = ['success' => false, 'message' => 'An unknown error occurred.'];

if (!isset($_SESSION['id'])) {
    $response['message'] = 'User not authenticated.';
    echo json_encode($response);
    exit;
}
$user_id = $_SESSION['id'];

// 相容舊表：quotation_item.sort_order（列印/顯示排序號碼）首次執行自動補欄，
// 並依「舊版列印時的自動排序規則」回填既有資料，讓舊報價單的列印順序維持不變
try { $pdo->query("SELECT sort_order FROM quotation_item LIMIT 1"); }
catch (PDOException $e) {
    try {
        $pdo->exec("ALTER TABLE quotation_item ADD COLUMN sort_order INT NOT NULL DEFAULT 0 COMMENT '列印/顯示排序號碼(依存檔順序;0=未排依item_id)' AFTER quote_id");
        $pdo->exec("UPDATE quotation_item qi JOIN (SELECT item_id, ROW_NUMBER() OVER (PARTITION BY quote_id ORDER BY product_id ASC, process_notes ASC, specification ASC, quantity ASC, item_id ASC) AS rn FROM quotation_item) t ON t.item_id = qi.item_id SET qi.sort_order = t.rn");
    } catch (PDOException $e2) {}
}

// 議價項目旗標 quotation_item.is_nego（議價單內逐項勾選；預設 1＝沿用舊行為：議價單的項目全部視為議價）
try { $pdo->query("SELECT is_nego FROM quotation_item LIMIT 1"); }
catch (PDOException $e) {
    try { $pdo->exec("ALTER TABLE quotation_item ADD COLUMN is_nego TINYINT NOT NULL DEFAULT 1 COMMENT '議價單內此項是否為議價項目(1=是)'"); } catch (PDOException $e2) {}
}
// 階梯各階議價旗標 quotation_item_tier.is_nego（預設 1＝沿用舊行為：議價項目的各階全部視為議價）
try { $pdo->query("SELECT is_nego FROM quotation_item_tier LIMIT 1"); }
catch (PDOException $e) {
    try { $pdo->exec("ALTER TABLE quotation_item_tier ADD COLUMN is_nego TINYINT NOT NULL DEFAULT 1 COMMENT '議價項目內此階是否議價(1=是)'"); } catch (PDOException $e2) {}
}

$action = $_POST['action'] ?? $_GET['action'] ?? '';

// 本單備註（不列印、可搜尋）：欄位不存在才補（SHOW COLUMNS 先查，MySQL 無 ADD COLUMN IF NOT EXISTS）
if (in_array($action, ['get_list','get_list_all','get_list_page','get','save'], true)) {
    try {
        if (!$pdo->query("SHOW COLUMNS FROM quotation_list LIKE 'internal_note'")->fetch()) {
            $pdo->exec("ALTER TABLE quotation_list ADD COLUMN internal_note VARCHAR(500) NULL COMMENT '本單備註(不列印,可搜尋)' AFTER note");
        }
    } catch (Throwable $e) {}
    // 備註(note)上限由 255 放寬到 500 字元（前端上限 400 中文字）；只放寬不縮短，既有資料不受影響
    try {
        $nc = $pdo->query("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='quotation_list' AND COLUMN_NAME='note'")->fetchColumn();
        if ($nc !== false && (int)$nc > 0 && (int)$nc < 500) {
            $pdo->exec("ALTER TABLE quotation_list MODIFY COLUMN note VARCHAR(500) NULL");
        }
    } catch (Throwable $e) {}
}

// ──────────────────────────────────────────────────────────────
// 共用：取得單一報價單的 items（含 tiers）
// ──────────────────────────────────────────────────────────────
// 料號文字以「綁定的料號主檔」為準（quotation_item.product_id 只是存檔當下的文字快照，
// 主檔改大小寫/寫法後不會跟著變）。有綁定 d_setting_d_id 就改取主檔現況，沒綁定維持原值。
function applyLivePartNo(PDO $pdo, array &$rows): void
{
    $ids = [];
    foreach ($rows as $r) { $d = (int)($r['d_setting_d_id'] ?? 0); if ($d > 0) $ids[$d] = true; }
    if (!$ids) return;
    $ids = array_keys($ids);
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT d_id, D_Setting_Id FROM d_setting WHERE d_id IN ($ph)");
    $st->execute($ids);
    $map = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) $map[(int)$m['d_id']] = (string)$m['D_Setting_Id'];
    foreach ($rows as &$r) {
        $d = (int)($r['d_setting_d_id'] ?? 0);
        if ($d > 0 && isset($map[$d]) && $map[$d] !== '') $r['product_id'] = $map[$d];
    }
    unset($r);
}

function fetchItemsWithTiers(PDO $pdo, int $quote_id): array
{
    $stmt = $pdo->prepare("
        SELECT
            qi.*,
            GROUP_CONCAT(DISTINCT qipm.process_no ORDER BY qipm.process_no) AS processes
        FROM quotation_item qi
        LEFT JOIN quotation_item_process_map qipm ON qi.item_id = qipm.quotation_item_id
        WHERE qi.quote_id = ?
        GROUP BY qi.item_id
        ORDER BY qi.sort_order ASC, qi.item_id ASC
    ");
    $stmt->execute([$quote_id]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    applyLivePartNo($pdo, $items);

    if (!empty($items)) {
        $item_ids = array_column($items, 'item_id');
        $ph       = implode(',', array_fill(0, count($item_ids), '?'));
        $stmt_t   = $pdo->prepare("
            SELECT * FROM quotation_item_tier
            WHERE item_id IN ($ph)
            ORDER BY item_id ASC, sort_order ASC, qty_min ASC
        ");
        $stmt_t->execute($item_ids);
        $all_tiers = $stmt_t->fetchAll(PDO::FETCH_ASSOC);

        $tier_map = [];
        foreach ($all_tiers as $t) {
            $tier_map[$t['item_id']][] = $t;
        }
        foreach ($items as &$item) {
            $item['tiers'] = $tier_map[$item['item_id']] ?? [];
        }
        unset($item);
    }
    return $items;
}

// ──────────────────────────────────────────────────────────────
// 快速轉移頁的編輯權限：與頁面上的 $canEdit 同一套判定（module_code='quotation_list' 的 A 或 U，
// 完全沒有任何權限記錄時視為全員開放＝本模組既有慣例）。頁面會隱藏按鈕，後端一定要再擋一次（鐵律8）。
// ──────────────────────────────────────────────────────────────
function eg_quick_can_edit(PDO $pdo, $user_id): bool
{
    static $cache = null;
    if ($cache !== null) return $cache;
    try {
        $total = (int)$pdo->query("SELECT COUNT(*) FROM user_module_permissions WHERE module_code='quotation_list'")->fetchColumn();
        if ($total === 0) return $cache = true;
        $st = $pdo->prepare("SELECT permission FROM user_module_permissions WHERE user_id=? AND module_code='quotation_list' LIMIT 1");
        $st->execute([$user_id]);
        $perm = (string)$st->fetchColumn();
        return $cache = (strpos($perm, 'A') !== false || strpos($perm, 'U') !== false);
    } catch (Exception $e) { return $cache = true; }
}

// ──────────────────────────────────────────────────────────────
// 共用：為 get_list / get_list_all 批次組裝 item_summary（PHP 層，避免複雜 SQL）
// 格式：料號 [規格] 數量:500 單價:$300 ｜ 料號2 數量:100~500 單價:$10~$20 (階梯)
// ──────────────────────────────────────────────────────────────
function buildItemSummary(PDO $pdo, array &$rows): void
{
    if (empty($rows)) return;

    $quote_ids = array_column($rows, 'quote_id');
    $ph        = implode(',', array_fill(0, count($quote_ids), '?'));

    // 批次撈所有 items
    $stmt = $pdo->prepare("
        SELECT quote_id, item_id, product_id, d_setting_d_id, specification,
               quantity, unit_price, is_tiered
        FROM quotation_item
        WHERE quote_id IN ($ph)
        ORDER BY quote_id ASC, item_id ASC
    ");
    $stmt->execute($quote_ids);
    $all_items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    applyLivePartNo($pdo, $all_items);

    // 批次撈有 tier 的 items 的階梯資料
    $tiered_item_ids = array_column(
        array_filter($all_items, fn($i) => $i['is_tiered']),
        'item_id'
    );
    $tier_map = [];
    if (!empty($tiered_item_ids)) {
        $ph2     = implode(',', array_fill(0, count($tiered_item_ids), '?'));
        $stmt_t  = $pdo->prepare("
            SELECT item_id, qty_min, qty_max, unit_price
            FROM quotation_item_tier
            WHERE item_id IN ($ph2)
            ORDER BY item_id ASC, sort_order ASC, qty_min ASC
        ");
        $stmt_t->execute($tiered_item_ids);
        foreach ($stmt_t->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $tier_map[$t['item_id']][] = $t;
        }
    }

    // 按 quote_id 分組
    $items_by_quote = [];
    foreach ($all_items as $item) {
        $items_by_quote[$item['quote_id']][] = $item;
    }

    // 輔助：去尾隨零的數字格式
    $fmt = function($n) {
        if ($n === null || $n === '') return '';
        $f = (float)$n;
        // 去掉尾隨零（最多4位小數）
        return rtrim(rtrim(number_format($f, 4, '.', ','), '0'), '.');
    };

    // 組裝每張報價單的 item_summary
    // 格式：各料號以 " ｜ " 分隔；階梯料號內各區間以 "\n" 分隔
    foreach ($rows as &$row) {
        $qid   = $row['quote_id'];
        $items = $items_by_quote[$qid] ?? [];
        $parts = [];
        foreach ($items as $item) {
            $pid  = $item['product_id'];
            $spec = !empty($item['specification']) ? ' [' . $item['specification'] . ']' : '';

            if ($item['is_tiered'] && !empty($tier_map[$item['item_id']])) {
                // ★ 階梯：每個區間獨立一行，以 \n 分隔
                $tier_lines = [];
                foreach ($tier_map[$item['item_id']] as $t) {
                    $qmin = (int)$t['qty_min'];
                    $qmax = ($t['qty_max'] !== null && $t['qty_max'] !== '')
                              ? (int)$t['qty_max'] : null;
                    $qty_str   = $qmin . ($qmax !== null ? '~' . $qmax : '+');
                    $price_str = '$' . $fmt($t['unit_price']);
                    $tier_lines[] = $pid . $spec . ' 數量:' . $qty_str . ' 單價:' . $price_str . ' (階梯)';
                }
                $parts[] = implode('||', $tier_lines);
            } elseif ((float)$item['unit_price'] > 0) {
                $line = $pid . $spec;
                if ((int)$item['quantity'] > 0) {
                    $line .= ' 數量:' . (int)$item['quantity'];
                }
                $line .= ' 單價:$' . $fmt($item['unit_price']);
                $parts[] = $line;
            } else {
                $parts[] = $pid . $spec;
            }
        }
        $row['item_summary'] = implode(' ｜ ', $parts);
    }
    unset($row);
}

// 自動為 quotation_item 補欄位（首次執行時建立）
try {
    $cols = array_column($pdo->query("SHOW COLUMNS FROM quotation_item")->fetchAll(PDO::FETCH_ASSOC), 'Field');
    if (!in_array('unit', $cols)) {
        $pdo->exec("ALTER TABLE quotation_item ADD COLUMN unit VARCHAR(20) NOT NULL DEFAULT 'PCS' AFTER quantity");
    }
    if (!in_array('d_setting_d_id', $cols)) {
        $pdo->exec("ALTER TABLE quotation_item ADD COLUMN d_setting_d_id INT NULL COMMENT '對應 d_setting.d_id' AFTER product_id");
    }
} catch (Exception $_e) {}

// 預先建立列印日誌表與 RBAC 資料表
try { $pdo->exec("CREATE TABLE IF NOT EXISTS quotation_print_log (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, quote_id INT NOT NULL, quote_no VARCHAR(30) NOT NULL, printed_by INT NOT NULL, printed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_qid(quote_id), INDEX idx_printed_at(printed_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch(Exception $_e){}
try { $pdo->exec("CREATE TABLE IF NOT EXISTS roles (role_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, role_code VARCHAR(30) NOT NULL UNIQUE, role_name VARCHAR(50) NOT NULL, is_system TINYINT NOT NULL DEFAULT 0, note VARCHAR(200), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch(Exception $_e){}
try { $pdo->exec("CREATE TABLE IF NOT EXISTS role_features (role_id INT NOT NULL, feature_code VARCHAR(60) NOT NULL, PRIMARY KEY(role_id,feature_code), INDEX idx_rf_role(role_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch(Exception $_e){}
try { $pdo->exec("CREATE TABLE IF NOT EXISTS user_roles (user_id INT NOT NULL, role_id INT NOT NULL, PRIMARY KEY(user_id,role_id), INDEX idx_ur_user(user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch(Exception $_e){}
try {
    $pdo->exec("INSERT IGNORE INTO roles (role_code,role_name,is_system) VALUES ('admin','管理員',1)");
    $_adminRId = $pdo->query("SELECT role_id FROM roles WHERE role_code='admin' LIMIT 1")->fetchColumn();
    if ($_adminRId) $pdo->prepare("INSERT IGNORE INTO role_features (role_id,feature_code) VALUES (?,?)")->execute([$_adminRId,'all']);
} catch(Exception $_e){}

// 預先建立輔助資料表（DDL 需在 transaction 外執行）
try { $pdo->exec("CREATE TABLE IF NOT EXISTS quotation_edit_lock (quote_id INT NOT NULL, locked_by INT NOT NULL, locked_name VARCHAR(60) NOT NULL DEFAULT '', locked_at DATETIME NOT NULL, session_id VARCHAR(128) NOT NULL DEFAULT '', PRIMARY KEY(quote_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch(Exception $_e){}
try { $pdo->exec("CREATE TABLE IF NOT EXISTS quotation_delete_log (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, quote_id INT NOT NULL, quote_no VARCHAR(30) NOT NULL, quote_date DATE, client_name VARCHAR(100), total_amount DECIMAL(15,4), deleted_by INT, deleted_at DATETIME DEFAULT CURRENT_TIMESTAMP, delete_reason VARCHAR(500), snapshot LONGTEXT, INDEX idx_del_at(deleted_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch(Exception $_e){}
try { $pdo->exec("ALTER TABLE quotation_delete_log ADD COLUMN delete_reason VARCHAR(500) NULL AFTER deleted_at"); } catch(Exception $_e){}
try { $pdo->exec("CREATE TABLE IF NOT EXISTS quotation_change_log (log_id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, quote_id INT NOT NULL, changed_by INT NOT NULL, changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, summary VARCHAR(200) NOT NULL DEFAULT '', diff_json MEDIUMTEXT NOT NULL, INDEX idx_qcl(quote_id,log_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch(Exception $_e){}
// 快速轉移頁（views/Sales/quotation_quick_transfer.php）用：1=尚待確認補件(製程/料號ID/客戶)，不影響本頁既有列表/查詢
try { $pdo->exec("ALTER TABLE quotation_list ADD COLUMN pending_review TINYINT(1) NOT NULL DEFAULT 0 COMMENT '待審核(快速轉移頁用)：1=尚待確認補件, 0=正式'"); } catch(PDOException $e){}

// ──────────────────────────────────────────────────────────────
// 製程標籤：使用中檢查 / 設定權限（唯一實作，刪除與搬移共用）
// 報價單項目的製程存在 quotation_item.process_notes（逗號分隔的 sub_tag_id，不是文字備註），
// 所以刪掉標籤＝那些項目的製程變成查不到名字的孤兒 id，畫面整欄空白且不會報錯。
// ──────────────────────────────────────────────────────────────
function qtag_usage_of(PDO $pdo, array $sids): array
{
    $sids = array_values(array_unique(array_filter(array_map('intval', $sids))));
    if (!$sids) return ['count' => 0, 'per_tag' => [], 'quote_nos' => []];
    $per = []; $total = 0; $qnos = [];
    $cs = $pdo->prepare("SELECT COUNT(*) FROM quotation_item WHERE FIND_IN_SET(?, process_notes)");
    $qs = $pdo->prepare("SELECT DISTINCT ql.quote_no FROM quotation_item qi
                         JOIN quotation_list ql ON ql.quote_id = qi.quote_id
                         WHERE FIND_IN_SET(?, qi.process_notes)
                         ORDER BY ql.quote_no DESC LIMIT 5");
    foreach ($sids as $sid) {
        $cs->execute([$sid]);
        $n = (int)$cs->fetchColumn();
        $per[$sid] = $n;
        $total += $n;
        if ($n > 0 && count($qnos) < 5) {
            $qs->execute([$sid]);
            foreach ($qs->fetchAll(PDO::FETCH_COLUMN) as $qn) {
                if (!in_array($qn, $qnos, true) && count($qnos) < 5) $qnos[] = $qn;
            }
        }
    }
    return ['count' => $total, 'per_tag' => $per, 'quote_nos' => $qnos];
}

// 同一個標籤群組底下不可以有同名子標籤（新增／改名／換群組共用同一份判定；前端也擋一次＝鐵律8）。
// 比對前先 trim；大小寫由欄位定序（utf8mb4_0900_ai_ci）視為相同。
// 回傳撞名的那一筆（沒撞名回 null），讓錯誤訊息講得出「是跟哪一個標籤重複」。
function qtag_name_taken(PDO $pdo, int $groupId, string $name, int $exceptSid = 0): ?array
{
    $name = trim($name);
    if ($groupId <= 0 || $name === '') return null;
    $q = $pdo->prepare("SELECT sub_tag_id, sub_tag_name FROM quotation_process_sub_tag
                        WHERE group_id=? AND is_active=1 AND sub_tag_name=? AND sub_tag_id<>? LIMIT 1");
    $q->execute([$groupId, $name, $exceptSid]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

// 報價單設定權限（比照 views/Sales/quotation_list_NEW.php 的判定；鐵律8：不可只擋前端）
function qtag_can_settings(PDO $pdo, $uid): bool
{
    try {
        $chk = $pdo->prepare("SELECT 1 FROM user_roles WHERE user_id=? LIMIT 1");
        $chk->execute([$uid]);
        if ($chk->fetchColumn()) {
            $f = $pdo->prepare("SELECT 1 FROM user_roles ur
                                JOIN role_features rf ON rf.role_id = ur.role_id
                                WHERE ur.user_id=? AND rf.feature_code IN ('all','quotation_settings') LIMIT 1");
            $f->execute([$uid]);
            return (bool)$f->fetchColumn();
        }
        // 完全未指派角色 → 退回舊系統的模組權限；連舊系統也沒有＝全權（與頁面同步，避免鎖死）
        $p = $pdo->prepare("SELECT permission FROM user_module_permissions WHERE user_id=? AND module_code='quotation_list' LIMIT 1");
        $p->execute([$uid]);
        $perm = $p->fetchColumn();
        if ($perm === false || $perm === null || $perm === '') return true;
        return strpos((string)$perm, 'A') !== false;
    } catch (Exception $e) { return false; }
}

// 製程子標籤的「料號備註」欄位（點選標籤時跳窗填變數、結果帶入該列料號備註）。
// init_process_tags 與 get_process_tag_tree 是兩支各自獨立的請求、前端也沒有先後保證，
// 所以讀取端要自己確保欄位在，否則首次載入有機會撞上 Unknown column 讓整棵標籤樹讀不到＝製程欄整片空白。
function qtag_ensure_note_cols(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    try {
        $has = $pdo->query("SHOW COLUMNS FROM quotation_process_sub_tag LIKE 'note_text'")->fetch(PDO::FETCH_ASSOC);
        $done = true;   // 查得到表才算確認過；表還沒建起來時下次請求再試
        if (!$has) {
            try { $pdo->exec("ALTER TABLE quotation_process_sub_tag ADD COLUMN note_text VARCHAR(500) NULL COMMENT '點選此標籤時帶入料號備註的文字' AFTER sub_tag_name"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE quotation_process_sub_tag ADD COLUMN note_vars TEXT NULL COMMENT '料號備註變數定義 JSON' AFTER note_text"); } catch (PDOException $e) {}
        }
    } catch (Exception $e) { /* 表尚未建立：交給 init_process_tags */ }
}

// 料號備註的變數定義驗證＋正規化（設定單一標籤與複製到多個標籤共用同一份規則，不各寫一份）。
// 前端已即時擋一次，這裡同規則再擋一次（鐵律8）：變數在備註文字裡找不到 {佔位符} 的話，
// 使用者填了值也永遠不會被替換掉，畫面上不會有任何錯誤、只是備註裡永遠留著 {變數名}。
function qtag_clean_note_vars(string $text, $rawJson): array
{
    $vars = json_decode(trim((string)$rawJson), true);
    if (!is_array($vars)) $vars = [];
    if ($text === '') return [];   // 清空備註文字＝這個標籤不再帶備註，變數一併清掉
    $clean = [];
    $seen  = [];
    foreach ($vars as $v) {
        if (!is_array($v)) continue;
        $k = trim((string)($v['key'] ?? ''));
        if ($k === '') continue;
        if (isset($seen[$k])) throw new Exception('變數名稱 {' . $k . '} 重複了，同一個標籤內不可有兩個同名變數');
        $seen[$k] = true;
        if (mb_strpos($text, '{' . $k . '}') === false) throw new Exception('備註文字中找不到變數 {' . $k . '} 的佔位符');
        $vt = $v['var_type'] ?? 'text';
        if (!in_array($vt, ['text', 'label_pick', 'choice'], true)) $vt = 'text';

        // 選項型（例：旋向＝RH／LH）：至少要有一個選項，否則畫面上會變成一格空白、點也點不到
        $options = [];
        if ($vt === 'choice') {
            foreach ((array)($v['options'] ?? []) as $o) {
                $o = trim((string)$o);
                if ($o === '') continue;
                $o = mb_substr($o, 0, 20);
                if (!in_array($o, $options, true)) $options[] = $o;
                if (count($options) >= 20) break;
            }
            if (!$options) throw new Exception('變數 {' . $k . '} 設成「選項」就一定要填選項內容（例：RH,LH）');
        }

        // 輸入類型：不設定＝any＝數字文字都可以（既有資料沒有這個欄位，一律當成 any，行為與原本相同）
        $it = $v['input_type'] ?? 'any';
        if (!in_array($it, ['any', 'number', 'text'], true)) $it = 'any';
        if ($vt !== 'text') $it = 'any';   // 選項／料號標籤選是選的，不是打字的

        // 防呆條件：這個變數必須 大於/小於/等於… 另一個變數或一個固定值
        $rules = [];
        foreach ((array)($v['rules'] ?? []) as $r) {
            if (!is_array($r)) continue;
            $op = (string)($r['op'] ?? '');
            if (!in_array($op, ['>', '>=', '<', '<=', '=', '!='], true)) continue;
            $ref = trim((string)($r['ref'] ?? ''));
            if ($ref !== '') {
                if ($ref === $k) throw new Exception('變數 {' . $k . '} 的防呆條件不可以拿自己跟自己比');
                $rules[] = ['op' => $op, 'ref' => mb_substr($ref, 0, 20), 'value' => null];
            } else {
                $val = trim((string)($r['value'] ?? ''));
                if ($val === '') continue;   // 兩邊都沒填＝這條規則沒意義，直接丟掉不報錯
                $rules[] = ['op' => $op, 'ref' => null, 'value' => mb_substr($val, 0, 30)];
            }
            if (count($rules) >= 5) break;
        }

        $clean[] = [
            'key'        => mb_substr($k, 0, 20),
            'hint'       => mb_substr(trim((string)($v['hint'] ?? '')), 0, 30),
            'var_type'   => $vt,
            'label_id'   => (isset($v['label_id']) && $v['label_id'] !== '' && $v['label_id'] !== null)
                            ? intval($v['label_id']) : null,
            'input_type' => $it,
            'options'    => $options,
            'rules'      => $rules,
        ];
    }
    // 條件指到的變數必須真的存在，否則那條規則永遠比不出結果、使用者卻完全看不出為什麼
    $keys = array_column($clean, 'key');
    foreach ($clean as $c) {
        foreach ($c['rules'] as $r) {
            if ($r['ref'] !== null && !in_array($r['ref'], $keys, true)) {
                throw new Exception('變數 {' . $c['key'] . '} 的防呆條件指到不存在的變數 {' . $r['ref'] . '}');
            }
        }
    }
    return $clean;
}


// ══════════════════════════════════════════════════════════════════════════
// 報價單快速轉移頁的「報價單號搜尋 → 修改料號／料號ID／製程標籤」（2026-09-03）
//   其他 quick_* 動作一律只作用於 pending_review=1（尚待確認的匯入舊資料），
//   這一組是刻意的例外：ERP 匯入的舊報價單轉正式之後才發現料號打錯／綁到別的料號主檔／
//   製程標籤點錯時，原本只能到報價單管理頁一張一張改（那邊會走鎖定與簽核流程，補歷史資料很不順）。
//   為了不變成「繞過主編輯頁的後門」，這組動作只開放三個欄位，並且：
//     ・一律驗編輯權限（前端會反灰，後端同規則再擋一次＝鐵律8）
//     ・一律寫進 quotation_change_log（誰、什麼時候、把什麼改成什麼），正式報價單的改動要追得到
// ══════════════════════════════════════════════════════════════════════════

// 編輯權限：與頁面 $canEdit、quick_autobind_quote 同一條規則
// （尚無任何權限記錄時視為全員開放，這是本模組的既有慣例，不在這裡改變它）
function qsedit_require_perm(PDO $pdo, int $uid): void
{
    $total = (int)$pdo->query("SELECT COUNT(*) FROM user_module_permissions WHERE module_code='quotation_list'")->fetchColumn();
    if ($total <= 0) return;
    $p = $pdo->prepare("SELECT permission FROM user_module_permissions WHERE user_id=? AND module_code='quotation_list' LIMIT 1");
    $p->execute([$uid]);
    $perm = (string)$p->fetchColumn();
    if (strpos($perm, 'A') === false && strpos($perm, 'U') === false) throw new Exception('您沒有修改報價單的權限');
}

// 取項目＋所屬報價單（找不到就丟例外，四個動作共用同一份查詢與錯誤訊息）
function qsedit_item_row(PDO $pdo, int $itemId): array
{
    // 數量／單位／單價／階梯旗標一併帶出來（qsedit_set_qty 要用），其餘動作只是多幾個欄位不受影響
    $q = $pdo->prepare("SELECT qi.item_id, qi.quote_id, qi.product_id, qi.d_setting_d_id,
                               qi.quantity, qi.unit, qi.unit_price, qi.amount, qi.is_tiered,
                               ql.quote_no, ql.pending_review
                        FROM quotation_item qi
                        JOIN quotation_list ql ON ql.quote_id = qi.quote_id
                        WHERE qi.item_id=?");
    $q->execute([$itemId]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new Exception('找不到報價項目');
    return $row;
}

// 變更紀錄：與報價單管理頁的編輯共用同一張 quotation_change_log，
// 不另開一張「快速轉移頁專用」的紀錄表（同一張單的歷程分散在兩個地方就沒人查得到）
function qsedit_log(PDO $pdo, int $quoteId, int $uid, string $summary, array $diff): void
{
    try {
        $pdo->prepare("INSERT INTO quotation_change_log (quote_id,changed_by,changed_at,summary,diff_json) VALUES (?,?,NOW(),?,?)")
            ->execute([$quoteId, $uid, mb_substr($summary, 0, 190), json_encode($diff, JSON_UNESCAPED_UNICODE)]);
    } catch (Exception $e) {}
}

// 可用的數量單位（唯一實作）：與報價單管理頁 buildUnitOptions() 取的是同一份來源（stock_units），
// 取值規則也一樣＝unit_symbol 優先、沒有才用 unit_name。前端下拉列什麼，後端就只收什麼（鐵律8）；
// 另外一律放行「這一筆目前的單位」——舊匯入資料存的是 PCS 而單位表登記的符號是小寫 pcs，
// 不放行的話光是改數量就會被自己的驗證擋下來。
function qsedit_unit_options(PDO $pdo): array
{
    $rows = $pdo->query("SELECT unit_name, unit_symbol FROM stock_units WHERE is_active=1")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        // 名稱與符號兩種寫法都收：主檔登記的是 PCS/pcs 兩種大小寫，畫面的下拉照報價單管理頁只列符號，
        // 後端只收符號的話，舊資料那 4 萬多筆的大寫 PCS 一旦改成別的單位就再也選不回來
        foreach ([$r['unit_symbol'], $r['unit_name']] as $v) {
            $v = trim((string)$v);
            if ($v !== '') $out[] = $v;
        }
    }
    return array_values(array_unique($out));
}

// 數量／單位寫入（唯一實作）：單筆的 qsedit_set_qty 與批次的 qsedit_set_qty_batch 共用。
// 兩邊各寫一份的話，「階梯報價不准改數量」「金額要跟著重算」這些規則遲早只會在其中一邊被遵守。
// $qtyRaw／$unitIn 傳 null＝這一項不變更（批次修改用：只填數量或只填單位都可以）。
// 驗不過一律丟例外，由呼叫端決定是整批中止還是略過這一筆。
function qsedit_apply_qty(PDO $pdo, array $row, ?string $qtyRaw, ?string $unitIn, array $units): array
{
    $oldQty  = (int)$row['quantity'];
    $oldUnit = (string)$row['unit'];
    $tiered  = ((int)$row['is_tiered'] === 1);

    // 數量：整數、不可為負（0 是既有匯入資料裡真的存在的值，允許，本功能就是用來補的）
    if ($qtyRaw === null) {
        $qty = $oldQty;
    } else {
        $qtyRaw = trim($qtyRaw);
        if ($qtyRaw === '' || !preg_match('/^\d+$/', $qtyRaw)) throw new Exception('數量請填 0 以上的整數');
        $qty = (int)$qtyRaw;
        if ($qty > 999999999) throw new Exception('數量超過上限（999,999,999）');
        if ($tiered && $qty !== $oldQty) {
            throw new Exception('這一筆是階梯報價，數量由各階距決定，請至報價單管理頁調整階梯');
        }
    }

    // 單位：只收單位主檔（stock_units）裡有的，或這一筆目前的值
    if ($unitIn === null) {
        $unit = $oldUnit;
    } else {
        $unit = trim($unitIn);
        if ($unit === '') throw new Exception('數量單位不可為空白');
        if (mb_strlen($unit) > 20) throw new Exception('數量單位最多 20 個字');
        if ($unit !== $oldUnit && !in_array($unit, $units, true)) {
            throw new Exception('數量單位「' . $unit . '」不在單位主檔內，請先到庫存單位設定新增');
        }
    }

    if ($qty === $oldQty && $unit === $oldUnit) {
        return ['changed' => false, 'quantity' => $qty, 'unit' => $unit, 'amount' => (float)$row['amount'],
                'old_quantity' => $oldQty, 'old_unit' => $oldUnit, 'old_amount' => (float)$row['amount']];
    }

    // 金額欄位是 decimal(12,2)，算出來超過就會被 MySQL 截斷／報錯，先擋下並講清楚原因
    // （階梯項目的 amount 是各階小計的加總，不由數量×單價決定，所以原樣保留）
    $amount = $tiered ? (float)$row['amount'] : round($qty * (float)$row['unit_price'], 2);
    if ($amount > 9999999999.99) throw new Exception('數量 × 單價 超過金額欄位上限，請確認數量是否填錯');

    $pdo->prepare("UPDATE quotation_item SET quantity=?, unit=?, amount=?, updated_at=NOW() WHERE item_id=?")
        ->execute([$qty, $unit, $amount, (int)$row['item_id']]);

    return ['changed' => true, 'quantity' => $qty, 'unit' => $unit, 'amount' => $amount,
            'old_quantity' => $oldQty, 'old_unit' => $oldUnit, 'old_amount' => (float)$row['amount']];
}

// 改完數量之後把整張單的總金額重算（總金額＝各項目 amount 加總，與報價單管理頁 calculateTotal() 同口徑；
// 階梯項目的 amount 本來就已經是各階小計的加總，所以這裡不必特別處理）。
// 回傳 [舊值, 新值] 讓呼叫端能回報與留紀錄——極少數舊資料的總金額本來就跟項目對不起來，
// 改了數量之後金額會跟著被修正，這件事一定要讓使用者看得到，不可以默默改掉。
function qsedit_sync_total(PDO $pdo, int $quoteId): array
{
    $old = $pdo->prepare("SELECT total_amount FROM quotation_list WHERE quote_id=?");
    $old->execute([$quoteId]);
    $oldVal = (float)$old->fetchColumn();
    $sum = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM quotation_item WHERE quote_id=?");
    $sum->execute([$quoteId]);
    $newVal = (float)$sum->fetchColumn();
    $pdo->prepare("UPDATE quotation_list SET total_amount=? WHERE quote_id=?")->execute([$newVal, $quoteId]);
    return [$oldVal, $newVal];
}

// 製程標籤寫入（唯一實作）：quick_set_item_process 與 qsedit_set_process 共用。
// 兩邊各寫一份的話，「一定要連 process_notes 一起寫」這條規則遲早只會在其中一邊被遵守。
function qsedit_write_process(PDO $pdo, int $itemId, string $processNos, string $subTagIds, string $groupTypeIn): ?string
{
    $pnos = array_filter(array_map('trim', explode(',', $processNos)), fn($v) => $v !== '' && is_numeric($v));

    // process_notes 存的是「使用者實際點選的子標籤 id 清單」（逗號分隔），這是報價單管理頁
    // 判定要顯示哪些製程標籤的唯一依據；quotation_item_process_map 只是攤平後的 process_no。
    // 一定要一起寫：同一個 process_no 會同時屬於好幾個子標籤（例如 202 同時在
    // 全製／齒研治具／滾齒治具／線割治具／插齒治具底下），光靠 process_no 反推不出點的是哪一個。
    $subIds = array_values(array_unique(array_filter(
        array_map('intval', explode(',', $subTagIds)),
        fn($v) => $v > 0
    )));
    if ($subIds) {
        $sph  = implode(',', array_fill(0, count($subIds), '?'));
        $vchk = $pdo->prepare("SELECT sub_tag_id FROM quotation_process_sub_tag WHERE sub_tag_id IN ($sph) AND is_active=1");
        $vchk->execute($subIds);
        $valid  = array_map('intval', $vchk->fetchAll(PDO::FETCH_COLUMN));
        $subIds = array_values(array_intersect($subIds, $valid));
    }
    $procNotes = $subIds ? implode(',', $subIds) : null;
    $groupType = in_array($groupTypeIn, ['full_process','full_process_split','single_process'], true)
        ? $groupTypeIn : (empty($pnos) ? 'single_process' : null);

    $pdo->beginTransaction();
    $pdo->prepare("DELETE FROM quotation_item_process_map WHERE quotation_item_id=?")->execute([$itemId]);
    if (!empty($pnos)) {
        $ins = $pdo->prepare("INSERT INTO quotation_item_process_map (quotation_item_id,process_no) VALUES (?,?)");
        foreach ($pnos as $pno) $ins->execute([$itemId, $pno]);
    }
    if ($groupType !== null) {
        $pdo->prepare("UPDATE quotation_item SET process_group_type=?, process_notes=?, updated_at=NOW() WHERE item_id=?")
            ->execute([$groupType, $procNotes, $itemId]);
    } else {
        $pdo->prepare("UPDATE quotation_item SET process_notes=?, updated_at=NOW() WHERE item_id=?")
            ->execute([$procNotes, $itemId]);
    }
    $pdo->commit();
    return $procNotes;
}

// ══════════════════════════════════════════════════════════════════════════
// 改成階梯數量計價（2026-09-21 使用者交辦）
//
//   舊匯入的報價單把「分量計價」拆成好幾列各自獨立的項目——同一個料號，規格分別寫著
//   「分量計價1-49」「50-299」「300-499」「500以上」，數量 1／50／300／500、單價 183／170／157／144。
//   那其實是同一筆報價的四段階距，不是四筆生意。
//
//   正式的階梯報價在本系統只有一種形狀：**一筆 quotation_item（is_tiered=1）＋ 四列
//   quotation_item_tier**（與報價單管理頁的階梯模式完全同一份資料結構，不另外發明一種）。
//   所以勾選的那幾列會被收成階距、其餘列的「項目」就不再存在——
//   不收的話整張單的總金額會把同一批貨重複算好幾次（此例四列相加＝127,783）。
//   被收掉的列一律連同料號、規格、數量、單價完整寫進 quotation_change_log，事後查得到原本是什麼。
//
//   三條刻意的規則：
//     ⑴ **料號不同一律擋下**——階梯是「同一個料號在不同數量區間的價格」，料號不同就是不同的生意
//        （現場常見治具／刀具與本體同列在一張單上，那幾列絕對不可以被收成階距）。
//     ⑵ **階距不可重疊、且只有最後一階可以無上限**——重疊的話同一個訂購量會有兩個單價，
//        下游（對帳、訂單毛利）取到哪一個要看查詢順序，那是查不出原因的錯帳。
//     ⑶ **既有階距的容差（tolerance_*）原樣保留**——本畫面沒有容差欄位，
//        改個階距就把它洗掉是使用者完全看不到的資料遺失。
// ══════════════════════════════════════════════════════════════════════════

/**
 * 取這幾列項目（含既有階距），並擋掉「根本不可能是同一筆報價」的組合。
 * 回傳 ['quote_id'=>int,'quote_no'=>string,'items'=>[...]]，items 依 sort_order 排序。
 */
function qsedit_tier_items(PDO $pdo, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($v) => $v > 0)));
    if (!$ids) throw new Exception('請先勾選要改成階梯數量計價的項目');
    if (count($ids) > 20) throw new Exception('一筆階梯報價最多 20 段階距，請勾選 20 列以內');

    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT qi.item_id, qi.quote_id, qi.sort_order, qi.product_id, qi.d_setting_d_id,
                                qi.specification, qi.quantity, qi.unit, qi.unit_price, qi.amount,
                                qi.is_tiered, qi.note_only, qi.process_notes, qi.process_group_type,
                                ql.quote_no, ql.pending_review
                           FROM quotation_item qi
                           JOIN quotation_list ql ON ql.quote_id = qi.quote_id
                          WHERE qi.item_id IN ($ph)
                          ORDER BY qi.sort_order ASC, qi.item_id ASC");
    $st->execute($ids);
    $items = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$items) throw new Exception('找不到報價項目');
    if (count($items) !== count($ids)) throw new Exception('有項目已經被刪除，請重新整理後再試一次');

    // 一次只處理同一張報價單（畫面上本來就是在同一張單裡勾選）
    $quoteIds = array_values(array_unique(array_map(fn($r) => (int)$r['quote_id'], $items)));
    if (count($quoteIds) > 1) throw new Exception('一次只能處理同一張報價單裡的項目');

    // 料號不同＝不是同一筆報價的階距（見上方規則⑴）
    $parts = array_values(array_unique(array_map(fn($r) => strtolower(trim((string)$r['product_id'])), $items)));
    if (count($parts) > 1) {
        throw new Exception('勾選的項目料號不同（' .
            implode('、', array_map(fn($r) => (string)$r['product_id'], $items)) .
            '），階梯是「同一個料號在不同數量區間的價格」，請只勾同一個料號的那幾列');
    }

    // 既有階距（編輯已經是階梯的項目時要帶出來給人改，而不是從頭填一次）
    $tierMap = [];
    $tq = $pdo->prepare("SELECT * FROM quotation_item_tier WHERE item_id IN ($ph) ORDER BY item_id, sort_order, qty_min");
    $tq->execute($ids);
    foreach ($tq->fetchAll(PDO::FETCH_ASSOC) as $t) $tierMap[(int)$t['item_id']][] = $t;
    foreach ($items as &$it) $it['tiers'] = $tierMap[(int)$it['item_id']] ?? [];
    unset($it);

    return ['quote_id' => $quoteIds[0], 'quote_no' => (string)$items[0]['quote_no'],
            'pending_review' => (int)$items[0]['pending_review'], 'items' => $items];
}

/**
 * 這幾列項目上綁著哪些訂單（order_track.quote_item_id 的「主要報價」快取，與 order_quote_map 分配表）。
 * 合併時被收掉的那幾列上的綁定要改指到留下來的那一列，否則訂單會指到一個已經不存在的報價項目
 * （畫面上看起來是「這張訂單沒有報價」，而且完全不報錯）。
 */
function qsedit_tier_orders(PDO $pdo, array $ids): array
{
    if (!$ids) return [];
    $ph  = implode(',', array_fill(0, count($ids), '?'));
    $out = [];
    $q1  = $pdo->prepare("SELECT quote_item_id item_id, Order_id, Order_oo, Qty FROM order_track WHERE quote_item_id IN ($ph)");
    $q1->execute($ids);
    foreach ($q1->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['item_id']][(int)$r['Order_id']] = ['Order_id' => (int)$r['Order_id'],
            'Order_oo' => (string)$r['Order_oo'], 'qty' => (int)$r['Qty'], 'src' => 'main'];
    }
    try {
        $q2 = $pdo->prepare("SELECT m.item_id, m.Order_id, ot.Order_oo, ot.Qty
                               FROM order_quote_map m
                               LEFT JOIN order_track ot ON ot.Order_id = m.Order_id
                              WHERE m.item_id IN ($ph)");
        $q2->execute($ids);
        foreach ($q2->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $iid = (int)$r['item_id']; $oid = (int)$r['Order_id'];
            if (!isset($out[$iid][$oid])) {
                $out[$iid][$oid] = ['Order_id' => $oid, 'Order_oo' => (string)$r['Order_oo'],
                                    'qty' => (int)$r['Qty'], 'src' => 'map'];
            } else {
                $out[$iid][$oid]['src'] = 'both';
            }
        }
    } catch (Exception $e) {}   // 分配表還沒建出來（舊環境）＝只看快取欄位
    foreach ($out as $iid => $m) $out[$iid] = array_values($m);
    return $out;
}

/**
 * 階距驗證與正規化（唯一實作）：前端即時驗一次，這裡同規則再驗一次（鐵律8）。
 * 收 [['qty_min'=>,'qty_max'=>,'unit_price'=>, 容差三欄(選填,原樣保留)], ...]，
 * 回傳已依 qty_min 排序、qty_max 補好的陣列；驗不過一律丟例外並講清楚是第幾階、為什麼。
 */
function qsedit_tier_normalize(array $tiers): array
{
    $out = [];
    foreach ($tiers as $i => $t) {
        $no   = $i + 1;
        $qmin = trim((string)($t['qty_min'] ?? ''));
        if ($qmin === '' || !preg_match('/^\d+$/', $qmin)) throw new Exception("第 {$no} 階的「數量下限」請填 0 以上的整數");
        $qmin = (int)$qmin;
        if ($qmin > 999999999) throw new Exception("第 {$no} 階的數量下限超過上限（999,999,999）");

        $qmaxRaw = trim((string)($t['qty_max'] ?? ''));
        $qmax    = null;
        if ($qmaxRaw !== '') {
            if (!preg_match('/^\d+$/', $qmaxRaw)) throw new Exception("第 {$no} 階的「數量上限」請填整數，或留空＝無上限");
            $qmax = (int)$qmaxRaw;
            if ($qmax > 999999999) throw new Exception("第 {$no} 階的數量上限超過上限（999,999,999）");
            if ($qmax < $qmin) throw new Exception("第 {$no} 階的數量上限（{$qmax}）小於下限（{$qmin}）");
        }

        $priceRaw = trim((string)($t['unit_price'] ?? ''));
        if ($priceRaw === '' || !preg_match('/^\d+(\.\d{1,6})?$/', $priceRaw)) {
            throw new Exception("第 {$no} 階的「單價」請填 0 以上的數字（最多 6 位小數）");
        }
        $price = (float)$priceRaw;
        if ($price > 99999999.999999) throw new Exception("第 {$no} 階的單價超過欄位上限");

        $tv = trim((string)($t['tolerance_value'] ?? ''));
        $out[] = [
            'qty_min'    => $qmin,
            'qty_max'    => $qmax,
            'unit_price' => $price,
            'amount'     => round($qmin * $price, 6),
            'tolerance_value' => ($tv !== '' && is_numeric($tv)) ? (float)$tv : null,
            'tolerance_unit'  => in_array(($t['tolerance_unit'] ?? ''), ['%', 'PCS'], true) ? $t['tolerance_unit'] : null,
            'tolerance_note'  => (trim((string)($t['tolerance_note'] ?? '')) !== '')
                                    ? mb_substr(trim((string)$t['tolerance_note']), 0, 200) : null,
        ];
    }
    if (!$out) throw new Exception('至少要有一段階距');
    if (count($out) > 20) throw new Exception('一筆階梯報價最多 20 段階距');

    // 依下限排序後檢查重疊（見上方規則⑵）。排序在驗證之前做，使用者填的順序不必自己排。
    usort($out, fn($a, $b) => $a['qty_min'] <=> $b['qty_min']);
    $n = count($out);
    foreach ($out as $i => $t) {
        $no = $i + 1;
        if ($i < $n - 1) {
            if ($t['qty_max'] === null) {
                throw new Exception("第 {$no} 階（{$t['qty_min']} 起）沒有填數量上限，只有最後一階可以無上限");
            }
            $next = $out[$i + 1];
            if ($t['qty_max'] >= $next['qty_min']) {
                throw new Exception("第 {$no} 階（{$t['qty_min']}～{$t['qty_max']}）與第 " . ($no + 1) .
                                    " 階（{$next['qty_min']} 起）重疊了，同一個訂購量不可以對到兩個單價");
            }
        }
        if ($i > 0 && $t['qty_min'] === $out[$i - 1]['qty_min']) {
            throw new Exception("第 " . ($no - 1) . " 階與第 {$no} 階的數量下限相同（{$t['qty_min']}）");
        }
    }
    return $out;
}

/**
 * 寫入階梯（唯一實作）：把 $keepId 這一列改成階梯項目、$dropIds 那幾列收掉。
 * $dropIds 為空＝只是把單一列轉成階梯／改既有階距，不動任何其他列。
 * 一律在呼叫端的 transaction 內執行。
 */
function qsedit_tier_write(PDO $pdo, int $keepId, array $dropIds, array $tiers,
                           ?string $spec, ?string $unit, ?int $dsid, $userId): array
{
    // 1) 階距：先全刪再整批寫（與報價單管理頁 save 的做法一致）
    // 先記下原本各階（以最小量對應）的議價旗標，重寫後沿用，避免這支編輯功能把逐階議價勾選洗回全部議價
    $oldNego = [];
    try {
        $so = $pdo->prepare("SELECT qty_min, is_nego FROM quotation_item_tier WHERE item_id=?");
        $so->execute([$keepId]);
        foreach ($so->fetchAll(PDO::FETCH_ASSOC) as $r) $oldNego[(string)(float)$r['qty_min']] = (int)$r['is_nego'];
    } catch (PDOException $e) {}
    $pdo->prepare("DELETE FROM quotation_item_tier WHERE item_id=?")->execute([$keepId]);
    $ins = $pdo->prepare("INSERT INTO quotation_item_tier
        (item_id,qty_min,qty_max,unit_price,amount,tolerance_value,tolerance_unit,tolerance_note,sort_order,is_nego)
        VALUES (?,?,?,?,?,?,?,?,?,?)");
    $sum = 0.0;
    foreach ($tiers as $i => $t) {
        $ins->execute([$keepId, $t['qty_min'], $t['qty_max'], $t['unit_price'], $t['amount'],
                       $t['tolerance_value'], $t['tolerance_unit'], $t['tolerance_note'], $i,
                       $oldNego[(string)(float)$t['qty_min']] ?? 1]);
        $sum += (float)$t['amount'];
    }
    // 金額＝各階小計加總（＝報價單管理頁 calculateTotal() 對階梯列的同一套算法）
    $sum = round($sum, 2);
    if ($sum > 9999999999.99) throw new Exception('各階小計加總超過金額欄位上限，請確認數量或單價是否填錯');

    // 2) 主項目：階梯列的數量與單價一律歸零（由各階距決定），金額＝各階小計加總
    $set = "is_tiered=1, quantity=0, unit_price=0, amount=?, updated_at=NOW()";
    $par = [$sum];
    if ($spec !== null) { $set .= ", specification=?"; $par[] = mb_substr($spec, 0, 100); }
    if ($unit !== null) { $set .= ", unit=?";          $par[] = $unit; }
    if ($dsid !== null) { $set .= ", d_setting_d_id=?"; $par[] = $dsid; }
    $par[] = $keepId;
    $pdo->prepare("UPDATE quotation_item SET $set WHERE item_id=?")->execute($par);

    // 3) 被收掉那幾列上的訂單綁定改指到留下來的那一列。
    //    報價→訂單是多對多，**分配表 order_quote_map 才是真相、order_track.quote_item_id 只是
    //    「主要報價」快取**，所以一律走 trace_chain_lib（唯一寫入點），不自己 UPDATE 那兩個欄位。
    //    acc_lib 很大，只有真的要動綁定時才載入。
    $moved = [];
    if ($dropIds) {
        require_once __DIR__ . '/../common/trace_chain_lib.php';
        $dph = implode(',', array_fill(0, count($dropIds), '?'));

        // (a) 受影響的訂單：兩個來源都要看（只有舊欄位、還沒有分配列的那種最容易漏）
        $oq = $pdo->prepare("SELECT Order_id FROM order_track WHERE quote_item_id IN ($dph)");
        $oq->execute($dropIds);
        foreach ($oq->fetchAll(PDO::FETCH_COLUMN) as $oid) $moved[(int)$oid] = true;
        $mq = $pdo->prepare("SELECT Order_id, allocated_qty FROM order_quote_map WHERE item_id IN ($dph)");
        $mq->execute($dropIds);
        $mapRows = $mq->fetchAll(PDO::FETCH_ASSOC);
        foreach ($mapRows as $m) $moved[(int)$m['Order_id']] = true;

        // (b) 只有舊欄位的先補成一列——**一定要在刪項目之前**，tc_seed_order_quote() 會確認
        //     報價項目還存在，晚一步就補不出來，那張訂單的報價綁定會安靜地不見
        foreach (array_keys($moved) as $oid) tc_seed_order_quote($pdo, (int)$oid);

        // (c) 分配表改指到留下來的那一列。UNIQUE(Order_id,item_id)＝同一張訂單本來就同時綁著
        //     本體與某一階時會撞鍵，故先 upsert 目標列（分配量取兩者較大者）再刪來源列
        $mq->execute($dropIds);
        foreach ($mq->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $pdo->prepare("INSERT INTO order_quote_map (Order_id,item_id,allocated_qty,created_by)
                           VALUES (?,?,?,?)
                           ON DUPLICATE KEY UPDATE allocated_qty=GREATEST(allocated_qty, VALUES(allocated_qty))")
                ->execute([(int)$m['Order_id'], $keepId, (int)$m['allocated_qty'], (string)$userId]);
        }
        $pdo->prepare("DELETE FROM order_quote_map WHERE item_id IN ($dph)")->execute($dropIds);

        // (d) 收掉的列：階距（沒有外鍵，要自己刪）→ 項目（製程 map 由外鍵 CASCADE 自動清）
        $pdo->prepare("DELETE FROM quotation_item_tier WHERE item_id IN ($dph)")->execute($dropIds);
        $pdo->prepare("DELETE FROM quotation_item WHERE item_id IN ($dph)")->execute($dropIds);

        // (e) 快取欄位由分配表重算（唯一同步點；主要報價取料號與訂單相同者優先）
        foreach (array_keys($moved) as $oid) {
            tc_sync_order_quote($pdo, (int)$oid, ['user_id' => (string)$userId]);
        }
    }
    return ['amount' => $sum, 'orders' => array_keys($moved)];
}

// ──────────────────────────────────────────────────────────────
// 製程標籤：整組移轉（把一批舊子標籤上的報價單項目全部改成同一個目標子標籤）
// 唯一實作 —— 預覽（merge_process_tags_preview）與實際執行（merge_process_tags_apply）共用同一份規則，
// 兩邊各算一次必定走鐘（鐵律4）。規則：
//   ・process_notes 裡的舊 sub_tag_id 一律換成目標 sub_tag_id，順序保留、重複的只留一個
//     （項目本來就有目標標籤、或同時掛著兩個舊標籤時會自動合併成一個）。
//   ・quotation_item_process_map（攤平後的 process_no）一定要跟著重算——只改 process_notes 的話，
//     下游（訂單追蹤、型態識別、料號製程候選）看到的還是舊製程。
//   ・process_group_type 只在「換完之後整筆項目的標籤都是同一種類型」時才更新；
//     同時掛著兩種類型標籤的項目維持原值不動（比照 move_process_sub_tag 的口徑）。
function qtag_merge_plan(PDO $pdo, array $srcSids, int $tgtSid): array
{
    $srcSids = array_values(array_unique(array_filter(array_map('intval', $srcSids), fn($v) => $v > 0)));
    if (!$srcSids)   throw new Exception('請至少選擇一個要移轉的舊標籤');
    if ($tgtSid <= 0) throw new Exception('請選擇要移轉到哪一個標籤');
    if (in_array($tgtSid, $srcSids, true)) throw new Exception('目標標籤不可以是要移轉的舊標籤之一');
    if (count($srcSids) > 200) throw new Exception('一次最多移轉 200 個標籤');

    $all = $pdo->query("SELECT s.sub_tag_id, s.sub_tag_name, s.group_id, s.is_active, g.group_name, g.group_type
                        FROM quotation_process_sub_tag s
                        JOIN quotation_process_tag_group g ON g.group_id = s.group_id")
               ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    if (!isset($all[$tgtSid]) || !(int)$all[$tgtSid]['is_active']) throw new Exception('目標標籤不存在或已停用');
    foreach ($srcSids as $sid) if (!isset($all[$sid])) throw new Exception('要移轉的標籤（#' . $sid . '）不存在');

    // 標籤 → 連結製程（攤平用）
    $pmap = [];
    foreach ($pdo->query("SELECT sub_tag_id, process_no FROM quotation_process_tag_map ORDER BY sub_tag_id, sort_order") as $r) {
        $pmap[(int)$r['sub_tag_id']][] = (int)$r['process_no'];
    }

    // LEFT JOIN：報價單主檔萬一不見了，項目仍要被移轉，否則舊標籤永遠刪不掉又看不出原因
    $conds = implode(' OR ', array_fill(0, count($srcSids), 'FIND_IN_SET(?, qi.process_notes)'));
    $st = $pdo->prepare("SELECT qi.item_id, qi.quote_id, qi.product_id, qi.specification,
                                qi.process_notes, qi.process_group_type,
                                ql.quote_no, ql.quote_date, ql.client_name
                         FROM quotation_item qi
                         LEFT JOIN quotation_list ql ON ql.quote_id = qi.quote_id
                         WHERE $conds
                         ORDER BY ql.quote_date DESC, ql.quote_no DESC, qi.item_id ASC");
    $st->execute($srcSids);

    $srcSet = array_flip($srcSids);
    $tgtType = $all[$tgtSid]['group_type'];
    $items = []; $typeChanged = 0; $typeSkipped = 0; $mergedDup = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $old = array_values(array_filter(array_map('intval', explode(',', (string)$r['process_notes'])), fn($v) => $v > 0));
        $new = []; $hit = [];
        foreach ($old as $t) {
            if (isset($srcSet[$t])) { $hit[] = $all[$t]['sub_tag_name'] ?? ('#' . $t); $t = $tgtSid; }
            if (!in_array($t, $new, true)) $new[] = $t;
        }
        if ($new === $old) continue;                       // 保險：本來就沒有要改的
        if (count($new) < count($old)) $mergedDup++;       // 併掉重複的標籤

        $types = [];
        foreach ($new as $t) if (isset($all[$t])) $types[$all[$t]['group_type']] = 1;
        $newType = null;
        if (count($types) === 1) {
            $t0 = array_key_first($types);
            if ($t0 !== $r['process_group_type']) { $newType = $t0; $typeChanged++; }
        } elseif (count($types) > 1) { $typeSkipped++; }

        $pnos = [];
        foreach ($new as $t) foreach ($pmap[$t] ?? [] as $pn) if (!in_array($pn, $pnos, true)) $pnos[] = $pn;

        $items[] = [
            'item_id'     => (int)$r['item_id'],
            'quote_id'    => (int)$r['quote_id'],
            'quote_no'    => $r['quote_no'] ?? '',
            'quote_date'  => $r['quote_date'] ?? '',
            'client_name' => $r['client_name'] ?? '',
            'product_id'  => $r['product_id'] ?? '',
            'from_names'  => implode('、', array_values(array_unique($hit))),
            'old_notes'   => implode(',', $old),
            'new_notes'   => implode(',', $new),
            'old_type'    => $r['process_group_type'],
            'new_type'    => $newType,
            'process_nos' => $pnos,
        ];
    }

    $sources = [];
    foreach ($srcSids as $sid) {
        $sources[] = ['sub_tag_id' => $sid, 'sub_tag_name' => $all[$sid]['sub_tag_name'],
                      'group_name' => $all[$sid]['group_name'], 'group_type' => $all[$sid]['group_type']];
    }
    return [
        'items' => $items, 'total' => count($items),
        'type_changed' => $typeChanged, 'type_skipped' => $typeSkipped, 'merged_dup' => $mergedDup,
        'target' => ['sub_tag_id' => $tgtSid, 'sub_tag_name' => $all[$tgtSid]['sub_tag_name'],
                     'group_name' => $all[$tgtSid]['group_name'], 'group_type' => $tgtType],
        'sources' => $sources,
    ];
}

// 回給前端的固定格式（明細一律只給前 $limit 筆，總筆數另外給）
function qtag_merge_out(array $plan, int $limit = 30): array
{
    $rows = [];
    foreach (array_slice($plan['items'], 0, $limit) as $it) {
        $rows[] = ['quote_no' => $it['quote_no'], 'quote_date' => $it['quote_date'],
                   'client_name' => $it['client_name'], 'product_id' => $it['product_id'],
                   'from_names' => $it['from_names'], 'type_change' => $it['new_type']];
    }
    return ['total' => $plan['total'], 'shown' => count($rows), 'rows' => $rows,
            'type_changed' => $plan['type_changed'], 'type_skipped' => $plan['type_skipped'],
            'merged_dup' => $plan['merged_dup'],
            'target' => $plan['target'], 'sources' => $plan['sources']];
}

try {
    switch ($action) {

        case 'get_units':
            $stmtu = $pdo->query("SELECT unit_id, unit_name, unit_symbol FROM stock_units WHERE is_active=1 ORDER BY sort_order ASC, unit_id ASC");
            echo json_encode(['success'=>true, 'units'=>$stmtu->fetchAll(PDO::FETCH_ASSOC)]);
            exit;

        case 'acquire_lock': {
            $qid   = intval($_POST['quote_id'] ?? 0);
            $force = !empty($_POST['force']);
            if (!$qid) { $response = ['success'=>false,'message'=>'缺少 quote_id']; break; }
            $ttl   = 15 * 60; // 15 分鐘
            $uname = $_SESSION['userName'] ?? strval($user_id);
            $sid   = session_id();
            $pdo->beginTransaction();
            $row = $pdo->prepare("SELECT * FROM quotation_edit_lock WHERE quote_id=? FOR UPDATE");
            $row->execute([$qid]);
            $lock = $row->fetch(PDO::FETCH_ASSOC);
            if ($lock) {
                $elapsed = time() - strtotime($lock['locked_at']);
                $isOwner = ($lock['locked_by'] == $user_id || $lock['session_id'] === $sid);
                if ($isOwner || $elapsed > $ttl || $force) {
                    $pdo->prepare("UPDATE quotation_edit_lock SET locked_by=?,locked_name=?,locked_at=NOW(),session_id=? WHERE quote_id=?")->execute([$user_id,$uname,$sid,$qid]);
                    $pdo->commit();
                    $response = ['success'=>true,'acquired'=>true];
                } else {
                    $pdo->commit();
                    $response = ['success'=>false,'acquired'=>false,
                        'locked_name'=>$lock['locked_name'],
                        'elapsed_min'=>intval($elapsed/60),
                        'message'=>"{$lock['locked_name']} 正在編輯此報價單（".intval($elapsed/60)."分鐘前）"];
                }
            } else {
                $pdo->prepare("INSERT INTO quotation_edit_lock (quote_id,locked_by,locked_name,locked_at,session_id) VALUES (?,?,?,NOW(),?)")->execute([$qid,$user_id,$uname,$sid]);
                $pdo->commit();
                $response = ['success'=>true,'acquired'=>true];
            }
            break;
        }

        case 'release_lock': {
            $qid = intval($_POST['quote_id'] ?? 0);
            if ($qid) { try { $pdo->prepare("DELETE FROM quotation_edit_lock WHERE quote_id=? AND (locked_by=? OR session_id=?)")->execute([$qid,$user_id,session_id()]); } catch(Exception $_e){} }
            $response = ['success'=>true];
            break;
        }

        case 'log_client_error': {
            // 前端回報「儲存失敗」（僅供追查網路/防毒問題，只寫 php_error.log，不動資料庫）
            $f = fn($k, $n = 60) => substr(preg_replace('/[\r\n]+/', ' ', (string)($_POST[$k] ?? '')), 0, $n);
            error_log('[QUOTE_CLIENT_FAIL] user=' . $user_id . ' ip=' . ($_SERVER['REMOTE_ADDR'] ?? '') .
                ' kind=' . $f('kind') . ' http=' . $f('http_status', 6) . ' status=' . $f('text_status') .
                ' quote_no=' . $f('quote_no', 20) . ' quote_id=' . $f('quote_id', 12) .
                ' payload_len=' . $f('payload_len', 10) . ' online=' . $f('online', 2) . ' ua=' . $f('ua', 120));
            $response = ['success' => true];
            break;
        }

        case 'heartbeat_lock': {
            $qid = intval($_POST['quote_id'] ?? 0);
            if ($qid) { try { $pdo->prepare("UPDATE quotation_edit_lock SET locked_at=NOW() WHERE quote_id=? AND (locked_by=? OR session_id=?)")->execute([$qid,$user_id,session_id()]); } catch(Exception $_e){} }
            $response = ['success'=>true];
            break;
        }

        case 'get_list':
            $year = $_GET['year'] ?? date('Y');
            $stmt = $pdo->prepare("
                SELECT
                    ql.*,
                    COALESCE(u.user_cname, ql.created_by) AS created_by_name,
                    src.quote_no AS source_quote_no,
                    (SELECT COUNT(*) FROM quotation_item WHERE quote_id = ql.quote_id) AS item_count,
                    (SELECT COUNT(*) FROM quotation_attachments WHERE quote_no = ql.quote_no AND status = 'active') AS attach_count,
                    (SELECT GROUP_CONCAT(CONCAT_WS(' ', product_id, IFNULL(specification,'')) SEPARATOR ' ')
                     FROM quotation_item WHERE quote_id = ql.quote_id) AS search_keywords
                FROM quotation_list ql
                LEFT JOIN user u ON ql.created_by = u.id
                LEFT JOIN quotation_list src ON ql.source_quote_id = src.quote_id
                -- pending_review=1 是「報價單快速轉移」頁尚待確認補件的匯入舊資料，
                -- 還不是正式報價單，任何對外呈現的清單/查詢一律排除（確認轉正後才會出現）
                WHERE YEAR(ql.quote_date) = ? AND ql.pending_review = 0
                ORDER BY ql.quote_date DESC, ql.quote_no DESC
            ");
            $stmt->execute([$year]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            buildItemSummary($pdo, $rows);
            $response = ['success' => true, 'data' => $rows];
            break;

        // 分頁清單：載入時只取一頁（預設 5 筆，依單號新→舊），篩選/翻頁才再向後端要；
        // 舊的 get_list / get_list_all 保持不動（其他呼叫端不受影響）
        case 'get_list_page': {
            $yearRaw = $_GET['year'] ?? date('Y');
            $per     = max(1, min(50, intval($_GET['per'] ?? 5)));
            $page    = max(1, intval($_GET['page'] ?? 1));
            $client  = trim((string)($_GET['client'] ?? ''));
            $kw      = trim((string)($_GET['q'] ?? ''));
            $mode    = (string)($_GET['mode'] ?? '');
            $withMeta = !empty($_GET['meta']);

            $yearSql = ''; $yearPar = [];
            if ($yearRaw !== 'all') { $yearSql = ' AND YEAR(ql.quote_date) = ?'; $yearPar[] = intval($yearRaw); }
            $base = ' FROM quotation_list ql WHERE ql.pending_review = 0' . $yearSql;

            $where = ''; $par = [];
            if ($mode === 'pending')   { $where .= " AND ql.approval_status IN ('pending','rejected')"; }
            elseif ($mode === 'temp')  { $where .= " AND ql.is_temp_save = 1 AND ql.created_by = ?"; $par[] = $user_id; }
            if ($client !== '') {
                if ($client === '（無客戶）') $where .= " AND (ql.client_name IS NULL OR ql.client_name = '')";
                else { $where .= " AND ql.client_name = ?"; $par[] = $client; }
            }
            if ($kw !== '') {
                $like = '%' . str_replace(['\\','%','_'], ['\\\\','\\%','\\_'], $kw) . '%';
                $where .= " AND (ql.quote_no LIKE ? OR ql.note LIKE ? OR ql.internal_note LIKE ?
                    OR EXISTS (SELECT 1 FROM quotation_item qi WHERE qi.quote_id = ql.quote_id
                               AND (qi.product_id LIKE ? OR qi.specification LIKE ?)))";
                array_push($par, $like, $like, $like, $like, $like);
            }

            $cs = $pdo->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(ql.total_amount),0) AS amt" . $base . $where);
            $cs->execute(array_merge($yearPar, $par));
            $agg = $cs->fetch(PDO::FETCH_ASSOC);
            $total = (int)$agg['n'];
            $pages = max(1, (int)ceil($total / $per));
            if ($page > $pages) $page = $pages;
            $off = ($page - 1) * $per;

            $st = $pdo->prepare("
                SELECT ql.*,
                    COALESCE(u.user_cname, ql.created_by) AS created_by_name,
                    src.quote_no AS source_quote_no,
                    (SELECT COUNT(*) FROM quotation_attachments WHERE quote_no = ql.quote_no AND status = 'active') AS attach_count
                FROM quotation_list ql
                LEFT JOIN user u ON ql.created_by = u.id
                LEFT JOIN quotation_list src ON ql.source_quote_id = src.quote_id
                WHERE ql.pending_review = 0" . $yearSql . $where . "
                ORDER BY ql.quote_no DESC
                LIMIT $per OFFSET $off");
            $st->execute(array_merge($yearPar, $par));
            $response = ['success' => true, 'data' => $st->fetchAll(PDO::FETCH_ASSOC),
                         'total' => $total, 'amount' => (float)$agg['amt'],
                         'page' => $page, 'pages' => $pages, 'per' => $per];

            // 徽章張數（待處理／自己的暫存）與客戶下拉選項：只在載入/重整時回傳（meta=1），翻頁不重算
            $m = $pdo->prepare("SELECT
                    SUM(ql.approval_status IN ('pending','rejected')) AS pending_n,
                    SUM(ql.is_temp_save = 1 AND ql.created_by = ?) AS temp_n" . $base);
            $m->execute(array_merge([$user_id], $yearPar));
            $mr = $m->fetch(PDO::FETCH_ASSOC);
            $response['pending_n'] = (int)($mr['pending_n'] ?? 0);
            $response['temp_n']    = (int)($mr['temp_n'] ?? 0);
            if ($withMeta) {
                $c = $pdo->prepare("SELECT COALESCE(NULLIF(ql.client_name,''),'') AS nm,
                        GROUP_CONCAT(DISTINCT NULLIF(ql.client_id,'') SEPARATOR '/') AS ids, COUNT(*) AS cnt" . $base . "
                    GROUP BY nm");
                $c->execute($yearPar);
                $response['clients'] = $c->fetchAll(PDO::FETCH_ASSOC);
            }
            break;
        }

        case 'get_list_all':
            $stmt = $pdo->prepare("
                SELECT
                    ql.*,
                    COALESCE(u.user_cname, ql.created_by) AS created_by_name,
                    src.quote_no AS source_quote_no,
                    (SELECT COUNT(*) FROM quotation_item WHERE quote_id = ql.quote_id) AS item_count,
                    (SELECT COUNT(*) FROM quotation_attachments WHERE quote_no = ql.quote_no AND status = 'active') AS attach_count,
                    (SELECT GROUP_CONCAT(CONCAT_WS(' ', product_id, IFNULL(specification,'')) SEPARATOR ' ')
                     FROM quotation_item WHERE quote_id = ql.quote_id) AS search_keywords
                FROM quotation_list ql
                LEFT JOIN user u ON ql.created_by = u.id
                LEFT JOIN quotation_list src ON ql.source_quote_id = src.quote_id
                -- pending_review=1 是「報價單快速轉移」頁尚待確認補件的匯入舊資料，
                -- 還不是正式報價單，任何對外呈現的清單/查詢一律排除（確認轉正後才會出現）
                WHERE ql.pending_review = 0
                ORDER BY ql.quote_date DESC, ql.quote_no DESC
            ");
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            buildItemSummary($pdo, $rows);
            $response = ['success' => true, 'data' => $rows];
            break;

        case 'get_detail':
            $quote_id = intval($_GET['quote_id'] ?? 0);
            if (!$quote_id) throw new Exception('Invalid ID.');
            $stmt = $pdo->prepare("
                SELECT ql.*,
                    COALESCE(u1.user_cname, ql.created_by) AS created_by_name,
                    COALESCE(u2.user_cname, ql.updated_by) AS updated_by_name
                FROM quotation_list ql
                LEFT JOIN user u1 ON u1.id = ql.created_by
                LEFT JOIN user u2 ON u2.id = ql.updated_by
                WHERE ql.quote_id = ?
            ");
            $stmt->execute([$quote_id]);
            $main = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$main) throw new Exception('Quotation not found.');
            $main['items'] = fetchItemsWithTiers($pdo, $quote_id);
            // 最新一筆簽核紀錄（審核意見／駁回原因等只在檢視/編輯顯示，不放進 get_print_data）
            $main['latest_approval'] = eg_approval_latest($pdo, 'quotation', $quote_id);
            $response = ['success' => true, 'data' => $main];
            break;

        // ── 自動排序按鈕：依前端排好的順序直接改資料庫排序號碼（只動 quotation_item.sort_order，
        //    不碰 quotation_list.updated_at，避免觸發樂觀鎖誤判衝突）──
        case 'save_item_sort': {
            $quote_id = intval($_POST['quote_id'] ?? 0);
            if (!$quote_id) throw new Exception('缺少 quote_id');
            $item_ids = json_decode($_POST['item_ids'] ?? '[]', true);
            if (!is_array($item_ids) || empty($item_ids)) throw new Exception('缺少排序項目');

            // 只接受屬於該報價單的 item_id
            $chk = $pdo->prepare("SELECT item_id FROM quotation_item WHERE quote_id=?");
            $chk->execute([$quote_id]);
            $own_ids = array_map('intval', $chk->fetchAll(PDO::FETCH_COLUMN));

            $pdo->beginTransaction();
            $upd = $pdo->prepare("UPDATE quotation_item SET sort_order=? WHERE item_id=? AND quote_id=?");
            $pos = 0;
            foreach ($item_ids as $iid) {
                $iid = intval($iid);
                if (!in_array($iid, $own_ids)) continue;
                $pos++;
                $upd->execute([$pos, $iid, $quote_id]);
            }
            $pdo->commit();
            $response = ['success' => true, 'updated' => $pos];
            break;
        }

        case 'save':
            $data = json_decode($_POST['data'], true);
            if (json_last_error() !== JSON_ERROR_NONE) throw new Exception('Invalid data format.');

            // 相容舊表：補加欄位（失敗代表已存在，忽略）
            try { $pdo->exec("ALTER TABLE quotation_list ADD COLUMN inquiry_no VARCHAR(50) NULL COMMENT '客戶詢價編號' AFTER client_name"); } catch(PDOException $e){}
            try { $pdo->exec("ALTER TABLE quotation_list ADD COLUMN client_id CHAR(11) NULL COMMENT '客戶編號' AFTER client_name"); } catch(PDOException $e){}
            try { $pdo->exec("ALTER TABLE quotation_list ADD COLUMN contact_id INT NULL COMMENT '聯絡人主鍵' AFTER client_id"); } catch(PDOException $e){}
            try { $pdo->exec("ALTER TABLE quotation_list ADD COLUMN is_draft TINYINT(1) NOT NULL DEFAULT 0 COMMENT '草稿：必備附件缺漏仍執意儲存=1，補齊後儲存自動歸0'"); } catch(PDOException $e){}
            try { $pdo->exec("ALTER TABLE quotation_list ADD COLUMN is_temp_save TINYINT(1) NOT NULL DEFAULT 0 COMMENT '暫存：內容尚未填完仍先存檔=1，之後按正式儲存會自動歸0'"); } catch(PDOException $e){}

            $quote_id = intval($data['quote_id'] ?? 0) ?: null;
            $items    = $data['items'] ?? [];

            // ── 報價項目上限（與前端 MAX_QUOTE_ITEMS 一致）──
            $validItemCnt = 0;
            foreach ($items as $it0) { if (!empty($it0['product_id'])) $validItemCnt++; }
            if ($validItemCnt > 30) throw new Exception('報價項目最多 30 筆料號，目前 ' . $validItemCnt . ' 筆。');

            // ── 必備附件完整性僅供資訊回報，不覆蓋使用者的存草稿/存正式選擇 ──
            // 「缺附件時選草稿或正式」本身就是使用者在前端對話框已做的明確選擇，伺服器不應該再自動打回草稿
            // （這點與草稿本身仍禁止列印、正式單缺附件一樣可送審的既有政策一致）。
            // 議價單豁免必備附件檢查（既有政策，見 quotation_binding 相關定案），一律視為完整
            $isNegotiation = !empty($data['is_negotiation']) ? 1 : 0;
            $submittedProductIds = array_values(array_filter(array_map(function($it) { return $it['product_id'] ?? ''; }, $items)));
            $missingAttach = $isNegotiation ? [] : eg_quotation_missing_required_attach($pdo, (string)($data['quote_no'] ?? ''), $submittedProductIds);
            $forcedDraft = false;
            $finalIsDraft = !empty($data['is_draft']) ? 1 : 0;
            $isTempSave   = !empty($data['is_temp_save']) ? 1 : 0; // 暫存：內容不完整也允許先存檔，簽核流程一律不啟動

            // ── 主管簽核狀態轉場（比照本次定案規則）：草稿一律 none；有簽核權限者自己送等於自己核准免審；
            //    非草稿且原本是 approved → 內容變了自動打回 pending 重審；原本 rejected → 維持不自動重送；
            //    原本 none/pending → 送審或維持等待中，不重複通知 ──
            $oldApprovalStatus = 'none';
            if ($quote_id) {
                $oaSt = $pdo->prepare("SELECT approval_status FROM quotation_list WHERE quote_id=?");
                $oaSt->execute([$quote_id]);
                $oldApprovalStatus = $oaSt->fetchColumn() ?: 'none';
            }
            $signerName   = eg_quotation_current_user_name($pdo, $user_id);
            $userCanSign  = eg_quotation_user_can_sign($pdo, $user_id);
            $newApprovalStatus = 'none';
            $newApprovedBy = null; $newApprovedByName = null; $newApprovedAt = null;
            $needSubmitPending = false;
            if ($finalIsDraft || $isTempSave) {
                $newApprovalStatus = 'none';
            } elseif ($userCanSign) {
                $newApprovalStatus = 'approved';
                $newApprovedBy = $user_id; $newApprovedByName = $signerName; $newApprovedAt = date('Y-m-d H:i:s');
            } elseif ($oldApprovalStatus === 'rejected') {
                $newApprovalStatus = 'rejected';
            } elseif ($oldApprovalStatus === 'pending') {
                $newApprovalStatus = 'pending';
            } else {
                $newApprovalStatus = 'pending';
                $needSubmitPending = true;
            }

            // ── 新增時：取得 MySQL 層級的 Advisory Lock 序列化流水號，防多人碰撞 ──
            $pfx9     = null;
            $lockName = null;
            if (!$quote_id) {
                $qno = $data['quote_no'] ?? '';
                if (strlen($qno) >= 9 && substr($qno, 0, 2) === 'OP') {
                    $pfx9     = substr($qno, 0, 9);
                    $lockName = 'qno_' . preg_replace('/[^A-Za-z0-9]/', '', $pfx9);
                    $pdo->query("SELECT GET_LOCK('{$lockName}', 30)");
                }
            }

            // 自動建立鎖定資料表（首次執行）
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS quotation_edit_lock (
                quote_id     INT NOT NULL,
                locked_by    INT NOT NULL,
                locked_name  VARCHAR(60) NOT NULL DEFAULT '',
                locked_at    DATETIME NOT NULL,
                session_id   VARCHAR(128) NOT NULL DEFAULT '',
                PRIMARY KEY (quote_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch(Exception $_e){}

            $pdo->beginTransaction();

            // 1. 主單
            $mf = [
                'quote_no'       => $data['quote_no'],
                'quote_date'     => $data['quote_date'],
                'valid_until'    => empty($data['valid_until']) ? null : $data['valid_until'],
                'client_name'    => $data['client_name'],
                'client_id'      => trim($data['client_id'] ?? '') ?: null,
                'contact_id'     => intval($data['contact_id'] ?? 0) ?: null,
                'inquiry_no'     => trim($data['inquiry_no'] ?? '') ?: null,
                'currency'       => $data['currency'],
                'exchange_rate'  => $data['exchange_rate'],
                'total_amount'   => $data['total_amount'],
                'note'           => $data['note'],
                'is_negotiation' => $isNegotiation,
                'is_draft'       => $finalIsDraft,
                'is_temp_save'   => $isTempSave,
                'approval_status'  => $newApprovalStatus,
                'approved_by'      => $newApprovedBy,
                'approved_by_name' => $newApprovedByName,
                'approved_at'      => $newApprovedAt,
            ];
            // 本單備註：沒送這個欄位（舊版前端）＝不動；送了（含空字串）才寫入
            $hasInternalNote = array_key_exists('internal_note', $data);
            if ($hasInternalNote) {
                $mf['internal_note'] = mb_substr(trim((string)$data['internal_note']), 0, 500) ?: null;
            }
            if ($quote_id) {
                // ── 樂觀鎖：如果資料在讀取後被其他人修改，提示衝突並回傳差異 ──
                $last_ua = trim($data['last_updated_at'] ?? '');
                if ($last_ua) {
                    $cur_ua = $pdo->prepare("SELECT ql.*, u.user_cname AS updated_by_name FROM quotation_list ql LEFT JOIN user u ON u.id=ql.updated_by WHERE ql.quote_id=? FOR UPDATE");
                    $cur_ua->execute([$quote_id]);
                    $db_row = $cur_ua->fetch(PDO::FETCH_ASSOC) ?: [];
                    $db_ua  = trim((string)($db_row['updated_at'] ?? ''));
                    if ($db_ua && $db_ua !== $last_ua) {
                        $pdo->rollBack();
                        $fieldMap = ['quote_date'=>'報價日期','client_name'=>'客戶','note'=>'備註','is_negotiation'=>'議價','currency'=>'幣別','exchange_rate'=>'匯率','valid_until'=>'有效日期','is_draft'=>'草稿','is_temp_save'=>'暫存'];
                        $diffs = [];
                        foreach ($fieldMap as $fk => $flabel) {
                            $ov = (string)($db_row[$fk] ?? '');
                            $nv = (string)($mf[$fk] ?? '');
                            if ($ov !== $nv) $diffs[] = "【{$flabel}】{$ov} → {$nv}";
                        }
                        if ($lockName) @$pdo->query("SELECT RELEASE_LOCK('{$lockName}')");
                        $response = ['success'=>false, 'code'=>'CONFLICT',
                            'message'=>'此報價單已被他人修改，是否仍要覆蓋儲存？',
                            'modifier'=>$db_row['updated_by_name'] ?? '',
                            'diffs'=>$diffs];
                        break;
                    }
                }
                // ── 記錄修改日誌（只記錄有變化的欄位，保留最近 100 筆）──
                try {
                    $oldQ = $pdo->prepare("SELECT * FROM quotation_list WHERE quote_id=?");
                    $oldQ->execute([$quote_id]);
                    $oldRow = $oldQ->fetch(PDO::FETCH_ASSOC) ?: [];
                    $trackFields = ['quote_date','valid_until','client_name','client_id','inquiry_no','currency','exchange_rate','total_amount','note','is_negotiation','is_draft','is_temp_save'];
                    if ($hasInternalNote) $trackFields[] = 'internal_note';
                    $diffArr = []; $summaryParts = [];
                    foreach ($trackFields as $fk) {
                        $ov = (string)($oldRow[$fk] ?? ''); $nv = (string)($mf[$fk] ?? '');
                        if ($ov !== $nv) { $diffArr[$fk] = ['from'=>$ov,'to'=>$nv]; $summaryParts[] = $fk; }
                    }
                    if ($diffArr) {
                        $pdo->prepare("INSERT INTO quotation_change_log (quote_id,changed_by,changed_at,summary,diff_json) VALUES (?,?,NOW(),?,?)")
                            ->execute([$quote_id, $user_id, implode('、',$summaryParts), json_encode($diffArr,JSON_UNESCAPED_UNICODE)]);
                        // 保留最近 100 筆，刪除超出的舊紀錄
                        $pdo->prepare("DELETE FROM quotation_change_log WHERE quote_id=? AND log_id NOT IN (SELECT lid FROM (SELECT log_id AS lid FROM quotation_change_log WHERE quote_id=? ORDER BY log_id DESC LIMIT 100) t)")
                            ->execute([$quote_id, $quote_id]);
                    }
                } catch(Exception $_cle){}
                $mf['updated_by'] = $user_id;
                $mf['quote_id']   = $quote_id;
                $pdo->prepare("UPDATE quotation_list SET " . ($hasInternalNote ? "internal_note=:internal_note," : "") . "quote_no=:quote_no,quote_date=:quote_date,valid_until=:valid_until,client_name=:client_name,client_id=:client_id,contact_id=:contact_id,inquiry_no=:inquiry_no,currency=:currency,exchange_rate=:exchange_rate,total_amount=:total_amount,note=:note,is_negotiation=:is_negotiation,is_draft=:is_draft,is_temp_save=:is_temp_save,approval_status=:approval_status,approved_by=:approved_by,approved_by_name=:approved_by_name,approved_at=:approved_at,updated_by=:updated_by,updated_at=NOW() WHERE quote_id=:quote_id")->execute($mf);
            } else {
                // ── INSERT: Advisory Lock 已持有，直接取最新流水號（不需 FOR UPDATE）──
                if ($pfx9) {
                    $sl = $pdo->prepare("SELECT quote_no FROM quotation_list WHERE quote_no LIKE ? ORDER BY quote_no DESC LIMIT 1");
                    $sl->execute([$pfx9 . '%']);
                    $last_no = $sl->fetchColumn();
                    $serial  = $last_no ? ((int)substr($last_no, -3) + 1) : 1;
                    $mf['quote_no'] = $pfx9 . str_pad($serial, 3, '0', STR_PAD_LEFT);
                }
                $mf['created_by']      = $user_id;
                $mf['source_quote_id'] = intval($data['source_quote_id'] ?? 0) ?: null;
                $pdo->prepare("INSERT INTO quotation_list (" . ($hasInternalNote ? "internal_note," : "") . "quote_no,quote_date,valid_until,client_name,client_id,contact_id,inquiry_no,currency,exchange_rate,total_amount,note,is_negotiation,is_draft,is_temp_save,approval_status,approved_by,approved_by_name,approved_at,created_by,source_quote_id,created_at) VALUES (" . ($hasInternalNote ? ":internal_note," : "") . ":quote_no,:quote_date,:valid_until,:client_name,:client_id,:contact_id,:inquiry_no,:currency,:exchange_rate,:total_amount,:note,:is_negotiation,:is_draft,:is_temp_save,:approval_status,:approved_by,:approved_by_name,:approved_at,:created_by,:source_quote_id,NOW())")->execute($mf);
                $quote_id = (int)$pdo->lastInsertId();
            }

            /* 報價審查四欄：有送才寫（舊版畫面沒送就不動，不會把已填的洗掉）；有變更才蓋登錄時間與人員 */
            if (array_key_exists('can_process', $data)) {
                $rv = [
                    in_array($data['can_process'], ['yes', 'no'], true) ? $data['can_process'] : null,
                    in_array($data['fixture_type'] ?? '', ['std', 'special'], true) ? $data['fixture_type'] : null,
                    preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($data['review_date'] ?? '')) ? $data['review_date'] : null,
                    trim((string)($data['reviewer_name'] ?? '')) !== '' ? mb_substr(trim((string)$data['reviewer_name']), 0, 50) : null,
                ];
                $cur = $pdo->prepare("SELECT can_process, fixture_type, review_date, reviewer_name FROM quotation_list WHERE quote_id=?");
                $cur->execute([$quote_id]);
                if (array_values((array)$cur->fetch(PDO::FETCH_ASSOC)) !== $rv) {
                    $pdo->prepare("UPDATE quotation_list SET can_process=?, fixture_type=?, review_date=?, reviewer_name=?,
                                          review_input_at=NOW(), review_input_by=? WHERE quote_id=?")
                        ->execute(array_merge($rv, [mb_substr((string)($_SESSION['userName'] ?? $user_id), 0, 50), $quote_id]));
                }
            }

            // 2. 取現有 item_ids
            $stmt_eid = $pdo->prepare("SELECT item_id FROM quotation_item WHERE quote_id=?");
            $stmt_eid->execute([$quote_id]);
            $existing_ids  = $stmt_eid->fetchAll(PDO::FETCH_COLUMN);
            $submitted_ids = [];
            // 本次提交中明確帶 item_id 的集合（防止無 item_id 的新列搶走其他列的既有明細）
            $explicit_ids = [];
            foreach ($items as $it0) {
                $eid0 = intval($it0['item_id'] ?? 0);
                if ($eid0) $explicit_ids[] = $eid0;
            }

            $sort_pos = 0; // 依前端送出的列順序寫入排序號碼（存檔順序=列印順序）
            foreach ($items as $item) {
                if (empty($item['product_id'])) continue;
                $sort_pos++;

                $item_id   = intval($item['item_id'] ?? 0) ?: null;
                $is_tiered = !empty($item['is_tiered']) ? 1 : 0;

                if (!$item_id) {
                    // 同料號可有多列（不同製程）：只認「未被本次其他列占用」的既有明細；
                    // 舊寫法直接抓第一筆同料號明細來 UPDATE，會把新列蓋到既有列上，
                    // 造成儲存後筆數不增、舊列資料被覆蓋（2026-07-14 修正）
                    $sf = $pdo->prepare("SELECT item_id FROM quotation_item WHERE quote_id=? AND product_id=? ORDER BY item_id");
                    $sf->execute([$quote_id, $item['product_id']]);
                    foreach ($sf->fetchAll(PDO::FETCH_COLUMN) as $cand) {
                        $cand = intval($cand);
                        if (!in_array($cand, $explicit_ids) && !in_array($cand, $submitted_ids)) {
                            $item_id = $cand;
                            break;
                        }
                    }
                }

                $if = [
                    'quote_id'           => $quote_id,
                    'product_id'         => $item['product_id'],
                    'd_setting_d_id'     => !empty($item['d_setting_d_id']) ? intval($item['d_setting_d_id']) : null,
                    'specification'      => $item['specification']      ?? '',
                    'quantity'           => $item['quantity']           ?? 0,
                    'unit'               => $item['unit']               ?? 'PCS',
                    'unit_price'         => $item['unit_price']         ?? 0,
                    'amount'             => $item['amount']             ?? 0,
                    'process_group_type' => $item['process_group_type'] ?? 'single_process',
                    'process_notes'      => $item['process_notes']      ?? '',
                    'is_tiered'          => $is_tiered,
                    'show_bom'           => !empty($item['show_bom']) ? 1 : 0,
                    // 階層式規則：未勾「顯示」時「列印」一律歸零
                    'print_bom'          => (!empty($item['show_bom']) && !empty($item['print_bom'])) ? 1 : 0,
                    'sort_order'         => $sort_pos,
                    // 沒送 is_nego（舊前端）＝預設 1，與舊行為一致
                    'is_nego'            => (array_key_exists('is_nego', $item) && !$item['is_nego']) ? 0 : 1,
                ];

                if ($item_id && in_array($item_id, $existing_ids)) {
                    $submitted_ids[] = $item_id;
                    $if['item_id'] = $item_id;
                    $pdo->prepare("UPDATE quotation_item SET quote_id=:quote_id,product_id=:product_id,d_setting_d_id=:d_setting_d_id,specification=:specification,quantity=:quantity,unit=:unit,unit_price=:unit_price,amount=:amount,process_group_type=:process_group_type,process_notes=:process_notes,is_tiered=:is_tiered,show_bom=:show_bom,print_bom=:print_bom,sort_order=:sort_order,is_nego=:is_nego,updated_at=NOW() WHERE item_id=:item_id")->execute($if);
                } else {
                    $pdo->prepare("INSERT INTO quotation_item (quote_id,product_id,d_setting_d_id,specification,quantity,unit,unit_price,amount,process_group_type,process_notes,is_tiered,show_bom,print_bom,sort_order,is_nego) VALUES (:quote_id,:product_id,:d_setting_d_id,:specification,:quantity,:unit,:unit_price,:amount,:process_group_type,:process_notes,:is_tiered,:show_bom,:print_bom,:sort_order,:is_nego)")->execute($if);
                    $item_id = (int)$pdo->lastInsertId();
                }
                $submitted_ids[] = $item_id;

                // 3. 製程 map
                $pdo->prepare("DELETE FROM quotation_item_process_map WHERE quotation_item_id=?")->execute([$item_id]);
                if (!empty($item['processes'])) {
                    $ins_map = $pdo->prepare("INSERT INTO quotation_item_process_map (quotation_item_id,process_no) VALUES (?,?)");
                    foreach (explode(',', $item['processes']) as $pno) {
                        if (is_numeric(trim($pno))) $ins_map->execute([$item_id, trim($pno)]);
                    }
                }

                // 4. Tiers：先全刪再整批 insert
                $pdo->prepare("DELETE FROM quotation_item_tier WHERE item_id=?")->execute([$item_id]);
                if ($is_tiered && !empty($item['tiers'])) {
                    $ins_t = $pdo->prepare("INSERT INTO quotation_item_tier (item_id,qty_min,qty_max,unit_price,amount,tolerance_value,tolerance_unit,tolerance_note,sort_order,is_nego) VALUES (?,?,?,?,?,?,?,?,?,?)");
                    foreach ($item['tiers'] as $idx => $tier) {
                        // 沒送 is_nego（舊前端）＝預設 1
                        $tNego  = (array_key_exists('is_nego', $tier) && !$tier['is_nego']) ? 0 : 1;
                        $qmin   = intval(round(floatval($tier['qty_min'] ?? 1))); // ★ 整數
                        $qmax   = (isset($tier['qty_max']) && $tier['qty_max'] !== '' && $tier['qty_max'] !== null)
                                    ? intval(round(floatval($tier['qty_max']))) : null;      // ★ 整數
                        $tprice = floatval($tier['unit_price'] ?? 0);
                        $tamount= $qmin * $tprice;
                        $tv     = (isset($tier['tolerance_value']) && $tier['tolerance_value'] !== '') ? floatval($tier['tolerance_value']) : null;
                        $tu     = in_array($tier['tolerance_unit'] ?? '', ['%','PCS']) ? $tier['tolerance_unit'] : null;
                        $tn     = trim($tier['tolerance_note'] ?? '') ?: null;
                        $ins_t->execute([$item_id, $qmin, $qmax, $tprice, $tamount, $tv, $tu, $tn, $idx, $tNego]);
                    }
                }
            }

            // 5. 刪除已移除的 items（CASCADE 自動清 tiers/process_map）
            $to_del = array_diff($existing_ids, $submitted_ids);
            if ($to_del) {
                $ph = implode(',', array_fill(0, count($to_del), '?'));
                $pdo->prepare("DELETE FROM quotation_item WHERE item_id IN ($ph)")->execute(array_values($to_del));
            }

            // 6. 簽核紀錄（approval_record）留痕：送審通知 或 自己簽自己免審的稽核紀錄
            if ($needSubmitPending) {
                $newApprovalId = eg_approval_submit($pdo, 'quotation', $quote_id, 'manager', $user_id, $signerName);
                $leId = eg_quotation_notify_approval($pdo, $quote_id, $mf['quote_no'], $user_id, $signerName);
                if ($leId) eg_approval_set_live_event($pdo, $newApprovalId, $leId);
            } elseif ($newApprovalStatus === 'approved' && $newApprovedBy === $user_id) {
                $selfApprovalId = eg_approval_submit($pdo, 'quotation', $quote_id, 'manager', $user_id, $signerName);
                eg_approval_decide($pdo, $selfApprovalId, $user_id, $signerName, 'approved', null);
            }

            // 7. 附件轉正式：存檔/存草稿後，把此報價單的暫存(temp)附件一律轉為正式(active)並解除自動清除。
            //    存檔前上傳的附件只是暫存、對外不可見；存檔才「正式上傳」。補件重審是獨立流程，不走這裡。
            try {
                $pdo->prepare("UPDATE quotation_attachments SET status='active', expire_at=NULL WHERE quote_no=? AND status='temp'")
                    ->execute([$mf['quote_no']]);
            } catch (Exception $_e) {}

            $pdo->commit();
            if ($lockName) @$pdo->query("SELECT RELEASE_LOCK('{$lockName}')");

            // 存檔後若已不是待審（自己簽自己→自動核准、或退回草稿→none），必須結束該單既有的待簽核通知——
            // 否則其他簽核者的置頂欄會永遠掛著已審完的通知（漏洞：先前只有核准/駁回按鈕那條路才關通知）
            if ($newApprovalStatus !== 'pending') {
                eg_quotation_close_approval_notice($pdo, $quote_id, $user_id);
            }

            $response = ['success' => true, 'message' => $isTempSave ? '已暫存，內容尚未完整，可稍後繼續填寫。' : '報價單儲存成功。',
                         'new_id' => $quote_id, 'quote_no' => $mf['quote_no'],
                         'forced_draft' => $forcedDraft,
                         'missing_attach_count' => count($missingAttach),
                         'approval_status' => $newApprovalStatus];
            break;

        // ── 主管簽核：核准／駁回 ──
        case 'quotation_approval_decide': {
            $quote_id = intval($_POST['quote_id'] ?? 0);
            $decision = $_POST['decision'] ?? '';
            $note     = trim($_POST['note'] ?? '');
            if (!$quote_id) throw new Exception('缺少報價單ID');
            if (!in_array($decision, ['approved', 'rejected'], true)) throw new Exception('無效的簽核決定');
            if ($decision === 'rejected' && $note === '') throw new Exception('駁回必須填寫原因');
            if (!eg_quotation_user_can_sign($pdo, $user_id)) throw new Exception('您沒有簽核報價單的權限');

            $rec = eg_approval_latest($pdo, 'quotation', $quote_id);
            if (!$rec || $rec['status'] !== 'pending') {
                throw new Exception($rec ? ('此單目前狀態非待審核（' . $rec['status'] . '），無法簽核') : '找不到此單的待審核紀錄');
            }

            $signerName = eg_quotation_current_user_name($pdo, $user_id);
            $pdo->beginTransaction();
            $result = eg_approval_decide($pdo, (int)$rec['id'], $user_id, $signerName, $decision, $note ?: null);
            if (!$result['success']) {
                $pdo->rollBack();
                $response = ['success' => false, 'message' => $result['message']];
                break;
            }

            $quoteRow = $pdo->prepare("SELECT quote_no FROM quotation_list WHERE quote_id=?");
            $quoteRow->execute([$quote_id]);
            $quoteNo = (string)$quoteRow->fetchColumn();

            if ($decision === 'approved') {
                $pdo->prepare("UPDATE quotation_list SET approval_status='approved', approved_by=?, approved_by_name=?, approved_at=NOW() WHERE quote_id=?")
                    ->execute([$user_id, $signerName, $quote_id]);
            } else {
                $pdo->prepare("UPDATE quotation_list SET approval_status='rejected', approved_by=NULL, approved_by_name=NULL, approved_at=NULL WHERE quote_id=?")
                    ->execute([$quote_id]);
            }
            $pdo->commit();

            // 通知：結束原本的待簽核通知、通知原送審人結果（失敗不影響本次操作結果）
            eg_quotation_close_approval_notice($pdo, $quote_id, $user_id);
            eg_quotation_notify_result($pdo, $quote_id, $quoteNo, (int)$rec['submitted_by'], $signerName, $decision, $note ?: null);

            $response = ['success' => true, 'message' => $decision === 'approved' ? '已核准' : '已駁回', 'approval_status' => $decision];
            break;
        }

        // ── 主管簽核：批次核准（只做「核准」；駁回需逐張填原因，不開放批次）──
        // 每張各自一個交易、各自走與單張核准完全相同的檢查與寫入，失敗的不影響其他張，結果逐張回報。
        case 'quotation_approval_batch': {
            $ids = json_decode((string)($_POST['quote_ids'] ?? '[]'), true);
            $note = trim($_POST['note'] ?? '');
            if (!is_array($ids)) throw new Exception('參數錯誤');
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
            if (!$ids) throw new Exception('請先勾選要核准的報價單');
            if (count($ids) > 100) throw new Exception('一次最多批次核准 100 張');
            if (!eg_quotation_user_can_sign($pdo, $user_id)) throw new Exception('您沒有簽核報價單的權限');

            $signerName = eg_quotation_current_user_name($pdo, $user_id);
            $okList = []; $failList = [];
            foreach ($ids as $qid) {
                $quoteNo = '';
                try {
                    $qs = $pdo->prepare("SELECT quote_no FROM quotation_list WHERE quote_id=?");
                    $qs->execute([$qid]);
                    $quoteNo = (string)$qs->fetchColumn();
                    $rec = eg_approval_latest($pdo, 'quotation', $qid);
                    if (!$rec || $rec['status'] !== 'pending') {
                        throw new Exception('目前狀態非待審核，已略過');
                    }
                    $pdo->beginTransaction();
                    $result = eg_approval_decide($pdo, (int)$rec['id'], $user_id, $signerName, 'approved', $note ?: null);
                    if (!$result['success']) {
                        $pdo->rollBack();
                        throw new Exception($result['message'] ?: '核准失敗');
                    }
                    $pdo->prepare("UPDATE quotation_list SET approval_status='approved', approved_by=?, approved_by_name=?, approved_at=NOW() WHERE quote_id=?")
                        ->execute([$user_id, $signerName, $qid]);
                    $pdo->commit();
                    try {
                        eg_quotation_close_approval_notice($pdo, $qid, $user_id);
                        eg_quotation_notify_result($pdo, $qid, $quoteNo, (int)$rec['submitted_by'], $signerName, 'approved', $note ?: null);
                    } catch (Throwable $ne) { /* 通知失敗不影響核准結果 */ }
                    $okList[] = ['quote_id' => $qid, 'quote_no' => $quoteNo];
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $failList[] = ['quote_id' => $qid, 'quote_no' => $quoteNo, 'message' => $e->getMessage()];
                }
            }
            $response = ['success' => true, 'ok' => $okList, 'fail' => $failList,
                         'message' => '已核准 ' . count($okList) . ' 張' . ($failList ? '，' . count($failList) . ' 張未處理' : '')];
            break;
        }

        // ── 主管簽核：駁回後手動重新送出審核 ──
        case 'quotation_resubmit_approval': {
            $quote_id = intval($_POST['quote_id'] ?? 0);
            if (!$quote_id) throw new Exception('缺少報價單ID');

            $rec = eg_approval_latest($pdo, 'quotation', $quote_id);
            if (!$rec || $rec['status'] !== 'rejected') {
                throw new Exception('此單目前不是「已駁回」狀態，無法重新送出審核');
            }

            $quoteRow = $pdo->prepare("SELECT quote_no, is_draft FROM quotation_list WHERE quote_id=?");
            $quoteRow->execute([$quote_id]);
            $quoteRow2 = $quoteRow->fetch(PDO::FETCH_ASSOC);
            if (!$quoteRow2) throw new Exception('找不到此報價單');
            if (!empty($quoteRow2['is_draft'])) throw new Exception('草稿不可送審，請先存為正式報價單');

            $signerName = eg_quotation_current_user_name($pdo, $user_id);
            $pdo->beginTransaction();
            $newApprovalId = eg_approval_submit($pdo, 'quotation', $quote_id, 'manager', $user_id, $signerName);
            $pdo->prepare("UPDATE quotation_list SET approval_status='pending', approved_by=NULL, approved_by_name=NULL, approved_at=NULL WHERE quote_id=?")
                ->execute([$quote_id]);
            $pdo->commit();

            $leId = eg_quotation_notify_approval($pdo, $quote_id, $quoteRow2['quote_no'], $user_id, $signerName);
            if ($leId) eg_approval_set_live_event($pdo, $newApprovalId, $leId);

            $response = ['success' => true, 'message' => '已重新送出審核'];
            break;
        }

        // ── 複製報價單（完整深層複製，含 items / process_map / tiers）──
        case 'clone':
            $source_id = intval($_POST['source_quote_id'] ?? 0);
            if (!$source_id) throw new Exception('Invalid source ID.');

            $pdo->beginTransaction();

            // 1. 取來源主單
            $src = $pdo->prepare("SELECT * FROM quotation_list WHERE quote_id=?");
            $src->execute([$source_id]);
            $src_main = $src->fetch(PDO::FETCH_ASSOC);
            if (!$src_main) throw new Exception('來源報價單不存在。');

            // 2. 產生新單號
            $roc_year = date('Y') - 1911;
            $prefix   = 'OP' . $roc_year . date('md');
            $stmt_no  = $pdo->prepare("SELECT quote_no FROM quotation_list WHERE quote_no LIKE ? ORDER BY quote_no DESC LIMIT 1");
            $stmt_no->execute(["$prefix%"]);
            $last_no  = $stmt_no->fetchColumn();
            $serial   = $last_no ? ((int)substr($last_no, -3) + 1) : 1;
            $new_no   = $prefix . str_pad($serial, 3, '0', STR_PAD_LEFT);

            // 3. 插入新主單（今天日期，來源記錄）
            $pdo->prepare("
                INSERT INTO quotation_list
                    (quote_no, quote_date, valid_until, client_name, currency, exchange_rate,
                     total_amount, note, created_by, source_quote_id, created_at)
                VALUES (?, CURDATE(), ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ")->execute([
                $new_no,
                $src_main['valid_until'],
                $src_main['client_name'],
                $src_main['currency'],
                $src_main['exchange_rate'],
                $src_main['total_amount'],
                $src_main['note'],
                $user_id,
                $source_id,
            ]);
            $new_quote_id = (int)$pdo->lastInsertId();

            // 4. 複製所有 items（含 process_map 和 tiers）
            $src_items = fetchItemsWithTiers($pdo, $source_id);
            $ins_item  = $pdo->prepare("
                INSERT INTO quotation_item
                    (quote_id,product_id,specification,quantity,unit_price,amount,
                     process_group_type,process_notes,is_tiered,show_bom,print_bom,sort_order,is_nego)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)
            ");
            $ins_map  = $pdo->prepare("INSERT INTO quotation_item_process_map (quotation_item_id,process_no) VALUES (?,?)");
            $ins_tier = $pdo->prepare("
                INSERT INTO quotation_item_tier
                    (item_id,qty_min,qty_max,unit_price,amount,
                     tolerance_value,tolerance_unit,tolerance_note,sort_order,is_nego)
                VALUES (?,?,?,?,?,?,?,?,?,?)
            ");

            foreach ($src_items as $item) {
                $ins_item->execute([
                    $new_quote_id,
                    $item['product_id'],
                    $item['specification'],
                    $item['quantity'],
                    $item['unit_price'],
                    $item['amount'],
                    $item['process_group_type'],
                    $item['process_notes'],
                    $item['is_tiered'],
                    $item['show_bom'] ?? 0,
                    $item['print_bom'] ?? 0,
                    $item['sort_order'] ?? 0,
                    $item['is_nego'] ?? 1,
                ]);
                $new_item_id = (int)$pdo->lastInsertId();

                // 複製製程
                if (!empty($item['processes'])) {
                    foreach (explode(',', $item['processes']) as $pno) {
                        if (is_numeric(trim($pno))) $ins_map->execute([$new_item_id, trim($pno)]);
                    }
                }

                // 複製階梯
                foreach ($item['tiers'] as $idx => $tier) {
                    $ins_tier->execute([
                        $new_item_id,
                        $tier['qty_min'],
                        $tier['qty_max'],
                        $tier['unit_price'],
                        $tier['amount'],
                        $tier['tolerance_value'],
                        $tier['tolerance_unit'],
                        $tier['tolerance_note'],
                        $idx,
                        $tier['is_nego'] ?? 1,
                    ]);
                }
            }

            $pdo->commit();
            $response = ['success' => true, 'message' => '複製成功。', 'new_id' => $new_quote_id, 'new_quote_no' => $new_no];
            break;

        // ── 刪除前查詢是否有綁定訂單（供前端確認用）──
        case 'check_quote_orders':
            $quote_id = intval($_GET['quote_id'] ?? 0);
            if (!$quote_id) throw new Exception('Invalid ID.');
            // 先取得報價單號
            $stmt_qno = $pdo->prepare("SELECT quote_no FROM quotation_list WHERE quote_id=?");
            $stmt_qno->execute([$quote_id]);
            $quote_no = $stmt_qno->fetchColumn();
            if (!$quote_no) throw new Exception('找不到此報價單。');
            // 查 order_track 中有無綁定此報價單號的訂單
            // 正確欄位名：Order_id, Order_oo(訂單號), Client_name, Order_date, Order_status
            $stmt_ord = $pdo->prepare("
                SELECT Order_id AS order_id,
                       Order_oo AS order_no,
                       Client_name AS customer_name,
                       Order_date AS order_date,
                       d_id,
                       Qty AS qty,
                       Order_ps AS order_remark,
                       CASE Order_status
                           WHEN 9 THEN '訂單結束'
                           ELSE '進行中'
                       END AS status
                FROM order_track
                WHERE quote_no = ?
                ORDER BY Order_date DESC
            ");
            $stmt_ord->execute([$quote_no]);
            $orders = $stmt_ord->fetchAll(PDO::FETCH_ASSOC);
            $response = ['success' => true, 'quote_no' => $quote_no, 'orders' => $orders];
            break;

        case 'delete':
            $quote_id      = intval($_POST['quote_id'] ?? 0);
            $force         = !empty($_POST['force_delete']);
            $delete_reason = trim($_POST['delete_reason'] ?? '');
            if (!$quote_id) throw new Exception('Invalid ID.');

            // 自動建立刪除紀錄表
            $pdo->exec("CREATE TABLE IF NOT EXISTS quotation_delete_log (
                id            INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                quote_id      INT NOT NULL,
                quote_no      VARCHAR(30) NOT NULL,
                quote_date    DATE,
                client_name   VARCHAR(100),
                total_amount  DECIMAL(15,4),
                deleted_by    INT,
                deleted_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
                delete_reason VARCHAR(500),
                snapshot      LONGTEXT,
                INDEX idx_qno (quote_no),
                INDEX idx_del_at (deleted_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            // 舊資料表補欄位
            try { $pdo->exec("ALTER TABLE quotation_delete_log ADD COLUMN delete_reason VARCHAR(500) NULL AFTER deleted_at"); } catch(Exception $_ae) {}

            // 取報價單完整資料（含子項）做快照
            $stmt_qno = $pdo->prepare("SELECT ql.*, COALESCE(u.user_cname, ql.created_by) AS created_by_name
                FROM quotation_list ql LEFT JOIN user u ON ql.created_by = u.id WHERE ql.quote_id=?");
            $stmt_qno->execute([$quote_id]);
            $ql_row = $stmt_qno->fetch(PDO::FETCH_ASSOC);
            if (!$ql_row) throw new Exception('找不到該報價單或無法刪除。');
            $quote_no = $ql_row['quote_no'];

            // 確認是否有綁定訂單
            $stmt_cnt = $pdo->prepare("SELECT COUNT(*) FROM order_track WHERE quote_no=?");
            $stmt_cnt->execute([$quote_no]);
            $bound_count = (int)$stmt_cnt->fetchColumn();

            if ($bound_count > 0 && !$force) {
                $response = [
                    'success'     => false,
                    'code'        => 'HAS_ORDERS',
                    'message'     => "此報價單已綁定 {$bound_count} 筆訂單，確定仍要刪除嗎？",
                    'bound_count' => $bound_count,
                ];
                break;
            }

            // 組裝快照（含所有 items）
            $ql_row['items'] = fetchItemsWithTiers($pdo, $quote_id);
            $snapshot_json   = json_encode($ql_row, JSON_UNESCAPED_UNICODE);

            $pdo->beginTransaction();
            // 解除訂單綁定
            if ($bound_count > 0 && $force) {
                $pdo->prepare("UPDATE order_track SET quote_no = NULL WHERE quote_no=?")
                    ->execute([$quote_no]);
            }
            // 刪除子表（process_map → tier → item → list）
            $item_ids = $pdo->prepare("SELECT item_id FROM quotation_item WHERE quote_id=?");
            $item_ids->execute([$quote_id]);
            $ids = $item_ids->fetchAll(PDO::FETCH_COLUMN);
            if ($ids) {
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $pdo->prepare("DELETE FROM quotation_item_process_map WHERE quotation_item_id IN ($ph)")->execute($ids);
                $pdo->prepare("DELETE FROM quotation_item_tier WHERE item_id IN ($ph)")->execute($ids);
            }
            $pdo->prepare("DELETE FROM quotation_item WHERE quote_id=?")->execute([$quote_id]);
            $pdo->prepare("DELETE FROM quotation_list WHERE quote_id=?")->execute([$quote_id]);
            // 寫入刪除紀錄
            $pdo->prepare("INSERT INTO quotation_delete_log (quote_id,quote_no,quote_date,client_name,total_amount,deleted_by,deleted_at,delete_reason,snapshot)
                VALUES (?,?,?,?,?,?,NOW(),?,?)")
                ->execute([$quote_id, $quote_no, $ql_row['quote_date'], $ql_row['client_name'],
                           $ql_row['total_amount'], $user_id, $delete_reason, $snapshot_json]);
            $pdo->commit();
            $response = ['success' => true, 'message' => '報價單已刪除。' . ($bound_count > 0 ? "（已解除 {$bound_count} 筆訂單的報價單綁定）" : '')];
            break;

        case 'get_delete_log':
            $limit  = min(intval($_GET['limit'] ?? 50), 200);
            $offset = intval($_GET['offset'] ?? 0);
            // LIMIT/OFFSET 直接內嵌（已做 intval 驗證，安全）
            $stmt = $pdo->prepare("
                SELECT dl.id, dl.quote_id, dl.quote_no, dl.quote_date, dl.client_name, dl.total_amount, dl.deleted_by, dl.deleted_at,
                       COALESCE(u.user_cname, CAST(dl.deleted_by AS CHAR)) AS deleted_by_name,
                       dl.delete_reason, dl.snapshot
                FROM quotation_delete_log dl
                LEFT JOIN user u ON u.id = dl.deleted_by
                ORDER BY dl.deleted_at DESC
                LIMIT {$limit} OFFSET {$offset}
            ");
            $stmt->execute();
            $rows  = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $total = (int)$pdo->query("SELECT COUNT(*) FROM quotation_delete_log")->fetchColumn();
            $response = ['success' => true, 'data' => $rows, 'total' => $total];
            break;

        case 'get_change_log':
            $qid   = intval($_GET['quote_id'] ?? 0);
            $limit = min(intval($_GET['limit'] ?? 20), 100);
            if (!$qid) { $response = ['success'=>false,'message'=>'缺少 quote_id']; break; }
            try {
                $stmt = $pdo->prepare("
                    SELECT cl.log_id, cl.changed_at, cl.summary, cl.diff_json,
                           COALESCE(u.user_cname, CAST(cl.changed_by AS CHAR)) AS changed_by_name
                    FROM quotation_change_log cl
                    LEFT JOIN user u ON u.id = cl.changed_by
                    WHERE cl.quote_id = ?
                    ORDER BY cl.log_id DESC
                    LIMIT {$limit}
                ");
                $stmt->execute([$qid]);
                $response = ['success'=>true, 'data'=>$stmt->fetchAll(PDO::FETCH_ASSOC)];
            } catch(Exception $_e) { $response = ['success'=>true,'data'=>[]]; }
            break;

        case 'log_print': {
            $qid = intval($_POST['quote_id'] ?? 0);
            $qno = trim($_POST['quote_no'] ?? '');
            if (!$qid || !$qno) { $response = ['success'=>false,'message'=>'缺少參數']; break; }
            try {
                $pdo->prepare("INSERT INTO quotation_print_log (quote_id,quote_no,printed_by,printed_at) VALUES (?,?,?,NOW())")
                    ->execute([$qid, $qno, $user_id]);
                $response = ['success'=>true];
            } catch(Exception $_e) { $response = ['success'=>true]; }
            break;
        }

        case 'get_print_log': {
            $limit  = min(intval($_GET['limit'] ?? 100), 500);
            $qid    = intval($_GET['quote_id'] ?? 0);
            try {
                $where = $qid ? "WHERE pl.quote_id = {$qid}" : '';
                $stmt  = $pdo->prepare("
                    SELECT pl.id, pl.quote_id, pl.quote_no, pl.printed_at,
                           COALESCE(u.user_cname, CAST(pl.printed_by AS CHAR)) AS printed_by_name,
                           ql.client_name
                    FROM quotation_print_log pl
                    LEFT JOIN user u ON u.id = pl.printed_by
                    LEFT JOIN quotation_list ql ON ql.quote_id = pl.quote_id
                    {$where}
                    ORDER BY pl.printed_at DESC
                    LIMIT {$limit}
                ");
                $stmt->execute();
                $response = ['success'=>true, 'data'=>$stmt->fetchAll(PDO::FETCH_ASSOC)];
            } catch(Exception $_e) { $response = ['success'=>true,'data'=>[]]; }
            break;
        }

        case 'restore_deleted_quote': {
            // 後端權限驗證：需有 quotation_restore 或 all feature
            try {
                $anyRoles = (int)$pdo->query("SELECT COUNT(*) FROM user_roles")->fetchColumn();
                if ($anyRoles > 0) {
                    $chkR = $pdo->prepare("
                        SELECT 1 FROM user_roles ur
                        JOIN role_features rf ON rf.role_id=ur.role_id
                        WHERE ur.user_id=? AND rf.feature_code IN ('all','quotation_restore') LIMIT 1
                    ");
                    $chkR->execute([$user_id]);
                    if (!$chkR->fetchColumn()) {
                        $response = ['success'=>false,'message'=>'您沒有還原報價單的權限'];
                        break;
                    }
                }
            } catch(Exception $_ep) {}

            $log_id = intval($_POST['log_id'] ?? 0);
            if (!$log_id) { $response = ['success'=>false,'message'=>'缺少 log_id']; break; }
            try {
                $stmt = $pdo->prepare("SELECT snapshot FROM quotation_delete_log WHERE id=?");
                $stmt->execute([$log_id]);
                $snap_json = $stmt->fetchColumn();
                if (!$snap_json) throw new Exception('找不到快照資料');
                $snap = json_decode($snap_json, true);
                if (!$snap) throw new Exception('快照資料無效');
                $response = ['success'=>true, 'data'=>$snap];
            } catch(Exception $_e) { $response = ['success'=>false,'message'=>$_e->getMessage()]; }
            break;
        }

        case 'get_page_users_permissions': {
            // 取得所有使用者對本頁面的權限（管理員用）
            $module = 'quotation_list';
            // 若此模組尚無任何權限記錄（初始狀態），視為全員管理員
            $totalRecs = (int)$pdo->query("SELECT COUNT(*) FROM user_module_permissions WHERE module_code='quotation_list'")->fetchColumn();
            $ck = $pdo->prepare("SELECT permission FROM user_module_permissions WHERE user_id=? AND module_code=? LIMIT 1");
            $ck->execute([$user_id, $module]);
            $ckp = $ck->fetchColumn();
            if ($totalRecs > 0 && $ckp !== 'A') { $response = ['success'=>false,'message'=>'無管理員權限']; break; }
            try {
                $users = $pdo->query("SELECT id, user_cname, user_uname AS account FROM user WHERE state != 0 ORDER BY user_cname ASC")->fetchAll(PDO::FETCH_ASSOC);
                $perms = $pdo->prepare("SELECT user_id, permission FROM user_module_permissions WHERE module_code=?");
                $perms->execute([$module]);
                $permMap = [];
                foreach ($perms->fetchAll(PDO::FETCH_ASSOC) as $p) $permMap[$p['user_id']] = $p['permission'];
                foreach ($users as &$u) $u['permission'] = $permMap[$u['id']] ?? '';
                unset($u);
                $response = ['success'=>true, 'data'=>$users];
            } catch(Exception $_e) { $response = ['success'=>false,'message'=>$_e->getMessage()]; }
            break;
        }

        case 'save_user_permission': {
            // 管理員設定使用者權限（若模組尚無任何記錄視為初始狀態，允許設定）
            $totalRecs2 = (int)$pdo->query("SELECT COUNT(*) FROM user_module_permissions WHERE module_code='quotation_list'")->fetchColumn();
            $ck2 = $pdo->prepare("SELECT permission FROM user_module_permissions WHERE user_id=? AND module_code='quotation_list' LIMIT 1");
            $ck2->execute([$user_id]);
            if ($totalRecs2 > 0 && $ck2->fetchColumn() !== 'A') { $response = ['success'=>false,'message'=>'無管理員權限']; break; }
            $target_uid = intval($_POST['target_user_id'] ?? 0);
            $perm       = strtoupper(trim($_POST['permission'] ?? ''));
            $module     = 'quotation_list';
            // 僅允許合法字元
            $perm = preg_replace('/[^ACRDU]/', '', $perm);
            if (!$target_uid) { $response = ['success'=>false,'message'=>'缺少使用者']; break; }
            try {
                if ($perm === '') {
                    $pdo->prepare("DELETE FROM user_module_permissions WHERE user_id=? AND module_code=?")->execute([$target_uid, $module]);
                } else {
                    $pdo->prepare("INSERT INTO user_module_permissions (user_id,module_code,permission,scope) VALUES (?,?,?,'page')
                        ON DUPLICATE KEY UPDATE permission=VALUES(permission)")
                        ->execute([$target_uid, $module, $perm]);
                }
                $response = ['success'=>true];
            } catch(Exception $_e) { $response = ['success'=>false,'message'=>$_e->getMessage()]; }
            break;
        }

        case 'get_new_quote_no':
            $roc_year = date('Y') - 1911;
            $prefix   = 'OP' . $roc_year . date('md');
            $stmt = $pdo->prepare("SELECT quote_no FROM quotation_list WHERE quote_no LIKE ? ORDER BY quote_no DESC LIMIT 1");
            $stmt->execute(["$prefix%"]);
            $last_no = $stmt->fetchColumn();
            $serial  = $last_no ? ((int)substr($last_no, -3) + 1) : 1;
            $response = ['success' => true, 'quote_no' => $prefix . str_pad($serial, 3, '0', STR_PAD_LEFT)];
            break;

        case 'get_quote_no_for_date':
            // 傳入 YYYY-MM-DD，回傳該日期的下一個流水號
            $dateStr = $_GET['date'] ?? date('Y-m-d');
            $dt = new DateTime($dateStr);
            $roc = (int)$dt->format('Y') - 1911;
            $pfx = 'OP' . str_pad($roc,3,'0',STR_PAD_LEFT) . $dt->format('md');
            $stmt = $pdo->prepare("SELECT quote_no FROM quotation_list WHERE quote_no LIKE ? ORDER BY quote_no DESC LIMIT 1");
            $stmt->execute(["$pfx%"]);
            $last = $stmt->fetchColumn();
            $ser  = $last ? ((int)substr($last, -3) + 1) : 1;
            $response = ['success' => true, 'quote_no' => $pfx . str_pad($ser, 3, '0', STR_PAD_LEFT)];
            break;

        case 'get_own_company':
            $stmt = $pdo->query("SELECT * FROM customer_list WHERE is_own_company=1 LIMIT 1");
            $row  = $stmt->fetch(PDO::FETCH_ASSOC);
            $response = $row ? ['success' => true, 'company' => $row] : ['success' => false, 'message' => '找不到本公司資料'];
            break;

        case 'get_print_data':
            // 取報價單完整資料 + 客戶資料 + 聯絡人 + 本公司
            $quote_id = intval($_GET['quote_id'] ?? 0);
            if (!$quote_id) throw new Exception('缺少 quote_id');
            $stmt = $pdo->prepare("SELECT ql.*, COALESCE(u.user_cname, ql.created_by) AS created_by_name,
                    COALESCE(u2.user_cname, ql.updated_by) AS updated_by_name
                FROM quotation_list ql
                LEFT JOIN user u ON ql.created_by = u.id
                LEFT JOIN user u2 ON ql.updated_by = u2.id
                WHERE ql.quote_id=?");
            $stmt->execute([$quote_id]);
            $quote = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$quote) throw new Exception('找不到報價單');
            // 這張是不是 ERP 匯入補建的歷史單（管理員補附件用；判定唯一實作在共用庫，
            // 前端不自己比對備註字串＝鐵律4。後端要擋的時候會再判一次＝鐵律8）
            require_once __DIR__ . '/../common/quotation_legacy_lib.php';
            $quote['is_legacy_import'] = eg_quot_is_legacy_import($quote['note'] ?? '') ? 1 : 0;
            $quote['items'] = fetchItemsWithTiers($pdo, $quote_id);
            // 每個項目補齒輪規格文字
            if (!empty($quote['items'])) {
                // 以 product_id → d_setting.D_Setting_Id 取 d_id、Spec_No
                $gs_did = $pdo->prepare(
                    "SELECT d_id, Spec_No FROM d_setting WHERE D_Setting_Id=? ORDER BY d_id DESC LIMIT 1"
                );
                // 原寫 order_list，但該表根本沒有 d_setting_id 欄位（order_list/order_track 都沒有）；
                // 真正有此欄位可查詢料號↔d_setting 歷史對應的是 is_list（出貨紀錄），改用它。
                $gs_fallback = $pdo->prepare(
                    "SELECT DISTINCT d_setting_id FROM is_list WHERE Product_id=? AND d_setting_id IS NOT NULL ORDER BY d_setting_id DESC LIMIT 1"
                );
                $gs_fallback_spec = $pdo->prepare(
                    "SELECT d_id, Spec_No FROM d_setting WHERE d_id=? LIMIT 1"
                );
                foreach ($quote['items'] as &$item) {
                    $item['gear_spec'] = '';
                    $item['spec_no']   = '';
                    $pid = $item['product_id'] ?? '';
                    if ($pid === '') continue;

                    // ★ 優先使用報價單儲存的 d_setting_d_id（避免同料號多版本時找到錯誤版本）
                    $did    = intval($item['d_setting_d_id'] ?? 0);
                    $specNo = '';

                    if ($did) {
                        // 直接用儲存的 d_id 取 Spec_No
                        $gs_fallback_spec->execute([$did]);
                        $fr = $gs_fallback_spec->fetch(PDO::FETCH_ASSOC) ?: [];
                        $specNo = trim($fr['Spec_No'] ?? '');
                    } else {
                        // 舊資料（未儲存 d_id）：用 D_Setting_Id 查，優先找有齒輪規格的版本
                        $gs_did->execute([$pid]);
                        $ds_row = $gs_did->fetch(PDO::FETCH_ASSOC) ?: [];
                        $did = intval($ds_row['d_id'] ?? 0);
                        $specNo = trim($ds_row['Spec_No'] ?? '');
                        if (!$did) {
                            $gs_fallback->execute([$pid]);
                            $did = intval($gs_fallback->fetchColumn() ?: 0);
                            if ($did) {
                                $gs_fallback_spec->execute([$did]);
                                $fr = $gs_fallback_spec->fetch(PDO::FETCH_ASSOC) ?: [];
                                $specNo = trim($fr['Spec_No'] ?? '');
                            }
                        }
                    }

                    // 將 Spec_No 獨立欄位帶出，不覆蓋 specification（料號備註）
                    $item['spec_no'] = $specNo;
                    if (!$did) continue;
                    // 齒輪規格一律走共用 gear_spec_lib（2026-09-22 改）。
                    // 原本這裡自己組一份「M模數 T齒數 W齒寬 螺旋」的字串，造成三個問題：
                    //   ⑴ 徑節(DP)／周節(CP)的料號被印成公制模數 M——`Module` 欄位存的是歷史值（DP20 存成 'M20'），
                    //      真正的顯示值在 `module_display`（實測 ST900-10 主檔是 DP20、報價單卻印 M20）；
                    //   ⑵ 不吃 dict_gear_type.display_template，鏈輪／皮帶輪這種根本沒有模數的型別
                    //      只印得出無意義的 'T78'（正解是 '8YU-78'）；
                    //   ⑶ 同一支料號在報價單與出貨單上印出不同的規格（出貨單早就走這支共用庫）。
                    $item['gear_spec'] = eg_gear_spec_for_part($pdo, $did) ?? '';
                }
                unset($item);

                // ── 組合件子件清單（畫面顯示或列印勾選時帶出）──
                $bc_did = $pdo->prepare("SELECT d_id FROM d_setting WHERE D_Setting_Id=? ORDER BY d_id DESC LIMIT 1");
                $bc_rows = $pdo->prepare(
                    "SELECT c.D_Setting_Id AS part_no, c.Spec_No AS spec_no,
                            b.standard_qty, b.Remark_Bom
                     FROM d_setting_bom b
                     JOIN d_setting c ON c.d_id = b.child_d_id
                     WHERE b.parent_d_id = ? ORDER BY b.bom_id ASC"
                );
                foreach ($quote['items'] as &$item) {
                    $item['bom_children'] = [];
                    if (empty($item['show_bom']) && empty($item['print_bom'])) continue;
                    $did = intval($item['d_setting_d_id'] ?? 0);
                    if (!$did && !empty($item['product_id'])) {
                        $bc_did->execute([$item['product_id']]);
                        $did = intval($bc_did->fetchColumn() ?: 0);
                    }
                    if (!$did) continue;
                    $bc_rows->execute([$did]);
                    $item['bom_children'] = $bc_rows->fetchAll(PDO::FETCH_ASSOC);
                }
                unset($item);
            }
            // 客戶資料
            $cust = null;
            if (!empty($quote['client_id'])) {
                $s = $pdo->prepare("SELECT * FROM customer_list WHERE customer_id=?");
                $s->execute([$quote['client_id']]);
                $cust = $s->fetch(PDO::FETCH_ASSOC);
            }
            // 聯絡人
            $contact = null;
            if (!empty($quote['contact_id'])) {
                $s = $pdo->prepare("SELECT * FROM customer_contacts WHERE contact_id=?");
                $s->execute([$quote['contact_id']]);
                $contact = $s->fetch(PDO::FETCH_ASSOC);
            } elseif (!empty($quote['client_id'])) {
                $s = $pdo->prepare("SELECT * FROM customer_contacts WHERE customer_id=? AND is_primary=1 LIMIT 1");
                $s->execute([$quote['client_id']]);
                $contact = $s->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            // 本公司
            $company_stmt = $pdo->query("SELECT * FROM customer_list WHERE is_own_company=1 LIMIT 1");
            $company = $company_stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            // 表單編號
            $fn_stmt = $pdo->prepare("SELECT param_value FROM system_parameters WHERE param_group='QUOTATION' AND param_key='form_number' LIMIT 1");
            $fn_stmt->execute();
            $form_number = json_decode($fn_stmt->fetchColumn() ?: '""', true) ?: '';
            // 綁定的 AS 文件編號（ai-rules/16：編號一律走 as_document 綁定，禁寫死；有綁定時優先於手動表單編號）
            // 版次依「這張報價單自己的報價日期」回推當時生效的版次列印，不是印現在最新版（ai-rules/16 第三之二節）
            $as_doc_no = '';
            try {
                $ad_stmt = $pdo->query("SELECT param_value FROM system_parameters WHERE param_group='QUOTATION' AND param_key='as_doc_id' LIMIT 1");
                $ad_id = (int)json_decode((string)$ad_stmt->fetchColumn(), true);
                if ($ad_id) {
                    $as_doc_no = eg_asdoc_no_asof_id($pdo, $ad_id, (string)($quote['quote_date'] ?? ''));
                }
            } catch (Exception $_e) {}
            $response = ['success' => true, 'quote' => $quote, 'customer' => $cust, 'contact' => $contact, 'company' => $company, 'form_number' => $form_number, 'as_doc_no' => $as_doc_no];
            break;

        // ── AS 文件清單（設定頁綁定文件編號用）＋目前綁定值 ──
        case 'get_as_documents': {
            $docs = [];
            try {
                $docs = $pdo->query("SELECT id, doc_no, doc_name FROM as_document WHERE is_deleted=0 ORDER BY doc_no")
                            ->fetchAll(PDO::FETCH_ASSOC);
            } catch (Exception $_e) {}
            $bound_id = 0;
            try {
                $bd = $pdo->query("SELECT param_value FROM system_parameters WHERE param_group='QUOTATION' AND param_key='as_doc_id' LIMIT 1");
                $bound_id = (int)json_decode((string)$bd->fetchColumn(), true);
            } catch (Exception $_e) {}
            $response = ['success' => true, 'docs' => $docs, 'bound_id' => $bound_id];
            break;
        }

        case 'get_customer_contacts':
            $cid = trim($_GET['customer_id'] ?? '');
            if (!$cid) { $response = ['success' => true, 'contacts' => []]; break; }
            $stmt = $pdo->prepare(
                "SELECT contact_id, name, department, title, phone_ext, mobile, is_primary
                 FROM customer_contacts WHERE customer_id=? ORDER BY is_primary DESC, sort_order, contact_id"
            );
            $stmt->execute([$cid]);
            $response = ['success' => true, 'contacts' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
            break;

        case 'get_customer_info':
            $cid = trim($_GET['customer_id'] ?? '');
            if (!$cid) { $response = ['success' => false]; break; }
            $stmt = $pdo->prepare(
                "SELECT customer_id, customer, customer_full, customer_tel, customer_fax, customer_address
                 FROM customer_list WHERE customer_id=?"
            );
            $stmt->execute([$cid]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $response = $row ? ['success' => true, 'customer' => $row] : ['success' => false];
            break;

        case 'part_customer_map':
            // 唯讀：回傳料號主檔 d_id → 該料號目前綁定的客戶代號（改客戶後重新確認已綁料號用）
            $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_REQUEST['d_ids'] ?? ''))))));
            $map = [];
            if ($ids) {
                $ids = array_slice($ids, 0, 300);
                $ph  = implode(',', array_fill(0, count($ids), '?'));
                $st  = $pdo->prepare("SELECT d_id, Customer_Id FROM d_setting WHERE d_id IN ($ph)");
                $st->execute($ids);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $map[$r['d_id']] = (string)$r['Customer_Id'];
            }
            $response = ['success' => true, 'map' => $map];
            break;

        case 'search_data':
            $type = $_GET['type'] ?? '';
            $term = $_GET['term'] ?? '';
            $data = [];
            if ($type === 'customer') {
                $stmt = $pdo->prepare("SELECT customer_id, customer FROM customer_list WHERE (customer LIKE ? OR customer_id LIKE ?) AND is_inactive=0 LIMIT 15");
                $stmt->execute(["%$term%", "%$term%"]);
                $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } elseif ($type === 'part') {
                $t      = "%$term%";
                $custId = $_GET['customer_id'] ?? '';
                if ($custId !== '') {
                    // 有客戶篩選：只搜尋此客戶的料號（料號 or 規格模糊）
                    // alias_hit：命中的客戶代號／等同料號（見 src/common/part_alias_lib.php），
                    // 前端顯示成「正確料號（＝等同料號）」，讓使用者用客戶的叫法也找得到我方料號
                    $stmt = $pdo->prepare("
                        SELECT d.d_id, d.D_Setting_Id, d.Spec_No, d.Type, d.Revision,
                               c.customer AS Client_Name, c.customer_id,
                               (SELECT a.alias_code FROM d_setting_alias a WHERE a.d_id=d.d_id AND a.alias_code LIKE :t LIMIT 1) AS alias_hit
                        FROM d_setting d
                        LEFT JOIN customer_list c ON d.Customer_Id = c.customer_id
                        WHERE (d.D_Setting_Id LIKE :t OR d.Spec_No LIKE :t
                               OR EXISTS (SELECT 1 FROM d_setting_alias a2 WHERE a2.d_id=d.d_id AND a2.alias_code LIKE :t))
                          AND d.Customer_Id = :cid
                        ORDER BY (alias_hit IS NOT NULL), d.D_Setting_Id ASC LIMIT 30
                    ");
                    $stmt->execute(['t' => $t, 'cid' => $custId]);
                } else {
                    // 無客戶篩選：原行為（料號 or 規格 or 客戶名稱）
                    $stmt = $pdo->prepare("
                        SELECT d.d_id, d.D_Setting_Id, d.Spec_No, d.Type, d.Revision,
                               c.customer AS Client_Name, c.customer_id,
                               (SELECT a.alias_code FROM d_setting_alias a WHERE a.d_id=d.d_id AND a.alias_code LIKE :t LIMIT 1) AS alias_hit
                        FROM d_setting d
                        LEFT JOIN customer_list c ON d.Customer_Id = c.customer_id
                        WHERE d.D_Setting_Id LIKE :t OR d.Spec_No LIKE :t OR c.customer LIKE :t
                              OR EXISTS (SELECT 1 FROM d_setting_alias a2 WHERE a2.d_id=d.d_id AND a2.alias_code LIKE :t)
                        ORDER BY (alias_hit IS NOT NULL), d.D_Setting_Id ASC LIMIT 30
                    ");
                    $stmt->execute(['t' => $t]);
                }
                $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
            $response = ['success' => true, 'data' => $data];
            break;

        case 'get_processes':
            $stmt = $pdo->prepare("SELECT ProcessNo, ProcessName FROM process_no ORDER BY ProcessNo");
            $stmt->execute();
            $response = ['success' => true, 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
            break;

        case 'get_workpiece_types':
            // 「新增料號」工件種類下拉：與主檔管理（views/pages/master_data_management.php）
            // 新增料號同一份字典（dict_workpiece_type），唯一讀取實作見 workpiece_type_lib.php，
            // 不可在這裡寫死 N/G/H——管理員在主檔管理新增的種類要在這裡也挑得到。
            require_once __DIR__ . '/../common/workpiece_type_lib.php';
            $response = ['success' => true, 'data' => eg_workpiece_types_active($pdo)];
            break;

        case 'get_all_customers':
            $stmt = $pdo->prepare("SELECT * FROM customer_list WHERE is_inactive=0 ORDER BY customer_id ASC");
            $stmt->execute();
            $response = ['success' => true, 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
            break;

        case 'get_all_parts':
            $stmt = $pdo->prepare("SELECT d_id, D_Setting_Id, Spec_No, Revision FROM d_setting ORDER BY D_Setting_Id ASC");
            $stmt->execute();
            $response = ['success' => true, 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
            break;

        // ══════════════════════════════════════════════════════════════════
        // 報價單快速轉移頁（views/Sales/quotation_quick_transfer.php）專用
        // 只作用於 pending_review=1 的報價單（ERP補建舊資料尚待確認），
        // 不動一般已正式的報價單，避免繞過主編輯頁的鎖定/簽核/歷史紀錄機制。
        // ══════════════════════════════════════════════════════════════════

        case 'get_pending_transfer_list': {
            $stmt = $pdo->query("
                SELECT ql.quote_id, ql.quote_no, ql.quote_date, ql.client_id, ql.client_name,
                       ql.total_amount,
                       COUNT(qi.item_id) AS item_count,
                       SUM(qi.d_setting_d_id IS NULL) AS items_no_dsetting,
                       -- 「沒設製程」＝既沒有攤平的 process_no、也沒有點選過的子標籤(process_notes)。
                       -- 一定要一起看 process_notes：有 31 個啟用中的子標籤（磨銳／鍍TIN／熱處理／刀具類…）
                       -- 本來就沒有綁定 process_no，只看 map 會把「已經點好標籤」的項目判成尚未設定，
                       -- 畫面顯示「製程缺 N 筆」而且永遠轉不進正式報價單。
                       SUM(NOT EXISTS (SELECT 1 FROM quotation_item_process_map m WHERE m.quotation_item_id = qi.item_id)
                           AND (qi.process_notes IS NULL OR qi.process_notes = '')
                           AND qi.note_only = 0) AS items_no_process
                FROM quotation_list ql
                LEFT JOIN quotation_item qi ON qi.quote_id = ql.quote_id
                WHERE ql.pending_review = 1
                GROUP BY ql.quote_id
                ORDER BY ql.quote_date DESC, ql.quote_no DESC
            ");
            $response = ['success' => true, 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
            break;
        }

        case 'quick_switch_quote_customer': {
            $quote_id    = intval($_POST['quote_id'] ?? 0);
            $customer_id = trim($_POST['customer_id'] ?? '');
            if (!$quote_id || $customer_id === '') throw new Exception('缺少報價單或客戶代碼');
            $chk = $pdo->prepare("SELECT pending_review FROM quotation_list WHERE quote_id=?");
            $chk->execute([$quote_id]);
            $pr = $chk->fetchColumn();
            if ($pr === false) throw new Exception('找不到報價單');
            if (!$pr) throw new Exception('此報價單已是正式資料，請至報價單管理頁編輯');
            $cq = $pdo->prepare("SELECT customer FROM customer_list WHERE customer_id=? LIMIT 1");
            $cq->execute([$customer_id]);
            $cname = $cq->fetchColumn();
            if ($cname === false) throw new Exception('找不到此客戶代碼');
            $pdo->prepare("UPDATE quotation_list SET client_id=?, client_name=?, updated_by=?, updated_at=NOW() WHERE quote_id=?")
                ->execute([$customer_id, $cname, $user_id, $quote_id]);
            $response = ['success' => true, 'client_name' => $cname];
            break;
        }

        case 'quick_bind_item_dsetting': {
            $item_id = intval($_POST['item_id'] ?? 0);
            $d_id    = intval($_POST['d_id'] ?? 0);
            if (!$item_id || !$d_id) throw new Exception('缺少項目或料號ID');
            $chk = $pdo->prepare("SELECT ql.pending_review FROM quotation_item qi JOIN quotation_list ql ON ql.quote_id=qi.quote_id WHERE qi.item_id=?");
            $chk->execute([$item_id]);
            $pr = $chk->fetchColumn();
            if ($pr === false) throw new Exception('找不到報價項目');
            if (!$pr) throw new Exception('此報價單已是正式資料，請至報價單管理頁編輯');
            $dq = $pdo->prepare("SELECT D_Setting_Id FROM d_setting WHERE d_id=?");
            $dq->execute([$d_id]);
            $tds = $dq->fetchColumn();
            if ($tds === false) throw new Exception('找不到此料號ID');
            $pdo->prepare("UPDATE quotation_item SET d_setting_d_id=?, product_id=?, updated_at=NOW() WHERE item_id=?")
                ->execute([$d_id, $tds, $item_id]);
            $response = ['success' => true, 'product_id' => $tds];
            break;
        }

        // 找出「尚待確認」報價單中，跟剛綁定的這筆同料號文字(product_id)、同客戶、還沒綁 d_setting_d_id 的其他項目，
        // 供快速轉移頁綁定一筆後彈窗詢問是否順便一起綁（同一張報價單內常見同料號不同數量級距）
        case 'find_unbound_matches': {
            $productText = trim($_GET['product_text'] ?? '');
            $clientId    = trim($_GET['client_id'] ?? '');
            $excludeId   = intval($_GET['exclude_item_id'] ?? 0);
            if ($productText === '') { $response = ['success' => true, 'data' => []]; break; }
            $sql = "SELECT qi.item_id, qi.quote_id, ql.quote_no, qi.specification, qi.quantity, qi.unit_price
                    FROM quotation_item qi
                    JOIN quotation_list ql ON ql.quote_id = qi.quote_id
                    WHERE ql.pending_review = 1 AND qi.product_id = ? AND qi.d_setting_d_id IS NULL AND qi.item_id <> ?";
            $params = [$productText, $excludeId];
            if ($clientId !== '') { $sql .= " AND ql.client_id = ?"; $params[] = $clientId; }
            $sql .= " ORDER BY ql.quote_date ASC, qi.item_id ASC";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $response = ['success' => true, 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
            break;
        }

        // 批次綁定多筆報價項目到同一個料號ID（快速轉移頁「一併綁定」確認後用）；
        // 限定只能作用於 pending_review=1 的項目，跟其他 quick_* 動作一致
        case 'batch_bind_items_dsetting': {
            $itemIds = json_decode($_POST['item_ids'] ?? '[]', true);
            $d_id    = intval($_POST['d_id'] ?? 0);
            if (!is_array($itemIds) || empty($itemIds) || !$d_id) throw new Exception('缺少項目或料號ID');
            $itemIds = array_values(array_unique(array_map('intval', $itemIds)));
            $dq = $pdo->prepare("SELECT D_Setting_Id FROM d_setting WHERE d_id=?");
            $dq->execute([$d_id]);
            $tds = $dq->fetchColumn();
            if ($tds === false) throw new Exception('找不到此料號ID');
            $ph = implode(',', array_fill(0, count($itemIds), '?'));
            $chk = $pdo->prepare("SELECT qi.item_id FROM quotation_item qi JOIN quotation_list ql ON ql.quote_id=qi.quote_id WHERE qi.item_id IN ($ph) AND ql.pending_review=1");
            $chk->execute($itemIds);
            $validIds = $chk->fetchAll(PDO::FETCH_COLUMN);
            if (empty($validIds)) throw new Exception('沒有可綁定的項目（可能已轉為正式資料）');
            $ph2 = implode(',', array_fill(0, count($validIds), '?'));
            $upd = $pdo->prepare("UPDATE quotation_item SET d_setting_d_id=?, product_id=?, updated_at=NOW() WHERE item_id IN ($ph2)");
            $upd->execute(array_merge([$d_id, $tds], $validIds));
            $response = ['success' => true, 'updated' => count($validIds), 'product_id' => $tds];
            break;
        }

        // 整張報價單一鍵「自動建立料號並綁定」（快速轉移頁卡片上的按鈕）。
        // 等同於在「快速綁定料號ID」跳窗逐筆按「找不到？新增此料號（綁此客戶）」，只是一次做完整張單：
        // 依料號文字先找既有料號（先找本單客戶的，再找沒綁客戶的），都找不到才以本單客戶新建一筆再綁上。
        // 刻意不去撿「同料號但屬於別的客戶」那一筆——那是跨客戶的判斷，自動撿會把別家的圖面/檢驗標準接到這張單上。
        // 可以只做一張（quote_id）或一次做多張（quote_ids，JSON 陣列＝頁面最上方那顆一鍵按鈕）。
        // 多張模式下，個別報價單不能處理（沒設客戶、料號欄全空…）時只記錄原因繼續做下一張，
        // 不整批中斷——不然一張沒設客戶就會讓其餘兩百多張都白跑。
        case 'quick_autobind_quote': {
            $multi = isset($_POST['quote_ids']);
            if ($multi) {
                $decoded = json_decode($_POST['quote_ids'], true);
                $quoteIds = is_array($decoded) ? array_values(array_unique(array_map('intval', $decoded))) : [];
                $quoteIds = array_values(array_filter($quoteIds));
            } else {
                $quoteIds = array_filter([intval($_POST['quote_id'] ?? 0)]);
            }
            if (!$quoteIds) throw new Exception('缺少報價單');

            // 權限：本動作會建立料號主檔，比照本頁編輯權限再擋一次（鐵律8）；
            // 尚無任何權限記錄時視為全員開放，與本頁 $canEdit 的既有慣例一致
            $permTotal = (int)$pdo->query("SELECT COUNT(*) FROM user_module_permissions WHERE module_code='quotation_list'")->fetchColumn();
            if ($permTotal > 0) {
                $pck = $pdo->prepare("SELECT permission FROM user_module_permissions WHERE user_id=? AND module_code='quotation_list' LIMIT 1");
                $pck->execute([$user_id]);
                $pv = (string)$pck->fetchColumn();
                if (strpos($pv, 'A') === false && strpos($pv, 'U') === false) throw new Exception('您沒有修改報價單的權限');
            }

            $qq = $pdo->prepare("SELECT quote_no, client_id, pending_review FROM quotation_list WHERE quote_id=?");
            $iq = $pdo->prepare("SELECT item_id, product_id FROM quotation_item WHERE quote_id=? AND d_setting_d_id IS NULL ORDER BY item_id");

            // 一律「完全同名」比對（不是 LIKE 模糊比對），所以不會撿到相似料號；
            // 但 d_setting 裡實際存在同料號同客戶重複登錄的舊資料，撈 2 筆就能判斷有沒有超過一個候選——
            // 超過一個就不自動綁（系統無從得知該用哪一筆），留給使用者用「快速綁定」自己挑。
            $findCust = $pdo->prepare("SELECT d_id FROM d_setting WHERE D_Setting_Id=? AND Customer_Id=? ORDER BY d_id LIMIT 2");
            $findNull = $pdo->prepare("SELECT d_id FROM d_setting WHERE D_Setting_Id=? AND Customer_Id IS NULL ORDER BY d_id LIMIT 2");
            $insPart  = $pdo->prepare("INSERT INTO d_setting (D_Setting_Id,Type,Customer_Id,Created_By,Created_At) VALUES (?,'N',?,?,NOW())");
            $bind     = $pdo->prepare("UPDATE quotation_item SET d_setting_d_id=?, product_id=?, updated_at=NOW() WHERE item_id=?");

            $bound = 0; $created = 0; $reused = 0; $skipped = 0; $ambiguous = 0;
            $createdNos = []; $reusedNos = []; $ambiguousNos = [];
            $doneQuotes = 0; $issues = []; $firstQuoteNo = '';

            foreach ($quoteIds as $quote_id) {
                $qq->execute([$quote_id]);
                $q = $qq->fetch(PDO::FETCH_ASSOC);
                if (!$q) {
                    if (!$multi) throw new Exception('找不到報價單');
                    $issues[] = ['quote_no' => '#' . $quote_id, 'reason' => '找不到報價單'];
                    continue;
                }
                if ($firstQuoteNo === '') $firstQuoteNo = $q['quote_no'];
                if (!$q['pending_review']) {
                    if (!$multi) throw new Exception('此報價單已是正式資料，請至報價單管理頁編輯');
                    $issues[] = ['quote_no' => $q['quote_no'], 'reason' => '已是正式資料'];
                    continue;
                }
                $clientId = trim((string)$q['client_id']);
                if ($clientId === '') {
                    // 講清楚是缺「客戶代碼」而不是缺客戶：畫面上明明看得到客戶名稱，
                    // 只講「尚未設定客戶」使用者會以為系統壞了（實際回報過）
                    $hasName = trim((string)($q['client_name'] ?? '')) !== '';
                    $hint = $hasName
                        ? '這張報價單只有客戶名稱「' . $q['client_name'] . '」、沒有客戶代碼（ERP 匯入的舊資料都是這樣），無法自動建立料號（新建的料號要綁到客戶）。請用工具列的「對應客戶主檔」一次對應，或用卡片上的「切換」逐張設定。'
                        : '這張報價單還沒有設定客戶，無法自動建立料號（新建的料號要綁到客戶）。請先用卡片上的「切換」設定客戶後再試。';
                    if (!$multi) throw new Exception($hint);
                    $issues[] = ['quote_no' => $q['quote_no'],
                                 'reason' => $hasName ? ('只有客戶名稱、沒有客戶代碼（' . $q['client_name'] . '）→ 請用工具列的「對應客戶主檔」') : '尚未設定客戶'];
                    continue;
                }

                $iq->execute([$quote_id]);
                $items = $iq->fetchAll(PDO::FETCH_ASSOC);
                if (!$items) {
                    if (!$multi) throw new Exception('這張報價單的料號ID已經全部綁定完成，不需要再自動建立');
                    continue;   // 多張模式下這不是問題，只是這張本來就綁完了
                }
                // 料號欄本身是空的就沒有名稱可以拿來建料號；全部都空的話直接講清楚，
                // 不要回一句「已綁定 0 筆」讓人以為按了沒作用
                $hasText = false;
                foreach ($items as $it) { if (trim((string)$it['product_id']) !== '') { $hasText = true; break; } }
                if (!$hasText) {
                    if (!$multi) throw new Exception('這張報價單還沒綁定的 ' . count($items) . ' 筆項目「料號」欄都是空的，沒有名稱可以用來建立料號。請先到報價單管理頁補上料號。');
                    $issues[] = ['quote_no' => $q['quote_no'], 'reason' => '未綁定項目的料號欄都是空的'];
                    continue;
                }

                // 每一張各自一個 transaction：一張出錯不會把已經處理好的前面幾張一起回滾
                $cache = [];
                $pdo->beginTransaction();
                try {
                    foreach ($items as $it) {
                        $no = trim((string)$it['product_id']);
                        if ($no === '') { $skipped++; continue; }   // 連料號文字都是空的，沒有東西可以建立
                        if (array_key_exists($no, $cache) && $cache[$no] === null) { continue; }   // 這個料號先前已判定為多筆候選
                        if (!isset($cache[$no])) {
                            $findCust->execute([$no, $clientId]);
                            $hit = $findCust->fetchAll(PDO::FETCH_COLUMN);
                            if (!$hit) { $findNull->execute([$no]); $hit = $findNull->fetchAll(PDO::FETCH_COLUMN); }
                            if (count($hit) > 1) {
                                // 完全同名的既有料號不只一筆 → 不自動綁，這一筆維持未綁定
                                $cache[$no] = null; $ambiguous++;
                                if (!in_array($no, $ambiguousNos, true)) $ambiguousNos[] = $no;
                                continue;
                            }
                            if (!$hit) {
                                $insPart->execute([$no, $clientId, $user_id]);
                                $cache[$no] = (int)$pdo->lastInsertId();
                                $created++; $createdNos[] = $no;
                            } else {
                                $cache[$no] = (int)$hit[0];
                                $reused++; $reusedNos[] = $no;
                            }
                        }
                        $bind->execute([$cache[$no], $no, $it['item_id']]);
                        $bound++;
                    }
                    $pdo->commit();
                    $doneQuotes++;
                } catch (Exception $e) {
                    $pdo->rollBack();
                    if (!$multi) throw $e;
                    $issues[] = ['quote_no' => $q['quote_no'], 'reason' => $e->getMessage()];
                }
            }

            // 名稱清單只回前 50 個，兩百多張一次做完時不要把整包塞進提示訊息
            $cut = fn($a) => array_slice($a, 0, 50);
            $response = ['success' => true, 'multi' => $multi, 'quote_no' => $firstQuoteNo,
                         'quotes' => $doneQuotes, 'bound' => $bound,
                         'created' => $created, 'reused' => $reused, 'skipped' => $skipped,
                         'ambiguous' => $ambiguous, 'created_nos' => $cut($createdNos),
                         'reused_nos' => $cut($reusedNos), 'ambiguous_nos' => $cut($ambiguousNos),
                         'issues' => array_slice($issues, 0, 50), 'issue_count' => count($issues)];
            break;
        }

        case 'quick_set_item_process': {
            $item_id = intval($_POST['item_id'] ?? 0);
            if (!$item_id) throw new Exception('缺少項目');
            $chk = $pdo->prepare("SELECT ql.pending_review FROM quotation_item qi JOIN quotation_list ql ON ql.quote_id=qi.quote_id WHERE qi.item_id=?");
            $chk->execute([$item_id]);
            $pr = $chk->fetchColumn();
            if ($pr === false) throw new Exception('找不到報價項目');
            if (!$pr) throw new Exception('此報價單已是正式資料，請至報價單管理頁編輯');
            // 寫入規則收在 qsedit_write_process()（唯一實作），與搜尋修改介面的 qsedit_set_process 共用
            $procNotes = qsedit_write_process($pdo, $item_id, (string)($_POST['process_nos'] ?? ''),
                                              (string)($_POST['sub_tag_ids'] ?? ''), (string)($_POST['group_type'] ?? ''));
            $response = ['success' => true, 'process_notes' => $procNotes];
            break;
        }

        // 批次設定製程（快速轉移頁「批次設定製程」）：把同一組製程一次套到多筆項目。
        // 範圍由前端算好後送 item_ids 進來（例如「篩到某個客戶之後、該範圍內所有還沒設製程的項目」）。
        // 寫入規則與單筆的 quick_set_item_process 完全一致——一定要連 process_notes（子標籤 id 清單）
        // 一起寫，只寫 quotation_item_process_map 的話報價單管理頁會顯示錯誤的製程。
        case 'quick_set_process_bulk': {
            // 範圍有兩種給法：
            //   item_ids  — 指定到項目（單張卡片內的操作）
            //   quote_ids — 指定到報價單，由後端自己挑出項目（畫面上的篩選範圍可能上千張，
            //               讓前端先把每張明細抓回來＝上千個 AJAX，會把伺服器打爆）
            $ids = [];
            if (isset($_POST['quote_ids'])) {
                $qids = json_decode($_POST['quote_ids'], true);
                if (!is_array($qids) || !$qids) throw new Exception('未選擇任何報價單');
                $qids = array_values(array_unique(array_filter(array_map('intval', $qids))));
                if (count($qids) > 5000) throw new Exception('一次最多處理 5000 張報價單');
                $onlyUnset = ($_POST['only_unset'] ?? '1') === '1';
                $qph = implode(',', array_fill(0, count($qids), '?'));
                $sql = "SELECT qi.item_id FROM quotation_item qi
                        JOIN quotation_list ql ON ql.quote_id = qi.quote_id
                        WHERE qi.quote_id IN ($qph) AND ql.pending_review = 1";
                // 判定同 get_pending_transfer_list：沒有 process_no 也沒有 process_notes 才算「還沒設定製程」
                if ($onlyUnset) $sql .= " AND NOT EXISTS (SELECT 1 FROM quotation_item_process_map m WHERE m.quotation_item_id = qi.item_id)
                                         AND (qi.process_notes IS NULL OR qi.process_notes = '') AND qi.note_only = 0";
                $st = $pdo->prepare($sql);
                $st->execute($qids);
                $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
                if (!$ids) throw new Exception($onlyUnset ? '這個範圍內沒有「還沒設定製程」的項目' : '這個範圍內沒有可設定的項目');
            } else {
                $ids = json_decode($_POST['item_ids'] ?? '[]', true);
                if (!is_array($ids) || !$ids) throw new Exception('未選擇任何項目');
                $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
            }
            if (count($ids) > 20000) throw new Exception('一次最多處理 20000 筆項目，請縮小篩選範圍');

            $subIds = array_values(array_unique(array_filter(
                array_map('intval', explode(',', (string)($_POST['sub_tag_ids'] ?? ''))),
                fn($v) => $v > 0
            )));
            if (!$subIds) throw new Exception('請先選擇要套用的製程標籤');
            $sph  = implode(',', array_fill(0, count($subIds), '?'));
            $vchk = $pdo->prepare("SELECT sub_tag_id FROM quotation_process_sub_tag WHERE sub_tag_id IN ($sph) AND is_active=1");
            $vchk->execute($subIds);
            $subIds = array_values(array_intersect($subIds, array_map('intval', $vchk->fetchAll(PDO::FETCH_COLUMN))));
            if (!$subIds) throw new Exception('選到的製程標籤不存在或已停用');

            // process_no 一律由子標籤即時展開，不採信前端送來的清單（鐵律8：後端同規則再算一次）
            $sph2 = implode(',', array_fill(0, count($subIds), '?'));
            $pq = $pdo->prepare("SELECT DISTINCT process_no FROM quotation_process_tag_map WHERE sub_tag_id IN ($sph2)");
            $pq->execute($subIds);
            $pnos = array_map('intval', $pq->fetchAll(PDO::FETCH_COLUMN));

            // 群組型別以「第一個子標籤所屬群組」為準，與單筆設定同一套判定
            $gq = $pdo->prepare("SELECT g.group_type FROM quotation_process_sub_tag s JOIN quotation_process_tag_group g ON g.group_id=s.group_id WHERE s.sub_tag_id=? LIMIT 1");
            $gq->execute([$subIds[0]]);
            $groupType = $gq->fetchColumn() ?: 'single_process';

            // 只作用在尚待確認的報價單，與其他 quick_* 動作一致
            $iph = implode(',', array_fill(0, count($ids), '?'));
            $chk = $pdo->prepare("SELECT qi.item_id FROM quotation_item qi JOIN quotation_list ql ON ql.quote_id=qi.quote_id WHERE qi.item_id IN ($iph) AND ql.pending_review=1");
            $chk->execute($ids);
            $valid = array_map('intval', $chk->fetchAll(PDO::FETCH_COLUMN));
            if (!$valid) throw new Exception('沒有可設定的項目（可能都已轉為正式資料）');

            $procNotes = implode(',', $subIds);
            $pdo->beginTransaction();
            try {
                $vph = implode(',', array_fill(0, count($valid), '?'));
                $pdo->prepare("DELETE FROM quotation_item_process_map WHERE quotation_item_id IN ($vph)")->execute($valid);
                if ($pnos) {
                    $insMap = $pdo->prepare("INSERT INTO quotation_item_process_map (quotation_item_id,process_no) VALUES (?,?)");
                    foreach ($valid as $iid) foreach ($pnos as $pn) $insMap->execute([$iid, $pn]);
                }
                $pdo->prepare("UPDATE quotation_item SET process_group_type=?, process_notes=?, updated_at=NOW() WHERE item_id IN ($vph)")
                    ->execute(array_merge([$groupType, $procNotes], $valid));
                $pdo->commit();
            } catch (Exception $e) { $pdo->rollBack(); throw $e; }

            $response = ['success' => true, 'updated' => count($valid), 'skipped' => count($ids) - count($valid),
                         'process_notes' => $procNotes, 'process_nos' => implode(',', $pnos), 'group_type' => $groupType];
            break;
        }

        // ── 關鍵字自動偵測製程（規則設定／掃描／套用／單筆帶入備註）──
        // 實作全部收在 src/common/quote_kw_rule_lib.php，本區塊只做守門與參數轉接。
        case 'qkw_rule_list': {
            $response = ['success' => true, 'data' => qkw_rule_list($pdo),
                         'tags' => qkw_sub_tag_names($pdo)];
            break;
        }

        case 'qkw_rule_save': {
            if (!eg_quick_can_edit($pdo, $user_id)) throw new Exception('您沒有修改報價單的權限');
            $in = [
                'rule_id'      => $_POST['rule_id']      ?? 0,
                'rule_name'    => $_POST['rule_name']    ?? '',
                'include_kw'   => $_POST['include_kw']   ?? '',
                'include_mode' => $_POST['include_mode'] ?? 'all',
                'exclude_kw'   => $_POST['exclude_kw']   ?? '',
                'customer_ids' => $_POST['customer_ids'] ?? '',
                'sub_tag_ids'  => $_POST['sub_tag_ids']  ?? '',
                'to_note'      => !empty($_POST['to_note']) ? 1 : 0,
                'priority'     => $_POST['priority']     ?? 0,
                'is_active'    => isset($_POST['is_active']) ? (int)$_POST['is_active'] : 1,
            ];
            $response = ['success' => true, 'rule_id' => qkw_rule_save($pdo, $in, (string)$user_id)];
            break;
        }

        case 'qkw_rule_delete': {
            if (!eg_quick_can_edit($pdo, $user_id)) throw new Exception('您沒有修改報價單的權限');
            $rid = intval($_POST['rule_id'] ?? 0);
            if (!$rid) throw new Exception('缺少規則');
            qkw_rule_delete($pdo, $rid);
            $response = ['success' => true];
            break;
        }

        case 'qkw_rule_seed': {
            if (!eg_quick_can_edit($pdo, $user_id)) throw new Exception('您沒有修改報價單的權限');
            $response = ['success' => true, 'added' => qkw_seed_apply($pdo, (string)$user_id)];
            break;
        }

        // 規則試算：還沒存檔就先看這條規則會命中幾筆（逗號的語意最容易誤會）
        case 'qkw_rule_preview': {
            $rule = [
                'include_kw'   => $_POST['include_kw']   ?? '',
                'include_mode' => $_POST['include_mode'] ?? 'all',
                'exclude_kw'   => $_POST['exclude_kw']   ?? '',
                'customer_ids' => $_POST['customer_ids'] ?? '',
            ];
            $qids = json_decode($_POST['quote_ids'] ?? '[]', true);
            $response = ['success' => true, 'data' => qkw_rule_preview($pdo, $rule, is_array($qids) ? $qids : [])];
            break;
        }

        case 'qkw_scan': {
            $qids = json_decode($_POST['quote_ids'] ?? '[]', true);
            if (!is_array($qids)) $qids = [];
            if (count($qids) > 5000) throw new Exception('一次最多掃描 5000 張報價單，請先用年份或客戶縮小範圍');
            $onlyUnset = ($_POST['only_unset'] ?? '1') === '1';
            $response = ['success' => true, 'data' => qkw_scan($pdo, $qids, $onlyUnset)];
            break;
        }

        // 快速套用：不存規則的臨時條件掃描 ＋ 對既有標籤做增加／移除
        case 'qkw_quick_scan': {
            $rule = ['include_kw'   => trim($_POST['include_kw'] ?? ''),
                     'include_mode' => (($_POST['include_mode'] ?? 'any') === 'all' ? 'all' : 'any'),
                     'exclude_kw'   => trim($_POST['exclude_kw'] ?? ''),
                     'customer_ids' => trim($_POST['customer_ids'] ?? '')];
            $ftags = json_decode($_POST['filter_tags'] ?? '[]', true);
            $ftags = is_array($ftags) ? $ftags : [];
            // 關鍵字與標籤篩選至少要有一個，否則等於「全部項目」——那不是篩選，是誤操作
            if (qkw_split_kw($rule['include_kw']) === [] && !$ftags) throw new Exception('請至少填一個「包含」關鍵字，或指定要篩選的製程標籤');
            $qids  = json_decode($_POST['quote_ids'] ?? '[]', true);
            $flt   = in_array($_POST['filter'] ?? 'all', ['all', 'unset', 'set'], true) ? $_POST['filter'] : 'all';
            $fmode = ($_POST['filter_mode'] ?? 'contains') === 'exact' ? 'exact' : 'contains';
            $response = ['success' => true,
                         'data' => qkw_quick_scan($pdo, $rule, is_array($qids) ? $qids : [], $flt, 5000, $ftags, $fmode)];
            break;
        }

        case 'qkw_adjust_tags': {
            $ids  = json_decode($_POST['item_ids'] ?? '[]', true);
            $tags = json_decode($_POST['sub_tag_ids'] ?? '[]', true);
            $mode = (string)($_POST['mode'] ?? '');
            $response = ['success' => true,
                         'data' => qkw_adjust_tags($pdo, is_array($ids) ? $ids : [], is_array($tags) ? $tags : [], $mode, (string)$user_id)];
            break;
        }

        case 'qkw_apply': {
            if (!eg_quick_can_edit($pdo, $user_id)) throw new Exception('您沒有修改報價單的權限');
            $batches = json_decode($_POST['batches'] ?? '[]', true);
            if (!is_array($batches) || !$batches) throw new Exception('沒有勾選任何要套用的項目');
            $response = ['success' => true, 'data' => qkw_apply($pdo, $batches, (string)$user_id)];
            break;
        }

        case 'quick_set_item_note_only': {
            if (!eg_quick_can_edit($pdo, $user_id)) throw new Exception('您沒有修改報價單的權限');
            $itemId = intval($_POST['item_id'] ?? 0);
            if (!$itemId) throw new Exception('缺少項目');
            $on = ($_POST['on'] ?? '1') === '1';
            $response = ['success' => true, 'data' => qkw_set_note_only($pdo, $itemId, $on)];
            break;
        }

        // ══════════════════════════════════════════════════════════════════
        // 補建舊報價單：把「只有客戶名稱、沒有客戶代碼」的單對應到客戶主檔
        //   ERP 匯入的歷史報價單 client_id 是空的、只有 client_name（ERP 寫的是全名，
        //   主檔存的是簡稱），畫面上看得到客戶名稱所以看起來正常，但「一鍵建立並綁定料號」
        //   需要客戶代碼才能建料號，會整張跳過並回報「尚未設定客戶」——使用者看不出原因。
        //   **在客戶主檔補建客戶也不會回頭補這一欄**，這正是使用者實際卡住的地方。
        //   比照 acc_customer_alias 的口徑：系統只給建議與理由，**絕不自動對應**
        //   （「泓創綠能」與「泓創綠能科技」有可能是兩家）。
        // ══════════════════════════════════════════════════════════════════
        case 'quick_client_map_scan': {
            $rows = $pdo->query("
                SELECT client_name, COUNT(*) AS cnt,
                       GROUP_CONCAT(quote_no ORDER BY quote_no SEPARATOR '、') AS quote_nos
                FROM quotation_list
                WHERE pending_review = 1 AND (client_id IS NULL OR client_id = '')
                      AND client_name IS NOT NULL AND client_name <> ''
                GROUP BY client_name ORDER BY cnt DESC, client_name
            ")->fetchAll(PDO::FETCH_ASSOC);
            $custs = $pdo->query("SELECT customer_id, customer, customer_full, is_inactive FROM customer_list")->fetchAll(PDO::FETCH_ASSOC);
            $out = [];
            foreach ($rows as $r) {
                $name = (string)$r['client_name'];
                $cands = [];
                foreach ($custs as $c) {
                    $short = trim((string)$c['customer']);
                    $full  = trim((string)$c['customer_full']);
                    $score = 0; $why = '';
                    if ($full !== '' && $full === $name)          { $score = 100; $why = '客戶全名完全相同'; }
                    elseif ($short !== '' && $short === $name)    { $score = 90;  $why = '客戶簡稱完全相同'; }
                    elseif ($short !== '' && mb_strlen($short) >= 2 && mb_strpos($name, $short) !== false)
                                                                 { $score = 70;  $why = '報價單上的名稱含主檔簡稱「' . $short . '」'; }
                    elseif ($full !== '' && mb_strpos($full, $name) !== false)
                                                                 { $score = 60;  $why = '主檔全名含報價單上的名稱'; }
                    if ($score) $cands[] = ['customer_id' => $c['customer_id'], 'customer' => $short,
                                            'customer_full' => $full, 'score' => $score, 'why' => $why,
                                            'inactive' => (int)!empty($c['is_inactive'])];
                }
                usort($cands, fn($a, $b) => $b['score'] <=> $a['score']);
                // 最高分只有一家才預選；並列＝系統無法判斷，一律留空讓人自己挑
                $top = $cands ? $cands[0]['score'] : 0;
                $tied = count(array_filter($cands, fn($c) => $c['score'] === $top));
                $out[] = ['client_name' => $name, 'cnt' => (int)$r['cnt'],
                          'quote_nos' => mb_substr((string)$r['quote_nos'], 0, 200),
                          'candidates' => array_slice($cands, 0, 8),
                          'suggest' => ($cands && $tied === 1) ? $cands[0]['customer_id'] : '',
                          'suggest_why' => ($cands && $tied === 1) ? $cands[0]['why']
                                          : ($cands ? ('主檔有 ' . $tied . ' 家同樣像，請自行判斷') : '主檔裡沒有這家客戶，請先到主檔管理建立')];
            }
            $response = ['success' => true, 'data' => $out];
            break;
        }

        case 'quick_client_map_apply': {
            $pairs = json_decode($_POST['pairs'] ?? '[]', true);
            if (!is_array($pairs) || !$pairs) throw new Exception('沒有要對應的項目');
            $cq  = $pdo->prepare("SELECT customer FROM customer_list WHERE customer_id=? LIMIT 1");
            // 只補「本來就沒有客戶代碼」的待確認報價單：已經設好的不覆蓋，避免整批誤改
            $upd = $pdo->prepare("UPDATE quotation_list SET client_id=?, client_name=?, updated_by=?, updated_at=NOW()
                                  WHERE pending_review=1 AND (client_id IS NULL OR client_id='') AND client_name=?");
            $done = 0; $names = 0;
            $pdo->beginTransaction();
            try {
                foreach ($pairs as $p) {
                    $nm  = trim((string)($p['client_name'] ?? ''));
                    $cid = trim((string)($p['customer_id'] ?? ''));
                    if ($nm === '' || $cid === '') continue;
                    $cq->execute([$cid]);
                    $cname = $cq->fetchColumn();
                    if ($cname === false) throw new Exception('找不到客戶代碼 ' . $cid);
                    $upd->execute([$cid, $cname, $user_id, $nm]);
                    $done += $upd->rowCount(); $names++;
                }
                $pdo->commit();
            } catch (Exception $e) { $pdo->rollBack(); throw $e; }
            $response = ['success' => true, 'quotes' => $done, 'names' => $names];
            break;
        }

        case 'quick_confirm_transfer': {
            $ids = json_decode($_POST['quote_ids'] ?? '[]', true);
            if (!is_array($ids) || empty($ids)) throw new Exception('未選擇任何報價單');
            $ids = array_values(array_unique(array_map('intval', $ids)));
            $ph  = implode(',', array_fill(0, count($ids), '?'));
            // 料號ID(d_setting_d_id)或製程未完全補齊的報價單一律不可轉正式：前端已把按鈕/勾選框反灰，
            // 這裡以同一規則再擋一次（鐵律8，防止略過畫面直打 API）。
            // 為什麼要擋：料號ID是全站把報價歸戶到料號的唯一依據（見出貨統計以 d_setting_id 歸戶的規則），
            // 製程決定這筆報價的加工內容；沒補齊就轉正之後這張單不再出現在快速轉移頁，
            // 也無法再從那裡補，等於永久漏掉。
            $missChk = $pdo->prepare("
                SELECT ql.quote_no,
                       SUM(qi.d_setting_d_id IS NULL) AS miss_ds,
                       SUM(NOT EXISTS (SELECT 1 FROM quotation_item_process_map m WHERE m.quotation_item_id = qi.item_id)
                           AND (qi.process_notes IS NULL OR qi.process_notes = '')
                           AND qi.note_only = 0) AS miss_pc
                FROM quotation_item qi
                JOIN quotation_list ql ON ql.quote_id = qi.quote_id
                WHERE qi.quote_id IN ($ph) AND ql.pending_review = 1
                GROUP BY qi.quote_id, ql.quote_no
                HAVING miss_ds > 0 " . (!empty($_POST['skip_process']) ? '' : 'OR miss_pc > 0') . "
                ORDER BY ql.quote_no
            ");
            $missChk->execute($ids);
            $missRows = $missChk->fetchAll(PDO::FETCH_ASSOC);
            if ($missRows) {
                $names = array_map(function ($r) {
                    $m = [];
                    if ($r['miss_ds'] > 0) $m[] = '料號ID缺 ' . $r['miss_ds'] . ' 筆';
                    if ($r['miss_pc'] > 0) $m[] = '製程缺 ' . $r['miss_pc'] . ' 筆';
                    return $r['quote_no'] . '（' . implode('、', $m) . '）';
                }, $missRows);
                throw new Exception('以下報價單尚未補齊，不可轉入正式報價單：' . implode('、', $names) . '。請先於報價單快速轉移頁補齊料號ID與製程。');
            }
            // 填表人：ERP直接匯入的資料本身沒有真實填表人資訊（created_by 目前記的是執行匯入的管理員），
            // 轉正式時一併改標成業務公用帳號(id=99993)，避免誤植成管理員本人「製表」；
            // 若該筆已被其他方式改過 note（代表非本次匯入的原樣資料），視為已有填表人資訊，不覆蓋。
            $stmt = $pdo->prepare("
                UPDATE quotation_list
                SET pending_review = 0,
                    -- 用前綴比對而不是 =：本頁的「帶入備註」會在這行底下追加【規格備註】區塊，
                    -- 用等號比對會變成「加了備註的單就抓不到填表人」而且完全不會報錯
                    -- （刻意不用 LEFT(note,N)——中文字數很容易數錯，實測就先寫成 14 而漏掉，LIKE 前綴沒有這個風險）
                    created_by = IF(note LIKE 'ERP直接匯入補建歷史資料%', '99993', created_by),
                    updated_by = ?, updated_at = NOW()
                WHERE quote_id IN ($ph) AND pending_review = 1
            ");
            $stmt->execute(array_merge([$user_id], $ids));
            // 核准欄位刻意留空（approval_status 維持既有值/預設 none，不設 approved_by/approved_by_name/approved_at）：
            // 系統無法可靠回推「該歷史日期當時的業務主管」是誰（人員部門職位無歷史版本紀錄），
            // 與其虛構一個現在的主管簽在幾年前的日期上，不如誠實留空；也因此不會觸發「待核准」通知。
            $response = ['success' => true, 'updated' => $stmt->rowCount()];
            break;
        }

        // ══════════════════════════════════════════════════════════════════
        // 報價單號搜尋 → 修改料號／料號ID／製程標籤（2026-09-03）
        //   說明與設計理由見上方 qsedit_* 函式群的註解。
        //   刻意不掛 pending_review 的限制：這一組就是為了修正「已經轉成正式」的匯入單而做的。
        // ══════════════════════════════════════════════════════════════════

        // 依報價單號搜尋（含已轉正式）。回傳每張單的待補件統計，讓畫面能標出還缺什麼。
        case 'qsedit_search': {
            $term = trim($_GET['term'] ?? $_POST['term'] ?? '');
            if ($term === '') throw new Exception('請輸入報價單號');
            // 全站搜尋鐵則：LIKE '%詞%'，不要用 ngram FULLTEXT（單號含「-」時片語比對會回 0 筆）
            $stmt = $pdo->prepare("
                SELECT ql.quote_id, ql.quote_no, ql.quote_date, ql.client_id, ql.client_name,
                       ql.pending_review, ql.total_amount,
                       COUNT(qi.item_id) AS item_count,
                       SUM(qi.d_setting_d_id IS NULL) AS items_no_dsetting,
                       SUM(NOT EXISTS (SELECT 1 FROM quotation_item_process_map m WHERE m.quotation_item_id = qi.item_id)
                           AND (qi.process_notes IS NULL OR qi.process_notes = '')
                           AND qi.note_only = 0) AS items_no_process
                FROM quotation_list ql
                LEFT JOIN quotation_item qi ON qi.quote_id = ql.quote_id
                WHERE ql.quote_no LIKE ?
                GROUP BY ql.quote_id
                ORDER BY ql.quote_no DESC
                LIMIT 50
            ");
            $stmt->execute(['%' . $term . '%']);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $response = ['success' => true, 'data' => $rows, 'truncated' => count($rows) >= 50];
            break;
        }

        // 修改料號文字。已綁定料號ID的項目改了文字＝這一列指到的東西變了，舊的綁定一定是錯的，
        // 所以一律自動解除綁定（使用者拍板），不留下「文字寫 A、實際綁到 B 的圖面與檢驗標準」這種看不出來的錯。
        // 例外：改成的文字剛好等於主檔料號時代表只是把文字補正回一致，綁定保留。
        case 'qsedit_set_partno': {
            qsedit_require_perm($pdo, (int)$user_id);
            $item_id = intval($_POST['item_id'] ?? 0);
            $partNo  = trim($_POST['part_no'] ?? '');
            if (!$item_id) throw new Exception('缺少項目');
            if ($partNo === '') throw new Exception('料號不可為空白');
            // 前端已用 maxlength 擋一次，後端同規則再擋（鐵律8）；欄位是 varchar(30)，超過會被 MySQL 靜默截斷
            if (mb_strlen($partNo) > 30) throw new Exception('料號最多 30 個字（目前 ' . mb_strlen($partNo) . ' 個字）');

            $row = qsedit_item_row($pdo, $item_id);
            $old = (string)$row['product_id'];
            if ($old === $partNo) { $response = ['success' => true, 'changed' => false, 'unbound' => false]; break; }

            $unbind = false;
            if ($row['d_setting_d_id']) {
                $dq = $pdo->prepare("SELECT D_Setting_Id FROM d_setting WHERE d_id=?");
                $dq->execute([(int)$row['d_setting_d_id']]);
                $masterNo = (string)$dq->fetchColumn();
                $unbind = (strcasecmp(trim($masterNo), $partNo) !== 0);
            }
            if ($unbind) {
                $pdo->prepare("UPDATE quotation_item SET product_id=?, d_setting_d_id=NULL, updated_at=NOW() WHERE item_id=?")
                    ->execute([$partNo, $item_id]);
            } else {
                $pdo->prepare("UPDATE quotation_item SET product_id=?, updated_at=NOW() WHERE item_id=?")
                    ->execute([$partNo, $item_id]);
            }
            $pdo->prepare("UPDATE quotation_list SET updated_by=?, updated_at=NOW() WHERE quote_id=?")
                ->execute([$user_id, (int)$row['quote_id']]);
            qsedit_log($pdo, (int)$row['quote_id'], (int)$user_id,
                       '快速轉移頁修改料號：' . $old . ' → ' . $partNo . ($unbind ? '（已自動解除料號ID綁定）' : ''),
                       ['item_id' => $item_id, 'field' => 'product_id', 'old' => $old, 'new' => $partNo,
                        'unbound_d_id' => $unbind ? (int)$row['d_setting_d_id'] : null]);
            $response = ['success' => true, 'changed' => true, 'unbound' => $unbind];
            break;
        }

        // 綁定／解除綁定料號ID（d_id=0＝解除）。綁定時比照 quick_bind_item_dsetting 把料號文字
        // 同步成主檔料號，兩者才不會分岔。
        case 'qsedit_bind': {
            qsedit_require_perm($pdo, (int)$user_id);
            $item_id = intval($_POST['item_id'] ?? 0);
            $d_id    = intval($_POST['d_id'] ?? 0);
            if (!$item_id) throw new Exception('缺少項目');
            $row = qsedit_item_row($pdo, $item_id);

            if ($d_id <= 0) {
                if (!$row['d_setting_d_id']) { $response = ['success' => true, 'changed' => false]; break; }
                $pdo->prepare("UPDATE quotation_item SET d_setting_d_id=NULL, updated_at=NOW() WHERE item_id=?")->execute([$item_id]);
                $pdo->prepare("UPDATE quotation_list SET updated_by=?, updated_at=NOW() WHERE quote_id=?")
                    ->execute([$user_id, (int)$row['quote_id']]);
                qsedit_log($pdo, (int)$row['quote_id'], (int)$user_id,
                           '快速轉移頁解除料號ID綁定：' . $row['product_id'],
                           ['item_id' => $item_id, 'field' => 'd_setting_d_id', 'old' => (int)$row['d_setting_d_id'], 'new' => null]);
                $response = ['success' => true, 'changed' => true, 'd_id' => null, 'product_id' => $row['product_id']];
                break;
            }

            $dq = $pdo->prepare("SELECT D_Setting_Id FROM d_setting WHERE d_id=?");
            $dq->execute([$d_id]);
            $tds = $dq->fetchColumn();
            if ($tds === false) throw new Exception('找不到此料號ID');
            $pdo->prepare("UPDATE quotation_item SET d_setting_d_id=?, product_id=?, updated_at=NOW() WHERE item_id=?")
                ->execute([$d_id, $tds, $item_id]);
            $pdo->prepare("UPDATE quotation_list SET updated_by=?, updated_at=NOW() WHERE quote_id=?")
                ->execute([$user_id, (int)$row['quote_id']]);
            qsedit_log($pdo, (int)$row['quote_id'], (int)$user_id,
                       '快速轉移頁綁定料號ID：' . $row['product_id'] . ' → #' . $d_id . '（' . $tds . '）',
                       ['item_id' => $item_id, 'field' => 'd_setting_d_id',
                        'old' => $row['d_setting_d_id'] ? (int)$row['d_setting_d_id'] : null, 'new' => $d_id,
                        'product_id_old' => (string)$row['product_id'], 'product_id_new' => (string)$tds]);
            $response = ['success' => true, 'changed' => true, 'd_id' => $d_id, 'product_id' => $tds];
            break;
        }

        // 修改製程標籤（寫入規則與 quick_set_item_process 共用同一支 qsedit_write_process）
        case 'qsedit_set_process': {
            qsedit_require_perm($pdo, (int)$user_id);
            $item_id = intval($_POST['item_id'] ?? 0);
            if (!$item_id) throw new Exception('缺少項目');
            $row = qsedit_item_row($pdo, $item_id);
            $oq = $pdo->prepare("SELECT process_notes FROM quotation_item WHERE item_id=?");
            $oq->execute([$item_id]);
            $oldNotes = $oq->fetchColumn();
            $procNotes = qsedit_write_process($pdo, $item_id, (string)($_POST['process_nos'] ?? ''),
                                              (string)($_POST['sub_tag_ids'] ?? ''), (string)($_POST['group_type'] ?? ''));
            $pdo->prepare("UPDATE quotation_list SET updated_by=?, updated_at=NOW() WHERE quote_id=?")
                ->execute([$user_id, (int)$row['quote_id']]);
            qsedit_log($pdo, (int)$row['quote_id'], (int)$user_id,
                       '快速轉移頁修改製程標籤：' . $row['product_id'],
                       ['item_id' => $item_id, 'field' => 'process_notes',
                        'old' => $oldNotes === false ? null : $oldNotes, 'new' => $procNotes]);
            $response = ['success' => true, 'process_notes' => $procNotes];
            break;
        }

        // 修改數量與數量單位（2026-09-07）
        //   跟料號一樣是「已轉正式之後才發現匯入的數字不對」時的修正入口，一樣只走這一支、一樣留變更紀錄。
        //   數量一改，這一筆的金額（amount＝數量×單價）與整張單的總金額都要跟著重算——
        //   只改 quantity 不重算的話，畫面上數量變了、金額卻還是舊的，而且完全不會報錯。
        //   階梯報價的項目數量是由各階距決定的（報價單管理頁那邊的數量欄本來就是反灰的），
        //   這裡一律擋下數量的異動，只開放單位。
        case 'qsedit_set_qty': {
            qsedit_require_perm($pdo, (int)$user_id);
            $item_id = intval($_POST['item_id'] ?? 0);
            if (!$item_id) throw new Exception('缺少項目');
            $row = qsedit_item_row($pdo, $item_id);

            $r = qsedit_apply_qty($pdo, $row, (string)($_POST['quantity'] ?? ''), (string)($_POST['unit'] ?? ''),
                                  qsedit_unit_options($pdo));
            if (!$r['changed']) { $response = ['success' => true, 'changed' => false]; break; }

            [$totalOld, $totalNew] = qsedit_sync_total($pdo, (int)$row['quote_id']);
            $pdo->prepare("UPDATE quotation_list SET updated_by=?, updated_at=NOW() WHERE quote_id=?")
                ->execute([$user_id, (int)$row['quote_id']]);

            qsedit_log($pdo, (int)$row['quote_id'], (int)$user_id,
                       '快速轉移頁修改數量：' . $row['product_id'] . ' ' . $r['old_quantity'] . ' ' . $r['old_unit'] .
                       ' → ' . $r['quantity'] . ' ' . $r['unit'],
                       ['item_id' => $item_id, 'field' => 'quantity_unit',
                        'old' => ['quantity' => $r['old_quantity'], 'unit' => $r['old_unit'], 'amount' => $r['old_amount']],
                        'new' => ['quantity' => $r['quantity'], 'unit' => $r['unit'], 'amount' => $r['amount']],
                        'total_amount_old' => $totalOld, 'total_amount_new' => $totalNew]);

            $response = ['success' => true, 'changed' => true, 'quantity' => $r['quantity'], 'unit' => $r['unit'],
                         'amount' => $r['amount'], 'total_amount' => $totalNew,
                         'total_changed' => (abs($totalNew - $totalOld) > 0.005)];
            break;
        }

        // 批次修改數量／單位（2026-09-07）
        //   同一張報價單裡勾選多筆，一次改成同一個數量或同一個單位（兩個欄位各自可留空＝不變更）。
        //   舊匯入資料常見「整張單的單位都打錯」「整張單的數量都是 0」，一列一列改沒有意義。
        //   規則與單筆完全一樣（共用 qsedit_apply_qty），差別只在：
        //     ・驗不過的那一筆「略過並回報原因」，不整批中止——否則整張單裡只要有一筆階梯報價，
        //       其餘二十筆就全部改不了，而且使用者看不出來是哪一筆卡住。
        //     ・總金額最後只重算一次，變更紀錄也只寫一筆（逐筆寫會把變更紀錄洗成幾十列）。
        case 'qsedit_set_qty_batch': {
            qsedit_require_perm($pdo, (int)$user_id);
            $ids = json_decode((string)($_POST['item_ids'] ?? '[]'), true);
            if (!is_array($ids)) $ids = [];
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($v) => $v > 0)));
            if (!$ids) throw new Exception('請先勾選要修改的項目');
            if (count($ids) > 300) throw new Exception('一次最多修改 300 筆');

            // 「沒有送這個參數」＝不變更；送了空字串則照單筆的規則驗（會被擋下並說明原因）
            $qtyRaw = array_key_exists('quantity', $_POST) ? (string)$_POST['quantity'] : null;
            $unitIn = array_key_exists('unit', $_POST)     ? (string)$_POST['unit']     : null;
            if ($qtyRaw === null && $unitIn === null) throw new Exception('請至少填寫要修改的數量或單位');
            // 值本身就填錯（不是整數、超過上限）是「這一次批次修改」的錯，不是某一筆項目的錯，
            // 先整批擋下並說明原因；逐筆略過的話會回一個「成功 0 筆」看起來像沒事發生
            if ($qtyRaw !== null) {
                $qtyChk = trim($qtyRaw);
                if ($qtyChk === '' || !preg_match('/^\d+$/', $qtyChk)) throw new Exception('數量請填 0 以上的整數');
                if ((int)$qtyChk > 999999999) throw new Exception('數量超過上限（999,999,999）');
            }

            $units = qsedit_unit_options($pdo);
            $ph    = implode(',', array_fill(0, count($ids), '?'));
            $rows  = $pdo->prepare("SELECT qi.item_id, qi.quote_id, qi.product_id, qi.quantity, qi.unit,
                                           qi.unit_price, qi.amount, qi.is_tiered
                                    FROM quotation_item qi WHERE qi.item_id IN ($ph)");
            $rows->execute($ids);
            $items = $rows->fetchAll(PDO::FETCH_ASSOC);
            if (!$items) throw new Exception('找不到報價項目');
            // 一次只處理同一張報價單（畫面上本來就是在同一張單裡勾選）：跨單批改的話總金額要重算好幾張，
            // 變更紀錄也不知道該寫在哪一張單上
            $quoteIds = array_values(array_unique(array_map(fn($r) => (int)$r['quote_id'], $items)));
            if (count($quoteIds) > 1) throw new Exception('一次只能修改同一張報價單裡的項目');
            $quoteId = $quoteIds[0];

            $applied = []; $skipped = []; $unchanged = 0;
            $pdo->beginTransaction();
            try {
                foreach ($items as $row) {
                    try {
                        $r = qsedit_apply_qty($pdo, $row, $qtyRaw, $unitIn, $units);
                        if (!$r['changed']) { $unchanged++; continue; }
                        $applied[] = ['item_id' => (int)$row['item_id'], 'product_id' => (string)$row['product_id'],
                                      'old' => ['quantity' => $r['old_quantity'], 'unit' => $r['old_unit'], 'amount' => $r['old_amount']],
                                      'new' => ['quantity' => $r['quantity'], 'unit' => $r['unit'], 'amount' => $r['amount']]];
                    } catch (Exception $e) {
                        $skipped[] = ['item_id' => (int)$row['item_id'], 'product_id' => (string)$row['product_id'],
                                      'reason' => $e->getMessage()];
                    }
                }
                [$totalOld, $totalNew] = qsedit_sync_total($pdo, $quoteId);
                $pdo->prepare("UPDATE quotation_list SET updated_by=?, updated_at=NOW() WHERE quote_id=?")
                    ->execute([$user_id, $quoteId]);
                $pdo->commit();
            } catch (Exception $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }

            $what = [];
            if ($qtyRaw !== null) $what[] = '數量→' . trim($qtyRaw);
            if ($unitIn !== null) $what[] = '單位→' . trim($unitIn);
            qsedit_log($pdo, $quoteId, (int)$user_id,
                       '快速轉移頁批次修改數量（' . implode('、', $what) . '）：成功 ' . count($applied) .
                       ' 筆、略過 ' . count($skipped) . ' 筆',
                       ['field' => 'quantity_unit_batch', 'request' => ['quantity' => $qtyRaw, 'unit' => $unitIn],
                        'applied' => $applied, 'skipped' => $skipped, 'unchanged' => $unchanged,
                        'total_amount_old' => $totalOld, 'total_amount_new' => $totalNew]);

            $response = ['success' => true, 'applied' => count($applied), 'unchanged' => $unchanged,
                         'skipped' => $skipped, 'items' => $applied, 'total_amount' => $totalNew,
                         'total_changed' => (abs($totalNew - $totalOld) > 0.005)];
            break;
        }

        // ── 改成階梯數量計價：跳窗要用的資料（規則與設計理由見上方 qsedit_tier_* 函式群）──
        //   勾選的那幾列＋各自的既有階距＋「這幾列上面綁著哪些訂單」。
        //   訂單綁定一定要在按下去之前就讓人看到，按完才說「順便改了三張訂單的報價綁定」是不行的。
        case 'qsedit_tier_info': {
            qsedit_require_perm($pdo, (int)$user_id);
            $ids  = json_decode((string)($_POST['item_ids'] ?? $_GET['item_ids'] ?? '[]'), true);
            $info = qsedit_tier_items($pdo, is_array($ids) ? $ids : []);
            $info['orders'] = qsedit_tier_orders($pdo, array_map(fn($r) => (int)$r['item_id'], $info['items']));
            $response = ['success' => true, 'data' => $info];
            break;
        }

        // ── 改成階梯數量計價：寫入 ──
        //   keep_item_id＝留下來當階梯項目的那一列，其餘勾選的列會被收成階距後刪除。
        //   只勾一列時 dropIds 為空＝單純把那一列轉成階梯，或改它既有的階距。
        case 'qsedit_set_tiers': {
            qsedit_require_perm($pdo, (int)$user_id);
            $ids  = json_decode((string)($_POST['item_ids'] ?? '[]'), true);
            $info = qsedit_tier_items($pdo, is_array($ids) ? $ids : []);
            $items   = $info['items'];
            $quoteId = (int)$info['quote_id'];

            $keepId = intval($_POST['keep_item_id'] ?? 0);
            $byId   = [];
            foreach ($items as $r) $byId[(int)$r['item_id']] = $r;
            if (!isset($byId[$keepId])) throw new Exception('請指定要保留哪一列當作階梯項目');
            $dropIds = array_values(array_diff(array_keys($byId), [$keepId]));

            $tiersIn = json_decode((string)($_POST['tiers'] ?? '[]'), true);
            $tiers   = qsedit_tier_normalize(is_array($tiersIn) ? $tiersIn : []);

            // 規格：留空＝不動；單位只收單位主檔裡有的（與 qsedit_apply_qty 同一份來源）
            $spec = array_key_exists('specification', $_POST) ? trim((string)$_POST['specification']) : null;
            if ($spec !== null && mb_strlen($spec) > 100) throw new Exception('品名規格最多 100 個字');
            $unit = null;
            if (array_key_exists('unit', $_POST) && trim((string)$_POST['unit']) !== '') {
                $unit  = trim((string)$_POST['unit']);
                $units = qsedit_unit_options($pdo);
                if ($unit !== (string)$byId[$keepId]['unit'] && !in_array($unit, $units, true)) {
                    throw new Exception('數量單位「' . $unit . '」不在單位主檔內，請先到庫存單位設定新增');
                }
            }
            // 料號ID：保留的那一列沒綁、而被收掉的列剛好綁著同一個，就一起帶過來
            //（不帶的話合併完反而比原本少了一個綁定，而那個綁定本來就是對的）
            $dsid = null;
            if (empty($byId[$keepId]['d_setting_d_id']) && $dropIds) {
                $cand = array_values(array_unique(array_filter(array_map(
                    fn($i) => (int)($byId[$i]['d_setting_d_id'] ?? 0), $dropIds))));
                if (count($cand) === 1) $dsid = $cand[0];
            }

            // 分配表要在交易外先確認存在（CREATE TABLE 在交易中會造成隱式 commit）
            if ($dropIds) {
                require_once __DIR__ . '/../common/trace_chain_lib.php';
                tc_order_quote_ensure($pdo);
            }

            $before = ['keep' => $byId[$keepId], 'drop' => array_map(fn($i) => $byId[$i], $dropIds)];
            $pdo->beginTransaction();
            try {
                $w = qsedit_tier_write($pdo, $keepId, $dropIds, $tiers, $spec, $unit, $dsid, $user_id);
                [$totalOld, $totalNew] = qsedit_sync_total($pdo, $quoteId);
                $pdo->prepare("UPDATE quotation_list SET updated_by=?, updated_at=NOW() WHERE quote_id=?")
                    ->execute([$user_id, $quoteId]);
                $pdo->commit();
            } catch (Exception $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }

            // 被收掉的那幾列一律完整留在變更紀錄裡（料號、規格、數量、單價），事後查得到原本是什麼
            $tierTxt = implode('、', array_map(
                fn($t) => $t['qty_min'] . '～' . ($t['qty_max'] === null ? '以上' : $t['qty_max']) . ' @' . rtrim(rtrim(number_format($t['unit_price'], 6, '.', ''), '0'), '.'),
                $tiers));
            qsedit_log($pdo, $quoteId, (int)$user_id,
                       '快速轉移頁改成階梯數量計價：' . (string)$byId[$keepId]['product_id'] .
                       '（' . count($tiers) . ' 段階距' . ($dropIds ? ('，收掉 ' . count($dropIds) . ' 列') : '') . '）',
                       ['field' => 'tiered', 'keep_item_id' => $keepId, 'dropped_item_ids' => $dropIds,
                        'before' => $before, 'tiers' => $tiers, 'tiers_text' => $tierTxt,
                        'specification' => $spec, 'unit' => $unit, 'd_setting_d_id' => $dsid,
                        'orders_repointed' => $w['orders'],
                        'amount' => $w['amount'], 'total_amount_old' => $totalOld, 'total_amount_new' => $totalNew]);

            $response = ['success' => true, 'keep_item_id' => $keepId, 'dropped' => count($dropIds),
                         'tiers' => count($tiers), 'amount' => $w['amount'],
                         'orders_repointed' => $w['orders'], 'total_amount' => $totalNew,
                         'total_changed' => (abs($totalNew - $totalOld) > 0.005)];
            break;
        }

        // ══════════════════════════════════════════════════════════════════
        // 整張報價單變更客戶（2026-08-28）
        //   實作全部收在 src/common/quote_customer_lib.php，本區塊只做守門與參數轉接。
        //   權限：功能碼 quotation_change_customer（或系統管理員 all）。頁面上會隱藏按鈕，
        //   但**後端一定要再擋一次**（鐵律8）——這三個動作會一次改動料號主檔、訂單與 BOM。
        // ══════════════════════════════════════════════════════════════════
        case 'qcc_scan': {
            if (!qcc_can_change_customer($pdo, (int)$user_id)) throw new Exception('您沒有「整張報價單變更客戶」的權限');
            $quote_id    = intval($_POST['quote_id'] ?? $_GET['quote_id'] ?? 0);
            $customer_id = trim($_POST['customer_id'] ?? $_GET['customer_id'] ?? '');
            if (!$quote_id) throw new Exception('缺少報價單ID');
            $response = ['success' => true, 'data' => qcc_scan_quote($pdo, $quote_id, $customer_id)];
            break;
        }

        case 'qcc_apply': {
            if (!qcc_can_change_customer($pdo, (int)$user_id)) throw new Exception('您沒有「整張報價單變更客戶」的權限');
            $quote_id    = intval($_POST['quote_id'] ?? 0);
            $customer_id = trim($_POST['customer_id'] ?? '');
            $confirmed   = !empty($_POST['confirmed']) && $_POST['confirmed'] !== '0';
            $withParts   = !isset($_POST['with_parts']) || ($_POST['with_parts'] !== '0' && $_POST['with_parts'] !== 'false');
            if (!$quote_id || $customer_id === '') throw new Exception('缺少報價單或客戶代碼');
            $response = ['success' => true, 'data' => qcc_apply_customer($pdo, $quote_id, $customer_id, (int)$user_id, $confirmed, $withParts)];
            break;
        }

        case 'qcc_clone_parts': {
            if (!qcc_can_change_customer($pdo, (int)$user_id)) throw new Exception('您沒有「整張報價單變更客戶」的權限');
            $quote_id    = intval($_POST['quote_id'] ?? 0);
            $customer_id = trim($_POST['customer_id'] ?? '');
            if (!$quote_id || $customer_id === '') throw new Exception('缺少報價單或客戶代碼');
            $response = ['success' => true, 'data' => qcc_clone_parts_for_customer($pdo, $quote_id, $customer_id, (int)$user_id)];
            break;
        }

        case 'save_customer':
            $id      = $_POST['customer_id_modal'] ?? '';
            $name    = $_POST['customer_name_modal'] ?? '';
            $addr    = $_POST['customer_address_modal'] ?? '';
            $tel     = $_POST['customer_tel_modal'] ?? '';
            $fax     = $_POST['customer_fax_modal'] ?? '';
            $taxId   = $_POST['customer_taxid_modal'] ?? '';
            $contact = trim($_POST['customer_contact_modal'] ?? '');
            if (empty($name)) throw new Exception('客戶名稱不可為空');

            $pdo->beginTransaction();
            try {
                if (empty($id)) {
                    if (empty($_POST['customer_id_new'])) throw new Exception('新增客戶時，客戶代碼不可為空');
                    $id = $_POST['customer_id_new'];
                    $chk = $pdo->prepare("SELECT COUNT(*) FROM customer_list WHERE customer_id=?");
                    $chk->execute([$id]);
                    if ($chk->fetchColumn() > 0) throw new Exception('客戶代碼已存在');
                    $pdo->prepare("INSERT INTO customer_list (customer_id,customer,customer_address,customer_tel,customer_fax,tax_id,is_inactive,Created_By) VALUES (?,?,?,?,?,?,0,?)")->execute([$id,$name,$addr,$tel,$fax,$taxId,$user_id]);
                } else {
                    $pdo->prepare("UPDATE customer_list SET customer=?,customer_address=?,customer_tel=?,customer_fax=?,tax_id=?,Modified_By=?,Modified_At=NOW() WHERE customer_id=?")->execute([$name,$addr,$tel,$fax,$taxId,$user_id,$id]);
                }
                if ($contact !== '') {
                    $chkC = $pdo->prepare("SELECT contact_id FROM customer_contacts WHERE customer_id=? AND is_primary=1 LIMIT 1");
                    $chkC->execute([$id]);
                    $existC = $chkC->fetchColumn();
                    if ($existC) {
                        $pdo->prepare("UPDATE customer_contacts SET name=? WHERE contact_id=?")->execute([$contact, $existC]);
                    } else {
                        $pdo->prepare("INSERT INTO customer_contacts (customer_id,name,is_primary,sort_order) VALUES (?,?,1,0)")->execute([$id, $contact]);
                    }
                }
                $pdo->commit();
            } catch (Exception $e) {
                $pdo->rollBack();
                throw $e;
            }
            $response = ['success' => true, 'message' => '客戶資料已儲存', 'customer_id' => $id];
            break;

        case 'save_part_info':
            $d_id      = $_POST['d_id']        ?? null;
            $part_no   = trim($_POST['part_no'] ?? '');
            $type      = $_POST['type']         ?? 'N';
            $cust_id   = $_POST['customer_id']  ?? null;
            $revision  = $_POST['revision']     ?? '';
            $issue_date= !empty($_POST['issue_date']) ? $_POST['issue_date'] : null;
            $remark    = $_POST['remark']       ?? '';
            $gears_raw = $_POST['gears']        ?? '[]';
            $gears     = json_decode($gears_raw, true) ?: [];
            if (empty($part_no)) throw new Exception('料號不可為空');
            // 工件總長：新增料號時必填（修改既有料號不擋）。必填與否讀主檔管理標籤字典的 is_required，
            // 本頁不自己訂一套；前端已擋一次，這裡同規則再擋一次避免直打 API 繞過（鐵律8）。
            // 註：這個跳窗只放得下「工件總長」一個標籤，所以只檢查它；其他標籤若被管理員設成必填，
            //     由主檔管理那一頁把關（在這裡擋會變成從報價單一支新料號都建不出來）。
            if (empty($d_id)) {
                if (eg_workpiece_length_required($pdo, (string)$type)
                    && trim((string)($_POST['workpiece_length'] ?? '')) === '') {
                    throw new Exception('「工件總長」為必填，請先填寫');
                }
                if (trim((string)($_POST['workpiece_length'] ?? '')) !== '' && !is_numeric(trim((string)$_POST['workpiece_length']))) {
                    throw new Exception('工件總長請輸入數字（mm）');
                }
            }
            $cust_id = ($cust_id !== '' && $cust_id !== null) ? $cust_id : null;
            eg_workpiece_length_ensure($pdo);   // 欄位不存在才下 DDL，必須在交易之外

            $pdo->beginTransaction();

            // ── 查重：料號 + 客戶 相同即視為重複（版次/發行日不參與判斷）──
            // 客戶 NULL 視為「無客戶」，兩筆都 NULL 也算相同
            if (!empty($d_id)) {
                // 更新模式：排除自身
                $dup_stmt = $pdo->prepare("
                    SELECT d_id FROM d_setting
                    WHERE D_Setting_Id = ?
                      AND (
                            (Customer_Id = ? AND Customer_Id IS NOT NULL)
                         OR (Customer_Id IS NULL AND ? IS NULL)
                      )
                      AND d_id <> ?
                    LIMIT 1
                ");
                $dup_stmt->execute([$part_no, $cust_id, $cust_id, $d_id]);
            } else {
                // 新增模式
                $dup_stmt = $pdo->prepare("
                    SELECT d_id FROM d_setting
                    WHERE D_Setting_Id = ?
                      AND (
                            (Customer_Id = ? AND Customer_Id IS NOT NULL)
                         OR (Customer_Id IS NULL AND ? IS NULL)
                      )
                    LIMIT 1
                ");
                $dup_stmt->execute([$part_no, $cust_id, $cust_id]);
            }
            $exist_id = $dup_stmt->fetchColumn();
            if ($exist_id) {
                $pdo->rollBack();
                // 查出既有資料的版次讓錯誤訊息更友善
                $exist_info = $pdo->prepare("SELECT D_Setting_Id, Revision, Issue_Date FROM d_setting WHERE d_id=?");
                $exist_info->execute([$exist_id]);
                $ei = $exist_info->fetch(PDO::FETCH_ASSOC);
                $hint = '';
                if (!empty($ei['Revision']))   $hint .= ' 版次：' . $ei['Revision'];
                if (!empty($ei['Issue_Date'])) $hint .= ' 發行日：' . $ei['Issue_Date'];
                throw new Exception("已存在相同料號與客戶的資料（d_id={$exist_id}{$hint}），不可重複建立。若要新版本請修改版次或發行日後再儲存。");
            }

            if (!empty($d_id)) {
                $pdo->prepare("UPDATE d_setting SET D_Setting_Id=?,Type=?,Customer_Id=?,Revision=?,Issue_Date=?,Remark=?,Modified_By=?,Modified_At=NOW() WHERE d_id=?")
                    ->execute([$part_no,$type,$cust_id,$revision,$issue_date,$remark,$user_id,$d_id]);
            } else {
                $pdo->prepare("INSERT INTO d_setting (D_Setting_Id,Type,Customer_Id,Revision,Issue_Date,Remark,Created_By,Created_At) VALUES (?,?,?,?,?,?,?,NOW())")
                    ->execute([$part_no,$type,$cust_id,$revision,$issue_date,$remark,$user_id]);
                $d_id = (int)$pdo->lastInsertId();
            }
            // 齒輪規格：與主檔管理（views/pages/master_data_management.php）**同一支**寫入函式，
            // 30 欄全寫（模數的 DP/CP 標記、齒輪等級、鏈輪與花鍵尺寸都在內），所以不再需要
            // gear_save_lib 的「把沒管到的欄位補回來」那一套——這張表單已經沒有管不到的欄位了。
            eg_gear_rows_save($pdo, (int)$d_id, ($type === 'G') ? $gears : [], (string)$user_id);

            // 工件總長：存在料號主檔本體欄位 d_setting.workpiece_length（與主檔管理「客戶」右側欄位同一筆資料，
            // 2026-10-14 起不再用標籤）。沒送這個欄位＝舊呼叫端，一律不要動它。
            if (array_key_exists('workpiece_length', $_POST)) {
                eg_workpiece_length_set($pdo, (int)$d_id, (string)$_POST['workpiece_length']);
            }
            $pdo->commit();
            $response = ['success' => true, 'message' => '料號資料儲存成功', 'd_id' => (int)$d_id];
            break;

        // ── 取單筆料號詳細資料（含齒輪） ──
        case 'get_part_detail':
            $d_id = intval($_GET['d_id'] ?? 0);
            if (!$d_id) throw new Exception('無效的料號 ID');
            $stmt = $pdo->prepare("SELECT d.*, c.customer AS Client_Name FROM d_setting d LEFT JOIN customer_list c ON d.Customer_Id = c.customer_id WHERE d.d_id = ?");
            $stmt->execute([$d_id]);
            $part = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$part) throw new Exception('找不到此料號');
            if ($part['Type'] === 'G') {
                // 帶出齒型名稱：該齒型若已在字典停用，前端才列得出那一列並選起來（否則一存檔就被洗成 NULL）
                $stmt_g = $pdo->prepare("SELECT g.*, t.type_name AS Gear_Type_Name
                                           FROM d_setting_gear g
                                           LEFT JOIN dict_gear_type t ON t.gear_type_id = g.Gear_Type
                                          WHERE g.d_setting_id = ? ORDER BY g.gear_id ASC");
                $stmt_g->execute([$d_id]);
                $part['gears'] = $stmt_g->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $part['gears'] = [];
            }
            // 工件總長讀的是料號主檔欄位（與主檔管理同一筆資料）
            $part['workpiece_length'] = eg_workpiece_length_get($pdo, (int)$d_id);
            $response = ['success' => true, 'data' => $part];
            break;

        // ── 刪除料號 ──
        case 'delete_part':
            $d_id = intval($_POST['d_id'] ?? 0);
            if (!$d_id) throw new Exception('無效的料號 ID');
            $pdo->prepare("DELETE FROM d_setting WHERE d_id=?")->execute([$d_id]);
            $response = ['success' => true, 'message' => '料號已刪除'];
            break;

        // ── 料號標籤字典 ──
        case 'get_part_labels':
            $rows = $pdo->query(
                "SELECT label_id, label_name, input_type FROM dict_label WHERE is_active=1 ORDER BY sort_order, label_id"
            )->fetchAll(PDO::FETCH_ASSOC);
            $response = ['success' => true, 'labels' => $rows];
            break;

        case 'get_part_label_subs':
            $lid = intval($_GET['label_id'] ?? 0);
            if (!$lid) { $response = ['success'=>true,'subs'=>[]]; break; }
            $stmt = $pdo->prepare(
                "SELECT sub_id, sub_name, is_enum FROM dict_label_sub WHERE label_id=? AND is_active=1 ORDER BY sort_order, sub_id"
            );
            $stmt->execute([$lid]);
            $subs = $stmt->fetchAll(PDO::FETCH_ASSOC);
            // 列舉型子標籤一併帶入孫子選項
            $opts_q = $pdo->prepare("SELECT option_value FROM dict_label_sub_option WHERE sub_id=? AND is_active=1 ORDER BY sort_order, option_id");
            foreach ($subs as &$s) {
                if (!empty($s['is_enum'])) {
                    $opts_q->execute([$s['sub_id']]);
                    $s['options'] = $opts_q->fetchAll(PDO::FETCH_COLUMN);
                } else {
                    $s['options'] = [];
                }
            }
            unset($s);
            $response = ['success' => true, 'subs' => $subs];
            break;

        // ── 齒輪規格查詢（by d_id 或 D_Setting_Id）──
        // ── 組合件資訊：是否組合件 + 子件清單 + 反查所屬母件（同子件可能屬多個組合件）──
        case 'get_bom_info':
            $did    = intval($_GET['d_id'] ?? 0);
            $partId = trim($_GET['part_id'] ?? '');
            if (!$did && $partId) {
                $s = $pdo->prepare("SELECT d_id FROM d_setting WHERE D_Setting_Id=? ORDER BY d_id DESC LIMIT 1");
                $s->execute([$partId]);
                $did = intval($s->fetchColumn() ?: 0);
            }
            if (!$did) { $response = ['success'=>true,'is_assembly'=>0,'children'=>[],'parents'=>[]]; break; }
            $s = $pdo->prepare("SELECT Is_Assembly FROM d_setting WHERE d_id=?");
            $s->execute([$did]);
            $isAsm = intval($s->fetchColumn() ?: 0);
            $children = [];
            if ($isAsm) {
                $s = $pdo->prepare(
                    "SELECT c.d_id AS child_d_id, c.D_Setting_Id AS part_no, c.Spec_No AS spec_no,
                            b.standard_qty, b.Remark_Bom
                     FROM d_setting_bom b
                     JOIN d_setting c ON c.d_id = b.child_d_id
                     WHERE b.parent_d_id = ? ORDER BY b.bom_id ASC"
                );
                $s->execute([$did]);
                $children = $s->fetchAll(PDO::FETCH_ASSOC);
            }
            $s = $pdo->prepare(
                "SELECT DISTINCT p.D_Setting_Id AS part_no
                 FROM d_setting_bom b
                 JOIN d_setting p ON p.d_id = b.parent_d_id
                 WHERE b.child_d_id = ? ORDER BY p.D_Setting_Id ASC"
            );
            $s->execute([$did]);
            $parents = $s->fetchAll(PDO::FETCH_COLUMN);
            $response = ['success'=>true, 'is_assembly'=>$isAsm, 'children'=>$children, 'parents'=>$parents];
            break;

        case 'get_gear_specs':
            $did    = intval($_GET['d_id'] ?? 0);
            $partId = trim($_GET['part_id'] ?? '');
            // 若無 d_id，用 D_Setting_Id 查
            // 優先找「同 D_Setting_Id 中有齒輪資料的最新 d_id」，避免多版本料號找到無齒輪規格的版本
            if (!$did && $partId) {
                $s = $pdo->prepare("
                    SELECT d.d_id FROM d_setting d
                    INNER JOIN d_setting_gear g ON g.d_setting_id = d.d_id
                    WHERE d.D_Setting_Id = ?
                    ORDER BY d.d_id DESC LIMIT 1
                ");
                $s->execute([$partId]);
                $did = intval($s->fetchColumn() ?: 0);
                // 備援：取最新 d_id（即使無齒輪資料）
                if (!$did) {
                    $s2 = $pdo->prepare("SELECT d_id FROM d_setting WHERE D_Setting_Id=? ORDER BY d_id DESC LIMIT 1");
                    $s2->execute([$partId]);
                    $did = intval($s2->fetchColumn() ?: 0);
                }
            }
            if (!$did) { $response = ['success'=>true,'gears'=>[],'spec_text'=>'']; break; }
            $stmt = $pdo->prepare(
                "SELECT * FROM d_setting_gear WHERE d_setting_id = ? ORDER BY gear_id ASC"
            );
            $stmt->execute([$did]);
            // spec_text＝要顯示在畫面上的那一行，**由後端用共用 gear_spec_lib 組好**（2026-09-22）。
            // 前端不可以再拿 gears 自己拼一次：那份自刻版本會把 DP/CP 印成 M，也不吃齒型樣板。
            $response = ['success'=>true,
                         'gears'     => $stmt->fetchAll(PDO::FETCH_ASSOC),
                         'spec_text' => eg_gear_spec_for_part($pdo, $did) ?? ''];
            break;

        // ── 歷史報價查詢：同客戶 + 同料號 ──
        case 'get_price_history':
            $client  = $_GET['client_name'] ?? '';
            $product = $_GET['product_id']  ?? '';
            if (!$client || !$product) throw new Exception('缺少客戶或料號參數');
            $stmt = $pdo->prepare("
                SELECT
                    ql.quote_id, ql.quote_no, ql.quote_date, ql.currency, ql.is_negotiation,
                    qi.item_id, qi.quantity, qi.unit_price, qi.amount, qi.is_tiered,
                    qi.specification,
                    -- 以下四欄為「歷史製程比對／開新分頁檢視」新增（2026-09-07）：
                    -- process_notes 才是製程的精確來源（存 sub_tag_id 清單），processes 只是攤平後的製程代號
                    qi.product_id, qi.unit, qi.process_notes, qi.process_group_type,
                    GROUP_CONCAT(DISTINCT qipm.process_no ORDER BY qipm.process_no) AS processes
                FROM quotation_item qi
                JOIN quotation_list ql ON qi.quote_id = ql.quote_id
                LEFT JOIN quotation_item_process_map qipm ON qi.item_id = qipm.quotation_item_id
                WHERE ql.client_name = ? AND qi.product_id = ?
                GROUP BY qi.item_id
                ORDER BY ql.quote_date DESC, ql.quote_id DESC
                LIMIT 20
            ");
            $stmt->execute([$client, $product]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            // 附上階梯資料
            foreach ($rows as &$row) {
                if ($row['is_tiered']) {
                    $st = $pdo->prepare("SELECT * FROM quotation_item_tier WHERE item_id=? ORDER BY sort_order,qty_min");
                    $st->execute([$row['item_id']]);
                    $row['tiers'] = $st->fetchAll(PDO::FETCH_ASSOC);
                } else {
                    $row['tiers'] = [];
                }
            }
            unset($row);
            $response = ['success' => true, 'data' => $rows];
            break;

        // ── 審核通知對象：職級清單＋目前簽核者，供設定畫面即時預覽（2026-09-09）──
        // 只給有報價單設定權限的人看（內容是全公司主管的職務名單）。
        case 'notify_exclude_info': {
            require_once __DIR__ . '/../common/rbac.php';
            $_pf = [];
            try { $_pf = rbac_user_features($pdo, (int)$user_id); } catch (Exception $_e) { $_pf = []; }
            if (!rbac_has($_pf, 'all') && !rbac_has($_pf, 'quotation_settings')) {
                throw new Exception('沒有報價單設定權限');
            }
            $excl = eg_quotation_notify_exclude_levels($pdo);

            // 職級清單：一律查目前實際的職稱資料組出來，不寫死任何一份對照表（鐵律4）
            $lvRows = $pdo->query("SELECT pl.level, GROUP_CONCAT(p.name ORDER BY p.sort_order, p.id SEPARATOR '、') AS positions
                                   FROM position_level pl JOIN position p ON p.id = pl.position_id
                                   WHERE pl.level IS NOT NULL GROUP BY pl.level ORDER BY pl.level")->fetchAll(PDO::FETCH_ASSOC);
            $levels = [];
            foreach ($lvRows as $r) {
                $levels[] = ['level' => (int)$r['level'], 'positions' => (string)$r['positions'], 'excluded' => in_array((int)$r['level'], $excl, true)];
            }
            $levels[] = ['level' => -1, 'positions' => '（職稱沒有設定職級的人）', 'excluded' => in_array(-1, $excl, true)];

            // 目前具簽核權者：顯示他的職務與代表職級，並標出這份設定會不會把他排掉
            $signers = eg_quotation_signers($pdo);
            $lvMap   = eg_quotation_user_level_map($pdo, $signers);
            $people  = [];
            if ($signers) {
                $in = implode(',', array_map('intval', $signers));
                $pr = $pdo->query("SELECT u.id, u.user_cname, u.state,
                                          GROUP_CONCAT(DISTINCT CONCAT(d.name,' ',p.name) ORDER BY p.sort_order SEPARATOR '、') AS posts
                                   FROM user u
                                   LEFT JOIN user_department_position_map m ON m.user_id = u.id
                                   LEFT JOIN department d ON d.id = m.department_id
                                   LEFT JOIN position   p ON p.id = m.position_id
                                   WHERE u.id IN ({$in}) GROUP BY u.id, u.user_cname, u.state")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($pr as $r) {
                    $uid = (int)$r['id'];
                    $lv  = $lvMap[$uid] ?? -1;
                    $people[] = ['id' => $uid, 'name' => (string)$r['user_cname'], 'posts' => (string)($r['posts'] ?? ''),
                                 'level' => $lv, 'excluded' => in_array($lv, $excl, true)];
                }
            }
            $response = ['success' => true, 'levels' => $levels, 'signers' => $people, 'exclude' => $excl];
            break;
        }

        // ── 取得/儲存系統參數 ──
        case 'get_param':
            $pg  = $_GET['param_group'] ?? '';
            $pk  = $_GET['param_key']   ?? '';
            if (!$pg || !$pk) throw new Exception('缺少參數');
            $stmt = $pdo->prepare("SELECT param_value FROM system_parameters WHERE param_group=? AND param_key=?");
            $stmt->execute([$pg, $pk]);
            $val = $stmt->fetchColumn();
            $response = ['success' => true, 'value' => $val ? json_decode($val, true) : null];
            break;

        case 'save_param':
            $pg   = $_POST['param_group'] ?? '';
            $pk   = $_POST['param_key']   ?? '';
            $pval = $_POST['param_value'] ?? '';
            $desc = $_POST['description'] ?? '';
            if (!$pg || !$pk) throw new Exception('缺少參數');
            // 2026-09-08：「補附件免重新審核」是把一道簽核關卡關掉的設定，不可以讓任何登入者
            // 直打 API 就改掉，故這一個 key 另外驗權限（需報價單設定權限 quotation_settings）。
            // 只擋這一個 key＝其餘既有參數的行為完全不變。
            // 2026-09-09：「審核通知排除職級」會決定誰收得到待簽核通知，設錯＝有人再也收不到單，
            // 同樣不可以讓任何登入者直打 API 就改掉（與 supp_need_review 同一道守門）。
            if ($pg === 'QUOTATION' && $pk === 'notify_exclude_levels') {
                require_once __DIR__ . '/../common/rbac.php';
                $_pf = [];
                try { $_pf = rbac_user_features($pdo, (int)$user_id); } catch (Exception $_e) { $_pf = []; }
                if (!rbac_has($_pf, 'all') && !rbac_has($_pf, 'quotation_settings')) {
                    throw new Exception('沒有報價單設定權限，不能變更審核通知對象設定');
                }
                $lv = json_decode($pval, true);
                if (!is_array($lv)) throw new Exception('排除職級必須是清單');
                foreach ($lv as $one) {
                    if (!is_int($one) && !ctype_digit(ltrim((string)$one, '-'))) throw new Exception('排除職級必須是數字');
                }
            }
            if ($pg === 'QUOTATION' && $pk === 'supp_need_review') {
                require_once __DIR__ . '/../common/rbac.php';
                $_pf = [];
                try { $_pf = rbac_user_features($pdo, (int)$user_id); } catch (Exception $_e) { $_pf = []; }
                if (!rbac_has($_pf, 'all') && !rbac_has($_pf, 'quotation_settings')) {
                    throw new Exception('沒有報價單設定權限，不能變更補件審核設定');
                }
            }
            // 驗證是合法 JSON
            $decoded = json_decode($pval, true);
            if (json_last_error() !== JSON_ERROR_NONE) throw new Exception('param_value 必須是合法 JSON');
            $stmt = $pdo->prepare("
                INSERT INTO system_parameters (param_group,param_key,param_value,description,updated_by,updated_at)
                VALUES (?,?,?,?,?,NOW())
                ON DUPLICATE KEY UPDATE param_value=VALUES(param_value), description=VALUES(description),
                                        updated_by=VALUES(updated_by), updated_at=NOW()
            ");
            $stmt->execute([$pg, $pk, $pval, $desc, $user_id]);
            $response = ['success' => true, 'message' => '參數已儲存'];
            break;

        // ── 依料號查詢歷史報價單（含階梯、製程中文名，供訂單綁定選擇）──
        case 'get_quotes_by_part':
            $part_text = trim($_GET['part_text'] ?? '');
            if (empty($part_text)) throw new Exception('請提供料號');

            // Step1: 查報價單主體（含 is_negotiation、is_tiered）
            $stmt_q = $pdo->prepare("
                SELECT ql.quote_id, ql.quote_no, ql.quote_date, ql.client_name,
                       ql.note AS quote_note, ql.is_negotiation,
                       qi.item_id, qi.product_id, qi.specification,
                       qi.quantity, qi.unit_price, qi.process_notes, qi.is_tiered,
                       GROUP_CONCAT(qipm.process_no ORDER BY qipm.process_no SEPARATOR ',') AS process_nos
                FROM quotation_list ql
                JOIN quotation_item qi ON ql.quote_id = qi.quote_id
                LEFT JOIN quotation_item_process_map qipm ON qi.item_id = qipm.quotation_item_id
                -- pending_review=1 是「報價單快速轉移」頁尚待確認補件的匯入舊資料，
                -- 還不是正式報價單，任何對外呈現的清單/查詢一律排除（確認轉正後才會出現）
                WHERE ql.pending_review = 0 AND qi.product_id LIKE :term
                GROUP BY qi.item_id
                ORDER BY ql.quote_date DESC, ql.quote_id DESC
                LIMIT 30
            ");
            $stmt_q->execute([':term' => "%$part_text%"]);
            $qrows = $stmt_q->fetchAll(PDO::FETCH_ASSOC);

            // Step2: 批次查製程中文名
            $allPnos = [];
            foreach ($qrows as $r) {
                if (!empty($r['process_nos'])) {
                    foreach (explode(',', $r['process_nos']) as $pno) {
                        $pno = trim($pno);
                        if ($pno !== '') $allPnos[intval($pno)] = true;
                    }
                }
            }
            $pnMap = [];
            if (!empty($allPnos)) {
                $pnosArr = array_keys($allPnos);
                $ph2 = implode(',', array_fill(0, count($pnosArr), '?'));
                $spn = $pdo->prepare("SELECT ProcessNo, ProcessName FROM process_no WHERE ProcessNo IN ($ph2)");
                $spn->execute($pnosArr);
                foreach ($spn->fetchAll(PDO::FETCH_ASSOC) as $pr) {
                    $pnMap[intval($pr['ProcessNo'])] = $pr['ProcessName'];
                }
            }

            // Step3: 組裝製程文字 + 撈階梯
            $tiered_item_ids = array_column(
                array_filter($qrows, fn($r) => $r['is_tiered']),
                'item_id'
            );
            $tier_map2 = [];
            if (!empty($tiered_item_ids)) {
                $ph3 = implode(',', array_fill(0, count($tiered_item_ids), '?'));
                $st2 = $pdo->prepare("SELECT item_id, qty_min, qty_max, unit_price FROM quotation_item_tier WHERE item_id IN ($ph3) ORDER BY item_id, sort_order, qty_min");
                $st2->execute($tiered_item_ids);
                foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $t) {
                    $tier_map2[$t['item_id']][] = $t;
                }
            }

            foreach ($qrows as &$r) {
                if (!empty($r['process_nos'])) {
                    $parts2 = array_map(function($pno) use ($pnMap) {
                        $pno = intval(trim($pno));
                        return $pnMap[$pno] ?? $pno;
                    }, explode(',', $r['process_nos']));
                    $r['processes'] = implode(' / ', $parts2);
                } else {
                    $r['processes'] = $r['process_notes'] ?? '';
                }
                $r['tiers'] = $r['is_tiered'] ? ($tier_map2[$r['item_id']] ?? []) : [];
            }
            unset($r);

            $response = ['success' => true, 'data' => $qrows];
            break;

        // ── 報價單號模糊搜尋（供訂單綁定管理用）──
        case 'search_quote_no':
            $term = $_GET['term'] ?? '';
            $stmt = $pdo->prepare("
                SELECT quote_no, client_name, quote_date
                FROM quotation_list
                -- pending_review=1 是「報價單快速轉移」頁尚待確認補件的匯入舊資料，
                -- 還不是正式報價單，任何對外呈現的清單/查詢一律排除（確認轉正後才會出現）
                WHERE pending_review = 0 AND quote_no LIKE ?
                ORDER BY quote_date DESC, quote_no DESC
                LIMIT 10
            ");
            $stmt->execute(["%$term%"]);
            $response = ['success' => true, 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
            break;

        // ── 更新訂單的報價單綁定（改 quote_no，可選帶入 unit_price）──
        case 'update_order_quote_bind':
            $order_id   = intval($_POST['order_id'] ?? 0);
            $new_qno    = trim($_POST['quote_no'] ?? '');
            $unit_price = isset($_POST['unit_price']) && $_POST['unit_price'] !== '' ? floatval($_POST['unit_price']) : null;
            if (!$order_id) throw new Exception('無效的訂單 ID');

            if ($new_qno !== '') {
                // 驗證報價單號是否存在
                $chk = $pdo->prepare("SELECT quote_no FROM quotation_list WHERE quote_no=? LIMIT 1");
                $chk->execute([$new_qno]);
                if (!$chk->fetchColumn()) {
                    throw new Exception("找不到報價單號「{$new_qno}」，請確認後再試。");
                }
                if ($unit_price !== null && $unit_price > 0) {
                    $pdo->prepare("UPDATE order_track SET quote_no=?, unit_price=?, Modified_By=?, Modified_At=NOW() WHERE Order_id=?")
                        ->execute([$new_qno, $unit_price, $user_id, $order_id]);
                } else {
                    $pdo->prepare("UPDATE order_track SET quote_no=?, Modified_By=?, Modified_At=NOW() WHERE Order_id=?")
                        ->execute([$new_qno, $user_id, $order_id]);
                }
                $response = ['success' => true, 'message' => '已更新綁定報價單'];
            } else {
                // 清除綁定
                $pdo->prepare("UPDATE order_track SET quote_no=NULL, Modified_By=?, Modified_At=NOW() WHERE Order_id=?")
                    ->execute([$user_id, $order_id]);
                $response = ['success' => true, 'message' => '已清除報價單綁定'];
            }
            break;

        // ════════════════════════════════════════════════════
        // 製程標籤 CRUD（自建標籤群組 + 子標籤 + 連結 process_no）
        // ════════════════════════════════════════════════════

        // ════════════════════════════════════════════════════
        // 備註模板 CRUD
        // ════════════════════════════════════════════════════
        case 'init_note_templates':
            $pdo->exec("CREATE TABLE IF NOT EXISTS quotation_note_templates (
                id              INT AUTO_INCREMENT PRIMARY KEY,
                label           VARCHAR(30)   NOT NULL COMMENT '按鈕標籤（短名稱）',
                note_text       VARCHAR(500)  NOT NULL COMMENT '追加到備註欄的文字',
                variables       TEXT          NULL     COMMENT '變數定義 JSON',
                auto_for_full   TINYINT NOT NULL DEFAULT 0 COMMENT '全製程時自動帶入',
                auto_for_single TINYINT NOT NULL DEFAULT 0 COMMENT '單一製程時自動帶入',
                sort_order      INT NOT NULL DEFAULT 0,
                is_active       TINYINT NOT NULL DEFAULT 1,
                created_at      DATETIME DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            // 相容舊表：補加欄位
            try { $pdo->exec("ALTER TABLE quotation_note_templates ADD COLUMN variables TEXT NULL AFTER note_text"); } catch(PDOException $e){}
            try { $pdo->exec("ALTER TABLE quotation_note_templates ADD COLUMN auto_for_full TINYINT NOT NULL DEFAULT 0 AFTER variables"); } catch(PDOException $e){}
            try { $pdo->exec("ALTER TABLE quotation_note_templates ADD COLUMN auto_for_single TINYINT NOT NULL DEFAULT 0 AFTER auto_for_full"); } catch(PDOException $e){}
            $response = ['success' => true];
            break;

        case 'get_note_templates':
            $rows = $pdo->query(
                "SELECT id, label, note_text, variables, auto_for_full, auto_for_single, sort_order FROM quotation_note_templates
                 WHERE is_active=1 ORDER BY sort_order, id"
            )->fetchAll(PDO::FETCH_ASSOC);
            $response = ['success' => true, 'templates' => $rows];
            break;

        case 'get_all_note_templates':
            $rows = $pdo->query(
                "SELECT id, label, note_text, variables, auto_for_full, auto_for_single, sort_order, is_active FROM quotation_note_templates
                 ORDER BY sort_order, id"
            )->fetchAll(PDO::FETCH_ASSOC);
            $response = ['success' => true, 'templates' => $rows];
            break;

        case 'save_note_template':
            $tid    = intval($_POST['tmpl_id'] ?? 0);
            $label  = trim($_POST['label'] ?? '');
            $text   = trim($_POST['note_text'] ?? '');
            $vars   = trim($_POST['variables'] ?? '[]');
            $ord    = intval($_POST['sort_order'] ?? 0);
            $aFull  = intval($_POST['auto_for_full']   ?? 0) ? 1 : 0;
            $aSingle= intval($_POST['auto_for_single'] ?? 0) ? 1 : 0;
            if (!$label || !$text) throw new Exception('標籤名稱與備註文字均不可為空');
            if (json_decode($vars) === null) $vars = '[]';
            if ($tid) {
                $pdo->prepare("UPDATE quotation_note_templates SET label=?,note_text=?,variables=?,auto_for_full=?,auto_for_single=?,sort_order=? WHERE id=?")
                    ->execute([$label, $text, $vars, $aFull, $aSingle, $ord, $tid]);
                $response = ['success' => true, 'message' => '已更新', 'tmpl_id' => $tid];
            } else {
                $pdo->prepare("INSERT INTO quotation_note_templates (label,note_text,variables,auto_for_full,auto_for_single,sort_order) VALUES (?,?,?,?,?,?)")
                    ->execute([$label, $text, $vars, $aFull, $aSingle, $ord]);
                $response = ['success' => true, 'message' => '已新增', 'tmpl_id' => (int)$pdo->lastInsertId()];
            }
            break;

        case 'reorder_note_templates':
            $ids = json_decode($_POST['ids'] ?? '[]', true);
            if (!is_array($ids)) throw new Exception('格式錯誤');
            $stmt = $pdo->prepare("UPDATE quotation_note_templates SET sort_order=? WHERE id=?");
            foreach ($ids as $i => $id) $stmt->execute([$i, intval($id)]);
            $response = ['success' => true];
            break;

        case 'toggle_note_template':
            $tid = intval($_POST['tmpl_id'] ?? 0);
            if (!$tid) throw new Exception('缺少 tmpl_id');
            $pdo->prepare("UPDATE quotation_note_templates SET is_active = 1 - is_active WHERE id=?")
                ->execute([$tid]);
            $response = ['success' => true, 'message' => '已切換'];
            break;

        case 'init_process_tags':
            // 自動建立三張製程標籤表（首次使用時呼叫）
            $pdo->exec("CREATE TABLE IF NOT EXISTS quotation_process_tag_group (
                group_id   INT AUTO_INCREMENT PRIMARY KEY,
                group_name VARCHAR(50) NOT NULL,
                group_type VARCHAR(20) NOT NULL DEFAULT 'single_process' COMMENT '全製:full_process 單一:single_process',
                sort_order INT NOT NULL DEFAULT 0,
                is_active  TINYINT NOT NULL DEFAULT 1,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            // 相容舊表：補加 group_type 欄
            try { $pdo->exec("ALTER TABLE quotation_process_tag_group ADD COLUMN group_type VARCHAR(20) NOT NULL DEFAULT 'single_process' AFTER group_name"); } catch(PDOException $e){}
            $pdo->exec("CREATE TABLE IF NOT EXISTS quotation_process_sub_tag (
                sub_tag_id   INT AUTO_INCREMENT PRIMARY KEY,
                group_id     INT NOT NULL,
                sub_tag_name VARCHAR(50) NOT NULL,
                sort_order   INT NOT NULL DEFAULT 0,
                is_active    TINYINT NOT NULL DEFAULT 1,
                created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_group (group_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            // 相容舊表：補加「點選標籤時帶入料號備註」的兩個欄位
            qtag_ensure_note_cols($pdo);
            $pdo->exec("CREATE TABLE IF NOT EXISTS quotation_process_tag_map (
                id         INT AUTO_INCREMENT PRIMARY KEY,
                sub_tag_id INT NOT NULL,
                process_no INT NOT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                UNIQUE KEY uk_map (sub_tag_id, process_no),
                INDEX idx_sub (sub_tag_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $response = ['success' => true];
            break;

        case 'get_process_tag_tree':
            // 回傳完整三層樹：群組 → 子標籤 → 製程清單
            qtag_ensure_note_cols($pdo);
            $groups = $pdo->query("
                SELECT group_id, group_name, group_type, sort_order
                FROM quotation_process_tag_group
                WHERE is_active=1 ORDER BY sort_order, group_id
            ")->fetchAll(PDO::FETCH_ASSOC);

            $subTags = $pdo->query("
                SELECT s.sub_tag_id, s.group_id, s.sub_tag_name, s.sort_order,
                       s.note_text, s.note_vars,
                       GROUP_CONCAT(m.process_no ORDER BY m.sort_order) AS process_nos
                FROM quotation_process_sub_tag s
                LEFT JOIN quotation_process_tag_map m ON m.sub_tag_id = s.sub_tag_id
                WHERE s.is_active=1
                GROUP BY s.sub_tag_id
                ORDER BY s.group_id, s.sort_order
            ")->fetchAll(PDO::FETCH_ASSOC);

            // 組合成巢狀結構
            $subByGroup = [];
            foreach ($subTags as $st) {
                $st['process_nos'] = $st['process_nos']
                    ? array_map('intval', explode(',', $st['process_nos'])) : [];
                $subByGroup[$st['group_id']][] = $st;
            }
            foreach ($groups as &$g) {
                $g['sub_tags'] = $subByGroup[$g['group_id']] ?? [];
            }
            $response = ['success' => true, 'tree' => $groups];
            break;

        case 'save_process_tag_group':
            $gid   = intval($_POST['group_id'] ?? 0);
            $name  = trim($_POST['group_name'] ?? '');
            $ord   = intval($_POST['sort_order'] ?? 0);
            $gtype = in_array($_POST['group_type'] ?? '', ['full_process','single_process'])
                     ? $_POST['group_type'] : 'single_process';
            if (!$name) throw new Exception('標籤群組名稱不可為空');
            if ($gid) {
                $pdo->prepare("UPDATE quotation_process_tag_group SET group_name=?,group_type=?,sort_order=? WHERE group_id=?")
                    ->execute([$name, $gtype, $ord, $gid]);
                $response = ['success' => true, 'message' => '已更新', 'group_id' => $gid];
            } else {
                $pdo->prepare("INSERT INTO quotation_process_tag_group (group_name,group_type,sort_order) VALUES (?,?,?)")
                    ->execute([$name, $gtype, $ord]);
                $response = ['success' => true, 'message' => '已新增', 'group_id' => (int)$pdo->lastInsertId()];
            }
            break;

        case 'reorder_process_tag_groups':
            // ids = JSON array of group_id 依新順序排列
            $ids = json_decode($_POST['ids'] ?? '[]', true);
            if (!is_array($ids)) throw new Exception('格式錯誤');
            $stmt = $pdo->prepare("UPDATE quotation_process_tag_group SET sort_order=? WHERE group_id=?");
            foreach ($ids as $i => $id) $stmt->execute([$i, intval($id)]);
            $response = ['success' => true];
            break;

        case 'reorder_process_sub_tags':
            // ids = JSON array of sub_tag_id 依新順序排列
            $ids = json_decode($_POST['ids'] ?? '[]', true);
            if (!is_array($ids)) throw new Exception('格式錯誤');
            $stmt = $pdo->prepare("UPDATE quotation_process_sub_tag SET sort_order=? WHERE sub_tag_id=?");
            foreach ($ids as $i => $id) $stmt->execute([$i, intval($id)]);
            $response = ['success' => true];
            break;

        case 'delete_process_tag_group':
            if (!qtag_can_settings($pdo, $user_id)) throw new Exception('您沒有報價單設定權限，不可刪除製程標籤群組');
            $gid = intval($_POST['group_id'] ?? 0);
            if (!$gid) throw new Exception('缺少 group_id');
            // 取得子標籤 IDs
            $sids = $pdo->prepare("SELECT sub_tag_id FROM quotation_process_sub_tag WHERE group_id=?");
            $sids->execute([$gid]);
            $sidList = $sids->fetchAll(PDO::FETCH_COLUMN);
            // 群組底下只要有任何一個子標籤被報價單用到就整組擋下（刪群組＝連子標籤一起刪）
            if ($sidList) {
                $gu = qtag_usage_of($pdo, $sidList);
                if ($gu['count'] > 0) {
                    $usedIds = array_keys(array_filter($gu['per_tag']));
                    $nph = implode(',', array_fill(0, count($usedIds), '?'));
                    $nq  = $pdo->prepare("SELECT sub_tag_name FROM quotation_process_sub_tag WHERE sub_tag_id IN ($nph) ORDER BY sort_order");
                    $nq->execute($usedIds);
                    $names = $nq->fetchAll(PDO::FETCH_COLUMN);
                    throw new Exception('此群組底下的標籤「' . implode('」「', array_slice($names, 0, 6)) . '」'
                        . (count($names) > 6 ? '…共 ' . count($names) . ' 個' : '')
                        . '已被 ' . $gu['count'] . ' 筆報價單項目使用（例：' . implode('、', $gu['quote_nos'])
                        . '），不可刪除。請先把這些標籤搬移到其他群組，或改用其他標籤。');
                }
            }
            if ($sidList) {
                $pl = implode(',', array_map('intval', $sidList));
                $pdo->exec("DELETE FROM quotation_process_tag_map WHERE sub_tag_id IN ($pl)");
            }
            $pdo->prepare("DELETE FROM quotation_process_sub_tag WHERE group_id=?")->execute([$gid]);
            $pdo->prepare("DELETE FROM quotation_process_tag_group WHERE group_id=?")->execute([$gid]);
            $response = ['success' => true, 'message' => '已刪除'];
            break;

        case 'save_process_sub_tag':
            $sid  = intval($_POST['sub_tag_id'] ?? 0);
            $gid  = intval($_POST['group_id'] ?? 0);
            $name = trim($_POST['sub_tag_name'] ?? '');
            $ord  = intval($_POST['sort_order'] ?? 0);
            if (!$name || !$gid) throw new Exception('參數不完整');
            // 改名時一律以「這個標籤實際所在的群組」為準，不採信前端送來的 group_id
            $chkGid = $gid;
            if ($sid) {
                $gq = $pdo->prepare("SELECT group_id FROM quotation_process_sub_tag WHERE sub_tag_id=?");
                $gq->execute([$sid]);
                $curGid = (int)$gq->fetchColumn();
                if ($curGid) $chkGid = $curGid;
            }
            if ($dupTag = qtag_name_taken($pdo, $chkGid, $name, $sid)) {
                throw new Exception('同一個群組底下已經有「' . $dupTag['sub_tag_name'] . '」這個子標籤了，名稱不可重複。');
            }
            if ($sid) {
                $pdo->prepare("UPDATE quotation_process_sub_tag SET sub_tag_name=?,sort_order=? WHERE sub_tag_id=?")
                    ->execute([$name, $ord, $sid]);
                $response = ['success' => true, 'message' => '已更新', 'sub_tag_id' => $sid];
            } else {
                $pdo->prepare("INSERT INTO quotation_process_sub_tag (group_id,sub_tag_name,sort_order) VALUES (?,?,?)")
                    ->execute([$gid, $name, $ord]);
                $response = ['success' => true, 'message' => '已新增', 'sub_tag_id' => (int)$pdo->lastInsertId()];
            }
            break;

        // 設定「點選這個子標籤時要帶入料號備註的文字」（含 {變數} 定義）。
        // 刻意獨立一個 action，不併進 save_process_sub_tag（那支是改名／排序，兩個寫入點規則會走鐘，
        // 而且改名時若一併寫這兩欄，沒帶參數的舊呼叫會把已設定的備註整段洗掉）。
        case 'save_process_sub_tag_note': {
            if (!qtag_can_settings($pdo, $user_id)) throw new Exception('您沒有報價單設定權限，不可設定製程標籤的料號備註');
            qtag_ensure_note_cols($pdo);
            $sid = intval($_POST['sub_tag_id'] ?? 0);
            if (!$sid) throw new Exception('缺少 sub_tag_id');
            $nq = $pdo->prepare("SELECT sub_tag_name FROM quotation_process_sub_tag WHERE sub_tag_id=?");
            $nq->execute([$sid]);
            if ($nq->fetchColumn() === false) throw new Exception('找不到這個子標籤，請重新整理頁面後再試');

            $text = trim($_POST['note_text'] ?? '');
            if (mb_strlen($text) > 500) throw new Exception('備註文字最多 500 字');
            $clean = qtag_clean_note_vars($text, $_POST['note_vars'] ?? '[]');

            $pdo->prepare("UPDATE quotation_process_sub_tag SET note_text=?, note_vars=? WHERE sub_tag_id=?")
                ->execute([
                    $text === '' ? null : $text,
                    $clean ? json_encode($clean, JSON_UNESCAPED_UNICODE) : null,
                    $sid,
                ]);
            $response = ['success' => true, 'message' => $text === '' ? '已清除這個標籤的料號備註' : '已儲存'];
            break;
        }

        // 把一份料號備註（文字＋變數）一次複製到多個製程標籤。
        // 複製出去的是各自獨立的一份，之後每個標籤都能再自行增減，不會互相連動。
        case 'copy_process_sub_tag_note': {
            if (!qtag_can_settings($pdo, $user_id)) throw new Exception('您沒有報價單設定權限，不可設定製程標籤的料號備註');
            qtag_ensure_note_cols($pdo);
            $ids = json_decode($_POST['sub_tag_ids'] ?? '[]', true);
            if (!is_array($ids)) $ids = [];
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
            if (!$ids) throw new Exception('請先選擇要複製到哪些標籤');
            if (count($ids) > 200) throw new Exception('一次最多複製到 200 個標籤');

            $text = trim($_POST['note_text'] ?? '');
            if ($text === '') throw new Exception('備註文字是空的，沒有東西可以複製');
            if (mb_strlen($text) > 500) throw new Exception('備註文字最多 500 字');
            $clean = qtag_clean_note_vars($text, $_POST['note_vars'] ?? '[]');

            // 只寫真的存在的標籤（前端清單是快取，可能已被別人刪掉）
            $ph  = implode(',', array_fill(0, count($ids), '?'));
            $chk = $pdo->prepare("SELECT sub_tag_id FROM quotation_process_sub_tag WHERE sub_tag_id IN ($ph) AND is_active=1");
            $chk->execute($ids);
            $valid = array_map('intval', $chk->fetchAll(PDO::FETCH_COLUMN));
            if (!$valid) throw new Exception('選到的標籤都不存在了，請重新整理頁面後再試');

            $vph = implode(',', array_fill(0, count($valid), '?'));
            $upd = $pdo->prepare("UPDATE quotation_process_sub_tag SET note_text=?, note_vars=? WHERE sub_tag_id IN ($vph)");
            $upd->execute(array_merge([$text, $clean ? json_encode($clean, JSON_UNESCAPED_UNICODE) : null], $valid));

            $response = [
                'success' => true,
                'applied' => count($valid),
                'skipped' => count($ids) - count($valid),
                'message' => '已複製到 ' . count($valid) . ' 個標籤'
                             . (count($ids) > count($valid) ? '（' . (count($ids) - count($valid)) . ' 個已不存在，略過）' : ''),
            ];
            break;
        }

        case 'delete_process_sub_tag':
            if (!qtag_can_settings($pdo, $user_id)) throw new Exception('您沒有報價單設定權限，不可刪除製程標籤');
            $sid = intval($_POST['sub_tag_id'] ?? 0);
            if (!$sid) throw new Exception('缺少 sub_tag_id');
            // 使用中一律擋下（前端也擋一次，這裡是防止直打 API 繞過＝鐵律8）
            $su = qtag_usage_of($pdo, [$sid]);
            if ($su['count'] > 0) {
                throw new Exception('此子標籤已被 ' . $su['count'] . ' 筆報價單項目使用（例：'
                    . implode('、', $su['quote_nos']) . '），不可刪除。'
                    . '若只是想換群組請用「搬移」，要淘汰請先把那些項目改成其他標籤。');
            }
            $pdo->prepare("DELETE FROM quotation_process_tag_map WHERE sub_tag_id=?")->execute([$sid]);
            $pdo->prepare("DELETE FROM quotation_process_sub_tag WHERE sub_tag_id=?")->execute([$sid]);
            $response = ['success' => true, 'message' => '已刪除'];
            break;

        case 'get_process_tag_usage': {
            // 每個子標籤被多少筆報價單項目使用（一次撈完在 PHP 端統計，避免逐標籤 FIND_IN_SET 全表掃）
            $cnt = [];
            $st  = $pdo->query("SELECT process_notes FROM quotation_item WHERE process_notes IS NOT NULL AND process_notes <> ''");
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $pn) {
                foreach (array_filter(array_map('intval', explode(',', (string)$pn))) as $sidU) {
                    $cnt[$sidU] = ($cnt[$sidU] ?? 0) + 1;
                }
            }
            $response = ['success' => true, 'usage' => (object)$cnt];
            break;
        }

        case 'move_process_sub_tag': {
            // 子標籤換群組：sub_tag_id 不變，所以 quotation_item.process_notes 完全不用動，
            // 報價單指到的還是同一個標籤（不會有資料遺失）。唯一要跟著處理的是項目的 process_group_type。
            if (!qtag_can_settings($pdo, $user_id)) throw new Exception('您沒有報價單設定權限，不可搬移製程標籤');
            $sid = intval($_POST['sub_tag_id'] ?? 0);
            $tgt = intval($_POST['target_group_id'] ?? 0);
            if (!$sid || !$tgt) throw new Exception('缺少參數');

            $ts = $pdo->prepare("SELECT s.sub_tag_id, s.sub_tag_name, s.group_id, g.group_type
                                 FROM quotation_process_sub_tag s
                                 JOIN quotation_process_tag_group g ON g.group_id = s.group_id
                                 WHERE s.sub_tag_id=?");
            $ts->execute([$sid]);
            $tag = $ts->fetch(PDO::FETCH_ASSOC);
            if (!$tag) throw new Exception('找不到此子標籤');
            if ((int)$tag['group_id'] === $tgt) throw new Exception('此標籤已經在該群組裡');

            $tg = $pdo->prepare("SELECT group_id, group_name, group_type FROM quotation_process_tag_group WHERE group_id=? AND is_active=1");
            $tg->execute([$tgt]);
            $target = $tg->fetch(PDO::FETCH_ASSOC);
            if (!$target) throw new Exception('目標群組不存在或已停用');
            if ($dupTag = qtag_name_taken($pdo, $tgt, (string)$tag['sub_tag_name'], $sid)) {
                throw new Exception('「' . $target['group_name'] . '」底下已經有同名的「' . $dupTag['sub_tag_name']
                    . '」，不可搬移（同群組內標籤名稱不可重複）。請先改名，或改用「整組移轉」把報價單項目併到那個標籤。');
            }

            $pdo->beginTransaction();
            // 排到目標群組的最後一個
            $mx = $pdo->prepare("SELECT COALESCE(MAX(sort_order),-1)+1 FROM quotation_process_sub_tag WHERE group_id=?");
            $mx->execute([$tgt]);
            $pdo->prepare("UPDATE quotation_process_sub_tag SET group_id=?, sort_order=? WHERE sub_tag_id=?")
                ->execute([$tgt, (int)$mx->fetchColumn(), $sid]);

            // 兩個群組類型不同（全製 vs 單一）才需要同步項目的 process_group_type。
            // 只更新「搬完之後所有標籤都同一種類型」的項目；同時掛著兩種類型標籤的項目維持原值不動
            // （那種項目的類型本來就是依最後點選的群組決定，自動改反而會改錯）。
            $changed = 0; $skipped = 0;
            if ($tag['group_type'] !== $target['group_type']) {
                $it = $pdo->prepare("SELECT item_id, process_notes, process_group_type FROM quotation_item WHERE FIND_IN_SET(?, process_notes)");
                $it->execute([$sid]);
                $rows = $it->fetchAll(PDO::FETCH_ASSOC);
                if ($rows) {
                    // 此時已在同一個 transaction 內，撈到的就是搬移後的群組歸屬
                    $map = $pdo->query("SELECT s.sub_tag_id, g.group_type
                                        FROM quotation_process_sub_tag s
                                        JOIN quotation_process_tag_group g ON g.group_id = s.group_id")
                               ->fetchAll(PDO::FETCH_KEY_PAIR);
                    $upd = $pdo->prepare("UPDATE quotation_item SET process_group_type=?, updated_at=NOW() WHERE item_id=?");
                    foreach ($rows as $r) {
                        $types = [];
                        foreach (array_filter(array_map('intval', explode(',', (string)$r['process_notes']))) as $t) {
                            if (isset($map[$t])) $types[$map[$t]] = 1;
                        }
                        if (count($types) === 1) {
                            $newType = array_key_first($types);
                            if ($newType !== $r['process_group_type']) { $upd->execute([$newType, $r['item_id']]); $changed++; }
                        } else {
                            $skipped++;
                        }
                    }
                }
            }
            $pdo->commit();
            $response = ['success' => true, 'message' => '已搬移',
                         'tag_name' => $tag['sub_tag_name'], 'group_name' => $target['group_name'],
                         'changed' => $changed, 'skipped' => $skipped];
            break;
        }

        // 整組移轉：把一批舊子標籤上的報價單項目全部改成同一個目標子標籤（預覽，不寫任何東西）
        case 'merge_process_tags_preview': {
            if (!qtag_can_settings($pdo, $user_id)) throw new Exception('您沒有報價單設定權限，不可移轉製程標籤');
            $plan = qtag_merge_plan($pdo,
                json_decode($_POST['sub_tag_ids'] ?? '[]', true) ?: [],
                intval($_POST['target_sub_tag_id'] ?? 0));
            $response = ['success' => true] + qtag_merge_out($plan, 30);
            break;
        }

        // 整組移轉：實際寫入（規則與預覽完全同一份 qtag_merge_plan）
        case 'merge_process_tags_apply': {
            if (!qtag_can_settings($pdo, $user_id)) throw new Exception('您沒有報價單設定權限，不可移轉製程標籤');
            $srcSids = json_decode($_POST['sub_tag_ids'] ?? '[]', true) ?: [];
            $tgtSid  = intval($_POST['target_sub_tag_id'] ?? 0);
            $plan    = qtag_merge_plan($pdo, $srcSids, $tgtSid);
            if (!$plan['total']) throw new Exception('這些標籤目前沒有任何報價單項目在使用，不需要移轉');
            if ($plan['total'] > 20000) throw new Exception('一次最多移轉 20000 筆項目，請分批處理');

            $pdo->beginTransaction();
            try {
                $updN = $pdo->prepare("UPDATE quotation_item SET process_notes=?, updated_at=NOW() WHERE item_id=?");
                $updT = $pdo->prepare("UPDATE quotation_item SET process_notes=?, process_group_type=?, updated_at=NOW() WHERE item_id=?");
                $delM = $pdo->prepare("DELETE FROM quotation_item_process_map WHERE quotation_item_id=?");
                $insM = $pdo->prepare("INSERT INTO quotation_item_process_map (quotation_item_id, process_no) VALUES (?,?)");
                foreach ($plan['items'] as $it) {
                    if ($it['new_type'] !== null) $updT->execute([$it['new_notes'], $it['new_type'], $it['item_id']]);
                    else                          $updN->execute([$it['new_notes'], $it['item_id']]);
                    // 攤平的製程一定要跟著重算，否則下游看到的還是舊製程
                    $delM->execute([$it['item_id']]);
                    foreach ($it['process_nos'] as $pn) $insM->execute([$it['item_id'], $pn]);
                }
                $pdo->commit();
            } catch (Exception $e) { $pdo->rollBack(); throw $e; }

            // 移轉完舊標籤應該都變成沒人用了 → 回給前端問「要不要順手移除」（預設不移除）
            $after = qtag_usage_of($pdo, array_column($plan['sources'], 'sub_tag_id'));
            $removable = []; $stillUsed = [];
            foreach ($plan['sources'] as $s) {
                $n = (int)($after['per_tag'][$s['sub_tag_id']] ?? 0);
                if ($n > 0) { $s['used'] = $n; $stillUsed[] = $s; } else $removable[] = $s;
            }
            $response = ['success' => true, 'message' => '已移轉']
                      + qtag_merge_out($plan, 30)
                      + ['removable' => $removable, 'still_used' => $stillUsed];
            break;
        }

        case 'save_process_tag_processes':
            // 更新子標籤下的製程對應（全量替換）
            // 搬移／刪除都驗權限，這裡不驗的話直打 API 就能達到同樣效果（勾這裡取消、勾那裡加上）＝鐵律8
            if (!qtag_can_settings($pdo, $user_id)) throw new Exception('您沒有報價單設定權限，不可修改製程連結');
            $sid  = intval($_POST['sub_tag_id'] ?? 0);
            $pnos = json_decode($_POST['process_nos'] ?? '[]', true) ?: [];
            if (!$sid) throw new Exception('缺少 sub_tag_id');
            $pdo->prepare("DELETE FROM quotation_process_tag_map WHERE sub_tag_id=?")->execute([$sid]);
            if ($pnos) {
                $ins = $pdo->prepare("INSERT IGNORE INTO quotation_process_tag_map (sub_tag_id, process_no, sort_order) VALUES (?,?,?)");
                foreach (array_values($pnos) as $i => $pno) {
                    $ins->execute([$sid, intval($pno), $i]);
                }
            }
            $response = ['success' => true, 'message' => '已儲存'];
            break;

        // 把子標籤底下「已連結的製程」搬到另一個子標籤（可跨群組）。
        // 只動 quotation_process_tag_map（標籤→製程對照），完全不碰任何報價單：
        // 既有報價單項目的製程是存 sub_tag_id（process_notes）＋存檔當下攤平的 quotation_item_process_map，
        // 兩者都不因為對照表改動而變，所以舊單不會被回頭改掉；這裡改的是「之後再選這個標籤會帶出哪些製程」。
        case 'move_process_tag_processes': {
            if (!qtag_can_settings($pdo, $user_id)) throw new Exception('您沒有報價單設定權限，不可搬移製程連結');
            $src  = intval($_POST['sub_tag_id'] ?? 0);
            $tgt  = intval($_POST['target_sub_tag_id'] ?? 0);
            $pnos = json_decode($_POST['process_nos'] ?? '[]', true);
            if (!is_array($pnos)) throw new Exception('格式錯誤');
            $pnos = array_values(array_unique(array_filter(array_map('intval', $pnos), fn($v) => $v > 0)));
            if (!$src || !$tgt) throw new Exception('缺少參數');
            if ($src === $tgt)  throw new Exception('目標子標籤不可以是原本那一個');
            if (!$pnos)         throw new Exception('請至少選擇一個要搬移的製程');   // 空陣列與沒給是兩回事，一律擋下

            $q = $pdo->prepare("SELECT s.sub_tag_id, s.sub_tag_name, s.is_active, g.group_name
                                FROM quotation_process_sub_tag s
                                JOIN quotation_process_tag_group g ON g.group_id = s.group_id
                                WHERE s.sub_tag_id IN (?,?)");
            $q->execute([$src, $tgt]);
            $tags = $q->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
            if (!isset($tags[$src])) throw new Exception('找不到原本的子標籤');
            if (!isset($tags[$tgt]) || !(int)$tags[$tgt]['is_active']) throw new Exception('目標子標籤不存在或已停用');

            // 只准搬「這個子標籤目前真的連著」的製程（前端也擋一次，這裡防直打 API＝鐵律8）
            $ls = $pdo->prepare("SELECT process_no FROM quotation_process_tag_map WHERE sub_tag_id=?");
            $ls->execute([$src]);
            $srcHave = array_map('intval', $ls->fetchAll(PDO::FETCH_COLUMN));
            $bad = array_values(array_diff($pnos, $srcHave));
            if ($bad) throw new Exception('製程 #' . implode('、#', $bad) . ' 並不在此子標籤底下，無法搬移');
            $ls->execute([$tgt]);
            $tgtHave = array_map('intval', $ls->fetchAll(PDO::FETCH_COLUMN));

            $moved = 0; $dup = 0;
            $pdo->beginTransaction();
            try {
                $mx = $pdo->prepare("SELECT COALESCE(MAX(sort_order),-1)+1 FROM quotation_process_tag_map WHERE sub_tag_id=?");
                $mx->execute([$tgt]);
                $ord = (int)$mx->fetchColumn();
                $ins = $pdo->prepare("INSERT IGNORE INTO quotation_process_tag_map (sub_tag_id, process_no, sort_order) VALUES (?,?,?)");
                $del = $pdo->prepare("DELETE FROM quotation_process_tag_map WHERE sub_tag_id=? AND process_no=?");
                foreach ($pnos as $pno) {
                    if (in_array($pno, $tgtHave, true)) { $dup++; }          // 目標本來就有＝只從原標籤移除，不重複塞
                    else { $ins->execute([$tgt, $pno, $ord++]); $moved++; }
                    $del->execute([$src, $pno]);
                }
                $pdo->commit();
            } catch (Exception $e) { $pdo->rollBack(); throw $e; }

            $response = ['success' => true, 'message' => '已搬移',
                         'moved' => $moved, 'dup' => $dup,
                         'from' => $tags[$src]['sub_tag_name'],
                         'to'   => $tags[$tgt]['sub_tag_name'],
                         'to_group' => $tags[$tgt]['group_name'],
                         'src_left' => count(array_diff($srcHave, $pnos))];
            break;
        }

        default:
            $response['message'] = 'Invalid action.';
    }
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $response['message'] = $e->getMessage();
}

echo json_encode($response);
?>