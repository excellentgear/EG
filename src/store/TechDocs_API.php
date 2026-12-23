<?php
/**
 * TechDocs_API.php — 技術文件 API（2026-12-23 由 views/Sales/Tech_Docs.php 拆出，行為不變）
 *   GET  ?action=file&id=       下載／預覽（PDF 與圖片直接顯示，其餘下載）
 *   POST action=list|upload|update|delete|cat_add|cat_rename|cat_delete|my_set|pref_set
 * 權限、資料表、標籤／大類處理的唯一實作見 src/common/tech_doc_lib.php。
 */
ini_set('session.gc_maxlifetime', 43200);
session_start();
require_once __DIR__ . '/../common/api_guard.php';   // 在職狀態守門（離職/留停者一律 403）
if (!isset($_SESSION['userName'])) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => '未登入，請重新登入'], JSON_UNESCAPED_UNICODE);
    exit;
}
require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../common/tech_doc_lib.php';

$db  = (new DBConnection())->getPDO();
$uid = (int)($_SESSION['id'] ?? 0);
$feat = rf_load_user_features_all($db, $uid);
$isAdmin = td_is_admin($feat);
$canUse  = td_can_use($db, $uid, $feat);

function tdOut($a) { header('Content-Type: application/json; charset=utf-8'); echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; }
function tdDt($s) { return $s ? str_replace('-', '.', substr($s, 0, 10)) . ' ' . substr($s, 11, 5) : ''; }

/* ── 下載／預覽（GET）──────────────────────────────────────────── */
$getAct = (string)($_GET['action'] ?? '');
if (in_array($getAct, ['file', 'preview_dwg', 'model'], true)) {
    if (!$canUse) { http_response_code(403); exit('無權限'); }
    td_ensure($db);
    $r = td_fetch_visible($db, $uid, (int)($_GET['id'] ?? 0));
    if (!$r || (int)$r['is_group'] === 1) { http_response_code(404); exit('找不到檔案'); }
    $path = td_dir($db) . $r['stored_name'];
    if (!is_file($path)) { http_response_code(404); exit('檔案不存在'); }
    $ext = strtolower(pathinfo($r['orig_name'], PATHINFO_EXTENSION));
    header('X-Content-Type-Options: nosniff');

    if ($getAct === 'preview_dwg') {
        // 2D 工程圖 → PDF 預覽（原檔保持原格式）：DWG 用 AutoCAD（dwg_preview_lib）、IDW 用 Inventor（inventor_preview_lib）
        if (!in_array($ext, td_2d_cad(), true)) { http_response_code(404); exit; }
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if ($ext === 'dwg') {
            require_once __DIR__ . '/../common/dwg_preview_lib.php';
            $pdf = eg_dwg_preview_pdf($db, $path);
        } else {
            // IDW 要看得到內容，同一資料群組內的 ipt/iam（以原始檔名）要一起給 Inventor
            require_once __DIR__ . '/../common/inventor_preview_lib.php';
            $comp = [];
            if ($r['parent_id'] !== null) {
                $cq = $db->prepare("SELECT orig_name, stored_name FROM tech_doc WHERE parent_id=? AND deleted_at IS NULL AND id<>?");
                $cq->execute([$r['parent_id'], $r['id']]);
                $rowsC = [];
                foreach ($cq->fetchAll(PDO::FETCH_ASSOC) as $c) $rowsC[] = ['original_name'=>$c['orig_name'], 'fs_path'=>td_dir($db) . $c['stored_name']];
                $comp = eg_inventor_companion_map($rowsC, $path);
            }
            $pdf = eg_inventor_drawing_pdf($db, $path, $comp, (string)$r['orig_name']);
        }
        if (!$pdf) { http_response_code(503); echo '工程圖轉 PDF 失敗或暫時無法使用，請改下載原檔'; exit; }
        header('Content-Type: application/pdf');
        header('Cache-Control: private, max-age=300');
        eg_attach_send_disposition(pathinfo($r['orig_name'], PATHINFO_FILENAME) . '.pdf');
        header('Content-Length: ' . filesize($pdf));
        readfile($pdf);
        exit;
    }
    if ($getAct === 'model') {
        // 3D 模型：stp/step/stl/obj/igs/iges 原檔直給檢視器；ipt/x_t 先轉成 STEP（唯一轉檔實作 inventor_preview_lib）
        $send = $path; $sendName = $r['orig_name'];
        if (in_array($ext, td_3d_convert(), true)) {
            require_once __DIR__ . '/../common/inventor_preview_lib.php';
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // 轉檔要好幾秒，先放掉 session 鎖
            $send = eg_inventor_preview_step($db, $path, [], (string)$r['orig_name']);
            if (!$send) { http_response_code(503); echo 'IPT/X_T 轉檔失敗或暫時無法使用'; exit; }
            $sendName = pathinfo($r['orig_name'], PATHINFO_FILENAME) . '.stp';
        } elseif (!in_array($ext, td_3d_native(), true)) { http_response_code(404); exit; }
        header('Content-Type: application/octet-stream');
        header('Cache-Control: private, max-age=300');
        eg_attach_send_disposition($sendName);
        header('Content-Length: ' . filesize($send));
        @ini_set('zlib.output_compression', '0');
        while (ob_get_level() > 0) { @ob_end_clean(); }
        readfile($send);
        exit;
    }

    // 一般檔案：PDF／圖片直接預覽；DWG、3D、其他一律下載（DWG 下載後由使用者電腦上的 CAD 程式開啟）
    $mime = ['pdf'=>'application/pdf','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif'][$ext] ?? 'application/octet-stream';
    if (!in_array($ext, ['pdf','jpg','jpeg','png','gif'], true)) $_GET['dl'] = 1;
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    eg_attach_send_disposition($r['orig_name']);
    readfile($path);
    exit;
}

