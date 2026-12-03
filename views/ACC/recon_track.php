<?php
/**
 * 對帳進度追蹤 — 2026-10-06 新增（使用者交辦）
 *
 * 跟既有 reconcile.php／recon_overview.php（對帳底稿、逐筆核對金額）完全分開：
 * 這一頁管的是「這個月這家客戶/廠商的對帳作業，流程走到哪一關」
 * （處理中→已對帳→已送會計→會計已接收→會計已處理），不碰 acc_recon_sheet 一個欄位。
 *
 * 資料來源：
 *  應收＝acc_ar_summary()（跟 Shipping_Quick.php／reconcile.php 同一套帳款月份口徑）
 *  應付＝bom_ing_transfer_log.bill_ym（跟 Transfer_Log_Analysis.php 同一套廠商結帳日口徑）
 *
 * 角色（module='acc_recon_track'，全新獨立角色，與會計模組的 acc_* 角色分開設定）：
 *   art_admin    本頁管理員（可修改）：任意設定/回復任何狀態、改結帳日、改權限矩陣
 *   art_view_all 本頁管理員（唯讀）：看得到全部，不能按任何按鈕、不能改設定
 *   art_pm / art_sales / art_acc：生管／業務／會計，哪個角色可以按哪個狀態由「設定→角色權限矩陣」決定
 *
 * 2026-10-06（二次，使用者回報修正）：
 *  ①狀態預設留空（不自動顯示「處理中」）②狀態按鈕顯示全部可按選項，可跳過順序（跳過的
 *  中間狀態日期自動帶入與實際按下那格相同的時間，見 acc_track_lib.php act_set_status()）
 *  ③是否允許跳過順序由管理員在設定開關（allow_skip）④「本期金額」欄位可由管理員設定隱藏
 *  （show_amount）⑤客戶/廠商編號顯示在最左側⑥修改紀錄改成獨立頁內分頁（不在每列後面）
 *  ⑦結帳月份加前後切換按鈕⑧每頁預設 10 筆、換頁鈕在表格右上角⑨應收新增負責人候選名單
 *  （部門→選人）與批次指派。
 */
ini_set('session.gc_maxlifetime', 43200);
session_set_cookie_params(43200);
session_start();
if (!isset($_SESSION['userName'])) {
    $_SESSION['lastpage'] = "../../views/ACC/recon_track.php";
    header("Location:../../index.php");
    exit;
}
include_once '../../src/common/_config.php';
include_once '../../src/common/DBConnection.php';
include_once '../../src/common/acc_track_lib.php';
include_once '../../src/common/role_features_helper.php';
include_once '../../src/common/org_role_lib.php';

$db  = (new DBConnection())->getPDO();
$uid = (int)($_SESSION['id'] ?? 0);
act_ensure_schema($db);

$perms = act_perms($db, $uid);
$roleBits = [];
if ($perms['canAdmin']) $roleBits[] = '本頁管理員（可修改）';
elseif ($perms['viewAll']) $roleBits[] = '本頁管理員（唯讀）';
if (!$perms['canAdmin'] && $perms['canSettle']) $roleBits[] = '可更改結帳日';
if ($perms['isPm'])    $roleBits[] = '生管';
if ($perms['isSales']) $roleBits[] = '業務';
if ($perms['isAcc'])   $roleBits[] = '會計';
$roleLabel = $roleBits ? implode('、', $roleBits) : '無權限';

if (empty($_SESSION['act_csrf'])) $_SESSION['act_csrf'] = bin2hex(random_bytes(16));
$CSRF = $_SESSION['act_csrf'];

$years    = act_years($db);
$thisYear = (int)date('Y');
$defYear  = in_array($thisYear, $years, true) ? $thisYear : (int)$years[0];

