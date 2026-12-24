<?php
// Part_Attachment_API.php — 料號附件管理 API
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
require_once __DIR__ . '/../common/imgedit_visibility.php';
require_once __DIR__ . '/../common/dwg_change_lib.php';   // 發行章日期判定／建立圖面變更（唯一實作點）
require_once __DIR__ . '/../common/photo_album_lib.php';  // 照片相簿分組＋縮圖（唯一實作點）
require_once __DIR__ . '/../common/part_attach_link_lib.php'; // 綁定報價單／廠商欄位的逐標籤開關（唯一實作點）
$db  = new DBConnection();
$pdo = $db->getPDO();

// 報價查閱權限（沿用報價單 quotation_view；判定失敗採寬鬆，避免鎖死既有功能）
require_once __DIR__ . '/../common/rbac.php';
function _paQuotCanView(PDO $pdo): bool {
    try { return rbac_has(rbac_user_features($pdo, (int)($_SESSION['id'] ?? 0)), 'quotation_view'); }
    catch (Exception $_e) { return true; }
}

$uploadedById   = intval($_SESSION['id'] ?? 0);
$uploadedByName = $_SESSION['userName'] ?? '';

// ── 工具函式 ──────────────────────────────────────────────────────
function getPartAttachBase(PDO $pdo): string {
    try {
        $s = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key='part_attach_nas_dir'");
        $s->execute();
        $v = $s->fetchColumn();
        return ($v !== false && $v !== null) ? trim($v) : '';
    } catch (Exception $_e) { return ''; }
}
// 附件下載端點（相對路徑）：呼叫端都在 views/xxx/ 底下兩層，與既有的 Quotation_File_API 寫法一致
if (!defined('PART_ATTACH_DL')) define('PART_ATTACH_DL', '../../src/store/Part_Attachment_API.php');

/**
 * 組合檔（.iam）轉檔用：同一個料號底下其他的 Inventor 零件／子組合檔，
 * 組成 ['原始檔名' => '實體路徑'] 對照表。選件規則走共用庫的唯一實作。
 * （組合檔只是一張參照清單，而附件在 NAS 上是亂碼檔名，不還原原始檔名就找不到零件）
 */
