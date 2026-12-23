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

$db  = (new DBConnection())->getPDO();
$uid = (int)($_SESSION['id'] ?? 0);
$feat = rf_load_user_features_all($db, $uid);
$isAdmin = td_is_admin($feat);
$canUse  = td_can_use($db, $uid, $feat);
$embed = !empty($_GET['embed']);   // 訂單追蹤跳窗內嵌：不載入側欄／頂列
if (empty($_SESSION['td_csrf'])) $_SESSION['td_csrf'] = bin2hex(random_bytes(16));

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
.td-tbl td a.td-ico { display:inline-flex; align-items:center; justify-content:center; line-height:1; }
.td-ext { display:inline-flex; align-items:center; justify-content:center; min-width:32px; height:18px; padding:0 5px; border-radius:4px; background:#a08a6f; color:#fff; font-size:10px; font-weight:700; vertical-align:middle; }
.td-ico:hover { filter:brightness(1.1); color:#fff; }
.td-ico.dir { background:#C77C1A; min-width:34px; }
.td-ico.d3 { background:#6b4a1f; } .td-ico.cad { background:#8a5a2b; }
.td-child td:first-child { padding-left:34px; }
.td-child td { background:#FFFBF3; }
.td-grp { cursor:pointer; }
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
.td-lk { flex:0 0 auto; width:24px; height:24px; border-radius:12px; border:1px solid var(--line); background:#fff; color:var(--muted); padding:0; cursor:pointer; }
.td-lk.open { background:var(--amber); border-color:var(--amber); color:#fff; }
.td-plus { display:inline-block; margin-left:5px; padding:0 5px; border-radius:9px; background:#fff; color:var(--amber-d); font-size:13px; line-height:16px; }
.td-plus:hover { background:var(--amber-d); color:#fff; }
.td-pk { display:block; padding:4px 6px; border-bottom:1px solid #F0E6D6; cursor:pointer; font-weight:normal; color:var(--ink); }
.td-pk:hover { background:#FDEFD6; }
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
    <button class="td-btn" id="tdAddDir" title="選一個資料夾，資料夾名稱自動成為資料群組，裡面的檔案全部上傳"><i class="fa fa-folder-open"></i> 上傳資料夾</button>
    <input type="file" id="tdDirIn" webkitdirectory multiple style="display:none">
    <button class="td-btn ghost" id="tdCatMgr"><i class="fa fa-th-list"></i> 管理大類</button>
  </div>
  <div class="td-chips" id="tdCats"></div>
  <div class="td-chips" id="tdTags"></div>
  <div class="td-pager"><span id="tdOpenMode" style="margin-right:auto;display:flex;align-items:center;gap:6px"><span class="td-lbl">開啟方式：</span><span class="td-chip" data-m="window">新視窗</span><span class="td-chip" data-m="modal">跳窗</span></span><span id="tdInfo" style="color:var(--muted)"></span>
    <select id="tdPer" class="form-control input-sm" style="width:auto"><option>5</option><option selected>8</option></select>
    <button class="td-btn ghost" id="tdPrev">上一頁</button><button class="td-btn ghost" id="tdNext">下一頁</button></div>
  <table class="td-tbl">
    <thead><tr><th style="width:40%">名稱</th><th style="width:15%">大類</th><th class="c-vis" style="width:8%">可見度</th><th style="width:20%">上傳者／時間</th><th style="width:17%">操作</th></tr></thead>
    <tbody id="tdBody"><tr><td colspan="5">載入中…</td></tr></tbody>
  </table>

  <div class="td-mask" id="tdMask"><div class="td-box">
    <h4 id="tdMTitle">上傳技術文件</h4>
    <div id="tdFileWrap"><label>檔案（可一次選多個；PDF、JPG、TIF、Word、Excel…皆可，單檔 100MB 內）</label>
      <input type="file" id="tdFile" class="form-control input-sm" multiple>
      </div>
    <div id="tdGrp" style="display:none;border:1px solid var(--line);border-radius:6px;padding:4px 10px 8px;margin:4px 0;background:#FCF8F1">
      <label>資料群組名稱（預設為資料夾名稱，可修改）</label>
      <input type="text" id="tdGrpName" class="form-control input-sm" maxlength="200">
      <label>群組標籤（不需輸入 #）</label>
      <input type="text" id="tdGrpTags" class="form-control input-sm" autocomplete="off" placeholder="例：模具 熱處理">
      <label>群組大類（只能設在群組；可多選）<a href="#" class="tdCatMgrOpen" style="margin-left:8px">管理大類</a></label>
      <div class="td-chips" id="tdGrpCats"></div>
      <div class="td-chips" id="tdGrpVis"><span class="td-lbl">群組可見度（裡面檔案跟著群組）：</span><span class="td-chip on" data-v="public">共用</span><span class="td-chip" data-v="private">私人</span></div>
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
  <div class="td-mask" id="tdPick" style="z-index:10095"><div class="td-box" style="width:540px">
    <h4 id="tdPickTtl">加入文件到大類</h4>
    <div class="td-lbl">勾選要加入的文件（加入不是搬移，文件可以同時屬於多個大類）。自己上傳的文件直接加進大類；別人上傳的只加進「我的分類」，不影響別人。</div>
    <input type="text" id="tdPickKw" class="form-control input-sm" style="margin-top:6px" placeholder="搜尋：文件名稱 / 標籤" autocomplete="off">
    <div id="tdPickList" style="max-height:320px;overflow-y:auto;margin-top:6px"></div>
    <div class="td-err" id="tdPickErr"></div>
    <div style="text-align:right;margin-top:8px"><button class="td-btn ghost" id="tdPickCancel">取消</button> <button class="td-btn" id="tdPickOk">加入（<span id="tdPickCnt">0</span>）</button></div>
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
    <div class="td-lbl" style="margin-bottom:6px">共用大類：人人可新增、可改名，刪除限管理員；私人大類只有建立者本人看得到，本人可任意改名／刪除，也可改成共用（共用不能再改回私人）。改名或刪除會同步更新已歸類的文件（含大家的「我的分類」）。</div>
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
window.TD_CFG = {csrf: <?= json_encode($_SESSION['td_csrf']) ?>, isAdmin: <?= $isAdmin ? 'true' : 'false' ?>, api: '../../src/store/TechDocs_API.php'};
</script>
<script src="../../resource/js/eg_tech_docs.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_tech_docs.js') ?>"></script>
<script>
<?php endif; ?>
</script>
</body>
</html>