function actEsc($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>對帳進度追蹤</title>
<link href="../../resource/css/bootstrap.css" rel="stylesheet">
<link href="../../resource/css/font-awesome.css" rel="stylesheet">
<link href="../../resource/css/nprogress.css" rel="stylesheet">
<link href="../../resource/css/custom.css" rel="stylesheet">
<style>
#sidebar-menu { visibility: hidden; }
:root{ --ink:#4A3524; --cream:#FCF7F0; --sand:#F7E0BD; --amber:#F0A24B; --amber-d:#C77C1A;
       --coral:#DD5138; --line:#E4D3BC; --muted:#a08a6f; --brown:#8a5a2b; }
body { background:#F6F1EA; }
.right_col .page-title { margin:8px 0 4px; overflow:hidden; clear:both; }
.page-title h3 { color:var(--ink); margin:0; display:flex; align-items:center; gap:10px; flex-wrap:wrap; font-size:22px; }
.page-help-btn { height:30px; font-size:13px; padding:0 12px; border:1px solid var(--amber-d);
                 border-radius:15px; background:#fff; color:var(--amber-d); }
.page-help-btn:hover { background:var(--amber-d); color:#fff; }
@media print { .page-help-btn { display:none !important; } }
.role-tag { font-size:12px; background:#EFE3CF; color:#6B4423; border-radius:10px; padding:2px 10px; font-weight:normal; }
.warm-panel { background:#fff; border:1px solid var(--line); border-radius:8px; padding:12px 14px; margin-bottom:12px; }
.btn-warm { background:var(--amber); border:1px solid var(--amber-d); color:var(--ink); font-weight:bold; }
.btn-warm:hover,.btn-warm:focus { background:var(--amber-d); color:#fff; }
.btn-warm-o { background:#fff; border:1px solid var(--amber-d); color:var(--amber-d); }
.btn-warm-o:hover { background:var(--sand); color:var(--ink); }
.btn-danger-o { background:#fff; border:1px solid var(--coral); color:var(--coral); }
.btn-danger-o:hover { background:#FDF2EE; }
.art-bar { display:flex; gap:8px; align-items:center; flex-wrap:wrap; margin-bottom:10px; }
.art-bar label { margin:0; font-size:12px; color:var(--ink); font-weight:600; }
.sec { background:#fff; border:1px solid var(--line); border-radius:8px; padding:12px 14px; margin-bottom:14px; }
.sec h4 { margin:0 0 8px; font-size:16px; color:var(--ink); font-weight:700; display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
.sec h4 .hint { font-size:11px; color:var(--muted); font-weight:normal; }
.sec-tools { margin-left:auto; display:flex; gap:6px; align-items:center; flex-wrap:wrap; }
.side-toggle { display:flex; border:1px solid var(--amber-d); border-radius:16px; overflow:hidden; }
.side-toggle button { border:none; background:#fff; color:var(--amber-d); padding:5px 16px; font-size:13px; font-weight:700; cursor:pointer; }
.side-toggle button.on { background:var(--amber); color:var(--ink); }
.main-tabs { display:flex; gap:6px; margin-bottom:10px; }
.main-tabs button { border:1px solid var(--line); background:#fff; color:#6B4423; padding:6px 16px; border-radius:16px; font-size:13px; font-weight:700; cursor:pointer; }
.main-tabs button.on { background:var(--ink); color:#fff; border-color:var(--ink); }
.art-tabpane { display:none; } .art-tabpane.on { display:block; }
.bm-nav { display:flex; align-items:center; gap:3px; }
.bm-nav .btn { padding:3px 7px; }
/* 狀態卡片／籤 */
.kw-wrap { position:relative; display:inline-block; }
.kw-suggest { display:none; position:absolute; top:100%; left:0; z-index:50; min-width:220px; max-height:260px; overflow:auto;
              background:#fff; border:1px solid var(--line); border-radius:6px; box-shadow:0 6px 18px rgba(0,0,0,.18); margin-top:2px; }
.kw-suggest.show { display:block; }
.kw-suggest .it { padding:6px 10px; font-size:12px; color:#6B4423; cursor:pointer; display:flex; gap:8px; align-items:baseline; }
.kw-suggest .it:hover, .kw-suggest .it.hl { background:var(--sand); }
.kw-suggest .it .id { font-weight:700; color:var(--amber-d); flex:0 0 auto; }
.kw-suggest .it .nm { flex:1 1 auto; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.kw-suggest .empty { padding:8px 10px; font-size:12px; color:var(--muted); }
.st-cards { display:flex; gap:8px; flex-wrap:wrap; margin-bottom:12px; }
.st-card { flex:1 1 110px; min-width:110px; background:#fff; border:1px solid var(--line); border-top:3px solid var(--muted);
           border-radius:8px; padding:8px 10px; cursor:pointer; user-select:none; }
.st-card.on { outline:2px solid var(--amber-d); }
.st-card .lab { font-size:11px; color:var(--muted); }
.st-card .val { font-size:22px; font-weight:700; color:var(--ink); }
.st-card[data-st="all"]          { border-top-color:var(--ink); }
.st-card[data-st="not_due"]      { border-top-color:#C9BBA3; }
.st-card[data-st="early_recon"]  { border-top-color:var(--amber); }
.st-card[data-st="need_recon"]   { border-top-color:var(--coral); }
.st-card[data-st="processing"]   { border-top-color:#a08a6f; }
.st-card[data-st="reconciled"]   { border-top-color:var(--amber); }
.st-card[data-st="sent_to_acc"]  { border-top-color:#C77C1A; }
.st-card[data-st="acc_received"] { border-top-color:#8B5A2B; }
.st-card[data-st="acc_done"]     { border-top-color:#2E7D32; }
.st-card[data-st="skipped"]      { border-top-color:#B9A88F; }
.badge-skipped       { background:#E4D3BC; color:#6B4423; }
.badge-st { display:inline-block; border-radius:10px; padding:2px 9px; font-size:11px; font-weight:700; color:#fff; white-space:nowrap; line-height:16px; }
.badge-not_due       { background:#D8CBB4; color:#5A4328; }
.badge-early_recon   { background:var(--amber); color:#4E2C0B; }
.badge-need_recon    { background:var(--coral); color:#fff; }
.badge-processing    { background:#a08a6f; }
.badge-reconciled    { background:var(--amber); color:#4E2C0B; }
.badge-sent_to_acc   { background:#C77C1A; }
.badge-acc_received  { background:#8B5A2B; }
.badge-acc_done       { background:#2E7D32; }
.ci-line { font-size:12px; color:#8a6d4b; line-height:1.4; margin-top:2px; }
.ci-note { font-size:12px; color:#6b5a45; line-height:1.4; margin-top:2px; white-space:pre-wrap; word-break:break-all; }
.ci-note.ci-clamp { display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; }
.ci-more { font-size:12px; color:#C9742A; }
.badge-need  { background:var(--coral); color:#fff; border-radius:9px; padding:3px 11px; font-size:13px; font-weight:600; line-height:18px; display:inline-block; }
.badge-need-co { background:#F0A24B; color:#4A2C0A; }
.ci-chan { font-size:12px; font-weight:600; line-height:1.4; margin-top:3px; border-radius:6px; padding:1px 6px; display:table; margin:3px auto 0; }
.ci-chan-cu { background:#FBE3DC; color:#A3301C; }
.ci-chan-co { background:#FBE9CC; color:#7A4A0B; }
.badge-nneed { background:#E4D3BC; color:#6B4423; border-radius:9px; padding:3px 11px; font-size:13px; font-weight:600; line-height:18px; display:inline-block; }
table.art-t { width:100%; border-collapse:collapse; font-size:12px; table-layout:fixed; }
table.art-t th, table.art-t td { border:1px solid var(--line); padding:5px 6px; vertical-align:middle; word-break:break-all; line-height:1.5; }
table.art-t th { background:#faf6f0; color:#6B4423; font-weight:700; text-align:center; white-space:nowrap; }
table.art-t td.n { text-align:right; font-variant-numeric:tabular-nums; }
table.art-t td.c { text-align:center; }
table.art-t tbody tr:nth-child(even) { background:#fdfbf8; }
.tbl-wrap { max-height:560px; overflow:auto; border:1px solid var(--line); border-radius:6px; }
.tbl-wrap table.art-t th { position:sticky; top:0; z-index:2; }
#listWrap table.art-t th { position:static; }
.prior-btn{display:inline-block;margin-left:6px;padding:0 8px;border-radius:9px;font-size:11px;line-height:18px;background:#DD5138;color:#fff !important;cursor:pointer;text-decoration:none !important;}
.prior-btn:hover{background:#c43f28;}
.flag-btn{font-size:11px;padding:1px 8px;border-radius:10px;margin:1px;border:1px solid #D8BE93;background:#fff;color:#5b3a1e;cursor:pointer;}
.flag-btn.on{background:#F0A24B;color:#fff;border-color:#d98a33;}
.flag-btn:disabled{cursor:default;opacity:.85;}
tr.mon-head td{background:#F7E0BD !important;font-weight:bold;color:#5b3a1e;text-align:left !important;}
tr.mon-head.prior td{background:#FBE3DC !important;color:#7a2c17;}
.row-btn { font-size:11px; padding:2px 9px; border-radius:10px; margin:1px; }
.icon-btn { border:none; background:none; color:var(--brown); cursor:pointer; font-size:14px; padding:2px 4px; }
.icon-btn:hover { color:var(--coral); }
/* 頁內分頁（換頁鈕一律放表格右上角） */
.art-pager-row { display:flex; justify-content:flex-end; align-items:center; gap:8px; margin-bottom:6px; flex-wrap:wrap; }
.art-pager { display:flex; align-items:center; gap:6px; font-size:12px; color:var(--muted); }
.art-pager button { border:1px solid var(--line); background:#fff; color:#6B4423; border-radius:4px; padding:2px 10px; font-size:12px; cursor:pointer; }
.art-pager button:hover:not(:disabled) { background:var(--sand); }
.art-pager button:disabled { opacity:.4; cursor:default; }
/* 批次操作列（勾選後出現） */
.batch-bar { display:none; align-items:center; gap:10px; background:#FBEFD9; border:1px solid var(--amber); border-radius:6px; padding:6px 10px; margin-bottom:8px; font-size:12px; color:#6B4423; }
.batch-bar.show { display:flex; }
/* 跳窗 */
.m-mask { position:fixed; inset:0; background:rgba(74,53,36,.45); z-index:10300; display:none; }
.m-win  { background:#fff; border-radius:8px; width:760px; max-width:95vw; margin:4vh auto;
          box-shadow:0 8px 30px rgba(0,0,0,.3); display:flex; flex-direction:column; max-height:92vh; }
.m-win.wide { width:960px; }
.m-head { padding:10px 14px; border-bottom:1px solid var(--line); font-weight:700; color:var(--ink); display:flex; align-items:center; }
.m-head .x { margin-left:auto; cursor:pointer; color:var(--muted); }
.m-body { padding:14px; overflow:auto; }
.m-foot { padding:10px 14px; border-top:1px solid var(--line); text-align:right; }
.help-doc h4 { color:var(--amber-d); font-size:15px; margin:14px 0 6px; }
.help-doc li { margin-bottom:4px; line-height:1.7; }
.matrix-tbl th, .matrix-tbl td { text-align:center; padding:6px; border:1px solid var(--line); }
.matrix-tbl th { background:#faf6f0; }
.err-txt { color:var(--coral); font-size:12px; margin-top:6px; white-space:pre-line; }
.kpi-row { display:flex; gap:10px; flex-wrap:wrap; margin-bottom:12px; }
.kpi-card { flex:1 1 150px; min-width:150px; background:#fff; border:1px solid var(--line); border-top:3px solid var(--amber); border-radius:8px; padding:10px 12px; }
.kpi-card .k-lab { font-size:12px; color:var(--muted); }
.kpi-card .k-val { font-size:22px; font-weight:700; color:var(--ink); line-height:1.2; }
.chart-box { width:100%; height:300px; }
.ins-list { display:flex; flex-direction:column; gap:6px; }
.ins { display:flex; gap:10px; align-items:flex-start; border:1px solid var(--line); border-left-width:4px;
       border-radius:6px; padding:7px 10px; background:#fffdfa; }
.ins .ic { font-size:15px; line-height:20px; width:18px; text-align:center; flex:0 0 18px; }
.ins .bd { flex:1 1 auto; min-width:0; }
.ins .tt { font-weight:700; color:var(--ink); font-size:13px; }
.ins .dt { font-size:12px; color:#6B4423; line-height:1.7; }
.ins-bad  { border-left-color:var(--coral); }  .ins-bad  .ic { color:var(--coral); }
.ins-warn { border-left-color:var(--amber); }  .ins-warn .ic { color:var(--amber-d); }
.ins-good { border-left-color:#4F8A4F; }       .ins-good .ic { color:#2E7D32; }
.ins-info { border-left-color:#B9A78C; }       .ins-info .ic { color:var(--muted); }
.opt-chk { display:inline-flex; align-items:center; gap:6px; font-size:12px; color:var(--ink); margin-right:16px; font-weight:normal; cursor:pointer; }
.pool-ppl { display:flex; flex-wrap:wrap; gap:8px; margin:8px 0; max-height:160px; overflow:auto; border:1px solid var(--line); border-radius:6px; padding:8px; }
.pool-ppl label { font-size:12px; font-weight:normal; display:flex; align-items:center; gap:4px; margin:0; }
.allow-badge{display:inline-block;margin-left:6px;padding:0 8px;border-radius:9px;font-size:11px;line-height:18px;background:#F0A24B;color:#fff !important;cursor:pointer;text-decoration:none !important;}
.allow-badge:hover{background:#d98a33;}
table.art-t tr.allow-row td, table.art-t tr.allow-row:hover td{background:#FBEBCB !important;}
table.art-t tr.allow-row.allow-ok td, table.art-t tr.allow-row.allow-ok:hover td{background:#EAF0CF !important;}   /* 已確認：暖淺綠 */
.allow-cf{padding:1px 8px;font-size:11px;line-height:18px;border:1px solid #C9A56A;border-radius:10px;background:#fff;color:#6B4423;cursor:pointer;white-space:nowrap;}
.allow-cf:hover{background:#FDF3DF;}
.allow-cf.on{background:#9DB36A;border-color:#7F9650;color:#fff;}
.allow-cf[disabled]{opacity:.5;cursor:not-allowed;}
.allow-carry{display:inline-block;padding:0 6px;border-radius:8px;font-size:10px;line-height:16px;background:#E4D3BC;color:#6B4423;}
table.art-t tr.ret-void td, table.art-t tr.ret-void:hover td{background:#F6D9D2 !important;text-decoration:line-through;color:#8a4b3a;}
table.art-t tr.ship-allow td, table.art-t tr.ship-allow:hover td{background:#DDE9EE !important;}
table.art-t tr.allow-dup td.amt-void, table.art-t tr.allow-dup td.up-void{text-decoration:line-through;color:#8a6b3a;}
table.art-t tr.ret-void td b{text-decoration:none;display:inline-block;color:#B4411F;}
.cf-who{font-size:10px;color:#6B4423;line-height:1.3;white-space:normal;}
#retAllowBanner{display:none;margin:0 0 10px;padding:8px 12px;border:2px solid #DD5138;border-radius:6px;background:#FCE3DC;color:#8a2c14;font-size:13px;line-height:1.6;}
#retAllowBanner.show{display:block;}
.defer-note{font-size:10px;color:#B4691A;line-height:1.3;}
#allowBody table.art-t{table-layout:auto;width:100%;}
#allowBody table.art-t td:nth-child(5),#allowBody table.art-t th:nth-child(5){min-width:300px;white-space:normal;}
#allowBody table.art-t td:nth-child(6),#allowBody table.art-t th:nth-child(6){width:56px;min-width:0;}
#allowBody .allow-head{padding:8px 14px;margin:12px 0 6px;background:#FFF7E8;border:1px solid #E8D5B5;border-radius:6px;}
</style>
</head>
<body class="nav-sm">
<div class="container body"><div class="main_container">
<?php include '../partPage/sideAndTopBarMenu.html'; ?>
<div class="right_col" role="main">

  <div class="page-title">
    <h3><i class="fa fa-tasks" style="color:var(--amber-d);"></i> 對帳進度追蹤
      <span class="role-tag">目前身分：<?= actEsc($roleLabel) ?></span>
      <a href="recon_overview.php" class="btn btn-xs btn-warm-o" style="font-weight:600;">
        <i class="fa fa-arrow-left"></i> 對帳底稿總覽</a>
      <button id="btnPageHelp" class="page-help-btn" style="margin-left:auto;"><i class="fa fa-question-circle"></i> 使用說明</button>
    </h3>
  </div>

<?php if (!$perms['canView'] && !$perms['canAdmin']): ?>
  <div class="warm-panel" style="color:var(--coral);">您沒有對帳進度追蹤的使用權限，請洽管理員指派角色（模組：acc_recon_track）。</div>
<?php else: ?>

  <div class="art-bar">
    <div class="side-toggle">
      <button id="sideAr" class="on" onclick="setSide('ar')">應收（客戶）</button>
      <button id="sideAp" onclick="setSide('ap')">應付（廠商）</button>
    </div>
    <?php if ($perms['canAdmin']): ?>
      <button class="btn btn-sm btn-warm-o" onclick="openSettingMask()"><i class="fa fa-cog"></i> 設定</button>
    <?php endif; ?>
  </div>

  <div class="main-tabs">
    <button id="tabList" class="on" onclick="switchTab('list')"><i class="fa fa-list"></i> 進度清單</button>
    <button id="tabStat" onclick="switchTab('stat')"><i class="fa fa-bar-chart"></i> 統計分析</button>
    <button id="tabLog" onclick="switchTab('log')"><i class="fa fa-history"></i> 修改紀錄</button>
  </div>

  <!-- ══════════ 進度清單 ══════════ -->
  <div class="art-tabpane on" id="paneList">
    <div class="sec">
      <h4>
        <span id="listTitle">應收 進度清單</span>
        <span class="hint">依結帳月份顯示，狀態預設留空，要有人實際按過才算</span>
        <div class="sec-tools">
          <label>結帳月份</label>
          <div class="bm-nav">
            <button class="btn btn-xs btn-warm-o" onclick="shiftBm(-1)"><i class="fa fa-chevron-left"></i></button>
            <input type="month" id="fBm" class="form-control input-sm" style="width:130px;" onchange="loadList()">
            <button class="btn btn-xs btn-warm-o" onclick="shiftBm(1)"><i class="fa fa-chevron-right"></i></button>
          </div>
          <div class="kw-wrap">
            <input type="text" id="fKw" class="form-control input-sm" style="width:180px;" placeholder="模糊搜尋客戶/廠商編號或名稱…" autocomplete="off"
                   oninput="onKwInput()" onfocus="onKwInput()" onblur="setTimeout(hideKwSuggest,150)">
            <div class="kw-suggest" id="kwSuggest"></div>
          </div>
          <label id="zeroWrap" style="display:none;font-weight:normal;margin:0 6px;cursor:pointer;" title="勾選後，加工金額為 0 的移轉紀錄也會列入應付清單">
            <input type="checkbox" id="fZero" onchange="try{localStorage.setItem('act_ap_zero',this.checked?'1':'0')}catch(e){}; loadList()"> 金額為 0 也列入
          </label>
          <select id="fOwner" class="form-control input-sm" style="width:130px;display:none;" onchange="applyFilters()"><option value="">— 全部負責人 —</option></select>
          <button class="btn btn-sm btn-warm-o" onclick="clearFilters()"><i class="fa fa-times"></i> 取消篩選</button>
          <button class="btn btn-sm btn-warm-o" id="btnPrintList" onclick="printList()"><i class="fa fa-print"></i> 列印清單</button>
          <button class="btn btn-sm btn-warm-o" id="btnFixed" style="display:none;" onclick="openFixed()"><i class="fa fa-thumb-tack"></i> 設定固定對帳廠商</button>
          <button class="btn btn-sm btn-warm" id="btnManualAdd" onclick="openManualAdd()"><i class="fa fa-plus"></i> <span id="btnManualAddTxt">人工新增應收</span></button>
        </div>
      </h4>
      <div id="retAllowBanner"></div>
      <div class="st-cards" id="stCards"></div>
      <div class="batch-bar" id="batchBar">
        <span><i class="fa fa-check-square-o"></i> 已選 <b id="batchCnt">0</b> 筆</span>
        <button class="btn btn-xs btn-warm" onclick="openOwnerAssignMask()"><i class="fa fa-user"></i> 批次設定負責人</button>
        <button class="btn btn-xs btn-default" onclick="clearSelection()">取消選取</button>
      </div>
      <div class="art-pager-row">
        <div class="art-pager">
          <label>每頁</label>
          <select id="listPerPage" class="form-control input-sm" style="width:70px;display:inline-block;" onchange="LIST_PAGE=1;LIST_PER_PAGE=parseInt(this.value);renderListTbl();"></select>
          <button onclick="listPagePrev()"><i class="fa fa-angle-left"></i></button>
          <span id="listPageLabel">第 1 / 1 頁</span>
          <button onclick="listPageNext()"><i class="fa fa-angle-right"></i></button>
        </div>
      </div>
      <div class="tbl-wrap" id="listWrap" style="max-height:none;overflow:visible;"><table class="art-t" id="listTbl"><thead></thead><tbody><tr><td class="c">請選擇結帳月份</td></tr></tbody></table></div>
    </div>
  </div>

  <!-- ══════════ 統計分析 ══════════ -->
  <div class="art-tabpane" id="paneStat">
    <div class="sec">
      <h4>
        <span id="statSideLabel">統計分析</span>
        <span class="hint">工作天數＝含起訖日的工作日數（遇假日不計），分組可在「設定」調整</span>
        <div class="sec-tools">
          <label>年度</label>
          <select id="sYear" class="form-control input-sm" style="width:90px;" onchange="fillIdx();loadStat();"></select>
          <label>粒度</label>
          <select id="sGran" class="form-control input-sm" style="width:80px;" onchange="fillIdx();loadStat();"></select>
          <label>期別</label>
          <select id="sIdx" class="form-control input-sm" style="width:110px;" onchange="loadStat()"></select>
        </div>
      </h4>
      <div class="kpi-row" id="statKpi"></div>
      <h4 style="font-size:14px;">自動分析</h4>
      <div class="ins-list" id="statIns"><div class="hint">載入中…</div></div>
      <h4 style="font-size:14px;margin-top:14px;">工作天數統計</h4>
      <div class="tbl-wrap" style="max-height:220px;"><table class="art-t" id="statGroupTbl"><thead>
        <tr><th>分組</th><th>本期筆數</th><th>平均工作天</th><th>最少</th><th>最多</th></tr></thead><tbody></tbody></table></div>
      <h4 style="font-size:14px;margin-top:14px;">趨勢（本年度各期別平均工作天數）</h4>
      <div class="chart-box" id="chTrend"></div>
    </div>
  </div>

  <!-- ══════════ 修改紀錄（獨立分頁）══════════ -->
  <div class="art-tabpane" id="paneLog">
    <div class="sec">
      <h4>
        修改紀錄
        <span class="hint">客戶/廠商結帳日快速修改的異動紀錄，跨對象彙總</span>
        <div class="sec-tools">
          <label>對象類型</label>
          <select id="logType" class="form-control input-sm" style="width:90px;" onchange="LOG_PAGE=1;loadLog();">
            <option value="">全部</option><option value="customer">客戶</option><option value="maker">廠商</option>
          </select>
          <input type="text" id="logKw" class="form-control input-sm" style="width:160px;" placeholder="搜尋客戶/廠商名稱或編號…" onkeyup="if(event.key==='Enter'){LOG_PAGE=1;loadLog();}">
          <button class="btn btn-sm btn-warm-o" onclick="LOG_PAGE=1;loadLog();"><i class="fa fa-search"></i> 查詢</button>
        </div>
      </h4>
      <div class="art-pager-row">
        <div class="art-pager">
          <label>每頁</label>
          <select id="logPerPage" class="form-control input-sm" style="width:70px;display:inline-block;" onchange="LOG_PAGE=1;LOG_PER_PAGE=parseInt(this.value);loadLog();"></select>
          <button onclick="logPagePrev()"><i class="fa fa-angle-left"></i></button>
          <span id="logPageLabel">第 1 / 1 頁</span>
          <button onclick="logPageNext()"><i class="fa fa-angle-right"></i></button>
        </div>
      </div>
      <div class="tbl-wrap"><table class="art-t" id="logTbl"><thead>
        <tr><th style="width:140px;">對象</th><th>欄位</th><th>修改前</th><th>修改後</th><th style="width:90px;">修改人</th><th style="width:130px;">修改時間</th><th style="width:100px;">狀態</th><th style="width:60px;">操作</th></tr></thead><tbody></tbody></table></div>
    </div>
  </div>

<?php endif; ?>
</div><!-- /right_col -->

<!-- ══════════ 設定跳窗（管理員）══════════ -->
<div class="m-mask" id="setMask">
  <div class="m-win wide">
    <div class="m-head">對帳進度追蹤 — 設定 <span class="x" data-close="setMask">✕</span></div>
    <div class="m-body">
      <h4 style="font-size:14px;">一般設定</h4>
      <div style="margin-bottom:6px;">
        <span style="font-size:12px;color:var(--muted);margin-right:6px;">允許跳過順序（可直接按較後面的狀態，中間階段日期自動帶入同一個時間）：</span>
        <label class="opt-chk"><input type="checkbox" id="optAllowSkipAr"> 應收</label>
        <label class="opt-chk"><input type="checkbox" id="optAllowSkipAp"> 應付</label>
      </div>
      <label class="opt-chk"><input type="checkbox" id="optShowAmount"> 顯示「本期金額(含稅)」欄位</label>
      <div style="margin-top:6px;">
        <label class="opt-chk" style="margin-right:6px;">預設每頁筆數：</label>
        <input type="number" id="optDefaultPerPage" class="form-control input-sm" style="width:70px;display:inline-block;" min="1" max="200">
      </div>

      <div style="margin-top:6px;">
        <label class="opt-chk" style="margin-right:6px;">提前對帳工作天數：</label>
        <input type="number" id="optEarlyDays" class="form-control input-sm" style="width:70px;display:inline-block;" min="0" max="30">
        <span class="hint" style="font-size:11px;color:#888;">結帳日前 N 個工作天（依行事曆假日）起，狀態按鈕就會出現；0＝結帳日當天才開始</span>
      </div>

      <h4 style="font-size:14px;margin-top:16px;">角色權限矩陣 <span class="hint" style="font-size:11px;color:#888;">勾選的角色可以把狀態按鈕按成該列狀態；本頁管理員(art_admin)不受此限，永遠可以任意設定/回復</span></h4>
      <div id="matrixWrap"></div>

      <h4 style="font-size:14px;margin-top:16px;">工作天數統計分組</h4>
      <table class="art-t" id="groupTbl" style="margin-bottom:6px;"><thead>
        <tr><th>名稱</th><th>起點</th><th>終點</th><th style="width:40px;"></th></tr></thead>
        <tbody id="groupTbody" data-eg-row-add="groupAdd" data-eg-row-del="groupDel"></tbody></table>
      <button class="btn btn-sm btn-warm-o" onclick="groupAdd()"><i class="fa fa-plus"></i> 加一組</button>

      <h4 style="font-size:14px;margin-top:16px;">應收負責人候選名單 <span class="hint" style="font-size:11px;color:#888;">先選部門，從部門人員裡挑選加入候選名單，供進度清單批次指派</span></h4>
      <div style="display:flex;gap:8px;align-items:center;margin-bottom:6px;">
        <select id="poolDept" class="form-control input-sm" style="width:160px;" onchange="loadDeptPeople()"><option value="">— 選部門 —</option></select>
        <button class="btn btn-sm btn-warm-o" onclick="addCheckedToPool()"><i class="fa fa-plus"></i> 加入候選名單</button>
      </div>
      <div class="pool-ppl" id="poolPplWrap"><span class="hint">請先選部門</span></div>
      <table class="art-t" style="margin-top:6px;"><thead><tr><th>部門</th><th>姓名</th><th style="width:40px;"></th></tr></thead>
        <tbody id="poolTbody"></tbody></table>

      <div class="err-txt" id="setErr"></div>
    </div>
    <div class="m-foot">
      <button class="btn btn-default" data-close="setMask">關閉</button>
      <button class="btn btn-warm" onclick="saveSetting()">儲存</button>
    </div>
  </div>
</div>

<!-- ══════════ 結帳日快速修改 ══════════ -->
<div class="m-mask" id="settleMask">
  <div class="m-win" style="width:460px;">
    <div class="m-head">修改結帳日 <span class="x" data-close="settleMask">✕</span></div>
    <div class="m-body">
      <p id="settleTargetName" style="font-weight:700;color:var(--ink);"></p>
      <div class="form-group"><label>結帳模式</label>
        <select id="seMode" class="form-control" onchange="document.getElementById('seDayWrap').style.display=(this.value==='FIXED')?'':'none'">
          <option value="FIXED">固定結帳日</option>
          <option value="EOM">月底結帳</option>
          <option value="VARIABLE">不固定</option>
        </select>
      </div>
      <div class="form-group" id="seDayWrap"><label>固定結帳日（1~31）</label>
        <input type="number" id="seDay" class="form-control" min="1" max="31"></div>
      <div class="err-txt" id="settleErr"></div>
      <p style="font-size:11px;color:#888;">修改會同步寫回客戶/廠商主檔，並留下修改紀錄（可到「修改紀錄」分頁查看與快速復原）。</p>
    </div>
    <div class="m-foot">
      <button class="btn btn-default" data-close="settleMask">關閉</button>
      <button class="btn btn-warm" onclick="saveSettle()">儲存</button>
    </div>
  </div>
</div>

<!-- ══════════ 固定對帳廠商（應付）══════════ -->
<div class="m-mask" id="fixedMask">
  <div class="m-win" style="width:560px;">
    <div class="m-head">設定固定對帳廠商（應付） <span class="x" data-close="fixedMask">✕</span></div>
    <div class="m-body">
      <p style="color:var(--brown);font-size:12px;">加入後，從「開始年月」起每個結帳月份都固定出現在應付清單（即使沒有移轉單據）。按「停用」後，從當月起不再出現，之前的月份不受影響。</p>
      <div class="form-group"><label>廠商（ID 或名稱，可連續加入多間）</label>
        <input type="text" id="fixedKw" class="form-control" autocomplete="off" placeholder="輸入 ID 或名稱即時搜尋…" oninput="fixedSearch()">
      </div>
      <div id="fixedSug" style="max-height:200px;overflow:auto;border:1px solid var(--sand);border-radius:4px;display:none;"></div>
      <div style="margin-top:8px;"><label>開始年月</label> <input type="month" id="fixedStart" class="form-control" style="width:170px;display:inline-block;">
        <button class="btn btn-warm" onclick="fixedAdd()">加入</button></div>
      <div id="fixedPick" style="margin-top:6px;font-weight:700;color:var(--ink);"></div>
      <div class="err-txt" id="fixedErr"></div>
      <table class="table table-condensed" style="margin-top:12px;font-size:13px;"><thead><tr><th>廠商</th><th>開始</th><th>狀態</th><th></th></tr></thead><tbody id="fixedTbody"></tbody></table>
    </div>
    <div class="m-foot"><button class="btn btn-default" data-close="fixedMask">關閉</button></div>
  </div>
</div>

<!-- ══════════ 人工新增應收／應付 ══════════ -->
<div class="m-mask" id="manualMask">
  <div class="m-win" style="width:460px;">
    <div class="m-head"><span id="manualTitle">人工新增應收</span> <span class="x" data-close="manualMask">✕</span></div>
    <div class="m-body">
      <p style="color:var(--brown);font-size:12px;">加入目前所選結帳月份的清單；金額留空，不影響系統自動帶出的資料。</p>
      <div class="form-group"><label id="manualLbl">客戶（ID 或名稱）</label>
        <input type="text" id="manualKw" class="form-control" autocomplete="off" placeholder="輸入 ID 或名稱即時搜尋…" oninput="manualSearch()">
      </div>
      <div id="manualList" style="max-height:240px;overflow:auto;border:1px solid var(--sand);border-radius:4px;display:none;"></div>
      <div id="manualPick" style="margin-top:8px;font-weight:700;color:var(--ink);"></div>
      <div class="err-txt" id="manualErr"></div>
    </div>
    <div class="m-foot">
      <button class="btn btn-default" data-close="manualMask">關閉</button>
      <button class="btn btn-warm" onclick="manualSave()">新增</button>
    </div>
  </div>
</div>

<!-- ══════════ 批次設定負責人（應收）══════════ -->
<div class="m-mask" id="ownerMask">
  <div class="m-win" style="width:420px;">
    <div class="m-head">批次設定負責人 <span class="x" data-close="ownerMask">✕</span></div>
    <div class="m-body">
      <p id="ownerAssignCnt" style="font-weight:700;color:var(--ink);"></p>
      <div class="form-group"><label>負責人</label>
        <select id="ownerSelect" class="form-control"><option value="">（清空負責人）</option></select>
      </div>
      <div class="err-txt" id="ownerErr"></div>
    </div>
    <div class="m-foot">
      <button class="btn btn-default" data-close="ownerMask">關閉</button>
      <button class="btn btn-warm" onclick="saveOwnerAssign()">套用</button>
    </div>
  </div>
</div>

<!-- ══════════ 雙擊列表列：此結帳月份的明細（唯讀）══════════ -->
<div class="m-mask" id="dtlMask">
  <div class="m-win" style="width:1000px;max-width:96%;">
    <div class="m-head"><span id="dtlTitle">明細</span> <span class="x" data-close="dtlMask">✕</span></div>
    <div class="m-body">
      <p class="hint" id="dtlSub"></p>
      <div class="tbl-wrap" style="max-height:60vh;overflow:auto;"><table class="art-t" id="dtlTbl"><thead></thead><tbody></tbody></table></div>
    </div>
  </div>
</div>

<!-- ══════════ 有折讓：此客戶此帳款月份綁定的折讓單與出貨／退貨單 ══════════ -->
<div class="m-mask" id="allowMask">
  <div class="m-win" style="width:1000px;max-width:96%;">
    <div class="m-head"><span id="allowTitle">折讓單</span> <span class="x" data-close="allowMask">✕</span></div>
    <div class="m-body">
      <p class="hint" id="allowSub"></p>
      <div id="allowBody" class="tbl-wrap" style="max-height:60vh;overflow:auto;"></div>
      <p class="hint" style="margin-top:8px;">開立與維護折讓單請到 <a href="allowance.php" target="_blank">折讓單頁面</a>。</p>
    </div>
  </div>
</div>

<!-- ══════════ 臨時結帳調整（應收）══════════ -->
<div class="m-mask" id="exMask">
  <div class="m-win">
    <div class="m-head">臨時結帳調整 <span class="x" data-close="exMask">✕</span></div>
    <div class="m-body">
      <p id="exTargetName" style="font-weight:700;color:var(--ink);"></p>
      <div class="row">
        <div class="col-md-4"><div class="form-group"><label>適用年月</label><input type="month" id="exYm" class="form-control"></div></div>
        <div class="col-md-4"><div class="form-group"><label>調整後結帳日</label><input type="date" id="exDate" class="form-control"></div></div>
        <div class="col-md-4"><div class="form-group"><label>原因</label><input type="text" id="exReason" class="form-control" maxlength="100"></div></div>
      </div>
      <button class="btn btn-sm btn-warm" onclick="exAdd()"><i class="fa fa-plus"></i> 新增</button>
      <div class="err-txt" id="exErr"></div>
      <table class="art-t" style="margin-top:10px;"><thead><tr><th>適用年月</th><th>調整後結帳日</th><th>原因</th><th style="width:40px;"></th></tr></thead>
        <tbody id="exTbody"></tbody></table>
    </div>
    <div class="m-foot"><button class="btn btn-default" data-close="exMask">關閉</button></div>
  </div>
</div>

<!-- ══════════ 使用說明 ══════════ -->
<div class="m-mask" id="helpUseMask">
  <div class="m-win">
    <div class="m-head">對帳進度追蹤 — 使用說明 <span class="x" data-close="helpUseMask">✕</span></div>
    <div class="m-body help-doc">
      <h4>這頁在做什麼</h4>
      <p>追蹤「這個月這家客戶/廠商的對帳作業，流程走到哪一關」——處理中 → 已對帳 → 已送會計 → 會計已接收 → 會計已處理。
      跟對帳底稿（reconcile.php，逐筆核對金額）完全分開，這裡只是流程進度看板。</p>
      <h4>前月份未對帳、折讓與應收標記</h4>
      <ul>
        <li>客戶（廠商）名稱旁的紅色「<b>?月未對帳</b>」＝2026-10 起前面月份仍是空白或處理中、也沒略過的月份；點它（或雙擊該列）明細會<b>分月顯示</b>。</li>
        <li>「<b>有折讓</b>」＝本帳款月份有折讓單，折讓項目在明細置頂、暖色底。折讓開立<b>之後的每個月</b>都會繼續出現（標「前期折讓」，不計入該月金額），直到有人在明細按「<b>已確認</b>」（該列變暖淺綠），<b>確認月份之後</b>就不再顯示；要取消請回到確認的那個月。</li>
        <li><b>出貨折讓</b>＝那筆貨還沒收款，開立後每個月都顯示，金額（含稅，扣除）算在你按下「已確認」的<b>那個對帳月份</b>（不是按下的日期）。<b>退貨折讓</b>＝那筆退貨已用折讓扣過款，在退貨單自己的帳款月份提示；之後的月份沒確認會繼續顯示（標「前期退貨折讓」，同樣擋「已送會計」），已確認的在下一個月再顯示一次供核對；該月明細裡那筆退貨整列刪去線、淺紅底、不算金額；<b>退貨折讓沒確認就不能按「已送會計」</b>，清單上方會用紅框列出是哪些客戶。誰、何時按下已確認都會記錄並顯示在該列。</li>
        <li>「<b>延到下月對帳</b>」＝這個月先不對、跟下個月一起對（客戶偶爾兩個月一起對帳）。狀態不變，下個月的明細會連同本月一起顯示；下個月按到「已對帳」以上時，延後的月份自動一併跟著。「已確認」與「延到下月對帳」的權限在「設定 → 角色權限矩陣」（應收）勾選。</li>
        <li>應收操作欄的「給客戶對帳單」「客戶提供對帳單」「已收款」是獨立標記，點一下標記（顯示日期）、再點取消，不影響狀態與工作天數統計；需本頁管理員、業務或會計角色。</li>
      </ul>
      <h4>資料怎麼來</h4>
      <ul>
        <li>應收：選定結帳月份後，自動抓出該月有出貨紀錄的客戶（與出貨單、對帳作業同一套結帳日口徑）。</li>
        <li>應付：自動抓出該結帳月份有加工移轉憑單的廠商（與「製程移轉一覽表」同一套廠商結帳日口徑）。</li>
        <li><b>列印清單</b>：依目前所在的「應收／應付」與目前篩選結果（全部，不只這一頁）列印 A4 清單，欄位只有編號、名稱、結帳日、狀態；應收與應付各自分開列印。</li>
        <li>狀態預設留空（尚未開始），要有人實際按過狀態按鈕才會改變，不會自動顯示「處理中」。</li>
      </ul>
      <h4>搜尋與篩選</h4>
      <ul>
        <li>搜尋框打字即時篩選（不用按查詢鍵），可用客戶/廠商編號或名稱模糊搜尋，並會即時列出符合的選項可直接點選。</li>
        <li>狀態卡片最左側「顯示全部」可一鍵清掉狀態篩選；也可以按「取消篩選」一次清空搜尋字串、負責人與狀態篩選。</li>
        <li>所有篩選（狀態卡片／搜尋／負責人）都只影響畫面顯示，不會重新打後端，換頁也不會跑掉。</li>
      </ul>
      <h4>狀態按鈕</h4>
      <ul>
        <li>操作欄顯示目前這個人可以按的所有狀態（可能不只一個），可以跳過中間階段直接按較後面的狀態——跳過的階段日期會自動帶入與實際按下那格相同的時間，工作天數統計才算得出來。</li>
        <li>是否允許跳過順序，應收／應付可在「設定」分開開關，關閉後只能依序一步一步按。</li>
        <li>「略過」鈕：此結帳月份不須對該客戶／廠商的帳時按下，會記錄是誰、什麼時候略過（可填原因），狀態顯示「已略過」；按「取消略過」可還原。誰可以略過由「設定→角色權限矩陣」最下面的「略過」列勾選（預設生管）。</li>
        <li>快速按鈕只有全站管理員才會看到全部狀態；本頁管理員（art_admin）與生管／業務／會計一樣，按鈕依「設定→角色權限矩陣」決定——本身兼任哪個角色就看得到該角色能按的狀態，若都沒有則該列不會出現任何快速按鈕。</li>
        <li>「改派」下拉選單（可回復到較早的狀態、或跳過順序被關閉時用來補按鈕涵蓋不到的狀態）只有全站管理員看得到。</li>
        <li>每個狀態能不能由哪個角色按，由管理員在「設定→角色權限矩陣」調整（同一個狀態可以同時勾生管與業務）。</li>
      </ul>
      <h4>結帳日快速修改</h4>
      <p>管理員可在清單上直接修改客戶/廠商的結帳模式與固定結帳日，會同步寫回主檔管理（客戶/廠商分頁），並留下修改紀錄，可到「修改紀錄」分頁查看與一鍵復原。</p>
      <h4>臨時結帳調整（僅應收）</h4>
      <p>某客戶某個月結帳日臨時提前或延後，可在清單每一列的「臨時調整」按鈕設定，與主檔管理→客戶編輯的設定是同一份資料。</p>
      <h4>應收負責人</h4>
      <p>管理員在「設定」先選部門、從部門人員裡挑人加入候選名單；進度清單勾選多筆客戶後按「批次設定負責人」即可一次指派。<strong>指派是從「目前正在看的那個結帳月份」往後自動套用相同設定，不會往前更改已經過去月份的負責人</strong>——例如在 10 月畫面指派了新的負責人，10 月（含）以後都會沿用，9 月以前維持原本的設定不變。負責人篩選下拉只列出目前這個月資料裡實際有出現的負責人，不是全部候選名單。</p>
      <h4>統計分析</h4>
      <p>按月/季/半年/年切換期間，看各分組（如「結帳日→已送會計」）的平均工作天數、本期自動分析（與上一期比較），以及本年度各期別的趨勢圖。分組可在「設定」新增/修改。</p>
      <h4>權限角色</h4>
      <ul>
        <li>art_admin 本頁管理員（可修改）／art_view_all 本頁管理員（唯讀，可看全部不能改）</li>
        <li>art_pm 生管／art_sales 業務／art_acc 會計——能按哪個狀態依權限矩陣設定</li>
      </ul>
    </div>
    <div class="m-foot"><button class="btn btn-warm" data-close="helpUseMask">關閉</button></div>
  </div>
</div>

<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/fastclick.js"></script>
<script src="../../resource/js/nprogress.js"></script>
<script src="../../resource/js/custom.min.js"></script>
<script src="../../code/highcharts.js"></script>
<script src="../../resource/js/eg_input_rules.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_input_rules.js') ?>"></script>
<script src="../../resource/js/eg_print_log.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_print_log.js') ?>"></script>
<script>
var API = '../../src/store/AccTrack_API.php';
var CSRF = <?= json_encode($CSRF) ?>;
var PERMS = <?= json_encode($perms) ?>;
var STATUSES = {}, ANCHORS = {}, MATRIX = {}, GROUPS = [];
var ALLOW_SKIP = {ar:true, ap:true}, SHOW_AMOUNT = true, DEFAULT_PER_PAGE = 6, EARLY_DAYS = 5;
var SIDE = 'ar';
var SELECTED = {};   // track_id => true（跨換頁保留）
var OWNER_POOL = [];

function openMask(id){ document.getElementById(id).style.display='block'; }
function closeMask(id){ document.getElementById(id).style.display='none'; }
document.addEventListener('click', function(e){
    if (e.target.classList && e.target.classList.contains('x') && e.target.dataset.close) closeMask(e.target.dataset.close);
    if (e.target.dataset && e.target.dataset.close && e.target.classList.contains('btn')) closeMask(e.target.dataset.close);
    if (e.target.classList && e.target.classList.contains('m-mask')) e.target.style.display='none';
});
function showToast(msg, type){
    if (window.toastr) { type==='error' ? toastr.error(msg) : toastr.success(msg); return; }
    // 本頁沒有載入 toastr：改用自動消失的提示，不再跳出要按確認的 alert
    var box = document.getElementById('rtToastBox');
    if (!box) {
        box = document.createElement('div');
        box.id = 'rtToastBox';
        box.style.cssText = 'position:fixed;right:20px;bottom:20px;z-index:20000;display:flex;flex-direction:column;gap:8px;align-items:flex-end;pointer-events:none;';
        document.body.appendChild(box);
    }
    var isErr = (type === 'error');
    var t = document.createElement('div');
    t.textContent = msg;
    t.style.cssText = 'pointer-events:auto;cursor:pointer;max-width:360px;padding:10px 16px;border-radius:6px;font-size:14px;line-height:1.5;box-shadow:0 4px 14px rgba(0,0,0,.18);transition:opacity .3s;opacity:1;white-space:pre-line;'
        + (isErr ? 'background:#DD5138;color:#fff;' : 'background:#8B5A2B;color:#fff;');
    t.title = '點一下關閉';
    t.onclick = function(){ if (t.parentNode) t.parentNode.removeChild(t); };
    box.appendChild(t);
    setTimeout(function(){ t.style.opacity = '0'; setTimeout(function(){ if (t.parentNode) t.parentNode.removeChild(t); }, 300); }, isErr ? 5000 : 2500);
}
function esc(s){ return String(s==null?'':s).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
function fmtMoney(v){ v = Number(v||0); return v.toLocaleString('en-US', {maximumFractionDigits:0}); }
function statusLabel(k){
    if (k === 'all') return '顯示全部';
    if (k === 'not_due') return '未到結帳日';
    if (k === 'early_recon') return '可提早對帳';
    if (k === 'need_recon') return '需對帳';
    if (k === 'skipped') return '已略過';
    if (k === 'unskipped') return '取消略過';
    if (k === 'deferred') return '延到下月對帳';
    if (k === 'undeferred') return '取消延後';
    return (k==='' || k==null) ? '需對帳' : (STATUSES[k] || k);
}
/* 每頁筆數下拉：固定選項 5/10/20/50 之外，把管理員設定的預設值也插進去（如 6），並預選它 */
function rebuildPerPageOptions(){
    var base = [5, 10, 20, 50];
    if (base.indexOf(DEFAULT_PER_PAGE) < 0) base.push(DEFAULT_PER_PAGE);
    base.sort(function(a,b){ return a-b; });
    var optsHtml = base.map(function(n){ return '<option value="'+n+'"' + (n===DEFAULT_PER_PAGE?' selected':'') + '>'+n+'</option>'; }).join('');
    document.getElementById('listPerPage').innerHTML = optsHtml;
    document.getElementById('logPerPage').innerHTML = optsHtml;
    LIST_PER_PAGE = DEFAULT_PER_PAGE;
    LOG_PER_PAGE = DEFAULT_PER_PAGE;
}
/* 列印清單：目前這一邊（應收／應付）、目前篩選後的全部資料（不只這一頁）。
   欄位只有：客戶／廠商ID、名稱、結帳日、狀態。版面依 ai-rules/16（公司全名、頁碼左下、A4 直式）。 */
var RT_COMPANY = <?= json_encode(function_exists('eg_company_full_name') ? eg_company_full_name($db) : '', JSON_UNESCAPED_UNICODE) ?>;
function printList(){
    var rows = FILTERED_ROWS || [];
    if (!rows.length) { showToast('目前沒有可列印的資料', 'err'); return; }
    var isAr = (SIDE === 'ar'), bm = document.getElementById('fBm').value || defaultBm();
    var title = (isAr ? '應收' : '應付') + '對帳進度清單';
    var pd = function(d){ return d ? String(d).replace(/-/g, '.') : '—'; };
    var now = new Date(), p2 = function(n){ return n < 10 ? '0' + n : '' + n; };
    var printTime = now.getFullYear() + '.' + p2(now.getMonth() + 1) + '.' + p2(now.getDate()) + ' ' + p2(now.getHours()) + ':' + p2(now.getMinutes());
    var body = rows.map(function(r, i){
        return '<tr><td class="c">' + (i + 1) + '</td><td class="c">' + esc(r.party_id || '—') + '</td><td>' + esc(r.party_name) + '</td>'
             + '<td class="c">' + pd(r.cutoff_date) + '</td><td class="c">' + esc(statusLabel(r.card_status)) + '</td></tr>';
    }).join('');
    var css = '@page{size:A4 portrait;margin:14mm 12mm 16mm 12mm;}'
        + 'body{font-family:"Microsoft JhengHei","PingFang TC",sans-serif;color:#222;font-size:10pt;margin:0;}'
        + '.co{text-align:center;font-size:15pt;font-weight:700;}.tt{text-align:center;font-size:13pt;font-weight:700;margin:2mm 0;}'
        + '.sub{text-align:center;font-size:9pt;color:#555;margin-bottom:4mm;}'
        + 'table{width:100%;border-collapse:collapse;table-layout:fixed;}thead{display:table-header-group;}tr{page-break-inside:avoid;}'
        + 'th,td{border:0.3mm solid #666;padding:1.6mm 2mm;word-break:break-all;}th{background:#F7E0BD;}.c{text-align:center;}';
    var html = '<!doctype html><html><head><meta charset="utf-8"><title>' + esc(title) + '</title><style>' + css + '</style></head><body>'
        + '<div class="co">' + esc(RT_COMPANY) + '</div><div class="tt">' + esc(title) + '</div>'
        + '<div class="sub">結帳月份：' + esc(bm) + '　共 ' + rows.length + ' 筆　列印時間：' + printTime + '</div>'
        + '<table><colgroup><col style="width:8%"><col style="width:18%"><col><col style="width:20%"><col style="width:20%"></colgroup>'
        + '<thead><tr><th>序</th><th>' + (isAr ? '客戶編號' : '廠商編號') + '</th><th>' + (isAr ? '客戶名稱' : '廠商名稱') + '</th><th>結帳日</th><th>狀態</th></tr></thead>'
        + '<tbody>' + body + '</tbody></table></body></html>';
    var w = window.open('', '_blank', 'width=1000,height=900,scrollbars=yes,resizable=yes');
    if (!w) { showToast('瀏覽器擋掉了彈出視窗，請允許本站彈出後再試', 'err'); return; }
    w.document.write(html); w.document.close(); w.focus();
    try { if (window.EGPrintLog) EGPrintLog.record({ source:'acc_recon_track', doc_name: title + ' ' + bm, doc_kind:'form' }); } catch(e){}
    setTimeout(function(){
        try {   // 頁碼（左下）：超過一頁才加，量寬度要用列印實際寬度
            var d = w.document;
            if (d.body.scrollHeight > 1000) {
                var st = d.createElement('style');
                st.textContent = "@page{ @bottom-left{ content:'第 ' counter(page) ' 頁／共 ' counter(pages) ' 頁'; font-size:9pt; color:#555; } }";
                d.head.appendChild(st);
            }
        } catch(e){}
        w.print();
    }, 500);
}
function statusBadge(k){ return '<span class="badge-st badge-' + (k===''?'need_recon':k) + '">' + esc(statusLabel(k)) + '</span>'; }

function api(data){
    data = data || {};
    data.csrf = CSRF;
    return $.ajax({ url: API, method: 'POST', data: data, dataType: 'json' })
        .fail(function(xhr){
            var r = {}; try { r = JSON.parse(xhr.responseText); } catch(e){}
            showToast(r.error || '發生錯誤', 'error');
            if (r.blocked) alert(r.error);   // 被規則擋下（例如退貨折讓未確認）：再用對話框明顯提示
        });
}
function apiGet(action, params){
    params = params || {}; params.action = action;
    return $.get(API, params).fail(function(xhr){
        var r = {}; try { r = JSON.parse(xhr.responseText); } catch(e){}
        showToast(r.error || '發生錯誤', 'error');
    });
}

/* ── 側別切換／分頁切換 ──────────────────────────────────────── */
function setSide(s){
    SIDE = s;
    document.getElementById('sideAr').classList.toggle('on', s==='ar');
    document.getElementById('sideAp').classList.toggle('on', s==='ap');
    document.getElementById('listTitle').textContent = (s==='ar' ? '應收' : '應付') + ' 進度清單';
    document.getElementById('btnManualAddTxt').textContent = '人工新增' + (s==='ar' ? '應收' : '應付');
    document.getElementById('fOwner').style.display = (s==='ar') ? '' : 'none';
    document.getElementById('zeroWrap').style.display = (s==='ap') ? '' : 'none';
    document.getElementById('btnFixed').style.display = (s==='ap' && PERMS.canFixed) ? '' : 'none';
    document.getElementById('fOwner').value = '';
    hideKwSuggest();
    clearSelection();
    LIST_PAGE = 1;
    loadList();
    if (document.getElementById('paneStat').classList.contains('on')) loadStat();
}
function switchTab(t){
    document.getElementById('tabList').classList.toggle('on', t==='list');
    document.getElementById('tabStat').classList.toggle('on', t==='stat');
    document.getElementById('tabLog').classList.toggle('on', t==='log');
    document.getElementById('paneList').classList.toggle('on', t==='list');
    document.getElementById('paneStat').classList.toggle('on', t==='stat');
    document.getElementById('paneLog').classList.toggle('on', t==='log');
    if (t==='stat') loadStat();
    if (t==='log') loadLog();
}

/* ── 進度清單 ─────────────────────────────────────────────── */
function defaultBm(){
    var d = new Date(); var m = d.getMonth()+1;
    return d.getFullYear() + '-' + (m<10?'0'+m:m);
}
function shiftBm(delta){
    var v = document.getElementById('fBm').value || defaultBm();
    var p = v.split('-'); var y = parseInt(p[0],10), m = parseInt(p[1],10) + delta;
    if (m < 1) { m = 12; y--; } if (m > 12) { m = 1; y++; }
    document.getElementById('fBm').value = y + '-' + (m<10?'0'+m:m);
    loadList();
}
var ST_FILTER = '';
var CARD_ORDER = [];
var LIST_CARD_ORDER = [];   // 進度清單的卡片比 CARD_ORDER 多一個最左側的「顯示全部」，統計分析的 KPI 卡不要這個
var LAST_COUNTS = {};
function renderStCards(counts){
    LAST_COUNTS = counts;
    var total = 0; Object.keys(counts).forEach(function(k){ total += counts[k]; });
    var html = '';
    LIST_CARD_ORDER.forEach(function(k){
        var val = (k==='all') ? total : (counts[k]||0);
        html += '<div class="st-card' + ((k==='all'?ST_FILTER==='':ST_FILTER===k)?' on':'') + '" data-st="' + k + '" onclick="toggleStFilter(\'' + k + '\')">' +
            '<div class="lab">' + esc(statusLabel(k)) + '</div><div class="val">' + val + '</div></div>';
    });
    document.getElementById('stCards').innerHTML = html;
}
function toggleStFilter(k){
    if (k === 'all') { ST_FILTER = ''; } else { ST_FILTER = (ST_FILTER===k) ? '' : k; }
    renderStCards(LAST_COUNTS);
    applyFilters();
}

function allowedTargets(row){
    // 結帳日還沒到、狀態還空白時，非本頁管理員不給操作（使用者要求：結帳開始後才顯示為「需對帳」，這時才可點選其他操作）
    if (!PERMS.canAdmin && row.card_status === 'not_due') return [];
    var order = Object.keys(STATUSES);
    var curIdx = row.status === '' ? -1 : order.indexOf(row.status);
    var skip = ALLOW_SKIP[row.side];
    var candidates = skip ? order.slice(curIdx+1) : order.slice(curIdx+1, curIdx+2);
    // 只有全站管理員(isAll)看得到所有按鈕；本頁管理員(art_admin)的快速按鈕也要依生管/業務/會計角色顯示
    // （使用者明確要求，且 art_admin 不再有「改派」下拉可繞過）——art_admin 若本身也兼任那些角色才看得到對應按鈕。
    if (PERMS.isAll) return candidates;
    var out = [];
    candidates.forEach(function(s){
        var allowed = (MATRIX[row.side] && MATRIX[row.side][s]) || [];
        if ((PERMS.isPm && allowed.indexOf('art_pm')>=0) || (PERMS.isSales && allowed.indexOf('art_sales')>=0) || (PERMS.isAcc && allowed.indexOf('art_acc')>=0)) out.push(s);
    });
    return out;
}

var ALL_ROWS = [];        // 這個月份／側別撈回來的全部資料（不受篩選影響）
var FILTERED_ROWS = [];   // 套用狀態卡片／搜尋／負責人篩選後的結果，renderListTbl() 只讀這個

var FIXED_KEY = '', FIXED_TMR = null;
function openFixed(){
    document.getElementById('fixedKw').value=''; document.getElementById('fixedSug').style.display='none';
    document.getElementById('fixedPick').textContent=''; document.getElementById('fixedErr').textContent=''; FIXED_KEY='';
    document.getElementById('fixedStart').value = document.getElementById('fBm').value || defaultBm();
    openMask('fixedMask'); fixedLoad();
}
function fixedLoad(){
    apiGet('fixed_list', {}).done(function(r){
        if (!r || !r.ok) return;
        document.getElementById('fixedTbody').innerHTML = r.rows.length ? r.rows.map(function(x){
            var on = !x.stop_month;
            return '<tr><td>'+esc(x.party_key)+'　'+esc(x.party_name)+'</td><td>'+esc(x.start_month)+'</td><td>'+(on?'啟用中':'已停用（'+esc(x.stop_month)+' 起不出現）')+'</td><td>'+(on?'<button class="btn btn-xs btn-default" onclick="fixedStop('+x.id+')">停用</button>':'')+'</td></tr>';
        }).join('') : '<tr><td colspan="4" class="c">尚未設定</td></tr>';
    });
}
function fixedSearch(){
    FIXED_KEY=''; document.getElementById('fixedPick').textContent='';
    clearTimeout(FIXED_TMR);
    FIXED_TMR = setTimeout(function(){
        var kw=document.getElementById('fixedKw').value.trim(), box=document.getElementById('fixedSug');
        if(!kw){box.style.display='none';return;}
        apiGet('party_search',{side:'ap',kw:kw}).done(function(r){
            if(!r||!r.ok)return;
            box.innerHTML = r.rows.length ? r.rows.map(function(p){var nm=p.short_name||p.full_name||'';
                return '<div class="fx-it" style="padding:6px 10px;cursor:pointer;border-bottom:1px solid var(--sand);" data-id="'+esc(p.id)+'" data-nm="'+esc(nm)+'"><b>'+esc(p.id)+'</b>　'+esc(nm)+'</div>';}).join('')
                : '<div style="padding:8px;color:var(--brown);">查無符合的資料</div>';
            box.style.display='block';
        });
    },250);
}
document.addEventListener('click', function(e){
    var it = e.target.closest ? e.target.closest('.fx-it') : null;
    if(!it) return;
    FIXED_KEY = it.dataset.id;
    document.getElementById('fixedPick').textContent='已選擇：'+it.dataset.id+'　'+it.dataset.nm;
    document.getElementById('fixedSug').style.display='none';
});
function fixedAdd(){
    var sm=document.getElementById('fixedStart').value;
    if(!FIXED_KEY){document.getElementById('fixedErr').textContent='請先搜尋並從清單點選廠商';return;}
    if(!sm){document.getElementById('fixedErr').textContent='請選擇開始年月';return;}
    document.getElementById('fixedErr').textContent='';
    api({action:'fixed_add', party_key:FIXED_KEY, start_month:sm}).done(function(r){
        if(r&&r.ok){showToast('已加入');FIXED_KEY='';document.getElementById('fixedKw').value='';document.getElementById('fixedPick').textContent='';fixedLoad();loadList(true);}
    });
}
function fixedStop(id){
    if(!confirm('確定停用？從本月起將不再出現在應付清單（之前的月份不受影響）。'))return;
    api({action:'fixed_stop', id:id}).done(function(r){ if(r&&r.ok){showToast(r.message||'已停用');fixedLoad();loadList(true);} });
}
var MANUAL_KEY = '', MANUAL_TMR = null;
function manualAllowed(){
    return PERMS.canAdmin || PERMS.isAcc || PERMS.isSales || PERMS.isPm;
}
function openManualAdd(){
    if (!manualAllowed()) { showToast('沒有人工新增的權限', 'error'); return; }
    var t = SIDE==='ar' ? '應收' : '應付';
    document.getElementById('manualTitle').textContent = '人工新增' + t;
    document.getElementById('manualLbl').textContent = (SIDE==='ar' ? '客戶' : '廠商') + '（ID 或名稱）';
    document.getElementById('manualKw').value = '';
    document.getElementById('manualList').style.display = 'none';
    document.getElementById('manualPick').textContent = '';
    document.getElementById('manualErr').textContent = '';
    MANUAL_KEY = '';
    openMask('manualMask');
    setTimeout(function(){ document.getElementById('manualKw').focus(); }, 50);
}
function manualSearch(){
    MANUAL_KEY = '';
    document.getElementById('manualPick').textContent = '';
    clearTimeout(MANUAL_TMR);
    MANUAL_TMR = setTimeout(function(){
        var kw = document.getElementById('manualKw').value.trim();
        var box = document.getElementById('manualList');
        if (!kw) { box.style.display = 'none'; return; }
        apiGet('party_search', {side:SIDE, kw:kw}).done(function(r){
            if (!r || !r.ok) return;
            if (!r.rows.length) { box.innerHTML = '<div style="padding:8px;color:var(--brown);">查無符合的資料</div>'; box.style.display = 'block'; return; }
            box.innerHTML = r.rows.map(function(p){
                var nm = p.short_name || p.full_name || '';
                var full = (p.full_name && p.full_name !== nm) ? ' <span style="color:var(--brown);">' + esc(p.full_name) + '</span>' : '';
                return '<div class="mp-it" style="padding:6px 10px;cursor:pointer;border-bottom:1px solid var(--sand);" data-id="' + esc(p.id) + '" data-nm="' + esc(nm) + '">' +
                       '<b>' + esc(p.id) + '</b>　' + esc(nm) + full + '</div>';
            }).join('');
            box.style.display = 'block';
        });
    }, 250);
}
document.addEventListener('click', function(e){
    var it = e.target.closest ? e.target.closest('.mp-it') : null;
    if (!it) return;
    MANUAL_KEY = it.dataset.id;
    document.getElementById('manualPick').textContent = '已選擇：' + it.dataset.id + '　' + it.dataset.nm;
    document.getElementById('manualList').style.display = 'none';
    document.getElementById('manualErr').textContent = '';
});
function manualDel(side, key){
    if (!confirm('確定刪除這筆人工新增的對象？（僅移出此結帳月份的清單）')) return;
    var bm = document.getElementById('fBm').value || defaultBm();
    api({action:'manual_delete', side:side, bm:bm, party_key:key}).done(function(r){
        if (r && r.ok) { showToast('已刪除'); loadList(true); }
    });
}
function manualSave(){
    if (!MANUAL_KEY) { document.getElementById('manualErr').textContent = '請先搜尋並從清單點選一筆' + (SIDE==='ar' ? '客戶' : '廠商'); return; }
    var bm = document.getElementById('fBm').value || defaultBm();
    api({action:'manual_add', side:SIDE, bm:bm, party_key:MANUAL_KEY}).done(function(r){
        if (r && r.ok) { closeMask('manualMask'); showToast('已新增'); loadList(true); }
    });
}

/* 本月份還沒確認的退貨折讓：清單上方紅色提示（這些客戶按「已送會計」會被擋下） */
function renderRetAllowBanner(list, bm){
    var el = document.getElementById('retAllowBanner');
    if (!list.length || SIDE !== 'ar') { el.className = ''; el.innerHTML = ''; return; }
    el.innerHTML = '<b>⚠ ' + esc(bm) + ' 有 ' + list.length + ' 位客戶的退貨折讓尚未確認，不能按「已送會計」：</b><br>'
        + list.map(function(x){ return esc(x.customer) + '（' + x.nos.map(esc).join('、') + '）'; }).join('　｜　')
        + '<br><span style="font-size:12px;">請雙擊該客戶列開啟明細，在「退貨折讓」那一列按「已確認」。</span>';
    el.className = 'show';
}
function loadList(keepPage){
    var bm = document.getElementById('fBm').value || defaultBm();
    var keepY = window.pageYOffset;
    document.getElementById('fBm').value = bm;
    // 篩選一律即時在前端做（不需要查詢按鈕）：這裡只在換結帳月份／側別時才打後端拿整個月的資料
    apiGet('list', {side:SIDE, bm:bm, zero:(SIDE==='ap' && document.getElementById('fZero').checked)?1:0, _:Date.now()}).done(function(r){
        if (!r || !r.ok) return;
        ALL_ROWS = r.rows;
        renderRetAllowBanner(r.ret_allow_todo || [], bm);
        renderStCards(r.counts);
        rebuildOwnerFilterOptions();
        applyFilters(keepPage === true);
        if (keepPage === true) window.scrollTo(0, keepY);
    });
}

/* 依狀態卡片／搜尋框／負責人下拉，即時過濾 ALL_ROWS（全部在前端做，不打後端） */
function applyFilters(keepPage){
    var rows = ALL_ROWS;
    if (ST_FILTER) rows = rows.filter(function(r){ return r.card_status === ST_FILTER; });
    var kw = document.getElementById('fKw').value.trim();
    if (kw) rows = rows.filter(function(r){ return rowMatchesKw(r, kw); });
    var ownerSel = (SIDE==='ar') ? document.getElementById('fOwner').value : '';
    if (ownerSel !== '') {
        var ownerNum = parseInt(ownerSel, 10);
        rows = rows.filter(function(r){ return ownerNum === 0 ? !r.owner_id : (r.owner_id === ownerNum); });
    }
    FILTERED_ROWS = rows;
    if (keepPage !== true) LIST_PAGE = 1;
    renderListTbl();
}
function rowMatchesKw(r, kw){
    kw = kw.toLowerCase();
    return (r.party_name||'').toLowerCase().indexOf(kw) >= 0 ||
           (r.party_short||'').toLowerCase().indexOf(kw) >= 0 ||
           (r.party_id||'').toLowerCase().indexOf(kw) >= 0;
}
function clearFilters(){
    ST_FILTER = '';
    document.getElementById('fKw').value = '';
    document.getElementById('fOwner').value = '';
    hideKwSuggest();
    renderStCards(LAST_COUNTS);
    applyFilters();
}

/* 負責人篩選下拉：只列出這個月份資料裡實際有出現的負責人（使用者要求），不是候選名單全部 */
function rebuildOwnerFilterOptions(){
    var sel = document.getElementById('fOwner');
    var keep = sel.value;
    var seen = {}, opts = [];
    ALL_ROWS.forEach(function(r){
        if (r.owner_id && !seen[r.owner_id]) { seen[r.owner_id] = true; opts.push({id:r.owner_id, name:r.owner_name}); }
    });
    opts.sort(function(a,b){ return String(a.name).localeCompare(String(b.name)); });
    sel.innerHTML = '<option value="">— 全部負責人 —</option><option value="0">（未指派）</option>' +
        opts.map(function(o){ return '<option value="'+o.id+'">'+esc(o.name)+'</option>'; }).join('');
    if (opts.some(function(o){ return String(o.id)===keep; }) || keep==='0' || keep==='') sel.value = keep;
}

/* 搜尋框模糊比對自動完成：從 ALL_ROWS 即時找出符合的客戶/廠商，列成下拉可點選 */
function onKwInput(){
    var kw = document.getElementById('fKw').value.trim();
    applyFilters();
    var box = document.getElementById('kwSuggest');
    if (!kw) { box.classList.remove('show'); return; }
    var matches = ALL_ROWS.filter(function(r){ return rowMatchesKw(r, kw); }).slice(0, 10);
    if (!matches.length) { box.innerHTML = '<div class="empty">沒有符合的客戶/廠商</div>'; box.classList.add('show'); return; }
    box.innerHTML = matches.map(function(r){
        return '<div class="it" onmousedown="selectKwSuggest(\''+esc(r.party_name).replace(/'/g,"\\'")+'\')">' +
            '<span class="id">' + esc(r.party_id||'—') + '</span><span class="nm">' + esc(r.party_name) + '</span></div>';
    }).join('');
    box.classList.add('show');
}
function selectKwSuggest(name){
    document.getElementById('fKw').value = name;
    hideKwSuggest();
    applyFilters();
}
function hideKwSuggest(){ document.getElementById('kwSuggest').classList.remove('show'); }

/* 頁內分頁（換頁鈕在表格右上角，預設每頁筆數由管理員在設定調整） */
var LIST_PAGE = 1, LIST_PER_PAGE = 6;
function listPagePrev(){ if (LIST_PAGE>1) { LIST_PAGE--; renderListTbl(); } }
function listPageNext(){ LIST_PAGE++; renderListTbl(); }

function renderListTbl(){
    var rows = FILTERED_ROWS;
    var isAr = (SIDE==='ar');
    var canBatch = isAr && (PERMS.canAdmin || PERMS.isSales);

    var cols = [];
    if (canBatch) cols.push('<th style="width:30px;"><input type="checkbox" id="chkAll" onchange="toggleAllChk(this.checked)"></th>');
    cols.push('<th style="width:58px;">' + (isAr?'客戶編號':'廠商編號') + '</th>');
    cols.push('<th style="width:150px;">' + (isAr?'客戶':'廠商') + '</th>');
    cols.push('<th style="width:70px;">結帳日</th>');
    if (!isAr) cols.push('<th style="width:50px;">筆數</th>');
    if (SHOW_AMOUNT) cols.push('<th style="width:95px;">本期金額(含稅)</th>');
    if (isAr) cols.push('<th style="width:120px;">對帳單</th>');
    if (isAr) cols.push('<th style="width:85px;">負責人</th>');
    cols.push('<th style="width:95px;">狀態</th>');
    cols.push('<th style="width:' + (isAr ? 250 : 170) + 'px;">操作</th>');
    cols.push('<th style="width:60px;">結帳日設定</th>');
    if (isAr) cols.push('<th style="width:60px;">臨時調整</th>');
    document.getElementById('listTbl').querySelector('thead').innerHTML = '<tr>' + cols.join('') + '</tr>';
    var colCount = cols.length;

    var totalPages = Math.max(1, Math.ceil(rows.length / LIST_PER_PAGE));
    if (LIST_PAGE > totalPages) LIST_PAGE = totalPages;
    document.getElementById('listPageLabel').textContent = '第 ' + LIST_PAGE + ' / ' + totalPages + ' 頁（共 ' + rows.length + ' 筆）';
    var pageRows = rows.slice((LIST_PAGE-1)*LIST_PER_PAGE, LIST_PAGE*LIST_PER_PAGE);

    if (!rows.length) {
        document.getElementById('listTbl').querySelector('tbody').innerHTML = '<tr><td colspan="' + colCount + '" class="c">這個月份沒有符合條件的資料</td></tr>';
        updateBatchBar();
        return;
    }
    var html = '';
    pageRows.forEach(function(r){
        var targetType = isAr ? 'customer' : 'maker';
        var targetId = r.party_id || '';
        var targets = r.skipped ? [] : allowedTargets(r);
        var btns = targets.map(function(s){
            return '<button class="btn btn-warm row-btn" onclick="doSetStatus(' + r.track_id + ',\'' + s + '\')">' + esc(statusLabel(s)) + '</button>';
        }).join('');
        if (canSkip(r.side) && (r.skipped || r.status === '')) {   // 已點選過狀態的不顯示略過；已略過的保留「取消略過」
            btns += r.skipped
                ? ' <button class="btn btn-default row-btn" onclick="doSkip(' + r.track_id + ',0)">取消略過</button>'
                : ' <button class="btn btn-default row-btn" title="此月份不須對此' + (isAr?'客戶':'廠商') + '的帳" onclick="doSkip(' + r.track_id + ',1)">略過</button>';
        }
        if (isAr && !r.skipped && canMx('defer') && (r.deferred || r.status === '' || r.status === 'processing')) {   // 延到下月對帳（兩個月一起對）
            btns += r.deferred
                ? ' <button class="btn btn-default row-btn" onclick="doDefer(' + r.track_id + ',0)">取消延後</button>'
                : ' <button class="btn btn-default row-btn" title="這個月先不對，跟下個月一起對帳" onclick="doDefer(' + r.track_id + ',1)">延到下月對帳</button>';
        }
        if (PERMS.isAll && !r.skipped) {
            // 使用者明確要求：本頁管理員(art_admin)不要有「改派」下拉——只有全站管理員(isAll)才看得到。
            // 已經有按鈕可以按的狀態就不在下拉選單裡重複出現；下拉只保留按鈕涵蓋不到的
            // （例如回復到較早狀態、或跳過順序被關閉時被按鈕排除掉的）
            var dropdownOpts = Object.keys(STATUSES).filter(function(k){ return k!==r.status && targets.indexOf(k)<0; });
            if (dropdownOpts.length) {
                btns += ' <select class="form-control input-sm" style="width:90px;display:inline-block;" onchange="if(this.value)doSetStatus(' + r.track_id + ',this.value);this.value=\'\';">' +
                    '<option value="">（改派）</option>' +
                    dropdownOpts.map(function(k){ return '<option value="'+k+'">'+esc(STATUSES[k])+'</option>'; }).join('') +
                    '</select>';
            }
        }
        var settleBtn = (PERMS.canSettle && targetId) ? '<button class="icon-btn" title="修改結帳日" onclick="openSettleMask(\''+targetType+'\',\''+esc(targetId)+'\',\''+esc(r.party_name)+'\',\''+(r.settlement_mode||'FIXED')+'\','+(r.settlement_day||'')+')"><i class="fa fa-pencil"></i></button>' : '';

        var tds = [];
        if (canBatch) tds.push('<td class="c"><input type="checkbox" class="row-chk" data-tid="' + r.track_id + '" ' + (SELECTED[r.track_id]?'checked':'') + ' onchange="toggleChk(' + r.track_id + ',this.checked)"></td>');
        tds.push('<td class="c">' + esc(r.party_id || '—') + '</td>');
        tds.push('<td>' + esc(r.party_name) + (r.allow_cnt>0 ? ' <a href="javascript:void(0)" class="allow-badge" data-cid="'+esc(r.party_id||'')+'" data-name="'+esc(r.party_name)+'" title="本月顯示 '+r.allow_cnt+' 張折讓單'+(r.allow_carry?'（其中 '+r.allow_carry+' 張是前期折讓）':'')+(r.allow_todo?'，尚有 '+r.allow_todo+' 筆未確認':'')+'，點開看綁定的出貨／退貨單">'+(r.allow_carry&&r.allow_carry===r.allow_cnt?'前期折讓':'有折讓')+(r.allow_cnt>1?' '+r.allow_cnt:'')+'</a>' : '') + ((r.prior_unrecon && r.prior_unrecon.length) ? ' <a href="javascript:void(0)" class="prior-btn" title="前月份還沒對帳，點開分月查看明細">' + priorLabel(r.prior_unrecon) + '未對帳</a>' : '') + (r.in_master?'':' <span class="hint" style="color:var(--coral);">(未建主檔)</span>') + (r.manual?' <span class="hint">(人工新增)</span>':'') + (r.fixed?' <span class="hint">(固定對帳)</span>':'') + ((r.zero_ship && !r.manual)?' <span class="hint">($0出貨)</span>':'') + ((r.manual && PERMS.canAdmin)?' <button class="icon-btn" title="刪除人工新增" onclick="manualDel(\''+r.side+'\',\''+esc(r.party_key)+'\')"><i class="fa fa-trash"></i></button>':'') + (isAr ? custInfoHtml(r) : '') + '</td>');
        tds.push('<td class="c">' + (r.cutoff_date||'—') + (r.settle_at ? '<div style="font-size:10px;color:#8a6d4b;line-height:1.3;">' + esc(r.settle_by||'') + ' ' + esc(String(r.settle_at).replace(/-/g,'.')) + ' 修改</div>' : '') + '</td>');
        if (!isAr) tds.push('<td class="n">' + (r.cnt||0) + '</td>');
        if (SHOW_AMOUNT) tds.push('<td class="n">' + fmtMoney(r.total_amt) + '</td>');
        if (isAr) {
            var isCo = r.recon_provide_by === 'company';
            var chs = String(r.recon_channels || '').split(',').filter(Boolean);
            var needBadge = r.need_recon_stmt
                ? '<span class="badge-need' + (isCo ? ' badge-need-co' : '') + '">需要（' + (isCo ? '本公司' : '客戶') + '）</span>' +
                  (chs.length ? '<div class="ci-chan ' + (isCo ? 'ci-chan-co' : 'ci-chan-cu') + '">' + chs.map(function(x){ return (x === '私Line' && r.recon_line_contact) ? esc(x) + '：' + esc(r.recon_line_contact) : esc(x); }).join('、') + '</div>' : '')
                : '<span class="badge-nneed">不需要</span>';
            tds.push('<td class="c">' + needBadge + '</td>');
            tds.push('<td class="c">' + esc(r.owner_name || '—') + '</td>');
        }
        if (r.skipped) {
            tds.push('<td class="c">' + statusBadge('skipped') + '<div style="font-size:10px;color:#8a6d4b;line-height:1.3;" title="' + esc(r.skipped_reason||'') + '">' + esc(r.skipped_by||'') + ' ' + esc(String(r.skipped_at||'').substr(0,16).replace(/-/g,'.')) + ' 略過' + (r.skipped_reason ? '<br>' + esc(r.skipped_reason) : '') + '</div></td>');
        } else
        tds.push('<td class="c">' + statusBadge(r.card_status) + (r.status_at ? '<div style="font-size:10px;color:#8a6d4b;line-height:1.3;">' + esc(String(r.status_at).replace(/-/g,'.')) + '</div>' : '')
            + (r.deferred ? '<div class="defer-note" title="' + esc(r.deferred_reason||'') + '">⏭ 延到下月對帳<br>' + esc(r.deferred_by||'') + ' ' + esc(String(r.deferred_at||'').substr(0,16).replace(/-/g,'.')) + '</div>' : '') + '</td>');
        if (isAr) btns += '<div>' + flagBtns(r) + '</div>';
        tds.push('<td class="c">' + btns + '</td>');
        tds.push('<td class="c">' + settleBtn + '</td>');
        if (isAr) {
            var exBtn = (targetId && (PERMS.canAdmin||PERMS.isSales)) ? '<button class="icon-btn" title="臨時結帳調整" onclick="openExMaskFor(\''+esc(targetId)+'\',\''+esc(r.party_name)+'\')"><i class="fa fa-calendar-plus-o"></i></button>' : '';
            tds.push('<td class="c">' + exBtn + '</td>');
        }
        html += '<tr class="dtl-row" data-key="' + esc(r.party_key || '') + '" data-party="' + esc(r.party_id || '') + '" data-name="' + esc(r.party_name) + '" title="雙擊查看本結帳月份明細">' + tds.join('') + '</tr>';
    });
    document.getElementById('listTbl').querySelector('tbody').innerHTML = html;
    updateBatchBar();
}
/* 客戶名稱下方：對帳單提供方式＋帳務備註（過長收合，可點開看全部） */
function custInfoHtml(r){
    var h = '';
    var note = String(r.billing_note || '').trim();
    if (note) {
        var long = note.length > 40 || note.split('\n').length > 2;
        h += '<div class="ci-note' + (long ? ' ci-clamp' : '') + '">' + esc(note) + '</div>' +
             (long ? '<a href="javascript:void(0)" class="ci-more" onclick="event.stopPropagation();toggleCiNote(this)">…顯示更多</a>' : '');
    }
    return h;
}
function toggleCiNote(a){
    var n = a.previousElementSibling; if (!n) return;
    var open = n.classList.toggle('ci-clamp') === false;
    a.textContent = open ? '收合' : '…顯示更多';
}
/* 前月份未對帳：「10月未對帳」「10、11月未對帳」（跨年的月份加上年份） */
function priorLabel(months){
    var by = (document.getElementById('fBm').value || '').slice(0,4);
    return months.map(function(m){ return (m.slice(0,4)===by ? '' : m.slice(2,4)+'/') + parseInt(m.slice(5),10); }).join('、') + '月';
}
/* 應收獨立標記按鈕：給客戶對帳單／客戶提供對帳單／已收款（點一下標記、已標記再點一下取消） */
var FLAG_DEFS = {given:'給客戶對帳單', recv:'客戶提供對帳單', paid:'已收款'};
function canFlag(k){
    if (PERMS.isAll || PERMS.canAdmin) return true;
    var al = (MATRIX.ar && MATRIX.ar['flag_'+k]) || [];
    return (PERMS.isPm && al.indexOf('art_pm')>=0) || (PERMS.isSales && al.indexOf('art_sales')>=0) || (PERMS.isAcc && al.indexOf('art_acc')>=0);
}
function flagBtns(r){
    var fl = r.flags || {};
    return Object.keys(FLAG_DEFS).map(function(k){
        var f = fl[k], on = !!f, can = canFlag(k);
        var tip = on ? (FLAG_DEFS[k] + '：' + (f.by||'') + ' ' + String(f.at||'').replace(/-/g,'.') + '（再點一下取消）') : ('標記「' + FLAG_DEFS[k] + '」');
        return '<button class="flag-btn' + (on?' on':'') + '" ' + (can?'':'disabled ') + 'title="' + esc(tip) + '" onclick="doFlag(' + r.track_id + ',\'' + k + '\',' + (on?0:1) + ')">' + (on?'✓ ':'') + FLAG_DEFS[k] + (on ? ' <span style="font-size:10px;">' + esc(String(f.at||'').slice(5,10).replace('-','.')) + '</span>' : '') + '</button>';
    }).join('');
}
function doFlag(trackId, flag, on){
    if (!on && !confirm('確定取消「' + FLAG_DEFS[flag] + '」標記？')) return;
    api({action:'flag_set', track_id:trackId, flag:flag, on:on}).done(function(r){
        if (r && r.ok) { showToast(r.message||'已更新','success'); loadList(true); }
    });
}
function canSkip(side){
    if (PERMS.isAll || PERMS.canAdmin) return true;
    var allowed = (MATRIX[side] && MATRIX[side]['skip']) || [];
    return (PERMS.isPm && allowed.indexOf('art_pm')>=0) || (PERMS.isSales && allowed.indexOf('art_sales')>=0) || (PERMS.isAcc && allowed.indexOf('art_acc')>=0);
}
function doSkip(trackId, on){
    var reason = '';
    if (on) {
        reason = prompt('此月份不須對帳，確定略過？（會記錄你與時間）\n略過原因（可留空）：', '');
        if (reason === null) return;
    } else if (!confirm('確定取消略過？')) return;
    api({action:'skip_set', track_id:trackId, skip:on?1:0, reason:reason}).done(function(r){
        if (r && r.ok) { showToast(r.message||'已更新','success'); loadList(true); }
    });
}
/* 應收矩陣上的功能權限（defer＝延到下月對帳、allow_confirm＝折讓已確認）；後端同規則再驗 */
function canMx(key){
    if (PERMS.isAll || PERMS.canAdmin) return true;
    var al = (MATRIX.ar && MATRIX.ar[key]) || [];
    return (PERMS.isPm && al.indexOf('art_pm')>=0) || (PERMS.isSales && al.indexOf('art_sales')>=0) || (PERMS.isAcc && al.indexOf('art_acc')>=0);
}
function doDefer(trackId, on){
    var reason = '';
    if (on) {
        reason = prompt('這個月先不對帳，跟下個月一起對？（會記錄你與時間）\n原因（可留空）：', '');
        if (reason === null) return;
    } else if (!confirm('確定取消「延到下月對帳」？')) return;
    api({action:'defer_set', track_id:trackId, on:on?1:0, reason:reason}).done(function(r){
        if (r && r.ok) { showToast(r.message||'已更新','success'); loadList(true); }
    });
}
function doSetStatus(trackId, to){
    api({action:'set_status', track_id:trackId, to_status:to}).done(function(r){
        if (r && r.ok) { showToast(r.message||'已更新','success'); loadList(true); }
    });
}

/* ── 批次選取／指派負責人 ─────────────────────────────────────── */
function toggleChk(tid, on){ if (on) SELECTED[tid]=true; else delete SELECTED[tid]; updateBatchBar(); }
function toggleAllChk(on){
    document.querySelectorAll('#listTbl .row-chk').forEach(function(cb){ cb.checked = on; toggleChk(parseInt(cb.dataset.tid,10), on); });
}
function clearSelection(){ SELECTED = {}; updateBatchBar(); }
function updateBatchBar(){
    var cnt = Object.keys(SELECTED).length;
    document.getElementById('batchCnt').textContent = cnt;
    document.getElementById('batchBar').classList.toggle('show', cnt>0 && SIDE==='ar');
}
function openOwnerAssignMask(){
    var cnt = Object.keys(SELECTED).length;
    if (!cnt) { showToast('請先勾選要指派的客戶','error'); return; }
    document.getElementById('ownerAssignCnt').textContent = '已選 ' + cnt + ' 筆';
    var sel = document.getElementById('ownerSelect');
    sel.innerHTML = '<option value="">（清空負責人）</option>' + OWNER_POOL.map(function(p){
        return '<option value="'+p.user_id+'" data-name="'+esc(p.user_name)+'">'+esc(p.dept_name||'')+' '+esc(p.user_name)+'</option>';
    }).join('');
    document.getElementById('ownerErr').textContent = '';
    openMask('ownerMask');
}
function saveOwnerAssign(){
    var sel = document.getElementById('ownerSelect');
    var opt = sel.options[sel.selectedIndex];
    var ownerId = sel.value, ownerName = ownerId ? opt.dataset.name : '';
    api({action:'owner_set_batch', track_ids: JSON.stringify(Object.keys(SELECTED).map(Number)), owner_id:ownerId, owner_name:ownerName}).done(function(r){
        if (r && r.ok) { showToast('已指派 ' + r.updated + ' 筆','success'); closeMask('ownerMask'); clearSelection(); loadList(true); }
        else if (r) document.getElementById('ownerErr').textContent = r.error||'';
    });
}
function loadOwnerPool(){
    apiGet('owner_pool_list', {}).done(function(r){
        if (!r || !r.ok) return;
        OWNER_POOL = r.rows;
        var sel = document.getElementById('fOwner');
        var keep = sel.value;
        sel.innerHTML = '<option value="">— 全部負責人 —</option><option value="0">（未指派）</option>' +
            OWNER_POOL.map(function(p){ return '<option value="'+p.user_id+'">'+esc(p.dept_name||'')+' '+esc(p.user_name)+'</option>'; }).join('');
        sel.value = keep;
    });
}

/* ── 結帳日快速修改 ──────────────────────────────────────────── */
var SETTLE_TARGET = null;
function openSettleMask(type, id, name, mode, day){
    SETTLE_TARGET = {type:type, id:id};
    document.getElementById('settleTargetName').textContent = name;
    document.getElementById('seMode').value = mode || 'FIXED';
    document.getElementById('seDay').value = day || '';
    document.getElementById('seDayWrap').style.display = (document.getElementById('seMode').value==='FIXED') ? '' : 'none';
    document.getElementById('settleErr').textContent = '';
    openMask('settleMask');
}
function saveSettle(){
    if (!SETTLE_TARGET) return;
    var mode = document.getElementById('seMode').value;
    var day = document.getElementById('seDay').value;
    if (mode==='FIXED' && (!day || day<1 || day>31)) { document.getElementById('settleErr').textContent = '固定結帳日請輸入 1~31'; return; }
    api({action:'settle_quick_edit', target_type:SETTLE_TARGET.type, target_id:SETTLE_TARGET.id, settlement_mode:mode, settlement_day:(mode==='FIXED'?day:'')}).done(function(r){
        if (r && r.ok) { showToast(r.message,'success'); closeMask('settleMask'); loadList(true); }
        else if (r) document.getElementById('settleErr').textContent = r.error||'';
    });
}

/* ── 修改紀錄（獨立分頁，伺服器端分頁）───────────────────────────── */
var LOG_PAGE = 1, LOG_PER_PAGE = 6;
function logPagePrev(){ if (LOG_PAGE>1) { LOG_PAGE--; loadLog(); } }
function logPageNext(){ LOG_PAGE++; loadLog(); }
function loadLog(){
    apiGet('change_log_all', {target_type:document.getElementById('logType').value, kw:document.getElementById('logKw').value.trim(), page:LOG_PAGE, per_page:LOG_PER_PAGE}).done(function(r){
        if (!r || !r.ok) return;
        var totalPages = Math.max(1, Math.ceil(r.total / LOG_PER_PAGE));
        document.getElementById('logPageLabel').textContent = '第 ' + r.page + ' / ' + totalPages + ' 頁（共 ' + r.total + ' 筆）';
        var html = '';
        if (!r.rows.length) html = '<tr><td colspan="8" class="c">尚無修改紀錄</td></tr>';
        r.rows.forEach(function(l){
            var canRevert = PERMS.canAdmin && !l.reverted;
            html += '<tr><td>' + esc(l.target_name) + '</td><td>' + esc(l.field) + '</td><td>' + esc(l.old_value) + '</td><td>' + esc(l.new_value) + '</td>' +
                '<td>' + esc(l.changed_by_cname||l.changed_by_name) + '</td><td>' + esc(l.changed_at) + '</td>' +
                '<td>' + (l.reverted ? '已復原' : (l.revert_of_id ? '復原自 #'+l.revert_of_id : '—')) + '</td>' +
                '<td>' + (canRevert ? '<button class="btn btn-xs btn-danger-o" onclick="doRevert('+l.id+')">復原</button>' : '') + '</td></tr>';
        });
        document.getElementById('logTbl').querySelector('tbody').innerHTML = html;
    });
}
function doRevert(logId){
    if (!confirm('確定要復原這筆修改嗎？')) return;
    api({action:'settle_revert', log_id:logId}).done(function(r){
        if (r && r.ok) { showToast('已復原','success'); loadLog(); loadList(true); }
    });
}

/* ── 臨時結帳調整（應收）──────────────────────────────────────── */
var EX_TARGET = null;
function openExMaskFor(customerId, name){
    EX_TARGET = customerId;
    document.getElementById('exTargetName').textContent = name + '（' + customerId + '）';
    document.getElementById('exYm').value = ''; document.getElementById('exDate').value = ''; document.getElementById('exReason').value = '';
    document.getElementById('exErr').textContent = '';
    loadExList();
    openMask('exMask');
}
function loadExList(){
    apiGet('settle_ex_list', {customer_id:EX_TARGET}).done(function(r){
        if (!r || !r.ok) return;
        var html = '';
        r.rows.forEach(function(e){
            html += '<tr><td>' + esc(e.target_year_month) + '</td><td>' + esc(e.adjusted_date) + '</td><td>' + esc(e.reason) + '</td>' +
                '<td><button class="icon-btn" onclick="exDel(' + e.exception_id + ')"><i class="fa fa-trash"></i></button></td></tr>';
        });
        document.getElementById('exTbody').innerHTML = html || '<tr><td colspan="4" class="c">尚未設定</td></tr>';
    });
}
function exAdd(){
    var ym = document.getElementById('exYm').value, d = document.getElementById('exDate').value, reason = document.getElementById('exReason').value.trim();
    if (!ym || !d) { document.getElementById('exErr').textContent = '請填適用年月與調整後結帳日'; return; }
    api({action:'settle_ex_save', customer_id:EX_TARGET, ym:ym, adjusted:d, reason:reason}).done(function(r){
        if (r && r.ok) { showToast('已儲存','success'); loadExList(); loadList(true); document.getElementById('exReason').value=''; }
        else if (r) document.getElementById('exErr').textContent = r.error||'';
    });
}
function exDel(id){
    if (!confirm('確定刪除這筆臨時結帳調整？')) return;
    api({action:'settle_ex_delete', exception_id:id}).done(function(r){ if (r && r.ok) { loadExList(); loadList(true); } });
}

/* ── 統計分析 ─────────────────────────────────────────────── */
var GRANS = {'month':'月','quarter':'季','half':'半年','year':'整年'};
var GRAN_IDX = { year:[['1','整年']], half:[['1','上半年'],['2','下半年']],
                 quarter:[['1','第 1 季'],['2','第 2 季'],['3','第 3 季'],['4','第 4 季']], month:null };
function fillGranYear(years){
    var sy = document.getElementById('sYear'), sg = document.getElementById('sGran');
    sy.innerHTML = years.map(function(y){ return '<option value="'+y+'">'+y+'</option>'; }).join('');
    sy.value = <?= json_encode($defYear) ?>;
    sg.innerHTML = Object.keys(GRANS).map(function(k){ return '<option value="'+k+'">'+GRANS[k]+'</option>'; }).join('');
    sg.value = 'month';
    fillIdx();
}
function fillIdx(){
    var g = document.getElementById('sGran').value;
    var list = GRAN_IDX[g];
    if (!list) { list = []; for (var m=1;m<=12;m++) list.push([String(m), m+'月']); }
    document.getElementById('sIdx').innerHTML = list.map(function(p){ return '<option value="'+p[0]+'">'+p[1]+'</option>'; }).join('');
    var now = new Date();
    if (g==='month') document.getElementById('sIdx').value = String(now.getMonth()+1);
}
function loadStat(){
    var year = document.getElementById('sYear').value, gran = document.getElementById('sGran').value, idx = document.getElementById('sIdx').value;
    document.getElementById('statSideLabel').textContent = (SIDE==='ar' ? '應收' : '應付') + ' 統計分析';
    apiGet('stats', {side:SIDE, year:year, gran:gran, idx:idx}).done(function(r){
        if (!r || !r.ok) return;
        renderStatKpi(r.counts, r.period);
        renderInsights(r.insights);
        renderGroupTbl(r.stat.groups);
        renderTrend(r.trend);
    });
}
function renderStatKpi(counts, period){
    var total = 0; Object.keys(counts).forEach(function(k){ total += counts[k]; });
    var html = '<div class="kpi-card"><div class="k-lab">期間</div><div class="k-val" style="font-size:14px;">' + esc(period.label) + '</div></div>';
    html += '<div class="kpi-card"><div class="k-lab">追蹤筆數</div><div class="k-val">' + total + '</div></div>';
    CARD_ORDER.forEach(function(k){
        html += '<div class="kpi-card"><div class="k-lab">' + esc(statusLabel(k)) + '</div><div class="k-val">' + (counts[k]||0) + '</div></div>';
    });
    document.getElementById('statKpi').innerHTML = html;
}
function renderInsights(list){
    if (!list || !list.length) { document.getElementById('statIns').innerHTML = '<div class="hint">本期沒有特別需要注意的事項</div>'; return; }
    var html = '';
    list.forEach(function(i){
        var icon = {bad:'fa-exclamation-circle',warn:'fa-exclamation-triangle',good:'fa-check-circle',info:'fa-info-circle'}[i.level]||'fa-info-circle';
        html += '<div class="ins ins-' + i.level + '"><div class="ic"><i class="fa ' + icon + '"></i></div>' +
            '<div class="bd"><div class="tt">' + esc(i.title) + '</div><div class="dt">' + esc(i.detail) + '</div></div></div>';
    });
    document.getElementById('statIns').innerHTML = html;
}
function renderGroupTbl(groups){
    var html = '';
    groups.forEach(function(g){
        html += '<tr><td>' + esc(g.label) + '</td><td class="n">' + g.count + '</td>' +
            '<td class="n">' + (g.avg==null?'—':g.avg) + '</td><td class="n">' + (g.min==null?'—':g.min) + '</td><td class="n">' + (g.max==null?'—':g.max) + '</td></tr>';
    });
    document.getElementById('statGroupTbl').querySelector('tbody').innerHTML = html || '<tr><td colspan="5" class="c">尚無資料</td></tr>';
}
var TREND_CHART = null;
function renderTrend(trend){
    if (!trend || !trend.length) return;
    var labels = trend.map(function(t){ return t.label; });
    var gLabels = (trend[0].groups||[]).map(function(g){ return g.label; });
    var series = gLabels.map(function(lab, gi){
        return { name: lab, data: trend.map(function(t){ return (t.groups[gi] && t.groups[gi].avg!=null) ? t.groups[gi].avg : null; }) };
    });
    if (TREND_CHART) TREND_CHART.destroy();
    TREND_CHART = Highcharts.chart('chTrend', {
        chart: { type: 'line', backgroundColor: '#fff', style: { fontFamily: '"Microsoft JhengHei",sans-serif' } },
        title: { text: null }, credits: { enabled: false },
        xAxis: { categories: labels }, yAxis: { title: { text: '平均工作天數' } },
        series: series
    });
}

/* ── 設定跳窗（一般設定＋角色矩陣＋工作天數分組＋負責人候選名單）────── */
var ROLE_CODES = [['art_pm','生管'],['art_sales','業務'],['art_acc','會計']];
var DEPT_LIST_CACHE = null, DEPT_PEOPLE_CACHE = [];
function openSettingMask(){
    document.getElementById('optAllowSkipAr').checked = !!ALLOW_SKIP.ar;
    document.getElementById('optAllowSkipAp').checked = !!ALLOW_SKIP.ap;
    document.getElementById('optShowAmount').checked = !!SHOW_AMOUNT;
    document.getElementById('optDefaultPerPage').value = DEFAULT_PER_PAGE;
    document.getElementById('optEarlyDays').value = EARLY_DAYS;
    document.getElementById('matrixWrap').innerHTML = '';
    renderMatrix();
    renderGroups();
    renderPool();
    if (!DEPT_LIST_CACHE) loadDeptList();
    document.getElementById('setErr').textContent = '';
    openMask('setMask');
}
function renderMatrix(){
    ['ar','ap'].forEach(function(side){
        var title = side==='ar' ? '應收' : '應付';
        var rows = Object.keys(STATUSES).map(function(st){
            var allowed = (MATRIX[side] && MATRIX[side][st]) || [];
            var cells = ROLE_CODES.map(function(rc){
                var checked = allowed.indexOf(rc[0])>=0 ? 'checked' : '';
                return '<td><label><input type="checkbox" data-side="'+side+'" data-status="'+st+'" data-role="'+rc[0]+'" '+checked+'> '+rc[1]+'</label></td>';
            }).join('');
            return '<tr><th>' + esc(STATUSES[st]) + '</th>' + cells + '</tr>';
        }).join('');
        // 應收：延到下月對帳、折讓明細已確認 的權限列
        if (side === 'ar') [['defer','按鈕：延到下月對帳'],['allow_confirm','按鈕：折讓已確認']].forEach(function(x){
            var al = (MATRIX.ar && MATRIX.ar[x[0]]) || [];
            rows += '<tr><th>' + esc(x[1]) + '</th>' + ROLE_CODES.map(function(rc){
                return '<td><label><input type="checkbox" data-side="ar" data-status="' + x[0] + '" data-role="'+rc[0]+'" '+(al.indexOf(rc[0])>=0?'checked':'')+'> '+rc[1]+'</label></td>';
            }).join('') + '</tr>';
        });
        // 「略過」按鈕的權限列（勾選的角色可以按「略過／取消略過」）
        var skipAllowed = (MATRIX[side] && MATRIX[side]['skip']) || [];
        rows += '<tr><th>略過（此月不須對帳）</th>' + ROLE_CODES.map(function(rc){
            return '<td><label><input type="checkbox" data-side="'+side+'" data-status="skip" data-role="'+rc[0]+'" '+(skipAllowed.indexOf(rc[0])>=0?'checked':'')+'> '+rc[1]+'</label></td>';
        }).join('') + '</tr>';
        // 應收三個標記按鈕（給客戶對帳單／客戶提供對帳單／已收款）的權限列
        if (side === 'ar') Object.keys(FLAG_DEFS).forEach(function(fk){
            var al = (MATRIX.ar && MATRIX.ar['flag_'+fk]) || [];
            rows += '<tr><th>按鈕：' + esc(FLAG_DEFS[fk]) + '</th>' + ROLE_CODES.map(function(rc){
                return '<td><label><input type="checkbox" data-side="ar" data-status="flag_'+fk+'" data-role="'+rc[0]+'" '+(al.indexOf(rc[0])>=0?'checked':'')+'> '+rc[1]+'</label></td>';
            }).join('') + '</tr>';
        });
        var html = '<h5 style="margin:10px 0 4px;">' + title + '</h5><table class="art-t matrix-tbl"><thead><tr><th>狀態</th>' +
            ROLE_CODES.map(function(rc){ return '<th>'+rc[1]+'</th>'; }).join('') + '</tr></thead><tbody>' + rows + '</tbody></table>';
        document.getElementById('matrixWrap').insertAdjacentHTML('beforeend', html);
    });
}
function renderGroups(){
    var anchorOpts = Object.keys(ANCHORS).map(function(k){ return '<option value="'+k+'">'+esc(ANCHORS[k])+'</option>'; }).join('');
    var html = '';
    GROUPS.forEach(function(g, i){
        html += '<tr data-i="'+i+'"><td><input class="rm-in" data-k="label" value="'+esc(g.label)+'"></td>' +
            '<td><select class="rm-in" data-k="from">'+anchorOpts+'</select></td>' +
            '<td><select class="rm-in" data-k="to">'+anchorOpts+'</select></td>' +
            '<td><button class="icon-btn" onclick="groupDel('+i+')"><i class="fa fa-trash"></i></button></td></tr>';
    });
    document.getElementById('groupTbody').innerHTML = html;
    document.querySelectorAll('#groupTbody tr').forEach(function(tr){
        var i = parseInt(tr.dataset.i);
        tr.querySelector('select[data-k="from"]').value = GROUPS[i].from;
        tr.querySelector('select[data-k="to"]').value = GROUPS[i].to;
    });
}
function collectGroups(){
    var out = [];
    document.querySelectorAll('#groupTbody tr').forEach(function(tr){
        out.push({ label: tr.querySelector('[data-k="label"]').value.trim(), from: tr.querySelector('[data-k="from"]').value, to: tr.querySelector('[data-k="to"]').value });
    });
    return out;
}
function groupAdd(){ GROUPS = collectGroups(); GROUPS.push({label:'', from:'cutoff_date', to:'acc_done'}); renderGroups(); }
function groupDel(i){ GROUPS = collectGroups(); if (typeof i!=='number') i = GROUPS.length-1; GROUPS.splice(i,1); renderGroups(); }
function collectMatrixRows(){
    var map = {};
    document.querySelectorAll('#matrixWrap input[type=checkbox]').forEach(function(cb){
        var key = cb.dataset.side + '|' + cb.dataset.status;
        map[key] = map[key] || { side: cb.dataset.side, status: cb.dataset.status, roles: [] };
        if (cb.checked) map[key].roles.push(cb.dataset.role);
    });
    return Object.values(map);
}

/* 負責人候選名單 */
function loadDeptList(){
    apiGet('dept_list', {}).done(function(r){
        if (!r || !r.ok) return;
        DEPT_LIST_CACHE = r.rows;
        document.getElementById('poolDept').innerHTML = '<option value="">— 選部門 —</option>' +
            r.rows.map(function(d){ return '<option value="'+d.id+'">'+esc(d.name)+'</option>'; }).join('');
    });
}
function loadDeptPeople(){
    var deptId = document.getElementById('poolDept').value;
    var wrap = document.getElementById('poolPplWrap');
    if (!deptId) { wrap.innerHTML = '<span class="hint">請先選部門</span>'; DEPT_PEOPLE_CACHE = []; return; }
    apiGet('dept_people', {dept_id:deptId}).done(function(r){
        if (!r || !r.ok) return;
        DEPT_PEOPLE_CACHE = r.rows;
        var poolIds = OWNER_POOL.map(function(p){ return p.user_id; });
        if (!r.rows.length) { wrap.innerHTML = '<span class="hint">這個部門沒有在職人員</span>'; return; }
        wrap.innerHTML = r.rows.map(function(p){
            var already = poolIds.indexOf(p.id) >= 0;
            return '<label' + (already?' style="color:#aaa;"':'') + '><input type="checkbox" value="'+p.id+'" data-name="'+esc(p.user_cname||p.name)+'" ' + (already?'disabled checked':'') + '> ' + esc(p.user_cname||p.name) + (already?'（已在名單）':'') + '</label>';
        }).join('');
    });
}
function addCheckedToPool(){
    var deptSel = document.getElementById('poolDept');
    var deptName = deptSel.options[deptSel.selectedIndex] ? deptSel.options[deptSel.selectedIndex].textContent : '';
    var deptId = deptSel.value;
    var checked = Array.from(document.querySelectorAll('#poolPplWrap input[type=checkbox]:checked:not(:disabled)'));
    if (!checked.length) { showToast('請先勾選要加入的人員','error'); return; }
    var calls = checked.map(function(cb){
        return api({action:'owner_pool_add', user_id:cb.value, user_name:cb.dataset.name, dept_id:deptId, dept_name:deptName});
    });
    $.when.apply($, calls).always(function(){
        loadOwnerPool();
        setTimeout(function(){ renderPool(); loadDeptPeople(); }, 300);
    });
}
function renderPool(){
    apiGet('owner_pool_list', {}).done(function(r){
        if (!r || !r.ok) return;
        OWNER_POOL = r.rows;
        document.getElementById('poolTbody').innerHTML = r.rows.length ? r.rows.map(function(p){
            return '<tr><td>' + esc(p.dept_name||'') + '</td><td>' + esc(p.user_name) + '</td>' +
                '<td><button class="icon-btn" onclick="removeFromPool(' + p.id + ')"><i class="fa fa-trash"></i></button></td></tr>';
        }).join('') : '<tr><td colspan="3" class="c">尚未設定候選名單</td></tr>';
        var sel = document.getElementById('fOwner');
        var keep = sel.value;
        sel.innerHTML = '<option value="">— 全部負責人 —</option><option value="0">（未指派）</option>' +
            OWNER_POOL.map(function(p){ return '<option value="'+p.user_id+'">'+esc(p.dept_name||'')+' '+esc(p.user_name)+'</option>'; }).join('');
        sel.value = keep;
    });
}
function removeFromPool(id){
    if (!confirm('確定從候選名單移除？')) return;
    api({action:'owner_pool_remove', id:id}).done(function(r){ if (r && r.ok) { renderPool(); loadDeptPeople(); } });
}

function saveSetting(){
    var groups = collectGroups().filter(function(g){ return g.label; });
    if (!groups.length) { document.getElementById('setErr').textContent = '至少要有一組工作天數統計分組'; return; }
    var rows = collectMatrixRows();
    var skipAr = document.getElementById('optAllowSkipAr').checked ? '1' : '0';
    var skipAp = document.getElementById('optAllowSkipAp').checked ? '1' : '0';
    var showAmountV = document.getElementById('optShowAmount').checked ? '1' : '0';
    var perPage = parseInt(document.getElementById('optDefaultPerPage').value, 10) || 6;
    var earlyDays = parseInt(document.getElementById('optEarlyDays').value, 10);
    if (isNaN(earlyDays) || earlyDays < 0 || earlyDays > 30) { showToast('提前對帳工作天數需在 0～30 之間','error'); return; }
    $.when(
        api({action:'role_matrix_save', rows: JSON.stringify(rows)}),
        api({action:'workday_groups_save', groups: JSON.stringify(groups)}),
        api({action:'allow_skip_save', ar: skipAr, ap: skipAp}),
        api({action:'show_amount_save', v: showAmountV}),
        api({action:'default_per_page_save', v: perPage}),
        api({action:'early_days_save', v: earlyDays})
    ).done(function(r1, r2, r3, r4, r5, r6){
        if (r6[0] && r6[0].ok) EARLY_DAYS = r6[0].early_days;
        if (r1[0] && r1[0].ok) MATRIX = r1[0].matrix;
        if (r2[0] && r2[0].ok) GROUPS = r2[0].groups;
        if (r3[0] && r3[0].ok) ALLOW_SKIP = r3[0].allow_skip;
        if (r4[0] && r4[0].ok) SHOW_AMOUNT = r4[0].show_amount;
        if (r5[0] && r5[0].ok) { DEFAULT_PER_PAGE = r5[0].default_per_page; rebuildPerPageOptions(); }
        showToast('已儲存','success');
        closeMask('setMask');
        loadList(true); if (document.getElementById('paneStat').classList.contains('on')) loadStat();
    });
}

/* ── 初始化 ───────────────────────────────────────────────── */
$(function(){
    $('#sidebar-menu').css('visibility','visible');
    document.getElementById('fBm').value = defaultBm();
    var zc = document.getElementById('fZero');
    if (PERMS.canAdmin || PERMS.isPm || PERMS.isSales || PERMS.isAcc) { try { zc.checked = (localStorage.getItem('act_ap_zero') === '1'); } catch(e) {} }
    else { zc.disabled = true; zc.parentNode.title = '唯讀權限不能變更此選項'; }
    $('#btnPageHelp').on('click', function(){ openMask('helpUseMask'); });
    // 客戶名稱旁「有折讓」→ 跳窗列出綁定的折讓單與出貨／退貨單
    $('#listTbl tbody').on('click', '.allow-badge', function(e){
        e.stopPropagation();
        var cid = $(this).attr('data-cid'), nm = $(this).attr('data-name'), bm = document.getElementById('fBm').value || defaultBm();
        document.getElementById('allowTitle').textContent = nm + ' — ' + bm + ' 折讓單';
        document.getElementById('allowSub').textContent = '載入中…';
        document.getElementById('allowBody').innerHTML = '';
        openMask('allowMask');
        apiGet('allow_info', {party:cid, bm:bm}).done(function(r){
            var as = (r && r.allowances) || [], dotd = function(x){ return String(x||'').replace(/-/g,'.'); }, h = '', cnt = 0;
            as.forEach(function(a){
                h += '<div class="allow-head" style="font-weight:bold;">' + (a.carried ? '<span class="allow-carry">前期折讓（帳款月份 ' + esc(a.billing_month) + '）</span> ' : '') + '折讓日期 ' + esc(dotd(a.allow_date)) + '　證明單號碼：' + esc(a.allow_no||'（尚未填）') + '　開立：' + esc(a.created_by_name||'') + '　含稅 ' + fmtMoney(a.total_amount) + (a.note ? '　備註：' + esc(a.note) : '') + '</div>'
                   + '<table class="art-t"><thead><tr><th>類別</th><th>單號</th><th>日期</th><th>料號</th><th>規格</th><th>數量</th><th>單價</th><th>金額</th></tr></thead><tbody>';
                (a.items||[]).forEach(function(i){ cnt++;
                    h += '<tr class="allow-row"><td>' + (i.src_type==='IR'?'退貨單':'出貨單') + '</td><td>' + esc(i.src_no) + '</td><td>' + esc(dotd(i.src_date)) + '</td><td>' + esc(i.part_no) + '</td><td>' + esc(i.spec) + '</td><td class="n">' + Number(i.qty) + '</td><td class="n">' + fmtMoney(i.unit_price) + '</td><td class="n">' + fmtMoney(i.amount) + '</td></tr>';
                });
                h += '</tbody></table>';
            });
            document.getElementById('allowBody').innerHTML = h || '<p class="c">沒有折讓資料</p>';
            document.getElementById('allowSub').textContent = '共 ' + as.length + ' 張折讓單、' + cnt + ' 筆綁定單據（折讓視為此帳款月份待對帳項目）';
        }).fail(function(){ document.getElementById('allowSub').textContent = '載入失敗'; });
    });
    // 明細跳窗：本結帳月份＋前月份仍未對帳的明細（分月顯示，資料同對帳作業 reconcile.php）
    function detailSection(isAr, d, allows){
        d = d || {}; allows = allows || [];
        var items = d.items || [], h = '', cnt = 0, allowTotal = 0;
        var n = function(v){ return '<td class="n">' + fmtMoney(v) + '</td>'; }, dotd = function(x){ return String(x||'').replace(/-/g,'.'); };
        var canCf = canMx('allow_confirm'), blank = isAr ? '<td></td>' : '';   // 應收明細最左多一欄「折讓確認」
        // 折讓視為該帳款月份待對帳的項目：置頂、暖色底，並註明誰於何時開立；按「已確認」後該列變暖淺綠，確認月份之後不再顯示。
        // 金額（一律以「對帳月份」計，不是按下去的日期）：出貨折讓＝在按下已確認的那個月扣掉折讓金額（含稅）；
        // 退貨折讓＝該月對帳明細裡對應那筆退貨整列刪去線、淺紅底、不算金額（已用折讓扣過款，避免重複扣）。
        var shipKeys = {};
        if (isAr) items.forEach(function(it){ if (it.kind==='ship') shipKeys[it.no + '|' + Number(it.unit_price)] = true; });
        var retVoid = {}, rate = Number(d.tax_rate) || 0;
        allows.forEach(function(a){ (a.items||[]).forEach(function(i){ if (i.src_type==='IR' && Number(i.ret_here)) retVoid[i.src_id] = true; }); });
        allows.forEach(function(a){
            (a.items||[]).forEach(function(i){ cnt++;
                var isRet = (i.src_type==='IR');
                var allowDup = !isRet && !!shipKeys[i.src_no + '|' + Number(i.unit_price)];   // 這個月明細裡就有同一張出貨單（同單價）：折讓金額劃除、不重複扣
                if (!isRet && !allowDup && Number(i.confirmed)) allowTotal -= (Number(i.amount)||0) + (Number(i.tax_amount)||0);
                var cfLater = !!i.confirm_bm && !Number(i.confirmed);   // 不是本月確認的：之後的月份確認（confirm_rel=later），或退貨折讓在上月已確認（prev）
                var who = i.confirm_by ? esc(i.confirm_by) + ' ' + esc(String(i.confirm_at||'').replace(/-/g,'.')) : '';
                var cfBtn = Number(i.confirmed)
                    ? '<button class="allow-cf on" ' + (canCf?'':'disabled ') + 'title="再點一下取消確認" data-item="' + i.item_id + '" data-on="0">✓ 已確認</button><div class="cf-who">' + who + '</div>'
                    : (cfLater ? '<span class="hint" style="color:#5E7A2C;font-weight:bold;">✓ ' + esc(String(i.confirm_bm).slice(5).replace(/^0/,'')) + '月已確認</span><div class="cf-who">' + who + '</div>'
                               : '<button class="allow-cf" ' + (canCf?'':'disabled title="沒有確認權限（請洽本頁管理員在角色權限矩陣勾選）" ') + 'data-item="' + i.item_id + '" data-on="1">已確認</button>');
                var tag = isRet
                    ? (Number(i.ret_here) ? '<span class="allow-carry" title="這筆退貨已用折讓單扣過款；需按「已確認」，已送會計前必須確認">退貨折讓（已扣款）</span><br>' : '<span class="allow-carry" title="退貨在 ' + esc(i.ir_bm||'') + ' 月；折讓單的帳款月份是 ' + esc(a.billing_month) + '。沒確認會每月提醒（也不能已送會計），確認後下一個月仍會顯示一次">前期退貨折讓（退貨 ' + esc(i.ir_bm||'') + '）</span><br>')
                    : (a.carried ? '<span class="allow-carry" title="折讓單的帳款月份是 ' + esc(a.billing_month) + '；每月提醒到按「已確認」為止，金額算在確認的那個對帳月份">前期折讓 ' + esc(a.billing_month) + '</span><br>' : '');
                h += '<tr class="allow-row' + (Number(i.confirmed)?' allow-ok':'') + (allowDup?' allow-dup':'') + '"' + (allowDup?' title="這張出貨單本月照常收款，折讓金額劃除、不重複扣"':'') + '><td class="c">' + cfBtn + '</td><td>' + tag + '折讓（' + (isRet?'退貨':'出貨') + '）</td><td>' + esc(i.src_no) + '</td><td>' + esc(dotd(i.src_date)) + '</td><td>' + esc(i.part_no||'') + '</td><td>' + esc(i.spec) + '</td><td class="n">-' + Number(i.qty) + '</td>' + (allowDup ? '<td class="n up-void">' + fmtMoney(i.unit_price) + '</td>' : n(i.unit_price)) + (allowDup ? '<td class="n amt-void">' + fmtMoney(-Number(i.amount)) + '</td>' : n(-Number(i.amount)))
                   + '<td style="white-space:normal;">' + esc(a.created_by_name||'') + ' 於 ' + esc(dotd(a.allow_date)) + ' 開立折讓<br>' + esc(a.allow_no||'（證明單號碼尚未填）') + '</td></tr>';
            });
        });
        // 出貨折讓（IS）對應到的出貨單：同單號、同單價者標暖淺色底並劃除單價（折讓已扣過，避免重複計算）
        var shipAllow = {};
        allows.forEach(function(a){ (a.items||[]).forEach(function(i){ if (i.src_type==='IS') shipAllow[i.src_no + '|' + Number(i.unit_price)] = true; }); });
        items.forEach(function(it){ cnt++;
            var voided = isAr && it.kind==='return' && retVoid[it.src_id];
            var shipHit = isAr && it.kind==='ship' && shipAllow[it.no + '|' + Number(it.unit_price)];
            if (voided) allowTotal += Math.round(-(Number(it.amount)||0) * (1 + rate));   // 排除這筆退貨的含稅扣款
            if (isAr) h += '<tr' + (voided?' class="ret-void" title="這筆退貨已開折讓單扣款，不需做帳"':(shipHit?' class="ship-allow" title="這筆出貨已開折讓單（見上方折讓列，折讓金額已劃除不重複扣）"':'')) + '>' + blank + '<td>' + esc(it.sale_type || (it.kind==='return'?'退貨':'出貨')) + '</td><td>' + esc(it.no) + '</td><td>' + esc(it.date) + '</td><td>' + esc(it.part_no||'') + '</td><td>' + esc(it.spec) + '</td><td class="n">' + (it.qty||0) + '</td>' + n(it.unit_price) + n(it.amount) + '<td>' + esc(it.note) + (voided ? '<br><b>已開折讓，不需做帳</b>' : '') + '</td></tr>';
            else h += '<tr><td>' + esc(it.doc_no) + '</td><td>' + esc(it.d) + '</td><td>' + esc(it.process_name) + '</td><td>' + esc(it.bom) + '</td><td class="n">' + (it.transfer_qty||0) + '</td>' + n(it.unit_price) + n(it.process_amount) + n(it.tax_amount) + '<td>' + esc(it.note) + '</td></tr>';
        });
        var tot = isAr ? d.total_amt : d.total_amount;
        if (tot != null) tot = Number(tot) + (isAr ? allowTotal : 0);
        return {h:h, cnt:cnt, tot:tot, allowCnt:(function(){ var c=0; allows.forEach(function(a){ c += (a.items||[]).length; }); return c; })()};
    }
    var LAST_DTL_TR = null;
    // 折讓明細「已確認」：按下當下先送後端（權限與狀態後端再驗），成功後重載明細與清單（badge 數字、前期折讓提示跟著更新）
    $('#dtlTbl').on('click', '.allow-cf', function(e){
        e.stopPropagation();
        var $b = $(this), on = $b.attr('data-on') === '1', bm = document.getElementById('fBm').value || defaultBm();
        if (!on && !confirm('確定取消這筆折讓的「已確認」？（取消後之後的月份會再顯示）')) return;
        $b.prop('disabled', true);
        api({action:'allow_confirm', item_id:$b.attr('data-item'), bm:bm, on:on?1:0}).done(function(r){
            if (r && r.ok) { showToast(r.message||'已更新','success'); if (LAST_DTL_TR) openDetailFor(LAST_DTL_TR); loadList(true); }
            else $b.prop('disabled', false);
        }).fail(function(){ $b.prop('disabled', false); if (LAST_DTL_TR) openDetailFor(LAST_DTL_TR); });
    });
    function openDetailFor($tr){
        LAST_DTL_TR = $tr;
        var isAr = (SIDE==='ar'), bm = document.getElementById('fBm').value || defaultBm();
        var key = isAr ? $tr.attr('data-name') : $tr.attr('data-party');
        var nm = $tr.attr('data-name'), pkey = $tr.attr('data-key') || '';
        if (!key) { showToast('此對象未建立主檔編號，無法查詢明細'); return; }
        document.getElementById('dtlTitle').textContent = nm + ' — ' + bm + ' ' + (isAr?'應收':'應付') + '明細';
        document.getElementById('dtlSub').textContent = '載入中…';
        document.getElementById('dtlTbl').querySelector('thead').innerHTML = '';
        document.getElementById('dtlTbl').querySelector('tbody').innerHTML = '';
        openMask('dtlMask');
        apiGet('detail', {side:SIDE, bm:bm, party:key, pkey:pkey}).done(function(r){
            var cols = isAr ? ['折讓確認','類別','單號','日期','料號','規格','數量','單價','金額','備註'] : ['單號','日期','製程','BOM','數量','單價','金額','稅額','備註'];
            document.getElementById('dtlTbl').querySelector('thead').innerHTML = '<tr>' + cols.map(function(c){ return '<th>'+c+'</th>'; }).join('') + '</tr>';
            var prior = (r && r.prior) || [], money = function(v){ return v != null ? fmtMoney(v) : '—'; };
            var cur = detailSection(isAr, r && r.detail, isAr ? r.allowances : []);
            var h = '', total = (cur.tot != null ? cur.tot : 0), cnt = cur.cnt;
            if (prior.length) h += '<tr class="mon-head"><td colspan="' + cols.length + '">' + bm + '　本月　共 ' + cur.cnt + ' 筆　小計(含稅) ' + money(cur.tot) + '</td></tr>';
            h += cur.h || (prior.length ? '<tr><td colspan="' + cols.length + '" class="c">本月沒有明細</td></tr>' : '');
            prior.forEach(function(p){
                var sec = detailSection(isAr, p.detail, isAr ? p.allowances : []);
                total += (sec.tot != null ? sec.tot : 0); cnt += sec.cnt;
                h += '<tr class="mon-head prior"><td colspan="' + cols.length + '">' + p.bm + '　⚠ 前月份未對帳　共 ' + sec.cnt + ' 筆　小計(含稅) ' + money(sec.tot) + '</td></tr>';
                h += sec.h || '<tr><td colspan="' + cols.length + '" class="c">這個月沒有明細</td></tr>';
            });
            document.getElementById('dtlTbl').querySelector('tbody').innerHTML = h || '<tr><td colspan="' + cols.length + '" class="c">沒有明細</td></tr>';
            document.getElementById('dtlSub').textContent = '共 ' + cnt + ' 筆' + (cur.allowCnt ? '（本月含折讓 ' + cur.allowCnt + ' 筆，暖色底）' : '')
                + (prior.length ? '，另含 ' + prior.length + ' 個前月份未對帳（分月顯示）' : '') + '，合計(含稅' + (cur.allowCnt ? '，已扣折讓' : '') + ') ' + fmtMoney(total) + '（資料與對帳作業相同；雙擊列表任一列開啟）';
        }).fail(function(){ document.getElementById('dtlSub').textContent = '載入失敗'; });
    }
    $('#listTbl tbody').on('dblclick', 'tr.dtl-row', function(e){
        if ($(e.target).closest('button,select,input,a,.icon-btn').length) return;
        openDetailFor($(this));
    });
    $('#listTbl tbody').on('click', '.prior-btn', function(e){ e.stopPropagation(); openDetailFor($(this).closest('tr')); });
    apiGet('bootstrap', {}).done(function(r){
        if (!r || !r.ok) return;
        STATUSES = r.statuses; ANCHORS = r.anchors; MATRIX = r.matrix; GROUPS = r.groups;
        ALLOW_SKIP = r.allow_skip || {ar:true, ap:true}; SHOW_AMOUNT = !!r.show_amount;
        DEFAULT_PER_PAGE = r.default_per_page || 6;
        EARLY_DAYS = (r.early_days === undefined) ? 5 : r.early_days;
        CARD_ORDER = ['not_due', 'early_recon', 'need_recon'].concat(Object.keys(STATUSES)).concat(['skipped']);
        LIST_CARD_ORDER = ['all'].concat(CARD_ORDER);
        rebuildPerPageOptions();
        fillGranYear(r.years);
        loadOwnerPool();
        setSide('ar');
    });
});
</script>
</body>
</html>
