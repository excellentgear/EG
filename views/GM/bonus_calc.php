<?php
/**
 * 獎金制度試算 — 2026-12-22 建立（使用者交辦，規格書「獎金制度計算邏輯規格書」）
 *
 * 營業額（訂單金額／出貨金額、單一／全製分類）、外包金額（製程移轉單）、各製程報工率與品管未檢驗率、
 * 各單位人員與機台操作，全部由系統撈實際資料帶入；系統撈不到的單位／人員由使用者自行設定。
 * 公式在本檔 JS 的 compute()（逐條對應規格書，拉桿改了立刻重算）；取數唯一實作在
 * src/common/bonus_calc_lib.php，資料端點 src/store/BonusCalc_API.php。
 * 權限：module='bonus_calc'  bonus_view 檢視／bonus_admin 修改設定。獎金含個人金額，後端同樣擋。
 */
ini_set('session.gc_maxlifetime', 43200);
session_set_cookie_params(43200);
session_start();
if (!isset($_SESSION['userName'])) {
    $_SESSION['lastpage'] = "../../views/GM/bonus_calc.php";
    header("Location:../../index.php");
    exit;
}
include_once '../../src/common/_config.php';
include_once '../../src/common/DBConnection.php';
include_once '../../src/common/role_features_helper.php';

