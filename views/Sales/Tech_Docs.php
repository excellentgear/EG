<?php
/**
 * 技術文件（2026-12-23）— 入口：訂單追蹤工具列「技術文件」按鈕（另開新分頁）
 * 設計上傳各式文件（PDF/JPG/TIF/WORD/EXCEL…），#標籤可多組、大類分類、共用／私人兩種可見度。
 * 預設公開；私人＝只有上傳者本人看得到；上傳者可隨時改可見度／標題／分類／標籤、刪除。
 * 權限與唯一實作見 src/common/tech_doc_lib.php。本頁不動訂單追蹤任何既有功能。
 */
ini_set('session.gc_maxlifetime', 43200);
session_set_cookie_params(43200);
session_start();
if (!isset($_SESSION['userName'])) {
    $_SESSION['lastpage'] = "../../views/Sales/Tech_Docs.php";
    header("Location:../../index.php");
    exit;
}
include_once '../../src/common/_config.php';
include_once '../../src/common/DBConnection.php';
require_once '../../src/common/tech_doc_lib.php';
if (!function_exists('eg_fmt_date')) { @include_once '../../src/common/date_fmt_lib.php'; }

$db  = (new DBConnection())->getPDO();
$uid = (int)($_SESSION['id'] ?? 0);
$feat = rf_load_user_features_all($db, $uid);
$isAdmin = td_is_admin($feat);
$canUse  = td_can_use($db, $uid, $feat);
$embed = !empty($_GET['embed']);   // 訂單追蹤跳窗內嵌：不載入側欄／頂列
if (empty($_SESSION['td_csrf'])) $_SESSION['td_csrf'] = bin2hex(random_bytes(16));

function tdOut($a) { header('Content-Type: application/json; charset=utf-8'); echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; }
function tdDt($s) { return $s ? str_replace('-', '.', substr($s, 0, 10)) . ' ' . substr($s, 11, 5) : ''; }

