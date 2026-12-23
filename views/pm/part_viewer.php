<?php
session_start();
if (!isset($_SESSION['userName'])) {
    header('Location: ../../index.php');
    exit();
}

/* =====================================================================
 *  part_viewer.php — 「料號」專用圖面/檔案查閱（與 bom_viewer.php 分家）
 *  ---------------------------------------------------------------------
 *  與 bom_viewer.php 的差異：
 *   1. 僅供「料號」點擊使用，由 OreadyReply 的 openBomFiles(did) 開啟。
 *   2. 圖面與 ERP/資材報告「只抓此 BOM 名稱開頭」的檔，不再把該料號的
 *      所有 BOM 都拉進來掃（避免混到其他 BOM 的檔）。
 *   3. ERP/資材報告：補上掃描 //excellentnas/AS9100維護/ERP AS9100文件(勿刪)/資材(生管and業務)/BOM/（套用後綴標籤）。
 *   4. 其餘（小畫家、列印、拖曳縮放、儲存、設定標籤、料號附件區）皆與
 *      bom_viewer.php 完全相同。
 * ===================================================================== */

/**
 * 下載權限（2026-10-12）：沒權限的人不顯示「儲存／小畫家」按鈕。
 * 判定一律走唯一實作 attach_download_perm_lib（2D/3D 看副檔名、客供/內部看標籤），
 * 後端算好 can_dl 交給前端，前端只讀旗標不自己判（鐵律4）；真正的守門在附件 API
 * 與 bom_download.php／bom_open_token.php（鐵律8）。做法與 bom_viewer.php 同一套。
 */
function pvDlMatrix(PDO $db): array {
    static $m = null;
    if ($m !== null) return $m;
    require_once __DIR__ . '/../../src/common/attach_download_perm_lib.php';
    try { $m = eg_adp_user_matrix($db, (int)($_SESSION['id'] ?? 0), false); }
    catch (Throwable $e) { $m = ['enforced' => false, 'codes' => []]; }
    return $m;
}
/** 單一檔案能不能下載：$catIds 傳 null＝沒有附件紀錄的 NAS 圖面（一律視為公司內部） */
function pvCanDl(PDO $db, string $filename, ?string $catIds): bool {
    require_once __DIR__ . '/../../src/common/attach_download_perm_lib.php';
    $isCust = ($catIds === null) ? false : eg_adp_compute_is_customer($db, $catIds);
    return eg_adp_matrix_allow(pvDlMatrix($db), $filename, $isCust);
}