function partInventorCompanions(PDO $pdo, int $dId, string $selfFs, int $assemblyAttachId = 0): array {
    require_once __DIR__ . '/../common/inventor_preview_lib.php';
    require_once __DIR__ . '/../common/part_assembly_lib.php';
    $base = rtrim(getPartAttachBase($pdo), '/\\');
    if ($base === '') return [];
    $rows = [];
    // ① 明確關聯到這個組合的零件（可能在**別的料號**底下，含巢狀子組合，遞迴展開）。
    //    使用者的實際情況：很多零件本來就是獨立料號、早就各自上傳過了，不該為了組合再傳一次；
    //    所以關聯表只建關聯不複製檔（唯一實作見 part_assembly_lib.php）。
    if ($assemblyAttachId > 0) {
        $seen = [];
        foreach (eg_pasm_components_recursive($pdo, $assemblyAttachId, $seen) as $c) {
            $rows[] = ['original_name' => $c['original_name'] ?: $c['filename'],
                       'fs_path' => $base . DIRECTORY_SEPARATOR . (int)$c['d_id'] . DIRECTORY_SEPARATOR . $c['filename']];
        }
    }
    // ② 退路：同一個料號底下的 Inventor 檔也一律帶上（有些人就是把零件直接傳在同一個料號、
    //    還沒建關聯，這樣也能正常顯示；已建關聯的在上面收過了，重複沒關係會自動去重）
    if ($dId > 0) {
        $st = $pdo->prepare("SELECT filename, original_name FROM part_attachments WHERE d_id=? AND deleted_at IS NULL ORDER BY id");
        $st->execute([$dId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = ['original_name' => $r['original_name'] ?: $r['filename'],
                       'fs_path' => $base . DIRECTORY_SEPARATOR . $dId . DIRECTORY_SEPARATOR . $r['filename']];
        }
    }
    return eg_inventor_companion_map($rows, $selfFs);
}

function getPartAttachUrlDir(PDO $pdo): string {
    try {
        $s = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key='part_attach_url_dir'");
        $s->execute();
        $v = $s->fetchColumn();
        return ($v !== false && $v !== null) ? trim($v) : '';
    } catch (Exception $_e) { return ''; }
}
function fmtSzPa(int $bytes): string {
    if ($bytes < 1024)      return $bytes . ' B';
    if ($bytes < 1048576)   return round($bytes / 1024, 1) . ' KB';
    return round($bytes / 1048576, 1) . ' MB';
}
function initPartAttachTables(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS part_attachments (
        id              INT AUTO_INCREMENT PRIMARY KEY,
        d_id            INT NOT NULL                        COMMENT '料號 d_setting.d_id',
        filename        VARCHAR(255) NOT NULL,
        original_name   VARCHAR(255) NULL,
        category_ids    VARCHAR(255) NULL                   COMMENT '逗號分隔的 quotation_file_categories.id',
        tag_var_values  TEXT NULL                           COMMENT 'JSON {cat_id:{key:value}}',
        file_size       VARCHAR(20) NULL,
        note            TEXT NULL,
        uploaded_by     VARCHAR(50) NULL,
        uploaded_by_id  INT NULL,
        uploaded_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at      DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
        deleted_at      DATETIME NULL                       COMMENT '軟刪除時間，NULL=正常',
        deleted_by      VARCHAR(100) NULL                   COMMENT '刪除者',
        INDEX idx_did (d_id),
        INDEX idx_cat (category_ids(50))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='料號附件'");
    // 若舊表缺少軟刪除欄位則補加
    try { $pdo->exec("ALTER TABLE part_attachments ADD COLUMN deleted_at DATETIME NULL COMMENT '軟刪除時間，NULL=正常' AFTER updated_at"); } catch(Exception $_e){}
    try { $pdo->exec("ALTER TABLE part_attachments ADD COLUMN deleted_by VARCHAR(100) NULL COMMENT '刪除者' AFTER deleted_at"); } catch(Exception $_e){}
    try { $pdo->exec("ALTER TABLE part_attachments ADD INDEX idx_deleted (deleted_at)"); } catch(Exception $_e){}
    try { $pdo->exec("ALTER TABLE part_attachments ADD COLUMN revision VARCHAR(50) NULL COMMENT '版次' AFTER note"); } catch(Exception $_e){}
}

initPartAttachTables($pdo);
dwg_ensure_schema($pdo);   // issue_stamp_date / is_own_drawing / trigger_attachment_id 欄位補建
pa_album_ensure_schema($pdo);   // 相簿表／album_id／is_photo_album 欄位補建
pal_ensure_schema($pdo);        // quote_bindable／need_maker 旗標與 quote_no／maker_no 欄位補建

/** 相簿寫入動作的守門：料號主檔頁的 C/U/A（前端有擋，後端同規則再擋一次＝鐵律8） */
function _paRequireAlbumEdit(PDO $pdo, int $uid): void {
    if (!pa_album_can_edit($pdo, $uid)) {
        echo json_encode(['success'=>false,'message'=>'沒有權限編輯此料號的附件相簿']);
        exit;
    }
}


switch ($action) {

    // ── 取得路徑設定 ──────────────────────────────────────────────
    case 'get_path':
        echo json_encode([
            'success'  => true,
            'nas_dir'  => getPartAttachBase($pdo),
            'url_dir'  => getPartAttachUrlDir($pdo),
        ]);
        break;

    // ── 儲存路徑設定（僅 A 等級） ─────────────────────────────────
    case 'save_path':
        $nasDir = trim($_POST['nas_dir'] ?? '');
        $urlDir = trim($_POST['url_dir'] ?? '');
        if (!$nasDir || !$urlDir) { echo json_encode(['success'=>false,'message'=>'路徑不可為空']); exit; }
        try {
            $upsert = $pdo->prepare("INSERT INTO system_settings (setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
            $upsert->execute(['part_attach_nas_dir', $nasDir]);
            $upsert->execute(['part_attach_url_dir', $urlDir]);
            echo json_encode(['success'=>true]);
        } catch (Exception $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
        break;

    // ── 上傳附件 ──────────────────────────────────────────────────
    case 'upload':
        $dId = intval($_POST['d_id'] ?? 0);
        if (!$dId) { echo json_encode(['success'=>false,'message'=>'缺少料號 ID']); exit; }
        // 發行章日期：屬於「自家出的圖」標籤時必填（判準見 ai-rules/15-圖面變更判定依據.md）。
        // 檔案還沒搬進去之前先擋，免得擋下來還留下孤兒檔。
        $upCatIds  = array_values(array_filter(array_map('intval', explode(',', (string)($_POST['category_ids'] ?? '')))));
        if (!$upCatIds) { echo json_encode(['success'=>false,'message'=>'請至少選擇一個附件類別標籤']); exit; }
        $upIssue   = trim($_POST['issue_stamp_date'] ?? '');
        if ($upIssue !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $upIssue)) {
            echo json_encode(['success'=>false,'message'=>'發行章日期格式錯誤（需 YYYY-MM-DD）']); exit;
        }
        if (dwg_needs_issue_date($pdo, $upCatIds) && $upIssue === '') {
            echo json_encode(['success'=>false,'message'=>'此標籤屬於「自家出的圖」，請填發行章日期（預設帶今天，可改成圖上實際的蓋章日）']); exit;
        }
        if ($upIssue === '') $upIssue = null;
        $upFileDate = trim($_POST['file_date'] ?? '');
        if ($upFileDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $upFileDate)) {
            echo json_encode(['success'=>false,'message'=>'附件日期格式錯誤（需 YYYY-MM-DD）']); exit;
        }
        if ($upFileDate === '' || $upIssue !== null) $upFileDate = null;   // 有發行章日期者不需要附件日期
        // 製程標籤（選填）：同一料號不同加工項目各自一組新舊版，留空＝共用圖。
        // 前端是下拉，這裡照樣自己擋長度（直打 API 繞不過去＝鐵律8 不做半套）。
        $upProc = trim((string)($_POST['process_tag'] ?? ''));
        // 新版：製程大類／小類可複選（process_sel＝JSON）；有送就以它為準，process_tag 自動寫成摘要文字
        $upProcSel = null;
        if (isset($_POST['process_sel']) && trim((string)$_POST['process_sel']) !== '') {
            require_once __DIR__ . '/../common/attach_proc_lib.php';
            $upProcSel = eg_apc_parse($pdo, $_POST['process_sel']);
            $upProc = eg_apc_summary($upProcSel);
        }
        if (mb_strlen($upProc, 'UTF-8') > 100) { echo json_encode(['success'=>false,'message'=>'製程標籤最多 100 個字']); exit; }
        // 判定要在寫入這一筆之前算，否則會拿自己跟自己比
        $dwgVerdict = dwg_classify_upload($pdo, $dId, $upCatIds, $upIssue, $upProc);
        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            echo json_encode(['success'=>false,'message'=>'上傳失敗（'.(isset($_FILES['file']) ? $_FILES['file']['error'] : 'no file').')']); exit;
        }
        $base = getPartAttachBase($pdo);
        if (!$base) { echo json_encode(['success'=>false,'message'=>'尚未設定儲存路徑']); exit; }
        $dir = rtrim($base, '/\\') . DIRECTORY_SEPARATOR . $dId . DIRECTORY_SEPARATOR;
        if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
            echo json_encode(['success'=>false,'message'=>'無法建立目錄']); exit;
        }
        $orig = basename($_FILES['file']['name']);
        $ext  = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        $blocked = ['php','php3','php4','php5','phtml','phar','exe','bat','sh','cmd','asp','aspx','jsp','py','rb','htaccess'];
        if (in_array($ext, $blocked) || $ext === '') { echo json_encode(['success'=>false,'message'=>'不允許此檔案類型']); exit; }
        $fname = date('Ymd_His_') . bin2hex(random_bytes(4)) . '.' . $ext;
        if (!move_uploaded_file($_FILES['file']['tmp_name'], $dir . $fname)) {
            echo json_encode(['success'=>false,'message'=>'檔案寫入失敗']); exit;
        }
        $catIds   = trim($_POST['category_ids']   ?? '') ?: null;
        $tagVarVals = trim($_POST['tag_var_values'] ?? '') ?: null;
        // 注意：不可用 ?: null —— PHP 會把字串 "0" 當假值，版次填 0 會被存成 NULL，
        // 變成「版次0」與「沒填版次」無法區分（版次 0 是合法值，要照樣顯示）
        $note     = (trim($_POST['note']     ?? '') !== '') ? trim($_POST['note'])     : null;
        $revision = (trim($_POST['revision'] ?? '') !== '') ? trim($_POST['revision']) : null;
        $sz       = fmtSzPa((int)$_FILES['file']['size']);
        // 相簿：同一次上傳的照片可自動成為一本相簿（前端先建好相簿再逐檔帶 album_id 上傳）。
        // 相簿必須是同一個料號底下的，否則照片會掛到別的料號的相簿裡去。
        $upAlbum = intval($_POST['album_id'] ?? 0);
        if ($upAlbum > 0) {
            $alRow = pa_album_get($pdo, $upAlbum);
            if (!$alRow || (int)$alRow['d_id'] !== $dId) { $upAlbum = 0; }
        }
        // 綁定報價單／廠商（2026-09-08）：兩個都是選填，只有勾了對應旗標的標籤才會送過來。
        // 前端已擋一次，這裡同規則再擋一次（直打 API 繞不過去＝鐵律8）：報價單一定要真的有這個
        // 料號、廠商一定要在 maker_list 裡，否則綁出來的關聯之後在報價單那邊會變成孤兒。
        try {
            $upQuoteNo = pal_check_quote_no($pdo, $dId, (string)($_POST['quote_no'] ?? ''));
            $upMakerNo = pal_check_maker_no($pdo, (string)($_POST['maker_no'] ?? ''));
        } catch (Exception $e) {
            @unlink($dir . $fname);
            echo json_encode(['success'=>false,'message'=>$e->getMessage()]); exit;
        }
        // 下載權限初始分類（唯一實作 attach_download_perm_lib）：上傳當下自由決定一次，
        // 之後要改「客供／內部」這個分類本身就會被鎖定，需管理員解鎖才能改。
        require_once __DIR__ . '/../common/attach_download_perm_lib.php';
        $upDlCust = eg_adp_initial_is_customer($pdo, $catIds);
        try {
            $pdo->prepare("INSERT INTO part_attachments (d_id,filename,original_name,category_ids,tag_var_values,file_size,note,revision,issue_stamp_date,process_tag,album_id,quote_no,maker_no,uploaded_by,uploaded_by_id,dl_is_customer,file_date) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([$dId, $fname, $orig, $catIds, $tagVarVals, $sz, $note, $revision, $upIssue, ($upProc !== '' ? $upProc : null), ($upAlbum ?: null), $upQuoteNo, $upMakerNo, $uploadedByName, $uploadedById, $upDlCust, $upFileDate]);
            $newAttachId = (int)$pdo->lastInsertId();
            $revUp = dwg_sync_part_rev_from_attach($pdo, $newAttachId, $uploadedById, (string)$uploadedByName);
            if ($upProcSel) { try { eg_apc_save($pdo, $newAttachId, $upProcSel); } catch (Throwable $_ap) {} }
            // 背景轉檔（proc_open）會繼承目前開著的 session 檔把手，轉檔期間（10~20 秒）同一人的
            // 其他請求（含上傳完緊接著的附件清單）全被 session 鎖擋住＝「上傳完清單沒東西，重新整理才出現」。
            // 後面用不到 session，先釋放再叫背景程序。
            if (in_array($ext, ['dwg','ipt','x_t','iam'], true) && session_status() === PHP_SESSION_ACTIVE) session_write_close();
            // DWG 上傳成功就背景觸發一次轉檔（不等它跑完，不拖慢這次上傳的回應）——
            // 之後使用者點開預覽多半已經轉好，直接命中快取；唯一轉檔實作見 dwg_preview_lib
            if ($ext === 'dwg') {
                require_once __DIR__ . '/../common/dwg_preview_lib.php';
                eg_dwg_preview_trigger_async($pdo, $dir . $fname);
            } elseif ($ext === 'ipt' || $ext === 'x_t' || $ext === 'iam') {
                require_once __DIR__ . '/../common/inventor_preview_lib.php';
                // 組合檔（.iam）要連同「同一個料號底下的零件檔」一起傳給轉檔，否則
                // Inventor 找不到元件會安靜地輸出一個零幾何的空 STEP（見該庫說明）
                $comp = ($ext === 'iam') ? partInventorCompanions($pdo, $dId, $dir . $fname, $newAttachId) : [];
                eg_inventor_preview_trigger_async($pdo, $dir . $fname, $comp, $orig);
            }
            // dwg_verdict.kind='change' 時前端要跳出「填變更內容」表單，再呼叫 create_dwg_change
            echo json_encode(['success'=>true,'id'=>$newAttachId,'filename'=>$fname,'original_name'=>$orig,
                              'dwg_verdict'=>$dwgVerdict,'part_rev_updated'=>$revUp]);
        } catch (Exception $e) {
            @unlink($dir . $fname);
            echo json_encode(['success'=>false,'message'=>$e->getMessage()]);
        }
        break;

    // ── 列出料號附件（含報價單附件）──────────────────────────────
    case 'list':
        $dId = intval($_GET['d_id'] ?? $_POST['d_id'] ?? 0);
        if (!$dId) { echo json_encode(['success'=>false,'message'=>'缺少料號 ID']); exit; }
        // 懶惰清除：每次 list 順帶永久刪除超過30天的軟刪除記錄與實體檔案
        try {
            $expiredStmt = $pdo->query("SELECT id, filename, d_id FROM part_attachments WHERE deleted_at IS NOT NULL AND deleted_at < DATE_SUB(NOW(), INTERVAL 30 DAY)");
            $expired = $expiredStmt->fetchAll(PDO::FETCH_ASSOC);
            if ($expired) {
                $base = getPartAttachBase($pdo);
                $expIds = [];
                foreach ($expired as $ex) {
                    $fp = rtrim($base,'/\\') . DIRECTORY_SEPARATOR . $ex['d_id'] . DIRECTORY_SEPARATOR . $ex['filename'];
                    if (file_exists($fp)) @unlink($fp);
                    $expIds[] = (int)$ex['id'];
                }
                if ($expIds) {
                    $phEx = implode(',', array_fill(0, count($expIds), '?'));
                    $pdo->prepare("DELETE FROM part_attachments WHERE id IN ($phEx)")->execute($expIds);
                }
            }
        } catch(Exception $_e) {}

        // 1. 直接上傳的料號附件（JOIN user 取中文名稱）
        $partStmt = $pdo->prepare("SELECT pa.id,'part' AS source,pa.filename,pa.original_name,pa.category_ids,pa.tag_var_values,pa.file_size,pa.note,pa.revision,pa.issue_stamp_date,pa.file_date,pa.process_tag,pa.album_id,
            COALESCE(u.user_cname, pa.uploaded_by) AS uploaded_by, pa.uploaded_at, '' AS quote_no,
            COALESCE(pa.quote_no,'') AS bind_quote_no, COALESCE(pa.maker_no,'') AS maker_no,
            COALESCE(NULLIF(ml.maker_id,''), ml.maker_id_all, '') AS maker_name
            FROM part_attachments pa
            LEFT JOIN user u ON u.id = pa.uploaded_by_id
            LEFT JOIN maker_list ml ON ml.maker_id_no = pa.maker_no
            WHERE pa.d_id=? AND pa.deleted_at IS NULL");
        $partStmt->execute([$dId]);
        $data = $partStmt->fetchAll(PDO::FETCH_ASSOC);
        // 批圖工作檔依分享範圍過濾（私人/部門/指定人員）
        $data = imgedit_filter_attachment_rows($pdo, $data, $uploadedById, $dId);
        // ★2026-08-25（使用者明確要求）：工作檔(.egwork.json)**與它配對的輸出圖**只在批圖編輯器裡
        //   看得到，附件清單一律不列（不分登入者）。那是「還在編、會被下一版蓋掉」的暫存圖，
        //   列在這裡會被誤認成正式圖面；工作檔的檢視/開啟/刪除都在批圖編輯器內完成。
        //   要存正式圖面請在編輯器勾「只存圖片，不建立工作檔」，那條路徑存出來的圖不受過濾。
        $data = imgedit_strip_workfiles($data, $pdo);
        try { require_once __DIR__ . '/../common/attach_proc_lib.php'; $data = eg_apc_attach_sel($pdo, $data); } catch (Throwable $_ap) {}

        // 1b. 組合件：主件看得到子件的料號附件、子件看得到主件的（唯讀，標示「主件 料號」「子件 料號」＋附件類型）
        try {
            $rq = $pdo->prepare("SELECT d.d_id, d.D_Setting_Id, '主件' AS role
                                   FROM d_setting_bom b JOIN d_setting d ON d.d_id = b.parent_d_id
                                  WHERE b.child_d_id = ? AND d.Is_Assembly = 1
                                 UNION
                                 SELECT d.d_id, d.D_Setting_Id, '子件' AS role
                                   FROM d_setting_bom b JOIN d_setting d ON d.d_id = b.child_d_id
                                  WHERE b.parent_d_id = ?");
            $rq->execute([$dId, $dId]);
            $relMap = [];
            foreach ($rq->fetchAll(PDO::FETCH_ASSOC) as $rr) {
                if ((int)$rr['d_id'] !== $dId) $relMap[(int)$rr['d_id']] = $rr['role'] . ' ' . $rr['D_Setting_Id'];
            }
            if ($relMap) {
                $rph = implode(',', array_fill(0, count($relMap), '?'));
                $rs = $pdo->prepare("SELECT pa.id,'part' AS source,pa.d_id,pa.filename,pa.original_name,pa.category_ids,pa.tag_var_values,pa.file_size,pa.note,pa.revision,pa.issue_stamp_date,pa.file_date,pa.process_tag,NULL AS album_id,
                    COALESCE(u.user_cname, pa.uploaded_by) AS uploaded_by, pa.uploaded_at, '' AS quote_no,
                    '' AS bind_quote_no, COALESCE(pa.maker_no,'') AS maker_no,
                    COALESCE(NULLIF(ml.maker_id,''), ml.maker_id_all, '') AS maker_name
                    FROM part_attachments pa
                    LEFT JOIN user u ON u.id = pa.uploaded_by_id
                    LEFT JOIN maker_list ml ON ml.maker_id_no = pa.maker_no
                    WHERE pa.d_id IN ($rph) AND pa.deleted_at IS NULL");
                $rs->execute(array_keys($relMap));
                $relRows = $rs->fetchAll(PDO::FETCH_ASSOC);
                $relRows = imgedit_filter_attachment_rows($pdo, $relRows, $uploadedById, $dId);
                $relRows = imgedit_strip_workfiles($relRows, $pdo);
                try { $relRows = eg_apc_attach_sel($pdo, $relRows); } catch (Throwable $_ap2) {}
                foreach ($relRows as $rw) {
                    $rw['asm_rel'] = $relMap[(int)$rw['d_id']] ?? '';
                    $data[] = $rw;
                }
            }
        } catch (Throwable $_rel) { /* 組合件關聯查不到不影響主流程 */ }

        // 2. 報價單附件（明確 linked 或 linked_parts IS NULL 的「全部料號」附件）
        try {
            $dsStmt = $pdo->prepare("SELECT D_Setting_Id FROM d_setting WHERE d_id=?");
            $dsStmt->execute([$dId]);
            $dSettingId = $dsStmt->fetchColumn();
            // 報價附件需 quotation_view 權限才併入清單（無權限則此料號不回傳報價檔）
            if ($dSettingId && _paQuotCanView($pdo)) {
                $qStmt = $pdo->prepare("
                    SELECT a.id,'quote' AS source,a.filename,a.original_name,a.category_ids,
                           NULL AS tag_var_values,a.file_size,NULL AS note,NULL AS revision,NULL AS issue_stamp_date,NULL AS file_date,NULL AS process_tag,NULL AS album_id,
                           '' AS bind_quote_no, '' AS maker_no, '' AS maker_name,
                           COALESCE(u.user_cname, a.uploaded_by) AS uploaded_by,
                           a.uploaded_at, a.quote_no
                    FROM quotation_attachments a
                    LEFT JOIN user u ON u.id = CAST(a.uploaded_by AS UNSIGNED)
                    WHERE a.status = 'active' AND (
                        /* 明確 linked 此料號 */
                        (a.linked_parts IS NOT NULL AND JSON_CONTAINS(a.linked_parts, ?))
                        OR
                        /* linked_parts IS NULL = 此報價單全部料號；需確認此報價單包含此料號 */
                        (a.linked_parts IS NULL AND a.quote_no IN (
                            SELECT ql.quote_no
                            FROM quotation_item qi
                            JOIN quotation_list ql ON ql.quote_id = qi.quote_id
                            WHERE qi.d_setting_d_id = ?
                        )))
                ");
                $qStmt->execute([json_encode($dSettingId), $dId]);
                foreach ($qStmt->fetchAll(PDO::FETCH_ASSOC) as $qr) { $data[] = $qr; }
            }
        } catch (Exception $_e) { /* quotation tables might not exist */ }

        // 依上傳時間排序
        usort($data, function($a, $b) { return strcmp($b['uploaded_at'], $a['uploaded_at']); });

        $qDlBase = '../../src/store/Quotation_File_API.php';
        require_once __DIR__ . '/../common/attach_download_perm_lib.php';   // 下方逐筆算 can_dl 要用
        foreach ($data as &$row) {
            if ($row['source'] === 'part') {
                // 走本 API 讀檔（inline 輸出，可直接餵 <img>／PDF 檢視），不再用 Apache 的
                // /nas 別名讓瀏覽器直連。這樣附件實體位置只由 part_attach_nas_dir 一個設定決定，
                // 換 NAS 不必改 httpd.conf、也不受磁碟機代號（Z:）綁死；順帶把繞過權限的直連封掉。
                $row['url'] = PART_ATTACH_DL . '?action=download&id=' . (int)$row['id'];
            } else {
                $row['url'] = $qDlBase . '?action=download&quote_no=' . urlencode($row['quote_no']) . '&filename=' . urlencode($row['filename']);
            }
            // 下載權限（2026-10-12）：呼叫端要據此決定「下載／另存」按鈕顯不顯示。
            // 判定走唯一實作 attach_download_perm_lib（2D/3D 看副檔名、客供/內部看標籤），
            // 前端只讀這個旗標、不自己判（鐵律4）；真正的守門在 download 分支（鐵律8）。
            $row['can_dl'] = eg_adp_user_can($pdo, (int)($_SESSION['id'] ?? 0), false,
                                             eg_adp_is_3d_ext($row['filename']),
                                             eg_adp_compute_is_customer($pdo, $row['category_ids'] ?? '')) ? 1 : 0;
        }
        unset($row);
        // 組合圖（.iam）：哪幾列是「某個組合的零件」要收進組合那一列、不再平鋪一列
        // （使用者回報：組合的零件全部上傳會讓料號底下多出一堆附件，把真正要看的圖面淹掉）
        require_once __DIR__ . '/../common/part_assembly_lib.php';
        $asmMap = [];
        foreach ($data as $row) {
            $nm0 = (string)($row['original_name'] ?: $row['filename']);
            if (strtolower(pathinfo($nm0, PATHINFO_EXTENSION)) === 'iam') {
                $asmMap[(int)$row['id']] = eg_pasm_components($pdo, (int)$row['id']);
            }
        }
        $compOf = [];
        foreach ($asmMap as $aid => $comps) {
            foreach ($comps as $c) {
                // 只有「同一個料號底下」的零件才收起來；別的料號的零件在它自己的料號仍是獨立附件
                if ((int)$c['d_id'] === $dId) $compOf[(int)$c['id']] = $aid;
            }
        }
        // 相簿：哪些標籤要用九宮格檢視（逐標籤勾選，不寫死標籤名稱）＋這個料號目前有哪些相簿
        echo json_encode(['success'=>true,'data'=>$data,
                          'albums'=>pa_album_list($pdo, [$dId]),
                          'album_cat_ids'=>pa_album_cat_ids($pdo),
                          'can_album_edit'=>pa_album_can_edit($pdo, $uploadedById),
                          'assembly_map'=>$asmMap,
                          'component_of'=>$compOf], JSON_UNESCAPED_UNICODE);
        break;

    // ── 相簿：清單 ────────────────────────────────────────────────
    // 相簿只做系統內分組（NAS 不開子資料夾），詳見 src/common/photo_album_lib.php 開頭說明
    case 'album_list':
        $alDid = intval($_GET['d_id'] ?? $_POST['d_id'] ?? 0);
        if (!$alDid) { echo json_encode(['success'=>false,'message'=>'缺少料號 ID']); exit; }
        echo json_encode(['success'=>true,'albums'=>pa_album_list($pdo, [$alDid]),
                          'album_cat_ids'=>pa_album_cat_ids($pdo),
                          'can_album_edit'=>pa_album_can_edit($pdo, $uploadedById)], JSON_UNESCAPED_UNICODE);
        break;

    // ── 相簿：建立（可順便把已選的照片一起收進去）──────────────────
    case 'album_create':
        _paRequireAlbumEdit($pdo, $uploadedById);
        try {
            $acDid = intval($_POST['d_id'] ?? 0);
            $acCat = intval($_POST['category_id'] ?? 0);
            $newId = pa_album_create($pdo, $acDid, (string)($_POST['album_name'] ?? ''), ($acCat ?: null), $uploadedById, $uploadedByName);
            $ids   = json_decode((string)($_POST['attach_ids'] ?? '[]'), true);
            if (is_array($ids) && $ids) pa_album_assign($pdo, $newId, $ids);
            echo json_encode(['success'=>true,'id'=>$newId]);
        } catch (Throwable $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
        break;

    // ── 相簿：改名 ────────────────────────────────────────────────
    case 'album_rename':
        _paRequireAlbumEdit($pdo, $uploadedById);
        try {
            pa_album_rename($pdo, intval($_POST['album_id'] ?? 0), (string)($_POST['album_name'] ?? ''));
            echo json_encode(['success'=>true]);
        } catch (Throwable $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
        break;

    // ── 相簿：刪除（只解散分組，照片退回「未分相簿」，不刪檔）──────
    case 'album_delete':
        _paRequireAlbumEdit($pdo, $uploadedById);
        try {
            $moved = pa_album_delete($pdo, intval($_POST['album_id'] ?? 0));
            echo json_encode(['success'=>true,'moved'=>$moved]);
        } catch (Throwable $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
        break;

    // ── 相簿：把照片加入相簿／移出相簿（album_id 傳 0＝移出）────────
    case 'album_assign':
        _paRequireAlbumEdit($pdo, $uploadedById);
        try {
            $ids = json_decode((string)($_POST['attach_ids'] ?? '[]'), true);
            if (!is_array($ids)) $ids = [];
            $n = pa_album_assign($pdo, intval($_POST['album_id'] ?? 0), $ids);
            echo json_encode(['success'=>true,'moved'=>$n]);
        } catch (Throwable $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
        break;

    // ── 取得多個料號的最新附件（供列表顯示）─────────────────────
    case 'list_latest_for_parts':
        $dIds = json_decode($_POST['d_ids'] ?? '[]', true);
        if (!is_array($dIds) || empty($dIds)) { echo json_encode(['success'=>true,'data'=>[]]); exit; }
        $dIds = array_values(array_filter(array_map('intval', $dIds)));
        if (empty($dIds)) { echo json_encode(['success'=>true,'data'=>[]]); exit; }
        $ph = implode(',', array_fill(0, count($dIds), '?'));

        // 直接料號附件（JOIN user 取中文名稱）
        $pStmt = $pdo->prepare("SELECT pa.id,pa.d_id,'part' AS source,pa.filename,pa.original_name,pa.category_ids,pa.file_size,pa.uploaded_at,'' AS quote_no,
            COALESCE(u.user_cname, pa.uploaded_by) AS uploaded_by
            FROM part_attachments pa LEFT JOIN user u ON u.id = pa.uploaded_by_id
            WHERE pa.d_id IN ($ph) AND pa.deleted_at IS NULL ORDER BY pa.d_id, pa.uploaded_at DESC");
        $pStmt->execute($dIds);
        $allRows = $pStmt->fetchAll(PDO::FETCH_ASSOC);
        // 批圖編輯器檔案依分享範圍過濾（避免私人檔成為列表顯示的「最新附件」）
        $allRows = imgedit_filter_attachment_rows($pdo, $allRows, $uploadedById);
        // 工作檔（.egwork.json）與它配對的暫存輸出圖不是正式圖面，不可成為列表縮圖的「最新附件」
        $allRows = imgedit_strip_workfiles($allRows, $pdo);

        // 報價單附件：先取各 d_id 對應的 D_Setting_Id
        try {
            $dsMapStmt = $pdo->prepare("SELECT d_id, D_Setting_Id FROM d_setting WHERE d_id IN ($ph)");
            $dsMapStmt->execute($dIds);
            $dsMap = []; // d_id → D_Setting_Id
            foreach ($dsMapStmt->fetchAll(PDO::FETCH_ASSOC) as $dm) { $dsMap[$dm['d_id']] = $dm['D_Setting_Id']; }

            // 反向 map: D_Setting_Id → d_id
            $revMap = array_flip($dsMap);
            if (!empty($revMap)) {
                // ── 情況1：linked_parts 明確含此料號的 D_Setting_Id ──────────
                $orClauses = [];
                $qParams   = [];
                foreach ($revMap as $dsid => $did) {
                    $orClauses[] = "JSON_CONTAINS(a.linked_parts, ?)";
                    $qParams[]   = json_encode($dsid);
                }
                $qSql  = "SELECT a.id, a.filename, a.original_name, a.category_ids, a.file_size,
                          COALESCE(u.user_cname, a.uploaded_by) AS uploaded_by, a.uploaded_at, a.quote_no, a.linked_parts
                          FROM quotation_attachments a
                          LEFT JOIN user u ON u.id = CAST(a.uploaded_by AS UNSIGNED)
                          WHERE a.status = 'active' AND a.linked_parts IS NOT NULL AND (".implode(' OR ', $orClauses).")";
                $qRes  = $pdo->prepare($qSql);
                $qRes->execute($qParams);
                foreach ($qRes->fetchAll(PDO::FETCH_ASSOC) as $qr) {
                    $lp = json_decode($qr['linked_parts'], true) ?: [];
                    foreach ($lp as $lpId) {
                        if (isset($revMap[$lpId])) {
                            $allRows[] = [
                                'id'           => $qr['id'],
                                'd_id'         => $revMap[$lpId],
                                'source'       => 'quote',
                                'filename'     => $qr['filename'],
                                'original_name'=> $qr['original_name'],
                                'category_ids' => $qr['category_ids'],
                                'file_size'    => $qr['file_size'],
                                'uploaded_at'  => $qr['uploaded_at'],
                                'quote_no'     => $qr['quote_no'],
                            ];
                        }
                    }
                }

                // ── 情況2：linked_parts IS NULL = 此報價單全部料號 ──────────
                // 用 d_setting_d_id 直接對應，不需 JSON_CONTAINS
                $phDids = implode(',', array_fill(0, count($dIds), '?'));
                $nullSql = "SELECT a.id, a.filename, a.original_name, a.category_ids, a.file_size,
                            COALESCE(u.user_cname, a.uploaded_by) AS uploaded_by, a.uploaded_at, a.quote_no,
                            qi.d_setting_d_id AS matched_d_id
                            FROM quotation_attachments a
                            LEFT JOIN user u ON u.id = CAST(a.uploaded_by AS UNSIGNED)
                            JOIN quotation_list ql ON ql.quote_no = a.quote_no
                            JOIN quotation_item qi ON qi.quote_id = ql.quote_id
                                AND qi.d_setting_d_id IN ($phDids)
                            WHERE a.status = 'active' AND a.linked_parts IS NULL AND ql.pending_review = 0";
                $nullRes = $pdo->prepare($nullSql);
                $nullRes->execute($dIds);
                // 去除重複（同一附件對應多個料號時已用 joined d_setting_d_id 區分）
                $seenNull = [];
                foreach ($nullRes->fetchAll(PDO::FETCH_ASSOC) as $nr) {
                    $key = $nr['id'] . '_' . $nr['matched_d_id'];
                    if (isset($seenNull[$key])) continue;
                    $seenNull[$key] = true;
                    $allRows[] = [
                        'id'           => $nr['id'],
                        'd_id'         => (int)$nr['matched_d_id'],
                        'source'       => 'quote',
                        'filename'     => $nr['filename'],
                        'original_name'=> $nr['original_name'],
                        'category_ids' => $nr['category_ids'],
                        'file_size'    => $nr['file_size'],
                        'uploaded_at'  => $nr['uploaded_at'],
                        'quote_no'     => $nr['quote_no'],
                        'uploaded_by'  => $nr['uploaded_by'],
                    ];
                }
            }
        } catch (Exception $_e) { /* quotation tables might not exist */ }

        // 依 d_id + uploaded_at DESC 排序，分組
        usort($allRows, function($a, $b) {
            if ($a['d_id'] !== $b['d_id']) return $a['d_id'] - $b['d_id'];
            return strcmp($b['uploaded_at'], $a['uploaded_at']);
        });

        $grouped = [];
        foreach ($allRows as $row) { $grouped[$row['d_id']][] = $row; }

        // 計算總數（分兩表查）
        // 數量要跟上面過濾後的清單一致：批圖工作檔與它配對的暫存輸出圖都不算（見 imgedit_visibility.php）
        $cntPStmt = $pdo->prepare("SELECT d_id, COUNT(*) AS cnt FROM part_attachments pa
                                   WHERE pa.d_id IN ($ph) AND pa.deleted_at IS NULL AND " . imgedit_sql_not_draft('pa') . "
                                   GROUP BY pa.d_id");
        $cntPStmt->execute($dIds);
        $counts = [];
        foreach ($cntPStmt->fetchAll(PDO::FETCH_ASSOC) as $c) { $counts[$c['d_id']] = (int)$c['cnt']; }
        // 加上報價單附件數
        foreach ($grouped as $did => $files) {
            $qCnt = count(array_filter($files, function($f){ return $f['source'] === 'quote'; }));
            $counts[$did] = ($counts[$did] ?? 0) + $qCnt;
        }

        // 查各料號是否有報價單（不論有無附件，用 d_setting_d_id 比對）
        $quoteCounts = [];
        try {
            // pending_review=1 ＝「報價單快速轉移」頁尚待確認補件的匯入舊資料，還不是正式報價單，
            // 不排除的話畫面會出現「報價」按鈕、點開卻是空的（使用者回報）
            $qiCntStmt = $pdo->prepare("SELECT qi.d_setting_d_id, COUNT(DISTINCT qi.quote_id) AS cnt
                                        FROM quotation_item qi
                                        JOIN quotation_list ql ON ql.quote_id = qi.quote_id
                                        WHERE qi.d_setting_d_id IN ($ph) AND ql.pending_review = 0
                                        GROUP BY qi.d_setting_d_id");
            $qiCntStmt->execute($dIds);
            foreach ($qiCntStmt->fetchAll(PDO::FETCH_ASSOC) as $qc) { $quoteCounts[(int)$qc['d_setting_d_id']] = (int)$qc['cnt']; }
        } catch (Exception $_e) {}

        // url_base 目前已無消費端（前端一律用每筆的 url），保留欄位避免動到未知呼叫端；
        // 每一筆檔案的 url 已改走下載 API，不再依賴這個前綴
        $urlDir  = getPartAttachUrlDir($pdo);
        $qDlBase = '../../src/store/Quotation_File_API.php';
        $result  = [];
        foreach ($grouped as $did => $files) {
            // 加 URL
            foreach ($files as &$f) {
                if ($f['source'] === 'part') {
                    $f['url'] = PART_ATTACH_DL . '?action=download&id=' . (int)$f['id'];   // 同上，走 API 不直連
                } else {
                    $f['url'] = $qDlBase . '?action=download&quote_no=' . urlencode($f['quote_no']) . '&filename=' . urlencode($f['filename']);
                }
            }
            unset($f);
            $result[$did] = [
                'latest'    => $files,
                'total'     => $counts[$did] ?? count($files),
                'url_base'  => rtrim($urlDir,'/') . '/' . $did . '/',
                'has_quote' => isset($quoteCounts[$did]) && $quoteCounts[$did] > 0,
            ];
        }
        // 有報價但無附件的料號也加入結果（供前端顯示報價按鈕）
        foreach ($dIds as $did) {
            if (!isset($result[$did]) && isset($quoteCounts[$did]) && $quoteCounts[$did] > 0) {
                $result[$did] = [
                    'latest'    => [],
                    'total'     => 0,
                    'url_base'  => rtrim($urlDir,'/') . '/' . $did . '/',
                    'has_quote' => true,
                ];
            }
        }
        echo json_encode(['success'=>true,'data'=>$result]);
        break;

    // ── 取得報價單摘要（for 料號附件瀏覽器的報價模式）────────────────
    case 'get_quote_summaries':
        if (!_paQuotCanView($pdo)) { echo json_encode(['success'=>true,'data'=>[]]); exit; }
        $quoteNos = json_decode($_POST['quote_nos'] ?? '[]', true);
        $dId = intval($_POST['d_id'] ?? 0);
        $partNo = trim($_POST['part_no'] ?? '');   // 文字料號（bom_viewer 用；一料號可對多客戶 d_id）
        if (!is_array($quoteNos)) $quoteNos = [];
        $quoteNos = array_values(array_unique(array_filter(array_map('trim', $quoteNos))));
        // 解析要過濾的整數 d_id 清單：優先 part_no（可多筆，跨客戶），否則單一 d_id
        $dIds = []; $ownDids = []; $bindLabelByDid = [];
        // 歸戶一律走 part_scope_lib（唯一實作）：用料號文字會把同名的別家主檔
        // （不同客戶／版次）一起撈進來＝報價混在一起，這是使用者 2026-08-28 回報的問題。
        // 呼叫端有 pk（d_setting.d_id）就傳 pk；只有文字時由 lib 挑最新一筆。
        $pkIn = intval($_POST['pk'] ?? 0) ?: $dId;
        if ($partNo !== '' || $pkIn > 0) {
            try {
                require_once __DIR__ . '/../common/part_scope_lib.php';
                $scope          = eg_part_scope_resolve($pdo, $pkIn, $partNo);
                $ownDids        = $scope['pk'] > 0 ? [$scope['pk']] : [];
                $dIds           = $scope['dids'];
                $bindLabelByDid = $scope['bind_label_by_did'];
            } catch(Throwable $_e) {
                if ($pkIn > 0) { $dIds = [$pkIn]; $ownDids = [$pkIn]; }
            }
        }
        // 有 d_id 就一律併入「此料號所有報價單號」（不只在 quote_nos 為空時）：
        // 料號附件跳窗傳進來的 quote_nos 只含「有附件檔的報價單」，
        // 沒有附件的正式報價單（例：快速轉移轉正的 OP1150601001）會整張漏掉。
        if (!empty($dIds)) {
            try {
                $phD = implode(',', array_fill(0, count($dIds), '?'));
                // pending_review=1 是「報價單快速轉移」頁尚待確認補件的匯入舊資料，還不是正式報價單，
                // 確認轉正之後才該出現在料號的報價紀錄裡
                $qnStmt = $pdo->prepare("SELECT DISTINCT ql.quote_no FROM quotation_item qi JOIN quotation_list ql ON ql.quote_id = qi.quote_id WHERE qi.d_setting_d_id IN ($phD) AND ql.pending_review = 0");
                $qnStmt->execute($dIds);
                $quoteNos = array_values(array_unique(array_merge($quoteNos, $qnStmt->fetchAll(PDO::FETCH_COLUMN))));
            } catch(Throwable $e) {}
        }
        if (empty($quoteNos)) { echo json_encode(['success'=>true,'data'=>[]]); exit; }
        try {
            $phQ = implode(',', array_fill(0, count($quoteNos), '?'));
            // 本單備註欄位不存在時先補（只在這裡讀，不能因欄位缺少讓整個報價分頁失敗）
            try {
                if (!$pdo->query("SHOW COLUMNS FROM quotation_list LIKE 'internal_note'")->fetch()) {
                    $pdo->exec("ALTER TABLE quotation_list ADD COLUMN internal_note VARCHAR(500) NULL COMMENT '本單備註(不列印,可搜尋)' AFTER note");
                }
            } catch (Throwable $_e) {}
            // 報價單主資料
            $qlStmt = $pdo->prepare("SELECT ql.quote_no, ql.quote_date, ql.client_name,
                    ql.total_amount, ql.valid_until AS valid_date,
                    COALESCE(u.user_cname, ql.updated_by) AS handler_name,
                    ql.note AS quote_note, ql.internal_note AS internal_note
                FROM quotation_list ql
                LEFT JOIN user u ON u.id = ql.updated_by
                WHERE ql.quote_no IN ($phQ) AND ql.pending_review = 0
                ORDER BY ql.quote_date DESC, ql.quote_no DESC");
            $qlStmt->execute($quoteNos);
            $headers = [];
            foreach ($qlStmt->fetchAll(PDO::FETCH_ASSOC) as $h) { $headers[$h['quote_no']] = $h; }

            // 報價品項（含製程，依 d_id 過濾；part_no 模式可多個 d_id）
            $dFilter = !empty($dIds) ? ("AND qi.d_setting_d_id IN (" . implode(',', array_fill(0, count($dIds), '?')) . ")") : "";
            $qiStmt = $pdo->prepare("SELECT qi.item_id, qi.quote_id, ql2.quote_no, qi.product_id, qi.d_setting_d_id,
                    qi.specification, qi.quantity, qi.unit, qi.unit_price, qi.is_tiered,
                    qi.process_group_type, qi.process_notes,
                    GROUP_CONCAT(
                        CASE WHEN pn.ProcessName IS NOT NULL
                        THEN CONCAT(pn.ProcessName, CHAR(9), COALESCE(qipm.note, ''))
                        ELSE NULL END
                        ORDER BY qipm.id SEPARATOR '|||'
                    ) AS process_list
                FROM quotation_item qi
                JOIN quotation_list ql2 ON ql2.quote_id = qi.quote_id AND ql2.quote_no IN ($phQ)
                LEFT JOIN quotation_item_process_map qipm ON qipm.quotation_item_id = qi.item_id
                LEFT JOIN process_no pn ON pn.ProcessNo = qipm.process_no
                $dFilter
                GROUP BY qi.item_id
                ORDER BY qi.item_id");
            $qiParams = $quoteNos;
            if (!empty($dIds)) $qiParams = array_merge($qiParams, $dIds);
            $qiStmt->execute($qiParams);
            $items = []; $qnoDids = [];
            foreach ($qiStmt->fetchAll(PDO::FETCH_ASSOC) as $it) {
                $it['processes'] = [];
                if ($it['process_list']) {
                    foreach (explode('|||', $it['process_list']) as $pstr) {
                        $parts = explode("\t", $pstr, 2);
                        $it['processes'][] = ['name' => $parts[0], 'note' => trim($parts[1] ?? '')];
                    }
                }
                unset($it['process_list']);
                $qnoDids[$it['quote_no']][] = (int)$it['d_setting_d_id'];
                unset($it['d_setting_d_id']);
                $items[$it['quote_no']][] = $it;
            }
            // 這張報價單的品項是否「只透過綁定料號才對得上」，供前端標示來源用
            $quoteBindLabel = [];
            if ($bindLabelByDid) {
                foreach ($qnoDids as $qno => $dl) {
                    if (array_intersect($dl, $ownDids)) continue;
                    foreach ($dl as $d0) { if (isset($bindLabelByDid[$d0])) { $quoteBindLabel[$qno] = $bindLabelByDid[$d0]; break; } }
                }
            }

            // 批次查 process_notes sub-tag 名稱
            $allSubTagIds = [];
            foreach ($items as &$qItems) {
                foreach ($qItems as &$it2) {
                    if ($it2['process_notes']) {
                        foreach (array_filter(array_map('intval', explode(',', $it2['process_notes']))) as $sid) {
                            $allSubTagIds[$sid] = true;
                        }
                    }
                }
            }
            unset($it2, $qItems);
            $subTagNames = [];
            if (!empty($allSubTagIds)) {
                $phSt = implode(',', array_fill(0, count($allSubTagIds), '?'));
                try {
                    $stStmt = $pdo->prepare("SELECT sub_tag_id, sub_tag_name FROM quotation_process_sub_tag WHERE sub_tag_id IN ($phSt)");
                    $stStmt->execute(array_keys($allSubTagIds));
                    foreach ($stStmt->fetchAll(PDO::FETCH_ASSOC) as $st) { $subTagNames[(int)$st['sub_tag_id']] = $st['sub_tag_name']; }
                } catch(Throwable $_e) {}
            }
            foreach ($items as &$qItems) {
                foreach ($qItems as &$it2) {
                    $it2['subtags'] = [];
                    if ($it2['process_notes']) {
                        foreach (array_filter(array_map('intval', explode(',', $it2['process_notes']))) as $sid) {
                            if (isset($subTagNames[$sid])) $it2['subtags'][] = $subTagNames[$sid];
                        }
                    }
                }
            }
            unset($it2, $qItems);

            // 階梯報價的各階數量區間與單價（前端報價分頁要逐階列出，只印「(階梯)」＝看不到數量也看不到單價）
            $tieredIds = [];
            foreach ($items as $qItems) { foreach ($qItems as $itT) { if (!empty($itT['is_tiered'])) $tieredIds[] = (int)$itT['item_id']; } }
            $tierByItemId = [];
            if ($tieredIds) {
                try {
                    $phT   = implode(',', array_fill(0, count($tieredIds), '?'));
                    $tStmt = $pdo->prepare("SELECT item_id, qty_min, qty_max, unit_price, tolerance_value, tolerance_unit, tolerance_note
                        FROM quotation_item_tier WHERE item_id IN ($phT) ORDER BY item_id, sort_order, qty_min");
                    $tStmt->execute($tieredIds);
                    foreach ($tStmt->fetchAll(PDO::FETCH_ASSOC) as $t) { $tierByItemId[(int)$t['item_id']][] = $t; }
                } catch (Throwable $_e) {}
            }
            foreach ($items as &$qItems) {
                foreach ($qItems as &$it4) { $it4['tiers'] = !empty($it4['is_tiered']) ? ($tierByItemId[(int)$it4['item_id']] ?? []) : []; }
            }
            unset($it4, $qItems);

            // 品項是否已轉訂單（OP轉訂單）：報價資料分頁要合併顯示報價/訂單，已轉者改依訂單排序、
            // 並在下方一併顯示訂單資料與訂單附件（見 bom_viewer.php renderQuoteTab/showQuoteDetail）
            $allItemIds = [];
            foreach ($items as $qItems) foreach ($qItems as $it3) $allItemIds[] = (int)$it3['item_id'];
            $orderByItemId = [];
            if ($allItemIds) {
                try {
                    $phI = implode(',', array_fill(0, count($allItemIds), '?'));
                    $ordStmt = $pdo->prepare("SELECT quote_item_id, Order_id, Order_oo, Order_date, Delivery_date, Qty, unit_price
                        FROM order_track WHERE quote_item_id IN ($phI)
                        ORDER BY (parent_order_id IS NULL) DESC, Order_id ASC");
                    $ordStmt->execute($allItemIds);
                    foreach ($ordStmt->fetchAll(PDO::FETCH_ASSOC) as $o) {
                        $qiid = (int)$o['quote_item_id'];
                        if (!isset($orderByItemId[$qiid])) $orderByItemId[$qiid] = $o; // 每個報價品項只取第一筆(根批次)
                    }
                } catch (Throwable $_e) {}
            }
            // 批次撈這些訂單的正式附件（共用 quotation_file_categories 類別表）
            $orderIds = array_values(array_unique(array_map(fn($o) => (int)$o['Order_id'], $orderByItemId)));
            $orderAttachByOrderId = [];
            if ($orderIds) {
                try {
                    $phO = implode(',', array_fill(0, count($orderIds), '?'));
                    $oaStmt = $pdo->prepare("SELECT id, order_id, filename, original_name, category_ids, file_size, uploaded_at
                        FROM order_attachments WHERE status='active' AND order_id IN ($phO)");
                    $oaStmt->execute($orderIds);
                    $catMap2 = [];
                    foreach ($pdo->query("SELECT id, category_name FROM quotation_file_categories WHERE is_active=1")->fetchAll(PDO::FETCH_ASSOC) as $c) {
                        $catMap2[(int)$c['id']] = $c['category_name'];
                    }
                    foreach ($oaStmt->fetchAll(PDO::FETCH_ASSOC) as $oa) {
                        $ext = strtolower(pathinfo($oa['filename'], PATHINFO_EXTENSION));
                        $catNames = [];
                        foreach (array_filter(explode(',', (string)$oa['category_ids'])) as $cid) {
                            if (isset($catMap2[(int)$cid])) $catNames[] = $catMap2[(int)$cid];
                        }
                        $orderAttachByOrderId[(int)$oa['order_id']][] = [
                            'id'             => (int)$oa['id'],
                            'display_name'   => $oa['original_name'] ?: $oa['filename'],
                            'url'            => '../../src/store/Order_Attachment_API.php?action=download&id=' . (int)$oa['id'],
                            'ext'            => $ext,
                            'file_size'      => $oa['file_size'] ?: '',
                            'uploaded_at'    => substr($oa['uploaded_at'] ?: '', 0, 16),
                            'category_names' => $catNames,
                        ];
                    }
                } catch (Throwable $_e) {}
            }
            foreach ($items as $qno => &$qItems) {
                foreach ($qItems as &$it4) {
                    $ord = $orderByItemId[(int)$it4['item_id']] ?? null;
                    if ($ord) {
                        $it4['order_oo']          = $ord['Order_oo'];
                        $it4['order_date']        = $ord['Order_date'];
                        $it4['order_delivery']    = $ord['Delivery_date'];
                        $it4['order_qty']         = $ord['Qty'];
                        $it4['order_unit_price']  = $ord['unit_price'];
                        $it4['order_attachments'] = $orderAttachByOrderId[(int)$ord['Order_id']] ?? [];
                    }
                }
            }
            unset($qItems, $it4);

            $result = [];
            foreach ($headers as $qno => $h) {
                $result[$qno] = $h;
                $result[$qno]['items'] = $items[$qno] ?? [];
                $result[$qno]['bind_from'] = $quoteBindLabel[$qno] ?? null;
                // 這張報價單只要有任一品項已轉訂單，就取「最早轉的那筆」訂單日期供列表排序用
                $ordDates = [];
                foreach ($result[$qno]['items'] as $it5) { if (!empty($it5['order_date'])) $ordDates[] = $it5['order_date']; }
                $result[$qno]['order_date'] = $ordDates ? min($ordDates) : null;
            }
            echo json_encode(['success'=>true,'data'=>$result]);
        } catch(Throwable $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
        break;

    // ── 製程標籤候選（此料號訂單有過的加工項目＋此料號已經打過的）──────
    // 唯一實作在 dwg_change_lib.php，這裡只是端點；不列全公司製程主檔（使用者拍板 2026-08-20）
    case 'process_dict':   // 製程大類／小類字典（附件製程標籤選擇器與料號清單篩選共用）
        require_once __DIR__ . '/../common/attach_proc_lib.php';
        echo json_encode(['success'=>true,'types'=>eg_apc_dict($pdo)], JSON_UNESCAPED_UNICODE);
        break;

    case 'process_combo_list':
        require_once __DIR__ . '/../common/attach_proc_lib.php';
        echo json_encode(['success'=>true,'combos'=>eg_apc_combo_list($pdo),'uid'=>$uploadedById], JSON_UNESCAPED_UNICODE);
        break;
    case 'process_combo_save':
        require_once __DIR__ . '/../common/attach_proc_lib.php';
        list($okc,$msgc) = eg_apc_combo_save($pdo, (string)($_POST['name'] ?? ''), isset($_POST['variants']) ? ['variants' => json_decode((string)$_POST['variants'], true)] : $_POST['variants'] ?? ($_POST['procs'] ?? ($_POST['items'] ?? '[]')), $uploadedById, intval($_POST['id'] ?? 0));
        echo json_encode(['success'=>$okc,'message'=>$msgc,'combos'=>eg_apc_combo_list($pdo),'uid'=>$uploadedById], JSON_UNESCAPED_UNICODE);
        break;
    case 'process_combo_del':
        require_once __DIR__ . '/../common/attach_proc_lib.php';
        list($okc,$msgc) = eg_apc_combo_del($pdo, intval($_POST['id'] ?? 0), $uploadedById);
        echo json_encode(['success'=>$okc,'message'=>$msgc,'combos'=>eg_apc_combo_list($pdo),'uid'=>$uploadedById], JSON_UNESCAPED_UNICODE);
        break;

    case 'process_candidates':
        $pcDid = (int)($_GET['d_id'] ?? $_POST['d_id'] ?? 0);
        if ($pcDid <= 0) { echo json_encode(['success'=>false,'message'=>'缺少料號 ID']); exit; }
        echo json_encode(['success'=>true,'items'=>dwg_process_candidates($pdo, $pcDid)], JSON_UNESCAPED_UNICODE);
        break;

    // ── 更新附件 meta ─────────────────────────────────────────────
    case 'update_meta':
        $id      = intval($_POST['id'] ?? 0);
        $catIds  = trim($_POST['category_ids']   ?? '') ?: null;
        $tagVals = trim($_POST['tag_var_values'] ?? '') ?: null;
        // 同上：版次 "0" 是合法值，禁用 ?: null
        $note    = (trim($_POST['note']     ?? '') !== '') ? trim($_POST['note'])     : null;
        $revision = (trim($_POST['revision'] ?? '') !== '') ? trim($_POST['revision']) : null;
        // 製程標籤：比照 issue_stamp_date，沒送這個欄位＝這次不動它
        $hasProc = array_key_exists('process_tag', $_POST);
        $mProc   = $hasProc ? trim((string)$_POST['process_tag']) : '';
        // 新版製程大類／小類（JSON，可為空陣列＝清除）：有送就以它為準，process_tag 自動寫成摘要文字
        $mProcSel = null;
        if (array_key_exists('process_sel', $_POST)) {
            require_once __DIR__ . '/../common/attach_proc_lib.php';
            $mProcSel = eg_apc_parse($pdo, $_POST['process_sel']);
            $mProc = eg_apc_summary($mProcSel);
            $hasProc = true;
        }
        if ($hasProc && mb_strlen($mProc, 'UTF-8') > 100) { echo json_encode(['success'=>false,'message'=>'製程標籤最多 100 個字']); exit; }
        if (!$id) { echo json_encode(['success'=>false,'message'=>'缺少 ID']); exit; }
        // 沒送 issue_stamp_date 這個欄位＝這次不動它（前端在欄位隱藏時就不送）。
        // 不可把「沒送」當成「清空」，否則使用者只是改個標籤，就把發行章日期洗掉而不自知。
        $hasIssue = array_key_exists('issue_stamp_date', $_POST);
        $mIssue   = $hasIssue ? trim((string)$_POST['issue_stamp_date']) : '';
        if ($hasIssue && $mIssue !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $mIssue)) {
            echo json_encode(['success'=>false,'message'=>'發行章日期格式錯誤（需 YYYY-MM-DD）']); exit;
        }
        // 附件日期（無發行章日期者自填）：沒送＝不動，送空字串＝清除
        $hasFileDate = array_key_exists('file_date', $_POST);
        $mFileDate   = $hasFileDate ? trim((string)$_POST['file_date']) : '';
        if ($hasFileDate && $mFileDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $mFileDate)) {
            echo json_encode(['success'=>false,'message'=>'附件日期格式錯誤（需 YYYY-MM-DD）']); exit;
        }
        $mCatIds = array_values(array_filter(array_map('intval', explode(',', (string)($_POST['category_ids'] ?? '')))));
        if (!$mCatIds) { echo json_encode(['success'=>false,'message'=>'請至少選擇一個附件類別標籤']); exit; }
        // 下載權限分類鎖定（唯一實作 attach_download_perm_lib）：若這次改標籤會牽動「客供／
        // 內部」這個分類本身，整次存檔一律擋下，需管理員先解鎖才能改——不可只擋分類那一截、
        // 其餘標籤照存，否則等於被拆成兩步繞過鎖定。
        require_once __DIR__ . '/../common/attach_download_perm_lib.php';
        $qCur = $pdo->prepare("SELECT dl_is_customer FROM part_attachments WHERE id=?");
        $qCur->execute([$id]);
        $curDlCust = $qCur->fetchColumn();
        $curDlCust = ($curDlCust === false || $curDlCust === null) ? null : (int)$curDlCust;
        $lockChk = eg_adp_check_classification_lock($pdo, (int)($_SESSION['id'] ?? 0), $curDlCust, $catIds);
        if (!$lockChk['ok']) { echo json_encode(['success'=>false,'message'=>$lockChk['msg'],'dl_locked'=>true]); exit; }
        if (dwg_needs_issue_date($pdo, $mCatIds)) {
            // 標籤是（或被改成）「自家出的圖」時一定要有日期；這次沒送就看資料庫原本有沒有
            $cur = $mIssue;
            if (!$hasIssue) {
                $q = $pdo->prepare("SELECT issue_stamp_date FROM part_attachments WHERE id=?");
                $q->execute([$id]); $cur = (string)$q->fetchColumn();
            }
            if ($cur === '') { echo json_encode(['success'=>false,'message'=>'此標籤屬於「自家出的圖」，請填發行章日期']); exit; }
        }
        // 綁定報價單／廠商：比照 issue_stamp_date，沒送這個欄位＝這次不動它
        // （標籤沒勾對應旗標時前端就不送，不可把「沒送」當成「清空」而把值洗掉）
        $hasQuote = array_key_exists('quote_no', $_POST);
        $hasMaker = array_key_exists('maker_no', $_POST);
        $mQuote = $mMaker = null;
        if ($hasQuote || $hasMaker) {
            $qd = $pdo->prepare("SELECT d_id FROM part_attachments WHERE id=?");
            $qd->execute([$id]);
            $mDId = (int)$qd->fetchColumn();
            try {
                if ($hasQuote) $mQuote = pal_check_quote_no($pdo, $mDId, (string)$_POST['quote_no']);
                if ($hasMaker) $mMaker = pal_check_maker_no($pdo, (string)$_POST['maker_no']);
            } catch (Exception $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); exit; }
        }
        $sets = ['category_ids=?','tag_var_values=?','note=?','revision=?','dl_is_customer=?'];
        $vals = [$catIds, $tagVals, $note, $revision, $lockChk['new_is_customer']];
        if ($hasIssue) { $sets[] = 'issue_stamp_date=?'; $vals[] = ($mIssue !== '' ? $mIssue : null); }
        if ($hasFileDate) { $sets[] = 'file_date=?'; $vals[] = ($mFileDate !== '' ? $mFileDate : null); }
        if ($hasProc)  { $sets[] = 'process_tag=?';      $vals[] = ($mProc  !== '' ? $mProc  : null); }
        if ($hasQuote) { $sets[] = 'quote_no=?';         $vals[] = $mQuote; }
        if ($hasMaker) { $sets[] = 'maker_no=?';         $vals[] = $mMaker; }
        $vals[] = $id;
        $pdo->prepare("UPDATE part_attachments SET " . implode(',', $sets) . " WHERE id=?")->execute($vals);
        if ($mProcSel !== null) { try { eg_apc_save($pdo, (int)$id, $mProcSel); } catch (Throwable $_ap) {} }
        $revUp = dwg_sync_part_rev_from_attach($pdo, (int)$id, $uploadedById, (string)$uploadedByName);
        echo json_encode(['success'=>true,'part_rev_updated'=>$revUp]);
        break;

    // ── 這個料號可以綁定的報價單清單（2026-09-08）────────────────────
    //   只列「這張報價單真的有這個料號」的，綁定才不會綁到不相干的單。
    //   純讀取，不卡報價查閱權限：這裡只回單號／日期／客戶，不含金額。
    case 'quote_candidates':
        $qcDId = intval($_GET['d_id'] ?? $_POST['d_id'] ?? 0);
        if (!$qcDId) { echo json_encode(['success'=>false,'message'=>'缺少料號 ID']); exit; }
        echo json_encode(['success'=>true,'data'=>pal_quote_candidates($pdo, $qcDId)]);
        break;

    // ── 圖面變更：表單用的下拉資料（製程／簽收人員）────────────────
    // 人員一律走 people_lib（人員列表鐵則：只列未在職者以外、標記長期請假、依職稱排序並顯示職稱）
    case 'dwg_lookups':
        try {
            $proc = $pdo->query("SELECT ProcessNo, ProcessName FROM process_no ORDER BY ProcessNo")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { $proc = []; }
        // 人員與部門清單走共用函式（與圖面變更紀錄頁的 lookups 同一支，避免只改到一邊）
        $lk = dwg_ack_lookup_data($pdo);
        echo json_encode(['success'=>true,'processes'=>$proc,
                          'people'=>$lk['people'],'departments'=>$lk['departments']], JSON_UNESCAPED_UNICODE);
        break;

    // ── 圖面變更：由附件上傳的自動判定產生一筆變更紀錄 ─────────────
    // 建立單號、檢驗標準整組複製新版次、簽收名單、通知全在 dwg_change_lib（與圖面變更紀錄頁同一套）
    case 'create_dwg_change':
        try {
            $aId = intval($_POST['attachment_id'] ?? 0);
            $st  = $pdo->prepare("SELECT id, d_id, original_name, issue_stamp_date FROM part_attachments WHERE id=? AND deleted_at IS NULL");
            $st->execute([$aId]);
            $att = $st->fetch(PDO::FETCH_ASSOC);
            if (!$att) throw new Exception('找不到這筆附件，可能已被刪除');
            // 廠內版次（＝發行章日期）：這次上傳的那張圖是「變更後」，往前找同範圍的前一版當「變更前」
            $pair = dwg_internal_rev_pair($pdo, (int)$att['d_id'], [], null, (int)$att['id']);
            $r = dwg_create_change($pdo, [
                'd_id'                  => (int)$att['d_id'],
                'summary'               => ($_POST['summary'] ?? ''),
                'detail'                => ($_POST['detail'] ?? ''),
                'rev_scope'             => ((($_POST['rev_scope'] ?? '') === 'internal') ? 'internal' : 'customer'),
                'old_revision'          => ($_POST['old_revision'] ?? ''),
                'new_revision'          => ($_POST['new_revision'] ?? ''),
                'int_old_revision'      => ($_POST['int_old_revision'] ?? ($pair['old_date'] ?? '')),
                'int_new_revision'      => ($_POST['int_new_revision'] ?? ($att['issue_stamp_date'] ?: '')),
                'create_source'         => 'attach',
                'change_date'           => ($att['issue_stamp_date'] ?: ''),   // 變更日＝發行章日期
                'source'                => ($_POST['source'] ?? ''),
                'customer_doc_no'       => ($_POST['customer_doc_no'] ?? ''),
                'from_process_no'       => ($_POST['from_process_no'] ?? ''),
                'ack_users'             => (array)($_POST['ack_users'] ?? []),
                'ack_depts'             => (array)($_POST['ack_depts'] ?? []),
                'created_by'            => $uploadedById,
                'trigger_attachment_id' => (int)$att['id'],
            ]);
            echo json_encode(['success'=>true,'id'=>$r['id'],'change_no'=>$r['change_no'],
                              'new_version_id'=>$r['new_version_id']], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
        break;

    // ── 圖面變更：「自動換圖記錄」（使用者要求）─────────────────────
    // 上傳當下按「否」也沒關係，之後隨時可以在料號附件頁按這顆按鈕：
    // 系統自動判定新舊圖、把料號/客戶/新舊發行日帶好建成**草稿**，前端再另開分頁讓使用者補完送出。
    // 判定與建立的唯一實作在 dwg_change_lib.php（禁止各頁自己 INSERT）。
    case 'auto_dwg_change':
        try {
            $aDid = intval($_POST['d_id'] ?? 0);
            $aAtt = intval($_POST['attachment_id'] ?? 0) ?: null;
            if ($aAtt) {
                $st = $pdo->prepare("SELECT d_id FROM part_attachments WHERE id=? AND deleted_at IS NULL");
                $st->execute([$aAtt]);
                $ad = $st->fetchColumn();
                if (!$ad) throw new Exception('找不到這筆附件，可能已被刪除');
                if (!$aDid) $aDid = (int)$ad;
            }
            $r = dwg_auto_draft_from_part($pdo, $aDid, $uploadedById, $aAtt);
            echo json_encode(['success'=>$r['ok'], 'id'=>$r['id'], 'change_no'=>$r['change_no'],
                              'existed'=>$r['existed'], 'message'=>$r['message']], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()], JSON_UNESCAPED_UNICODE); }
        break;

    // ── 圖面變更：「不需建立」（使用者要求 2026-09-14）──────────────
    // 自動偵測換圖建出來的草稿，這次其實不必登錄時按它。分兩步：
    //   confirm 空／0 → 只回報「找到哪一張草稿」，前端跳出確認視窗（要讓人看到單號與新舊發行日再決定）
    //   confirm=1     → 真的取消（整筆刪除並寫 audit_log）
    // 權限與刪除的唯一實作在 dwg_change_lib.php 的 dwg_cancel_perm()／dwg_cancel_auto_draft()，
    // 這裡只是端點；圖面變更紀錄頁那顆按鈕走的是同一支（鐵律4）。
    case 'cancel_dwg_change':
        try {
            $cDid = intval($_POST['d_id'] ?? 0);
            $cAtt = intval($_POST['attachment_id'] ?? 0) ?: null;
            $cId  = intval($_POST['change_id'] ?? 0);
            if (!$cId) {
                $draft = dwg_auto_draft_find($pdo, $cDid, $cAtt);
                if (!$draft) throw new Exception('這個料號目前沒有「系統自動建立、尚未送出」的圖面變更草稿。'
                                               . '（已經送出的正式紀錄不能用「不需建立」取消，請洽系統管理員）');
                $cId = (int)$draft['id'];
            } else {
                $st = $pdo->prepare("SELECT * FROM qc_drawing_change WHERE id=?");
                $st->execute([$cId]);
                $draft = $st->fetch(PDO::FETCH_ASSOC);
                if (!$draft) throw new Exception('查無此變更紀錄（可能已經被取消了）');
            }
            if (($_POST['confirm'] ?? '') !== '1') {
                // 只回報要取消哪一張，真正的權限與狀態把關在下面那條（confirm=1）同樣會再驗一次
                $perm = dwg_cancel_perm($pdo, $uploadedById);
                if (!$perm['can']) throw new Exception($perm['reason']);
                if (!dwg_is_auto_draft($draft)) throw new Exception('這一筆不是系統自動建立的草稿，不能用「不需建立」取消');
                echo json_encode(['success'=>true, 'confirm_needed'=>true, 'id'=>(int)$draft['id'],
                                  'change_no'=>(string)$draft['change_no'],
                                  'int_old_revision'=>$draft['int_old_revision'],
                                  'int_new_revision'=>$draft['int_new_revision'],
                                  'summary'=>(string)$draft['summary']], JSON_UNESCAPED_UNICODE);
                break;
            }
            $r = dwg_cancel_auto_draft($pdo, $cId, $uploadedById);
            echo json_encode(['success'=>true, 'id'=>$r['id'], 'change_no'=>$r['change_no'],
                              'message'=>$r['message']], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()], JSON_UNESCAPED_UNICODE); }
        break;

    // ── 料號版次異動紀錄（主檔「版次」旁邊那顆按鈕）────────────────
    case 'revision_log':
        try {
            $rDid = intval($_POST['d_id'] ?? 0);
            if ($rDid <= 0) throw new Exception('缺少料號');
            echo json_encode(['success'=>true, 'rows'=>dwg_revision_log_list($pdo, $rDid),
                              'part'=>dwg_part_info($pdo, $rDid)], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()], JSON_UNESCAPED_UNICODE); }
        break;

    // ── 刪除附件 ─────────────────────────────────────────────────
    case 'delete':
        $id  = intval($_POST['id'] ?? 0);
        if (!$id) { echo json_encode(['success'=>false,'message'=>'缺少 ID']); exit; }
        // 取刪除者中文名稱
        $deleterName = $uploadedByName;
        if ($uploadedById) {
            try {
                $cnQ = $pdo->prepare("SELECT user_cname FROM user WHERE id=? LIMIT 1");
                $cnQ->execute([$uploadedById]);
                $cn = $cnQ->fetchColumn();
                if ($cn) $deleterName = $cn;
            } catch(Exception $_e) {}
        }
        $pdo->prepare("UPDATE part_attachments SET deleted_at=NOW(), deleted_by=? WHERE id=? AND deleted_at IS NULL")
            ->execute([$deleterName, $id]);
        echo json_encode(['success'=>true]);
        break;

    // ── 列出軟刪除記錄（30天內）──────────────────────────────────
    case 'list_deleted':
        $dId = intval($_POST['d_id'] ?? 0);
        if (!$dId) { echo json_encode(['success'=>false,'message'=>'缺少 ID']); exit; }
        try {
            $dlStmt = $pdo->prepare("SELECT pa.id, pa.original_name, pa.filename, pa.category_ids,
                    pa.deleted_at, pa.deleted_by, pa.file_size, pa.note
                FROM part_attachments pa
                WHERE pa.d_id=? AND pa.deleted_at IS NOT NULL
                    AND pa.deleted_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                ORDER BY pa.deleted_at DESC");
            $dlStmt->execute([$dId]);
            $rows = $dlStmt->fetchAll(PDO::FETCH_ASSOC);
            // 補上類別名稱
            $cats = $pdo->query("SELECT id, category_name FROM quotation_file_categories WHERE is_active=1")->fetchAll(PDO::FETCH_KEY_PAIR);
            foreach ($rows as &$r) {
                $r['category_names'] = '';
                if ($r['category_ids']) {
                    $names = [];
                    foreach (explode(',', $r['category_ids']) as $cid) {
                        $cid = (int)trim($cid);
                        if ($cid && isset($cats[$cid])) $names[] = $cats[$cid];
                    }
                    $r['category_names'] = implode('、', $names);
                }
            }
            unset($r);
            echo json_encode(['success'=>true,'data'=>$rows]);
        } catch(Throwable $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
        break;

    // ── 還原軟刪除附件 ────────────────────────────────────────────
    case 'restore':
        $id  = intval($_POST['id'] ?? 0);
        $dId = intval($_POST['d_id'] ?? 0);
        if (!$id) { echo json_encode(['success'=>false,'message'=>'缺少 ID']); exit; }
        try {
            $pdo->prepare("UPDATE part_attachments SET deleted_at=NULL, deleted_by=NULL WHERE id=? AND d_id=? AND deleted_at IS NOT NULL AND deleted_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)")
                ->execute([$id, $dId]);
            echo json_encode(['success'=>true]);
        } catch(Throwable $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
        break;

    // ── 下載 / 預覽 ──────────────────────────────────────────────
    case 'download':
        $id = intval($_GET['id'] ?? 0);
        if (!$id) { http_response_code(404); exit; }
        $row = $pdo->prepare("SELECT filename, original_name, d_id, category_ids FROM part_attachments WHERE id=?");
        $row->execute([$id]);
        $rec = $row->fetch(PDO::FETCH_ASSOC);
        if (!$rec) { http_response_code(404); exit; }
        $base = getPartAttachBase($pdo);
        $fp   = rtrim($base,'/\\') . DIRECTORY_SEPARATOR . $rec['d_id'] . DIRECTORY_SEPARATOR . $rec['filename'];
        if (!file_exists($fp)) { http_response_code(404); exit; }
        $ext2 = strtolower(pathinfo($fp, PATHINFO_EXTENSION));
        // 下載權限（唯一實作 attach_download_perm_lib）：只擋真正的「另存/下載」（?dl=1），
        // 縮圖(thumb)與一般內嵌預覽（inline，不帶 dl）完全不受影響。
        if (!empty($_GET['thumb'])) {
            // 縮圖走下面既有邏輯，不經過下載權限（九宮格相簿預覽用，不是另存下載）
        } elseif (!empty($_GET['dl'])) {
            require_once __DIR__ . '/../common/attach_download_perm_lib.php';
            $gate = eg_adp_gate_download($pdo, (int)($_SESSION['id'] ?? 0), false, $rec['filename'], $rec['category_ids']);
            if (!$gate['ok']) { http_response_code(403); header('Content-Type: text/plain; charset=utf-8'); echo $gate['msg']; exit; }
        }
        // 縮圖（相簿九宮格用）：一張手機照片動輒數 MB，九張原圖一次載會卡住整個跳窗。
        // 產不出縮圖（非圖片檔／GD 讀不動）時直接落回原圖，不讓格子破圖。
        if (!empty($_GET['thumb'])) {
            $tw = intval($_GET['w'] ?? 400);
            $th = pa_thumb_make($fp, $tw ?: 400);
            if ($th) {
                header('Content-Type: ' . $th[1]);
                header('Content-Disposition: inline; filename="thumb.jpg"');
                header('Content-Length: ' . filesize($th[0]));
                header('Cache-Control: private, max-age=86400');
                readfile($th[0]);
                exit;
            }
        }
        $mime = match($ext2) {
            'pdf'  => 'application/pdf',
            'jpg','jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'gif'  => 'image/gif',
            'webp' => 'image/webp',
            default => 'application/octet-stream',
        };
        header('Content-Type: '.$mime);
        // inline 預覽／?dl=1 另存新檔（可用 dl_name 指定檔名）＋快取標頭，共用實作見 attach_lib
        require_once __DIR__ . '/../common/attach_lib.php';
        eg_attach_send_disposition($rec['original_name'] ?: $rec['filename']);
        header('Content-Length: '.filesize($fp));
        // 批圖編輯器 2× 輸出的 PNG 可達 40MB 以上：Apache 的 php.ini 開著 zlib.output_compression，
        // 透過壓縮輸出處理器 readfile 這種大檔會 Fatal（"Cannot use output buffering in output buffering
        // display handlers"），瀏覽器就只看到「圖檔載入失敗」。圖檔／PDF 本身已壓縮，關掉壓縮不吃虧。
        @ini_set('zlib.output_compression', '0');
        while (ob_get_level() > 0) { @ob_end_clean(); }
        readfile($fp);
        exit;

    // ── DWG 預覽（轉成 PDF 給瀏覽器內嵌，唯一轉檔實作見 dwg_preview_lib）────
    case 'preview_dwg':
        $id = intval($_GET['id'] ?? 0);
        if (!$id) { http_response_code(404); exit; }
        $row = $pdo->prepare("SELECT filename, original_name, d_id FROM part_attachments WHERE id=?");
        $row->execute([$id]);
        $rec = $row->fetch(PDO::FETCH_ASSOC);
        if (!$rec) { http_response_code(404); exit; }
        $base = getPartAttachBase($pdo);
        $fp   = rtrim($base,'/\\') . DIRECTORY_SEPARATOR . $rec['d_id'] . DIRECTORY_SEPARATOR . $rec['filename'];
        if (!file_exists($fp) || strtolower(pathinfo($fp, PATHINFO_EXTENSION)) !== 'dwg') { http_response_code(404); exit; }
        require_once __DIR__ . '/../common/dwg_preview_lib.php';
        $pdfFp = eg_dwg_preview_pdf($pdo, $fp);
        if (!$pdfFp) { http_response_code(503); echo 'DWG 轉檔失敗或暫時無法使用'; exit; }
        require_once __DIR__ . '/../common/attach_lib.php';
        header('Content-Type: application/pdf');
        header('Cache-Control: private, max-age=300');
        eg_attach_send_disposition(pathinfo($rec['original_name'] ?: $rec['filename'], PATHINFO_FILENAME) . '.pdf');
        header('Content-Length: '.filesize($pdfFp));
        readfile($pdfFp);
        exit;

    // ── TIF/TIFF 預覽（瀏覽器讀不懂 TIFF，伺服器用 Imagick 轉成 PNG 內嵌；原檔不動）──
    case 'preview_tif':
        $id = intval($_GET['id'] ?? 0);
        if (!$id) { http_response_code(404); exit; }
        $row = $pdo->prepare("SELECT filename, d_id FROM part_attachments WHERE id=?");
        $row->execute([$id]);
        $rec = $row->fetch(PDO::FETCH_ASSOC);
        if (!$rec) { http_response_code(404); exit; }
        $base = getPartAttachBase($pdo);
        $fp   = rtrim($base,'/\\') . DIRECTORY_SEPARATOR . $rec['d_id'] . DIRECTORY_SEPARATOR . $rec['filename'];
        $extT = strtolower(pathinfo($fp, PATHINFO_EXTENSION));
        if (!is_file($fp) || !in_array($extT, ['tif','tiff'], true)) { http_response_code(404); exit; }
        if (!class_exists('Imagick')) { http_response_code(503); echo 'TIF 預覽暫時無法使用'; exit; }
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        require_once __DIR__ . '/../common/photo_album_lib.php';
        $cacheT = pa_thumb_cache_dir() . DIRECTORY_SEPARATOR . 'tifprev_' . md5($fp . '|' . (int)@filemtime($fp)) . '.png';
        if (!is_file($cacheT) || filesize($cacheT) < 1) {
            try {
                $im = new Imagick();
                $im->setResourceLimit(Imagick::RESOURCETYPE_MEMORY, 512 * 1024 * 1024);
                $im->readImage($fp . '[0]');          // 多頁 TIFF 只取第一頁
                $im->setImageBackgroundColor('white');
                $im->setImageAlphaChannel(Imagick::ALPHACHANNEL_REMOVE);
                $im->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
                if (max($im->getImageWidth(), $im->getImageHeight()) > 5000) {
                    $im->resizeImage(5000, 5000, Imagick::FILTER_LANCZOS, 1, true);
                }
                $im->setImageFormat('png');
                $tmpT = $cacheT . '.' . getmypid() . '.tmp';
                $im->writeImage($tmpT);
                $im->clear();
                @rename($tmpT, $cacheT);
            } catch (Throwable $e) { http_response_code(503); echo 'TIF 轉檔失敗'; exit; }
        }
        header('Content-Type: image/png');
        header('Cache-Control: private, max-age=300');
        header('Content-Length: ' . filesize($cacheT));
        @ini_set('zlib.output_compression', '0');
        while (ob_get_level() > 0) { @ob_end_clean(); }
        readfile($cacheT);
        exit;

    // ── IPT/X_T 預覽（轉成 STEP 給既有 3D 檢視器用，唯一轉檔實作見 inventor_preview_lib）─
    case 'preview_3d':
        $id = intval($_GET['id'] ?? 0);
        if (!$id) { http_response_code(404); exit; }
        $row = $pdo->prepare("SELECT filename, original_name, d_id FROM part_attachments WHERE id=?");
        $row->execute([$id]);
        $rec = $row->fetch(PDO::FETCH_ASSOC);
        if (!$rec) { http_response_code(404); exit; }
        $base = getPartAttachBase($pdo);
        $fp   = rtrim($base,'/\\') . DIRECTORY_SEPARATOR . $rec['d_id'] . DIRECTORY_SEPARATOR . $rec['filename'];
        $ext3d = strtolower(pathinfo($fp, PATHINFO_EXTENSION));
        if (!file_exists($fp) || !in_array($ext3d, ['ipt','x_t','iam'], true)) { http_response_code(404); exit; }
        require_once __DIR__ . '/../common/inventor_preview_lib.php';
        // ★ 轉檔要 9~10 秒，而 PHP 的 session 檔在整個請求期間是鎖住的——不先放掉鎖，
        //   同一個使用者在轉檔期間的**每一個**其他請求（清單、搜尋、存檔…）都會被卡住，
        //   畫面看起來就像整頁當掉（實測搜尋一直停在「搜尋中…」）。權限已經檢查完了，
        //   後面用不到 session，這裡直接關掉寫入鎖。
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $comp3d = ($ext3d === 'iam') ? partInventorCompanions($pdo, (int)$rec['d_id'], $fp, $id) : [];
        $stepFp = eg_inventor_preview_step($pdo, $fp, $comp3d, (string)($rec['original_name'] ?: ''));
        if (!$stepFp) { http_response_code(503); echo 'IPT/X_T/IAM 轉檔失敗或暫時無法使用'; exit; }
        require_once __DIR__ . '/../common/attach_lib.php';
        header('Content-Type: application/step');
        header('Cache-Control: private, max-age=300');
        eg_attach_send_disposition(pathinfo($rec['original_name'] ?: $rec['filename'], PATHINFO_FILENAME) . '.stp');
        header('Content-Length: '.filesize($stepFp));
        readfile($stepFp);
        exit;

    // ── 組合檔（.iam）的零件解析狀況：畫面用來標示「組合不完整、缺哪幾個零件檔」──
    // 刻意在模型載入完成之後才由前端呼叫：那時 STEP 必定已經轉好進快取，這裡只是把
    // 轉檔當下記下來的參照報告讀回來，不會再叫一次 Inventor（轉一次要 9~10 秒）。
    case 'assembly_info':
        header('Content-Type: application/json; charset=utf-8');
        $id = intval($_GET['id'] ?? 0);
        if (!$id) { echo json_encode(['success'=>false,'message'=>'缺少附件 ID']); exit; }
        $row = $pdo->prepare("SELECT filename, original_name, d_id FROM part_attachments WHERE id=? AND deleted_at IS NULL");
        $row->execute([$id]);
        $rec = $row->fetch(PDO::FETCH_ASSOC);
        if (!$rec) { echo json_encode(['success'=>false,'message'=>'找不到附件']); exit; }
        $fp = rtrim(getPartAttachBase($pdo),'/\\') . DIRECTORY_SEPARATOR . $rec['d_id'] . DIRECTORY_SEPARATOR . $rec['filename'];
        if (strtolower(pathinfo($fp, PATHINFO_EXTENSION)) !== 'iam') { echo json_encode(['success'=>true,'is_assembly'=>false]); exit; }
        require_once __DIR__ . '/../common/inventor_preview_lib.php';
        // ★ 轉檔要 9~10 秒，而 PHP 的 session 檔在整個請求期間是鎖住的——不先放掉鎖，
        //   同一個使用者在轉檔期間的**每一個**其他請求（清單、搜尋、存檔…）都會被卡住，
        //   畫面看起來就像整頁當掉（實測搜尋一直停在「搜尋中…」）。權限已經檢查完了，
        //   後面用不到 session，這裡直接關掉寫入鎖。
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $cmp  = partInventorCompanions($pdo, (int)$rec['d_id'], $fp, $id);
        $stp  = eg_inventor_preview_step($pdo, $fp, $cmp, (string)($rec['original_name'] ?: ''));
        $info = eg_inventor_preview_step_info($stp) ?: [];
        echo json_encode([
            'success'    => true,
            'is_assembly'=> true,
            'refs'       => array_values($info['refs'] ?? []),
            'missing'    => array_values($info['missing'] ?? []),
            'occurrence' => (int)($info['occurrence'] ?? 0),
            'faces'      => (int)($info['solid_faces'] ?? 0),
            'supplied'   => array_keys($cmp),
        ], JSON_UNESCAPED_UNICODE);
        exit;

    // ── 組合圖零件關聯（只建關聯不複製檔，唯一實作見 part_assembly_lib.php）──────
    // 使用者的實際情況：很多零件本來就是獨立料號、早就各自上傳過了，甚至自己也已經
    // 設定成整組；不該為了組合再上傳一次。所以這裡做的是「指過去」不是「複製一份」。
    case 'assembly_components':   // 這個組合目前關聯了哪些零件（含來自別的料號的）
        header('Content-Type: application/json; charset=utf-8');
        require_once __DIR__ . '/../common/part_assembly_lib.php';
        $aid = intval($_GET['assembly_id'] ?? $_POST['assembly_id'] ?? 0);
        echo json_encode(['success'=>true,'data'=>eg_pasm_components($pdo, $aid)], JSON_UNESCAPED_UNICODE);
        exit;

    case 'assembly_candidates':   // 依「缺少的檔名」到全站找同名既有附件當候選
        header('Content-Type: application/json; charset=utf-8');
        require_once __DIR__ . '/../common/part_assembly_lib.php';
        $names = json_decode((string)($_POST['names'] ?? $_GET['names'] ?? '[]'), true);
        if (!is_array($names)) $names = [];
        echo json_encode(['success'=>true,'data'=>eg_pasm_find_candidates($pdo, $names)], JSON_UNESCAPED_UNICODE);
        exit;

    // ── 上傳 Pack and Go 的 ZIP：一次把組合檔與全部零件收進來，清單上只多一列 ──────
    // 使用者拍板「兩種都做」：這是其一（另一種是前端一次多選檔案，走既有的 upload）。
    // Pack and Go 會自動把組合用到的檔案全部抓齊，現場只要選一個 ZIP，不會漏傳。
    case 'upload_assembly_zip':
        header('Content-Type: application/json; charset=utf-8');
        $dId = intval($_POST['d_id'] ?? 0);
        $catIds = trim((string)($_POST['category_ids'] ?? ''));
        if (!$dId)    { echo json_encode(['success'=>false,'message'=>'缺少料號 ID']); exit; }
        if (!$catIds) { echo json_encode(['success'=>false,'message'=>'請至少選擇一個附件類別標籤']); exit; }   // 鐵律8 附件標籤
        if (!class_exists('ZipArchive')) { echo json_encode(['success'=>false,'message'=>'伺服器未啟用 ZIP 支援，請改用「一次選多個檔」上傳']); exit; }
        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) { echo json_encode(['success'=>false,'message'=>'上傳失敗']); exit; }
        if (strtolower(pathinfo(basename($_FILES['file']['name']), PATHINFO_EXTENSION)) !== 'zip') {
            echo json_encode(['success'=>false,'message'=>'請選擇 Inventor「Pack and Go」打包出來的 ZIP']); exit;
        }
        $base = getPartAttachBase($pdo);
        if (!$base) { echo json_encode(['success'=>false,'message'=>'尚未設定儲存路徑']); exit; }
        $dir = rtrim($base, '/\\') . DIRECTORY_SEPARATOR . $dId . DIRECTORY_SEPARATOR;
        if (!is_dir($dir) && !mkdir($dir, 0777, true)) { echo json_encode(['success'=>false,'message'=>'無法建立目錄']); exit; }
        require_once __DIR__ . '/../common/part_assembly_lib.php';
        require_once __DIR__ . '/../common/inventor_preview_lib.php';

        $zip = new ZipArchive();
        if ($zip->open($_FILES['file']['tmp_name']) !== true) { echo json_encode(['success'=>false,'message'=>'ZIP 讀取失敗']); exit; }
        // 只收 .iam/.ipt；Pack and Go 會一併打包 OldVersions、工程圖等用不到的東西，一律略過
        $picked = [];   // 原始檔名 => 解壓後的暫存路徑
        $tmpDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'eg_asmzip_' . bin2hex(random_bytes(6));
        @mkdir($tmpDir, 0777, true);
        for ($zi = 0; $zi < $zip->numFiles; $zi++) {
            $st0 = $zip->statIndex($zi);
            if (!$st0 || substr($st0['name'], -1) === '/') continue;
            $bn  = eg_inventor_safe_basename(basename(str_replace('\\', '/', $st0['name'])));
            $ex0 = strtolower(pathinfo($bn, PATHINFO_EXTENSION));
            if (!in_array($ex0, EG_INVENTOR_COMPONENT_EXTS, true)) continue;
            if (stripos(str_replace('\\', '/', $st0['name']), 'OldVersions/') !== false) continue;   // 舊版備份資料夾
            if (isset($picked[$bn])) continue;
            $dst = $tmpDir . DIRECTORY_SEPARATOR . $bn;
            $src = $zip->getStream($st0['name']);
            if (!$src) continue;
            $fh = @fopen($dst, 'wb');
            if ($fh) { stream_copy_to_stream($src, $fh); fclose($fh); $picked[$bn] = $dst; }
            fclose($src);
        }
        $zip->close();
        $iams = array_values(array_filter(array_keys($picked), function ($n) { return strtolower(pathinfo($n, PATHINFO_EXTENSION)) === 'iam'; }));
        if (!$iams) {
            foreach ($picked as $f) @unlink($f); @rmdir($tmpDir);
            echo json_encode(['success'=>false,'message'=>'這個 ZIP 裡沒有組合檔（.iam）']); exit;
        }
        // 哪一個是「主組合」：子組合一定會被別的 .iam 參照到（檔名字串會出現在對方檔案內容裡，
        // UTF-16LE 或 ASCII 兩種都掃），沒有被任何人參照的那個就是最上層。找不出唯一答案時
        // 退回「檔名與 ZIP 同名」，再不行就取第一個——並把判定結果回報給畫面，讓人看得出來。
        $rootName = '';
        if (count($iams) === 1) { $rootName = $iams[0]; }
        else {
            $contents = [];
            foreach ($iams as $n) $contents[$n] = (string)@file_get_contents($picked[$n]);
            $roots = [];
            foreach ($iams as $n) {
                $referenced = false;
                foreach ($iams as $m) {
                    if ($m === $n) continue;
                    $u16 = @iconv('UTF-8', 'UTF-16LE', $n);
                    if (strpos($contents[$m], $n) !== false || ($u16 && strpos($contents[$m], $u16) !== false)) { $referenced = true; break; }
                }
                if (!$referenced) $roots[] = $n;
            }
            if (count($roots) === 1) $rootName = $roots[0];
            if ($rootName === '') {
                $zipBase = pathinfo(basename($_FILES['file']['name']), PATHINFO_FILENAME);
                foreach ($iams as $n) { if (pathinfo($n, PATHINFO_FILENAME) === $zipBase) { $rootName = $n; break; } }
            }
            if ($rootName === '') $rootName = $iams[0];
        }
        // 落地：主組合先寫，零件接著寫，再把零件關聯到主組合
        $mk = function (string $origName, string $srcPath) use ($pdo, $dir, $dId, $catIds, $uploadedByName, $uploadedById) {
            $ex = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
            $fn = date('Ymd_His_') . bin2hex(random_bytes(4)) . '.' . $ex;
            if (!@copy($srcPath, $dir . $fn)) return 0;
            $sz = @filesize($dir . $fn);
            $szs = $sz ? (($sz >= 1048576) ? round($sz / 1048576, 1) . ' MB' : round($sz / 1024, 1) . ' KB') : null;
            $pdo->prepare("INSERT INTO part_attachments (d_id,filename,original_name,category_ids,file_size,uploaded_by,uploaded_by_id) VALUES (?,?,?,?,?,?,?)")
                ->execute([$dId, $fn, $origName, $catIds, $szs, $uploadedByName, $uploadedById]);
            return (int)$pdo->lastInsertId();
        };
        $rootId = $mk($rootName, $picked[$rootName]);
        if (!$rootId) {
            foreach ($picked as $f) @unlink($f); @rmdir($tmpDir);
            echo json_encode(['success'=>false,'message'=>'組合檔寫入失敗']); exit;
        }
        $compIds = [];
        foreach ($picked as $nm2 => $fp2) {
            if ($nm2 === $rootName) continue;
            $cid2 = $mk($nm2, $fp2);
            if ($cid2) $compIds[] = $cid2;
        }
        if ($compIds) eg_pasm_link($pdo, $rootId, $compIds, $uploadedByName, $uploadedById);
        foreach ($picked as $f) @unlink($f); @rmdir($tmpDir);
        // 背景預轉檔，使用者點開預覽時多半已經轉好（轉一次要 9~10 秒）
        eg_inventor_preview_trigger_async($pdo, $dir . (string)$pdo->query("SELECT filename FROM part_attachments WHERE id=$rootId")->fetchColumn(),
                                          partInventorCompanions($pdo, $dId, '', $rootId), $rootName);
        echo json_encode(['success'=>true,'assembly_id'=>$rootId,'assembly_name'=>$rootName,
                          'component_count'=>count($compIds),
                          'picked'=>array_keys($picked)], JSON_UNESCAPED_UNICODE);
        exit;

    case 'assembly_search':   // 到全站搜尋可以當零件的 Inventor 檔（.ipt/.iam），供「管理零件」加入
        header('Content-Type: application/json; charset=utf-8');
        $kw = trim((string)($_POST['kw'] ?? $_GET['kw'] ?? ''));
        if (mb_strlen($kw, 'UTF-8') < 2) { echo json_encode(['success'=>true,'data'=>[]]); exit; }
        $st = $pdo->prepare(
            "SELECT pa.id, pa.d_id, d.D_Setting_Id AS part_no, pa.original_name, pa.file_size, pa.uploaded_at
               FROM part_attachments pa LEFT JOIN d_setting d ON d.d_id = pa.d_id
              WHERE pa.deleted_at IS NULL AND pa.original_name LIKE ?
                AND (LOWER(pa.original_name) LIKE '%.ipt' OR LOWER(pa.original_name) LIKE '%.iam')
              ORDER BY pa.original_name, pa.id LIMIT 60");
        $st->execute(['%' . $kw . '%']);
        echo json_encode(['success'=>true,'data'=>$st->fetchAll(PDO::FETCH_ASSOC)], JSON_UNESCAPED_UNICODE);
        exit;

    case 'assembly_link':
        header('Content-Type: application/json; charset=utf-8');
        require_once __DIR__ . '/../common/part_assembly_lib.php';
        $aid = intval($_POST['assembly_id'] ?? 0);
        $ids = json_decode((string)($_POST['component_ids'] ?? '[]'), true);
        if (!is_array($ids)) $ids = [];
        if (!$aid || !$ids) { echo json_encode(['success'=>false,'message'=>'缺少組合圖或零件']); exit; }
        $r = eg_pasm_link($pdo, $aid, $ids, $uploadedByName, $uploadedById);
        echo json_encode(['success'=>true] + $r, JSON_UNESCAPED_UNICODE);
        exit;

    case 'assembly_unlink':
        header('Content-Type: application/json; charset=utf-8');
        require_once __DIR__ . '/../common/part_assembly_lib.php';
        $aid = intval($_POST['assembly_id'] ?? 0);
        $cid = intval($_POST['component_id'] ?? 0);
        echo json_encode(['success'=>eg_pasm_unlink($pdo, $aid, $cid)]);
        exit;

    default:
        echo json_encode(['success'=>false,'message'=>'未知 action: '.$action]);
        break;
}