/* ── API（POST）──────────────────────────────────────────────── */
if (($_POST['action'] ?? '') !== '') {
    $act = (string)$_POST['action'];
    if (!$canUse) tdOut(['success' => false, 'message' => '沒有使用技術文件的權限']);
    if (!hash_equals((string)$_SESSION['td_csrf'], (string)($_POST['csrf'] ?? ''))) tdOut(['success' => false, 'message' => '連線憑證失效，請重新整理頁面', 'code' => 'CSRF']);
    try {
        td_ensure($db);
        if ($act === 'list') {
            $kw = trim((string)($_POST['kw'] ?? ''));
            $cat = trim((string)($_POST['cat'] ?? ''));
            $tag = trim((string)($_POST['tag'] ?? ''));
            $scope = (string)($_POST['scope'] ?? 'all');   // all／mine／private
            $page = max(1, (int)($_POST['page'] ?? 1));
            $per = in_array((int)($_POST['per'] ?? 8), [5,8], true) ? (int)$_POST['per'] : 8;
            // 個人自訂疊加：每個人看到的分類／標籤 = 上傳者設定 ＋ 自己另外加的（tech_doc_user）
            $J = " LEFT JOIN tech_doc_user mu ON mu.doc_id=d.id AND mu.user_id=" . (int)$uid;
            $EC = "CONCAT_WS('|',NULLIF(d.category,''),NULLIF(mu.category,''))";
            $ET = "CONCAT_WS('|',NULLIF(d.tags,''),NULLIF(mu.tags,''))";
            $base = "d.deleted_at IS NULL AND d.parent_id IS NULL AND (d.visibility='public' OR d.uploaded_by=?)";
            $bp = [$uid];
            if ($scope === 'mine') { $base .= " AND d.uploaded_by=?"; $bp[] = $uid; }
            if ($scope === 'private') { $base .= " AND d.visibility='private' AND d.uploaded_by=?"; $bp[] = $uid; }
            // 大類按鈕與標籤清單依「目前範圍＋關鍵字」統計（不受自己的篩選影響才有意義，故只套範圍）
            $w = $base; $p = $bp;
            foreach (preg_split('/\s+/u', $kw, -1, PREG_SPLIT_NO_EMPTY) as $k) {
                // 資料群組：群組自己符合，或群組裡任一檔案的名稱／標籤符合，都算命中
                $w .= " AND (d.title LIKE ? OR d.orig_name LIKE ? OR $ET LIKE ? OR EXISTS (SELECT 1 FROM tech_doc c WHERE c.parent_id=d.id AND c.deleted_at IS NULL AND (c.title LIKE ? OR c.orig_name LIKE ? OR c.tags LIKE ?)))";
                $like = '%' . $k . '%'; array_push($p, $like, $like, $like, $like, $like, $like);
            }
            // 大類按鈕：清單內全部大類（含 0 筆）＋各自在目前範圍／關鍵字下的筆數；文件可屬多個大類
            $catSt = $db->prepare("SELECT $EC FROM tech_doc d $J WHERE $w");
            $catSt->execute($p);
            $catN = []; $noneN = 0;
            foreach ($catSt->fetchAll(PDO::FETCH_COLUMN) as $cs) {
                if ($cs === '') { $noneN++; continue; }
                foreach (explode('|', $cs) as $c1) $catN[$c1] = ($catN[$c1] ?? 0) + 1;
            }
            $cats = [];
            $cq = $db->prepare("SELECT name, owner_id FROM tech_doc_cat WHERE owner_id IN (0,?) ORDER BY owner_id, sort_order, name"); $cq->execute([$uid]);
            foreach ($cq->fetchAll(PDO::FETCH_ASSOC) as $cr) $cats[] = ['c'=>$cr['name'], 'n'=>$catN[$cr['name']] ?? 0, 'p'=>(int)$cr['owner_id'] > 0 ? 1 : 0];
            if ($noneN > 0) $cats[] = ['c'=>'__none', 'n'=>$noneN];
            $w2 = $w; $p2 = $p;
            if ($cat === '__none') { $w2 .= " AND $EC=''"; }
            elseif ($cat !== '') { $w2 .= " AND CONCAT('|',$EC,'|') LIKE ?"; $p2[] = '%|' . $cat . '|%'; }
            // 私人文件的標籤不混進共用標籤清單；只有切到「只看我的私人」才列出
            $tagSt = $db->prepare("SELECT $ET FROM tech_doc d $J WHERE $w2" . ($scope === 'private' ? '' : " AND d.visibility='public'"));
            $tagSt->execute($p2);
            $tagCnt = [];
            foreach ($tagSt->fetchAll(PDO::FETCH_COLUMN) as $s) foreach (td_tags_parse(str_replace('|', ' ', $s)) as $t) $tagCnt[$t] = ($tagCnt[$t] ?? 0) + 1;
            // 資料群組裡檔案的標籤也列入標籤清單
            $ctSt = $db->prepare("SELECT c.tags FROM tech_doc c JOIN tech_doc d ON d.id=c.parent_id $J WHERE c.deleted_at IS NULL AND c.tags<>'' AND $w2" . ($scope === 'private' ? '' : " AND d.visibility='public'"));
            $ctSt->execute($p2);
            foreach ($ctSt->fetchAll(PDO::FETCH_COLUMN) as $s) foreach (td_tags_parse(str_replace('|', ' ', $s)) as $t) $tagCnt[$t] = ($tagCnt[$t] ?? 0) + 1;
            arsort($tagCnt);
            if ($tag !== '') { $w2 .= " AND (CONCAT('|',$ET,'|') LIKE ? OR EXISTS (SELECT 1 FROM tech_doc c WHERE c.parent_id=d.id AND c.deleted_at IS NULL AND CONCAT('|',c.tags,'|') LIKE ?))"; array_push($p2, '%|' . $tag . '|%', '%|' . $tag . '|%'); }
            $cnt = $db->prepare("SELECT COUNT(*) FROM tech_doc d $J WHERE $w2"); $cnt->execute($p2);
            $total = (int)$cnt->fetchColumn();
            $off = ($page - 1) * $per;
            $q = $db->prepare("SELECT d.*, mu.category my_cat, mu.tags my_tag, u.user_cname uname FROM tech_doc d LEFT JOIN user u ON u.id=d.uploaded_by $J WHERE $w2 ORDER BY d.uploaded_at DESC, d.id DESC LIMIT $per OFFSET $off");
            $q->execute($p2);
            $vq = $db->prepare("SELECT name FROM tech_doc_cat WHERE owner_id IN (0,?)"); $vq->execute([$uid]); $visCats = $vq->fetchAll(PDO::FETCH_COLUMN);   // 他人的私人大類名稱不外洩
            $rows = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ext = strtolower(pathinfo($r['orig_name'], PATHINFO_EXTENSION));
                $items = []; $isG = (int)$r['is_group'] === 1;
                if ($isG) {
                    $iq = $db->prepare("SELECT c.*, u.user_cname uname FROM tech_doc c LEFT JOIN user u ON u.id=c.uploaded_by WHERE c.parent_id=? AND c.deleted_at IS NULL ORDER BY c.uploaded_at, c.id");
                    $iq->execute([$r['id']]);
                    foreach ($iq->fetchAll(PDO::FETCH_ASSOC) as $c) $items[] = ['id'=>(int)$c['id'], 'title'=>$c['title'], 'tags'=>$c['tags'] === '' ? [] : explode('|', $c['tags']),
                        'visibility'=>$c['visibility'], 'orig_name'=>$c['orig_name'], 'size'=>(int)$c['file_size'], 'ext'=>strtolower(pathinfo($c['orig_name'], PATHINFO_EXTENSION)),
                        'uploader'=>$c['uname'] ?: ('#' . $c['uploaded_by']), 'uploaded_at'=>tdDt($c['uploaded_at']), 'can_edit'=>($isAdmin || (int)$c['uploaded_by'] === $uid) ? 1 : 0, 'mine'=>(int)$c['uploaded_by'] === $uid ? 1 : 0, 'parent_id'=>(int)$r['id']];
                }
                $rows[] = ['is_group'=>$isG ? 1 : 0, 'items'=>$items, 'id'=>(int)$r['id'], 'title'=>$r['title'], 'cats'=>$r['category'] === '' ? [] : array_values(array_filter(explode('|', $r['category']), function($x) use ($visCats, $r, $uid) { return in_array($x, $visCats, true) || (int)$r['uploaded_by'] === $uid; })),
                    'my_cats'=>(string)$r['my_cat'] === '' ? [] : explode('|', $r['my_cat']), 'my_tags'=>(string)$r['my_tag'] === '' ? [] : explode('|', $r['my_tag']),
                    'tags'=>$r['tags'] === '' ? [] : explode('|', $r['tags']), 'visibility'=>$r['visibility'],
                    'orig_name'=>$r['orig_name'], 'size'=>(int)$r['file_size'], 'ext'=>$ext,
                    'uploader'=>$r['uname'] ?: ('#' . $r['uploaded_by']), 'uploaded_at'=>tdDt($r['uploaded_at']),
                    'modified_at'=>tdDt($r['modified_at']), 'can_edit'=>($isAdmin || (int)$r['uploaded_by'] === $uid) ? 1 : 0,
                    'mine'=>(int)$r['uploaded_by'] === $uid ? 1 : 0];
            }
            $acq = $db->prepare("SELECT name, owner_id FROM tech_doc_cat WHERE owner_id IN (0,?) ORDER BY owner_id, sort_order, name"); $acq->execute([$uid]);
            $allCats = array_map(function($r) { return ['n'=>$r['name'], 'p'=>(int)$r['owner_id'] > 0 ? 1 : 0]; }, $acq->fetchAll(PDO::FETCH_ASSOC));
            // 全部可見文件的標籤（供輸入時聯想；不受目前篩選影響）
            $atSt = $db->prepare("SELECT d.tags FROM tech_doc d WHERE d.deleted_at IS NULL AND d.tags<>'' AND d.visibility='public'");
            $atSt->execute();
            $apSt = $db->prepare("SELECT d.tags FROM tech_doc d WHERE d.deleted_at IS NULL AND d.tags<>'' AND d.visibility='private' AND d.uploaded_by=?");
            $apSt->execute([$uid]);
            $allTags = []; $allTagsPub = [];
            foreach ($atSt->fetchAll(PDO::FETCH_COLUMN) as $s1) foreach (explode('|', $s1) as $t1) $allTags[$t1] = ($allTags[$t1] ?? 0) + 1;
            foreach ($allTags as $k3 => $v3) $allTagsPub[$k3] = 1;
            $privTags = [];
            foreach ($apSt->fetchAll(PDO::FETCH_COLUMN) as $s2) foreach (explode('|', $s2) as $t2) if (!isset($allTagsPub[$t2])) $privTags[$t2] = 1;
            arsort($allTags);
            tdOut(['success'=>true, 'rows'=>$rows, 'total'=>$total, 'cats'=>$cats, 'all_cats'=>$allCats, 'tags'=>array_slice($tagCnt, 0, 60, true), 'all_tags'=>array_slice(array_keys($allTags), 0, 300), 'priv_tags'=>array_keys($privTags), 'my_tags'=>td_my_tags($db, $uid), 'open_mode'=>td_pref_get($db, $uid)]);
        }
        if ($act === 'my_set') {
            // 我自己的分類／標籤（疊加在別人的共用文件上，不改動文件本身）
            $did = (int)($_POST['id'] ?? 0);
            $st = $db->prepare("SELECT id FROM tech_doc WHERE id=? AND deleted_at IS NULL AND parent_id IS NULL AND (visibility='public' OR uploaded_by=?)");   // 群組裡的檔案沒有大類，只在最上層文件／資料群組做個人分類
            $st->execute([$did, $uid]);
            if (!$st->fetchColumn()) tdOut(['success'=>false, 'message'=>'找不到這筆文件（請重新整理）']);
            $mc = td_cats_clean($db, $_POST['category'] ?? '', $uid);
            $mt = implode('|', td_tags_parse($_POST['tags'] ?? ''));
            if ($mc === '' && $mt === '') $db->prepare("DELETE FROM tech_doc_user WHERE doc_id=? AND user_id=?")->execute([$did, $uid]);
            else $db->prepare("INSERT INTO tech_doc_user (doc_id,user_id,category,tags) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE category=VALUES(category), tags=VALUES(tags)")->execute([$did, $uid, $mc, $mt]);
            tdOut(['success'=>true]);
        }
        if ($act === 'pref_set') {
            td_pref_set($db, $uid, (string)($_POST['mode'] ?? ''));
            tdOut(['success'=>true]);
        }
        if ($act === 'cat_add') {
            $n = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 60);
            if ($n === '' || preg_match('/[|,，、]/u', $n)) tdOut(['success'=>false, 'message'=>'大類名稱不可空白，且不可含 | , ， 、']);
            $owner = ($_POST['visibility'] ?? 'public') === 'private' ? $uid : 0;
            $dup = $db->prepare("SELECT COUNT(*) FROM tech_doc_cat WHERE name=? AND owner_id IN (0,?)"); $dup->execute([$n, $uid]);
            if ($dup->fetchColumn()) tdOut(['success'=>false, 'message'=>'已有同名的大類（共用或你的私人大類）']);
            $db->prepare("INSERT INTO tech_doc_cat (name, sort_order, owner_id) SELECT ?, COALESCE(MAX(sort_order),0)+1, ? FROM tech_doc_cat")->execute([$n, $owner]);
            tdOut(['success'=>true]);
        }
        if ($act === 'cat_publish') {
            // 私人大類 → 共用大類（單向：共用不可改回私人）；只有建立者本人
            $nm = trim((string)($_POST['name'] ?? ''));
            $ex = $db->prepare("SELECT COUNT(*) FROM tech_doc_cat WHERE name=? AND owner_id=?"); $ex->execute([$nm, $uid]);
            if (!$ex->fetchColumn()) tdOut(['success'=>false, 'message'=>'找不到這個私人大類（請重新整理）']);
            $dup = $db->prepare("SELECT COUNT(*) FROM tech_doc_cat WHERE name=? AND owner_id=0"); $dup->execute([$nm]);
            if ($dup->fetchColumn()) tdOut(['success'=>false, 'message'=>'已有同名的共用大類，請先把這個私人大類改名再轉為共用']);
            $db->prepare("UPDATE tech_doc_cat SET owner_id=0 WHERE name=? AND owner_id=?")->execute([$nm, $uid]);
            tdOut(['success'=>true]);
        }
        if ($act === 'cat_rename' || $act === 'cat_delete') {
            $old = trim((string)($_POST['name'] ?? ''));
            $priv = ($_POST['scope'] ?? 'public') === 'private';
            // 改名：共用大類人人可以；私人大類只有建立者本人。刪除：共用大類只有管理員（會影響所有人）；私人大類建立者本人
            if (!$priv && $act === 'cat_delete' && !$isAdmin) tdOut(['success'=>false, 'message'=>'共用大類只有管理員可以刪除']);
            $owner = $priv ? $uid : 0;
            $ex = $db->prepare("SELECT COUNT(*) FROM tech_doc_cat WHERE name=? AND owner_id=?"); $ex->execute([$old, $owner]);
            if (!$ex->fetchColumn()) tdOut(['success'=>false, 'message'=>'找不到這個大類（請重新整理）']);
            $dsql = "SELECT id, category FROM tech_doc WHERE deleted_at IS NULL AND CONCAT('|',category,'|') LIKE ?" . ($priv ? " AND uploaded_by=" . (int)$uid : '');
            $docs = $db->prepare($dsql);
            $docs->execute(['%|' . $old . '|%']);
            // 各人「我的分類」裡用到這個大類的也要一起更新（共用大類＝所有人的；私人大類＝只有本人的）
            $mySql = "SELECT doc_id, user_id, category FROM tech_doc_user WHERE CONCAT('|',category,'|') LIKE ?" . ($priv ? " AND user_id=" . (int)$uid : '');
            $myq = $db->prepare($mySql);
            $myq->execute(['%|' . $old . '|%']);
            $myRows = $myq->fetchAll(PDO::FETCH_ASSOC);
            $new = '';
            if ($act === 'cat_rename') {
                $new = mb_substr(trim((string)($_POST['new_name'] ?? '')), 0, 60);
                if ($new === '' || preg_match('/[|,，、]/u', $new)) tdOut(['success'=>false, 'message'=>'新名稱不可空白，且不可含 | , ， 、']);
                $dup = $db->prepare("SELECT COUNT(*) FROM tech_doc_cat WHERE name=? AND owner_id IN (0,?)"); $dup->execute([$new, $uid]);
                if ($dup->fetchColumn() && $new !== $old) tdOut(['success'=>false, 'message'=>'已有同名的大類']);
            }
            $db->beginTransaction();
            try {
                $up = $db->prepare("UPDATE tech_doc SET category=? WHERE id=?");
                foreach ($docs->fetchAll(PDO::FETCH_ASSOC) as $d) {
                    $parts = array_values(array_filter(explode('|', $d['category']), function($x) use ($old) { return $x !== $old; }));
                    if ($act === 'cat_rename' && !in_array($new, $parts, true)) $parts[] = $new;
                    $up->execute([implode('|', $parts), $d['id']]);
                }
                $upMy = $db->prepare("UPDATE tech_doc_user SET category=? WHERE doc_id=? AND user_id=?");
                foreach ($myRows as $m) {
                    $parts = array_values(array_filter(explode('|', $m['category']), function($x) use ($old) { return $x !== $old; }));
                    if ($act === 'cat_rename' && !in_array($new, $parts, true)) $parts[] = $new;
                    $upMy->execute([implode('|', $parts), $m['doc_id'], $m['user_id']]);
                }
                if ($act === 'cat_rename') $db->prepare("UPDATE tech_doc_cat SET name=? WHERE name=? AND owner_id=?")->execute([$new, $old, $owner]);
                else $db->prepare("DELETE FROM tech_doc_cat WHERE name=? AND owner_id=?")->execute([$old, $owner]);
                $db->commit();
            } catch (Throwable $e) { $db->rollBack(); throw $e; }
            tdOut(['success'=>true]);
        }
        if ($act === 'cat_candidates' || $act === 'cat_assign') {
            // 把文件「加入」某個大類（不是搬移，文件可同時屬於多個大類）：自己的文件改文件本身的大類，別人的文件只寫進「我的分類」
            $catName = trim((string)($_POST['cat'] ?? ''));
            $cv = $db->prepare("SELECT COUNT(*) FROM tech_doc_cat WHERE name=? AND owner_id IN (0,?)"); $cv->execute([$catName, $uid]);
            if ($catName === '' || !$cv->fetchColumn()) tdOut(['success'=>false, 'message'=>'找不到這個大類（請重新整理）']);
            $J = " LEFT JOIN tech_doc_user mu ON mu.doc_id=d.id AND mu.user_id=" . (int)$uid;
            $EC = "CONCAT_WS('|',NULLIF(d.category,''),NULLIF(mu.category,''))";
            if ($act === 'cat_candidates') {
                $w = "d.deleted_at IS NULL AND d.parent_id IS NULL AND (d.visibility='public' OR d.uploaded_by=?) AND CONCAT('|',$EC,'|') NOT LIKE ?";
                $p = [$uid, '%|' . $catName . '|%'];
                foreach (preg_split('/\s+/u', trim((string)($_POST['kw'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) as $k) {
                    $w .= " AND (d.title LIKE ? OR d.orig_name LIKE ? OR d.tags LIKE ?)";
                    $like = '%' . $k . '%'; array_push($p, $like, $like, $like);
                }
                $q = $db->prepare("SELECT d.id, d.title, d.tags, d.orig_name, d.is_group, d.visibility, d.category, mu.category my_cat FROM tech_doc d $J WHERE $w ORDER BY d.uploaded_at DESC, d.id DESC LIMIT 51");
                $q->execute($p);
                $all = $q->fetchAll(PDO::FETCH_ASSOC);
                $rows = [];
                $vq = $db->prepare("SELECT name FROM tech_doc_cat WHERE owner_id IN (0,?)"); $vq->execute([$uid]); $visCats = $vq->fetchAll(PDO::FETCH_COLUMN);
                foreach (array_slice($all, 0, 50) as $r) {
                    $ec = array_filter(array_merge($r['category'] === '' ? [] : explode('|', $r['category']), (string)$r['my_cat'] === '' ? [] : explode('|', $r['my_cat'])), function($x) use ($visCats) { return in_array($x, $visCats, true); });
                    $rows[] = ['id'=>(int)$r['id'], 'title'=>$r['title'], 'tags'=>$r['tags'] === '' ? [] : explode('|', $r['tags']),
                        'ext'=>(int)$r['is_group'] === 1 ? 'DIR' : strtolower(pathinfo($r['orig_name'], PATHINFO_EXTENSION)), 'cats'=>array_values(array_unique($ec)), 'private'=>$r['visibility'] === 'private' ? 1 : 0];
                }
                tdOut(['success'=>true, 'rows'=>$rows, 'more'=>count($all) > 50]);
            }
            $ids = json_decode((string)($_POST['ids'] ?? '[]'), true);
            if (!is_array($ids) || !$ids) tdOut(['success'=>false, 'message'=>'請先勾選文件']);
            $ids = array_slice(array_values(array_unique(array_map('intval', $ids))), 0, 200);
            $db->beginTransaction();
            try {
                $n = 0;
                $sel = $db->prepare("SELECT d.id, d.category, d.uploaded_by, mu.category my_cat FROM tech_doc d $J WHERE d.id=? AND d.deleted_at IS NULL AND d.parent_id IS NULL AND (d.visibility='public' OR d.uploaded_by=?)");
                $upOwn = $db->prepare("UPDATE tech_doc SET category=?, modified_at=NOW() WHERE id=?");
                $upMy = $db->prepare("INSERT INTO tech_doc_user (doc_id,user_id,category,tags) VALUES (?,?,?, '') ON DUPLICATE KEY UPDATE category=VALUES(category)");
                foreach ($ids as $id) {
                    $sel->execute([$id, $uid]);
                    $r = $sel->fetch(PDO::FETCH_ASSOC);
                    if (!$r) continue;
                    if ((int)$r['uploaded_by'] === $uid) {
                        $parts = $r['category'] === '' ? [] : explode('|', $r['category']);
                        if (!in_array($catName, $parts, true)) { $parts[] = $catName; $upOwn->execute([implode('|', $parts), $id]); $n++; }
                    } else {
                        $parts = (string)$r['my_cat'] === '' ? [] : explode('|', $r['my_cat']);
                        if (!in_array($catName, $parts, true)) { $parts[] = $catName; $upMy->execute([$id, $uid, implode('|', $parts)]); $n++; }
                    }
                }
                $db->commit();
            } catch (Throwable $e) { $db->rollBack(); throw $e; }
            tdOut(['success'=>true, 'added'=>$n]);
        }
        if ($act === 'group_create') {
            // 資料群組（資料夾）：只有群組本身有大類；群組內的檔案各自可設標籤
            $title = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 200);
            if ($title === '') tdOut(['success'=>false, 'message'=>'資料群組名稱不可空白']);
            $vis = ($_POST['visibility'] ?? 'public') === 'private' ? 'private' : 'public';
            $db->prepare("INSERT INTO tech_doc (title,category,tags,visibility,orig_name,stored_name,file_size,uploaded_by,uploaded_at,is_group) VALUES (?,?,?,?,'','',0,?,NOW(),1)")
               ->execute([$title, td_cats_clean($db, $_POST['category'] ?? '', $uid), implode('|', td_tags_parse($_POST['tags'] ?? '')), $vis, $uid]);
            tdOut(['success'=>true, 'id'=>(int)$db->lastInsertId()]);
        }
        if ($act === 'upload') {
            $title = trim((string)($_POST['title'] ?? ''));
            $cat = td_cats_clean($db, $_POST['category'] ?? '', $uid);
            $vis = ($_POST['visibility'] ?? 'public') === 'private' ? 'private' : 'public';
            $tags = td_tags_parse($_POST['tags'] ?? '');
            $parent = null;
            if ((int)($_POST['group_id'] ?? 0) > 0) {
                // 上傳到資料群組：只能傳進自己的群組；可見度跟著群組，檔案本身沒有大類
                $gq = $db->prepare("SELECT id, visibility, uploaded_by FROM tech_doc WHERE id=? AND is_group=1 AND deleted_at IS NULL");
                $gq->execute([(int)$_POST['group_id']]);
                $grp = $gq->fetch(PDO::FETCH_ASSOC);
                if (!$grp || (int)$grp['uploaded_by'] !== $uid) tdOut(['success'=>false, 'message'=>'找不到這個資料群組，或不是你建立的']);
                $parent = (int)$grp['id']; $vis = $grp['visibility']; $cat = '';
            }
            $f = $_FILES['file'] ?? null;
            if (!$f || $f['error'] !== UPLOAD_ERR_OK) tdOut(['success'=>false, 'message'=>'請選擇要上傳的檔案（單檔上限依伺服器設定）']);
            if ($f['size'] > 100 * 1024 * 1024) tdOut(['success'=>false, 'message'=>'檔案超過 100MB']);
            $orig = preg_replace('/[\\\\\/:\*\?"<>\|\x00-\x1f]/u', '_', basename((string)$f['name']));
            $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
            if ($ext === '' || td_ext_blocked($ext)) tdOut(['success'=>false, 'message'=>'此檔案類型不允許上傳（' . ($ext ?: '無副檔名') . '）']);
            if ($title === '') $title = pathinfo($orig, PATHINFO_FILENAME);
            $title = mb_substr($title, 0, 200);
            $stored = bin2hex(random_bytes(10)) . '.' . $ext;
            $dir = td_dir($db);
            if (!move_uploaded_file($f['tmp_name'], $dir . $stored)) tdOut(['success'=>false, 'message'=>'檔案存放失敗，請確認 NAS 資料夾可寫入']);
            try {
                $db->prepare("INSERT INTO tech_doc (title,category,tags,visibility,orig_name,stored_name,file_size,uploaded_by,uploaded_at,parent_id) VALUES (?,?,?,?,?,?,?,?,NOW(),?)")
                   ->execute([$title, $cat, implode('|', $tags), $vis, $orig, $stored, (int)$f['size'], $uid, $parent]);
            } catch (Throwable $e) { @unlink($dir . $stored); throw $e; }
            tdOut(['success'=>true]);
        }
        if ($act === 'update' || $act === 'delete') {
            $st = $db->prepare("SELECT * FROM tech_doc WHERE id=? AND deleted_at IS NULL");
            $st->execute([(int)($_POST['id'] ?? 0)]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) tdOut(['success'=>false, 'message'=>'找不到這筆文件（可能已被刪除，請重新整理）']);
            if (!$isAdmin && (int)$r['uploaded_by'] !== $uid) tdOut(['success'=>false, 'message'=>'只有上傳者本人可以修改或刪除']);
            if ($r['visibility'] === 'private' && (int)$r['uploaded_by'] !== $uid) tdOut(['success'=>false, 'message'=>'私人文件只有上傳者本人可以操作']);
            if ($act === 'delete') {
                if ((int)$r['is_group'] === 1) {
                    // 刪資料群組＝連同裡面的檔案一起刪
                    $cq = $db->prepare("SELECT id, stored_name FROM tech_doc WHERE parent_id=? AND deleted_at IS NULL");
                    $cq->execute([$r['id']]);
                    foreach ($cq->fetchAll(PDO::FETCH_ASSOC) as $c) {
                        $db->prepare("UPDATE tech_doc SET deleted_at=NOW() WHERE id=?")->execute([$c['id']]);
                        @unlink(td_dir($db) . $c['stored_name']);
                    }
                }
                $db->prepare("UPDATE tech_doc SET deleted_at=NOW() WHERE id=?")->execute([$r['id']]);
                if ($r['stored_name'] !== '') @unlink(td_dir($db) . $r['stored_name']);
                tdOut(['success'=>true]);
            }
            $title = trim((string)($_POST['title'] ?? ''));
            if ($title === '') tdOut(['success'=>false, 'message'=>'名稱不可空白']);
            if ($r['parent_id'] !== null) {
                // 群組裡的檔案：只能改名稱與標籤；大類與可見度跟著群組
                $db->prepare("UPDATE tech_doc SET title=?, tags=?, modified_at=NOW() WHERE id=?")
                   ->execute([mb_substr($title, 0, 200), implode('|', td_tags_parse($_POST['tags'] ?? '')), $r['id']]);
                tdOut(['success'=>true]);
            }
            $vis = ($_POST['visibility'] ?? 'public') === 'private' ? 'private' : 'public';
            $db->prepare("UPDATE tech_doc SET title=?, category=?, tags=?, visibility=?, modified_at=NOW() WHERE id=?")
               ->execute([mb_substr($title, 0, 200), td_cats_clean($db, $_POST['category'] ?? '', $uid), implode('|', td_tags_parse($_POST['tags'] ?? '')), $vis, $r['id']]);
            if ((int)$r['is_group'] === 1) $db->prepare("UPDATE tech_doc SET visibility=? WHERE parent_id=?")->execute([$vis, $r['id']]);   // 群組可見度套用到裡面所有檔案
            tdOut(['success'=>true]);
        }
        tdOut(['success'=>false, 'message'=>'未知的操作']);
    } catch (Throwable $e) {
        error_log('Tech_Docs: ' . $e->getMessage());
        tdOut(['success'=>false, 'message'=>'處理失敗：' . $e->getMessage()]);
    }
}

tdOut(['success'=>false, 'message'=>'未知的操作']);
