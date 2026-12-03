<?php
/**
 * views/ACC/receipt.php — 收款與沖帳（會計模組第四步）
 *
 * 彈性沖帳：一筆收款可沖多張發票、一張發票可被多筆收款分次沖，支援部分收款與尾款。
 * 沒沖完的部分視為「暫收款」，會列在未分配欄位提醒。折讓單以負數參與抵扣。
 *
 * 三道守門（後端 acc_alloc_save 內）：
 *   1) 沖帳總額不可超過收款金額
 *   2) 單張發票不可超過其未收餘額
 *   3) 發票客戶必須與收款單客戶一致
 *
 * 資料一律走 src/store/Acc_API.php；權限 acc_lib.php（roles module='accounting'）
 */
session_start();
if (!isset($_SESSION['userName'])) {
    $_SESSION['lastpage'] = "../../views/ACC/receipt.php";
    header("Location:../../index.php");
    exit;
}
include_once '../../src/common/_config.php';
include_once '../../src/common/DBConnection.php';
include_once '../../src/common/acc_lib.php';

$db = (new DBConnection())->getPDO();
acc_ensure_schema($db);
$accUser = acc_current_user($db);
$perms   = acc_perms($db, $accUser);
$roleLbl = $perms['isAdmin'] ? '管理者'
         : ($perms['canAdmin'] ? '會計管理員'
         : ($perms['canEdit'] ? '會計登錄'
         : ($perms['canView'] ? '會計檢閱' : '無權限')));
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>收款與沖帳</title>
<link href="../../resource/css/bootstrap.css" rel="stylesheet">
<link href="../../resource/css/font-awesome.css" rel="stylesheet">
<link href="../../resource/css/nprogress.css" rel="stylesheet">
<link href="../../resource/css/custom.css" rel="stylesheet">
<style>
:root{
  --a-line:#E8D5B5; --a-line2:#D8BE93; --a-bg:#FDF8EF; --a-bg2:#FFF7E8;
  --a-ink:#5b3a1e; --a-ink2:#8a6d45; --a-brand:#8A5A2B;
  --a-acc:#F0A24B; --a-acc-d:#d98a33; --a-ok:#F7E0BD; --a-bad:#DD5138;
}
#sidebar-menu{visibility:hidden;}
.right_col .page-title{margin:8px 0 4px;overflow:hidden;}

.a-bar{display:flex;flex-wrap:wrap;gap:6px;align-items:center;clear:both;
  border:1.5px solid var(--a-line);border-radius:8px;padding:8px 10px;margin-bottom:8px;background:var(--a-bg);}
