<?php
// Order_Attachment_API.php — 訂單附件管理 API（新增訂單/OP轉訂單皆可用；簡易版，不含補件審核）
// 類別標籤共用報價單既有的 quotation_file_categories（使用者明確要求，不另建類別表）
// 儲存路徑走全站共用 attach_lib.php（設定鍵 order_attach_dir，預設 根目錄\訂單\，扁平資料夾不分子目錄）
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
require_once '../common/attach_lib.php';
require_once '../common/rbac.php';
require_once __DIR__ . '/../common/order_attach_cat_lib.php';   // 「需綁定料號」的類別判定（唯一實作）
$db  = new DBConnection();
$pdo = $db->getPDO();

$uid = (int)($_SESSION['id'] ?? 0);

// 訂單編輯權限：本頁目前仍是舊版 permission_code 機制在把關（$OT_USE_RBAC 尚未啟用，
// user_roles/role_features 對大多數使用者是空的），不能用 rbac_user_features 判斷，否則一律403。
// 沿用 NewOrder_Track222.php 寫入 session 的權限快取（_OrderChange_API.php 也是這樣沿用，見該檔 oc_perm_code）。
function _oaPermCode(int $uid): string {
    $key = 'perm_code_newordertrack_' . $uid;
    return (isset($_SESSION[$key]) && is_string($_SESSION[$key])) ? $_SESSION[$key] : '';
}
function _oaCanEdit(PDO $pdo, int $uid): bool {
    $code = _oaPermCode($uid);
    if ($code !== '') return $code === 'A' || strpos($code, 'U') !== false;
    // 沒有快取（例如尚未開過訂單頁就直接呼叫）：退回 RBAC 判斷，仍找不到就寬鬆放行避免鎖死
    try {
        $feats = rbac_user_features($pdo, $uid);
        return rbac_has($feats, 'all') || rbac_has($feats, 'ot_edit');
    } catch (Exception $e) { return true; }
}
function _oaIsAdmin(PDO $pdo, int $uid): bool {
    if (_oaPermCode($uid) === 'A') return true;
    if (in_array((int)($_SESSION['status'] ?? 0), [9, 90], true)) return true;
    try { return rbac_has(rbac_user_features($pdo, $uid), 'all'); }
    catch (Exception $e) { return true; }
}
// 刪除他人附件（ot_attach_delete，角色設定內可另外指派）：舊制沒有這麼細的字元可對應，只能靠 RBAC 角色。
// 查詢失敗一律當作沒有這項額外授權（跟 _oaIsAdmin/_oaCanEdit 故意放行避免鎖死的方向相反——這是新增的
// 破例授權，寧可查不到就不給，不能反過來變成大家都能刪別人的附件）。
function _oaHasAttachDelete(PDO $pdo, int $uid): bool {
    try { return rbac_has(rbac_user_features($pdo, $uid), 'ot_attach_delete'); }
    catch (Exception $e) { return false; }
}

// 本頁使用的附件標籤子集（避免共用類別表全部~16筆一次列出很混亂）；
// 未設定過（system_settings 沒有這筆或空字串）＝尚未客製化，顯示全部類別
function oaEnabledCatIds(PDO $pdo): ?array {
    try {
        $st = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key='order_attach_enabled_cats'");
        $st->execute();
        $v = $st->fetchColumn();
        if ($v === false || $v === null || trim((string)$v) === '') return null;
        return array_values(array_filter(array_map('intval', explode(',', $v))));
    } catch (Exception $e) { return null; }
}

