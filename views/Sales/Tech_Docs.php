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
            $per = in_array((int)($_POST['per'] ?? 10), [5,10,20,50], true) ? (int)$_POST['per'] : 10;
            $base = "d.deleted_at IS NULL AND (d.visibility='public' OR d.uploaded_by=?)";
            $bp = [$uid];
            if ($scope === 'mine') { $base .= " AND d.uploaded_by=?"; $bp[] = $uid; }
            if ($scope === 'private') { $base .= " AND d.visibility='private' AND d.uploaded_by=?"; $bp[] = $uid; }
            // 大類按鈕與標籤清單依「目前範圍＋關鍵字」統計（不受自己的篩選影響才有意義，故只套範圍）
            $w = $base; $p = $bp;
            foreach (preg_split('/\s+/u', $kw, -1, PREG_SPLIT_NO_EMPTY) as $k) {
                $w .= " AND (d.title LIKE ? OR d.orig_name LIKE ? OR d.tags LIKE ?)";
                $like = '%' . $k . '%'; array_push($p, $like, $like, $like);
            }
            $catSt = $db->prepare("SELECT d.category c, COUNT(*) n FROM tech_doc d WHERE $w GROUP BY d.category ORDER BY d.category");
            $catSt->execute($p);
            $cats = $catSt->fetchAll(PDO::FETCH_ASSOC);
            $w2 = $w; $p2 = $p;
            if ($cat !== '') { $w2 .= " AND d.category=?"; $p2[] = $cat; }
            $tagSt = $db->prepare("SELECT d.tags FROM tech_doc d WHERE $w2");
            $tagSt->execute($p2);
            $tagCnt = [];
            foreach ($tagSt->fetchAll(PDO::FETCH_COLUMN) as $s) foreach (td_tags_parse(str_replace('|', ' ', $s)) as $t) $tagCnt[$t] = ($tagCnt[$t] ?? 0) + 1;
            arsort($tagCnt);
            if ($tag !== '') { $w2 .= " AND CONCAT('|',d.tags,'|') LIKE ?"; $p2[] = '%|' . $tag . '|%'; }
            $cnt = $db->prepare("SELECT COUNT(*) FROM tech_doc d WHERE $w2"); $cnt->execute($p2);
            $total = (int)$cnt->fetchColumn();
            $off = ($page - 1) * $per;
            $q = $db->prepare("SELECT d.*, u.user_cname uname FROM tech_doc d LEFT JOIN user u ON u.id=d.uploaded_by WHERE $w2 ORDER BY d.uploaded_at DESC, d.id DESC LIMIT $per OFFSET $off");
            $q->execute($p2);
            $rows = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ext = strtolower(pathinfo($r['orig_name'], PATHINFO_EXTENSION));
                $rows[] = ['id'=>(int)$r['id'], 'title'=>$r['title'], 'category'=>$r['category'],
                    'tags'=>$r['tags'] === '' ? [] : explode('|', $r['tags']), 'visibility'=>$r['visibility'],
                    'orig_name'=>$r['orig_name'], 'size'=>(int)$r['file_size'], 'ext'=>$ext,
                    'uploader'=>$r['uname'] ?: ('#' . $r['uploaded_by']), 'uploaded_at'=>tdDt($r['uploaded_at']),
                    'modified_at'=>tdDt($r['modified_at']), 'can_edit'=>($isAdmin || (int)$r['uploaded_by'] === $uid) ? 1 : 0,
                    'mine'=>(int)$r['uploaded_by'] === $uid ? 1 : 0];
            }
            $allCats = $db->query("SELECT DISTINCT category FROM tech_doc WHERE deleted_at IS NULL AND category<>'' ORDER BY category")->fetchAll(PDO::FETCH_COLUMN);
            tdOut(['success'=>true, 'rows'=>$rows, 'total'=>$total, 'cats'=>$cats, 'all_cats'=>$allCats, 'tags'=>array_slice($tagCnt, 0, 60, true)]);
        }
        if ($act === 'upload') {
            $title = trim((string)($_POST['title'] ?? ''));
            $cat = mb_substr(trim((string)($_POST['category'] ?? '')), 0, 60);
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
               ->execute([mb_substr($title, 0, 200), mb_substr(trim((string)($_POST['category'] ?? '')), 0, 60), implode('|', td_tags_parse($_POST['tags'] ?? '')), $vis, $r['id']]);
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
.td-chips { display:flex; flex-wrap:wrap; gap:6px; margin:6px 0; align-items:center; }
.td-chip { border:1px solid var(--line); background:#fff; color:var(--ink); border-radius:14px; padding:2px 11px; cursor:pointer; font-size:12px; line-height:18px; }
.td-chip.on { background:var(--amber); color:#fff; border-color:var(--amber); }
.td-chip.tag { background:var(--sand); border-color:#EBCB98; }
.td-chip.tag.on { background:var(--amber-d); color:#fff; }
.td-lbl { color:var(--muted); font-size:12px; margin-right:2px; }
table.td-tbl { width:100%; background:#fff; border:1px solid var(--line); border-collapse:collapse; table-layout:fixed; }
.td-tbl th { background:var(--sand); color:var(--ink); padding:7px 8px; text-align:left; font-weight:600; border-bottom:1px solid var(--line); }
.td-tbl td { padding:7px 8px; border-bottom:1px solid #F0E6D6; color:var(--ink); vertical-align:top; word-break:break-all; line-height:20px; }
.td-tbl td span, .td-tbl td a { line-height:20px; }
.vis { display:inline-block; font-size:11px; line-height:16px; padding:0 7px; border-radius:9px; }
.vis.public { background:var(--sand); color:var(--ink); }
.vis.private { background:var(--coral); color:#fff; }
.td-mask { display:none; position:fixed; inset:0; background:rgba(74,53,36,.45); z-index:10050; }
.td-box { background:#fff; width:520px; max-width:94vw; margin:7vh auto 0; border-radius:8px; padding:16px 18px; max-height:86vh; overflow:auto; }
.td-box h4 { margin:0 0 10px; color:var(--ink); }
.td-box label { display:block; font-size:12px; color:var(--muted); margin:8px 0 2px; }
.td-pager { display:flex; justify-content:flex-end; gap:8px; align-items:center; margin:8px 0; }
.right_col { padding-left:16px; padding-right:16px; }
.right_col h3 small { display:block; margin-top:2px; }
.td-bar input[type=text] { flex:1 1 220px; }
@media (max-width: 900px) {
  .td-tbl th:nth-child(2), .td-tbl td:nth-child(2) { display:none; }
  .td-tbl th:nth-child(3), .td-tbl td:nth-child(3) { display:none; }
}
@media (max-width: 640px) {
  table.td-tbl, .td-tbl tbody, .td-tbl tr, .td-tbl td { display:block; width:100% !important; }
  .td-tbl thead { display:none; }
  .td-tbl tr { border-bottom:6px solid #F6F1EA; padding:4px 0; }
  .td-tbl td { border:0; padding:3px 10px; }
  .td-tbl td:nth-child(2), .td-tbl td:nth-child(3) { display:block; }
  .td-tbl td:before { content:attr(data-l); display:inline-block; min-width:80px; color:var(--muted); font-size:12px; }
  .td-tbl td:first-child:before { display:none; }
  .td-bar select, .td-bar .td-btn { flex:1 1 100%; width:100% !important; }
  .td-pager { flex-wrap:wrap; justify-content:center; }
  .td-box { margin-top:2vh; }
}
.td-err { color:var(--coral); font-size:12px; margin-top:4px; min-height:16px; }
<?php if ($embed): ?>.right_col{margin-left:0 !important;padding-top:6px !important;min-height:0 !important;} body{background:#F6F1EA;}<?php endif; ?>
</style>
</head>
<body class="<?= $embed ? '' : 'nav-sm' ?>">
<div class="container body"><div class="main_container">
<?php if (!$embed) include '../partPage/sideAndTopBarMenu.html'; ?>
<div class="right_col" role="main">
  <div class="page-title"><h3>技術文件
    <small><?= $isAdmin ? '管理員' : '設計' ?>｜共用文件全體有權限者可見，私人文件只有上傳者本人可見</small></h3></div>
  <div class="clearfix"></div>
<?php if (!$canUse): ?>
  <div class="warm-panel">您沒有使用技術文件的權限（預設僅管理員與設計部門），請洽管理員於訂單追蹤「角色設定」開通。</div>
<?php else: ?>
  <div class="td-bar">
    <input type="text" id="tdKw" class="form-control input-sm" placeholder="即時篩選：文件名稱 / #標籤（空白分隔多個關鍵字）" autocomplete="off">
    <select id="tdScope" class="form-control input-sm" style="width:auto">
      <option value="all">全部（共用＋我的私人）</option><option value="mine">只看我上傳的</option><option value="private">只看我的私人</option>
    </select>
    <button class="td-btn" id="tdAdd"><i class="fa fa-upload"></i> 上傳文件</button>
  </div>
  <div class="td-chips" id="tdCats"></div>
  <div class="td-chips" id="tdTags"></div>
  <table class="td-tbl">
    <thead><tr><th style="width:30%">名稱</th><th style="width:10%">大類</th><th style="width:20%">#標籤</th><th style="width:7%">可見度</th><th style="width:15%">上傳者／時間</th><th style="width:18%">操作</th></tr></thead>
    <tbody id="tdBody"><tr><td colspan="6">載入中…</td></tr></tbody>
  </table>
  <div class="td-pager"><span id="tdInfo" style="color:var(--muted)"></span>
    <select id="tdPer" class="form-control input-sm" style="width:auto"><option>10</option><option>20</option><option>50</option></select>
    <button class="td-btn ghost" id="tdPrev">上一頁</button><button class="td-btn ghost" id="tdNext">下一頁</button></div>

  <div class="td-mask" id="tdMask"><div class="td-box">
    <h4 id="tdMTitle">上傳技術文件</h4>
    <div id="tdFileWrap"><label>檔案（可一次選多個；PDF、JPG、TIF、Word、Excel…皆可，單檔 100MB 內）</label>
      <input type="file" id="tdFile" class="form-control input-sm" multiple>
      <div class="td-lbl" id="tdFileInfo"></div></div>
    <label>名稱（留空＝用檔名；一次上傳多個檔案時一律用各自檔名）</label><input type="text" id="tdTitle" class="form-control input-sm" maxlength="200">
    <label>大類分類（可直接輸入新的，或點選既有）</label>
    <input type="text" id="tdCat" class="form-control input-sm" maxlength="60" autocomplete="off">
    <div class="td-chips" id="tdCatPick"></div>
    <label>#標籤（可多組，以空白或逗號分隔，例：#鍵槽 #熱處理）</label>
    <input type="text" id="tdTagIn" class="form-control input-sm" autocomplete="off">
    <div class="td-chips" id="tdTagPick"></div>
    <label>可見度</label>
    <select id="tdVis" class="form-control input-sm"><option value="public">共用（有技術文件權限者都看得到）</option><option value="private">私人（只有我看得到）</option></select>
    <div class="td-err" id="tdErr"></div>
    <div style="text-align:right;margin-top:8px"><button class="td-btn ghost" id="tdCancel">取消</button> <button class="td-btn" id="tdSave">儲存</button></div>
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
  var st = {cat:'', tag:'', page:1, editId:0, allCats:[], tags:{}};
  function esc(s){ return String(s==null?'':s).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];}); }
  function post(d, cb, fd){
    if (fd) fd.append('csrf', CSRF); else d.csrf = CSRF;
    $.ajax({url:'Tech_Docs.php', method:'POST', data: fd||d, processData: !fd, contentType: fd?false:'application/x-www-form-urlencoded; charset=UTF-8', dataType:'json'})
     .done(cb).fail(function(x){ alert('連線失敗（' + x.status + '）'); });
  }
  var tmr = null;
  function load(){
    post({action:'list', kw:$('#tdKw').val(), cat:st.cat, tag:st.tag, scope:$('#tdScope').val(), page:st.page, per:$('#tdPer').val()}, function(r){
      if (!r.success) { $('#tdBody').html('<tr><td colspan="6">'+esc(r.message)+'</td></tr>'); return; }
      st.allCats = r.all_cats; st.tags = r.tags;
      var h = '<span class="td-lbl">大類：</span><span class="td-chip'+(st.cat===''?' on':'')+'" data-cat="">全部</span>';
      r.cats.forEach(function(c){ h += '<span class="td-chip'+(st.cat===c.c?' on':'')+'" data-cat="'+esc(c.c)+'">'+esc(c.c||'（未分類）')+' '+c.n+'</span>'; });
      $('#tdCats').html(h);
      var t = '<span class="td-lbl">#標籤：</span>';
      Object.keys(r.tags).forEach(function(k){ t += '<span class="td-chip tag'+(st.tag===k?' on':'')+'" data-tag="'+esc(k)+'">#'+esc(k)+' '+r.tags[k]+'</span>'; });
      if (Object.keys(r.tags).length===0) t += '<span class="td-lbl">（無）</span>';
      $('#tdTags').html(t);
      var rows = '';
      r.rows.forEach(function(d){
        var prev = ['pdf','jpg','jpeg','png','gif'].indexOf(d.ext)>=0;
        rows += '<tr><td data-l="名稱"><b>'+esc(d.title)+'</b><div class="td-lbl">'+esc(d.orig_name)+' · '+(d.size/1048576).toFixed(2)+' MB</div></td>'
          + '<td data-l="大類">'+esc(d.category||'—')+'</td>'
          + '<td data-l="#標籤">'+d.tags.map(function(x){return '<span class="td-chip tag" data-tag="'+esc(x)+'">#'+esc(x)+'</span>';}).join(' ')+'</td>'
          + '<td data-l="可見度"><span class="vis '+d.visibility+'">'+(d.visibility==='private'?'私人':'共用')+'</span></td>'
          + '<td data-l="上傳者／時間">'+esc(d.uploader)+'<div class="td-lbl">'+esc(d.uploaded_at)+(d.modified_at?'（修改 '+esc(d.modified_at)+'）':'')+'</div></td>'
          + '<td data-l="操作"><a href="Tech_Docs.php?action=file&id='+d.id+'" target="_blank">'+(prev?'開啟':'下載')+'</a>'
          + (d.can_edit ? ' ｜ <a href="#" class="td-edit" data-id="'+d.id+'">編輯</a> ｜ <a href="#" class="td-del" data-id="'+d.id+'" style="color:#DD5138">刪除</a>' : '') + '</td></tr>';
        st['row'+d.id] = d;
      });
      $('#tdBody').html(rows || '<tr><td colspan="6">沒有符合的文件</td></tr>');
      var per = parseInt($('#tdPer').val(),10), pages = Math.max(1, Math.ceil(r.total/per));
      $('#tdInfo').text('共 '+r.total+' 筆，第 '+st.page+' / '+pages+' 頁');
      $('#tdPrev').prop('disabled', st.page<=1); $('#tdNext').prop('disabled', st.page>=pages);
    });
  }
  $('#tdKw').on('input', function(){ clearTimeout(tmr); tmr = setTimeout(function(){ st.page=1; load(); }, 250); });
  $('#tdScope,#tdPer').on('change', function(){ st.page=1; load(); });
  $('#tdPrev').on('click', function(){ st.page--; load(); });
  $('#tdNext').on('click', function(){ st.page++; load(); });
  $('#tdCats').on('click','.td-chip', function(){ st.cat = $(this).attr('data-cat'); st.page=1; load(); });
  $('body').on('click','#tdTags .td-chip, #tdBody .td-chip', function(){ var t=$(this).attr('data-tag'); st.tag = (st.tag===t?'':t); st.page=1; load(); });
  function pickers(){
    $('#tdCatPick').html(st.allCats.map(function(c){return '<span class="td-chip" data-c="'+esc(c)+'">'+esc(c)+'</span>';}).join(''));
    $('#tdTagPick').html(Object.keys(st.tags).map(function(k){return '<span class="td-chip tag" data-t="'+esc(k)+'">#'+esc(k)+'</span>';}).join(''));
  }
  $('#tdCatPick').on('click','.td-chip', function(){ $('#tdCat').val($(this).attr('data-c')); });
  $('#tdTagPick').on('click','.td-chip', function(){
    var v = $('#tdTagIn').val().trim(), t = '#'+$(this).attr('data-t');
    if ((' '+v.replace(/,|，/g,' ')+' ').indexOf(' '+t+' ')<0) $('#tdTagIn').val((v?v+' ':'')+t);
  });
  function openM(d){
    st.editId = d ? d.id : 0;
    $('#tdMTitle').text(d ? '編輯技術文件' : '上傳技術文件');
    $('#tdFileWrap').toggle(!d); $('#tdFile').val(''); $('#tdFileInfo').text(''); $('#tdSave').text('儲存');
    $('#tdTitle').val(d?d.title:''); $('#tdCat').val(d?d.category:'');
    $('#tdTagIn').val(d? d.tags.map(function(x){return '#'+x;}).join(' ') : '');
    $('#tdVis').val(d?d.visibility:'public'); $('#tdErr').text('');
    pickers(); $('#tdMask').show();
  }
  $('#tdFile').on('change', function(){ var n=this.files.length; $('#tdFileInfo').text(n>1?'已選 '+n+' 個檔案':''); });
  $('#tdAdd').on('click', function(){ openM(null); });
  $('#tdCancel').on('click', function(){ $('#tdMask').hide(); });
  $('#tdBody').on('click','.td-edit', function(e){ e.preventDefault(); openM(st['row'+$(this).attr('data-id')]); });
  $('#tdBody').on('click','.td-del', function(e){ e.preventDefault();
    var d = st['row'+$(this).attr('data-id')];
    if (!confirm('確定刪除「'+d.title+'」？檔案會一併移除，無法復原。')) return;
    post({action:'delete', id:d.id}, function(r){ if(!r.success) alert(r.message); load(); });
  });
  $('#tdSave').on('click', function(){
    $('#tdErr').text('');
    var f = {title:$('#tdTitle').val(), category:$('#tdCat').val(), tags:$('#tdTagIn').val(), visibility:$('#tdVis').val()};
    if (st.editId) {
      if (!f.title.trim()) { $('#tdErr').text('名稱不可空白'); return; }
      f.action='update'; f.id=st.editId;
      post(f, function(r){ if(!r.success){ $('#tdErr').text(r.message); return; } $('#tdMask').hide(); load(); });
    } else {
      var files = Array.prototype.slice.call($('#tdFile')[0].files);
      if (!files.length) { $('#tdErr').text('請先選擇要上傳的檔案'); return; }
      var i = 0, fails = [];
      $('#tdSave').prop('disabled', true);
      (function next(){
        if (i >= files.length) {
          $('#tdSave').prop('disabled', false).text('儲存');
          if (fails.length) { $('#tdErr').text('有 '+fails.length+' 個檔案失敗：'+fails.join('；')); }
          else $('#tdMask').hide();
          load(); return;
        }
        var file = files[i++];
        $('#tdSave').text('上傳中 '+i+' / '+files.length+'…');
        var fd = new FormData(); fd.append('action','upload'); fd.append('file', file);
        Object.keys(f).forEach(function(k){ fd.append(k, (k==='title' && files.length>1) ? '' : f[k]); });
        post(null, function(r){ if(!r.success) fails.push(file.name+'（'+r.message+'）'); next(); }, fd);
      })();
    }
  });
  load();
})();
<?php endif; ?>
</script>
</body>
</html>