/* ── 下載／預覽（GET）──────────────────────────────────────────── */
if (($_GET['action'] ?? '') === 'file') {
    if (!$canUse) { http_response_code(403); exit('無權限'); }
    td_ensure($db);
    $st = $db->prepare("SELECT * FROM tech_doc WHERE id=? AND deleted_at IS NULL");
    $st->execute([(int)($_GET['id'] ?? 0)]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r || ($r['visibility'] === 'private' && (int)$r['uploaded_by'] !== $uid)) { http_response_code(404); exit('找不到檔案'); }
    $path = td_dir($db) . $r['stored_name'];
    if (!is_file($path)) { http_response_code(404); exit('檔案不存在'); }
    $ext = strtolower(pathinfo($r['orig_name'], PATHINFO_EXTENSION));
    $mime = ['pdf'=>'application/pdf','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif'][$ext] ?? 'application/octet-stream';
    if (!in_array($ext, ['pdf','jpg','jpeg','png','gif'], true)) $_GET['dl'] = 1;   // 只有 PDF／圖片可直接預覽，其餘一律下載
    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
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
            $per = in_array((int)($_POST['per'] ?? 5), [5,10,20,50], true) ? (int)$_POST['per'] : 5;
            // 個人自訂疊加：每個人看到的分類／標籤 = 上傳者設定 ＋ 自己另外加的（tech_doc_user）
            $J = " LEFT JOIN tech_doc_user mu ON mu.doc_id=d.id AND mu.user_id=" . (int)$uid;
            $EC = "CONCAT_WS('|',NULLIF(d.category,''),NULLIF(mu.category,''))";
            $ET = "CONCAT_WS('|',NULLIF(d.tags,''),NULLIF(mu.tags,''))";
            $base = "d.deleted_at IS NULL AND (d.visibility='public' OR d.uploaded_by=?)";
            $bp = [$uid];
            if ($scope === 'mine') { $base .= " AND d.uploaded_by=?"; $bp[] = $uid; }
            if ($scope === 'private') { $base .= " AND d.visibility='private' AND d.uploaded_by=?"; $bp[] = $uid; }
            // 大類按鈕與標籤清單依「目前範圍＋關鍵字」統計（不受自己的篩選影響才有意義，故只套範圍）
            $w = $base; $p = $bp;
            foreach (preg_split('/\s+/u', $kw, -1, PREG_SPLIT_NO_EMPTY) as $k) {
                $w .= " AND (d.title LIKE ? OR d.orig_name LIKE ? OR $ET LIKE ?)";
                $like = '%' . $k . '%'; array_push($p, $like, $like, $like);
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
            arsort($tagCnt);
            if ($tag !== '') { $w2 .= " AND CONCAT('|',$ET,'|') LIKE ?"; $p2[] = '%|' . $tag . '|%'; }
            $cnt = $db->prepare("SELECT COUNT(*) FROM tech_doc d $J WHERE $w2"); $cnt->execute($p2);
            $total = (int)$cnt->fetchColumn();
            $off = ($page - 1) * $per;
            $q = $db->prepare("SELECT d.*, mu.category my_cat, mu.tags my_tag, u.user_cname uname FROM tech_doc d LEFT JOIN user u ON u.id=d.uploaded_by $J WHERE $w2 ORDER BY d.uploaded_at DESC, d.id DESC LIMIT $per OFFSET $off");
            $q->execute($p2);
            $vq = $db->prepare("SELECT name FROM tech_doc_cat WHERE owner_id IN (0,?)"); $vq->execute([$uid]); $visCats = $vq->fetchAll(PDO::FETCH_COLUMN);   // 他人的私人大類名稱不外洩
            $rows = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ext = strtolower(pathinfo($r['orig_name'], PATHINFO_EXTENSION));
                $rows[] = ['id'=>(int)$r['id'], 'title'=>$r['title'], 'cats'=>$r['category'] === '' ? [] : array_values(array_filter(explode('|', $r['category']), function($x) use ($visCats, $r, $uid) { return in_array($x, $visCats, true) || (int)$r['uploaded_by'] === $uid; })),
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
            $st = $db->prepare("SELECT id FROM tech_doc WHERE id=? AND deleted_at IS NULL AND (visibility='public' OR uploaded_by=?)");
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
            if ($n === '' || strpbrk($n, '|,，、') !== false) tdOut(['success'=>false, 'message'=>'大類名稱不可空白，且不可含 | , ， 、']);
            $owner = ($_POST['visibility'] ?? 'public') === 'private' ? $uid : 0;
            $dup = $db->prepare("SELECT COUNT(*) FROM tech_doc_cat WHERE name=? AND owner_id IN (0,?)"); $dup->execute([$n, $uid]);
            if ($dup->fetchColumn()) tdOut(['success'=>false, 'message'=>'已有同名的大類（共用或你的私人大類）']);
            $db->prepare("INSERT INTO tech_doc_cat (name, sort_order, owner_id) SELECT ?, COALESCE(MAX(sort_order),0)+1, ? FROM tech_doc_cat")->execute([$n, $owner]);
            tdOut(['success'=>true]);
        }
        if ($act === 'cat_rename' || $act === 'cat_delete') {
            $old = trim((string)($_POST['name'] ?? ''));
            $priv = ($_POST['scope'] ?? 'public') === 'private';
            // 共用大類：只有管理員可改名／刪除；私人大類：只有建立者本人
            if (!$priv && !$isAdmin) tdOut(['success'=>false, 'message'=>'共用大類只有管理員可以改名或刪除']);
            $owner = $priv ? $uid : 0;
            $ex = $db->prepare("SELECT COUNT(*) FROM tech_doc_cat WHERE name=? AND owner_id=?"); $ex->execute([$old, $owner]);
            if (!$ex->fetchColumn()) tdOut(['success'=>false, 'message'=>'找不到這個大類（請重新整理）']);
            $dsql = "SELECT id, category FROM tech_doc WHERE deleted_at IS NULL AND CONCAT('|',category,'|') LIKE ?" . ($priv ? " AND uploaded_by=" . (int)$uid : '');
            $docs = $db->prepare($dsql);
            $docs->execute(['%|' . $old . '|%']);
            $new = '';
            if ($act === 'cat_rename') {
                $new = mb_substr(trim((string)($_POST['new_name'] ?? '')), 0, 60);
                if ($new === '' || strpbrk($new, '|,，、') !== false) tdOut(['success'=>false, 'message'=>'新名稱不可空白，且不可含 | , ， 、']);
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
                if ($act === 'cat_rename') $db->prepare("UPDATE tech_doc_cat SET name=? WHERE name=? AND owner_id=?")->execute([$new, $old, $owner]);
                else $db->prepare("DELETE FROM tech_doc_cat WHERE name=? AND owner_id=?")->execute([$old, $owner]);
                $db->commit();
            } catch (Throwable $e) { $db->rollBack(); throw $e; }
            tdOut(['success'=>true]);
        }
        if ($act === 'upload') {
            $title = trim((string)($_POST['title'] ?? ''));
            $cat = td_cats_clean($db, $_POST['category'] ?? '', $uid);
            $vis = ($_POST['visibility'] ?? 'public') === 'private' ? 'private' : 'public';
            $tags = td_tags_parse($_POST['tags'] ?? '');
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
                $db->prepare("INSERT INTO tech_doc (title,category,tags,visibility,orig_name,stored_name,file_size,uploaded_by,uploaded_at) VALUES (?,?,?,?,?,?,?,?,NOW())")
                   ->execute([$title, $cat, implode('|', $tags), $vis, $orig, $stored, (int)$f['size'], $uid]);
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
                $db->prepare("UPDATE tech_doc SET deleted_at=NOW() WHERE id=?")->execute([$r['id']]);
                @unlink(td_dir($db) . $r['stored_name']);
                tdOut(['success'=>true]);
            }
            $title = trim((string)($_POST['title'] ?? ''));
            if ($title === '') tdOut(['success'=>false, 'message'=>'名稱不可空白']);
            $vis = ($_POST['visibility'] ?? 'public') === 'private' ? 'private' : 'public';
            $db->prepare("UPDATE tech_doc SET title=?, category=?, tags=?, visibility=?, modified_at=NOW() WHERE id=?")
               ->execute([mb_substr($title, 0, 200), td_cats_clean($db, $_POST['category'] ?? '', $uid), implode('|', td_tags_parse($_POST['tags'] ?? '')), $vis, $r['id']]);
            tdOut(['success'=>true]);
        }
        tdOut(['success'=>false, 'message'=>'未知的操作']);
    } catch (Throwable $e) {
        error_log('Tech_Docs: ' . $e->getMessage());
        tdOut(['success'=>false, 'message'=>'處理失敗：' . $e->getMessage()]);
    }
}
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>技術文件</title>
<link href="../../resource/css/bootstrap.css" rel="stylesheet">
<link href="../../resource/css/font-awesome.css" rel="stylesheet">
<link href="../../resource/css/nprogress.css" rel="stylesheet">
<link href="../../resource/css/custom.css" rel="stylesheet">
<style>
#sidebar-menu { visibility: hidden; }
:root{ --ink:#4A3524; --sand:#F7E0BD; --amber:#F0A24B; --amber-d:#C77C1A; --coral:#DD5138; --line:#E4D3BC; --muted:#a08a6f; }
body { background:#F6F1EA; }
.right_col .page-title { margin:8px 0 4px; overflow:hidden; clear:both; }
.right_col h3 { color:var(--ink); }
.warm-panel { background:#fff; border:1px solid var(--line); border-radius:6px; padding:12px 14px; margin-bottom:10px; color:var(--ink); }
.td-bar { display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-bottom:8px; }
.td-bar input[type=text] { width:340px; max-width:100%; }
.td-btn { background:var(--amber); color:#fff; border:0; border-radius:4px; padding:6px 14px; cursor:pointer; }
.td-btn:hover { background:var(--amber-d); }
.td-btn.ghost { background:#fff; color:var(--ink); border:1px solid var(--line); }
.td-btn.danger { background:var(--coral); }
.td-chips { display:flex; flex-wrap:wrap; gap:4px 6px; margin:3px 0; align-items:center; }
.td-chip { border:1px solid var(--line); background:#fff; color:var(--ink); border-radius:12px; padding:0 9px; cursor:pointer; font-size:12px; line-height:20px; }
.td-chip.on { background:var(--amber); color:#fff; border-color:var(--amber); }
.td-chip.tag { background:var(--sand); border-color:#EBCB98; }
.td-chip.tag.on { background:var(--amber-d); color:#fff; }
.td-lbl { color:var(--muted); font-size:12px; margin-right:2px; }
table.td-tbl { width:100%; background:#fff; border-collapse:separate; border-spacing:0; table-layout:fixed; border:1px solid var(--line); border-radius:8px; overflow:hidden; box-shadow:0 1px 4px rgba(74,53,36,.08); }
.td-tbl th { background:var(--sand); color:var(--ink); padding:5px 8px; text-align:left; font-weight:600; font-size:12px; letter-spacing:.5px; border-bottom:2px solid #EBCB98; }
.td-tbl td { padding:4px 8px; border-bottom:1px solid #F0E6D6; color:var(--ink); vertical-align:middle; word-break:break-all; line-height:17px; font-size:12px; }
.td-tbl tbody tr:nth-child(even) td { background:#FCF8F1; }
.td-tbl tbody tr:hover td { background:#FDEFD6; }
.td-tbl tbody tr:last-child td { border-bottom:0; }
.td-tbl td span, .td-tbl td a { line-height:17px; }
.td-ico { display:inline-block; min-width:34px; height:22px; line-height:22px; padding:0 5px; text-align:center; border-radius:5px; background:#a08a6f; color:#fff; margin-right:8px; float:left; font-size:10px; font-weight:700; letter-spacing:.5px; text-decoration:none !important; cursor:pointer; margin-top:1px; }
.td-ico:hover { filter:brightness(1.1); color:#fff; }
.td-ico.pdf { background:#DD5138; } .td-ico.doc { background:#C77C1A; } .td-ico.xls { background:#8a6b2e; } .td-ico.img { background:#F0A24B; }
#tdBody tr.td-row { cursor:pointer; }
.td-ttl { overflow:hidden; }
.td-ttl b { font-size:13px; }
.td-act a { display:inline-block; padding:0 8px; border:1px solid var(--line); border-radius:10px; background:#fff; color:var(--ink); font-size:11px; margin:1px 2px 1px 0; text-decoration:none; }
.td-act a:hover { background:var(--amber); color:#fff; border-color:var(--amber); }
.td-act a.dng { color:var(--coral); } .td-act a.dng:hover { background:var(--coral); color:#fff; border-color:var(--coral); }
.td-pv { display:inline-block; width:14px; height:14px; line-height:12px; border:1px solid currentColor; border-radius:50%; font-size:9px; font-style:normal; text-align:center; margin:0 2px; vertical-align:middle; }
.td-tg.my, .td-my-c { border-bottom:1px dashed currentColor; }
.td-tg { color:#1565C0; cursor:pointer; font-size:11px; margin-right:8px; white-space:nowrap; background:none; border:0; padding:0; }
.td-tg:hover { text-decoration:underline; }
.td-tg.on { background:#1565C0; color:#fff !important; border-radius:11px; padding:0 8px; line-height:19px; display:inline-block; text-decoration:none; }
.td-tg.on span { color:#fff !important; }
.no-vis .c-vis { display:none; }
.vis { display:inline-block; font-size:11px; line-height:16px; padding:0 7px; border-radius:9px; }
.vis.public { background:var(--sand); color:var(--ink); }
.vis.private { background:var(--coral); color:#fff; }
.td-mask { display:none; position:fixed; inset:0; background:rgba(74,53,36,.45); z-index:10050; }
.td-box { background:#fff; width:760px; max-width:96%; margin:2vh auto 0; border-radius:8px; padding:12px 18px; }
.td-fr .td-nm { height:auto; min-height:32px; }
.td-vbtn, .td-cbtn { flex:0 0 auto; height:24px; padding:0 9px; font-size:11px; border:1px solid var(--line); border-radius:12px; background:#fff; color:var(--ink); cursor:pointer; line-height:22px; }
.td-vbtn.pv { background:var(--coral); border-color:var(--coral); color:#fff; }
.td-cbtn.has { border-color:var(--amber); color:var(--amber-d); font-weight:600; }
.td-fcat { display:none; flex-wrap:wrap; gap:4px 6px; padding:3px 0 5px 28px; }
#tdNames { max-height:296px; overflow-y:auto; }   /* 約 8 筆，超過才出現捲軸 */
.td-box h4 { margin:0 0 10px; color:var(--ink); }
.td-box label { display:block; font-size:12px; color:var(--muted); margin:6px 0 2px; }
.td-pager { display:flex; justify-content:flex-end; gap:8px; align-items:center; margin:8px 0; }
.right_col { padding-left:16px; padding-right:16px; }
.right_col h3 small { display:block; margin-top:2px; }
.td-bar input[type=text] { flex:1 1 220px; }
@media (max-width: 900px) {
  .td-tbl th:nth-child(2), .td-tbl td:nth-child(2) { display:none; }
}
@media (max-width: 640px) {
  table.td-tbl, .td-tbl tbody, .td-tbl tr, .td-tbl td { display:block; width:100% !important; }
  .td-tbl thead { display:none; }
  .td-tbl tr { border-bottom:6px solid #F6F1EA; padding:4px 0; }
  .td-tbl td { border:0; padding:3px 10px; }
  .td-tbl td:nth-child(2) { display:block; }
  .td-tbl td:before { content:attr(data-l); display:inline-block; min-width:80px; color:var(--muted); font-size:12px; }
  .td-tbl td:first-child:before { display:none; }
  .td-bar select, .td-bar .td-btn { flex:1 1 100%; width:100% !important; }
  .td-pager { flex-wrap:wrap; justify-content:center; }
  .td-box { margin-top:2vh; }
}
.td-nm { display:flex; gap:6px; align-items:center; margin-top:4px; height:32px; }
.td-nm span { flex:0 0 auto; width:22px; color:var(--muted); font-size:12px; }
.td-nm input { flex:1; min-width:0; }
.td-nm input.td-nm-tag { flex:0 0 38%; }
.td-err { color:var(--coral); font-size:12px; margin-top:4px; min-height:16px; }
<?php if ($embed): ?>html,body{overflow-x:hidden !important;max-width:100%;} .container.body{width:100% !important;max-width:100% !important;padding:0 !important;margin:0 !important;} .main_container{width:100% !important;} .right_col{margin-left:0 !important;width:100% !important;max-width:100% !important;box-sizing:border-box;padding-top:6px !important;min-height:0 !important;overflow-x:hidden;} .td-tbl{max-width:100%;} body{background:#F6F1EA;}<?php endif; ?>
</style>
</head>
<body class="<?= $embed ? '' : 'nav-sm' ?>">
<div class="container body"><div class="main_container">
<?php if (!$embed) include '../partPage/sideAndTopBarMenu.html'; ?>
<div class="right_col" role="main">
<?php if (!$embed): ?>
  <div class="page-title"><h3>技術文件
    <small><?= $isAdmin ? '管理員' : '設計' ?>｜共用文件全體有權限者可見，私人文件只有上傳者本人可見</small></h3></div>
  <div class="clearfix"></div>
<?php endif; ?>
<?php if (!$canUse): ?>
  <div class="warm-panel">您沒有使用技術文件的權限（預設僅管理員與設計部門），請洽管理員於訂單追蹤「角色設定」開通。</div>
<?php else: ?>
  <div class="td-bar">
    <input type="text" id="tdKw" class="form-control input-sm" placeholder="即時篩選：文件名稱 / #標籤（空白分隔多個關鍵字）" autocomplete="off">
    <select id="tdScope" class="form-control input-sm" style="width:auto">
      <option value="all">全部（共用＋我的私人）</option><option value="mine">只看我上傳的</option><option value="private">只看我的私人</option>
    </select>
    <button class="td-btn" id="tdAdd"><i class="fa fa-upload"></i> 上傳文件</button>
    <button class="td-btn ghost" id="tdCatMgr"><i class="fa fa-th-list"></i> 管理大類</button>
  </div>
  <div class="td-chips" id="tdCats"></div>
  <div class="td-chips" id="tdTags"></div>
  <table class="td-tbl">
    <thead><tr><th style="width:40%">名稱</th><th style="width:15%">大類</th><th class="c-vis" style="width:8%">可見度</th><th style="width:20%">上傳者／時間</th><th style="width:17%">操作</th></tr></thead>
    <tbody id="tdBody"><tr><td colspan="5">載入中…</td></tr></tbody>
  </table>
  <div class="td-pager"><span id="tdOpenMode" style="margin-right:auto;display:flex;align-items:center;gap:6px"><span class="td-lbl">開啟方式：</span><span class="td-chip" data-m="window">新視窗</span><span class="td-chip" data-m="modal">跳窗</span></span><span id="tdInfo" style="color:var(--muted)"></span>
    <select id="tdPer" class="form-control input-sm" style="width:auto"><option selected>5</option><option>10</option><option>20</option><option>50</option></select>
    <button class="td-btn ghost" id="tdPrev">上一頁</button><button class="td-btn ghost" id="tdNext">下一頁</button></div>

  <div class="td-mask" id="tdMask"><div class="td-box">
    <h4 id="tdMTitle">上傳技術文件</h4>
    <div id="tdFileWrap"><label>檔案（可一次選多個；PDF、JPG、TIF、Word、Excel…皆可，單檔 100MB 內）</label>
      <input type="file" id="tdFile" class="form-control input-sm" multiple>
      </div>
    <label id="tdRowsLbl">每個檔案各自設定：名稱（預設為檔名）、標籤（不需輸入 #）、大類、可見度（共用／私人，點一下切換）</label>
    <div id="tdNames"></div>
    <div class="td-chips td-sugbox" id="tdTagSug" style="min-height:26px"></div>
    <div id="tdBulk" style="display:none;border-top:1px dashed var(--line);margin-top:6px">
      <label>整批套用到全部檔案（點選後套用到每一個檔案，之後仍可逐檔調整）<a href="#" class="tdCatMgrOpen" style="margin-left:8px">管理大類</a></label>
      <div class="td-chips" id="tdCatPick"></div>
      <div class="td-chips" id="tdVisBtns"><span class="td-lbl">可見度：</span>
        <span class="td-chip" data-v="public">全部共用</span><span class="td-chip" data-v="private">全部私人</span></div>
    </div>
    <div class="td-err" id="tdErr"></div>
    <div style="text-align:right;margin-top:8px"><button class="td-btn ghost" id="tdCancel">取消</button> <button class="td-btn" id="tdSave">儲存</button></div>
  </div></div>
  <div class="td-mask" id="tdMy" style="z-index:10070"><div class="td-box" style="width:520px">
    <h4>我的分類</h4>
    <div class="td-lbl" id="tdMyTtl" style="margin-bottom:4px"></div>
    <div class="td-lbl">在不改動文件的前提下，用「我自己的」大類與標籤整理它；只有我看得到，其他人不受影響。</div>
    <label>我的大類（可多選）<a href="#" class="tdCatMgrOpen" style="margin-left:8px">管理大類</a></label>
    <div class="td-chips" id="tdMyCatPick"></div>
    <label>我的標籤（空白或逗號分隔，不需輸入 #）</label>
    <input type="text" id="tdMyTag" class="form-control input-sm td-my-tag" autocomplete="off" placeholder="例：待確認 常用">
    <div class="td-chips td-sugbox" id="tdMyTagSug" style="min-height:26px"></div>
    <div class="td-err" id="tdMyErr"></div>
    <div style="text-align:right;margin-top:8px"><button class="td-btn ghost" id="tdMyCancel">取消</button> <button class="td-btn" id="tdMySave">儲存</button></div>
  </div></div>
  <div class="td-mask" id="tdCatMask" style="z-index:10090"><div class="td-box" style="width:460px">
    <h4>管理大類</h4>
    <div class="td-lbl" style="margin-bottom:6px">共用大類：人人可新增，改名／刪除限管理員；私人大類只有建立者本人看得到，也只有本人能改名／刪除。改名或刪除會同步更新已歸類的文件。</div>
    <div id="tdCatList"></div>
    <div class="td-chips" id="tdCatVis" style="margin-top:8px"><span class="td-lbl">新增為：</span><span class="td-chip on" data-v="public">共用</span><span class="td-chip" data-v="private">私人（只有我看得到）</span></div>
    <div style="display:flex;gap:6px;margin-top:4px"><input type="text" id="tdCatNew" class="form-control input-sm" maxlength="60" placeholder="新大類名稱"><button class="td-btn" id="tdCatAdd">新增</button></div>
    <div class="td-err" id="tdCatErr"></div>
    <div style="text-align:right;margin-top:8px"><button class="td-btn ghost" id="tdCatClose">關閉</button></div>
  </div></div>
<?php endif; ?>
</div></div></div>
<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/fastclick.js"></script>
<script src="../../resource/js/nprogress.js"></script>
<script src="../../resource/js/custom.min.js"></script>
<script src="../../resource/js/eg_input_rules.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_input_rules.js') ?>"></script>
<script>
$(document).ready(function(){ $('#sidebar-menu').css('visibility','visible'); });
<?php if ($canUse): ?>
(function(){
  var CSRF = <?= json_encode($_SESSION['td_csrf']) ?>;
  var IS_ADMIN = <?= $isAdmin ? 'true' : 'false' ?>;
  var st = {openMode:'window', privTags:[], myTags:[], mySel:[], myId:0, cat:'', tag:'', page:1, editId:0, allCats:[], allTags:[], tags:{}, selCats:[], vis:'public'};
  function esc(s){ return String(s==null?'':s).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];}); }
  function post(d, cb, fd){
    if (fd) fd.append('csrf', CSRF); else d.csrf = CSRF;
    $.ajax({url:'Tech_Docs.php', method:'POST', data: fd||d, processData: !fd, contentType: fd?false:'application/x-www-form-urlencoded; charset=UTF-8', dataType:'json'})
     .done(cb).fail(function(x){ alert('連線失敗（' + x.status + '）'); });
  }
  var tmr = null;
  function catLabel(c){ return c==='__none' ? '（未分類）' : c; }
  function load(cb){
    post({action:'list', kw:$('#tdKw').val(), cat:st.cat, tag:st.tag, scope:$('#tdScope').val(), page:st.page, per:$('#tdPer').val()}, function(r){
      if (!r.success) { $('#tdBody').html('<tr><td colspan="5">'+esc(r.message)+'</td></tr>'); return; }
      st.allCats = r.all_cats; st.tags = r.tags; st.allTags = r.all_tags; st.privTags = r.priv_tags || []; st.myTags = r.my_tags || []; setOpenMode(r.open_mode, true);
      var h = '<span class="td-lbl">大類：</span><span class="td-chip'+(st.cat===''?' on':'')+'" data-cat="">全部</span>';
      r.cats.forEach(function(c){ h += '<span class="td-chip'+(st.cat===c.c?' on':'')+'" data-cat="'+esc(c.c)+'">'+esc(catLabel(c.c))+(c.p?'<i class="td-pv" title="私人大類">私</i>':'')+' '+c.n+'</span>'; });
      $('#tdCats').html(h);
      var t = '<span class="td-lbl">#標籤：</span>';
      Object.keys(r.tags).forEach(function(k){ t += '<span class="td-tg'+(st.tag===k?' on':'')+'" data-tag="'+esc(k)+'">#'+esc(k)+' <span style="color:#a08a6f">'+r.tags[k]+'</span></span>'; });
      if (Object.keys(r.tags).length===0) t += '<span class="td-lbl">（無）</span>';
      $('#tdTags').html(t);
      var rows = '';
      r.rows.forEach(function(d){
        var prev = ['pdf','jpg','jpeg','png','gif'].indexOf(d.ext)>=0;
        var ek = {pdf:'pdf',doc:'doc',docx:'doc',xls:'xls',xlsx:'xls',csv:'xls',jpg:'img',jpeg:'img',png:'img',gif:'img',tif:'img',tiff:'img'}[d.ext] || '';
        var url = 'Tech_Docs.php?action=file&id='+d.id;
        rows += '<tr class="td-row" data-url="'+url+'" data-ext="'+esc(d.ext)+'" data-ttl="'+esc(d.title)+'"><td data-l="名稱"><a class="td-ico '+ek+'" href="'+url+'" target="_blank" title="開啟">'+esc((d.ext||'FILE').toUpperCase().slice(0,4))+'</a><div class="td-ttl"><b>'+esc(d.title)+'</b>'+((d.tags.length||d.my_tags.length)?'<div>'+d.tags.map(function(x){return '<span class="td-tg" data-tag="'+esc(x)+'">#'+esc(x)+'</span>';}).join('')+d.my_tags.map(function(x){return '<span class="td-tg my" data-tag="'+esc(x)+'" title="我自己加的標籤">#'+esc(x)+'</span>';}).join('')+'</div>':'')+'</div></td>'
          + '<td data-l="大類">'+((d.cats.length||d.my_cats.length)?d.cats.map(esc).concat(d.my_cats.map(function(x){return '<span class="td-my-c" title="我自己的分類">'+esc(x)+'</span>';})).join('、'):'—')+'</td>'
          + '<td data-l="可見度" class="c-vis">'+(d.visibility==='private'?'<span class="vis private">私人</span>':'')+'</td>'
          + '<td data-l="上傳者／時間">'+esc(d.uploader)+'<div class="td-lbl">'+esc(d.uploaded_at)+'</div></td>'
          + '<td data-l="操作" class="td-act">'
          + (!d.mine ? '<a href="#" class="td-mine" data-id="'+d.id+'" title="用我自己的大類與標籤整理這份文件（只有我看得到）">我的分類</a> ' : '')
          + (d.can_edit ? '<a href="#" class="td-edit" data-id="'+d.id+'">編輯</a> <a href="#" class="td-del dng" data-id="'+d.id+'">刪除</a>' : '') + '</td></tr>';
        st['row'+d.id] = d;
      });
      $('table.td-tbl').toggleClass('no-vis', !r.rows.some(function(d){ return d.visibility==='private'; }));
      $('#tdBody').html(rows || '<tr><td colspan="5">沒有符合的文件</td></tr>');
      var per = parseInt($('#tdPer').val(),10), pages = Math.max(1, Math.ceil(r.total/per));
      $('#tdInfo').text('共 '+r.total+' 筆，第 '+st.page+' / '+pages+' 頁');
      $('#tdPrev').prop('disabled', st.page<=1); $('#tdNext').prop('disabled', st.page>=pages);
      if (cb) cb();
    });
  }
  $('#tdKw').on('input', function(){ clearTimeout(tmr); tmr = setTimeout(function(){ st.page=1; load(); }, 250); });
  $('#tdScope,#tdPer').on('change', function(){ st.page=1; load(); });
  $('#tdPrev').on('click', function(){ st.page--; load(); });
  $('#tdNext').on('click', function(){ st.page++; load(); });
  $('#tdCats').on('click','.td-chip', function(){ st.cat = $(this).attr('data-cat'); st.page=1; load(); });
  $('body').on('click','#tdTags .td-tg, #tdBody .td-tg', function(){ var t=$(this).attr('data-tag'); st.tag = (st.tag===t?'':t); st.page=1; load(); });

  /* ── 上傳／編輯視窗 ── */
  st.rows = [];
  function readRows(){ $('#tdNames .td-fr').each(function(i){ if (st.rows[i]) { st.rows[i].name=$(this).find('.td-nm-in').val(); st.rows[i].tags=$(this).find('.td-nm-tag').val(); } }); }
  function catChips(i){
    return st.allCats.length ? st.allCats.map(function(c){
      return '<span class="td-chip'+(st.rows[i].cats.indexOf(c.n)>=0?' on':'')+'" data-i="'+i+'" data-c="'+esc(c.n)+'">'+esc(c.n)+(c.p?'<i class="td-pv" title="私人大類">私</i>':'')+'</span>';
    }).join('') : '<span class="td-lbl">尚無大類，請先「管理大類」新增</span>';
  }
  function rowHtml(i){
    var r = st.rows[i];
    return '<div class="td-fr" data-i="'+i+'"><div class="td-nm"><span>'+(i+1)+'.</span><input type="text" class="form-control input-sm td-nm-in" maxlength="200" placeholder="名稱" value="'+esc(r.name)+'" title="'+esc(r.hint||r.name)+'">'
      + '<input type="text" class="form-control input-sm td-nm-tag" placeholder="標籤，例：鍵槽 熱處理" autocomplete="off" value="'+esc(r.tags)+'" style="flex:0 0 28%">'
      + '<button type="button" class="td-cbtn'+(r.cats.length?' has':'')+'" data-i="'+i+'" title="設定大類">大類'+(r.cats.length?'（'+r.cats.length+'）':'')+' ▾</button>'
      + '<button type="button" class="td-vbtn'+(r.vis==='private'?' pv':'')+'" data-i="'+i+'" title="點一下切換共用／私人">'+(r.vis==='private'?'私人':'共用')+'</button></div>'
      + '<div class="td-fcat" data-i="'+i+'" style="display:'+(r.open?'flex':'none')+'">'+catChips(i)+'</div></div>';
  }
  function renderRows(){
    readRows();
    $('#tdNames').html(st.rows.map(function(r,i){ return rowHtml(i); }).join(''));
    $('#tdRowsLbl').toggle(st.rows.length>0);
    renderBulk();
  }
  function renderBulk(){
    var multi = st.rows.length>1; $('#tdBulk').toggle(multi); if (!multi) return;
    $('#tdCatPick').html(st.allCats.length ? st.allCats.map(function(c){
      var all = st.rows.every(function(r){ return r.cats.indexOf(c.n)>=0; });
      return '<span class="td-chip'+(all?' on':'')+'" data-c="'+esc(c.n)+'">'+esc(c.n)+(c.p?'<i class="td-pv" title="私人大類">私</i>':'')+'</span>';
    }).join('') : '<span class="td-lbl">尚無大類，請先「管理大類」新增</span>');
    $('#tdVisBtns .td-chip').each(function(){ var v=$(this).attr('data-v'); $(this).toggleClass('on', st.rows.every(function(r){ return r.vis===v; })); });
  }
  $('#tdCatPick').on('click','.td-chip', function(){
    var c=$(this).attr('data-c'), all=st.rows.every(function(r){ return r.cats.indexOf(c)>=0; });
    st.rows.forEach(function(r){ var k=r.cats.indexOf(c); if (all) { if (k>=0) r.cats.splice(k,1); } else if (k<0) r.cats.push(c); });
    renderRows();
  });
  $('#tdVisBtns').on('click','.td-chip', function(){ var v=$(this).attr('data-v'); st.rows.forEach(function(r){ r.vis=v; }); renderRows(); });
  $('#tdNames').on('click','.td-vbtn', function(){ readRows(); var r=st.rows[+$(this).attr('data-i')]; r.vis = r.vis==='private' ? 'public' : 'private'; renderRows(); });
  $('#tdNames').on('click','.td-cbtn', function(){ readRows(); var r=st.rows[+$(this).attr('data-i')]; r.open=!r.open; renderRows(); });
  $('#tdNames').on('click','.td-fcat .td-chip', function(){ readRows(); var r=st.rows[+$(this).attr('data-i')], c=$(this).attr('data-c'), k=r.cats.indexOf(c); if (k>=0) r.cats.splice(k,1); else r.cats.push(c); renderRows(); });
  // 標籤聯想：針對目前游標所在的那一列標籤欄；列出已存在、包含輸入片段的標籤，沒輸入時列最常用的
  function tagTokens(v){ return v.replace(/[#,，、]/g,' ').split(/\s+/).filter(Boolean); }
  function renderTagSug(inp){
    st.focusIn = inp || null;
    if (!inp) { $('#tdTagSug').html(''); return; }
    var $box = $(inp).closest('.td-box').find('.td-sugbox'), isMy = $(inp).hasClass('td-my-tag');
    var v = inp.value, toks = tagTokens(v), endsSpace = /[\s,，、]$/.test(v);
    var cur = (!endsSpace && toks.length) ? toks[toks.length-1] : '';
    var have = toks.slice(0, endsSpace ? toks.length : Math.max(0,toks.length-1));
    var pool = isMy ? st.allTags.concat(st.myTags) : (st.vis==='private' ? st.allTags.concat(st.privTags, st.myTags) : st.allTags.concat(st.myTags));
    pool = pool.filter(function(t,i){ return pool.indexOf(t)===i; });   // 私人文件的標籤只在「私人」時才提示
    var list = pool.filter(function(t){ return have.indexOf(t)<0 && (cur==='' || t.toLowerCase().indexOf(cur.toLowerCase())>=0) && t!==cur; }).slice(0, 14);
    $box.html(list.length ? '<span class="td-lbl">'+(cur?'相似標籤：':'常用標籤：')+'</span>'+list.map(function(t){return '<span class="td-tg" data-t="'+esc(t)+'">#'+esc(t)+'</span>';}).join('') : '');
  }
  $('#tdNames').on('input focus', '.td-nm-tag', function(){ var r=st.rows[+$(this).closest('.td-fr').attr('data-i')]; st.vis = r ? r.vis : 'public'; renderTagSug(this); });
  $('#tdMyTag').on('input focus', function(){ renderTagSug(this); });
  $('.td-sugbox').on('mousedown', function(e){ e.preventDefault(); });   // 點建議時不要讓輸入欄失焦
  $('.td-sugbox').on('click','.td-tg', function(){
    var inp = st.focusIn; if (!inp) return;
    var v=inp.value, t=$(this).attr('data-t'), endsSpace=/[\s,，、]$/.test(v), toks=tagTokens(v);
    if (!endsSpace && toks.length) toks.pop();
    toks.push(t); inp.value = toks.join(' ')+' '; inp.focus(); renderTagSug(inp);
  });
  $('#tdFile').on('change', function(){
    var fs=this.files; st.rows=[];
    for (var i=0;i<fs.length;i++) st.rows.push({name:fs[i].name.replace(/\.[^.\/\\]+$/,''), tags:'', cats:[], vis:'public', open:false, hint:fs[i].name});
    renderRows(); renderTagSug(null);
  });
  function openM(d){
    st.editId = d ? d.id : 0;
    $('#tdMTitle').text(d ? '編輯技術文件' : '上傳技術文件');
    $('#tdFileWrap').toggle(!d); $('#tdFile').val(''); $('#tdSave').text('儲存').prop('disabled', false);
    st.rows = d ? [{name:d.title, tags:d.tags.join(' ')+(d.tags.length?' ':''), cats:d.cats.slice(), vis:d.visibility, open:false, hint:d.orig_name}] : [];
    $('#tdErr').text(''); renderRows(); renderTagSug(null); $('#tdMask').show();
  }
  $('#tdAdd').on('click', function(){ openM(null); });
  $('#tdCancel').on('click', function(){ $('#tdMask').hide(); });
  // 點選資料列（名稱／圖示／空白處）＝另開新視窗開啟內容；標籤與操作按鈕不觸發
  $('#tdBody').on('click','tr.td-row', function(e){
    if ($(e.target).closest('a,.td-chip,.td-tg,button').length) return;
    openDoc($(this));
  });
  $('#tdBody').on('click','.td-ico', function(e){ e.preventDefault(); openDoc($(this).closest('tr')); });
  /* 開啟方式（依個人，存資料庫）：新視窗／跳窗（跳窗只支援 PDF 與圖片預覽，其他類型一律下載） */
  function setOpenMode(m, fromServer){
    st.openMode = (m==='modal') ? 'modal' : 'window';
    $('#tdOpenMode .td-chip').each(function(){ $(this).toggleClass('on', $(this).attr('data-m')===st.openMode); });
  }
  $('#tdOpenMode').on('click','.td-chip', function(){
    var m=$(this).attr('data-m'); if (m===st.openMode) return; setOpenMode(m); post({action:'pref_set', mode:m}, function(){});
  });
  // 「跳窗」＝獨立的瀏覽器彈出視窗（不是頁內遮罩）：大小與位置比照技術文件跳窗；沒有跳窗可比照時用螢幕中央
  function openDoc($tr){
    var url=$tr.attr('data-url');
    if (st.openMode==='modal') {
      var w=860, h=Math.round(window.screen.availHeight*0.8), l=Math.round((window.screen.availWidth-w)/2), t=Math.round((window.screen.availHeight-h)/2);
      try {
        var T=window.top, bx=T.document.getElementById('techDocsBox');
        if (bx) { var r=bx.getBoundingClientRect(); w=Math.round(r.width); h=Math.round(r.height);
          l=Math.round((T.screenX||0)+r.left); t=Math.round((T.screenY||0)+(T.outerHeight-T.innerHeight)+r.top); }
      } catch(e) {}
      var win = window.open(url, 'tdViewWin', 'popup=yes,width='+w+',height='+h+',left='+l+',top='+t+',resizable=yes,scrollbars=yes');
      if (!win) window.open(url, '_blank');   // 被瀏覽器擋下彈出視窗時退回新分頁
    } else window.open(url, '_blank');
  }
  $('#tdBody').on('click','.td-edit', function(e){ e.preventDefault(); openM(st['row'+$(this).attr('data-id')]); });
  $('#tdBody').on('click','.td-del', function(e){ e.preventDefault();
    var d = st['row'+$(this).attr('data-id')];
    if (!confirm('確定刪除「'+d.title+'」？檔案會一併移除，無法復原。')) return;
    post({action:'delete', id:d.id}, function(r){ if(!r.success) alert(r.message); load(); });
  });
  $('#tdSave').on('click', function(){
    $('#tdErr').text(''); readRows();
    var rows = st.rows;
    if (st.editId) {
      var r0 = rows[0];
      if (!r0 || !r0.name.trim()) { $('#tdErr').text('名稱不可空白'); return; }
      post({action:'update', id:st.editId, title:r0.name.trim(), tags:r0.tags, category:r0.cats.join('|'), visibility:r0.vis},
        function(r){ if(!r.success){ $('#tdErr').text(r.message); return; } $('#tdMask').hide(); load(); });
    } else {
      var files = Array.prototype.slice.call($('#tdFile')[0].files);
      if (!files.length) { $('#tdErr').text('請先選擇要上傳的檔案'); return; }
      for (var k=0;k<files.length;k++) if (!rows[k] || !rows[k].name.trim()) { $('#tdErr').text('第 '+(k+1)+' 個檔案的名稱不可空白'); return; }
      var i = 0, fails = [];
      $('#tdSave').prop('disabled', true);
      (function next(){
        if (i >= files.length) {
          $('#tdSave').prop('disabled', false).text('儲存');
          if (fails.length) { $('#tdErr').text('有 '+fails.length+' 個檔案失敗：'+fails.join('；')); }
          else $('#tdMask').hide();
          load(); return;
        }
        var idx = i++, file = files[idx], rw = rows[idx];
        $('#tdSave').text('上傳中 '+i+' / '+files.length+'…');
        var fd = new FormData(); fd.append('action','upload'); fd.append('file', file); fd.append('title', rw.name.trim()); fd.append('tags', rw.tags);
        fd.append('category', rw.cats.join('|')); fd.append('visibility', rw.vis);
        post(null, function(r){ if(!r.success) fails.push(file.name+'（'+r.message+'）'); next(); }, fd);
      })();
    }
  });

  /* ── 我的分類（個人疊加，存資料庫）── */
  function renderMyCats(){
    $('#tdMyCatPick').html(st.allCats.length ? st.allCats.map(function(c){
      return '<span class="td-chip'+(st.mySel.indexOf(c.n)>=0?' on':'')+'" data-c="'+esc(c.n)+'">'+esc(c.n)+(c.p?'<i class="td-pv" title="私人大類">私</i>':'')+'</span>';
    }).join('') : '<span class="td-lbl">尚無大類，請先「管理大類」新增</span>');
  }
  $('#tdMyCatPick').on('click','.td-chip', function(){ var c=$(this).attr('data-c'), i=st.mySel.indexOf(c); if(i>=0) st.mySel.splice(i,1); else st.mySel.push(c); renderMyCats(); });
  $('#tdBody').on('click','.td-mine', function(e){ e.preventDefault();
    var d = st['row'+$(this).attr('data-id')]; st.myId = d.id; st.mySel = d.my_cats.slice();
    $('#tdMyTtl').text(d.title); $('#tdMyTag').val(d.my_tags.join(' ')+(d.my_tags.length?' ':'')); $('#tdMyErr').text(''); $('#tdMyTagSug').html('');
    renderMyCats(); $('#tdMy').show(); });
  $('#tdMyCancel').on('click', function(){ $('#tdMy').hide(); });
  $('#tdMySave').on('click', function(){
    post({action:'my_set', id:st.myId, category:st.mySel.join('|'), tags:$('#tdMyTag').val()}, function(r){
      if(!r.success){ $('#tdMyErr').text(r.message); return; } $('#tdMy').hide(); load(); });
  });

  /* ── 管理大類 ── */
  function renderCatMgr(){
    var h = st.allCats.map(function(c){
      var can = c.p || IS_ADMIN;
      return '<div class="td-nm"><input type="text" class="form-control input-sm cm-in" data-old="'+esc(c.n)+'" data-scope="'+(c.p?'private':'public')+'" value="'+esc(c.n)+'" maxlength="60"'+(can?'':' readonly')+'>'
        + '<span style="width:auto;flex:0 0 auto;color:'+(c.p?'#DD5138':'#a08a6f')+'">'+(c.p?'<i class="td-pv">私</i>':'共用')+'</span>'
        + (can ? '<button class="td-btn ghost cm-ren" style="padding:3px 9px">改名</button><button class="td-btn danger cm-del" style="padding:3px 9px">刪除</button>' : '') + '</div>';
    }).join('');
    $('#tdCatList').html(h || '<div class="td-lbl">尚無大類</div>');
  }
  function openCatMgr(){ $('#tdCatErr').text(''); renderCatMgr(); $('#tdCatMask').show(); }
  $('#tdCatMgr,#tdCatMgrLink,.tdCatMgrOpen').on('click', function(e){ e.preventDefault(); openCatMgr(); });
  $('#tdCatClose').on('click', function(){ $('#tdCatMask').hide(); load(function(){ if ($('#tdMask').is(':visible')) renderRows(); if ($('#tdMy').is(':visible')) renderMyCats(); }); });
  function catDone(r){ if(!r.success){ $('#tdCatErr').text(r.message); return; } $('#tdCatErr').text(''); load(renderCatMgr); }
  $('#tdCatAdd').on('click', function(){ var n=$('#tdCatNew').val().trim(); if(!n){ $('#tdCatErr').text('請輸入大類名稱'); return; }
    post({action:'cat_add', name:n, visibility:st.catVis||'public'}, function(r){ if(r.success) $('#tdCatNew').val(''); catDone(r); }); });
  $('#tdCatVis').on('click','.td-chip', function(){ st.catVis=$(this).attr('data-v'); $('#tdCatVis .td-chip').each(function(){ $(this).toggleClass('on', $(this).attr('data-v')===st.catVis); }); });
  $('#tdCatNew').on('keydown', function(e){ if(e.key==='Enter'){ e.preventDefault(); $('#tdCatAdd').click(); } });
  $('#tdCatList').on('click','.cm-ren', function(){ var inp=$(this).siblings('.cm-in'); var nn=inp.val().trim();
    if (nn===inp.attr('data-old')) return; post({action:'cat_rename', name:inp.attr('data-old'), scope:inp.attr('data-scope'), new_name:nn}, catDone); });
  $('#tdCatList').on('click','.cm-del', function(){ var inp=$(this).siblings('.cm-in'), o=inp.attr('data-old');
    if (!confirm('刪除大類「'+o+'」？已歸入此大類的文件會移除這個大類（文件本身不會刪除）。')) return;
    post({action:'cat_delete', name:o, scope:inp.attr('data-scope')}, catDone); });
  load();
})();
<?php endif; ?>
</script>
</body>
</html>