// 這份附件所屬的「訂單編號」底下目前有哪些料號（挑選跳窗的候選清單／後端守門都用這一份）。
// 附件可能還在暫存批次(batch_key)階段（訂單都還沒建立），那時候料號由前端帶進來，這裡回空陣列。
function oaSiblingParts(PDO $pdo, int $attId, string $ooFallback = ''): array {
    if (oaIsTmpKey($ooFallback)) return oaTmpParts($pdo);   // 新增訂單階段（尚未存檔）
    try {
        $st = $pdo->prepare("SELECT ot.Order_oo FROM order_attachments a
                             JOIN order_track ot ON ot.Order_id = a.order_id WHERE a.id=?");
        $st->execute([$attId]);
        $oo = $st->fetchColumn();
        if (!$oo) $oo = $ooFallback;   // 編輯中尚未存檔的暫存附件：用呼叫端帶來的訂單編號
        if (!$oo) return [];
        $st2 = $pdo->prepare("SELECT DISTINCT d_id FROM order_track WHERE Order_oo=? AND d_id<>'' ORDER BY d_id");
        $st2->execute([$oo]);
        return $st2->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) { return []; }
}

// 需綁定料號的標籤、沒指定料號時：回傳「這張訂單自己的料號」當綁定值。
// 這份檔案在該訂單編號底下已有任何頁面對應（原圖頁／標籤頁）＝使用者在分給各料號，回空陣列不自動綁。
function oaAutoOwnParts(PDO $pdo, int $attId): array {
    try {
        $q = $pdo->prepare("SELECT a.filename, ot.Order_oo, ot.d_id FROM order_attachments a
                            JOIN order_track ot ON ot.Order_id=a.order_id WHERE a.id=?");
        $q->execute([$attId]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!$r || trim((string)$r['d_id']) === '') return [];
        foreach (['order_attachment_pages', 'order_attachment_tag_pages'] as $t) {
            $c = $pdo->prepare("SELECT 1 FROM $t WHERE filename=? AND order_oo=? LIMIT 1");
            $c->execute([$r['filename'], $r['Order_oo']]);
            if ($c->fetchColumn()) return [];
        }
        return [(string)$r['d_id']];
    } catch (Exception $e) { return []; }
}

// 新增訂單階段（訂單還沒存檔）的暫存附件，頁面對應先記在暫存鍵 'TMP#附件ID' 底下；
// 訂單存檔時由 _NewOrder_Track.php 的 eg_order_attach_promote_maps() 改掛成正式訂單編號。
// 沒存檔就關閉＝discard_batch／附件過期清除會一併刪掉這些對應與檔案，不留孤兒。
function oaIsTmpKey(string $oo): bool { return strncmp($oo, 'TMP#', 4) === 0; }

// 新增階段可選的料號：表單上目前填的料號＋同訂單編號（表單上填的）已存在的其他料號
function oaTmpParts(PDO $pdo): array {
    $parts = [];
    $cur = mb_substr(trim((string)($_POST['cur_part'] ?? '')), 0, 50);
    if ($cur !== '') $parts[] = $cur;
    $oo = strtoupper(trim((string)($_POST['new_oo'] ?? '')));
    if ($oo !== '') {
        try {
            $q = $pdo->prepare("SELECT DISTINCT d_id FROM order_track WHERE Order_oo=? AND d_id<>'' ORDER BY d_id");
            $q->execute([$oo]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $p) if (!in_array($p, $parts, true)) $parts[] = $p;
        } catch (Exception $e) {}
    }
    return $parts;
}

// 編輯既有訂單時，剛上傳還沒存檔的暫存附件（order_id 為空）也要能做「頁面對應」：
// 只有該附件的上傳者本人、且前端帶來的 order_id 真的存在時，才用那張訂單的訂單編號；其餘一律回空字串（維持原行為）。
function oaTempOo(PDO $pdo, int $attId, int $uid): string {
    $oid = intval($_POST['order_id'] ?? 0);
    if ($uid <= 0) return '';
    try {
        // 暫存附件的 order_id 實際寫入的是 0（見 upload_file），所以 0 與 NULL 都要認
        $st = $pdo->prepare("SELECT 1 FROM order_attachments WHERE id=? AND status='temp' AND (order_id IS NULL OR order_id=0) AND uploaded_by=?");
        $st->execute([$attId, $uid]);
        if (!$st->fetchColumn()) return '';
        if ($oid <= 0) return 'TMP#' . $attId;   // 新增訂單階段：用暫存鍵，存檔時才換成正式訂單編號
        $q = $pdo->prepare("SELECT Order_oo FROM order_track WHERE Order_id=?");
        $q->execute([$oid]);
        return (string)$q->fetchColumn();
    } catch (Exception $e) { return ''; }
}

function oaFmtSize(int $bytes): string {
    if ($bytes < 1024)      return $bytes . ' B';
    if ($bytes < 1024*1024) return round($bytes/1024, 1) . ' KB';
    return round($bytes/1024/1024, 1) . ' MB';
}

function oaInitTable(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS order_attachments (
            id             INT AUTO_INCREMENT PRIMARY KEY,
            order_id       INT NOT NULL DEFAULT 0 COMMENT '0=尚未歸屬(暫存中)',
            batch_key      VARCHAR(40)  NULL COMMENT '暫存階段識別碼：新增訂單/OP轉訂單畫面開啟時產生',
            linked_part_no VARCHAR(50)  NULL COMMENT '只對應批次裡某個料號；NULL=共用(單一料號情境自動視為該料號)',
            category_ids   VARCHAR(255) NULL COMMENT '逗號分隔，對應 quotation_file_categories.id（共用類別表）',
            filename       VARCHAR(255) NOT NULL,
            original_name  VARCHAR(255) NULL,
            file_size      VARCHAR(20)  NULL,
            uploaded_by    INT NULL,
            uploaded_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
            status         VARCHAR(16)  NOT NULL DEFAULT 'active' COMMENT 'temp/active',
            expire_at      DATETIME NULL,
            INDEX idx_order (order_id),
            INDEX idx_batch (batch_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='訂單附件（含OP轉訂單暫存批次）';
    ");
    // 一份附件可綁多個料號（2026-09-11）：單一料號仍原樣存字串，多個才存 JSON 陣列，
    // 所以欄位要放得下（原本 VARCHAR(50) 只夠一個）。可重複執行。
    try {
        $len = $pdo->query("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
                            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='order_attachments'
                              AND COLUMN_NAME='linked_part_no'")->fetchColumn();
        if ($len !== false && (int)$len < 1000) {
            $pdo->exec("ALTER TABLE order_attachments MODIFY linked_part_no VARCHAR(1000) NULL
                        COMMENT '對應料號：NULL=共用(全部)；單一料號=原樣字串；多料號=JSON陣列'");
        }
    } catch (Exception $e) {}
    // 「客戶訂單 PDF 裡各料號原圖在第幾頁」（2026-10-20）：檔案本身維持原標籤與共用行為不動，
    // 這張表只是額外記「這份檔案的第幾頁是哪個料號的原圖」。原圖一律逐料號指定、不存在共用。
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS order_attachment_pages (
            id         INT AUTO_INCREMENT PRIMARY KEY,
            filename   VARCHAR(255) NOT NULL COMMENT '實體檔名（同 order_attachments.filename）',
            order_oo   VARCHAR(50)  NOT NULL COMMENT '訂單編號',
            part_no    VARCHAR(50)  NOT NULL COMMENT '訂單料號（order_track.d_id）',
            pages      VARCHAR(255) NOT NULL COMMENT '頁碼，例 1,3-4',
            created_by INT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uk_file_part (filename, order_oo, part_no),
            INDEX idx_oo (order_oo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='訂單附件PDF：各料號原圖所在頁'");
    } catch (Exception $e) {}
    // 多頁附件勾選「原圖以外」的標籤時，同樣可逐料號指定所在頁（2026-10-21）。
    // 原圖維持舊表 order_attachment_pages 完全不動（圖面查閱／工程變更仍讀它），其他標籤另存此表。
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS order_attachment_tag_pages (
            id          INT AUTO_INCREMENT PRIMARY KEY,
            filename    VARCHAR(255) NOT NULL COMMENT '實體檔名（同 order_attachments.filename）',
            order_oo    VARCHAR(50)  NOT NULL COMMENT '訂單編號',
            category_id INT          NOT NULL COMMENT '標籤 quotation_file_categories.id（不含原圖）',
            part_no     VARCHAR(50)  NOT NULL COMMENT '訂單料號（order_track.d_id）',
            pages       VARCHAR(255) NOT NULL COMMENT '頁碼，例 1,3-4',
            created_by  INT NULL,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uk_file_cat_part (filename, order_oo, category_id, part_no),
            INDEX idx_oo (order_oo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='訂單附件PDF：各標籤、各料號所在頁（原圖除外）'");
    } catch (Exception $e) {}
}

/** 「原圖」類別 id（依名稱；找不到回 0） */
function oaOrigCatId(PDO $pdo): int {
    try { return (int)$pdo->query("SELECT id FROM quotation_file_categories WHERE category_name='原圖' AND is_active=1 ORDER BY id LIMIT 1")->fetchColumn(); }
    catch (Exception $e) { return 0; }
}

/** 頁碼字串正規化（1,3-4；去空白、排序、合併不處理）；不合法回 null */
function oaPageSpecNormalize(string $s): ?string {
    $s = preg_replace('/[\s，、]+/u', ',', trim($s));
    $s = trim($s, ',');
    if ($s === '' || !preg_match('/^\d{1,4}(-\d{1,4})?(,\d{1,4}(-\d{1,4})?)*$/', $s)) return null;
    foreach (explode(',', $s) as $seg) {
        $p = explode('-', $seg);
        if ((int)$p[0] < 1 || (isset($p[1]) && (int)$p[1] < (int)$p[0])) return null;
    }
    return $s;
}

// 懶惰清除：已到期的暫存(temp)附件（實體檔＋DB列）
function oaPurgeExpired(PDO $pdo, string $dir): void {
    try {
        $rows = $pdo->query("SELECT id, filename FROM order_attachments WHERE status='temp' AND expire_at IS NOT NULL AND expire_at < NOW()")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) { return; }
    if ($rows) {
        $del = $pdo->prepare("DELETE FROM order_attachments WHERE id=?");
        foreach ($rows as $r) {
            $fp = $dir . $r['filename'];
            if (is_file($fp)) @unlink($fp);
            try { $del->execute([$r['id']]); } catch (Exception $e) {}
        }
    }
    // 保險：暫存鍵(TMP#)底下的頁面對應，若對應的暫存附件已不存在（被刪、過期、瀏覽器直接被關掉）一律清掉
    foreach (['order_attachment_pages', 'order_attachment_tag_pages'] as $t) {
        try {
            $pdo->exec("DELETE p FROM $t p WHERE p.order_oo LIKE 'TMP#%'
                        AND NOT EXISTS (SELECT 1 FROM order_attachments a WHERE a.status='temp' AND CONCAT('TMP#', a.id) = p.order_oo)");
        } catch (Exception $e) {}
    }
}

oaInitTable($pdo);
$dir = eg_attach_dir($pdo, 'order_attach_dir', '訂單');

/**
 * 組合檔（.iam）轉檔用：同一張訂單底下其他的 Inventor 零件／子組合檔。
 * 選件規則走共用庫的唯一實作 eg_inventor_companion_map()，三支附件 API 一致。
 */
function orderInventorCompanions(PDO $pdo, string $dir, int $orderId, string $selfFs): array {
    require_once __DIR__ . '/../common/inventor_preview_lib.php';
    if ($orderId <= 0) return [];
    $st = $pdo->prepare("SELECT filename, original_name FROM order_attachments WHERE order_id=? AND status='active' ORDER BY id");
    $st->execute([$orderId]);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = ['original_name' => $r['original_name'] ?: $r['filename'], 'fs_path' => $dir . $r['filename']];
    }
    return eg_inventor_companion_map($rows, $selfFs);
}
eg_attach_ensure_dir($dir);
oaPurgeExpired($pdo, $dir);

switch ($action) {

    // ── 取得類別清單（共用報價單的 quotation_file_categories；依本頁客製化子集過濾）──
    case 'get_categories':
        try {
            $enabled = oaEnabledCatIds($pdo);
            if ($enabled !== null && !$enabled) {
                $rows = []; // 已客製化但一個都沒勾（極少見）：不擋，顯示空清單即可
            } else {
                $sql = "SELECT id, category_name, sort_order FROM quotation_file_categories WHERE is_active=1";
                $par = [];
                if ($enabled !== null) {
                    $ph = implode(',', array_fill(0, count($enabled), '?'));
                    $sql .= " AND id IN ($ph)";
                    $par = $enabled;
                }
                $sql .= " ORDER BY sort_order, id";
                $stmt = $pdo->prepare($sql);
                $stmt->execute($par);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (Exception $e) { $rows = []; }
        // 標記「需綁定料號」的類別（本頁自己的設定；未設定過時沿用報價單 required_attach_cats）：
        // 這些類別在批次真的有多種料號時不可設為共用，前端用來顯示 * 提示與擋料號選擇未填的送出
        $reqIds = eg_oa_require_part_cat_ids($pdo);
        foreach ($rows as &$r) { $r['required'] = in_array((int)$r['id'], $reqIds, true); }
        unset($r);
        echo json_encode(['success' => true, 'categories' => $rows]);
        break;

    // ── 本頁使用的附件標籤設定：取得全部類別＋目前已啟用的子集＋「需綁定料號」的子集（設定跳窗用）──
    case 'get_categories_setting': {
        try {
            $all = $pdo->query("SELECT id, category_name, sort_order FROM quotation_file_categories WHERE is_active=1 ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) { $all = []; }
        $enabled = oaEnabledCatIds($pdo);
        // 需綁定料號：回傳「目前實際生效」的清單（未客製化時＝報價單那份），前端就照這份打勾，
        // 所以管理員即使只是來改別的東西、順手按了儲存，寫回去的也是同一組值＝行為不會被動改變。
        $reqOwn = eg_oa_require_part_setting($pdo);
        echo json_encode([
            'success'                 => true,
            'categories'              => $all,
            'enabled_ids'             => $enabled,
            'customized'              => $enabled !== null,
            'require_part_ids'        => eg_oa_require_part_cat_ids($pdo),
            'require_part_customized' => $reqOwn !== null,
        ]);
        break;
    }
    // ── 儲存本頁使用的附件標籤子集＋「需綁定料號」子集（僅管理員）──
    case 'save_categories_setting': {
        if (!_oaIsAdmin($pdo, $uid)) { http_response_code(403); echo json_encode(['success'=>false,'message'=>'僅管理員可設定']); break; }
        $ids = array_values(array_filter(array_map('intval', explode(',', trim($_POST['category_ids'] ?? '')))));
        $val = implode(',', $ids); // 允許存空字串＝客製化但目前一個都沒勾
        $uname = $_SESSION['user_cname'] ?? ($_SESSION['userName'] ?? 'system');
        $save = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value, updated_by_id, updated_by, updated_at)
                       VALUES (?, ?, ?, ?, NOW())
                       ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),
                          updated_by_id=VALUES(updated_by_id), updated_by=VALUES(updated_by), updated_at=NOW()");
        $save->execute(['order_attach_enabled_cats', $val, ($uid ?: null), $uname]);
        // 需綁定料號：舊版前端不會送這個欄位，沒送就完全不動這一列（維持沿用報價單那份），
        // 不可以把「沒送」當成「一個都不勾」——那會在舊分頁按一次儲存就把設定整個清掉。
        if (array_key_exists('require_part_cat_ids', $_POST)) {
            $rIds = array_values(array_filter(array_map('intval', explode(',', trim((string)$_POST['require_part_cat_ids'])))));
            $save->execute(['order_attach_require_part_cats', implode(',', $rIds), ($uid ?: null), $uname]);
        }
        echo json_encode(['success' => true, 'message' => '已儲存']);
        break;
    }

    // ── 上傳檔案 ─────────────────────────────────────────────
    case 'upload_file': {
        if (!_oaCanEdit($pdo, $uid)) { http_response_code(403); echo json_encode(['success'=>false,'message'=>'無訂單編輯權限']); break; }
        $orderId  = intval($_POST['order_id'] ?? 0);
        $batchKey = trim($_POST['batch_key'] ?? '');
        $linkPart = eg_oa_parts_encode(eg_oa_parts_from_post($_POST));   // 可複選料號（空＝共用）
        // 附件標籤鐵則（CLAUDE.md 鐵律8）：允許先批次上傳再逐一點開設定標籤，但存檔/建單前
        // 一律要補齊（見 _NewOrder_Track222.php 的 or_new/or_update/create_orders_from_quotes 檢查）
        $catIds = array_values(array_filter(array_map('intval', explode(',', trim($_POST['category_ids'] ?? '')))));
        $catStr = $catIds ? implode(',', $catIds) : null;
        if ($orderId <= 0 && $batchKey === '') { echo json_encode(['success'=>false,'message'=>'缺少訂單ID或暫存批次碼']); break; }
        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            echo json_encode(['success'=>false,'message'=>'上傳失敗（檔案錯誤）']); break;
        }
        $orig = basename($_FILES['file']['name']);
        $ext  = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        $blocked = ['php','php3','php4','php5','phtml','phar','exe','bat','sh','cmd','asp','aspx','jsp','py','rb','htaccess'];
        if ($ext === '' || in_array($ext, $blocked, true)) { echo json_encode(['success'=>false,'message'=>'不允許此檔案類型']); break; }
        $fname = date('Ymd_His_') . bin2hex(random_bytes(4)) . '.' . $ext;
        if (!move_uploaded_file($_FILES['file']['tmp_name'], $dir . $fname)) { echo json_encode(['success'=>false,'message'=>'檔案寫入失敗']); break; }
        $sizeStr = oaFmtSize((int)$_FILES['file']['size']);
        // 下載權限初始分類（唯一實作 attach_download_perm_lib）：見 Part_Attachment_API.php
        // upload 同一處註解，規則完全一致。
        require_once __DIR__ . '/../common/attach_download_perm_lib.php';
        $upDlCust = eg_adp_initial_is_customer($pdo, $catStr);
        if ($orderId > 0) {
            $pdo->prepare("INSERT INTO order_attachments (order_id, linked_part_no, category_ids, filename, original_name, file_size, uploaded_by, status, dl_is_customer)
                           VALUES (?,?,?,?,?,?,?,'active',?)")
                ->execute([$orderId, $linkPart, $catStr, $fname, $orig, $sizeStr, $uid, $upDlCust]);
            // 上傳當下就勾了「需綁定料號」標籤（如原圖）又沒指定料號：自動綁本料號
            if ($linkPart === null && $catStr !== null && eg_oa_cats_need_part($catStr, eg_oa_require_part_cat_ids($pdo))) {
                $newId = (int)$pdo->lastInsertId();
                $own = oaAutoOwnParts($pdo, $newId);
                if ($own) $pdo->prepare("UPDATE order_attachments SET linked_part_no=? WHERE id=?")->execute([eg_oa_parts_encode($own), $newId]);
            }
        } else {
            $pdo->prepare("INSERT INTO order_attachments (order_id, batch_key, linked_part_no, category_ids, filename, original_name, file_size, uploaded_by, status, expire_at, dl_is_customer)
                           VALUES (0,?,?,?,?,?,?,?,'temp', DATE_ADD(NOW(), INTERVAL 3 DAY),?)")
                ->execute([$batchKey, $linkPart, $catStr, $fname, $orig, $sizeStr, $uid, $upDlCust]);
        }
        if ($ext === 'dwg') {
            require_once __DIR__ . '/../common/dwg_preview_lib.php';
            eg_dwg_preview_trigger_async($pdo, $dir . $fname);
        } elseif ($ext === 'ipt' || $ext === 'x_t' || $ext === 'iam') {
            require_once __DIR__ . '/../common/inventor_preview_lib.php';
            // 組合檔（.iam）要連同「同一張訂單底下的零件檔」一起傳給轉檔，否則 Inventor
            // 找不到元件會安靜地輸出一個零幾何的空 STEP（見 inventor_preview_lib 說明）
            $comp = ($ext === 'iam') ? orderInventorCompanions($pdo, $dir, $orderId, $dir . $fname) : [];
            eg_inventor_preview_trigger_async($pdo, $dir . $fname, $comp, $orig);
        }
        echo json_encode(['success' => true, 'id' => (int)$pdo->lastInsertId()]);
        break;
    }

    // ── 列出附件（依 order_id 或 batch_key，兩者可同時給）──────
    // 編輯既有訂單時：既有正式附件(order_id)＋這次編輯中新上傳、尚未按更新前的暫存附件(batch_key)要合併顯示，
    // 上傳一律先進暫存，按「確認更新/新增」才轉正歸屬到這張訂單；不存檔就關閉視窗＝暫存到期自動清除（見鐵律5）。
    case 'list_files': {
        $orderId  = intval($_POST['order_id'] ?? $_GET['order_id'] ?? 0);
        $batchKey = trim($_POST['batch_key'] ?? $_GET['batch_key'] ?? '');
        if ($orderId <= 0 && $batchKey === '') { echo json_encode(['success'=>true,'files'=>[]]); break; }
        $rows = [];
        if ($orderId > 0) {
            $stmt = $pdo->prepare("SELECT a.id, a.filename, a.original_name, a.file_size, a.category_ids, a.linked_part_no, a.status, a.uploaded_by,
                                          COALESCE(u.user_cname,'') AS uploader_name,
                                          DATE_FORMAT(a.uploaded_at,'%Y-%m-%d %H:%i') AS uploaded_at
                                   FROM order_attachments a
                                   LEFT JOIN user u ON u.id = a.uploaded_by
                                   WHERE a.order_id=? AND a.status='active' ORDER BY a.id");
            $stmt->execute([$orderId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        if ($batchKey !== '') {
            $stmt2 = $pdo->prepare("SELECT a.id, a.filename, a.original_name, a.file_size, a.category_ids, a.linked_part_no, a.status, a.uploaded_by,
                                           COALESCE(u.user_cname,'') AS uploader_name,
                                           DATE_FORMAT(a.uploaded_at,'%Y-%m-%d %H:%i') AS uploaded_at
                                    FROM order_attachments a
                                    LEFT JOIN user u ON u.id = a.uploaded_by
                                    WHERE a.batch_key=? AND a.status='temp' ORDER BY a.id");
            $stmt2->execute([$batchKey]);
            $rows = array_merge($rows, $stmt2->fetchAll(PDO::FETCH_ASSOC));
        }
        $catMap = [];
        try {
            foreach ($pdo->query("SELECT id, category_name FROM quotation_file_categories")->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $catMap[(int)$c['id']] = $c['category_name'];
            }
        } catch (Exception $e) {}
        // 自動連動標示（使用者明確要求，2026-08-12）：同一實體檔名(filename)在 status='active' 底下出現超過
        // 一筆＝這份附件被自動同步掛到多張訂單（OP轉訂單批次共用／同訂單編號跨料號自動連動），前端要標示出來，
        // 且刪除時（delete_file）會連動整批一起刪，不能讓使用者誤以為只刪了自己看到的這一份。
        $sharedSet = [];
        $activeFilenames = array_values(array_unique(array_column(array_filter($rows, fn($r) => $r['status'] === 'active'), 'filename')));
        if ($activeFilenames) {
            $ph = implode(',', array_fill(0, count($activeFilenames), '?'));
            $sq = $pdo->prepare("SELECT filename FROM order_attachments WHERE status='active' AND filename IN ($ph) GROUP BY filename HAVING COUNT(*) > 1");
            $sq->execute($activeFilenames);
            $sharedSet = array_flip($sq->fetchAll(PDO::FETCH_COLUMN));
        }
        // 客戶訂單 PDF 的「各料號原圖頁」對照（只取這張訂單的訂單編號底下）
        $pageMapByFile = [];
        $tagPagesByFile = []; // 原圖以外標籤的頁碼：filename → category_id → part_no → pages
        if ($orderId > 0 && $activeFilenames) {
            try {
                $ooq = $pdo->prepare("SELECT Order_oo FROM order_track WHERE Order_id=?");
                $ooq->execute([$orderId]);
                $curOo = (string)$ooq->fetchColumn();
                if ($curOo !== '') {
                    $phF = implode(',', array_fill(0, count($activeFilenames), '?'));
                    $pmq = $pdo->prepare("SELECT filename, part_no, pages FROM order_attachment_pages WHERE order_oo=? AND filename IN ($phF)");
                    $pmq->execute(array_merge([$curOo], $activeFilenames));
                    foreach ($pmq->fetchAll(PDO::FETCH_ASSOC) as $pm) { $pageMapByFile[$pm['filename']][$pm['part_no']] = $pm['pages']; }
                    $tpq = $pdo->prepare("SELECT filename, category_id, part_no, pages FROM order_attachment_tag_pages WHERE order_oo=? AND filename IN ($phF)");
                    $tpq->execute(array_merge([$curOo], $activeFilenames));
                    foreach ($tpq->fetchAll(PDO::FETCH_ASSOC) as $tp) { $tagPagesByFile[$tp['filename']][$tp['category_id']][$tp['part_no']] = $tp['pages']; }
                }
            } catch (Exception $e) {}
        }
        // 新增訂單階段的暫存附件：頁面對應記在暫存鍵 TMP#附件ID 底下，同樣要顯示摘要
        $tmpOrigById = []; $tmpTagById = [];
        $tmpIds = array_column(array_filter($rows, fn($r) => $r['status'] === 'temp'), 'id');
        if ($tmpIds) {
            try {
                $tk = array_map(fn($i) => 'TMP#' . (int)$i, $tmpIds);
                $phT = implode(',', array_fill(0, count($tk), '?'));
                $q1 = $pdo->prepare("SELECT order_oo, part_no, pages FROM order_attachment_pages WHERE order_oo IN ($phT)");
                $q1->execute($tk);
                foreach ($q1->fetchAll(PDO::FETCH_ASSOC) as $m) { $tmpOrigById[(int)substr($m['order_oo'], 4)][$m['part_no']] = $m['pages']; }
                $q2 = $pdo->prepare("SELECT order_oo, category_id, part_no, pages FROM order_attachment_tag_pages WHERE order_oo IN ($phT)");
                $q2->execute($tk);
                foreach ($q2->fetchAll(PDO::FETCH_ASSOC) as $m) { $tmpTagById[(int)substr($m['order_oo'], 4)][$m['category_id']][$m['part_no']] = $m['pages']; }
            } catch (Exception $e) {}
        }
        foreach ($rows as &$r) {
            $r['origin_pages'] = $pageMapByFile[$r['filename']] ?? new stdClass();
            $r['tag_pages'] = $tagPagesByFile[$r['filename']] ?? new stdClass();
            if ($r['status'] === 'temp') {
                if (!empty($tmpOrigById[(int)$r['id']])) $r['origin_pages'] = $tmpOrigById[(int)$r['id']];
                if (!empty($tmpTagById[(int)$r['id']]))  $r['tag_pages']    = $tmpTagById[(int)$r['id']];
            }
            $ids = array_values(array_filter(array_map('intval', explode(',', (string)$r['category_ids']))));
            $r['category_name'] = implode('、', array_map(fn($i) => $catMap[$i] ?? ('#'.$i), $ids));
            $r['is_shared'] = isset($sharedSet[$r['filename']]);
            // 多料號綁定：前端一律讀這個陣列，不要自己去 parse linked_part_no（單一料號存純字串、
            // 多料號存 JSON，解析規則只有 order_attach_cat_lib.php 那一份）
            $r['linked_parts'] = eg_oa_parts_decode($r['linked_part_no']);
        }
        unset($r);
        // 刪除按鈕顯示用：只有上傳者本人／管理員／被指派 ot_attach_delete 角色功能才看得到刪除鈕（後端 delete_file 同規則再擋一次）
        $canDeleteOthers = _oaIsAdmin($pdo, $uid) || _oaHasAttachDelete($pdo, $uid);
        echo json_encode(['success' => true, 'files' => $rows, 'current_uid' => $uid, 'can_delete_others' => $canDeleteOthers]);
        break;
    }

    // ── 更新附件的類別與料號連結 ──────────────────────────────
    case 'update_attachment': {
        if (!_oaCanEdit($pdo, $uid)) { http_response_code(403); echo json_encode(['success'=>false,'message'=>'無訂單編輯權限']); break; }
        $attId    = intval($_POST['attachment_id'] ?? 0);
        $rawCats  = trim($_POST['category_ids'] ?? '');
        $catIds   = array_values(array_filter(array_map('intval', explode(',', $rawCats))));
        $parts    = eg_oa_parts_from_post($_POST);
        if (!$attId) { echo json_encode(['success'=>false,'message'=>'缺少 attachment_id']); break; }
        if (!$catIds) { echo json_encode(['success'=>false,'message'=>'請至少保留一個附件類別標籤']); break; }
        // 「需綁定料號」的標籤不可以設成共用（鐵律8：前端擋一次、後端同規則再擋一次）。
        // 只在這張附件真的隸屬多料號情境時才擋；單一料號沒有歧義（見 oaSiblingParts）。
        $reqIds = eg_oa_require_part_cat_ids($pdo);
        if (!$parts && eg_oa_cats_need_part(implode(',', $catIds), $reqIds)) {
            $sib = oaSiblingParts($pdo, $attId);
            // 已掛在某張訂單上的附件，沒指定料號時一律視為「這張訂單自己的料號」（不連動到同訂單編號的其他料號，
            // 見 _NewOrder_Track.php 同步規則⑵），所以不再擋；要分給別的料號再用「頁面對應」或「對應料號」鈕。
            // 還在暫存批次（order_id=0，OP轉訂單多料號）的附件沒有「自己的料號」可認，維持原本一定要指定。
            $own = $pdo->prepare("SELECT order_id FROM order_attachments WHERE id=?");
            $own->execute([$attId]);
            $hasOwnOrder = ((int)$own->fetchColumn() > 0);
            if (count($sib) > 1 && !$hasOwnOrder) {
                echo json_encode(['success'=>false,'message'=>'這個標籤已設定為「需綁定料號」，必須指定對應料號，不可設為共用（全部）。']);
                break;
            }
            // 真的把「本料號」寫進附件（圖面查閱等依 linked_part_no 歸戶）；有做頁面對應者不動（那是逐頁分給各料號）
            if ($hasOwnOrder) {
                $parts = oaAutoOwnParts($pdo, $attId);
            }
        }
        $catStr = implode(',', $catIds);
        // 下載權限分類鎖定（唯一實作 attach_download_perm_lib）：見 Part_Attachment_API.php
        // update_meta 同一處註解，規則完全一致。
        require_once __DIR__ . '/../common/attach_download_perm_lib.php';
        $qCur = $pdo->prepare("SELECT dl_is_customer FROM order_attachments WHERE id=?");
        $qCur->execute([$attId]);
        $curDlCust = $qCur->fetchColumn();
        $curDlCust = ($curDlCust === false || $curDlCust === null) ? null : (int)$curDlCust;
        $lockChk = eg_adp_check_classification_lock($pdo, $uid, $curDlCust, $catStr);
        if (!$lockChk['ok']) { echo json_encode(['success'=>false,'message'=>$lockChk['msg'],'dl_locked'=>true]); break; }
        $pdo->prepare("UPDATE order_attachments SET category_ids=?, linked_part_no=?, dl_is_customer=? WHERE id=?")
            ->execute([$catStr, eg_oa_parts_encode($parts), $lockChk['new_is_customer'], $attId]);
        // 取消勾選「原圖」＝取消這份 PDF 已指定的各料號原圖頁
        $origId = oaOrigCatId($pdo);
        if ($origId > 0 && !in_array($origId, $catIds, true)) {
            $pdo->prepare("DELETE p FROM order_attachment_pages p
                           JOIN order_attachments a ON a.filename=p.filename
                           JOIN order_track ot ON ot.Order_id=a.order_id AND ot.Order_oo=p.order_oo
                           WHERE a.id=?")->execute([$attId]);
        }
        // 取消勾選的其他標籤：一併清掉該標籤已指定的頁碼
        try {
            $tq = $pdo->prepare("SELECT a.filename, ot.Order_oo FROM order_attachments a JOIN order_track ot ON ot.Order_id=a.order_id WHERE a.id=?");
            $tq->execute([$attId]);
            if ($tr = $tq->fetch(PDO::FETCH_ASSOC)) {
                $keep = $catIds ? implode(',', array_map('intval', $catIds)) : '0';
                $pdo->prepare("DELETE FROM order_attachment_tag_pages WHERE filename=? AND order_oo=? AND category_id NOT IN ($keep)")
                    ->execute([$tr['filename'], $tr['Order_oo']]);
            }
        } catch (Exception $e) {}
        echo json_encode(['success' => true]);
        break;
    }

    // ── 這份附件目前對應哪些料號＋同一訂單編號底下有哪些料號可選（料號挑選跳窗用）──
    case 'part_options': {
        $attId = intval($_POST['attachment_id'] ?? 0);
        if (!$attId) { echo json_encode(['success'=>false,'message'=>'缺少 attachment_id']); break; }
        $st = $pdo->prepare("SELECT a.linked_part_no, a.category_ids, a.filename, a.original_name, a.order_id,
                                    COALESCE(ot.Order_oo,'') AS order_oo
                             FROM order_attachments a
                             LEFT JOIN order_track ot ON ot.Order_id = a.order_id WHERE a.id=?");
        $st->execute([$attId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { echo json_encode(['success'=>false,'message'=>'找不到附件']); break; }
        $reqIds = eg_oa_require_part_cat_ids($pdo);
        // 同一訂單編號底下每個料號目前有沒有掛這份檔案（畫面要標出「目前已連動」）
        $have = [];
        if ($row['order_oo'] !== '') {
            $hq = $pdo->prepare("SELECT DISTINCT ot.d_id FROM order_attachments a2
                                 JOIN order_track ot ON ot.Order_id = a2.order_id
                                 WHERE a2.status='active' AND a2.filename=? AND ot.Order_oo=?");
            $hq->execute([$row['filename'], $row['order_oo']]);
            $have = $hq->fetchAll(PDO::FETCH_COLUMN);
        }
        echo json_encode([
            'success'       => true,
            'order_oo'      => $row['order_oo'],
            'display_name'  => $row['original_name'] ?: $row['filename'],
            'all_parts'     => oaSiblingParts($pdo, $attId),
            'linked_parts'  => eg_oa_parts_decode($row['linked_part_no']),
            'attached_parts'=> $have,
            'need_part'     => eg_oa_cats_need_part($row['category_ids'], $reqIds),
        ]);
        break;
    }

    // ── 套用料號綁定：依選定的料號，增刪這份檔案在「同一訂單編號」底下各張訂單的掛載 ──
    // 使用者明確要求的規則（2026-09-11）：有選定綁定料號的附件，就只跟被綁定的料號一起連動，其他不連動。
    // 所以這裡是「以選定清單為準」＝沒選到的料號要把掛載拿掉、選到卻還沒掛的要補上。
    // **實體檔案永遠不刪**（那是 delete_file 的事），這裡只動「哪張訂單看得到」。
    case 'apply_parts': {
        if (!_oaCanEdit($pdo, $uid)) { http_response_code(403); echo json_encode(['success'=>false,'message'=>'無訂單編輯權限']); break; }
        $attId = intval($_POST['attachment_id'] ?? 0);
        $parts = eg_oa_parts_from_post($_POST);
        if (!$attId) { echo json_encode(['success'=>false,'message'=>'缺少 attachment_id']); break; }
        $st = $pdo->prepare("SELECT a.*, COALESCE(ot.Order_oo,'') AS order_oo FROM order_attachments a
                             LEFT JOIN order_track ot ON ot.Order_id = a.order_id WHERE a.id=?");
        $st->execute([$attId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { echo json_encode(['success'=>false,'message'=>'找不到附件']); break; }
        $oo = $row['order_oo'];
        if ($oo === '') {  // 還在暫存批次階段：沒有訂單可增刪，只記綁定值，建單時才分派
            $pdo->prepare("UPDATE order_attachments SET linked_part_no=? WHERE id=?")
                ->execute([eg_oa_parts_encode($parts), $attId]);
            echo json_encode(['success'=>true,'added'=>0,'removed'=>0,'message'=>'已記錄對應料號']);
            break;
        }
        $reqIds = eg_oa_require_part_cat_ids($pdo);
        $allParts = oaSiblingParts($pdo, $attId);
        if (!$parts && count($allParts) > 1 && eg_oa_cats_need_part($row['category_ids'], $reqIds)) {
            echo json_encode(['success'=>false,'message'=>'這個標籤已設定為「需綁定料號」，必須至少指定一個料號。']);
            break;
        }
        // 送進來的料號一定要真的在這個訂單編號底下（不可以直打 API 把附件掛到別張訂單去）
        foreach ($parts as $p) {
            if (!in_array($p, $allParts, true)) {
                echo json_encode(['success'=>false,'message'=>'料號 ' . $p . ' 不在訂單編號 ' . $oo . ' 底下，無法綁定']);
                break 2;
            }
        }
        $keep = $parts ?: $allParts;   // 沒選＝共用（全部）：該訂單編號底下每個料號都要看得到

        $oq = $pdo->prepare("SELECT Order_id, d_id FROM order_track WHERE Order_oo=?");
        $oq->execute([$oo]);
        $orders = $oq->fetchAll(PDO::FETCH_ASSOC);
        $cq = $pdo->prepare("SELECT a.id, a.order_id, ot.d_id FROM order_attachments a
                             JOIN order_track ot ON ot.Order_id = a.order_id
                             WHERE a.status='active' AND a.filename=? AND ot.Order_oo=?");
        $cq->execute([$row['filename'], $oo]);
        $cur = $cq->fetchAll(PDO::FETCH_ASSOC);

        $encoded = eg_oa_parts_encode($parts);
        $added = 0; $removed = 0;
        $pdo->beginTransaction();
        try {
            // 1) 拿掉不該看到的（只刪掛載列，實體檔與其他料號的掛載都留著）
            $del = $pdo->prepare("DELETE FROM order_attachments WHERE id=?");
            $haveOrder = [];
            foreach ($cur as $c) {
                if (!in_array($c['d_id'], $keep, true)) { $del->execute([$c['id']]); $removed++; continue; }
                $haveOrder[(int)$c['order_id']] = (int)$c['id'];
            }
            // 2) 補上還沒掛的
            $ins = $pdo->prepare("INSERT INTO order_attachments (order_id, linked_part_no, category_ids, filename, original_name, file_size, uploaded_by, uploaded_at, status)
                                  VALUES (?,?,?,?,?,?,?,?,'active')");
            foreach ($orders as $o) {
                if (!in_array($o['d_id'], $keep, true)) continue;
                if (isset($haveOrder[(int)$o['Order_id']])) continue;
                $ins->execute([(int)$o['Order_id'], $encoded, $row['category_ids'], $row['filename'],
                               $row['original_name'], $row['file_size'], $row['uploaded_by'], $row['uploaded_at']]);
                $added++;
            }
            // 3) 綁定值寫回這份檔案在這個訂單編號底下的每一列（判定連動時要看得到）
            $pdo->prepare("UPDATE order_attachments a JOIN order_track ot ON ot.Order_id=a.order_id
                           SET a.linked_part_no=? WHERE a.status='active' AND a.filename=? AND ot.Order_oo=?")
                ->execute([$encoded, $row['filename'], $oo]);
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            echo json_encode(['success'=>false,'message'=>'套用失敗：' . $e->getMessage()]);
            break;
        }
        echo json_encode(['success'=>true,'added'=>$added,'removed'=>$removed,
                          'message'=>'已套用：新增 ' . $added . ' 個料號、移除 ' . $removed . ' 個料號']);
        break;
    }

    // ── 客戶訂單 PDF：各料號原圖在第幾頁（讀）──
    case 'page_map_get': {
        $attId = intval($_POST['attachment_id'] ?? 0);
        $st = $pdo->prepare("SELECT a.filename, a.original_name, COALESCE(ot.Order_oo,'') AS order_oo
                             FROM order_attachments a LEFT JOIN order_track ot ON ot.Order_id=a.order_id WHERE a.id=?");
        $st->execute([$attId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row && $row['order_oo'] === '') $row['order_oo'] = oaTempOo($pdo, $attId, (int)$uid);
        if (!$row || $row['order_oo'] === '') { echo json_encode(['success'=>false,'message'=>'找不到附件，或這份附件還沒歸屬到訂單（請先存檔）']); break; }
        $mq = $pdo->prepare("SELECT part_no, pages FROM order_attachment_pages WHERE filename=? AND order_oo=?");
        $mq->execute([$row['filename'], $row['order_oo']]);
        echo json_encode(['success'=>true, 'order_oo'=>$row['order_oo'],
            'display_name'=>$row['original_name'] ?: $row['filename'],
            'all_parts'=>oaSiblingParts($pdo, $attId, $row['order_oo']),
            'map'=>$mq->fetchAll(PDO::FETCH_KEY_PAIR)], JSON_UNESCAPED_UNICODE);
        break;
    }

    // ── 客戶訂單 PDF：各料號原圖在第幾頁（寫；以送來的整份對照為準，沒列到的料號＝清除）──
    case 'page_map_save': {
        if (!_oaCanEdit($pdo, $uid)) { http_response_code(403); echo json_encode(['success'=>false,'message'=>'無訂單編輯權限']); break; }
        $attId = intval($_POST['attachment_id'] ?? 0);
        $in = json_decode((string)($_POST['map'] ?? ''), true);
        if (!is_array($in)) { echo json_encode(['success'=>false,'message'=>'資料格式錯誤']); break; }
        $st = $pdo->prepare("SELECT a.filename, COALESCE(ot.Order_oo,'') AS order_oo
                             FROM order_attachments a LEFT JOIN order_track ot ON ot.Order_id=a.order_id WHERE a.id=?");
        $st->execute([$attId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row && $row['order_oo'] === '') $row['order_oo'] = oaTempOo($pdo, $attId, (int)$uid);
        if (!$row || $row['order_oo'] === '') { echo json_encode(['success'=>false,'message'=>'找不到附件']); break; }
        $all = oaSiblingParts($pdo, $attId, $row['order_oo']);
        $clean = [];
        foreach ($in as $part => $spec) {
            $part = (string)$part;
            if (trim((string)$spec) === '') continue;
            if (!in_array($part, $all, true)) { echo json_encode(['success'=>false,'message'=>'料號 ' . $part . ' 不在訂單編號 ' . $row['order_oo'] . ' 底下']); break 2; }
            $n = oaPageSpecNormalize((string)$spec);
            if ($n === null) { echo json_encode(['success'=>false,'message'=>'料號 ' . $part . ' 的頁碼格式不正確（例：1,3-4）']); break 2; }
            $clean[$part] = $n;
        }
        $pdo->beginTransaction();
        try {
            $pdo->prepare("DELETE FROM order_attachment_pages WHERE filename=? AND order_oo=?")->execute([$row['filename'], $row['order_oo']]);
            $ins = $pdo->prepare("INSERT INTO order_attachment_pages (filename, order_oo, part_no, pages, created_by) VALUES (?,?,?,?,?)");
            foreach ($clean as $p => $n) $ins->execute([$row['filename'], $row['order_oo'], $p, $n, ($uid ?: null)]);
            // 有指定原圖頁＝這份檔案要帶「原圖」標籤（這張訂單編號底下每一列都補上，已有的不動）
            $origId = oaOrigCatId($pdo);
            if ($clean && $origId > 0) {
                $rq = $pdo->prepare("SELECT a.id, a.category_ids FROM order_attachments a
                                     JOIN order_track ot ON ot.Order_id=a.order_id
                                     WHERE a.status='active' AND a.filename=? AND ot.Order_oo=?");
                $rq->execute([$row['filename'], $row['order_oo']]);
                $upc = $pdo->prepare("UPDATE order_attachments SET category_ids=? WHERE id=?");
                foreach ($rq->fetchAll(PDO::FETCH_ASSOC) as $ar) {
                    $ids = array_values(array_filter(array_map('intval', explode(',', (string)$ar['category_ids']))));
                    if (!in_array($origId, $ids, true)) { $ids[] = $origId; $upc->execute([implode(',', $ids), $ar['id']]); }
                }
            }
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            echo json_encode(['success'=>false,'message'=>'儲存失敗：' . $e->getMessage()]);
            break;
        }
        echo json_encode(['success'=>true, 'message'=>'已儲存 ' . count($clean) . ' 個料號的原圖頁碼']);
        break;
    }

    // ── 多頁附件：原圖以外的標籤，各料號所在頁（讀）──
    case 'tag_page_map_get': {
        $attId = intval($_POST['attachment_id'] ?? 0);
        $st = $pdo->prepare("SELECT a.filename, COALESCE(ot.Order_oo,'') AS order_oo FROM order_attachments a LEFT JOIN order_track ot ON ot.Order_id=a.order_id WHERE a.id=?");
        $st->execute([$attId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row && $row['order_oo'] === '') $row['order_oo'] = oaTempOo($pdo, $attId, (int)$uid);
        if (!$row || $row['order_oo'] === '') { echo json_encode(['success'=>false,'message'=>'找不到附件，或這份附件還沒歸屬到訂單（請先存檔）']); break; }
        $maps = [];
        $mq = $pdo->prepare("SELECT category_id, part_no, pages FROM order_attachment_tag_pages WHERE filename=? AND order_oo=?");
        $mq->execute([$row['filename'], $row['order_oo']]);
        foreach ($mq->fetchAll(PDO::FETCH_ASSOC) as $m) { $maps[$m['category_id']][$m['part_no']] = $m['pages']; }
        echo json_encode(['success'=>true, 'maps'=>$maps ?: new stdClass(), 'orig_id'=>oaOrigCatId($pdo)], JSON_UNESCAPED_UNICODE);
        break;
    }

    // ── 多頁附件：原圖以外的標籤，各料號所在頁（寫；送來的每個標籤各自以整份為準）──
    case 'tag_page_map_save': {
        if (!_oaCanEdit($pdo, $uid)) { http_response_code(403); echo json_encode(['success'=>false,'message'=>'無訂單編輯權限']); break; }
        $attId = intval($_POST['attachment_id'] ?? 0);
        $in = json_decode((string)($_POST['maps'] ?? ''), true);
        if (!is_array($in)) { echo json_encode(['success'=>false,'message'=>'資料格式錯誤']); break; }
        $st = $pdo->prepare("SELECT a.filename, a.category_ids, COALESCE(ot.Order_oo,'') AS order_oo FROM order_attachments a LEFT JOIN order_track ot ON ot.Order_id=a.order_id WHERE a.id=?");
        $st->execute([$attId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row && $row['order_oo'] === '') $row['order_oo'] = oaTempOo($pdo, $attId, (int)$uid);
        if (!$row || $row['order_oo'] === '') { echo json_encode(['success'=>false,'message'=>'找不到附件']); break; }
        $has = array_map('intval', explode(',', (string)$row['category_ids']));
        $origId = oaOrigCatId($pdo);
        $all = oaSiblingParts($pdo, $attId, $row['order_oo']);
        $clean = [];
        foreach ($in as $cid => $pm) {
            $cid = (int)$cid;
            if ($cid <= 0 || $cid === $origId || !in_array($cid, $has, true) || !is_array($pm)) { echo json_encode(['success'=>false,'message'=>'標籤不正確或這份附件沒有勾選該標籤']); break 2; }
            $clean[$cid] = [];
            foreach ($pm as $part => $spec) {
                $part = (string)$part;
                if (trim((string)$spec) === '') continue;
                if (!in_array($part, $all, true)) { echo json_encode(['success'=>false,'message'=>'料號 ' . $part . ' 不在訂單編號 ' . $row['order_oo'] . ' 底下']); break 3; }
                $n = oaPageSpecNormalize((string)$spec);
                if ($n === null) { echo json_encode(['success'=>false,'message'=>'料號 ' . $part . ' 的頁碼格式不正確（例：1,3-4）']); break 3; }
                $clean[$cid][$part] = $n;
            }
        }
        $pdo->beginTransaction();
        try {
            $del = $pdo->prepare("DELETE FROM order_attachment_tag_pages WHERE filename=? AND order_oo=? AND category_id=?");
            $ins = $pdo->prepare("INSERT INTO order_attachment_tag_pages (filename, order_oo, category_id, part_no, pages, created_by) VALUES (?,?,?,?,?,?)");
            $cnt = 0;
            foreach ($clean as $cid => $pm) {
                $del->execute([$row['filename'], $row['order_oo'], $cid]);
                foreach ($pm as $p => $n) { $ins->execute([$row['filename'], $row['order_oo'], $cid, $p, $n, ($uid ?: null)]); $cnt++; }
            }
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            echo json_encode(['success'=>false,'message'=>'儲存失敗：' . $e->getMessage()]);
            break;
        }
        echo json_encode(['success'=>true, 'message'=>'已儲存 ' . $cnt . ' 筆頁碼對應']);
        break;
    }

    // ── 附件連動整理：找出「同一訂單編號＋同一份實體檔，卻掛在多個不同料號上」的組別 ──
    // 背景（2026-09-11）：改版前的同步程式只看標籤，不管附件有沒有綁料號，於是原本各自上傳到自己
    // 那張訂單的原圖，會在有人編輯同編號任一張訂單時被互相散佈到每個料號上。程式已修好不會再長，
    // 但既有資料要人工確認哪張圖屬於哪些料號（系統無法自己判斷），所以做成清單讓人逐組整理。
    // 預設排除「客戶訂單」這類本來就涵蓋整張單所有料號的標籤（使用者拍板，避免整頁都是假警報）。
    case 'link_audit_list': {
        if (!_oaIsAdmin($pdo, $uid)) { http_response_code(403); echo json_encode(['success'=>false,'message'=>'僅管理員可使用']); break; }
        $exCats = array_values(array_filter(array_map('intval', explode(',', trim($_POST['exclude_cats'] ?? '')))));
        $onlyCats = array_values(array_filter(array_map('intval', explode(',', trim($_POST['only_cats'] ?? '')))));
        $rows = $pdo->query("
            SELECT a.id, a.order_id, a.filename, a.original_name, a.category_ids, a.linked_part_no, a.uploaded_at,
                   ot.Order_oo, ot.d_id, ot.Client_name
            FROM order_attachments a
            JOIN order_track ot ON ot.Order_id = a.order_id
            WHERE a.status='active'
            ORDER BY ot.Order_oo, a.filename, a.id
        ")->fetchAll(PDO::FETCH_ASSOC);

        $catMap = [];
        foreach ($pdo->query("SELECT id, category_name FROM quotation_file_categories")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $catMap[(int)$c['id']] = $c['category_name'];
        }
        $grp = [];
        foreach ($rows as $r) { $grp[$r['Order_oo'] . '|' . $r['filename']][] = $r; }

        $out = [];
        foreach ($grp as $list) {
            $parts = array_values(array_unique(array_column($list, 'd_id')));
            if (count($parts) < 2) continue;                      // 同一料號分多張訂單（拆批）＝正常
            $cids = array_values(array_filter(array_map('intval', explode(',', (string)$list[0]['category_ids']))));
            if ($exCats && array_intersect($cids, $exCats)) continue;
            if ($onlyCats && !array_intersect($cids, $onlyCats)) continue;
            $bound = eg_oa_parts_decode($list[0]['linked_part_no']);
            // 建議：檔名（去副檔名）剛好等於其中一個料號＝那張圖本來就是那個料號的（誠岱那種掃描命名）
            $base = pathinfo($list[0]['original_name'] ?: $list[0]['filename'], PATHINFO_FILENAME);
            $guess = null;
            foreach ($parts as $pp) { if (strcasecmp(trim($base), trim($pp)) === 0) { $guess = $pp; break; } }
            $out[] = [
                'attachment_id' => (int)$list[0]['id'],
                'order_oo'      => $list[0]['Order_oo'],
                'client'        => $list[0]['Client_name'],
                'display_name'  => $list[0]['original_name'] ?: $list[0]['filename'],
                'cats'          => implode('、', array_map(fn($i) => $catMap[$i] ?? ('#'.$i), $cids)),
                'parts'         => $parts,
                'bound'         => $bound,
                'guess'         => $guess,
                'rows'          => count($list),
                'first_at'      => $list[0]['uploaded_at'],
                'last_at'       => end($list)['uploaded_at'],
            ];
        }
        // 有建議的排前面（可以一鍵處理），其次依多出來的列數由多到少
        usort($out, function ($a, $b) {
            if (($a['guess'] ? 0 : 1) !== ($b['guess'] ? 0 : 1)) return ($a['guess'] ? 0 : 1) - ($b['guess'] ? 0 : 1);
            return $b['rows'] <=> $a['rows'];
        });
        echo json_encode(['success' => true, 'groups' => $out, 'total' => count($out)], JSON_UNESCAPED_UNICODE);
        break;
    }

    // ── 一鍵套用「檔名＝料號」的建議（只處理推得出原主的組，其餘一律留給人工）──
    // dry=1 只試算不寫入（預設就是試算，要真的寫必須明確送 apply=1）
    case 'link_audit_autofix': {
        if (!_oaIsAdmin($pdo, $uid)) { http_response_code(403); echo json_encode(['success'=>false,'message'=>'僅管理員可使用']); break; }
        $apply = (($_POST['apply'] ?? '') === '1');
        $onlyOo = trim($_POST['order_oo'] ?? '');       // 可限定只處理某一張訂單編號
        $rows = $pdo->query("
            SELECT a.id, a.order_id, a.filename, a.original_name, a.category_ids, a.linked_part_no,
                   ot.Order_oo, ot.d_id
            FROM order_attachments a
            JOIN order_track ot ON ot.Order_id = a.order_id
            WHERE a.status='active'
            ORDER BY ot.Order_oo, a.filename, a.id
        ")->fetchAll(PDO::FETCH_ASSOC);
        $grp = [];
        foreach ($rows as $r) { $grp[$r['Order_oo'] . '|' . $r['filename']][] = $r; }

        $plan = [];
        foreach ($grp as $list) {
            if ($onlyOo !== '' && $list[0]['Order_oo'] !== $onlyOo) continue;
            $parts = array_values(array_unique(array_column($list, 'd_id')));
            if (count($parts) < 2) continue;
            $base = pathinfo($list[0]['original_name'] ?: $list[0]['filename'], PATHINFO_FILENAME);
            $keep = null;
            foreach ($parts as $pp) { if (strcasecmp(trim($base), trim($pp)) === 0) { $keep = $pp; break; } }
            if ($keep === null) continue;                // 推不出原主＝一律不碰，留給人工
            $drop = [];
            foreach ($list as $r) { if ($r['d_id'] !== $keep) $drop[] = (int)$r['id']; }
            if (!$drop) continue;
            $plan[] = ['order_oo'=>$list[0]['Order_oo'], 'file'=>$list[0]['original_name'] ?: $list[0]['filename'],
                       'keep'=>$keep, 'drop_parts'=>array_values(array_diff($parts, [$keep])),
                       'drop_ids'=>$drop, 'filename'=>$list[0]['filename']];
        }
        if (!$apply) {
            echo json_encode(['success'=>true,'dry'=>true,'groups'=>count($plan),
                              'rows'=>array_sum(array_map(fn($x)=>count($x['drop_ids']), $plan)),
                              'plan'=>$plan], JSON_UNESCAPED_UNICODE);
            break;
        }
        $pdo->beginTransaction();
        try {
            $del = $pdo->prepare("DELETE FROM order_attachments WHERE id=?");
            $bind = $pdo->prepare("UPDATE order_attachments a JOIN order_track ot ON ot.Order_id=a.order_id
                                   SET a.linked_part_no=? WHERE a.status='active' AND a.filename=? AND ot.Order_oo=?");
            $n = 0;
            foreach ($plan as $g) {
                foreach ($g['drop_ids'] as $id) { $del->execute([$id]); $n++; }
                // 留下來那一列要寫上綁定值，往後同步才知道它只屬於這個料號（否則又會被當成共用散出去）
                $bind->execute([$g['keep'], $g['filename'], $g['order_oo']]);
            }
            $pdo->commit();
            echo json_encode(['success'=>true,'dry'=>false,'groups'=>count($plan),'rows'=>$n,
                              'message'=>'已整理 ' . count($plan) . ' 組、移除 ' . $n . ' 個多餘的料號連結（實體檔案都保留）']);
        } catch (Exception $e) {
            $pdo->rollBack();
            echo json_encode(['success'=>false,'message'=>'整理失敗：' . $e->getMessage()]);
        }
        break;
    }

    // ── 刪除附件 ─────────────────────────────────────────────
    case 'delete_file': {
        $attId = intval($_POST['attachment_id'] ?? 0);
        if (!$attId) { echo json_encode(['success'=>false,'message'=>'缺少 attachment_id']); break; }
        $st = $pdo->prepare("SELECT filename, status, uploaded_by FROM order_attachments WHERE id=?");
        $st->execute([$attId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { echo json_encode(['success'=>false,'message'=>'找不到附件']); break; }
        // 刪除門檻（使用者明確要求收斂）：不論 temp（暫存中）或 active（已存檔），一律只有「上傳者本人」／
        // 「管理員」／被指派「刪除他人附件」角色功能(ot_attach_delete，角色設定內可勾選)才能刪——不再是
        // 「只要有訂單編輯權限就能刪任何人的附件」。
        $allowed = ((int)$row['uploaded_by'] === $uid) || _oaIsAdmin($pdo, $uid) || _oaHasAttachDelete($pdo, $uid);
        if (!$allowed) { http_response_code(403); echo json_encode(['success'=>false,'message'=>'無刪除權限：僅上傳者本人與管理員可刪除此附件']); break; }
        // 共用附件（OP轉訂單批次／同訂單編號跨料號自動連動）同一實體檔名(filename)會有多筆 order_attachments
        // 列分掛在不同訂單底下，視為同一份文件；刪除其中一份＝整份都不要了，一併連動刪除所有連結列＋實體檔
        // （使用者明確要求連動刪除，2026-08-12；不再是「刪一份、其他份留著變孤兒引用」）。
        $del = $pdo->prepare("DELETE FROM order_attachments WHERE filename=?");
        $del->execute([$row['filename']]);
        $linkedRemoved = $del->rowCount() - 1;
        try { $pdo->prepare("DELETE FROM order_attachment_pages WHERE filename=?")->execute([$row['filename']]); } catch (Exception $e) {}
        try { $pdo->prepare("DELETE FROM order_attachment_tag_pages WHERE filename=?")->execute([$row['filename']]); } catch (Exception $e) {}
        $fp = $dir . $row['filename'];
        if (is_file($fp)) @unlink($fp);
        $msg = $linkedRemoved > 0 ? ('已刪除（含自動連動的 ' . $linkedRemoved . ' 筆）') : '已刪除';
        echo json_encode(['success' => true, 'message' => $msg, 'linked_removed' => max(0, $linkedRemoved)]);
        break;
    }

    // ── 新增訂單視窗沒存檔就關閉：把「已設定頁面對應」的暫存附件連同檔案一併刪除，避免附件孤兒 ──
    // 只動自己上傳、仍是暫存(temp)、且帶有 TMP# 頁面對應的附件；沒設定過對應的暫存附件維持原本的到期清除機制。
    case 'discard_batch': {
        $batchKey = trim($_POST['batch_key'] ?? '');
        if ($uid <= 0 || $batchKey === '') { echo json_encode(['success'=>true,'removed'=>0]); break; }
        $q = $pdo->prepare("SELECT a.id, a.filename FROM order_attachments a
                            WHERE a.batch_key=? AND a.status='temp' AND a.uploaded_by=?
                              AND (EXISTS (SELECT 1 FROM order_attachment_pages p WHERE p.order_oo = CONCAT('TMP#', a.id) OR p.filename = a.filename)
                                OR EXISTS (SELECT 1 FROM order_attachment_tag_pages t WHERE t.order_oo = CONCAT('TMP#', a.id) OR t.filename = a.filename))");
        $q->execute([$batchKey, $uid]);
        $removed = 0;
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $key = 'TMP#' . (int)$r['id'];
            $pdo->prepare("DELETE FROM order_attachments WHERE id=? AND status='temp'")->execute([$r['id']]);
            // 實體檔與以檔名為鍵的對應，只有在沒有其他列參照同一檔名時才刪（共用附件不受影響）
            $cnt = $pdo->prepare("SELECT COUNT(*) FROM order_attachments WHERE filename=?");
            $cnt->execute([$r['filename']]);
            $gone = ((int)$cnt->fetchColumn() === 0);
            foreach (['order_attachment_pages', 'order_attachment_tag_pages'] as $t) {
                try {
                    $pdo->prepare("DELETE FROM $t WHERE order_oo=?")->execute([$key]);
                    if ($gone) $pdo->prepare("DELETE FROM $t WHERE filename=?")->execute([$r['filename']]);
                } catch (Exception $e) {}
            }
            if ($gone) { $fp = $dir . $r['filename']; if (is_file($fp)) @unlink($fp); }
            $removed++;
        }
        echo json_encode(['success'=>true,'removed'=>$removed]);
        break;
    }

    // ── 下載 / 預覽 ─────────────────────────────────────────
    case 'download': {
        $attId = intval($_GET['id'] ?? 0);
        if (!$attId) { http_response_code(404); echo '參數錯誤'; exit; }
        $st = $pdo->prepare("SELECT filename, original_name, category_ids FROM order_attachments WHERE id=?");
        $st->execute([$attId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { http_response_code(404); echo '檔案不存在'; exit; }
        $fp = $dir . $row['filename'];
        if (!is_file($fp)) { http_response_code(404); echo '檔案不存在'; exit; }
        // 下載權限（唯一實作 attach_download_perm_lib）：只擋真正的「另存/下載」（?dl=1），
        // 一般內嵌預覽（inline，不帶 dl）完全不受影響。
        if (!empty($_GET['dl'])) {
            require_once __DIR__ . '/../common/attach_download_perm_lib.php';
            $gate = eg_adp_gate_download($pdo, $uid, false, $row['filename'], $row['category_ids']);
            if (!$gate['ok']) { http_response_code(403); echo $gate['msg']; exit; }
        }
        while (ob_get_level()) ob_end_clean();
        $ext  = strtolower(pathinfo($row['filename'], PATHINFO_EXTENSION));
        $mime = match($ext) {
            'pdf'          => 'application/pdf',
            'png'          => 'image/png',
            'jpg', 'jpeg'  => 'image/jpeg',
            'gif'          => 'image/gif',
            'xlsx', 'xls'  => 'application/vnd.ms-excel',
            'docx', 'doc'  => 'application/msword',
            default        => 'application/octet-stream',
        };
        $dispName = $row['original_name'] ?: $row['filename'];
        // 多頁 PDF 只取指定頁（圖面查閱：該料號在這份 PDF 裡只佔其中幾頁）。FPDI 匯入原頁、不轉點陣圖；
        // 任何失敗（加密 PDF、頁碼超出）一律退回整份檔案，不讓畫面變空白。
        $pgSpec = oaPageSpecNormalize((string)($_GET['pages'] ?? ''));
        if ($ext === 'pdf' && $pgSpec !== null) {
            try {
                require_once __DIR__ . '/../../vendor/autoload.php';
                $pdf = new \setasign\Fpdi\Tcpdf\Fpdi();
                $pdf->setPrintHeader(false); $pdf->setPrintFooter(false); $pdf->SetAutoPageBreak(false, 0);
                $total = $pdf->setSourceFile($fp);
                $want = [];
                foreach (explode(',', $pgSpec) as $seg) {
                    $p = explode('-', $seg); $a = (int)$p[0]; $b = isset($p[1]) ? (int)$p[1] : $a;
                    for ($i = $a; $i <= $b && $i <= $total; $i++) $want[$i] = true;
                }
                if ($want) {
                    foreach (array_keys($want) as $i) {
                        $tpl = $pdf->importPage($i); $sz = $pdf->getTemplateSize($tpl);
                        $pdf->AddPage($sz['width'] > $sz['height'] ? 'L' : 'P', [$sz['width'], $sz['height']]);
                        $pdf->useTemplate($tpl, 0, 0, $sz['width'], $sz['height']);
                    }
                    $out = $pdf->Output('', 'S');
                    header('Content-Type: application/pdf');
                    eg_attach_send_disposition($dispName);
                    header('Content-Length: ' . strlen($out));
                    echo $out;
                    exit;
                }
            } catch (Throwable $e) { /* 退回整份 */ }
        }
        header('Content-Type: ' . $mime);
        // inline 預覽／?dl=1 另存新檔（可用 dl_name 指定檔名）＋快取標頭，共用實作見 attach_lib
        eg_attach_send_disposition($dispName);
        header('Content-Length: ' . filesize($fp));
        readfile($fp);
        exit;
    }

    // ── DWG 預覽（轉成 PDF 給瀏覽器內嵌，唯一轉檔實作見 dwg_preview_lib）────
    case 'preview_dwg': {
        $attId = intval($_GET['id'] ?? 0);
        if (!$attId) { http_response_code(404); exit; }
        $st = $pdo->prepare("SELECT filename, original_name FROM order_attachments WHERE id=?");
        $st->execute([$attId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { http_response_code(404); exit; }
        $fp = $dir . $row['filename'];
        if (!is_file($fp) || strtolower(pathinfo($fp, PATHINFO_EXTENSION)) !== 'dwg') { http_response_code(404); exit; }
        require_once __DIR__ . '/../common/dwg_preview_lib.php';
        $pdfFp = eg_dwg_preview_pdf($pdo, $fp);
        if (!$pdfFp) { http_response_code(503); echo 'DWG 轉檔失敗或暫時無法使用'; exit; }
        header('Content-Type: application/pdf');
        header('Cache-Control: private, max-age=300');
        eg_attach_send_disposition(pathinfo($row['original_name'] ?: $row['filename'], PATHINFO_FILENAME) . '.pdf');
        header('Content-Length: ' . filesize($pdfFp));
        readfile($pdfFp);
        exit;
    }

    // ── IPT/X_T 預覽（轉成 STEP 給既有 3D 檢視器用，唯一轉檔實作見 inventor_preview_lib）─
    case 'preview_3d': {
        $attId = intval($_GET['id'] ?? 0);
        if (!$attId) { http_response_code(404); exit; }
        $st = $pdo->prepare("SELECT filename, original_name, order_id FROM order_attachments WHERE id=?");
        $st->execute([$attId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { http_response_code(404); exit; }
        $fp = $dir . $row['filename'];
        $ext3d = strtolower(pathinfo($fp, PATHINFO_EXTENSION));
        if (!is_file($fp) || !in_array($ext3d, ['ipt','x_t','iam'], true)) { http_response_code(404); exit; }
        require_once __DIR__ . '/../common/inventor_preview_lib.php';
                // 轉檔要 9~10 秒，PHP session 檔整個請求都鎖著——不先放掉，使用者在轉檔期間的
        // 其他請求會全部被卡住（見 Part_Attachment_API 同一處說明）。權限已檢查完畢。
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $comp3d = ($ext3d === 'iam') ? orderInventorCompanions($pdo, $dir, (int)($row['order_id'] ?? 0), $fp) : [];
        $stepFp = eg_inventor_preview_step($pdo, $fp, $comp3d, (string)($row['original_name'] ?: ''));
        if (!$stepFp) { http_response_code(503); echo 'IPT/X_T/IAM 轉檔失敗或暫時無法使用'; exit; }
        header('Content-Type: application/step');
        header('Cache-Control: private, max-age=300');
        eg_attach_send_disposition(pathinfo($row['original_name'] ?: $row['filename'], PATHINFO_FILENAME) . '.stp');
        header('Content-Length: ' . filesize($stepFp));
        readfile($stepFp);
        exit;
    }

    // ── 儲存路徑設定（僅管理員）───────────────────────────────
    case 'get_settings': {
        $v = '';
        try {
            $st = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key='order_attach_dir'");
            $st->execute();
            $v = (string)($st->fetchColumn() ?: '');
        } catch (Exception $e) {}
        echo json_encode(['success' => true, 'path' => $v, 'resolved_dir' => $dir]);
        break;
    }
    case 'save_settings': {
        if (!_oaIsAdmin($pdo, $uid)) { http_response_code(403); echo json_encode(['success'=>false,'message'=>'僅管理員可設定']); break; }
        $val   = trim($_POST['path'] ?? '');
        $uname = $_SESSION['user_cname'] ?? ($_SESSION['userName'] ?? 'system');
        $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value, updated_by_id, updated_by, updated_at)
                       VALUES ('order_attach_dir', ?, ?, ?, NOW())
                       ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),
                          updated_by_id=VALUES(updated_by_id), updated_by=VALUES(updated_by), updated_at=NOW()")
            ->execute([$val, ($uid ?: null), $uname]);
        echo json_encode(['success' => true, 'message' => '已儲存']);
        break;
    }

    default:
        echo json_encode(['success' => false, 'message' => '未知操作：' . $action]);
}
