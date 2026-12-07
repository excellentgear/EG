<?php
session_start();
if (!isset($_SESSION['userName'])) {
    header('Location: ../../index.php');
    exit();
}

/**
 * 本頁所有檔案清單共用：目前登入者的「下載權限矩陣」（唯一實作在 attach_download_perm_lib，
 * 這裡只是取一次放著重複用）。清單一次幾十筆，逐筆呼叫 eg_adp_user_can() 會每筆查一次 RBAC。
 * 2026-10-12 使用者要求：沒有下載權限的人，下載／另存按鈕要直接不顯示，不要按了才被擋。
 * 後端算好 can_dl 旗標交給前端，前端只讀旗標、不自己用副檔名或標籤再判一次（鐵律4）；
 * 真正的守門仍在三支附件 API 與 bom_download.php（鐵律8：前端藏按鈕≠擋得住直打網址）。
 */
function bvDlMatrix(PDO $db): array {
    static $m = null;
    if ($m !== null) return $m;
    require_once __DIR__ . '/../../src/common/attach_download_perm_lib.php';
    $uid = (int)($_SESSION['id'] ?? 0);
    if ($uid === 0 && ($_SESSION['userName'] ?? '') !== '') {
        try {
            $st = $db->prepare("SELECT id FROM user WHERE user_uname = ? AND state != 0 LIMIT 1");
            $st->execute([$_SESSION['userName']]);
            $uid = (int)($st->fetchColumn() ?: 0);
        } catch (Throwable $e) {}
    }
    try { $m = eg_adp_user_matrix($db, $uid, false); } catch (Throwable $e) { $m = ['enforced'=>false,'codes'=>[]]; }
    return $m;
}
/** 單一檔案能不能下載：$catIds 傳 null＝沒有附件紀錄的 NAS 圖面（一律視為公司內部） */
function bvCanDl(PDO $db, string $filename, ?string $catIds): bool {
    require_once __DIR__ . '/../../src/common/attach_download_perm_lib.php';
    $isCust = ($catIds === null) ? false : eg_adp_compute_is_customer($db, $catIds);
    return eg_adp_matrix_allow(bvDlMatrix($db), $filename, $isCust);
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
        echo json_encode(['success' => true, 'config' => $config ?: []]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── AJAX：儲存檔名標籤設定 ────────────────────────────────────────────────
if (isset($_POST['action']) && $_POST['action'] === 'save_file_tags_setting') {
    header('Content-Type: application/json');
    include_once '../../src/common/DBConnection.php';
    $tags_config = $_POST['tags_config'] ?? '[]';
    $user = $_SESSION['id'] ?? 'system';
    try {
        $pdo_t = (new DBConnection())->getPDO();
        // 已被「是否檢附報告」項目綁定的後綴不可修改／刪除
        require_once '../../src/common/order_report_lib.php';
        $__sfx = []; foreach ((array)json_decode((string)$tags_config, true) as $__t) { if (is_array($__t)) $__sfx[] = (string)($__t['suffix'] ?? ''); }
        foreach (orp_locked_suffixes($pdo_t) as $__ls) {
            if (!in_array($__ls, $__sfx, true)) { echo json_encode(['success' => false, 'message' => '檔名後綴「' . $__ls . '」已被「訂單追蹤－是否檢附報告」項目綁定，不可修改或刪除']); exit; }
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

// ── 自家 AJAX：d_id 模式檔案清單 ─────────────────────────────────────────
if (isset($_POST['action']) && $_POST['action'] === 'get_files_by_did') {
    header('Content-Type: application/json');
    try {
        $did = trim($_POST['d_id'] ?? '');
        $pk  = (int)($_POST['pk'] ?? 0);
        if (empty($did) && $pk <= 0) throw new Exception('缺少 d_id');
        include_once '../../src/common/DBConnection.php';
        require_once '../../src/common/part_scope_lib.php';
        $pdo2 = (new DBConnection())->getPDO();
        // 歸戶一律走 d_setting.d_id（整數 PK），不可再用料號文字把同名的別家主檔一起撈進來。
        // 圖面是唯一例外：bom.d_setting_id 有 82% 是空的，沒綁的仍列出但標示（見 part_scope_lib 說明）。
        $scope = eg_part_scope_resolve($pdo2, $pk, $did);
        $bom_rows = eg_part_scope_bom_rows($pdo2, $scope);
        // 2026-10-07 使用者要求：圖面查閱預設只載最新10筆BOM，超過的要按翻頁才載更多——
        // 實測有料號累積到 559 筆 BOM，逐筆跟 NAS 上萬個檔名比對（下方雙層迴圈）會慢到分鐘級。
        // $bom_rows 本來就是 Created_At DESC（最新在前），直接切頁即可，不必重新排序；
        // 只切「要掃描比對的這一頁」，不影響 $bom_rows 本身供其他用途（目前只有這裡用到）。
        $perPage = 10;
        $totalBoms = count($bom_rows);
        $totalPages = $totalBoms > 0 ? (int)ceil($totalBoms / $perPage) : 1;
        $drawPage = (int)($_POST['page'] ?? 1);
        if ($drawPage < 1) $drawPage = 1;
        if ($drawPage > $totalPages) $drawPage = $totalPages;
        $pageRows = array_slice($bom_rows, ($drawPage - 1) * $perPage, $perPage);
        // BOM 圖檔資料夾一律走設定鍵 bom_scan_dir（唯一實作 src/common/bom_dir_lib.php）。
        // 2026-08-25 起預設值改成 UNC `\\excellentnas\生產課\BOM\`：原本寫死的 Z: 是使用者
        // session 層級的持續連線，實測 `net use` 會變成「無法使用」，造成圖面時好時壞。
        require_once __DIR__ . '/../../src/common/bom_dir_lib.php';
        $scan_dir = eg_bom_fs_path(eg_bom_scan_dir($pdo2)); $url_dir = '/nas/';
        $files = [];
        // 載入 tags_config（自動檔名標籤設定）
        $tagsConfig = [];
        try {
            $tRow = $pdo2->query("SELECT param_value FROM system_parameters WHERE param_group='BOM_FILE_TAGS' AND param_key='tags_config'")->fetch(PDO::FETCH_ASSOC);
            if ($tRow) $tagsConfig = json_decode($tRow['param_value'], true) ?: [];
        } catch (Exception $_te) {}

        // 依檔名套用標籤的輔助函式
        $applyTags = function($filename) use ($tagsConfig) {
            $tags = [];
            $nameNoExt = pathinfo($filename, PATHINFO_FILENAME);
            foreach ($tagsConfig as $t) {
                $suffix = $t['suffix'] ?? '';
                if ($suffix !== '' && strpos($nameNoExt, $suffix) !== false) {
                    $tags[] = ['label' => $t['label'] ?? $suffix, 'color' => $t['color'] ?? '#777'];
                }
            }
            return $tags;
        };

        if (is_dir($scan_dir) && !empty($pageRows)) {
            // 檔名一律經 bom_dir_lib 轉回 UTF-8（UNC 中文路徑在 Windows 可能是 Big5，
            // 漏轉不會報錯、只會整批比對不到＝畫面變成「沒有圖面」）；
            // withMtime=false：這個資料夾有 1.9 萬個檔又在網路磁碟上，逐檔 stat 會慢到分鐘級
            $allF = array_column(eg_bom_scan($scan_dir, [], '', false), 'name');
            foreach ($pageRows as $row) {
                $bname = $row['bom']; $sqty = $row['sqty'];
                $bindFrom = $row['bind_from'] ?? null;
                $unbound  = !empty($row['unbound']);
                foreach ($allF as $fn) {
                    if ($fn==='.'||$fn==='..') continue;
                    if (strpos($fn, $bname) === 0) {
                        $ext = strtolower(pathinfo($fn, PATHINFO_EXTENSION));
                        if (in_array($ext, ['jpg','jpeg','png','pdf'])) {
                            $label = $bname . ($sqty !== null ? ' (Qty:'.$sqty.')' : '');
                            $files[] = ['path'=>$url_dir.$fn, 'type'=>$ext, 'name'=>$fn,
                                        'label'=>$label, 'tags'=>$applyTags($fn), 'is_plus'=>false,
                                        'bom'=>$bname, 'bind_from'=>$bindFrom,
                                        'unbound'=>$unbound ? 1 : 0,
                                        // NAS 掃描圖沒有附件紀錄＝沒有標籤，一律算公司內部（2D/3D 仍看副檔名）
                                        'can_dl'=>bvCanDl($pdo2, $fn, null) ? 1 : 0,
                                        'bom_client'=>$row['Client_Name'] ?? ''];
                        }
                    }
                }
            }
            // 排序：BOM 號碼新到舊；同一 BOM 內，檔名恰為純 BOM 號碼者最上（視為最新版），
            // 其後才是帶後綴的變體（如 B-xxx++、B-xxx ++）
            usort($files, function($a,$b){
                if ($a['bom'] !== $b['bom']) return strcmp($b['bom'], $a['bom']);
                $aPlain = (pathinfo($a['name'], PATHINFO_FILENAME) === $a['bom']) ? 0 : 1;
                $bPlain = (pathinfo($b['name'], PATHINFO_FILENAME) === $b['bom']) ? 0 : 1;
                if ($aPlain !== $bPlain) return $aPlain - $bPlain;
                return strcmp($a['name'], $b['name']);
            });
        }
        echo json_encode(['success'=>true, 'files'=>$files, 'erp_files'=>[],
            'total_boms'=>$totalBoms, 'page'=>$drawPage, 'per_page'=>$perPage, 'total_pages'=>$totalPages]);
    } catch (Exception $e) {
        echo json_encode(['success'=>false, 'message'=>$e->getMessage()]);
    }
    exit;
}

// ── AJAX：取得料號附件列表（供 bom_viewer 顯示）──────────────────────────
if (isset($_POST['action']) && $_POST['action'] === 'get_attachments_by_did') {
    header('Content-Type: application/json');
    try {
        // 歸戶鍵＝d_setting.d_id（整數 PK）。舊呼叫端只有文字料號時由 part_scope_lib 挑最新一筆，
        // 其餘同名主檔（不同客戶／版次）由畫面頂端的切換器提供，不再全部混在一起。
        $partNo = trim($_POST['d_id'] ?? '');
        $pk     = (int)($_POST['pk'] ?? 0);
        if (!$partNo && $pk <= 0) throw new Exception('缺少料號');
        include_once '../../src/common/DBConnection.php';
        require_once '../../src/common/part_scope_lib.php';
        $pdo2 = (new DBConnection())->getPDO();
        // 組合件：主件看得到子件的料號附件、子件看得到主件的（標示「主件 料號」「子件 料號」＋附件類型）。
        // 只展開「料號附件」；併入的報價／訂單附件仍只用本料號自己的範圍（$scopeBase／$didsBase）。
        $scope          = eg_part_scope_resolve($pdo2, $pk, $partNo, ['assembly' => true]);
        $scopeBase      = eg_part_scope_resolve($pdo2, $pk, $partNo);
        $dids           = $scope['dids'];
        $didsBase       = $scopeBase['dids'];
        $bindLabelByDid = $scope['bind_label_by_did'];
        if (empty($dids)) {
            echo json_encode(['success' => true, 'attachments' => []]);
            exit;
        }
        // 附件連結改走 Part_Attachment_API 的 download（見下方），不再需要 part_attach_url_dir 前綴
        // 附件清單（支援多筆 d_id）
        $ph = implode(',', array_fill(0, count($dids), '?'));
        $stmt = $pdo2->prepare("SELECT pa.id, pa.d_id, pa.filename, pa.original_name, pa.category_ids, pa.file_size, pa.note,
            pa.revision, pa.issue_stamp_date, pa.album_id, pa.process_tag,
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
        // 製程標籤：選到的內容剛好等於某個常用組合時顯示組合名稱（唯一實作 attach_proc_lib）
        $_pcMap = [];
        try {
            require_once __DIR__ . '/../../src/common/attach_proc_lib.php';
            $_tmp = array_map(function ($x) { $x['source'] = 'part'; return $x; }, $rows);
            foreach (eg_apc_attach_sel($pdo2, $_tmp) as $x) if (!empty($x['process_combo'])) $_pcMap[(int)$x['id']] = $x['process_combo'];
        } catch (Throwable $_e) {}
        // 類別名稱對照（順便取 is_own_drawing：自家出的圖才需要發行章日期，沒填要標紅提醒）
        $cats = [];
        $ownDrawCats = [];
        try {
            $cStmt = $pdo2->query("SELECT id, category_name, is_own_drawing FROM quotation_file_categories WHERE is_active = 1");
            foreach ($cStmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $cats[(int)$c['id']] = $c['category_name'];
                if (!empty($c['is_own_drawing'])) $ownDrawCats[(int)$c['id']] = true;
            }
        } catch (Exception $_e) {}
        // 相簿（產品照片這類標籤）：判定與相簿清單一律走共用庫 photo_album_lib，
        // 不在本頁再掃一次綁定（兩邊各刻一份必定走鐘＝鐵律4）
        require_once __DIR__ . '/../../src/common/photo_album_lib.php';
        $albumCatIds = pa_album_cat_ids($pdo2);
        $albums      = pa_album_list($pdo2, $dids);
        $albumNameOf = [];
        foreach ($albums as $a) $albumNameOf[(int)$a['id']] = $a['album_name'];
        /* 優選標籤（標籤設定的「優選顯示在 BOM 總覽的料號查閱畫面」）＝價格類文件，
           只有在 BOM 總表看得到加工單價的人可以看（唯一實作 pref_attach_lib）。
           這裡也要擋：同一批檔案在 part_viewer 鎖起來、在本頁卻照列，那道鎖等於沒有。
           有資格的人不受影響，照舊出現在「其他附件」分頁。 */
        require_once __DIR__ . '/../../src/common/pref_attach_lib.php';
        $prefCatIds = eg_pref_attach_cat_ids($pdo2);
        $hidePref   = $prefCatIds ? !eg_pref_attach_can_view($pdo2, (int)($_SESSION['id'] ?? 0)) : false;
        $result = [];
        foreach ($rows as $r) {
            if ($hidePref && eg_pref_attach_hit($r['category_ids'], $prefCatIds)) continue;
            $ext = strtolower(pathinfo($r['filename'], PATHINFO_EXTENSION));
            $catNames = [];
            $isOwnDraw = false;
            if ($r['category_ids']) {
                foreach (explode(',', $r['category_ids']) as $cid) {
                    $cid = (int)trim($cid);
                    if (isset($cats[$cid])) $catNames[] = $cats[$cid];
                    if (isset($ownDrawCats[$cid])) $isOwnDraw = true;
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
                'display_name'   => $r['original_name'] ?: $r['filename'],
                'url'            => $fileUrl,
                'can_dl'         => bvCanDl($pdo2, $r['filename'], $r['category_ids']) ? 1 : 0,
                'ext'            => $ext,
                'type'           => $type,
                'file_size'      => $r['file_size'] ?: '',
                'note'           => $r['note'] ?: '',
                'uploaded_by'    => $r['uploaded_by'] ?: '',
                'uploaded_at'    => substr($r['uploaded_at'] ?: '', 0, 16),
                'category_names' => $catNames,
                // 版次／發行章日期：只有料號附件（part_attachments）有這兩欄；
                // 發行章日期是圖面變更的新舊判定依據（ai-rules/15），檢視端也要看得到。
                'revision'         => ($r['revision'] === null ? '' : (string)$r['revision']),
                'issue_stamp_date' => $r['issue_stamp_date'] ?: '',
                'process_tag'      => (string)($r['process_tag'] ?? ''),
                'process_combo'    => $_pcMap[(int)$r['id']] ?? null,   // 製程標籤（與料號主檔附件清單同一欄；空＝共用圖）
                'is_own_drawing'   => $isOwnDraw ? 1 : 0,
                // is_album＝此附件屬於「以相簿檢視」的標籤（標籤設定勾的，不寫死標籤名稱）
                'is_album'         => pa_album_cat_of($r['category_ids'], $albumCatIds) > 0,
                'album_id'         => $r['album_id'] ? (int)$r['album_id'] : 0,
                'album_name'       => ($r['album_id'] && isset($albumNameOf[(int)$r['album_id']])) ? $albumNameOf[(int)$r['album_id']] : '',
                'bind_from'      => $bindLabelByDid[(int)$r['d_id']] ?? null,
                'source'         => 'other',
            ];
        }
        // 併入標記「show_in_other_attach」的報價附件／訂單附件（master_data_management.php 類別字典設定），
        // 不影響它們原本上傳位置（報價資料／訂單附件分頁）仍然照常顯示，這裡只是額外一併帶出。
        try {
            $showOtherIds = array_map('intval', $pdo2->query("SELECT id FROM quotation_file_categories WHERE show_in_other_attach=1")->fetchAll(PDO::FETCH_COLUMN));
            if ($showOtherIds && $didsBase) {
                $phD2 = implode(',', array_fill(0, count($didsBase), '?'));
                $catCond = implode(' OR ', array_fill(0, count($showOtherIds), 'FIND_IN_SET(?, a.category_ids)'));

                /* 「這份報價附件屬不屬於這個料號」一律走共用判定（唯一實作 quote_attach_scope_lib）：
                   linked_parts 有值→必須命中本料號（含別名綁定帶入的），NULL→才算整張報價單共用。
                   2026-10-15 修正：舊版只判「這張報價單裡有這個料號的品項」，完全沒看 linked_parts，
                   同一張報價單上**別的料號**的原圖會一起列進來（實測 24 個附件錯帶到 25 個料號頁），
                   D1A-61017-0B-00 的頁面上會列著 D1B-61017-0B-00 的原圖＝會真的拿錯圖去加工。 */
                require_once __DIR__ . '/../../src/common/quote_attach_scope_lib.php';
                $qBel = eg_quote_attach_scope_cond($scopeBase['part_nos'], $didsBase);
                $qStmt = $pdo2->prepare("SELECT a.id, a.filename, a.original_name, a.category_ids, a.file_size, a.uploaded_at,
                                                COALESCE(u.user_cname, a.uploaded_by) AS uploaded_by, a.quote_no
                                         FROM quotation_attachments a
                                         LEFT JOIN user u ON u.id = CAST(a.uploaded_by AS UNSIGNED)
                                         WHERE a.status='active' AND ($catCond) AND {$qBel['sql']}");
                $qStmt->execute(array_merge($showOtherIds, $qBel['params']));
                foreach ($qStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    if ($hidePref && eg_pref_attach_hit($r['category_ids'], $prefCatIds)) continue;   // 價格類文件同樣要擋
                    $ext = strtolower(pathinfo($r['filename'], PATHINFO_EXTENSION));
                    $catNames = [];
                    foreach (array_filter(explode(',', (string)$r['category_ids'])) as $cid) { if (isset($cats[(int)$cid])) $catNames[] = $cats[(int)$cid]; }
                    $result[] = [
                        'id'             => 'q' . $r['id'],
                        'filename'       => $r['filename'],
                        'display_name'   => $r['original_name'] ?: $r['filename'],
                        'url'            => '../../src/store/Quotation_File_API.php?action=download&quote_no=' . urlencode($r['quote_no']) . '&filename=' . urlencode($r['filename']),
                        'can_dl'         => bvCanDl($pdo2, $r['filename'], $r['category_ids']) ? 1 : 0,
                        'ext'            => $ext,
                        'type'           => in_array($ext, ['jpg','jpeg','png','gif','webp','bmp']) ? 'image' : ($ext === 'pdf' ? 'pdf' : 'other'),
                        'file_size'      => $r['file_size'] ?: '',
                        'note'           => '來自報價單 ' . $r['quote_no'],
                        'uploaded_by'    => $r['uploaded_by'] ?: '',
                        'uploaded_at'    => substr($r['uploaded_at'] ?: '', 0, 16),
                        'category_names' => $catNames,
                        'bind_from'      => null,
                        'source'         => 'quote',
                    ];
                }

                $oStmt = $pdo2->prepare("SELECT a.id, a.filename, a.original_name, a.category_ids, a.file_size, a.uploaded_at,
                                                COALESCE(u.user_cname, a.uploaded_by) AS uploaded_by, ot.Order_oo, ot.d_id AS part_text
                                         FROM order_attachments a
                                         JOIN order_track src ON src.Order_id = a.order_id
                                         JOIN order_track ot ON ot.Order_oo = src.Order_oo
                                         LEFT JOIN user u ON u.id = a.uploaded_by
                                         WHERE a.status='active' AND ot.d_id_ID IN ($phD2) AND ($catCond)");
                $oStmt->execute(array_merge($didsBase, $showOtherIds));
                // 多頁文件若已指定「這個料號的原圖／其他標籤在第幾頁」，這裡也只列那幾頁
                // （與「訂單／報價」分頁同一套資料：order_attachment_pages／order_attachment_tag_pages）；
                // 沒有指定頁的檔案完全維持原樣。表不存在＝沒人用過，略過。
                $pgOrigin = []; $pgTag = [];
                try {
                    foreach ($pdo2->query("SELECT filename, order_oo, part_no, pages FROM order_attachment_pages")->fetchAll(PDO::FETCH_ASSOC) as $pr) {
                        $pgOrigin[$pr['order_oo'] . '|' . $pr['filename']][(string)$pr['part_no']] = $pr['pages'];
                    }
                } catch (Exception $_pe) {}
                try {
                    foreach ($pdo2->query("SELECT filename, order_oo, category_id, part_no, pages FROM order_attachment_tag_pages")->fetchAll(PDO::FETCH_ASSOC) as $tr) {
                        $pgTag[$tr['order_oo'] . '|' . $tr['filename']][(int)$tr['category_id']][(string)$tr['part_no']] = $tr['pages'];
                    }
                } catch (Exception $_pe) {}
                $seenOA = [];
                require_once __DIR__ . '/../../src/common/order_attach_cat_lib.php';
                $oaBound = eg_oa_bound_map($pdo2);
                foreach ($oStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    // 附件已綁定到別的料號（例：GT3045 的原圖）就不出現在這個料號頁面
                    if (!eg_oa_visible_for_part($oaBound, (string)$r['Order_oo'], (string)$r['filename'], (string)($r['part_text'] ?? ''))) continue;
                    // 同訂單編號底下共用附件可能掛在多列（複製），同一份實體檔案只列一次
                    $dk = $r['Order_oo'] . '|' . $r['filename'];
                    if (isset($seenOA[$dk])) continue;
                    $seenOA[$dk] = true;
                    if ($hidePref && eg_pref_attach_hit($r['category_ids'], $prefCatIds)) continue;   // 價格類文件同樣要擋
                    $ext = strtolower(pathinfo($r['filename'], PATHINFO_EXTENSION));
                    $catNames = [];
                    foreach (array_filter(explode(',', (string)$r['category_ids'])) as $cid) { if (isset($cats[(int)$cid])) $catNames[] = $cats[(int)$cid]; }
                    $oUrl = '../../src/store/Order_Attachment_API.php?action=download&id=' . (int)$r['id'];
                    $oName = $r['original_name'] ?: $r['filename'];
                    $pgKey = $r['Order_oo'] . '|' . $r['filename'];
                    $pgList = [];
                    $ptx = (string)($r['part_text'] ?? ''); if ($ptx !== '' && isset($pgOrigin[$pgKey][$ptx])) $pgList[] = $pgOrigin[$pgKey][$ptx];
                    $pgLabel = '原圖';
                    if (!$pgList) {
                        foreach (array_filter(explode(',', (string)$r['category_ids'])) as $cid) {
                            $cid = (int)$cid;
                            if (!in_array($cid, $showOtherIds, true) || !isset($pgTag[$pgKey][$cid])) continue;
                            if ($ptx !== '' && isset($pgTag[$pgKey][$cid][$ptx])) $pgList[] = $pgTag[$pgKey][$cid][$ptx];
                            if ($pgList) { $pgLabel = $cats[$cid] ?? ''; break; }
                        }
                    }
                    if ($pgList) {
                        $pgStr = implode(',', $pgList);
                        $oUrl  .= '&pages=' . rawurlencode($pgStr);
                        $oName .= '（' . $pgLabel . ' 第' . $pgStr . '頁）';
                    }
                    $result[] = [
                        'id'             => 'o' . $r['id'],
                        'filename'       => $r['filename'],
                        'display_name'   => $oName,
                        'url'            => $oUrl,
                        'can_dl'         => bvCanDl($pdo2, $r['filename'], $r['category_ids']) ? 1 : 0,
                        'ext'            => $ext,
                        'type'           => in_array($ext, ['jpg','jpeg','png','gif','webp','bmp']) ? 'image' : ($ext === 'pdf' ? 'pdf' : 'other'),
                        'file_size'      => $r['file_size'] ?: '',
                        'note'           => '來自訂單 ' . $r['Order_oo'],
                        'uploaded_by'    => $r['uploaded_by'] ?: '',
                        'uploaded_at'    => substr($r['uploaded_at'] ?: '', 0, 16),
                        'category_names' => $catNames,
                        'bind_from'      => null,
                        'source'         => 'order',
                    ];
                }
            }
        } catch (Exception $_e) {
            /* 刻意不中斷：併入失敗時料號附件本身仍要列得出來。但**不可以靜默吞掉**——
               這一段壞掉時畫面只會少東西、完全不報錯，沒有 log 就查不出為什麼少檔案。 */
            error_log('bom_viewer get_attachments_by_did 併入報價/訂單附件失敗: ' . $_e->getMessage());
        }
        /* 組合圖（.iam）：與料號主檔的附件清單同一套呈現（唯一關聯實作 part_assembly_lib）——
           組合那一列底下掛零件清單，「同一個料號底下」的零件不再平鋪一列（別的料號的零件在
           它自己的料號仍是獨立附件，這裡只標示引用）。 */
        try {
            require_once __DIR__ . '/../../src/common/part_assembly_lib.php';
            $hideIds = [];
            foreach ($result as &$ar) {
                if (($ar['source'] ?? '') !== 'other' || ($ar['ext'] ?? '') !== 'iam') continue;
                $asmId = (int)$ar['id'];
                $st = $pdo2->prepare("SELECT d_id FROM part_attachments WHERE id=?");
                $st->execute([$asmId]);
                $asmD = (int)$st->fetchColumn();
                $ar['asm_comps'] = [];
                foreach (eg_pasm_components($pdo2, $asmId) as $c) {
                    $ar['asm_comps'][] = [
                        'name'    => (string)($c['original_name'] ?: $c['filename']),
                        'part_no' => (string)($c['part_no'] ?? ''),
                        'ref'     => ((int)$c['d_id'] !== $asmD) ? 1 : 0,
                    ];
                    if ((int)$c['d_id'] === $asmD) $hideIds[(int)$c['id']] = true;
                }
            }
            unset($ar);
            if ($hideIds) {
                $result = array_values(array_filter($result, function ($r) use ($hideIds) {
                    return !(($r['source'] ?? '') === 'other' && isset($hideIds[(int)$r['id']]));
                }));
            }
        } catch (Throwable $_e) {}
        // 併入的報價／訂單附件是接在料號附件後面，整體再依上傳時間由新到舊排一次（同時間維持原順序）
        foreach ($result as $_i => &$_r) { $_r['_ord'] = $_i; }
        unset($_r);
        usort($result, function ($a, $b) {
            $c = strcmp((string)($b['uploaded_at'] ?? ''), (string)($a['uploaded_at'] ?? ''));
            return $c !== 0 ? $c : ($a['_ord'] <=> $b['_ord']);
        });
        foreach ($result as &$_r) { unset($_r['_ord']); }
        unset($_r);
        echo json_encode(['success' => true, 'attachments' => $result, 'albums' => $albums], JSON_UNESCAPED_UNICODE);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── AJAX：取得報價單附件（報價資料分頁，唯讀；需 quotation_view 權限）──────
if (isset($_POST['action']) && $_POST['action'] === 'get_quote_attachments_by_did') {
    header('Content-Type: application/json');
    try {
        $partNo = trim($_POST['d_id'] ?? '');
        $pk     = (int)($_POST['pk'] ?? 0);
        if (!$partNo && $pk <= 0) throw new Exception('缺少料號');
        include_once '../../src/common/DBConnection.php';
        require_once __DIR__ . '/../../src/common/rbac.php';
        require_once __DIR__ . '/../../src/common/part_scope_lib.php';
        $pdo2 = (new DBConnection())->getPDO();
        // 權限守門：報價資料查閱沿用報價單「檢視」權限（quotation_view）；無權限一律回空
        $feats = rbac_user_features($pdo2, (int)($_SESSION['id'] ?? 0));
        if (!rbac_has($feats, 'quotation_view')) {
            echo json_encode(['success' => true, 'attachments' => [], 'no_perm' => true]);
            exit;
        }
        // 歸戶鍵＝d_setting.d_id（整數 PK），不再用文字把同名的別家主檔一起撈進來
        // 組合件：主件／子件的報價附件互看（標示「主件 料號」「子件 料號」）
        $scope   = eg_part_scope_resolve($pdo2, $pk, $partNo, ['assembly' => true]);
        $partNo  = $scope['part_no'];
        $ownDids = $scope['pk'] > 0 ? [$scope['pk']] : [];
        if (empty($ownDids)) { echo json_encode(['success' => true, 'attachments' => []]); exit; }
        $linkedParts       = $scope['bind_label_by_did'];
        $bindLabelByPartNo = $scope['bind_label_by_part_no'];
        $bindLabelByDid    = $scope['bind_label_by_did'];
        $allPartNos        = $scope['part_nos'];
        $dids              = $scope['dids'];
        // 報價附件：linked_parts JSON 含此料號（或綁定料號），或 linked_parts NULL 且該報價單包含此料號（或綁定料號）
        // 這一套判定本來就寫在這裡且是對的，2026-10-15 原樣抽成共用庫讓其他兩處（其他附件分頁、
        // pref_attach_lib 優選附件）也走同一份，條件一字未改＝本分頁行為完全不變。
        // status='active'：只顯示正式附件，隱藏 temp(未存檔)/pending(補件待審)/trash(已否決)
        require_once __DIR__ . '/../../src/common/quote_attach_scope_lib.php';
        $qBel = eg_quote_attach_scope_cond($allPartNos, $dids);
        $sql = "SELECT a.id, a.filename, a.original_name, a.category_ids, a.file_size, a.quote_no, a.linked_parts,
                       COALESCE(u.user_cname, a.uploaded_by) AS uploaded_by, a.uploaded_at
                FROM quotation_attachments a
                LEFT JOIN user u ON u.id = CAST(a.uploaded_by AS UNSIGNED)
                WHERE a.status = 'active' AND {$qBel['sql']}
                ORDER BY a.uploaded_at DESC";
        $stmt = $pdo2->prepare($sql);
        $stmt->execute($qBel['params']);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // linked_parts 為 NULL 分支：靠 quote_no 對應的品項料號判斷是否「只透過綁定料號才對得上」
        $quoteBindLabel = [];
        if ($linkedParts) {
            try {
                $qnos = array_values(array_unique(array_column($rows, 'quote_no')));
                if ($qnos) {
                    $qph = implode(',', array_fill(0, count($qnos), '?'));
                    $mapStmt = $pdo2->prepare("SELECT DISTINCT ql.quote_no, qi.d_setting_d_id FROM quotation_item qi
                                                JOIN quotation_list ql ON ql.quote_id = qi.quote_id
                                                WHERE ql.quote_no IN ($qph)");
                    $mapStmt->execute($qnos);
                    $qnoDids = [];
                    foreach ($mapStmt->fetchAll(PDO::FETCH_ASSOC) as $m) $qnoDids[$m['quote_no']][] = (int)$m['d_setting_d_id'];
                    foreach ($qnoDids as $qno => $dl) {
                        if (array_intersect($dl, $ownDids)) continue;   // 本身料號的品項就對得上，不算綁定帶入
                        foreach ($dl as $d0) { if (isset($bindLabelByDid[$d0])) { $quoteBindLabel[$qno] = $bindLabelByDid[$d0]; break; } }
                    }
                }
            } catch (Exception $_e) {}
        }
        // 類別名稱對照
        $cats = [];
        try {
            foreach ($pdo2->query("SELECT id, category_name FROM quotation_file_categories WHERE is_active=1")->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $cats[(int)$c['id']] = $c['category_name'];
            }
        } catch (Exception $_e) {}
        $qDlBase = '../../src/store/Quotation_File_API.php';
        $result = [];
        foreach ($rows as $r) {
            $ext = strtolower(pathinfo($r['filename'], PATHINFO_EXTENSION));
            $catNames = [];
            if ($r['category_ids']) {
                foreach (explode(',', $r['category_ids']) as $cid) {
                    $cid = (int)trim($cid);
                    if (isset($cats[$cid])) $catNames[] = $cats[$cid];
                }
            }
            $bindFrom = null;
            $lpJson = $r['linked_parts'] ? json_decode($r['linked_parts'], true) : null;
            if (is_array($lpJson)) {
                if (!in_array($partNo, $lpJson, true)) {
                    foreach ($lpJson as $x) { if (isset($bindLabelByPartNo[$x])) { $bindFrom = $bindLabelByPartNo[$x]; break; } }
                }
            } else {
                $bindFrom = $quoteBindLabel[$r['quote_no']] ?? null;
            }
            $result[] = [
                'id'             => (int)$r['id'],
                'filename'       => $r['filename'],
                'display_name'   => $r['original_name'] ?: $r['filename'],
                'url'            => $qDlBase . '?action=download&quote_no=' . urlencode($r['quote_no']) . '&filename=' . urlencode($r['filename']),
                'can_dl'         => bvCanDl($pdo2, $r['filename'], $r['category_ids']) ? 1 : 0,
                'ext'            => $ext,
                'file_size'      => $r['file_size'] ?: '',
                'note'           => '',
                'uploaded_by'    => $r['uploaded_by'] ?: '',
                'uploaded_at'    => substr($r['uploaded_at'] ?: '', 0, 16),
                'category_names' => $catNames,
                'quote_no'       => $r['quote_no'],
                'bind_from'      => $bindFrom,
                'source'         => 'quote',
            ];
        }
        // ── 綁定到報價單的「料號附件」（2026-09-08 使用者回報）────────────────
        //   料號附件那邊勾了「與報價單共用」的標籤可以綁定報價單；綁了之後這裡也要
        //   一起列進對應的報價單群組，否則使用者綁完在這一頁還是看不到。
        //   **檔案本體是料號附件那一份**（不複製），所以下載網址走 Part_Attachment_API，
        //   過濾規則（批圖工作檔、價格類標籤）也一律比照本頁對料號附件的處理，
        //   否則會從這個入口繞過那些限制。
        try {
            require_once __DIR__ . '/../../src/common/part_attach_link_lib.php';
            $boundRows = pal_bound_part_attachments_for_dids($pdo2, $dids);
            if ($boundRows) {
                require_once __DIR__ . '/../../src/common/imgedit_visibility.php';
                $boundRows = imgedit_filter_attachment_rows($pdo2, $boundRows, (int)($_SESSION['id'] ?? 0));
                $boundRows = imgedit_strip_workfiles($boundRows, $pdo2);
                require_once __DIR__ . '/../../src/common/pref_attach_lib.php';
                $prefCatIds2 = eg_pref_attach_cat_ids($pdo2);
                $hidePref2   = $prefCatIds2 ? !eg_pref_attach_can_view($pdo2, (int)($_SESSION['id'] ?? 0)) : false;
                foreach ($boundRows as $r) {
                    if ($hidePref2 && eg_pref_attach_hit($r['category_ids'], $prefCatIds2)) continue;
                    $ext = strtolower(pathinfo($r['filename'], PATHINFO_EXTENSION));
                    $catNames = [];
                    foreach (array_filter(array_map('trim', explode(',', (string)$r['category_ids']))) as $cid) {
                        if (isset($cats[(int)$cid])) $catNames[] = $cats[(int)$cid];
                    }
                    $result[] = [
                        'id'             => (int)$r['id'],
                        'filename'       => $r['filename'],
                        'display_name'   => $r['original_name'] ?: $r['filename'],
                        'url'            => '../../src/store/Part_Attachment_API.php?action=download&id=' . (int)$r['id'],
                        'can_dl'         => bvCanDl($pdo2, $r['filename'], $r['category_ids']) ? 1 : 0,
                        'ext'            => $ext,
                        'file_size'      => $r['file_size'] ?: '',
                        'note'           => (string)($r['note'] ?? ''),
                        'uploaded_by'    => $r['uploaded_by'] ?: '',
                        'uploaded_at'    => substr($r['uploaded_at'] ?: '', 0, 16),
                        'category_names' => $catNames,
                        'quote_no'       => $r['quote_no'],
                        'maker_no'       => (string)($r['maker_no'] ?? ''),
                        'maker_name'     => (string)($r['maker_name'] ?? ''),
                        'bind_from'      => $bindLabelByDid[(int)$r['d_id']] ?? null,
                        'revision'         => ($r['revision'] === null ? '' : (string)$r['revision']),
                        'issue_stamp_date' => $r['issue_stamp_date'] ?: '',
                        // from_part＝這是料號附件綁過來的（畫面標示用），不是 quotation_attachments 的列
                        'from_part'      => 1,
                        'source'         => 'quote',
                    ];
                }
            }
        } catch (Exception $_e) {}
        echo json_encode(['success' => true, 'attachments' => $result]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── AJAX：取得訂單附件（訂單附件分頁，唯讀）─────────────────────────────
if (isset($_POST['action']) && $_POST['action'] === 'get_order_attachments_by_did') {
    header('Content-Type: application/json');
    try {
        $partNo = trim($_POST['d_id'] ?? '');
        $pk     = (int)($_POST['pk'] ?? 0);
        if (!$partNo && $pk <= 0) throw new Exception('缺少料號');
        include_once '../../src/common/DBConnection.php';
        require_once __DIR__ . '/../../src/common/part_scope_lib.php';
        $pdo2 = (new DBConnection())->getPDO();

        // 歸戶鍵＝d_setting.d_id（整數 PK），不再用文字把同名的別家主檔一起撈進來
        $scope = eg_part_scope_resolve($pdo2, $pk, $partNo);
        if ($scope['pk'] <= 0) { echo json_encode(['success' => true, 'attachments' => []]); exit; }
        $bindLabelByDid = $scope['bind_label_by_did'];
        $dids           = $scope['dids'];
        $ph = implode(',', array_fill(0, count($dids), '?'));

        // order_attachments 建單當下就已把料號歸屬解析為真實 order_id（見 _NewOrder_Track222.php 的
        // create_orders_from_quotes／or_new），這裡直接 join order_track 依 d_id_ID 找即可，
        // 不需要像報價附件那樣另外解析 linked_parts JSON
        $sql = "SELECT a.id, a.filename, a.original_name, a.category_ids, a.file_size,
                       COALESCE(u.user_cname, a.uploaded_by) AS uploaded_by, a.uploaded_at,
                       ot.Order_oo, ot.d_id, ot.d_id_ID, ot.Order_date, ot.Delivery_date, ot.Qty, ot.Client_name, ot.quote_no
                FROM order_attachments a
                JOIN order_track src ON src.Order_id = a.order_id
                JOIN order_track ot ON ot.Order_oo = src.Order_oo
                LEFT JOIN user u ON u.id = a.uploaded_by
                WHERE a.status='active' AND ot.d_id_ID IN ($ph)
                ORDER BY a.uploaded_at DESC";
        $stmt = $pdo2->prepare($sql);
        $stmt->execute($dids);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $cats = [];
        try {
            foreach ($pdo2->query("SELECT id, category_name FROM quotation_file_categories WHERE is_active=1")->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $cats[(int)$c['id']] = $c['category_name'];
            }
        } catch (Exception $_e) {}
        $dlBase = '../../src/store/Order_Attachment_API.php';
        $result = [];
        // 同一訂單編號＋同一份實體檔案只顯示一列：一張訂單編號底下若有多列料號（同料號分行或多料號），
        // 「共用附件」在建單時會被複製掛到每一列（見 _NewOrder_Track.php 的 eg_sync_shared_order_attachments），
        // 實體檔案其實只有一份；這裡不去重會讓使用者只上傳一個附件卻在本頁看到兩個。
        $seenOrderFile = [];
        // 客戶訂單 PDF 內各料號原圖所在頁（Order_Attachment_API 的 order_attachment_pages；表不存在＝沒人用過，略過）
        $pageMap = [];
        try {
            $pq = $pdo2->query("SELECT filename, order_oo, part_no, pages FROM order_attachment_pages");
            foreach ($pq->fetchAll(PDO::FETCH_ASSOC) as $pr) { $pageMap[$pr['order_oo'] . '|' . $pr['filename']][$pr['part_no']] = $pr['pages']; }
        } catch (Exception $_e) {}
        // 原圖以外標籤的各料號所在頁（order_attachment_tag_pages）：[訂單編號|檔名][標籤id][料號]=頁碼
        $tagPageMap = [];
        try {
            $tq = $pdo2->query("SELECT filename, order_oo, category_id, part_no, pages FROM order_attachment_tag_pages");
            foreach ($tq->fetchAll(PDO::FETCH_ASSOC) as $tr) { $tagPageMap[$tr['order_oo'] . '|' . $tr['filename']][(int)$tr['category_id']][$tr['part_no']] = $tr['pages']; }
        } catch (Exception $_e) {}
        // 已綁定到別的料號的附件，不出現在這個料號的頁面（綁定值唯一判定 order_attach_cat_lib）
        require_once __DIR__ . '/../../src/common/order_attach_cat_lib.php';
        $oaBound = eg_oa_bound_map($pdo2);
        $rows = array_values(array_filter($rows, function ($r) use ($oaBound) {
            return eg_oa_visible_for_part($oaBound, (string)$r['Order_oo'], (string)$r['filename'], (string)$r['d_id']);
        }));
        $partsOfGroup = [];
        foreach ($rows as $r) { $partsOfGroup[$r['Order_oo'] . '|' . $r['filename']][$r['d_id']] = true; }
        foreach ($rows as $r) {
            $dedupKey = $r['Order_oo'] . '|' . $r['filename'];
            if (isset($seenOrderFile[$dedupKey])) continue;
            $seenOrderFile[$dedupKey] = true;
            $originPages = [];
            foreach (array_keys($partsOfGroup[$dedupKey] ?? []) as $pp) {
                if (isset($pageMap[$dedupKey][$pp])) $originPages[] = $pageMap[$dedupKey][$pp];
            }
            $originPages = implode(',', $originPages);
            $ext = strtolower(pathinfo($r['filename'], PATHINFO_EXTENSION));
            $catNames = [];
            if ($r['category_ids']) {
                foreach (explode(',', $r['category_ids']) as $cid) {
                    $cid = (int)trim($cid);
                    if (isset($cats[$cid])) $catNames[] = $cats[$cid];
                }
            }
            // 有指定原圖頁：本列維持「客戶訂單」等標籤（拿掉原圖，避免整份被當成原圖），原圖另列一筆（見迴圈尾）
            if ($originPages !== '') $catNames = array_values(array_filter($catNames, fn($n) => $n !== '原圖'));
            // 其他標籤若有指定頁：同樣拿掉，改另列「只含那幾頁」的一筆
            $tagEntries = []; $stripNames = [];
            foreach (($tagPageMap[$dedupKey] ?? []) as $tcid => $byPart) {
                if (!isset($cats[$tcid])) continue;
                $tp = [];
                foreach (array_keys($partsOfGroup[$dedupKey] ?? []) as $pp) { if (isset($byPart[$pp])) $tp[] = $byPart[$pp]; }
                if (!$tp) continue;
                $tagEntries[$tcid] = implode(',', $tp);
                $stripNames[] = $cats[$tcid];
            }
            // 拿掉已另列的標籤；但若拿完整份檔案就沒有任何標籤（畫面上變成「沒標籤的附件」），就保留原標籤
            $left = array_values(array_filter($catNames, fn($n) => !in_array($n, $stripNames, true)));
            // 標籤全都已拆成「指定頁」另列時，整份檔案那一筆就不再顯示（否則同一個標籤會重複出現：整份＋指定頁）
            $hideBase = false;
            if ($left) $catNames = $left;
            elseif ($tagEntries || $originPages !== '') $hideBase = true;
            $bindFrom = isset($bindLabelByDid[(int)$r['d_id_ID']]) ? $bindLabelByDid[(int)$r['d_id_ID']] : null;
            $baseEntry = [
                'id'             => (int)$r['id'],
                'filename'       => $r['filename'],
                'display_name'   => $r['original_name'] ?: $r['filename'],
                'open_page'      => 0,
                'url'            => $dlBase . '?action=download&id=' . (int)$r['id'],
                'can_dl'         => bvCanDl($pdo2, $r['filename'], $r['category_ids']) ? 1 : 0,
                'ext'            => $ext,
                'file_size'      => $r['file_size'] ?: '',
                'note'           => '訂單 ' . $r['Order_oo'],
                'uploaded_by'    => $r['uploaded_by'] ?: '',
                'uploaded_at'    => substr($r['uploaded_at'] ?: '', 0, 16),
                'category_names' => $catNames,
                'bind_from'      => $bindFrom,
                'source'         => 'order',
                'order_oo'       => $r['Order_oo'],
                'order_date'     => $r['Order_date'] ? substr($r['Order_date'], 0, 10) : null,
                'delivery_date'  => $r['Delivery_date'] ? substr($r['Delivery_date'], 0, 10) : null,
                'qty'            => $r['Qty'] !== null ? (int)$r['Qty'] : null,
                'client_name'    => $r['Client_name'] ?: null,
                'quote_no'       => $r['quote_no'] ?: null,
            ];
            if (!$hideBase) $result[] = $baseEntry;
            if ($originPages !== '') {
                $one = $baseEntry;
                $one['display_name']   = $one['display_name'] . '（原圖 第' . $originPages . '頁）';
                $one['url']            = $one['url'] . '&pages=' . rawurlencode($originPages);   // 後端只輸出這幾頁
                $one['open_page']      = 0;
                $one['category_names'] = ['原圖'];
                $one['origin_entry']   = true;
                $result[] = $one;
            }
            foreach ($tagEntries as $tcid => $tpages) {
                $one = $baseEntry;
                $one['display_name']   = $one['display_name'] . '（' . $cats[$tcid] . ' 第' . $tpages . '頁）';
                $one['url']            = $one['url'] . '&pages=' . rawurlencode($tpages);
                $one['open_page']      = 0;
                $one['category_names'] = [$cats[$tcid]];
                $result[] = $one;
            }
        }
        echo json_encode(['success' => true, 'attachments' => $result]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── 模式判斷：?bom=… 或 ?d_id=… ─────────────────────────────────────────
$bom  = trim($_GET['bom']  ?? '');
$d_id = trim($_GET['d_id'] ?? '');
$pk   = (int)($_GET['pk'] ?? 0);   // d_setting.d_id（整數 PK）＝精確指名要看哪一筆料號主檔
$mode = '';   // 'bom' | 'did'

if (!empty($bom)) {
    $mode = 'bom';
} elseif (!empty($d_id) || $pk > 0) {
    $mode = 'did';
} else {
    die('缺少 BOM 或 d_id 參數');
}

// ── 料號主檔歸戶（唯一實作 src/common/part_scope_lib.php）─────────────────
// 同一個料號文字可能對到多筆主檔（不同客戶／版次）；一律鎖定其中一筆，
// 其餘由畫面頂端的切換器提供，不再把別家的圖面／附件混進來。
$partScope  = ['pk'=>0, 'part_no'=>$d_id, 'exact'=>false, 'candidates'=>[]];
if ($mode === 'did') {
    try {
        include_once __DIR__ . '/../../src/common/DBConnection.php';
        require_once __DIR__ . '/../../src/common/part_scope_lib.php';
        $pdoScope  = (new DBConnection())->getPDO();
        $partScope = eg_part_scope_resolve($pdoScope, $pk, $d_id);
        if ($partScope['part_no'] !== '') $d_id = $partScope['part_no'];
    } catch (Exception $e) { /* 解析失敗就退回文字模式，不要整頁死掉 */ }
    $bom = $d_id;   // 用作標題顯示
}
$bom_safe = htmlspecialchars($bom, ENT_QUOTES, 'UTF-8');

// ── 批圖編輯器按鈕權限（imgedit 模組；與 image_editor.php 進入時同一套判定）──
// 未被指派「批圖使用者」角色者不顯示按鈕；判定失敗預設不顯示（editor 進入時仍有自身閘門）。
$imgeditCanUse = false;
try {
    include_once __DIR__ . '/../../src/common/DBConnection.php';
    require_once __DIR__ . '/../../src/common/imgedit_permission.php';
    $pdoPerm    = (new DBConnection())->getPDO();
    $permUid    = (int)($_SESSION['id'] ?? 0);
    $permStatus = (int)($_SESSION['status'] ?? 0);
    // session 缺 status/id 時回查 user 表補上，避免管理者判定落空
    if (($permStatus === 0 || $permUid === 0) && ($_SESSION['userName'] ?? '') !== '') {
        $stS = $pdoPerm->prepare("SELECT id, user_status FROM user WHERE user_uname = ? AND state != 0 LIMIT 1");
        $stS->execute([$_SESSION['userName']]);
        if ($rS = $stS->fetch(PDO::FETCH_ASSOC)) {
            if ($permUid === 0)    $permUid    = (int)$rS['id'];
            if ($permStatus === 0) $permStatus = (int)$rS['user_status'];
        }
    }
    $imgeditCanUse = imgedit_can_use($pdoPerm, $permUid, in_array($permStatus, [9, 90], true));
} catch (Exception $e) {
    $imgeditCanUse = false;
}

// ── 分頁權限（僅 did 模式有「訂單／報價 / 其他附件」分頁；唯讀查閱）────────────
// 圖面：一律開放。報價（訂單／報價分頁內的報價區塊）：需 quotation_view（沿用報價單檢視權限）。
// 其他附件：過渡期 — 未指派 master_data 角色者維持開放；已指派則需 md_attach_view。
$canQuoteView = false;
$canOtherView = true;
$canPartAttachEdit = false;
try {
    require_once __DIR__ . '/../../src/common/rbac.php';
    if (empty($pdoPerm)) {
        include_once __DIR__ . '/../../src/common/DBConnection.php';
        $pdoPerm = (new DBConnection())->getPDO();
    }
    $uidF = (int)($permUid ?? ($_SESSION['id'] ?? 0));
    $featsF = rbac_user_features($pdoPerm, $uidF);
    $isAdminF = rbac_has($featsF, 'all');
    $canQuoteView = $isAdminF || rbac_has($featsF, 'quotation_view');
    $rq = $pdoPerm->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.role_id=ur.role_id WHERE ur.user_id=? AND r.module='master_data' LIMIT 1");
    $rq->execute([$uidF]);
    $hasMdRole = (bool)$rq->fetchColumn();
    $canOtherView = $isAdminF || !$hasMdRole || rbac_has($featsF, 'md_attach_view');
    // 「前往編輯附件」按鈕（開新分頁到 master_data_management.php）：本頁附件一律唯讀，
    // 沒有編輯權限的人點過去也只會看到一樣的唯讀畫面，故按鈕本身要卡權限、不是卡在對岸頁面
    // （2026-10-12 使用者交辦）。權限碼與 master_data_management.php 的 $can_part_attach 同一套。
    $canPartAttachEdit = $isAdminF
        || rbac_has($featsF, 'md_attach_upload')
        || rbac_has($featsF, 'md_attach_edit')
        || rbac_has($featsF, 'md_attach_delete');
} catch (Exception $_e) { $canQuoteView = false; $canOtherView = true; $canPartAttachEdit = false; }

// 開啟時預選分頁：?tab=drawing|quote|other|order_attach（預設自動挑第一個有資料的分頁）
$initTab = trim($_GET['tab'] ?? '');
if (!in_array($initTab, ['drawing','quote','other','order_attach'], true)) $initTab = '';
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>圖面查閱 — <?= $bom_safe ?></title>
    <link href="../../resource/css/bootstrap.css" rel="stylesheet">
    <link href="../../resource/css/font-awesome.css" rel="stylesheet">
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; background: #f5f5f5; overflow: hidden; }
        .main-wrap { display: flex; height: 100vh; overflow: hidden; }

        /* ── 左側檔案列表面板 ──
           寬度 280→340px（2026-09-10 使用者回報）：三個分頁鈕（圖面查閱／訂單／報價／其他附件）
           連圖示與筆數徽章一起量測，最少要 290px（筆數 3 位數時 316px），280px 扣掉直向捲軸只剩
           約 265px＝筆數被切掉、面板底下還長出一條左右拉桿。overflow-x:hidden 是第二道保險
           （面板內只有清單與說明文字，本來就都會自動換行，不靠橫向捲動）。 */
        #file-panel {
            width: 340px; min-width: 180px; overflow-y: auto; overflow-x: hidden; height: 100vh;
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

        /* ── 分頁切換列（僅 did 模式：圖面查閱 / 訂單／報價 / 其他附件）── */
        #bom-tabbar { display: flex; border-bottom: 1px solid #e0d3c0; background: #faf5ec; }
        /* 分頁鈕本身改成 flex：面板真的被縮到很窄時（使用者自行拉小視窗、或往後多一個分頁），
           被截掉的是「文字」而不是最右邊的筆數徽章——徽章 flex:none 永遠完整顯示。
           flex-basis 刻意用 auto 不用 0：用 0 會把空間「平均」分給三個分頁，
           最長的「訂單／報價」在筆數變成 3 位數時就會被擠掉一個字（總寬其實還夠）。 */
        .bom-tab {
            flex: 1 1 auto; min-width: 0; display: flex; align-items: center; justify-content: center; gap: 3px;
            text-align: center; padding: 8px 4px; font-size: 12.5px; cursor: pointer;
            color: #8a6a3f; border-bottom: 3px solid transparent; user-select: none; white-space: nowrap;
        }
        .bom-tab .tab-label { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .bom-tab > i.fa { flex: none; }
        .bom-tab:hover { background: #f3e7d3; }
        .bom-tab.active { color: #8a4b0f; font-weight: bold; border-bottom-color: #d4761a; background: #fff; }
        .bom-tab .tab-count {
            flex: none; display: inline-block; min-width: 16px; padding: 0 4px;
            font-size: 10px; line-height: 15px; border-radius: 8px; background: #e6c9a0; color: #6b4a1f;
        }
        .bom-tab.active .tab-count { background: #d4761a; color: #fff; }

        /* ── 使用說明（鐵律7；本頁是滿版工具頁沒有 .page-title，按鈕改放工具列最右）── */
        .page-help-btn { height:24px; font-size:12px; padding:0 10px; border:1px solid #d98a33; border-radius:12px;
            background:#F0A24B; color:#fff; cursor:pointer; white-space:nowrap; }
        .page-help-btn:hover { background:#d98a33; }
        @media print { .page-help-btn { display:none !important; } }
        #helpUseMask { display:none; position:fixed; inset:0; background:rgba(0,0,0,.45); z-index:9500;
            align-items:center; justify-content:center; }
        /* 組合圖「挑選零件」跳窗（2026-10-12）：沿用使用說明同一套遮罩樣式 */
        #asmPickMask { display:none; position:fixed; inset:0; background:rgba(0,0,0,.45); z-index:9600;
            align-items:center; justify-content:center; }
        #asmPickMask .ap-box { background:#fff; border-radius:8px; width:92%; max-width:720px; max-height:86vh;
            overflow:auto; padding:16px 20px; box-shadow:0 6px 28px rgba(0,0,0,.35); font-size:13px; }
        #asmPickMask .ap-item { border:1px solid #eee; border-radius:5px; padding:8px 10px; margin-bottom:8px; }
        #asmPickMask .ap-name { font-weight:bold; color:#8A5A2B; word-break:break-all; }
        #asmPickMask .ap-cand { display:flex; align-items:center; gap:8px; padding:3px 0 3px 4px; }
        #asmPickMask .ap-none { color:#999; padding:3px 0 0 4px; }
        #helpUseMask .help-box { background:#fff; border-radius:8px; width:92%; max-width:780px; max-height:86vh;
            overflow:auto; padding:18px 22px; box-shadow:0 6px 28px rgba(0,0,0,.35); }
        .help-doc { font-size:13px; color:#5b3a1e; line-height:1.75; }
        .help-doc h4 { color:#8A5A2B; border-bottom:2px solid #F7E0BD; padding-bottom:3px; margin:14px 0 6px; font-size:15px; }
        .help-doc h4:first-child { margin-top:0; }
        .help-doc b { color:#8A5A2B; }
        .help-doc ul { margin:4px 0 8px; padding-left:20px; }
        .help-doc li { margin:2px 0; }
        .help-doc .tip { background:#FFF7E8; border:1px dashed #F0A24B; border-radius:6px; padding:6px 10px; margin:6px 0; }
    </style>
</head>
<body>
<div class="main-wrap">

    <!-- 左側：檔案清單 -->
    <div id="file-panel">
        <div id="bom-tag-filter-bar" style="display:none;padding:5px 8px;background:#fbf7ef;border-bottom:1px solid #e6c9a0;font-size:11px;"></div>
        <div id="file-panel-heading"><i class="fa fa-folder-open-o"></i> <?= $bom_safe ?></div>
        <!-- 同一個料號文字對到多筆主檔（不同客戶／版次）時，讓使用者自己選要看哪一筆；
             不選＝預設最新建立的那一筆。禁止把多筆的資料混在一起顯示。 -->
        <div id="part-scope-bar" style="display:none;"></div>
        <div id="bom-tabbar" style="display:none;"></div>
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
            <!-- 旋轉：直接覆蓋原檔（使用者 2026-08-25 拍板），所以每個看得到這張圖的人看到的都是轉正後的 -->
            <button id="btn-rot-ccw"    class="btn btn-warning btn-xs" style="display:none;" title="向左轉 90°（會直接覆蓋原檔，所有人看到的都是轉正後的圖）"><i class="fa fa-undo"></i> 左轉</button>
            <button id="btn-rot-cw"     class="btn btn-warning btn-xs" style="display:none;" title="向右轉 90°（會直接覆蓋原檔，所有人看到的都是轉正後的圖）"><i class="fa fa-repeat"></i> 右轉</button>
            <button id="btn-paint"      class="btn btn-info    btn-xs" style="display:none;" title="用小畫家開啟（需一次性安裝）"><i class="fa fa-paint-brush"></i> 小畫家</button>
            <button id="btn-save"       class="btn btn-success btn-xs" style="display:none;" title="儲存檔案"><i class="fa fa-floppy-o"></i> 儲存</button>
            <!-- 只有 DWG 轉出來的預覽才需要「另存 PDF」——原檔下載已經在「儲存」鈕 -->
            <button id="btn-save-pdf"   class="btn btn-success btn-xs" style="display:none;" title="下載轉檔後的 PDF（原始 DWG 另有「儲存」鈕可下載）"><i class="fa fa-file-pdf-o"></i> 下載 PDF</button>
            <button id="btn-print"      class="btn btn-default btn-xs" style="display:none;" title="列印"><i class="fa fa-print"></i> 列印</button>
            <!-- 3D 專用：標準視角（唯一實作見 resource/js/eg_3d_viewer_tools.js 的 setStandardView，
                 兩頁共用；2026-10-12 使用者要求比照繪圖軟體可快速翻到固定角度）-->
            <span id="bom-3d-view-group" style="display:none;align-items:center;">
                <select id="bom-3d-view-select" class="form-control input-xs" style="width:84px;height:22px;padding:0 2px;" title="快速翻到標準視角（前/後/左/右/上/下/等角），不必自己手動拖曳旋轉">
                    <option value="" selected>標準視角</option>
                    <option value="front">前視圖</option>
                    <option value="back">後視圖</option>
                    <option value="right">右視圖</option>
                    <option value="left">左視圖</option>
                    <option value="top">上視圖</option>
                    <option value="bottom">下視圖</option>
                    <option value="iso">等角視圖</option>
                </select>
            </span>
            <!-- 3D 專用：上色（唯一實作見 resource/js/eg_3d_viewer_tools.js，兩頁共用）-->
            <span id="bom-3d-color-group" style="display:none;align-items:center;gap:4px;">
                <button id="btn-3d-color" type="button" class="btn btn-warning btn-xs" title="上色模式：點一下模型表面即可幫該面上色；純拖曳仍可正常旋轉視角；按住 Ctrl 拖曳＝框選範圍內全部面一次上色"><i class="fa fa-paint-brush"></i> 上色</button>
                <input id="bom-3d-color-pick" type="color" value="#e67e22" style="width:28px;height:22px;padding:0;border:1px solid #ccc;vertical-align:middle;" title="選擇要塗的顏色">
                <button id="btn-3d-color-reset" type="button" class="btn btn-default btn-xs" title="清除全部上色，恢復原始顏色"><i class="fa fa-eraser"></i> 恢復原色</button>
            </span>
            <!-- 3D 專用：透視（隱藏線）顯示——被遮蔽的邊線以淺灰顯示（非虛線，見 eg_3d_viewer_tools.js 說明）-->
            <span id="bom-3d-hl-group" style="display:none;align-items:center;">
                <button id="btn-3d-hiddenline" type="button" class="btn btn-default btn-xs" title="透視顯示：切換成線框模式，可見邊線深色、被遮蔽的邊線淺灰，可直接看穿模型內部"><i class="fa fa-cube"></i> 透視</button>
            </span>
            <!-- 3D 專用：剖面（唯一實作見 resource/js/eg_3d_viewer_tools.js）-->
            <span id="bom-3d-section-group" style="display:none;align-items:center;gap:3px;">
                <button id="btn-3d-section" type="button" class="btn btn-default btn-xs" title="剖面模式：沿選定的軸切一刀，只顯示切面的一側，可看到內部中空結構"><i class="fa fa-cut"></i> 剖面</button>
                <select id="bom-3d-section-axis" class="form-control input-xs" style="display:none;width:48px;height:22px;padding:0 2px;" title="沿哪個軸切">
                    <option value="x">X</option><option value="y">Y</option><option value="z">Z</option>
                </select>
                <input id="bom-3d-section-pos" type="range" min="0" max="100" value="50" style="display:none;width:90px;vertical-align:middle;" title="拖曳調整剖面位置">
                <button id="btn-3d-section-flip" type="button" class="btn btn-default btn-xs" style="display:none;" title="翻轉保留側"><i class="fa fa-exchange"></i></button>
                <label id="bom-3d-section-dual-wrap" style="display:none;font-size:11px;margin:0 0 0 4px;white-space:nowrap;cursor:pointer;" title="楔形剖面（3/4剖視圖）：繞一條共用軸線切出一個楔形缺口，角度可調（像鐘面上兩指針之間較窄的夾角被挖空），常見於工程圖的3/4剖視圖">
                    <input type="checkbox" id="bom-3d-section-dual" style="vertical-align:middle;"> 楔形剖面
                </label>
                <select id="bom-3d-section-axis2" class="form-control input-xs" style="display:none;width:48px;height:22px;padding:0 2px;" title="楔形繞哪個軸旋轉（共用的軸線）">
                    <option value="z">Z</option><option value="x">X</option><option value="y">Y</option>
                </select>
                <input id="bom-3d-section-pos2" type="range" min="0" max="100" value="25" style="display:none;width:70px;vertical-align:middle;" title="拖曳調整楔形起始角度">
                <input id="bom-3d-section-pos3" type="range" min="0" max="100" value="50" style="display:none;width:70px;vertical-align:middle;" title="拖曳調整楔形寬度（挖空範圍的角度大小）">
                <button id="btn-3d-section-flip2" type="button" class="btn btn-default btn-xs" style="display:none;" title="切到起始角度的另一側"><i class="fa fa-exchange"></i></button>
            </span>
            <!-- 3D 專用：組合檔（.iam）零件清單與爆炸圖（唯一實作見 eg_3d_viewer_tools.js，兩頁共用）-->
            <span id="bom-3d-asm-group" style="display:none;align-items:center;gap:3px;">
                <button id="btn-3d-asm" type="button" class="btn btn-default btn-xs" title="零件清單：勾選顯示／隱藏組合中的個別零件"><i class="fa fa-cubes"></i> 零件</button>
                <span style="font-size:11px;white-space:nowrap;color:#666;">拉開</span>
                <input id="bom-3d-explode" type="range" min="0" max="100" value="0" style="width:80px;vertical-align:middle;" title="拉開零件距離（爆炸圖）：依每個零件相對於組合中心的方向等比例往外移，拉回 0 完全復位">
            </span>
            <button id="btn-tags-setting" class="btn btn-info btn-xs" onclick="openFileTagsSetting()" title="設定檔名標籤"><i class="fa fa-tags"></i> 設定標籤</button>
            <?php if ($imgeditCanUse): ?>
            <!-- 批圖編輯器：獨立跳窗（未被指派 imgedit 角色者不顯示此鈕，見上方 $imgeditCanUse） -->
            <button id="btn-image-editor" type="button"
                onclick="openImageEditor()"
                title="批圖編輯器（貼上/拖入圖面、遮蓋客戶資料、加標籤文字、球標與設變標示、多圖合併、列印/另存）——開啟時自動帶入目前預覽的圖檔；PDF 會自動轉成圖檔開啟，多頁會問要開哪一頁"
                class="btn btn-xs" style="background:linear-gradient(135deg,#6a1b9a,#ab47bc);color:#fff;border:none;font-weight:600;"><i class="fa fa-paint-brush"></i> 批圖編輯器</button>
            <?php endif; ?>
            <?php if ($canPartAttachEdit): ?>
            <!-- 前往編輯附件：開新分頁到主檔管理，自動篩選到這個料號主檔並開啟附件跳窗（本頁附件唯讀，
                 新增/刪除/改標籤要去那邊；沒有附件編輯權限者不顯示此鈕，見 $canPartAttachEdit） -->
            <button id="btn-goto-attach-edit" type="button"
                onclick="openPartAttachEditor()"
                title="開新分頁到「主檔管理」，自動定位到這個料號主檔並開啟附件跳窗，可直接新增／刪除／修改標籤"
                class="btn btn-xs" style="background:linear-gradient(135deg,#8d6e63,#bcaaa4);color:#fff;border:none;font-weight:600;"><i class="fa fa-pencil-square-o"></i> 前往編輯附件</button>
            <?php endif; ?>
            <button id="btnPageHelp" class="page-help-btn" type="button"><i class="fa fa-question-circle"></i> 使用說明</button>
        </div>
        <!-- 小畫家提示列（每次點擊都顯示，讓使用者可視需要重新安裝） -->
        <div id="paint-install-hint" style="display:none; background:#fff3cd; color:#856404; padding:7px 12px; font-size:12px; border-bottom:2px solid #ffc107; flex-shrink:0;">
            <i class="fa fa-paint-brush" style="margin-right:4px;"></i>
            已呼叫小畫家。<strong>若未正常開啟</strong>，請
            <a href="install_paint_handler.php" style="color:#533f03; font-weight:bold; text-decoration:underline;">下載安裝程式</a>
            並雙擊執行（一次性安裝，之後即可直接使用）。
            <button type="button" onclick="document.getElementById('paint-install-hint').style.display='none';"
                style="background:none; border:none; cursor:pointer; font-size:15px; line-height:1; color:#856404; margin-left:8px; padding:0; vertical-align:middle;">&times;</button>
        </div>
        <div id="viewer-content">
            <div id="img-zoom-wrap"><img id="bom-zoom-img" src="" alt=""></div>
            <iframe id="bom-pdf-frame" src="" allowfullscreen></iframe>
            <div id="bom-quote-detail" style="display:none;position:absolute;inset:0;overflow:auto;background:#fff;"></div>
            <!-- 照片相簿的九宮格（點縮圖可放大；元件為三頁共用的 eg_photo_album.js）-->
            <div id="album-grid-wrap" style="display:none;position:absolute;inset:0;overflow:auto;background:#fff;"></div>
            <!-- 3D 模型檢視（STP/STEP/STL/OBJ/IGS/IGES；與 master_data_management.php
                 同一套開源函式庫 o3dv.min.js，本機內建檔案不依賴 CDN；但 STEP/IGES 的
                 解析元件是函式庫自己在瀏覽器當下即時向外部 CDN 下載的，使用者電腦要能
                 連外網這兩種格式才讀得動，STL/OBJ 不受影響） -->
            <div id="bom-3d-wrap" style="display:none;position:absolute;inset:0;background:#f8f9fa;">
                <div id="bom-3d-viewer" style="position:absolute;top:0;left:0;right:0;bottom:0;"></div>
                <div id="bom-3d-loading" style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);color:#aaa;font-size:13px;z-index:2;pointer-events:none;">
                    <i class="fa fa-spinner fa-spin" style="margin-right:6px;"></i>載入中...</div>
                <div style="position:absolute;bottom:8px;left:50%;transform:translateX(-50%);background:rgba(0,0,0,.45);color:#fff;font-size:11px;padding:3px 10px;border-radius:4px;pointer-events:none;white-space:nowrap;z-index:1;">
                    <i class="fa fa-mouse-pointer"></i> 左鍵旋轉 &nbsp;|&nbsp; 右鍵平移 &nbsp;|&nbsp; 滾輪縮放</div>
                <!-- 組合檔（.iam）：零件清單。浮在 3D 畫面左上角，不佔工具列空間 -->
                <div id="bom-3d-asm-panel" style="display:none;position:absolute;top:8px;left:8px;z-index:3;background:#fff;border:1px solid #d6d6d6;border-radius:4px;box-shadow:0 2px 8px rgba(0,0,0,.18);width:240px;max-height:calc(100% - 60px);flex-direction:column;font-size:12px;">
                    <div style="padding:6px 8px;border-bottom:1px solid #eee;display:flex;align-items:center;gap:6px;">
                        <strong style="flex:1;">零件清單</strong>
                        <a href="javascript:void(0)" id="bom-3d-asm-all" style="font-size:11px;">全選</a>
                        <a href="javascript:void(0)" id="bom-3d-asm-none" style="font-size:11px;">全不選</a>
                        <a href="javascript:void(0)" id="bom-3d-asm-close" style="font-size:11px;color:#888;">✕</a>
                    </div>
                    <div id="bom-3d-asm-list" style="overflow:auto;padding:4px 8px;"></div>
                </div>
                <!-- 組合檔缺零件時的提示（使用者拍板：能顯示多少就顯示多少，並標示不完整）-->
                <div id="bom-3d-asm-warn" style="display:none;position:absolute;top:8px;right:8px;z-index:3;max-width:330px;background:#FBEEDC;border:1px solid #E6B77A;color:#7A4A12;border-radius:4px;padding:6px 10px;font-size:11px;line-height:1.5;"></div>
            </div>
            <div id="viewer-placeholder"><i class="fa fa-arrow-left"></i> 從左側選擇檔案</div>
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

<!-- 組合圖「挑選零件」（2026-10-12）：缺少的零件若在別的料號已經上傳過，直接指過去，不必重傳 -->
<div id="asmPickMask">
  <div class="ap-box">
    <div style="display:flex;align-items:center;gap:8px;border-bottom:1px solid #eee;padding-bottom:8px;margin-bottom:10px;">
      <h4 style="margin:0;color:#8A5A2B;"><i class="fa fa-cubes"></i> 挑選組合用到的零件</h4>
      <button type="button" class="btn btn-default btn-xs" style="margin-left:auto;" onclick="document.getElementById('asmPickMask').style.display='none';">關閉</button>
    </div>
    <div style="background:#FBEEDC;border:1px solid #E6B77A;color:#7A4A12;border-radius:4px;padding:6px 10px;margin-bottom:10px;line-height:1.6;">
      零件檔若已經在<b>別的料號</b>上傳過，這裡直接指過去就好，<b>不會複製檔案、也不必重新上傳</b>；
      原本那個料號底下的附件完全不受影響。<br>
      像「M8x1.25 x30L.ipt」這種標準件檔名可能在多個料號都有，所以一律列出來由您確認是哪一個。
    </div>
    <div id="asmPickList"></div>
    <div style="display:flex;gap:8px;justify-content:flex-end;border-top:1px solid #eee;padding-top:10px;margin-top:6px;">
      <span id="asmPickMsg" style="flex:1;color:#888;"></span>
      <button type="button" class="btn btn-default btn-xs" onclick="document.getElementById('asmPickMask').style.display='none';">取消</button>
      <button type="button" id="btnAsmPickSave" class="btn btn-success btn-xs"><i class="fa fa-link"></i> 建立關聯</button>
    </div>
  </div>
</div>

<!-- 使用說明（鐵律7） -->
<div id="helpUseMask">
  <div class="help-box">
    <div style="display:flex;align-items:center;margin-bottom:10px;">
      <h4 style="margin:0;color:#8A5A2B;"><i class="fa fa-question-circle"></i> 圖面查閱 使用說明</h4>
      <button type="button" class="btn btn-default btn-xs" style="margin-left:auto;" onclick="document.getElementById('helpUseMask').style.display='none';">關閉</button>
    </div>
    <div class="help-doc">
      <h4>這一頁在做什麼</h4>
      <ul>
        <li>把同一個料號相關的檔案集中在一個地方看：<b>圖面</b>（BOM 圖檔）、<b>訂單／報價</b>附件、<b>其他附件</b>（料號附件，含照片相簿）。</li>
        <li>左側點檔案、右側預覽；圖片可縮放拖曳，PDF 直接內嵌顯示。</li>
      </ul>

      <h4>工具列各按鈕</h4>
      <ul>
        <li><b>放大／縮小／重置</b>：只影響畫面顯示，不會動到檔案。也可用滑鼠滾輪縮放、按住拖曳平移。</li>
        <li><b>左轉／右轉</b>：把圖轉 90°，<b>轉完直接覆蓋原檔</b>——所以之後<u>每個人</u>看到的、列印出來的都是轉正後的圖（這正是設計目的：掃描歪掉的圖轉一次就好）。圖片與 PDF 都可以轉。</li>
        <li><b>小畫家</b>：用 Windows 小畫家開啟目前這張圖（第一次使用要先照提示列下載安裝程式，一次性安裝）。PDF 不會出現這顆——小畫家開不了 PDF，請改用批圖編輯器。</li>
        <li><b>儲存</b>：下載到自己電腦，可自訂檔名（不會動到伺服器上的原檔）。</li>
        <li><b>列印</b>：列印當下會另外產生一張縮小版餵給印表機，避免超大圖卡在「準備列印時出現錯誤」。</li>
        <li><b>3D 檔（STP／STEP／STL／OBJ／IGS／IPT／X_T／IAM）</b>：可<b>上色</b>（點面上色、Ctrl+拖曳框選，純拖曳仍可旋轉）、<b>透視</b>（線框，看得穿內部）、<b>剖面</b>（含「楔形剖面」＝工程圖的 3/4 剖視；斷面會畫成淺灰底＋45 度斜線）、<b>標準視角</b>（前/後/左/右/上/下/等角）。</li>
        <li><b>零件（組合檔專用）</b>：開啟 <b>.iam 組合圖</b>或本來就含多個物件的模型時，工具列會多出「零件」鈕與「拉開」滑桿——按「零件」會在畫面左上角列出每個零件，可逐一<b>勾選顯示／隱藏</b>（也可全選／全不選）；「拉開」滑桿是<b>爆炸圖</b>，依每個零件相對於組合中心的方向等比例往外移，拉回 0 會完全復位。</li>
        <li><b>設定標籤</b>：設定 ERP／資材報告的檔名後綴要顯示成什麼標籤。</li>
        <li><b>批圖編輯器</b>：遮蓋客戶資料、加註標示、多圖合併等（需「批圖使用者」角色才看得到這顆）。</li>
        <li><b>前往編輯附件</b>：本頁的附件<u>一律唯讀</u>（新增/刪除/改標籤都不能在這裡做），按這顆會<b>開新分頁</b>到「主檔管理」，自動定位到目前這筆料號主檔並打開附件跳窗，直接在那邊修改（需「附件上傳/編輯/刪除」其中一項權限才看得到這顆）。</li>
      </ul>

      <h4>重要行為／常見疑問</h4>
      <div class="tip">
        <b>同一個料號在主檔可能不只一筆（不同客戶／版次）。</b>
        遇到這種情況，左上角會出現一條橘色提示與下拉，寫著「此料號在主檔有 N 筆」，
        <b>畫面一次只顯示其中一筆的資料</b>——這是刻意的：以前是把全部混在一起，
        結果甲客戶的圖面和乙客戶的附件會出現在同一份清單裡，看不出來誰是誰。
        下拉裡每一筆都標了客戶、版次與各自有多少資料（例「東展/東峰（BOM 2、附件 1）」），
        要看別家的直接切過去即可。從料號主檔、庫存、報價單等頁面點進來時已經指名是哪一筆，
        通常不會看到這條提示。
      </div>
      <div class="tip">
        <b>圖面清單上標「未綁主檔」是什麼意思。</b>
        那張 BOM 沒有登記屬於哪一筆料號主檔（舊資料多半如此），所以系統無法判斷它是哪個客戶的，
        <b>一律仍然列出來</b>（寧可多看到也不要憑空少一張圖），並把 BOM 上寫的客戶名附在後面供參考。
      </div>
      <div class="tip">
        <b>組合圖（.iam）一定要連零件檔一起上傳。</b>
        組合檔本身只是一張「用到哪些零件」的參照清單，零件的實體形狀在各自的 .ipt 裡。
        系統開啟組合檔時會自動去找<b>同一個料號底下</b>的零件檔；少了哪幾個，畫面右上角會出現
        橘色提示明白列出缺少的檔名，並只顯示找得到的那部分（不會假裝完整）。
        把缺少的零件檔也上傳到同一個料號、重新開啟即會自動補齊。
        組合圖的<b>下載管控與 2D/3D 檔完全相同</b>。
      </div>
      <div class="tip">
        <b>旋轉是永久的，而且是給所有人看的。</b>它不是只改自己畫面上的角度——原檔會被覆蓋。
        轉錯了就往回轉（右轉三次或左轉一次即可轉回原角度）。
        <b>JPG 圖面是「無損旋轉」</b>：直接搬 JPEG 內部的資料、不重新編碼，所以轉幾次都不會掉畫質、
        檔案也不會變大（實測連轉四圈回到原角度，每一個畫素都跟原圖完全相同）。
        少數情況會自動改用一般旋轉（重新編碼）：手機拍的、帶有方向標籤的照片，以及 PNG。
        那種情況畫質差異一樣是肉眼看不出來的程度，但**不建議反覆亂轉**。
      </div>
      <ul>
        <li><b>轉完別人怎麼還是舊的？</b>瀏覽器會暫存圖檔約一分鐘，等一下重新整理就會是新的。</li>
        <li><b>轉不動、跳「記憶體不足」</b>：那是走一般旋轉（重新編碼）而圖的畫素又太大時才會發生，請改用批圖編輯器或小畫家處理後重新上傳。</li>
        <li><b>小畫家按了沒反應</b>：多半是還沒安裝那支一次性的開啟程式，點提示列裡的「下載安裝程式」雙擊執行即可。附件分頁的檔案會先向伺服器換一張三分鐘、用過即失效的臨時連結，不會把附件公開出去。</li>
        <li><b>檔案位置</b>：圖面在生產課 BOM 資料夾、附件在各自的 NAS 資料夾，位置都由系統設定值決定，本頁不寫死路徑。</li>
      </ul>

      <h4>權限</h4>
      <ul>
        <li><b>圖面分頁</b>：所有登入者都看得到。</li>
        <li><b>訂單／報價分頁</b>：報價區塊需「報價檢視（quotation_view）」。</li>
        <li><b>其他附件分頁</b>：過渡期開放；已被指派料號主檔（master_data）角色者需「附件檢視（md_attach_view）」。</li>
        <li><b>旋轉</b>：看得到那個檔案的人就能轉（後端會再驗一次權限，不是只擋畫面）。</li>
      </ul>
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
                <table class="table table-bordered table-condensed" id="tagsSettingTable">
                    <thead>
                        <tr>
                            <th>檔名後綴 (例: -T)</th>
                            <th>標籤名稱 (例: 叫料)</th>
                            <th>顏色</th>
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
<script src="../../resource/js/eg_date_fmt.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_date_fmt.js') ?>"></script>
<script src="../../resource/js/eg_3d_viewer_tools.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_3d_viewer_tools.js') ?>"></script>
<!-- 照片相簿：九宮格＋點開放大（三頁共用同一份，禁止各頁自刻）-->
<script src="../../resource/js/eg_photo_album.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_photo_album.js') ?>"></script>
<script src="../../resource/js/eg_quote_tier.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_quote_tier.js') ?>"></script>
<script src="../../resource/js/o3dv.min.js"></script>
<script>
var _bom        = <?= json_encode($bom) ?>;
var _mode       = <?= json_encode($mode) ?>;   // 'bom' | 'did'
var _d_id       = <?= json_encode($d_id) ?>;   // only in did mode（料號文字，僅供顯示與文字比對）
// 料號主檔歸戶：_pk 才是真正的歸戶鍵（d_setting.d_id）；_partCands 是同名料號的其他主檔（不同客戶／版次）
var _pk         = <?= (int)($partScope['pk'] ?? 0) ?>;
var _partCands  = <?php
    // 標上每一筆各有多少資料：預設選的是「最新建立」那筆，而它常常是空的
    // （例：插齒刀 6 筆主檔、附件掛在最舊的兩筆上），不標的話使用者會以為壞了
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
var _canQuote   = <?= $canQuoteView ? 'true' : 'false' ?>;   // 報價資料權限（quotation_view，併入訂單／報價分頁）
var _canOther   = <?= $canOtherView ? 'true' : 'false' ?>;   // 其他附件分頁權限（md_attach_view，過渡期開放）
var _canOrder   = <?= $canOtherView ? 'true' : 'false' ?>;   // 訂單附件權限（沿用其他附件同一組權限，不新增角色碼）
var _initTab    = <?= json_encode($initTab) ?>;              // 預選分頁 drawing|quote|other|order_attach（quote 為舊連結相容值）
if (_initTab === 'quote') _initTab = 'order_attach';         // 舊版分頁鍵相容：報價資料已併入訂單／報價分頁
var _sc         = 1, _tx = 0, _ty = 0;
var _currentType = '';
var _currentPath = '';
var _currentCanDl = true;  // 目前這個檔案允不允許下載（後端算好的 can_dl，見 syncDlBtns()）
var _dwgPdfUrl   = '';   // DWG 轉檔成功後的預覽網址，供「下載 PDF」鈕使用
var _d3Exts      = ['stp','step','stl','obj','igs','iges'];   // 3D 模型副檔名（與 master_data_management.php 同一份清單）
var _d3NeedConvertExts = ['ipt','x_t','iam'];   // 這些副檔名瀏覽器讀不懂，要先轉成 STEP（唯一轉檔實作見 inventor_preview_lib.php）
var _bom3dViewer = null;
var _bom3dColorState = null;   // EG3DTools.ColorState，每次切換檔案重建一份（見 showFile 3D 分支）
var _bom3dColorMode  = false;  // 上色模式開關：開啟時點模型上的零件即換色
var _bom3dHLState = null;      // 透視（隱藏線）模式目前的疊加物件狀態，null＝未開啟
var _bom3dSectionState = null; // 剖面模式目前的狀態，null＝未開啟
var _bom3dSectionOpts = { axis: 'x', ratio: 0.5, flip: false, axis2: 'none', ratio2: 0.25, ratio3: 0.5, flip2: false };
var _currentName = '';
var _rotBust     = {};   // 剛旋轉過的檔案 → 新的 mtime（重新載入時當破快取參數用）

// ── 工具函數 ──────────────────────────────────────────────────────────────
// 顯示用日期格式化（ai-rules/20：一律 YYYY.MM.DD，唯一實作在 eg_date_fmt.js）。
// 注意：排序／比對用的日期字串仍要用原始 Y-m-d，不要經過這層。
function dispDate(d, withTime) { return egFmtDate(d, withTime); }
// 附件來源標示：組合件主件／子件互看時後端給「主件 料號」「子件 料號」，其餘維持「來自綁定料號 …」
function bindFromText(label) {
    var s = String(label || '');
    if (/^(主件|子件) /.test(s)) return '<b>' + escapeHtml(s) + '</b>';
    return '來自綁定料號 ' + escapeHtml(s);
}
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

// DWG 的「下載」網址 → 轉檔後 PDF 預覽網址（同一支附件 API 多一個動作，參數相同，
// 只換動作名稱）；預覽畫面與批圖編輯器共用同一份轉換規則，不要各寫一次。
function dwgToPreviewUrl(downloadUrl) {
    return downloadUrl.replace('action=download', 'action=preview_dwg');
}

// ── 檔案切換顯示 ─────────────────────────────────────────────────────────
var _openPageByPath = {};   // 客戶訂單 PDF 裡「這個料號的原圖」所在頁：網址 → 第一頁頁碼
function showFile(path, type, name, canDl) {
    _currentPath = path;
    _currentName = name || path;
    _currentType = (type || '').toLowerCase();
    // 下載權限（2026-10-12）：沒權限就不顯示「儲存／下載 PDF／小畫家」——小畫家也會把檔案
    // 抓到本機，藏了下載卻留著它等於沒擋。判定是後端算好送來的 can_dl（唯一實作
    // attach_download_perm_lib），前端不自己用副檔名或標籤再判一次；沒帶這個參數（舊呼叫端）
    // 一律視為可下載，行為與改版前相同。
    _currentCanDl = (canDl === undefined || canDl === null) ? true : !(canDl === 0 || canDl === '0' || canDl === false);
    var _isImg = ['jpg','jpeg','png','gif','bmp'].indexOf(_currentType) !== -1;

    // 圖面/ERP 檔案原本是 /nas/ 別名（走 Z: 磁碟機代號）直連，Z: 是使用者 session 層級的
    // 持續連線，實測過 `net use` 顯示狀態「無法使用」，造成圖面切換/列印時好時壞的慢；
    // 改走 bom_download.php（inline=1）以 UNC 路徑讀取＋可快取，跟附件分頁走 API 同一套穩定做法。
    // 附件分頁（其他附件/報價/訂單）的 path 本來就已經是 API 網址，不受影響。
    var viewPath = (path && path.indexOf('/nas/') === 0)
        ? 'bom_download.php?path=' + encodeURIComponent(path) + '&filename=' + encodeURIComponent(name || '') + '&inline=1'
        : path;
    // 剛按過旋轉的檔案要破快取，否則瀏覽器會拿舊圖（附件 API／bom_download 都允許短期快取）
    if (_rotBust[path]) viewPath += (viewPath.indexOf('?') >= 0 ? '&' : '?') + '_r=' + _rotBust[path];

    $('#viewer-title').text(_currentName);
    $('#img-zoom-wrap, #bom-pdf-frame, #bom-3d-wrap, #viewer-placeholder, #bom-quote-detail, #album-grid-wrap').hide();
    $('#btn-print, #btn-zoom-in, #btn-zoom-out, #btn-zoom-reset, #btn-save, #btn-save-pdf, #btn-paint, #btn-rot-ccw, #btn-rot-cw').hide();
    $('#bom-3d-view-group, #bom-3d-color-group, #bom-3d-hl-group, #bom-3d-section-group').hide();
    _bom3dResetAsm();
    _bom3dColorMode = false;
    $('#btn-3d-color').removeClass('btn-success').html('<i class="fa fa-paint-brush"></i> 上色');
    _bom3dHLState = null;   // 舊 viewer 即將被換掉，物件參照本來就會失效，不必呼叫 clearHiddenLineMode 復原材質
    $('#btn-3d-hiddenline').removeClass('btn-info');
    _bom3dSectionState = null;
    $('#btn-3d-section').removeClass('btn-info');
    $('#bom-3d-section-axis, #bom-3d-section-pos, #btn-3d-section-flip, #bom-3d-section-dual-wrap, #bom-3d-section-axis2, #bom-3d-section-pos2, #bom-3d-section-pos3, #btn-3d-section-flip2').hide();
    $('#bom-3d-section-dual').prop('checked', false);
    _bom3dSectionOpts.axis2 = 'none';
    _dwgPdfUrl = '';   // 切檔案時先清掉，避免「下載PDF」按到上一份檔案轉出來的結果
    resetTransform();

    // 小畫家吃得下的格式（**不含 pdf**：mspaint 開不了 PDF，按了只會下載一個開不起來的檔；
    // PDF 要改圖請按「批圖編輯器」，那邊會用 pdf.js 轉成圖檔再開）
    var _paintFormats = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'tif', 'tiff'];
    var _isPaintable   = _paintFormats.indexOf(_currentType) !== -1;

    if (_currentType === 'pdf') {
        $('#bom-pdf-frame').attr('src', viewPath + (_openPageByPath[path] ? '#page=' + _openPageByPath[path] : '')).show();
        $('#btn-save, #btn-print, #btn-rot-ccw, #btn-rot-cw').show();
    } else if (_currentType === 'dwg') {
        // DWG 瀏覽器讀不懂，伺服器端先轉成 PDF 再用同一個 PDF 檢視器顯示（唯一轉檔實作
        // 見 src/common/dwg_preview_lib.php）；viewPath 是原本「下載」的網址，preview_dwg
        // 是同一支 API 多加的動作，兩者參數完全相同，只換動作名稱即可。
        // 下載鈕仍指向「原始 DWG」（viewPath，不是轉出來的 PDF）——使用者要的是原檔。
        var dwgPreviewUrl = dwgToPreviewUrl(viewPath);
        $('#viewer-placeholder').html('<i class="fa fa-spinner fa-spin"></i> 正在轉換 DWG 圖面，請稍候…').show();
        $('#btn-save').show();
        var _reqPath = _currentPath;
        $.ajax({ url: dwgPreviewUrl, method: 'GET', xhrFields: { responseType: 'blob' } })
            .done(function(blob) {
                if (_currentPath !== _reqPath) return;   // 使用者已經切到別的檔案，這份結果不要了
                var blobUrl = URL.createObjectURL(blob);
                $('#viewer-placeholder').hide();
                $('#bom-pdf-frame').attr('src', blobUrl).show();
                _dwgPdfUrl = dwgPreviewUrl;
                $('#btn-print, #btn-save, #btn-save-pdf').show();
                syncDlBtns();   // DWG 轉檔是非同步的，這裡又把按鈕叫出來了，要再收一次
            })
            .fail(function() {
                if (_currentPath !== _reqPath) return;
                $('#viewer-placeholder')
                    .html('<i class="fa fa-exclamation-triangle"></i> DWG 轉檔暫時無法使用，<a href="'+escapeHtml(viewPath)+'" target="_blank">點此下載原始檔</a>')
                    .show();
            });
    } else if (_d3Exts.indexOf(_currentType) !== -1 || _d3NeedConvertExts.indexOf(_currentType) !== -1) {
        // 3D 模型（STP/STEP/STL/OBJ/IGS/IGES 直接讀；IPT/X_T 瀏覽器讀不懂，先轉成 STEP——
        // 唯一轉檔實作見 inventor_preview_lib.php，用 Inventor COM 自動化，比 DWG 轉 PDF
        // 慢很多〈約9~10秒〉，上傳當下已背景預轉過，這裡多半直接命中快取）都用同一套
        // o3dv.min.js（開源，本機內建檔案，不走 CDN，與 master_data_management.php 同版本）。
        _bom3dViewer = null;
        $('#bom-3d-view-select').val('');
        $('#bom-3d-view-group').css('display', 'inline-flex');
        _bom3dColorState = new EG3DTools.ColorState();
        _bom3dColorMode = false;
        $('#btn-3d-color').removeClass('btn-success').html('<i class="fa fa-paint-brush"></i> 上色');
        $('#bom-3d-color-group').css('display', 'inline-flex');
        _bom3dHLState = null;
        $('#btn-3d-hiddenline').removeClass('btn-info');
        $('#bom-3d-hl-group').css('display', 'inline-flex');
        _bom3dSectionState = null;
        $('#btn-3d-section').removeClass('btn-info');
        $('#bom-3d-section-axis, #bom-3d-section-pos, #btn-3d-section-flip, #bom-3d-section-dual-wrap, #bom-3d-section-axis2, #bom-3d-section-pos2, #bom-3d-section-pos3, #btn-3d-section-flip2').hide();
        $('#bom-3d-section-dual').prop('checked', false);
        _bom3dSectionOpts.axis2 = 'none';
        $('#bom-3d-section-group').css('display', 'inline-flex');
        $('#btn-print, #btn-image-editor').show();
        var _need3dConvert = _d3NeedConvertExts.indexOf(_currentType) !== -1;
        var _fetchUrl3d = _need3dConvert ? viewPath.replace('action=download', 'action=preview_3d') : viewPath;
        $('#bom-3d-loading').html(_need3dConvert
            ? '<i class="fa fa-spinner fa-spin"></i> 正在轉換 ' + _currentType.toUpperCase() + '，可能需要 10~20 秒，請稍候…'
            : '<i class="fa fa-spinner fa-spin"></i> 載入中...').show();
        $('#bom-3d-wrap').show();
        $('#btn-save').show();
        if (typeof OV !== 'undefined') {
            var container3d = document.getElementById('bom-3d-viewer');
            _bom3dViewer = new OV.EmbeddedViewer(container3d, {
                backgroundColor: new OV.RGBAColor(248, 249, 250, 255),
                defaultColor:    new OV.RGBColor(180, 180, 180),
                edgeSettings:    new OV.EdgeSettings(false, new OV.RGBColor(0,0,0), 1)
            });
            // 保險：容器剛顯示、排版可能還沒穩定時建立的畫布會量到錯的尺寸（已在
            // master_data_management.php 實測踩到連原生 STP 都中招的同一個問題），
            // 延遲重新 Resize() 一次以防萬一。
            var _v3refResize = _bom3dViewer;
            setTimeout(function(){ if (_v3refResize === _bom3dViewer && _bom3dViewer.Resize) _bom3dViewer.Resize(); }, 150);
            var _v3ref = _bom3dViewer;
            var fname3d = _need3dConvert
                ? (_currentName || 'model').replace(/\.(ipt|x_t|iam)$/i, '') + '.stp'
                : (_currentName || ('model.' + _currentType));
            fetch(_fetchUrl3d, { credentials: 'same-origin' })
                .then(function(r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.blob(); })
                .then(function(blob) {
                    if (_v3ref !== _bom3dViewer) return;   // 使用者已經切到別的檔案
                    $('#bom-3d-loading').hide();
                    _v3ref.LoadModelFromFileList([new File([blob], fname3d)]);
                    _bom3dWhenModelReady(_v3ref, function () { _bom3dSetupAssembly(_fetchUrl3d); });
                })
                .catch(function() {
                    if (_v3ref !== _bom3dViewer) return;
                    $('#bom-3d-loading').hide();
                    $('#bom-3d-viewer').html('<div style="display:flex;align-items:center;justify-content:center;height:100%;flex-direction:column;gap:10px;color:#888;">'
                        + '<i class="fa fa-exclamation-triangle" style="font-size:30px;color:#e74c3c;"></i>'
                        + '<div style="font-size:13px;">3D 模型載入失敗' + (_need3dConvert ? '（轉檔暫時無法使用）' : '') + '</div>'
                        + '<a href="'+escapeHtml(viewPath)+'" target="_blank">點此下載原始檔</a></div>');
                });
        } else {
            $('#bom-3d-loading').hide();
            $('#bom-3d-viewer').html('<div style="display:flex;align-items:center;justify-content:center;height:100%;color:#888;font-size:13px;">3D 檢視器尚未載入，請稍後再試</div>');
        }
    } else if ((_currentType === 'tif' || _currentType === 'tiff') && viewPath.indexOf('Part_Attachment_API.php?action=download') !== -1) {
        // TIFF 瀏覽器讀不懂：預覽走伺服器轉出的 PNG（原檔與「儲存」下載不變）；旋轉會動到原檔，TIF 不提供
        $('#bom-zoom-img').attr('src', viewPath.replace('action=download', 'action=preview_tif'));
        $('#img-zoom-wrap').css('display', 'flex');
        $('#btn-zoom-in, #btn-zoom-out, #btn-zoom-reset, #btn-save').show();
    } else if (_isImg) {
        $('#bom-zoom-img').attr('src', viewPath);
        $('#img-zoom-wrap').css('display', 'flex');
        $('#btn-zoom-in, #btn-zoom-out, #btn-zoom-reset, #btn-save, #btn-print, #btn-rot-ccw, #btn-rot-cw').show();
    } else {
        $('#viewer-placeholder')
            .html('<i class="fa fa-download"></i> 不支援預覽，<a href="'+escapeHtml(viewPath)+'" target="_blank">點此下載</a>')
            .show();
        $('#btn-save').show();
    }
    if (_isPaintable) { $('#btn-paint').show(); }
    syncDlBtns();
}

/** 沒有這個檔案的下載權限時，把「取得檔案」那幾顆鈕收掉。
 *  showFile() 裡有非同步分支（DWG／3D 轉檔完成後才 .show()），所以那些 callback 也要各呼叫
 *  一次——只在函式結尾收一次的話，轉檔回來又會把按鈕叫出來。 */
function syncDlBtns() {
    if (!_currentCanDl) $('#btn-save, #btn-save-pdf, #btn-paint').hide();
}

// ── 開啟批圖編輯器（自動帶入目前預覽的圖檔＋料號）────────────────────────────
function openImageEditor() {
    var url = '../Sales/image_editor.php';
    var params = [];
    // 圖片直接帶入；PDF 也帶入（編輯器端會用 pdf.js 轉成圖檔，多頁會跳窗問要開哪幾頁）；
    // DWG 瀏覽器讀不懂、編輯器更不可能處理，改帶「轉檔後的 PDF 預覽網址」比照 PDF
    // 處理（唯一轉檔實作見 dwg_preview_lib.php，與本頁預覽共用同一份快取，多半已經
    // 轉好直接命中）；其他格式開空白編輯器。
    var _type = (_currentType || '').toLowerCase();
    var _imgTypes = ['jpg','jpeg','png','gif','bmp'];
    if (_currentPath && (_imgTypes.indexOf(_type) !== -1 || _type === 'pdf' || _type === 'dwg')) {
        // 本頁在 views/pm/，編輯器在 views/Sales/，相對路徑無法共用；一律換算成絕對 URL 再傳
        var _srcPath = (_type === 'dwg') ? dwgToPreviewUrl(_currentPath) : _currentPath;
        var absSrc = new URL(_srcPath, window.location.href).href;
        params.push('preload=' + encodeURIComponent(absSrc));
        params.push('preload_name=' + encodeURIComponent((_currentName || '').replace(/\.dwg$/i, '.pdf')));
        if (_type === 'pdf' || _type === 'dwg') params.push('preload_type=pdf');   // 走 API 下載端點的網址不一定有 .pdf 副檔名，型別直接註明
    }
    // 本頁看的就是這個料號，編輯器那邊「料號附件」存檔跳窗開啟時自動選好這個料號、
    // 檔名也預設帶入，不用使用者自己再打一次（見 image_editor.php 的 PRELOAD_PART_NO）
    var _partNo = (_mode === 'did') ? _d_id : _bom;
    // 3D 模型：不走上面網址帶參數那一套（批圖編輯器讀不懂 3D 檔），改用共用元件把「目前畫面
    // 截圖」（含目前上色結果）寄進 localStorage 再開新分頁，與列印同一套截圖機制
    // （見 resource/js/eg_3d_viewer_tools.js，兩頁共用，不要各寫一份）。
    if ((_d3Exts.indexOf(_currentType) !== -1 || _d3NeedConvertExts.indexOf(_currentType) !== -1) && _bom3dViewer) {
        EG3DTools.openInImageEditor(_bom3dViewer, {
            fileName: (_currentName || '3D模型') + '截圖.png',
            partNo: _partNo || '',
            partDId: (_mode === 'did' && _pk > 0) ? _pk : ''
        });
        return;
    }
    if (_partNo) params.push('part_no=' + encodeURIComponent(_partNo));
    // ★料號主檔 PK（d_setting.d_id）＝真正的歸戶鍵，一定要一起帶過去。
    //   同一個料號文字在主檔常常有好幾筆（不同客戶）——例 OB321500200 有旻成 #440、松田 #19799，
    //   只帶料號文字的話編輯器那邊兩個選項長得一模一樣，存檔會存到別家去（使用者 2026-09-14 回報）。
    //   本頁已經用 _pk 鎖定在看哪一筆（頂端切換器換的也是它），帶過去編輯器就直接鎖定同一筆。
    if (_mode === 'did' && _pk > 0) params.push('part_d_id=' + encodeURIComponent(_pk));
    if (params.length) url += '?' + params.join('&');
    window.open(url, 'egImgEditor_' + Date.now(),
        'width=1280,height=860,menubar=no,toolbar=no,location=no,status=no,resizable=yes');
}

// ── 前往編輯附件：開新分頁到主檔管理，自動定位到目前鎖定的這筆料號主檔並開啟附件跳窗 ──
// 按鈕本身已經依 $canPartAttachEdit 卡過權限（沒有附件編輯權限者看不到這顆鈕）；_pk 會隨頂端
// 「料號主檔切換器」即時更新，所以這裡每次點擊都重新讀取，不要存成固定值。
function openPartAttachEditor() {
    if (_mode !== 'did' || !_pk) { alert('目前這個檢視沒有對應到單一的料號主檔，無法前往編輯附件。'); return; }
    window.open('../pages/master_data_management.php?open_attach=' + encodeURIComponent(_pk), '_blank');
}

// ── 3D 標準視角（唯一實作見 resource/js/eg_3d_viewer_tools.js 的 setStandardView）──
$('#bom-3d-view-select').on('change', function() {
    var v = $(this).val();
    if (v && _bom3dViewer) EG3DTools.setStandardView(_bom3dViewer, v);
    $(this).val('');   // 選完立刻跳回預設顯示文字，下次還能選同一個視角
});

// ── 3D 上色模式（唯一實作見 resource/js/eg_3d_viewer_tools.js）──────────────
// 點一下＝自動判定「同一面」整面上色；純拖曳＝正常旋轉視角；按住 Ctrl 拖曳＝框選
// 範圍內全部面一次上色（2026-10-08 使用者要求框選、2026-10-12 使用者回報上色中無法
// 旋轉視角後改成純拖曳不再攔截）。互動邏輯整支在共用檔，這裡只接上當下狀態的
// getter，換檔案時 _bom3dViewer/_bom3dColorState 本來就會重建，不必重新綁定。
$('#btn-3d-color').on('click', function() {
    _bom3dColorMode = !_bom3dColorMode;
    $(this).toggleClass('btn-warning', !_bom3dColorMode).toggleClass('btn-success', _bom3dColorMode)
        .html('<i class="fa fa-paint-brush"></i> ' + (_bom3dColorMode ? '上色中（點一下上色／Ctrl+拖曳框選／純拖曳仍可旋轉）' : '上色'));
});
EG3DTools.attachColorInteraction(
    document.getElementById('bom-3d-wrap'), '#bom-3d-viewer canvas',
    function () { return { embeddedViewer: _bom3dViewer, colorState: _bom3dColorState, hexColor: $('#bom-3d-color-pick').val() || '#e67e22' }; },
    function () { return _bom3dColorMode; }
);
$('#btn-3d-color-reset').on('click', function() {
    if (!_bom3dColorState || !_bom3dColorState.hasAny()) return;
    if (!confirm('確定要清除全部上色，恢復模型原始顏色？')) return;
    _bom3dColorState.resetAll();
    if (_bom3dViewer) _bom3dViewer.GetViewer().Render();
});

// ── 3D 透視（隱藏線）顯示（唯一實作見 resource/js/eg_3d_viewer_tools.js）────────
// 純粹的顯示模式切換，不影響上色／量測互動（兩者仍可同時使用，只是上色效果在
// 透視模式下暫時看不到——線框模式本來就不顯示實體面材質，切回一般顯示即恢復）。
// ── 組合檔（.iam）：零件清單／顯示隱藏／爆炸圖 ──────────────────────────────
// 2026-10-12 使用者要求組合圖要能像繪圖軟體那樣隱藏個別零件、拉開零件距離。
// 幾何操作的唯一實作在 EG3DTools（listComponents／setComponentVisible／setExplode），
// 兩個檢視頁共用；這裡只負責畫面與事件。
var _bom3dAsmId = 0;          // 目前這個組合檔的附件 id（建立零件關聯要用）
var _bom3dAsmMissing = [];    // 目前缺少的零件檔名
function _bom3dResetAsm() {
    _bom3dAsmId = 0; _bom3dAsmMissing = [];
    $('#bom-3d-asm-group').hide();
    $('#bom-3d-asm-panel').hide();
    $('#bom-3d-asm-warn').hide().empty();
    $('#bom-3d-explode').val(0);
}
// 模型是非同步載入的，零件清單要等它真的進來才列得出來
function _bom3dWhenModelReady(ref, cb) {
    var tries = 0;
    (function tick() {
        if (ref !== _bom3dViewer) return;   // 使用者已經切到別的檔案
        var ok = false;
        try { ok = EG3DTools.listComponents(ref).length > 0; } catch (e) {}
        if (ok) { cb(); return; }
        if (++tries > 120) return;          // 最多等 30 秒
        setTimeout(tick, 250);
    })();
}
function _bom3dRenderAsmList() {
    if (!_bom3dViewer) return;
    var h = '';
    EG3DTools.listComponents(_bom3dViewer).forEach(function (c) {
        h += '<label style="display:flex;align-items:center;gap:6px;padding:2px 0;cursor:pointer;">'
           + '<input type="checkbox" class="bom-3d-asm-chk" data-key="' + escapeHtml(c.key) + '"' + (c.visible ? ' checked' : '') + '>'
           + '<span style="flex:1;word-break:break-all;">' + escapeHtml(c.name) + '</span></label>';
    });
    $('#bom-3d-asm-list').html(h || '<div style="color:#999;padding:6px 0;">沒有可列出的零件</div>');
}
function _bom3dSetupAssembly(url3d) {
    if (!_bom3dViewer) return;
    var n = 0;
    try { n = EG3DTools.listComponents(_bom3dViewer).length; } catch (e) { return; }
    // 只有組合檔、或本來就不只一個物件的模型才需要零件清單
    if (_currentType !== 'iam' && n < 2) return;
    $('#bom-3d-asm-group').css('display', 'inline-flex');
    _bom3dRenderAsmList();
    if (_currentType !== 'iam') return;
    // 缺零件時明白標示（使用者拍板：能顯示多少就顯示多少，並標示不完整）。
    // 刻意在模型載入完成之後才問，那時 STEP 必定已轉好進快取，不會再觸發一次 9 秒轉檔。
    var m = /[?&]id=(\d+)/.exec(url3d || '');
    if (!m) return;
    _bom3dAsmId = parseInt(m[1], 10) || 0;
    $.getJSON('../../src/store/Part_Attachment_API.php', { action: 'assembly_info', id: m[1] }, function (res) {
        if (!res || !res.success || !res.is_assembly || !res.missing || !res.missing.length) return;
        var found = (res.refs ? res.refs.length : 0) - res.missing.length;
        _bom3dAsmMissing = res.missing.slice();
        $('#bom-3d-asm-warn').html(
            '<i class="fa fa-exclamation-triangle"></i> <strong>組合不完整</strong>：這個組合參照 '
            + (res.refs ? res.refs.length : 0) + ' 個零件檔，目前只找得到 ' + found
            + ' 個，畫面上只顯示找得到的部分。<br>缺少：'
            + res.missing.map(function (x) { return escapeHtml(x); }).join('、')
            + '<br><button type="button" id="btnAsmPick" class="btn btn-warning btn-xs" style="margin-top:4px;">'
            + '<i class="fa fa-search"></i> 挑選零件（可直接用別的料號已上傳的檔）</button>'
        ).show();
    });
}
$('#btn-3d-asm').on('click', function () {
    var p = $('#bom-3d-asm-panel');
    if (p.is(':visible')) { p.hide(); return; }
    _bom3dRenderAsmList();
    p.css('display', 'flex');
});
$('#bom-3d-asm-close').on('click', function () { $('#bom-3d-asm-panel').hide(); });
// 零件顯示／隱藏後：透視的邊線與剖面封頂都是另外畫的物件，要重建才會跟著少掉那個零件
var _bom3dVisT = null;
function _bom3dRefreshAfterVis() {
    clearTimeout(_bom3dVisT);
    _bom3dVisT = setTimeout(function () {
        if (!_bom3dViewer) return;
        if (_bom3dHLState) {
            EG3DTools.clearHiddenLineMode(_bom3dViewer, _bom3dHLState);
            _bom3dHLState = EG3DTools.setHiddenLineMode(_bom3dViewer);
        }
        if (_bom3dSectionState) EG3DTools.updateSectionMode(_bom3dViewer, _bom3dSectionState, _bom3dSectionOpts);
        _bom3dSyncHLClip();
    }, 60);
}
$(document).on('change', '.bom-3d-asm-chk', function () {
    EG3DTools.setComponentVisible(_bom3dViewer, $(this).attr('data-key'), this.checked);
    _bom3dRefreshAfterVis();
});
$('#bom-3d-asm-all, #bom-3d-asm-none').on('click', function () {
    var on = (this.id === 'bom-3d-asm-all');
    $('.bom-3d-asm-chk').prop('checked', on).each(function () {
        EG3DTools.setComponentVisible(_bom3dViewer, $(this).attr('data-key'), on);
    });
    _bom3dRefreshAfterVis();
});
$('#bom-3d-explode').on('input change', function () {
    if (!_bom3dViewer) return;
    EG3DTools.setExplode(_bom3dViewer, (parseInt(this.value, 10) || 0) / 100);
    // 零件被移動之後，剖面的封頂是依世界座標算的，必須重算一次才不會留在原位
    if (_bom3dSectionState) { EG3DTools.updateSectionMode(_bom3dViewer, _bom3dSectionState, _bom3dSectionOpts); _bom3dSyncHLClip(); }
});

// 「挑選零件」：把缺少的檔名拿去全站找同名附件，由使用者確認後只建關聯、不複製檔。
// 使用者拍板一律要人確認——像「M8x1.25 x30L.ipt」這種標準件檔名，不同料號底下可能有
// 同名但其實不同的檔，自動連結會悄悄顯示錯的零件形狀而且不易發現。
$(document).on('click', '#btnAsmPick', function () {
    if (!_bom3dAsmId || !_bom3dAsmMissing.length) return;
    $('#asmPickList').html('<div style="color:#999;padding:10px;"><i class="fa fa-spinner fa-spin"></i> 搜尋中…</div>');
    $('#asmPickMsg').text('');
    $('#asmPickMask').css('display', 'flex');
    $.post('../../src/store/Part_Attachment_API.php',
        { action: 'assembly_candidates', names: JSON.stringify(_bom3dAsmMissing) },
        function (res) {
            var data = (res && res.success && res.data) ? res.data : {};
            var h = '', nCand = 0;
            _bom3dAsmMissing.forEach(function (nm) {
                var list = data[nm] || [];
                h += '<div class="ap-item"><div class="ap-name">' + escapeHtml(nm) + '</div>';
                if (!list.length) {
                    h += '<div class="ap-none">全站都還沒有這個檔案，請上傳它（可上傳到它自己的料號，之後再回來這裡指過去）。</div>';
                } else {
                    list.forEach(function (c) {
                        nCand++;
                        h += '<label class="ap-cand"><input type="checkbox" class="ap-chk" value="' + c.id + '">'
                           + '<span>料號 <b>' + escapeHtml(c.part_no || ('#' + c.d_id)) + '</b>'
                           + '　' + escapeHtml(c.file_size || '') + '　' + escapeHtml((c.uploaded_at || '').slice(0, 10)) + '</span></label>';
                    });
                }
                h += '</div>';
            });
            $('#asmPickList').html(h);
            $('#asmPickMsg').text(nCand ? ('找到 ' + nCand + ' 個候選，勾選後按「建立關聯」') : '全站都找不到這些零件檔');
        }, 'json').fail(function () {
            $('#asmPickList').html('<div style="color:#c0392b;padding:10px;">搜尋失敗，請重試</div>');
        });
});
$('#btnAsmPickSave').on('click', function () {
    var ids = $('.ap-chk:checked').map(function () { return parseInt(this.value, 10); }).get();
    if (!ids.length) { $('#asmPickMsg').text('請先勾選要連結的零件'); return; }
    var $b = $(this).prop('disabled', true);
    $.post('../../src/store/Part_Attachment_API.php',
        { action: 'assembly_link', assembly_id: _bom3dAsmId, component_ids: JSON.stringify(ids) },
        function (res) {
            $b.prop('disabled', false);
            if (!res || !res.success) { $('#asmPickMsg').text('建立失敗'); return; }
            $('#asmPickMask').hide();
            // 轉檔的快取鍵含零件清單，關聯一改就會自動重轉——重新載入這個檔案即可看到補齊後的組合
            alert('已建立 ' + res.linked + ' 筆關聯。組合會重新轉檔（約 10 秒），請重新點一次這個檔案。');
        }, 'json').fail(function () { $b.prop('disabled', false); $('#asmPickMsg').text('建立失敗'); });
});

// ── 透視＋剖面同時開啟時的裁切同步（2026-10-12 使用者回報：切掉的那一側看起來
// 還是空心看得穿）：剖面只把 clippingPlanes 設在實體面材質上，透視模式另外建立的
// 那批邊線物件完全不知道目前有沒有剖面、剖到哪——被切除掉的那部分幾何的邊線照樣
// 整組畫出來，疊在封頂實心面外面造成「看穿到裡面」的錯覺。唯一實作見
// EG3DTools.applySectionClipToHiddenLine，這裡只是在每個會改變「剖面有沒有開／
// 剖到哪」的時機都呼叫一次同步，確保透視的邊線材質跟剖面狀態一致。
function _bom3dSyncHLClip() {
    if (!_bom3dHLState) return;
    var planes = null, clipIntersection = false;
    if (_bom3dSectionState && _bom3dSectionState.touchedMats && _bom3dSectionState.touchedMats.length) {
        var mt0 = _bom3dSectionState.touchedMats[0];
        planes = mt0.clippingPlanes;
        clipIntersection = mt0.clipIntersection;
    }
    EG3DTools.applySectionClipToHiddenLine(_bom3dHLState, planes, clipIntersection);
    if (_bom3dViewer) _bom3dViewer.GetViewer().Render();
}
$('#btn-3d-hiddenline').on('click', function() {
    if (!_bom3dViewer) return;
    if (_bom3dHLState) {
        EG3DTools.clearHiddenLineMode(_bom3dViewer, _bom3dHLState);
        _bom3dHLState = null;
        $(this).removeClass('btn-info');
    } else {
        _bom3dHLState = EG3DTools.setHiddenLineMode(_bom3dViewer);
        if (_bom3dHLState) {
            $(this).addClass('btn-info');
            _bom3dSyncHLClip();   // 開啟透視當下，剖面若已經在切，邊線要立刻套用同樣的裁切
        } else {
            alert('這個模型沒有偵測到可顯示的邊線（例如完全平滑的曲面），無法切換透視顯示');
        }
    }
});

// ── 3D 剖面（唯一實作見 resource/js/eg_3d_viewer_tools.js）───────────────────
// 開啟後出現軸別/位置/翻轉三個控制項；調整時呼叫 updateSectionMode 就地更新，不必
// 整個重建（省掉重新掃描全部 mesh 的成本，拖曳滑桿才不會卡頓）。
$('#btn-3d-section').on('click', function() {
    if (!_bom3dViewer) return;
    if (_bom3dSectionState) {
        EG3DTools.clearSectionMode(_bom3dViewer, _bom3dSectionState);
        _bom3dSectionState = null;
        $(this).removeClass('btn-info');
        $('#bom-3d-section-axis, #bom-3d-section-pos, #btn-3d-section-flip, #bom-3d-section-dual-wrap, #bom-3d-section-axis2, #bom-3d-section-pos2, #bom-3d-section-pos3, #btn-3d-section-flip2').hide();
        $('#bom-3d-section-dual').prop('checked', false);
        _bom3dSectionOpts.axis2 = 'none';
        _bom3dSyncHLClip();
    } else {
        _bom3dSectionState = EG3DTools.setSectionMode(_bom3dViewer, _bom3dSectionOpts);
        if (_bom3dSectionState) {
            $(this).addClass('btn-info');
            $('#bom-3d-section-dual-wrap').css('display', 'inline-block');
            $('#bom-3d-section-axis, #bom-3d-section-pos, #btn-3d-section-flip').css('display', 'inline-block');
            _bom3dSyncHLClip();
        } else {
            alert('這個模型量不出包圍盒範圍，無法切換剖面顯示');
        }
    }
});
$('#bom-3d-section-axis').on('change', function() {
    _bom3dSectionOpts.axis = $(this).val();
    if (_bom3dSectionState) { EG3DTools.updateSectionMode(_bom3dViewer, _bom3dSectionState, _bom3dSectionOpts); _bom3dSyncHLClip(); }
});
$('#bom-3d-section-pos').on('input', function() {
    _bom3dSectionOpts.ratio = (+$(this).val()) / 100;
    if (_bom3dSectionState) { EG3DTools.updateSectionMode(_bom3dViewer, _bom3dSectionState, _bom3dSectionOpts); _bom3dSyncHLClip(); }
});
// ── 楔形剖面（3/4剖視圖，繞共用軸線挖出可調角度的楔形缺口，唯一實作見
// eg_3d_viewer_tools.js setSectionMode/updateSectionMode 的 _computeSectionPlanes）──
// 楔形模式會完全取代單軸剖面（不是疊加），開啟時把單軸的軸別/位置/翻轉控制項藏起來，
// 避免使用者以為兩種切法同時生效。
$('#bom-3d-section-dual').on('change', function() {
    var on = $(this).is(':checked');
    _bom3dSectionOpts.axis2 = on ? $('#bom-3d-section-axis2').val() : 'none';
    $('#bom-3d-section-axis2, #bom-3d-section-pos2, #bom-3d-section-pos3, #btn-3d-section-flip2').css('display', on ? 'inline-block' : 'none');
    $('#bom-3d-section-axis, #bom-3d-section-pos, #btn-3d-section-flip').css('display', on ? 'none' : 'inline-block');
    if (_bom3dSectionState) { EG3DTools.updateSectionMode(_bom3dViewer, _bom3dSectionState, _bom3dSectionOpts); _bom3dSyncHLClip(); }
});
$('#bom-3d-section-axis2').on('change', function() {
    _bom3dSectionOpts.axis2 = $(this).val();
    if (_bom3dSectionState) { EG3DTools.updateSectionMode(_bom3dViewer, _bom3dSectionState, _bom3dSectionOpts); _bom3dSyncHLClip(); }
});
$('#bom-3d-section-pos2').on('input', function() {
    _bom3dSectionOpts.ratio2 = (+$(this).val()) / 100;   // 楔形起始角度（0~100 對應 0~360 度）
    if (_bom3dSectionState) { EG3DTools.updateSectionMode(_bom3dViewer, _bom3dSectionState, _bom3dSectionOpts); _bom3dSyncHLClip(); }
});
$('#bom-3d-section-pos3').on('input', function() {
    _bom3dSectionOpts.ratio3 = (+$(this).val()) / 100;   // 楔形寬度（0~100 對應 1~179 度）
    if (_bom3dSectionState) { EG3DTools.updateSectionMode(_bom3dViewer, _bom3dSectionState, _bom3dSectionOpts); _bom3dSyncHLClip(); }
});
$('#btn-3d-section-flip2').on('click', function() {
    _bom3dSectionOpts.flip2 = !_bom3dSectionOpts.flip2;
    if (_bom3dSectionState) { EG3DTools.updateSectionMode(_bom3dViewer, _bom3dSectionState, _bom3dSectionOpts); _bom3dSyncHLClip(); }
});
$('#btn-3d-section-flip').on('click', function() {
    _bom3dSectionOpts.flip = !_bom3dSectionOpts.flip;
    if (_bom3dSectionState) { EG3DTools.updateSectionMode(_bom3dViewer, _bom3dSectionState, _bom3dSectionOpts); _bom3dSyncHLClip(); }
});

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

// ── 列印用縮圖 ────────────────────────────────────────────────────────────
// 批圖編輯器存出來的圖最長邊可達 8192px、數十 MB，直接整張塞給印表機驅動常常卡在
// 「準備列印時出現錯誤」或預覽跑很久（2026-08-07 使用者回報）。這裡不動縮放檢視／下載，
// 只在按下「列印」這一刻另外產生一張縮小版餵給瀏覽器列印；縮圖失敗就退回原圖網址。
// ★2026-08-20 調整：上限 4000→6000px、輸出格式 PNG→JPEG q0.98。
//   ‧原註解寫「4000px 相當於 A3 300dpi 有餘」是算錯的：4000px 攤在 A3 長邊 16.54 吋只有
//     242dpi，A3 要 300dpi 得有 4961px。批圖存檔改成 2× 之後（6682px）被砍到 4000 太可惜。
//   ‧真正會害列印卡住的是「送進印表機驅動的資料量」，不是縮圖耗時。實測同一張 6682×4834：
//       4000px PNG ＝ 221ms／6.98MB（原本）
//       6000px PNG ＝ 457ms／13.08MB（資料量翻倍，正是當初出事的量級，不可取）
//       6000px JPEG q0.98 ＝ 288ms／4.79MB（解析度多 50%，資料量反而比原本少三成）
//     故選 JPEG。品質係數 0.98 比照 image_editor.php 的 PDF 列印（0.95 對細字仍看得出糊）。
//   ‧這只是列印當下的暫時副本，存檔原圖／檢視／下載完全不受影響。
function _bomShrinkForPrint(url, cb) {
    var MAXD = 6000;
    var img = new Image();
    img.onload = function() {
        if (img.naturalWidth <= MAXD && img.naturalHeight <= MAXD) { cb(url); return; }
        var scale = MAXD / Math.max(img.naturalWidth, img.naturalHeight);
        var cv = document.createElement('canvas');
        cv.width = Math.round(img.naturalWidth * scale);
        cv.height = Math.round(img.naturalHeight * scale);
        var ctx = cv.getContext('2d');
        ctx.imageSmoothingEnabled = true;
        ctx.imageSmoothingQuality = 'high';
        // JPEG 沒有透明色版：不先鋪白底的話，帶透明背景的 PNG 會被壓成整片黑
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, cv.width, cv.height);
        try { ctx.drawImage(img, 0, 0, cv.width, cv.height); } catch (e) { cb(url); return; }
        cv.toBlob(function(blob) { cb(blob ? URL.createObjectURL(blob) : url); }, 'image/jpeg', 0.98);
    };
    img.onerror = function() { cb(url); };
    img.src = url;
}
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
            source   : 'bom_viewer',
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
    // 3D 模型：截圖目前畫面（含目前上色結果）＋料號名稱＋列印日期，純前端列印、無暫存檔
    // （見 resource/js/eg_3d_viewer_tools.js）。
    if ((_d3Exts.indexOf(_currentType) !== -1 || _d3NeedConvertExts.indexOf(_currentType) !== -1) && _bom3dViewer) {
        if (isObs && !confirm('此為「作廢」附件，確定要列印？')) return;
        EG3DTools.printCurrentView(_bom3dViewer, { partName: _currentName || '3D 模型' });
        return;
    }
    if (_currentType === 'pdf' || _currentType === 'dwg') {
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
        _bomShrinkForPrint(src, function(printSrc) {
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
                + _printCss + _wmCss + '</style></head><body><img src="' + escapeHtml(printSrc) + '">'
                + _wmHtml + '</body></html>');
            doc.close();
            var _doPrint = function() { try { ifr.contentWindow.focus(); ifr.contentWindow.print(); } catch(e) { window.print(); } };
            var _img = doc.querySelector('img');
            if (_img && !_img.complete) { _img.onload = _doPrint; _img.onerror = _doPrint; }
            else { setTimeout(_doPrint, 60); }
            if (printSrc.indexOf('blob:') === 0) {
                var revoke = function() { URL.revokeObjectURL(printSrc); };
                setTimeout(revoke, 120000);
            }
        });
    }
});

// ── 小畫家：呼叫自訂協議，同時顯示提示列（讓使用者可視需要重新安裝）────
// 兩條路徑（2026-08-25 修正，原本只有第一條、附件分頁一按就跳「呼叫 open 方法後，才能
// 呼叫此方法」——那是把相對路徑 ../../src/store/… 直接接在 host 後面組出非法網址，
// VBScript 的 oHTTP.Open 失敗後才跑到 setOption 的錯）：
//   圖面(/nas/)   → Apache 別名直接給檔，維持原本作法
//   附件(API 網址) → 先換一張一次性權杖再打 bom_open.php；**VBScript 用
//                    MSXML2.ServerXMLHTTP 抓檔不會帶登入 cookie**，直接打附件 API 一定 403
$('#btn-paint').on('click', function() {
    var hint = document.getElementById('paint-install-hint');
    var host = window.location.host;
    if (!_currentPath) return;
    if (_currentPath.indexOf('/nas/') === 0) {
        // 只傳 host + path，避免嵌套 :// 造成 URL 解析錯誤；VBScript 端會自動補回 http://
        window.location.href = 'open-paint://' + host + _currentPath;
        hint.style.display = 'block';
        return;
    }
    var $btn = $(this).prop('disabled', true);
    $.post('bom_open_token.php', { url: _currentPath }, function(res) {
        $btn.prop('disabled', false);
        if (!res || !res.success) { alert((res && res.message) || '無法用小畫家開啟這個檔案'); return; }
        // 網址結尾一定要帶副檔名：VBScript 是用「最後一個點」決定暫存檔要存成什麼副檔名，
        // 沒帶就會存成 .php，小畫家開不起來
        var dir = window.location.pathname.replace(/[^/]*$/, '');   // /EGsystem/views/pm/
        var ext = (res.ext || _currentType || 'jpg');
        window.location.href = 'open-paint://' + host + dir + 'bom_open.php?t=' + res.token + '&x=.' + ext;
        hint.style.display = 'block';
    }, 'json').fail(function() {
        $btn.prop('disabled', false);
        alert('無法用小畫家開啟：與伺服器連線失敗');
    });
});

// ── 旋轉：就地覆蓋原檔（使用者 2026-08-25 拍板；權限＝看得到就轉得動，後端再驗一次）──
function doRotate(deg) {
    if (!_currentPath) return;
    var $btns = $('#btn-rot-ccw, #btn-rot-cw').prop('disabled', true);
    $.post('bom_rotate.php', { url: _currentPath, deg: deg }, function(res) {
        $btns.prop('disabled', false);
        if (!res || !res.success) { alert((res && res.message) || '旋轉失敗'); return; }
        _rotBust[_currentPath] = res.mtime || Date.now();
        showFile(_currentPath, _currentType, _currentName, _currentCanDl);   // 重新載入（帶破快取參數）
    }, 'json').fail(function() {
        $btns.prop('disabled', false);
        alert('旋轉失敗：與伺服器連線失敗');
    });
}
$('#btn-rot-ccw').on('click', function() { doRotate(270); });   // 向左轉＝順時針 270°
$('#btn-rot-cw').on('click',  function() { doRotate(90);  });

// ── 使用說明（鐵律7）──
$('#btnPageHelp').on('click', function() { $('#helpUseMask').css('display', 'flex'); });
$('#helpUseMask').on('click', function(e) { if (e.target === this) this.style.display = 'none'; });

// ── 下載 PDF（只有 DWG 轉出來的預覽會用到；直接下載不開「另存」對話框，
//    因為檔名/格式已經固定）───────────────────────────────────────────────
$('#btn-save-pdf').on('click', function() {
    if (!_dwgPdfUrl) return;
    var pdfName = (_currentName || _bom || 'file').replace(/\.dwg$/i, '') + '.pdf';
    doDownload(_dwgPdfUrl, pdfName);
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
    if (url && url.indexOf('/nas/') === 0) {
        a.href = 'bom_download.php?path=' + encodeURIComponent(url)
               + '&filename=' + encodeURIComponent(filename);
    } else {
        // 附件分頁（其他附件／訂單／報價）的 path 本來就是附件 API 網址，再包一層
        // bom_download.php 只會得到 400（那支只收 /nas/ 開頭）＝2026-08-25 使用者回報的
        // 「無法存取網站」。改直接打 API 並帶 dl=1&dl_name：**Chrome 會讓伺服器的
        // Content-Disposition 檔名蓋掉 <a download>**，檔名一定要由後端指定才會生效。
        a.href = url + (url.indexOf('?') >= 0 ? '&' : '?')
               + 'dl=1&dl_name=' + encodeURIComponent(filename);
    }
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

// ── 分頁：資料桶、渲染與切換（did 模式）；bom 模式維持單清單 ─────────────
// 訂單附件與報價資料自 2026-08 起合併為單一「訂單／報價」分頁：以訂單為主要分組，
// 若訂單來源是報價單（order_track.quote_no）則該報價單巢狀顯示在該訂單底下；
// 尚未轉單的報價單仍獨立列出。詳見 buildOrderQuoteGroups()/renderOrderQuoteTab()。
var _tabData    = { drawing: null, other: [], quote: [], quoteSummaries: {}, order_attach: [], albums: [] };
var _tabEnabled = { drawing: true, other: (_mode === 'did' && _canOther), order_attach: (_mode === 'did' && (_canOrder || _canQuote)) };
var _activeTab  = 'drawing';
var _tabMeta = {
    drawing:      { label: '圖面查閱', icon: 'fa-picture-o' },
    order_attach: { label: '訂單／報價', icon: 'fa-truck' },
    other:        { label: '其他附件', icon: 'fa-paperclip' }
};

function tabCount(tab) {
    if (tab === 'drawing') {
        var d = _tabData.drawing || {};
        // 只有真的超過10筆、需要分頁的料號才改顯示「總批次數」，否則換頁時徽章數字會忽大忽小；
        // 絕大多數料號只有1頁，維持原本「這一頁實際檔案筆數」，不改變既有使用者看到的數字。
        var base = (d.total_pages && d.total_pages > 1 && d.total_boms != null) ? d.total_boms : (d.files ? d.files.length : 0);
        return base + (d.erp_files ? d.erp_files.length : 0);
    }
    if (tab === 'order_attach') {
        var g = buildOrderQuoteGroups();
        return Object.keys(g.orderGroups).length + g.standaloneQnos.length;
    }
    return (_tabData[tab] || []).length;
}

function renderTabbar() {
    if (_mode !== 'did') return;
    var html = '';
    ['drawing','order_attach','other'].forEach(function(t) {
        if (!_tabEnabled[t]) return;
        // 文字包一層 .tab-label：面板被縮很窄時只截文字（並以 title 補完整名稱），
        // 右邊的筆數徽章不會被切掉（見上方 .bom-tab 的 CSS）
        html += '<div class="bom-tab'+(t===_activeTab?' active':'')+'" data-tab="'+t+'" title="'+_tabMeta[t].label+'">'
             +  '<i class="fa '+_tabMeta[t].icon+'"></i>'
             +  '<span class="tab-label">'+_tabMeta[t].label+'</span>'
             +  '<span class="tab-count">'+tabCount(t)+'</span></div>';
    });
    $('#bom-tabbar').html(html).show();
}

// 圖面/ERP 檔案項目
function makeItem(f, active) {
    var label = '';
    if (f.is_plus) label = '<span class="label label-warning" style="margin-right:4px;">加工圖</span>';
    if (f.tags && f.tags.length > 0) {
        f.tags.forEach(function(t) {
            label += '<span class="label" style="background:'+escapeHtml(t.color||'#777')+';color:#fff;margin-right:3px;">'+escapeHtml(t.label)+'</span>';
        });
    }
    var displayName = (f.label && _mode === 'did') ? f.label + ' / ' + f.name : f.name;
    var bindTag = f.bind_from ? '<br><span style="font-size:10px;color:#1ABB9C;"><i class="fa fa-link"></i> '+bindFromText(f.bind_from)+'</span>' : '';
    // 未綁料號主檔的舊 BOM（bom.d_setting_id 全庫有 82% 是空的）無法判定屬於哪一個客戶，
    // 依使用者 2026-08-28 拍板：仍然列出但標示清楚，不可以直接藏起來讓圖面憑空消失。
    if (f.unbound) {
        bindTag += '<br><span style="font-size:10px;color:#8a5a2b;" title="這張 BOM 沒有綁定料號主檔，無法判定屬於哪一個客戶">'
                 + '<i class="fa fa-question-circle"></i> 未綁主檔'
                 + (f.bom_client ? '（BOM 上的客戶：' + escapeHtml(f.bom_client) + '）' : '')
                 + '</span>';
    }
    return '<a href="#" class="list-group-item bom-file-item'+(active?' active':'')+'"'
        +' data-path="'+escapeHtml(f.path)+'"'
        +' data-type="'+escapeHtml(f.type)+'"'
        +' data-can-dl="'+(f.can_dl === 0 ? '0' : '1')+'"'
        +' data-name="'+escapeHtml(f.name)+'">'
        +'<p class="list-group-item-text">'+label+escapeHtml(displayName)+bindTag+'</p></a>';
}

/* ── 照片相簿（2026-08-25 使用者要求）─────────────────────────────────────
   產品照片這種一次好幾十張的附件，清單一列一個檔名根本看不出誰是誰：
   改成左側列相簿（資料夾）、右側九宮格，點任何一張都能放大並左右換張。
   九宮格與放大檢視走共用元件 eg_photo_album.js（與料號主檔附件跳窗同一份）。 */
var _albumPhotos = {};      // key(相簿id或'__none__') -> {name, photos:[]}

/** 把附件陣列中屬於相簿標籤的挑出來分組，回傳相簿列的 HTML（其餘附件照舊逐列顯示） */
function buildAlbumRows(atts) {
    _albumPhotos = {};
    var order = [];
    (_tabData.albums || []).forEach(function(a) {
        _albumPhotos[String(a.id)] = { name: a.album_name, photos: [] };
        order.push(String(a.id));
    });
    atts.forEach(function(att) {
        if (!att.is_album) return;
        var k = att.album_id ? String(att.album_id) : '__none__';
        if (!_albumPhotos[k]) { _albumPhotos[k] = { name: (att.album_name || '相簿'), photos: [] }; order.push(k); }
        _albumPhotos[k].photos.push({ id: att.id, url: att.url, name: att.display_name,
                                      uploaded_at: dispDate(att.uploaded_at, true), uploaded_by: att.uploaded_by });
    });
    order = order.filter(function(k){ return k !== '__none__'; }).concat(['__none__']);
    var html = '';
    order.forEach(function(k) {
        var g = _albumPhotos[k];
        if (!g || !g.photos.length) return;      // 空相簿在唯讀檢視頁不用列
        html += '<a href="#" class="list-group-item att-album-item" data-album="' + escapeHtml(k) + '">'
             +  '<p class="list-group-item-text" style="margin:0;display:flex;align-items:center;gap:7px;">'
             +  '<img src="' + escapeHtml(EGAlbum.thumb(g.photos[0].url, 120)) + '" style="width:38px;height:38px;object-fit:cover;border-radius:4px;border:1px solid #E4D3BC;background:#f4f5f7;">'
             +  '<span style="flex:1;min-width:0;">'
             +    '<span style="display:block;font-weight:600;color:#5B4526;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">'
             +      '<i class="fa fa-' + (k === '__none__' ? 'inbox' : 'folder') + '" style="color:#F0A24B;margin-right:3px;"></i>'
             +      escapeHtml(k === '__none__' ? '未分相簿' : g.name) + '</span>'
             +    '<small style="color:#aaa;font-size:10px;">' + g.photos.length + ' 張照片 · 點開看九宮格</small>'
             +  '</span></p></a>';
    });
    return html;
}
$(document).on('click', '.att-album-item', function(e) {
    e.preventDefault();
    $('.bom-file-item, .att-album-item').removeClass('active');
    $(this).addClass('active');
    showAlbumGrid($(this).data('album'));
});
function showAlbumGrid(key) {
    var g = _albumPhotos[String(key)];
    if (!g) return;
    $('#img-zoom-wrap, #bom-pdf-frame, #bom-3d-wrap, #viewer-placeholder, #bom-quote-detail').hide();
    $('#btn-print, #btn-zoom-in, #btn-zoom-out, #btn-zoom-reset, #btn-save, #btn-save-pdf, #btn-paint').hide();
    $('#viewer-content .bom-obsolete-overlay').remove();
    $('#viewer-title').text((key === '__none__' ? '未分相簿' : g.name) + '（' + g.photos.length + ' 張）');
    $('#album-grid-wrap').show();
    EGAlbum.grid('album-grid-wrap', g.photos, { onOpen: function(i) { EGAlbum.viewer(g.photos, i); } });
}

// 附件（報價/其他）項目
// showSource=true 時前面加上來源徽章（訂單/報價/其他）：跨分頁全域標籤篩選結果用，
// 平常各分頁自己顯示時不需要（同分頁內來源已經很清楚）
var _bomSourceLabel = { quote: '報價', order: '訂單', other: '其他' };
var _bomSourceColor = { quote: '#8a4b0f', order: '#1ABB9C', other: '#7d3c98' };
/* hideName＝這一列不顯示檔名（2026-09-08 使用者要求）。
   掃描檔名多半是日期流水號，看不出是什麼；報價單分組改成以「類別標籤＋廠商」辨識。
   檔名仍寫在 data-name（開檔／列印／另存都用它）與整列的 title，只是不佔版面。
   **只有報價單分組傳 true**，圖面／其他附件／訂單附件維持原樣不動。 */
function makeAttItem(att, showSource, hideName) {
    var catBadges = '';
    (att.category_names || []).forEach(function(cn) {
        if (cn === '作廢') return;
        catBadges += '<span class="label label-info" style="margin-right:2px;font-size:10px;">'+escapeHtml(cn)+'</span>';
    });
    var extBadge = '<span class="label label-default" style="margin-right:4px;font-size:10px;">'+escapeHtml((att.ext||'').toUpperCase())+'</span>';
    var srcBadge = '';
    if (showSource) {
        var src = att.source || 'other';
        srcBadge = '<span style="font-size:9px;font-weight:700;color:#fff;background:'+(_bomSourceColor[src]||'#999')+';border-radius:3px;padding:0 4px;margin-right:4px;">'+(_bomSourceLabel[src]||src)+'</span>';
    }
    var info = [dispDate(att.uploaded_at, true), att.uploaded_by, att.file_size, att.note].filter(Boolean).join(' · ');
    if (att.asm_comps) catBadges += '<span style="font-size:10px;font-weight:600;background:#FBEEDC;color:#7A4A12;border-radius:3px;padding:0 5px;margin-right:4px;">組合圖'
        + (att.asm_comps.length ? ' · ' + att.asm_comps.length + ' 零件' : '') + '</span>';
    // 版次／發行章日期（只有料號附件有這兩欄；報價/訂單附件不顯示）
    // 版次 0 也要顯示：不可用 if(att.revision) 判斷（0 / "0" 會被當成沒填）
    var revBadge = '';
    if (att.revision !== null && att.revision !== undefined && String(att.revision) !== '')
        revBadge = '<span style="background:#eef4fb;color:#1a5276;font-size:10px;font-weight:600;padding:0 5px;border-radius:3px;margin-right:4px;" title="版次">Rev.'+escapeHtml(att.revision)+'</span>';
    // 發行章日期是圖面變更的新舊判定依據（ai-rules/15）：自家出的圖沒填就偵測不到變更，
    // 所以留白不夠，要紅字明講（跟 master_data_management 的附件清單同一套判斷）。
    var issBadge = '';
    if (att.issue_stamp_date)
        issBadge = '<span style="background:#FFF3E2;color:#8a5a12;border:1px solid #E4D3BC;font-size:10px;font-weight:600;padding:0 5px;border-radius:3px;margin-right:4px;" title="發行章日期（圖面變更的新舊依據）">發行 '+escapeHtml(dispDate(att.issue_stamp_date))+'</span>';
    else if (att.is_own_drawing == 1)
        issBadge = '<span style="background:#fdecea;color:#c0392b;border:1px solid #f5b7b1;font-size:10px;font-weight:600;padding:0 5px;border-radius:3px;margin-right:4px;" title="自家出的圖但沒有發行章日期，無法偵測圖面變更——請到料號主檔的附件編輯補上">未設發行日</span>';
    var isObs = (att.category_names || []).indexOf('作廢') >= 0;
    var st = isObs ? 'background:#fff0f0;border-left:3px solid #e74c3c;' : '';
    var bindTag = att.bind_from ? '<br><span style="font-size:10px;color:#1ABB9C;"><i class="fa fa-link"></i> '+bindFromText(att.bind_from)+'</span>' : '';
    // 廠商：緊接在類別標籤旁（使用者指定的位置）；沒綁廠商的附件完全看不出差別
    var makerBadge = att.maker_no
        ? '<span style="font-size:10px;font-weight:600;background:#FFF3E2;color:#8a5a12;border:1px solid #E4D3BC;border-radius:3px;padding:0 5px;margin-right:4px;" title="廠商"><i class="fa fa-industry" style="margin-right:2px;"></i>'+escapeHtml(att.maker_name || att.maker_no)+'</span>'
        : '';
    // 製程標籤（上傳／編輯附件時選的加工項目；留空＝共用圖就不顯示。與料號主檔的附件清單一致）
    var procBadge = (att.source !== 'quote' && att.process_combo)
        ? '<span style="font-size:10px;font-weight:600;background:#FCE9CF;color:#6B4A2B;border:1px solid #E4B27A;border-radius:3px;padding:0 5px;margin-right:4px;" title="'+escapeHtml('製程組合「'+att.process_combo.name+'」：'+att.process_combo.full)+'"><i class="fa fa-cogs" style="margin-right:2px;"></i>'+escapeHtml(att.process_combo.name)+'</span>'
        : (att.source !== 'quote' && att.process_tag)
        ? '<span style="font-size:10px;font-weight:600;background:#F3E9DC;color:#6B4A2B;border:1px solid #E4D3BC;border-radius:3px;padding:0 5px;margin-right:4px;" title="製程標籤"><i class="fa fa-cogs" style="margin-right:2px;"></i>'+escapeHtml(att.process_tag)+'</span>'
        : '';
    // 不顯示檔名時，整列至少要有東西可辨識：類別標籤／廠商都沒有才退回「（未分類）」
    var nameHtml = hideName
        ? ((catBadges || makerBadge) ? '' : '<span style="color:#aaa;">（未分類）</span>')
        : escapeHtml(att.display_name);
    // 料號附件綁定到報價單而顯示在報價群組裡的（2026-09-08）：標明檔案本體在料號附件那邊，
    // 免得使用者以為報價單裡另外存了一份
    var fromPartBadge = att.from_part
        ? '<span style="font-size:9px;font-weight:700;background:#F0A24B;color:#4A3524;border-radius:3px;padding:0 4px;margin-right:4px;" title="這是料號附件綁定過來的，檔案本體在料號主檔；要修改請到料號附件">料號附件</span>'
        : '';
    return '<a href="#" class="list-group-item bom-file-item att-file-item"'
        + ' data-path="'+escapeHtml(att.url)+'"'
        + ' data-type="'+escapeHtml(att.ext)+'"'
        + ' data-name="'+escapeHtml(att.display_name)+'"'
        + ' data-can-dl="'+(att.can_dl === 0 ? '0' : '1')+'"'
        + ' data-obsolete="'+(isObs?'1':'0')+'"'
        + ' title="'+escapeHtml(att.display_name)+'"'
        + ' style="'+st+'">'
        + (isObs ? '<div style="display:inline-block;background:#e74c3c;color:#fff;font-size:10px;font-weight:700;padding:0 7px;border-radius:3px;letter-spacing:1px;margin-bottom:3px;">⊘ 作廢</div><br>' : '')
        + '<p class="list-group-item-text" style="'+(isObs?'color:#c0392b;text-decoration:line-through;':'')+'">'
        + srcBadge + fromPartBadge + extBadge + catBadges + procBadge + makerBadge + revBadge + issBadge + nameHtml
        + (info ? '<br><small style="color:#aaa;font-size:10px;">'+escapeHtml(info)+'</small>' : '')
        + bindTag
        + '</p></a>';
}

function showEmpty(msg) {
    $('#img-zoom-wrap, #bom-pdf-frame, #bom-3d-wrap, #bom-quote-detail, #album-grid-wrap').hide();
    $('#btn-print, #btn-zoom-in, #btn-zoom-out, #btn-zoom-reset, #btn-save, #btn-save-pdf, #btn-paint').hide();
    $('#viewer-content .bom-obsolete-overlay').remove();
    $('#viewer-title').text('');
    $('#viewer-placeholder').text(msg).show();
}
function applyObsoleteOverlay(isObs) {
    $('#viewer-content .bom-obsolete-overlay').remove();
    if (isObs) {
        $('#viewer-content').css('position','relative').append(
            '<div class="bom-obsolete-overlay" style="position:absolute;inset:0;display:flex;align-items:center;justify-content:center;pointer-events:none;z-index:10;">'
            + '<div style="color:rgba(220,53,69,0.45);font-size:88px;font-weight:900;letter-spacing:12px;text-shadow:0 2px 16px rgba(220,53,69,.15);user-select:none;transform:rotate(-20deg);">作廢</div>'
            + '</div>'
        );
    }
}

// 分頁控制列（d.total_pages>1 才顯示；bom 模式沒有分頁資訊故 total_pages 為空，不受影響）
function buildDrawingPagerHtml(d) {
    var tp = d.total_pages || 1;
    if (tp <= 1) return '';
    var page = d.page || 1;
    var prevDisabled = page <= 1;
    var nextDisabled = page >= tp;
    return '<li class="list-group-item" style="cursor:default;background:#fbf7ef;border-top:2px solid #e6c9a0;">'
        +  '<div style="font-size:11px;color:#8a5a2b;text-align:center;margin-bottom:5px;">'
        +  '第 ' + page + ' / ' + tp + ' 頁（共 ' + (d.total_boms || 0) + ' 筆批次，每頁 ' + (d.per_page || 10) + ' 筆；預設只載最新批次以加快載入）</div>'
        +  '<div style="display:flex;gap:6px;justify-content:center;">'
        +  '<button type="button" class="btn btn-default btn-xs bom-draw-page-btn" data-page="' + (page - 1) + '"' + (prevDisabled ? ' disabled' : '') + '><i class="fa fa-chevron-left"></i> 較新批次</button>'
        +  '<button type="button" class="btn btn-default btn-xs bom-draw-page-btn" data-page="' + (page + 1) + '"' + (nextDisabled ? ' disabled' : '') + '>較舊批次 <i class="fa fa-chevron-right"></i></button>'
        +  '</div></li>';
}
$(document).on('click', '.bom-draw-page-btn', function() {
    if ($(this).is(':disabled')) return;
    var p = parseInt($(this).data('page'), 10) || 1;
    loadDrawingPage(p, function() { renderTabbar(); if (_activeTab === 'drawing') renderDrawingList(); });
});

function renderDrawingList() {
    var d = _tabData.drawing || {};
    var listHtml = '', first = null;
    if (d.files && d.files.length > 0) {
        listHtml += '<li class="list-group-item list-group-item-info"><strong>BOM 圖檔</strong></li>';
        d.files.forEach(function(f, i) { if (i === 0 && !first) first = f; listHtml += makeItem(f, i === 0); });
    }
    if (d.erp_files && d.erp_files.length > 0) {
        var bomM = d.erp_files.filter(function(f) { return f.match_type === 'bom' || !f.match_type; });
        var didM = d.erp_files.filter(function(f) { return f.match_type === 'did'; });
        var noBom = !(d.files && d.files.length);
        if (bomM.length > 0) {
            listHtml += '<li class="list-group-item list-group-item-warning" style="margin-top:6px;"><strong>ERP/資材報告</strong></li>';
            bomM.forEach(function(f, i) { var a = (noBom && i === 0); if (a && !first) first = f; listHtml += makeItem(f, a); });
        }
        if (didM.length > 0) {
            listHtml += '<li class="list-group-item list-group-item-danger" style="margin-top:6px;"><strong>不確定批號 (僅匹配料號)</strong></li>';
            didM.forEach(function(f, i) { var a = (noBom && !bomM.length && i === 0); if (a && !first) first = f; listHtml += makeItem(f, a); });
        }
    }
    var pagerHtml = buildDrawingPagerHtml(d);
    if (!listHtml && !pagerHtml) { $('#bom-file-list').html('<div class="alert alert-warning" style="margin:10px;">無相關圖檔</div>'); showEmpty('無相關圖檔'); return; }
    if (!listHtml) { showEmpty('此頁沒有圖檔，請翻頁查看其他批次'); }
    $('#bom-file-list').html(listHtml + pagerHtml);
    if (first) showFile(first.path, first.type, first.name, first.can_dl);
}

// 組合圖底下的零件清單（可展開；零件屬於別的料號時標「引用料號」）
function asmCompsHtml(att) {
    if (!att.asm_comps) return '';
    var h = '<div class="asm-comps" style="background:#FEFAF4;border-bottom:1px solid #f0e4d4;padding:3px 10px 5px 14px;font-size:11px;">'
        + '<a href="javascript:void(0)" class="asm-comps-toggle" style="color:#8A5A2B;"><i class="fa fa-caret-right"></i> 零件 ' + att.asm_comps.length + ' 個</a>'
        + '<div class="asm-comps-body" style="display:none;">';
    if (!att.asm_comps.length) h += '<div style="color:#999;padding:3px 0 0 14px;">尚未指定零件（到料號主檔附件的「管理零件」加入）。</div>';
    att.asm_comps.forEach(function(c) {
        h += '<div style="padding:3px 0 0 14px;line-height:1.5;"><i class="fa fa-cube" style="color:#bbb;margin-right:4px;"></i><span style="word-break:break-word;">' + escapeHtml(c.name) + '</span>'
          + (c.ref ? '<div style="margin:1px 0 0 18px;"><span style="background:#eef4fb;color:#1a5276;border-radius:3px;padding:0 5px;" title="這個零件屬於別的料號，這裡只是引用">引用料號 ' + escapeHtml(c.part_no) + '</span></div>' : '')
          + '</div>';
    });
    return h + '</div></div>';
}
$(document).on('click', '.asm-comps-toggle', function(e) {
    e.preventDefault(); e.stopPropagation();
    var b = $(this).siblings('.asm-comps-body').toggle();
    $(this).find('i').attr('class', 'fa fa-caret-' + (b.is(':visible') ? 'down' : 'right'));
});

function renderAttList(tab) {
    var arr = _tabData[tab] || [];
    if (arr.length === 0) {
        var msg = '無其他附件';
        $('#bom-file-list').html('<div class="alert alert-warning" style="margin:10px;">'+msg+'</div>');
        showEmpty(msg); return;
    }
    // 相簿標籤（產品照片等）的照片收成相簿列排在最上面，其餘附件照舊逐列顯示
    var html = buildAlbumRows(arr);
    var plain = arr.filter(function(att){ return !att.is_album; });
    plain.forEach(function(att) { html += makeAttItem(att) + asmCompsHtml(att); });
    $('#bom-file-list').html(html);
    if (plain.length) {
        var f0 = plain[0];
        $('#bom-file-list .bom-file-item').first().addClass('active');
        showFile(f0.url, f0.ext, f0.display_name, f0.can_dl);
        applyObsoleteOverlay((f0.category_names || []).indexOf('作廢') >= 0);
    } else {
        // 整個分頁都是照片時，直接打開第一本相簿（不要停在「從左側選擇檔案」）
        var first = $('#bom-file-list .att-album-item').first();
        if (first.length) { first.addClass('active'); showAlbumGrid(first.data('album')); }
        else showEmpty('無其他附件');
    }
}

// ── 訂單／報價分頁：以訂單為主分組，訂單來源報價單(order_track.quote_no)巢狀顯示於該訂單底下；
// 尚未轉單的報價單獨立列出（明細＋附件，仿附件二報價跳窗）──────────────────
function buildOrderQuoteGroups() {
    var oAtts = _tabData.order_attach || [];
    var qAtts = _tabData.quote || [];
    var summaries = _tabData.quoteSummaries || {};

    var orderGroups = {};
    oAtts.forEach(function(a) {
        var oo = a.order_oo || '__unknown__';
        if (!orderGroups[oo]) {
            orderGroups[oo] = { order_oo: oo, order_date: a.order_date, delivery_date: a.delivery_date,
                                 qty: a.qty, client_name: a.client_name, quote_no: a.quote_no || null, files: [] };
        }
        orderGroups[oo].files.push(a);
    });

    var quoteGroups = {};
    qAtts.forEach(function(f) { var q = f.quote_no || '__unknown__'; (quoteGroups[q] = quoteGroups[q] || []).push(f); });
    Object.keys(summaries).forEach(function(q) { if (!quoteGroups[q]) quoteGroups[q] = []; });

    // 已被某訂單巢狀帶出的報價單號不再重複於獨立清單出現
    var consumed = {};
    Object.keys(orderGroups).forEach(function(oo) { var qn = orderGroups[oo].quote_no; if (qn) consumed[qn] = true; });
    var standaloneQnos = Object.keys(quoteGroups).filter(function(q) { return !consumed[q]; });

    return { orderGroups: orderGroups, quoteGroups: quoteGroups, summaries: summaries, standaloneQnos: standaloneQnos };
}

// nested=true 時縮排＋加註「來自報價」，用於巢狀顯示在訂單底下；平常獨立顯示不需要
function quoteHeadHtml(qno, qs, nested) {
    var qProcs = [];
    if (qs && qs.items) {
        qs.items.forEach(function(it) {
            var procParts = (it.processes || []).map(function(p) { return p.name; });
            var subParts  = (it.subtags || []);
            if (!procParts.length && !subParts.length) return;
            var key = procParts.concat(subParts).join('|');
            var label = procParts.map(escapeHtml).join('・');
            if (subParts.length) label += '<span style="color:#555;">・' + subParts.map(escapeHtml).join('・') + '</span>';
            if (qProcs.filter(function(x) { return x.key === key; }).length === 0) qProcs.push({ key: key, label: label });
        });
    }
    var qOrderNos = [];
    if (qs && qs.items) {
        qs.items.forEach(function(it) { if (it.order_oo && qOrderNos.indexOf(it.order_oo) === -1) qOrderNos.push(it.order_oo); });
    }
    var html = '<div class="bom-quote-head" data-qno="' + escapeHtml(qno) + '" style="background:'
        + (nested ? '#fbf7ef' : '#faf1e0') + ';border-bottom:2px solid #e6c9a0;padding:' + (nested ? '6px 8px' : '8px 10px')
        + ';cursor:pointer;' + (nested ? 'border-left:3px solid #d4a24b;margin-left:10px;' : '') + '">';
    html += '<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:6px;">';
    html += '<span style="font-size:' + (nested ? '11px' : '12px') + ';font-weight:700;color:#8a4b0f;font-family:Consolas,monospace;">'
        + (nested ? '<i class="fa fa-level-up fa-rotate-90" style="margin-right:3px;color:#c99a55;"></i>來自報價 ' : '')
        + escapeHtml(qno === '__unknown__' ? '（未知報價單）' : qno) + '</span>';
    if (qs && qs.total_amount) html += '<span style="font-size:11px;color:#c0392b;font-weight:600;white-space:nowrap;">$' + Number(qs.total_amount).toLocaleString() + '</span>';
    html += '</div>';
    if (qOrderNos.length) {
        html += '<div style="margin-top:2px;">' + qOrderNos.map(function(o) {
            return '<span style="font-size:10px;font-weight:700;color:#fff;background:#1ABB9C;border-radius:3px;padding:0 5px;margin-right:3px;"><i class="fa fa-exchange"></i> ' + escapeHtml(o) + '</span>';
        }).join('') + '</div>';
    }
    if (qs && qs.bind_from) html += '<div style="font-size:10px;color:#1ABB9C;margin-top:2px;"><i class="fa fa-link"></i> ' + bindFromText(qs.bind_from) + '</div>';
    if (qProcs.length) {
        html += '<div style="margin-top:2px;display:flex;flex-direction:column;gap:1px;">';
        qProcs.forEach(function(p) { html += '<span style="font-size:10px;font-weight:600;color:#1b5e20;background:#e8f5e9;border-radius:3px;padding:0 5px;line-height:1.7;align-self:flex-start;">' + p.label + '</span>'; });
        html += '</div>';
    }
    if (qs) {
        html += '<div style="font-size:11px;color:#666;margin-top:2px;display:flex;gap:8px;flex-wrap:wrap;">';
        if (qs.quote_date)  html += '<span><i class="fa fa-calendar" style="color:#bbb;margin-right:2px;"></i>' + escapeHtml(dispDate(qs.quote_date)) + '</span>';
        if (qs.client_name) html += '<span><i class="fa fa-building-o" style="color:#bbb;margin-right:2px;"></i>' + escapeHtml(qs.client_name) + '</span>';
        html += '</div>';
    }
    html += '<div style="font-size:10px;color:#b5793a;margin-top:3px;"><i class="fa fa-eye"></i> 點此看報價明細</div>';
    html += '</div>';
    return html;
}

function orderGroupHtml(og, quoteGroups, summaries) {
    var html = '<div class="bom-order-head" style="background:#eafaf6;border-bottom:2px solid #b6e6da;padding:8px 10px;">';
    html += '<span style="font-size:12px;font-weight:700;color:#0e8c73;font-family:Consolas,monospace;"><i class="fa fa-truck"></i> '
        + escapeHtml(og.order_oo === '__unknown__' ? '（未知訂單）' : og.order_oo) + '</span>';
    var info = [];
    if (og.order_date) info.push(dispDate(og.order_date));
    if (og.client_name) info.push(og.client_name);
    if (og.qty) info.push('數量 ' + og.qty);
    if (og.delivery_date) info.push('交期 ' + dispDate(og.delivery_date));
    if (info.length) html += '<div style="font-size:11px;color:#666;margin-top:2px;">' + info.map(escapeHtml).join('　') + '</div>';
    html += '</div>';
    og.files.forEach(function(f) { html += makeAttItem(f); });
    if (og.quote_no && quoteGroups.hasOwnProperty(og.quote_no)) {
        html += quoteHeadHtml(og.quote_no, summaries[og.quote_no], true);
        (quoteGroups[og.quote_no] || []).forEach(function(f) { html += makeAttItem(f, false, true); });
    }
    return html;
}

function renderOrderQuoteTab() {
    var g = buildOrderQuoteGroups();
    var orderOos = Object.keys(g.orderGroups);

    // 排序鍵：訂單用訂單日期，尚未轉單的報價單用報價日期/附件上傳日期
    function sortKeyOrder(oo) {
        var og = g.orderGroups[oo];
        if (og.order_date) return og.order_date;
        var d = '';
        og.files.forEach(function(f) { if (f.uploaded_at > d) d = f.uploaded_at; });
        return d;
    }
    function sortKeyQuote(q) {
        var qs = g.summaries[q];
        var d = (qs && qs.quote_date) || '';
        (g.quoteGroups[q] || []).forEach(function(f) { if (f.uploaded_at > d) d = f.uploaded_at; });
        return d;
    }

    var entries = orderOos.filter(function(o) { return o !== '__unknown__'; })
        .map(function(o) { return { type: 'order', key: o, sortKey: sortKeyOrder(o) }; })
        .concat(g.standaloneQnos.filter(function(q) { return q !== '__unknown__'; })
        .map(function(q) { return { type: 'quote', key: q, sortKey: sortKeyQuote(q) }; }));
    if (g.orderGroups['__unknown__']) entries.push({ type: 'order', key: '__unknown__', sortKey: '' });
    if (g.standaloneQnos.indexOf('__unknown__') !== -1 && (g.quoteGroups['__unknown__'] || []).length) {
        entries.push({ type: 'quote', key: '__unknown__', sortKey: '' });
    }
    entries.sort(function(a, b) { return b.sortKey > a.sortKey ? 1 : (b.sortKey < a.sortKey ? -1 : 0); });

    if (!entries.length) {
        $('#bom-file-list').html('<div class="alert alert-warning" style="margin:10px;">無訂單附件或報價資料</div>');
        showEmpty('無訂單附件或報價資料'); return;
    }

    var html = '';
    entries.forEach(function(e) {
        if (e.type === 'order') {
            html += orderGroupHtml(g.orderGroups[e.key], g.quoteGroups, g.summaries);
        } else {
            html += quoteHeadHtml(e.key, g.summaries[e.key], false);
            (g.quoteGroups[e.key] || []).forEach(function(f) { html += makeAttItem(f, false, true); });
        }
    });
    $('#bom-file-list').html(html);

    var first = entries[0];
    if (first.type === 'order') {
        var og = g.orderGroups[first.key];
        if (og.files.length) {
            $('#bom-file-list .bom-file-item').first().addClass('active');
            showFile(og.files[0].url, og.files[0].ext, og.files[0].display_name, og.files[0].can_dl);
            applyObsoleteOverlay((og.files[0].category_names || []).indexOf('作廢') >= 0);
        } else if (og.quote_no) {
            showQuoteDetail(og.quote_no);
        }
    } else {
        showQuoteDetail(first.key);
    }
}

function showQuoteDetail(qno) {
    var qs = (_tabData.quoteSummaries || {})[qno] || null;
    $('#bom-file-list .bom-file-item').removeClass('active');
    $('#bom-file-list .bom-quote-head').css('background', '#faf1e0');
    $('#bom-file-list .bom-quote-head[data-qno="' + qno + '"]').css('background', '#f2dcb8');
    $('#img-zoom-wrap, #bom-pdf-frame, #bom-3d-wrap, #viewer-placeholder').hide();
    $('#viewer-content .bom-obsolete-overlay').remove();
    $('#btn-print, #btn-zoom-in, #btn-zoom-out, #btn-zoom-reset, #btn-save, #btn-save-pdf, #btn-paint').hide();
    $('#viewer-title').text(qno === '__unknown__' ? '（未知報價單）' : qno);

    var html = '<div style="width:100%;height:100%;overflow-y:auto;padding:16px;background:#fff;">';
    html += '<div style="margin-bottom:12px;">';
    html += '<div style="font-size:15px;font-weight:700;color:#8a4b0f;padding-bottom:8px;border-bottom:2px solid #e6c9a0;"><i class="fa fa-file-text-o" style="margin-right:6px;"></i>' + escapeHtml(qno === '__unknown__' ? '（未知報價單）' : qno) + '</div>';
    if (qs && qs.bind_from) html += '<div style="font-size:11px;color:#1ABB9C;margin-top:4px;"><i class="fa fa-link"></i> ' + bindFromText(qs.bind_from) + '</div>';
    html += '</div>';
    if (!qs) {
        html += '<div style="color:#aaa;font-size:12px;">此報價單無明細資料（可能僅有附件）。</div>';
    } else {
        html += '<table style="font-size:12px;width:100%;max-width:480px;margin-bottom:16px;border-collapse:collapse;">';
        var rows = [['報價日期', dispDate(qs.quote_date)], ['客戶名稱', qs.client_name], ['有效日期', dispDate(qs.valid_date)], ['負責人員', qs.handler_name], ['總金額', qs.total_amount ? '$' + Number(qs.total_amount).toLocaleString() : '']];
        rows.forEach(function(r) { if (!r[1]) return; html += '<tr><td style="color:#888;padding:3px 8px 3px 0;white-space:nowrap;">' + escapeHtml(r[0]) + '</td><td style="padding:3px 0;font-weight:600;color:#2c3e50;">' + escapeHtml(String(r[1])) + '</td></tr>'; });
        if (qs.quote_note) html += '<tr><td style="color:#888;padding:3px 8px 3px 0;white-space:nowrap;">報價單備註</td><td style="padding:3px 0;color:#7d3c98;">' + escapeHtml(qs.quote_note) + '</td></tr>';
        if (qs.internal_note) html += '<tr><td style="color:#888;padding:3px 8px 3px 0;white-space:nowrap;">本單備註</td><td style="padding:3px 0;color:#b5722a;">' + escapeHtml(qs.internal_note) + '</td></tr>';
        html += '</table>';
        if (qs.items && qs.items.length) {
            html += '<div style="font-size:12px;font-weight:700;color:#2c3e50;margin-bottom:6px;">報價品項</div>';
            html += '<table style="width:100%;font-size:11px;border-collapse:collapse;"><thead><tr style="background:#f7efe2;">';
            html += '<th style="padding:4px 6px;text-align:left;border-bottom:1px solid #e6d3b3;">料號</th><th style="padding:4px 6px;text-align:left;border-bottom:1px solid #e6d3b3;">製程／備註</th><th style="padding:4px 6px;text-align:right;border-bottom:1px solid #e6d3b3;">數量</th><th style="padding:4px 6px;text-align:right;border-bottom:1px solid #e6d3b3;">單價</th></tr></thead><tbody>';
            qs.items.forEach(function(it) {
                var procParts = (it.processes || []).map(function(p) { return escapeHtml(p.name); });
                var subParts  = (it.subtags || []).map(escapeHtml);
                var combined = '';
                if (procParts.length || subParts.length) {
                    var mainLine = procParts.join('・');
                    if (subParts.length) mainLine += '<span style="color:#555;">・' + subParts.join('・') + '</span>';
                    combined += '<div style="color:#1b5e20;font-weight:600;">' + mainLine + '</div>';
                }
                if (it.specification) combined += '<div style="color:#7d3c98;font-size:10px;">' + escapeHtml(it.specification) + '</div>';
                if (!combined) combined = '<span style="color:#ccc;">—</span>';
                var tiers = (it.is_tiered && it.tiers) ? it.tiers : [];
                if (tiers.length) {
                    // 階梯報價：逐階列出數量區間與單價（品項本身沒有數量與單價）
                    tiers.forEach(function(t, ti) {
                        html += '<tr style="border-bottom:1px solid ' + (ti === tiers.length - 1 ? '#f0f0f0' : '#f9f9f9') + ';">';
                        if (ti === 0) {
                            html += '<td rowspan="' + tiers.length + '" style="padding:4px 6px;color:#1a5276;font-weight:600;vertical-align:middle;">' + escapeHtml(it.product_id || '') + '</td>';
                            html += '<td rowspan="' + tiers.length + '" style="padding:4px 6px;line-height:1.6;vertical-align:middle;">' + combined + '<div style="color:#888;font-size:10px;">（階梯報價，單價依訂購數量區間）</div></td>';
                        }
                        var tol = EGQuoteTier.tolText(t);
                        html += '<td style="padding:4px 6px;text-align:right;white-space:nowrap;">' + escapeHtml(EGQuoteTier.rangeText(t)) + ' ' + escapeHtml(it.unit || 'PCS') + (tol ? '<div style="font-size:10px;color:#a06a1f;">' + tol + '</div>' : '') + '</td>';
                        html += '<td style="padding:4px 6px;text-align:right;color:#c0392b;">' + escapeHtml(EGQuoteTier.priceText(t) || '—') + '</td>';
                        html += '</tr>';
                    });
                } else {
                    html += '<tr style="border-bottom:1px solid #f0f0f0;">';
                    html += '<td style="padding:4px 6px;color:#1a5276;font-weight:600;">' + escapeHtml(it.product_id || '') + '</td>';
                    html += '<td style="padding:4px 6px;line-height:1.6;">' + combined + '</td>';
                    html += '<td style="padding:4px 6px;text-align:right;">' + escapeHtml(String(it.quantity || '')) + ' ' + (it.unit || '') + '</td>';
                    html += '<td style="padding:4px 6px;text-align:right;color:' + (it.is_tiered ? '#888' : '#c0392b') + ';">' + (it.is_tiered ? '(階梯)' : (it.unit_price ? '$' + Number(it.unit_price).toLocaleString() : '—')) + '</td>';
                    html += '</tr>';
                }
                // 已轉訂單：下方一併顯示該筆訂單資料與訂單附件
                if (it.order_oo) {
                    html += '<tr style="border-bottom:1px solid #f0f0f0;background:#eafaf6;">';
                    html += '<td colspan="4" style="padding:5px 6px;">';
                    html += '<div style="font-size:11px;color:#1ABB9C;font-weight:700;"><i class="fa fa-exchange"></i> 訂單 ' + escapeHtml(it.order_oo) + '</div>';
                    var oInfo = [];
                    if (it.order_date)     oInfo.push('訂單日期：' + dispDate(it.order_date));
                    if (it.order_delivery) oInfo.push('交期：' + dispDate(it.order_delivery));
                    if (it.order_qty)      oInfo.push('數量：' + it.order_qty);
                    if (it.order_unit_price) oInfo.push('單價：$' + Number(it.order_unit_price).toLocaleString());
                    if (oInfo.length) html += '<div style="font-size:10px;color:#555;margin-top:2px;">' + oInfo.map(escapeHtml).join('　') + '</div>';
                    if (it.order_attachments && it.order_attachments.length) {
                        html += '<div style="font-size:10px;color:#666;margin-top:3px;">';
                        html += it.order_attachments.map(function(oa) {
                            var catBadge = (oa.category_names || []).map(function(cn) {
                                return '<span style="background:#FFF3E2;border:1px solid #E4D3BC;color:#8a5a2b;border-radius:3px;padding:0 3px;margin-right:2px;">' + escapeHtml(cn) + '</span>';
                            }).join('');
                            return '<div style="margin-top:2px;"><i class="fa fa-file-o"></i> <a href="' + oa.url + '" target="_blank" style="color:#337ab7;">' + escapeHtml(oa.display_name) + '</a> ' + catBadge + '</div>';
                        }).join('');
                        html += '</div>';
                    } else {
                        html += '<div style="font-size:10px;color:#aaa;margin-top:3px;">（此訂單尚無附件）</div>';
                    }
                    html += '</td></tr>';
                }
            });
            html += '</tbody></table>';
        }
    }
    html += '</div>';
    $('#bom-quote-detail').html(html).show();
}

function switchTab(tab) {
    if (!_tabEnabled[tab]) return;
    _tagFilterActive = null; // 切換分頁＝離開全域篩選結果檢視，回到該分頁正常顯示
    renderTagFilterBar();
    _activeTab = tab;
    $('#bom-tabbar .bom-tab').removeClass('active').filter('[data-tab="'+tab+'"]').addClass('active');
    if (tab === 'drawing') renderDrawingList();
    else if (tab === 'order_attach') renderOrderQuoteTab();
    else renderAttList(tab);
}
$(document).on('click', '#bom-tabbar .bom-tab', function() { switchTab($(this).data('tab')); });
$(document).on('click', '.bom-quote-head', function() { showQuoteDetail($(this).data('qno')); });

// ── 頂列跨分頁全域標籤篩選（報價/其他/訂單附件三種來源的附件類別標籤一起篩，圖面分頁的圖檔沒有這種標籤不參與）──
var _tagFilterActive = null; // 目前套用的標籤名稱；null=未篩選
function renderTagFilterBar() {
    if (_mode !== 'did') { $('#bom-tag-filter-bar').hide(); return; }
    var tagSet = {};
    ['quote', 'other', 'order_attach'].forEach(function(t) {
        (_tabData[t] || []).forEach(function(f) { (f.category_names || []).forEach(function(cn) { if (cn !== '作廢') tagSet[cn] = true; }); });
    });
    var tags = Object.keys(tagSet).sort();
    if (!tags.length) { $('#bom-tag-filter-bar').hide(); return; }
    var html = '<span style="color:#8a5a2b;font-weight:700;margin-right:4px;"><i class="fa fa-filter"></i> 標籤篩選：</span>';
    tags.forEach(function(t) {
        var active = (_tagFilterActive === t);
        html += '<span class="bom-tag-chip" data-tag="' + escapeHtml(t) + '" style="display:inline-block;cursor:pointer;margin:0 4px 4px 0;padding:1px 8px;border-radius:10px;font-size:11px;'
            + (active ? 'background:#d4761a;color:#fff;' : 'background:#fff;color:#8a5a2b;border:1px solid #e6c9a0;') + '">' + escapeHtml(t) + '</span>';
    });
    if (_tagFilterActive) html += '<span id="bom-tag-clear" style="cursor:pointer;color:#c0392b;font-size:11px;margin-left:6px;"><i class="fa fa-times-circle"></i> 清除篩選</span>';
    $('#bom-tag-filter-bar').html(html).show();
}
function renderTagFilterResults() {
    $('#bom-tabbar .bom-tab').removeClass('active');
    var items = [];
    ['quote', 'other', 'order_attach'].forEach(function(t) {
        (_tabData[t] || []).forEach(function(f) { if ((f.category_names || []).indexOf(_tagFilterActive) !== -1) items.push(f); });
    });
    if (!items.length) { $('#bom-file-list').html('<div class="alert alert-warning" style="margin:10px;">此標籤沒有符合的附件</div>'); showEmpty('此標籤沒有符合的附件'); return; }
    $('#bom-file-list').html(items.map(function(f) { return makeAttItem(f, true); }).join(''));
    var f0 = items[0];
    $('#bom-file-list .bom-file-item').first().addClass('active');
    showFile(f0.url, f0.ext, f0.display_name, f0.can_dl);
    applyObsoleteOverlay((f0.category_names || []).indexOf('作廢') >= 0);
}
$(document).on('click', '.bom-tag-chip', function() {
    var t = $(this).data('tag');
    _tagFilterActive = (_tagFilterActive === t) ? null : t;
    renderTagFilterBar();
    if (_tagFilterActive) renderTagFilterResults(); else switchTab(_activeTab);
});
$(document).on('click', '#bom-tag-clear', function() {
    _tagFilterActive = null;
    renderTagFilterBar();
    switchTab(_activeTab);
});

// ── 料號主檔切換器 ─────────────────────────────────────────────────────
// 同一個料號文字可能對到多筆 d_setting（不同客戶／版次）。過去是把全部混在一起顯示，
// 造成「相同料號但不同客戶的圖面／附件混在同一個畫面」。現在一次只看一筆，
// 其餘由這個切換器換過去（換頁重載，讓四個分頁的資料一起換掉，不會有半新半舊）。
function renderPartScopeBar() {
    if (_mode !== 'did' || !_partCands || _partCands.length <= 1) return;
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

// ── 載入 ───────────────────────────────────────────────────────────────
function loadBomMode() {
    $.post('OreadyReply_ForPm_BaseOfTime.php', { action: 'get_bom_files', bom: _bom }, function(res) {
        _tabData.drawing = {
            files:     (res && res.success && res.files)     ? res.files     : [],
            erp_files: (res && res.success && res.erp_files) ? res.erp_files : []
        };
        renderDrawingList();
    }, 'json').fail(function() {
        $('#bom-file-list').html('<div class="alert alert-danger" style="margin:10px;">載入失敗，請重試</div>');
    });
}

// 圖面分頁（did 模式專用）：預設只載最新10筆BOM批次，超過的要按「較舊批次」才載入，
// 避免累積批次很多的料號（實測有556筆）每次開頁都要掃整個NAS資料夾比對全部批次。
function loadDrawingPage(page, afterLoad) {
    $.post('', { action: 'get_files_by_did', d_id: _d_id, pk: _pk, page: page || 1 }, function(res) {
        _tabData.drawing = {
            files:       (res && res.success && res.files)       ? res.files       : [],
            erp_files:   (res && res.success && res.erp_files)   ? res.erp_files   : [],
            total_boms:  (res && res.success && res.total_boms  != null) ? res.total_boms  : null,
            page:        (res && res.success && res.page        != null) ? res.page        : 1,
            per_page:    (res && res.success && res.per_page    != null) ? res.per_page    : 10,
            total_pages: (res && res.success && res.total_pages != null) ? res.total_pages : 1
        };
        if (afterLoad) afterLoad();
    }, 'json').fail(function() {
        _tabData.drawing = { files: [], erp_files: [], total_boms: null, page: 1, per_page: 10, total_pages: 1 };
        if (afterLoad) afterLoad();
    });
}

function loadDidMode() {
    var pending = 1 + (_tabEnabled.other ? 1 : 0) + (_tabEnabled.order_attach ? 1 : 0);
    var done = function() { if (--pending <= 0) finishDidLoad(); };
    // 圖面（一律載入，預設第1頁＝最新10筆批次）
    loadDrawingPage(1, function() { renderTabbar(); done(); });
    // 其他附件
    if (_tabEnabled.other) {
        $.post('', { action: 'get_attachments_by_did', d_id: _d_id, pk: _pk }, function(res) {
            _tabData.other   = (res && res.success && res.attachments) ? res.attachments : [];
            _tabData.albums  = (res && res.albums) ? res.albums : [];   // 相簿清單（產品照片等標籤用）
        }, 'json').always(function() { renderTabbar(); done(); });
    }
    // 訂單／報價合併分頁：訂單附件（_canOrder）＋報價附件/明細（_canQuote，get_quote_summaries 以文字料號跨客戶查）
    if (_tabEnabled.order_attach) {
        var reqs = [];
        if (_canOrder) {
            reqs.push($.post('', { action: 'get_order_attachments_by_did', d_id: _d_id, pk: _pk }, function(res) {
                _tabData.order_attach = (res && res.success && res.attachments) ? res.attachments : [];
                _tabData.order_attach.forEach(function(a) { if (a.open_page > 0) _openPageByPath[a.url] = a.open_page; });
            }, 'json'));
        }
        if (_canQuote) {
            reqs.push($.post('', { action: 'get_quote_attachments_by_did', d_id: _d_id, pk: _pk }, function(res) {
                _tabData.quote = (res && res.success && res.attachments) ? res.attachments : [];
            }, 'json'));
            reqs.push($.post('../../src/store/Part_Attachment_API.php', { action: 'get_quote_summaries', part_no: _d_id, pk: _pk }, function(res) {
                _tabData.quoteSummaries = (res && res.success && res.data && typeof res.data === 'object' && !Array.isArray(res.data)) ? res.data : {};
            }, 'json'));
        }
        $.when.apply($, reqs).always(function() { renderTabbar(); done(); });
    }
    renderTabbar();
}

function finishDidLoad() {
    renderTabbar();
    renderTagFilterBar();
    renderPartScopeBar();
    // 預選：指定 tab 優先；否則第一個「啟用且有資料」的分頁；再否則圖面
    var order = ['drawing','order_attach','other'], pick = '';
    if (_initTab && _tabEnabled[_initTab]) pick = _initTab;
    if (!pick) { for (var i = 0; i < order.length; i++) { if (_tabEnabled[order[i]] && tabCount(order[i]) > 0) { pick = order[i]; break; } } }
    if (!pick) pick = 'drawing';
    switchTab(pick);
}

if (_mode === 'bom') loadBomMode(); else loadDidMode();

// ── 設定標籤 ──────────────────────────────────────────────────────────────
var _colorMap = { 'default':'#777777','primary':'#337ab7','success':'#5cb85c','info':'#5bc0de','warning':'#f0ad4e','danger':'#d9534f' };

function openFileTagsSetting() {
    $.post('', { action: 'get_file_tags_setting' }, function(res) {
        if (res.success) {
            $('#tagsSettingTable tbody').empty();
            if (res.config && res.config.length > 0) {
                res.config.forEach(function(item) { addTagRow(item.suffix, item.label, item.color); });
            }
            $('#fileTagsSettingModal').modal('show');
        } else {
            alert('載入設定失敗: ' + (res.message || '未知錯誤'));
        }
    }, 'json');
}

function addTagRow(suffix, label, color) {
    var c = _colorMap[color] || (color && color.startsWith('#') ? color : '#777777');
    var row = '<tr>'
        + '<td><input type="text" class="form-control input-sm tag-suffix" value="' + escapeHtml(suffix||'') + '" placeholder="-T"></td>'
        + '<td><input type="text" class="form-control input-sm tag-label" value="' + escapeHtml(label||'') + '" placeholder="叫料"></td>'
        + '<td><input type="color" class="form-control input-sm tag-color" value="' + escapeHtml(c) + '"></td>'
        + '<td><button type="button" class="btn btn-danger btn-xs" onclick="$(this).closest(\'tr\').remove()"><i class="fa fa-trash"></i></button></td>'
        + '</tr>';
    $('#tagsSettingTable tbody').append(row);
}

function saveFileTagsSetting() {
    var config = [];
    $('#tagsSettingTable tbody tr').each(function() {
        var suffix = $(this).find('.tag-suffix').val().trim();
        var label  = $(this).find('.tag-label').val().trim();
        var color  = $(this).find('.tag-color').val();
        if (suffix && label) config.push({ suffix: suffix, label: label, color: color });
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
