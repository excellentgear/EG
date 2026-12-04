<?php
/**
 * views/Sales/Shipping_Quick.php — 快速出貨（新版，取代 Quick_Shipping.php）
 *
 * 設計主軸：快、精準、簡潔。
 *  - 單頁無 Tab：一個搜尋框通吃（訂單號／料號／客戶／品名／製令號）
 *  - 一列一訂單，製令為附屬資訊（同訂單多張製令不再炸成多列）
 *  - 鍵盤流：搜尋 Enter → ↑↓ 選列 → 空白鍵勾選 → 打數量 → Ctrl+Enter 出貨
 *  - 製令完工量走 shipping_lib.php sq_bom_avail_map()（舊版跨製程 SUM 會灌水，勿沿用）
 *  - 出貨單＝一張單多個料號明細（同客戶同日共用 IS_number，比照 ERP 現行結構）
 * 資料一律走 src/store/Shipping_API.php；權限 shipping_lib.php（roles module='shipping'）
 */
session_start();
if (!isset($_SESSION['userName'])) {
    $_SESSION['lastpage'] = "../../views/Sales/Shipping_Quick.php";
    header("Location:../../index.php");
    exit;
}
include_once '../../src/common/_config.php';
include_once '../../src/common/DBConnection.php';
include_once '../../src/common/shipping_lib.php';

$db      = (new DBConnection())->getPDO();
$sqUser  = sq_current_user($db);
$perms   = sq_perms($db, $sqUser);
$roleLbl = $perms['isAdmin'] ? '全站管理員'
         : ($perms['canAdmin'] ? '本頁管理員（出貨管理員）'
         : ($perms['canEdit'] ? '出貨登錄'
         : ($perms['canView'] ? '出貨檢閱' : '無權限')));
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>快速出貨</title>
<link href="../../resource/css/bootstrap.css" rel="stylesheet">
<link href="../../resource/css/font-awesome.css" rel="stylesheet">
<link href="../../resource/css/nprogress.css" rel="stylesheet">
<link href="../../resource/css/custom.css" rel="stylesheet">
<style>
/* ── 暖色系調色盤（配色規範：一律暖色，深底白字／淺底深棕字）── */
:root{
  --sq-line:#E8D5B5; --sq-line2:#D8BE93; --sq-bg:#FDF8EF; --sq-bg2:#FFF7E8;
  --sq-ink:#5b3a1e; --sq-ink2:#8a6d45; --sq-brand:#8A5A2B;
  --sq-acc:#F0A24B; --sq-acc-d:#d98a33;
  --sq-normal:#F7E0BD; --sq-urgent:#F0A24B; --sq-super:#DD5138;
}
#sidebar-menu{visibility:hidden;}
.right_col .page-title{margin:8px 0 4px;overflow:hidden;}

.sq-bar{display:flex;flex-wrap:wrap;gap:6px;align-items:center;clear:both;
  border:1.5px solid var(--sq-line);border-radius:8px;padding:8px 10px;margin-bottom:8px;background:var(--sq-bg);}