$db  = (new DBConnection())->getPDO();
$uid = (int)($_SESSION['id'] ?? 0);
$feat     = rf_load_user_features_all($db, $uid);
$isAdmin  = in_array('all', $feat, true);
$canAdmin = $isAdmin || in_array('bonus_admin', $feat, true);
$canView  = $canAdmin || in_array('bonus_view', $feat, true);
$roleLabel = $isAdmin ? '管理員' : ($canAdmin ? '獎金試算（可設定）' : ($canView ? '獎金試算（檢視）' : '無權限'));
$defFrom = date('Y-m-01', strtotime('first day of last month'));
$defTo   = date('Y-m-t', strtotime('first day of last month'));
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>獎金制度試算</title>
<link href="../../resource/css/bootstrap.css" rel="stylesheet">
<link href="../../resource/css/font-awesome.css" rel="stylesheet">
<link href="../../resource/css/nprogress.css" rel="stylesheet">
<link href="../../resource/css/custom.css" rel="stylesheet">
<style>
:root { --amber:#D98A33; --amber-d:#8A5A2B; --sand:#F7E0BD; --cream:#FFF7E8; --coral:#DD5138; --brown:#5b3a1e; --line:#E8D2AE; --ok:#8A6A1E; }
#sidebar-menu { visibility: hidden; }
.right_col { color: var(--brown); }
.right_col .page-title { margin:8px 0 4px; overflow:hidden; clear:both; display:flex; align-items:center; gap:10px; flex-wrap:wrap; }
.right_col .page-title h3 { margin:0; font-size:22px; font-weight:700; color:var(--brown); }
.page-help-btn { margin-left:auto; background:var(--amber); color:#fff; border:0; border-radius:6px; padding:6px 14px; font-weight:600; }
.page-help-btn:hover { background:var(--amber-d); }
.bc-role { font-size:12px; background:var(--sand); border-radius:10px; padding:2px 10px; }
.bc-bar { background:#fff; border:1px solid var(--line); border-radius:10px; padding:10px 12px; margin:8px 0; display:flex; gap:10px 14px; flex-wrap:wrap; align-items:flex-end; }
.bc-bar label { display:block; font-size:12px; color:var(--amber-d); margin:0 0 2px; font-weight:600; }
.bc-bar input, .bc-bar select, .bc-in { border:1px solid var(--line); border-radius:6px; padding:5px 8px; background:#fff; color:var(--brown); font-size:13px; min-width:0; }
.bc-btn { border:0; border-radius:6px; padding:7px 14px; font-weight:600; cursor:pointer; background:var(--sand); color:var(--brown); }
.bc-btn.pri { background:var(--amber); color:#fff; }
.bc-btn.danger { background:var(--coral); color:#fff; }
.bc-btn.sm { padding:3px 9px; font-size:12px; }
.bc-btn:disabled { opacity:.5; cursor:not-allowed; }
.kpis { display:grid; grid-template-columns:repeat(5,minmax(0,1fr)); gap:10px; margin:8px 0; }
.kpi { background:#fff; border:1px solid var(--line); border-radius:10px; padding:12px 14px; }
.kpi .t { font-size:12px; color:var(--amber-d); font-weight:600; }
.kpi .v { font-size:24px; font-weight:800; margin-top:4px; line-height:1.2; }
.kpi .s { font-size:12px; color:#8a7355; margin-top:2px; }
.kpi.dark { background:var(--brown); color:#fff; border-color:var(--brown); } .kpi.dark .t,.kpi.dark .s { color:#F7E0BD; }
.kpi.warn { background:var(--cream); border-color:var(--amber); } .kpi.warn .v { color:var(--coral); }
.kpi.good { background:var(--amber); color:#fff; border-color:var(--amber); } .kpi.good .t,.kpi.good .s { color:#FFF3DC; }
.notes { background:var(--cream); border:1px solid var(--line); border-left:4px solid var(--amber); border-radius:6px; padding:8px 12px; font-size:13px; margin:8px 0; }
.notes b { color:var(--coral); }
.notes ul { margin:4px 0 0 18px; padding:0; }
.grid2 { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:12px; }
.card { background:#fff; border:1px solid var(--line); border-radius:12px; padding:14px 16px; margin:8px 0; }
.card.single { border-top:4px solid var(--amber); } .card.full { border-top:4px solid var(--coral); }
.card h4 { margin:0 0 10px; font-size:16px; font-weight:700; display:flex; align-items:center; gap:8px; }
.card h4 .pill { margin-left:auto; font-size:12px; background:var(--sand); border-radius:10px; padding:2px 10px; font-weight:600; }
.row2 { display:flex; align-items:center; gap:8px; margin:8px 0; flex-wrap:wrap; }
.row2 > label { min-width:118px; font-size:13px; font-weight:600; color:var(--amber-d); margin:0; }
.row2 input[type=number] { width:100px; text-align:right; }
.row2 input[type=range] { flex:1; min-width:120px; accent-color:var(--amber); }
.muted { color:#8a7355; font-size:12px; }
.acc { background:#fff; border:1px solid var(--line); border-radius:12px; margin:8px 0; }
.acc > .hd { padding:11px 16px; cursor:pointer; display:flex; align-items:center; gap:10px; font-weight:700; }
.seg { display:inline-flex; border:1px solid #D9A66A; border-radius:6px; overflow:hidden; }
.seg button { border:0; background:#FFF8EC; color:#6B4A1F; padding:4px 11px; font-size:12px; cursor:pointer; border-right:1px solid #E8CFA6; }
.seg button:last-child { border-right:0; background:#F6EAD2; color:#8a7355; }
.seg button:hover:not(:disabled) { background:#F7E0BD; }
.seg button.cur { background:#F2C98B; color:#5a3a10; font-weight:700; }
.seg button.on { background:#C8741A; color:#fff; font-weight:700; }
.seg button:disabled { opacity:.45; cursor:default; }
.acc > .hd .sub { font-weight:400; font-size:12px; color:#8a7355; }
.acc > .hd .arr { margin-left:auto; color:var(--amber-d); }
.acc > .bd { display:none; padding:4px 16px 14px; border-top:1px solid var(--line); }
.acc.open > .bd { display:block; }
table.bt { width:100%; border-collapse:collapse; font-size:13px; }
table.bt th { background:var(--sand); color:var(--brown); padding:6px 8px; text-align:left; font-weight:700; white-space:nowrap; }
table.bt td { padding:5px 8px; border-bottom:1px solid #F1E3C8; vertical-align:middle; }
table.bt td input[type=number], table.bt td input[type=text] { width:90px; }
table.bt td input.w-wide { width:150px; }
table.bt td select { max-width:150px; }
.tag { display:inline-block; font-size:11px; padding:1px 8px; border-radius:9px; background:var(--sand); }
.tag.warn { background:var(--coral); color:#fff; } .tag.auto { background:#F0A24B; color:#fff; } .tag.ok { background:#EBD9A8; }
.ucard { background:#fff; border:1px solid var(--line); border-radius:12px; margin:8px 0; }
.ucard > .uh { padding:10px 14px; display:flex; align-items:center; gap:8px; flex-wrap:wrap; background:var(--cream); border-radius:12px 12px 0 0; border-bottom:1px solid var(--line); }
.ucard.indirect > .uh { background:#FBEEDC; }
.ucard .uh .nm { font-weight:800; font-size:15px; }
.ucard .ub { padding:8px 14px 12px; }
.dtl td { background:#FFFBF2; }
.mach-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(250px,1fr)); gap:8px; }
.mach { border:1px solid var(--line); border-radius:8px; padding:6px 8px; background:#fff; font-size:12px; }
.mach .mn { font-weight:700; margin-bottom:3px; }
.mach label { display:inline-block; margin:0 8px 0 0; font-weight:400; white-space:nowrap; }
.barrow { margin:7px 0; }
.barrow .lb { display:flex; justify-content:space-between; font-size:13px; gap:8px; }
.barrow .bar { height:11px; background:#F4E6CB; border-radius:6px; overflow:hidden; display:flex; }
.barrow .bar i { display:block; height:100%; } .barrow .bar i.a { background:var(--amber); } .barrow .bar i.w { background:var(--coral); }
.mask { position:fixed; inset:0; background:rgba(60,40,20,.45); z-index:10060; display:none; align-items:center; justify-content:center; }
.mask.show { display:flex; }
.mask .box { background:#fff; border-radius:12px; width:860px; max-width:94vw; max-height:88vh; overflow:auto; padding:18px 22px; }
.mask .box h4 { margin-top:0; }
.help-doc h5 { margin:14px 0 4px; font-weight:700; color:var(--amber-d); }
.help-doc p, .help-doc li { font-size:13px; line-height:1.7; }
@media (max-width:1100px){ .kpis{grid-template-columns:repeat(2,minmax(0,1fr));} .grid2{grid-template-columns:1fr;} }
@media print { .bc-bar, .page-help-btn, .acc, .no-print { display:none !important; } }
</style>
</head>
<body class="nav-sm">
<div class="container body"><div class="main_container">
<?php include '../partPage/sideAndTopBarMenu.html'; ?>
<div class="right_col" role="main">
<?php if (!$canView): ?>
  <div style="clear:both" class="notes"><b>無權限</b>：獎金制度試算含個人獎金金額，請洽管理員於「使用者權限設定」指派「獎金制度試算」角色。</div>
<?php else: ?>
<div class="page-title">
  <h3><i class="fa fa-money"></i> 獎金制度試算</h3><span class="bc-role"><?= htmlspecialchars($roleLabel) ?></span>
  <button type="button" class="page-help-btn" id="btnHelp"><i class="fa fa-question-circle"></i> 使用說明</button>
</div>

<div class="bc-bar">
  <div><label>統計期間（起）</label><input type="date" id="from" value="<?= $defFrom ?>"></div>
  <div><label>統計期間（迄）</label><input type="date" id="to" value="<?= $defTo ?>"></div>
  <div><button class="bc-btn sm" data-q="last">上月</button> <button class="bc-btn sm" data-q="this">本月</button></div>
  <div><label>營業額來源</label>
    <select id="revSource" data-path="rev_source"><option value="order">訂單金額</option><option value="ship">出貨金額</option></select></div>
  <div id="basisBox"><label>訂單日期基準</label>
    <select id="dateBasis" data-path="date_basis"><option value="order_date">接單日</option><option value="ship_date">出貨日（需已綁定訂單）</option></select></div>
  <div><button class="bc-btn pri" id="btnLoad"><i class="fa fa-refresh"></i> 重新抓取資料</button></div>
  <div style="margin-left:auto"><span id="saveState" class="muted"></span>
    <?php if ($canAdmin): ?><button class="bc-btn pri" id="btnSave"><i class="fa fa-save"></i> 儲存設定</button><?php endif; ?></div>
</div>

<div id="notes"></div>
<div class="kpis" id="kpis"></div>

<div class="grid2">
  <div class="card single"><h4><i class="fa fa-cube"></i> 單一製程（純廠內加工）<span class="pill" id="poolS"></span></h4><div id="cardS"></div></div>
  <div class="card full"><h4><i class="fa fa-cubes"></i> 全製程／不代料多製程（外包比重高）<span class="pill" id="poolF"></span></h4><div id="cardF"></div></div>
</div>
<div class="grid2">
  <div class="card"><h4><i class="fa fa-minus-circle"></i> 外包金額與廠內粗估成本扣除</h4><div id="cardDed"></div></div>
  <div class="card"><h4><i class="fa fa-line-chart"></i> 積分上限自動加權與提撥率上限 <span class="pill" id="boostPill"></span></h4><div id="cardBoost"></div></div>
</div>

<div class="acc" id="accTitles"><div class="hd"><span>職稱基本積分與兼任倍數</span><span class="sub">15 種職稱的預設積分</span><span class="arr">展開 ▾</span></div><div class="bd" id="bdTitles"></div></div>
<div class="acc" id="accSkills"><div class="hd"><span>直接人員：技能積分、製程倍數與各機台倍數</span><span class="sub">全獨立作業／故障排除／簡易異常排除／架機／上下料</span><span class="arr">展開 ▾</span></div><div class="bd" id="bdSkills"></div></div>
<div class="acc" id="accAbil"><div class="hd"><span>跨部門「能力等級」</span><span class="sub">例：堆高機證照 +5 分，不乘製程或機台倍數</span><span class="arr">展開 ▾</span></div><div class="bd" id="bdAbil"></div></div>
<div class="acc" id="accUnits"><div class="hd"><span>單位設定（製程／部門）</span><span class="sub">池占比、人均積分上限、報工率、對應的製程與部門</span><span class="arr">展開 ▾</span></div><div class="bd" id="bdUnits"></div></div>
<div class="acc" id="accRules"><div class="hd"><span>訂單「單一／全製」分類規則與資料來源</span><span class="sub">關鍵字規則可指定到製程；排除暫停／取消</span><span class="arr">展開 ▾</span></div><div class="bd" id="bdRules"></div></div>

<h4 style="margin:16px 0 4px;font-weight:700"><i class="fa fa-users"></i> 人員配置</h4>
<p class="muted">系統已依期間內報工紀錄（直接製程）與部門組織（間接部門）帶入人員，<span class="tag auto">自動</span> 標示的是系統建議；沒有資料的單位（例如司機）請自行「加入人員」。</p>
<div id="units"></div>

<h4 style="margin:16px 0 4px;font-weight:700"><i class="fa fa-bar-chart"></i> 試算結果</h4>
<div class="grid2">
  <div class="card"><h4>直接人員各製程（實發 vs. 報工削弱）</h4><div id="barD"></div></div>
  <div class="card"><h4>間接人員各部門獎金池分佈</h4><div id="barI"></div></div>
</div>
<div class="card"><h4><i class="fa fa-list"></i> 員工跨單位合計總表 <span class="pill" id="peopleCnt"></span></h4><div style="overflow:auto" id="peopleTbl"></div></div>
<?php endif; ?>
</div><!-- /right_col -->
</div></div>

<div class="mask" id="helpMask"><div class="box help-doc">
  <h4>獎金制度試算 使用說明</h4>
  <h5>這頁在做什麼</h5>
  <p>依「訂單分類＋營業額提撥」試算每位員工的獎金：先算兩類獎金池（單一製程／全製程），再分給直接製程與間接部門，最後依個人有效積分分配。所有拉桿與設定改了立刻重算，按「儲存設定」才會留存。</p>
  <h5>系統自動帶入的資料</h5>
  <ul>
    <li><b>營業額</b>：可選「訂單金額」或「出貨金額」。訂單金額再選日期基準＝接單日或出貨日（出貨日依「最早一筆已綁定該訂單的出貨日期」，出貨尚未綁定訂單的筆數會在上方提醒）。已暫停／取消訂單（狀態 6）自動排除，可在「分類規則與資料來源」增加其他排除狀態。</li>
    <li><b>單一／全製</b>：第一優先是訂單追蹤的「稽核製程標籤（AS 認定）」，認定為單一或全製可在「分類規則與資料來源」修改（含「不列入」）；單一製程預設依標籤的製程歸屬單位。沒有設定標籤的訂單，才依加工項目文字：逐項指定、您設定的關鍵字、「訂單分析」既有關鍵字，都判不出來才用預設類別。</li>
    <li><b>外包金額</b>：製程移轉單中，移出方不是廠內加工廠商的加工金額合計（同「製程移轉一覽表」）。</li>
    <li><b>報工率</b>：與「機台與人員效率分析」同一套判定——期間內有移轉單或有 QC 檢驗的廠內站別，沒有任何報工者算缺報工；報工率＝1－缺報工站數÷應報工站數。品管另以「有移轉單卻沒有 QC 檢驗」的比例做未檢驗削弱。報工率可在單位設定手動覆寫，不想套用削弱的單位（例如包裝不走報工系統）可取消勾選。</li>
    <li><b>人員與機台</b>：直接製程＝期間內有報工的人（架機人員自動勾「架機」、生產人員勾「上下料」，可自行調整）；間接部門＝組織部門成員。主職／兼任依系統判定，可手動改。</li>
  </ul>
  <h5>公式重點</h5>
  <ul>
    <li>獎金池＝營業額 × min(提撥率＋自動加成, 該類上限)，兩類合計超過總提撥率上限時等比例縮減。</li>
    <li>個人有效積分＝職稱基本分（兼任乘倍數）＋機台技能分（技能積分×機台倍數×製程倍數）＋能力等級分（不乘倍數）。</li>
    <li>單位積分超過「人均上限×人數」時，每超標一個級距自動提高該單位池占比；超標單位比例達門檻時全廠提撥率再加成。</li>
    <li>報工削弱的金額不分配給其他單位，單獨顯示為「未報工削弱金額」。</li>
  </ul>
  <h5>權限</h5>
  <p>角色「獎金試算檢視」可看；「獎金試算管理」可儲存設定；系統管理員全權。</p>
  <div style="text-align:right"><button class="bc-btn pri" onclick="document.getElementById('helpMask').classList.remove('show')">關閉</button></div>
</div></div>

<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/fastclick.js"></script>
<script src="../../resource/js/nprogress.js"></script>
<script src="../../resource/js/custom.min.js"></script>
<script src="../../resource/js/eg_input_rules.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_input_rules.js') ?>"></script>
<script>
$(document).ready(function(){ $('#sidebar-menu').css('visibility','visible'); });
</script>
<?php if ($canView): ?>
<script>
(function(){
var API='../../src/store/BonusCalc_API.php', CAN=<?= $canAdmin ? 'true' : 'false' ?>;
var CFG=null, DATA=null, CSRF='', A=[], OPEN={}, LASTRES=null, DIRTY=false;

function esc(s){return String(s==null?'':s).replace(/[&<>"']/g,function(m){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m];});}
function money(n){return '$'+Math.round(n||0).toLocaleString('en-US');}
function num(v,d){v=parseFloat(v);return isFinite(v)?v:(d||0);}
function r1(n){return Math.round(n*10)/10;}
function akey(a){return a.uid+'|'+a.unit;}
function unitOf(id){for(var i=0;i<CFG.units.length;i++) if(CFG.units[i].id===id) return CFG.units[i]; return null;}
function titleOf(n){for(var i=0;i<CFG.titles.length;i++) if(CFG.titles[i].name===n) return CFG.titles[i]; return {name:n,score:0,part:0.5};}
function setPath(o,path,val){var p=path.split('.'),c=o;for(var i=0;i<p.length-1;i++){c=c[p[i]];}c[p[p.length-1]]=val;}
function getPath(o,path){var p=path.split('.'),c=o;for(var i=0;i<p.length;i++){if(c==null)return null;c=c[p[i]];}return c;}
function markDirty(){DIRTY=true;$('#saveState').text('有尚未儲存的變更').css('color','#DD5138');}

/* ───────── 取資料 ───────── */
function load(first){
  NProgress.start();
  var body={action:'load',from:$('#from').val(),to:$('#to').val()};
  if(CFG){CFG.assigns=A.map(cleanAssign);body.cfg=JSON.stringify(CFG);}
  $('#btnLoad').prop('disabled',true);
  $.ajax({url:API,method:'POST',data:body,dataType:'json'}).done(function(r){
    if(!r.ok){alert(r.error||'載入失敗');return;}
    var keepDirty=DIRTY;
    CFG=r.cfg; DATA=r.data; CSRF=r.csrf;
    if(CFG.machine_mult&&Array.isArray(CFG.machine_mult)) CFG.machine_mult={};
    if(!CFG.tag_over||Array.isArray(CFG.tag_over)) CFG.tag_over={};
    if(!CFG.astag_map||Array.isArray(CFG.astag_map)) CFG.astag_map={};
    A=(CFG.assigns||[]).map(normAssign);
    var have={},rem={};A.forEach(function(a){have[akey(a)]=1;});(CFG.removed||[]).forEach(function(k){rem[k]=1;});
    DATA.ppl.suggest.forEach(function(s){var k=s.uid+'|'+s.unit;if(!have[k]&&!rem[k]){var n=normAssign(s);n.auto=1;A.push(n);}});
    if(first){$('#revSource').val(CFG.rev_source);$('#dateBasis').val(CFG.date_basis);}
    DIRTY=keepDirty;
    renderAll();
  }).fail(function(x){var m='載入失敗';try{m=JSON.parse(x.responseText).error||m;}catch(e){}alert(m);})
  .always(function(){NProgress.done();$('#btnLoad').prop('disabled',false);});
}
function normAssign(s){
  var m=s.machines; if(!m||Array.isArray(m)) m={};
  return {uid:s.uid,name:s.name,unit:s.unit,title:s.title||'組員',ref:s.ref||'',label:s.label||'',part:+s.part?1:0,machines:m,abilities:s.abilities||[],adj:num(s.adj),off:+s.off?1:0,auto:s.auto?1:0};
}
function cleanAssign(a){return {uid:a.uid,name:a.name,unit:a.unit,title:a.title,ref:a.ref,label:a.label,part:a.part,machines:a.machines,abilities:a.abilities,adj:a.adj,off:a.off};}

/* ───────── 公式（對應規格書） ───────── */
function personPts(a,u){
  var t=titleOf(a.ref||a.title), base=t.score*(a.part?num(t.part,0.5):1), mach=0, ab=0, sk=CFG.skills;
  if(u.kind==='direct'){
    for(var mid in a.machines){
      var s=a.machines[mid]; if(!s) continue;
      var sum=s.solo?num(sk.solo):(s.fault?num(sk.fault):0)+(s.minor?num(sk.minor):0)+(s.setup?num(sk.setup):0)+(s.load?num(sk.load):0);
      var mm=(CFG.machine_mult&&CFG.machine_mult[mid]!=null)?num(CFG.machine_mult[mid],1):1;
      mach+=sum*mm*num(u.proc_mult,1);
    }
  }
  (a.abilities||[]).forEach(function(id){
    CFG.abilities.forEach(function(x){ if(x.id===id&&(!x.units.length||x.units.indexOf(u.id)>=0)) ab+=num(x.score); });
  });
  return Math.max(0,base+mach+ab+num(a.adj));
}
function compute(){
  var c=CFG, rv=DATA.rev;
  var S=c.rev_override.on?num(c.rev_override.single):rv.single, F=c.rev_override.on?num(c.rev_override.full):rv.full;
  var out=c.out_override.on?num(c.out_override.amount):DATA.out.amount;
  var totalRev=S+F, S1=S, F1=F;
  if(c.deduct_out) F1=Math.max(0,F-out);
  var Bs=S1, Bf=F1;
  if(c.deduct_cost){var r=(S1+F1)>0?S1/(S1+F1):0.5; Bs=Math.max(0,S1-num(c.cost)*r); Bf=Math.max(0,F1-num(c.cost)*(1-r));}
  var U={}; c.units.forEach(function(u){U[u.id]={u:u,heads:0,pts:0,rows:[]};});
  A.forEach(function(a){var x=U[a.unit]; if(!x||a.off)return; a._pts=personPts(a,x.u); x.heads++; x.pts+=a._pts; x.rows.push(a);});
  // 超標加權
  var active=0, over=0;
  c.units.forEach(function(u){
    var x=U[u.id]; x.cap=num(u.cap)*x.heads; x.overPct=(x.cap>0&&x.pts>x.cap)?(x.pts-x.cap)/x.cap*100:0;
    x.steps=Math.floor(x.overPct/Math.max(0.1,num(c.boost.over_pct,10)));
    x.adjS=num(u.share_s)>0?num(u.share_s)+x.steps*num(c.boost.add_pool):0;
    x.adjF=num(u.share_f)>0?num(u.share_f)+x.steps*num(c.boost.add_pool):0;
    if(x.heads>0){active++; if(x.overPct>0) over++;}
  });
  var plantHit=active>0&&(over/active*100>=num(c.boost.plant_pct,50))&&over>0;
  var add=plantHit?num(c.boost.add_rate):0;
  var effS=Math.min(num(c.rate_s)+add,num(c.cap_s)), effF=Math.min(num(c.rate_f)+add,num(c.cap_f));
  var Ps=Bs*effS/100, Pf=Bf*effF/100, scaled=1;
  if(totalRev>0&&(Ps+Pf)/totalRev*100>num(c.cap_total)&&(Ps+Pf)>0){scaled=num(c.cap_total)*totalRev/100/(Ps+Pf);Ps*=scaled;Pf*=scaled;}
  var dS=num(c.direct_s)/100, dF=num(c.direct_f)/100;
  var pool={dS:Ps*dS,dF:Pf*dF,iS:Ps*(1-dS),iF:Pf*(1-dF)};
  var sums={dS:0,dF:0,iS:0,iF:0};
  c.units.forEach(function(u){var x=U[u.id]; if(x.heads<=0) return; var k=u.kind==='direct'?'d':'i'; sums[k+'S']+=x.adjS; sums[k+'F']+=x.adjF;});
  var tot={orig:0,actual:0,weak:0,direct:0,indirect:0,unalloc:0};
  c.units.forEach(function(u){
    var x=U[u.id], k=u.kind==='direct'?'d':'i';
    x.orig=0;
    if(x.heads>0){
      if(sums[k+'S']>0) x.orig+=pool[k+'S']*x.adjS/sums[k+'S'];
      if(sums[k+'F']>0) x.orig+=pool[k+'F']*x.adjF/sums[k+'F'];
    }
    var rate=100, src='';
    if(u.kind==='direct'){
      var ar=DATA.rates.units[u.id]; ar=ar?ar.rate:100;
      if(u.rate!=null&&u.rate!==''){rate=num(u.rate,100);src='手動';}
      else if(c.weaken_direct&&u.weaken!==0&&+u.weaken!==0){rate=ar;src='系統';}
    } else if(u.rate!=null&&u.rate!==''){rate=num(u.rate,100);src='手動';}
    else if(u.qc&&c.qc_weaken){rate=DATA.rates.qc.rate;src='系統';}
    x.rate=rate; x.rsrc=src; x.actual=x.orig*rate/100; x.weak=x.orig-x.actual;
    tot.orig+=x.orig; tot.actual+=x.actual; tot.weak+=x.weak; if(u.kind==='direct') tot.direct+=x.actual; else tot.indirect+=x.actual;
    x.rows.forEach(function(a){a._bonus=x.pts>0?x.actual*a._pts/x.pts:0;});
  });
  var poolAll=Ps+Pf; tot.unalloc=poolAll-tot.orig;
  return {S:S,F:F,out:out,totalRev:totalRev,Bs:Bs,Bf:Bf,effS:effS,effF:effF,Ps:Ps,Pf:Pf,poolAll:poolAll,scaled:scaled,add:add,plantHit:plantHit,over:over,active:active,U:U,tot:tot,pool:pool};
}

/* ───────── 畫面 ───────── */
function rng(path,min,max,step,val){
  return '<input type="range" min="'+min+'" max="'+max+'" step="'+step+'" value="'+val+'" data-path="'+path+'" data-type="num">'+
         '<input type="number" min="'+min+'" max="'+max+'" step="'+step+'" value="'+val+'" data-path="'+path+'" data-type="num" class="bc-in">';
}
function renderClassCards(){
  var rv=DATA.rev, c=CFG;
  function card(k,label,cnt,amt,cls){
    var ov=c.rev_override.on;
    return '<div class="row2"><label>營業額</label><b style="font-size:20px" id="revShow'+k+'"></b><span class="muted">'+cnt+' 筆'+(rv.noprice?'（全部訂單中 '+rv.noprice+' 筆未填單價）':'')+'</span></div>'+
      '<div class="row2"><label>手動覆寫</label><input type="checkbox" data-path="rev_override.on" data-type="chk" '+(ov?'checked':'')+'> <input type="number" min="0" step="10000" data-path="rev_override.'+cls+'" data-type="num" class="bc-in" style="width:140px" value="'+num(c.rev_override[cls])+'"'+(ov?'':' disabled')+'><span class="muted">元（勾選才套用）</span></div>'+
      '<div class="row2"><label>提撥率（0~10%）</label>'+rng('rate_'+(k==='S'?'s':'f'),0,10,0.1,num(c['rate_'+(k==='S'?'s':'f')]))+' <span>%</span></div>'+
      '<div class="row2"><label>提撥率上限</label><input type="number" min="0" max="10" step="0.1" data-path="cap_'+(k==='S'?'s':'f')+'" data-type="num" class="bc-in" value="'+num(c['cap_'+(k==='S'?'s':'f')])+'"> <span>%</span></div>'+
      '<div class="row2"><label>直接人員比例</label>'+rng('direct_'+(k==='S'?'s':'f'),0,100,1,num(c['direct_'+(k==='S'?'s':'f')]))+' <span>%</span></div>'+
      '<div class="muted" id="split'+k+'"></div>';
  }
  $('#cardS').html(card('S','單一',rv.cnt_single,rv.single,'single'));
  $('#cardF').html(card('F','全製',rv.cnt_full,rv.full,'full'));
}
function renderDed(){
  var c=CFG, d=DATA;
  $('#cardDed').html(
   '<div class="row2"><label>本月外包金額</label><b>'+money(d.out.amount)+'</b><span class="muted">'+d.out.cnt+' 筆移轉單（來源：製程移轉一覽表）</span></div>'+
   '<div class="row2"><label>手動覆寫</label><input type="checkbox" data-path="out_override.on" data-type="chk" '+(c.out_override.on?'checked':'')+'> <input type="number" min="0" step="10000" class="bc-in" style="width:140px" data-path="out_override.amount" data-type="num" value="'+num(c.out_override.amount)+'"'+(c.out_override.on?'':' disabled')+'> 元</div>'+
   '<div class="row2"><label>全製先扣除外包</label><input type="checkbox" data-path="deduct_out" data-type="chk" '+(c.deduct_out?'checked':'')+'> <span class="muted">只從「全製程」營業額扣除</span></div>'+
   '<div class="row2"><label>廠內粗估成本</label><input type="number" min="0" step="10000" class="bc-in" style="width:140px" data-path="cost" data-type="num" value="'+num(c.cost)+'"> 元 <span class="muted">機台／人工／消耗／其他</span></div>'+
   '<div class="row2"><label>依比例扣除成本</label><input type="checkbox" data-path="deduct_cost" data-type="chk" '+(c.deduct_cost?'checked':'')+'> <span class="muted">兩者同時勾選時：先扣外包，再依單一／全製比例分攤</span></div>'+
   '<div class="muted" id="dedInfo"></div>');
}
function renderBoost(){
  var b=CFG.boost;
  $('#cardBoost').html(
   '<div class="row2"><label>超標每</label><input type="number" class="bc-in" step="1" data-path="boost.over_pct" data-type="num" value="'+b.over_pct+'"> % → 提高池占比 <input type="number" class="bc-in" step="0.5" data-path="boost.add_pool" data-type="num" value="'+b.add_pool+'"> 個百分點</div>'+
   '<div class="row2"><label>全廠超標達</label><input type="number" class="bc-in" step="5" data-path="boost.plant_pct" data-type="num" value="'+b.plant_pct+'"> % 單位 → 強制提高提撥率 <input type="number" class="bc-in" step="0.1" data-path="boost.add_rate" data-type="num" value="'+b.add_rate+'"> %</div>'+
   '<div class="row2"><label>總提撥率上限</label><input type="number" class="bc-in" step="0.1" data-path="cap_total" data-type="num" value="'+num(CFG.cap_total)+'"> % <span class="muted">（占總營業額，超過時兩類獎金池等比例縮減）</span></div>'+
   '<div class="row2"><label>報工削弱</label><label style="min-width:0;font-weight:400"><input type="checkbox" data-path="weaken_direct" data-type="chk" '+(CFG.weaken_direct?'checked':'')+'> 直接製程套用報工率</label> <label style="min-width:0;font-weight:400"><input type="checkbox" data-path="qc_weaken" data-type="chk" '+(CFG.qc_weaken?'checked':'')+'> 品管套用未檢驗削弱</label></div>'+
   '<div class="muted" id="boostInfo"></div>');
}
function renderTitles(){
  var h='<p class="muted">職稱清單自動取自「部門與職稱設定」（已排除 ID 99），要增減職稱請到該頁調整；這裡只設定各職稱的基本積分與兼任倍數。</p><table class="bt"><tr><th>職稱</th><th>預設職務基本積分</th><th>兼任預設倍數</th></tr>';
  CFG.titles.forEach(function(t,i){
    h+='<tr><td><b>'+esc(t.name)+'</b></td>'+
       '<td><input type="number" min="0" step="5" data-path="titles.'+i+'.score" data-type="num" value="'+t.score+'"></td>'+
       '<td><select data-path="titles.'+i+'.part" data-type="num">'+[0.75,0.5,0.25].map(function(v){return '<option value="'+v+'"'+(num(t.part)===v?' selected':'')+'>×'+v+'</option>';}).join('')+'</select></td></tr>';
  });
  $('#bdTitles').html(h+'</table>');
}
function renderSkills(){
  var sk=CFG.skills, lab={solo:'全獨立作業（單選，勾選後取消其餘四項）',fault:'故障排除',minor:'簡易異常排除',setup:'架機',load:'上下料'};
  var h='<div class="row2" style="gap:14px">';
  ['solo','fault','minor','setup','load'].forEach(function(k){h+='<div><label style="display:block;min-width:0">'+lab[k]+'</label><input type="number" min="0" class="bc-in" data-path="skills.'+k+'" data-type="num" value="'+num(sk[k])+'"></div>';});
  h+='</div><p class="muted">個人機台技能分＝該機台勾選技能積分合計 × 機台倍數 × 所屬製程倍數。「全獨立作業」建議積分大於其餘四項加總。</p>';
  CFG.units.forEach(function(u,ui){
    if(u.kind!=='direct') return;
    var ms=(DATA.ppl.machines[u.id]||[]);
    h+='<div style="margin:10px 0 2px"><b>'+esc(u.name)+'</b>　製程倍數 <input type="number" class="bc-in" step="0.1" min="0" style="width:80px" data-path="units.'+ui+'.proc_mult" data-type="num" value="'+num(u.proc_mult,1)+'">　';
    if(!ms.length) h+='<span class="muted">此製程尚無機台資料（機台主檔以「機型」對應製程大類）</span>';
    ms.forEach(function(m){var v=(CFG.machine_mult&&CFG.machine_mult[m.id]!=null)?CFG.machine_mult[m.id]:1;
      h+='<span class="tag" style="margin:2px">'+esc(m.name)+' ×<input type="number" step="0.1" min="0" style="width:56px" data-path="machine_mult.'+m.id+'" data-type="num" value="'+v+'"></span>';});
    h+='</div>';
  });
  $('#bdSkills').html(h);
}
function unitOpts(sel,only){
  return CFG.units.map(function(u){return '<option value="'+esc(u.id)+'"'+(sel===u.id?' selected':'')+'>'+esc(u.name)+'</option>';}).join('');
}
function renderAbil(){
  var h='<table class="bt"><tr><th>能力名稱</th><th>積分</th><th>可選單位（不選＝全部單位）</th><th></th></tr>';
  CFG.abilities.forEach(function(a,i){
    h+='<tr><td><input type="text" class="w-wide" data-path="abilities.'+i+'.name" data-type="str" value="'+esc(a.name)+'"></td>'+
       '<td><input type="number" min="0" data-path="abilities.'+i+'.score" data-type="num" value="'+num(a.score)+'"></td>'+
       '<td><select multiple size="4" data-path="abilities.'+i+'.units" data-type="multi" style="min-width:200px">'+CFG.units.map(function(u){return '<option value="'+esc(u.id)+'"'+(a.units.indexOf(u.id)>=0?' selected':'')+'>'+esc(u.name)+'</option>';}).join('')+'</select></td>'+
       '<td><button class="bc-btn sm" data-act="delAbil" data-i="'+i+'">刪除</button></td></tr>';
  });
  $('#bdAbil').html(h+'</table><div style="margin-top:8px"><button class="bc-btn sm" data-act="addAbil">＋新增能力等級</button></div>');
}
function renderUnits(){
  var h='<p class="muted">池占比＝該單位在「單一／全製」獎金池中的權重（不適用的類別填 0）。「報工率」留空＝使用系統抓到的實際值；系統值見括號。</p><div style="overflow:auto"><table class="bt"><tr><th>單位</th><th>類型</th><th>池占比 單一</th><th>池占比 全製</th><th>人均積分上限</th><th>報工率／檢驗率%</th><th>套用削弱</th><th>對應製程／部門</th><th></th></tr>';
  CFG.units.forEach(function(u,i){
    var ar=null, nd='';
    if(u.kind==='direct'){var q=DATA.rates.units[u.id]; if(q){ar=q.rate;nd=q.need?q.missing+'/'+q.need+' 站缺報工':'無資料';}}
    else if(u.qc){ar=DATA.rates.qc.rate;nd=DATA.rates.qc.missing+'/'+DATA.rates.qc.need+' 站未檢驗';}
    var map='';
    if(u.kind==='direct'){
      map='<select multiple size="4" data-path="units.'+i+'.ptypes" data-type="multiint" title="製程大類">'+DATA.ptypes.map(function(p){return '<option value="'+p.id+'"'+((u.ptypes||[]).map(Number).indexOf(+p.id)>=0?' selected':'')+'>'+esc(p.name)+'</option>';}).join('')+'</select> '+
          '<br><span class="muted">另含製程代號</span> <input type="text" style="width:80px" data-path="units.'+i+'.pnos" data-type="ints" value="'+esc((u.pnos||[]).join(','))+'" title="個別製程代號，逗號分隔（例：放電＝13）"> '+
          '<br><span class="muted">機台類型</span> <input type="text" style="width:80px" data-path="units.'+i+'.mtypes" data-type="ints" value="'+esc((u.mtypes||[]).join(','))+'" title="機台主檔的機型（製程大類 id），逗號分隔"> '+
          '<br><span class="muted">訂單關鍵字</span> <input type="text" style="width:100px" data-path="units.'+i+'.kw" data-type="str" value="'+esc(u.kw||'')+'" title="加工項目含此字樣的單一製程訂單，金額歸到本單位（用|表示或）">';
    } else {
      map='<select multiple size="4" data-path="units.'+i+'.dept_ids" data-type="multiint" title="對應部門">'+DATA.depts.map(function(p){return '<option value="'+p.id+'"'+((u.dept_ids||[]).map(Number).indexOf(+p.id)>=0?' selected':'')+'>'+esc(p.name)+'</option>';}).join('')+'</select>'+(u.dept_ids&&u.dept_ids.length?'':'<br><span class="muted">無對應部門，請手動加入人員</span>');
    }
    h+='<tr><td><input type="text" style="width:110px" data-path="units.'+i+'.name" data-type="str" value="'+esc(u.name)+'"></td>'+
      '<td>'+(u.kind==='direct'?'直接':'間接')+(u.qc?' <span class="tag">品管</span>':'')+'</td>'+
      '<td><input type="number" min="0" step="1" data-path="units.'+i+'.share_s" data-type="num" value="'+num(u.share_s)+'"></td>'+
      '<td><input type="number" min="0" step="1" data-path="units.'+i+'.share_f" data-type="num" value="'+num(u.share_f)+'"></td>'+
      '<td><input type="number" min="0" step="5" data-path="units.'+i+'.cap" data-type="num" value="'+num(u.cap)+'"></td>'+
      '<td><input type="number" min="0" max="100" step="0.1" data-path="units.'+i+'.rate" data-type="numnull" value="'+(u.rate==null?'':u.rate)+'" placeholder="'+(ar==null?'—':ar)+'"><br><span class="muted">'+esc(nd)+'</span></td>'+
      '<td>'+((u.kind==='direct')?'<input type="checkbox" data-path="units.'+i+'.weaken" data-type="chk" '+(+u.weaken===0?'':'checked')+'>':(u.qc?'<span class="muted">見上方「品管」開關</span>':''))+'</td>'+
      '<td>'+map+'</td><td><button class="bc-btn sm" data-act="delUnit" data-i="'+i+'">刪除</button></td></tr>';
  });
  h+='</table></div><div style="margin-top:8px;display:flex;gap:8px;flex-wrap:wrap"><button class="bc-btn sm" data-act="addUnit" data-k="direct">＋新增直接製程</button><button class="bc-btn sm" data-act="addUnit" data-k="indirect">＋新增間接部門</button>'+
     '<button class="bc-btn sm" data-act="autoShare" title="依本期單一製程訂單金額歸屬各直接製程的比例，帶入「單一」池占比">依訂單製程金額帶入單一池占比</button></div>';
  $('#bdUnits').html(h);
}
function astagTableHtml(){
  var defs=DATA.astag_defs||[], st={}, rv=DATA.rev, dirs=CFG.units.filter(function(u){return u.kind==='direct';}), un={};
  CFG.units.forEach(function(u){un[u.id]=u.name;});
  (rv.astags||[]).forEach(function(a){st[a.key]=a;});
  var seen={}, rows=defs.map(function(d){seen[d.key]=1;return d;});
  (rv.astags||[]).forEach(function(a){ if(!seen[a.key]) rows.push({key:a.key,label:a.label+'（已停用）',defcls:a.cls,defunit:''}); });
  var cn={single:'單一',full:'全製',skip:'不列入'};
  var h='<h4 style="margin:6px 0 6px">訂單標籤歸類　<span class="tag auto" style="font-size:11px">第一優先</span></h4>'+
    '<p class="muted">資料來自訂單追蹤的「稽核製程標籤（AS 認定）」。訂單有設定標籤的，一律先依這裡的認定歸類為單一／全製（點按鈕即可修改；「不列入」＝不計入獎金營業額，例如廠內治具；按「預設」還原）；單一製程的歸屬單位預設依標籤的製程對應，也可改指定。沒有設定標籤的訂單，才依下方的製程文字規則歸類。修改後會自動重新抓取。</p>'+
    '<div style="max-height:380px;overflow:auto"><table class="bt"><tr><th>稽核製程標籤</th><th>本期筆數</th><th>本期金額</th><th>預設認定</th><th>目前歸類</th><th>修改認定（點選）</th><th>單一製程歸屬單位</th></tr>';
  rows.forEach(function(d,i){
    var ov=CFG.astag_map[d.key]||null, a=st[d.key]||null, cls=ov?ov.cls:d.defcls;
    var uopt='<option value="">（依標籤製程'+(d.defunit?'：'+esc(un[d.defunit]||d.defunit):'／文字判斷')+'）</option>'+dirs.map(function(u){return '<option value="'+esc(u.id)+'"'+(ov&&ov.unit===u.id?' selected':'')+'>'+esc(u.name)+'</option>';}).join('');
    h+='<tr><td><b>'+esc(d.label)+'</b></td><td>'+(a?a.cnt:0)+'</td><td>'+(a?money(a.amt):'-')+'</td><td class="muted">'+cn[d.defcls]+'</td>'+
      '<td><b>'+cn[cls]+'</b>'+(a&&cls==='single'&&a.units&&a.units.length?' <span class="muted">→ '+esc(a.units.map(function(x){return un[x]||x;}).join('、'))+'</span>':'')+(ov?' <span class="tag">已修改</span>':'')+'</td>'+
      '<td><span class="seg">'+['single','full','skip'].map(function(k){return '<button type="button" class="'+((ov?ov.cls:'')===k?'on':(!ov&&d.defcls===k?'cur':''))+'" data-astb="'+esc(d.key)+'" data-v="'+k+'">'+cn[k]+'</button>';}).join('')+'<button type="button" class="rst" data-astb="'+esc(d.key)+'" data-v="" title="還原為預設（'+cn[d.defcls]+'）"'+(ov?'':' disabled')+'>預設</button></span></td>'+
      '<td>'+(cls==='single'?'<select data-astk="'+esc(d.key)+'" data-asf="unit">'+uopt+'</select>':'<span class="muted">—</span>')+'</td></tr>';
  });
  return h+'</table></div>'+(rv.skip_cnt?'<p class="muted">不列入獎金營業額：'+rv.skip_cnt+' 筆、'+money(rv.skip_amt)+'。</p>':'')+'<hr style="margin:14px 0">';
}
$(document).on('click','[data-astb]',function(){
  var k=$(this).data('astb'), v=String($(this).data('v')||''), ov=CFG.astag_map[k];
  if(!v) delete CFG.astag_map[k]; else CFG.astag_map[k]={cls:v,unit:(ov&&ov.cls==='single'&&v==='single')?ov.unit:''};
  markDirty(); load(false);
});
$(document).on('change','[data-astk]',function(){
  var k=$(this).data('astk'), f=$(this).data('asf'), v=$(this).val(), ov=CFG.astag_map[k];
  if(f==='cls'){ if(!v) delete CFG.astag_map[k]; else CFG.astag_map[k]={cls:v,unit:(ov&&ov.cls==='single'&&v==='single')?ov.unit:''}; }
  else { var d=(DATA.astag_defs||[]).filter(function(x){return x.key===k;})[0]; CFG.astag_map[k]={cls:(ov?ov.cls:(d?d.defcls:'single')),unit:v}; }
  markDirty(); load(false);
});
function tagTableHtml(rv){
  var tags=rv.tags||[], dirs=CFG.units.filter(function(u){return u.kind==='direct';}), un={};
  CFG.units.forEach(function(u){un[u.id]=u.name;});
  var h='<h4 style="margin:16px 0 6px">本期「未設定訂單標籤」訂單的製程文字一覽與歸類（可逐項修改）</h4>'+
    '<p class="muted">列出本期實際出現的製程文字（依金額由大到小，共 '+(rv.tags_total||tags.length)+' 種'+(rv.tags_total>tags.length?'，僅顯示前 '+tags.length+' 種':'')+'）。「目前歸類」是套用上方規則後的結果；在「指定歸類」選了就以逐項指定為準（優先於所有規則），選「（依規則）」即取消指定。修改後會自動重新抓取。</p>'+
    '<div style="display:flex;gap:8px;margin-bottom:6px;flex-wrap:wrap"><input type="text" id="tagQ" class="w-wide" placeholder="輸入製程文字關鍵字篩選…" style="max-width:260px"> <select id="tagF"><option value="">全部歸類</option><option value="single">只看單一</option><option value="full">只看全製</option><option value="over">只看已逐項指定</option></select></div>'+
    '<div style="max-height:420px;overflow:auto"><table class="bt" id="tagTbl"><tr><th>製程文字</th><th>筆數</th><th>金額</th><th>目前歸類</th><th>歸類依據</th><th>指定歸類</th></tr>';
  tags.forEach(function(t,i){
    var ov=CFG.tag_over[t.text], cur=ov?(ov.cls+':'+(ov.unit||'')):'';
    var opts='<option value="">（依規則）</option><option value="full:"'+(cur==='full:'?' selected':'')+'>全製</option><option value="single:"'+(cur==='single:'?' selected':'')+'>單一（自動判斷製程）</option>'+
      dirs.map(function(u){var v='single:'+u.id;return '<option value="'+esc(v)+'"'+(cur===v?' selected':'')+'>單一 → '+esc(u.name)+'</option>';}).join('');
    var us=(t.units||[]).map(function(x){return un[x]||x;}).join('、');
    h+='<tr data-tc="'+t.cls+'" data-ov="'+(ov?1:0)+'" data-tx="'+esc(t.text.toLowerCase())+'"><td>'+(t.text===''?'<span class="muted">（未填製程文字）</span>':esc(t.text))+'</td><td>'+t.cnt+'</td><td>'+money(t.amt)+'</td>'+
      '<td><b>'+(t.cls==='full'?'全製':'單一')+'</b>'+(t.cls==='single'&&us?' <span class="muted">→ '+esc(us)+'</span>':'')+'</td><td class="muted">'+esc(t.src||'')+'</td>'+
      '<td>'+(t.text===''?'':'<select data-tagi="'+i+'">'+opts+'</select>')+'</td></tr>';
  });
  return h+'</table></div>';
}
function tagFilter(){
  var q=($('#tagQ').val()||'').toLowerCase().trim(), f=$('#tagF').val();
  $('#tagTbl tr[data-tx]').each(function(){var $r=$(this),ok=true;
    if(q&&String($r.data('tx')).indexOf(q)<0) ok=false;
    if(f==='over'){ if(+$r.data('ov')!==1) ok=false; } else if(f&&$r.data('tc')!==f) ok=false;
    $r.toggle(ok);});
}
$(document).on('input change','#tagQ,#tagF',tagFilter);
$(document).on('change','[data-tagi]',function(){
  var t=(DATA.rev.tags||[])[+$(this).data('tagi')]; if(!t) return;
  var v=$(this).val();
  if(!v) delete CFG.tag_over[t.text]; else {var p=v.split(':'); CFG.tag_over[t.text]={cls:p[0],unit:p[1]||''};}
  markDirty(); load(false);
});
function renderRules(){
  var rv=DATA.rev, c=CFG;
  var h=astagTableHtml()+'<h4 style="margin:6px 0">未設定訂單標籤：依製程文字歸類</h4><div class="row2"><label>判不出來時歸類</label><select data-path="default_class" data-type="str"><option value="single"'+(c.default_class==='single'?' selected':'')+'>單一製程</option><option value="full"'+(c.default_class==='full'?' selected':'')+'>全製程</option></select>'+
    '<label style="min-width:0;font-weight:400"><input type="checkbox" data-path="use_oa_rules" data-type="chk" '+(c.use_oa_rules?'checked':'')+'> 沿用「訂單分析」的全製／單製關鍵字規則</label></div>'+
    '<div class="row2"><label>排除訂單狀態</label><label style="min-width:0;font-weight:400"><input type="checkbox" data-act="exclSt" data-st="6" '+(c.excl_status.indexOf(6)>=0?'checked':'')+'> 暫停／取消（6）</label>'+
    '<label style="min-width:0;font-weight:400"><input type="checkbox" data-act="exclSt" data-st="9" '+(c.excl_status.indexOf(9)>=0?'checked':'')+'> 已結案（9）</label></div>'+
    '<p class="muted">自訂規則優先於訂單分析的規則；關鍵字比對訂單「製程文字」，逗號＝全部都要含、「|」＝任一即可。「指定製程」只對單一製程的訂單有意義（金額歸到該製程）。</p>'+
    '<table class="bt"><tr><th>關鍵字</th><th>分類</th><th>指定製程</th><th></th></tr>';
  c.class_rules.forEach(function(r,i){
    h+='<tr><td><input type="text" class="w-wide" data-path="class_rules.'+i+'.kw" data-type="str" value="'+esc(r.kw)+'"></td>'+
       '<td><select data-path="class_rules.'+i+'.cls" data-type="str"><option value="single"'+(r.cls==='single'?' selected':'')+'>單一</option><option value="full"'+(r.cls==='full'?' selected':'')+'>全製</option></select></td>'+
       '<td><select data-path="class_rules.'+i+'.unit" data-type="str"><option value="">（自動判斷）</option>'+CFG.units.filter(function(u){return u.kind==='direct';}).map(function(u){return '<option value="'+esc(u.id)+'"'+(r.unit===u.id?' selected':'')+'>'+esc(u.name)+'</option>';}).join('')+'</select></td>'+
       '<td><button class="bc-btn sm" data-act="delRule" data-i="'+i+'">刪除</button></td></tr>';
  });
  h+='</table><div style="margin-top:8px"><button class="bc-btn sm" data-act="addRule">＋新增規則</button></div>'+
     tagTableHtml(rv)+
     '<p class="muted" style="margin-top:10px">本期分類結果：依稽核製程標籤 '+(rv.by_astag||0)+' 筆、自訂規則命中 '+rv.by_rule+' 筆、訂單分析規則 '+rv.by_oa+' 筆、依預設類別 '+rv.by_default+' 筆；單一製程訂單金額中有 '+money(rv.unassigned)+' 無法歸屬到特定製程。</p>';
  $('#bdRules').html(h);
}

/* 人員配置 */
function renderPeople(){
  var h='';
  CFG.units.forEach(function(u){
    var rows=A.filter(function(a){return a.unit===u.id;});
    h+='<div class="ucard '+u.kind+'"><div class="uh"><span class="nm">'+esc(u.name)+'</span><span class="tag">'+(u.kind==='direct'?'直接':'間接')+'</span><span id="uhead_'+esc(u.id)+'" class="muted"></span>'+
       '<span style="margin-left:auto"></span>'+addMemberHtml(u)+'</div><div class="ub">';
    if(!rows.length) h+='<span class="muted">尚無人員。'+(u.kind==='direct'?'期間內沒有報工紀錄':'此部門沒有成員或尚未對應部門')+'，請由右上角「加入人員」設定。</span>';
    else{
      h+='<table class="bt"><tr><th>姓名</th><th>職稱名稱</th><th>基準分參照職稱</th><th>兼任</th><th>有效積分</th><th>預估獎金</th><th></th></tr>';
      rows.forEach(function(a){
        var k=akey(a), op=OPEN[k];
        h+='<tr data-k="'+esc(k)+'"'+(a.off?' style="opacity:.5"':'')+'><td><b>'+esc(a.name)+'</b> '+(a.auto?'<span class="tag auto">自動</span>':'')+(a.off?' <span class="tag">不列入</span>':'')+'</td>'+
          '<td><select data-a="'+esc(k)+'" data-f="title">'+CFG.titles.map(function(t){return '<option'+(a.title===t.name?' selected':'')+'>'+esc(t.name)+'</option>';}).join('')+'</select><br><input type="text" class="bc-in" style="width:170px;margin-top:3px" maxlength="20" placeholder="自訂顯示名稱（選填）" data-a="'+esc(k)+'" data-f="label" value="'+esc(a.label||'')+'"></td>'+
          '<td><select style="min-width:210px" data-a="'+esc(k)+'" data-f="ref"><option value="">（同職稱：'+esc(a.title)+' '+titleOf(a.title).score+' 分）</option>'+CFG.titles.map(function(t){return '<option value="'+esc(t.name)+'"'+(a.ref===t.name?' selected':'')+'>比照 '+esc(t.name)+'（'+t.score+' 分）</option>';}).join('')+'</select></td>'+
          '<td><input type="checkbox" data-a="'+esc(k)+'" data-f="part" '+(a.part?'checked':'')+'> <span class="muted">×'+titleOf(a.ref||a.title).part+'</span></td>'+
          '<td data-pts="'+esc(k)+'"></td><td data-bon="'+esc(k)+'"></td>'+
          '<td style="white-space:nowrap"><button class="bc-btn sm" data-act="togg" data-k="'+esc(k)+'">'+(op?'收合':'技能／能力')+'</button> '+
          '<button class="bc-btn sm" data-act="delA" data-k="'+esc(k)+'">移除</button></td></tr>';
        if(op) h+='<tr class="dtl"><td colspan="7">'+detailHtml(a,u)+'</td></tr>';
      });
      h+='</table>';
    }
    h+='</div></div>';
  });
  $('#units').html(h);
}
function addMemberHtml(u){
  var opts=DATA.ppl.people.map(function(p){return '<option value="'+p.id+'">'+esc(p.dept+' '+p.pos+' '+p.name)+'</option>';}).join('');
  return '<select id="add_'+esc(u.id)+'" data-eg-filter="輸入姓名篩選…" style="max-width:220px"><option value="">＋加入人員…</option>'+opts+'</select> <button class="bc-btn sm" data-act="addA" data-u="'+esc(u.id)+'">加入</button>';
}
function detailHtml(a,u){
  var k=akey(a), h='';
  if(u.kind==='direct'){
    var ms=DATA.ppl.machines[u.id]||[];
    h+='<div style="margin-bottom:6px"><b>機台技能</b>（依機台勾選本人會的項目；系統預設：架機人員＝架機、生產人員＝上下料）</div><div class="mach-grid">';
    if(!ms.length) h+='<span class="muted">此製程沒有機台資料</span>';
    ms.forEach(function(m){
      var s=a.machines[m.id]||{};
      h+='<div class="mach"><div class="mn">'+esc(m.name)+'</div>'+
        [['solo','全獨立'],['fault','故障排除'],['minor','簡易異常'],['setup','架機'],['load','上下料']].map(function(x){
          return '<label><input type="checkbox" data-a="'+esc(k)+'" data-m="'+m.id+'" data-s="'+x[0]+'" '+(s[x[0]]?'checked':'')+'> '+x[1]+'</label>';}).join('')+'</div>';
    });
    h+='</div>';
  }
  h+='<div style="margin-top:8px"><b>能力等級</b>：';
  var shown=0;
  CFG.abilities.forEach(function(x){
    if(x.units.length&&x.units.indexOf(u.id)<0) return; shown++;
    h+='<label style="margin-right:12px;font-weight:400"><input type="checkbox" data-a="'+esc(k)+'" data-ab="'+esc(x.id)+'" '+(a.abilities.indexOf(x.id)>=0?'checked':'')+'> '+esc(x.name)+'（+'+x.score+'）</label>';
  });
  if(!shown) h+='<span class="muted">此單位沒有可選的能力等級</span>';
  h+='</div><div style="margin-top:8px"><label style="font-weight:600">手動加減積分 <input type="number" step="1" style="width:90px" data-a="'+esc(k)+'" data-f="adj" value="'+num(a.adj)+'"></label>　'+
     '<label style="font-weight:400"><input type="checkbox" data-a="'+esc(k)+'" data-f="off" '+(a.off?'checked':'')+'> 本月不列入計算（例如離職、請長假）</label></div>';
  return h;
}

/* 結果 */
function recalc(){
  var R=compute(); LASTRES=R;
  var d=DATA, rv=d.rev;
  $('#revShowS').text(money(R.S)); $('#revShowF').text(money(R.F));
  $('#poolS').text('獎金池 '+money(R.Ps)); $('#poolF').text('獎金池 '+money(R.Pf));
  $('#splitS').text('直接 '+money(R.pool.dS)+'／間接 '+money(R.pool.iS)+'　（有效提撥率 '+r1(R.effS)+'%）');
  $('#splitF').text('直接 '+money(R.pool.dF)+'／間接 '+money(R.pool.iF)+'　（有效提撥率 '+r1(R.effF)+'%）');
  var ded=[]; if(CFG.deduct_out) ded.push('全製扣除外包 '+money(R.out)+'（全製計提基準 '+money(R.Bf)+'）'); if(CFG.deduct_cost) ded.push('依比例扣除粗估成本 '+money(CFG.cost)+'（單一基準 '+money(R.Bs)+'、全製基準 '+money(R.Bf)+'）');
  $('#dedInfo').text(ded.length?ded.join('；'):'未啟用任何扣除，提撥基準＝營業額。單一計提基準 '+money(R.Bs)+'、全製計提基準 '+money(R.Bf));
  $('#boostPill').text(R.plantHit?'已觸發 +'+CFG.boost.add_rate+'%':'未觸發（'+R.over+'/'+R.active+' 超標）').css({background:R.plantHit?'#DD5138':'',color:R.plantHit?'#fff':''});
  $('#boostInfo').text('超標單位 '+R.over+' / 有人員的單位 '+R.active+'；'+(R.scaled<1?'總提撥率已達上限，兩類獎金池等比例縮減為 '+r1(R.scaled*100)+'%。':'總獎金池 '+money(R.poolAll)+'，占總營業額 '+(R.totalRev>0?r1(R.poolAll/R.totalRev*100):0)+'%。'));
  // KPI
  var avgRate=R.totalRev>0?r1(R.poolAll/R.totalRev*100):0, persons={};
  A.forEach(function(a){if(!a.off) persons[a.uid]=1;});
  $('#kpis').html(
   '<div class="kpi"><div class="t">統計期間總營業額</div><div class="v">'+money(R.totalRev)+'</div><div class="s">'+(CFG.rev_source==='ship'?'出貨金額':'訂單金額（'+(CFG.date_basis==='ship_date'?'出貨日':'接單日')+'）')+'　合計 '+r1(R.totalRev/10000)+' 萬</div></div>'+
   '<div class="kpi dark"><div class="t">原始總獎金池</div><div class="v">'+money(R.poolAll)+'</div><div class="s">平均提撥率 '+avgRate+'%</div></div>'+
   '<div class="kpi warn"><div class="t">未報工／未檢驗削弱總額</div><div class="v">'+money(R.tot.weak)+'</div><div class="s">'+(R.poolAll>0?r1(R.tot.weak/R.poolAll*100):0)+'%　不分配予其他單位</div></div>'+
   '<div class="kpi good"><div class="t">實際總發放獎金</div><div class="v">'+money(R.tot.actual)+'</div><div class="s">全廠共 '+Object.keys(persons).length+' 人'+(R.tot.unalloc>1?'　（未分配 '+money(R.tot.unalloc)+'，無人員的單位）':'')+'</div></div>'+
   '<div class="kpi"><div class="t">實際發放結構</div><div class="s" style="font-size:13px;margin-top:6px">直接實發　<b>'+money(R.tot.direct)+'</b><br>間接實發　<b>'+money(R.tot.indirect)+'</b></div></div>');
  // 資料提醒
  var n=[];
  if(rv.noprice) n.push('<b>'+rv.noprice+'</b> 筆'+(CFG.rev_source==='ship'?'出貨':'訂單')+'沒有單價，金額以 0 計算（會低估營業額）。');
  if(rv.unbound_cnt&&(CFG.rev_source==='ship'||CFG.date_basis==='ship_date')) n.push(CFG.rev_source==='ship'?'<b>'+rv.unbound_cnt+'</b> 筆出貨尚未綁定訂單（金額 '+money(rv.unbound_amt)+'），單一／全製依「同料號最近一張訂單」的加工項目推測。':'期間內有 <b>'+rv.unbound_cnt+'</b> 筆出貨（金額 '+money(rv.unbound_amt)+'）尚未綁定訂單，無法計入「訂單金額（出貨日基準）」，建議到「快速出貨」綁定。');
  if(rv.excluded) n.push('已排除狀態不計的訂單／出貨 '+rv.excluded+' 筆。');
  var low=[]; CFG.units.forEach(function(u){var q=d.rates.units[u.id]; if(u.kind==='direct'&&q&&q.need>0&&q.rate<80) low.push(u.name+' '+q.rate+'%（缺 '+q.missing+'/'+q.need+' 站）');});
  if(low.length) n.push('報工率偏低的製程：'+esc(low.join('、'))+'。（細節可到「機台與人員效率分析」的缺漏清單查）');
  if(d.rates.qc.need&&d.rates.qc.rate<80) n.push('品管未檢驗：'+d.rates.qc.missing+'／'+d.rates.qc.need+' 站有移轉單卻沒有 QC 檢驗（檢驗率 '+d.rates.qc.rate+'%）。');
  var noppl=CFG.units.filter(function(u){return !R.U[u.id].heads;}).map(function(u){return u.name;});
  if(noppl.length) n.push('尚無人員的單位（其池占比不參與分配）：'+esc(noppl.join('、'))+'。');
  $('#notes').html(n.length?'<div class="notes">資料提醒<ul><li>'+n.join('</li><li>')+'</li></ul></div>':'');
  // 單位標題、人員數值
  CFG.units.forEach(function(u){
    var x=R.U[u.id];
    $('#uhead_'+u.id).html('人數 '+x.heads+'　總有效積分 '+r1(x.pts)+(x.cap?' / 上限 '+r1(x.cap):'')+(x.overPct>0?' <span class="tag warn">超標 '+r1(x.overPct)+'%</span>':'')+'　池 '+money(x.orig)+'→<b>'+money(x.actual)+'</b>'+(x.rate<100?' <span class="tag warn">'+x.rsrc+'率 '+r1(x.rate)+'%</span>':''));
  });
  A.forEach(function(a){var k=akey(a);$('[data-pts="'+k+'"]').text(a.off?'—':r1(a._pts||0));$('[data-bon="'+k+'"]').html(a.off?'—':'<b>'+money(a._bonus||0)+'</b>');});
  // 長條圖
  function bars(kind){
    var arr=CFG.units.filter(function(u){return u.kind===kind;}), mx=0;
    arr.forEach(function(u){mx=Math.max(mx,R.U[u.id].orig);});
    return arr.map(function(u){var x=R.U[u.id], w=mx>0?x.orig/mx*100:0, a=x.orig>0?x.actual/x.orig:1;
      return '<div class="barrow"><div class="lb"><span>'+esc(u.name)+' <span class="muted">（'+(x.rsrc?x.rsrc+'率 '+r1(x.rate)+'%':'')+(x.rsrc?'· ':'')+x.heads+' 人）</span></span><b>'+money(x.actual)+(x.weak>1?' <span style="color:#DD5138">(−'+money(x.weak)+')</span>':'')+'</b></div>'+
        '<div class="bar" style="width:'+Math.max(2,w)+'%"><i class="a" style="width:'+(a*100)+'%"></i><i class="w" style="width:'+((1-a)*100)+'%"></i></div></div>';}).join('');
  }
  $('#barD').html(bars('direct')); $('#barI').html(bars('indirect'));
  // 員工總表
  var P={};
  A.forEach(function(a){if(a.off||!R.U[a.unit])return; var p=P[a.uid]=P[a.uid]||{name:a.name,list:[],pts:0,bon:0}; var u=unitOf(a.unit); p.list.push({u:u,a:a}); p.pts+=a._pts||0; p.bon+=a._bonus||0;});
  var plist=Object.keys(P).map(function(k){return P[k];});
  var order={}; CFG.units.forEach(function(u,i){order[u.id]=(u.kind==='direct'?0:1000)+i;});
  plist.sort(function(x,y){return order[x.list[0].u.id]-order[y.list[0].u.id]||y.bon-x.bon;});
  var th='<table class="bt"><tr><th>姓名</th><th>所屬單位（有效積分）</th><th>累計有效積分</th><th>各單位實領</th><th>總實領獎金</th></tr>';
  plist.forEach(function(p){
    p.list.sort(function(a,b){return order[a.u.id]-order[b.u.id];});
    var multi=p.list.length>1;
    th+='<tr><td><b>'+esc(p.name)+'</b>'+(multi?' <span class="tag">跨單位</span>':'')+'</td><td>'+p.list.map(function(x){return esc(x.u.name)+' '+r1(x.a._pts)+'分'+(x.a.part?'(兼)':'');}).join(' / ')+'</td>'+
        '<td>'+r1(p.pts)+'</td><td>'+(multi?p.list.map(function(x){return esc(x.u.name)+' '+money(x.a._bonus);}).join(' / '):'—')+'</td><td><b>'+money(p.bon)+'</b></td></tr>';
  });
  $('#peopleTbl').html(th+'</table>'); $('#peopleCnt').text(plist.length+' 人');
}
function renderAll(){
  renderClassCards(); renderDed(); renderBoost(); renderTitles(); renderSkills(); renderAbil(); renderUnits(); renderRules(); renderPeople(); recalc();
  if(DIRTY) markDirty(); else $('#saveState').text('');
  $('#basisBox').toggle(CFG.rev_source==='order');
}

/* ───────── 事件 ───────── */
$(document).on('input change','[data-path]',function(ev){
  var $e=$(this), p=$e.data('path'), t=$e.data('type'), v;
  if(t==='chk') v=$e.prop('checked')?1:0;
  else if(t==='num') v=num($e.val());
  else if(t==='numnull') v=$e.val()===''?null:num($e.val());
  else if(t==='ints') v=String($e.val()).split(/[,\s，]+/).map(Number).filter(function(x){return x>0;});
  else if(t==='multi') v=$e.find('option:selected').map(function(){return this.value;}).get();
  else if(t==='multiint') v=$e.find('option:selected').map(function(){return +this.value;}).get();
  else v=$e.val();
  if(p==='rev_source'||p==='date_basis'){ if(CFG){CFG[p]=v;markDirty();load(false);} return; }
  if(p.indexOf('machine_mult.')===0){CFG.machine_mult[p.split('.')[1]]=v; markDirty(); recalc(); return;}
  setPath(CFG,p,v);
  // range 與 number 同步
  $('[data-path="'+p+'"]').not(this).each(function(){ if($(this).is('[type=range],[type=number]')) $(this).val(v); });
  if(p==='rev_override.on'||p==='out_override.on'){ renderClassCards(); renderDed(); }
  markDirty(); recalc();
  if(ev.type==='change' && /^(units\.\d+\.name|titles\.\d+\.name|abilities\.\d+\.(name|units))/.test(p)) { renderPeople(); recalc(); }
});
$(document).on('change','[data-a]',function(){
  var $e=$(this), k=$e.data('a'), a=A.filter(function(x){return akey(x)===k;})[0]; if(!a) return;
  if($e.data('f')==='title') a.title=$e.val();
  else if($e.data('f')==='ref') a.ref=$e.val();
  else if($e.data('f')==='label') a.label=$e.val();
  else if($e.data('f')==='part'){ a.part=$e.prop('checked')?1:0; }
  else if($e.data('f')==='off') a.off=$e.prop('checked')?1:0;
  else if($e.data('f')==='adj') a.adj=num($e.val());
  else if($e.data('m')!=null){
    var m=String($e.data('m')), s=$e.data('s'); a.machines[m]=a.machines[m]||{};
    a.machines[m][s]=$e.prop('checked')?1:0;
    if(s==='solo'&&a.machines[m].solo){['fault','minor','setup','load'].forEach(function(z){a.machines[m][z]=0;});}
    else if(s!=='solo'&&a.machines[m][s]){a.machines[m].solo=0;}
  }
  else if($e.data('ab')!=null){var id=String($e.data('ab')),i=a.abilities.indexOf(id); if($e.prop('checked')){if(i<0)a.abilities.push(id);}else if(i>=0)a.abilities.splice(i,1);}
  a.auto=0; markDirty();
  if($e.data('m')!=null||$e.data('f')==='off'||$e.data('f')==='part'||$e.data('f')==='title'||$e.data('f')==='ref'){ renderPeople(); }
  recalc();
});
$(document).on('click','[data-act]',function(){
  var $e=$(this), act=$e.data('act'), i=+$e.data('i');
  switch(act){
    case 'addTitle': CFG.titles.push({name:'新職稱',score:60,part:0.5}); renderTitles(); break;
    case 'delTitle': CFG.titles.splice(i,1); renderTitles(); renderPeople(); break;
    case 'addAbil': var mx=0; CFG.abilities.forEach(function(x){mx=Math.max(mx,parseInt(String(x.id).replace(/\D/g,''))||0);}); CFG.abilities.push({id:'a'+(mx+1),name:'新能力',score:5,units:[]}); renderAbil(); renderPeople(); break;
    case 'delAbil': CFG.abilities.splice(i,1); renderAbil(); renderPeople(); break;
    case 'addRule': CFG.class_rules.push({kw:'',cls:'single',unit:''}); renderRules(); break;
    case 'delRule': CFG.class_rules.splice(i,1); renderRules(); break;
    case 'exclSt': var st=+$e.data('st'),ix=CFG.excl_status.indexOf(st); if($e.prop('checked')){if(ix<0)CFG.excl_status.push(st);}else if(ix>=0)CFG.excl_status.splice(ix,1); markDirty(); $e.closest('.acc').find('.muted:last').text('已變更排除狀態，請按「重新抓取資料」套用。'); return;
    case 'addUnit':
      var k=$e.data('k'), id=(k==='direct'?'d_':'i_')+Date.now().toString(36);
      CFG.units.push(k==='direct'?{id:id,kind:'direct',name:'新製程',ptypes:[],pnos:[],mtypes:[],kw:'',share_s:10,share_f:10,cap:150,proc_mult:1,rate:null,weaken:1}:{id:id,kind:'indirect',name:'新部門',dept_ids:[],share_s:10,share_f:10,cap:150,qc:0,rate:null});
      renderUnits(); renderRules(); renderSkills(); renderPeople(); break;
    case 'delUnit':
      if(!confirm('確定刪除單位「'+CFG.units[i].name+'」？該單位的人員配置也會一併移除。')) return;
      var uid=CFG.units[i].id; CFG.units.splice(i,1); A=A.filter(function(a){return a.unit!==uid;}); renderUnits(); renderRules(); renderSkills(); renderPeople(); break;
    case 'autoShare':
      var by=DATA.rev.by_unit||{}, tot=0; for(var q in by) tot+=by[q];
      if(tot<=0){alert('本期沒有可歸屬到製程的單一製程訂單金額（請確認訂單加工項目與各製程的「訂單關鍵字」）。');return;}
      CFG.units.forEach(function(u){if(u.kind==='direct') u.share_s=r1((by[u.id]||0)/tot*100);});
      renderUnits(); break;
    case 'togg': var kk=String($e.data('k')); OPEN[kk]=!OPEN[kk]; renderPeople(); recalc(); return;
    case 'delA':
      var key=String($e.data('k')), a=A.filter(function(x){return akey(x)===key;})[0];
      if(a&&confirm('將「'+a.name+'」從此單位移除？')){ A=A.filter(function(x){return akey(x)!==key;}); (CFG.removed=CFG.removed||[]).push(key); renderPeople(); }
      break;
    case 'addA':
      var u2=String($e.data('u')), sel=$('#add_'+u2), pid=+sel.val(); if(!pid){alert('請先選擇要加入的人員');return;}
      if(A.some(function(x){return x.uid===pid&&x.unit===u2;})){alert('此人已在該單位');return;}
      var p=DATA.ppl.people.filter(function(x){return x.id===pid;})[0], uu=unitOf(u2), tn='組員';
      CFG.titles.forEach(function(t){if(p.pos===t.name||(p.pos&&p.pos.indexOf(t.name)>=0&&t.name.length>tn.length))tn=t.name;});
      A.push({uid:pid,name:p.name,unit:u2,title:tn,part:0,machines:{},abilities:[],adj:0,off:0,auto:0});
      CFG.removed=(CFG.removed||[]).filter(function(x){return x!==pid+'|'+u2;}); renderPeople(); break;
  }
  markDirty(); recalc();
});
$(document).on('click','.acc > .hd',function(){ $(this).parent().toggleClass('open'); $(this).find('.arr').text($(this).parent().hasClass('open')?'收合 ▴':'展開 ▾'); });
$('#btnHelp').on('click',function(){$('#helpMask').addClass('show');});
$('#helpMask').on('click',function(e){if(e.target===this)$(this).removeClass('show');});
$('[data-q]').on('click',function(){
  var d=new Date(), y=d.getFullYear(), m=d.getMonth();
  if($(this).data('q')==='last'){m--; if(m<0){m=11;y--;}}
  var f=new Date(y,m,1), t=new Date(y,m+1,0);
  function s(x){return x.getFullYear()+'-'+String(x.getMonth()+1).padStart(2,'0')+'-'+String(x.getDate()).padStart(2,'0');}
  $('#from').val(s(f)); $('#to').val(s(t)); load(false);
});
$('#btnLoad').on('click',function(){load(false);});
$('#from,#to').on('change',function(){ if($('#from').val()&&$('#to').val()) load(false); });
$('#btnSave').on('click',function(){
  CFG.assigns=A.map(cleanAssign);
  $('#btnSave').prop('disabled',true);
  $.ajax({url:API,method:'POST',dataType:'json',data:{action:'save',csrf:CSRF,cfg:JSON.stringify(CFG)}}).done(function(r){
    if(!r.ok){alert(r.error||'儲存失敗');return;}
    DIRTY=false; $('#saveState').text('已儲存').css('color','#8A6A1E'); setTimeout(function(){if(!DIRTY)$('#saveState').text('');},2500);
  }).fail(function(x){var m='儲存失敗';try{var j=JSON.parse(x.responseText);m=j.error||m; if(j.code==='CSRF')m+='\n請重新整理頁面';}catch(e){}alert(m);})
  .always(function(){$('#btnSave').prop('disabled',false);});
});
window.addEventListener('beforeunload',function(e){ if(DIRTY){e.preventDefault();e.returnValue='';} });
load(true);
})();
</script>
<?php endif; ?>
</body>
</html>