.a-bar label{margin:0;font-size:13px;color:var(--a-ink);font-weight:normal;}
.a-bar input[type=text],.a-bar input[type=date],.a-bar input[type=number],.a-bar select,.a-bar button{
  height:32px;font-size:13px;line-height:1;padding:0 10px;border:1px solid var(--a-line2);
  border-radius:4px;background:#fff;color:var(--a-ink);}
.a-bar input[type=number]{-moz-appearance:textfield;appearance:textfield;}
.a-bar input[type=number]::-webkit-outer-spin-button,
.a-bar input[type=number]::-webkit-inner-spin-button{-webkit-appearance:none;margin:0;}
.a-bar button{cursor:pointer;}
.a-bar button:hover{background:var(--a-ok);}
.a-bar .btn-warm{background:var(--a-acc);color:#fff;border-color:var(--a-acc-d);font-weight:bold;}
.a-bar .btn-warm:hover{background:var(--a-acc-d);}
.a-role{margin-left:auto;font-size:13px;color:var(--a-ink);background:var(--a-ok);
  border-radius:12px;padding:5px 12px;white-space:nowrap;}
.a-role .fa-question-circle{cursor:pointer;color:#b5762a;margin-left:5px;}

.a-stat{display:flex;flex-wrap:wrap;gap:20px;align-items:center;margin-bottom:8px;
  border:1.5px solid var(--a-line);border-radius:8px;padding:9px 14px;background:var(--a-bg2);}
.a-stat .n{font-size:19px;font-weight:bold;color:var(--a-brand);}
.a-stat .n.big{font-size:23px;}
.a-stat .n.bad{color:var(--a-bad);}
.a-stat .l{font-size:12px;color:var(--a-ink2);}
.a-stat .sep{width:1px;height:30px;background:var(--a-line);}

.a-pager{display:flex;justify-content:flex-end;align-items:center;gap:6px;margin-bottom:4px;font-size:13px;color:var(--a-ink);}
.a-pager button{height:26px;min-width:28px;padding:0 8px;border:1px solid var(--a-line2);
  background:#fff;border-radius:4px;cursor:pointer;color:var(--a-ink);}
.a-pager button:hover:not(:disabled){background:var(--a-ok);}
.a-pager button.on{background:var(--a-acc);color:#fff;border-color:var(--a-acc-d);font-weight:bold;}
.a-pager button:disabled{opacity:.4;cursor:default;}
.a-pager select{height:26px;border:1px solid var(--a-line2);border-radius:4px;font-size:12px;}

.a-wrap{overflow-x:auto;border:1px solid var(--a-line);border-radius:6px;background:#fff;}
table.a-t{width:100%;border-collapse:collapse;font-size:13px;}
table.a-t th,table.a-t td{border:1px solid #EADFC8;padding:4px 7px;white-space:nowrap;text-align:center;}
table.a-t thead th{position:sticky;top:0;z-index:2;background:var(--a-ok);color:var(--a-ink);font-weight:bold;}
table.a-t td.l{text-align:left;}
table.a-t td.r{text-align:right;}
table.a-t tbody tr:nth-child(even){background:#FFFCF6;}
table.a-t tbody tr:hover{background:#FDF2E0;}

.pill{display:inline-block;padding:1px 8px;border-radius:9px;font-size:11px;line-height:17px;}
.p-full{background:var(--a-ok);color:#6b4522;}
.p-part{background:var(--a-acc);color:#fff;}
.p-none{background:var(--a-bad);color:#fff;}
.dt-ALLOWANCE{background:var(--a-bad);color:#fff;}
.btn-mini{height:24px;padding:0 8px;border:1px solid var(--a-line2);border-radius:4px;
  background:#fff;cursor:pointer;color:var(--a-ink);font-size:12px;}
.btn-mini:hover{background:var(--a-ok);}

.a-mask{display:none;position:fixed;top:0;left:0;right:0;bottom:0;width:100%;height:100%;
  background:rgba(60,40,20,.45);z-index:9999;overflow:auto;padding:34px 12px;}
.a-mask.show{display:block;}
.a-modal{background:#fff;border-radius:8px;width:900px;max-width:100%;margin:0 auto;
  box-shadow:0 6px 30px rgba(0,0,0,.3);}
.a-modal.narrow{width:620px;}
.a-modal .m-head{background:var(--a-ok);color:var(--a-ink);padding:9px 14px;font-weight:bold;
  border-radius:8px 8px 0 0;display:flex;align-items:center;}
.a-modal .m-close{margin-left:auto;cursor:pointer;font-size:17px;}
.a-modal .m-body{padding:14px;max-height:68vh;overflow:auto;}
.a-modal .m-foot{padding:10px 14px;border-top:1px solid var(--a-line);text-align:right;}
.a-modal .m-foot button{height:32px;padding:0 14px;border:1px solid var(--a-line2);border-radius:4px;
  background:#fff;cursor:pointer;color:var(--a-ink);margin-left:5px;}
.a-modal .m-foot button.go{background:var(--a-acc);color:#fff;border-color:var(--a-acc-d);font-weight:bold;}
.a-modal .m-foot button:disabled{opacity:.45;cursor:default;}

.frm{display:grid;grid-template-columns:100px 1fr 100px 1fr;gap:8px 10px;align-items:center;font-size:13px;color:var(--a-ink);}
.frm input,.frm select{height:31px;border:1px solid var(--a-line2);border-radius:4px;padding:0 8px;
  font-size:13px;color:var(--a-ink);width:100%;}
.frm input[type=number]{-moz-appearance:textfield;appearance:textfield;text-align:right;}
.frm input[type=number]::-webkit-outer-spin-button,
.frm input[type=number]::-webkit-inner-spin-button{-webkit-appearance:none;margin:0;}
.frm .full{grid-column:2 / span 3;}
.frm input.rc-fixed{border-color:transparent;background:transparent;font-weight:bold;text-align:left;padding-left:0;pointer-events:none;}
.frm input[type=number].rc-fixed{text-align:left;}
.frm label{margin:0;font-weight:normal;}

.alloc-in{width:110px;height:25px;text-align:right;border:1px solid var(--a-line2);
  border-radius:4px;font-size:12.5px;padding:0 5px;color:var(--a-ink);
  -moz-appearance:textfield;appearance:textfield;}
.alloc-in::-webkit-outer-spin-button,.alloc-in::-webkit-inner-spin-button{-webkit-appearance:none;margin:0;}
.alloc-in:focus{border-color:var(--a-acc);background:#FFFBF3;outline:none;}
.alloc-in.over{border-color:var(--a-bad);background:#FDECE7;}

.info{background:var(--a-bg2);border-left:5px solid var(--a-acc);color:var(--a-ink);
  padding:8px 12px;border-radius:4px;font-size:13px;margin-bottom:8px;line-height:1.6;}
.warn{background:#FBE3DC;color:#7a2c17;border-left:5px solid var(--a-bad);
  padding:8px 12px;border-radius:4px;font-size:13px;margin-bottom:8px;}

.a-msg{position:fixed;top:64px;right:18px;z-index:12000;min-width:250px;max-width:440px;
  padding:11px 15px;border-radius:6px;display:none;font-size:14px;box-shadow:0 3px 12px rgba(0,0,0,.2);}
.a-msg.ok{background:#F7E0BD;color:#5b3a1e;border-left:5px solid var(--a-acc);}
.a-msg.bad{background:#FBE3DC;color:#7a2c17;border-left:5px solid var(--a-bad);}
.a-noperm{border:1.5px solid var(--a-line);background:var(--a-bg);border-radius:8px;padding:26px;color:var(--a-ink);}
.a-hint{font-size:11.5px;color:var(--a-ink2);margin-top:5px;line-height:1.6;}
.a-tabs{display:flex;gap:0;margin-bottom:10px;clear:both;border-bottom:2px solid var(--a-acc);}
.a-tabs button{border:1px solid var(--a-line2);border-bottom:0;background:#F3E7D2;color:var(--a-ink2);
  padding:8px 20px;font-size:14px;cursor:pointer;border-radius:6px 6px 0 0;margin-right:3px;}
.a-tabs button.on{background:var(--a-acc);color:#fff;font-weight:bold;border-color:var(--a-acc-d);}
.od{color:#DD5138;font-weight:bold;}
table.a-t tr.row-od td{background:#FBE3E0;}
table.a-t td.amt-hit{background:#FFF3C4;}
.star{float:left;color:#DD5138;font-weight:bold;margin-right:14px;}
table.a-t tr.row-sel td{background:#DDEFD0;}
.tk{display:inline-block;padding:1px 9px;border-radius:10px;font-size:12px;line-height:16px;font-weight:bold;}
.tk-month{background:#F7E0BD;color:#6B4A1E;}
.tk-next{background:#F0A24B;color:#4A2A0A;}
.tk-none{background:#DD5138;color:#fff;}
.tk-days{background:#8C5A2B;color:#fff;}
.tk-ded{background:#FBE3E0;color:#9A2F1F;border:1px solid #E9B7AE;margin-left:4px;}
.frm .sub{grid-column:1 / span 4;font-size:12px;color:var(--a-ink2);border-top:1px dashed var(--a-line);padding-top:4px;margin-top:2px;}
.frm .hide{display:none !important;}
.rc-hint{grid-column:2 / span 3;font-size:12px;color:var(--a-ink2);}
.sub-h{margin:12px 0 6px;font-weight:bold;font-size:13.5px;color:var(--a-ink);border-top:1px dashed var(--a-line);padding-top:8px;}
.rl-tbl td{padding:3px 4px;vertical-align:middle;}
.rl-tbl input,.rl-tbl select{height:29px;border:1px solid var(--a-line2);border-radius:4px;padding:0 6px;font-size:13px;width:100%;box-sizing:border-box;}
.rl-tbl input.rl-amt{text-align:right;}
.rl-tbl .two{display:flex;gap:4px;}
.rv-sec{margin:0 0 14px;}
.rv-sec h5{margin:0 0 6px;font-size:14px;color:var(--a-ink);}
.rv-t{width:100%;border-collapse:collapse;font-size:13px;}
.rv-t th,.rv-t td{border:1px solid var(--a-line);padding:4px 8px;}
.rv-t th{background:var(--a-bg2);}
.rv-t td.r{text-align:right;}
.rv-f{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-top:8px;}
.rv-f input,.rv-f select{height:30px;border:1px solid var(--a-line2);border-radius:4px;padding:0 6px;}

@media print{
  .a-bar,.a-pager,.a-mask,.nav_menu,.left_col,footer{display:none !important;}
  .right_col{margin:0 !important;padding:0 !important;}
  table.a-t thead th{position:static;}
}
</style>
</head>
<body class="nav-sm">
<div class="container body">
<div class="main_container">
  <?php include '../partPage/sideAndTopBarMenu.html' ?>
  <div class="right_col" role="main">
    <div class="page-title" style="display:flex;align-items:center;flex-wrap:wrap;">
      <h2 style="margin:6px 0;"><i class="fa fa-money" style="color:#F0A24B;"></i> 收款與沖帳
        <small style="color:#8a6d45;">一筆收款可沖多張發票、一張發票可分次收；沒沖完的部分視為暫收款</small></h2>
    </div>
    <div class="clearfix"></div>

<?php if (!$perms['canView']): ?>
    <div class="a-noperm">
      <h4><i class="fa fa-lock"></i> 無會計模組檢閱權限</h4>
      <p>請洽管理者於「使用者權限設定」指派「會計檢閱／會計登錄／會計管理員」角色。</p>
    </div>
<?php else: ?>
    <div class="a-tabs">
      <button class="tab-btn on" data-tab="due"><i class="fa fa-clock-o"></i> 1. 待收款（請款日期／應入帳日期）</button>
      <button class="tab-btn" data-tab="rc"><i class="fa fa-money"></i> 2. 收款單與沖帳</button>
    </div>

    <div id="paneDue">
      <div class="a-bar">
        <input type="text" id="dueKw" placeholder="客戶名稱／客戶ID／發票號碼" style="width:200px;">
        <label><input type="checkbox" id="dueOver"> 只看已逾期</label>
        <label><input type="checkbox" id="dueGt"> 只看未收餘額＞含稅金額</label>
        <input type="text" id="dueAmt" placeholder="金額（含稅／未收）：1000 或 1000~5000" style="width:250px;" data-eg-hint="填一個數字＝金額含該數字；填 最小~最大＝區間。同時比對含稅金額與未收餘額">
        <button id="btnDueLoad" class="btn-warm"><i class="fa fa-refresh"></i> 重新載入</button>
        <?php if ($perms['canEdit']): ?>
        <button id="btnDueRecv" disabled><i class="fa fa-money"></i> 登錄收款（勾選的發票）</button>
        <?php endif; ?>
        <span id="dueSel" style="font-size:13px;color:#8a6d45;"></span>
      </div>
      <div class="a-stat">
        <div><span class="n" id="dueCnt">—</span> <span class="l">張未收發票</span></div>
        <div><span class="n big" id="dueOpen">—</span> <span class="l">未收餘額</span></div>
        <div><span class="n bad" id="dueOverAmt">—</span> <span class="l">已逾期金額</span></div>
        <div><span class="n bad" id="dueOverCnt">—</span> <span class="l">逾期張數</span></div>
      </div>
      <div class="a-wrap" style="max-height:62vh;overflow:auto;">
        <table class="a-t"><thead><tr><th style="width:30px;"></th><th>客戶</th><th>發票號碼</th><th>發票日期</th>
          <th>帳款月份</th><th>請款日期</th><th>傳票號碼</th><th>收帳條件</th><th>應入帳日期</th><th>逾期</th><th>含稅金額</th><th>未收餘額</th></tr></thead>
          <tbody id="dueBody"><tr><td colspan="12" style="padding:22px;color:#8a6d45;">載入中…</td></tr></tbody></table>
      </div>
      <div class="a-hint">
        <b>請款日期</b>＝該發票明細所屬傳票的傳票日期（還沒開傳票則空白）。
        <b>應入帳日期</b>依客戶主檔的收帳設定自動推算：「依天數」＝發票日期＋天數；「月結／次月結」＝請款日期（傳票日期）＋天數（次月結已含 30 天；尚未開傳票才以帳款月份月底起算）。
        客戶沒填收帳天數時顯示「未設定」，請到主檔管理補齊。
      </div>
    </div>

    <div id="paneRc" style="display:none;">
    <div class="a-bar">
      <label>入帳日</label>
      <input type="date" id="dFrom" style="width:145px;"> ~ <input type="date" id="dTo" style="width:145px;">
      <input type="text" id="kw" placeholder="收款單號／客戶／銀行／支票號" style="width:220px;">
      <label><input type="checkbox" id="onlyUn"> 只看有暫收款的</label>
      <button id="btnSearch" class="btn-warm"><i class="fa fa-search"></i> 查詢</button>
      <span class="a-role">目前角色：<b><?= htmlspecialchars($roleLbl) ?></b>
        <i class="fa fa-question-circle" id="btnRoleHelp" title="角色權限說明"></i></span>
    </div>

    <div class="a-bar" style="background:var(--a-bg2);">
      <?php if ($perms['canEdit']): ?>
      <button id="btnNew" class="btn-warm"><i class="fa fa-plus"></i> 登錄收款</button>
      <?php endif; ?>
      <?php if ($perms['canEdit']): ?>
      <button id="btnBatchVch" class="btn-warm" title="勾選多張收款單（可不同客戶），合併開成一張傳票"><i class="fa fa-files-o"></i> 合併開傳票（<span id="selCnt">0</span>）</button>
      <?php endif; ?>
      <button id="btnExport"><i class="fa fa-file-text-o"></i> 匯出CSV</button>
      <button id="btnPrint"><i class="fa fa-print"></i> 列印／PDF</button>
      <a href="invoice_export.php" style="text-decoration:none;">
        <button type="button"><i class="fa fa-file-text-o"></i> 發票開立與轉出</button></a>
      <a href="voucher.php" style="text-decoration:none;">
        <button type="button"><i class="fa fa-book"></i> 傳票管理</button></a>
      <a href="ar_statement.php" style="text-decoration:none;">
        <button type="button"><i class="fa fa-calculator"></i> 應收對帳單</button></a>
    </div>

    <div class="a-stat">
      <div><span class="n" id="stCount">—</span> <span class="l">筆收款</span></div>
      <div class="sep"></div>
      <div><span class="n big" id="stAmount">—</span> <span class="l">收款總額</span></div>
      <div><span class="n" id="stAlloc">—</span> <span class="l">已沖帳</span></div>
      <div><span class="n bad" id="stUnalloc">—</span> <span class="l">暫收款（未分配）</span></div>
      <div><span class="n" id="stFee">—</span> <span class="l">手續費</span></div>
    </div>

    <div class="a-pager">
      <span id="pgInfo" style="margin-right:auto;color:#8a6d45;"></span>
      每頁 <select id="perPage"><option>5</option><option>10</option><option selected>20</option><option>50</option></select> 筆
      <span id="pgBtns"></span>
    </div>

    <div class="a-wrap">
      <table class="a-t" id="tbl">
        <thead><tr>
          <?php if ($perms['canEdit']): ?><th style="min-width:28px;"><input type="checkbox" id="chkAll" title="全選本頁（已開傳票的不會被勾）"></th><?php endif; ?>
          <th>收款單號</th><th>收款日</th><th>客戶</th><th>方式</th>
          <th>收款金額</th><th>手續費</th><th>已沖帳</th><th>暫收款</th><th>狀態</th>
          <th>銀行／票號</th><th>票期</th><th>備註</th><th>操作</th>
        </tr></thead>
        <tbody id="tbody"><tr><td colspan="14" style="padding:22px;color:#8a6d45;">載入中…</td></tr></tbody>
      </table>
    </div>
    <div class="a-hint">
      「暫收款」＝收了錢但還沒指定要沖哪張發票的金額，點<b>沖帳</b>去分配。
      沖帳時系統會擋下三種錯誤：沖帳總額超過收款金額、單張發票超過其未收餘額、發票客戶與收款單客戶不符。
      折讓單會以負數出現在可沖清單中（等於減少應收）。
    </div>
    </div>
<?php endif; ?>
  </div>
  <?php include '../partPage/footer.html' ?>
</div>
</div>

<?php if ($perms['canEdit']): ?>
<!-- 收款單編輯 -->
<div class="a-mask" id="mkRc"><div class="a-modal" style="width:1060px;max-width:96vw;">
  <div class="m-head"><i class="fa fa-money"></i>&nbsp;<span id="rcTitle">登錄收款</span>
    <span class="m-close" data-close="mkRc">✕</span></div>
  <div class="m-body">
    <div class="frm">
      <label>收款單號</label>
      <div class="full">
        <input type="text" id="rcNo" maxlength="12" data-eg-skip placeholder="ERP：民國年MMDD＋流水3碼，例 1151126001">
        <div class="rc-hint" id="rcNoHint" style="color:#B8470C;">請輸入 ERP 收款單號（民國年＋MMDD＋流水號 3 碼，系統自動加 PI 前綴，例 PI1151126001）；沒輸入就用系統自動單號（RC…）。</div>
      </div>
      <label>客戶 <span style="color:#DD5138;">*</span></label>
      <div class="full">
        <input type="text" id="rcCust" list="custList" placeholder="輸入或選擇客戶簡稱">
        <datalist id="custList"></datalist>
      </div>
      <label>收款日 <span style="color:#DD5138;">*</span></label>
      <input type="date" id="rcDate" data-eg-hint="拿到支票／現金／收到匯款的日期，預設今日，可修改">
      <div class="rc-hint" id="rcTerms"></div>
      <label>應收金額</label>
      <input type="number" id="rcDue" step="0.01" min="0" data-eg-hint="沖帳對象的未收合計；填了之後單筆收款的金額會自動算">
      <label>扣 %</label>
      <input type="text" id="rcPct" inputmode="decimal" maxlength="5" data-eg-skip data-eg-hint="客戶付款時扣的百分比，最多 5%（最多 3 位小數）">
      <span id="rcPctErr" style="grid-column:2 / span 3;font-size:12px;color:#DD5138;display:none;"></span>
      <label>扣款金額</label>
      <input type="number" id="rcDed" step="0.01" min="0" value="0">
      <label>手續費（匯費）</label>
      <input type="number" id="rcFee" step="0.01" min="0" value="0">
      <label>實收金額（合計）</label>
      <input type="text" id="rcAmount" readonly class="rc-fixed" style="font-weight:bold;">
      <div class="rc-hint" id="rcDiff"></div>
    </div>
    <div class="sub-h">對應發票　<span style="font-weight:normal;font-size:12px;color:#8a6d45;">沖帳只能沖這裡列出的發票；有對應發票時，應收金額＝這些發票的未收合計，不可扣%</span></div>
    <div id="rcInvList" style="margin-bottom:6px;"></div>
    <div style="margin-bottom:10px;"><select id="rcInvAdd" data-eg-filter="輸入發票號碼篩選…" style="min-width:300px;"></select>
      <button type="button" class="btn-mini" id="rcInvAddBtn"><i class="fa fa-plus"></i> 加入對應發票</button></div>
    <div class="sub-h">收款明細　<span style="font-weight:normal;font-size:12px;color:#8a6d45;">一張收款單可混合現金／支票／匯款，各自一列；匯款要選本公司入帳帳戶，支票要填票號與票期</span></div>
    <div style="overflow-x:auto;">
    <table class="a-t rl-tbl"><thead><tr>
      <th style="width:92px;">方式</th><th style="width:120px;">金額</th><th style="width:300px;">入帳帳戶／支票號碼</th>
      <th style="width:140px;">票期（到期日）</th><th>開票銀行／客戶銀行帳號</th><th style="width:44px;"></th>
    </tr></thead><tbody id="rlBody"></tbody></table></div>
    <button type="button" class="btn-mini" id="rlAdd" style="margin-top:6px;"><i class="fa fa-plus"></i> 新增一筆收款</button>
    <div class="frm" style="margin-top:10px;">
      <label>備註</label>
      <input type="text" id="rcNote" class="full" maxlength="200">
    </div>
    <div class="a-hint" style="margin-top:8px;">
      實收＝各筆收款金額合計＝應收金額－扣款－手續費；客戶扣款與手續費視為已收，沖帳時可一併沖掉（不會留零頭）。
      支票收進來就可以沖帳；<b>兌現入帳</b>是另一個時點，等銀行入帳後在清單的「傳票」裡「確認入帳」，再開入帳傳票。
    </div>
  </div>
  <div class="m-foot">
    <button data-close="mkRc">取消</button>
    <button class="go" id="btnRcSave"><i class="fa fa-check"></i> 存檔</button>
  </div>
</div></div>

<!-- 收款傳票／支票入帳 -->
<div class="a-mask" id="mkRv"><div class="a-modal" style="width:1040px;max-width:96vw;">
  <div class="m-head"><i class="fa fa-file-text-o"></i>&nbsp;<span id="rvTitle">傳票</span>
    <span class="m-close" data-close="mkRv">✕</span></div>
  <div class="m-body"><div id="rvBody"></div></div>
  <div class="m-foot"><button data-close="mkRv">關閉</button></div>
</div></div>

<!-- 合併開傳票 -->
<div class="a-mask" id="mkBv"><div class="a-modal" style="width:1040px;max-width:96vw;">
  <div class="m-head"><i class="fa fa-files-o"></i>&nbsp;<span>合併收款傳票</span>
    <span class="m-close" data-close="mkBv">✕</span></div>
  <div class="m-body"><div id="bvBody"></div></div>
  <div class="m-foot"><button data-close="mkBv">關閉</button></div>
</div></div>

<!-- 沖帳 -->
<div class="a-mask" id="mkAl"><div class="a-modal">
  <div class="m-head"><i class="fa fa-link"></i>&nbsp;<span id="alTitle">沖帳</span>
    <span class="m-close" data-close="mkAl">✕</span></div>
  <div class="m-body">
    <div id="alHead"></div>
    <div class="a-bar" style="padding:6px 8px;">
      <button id="btnAlAuto">自動由舊到新填滿</button>
      <button id="btnAlClear">清空全部</button>
      <span id="alTally" style="margin-left:auto;font-size:13px;color:#5b3a1e;"></span>
    </div>
    <div id="alBox"></div>
  </div>
  <div class="m-foot">
    <button data-close="mkAl">取消</button>
    <button class="go" id="btnAlSave"><i class="fa fa-check"></i> 儲存沖帳</button>
  </div>
</div></div>
<?php endif; ?>

<!-- 角色說明 -->
<div class="a-mask" id="mkRole"><div class="a-modal narrow">
  <div class="m-head">角色權限說明<span class="m-close" data-close="mkRole">✕</span></div>
  <div class="m-body" style="font-size:13.5px;color:#5b3a1e;line-height:1.9;">
    <b>管理者</b>：固定擁有全部權限。<br>
    <b>會計管理員</b>：會計登錄的全部權限，另可<b>刪除收款單</b>。<br>
    <b>會計登錄</b>：可登錄收款、執行沖帳。<br>
    <b>會計檢閱</b>：僅可查詢與匯出。<br>
    <span style="color:#8a6d45;font-size:12.5px;">角色於「使用者權限設定」頁指派（模組 accounting）。</span>
  </div>
</div></div>

<div class="a-msg" id="msg"></div>

<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/fastclick.js"></script>
<script src="../../resource/js/nprogress.js"></script>
<script src="../../resource/js/custom.min.js"></script>
<script src="../../resource/js/eg_input_rules.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_input_rules.js') ?: time() ?>"></script>
<script>
/* 版型的 #sidebar-menu 預設 visibility:hidden，必須在此恢復，否則整個左側欄不會出現 */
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
var API = '../../src/store/Acc_API.php';
var CAN_EDIT  = <?= $perms['canEdit']  ? 'true' : 'false' ?>;
var CAN_ADMIN = <?= $perms['canAdmin'] ? 'true' : 'false' ?>;
var CAN_REVIEW = <?= !empty($perms['canReview']) ? 'true' : 'false' ?>;

var CSRF = '', rows = [], page = 1, perPage = 20, total = 0, SEL = {};
var alData = null;

function esc(s){ return String(s==null?'':s).replace(/[&<>"']/g,function(c){
  return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
function nf(n){ return Math.round(Number(n)||0).toLocaleString('en-US'); }
function toast(m,bad){
  var $m=$('#msg').removeClass('ok bad').addClass(bad?'bad':'ok').html(m).stop(true,true).fadeIn(150);
  clearTimeout($m.data('t')); $m.data('t',setTimeout(function(){ $m.fadeOut(400); },bad?7000:3800));
}
function openMask(id){ $('#'+id).addClass('show'); }
function closeMask(id){ $('#'+id).removeClass('show'); }
$(document).on('click','[data-close]',function(){ closeMask($(this).data('close')); });
$(document).on('click','.a-mask',function(e){ if(e.target===this) $(this).removeClass('show'); });
$('#btnRoleHelp').on('click',function(){ openMask('mkRole'); });
function qs(o){ return Object.keys(o).map(function(k){ return k+'='+encodeURIComponent(o[k]); }).join('&'); }

/* UI 規則：有值雙擊清空、聚焦全選、Enter 跳下一欄 */
function bindRules($s){
  $s.find('input[type=text],input[type=date],input[type=number]').off('.rr')
    .on('focus.rr',function(){ if(this.value!=='') try{ this.select(); }catch(e){} })
    .on('dblclick.rr',function(){ if(this.value!==''){ this.value=''; $(this).trigger('change'); } })
    .on('keydown.rr',function(e){
      if(e.key==='Enter'){
        e.preventDefault();
        var $f=$s.find('input,select').filter(':visible:not([disabled])');
        var i=$f.index(this);
        if(i>=0 && i<$f.length-1) $f.eq(i+1).focus(); else $s.closest('.a-modal').find('.m-foot .go').click();
      }
    });
}

/* ══ 分頁與待收款清單 ══ */
$('.tab-btn').on('click',function(){
  var t=$(this).data('tab'); $('.tab-btn').removeClass('on'); $(this).addClass('on');
  $('#paneDue').toggle(t==='due'); $('#paneRc').toggle(t==='rc');
  if(t==='due') loadDue(); else if(typeof load==='function') load();
});
var dueRows=[], dueSel={};
function dd(s){ return s?String(s).replace(/-/g,'.'):''; }
/* 沖帳上限：新版收款單（settle_extra=1）含客戶扣款與匯費；舊收款單＝收款金額 */
function rcCap(rc){ var a=Number(rc.amount)||0; return Number(rc.settle_extra)? a+(Number(rc.deduct_amt)||0)+(Number(rc.fee)||0) : a; }
function loadDue(){
  $('#dueBody').html('<tr><td colspan="12" style="padding:22px;color:#8a6d45;">查詢中…</td></tr>');
  $.post(API+'?action=rcpt_due_list',{},function(r){
    if(!r.ok){ toast(esc(r.error||'查詢失敗'), true); return; }
    dueRows=r.rows||[]; dueSel={};
    renderDue();
  },'json').fail(function(){ toast('查詢失敗', true); });
}
/* 收帳條件標記：月結／次月結／依天數 三色，接受扣%顯示「扣 ?%」 */
function termsHtml(v){
  var m=String(v.terms_text||'').match(/(\d+)\s*天/), d=m?m[1]:'';
  var h;
  if(v.terms_kind==='month') h='<span class="tk tk-month">月結</span> '+d+' 天';
  else if(v.terms_kind==='next') h='<span class="tk tk-next">次月結</span> '+d+' 天';
  else if(v.terms_kind==='days') h='<span class="tk tk-days">依天數</span> '+d+' 天';
  else h='<span class="tk tk-none">'+esc(v.terms_text)+'</span>';
  if(v.allow_deduct){ var p=Number(v.deduct_pct)||0; h+='<span class="tk tk-ded">扣 '+(p>0?p:'?')+'%</span>'; }
  return h;
}
/* 前端即時篩選＋排序：逾期置頂（越久越上），其餘依應入帳日期 */
function renderDue(){
  var kw=$.trim($('#dueKw').val()).toLowerCase().split(/\s+/).filter(Boolean), od=$('#dueOver').is(':checked'), gt=$('#dueGt').is(':checked');
  var list=[];
  var aq=$.trim($('#dueAmt').val()).replace(/,/g,''), am=aq.match(/^(\d*\.?\d*)\s*[~\-－～]\s*(\d*\.?\d*)$/), amin=null, amax=null, atxt='';
  if(am){ amin=am[1]===''?null:Number(am[1]); amax=am[2]===''?null:Number(am[2]); if(amin===null&&amax===null) am=null; } else atxt=aq;
  function amtHit(x){ x=Number(x)||0; if(am) return (amin===null||x>=amin)&&(amax===null||x<=amax); return atxt!=='' && String(Math.round(x*100)/100).indexOf(atxt)>=0; }
  var amtOn=!!(am||atxt!=='');
  dueRows.forEach(function(v,i){
    if(od&& !(v.overdue_days>0)) return;
    if(gt && !(Number(v.open)>Number(v.total_amount)+0.005)) return;
    var tot=Number(v.total_amount)||0, opn=Number(v.open)||0;
    if(amtOn && !amtHit(tot) && !amtHit(opn)) return;
    if(kw.length){
      var hay=[v.customer_name,v.customer_id,v.invoice_no,v.voucher_no,v.billing_month].join(' ').toLowerCase();
      for(var k=0;k<kw.length;k++) if(hay.indexOf(kw[k])<0) return;
    }
    list.push(i);
  });
  list.sort(function(a,b){
    var x=dueRows[a], y=dueRows[b], ox=x.overdue_days>0, oy=y.overdue_days>0;
    if(ox!==oy) return ox?-1:1;
    if(ox) return y.overdue_days-x.overdue_days;
    return String(x.due_date||'9999').localeCompare(String(y.due_date||'9999'));
  });
  var cnt=list.length, open=0, ov=0, ovc=0;
  list.forEach(function(i){ var v=dueRows[i]; open+=Number(v.open)||0; if(v.overdue_days>0){ ov+=Number(v.open)||0; ovc++; } });
  $('#dueCnt').text(nf(cnt)); $('#dueOpen').text(nf(open)); $('#dueOverAmt').text(nf(ov)); $('#dueOverCnt').text(nf(ovc));
  var h='';
  if(!list.length) h='<tr><td colspan="12" style="padding:22px;color:#8a6d45;">'+(dueRows.length?'沒有符合篩選的發票':'沒有未收款的已開立發票')+'</td></tr>';
  list.forEach(function(i){
    var v=dueRows[i], tot=Number(v.total_amount)||0, opn=Number(v.open)||0, over=opn>tot+0.005;
    h+='<tr data-i="'+i+'"'+(v.overdue_days>0?' class="row-od"':'')+'><td><input type="checkbox" class="dck"'+(dueSel[i]?' checked':'')+'></td><td class="l">'+esc(v.customer_name)+'</td>'
     +'<td><b>'+esc(v.invoice_no||'')+'</b></td><td>'+dd(v.invoice_date)+'</td><td>'+esc(v.billing_month||'')+'</td>'
     +'<td>'+(v.request_date?dd(v.request_date):'<span style="color:#b09a86;">未開傳票</span>')+'</td>'
     +'<td>'+esc(v.voucher_no||'')+'</td><td class="l" style="font-size:12px;">'+termsHtml(v)+'</td>'
     +'<td>'+(v.due_date?'<b>'+dd(v.due_date)+'</b>':'<span style="color:#b09a86;">未設定</span>')+'</td>'
     +'<td>'+(v.overdue_days>0?'<span class="od">逾期 '+v.overdue_days+' 天</span>':'')+'</td>'
     +'<td class="r'+(amtOn&&amtHit(tot)?' amt-hit':'')+'">'+nf(v.total_amount)+'</td><td class="r'+(amtOn&&amtHit(opn)?' amt-hit':'')+'">'+(over?'<span class="star" title="未收餘額大於含稅金額">★</span>':'')+'<b>'+nf(v.open)+'</b></td></tr>';
  });
  $('#dueBody').html(h); updDue();
}
function updDue(){
  var k=Object.keys(dueSel), amt=0, cust={};
  k.forEach(function(i){ amt+=dueRows[i].open; cust[dueRows[i].customer_name]=1; });
  var nc=Object.keys(cust).length;
  $('#dueSel').text(k.length?('已選 '+k.length+' 張、'+nf(amt)+' 元'+(nc>1?'（跨 '+nc+' 個客戶，一次只能收一個客戶）':'')):'');
  $('#btnDueRecv').prop('disabled', !k.length || nc!==1);
  $('#dueBody').toggleClass('has-sel', k.length>0);
  var cn=nc===1?Object.keys(cust)[0]:null;
  $('#dueBody tr').each(function(){
    var ix=$(this).data('i'), on=!!dueSel[ix];
    $(this).toggleClass('row-sel', on);
    $(this).find('.dck').css('visibility', (cn!==null && !on && dueRows[ix].customer_name!==cn)?'hidden':'visible');
  });
}
$(document).on('change','.dck',function(){
  /* 一次只收一張：勾一筆後其他勾選框隱藏，取消後才恢復 */
  /* 同客戶可多選；已勾選後，其他客戶的勾選框隱藏 */
  var i=$(this).closest('tr').data('i'); if(this.checked) dueSel[i]=1; else delete dueSel[i]; updDue();
});
$('#btnDueLoad').on('click',loadDue);
$('#dueKw').on('input',renderDue).on('keydown',function(e){ if(e.key==='Enter'){ e.preventDefault(); renderDue(); } });
$('#dueOver,#dueGt').on('change',renderDue);
$('#dueAmt').on('input',renderDue);

/* 預設近三個月 */
(function(){
  var t=new Date(), f=new Date(); f.setMonth(f.getMonth()-3);
  $('#dTo').val(t.toISOString().slice(0,10));
  $('#dFrom').val(f.toISOString().slice(0,10));
})();

$.getJSON(API,{action:'meta'},function(r){
  if(!r.ok){ toast(esc(r.error||'初始化失敗'), true); return; }
  CSRF=r.csrf;
  $.getJSON(API,{action:'rcpt_customers'},function(cr){
    if(cr.ok) $('#custList').html((cr.customers||[]).map(function(c){
      return '<option value="'+esc(c.customer_name)+'">'; }).join(''));
  });
  loadDue();
}).fail(function(){ toast('無法連線到會計 API', true); });

function filters(){
  return {date_from:$('#dFrom').val(), date_to:$('#dTo').val(), kw:$('#kw').val(),
          only_unalloc:$('#onlyUn').is(':checked')?1:0, page:page, per_page:perPage};
}

function load(){
  $('#tbody').html('<tr><td colspan="14" style="padding:22px;color:#8a6d45;">查詢中…</td></tr>');
  $.post(API+'?action=rcpt_list', filters(), function(r){
    if(!r.ok){ toast(esc(r.error||'查詢失敗'), true); return; }
    rows=r.rows||[]; total=r.total||0;
    var s=r.summary||{};
    $('#stCount').text(nf(s.count)); $('#stAmount').text(nf(s.amount));
    $('#stAlloc').text(nf(s.allocated)); $('#stUnalloc').text(nf(s.unallocated));
    $('#stFee').text(nf(s.fee));
    render(); renderPager();
  },'json').fail(function(){ toast('查詢失敗', true); });
}

function render(){
  if(!rows.length){
    $('#tbody').html('<tr><td colspan="14" style="padding:22px;color:#8a6d45;">'
      +'此條件下沒有收款紀錄。'+(CAN_EDIT?'按「登錄收款」新增。':'')+'</td></tr>');
    return;
  }
  var h='';
  rows.forEach(function(v,i){
    var st = (v.unallocated<=0.005) ? '<span class="pill p-full">已全數沖帳</span>'
           : (v.allocated>0.005 ? '<span class="pill p-part">部分沖帳</span>'
                                : '<span class="pill p-none">未沖帳</span>');
    h+='<tr data-i="'+i+'" data-id="'+v.receipt_id+'">'
      +(CAN_EDIT?'<td>'+(v.has_rcpt_vch?'<button class="btn-mini rc-vch" data-id="'+v.receipt_id+'" data-no="'+esc(v.receipt_no)+'" title="收款傳票：點開查看／修改" style="color:#5C7A2E;white-space:nowrap;">'+esc(v.rcpt_vch_no||'收款傳票')+'</button>'
          :'<input type="checkbox" class="sel-rc" data-id="'+v.receipt_id+'"'+(SEL[v.receipt_id]?' checked':'')+'>')+'</td>':'')
      +'<td><b>'+esc(v.receipt_no)+'</b></td>'
      +'<td>'+esc(v.receipt_date)+'</td>'
      +'<td class="l">'+esc(v.customer_name)+'</td>'
      +'<td class="l" style="font-size:12px;">'+esc(v.lines_txt||v.method||'')+(Number(v.pending_deposit)>0?' <span class="od">待入帳'+v.pending_deposit+'</span>':'')+'</td>'
      +'<td class="r"><b>'+nf(v.amount)+'</b></td>'
      +'<td class="r">'+(v.fee>0?nf(v.fee):'')+'</td>'
      +'<td class="r">'+nf(v.allocated)+'</td>'
      +'<td class="r">'+(v.unallocated>0.005?'<b style="color:#DD5138;">'+nf(v.unallocated)+'</b>':'')+'</td>'
      +'<td>'+st+'</td>'
      +'<td class="l">'+esc(v.bank||'')+(v.check_no?' / '+esc(v.check_no):'')+(v.remit_account?' / 帳號 '+esc(v.remit_account):'')
        +(Number(v.deduct_amt)>0?' <span class="od">扣'+nf(v.deduct_amt)+'</span>':'')+'</td>'
      +'<td>'+esc(v.check_due||'')+'</td>'
      +'<td class="l" style="font-size:11.5px;">'+esc((v.note||'').substr(0,18))+'</td>'
      +'<td>'
        +(CAN_EDIT?((v.unallocated<=0.005&&v.alloc_cnt)?'':'<button class="btn-mini rc-alloc" data-id="'+v.receipt_id+'">沖帳'
          +(v.alloc_cnt?'('+v.alloc_cnt+')':'')+'</button> ')
          +'<button class="btn-mini rc-edit" data-i="'+i+'">修改</button> '
          +'<button class="btn-mini rc-vch" data-id="'+v.receipt_id+'" data-no="'+esc(v.receipt_no)+'" title="'+esc(v.dep_vch_no||'')+'">入帳傳票'+(v.has_dep_vch?'✓'+(v.dep_vch_no?' '+esc(v.dep_vch_no):''):'')+'</button> ':'')
        +(CAN_ADMIN?'<button class="btn-mini rc-del" data-id="'+v.receipt_id+'">刪除</button>':'')
      +'</td></tr>';
  });
  $('#tbody').html(h);
}

function renderPager(){
  var pages=Math.max(1,Math.ceil(total/perPage));
  if(page>pages) page=pages;
  var from=total?(page-1)*perPage+1:0, to=Math.min(page*perPage,total);
  $('#pgInfo').text('顯示 '+from+'–'+to+'，共 '+nf(total)+' 筆');
  if(pages<=1 && total<=10){ $('#pgBtns').html(''); return; }
  var h='<button data-p="1" '+(page===1?'disabled':'')+'>«</button>'
      +'<button data-p="'+(page-1)+'" '+(page===1?'disabled':'')+'>‹</button>';
  var st=Math.max(1,page-2), en=Math.min(pages,st+4); st=Math.max(1,en-4);
  for(var p=st;p<=en;p++) h+='<button data-p="'+p+'" class="'+(p===page?'on':'')+'">'+p+'</button>';
  h+='<button data-p="'+(page+1)+'" '+(page===pages?'disabled':'')+'>›</button>'
   +'<button data-p="'+pages+'" '+(page===pages?'disabled':'')+'>»</button>';
  $('#pgBtns').html(h);
}
$(document).on('click','#pgBtns button',function(){
  var p=parseInt($(this).data('p'),10); if(p>=1){ page=p; load(); }
});
$('#perPage').on('change',function(){ perPage=parseInt(this.value,10)||20; page=1; load(); });
$('#btnSearch').on('click',function(){ page=1; load(); });
$('#kw').on('keydown',function(e){ if(e.key==='Enter'){ e.preventDefault(); page=1; load(); } });
$('#dFrom,#dTo,#onlyUn').on('change',function(){ page=1; load(); });
$('#btnExport').on('click',function(){
  var f=filters(); delete f.page; delete f.per_page;
  window.location = API+'?action=rcpt_export&'+qs(f);
});
$('#btnPrint').on('click',function(){ window.print(); });

/* ══ 收款單編輯（混合收款：多筆收款明細）══ */
if(CAN_EDIT){
  var editId = 0, rcLegacy=false, rcDedLock=false, ACCTS=[], METHODS=['匯款','支票','現金','信用狀','其他'];
  function acctOpts(sel){
    var h='<option value="">選擇本公司帳戶</option>';
    ACCTS.forEach(function(a){ h+='<option value="'+a.acct_id+'"'+(String(sel)===String(a.acct_id)?' selected':'')+'>'
      +esc(a.code+' '+a.name+(a.bank?'／'+a.bank:'')+'／'+a.account_no)+'</option>'; });
    return h;
  }
  function defAcct(){ var d=ACCTS.filter(function(a){ return Number(a.is_default); })[0]||(ACCTS.length===1?ACCTS[0]:null); return d?d.acct_id:''; }
  function methOpts(sel){ return METHODS.map(function(m){ return '<option'+(m===sel?' selected':'')+'>'+esc(m)+'</option>'; }).join(''); }
  function lineRow(l,i){
    var m=l.method||'匯款', id=Number(l.line_id)||0;
    var dep=l.deposit_date?'<div style="font-size:11px;color:#5C7A2E;">已入帳 '+dd(l.deposit_date)+'</div>':'';
    return '<tr data-i="'+i+'" data-lid="'+id+'">'
      +'<td><select class="rl-m">'+methOpts(m)+'</select></td>'
      +'<td><input type="number" class="rl-amt" step="0.01" min="0" value="'+esc(l.amount===0||l.amount?l.amount:'')+'"></td>'
      +'<td>'+(m==='匯款'?'<select class="rl-acct">'+acctOpts(l.acct_id)+'</select>':'')
        +(m==='支票'?'<input type="text" class="rl-cno" maxlength="30" placeholder="支票號碼" value="'+esc(l.check_no||'')+'">':'')+dep+'</td>'
      +'<td>'+(m==='支票'?'<input type="date" class="rl-due" value="'+esc(l.check_due||'')+'">':'')+'</td>'
      +'<td>'+(m==='支票'?'<div class="two"><input type="text" class="rl-cbank" maxlength="7" inputmode="numeric" placeholder="開票銀行代號(7碼)" data-eg-skip value="'+esc(l.check_bank||'')+'">'
        +'<input type="text" class="rl-cacct" maxlength="40" placeholder="客戶銀行帳號" value="'+esc(l.check_acct||'')+'"></div>'
        +'<div class="rl-bname" style="font-size:12px;min-height:16px;margin-top:2px;"></div>':'')+'</td>'
      +'<td><button type="button" class="btn-mini rl-del" title="移除這筆">✕</button></td></tr>';
  }
  function readLines(){
    var out=[];
    $('#rlBody tr').each(function(){
      var $r=$(this);
      out.push({line_id:Number($r.data('lid'))||0, method:$r.find('.rl-m').val(), amount:$r.find('.rl-amt').val(),
        acct_id:$r.find('.rl-acct').val()||'', check_no:$.trim($r.find('.rl-cno').val()||''), check_due:$r.find('.rl-due').val()||'',
        check_bank:$.trim($r.find('.rl-cbank').val()||''), check_acct:$.trim($r.find('.rl-cacct').val()||''),
        deposit_date:$r.data('dep')||'', _touched:$r.find('.rl-amt').data('touched')?1:0});
    });
    return out;
  }
  function renderLines(arr){
    $('#rlBody').html(arr.map(lineRow).join(''));
    $('#rlBody tr').each(function(i){ var l=arr[i]; if(l.deposit_date) $(this).data('dep',l.deposit_date); if(l._touched) $(this).find('.rl-amt').data('touched',1); bankLook($(this).find('.rl-cbank')); });
    bindRules($('#mkRc')); rcUpdTotal();
  }
  /* 開票銀行代號：只收數字（7 碼，開頭 0 保留，文字儲存），輸入滿 7 碼即時 AJAX 顯示銀行名稱 */
  var bankTimer={};
  function bankLook($in){
    var $n=$in.closest('td').find('.rl-bname'), v=$in.val();
    if(!$n.length) return;
    if(v===''){ $n.text('').css('color',''); $in.css('borderColor',''); return; }
    if(!/^\d{7}$/.test(v)){ $n.text('銀行代號須為 7 碼數字（已輸入 '+v.length+' 碼）').css('color','#DD5138'); $in.css('borderColor','#DD5138'); return; }
    var key=v; $n.text('查詢中…').css('color','#8a6d45');
    $.post(API+'?action=bank_lookup',{code:v},function(r){
      if($in.val()!==key) return;   // 已經改成別的代號，丟掉舊結果
      if(r.ok && r.found){ $n.text(r.bank.name+(r.bank.category?'（'+r.bank.category+'）':'')).css('color','#5C7A2E'); $in.css('borderColor','').data('bankok',1); }
      else { $n.text('查無此銀行代號').css('color','#DD5138'); $in.css('borderColor','#DD5138').data('bankok',0); }
    },'json');
  }
  $(document).on('input','#rlBody .rl-cbank',function(){
    var c=this.value.replace(/\D/g,'').slice(0,7); if(c!==this.value) this.value=c;
    var $i=$(this); $i.data('bankok',0); bankLook($i);
  });
  function rcSum(){ var s=0; $('#rlBody .rl-amt').each(function(){ s+=parseFloat(this.value)||0; }); return Math.round(s*100)/100; }
  function rcNeed(){ var due=parseFloat($('#rcDue').val()); if(isNaN(due)) return null;
    return Math.round((due-(parseFloat($('#rcDed').val())||0)-(parseFloat($('#rcFee').val())||0))*100)/100; }
  function rcUpdTotal(){
    var s=rcSum(), n=rcNeed();
    $('#rcAmount').val(nf(s));
    $('#rcDiff').html(n===null?'':(Math.abs(n-s)<0.005?'<span style="color:#5C7A2E;">✓ 與「應收－扣款－匯費」一致</span>'
      :'<span style="color:#DD5138;">應收－扣款－匯費 ＝ '+nf(n)+'，目前各筆合計 '+nf(s)+'（尚差 '+nf(n-s)+'）</span>'));
  }
  /* 應收／扣款／匯費一變：只有一筆收款且金額沒手改過時，自動帶入應收－扣款－匯費 */
  function rcAutoFill(){
    var n=rcNeed(); if(n!==null){ var $a=$('#rlBody .rl-amt'); if($a.length===1 && !$a.eq(0).data('touched')) $a.eq(0).val(n); }
    rcUpdTotal();
  }
  /* ── 對應發票（綁定）：rcPicks＝[{invoice_id,invoice_no,avail}]，rcPool＝該客戶可沖發票（含本收款單已沖的） ── */
  var rcPicks=[], rcPool=[], rcPicksOrig='';
  function rcPickKey(){ return rcPicks.map(function(p){ return Number(p.invoice_id); }).sort().join(','); }
  function rcInvRender(){
    var h='';
    rcPicks.forEach(function(p,i){ h+='<span class="pill p-part" style="margin:0 6px 4px 0;">'+esc(p.invoice_no||('#'+p.invoice_id))+'　'+nf(p.avail)
      +' <a href="#" class="rc-inv-del" data-i="'+i+'" style="color:#DD5138;margin-left:4px;">✕</a></span>'; });
    $('#rcInvList').html(h||'<span style="color:#8a6d45;font-size:12.5px;">尚未指定發票（沖帳時會列出該客戶全部未收發票）</span>');
    var o='<option value="">— 選擇要加入的發票 —</option>', ids={}; rcPicks.forEach(function(p){ ids[p.invoice_id]=1; });
    rcPool.forEach(function(v){ if(!ids[v.invoice_id]) o+='<option value="'+v.invoice_id+'">'+esc(v.invoice_no||('#'+v.invoice_id))+'　'+esc(v.invoice_date||'')+'　未收 '+nf(v.available)+'</option>'; });
    $('#rcInvAdd').html(o);
  }
  function rcInvApply(){
    rcInvRender();
    if(rcPicks.length){
      var sum=Math.round(rcPicks.reduce(function(a,p){ return a+Number(p.avail); },0)*100)/100;
      $('#rcDue').val(sum).prop('readonly',true).addClass('rc-fixed');
      $('#rcPct').val(''); $('#rcDed').val(0); rcDedLock=true;
      $('#rcPct,#rcDed').prop('readonly',true).addClass('rc-fixed');
      $('#rcPctErr').text('此收款對應發票，不可扣%（只有沒對應發票的收款才可扣%）').show();
      var nt=$.trim($('#rcNote').val());
      if(nt===''||/^發票 /.test(nt)) $('#rcNote').val('發票 '+rcPicks.map(function(p){ return p.invoice_no||('#'+p.invoice_id); }).join('、').substr(0,150));
      var $a=$('#rlBody .rl-amt'); if($a.length===1){ var n=rcNeed(); if(n!==null) $a.eq(0).val(n); }
    } else {
      $('#rcDue').prop('readonly',false).removeClass('rc-fixed');
      rcDedLock=false; $('#rcPct,#rcDed').prop('readonly',false).removeClass('rc-fixed'); $('#rcPctErr').hide();
    }
    rcUpdTotal();
  }
  function rcPoolLoad(cust, done){
    rcPool=[]; if(!cust){ rcInvRender(); if(done) done(); return; }
    $.post(API+'?action=rcpt_alloc_options',{receipt_id:editId||0,customer:cust},function(r){
      rcPool=(r.ok&&r.invoices)?r.invoices.filter(function(v){ return Math.abs(Number(v.available))>0.005; }):[];
      rcInvRender(); if(done) done(r);
    },'json');
  }
  $(document).on('click','.rc-inv-del',function(e){ e.preventDefault(); rcPicks.splice($(this).data('i'),1); rcInvApply(); });
  $('#rcInvAddBtn').on('click',function(){
    var id=Number($('#rcInvAdd').val()); if(!id) return;
    var v=rcPool.filter(function(x){ return Number(x.invoice_id)===id; })[0]; if(!v) return;
    rcPicks.push({invoice_id:id,invoice_no:v.invoice_no,avail:Number(v.available)}); rcInvApply();
  });
  $('#rcCust').on('change',function(){ if(!$('#rcCust').prop('readonly')){ rcPicks=[]; rcPoolLoad($.trim($(this).val())); rcInvApply(); } });
  function openRc(v, pre){
    editId = v ? Number(v.receipt_id) : 0;
    pre = pre || {};
    rcLegacy = !!(v && !Number(v.settle_extra));   // 舊收款單：不強迫補應收／扣款
    $('#rcTitle').text(v ? ('修改收款單 '+v.receipt_no) : '登錄收款');
    $('#rcNo').val(v && /^PI/.test(v.receipt_no||'') ? v.receipt_no : '');
    $('#rcNoHint').html(v && !/^PI/.test(v.receipt_no||'') ? '目前是系統單號 '+esc(v.receipt_no)+'；要改成 ERP 單號請輸入（民國年MMDD＋流水3碼，自動加 PI），不改請留白。'
      : '請輸入 ERP 收款單號（民國年＋MMDD＋流水號 3 碼，系統自動加 PI 前綴，例 PI1151126001）；沒輸入就用系統自動單號（RC…）。');
    $('#rcCust').val(pre.customer||(v?(v.customer_raw||v.customer_name):''));
    $('#rcDate').val(v?v.receipt_date:new Date().toISOString().slice(0,10));
    $('#rcDue').val(v?(v.due_amount||''):(pre.due||''));
    $('#rcPct').val(v?(v.deduct_pct||''):'');
    $('#rcDed').val(v?(v.deduct_amt||0):0);
    $('#rcFee').val(v?v.fee:0);
    $('#rcNote').val(v?(v.note||''):(pre.note||''));
    // 由勾選的發票帶入的客戶、應收金額：只顯示文字，不可更改
    $('#rcCust').prop('readonly',!!pre.customer).toggleClass('rc-fixed',!!pre.customer);
    $('#rcDue').prop('readonly',!!pre.due).toggleClass('rc-fixed',!!pre.due);
    // 扣%：只有「沒對應發票」的收款才可扣。從勾選發票帶入、或已沖到發票的收款單，扣%／扣款金額鎖定
    rcDedLock = !!pre.due || !!(v && Number(v.alloc_cnt)>0);
    if(rcDedLock && !v){ $('#rcPct').val(''); $('#rcDed').val(0); }
    $('#rcPct,#rcDed').prop('readonly',rcDedLock).toggleClass('rc-fixed',rcDedLock);
    $('#rcPctErr').text(rcDedLock?'此收款對應發票，不可扣%（只有沒對應發票的收款才可扣%）':'').toggle(rcDedLock);
    rcPicks=(pre.picks||[]).slice(); rcPool=[]; rcPicksOrig='';
    var show=function(lines){
      renderLines(lines); rcAutoFill(); rcTerms();
      rcPoolLoad($.trim($('#rcCust').val()), function(r){
        if(v && r){ var pk=(r.picks&&r.picks.length)?r.picks.map(Number):(r.allocs||[]).map(function(a){ return Number(a.invoice_id); });
          rcPicks=rcPool.filter(function(x){ return pk.indexOf(Number(x.invoice_id))>=0; }).map(function(x){ return {invoice_id:Number(x.invoice_id),invoice_no:x.invoice_no,avail:Number(x.available)}; });
          rcPicksOrig=rcPickKey(); rcInvRender();
          if(rcPicks.length){ rcDedLock=true; $('#rcPct,#rcDed').prop('readonly',true).addClass('rc-fixed'); $('#rcPctErr').text('此收款對應發票，不可扣%（只有沒對應發票的收款才可扣%）').show(); }
        } else if(!v){ rcInvRender(); }
      });
      openMask('mkRc');
      setTimeout(function(){ (pre.customer?$('#rcDate'):$('#rcCust')).focus(); },80);
    };
    if(v){
      $.post(API+'?action=rcpt_detail',{receipt_id:editId},function(r){
        if(r.accts) ACCTS=r.accts;
        show((r.lines||[]).map(function(l){ return {line_id:l.line_id,method:l.method,amount:l.amount,acct_id:l.acct_id||'',check_no:l.check_no,
          check_due:l.check_due,check_bank:(/^\d{7}$/.test(l.check_bank||'')?l.check_bank:''),check_acct:l.check_acct,deposit_date:l.deposit_date,_touched:1}; }));
      },'json').fail(function(){ toast('載入收款明細失敗', true); });
    } else show([{method:'匯款',amount:pre.due||'',acct_id:defAcct()}]);
  }
  $('#btnNew').on('click',function(){ openRc(null); });
  $('#btnDueRecv').on('click',function(){
    var k=Object.keys(dueSel); if(!k.length) return;
    var amt=0, nos=[]; k.forEach(function(i){ amt+=dueRows[i].open; nos.push(dueRows[i].invoice_no); });
    openRc(null,{customer:dueRows[k[0]].customer_raw||dueRows[k[0]].customer_name, due:Math.round(amt*100)/100, note:'發票 '+nos.join('、').substr(0,150),
      picks:k.map(function(i){ return {invoice_id:Number(dueRows[i].invoice_id),invoice_no:dueRows[i].invoice_no,avail:Number(dueRows[i].open)}; })});
  });
  $('#rlAdd').on('click',function(){
    var arr=readLines(), n=rcNeed(), left=(n===null)?'':Math.round((n-rcSum())*100)/100;
    arr.push({method:'支票',amount:(left!==''&&left>0)?left:'',acct_id:defAcct(),_touched:1});
    renderLines(arr);
  });
  $(document).on('click','#rlBody .rl-del',function(){
    var arr=readLines(); arr.splice($(this).closest('tr').index(),1);
    if(!arr.length) arr.push({method:'匯款',amount:'',acct_id:defAcct()});
    renderLines(arr);
  });
  $(document).on('change','#rlBody .rl-m',function(){ renderLines(readLines()); });
  /* 支票號碼／客戶銀行帳號：英文自動轉大寫（保留游標位置） */
  $(document).on('input','#rlBody .rl-cno, #rlBody .rl-cacct',function(){
    var s=this.selectionStart, e=this.selectionEnd, u=this.value.toUpperCase();
    if(u!==this.value){ this.value=u; try{ this.setSelectionRange(s,e); }catch(x){} }
  });
  $(document).on('input','#rlBody .rl-amt',function(){ $(this).data('touched',1); rcUpdTotal(); });
  function rcTerms(){
    var c=$.trim($('#rcCust').val()); if(!c){ $('#rcTerms').text(''); return; }
    $.post(API+'?action=rcpt_opts',{customer:c},function(r){
      if(!r.ok||!r.terms){ $('#rcTerms').text(''); return; }
      if(r.methods) METHODS=r.methods;
      var t=r.terms, p=Number(t.deduct_pct)||0;
      $('#rcTerms').html('收帳條件：'+esc(t.terms_text)+(Number(t.allow_deduct)?'　<b>此客戶接受扣%'+(p>0?'（'+p+'%）':'')+'</b>':'　（主檔未勾選接受扣%）')
        +(t.payment_methods?'　常用收款方式：'+esc(t.payment_methods):''));
      // 新收款單且客戶接受扣%：預帶主檔的折扣百分比
      if(!rcDedLock && !editId && Number(t.allow_deduct) && p>0 && p<=DEDUCT_MAX && $('#rcPct').val()===''){ $('#rcPct').val(p); rcPctToDed(); }
    },'json');
  }
  /* 扣%一變（或應收一變）就重算扣款金額；直接改扣款金額則以金額為準（扣%留著當參考） */
  function rcPctToDed(){
    var due=parseFloat($('#rcDue').val()), pct=parseFloat($('#rcPct').val());
    if(!isNaN(due) && !isNaN(pct)) $('#rcDed').val(Math.round(due*pct)/100);
    rcAutoFill();
  }
  /* 扣%：只收數字（最多 3 位小數）、不可超過 5% */
  var DEDUCT_MAX=5;
  function pctCheck(){
    var el=document.getElementById('rcPct'), v=el.value.replace(/[^0-9.]/g,''), p=v.split('.');
    if(p.length>2) v=p[0]+'.'+p.slice(1).join(''); p=v.split('.'); if(p[1]!==undefined) v=p[0]+'.'+p[1].slice(0,3);
    if(v!==el.value) el.value=v;
    if(rcDedLock) return '';
    var msg=''; if(v!=='' && (isNaN(parseFloat(v)) || parseFloat(v)>DEDUCT_MAX)) msg='扣%最多 '+DEDUCT_MAX+'%';
    $('#rcPctErr').text(msg).toggle(!!msg); el.style.borderColor=msg?'#DD5138':'';
    return msg;
  }
  $('#rcPct').on('input',function(){ if(!pctCheck()) rcPctToDed(); });
  $('#rcDue').on('input',rcPctToDed);
  $('#rcDed,#rcFee').on('input',rcAutoFill);
  $('#rcCust').on('change',rcTerms);
  $.getJSON(API,{action:'rcpt_opts'},function(r){ if(r.ok&&r.methods) METHODS=r.methods; });
  $.getJSON(API,{action:'rcpt_accts'},function(r){ if(r.ok) ACCTS=r.accts||[]; });
  $(document).on('click','.rc-edit',function(){ openRc(rows[parseInt($(this).data('i'),10)]); });

  /* 新收款存檔後自動沖帳：勾選的發票合計＝收款可沖額，或客戶只有一張發票且金額相同 → 直接沖完；對不起來才開人工沖帳視窗 */
  function rcAutoAlloc(rid, pick, force){
    var manual=function(){ openAlloc(rid,pick); };
    $.post(API+'?action=rcpt_alloc_options',{receipt_id:rid},function(r){
      if(!r.ok){ manual(); return; }
      var cap=rcCap(r.receipt), invs=(r.invoices||[]).filter(function(v){ return Number(v.available)>0.005; }), sel=null;
      if(pick&&pick.length){
        var chosen=invs.filter(function(v){ return pick.indexOf(Number(v.invoice_id))>=0; });
        var sum=chosen.reduce(function(a,v){ return a+Number(v.available); },0);
        if(chosen.length===pick.length && Math.abs(sum-cap)<0.005) sel=chosen;
      } else if(invs.length===1 && Math.abs(Number(invs[0].available)-cap)<0.005) sel=invs;
      if(!sel || ((r.allocs||[]).length && !force)){ manual(); return; }
      var allocs=sel.map(function(v){ return {invoice_id:Number(v.invoice_id), amount:Number(v.available)}; });
      $.post(API+'?action=rcpt_alloc_save',{csrf:CSRF,receipt_id:rid,allocs:JSON.stringify(allocs)},function(x){
        if(x.ok){ toast('已自動沖帳（金額與發票一致）：'+sel.map(function(v){ return v.invoice_no||('#'+v.invoice_id); }).join('、')); load(); loadDue(); }
        else manual();
      },'json').fail(manual);
    },'json').fail(manual);
  }
  $('#btnRcSave').on('click',function(){
    var lines=readLines();
    var noRaw=$.trim($('#rcNo').val()).toUpperCase().replace(/\s+/g,'');
    if(noRaw!=='' && /^\d{10}$/.test(noRaw)) noRaw='PI'+noRaw;
    if(noRaw!=='' && !/^PI\d{10}$/.test(noRaw)){ toast('ERP 收款單號格式須為 PI＋民國年(3碼)＋MMDD＋流水號(3碼)，例如 PI1151126001', true); $('#rcNo').focus(); return; }
    var d={receipt_id:editId, receipt_no:noRaw, customer_name:$.trim($('#rcCust').val()), receipt_date:$('#rcDate').val(),
           lines:lines, fee:parseFloat($('#rcFee').val())||0,
           due_amount:$('#rcDue').val(), deduct_pct:$('#rcPct').val(), deduct_amt:parseFloat($('#rcDed').val())||0,
           note:$.trim($('#rcNote').val())};
    if(!d.customer_name){ toast('請填客戶', true); $('#rcCust').focus(); return; }
    if(pctCheck()){ toast('扣%最多 '+DEDUCT_MAX+'%', true); $('#rcPct').focus(); return; }
    if(!d.receipt_date){ toast('請填收款日', true); return; }
    for(var i=0;i<lines.length;i++){
      var l=lines[i], n=i+1, a=parseFloat(l.amount)||0;
      if(!(a>0)){ toast('第 '+n+' 筆收款：金額必須大於 0', true); $('#rlBody tr').eq(i).find('.rl-amt').focus(); return; }
      if(l.method==='匯款' && !l.acct_id){ toast('第 '+n+' 筆（匯款）：請選擇本公司入帳帳戶（尚未設定請先到「傳票管理→科目設定」新增）', true); return; }
      if(l.method==='支票' && !l.check_no){ toast('第 '+n+' 筆（支票）：請填支票號碼', true); $('#rlBody tr').eq(i).find('.rl-cno').focus(); return; }
      if(l.method==='支票' && l.check_bank){
        var $bi=$('#rlBody tr').eq(i).find('.rl-cbank');
        if(!/^\d{7}$/.test(l.check_bank)){ toast('第 '+n+' 筆（支票）：開票銀行代號須為 7 碼數字', true); $bi.focus(); return; }
        if(!$bi.data('bankok')){ toast('第 '+n+' 筆（支票）：查無開票銀行代號 '+esc(l.check_bank), true); $bi.focus(); return; }
      }
      if(l.method==='支票' && !l.check_due){ toast('第 '+n+' 筆（支票）：請填票期（到期日）', true); $('#rlBody tr').eq(i).find('.rl-due').focus(); return; }
    }
    var total=rcSum();
    if(!rcLegacy && d.due_amount!=='' && Math.abs((parseFloat(d.due_amount)-d.deduct_amt-d.fee)-total)>0.5){
      toast('金額不符：應收 － 扣款 － 匯費 必須等於各筆收款合計', true); return; }
    var $b=$(this).prop('disabled',true).html('<i class="fa fa-spinner fa-spin"></i> 存檔中…');
    $.post(API+'?action=rcpt_save',{csrf:CSRF, data:JSON.stringify(d)},function(r){
      $b.prop('disabled',false).html('<i class="fa fa-check"></i> 存檔');
      if(!r.ok){ toast(esc(r.error||'存檔失敗'), true); return; }
      closeMask('mkRc'); toast(esc(r.message));
      load();
      // 新建立的收款單直接接著開沖帳畫面
      var rid=editId||r.receipt_id, pick=rcPicks.map(function(p){ return Number(p.invoice_id); }), changed=(rcPickKey()!==rcPicksOrig);
      if(!editId && rid){
        if(pick.length) $.post(API+'?action=rcpt_pick_save',{csrf:CSRF,receipt_id:rid,ids:JSON.stringify(pick)},function(){ rcAutoAlloc(rid, pick); },'json').fail(function(){ rcAutoAlloc(rid, pick); });
        else rcAutoAlloc(rid, pick);
      } else if(editId && changed){
        $.post(API+'?action=rcpt_pick_save',{csrf:CSRF,receipt_id:rid,ids:JSON.stringify(pick)},function(){ rcAutoAlloc(rid, pick, true); },'json');
      }
    },'json').fail(function(x){
      $b.prop('disabled',false).html('<i class="fa fa-check"></i> 存檔');
      var m='存檔失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){}
      toast(esc(m), true);
    });
  });

  /* ══ 收款傳票／支票兌現入帳 ══ */
  var rvRid=0;
  function vTable(lines){
    var d=0,c=0,h='<table class="rv-t"><thead><tr><th style="width:150px;">會計科目</th><th>摘要</th><th style="width:110px;">借方</th><th style="width:110px;">貸方</th></tr></thead><tbody>';
    (lines||[]).forEach(function(l){
      if(l.side==='D') d+=Number(l.amount); else c+=Number(l.amount);
      h+='<tr><td>'+esc(l.code+' '+l.name)+'</td><td class="l" style="'+(l.side==='C'?'padding-left:22px;':'')+'">'+esc(l.memo||'')+'</td>'
        +'<td class="r">'+(l.side==='D'?Number(l.amount).toLocaleString('en-US',{minimumFractionDigits:0,maximumFractionDigits:2}):'')+'</td>'
        +'<td class="r">'+(l.side==='C'?Number(l.amount).toLocaleString('en-US',{minimumFractionDigits:0,maximumFractionDigits:2}):'')+'</td></tr>';
    });
    d=Math.round(d*100)/100; c=Math.round(c*100)/100;
    return h+'<tr><td colspan="2" class="r"><b>合計</b>'+(Math.abs(d-c)<0.01?' <span style="color:#5C7A2E;">✓ 平衡</span>':' <span style="color:#DD5138;">不平衡</span>')+'</td><td class="r"><b>'+nf(d)+'</b></td><td class="r"><b>'+nf(c)+'</b></td></tr></tbody></table>';
  }
  /* 傳票覆核：已覆核＝鎖定（不可作廢／修改），顯示覆核人員與日期；覆核人員可覆核／取消覆核 */
  function rvReviewHtml(v){
    if(v.review) return '<span style="color:#5C7A2E;"><b>已覆核</b>　'+esc(v.review.by)+'　'+dd(v.review.date)+'</span>'
      +(CAN_REVIEW?'　<button class="btn-mini rv-rev" data-mode="off" data-id="'+v.rv_id+'">取消覆核</button>':'');
    return CAN_REVIEW?'<button class="btn-mini rv-rev" data-mode="on" data-id="'+v.rv_id+'" style="color:#5C7A2E;">覆核</button>':'<span style="color:#8a6d45;">尚未覆核</span>';
  }
  $(document).on('click','.rv-rev',function(){
    var $b=$(this), on=$b.data('mode')==='on';
    if(!confirm(on?'覆核後這張傳票會鎖定，不可修改或作廢。確定覆核？':'取消覆核後傳票才可修改。確定取消覆核？')) return;
    $b.prop('disabled',true);
    $.post(API+'?action=vch_review',{csrf:CSRF,kind:'rcpt',id:$b.data('id'),mode:on?'on':'off'},function(r){
      if(!r.ok){ $b.prop('disabled',false); toast(esc(r.error||'失敗'), true); return; }
      toast(esc(r.message)); loadRv(); load();
    },'json').fail(function(x){ $b.prop('disabled',false); var m='失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m), true); });
  });
  $(document).on('click','.rv-redo',function(){
    if(!confirm('依目前的收款資料重新產生分錄，傳票單號與日期不變。確定重作？')) return;
    var $b=$(this).prop('disabled',true);
    $.post(API+'?action=vch_x_redo',{csrf:CSRF,kind:'rcpt',id:$b.data('id')},function(r){
      if(!r.ok){ $b.prop('disabled',false); toast(esc(r.error||'重作失敗'), true); return; }
      toast(esc(r.message)); loadRv(); load();
    },'json').fail(function(x){ $b.prop('disabled',false); var m='重作失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m), true); });
  });
  function openRv(rid,title){ rvRid=rid; $('#rvTitle').text(title); openMask('mkRv'); loadRv(); }
  function loadRv(){
    $('#rvBody').html('<div style="padding:14px;color:#8a6d45;">載入中…</div>');
    $.post(API+'?action=rcpt_detail',{receipt_id:rvRid},function(r){
      if(!r.ok){ $('#rvBody').html('<div class="warn">'+esc(r.error||'載入失敗')+'</div>'); return; }
      ACCTS=r.accts||ACCTS;
      var vs=r.vouchers||[], today=new Date().toISOString().slice(0,10), h='';
      var live=function(kind,lid){ return vs.filter(function(v){ return v.kind===kind && Number(v.line_id)===lid && v.status==='ok'; })[0]; };
      var chk=(r.lines||[]).filter(function(l){ return l.method==='支票'; });
      if(chk.length){
        h+='<div class="rv-sec"><h5>支票兌現入帳</h5><table class="rv-t"><thead><tr><th>支票號碼</th><th>票期</th><th>金額</th><th>入帳狀況</th><th>入帳傳票</th></tr></thead><tbody>';
        chk.forEach(function(l){
          var lid=Number(l.line_id), dv=live('DEPOSIT',lid), st, tv;
          if(!lid){ st='<span style="color:#8a6d45;">舊收款單未拆明細，請先按「修改」存檔一次</span>'; tv=''; }
          else if(!l.deposit_date){
            st='<div class="rv-f" style="margin:0;"><input type="date" class="dp-date" data-l="'+lid+'" value="'+today+'" title="銀行實際入帳日">'
              +'<select class="dp-acct" data-l="'+lid+'">'+acctOpts(defAcct())+'</select>'
              +'<button class="btn-mini dp-ok" data-l="'+lid+'">確認入帳</button></div>'; tv='<span style="color:#b09a86;">確認入帳後才能開</span>';
          } else {
            var ac=(ACCTS.filter(function(a){ return Number(a.acct_id)===Number(l.deposit_acct_id); })[0]||{});
            st='<b style="color:#5C7A2E;">已入帳 '+dd(l.deposit_date)+'</b>　'+esc(ac.name||'')+(dv?'':'　<button class="btn-mini dp-no" data-l="'+lid+'">取消入帳</button>');
            tv=dv?('<b>'+esc(dv.voucher_no)+'</b>　'+rvReviewHtml(dv)+(dv.review?'':'　<button class="btn-mini rv-void" data-id="'+dv.rv_id+'">作廢</button>'))
                 :'<button class="btn-mini rv-form" data-kind="DEPOSIT" data-l="'+lid+'">開入帳傳票</button>';
          }
          h+='<tr><td>'+esc(l.check_no||'')+'</td><td>'+dd(l.check_due)+'</td><td class="r">'+nf(l.amount)+'</td><td class="l">'+st+'</td><td class="l">'+tv+'</td></tr>'
            +'<tr class="vf-row" data-l="'+lid+'" style="display:none;"><td colspan="5"><div class="vf-box"></div></td></tr>';
        });
        h+='</tbody></table></div>';
      }
      var rv=live('RCPT',0);
      h+='<div class="rv-sec"><h5>收款傳票（借：現金／應收票據／銀行存款；貸：應收帳款，逐出貨單／退貨單號）</h5>';
      if(rv&&Number(rv.stale)&&!rv.review) h+='<div class="warn"><b>這張收款單已修改，傳票分錄需要重作。</b>　<button class="btn-mini rv-redo" data-id="'+rv.rv_id+'">重作傳票（沿用原傳票單號）</button></div>';
      if(rv) h+=vTable(rv.lines)+'<div class="rv-f"><b>傳票 '+esc(rv.voucher_no)+'</b>　'+dd(rv.voucher_date)
        +(rv.batch_cnt>1?'　<span style="color:#8a6d45;">（合併傳票：與其他 '+(rv.batch_cnt-1)+' 張收款單共用，上表只列本張的分錄）</span>':'')
        +'　'+rvReviewHtml(rv)+(rv.review?'':'　<button class="btn-mini rv-void" data-id="'+rv.rv_id+'">'+(rv.batch_cnt>1?'作廢整張合併傳票':'作廢傳票')+'</button>')
        +'<span style="color:#8a6d45;font-size:12px;">作廢後才可修改收款單／沖帳</span></div>';
      else h+='<div class="rv-f"><button class="btn-mini rv-form" data-kind="RCPT" data-l="0">預覽並開立收款傳票</button>'
        +'<span style="color:#8a6d45;font-size:12px;">先完成沖帳再開；沒沖到的餘額會貸「暫收款」</span></div><div class="vf-box" data-l="0"></div>';
      h+='</div>';
      $('#rvBody').html(h);
    },'json').fail(function(){ $('#rvBody').html('<div class="warn">載入失敗</div>'); });
  }
  $(document).on('click','.rv-form',function(){
    var kind=$(this).data('kind'), lid=Number($(this).data('l'));
    var $box=(kind==='RCPT')?$('.vf-box[data-l="0"]'):$('.vf-row[data-l="'+lid+'"]').show().find('.vf-box');
    $box.html('<span style="color:#8a6d45;">產生分錄中…</span>');
    $.post(API+'?action=rcpt_vch_preview',{kind:kind,receipt_id:rvRid,line_id:lid},function(r){
      if(!r.ok){ $box.html('<div class="warn">'+esc(r.error||'無法產生')+'</div>'); return; }
      $box.html(vTable(r.lines)+'<div class="rv-f"><label>傳票日期</label><input type="date" class="vf-date" value="'+esc(r.receipt_date)+'">'
        +'<label>ERP 傳票號碼</label><input type="text" class="vf-no" maxlength="14" placeholder="V-1151126001，或只輸入流水號" data-eg-skip>'
        +'<button class="btn-mini vf-save" data-kind="'+kind+'" data-l="'+lid+'"'+(r.balanced?'':' disabled')+'>建立傳票</button></div>');
    },'json').fail(function(){ $box.html('<div class="warn">產生失敗</div>'); });
  });
  $(document).on('click','.vf-save',function(){
    var $b=$(this), $f=$b.closest('.rv-f');
    $b.prop('disabled',true);
    $.post(API+'?action=rcpt_vch_save',{csrf:CSRF,kind:$b.data('kind'),receipt_id:rvRid,line_id:$b.data('l'),voucher_date:$f.find('.vf-date').val(),voucher_no:$f.find('.vf-no').val()},function(r){
      if(!r.ok){ $b.prop('disabled',false); toast(esc(r.error||'建立失敗'), true); return; }
      toast(esc(r.message)); loadRv(); load();
    },'json').fail(function(x){ $b.prop('disabled',false); var m='建立失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m), true); });
  });
  $(document).on('click','.rv-void',function(){
    if(!confirm('確定作廢這張傳票？作廢後可重新開立。（若是合併傳票，整張一起作廢）')) return;
    $.post(API+'?action=rcpt_vch_void',{csrf:CSRF,rv_id:$(this).data('id')},function(r){
      if(!r.ok){ toast(esc(r.error||'作廢失敗'), true); return; } toast(esc(r.message)); loadRv(); load();
    },'json');
  });
  $(document).on('click','.dp-ok',function(){
    var l=$(this).data('l'), d=$('.dp-date[data-l="'+l+'"]').val(), a=$('.dp-acct[data-l="'+l+'"]').val();
    if(!a){ toast('請選擇兌現存入的本公司帳戶', true); return; }
    $.post(API+'?action=rcpt_deposit',{csrf:CSRF,line_id:l,date:d,acct_id:a},function(r){
      if(!r.ok){ toast(esc(r.error||'失敗'), true); return; } toast(esc(r.message)); loadRv(); load();
    },'json');
  });
  $(document).on('click','.dp-no',function(){
    if(!confirm('取消這張支票的入帳確認？')) return;
    $.post(API+'?action=rcpt_deposit',{csrf:CSRF,line_id:$(this).data('l'),cancel:1},function(r){
      if(!r.ok){ toast(esc(r.error||'失敗'), true); return; } toast(esc(r.message)); loadRv(); load();
    },'json');
  });
  $(document).on('click','.rc-vch',function(){ openRv($(this).data('id'),'傳票／入帳　'+$(this).data('no')); });

  /* ══ 合併開傳票：勾選多張收款單（可跨客戶、可跨頁）→ 一張傳票 ══ */
  function selIds(){ return Object.keys(SEL).map(Number); }
  function selRefresh(){ $('#selCnt').text(selIds().length); }
  $(document).on('change','.sel-rc',function(){
    var id=Number($(this).data('id')); if(this.checked) SEL[id]=1; else delete SEL[id]; selRefresh();
  });
  $(document).on('change','#chkAll',function(){
    var on=this.checked; $('.sel-rc').each(function(){ this.checked=on; var id=Number($(this).data('id')); if(on) SEL[id]=1; else delete SEL[id]; }); selRefresh();
  });
  var bvLines=[];
  $('#btnBatchVch').on('click',function(){
    var ids=selIds();
    if(!ids.length){ toast('請先勾選要開傳票的收款單（可跨客戶、可換頁繼續勾）', true); return; }
    openMask('mkBv'); $('#bvBody').html('<div style="padding:14px;color:#8a6d45;">產生分錄中…</div>');
    $.post(API+'?action=rcpt_vch_batch_preview',{ids:JSON.stringify(ids)},function(r){
      if(!r.ok){ $('#bvBody').html('<div class="warn">'+esc(r.error||'無法產生')+'</div>'); return; }
      bvLines=r.lines;
      var h='<div style="margin-bottom:8px;color:#6b5a45;font-size:13px;">共 <b>'+r.receipts.length+'</b> 張收款單、合計 <b>'+nf(r.debit)+'</b>：'
        +r.receipts.map(function(x){ return esc(x.receipt_no)+'（'+esc(x.customer)+' '+nf(x.amount)+'）'; }).join('、')+'</div>'
        +vTable(r.lines)
        +'<div class="rv-f"><label>傳票日期</label><input type="date" id="bvDate" value="'+esc(r.receipt_date)+'">'
        +'<label>ERP 傳票號碼</label><input type="text" id="bvNo" maxlength="14" placeholder="V-1151126001，或只輸入流水號" data-eg-skip>'
        +'<button class="btn-mini" id="bvSave"'+(r.balanced?'':' disabled')+'>建立合併傳票</button></div>'
        +'<div style="color:#8a6d45;font-size:12px;margin-top:6px;">每張收款單的分錄原樣併入：借＝現金／應收票據／銀行存款（＋扣款、匯費），貸＝應收帳款（逐出貨單／退貨單號）；入帳（支票兌現）另開入帳傳票。</div>';
      $('#bvBody').html(h);
    },'json').fail(function(x){ var m='產生失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} $('#bvBody').html('<div class="warn">'+esc(m)+'</div>'); });
  });
  $(document).on('click','#bvSave',function(){
    var $b=$(this); $b.prop('disabled',true);
    $.post(API+'?action=rcpt_vch_batch_save',{csrf:CSRF,ids:JSON.stringify(selIds()),voucher_date:$('#bvDate').val(),voucher_no:$('#bvNo').val()},function(r){
      if(!r.ok){ $b.prop('disabled',false); toast(esc(r.error||'建立失敗'), true); return; }
      toast(esc(r.message)); SEL={}; selRefresh(); load();
      /* 建立後留在視窗顯示傳票內容；列表的「入帳傳票」鈕也會顯示傳票號碼，可再點開查看 */
      $('#bvBody').html('<div class="info" style="margin-bottom:8px;"><b>已建立合併傳票 '+esc(r.voucher_no||'')+'</b>　（之後可在收款單列表「入帳傳票」鈕查看，鈕上會顯示傳票號碼）</div>'+vTable(bvLines));
    },'json').fail(function(x){ $b.prop('disabled',false); var m='建立失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m), true); });
  });

  /* ══ 沖帳 ══ */
  function openAlloc(rid,pick){
    $('#alHead').html(''); $('#alBox').html('<div style="padding:14px;color:#8a6d45;">載入中…</div>');
    $('#alTally').text('');
    openMask('mkAl');
    $.post(API+'?action=rcpt_alloc_options',{receipt_id:rid},function(r){
      if(!r.ok){ $('#alBox').html('<div class="warn">'+esc(r.error||'載入失敗')+'</div>'); return; }
      /* 登錄收款時勾選的發票（系統已綁定到收款單）：只能沖這幾張（已有沖帳紀錄的也保留），避免誤沖其他發票 */
      pick=(r.picks&&r.picks.length)?r.picks.map(Number):pick;
      if(pick&&pick.length){ var keep={}; (r.allocs||[]).forEach(function(a){ keep[a.invoice_id]=1; }); r.invoices=(r.invoices||[]).filter(function(v){ return pick.indexOf(Number(v.invoice_id))>=0||keep[v.invoice_id]; }); }
      alData=r;
      var rc=r.receipt;
      $('#alTitle').text('沖帳　'+rc.receipt_no+'　'+rc.customer_name);
      $('#alHead').html('<div class="info">收款 <b>'+nf(rc.amount)+'</b> 元（'+esc(rc.receipt_date)
        +'　'+esc(rc.method||'')+'）　客戶 <b>'+esc(rc.customer_name)+'</b><br>'
        +'把金額填到下面各張發票的「本次沖帳」欄；沒填完的部分會留作暫收款。'+((pick&&pick.length)?'<br>只列出登錄收款時勾選的發票。':'')+'</div>');
      renderAlloc();
    },'json').fail(function(){ $('#alBox').html('<div class="warn">載入失敗</div>'); });
  }
  $(document).on('click','.rc-alloc',function(){ openAlloc($(this).data('id')); });

  function renderAlloc(){
    var invs=alData.invoices||[], allocs=alData.allocs||[];
    var cur={};
    allocs.forEach(function(a){ cur[a.invoice_id]=Number(a.amount)||0; });

    if(!invs.length){
      $('#alBox').html('<div class="warn">此客戶目前沒有可沖帳的已開立發票。'
        +'請先到「發票開立與轉出」把發票開立並回填發票號碼（狀態需為「已開立」）。</div>');
      updateTally(); return;
    }
    var h='<table class="a-t"><thead><tr><th>類型</th><th>發票號碼</th><th>開立日</th><th>帳款月份</th>'
        +'<th>含稅金額</th><th>已收(其他)</th><th>可沖額度</th><th>本次沖帳</th></tr></thead><tbody>';
    invs.forEach(function(v,i){
      var isAllow=(v.doc_type==='ALLOWANCE');
      var other=Number(v.paid)-Number(v.this_paid);
      h+='<tr><td>'+(isAllow?'<span class="pill dt-ALLOWANCE">折讓</span>':'發票')+'</td>'
        +'<td><b>'+esc(v.invoice_no||'#'+v.invoice_id)+'</b></td>'
        +'<td>'+esc(v.invoice_date||'')+'</td><td>'+esc(v.billing_month)+'</td>'
        +'<td class="r">'+nf(v.total_amount)+'</td>'
        +'<td class="r">'+(Math.abs(other)>0.005?nf(other):'')+'</td>'
        +'<td class="r"><b>'+nf(v.available)+'</b></td>'
        +'<td><input type="number" class="alloc-in" data-i="'+i+'" data-id="'+v.invoice_id+'" step="0.01" value="'
          +(cur[v.invoice_id]!==undefined?cur[v.invoice_id]:'')+'"></td></tr>';
    });
    $('#alBox').html(h+'</tbody></table>');
    // 尚未沖過帳：自動依舊到新帶入（收款時已輸入過金額，不必再填一次，仍可修改）
    if(!allocs.length) $('#btnAlAuto').trigger('click'); else updateTally();
  }

  function updateTally(){
    var rc=alData.receipt, sum=0, over=false;
    $('.alloc-in').each(function(){
      var v=parseFloat(this.value)||0;
      var i=parseInt($(this).data('i'),10);
      var av=Number((alData.invoices[i]||{}).available)||0;
      var bad = (av>=0) ? (v>av+0.005) : (v<av-0.005);
      $(this).toggleClass('over', bad);
      if(bad) over=true;
      sum+=v;
    });
    var left=Math.round((rcCap(rc)-sum)*100)/100;
    var msg='已分配 <b>'+nf(sum)+'</b>　／　可沖 '+nf(rcCap(rc))+(rcCap(rc)!==Number(rc.amount)?'（實收 '+nf(rc.amount)+'＋扣款／匯費 '+nf(rcCap(rc)-Number(rc.amount))+'）':'');
    if(left>0.005)      msg+='　／　暫收款 <b style="color:#DD5138;">'+nf(left)+'</b>';
    else if(left<-0.005) msg+='　／　<b style="color:#DD5138;">超過收款金額 '+nf(-left)+'</b>';
    $('#alTally').html(msg);
    $('#btnAlSave').prop('disabled', over || left<-0.005);
  }
  $(document).on('input','.alloc-in', updateTally);

  $('#btnAlAuto').on('click',function(){
    if(!alData) return;
    var left=rcCap(alData.receipt);
    // 先把折讓（負數額度）全部帶入，再由舊到新填發票
    $('.alloc-in').each(function(){
      var i=parseInt($(this).data('i'),10), av=Number(alData.invoices[i].available)||0;
      if(av<0){ this.value=av; left-=av; } else { this.value=''; }
    });
    $('.alloc-in').each(function(){
      var i=parseInt($(this).data('i'),10), av=Number(alData.invoices[i].available)||0;
      if(av<=0) return;
      if(left<=0.005) return;
      var take=Math.min(av,left);
      this.value=Math.round(take*100)/100;
      left-=take;
    });
    updateTally();
  });
  $('#btnAlClear').on('click',function(){ $('.alloc-in').val(''); updateTally(); });

  $('#btnAlSave').on('click',function(){
    var allocs=[];
    $('.alloc-in').each(function(){
      var v=parseFloat(this.value);
      if(!isNaN(v) && Math.abs(v)>0.005) allocs.push({invoice_id:Number($(this).data('id')), amount:v});
    });
    var $b=$(this).prop('disabled',true).html('<i class="fa fa-spinner fa-spin"></i> 儲存中…');
    $.post(API+'?action=rcpt_alloc_save',
      {csrf:CSRF, receipt_id:alData.receipt.receipt_id, allocs:JSON.stringify(allocs)},
      function(r){
        $b.prop('disabled',false).html('<i class="fa fa-check"></i> 儲存沖帳');
        if(!r.ok){ toast(esc(r.error||'沖帳失敗'), true); return; }
        closeMask('mkAl'); toast(esc(r.message)); load();
      },'json').fail(function(x){
        $b.prop('disabled',false).html('<i class="fa fa-check"></i> 儲存沖帳');
        var m='沖帳失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){}
        toast(esc(m), true);
      });
  });
}

/* 刪除 */
if(CAN_ADMIN){
  $(document).on('click','.rc-del',function(){
    var id=$(this).data('id');
    if(!confirm('確定刪除這筆收款單？其沖帳明細會一併刪除，相關發票的未收餘額會回復。')) return;
    $.post(API+'?action=rcpt_delete',{csrf:CSRF, receipt_id:id},function(r){
      if(!r.ok){ toast(esc(r.error||'刪除失敗'), true); return; }
      toast(esc(r.message)); load();
    },'json').fail(function(){ toast('刪除失敗', true); });
  });
}
})(jQuery);
</script>
</body>
</html>
