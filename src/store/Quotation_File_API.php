<?php
// Quotation_File_API.php — 報價單附件管理 API（含類別標籤 + 料號連結）
session_start();
require_once __DIR__ . '/../common/api_guard.php';   // 在職狀態守門（離職/留停者一律 403）
if (!isset($_SESSION['userName'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => '未登入']);
    exit;
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';

if ($action !== 'download' && $action !== 'preview_dwg' && $action !== 'preview_3d') {
    header('Content-Type: application/json; charset=utf-8');
}

require_once __DIR__ . '/../common/DBConnection.php';   // 2026-08-24 改 require_once＋__DIR__：api_guard 已先載入過，用 include 會二次宣告 class 直接 500
$db  = new DBConnection();
$pdo = $db->getPDO();

// 報價查閱權限（沿用報價單 quotation_view；判定失敗採寬鬆，避免鎖死既有功能）
require_once __DIR__ . '/../common/rbac.php';
function _quotCanView(PDO $pdo): bool {
    try { return rbac_has(rbac_user_features($pdo, (int)($_SESSION['id'] ?? 0)), 'quotation_view'); }
    catch (Exception $_e) { return true; }
}
// 補件相關權限：edit=可補件（另允許報價單建立者本人）、sign=可審核補件（沿用報價單簽核者）；管理者(all)全權。
function _quotUid(): int { return (int)($_SESSION['id'] ?? 0); }
function _quotFeats(PDO $pdo): array {
    try { return rbac_user_features($pdo, _quotUid()); } catch (Exception $_e) { return []; }
}

// ════════════════════════════════════════════════════
// 工具函式
// ════════════════════════════════════════════════════
function getUploadBase(PDO $pdo): string {
    $stmt = $pdo->prepare(
        "SELECT param_value FROM system_parameters
         WHERE param_group = 'QUOTATION' AND param_key = 'upload_path' LIMIT 1"
    );
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || !$row['param_value']) return '';
    $decoded = json_decode($row['param_value'], true);
    return is_string($decoded) ? $decoded : '';
}
function safeQuoteNo(string $no): string {
    return preg_replace('/[^a-zA-Z0-9\-_]/', '', $no);
}
function quoteDir(string $base, string $quoteNo): string {
    return rtrim($base, '/\\') . DIRECTORY_SEPARATOR . $quoteNo . DIRECTORY_SEPARATOR;
}
function fmtSize(int $bytes): string {
    if ($bytes < 1024)       return $bytes . ' B';
    if ($bytes < 1024*1024)  return round($bytes/1024, 1) . ' KB';
    return round($bytes/1024/1024, 1) . ' MB';
}
// 暫存/垃圾附件自動刪除天數（可於報價設定調整；system_parameters QUOTATION group，值為 json_encode 的數字）
function getQuotAttachDays(PDO $pdo, string $key, int $default): int {
    try {
        $stmt = $pdo->prepare("SELECT param_value FROM system_parameters WHERE param_group='QUOTATION' AND param_key=? LIMIT 1");
        $stmt->execute([$key]);
        $v = $stmt->fetchColumn();
        if ($v === false || $v === null || $v === '') return $default;
        $d = json_decode($v, true);
        $n = is_numeric($d) ? (int)$d : (is_numeric($v) ? (int)$v : $default);
        return $n > 0 ? $n : $default;
    } catch (Exception $e) { return $default; }
}
/* ── 補件是否需要重新審核（2026-09-08 使用者要求）────────────────────────────
   兩層設定，任一成立就免審：
     ①全站開關 system_parameters(QUOTATION, supp_need_review)＝0（**預設 1＝維持現況**）
     ②該附件的類別全部都勾了 quotation_file_categories.supp_no_review
   ②刻意要求「全部」而不是「任一」：一個附件可以掛多個類別，只要還掛著一個需要審核的
   類別，就代表它仍有需要被看過的內容，放行會讓那個類別的把關失效。
   免審＝直接成為正式附件(active)，不建簽核紀錄、不發通知（使用者拍板），但寫 audit_log。 */
function quotSuppNeedReviewGlobal(PDO $pdo): bool {
    try {
        $st = $pdo->prepare("SELECT param_value FROM system_parameters WHERE param_group='QUOTATION' AND param_key='supp_need_review' LIMIT 1");
        $st->execute();
        $v = $st->fetchColumn();
        if ($v === false || $v === null || $v === '') return true;   // 沒設定過＝維持現況（要審）
        $d = json_decode($v, true);
        return !(($d === 0) || ($d === '0') || ($d === false));
    } catch (Exception $e) { return true; }
}
/** 免審的類別 id（有勾 supp_no_review 的） */
function quotSuppNoReviewCatIds(PDO $pdo): array {
    try {
        return array_map('intval', $pdo->query("SELECT id FROM quotation_file_categories WHERE COALESCE(supp_no_review,0)=1")->fetchAll(PDO::FETCH_COLUMN));
    } catch (Exception $e) { return []; }
}
/** 這個附件（依它的類別）補件時要不要重新審核 */
function quotSuppNeedReview(PDO $pdo, string $categoryIds): bool {
    if (!quotSuppNeedReviewGlobal($pdo)) return false;              // 全站關掉＝一律免審
    $cats = array_values(array_filter(array_map('intval', explode(',', $categoryIds))));
    if (!$cats) return true;                                        // 沒類別的本來就擋在前面，保守起見要審
    $free = quotSuppNoReviewCatIds($pdo);
    if (!$free) return true;
    foreach ($cats as $c) { if (!in_array($c, $free, true)) return true; }
    return false;                                                   // 全部類別都免審才免審
}

