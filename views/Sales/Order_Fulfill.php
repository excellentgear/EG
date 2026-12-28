<?php
/**
 * Order_Fulfill.php — 訂單履約追蹤＋成本概估（2026-12-22 建立，使用者交辦）
 * 背景：現場不願意做訂單綁定、報工不確實 → 全部改用「已經有的資料」推導，唯讀、零人工輸入。
 *   分頁一「未交訂單追蹤」：出貨單以 同料號先來先扣 自動比對訂單（已綁定的優先）。
 *   分頁二「成本與毛利概估」：移轉憑單的 ERP 訂單號直接對回訂單，材料＋外發加工；廠內加工暫不計。
 * 計算唯一實作 src/common/order_fulfill_lib.php；資料端點 src/store/OrderFulfill_API.php
 * 權限：追蹤＝ot_analysis；成本與毛利＝管理員或 order_profit 角色。
 */
ini_set('session.gc_maxlifetime', 43200);
session_set_cookie_params(43200);
session_start();
if (!isset($_SESSION['userName'])) {
    $_SESSION['lastpage'] = "../../views/Sales/Order_Fulfill.php";
    header("Location:../../index.php");
    exit;
}
include_once '../../src/common/_config.php';
include_once '../../src/common/DBConnection.php';
include_once '../../src/common/role_features_helper.php';