.sq-bar label{margin:0;font-size:13px;color:var(--sq-ink);font-weight:normal;}
.sq-bar input[type=text],.sq-bar input[type=date],.sq-bar select,.sq-bar button{
  height:32px;font-size:13px;line-height:1;padding:0 10px;border:1px solid var(--sq-line2);
  border-radius:4px;background:#fff;color:var(--sq-ink);}
.sq-bar button{cursor:pointer;}
.sq-bar button:hover{background:var(--sq-normal);}
.sq-bar .btn-warm{background:var(--sq-acc);color:#fff;border-color:var(--sq-acc-d);font-weight:bold;}
.sq-bar .btn-warm:hover{background:var(--sq-acc-d);}
#kw{width:340px;font-size:14px;}
#kw:focus{border-color:var(--sq-acc);box-shadow:0 0 0 2px rgba(240,162,75,.25);outline:none;}
.sq-role{margin-left:auto;font-size:13px;color:var(--sq-ink);background:var(--sq-normal);
  border-radius:12px;padding:5px 12px;white-space:nowrap;}
.sq-role .fa-question-circle{cursor:pointer;color:#b5762a;margin-left:5px;}

.sq-stat{display:flex;flex-wrap:wrap;gap:20px;align-items:center;margin-bottom:8px;
  border:1.5px solid var(--sq-line);border-radius:8px;padding:8px 14px;background:var(--sq-bg2);}
.sq-stat .n{font-size:20px;font-weight:bold;color:var(--sq-brand);}
.sq-stat .l{font-size:12px;color:var(--sq-ink2);}
.sq-stat .sel{margin-left:auto;font-size:13px;color:var(--sq-ink);}
.sq-stat .sel b{color:var(--sq-super);font-size:17px;}

.sq-pager{display:flex;justify-content:flex-end;align-items:center;gap:6px;margin-bottom:4px;font-size:13px;color:var(--sq-ink);}
.sq-pager button{height:26px;min-width:28px;padding:0 8px;border:1px solid var(--sq-line2);
  background:#fff;border-radius:4px;cursor:pointer;color:var(--sq-ink);}
.sq-pager button:hover:not(:disabled){background:var(--sq-normal);}
.sq-pager button.on{background:var(--sq-acc);color:#fff;border-color:var(--sq-acc-d);font-weight:bold;}
.sq-pager button:disabled{opacity:.4;cursor:default;}
.sq-pager select{height:26px;border:1px solid var(--sq-line2);border-radius:4px;font-size:12px;}

.sq-wrap{overflow-x:auto;border:1px solid var(--sq-line);border-radius:6px;background:#fff;}
table.sq-t{width:100%;border-collapse:collapse;font-size:13px;}
table.sq-t th,table.sq-t td{border:1px solid #EADFC8;padding:4px 7px;white-space:nowrap;text-align:center;}
table.sq-t thead th{position:sticky;top:0;z-index:2;background:var(--sq-normal);color:var(--sq-ink);font-weight:bold;}
table.sq-t thead th.sortable{cursor:pointer;user-select:none;}
table.sq-t thead th.sortable:hover{background:#F0CFA0;}
table.sq-t thead th.sortable .sa{margin-left:4px;font-style:normal;opacity:.35;font-size:11px;}
table.sq-t thead th.sortable .sa:before{content:'\f0dc';font-family:FontAwesome;}
table.sq-t thead th.sortable.asc  .sa{opacity:1;color:#8A5A2B;}
table.sq-t thead th.sortable.asc  .sa:before{content:'\f0de';}
table.sq-t thead th.sortable.desc .sa{opacity:1;color:#8A5A2B;}
table.sq-t thead th.sortable.desc .sa:before{content:'\f0dd';}
table.sq-t td.l{text-align:left;}
table.sq-t td.r{text-align:right;}
table.sq-t tbody tr:nth-child(even){background:#FFFCF6;}
table.sq-t tbody tr.cur{outline:2px solid var(--sq-acc);outline-offset:-2px;}
table.sq-t tbody tr.on{background:#FCEBD2 !important;}
table.sq-t tbody tr.noready{color:#a08a6a;}

.qty-in{width:74px;height:26px;text-align:right;border:1px solid var(--sq-line2);border-radius:4px;
  font-size:13px;padding:0 5px;color:var(--sq-ink);}
.qty-in::-webkit-outer-spin-button,.qty-in::-webkit-inner-spin-button{-webkit-appearance:none;margin:0;}
.qty-in[type=number]{-moz-appearance:textfield;appearance:textfield;}
.qty-in:focus{border-color:var(--sq-acc);outline:none;background:#FFFBF3;}
.qty-in.over{border-color:var(--sq-super);background:#FDECE7;}

.pill{display:inline-block;padding:1px 7px;border-radius:9px;font-size:11px;line-height:17px;}
.p-normal{background:var(--sq-normal);color:#6b4522;}
.p-urgent{background:var(--sq-urgent);color:#fff;}
.p-super {background:var(--sq-super);color:#fff;}
.p-none  {background:#EFE6D6;color:#8a6d45;}
.p-pause {background:#E4D3BC;color:#6b4522;}
.bom-cell{cursor:pointer;color:var(--sq-brand);text-decoration:underline dotted;}
/* 目前製程：製程名深色當主角、關數與狀態小字淡色。
   ⚠ 一定要自己寫 line-height——Gentelella 全站 `td span{line-height:28px}`，
   不指定的話一個 11px 的小字會佔掉 28px 把整列撐高（已踩過兩次）。 */
.proc-txt {color:#6b4522;line-height:17px;}
.proc-step{color:#a08a6a;font-size:11px;line-height:17px;margin-left:3px;}
.proc-st  {display:inline-block;padding:0 5px;margin-left:4px;border-radius:8px;
           background:#F3E6D2;color:#8a6d45;font-size:10px;line-height:16px;}
.proc-next{display:block;color:#a08a6a;font-size:11px;line-height:15px;}
.proc-brief{color:#8a6d45;font-size:11px;line-height:17px;}
.bom-detail{background:#FFFBF2;font-size:12px;color:var(--sq-ink2);text-align:left !important;}
.bom-detail table{width:auto;margin:2px 0;font-size:12px;}
.bom-detail td{border:1px solid #EFE0C6;padding:2px 8px;}

/* 動作條要從「內容區」的左緣開始，不可從瀏覽器左緣：left:0 會讓最前面的「已選 N 筆」
   整段躲到左側選單底下看不到（2026-09-17 使用者回報「合計旁的字被遮蔽」）。
   側欄寬度沿用 custom.css：nav-md 230px、nav-sm 70px、≤991px 收起來為 0。
   ※ 只移動動作條本身，不動頁面寬度。 */
.sq-dock{position:fixed;left:230px;right:0;bottom:0;z-index:900;background:#8A5A2B;color:#fff;
  padding:9px 18px;display:none;align-items:center;flex-wrap:wrap;gap:8px 18px;
  box-shadow:0 -2px 10px rgba(0,0,0,.22);}
body.nav-sm .sq-dock{left:70px;}
@media (max-width:991px){ .sq-dock,body.nav-sm .sq-dock{left:0;} }
.sq-dock #dkGroups{white-space:nowrap;}
.sq-dock b{font-size:18px;}
.sq-dock .sp{margin-left:auto;display:flex;gap:8px;flex:0 0 auto;}
.sq-dock button{height:34px;padding:0 16px;border-radius:5px;border:1px solid #fff;
  background:transparent;color:#fff;font-size:14px;cursor:pointer;}
.sq-dock button.go{background:var(--sq-acc);border-color:var(--sq-acc-d);font-weight:bold;}
.sq-dock button.go:hover{background:var(--sq-acc-d);}
.sq-dock button:hover{background:rgba(255,255,255,.16);}

/* 遮罩：不用 inset 簡寫也不用 justify-content 置中（內容比視窗寬時左半會被裁掉且捲不到），
   改為明確四邊 + 子元素 margin:auto，z-index 需高過側欄/頂欄 */
.sq-mask{display:none;position:fixed;top:0;left:0;right:0;bottom:0;width:100%;height:100%;
  background:rgba(60,40,20,.45);z-index:9999;overflow:auto;padding:40px 12px;}
.sq-mask.show{display:block;}
.sq-modal{background:#fff;border-radius:8px;width:960px;max-width:100%;margin:0 auto;
  box-shadow:0 6px 30px rgba(0,0,0,.3);}
.sq-modal.narrow{width:640px;}
/* 回填工具欄位多，需要更寬；一律用固定像素不用 vw（vw 是整個瀏覽器視窗、會蓋過側邊選單） */
.sq-modal.wide{width:1180px;}
/* 第二層跳窗（在回填跳窗之上再開候選訂單） */
.sq-mask.lv2{z-index:10001;background:rgba(60,40,20,.35);}
/* 已被其他出貨吃完的訂單：照樣列出供確認，但整列反灰不可選 */
table.sq-t tbody tr.dim{background:#F4EEE3 !important;color:#a2916f;}
table.sq-t tbody tr.dim b{color:#a2916f;}
.mt-manual{background:#8A5A2B;color:#fff;}
.mt-note{font-size:12px;color:#8a6d45;}

/* ── 追溯對照（報價→訂單→製令→出貨→退貨）──────────────────────────
   五個泳道並排，每張卡片用「分段長條」表示自己的數量被分給了誰各多少。
   顏色一律取自固定暖色盤（ai-rules/10），依對方卡片在該泳道的序號取色，
   不用隨機／HSL——同一張單在任何地方都是同一個顏色，滑上去才對得起來。 */
.sq-modal.xwide{width:1360px;}
.tc-lanes{display:flex;gap:8px;align-items:flex-start;}
.tc-lane{flex:1 1 0;min-width:0;background:#FFFCF6;border:1px solid var(--sq-line);border-radius:6px;
  display:flex;flex-direction:column;}
.tc-lane-h{background:var(--sq-normal);color:var(--sq-ink);font-weight:bold;font-size:13px;
  padding:5px 8px;border-radius:5px 5px 0 0;display:flex;align-items:center;gap:6px;}
.tc-lane-h span{margin-left:auto;font-weight:normal;font-size:11.5px;color:#8a6d45;}
.tc-lane-b{padding:6px;overflow-y:auto;overflow-x:hidden;max-height:52vh;min-height:120px;}
.tc-lane.tc-drop{outline:2px dashed var(--sq-acc);outline-offset:-3px;}

.tc-card{background:#fff;border:1px solid #EADFC8;border-left-width:4px;border-radius:5px;
  padding:5px 7px;margin-bottom:6px;font-size:12px;color:var(--sq-ink);cursor:grab;}
.tc-card:last-child{margin-bottom:0;}
.tc-card.tc-dim{opacity:.22;}
.tc-card.tc-hi{box-shadow:0 0 0 2px var(--sq-acc);}
.tc-card.tc-drag{opacity:.45;}
.tc-card.tc-over{background:#FCEBD2;box-shadow:0 0 0 2px var(--sq-acc);}
.tc-card.tc-closed{background:#FAF6EE;}
.tc-c-h{display:flex;align-items:center;gap:4px;}
.tc-c-h b{font-size:12.5px;}
.tc-grip{cursor:grab;color:#c7b192;font-size:12px;letter-spacing:-1px;user-select:none;}
.tc-grip:hover{color:var(--sq-acc);}
.tc-date{margin-left:auto;color:#8a6d45;font-size:11px;}
.tc-c-q{color:#6b4522;margin:1px 0 2px;}
.tc-c-q i{font-style:normal;color:#8a6d45;}
.tc-tag{display:inline-block;padding:0 5px;border-radius:8px;font-size:10.5px;line-height:15px;
  background:#EFE6D6;color:#8a6d45;margin-left:3px;}
.tc-tag.warn{background:var(--sq-super);color:#fff;}

.tc-bar-row{display:flex;align-items:center;gap:4px;margin-top:2px;}
.tc-bl{width:26px;flex:0 0 26px;color:#8a6d45;font-size:10.5px;}
.tc-bar{flex:1 1 auto;height:11px;background:#F1E7D6;border-radius:3px;overflow:hidden;display:flex;}
.tc-seg{height:100%;display:block;cursor:pointer;border-right:1px solid rgba(255,255,255,.65);}
.tc-seg:last-child{border-right:0;}
.tc-seg.tc-seg-free{background:#F1E7D6;cursor:default;}
.tc-seg.tc-seg-over{background:var(--sq-super) !important;}
.tc-bn{flex:0 0 auto;font-size:10.5px;color:#8a6d45;min-width:52px;text-align:right;}
.tc-bn.over{color:var(--sq-super);font-weight:bold;}
.tc-empty{padding:14px;color:#8a6d45;font-size:12.5px;text-align:center;}
.tc-legend{display:flex;flex-wrap:wrap;gap:10px;font-size:12px;color:#5b3a1e;align-items:center;}
.tc-legend i{font-style:normal;display:inline-block;width:11px;height:11px;border-radius:2px;
  vertical-align:-1px;margin-right:3px;}
.sq-modal .m-head{background:var(--sq-normal);color:var(--sq-ink);padding:9px 14px;font-weight:bold;
  border-radius:8px 8px 0 0;display:flex;align-items:center;}
.sq-modal .m-close{margin-left:auto;cursor:pointer;font-size:17px;}
.sq-modal .m-body{padding:14px;max-height:70vh;overflow:auto;}
/* 清單自己當捲動容器：若讓 .m-body 捲動，它有 padding:14px，
   內容會從凍結表頭「上方那 14px 的內距」穿過去（sticky 只黏在 padding box 的邊）＝
   使用者看到的「捲動時列會穿過標題」。容器不留上內距，sticky 才真的貼在最上緣。 */
#rcList{max-height:56vh;overflow:auto;border:1px solid var(--sq-line);border-radius:6px;}
#rcList table.sq-t thead th{z-index:5;box-shadow:0 1px 0 var(--sq-line2);}
.sq-modal .m-body>.dt-scroll{max-height:46vh;overflow:auto;border:1px solid var(--sq-line);border-radius:6px;}
.sq-modal .m-body>.dt-scroll table.sq-t thead th{z-index:5;box-shadow:0 1px 0 var(--sq-line2);}
.note-in{width:100%;height:26px;border:1px solid var(--sq-line2);border-radius:4px;
  font-size:12.5px;padding:0 6px;color:var(--sq-ink);}
.note-in:focus{border-color:var(--sq-acc);outline:none;background:#FFFBF3;}
.dt-del{border:1px solid #E8B8AC !important;color:#DD5138 !important;background:#fff !important;}
.dt-del:hover{background:#FBE3DC !important;}
.page-help-btn{margin-left:auto;height:30px;padding:0 13px;border:1px solid var(--sq-line2);
  border-radius:15px;background:var(--sq-bg2);color:var(--sq-ink);font-size:13px;cursor:pointer;}
.page-help-btn:hover{background:var(--sq-normal);}
.help-doc{font-size:13.5px;color:var(--sq-ink);line-height:1.75;}
.help-doc h4{font-size:15px;color:var(--sq-brand);margin:14px 0 6px;font-weight:bold;}
.help-doc h4:first-child{margin-top:0;}
.help-doc ul{padding-left:20px;margin:0 0 4px;}
.help-doc b{color:#8A5A2B;}
.sq-modal .m-foot{padding:10px 14px;border-top:1px solid var(--sq-line);text-align:right;}
.sq-modal .m-foot button{height:32px;padding:0 14px;border:1px solid var(--sq-line2);border-radius:4px;
  background:#fff;cursor:pointer;color:var(--sq-ink);}
.sq-modal .m-foot button.go{background:var(--sq-acc);color:#fff;border-color:var(--sq-acc-d);font-weight:bold;}

.sq-msg{position:fixed;top:64px;right:18px;z-index:1200;min-width:260px;max-width:430px;
  padding:11px 15px;border-radius:6px;display:none;font-size:14px;box-shadow:0 3px 12px rgba(0,0,0,.2);}
.sq-msg.ok  {background:#F7E0BD;color:#5b3a1e;border-left:5px solid var(--sq-acc);}
.sq-msg.bad {background:#FBE3DC;color:#7a2c17;border-left:5px solid var(--sq-super);}
.sq-noperm{border:1.5px solid var(--sq-line);background:var(--sq-bg);border-radius:8px;padding:26px;color:var(--sq-ink);}
.sq-hint{font-size:11.5px;color:var(--sq-ink2);margin-top:5px;}
kbd{background:#f4e6ce;border:1px solid var(--sq-line2);border-bottom-width:2px;border-radius:3px;
  padding:0 5px;font-size:11px;color:var(--sq-ink);font-family:inherit;}

@media print{
  .sq-bar,.sq-stat,.sq-pager,.sq-dock,.nav_menu,.left_col,footer,.sq-mask{display:none !important;}
  .right_col{margin:0 !important;padding:0 !important;}
  table.sq-t thead th{position:static;}
}
</style>
</head>
<body class="nav-sm">
<div class="container body">
<div class="main_container">
  <?php include '../partPage/sideAndTopBarMenu.html' ?>
  <div class="right_col" role="main">
    <div class="page-title" style="display:flex;align-items:center;flex-wrap:wrap;">
      <h2 style="margin:6px 0;"><i class="fa fa-truck" style="color:#F0A24B;"></i> 快速出貨
        <small style="color:#8a6d45;">一列一訂單，勾選後填出貨量即可開單；同客戶同日自動併為一張出貨單</small></h2>
      <button class="page-help-btn" id="btnPageHelp"><i class="fa fa-question-circle"></i> 使用說明</button>
    </div>
    <div class="clearfix"></div>

<?php if (!$perms['canView']): ?>
    <div class="sq-noperm">
      <h4><i class="fa fa-lock"></i> 無出貨作業檢閱權限</h4>
      <p>請洽管理者於「使用者權限設定」指派「出貨檢閱／出貨登錄／出貨管理員」角色。</p>
    </div>
<?php else: ?>
    <div class="sq-bar">
      <label>出貨日期</label>
      <input type="date" id="shipDate">
      <input type="text" id="kw" placeholder="搜尋：訂單號／料號／客戶／品名／製令號　(按 / 快速跳到這裡)">
      <button id="btnSearch" class="btn-warm"><i class="fa fa-search"></i> 查詢</button>
      <label style="margin-left:6px;">客戶</label>
      <select id="clientSel" style="max-width:170px;"><option value="">全部</option></select>
      <label>交期</label>
      <input type="date" id="dFrom" style="width:140px;"> ~ <input type="date" id="dTo" style="width:140px;">
      <label><input type="checkbox" id="onlyReady" checked> 只顯示可出貨</label>
      <label><input type="checkbox" id="incPaused"> 含暫停單</label>
      <span class="sq-role">目前角色：<b><?= htmlspecialchars($roleLbl) ?></b>
        <i class="fa fa-question-circle" id="btnRoleHelp" title="角色權限說明"></i></span>
    </div>

    <div class="sq-bar" style="background:var(--sq-bg2);">
      <button id="btnCsv"><i class="fa fa-file-text-o"></i> 匯出CSV</button>
      <button id="btnPdf"><i class="fa fa-file-pdf-o"></i> 匯出PDF／列印</button>
      <button id="btnRecent"><i class="fa fa-history"></i> 近期出貨單</button>
      <button id="btnChain"><i class="fa fa-sitemap"></i> 追溯對照</button>
      <?php if ($perms['canMatch']): ?>
      <button id="btnMatch"><i class="fa fa-link"></i> 舊資料訂單回填</button>
      <?php endif; ?>
      <?php if ($perms['canBindBom']): ?>
      <button id="btnObBatch" title="把目前這一頁、還沒有製令的訂單，一次依建議綁上一對一的製令"><i class="fa fa-link"></i> 批次綁製令</button>
      <?php endif; ?>
      <?php if ($perms['canPriceBatch']): ?>
      <button id="btnPriceBatch" title="選定料號與期間，把出貨明細的單價 A 全部改成 B；原本不是 A 的不受影響"><i class="fa fa-pencil-square-o"></i> 批次改單價</button>
      <?php endif; ?>
      <?php if ($perms['canAsdoc']): ?>
      <button id="btnAsPick" title="出貨單列印時，頁尾右下角要印哪一份 AS 文件的編號">
        <i class="fa fa-file-text-o"></i> AS文件編號：<b id="asdocShow">尚未綁定</b></button>
      <?php endif; ?>
      <?php if ($perms['isAdmin']): ?>
      <button id="btnRoleSet" title="設定本頁各功能要給哪些角色（僅全站管理員）"><i class="fa fa-key"></i> 角色設定</button>
      <?php endif; ?>
      <span class="sq-hint" style="margin-left:12px;">
        鍵盤：<kbd>/</kbd> 搜尋　<kbd>↑</kbd><kbd>↓</kbd> 選列　<kbd>空白</kbd> 勾選　<kbd>Ctrl</kbd>+<kbd>Enter</kbd> 出貨
      </span>
      <a href="Shipping_Insight.php" target="_blank" rel="noopener" class="sq-go-insight" title="另開新分頁前往出貨分析" style="margin-left:auto;display:inline-block;padding:4px 12px;border:1px solid #c9a77a;border-radius:4px;background:#fff;color:#7a4b12;font-size:13px;text-decoration:none;"><i class="fa fa-bar-chart"></i> 出貨分析 <i class="fa fa-external-link"></i></a>
    </div>

    <div class="sq-stat">
      <div><span class="n" id="stOrders">—</span> <span class="l">筆訂單</span></div>
      <div><span class="n" id="stRemain">—</span> <span class="l">未出量</span></div>
      <div><span class="n" id="stReady">—</span> <span class="l">目前可出</span></div>
      <div><span class="n" id="stAmount">—</span> <span class="l">可出金額</span></div>
      <div class="sel">已選 <b id="stSelCnt">0</b> 筆 ／ <b id="stSelQty">0</b> 支 ／ <b id="stSelAmt">0</b> 元</div>
    </div>

    <div class="sq-pager">
      <span id="pgInfo" style="margin-right:auto;color:#8a6d45;"></span>
      每頁 <select id="perPage"><option>5</option><option selected>10</option><option>20</option><option>50</option></select> 筆
      <span id="pgBtns"></span>
    </div>

    <div class="sq-wrap">
      <table class="sq-t" id="tbl">
        <thead><tr>
          <th style="width:34px;"><input type="checkbox" id="chkAll" title="全選本頁"></th>
          <th class="sortable" data-sort="order_oo">訂單號<i class="sa"></i></th>
          <th class="sortable" data-sort="client">客戶<i class="sa"></i></th>
          <th class="sortable" data-sort="d_id">料號<i class="sa"></i></th>
          <th style="min-width:230px;">品名規格</th>
          <th>訂購</th><th>已出</th>
          <th class="sortable" data-sort="remain">未出<i class="sa"></i></th>
          <th class="sortable" data-sort="ready">可出<i class="sa"></i></th>
          <th style="background:#F0A24B;color:#fff;">出貨量</th>
          <th>單價</th><th>金額</th>
          <th class="sortable" data-sort="delivery">交期<i class="sa"></i></th>
          <th>製令</th>
        </tr></thead>
        <tbody id="tbody"><tr><td colspan="14" style="padding:22px;color:#8a6d45;">載入中…</td></tr></tbody>
      </table>
    </div>
    <div class="sq-hint">
      「可出」＝該訂單目前有完工製令、且尚未出貨的數量（已扣除製令既有出貨）。「未出」＝訂購量－已出量。
      製令完工量以「最後一道製程已移轉(E)」或 ERP 結案認定，最後一道製程尚未移轉時＝該製程已回廠數量（與 BOM 總覽「待出貨」相同）；點製令欄可展開各張製令的完工／已出／可出明細。
      「可出」為 0 時會標示原因：<b>無製令</b>／<b>無完工</b>（製令還沒做完）／<b>製令已出完</b>（做完了但已被別張出貨單出走）。
      <b>未完工的製令會標出「目前製程」</b>（例：滾齒 9/12 加工中＝共 12 關、目前走到第 9 關的滾齒），
      製令欄下方即可看到，展開製令明細還會列出狀態、廠商、發包／檢驗日與下一關；滑鼠移過去看完整說明。
      <b>品名規格</b>＝料號規格＋齒輪規格 ／ 訂單製程 ／ 料號備註（與報價單列印版同一套組法）。
      <b>訂單號空白或為 NA 的不列入</b>（多為廠內治具製作，非出給客戶的貨）。點表頭可依訂單號／客戶／料號／未出／可出／交期排序。
    </div>
<?php endif; ?>
  </div>
  <?php include '../partPage/footer.html' ?>
</div>
</div>

<!-- 底部動作條 -->
<div class="sq-dock" id="dock">
  <span>已選 <b id="dkCnt">0</b> 筆</span>
  <span>合計 <b id="dkQty">0</b> 支</span>
  <span>金額 <b id="dkAmt">0</b> 元</span>
  <span id="dkGroups" style="font-size:12px;opacity:.85;"></span>
  <span class="sp">
    <button id="btnBindOld" style="display:none;"><i class="fa fa-link"></i> 綁定舊出貨單到製令</button>
    <button id="btnClear">清除選取</button>
    <button class="go" id="btnShip"><i class="fa fa-paper-plane"></i> 確認出貨 (Ctrl+Enter)</button>
  </span>
</div>

<!-- 出貨確認 -->
<div class="sq-mask" id="mkConfirm"><div class="sq-modal">
  <div class="m-head"><i class="fa fa-paper-plane"></i>&nbsp;確認出貨<span class="m-close" data-close="mkConfirm">✕</span></div>
  <div class="m-body" id="cfBody"></div>
  <div class="m-foot">
    <button data-close="mkConfirm">取消</button>
    <button class="go" id="btnShipGo"><i class="fa fa-check"></i> 確認建立出貨單</button>
  </div>
</div></div>

<!-- 近期出貨單 -->
<div class="sq-mask" id="mkRecent"><div class="sq-modal">
  <div class="m-head"><i class="fa fa-history"></i>&nbsp;近期出貨單<span class="m-close" data-close="mkRecent">✕</span></div>
  <div class="m-body">
    <div class="sq-bar" style="margin-bottom:8px;">
      <label>出貨日</label><input type="date" id="rcFrom" style="width:145px;"> ~ <input type="date" id="rcTo" style="width:145px;">
      <input type="text" id="rcKw" placeholder="單號／客戶／料號／製令號" style="width:200px;">
      <button id="btnRcGo" class="btn-warm">查詢</button>
    </div>
    <div id="rcList"></div>
  </div>
</div></div>

<!-- 出貨單明細 -->
<div class="sq-mask" id="mkDetail"><div class="sq-modal wide">
  <div class="m-head"><i class="fa fa-file-text-o"></i>&nbsp;<span id="dtTitle">出貨單明細</span>
    <span class="m-close" data-close="mkDetail">✕</span></div>
  <div class="m-body" id="dtBody"></div>
  <div class="m-foot">
    <?php if ($perms['canDelete']): ?>
    <button class="dt-del" id="btnDelDn" style="float:left;"><i class="fa fa-trash"></i> 刪除整張出貨單</button>
    <?php endif; ?>
    <button data-close="mkDetail">關閉</button>
    <button class="go" id="btnPrintDn"><i class="fa fa-print"></i> 列印出貨單</button>
  </div>
</div></div>

<!-- 使用說明（鐵律7）-->
<div class="sq-mask" id="helpUseMask"><div class="sq-modal">
  <div class="m-head"><i class="fa fa-question-circle"></i>&nbsp;快速出貨－使用說明
    <span class="m-close" data-close="helpUseMask">✕</span></div>
  <div class="m-body help-doc">
    <h4>這頁在做什麼</h4>
    把「還沒出完的訂單」列成一列一筆，勾選後填出貨量就建立出貨單（<b>同一客戶、同一出貨日自動併成一張</b>），
    同時回填訂單編號、依交期 FIFO 扣掉製令的完工量。

    <h4>操作步驟</h4>
    <ul>
      <li>① 設定<b>出貨日期</b>（預設今天）→ 在搜尋框輸入訂單號／料號／客戶／品名／製令號查詢。</li>
      <li>② 勾選要出的列，<b>出貨量預設帶入「可出」數量</b>，可自行改小；超過未出量會標紅提醒。</li>
      <li>③ 按<b>確認出貨</b>檢查分組與製令分配，可在這裡先填每一列的<b>備註</b>，再按「確認建立出貨單」。</li>
      <li>④ 建立成功會<b>自動開啟列印畫面</b>（A5 橫式／約 21.5 公分寬），要重印或補印到「近期出貨單」找得到。</li>
    </ul>

    <h4>重要行為</h4>
    <ul>
      <li><b>「可出」為 0 的原因會標在旁邊</b>：無製令／無完工（還沒做完）／製令已出完（做完但被別張出貨單出走）。</li>
      <li><b>未完工的製令會標出「目前製程」</b>：清單的製令欄下方寫「製程名 第幾關/共幾關」，
          點製令欄展開明細還有「目前製程」欄，含狀態（未發包／加工中／QC待驗／生管待移轉／已移轉）、
          廠商、該關最近的發包或檢驗日期；這一關已移轉時會再寫「下一關：○○」＝貨在等下一關發包。
          <b>判定與「製令追蹤」頁同一套規則</b>：排除不加工的製程，取有發包或 QC 檢驗紀錄中最新的那一關
          （同一天時取走得比較遠的那一關）；一關都還沒開始的寫「尚未開工」。
          已完工的製令不標（它不是卡住的原因）。<b>匯出 CSV 也有這一欄。</b></li>
      <li><b>備註隨時可改</b>：近期出貨單 →「明細」→ 每一列的備註欄直接改，離開欄位即存檔。</li>
      <li><b>刪除出貨單</b>需要「刪除出貨單」角色。刪除會一併清掉製令扣帳與追溯對應，
          <b>數量回到原訂單</b>，原訂單若因此不再是出滿的狀態會<b>自動取消結案</b>。
          已進對帳底稿或已開發票的明細一律擋下不可刪。</li>
      <li><b>訂單號空白或 NA 的不列入</b>（多為廠內治具製作，不是要出給客戶的貨）。</li>
      <li><b>追溯對照的客戶可以打「客戶ID」找</b>（例：打 C2005 會篩出 和大／和大(醫材)），也可以打客戶簡稱；
          <b>要換客戶時記得重新選料號再按「載入」</b>（料號是跟著客戶重撈的）。
          篩選打到查無符合時清單會只剩目前選的那一筆，按<b>「清除」</b>就把客戶、料號、關鍵字、日期與畫面一次還原。</li>
      <li><b>按下列印就會留下列印紀錄</b>（列印時間／列印人／登入電腦），可在「列印與簽核紀錄」查詢；
          在列印對話框按取消也一樣會留紀錄。</li>
    </ul>

    <h4>綁錯了怎麼修改（出貨單 ↔ 訂單）</h4>
    <style>
      .fx-wrap{border:1px solid #D8BE93;border-radius:6px;margin:6px 0 10px;background:#fff;font-size:12.5px;overflow:hidden;}
      .fx-h{padding:5px 10px;background:#FFF1DA;color:#5b3a1e;}
      .fx-h.bad{background:#FDECEA;} .fx-r{display:flex;gap:6px;align-items:center;padding:4px 10px;border-top:1px solid #F0E6D2;}
      .fx-r span{flex:1;} .fx-in{display:inline-block;min-width:44px;padding:1px 6px;border:1px solid #bbb;border-radius:3px;text-align:right;background:#fff;}
      .fx-b{display:inline-block;padding:0 7px;border:1px solid #c9792a;border-radius:3px;background:#FFF1DA;color:#8A5A2B;font-size:11.5px;line-height:19px;}
      .fx-b.del{color:#B8431F;background:#fff;} .fx-b.go{background:#F0A24B;color:#fff;border-color:#F0A24B;}
      .fx-cap{color:#8a6d45;font-size:12px;margin:2px 0 8px;}
      .fx-step{display:inline-block;width:18px;height:18px;border-radius:50%;background:#F0A24B;color:#fff;text-align:center;line-height:18px;font-size:11px;font-weight:bold;margin-right:4px;}
    </style>
    <p><span class="fx-step">1</span>在訂單列的<b>「已出」數字下方</b>按 <span class="fx-b"><i class="fa fa-pencil"></i> 出貨綁定</span>（有「追溯對照綁定」權限者才可修改，其他人只能看）。</p>
    <div class="fx-wrap">
      <div class="fx-h"><b>IS1130217004</b>　2024.02.17　出貨 <b>382</b>　已分配 <b>382</b>　未分配 0</div>
      <div class="fx-r"><span>OO1130215002（訂單量 181）</span><i class="fx-in">181</i><i class="fx-b">儲存量</i><i class="fx-b del">解除</i></div>
      <div class="fx-r"><span>OO1130215002（訂單量 201）</span><i class="fx-in">201</i><i class="fx-b">儲存量</i><i class="fx-b del">解除</i></div>
      <div class="fx-r" style="background:#FFFCF6;"><span>＋ 加綁到其他訂單 ▾</span><i class="fx-in">數量</i><i class="fx-b go">綁定</i></div>
    </div>
    <div class="fx-cap">↑ 一張出貨單分給兩筆訂單的樣子：各訂單各一列、各填各的數量，合計不可超過出貨量。</div>
    <p><span class="fx-step">2</span><b>改數量</b>：直接改「分配量」按<b>儲存量</b>。<b>綁到別張訂單</b>：先<b>解除</b>，再用最下面一列「加綁到其他訂單」選同客戶同料號的另一筆、填數量、按<b>綁定</b>。</p>
    <div class="fx-wrap">
      <div class="fx-h bad"><b>IS1130217004</b>　出貨 382　已分配 0　未分配 382　<b style="color:#DD5138;">⚠ 目前沒有綁任何訂單，請在下面選訂單綁定</b></div>
      <div class="fx-r" style="background:#FFFCF6;"><span>OO1130215002　訂單量 181　尚可分配 181 ▾</span><i class="fx-in">181</i><i class="fx-b go">綁定</i></div>
    </div>
    <div class="fx-cap">↑ 把最後一筆綁定解除後，這張出貨單會變紅色並提醒「目前沒有綁任何訂單」，視窗不會關，請接著補綁（在「追溯對照」解除時也會問你要不要馬上開這個視窗）。</div>
    <p><span class="fx-step">3</span>關掉視窗後清單會自動重新載入，<b>已出／未出</b>會依各訂單<b>實際分到的量</b>重算。</p>
    <ul>
      <li>客戶不同的訂單不能綁；料號不同只會提醒；某筆訂單的未分配量不夠時系統會擋下並說明。</li>
      <li>這個視窗與「追溯對照」「綁定舊出貨單到製令」是<b>同一份對應資料</b>，在哪裡改都一樣。</li>
      <li>已出數量依「各訂單分到的量」計算，所以一張出貨單分給兩筆訂單時，兩筆訂單各自顯示分到的量，不會再把整張出貨量記在其中一筆上。</li>
    </ul>

    <h4>報廢品歸還客戶</h4>
    <ul>
      <li>第一關<b>不是 170 材料（客供料）</b>的製令，報廢品要還給客戶：展開製令明細，在「報廢品歸還」欄填件數（上限＝已結案報廢單的報廢數 − 已歸還數），再按「確認出貨」。</li>
      <li>系統會另開一筆<b>單價 0、不掛訂單</b>的出貨明細（備註「報廢品歸還」），不會算進訂單的已出量，也不影響良品可出量。</li>
      <li>第一關是 170 材料的製令，報廢品不退客戶，該欄顯示「—」。</li>
    </ul>

    <h4>設定入口</h4>
    <ul>
      <li><b>AS文件編號</b>（列印頁尾右下角要印的編號）：工具列的「AS文件編號」按鈕，限出貨管理員。</li>
      <li><b>列印抬頭的公司全名／地址／電話</b>：取自客戶主檔中標記為「本公司」的那一筆，不在本頁設定。</li>
    </ul>

    <h4>權限角色</h4>
    <ul>
      <li><b>出貨檢閱</b>：查詢、看明細、匯出，不能建立出貨單。</li>
      <li><b>出貨登錄</b>：檢閱 ＋ 建立出貨單 ＋ 修改備註。</li>
      <li><b>出貨管理員</b>：登錄 ＋ 舊資料訂單回填 ＋ 追溯對照的綁定 ＋ AS 文件編號設定。</li>
      <li><b>刪除出貨單</b>：獨立角色，要另外指派（管理員不會自動具備）。</li>
    </ul>
  </div>
  <div class="m-foot"><button data-close="helpUseMask">關閉</button></div>
</div></div>

<?php if ($perms['canMatch']): ?>
<!-- 舊資料回填 -->
<div class="sq-mask" id="mkMatch"><div class="sq-modal wide">
  <div class="m-head"><i class="fa fa-link"></i>&nbsp;舊資料訂單回填<span class="m-close" data-close="mkMatch">✕</span></div>
  <div class="m-body">
    <p style="font-size:13px;color:#5b3a1e;">
      現有出貨資料多由 ERP 匯入、未帶訂單編號，導致「訂單未出量」算不出來。
      本工具在<b>同客戶簡稱＋同料號id、下單日不晚於出貨日</b>的訂單中，依序以<b>單價相同→剩餘量放得下整筆出貨→下單日較早</b>推算對應訂單，
      <b style="color:#DD5138;">須人工確認勾選後才會寫入</b>。建議由早到晚逐段區間處理（每段套用後再算下一段）。
      每一列都可以按「改選」自行指定要綁哪一張訂單；勾選「無法對應」還能把系統推不出來的那些列叫出來手動指定。
    </p>
    <div class="sq-bar">
      <label>出貨日期區間</label>
      <input type="date" id="mtFrom" style="width:150px;"> ~ <input type="date" id="mtTo" style="width:150px;">
      <span id="mtSummary" style="font-size:13px;color:#5b3a1e;margin-left:10px;"></span>
    </div>
    <div class="sq-bar" style="background:#FBF3E4;">
      <label>篩選客戶</label>
      <select id="mtClient" style="width:200px;" data-eg-filter="輸入客戶簡稱篩選…" data-eg-filter-reset><option value="">全部客戶</option></select>
      <label>篩選料號</label>
      <select id="mtPart" style="width:230px;" data-eg-filter="輸入料號篩選…" data-eg-filter-reset><option value="">全部料號</option></select>
      <span class="mt-note">選了客戶，料號只列該客戶底下的；<b>日期或篩選一改就立刻重算，不必按任何按鈕</b>。<br>
        <b>料號要在下拉裡「點選」才算數</b>——只在上面的篩選框打字只是縮小清單。</span>
      <span id="mtFilterState" style="flex:1 0 100%;font-size:12.5px;color:#5b3a1e;
        border-top:1px dashed var(--sq-line2);padding-top:5px;margin-top:2px;">
        目前顯示範圍：<b>全部客戶</b>／<b>全部料號</b></span>
    </div>
    <div class="sq-bar" style="background:#FFF7E8;">
      <label>只顯示</label>
      <label><input type="checkbox" class="mt-f" value="high" checked> <span class="pill p-normal">高信心</span></label>
      <label><input type="checkbox" class="mt-f" value="mid" checked> <span class="pill p-urgent">中</span></label>
      <label><input type="checkbox" class="mt-f" value="low"> <span class="pill p-super">低(出貨量超過訂單)</span></label>
      <label><input type="checkbox" class="mt-f" value="none"> <span class="pill p-none">無法對應(手動指定)</span></label>
      <button id="btnMtAllHigh" style="margin-left:8px;">勾選所有高信心</button>
      <button id="btnMtNone">清除勾選</button>
    </div>
    <div id="mtList" style="max-height:44vh;overflow:auto;"></div>
  </div>
  <div class="m-foot">
    <span id="mtSel" style="float:left;color:#5b3a1e;font-size:13px;line-height:32px;">已勾選 0 筆</span>
    <button data-close="mkMatch">取消</button>
    <button class="go" id="btnMtApply"><i class="fa fa-check"></i> 回填勾選的資料</button>
  </div>
</div></div>

<!-- 手動改選訂單（第二層，開在回填跳窗之上）-->
<div class="sq-mask lv2" id="mkCand"><div class="sq-modal wide">
  <div class="m-head"><i class="fa fa-exchange"></i>&nbsp;改選要回填的訂單<span class="m-close" data-close="mkCand">✕</span></div>
  <div class="m-body">
    <div id="cdShip" style="font-size:13px;color:#5b3a1e;background:#FFF7E8;border:1px solid #EADFC8;
         border-radius:5px;padding:8px 12px;margin-bottom:8px;"></div>
    <div class="sq-bar" style="background:#FBF3E4;">
      <label><input type="checkbox" id="cdSame" checked> 只列相同料號</label>
      <span class="mt-note">訂單常下組合件名稱、製作時才拆成子件料號；取消勾選就列出這個客戶的所有訂單。</span>
      <input type="text" id="cdKw" placeholder="訂單編號／料號／規格關鍵字" style="width:220px;margin-left:auto;">
      <button id="btnCdGo" class="btn-warm"><i class="fa fa-search"></i> 查詢</button>
    </div>
    <div id="cdList" style="max-height:46vh;overflow:auto;"></div>
    <div class="mt-note" style="margin-top:6px;">
      候選一律限定<b>同一個客戶簡稱</b>（跨客戶綁一定是錯的，後端寫入時也會再擋一次）。
      <span style="color:#a2916f;">整列反灰</span>＝該訂單的量已被其他出貨吃完，不可選，列出來只是方便你確認。
    </div>
  </div>
  <div class="m-foot">
    <span id="cdCnt" style="float:left;color:#5b3a1e;font-size:13px;line-height:32px;"></span>
    <button id="btnCdClear">改回系統建議</button>
    <button data-close="mkCand">取消</button>
  </div>
</div></div>

<?php endif; ?>
<?php if ($perms['canBindOldShip']): ?>
<!-- 製令綁定舊出貨單（由 BOM總覽／完工BOM「待出貨」進來，製令已有訂單編號） -->
<div class="sq-mask" id="mkBomBind"><div class="sq-modal wide">
  <div class="m-head"><i class="fa fa-link"></i>&nbsp;綁定舊出貨單到製令 <span id="bbBom"></span><span class="m-close" data-close="mkBomBind">✕</span></div>
  <div class="m-body">
    <div id="bbSw" style="margin-bottom:6px;"></div>
    <div id="bbOrderInfo" style="margin-bottom:8px;"></div>
    <div class="mt-note" style="margin-bottom:6px;">
      列出這張製令綁定的訂單（<span id="bbOrders"></span>）底下、<b>同客戶</b>的舊出貨明細：已綁這些訂單者，或尚未綁訂單但同料號者。
      勾選並填入「分給這張製令的數量」後按綁定；尚未綁訂單的出貨會一併補上訂單編號。綁定的單號一律是正式 IS 單號。
    </div>
    <div id="bbList" style="max-height:48vh;overflow:auto;"></div>
  </div>
  <div class="m-foot">
    <span id="bbSel" style="float:left;color:#5b3a1e;font-size:13px;line-height:32px;"></span>
    <label style="float:left;margin:0 0 0 14px;line-height:32px;font-size:12.5px;color:#B8431F;" title="整批加工價格的出貨被打成 1 批、數量永遠對不上時用：不檢查數量，綁定後把這張製令視為良品全數出完、並結案這張製令綁定的訂單"><input type="checkbox" id="bbForce"> 強制綁定並結案（數量對不上也綁；視為良品全出完、訂單結案）</label>
    <button id="btnBbApply" class="btn-warm" style="background:var(--sq-acc);color:#fff;font-weight:bold;"><i class="fa fa-link"></i> 綁定勾選的出貨明細</button>
    <button data-close="mkBomBind">取消</button>
  </div>
</div></div>

<?php endif; ?>
<?php if ($perms['canBindBom']): ?>
<!-- 訂單還沒有製令：綁製令（訂單→製令，與「追溯對照」同一套分配） -->
<div class="sq-mask" id="mkOrdBom"><div class="sq-modal wide">
  <div class="m-head"><i class="fa fa-link"></i>&nbsp;綁定製令到訂單 <span id="obOo"></span><span class="m-close" data-close="mkOrdBom">✕</span></div>
  <div class="m-body">
    <div id="obInfo" style="margin-bottom:8px;"></div>
    <div id="obBound"></div>
    <div class="mt-note" style="margin-bottom:6px;">
      列出<b>同客戶、同料號</b>（料號主檔或料號文字相同）的製令，系統依「還有未分配量 → 製令開立日不早於下單日 → 離下單日最近」排出建議（標「建議」）。
      勾選並填入「分給這張訂單的數量」後按綁定；已分配完的製令照樣列出但不可選。這與「追溯對照」是同一套對應，在哪裡綁都一樣。
    </div>
    <div id="obList" style="max-height:48vh;overflow:auto;"></div>
  </div>
  <div class="m-foot">
    <span id="obSel" style="float:left;color:#5b3a1e;font-size:13px;line-height:32px;"></span>
    <button id="btnObApply" class="btn-warm" style="background:var(--sq-acc);color:#fff;font-weight:bold;"><i class="fa fa-link"></i> 綁定勾選的製令</button>
    <button data-close="mkOrdBom">取消</button>
  </div>
</div></div>

<!-- 出貨綁定：這張訂單綁了哪些出貨單、每張出貨單分給哪些訂單（改量／解除／改綁，與「追溯對照」同一套分配） -->
<div class="sq-mask" id="mkShipBind"><div class="sq-modal wide">
  <div class="m-head"><i class="fa fa-link"></i>&nbsp;出貨單綁定 <span id="sbOo"></span><span class="m-close" data-close="mkShipBind">✕</span></div>
  <div class="m-body">
    <div class="mt-note" style="margin-bottom:8px;">
      每張出貨單列出它<b>分給哪些訂單</b>。綁錯了可以<b>改分配量</b>、<b>解除</b>，或在最下面一列<b>加綁到同客戶同料號的其他訂單</b>。
      一張出貨單同時涵蓋兩筆訂單時，就各綁一次、各填各的數量（合計不可超過出貨量）。這與「追溯對照」是同一套對應，在哪裡改都一樣。
    </div>
    <div id="sbBody"></div>
  </div>
  <div class="m-foot"><button data-close="mkShipBind">關閉</button></div>
</div></div>

<!-- 批次綁製令：目前這一頁沒有製令的訂單，一次依建議綁一對一 -->
<div class="sq-mask" id="mkObBatch"><div class="sq-modal wide">
  <div class="m-head"><i class="fa fa-link"></i>&nbsp;批次綁定製令到訂單<span class="m-close" data-close="mkObBatch">✕</span></div>
  <div class="m-body">
    <div class="mt-note" style="margin-bottom:6px;">
      列出<b>目前這一頁</b>還沒有製令的訂單，每張依「還有未分配量 → 開立日不早於下單日 → 離下單日最近」挑一張建議製令，同一張製令不會被兩張訂單重複挑到。
      <b>數量一致</b>（綠）預設勾選；製令數量比訂單多（可涵蓋）預設也勾；<b>製令量不夠</b>或沒找到的不預設勾選，請用該列「綁製令」單筆處理（可拆量）。請確認後再按綁定。
    </div>
    <div id="obbList" style="max-height:52vh;overflow:auto;"></div>
  </div>
  <div class="m-foot">
    <span id="obbSel" style="float:left;color:#5b3a1e;font-size:13px;line-height:32px;"></span>
    <button id="btnObbApply" class="btn-warm" style="background:var(--sq-acc);color:#fff;font-weight:bold;"><i class="fa fa-link"></i> 綁定勾選的訂單</button>
    <button data-close="mkObBatch">取消</button>
  </div>
</div></div>
<?php endif; ?>

<?php if ($perms['canPriceBatch']): ?>
<!-- 批次修改出貨單價：料號＋期間內把單價 A 改成 B（非 A 的不動） -->
<div class="sq-mask" id="mkPriceBatch"><div class="sq-modal">
  <div class="m-head"><i class="fa fa-pencil-square-o"></i>&nbsp;批次修改出貨單價<span class="m-close" data-close="mkPriceBatch">✕</span></div>
  <div class="m-body">
    <div class="mt-note" style="margin-bottom:8px;">選定<b>料號</b>與<b>出貨期間</b>，把單價等於「原單價」的出貨明細全部改成「新單價」；<b>單價不是原單價的明細完全不動</b>。
      只改單價欄位，出貨單號與綁定（訂單／製令）都不受影響，每一筆都會留稽核紀錄。請先按「預覽」確認要改的明細。</div>
    <div style="position:relative;margin-bottom:8px;">
      <label style="white-space:nowrap;">料號　</label>
      <input type="text" id="pbPart" style="width:320px;" placeholder="輸入料號或圖號搜尋，從清單點選" autocomplete="off">
      <span id="pbPicked" style="margin-left:10px;font-weight:600;color:#5b3a1e;"></span>
      <div id="pbSug" style="display:none;position:absolute;left:46px;top:32px;z-index:20;background:#fff;border:1px solid #d9c3a0;border-radius:4px;max-height:240px;overflow:auto;min-width:480px;box-shadow:0 4px 12px rgba(0,0,0,.15);"></div>
    </div>
    <div class="sq-bar" style="gap:6px 16px;">
      <span style="white-space:nowrap;"><label>出貨日　</label><input type="date" id="pbFrom" style="width:140px;"> ~ <input type="date" id="pbTo" style="width:140px;"></span>
      <span style="white-space:nowrap;"><label>原單價 A　</label><input type="text" id="pbOld" style="width:90px;" inputmode="decimal"></span>
      <span style="white-space:nowrap;"><label>新單價 B　</label><input type="text" id="pbNew" style="width:90px;" inputmode="decimal"></span>
      <button id="btnPbPreview" class="go"><i class="fa fa-search"></i> 預覽</button>
    </div>
    <div id="pbMsg" style="margin:8px 0;color:#b4412c;font-weight:600;"></div>
    <div id="pbResult" style="max-height:340px;overflow:auto;"></div>
  </div>
  <div class="m-foot" style="padding:10px 14px;text-align:right;">
    <button id="btnPbApply" class="go" disabled><i class="fa fa-check"></i> 確認修改</button>
    <button data-close="mkPriceBatch">關閉</button>
  </div>
</div></div>
<?php endif; ?>

<!-- 追溯對照：報價單 → 訂單 → 製令 → 出貨單 → 退貨單 →(重出)出貨單 -->
<div class="sq-mask" id="mkChain"><div class="sq-modal xwide">
  <div class="m-head"><i class="fa fa-sitemap"></i>&nbsp;追溯對照
    <span style="font-weight:normal;font-size:12.5px;margin-left:8px;">報價單 → 訂單 → 製令 → 出貨單 → 退貨單 →(重出)出貨單</span>
    <span class="m-close" data-close="mkChain">✕</span></div>
  <div class="m-body">
    <div class="sq-bar" style="background:#FFF7E8;">
      <label><b>直接搜料號</b></label>
      <input type="text" id="tcPartQ" style="width:260px;" placeholder="輸入料號關鍵字，不必先選客戶" autocomplete="off">
      <span id="tcPartQMsg" style="font-size:12.5px;color:#8a6d45;">搜到後從「料號」下拉選一筆（會標出客戶），選好自動載入；也可以只用下方客戶→料號的方式。</span>
    </div>
    <div class="sq-bar">
      <label>客戶</label>
      <select id="tcClient" style="width:190px;" data-eg-filter="輸入客戶簡稱或客戶ID篩選…" data-eg-filter-reset><option value="">請選擇客戶</option></select>
      <label>料號</label>
      <select id="tcPart" style="width:230px;" data-eg-filter="輸入料號篩選…" data-eg-filter-reset><option value="">請先選客戶</option></select>
      <label>日期</label>
      <input type="date" id="tcFrom" style="width:145px;"> ~ <input type="date" id="tcTo" style="width:145px;">
      <select id="tcOrder" style="width:120px;">
        <option value="new">日期新→舊</option><option value="old">日期舊→新</option>
      </select>
      <label title="各表的客戶簡稱寫法可能不一致，勾起來就只用料號查"><input type="checkbox" id="tcAllCli"> 不限客戶</label>
      <button id="btnTcGo" class="btn-warm"><i class="fa fa-search"></i> 載入</button>
      <button id="btnTcClear" title="客戶、料號、打字篩選的關鍵字與已載入的畫面全部清掉，回到剛打開的狀態"><i class="fa fa-eraser"></i> 清除</button>
    </div>
    <div class="sq-bar" style="background:#FFF7E8;">
      <div class="tc-legend">
        <b>怎麼用：</b>
        <span>拖<b>卡片本體</b>到別欄的卡片＝建立對應（會問你分配數量）</span>
        <span>拖左上角 <b class="tc-grip">⠿</b> ＝在同一欄調整順序，方便並排比對</span>
        <span>滑到卡片上＝把相關的單據一起打亮</span>
        <span>點<b>彩色長條</b>＝改分配量或解除</span>
      </div>
    </div>
    <div class="sq-bar" style="background:#FBF3E4;">
      <span id="tcInfo" style="font-size:13px;color:#5b3a1e;">請先選客戶與料號，再按「載入」。</span>
      <span class="mt-note" style="margin-left:auto;">長條的顏色＝對方那張單的顏色；尾端<i style="display:inline-block;width:11px;height:11px;background:#F1E7D6;border-radius:2px;vertical-align:-1px;"></i>灰色＝還沒分配的量</span>
    </div>
    <div id="tcLanes" class="tc-lanes"><div class="tc-empty" style="width:100%;">尚未載入資料。</div></div>
  </div>
  <div class="m-foot">
    <span id="tcFoot" style="float:left;color:#5b3a1e;font-size:12.5px;line-height:32px;"></span>
    <button id="btnTcMore">每欄多載 100 筆</button>
    <button data-close="mkChain">關閉</button>
  </div>
</div></div>

<!-- 分配數量（第三層，開在追溯對照之上）-->
<div class="sq-mask lv2" id="mkTcQty"><div class="sq-modal narrow">
  <div class="m-head"><i class="fa fa-exchange"></i>&nbsp;<span id="tqTitle">建立對應</span>
    <span class="m-close" data-close="mkTcQty">✕</span></div>
  <div class="m-body" style="font-size:13px;color:#5b3a1e;">
    <div id="tqInfo" style="background:#FFF7E8;border:1px solid #EADFC8;border-radius:5px;padding:8px 12px;margin-bottom:10px;"></div>
    <div style="display:flex;align-items:center;gap:8px;">
      <label style="margin:0;">分配數量</label>
      <input type="number" id="tqQty" class="qty-in" style="width:110px;" min="1">
      <span id="tqHint" class="mt-note"></span>
    </div>
    <div id="tqErr" style="color:#DD5138;font-size:12.5px;margin-top:6px;"></div>
  </div>
  <div class="m-foot">
    <button id="btnTqDel" style="float:left;color:#DD5138;border-color:#E8B8AC;">解除這條對應</button>
    <button data-close="mkTcQty">取消</button>
    <button class="go" id="btnTqOk"><i class="fa fa-check"></i> 確定</button>
  </div>
</div></div>

<!-- 角色說明 -->
<?php if ($perms['isAdmin']): ?>
<!-- 角色設定（僅全站管理員）：本頁各功能個別指派給角色；角色指派到人請至「使用者權限設定」 -->
<div class="sq-mask" id="mkRoleSet"><div class="sq-modal wide">
  <div class="m-head"><i class="fa fa-key"></i>&nbsp;快速出貨－角色設定<span class="m-close" data-close="mkRoleSet">✕</span></div>
  <div class="m-body" style="padding:0;">
    <div style="display:flex;height:440px;font-size:13px;">
      <div style="width:230px;min-width:230px;border-right:1px solid var(--sq-line);display:flex;flex-direction:column;">
        <div style="padding:8px 10px;border-bottom:1px solid var(--sq-line);display:flex;justify-content:space-between;align-items:center;">
          <b style="font-size:12px;">角色清單</b>
          <button type="button" id="rsAdd" style="height:26px;padding:0 10px;border:1px solid var(--sq-acc-d);background:var(--sq-acc);color:#fff;border-radius:4px;cursor:pointer;"><i class="fa fa-plus"></i> 新增</button>
        </div>
        <div id="rsList" style="flex:1;overflow-y:auto;"></div>
      </div>
      <div style="flex:1;display:flex;flex-direction:column;overflow:hidden;">
        <div id="rsHead" style="padding:8px 14px;border-bottom:1px solid var(--sq-line);font-weight:bold;color:#7a4b12;">← 請選擇角色</div>
        <div id="rsBody" style="flex:1;overflow-y:auto;padding:10px 14px;">
        <?php
          $rsGrp = [];
          foreach (sq_feature_list() as $f) $rsGrp[$f['group']][] = $f;
          foreach ($rsGrp as $gname => $items): ?>
          <div style="margin-bottom:12px;">
            <div style="font-weight:bold;color:#8a5a2b;font-size:12px;border-bottom:1px dashed #e0d5c5;padding-bottom:3px;margin-bottom:6px;"><?= htmlspecialchars($gname) ?></div>
            <?php foreach ($items as $f): ?>
            <label style="display:block;font-weight:normal;cursor:pointer;margin:3px 0;">
              <input type="checkbox" class="rs-cb" value="<?= htmlspecialchars($f['code']) ?>"> <?= htmlspecialchars($f['label']) ?>
            </label>
            <?php endforeach; ?>
          </div>
        <?php endforeach; ?>
        </div>
        <div id="rsFoot" style="padding:8px 14px;border-top:1px solid var(--sq-line);display:none;">
          <small id="rsNote" style="float:left;line-height:30px;color:#8a6d45;"></small>
          <button type="button" id="rsSave" style="height:30px;padding:0 14px;border:1px solid var(--sq-acc-d);background:var(--sq-acc);color:#fff;border-radius:4px;font-weight:bold;cursor:pointer;float:right;"><i class="fa fa-save"></i> 儲存角色設定</button>
        </div>
      </div>
    </div>
    <p style="font-size:12px;color:#8a6d45;padding:6px 14px;border-top:1px solid var(--sq-line);margin:0;line-height:1.7;">
      <b>全站管理員</b>與<b>本頁管理員（出貨管理員）</b>自動擁有以下全部功能，不必勾選。其他角色（含自訂角色）請在此勾選要開放的功能；
      「綁製令」「綁定舊出貨單到製令」「舊資料訂單回填」「批次改單價」可各自單獨指派。
      角色指派給人員請至 <b>管理設定 → 使用者權限</b>（模組 shipping）。
    </p>
  </div>
  <div class="m-foot"><button data-close="mkRoleSet">關閉</button></div>
</div></div>
<?php endif; ?>

<div class="sq-mask" id="mkRole"><div class="sq-modal narrow">
  <div class="m-head">角色權限說明<span class="m-close" data-close="mkRole">✕</span></div>
  <div class="m-body" style="font-size:13.5px;color:#5b3a1e;line-height:1.9;">
    <b>全站管理員</b>：固定擁有全部權限，可在「角色設定」指定各功能給哪些角色。<br>
    <b>本頁管理員（出貨管理員）</b>：可出貨，並自動擁有綁製令、綁定舊出貨單到製令、舊資料訂單回填、批次改單價、追溯對照綁定、AS 文件編號設定。<br>
    <b>自訂角色</b>：由全站管理員在「角色設定」逐項勾選功能，綁製令／綁舊出貨單／回填／批次改單價可個別開放。<br>
    <b>出貨登錄</b>：可查詢待出貨清單並建立出貨單。<br>
    <b>出貨檢閱</b>：僅可查詢與匯出，不能建立出貨單。<br>
    <span style="color:#8a6d45;font-size:12.5px;">角色於「使用者權限設定」頁指派（模組 shipping）。</span>
  </div>
</div></div>

<div class="sq-msg" id="msg"></div>

<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/fastclick.js"></script>
<script src="../../resource/js/nprogress.js"></script>
<script src="../../resource/js/custom.min.js"></script>
<script src="../../resource/js/eg_input_rules.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_input_rules.js') ?: time() ?>"></script>
<script src="../../resource/js/eg_date_fmt.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_date_fmt.js') ?: time() ?>"></script>
<script src="../../resource/js/eg_asdoc_picker.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_asdoc_picker.js') ?: time() ?>"></script>
<script src="../../resource/js/eg_print_log.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_print_log.js') ?: time() ?>"></script>
<script>
/* 左側欄：版型預設 #sidebar-menu 為 visibility:hidden，需在 ready 後手動恢復，
   否則整個左側選單不會出現（漏掉這段是本頁第一版側欄消失的原因）。 */
$(document).ready(function () {
    var $am = $('#sidebar-menu .nav.side-menu > li.active');
    if ($am.length) {
        $am.removeClass('active').find('ul.child_menu').hide();
        $am.find('li.current-page').removeClass('current-page');
    }
    $('#sidebar-menu').css('visibility', 'visible');
});

(function ($) {
'use strict';
var API   = '../../src/store/Shipping_API.php';
var CAN_EDIT   = <?= $perms['canEdit']   ? 'true' : 'false' ?>;
var CAN_ADMIN  = <?= $perms['canAdmin']  ? 'true' : 'false' ?>;
var CAN_BIND_BOM  = <?= $perms['canBindBom']     ? 'true' : 'false' ?>;   // 綁製令
var CAN_BIND_OLD  = <?= $perms['canBindOldShip'] ? 'true' : 'false' ?>;   // 綁定舊出貨單到製令
var CAN_MATCH     = <?= $perms['canMatch']       ? 'true' : 'false' ?>;   // 舊資料訂單回填
var CAN_PRICE     = <?= $perms['canPriceBatch']  ? 'true' : 'false' ?>;   // 批次改單價
var CAN_IS_ADMIN  = <?= $perms['isAdmin']        ? 'true' : 'false' ?>;   // 全站管理員（角色設定）
var CAN_DELETE = <?= $perms['canDelete'] ? 'true' : 'false' ?>;
var CAN_CHAIN  = <?= $perms['canChainLink'] ? 'true' : 'false' ?>;   // 追溯對照／出貨綁定的建立與解除
var COMPANY = {full:'', address:'', tel:'', fax:'', tax_id:''};   // 本公司抬頭（列印用，禁寫死）
var AS_DOCS = [], AS_CUR = 0, AS_LABEL = '';
var dtCache = null;          // 目前開著的出貨單明細（列印／刪除共用）
var TODAY = '';             // 後端給的今天（不用瀏覽器時鐘，避免時區差一天）

var CSRF = '', rows = [], page = 1, perPage = 10, total = 0;
var sortBy = '', sortDir = 'asc';   // '' = 預設（可出貨優先、再依交期）
var sel = {};              // order_id => {qty, row}
var cur = -1;              // 目前鍵盤游標所在列 index
var lastMatch = [];

/* ── 小工具 ───────────────────────────────────────────────── */
function esc(s){ return String(s==null?'':s).replace(/[&<>"']/g,function(c){
  return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
function nf(n){ return (Number(n)||0).toLocaleString('en-US'); }
/* 訂單號 → 新視窗開啟該筆訂單的訂單追蹤（NewOrder_Track.php?kw=訂單號） */
function ooLink(oo){ oo=String(oo||'').trim(); if(!oo) return '—'; return '<a href="NewOrder_Track.php?kw='+encodeURIComponent(oo)+'" target="_blank" rel="noopener" class="oo-lnk" title="新視窗開啟此訂單的訂單追蹤" onclick="event.stopPropagation();" style="color:#B8431F;text-decoration:underline;">'+esc(oo)+'</a>'; }
/* 小數尾 0 省略：3.50→3.5、3.00→3 */
function np(n){ var v=Number(n)||0; return String(parseFloat(v.toFixed(4))); }
function toast(m, bad){
  var $m=$('#msg').removeClass('ok bad').addClass(bad?'bad':'ok').html(m).stop(true,true).fadeIn(150);
  clearTimeout($m.data('t')); $m.data('t', setTimeout(function(){ $m.fadeOut(400); }, bad?6500:3800));
}
/* 顯示用日期一律 YYYY.MM.DD（ai-rules/20）；共用檔萬一沒載到也不要整段 JS 掛掉 */
function dispDate(d){
  if(d==null||d==='') return '';
  return (typeof egFmtDate==='function') ? egFmtDate(d) : String(d);
}
/* 整批換掉 <select data-eg-filter> 的選項之後一定要呼叫這一支。
   規則7 的篩選框是拿「上次寫進去的那批選項」當快照，AJAX 撈完才填的下拉若不重新快照，
   使用者先打的關鍵字就會變成一個沒有作用的舊字串（畫面上看起來有篩、實際是「全部」）。
   共用檔已經備好 egFilterResnap()，這裡只是叫它，不要自己再刻一套比對。 */
function refilterSel(sel){
  var el=$(sel)[0];
  if(el && typeof el.egFilterResnap==='function') el.egFilterResnap();
}
function openMask(id){ $('#'+id).addClass('show'); }
function closeMask(id){ $('#'+id).removeClass('show'); }
$(document).on('click','[data-close]',function(){ closeMask($(this).data('close')); });
$(document).on('click','.sq-mask',function(e){ if(e.target===this) $(this).removeClass('show'); });

/* 急件燈號（固定三色，不可隨機上色） */
function prioPill(p){
  if(p==='E') return '<span class="pill p-super">特急</span>';
  if(p==='U') return '<span class="pill p-urgent">急件</span>';
  return '';
}

/* ── UI 規則：有值雙擊清空／聚焦全選／Enter 跳下一欄 ─────────── */
function bindInputRules($scope){
  $scope.find('input[type=text],input[type=date],input[type=number]')
    .off('.sqr')
    .on('focus.sqr', function(){ if(this.value!=='' && this.select) try{ this.select(); }catch(e){} })
    .on('dblclick.sqr', function(){
      if(this.value!==''){ this.value=''; $(this).trigger('change').trigger('input'); }
    });
}

/* ══════════════════════════════════════════════════════════
 * 初始化
 * ══════════════════════════════════════════════════════════ */
function init(){
  $.getJSON(API, {action:'meta'}, function(r){
    if(!r.ok){ toast(esc(r.error||'初始化失敗'), true); return; }
    CSRF  = r.csrf;
    TODAY = r.today;
    $('#shipDate').val(r.today);
    $('#rcTo').val(r.today);
    var d=new Date(r.today); d.setDate(d.getDate()-14);
    $('#rcFrom').val(d.toISOString().slice(0,10));
    var h='<option value="">全部</option>';
    (r.clients||[]).forEach(function(c){
      h+='<option value="'+esc(c.customer_id)+'">'+esc(c.name)+'（'+c.cnt+'）</option>'; });
    $('#clientSel').html(h);
    /* 追溯對照的客戶下拉用「客戶簡稱」當值（各單據表都是以簡稱歸戶），
       但選項文字一定要連客戶ID一起印出來——打字篩選比對的是「選項顯示文字」，
       只印簡稱的話使用者打 C2005 會變成「查無符合」，而那個狀態下清單只剩目前選取的那一筆，
       等於客戶再也換不掉（2026-09-18 使用者回報）。 */
    var h2='<option value="">請選擇客戶</option>';
    (r.clients||[]).forEach(function(c){
      h2+='<option value="'+esc(c.name)+'">'+esc(c.name)
        +(c.customer_id?'　'+esc(c.customer_id):'')+'（'+c.cnt+'）</option>'; });
    $('#tcClient').html(h2); refilterSel('#tcClient');
    TC_DATE_DEF.to = r.today;
    var y=new Date(r.today); y.setFullYear(y.getFullYear()-1);
    TC_DATE_DEF.from = y.toISOString().slice(0,10);
    $('#tcFrom').val(TC_DATE_DEF.from);
    $('#tcTo').val(TC_DATE_DEF.to);
    COMPANY = r.company || COMPANY;
    AS_DOCS = r.as_docs || [];
    AS_CUR  = r.asdoc ? +r.asdoc.id : 0;
    paintAsDoc(r.asdoc);
    bindInputRules($(document));
    if (!(new URLSearchParams(location.search).get('bom'))) load();   // ?bom= 由 openFromBom() 自己載入，避免兩次查詢互相覆蓋勾選
    openFromUrl();
  }).fail(function(){ toast('無法連線到出貨 API', true); });
}

/* 從別的頁面帶單號進來（例：資料稽核點出貨單號）：
 *   ?is_no=IS1150917005&from=2026-09-10&to=2026-09-24
 * 直接開「近期出貨單」並以該單號查詢。**日期區間一定要一起帶**——
 * 這個跳窗預設只載入最近 14 天，舊單只帶單號會查不到而看起來像壞掉。 */
function openFromUrl(){
  var p = new URLSearchParams(location.search);
  var bomNo = (p.get('bom')||'').trim();
  if (bomNo) { openFromBom(bomNo); return; }
  var no = (p.get('is_no')||'').trim();
  if(!no) return;
  var f = (p.get('from')||'').trim(), t = (p.get('to')||'').trim();
  if(/^\d{4}-\d{2}-\d{2}$/.test(f)) $('#rcFrom').val(f);
  if(/^\d{4}-\d{2}-\d{2}$/.test(t)) $('#rcTo').val(t);
  $('#rcKw').val(no);
  /* 近期出貨單是依單號 GROUP BY（一張單一列），所以帶單號就只會有那一張；
     但按「明細」會列出整張單的所有明細，裡面可能有別的料號。
     所以把來源要核對的客戶與料號標出來，免得改到同一張單上無關的那幾列。 */
  var part = (p.get('part')||'').trim(), client = (p.get('client')||'').trim();
  $('#rcFromAudit').remove();
  if (part || client) {
    $('#rcList').before('<div id="rcFromAudit" style="background:#F7E0BD;border:1px solid #F0A24B;'
      + 'border-radius:6px;padding:6px 10px;margin-bottom:6px;font-size:12px;color:#6b4a1f;">'
      + '<i class="fa fa-info-circle"></i> 由資料稽核帶入：要核對的是'
      + (client ? ' <b>' + esc(client) + '</b>' : '') + (part ? ' 的料號 <b>' + esc(part) + '</b>' : '')
      + '；按「明細」時同一張單上的其他料號不在這次稽核範圍內。</div>');
  }
  openMask('mkRecent');
  loadRecent();
}

/* BOM總覽「待出貨」深連結：?bom=製令號（2026-11-11）
 * 以製令號搜尋待出貨清單（搜尋框本來就會把製令號解析成綁定的訂單），自動勾選綁了這張製令的訂單，
 * 本次出貨數量＝這張製令分給該訂單、目前可出的量（不超過訂單未出量）；
 * 這張製令已經沒有可出的量（都出完了）→ 改開「近期出貨單」列出綁了這張製令的出貨單。 */
/* 橫幅上的「綁定舊出貨單」鈕（出貨管理員才有）：製令已有訂單編號時，不必走「舊資料訂單回填」，直接把舊出貨綁到這張製令 */
function bbBtn(bomNo){
  return CAN_BIND_OLD ? ' <button type="button" class="btn-bb" data-bom="'+esc(bomNo)+'" style="margin-left:8px;padding:2px 10px;border:1px solid #c9792a;background:#fff;color:#8a4b12;border-radius:4px;font-weight:bold;cursor:pointer;">'
    + '<i class="fa fa-link"></i> 綁定舊出貨單</button>' : '';
}
var BB = {bom:'', ships:[], alts:[], fromBom:false};
$(document).on('click','.ub-ship',function(e){ e.stopPropagation(); if(!CAN_BIND_OLD) return; var b=String($(this).data('bom')||''); if(!b){
    /* 沒有製令（外購／現貨／尚未建製令）：舊出貨單直接綁到訂單，改開「舊資料訂單回填」並預選這個料號 */
    var rr=rows[+$(this).closest('tr').data('i')]||{};
    if(!$('#btnMatch').length){ toast('你沒有「舊資料訂單回填」的權限，無法綁定舊出貨單', true); return; }
    window.SQ_PRE_PART=String(rr.d_id||''); $('#btnMatch').click(); return;
  } BB.fromBom=true; openBomBind(b, []); });
$(document).on('click','.btn-bb',function(){ BB.fromBom = true; openBomBind(String($(this).data('bom')), []); });
/* 一般快速出貨：只勾一筆訂單、且這張訂單的製令底下有「還沒綁訂單」的同料號舊出貨時，才出現底部的綁定鈕 */
var bbProbeKey = '';
function bbProbe(){
  var ks = Object.keys(sel);
  $('#btnBindOld').hide();
  if (!CAN_BIND_OLD || ks.length !== 1) { bbProbeKey=''; $('#sqBindOldBar').remove(); return; }
  var s = sel[ks[0]], boms = (s.row.boms||[]).map(function(b){ return String(b.bom); }).filter(Boolean);
  if (!boms.length) { $('#sqBindOldBar').remove(); return; }
  var key = ks[0]+'|'+boms.join(','); bbProbeKey = key;
  $('#sqBindOldBar').remove();
  var hit = [], left = boms.length;
  boms.forEach(function(b){
    $.post(API+'?action=bom_bind_candidates',{bom:b},function(r){
      if (r.ok && !r.error && (r.ships||[]).some(function(x){ return !x.has_order && x.selectable; })) hit.push(b);
    },'json').always(function(){
      if (--left === 0 && bbProbeKey === key && hit.length && !$('#sqFromBom').length) {
        // 與 BOM總覽／完工BOM 帶入時相同位置（表格上方的橘色提示條）與相同樣式的按鈕
        $('#sqBindOldBar').remove();
        $('#tbody').closest('table').before('<div id="sqBindOldBar" style="background:#F7E0BD;border:1px solid #F0A24B;border-radius:6px;padding:6px 10px;margin:6px 0;font-size:12px;color:#6b4a1f;">'
          + '<i class="fa fa-info-circle"></i> 這張訂單的製令底下，有尚未綁訂單的同料號舊出貨單。'
          + '<button type="button" class="btn-bb-sel" style="margin-left:8px;padding:2px 10px;border:1px solid #c9792a;background:#fff;color:#8a4b12;border-radius:4px;font-weight:bold;cursor:pointer;"><i class="fa fa-link"></i> 綁定舊出貨單</button></div>');
        $('#sqBindOldBar').data('boms', hit);
      }
    });
  });
}
/* ══ 出貨綁定（訂單列「出貨綁定」鈕）：改量／解除／加綁其他訂單。寫入一律走 chain_link／chain_unlink ══ */
var SB = {oid:0, isId:0, focusIs:0, dirty:false};
$(document).on('click','.btn-sb',function(e){ e.stopPropagation(); openShipBind(+$(this).data('oid')||0, 0); });
function openShipBind(oid, isId){
  SB.oid=oid; SB.isId=isId||0; SB.focusIs=SB.isId;
  $('#sbOo').text(''); $('#sbBody').html('<div style="padding:16px;color:#8a6d45;">載入中…</div>');
  openMask('mkShipBind'); sbLoad();
}
function sbLoad(){
  $.post(API+'?action=ship_bind_info',{order_id:SB.oid,is_id:SB.isId},function(r){
    if(!r.ok){ $('#sbBody').html('<div style="padding:16px;color:#c0392b;">'+esc(r.error||'查詢失敗')+'</div>'); return; }
    if(r.order) $('#sbOo').html(ooLink(r.order.no)+'（訂單量 '+nf(r.order.qty)+'）');
    else $('#sbOo').text('');
    var can=r.can_link && CAN_CHAIN, cands=r.candidates||[], h='';
    if(!(r.ships||[]).length) h='<div style="padding:16px;color:#8a6d45;">這張訂單目前沒有綁任何出貨單。</div>';
    (r.ships||[]).forEach(function(sh){
      var left=sh.qty-sh.alloc_sum, orphan=sh.alloc.length===0, hot=(SB.focusIs===sh.is_id);
      h+='<div class="sb-card" data-is="'+sh.is_id+'" data-qty="'+sh.qty+'" style="margin-bottom:10px;border:1px solid '+(orphan?'#DD5138':'#D8BE93')+';border-radius:6px;'+(hot?'box-shadow:0 0 0 2px #F0A24B;':'')+'">'
        +'<div style="padding:6px 10px;background:'+(orphan?'#FDECEA':'#FFF1DA')+';font-size:13px;"><b>'+esc(sh.no)+'</b>　'+esc(String(sh.date||'').substr(0,10).replace(/-/g,'.'))
        +'　出貨 <b>'+nf(sh.qty)+'</b>　已分配 <b>'+nf(sh.alloc_sum)+'</b>　<span style="color:'+(left<0?'#DD5138':'#8A5A2B')+';">'+(left<0?'超出 '+nf(-left):'未分配 '+nf(left))+'</span>'
        +(orphan?'　<b style="color:#DD5138;">⚠ 目前沒有綁任何訂單，請在下面選訂單綁定</b>':'')+'</div>'
        +'<table class="sq-t" style="margin:0;"><thead><tr><th>訂單號</th><th>訂單量</th><th>分配量</th><th></th></tr></thead><tbody>';
      sh.alloc.forEach(function(a){
        h+='<tr data-oid="'+a.order_id+'"><td>'+esc(a.oo)+(a.order_id===SB.oid?' <span class="pill" style="background:#F0A24B;color:#fff;">本筆</span>':'')+(a.legacy?' <small title="舊欄位綁定，改量或解除時會一併搬進分配表">舊綁定</small>':'')+'</td>'
          +'<td class="r">'+nf(a.order_qty)+'</td>'
          +'<td><input type="number" class="sb-q" min="1" value="'+a.qty+'" style="width:90px;"'+(can?'':' disabled')+'></td>'
          +'<td>'+(can?'<button type="button" class="sb-save">儲存量</button> <button type="button" class="sb-del" style="color:#B8431F;">解除</button>':'')+'</td></tr>';
      });
      if(can){
        var opts=cands.filter(function(c){ return !sh.alloc.some(function(a){ return a.order_id===c.order_id; }); });
        var defQ=Math.max(left,0);
        h+='<tr class="sb-add"><td colspan="2"><select class="sb-sel" style="max-width:360px;"><option value="">加綁到其他訂單…</option>'
          +opts.map(function(c){ return '<option value="'+c.order_id+'" data-free="'+c.free+'">'+esc(c.oo)+'　訂單量 '+c.qty+'　尚可分配 '+c.free+'　'+esc(String(c.date||'').substr(0,10).replace(/-/g,'.'))+'</option>'; }).join('')
          +'</select></td><td><input type="number" class="sb-nq" min="1" value="'+(defQ||'')+'" style="width:90px;" placeholder="數量"></td><td><button type="button" class="sb-add-btn btn-warm" style="background:var(--sq-acc);color:#fff;">綁定</button></td></tr>';
      }
      h+='</tbody></table></div>';
    });
    $('#sbBody').html(h);
    if(SB.focusIs){ var el=$('#sbBody .sb-card[data-is="'+SB.focusIs+'"]')[0]; if(el&&el.scrollIntoView) el.scrollIntoView({block:'nearest'}); }
  },'json').fail(function(){ $('#sbBody').html('<div style="padding:16px;color:#c0392b;">查詢失敗（網路或伺服器錯誤）</div>'); });
}
function sbDone(msg){ SB.dirty=true; toast(esc(msg||'已儲存')); sbLoad(); }
$(document).on('click','#sbBody .sb-save',function(){
  var $tr=$(this).closest('tr'), is=+$(this).closest('.sb-card').data('is'), oid=+$tr.data('oid'), q=parseInt($tr.find('.sb-q').val(),10)||0;
  if(q<1){ toast('分配量必須大於 0', true); return; }
  $.post(API+'?action=chain_link',{csrf:CSRF,type:'order_ship',from_id:oid,to_id:is,qty:q,src_kind:'map'},function(r){
    if(!r.ok){ toast(esc(r.error||'儲存失敗'), true); return; } sbDone(r.message);
  },'json').fail(function(){ toast('儲存失敗', true); });
});
$(document).on('click','#sbBody .sb-del',function(){
  var $c=$(this).closest('.sb-card'), $tr=$(this).closest('tr'), is=+$c.data('is'), oid=+$tr.data('oid'), last=$c.find('tr[data-oid]').length===1;
  if(!confirm('確定解除這張出貨單與「'+$tr.find('td:first').text().replace(/本筆|舊綁定/g,'').trim()+'」的綁定？'+(last?'\n\n解除後這張出貨單將不綁任何訂單，請接著在同一張卡片下方選訂單重新綁定。':''))) return;
  $.post(API+'?action=chain_unlink',{csrf:CSRF,type:'order_ship',from_id:oid,to_id:is,src_kind:'map'},function(r){
    if(!r.ok){ toast(esc(r.error||'解除失敗'), true); return; }
    if(r.orphan_is_id){ SB.focusIs=r.orphan_is_id; SB.isId=r.orphan_is_id; }
    sbDone((r.message||'已解除')+(r.orphan_is_id?'；這張出貨單目前沒有綁任何訂單，請接著重新綁定':''));
  },'json').fail(function(){ toast('解除失敗', true); });
});
$(document).on('change','#sbBody .sb-sel',function(){
  var f=parseInt($(this).find('option:selected').data('free'),10)||0, $c=$(this).closest('.sb-card');
  var allocated=0; $c.find('.sb-q').each(function(){ allocated+=parseInt($(this).val(),10)||0; });
  var leftShip=Math.max((+$c.data('qty'))-allocated,0), v=Math.min(leftShip||f, f||leftShip);
  $(this).closest('tr').find('.sb-nq').val(v>0?v:'');
});
$(document).on('click','#sbBody .sb-add-btn',function(){
  var $tr=$(this).closest('tr'), is=+$(this).closest('.sb-card').data('is'), oid=parseInt($tr.find('.sb-sel').val(),10)||0, q=parseInt($tr.find('.sb-nq').val(),10)||0;
  if(!oid){ toast('請先選要綁的訂單', true); return; }
  if(q<1){ toast('數量必須大於 0', true); return; }
  $.post(API+'?action=chain_link',{csrf:CSRF,type:'order_ship',from_id:oid,to_id:is,qty:q,src_kind:'map'},function(r){
    if(!r.ok){ toast(esc(r.error||'綁定失敗'), true); return; }
    SB.focusIs=0; sbDone(r.message+((r.warn&&r.warn.length)?'（'+r.warn.join('；')+'）':''));
  },'json').fail(function(){ toast('綁定失敗', true); });
});
/* 關掉視窗時如果有改過，重新載入清單，已出／未出才會跟著變 */
$(document).on('click','#mkShipBind [data-close]',function(){ if(SB.dirty){ SB.dirty=false; load(); } });

var OB = {oid:0, boms:[], free:0};
var BB_LABEL = {'return':'歸還','ng':'NG歸還','jig':'治具','reship':'退貨重出'};
var BB_BTN_RS = 'margin-top:2px;padding:0 6px;font-size:11px;line-height:18px;border:1px solid #8A3B12;background:#8A3B12;color:#fff;border-radius:3px;cursor:pointer;';
function bbMarkBtns(){
  return '<button type="button" class="bb-ret" data-on="1" data-kind="return" title="設為歸還＝出貨性質改為「備註/歸還」，不計入出貨量與這張製令的數量" style="'+BB_BTN+'">設為歸還</button> '
    + '<button type="button" class="bb-ret" data-on="1" data-kind="ng" title="設為NG歸還＝出貨性質改為「歸還(NG/來料不良)」，不計入出貨量與這張製令的數量" style="'+BB_BTN+'">設為NG歸還</button> '
    + '<button type="button" class="bb-ret" data-on="1" data-kind="jig" title="設為治具＝出貨性質改為「治具」，不當成這張製令的成品出貨" style="'+BB_BTN+'">設為治具</button> '
    + '<button type="button" class="bb-ret" data-on="1" data-kind="reship" title="退貨重出＝出貨性質改為「退貨重出」（這筆是退貨後重新補出的貨）" style="'+BB_BTN_RS+'">退貨重出</button>';
}
var BB_BTN = 'margin-top:2px;padding:0 6px;font-size:11px;line-height:18px;border:1px solid #c9792a;background:#FFF1DA;color:#8A5A2B;border-radius:3px;cursor:pointer;';
$(document).on('click','.btn-ob',function(e){ e.stopPropagation(); if(!CAN_BIND_BOM) return; openOrdBom(+$(this).data('oid')||0); });
function openOrdBom(oid){
  OB.oid=oid; OB.boms=[]; $('#obOo').text(''); $('#obInfo').html(''); $('#obList').html('<div style="padding:16px;color:#8a6d45;">載入中…</div>'); $('#obSel').text('');
  openMask('mkOrdBom');
  $.post(API+'?action=order_bom_candidates',{order_id:oid},function(r){
    if(!r.ok || r.error){ $('#obList').html('<div style="padding:16px;color:#c0392b;">'+esc(r.error||'查詢失敗')+'</div>'); return; }
    var o=r.order; OB.boms=r.boms||[]; OB.free=o.free;
    $('#obOo').html(ooLink(o.oo));
    /* 這張訂單目前已綁的製令：綁錯了可以直接在這裡解除，再從下面重選 */
    var bh=(r.bound||[]).map(function(b){ return '<span style="display:inline-block;margin:2px 6px 2px 0;padding:2px 8px;background:#F7E0BD;border:1px solid #F0A24B;border-radius:4px;"><b>'+esc(b.bom)+'</b>　'+nf(b.qty)+' 支 <button type="button" class="ob-unbind" data-bom="'+esc(b.bom)+'" style="margin-left:6px;padding:0 6px;border:1px solid #DD5138;background:#fff;color:#DD5138;border-radius:3px;cursor:pointer;">解除</button></span>'; }).join('');
    $('#obBound').html(bh?('<div style="margin-bottom:8px;padding:6px 10px;background:#FFF1DA;border:1px solid #F0A24B;border-radius:6px;font-size:13px;">這張訂單<b>目前已綁</b>：'+bh+'<div style="font-size:12px;color:#8a6d45;">綁錯請先按「解除」，再從下面勾選正確的製令綁定。</div></div>'):'');
    $('#obInfo').html('<table class="sq-t" style="background:#FFF7E8;"><thead><tr><th>訂單號</th><th>客戶</th><th>料號</th><th>訂購</th><th>已分配給製令</th><th>可再分配</th><th>下單日</th></tr></thead><tbody><tr><td><b>'+ooLink(o.oo)+'</b></td><td>'+esc(o.client||'—')+'</td><td>'+esc(o.part)+'</td><td>'+nf(o.qty)+'</td><td>'+nf(o.alloc)+'</td><td><b>'+nf(o.free)+'</b></td><td>'+esc(String(o.order_date).replace(/-/g,'.'))+'</td></tr></tbody></table>');
    if(!OB.boms.length){ $('#obList').html('<div style="padding:16px;color:#8a6d45;">找不到同客戶、同料號的製令。請先到 BOM總覽「新增BOM」建立製令。</div>'); obCount(); return; }
    var h='<table class="sq-t"><thead><tr><th></th><th>製令</th><th>開立日</th><th>與下單日相差</th><th>製令數量</th><th>已分配</th><th>未分配</th><th>已綁訂單</th><th>分給這張訂單</th></tr></thead><tbody>';
    OB.boms.forEach(function(b,i){
      var dis=b.left<=0, def=Math.min(b.left, o.free);
      var gap=(b.gap_days==null)?'—':((b.gap_days>=0?'+':'')+b.gap_days+' 天'+(b.before_order?'（早於下單）':''));
      h+='<tr data-i="'+i+'" style="'+(dis?'color:#a2916f;background:#f6f1e7;':(b.suggest?'background:#E3F2E6;':''))+'"><td><input type="checkbox" class="ob-ck"'+(dis?' disabled':'')+(b.suggest?' checked':'')+'></td>'
        +'<td><b>'+esc(b.bom)+'</b>'+(b.suggest?' <span style="background:#2E8B57;color:#fff;border-radius:3px;padding:0 5px;font-size:11px;line-height:16px;">建議</span>':'')+(b.done?' <small>已完工</small>':'')+'</td>'
        +'<td>'+esc(String(b.bom_date).replace(/-/g,'.'))+'</td><td>'+esc(gap)+'</td><td>'+nf(b.sqty)+'</td><td>'+nf(b.alloc)+'</td><td>'+nf(b.left)+'</td><td>'+esc(b.bound_oo||'—')+'</td>'
        +'<td><input type="number" class="ob-q" min="1" max="'+b.left+'" value="'+(dis?'':def)+'" style="width:90px;"'+(dis?' disabled':'')+'></td></tr>';
    });
    $('#obList').html(h+'</tbody></table>'); obCount();
  },'json').fail(function(){ $('#obList').html('<div style="padding:16px;color:#c0392b;">查詢失敗（網路或伺服器錯誤）</div>'); });
}
/* 外購／現貨：標記訂單免製令（再按「取消」還原） */
$(document).on('click','.btn-src',function(e){
  e.stopPropagation(); if(!CAN_BIND_BOM) return;
  var $b=$(this), oid=+$b.data('oid')||0, src=String($b.data('src')||'');
  if(src && !confirm('把這張訂單標成「'+(src==='buy'?'外購現成品':'現貨庫存（向客戶收費）')+'」？\n標記後不需要製令，可出量＝未出量。')) return;
  $b.prop('disabled',true);
  $.post(API+'?action=order_src_set',{csrf:CSRF,order_id:oid,src:src},function(r){
    if(!r.ok || r.success===false){ $b.prop('disabled',false); toast(esc(r.message||r.error||'設定失敗'), true); return; }
    toast(esc(r.message||'已設定')); load();
  },'json').fail(function(){ $b.prop('disabled',false); toast('設定失敗（網路或伺服器錯誤）', true); });
});
$(document).on('click','.ob-unbind',function(){
  var bom=String($(this).data('bom')); if(!confirm('確定解除這張訂單與製令 '+bom+' 的綁定？')) return;
  var $b=$(this).prop('disabled',true);
  $.post(API+'?action=chain_unlink',{csrf:CSRF,type:'order_bom',from_id:OB.oid,to_id:bom,src_kind:'map'},function(r){
    if(!r.ok){ $b.prop('disabled',false); toast(esc(r.error||'解除失敗'), true); return; }
    toast(esc(r.message||'已解除')); openOrdBom(OB.oid);
  },'json').fail(function(){ $b.prop('disabled',false); toast('解除失敗', true); });
});
function obCount(){
  var n=0,q=0; $('#obList tbody tr').each(function(){ if(!$(this).find('.ob-ck').is(':checked')) return; n++; q+=parseInt($(this).find('.ob-q').val(),10)||0; });
  $('#obSel').html('已勾選 '+n+' 張'+(n?'　分給這張訂單合計 <b>'+nf(q)+'</b>'+(q>OB.free?'　<span style="color:#c0392b;">（超過訂單可再分配 '+nf(OB.free)+'）</span>':''):''));
}
$(document).on('change input','#obList .ob-ck,#obList .ob-q',obCount);
/* 綁定製令視窗：按 Enter ＝ 按「綁定勾選的製令」（捕獲階段先處理，免得共用檔的 Enter 跳下一欄搶走；按在按鈕上時維持該按鈕原本行為） */
/* 掛在 window 的捕獲階段：比共用檔 eg_input_rules.js（掛在 document）更早執行，才搶得到 Enter */
window.addEventListener('keydown',function(e){
  if(e.key!=='Enter' || e.isComposing) return;
  var btn = $('#mkOrdBom').hasClass('show') ? '#btnObApply' : ($('#mkObBatch').hasClass('show') ? '#btnObbApply' : '');
  if(!btn) return;
  /* 視窗剛打開時焦點多半還停在頁面上開窗的那顆按鈕／body，不在視窗內，所以不限制 e.target 一定要在視窗裡 */
  if($(e.target).closest('#mkOrdBom button,#mkObBatch button,.sq-mask.show:not(#mkOrdBom):not(#mkObBatch)').length) return;
  if($(e.target).is('textarea')) return;
  e.preventDefault(); e.stopImmediatePropagation();
  if(!$(btn).prop('disabled')) $(btn)[0].click();
},true);
$(document).on('click','#btnObApply',function(){
  var pairs=[]; $('#obList tbody tr').each(function(){
    if(!$(this).find('.ob-ck').is(':checked')) return;
    pairs.push({bom:OB.boms[$(this).data('i')].bom, qty:parseInt($(this).find('.ob-q').val(),10)||0});
  });
  if(!pairs.length){ toast('請先勾選要綁定的製令', true); return; }
  var $b=$(this).prop('disabled',true);
  $.post(API+'?action=order_bom_bind',{csrf:CSRF,order_id:OB.oid,pairs:JSON.stringify(pairs)},function(r){
    $b.prop('disabled',false);
    if(!r.ok || r.success===false){ toast(esc(r.message||r.error||'綁定失敗'), true); return; }
    toast(esc(r.message||'已綁定')); closeMask('mkOrdBom'); if(typeof load==='function') load(); else $('#btnQuery').click();
  },'json').fail(function(){ $b.prop('disabled',false); toast('綁定失敗（網路或伺服器錯誤）', true); });
});
/* ── 批次綁製令（一對一）：取目前這一頁所有「還沒有製令」的訂單 ── */
var OBB = {rows:[]};
$(document).on('click','#btnObBatch',function(){
  if(!CAN_BIND_BOM) return;
  var ids=[]; $('.btn-ob:not(.btn-ob-edit)').each(function(){ var v=+$(this).data('oid')||0; if(v && ids.indexOf(v)<0) ids.push(v); });
  if(!ids.length){ toast('目前這一頁沒有「還沒有製令」的訂單', true); return; }
  OBB.rows=[]; $('#obbSel').text(''); $('#obbList').html('<div style="padding:16px;color:#8a6d45;">配對中…（'+ids.length+' 張訂單）</div>');
  openMask('mkObBatch');
  $.post(API+'?action=order_bom_auto_preview',{order_ids:JSON.stringify(ids)},function(r){
    if(!r.ok || r.error){ $('#obbList').html('<div style="padding:16px;color:#c0392b;">'+esc(r.error||'查詢失敗')+'</div>'); return; }
    OBB.rows=r.rows||[];
    var ST={exact:['數量一致','#2E8B57'],cover:['可涵蓋','#C9792A'],partial:['製令量不夠','#c0392b'],none:['找不到可用製令','#a2916f'],full:['已分配完','#a2916f']};
    var h='<table class="sq-t"><thead><tr><th></th><th>訂單</th><th>客戶</th><th>料號</th><th>訂購</th><th>下單日</th><th>建議製令</th><th>開立日（相差）</th><th>製令數量／未分配</th><th>綁定數量</th><th>判定</th></tr></thead><tbody>';
    OBB.rows.forEach(function(x,i){
      if(x.error){ h+='<tr style="color:#a2916f;"><td></td><td colspan="10">訂單 #'+x.order_id+'：'+esc(x.error)+'</td></tr>'; return; }
      var ok=x.status==='exact'||x.status==='cover', s=ST[x.status]||['',''];
      var gap=(x.gap_days==null||!x.bom)?'':(String(x.bom_date).replace(/-/g,'.')+'（'+(x.gap_days>=0?'+':'')+x.gap_days+'天'+(x.before_order?'，早於下單':'')+'）');
      h+='<tr data-i="'+i+'"'+(ok?'':' style="color:#8a6d45;background:#f6f1e7;"')+'><td><input type="checkbox" class="obb-ck"'+(x.bom?'':' disabled')+(ok?' checked':'')+'></td>'
        +'<td><b>'+ooLink(x.oo)+'</b></td><td>'+esc(x.client||'—')+'</td><td>'+esc(x.part)+'</td><td>'+nf(x.qty)+'</td><td>'+esc(String(x.order_date).replace(/-/g,'.'))+'</td>'
        +'<td>'+(x.bom?'<b>'+esc(x.bom)+'</b>'+(x.done?' <small>已完工</small>':''):'—')+'</td><td>'+esc(gap||'—')+'</td>'
        +'<td>'+(x.bom?nf(x.bom_qty)+' ／ '+nf(x.bom_left):'—')+'</td>'
        +'<td>'+(x.bom?'<input type="number" class="obb-q" min="1" max="'+x.take+'" value="'+x.take+'" style="width:80px;">':'—')+'</td>'
        +'<td><span style="color:'+s[1]+';font-weight:bold;">'+s[0]+'</span></td></tr>';
    });
    $('#obbList').html(h+'</tbody></table>'); obbCount();
  },'json').fail(function(){ $('#obbList').html('<div style="padding:16px;color:#c0392b;">查詢失敗（網路或伺服器錯誤）</div>'); });
});
function obbCount(){
  /* 勾選與否一眼看得出來：勾選＝淺綠底；未勾＝明顯的灰褐底＋字色變淡（依勾選即時切換） */
  $('#obbList tbody tr[data-i]').each(function(){
    var on=$(this).find('.obb-ck').is(':checked');
    $(this).children('td').css({background:on?'#DDEFE1':'#DCCFB8', color:on?'':'#7d6a4a'});
  });
  var n=$('#obbList .obb-ck:checked').length; $('#obbSel').html('已勾選 <b>'+n+'</b> 張訂單'); }
$(document).on('change input','#obbList .obb-ck,#obbList .obb-q',obbCount);
$(document).on('click','#btnObbApply',function(){
  var items=[]; $('#obbList tbody tr').each(function(){
    var $r=$(this); if(!$r.find('.obb-ck').is(':checked')) return;
    var x=OBB.rows[$r.data('i')]; items.push({order_id:x.order_id, bom:x.bom, qty:parseInt($r.find('.obb-q').val(),10)||0});
  });
  if(!items.length){ toast('請先勾選要綁定的訂單', true); return; }
  var $b=$(this).prop('disabled',true);
  $.post(API+'?action=order_bom_bind_batch',{csrf:CSRF,items:JSON.stringify(items)},function(r){
    $b.prop('disabled',false);
    if(!r.ok || r.success===false){ toast(esc(r.message||r.error||'綁定失敗'), true); return; }
    toast(esc(r.message||'已綁定'), (r.errors||[]).length>0); closeMask('mkObBatch'); if(typeof load==='function') load(); else $('#btnQuery').click();
  },'json').fail(function(){ $b.prop('disabled',false); toast('綁定失敗（網路或伺服器錯誤）', true); });
});
$(document).on('click','.bb-ret',function(e){
  e.stopPropagation();
  var $b=$(this), $tr=$b.closest('tr'), i=+$tr.data('i'), s=BB.ships[i], on=+$b.data('on')===1, kind=String($b.data('kind')||'return');
  $tr.find('.bb-ret').prop('disabled',true);
  $.post(API+'?action=ship_mark_return',{csrf:CSRF,is_id:s.is_id,on:on?1:0,kind:kind},function(r){
    if(!r.ok || r.success===false){ $tr.find('.bb-ret').prop('disabled',false); toast(esc(r.message||r.error||'設定失敗'), true); return; }
    s.sale_kind=on?kind:''; s.returned=on; s.selectable=s.left>0 && !(s.this_bom>0);
    var $td=$b.closest('td');
    $td.find('.bb-rtag,.bb-ret,br').remove();
    if(on) $td.append(' <span class="bb-rtag" style="background:#F0A24B;color:#5a2d0c;font-weight:bold;border-radius:3px;padding:0 5px;font-size:11px;">'+(BB_LABEL[kind]||'標記')+'</span> <button type="button" class="bb-ret" data-on="0" data-kind="'+kind+'" style="'+BB_BTN+'">取消標記</button>');
    else    $td.append('<br>'+bbMarkBtns());
    bbCount(); toast(esc(r.message||'已設定'));
  },'json').fail(function(){ $tr.find('.bb-ret').prop('disabled',false); toast('設定失敗（網路或伺服器錯誤）', true); });
});
$(document).on('click','.btn-bb-sel',function(){ var b=$('#sqBindOldBar').data('boms')||[]; if(!b.length) return; BB.fromBom=false; openBomBind(b[0], b); });
function openBomBind(bom, alts){
  BB.bom = bom; BB.alts = alts||[];
  $('#bbBom').text(BB.bom);
  $('#bbSw').html(BB.alts.length>1 ? ('<span style="font-size:12.5px;">這張訂單有多張製令，切換：</span>'+BB.alts.map(function(b){
    return '<button type="button" class="bb-sw" data-bom="'+esc(b)+'" style="margin:0 3px;padding:1px 8px;'+(b===bom?'font-weight:bold;background:#F0A24B;':'')+'">'+esc(b)+'</button>'; }).join('')) : ''); $('#bbOrders').text(''); $('#bbList').html('<div style="padding:16px;color:#8a6d45;">查詢中…</div>');
  openMask('mkBomBind');
  $.post(API+'?action=bom_bind_candidates',{bom:BB.bom},function(r){
    if(!r.ok || r.error){ $('#bbList').html('<div style="padding:16px;color:#c0392b;">'+esc(r.error||'查詢失敗')+'</div>'); return; }
    BB.ships = r.ships||[];
    var oh='<table class="sq-t" style="background:#FFF7E8;"><thead><tr><th>訂單號</th><th>客戶</th><th>料號</th><th>品名規格</th><th>訂購</th><th>已出</th><th>未出</th><th>單價</th><th>金額</th><th>下單日</th><th>交期</th></tr></thead><tbody>';
    (r.order_info||[]).forEach(function(o){
      oh+='<tr><td><b>'+ooLink(o.oo)+'</b></td><td>'+esc(o.client)+'</td><td>'+esc(o.part)+'</td><td style="white-space:normal;max-width:260px;">'+esc(o.spec)+'</td><td>'+nf(o.qty)+'</td><td>'+nf(o.used)+'</td><td>'+nf(Math.max(0,o.qty-o.used))+'</td><td>'+np(o.price)+'</td><td>'+nf(Math.round(o.price*o.qty))+'</td><td>'+esc(String(o.order_date).replace(/-/g,'.'))+'</td><td>'+esc(String(o.delivery).replace(/-/g,'.'))+'</td></tr>';
    });
    $('#bbOrderInfo').html('<div style="font-weight:bold;color:#5b3a1e;margin-bottom:3px;"><i class="fa fa-file-text-o"></i> 這張製令綁定的訂單</div>'+oh+'</tbody></table>');
    $('#bbOrders').text((r.orders||[]).join('、')+'；訂單單價 '+(r.order_prices||[]).map(function(v){return np(v);}).join('、'));
    if(!BB.ships.length){ $('#bbList').html('<div style="padding:16px;color:#8a6d45;">沒有可綁定的舊出貨明細（同客戶、已綁這些訂單或同料號尚未綁訂單者）。</div>'); bbCount(); return; }
    var h='<table class="sq-t"><thead><tr><th style="width:32px;"></th><th>出貨單號</th><th>出貨日</th><th>料號</th><th>規格</th><th>備註</th><th>訂單</th><th>出貨量</th><th>出貨單價</th><th>已分配</th><th style="width:110px;">分給本製令</th></tr></thead><tbody>';
    BB.ships.forEach(function(s,i){
      if (s.kind==='ret') {   // 退貨單：淺紅底、分配量＝要從製令出貨量扣掉的件數
        var dr = !s.selectable, nr2 = s.this_bom>0 ? '已綁本製令 ×'+s.this_bom : (s.left<=0 ? '已全數分配' : '');
        h += '<tr data-i="'+i+'" data-kind="ret" style="background:#FBE0DA;'+(dr?'color:#a2916f;':'')+'"><td><input type="checkbox" class="bb-ck"'+(dr?' disabled':'')+'></td>'
          + '<td><b>'+esc(s.no)+'</b><br><span style="background:#DD5138;color:#fff;border-radius:3px;padding:0 5px;font-size:11px;line-height:16px;">退貨單</span></td><td>'+esc(String(s.date).replace(/-/g,'.'))+'</td><td>'+esc(s.part)+'</td>'
          + '<td style="max-width:240px;white-space:normal;">'+esc(s.spec||'')+'</td><td style="max-width:200px;white-space:normal;">'+esc(s.note||'')+'</td>'
          + '<td><span style="color:#8a6d45;">—</span></td><td style="color:#B8431F;font-weight:bold;">-'+nf(s.qty)+'</td><td style="white-space:nowrap;">'+np(s.price)+'</td><td>'+nf(s.alloc)+(nr2?'<br><small>'+esc(nr2)+'</small>':'')+'</td>'
          + '<td><input type="number" class="bb-q" min="1" max="'+s.left+'" value="'+s.left+'" style="width:90px;"'+(dr?' disabled':'')+' title="退貨數量（會從製令已出貨量扣除）"></td></tr>';
        return;
      }
      var dis = !s.selectable, retd = !!s.returned, rec = s.selectable && (s.fifo===undefined ? s.price_match : s.fifo), note = retd ? ('已設為'+(BB_LABEL[s.sale_kind]||'標記')) : (s.this_bom>0 ? (s.via_order?'已綁本製令（經訂單）×':'已綁本製令 ×')+s.this_bom : (s.left<=0 ? '已全數分配' : ''));
      h += '<tr data-i="'+i+'" style="'+(dis?'color:#a2916f;background:#f6f1e7;':(rec?'background:#E3F2E6;':''))+'"><td><input type="checkbox" class="bb-ck"'+(dis?' disabled':'')+'></td>'
        + '<td><b>'+esc(s.no)+'</b></td><td>'+esc(String(s.date).replace(/-/g,'.'))+'</td><td>'+esc(s.part)+'</td>'
        + '<td style="max-width:240px;white-space:normal;">'+esc(s.spec||'')+'</td><td style="max-width:200px;white-space:normal;">'+esc(s.note||'')+(retd?' <span class="bb-rtag" style="background:#F0A24B;color:#5a2d0c;font-weight:bold;border-radius:3px;padding:0 5px;font-size:11px;">'+(BB_LABEL[s.sale_kind]||'標記')+'</span>':'')+(CAN_BIND_OLD&&s.this_bom<=0&&s.alloc<=0?(retd?' ':'<br>')+(retd?'<button type="button" class="bb-ret" data-on="0" data-kind="'+esc(s.sale_kind||'return')+'" style="'+BB_BTN+'">取消標記</button>':bbMarkBtns()):'')+'</td>'
        + '<td>'+(s.order_oo?ooLink(s.order_oo):'<span style="color:#c9792a;">未綁訂單</span>')+'</td><td>'+nf(s.qty)+'</td><td style="white-space:nowrap;">'+np(s.price)+(rec?'<br><span style="background:#2E8B57;color:#fff;border-radius:3px;padding:0 5px;font-size:11px;line-height:16px;">✔ 單價相符・建議</span>':(s.price_match&&s.selectable?'<br><span style="color:#2E8B57;font-size:11px;">單價相符</span>':''))+'</td><td>'+nf(s.alloc)+(note?'<br><small>'+esc(note)+'</small>':'')+(CAN_CHAIN&&s.this_bom>0?'<br><button type="button" class="bb-unbind" data-is="'+s.is_id+'" data-oid="'+(s.via_order?s.order_id:0)+'" style="margin-top:2px;padding:0 6px;font-size:11px;border:1px solid #DD5138;background:#fff;color:#DD5138;border-radius:3px;cursor:pointer;" title="解除這張出貨單與本製令的綁定">解除綁定</button>':'')+'</td>'
        + '<td><input type="number" class="bb-q" min="1" max="'+s.left+'" value="'+s.left+'" style="width:90px;"'+(dis?' disabled':'')+'></td></tr>';
    });
    $('#bbList').html(h+'</tbody></table>'); bbCount();
  },'json').fail(function(){ $('#bbList').html('<div style="padding:16px;color:#c0392b;">查詢失敗（網路或伺服器錯誤）</div>'); });
}
$(document).on('click','.bb-unbind',function(){
  var is=$(this).data('is'), oid=parseInt($(this).data('oid'),10)||0, $b=$(this);
  if(!confirm('確定解除這張出貨單與製令 '+BB.bom+' 的綁定？'+String.fromCharCode(10)+'解除後這張製令已出貨量會減少。')) return;
  $b.prop('disabled',true);
  $.post(API+'?action=chain_unlink',(oid>0 ? {csrf:CSRF,type:'order_ship',from_id:oid,to_id:is,src_kind:'map'} : {csrf:CSRF,type:'bom_ship',from_id:BB.bom,to_id:is,src_kind:'map'}),function(r){
    if(!r.ok){ $b.prop('disabled',false); toast(esc(r.error||'解除失敗'), true); return; }
    toast(esc(r.message||'已解除')); openBomBind(BB.bom, BB.alts);
  },'json').fail(function(){ $b.prop('disabled',false); toast('解除失敗', true); });
});
$(document).on('click','.bb-sw',function(){ openBomBind(String($(this).data('bom')), BB.alts); });
function bbCount(){
  var n=0, nr=0, ship=0, alloc=0;
  $('#bbList tbody tr').each(function(){
    if(!$(this).find('.bb-ck').is(':checked')) return;
    n++; var s=BB.ships[$(this).data('i')]; if(s&&s.kind==='ret'){ ship-=Number(s.qty)||0; alloc-=parseInt($(this).find('.bb-q').val(),10)||0; return; } if(s&&s.sale_kind==='return'){ nr++; return; } ship+=Number(s&&s.qty)||0; alloc+=parseInt($(this).find('.bb-q').val(),10)||0;
  });
  $('#bbSel').html('已勾選 '+n+' 筆' + (n?'　出貨量合計 <b>'+nf(ship)+'</b>　分給本製令合計 <b>'+nf(alloc)+'</b>'+(nr?'　<small style="color:#8a6d45;">（另有「歸還」'+nr+' 筆不列入合計）</small>':''):''));
}
$(document).on('change','#bbList .bb-ck',bbCount);
$(document).on('input change','#bbList .bb-q',bbCount);
$(document).on('click','#btnBbApply',function(){
  var pairs=[]; $('#bbList tbody tr').each(function(){
    if(!$(this).find('.bb-ck').is(':checked')) return;
    var sx=BB.ships[$(this).data('i')], q=parseInt($(this).find('.bb-q').val(),10)||0;
    pairs.push(sx.kind==='ret' ? {ir_id:sx.ir_id, qty:q} : {is_id:sx.is_id, qty:q});
  });
  if(!pairs.length){ toast('請先勾選要綁定的出貨明細', true); return; }
  var force=$('#bbForce').is(':checked');
  if(!confirm(force ? ('強制綁定 '+pairs.length+' 筆出貨明細到製令 '+BB.bom+'？\n\n將不檢查數量，並視為這張製令的良品已全數出完：製令自動結案、它綁定的訂單一併結案。\n請確認出貨資料確實已出完。')
                    : ('將 '+pairs.length+' 筆舊出貨明細綁定到製令 '+BB.bom+'？\n綁定後會計入這張製令已出貨量。'))) return;
  var $b=$(this).prop('disabled',true);
  $.post(API+'?action=bom_bind_apply',{csrf:CSRF,bom:BB.bom,pairs:JSON.stringify(pairs),force:force?1:0},function(r){
    $b.prop('disabled',false);
    if(!r.ok || r.success===false){ toast(esc(r.message||r.error||'綁定失敗'), true); return; }
    toast(esc(r.message)); closeMask('mkBomBind');
    // 只有原本就是用這張製令編號在篩選（由 BOM 總覽帶入）才維持製令篩選；
    // 從料號／其他篩選條件進來綁定的，綁完保留使用者原本的篩選，不跳成製令編號
    if (BB.fromBom && String($('#kw').val()||'').trim() === BB.bom) load(function(){ openFromBom(BB.bom); }); else { sel = {}; load(); }
  },'json').fail(function(){ $b.prop('disabled',false); toast('綁定失敗（網路或伺服器錯誤）', true); });
});

/* ── 批次修改出貨單價（僅出貨管理員）────────────────────────────── */
var PB = {ok:false, d_id:0, t:null};
function pbParams(){ return {d_id:PB.d_id, date_from:$('#pbFrom').val(), date_to:$('#pbTo').val(),
  old_price:String($('#pbOld').val()).replace(/,/g,''), new_price:String($('#pbNew').val()).replace(/,/g,'')}; }
function pbReset(){ PB.ok=false; $('#btnPbApply').prop('disabled',true); }
$('#btnPriceBatch').on('click',function(){
  PB.d_id=0; $('#pbPart').val(''); $('#pbPicked').text(''); $('#pbSug').hide(); pbReset(); $('#pbMsg,#pbResult').empty(); openMask('mkPriceBatch');
});
$('#pbPart').on('input',function(){
  PB.d_id=0; $('#pbPicked').text(''); pbReset();
  var kw=$.trim($(this).val()); clearTimeout(PB.t);
  if(!kw){ $('#pbSug').hide(); return; }
  PB.t=setTimeout(function(){
    $.post(API+'?action=price_part_search',{kw:kw},function(r){
      if(!r.ok) return;
      var h=''; (r.parts||[]).forEach(function(p){ h+='<div class="pb-opt" data-id="'+p.d_id+'" data-part="'+esc(p.part)+'" data-client="'+esc(p.client||'')+'" style="padding:5px 10px;cursor:pointer;border-bottom:1px solid #f0e4d0;white-space:nowrap;"><b>'+esc(p.part)+'</b>　'+esc(p.Drawing_No||'')+'　<span style="color:#8a5a1c;">'+esc(p.client||'（無客戶）')+'</span>　<span style="color:#aaa;">#'+p.d_id+'</span></div>'; });
      $('#pbSug').html(h||'<div style="padding:8px 10px;color:#999;">查無符合的料號</div>').show();
    },'json');
  },250);
});
$(document).on('click','.pb-opt',function(){
  PB.d_id=parseInt($(this).data('id'),10)||0; $('#pbPart').val($(this).data('part'));
  $('#pbPicked').text('客戶：'+($(this).data('client')||'（無客戶）')+'　（料號主檔 #'+PB.d_id+'）'); $('#pbSug').hide(); pbReset();
});
$('#pbFrom,#pbTo,#pbOld,#pbNew').on('input change',pbReset);
$('#btnPbPreview').on('click',function(){
  $('#pbMsg').text(''); $('#pbResult').empty(); PB.ok=false; $('#btnPbApply').prop('disabled',true);
  $.post(API+'?action=price_batch_preview',pbParams(),function(r){
    if(!r.ok){ $('#pbMsg').text(r.error||'預覽失敗'); return; }
    var h='<div style="margin-bottom:6px;">期間內該料號共 <b>'+r.scope+'</b> 筆出貨明細；單價為 <b>'+np(r.old_price)+'</b> 的有 <b style="color:#b4412c;">'+r.count+'</b> 筆（將改為 <b>'+np(r.new_price)+'</b>），其餘 <b>'+r.other+'</b> 筆單價不同、不會修改。</div>';
    if(r.count){ h+='<table class="sq-t"><thead><tr><th>出貨單號</th><th>出貨日</th><th>客戶</th><th>數量</th><th>單價</th><th></th><th>修改後</th></tr></thead><tbody>';
      r.rows.forEach(function(x){ h+='<tr><td>'+esc(x.IS_number)+'</td><td>'+esc(x.d)+'</td><td>'+esc(x.Client_name)+'</td><td class="r">'+nf(x.Qty)+'</td><td class="r">'+np(x.Unit_price)+'</td><td>→</td><td class="r"><b>'+np(r.new_price)+'</b></td></tr>'; });
      h+='</tbody></table>'; PB.ok=true; $('#btnPbApply').prop('disabled',false); }
    $('#pbResult').html(h);
  },'json').fail(function(x){ var m='預覽失敗'; try{m=JSON.parse(x.responseText).error||m;}catch(e){} $('#pbMsg').text(m); });
});
$('#btnPbApply').on('click',function(){
  if(!PB.ok) return;
  if(!confirm('確定要依預覽的明細批次修改單價嗎？\n修改後會留下稽核紀錄；單價不是原單價的明細不受影響。')) return;
  var $b=$(this).prop('disabled',true), d=pbParams(); d.csrf=CSRF;
  $.post(API+'?action=price_batch_apply',d,function(r){
    if(!r.ok){ $b.prop('disabled',false); $('#pbMsg').text(r.error||'修改失敗'); return; }
    PB.ok=false; $('#pbResult').empty(); $('#pbMsg').css('color','#2e7d32').text(r.message); load();
  },'json').fail(function(x){ $b.prop('disabled',false); var m='修改失敗'; try{m=JSON.parse(x.responseText).error||m;}catch(e){} $('#pbMsg').text(m); });
});

function openFromBom(bomNo){
  $('#kw').val(bomNo);
  $('#onlyReady').prop('checked', false);
  $('#dFrom,#dTo').val('');
  page = 1;
  load(function(){
    var n = 0, zero = [], left = null;   // left＝這張製令整張還能出多少（done−shipped），多張訂單共用，累計不可超過
    rows.forEach(function(r, i){
      var b = (r.boms||[]).filter(function(x){ return String(x.bom) === bomNo; })[0];
      if (!b) return;
      if (!window.SQ_PRE_PART && r.d_id) window.SQ_PRE_PART = String(r.d_id);   // 「舊資料訂單回填」打開時自動帶入這張製令的料號
      if (left === null) left = Math.max(0, (Number(b.done)||0) - (Number(b.shipped)||0));
      var q = Math.min(Number(b.avail)||0, Number(r.remain_qty)||0, left);
      if (q > 0 && CAN_EDIT) left -= q;
      if (q > 0 && CAN_EDIT) { pick(i, true, q); n++; }
      else {   // 訂單還沒出完、但系統判定這張製令可出 0：不猜數量，標出來並寫原因，讓使用者自己確認後勾選填寫
        zero.push((r.order_oo||'') + (r.ready_note ? '（' + r.ready_note + '）' : ''));
        $('#tbody tr[data-i="'+i+'"]').css('outline', '2px solid #F0A24B');
      }
    });
    $('#sqFromBom').remove();
    if (n > 0 || zero.length) {
      $('#tbody').closest('table').before('<div id="sqFromBom" style="background:#F7E0BD;border:1px solid #F0A24B;border-radius:6px;padding:6px 10px;margin:6px 0;font-size:12px;color:#6b4a1f;">'
        + '<i class="fa fa-info-circle"></i> 由 BOM總覽帶入製令 <b>'+esc(bomNo)+'</b>：'
        + (n > 0 ? '已自動勾選 '+n+' 張綁定訂單並帶入這張製令可出的數量，確認無誤後按下方出貨。' : '')
        + (zero.length ? (n > 0 ? '另有' : '') + '綁定訂單 <b>'+esc(zero.join('、'))+'</b> 系統判定這張製令目前可出 0，未自動帶入數量（橘框標示），請確認後自行勾選並填寫本次出貨數量。' : '')
        + (CAN_EDIT ? '' : '（您沒有出貨登錄權限，只能檢視）') + bbBtn(bomNo) + '</div>');
      return;
    }
    // 沒有可出的量：列出已綁這張製令的出貨單
    $('#rcFrom').val('2000-01-01'); $('#rcTo').val(new Date().toISOString().slice(0,10));
    $('#rcKw').val(bomNo);
    $('#rcFromAudit').remove();
    $('#rcList').before('<div id="rcFromAudit" style="background:#F7E0BD;border:1px solid #F0A24B;border-radius:6px;padding:6px 10px;margin-bottom:6px;font-size:12px;color:#6b4a1f;">'
      + '<i class="fa fa-info-circle"></i> 由 BOM總覽帶入製令 <b>'+esc(bomNo)+'</b>：這張製令目前沒有可出貨的數量'
      + (rows.length ? '' : '（綁定的訂單都已出完）') + '，以下是已綁定這張製令的出貨單。' + bbBtn(bomNo) + '</div>');
    openMask('mkRecent');
    loadRecent();
  });
}

/* ══════════════════════════════════════════════════════════
 * 待出貨清單
 * ══════════════════════════════════════════════════════════ */
function filters(){
  return {
    kw:            $('#kw').val(),
    client_id:     $('#clientSel').val(),
    date_from:     $('#dFrom').val(),
    date_to:       $('#dTo').val(),
    only_ready:    $('#onlyReady').is(':checked') ? 1 : 0,
    include_paused:$('#incPaused').is(':checked') ? 1 : 0,
    sort:          sortBy,
    dir:           sortDir,
    per_page:      perPage,
    page:          page
  };
}

/* 表頭排序：同欄再點一次切換升／降冪，第三次回到預設排序 */
$(document).on('click','#tbl thead th.sortable',function(){
  var k=$(this).data('sort');
  if(sortBy!==k){ sortBy=k; sortDir='asc'; }
  else if(sortDir==='asc'){ sortDir='desc'; }
  else { sortBy=''; sortDir='asc'; }
  $('#tbl thead th.sortable').removeClass('asc desc');
  if(sortBy) $(this).addClass(sortDir);
  page=1; load();
});

function load(cb){
  $('#tbody').html('<tr><td colspan="14" style="padding:22px;color:#8a6d45;">查詢中…</td></tr>');
  $.post(API+'?action=pending', filters(), function(r){
    if(!r.ok){ toast(esc(r.error||'查詢失敗'), true); return; }
    rows  = r.rows||[];
    total = r.total||0;
    var s = r.summary||{};
    $('#stOrders').text(nf(s.orders));
    $('#stRemain').text(nf(s.remain));
    $('#stReady').text(nf(s.ready));
    $('#stAmount').text(nf(Math.round(s.amount||0)));
    render();
    renderPager();
    if (typeof cb === 'function') cb();
  }, 'json').fail(function(){ toast('查詢失敗（網路或伺服器錯誤）', true); });
}

function render(){
  if(!rows.length){
    $('#tbody').html('<tr><td colspan="14" style="padding:22px;color:#8a6d45;">'
      + '查無符合條件的待出貨資料。可取消勾選「只顯示可出貨」看全部未出完的訂單。</td></tr>');
    return;
  }
  var h='';
  rows.forEach(function(r,i){
    var s   = sel[r.order_id];
    var qty = s ? s.qty : '';
    var pausedTag = (r.order_status===6) ? ' <span class="pill p-pause">暫停</span>' : '';
    /* 可出 0 的原因由後端判定（無製令／無完工／製令已出完）——
       一律寫「無完工」會讓「製令明明做完了、只是被別張出貨吃掉」看起來像系統壞掉。 */
    var readyTag  = r.ready_note ? ' <span class="pill p-none">'+esc(r.ready_note)+'</span>' : '';
    if (r.tool_hold>0) readyTag += ' <span class="pill" style="background:#F7E0BD;color:#5b3a1e;border:1px solid #D8BE93;" title="刀具詢價已到貨，已預留給這張訂單、尚未開出貨單的數量">刀具已到貨 '+nf(r.tool_hold)+'</span>';
    var descTxt   = r.desc_full || r.specification || '';
    h+='<tr data-i="'+i+'" data-oid="'+r.order_id+'" class="'+(s?'on ':'')+(r.ready_qty>0?'':'noready')+'">'
      +'<td><input type="checkbox" class="ck"'+(s?' checked':'')+'></td>'
      +'<td class="l">'+ooLink(r.order_oo)+pausedTag+(+r.prepaid>0?' <span class="pill" style="background:#EAF1DA;color:#3f5a1c;border:1px solid #B7CC8C;" title="預收貨款傳票 '+esc(r.prepaid_nos||'')+'">已預收 '+nf(r.prepaid)+'</span>':'')+'</td>'
      +'<td class="l">'+esc(r.client_display)+(+r.overpaid>0?' <span class="pill" style="background:#FFF3D1;color:#7a4a12;border:1px solid #E4C98A;" title="該客戶有收款單尚未沖帳的溢繳款">溢繳 '+nf(r.overpaid)+'</span>':'')+'</td>'
      +'<td class="l">'+esc(r.d_id)+(r.unbound_ship_cnt>0?' <i class="fa fa-file-text-o ub-ship" data-bom="'+esc(((r.boms||[])[0]||{}).bom||'')+'" title="此料號有 '+r.unbound_ship_cnt+' 筆舊出貨單尚未綁訂單'+(CAN_BIND_OLD?'（點一下可綁定）':'')+'" style="color:#c9792a;cursor:pointer;"></i>':'')+'</td>'
      +'<td class="l" title="'+esc(descTxt)+'" style="max-width:340px;overflow:hidden;text-overflow:ellipsis;">'
        + esc(descTxt.length>46 ? descTxt.substr(0,46)+'…' : descTxt)+'</td>'
      +'<td class="r">'+nf(r.order_qty)+'</td>'
      +'<td class="r">'+nf(r.shipped_qty)+(r.shipped_qty>0?'<br><button type="button" class="btn-sb" data-oid="'+r.order_id+'" title="看這張訂單綁了哪些出貨單，綁錯了可改量、解除或改綁到同料號的其他訂單" style="margin-top:2px;padding:0 6px;font-size:11px;line-height:18px;border:1px solid #c9792a;background:#fff;color:#8A5A2B;border-radius:3px;cursor:pointer;white-space:nowrap;"><i class="fa fa-pencil"></i> 出貨綁定</button>':'')+'</td>'
      +'<td class="r"><b>'+nf(r.remain_qty)+'</b></td>'
      +'<td class="r" style="color:'+(r.ready_qty>0?'#8A5A2B':'#a08a6a')+';"><b>'+nf(r.ready_qty)+'</b>'+readyTag+'</td>'
      +'<td><input type="number" class="qty-in" value="'+qty+'" min="0" max="'+r.remain_qty+'"'
        + (CAN_EDIT?'':' disabled')+'></td>'
      +'<td class="r">'+np(r.unit_price)+'</td>'
      +'<td class="r amt">'+(s?nf(Math.round(s.qty*r.unit_price)):'')+'</td>'
      +'<td>'+esc(r.delivery_date||'—')+'</td>'
      +'<td>'+(r.ship_src
          ? '<span class="pill" style="background:#F0A24B;color:#4a2c0a;" title="這張訂單不經製令（外購現成品／現貨收費），可出量＝未出量">'+esc(r.ship_src_label)+'・免製令</span>'
            + (CAN_BIND_BOM?'<br><button type="button" class="btn-src" data-oid="'+r.order_id+'" data-src="" title="取消免製令標記，回到要有製令才算可出" style="margin-top:3px;padding:0 7px;font-size:11px;line-height:18px;border:1px solid #c9792a;background:#fff;color:#8A5A2B;border-radius:3px;cursor:pointer;">取消</button>':'')
          : r.bom_count
          ? '<span class="bom-cell">'+r.bom_count+' 張 '+prioPill((r.boms[0]||{}).priority)+'</span>'
            + (r.proc_brief ? '<br><span class="proc-brief" title="未完工製令的目前製程；點製令欄可看每一張的完整狀態">'
                              + esc(r.proc_brief)+'</span>' : '')
            + (CAN_BIND_BOM?'<br><button type="button" class="btn-ob btn-ob-edit" data-oid="'+r.order_id+'" title="綁錯了？看這張訂單目前綁的製令，可解除後重新綁定" style="margin-top:3px;padding:0 7px;font-size:11px;line-height:18px;border:1px solid #c9792a;background:#fff;color:#8A5A2B;border-radius:3px;cursor:pointer;"><i class="fa fa-pencil"></i> 改綁</button>':'')
          : '<span class="pill p-none">無</span>'+(CAN_BIND_BOM?'<br><button type="button" class="btn-ob" data-oid="'+r.order_id+'" title="這張訂單還沒有製令：列出同客戶同料號的製令，依建議綁定" style="margin-top:3px;padding:0 7px;font-size:11px;line-height:18px;border:1px solid #c9792a;background:#FFF1DA;color:#8A5A2B;border-radius:3px;cursor:pointer;"><i class="fa fa-link"></i> 綁製令</button>'
            +'<br><button type="button" class="btn-src" data-oid="'+r.order_id+'" data-src="buy" title="外購現成品：不需製令，可出量＝未出量" style="margin-top:3px;padding:0 7px;font-size:11px;line-height:18px;border:1px solid #c9792a;background:#fff;color:#8A5A2B;border-radius:3px;cursor:pointer;">外購</button> '
            +'<button type="button" class="btn-src" data-oid="'+r.order_id+'" data-src="stock" title="現有庫存、向客戶收費：不需製令，可出量＝未出量" style="margin-top:3px;padding:0 7px;font-size:11px;line-height:18px;border:1px solid #c9792a;background:#fff;color:#8A5A2B;border-radius:3px;cursor:pointer;">現貨</button>':''))+'</td>'
      +'</tr>';
  });
  $('#tbody').html(h);
  bindInputRules($('#tbody'));
  updateDock();
  if(cur>=rows.length) cur=rows.length-1;
  paintCur();
}

function renderPager(){
  var pages = Math.max(1, Math.ceil(total/perPage));
  if(page>pages){ page=pages; }
  var from = total? (page-1)*perPage+1 : 0;
  var to   = Math.min(page*perPage, total);
  $('#pgInfo').text('顯示 '+from+'–'+to+'，共 '+nf(total)+' 筆');
  if(pages<=1 && total<=10){ $('#pgBtns').html(''); return; }
  var h='<button data-p="1" '+(page===1?'disabled':'')+'>«</button>'
      + '<button data-p="'+(page-1)+'" '+(page===1?'disabled':'')+'>‹</button>';
  var st=Math.max(1,page-2), en=Math.min(pages,st+4); st=Math.max(1,en-4);
  for(var p=st;p<=en;p++) h+='<button data-p="'+p+'" class="'+(p===page?'on':'')+'">'+p+'</button>';
  h+='<button data-p="'+(page+1)+'" '+(page===pages?'disabled':'')+'>›</button>'
   + '<button data-p="'+pages+'" '+(page===pages?'disabled':'')+'>»</button>';
  $('#pgBtns').html(h);
}
$(document).on('click','#pgBtns button',function(){
  var p=parseInt($(this).data('p'),10); if(p>=1){ page=p; load(); }
});
$('#perPage').on('change',function(){ perPage=parseInt(this.value,10)||20; page=1; load(); });

/* ── 勾選／數量 ───────────────────────────────────────────── */
function pick(i, on, qty){
  var r = rows[i]; if(!r) return;
  if(on){
    var q = (qty!=null && qty!=='') ? parseInt(qty,10) : (r.ready_qty>0 ? r.ready_qty : r.remain_qty);
    if(!(q>0)) q = r.remain_qty;
    sel[r.order_id] = {qty:q, row:r};
  } else {
    delete sel[r.order_id];
  }
  var $tr=$('#tbody tr[data-i="'+i+'"]');
  $tr.toggleClass('on', !!on);
  $tr.find('.ck').prop('checked', !!on);
  $tr.find('.qty-in').val(on ? sel[r.order_id].qty : '');
  $tr.find('.amt').text(on ? nf(Math.round(sel[r.order_id].qty*r.unit_price)) : '');
  updateDock();
}

$(document).on('change','#tbody .ck',function(){
  pick(parseInt($(this).closest('tr').data('i'),10), this.checked);
});
$(document).on('click','#tbody td',function(e){
  if($(e.target).is('input,.bom-cell')) return;
  cur = parseInt($(this).closest('tr').data('i'),10); paintCur();
});
$(document).on('input','#tbody .qty-in',function(){
  var $tr=$(this).closest('tr'), i=parseInt($tr.data('i'),10), r=rows[i];
  var q=parseInt(this.value,10);
  $(this).toggleClass('over', q>r.remain_qty);
  if(q>0) pick(i,true,q); else pick(i,false);
  $tr.find('.qty-in').focus();
});
/* Enter 跳下一列同欄；↑↓ 切換上下列同欄 */
$(document).on('keydown','#tbody .qty-in',function(e){
  var $tr=$(this).closest('tr'), i=parseInt($tr.data('i'),10);
  if(e.key==='Enter' && !e.ctrlKey){ e.preventDefault(); focusQty(i+1); }
  else if(e.key==='ArrowDown'){ e.preventDefault(); focusQty(i+1); }
  else if(e.key==='ArrowUp'){ e.preventDefault(); focusQty(i-1); }
});
function focusQty(i){
  if(i<0||i>=rows.length) return;
  cur=i; paintCur();
  $('#tbody tr[data-i="'+i+'"] .qty-in').focus();
}

$('#chkAll').on('change',function(){
  var on=this.checked;
  rows.forEach(function(r,i){ pick(i,on); });
});
$('#btnClear').on('click',function(){ sel={}; render(); });

function updateDock(){
  var cnt=0, qty=0, amt=0, groups={};
  Object.keys(sel).forEach(function(k){
    var s=sel[k]; cnt++; qty+=s.qty; amt+=s.qty*s.row.unit_price;
    groups[(s.row.client_id||'')+'|'+s.row.client_name]=1;
  });
  var g=Object.keys(groups).length;
  $('#stSelCnt,#dkCnt').text(nf(cnt));
  $('#stSelQty,#dkQty').text(nf(qty));
  $('#stSelAmt,#dkAmt').text(nf(Math.round(amt)));
  $('#dkGroups').text(g? '將建立 '+g+' 張出貨單（依客戶分開）':'');
  $('#dock').css('display', cnt?'flex':'none');
  bbProbe();
  $('#chkAll').prop('checked', rows.length>0 && rows.every(function(r){ return !!sel[r.order_id]; }));
}

/* ── 製令明細展開 ─────────────────────────────────────────── */
/* 「目前製程」欄：已完工的製令不必標（它不是卡住的原因），未完工的才標走到哪一關。
   顯示文字由後端 sq_progress_label() 組好（清單／明細／CSV 共用同一份說法），
   這裡只負責排版、狀態小籤與提示文字。 */
function procCell(b){
  if(!b.undone) return '<span style="color:#a08a6a;">已完工</span>';
  var p=b.progress;
  if(!p) return '<span class="pill p-none" title="這張製令在 bom_ing 裡沒有製程資料，請生管確認">無製程資料</span>';
  var txt = '<span class="proc-txt" title="'+esc(b.proc_full||'')+'">'
          + (p.started
              ? esc(p.process||'（未知製程）')+'<span class="proc-step">'+p.step+'/'+p.total+'</span>'
                + '<span class="proc-st">'+esc(p.state_txt||'')+'</span>'
              : '尚未開工<span class="proc-st">共 '+p.total+' 關</span>')
          + '</span>';
  if(!p.started && p.process) txt += '<span class="proc-next">第一關：'+esc(p.process)+'</span>';
  else if(p.next)             txt += '<span class="proc-next">下一關：'+esc(p.next)+'</span>';
  return txt;
}
/* 報廢品歸還（第一關非 170 材料的製令）：scrapSel 以「訂單|製令」為鍵，記下要歸還的件數 */
var scrapSel = {};
function scrapCell(r, b){
  if(!b.scrap_elig) return '<span style="color:#a08a6a;" title="第一關是 170 材料，報廢品不退客戶">—</span>';
  var k=r.order_id+'|'+b.bom, cur=scrapSel[k] ? scrapSel[k].qty : '';
  var info='報廢 '+nf(b.scrap)+'／已還 '+nf(b.scrap_ret);
  if(b.scrap_avail<=0) return '<span style="color:#8a6d45;font-size:11.5px;">'+info+'</span>';
  return '<span style="font-size:11.5px;color:#8a6d45;">'+info+'　可退 <b style="color:#B5651D;">'+nf(b.scrap_avail)+'</b></span> '
    +(CAN_EDIT?'<input type="number" min="0" max="'+b.scrap_avail+'" class="sc-in" data-oid="'+r.order_id+'" data-bom="'+esc(b.bom)+'" '
      +'data-max="'+b.scrap_avail+'" value="'+esc(cur)+'" style="width:64px;" placeholder="件數">':'');
}
$(document).on('input change','.sc-in',function(){
  var $i=$(this), oid=$i.data('oid'), bom=String($i.data('bom')), max=Number($i.data('max'))||0, v=parseInt($i.val(),10)||0;
  var row=null; rows.forEach(function(r){ if(String(r.order_id)===String(oid)) row=r; });
  if(v>max){ v=max; $i.val(max); toast('報廢品可退只剩 '+max+' 件', true); }
  var k=oid+'|'+bom;
  if(v>0 && row) scrapSel[k]={row:row, bom:bom, qty:v}; else delete scrapSel[k];
});
$(document).on('click','.bom-cell',function(){
  var $tr=$(this).closest('tr'), i=parseInt($tr.data('i'),10), r=rows[i];
  var $nx=$tr.next('.bom-row');
  if($nx.length){ $nx.remove(); return; }
  var h='<table><tr><th>製令</th><th>製令量</th><th>分配</th><th>完工</th><th>已出</th><th>可出</th>'
      + '<th title="第一關不是 170 材料（客供料）的製令，報廢品要還給客戶；填數量後和良品一起按「確認出貨」，會另開一筆單價 0 的報廢品歸還明細">報廢品歸還</th>'
      + '<th>目前製程</th><th>交期</th><th>備註</th></tr>';
  (r.boms||[]).forEach(function(b){
    h+='<tr><td><b>'+esc(b.bom)+'</b> '+prioPill(b.priority)+(b.closed?' <span class="pill p-normal">ERP結案</span>':'')+'</td>'
      +'<td>'+nf(b.bom_qty)+'</td><td>'+nf(b.allocated)+'</td><td>'+nf(b.done)+'</td>'
      +'<td>'+nf(b.shipped)+'</td><td><b style="color:#8A5A2B;">'+nf(b.avail)+'</b></td>'
      +'<td>'+scrapCell(r,b)+'</td>'
      +'<td>'+procCell(b)+'</td>'
      +'<td>'+esc(b.delivery||'—')+'</td><td>'+esc((b.bom_ps||'').substr(0,26))+'</td></tr>';
  });
  h+='</table>';
  $tr.after('<tr class="bom-row"><td colspan="14" class="bom-detail">'+h+'</td></tr>');
});

/* ── 鍵盤流 ───────────────────────────────────────────────── */
function paintCur(){
  $('#tbody tr').removeClass('cur');
  if(cur>=0) $('#tbody tr[data-i="'+cur+'"]').addClass('cur')
    .each(function(){ if(this.scrollIntoView) this.scrollIntoView({block:'nearest'}); });
}
$(document).on('keydown', function(e){
  var tag=(e.target.tagName||'').toLowerCase();
  var inField = (tag==='input'||tag==='select'||tag==='textarea');

  if(e.key==='/' && !inField){ e.preventDefault(); $('#kw').focus(); return; }
  if(e.ctrlKey && e.key==='Enter'){ e.preventDefault(); doShip(); return; }
  if($('.sq-mask.show').length) return;

  if(!inField || e.target.id==='kw'){
    if(e.key==='ArrowDown'){ e.preventDefault(); cur=Math.min(rows.length-1,cur+1); paintCur(); }
    else if(e.key==='ArrowUp'){ e.preventDefault(); cur=Math.max(0,cur-1); paintCur(); }
  }
  if(!inField && e.key===' ' && cur>=0){
    e.preventDefault();
    pick(cur, !sel[rows[cur].order_id]);
  }
  /* 直接打數字 → 進該列出貨量欄 */
  if(!inField && cur>=0 && /^[0-9]$/.test(e.key)){
    var $q=$('#tbody tr[data-i="'+cur+'"] .qty-in');
    if($q.length && !$q.prop('disabled')){ $q.val(e.key).focus().trigger('input'); e.preventDefault(); }
  }
});
$('#kw').on('keydown',function(e){
  if(e.key==='Enter'){ e.preventDefault(); page=1; load(); cur=0; }
});
$('#btnSearch').on('click',function(){ page=1; load(); });
$('#clientSel,#onlyReady,#incPaused').on('change',function(){ page=1; load(); });
$('#dFrom,#dTo').on('change',function(){ page=1; load(); });

/* ══════════════════════════════════════════════════════════
 * 建立出貨單
 * ══════════════════════════════════════════════════════════ */
function doShip(){
  if(!CAN_EDIT){ toast('無出貨登錄權限', true); return; }
  var keys=Object.keys(sel), scKeys=Object.keys(scrapSel);
  if(!keys.length && !scKeys.length){ toast('請先勾選要出貨的項目（或在製令明細填報廢品歸還數量）', true); return; }
  if(!$('#shipDate').val()){ toast('請選擇出貨日期', true); return; }

  var groups={}, warn=[];
  keys.forEach(function(k){
    var s=sel[k], r=s.row;
    if(s.qty>r.remain_qty) warn.push(r.order_oo+'：出貨量 '+s.qty+' 超過未出量 '+r.remain_qty);
    else if(s.qty>r.ready_qty) warn.push(r.order_oo+'：出貨量 '+s.qty+' 超過目前可出量 '+r.ready_qty+'（製令尚未完工）');
    var gk=(r.client_id||'')+'|'+r.client_name;
    (groups[gk]=groups[gk]||{name:r.client_display, items:[]}).items.push(s);
  });
  scKeys.forEach(function(k){
    var c=scrapSel[k], r=c.row, gk=(r.client_id||'')+'|'+r.client_name;
    (groups[gk]=groups[gk]||{name:r.client_display, items:[]}).items.push({row:r, qty:c.qty, note:'報廢品歸還', scrap:true, bom:c.bom});
  });

  var h='<div style="font-size:13px;color:#5b3a1e;margin-bottom:8px;">出貨日期 <b>'+esc($('#shipDate').val())
      +'</b>，將建立 <b>'+Object.keys(groups).length+'</b> 張出貨單：</div>';
  Object.keys(groups).forEach(function(gk){
    var g=groups[gk], sub=0, q=0;
    h+='<div style="border:1px solid #E8D5B5;border-radius:6px;margin-bottom:8px;">'
      +'<div style="background:#F7E0BD;padding:5px 10px;font-weight:bold;color:#5b3a1e;">'+esc(g.name)+'</div>'
      +'<table class="sq-t" style="font-size:12.5px;"><tr><th>訂單</th><th>料號</th><th>數量</th><th>單價</th><th>金額</th><th>製令分配</th><th style="width:170px;">備註</th></tr>';
    g.items.forEach(function(s){
      var r=s.row;
      if(s.scrap){   // 報廢品歸還：不掛訂單、單價 0，另開一筆明細
        q+=s.qty;
        h+='<tr style="background:#FBEBE4;"><td><b style="color:#B42318;">報廢品歸還</b></td><td class="l">'+esc(r.d_id)+'</td>'
          +'<td class="r">'+nf(s.qty)+'</td><td class="r">0</td><td class="r">0</td>'
          +'<td class="l" style="font-size:11.5px;">'+esc(s.bom)+'×'+s.qty+'</td>'
          +'<td><input type="text" class="note-in cf-note" data-scrap="'+esc(r.order_id+'|'+s.bom)+'" maxlength="100" value="'+esc(s.note||'')+'"></td></tr>';
        return;
      }
      var a=s.qty*r.unit_price; sub+=a; q+=s.qty;
      var alloc=allocate(r, s.qty);
      h+='<tr><td>'+esc(r.order_oo||'—')+'</td><td class="l">'+esc(r.d_id)+'</td>'
        +'<td class="r">'+nf(s.qty)+'</td><td class="r">'+np(r.unit_price)+'</td>'
        +'<td class="r">'+nf(Math.round(a))+'</td>'
        +'<td class="l" style="font-size:11.5px;">'
        +(alloc.length? alloc.map(function(x){return esc(x.bom)+'×'+x.qty;}).join('　') : '<span style="color:#a08a6a;">無製令可扣</span>')
        +'</td>'
        +'<td><input type="text" class="note-in cf-note" data-oid="'+r.order_id+'" maxlength="100" '
        +'value="'+esc(s.note||'')+'" placeholder="出貨單上要印的備註"></td></tr>';
    });
    h+='<tr style="background:#FFF7E8;font-weight:bold;"><td colspan="2">小計</td><td class="r">'+nf(q)
      +'</td><td></td><td class="r">'+nf(Math.round(sub))+'</td><td colspan="2"></td></tr></table></div>';
  });
  if(warn.length){
    h+='<div style="border-left:5px solid #DD5138;background:#FBE3DC;color:#7a2c17;padding:9px 12px;'
      +'border-radius:4px;font-size:13px;"><b>請確認：</b><br>'+warn.map(esc).join('<br>')+'</div>';
  }
  h+='<div class="sq-hint">建立後仍可到「近期出貨單 → 明細」隨時修改備註。</div>';
  $('#cfBody').html(h);
  bindInputRules($('#cfBody'));
  openMask('mkConfirm');
}

/* 備註打字當下就記回 sel：等到按下「建立」才讀 DOM，重新渲染過就會掉字 */
$(document).on('input','#cfBody .cf-note',function(){
  var sk=$(this).attr('data-scrap');
  if(sk){ if(scrapSel[sk]) scrapSel[sk].note=this.value; return; }
  var s=sel[$(this).data('oid')]; if(s) s.note=this.value;
});

/* 前端預覽用的 FIFO 分配（實際仍由後端重算，以資料庫當下狀態為準） */
function allocate(r, qty){
  var out=[], left=qty;
  (r.boms||[]).forEach(function(b){
    if(left<=0) return;
    var can=b.avail; if(can<=0) return;
    var take=Math.min(can,left);
    out.push({bom:b.bom, qty:take}); left-=take;
  });
  return out;
}

$('#btnShipGo').on('click',function(){
  var $b=$(this).prop('disabled',true).html('<i class="fa fa-spinner fa-spin"></i> 建立中…');
  var items=[];
  Object.keys(sel).forEach(function(k){
    var s=sel[k], r=s.row;
    items.push({
      order_id:     r.order_id,
      d_setting_id: r.d_setting_id,
      product_id:   r.d_id,
      specification:r.specification,
      client_id:    r.client_id,
      client_name:  r.client_name,
      qty:          s.qty,
      unit_price:   r.unit_price,
      note:         s.note || '',
      boms:         allocate(r, s.qty)
    });
  });
  Object.keys(scrapSel).forEach(function(k){   // 報廢品歸還：不掛訂單、單價 0（後端再驗上限）
    var c=scrapSel[k], r=c.row;
    items.push({
      scrap_return: 1, order_id: null, d_setting_id: r.d_setting_id, product_id: r.d_id, specification: r.specification,
      client_id: r.client_id, client_name: r.client_name, qty: c.qty, unit_price: 0,
      note: c.note || '報廢品歸還', boms: [{bom:c.bom, qty:c.qty}]
    });
  });
  $.post(API+'?action=create', {
    csrf: CSRF, ship_date: $('#shipDate').val(), items: JSON.stringify(items)
  }, function(res){
    $b.prop('disabled',false).html('<i class="fa fa-check"></i> 確認建立出貨單');
    if(!res.ok){ toast(esc(res.error||'建立失敗'), true); return; }
    closeMask('mkConfirm');
    var nos=Object.keys(res.shipments||{});
    toast('<b>'+esc(res.message)+'</b><br>單號：'+nos.map(esc).join('、'));
    if(res.errors && res.errors.length) toast(res.errors.map(esc).join('<br>'), true);
    sel={}; scrapSel={}; load();
    /* 建立完直接跳出列印畫面（使用者要求）。一次建了好幾張時逐張各自開視窗排隊，
       不合併成一份（ai-rules/16 第三之五節），並稍微錯開避免瀏覽器把後面的當成彈出視窗擋掉。 */
    nos.forEach(function(no,i){ setTimeout(function(){ printShipNote(no); }, i*700); });
  },'json').fail(function(x){
    $b.prop('disabled',false).html('<i class="fa fa-check"></i> 確認建立出貨單');
    var m='建立失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){}
    toast(esc(m), true);
  });
});
$('#btnShip').on('click', doShip);

/* ══════════════════════════════════════════════════════════
 * 使用說明（鐵律7）／ AS 文件編號綁定（ai-rules/16 第一之三節）
 * ══════════════════════════════════════════════════════════ */
$('#btnPageHelp').on('click',function(){ openMask('helpUseMask'); });

function paintAsDoc(doc){
  AS_LABEL = doc ? ((doc.doc_no||'') + (doc.doc_name ? (' ' + doc.doc_name) : '')) : '';
  $('#asdocShow').text(doc ? (doc.doc_no||'') : '尚未綁定');
}

$('#btnAsPick').on('click',function(){
  if(!window.EGAsDoc){ toast('AS 文件選擇器未載入', true); return; }
  EGAsDoc.open({docs:AS_DOCS, current:AS_CUR, title:'出貨單的 AS 文件編號綁定',
    onSave:function(id, doc){
      $.post(API+'?action=asdoc_save',{csrf:CSRF, as_doc_id:id},function(r){
        if(!r.ok){ toast(esc(r.error||'設定失敗'), true); return; }
        AS_CUR=id; paintAsDoc(r.asdoc); toast(esc(r.message));
      },'json').fail(function(){ toast('設定失敗', true); });
    }});
});

/* ══════════════════════════════════════════════════════════
 * 匯出（後端對全部符合條件的資料計算，不用前端當頁）
 * ══════════════════════════════════════════════════════════ */
$('#btnCsv').on('click',function(){
  var f=filters(); delete f.page; delete f.per_page;
  var q=Object.keys(f).map(function(k){ return k+'='+encodeURIComponent(f[k]); }).join('&');
  window.location = API+'?action=export&'+q;
});
$('#btnPdf').on('click',function(){ window.print(); });

/* ══════════════════════════════════════════════════════════
 * 近期出貨單 / 送貨單
 * ══════════════════════════════════════════════════════════ */
$('#btnRecent').on('click',function(){ openMask('mkRecent'); loadRecent(); });
$('#btnRcGo').on('click', loadRecent);
$('#rcKw').on('keydown',function(e){ if(e.key==='Enter'){ e.preventDefault(); loadRecent(); } });

function loadRecent(){
  $('#rcList').html('<div style="padding:14px;color:#8a6d45;">查詢中…</div>');
  $.post(API+'?action=recent', {kw:$('#rcKw').val(), date_from:$('#rcFrom').val(), date_to:$('#rcTo').val()},
  function(r){
    if(!r.ok){ toast(esc(r.error||'查詢失敗'), true); return; }
    if(!r.rows.length){ $('#rcList').html('<div style="padding:14px;color:#8a6d45;">此區間沒有出貨單。</div>'); return; }
    var h='<table class="sq-t"><thead><tr><th>出貨單號</th><th>出貨日</th><th>客戶</th>'
        +'<th>明細筆數</th><th>總數量</th><th>總金額</th><th></th></tr></thead><tbody>';
    r.rows.forEach(function(s){
      h+='<tr><td><b>'+esc(s.IS_number)+'</b></td><td>'+esc(s.ship_date)+'</td>'
        +'<td class="l">'+esc(s.Client_name)+'</td><td class="r">'+nf(s.item_count)+'</td>'
        +'<td class="r">'+nf(s.total_qty)+'</td><td class="r">'+nf(Math.round(s.total_amount))+'</td>'
        +'<td><button class="btn-dt" data-no="'+esc(s.IS_number)+'" style="height:24px;padding:0 9px;'
        +'border:1px solid #D8BE93;border-radius:4px;background:#fff;cursor:pointer;">明細</button></td></tr>';
    });
    $('#rcList').html(h+'</tbody></table>');
  },'json').fail(function(){ toast('查詢失敗', true); });
}

$(document).on('click','.btn-dt',function(){ showDetail($(this).data('no')); });

function showDetail(no){
  $('#dtTitle').text('出貨單 '+no);
  $('#dtBody').html('<div style="padding:14px;color:#8a6d45;">載入中…</div>');
  openMask('mkDetail');
  $.getJSON(API, {action:'detail', is_number:no}, function(r){
    if(!r.ok || !r.rows.length){
      dtCache=null;
      $('#dtBody').html('<div style="padding:14px;">查無明細（可能已被刪除）。</div>');
      $('#btnPrintDn,#btnDelDn').prop('disabled',true);
      return;
    }
    dtCache = r;                      // 列印與刪除都用這一份，不再重打一次 API
    $('#btnPrintDn,#btnDelDn').prop('disabled',false);
    var f=r.rows[0], tq=0, ta=0;
    var h='<table style="width:100%;font-size:13px;color:#5b3a1e;margin-bottom:8px;"><tr>'
      +'<td>客戶：<b>'+esc(f.customer_full||f.client_display||f.Client_name)+'</b></td>'
      +'<td>出貨單號：<b>'+esc(f.IS_number)+'</b></td>'
      +'<td>出貨日期：<b>'+esc(dispDate(f.ship_date))+'</b></td></tr><tr>'
      +'<td>統一編號：'+esc(f.tax_id||'—')+'</td>'
      +'<td>聯絡電話：'+esc(f.customer_tel||'—')+'</td>'
      +'<td>製單人員：'+esc(f.created_by_name||'—')+'</td></tr><tr>'
      +'<td colspan="3">送貨地址：'+esc(f.customer_address||'—')+'</td></tr></table>'
      +'<div class="dt-scroll"><table class="sq-t"><thead><tr><th style="width:34px;">#</th>'
      +'<th>客戶單號</th><th>料號</th><th>品名規格</th>'
      +'<th>數量</th><th>單價</th><th>金額</th><th>製令</th><th>訂單號</th>'
      +'<th style="min-width:190px;">備註</th></tr></thead><tbody>';
    r.rows.forEach(function(d,i){
      var a=d.Qty*d.Unit_price; tq+=Number(d.Qty); ta+=a;
      var desc = d.desc_full || d.Specification || '';
      h+='<tr data-isid="'+d.IS_id+'"><td>'+(i+1)+'</td>'
        +'<td>'+esc(d.c_order||'—')+'</td>'
        +'<td class="l">'+esc(d.Product_id)+'</td>'
        +'<td class="l" title="'+esc(desc)+'">'+esc(desc)+'</td>'
        +'<td class="r">'+nf(d.Qty)+'</td>'
        +'<td class="r">'+np(d.Unit_price)+'</td><td class="r">'+nf(Math.round(a))+'</td>'
        +'<td>'+esc(d.boms||'—')+'</td>'
        +'<td>'+esc(d.Order_oo||'—')+'</td>'
        +'<td>'+(CAN_EDIT
            ? '<input type="text" class="note-in dt-note" data-isid="'+d.IS_id+'" maxlength="100" '
              +'value="'+esc(d.Note||'')+'" data-orig="'+esc(d.Note||'')+'" placeholder="出貨單上要印的備註">'
            : '<span class="l">'+esc(d.Note||'')+'</span>')
        +'</td></tr>';
    });
    h+='<tr style="background:#FFF7E8;font-weight:bold;"><td colspan="4">合計</td><td class="r">'+nf(tq)
      +'</td><td></td><td class="r">'+nf(Math.round(ta))+'</td><td colspan="3"></td></tr>'
      +'</tbody></table></div>'
      +'<div class="sq-hint">'
      +(CAN_EDIT?'備註直接在欄位裡改，游標離開該欄即自動存檔。':'目前角色不可修改備註。')
      +(CAN_DELETE?'　刪除整張出貨單會把數量退回原訂單，原訂單若因此不再出滿會自動取消結案。':'')
      +'</div>';
    $('#dtBody').html(h);
    bindInputRules($('#dtBody'));
  }).fail(function(){
    dtCache=null;
    $('#dtBody').html('<div style="padding:14px;color:#DD5138;">載入失敗。</div>');
  });
}

/* 備註：離開欄位就存（值沒變不送） */
$(document).on('change blur','#dtBody .dt-note',function(){
  var $i=$(this), v=$i.val(), orig=$i.data('orig');
  if(v===orig) return;
  $i.prop('disabled',true);
  $.post(API+'?action=note_save',{csrf:CSRF, is_id:$i.data('isid'), note:v},function(res){
    $i.prop('disabled',false);
    if(!res.ok){ toast(esc(res.error||'備註儲存失敗'), true); $i.val(orig); return; }
    $i.data('orig', res.note); $i.val(res.note);
    if(dtCache){ (dtCache.rows||[]).forEach(function(d){
      if(+d.IS_id===+$i.data('isid')) d.Note=res.note; }); }
    toast(esc(res.message));
  },'json').fail(function(x){
    $i.prop('disabled',false).val(orig);
    var m='備註儲存失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){}
    toast(esc(m), true);
  });
});

/* 刪除整張出貨單（點開即刷新：先向後端拿最新明細，畫面快取對不上就擋下重新整理） */
$('#btnDelDn').on('click',function(){
  if(!CAN_DELETE || !dtCache || !dtCache.rows.length) return;
  var no  = dtCache.rows[0].IS_number;
  var $b  = $(this);
  $b.prop('disabled',true);
  $.getJSON(API, {action:'detail', is_number:no}, function(r){
    if(!r.ok || !r.rows.length){
      $b.prop('disabled',false);
      toast('這張出貨單已經不存在了，請重新整理清單。', true);
      showDetail(no); loadRecent(); return;
    }
    if(r.rows.length !== dtCache.rows.length){
      $b.prop('disabled',false);
      toast('這張出貨單的內容剛剛被別人改過，已為你重新載入，請再確認一次。', true);
      dtCache=r; showDetail(no); return;
    }
    var qty=0; r.rows.forEach(function(d){ qty+=Number(d.Qty)||0; });
    if(!confirm('確定刪除出貨單 '+no+' 嗎？\n\n'
        +'共 '+r.rows.length+' 筆明細、'+qty+' 支。\n'
        +'刪除後這些數量會回到原訂單，原訂單若因此不再是出滿的狀態會自動取消結案。\n'
        +'此動作無法復原。')){
      $b.prop('disabled',false); return;
    }
    $.post(API+'?action=delete', {csrf:CSRF, is_number:no}, function(res){
      $b.prop('disabled',false);
      if(!res.ok){ toast(esc(res.error||'刪除失敗'), true); return; }
      toast('<b>'+esc(res.message)+'</b>');
      dtCache=null; closeMask('mkDetail'); loadRecent(); load();
    },'json').fail(function(x){
      $b.prop('disabled',false);
      var m='刪除失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){}
      toast(esc(m), true);
    });
  }).fail(function(){ $b.prop('disabled',false); toast('無法確認出貨單狀態，請稍後再試', true); });
});

/* ══════════════════════════════════════════════════════════
 * 出貨單列印（A5 橫式／約 21.5 公分寬，版面比照紙本 2-WH-01-04）
 *   - 大標題＝本公司全名，動態取自客戶主檔「本公司」那一筆（ai-rules/16，禁寫死）
 *   - 明細欄位：客戶單號／產品編號／品名規格／數量／單位／單價／金額／訂單號／備註
 *     （使用者指定：不印製令；訂單號移到最右側、備註左邊）
 *   - 頁尾右下角印綁定的 AS 文件編號；多頁時左下角印頁碼
 * ══════════════════════════════════════════════════════════ */
function shipNotePrintHtml(data){
  var rows = data.rows || [], f = rows[0] || {};
  var co   = data.company || COMPANY || {};
  var asNo = data.asdoc_no || (data.asdoc ? data.asdoc.doc_no : '') || '';
  var title= (data.asdoc && data.asdoc.doc_name) ? data.asdoc.doc_name : '出　貨　單';
  var tq=0, ta=0;

  var body='';
  rows.forEach(function(d){
    var a=(Number(d.Qty)||0)*(Number(d.Unit_price)||0); tq+=Number(d.Qty)||0; ta+=a;
    body+='<tr>'
      +'<td class="l">'+esc(d.c_order||'')+'</td>'
      +'<td class="l">'+esc(d.Product_id||'')+'</td>'
      +'<td class="l desc">'+esc(d.desc_full||d.Specification||'')+'</td>'
      +'<td class="r">'+nf(d.Qty)+'</td>'
      +'<td>PCS</td>'
      +'<td class="r">'+np(d.Unit_price)+'</td>'
      +'<td class="r">'+nf(Math.round(a))+'</td>'
      +'<td class="l no">'+esc(d.Order_oo||'')+'</td>'
      +'<td class="l">'+esc(d.Note||'')+'</td></tr>';
  });
  // 表格至少撐到 8 列，太少列時版面才不會整張縮在最上面
  for(var i=rows.length;i<8;i++) body+='<tr class="blank"><td>&nbsp;</td><td></td><td></td><td></td>'
      +'<td></td><td></td><td></td><td></td><td></td></tr>';

  var tax = Math.round(ta*0.05);
  var css = '@page{size:A5 landscape;margin:0;}'
    +'*{box-sizing:border-box;}'
    +'html,body{margin:0;padding:0;}'
    +'body{font-family:"Microsoft JhengHei","微軟正黑體",sans-serif;color:#000;'
    +'font-size:8.5pt;line-height:1.35;}'
    +'.sheet{width:215mm;margin:0 auto;padding:4mm 5mm 3mm;}'
    +'.co{text-align:center;font-size:15pt;font-weight:bold;letter-spacing:2px;}'
    +'.coi{text-align:center;font-size:8pt;margin-top:1mm;}'
    +'.ttl{text-align:center;font-size:12pt;font-weight:bold;letter-spacing:6px;margin:1.5mm 0 1mm;}'
    +'table{width:100%;border-collapse:collapse;}'
    +'.hd td{border:1px solid #000;padding:0.8mm 1.5mm;height:6mm;font-size:8pt;}'
    +'.hd td b{font-weight:normal;}'
    +'.it{margin-top:-1px;table-layout:fixed;}'
    +'.it th,.it td{border:1px solid #000;padding:0.8mm 1.5mm;text-align:center;'
    +'font-size:8pt;word-break:break-all;}'
    +'.it th{font-weight:bold;height:6mm;letter-spacing:1px;}'
    +'.it td{height:5.6mm;}'
    +'.it td.l{text-align:left;}.it td.r{text-align:right;}'
    +'.it td.desc{font-size:7.5pt;}'
    +'.it td.no{white-space:nowrap;font-size:7.5pt;}'
    +'.it tr.blank td{height:5.6mm;}'
    +'.ft{margin-top:-1px;}'
    +'.ft td{border:1px solid #000;padding:0.8mm 1.5mm;font-size:8pt;height:6mm;}'
    +'.ft td.r{text-align:right;}'
    +'.sign{display:flex;align-items:center;margin-top:1.2mm;font-size:8pt;}'
    +'.sign .sp{margin-left:auto;}'
    +'.asno{margin-left:14mm;font-size:8pt;}'
    +'@media print{.sheet{page-break-after:auto;}}';

  var colw = ['14%','16%','22%','5.5%','5%','7%','8%','12%','10.5%'];
  var cols = colw.map(function(w){ return '<col style="width:'+w+'">'; }).join('');

  return '<!DOCTYPE html><html lang="zh-Hant"><head><meta charset="utf-8">'
    +'<title>'+esc(title)+' '+esc(f.IS_number||'')+'</title><style>'+css+'</style></head><body>'
    +'<div class="sheet">'
    +'<div class="co">'+esc(co.full||'')+'</div>'
    +'<div class="coi">地址：'+esc(co.address||'')+'　電話：'+esc(co.tel||'')
      +'　傳真：'+esc(co.fax||'')+'</div>'
    +'<div class="ttl">'+esc(title)+'</div>'
    +'<table class="hd"><tr>'
      +'<td style="width:38%;">客　　戶：<b>'+esc(f.customer_full||f.client_display||f.Client_name||'')+'</b></td>'
      +'<td style="width:32%;">出貨單號：<b>'+esc(f.IS_number||'')+'</b></td>'
      +'<td style="width:30%;">出貨日期：<b>'+esc(dispDate(f.ship_date))+'</b></td></tr><tr>'
      +'<td>客戶編號：'+esc(f.Client_id||'')+'</td>'
      +'<td>統一編號：'+esc(f.tax_id||'')+'</td>'
      +'<td>聯絡電話：'+esc(f.customer_tel||'')+'</td></tr><tr>'
      +'<td colspan="2">送貨地址：'+esc(f.customer_address||'')+'</td>'
      +'<td>傳真電話：'+esc(f.customer_fax||'')+'</td></tr><tr>'
      +'<td>幣別編號：NTD 台幣　　匯率：1.0</td>'
      +'<td>業務人員：</td>'
      +'<td>製單人員：'+esc(f.created_by_name||'')+'</td></tr></table>'
    +'<table class="it">'+cols+'<thead><tr>'
      +'<th>客戶單號</th><th>產品編號</th><th>品　名　規　格</th><th>數量</th><th>單位</th>'
      +'<th>單價</th><th>金額</th><th>訂單號</th><th>備註</th></tr></thead><tbody>'
      +body+'</tbody></table>'
    +'<table class="ft"><tr>'
      +'<td style="width:26%;">發票方式：</td><td style="width:24%;">發票日期：</td>'
      +'<td style="width:22%;">課稅類別：應稅</td>'
      +'<td style="width:14%;">合　計</td><td class="r" style="width:14%;">'+nf(Math.round(ta))+'</td></tr><tr>'
      +'<td>發票聯別：三聯式</td><td>發票號碼：</td><td>折讓／沖款：</td>'
      +'<td>稅　金</td><td class="r">'+nf(tax)+'</td></tr><tr>'
      +'<td colspan="2">備　　註：</td><td>未收款：</td>'
      +'<td><b>總　計</b></td><td class="r"><b>'+nf(Math.round(ta)+tax)+'</b></td></tr></table>'
    +'<div class="sign">簽章後回傳：'+esc(co.fax||'')
      +'<span class="sp">客戶簽收：＿＿＿＿＿＿＿＿＿＿</span>'
      +'<span class="asno">'+esc(asNo)+'</span></div>'
    +'</div></body></html>';
}

/** 開一個新視窗列印一張出貨單；data 沒帶就先跟後端要 */
function printShipNote(no, data){
  if(!data){
    $.getJSON(API, {action:'detail', is_number:no}, function(r){
      if(!r.ok || !r.rows.length){ toast('查無此出貨單，無法列印', true); return; }
      printShipNote(no, r);
    }).fail(function(){ toast('載入出貨單失敗，無法列印', true); });
    return;
  }
  var w=window.open('','_blank');
  if(!w){ toast('瀏覽器擋住了列印視窗，請允許此網站開啟彈出視窗', true); return; }
  w.document.write(shipNotePrintHtml(data)
    + '<scr'+'ipt>window.onload=function(){'
    // 一頁放得下就不印頁碼（ai-rules/16：多頁才顯示；A5 橫式一頁高 148mm）
    + 'var onePage=(148-8)*96/25.4;'
    + 'if(document.body.scrollHeight>onePage*0.95){'
    + 'var st=document.createElement("style");'
    + 'st.textContent="@page{ @bottom-left{ content:\'第 \' counter(page) \' 頁／共 \' counter(pages) \' 頁\';'
    + ' font-size:8pt; } }";document.head.appendChild(st);}'
    + 'setTimeout(function(){window.print();},250);};</scr'+'ipt>');
  w.document.close(); w.focus();

  // 列印紀錄（ai-rules/23：按下列印就記一筆，按取消也算）
  if(window.EGPrintLog){
    var f=(data.rows||[])[0]||{};
    EGPrintLog.record({
      source:'shipping_note', doc_kind:'form',
      doc_name:'出貨單 '+(f.IS_number||no)+'（'+(f.client_display||f.Client_name||'')+'）',
      ref_table:'is_list', ref_id:f.IS_number||no,
      part_no:(data.rows||[]).map(function(d){ return d.Product_id; }).slice(0,3).join('、')
    });
  }
}

$('#btnPrintDn').on('click',function(){
  if(!dtCache){ toast('請先載入出貨單明細', true); return; }
  printShipNote(dtCache.rows[0].IS_number, dtCache);
});

/* ══════════════════════════════════════════════════════════
 * 舊資料訂單回填
 * ══════════════════════════════════════════════════════════ */
if(CAN_MATCH){
  var mtManual = {};   // is_id => 手動指定的訂單（覆蓋系統建議）
  var mtScrap  = {};   // is_id => 報廢品歸還的製令 {bom, qty, _row}（不綁訂單，記在 is_bom_scrap_map）
  var mtParts  = [];   // 篩選用料號清單（含所屬客戶）
  var mtCandIs = 0;    // 目前正在改選的出貨明細 id
  var cdOrders = [];   // 候選跳窗當次列出的訂單
  var RSN = {no_order:'查無此客戶＋料號的訂單', used_up:'訂單量已被其他出貨出完',
             later:'訂單下單日晚於出貨日'};

  $('#btnMatch').on('click',function(){
    mtDefaultRange();
    openMask('mkMatch');
    mtRun();                 // 點開就算，使用者不必再按任何按鈕（2026-09-18 使用者要求拿掉「試算」）
  });

  /* 沒填日期就預設「本年度」（1/1 ~ 今天）：這支工具幾乎都是整年度回頭補資料，
     留空白等於每次都要先手動打兩個日期才按得動試算。今天一律取後端給的，不用瀏覽器時鐘。 */
  function mtDefaultRange(){
    var t = TODAY || new Date().toISOString().slice(0,10);
    if(!$('#mtFrom').val()) $('#mtFrom').val(t.slice(0,4)+'-01-01');
    if(!$('#mtTo').val())   $('#mtTo').val(t);
  }

  function mtRange(){
    mtDefaultRange();                       // 使用者把日期清掉就自動補回本年度，不要直接擋下
    var f=$('#mtFrom').val(), t=$('#mtTo').val();
    if(!f||!t){ toast('請指定出貨日期區間', true); return null; }
    return {date_from:f, date_to:t};
  }

  /* mtRun()＝①載入篩選來源（客戶／料號）→②把打好的關鍵字套上去→③用最後的條件跑一次對應。
     **這三步一定要照順序**：先前是「發出 match_filters 的同時就先跑一次 match_preview」，
     於是必定先用「全部料號」算一次，等篩選來源回來、關鍵字自動選起料號後才又算第二次；
     機器慢一點時第一次的結果會被新的一次蓋掉、第二次還沒回來，畫面上就是一片空白。
     **沒有「試算」按鈕**（2026-09-18 使用者要求移除，改成即時顯示）：
     跳窗一打開就跑一次，之後日期一改就自動重跑，客戶／料號改了只要重跑第三步。 */
  var mtRunSeq = 0;
  function mtRun(){
    var r=mtRange(); if(!r) return;
    var run = ++mtRunSeq;
    $('#mtSummary').html('<i class="fa fa-spinner fa-spin"></i> 載入中…');
    $('#mtList').html('<div style="padding:14px;color:#8a6d45;">載入中…</div>');
    $.post(API+'?action=match_filters', r, function(res){
      if(run !== mtRunSeq) return;                 // 日期又被改過了，這一輪作廢
      if(!res || !res.ok){
        toast(esc((res&&res.error)||'載入篩選條件失敗'), true);
        return;
      }
      mtParts = res.parts||[];
      var cur=$('#mtClient').val()||'';
      var h='<option value="">全部客戶</option>';
      (res.clients||[]).forEach(function(c){
        h+='<option value="'+esc(c.name)+'">'+esc(c.name)+'（'+nf(c.cnt)+'）</option>'; });
      /* 填選項的過程會讓共用檔自動選起「只命中一個」的那一筆並觸發 change，
         那個 change 會各自再跑一次對應＝同一次操作打三支 API。先靜音，最後再統一跑一次。 */
      mtQuiet = true;
      $('#mtClient').html(h).val(cur);
      if($('#mtClient').val()===null) $('#mtClient').val('');
      refilterSel('#mtClient');
      fillParts();
      mtQuiet = false;
      mtPaintFilterState();
    },'json')
    .fail(function(){ if(run===mtRunSeq) toast('載入篩選條件失敗', true); })
    .always(function(){
      mtQuiet = false;
      if(run !== mtRunSeq) return;
      runMatch();                      // 篩選條件就緒後才跑，一次到位
    });
  }

  /* 日期改了就自動重跑（含篩選來源）。用 change 不用 input：
     打日期的過程中 input 會一路噴出 2026-01-0 這種還沒打完的值，每一次都去打 API 沒有意義。
     再加一小段延遲，連續調整起訖日時只會送出最後一次。 */
  var mtDateTimer = null;
  $('#mtFrom,#mtTo').on('change',function(){
    clearTimeout(mtDateTimer);
    mtDateTimer = setTimeout(mtRun, 350);
  });

  /* 料號下拉：選了客戶就只列該客戶底下的料號 */
  function fillParts(){
    var cn=$('#mtClient').val()||'', cur=$('#mtPart').val()||'';
    var agg={}, keys=[];
    mtParts.forEach(function(p){
      if(cn && p.client!==cn) return;
      if(!agg[p.d_id]){ agg[p.d_id]={product_id:p.product_id, cnt:0}; keys.push(p.d_id); }
      agg[p.d_id].cnt += (Number(p.cnt)||0);
    });
    keys.sort(function(a,b){ return String(agg[a].product_id).localeCompare(String(agg[b].product_id)); });
    var h='<option value="">全部料號</option>';
    keys.forEach(function(k){
      h+='<option value="'+k+'">'+esc(agg[k].product_id)+'（'+nf(agg[k].cnt)+'）</option>'; });
    $('#mtPart').html(h);
    $('#mtPart').val(cur && agg[cur] ? cur : '');
    // 由 BOM總覽「待出貨」帶進來的製令：第一次打開回填工具時自動選起那個料號（之後使用者自己改就不再套用）
    if (window.SQ_PRE_PART) {
      var _pk = null;
      keys.forEach(function(k){ if (_pk === null && String(agg[k].product_id) === window.SQ_PRE_PART) _pk = k; });
      if (_pk !== null) { $('#mtPart').val(_pk); window.SQ_PRE_PART = ''; }
    }
    /* 料號選項是「按了試算之後」才由後端撈回來填的，使用者常常在那之前就先打好料號。
       不重新快照的話，那個關鍵字會留在篩選框裡卻完全沒有作用——畫面上看起來有篩料號、
       清單卻是全部料號（2026-09-18 使用者回報「底下列的跟我篩選料號好像無關」）。
       resnap 後若關鍵字只命中一個料號，共用檔會直接把它選起來並觸發 change＝自動重新試算。 */
    refilterSel('#mtPart');
    mtPaintFilterState();
  }

  /* 把「現在到底篩了什麼」直接寫在畫面上：
     打了關鍵字但沒有真的選到料號時，下拉其實還是「全部料號」，不講清楚使用者會以為篩選壞掉。 */
  function mtPaintFilterState(){
    var cSel=$('#mtClient').val()||'', pSel=$('#mtPart').val()||'';
    var cTxt=cSel ? $('#mtClient option:selected').text() : '全部客戶';
    var pTxt=pSel ? $('#mtPart option:selected').text()   : '全部料號';
    var warn='';
    var kwP=$.trim($('#mtPart').prev('.eg-filter-box').val()||'');
    var kwC=$.trim($('#mtClient').prev('.eg-filter-box').val()||'');
    if(kwP && !pSel) warn+='<span style="color:#DD5138;">料號關鍵字「'+esc(kwP)+'」還沒選到任何一個料號，'
                         +'目前仍是「全部料號」——請在下拉裡點選要的那一個。</span> ';
    if(kwC && !cSel) warn+='<span style="color:#DD5138;">客戶關鍵字「'+esc(kwC)+'」還沒選到任何一個客戶，'
                         +'目前仍是「全部客戶」。</span>';
    $('#mtFilterState').html('目前顯示範圍：<b>'+esc(cTxt)+'</b>／<b>'+esc(pTxt)+'</b>　'+warn);
  }

  /* mtQuiet：正在「按試算→重填選項」的過程中，下拉被程式改動觸發的 change 一律不要各自再跑試算 */
  var mtQuiet = false;
  $('#mtClient').on('change',function(){ if(mtQuiet) return; fillParts(); runMatch(); });
  $('#mtPart').on('change',function(){ mtPaintFilterState(); if(mtQuiet) return; runMatch(); });
  $(document).on('input','#mkMatch .eg-filter-box', mtPaintFilterState);

  var mtSeq = 0;      // 篩選一改就會再送一次試算，晚回來的舊結果不可以蓋掉新的
  function runMatch(){
    var r=mtRange(); if(!r) return;
    r.client         = $('#mtClient').val()||'';
    r.d_id           = $('#mtPart').val()||0;
    // 「無法對應」的列量大，預設不撈；勾了才向後端要
    r.with_unmatched = $('.mt-f[value=none]').is(':checked') ? 1 : 0;
    mtPaintFilterState();
    var seq = ++mtSeq;
    $('#mtSummary').html('<i class="fa fa-spinner fa-spin"></i> 計算中…（資料多時需要幾秒）');
    $('#mtList').html('<div style="padding:14px;color:#8a6d45;">計算中…</div>');
    $.post(API+'?action=match_preview', r, function(res){
      if(seq !== mtSeq) return;                       // 已經有更新的一次試算在跑了
      if(!res.ok){
        toast(esc(res.error||'試算失敗'), true);
        $('#mtSummary').html('<span style="color:#DD5138;">計算失敗</span>');
        $('#mtList').html('<div style="padding:14px;color:#DD5138;">計算失敗，請改一下日期或篩選條件重試。</div>');
        return;
      }
      lastMatch = res.pairs||[];
      /* 手動指定過的列一定要留著。取消「無法對應」等於重新跟後端要一份不含那些列的結果，
         不補回來的話，剛剛一筆一筆指定好的訂單會整批從畫面上消失、也不會被回填。 */
      var have={};
      lastMatch.forEach(function(p){ have[p.is_id]=1; });
      for(var k in mtManual){
        if(mtManual.hasOwnProperty(k) && !have[k] && mtManual[k]._row) lastMatch.push(mtManual[k]._row);
      }
      for(var k2 in mtScrap){
        if(mtScrap.hasOwnProperty(k2) && !have[k2] && mtScrap[k2]._row){ have[k2]=1; lastMatch.push(mtScrap[k2]._row); }
      }
      lastMatch.sort(function(a,b){
        return a.ship_date===b.ship_date ? (a.is_id-b.is_id) : (a.ship_date<b.ship_date?-1:1); });
      var s=res.summary||{};
      $('#mtSummary').html('待回填明細 <b>'+nf(s.ship_rows)+'</b> 筆，推得對應 <b style="color:#8A5A2B;">'
        +nf(s.matched)+'</b> 筆，無法對應 <b style="color:#DD5138;">'+nf(s.unmatched)+'</b> 筆');
      renderMatch();
    },'json').fail(function(){
      if(seq !== mtSeq) return;
      toast('計算失敗', true);
      $('#mtSummary').html('<span style="color:#DD5138;">計算失敗</span>');
      $('#mtList').html('<div style="padding:14px;color:#DD5138;">計算失敗（網路或伺服器錯誤），請改一下日期或篩選條件重試。</div>');
    });
  }

  /* 手動指定的訂單優先於系統建議 */
  function eff(p){
    var m=mtManual[p.is_id];
    return m ? $.extend({}, p, m, {manual:true}) : p;
  }

  $(document).on('change','.mt-f',function(){
    if(this.value==='none') runMatch(); else renderMatch();
  });

  function renderMatch(){
    var show={};
    $('.mt-f:checked').each(function(){ show[this.value]=1; });
    // 手動指定過的列一律顯示，免得被篩選藏起來又不知道自己選過
    var list=lastMatch.filter(function(p){ return show[p.confidence] || mtManual[p.is_id] || mtScrap[p.is_id]; });
    if(!list.length){ $('#mtList').html('<div style="padding:14px;color:#8a6d45;">目前篩選條件下沒有資料。</div>');
      updateMtSel(); return; }
    var h='<table class="sq-t"><thead><tr><th style="width:32px;"><input type="checkbox" id="mtAll"></th>'
        +'<th>信心</th><th>出貨單</th><th>出貨日</th><th>客戶</th><th>料號</th><th>出貨量</th><th>出貨單價</th>'
        +'<th>&rarr; 訂單</th><th>訂單日</th><th>訂購量</th><th>當時剩餘</th><th>訂單單價</th>'
        +'<th style="width:74px;">操作</th></tr></thead><tbody>';
    list.forEach(function(p0){
      var p   = eff(p0);
      var sc  = mtScrap[p0.is_id];
      var has = (p.order_id||0) > 0 || !!sc;
      var pill = sc                      ? '<span class="pill mt-manual">報廢品</span>'
               : p.manual                ? '<span class="pill mt-manual">手動</span>'
               : p0.confidence==='high'  ? '<span class="pill p-normal">高</span>'
               : p0.confidence==='mid'   ? '<span class="pill p-urgent">中</span>'
               : p0.confidence==='low'   ? '<span class="pill p-super">低</span>'
               :                           '<span class="pill p-none">無</span>';
      var ckd = has && (sc || p.manual || p0.confidence==='high');
      h+='<tr'+(has?'':' class="noready"')+'>'
        +'<td><input type="checkbox" class="mt-ck" data-is="'+p0.is_id+'" data-oid="'+(has?(sc?-1:p.order_id):0)+'"'
        +(has?'':' disabled')+(ckd?' checked':'')+'></td>'
        +'<td>'+pill+'</td><td>'+esc(p0.is_number)+'</td><td>'+esc(p0.ship_date)+'</td>'
        +'<td class="l">'+esc(p0.client_name)+'</td><td class="l">'+esc(p0.product_id)+'</td>'
        +'<td class="r">'+nf(p0.ship_qty)+'</td><td class="r">'+np(p0.ship_price)+'</td>';
      if(sc){
        h+='<td colspan="5" class="l"><b style="color:#B42318;">報廢品歸還</b>　製令 <b>'+esc(sc.bom)+'</b>　'
          +esc(sc.first_name||'')+'（第一關 '+esc(sc.first_no)+'）　歸還 '+nf(p0.ship_qty)+' 件（不綁訂單、不算訂單已出量）</td>';
      }else if(has){
        h+='<td><b>'+esc(p.order_oo||'—')+'</b>'
          +((p.manual && p.part_no && p.part_no!==p0.product_id)
              ? '<div class="mt-note">訂單料號：'+esc(p.part_no)+'</div>' : '')+'</td>'
          +'<td>'+esc(p.order_date)+'</td><td class="r">'+nf(p.order_qty)+'</td>'
          +'<td class="r"'+(p.over_qty?' style="color:#DD5138;font-weight:bold;"':'')+'>'+nf(p.order_left)+'</td>'
          +'<td class="r"'+(p.price_match?'':' style="color:#DD5138;"')+'>'+np(p.order_price)+'</td>';
      }else{
        h+='<td colspan="5" class="l" style="color:#a2916f;">'
          +esc(RSN[p0.no_reason]||'系統推不出對應')+'　&rarr; 可按右側「指定訂單」自行挑一張</td>';
      }
      h+='<td><button class="mt-pick" data-is="'+p0.is_id+'">'+(has?'改選':'指定訂單')+'</button></td></tr>';
    });
    $('#mtList').html(h+'</tbody></table>');
    updateMtSel();
  }

  $(document).on('change','#mtAll',function(){
    $('.mt-ck').not(':disabled').prop('checked', this.checked); updateMtSel(); });
  $(document).on('change','.mt-ck', updateMtSel);
  function updateMtSel(){
    var n=$('.mt-ck:checked').length, vis={};
    $('.mt-ck').each(function(){ vis[$(this).data('is')]=1; });
    var hid=0; for(var k in mtManual){ if(mtManual.hasOwnProperty(k) && !vis[k]) hid++; }
    $('#mtSel').html('已勾選 <b>'+nf(n)+'</b> 筆'
      +(hid ? ' <span style="color:#DD5138;">（另有 '+nf(hid)+' 筆手動指定不在目前篩選內，不會被回填）</span>' : ''));
  }

  $('#btnMtAllHigh').on('click',function(){
    $('.mt-f[value=high]').prop('checked',true);
    renderMatch();                       // 重畫後高信心與手動指定列預設已勾選
    var keep={};
    lastMatch.forEach(function(p){ if(p.confidence==='high') keep[p.is_id]=1; });
    for(var k in mtManual){ if(mtManual.hasOwnProperty(k)) keep[k]=1; }
    $('#mtList .mt-ck').each(function(){
      $(this).prop('checked', !this.disabled && !!keep[$(this).data('is')]); });
    updateMtSel();
  });
  $('#btnMtNone').on('click',function(){ $('.mt-ck').prop('checked',false); updateMtSel(); });

  /* -- 手動改選訂單 -------------------------------------------------- */
  $(document).on('click','.mt-pick',function(){
    mtCandIs = parseInt($(this).data('is'),10)||0;
    if(!mtCandIs) return;
    $('#cdSame').prop('checked',true); $('#cdKw').val('');
    openMask('mkCand');
    loadCand();
  });
  $('#btnCdGo').on('click', loadCand);
  $('#cdSame').on('change', loadCand);
  $('#cdKw').on('keydown',function(e){ if(e.which===13){ e.preventDefault(); loadCand(); } });

  function loadCand(){
    if(!mtCandIs) return;
    $('#cdList').html('<div style="padding:14px;color:#8a6d45;">查詢中…</div>');
    $.post(API+'?action=match_candidates', {
      is_id: mtCandIs,
      same_part: $('#cdSame').is(':checked') ? 1 : 0,
      kw: $('#cdKw').val()||''
    }, function(r){
      if(!r.ok){ toast(esc(r.error||'查詢失敗'), true); return; }
      renderCand(r);
    },'json').fail(function(){ toast('查詢失敗', true); });
  }

  function renderCand(r){
    var s=r.ship||{}, os=r.orders||[];
    cdOrders = os;
    var cur=null;
    lastMatch.forEach(function(p){ if(p.is_id===s.is_id) cur=p; });
    var e = cur ? eff(cur) : null;
    var curOid = e ? (e.order_id||0) : 0;

    $('#cdShip').html('出貨單 <b>'+esc(s.is_number)+'</b>　出貨日 '+esc(s.ship_date)
      +'　客戶 <b>'+esc(s.client_name)+'</b>　料號 <b>'+esc(s.product_id)+'</b>'
      +'　出貨量 <b>'+nf(s.ship_qty)+'</b>　出貨單價 '+np(s.ship_price)+'<br>'
      +(curOid ? '目前指定：<b style="color:#8A5A2B;">'+esc(e.order_oo||'')+'</b>'
                 +(mtManual[s.is_id]?'（手動指定）':'（系統建議）')
               : '目前：<span style="color:#DD5138;">尚未指定</span>'));

    loadScrapBoms(s);
    if(r.error){ $('#cdList').html('<div style="padding:14px;color:#DD5138;">'+esc(r.error)+'</div>');
      $('#cdCnt').text(''); return; }
    if(!os.length){
      $('#cdList').html('<div style="padding:14px;color:#8a6d45;">這個客戶底下沒有符合條件的訂單。'
        +'訂單常下組合件名稱，可取消「只列相同料號」再找一次。</div>');
      $('#cdCnt').text(''); return; }

    var h='<table class="sq-t"><thead><tr><th style="width:70px;">選用</th><th>訂單編號</th><th>訂單日</th>'
      +'<th>交期</th><th>訂單料號</th><th>訂購量</th><th>已出量</th><th>剩餘量</th><th>單價</th>'
      +'<th>備註</th></tr></thead><tbody>';
    os.forEach(function(o,i){
      var tag=[];
      if(!o.selectable)   tag.push('<b>已被其他出貨出完，不可選</b>');
      else if(o.over_qty) tag.push('<span style="color:#DD5138;">出貨量超過剩餘量</span>');
      if(!o.same_part)    tag.push('<span style="color:#8A5A2B;">料號與出貨不同</span>');
      if(o.late)          tag.push('<span style="color:#DD5138;">下單日晚於出貨日</span>');
      if(!o.price_match)  tag.push('<span style="color:#DD5138;">單價不符</span>');
      if(o.closed)        tag.push('已結案');
      h+='<tr class="'+(o.selectable?'':'dim')+(o.order_id===curOid?' on':'')+'">'
        +'<td>'+(o.selectable
            ? '<button class="cd-use" data-i="'+i+'">'+(o.order_id===curOid?'目前':'選用')+'</button>'
            : '—')+'</td>'
        +'<td><b>'+esc(o.order_oo||'—')+'</b></td><td>'+esc(o.order_date)+'</td>'
        +'<td>'+esc(o.delivery||'')+'</td><td class="l">'+esc(o.part_no)+'</td>'
        +'<td class="r">'+nf(o.order_qty)+'</td><td class="r">'+nf(o.used_qty)+'</td>'
        +'<td class="r"'+(o.selectable?'':' style="font-weight:bold;"')+'>'+nf(o.order_left)+'</td>'
        +'<td class="r">'+np(o.order_price)+'</td>'
        +'<td class="l">'+(tag.join('　')||'')+'</td></tr>';
    });
    $('#cdList').html(h+'</tbody></table>');
    var tot=Number(r.total)||os.length;
    $('#cdCnt').text(tot>os.length
      ? '這個客戶共 '+nf(tot)+' 張訂單，只顯示離出貨日最近的 '+nf(os.length)+' 張（請用關鍵字縮小）'
      : '候選 '+nf(os.length)+' 張');
  }

  /* 報廢品歸還：同客戶＋同料號的訂單所綁製令裡，第一關不是 170 材料、且有報廢品可退的 */
  function loadScrapBoms(s){
    $('#cdScrap').remove();
    $.post(API+'?action=match_scrap_boms', {is_id: s.is_id}, function(r){
      var bs=(r&&r.boms)||[]; if(!bs.length) return;
      var h='<div id="cdScrap" style="background:#FBEBE4;border:1px solid #E4B3A0;border-radius:6px;padding:8px 10px;margin:8px 0;font-size:12.5px;">'
        +'<b style="color:#B42318;">這筆是報廢品歸還客戶？</b>（單價 0 的出貨常見；不綁訂單，記在製令的報廢品歸還）<br>';
      bs.forEach(function(b,i){
        var ok=b.elig && b.scrap_avail>=s.ship_qty;
        h+='<div style="margin-top:4px;">製令 <b>'+esc(b.bom)+'</b>　第一關 '+esc(b.first_name||'')+'（'+esc(b.first_no)+'）　報廢 '+nf(b.scrap)+'／已還 '+nf(b.scrap_ret)+'／可退 <b>'+nf(b.scrap_avail)+'</b>　'
          +(ok?'<button class="cd-scrap" data-i="'+i+'">選用</button>'
               :'<span style="color:#DD5138;">'+(!b.elig?'第一關是 170 材料，報廢品不退客戶':'可退件數不足（出貨 '+nf(s.ship_qty)+' 件）')+'</span>')+'</div>';
      });
      $('#cdShip').after(h+'</div>');
      window._cdScrapBoms=bs;
    },'json');
  }
  $(document).on('click','.cd-scrap',function(){
    var b=(window._cdScrapBoms||[])[parseInt($(this).data('i'),10)]; if(!b) return;
    var base=null; lastMatch.forEach(function(p){ if(p.is_id===mtCandIs) base=p; });
    mtScrap[mtCandIs]={bom:b.bom, first_no:b.first_no, first_name:b.first_name, _row:base};
    delete mtManual[mtCandIs];
    closeMask('mkCand'); renderMatch();
    toast('已標記為 '+esc(b.bom)+' 的報廢品歸還');
  });

  $(document).on('click','.cd-use',function(){
    var o = cdOrders[parseInt($(this).data('i'),10)];
    if(!o || !o.selectable) return;
    var base=null;
    lastMatch.forEach(function(p){ if(p.is_id===mtCandIs) base=p; });
    delete mtScrap[mtCandIs];
    mtManual[mtCandIs] = {
      order_id:o.order_id, order_oo:o.order_oo, order_date:o.order_date,
      order_qty:o.order_qty, order_left:o.order_left, order_price:o.order_price,
      price_match:o.price_match, over_qty:o.over_qty, part_no:o.part_no,
      _row: base                      // 換篩選條件重新試算時要靠它把這一列補回來
    };
    closeMask('mkCand');
    renderMatch();
    toast('已指定訂單 '+esc(o.order_oo||''));
  });

  $('#btnCdClear').on('click',function(){
    if(!mtManual[mtCandIs] && !mtScrap[mtCandIs]){ closeMask('mkCand'); return; }
    delete mtManual[mtCandIs]; delete mtScrap[mtCandIs];
    closeMask('mkCand'); renderMatch();
    toast('已改回系統建議');
  });

  $('#btnMtApply').on('click',function(){
    var pairs=[], manual=0;
    $('.mt-ck:checked').each(function(){
      var isId=parseInt($(this).data('is'),10)||0, oid=parseInt($(this).data('oid'),10)||0;
      if(isId>0 && mtScrap[isId]){ pairs.push({is_id:isId, scrap_bom:mtScrap[isId].bom}); return; }
      if(isId>0 && oid>0){ pairs.push({is_id:isId, order_id:oid}); if(mtManual[isId]) manual++; }
    });
    if(!pairs.length){ toast('請先勾選要回填的資料', true); return; }
    if(!confirm('確定將 '+pairs.length+' 筆出貨明細回填訂單編號？'
      +(manual? '\n其中 '+manual+' 筆是你手動指定的訂單。':'')
      +'\n（僅寫入目前訂單編號為空、且客戶簡稱相符的資料）')) return;
    var $b=$(this).prop('disabled',true).html('<i class="fa fa-spinner fa-spin"></i> 回填中…');
    $.post(API+'?action=match_apply', {csrf:CSRF, pairs:JSON.stringify(pairs)}, function(r){
      $b.prop('disabled',false).html('<i class="fa fa-check"></i> 回填勾選的資料');
      if(!r.ok){ toast(esc(r.error||'回填失敗'), true); return; }
      toast(esc(r.message));
      mtManual = {}; mtScrap = {};          // 已寫入的不再保留手動指定
      mtRun();
      load();
    },'json').fail(function(){
      $b.prop('disabled',false).html('<i class="fa fa-check"></i> 回填勾選的資料');
      toast('回填失敗', true);
    });
  });
}


/* ══════════════════════════════════════════════════════════
 * 追溯對照：報價單 → 訂單 → 製令 → 出貨單 → 退貨單 →(重出)出貨單
 *
 * 為什麼要畫成「分段長條」而不是列文字：這幾種單據彼此是多對多而且會拆分數量
 * （一張製令分給 6 張訂單、一張出貨單分屬多張訂單都真的存在），
 * 只印文字看不出「這張單的量分給了誰各多少、還剩多少沒分配」。
 * ══════════════════════════════════════════════════════════ */
/* 固定暖色盤（ai-rules/10）：顏色代表「對方那張單」，同一張單在任何地方都同色，
   絕不用隨機或 HSL 上色，否則兩次重畫顏色就對不起來了。 */
var TC_COLORS = ['#F0A24B','#DD5138','#C77B30','#E8B04B','#B5651D','#D98E5A',
                 '#A9552B','#E5A06B','#C9963F','#8A5A2B','#EFC07A','#B07A4A'];
var TC_KINDS  = ['quote','order','bom','ship','ret'];
/* 每種卡片要畫哪幾條長條：side='a' 代表這張卡是連結的來源端，'b' 代表目標端 */
var TC_BARS = {
  quote: [{lab:'訂單', type:'quote_order', side:'a'}],
  order: [{lab:'製令', type:'order_bom',   side:'a'},
          {lab:'出貨', type:'order_ship',  side:'a'},
          {lab:'退貨', type:'ship_return', side:'a'}],
  bom:   [{lab:'訂單', type:'order_bom',   side:'b'},
          {lab:'出貨', type:'bom_ship',    side:'a'}],
  ship:  [{lab:'訂單', type:'order_ship',  side:'b'},
          {lab:'製令', type:'bom_ship',    side:'b'},
          {lab:'退貨', type:'ship_return', side:'a'}],
  ret:   [{lab:'來源', type:'ship_return', side:'b'},
          {lab:'重出', type:'return_ship', side:'a'}]
};
/* 兩種卡片之間可以建立哪一種連結（順向逆向都認，與後端 tc_link_types() 同一份規則） */
var TC_PAIRS = {
  'quote|order':['quote_order','quote'], 'order|bom':['order_bom','order'],
  'order|ship':['order_ship','order'],   'bom|ship':['bom_ship','bom'],
  'ship|ret':['ship_return','ship'],     'order|ret':['ship_return','order'],
  'ret|ship':['return_ship','ret']
};
var TC = {data:null, nodes:{}, linksBy:{}, canLink:false, limit:100,
          dragKey:'', dragMode:'', gripDown:false, cur:null, orderMemo:{}};
var TC_DATE_DEF = {from:'', to:''};   // 剛打開時的預設日期區間（清除時要回到這裡）

function tcPair(k1,k2){
  // ship↔ret 有兩種可能（出貨→退貨、退貨→重出出貨），依拖曳方向決定
  if(k1==='ship'&&k2==='ret') return ['ship_return','ship'];
  if(k1==='ret'&&k2==='ship') return ['return_ship','ret'];
  return TC_PAIRS[k1+'|'+k2] || TC_PAIRS[k2+'|'+k1] || null;
}

$('#btnChain').on('click',function(){ openMask('mkChain'); });

/* 選了客戶就去撈該客戶底下有資料的料號 */
$('#tcClient').on('change',function(){
  var c=$(this).val()||'';
  tcClearBox('#tcPart');            // 換客戶＝舊客戶的料號關鍵字一定要清掉，否則會篩到一片空白
  if(!c){
    $('#tcPart').html('<option value="">請先選客戶</option>'); refilterSel('#tcPart');
    return;
  }
  $('#tcPart').html('<option value="">載入中…</option>'); refilterSel('#tcPart');
  if(TC.data) $('#tcInfo').html('已換成客戶 <b>'+esc(c)+'</b>，請重新選料號後按「載入」。'
    +'（下方畫面還是上一次載入的結果）');
  $.post(API+'?action=chain_parts',{client:c},function(r){
    if(!r.ok){ toast(esc(r.error||'讀取料號失敗'), true); return; }
    var h='<option value="">請選擇料號</option>';
    (r.parts||[]).forEach(function(p){
      h+='<option value="'+p.d_id+'">'+esc(p.part_no)+'（'+nf(p.cnt)+'）</option>'; });
    /* 整批換掉選項之後一定要 resnap（共用檔規則7 是拿「上次寫進去的那批」當快照） */
    $('#tcPart').html(h); refilterSel('#tcPart');
  },'json').fail(function(){ toast('讀取料號失敗', true); });
});

/* 直接搜料號：不必先選客戶。結果寫進「料號」下拉（標出客戶），客戶留空＝只用料號查；只有一筆時自動載入 */
var tcQTimer=null, tcQSeq=0;
$('#tcPartQ').on('input',function(){
  var q=$.trim($(this).val()); clearTimeout(tcQTimer);
  if(q.length<2){ $('#tcPartQMsg').text('至少輸入 2 個字。'); return; }
  tcQTimer=setTimeout(function(){
    var seq=++tcQSeq;
    $('#tcPartQMsg').text('搜尋中…');
    $.post(API+'?action=chain_part_search',{q:q},function(r){
      if(seq!==tcQSeq) return;
      if(!r.ok){ $('#tcPartQMsg').text(r.error||'搜尋失敗'); return; }
      var ps=r.parts||[];
      tcClearBox('#tcClient'); tcClearBox('#tcPart');
      $('#tcClient').val('');
      var h='<option value="">'+(ps.length?'請選擇料號':'查無料號')+'</option>';
      ps.forEach(function(p){ h+='<option value="'+p.d_id+'">'+esc(p.part_no)+'｜'+esc(p.client||'未綁客戶')+'</option>'; });
      $('#tcPart').html(h); refilterSel('#tcPart');
      $('#tcPartQMsg').text(ps.length?('找到 '+ps.length+(ps.length>=60?'+':'')+' 筆'+(ps.length>1?'，請從「料號」下拉選一筆（同料號可能分屬不同客戶）':'，已自動載入')):'查無符合的料號');
      if(ps.length===1){ $('#tcPart').val(String(ps[0].d_id)); TC.limit=100; tcLoad(); }
    },'json').fail(function(){ $('#tcPartQMsg').text('搜尋失敗'); });
  },300);
});
$('#tcPart').on('change',function(){ if($('#tcPartQ').val() && $(this).val() && !$('#tcClient').val()){ TC.limit=100; tcLoad(); } });

/* 清掉某個下拉的「打字篩選」關鍵字：那個框是共用檔插在 select 前面的 .eg-filter-box。
   不清掉的話關鍵字會一直卡在那裡，而「查無符合」的狀態下清單只剩目前選取的那一筆，
   看起來就是「這一欄再也換不掉」。 */
function tcClearBox(sel){
  var $b=$(sel).prev('.eg-filter-box');
  if(!$b.length || $b.val()==='') return;
  $b.val('');
  /* 一定要用「在篩選框上發 input」讓共用檔自己重畫，不可以改用 egFilterResnap()：
     resnap 會先拿「目前畫面上的選項」重新快照，而「查無符合」時畫面上只剩兩個選項，
     那樣會把完整清單整份弄丟。發 input 走的是共用檔保存的完整快照，才還原得回來。 */
  $b[0].dispatchEvent(new Event('input',{bubbles:true}));
}

/* 清除：客戶、料號、關鍵字、日期與已載入的畫面全部回到剛打開的狀態 */
$('#btnTcClear').on('click',function(){
  tcClearBox('#tcClient'); tcClearBox('#tcPart');   // 先還原完整清單，再改選取值
  $('#tcClient').val('');
  $('#tcPart').html('<option value="">請先選客戶</option>'); refilterSel('#tcPart');
  $('#tcFrom').val(TC_DATE_DEF.from); $('#tcTo').val(TC_DATE_DEF.to);
  $('#tcOrder').val('new'); $('#tcAllCli').prop('checked',false);
  TC.data=null; TC.nodes={}; TC.linksBy={}; TC.limit=100; TC.orderMemo={};
  $('#tcLanes').html('<div class="tc-empty" style="width:100%;">尚未載入資料。</div>');
  $('#tcInfo').text('請先選客戶與料號，再按「載入」。');
  $('#tcFoot').text('');
});

$('#btnTcGo').on('click',function(){ TC.limit=100; tcLoad(); });
$('#btnTcMore').on('click',function(){ TC.limit+=100; tcLoad(); });
$('#tcOrder').on('change',function(){ if(TC.data) tcLoad(); });
$('#tcAllCli').on('change',function(){ if(TC.data) tcLoad(); });

function tcLoad(){
  var did=$('#tcPart').val()||0;
  if(!did){ toast('請先選擇客戶與料號', true); return; }
  tcMemoOrder();
  $('#tcLanes').html('<div class="tc-empty" style="width:100%;">載入中…</div>');
  $.post(API+'?action=chain_load',{
    d_id:did, client:$('#tcClient').val()||'', date_from:$('#tcFrom').val()||'',
    date_to:$('#tcTo').val()||'', order:$('#tcOrder').val()||'new',
    limit:TC.limit, all_client:$('#tcAllCli').is(':checked')?1:0
  },function(r){
    if(!r.ok){ toast(esc(r.error||'載入失敗'), true);
      $('#tcLanes').html('<div class="tc-empty" style="width:100%;">載入失敗。</div>'); return; }
    TC.data=r; TC.canLink=!!r.can_link;
    tcIndex(); tcRender();
  },'json').fail(function(){ toast('載入失敗', true); });
}

/* 把節點與連結建成索引：每張卡片一個穩定顏色（依它在自己泳道的序號取色） */
function tcIndex(){
  TC.nodes={}; TC.linksBy={};
  TC_KINDS.forEach(function(k){
    var L=TC.data.lanes[k]; if(!L) return;
    L.rows.forEach(function(n,i){
      n.key=k+':'+n.id; n.color=TC_COLORS[i%TC_COLORS.length]; n.idx=i;
      TC.nodes[n.key]=n;
    });
  });
  (TC.data.links||[]).forEach(function(l){
    (TC.linksBy[l.a]=TC.linksBy[l.a]||[]).push(l);
    (TC.linksBy[l.b]=TC.linksBy[l.b]||[]).push(l);
  });
}

/* 重新載入前先記住每一欄目前被拖成什麼順序，載完照樣排回去 */
function tcMemoOrder(){
  TC_KINDS.forEach(function(k){
    var a=[];
    $('#tcLanes .tc-lane[data-kind="'+k+'"] .tc-card').each(function(){ a.push($(this).data('key')); });
    if(a.length) TC.orderMemo[k]=a;
  });
}
function tcApplyMemo(){
  TC_KINDS.forEach(function(k){
    var memo=TC.orderMemo[k]; if(!memo||!memo.length) return;
    var $b=$('#tcLanes .tc-lane[data-kind="'+k+'"] .tc-lane-b');
    memo.forEach(function(key){
      var $c=$b.find('.tc-card[data-key="'+key.replace(/"/g,'')+'"]');
      if($c.length) $b.append($c);          // 依記憶的順序逐一搬到最後＝還原順序
    });
  });
}

function tcRender(){
  var d=TC.data, h='';
  TC_KINDS.forEach(function(k){
    var L=d.lanes[k];
    h+='<div class="tc-lane" data-kind="'+k+'"><div class="tc-lane-h">'+esc(L.name)
      +'<span>'+(L.total>L.rows.length ? '顯示 '+nf(L.rows.length)+' / 共 '+nf(L.total)
                                       : '共 '+nf(L.total))+'</span></div><div class="tc-lane-b">';
    if(!L.rows.length) h+='<div class="tc-empty">沒有資料</div>';
    L.rows.forEach(function(n){ h+=tcCard(n,k); });
    h+='</div></div>';
  });
  $('#tcLanes').html(h);
  tcApplyMemo();
  var p=d.part||{};
  $('#tcInfo').html('料號 <b>'+esc(p.part_no||'')+'</b>'
    +(p.client?'　客戶 <b>'+esc(p.client)+'</b>':'')
    +'　每欄上限 '+nf(d.limit)+' 筆'
    +(TC.canLink?'':'　<span style="color:#DD5138;">（你沒有建立對應的權限，僅可檢視）</span>'));
  var tot=0; TC_KINDS.forEach(function(k){ tot+=d.lanes[k].total; });
  $('#tcFoot').text('五欄合計 '+nf(tot)+' 筆，已建立對應 '+nf((d.links||[]).length)+' 條');
}

function tcCard(n,kind){
  var h='<div class="tc-card'+(n.closed?' tc-closed':'')+'" data-key="'+n.key+'" data-kind="'+kind
      +'" draggable="true" style="border-left-color:'+n.color+';">'
    +'<div class="tc-c-h"><span class="tc-grip" title="拖這裡可調整這一欄的順序">⠿</span>'
    +'<b>'+esc(n.no||'—')+'</b><span class="tc-date">'+esc(dispDate(n.date))+'</span></div>'
    +'<div class="tc-c-q">數量 <b>'+nf(n.qty)+'</b>'
    +(n.price?'　<i>單價 '+np(n.price)+'</i>':'')
    +(n.closed?'<span class="tc-tag">已結案</span>':'')
    +(n.part?'<span class="tc-tag">'+esc(n.part)+'</span>':'')
    +'</div>';
  (TC_BARS[kind]||[]).forEach(function(sp){ h+=tcBarRow(n,sp); });
  return h+'</div>';
}

function tcBarRow(n,sp){
  var ls=(TC.linksBy[n.key]||[]).filter(function(l){
    return l.type===sp.type && (sp.side==='a' ? l.a===n.key : l.b===n.key); });
  var sum=0; ls.forEach(function(l){ sum+=l.qty; });
  var base=Math.max(n.qty||0, sum) || 1;
  var over=(n.qty>0 && sum>n.qty);
  var bar='';
  ls.forEach(function(l){
    var other=TC.nodes[sp.side==='a'?l.b:l.a];
    var col=other?other.color:'#C7B192';
    bar+='<i class="tc-seg" style="width:'+(l.qty/base*100)+'%;background:'+col+';"'
      +' data-link="'+l.type+'|'+l.a+'|'+l.b+'"'
      +' title="'+esc((other?other.no:'（未載入的單據）')+'　'+nf(l.qty)
        +(l.src==='legacy'?'（來自舊欄位）':'')+'　點一下可改分配量或解除')+'"></i>';
  });
  if(sum<base) bar+='<i class="tc-seg tc-seg-free" style="width:'+((base-sum)/base*100)+'%;"></i>';
  return '<div class="tc-bar-row"><span class="tc-bl">'+sp.lab+'</span>'
    +'<div class="tc-bar">'+bar+'</div>'
    +'<span class="tc-bn'+(over?' over':'')+'">'+nf(sum)+'/'+nf(n.qty)+'</span></div>';
}

/* ── 滑過卡片：把相關單據一起打亮，其餘變淡 ─────────────── */
$(document).on('mouseenter','#tcLanes .tc-card',function(){
  var key=$(this).data('key'), rel={};
  rel[key]=1;
  (TC.linksBy[key]||[]).forEach(function(l){ rel[l.a]=1; rel[l.b]=1; });
  $('#tcLanes .tc-card').each(function(){
    var k=$(this).data('key');
    $(this).toggleClass('tc-hi', !!rel[k]).toggleClass('tc-dim', !rel[k]);
  });
  $('#tcLanes .tc-seg[data-link]').each(function(){
    var p=String($(this).attr('data-link')).split('|');
    $(this).toggleClass('tc-seg-over', p[1]===key||p[2]===key);
  });
}).on('mouseleave','#tcLanes .tc-card',function(){
  $('#tcLanes .tc-card').removeClass('tc-hi tc-dim');
  $('#tcLanes .tc-seg').removeClass('tc-seg-over');
});

/* ── 拖曳：抓 ⠿＝同欄調順序，抓卡片本體＝跨欄建立對應 ───── */
$(document).on('mousedown','#tcLanes .tc-grip',function(){ TC.gripDown=true; });
$(document).on('mouseup','#tcLanes',function(){ setTimeout(function(){ TC.gripDown=false; },0); });

$(document).on('dragstart','#tcLanes .tc-card',function(e){
  TC.dragKey=$(this).data('key');
  TC.dragMode=TC.gripDown?'reorder':'link';
  $(this).addClass('tc-drag');
  try{ e.originalEvent.dataTransfer.setData('text/plain',TC.dragKey);
       e.originalEvent.dataTransfer.effectAllowed='move'; }catch(err){}
});
$(document).on('dragend','#tcLanes .tc-card',function(){
  $('#tcLanes .tc-card').removeClass('tc-drag tc-over');
  $('#tcLanes .tc-lane').removeClass('tc-drop');
  TC.dragKey=''; TC.dragMode=''; TC.gripDown=false;
});
$(document).on('dragover','#tcLanes .tc-card',function(e){
  if(!TC.dragKey) return;
  var src=TC.nodes[TC.dragKey], dst=TC.nodes[$(this).data('key')];
  if(!src||!dst||src.key===dst.key) return;
  if(TC.dragMode==='reorder'){
    if($(this).data('kind')!==$('#tcLanes .tc-card[data-key="'+TC.dragKey+'"]').data('kind')) return;
    e.preventDefault();
    // 即時搬移，拖到哪就排到哪（純畫面順序，不寫回資料庫）
    var $d=$('#tcLanes .tc-card[data-key="'+TC.dragKey+'"]'), $t=$(this);
    var r=this.getBoundingClientRect();
    if(e.originalEvent.clientY < r.top+r.height/2) $t.before($d); else $t.after($d);
    return;
  }
  if(!TC.canLink) return;
  if(!tcPair($(this).data('kind'), $('#tcLanes .tc-card[data-key="'+TC.dragKey+'"]').data('kind'))) return;
  e.preventDefault();
  $(this).addClass('tc-over');
}).on('dragleave','#tcLanes .tc-card',function(){ $(this).removeClass('tc-over'); });

$(document).on('drop','#tcLanes .tc-card',function(e){
  e.preventDefault();
  $(this).removeClass('tc-over');
  if(TC.dragMode!=='link'||!TC.dragKey) return;
  if(!TC.canLink){ toast('你沒有建立對應的權限', true); return; }
  var a=TC.nodes[TC.dragKey], b=TC.nodes[$(this).data('key')];
  if(!a||!b) return;
  var pr=tcPair(a.kind, b.kind);
  if(!pr){ toast('這兩種單據之間沒有可建立的對應', true); return; }
  // pr[1] 是這種連結的「來源種類」，據此決定誰是 from、誰是 to
  var from=(a.kind===pr[1])?a:b, to=(a.kind===pr[1])?b:a;
  tcOpenQty(pr[0], from, to, a.kind===pr[1]?a.kind:b.kind);
});

/* ── 點彩色長條＝改分配量或解除 ─────────────────────────── */
$(document).on('click','#tcLanes .tc-seg[data-link]',function(e){
  e.stopPropagation();
  var p=String($(this).attr('data-link')).split('|');
  var l=(TC.data.links||[]).filter(function(x){
    return x.type===p[0]&&x.a===p[1]&&x.b===p[2]; })[0];
  if(!l) return;
  var from=TC.nodes[l.a], to=TC.nodes[l.b];
  if(!from||!to){ toast('對方那張單不在目前載入的範圍內，請放寬日期或筆數再試', true); return; }
  tcOpenQty(l.type, from, to, from.kind, l.qty);
});

/* ── 分配數量跳窗 ───────────────────────────────────────── */
function tcFree(node, type, side, exceptQty){
  var ls=(TC.linksBy[node.key]||[]).filter(function(l){
    return l.type===type && (side==='a'?l.a===node.key:l.b===node.key); });
  var sum=0; ls.forEach(function(l){ sum+=l.qty; });
  return (node.qty||0) - sum + (exceptQty||0);
}
function tcOpenQty(type, from, to, srcKind, existQty){
  var isEdit=(existQty!==undefined && existQty!==null);
  TC.cur={type:type, from:from, to:to, srcKind:srcKind, isEdit:isEdit};
  var noQty=(type==='quote_order');
  var fa=noQty?0:tcFree(from,type,'a',isEdit?existQty:0);
  var fb=noQty?0:tcFree(to,  type,'b',isEdit?existQty:0);
  $('#tqTitle').text(isEdit?'調整對應':'建立對應');
  $('#tqInfo').html('<b>'+esc(from.no)+'</b>（'+esc(from.kindName||tcKindName(from.kind))+'　數量 '+nf(from.qty)+'）'
    +' <span style="color:#8A5A2B;">→</span> '
    +'<b>'+esc(to.no)+'</b>（'+esc(tcKindName(to.kind))+'　數量 '+nf(to.qty)+'）'
    + (noQty ? '<div class="mt-note" style="margin-top:4px;">報價單不分配數量：一份報價本來就會對應到很多張訂單。</div>'
             : '<div class="mt-note" style="margin-top:4px;">可分配上限：'+esc(from.no)+' 還剩 <b>'+nf(fa)+'</b>、'
               +esc(to.no)+' 還剩 <b>'+nf(fb)+'</b></div>')
    + ((from.part&&to.part&&from.part!==to.part)
        ? '<div style="color:#DD5138;font-size:12px;margin-top:4px;">料號不同（'+esc(from.part)+' ↔ '+esc(to.part)
          +'）—— 若是組合件拆件請確認無誤</div>' : ''));
  $('#tqQty').prop('disabled',noQty).val(noQty?'':(isEdit?existQty:Math.max(1,Math.min(fa,fb))));
  $('#tqHint').text(noQty?'':'建議值＝兩邊剩餘量取小');
  $('#tqErr').text('');
  $('#btnTqDel').toggle(!!isEdit);
  openMask('mkTcQty');
}
function tcKindName(k){
  return {quote:'報價單',order:'訂單',bom:'製令',ship:'出貨單',ret:'退貨單'}[k]||k;
}
/* 前端即時擋一次（後端 tc_link() 同規則再擋一次，鐵律8） */
$('#tqQty').on('input',function(){
  var c=TC.cur; if(!c||c.type==='quote_order') return;
  var v=parseInt($(this).val(),10)||0;
  var fa=tcFree(c.from,c.type,'a',c.isEdit?tcCurQty():0);
  var fb=tcFree(c.to,  c.type,'b',c.isEdit?tcCurQty():0);
  var msg='';
  // 兩邊都超過時報「比較緊」的那個上限，使用者才知道到底能填多少
  if(v<=0) msg='分配數量必須大於 0';
  else if(v>fa||v>fb){
    msg=(fa<=fb) ? (c.from.no+' 只剩 '+nf(fa)+' 可分配')
                 : (c.to.no+' 只剩 '+nf(fb)+' 可分配');
  }
  $('#tqErr').text(msg);
  $(this).toggleClass('over',!!msg);
});
function tcCurQty(){
  var c=TC.cur; if(!c) return 0;
  var l=(TC.data.links||[]).filter(function(x){
    return x.type===c.type&&x.a===c.from.key&&x.b===c.to.key; })[0];
  return l?l.qty:0;
}
$('#btnTqOk').on('click',function(){
  var c=TC.cur; if(!c) return;
  // 報價→訂單不拆量（一份報價本來就會被很多張訂單引用），送 0 ＝分配表存「不拆量」
  var q=(c.type==='quote_order')?0:(parseInt($('#tqQty').val(),10)||0);
  if(c.type!=='quote_order'){
    $('#tqQty').trigger('input');
    if($('#tqErr').text()!==''){ toast($('#tqErr').text(), true); return; }
  }
  var $b=$(this).prop('disabled',true);
  $.post(API+'?action=chain_link',{csrf:CSRF, type:c.type, from_id:c.from.id, to_id:c.to.id,
                                   qty:q, src_kind:c.srcKind},function(r){
    $b.prop('disabled',false);
    if(!r.ok){ toast(esc(r.error||'建立失敗'), true); return; }
    toast(esc(r.message)+((r.warn&&r.warn.length)?'（'+esc(r.warn.join('；'))+'）':''));
    closeMask('mkTcQty'); tcLoad();
  },'json').fail(function(){ $b.prop('disabled',false); toast('建立失敗', true); });
});
$('#btnTqDel').on('click',function(){
  var c=TC.cur; if(!c) return;
  if(!confirm('確定解除「'+c.from.no+' → '+c.to.no+'」這條對應？')) return;
  var $b=$(this).prop('disabled',true);
  $.post(API+'?action=chain_unlink',{csrf:CSRF, type:c.type, from_id:c.from.id, to_id:c.to.id,
                                     src_kind:c.srcKind},function(r){
    $b.prop('disabled',false);
    if(!r.ok){ toast(esc(r.error||'解除失敗'), true); return; }
    toast(esc(r.message)); closeMask('mkTcQty'); tcLoad();
    if(r.orphan_is_id && confirm('這張出貨單現在沒有綁任何訂單。\n要現在開啟「出貨單綁定」重新綁到正確的訂單嗎？')) openShipBind(0, r.orphan_is_id);
  },'json').fail(function(){ $b.prop('disabled',false); toast('解除失敗', true); });
});

/* ── 角色設定（僅全站管理員）：走全站共用 Roles_API，角色歸屬 module='shipping' ── */
if(CAN_IS_ADMIN){
  var RS_API='../../src/store/Roles_API.php', rsSel=0;
  $('#btnRoleSet').on('click',function(){ openMask('mkRoleSet'); rsLoad(); });
  function rsLoad(){
    $('#rsList').html('<div style="padding:14px;color:#8a6d45;">載入中…</div>');
    $.get(RS_API,{action:'get_roles',module:'shipping'},function(res){
      if(!res.success){ $('#rsList').html('<div style="padding:14px;color:#B8431F;">載入失敗</div>'); return; }
      var h='';
      res.data.forEach(function(r){
        var sys=(r.is_system==1);
        h+='<div class="rs-item" data-id="'+r.role_id+'" data-sys="'+(sys?1:0)+'" data-name="'+esc(r.role_name)+'" style="padding:7px 10px;cursor:pointer;border-bottom:1px solid #f0e6d6;display:flex;align-items:center;'+(rsSel==r.role_id?'background:#F7E0BD;font-weight:bold;':'')+'">'
          +'<span style="flex:1;">'+esc(r.role_name)+(sys?' <span style="font-size:10px;background:#F0A24B;color:#5a2d0c;padding:0 4px;border-radius:3px;">系統</span>':'')+'</span>'
          +(sys?'':'<button type="button" class="rs-ren" title="改名" style="border:0;background:none;cursor:pointer;color:#8a5a2b;"><i class="fa fa-pencil"></i></button>'
                 +'<button type="button" class="rs-del" title="刪除" style="border:0;background:none;cursor:pointer;color:#B8431F;"><i class="fa fa-times"></i></button>')
          +'</div>';
      });
      $('#rsList').html(h||'<div style="padding:14px;color:#8a6d45;">尚無角色</div>');
    },'json');
  }
  function rsPick(id,sys,name){
    rsSel=id;
    $('#rsList .rs-item').css({background:'','font-weight':''}).filter('[data-id="'+id+'"]').css({background:'#F7E0BD','font-weight':'bold'});
    $('#rsHead').text('設定功能：'+name); $('#rsFoot').show(); $('.rs-cb').prop('checked',false);
    var locked=!!sys;
    $('.rs-cb').prop('disabled',locked); $('#rsSave').prop('disabled',locked);
    if(locked){ $('.rs-cb').prop('checked',true); $('#rsNote').text('系統角色擁有全部功能，不可修改'); return; }
    $('#rsNote').text('');
    $.get(RS_API,{action:'get_role_features',role_id:id},function(res){
      if(res.success&&res.data) res.data.forEach(function(c){ $('.rs-cb[value="'+c+'"]').prop('checked',true); });
    },'json');
  }
  $(document).on('click','#rsList .rs-item',function(){ rsPick(+$(this).data('id'),+$(this).data('sys'),String($(this).data('name'))); });
  $(document).on('click','#rsList .rs-ren',function(e){
    e.stopPropagation(); var $i=$(this).closest('.rs-item'), id=+$i.data('id'), old=String($i.data('name'));
    var nm=prompt('修改角色名稱',old); if(nm===null) return; nm=$.trim(nm); if(!nm||nm===old) return;
    $.post(RS_API,{action:'save_role',role_id:id,role_name:nm},function(r){
      if(!r.success){ toast(esc(r.message||'修改失敗'),true); return; } toast('角色名稱已更新');
      if(rsSel==id) $('#rsHead').text('設定功能：'+nm); rsLoad();
    },'json');
  });
  $(document).on('click','#rsList .rs-del',function(e){
    e.stopPropagation(); var $i=$(this).closest('.rs-item'), id=+$i.data('id'), nm=String($i.data('name'));
    if(!confirm('刪除角色「'+nm+'」？\n此角色的功能設定將一併刪除，已指派此角色的人員會失去對應權限。')) return;
    $.post(RS_API,{action:'delete_role',role_id:id},function(r){
      if(!r.success){ toast(esc(r.message||'刪除失敗'),true); return; }
      if(rsSel==id){ rsSel=0; $('#rsHead').text('← 請選擇角色'); $('#rsFoot').hide(); $('.rs-cb').prop('checked',false); }
      rsLoad();
    },'json');
  });
  $('#rsAdd').on('click',function(){
    var nm=prompt('請輸入新角色名稱（例：業務助理、倉管）'); if(nm===null) return; nm=$.trim(nm);
    if(!nm){ toast('角色名稱不可空白',true); return; }
    $.post(RS_API,{action:'save_role',role_name:nm,module:'shipping'},function(r){
      if(!r.success){ toast(esc(r.message||'新增失敗'),true); return; }
      rsSel=r.role_id; rsLoad(); setTimeout(function(){ rsPick(+r.role_id,0,nm); },350);
    },'json');
  });
  $('#rsSave').on('click',function(){
    if(!rsSel) return; var codes=[]; $('.rs-cb:checked').each(function(){ codes.push($(this).val()); });
    $.post(RS_API,{action:'save_role_features',role_id:rsSel,features:JSON.stringify(codes)},function(r){
      toast(r.success?'角色設定已儲存':esc(r.message||'儲存失敗'),!r.success);
    },'json');
  });
}

$('#btnRoleHelp').on('click',function(){ openMask('mkRole'); });

init();
})(jQuery);
</script>
</body>
</html>