// 垃圾桶實體資料夾（被否決補件先搬到這裡，7天後 purge；「先進暫存檔」）
function trashDir(string $base, string $quoteNo): string {
    return rtrim($base, '/\\') . DIRECTORY_SEPARATOR . '_att_trash' . DIRECTORY_SEPARATOR . $quoteNo . DIRECTORY_SEPARATOR;
}
// 懶惰清除：永久刪除已到期的暫存(temp)/垃圾(trash)附件（實體檔＋DB列）。tick 與 list 皆呼叫。
function purgeExpiredQuotAttachments(PDO $pdo, string $base): int {
    if (empty($base)) return 0;
    try {
        $rows = $pdo->query(
            "SELECT id, quote_no, filename, status FROM quotation_attachments
             WHERE status IN ('temp','trash') AND expire_at IS NOT NULL AND expire_at < NOW()"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) { return 0; }
    if (!$rows) return 0;
    $expBase = realpath(rtrim($base, '/\\'));
    $del = $pdo->prepare("DELETE FROM quotation_attachments WHERE id=?");
    $n = 0;
    foreach ($rows as $r) {
        $qn  = safeQuoteNo($r['quote_no']);
        $dir = ($r['status'] === 'trash') ? trashDir($base, $qn) : quoteDir($base, $qn);
        $real = realpath($dir . $r['filename']);
        if ($real && $expBase && strpos($real, $expBase) === 0 && is_file($real)) { @unlink($real); }
        try { $del->execute([$r['id']]); $n++; } catch (Exception $e) {}
    }
    return $n;
}

// ── 自動建立資料表（首次使用時執行）──────────────────────────
function initTables(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS quotation_file_categories (
            id           INT          NOT NULL AUTO_INCREMENT PRIMARY KEY,
            category_name VARCHAR(50) NOT NULL,
            sort_order   INT          NOT NULL DEFAULT 0,
            is_active    TINYINT(1)   NOT NULL DEFAULT 1,
            created_at   DATETIME     DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");
    // 初始類別（僅在空資料表時寫入）
    $cnt = (int)$pdo->query("SELECT COUNT(*) FROM quotation_file_categories")->fetchColumn();
    if ($cnt === 0) {
        $pdo->exec("
            INSERT INTO quotation_file_categories (category_name, sort_order) VALUES
            ('圖面', 1), ('規格書', 2), ('報價計算', 3), ('合約文件', 4)
        ");
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS quotation_attachments (
            id            INT           NOT NULL AUTO_INCREMENT PRIMARY KEY,
            quote_no      VARCHAR(30)   NOT NULL,
            filename      VARCHAR(255)  NOT NULL,
            original_name VARCHAR(255)  DEFAULT NULL,
            category_id   INT           DEFAULT NULL,
            category_ids  VARCHAR(255)  DEFAULT NULL,
            linked_parts  TEXT          DEFAULT NULL,
            file_size     VARCHAR(20)   DEFAULT NULL,
            uploaded_by   VARCHAR(50)   DEFAULT NULL,
            uploaded_at   DATETIME      DEFAULT CURRENT_TIMESTAMP,
            updated_at    DATETIME      DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_qn  (quote_no)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");
    try { $pdo->exec("ALTER TABLE quotation_attachments ADD COLUMN category_ids VARCHAR(255) DEFAULT NULL AFTER category_id"); } catch(PDOException $e){}
    // 附件類別標籤擴充欄位
    try { $pdo->exec("ALTER TABLE quotation_file_categories ADD COLUMN show_in_list TINYINT(1) NOT NULL DEFAULT 0 COMMENT '是否在料號列表顯示最新附件'"); } catch(PDOException $e){}
    try { $pdo->exec("ALTER TABLE quotation_file_categories ADD COLUMN tag_variables TEXT NULL COMMENT '標籤變數定義 JSON [{key,hint,var_type}]'"); } catch(PDOException $e){}
    // 外來文件（AS9100）：是否列入外來文件清單＋清單上顯示的類別名稱（空=直接用標籤名稱）（2026-07-30）
    try { $pdo->exec("ALTER TABLE quotation_file_categories ADD COLUMN is_external_doc TINYINT(1) NOT NULL DEFAULT 0 COMMENT '是否列入外來文件清單'"); } catch(PDOException $e){}
    try { $pdo->exec("ALTER TABLE quotation_file_categories ADD COLUMN external_doc_name VARCHAR(100) NULL COMMENT '外來文件類別名稱(空=用標籤名)'"); } catch(PDOException $e){}
    // 暫存/補件/垃圾狀態機（2026-07-22）：temp=未存檔暫存 active=正式 pending=補件待審 trash=已否決待清
    try { $pdo->exec("ALTER TABLE quotation_attachments ADD COLUMN status VARCHAR(16) NOT NULL DEFAULT 'active' COMMENT 'temp/active/pending/trash' AFTER linked_parts"); } catch(PDOException $e){}
    // 2026-12-14 使用者要求：附件類別可設定「料號綁定方式」（''=不要求／single=單一料號／multi=可多選含全部料號），
    // 且同一附件的各類別可各自綁不同料號（cat_parts JSON：{類別id: null=全部料號 | [料號…]}；linked_parts 維持各類別的聯集，舊讀取端不受影響）
    try { $pdo->exec("ALTER TABLE quotation_file_categories ADD COLUMN part_bind_mode VARCHAR(10) NOT NULL DEFAULT '' COMMENT '料號綁定方式 空=不要求 single=單一 multi=可多選含全部'"); } catch(PDOException $e){}
    try { $pdo->exec("ALTER TABLE quotation_attachments ADD COLUMN cat_parts TEXT NULL COMMENT '各類別各自的連結料號JSON，NULL=各類別沿用linked_parts'"); } catch(PDOException $e){}
    // 2026-09-08 使用者要求：已核准報價單補附件不一定每次都要重新審核
    try { $pdo->exec("ALTER TABLE quotation_file_categories ADD COLUMN supp_no_review TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=此類別的附件補件時免重新審核，直接成為正式附件'"); } catch(PDOException $e){}
    try { $pdo->exec("ALTER TABLE quotation_attachments ADD COLUMN expire_at DATETIME NULL COMMENT 'temp/trash 自動清除到期時間，NULL=不清' AFTER updated_at"); } catch(PDOException $e){}
    try { $pdo->exec("ALTER TABLE quotation_attachments ADD COLUMN trashed_reason VARCHAR(500) NULL COMMENT '補件被否決原因' AFTER expire_at"); } catch(PDOException $e){}
    try { $pdo->exec("ALTER TABLE quotation_attachments ADD INDEX idx_status_expire (status, expire_at)"); } catch(PDOException $e){}
    // 2026-09-15 使用者要求：報價單附件也要能綁廠商（標籤旗標 need_maker 沿用料號附件那一份，
    // 不另建；必填是另一個只在報價單生效的旗標 maker_required_quote）。唯一實作 part_attach_link_lib。
    require_once __DIR__ . '/../common/part_attach_link_lib.php';
    pal_ensure_quote_schema($pdo);
}

/* ── 報價單附件的廠商欄位（2026-09-15）────────────────────────────────────
   哪些標籤要出現廠商欄位＝quotation_file_categories.need_maker（與料號附件共用同一個
   旗標，不寫死標籤名稱＝鐵律4）；要不要必填＝maker_required_quote（只在報價單生效）。 */
/** 這組類別裡有沒有「要填廠商」的 */
function quotCatsNeedMaker(PDO $pdo, string $categoryIds): bool {
    require_once __DIR__ . '/../common/part_attach_link_lib.php';
    $cats = array_values(array_filter(array_map('trim', explode(',', $categoryIds)), fn($x) => $x !== ''));
    return $cats ? pal_cats_hit($cats, pal_maker_cat_ids($pdo)) : false;
}
/** 這組類別裡有沒有「廠商必填」的 */
function quotCatsMakerRequired(PDO $pdo, string $categoryIds): bool {
    require_once __DIR__ . '/../common/part_attach_link_lib.php';
    $cats = array_values(array_filter(array_map('trim', explode(',', $categoryIds)), fn($x) => $x !== ''));
    return $cats ? pal_cats_hit($cats, pal_maker_required_quote_cat_ids($pdo)) : false;
}

$uploadedBy = $_SESSION['id'] ?? $_SESSION['userName'] ?? '';

switch ($action) {

    // ── 取得檔案類別清單 ──────────────────────────────────────
    case 'get_categories':
        initTables($pdo);
        $rows = $pdo->query(
            "SELECT id, category_name, sort_order, COALESCE(show_in_list,0) AS show_in_list, tag_variables,
                    COALESCE(is_external_doc,0) AS is_external_doc, external_doc_name,
                    COALESCE(supp_no_review,0) AS supp_no_review,
                    COALESCE(need_maker,0) AS need_maker,
                    COALESCE(maker_required_quote,0) AS maker_required_quote,
                    COALESCE(part_bind_mode,'') AS part_bind_mode
             FROM quotation_file_categories WHERE is_active=1 ORDER BY sort_order, id"
        )->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success' => true, 'categories' => $rows]);
        break;

    // ── 取得所有類別（含停用，供設定頁使用）──────────────────
    case 'get_all_categories':
        initTables($pdo);
        $rows = $pdo->query(
            "SELECT id, category_name, sort_order, is_active, COALESCE(show_in_list,0) AS show_in_list, tag_variables,
                    COALESCE(is_external_doc,0) AS is_external_doc, external_doc_name,
                    COALESCE(supp_no_review,0) AS supp_no_review,
                    COALESCE(need_maker,0) AS need_maker,
                    COALESCE(maker_required_quote,0) AS maker_required_quote,
                    COALESCE(part_bind_mode,'') AS part_bind_mode
             FROM quotation_file_categories ORDER BY sort_order, id"
        )->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success' => true, 'categories' => $rows]);
        break;

    // ── 新增 / 修改類別 ──────────────────────────────────────
    case 'save_category':
        $catId      = intval($_POST['cat_id'] ?? 0);
        $name       = trim($_POST['category_name'] ?? '');
        $order      = intval($_POST['sort_order'] ?? 0);
        $reactivate = intval($_POST['reactivate'] ?? 0);
        $showInList = intval($_POST['show_in_list'] ?? 0) ? 1 : 0;
        $tagVars    = trim($_POST['tag_variables'] ?? '') ?: null;
        $isExtDoc   = intval($_POST['is_external_doc'] ?? 0) ? 1 : 0;
        $extDocName = trim($_POST['external_doc_name'] ?? '') ?: null;
        initTables($pdo);
        if ($catId && $reactivate) {
            $pdo->prepare("UPDATE quotation_file_categories SET is_active=1 WHERE id=?")
                ->execute([$catId]);
            echo json_encode(['success'=>true,'message'=>'已重新啟用','cat_id'=>$catId]);
        } elseif ($catId) {
            if (!$name) { echo json_encode(['success'=>false,'message'=>'類別名稱不可為空']); exit; }
            // 只更新有送來的欄位：不同頁面的編輯表單欄位不齊（報價頁無 show_in_list、主檔頁無外來文件…），
            // 沒送的欄位保持原值，避免互相洗掉設定
            $sets = ['category_name=?', 'sort_order=?'];
            $vals = [$name, $order];
            if (isset($_POST['show_in_list']))      { $sets[]='show_in_list=?';      $vals[]=$showInList; }
            if (isset($_POST['tag_variables']))     { $sets[]='tag_variables=?';     $vals[]=$tagVars; }
            if (isset($_POST['is_external_doc']))   { $sets[]='is_external_doc=?';   $vals[]=$isExtDoc; }
            if (isset($_POST['external_doc_name'])) { $sets[]='external_doc_name=?'; $vals[]=$extDocName; }
            // 「補件免重新審核」＝把一道簽核關卡關掉，故另外驗權限（需報價單設定權限）。
            // 只擋這一個欄位，其餘既有欄位的存檔行為完全不變（主檔管理頁不會送這個欄位）。
            if (isset($_POST['supp_no_review'])) {
                $_cf = _quotFeats($pdo);
                if (!rbac_has($_cf, 'all') && !rbac_has($_cf, 'quotation_settings')) {
                    echo json_encode(['success'=>false,'message'=>'沒有報價單設定權限，不能變更「補件免重新審核」']); exit;
                }
                $sets[]='supp_no_review=?'; $vals[]=(intval($_POST['supp_no_review']) ? 1 : 0);
            }
            // 廠商欄位（2026-09-15）：need_maker 是「要不要有廠商欄位」（料號附件與報價單附件共用同一個
            // 旗標）、maker_required_quote 是「報價單附件要不要必填」（使用者拍板只在報價單生效）。
            // 兩者都會改變別人畫面上的必填規則，故一樣要報價單設定權限；沒送的頁面完全不受影響。
            if (isset($_POST['need_maker']) || isset($_POST['maker_required_quote'])) {
                $_mf = _quotFeats($pdo);
                if (!rbac_has($_mf, 'all') && !rbac_has($_mf, 'quotation_settings')) {
                    echo json_encode(['success'=>false,'message'=>'沒有報價單設定權限，不能變更廠商欄位設定']); exit;
                }
                require_once __DIR__ . '/../common/part_attach_link_lib.php';
                pal_ensure_quote_schema($pdo);
                if (isset($_POST['need_maker']))           { $sets[]='need_maker=?';           $vals[]=(intval($_POST['need_maker']) ? 1 : 0); }
                if (isset($_POST['maker_required_quote'])) { $sets[]='maker_required_quote=?'; $vals[]=(intval($_POST['maker_required_quote']) ? 1 : 0); }
            }
            // 料號綁定方式（2026-12-14）：會改變報價單附件的必填規則，同樣要報價單設定權限；沒送的頁面不受影響
            if (isset($_POST['part_bind_mode'])) {
                $_bf = _quotFeats($pdo);
                if (!rbac_has($_bf, 'all') && !rbac_has($_bf, 'quotation_settings')) {
                    echo json_encode(['success'=>false,'message'=>'沒有報價單設定權限，不能變更料號綁定方式']); exit;
                }
                $pbm = (string)$_POST['part_bind_mode'];
                if (!in_array($pbm, ['', 'single', 'multi'], true)) { echo json_encode(['success'=>false,'message'=>'料號綁定方式不合法']); exit; }
                $sets[]='part_bind_mode=?'; $vals[]=$pbm;
            }
            $vals[] = $catId;
            $pdo->prepare("UPDATE quotation_file_categories SET ".implode(',', $sets)." WHERE id=?")
                ->execute($vals);
            echo json_encode(['success'=>true,'message'=>'已更新','cat_id'=>$catId]);
        } else {
            if (!$name) { echo json_encode(['success'=>false,'message'=>'類別名稱不可為空']); exit; }
            $pdo->prepare("INSERT INTO quotation_file_categories (category_name,sort_order,show_in_list,tag_variables,is_external_doc,external_doc_name) VALUES (?,?,?,?,?,?)")
                ->execute([$name, $order, $showInList, $tagVars, $isExtDoc, $extDocName]);
            echo json_encode(['success'=>true,'message'=>'已新增','cat_id'=>(int)$pdo->lastInsertId()]);
        }
        break;

    // ── 拖移排序類別 ──────────────────────────────────────────
    case 'reorder_categories':
        $ids = json_decode($_POST['ids'] ?? '[]', true);
        if (!is_array($ids)) { echo json_encode(['success'=>false]); exit; }
        $stmt = $pdo->prepare("UPDATE quotation_file_categories SET sort_order=? WHERE id=?");
        foreach ($ids as $i => $id) $stmt->execute([$i, intval($id)]);
        echo json_encode(['success' => true]);
        break;

    // ── 停用類別（軟刪除，保留歷史附件的 category_id 關聯）──
    case 'deactivate_category':
        $catId = intval($_POST['cat_id'] ?? 0);
        if (!$catId) { echo json_encode(['success'=>false,'message'=>'參數錯誤']); exit; }
        $pdo->prepare("UPDATE quotation_file_categories SET is_active=0 WHERE id=?")->execute([$catId]);
        echo json_encode(['success'=>true,'message'=>'已停用']);
        break;

    // ── 上傳檔案 ─────────────────────────────────────────────
    case 'upload_file':
        initTables($pdo);
        $quoteNo = safeQuoteNo($_POST['quote_no'] ?? '');
        if (empty($quoteNo)) {
            echo json_encode(['success' => false, 'message' => '請先填寫報價單號']); exit;
        }
        $base = getUploadBase($pdo);
        if (empty($base)) {
            echo json_encode(['success' => false, 'message' => '尚未設定儲存路徑，請點擊右上角 ⚙ 設定']); exit;
        }
        $dir = quoteDir($base, $quoteNo);
        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            echo json_encode(['success' => false, 'message' => '無法建立目錄：' . $dir]); exit;
        }
        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            $errMap = [
                UPLOAD_ERR_INI_SIZE   => '檔案超過 PHP 設定上限',
                UPLOAD_ERR_FORM_SIZE  => '檔案超過表單上限',
                UPLOAD_ERR_PARTIAL    => '檔案只上傳一部分',
                UPLOAD_ERR_NO_FILE    => '未選擇檔案',
                UPLOAD_ERR_NO_TMP_DIR => '暫存目錄不存在',
                UPLOAD_ERR_CANT_WRITE => '無法寫入磁碟',
            ];
            $code = $_FILES['file']['error'] ?? -1;
            echo json_encode(['success' => false, 'message' => $errMap[$code] ?? '上傳失敗 (錯誤碼 '.$code.')']); exit;
        }
        $originalName = $_FILES['file']['name'];
        $safeName = preg_replace('/[\\/\\\\:*?"<>|]/', '_', $originalName);
        if (file_exists($dir . $safeName)) {
            $safeName = date('YmdHis') . '_' . $safeName;
        }
        $sizeStr = fmtSize((int)$_FILES['file']['size']);
        if (move_uploaded_file($_FILES['file']['tmp_name'], $dir . $safeName)) {
            // 寫入元數據——一律先存為暫存(temp)，存檔/存草稿後才由 promote 轉正式(active)；
            // 逾期(預設2天)未存檔則自動清除。存檔前不對外顯示（外部查閱一律只讀 active）。
            $tempDays = getQuotAttachDays($pdo, 'temp_attach_days', 2);
            $ins = $pdo->prepare("
                INSERT INTO quotation_attachments (quote_no, filename, original_name, file_size, uploaded_by, status, expire_at)
                VALUES (?, ?, ?, ?, ?, 'temp', DATE_ADD(NOW(), INTERVAL ? DAY))
            ");
            $ins->execute([$quoteNo, $safeName, $originalName, $sizeStr, $uploadedBy, $tempDays]);
            $attachId = (int)$pdo->lastInsertId();
            $extUp = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));
            if ($extUp === 'dwg') {
                require_once __DIR__ . '/../common/dwg_preview_lib.php';
                eg_dwg_preview_trigger_async($pdo, $dir . $safeName);
            // 報價附件是以「真實檔名」存在每張報價單自己的資料夾裡，組合檔(.iam)要用到的
            // 零件檔就在同一個資料夾旁邊，Inventor 會自動解析到——不需要像料號／訂單附件
            // 那樣先把亂碼檔名還原成原始檔名複製到暫存資料夾（見 inventor_preview_lib）
            } elseif ($extUp === 'ipt' || $extUp === 'x_t' || $extUp === 'iam') {
                require_once __DIR__ . '/../common/inventor_preview_lib.php';
                eg_inventor_preview_trigger_async($pdo, $dir . $safeName);
            }
            echo json_encode([
                'success'       => true,
                'attachment_id' => $attachId,
                'filename'      => $safeName,
                'original_name' => $originalName,
                'size'          => $sizeStr,
                'mtime'         => date('Y-m-d H:i'),
                'category_id'   => null,
                'category_ids'  => null,
                'category_name' => null,
                'linked_parts'  => null,
                'status'        => 'temp',
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => '移動檔案失敗，請確認路徑權限']);
        }
        break;

    // ── 列出檔案（含類別 + 料號連結）────────────────────────
    case 'list_files':
        initTables($pdo);
        $quoteNo = safeQuoteNo($_GET['quote_no'] ?? '');
        $base    = getUploadBase($pdo);
        purgeExpiredQuotAttachments($pdo, $base); // 順帶清除已到期的暫存/垃圾附件
        $files   = [];
        if (!empty($base) && !empty($quoteNo)) {
            $dir = quoteDir($base, $quoteNo);
            if (is_dir($dir)) {
                // 讀 DB 元數據（JOIN 類別名稱）。編輯畫面為擁有者工作區，顯示 temp/active/pending，
                // 但不顯示 trash（已否決，實體檔已搬到 _att_trash）。
                $stmt = $pdo->prepare("
                    SELECT a.id, a.filename, a.original_name, a.category_id, a.category_ids,
                           a.linked_parts, a.cat_parts, a.file_size, a.status,
                           DATE_FORMAT(a.uploaded_at,'%Y-%m-%d %H:%i') AS mtime,
                           c.category_name,
                           COALESCE(a.maker_no,'') AS maker_no,
                           COALESCE(NULLIF(ml.maker_id,''), ml.maker_id_all, '') AS maker_name
                    FROM quotation_attachments a
                    LEFT JOIN quotation_file_categories c ON c.id = a.category_id
                    LEFT JOIN maker_list ml ON ml.maker_id_no = a.maker_no
                    WHERE a.quote_no = ? AND a.status <> 'trash'
                ");
                $stmt->execute([$quoteNo]);
                $dbMap = [];
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $dbMap[$row['filename']] = $row;
                }
                foreach (scandir($dir) as $f) {
                    if ($f === '.' || $f === '..') continue;
                    $fp = $dir . $f;
                    if (!is_file($fp)) continue;
                    $db = $dbMap[$f] ?? null;
                    $files[] = [
                        'attachment_id' => $db ? (int)$db['id']   : null,
                        'filename'      => $f,
                        'original_name' => $db['original_name'] ?? $f,
                        'size'          => $db['file_size']     ?? fmtSize((int)filesize($fp)),
                        'mtime'         => $db['mtime']         ?? date('Y-m-d H:i', filemtime($fp)),
                        'category_id'   => $db ? $db['category_id']   : null,
                        // 2026-09-15：原本漏回傳 category_ids，前端只好退回只認 category_id（第一個類別），
                        // 掛多個標籤的附件重新整理後就少顯示了（全庫 10 筆）。廠商欄位要靠全部類別判定，
                        // 所以這裡把它補回去；必備類別的判定結果不受影響（那 10 筆的第一個類別本來就是必備的那個）。
                        'category_ids'  => $db ? ($db['category_ids'] ?: ($db['category_id'] ? (string)$db['category_id'] : null)) : null,
                        'category_name' => $db ? $db['category_name'] : null,
                        'linked_parts'  => $db ? $db['linked_parts']  : null,
                        'cat_parts'     => $db ? $db['cat_parts']     : null,
                        'maker_no'      => $db ? (string)($db['maker_no'] ?? '')   : '',
                        'maker_name'    => $db ? (string)($db['maker_name'] ?? '') : '',
                        'status'        => $db ? ($db['status'] ?? 'active') : 'active',
                    ];
                }
            }
        }
        // ── 由料號附件綁過來的附件（2026-09-08 使用者要求）──────────────────
        //   本來應該傳在報價單裡的附件，業務補傳到料號附件時報價單上就看不到了。
        //   料號附件那邊勾了「與報價單共用」的標籤可以綁定報價單，綁到的就在這裡一起回傳。
        //   **只建關聯不複製檔案**：所以事後換檔、旋轉、改標籤兩邊都是同一份、自動同步。
        //   這些列標了 from_part=1，前端用另一套唯讀的畫法（沒有刪除鈕、不能改類別），
        //   既有的附件列一行程式都沒動。
        if (!empty($quoteNo)) {
            require_once __DIR__ . '/../common/part_attach_link_lib.php';
            foreach (pal_quote_linked_part_attachments($pdo, $quoteNo) as $pf) {
                $files[] = [
                    'attachment_id' => null,                 // 不是 quotation_attachments 的列，不可讓前端拿去改
                    'part_attach_id'=> (int)$pf['id'],
                    'from_part'     => 1,
                    'part_no'       => $pf['part_no'],
                    'filename'      => $pf['filename'],
                    'original_name' => $pf['original_name'] ?: $pf['filename'],
                    'size'          => $pf['file_size'] ?: '',
                    'mtime'         => $pf['uploaded_at'] ? date('Y-m-d H:i', strtotime($pf['uploaded_at'])) : '',
                    'category_id'   => null,
                    'category_ids'  => $pf['category_ids'],
                    'category_name' => null,
                    'linked_parts'  => null,
                    'note'          => $pf['note'],
                    'maker_no'      => (string)($pf['maker_no'] ?? ''),
                    'maker_name'    => (string)($pf['maker_name'] ?? ''),
                    'uploaded_by'   => $pf['uploaded_by'],
                    'status'        => 'active',
                ];
            }
        }
        echo json_encode(['success' => true, 'files' => $files]);
        break;

    // ── 更新附件的類別與料號連結 ──────────────────────────────
    case 'update_attachment':
        $attachId    = intval($_POST['attachment_id'] ?? 0);
        $rawCatIds   = trim($_POST['category_ids'] ?? $_POST['category_id'] ?? '');
        // 解析多類別 ID（逗號分隔整數）
        $catIdArr    = array_values(array_filter(array_map('intval', explode(',', $rawCatIds))));
        $catIdsStr   = $catIdArr ? implode(',', $catIdArr) : null;
        $firstCatId  = $catIdArr[0] ?? null;
        $rawParts    = $_POST['linked_parts'] ?? 'all';
        $linkedParts = ($rawParts === 'all' || $rawParts === '') ? null : $rawParts;
        // 各類別各自的料號（沒送＝舊呼叫端，存成 NULL＝各類別沿用 linked_parts，避免舊的 cat_parts 蓋過新的 linked_parts）
        $catPartsJson = null;
        if (isset($_POST['cat_parts']) && $_POST['cat_parts'] !== '') {
            $cpIn = json_decode((string)$_POST['cat_parts'], true);
            if (!is_array($cpIn)) { echo json_encode(['success'=>false,'message'=>'cat_parts 格式不正確']); exit; }
            $cpOut = [];
            foreach ($cpIn as $k => $v) {
                $k = intval($k);
                if (!$k || !in_array($k, $catIdArr, true)) continue;      // 只收這個附件實際勾選的類別
                $cpOut[$k] = is_array($v) ? array_values(array_unique(array_map('strval', $v))) : null;
            }
            $catPartsJson = $cpOut ? json_encode($cpOut, JSON_UNESCAPED_UNICODE) : null;
        }

        if (!$attachId) {
            echo json_encode(['success' => false, 'message' => '缺少 attachment_id']); exit;
        }
        initTables($pdo);
        require_once __DIR__ . '/../common/part_attach_link_lib.php';

        // ── 廠商（2026-09-15 使用者要求）────────────────────────────────────
        // `array_key_exists` 而不是 `!empty`：**沒送這個欄位＝舊的呼叫端（例如補件送審時
        // 那支只改類別與料號的儲存），不可以把已填的廠商洗掉**；送了空字串才是真的要清掉。
        $curRow = $pdo->prepare("SELECT category_ids, category_id, COALESCE(maker_no,'') AS maker_no, dl_is_customer FROM quotation_attachments WHERE id=? LIMIT 1");
        $curRow->execute([$attachId]);
        $cur = $curRow->fetch(PDO::FETCH_ASSOC);
        if (!$cur) { echo json_encode(['success'=>false,'message'=>'找不到此附件']); exit; }
        $oldCats  = (string)($cur['category_ids'] ?: ($cur['category_id'] ? (string)$cur['category_id'] : ''));
        $oldMaker = (string)$cur['maker_no'];
        // 下載權限分類鎖定（唯一實作 attach_download_perm_lib）：見 Part_Attachment_API.php
        // update_meta 同一處註解，規則完全一致。報價附件上傳當下不帶標籤（curDlCust 為
        // NULL），所以第一次掛標籤時會直接按新值分類、不視為「變更」，不需要解鎖。
        require_once __DIR__ . '/../common/attach_download_perm_lib.php';
        $curDlCustQ = $cur['dl_is_customer'];
        $curDlCustQ = ($curDlCustQ === null) ? null : (int)$curDlCustQ;
        $lockChkQ = eg_adp_check_classification_lock($pdo, _quotUid(), $curDlCustQ, $catIdsStr);
        if (!$lockChkQ['ok']) { echo json_encode(['success'=>false,'message'=>$lockChkQ['msg'],'dl_locked'=>true]); exit; }

        $makerSent = array_key_exists('maker_no', $_POST);
        $makerNo   = $oldMaker;
        if ($makerSent) {
            try { $makerNo = (string)(pal_check_maker_no($pdo, (string)$_POST['maker_no']) ?? ''); }
            catch (Exception $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); exit; }
        }
        // 標籤已經不需要廠商了就順手清掉，免得留一個看不見的值
        if ($makerNo !== '' && !quotCatsNeedMaker($pdo, (string)$catIdsStr)) $makerNo = '';

        // 必填檢查（前端擋一次、後端同規則再擋一次＝鐵律8）。
        // **只擋「這次動到的」**（使用者拍板）：這次新掛上必填廠商的標籤、或這次把廠商清掉，
        // 才要求一定要有廠商；本來就掛著、本來就沒填的舊附件不擋，只在畫面上提示，
        // 否則一開啟必填，既有報價單光是改個別的標籤都會被擋住＝影響現有使用者。
        if (quotCatsMakerRequired($pdo, (string)$catIdsStr) && $makerNo === '') {
            $addedRequired = quotCatsMakerRequired($pdo, (string)$catIdsStr)
                             && !quotCatsMakerRequired($pdo, $oldCats);
            $clearedMaker  = $makerSent && $oldMaker !== '';
            if ($addedRequired || $clearedMaker) {
                echo json_encode(['success'=>false,'code'=>'MAKER_REQUIRED',
                                  'message'=>'這個附件類別已設定「廠商必填」，請先選擇廠商']); exit;
            }
        }

        $pdo->prepare("
            UPDATE quotation_attachments
            SET category_id=?, category_ids=?, linked_parts=?, cat_parts=?, maker_no=?, dl_is_customer=?, updated_at=NOW()
            WHERE id=?
        ")->execute([$firstCatId, $catIdsStr, $linkedParts, $catPartsJson, ($makerNo !== '' ? $makerNo : null), $lockChkQ['new_is_customer'], $attachId]);
        $mkName = '';
        if ($makerNo !== '') {
            $nm = pal_maker_names($pdo, [$makerNo]);
            $mkName = (string)($nm[$makerNo] ?? '');
        }
        echo json_encode(['success' => true, 'maker_no' => $makerNo, 'maker_name' => $mkName]);
        break;

    // ── 廠商自動完成（報價單附件的廠商欄位用）────────────────────
    case 'maker_search': {
        $kw   = trim($_GET['kw'] ?? $_POST['kw'] ?? '');
        require_once __DIR__ . '/../common/part_attach_link_lib.php';
        echo json_encode(['success' => true, 'data' => pal_maker_search($pdo, $kw, 15)]);
        break;
    }

    // ── 刪除單一檔案（+ DB 記錄）─────────────────────────────
    case 'delete_file':
        $quoteNo  = safeQuoteNo($_POST['quote_no'] ?? '');
        $filename = basename($_POST['filename'] ?? '');
        $base     = getUploadBase($pdo);
        if (empty($quoteNo) || empty($filename) || empty($base)) {
            echo json_encode(['success' => false, 'message' => '參數錯誤']); exit;
        }
        $filepath    = quoteDir($base, $quoteNo) . $filename;
        $realPath    = realpath($filepath);
        $expectedDir = realpath(rtrim($base, '/\\') . DIRECTORY_SEPARATOR . $quoteNo);
        if ($realPath && $expectedDir && strpos($realPath, $expectedDir) === 0 && is_file($realPath)) {
            if (unlink($realPath)) {
                $pdo->prepare("DELETE FROM quotation_attachments WHERE quote_no=? AND filename=?")
                    ->execute([$quoteNo, $filename]);
                echo json_encode(['success' => true, 'message' => '已刪除']);
            } else {
                echo json_encode(['success' => false, 'message' => '刪除失敗，請確認檔案權限']);
            }
        } else {
            echo json_encode(['success' => false, 'message' => '檔案不存在或路徑錯誤']);
        }
        break;

    // ── 刪除整個報價單資料夾（+ 所有 DB 記錄）──────────────
    case 'delete_folder':
        $quoteNo = safeQuoteNo($_POST['quote_no'] ?? '');
        $base    = getUploadBase($pdo);
        if (empty($quoteNo) || empty($base)) {
            echo json_encode(['success' => false, 'message' => '參數錯誤']); exit;
        }
        $dir          = quoteDir($base, $quoteNo);
        $realDir      = realpath($dir);
        $expectedBase = realpath(rtrim($base, '/\\'));
        if (!$realDir || !$expectedBase || strpos($realDir, $expectedBase) !== 0) {
            // 目錄不存在，仍清除 DB 記錄
            $pdo->prepare("DELETE FROM quotation_attachments WHERE quote_no=?")->execute([$quoteNo]);
            echo json_encode(['success' => true, 'message' => '目錄不存在，DB 記錄已清除']);
            exit;
        }
        $items = array_diff(scandir($realDir), ['.', '..']);
        $allOk = true;
        foreach ($items as $f) {
            $fp = $realDir . DIRECTORY_SEPARATOR . $f;
            if (is_file($fp) && !unlink($fp)) $allOk = false;
        }
        if ($allOk && rmdir($realDir)) {
            $pdo->prepare("DELETE FROM quotation_attachments WHERE quote_no=?")->execute([$quoteNo]);
            echo json_encode(['success' => true, 'message' => '資料夾已刪除']);
        } else {
            echo json_encode(['success' => false, 'message' => '部分檔案刪除失敗，請確認權限']);
        }
        break;

    // ── 下載 / 預覽檔案 ─────────────────────────────────────
    case 'download':
        if (!_quotCanView($pdo)) { http_response_code(403); echo '無報價查閱權限'; exit; }
        $quoteNo  = safeQuoteNo($_GET['quote_no'] ?? '');
        $filename = basename($_GET['filename'] ?? '');
        $base     = getUploadBase($pdo);
        if (empty($quoteNo) || empty($filename) || empty($base)) {
            http_response_code(400); echo '參數錯誤'; exit;
        }
        $filepath    = quoteDir($base, $quoteNo) . $filename;
        $realPath    = realpath($filepath);
        $expectedDir = realpath(rtrim($base, '/\\') . DIRECTORY_SEPARATOR . $quoteNo);
        if (!$realPath || !$expectedDir || strpos($realPath, $expectedDir) !== 0 || !is_file($realPath)) {
            http_response_code(404); echo '檔案不存在'; exit;
        }
        // 下載權限（唯一實作 attach_download_perm_lib）：只擋真正的「另存/下載」（?dl=1），
        // 一般內嵌預覽（inline，不帶 dl）完全不受影響。
        if (!empty($_GET['dl'])) {
            require_once __DIR__ . '/../common/attach_download_perm_lib.php';
            $qCat = $pdo->prepare("SELECT category_ids FROM quotation_attachments WHERE quote_no=? AND filename=? LIMIT 1");
            $qCat->execute([$quoteNo, $filename]);
            $gate = eg_adp_gate_download($pdo, _quotUid(), false, $filename, (string)$qCat->fetchColumn());
            if (!$gate['ok']) { http_response_code(403); echo $gate['msg']; exit; }
        }
        while (ob_get_level()) ob_end_clean();
        $ext  = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $mime = match($ext) {
            'pdf'              => 'application/pdf',
            'png'              => 'image/png',
            'jpg', 'jpeg'      => 'image/jpeg',
            'gif'              => 'image/gif',
            'xlsx', 'xls'      => 'application/vnd.ms-excel',
            'docx', 'doc'      => 'application/msword',
            default            => 'application/octet-stream',
        };
        header('Content-Type: ' . $mime);
        // inline 預覽／?dl=1 另存新檔（可用 dl_name 指定檔名）＋快取標頭，共用實作見 attach_lib
        require_once __DIR__ . '/../common/attach_lib.php';
        eg_attach_send_disposition($filename);
        header('Content-Length: ' . filesize($realPath));
        readfile($realPath);
        exit;

    // ── DWG 預覽（轉成 PDF 給瀏覽器內嵌，唯一轉檔實作見 dwg_preview_lib）────
    case 'preview_dwg': {
        if (!_quotCanView($pdo)) { http_response_code(403); exit; }
        $quoteNo  = safeQuoteNo($_GET['quote_no'] ?? '');
        $filename = basename($_GET['filename'] ?? '');
        $base     = getUploadBase($pdo);
        if (empty($quoteNo) || empty($filename) || empty($base) || strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'dwg') {
            http_response_code(400); exit;
        }
        $filepath    = quoteDir($base, $quoteNo) . $filename;
        $realPath    = realpath($filepath);
        $expectedDir = realpath(rtrim($base, '/\\') . DIRECTORY_SEPARATOR . $quoteNo);
        if (!$realPath || !$expectedDir || strpos($realPath, $expectedDir) !== 0 || !is_file($realPath)) {
            http_response_code(404); exit;
        }
        require_once __DIR__ . '/../common/dwg_preview_lib.php';
        $pdfFp = eg_dwg_preview_pdf($pdo, $realPath);
        if (!$pdfFp) { http_response_code(503); echo 'DWG 轉檔失敗或暫時無法使用'; exit; }
        require_once __DIR__ . '/../common/attach_lib.php';
        header('Content-Type: application/pdf');
        header('Cache-Control: private, max-age=300');
        eg_attach_send_disposition(pathinfo($filename, PATHINFO_FILENAME) . '.pdf');
        header('Content-Length: ' . filesize($pdfFp));
        readfile($pdfFp);
        exit;
    }

    // ── IPT/X_T 預覽（轉成 STEP 給既有 3D 檢視器用，唯一轉檔實作見 inventor_preview_lib）─
    case 'preview_3d': {
        if (!_quotCanView($pdo)) { http_response_code(403); exit; }
        $quoteNo  = safeQuoteNo($_GET['quote_no'] ?? '');
        $filename = basename($_GET['filename'] ?? '');
        $base     = getUploadBase($pdo);
        $ext3d = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (empty($quoteNo) || empty($filename) || empty($base) || !in_array($ext3d, ['ipt','x_t','iam'], true)) {
            http_response_code(400); exit;
        }
        $filepath    = quoteDir($base, $quoteNo) . $filename;
        $realPath    = realpath($filepath);
        $expectedDir = realpath(rtrim($base, '/\\') . DIRECTORY_SEPARATOR . $quoteNo);
        if (!$realPath || !$expectedDir || strpos($realPath, $expectedDir) !== 0 || !is_file($realPath)) {
            http_response_code(404); exit;
        }
        require_once __DIR__ . '/../common/inventor_preview_lib.php';
        // 轉檔要 9~10 秒，PHP session 檔整個請求都鎖著——不先放掉，使用者在轉檔期間的
        // 其他請求會全部被卡住（見 Part_Attachment_API 同一處說明）。權限已檢查完畢。
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $stepFp = eg_inventor_preview_step($pdo, $realPath);
        if (!$stepFp) { http_response_code(503); echo 'IPT/X_T 轉檔失敗或暫時無法使用'; exit; }
        require_once __DIR__ . '/../common/attach_lib.php';
        header('Content-Type: application/step');
        header('Cache-Control: private, max-age=300');
        eg_attach_send_disposition(pathinfo($filename, PATHINFO_FILENAME) . '.stp');
        header('Content-Length: ' . filesize($stepFp));
        readfile($stepFp);
        exit;
    }

    // ── 旋轉影像附件並覆寫存檔（永久生效；需編輯權限）──
    // 只處理圖片檔(90/180/270)；PDF/Office 檔不支援(請用原軟體轉正後重新上傳)。
    case 'rotate_file': {
        $feats   = _quotFeats($pdo);
        $isAdmin = rbac_has($feats, 'all');
        if (!$isAdmin && !rbac_has($feats, 'quotation_edit')) {
            http_response_code(403); echo json_encode(['success'=>false,'message'=>'無編輯權限，不能旋轉附件']); break;
        }
        $quoteNo  = safeQuoteNo($_POST['quote_no'] ?? '');
        $filename = basename($_POST['filename'] ?? '');
        $deg      = (int)($_POST['deg'] ?? 90);            // 順時針度數：90 / 180 / -90(=逆時針90)
        if (!in_array($deg, [90, 180, -90, 270], true)) $deg = 90;
        $base = getUploadBase($pdo);
        if ($quoteNo === '' || $filename === '' || $base === '') { echo json_encode(['success'=>false,'message'=>'參數錯誤']); break; }
        $filepath    = quoteDir($base, $quoteNo) . $filename;
        $realPath    = realpath($filepath);
        $expectedDir = realpath(rtrim($base, '/\\') . DIRECTORY_SEPARATOR . $quoteNo);
        if (!$realPath || !$expectedDir || strpos($realPath, $expectedDir) !== 0 || !is_file($realPath)) {
            echo json_encode(['success'=>false,'message'=>'檔案不存在']); break;
        }
        // 旋轉本體走全站共用檔（2026-08-26 起，鐵律4：原本這裡自己刻了一份，
        // 圖面查閱又刻了第二份，兩份的品質、EXIF 方向、大圖記憶體處理各走各的）。
        // 換過來之後這一頁順便修好三件原本會出錯的事：
        //   ① 手機拍的 JPG 依 EXIF 方向先轉正（原本沒處理，轉出來角度會是錯的）
        //   ② 大圖先動態拉高 memory_limit（原本超過 memory_limit 就是白畫面 fatal）
        //   ③ 先寫暫存檔、驗證成功才覆蓋正本（原本直接寫回原檔，中途失敗會弄壞正本）
        require_once __DIR__ . '/../common/image_rotate_lib.php';
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (!in_array($ext, ['png','jpg','jpeg','gif','bmp','webp'], true)) {
            // 本頁維持只給圖片轉（共用檔本身支援 PDF，但報價附件的檢視器只對圖片開）
            echo json_encode(['success'=>false,'message'=>'只有圖片檔可旋轉；PDF／Office 檔請用原軟體轉正後重新上傳']); break;
        }
        echo json_encode(eg_rotate_file($realPath, $deg));
        break;
    }

    // ══════════════════════════════════════════════════════════
    // 補件重審（功能2）：已核准報價單追加附件，需經簽核者審核「是否允許放入此報價單」
    // ══════════════════════════════════════════════════════════

    // ── 送出補件審核：把剛上傳的暫存(temp)附件轉為待審(pending)並通知簽核者 ──
    case 'submit_supplement': {
        initTables($pdo);
        require_once __DIR__ . '/../common/quotation_supplement.php';
        $quoteNo = safeQuoteNo($_POST['quote_no'] ?? '');
        $rawIds  = $_POST['attachment_ids'] ?? '';
        $ids     = is_array($rawIds) ? $rawIds : (json_decode($rawIds, true) ?: explode(',', (string)$rawIds));
        $ids     = array_values(array_filter(array_map('intval', (array)$ids)));
        if ($quoteNo === '' || empty($ids)) { echo json_encode(['success'=>false,'message'=>'參數不足']); break; }

        // 報價單須存在
        $qStmt = $pdo->prepare("SELECT quote_id, created_by, approval_status, note FROM quotation_list WHERE quote_no=? LIMIT 1");
        $qStmt->execute([$quoteNo]);
        $quote = $qStmt->fetch(PDO::FETCH_ASSOC);
        if (!$quote) { echo json_encode(['success'=>false,'message'=>'找不到此報價單']); break; }

        $feats   = _quotFeats($pdo);
        $isAdmin = rbac_has($feats, 'all');
        $canEdit = $isAdmin || rbac_has($feats, 'quotation_edit');
        $isOwner = ((int)$quote['created_by'] === _quotUid());
        $isApproved = (($quote['approval_status'] ?? '') === 'approved');

        /* ── 管理員補附件到「ERP 匯入補建的歷史報價單」（2026-09-15 使用者要求）──────
           這種單從來沒有走過簽核，所以原本那顆「已核准才出現」的補件按鈕看不到，
           12,496 張舊單等於沒有任何補附件的入口。使用者拍板兩件事：
             ①只開放給管理員 ②只開放 ERP 匯入補建的歷史單（其他沒簽核的單不給）
           而且**直接成為正式附件、不送審**——補件審核的用意是保護「已核准」的單不被偷改，
           舊單既沒核准過又限定管理員，送審等於管理員自己審自己。仍寫 audit_log 留痕。 */
        $legacyMode = false;
        if (!$isApproved) {
            require_once __DIR__ . '/../common/quotation_legacy_lib.php';
            if (!$isAdmin) {
                echo json_encode(['success'=>false,'message'=>'此報價單尚未核准，附件請直接編輯報價單並存檔即可，毋須補件審核']); break;
            }
            if (!eg_quot_is_legacy_import($quote['note'] ?? '')) {
                echo json_encode(['success'=>false,'message'=>'只有 ERP 匯入補建的歷史報價單才提供管理員補附件；這張單請直接編輯報價單並存檔']); break;
            }
            $legacyMode = true;
        } else {
            // 權限：報價單建立者本人，或具 quotation_edit（管理者全權）
            if (!$canEdit && !$isOwner) { http_response_code(403); echo json_encode(['success'=>false,'message'=>'無補件權限']); break; }
        }

        $uid  = _quotUid();
        $name = eg_quotation_current_user_name($pdo, $uid);
        $ph   = implode(',', array_fill(0, count($ids), '?'));
        $sel  = $pdo->prepare("SELECT id, original_name, category_ids, linked_parts, COALESCE(maker_no,'') AS maker_no
                               FROM quotation_attachments
                               WHERE quote_no=? AND status='temp' AND id IN ($ph)");
        $sel->execute(array_merge([$quoteNo], $ids));
        $targets = $sel->fetchAll(PDO::FETCH_ASSOC);
        if (empty($targets)) { echo json_encode(['success'=>false,'message'=>'沒有可送審的補件附件（需先上傳並設定類別）']); break; }

        $done = 0; $skipped = []; $autoActive = 0;
        foreach ($targets as $t) {
            if (empty($t['category_ids'])) { $skipped[] = ($t['original_name'] ?: ('#'.$t['id'])) . '（未設類別）'; continue; }
            // 廠商必填（2026-09-15）：這是這次新上傳的附件，一律算「這次動到的」，所以要擋（鐵律8）
            if (quotCatsMakerRequired($pdo, (string)$t['category_ids']) && (string)$t['maker_no'] === '') {
                $skipped[] = ($t['original_name'] ?: ('#'.$t['id'])) . '（未選廠商）'; continue;
            }
            $attId = (int)$t['id'];
            // 免審（全站關掉審核，或這個附件的類別全部都勾了免審）＝直接成為正式附件。
            // 不建簽核紀錄、不發通知（使用者拍板：發了等於還是要人去點），但一定要留稽核。
            if ($legacyMode || !quotSuppNeedReview($pdo, (string)$t['category_ids'])) {
                $pdo->prepare("UPDATE quotation_attachments SET status='active', expire_at=NULL WHERE id=? AND status='temp'")->execute([$attId]);
                try {
                    $pdo->prepare("INSERT INTO audit_log (action_type,target_type,target_id,target_name,changes,user_id,operator,created_at)
                                   VALUES ('insert',?,?,?,?,?,?,NOW())")
                        ->execute([$legacyMode ? 'quotation_attach_legacy_add' : 'quotation_attach_no_review',
                                   (string)$attId, mb_substr((string)($t['original_name'] ?: ''), 0, 200, 'UTF-8'),
                                   $legacyMode
                                     ? ('管理員為 ERP 匯入補建的歷史報價單 ' . $quoteNo . ' 補上附件，直接成為正式附件（類別 id：' . $t['category_ids'] . '）')
                                     : ('報價單 ' . $quoteNo . ' 補件免重新審核，直接成為正式附件（類別 id：' . $t['category_ids'] . '）'),
                                   $uid, $name]);
                } catch (Exception $_e) {}
                $autoActive++;
                continue;
            }
            $pdo->prepare("UPDATE quotation_attachments SET status='pending', expire_at=NULL WHERE id=? AND status='temp'")->execute([$attId]);
            $apId  = eg_approval_submit($pdo, 'quotation_attach', $attId, 'manager', $uid, $name);
            $label = _quotPartLabel($t['linked_parts']);
            $evId  = eg_quot_supp_notify_request($pdo, $attId, $quoteNo, $label, $uid, $name);
            if ($evId) eg_approval_set_live_event($pdo, $apId, $evId);
            $done++;
        }
        $msgs = [];
        if ($done)       $msgs[] = "已送出 {$done} 件補件審核";
        if ($autoActive) $msgs[] = $legacyMode ? "{$autoActive} 件已加入此報價單" : "{$autoActive} 件免審核，已直接加入此報價單";
        echo json_encode(['success'=>($done + $autoActive) > 0, 'submitted'=>$done, 'auto_active'=>$autoActive, 'skipped'=>$skipped,
                          'message'=>$msgs ? implode('；', $msgs) : '沒有附件送審（請先設定類別）']);
        break;
    }

    // ── 簽核者：列出待我審核的補件附件 ──
    case 'list_pending_supplements': {
        initTables($pdo);
        $feats = _quotFeats($pdo);
        $canSign = rbac_has($feats, 'all') || rbac_has($feats, 'quotation_sign');
        if (!$canSign) { echo json_encode(['success'=>true,'items'=>[],'can_sign'=>false]); break; }
        $rows = $pdo->query("
            SELECT a.id, a.quote_no, a.original_name, a.filename, a.category_ids, a.linked_parts,
                   DATE_FORMAT(a.uploaded_at,'%Y-%m-%d %H:%i') AS uploaded_at,
                   COALESCE(u.user_cname, a.uploaded_by) AS uploader_name,
                   ql.client_name, ar.submitted_at
            FROM quotation_attachments a
            JOIN approval_record ar ON ar.module='quotation_attach' AND ar.entity_id=a.id AND ar.status='pending'
                 AND ar.id = (SELECT MAX(id) FROM approval_record WHERE module='quotation_attach' AND entity_id=a.id)
            LEFT JOIN quotation_list ql ON ql.quote_no=a.quote_no
            LEFT JOIN user u ON u.id = CAST(a.uploaded_by AS UNSIGNED)
            WHERE a.status='pending'
            ORDER BY ar.submitted_at DESC, a.id DESC
        ")->fetchAll(PDO::FETCH_ASSOC);
        // 類別名稱對照
        $catMap = [];
        foreach ($pdo->query("SELECT id, category_name FROM quotation_file_categories")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $catMap[(int)$c['id']] = $c['category_name'];
        }
        foreach ($rows as &$r) {
            $cids = array_values(array_filter(array_map('intval', explode(',', (string)$r['category_ids']))));
            $r['category_label'] = implode('、', array_map(fn($i)=>$catMap[$i] ?? ('#'.$i), $cids));
            $r['part_label']     = _quotPartLabel($r['linked_parts']);
        }
        unset($r);
        echo json_encode(['success'=>true, 'items'=>$rows, 'can_sign'=>true]);
        break;
    }

    // ── 進站提醒／待處理單據：我被駁回的補件 ＋（簽核者）待審補件 ──
    case 'supplement_alerts': {
        initTables($pdo);
        $uid = _quotUid();
        // 類別名稱對照
        $catMap = [];
        foreach ($pdo->query("SELECT id, category_name FROM quotation_file_categories")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $catMap[(int)$c['id']] = $c['category_name'];
        }
        $labelCats = function ($cids) use ($catMap) {
            $ids = array_values(array_filter(array_map('intval', explode(',', (string)$cids))));
            return implode('、', array_map(fn($i) => $catMap[$i] ?? ('#'.$i), $ids));
        };
        // 我被駁回的補件（status=trash + 有駁回原因 + 我上傳；trash 於保留天數內，逾期自動清除）
        $rj = $pdo->prepare("
            SELECT a.id, a.quote_no, a.original_name, a.filename, a.category_ids, a.linked_parts, a.trashed_reason,
                   DATE_FORMAT(a.expire_at,'%Y-%m-%d') AS expire_at, ql.client_name
            FROM quotation_attachments a
            LEFT JOIN quotation_list ql ON ql.quote_no = a.quote_no
            WHERE a.status='trash' AND a.trashed_reason IS NOT NULL AND a.trashed_reason<>''
              AND CAST(a.uploaded_by AS UNSIGNED) = ?
            ORDER BY a.id DESC");
        $rj->execute([$uid]);
        $rejected = $rj->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rejected as &$r) {
            $r['category_label'] = $labelCats($r['category_ids']);
            $r['part_label']     = _quotPartLabel($r['linked_parts']);
        }
        unset($r);
        // 待審補件（僅簽核者可見；與 list_pending_supplements 同來源）
        $pending = [];
        $feats   = _quotFeats($pdo);
        $canSign = rbac_has($feats, 'all') || rbac_has($feats, 'quotation_sign');
        if ($canSign) {
            $pending = $pdo->query("
                SELECT a.id, a.quote_no, a.original_name, a.filename, a.category_ids, a.linked_parts,
                       DATE_FORMAT(a.uploaded_at,'%Y-%m-%d %H:%i') AS uploaded_at,
                       COALESCE(u.user_cname, a.uploaded_by) AS uploader_name, ql.client_name
                FROM quotation_attachments a
                JOIN approval_record ar ON ar.module='quotation_attach' AND ar.entity_id=a.id AND ar.status='pending'
                     AND ar.id = (SELECT MAX(id) FROM approval_record WHERE module='quotation_attach' AND entity_id=a.id)
                LEFT JOIN quotation_list ql ON ql.quote_no = a.quote_no
                LEFT JOIN user u ON u.id = CAST(a.uploaded_by AS UNSIGNED)
                WHERE a.status='pending'
                ORDER BY a.id DESC")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($pending as &$r) {
                $r['category_label'] = $labelCats($r['category_ids']);
                $r['part_label']     = _quotPartLabel($r['linked_parts']);
            }
            unset($r);
        }
        echo json_encode(['success'=>true, 'rejected'=>$rejected, 'pending'=>$pending, 'can_sign'=>$canSign]);
        break;
    }

    // ── 簽核者：核准 / 駁回一件補件附件 ──
    case 'decide_supplement': {
        initTables($pdo);
        require_once __DIR__ . '/../common/quotation_supplement.php';
        $feats = _quotFeats($pdo);
        $canSign = rbac_has($feats, 'all') || rbac_has($feats, 'quotation_sign');
        if (!$canSign) { http_response_code(403); echo json_encode(['success'=>false,'message'=>'無簽核權限']); break; }
        $attId    = intval($_POST['attachment_id'] ?? 0);
        $decision = ($_POST['decision'] ?? '') === 'approve' ? 'approved' : (($_POST['decision'] ?? '') === 'reject' ? 'rejected' : '');
        $note     = trim($_POST['note'] ?? '');
        if (!$attId || $decision === '') { echo json_encode(['success'=>false,'message'=>'參數錯誤']); break; }
        if ($decision === 'rejected' && $note === '') { echo json_encode(['success'=>false,'message'=>'駁回必須填寫原因']); break; }

        $aStmt = $pdo->prepare("SELECT id, quote_no, filename, original_name, uploaded_by, status FROM quotation_attachments WHERE id=? LIMIT 1");
        $aStmt->execute([$attId]);
        $att = $aStmt->fetch(PDO::FETCH_ASSOC);
        if (!$att || $att['status'] !== 'pending') { echo json_encode(['success'=>false,'message'=>'此附件不存在或已處理']); break; }
        $latest = eg_approval_latest($pdo, 'quotation_attach', $attId, 'manager');
        if (!$latest || $latest['status'] !== 'pending') { echo json_encode(['success'=>false,'message'=>'查無待審紀錄或已處理']); break; }

        $uid   = _quotUid();
        $name  = eg_quotation_current_user_name($pdo, $uid);
        $qno   = safeQuoteNo($att['quote_no']);
        $base  = getUploadBase($pdo);
        $fileLabel = $att['original_name'] ?: $att['filename'];

        $pdo->beginTransaction();
        try {
            $res = eg_approval_decide($pdo, (int)$latest['id'], $uid, $name, $decision, $note ?: null);
            if (!$res['success']) { $pdo->rollBack(); echo json_encode(['success'=>false,'message'=>$res['message']]); break; }
            if ($decision === 'approved') {
                $pdo->prepare("UPDATE quotation_attachments SET status='active', expire_at=NULL, trashed_reason=NULL WHERE id=?")->execute([$attId]);
            } else {
                // 先進暫存檔：實體檔搬到 _att_trash，狀態 trash，設定天數後由 tick 永久刪除
                if ($base !== '') {
                    $src = quoteDir($base, $qno) . $att['filename'];
                    $realSrc = realpath($src);
                    $expBase = realpath(rtrim($base, '/\\'));
                    if ($realSrc && $expBase && strpos($realSrc, $expBase) === 0 && is_file($realSrc)) {
                        $tdir = trashDir($base, $qno);
                        if (!is_dir($tdir)) @mkdir($tdir, 0755, true);
                        @rename($realSrc, $tdir . $att['filename']);
                    }
                }
                $trashDays = getQuotAttachDays($pdo, 'trash_attach_days', 7);
                $pdo->prepare("UPDATE quotation_attachments SET status='trash', trashed_reason=?, expire_at=DATE_ADD(NOW(), INTERVAL ? DAY) WHERE id=?")
                    ->execute([$note, $trashDays, $attId]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            echo json_encode(['success'=>false,'message'=>'處理失敗：'.$e->getMessage()]); break;
        }

        // 交易外：解除其他簽核者通知（OR-gate）＋通知上傳者結果
        eg_quot_supp_close_notice($pdo, $attId, $uid);
        $uploaderUid = is_numeric($att['uploaded_by']) ? (int)$att['uploaded_by'] : 0;
        eg_quot_supp_notify_result($pdo, $attId, $att['quote_no'], $uploaderUid, $fileLabel, $name, $decision, $note ?: null);
        echo json_encode(['success'=>true, 'message'=>$decision==='approved' ? '已核准，附件已正式放入報價單' : '已駁回，附件已刪除並通知上傳者']);
        break;
    }

    default:
        echo json_encode(['success' => false, 'message' => '未知操作：' . $action]);
}

// 補件顯示用：把 linked_parts(JSON of D_Setting_Id) 轉為可讀料號標籤；NULL/空=共用附件
function _quotPartLabel(?string $lp): string {
    if ($lp === null || $lp === '') return '共用附件';
    $ids = json_decode($lp, true);
    return (is_array($ids) && $ids) ? implode('、', array_map('strval', $ids)) : '共用附件';
}