$db  = (new DBConnection())->getPDO();
$uid = (int)($_SESSION['id'] ?? 0);
$feat    = rf_load_user_features_all($db, $uid);
$isAdmin = in_array('all', $feat, true);
$canView = $isAdmin || in_array('ot_analysis', $feat, true);
$canCost = $isAdmin || rf_has_module_role($db, $uid, 'order_profit');
$canMdPart = $isAdmin || in_array('mdata_part_edit', $feat, true);      // 主檔管理的「修改料號」權限（主檔頁本身也會再擋）
if (empty($_SESSION['of_csrf'])) $_SESSION['of_csrf'] = bin2hex(random_bytes(16));
$CSRF = $_SESSION['of_csrf'];
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>訂單履約與成本</title>
<link href="../../resource/css/bootstrap.css" rel="stylesheet">
<link href="../../resource/css/font-awesome.css" rel="stylesheet">
<link href="../../resource/css/nprogress.css" rel="stylesheet">
<link href="../../resource/css/custom.css" rel="stylesheet">
<style>
#sidebar-menu { visibility: hidden; }
:root{ --ink:#4A3524; --cream:#FCF7F0; --sand:#F7E0BD; --amber:#F0A24B; --amber-d:#C77C1A;
       --coral:#DD5138; --line:#E4D3BC; --muted:#8a6f52; --brown:#8a5a2b; }
body { background:#F6F1EA; }
.right_col .page-title { margin:8px 0 4px; overflow:hidden; clear:both; }
.page-title h3 { color:var(--ink); margin:0; display:flex; align-items:center; gap:10px; flex-wrap:wrap; font-size:22px; }
.page-help-btn { height:30px; font-size:13px; padding:0 12px; border:1px solid var(--amber-d); background:#fff; color:var(--amber-d); border-radius:4px; }
.page-help-btn:hover { background:var(--amber-d); color:#fff; }
@media print { .page-help-btn, .no-print { display:none !important; } }
.btn-warm { background:var(--amber); border:1px solid var(--amber-d); color:var(--ink); font-weight:bold; }
.btn-warm:hover { background:var(--amber-d); color:#fff; }
.btn-warm-o { background:#fff; border:1px solid var(--amber-d); color:var(--amber-d); }
.btn-warm-o:hover { background:var(--sand); color:var(--ink); }
.tabs { display:flex; gap:8px; margin:12px 0; flex-wrap:wrap; }
.tab { padding:9px 20px; border:1px solid var(--line); background:#fff; color:var(--ink); border-radius:6px; font-weight:700; cursor:pointer; }
.tab.on { background:var(--amber-d); border-color:var(--amber-d); color:#fff; }
.kpis { display:grid; grid-template-columns:repeat(auto-fit,minmax(170px,1fr)); gap:10px; margin-bottom:10px; }
.kpi { background:#fff; border:1px solid var(--line); border-radius:6px; padding:10px 14px; cursor:default; }
.kpi.click { cursor:pointer; } .kpi.click:hover { border-color:var(--amber-d); }
.kpi .t { font-size:12px; color:var(--muted); } .kpi .v { font-size:26px; font-weight:700; color:var(--ink); line-height:1.3; }
.warm-panel { background:#fff; border:1px solid var(--line); border-radius:6px; padding:12px 14px; margin-bottom:10px; }
.filters { display:flex; flex-wrap:wrap; gap:8px; align-items:center; margin-bottom:10px; }
.filters .form-control { width:auto; height:32px; font-size:13px; }
.tbl-wrap { background:#fff; border:1px solid var(--line); border-radius:6px; overflow-x:auto; }
table.ft { width:100%; border-collapse:collapse; font-size:13.5px; }
table.ft th { background:var(--sand); color:var(--ink); padding:8px 8px; text-align:left; white-space:nowrap; position:sticky; top:0; }
table.ft td { padding:7px 8px; border-top:1px solid #F0E2C8; vertical-align:top; }
table.ft td.n, table.ft th.n { text-align:right; font-variant-numeric:tabular-nums; }
a.miss { color:var(--coral); font-weight:700; cursor:pointer; white-space:nowrap; display:inline-block; }
a.bomv { color:var(--amber-d); cursor:pointer; font-size:12.5px; white-space:nowrap; display:inline-block; }
.ins { background:#fff; border:1px solid var(--line); border-radius:6px; padding:8px 12px; margin-bottom:10px; }
.ins summary { cursor:pointer; font-weight:700; color:var(--ink); }
.ins .it { display:flex; gap:8px; align-items:flex-start; padding:5px 0; border-top:1px solid #F0E2C8; font-size:13px; }
.ins .lv { flex:0 0 auto; padding:0 7px; border-radius:3px; font-size:12px; line-height:19px; color:#fff; }
.ins .lv3 { background:var(--coral); } .ins .lv2 { background:var(--amber-d); } .ins .lv1 { background:#a08a6f; }
.okbom { color:#2E8B57; font-weight:700; }
.tagbar { display:flex; flex-wrap:wrap; gap:6px; align-items:center; margin-bottom:10px; }
.tagbar .lbl { font-size:12.5px; color:var(--muted); }
.tchip { border:1px solid var(--line); background:#fff; color:var(--ink); border-radius:14px; padding:2px 10px; font-size:12.5px; cursor:pointer; }
.tchip.on { background:var(--amber-d); border-color:var(--amber-d); color:#fff; font-weight:700; }
.otag { display:inline-block; margin:2px 4px 0 0; padding:0 6px; border-radius:3px; background:#F3EDE7; border:1px solid #D8C7B8; color:#6B513C; font-size:11.5px; line-height:17px; cursor:pointer; }
.otag.on { background:var(--amber-d); border-color:var(--amber-d); color:#fff; }
a.shipv { color:var(--amber-d); cursor:pointer; font-size:12.5px; white-space:nowrap; }
.bomline { display:flex; flex-wrap:wrap; align-items:center; gap:6px; margin:3px 0; font-size:12.5px; }
.chip { display:inline-block; padding:2px 8px; border-radius:4px; background:#EADBC0; color:#4A3524; white-space:nowrap; }
.chip i { font-style:normal; font-weight:700; }
.chip.lack { background:var(--coral); color:#fff; }
.pn-gear { color:var(--amber-d); margin-left:2px; font-size:13px; text-decoration:none; }
.pn-gear:hover { color:var(--ink); }
.chip .mk-edit { cursor:pointer; margin-left:4px; color:var(--amber-d); font-weight:700; }
.chip.lack .mk-edit { color:#fff; }
.chip.inh { cursor:pointer; border:1px dashed var(--amber-d); }
.chip.inh u { text-decoration:none; background:var(--amber); color:var(--ink); border-radius:3px; padding:0 4px; font-weight:700; }
.ihm label { font-size:12.5px; color:var(--muted); display:block; margin-top:6px; }
.chip.dim { background:#F3ECDF; color:var(--muted); }
.sk { display:inline-block; padding:1px 7px; border-radius:4px; font-size:12px; background:#EADBC0; color:#6B4F32; }
.sk.lack { background:var(--coral); color:#fff; }
a.pn { color:var(--amber-d); font-weight:600; text-decoration:underline; }
table.ft tr.main { cursor:pointer; } table.ft tr.main:hover td { background:#FFF8EA; }
table.ft tr.sub td { background:#FBF6EC; color:var(--brown); font-size:13px; }
.st { display:inline-block; padding:2px 8px; border-radius:4px; font-size:12.5px; line-height:18px; white-space:nowrap; }
.st.done { background:#EADBC0; color:#6B4F32; } .st.part { background:#F7E0BD; color:var(--ink); }
.st.none { background:#F7E0BD; color:var(--ink); } .st.confirm { background:var(--amber); color:var(--ink); }
.st.late { background:var(--coral); color:#fff; }
.neg { color:var(--coral); font-weight:700; }
.muted { color:var(--muted); font-size:12.5px; }
.note-box { background:#FFF3DC; border:1px solid var(--amber); border-radius:6px; padding:10px 14px; font-size:13.5px; line-height:1.7; margin-top:10px; }
.bar { height:10px; background:#EBCB9B; border-radius:3px; overflow:hidden; min-width:60px; } .bar i { display:block; height:10px; background:var(--amber-d); }
.pager { display:flex; gap:8px; align-items:center; justify-content:flex-end; margin:8px 0; }
.m-mask { position:fixed; inset:0; background:rgba(74,53,36,.45); z-index:10300; display:none; }
.m-win { background:#fff; border-radius:8px; width:760px; max-width:95vw; margin:4vh auto; box-shadow:0 8px 30px rgba(0,0,0,.3); display:flex; flex-direction:column; max-height:92vh; }
.m-head { padding:10px 14px; border-bottom:1px solid var(--line); font-weight:700; color:var(--ink); display:flex; align-items:center; }
.m-head .x { margin-left:auto; cursor:pointer; color:var(--muted); }
.m-body { padding:14px; overflow:auto; } .m-foot { padding:10px 14px; border-top:1px solid var(--line); text-align:right; }
.help-doc h4 { color:var(--amber-d); font-size:15px; margin:14px 0 6px; } .help-doc li { margin-bottom:4px; line-height:1.7; }
</style>
</head>
<body class="nav-sm">
<div class="container body"><div class="main_container">
<?php include '../partPage/sideAndTopBarMenu.html'; ?>
<div class="right_col" role="main">
  <div class="page-title">
    <h3><i class="fa fa-truck" style="color:var(--amber-d);"></i> 訂單履約與成本
      <a href="NewOrder_Track.php" class="btn btn-xs btn-warm-o" style="font-weight:600;"><i class="fa fa-arrow-left"></i> 回訂單追蹤</a>
      <button id="btnPageHelp" class="page-help-btn" style="margin-left:auto;"><i class="fa fa-question-circle"></i> 使用說明</button>
    </h3>
  </div>

<?php if (!$canView): ?>
  <div class="warm-panel" style="color:var(--coral);">您沒有檢視權限。請洽管理員於「訂單追蹤 → 角色設定」勾選 <code>ot_analysis</code>（訂單分析）。</div>
<?php else: ?>

  <div class="tabs no-print">
    <button class="tab on" data-tab="track">未交訂單追蹤</button>
<?php if ($canCost): ?>
    <button class="tab" data-tab="cost">成本與毛利概估</button>
<?php endif; ?>
  </div>

  <div class="filters no-print">
    <select id="fMonths" class="form-control">
      <option value="6">近 6 個月訂單</option><option value="12" selected>近 12 個月訂單</option>
      <option value="24">近 24 個月訂單</option><option value="36">近 36 個月訂單</option>
    </select>
    <input id="fClient" class="form-control" placeholder="客戶名稱或代號" style="width:150px">
    <input id="fVendor" class="form-control" placeholder="廠商名稱或代號" style="width:150px;display:none">
    <input id="fKw" class="form-control" placeholder="料號／訂單號／客戶單號" style="width:190px">
    <select id="fStatus" class="form-control">
      <option value="open">只看未出齊</option><option value="">全部</option><option value="late">只看逾期</option>
      <option value="confirm">只看待確認</option><option value="soon">7 天內到期</option><option value="done">只看已出齊</option>
    </select>
    <select id="fView" class="form-control" style="display:none">
      <option value="group">依訂單</option><option value="set">依訂單（整組／組合件合併）</option><option value="part">依「料號＋製程」彙總</option>
    </select>
    <select id="fCostSt" class="form-control" style="display:none">
      <option value="final">只看已出齊（毛利才算數）</option><option value="">全部（含進行中暫估）</option><option value="nocost">只看查無成本</option>
    </select>
    <select id="fSort" class="form-control" style="display:none">
      <option value="oo">排序：訂單號（新→舊）</option><option value="rate_asc">毛利率 低→高</option><option value="rate_desc">毛利率 高→低</option>
      <option value="profit_asc">毛利金額 低→高</option><option value="profit_desc">毛利金額 高→低</option>
    </select>
    <span id="rateBox" style="display:none;white-space:nowrap">
      <select id="fRate" class="form-control" style="display:inline-block;width:auto"><option value="">毛利率：不篩選</option><option value="low">低於下限</option><option value="high">高於上限</option><option value="out">低於下限或高於上限</option></select>
      下限 <input id="fRlo" class="form-control" style="display:inline-block;width:64px" value="15">% 上限 <input id="fRhi" class="form-control" style="display:inline-block;width:64px" value="70">%
    </span>
    <span id="bomBtns" style="display:none"><button id="btnOpenAll" class="btn btn-sm btn-warm-o">全部展開</button> <button id="btnCloseAll" class="btn btn-sm btn-warm-o">全部收合</button></span>
    <button id="btnCsv" class="btn btn-sm btn-warm-o"><i class="fa fa-download"></i> 匯出 CSV</button>
    <span id="loadMsg" class="muted"></span>
  </div>

  <div id="tagBar" class="tagbar no-print"></div>
  <div id="insights"></div>
  <div id="kpis" class="kpis"></div>
  <div class="tbl-wrap"><table class="ft" id="tbl"><thead></thead><tbody></tbody></table></div>
  <div class="pager no-print"><span id="pgInfo" class="muted"></span>
    <button class="btn btn-xs btn-warm-o" id="pgPrev">上一頁</button><button class="btn btn-xs btn-warm-o" id="pgNext">下一頁</button>
    <select id="pgSize" class="form-control" style="width:auto;height:28px"><option>10</option><option>20</option><option>50</option><option>100</option></select></div>
  <div id="noteBox" class="note-box"></div>

<?php endif; ?>
</div>
</div></div>

<div class="m-mask" id="inhMask"><div class="m-win" style="width:980px">
  <div class="m-head"><span id="inhTitle">廠內製程計價</span> <span class="x" onclick="$('#inhMask').hide()">✕</span></div>
  <div class="m-body ihm" id="inhBody"></div>
  <div class="m-foot"><span id="inhMsg" class="muted" style="margin-right:12px"></span>
    <button class="btn btn-warm-o" id="inhDel">刪除此設定</button> <button class="btn btn-warm" id="inhSave">儲存</button> <button class="btn btn-warm-o" onclick="$('#inhMask').hide()">關閉</button></div>
</div></div>

<div class="m-mask" id="mkMask"><div class="m-win" style="width:520px">
  <div class="m-head"><span id="mkTitle">更改廠商</span> <span class="x" onclick="$('#mkMask').hide()">✕</span></div>
  <div class="m-body">
    <div class="muted" style="margin-bottom:8px">此製令（或所屬訂單）已結案，可直接更正這道製程的廠商，成本與毛利會依新廠商重新判定。打廠商代號、簡稱或全名搜尋後點選；清空後儲存＝改為未指定廠商。</div>
    <div style="display:flex;gap:6px"><input id="mkInput" class="form-control" placeholder="廠商代號／簡稱／全名" autocomplete="off"><button class="btn btn-warm-o" id="mkInh" type="button" title="依管理員的設定，自動帶入這個製程編號對應的廠內廠商">廠內</button><button class="btn btn-warm-o" id="mkCfg" type="button" style="display:none" title="設定製程編號對應的廠內廠商">⚙ 設定</button></div>
  </div>
  <div class="m-foot"><span id="mkMsg" class="muted" style="margin-right:12px"></span><button class="btn btn-warm" id="mkSave">儲存</button> <button class="btn btn-warm-o" onclick="$('#mkMask').hide()">關閉</button></div>
</div></div>

<div class="m-mask" id="cfgMask"><div class="m-win" style="width:780px;min-height:80vh">
  <div class="m-head">廠內製程對應廠商 <span class="x" onclick="$('#cfgMask').hide()">✕</span></div>
  <div class="m-body">
    <div class="muted" style="margin-bottom:8px">設定「哪些製程編號算廠內加工、對應到哪個廠商」。一個廠商可填多個製程編號（逗號分隔），同一個製程編號只能對應一個廠商。更改廠商視窗按「廠內」就會依此自動帶入。</div>
    <div id="cfgRows"></div><button class="btn btn-warm-o" id="cfgAdd" type="button">＋ 新增一列</button>
  </div>
  <div class="m-foot"><span id="cfgMsg" class="muted" style="margin-right:12px"></span><button class="btn btn-warm" id="cfgSave">儲存</button> <button class="btn btn-warm-o" onclick="$('#cfgMask').hide()">關閉</button></div>
</div></div>

<div class="m-mask" id="helpUseMask"><div class="m-win">
  <div class="m-head">訂單履約與成本 — 使用說明 <span class="x" onclick="$('#helpUseMask').hide()">✕</span></div>
  <div class="m-body help-doc">
    <h4>這頁做什麼</h4>
    <ul><li>把「訂單」和「出貨單」自動比對，列出哪些訂單還沒出、哪些逾期；再用移轉憑單算出每張訂單的材料與外發成本與毛利。</li>
        <li><b>完全唯讀、不用任何人輸入，也不需要做訂單綁定。</b>已經綁定過的出貨會優先採用。</li></ul>
    <h4>訂單群組（毛利怎麼算才不會混在一起）</h4>
    <ul><li>一列＝<b>同一個 ERP 訂單號＋同一個料號</b>。不同訂單的同料號各自獨立，所以「同料號不同製程」（單價與成本都不同）不會被混算。</li>
        <li>同單同料號有多筆明細、數量相同但製程（或單價）不同（例：製程B×20、製程C×20 實際只有 20pcs、一張 BOM）：訂單金額兩筆都算（製程、單價、數量完全相同的重複明細只算一筆）、件數只算一份，點開該列可看各筆明細。</li>
        <li>「依訂單（整組／組合件合併）」：同一張訂單內，屬於同一「整組」（主檔管理）或同一組合件（主件＋子件）的料號合併成一列，訂單金額、材料、外發、廠內、成本、毛利與毛利率一起算；各項下方的 /pc 以主件數量（整組則取成員最大量）為基準，展開可看各成員。沒有成對出現的料號維持原列。</li>
        <li>「依料號＋製程彙總」會把相同料號、相同製程的多張訂單合併，看單一製程的平均毛利。</li></ul>
    <h4>狀態</h4>
    <ul><li><b>待確認</b>：同料號同時有製程不同的未出訂單，出貨是靠自動比對配的，可能配錯製程，請對照出貨單確認。</li>
        <li>出貨比對規則：同料號（料號主檔 ID）、先來先扣；比對只在畫面計算，不會寫入資料。</li></ul>
    <h4>成本與毛利</h4>
    <ul><li>材料＝製程為「材料／廠商代料」的移轉憑單金額；外發加工＝其餘外部廠商的移轉憑單金額。廠內加工為「估算」：點 BOM 展開列裡的廠內製程可設定單價（固定／時薪／依齒輪資料），沒設定時會自動代入同料號同製程數量相近的外包舊價（標「自動(舊價)」），都沒有就標「未計價」，不當 0 元。</li>
        <li>只有「已出齊」的訂單毛利才算數；進行中的訂單成本還沒齊，僅供參考。</li>
        <li>查無成本＝移轉憑單尚未匯入或憑單沒有 ERP 訂單號。</li></ul>
    <h4>權限</h4>
    <ul><li>追蹤：訂單追蹤角色的「訂單分析」(ot_analysis)。成本與毛利為敏感資料：管理員或「訂單毛利分析」角色。</li></ul>
  </div>
  <div class="m-foot"><button class="btn btn-warm" onclick="$('#helpUseMask').hide()">關閉</button></div>
</div></div>

<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/fastclick.js"></script>
<script src="../../resource/js/nprogress.js"></script>
<script src="../../resource/js/custom.min.js"></script>
<script src="../../resource/js/eg_date_fmt.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_date_fmt.js') ?>"></script>
<script src="../../resource/js/eg_vendor_picker.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_vendor_picker.js') ?>"></script>
<script src="../../resource/js/eg_input_rules.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_input_rules.js') ?>"></script>
<?php if ($canView): ?>
<script>
$(document).ready(function(){ $('#sidebar-menu').css('visibility','visible'); });
var API = '../../src/store/OrderFulfill_API.php';
var CAN_COST = <?= $canCost ? 'true' : 'false' ?>;
var CAN_MD_PART = <?= json_encode($canMdPart) ?>;
var CSRF = '<?= htmlspecialchars($CSRF, ENT_QUOTES) ?>';
var IS_ADMIN = <?= $isAdmin ? 'true' : 'false' ?>;
var tab = 'track', SUM = null, page = 1, CUR = null, CACHE = {}, GEN = 0, TAGS = {}, TAGOPTS = [];
function esc(s){ return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];}); }
function d(s){ return s ? (window.egFmtDate ? egFmtDate(s) : s) : ''; }
function money(n){ if(n==null) return '—'; var t=Math.round(n).toLocaleString('en-US'); return n<0 ? '<span class="neg">'+t+'</span>' : t; }
function pct(n){ if(n==null) return '—'; var t=n.toFixed(1)+'%'; return n<0 ? '<span class="neg">'+t+'</span>' : t; }
$('#btnPageHelp').on('click', function(){ $('#helpUseMask').show(); });

$('.tab').on('click', function(){
  tab = $(this).data('tab'); $('.tab').removeClass('on'); $(this).addClass('on');
  $('#fStatus').toggle(tab==='track'); $('#fView,#fCostSt,#fVendor,#fSort,#bomBtns').toggle(tab==='cost'); $('#rateBox').toggle(tab==='cost'); if(tab!=='cost') $('#insights').empty();
  TAGS = {}; reload();
});
$('#fStatus,#fView,#fCostSt,#pgSize,#fMonths,#fSort,#fRate').on('change', function(){ reload(); });
try{ var _r=JSON.parse(localStorage.getItem('of_rate')||'null'); if(_r){ $('#fRlo').val(_r.lo); $('#fRhi').val(_r.hi); } }catch(e){}
$('#fRlo,#fRhi').on('input', function(){ try{ localStorage.setItem('of_rate', JSON.stringify({lo:$('#fRlo').val(), hi:$('#fRhi').val()})); }catch(e){} clearTimeout(_deb); _deb = setTimeout(reload, 500); });
var _deb = null;
$('#fClient,#fKw,#fVendor').on('input', function(){ clearTimeout(_deb); _deb = setTimeout(reload, 350); });   // 輸入即時查詢
$('#pgPrev').on('click', function(){ if(page>1) goPage(page-1); });
$('#pgNext').on('click', function(){ if(CUR && page<CUR.pages) goPage(page+1); });

/* 分頁：後端篩選＋切頁。先載入目前頁，畫完再背景預載前後頁；篩選／切分頁時清空快取重載 */
function params(p, per){
  return { action: tab, months: $('#fMonths').val(), client: $('#fClient').val(), kw: $('#fKw').val(),
           vendor: (tab==='cost' ? $('#fVendor').val() : ''), sort: (tab==='cost' ? $('#fSort').val() : ''), rf: (tab==='cost' ? $('#fRate').val() : ''), rlo: $('#fRlo').val(), rhi: $('#fRhi').val(), tags: Object.keys(TAGS).join(','),
           status: $('#fStatus').val(), costst: $('#fCostSt').val(), view: $('#fView').val(),
           per: (per==null ? (parseInt($('#pgSize').val(),10)||10) : per), page: p };
}
function sig(p){ return JSON.stringify(params(p)); }
function fetchPage(p){
  var k = sig(p);
  if(CACHE[k]) return $.Deferred().resolve(CACHE[k]).promise();
  var gen = GEN;
  return $.getJSON(API, params(p)).then(function(r){
    if(!r.ok) return $.Deferred().reject(r.error||'失敗').promise();
    if(gen===GEN) CACHE[k] = r;
    return r;
  }, function(x){ var m='載入失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} return m; });
}
function reload(){ CACHE = {}; GEN++; goPage(1); }
/* 局部更新：留在目前頁、已展開的 BOM 與捲動位置維持不變（改廠商／改廠內單價後用） */
function reloadKeep(){
  var keys = []; $('#tbl tbody tr.bomrow').each(function(){ keys.push($(this).data('for')); });
  var y = window.pageYOffset, gen = ++GEN; CACHE = {};
  $('#loadMsg').text('更新中…');
  fetchPage(page).done(function(r){
    if(gen!==GEN) return;
    $('#loadMsg').text('');
    CUR = r; page = r.page; SUM = r.sum; render();
    keys.forEach(function(k){ toggleBom(k, true); });
    window.scrollTo(0, y);
  }).fail(function(m){ if(gen===GEN) $('#loadMsg').text(m); });
}
function goPage(p){
  var gen = GEN;
  $('#loadMsg').text(CACHE[sig(p)] ? '' : '載入中…');
  fetchPage(p).done(function(r){
    if(gen!==GEN) return;
    $('#loadMsg').text('');
    CUR = r; page = r.page; SUM = r.sum; render();
    // 背景預載前後頁（不阻擋畫面，失敗也不提示）
    [page+1, page-1].forEach(function(q){ if(q>=1 && q<=r.pages){ fetchPage(q).fail(function(){}); } });
  }).fail(function(m){ if(gen===GEN) $('#loadMsg').text(m); });
}
function load(){ reload(); }

function pn(g){
  if(g.part_id>0) return '<a href="#" class="pn pnx" data-part="'+esc(g.part)+'" data-pid="'+g.part_id+'" title="單擊開啟圖面；快速點兩下＝以此料號篩選">'+esc(g.part)+'</a>'+
    (CAN_MD_PART ? ' <a class="pn-gear" target="_blank" rel="noopener" href="../pages/master_data_management.php?open_part='+g.part_id+'&part_search='+encodeURIComponent(g.part)+'" title="在新視窗開啟此料號的主檔編輯畫面（料號主檔 #'+g.part_id+'）"><i class="fa fa-gear"></i></a>' : '');
  return '<span class="pnx" data-part="'+esc(g.part)+'" title="快速點兩下＝以此料號篩選">'+esc(g.part)+'</span> <span class="muted" title="沒有綁定料號主檔，無法開圖面">（未綁主檔）</span>';
}
function tagsHtml(g){
  var h = '';
  (g.tags||[]).forEach(function(t){ h += '<span class="otag'+(TAGS[t.key]?' on':'')+'" data-k="'+esc(t.key)+'" data-l="'+esc(t.label)+'" title="點選＝篩選此標籤">'+esc(t.label)+'</span>'; });
  return h ? '<br>'+h : '';
}
/* 單擊開圖面要稍微等一下，才分得出是不是「快速點兩下」（雙擊＝帶入料號篩選，不開圖面） */
var _pt = null;
$(document).on('click','a.pn',function(e){
  e.preventDefault(); e.stopPropagation();
  var pid = $(this).data('pid'); clearTimeout(_pt);
  _pt = setTimeout(function(){ window.open('../pm/bom_viewer.php?pk='+encodeURIComponent(pid),'drawing_'+pid,'width=1400,height=900,resizable=yes,scrollbars=yes'); }, 260);
});
$(document).on('dblclick','.pnx',function(e){
  e.preventDefault(); e.stopPropagation(); clearTimeout(_pt);
  $('#fKw').val($(this).data('part')); reload();
});
/* 金額下方補「單價 /pc」＝金額 ÷ 訂單數量 */
function unitTxt(amt, qty){ if(!qty || amt==null || amt===0) return ''; var u = amt/qty; var t = (Math.abs(u)>=100) ? Math.round(u).toLocaleString('en-US') : (Math.round(u*100)/100).toString(); return '<br><span class="muted" style="font-weight:400">單價 '+t+' /pc</span>'; }
function mu(amt, qty){ return money(amt) + unitTxt(amt, qty); }
function inhCell(g){
  var h = (g.inh ? mu(g.inh, g.qty) : '<span class="muted">—</span>');
  if(g.inh_no>0) h += '<br><span style="color:var(--coral);font-weight:700" title="這些廠內製程還沒有設定單價，也沒有可代入的舊價，所以沒有估算（不是 0 元）">'+g.inh_no+' 道未計價</span>';
  return h;
}
function outCell(g){
  var t = g.steps_total||0, m = g.missing||0, h = '';
  if(m>0 && !(g.out)) h += '<a class="miss" data-key="'+esc(g.key)+'" title="這些製程沒有移轉憑單金額（含未指定廠商），不能當 0 元">無金額 '+m+'/'+t+'</a>';
  else { h += mu(g.out, g.qty); if(m>0) h += '<br><a class="miss" data-key="'+esc(g.key)+'" title="這些製程沒有移轉憑單金額（含未指定廠商）">無金額 '+m+'/'+t+'</a>'; }
  if(g.boms && g.boms.length) h += '<br><a class="bomv" data-key="'+esc(g.key)+'" title="點一下展開／收合 BOM 製程（'+g.boms.length+' 張）"><span class="okbom">✓</span> BOM</a>';
  else h += '<br><span class="muted">無 BOM</span>';
  return h;
}
function mkBtn(g, s, bi){ return (bi && bi.closed && s.fid) ? ' <span class="mk-edit" data-pno="'+(s.pno||0)+'" data-fid="'+s.fid+'" data-mid="'+esc(s.mid||'')+'" data-name="'+esc(s.maker||'')+'" data-bom="'+esc(s.bom)+'" data-sn="'+s.sn+'" data-proc="'+esc(s.process)+'" title="此製令已結案，點一下更改這道製程的廠商">✎</span>' : ''; }
var KIND = { out:'外發', mat:'材料', inhouse:'廠內', free:'客供料', nomaker:'未指定廠商' };
/* 點「無金額／✓ BOM」（或在外發加工欄快速點兩下）→ 在該訂單下方就地展開 BOM 製程，再點一次收合 */
function bomHtml(g){
  var G = g;
  var by = {}, order = [];
  (g.steps||[]).forEach(function(s){ if(!by[s.bom]){ by[s.bom]=[]; order.push(s.bom); } by[s.bom].push(s); });
  var h = '';
  if(!order.length) h = '<span class="muted">這張訂單沒有找到綁定的製令（BOM）。</span>';
  order.forEach(function(b){
    var bi = null; (g.bom_info||[]).forEach(function(x){ if(x.bom===b) bi = x; });
    h += '<div class="bomline">'+(g.merged_set&&by[b][0]&&by[b][0].part?'<span class="muted">'+esc(by[b][0].part)+'　</span>':'')+'<b><a href="Order_Fulfill_bom.php?bom='+encodeURIComponent(b)+'" target="_blank" rel="noopener" title="另開新視窗查看此製令（未完工開 BOM 總覽，已完工開已完工查詢）" onclick="event.stopPropagation()">'+esc(b)+'</a></b>'+(bi ? ' <span class="muted" title="BOM 有時多批合併或多做庫存，所以數量可能大於本單；成本只算本單分配的數量">BOM數量 '+bi.qty.toLocaleString('en-US')+(bi.alloc!==bi.qty?'（本單分配 '+bi.alloc.toLocaleString('en-US')+'）':'')+'</span>' : '');
    by[b].forEach(function(s){
      var mkb = mkBtn(g, s, bi);
      var need = (s.kind==='out'||s.kind==='mat'||s.kind==='nomaker');
      var tail = need ? (s.ok ? ('單價 '+(s.unit!=null?money(s.unit):'—')) : '無金額') : (KIND[s.kind]||s.kind);
      var tip = need && s.ok ? ' title="本單金額 '+Math.round(s.amt)+'（單價 × 本單分配數量 '+s.alloc+'）；憑單實際總額 '+Math.round(s.amt_actual)+'"' : '';
      if(s.kind==='inhouse'){
        var srcL = {mult:'倍數', rule:'設定', old:'自動(舊價)', 'default':'預設'};
        tail = s.est ? ('廠內 單價 '+money(s.unit)+' <u>'+srcL[s.src]+'</u>') : '廠內 未計價';
        tip = ' title="'+esc(s.est ? (s.srcnote+'；總計 '+Math.round(s.amt)+'（點一下設定廠內單價）') : '點一下設定廠內單價')+'"';
        h += '<span class="chip inh'+(s.est?'':' dim')+'" data-pno="'+s.pno+'" data-part="'+esc(s.part||g.part)+'" data-pid="'+(s.part_id!==undefined?s.part_id:(g.part_id||0))+'" data-qty="'+(s.mqty!==undefined?s.mqty:g.qty)+'"'+tip+'>'+s.sn+' '+esc(s.process)+(s.maker?'・'+esc(s.maker):'')+' <i>'+tail+'</i> ⚙'+mkb+'</span>';
        return;
      }
      if(s.merged){
        h += '<span class="chip dim" title="同廠商連續製程，第一道或最後一道已有金額，通常一個價格包含這些接續製程，所以不算缺金額">'+s.sn+' '+esc(s.process)+(s.maker?'・'+esc(s.maker):'')+' <i>忽略?（含在同廠商報價內）</i>'+mkb+'</span>';
        return;
      }
      if(s.auto_old){
        h += '<span class="chip" title="'+esc(s.srcnote+'；本單金額 '+Math.round(s.amt))+'">'+s.sn+' '+esc(s.process)+(s.maker?'・'+esc(s.maker):'')+' <i>'+(KIND[s.kind]||'')+' 單價 '+money(s.unit)+' <u>自動(舊價)</u></i>'+mkb+'</span>';
        return;
      }
      h += '<span class="chip'+(need&&!s.ok?' lack':'')+(s.kind==='free'?' dim':'')+'"'+tip+'>'+s.sn+' '+esc(s.process)+(s.maker?'・'+esc(s.maker):'')+
           ' <i>'+(need?(KIND[s.kind]+' '):'')+tail+'</i>'+mkb+'</span>';
    });
    h += '</div>';
  });
  return h + '<div class="muted" style="margin-top:4px">外發、材料與未指定廠商的製程都需有移轉憑單金額（顯示為單價，滑過可看本單金額與憑單實際總額；本單金額＝單價 × 本單分配數量），紅色＝無金額（不能當 0 元）；灰色＝廠內／客供料，不需金額。</div>';
}
function toggleBom(key, want){      // want: true 展開／false 收合／undefined 切換
  var g = null, parentKey = '', $main;
  (CUR.rows||[]).forEach(function(r){ if(r.key===key) g = r; (r.members||[]).forEach(function(m,i){ if(r.key+'#'+i===key){ g = m; parentKey = r.key; } }); });
  if(!g) return;
  $main = parentKey ? $('#tbl tbody tr.sub').filter(function(){ return $(this).data('mkey')===key; }).first() : $('#tbl tbody tr.main').filter(function(){ return $(this).data('key')===key; }).first();
  var $ex = $('#tbl tbody tr.bomrow').filter(function(){ return $(this).data('for')===key; });
  if($ex.length){ if(want!==true) $ex.remove(); return; }
  if(want===false) return;
  var cols = $main.children('td').length;
  $main.after('<tr class="bomrow" data-parent="'+esc(parentKey)+'" data-for="'+esc(key)+'"><td colspan="'+cols+'" style="background:#FFF8EA">'+bomHtml(g)+'</td></tr>');
}
$(document).on('click','a.miss,a.bomv',function(e){ e.preventDefault(); e.stopPropagation(); toggleBom($(this).data('key')); });
$(document).on('dblclick','td.outc',function(e){ e.preventDefault(); toggleBom($(this).data('key')); });
$('#btnOpenAll').on('click', function(){ (CUR.rows||[]).forEach(function(r){ if(r.boms && r.boms.length) toggleBom(r.key, true); }); });
$('#btnCloseAll').on('click', function(){ $('#tbl tbody tr.bomrow,#tbl tbody tr.shiprow').remove(); });

/* 看出貨：在該訂單下方就地展開「本單比對到的出貨」與「此料號其他出貨」 */
$(document).on('click','a.shipv',function(e){
  e.preventDefault(); e.stopPropagation();
  var key = $(this).data('key');
  var $main = $('#tbl tbody tr.main').filter(function(){ return $(this).data('key')===key; }).first();
  var $ex = $('#tbl tbody tr.shiprow').filter(function(){ return $(this).data('for')===key; });
  if($ex.length){ $ex.remove(); return; }
  var cols = $main.children('td').length;
  var $row = $('<tr class="shiprow" data-for="'+esc(key)+'"><td colspan="'+cols+'" style="background:#FFF8EA"><span class="muted">載入出貨資料…</span></td></tr>');
  $main.after($row);
  $.getJSON(API, { action:'ships', key:key, months:$('#fMonths').val() }).done(function(r){
    if(!r.ok){ $row.find('td').text(r.error||'載入失敗'); return; }
    var D = r.detail||{matched:[],others:[]};
    function tbl(rows, kind){
      if(!rows.length) return '<div class="muted">（沒有）</div>';
      var h = '<table class="ft"><thead><tr><th>出貨單號</th><th>出貨日</th><th>規格</th><th>備註</th><th class="n">出貨量</th>'+(kind==='m'?'<th class="n">配到本單</th><th>依據</th>':'<th>歸屬</th><th>依據</th>')+'</tr></thead><tbody>';
      rows.forEach(function(x){
        h += '<tr><td>'+esc(x.is)+'</td><td>'+d(x.date)+'</td><td>'+esc(x.spec||'')+'</td><td class="muted">'+esc(x.note||'')+'</td><td class="n">'+x.qty+'</td>'+
             (kind==='m' ? '<td class="n"><b>'+(x.alloc||x.qty)+'</b></td><td>'+esc(x.basis)+'</td>' : '<td>'+esc(x.to||'')+'</td><td>'+esc(x.basis)+'</td>')+'</tr>';
      });
      return h+'</tbody></table>';
    }
    $row.find('td').html('<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(520px,1fr));gap:14px">'+
      '<div><b>本單比對到的出貨</b>'+tbl(D.matched,'m')+'</div>'+
      '<div><b>此料號其他出貨</b> <span class="muted">（歸屬其他訂單或尚未配對）</span>'+tbl(D.others,'o')+'</div></div>');
  }).fail(function(){ $row.find('td').text('載入失敗'); });
});

/* ===== 廠內製程計價設定（點 BOM 展開列裡的廠內製程標籤） ===== */
var INH = null;
var MK = null;
$(document).on('click','.mk-edit',function(e){
  e.stopPropagation();
  var $e = $(this); MK = { pno:+$e.data('pno')||0, fid:+$e.data('fid'), mid:String($e.data('mid')||''), picked:null };
  $('#mkTitle').text('更改廠商：'+$e.data('bom')+' 第'+$e.data('sn')+'站 '+$e.data('proc'));
  $('#mkCfg').toggle(IS_ADMIN); $('#mkInput').val($e.data('name')||''); $('#mkMsg').text(''); $('#mkMask').show();
  if(!MK.bound){ MK.bound = true; }
  setTimeout(function(){ $('#mkInput').focus().select(); }, 50);
});
(function(){
  var inited = false;
  $(document).on('focus','#mkInput',function(){
    if(inited || !window.EGVendorPicker) return; inited = true;
    EGVendorPicker.attach(this, { apiUrl:'../../src/store/VendorPicker_API.php',
      onSelect:function(row){ if(MK) MK.picked = row.maker_id_no; },
      onInput:function(){ if(MK) MK.picked = null; } });
  });
})();
$('#mkInh').on('click',function(){
  if(!MK) return;
  $.getJSON(API,{action:'inh_maker_get',pno:MK.pno}).done(function(r){
    if(r.ok && r.hit){ $('#mkInput').val(r.hit.maker_name); MK.picked = r.hit.maker_id_no; MK.nameShown = r.hit.maker_name; $('#mkMsg').text('已帶入廠內廠商：'+r.hit.maker_name).css('color','#2E8B57'); }
    else $('#mkMsg').text('尚未設定製程 '+MK.pno+' 的廠內廠商，請人工選擇'+(IS_ADMIN?'（可按「⚙ 設定」）':'，或請管理員設定')).css('color','#DD5138');
  });
});
var PROCS = [];
$('#mkCfg').on('click',function(){
  $.getJSON(API,{action:'inh_maker_get'}).done(function(r){
    if(!r.ok) return;
    PROCS = r.processes||[];
    var h='';
    (r.map||[]).forEach(function(e){ h += cfgRow(e.maker_name, e.maker_id_no, e.process_nos||[]); });
    $('#cfgRows').html(h || cfgRow('','',[]));
    $('#cfgMsg').text(''); $('#cfgMask').show();
  });
});
function procName(n){ var nm=''; PROCS.forEach(function(p){ if(+p.ProcessNo===+n) nm=p.ProcessName; }); return nm; }
function chipHtml(n){ return '<span class="cfg-chip" data-n="'+n+'" style="display:inline-block;background:#F7E0BD;border-radius:10px;padding:1px 8px;margin:2px 3px 2px 0">'+n+' '+esc(procName(n))+' <a class="cfg-chipx" style="cursor:pointer">✕</a></span>'; }
function cfgRow(name,mid,pns){
  return '<div class="cfg-row" style="display:flex;gap:6px;margin-bottom:8px;align-items:flex-start"><input class="form-control cfg-v" data-mid="'+esc(mid)+'" value="'+esc(name)+'" placeholder="廠商（搜尋後點選）" autocomplete="off" style="flex:1">'+
    '<div class="cfg-pbox" style="flex:1.3;position:relative"><div class="cfg-chips">'+(pns||[]).map(chipHtml).join('')+'</div><input class="form-control cfg-pin" placeholder="輸入製程編號或名稱，從清單選取" autocomplete="off"><div class="cfg-plist" style="display:none;background:#fff;border:1px solid #ccc;max-height:46vh;overflow:auto"></div></div>'+
    '<button class="btn btn-warm-o cfg-del" type="button">✕</button></div>';
}
$(document).on('input focus','.cfg-pin',function(){
  var $b=$(this).closest('.cfg-pbox'), kws=$.trim($(this).val()).toLowerCase().split(/\s+/).filter(Boolean), have={};
  $b.find('.cfg-chip').each(function(){ have[$(this).data('n')]=1; });
  var h=''; var n=0;
  PROCS.forEach(function(p){
    if(have[p.ProcessNo] || n>=40) return;
    var t=(p.ProcessNo+' '+p.ProcessName).toLowerCase();
    if(kws.every(function(k){ return t.indexOf(k)>=0; })){ n++; h+='<div class="cfg-popt" data-n="'+p.ProcessNo+'" style="padding:4px 8px;cursor:pointer">'+p.ProcessNo+' '+esc(p.ProcessName)+'</div>'; }
  });
  var bar=n?'<div style="padding:4px 8px;background:#FBF3E4;position:sticky;top:0;border-bottom:1px solid #e5d3b3"><a class="cfg-all" style="cursor:pointer;font-weight:bold">＋ 全選列出的 '+n+' 項</a><span class="muted" style="margin-left:10px">點選項目可連續多選</span></div>':'';
  $b.find('.cfg-plist').html(bar+(h||'<div class="muted" style="padding:4px 8px">沒有符合的製程</div>')).show();
  var $c=$b.find('.cfg-chips'); $c.find('.cfg-clr').remove();
  if($c.find('.cfg-chip').length>1) $c.append('<a class="cfg-clr" style="cursor:pointer;color:#DD5138;margin-left:6px">清除全部</a>');
});
$(document).on('mousedown','.cfg-popt',function(e){
  e.preventDefault(); var $b=$(this).closest('.cfg-pbox'); $b.find('.cfg-chips').append(chipHtml($(this).data('n')));
  $b.find('.cfg-pin').val('').trigger('input');
});
$(document).on('mousedown','.cfg-all',function(e){
  e.preventDefault(); var $b=$(this).closest('.cfg-pbox');
  $b.find('.cfg-popt').each(function(){ $b.find('.cfg-chips').append(chipHtml($(this).data('n'))); });
  $b.find('.cfg-pin').val('').trigger('input');
});
$(document).on('mousedown','.cfg-clr',function(e){
  e.preventDefault(); var $b=$(this).closest('.cfg-pbox'); $b.find('.cfg-chip').remove(); $b.find('.cfg-pin').trigger('input');
});
$(document).on('click','.cfg-chipx',function(){ var $b=$(this).closest('.cfg-pbox'); $(this).closest('.cfg-chip').remove(); if($b.find('.cfg-chip').length<2) $b.find('.cfg-clr').remove(); });
$(document).on('blur','.cfg-pin',function(){ var $l=$(this).closest('.cfg-pbox').find('.cfg-plist'); setTimeout(function(){ $l.hide(); },150); });
$(document).on('focus','.cfg-v',function(){
  if(this._pk || !window.EGVendorPicker) return; this._pk = 1; var $i = $(this), el=this;
  EGVendorPicker.attach(this,{apiUrl:'../../src/store/VendorPicker_API.php',onSelect:function(row){ $i.attr('data-mid',row.maker_id_no); setTimeout(function(){ el.value = row.maker_id || row.maker_id_all || row.maker_id_no; },0); },onInput:function(){ $i.attr('data-mid',''); }});
});
$(document).on('click','.cfg-del',function(){ $(this).closest('.cfg-row').remove(); });
$('#cfgAdd').on('click',function(){ $('#cfgRows').append(cfgRow('','',[])); });
$('#cfgSave').on('click',function(){
  var map=[], bad='';
  $('#cfgRows .cfg-row').each(function(){
    var mid=String($(this).find('.cfg-v').attr('data-mid')||''), nm=$.trim($(this).find('.cfg-v').val()), ps=[];
    $(this).find('.cfg-chip').each(function(){ ps.push($(this).data('n')); });
    if(!nm && !ps.length) return;
    if(!mid){ bad='「'+nm+'」要從清單點選廠商'; return; }
    map.push({maker_id_no:mid, process_nos:ps});
  });
  if(bad){ $('#cfgMsg').text(bad).css('color','#DD5138'); return; }
  $.post(API,{action:'inh_maker_save',csrf:CSRF,map:JSON.stringify(map)},function(r){
    if(!r.ok){ $('#cfgMsg').text(r.error||'失敗').css('color','#DD5138'); return; }
    $('#cfgMask').hide(); $('#mkMsg').text('已儲存設定').css('color','#2E8B57');
  },'json').fail(function(x){ var m='儲存失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} $('#cfgMsg').text(m).css('color','#DD5138'); });
});
$('#mkSave').on('click',function(){
  if(!MK) return;
  var txt = $.trim($('#mkInput').val()), mid;
  if(txt==='') mid = '';
  else if(MK.picked) mid = MK.picked;
  else if(txt===(MK.nameShown||'') ) mid = MK.mid;
  else { $('#mkMsg').text('請從清單點選廠商（不能只打字）').css('color','#DD5138'); return; }
  var $b = $(this).prop('disabled',true);
  $.post(API,{action:'set_maker',csrf:CSRF,fid:MK.fid,maker_id_no:mid},function(r){
    $b.prop('disabled',false);
    if(!r.ok){ $('#mkMsg').text(r.error||'失敗').css('color','#DD5138'); return; }
    $('#mkMask').hide(); reloadKeep();
  },'json').fail(function(x){ $b.prop('disabled',false); var m='儲存失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} $('#mkMsg').text(m).css('color','#DD5138'); });
});
$(document).on('click','.chip.inh',function(e){
  e.stopPropagation();
  var d0 = $(this).data();
  $('#inhMsg').text(''); $('#inhBody').html('<span class="muted">載入中…</span>'); $('#inhMask').show();
  $.getJSON(API, { action:'inh_get', part_id:d0.pid, part:d0.part, pno:d0.pno, qty:d0.qty }).done(function(r){
    if(!r.ok){ $('#inhBody').text(r.error||'載入失敗'); return; }
    INH = { r:r, pid:d0.pid, part:d0.part, pno:d0.pno, qty:d0.qty };
    renderInh();
  }).fail(function(x){ var m='載入失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} $('#inhBody').text(m); });
});
function renderInh(){
  var r = INH.r, st = r.stat||{}, h = '';
  $('#inhTitle').text('廠內製程計價：'+INH.part+'　'+(r.process||''));
  h += '<div style="margin-bottom:8px">目前估價：'+(r.current ? '<b>'+(r.current.unit!=null?money(r.current.unit)+' 元/顆':'依 BOM 內單價換算')+'</b> <span class="muted">（'+((r.current.src==='default'||r.current.src==='rule') ? '<a href="#" class="inh-src" data-scope="'+(r.current.src==='default'?'default':'part')+'" title="點一下開啟這個設定修改">'+esc(r.current.note)+' ✎</a>' : esc(r.current.note))+'）</span>' : '<span class="muted">尚未計價（沒有設定、也沒有數量相近的外包舊價）</span>')+'</div>';
  // 報工
  h += '<div style="font-weight:700;margin:6px 0 4px">此料號相同製程大類的報工資料（件/小時＝報工數量 ÷ 加工時數；極值以 IQR 自動剔除，不納入平均）</div>';
  if(!(r.reports||[]).length) h += '<div class="muted">沒有此料號同製程大類的報工資料。</div>';
  else {
    h += '<div style="max-height:190px;overflow:auto;border:1px solid var(--line)"><table class="ft"><thead><tr><th>日期</th><th>製令</th><th>製程</th><th class="n">數量</th><th class="n">加工時數</th><th class="n">架機時數</th><th class="n">件/小時</th><th>判定</th></tr></thead><tbody>';
    r.reports.forEach(function(x){
      h += '<tr'+(x.out?' style="color:var(--muted);text-decoration:line-through"':'')+'><td>'+d(x.date)+'</td><td>'+esc(x.bom)+'</td><td>'+esc(x.process)+'</td><td class="n">'+x.qty+'</td><td class="n">'+x.hours+'</td><td class="n">'+(x.setup||'')+'</td><td class="n">'+x.pph+'</td><td>'+(x.out?'極值（剔除）':'採用')+'</td></tr>';
    });
    h += '</tbody></table></div>';
    h += '<div style="margin-top:4px">共 '+st.n+' 筆，採用 '+st.used+' 筆，去極值後平均 <b>'+(st.pph!=null?st.pph:'—')+' 件/小時</b>'+(st.lo!=null?'　<span class="muted">（合理範圍 '+st.lo+' ～ '+st.hi+'）</span>':'<span class="muted">（資料少於 4 筆，不剔除極值）</span>')+'</div>';
  }
  // 舊價
  h += '<div style="font-weight:700;margin:12px 0 4px">同料號同製程的外包舊價（數量 0.5～2 倍會自動代入）</div>';
  if(!(r.old||[]).length) h += '<div class="muted">沒有外包舊價。</div>';
  else { h += '<table class="ft"><thead><tr><th>日期</th><th>製令</th><th>廠商</th><th class="n">數量</th><th class="n">單價</th></tr></thead><tbody>';
    r.old.forEach(function(o){ var near = INH.qty>0 && o.qty>=INH.qty*0.5 && o.qty<=INH.qty*2;
      h += '<tr'+(near?' style="background:#FFF3DC"':'')+'><td>'+d(o.date)+'</td><td>'+esc(o.bom)+'</td><td>'+esc(o.maker)+'</td><td class="n">'+o.qty+(near?' ✓':'')+'</td><td class="n">'+money(o.unit)+'</td></tr>'; });
    h += '</tbody></table>'; }
  // 設定
  var gf = r.gear_fields||{}, gv = r.gear||{};
  var gearOpts = ''; Object.keys(gf).forEach(function(k){ gearOpts += '<option value="'+k+'">'+gf[k]+(gv[k]!=null?'（此料號 '+Math.round(gv[k]*100)/100+'）':'（無資料）')+'</option>'; });
  h += '<div style="font-weight:700;margin:14px 0 4px">設定單價</div>'+(r.rule_default ? '<div class="muted" style="margin-bottom:6px">此製程已有「所有料號的預設」設定；兩者都有時<b>以此製程預設為準</b>，只用於此料號的單價會在預設被刪除或算不出來時才生效。</div>' : '')+'<div class="filters" style="margin-bottom:4px">'+
    '<label style="margin:0"><input type="radio" name="inhScope" value="part" '+(INH.pid>0?'checked':'disabled')+'> 只用於此料號</label>'+
    '<label style="margin:0"><input type="radio" name="inhScope" value="default" '+(INH.pid>0?'':'checked')+'> 此製程所有料號的預設</label>'+
    '<select id="inhMode" class="form-control"><option value="fixed">固定單價（元/顆）</option><option value="hourly">時薪 × 每顆加工分鐘</option><option value="gear">依齒輪資料：基本價 ＋ 係數 × 欄位</option><option value="mult">BOM 內某製程大類單價 × 倍數</option><option value="tag">此料號標籤（數量×尺寸）× 倍數</option><option value="tags">多個標籤各自倍數（此料號有哪個就算哪個）</option></select></div>'+
    '<div class="filters" id="inhFields" style="margin-bottom:4px"></div>'+
    '<div class="filters"><input id="inhNote" class="form-control" placeholder="備註（選填）" style="width:320px"></div>'+
    '<div id="inhCalc" style="padding:8px 10px;background:#FFF3DC;border:1px solid var(--amber);border-radius:6px"></div>';
  $('#inhBody').html(h);
  function loadRule(){
    var scope = $('input[name=inhScope]:checked').val(); var rule = scope==='default' ? r.rule_default : r.rule_part;
    $('#inhMode').val(rule ? rule.mode : 'fixed'); fields(rule); $('#inhNote').val(rule ? (rule.note||'') : ''); $('#inhDel').toggle(!!rule); calc();
  }
  function fields(rule){
    var m = $('#inhMode').val(), v = rule||{}, f = '';
    if(m==='fixed') f = '單價 <input id="inhUnit" class="form-control" style="width:110px" value="'+(v.unit_price!=null?parseFloat(v.unit_price):'')+'"> 元/顆';
    if(m==='hourly') f = '時薪 <input id="inhHr" class="form-control" style="width:100px" value="'+(v.hourly_rate!=null?parseFloat(v.hourly_rate):'')+'"> 元/小時　每顆 <input id="inhMin" class="form-control" style="width:90px" value="'+(v.minutes_per_pc!=null?parseFloat(v.minutes_per_pc):'')+'"> 分鐘 <button type="button" class="btn btn-xs btn-warm-o" id="inhUsePph">用報工件/小時帶入</button>';
    if(m==='gear') f = '基本價 <input id="inhGb" class="form-control" style="width:90px" value="'+(v.gear_base!=null?parseFloat(v.gear_base):'')+'"> ＋ 係數 <input id="inhGc" class="form-control" style="width:90px" value="'+(v.gear_coef!=null?parseFloat(v.gear_coef):'')+'"> × <select id="inhGf" class="form-control">'+gearOpts+'</select>';
    if(m==='mult'){ var to=''; (r.types||[]).forEach(function(t){ to += '<option value="'+t.id+'">'+esc(t.name)+'</option>'; });
      f = '同一張 BOM 內「<select id="inhMt" class="form-control">'+to+'</select>」製程大類的單價 × <input id="inhMk" class="form-control" style="width:90px" value="'+(v.gear_coef!=null?parseFloat(v.gear_coef):'')+'"> 倍'; }
    if(m==='tag'){ var to2=''; (r.tags||[]).forEach(function(t){ if(t.sum==null && t.key!==v.gear_field) return; to2 += '<option value="'+t.key+'">'+esc(t.name)+(t.sum!=null?'（此料號 '+t.sum+'）':'（此料號無）')+'</option>'; });
      if(!to2) { f = '<span class="muted">此料號沒有可用的標籤（鍵、中心牙孔、孔加工、零件等不顯示於前端的標籤）。</span>'; } else
      f = '標籤 <select id="inhTg" class="form-control" style="max-width:320px">'+to2+'</select> 的「數量×尺寸」合計 × <input id="inhTk" class="form-control" style="width:90px" value="'+(v.gear_coef!=null?parseFloat(v.gear_coef):'')+'"> 倍'; }
    if(m==='tags'){
      var list = []; try{ list = JSON.parse(v.tags_json||'[]'); }catch(e){}
      if(!list.length) list = [{key:'',k:''}];
      f = '基本價 <input id="inhTb" class="form-control" style="width:90px" value="'+(v.gear_base!=null?parseFloat(v.gear_base):'')+'"> 元　<span class="muted">＋ 下列標籤（此料號有的才計入，沒有的略過）：</span><div id="inhTgList" style="margin-top:6px">';
      list.forEach(function(e){ f += tagRow(e); });
      f += '</div><button class="btn btn-warm-o" id="inhTgAdd" type="button" style="margin-top:4px">＋ 新增標籤</button>';
    }
    $('#inhFields').html(f); if(m==='tag' && v.gear_field) $('#inhTg').val(v.gear_field); if(m==='mult' && v.gear_field) $('#inhMt').val(v.gear_field); if(m==='gear' && v.gear_field) $('#inhGf').val(v.gear_field);
  }
  function tagRow(e){
    var to = '<option value="">（選擇標籤）</option>'; (r.tags||[]).forEach(function(t){ to += '<option value="'+t.key+'"'+(t.key===e.key?' selected':'')+'>'+esc(t.name)+(t.sum!=null?'（此料號 '+t.sum+'）':'（此料號無）')+'</option>'; });
    return '<div class="inh-tgrow" style="display:flex;gap:6px;align-items:center;margin-bottom:4px"><select class="form-control inh-tg" style="max-width:340px">'+to+'</select> 的「數量×尺寸」合計 × <input class="form-control inh-tk" style="width:90px" value="'+(e.k!==''&&e.k!=null?parseFloat(e.k):'')+'"> 倍 <button class="btn btn-warm-o inh-tgdel" type="button">✕</button></div>';
  }
  function tagsList(){ var o=[]; $('#inhTgList .inh-tgrow').each(function(){ var k=$(this).find('.inh-tg').val(), c=$(this).find('.inh-tk').val(); if(k||c) o.push({key:k,k:c}); }); return o; }
  window.inhTagsList = tagsList;
  $('#inhBody').on('click','#inhTgAdd',function(){ $('#inhTgList').append(tagRow({key:'',k:''})); }).on('click','.inh-tgdel',function(){ $(this).closest('.inh-tgrow').remove(); calc(); });
  function unit(){
    var m = $('#inhMode').val(), n = function(id){ var x = parseFloat($(id).val()); return isNaN(x) ? null : x; };
    if(m==='fixed') return n('#inhUnit');
    if(m==='hourly'){ var a=n('#inhHr'), b=n('#inhMin'); return (a==null||b==null) ? null : a*b/60; }
    if(m==='mult') return null;
    if(m==='tags'){ var tot=n('#inhTb')||0, any=false; tagsList().forEach(function(e){ var tt=null; (r.tags||[]).forEach(function(t){ if(t.key===e.key) tt=t; }); var c=parseFloat(e.k); if(tt && tt.sum!=null && !isNaN(c)){ any=true; tot+=c*tt.sum; } }); return any ? tot : null; }
    if(m==='tag'){ var tk=n('#inhTk'), tt=null; (r.tags||[]).forEach(function(t){ if(t.key===$('#inhTg').val()) tt=t; }); return (tk==null || !tt || tt.sum==null) ? null : tk*tt.sum; }
    var gb=n('#inhGb')||0, gc=n('#inhGc')||0, val=gv[$('#inhGf').val()];
    return val==null ? null : gb + gc*val;
  }
  function calc(){
    var u = unit(), pph = st.pph, h = '';
    if($('#inhMode').val()==='mult'){ var k=parseFloat($('#inhMk').val()); h = isNaN(k)||k<=0 ? '<span class="muted">請選擇製程大類並輸入倍數。</span>' : '單價＝同一張 BOM 內「'+esc($('#inhMt option:selected').text())+'」製程的單價合計 × <b>'+k+'</b>（每張訂單依各自 BOM 的實際單價即時算出；BOM 內找不到該大類單價就標「未計價」）'; $('#inhCalc').html(h); return; }
    if(u==null){ var tg=null; (r.tags||[]).forEach(function(t){ if(t.key===$('#inhTg').val()) tg=t; }); h = ($('#inhMode').val()==='tag' && tg && tg.sum==null) ? '<span class="muted">此料號沒有這個標籤，無法計算。</span>' : '<span class="muted">請輸入設定值。</span>'; }
    else { h = '單價 <b>'+(Math.round(u*100)/100)+'</b> 元/顆';
      if(INH.qty>0) h += '　× 訂單數量 '+INH.qty+' ＝ <b>'+money(u*INH.qty)+'</b> 元';
      if(pph) h += '<br>依去極值報工 '+pph+' 件/小時，約等於每小時加工金額 <b>'+money(u*pph)+'</b> 元　<span class="muted">（請對照機台時薪／外包行情判斷是否合理）</span>';
      else h += '<br><span class="muted">沒有可用的報工資料，無法換算每小時加工金額。</span>'; }
    $('#inhCalc').html(h);
  }
  $('#inhBody').off('input change click', '.ihm-x');
  $('#inhBody').on('change','input[name=inhScope]',loadRule).on('change','#inhMode',function(){ fields(null); calc(); })
    .on('input change','#inhFields input,#inhFields select',calc)
    .on('click','#inhUsePph',function(){ if(st.pph){ $('#inhMin').val(Math.round(60/st.pph*100)/100); calc(); } });
  $('#inhBody').off('click','.inh-src').on('click','.inh-src',function(e){      // 點「目前估價」的來源＝切到該設定直接修改
    e.preventDefault();
    var $rd = $('input[name=inhScope][value='+$(this).data('scope')+']');
    if($rd.prop('disabled')) return;
    $rd.prop('checked',true).trigger('change');
    $('#inhMode')[0].scrollIntoView({block:'center'});
  });
  loadRule();
}
function inhPost(action){
  var scope = $('input[name=inhScope]:checked').val(), m = $('#inhMode').val();
  var data = { action:action, csrf:CSRF, scope:scope, part_id:INH.pid, pno:INH.pno, mode:m, note:$('#inhNote').val(),
    unit_price:$('#inhUnit').val(), hourly_rate:$('#inhHr').val(), minutes_per_pc:$('#inhMin').val(), gear_base:(m==='tags' ? $('#inhTb').val() : $('#inhGb').val()), tags:(m==='tags' ? JSON.stringify(window.inhTagsList()) : ''), gear_coef:(m==='mult' ? $('#inhMk').val() : m==='tag' ? $('#inhTk').val() : $('#inhGc').val()), gear_field:(m==='mult' ? $('#inhMt').val() : m==='tag' ? $('#inhTg').val() : $('#inhGf').val()) };
  $('#inhMsg').text('儲存中…');
  $.post(API, data, null, 'json').done(function(r){
    if(!r.ok){ $('#inhMsg').text(r.error||'失敗'); return; }
    $('#inhMask').hide(); reloadKeep();      // 成本快取已作廢，重新載入
  }).fail(function(x){ var m2='失敗'; try{ m2=JSON.parse(x.responseText).error||m2; }catch(e){} $('#inhMsg').text(m2); });
}
$('#inhSave').on('click', function(){ inhPost('inh_save'); });
$('#inhDel').on('click', function(){ if(confirm('確定刪除這個設定？')) inhPost('inh_del'); });
function kpi(t,v,cls,extra){ return '<div class="kpi '+(extra||'')+'" '+(cls||'')+'><div class="t">'+t+'</div><div class="v">'+v+'</div></div>'; }

function render(){
  if(!CUR) return;
  $('#pgInfo').text('共 '+CUR.total+' 筆，第 '+CUR.page+' / '+CUR.pages+' 頁');
  $('#pgPrev').prop('disabled', CUR.page<=1); $('#pgNext').prop('disabled', CUR.page>=CUR.pages);
  TAGOPTS = CUR.tag_opts || [];
  renderTagBar();
  renderInsights();
  if(tab==='track') renderTrack(CUR.rows); else renderCost(CUR.rows);
}
function renderInsights(){
  var I = (tab==='cost' && CUR && CUR.insights) ? CUR.insights : [];
  if(!I.length){ $('#insights').empty(); return; }
  var h = '<details class="ins" open><summary>系統判定建議（規則式自動判定，共 '+I.length+' 項；點項目＝以該料號篩選）</summary>';
  I.forEach(function(x){
    h += '<div class="it" data-part="'+esc(x.part)+'" style="cursor:pointer"><span class="lv lv'+x.lv+'">'+esc(x.title)+'</span><div><b>'+esc(x.part)+'</b> <span class="muted">'+esc(x.process||'')+'　'+esc(x.client||'')+'</span><br>'+esc(x.text)+' <span class="muted">→ '+esc(x.advice)+'</span></div></div>';
  });
  $('#insights').html(h+'</details>');
}
$(document).on('click','.ins .it',function(){ $('#fKw').val($(this).data('part')); reload(); });
function renderTagBar(){
  var h = '';
  if(TAGOPTS.length || Object.keys(TAGS).length){
    h = '<span class="lbl">訂單標籤（可複選）：</span>';
    var seen = {};
    TAGOPTS.forEach(function(t){ seen[t.key]=1; h += '<span class="tchip'+(TAGS[t.key]?' on':'')+'" data-k="'+esc(t.key)+'">'+esc(t.label)+' ('+t.n+')</span>'; });
    Object.keys(TAGS).forEach(function(k){ if(!seen[k]) h += '<span class="tchip on" data-k="'+esc(k)+'">'+esc(TAGS[k])+' (0)</span>'; });
    if(Object.keys(TAGS).length) h += '<a href="#" id="tagClear" class="muted">清除標籤</a>';
  }
  $('#tagBar').html(h);
}
function toggleTag(k, label){ if(TAGS[k]) delete TAGS[k]; else TAGS[k] = label; reload(); }
$(document).on('click','.tchip',function(){ var k=$(this).data('k'); toggleTag(k, $(this).text().replace(/ \(\d+\)$/,'')); });
$(document).on('click','.otag',function(e){ e.stopPropagation(); toggleTag($(this).data('k'), $(this).data('l')); });
$(document).on('click','#tagClear',function(e){ e.preventDefault(); TAGS = {}; reload(); });


function stHtml(g){
  var c = g.status==='done'?'done':(g.status==='confirm'?'confirm':(g.status==='part'?'part':'none'));
  var h = '<span class="st '+c+'">'+esc(g.status_text)+'</span>';
  if(g.late_days>0) h += ' <span class="st late">逾期 '+g.late_days+' 天</span>';
  return h;
}
function memberRows(g){
  var h='';
  (g.members||[]).forEach(function(m,mi){
    m.key = g.key+'#'+mi;
    var pr = m.has_cost ? money(m.profit) : '<span class="muted">查無成本</span>', rt = m.has_cost ? pct(m.rate) : '—';
    if(m.no_price){ pr='<span class="muted">未開價</span>'; rt='—'; }
    var dim = (m.final && !(m.missing>0)) ? '' : ' style="color:var(--muted)"';
    var outc = outCell(m), inhc = inhCell(m);
    h += '<tr class="sub" style="display:none;background:#FFF8EA" data-for="'+esc(g.key)+'" data-mkey="'+esc(m.key)+'"><td><span class="muted">↳ 合併成員</span></td>'+
      '<td>'+pn(m)+(m.process?'<br><span class="muted">'+esc(m.process)+'</span>':'')+'</td><td class="n">'+m.qty+'</td><td class="n">'+mu(m.rev, m.qty)+'</td><td class="n">'+mu(m.mat, m.qty)+'</td>'+
      '<td class="n">'+outc+'</td><td class="n">'+inhc+'</td><td class="n">'+mu(m.cost, m.qty)+'</td><td class="n"'+dim+'><b>'+pr+'</b></td><td class="n"'+dim+'><b>'+rt+'</b></td><td></td></tr>';
  });
  return h + '';
}
function linesHtml(g, cols){
  if(g.merged_set && cols===11) return memberRows(g);
  if(!g.lines || g.lines.length<2) return '';
  var h = '';
  g.lines.forEach(function(l){
    h += '<tr class="sub" style="display:none" data-for="'+esc(g.key)+'"><td colspan="'+cols+'">↳ '+(g.merged_set?'合併成員：':'同單同料號的其中一筆訂單明細：')+esc(l.process||'（未填製程）')+(g.merged_set?' <a class="bomv" data-key="'+esc(g.key)+'">看BOM製程（可設定廠商）</a>':'')+
         '　數量 '+l.qty+'　'+(l.price>0?('單價 '+money(l.price)+'　小計 '+money(l.rev)):'<span style="color:var(--coral)">未開價</span>')+'</td></tr>';
  });
  return h;
}
function toggleSub(e){ var k=$(e.currentTarget).data('key'); var $s=$('tr.sub').filter(function(){return $(this).data('for')===k;}); if($s.first().is(':visible')) $('tr.bomrow').filter(function(){return $(this).data('parent')===k;}).remove(); $s.toggle(); }

function renderTrack(slice){
  $('#tbl thead').html('<tr><th>訂單號／客戶</th><th>料號</th><th>製程</th><th class="n">訂量</th><th class="n">已出</th><th class="n">未出</th><th>交期</th><th>狀態</th><th>比對依據／說明</th></tr>');
  var h = '';
  slice.forEach(function(g){
    h += '<tr class="main" data-key="'+esc(g.key)+'"><td><b>'+esc(g.oo)+'</b><br><span class="muted">'+esc(g.client)+((g.c_order && g.c_order.toUpperCase()!=='NA')?'　'+esc(g.c_order):'')+'</span></td>'+
      '<td>'+pn(g)+tagsHtml(g)+'</td><td>'+esc(g.process)+'</td><td class="n">'+g.qty+'</td><td class="n">'+g.shipped+'</td><td class="n"><b>'+g.left+'</b></td>'+
      '<td>'+d(g.dd)+'</td><td>'+stHtml(g)+'</td><td class="muted">'+esc(g.note)+'<br><a class="shipv" data-key="'+esc(g.key)+'">看出貨（本單比對／同料號其他）</a></td></tr>' + linesHtml(g, 9);
  });
  $('#tbl tbody').html(h || '<tr><td colspan="9" class="muted" style="text-align:center;padding:20px">沒有符合的資料</td></tr>');
  $('#tbl tr.main').off('click').on('click', toggleSub);
  var s = SUM||{};
  $('#kpis').html(kpi('未出齊訂單', s.open||0) + kpi('已逾期', '<span style="color:var(--coral)">'+(s.late||0)+'</span>') +
    kpi('待確認（製程可能配錯）', '<span style="color:var(--amber-d)">'+(s.confirm||0)+'</span>') + kpi('7 天內到期', s.soon||0));
  $('#noteBox').html('<b>比對規則：</b>出貨單以「同料號、先來先扣」自動配到訂單（已綁定的優先採用），只在畫面計算、不寫入資料。'+
    '同單同料號多筆明細（製程分開計價）自動合併成一份，件數不重複計算。<br><b>參考：</b>有 '+(s.unmatched_ship||0)+
    ' 筆出貨沒有對到任何未出訂單（多半是查詢期間以前的舊訂單，或訂單尚未建立）。');
}

function renderCost(slice){
  var part = $('#fView').val()==='part';
  if(part){
    $('#tbl thead').html('<tr><th>料號</th><th>製程</th><th>客戶</th><th class="n">訂單數</th><th class="n">數量</th><th class="n">訂單金額</th><th class="n">材料(實)</th><th class="n">外發加工(實)</th><th class="n">廠內加工(估)</th><th class="n">毛利</th><th class="n">毛利率</th></tr>');
    var h='';
    slice.forEach(function(a){
      h += '<tr><td><span class="pnx" data-part="'+esc(a.part)+'" title="快速點兩下＝以此料號篩選">'+esc(a.part)+'</span></td><td>'+esc(a.process)+'</td><td>'+esc(a.client)+'</td><td class="n">'+a.n+'</td><td class="n">'+a.qty+'</td><td class="n">'+mu(a.rev,a.qty)+
        '</td><td class="n">'+mu(a.mat,a.qty)+'</td><td class="n">'+mu(a.out,a.qty)+'</td><td class="n">'+mu(a.inh,a.qty)+'</td><td class="n"><b>'+money(a.profit)+'</b></td><td class="n"><b>'+pct(a.rate)+'</b></td></tr>';
    });
    $('#tbl tbody').html(h || '<tr><td colspan="11" class="muted" style="text-align:center;padding:20px">沒有符合的資料</td></tr>');
  } else {
    $('#tbl thead').html('<tr><th>訂單號／客戶</th><th>料號／製程</th><th class="n">數量</th><th class="n">訂單金額</th><th class="n">材料(實)</th><th class="n">外發加工(實)</th><th class="n">廠內加工(估)</th><th class="n">成本合計</th><th class="n">毛利</th><th class="n">毛利率</th><th>狀態</th></tr>');
    var h2='';
    slice.forEach(function(g){
      var pr = g.has_cost ? money(g.profit) : '<span class="muted">查無成本</span>';
      var rt = g.has_cost ? pct(g.rate) : '—';
      if(g.no_price){ pr = '<span class="muted">未開價</span>'; rt='—'; }
      var dim = (g.final && !(g.missing>0)) ? '' : ' style="color:var(--muted)"';
      if(g.has_cost && g.missing>0) rt += '<br><span class="muted" style="font-weight:400">成本不完整</span>';
      h2 += '<tr class="main" data-key="'+esc(g.key)+'"><td><b>'+esc(g.oo)+'</b><br><span class="muted">'+esc(g.client)+'</span></td>'+
        '<td>'+(g.merged_set?'<b>'+esc(g.part)+'</b><br><span class="muted">'+esc(g.note)+'</span>':pn(g)+'<br><span class="muted">'+esc(g.process)+'</span>')+tagsHtml(g)+'</td><td class="n">'+g.qty+'</td><td class="n">'+mu(g.rev, g.qty)+
        '</td><td class="n">'+mu(g.mat, g.qty)+'</td><td class="n outc" data-key="'+esc(g.key)+'">'+outCell(g)+'</td><td class="n">'+inhCell(g)+'</td><td class="n">'+mu(g.cost, g.qty)+
        '</td><td class="n"'+dim+'><b>'+pr+'</b></td><td class="n"'+dim+'><b>'+rt+'</b></td><td>'+stHtml(g)+(g.final?'':'<br><span class="muted">進行中，成本未齊</span>')+''+(g.merged_set?'':'<br><a class="shipv" data-key="'+esc(g.key)+'">看出貨</a>')+'</td></tr>'+linesHtml(g,11);
    });
    $('#tbl tbody').html(h2 || '<tr><td colspan="11" class="muted" style="text-align:center;padding:20px">沒有符合的資料</td></tr>');
    $('#tbl tr.main').off('click').on('click', toggleSub);
  }
  var s = SUM||{};
  $('#kpis').html(kpi('已出齊訂單金額', money(s.rev)) + kpi('外部成本（材料＋外發）', money((s.mat||0)+(s.out||0))) + kpi('廠內加工（估算）', money(s.inh)) +
    kpi('毛利（含廠內估算）', money(s.profit)) + kpi('毛利率（含廠內估算）', pct(s.rate)) + kpi('計入訂單數', (s.n_done||0)) + kpi('有無金額製程的訂單', '<span style="color:var(--coral)">'+(s.n_missing||0)+'</span>'));
  $('#noteBox').html('<b>怎麼算：</b>成本＝材料（製程為「材料／廠商代料」的移轉憑單）＋外發加工（其餘外部廠商的移轉憑單）。<b>廠內加工(估)</b>＝設定單價、或同料號同製程數量相近的外包舊價自動代入（標「自動」），都沒有的標「未計價」不當 0 元；點 BOM 展開列裡的廠內製程可設定單價。<br>'+
    '<b>相同料號不同製程：</b>每一列都以「訂單號＋料號」為單位，訂單金額與成本在同一列內加總，不同製程的價格與成本不會互相混算；要看單一製程的平均請切換「依料號＋製程彙總」。<br>'+
    '<b>注意：</b>只有「已出齊／結案」的訂單毛利才算數，進行中的成本還沒齊（灰字）。另有 '+(s.unattr||0)+' 筆憑單（金額 '+money(s.unattr_amt)+'）找不到對應訂單，未計入。');
}

$('#btnCsv').on('click', function(){
  $('#loadMsg').text('匯出中…');
  $.getJSON(API, params(1, 0)).done(function(r){ $('#loadMsg').text(''); if(r.ok) doCsv(r.rows); });
});
function doCsv(rows){
  if(!rows.length){ return; }
  var head, lines;
  if(tab==='track'){
    head = ['訂單號','客戶','料號','製程','訂量','已出','未出','交期','狀態','逾期天數','說明'];
    lines = rows.map(function(g){ return [g.oo,g.client,g.part,g.process,g.qty,g.shipped,g.left,g.dd,g.status_text,g.late_days,g.note]; });
  } else if($('#fView').val()==='part'){
    head = ['料號','製程','客戶','訂單數','數量','訂單金額','材料','外發加工','廠內加工(估)','毛利','毛利率%'];
    lines = rows.map(function(a){ return [a.part,a.process,a.client,a.n,a.qty,Math.round(a.rev),Math.round(a.mat),Math.round(a.out),Math.round(a.inh||0),Math.round(a.profit),a.rate==null?'':a.rate.toFixed(1)]; });
  } else {
    head = ['訂單號','客戶','料號','製程','數量','訂單金額','材料','外發加工','廠內加工(估)','成本','毛利','毛利率%','狀態'];
    lines = rows.map(function(g){ return [g.oo,g.client,g.part,g.process,g.qty,Math.round(g.rev),g.mat,g.out,g.inh||0,g.cost,g.profit==null?'':g.profit,g.rate==null?'':g.rate,g.status_text]; });
  }
  var csv = '﻿' + [head].concat(lines).map(function(r){ return r.map(function(c){ c = String(c==null?'':c).replace(/"/g,'""'); return '"'+c+'"'; }).join(','); }).join('\r\n');
  var a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([csv], {type:'text/csv;charset=utf-8'}));
  a.download = (tab==='track'?'未交訂單追蹤':'成本與毛利概估')+'.csv'; document.body.appendChild(a); a.click(); a.remove();
}
$('#fStatus').show();
reload();
</script>
<?php endif; ?>
</body>
</html>
