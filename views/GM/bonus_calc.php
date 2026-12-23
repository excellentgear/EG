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
details > summary.adv-sum { display:inline-block; list-style:none; cursor:pointer; background:var(--sand); color:var(--brown); border-radius:6px; padding:3px 10px; font-size:12px; font-weight:600; border:1px solid #E2C894; }
details > summary.adv-sum::-webkit-details-marker { display:none; }
details > summary.adv-sum:hover { background:#EBD3A6; }
details[open] > summary.adv-sum { background:var(--amber); color:#fff; }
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
.row2 input[type=range] { flex:1; min-width:120px; }
.muted { color:#8a7355; font-size:12px; }
.tabs { display:flex; gap:4px; flex-wrap:wrap; margin:14px 0 10px; border-bottom:2px solid var(--line); }
.tabs button { border:0; background:transparent; padding:9px 20px; font-weight:700; color:#8a7355; border-bottom:3px solid transparent; margin-bottom:-2px; cursor:pointer; font-size:14px; }
.tabs button:hover { background:var(--cream); }
.tabs button.on { color:var(--brown); border-bottom-color:var(--amber); background:var(--cream); }
.tp { display:none; } .tp.on { display:block; }
.chip { border:1px solid #D9A66A; background:#FFF8EC; color:#6B4A1F; border-radius:14px; padding:3px 12px; font-size:12px; cursor:pointer; margin:2px 3px 2px 0; }
.chip:hover { background:#F7E0BD; } .chip.on { background:#C8741A; color:#fff; border-color:#C8741A; font-weight:700; }
.chip .n { opacity:.75; margin-left:5px; font-size:11px; }
.acc { background:#fff; border:1px solid var(--line); border-radius:12px; margin:8px 0; }
.acc > .hd { padding:11px 16px; cursor:pointer; display:flex; align-items:center; gap:10px; font-weight:700; }
.seg { display:inline-flex; background:#F4E6CB; border-radius:999px; padding:3px; gap:2px; }
.seg button { border:0; background:transparent; color:#8a5a2b; padding:3px 14px; font-size:12px; border-radius:999px; cursor:pointer; line-height:1.5; white-space:nowrap; }
.seg button:hover:not(:disabled) { background:#EBD3A6; }
.seg.sm { padding:1px; gap:1px; }
.seg.sm button { padding:0 8px; font-size:11px; line-height:1.5; }
.seg button.cur { background:#fff; color:#8a5a2b; font-weight:700; }
.seg button.on { background:#D98A33; color:#fff; font-weight:700; box-shadow:0 1px 2px rgba(0,0,0,.2); }
.seg button.on.ex { background:#DD5138; }
.seg button:disabled { opacity:.4; cursor:default; }
.right_col input[type=text], .right_col input[type=number], .right_col input[type=date], .right_col select, .right_col textarea { border:1px solid #E3D3B5 !important; border-radius:10px !important; padding:5px 11px; background:#fff; color:var(--brown); min-height:32px; box-sizing:border-box; transition:border-color .15s, box-shadow .15s; }
.right_col input[type=text]:focus, .right_col input[type=number]:focus, .right_col input[type=date]:focus, .right_col select:focus { outline:none; border-color:var(--amber) !important; box-shadow:0 0 0 3px rgba(217,138,51,.18); }
.right_col select[multiple] { padding:4px; }
.right_col input[type=range] { -webkit-appearance:none; appearance:none; height:6px; border-radius:3px; border:0 !important; padding:0; min-height:0; outline:none; cursor:pointer;
  background:linear-gradient(to right,#D98A33 0,#D98A33 var(--p,50%),#EBDCC0 var(--p,50%),#EBDCC0 100%); }
.right_col input[type=range]::-webkit-slider-thumb { -webkit-appearance:none; width:18px; height:18px; border-radius:50%; background:#fff; border:3px solid #D98A33; box-shadow:0 1px 3px rgba(0,0,0,.3); }
.right_col input[type=range]::-moz-range-thumb { width:12px; height:12px; border-radius:50%; background:#fff; border:3px solid #D98A33; }
.right_col input[type=range]:disabled { opacity:.45; }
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
.tag { display:inline-block !important; width:auto !important; max-width:none !important; float:none !important; font-size:11px; line-height:1.5 !important; height:auto !important; padding:1px 8px !important; margin:0 2px 0 0 !important; border-radius:9px; background:var(--sand) !important; color:var(--brown) !important; }
.tag:before, .tag:after { display:none !important; }
.mchip { display:inline-block; background:var(--sand); border-radius:12px; padding:4px 10px; margin:3px; font-size:12px; line-height:1.6; }
.mchip input { width:56px; }
.seg button { white-space:nowrap; line-height:1.5; }
.tag.warn { background:var(--coral) !important; color:#fff !important; } .tag.auto { background:#F0A24B !important; color:#fff !important; } .tag.ok { background:#EBD9A8 !important; }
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
.to-top { position:fixed; right:22px; bottom:26px; width:44px; height:44px; border:0; border-radius:50%; background:var(--amber); color:#fff; font-size:18px; box-shadow:0 3px 10px rgba(90,58,16,.35); cursor:pointer; z-index:10050; display:none; align-items:center; justify-content:center; }
.to-top:hover { background:var(--amber-d); }
.to-top.show { display:flex !important; }
@media print { .to-top { display:none !important; } }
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
    <?php if ($canAdmin): ?><button class="bc-btn pri" id="btnSave"><i class="fa fa-save"></i> 立即儲存</button><?php endif; ?></div>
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

<div class="tabs" id="mainTabs">
  <button type="button" class="on" data-tab="res"><i class="fa fa-bar-chart"></i> 試算結果</button>
  <button type="button" data-tab="pts"><i class="fa fa-sliders"></i> 積分設定</button>
  <button type="button" data-tab="unit"><i class="fa fa-sitemap"></i> 單位設定</button>
  <button type="button" data-tab="cls"><i class="fa fa-tags"></i> 訂單分類</button>
  <button type="button" data-tab="ppl"><i class="fa fa-users"></i> 人員配置</button>
  <button type="button" data-tab="qa"><i class="fa fa-exclamation-triangle"></i> 異常扣分</button>
</div>

<div class="tp on" id="tp_res">
  <div class="grid2">
    <div class="card"><h4>直接人員各製程（實發 vs. 報工削弱）</h4><div id="barD"></div></div>
    <div class="card"><h4>間接人員各部門獎金池分佈</h4><div id="barI"></div></div>
  </div>
  <div class="card"><h4><i class="fa fa-list"></i> 員工跨單位合計總表 <span class="pill" id="peopleCnt"></span></h4><div id="sumTabs" style="margin-bottom:8px"></div><div style="overflow:auto" id="peopleTbl"></div></div>
</div>

<div class="tp" id="tp_pts">
  <div class="card"><h4>職稱基本積分與兼任倍數</h4><div id="bdTitles"></div></div>
  <div class="card"><h4>直接人員：技能積分、製程倍數與各機台倍數</h4><div id="bdSkills"></div></div>
  <div class="card"><h4>跨部門「能力等級」 <span class="muted" style="font-weight:400">例：堆高機證照 +5 分，不乘製程或機台倍數</span></h4><div id="bdAbil"></div></div>
</div>

<div class="tp" id="tp_unit"><div class="card"><h4>單位設定（製程／部門）</h4><div id="bdUnits"></div></div></div>

<div class="tp" id="tp_cls"><div class="card"><h4>訂單「單一／全製」分類規則與資料來源</h4><div id="bdRules"></div></div></div>

<div class="tp" id="tp_qa">
  <div class="card"><h4><i class="fa fa-exclamation-triangle"></i> 異常扣積分設定（串聯「品質異常處理單」）</h4><div id="qaSet"></div></div>
  <div class="card"><h4>本期自動建立的異常單與人員認定 <span class="pill" id="qaCnt"></span></h4><div id="qaList" style="overflow:auto"></div></div>
</div>

<div class="tp" id="tp_ppl">
  <p class="muted">系統已依期間內報工紀錄（直接製程）與部門組織（間接部門）帶入人員，<span class="tag auto">自動</span> 標示的是系統建議；沒有資料的單位（例如司機）請自行「加入人員」。自動帶入的人員若不屬於該單位，勾選「排除」即不列入該單位的人數與計算。</p>
  <div id="unassigned"></div>
  <div id="pTabs"></div>
  <div id="units"></div>
</div>
<?php endif; ?>
</div><!-- /right_col -->
</div></div>

<button type="button" class="to-top" id="toTop" title="回頂端" aria-label="回頂端"><i class="fa fa-arrow-up"></i></button>

<div class="mask" id="helpMask"><div class="box help-doc">
  <h4>獎金制度試算 使用說明</h4>
  <h5>這頁在做什麼</h5>
  <p>依「訂單分類＋營業額提撥」試算每位員工的獎金：先算兩類獎金池（單一製程／全製程），再分給直接製程與間接部門，最後依個人有效積分分配。所有拉桿與設定改了立刻重算，並在停止操作約 1.5 秒後自動儲存（右上角會顯示儲存狀態；「立即儲存」鈕可手動立刻存）。</p>
  <h5>系統自動帶入的資料</h5>
  <ul>
    <li><b>營業額</b>：可選「訂單金額」或「出貨金額」。訂單金額再選日期基準＝接單日或出貨日（出貨日依「最早一筆已綁定該訂單的出貨日期」，出貨尚未綁定訂單的筆數會在上方提醒）。已暫停／取消訂單（狀態 6）自動排除，可在「分類規則與資料來源」增加其他排除狀態。</li>
    <li><b>單一／全製</b>：第一優先是訂單追蹤的「稽核製程標籤（AS 認定）」，認定為單一或全製可在「分類規則與資料來源」修改（含「不列入」）；單一製程預設依標籤的製程歸屬單位。沒有設定標籤的訂單，才依製程文字：逐項指定、您設定的關鍵字、「訂單分析」既有關鍵字，都判不出來才用預設類別。</li>
    <li><b>外包金額</b>：製程移轉單中，移出方不是廠內加工廠商的加工金額合計（同「製程移轉一覽表」）。</li>
    <li><b>報工率</b>：與「機台與人員效率分析」同一套判定——期間內有移轉單或有 QC 檢驗的廠內站別，沒有任何報工者算缺報工；報工率＝1－缺報工站數÷應報工站數。品管另以「有移轉單卻沒有 QC 檢驗」的比例做未檢驗削弱。報工率可在單位設定手動覆寫，不想套用削弱的單位（例如包裝不走報工系統）可取消勾選。</li>
    <li><b>頁內分頁</b>：下方分成「試算結果／積分設定／單位設定／訂單分類／人員配置」五個分頁。單位固定帶入系統的製程大類（直接）與部門（間接），可設定排除；直接與間接的池占比總和上限各 100%，直接單位的單一池占比會依訂單金額自動計算、其餘製程依手動權重分配剩餘比例。人員配置可逐位勾「排除」，尚未設定在任何製程／部門的人員會提示。職稱清單取自「部門與職稱設定」，職稱順序越上面基本積分不可低於下面（序號／ID ≥ 90 不受限）。</li>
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
var DV=0, SAVING=false, LOADING=false, ATIMER=null;
function markDirty(){
  DIRTY=true; DV++;
  if(!CAN){ $('#saveState').text('有變更（僅試算，無儲存權限）').css('color','#DD5138'); return; }
  $('#saveState').text('變更將自動儲存…').css('color','#DD5138');
  clearTimeout(ATIMER); ATIMER=setTimeout(doSave,1500);
}
function doSave(manual){
  if(!CAN||!CFG) return;
  if(SAVING||LOADING){ clearTimeout(ATIMER); ATIMER=setTimeout(doSave,800); return; }
  clearTimeout(ATIMER);
  var v=DV; SAVING=true;
  CFG.assigns=A.map(cleanAssign);
  $('#saveState').text('儲存中…').css('color','#8a7355');
  $.ajax({url:API,method:'POST',dataType:'json',data:{action:'save',csrf:CSRF,cfg:JSON.stringify(CFG)}}).done(function(r){
    if(!r.ok){ $('#saveState').text('自動儲存失敗：'+(r.error||'')).css('color','#DD5138'); return; }
    if(DV===v){ DIRTY=false; var d=new Date(); $('#saveState').text('已自動儲存 '+String(d.getHours()).padStart(2,'0')+':'+String(d.getMinutes()).padStart(2,'0')+':'+String(d.getSeconds()).padStart(2,'0')).css('color','#8A6A1E'); }
    else { clearTimeout(ATIMER); ATIMER=setTimeout(doSave,500); }
  }).fail(function(x){var m='自動儲存失敗';try{var j=JSON.parse(x.responseText);m=j.error||m; if(j.code==='CSRF')m+='（請重新整理頁面）';}catch(e){} $('#saveState').text(m).css('color','#DD5138');})
  .always(function(){SAVING=false;});
}

/* ───────── 取資料 ───────── */
function load(first){
  NProgress.start(); LOADING=true;
  var body={action:'load',from:$('#from').val(),to:$('#to').val()};
  if(CFG){CFG.assigns=A.map(cleanAssign);body.cfg=JSON.stringify(CFG);}
  $('#btnLoad').prop('disabled',true);
  $.ajax({url:API,method:'POST',data:body,dataType:'json'}).done(function(r){
    if(!r.ok){alert(r.error||'載入失敗');return;}
    var keepDirty=DIRTY;
    CFG=r.cfg; DATA=r.data; CSRF=r.csrf; MKC=null;
    if(CFG.machine_mult&&Array.isArray(CFG.machine_mult)) CFG.machine_mult={};
    if(!CFG.machine_ov||Array.isArray(CFG.machine_ov)) CFG.machine_ov={};
    if(!CFG.machine_skill||Array.isArray(CFG.machine_skill)) CFG.machine_skill={};
    CFG.qa_ded=CFG.qa_ded||{}; var qd=CFG.qa_ded; if(!qd.cause||Array.isArray(qd.cause)) qd.cause={}; if(!qd.opt||Array.isArray(qd.opt)) qd.opt={};
    if(qd.on==null) qd.on=0; if(qd.base_n==null) qd.base_n=100; if(qd.max_pct==null) qd.max_pct=50; if(!qd.mode) qd.mode='sum'; if(qd.default_pct==null) qd.default_pct=0;
    if(!CFG.tag_over||Array.isArray(CFG.tag_over)) CFG.tag_over={};
    if(!CFG.astag_map||Array.isArray(CFG.astag_map)) CFG.astag_map={};
    A=(CFG.assigns||[]).map(normAssign);
    var have={},rem={};A.forEach(function(a){have[akey(a)]=1;});(CFG.removed||[]).forEach(function(k){rem[k]=1;});
    DATA.ppl.suggest.forEach(function(s){var k=s.uid+'|'+s.unit;if(!have[k]&&!rem[k]){var n=normAssign(s);n.auto=1;n.manual=0;A.push(n);}});
    if(first){$('#revSource').val(CFG.rev_source);$('#dateBasis').val(CFG.date_basis);}
    var sg={}; DATA.ppl.suggest.forEach(function(x){sg[x.uid+'|'+x.unit]=x;});
    A.forEach(function(a){
      var k=akey(a);
      a.ref=''; a.label='';
      if(a.manual===undefined) a.manual=sg[k]?0:1;
      if(!a.manual&&sg[k]){ a.title=sg[k].title||a.title; }
    });
    var ovU={}; A.forEach(function(a){ if(a.part_ov) ovU[a.uid]=1; });
    A.forEach(function(a){ var k=akey(a); if(!a.manual&&sg[k]&&!ovU[a.uid]) a.part=+sg[k].part?1:0; });
    mergePeople();
    DIRTY=keepDirty;
    // 局部更新不跳動：保留捲動位置與製程文字篩選條件
    var sy=window.pageYOffset||document.documentElement.scrollTop||0, tq=$('#tagQ').val()||'', tf=$('#tagF').val()||'';
    renderAll();
    if(tq||tf){ $('#tagQ').val(tq); $('#tagF').val(tf); tagFilter(); }
    window.scrollTo(0,sy); requestAnimationFrame(function(){ window.scrollTo(0,sy); });
  }).fail(function(x){var m='載入失敗';try{m=JSON.parse(x.responseText).error||m;}catch(e){}alert(m);})
  .always(function(){LOADING=false;NProgress.done();$('#btnLoad').prop('disabled',false);});
}
function normAssign(s){
  var m=s.machines; if(!m||Array.isArray(m)) m={};
  return {uid:s.uid,name:s.name,unit:s.unit,title:s.title||'組員',ref:s.ref||'',label:s.label||'',part:+s.part?1:0,part_ov:+s.part_ov?1:0,machines:m,abil:(s.abil&&!Array.isArray(s.abil))?s.abil:{},manual:s.manual===undefined?undefined:(+s.manual?1:0),adj:num(s.adj),off:+s.off?1:0,auto:s.auto?1:0};
}
function cleanAssign(a){return {uid:a.uid,name:a.name,unit:a.unit,title:a.title,ref:a.ref,label:a.label,part:a.part,part_ov:a.part_ov?1:0,machines:a.machines,abil:a.abil,manual:a.manual?1:0,adj:a.adj,off:a.off};}

/* ───────── 公式（對應規格書） ───────── */
/* 同一人在多個製程／部門：相同機台、相同能力等級的勾選自動連動 */
function abilApplies(x,unitId){ return !x.units||!x.units.length||x.units.indexOf(unitId)>=0; }
function unitHasMach(unitId,mid){ return (DATA.ppl.machines[unitId]||[]).some(function(m){return String(m.id)===String(mid)&&!m.excl;}); }
function syncPerson(a){
  A.forEach(function(b){
    if(b===a||b.uid!==a.uid) return;
    CFG.abilities.forEach(function(x){
      if(!abilApplies(x,a.unit)||!abilApplies(x,b.unit)) return;
      b.abil=b.abil||{}; var v=(a.abil||{})[x.id];
      if(v&&v.length) b.abil[x.id]=v.slice(); else delete b.abil[x.id];
    });
    for(var mid in (a.machines||{})){
      if(!unitHasMach(a.unit,mid)||!unitHasMach(b.unit,mid)) continue;
      b.machines=b.machines||{}; b.machines[mid]=JSON.parse(JSON.stringify(a.machines[mid]));
    }
  });
}
function mergePeople(){
  var by={}; A.forEach(function(a){ (by[a.uid]=by[a.uid]||[]).push(a); });
  Object.keys(by).forEach(function(uid){
    var rows=by[uid]; if(rows.length<2) return;
    CFG.abilities.forEach(function(x){
      var rs=rows.filter(function(r){return abilApplies(x,r.unit);}); if(rs.length<2) return;
      var u={}; rs.forEach(function(r){ ((r.abil||{})[x.id]||[]).forEach(function(k){u[k]=1;}); });
      var arr=Object.keys(u); if(!arr.length) return;
      rs.forEach(function(r){ r.abil=r.abil||{}; r.abil[x.id]=arr.slice(); });
    });
    var mids={}; rows.forEach(function(r){ for(var m in (r.machines||{})) mids[m]=1; });
    Object.keys(mids).forEach(function(mid){
      var rs=rows.filter(function(r){return unitHasMach(r.unit,mid);}); if(rs.length<2) return;
      var src=null; rs.forEach(function(r){ var m=(r.machines||{})[mid]; if(m&&['solo','fault','minor','setup','load'].some(function(k){return m[k];})) src=src||m; });
      if(!src) return;
      rs.forEach(function(r){ r.machines=r.machines||{}; var m=r.machines[mid]; if(!m||!['solo','fault','minor','setup','load'].some(function(k){return m[k];})) r.machines[mid]=JSON.parse(JSON.stringify(src)); });
    });
  });
}
function mskOk(mid,k){ var a=(CFG.machine_skill||{})[mid]; return !a||a.indexOf(k)>=0; }
var MKC=null;
function mgKeyOf(mid){
  if(!MKC){ MKC={}; for(var uid in (DATA.ppl.machines||{})) (DATA.ppl.machines[uid]||[]).forEach(function(m){ MKC[String(m.id)]=uid+'|'+(m.model||m.name); }); }
  return MKC[String(mid)]||('m|'+mid);
}
function mgIds(unitId,mid){
  var l=(DATA.ppl.machines[unitId]||[]).filter(function(m){return !m.excl;}), me=null;
  l.forEach(function(m){ if(String(m.id)===String(mid)) me=m; });
  if(!me) return [String(mid)];
  var k=me.model||me.name; return l.filter(function(m){return (m.model||m.name)===k;}).map(function(m){return String(m.id);});
}
function personPts(a,u){
  var t=titleOf(a.ref||a.title), base=t.score*(a.part?num(t.part,0.5):1), mach=0, ab=0, sk=CFG.skills;
  if(u.kind==='direct'){
    var seenG={};
    for(var mid in a.machines){
      var s=a.machines[mid]; if(!s) continue;
      var mov=(CFG.machine_ov||{})[mid]; if(mov&&mov.excl) continue;
      var sum=(s.solo&&mskOk(mid,'solo'))?num(sk.solo):((s.fault&&mskOk(mid,'fault'))?num(sk.fault):0)+((s.minor&&mskOk(mid,'minor'))?num(sk.minor):0)+((s.setup&&mskOk(mid,'setup'))?num(sk.setup):0)+((s.load&&mskOk(mid,'load'))?num(sk.load):0);
      var mm=(CFG.machine_mult&&CFG.machine_mult[mid]!=null)?num(CFG.machine_mult[mid],1):1;
      var tu=(mov&&mov.unit&&unitOf(mov.unit))||u;
      var gv=sum*mm*num(tu.proc_mult,1), gk=mgKeyOf(mid);
      // 同型號只計一次（取最高）
      if(seenG[gk]==null){ seenG[gk]=gv; } else if(gv>seenG[gk]) seenG[gk]=gv;
    }
    for(var g0 in seenG) mach+=seenG[g0];
  }
  CFG.abilities.forEach(function(x){
    if(x.units.length&&x.units.indexOf(u.id)<0) return;
    var lv=(a.abil||{})[x.id]||[], r=x.ratios||{};
    lv.forEach(function(k){ ab+=num(x.score)*num(r[k])/100; });
  });
  var tot=Math.max(0,base+mach+ab+num(a.adj));
  var qd=(QAD[a.uid+'|'+a.unit]||{ded:0}).ded; a._qad=qd;
  return qd>0?tot*(1-qd/100):tot;
}
/* ───────── 異常扣積分 ───────── */
var QAD={};
function qaCatPct(id){
  var cm=CFG.qa_ded.cause, cats=(DATA.qa&&DATA.qa.cats)||[], by={}; cats.forEach(function(c){by[c.id]=c;});
  var cur=id, g=0; while(cur!=null&&g++<6){ if(num(cm[cur])>0) return num(cm[cur]); cur=by[cur]?by[cur].parent:null; } return 0;
}
function qaOrderRatio(o){
  var q=CFG.qa_ded, cp=0, op=0;
  (o.cats||[]).forEach(function(c){ cp=Math.max(cp,qaCatPct(c)); });
  (o.opts||[]).forEach(function(i){ op=Math.max(op,num(q.opt[i])); });
  var r=(cp>0)?(q.mode==='max'?Math.max(cp,op):cp+op):num(q.default_pct);
  return {cp:cp,op:op,ratio:Math.min(100,r)};
}
function computeQa(){
  QAD={}; var q=CFG.qa_ded; if(!q||!+q.on||!DATA.qa) return;
  var ur=DATA.qa.unit_reports||{};
  (DATA.qa.orders||[]).forEach(function(o){
    var rr=qaOrderRatio(o); o._r=rr;
    (o.persons||[]).forEach(function(p){
      var n=num(ur[p.unit]), dil=n>0?Math.min(1,num(q.base_n,100)/n):1, d=rr.ratio*p.share*dil, k=p.uid+'|'+p.unit;
      p._dil=dil; p._ded=d;
      var x=QAD[k]=QAD[k]||{ded:0,items:[]}; x.ded=Math.min(num(q.max_pct,50),x.ded+d); x.items.push({no:o.no,d:d});
    });
  });
}
function capTotalMax(){ return Math.min(num(CFG.cap_total),Math.max(num(CFG.cap_s),num(CFG.cap_f))); }
function capTotalLimit(){ return Math.max(num(CFG.cap_s),num(CFG.cap_f)); }
function compute(){
  computeQa();
  var c=CFG, rv=DATA.rev;
  var S=c.rev_override.on?num(c.rev_override.single):rv.single, F=c.rev_override.on?num(c.rev_override.full):rv.full;
  var out=c.out_override.on?num(c.out_override.amount):DATA.out.amount;
  var totalRev=S+F, S1=S, F1=F;
  var ra=DATA.ra||{}, sr=(S+F)>0?S/(S+F):0.5;
  function raPart(o){ o=o||{single:0,full:0,unk:0}; return {s:num(o.single)+num(o.unk)*sr, f:num(o.full)+num(o.unk)*(1-sr)}; }
  var rp=raPart(ra.ret), ap=raPart(ra.allow);
  if(c.deduct_ret){ S1=Math.max(0,S1-rp.s); F1=Math.max(0,F1-rp.f); }
  if(c.deduct_allow){ S1=Math.max(0,S1-ap.s); F1=Math.max(0,F1-ap.f); }
  if(c.deduct_out) F1=Math.max(0,F1-out);
  var Bs=S1, Bf=F1;
  if(c.deduct_cost){var r=(S1+F1)>0?S1/(S1+F1):0.5; Bs=Math.max(0,S1-num(c.cost)*r); Bf=Math.max(0,F1-num(c.cost)*(1-r));}
  var U={}; c.units.forEach(function(u){U[u.id]={u:u,heads:0,pts:0,rows:[]};});
  A.forEach(function(a){var x=U[a.unit]; if(!x||a.off||x.u.excl)return; a._pts=personPts(a,x.u); x.heads++; x.pts+=a._pts; x.rows.push(a);});
  // 超標加權
  var active=0, over=0;
  var AS=autoShares();
  c.units.forEach(function(u){
    var x=U[u.id]; x.cap=num(u.cap)*x.heads; x.overPct=(x.cap>0&&x.pts>x.cap)?(x.pts-x.cap)/x.cap*100:0;
    x.steps=Math.floor(x.overPct/Math.max(0.1,num(c.boost.over_pct,10)));
    var bS=(u.kind==='direct')?num(AS.base[u.id]):num(u.share_s);
    x.adjS=bS>0?bS+x.steps*num(c.boost.add_pool):0;
    var bF=(u.kind==='direct')?num(AS.baseF[u.id]):num(u.share_f);
    x.adjF=bF>0?bF+x.steps*num(c.boost.add_pool):0;
    if(x.heads>0){active++; if(x.overPct>0) over++;}
  });
  var plantHit=active>0&&(over/active*100>=num(c.boost.plant_pct,50))&&over>0;
  var add=plantHit?num(c.boost.add_rate):0;
  var effS=Math.min(num(c.rate_s)+add,num(c.cap_s)), effF=Math.min(num(c.rate_f)+add,num(c.cap_f));
  var Ps=Bs*effS/100, Pf=Bf*effF/100, scaled=1;
  if(totalRev>0&&(Ps+Pf)/totalRev*100>capTotalMax()&&(Ps+Pf)>0){scaled=capTotalMax()*totalRev/100/(Ps+Pf);Ps*=scaled;Pf*=scaled;}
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
    x.rows.forEach(function(a){a._bonus=x.pts>0?x.actual*a._pts/x.pts:0; a._weak=x.pts>0?x.weak*a._pts/x.pts:0; a._orig=x.pts>0?x.orig*a._pts/x.pts:0;});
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
    return '<div class="row2"><label>營業額</label><b style="font-size:20px" id="revShow'+k+'"></b><span id="revAdj'+k+'" style="margin-left:6px"></span><span class="muted">'+cnt+' 筆'+(rv.noprice?'（全部訂單中 '+rv.noprice+' 筆未填單價）':'')+'</span></div>'+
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
   '<hr style="margin:10px 0">'+raHtml()+
   '<div class="muted" id="dedInfo"></div>');
}
function raHtml(){
  var ra=DATA.ra||{}, c=CFG, r=ra.ret||{}, a=ra.allow||{};
  function line(o){ return '單一 '+money(o.single||0)+'／全製 '+money(o.full||0)+'／無法判斷 '+money(o.unk||0)+'（依單一／全製營業額比例分攤）'; }
  return '<div class="row2"><label>區間退貨總金額</label><b>'+money(r.total||0)+'</b><span class="muted">'+(r.cnt||0)+' 筆退貨單（來源：退貨單 IR）</span></div>'+
    '<div class="muted" style="margin:-4px 0 6px 126px;font-size:12px">'+line(r)+'</div>'+
    '<div class="row2"><label>先扣除退貨</label><input type="checkbox" data-path="deduct_ret" data-type="chk" '+(c.deduct_ret?'checked':'')+'> <span class="muted">從營業額扣除後再計算獎金池；判斷得出單一／全製者直接扣該類</span></div>'+
    '<div class="row2"><label>區間折讓總金額</label><b>'+money(a.total||0)+'</b><span class="muted">'+(a.cnt||0)+' 筆折讓明細（未稅，來源：折讓單）'+(ra.allow_dup>0?'；另有 '+money(ra.allow_dup)+' 的折讓來源為本期已計入的退貨單，不重複計算':'')+'</span></div>'+
    '<div class="muted" style="margin:-4px 0 6px 126px;font-size:12px">'+line(a)+'</div>'+
    '<div class="row2"><label>先扣除折讓</label><input type="checkbox" data-path="deduct_allow" data-type="chk" '+(c.deduct_allow?'checked':'')+'> <span class="muted">從營業額扣除後再計算獎金池</span></div>'+
    (ra.error?'<div class="muted" style="color:#DD5138">退貨／折讓取數失敗：'+esc(ra.error)+'</div>':'');
}
function renderBoost(){
  var b=CFG.boost;
  $('#cardBoost').html(
   '<div class="row2"><label>超標每</label><input type="number" class="bc-in" step="1" data-path="boost.over_pct" data-type="num" value="'+b.over_pct+'"> % → 提高池占比 <input type="number" class="bc-in" step="0.5" data-path="boost.add_pool" data-type="num" value="'+b.add_pool+'"> 個百分點</div>'+
   '<div class="row2"><label>全廠超標達</label><input type="number" class="bc-in" step="5" data-path="boost.plant_pct" data-type="num" value="'+b.plant_pct+'"> % 單位 → 強制提高提撥率 <input type="number" class="bc-in" step="0.1" data-path="boost.add_rate" data-type="num" value="'+b.add_rate+'"> %</div>'+
   '<div class="row2"><label>總提撥率上限</label><input type="number" class="bc-in" step="0.1" data-path="cap_total" data-type="num" max="'+capTotalLimit()+'" value="'+Math.min(num(CFG.cap_total),capTotalLimit())+'"> % <span class="muted" id="capTotalHint">（占總營業額，超過時兩類獎金池等比例縮減；最高不得超過單一／全製提撥率上限中較高者 '+capTotalLimit()+'%）</span></div>'+
   '<div class="row2"><label>報工削弱</label><label style="min-width:0;font-weight:400"><input type="checkbox" data-path="weaken_direct" data-type="chk" '+(CFG.weaken_direct?'checked':'')+'> 直接製程套用報工率</label> <label style="min-width:0;font-weight:400"><input type="checkbox" data-path="qc_weaken" data-type="chk" '+(CFG.qc_weaken?'checked':'')+'> 品管套用未檢驗削弱</label></div>'+
   '<div class="muted" id="boostInfo"></div>');
}
function renderTitles(){
  var h='<p class="muted">職稱清單自動取自「部門與職稱設定」（已排除 ID 99），要增減職稱請到該頁調整。職稱順序越上面，基本積分不可低於下面的職稱（職稱序號／ID ≥ 90 者不受此限）；超出範圍會自動修正為上下限。</p><div id="titleMsg" class="muted" style="color:#DD5138;min-height:16px"></div><table class="bt"><tr><th>職稱</th><th>預設職務基本積分</th><th>不受防呆限制</th><th>兼任預設倍數</th></tr>';
  CFG.titles.forEach(function(t,i){
    h+='<tr><td><b>'+esc(t.name)+'</b>'+(t.free_base?' <span class="tag">序號≥90 預設不受限</span>':'')+'</td>'+
       '<td><input type="number" min="0" step="5" data-tscore="'+i+'" value="'+t.score+'"></td>'+
       '<td>'+(t.free_base?'<span class="muted">—</span>':'<label style="margin:0;font-weight:400"><input type="checkbox" data-tfree="'+i+'" '+(t.free_ov?'checked':'')+'> 不受限</label>')+'</td>'+
       '<td><span class="seg">'+[0.75,0.5,0.25].map(function(v){return '<button type="button" class="'+(num(t.part)===v?'on':'')+'" data-tpart="'+i+'" data-v="'+v+'">×'+v+'</button>';}).join('')+'</span></td></tr>';
  });
  $('#bdTitles').html(h+'</table>');
}
function titleBounds(i){
  var t=CFG.titles[i]; if(t.free) return [0,1e9];
  var hi=1e9, lo=0, k;
  for(k=i-1;k>=0;k--){ if(!CFG.titles[k].free){hi=num(CFG.titles[k].score);break;} }
  for(k=i+1;k<CFG.titles.length;k++){ if(!CFG.titles[k].free){lo=num(CFG.titles[k].score);break;} }
  return [lo,hi];
}
var MG={};
function mLabel(m){ var parts=[m.field_no||m.name]; if(m.cname&&m.cname!==parts[0]) parts.push(m.cname); if(m.model&&m.model!==parts[0]&&m.model!==m.cname) parts.push('型號 '+m.model); return parts.join(' ／ '); }
function machDetail(u,list){
  var units=CFG.units.filter(function(x){return x.kind==='direct'&&!x.excl;});
  return '<table class="bt" style="margin-top:6px"><tr><th>現場編號</th><th>機台名稱</th><th>型號</th><th>資產編號</th><th>歸屬／處理</th></tr>'+list.map(function(m){
    var cur=m.excl?'__x':(m.moved_from?u.id:'');
    var opts='<option value="">'+(m.moved_from?'恢復原製程（'+esc((unitOf(m.moved_from)||{name:'?'}).name)+'）':'維持在此製程')+'</option><option value="__x"'+(m.excl?' selected':'')+'>排除（不列入計算）</option>'+
      units.filter(function(x){return x.id!==m.orig;}).map(function(x){return '<option value="'+esc(x.id)+'"'+(m.moved_from&&x.id===u.id?' selected':'')+'>改歸「'+esc(x.name)+'」</option>';}).join('');
    return '<tr'+(m.excl?' style="opacity:.55"':'')+'><td><b>'+esc(m.field_no||m.name)+'</b></td><td>'+esc(m.cname||'')+'</td><td>'+esc(m.model||'')+'</td><td>'+esc(m.asset_no||'')+'</td><td><select data-mov="'+esc(m.id)+'">'+opts+'</select>'+(m.excl?' <span class="tag">已排除</span>':'')+(m.moved_from?' <span class="tag">由「'+esc((unitOf(m.moved_from)||{name:'?'}).name)+'」移入</span>':'')+'</td></tr>';}).join('')+'</table>';
}
$(document).on('change','[data-msk]',function(){
  var pr=String($(this).data('msk')).split('|'), key=pr[0]+'|'+pr[1], k=pr[2], ids=MG[key]||[]; if(!ids.length) return;
  var cur=((CFG.machine_skill||{})[ids[0]]||['solo','fault','minor','setup','load']).slice(), ix=cur.indexOf(k);
  if($(this).prop('checked')){ if(ix<0) cur.push(k); } else if(ix>=0) cur.splice(ix,1);
  CFG.machine_skill=CFG.machine_skill||{};
  ids.forEach(function(id){ if(cur.length>=5) delete CFG.machine_skill[id]; else CFG.machine_skill[id]=cur.slice(); });
  markDirty(); renderPeople(); recalc();
});
$(document).on('change','[data-mov]',function(){
  var id=String($(this).data('mov')), v=$(this).val(); CFG.machine_ov=CFG.machine_ov||{};
  if(!v) delete CFG.machine_ov[id]; else if(v==='__x') CFG.machine_ov[id]={excl:1,unit:''}; else CFG.machine_ov[id]={excl:0,unit:v};
  markDirty(); load(false);
});
function renderSkills(){
  var sk=CFG.skills, lab={solo:'全獨立作業（單選，勾選後取消其餘四項）',fault:'故障排除',minor:'簡易異常排除',setup:'架機',load:'上下料/操作'};
  var h='<div class="row2" style="gap:14px">';
  ['solo','fault','minor','setup','load'].forEach(function(k){h+='<div><label style="display:block;min-width:0">'+lab[k]+'</label><input type="number" min="0" class="bc-in" data-path="skills.'+k+'" data-type="num" value="'+num(sk[k])+'"></div>';});
  h+='</div><p class="muted">個人機台技能分＝該機台勾選技能積分合計 × 機台倍數 × 所屬製程倍數。「全獨立作業」建議積分大於其餘四項加總。機台依「機台型號」歸類，同型號的機台共用同一個倍數。</p>'+
     '<table class="bt"><tr><th style="width:200px">製程</th><th>機台型號（同型號合併顯示）與機台倍數</th></tr>';
  MG={};
  var opn={}; $('#bdSkills details[data-mu]').each(function(){ if(this.open) opn[$(this).attr('data-mu')]=1; });
  CFG.units.forEach(function(u,ui){
    if(u.kind!=='direct'||u.excl) return;
    var msAll=(DATA.ppl.machines[u.id]||[]), ms=msAll.filter(function(m){return !m.excl;}), g={}, order=[];
    ms.forEach(function(m){var key=m.model||m.name; if(!g[key]){g[key]=[];order.push(key);} g[key].push(m);});
    h+='<tr><td><b>'+esc(u.name)+'</b><br><span class="muted">製程倍數</span> <input type="number" class="bc-in" step="0.1" min="0" style="width:70px" data-path="units.'+ui+'.proc_mult" data-type="num" value="'+num(u.proc_mult,1)+'"></td><td>';
    if(!order.length) h+='<span class="muted">此製程尚無機台資料（機台主檔以「機型」對應製程大類）</span>';
    order.forEach(function(key,gi){
      var ids=g[key].map(function(m){return m.id;}), mk=u.id+'|'+gi; MG[mk]=ids;
      var v=(CFG.machine_mult&&CFG.machine_mult[ids[0]]!=null)?CFG.machine_mult[ids[0]]:1;
      h+='<span class="mchip" title="'+esc(g[key].map(function(m){return mLabel(m);}).join('、'))+'"><b>'+esc(key)+'</b> <span class="muted">'+ids.length+' 台</span> ×<input type="number" step="0.1" min="0" style="width:56px" data-mgm="'+esc(mk)+'" value="'+v+'"><span class="muted" style="margin-left:6px;font-size:11px">可勾技能</span> '+[['solo','獨立'],['fault','故障'],['minor','簡易'],['setup','架機'],['load','上下料']].map(function(z){return '<label style="margin:0 3px 0 0;font-weight:400;font-size:11px;white-space:nowrap"><input type="checkbox" data-msk="'+esc(mk)+'|'+z[0]+'" '+(mskOk(ids[0],z[0])?'checked':'')+'>'+z[1]+'</label>';}).join('')+'</span>';
    });
    if(msAll.length) h+='<details data-mu="'+esc(u.id)+'"'+(opn[u.id]?' open':'')+' style="margin-top:6px"><summary class="adv-sum">機台明細／排除／改歸其他製程（'+msAll.length+' 台）</summary>'+machDetail(u,msAll)+'</details>';
    h+='</td></tr>';
  });
  $('#bdSkills').html(h+'</table>');
}
var ABL=[['guide','指導'],['operate','實際操作'],['cert','證照'],['can','會操作']];
function renderAbil(){
  var h='<p class="muted">每個能力等級有「滿分」與四種認定方式的分數比例（指導／實際操作／證照／會操作）。人員配置時可複選認定方式，個人能力分＝Σ（滿分 × 該認定方式比例%）。</p>'+
    '<table class="bt"><tr><th>能力名稱</th><th>滿分</th>'+ABL.map(function(x){return '<th>'+x[1]+' 比例%</th>';}).join('')+'<th>可選單位（不選＝全部單位；可複選、直接＋間接混合）</th><th></th></tr>';
  CFG.abilities.forEach(function(a,i){
    a.ratios=a.ratios||{guide:100,operate:70,cert:50,can:30};
    function chips(kind){
      return CFG.units.filter(function(u){return u.kind===kind&&!u.excl;}).map(function(u){return '<button type="button" class="chip'+(a.units.indexOf(u.id)>=0?' on':'')+'" data-abu="'+i+'" data-u="'+esc(u.id)+'">'+esc(u.name)+'</button>';}).join('');
    }
    h+='<tr><td><input type="text" class="w-wide" data-path="abilities.'+i+'.name" data-type="str" value="'+esc(a.name)+'"></td>'+
       '<td><input type="number" min="0" data-path="abilities.'+i+'.score" data-type="num" value="'+num(a.score)+'"></td>'+
       ABL.map(function(x){return '<td><input type="number" min="0" max="1000" step="5" style="width:70px" data-path="abilities.'+i+'.ratios.'+x[0]+'" data-type="num" value="'+num(a.ratios[x[0]])+'"></td>';}).join('')+
       '<td><div><span class="muted">直接（製程）</span> '+chips('direct')+'</div><div style="margin-top:3px"><span class="muted">間接（部門）</span> '+chips('indirect')+'</div>'+(a.units.length?'':'<div class="muted">目前未選＝全部單位皆可用</div>')+'</td>'+
       '<td><button class="bc-btn sm" data-act="delAbil" data-i="'+i+'">刪除</button></td></tr>';
  });
  $('#bdAbil').html(h+'</table><div style="margin-top:8px"><button class="bc-btn sm" data-act="addAbil">＋新增能力等級</button></div>');
}
var UTAB='direct', UOPN={};
function autoShares(){
  var rv=DATA.rev, by=rv.by_unit||{}, tot=num(rv.single), fb=rv.full_by_unit||{}, ftot=num(rv.full_total);
  var dirs=CFG.units.filter(function(u){return u.kind==='direct'&&!u.excl;}), auto={}, autoSum=0, manSum=0, base={}, fix={}, fixSum=0;
  // 強制池占比：先扣除，再把剩餘比例分給其他製程
  dirs.forEach(function(u){ if(num(u.fix_s)>0){ fix[u.id]=num(u.fix_s); fixSum+=fix[u.id]; } });
  var fscale=fixSum>100?100/fixSum:1, R=Math.max(0,100-fixSum*fscale);
  dirs.forEach(function(u){
    if(fix[u.id]!=null) return;
    var b=num(by[u.id]);
    if(+u.auto_s!==0&&num(u.share_s)>0&&b>0&&tot>0){auto[u.id]=b/tot*R;autoSum+=auto[u.id];} else manSum+=num(u.share_s);
  });
  var scale=autoSum>R?R/autoSum:1, rem=Math.max(0,R-autoSum*scale);
  dirs.forEach(function(u){ base[u.id]=(fix[u.id]!=null)?fix[u.id]*fscale:((auto[u.id]!=null)?auto[u.id]*scale:(manSum>0?rem*num(u.share_s)/manSum:0)); });
  // 全製：依訂單綁定 BOM 的廠內製程自動計算（自動須先設定手動比例）
  var autoF={}, aFSum=0, mFSum=0, baseF={};
  dirs.forEach(function(u){ var b=num(fb[u.id]); if(!+u.man_f&&num(u.share_f)>0&&b>0&&ftot>0){autoF[u.id]=b/ftot*100;aFSum+=autoF[u.id];} else mFSum+=num(u.share_f); });
  var fsc=aFSum>100?100/aFSum:1, fRem=Math.max(0,100-aFSum*fsc);
  dirs.forEach(function(u){ baseF[u.id]=(autoF[u.id]!=null)?autoF[u.id]*fsc:(aFSum>0?(mFSum>0?fRem*num(u.share_f)/mFSum:0):num(u.share_f)); });
  return {auto:auto,base:base,autoSum:autoSum,manSum:manSum,rem:rem,fix:fix,fixSum:fixSum,autoF:autoF,baseF:baseF,aFSum:aFSum,mFSum:mFSum};
}
function shareSum(kind,field){
  var s=0; CFG.units.forEach(function(u){ if(u.kind===kind&&!u.excl) s+=num(u[field]); }); return s;
}
function shareTotals(){
  var as=autoShares(), r;
  if(UTAB==='direct'){
    var dirs=CFG.units.filter(function(u){return u.kind==='direct'&&!u.excl;}), sS=0, sF=0;
    dirs.forEach(function(u){ sS+=num(as.base[u.id]); sF+=num(as.baseF[u.id]); });
    var fsum=as.aFSum>0?as.aFSum+(as.mFSum>0?Math.max(0,100-as.aFSum):0):shareSum('direct','share_f');
    r={s:sS,f:fsum,warnS:(as.fixSum>100.001||as.manSum>100.001||sS>100.001),warnF:fsum>100.001};
  } else {
    var a=shareSum('indirect','share_s'), f=shareSum('indirect','share_f');
    r={s:a,f:f,warnS:a>100.001,warnF:f>100.001};
  }
  return r;
}
function shareInfoHtml(){
  var t=shareTotals(), alerts=[];
  if(t.warnS) alerts.push('單一 池占比目前 '+r1(t.s)+'%，超過 100%');
  if(t.warnF) alerts.push('全製 池占比目前 '+r1(t.f)+'%，超過 100%');
  updateShareHdr(t);
  return alerts.length?'<div style="background:#DD5138;color:#fff;border-radius:8px;padding:8px 14px;font-size:14px;font-weight:700">⚠ 池占比超過上限：'+alerts.map(esc).join('；')+'。超過 100% 的部分會讓獎金池分配失真，請調降各單位的占比。</div>':'';
}
function updateShareHdr(t){
  t=t||shareTotals();
  $('#hdrS').html('<span style="color:'+(t.warnS?'#DD5138':'#8a5a2b')+';font-weight:800">'+(t.warnS?'⚠ ':'')+r1(t.s)+'%</span>');
  $('#hdrF').html('<span style="color:'+(t.warnF?'#DD5138':'#8a5a2b')+';font-weight:800">'+(t.warnF?'⚠ ':'')+r1(t.f)+'%</span>');
}
function shareParts(i,u,field){
  var v=num(u[field]), dis=u.excl?' disabled':'';
  return {slider:'<input type="range" min="0" max="100" step="1" value="'+v+'" data-sh="'+i+':'+field+'"'+dis+' style="width:96px;accent-color:#D98A33;display:block">',
          num:'<input type="number" min="0" max="100" step="1" value="'+v+'" data-sh="'+i+':'+field+'"'+dis+' style="width:54px"> %'};
}
/* 左：按鈕＋拉桿＋說明；右：輸入框＋（強制占比） */
function shareLayout(seg,slider,numHtml,note,fix){
  return '<div style="display:flex;gap:14px;align-items:flex-start;white-space:nowrap"><div>'+(seg||'')+(slider?'<div style="margin-top:8px">'+slider+'</div>':'')+(note?'<div class="muted" style="font-size:11px;margin-top:4px">'+note+'</div>':'')+'</div>'+
         '<div>'+(numHtml||'')+(fix?'<div style="margin-top:8px">'+fix+'</div>':'')+'</div></div>';
}
function shareCell(i,u,field){ var p=shareParts(i,u,field); return shareLayout('',p.slider,p.num,'',''); }
function pnoName(id){ var l=DATA.pnolist||[]; for(var k=0;k<l.length;k++) if(+l[k].id===+id) return l[k].name; return '（查無此代號）'; }
function pnoChips(i,u){
  var a=(u.pnos||[]);
  return a.length?a.map(function(id){return '<span class="chip on" style="padding:0 7px;font-size:11px;margin:1px 2px 1px 0;cursor:default">'+esc(id+' '+pnoName(id))+' <a href="javascript:void(0)" data-pdel="'+i+':'+id+'" style="color:#fff;margin-left:3px" title="移除">×</a></span>';}).join(''):'<span class="muted" style="font-size:11px">尚未加入</span>';
}
function pnoPicker(i,u){
  return '<div data-pchips="'+i+'" style="max-width:300px;line-height:1.5">'+pnoChips(i,u)+'</div>'+
    '<input type="text" data-pq="'+i+'" placeholder="輸入代號或名稱…" style="width:170px;margin-top:3px"><div data-pres="'+i+'" style="max-width:300px;line-height:1.5"></div>';
}
function pnoRefresh(i){
  var u=CFG.units[i], q=String($('[data-pq="'+i+'"]').val()||'').toLowerCase().trim().split(/\s+/).filter(Boolean), have=(u.pnos||[]).map(Number), res=[];
  $('[data-pchips="'+i+'"]').html(pnoChips(i,u));
  if(q.length) (DATA.pnolist||[]).forEach(function(p){
    if(res.length>=14||have.indexOf(+p.id)>=0) return;
    var hay=(p.id+' '+p.name).toLowerCase();
    if(q.every(function(w){return hay.indexOf(w)>=0;})) res.push(p);
  });
  $('[data-pres="'+i+'"]').html(res.map(function(p){return '<button type="button" class="chip" style="padding:0 7px;font-size:11px;margin:1px 2px 1px 0" data-padd="'+i+':'+p.id+'">＋'+esc(p.id+' '+p.name)+'</button>';}).join('')+(q.length&&!res.length?'<span class="muted" style="font-size:11px">沒有符合的製程</span>':''));
}
function chipSel(i,field,list,cur){
  var c=(cur||[]).map(Number);
  return '<div style="max-width:300px;line-height:1.5">'+list.map(function(p){
    return '<button type="button" style="padding:0 7px;font-size:11px;margin:1px 2px 1px 0" class="chip'+(c.indexOf(+p.id)>=0?' on':'')+'" data-uchip="'+i+':'+field+':'+p.id+'">'+esc(p.name)+'</button>';}).join('')+'</div>';
}
function fCell(i,u,AS){
  if(u.kind!=='direct') return shareCell(i,u,'share_f');
  var hasF=num((DATA.rev.full_by_unit||{})[u.id])>0, canF=num(u.share_f)>0, on=!+u.man_f&&canF&&hasF;
  var seg='<span class="seg sm"><button type="button" class="'+(on?'on':'')+'" data-ufauto="'+i+'" data-v="1"'+(canF?'':' disabled title="請先切到手動並設定比例，才能使用自動"')+'>自動</button><button type="button" class="'+(on?'':'on')+'" data-ufauto="'+i+'" data-v="0">手動</button></span> ';
  if(!hasF){ var p0=shareParts(i,u,'share_f'); return shareLayout('',p0.slider,p0.num,'',''); }
  if(on) return shareLayout(seg,'','<b>'+r1(AS.baseF[u.id]||0)+'%</b>','依訂單BOM廠內製程','');
  var pt=shareParts(i,u,'share_f');
  return shareLayout(seg,pt.slider,pt.num,(AS.aFSum>0&&!u.excl?'<span data-shn="'+i+':f">手動權重；實際 '+r1(AS.baseF[u.id]||0)+'%'+(hasF?'':'（無自動資料）')+'</span>':''),'');
}
function renderUnits(){
  UOPN={}; $('#bdUnits details[data-uu]').each(function(){ if(this.open) UOPN[$(this).attr('data-uu')]=1; });
  var AS=autoShares();
  var h='<div class="tabs" style="margin-top:0"><button type="button" class="'+(UTAB==='direct'?'on':'')+'" data-utab="direct">直接單位（製程大類）</button><button type="button" class="'+(UTAB==='indirect'?'on':'')+'" data-utab="indirect">間接單位（部門）</button></div>'+
    '<p class="muted">單位固定帶入系統的「製程大類」（直接）與「部門」（間接），可設定排除，被排除的單位自動移到最下方且不列入計算。直接與間接各自的池占比總和上限為 100%。'+
    (UTAB==='direct'?'直接單位的「單一」池占比：有訂單金額可自動歸屬的製程自動計算占比，其餘製程依手動權重分配「100% − 自動占比」。':'')+'「報工率」留空＝使用系統抓到的實際值。</p>'+
    '<div class="row2" style="background:var(--cream);border:1px solid var(--line);border-radius:10px;padding:8px 12px"><b>＋手動新增'+(UTAB==='direct'?'製程':'部門')+'</b><input type="text" id="nuName" maxlength="30" placeholder="單位名稱（例：磨銳、倉儲二組）" style="width:210px">'+
      '<select id="nuMap" style="min-width:180px"><option value="">（不對應'+(UTAB==='direct'?'製程大類':'部門')+'）</option>'+(UTAB==='direct'?DATA.ptypes:DATA.depts).map(function(p){return '<option value="'+p.id+'">'+esc(p.name)+'</option>';}).join('')+'</select>'+
      '<button type="button" class="bc-btn pri sm" data-act="addUnit2">新增單位</button><span class="muted">自訂單位與系統帶入的單位用法相同，方便細分。</span></div>'+
    '<div id="shareInfo" style="margin:6px 0">'+shareInfoHtml()+'</div>'+
    '<div style="overflow:auto"><table class="bt"><tr><th>使用／排除</th><th>單位</th><th>池占比　單一 <span id="hdrS"></span></th><th>池占比　全製 <span id="hdrF"></span></th><th>人均積分上限</th><th>報工率／檢驗率%</th><th>套用削弱</th><th>對應</th></tr>';
  var idx=[]; CFG.units.forEach(function(u,i){ if(u.kind===UTAB) idx.push(i); });
  idx.sort(function(a,b){return (CFG.units[a].excl?1:0)-(CFG.units[b].excl?1:0)||a-b;});
  idx.forEach(function(i){
    var u=CFG.units[i], ar=null, nd='';
    if(u.kind==='direct'){var q=DATA.rates.units[u.id]; if(q){ar=q.rate;nd=q.need?q.missing+'/'+q.need+' 站缺報工':'無資料';}}
    else if(u.qc){ar=DATA.rates.qc.rate;nd=DATA.rates.qc.missing+'/'+DATA.rates.qc.need+' 站未檢驗';}
    var ssCell;
    if(u.kind==='direct'){
      var hasAuto=num((DATA.rev.by_unit||{})[u.id])>0;
      var fixOn=num(u.fix_s)>0, canAutoS=num(u.share_s)>0&&!fixOn;
      var segS=(hasAuto&&!fixOn?'<span class="seg sm"><button type="button" class="'+(+u.auto_s!==0&&canAutoS?'on':'')+'" data-uauto="'+i+'" data-v="1"'+(canAutoS?'':' disabled title="請先切到手動並設定比例，才能使用自動（避免無自動資料時比例是未設定的值）"')+'>自動</button><button type="button" class="'+(+u.auto_s===0||!canAutoS?'on':'')+'" data-uauto="'+i+'" data-v="0">手動</button></span>':'');
      var fixH=u.excl?'':'<span class="muted">強制比</span> <input type="number" min="0" max="100" step="1" style="width:54px" data-fx="'+i+'" value="'+num(u.fix_s)+'"> %';
      if(fixOn) ssCell=shareLayout('','',fixH,'','');
      else if(hasAuto&&+u.auto_s!==0&&canAutoS) ssCell=shareLayout(segS,'','<b>'+r1(AS.base[u.id]||0)+'%</b>','依訂單金額',fixH);
      else { var ps=shareParts(i,u,'share_s'); ssCell=shareLayout(segS,ps.slider,ps.num,u.excl?'':'<span data-shn="'+i+':s">手動權重；實際 '+r1(AS.base[u.id]||0)+'%</span>',fixH); }
    } else ssCell=shareCell(i,u,'share_s');
    var map;
    if(u.kind==='direct'){
      map='<details data-uu="'+esc(u.id)+'"'+(UOPN[u.id]?' open':'')+'><summary class="adv-sum">⚙ 進階對應 ▾</summary>'+
          '<div class="muted" style="margin:4px 0 2px">製程大類（可多選，點按切換）</div>'+chipSel(i,'ptypes',DATA.ptypes,u.ptypes)+
          '<div class="muted" style="margin-top:6px">另含製程代號（輸入代號或中文名稱搜尋，可多選）</div>'+pnoPicker(i,u)+
          '<br><span class="muted">機台類型</span> <input type="text" style="width:80px" data-path="units.'+i+'.mtypes" data-type="ints" value="'+esc((u.mtypes||[]).join(','))+'">'+
          '<br><span class="muted">訂單關鍵字</span> <input type="text" style="width:100px" data-path="units.'+i+'.kw" data-type="str" value="'+esc(u.kw||'')+'"></details>';
    } else {
      map='<details data-uu="'+esc(u.id)+'"'+(UOPN[u.id]?' open':'')+'><summary class="adv-sum">⚙ 進階對應 ▾</summary><div class="muted" style="margin:4px 0 2px">對應部門（可多選，點按切換）</div>'+chipSel(i,'dept_ids',DATA.depts,u.dept_ids)+'</details>'+(u.dept_ids&&u.dept_ids.length?'':'<span class="muted">無對應部門，請手動加入人員</span>');
    }
    h+='<tr'+(u.excl?' style="opacity:.55;background:#FBF6EC"':'')+'><td><span class="seg"><button type="button" class="'+(u.excl?'':'on')+'" data-uex="'+i+'" data-v="0">使用</button><button type="button" class="'+(u.excl?'on ex':'')+'" data-uex="'+i+'" data-v="1">排除</button></span></td>'+
      '<td><b>'+esc(u.name)+'</b>'+(u.qc?' <span class="tag">品管</span>':'')+'</td>'+
      '<td style="min-width:200px;white-space:nowrap">'+ssCell+'</td><td style="min-width:200px;white-space:nowrap">'+fCell(i,u,AS)+'</td>'+
      '<td><input type="number" min="0" step="5" data-path="units.'+i+'.cap" data-type="num" value="'+num(u.cap)+'" style="vertical-align:middle"> <span class="muted" style="display:inline-block;vertical-align:middle;font-size:12px;line-height:1.35;white-space:nowrap" data-capinfo="'+i+'"></span><div class="muted" style="font-size:11px;line-height:1.2;margin-top:2px;white-space:nowrap" data-capinfo2="'+i+'"></div></td>'+
      '<td>'+(ar==null?'<span class="muted">—</span>':'<b>'+ar+'%</b>')+'<br><span class="muted">'+esc(nd||'系統自動帶入')+'</span></td>'+
      '<td>'+((u.kind==='direct')?'<input type="checkbox" data-path="units.'+i+'.weaken" data-type="chk" '+(+u.weaken===0?'':'checked')+'>':(u.qc?'<span class="muted">見「品管」開關</span>':''))+'</td>'+
      '<td>'+map+(u.custom?'<br><button class="bc-btn sm" data-act="delUnit2" data-i="'+i+'">刪除此自訂單位</button>':'')+'</td></tr>';
  });
  h+='</table></div>';
  $('#bdUnits').html(h); updateShareHdr(); paintCapInfo();
}
function astagTableHtml(){
  var defs=DATA.astag_defs||[], st={}, rv=DATA.rev, dirs=CFG.units.filter(function(u){return u.kind==='direct'&&!u.excl;}), un={};
  CFG.units.forEach(function(u){un[u.id]=u.name;});
  (rv.astags||[]).forEach(function(a){st[a.key]=a;});
  var seen={}, rows=defs.map(function(d){seen[d.key]=1;return d;});
  (rv.astags||[]).forEach(function(a){ if(!seen[a.key]) rows.push({key:a.key,label:a.label+'（已停用）',defcls:a.cls,defunit:''}); });
  var cn={single:'單一',full:'全製',skip:'不列入'};
  var h='<h4 style="margin:6px 0 6px">訂單標籤歸類　<span class="tag auto" style="font-size:11px">第一優先</span></h4>'+
    '<p class="muted">資料來自訂單追蹤的「稽核製程標籤（AS 認定）」。訂單有設定標籤的，一律先依這裡的認定歸類為單一／全製（點按鈕即可修改；「不列入」＝不計入獎金營業額，例如廠內治具；按「預設」還原）；單一製程的歸屬單位預設依標籤的製程對應，也可改指定。沒有設定標籤的訂單，才依下方的製程文字規則歸類。修改後會自動重新抓取。</p>'+
    '<div><table class="bt"><tr><th>稽核製程標籤</th><th>本期筆數</th><th>本期金額</th><th>預設認定</th><th>目前歸類</th><th>修改認定（點選）</th><th>單一製程歸屬單位</th></tr>';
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
  var tags=rv.tags||[], dirs=CFG.units.filter(function(u){return u.kind==='direct'&&!u.excl;}), un={};
  CFG.units.forEach(function(u){un[u.id]=u.name;});
  var h='<h4 style="margin:16px 0 6px">本期「未設定訂單標籤」訂單的製程文字一覽與歸類（可逐項修改）</h4>'+
    '<p class="muted">列出本期實際出現的製程文字（依金額由大到小，共 '+(rv.tags_total||tags.length)+' 種'+(rv.tags_total>tags.length?'，僅顯示前 '+tags.length+' 種':'')+'）。「目前歸類」是套用上方規則後的結果；在「指定歸類」選了就以逐項指定為準（優先於所有規則），選「（依規則）」即取消指定。修改後會自動重新抓取。</p>'+
    '<div style="display:flex;gap:8px;margin-bottom:6px;flex-wrap:wrap"><input type="text" id="tagQ" class="w-wide" placeholder="輸入製程文字關鍵字篩選…" style="max-width:260px"> <select id="tagF"><option value="">全部歸類</option><option value="single">只看單一</option><option value="full">只看全製</option><option value="over">只看已逐項指定</option></select></div>'+
    '<div><table class="bt" id="tagTbl"><tr><th>製程文字</th><th>筆數</th><th>金額</th><th>目前歸類</th><th>歸類依據</th><th>指定歸類</th></tr>';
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
function unassignedListHtml(rv){
  var l=rv.unassigned_list||[]; if(!l.length) return '';
  var dirs=CFG.units.filter(function(u){return u.kind==='direct'&&!u.excl;});
  return '<div class="notes" style="margin-top:6px"><b>無法歸屬到特定製程的製程文字（'+l.length+' 種）</b>：請在上方新增規則（指定製程），或到「單位設定」補該製程的關鍵字。<table class="bt" style="margin-top:6px"><tr><th>製程文字</th><th>筆數</th><th>金額</th><th>指定歸類（選後自動加入上方規則；全製不需選製程）</th></tr>'+
    l.map(function(x,i){
      var cur='', cc=''; (CFG.class_rules||[]).forEach(function(r){ if(r.kw===x.text){ cur=r.unit||''; cc=r.cls; } });
      var sel=x.text.charAt(0)==='（'?'<span class="muted">—</span>':'<span data-unrow="'+i+'"><select data-unrule="'+i+'" data-k="cls"><option value="">（未指定）</option><option value="single"'+(cc==='single'?' selected':'')+'>單一</option><option value="full"'+(cc==='full'?' selected':'')+'>全製</option></select> '+
        (cc==='single'?'<select data-unrule="'+i+'" data-k="unit"><option value="">（自動判斷）</option>'+dirs.map(function(u){return '<option value="'+esc(u.id)+'"'+(cur===u.id?' selected':'')+'>'+esc(u.name)+'</option>';}).join('')+'</select>':'')+'</span>';
      return '<tr><td>'+esc(x.text)+'</td><td>'+x.cnt+'</td><td>'+money(x.amt)+'</td><td>'+sel+'</td></tr>';}).join('')+'</table></div>';
}
$(document).on('change','[data-unrule]',function(){
  var x=(DATA.rev.unassigned_list||[])[+$(this).data('unrule')]; if(!x) return;
  var $row=$(this).closest('[data-unrow]'), cls=$row.find('[data-k=cls]').val(), un=$row.find('[data-k=unit]').val()||'';
  if($(this).data('k')==='cls') un='';
  var rs=CFG.class_rules, idx=-1;
  rs.forEach(function(r,i){ if(r.kw===x.text) idx=i; });
  if(!cls){ if(idx>=0) rs.splice(idx,1); }
  else if(idx>=0){ rs[idx].cls=cls; rs[idx].unit=cls==='single'?un:''; }
  else rs.push({kw:x.text,ex:'',cls:cls,unit:cls==='single'?un:''});
  markDirty(); load(false);
});
function renderRules(){
  var rv=DATA.rev, c=CFG;
  var h=astagTableHtml()+'<h4 style="margin:6px 0">未設定訂單標籤：依製程文字歸類</h4><div class="row2"><label>判不出來時歸類</label><select data-path="default_class" data-type="str"><option value="single"'+(c.default_class==='single'?' selected':'')+'>單一製程</option><option value="full"'+(c.default_class==='full'?' selected':'')+'>全製程</option></select>'+
    '<label style="min-width:0;font-weight:400"><input type="checkbox" data-path="use_oa_rules" data-type="chk" '+(c.use_oa_rules?'checked':'')+'> 沿用「訂單分析」的全製／單製關鍵字規則</label></div>'+
    '<div class="row2"><label>排除訂單狀態</label><label style="min-width:0;font-weight:400"><input type="checkbox" data-act="exclSt" data-st="6" '+(c.excl_status.indexOf(6)>=0?'checked':'')+'> 暫停／取消（6）</label>'+
    '<label style="min-width:0;font-weight:400"><input type="checkbox" data-act="exclSt" data-st="9" '+(c.excl_status.indexOf(9)>=0?'checked':'')+'> 已結案（9）</label></div>'+
    '<p class="muted">自訂規則優先於訂單分析的規則；關鍵字比對訂單「製程文字」，用「,」或「|」分隔多個，含任一個即符合；「不可包含」欄同樣可填多個，只要出現其中任一個就不列入此分類（必須符合關鍵字且不含排除字才歸入）。「指定製程」只對單一製程的訂單有意義（金額歸到該製程）。</p>'+
    '<table class="bt"><tr><th>關鍵字（任一即可）</th><th>不可包含（任一出現即不列入）</th><th>分類</th><th>指定製程</th><th></th></tr>';
  c.class_rules.forEach(function(r,i){
    h+='<tr><td><input type="text" class="w-wide" data-path="class_rules.'+i+'.kw" data-type="str" value="'+esc(r.kw)+'" placeholder="例：滾齒,插齒"></td>'+
       '<td><input type="text" class="w-wide" data-path="class_rules.'+i+'.ex" data-type="str" value="'+esc(r.ex||'')+'" placeholder="例：外包,治具"></td>'+
       '<td><select data-path="class_rules.'+i+'.cls" data-type="str"><option value="single"'+(r.cls==='single'?' selected':'')+'>單一</option><option value="full"'+(r.cls==='full'?' selected':'')+'>全製</option></select></td>'+
       '<td><select data-path="class_rules.'+i+'.unit" data-type="str"><option value="">（自動判斷）</option>'+CFG.units.filter(function(u){return u.kind==='direct'&&!u.excl;}).map(function(u){return '<option value="'+esc(u.id)+'"'+(r.unit===u.id?' selected':'')+'>'+esc(u.name)+'</option>';}).join('')+'</select></td>'+
       '<td><button class="bc-btn sm" data-act="delRule" data-i="'+i+'">刪除</button></td></tr>';
  });
  h+='</table><div style="margin-top:8px"><button class="bc-btn sm" data-act="addRule">＋新增規則</button></div>'+
     tagTableHtml(rv)+
     '<p class="muted" style="margin-top:10px">本期分類結果：依稽核製程標籤 '+(rv.by_astag||0)+' 筆、自訂規則命中 '+rv.by_rule+' 筆、訂單分析規則 '+rv.by_oa+' 筆、依預設類別 '+rv.by_default+' 筆；單一製程訂單金額中有 '+money(rv.unassigned)+' 無法歸屬到特定製程。</p>'+unassignedListHtml(rv);
  $('#bdRules').html(h);
}

/* 人員配置 */
var PSEL='';
function activeUnits(){ return CFG.units.filter(function(u){return !u.excl;}); }
function unassignedPeople(){
  var have={}; A.forEach(function(a){ if(!a.off) have[a.uid]=1; });
  var seen={}, out=[];
  (DATA.ppl.people||[]).forEach(function(p){ if(have[p.id]||seen[p.id]) return; seen[p.id]=1; out.push(p); });
  return out;
}
function renderPeople(){
  var us=activeUnits(); if(!us.length){ $('#units').html('<span class="muted">沒有使用中的單位</span>'); return; }
  if(!us.some(function(u){return u.id===PSEL;})) PSEL=us[0].id;
  // 未指派提示
  var un=unassignedPeople(), uh='';
  if(un.length){
    var opts=us.map(function(u){return '<option value="'+esc(u.id)+'">'+esc((u.kind==='direct'?'［製程］':'［部門］')+u.name)+'</option>';}).join('');
    uh='<div class="notes"><b>尚有 '+un.length+' 位在職人員未設定在任何製程／部門</b>：'+un.map(function(p){return esc((p.dept||'')+' '+(p.pos||'')+' '+p.name);}).join('、')+'。請逐一指派到對應單位（僅被「排除」而未在其他單位有效的人員也會列在此處）。'+
       '<details open style="margin-top:4px"><summary style="cursor:pointer">名單與指派</summary><table class="bt" style="margin-top:6px"><tr><th>部門／職稱</th><th>姓名</th><th>指派到</th></tr>'+
       un.map(function(p){return '<tr><td>'+esc((p.dept||'')+' '+(p.pos||''))+'</td><td><b>'+esc(p.name)+'</b></td><td><select id="asg_'+p.id+'" data-eg-filter="輸入單位篩選…">'+opts+'</select> <button type="button" class="bc-btn sm" data-act="assignU" data-pid="'+p.id+'">指派</button></td></tr>';}).join('')+
       '</table></details></div>';
  } else uh='<div class="muted" style="margin:6px 0">✔ 所有在職人員都已設定在某個製程或部門。</div>';
  $('#unassigned').html(uh);
  // 單位切換
  function tabs(kind,lbl){
    return '<div style="margin:4px 0"><span class="muted" style="margin-right:6px">'+lbl+'</span>'+us.filter(function(u){return u.kind===kind;}).map(function(u){
      var n=A.filter(function(a){return a.unit===u.id&&!a.off;}).length;
      return '<button type="button" class="chip'+(u.id===PSEL?' on':'')+'" data-ptab="'+esc(u.id)+'">'+esc(u.name)+'<span class="n">'+n+'</span></button>';}).join('')+'</div>';
  }
  $('#pTabs').html(tabs('direct','直接（製程）')+tabs('indirect','間接（部門）'));
  var u=unitOf(PSEL), rows=A.filter(function(a){return a.unit===u.id;});
  var tix={}; CFG.titles.forEach(function(t,i){tix[t.name]=i;});
  rows.sort(function(x,y){ var a=(tix[x.title]!=null?tix[x.title]:999), b=(tix[y.title]!=null?tix[y.title]:999); return a-b||num(x.uid)-num(y.uid); });
  var h='<div class="ucard '+u.kind+'"><div class="uh"><span class="nm">'+esc(u.name)+'</span><span class="tag">'+(u.kind==='direct'?'直接':'間接')+'</span><span id="uhead_'+esc(u.id)+'" class="muted"></span>'+
     '<span style="margin-left:auto"></span>'+addMemberHtml(u)+'</div><div class="ub">';
  if(!rows.length) h+='<span class="muted">尚無人員。'+(u.kind==='direct'?'期間內沒有報工紀錄':'此部門沒有成員或尚未對應部門')+'，請由右上角「加入人員」設定。</span>';
  else{
    h+='<table class="bt"><tr><th>排除</th><th>姓名</th><th>職稱</th><th>職稱基準分</th><th>兼任</th><th>有效積分</th><th>預估獎金</th><th></th></tr>';
    rows.forEach(function(a){
      var k=akey(a), op=OPEN[k];
      h+='<tr data-k="'+esc(k)+'"'+(a.off?' style="opacity:.5"':'')+'><td><input type="checkbox" title="勾選＝不列入此單位的人數與相關計算" data-a="'+esc(k)+'" data-f="off" '+(a.off?'checked':'')+'></td>'+
        '<td><b>'+esc(a.name)+'</b> '+(a.auto?'<span class="tag auto">自動</span>':'')+(a.off?' <span class="tag">已排除</span>':'')+'</td>'+
        (a.manual?
        '<td><select data-a="'+esc(k)+'" data-f="title">'+CFG.titles.map(function(t){return '<option'+(a.title===t.name?' selected':'')+'>'+esc(t.name)+'</option>';}).join('')+'</select></td>'
        :'<td><b>'+esc(a.title)+'</b> <span class="muted" title="自動帶出的人員，職稱與兼任依系統資料，不可更改">🔒系統帶出</span></td>')+
        '<td><b>'+titleOf(a.title).score+'</b> <span class="muted">分'+(a.part?'（兼任×'+titleOf(a.title).part+'＝'+r1(titleOf(a.title).score*num(titleOf(a.title).part,0.5))+'）':'')+'</span></td>'+
        '<td><label style="white-space:nowrap;cursor:pointer"><input type="checkbox" data-a="'+esc(k)+'" data-f="part" '+(a.part?'':'checked')+'> 主職</label> <span class="muted">'+(a.part?'兼任 ×'+titleOf(a.title).part:'')+'</span></td>'+
        '<td data-pts="'+esc(k)+'"></td><td data-bon="'+esc(k)+'"></td>'+
        '<td style="white-space:nowrap"><button class="bc-btn sm" data-act="togg" data-k="'+esc(k)+'">'+(op?'收合':'技能／能力')+'</button> '+
        (a.manual?'<button class="bc-btn sm" data-act="delA" data-k="'+esc(k)+'">移除</button>':'')+'</td></tr>';
      if(op) h+='<tr class="dtl"><td colspan="8">'+detailHtml(a,u)+'</td></tr>';
    });
    h+='</table>';
  }
  h+='</div></div>';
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
    h+='<div style="margin-bottom:6px"><b>機台技能</b>（依機台勾選本人會的項目；系統預設：架機人員＝架機、生產人員＝上下料/操作）</div><div class="mach-grid">';
    if(!ms.length) h+='<span class="muted">此製程沒有機台資料</span>';
    var gm={}, gord=[];
    ms.filter(function(m){return !m.excl;}).forEach(function(m){ var kk=m.model||m.name; if(!gm[kk]){gm[kk]=[];gord.push(kk);} gm[kk].push(m); });
    gord.forEach(function(kk){
      var gl=gm[kk], m=gl[0], s={};
      gl.forEach(function(x){ var q=a.machines[x.id]; if(q) ['solo','fault','minor','setup','load'].forEach(function(z){ if(q[z]) s[z]=1; }); });
      h+='<div class="mach"><div class="mn">'+esc(kk)+(gl.length>1?' <span class="muted">'+gl.length+' 台</span>':'')+'</div>'+
        [['solo','全獨立'],['fault','故障排除'],['minor','簡易異常'],['setup','架機'],['load','上下料/操作']].map(function(x){
          var okk=mskOk(m.id,x[0]);
          return '<label'+(okk?'':' style="opacity:.4" title="此機台型號未開放此技能"')+'><input type="checkbox" data-a="'+esc(k)+'" data-m="'+m.id+'" data-s="'+x[0]+'" '+(s[x[0]]&&okk?'checked':'')+(okk?'':' disabled')+'> '+x[1]+'</label>';}).join('')+'</div>';
    });
    h+='</div>';
  }
  h+='<div style="margin-top:8px"><b>能力等級</b>（可複選認定方式）：</div>';
  var shown=0;
  CFG.abilities.forEach(function(x){
    if(x.units.length&&x.units.indexOf(u.id)<0) return; shown++;
    var lv=(a.abil||{})[x.id]||[], r=x.ratios||{};
    h+='<div style="margin:3px 0"><b>'+esc(x.name)+'</b>（滿分 '+x.score+'）　'+ABL.map(function(z){
      return '<label style="margin-right:12px;font-weight:400"><input type="checkbox" data-abl="'+esc(k)+'|'+esc(x.id)+'|'+z[0]+'" '+(lv.indexOf(z[0])>=0?'checked':'')+'> '+z[1]+'（+'+r1(num(x.score)*num(r[z[0]])/100)+'）</label>';}).join('')+'</div>';
  });
  if(!shown) h+='<span class="muted">此單位沒有可選的能力等級</span>';
  h+='<div style="margin-top:8px"><label style="font-weight:600">手動加減積分 <input type="number" step="1" style="width:90px" data-a="'+esc(k)+'" data-f="adj" value="'+num(a.adj)+'"></label>　'+
     '<span class="muted">要排除此人請勾選列首的「排除」</span></div>';
  return h;
}

/* 結果 */
function paintRanges(){ $('input[type=range]').each(function(){var mn=+this.min||0,mx=(+this.max||100),pc=mx>mn?(+this.value-mn)/(mx-mn)*100:0; this.style.setProperty('--p',pc+'%');}); }
$(document).on('input change','input[type=range]',paintRanges);
function unitCapInfo(u){
  var sk=CFG.skills, rows=A.filter(function(a){return a.unit===u.id&&!a.off;}), cur=0, mx=0;
  rows.forEach(function(a){ cur+=personPts(a,u); });
  var base=0, bt=''; rows.forEach(function(a){ var t=titleOf(a.ref||a.title); if(num(t.score)>base){ base=num(t.score); bt=t.name; } });
  if(!base) CFG.titles.forEach(function(t){ if(num(t.score)>base){ base=num(t.score); bt=t.name; } });
  var mach=0;
  if(u.kind==='direct'){
    (DATA.ppl.machines[u.id]||[]).filter(function(m){return !m.excl;}).forEach(function(m){
      var best=Math.max(mskOk(m.id,'solo')?num(sk.solo):0, (mskOk(m.id,'fault')?num(sk.fault):0)+(mskOk(m.id,'minor')?num(sk.minor):0)+(mskOk(m.id,'setup')?num(sk.setup):0)+(mskOk(m.id,'load')?num(sk.load):0));
      var mm=(CFG.machine_mult&&CFG.machine_mult[m.id]!=null)?num(CFG.machine_mult[m.id],1):1;
      mach+=best*mm*num(u.proc_mult,1);
    });
  }
  var ab=0;
  CFG.abilities.forEach(function(x){
    if(x.units.length&&x.units.indexOf(u.id)<0) return;
    var r=x.ratios||{}; ABL.forEach(function(z){ ab+=num(x.score)*num(r[z[0]])/100; });
  });
  mx=base+mach+ab;
  return {heads:rows.length, avg:rows.length?cur/rows.length:0, max:mx, base:base, bt:bt, mach:mach, ab:ab};
}
function paintCapInfo(){
  CFG.units.forEach(function(u,i){
    var $e=$('[data-capinfo="'+i+'"]'); if(!$e.length) return;
    var c=unitCapInfo(u), over=num(u.cap)>c.max&&c.max>0;
    $e.html('目前 <b>'+r1(c.avg)+'</b> 人均'+(c.heads?'（'+c.heads+' 人）':'')+'<br>可得最高積分 <b>'+r1(c.max)+'</b>');
    $('[data-capinfo2="'+i+'"]').html('（職稱「'+esc(c.bt)+'」 '+r1(c.base)+'＋機台 '+r1(c.mach)+'＋能力 '+r1(c.ab)+'）'+(over?'<br><span style="color:#DD5138;font-weight:700">上限高於理論最高，可能設定過高</span>':''));
  });
}
function recalc(){
  var R=compute(); LASTRES=R; paintRanges(); paintCapInfo();
  var d=DATA, rv=d.rev;
  $('#revShowS').text(money(R.S)); $('#revShowF').text(money(R.F));
  [['S',R.S,R.Bs],['F',R.F,R.Bf]].forEach(function(x){
    var ch=Math.abs(num(x[2])-num(x[1]))>0.5;
    $('#revAdj'+x[0]).html(ch?'<span style="color:#C8741A;font-weight:700">→ 扣除後計提基準 '+money(x[2])+'</span> <span class="muted">（'+(x[2]-x[1]>=0?'+':'−')+money(Math.abs(x[2]-x[1]))+'）</span>':'');
  });
  $('#poolS').text('獎金池 '+money(R.Ps)); $('#poolF').text('獎金池 '+money(R.Pf));
  $('#splitS').text('直接 '+money(R.pool.dS)+'／間接 '+money(R.pool.iS)+'　（有效提撥率 '+r1(R.effS)+'%）');
  $('#splitF').text('直接 '+money(R.pool.dF)+'／間接 '+money(R.pool.iF)+'　（有效提撥率 '+r1(R.effF)+'%）');
  var ded=[]; if(CFG.deduct_ret) ded.push('已先扣除退貨'); if(CFG.deduct_allow) ded.push('已先扣除折讓'); if(CFG.deduct_out) ded.push('全製扣除外包 '+money(R.out)+'（全製計提基準 '+money(R.Bf)+'）'); if(CFG.deduct_cost) ded.push('依比例扣除粗估成本 '+money(CFG.cost)+'（單一基準 '+money(R.Bs)+'、全製基準 '+money(R.Bf)+'）');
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
  var noppl=CFG.units.filter(function(u){return !u.excl&&!R.U[u.id].heads;}).map(function(u){return u.name;});
  if(noppl.length) n.push('尚無人員的單位（其池占比不參與分配）：'+esc(noppl.join('、'))+'。');
  var unp=unassignedPeople(); if(unp.length) n.push('<b>'+unp.length+'</b> 位在職人員尚未設定在任何製程／部門：'+esc(unp.map(function(p){return (p.dept||'')+' '+(p.pos||'')+' '+p.name;}).join('、'))+'（請到「人員配置」分頁指派）。');
  $('#notes').html(n.length?'<div class="notes">資料提醒<ul><li>'+n.join('</li><li>')+'</li></ul></div>':'');
  // 單位標題、人員數值
  CFG.units.forEach(function(u){
    var x=R.U[u.id];
    $('#uhead_'+u.id).html('人數 '+x.heads+'　總有效積分 '+r1(x.pts)+(x.cap?' / 上限 '+r1(x.cap):'')+(x.overPct>0?' <span class="tag warn">超標 '+r1(x.overPct)+'%</span>':'')+'　池 '+money(x.orig)+'→<b>'+money(x.actual)+'</b>'+(x.rate<100?' <span class="tag warn">'+x.rsrc+'率 '+r1(x.rate)+'%</span>':''));
  });
  A.forEach(function(a){var k=akey(a);$('[data-pts="'+k+'"]').text(a.off?'—':r1(a._pts||0));$('[data-bon="'+k+'"]').html(a.off?'—':'<b>'+money(a._bonus||0)+'</b>');});
  // 長條圖
  function bars(kind){
    var arr=CFG.units.filter(function(u){return u.kind===kind&&!u.excl;}), mx=0;
    arr.forEach(function(u){mx=Math.max(mx,R.U[u.id].orig);});
    return arr.map(function(u){var x=R.U[u.id], w=mx>0?x.orig/mx*100:0, a=x.orig>0?x.actual/x.orig:1;
      return '<div class="barrow"><div class="lb"><span>'+esc(u.name)+' <span class="muted">（'+(x.rsrc?x.rsrc+'率 '+r1(x.rate)+'%':'')+(x.rsrc?'· ':'')+x.heads+' 人）</span></span><b>'+money(x.actual)+(x.weak>1?' <span style="color:#DD5138">(−'+money(x.weak)+')</span>':'')+'</b></div>'+
        '<div class="bar" style="width:'+Math.max(2,w)+'%"><i class="a" style="width:'+(a*100)+'%"></i><i class="w" style="width:'+((1-a)*100)+'%"></i></div></div>';}).join('');
  }
  $('#barD').html(bars('direct')); $('#barI').html(bars('indirect'));
  renderSummary(R);
  if($('#tp_qa').hasClass('on')||true) renderQaList();
}
/* ───────── 重畫時保留捲動位置與焦點，避免頁面跳動 ───────── */
function keepView(fn){
  return function(){
    var sy=window.pageYOffset||document.documentElement.scrollTop||0, ae=document.activeElement, sel=null;
    if(ae&&ae.tagName&&/INPUT|SELECT|TEXTAREA/.test(ae.tagName)){
      var attrs=['data-path','data-sh','data-fx','data-a','data-qac','data-qao','data-pq','data-mgm','data-astk','data-tagi','id'];
      for(var i=0;i<attrs.length;i++){ var v=ae.getAttribute(attrs[i]); if(v){ sel='['+attrs[i]+'="'+String(v).replace(/"/g,'\\"')+'"]'; break; } }
    }
    var r=fn.apply(this,arguments);
    window.scrollTo(0,sy); requestAnimationFrame(function(){ window.scrollTo(0,sy); });
    if(sel&&ae&&!document.body.contains(ae)){ var $n=$(sel).first(); if($n.length&&$n.is(':visible')){ try{ $n[0].focus({preventScroll:true}); }catch(e){ $n[0].focus(); } } }
    return r;
  };
}
renderUnits=keepView(renderUnits); renderPeople=keepView(renderPeople); renderSkills=keepView(renderSkills); renderAbil=keepView(renderAbil);
renderRules=keepView(renderRules); renderTitles=keepView(renderTitles); renderClassCards=keepView(renderClassCards); renderDed=keepView(renderDed);
renderBoost=keepView(renderBoost); renderSummary=keepView(renderSummary);
/* ───────── 員工跨單位合計總表（區域內分頁） ───────── */
var SUMTAB='all', SUMDIR='desc', WKDIR='desc';
function renderSummary(R){
  var P={}, usedU={};
  A.forEach(function(a){ if(a.off||!R.U[a.unit]||R.U[a.unit].u.excl) return; var p=P[a.uid]=P[a.uid]||{name:a.name,list:[],pts:0,bon:0,weak:0,orig:0}; var u=unitOf(a.unit); p.list.push({u:u,a:a}); p.pts+=a._pts||0; p.bon+=a._bonus||0; p.weak+=a._weak||0; p.orig+=a._orig||0; usedU[a.unit]=1; });
  var plist=Object.keys(P).map(function(k){return P[k];});
  var order={}; CFG.units.forEach(function(u,i){order[u.id]=(u.kind==='direct'?0:1000)+i;});
  plist.forEach(function(p){ p.list.sort(function(a,b){return order[a.u.id]-order[b.u.id];}); });
  if(SUMTAB!=='all'&&SUMTAB!=='weak'&&!usedU[SUMTAB]) SUMTAB='all';
  var uts=CFG.units.filter(function(u){return !u.excl&&usedU[u.id];});
  var tabs='<span class="seg">'+['all','weak'].map(function(k){return '<button type="button" class="'+(SUMTAB===k?'on':'')+'" data-sumtab="'+k+'">'+(k==='all'?'全部人員':'削弱金額排序')+'</button>';}).join('')+'</span> <span class="muted" style="margin:0 4px">依部門看：</span>'+
    uts.map(function(u){return '<button type="button" class="chip'+(SUMTAB===u.id?' on':'')+'" data-sumtab="'+esc(u.id)+'">'+esc(u.name)+'<span class="n">'+R.U[u.id].heads+'</span></button>';}).join('');
  $('#sumTabs').html(tabs);
  var h='', cnt=plist.length;
  var sortBtn=function(lbl,dirVar,key){ return '<button type="button" class="bc-btn sm" data-sumsort="'+key+'">'+lbl+(dirVar==='desc'?' ▼ 高→低':' ▲ 低→高')+'</button>'; };
  if(SUMTAB==='all'){
    plist.sort(function(x,y){return SUMDIR==='desc'?y.bon-x.bon:x.bon-y.bon;});
    h='<div style="margin-bottom:6px">'+sortBtn('依總實領獎金排序',SUMDIR,'sum')+'</div><table class="bt"><tr><th>#</th><th>姓名</th><th>所屬單位（有效積分）</th><th>累計有效積分</th><th>各單位實領</th><th>總實領獎金</th></tr>';
    plist.forEach(function(p,i){ var multi=p.list.length>1;
      h+='<tr><td>'+(i+1)+'</td><td><b>'+esc(p.name)+'</b>'+(multi?' <span class="tag">跨單位</span>':'')+'</td><td>'+p.list.map(function(x){return esc(x.u.name)+' '+r1(x.a._pts)+'分'+(x.a.part?'(兼)':'')+(x.a._qad>0?'<span class="tag warn" title="異常扣積分">−'+r1(x.a._qad)+'%</span>':'');}).join(' / ')+'</td>'+
        '<td>'+r1(p.pts)+'</td><td>'+(multi?p.list.map(function(x){return esc(x.u.name)+' '+money(x.a._bonus);}).join(' / '):'—')+'</td><td><b>'+money(p.bon)+'</b></td></tr>'; });
    h+='</table>';
  } else if(SUMTAB==='weak'){
    var wl=plist.filter(function(p){return p.weak>0.5;}); cnt=wl.length;
    wl.sort(function(x,y){return WKDIR==='desc'?y.weak-x.weak:x.weak-y.weak;});
    h='<div style="margin-bottom:6px">'+sortBtn('依削弱金額排序',WKDIR,'weak')+' <span class="muted">削弱＝依報工率／未檢驗率扣減的獎金，預設削弱多的在上</span></div><table class="bt"><tr><th>#</th><th>姓名</th><th>各單位削弱</th><th>削弱合計</th><th>削弱前應得</th><th>實領</th><th>削弱比</th></tr>';
    wl.forEach(function(p,i){
      h+='<tr><td>'+(i+1)+'</td><td><b>'+esc(p.name)+'</b></td><td>'+p.list.filter(function(x){return x.a._weak>0.5;}).map(function(x){return esc(x.u.name)+' '+money(x.a._weak)+'（'+(R.U[x.u.id].rsrc||'')+'率 '+r1(R.U[x.u.id].rate)+'%）';}).join(' / ')+'</td><td style="color:#DD5138"><b>'+money(p.weak)+'</b></td><td>'+money(p.orig)+'</td><td>'+money(p.bon)+'</td><td>'+(p.orig>0?r1(p.weak/p.orig*100):0)+'%</td></tr>'; });
    h+='</table>'+(wl.length?'':'<p class="muted">目前沒有任何人被削弱。</p>');
  } else {
    var u=unitOf(SUMTAB), x=R.U[SUMTAB], rows=plist.filter(function(p){return p.list.some(function(y){return y.u.id===SUMTAB;});}); cnt=rows.length;
    rows.forEach(function(p){ p._here=p.list.filter(function(y){return y.u.id===SUMTAB;})[0].a; });
    rows.sort(function(a,b){return SUMDIR==='desc'?b._here._bonus-a._here._bonus:a._here._bonus-b._here._bonus;});
    h='<div class="notes" style="margin-bottom:8px"><b>'+esc(u.name)+'</b>　部門總金額：池 '+money(x.orig)+' → <b>實發 '+money(x.actual)+'</b>'+(x.weak>1?'（削弱 −'+money(x.weak)+'）':'')+'　人數 '+x.heads+'　總有效積分 '+r1(x.pts)+'</div>'+
      '<div style="margin-bottom:6px">'+sortBtn('依本部門金額排序',SUMDIR,'sum')+'</div><table class="bt"><tr><th>#</th><th>姓名</th><th>職稱</th><th>本部門有效積分</th><th>本部門金額</th><th>跨單位總金額</th><th>其他單位金額</th></tr>';
    rows.forEach(function(p,i){ var a=p._here, others=p.list.filter(function(y){return y.u.id!==SUMTAB;});
      h+='<tr><td>'+(i+1)+'</td><td><b>'+esc(p.name)+'</b>'+(others.length?' <span class="tag">跨單位</span>':'')+'</td><td>'+esc(a.title)+(a.part?'（兼）':'')+'</td><td>'+r1(a._pts)+(a._qad>0?' <span class="tag warn">異常−'+r1(a._qad)+'%</span>':'')+'</td><td><b>'+money(a._bonus)+'</b></td><td>'+(others.length?'<b>'+money(p.bon)+'</b>':'—')+'</td><td>'+(others.length?others.map(function(y){return esc(y.u.name)+' '+money(y.a._bonus);}).join(' / '):'—')+'</td></tr>'; });
    h+='</table>';
  }
  $('#peopleTbl').html(h); $('#peopleCnt').text(cnt+' 人');
}
$(document).on('click','[data-sumtab]',function(){ SUMTAB=String($(this).data('sumtab')); if(LASTRES) renderSummary(LASTRES); });
$(document).on('click','[data-sumsort]',function(){ if($(this).data('sumsort')==='weak') WKDIR=WKDIR==='desc'?'asc':'desc'; else SUMDIR=SUMDIR==='desc'?'asc':'desc'; if(LASTRES) renderSummary(LASTRES); });
/* ───────── 異常扣分分頁 ───────── */
function renderQa(){
  var q=CFG.qa_ded, qa=DATA.qa||{cats:[],opts:[]};
  var h='<p class="muted">串聯「品質異常處理單」：只計<b>自動建立</b>的異常單（報工 NG 累積開立），系統追蹤該異常報工紀錄上<b>實際時段、同製程站別的加工人員</b>認定異常。每張異常的扣積分比例＝依「異常原因分類」與「最終處置（總經理裁示優先）」所設比例，再乘以<b>該人員在該時段的報工量占比</b>，並依單位報工資料量稀釋（單位期間報工筆數越多，單張異常扣得越少）。</p>'+
    '<div class="row2"><label>啟用</label><label style="min-width:0;font-weight:400"><input type="checkbox" data-path="qa_ded.on" data-type="chk" '+(+q.on?'checked':'')+'> 將異常扣積分納入試算</label></div>'+
    '<div class="row2"><label>比例合併方式</label><select data-path="qa_ded.mode" data-type="str"><option value="sum"'+(q.mode==='sum'?' selected':'')+'>原因比例＋處置比例（相加，上限100%）</option><option value="max"'+(q.mode==='max'?' selected':'')+'>取兩者較大者</option></select></div>'+
    '<div class="row2"><label>未設定時預設比例</label><input type="number" min="0" max="100" step="0.5" class="bc-in" data-path="qa_ded.default_pct" data-type="num" value="'+num(q.default_pct)+'"> % <span class="muted">異常原因分類沒設定比例（0%）時採用；預設 0 即不扣，處置比例不會單獨扣分</span></div>'+
    '<div class="row2"><label>稀釋基準報工筆數</label><input type="number" min="1" step="10" class="bc-in" data-path="qa_ded.base_n" data-type="num" value="'+num(q.base_n,100)+'"> 筆 <span class="muted">單位期間報工筆數 ≤ 此值不稀釋；超過則比例×（基準÷實際筆數）</span></div>'+
    '<div class="row2"><label>單人扣分上限</label><input type="number" min="0" max="100" step="1" class="bc-in" data-path="qa_ded.max_pct" data-type="num" value="'+num(q.max_pct,50)+'"> % <span class="muted">同一人本期各異常合計扣積分比例的上限</span></div>'+
    '<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-top:8px"><div><h5 style="margin:6px 0">異常原因分類扣分比例（上層設定，下層自動沿用）</h5><div style="max-height:none"><table class="bt"><tr><th>分類</th><th>扣積分 %</th></tr>'+
    qa.cats.map(function(c){return '<tr><td style="padding-left:'+(8+(c.lv-1)*16)+'px">'+esc(c.path.split(' → ').pop())+(c.lv===1?'':' <span class="muted" style="font-size:11px">'+esc(c.path)+'</span>')+'</td><td><input type="number" min="0" max="100" step="0.5" style="width:70px" data-qac="'+c.id+'" value="'+(num(q.cause[c.id])||'')+'" placeholder="0"></td></tr>';}).join('')+'</table></div></div>'+
    '<div><h5 style="margin:6px 0">最終處置／裁示扣分比例</h5><table class="bt"><tr><th>處置／裁示</th><th>類型</th><th>扣積分 %</th></tr>'+
    qa.opts.map(function(o){return '<tr><td>'+esc(o.name)+'</td><td class="muted">'+(o.kind==='gm'?'裁示':'處置')+'</td><td><input type="number" min="0" max="100" step="0.5" style="width:70px" data-qao="'+o.id+'" value="'+(num(q.opt[o.id])||'')+'" placeholder="0"></td></tr>';}).join('')+'</table></div></div>';
  $('#qaSet').html(h);
}
function renderQaList(){
  if(!DATA||!DATA.qa||!CFG.qa_ded) return;
  var qa=DATA.qa, q=CFG.qa_ded, nm={}; (DATA.ppl.people||[]).forEach(function(p){nm[p.id]=p.name;}); A.forEach(function(a){nm[a.uid]=a.name;});
  var pathOf={}; qa.cats.forEach(function(c){pathOf[c.id]=c.path;}); var onm={}; qa.opts.forEach(function(o){onm[o.id]=o.name;});
  var h='<table class="bt"><tr><th>異常單</th><th>日期</th><th>原因分類</th><th>最終處置</th><th>基礎比例</th><th>認定人員（報工量占比 × 稀釋 → 扣積分）</th></tr>';
  (qa.orders||[]).forEach(function(o){
    var rr=qaOrderRatio(o);
    h+='<tr><td><a href="../QA/qa_abnormal_form.php?id='+o.id+'" target="_blank">'+esc(o.no)+'</a><div class="muted" style="font-size:11px">'+esc(o.bom||'')+'</div></td><td>'+esc(o.date)+'</td><td>'+((o.cats||[]).map(function(c){return esc(pathOf[c]||c);}).join('<br>')||'<span class="muted">未選</span>')+'</td><td>'+((o.opts||[]).map(function(i){return esc(onm[i]||i);}).join('、')||'<span class="muted">尚未決策</span>')+'</td>'+
      '<td><b>'+r1(rr.ratio)+'%</b><div class="muted" style="font-size:11px">原因 '+r1(rr.cp)+'／處置 '+r1(rr.op)+'</div></td><td>'+(o.persons||[]).map(function(p){var n=num((qa.unit_reports||{})[p.unit]), dil=n>0?Math.min(1,num(q.base_n,100)/n):1, d=rr.ratio*p.share*dil, u=unitOf(p.unit);
        return esc(nm[p.uid]||p.uid)+'（'+esc(u?u.name:p.unit)+'）占比 '+r1(p.share*100)+'% × 稀釋 '+r1(dil*100)+'% → <b style="color:#DD5138">−'+r1(d)+'%</b>';}).join('<br>')+'</td></tr>';
  });
  h+='</table>'+((qa.orders||[]).length?'':'<p class="muted">本期沒有自動建立且追得到報工人員的異常單。</p>')+(+q.on?'':'<p class="muted"><b>目前未啟用</b>，上表僅供查看，不影響積分。</p>');
  var keys=Object.keys(QAD);
  if(keys.length){
    h+='<h5 style="margin:12px 0 6px">各人員異常扣積分合計</h5><table class="bt"><tr><th>姓名</th><th>單位</th><th>扣積分 %</th><th>異常單</th></tr>'+keys.sort(function(a,b){return QAD[b].ded-QAD[a].ded;}).map(function(k){var pr=k.split('|'), u=unitOf(pr[1]); return '<tr><td><b>'+esc(nm[pr[0]]||pr[0])+'</b></td><td>'+esc(u?u.name:pr[1])+'</td><td style="color:#DD5138"><b>−'+r1(QAD[k].ded)+'%</b></td><td>'+QAD[k].items.map(function(i){return esc(i.no)+'（−'+r1(i.d)+'%）';}).join('、')+'</td></tr>';}).join('')+'</table>';
  }
  $('#qaList').html(h); $('#qaCnt').text((qa.orders||[]).length+' 張');
}
$(document).on('input change','[data-qac],[data-qao]',function(){
  var q=CFG.qa_ded, isC=$(this).is('[data-qac]'), id=isC?$(this).data('qac'):$(this).data('qao'), v=Math.max(0,Math.min(100,num($(this).val())));
  var m=isC?q.cause:q.opt; if(v>0) m[id]=v; else delete m[id];
  markDirty(); recalc();
});
$(document).on('change','[data-path^="qa_ded."]',function(){ renderQaList(); });
function renderAll(){
  renderClassCards(); renderDed(); renderBoost(); renderTitles(); renderSkills(); renderAbil(); renderUnits(); renderRules(); renderPeople(); renderQa(); recalc();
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
  if(p==='cap_s'||p==='cap_f'||p==='cap_total'){
    var lim=capTotalLimit();
    if(num(CFG.cap_total)>lim){ CFG.cap_total=lim; }
    $('[data-path="cap_total"]').attr('max',lim); if(ev.type==='change') $('[data-path="cap_total"]').val(CFG.cap_total);
    $('#capTotalHint').text('（占總營業額，超過時兩類獎金池等比例縮減；最高不得超過單一／全製提撥率上限中較高者 '+lim+'%）');
  }
  // range 與 number 同步
  $('[data-path="'+p+'"]').not(this).each(function(){ if($(this).is('[type=range],[type=number]')) $(this).val(v); });
  if(p==='rev_override.on'||p==='out_override.on'){ renderClassCards(); renderDed(); }
  markDirty(); recalc();
  if(ev.type==='change' && /^(units\.\d+\.name|titles\.\d+\.name|abilities\.\d+\.(name|units))/.test(p)) { renderPeople(); recalc(); }
});
$(document).on('change','[data-abl]',function(){
  var p=String($(this).data('abl')).split('|'), k=p[0]+'|'+p[1], a=A.filter(function(x){return akey(x)===k;})[0], aid=p[2], lv=p[3]; if(!a) return;
  a.abil=a.abil||{}; var arr=a.abil[aid]=a.abil[aid]||[], ix=arr.indexOf(lv);
  if($(this).prop('checked')){ if(ix<0) arr.push(lv); } else if(ix>=0) arr.splice(ix,1);
  if(!arr.length) delete a.abil[aid];
  syncPerson(a);
  markDirty(); recalc();
});
$(document).on('change','[data-a]',function(){
  var $e=$(this), k=$e.data('a'), a=A.filter(function(x){return akey(x)===k;})[0]; if(!a) return;
  if($e.data('f')==='title') a.title=$e.val();
  else if($e.data('f')==='ref') a.ref=$e.val();
  else if($e.data('f')==='label') a.label=$e.val();
  else if($e.data('f')==='part'){
    // 一人只有一個主職：勾選此列為主職，其餘自動變兼任；已是主職者不可直接取消（請改勾另一列）
    if(!$e.prop('checked')){ $e.prop('checked',true); return; }
    A.forEach(function(x){ if(x.uid===a.uid){ x.part=(x===a)?0:1; x.part_ov=1; } });
    renderPeople();
  }
  else if($e.data('f')==='off') a.off=$e.prop('checked')?1:0;
  else if($e.data('f')==='adj') a.adj=num($e.val());
  else if($e.data('m')!=null){
    var m0=String($e.data('m')), s=$e.data('s'), on=$e.prop('checked')?1:0;
    mgIds(a.unit,m0).forEach(function(m){
      a.machines[m]=a.machines[m]||{};
      a.machines[m][s]=on;
      if(s==='solo'&&a.machines[m].solo){['fault','minor','setup','load'].forEach(function(z){a.machines[m][z]=0;});}
      else if(s!=='solo'&&a.machines[m][s]){a.machines[m].solo=0;}
    });
    syncPerson(a);
  }
  markDirty();
  if($e.data('m')!=null||$e.data('f')==='off'||$e.data('f')==='part'||$e.data('f')==='title'||$e.data('f')==='ref'){ renderPeople(); }
  recalc();
});
$(document).on('click','[data-act]',function(){
  var $e=$(this), act=$e.data('act'), i=+$e.data('i');
  switch(act){
    case 'addTitle': CFG.titles.push({name:'新職稱',score:60,part:0.5}); renderTitles(); break;
    case 'delTitle': CFG.titles.splice(i,1); renderTitles(); renderPeople(); break;
    case 'addAbil': var mx=0; CFG.abilities.forEach(function(x){mx=Math.max(mx,parseInt(String(x.id).replace(/\D/g,''))||0);}); CFG.abilities.push({id:'a'+(mx+1),name:'新能力',score:5,units:[],ratios:{guide:100,operate:70,cert:50,can:30}}); renderAbil(); renderPeople(); break;
    case 'delAbil': CFG.abilities.splice(i,1); renderAbil(); renderPeople(); break;
    case 'addRule': CFG.class_rules.push({kw:'',ex:'',cls:'single',unit:''}); renderRules(); break;
    case 'delRule': CFG.class_rules.splice(i,1); renderRules(); break;
    case 'exclSt': var st=+$e.data('st'),ix=CFG.excl_status.indexOf(st); if($e.prop('checked')){if(ix<0)CFG.excl_status.push(st);}else if(ix>=0)CFG.excl_status.splice(ix,1); markDirty(); $e.closest('.acc').find('.muted:last').text('已變更排除狀態，請按「重新抓取資料」套用。'); return;
    case 'addUnit':
      var k=$e.data('k'), id=(k==='direct'?'d_':'i_')+Date.now().toString(36);
      CFG.units.push(k==='direct'?{id:id,kind:'direct',name:'新製程',ptypes:[],pnos:[],mtypes:[],kw:'',share_s:10,share_f:10,cap:150,proc_mult:1,rate:null,weaken:1}:{id:id,kind:'indirect',name:'新部門',dept_ids:[],share_s:10,share_f:10,cap:150,qc:0,rate:null});
      renderUnits(); renderRules(); renderSkills(); renderPeople(); break;
    case 'addUnit2':
      var nm=$.trim($('#nuName').val()), mp=+$('#nuMap').val()||0; if(!nm){alert('請輸入單位名稱');return;}
      var nid='c_'+Date.now().toString(36);
      CFG.units.push(UTAB==='direct'?{id:nid,kind:'direct',name:nm,custom:1,ptypes:mp?[mp]:[],pnos:[],mtypes:mp?[mp]:[],kw:'',share_s:0,share_f:0,cap:150,proc_mult:1,rate:null,weaken:1,excl:0,auto_s:1}
        :{id:nid,kind:'indirect',name:nm,custom:1,dept_ids:mp?[mp]:[],share_s:0,share_f:0,cap:150,qc:0,rate:null,excl:0});
      markDirty(); load(false); return;
    case 'delUnit2':
      if(!confirm('確定刪除自訂單位「'+CFG.units[i].name+'」？該單位的人員配置也會一併移除。')) return;
      var du=CFG.units[i].id; CFG.units.splice(i,1); A=A.filter(function(a){return a.unit!==du;}); markDirty(); load(false); return;
    case 'delUnit':
      if(!confirm('確定刪除單位「'+CFG.units[i].name+'」？該單位的人員配置也會一併移除。')) return;
      var uid=CFG.units[i].id; CFG.units.splice(i,1); A=A.filter(function(a){return a.unit!==uid;}); renderUnits(); renderRules(); renderSkills(); renderPeople(); break;
    case 'autoShare':
      var by=DATA.rev.by_unit||{}, tot=0; for(var q in by) tot+=by[q];
      if(tot<=0){alert('本期沒有可歸屬到製程的單一製程訂單金額（請確認訂單加工項目與各製程的「訂單關鍵字」）。');return;}
      CFG.units.forEach(function(u){if(u.kind==='direct') u.share_s=r1((by[u.id]||0)/tot*100);});
      renderUnits(); break;
    case 'assignU':
      var pid2=+$e.data('pid'), us2=String($('#asg_'+pid2).val()), pp=DATA.ppl.people.filter(function(x){return x.id===pid2;})[0], tn2='組員';
      if(!pp||!us2) return;
      CFG.titles.forEach(function(t){if(pp.pos===t.name||(pp.pos&&pp.pos.indexOf(t.name)>=0&&t.name.length>tn2.length))tn2=t.name;});
      A.push({uid:pid2,name:pp.name,unit:us2,title:tn2,ref:'',label:'',part:A.some(function(x){return x.uid===pid2&&!x.part;})?1:0,machines:{},abil:{},manual:1,adj:0,off:0,auto:0});
      PSEL=us2; renderPeople(); break;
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
      A.push({uid:pid,name:p.name,unit:u2,title:tn,ref:'',label:'',part:A.some(function(x){return x.uid===pid&&!x.part;})?1:0,machines:{},abil:{},manual:1,adj:0,off:0,auto:0});
      CFG.removed=(CFG.removed||[]).filter(function(x){return x!==pid+'|'+u2;}); renderPeople(); break;
  }
  markDirty(); recalc();
});
$(document).on('click','[data-tab]',function(){
  var t=$(this).data('tab'); $('#mainTabs button').removeClass('on'); $(this).addClass('on');
  $('.tp').removeClass('on'); $('#tp_'+t).addClass('on');
});
$(document).on('change','[data-tscore]',function(){
  var i=+$(this).data('tscore'), v=Math.max(0,Math.round(num($(this).val()))), b=titleBounds(i), nv=Math.min(b[1],Math.max(b[0],v));
  CFG.titles[i].score=nv; markDirty();
  renderTitles(); renderPeople(); recalc();
  if(nv!==v) $('#titleMsg').text('「'+CFG.titles[i].name+'」積分已自動修正為 '+nv+'（越上面的職稱不可低於下面的，範圍 '+b[0]+'～'+(b[1]>=1e9?'無上限':b[1])+'）。');
});
$(document).on('change','[data-tfree]',function(){
  var t=CFG.titles[+$(this).data('tfree')]; t.free_ov=$(this).prop('checked')?1:0; t.free=(t.free_base||t.free_ov)?1:0; markDirty(); renderTitles(); recalc();
});
$(document).on('click','[data-tpart]',function(){
  CFG.titles[+$(this).data('tpart')].part=num($(this).data('v'),0.5); markDirty(); renderTitles(); renderPeople(); recalc();
});
$(document).on('change','[data-mgm]',function(){
  var ids=MG[$(this).data('mgm')]||[], v=Math.max(0,num($(this).val(),1)); ids.forEach(function(id){CFG.machine_mult[id]=v;}); markDirty(); recalc();
});
$(document).on('click','[data-abu]',function(){
  var a=CFG.abilities[+$(this).data('abu')], u=String($(this).data('u')), ix=a.units.indexOf(u);
  if(ix>=0) a.units.splice(ix,1); else a.units.push(u);
  markDirty(); renderAbil(); renderPeople(); recalc();
});
$(document).on('click','[data-utab]',function(){ UTAB=$(this).data('utab'); renderUnits(); });
$(document).on('click','[data-uex]',function(){
  var u=CFG.units[+$(this).data('uex')]; u.excl=+$(this).data('v')?1:0; markDirty(); load(false);
});
$(document).on('click','[data-uauto]',function(){
  CFG.units[+$(this).data('uauto')].auto_s=+$(this).data('v'); markDirty(); renderUnits(); recalc();
});
$(document).on('input','[data-pq]',function(){ pnoRefresh(+$(this).data('pq')); });
$(document).on('keydown','[data-pq]',function(e){ if(e.which===13){ e.preventDefault(); $('[data-pres="'+$(this).data('pq')+'"] [data-padd]').first().trigger('click'); } });
$(document).on('click','[data-padd]',function(){
  var pr=String($(this).data('padd')).split(':'), i=+pr[0], id=+pr[1], u=CFG.units[i];
  u.pnos=(u.pnos||[]).map(Number); if(u.pnos.indexOf(id)<0) u.pnos.push(id);
  markDirty(); pnoRefresh(i); recalc();
});
$(document).on('click','[data-pdel]',function(){
  var pr=String($(this).data('pdel')).split(':'), i=+pr[0], id=+pr[1], u=CFG.units[i];
  u.pnos=(u.pnos||[]).map(Number).filter(function(x){return x!==id;});
  markDirty(); pnoRefresh(i); recalc();
});
$(document).on('click','[data-uchip]',function(){
  var pr=String($(this).data('uchip')).split(':'), u=CFG.units[+pr[0]], f=pr[1], id=+pr[2];
  var arr=(u[f]||[]).map(Number), ix=arr.indexOf(id);
  if(ix>=0) arr.splice(ix,1); else arr.push(id);
  u[f]=arr; $(this).toggleClass('on'); markDirty(); recalc();
});
$(document).on('click','[data-ufauto]',function(){
  CFG.units[+$(this).data('ufauto')].man_f=+$(this).data('v')?0:1; markDirty(); renderUnits(); recalc();
});
$(document).on('change','[data-fx]',function(){
  var u=CFG.units[+$(this).data('fx')], v=Math.max(0,Math.min(100,num($(this).val())));
  u.fix_s=v; markDirty(); renderUnits(); recalc();
});
$(document).on('input change','[data-sh]',function(ev){
  var pr=String($(this).data('sh')).split(':'), i=+pr[0], f=pr[1], u=CFG.units[i], v=Math.max(0,Math.min(100,num($(this).val())));
  var others=0; CFG.units.forEach(function(x,k){ if(k!==i&&x.kind===u.kind&&!x.excl&&!(u.kind==='direct'&&f==='share_s'&&(num(x.fix_s)>0||(+x.auto_s!==0&&num(x.share_s)>0&&num((DATA.rev.by_unit||{})[x.id])>0)))&&!(u.kind==='direct'&&f==='share_f'&&!+x.man_f&&num(x.share_f)>0&&num((DATA.rev.full_by_unit||{})[x.id])>0)) others+=num(x[f]); });
  var mx=Math.max(0,100-others); if(v>mx) v=mx;
  var prev=num(u[f]);
  u[f]=v; $('[data-sh="'+i+':'+f+'"]').not(this).val(v);
  if(ev.type==='change') $(this).val(v);
  $('#shareInfo').html(shareInfoHtml()); markDirty(); recalc();
  updateShareNotes();
  // 只有「0 ⇄ 非0」會改變自動按鈕可不可按，這種情況才局部重畫；其餘只就地更新數字
  if(ev.type==='change'&&((prev>0)!==(v>0))) renderUnits();
});
function updateShareNotes(){
  var AS=autoShares(), fb=(DATA.rev.full_by_unit||{});
  $('[data-shn]').each(function(){
    var pr=String($(this).data('shn')).split(':'), i=+pr[0], u=CFG.units[i]; if(!u) return;
    if(pr[1]==='s') $(this).text('手動權重；實際 '+r1(AS.base[u.id]||0)+'%');
    else $(this).text('手動權重；實際 '+r1(AS.baseF[u.id]||0)+'%'+(num(fb[u.id])>0?'':'（無自動資料）'));
  });
}
$(document).on('click','[data-ptab]',function(){ PSEL=String($(this).data('ptab')); renderPeople(); recalc(); });
$(document).on('click','.acc > .hd',function(){ $(this).parent().toggleClass('open'); $(this).find('.arr').text($(this).parent().hasClass('open')?'收合 ▴':'展開 ▾'); });
$(window).on('scroll',function(){ $('#toTop').toggleClass('show',(window.pageYOffset||document.documentElement.scrollTop)>300); });
$('#toTop').on('click',function(){ $('html,body').animate({scrollTop:0},250); });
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
$('#btnSave').on('click',function(){ doSave(true); });
window.addEventListener('beforeunload',function(e){ if(DIRTY){e.preventDefault();e.returnValue='';} });
load(true);
})();
</script>
<?php endif; ?>
</body>
</html>