// ── AJAX：取得檔名標籤設定 ────────────────────────────────────────────────
if (isset($_POST['action']) && $_POST['action'] === 'get_file_tags_setting') {
    header('Content-Type: application/json');
    include_once '../../src/common/DBConnection.php';
    try {
        $pdo_t = (new DBConnection())->getPDO();
        $st = $pdo_t->prepare("SELECT param_value FROM system_parameters WHERE param_group='BOM_FILE_TAGS' AND param_key='tags_config'");
        $st->execute();
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $config = $row ? json_decode($row['param_value'], true) : [];
        // 已被「訂單追蹤－是否檢附報告」項目綁定的後綴：前端反灰，不可改名／刪除（2026-11-26）
        require_once '../../src/common/order_report_lib.php';
        echo json_encode(['success' => true, 'config' => $config ?: [], 'locked' => orp_locked_suffixes($pdo_t)]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── AJAX：儲存檔名標籤設定 ────────────────────────────────────────────────
if (isset($_POST['action']) && $_POST['action'] === 'save_file_tags_setting') {
    header('Content-Type: application/json');
    include_once '../../src/common/DBConnection.php';
    $raw = json_decode((string)($_POST['tags_config'] ?? '[]'), true);
    /* 2026-09-23 使用者要求：標籤要能標「是否為（檢驗機／外部廠商）報告」與「屬於哪個製程大類」，
       給專案管理模組挑選佐證用。後端在這裡再正規化一次（鐵律8），不採信前端送來的怪型別。 */
    $clean = [];
    if (is_array($raw)) {
        foreach ($raw as $row) {
            if (!is_array($row) || empty($row['suffix']) || empty($row['label'])) continue;
            $clean[] = [
                'suffix' => (string)$row['suffix'], 'label' => (string)$row['label'],
                'color'  => (string)($row['color'] ?? '#777777'),
                'is_report' => !empty($row['is_report']) ? 1 : 0,
                'process_type_id' => (int)($row['process_type_id'] ?? 0) ?: null,
            ];
        }
    }
    $tags_config = json_encode($clean, JSON_UNESCAPED_UNICODE);
    $user = $_SESSION['id'] ?? 'system';
    try {
        $pdo_t = (new DBConnection())->getPDO();
        // 已被報告項目綁定的後綴不可改名或刪除（後端再擋一次，鐵律8）
        require_once '../../src/common/order_report_lib.php';
        $newSfx = array_column($clean, 'suffix');
        foreach (orp_locked_suffixes($pdo_t) as $ls) {
            if (!in_array($ls, $newSfx, true)) {
                echo json_encode(['success' => false, 'message' => '檔名後綴「' . $ls . '」已被「訂單追蹤－是否檢附報告」項目綁定，不可修改或刪除']);
                exit;
            }
        }
        $sql = "INSERT INTO system_parameters (param_group, param_key, param_value, description, updated_by, updated_at)
                VALUES ('BOM_FILE_TAGS', 'tags_config', :val, 'BOM檔案標籤設定', :user, NOW())
                ON DUPLICATE KEY UPDATE param_value = :val_upd, updated_by = :user_upd, updated_at = NOW()";
        $st = $pdo_t->prepare($sql);
        $st->execute([':val' => $tags_config, ':user' => $user, ':val_upd' => $tags_config, ':user_upd' => $user]);
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── AJAX：製程大類清單（標籤設定挑選用） ─────────────────────────────────
if (isset($_POST['action']) && $_POST['action'] === 'get_process_types') {
    header('Content-Type: application/json');
    include_once '../../src/common/DBConnection.php';
    try {
        $pdo_t = (new DBConnection())->getPDO();
        $rows = $pdo_t->query("SELECT process_type_id AS id, process_type AS name FROM process_type ORDER BY process_type")->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success' => true, 'rows' => $rows]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── AJAX：料號檔案清單（圖面 + ERP/資材，皆「只抓此 BOM 名稱開頭」）────────
if (isset($_POST['action']) && $_POST['action'] === 'get_files_by_did') {
    header('Content-Type: application/json');
    try {
        $did = trim($_POST['d_id'] ?? '');
        $bom = trim($_POST['bom'] ?? '');   // ★ 指定的單一 BOM 名稱（只抓此 BOM）
        if ($bom === '') throw new Exception('缺少 BOM 名稱');
        // 只看 BOM 圖檔（例：包裝頁面點開比對圖面用），ERP/資材報告一律不掃、不回傳（前後端一併把關）
        $onlyDrawing = !empty($_GET['only_drawing']);

        include_once '../../src/common/DBConnection.php';
        $pdo2 = (new DBConnection())->getPDO();

        // 載入 tags_config（自動檔名標籤設定）
        $tagsConfig = [];
        try {
            $tRow = $pdo2->query("SELECT param_value FROM system_parameters WHERE param_group='BOM_FILE_TAGS' AND param_key='tags_config'")->fetch(PDO::FETCH_ASSOC);
            if ($tRow) $tagsConfig = json_decode($tRow['param_value'], true) ?: [];
        } catch (Exception $_te) {}

        // ── 圖面：只抓「此 BOM 名稱」開頭的圖檔（jpg/png/pdf）──
        require_once __DIR__ . '/../../src/common/bom_dir_lib.php';   // 資料夾位置走設定鍵 bom_scan_dir，不再寫死 Z: 磁碟機代號
        $scan_dir = eg_bom_scan_dir_auto(); $url_dir = '/nas/';
        $files = [];
        if (is_dir($scan_dir)) {
            foreach (scandir($scan_dir) as $fn) {
                if ($fn === '.' || $fn === '..') continue;
                if (strpos($fn, $bom) === 0) {
                    $ext = strtolower(pathinfo($fn, PATHINFO_EXTENSION));
                    if (in_array($ext, ['jpg', 'jpeg', 'png', 'pdf'])) {
                        $isPlus = (strpos($fn, '++') !== false);
                        $files[] = [
                            'name'    => $fn,
                            'path'    => $url_dir . $fn,
                            'type'    => $ext,
                            'is_plus' => $isPlus,
                            // NAS 掃描圖沒有附件紀錄＝沒有標籤，一律算公司內部（2D/3D 仍看副檔名）
                            'can_dl'  => pvCanDl($pdo2, $fn, null) ? 1 : 0,
                            'mtime'   => filemtime($scan_dir . $fn),
                        ];
                    }
                }
            }
            // 排序：檔名含「作廢」的一律最後 → 含 ++（加工圖）的次之 → 同類再依時間新到舊
            usort($files, function ($a, $b) {
                $oa = (strpos($a['name'], '作廢') !== false); $ob = (strpos($b['name'], '作廢') !== false);
                if ($oa !== $ob) return $oa ? 1 : -1;
                if ($a['is_plus'] !== $b['is_plus']) return $a['is_plus'] ? 1 : -1;
                return $b['mtime'] - $a['mtime'];
            });
        }

        // ── ERP/資材報告：只抓「此 BOM 名稱」開頭的檔，並套用後綴標籤（only_drawing 時不掃、不回傳）──
        $erp_files = [];
        $erp_scan_files = [];
        if (!$onlyDrawing) {
            require_once __DIR__ . '/../../src/common/bom_dir_lib.php';   // 資料夾位置走設定鍵 bom_scan_dir，不再寫死 Z: 磁碟機代號
            // 路徑編碼（UNC 中文路徑在 Windows 可能要 Big5）與檔名轉回 UTF-8 一律交給 bom_dir_lib，
            // 呼叫端絕對不可以自己再 mb_convert_encoding 一次：
            // eg_bom_erp_scan_dir_auto() 回傳的已經是「檔案系統吃得到」的路徑，再轉一次就轉壞了，
            // is_dir() 直接 false→整個 ERP/資材區塊安靜消失（連同它的檔名標籤）且不會報錯。
            // eg_bom_scan() 另已做好「先依檔名過濾再 stat」，這個資料夾有 6 千個檔且在網路磁碟上。
            $erp_scan_files = eg_bom_scan(eg_bom_erp_scan_dir_auto(), [], $bom);
        }
        if ($erp_scan_files) {
            foreach ($erp_scan_files as $ef) {
                $f_utf8 = $ef['name'];
                $ext    = $ef['ext'];

                // 依後綴套標籤（僅「BOM 名稱 + 後綴」開頭比對）
                $file_tags = [];
                if (!empty($tagsConfig) && is_array($tagsConfig)) {
                    foreach ($tagsConfig as $config) {
                        $suffix = $config['suffix'] ?? '';
                        if ($suffix === '') continue;
                        // 命中判定唯一實作在 bom_dir_lib（-H2＝-H 的第二份，見該函式說明）
                        $seq = eg_bom_tag_seq($f_utf8, $bom . $suffix);
                        if ($seq !== null) {
                            $file_tags[] = [
                                'label' => eg_bom_tag_label($config['label'] ?? '', $seq),
                                'color' => $config['color'] ?? 'default',
                            ];
                        }
                    }
                }

                $erp_files[] = [
                    'name'       => $f_utf8,
                    'path'       => '/nas/ERP/' . rawurlencode('資材(生管and業務)') . '/BOM/' . rawurlencode($f_utf8),
                    'type'       => $ext,
                    'can_dl'     => pvCanDl($pdo2, $f_utf8, null) ? 1 : 0,
                    'tags'       => $file_tags,
                    'mtime'      => $ef['mtime'],
                    'match_type' => 'bom',
                ];
            }
            usort($erp_files, function ($a, $b) { return $b['mtime'] - $a['mtime']; });
        }

        echo json_encode(['success' => true, 'files' => $files, 'erp_files' => $erp_files], JSON_UNESCAPED_UNICODE);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── AJAX：取得料號附件列表（依料號上傳，與 BOM 無關，保留）──────────────────
if (isset($_POST['action']) && $_POST['action'] === 'get_attachments_by_did') {
    header('Content-Type: application/json');
    // 只看 BOM 圖檔（例：包裝頁面點開比對圖面用）：料號附件（含優選附件／報價相關資訊）一律不查、不回傳，
    // 與前端「only_drawing 時根本不呼叫這支」互為前後端雙重把關（鐵律8）
    if (!empty($_GET['only_drawing'])) {
        echo json_encode(['success' => true, 'attachments' => [], 'albums' => [], 'pref_attachments' => []]);
        exit;
    }
    try {
        // 歸戶鍵＝d_setting.d_id（整數 PK）。用料號文字會把同名的別家主檔（不同客戶／版次）
        // 一起撈進來＝附件混在一起，這是使用者 2026-08-28 回報的問題。
        // 舊呼叫端只有文字時由 part_scope_lib 挑最新一筆，其餘由畫面頂端的切換器提供。
        $partNo = trim($_POST['d_id'] ?? '');
        $pk     = (int)($_POST['pk'] ?? 0);
        if (!$partNo && $pk <= 0) throw new Exception('缺少料號');
        include_once '../../src/common/DBConnection.php';
        require_once __DIR__ . '/../../src/common/part_scope_lib.php';
        $pdo2  = (new DBConnection())->getPDO();
        $scope = eg_part_scope_resolve($pdo2, $pk, $partNo);
        $dids  = $scope['dids'];
        if (empty($dids)) {
            echo json_encode(['success' => true, 'attachments' => [], 'pref_attachments' => []]);
            exit;
        }
        /* ── 優選附件（2026-09-01 使用者要求）───────────────────────────────
           標籤設定勾了「優選顯示在 BOM 總覽的料號查閱畫面」的類別，其附件要固定顯示在
           最上方；三種來源（料號／報價／訂單）都撈，唯一實作 pref_attach_lib。
           ★ 權限：只有在 BOM 總表看得到「加工單價」的人才給看，而且是**後端不回傳**——
             只把畫面藏起來的話，直接打這支 API 就整包拿走了（鐵律8）。 */
        require_once __DIR__ . '/../../src/common/pref_attach_lib.php';
        $prefCatIds  = eg_pref_attach_cat_ids($pdo2);
        $canPref     = $prefCatIds ? eg_pref_attach_can_view($pdo2, (int)($_SESSION['id'] ?? 0)) : false;
        $prefAttach  = $canPref ? eg_pref_attach_fetch($pdo2, $dids, $prefCatIds, '../../') : [];
        // 附件連結改走 Part_Attachment_API 的 download（見下方），不再需要 part_attach_url_dir 前綴
        // 附件清單（支援多筆 d_id）
        $ph = implode(',', array_fill(0, count($dids), '?'));
        $stmt = $pdo2->prepare("SELECT pa.id, pa.d_id, pa.filename, pa.original_name, pa.category_ids, pa.file_size, pa.note, pa.album_id,
            COALESCE(u.user_cname, pa.uploaded_by) AS uploaded_by, pa.uploaded_at
            FROM part_attachments pa
            LEFT JOIN user u ON u.id = pa.uploaded_by_id
            WHERE pa.d_id IN ($ph) AND pa.deleted_at IS NULL
            ORDER BY pa.uploaded_at DESC");
        $stmt->execute($dids);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        // 批圖編輯器檔案依分享範圍過濾（私人/部門/指定人員）
        require_once __DIR__ . '/../../src/common/imgedit_visibility.php';
        $rows = imgedit_filter_attachment_rows($pdo2, $rows, intval($_SESSION['id'] ?? 0));
        $rows = imgedit_strip_workfiles($rows, $pdo2);   // 工作檔與它配對的暫存輸出圖只在批圖編輯器裡看得到，檢視端不列
        // 類別名稱對照
        $cats = [];
        try {
            $cStmt = $pdo2->query("SELECT id, category_name FROM quotation_file_categories WHERE is_active = 1");
            foreach ($cStmt->fetchAll(PDO::FETCH_ASSOC) as $c) $cats[(int)$c['id']] = $c['category_name'];
        } catch (Exception $_e) {}
        // 相簿（產品照片這類標籤）：哪些標籤走相簿、這些料號有哪些相簿，
        // 判定走共用庫 photo_album_lib（三頁同一份來源，禁止各頁再掃一次）
        require_once __DIR__ . '/../../src/common/photo_album_lib.php';
        $albumCatIds = pa_album_cat_ids($pdo2);
        $albums      = pa_album_list($pdo2, $dids);
        $albumNameOf = [];
        foreach ($albums as $a) $albumNameOf[(int)$a['id']] = $a['album_name'];
        $result = [];
        foreach ($rows as $r) {
            // 命中優選標籤的料號附件一律不在這份一般清單出現：
            // 有權限者已經在上方「優選附件」區看得到（重複列一次只是雜訊），
            // 沒權限者本來就不該看到（勾了優選＝同時上鎖，見標籤設定的說明）。
            if (eg_pref_attach_hit($r['category_ids'], $prefCatIds)) continue;
            $ext = strtolower(pathinfo($r['filename'], PATHINFO_EXTENSION));
            $catNames = [];
            if ($r['category_ids']) {
                foreach (explode(',', $r['category_ids']) as $cid) {
                    $cid = (int)trim($cid);
                    if (isset($cats[$cid])) $catNames[] = $cats[$cid];
                }
            }
            $type = in_array($ext, ['jpg','jpeg','png','gif','webp','bmp']) ? 'image'
                  : ($ext === 'pdf' ? 'pdf' : 'other');
            // 每個附件依其 d_id 子目錄取 URL
            // 走附件 API 讀檔（inline 輸出），不再用 Apache /nas 別名直連：
            // 附件位置只由 part_attach_nas_dir 決定，換 NAS 免改 httpd.conf 也不綁磁碟機代號
            $fileUrl = '../../src/store/Part_Attachment_API.php?action=download&id=' . (int)$r['id'];
            $result[] = [
                'id'             => (int)$r['id'],
                'filename'       => $r['filename'],
                // is_album＝這張附件屬於「以相簿檢視」的標籤（由標籤設定勾選，不寫死標籤名稱）
                'is_album'       => pa_album_cat_of($r['category_ids'], $albumCatIds) > 0,
                'album_id'       => $r['album_id'] ? (int)$r['album_id'] : 0,
                'album_name'     => ($r['album_id'] && isset($albumNameOf[(int)$r['album_id']])) ? $albumNameOf[(int)$r['album_id']] : '',
                'display_name'   => $r['original_name'] ?: $r['filename'],
                'url'            => $fileUrl,
                'can_dl'         => pvCanDl($pdo2, $r['filename'], $r['category_ids']) ? 1 : 0,
                'ext'            => $ext,
                'type'           => $type,
                'file_size'      => $r['file_size'] ?: '',
                'note'           => $r['note'] ?: '',
                'uploaded_by'    => $r['uploaded_by'] ?: '',
                'uploaded_at'    => substr($r['uploaded_at'] ?: '', 0, 16),
                'category_names' => $catNames,
            ];
        }
        echo json_encode(['success' => true, 'attachments' => $result, 'albums' => $albums,
                          'pref_attachments' => $prefAttach], JSON_UNESCAPED_UNICODE);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── 參數：?d_id=…（必要）＆ ?bom=…（指定的單一 BOM 名稱）─────────────────
$d_id = trim($_GET['d_id'] ?? '');
$bom  = trim($_GET['bom']  ?? '');
$pk   = (int)($_GET['pk'] ?? 0);   // d_setting.d_id（整數 PK）＝精確指名要看哪一筆料號主檔
// 只看 BOM 圖檔（例：包裝頁面點開比對圖面用）：隱藏 ERP/資材報告與料號附件區塊，只留最單純的圖面清單
$onlyDrawing = !empty($_GET['only_drawing']);
// 指定要直接開啟的檔名（ERP/資材報告清單裡的原始檔名）：由專案管理「資料完整度」點某一份報告
// 深連結過來用，只是「開了之後預設選哪一個檔」，找不到時安靜退回原本的預設行為（禁止影響既有呼叫端）。
$openFile = trim($_GET['open'] ?? '');
// 深連結直接開啟「設定標籤」跳窗（例如「資料完整度」的製程報告說明列連過來，讓管理員不用自己找按鈕）。
// 這個跳窗本身是全站共用設定、跟哪個料號無關，所以還是要挾帶一個合法的 d_id/pk 讓本頁能載入，
// 只是載入後多做「自動點開這顆按鈕」這件事。
$tagsSetting = !empty($_GET['tags_setting']);
if ($d_id === '' && $pk <= 0) {
    die('缺少 d_id 參數');
}
// 料號主檔歸戶（唯一實作 src/common/part_scope_lib.php）：同一個料號文字可能對到多筆主檔
// （不同客戶／版次），一律鎖定其中一筆，其餘由畫面頂端的切換器提供。
$partScope = ['pk'=>0, 'part_no'=>$d_id, 'exact'=>false, 'candidates'=>[]];
try {
    include_once __DIR__ . '/../../src/common/DBConnection.php';
    require_once __DIR__ . '/../../src/common/part_scope_lib.php';
    $pdoScope  = (new DBConnection())->getPDO();
    $partScope = eg_part_scope_resolve($pdoScope, $pk, $d_id);
    if ($partScope['part_no'] !== '') $d_id = $partScope['part_no'];
} catch (Exception $e) { /* 解析失敗就退回文字模式，不要整頁死掉 */ }
$mode = 'did';
$did_safe = htmlspecialchars($d_id, ENT_QUOTES, 'UTF-8');
$bom_safe = htmlspecialchars($bom,  ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>料號圖面查閱 — <?= $did_safe ?></title>
    <link href="../../resource/css/bootstrap.css" rel="stylesheet">
    <link href="../../resource/css/font-awesome.css" rel="stylesheet">
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; background: #f5f5f5; overflow: hidden; }
        .main-wrap { display: flex; height: 100vh; overflow: hidden; }

        /* ── 左側檔案列表面板 ── */
        #file-panel {
            width: 280px; min-width: 180px; overflow-y: auto; height: 100vh;
            background: #fff; border-right: 1px solid #ddd; flex-shrink: 0;
        }
        /* 料號主檔切換器（同名料號有多筆不同客戶／版次時才出現）；配色走 ai-rules/10 暖色系 */
        #part-scope-bar { padding:6px 8px; background:#FFF3E2; border-bottom:1px solid #E4D3BC; font-size:11px; color:#7a4b12; }
        #part-scope-bar .psb-title { font-weight:bold; margin-bottom:4px; display:block; }
        #part-scope-bar select { width:100%; font-size:11px; height:26px; padding:2px 4px;
                                 border:1px solid #E4D3BC; border-radius:3px; background:#fff; color:#5a3a10; }
        #file-panel-heading {
            padding: 9px 12px; font-weight: bold; font-size: 13px; color: #555;
            background: #f7f7f7; border-bottom: 1px solid #e0e0e0; word-break: break-all;
        }

        /* ── 右側查閱面板 ── */
        #viewer-panel { flex: 1; display: flex; flex-direction: column; height: 100vh; overflow: hidden; }
        #viewer-toolbar {
            padding: 6px 10px; background: #fff; border-bottom: 1px solid #ddd;
            display: flex; align-items: center; gap: 6px; flex-shrink: 0; flex-wrap: wrap;
        }
        #viewer-title {
            flex: 1; font-weight: bold; color: #333; overflow: hidden;
            text-overflow: ellipsis; white-space: nowrap; font-size: 13px; min-width: 0;
        }
        #viewer-content { flex: 1; overflow: hidden; background: #ddd; position: relative; }

        /* ── 圖片縮放區 ── */
        #img-zoom-wrap {
            width: 100%; height: 100%; overflow: hidden; display: none;
            align-items: center; justify-content: center; cursor: grab;
        }
        #img-zoom-wrap:active { cursor: grabbing; }
        #bom-zoom-img { max-width: 100%; max-height: 100%; transform-origin: 50% 50%; user-select: none; pointer-events: none; }

        /* ── PDF ── */
        #bom-pdf-frame { display: none; width: 100%; height: 100%; border: none; }

        /* ── 空狀態提示 ── */
        #viewer-placeholder {
            position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%);
            color: #999; font-size: 15px; text-align: center;
        }

        /* ── 檔案列表項目 ── */
        .bom-file-item.active { background: #337ab7 !important; color: #fff !important; border-color: #2e6da4 !important; }
        .bom-file-item.active .list-group-item-text { color: #fff !important; }
        .list-group-item { padding: 8px 12px; }
        .list-group-item-text { font-size: 12px; word-break: break-all; margin: 0; }
        .list-group-item-info, .list-group-item-warning, .list-group-item-danger { cursor: default; }
        /* ── 附件區塊 ── */
        .att-section-header { background:#e8f4fd !important; color:#1a5276 !important; border-top:2px solid #aed6f1 !important; margin-top:8px; cursor:default; }
        .att-file-item.active { background:#1a5276 !important; color:#fff !important; border-color:#154360 !important; }
        .att-file-item.active .list-group-item-text { color:#fff !important; }
        /* ── 優選附件（標籤設定勾選；僅限看得到加工單價的人）──
           擺在清單最上方、用暖色系標出來，讓生管一開頁就看得到，不必往下捲 */
        .pref-section-header { background:#F7E0BD !important; color:#7A4A12 !important;
                               border-top:2px solid #C77C1A !important; cursor:default; }
        .pref-file-item { background:#FFF7E8 !important; border-left:3px solid #F0A24B !important; }
        .pref-file-item.active { background:#C77C1A !important; color:#fff !important; border-color:#8A5A2B !important; }
        .pref-file-item.active .list-group-item-text { color:#fff !important; }

        /* ── 儲存對話框遮罩 ── */
        #save-overlay {
            display: none; position: fixed; inset: 0;
            background: rgba(0,0,0,.45); z-index: 9000;
            align-items: center; justify-content: center;
        }
        #save-dialog {
            background: #fff; border-radius: 6px; padding: 20px 24px 16px;
            min-width: 340px; max-width: 480px; width: 90%;
            box-shadow: 0 6px 28px rgba(0,0,0,.35);
        }
        #save-dialog h5 { margin: 0 0 14px; font-size: 15px; color: #333; }
        #save-dialog .form-group { margin-bottom: 10px; }
        #save-dialog label { font-size: 13px; color: #555; margin-bottom: 4px; }
        #save-dialog .hint { font-size: 12px; color: #888; margin-top: 6px; }
        #save-dialog .btn-row { text-align: right; margin-top: 16px; }
        #save-dialog .btn-row .btn { min-width: 72px; }

    </style>
</head>
<body>
<div class="main-wrap">

    <!-- 左側：檔案清單 -->
    <div id="file-panel">
        <div id="file-panel-heading"><i class="fa fa-folder-open-o"></i> 料號 <?= $did_safe ?><?php if ($bom_safe !== ''): ?> <span style="color:#999; font-weight:normal;">/ BOM <?= $bom_safe ?></span><?php endif; ?></div>
        <!-- 同一個料號文字對到多筆主檔（不同客戶／版次）時讓使用者自己選；禁止混在一起顯示 -->
        <div id="part-scope-bar" style="display:none;"></div>
        <div id="bom-file-list">
            <p class="text-center" style="margin-top:24px; color:#999;">
                <i class="fa fa-spinner fa-spin"></i> 載入中...
            </p>
        </div>
    </div>

    <!-- 右側：查閱區 -->
    <div id="viewer-panel">
        <div id="viewer-toolbar">
            <span id="viewer-title"></span>
            <button id="btn-zoom-in"    class="btn btn-default btn-xs" style="display:none;" title="放大"><i class="fa fa-search-plus"></i></button>
            <button id="btn-zoom-out"   class="btn btn-default btn-xs" style="display:none;" title="縮小"><i class="fa fa-search-minus"></i></button>
            <button id="btn-zoom-reset" class="btn btn-default btn-xs" style="display:none;" title="重置縮放"><i class="fa fa-refresh"></i></button>
            <button id="btn-paint"      class="btn btn-info    btn-xs" style="display:none;" title="用小畫家開啟（需一次性安裝）"><i class="fa fa-paint-brush"></i> 小畫家</button>
            <button id="btn-save"       class="btn btn-success btn-xs" style="display:none;" title="儲存檔案"><i class="fa fa-floppy-o"></i> 儲存</button>
            <button id="btn-print"      class="btn btn-default btn-xs" style="display:none;" title="列印"><i class="fa fa-print"></i> 列印</button>
            <?php if (!$onlyDrawing): ?>
            <button id="btn-tags-setting" class="btn btn-info btn-xs" onclick="openFileTagsSetting()" title="設定檔名標籤"><i class="fa fa-tags"></i> 設定標籤</button>
            <?php endif; ?>
        </div>
        <!-- 小畫家提示列（每次點擊都顯示，讓使用者可視需要重新安裝） -->
        <div id="paint-install-hint" style="display:none; background:#fff3cd; color:#856404; padding:7px 12px; font-size:12px; border-bottom:2px solid #ffc107; flex-shrink:0;">
            <i class="fa fa-paint-brush" style="margin-right:4px;"></i>
            已呼叫小畫家。<strong>若未正常開啟</strong>，請
            <a href="install_paint_handler.php" style="color:#533f03; font-weight:bold; text-decoration:underline;">下載安裝程式</a>
            並雙擊執行（一次性安裝，之後即可直接使用）。
            <strong style="color:#a33;">注意：小畫家開啟的只是暫存副本，請勿「另存新檔」到 NAS 或 BOM 資料夾覆蓋原圖；修改圖面請用批圖編輯器。</strong>
            <button type="button" onclick="document.getElementById('paint-install-hint').style.display='none';"
                style="background:none; border:none; cursor:pointer; font-size:15px; line-height:1; color:#856404; margin-left:8px; padding:0; vertical-align:middle;">&times;</button>
        </div>
        <div id="viewer-content">
            <div id="img-zoom-wrap"><img id="bom-zoom-img" src="" alt=""></div>
            <iframe id="bom-pdf-frame" src="" allowfullscreen></iframe>
            <div id="viewer-placeholder"><i class="fa fa-arrow-left"></i> 從左側選擇檔案</div>
            <!-- 照片相簿的九宮格（點縮圖可放大；元件為三頁共用的 eg_photo_album.js）-->
            <div id="album-grid-wrap" style="display:none;position:absolute;inset:0;overflow:auto;background:#fff;"></div>
        </div>
    </div>
</div>

<!-- 儲存對話框 -->
<div id="save-overlay">
    <div id="save-dialog">
        <h5><i class="fa fa-floppy-o" style="margin-right:7px;color:#5cb85c;"></i>儲存檔案</h5>
        <div class="form-group">
            <label for="save-filename">檔案名稱</label>
            <div class="input-group">
                <input type="text" id="save-filename" class="form-control" placeholder="輸入儲存名稱">
                <span class="input-group-addon" id="save-ext-display" style="min-width:52px; text-align:center; background:#f5f5f5; color:#555;">.jpg</span>
            </div>
        </div>
        <p class="hint"><i class="fa fa-info-circle"></i> 若瀏覽器設定「每次詢問儲存位置」，將顯示另存新檔對話框；否則自動存至下載資料夾。</p>
        <div class="btn-row">
            <button id="save-cancel" class="btn btn-default btn-sm" style="margin-right:8px;">取消</button>
            <button id="save-confirm" class="btn btn-success btn-sm"><i class="fa fa-download"></i> 下載</button>
        </div>
    </div>
</div>


<!-- 設定標籤 Modal -->
<div class="modal fade" id="fileTagsSettingModal" tabindex="-1" role="dialog" style="z-index:10070;">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
                <h4 class="modal-title">設定 ERP/資材報告 檔名標籤</h4>
            </div>
            <div class="modal-body">
                <div class="alert alert-info" style="padding:8px 12px;font-size:12px;margin-bottom:10px;">
                    <b>同一種報告有第二份時不必再加一列</b>：後綴後面接數字自動視為「第 N 份」，
                    例如設了 <code>-H</code>＝熱處理，<code>B-xxx-H2.jpg</code> 會自動標成「熱處理2」、<code>-H3</code>＝「熱處理3」。<br>
                    後綴後面接<b>英文字母</b>則不算命中（<code>-M</code> 不會誤中 <code>-MR</code>），要用請各自新增一列。
                </div>
                <div class="alert alert-info" style="padding:8px 12px;font-size:12px;margin-bottom:10px;">
                    <b>「報告」與「製程大類」給專案管理模組的檢驗佐證用</b>：勾了「報告」的標籤，
                    才會被專案管理的 FAI／最終檢驗步驟視為可以佐證的報告（檢驗機或外部廠商出的報告，
                    跟系統裡的 QC 線上檢驗紀錄不同）；製程大類決定這份報告要出現在哪一道製程的候選裡。
                </div>
                <table class="table table-bordered table-condensed" id="tagsSettingTable">
                    <thead>
                        <tr>
                            <th>檔名後綴 (例: -T)</th>
                            <th>標籤名稱 (例: 叫料)</th>
                            <th>顏色</th>
                            <th width="70">報告</th>
                            <th width="140">製程大類</th>
                            <th width="50">操作</th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
                <button type="button" class="btn btn-success btn-sm" onclick="addTagRow()"><i class="fa fa-plus"></i> 新增規則</button>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">取消</button>
                <button type="button" class="btn btn-primary" onclick="saveFileTagsSetting()">儲存設定</button>
            </div>
        </div>
    </div>
</div>

<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/eg_print_log.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_print_log.js') ?>"></script>
<!-- 照片相簿：九宮格＋點開放大（三頁共用同一份，禁止各頁自刻）-->
<script src="../../resource/js/eg_photo_album.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_photo_album.js') ?>"></script>
<script>
var _bom        = <?= json_encode($bom) ?>;    // 指定的單一 BOM 名稱
var _mode       = 'did';
var _d_id       = <?= json_encode($d_id) ?>;   // 料號文字（僅供顯示）
var ONLY_DRAWING = <?= $onlyDrawing ? 'true' : 'false' ?>;   // 只看 BOM 圖檔：不查ERP/資材報告、不查料號附件
var _newFiles   = <?= json_encode(array_values(array_filter(array_map('trim', explode('|', (string)($_GET['new'] ?? '')))))) ?>;   // 「BOM附件上傳」剛上傳的檔名：在 ERP/資材報告標示「本次上傳」並排最上面（沒帶就完全不影響）
var _openFile   = <?= json_encode($openFile) ?>;   // 深連結指定要開啟的 ERP/資材報告檔名（沒帶或找不到就走原本預設）
var _tagsSetting = <?= $tagsSetting ? 'true' : 'false' ?>;   // 深連結直接開啟「設定標籤」跳窗
// 料號主檔歸戶：_pk 才是真正的歸戶鍵（d_setting.d_id）；_partCands 是同名料號的其他主檔
var _pk         = <?= (int)($partScope['pk'] ?? 0) ?>;
var _partCands  = <?php
    $__cands = $partScope['candidates'] ?? [];
    $__cnt   = [];
    if (count($__cands) > 1 && isset($pdoScope)) {
        try { $__cnt = eg_part_scope_counts($pdoScope, $__cands); } catch (Exception $e) { $__cnt = []; }
    }
    echo json_encode(array_map(function($c) use ($__cnt) {
        return ['d_id'  => $c['d_id'],
                'label' => eg_part_scope_label($c, $__cnt[$c['d_id']] ?? null)];
    }, $__cands), JSON_UNESCAPED_UNICODE);
?>;
var _sc         = 1, _tx = 0, _ty = 0;
var _currentType = '';
var _currentPath = '';
var _currentCanDl = true;  // 目前這個檔案允不允許下載（後端算好的 can_dl）
var _currentName = '';

// ── 工具函數 ──────────────────────────────────────────────────────────────
function escapeHtml(s) {
    return String(s)
        .replace(/&/g,'&amp;').replace(/</g,'&lt;')
        .replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}
function applyTransform() {
    var img = document.getElementById('bom-zoom-img');
    if (img) img.style.transform = 'translate('+_tx+'px,'+_ty+'px) scale('+_sc+')';
}
function resetTransform() { _sc = 1; _tx = 0; _ty = 0; applyTransform(); }

// ── 檔案切換顯示 ─────────────────────────────────────────────────────────
function showFile(path, type, name, canDl) {
    _currentPath = path;
    _currentName = name || path;
    _currentType = (type || '').toLowerCase();
    // 下載權限（2026-10-12）：沒權限就不顯示「儲存／小畫家」——小畫家一樣會把檔案抓到本機，
    // 藏了下載卻留著它等於沒擋。沒帶這個參數（舊呼叫端）一律視為可下載，行為與改版前相同。
    _currentCanDl = (canDl === undefined || canDl === null) ? true : !(canDl === 0 || canDl === '0' || canDl === false);
    var _isImg = ['jpg','jpeg','png','gif','bmp'].indexOf(_currentType) !== -1;

    $('#viewer-title').text(_currentName);
    $('#img-zoom-wrap, #bom-pdf-frame, #viewer-placeholder, #album-grid-wrap').hide();
    $('#btn-print, #btn-zoom-in, #btn-zoom-out, #btn-zoom-reset, #btn-save, #btn-paint').hide();
    resetTransform();

    // 小畫家支援的圖片格式
    var _paintFormats = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'tif', 'tiff'];
    var _isPaintable   = _paintFormats.indexOf(_currentType) !== -1;

    // /nas/ERP/ 的實體位置已於 2026-11-03 搬到 AS9100 根資料夾，Apache 別名(/nas→Z:\BOM)找不到，改走 bom_download.php 解析新舊位置
    var _src = (path.indexOf('/nas/ERP/') === 0) ? 'bom_download.php?inline=1&path=' + encodeURIComponent(path) : path;
    if (_currentType === 'pdf') {
        $('#bom-pdf-frame').attr('src', _src).show();
        $('#btn-save, #btn-print').show();
    } else if ((_currentType === 'tif' || _currentType === 'tiff') && _src.indexOf('Part_Attachment_API.php?action=download') !== -1) {
        // TIFF 瀏覽器讀不懂：預覽走伺服器轉出的 PNG（原檔與「儲存」下載不變）
        $('#bom-zoom-img').attr('src', _src.replace('action=download', 'action=preview_tif'));
        $('#img-zoom-wrap').css('display', 'flex');
        $('#btn-zoom-in, #btn-zoom-out, #btn-zoom-reset, #btn-save').show();
    } else if (_isImg) {
        $('#bom-zoom-img').attr('src', _src);
        $('#img-zoom-wrap').css('display', 'flex');
        $('#btn-zoom-in, #btn-zoom-out, #btn-zoom-reset, #btn-save, #btn-print').show();
    } else {
        $('#viewer-placeholder')
            .html('<i class="fa fa-download"></i> 不支援預覽，<a href="'+escapeHtml(path)+'" target="_blank">點此下載</a>')
            .show();
        $('#btn-save').show();
    }
    if (_isPaintable) { $('#btn-paint').show(); }
    if (!_currentCanDl) $('#btn-save, #btn-paint').hide();
}

/* ── 照片相簿（2026-08-25）：左側點相簿 → 右側九宮格 → 點縮圖放大 ─────────
   九宮格與放大檢視走共用元件 eg_photo_album.js，與料號主檔附件跳窗同一份 */
var _albumPhotos = {};
$(document).on('click', '.att-album-item', function(e) {
    e.preventDefault();
    $('.bom-file-item, .att-album-item').removeClass('active');
    $(this).addClass('active');
    showAlbumGrid($(this).data('album'));
});
function showAlbumGrid(key) {
    var g = _albumPhotos[String(key)];
    if (!g) return;
    _currentPath = ''; _currentName = '';
    $('#img-zoom-wrap, #bom-pdf-frame, #viewer-placeholder').hide();
    $('#btn-print, #btn-zoom-in, #btn-zoom-out, #btn-zoom-reset, #btn-save, #btn-paint').hide();
    $('#viewer-title').text((key === '__none__' ? '未分相簿' : g.name) + '（' + g.photos.length + ' 張）');
    $('#album-grid-wrap').show();
    EGAlbum.grid('album-grid-wrap', g.photos, { onOpen: function(i) { EGAlbum.viewer(g.photos, i); } });
}

// ── 圖片縮放與拖曳 ────────────────────────────────────────────────────────
(function() {
    var wrap = document.getElementById('img-zoom-wrap');
    var _pan = false, _px, _py, _ox, _oy;
    wrap.addEventListener('wheel', function(e) {
        e.preventDefault();
        _sc = Math.max(0.1, Math.min(10, _sc + (e.deltaY < 0 ? 0.12 : -0.12)));
        applyTransform();
    }, { passive: false });
    wrap.addEventListener('mousedown', function(e) {
        _pan = true; _px = e.clientX; _py = e.clientY; _ox = _tx; _oy = _ty;
        e.preventDefault();
    });
    window.addEventListener('mousemove', function(e) {
        if (!_pan) return;
        _tx = _ox + e.clientX - _px; _ty = _oy + e.clientY - _py;
        applyTransform();
    });
    window.addEventListener('mouseup', function() { _pan = false; });
})();

$('#btn-zoom-in').on('click',    function() { _sc = Math.min(10, _sc + 0.2); applyTransform(); });
$('#btn-zoom-out').on('click',   function() { _sc = Math.max(0.1, _sc - 0.2); applyTransform(); });
$('#btn-zoom-reset').on('click', resetTransform);

// ── 列印 ──────────────────────────────────────────────────────────────────

// ── 列印紀錄（ai-rules/23：會列印的頁面一律留紀錄，共用 eg_print_log.js）──────
// 記的是「按下列印」這個動作；瀏覽器不會回報使用者最後有沒有真的送印，故取消也算一筆。
function _logPrintCurrent(isObs) {
    try {
        if (!window.EGPrintLog || !_currentName) return;
        // 附件的 id 藏在 API 網址（…?action=download&id=123），沒有就不填
        var m = String(_currentPath || '').match(/[?&]id=(\d+)/);
        var refTable = '';
        if (String(_currentPath || '').indexOf('Part_Attachment_API') >= 0)     refTable = 'part_attachments';
        else if (String(_currentPath || '').indexOf('Order_Attachment_API') >= 0) refTable = 'order_attachments';
        else if (String(_currentPath || '').indexOf('Quotation_File_API') >= 0)   refTable = 'quotation_attachments';
        EGPrintLog.record({
            source   : 'part_viewer',
            doc_name : _currentName,
            doc_kind : 'attachment',
            ref_table: refTable,
            ref_id   : m ? m[1] : '',
            part_no  : (typeof _d_id !== 'undefined' && _d_id) ? _d_id : '',
            note     : isObs ? '作廢附件' : ''
        });
    } catch (e) {}
}
$('#btn-print').on('click', function() {
    var isObs = $('.bom-file-item.active').data('obsolete') === '1' || $('.bom-file-item.active').data('obsolete') === 1;
    _logPrintCurrent(isObs);
    if (_currentType === 'pdf') {
        if (isObs && !confirm('此為「作廢」附件，確定要列印？')) return;
        var frame = document.getElementById('bom-pdf-frame');
        try { frame.contentWindow.print(); } catch(e) { window.print(); }
    } else {
        var src = document.getElementById('bom-zoom-img').src;
        if (!src) return;
        var _printCss = '@page{margin:0;}html,body{margin:0;padding:0;width:100%;height:100%;overflow:hidden;}body{display:flex;align-items:center;justify-content:center;}img{display:block;max-width:100%;max-height:100%;object-fit:contain;}';
        var _wmCss = isObs
            ? '.wm{position:fixed;top:50%;left:50%;transform:translate(-50%,-50%) rotate(-20deg);'
                + 'color:rgba(220,53,69,0.38);font-size:130px;font-weight:900;letter-spacing:16px;'
                + 'pointer-events:none;white-space:nowrap;z-index:999;user-select:none;font-family:Arial,sans-serif;}'
            : '';
        var _wmHtml = isObs ? '<div class="wm">作廢</div>' : '';
        // 用隱藏 iframe 列印，避免另開分頁（列印/取消後仍停留在本視窗）
        var _old = document.getElementById('bom-print-frame');
        if (_old) _old.parentNode.removeChild(_old);
        var ifr = document.createElement('iframe');
        ifr.id = 'bom-print-frame';
        ifr.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden;';
        document.body.appendChild(ifr);
        var doc = ifr.contentWindow.document;
        doc.open();
        doc.write('<!DOCTYPE html><html><head><meta charset="UTF-8"><title>列印</title><style>'
            + _printCss + _wmCss + '</style></head><body><img src="' + escapeHtml(src) + '">'
            + _wmHtml + '</body></html>');
        doc.close();
        var _doPrint = function() { try { ifr.contentWindow.focus(); ifr.contentWindow.print(); } catch(e) { window.print(); } };
        var _img = doc.querySelector('img');
        if (_img && !_img.complete) { _img.onload = _doPrint; _img.onerror = _doPrint; }
        else { setTimeout(_doPrint, 60); }
    }
});

// ── 小畫家：呼叫自訂協議，同時顯示提示列（讓使用者可視需要重新安裝）────
$('#btn-paint').on('click', function() {
    // 只傳 host + path，避免嵌套 :// 造成 URL 解析錯誤
    // VBScript 端會自動補回 http://
    window.location.href = 'open-paint://' + window.location.host + _currentPath;
    // 每次點擊都顯示提示，成功開啟者可直接按 × 關閉；未安裝或需重裝者可點連結
    document.getElementById('paint-install-hint').style.display = 'block';
});

// ── 儲存：開啟頁內對話框 ──────────────────────────────────────────────────
$('#btn-save').on('click', function() {
    var _ext = _currentType || 'file';
    // 用目前檔案的實際名稱（去副檔名）作為預設，避免料號含 / 等非法字元
    var defaultName = _currentName
        ? _currentName.replace(/\.[^/.]+$/, '')   // 去掉副檔名
        : _bom;
    $('#save-filename').val(defaultName);
    $('#save-ext-display').text('.' + _ext).data('ext', _ext);
    $('#save-overlay').css('display', 'flex');
    setTimeout(function() {
        var inp = document.getElementById('save-filename');
        if (inp) { inp.focus(); inp.select(); }
    }, 60);
});

$('#save-cancel').on('click', function() { $('#save-overlay').hide(); });

// 點擊遮罩關閉
$('#save-overlay').on('click', function(e) {
    if (e.target === this) $('#save-overlay').hide();
});

// Enter 確認 / Esc 關閉
$('#save-filename').on('keydown', function(e) {
    if (e.key === 'Enter')  { e.preventDefault(); $('#save-confirm').click(); }
    if (e.key === 'Escape') { $('#save-overlay').hide(); }
});

// ── 儲存確認：showSaveFilePicker → fetch+blob → <a download> ────────────
$('#save-confirm').on('click', function() {
    var basename = $('#save-filename').val().trim();
    var ext      = $('#save-ext-display').data('ext') || '';
    if (!basename) { $('#save-filename').focus(); return; }
    var fullName = basename + (ext ? '.' + ext : '');
    $('#save-overlay').hide();
    doDownload(_currentPath, fullName);
});

// ── 下載：透過 PHP 端點觸發瀏覽器原生下載（支援自訂檔名）──
// 若瀏覽器設定「每次詢問儲存位置」，會顯示另存新檔對話框；否則存至下載資料夾。
function doDownload(url, filename) {
    var a = document.createElement('a');
    a.href = 'bom_download.php?path=' + encodeURIComponent(url)
           + '&filename=' + encodeURIComponent(filename);
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
}

// ── 檔案列表點擊 ─────────────────────────────────────────────────────────
$(document).on('click', '.bom-file-item', function(e) {
    e.preventDefault();
    $('.bom-file-item').removeClass('active');
    $(this).addClass('active');
    var isObs = $(this).data('obsolete') === '1' || $(this).data('obsolete') === 1;
    showFile($(this).data('path'), $(this).data('type'), $(this).data('name'), $(this).data('can-dl'));
    // 作廢 overlay
    $('#viewer-content .bom-obsolete-overlay').remove();
    if (isObs) {
        $('#viewer-content').css('position', 'relative').append(
            '<div class="bom-obsolete-overlay" style="position:absolute;inset:0;display:flex;align-items:center;justify-content:center;pointer-events:none;z-index:10;">'
            + '<div style="color:rgba(220,53,69,0.45);font-size:88px;font-weight:900;letter-spacing:12px;text-shadow:0 2px 16px rgba(220,53,69,.15);user-select:none;transform:rotate(-20deg);">作廢</div>'
            + '</div>'
        );
    }
});

// ── 載入檔案清單（料號：圖面 + ERP/資材，皆只抓此 BOM 名稱）─────────────
// ── 料號主檔切換器 ─────────────────────────────────────────────────────
// 同一個料號文字可能對到多筆 d_setting（不同客戶／版次）。過去把全部混在一起顯示，
// 造成「相同料號但不同客戶的附件混在同一個畫面」。現在一次只看一筆，其餘由這裡換過去
// （換頁重載，讓圖面與附件一起換掉，不會有半新半舊）。
function renderPartScopeBar() {
    if (!_partCands || _partCands.length <= 1) return;
    var opts = '';
    for (var i = 0; i < _partCands.length; i++) {
        var c = _partCands[i];
        opts += '<option value="' + c.d_id + '"' + (c.d_id === _pk ? ' selected' : '') + '>'
              + escapeHtml(c.label) + '</option>';
    }
    $('#part-scope-bar').html(
        '<span class="psb-title"><i class="fa fa-exclamation-triangle"></i> '
      + '此料號在主檔有 ' + _partCands.length + ' 筆（不同客戶／版次），目前只顯示其中一筆：</span>'
      + '<select id="partScopeSel" title="切換要查閱哪一筆料號主檔">' + opts + '</select>'
    ).show();
    $('#partScopeSel').on('change', function () {
        var v = parseInt($(this).val(), 10) || 0;
        if (!v || v === _pk) return;
        var u = new URL(location.href);
        u.searchParams.set('pk', v);
        u.searchParams.delete('d_id');   // 一律以 pk 為準，避免兩個參數互相打架
        location.href = u.toString();
    });
}
renderPartScopeBar();

// 深連結直接開啟「設定標籤」跳窗（openFileTagsSetting 定義在下面，函式宣告會被提升，這裡呼叫沒問題）
if (_tagsSetting) openFileTagsSetting();

/* ── 優選附件（2026-09-01 使用者要求）────────────────────────────────────
   在「附件類別標籤設定」勾了「優選顯示在 BOM 總覽的料號查閱畫面」的標籤，
   其附件（料號／報價／訂單三種來源）固定釘在清單最上方，生管一開頁就看得到。
   ★ 後端已依「查看加工單價」資格決定要不要回傳；沒有資格時 pref_attachments
     一律是空陣列（不是前端藏起來），所以這裡不必也不可以自己再判一次權限。 */
function renderPrefAttach(list) {
    if (!list || !list.length) return;
    var h = '<li class="list-group-item pref-section-header">'
        + '<strong><i class="fa fa-star"></i> 優選附件</strong>'
        + '<small style="float:right;font-weight:normal;">' + list.length + ' 個</small>'
        + '<br><small style="font-weight:normal;font-size:10px;">依附件標籤設定釘選；僅限可查看加工單價者</small>'
        + '</li>';
    list.forEach(function(att) {
        var catBadges = '';
        (att.category_names || []).forEach(function(cn) {
            catBadges += '<span class="label" style="background:#C77C1A;color:#fff;margin-right:2px;font-size:10px;">' + escapeHtml(cn) + '</span>';
        });
        var srcBadge = att.source_label
            ? '<span class="label label-default" style="margin-right:3px;font-size:10px;">' + escapeHtml(att.source_label) + '</span>' : '';
        var extBadge = '<span class="label label-default" style="margin-right:4px;font-size:10px;">' + escapeHtml((att.ext || '').toUpperCase()) + '</span>';
        var info = [att.uploaded_at, att.uploaded_by, att.file_size, att.note].filter(Boolean).join(' · ');
        h += '<a href="#" class="list-group-item bom-file-item pref-file-item"'
            + ' data-path="' + escapeHtml(att.url) + '"'
            + ' data-type="' + escapeHtml(att.ext) + '"'
            + ' data-can-dl="' + (att.can_dl === 0 ? '0' : '1') + '"'
            + ' data-name="' + escapeHtml(att.display_name) + '"'
            + ' data-obsolete="0">'
            + '<p class="list-group-item-text">'
            + extBadge + srcBadge + catBadges + escapeHtml(att.display_name)
            + (info ? '<br><small style="color:#8a6d45;font-size:10px;">' + escapeHtml(info) + '</small>' : '')
            + '</p></a>';
    });
    $('#bom-file-list').prepend(h);
    // 這一頁的主角仍是圖面，所以只有在「完全沒有圖檔可選」時才自動開第一個優選附件
    if (!$('.bom-file-item.active').length) {
        var f = list[0];
        $('.pref-file-item').first().addClass('active');
        showFile(f.url, f.ext, f.display_name, f.can_dl);
    }
}

$.post('', { action: 'get_files_by_did', d_id: _d_id, bom: _bom }, function(res) {
    var listHtml = '';
    var hasFiles = false;
    var firstItem = null;

    function makeItem(f, active) {
        if (!firstItem && active) firstItem = f;
        var label = '';
        if (f.is_plus) {
            label = '<span class="label label-warning" style="margin-right:4px;">加工圖</span>';
        }
        if (f.tags && f.tags.length > 0) {
            f.tags.forEach(function(t) {
                label += '<span class="label" style="background:'+escapeHtml(t.color||'#777')+';color:#fff;margin-right:3px;">'+escapeHtml(t.label)+'</span>';
            });
        }
        var isNew = _newFiles.indexOf(f.name) !== -1;
        if (isNew) label = '<span class="label" style="background:#DD5138;color:#fff;margin-right:3px;"><i class="fa fa-star"></i> 本次上傳</span>' + label;
        return '<a href="#" class="list-group-item bom-file-item'+(active?' active':'')+'"'+(isNew ? ' style="background:#FFE9C7;border-left:4px solid #DD5138;"' : '')
            +' data-path="'+escapeHtml(f.path)+'"'
            +' data-type="'+escapeHtml(f.type)+'"'
            +' data-can-dl="'+(f.can_dl === 0 ? '0' : '1')+'"'
            +' data-name="'+escapeHtml(f.name)+'">'
            +'<p class="list-group-item-text">'+label+escapeHtml(f.name)+'</p></a>';
    }

    // 深連結指定要開啟的檔（_openFile）：只在 ERP/資材報告清單裡精確比對檔名，
    // 找得到才蓋掉原本「第一張圖面／第一份報告」的預設 active，找不到就完全不影響原本行為。
    var openHit = false;
    if (_openFile && res && res.success && res.erp_files) {
        res.erp_files.forEach(function(f) { if (f.name === _openFile) openHit = true; });
    }

    if (res && res.success) {
        if (res.files && res.files.length > 0) {
            hasFiles = true;
            listHtml += '<li class="list-group-item list-group-item-info"><strong>BOM 圖檔</strong></li>';
            res.files.forEach(function(f, i) { listHtml += makeItem(f, !openHit && i === 0); });
        }
        if (res.erp_files && res.erp_files.length > 0) {
            hasFiles = true;
            listHtml += '<li class="list-group-item list-group-item-warning" style="margin-top:6px;"><strong>ERP/資材報告</strong></li>';
            if (_newFiles.length) res.erp_files = res.erp_files.filter(function(f){ return _newFiles.indexOf(f.name) !== -1; })
                .concat(res.erp_files.filter(function(f){ return _newFiles.indexOf(f.name) === -1; }));
            res.erp_files.forEach(function(f, i) {
                var active = openHit ? (f.name === _openFile) : (!res.files.length && i === 0);
                listHtml += makeItem(f, active);
            });
        }
    }

    if (hasFiles && listHtml) {
        $('#bom-file-list').html(listHtml);
        if (firstItem) showFile(firstItem.path, firstItem.type, firstItem.name, firstItem.can_dl);
        // 深連結開啟的報告常常排在 ERP/資材報告那一段、清單上面還有一堆圖面，捲過去才看得到
        if (openHit) {
            var $act = $('#bom-file-list .bom-file-item.active');
            if ($act.length && $act[0].scrollIntoView) $act[0].scrollIntoView({ block: 'center' });
        }
    } else {
        $('#bom-file-list').html('<div class="alert alert-warning" style="margin:10px;">無相關圖檔</div>');
        $('#viewer-placeholder').text('無相關圖檔').show();
    }

    // ── 料號附件區塊（依料號上傳，與 BOM 無關；only_drawing 時只看圖面，不查此區塊）──────
    if (_d_id && !ONLY_DRAWING) {
        $.post('', { action: 'get_attachments_by_did', d_id: _d_id, pk: _pk }, function(attRes) {
            if (!attRes.success) return;
            renderPrefAttach(attRes.pref_attachments || []);
            if (!attRes.attachments || attRes.attachments.length === 0) return;
            var attHtml = '<li class="list-group-item att-section-header">'
                + '<strong><i class="fa fa-paperclip"></i> 料號附件</strong>'
                + '<small style="float:right;font-weight:normal;color:#5d6d7e;">' + attRes.attachments.length + ' 個</small>'
                + '</li>';
            // 相簿（產品照片等）：一張一列看不出誰是誰，改列成相簿資料夾，點開右側九宮格
            _albumPhotos = {};
            var albumOrder = [];
            (attRes.albums || []).forEach(function(a) {
                _albumPhotos[String(a.id)] = { name: a.album_name, photos: [] };
                albumOrder.push(String(a.id));
            });
            attRes.attachments.forEach(function(att) {
                if (!att.is_album) return;
                var k = att.album_id ? String(att.album_id) : '__none__';
                if (!_albumPhotos[k]) { _albumPhotos[k] = { name: (k === '__none__' ? '未分相簿' : (att.album_name || '相簿')), photos: [] }; albumOrder.push(k); }
                _albumPhotos[k].photos.push({ id: att.id, url: att.url, name: att.display_name,
                                              uploaded_at: att.uploaded_at, uploaded_by: att.uploaded_by });
            });
            albumOrder = albumOrder.filter(function(k){ return k !== '__none__'; }).concat(['__none__']);
            albumOrder.forEach(function(k) {
                var g = _albumPhotos[k];
                if (!g || !g.photos.length) return;          // 空相簿在唯讀頁不用列
                attHtml += '<a href="#" class="list-group-item att-album-item" data-album="' + escapeHtml(k) + '">'
                    + '<p class="list-group-item-text" style="margin:0;display:flex;align-items:center;gap:7px;">'
                    + '<img src="' + escapeHtml(EGAlbum.thumb(g.photos[0].url, 120)) + '" style="width:38px;height:38px;object-fit:cover;border-radius:4px;border:1px solid #E4D3BC;background:#f4f5f7;">'
                    + '<span style="flex:1;min-width:0;">'
                    +   '<span style="display:block;font-weight:600;color:#5B4526;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">'
                    +     '<i class="fa fa-' + (k === '__none__' ? 'inbox' : 'folder') + '" style="color:#F0A24B;margin-right:3px;"></i>'
                    +     escapeHtml(k === '__none__' ? '未分相簿' : g.name) + '</span>'
                    +   '<small style="color:#aaa;font-size:10px;">' + g.photos.length + ' 張照片 · 點開看九宮格</small>'
                    + '</span></p></a>';
            });
            attRes.attachments.forEach(function(att) {
                if (att.is_album) return;                    // 已經歸到相簿列了，不重複列一次
                var catBadges = '';
                (att.category_names || []).forEach(function(cn) {
                    if (cn === '作廢') return; // 已由紅色 badge 顯示，不重複
                    catBadges += '<span class="label label-info" style="margin-right:2px;font-size:10px;">' + escapeHtml(cn) + '</span>';
                });
                var extBadge = '<span class="label label-default" style="margin-right:4px;font-size:10px;">' + escapeHtml((att.ext || '').toUpperCase()) + '</span>';
                var _note = (att.note || '').replace(/批圖編輯器輸出圖?/g, '').replace(/^[\s·]+|[\s·]+$/g, '');
                var info = [String(att.uploaded_at || '').substr(0, 10), att.uploaded_by].filter(Boolean).join(' · ');
                var isObs = (att.category_names || []).indexOf('作廢') >= 0;
                var attItemStyle = isObs ? 'background:#fff0f0;border-left:3px solid #e74c3c;' : '';
                attHtml += '<a href="#" class="list-group-item bom-file-item att-file-item"'
                    + ' data-path="' + escapeHtml(att.url) + '"'
                    + ' data-type="' + escapeHtml(att.ext) + '"'
                    + ' data-can-dl="' + (att.can_dl === 0 ? '0' : '1') + '"'
                    + ' data-name="' + escapeHtml(att.display_name) + '"'
                    + ' title="' + escapeHtml(att.display_name) + '"'
                    + ' data-obsolete="' + (isObs ? '1' : '0') + '"'
                    + ' style="' + attItemStyle + '">'
                    + '<p class="list-group-item-text">'
                    + (info ? '<small style="float:right;margin-left:6px;color:#aaa;font-size:10px;line-height:16px;' + (isObs ? 'text-decoration:line-through;' : '') + '">' + escapeHtml(info) + '</small>' : '')
                    + (isObs ? '<span style="display:inline-block;background:#e74c3c;color:#fff;font-size:10px;font-weight:700;padding:0 7px;border-radius:3px;margin-right:3px;line-height:16px;">⊘ 作廢</span>' : '')
                    + extBadge + catBadges
                    + (_note ? '<br><small style="color:#8a6d45;font-size:10px;">' + escapeHtml(_note) + '</small>' : '')
                    + '</p></a>';
            });
            $('#bom-file-list').append(attHtml);
            // 深連結 ?auto_first=1（刀具詢價單點料號）：沒有任何檔被選中時，自動開啟排在第一個的料號附件（優先圖片／PDF、略過作廢）。
            // 沒帶參數的既有呼叫端完全不受影響。
            if (/[?&]auto_first=1(&|$)/.test(location.search) && !$('.bom-file-item.active').length) {
                var $c = $('#bom-file-list .att-file-item').filter(function(){ return $(this).attr('data-obsolete') !== '1'; });
                var $pick = $c.filter(function(){ return /^(jpe?g|png|gif|bmp|webp|tiff?|pdf)$/i.test($(this).attr('data-type') || ''); }).first();
                if (!$pick.length) $pick = $c.first();
                if ($pick.length) $pick.trigger('click');
            }
        }, 'json');
    }
}, 'json').fail(function() {
    $('#bom-file-list').html('<div class="alert alert-danger" style="margin:10px;">載入失敗，請重試</div>');
});

// ── 設定標籤 ──────────────────────────────────────────────────────────────
var _colorMap = { 'default':'#777777','primary':'#337ab7','success':'#5cb85c','info':'#5bc0de','warning':'#f0ad4e','danger':'#d9534f' };

var _processTypes = null;   // 只查一次，開好幾次跳窗不必重打
var _lockedSuffix = [];     // 已被「是否檢附報告」項目綁定的後綴（反灰、不可刪）
function openFileTagsSetting() {
    var go = function () {
        $.post('', { action: 'get_file_tags_setting' }, function(res) {
            if (res.success) {
                $('#tagsSettingTable tbody').empty();
                _lockedSuffix = res.locked || [];
                if (res.config && res.config.length > 0) {
                    res.config.forEach(function(item) { addTagRow(item.suffix, item.label, item.color, item.is_report, item.process_type_id); });
                }
                $('#fileTagsSettingModal').modal('show');
            } else {
                alert('載入設定失敗: ' + (res.message || '未知錯誤'));
            }
        }, 'json');
    };
    if (_processTypes) { go(); return; }
    $.post('', { action: 'get_process_types' }, function (res) {
        _processTypes = (res.success && res.rows) ? res.rows : [];
        go();
    }, 'json');
}

function procTypeOptHtml(selected) {
    var h = '<option value="">（不限）</option>';
    (_processTypes || []).forEach(function (t) {
        h += '<option value="' + t.id + '"' + (String(selected||'') === String(t.id) ? ' selected' : '') + '>' + escapeHtml(t.name) + '</option>';
    });
    return h;
}

function addTagRow(suffix, label, color, isReport, processTypeId) {
    var c = _colorMap[color] || (color && color.startsWith('#') ? color : '#777777');
    var locked = !!suffix && _lockedSuffix.indexOf(suffix) >= 0;
    var row = '<tr>'
        + '<td><input type="text" class="form-control input-sm tag-suffix" value="' + escapeHtml(suffix||'') + '" placeholder="-T"'
        + (locked ? ' readonly style="background:#eee;color:#888;cursor:not-allowed;" title="已被「訂單追蹤－是否檢附報告」項目綁定，不可修改後綴"' : '') + '></td>'
        + '<td><input type="text" class="form-control input-sm tag-label" value="' + escapeHtml(label||'') + '" placeholder="叫料"></td>'
        + '<td><input type="color" class="form-control input-sm tag-color" value="' + escapeHtml(c) + '"></td>'
        + '<td style="text-align:center;"><input type="checkbox" class="tag-isreport"' + (isReport ? ' checked' : '') + '></td>'
        + '<td><select class="form-control input-sm tag-proctype">' + procTypeOptHtml(processTypeId) + '</select></td>'
        + '<td>' + (locked ? '<span style="color:#aaa;font-size:11px;" title="已被報告項目綁定，不可刪除">使用中</span>'
            : '<button type="button" class="btn btn-danger btn-xs" onclick="$(this).closest(\'tr\').remove()"><i class="fa fa-trash"></i></button>') + '</td>'
        + '</tr>';
    $('#tagsSettingTable tbody').append(row);
}

function saveFileTagsSetting() {
    var config = [];
    $('#tagsSettingTable tbody tr').each(function() {
        var suffix = $(this).find('.tag-suffix').val().trim();
        var label  = $(this).find('.tag-label').val().trim();
        var color  = $(this).find('.tag-color').val();
        var isReport = $(this).find('.tag-isreport').is(':checked') ? 1 : 0;
        var processTypeId = $(this).find('.tag-proctype').val() || '';
        if (suffix && label) config.push({ suffix: suffix, label: label, color: color, is_report: isReport, process_type_id: processTypeId });
    });
    $.post('', { action: 'save_file_tags_setting', tags_config: JSON.stringify(config) }, function(res) {
        if (res.success) {
            $('#fileTagsSettingModal').modal('hide');
            // 重新載入檔案清單以套用新標籤
            location.reload();
        } else {
            alert('儲存失敗: ' + (res.message || '未知錯誤'));
        }
    }, 'json');
}
</script>
</body>
</html>
