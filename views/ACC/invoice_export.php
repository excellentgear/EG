<?php
/**
 * views/ACC/invoice_export.php — 發票開立與轉出（會計模組第三步）
 *
 * 本系統不連動電子發票。流程是：
 *   1) 待開立：依帳款月份把出貨（扣同期退貨）彙總成發票草稿（預設一客戶一月一張，可拆單）
 *   2) 轉出：匯出通用 CSV，拿去電子發票平台開立
 *   3) 回填：把平台實際開出的發票號碼與日期填回來（可逐張輸入，或匯入平台的已開立清單 CSV）
 *   4) 折讓：發票已開立之後才發生的退貨，開銷貨折讓證明單（同期退貨在步驟 1 就已扣除）
 *
 * 防重複開立：acc_invoice_item 對 (src_type, src_id) 設唯一鍵，
 * 同一張出貨單不可能被開進兩張發票；發票作廢後憑證會自動釋放回待開立清單。
 *
 * 資料一律走 src/store/Acc_API.php；權限 acc_lib.php（roles module='accounting'）
 */
session_start();
if (!isset($_SESSION['userName'])) {
    $_SESSION['lastpage'] = "../../views/ACC/invoice_export.php";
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
$taxRate = acc_tax_rate($db);
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>發票開立與轉出</title>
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

.a-tabs{display:flex;gap:0;margin-bottom:10px;clear:both;border-bottom:2px solid var(--a-acc);}
.a-tabs button{border:1px solid var(--a-line2);border-bottom:0;background:#F3E7D2;color:var(--a-ink2);
  padding:8px 20px;font-size:14px;cursor:pointer;border-radius:6px 6px 0 0;margin-right:3px;}
.a-tabs button.on{background:var(--a-acc);color:#fff;font-weight:bold;border-color:var(--a-acc-d);}

.a-bar{display:flex;flex-wrap:wrap;gap:6px;align-items:center;
  border:1.5px solid var(--a-line);border-radius:8px;padding:8px 10px;margin-bottom:8px;background:var(--a-bg);}
.a-bar label{margin:0;font-size:13px;color:var(--a-ink);font-weight:normal;}
.a-bar input[type=text],.a-bar input[type=month],.a-bar input[type=date],.a-bar select,.a-bar button{
  height:32px;font-size:13px;line-height:1;padding:0 10px;border:1px solid var(--a-line2);
  border-radius:4px;background:#fff;color:var(--a-ink);}
.a-bar button{cursor:pointer;}
.a-bar button:hover{background:var(--a-ok);}
.a-bar .btn-warm{background:var(--a-acc);color:#fff;border-color:var(--a-acc-d);font-weight:bold;}
.a-bar .btn-warm:hover{background:var(--a-acc-d);}
.a-bar button:disabled{opacity:.45;cursor:default;}
.a-role{margin-left:auto;font-size:13px;color:var(--a-ink);background:var(--a-ok);
  border-radius:12px;padding:5px 12px;white-space:nowrap;}
.a-role .fa-question-circle{cursor:pointer;color:#b5762a;margin-left:5px;}

.a-stat{display:flex;flex-wrap:wrap;gap:18px;align-items:center;margin-bottom:8px;
  border:1.5px solid var(--a-line);border-radius:8px;padding:9px 14px;background:var(--a-bg2);}
.a-stat .n{font-size:19px;font-weight:bold;color:var(--a-brand);}
.a-stat .n.big{font-size:23px;}
.a-stat .n.bad{color:var(--a-bad);}
.a-stat .l{font-size:12px;color:var(--a-ink2);}
.a-stat .sep{width:1px;height:30px;background:var(--a-line);}
.a-stat .sel{margin-left:auto;font-size:13px;}
.a-stat .sel b{color:var(--a-bad);font-size:17px;}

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
table.a-t tbody tr.on{background:#FCEBD2 !important;}
table.a-t tbody tr.pick{background:#F7D08A !important;font-weight:600;}
table.a-t tbody tr.pick td{border-color:#E0A94C;}
table.a-t tbody tr.blocked{color:#a08a6a;}
table.a-t tbody tr.voided{color:#b09a86;text-decoration:line-through;}

.pill{display:inline-block;padding:1px 8px;border-radius:9px;font-size:11px;line-height:17px;}
.s-ok{background:var(--a-ok);color:#6b4522;}
.s-no_tax{background:#EFE6D6;color:#8a6d45;}
.s-no_lock{background:#F7E0BD;color:#8a4b12;}
.s-bad_tax{background:var(--a-bad);color:#fff;}
.s-no_full{background:var(--a-acc);color:#fff;}
.st-draft{background:#EFE6D6;color:#8a6d45;}
.st-exported{background:var(--a-acc);color:#fff;}
.st-issued{background:#8A5A2B;color:#fff;}
.st-void{background:#C9B69F;color:#fff;}
.dt-ALLOWANCE{background:var(--a-bad);color:#fff;}
.age-0-30{background:var(--a-ok);color:#6b4522;}
.age-31-60{background:#EFC98F;color:#6b4522;}
.age-61-90{background:var(--a-acc);color:#fff;}
.age-90\+{background:var(--a-bad);color:#fff;}
.btn-mini{height:24px;padding:0 8px;border:1px solid var(--a-line2);border-radius:4px;
  background:#fff;cursor:pointer;color:var(--a-ink);font-size:12px;}
.btn-mini:hover{background:var(--a-ok);}
.no-in{width:112px;height:25px;text-align:center;border:1px solid var(--a-line2);border-radius:4px;
  font-size:12.5px;text-transform:uppercase;color:var(--a-ink);}
.no-in.bad{border-color:var(--a-bad);background:#FDECE7;}
#ivBody tr.fill-ok td{background:#DDEBC8 !important;}   /* 剛回填發票號碼的那一筆（淺綠，方便快速確認） */
.dt-in{width:126px;height:25px;border:1px solid var(--a-line2);border-radius:4px;font-size:12.5px;color:var(--a-ink);}

.a-mask{display:none;position:fixed;top:0;left:0;right:0;bottom:0;width:100%;height:100%;
  background:rgba(60,40,20,.45);z-index:9999;overflow:auto;padding:34px 12px;}
.a-mask.show{display:block;}
.a-modal{background:#fff;border-radius:8px;width:960px;max-width:100%;margin:0 auto;
  box-shadow:0 6px 30px rgba(0,0,0,.3);}
.a-modal.narrow{width:640px;}
.a-modal .m-head{background:var(--a-ok);color:var(--a-ink);padding:9px 14px;font-weight:bold;
  border-radius:8px 8px 0 0;display:flex;align-items:center;}
.a-modal .m-close{margin-left:auto;cursor:pointer;font-size:17px;}
.a-modal .m-body{padding:14px;max-height:68vh;overflow:auto;}
.a-modal .m-foot{padding:10px 14px;border-top:1px solid var(--a-line);text-align:right;}
.a-modal .m-foot button{height:32px;padding:0 14px;border:1px solid var(--a-line2);border-radius:4px;
  background:#fff;cursor:pointer;color:var(--a-ink);margin-left:5px;}
.a-modal .m-foot button.go{background:var(--a-acc);color:#fff;border-color:var(--a-acc-d);font-weight:bold;}
.a-modal .m-foot button:disabled{opacity:.45;cursor:default;}

.warn{background:#FBE3DC;color:#7a2c17;border-left:5px solid var(--a-bad);
  padding:8px 12px;border-radius:4px;font-size:13px;margin-bottom:8px;}
.info{background:var(--a-bg2);border-left:5px solid var(--a-acc);color:var(--a-ink);
  padding:8px 12px;border-radius:4px;font-size:13px;margin-bottom:8px;line-height:1.6;}

.a-msg{position:fixed;top:64px;right:18px;z-index:12000;min-width:250px;max-width:440px;
  padding:11px 15px;border-radius:6px;display:none;font-size:14px;box-shadow:0 3px 12px rgba(0,0,0,.2);}
.a-msg.ok{background:#F7E0BD;color:#5b3a1e;border-left:5px solid var(--a-acc);}
.a-msg.bad{background:#FBE3DC;color:#7a2c17;border-left:5px solid var(--a-bad);}
.a-noperm{border:1.5px solid var(--a-line);background:var(--a-bg);border-radius:8px;padding:26px;color:var(--a-ink);}
.a-hint{font-size:11.5px;color:var(--a-ink2);margin-top:5px;line-height:1.6;}

@media print{
  .a-bar,.a-pager,.a-tabs,.a-mask,.nav_menu,.left_col,footer{display:none !important;}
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
      <h2 style="margin:6px 0;"><i class="fa fa-file-text-o" style="color:#F0A24B;"></i> 發票開立與轉出
        <small style="color:#8a6d45;">本系統不連動電子發票：產生清單 → 轉出 CSV 拿去平台開立 → 回填發票號碼</small></h2>
    </div>
    <div class="clearfix"></div>

<?php if (!$perms['canView']): ?>
    <div class="a-noperm">
      <h4><i class="fa fa-lock"></i> 無會計模組檢閱權限</h4>
      <p>請洽管理者於「使用者權限設定」指派「會計檢閱／會計登錄／會計管理員」角色。</p>
    </div>
<?php else: ?>
    <div class="a-tabs">
      <button class="tab-btn on" data-tab="cand"><i class="fa fa-plus-square-o"></i> 1. 待開立</button>
      <button class="tab-btn" data-tab="inv"><i class="fa fa-list"></i> 2. 發票管理（轉出／回填／折讓）</button>
      <span class="a-role" style="align-self:center;">目前角色：<b><?= htmlspecialchars($roleLbl) ?></b>
        <i class="fa fa-question-circle" id="btnRoleHelp" title="角色權限說明"></i></span>
    </div>

    <!-- ══ 分頁1：待開立 ══ -->
    <div id="tabCand">
      <div class="a-bar">
        <label>帳款月份</label>
        <input type="month" id="candBm">
        <button id="btnCandAllM" title="不限帳款月份，列出所有未開立">全部月份</button>
        <button id="btnCandThis">本月</button>
        <button id="btnCandPrev">上月</button>
        <button id="btnCandLoad" class="btn-warm"><i class="fa fa-refresh"></i> 重新計算</button>
        <label style="margin-left:8px;"><input type="checkbox" id="candShowNoLock"> 含尚未鎖帳的客戶</label>
        <label><input type="checkbox" id="candSplit"> 每張出貨單各開一張發票</label>
      </div>
      <div class="a-bar" id="candFilterBar">
        <label>客戶</label>
        <input type="text" id="candKw" list="candKwList" autocomplete="off" placeholder="輸入客戶ID／簡稱／抬頭／統編"
               style="width:240px;" data-eg-hint="輸入後選單會列出符合的客戶">
        <datalist id="candKwList"></datalist>
        <button id="btnCandFilterClear">清除篩選</button>
        <span id="candFilterInfo" style="color:#8a6d45;font-size:13px;"></span>
        <label style="margin-left:8px;">出貨單號</label>
        <input type="text" id="candDocNo" autocomplete="off" maxlength="30" style="width:170px;text-transform:uppercase;" data-eg-skip>
        <button id="btnCandDoc" class="btn-warm"><i class="fa fa-search"></i> 單筆開立</button>
        <span id="candDocMsg" style="color:#DD5138;font-size:12.5px;"></span>
        <?php if ($perms['canAdmin']): ?>
        <button id="btnEinvCfg" style="margin-left:auto;"><i class="fa fa-cog"></i> 電子發票設定</button>
        <?php endif; ?>
      </div>

      <div class="a-stat">
        <div><span class="n" id="cdGroups">—</span> <span class="l">客戶</span></div>
        <div><span class="n" id="cdCan">—</span> <span class="l">可開立</span></div>
        <div><span class="n bad" id="cdBlocked">—</span> <span class="l">未鎖帳／缺發票資料</span></div>
        <div class="sep"></div>
        <div><span class="n big" id="cdNet">—</span> <span class="l">未稅</span></div>
        <div><span class="n" id="cdTax">—</span> <span class="l">稅額</span></div>
        <div><span class="n big" id="cdTotal">—</span> <span class="l">含稅</span></div>
        <div class="sel">已選 <b id="cdSel">0</b> 家</div>
      </div>
      <div id="cdWarn"></div>

      <div class="a-bar" style="background:var(--a-bg2);">
        <button id="btnCdAll">全選可開立</button>
        <button id="btnCdNone">清除選取</button>
        <?php if ($perms['canEdit']): ?>
        <select id="discMode" title="只對主檔有設定折扣％的客戶有作用。原方式＝未稅×折扣％再加稅；含稅維持原金額＝折扣後加稅仍等於原金額（例：20,000 → 未稅19,048＋稅952＝20,000）" style="height:30px;">
          <option value="net">折扣：未稅扣％（原方式）</option>
          <option value="incl">折扣：含稅維持原金額</option>
        </select>
        <button id="btnCdCreate" class="btn-warm" disabled><i class="fa fa-file-text-o"></i> 產生發票草稿</button>
        <button id="btnManNew" title="沒有出貨／退貨單據也能開票（模具費、服務費…），發票號碼可先回填，但之後務必補傳票"><i class="fa fa-pencil-square-o"></i> 開立無單據發票</button>
        <?php endif; ?>
        <a href="erp_stmt_import.php" style="text-decoration:none;"><button type="button"><i class="fa fa-upload"></i> 匯入ERP對帳單</button></a>
        <a href="voucher.php" target="_blank" rel="noopener" title="新視窗開啟傳票管理" style="text-decoration:none;"><button type="button"><i class="fa fa-book"></i> 傳票管理</button></a>
        <a href="customer_invoice_data.php" target="_blank" rel="noopener" style="text-decoration:none;">
          <button type="button"><i class="fa fa-id-card-o"></i> 去補客戶發票資料</button></a>
      </div>

      <div class="a-wrap">
        <table class="a-t" id="tblCand">
          <thead><tr>
            <th style="width:32px;"><input type="checkbox" id="cdChkAll"></th>
            <th>客戶</th><th>統一編號</th><th>發票抬頭</th><th>發票資料</th>
            <th>憑證筆數</th><th>未稅</th><th>稅額</th><th>含稅</th><th>明細</th>
          </tr></thead>
          <tbody id="cdBody"><tr><td colspan="10" style="padding:22px;color:#8a6d45;">載入中…</td></tr></tbody>
        </table>
      </div>
      <div class="a-hint">
        「憑證」＝該帳款月份的出貨單與退貨單。<b>同期退貨會直接在發票中扣除</b>，不需另開折讓單。
        已開過發票的憑證不會再出現（資料庫層以唯一鍵防止同一張出貨被開兩次）；發票作廢後憑證會自動回到這裡。
        缺統一編號或發票抬頭的客戶無法開立，請先補齊主檔。
      </div>
    </div>

    <!-- ══ 分頁2：發票管理 ══ -->
    <div id="tabInv" style="display:none;">
      <div class="a-bar">
        <label>帳款月份</label>
        <input type="month" id="invBmFrom"> ~ <input type="month" id="invBmTo">
        <button id="btnInvAll" title="不限月份；只先載入第一頁，其餘依查詢結果分頁載入">所有資料</button>
        <button id="btnInvYear">本年度</button>
        <button id="btnInvThis">本月</button>
        <button id="btnInvPrev">上月</button>
        <label>狀態</label>
        <select id="invStatus">
          <option value="all">全部</option>
          <option value="draft">草稿（待轉出）</option>
          <option value="exported">已轉出（待回填號碼）</option>
          <option value="issued">已開立</option>
          <option value="void">已作廢</option>
        </select>
        <label>類型</label>
        <select id="invDocType">
          <option value="all">全部</option>
          <option value="INVOICE">發票</option>
          <option value="ALLOWANCE">折讓單</option>
        </select>
        <input type="text" id="invKw" placeholder="發票號碼／客戶／統編" style="width:190px;">
        <div style="flex-basis:100%;height:0;"></div>
        <label><input type="checkbox" id="invOnlyOpen"> 只看未收款的</label>
        <label>金額</label>
        <select id="invAmtType"><option value="net">未稅</option><option value="total">含稅</option></select>
        <input type="number" id="invAmtMin" placeholder="最小" style="width:100px;" min="0" step="1">
        <span>~</span>
        <input type="number" id="invAmtMax" placeholder="最大" style="width:100px;" min="0" step="1">
        <button id="btnInvLoad" class="btn-warm"><i class="fa fa-search"></i> 查詢</button>
      </div>

      <div class="a-stat">
        <div><span class="n" id="ivCount">—</span> <span class="l">張</span></div>
        <div><span class="n" id="ivDraft">—</span> <span class="l">草稿</span></div>
        <div><span class="n" id="ivExported">—</span> <span class="l">已轉出</span></div>
        <div><span class="n" id="ivIssued">—</span> <span class="l">已開立</span></div>
        <div class="sep"></div>
        <div><span class="n big" id="ivTotal">—</span> <span class="l">含稅合計</span></div>
        <div><span class="n bad" id="ivOpen">—</span> <span class="l">未收餘額</span></div>
        <div class="sel">已選 <b id="ivSel">0</b> 張</div>
      </div>
      <div id="ivAge"></div>

      <div class="a-bar" style="background:var(--a-bg2);">
        <?php if ($perms['canEdit']): ?>
        <button id="btnInvExport" class="btn-warm" disabled><i class="fa fa-file-excel-o"></i> 轉出電子發票 xlsx</button>
        <button id="btnInvCsv" disabled><i class="fa fa-download"></i> CSV（舊格式）</button>
        <label><input type="checkbox" id="expByItem"> 逐品項列出</label>
        <button id="btnInvMark" disabled><i class="fa fa-check-square-o"></i> 標記為已轉出</button>
        <button id="btnBackfillCsv"><i class="fa fa-upload"></i> 匯入平台已開立清單</button>
        <button id="btnRegroup" disabled title="勾選同一客戶、同一帳款月份的發票：合併成一張，或把一張拆成多張"><i class="fa fa-random"></i> 拆併重開</button>
        <button id="btnAttUp"><i class="fa fa-paperclip"></i> 上傳發票附件</button>
        <button id="btnAllowance"><i class="fa fa-reply"></i> 開折讓單</button>
        <?php endif; ?>
        <button id="btnInvPrint"><i class="fa fa-print"></i> 列印／PDF</button>
      </div>

      <div class="a-pager">
        <span id="ivPgInfo" style="margin-right:auto;color:#8a6d45;"></span>
        每頁 <select id="ivPerPage"><option>5</option><option selected>10</option><option>20</option><option>50</option></select> 筆
        <span id="ivPgBtns"></span>
      </div>

      <div class="a-wrap">
        <table class="a-t" id="tblInv">
          <thead><tr>
            <th style="width:32px;"><input type="checkbox" id="ivChkAll"></th>
            <th>類型</th><th>狀態</th><th>發票號碼/附件</th><th>開立日期</th>
            <th>客戶</th><th>統一編號</th><th>帳款月份</th>
            <th>未稅(折扣)</th><th>稅額</th><th>含稅</th><th>已收</th><th>未收</th><th>帳齡</th>
            <th>明細</th><th>操作</th>
          </tr></thead>
          <tbody id="ivBody"><tr><td colspan="16" style="padding:22px;color:#8a6d45;">請按查詢</td></tr></tbody>
        </table>
      </div>
      <div class="a-hint">
        流程：<b>草稿</b>（產生後）→ 轉出 CSV 並<b>標記為已轉出</b> → 到電子發票平台開立 →
        把實際號碼<b>回填</b>（可在「發票號碼」欄直接輸入，或用「匯入平台已開立清單」批次比對）→ 狀態變<b>已開立</b>。
        發票號碼須為 2 個英文字母＋8 位數字，系統會驗格式並防止重號。
        帳齡自發票開立日起算，只計已開立且尚有未收餘額者。
      </div>
    </div>
<?php endif; ?>
  </div>
  <?php include '../partPage/footer.html' ?>
</div>
</div>

<!-- 單筆開立：依單號列出尚未開發票的明細供勾選 -->
<!-- 無單據發票 -->
<div class="a-mask" id="mkMan"><div class="a-modal" style="width:880px;max-width:96vw;">
  <div class="m-head"><i class="fa fa-pencil-square-o"></i>&nbsp;開立無單據發票
    <span class="m-close" data-close="mkMan">✕</span></div>
  <div class="m-body">
    <div class="warn" style="margin-bottom:8px;">沒有出貨／退貨單據的發票（例：模具費、服務費）。<b>發票號碼可以先回填，但之後務必補開傳票</b>：到發票管理按紅色「補傳票」，沒補的發票會一直顯示這個紅鈕。</div>
    <div class="a-bar" style="margin-bottom:6px;">
      <label>客戶</label><input type="text" id="manCust" list="manCustList" autocomplete="off" placeholder="輸入客戶簡稱／抬頭／統編" style="width:260px;" data-eg-skip>
      <datalist id="manCustList"></datalist>
      <label style="margin-left:10px;">帳款月份</label><input type="month" id="manBm" style="width:150px;">
    </div>
    <div style="margin-bottom:6px;"><label>事由（必填）</label>
      <input type="text" id="manReason" maxlength="150" style="width:100%;box-sizing:border-box;" placeholder="例：模具費、無出貨單之服務費" data-eg-skip></div>
    <table class="a-t" style="width:100%;"><thead><tr><th style="width:36px;">#</th><th>品名</th><th style="width:90px;">數量</th><th style="width:120px;">單價(未稅)</th><th style="width:120px;">小計</th><th>商品備註(≤40字)</th></tr></thead>
      <tbody id="manBody"></tbody></table>
    <div style="margin-top:6px;display:flex;justify-content:space-between;"><button type="button" id="manAdd">＋ 加一列</button><span id="manSum" style="font-size:14px;"></span></div>
  </div>
  <div class="m-foot"><button data-close="mkMan">取消</button><button class="go" id="btnManOk"><i class="fa fa-file-text-o"></i> 產生發票草稿</button></div>
</div></div>

<!-- 無單據發票補傳票 -->
<div class="a-mask" id="mkManVch"><div class="a-modal narrow">
  <div class="m-head"><i class="fa fa-check-square-o"></i>&nbsp;無單據發票 開傳票 <span id="mvTitle"></span>
    <span class="m-close" data-close="mkManVch">✕</span></div>
  <div class="m-body">
    <div style="margin-bottom:6px;font-size:13px;color:#8a6d45;">分錄自動產生：借 應收帳款（含稅）、貸 銷項稅額、貸 銷貨收入，金額取發票本身。</div>
    <div style="margin-bottom:6px;"><label>ERP 傳票號碼</label> <input type="text" id="mvNo" maxlength="20" style="width:200px;" data-eg-skip></div>
    <div style="margin-bottom:6px;"><label>傳票日期</label> <input type="date" id="mvDate" style="width:160px;"></div>
    <div><label>備註</label> <input type="text" id="mvNote" maxlength="200" style="width:100%;box-sizing:border-box;" data-eg-skip></div>
  </div>
  <div class="m-foot"><button data-close="mkManVch">取消</button><button class="go" id="btnMvOk">開立傳票</button></div>
</div></div>

<div class="a-mask" id="mkDoc"><div class="a-modal">
  <div class="m-head"><i class="fa fa-file-text-o"></i>&nbsp;<span id="docTitle">單筆開立發票</span>
    <span class="m-close" data-close="mkDoc">✕</span></div>
  <div class="m-body" id="docBody"></div>
  <div class="m-foot"><span id="docSum" style="margin-right:auto;color:#8A5A2B;"></span>
    <?php if ($perms['canEdit']): ?><button id="btnDocCreate" class="btn-warm" disabled><i class="fa fa-file-text-o"></i> 產生發票草稿</button><?php endif; ?>
    <button data-close="mkDoc">關閉</button></div>
</div></div>

<!-- 憑證明細 -->
<div class="a-mask" id="mkItems"><div class="a-modal">
  <div class="m-head"><i class="fa fa-list"></i>&nbsp;<span id="itTitle">明細</span>
    <span class="m-close" data-close="mkItems">✕</span></div>
  <div class="m-body" id="itBody"></div>
  <div class="m-foot"><span id="itSelInfo" style="float:left;font-size:13px;color:#8a6d45;line-height:30px;"></span>
    <button data-close="mkItems">關閉</button>
    <button class="go" id="btnItGroup" style="display:none;" disabled><i class="fa fa-file-text-o"></i> 勾選的明細開成一張發票草稿</button></div>
</div></div>

<?php if ($perms['canEdit']): ?>
<!-- 發票拆併重開 -->
<div class="a-mask" id="mkRegroup"><div class="a-modal" style="width:900px;max-width:96vw;">
  <div class="m-head"><i class="fa fa-random"></i>&nbsp;發票拆併重開
    <span class="m-close" data-close="mkRegroup">✕</span></div>
  <div class="m-body">
    <div class="info">每筆明細填「組別」數字，<b>組別相同的會開成同一張新發票</b>（草稿）；選了的原發票會作廢。合併＝全部填同一組，拆分＝填不同組。
      折扣與預收扣除依新發票重算；<b>傳票以出貨憑證為依據，不需要重開</b>（稅額若因四捨五入有差會提示）。已有收款沖帳的發票要先取消沖帳。</div>
    <div style="margin:8px 0;"><button type="button" id="rgAll">全部合成一張</button> <button type="button" id="rgEach">每筆各一張</button>
      　拆併原因：<input type="text" id="rgReason" style="width:280px;" placeholder="例：客戶要求合併開立"></div>
    <div id="rgKeepBox" style="margin:6px 0;display:none;"><label style="cursor:pointer;"><input type="checkbox" id="rgKeep"> <b>不作廢原發票</b>：留在原發票的是第 <input type="number" min="1" step="1" id="rgKeepG" value="1" style="width:56px;"> 組（原發票號碼保留在該組），其餘各組開成新發票草稿（僅限單張發票；已開立者需另行更正電子發票）</label></div>
    <div id="rgBody"></div>
  </div>
  <div class="m-foot"><button data-close="mkRegroup">取消</button><button class="go" id="btnRgOk"><i class="fa fa-check"></i> <span id="rgOkTxt">作廢原發票並重開</span></button></div>
</div></div>

<!-- 發票附件：多檔上傳（依檔名發票號碼自動連結）／附件清單 -->
<div class="a-mask" id="mkAtt"><div class="a-modal">
  <div class="m-head"><i class="fa fa-paperclip"></i>&nbsp;上傳發票附件（可一次選多個檔）
    <span class="m-close" data-close="mkAtt">✕</span></div>
  <div class="m-body">
    <div class="info">檔名須含發票號碼（英文 2 碼＋數字 8 碼，例如 <b>HW79714300</b>.pdf 或 HW79714300_對帳單.jpg），系統會自動連結到該發票；
      同一張發票可有多個附件。檔名找不到號碼、或系統還沒有這個發票號碼（尚未回填）的檔不會寫入，會列出原因。單檔上限 20MB。</div>
    <div class="a-bar"><input type="file" id="attFiles" multiple style="font-size:13px;"></div>
    <div id="attPreview" style="font-size:13px;"></div>
    <div id="attResult" style="font-size:13px;margin-top:8px;"></div>
  </div>
  <div class="m-foot"><button data-close="mkAtt">關閉</button>
    <button class="go" id="btnAttGo" disabled><i class="fa fa-upload"></i> 上傳</button></div>
</div></div>
<div class="a-mask" id="mkAttList"><div class="a-modal">
  <div class="m-head"><i class="fa fa-paperclip"></i>&nbsp;<span id="attListTitle">發票附件</span>
    <span class="m-close" data-close="mkAttList">✕</span></div>
  <div class="m-body"><div id="attListBody"></div></div>
  <div class="m-foot"><button data-close="mkAttList">關閉</button></div>
</div></div>

<!-- 匯入平台已開立清單 -->
<div class="a-mask" id="mkEinv"><div class="a-modal" style="width:1100px;max-width:96vw;">
  <div class="m-head"><i class="fa fa-file-excel-o"></i>&nbsp;電子發票匯入檔預覽
    <span class="m-close" data-close="mkEinv">✕</span></div>
  <div class="m-body">
    <div class="a-bar" style="margin-bottom:8px;">
      <label>發票開立日期</label>
      <input type="date" id="einvDate" style="width:160px;">
      <label style="margin-left:10px;">時間</label>
      <input type="text" id="einvTime" maxlength="5" style="width:70px;" data-eg-hint="例 18:30" autocomplete="off">
      <span id="einvRange" style="color:#8a6d45;font-size:13px;"></span>
    </div>
    <div id="einvWarn"></div>
    <div id="einvPre"></div>
    <div id="einvSum" style="margin-bottom:6px;font-size:13px;color:#5b3a1e;"></div>
    <div style="overflow:auto;max-height:52vh;"><table class="a-t" id="tblEinv"></table></div>
    <div style="margin-top:8px;font-size:12px;color:#8a6d45;">
      下載後這些發票即標記為「已轉出」；開立後請到「發票管理」回填發票號碼與發票日期（發票日期不一定是匯入日）。
    </div>
  </div>
  <div class="m-foot">
    <button data-close="mkEinv">取消</button>
    <button id="btnEinvOk" title="不下載檔案，只把開立日期寫入發票">確定（不下載）</button>
    <button class="go" id="btnEinvDl"><i class="fa fa-download"></i> 下載 xlsx 並標記已轉出</button>
  </div>
</div></div>

<div class="a-mask" id="mkEinvCfg"><div class="a-modal narrow">
  <div class="m-head"><i class="fa fa-cog"></i>&nbsp;電子發票設定
    <span class="m-close" data-close="mkEinvCfg">✕</span></div>
  <div class="m-body">
    <div style="margin-bottom:12px;">
      <label>每張電子發票筆數上限</label><br>
      <input type="number" id="cfgMaxRows" min="1" max="500" step="1" style="width:120px;"> 筆
      <div style="font-size:12px;color:#8a6d45;">超過時自動切成多張（訂單編號加 -1、-2…）。各客戶的「頁數上限」＝此筆數 × 頁數。</div>
    </div>
    <div style="margin-bottom:12px;">
      <label>發票日期的時間（預設）</label><br>
      <input type="text" id="cfgTime" maxlength="5" style="width:90px;" autocomplete="off" data-eg-hint="例 18:30">
      <div style="font-size:12px;color:#8a6d45;">匯入檔「發票日期」欄的時間部分（HH:MM），預設 18:30；匯出預覽時仍可臨時修改。</div>
    </div>
    <div>
      <label>開立日期可往前幾天</label><br>
      <input type="number" id="cfgBackDays" min="0" max="60" step="1" style="width:120px;"> 天
      <div style="font-size:12px;color:#8a6d45;">往後固定到「今天所在月份」月底。</div>
    </div>
    <div style="margin-top:12px;padding:8px 10px;background:#FFF3D6;border:1px solid #F0A24B;border-radius:6px;">
      <label style="cursor:pointer;margin:0;"><input type="checkbox" id="cfgBackfill"> 開補帳模式（限今天）</label>
      <div style="font-size:12px;color:#8a6d45;">勾選後，<b>今天</b>開立日期不受「可往前幾天」限制（補舊帳用）；隔天自動失效，需要時要再來勾選一次。</div>
    </div>
  </div>
  <div class="m-foot"><button data-close="mkEinvCfg">取消</button>
    <button class="go" id="btnEinvCfgSave"><i class="fa fa-check"></i> 儲存</button></div>
</div></div>

<div class="a-mask" id="mkBf"><div class="a-modal">
  <div class="m-head"><i class="fa fa-upload"></i>&nbsp;匯入平台「已開立清單」回填發票號碼
    <span class="m-close" data-close="mkBf">✕</span></div>
  <div class="m-body">
    <div class="info">
      從電子發票平台匯出「已開立發票清單」CSV 上傳即可。系統會用<b>買方統一編號</b>比對到待回填的發票，
      同一統編有多張時再以<b>含稅金額</b>挑最接近的。支援 UTF-8 與 Big5、日期格式 2026/5/5、20260505、2026-05-05 皆可。
      比對不到的列不會寫入，會列出來讓你人工處理。
    </div>
    <div class="a-bar">
      <input type="file" id="bfFile" accept=".csv,text/csv" style="font-size:13px;">
      <button id="btnBfGo" class="btn-warm"><i class="fa fa-search"></i> 比對</button>
      <span id="bfSummary" style="font-size:13px;color:#5b3a1e;margin-left:8px;"></span>
    </div>
    <div id="bfResult"></div>
  </div>
  <div class="m-foot">
    <span id="bfSel" style="float:left;color:#5b3a1e;font-size:13px;line-height:32px;"></span>
    <button data-close="mkBf">取消</button>
    <button class="go" id="btnBfApply" disabled><i class="fa fa-check"></i> 回填勾選的發票號碼</button>
  </div>
</div></div>

<!-- 折讓單 -->
<div class="a-mask" id="mkAllow"><div class="a-modal">
  <div class="m-head"><i class="fa fa-reply"></i>&nbsp;開立銷貨折讓證明單
    <span class="m-close" data-close="mkAllow">✕</span></div>
  <div class="m-body">
    <div class="info">
      折讓單用於<b>發票已經開立之後才發生的退貨</b>。若退貨與出貨在同一帳款月份，
      在「待開立」階段就已經直接從發票金額中扣除，不需要開折讓單。
    </div>
    <div class="a-bar">
      <label>客戶</label>
      <input type="text" id="alCust" placeholder="輸入客戶簡稱" style="width:190px;">
      <button id="btnAlLoad" class="btn-warm">查詢可折讓資料</button>
    </div>
    <div id="alBox"></div>
  </div>
  <div class="m-foot">
    <span id="alSel" style="float:left;color:#5b3a1e;font-size:13px;line-height:32px;"></span>
    <button data-close="mkAllow">取消</button>
    <button class="go" id="btnAlCreate" disabled><i class="fa fa-check"></i> 建立折讓單</button>
  </div>
</div></div>
<?php endif; ?>

<!-- 角色說明 -->
<div class="a-mask" id="mkRole"><div class="a-modal narrow">
  <div class="m-head">角色權限說明<span class="m-close" data-close="mkRole">✕</span></div>
  <div class="m-body" style="font-size:13.5px;color:#5b3a1e;line-height:1.9;">
    <b>管理者</b>：固定擁有全部權限。<br>
    <b>會計管理員</b>：會計登錄的全部權限，另可設定電子發票筆數／日期／時間等。<br>
    <b>會計登錄</b>：可產生發票、轉出、回填號碼、<b>作廢發票</b>、開折讓單。<br>
    <b>會計檢閱</b>：僅可查詢與列印。<br>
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
var TAX_RATE  = <?= json_encode($taxRate) ?>;

var CSRF = '';
var cand = [], candSel = {};
var invRows = [], invSel = {}, ivPage = 1, ivPerPage = 10, ivTotal = 0;
var bfMatched = [], alData = null;

var READY_LABEL  = {ok:'可開立', no_tax:'缺統編', bad_tax:'統編錯誤', no_full:'缺發票抬頭', no_lock:'尚未鎖帳'};
var STATUS_LABEL = {draft:'草稿', exported:'已轉出', issued:'已開立', void:'已作廢'};

function esc(s){ return String(s==null?'':s).replace(/[&<>"']/g,function(c){
  return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
function nf(n){ return Math.round(Number(n)||0).toLocaleString('en-US'); }
function np(n){ var v=Number(n)||0; return String(parseFloat(v.toFixed(4))); }
function toast(m,bad){
  var $m=$('#msg').removeClass('ok bad').addClass(bad?'bad':'ok').html(m).stop(true,true).fadeIn(150);
  clearTimeout($m.data('t')); $m.data('t',setTimeout(function(){ $m.fadeOut(400); },bad?7000:3800));
}
function openMask(id){ $('#'+id).addClass('show'); }
function closeMask(id){ $('#'+id).removeClass('show'); }
$(document).on('click','[data-close]',function(){ closeMask($(this).data('close')); });
$(document).on('click','.a-mask',function(e){ if(e.target===this && this.id!=='mkEinv') $(this).removeClass('show'); });   // 電子發票匯入檔預覽：只能按鈕或 ✕ 關閉
$('#btnRoleHelp').on('click',function(){ openMask('mkRole'); });
function qs(o){ return Object.keys(o).map(function(k){ return k+'='+encodeURIComponent(o[k]); }).join('&'); }

/* 台灣電子發票號碼：2 英文字母 + 8 數字 */
function validInvNo(s){ return /^[A-Z]{2}\d{8}$/.test(String(s||'').toUpperCase()); }

/* 分頁切換 */
$('.tab-btn').on('click',function(){
  var t=$(this).data('tab');
  $('.tab-btn').removeClass('on'); $(this).addClass('on');
  $('#tabCand').toggle(t==='cand');
  $('#tabInv').toggle(t==='inv');
  if(t==='inv' && !invRows.length) loadInv();
});

/* 預設上個月 */
(function(){
  var d=new Date(); d.setDate(1); d.setMonth(d.getMonth()-1);
  var m=d.getFullYear()+'-'+('0'+(d.getMonth()+1)).slice(-2);
  $('#candBm').val('');   // 待開立預設不限帳款月份（顯示所有未開立）
  // 發票管理：預設不限帳款月份（顯示所有資料，補開舊發票才看得到輸入框）
  $('#invBmFrom,#invBmTo').val('');
})();
$('#btnInvThis,#btnInvPrev').on('click',function(){
  var d=new Date(); d.setDate(1); if(this.id==='btnInvPrev') d.setMonth(d.getMonth()-1);
  var m=d.getFullYear()+'-'+('0'+(d.getMonth()+1)).slice(-2);
  $('#invBmFrom').val(m); $('#invBmTo').val(m); ivPage=1; loadInv();
});
$('#btnInvYear').on('click',function(){
  var y=new Date().getFullYear(); $('#invBmFrom').val(y+'-01'); $('#invBmTo').val(y+'-12'); ivPage=1; loadInv();
});
$('#btnInvAll').on('click',function(){ $('#invBmFrom,#invBmTo').val(''); ivPage=1; loadInv(); });
$('#btnCandAllM').on('click',function(){ $('#candBm').val(''); loadCand(); });
$('#btnCandThis').on('click',function(){
  var d=new Date();
  $('#candBm').val(d.getFullYear()+'-'+('0'+(d.getMonth()+1)).slice(-2));
  loadCand();
});
$('#btnCandPrev').on('click',function(){
  var v=$('#candBm').val(); if(!v){ var n=new Date(); v=n.getFullYear()+'-'+('0'+(n.getMonth()+1)).slice(-2); }
  var p=v.split('-'), d=new Date(+p[0], +p[1]-2, 1);
  $('#candBm').val(d.getFullYear()+'-'+('0'+(d.getMonth()+1)).slice(-2));
  loadCand();
});

$.getJSON(API,{action:'meta'},function(r){
  if(!r.ok){ toast(esc(r.error||'初始化失敗'), true); return; }
  CSRF=r.csrf;
  /* 由對帳作業帶來（?bm=2026-11&customer=德士）：切到該帳款月份、篩出該客戶並自動勾選，按「產生發票草稿」即可 */
  var q=new URLSearchParams(location.search), qBm=q.get('bm'), qCust=(q.get('customer')||'').trim();
  if(/^\d{4}-\d{2}$/.test(qBm||'') && qCust){
    $('#candBm').val(qBm); $('#invBmFrom').val(qBm); $('#invBmTo').val(qBm);
    window.afterCand=function(){
      $('#candKw').val(qCust); refreshCandKwList();
      var g=cand.filter(function(x){ return x.customer===qCust; })[0];
      if(g && g.can_issue && CAN_EDIT){ candSel={}; candSel[qCust]=1; renderCand(); toast('已帶入 <b>'+esc(qCust)+'</b>（'+esc(qBm)+'）的待開立憑證並勾選，確認後按「產生發票草稿」'); }
      else if(g && !g.can_issue){ renderCand(); toast(esc(qCust)+(g.inv_ready==='no_lock'?' 的對帳單尚未確認鎖帳，請先到「對帳作業」完成對帳並鎖帳才能開發票':' 的發票資料不完整（缺統編或抬頭），請先到「客戶發票資料維護」補齊'), true); }
      else { $('#invKw').val(qCust); $('.tab-btn[data-tab=inv]').click(); toast(esc(qCust)+' '+esc(qBm)+' 沒有待開立的憑證（可能已有發票草稿），已切到發票管理並篩出該客戶'); }
    };
  }
  /* 由傳票頁「開預收發票」帶來（?inv=發票ID&bm=帳款月份）：切到發票管理並直接開啟該張的電子發票預覽 */
  var qInv=parseInt(q.get('inv')||'0',10);
  if(qInv>0){
    if(/^\d{4}-\d{2}$/.test(qBm||'')){ $('#invBmFrom').val(qBm); $('#invBmTo').val(qBm); }
    window.afterInv=function(){ if(invRows.some(function(v){ return +v.invoice_id===qInv; })) openEinv([qInv]); else toast('找不到發票 #'+qInv+'，請在發票管理查詢', true); };
    $('.tab-btn[data-tab=inv]').click();
  }
  loadCand();
  /* 由對帳單總覽帶來（?invdoc=發票ID）：直接開啟該張發票／折讓單的憑證明細 */
  var qDoc=parseInt(q.get('invdoc')||'0',10);
  if(qDoc>0) $('<button class="iv-detail" data-id="'+qDoc+'">').appendTo('body').hide().click().remove();
}).fail(function(){ toast('無法連線到會計 API', true); });

/* ══════════════ 分頁1：待開立 ══════════════ */
function loadCand(){
  var bm=$('#candBm').val()||'';   // 空白＝所有未開立
  $('#cdBody').html('<tr><td colspan="10" style="padding:22px;color:#8a6d45;">計算中…</td></tr>');
  candSel={};
  $.post(API+'?action=inv_candidates',{bm:bm},function(r){
    if(!r.ok){ toast(esc(r.error||'查詢失敗'), true); return; }
    cand=r.groups||[];
    var s=r.summary||{};
    $('#cdGroups').text(nf(s.groups)); $('#cdCan').text(nf(s.can_issue));
    $('#cdBlocked').text(nf(s.blocked));
    $('#cdNet').text(nf(s.net_amt)); $('#cdTax').text(nf(s.tax_amt)); $('#cdTotal').text(nf(s.total_amt));
    var nLock=cand.filter(function(g){return g.inv_ready==='no_lock';}), nData=cand.filter(function(g){return !g.can_issue && g.inv_ready!=='no_lock';});
    var sumT=function(a){ return a.reduce(function(x,g){return x+g.total_amt;},0); };
    $('#cdWarn').html((nLock.length
        ? '<div class="warn"><b>'+nf(nLock.length)+'</b> 家客戶的對帳單尚未確認鎖帳（金額 '+nf(sumT(nLock))+' 元），對完帳並「確認正確（鎖帳）」後才能開發票。請到「對帳作業」處理。</div>' : '')
      +(nData.length
        ? '<div class="warn"><b>'+nf(nData.length)+'</b> 家客戶因為缺統一編號或發票抬頭而無法開立發票（金額 '+nf(sumT(nData))+' 元）。請先到「客戶發票資料維護」補齊。</div>' : ''));
    refreshCandKwList();
    renderCand();
    if(window.afterCand){ var f=window.afterCand; window.afterCand=null; f(); }
  },'json').fail(function(){ toast('查詢失敗', true); });
}

/* 客戶模糊搜尋＋金額範圍（前端對已載入的整月資料篩，資料量為客戶數，不需分頁） */
function candMatch(g){
  var kw=($('#candKw').val()||'').trim().toLowerCase();
  if(kw){
    var hay=[g.customer,g.customer_id,g.customer_full,g.tax_id].join(' ').toLowerCase();
    if(!kw.split(/\s+/).every(function(w){ return hay.indexOf(w)>=0; })) return false;
  }
  return true;
}
function refreshCandKwList(){
  var kw=($('#candKw').val()||'').trim().toLowerCase(), h='', n=0;
  cand.forEach(function(g){
    if(n>=30) return;
    var hay=[g.customer,g.customer_id,g.customer_full,g.tax_id].join(' ').toLowerCase();
    if(kw && !kw.split(/\s+/).every(function(w){ return hay.indexOf(w)>=0; })) return;
    h+='<option value="'+esc(g.customer)+'">'+esc((g.customer_id||'')+' '+(g.customer_full||''))+'</option>'; n++;
  });
  $('#candKwList').html(h);
}
$('#candKw').on('input', function(){ refreshCandKwList(); renderCand(); });
$('#btnCandFilterClear').on('click',function(){
  $('#candKw').val('');
  refreshCandKwList(); renderCand();
});

function readyMissing(g){
  var m=[];
  if(g.inv_ready==='no_lock') return '對帳單尚未確認鎖帳，請先到對帳作業鎖帳';
  if(!g.in_master) return '客戶主檔找不到此對象，請先建立或對應客戶主檔';
  if(!g.tax_id) m.push('統一編號');
  else if(g.inv_ready==='bad_tax') m.push('統一編號有誤（'+g.tax_id+'）');
  if(!g.customer_full) m.push('發票抬頭全名');
  return m.length ? '缺少：'+m.join('、')+'（到「去補客戶發票資料」補齊）' : '';
}
function renderCand(){
  var showNL = $('#candShowNoLock').is(':checked');
  var base = showNL ? cand : cand.filter(function(g){ return g.inv_ready!=='no_lock'; });   // 預設：可開立＋已鎖帳但資料不全的
  var list = base.filter(candMatch);
  $('#candFilterInfo').text(list.length!==base.length ? '篩選後 '+list.length+' / '+base.length+' 家' : '');
  if(!list.length){
    var hid = showNL ? [] : cand.filter(function(g){ return g.inv_ready==='no_lock' && candMatch(g); });
    var msg = hid.length
      ? '符合條件的 '+hid.length+' 筆尚未鎖帳：'+hid.map(function(g){ return esc(g.customer)+'（含稅 '+nf(g.total_amt)+'）'; }).join('、')
        +'。請勾選「含尚未鎖帳的客戶」查看，或先到對帳作業鎖帳。'
      : '沒有待開立的憑證（可能都已開過發票，或勾選「含尚未鎖帳的客戶」看尚未對帳的客戶）。';
    $('#cdBody').html('<tr><td colspan="10" style="padding:22px;color:#8a6d45;">'+msg+'</td></tr>');
    updateCdSel(); return;
  }
  var h='';
  list.forEach(function(g){
    var k=g.key||g.customer;
    h+='<tr data-c="'+esc(k)+'" class="'+(candSel[k]?'on ':'')+(g.can_issue?'':'blocked')+'">'
      +'<td><input type="checkbox" class="cd-ck"'+(candSel[k]?' checked':'')
        +(g.can_issue&&CAN_EDIT?'':' disabled')+'></td>'
      +'<td class="l">'+esc(g.customer)+($('#candBm').val()?'':' <span class="pill" title="帳款月份">'+esc(g.billing_month)+'</span>')+(g.batch_cnt?' <span class="pill" style="background:#C77C1A;color:#fff;" title="同月分次鎖帳，每次鎖帳一列，可勾選多列一起開立">第'+g.batch_seq+'次鎖帳</span>':'')+(g.in_master?'':' <span class="pill s-bad_tax">未對應主檔</span>')+'</td>'
      +'<td>'+esc(g.tax_id||'—')+'</td>'
      +'<td class="l">'+esc(g.customer_full||'—')+'</td>'
      +'<td><span class="pill s-'+g.inv_ready+'">'+esc(READY_LABEL[g.inv_ready]||g.inv_ready)+'</span>'
        +(g.inv_ready==='ok'?'':'<div style="font-size:11px;color:#DD5138;line-height:1.4;">'+esc(readyMissing(g))+'</div>')+'</td>'
      +'<td class="r">'+nf(g.item_cnt)+'</td>'
      +'<td class="r"><b>'+nf(g.net_amt)+'</b></td>'
      +'<td class="r">'+nf(g.tax_amt)+'</td>'
      +'<td class="r"><b style="color:#8A5A2B;">'+nf(g.total_amt)+'</b></td>'
      +'<td><button class="btn-mini cd-detail" data-c="'+esc(k)+'">憑證</button></td>'
      +'</tr>';
  });
  $('#cdBody').html(h);
  updateCdSel();
}
$('#candShowNoLock').on('change', renderCand);

$(document).on('change','.cd-ck',function(){
  var k=$(this).closest('tr').data('c');
  if(this.checked) candSel[k]=1; else delete candSel[k];
  $(this).closest('tr').toggleClass('on', this.checked);
  updateCdSel();
});
$('#cdChkAll').on('change',function(){
  var on=this.checked;
  $('#cdBody .cd-ck:not(:disabled)').prop('checked',on).each(function(){
    var k=$(this).closest('tr').data('c');
    if(on) candSel[k]=1; else delete candSel[k];
    $(this).closest('tr').toggleClass('on',on);
  });
  updateCdSel();
});
/* 單筆開立：輸入出貨／退貨單號 → 查出客戶與帳款月份 → 只列這張單尚未開發票的明細供勾選 */
var DOCG=null;
function findDocInv(){
  var no=$.trim($('#candDocNo').val()).toUpperCase(); $('#candDocMsg').text('');
  if(!no){ $('#candDocMsg').text('請輸入單號'); return; }
  $.post(API+'?action=vch_find_doc',{no:no},function(f){
    if(!f.ok){ $('#candDocMsg').text(f.error||'查詢失敗'); return; }
    $.post(API+'?action=inv_candidates',{bm:f.bm,doc_no:f.no},function(r){
      if(!r.ok){ $('#candDocMsg').text(r.error||'查詢失敗'); return; }
      var g=(r.groups||[])[0];
      if(!g || !(g.items||[]).length){ $('#candDocMsg').text(f.no+' 沒有尚未開發票的明細（可能已全數開立）'); return; }
      DOCG={g:g,bm:f.bm,no:f.no,sel:{}};
      g.items.forEach(function(it,i){ DOCG.sel[i]=1; });
      renderDoc(); openMask('mkDoc');
    },'json').fail(function(){ $('#candDocMsg').text('查詢失敗'); });
  },'json').fail(function(){ $('#candDocMsg').text('查詢失敗'); });
}
function renderDoc(){
  var g=DOCG.g, h='';
  if(g.inv_ready!=='ok') h+='<div class="warn">此客戶發票資料不完整（'+esc(READY_LABEL[g.inv_ready]||g.inv_ready)+'），無法開立，請先到「客戶發票資料維護」補齊。</div>';
  h+='<div style="margin-bottom:6px;"><b>'+esc(g.customer)+'</b>　帳款月份 '+esc(DOCG.bm)+'　單號 '+esc(DOCG.no)+'</div>'
    +'<table class="a-t"><thead><tr><th></th><th>類型</th><th>單號</th><th>日期</th><th>料號</th><th>品名規格</th><th>數量</th><th>單價</th><th>金額</th></tr></thead><tbody>';
  g.items.forEach(function(it,i){
    var ret=(it.src_type==='IR');
    h+='<tr class="'+(DOCG.sel[i]?'pick':'')+'"'+(ret?' style="color:#DD5138;"':'')+'><td><input type="checkbox" class="doc-ck" data-i="'+i+'"'+(DOCG.sel[i]?' checked':'')+(g.inv_ready==='ok'&&CAN_EDIT?'':' disabled')+'></td>'
      +'<td>'+(ret?'退貨':'出貨')+'</td><td>'+esc(it.src_no)+'</td><td>'+esc(it.src_date)+'</td>'
      +'<td class="l">'+esc(it.product_id)+'</td><td class="l">'+esc((it.spec||'').substr(0,24))+'</td>'
      +'<td class="r">'+nf(it.qty)+'</td><td class="r">'+np(it.unit_price)+'</td><td class="r">'+nf(it.amount)+'</td></tr>';
  });
  h+='</tbody></table>';
  $('#docBody').html(h); updDoc();
}
function updDoc(){
  var n=0, amt=0;
  DOCG.g.items.forEach(function(it,i){ if(DOCG.sel[i]){ n++; amt+=Number(it.amount)||0; } });
  $('#docSum').text('已選 '+n+' 筆，未稅 '+nf(amt)); $('#btnDocCreate').prop('disabled', !n || DOCG.g.inv_ready!=='ok');
}
$(document).on('change','.doc-ck',function(){ var i=$(this).data('i'); if(this.checked) DOCG.sel[i]=1; else delete DOCG.sel[i]; $(this).closest('tr').toggleClass('pick',this.checked); updDoc(); });
$('#btnCandDoc').on('click',findDocInv);
$('#candDocNo').on('keydown',function(e){ if(e.key==='Enter'){ e.preventDefault(); findDocInv(); } });
$('#btnDocCreate').on('click',function(){
  if(!DOCG) return;
  var src=[]; DOCG.g.items.forEach(function(it,i){ if(DOCG.sel[i]) src.push({src_type:it.src_type,src_id:it.src_id}); });
  if(!src.length) return;
  if(!confirm('確定為所選 '+src.length+' 筆明細產生一張發票草稿？\n（單筆開立，不經對帳單鎖帳）')) return;
  var $b=$(this).prop('disabled',true);
  $.post(API+'?action=inv_create',{csrf:CSRF,sel:JSON.stringify([{customer:DOCG.g.customer,billing_month:DOCG.bm,doc_no:DOCG.no,src:src}]),split_by_src:0,disc_mode:$('#discMode').val()||'net'},function(r){
    $b.prop('disabled',false);
    if(!r.ok){ toast(esc(r.error||'產生失敗'), true); return; }
    toast('<b>'+esc(r.message)+'</b>'); if(r.errors && r.errors.length) toast(r.errors.map(esc).join('<br>'), true);
    closeMask('mkDoc'); invRows=[]; loadCand();
    var ids=(r.invoices||[]).map(function(x){ return x.invoice_id; });
    if(ids.length){ FRESH=ids.slice(); $('.tab-btn[data-tab=inv]').click(); openEinv(ids); } else $('.tab-btn[data-tab=inv]').click();
  },'json').fail(function(x){ $b.prop('disabled',false); var m='產生失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m), true); });
});
$('#btnCdAll').on('click',function(){ $('#cdChkAll').prop('checked',true).trigger('change'); });
$('#btnCdNone').on('click',function(){ $('#cdChkAll').prop('checked',false).trigger('change'); candSel={}; renderCand(); });
function updateCdSel(){
  var n=Object.keys(candSel).length;
  $('#cdSel').text(nf(n));
  $('#btnCdCreate').prop('disabled', n===0);
}

$(document).on('click','.cd-detail',function(){
  var k=$(this).data('c'), g=null;
  cand.forEach(function(x){ if((x.key||x.customer)===k) g=x; });
  if(!g) return;
  $('#itTitle').text('待開立憑證　'+g.customer+'　'+g.billing_month);
  ITG={g:g,sel:{}};
  var canGrp=!!(g.can_issue && CAN_EDIT);
  var h='<table class="a-t"><thead><tr><th>'+(canGrp?'<input type="checkbox" id="itCkAll">':'#')+'</th><th>類型</th><th>單號</th><th>日期</th>'
       +'<th>料號</th><th>品名規格</th><th>數量</th><th>單價</th><th>金額</th></tr></thead><tbody>';
  (g.items||[]).forEach(function(it,i){
    var ret=(it.src_type==='IR');
    h+='<tr class="'+(ITG.sel[i]?'pick':'')+'"'+(ret?' style="color:#DD5138;"':'')+'><td>'+(canGrp?'<input type="checkbox" class="it-ck" data-i="'+i+'">':(i+1))+'</td>'
      +'<td>'+(ret?'退貨':'出貨')+'</td><td>'+esc(it.src_no)+'</td><td>'+esc(it.src_date)+'</td>'
      +'<td class="l">'+esc(it.product_id)+'</td><td class="l">'+esc((it.spec||'').substr(0,24))+'</td>'
      +'<td class="r">'+nf(it.qty)+'</td><td class="r">'+np(it.unit_price)+'</td>'
      +'<td class="r">'+nf(it.amount)+'</td></tr>';
  });
  $('#btnItGroup').toggle(canGrp); updItSel();
  h+='</tbody></table><div style="text-align:right;margin-top:8px;font-size:14px;">'
    +'未稅 <b>'+nf(g.net_amt)+'</b>　稅額 <b>'+nf(g.tax_amt)+'</b>　含稅 <b style="color:#DD5138;">'
    +nf(g.total_amt)+'</b></div>';
  $('#itBody').html(h);
  openMask('mkItems');
});

/* 無單據發票：開立與補傳票 */
function manRow(i){ return '<tr><td>'+(i+1)+'</td><td><input type="text" class="man-f" data-k="spec" maxlength="120" style="width:100%;box-sizing:border-box;" data-eg-skip></td>'
  +'<td><input type="text" class="man-f" data-k="qty" value="1" style="width:100%;box-sizing:border-box;text-align:right;" data-eg-skip></td>'
  +'<td><input type="text" class="man-f" data-k="unit_price" style="width:100%;box-sizing:border-box;text-align:right;" data-eg-skip></td>'
  +'<td class="r man-amt">0</td><td><input type="text" class="man-f" data-k="note" maxlength="40" style="width:100%;box-sizing:border-box;" data-eg-skip></td></tr>'; }
function manCalc(){
  var net=0; $('#manBody tr').each(function(){ var q=parseFloat($(this).find('[data-k=qty]').val())||0, p=parseFloat($(this).find('[data-k=unit_price]').val())||0, a=Math.round(q*p*100)/100; net+=a; $(this).find('.man-amt').text(nf(a)); });
  net=Math.round(net); $('#manSum').html('未稅 <b>'+nf(net)+'</b>　稅額 <b>'+nf(Math.round(net*0.05))+'</b>　含稅 <b style="color:#DD5138;">'+nf(net+Math.round(net*0.05))+'</b>');
}
$('#btnManNew').on('click',function(){
  $('#manCust,#manReason').val(''); $('#manBm').val($('#candBm').val()||'');
  $('#manBody').html(manRow(0)); manCalc(); openMask('mkMan');
});
/* Enter 跳到下一個輸入框（客戶→月份→事由→各列品名／數量／單價／備註）；最後一格按 Enter 停在「產生發票草稿」鈕 */
$('#mkMan').on('keydown','input',function(e){
  if(e.key!=='Enter' || e.isComposing) return;
  e.preventDefault();
  var $all=$('#mkMan input:visible').not('[readonly],[disabled]'), i=$all.index(this);
  if(i>=0 && i<$all.length-1) $all.eq(i+1).focus().select();
  else $('#btnManOk').focus();
});
$('#mkMan').on('focus','input',function(){ var t=this; setTimeout(function(){ if(t.select && t.type==='text') t.select(); },0); });
$('#manAdd').on('click',function(){ $('#manBody').append(manRow($('#manBody tr').length)); });
$(document).on('input','.man-f',manCalc);
$('#manCust').on('input',function(){
  var kw=$.trim($(this).val()); if(kw.length<1) return;
  $.getJSON(API,{action:'customers',kw:kw},function(r){
    $('#manCustList').html((r.rows||[]).slice(0,30).map(function(c){ return '<option value="'+esc(c.customer)+'">'+esc((c.customer_full||'')+' '+(c.tax_id||'')+' '+c.customer_id)+'</option>'; }).join(''));
  });
});
$('#btnManOk').on('click',function(){
  var items=[]; $('#manBody tr').each(function(){ var o={}; $(this).find('.man-f').each(function(){ o[$(this).data('k')]=$(this).val(); }); items.push(o); });
  var cust=$.trim($('#manCust').val()), bm=$('#manBm').val(), rs=$.trim($('#manReason').val());
  if(!cust){ toast('請選擇客戶', true); return; }
  if(!/^\d{4}-\d{2}$/.test(bm||'')){ toast('請選擇帳款月份', true); return; }
  if(!rs){ toast('請填寫無單據開立事由', true); return; }
  var $b=$(this).prop('disabled',true);
  $.post(API+'?action=inv_manual_create',{csrf:CSRF,customer:cust,billing_month:bm,reason:rs,items:JSON.stringify(items)},function(r){
    $b.prop('disabled',false);
    if(!r.ok){ toast(esc(r.error||'建立失敗'), true); return; }
    toast('<b>'+esc(r.message)+'</b>'); closeMask('mkMan'); invRows=[];
    $('.tab-btn[data-tab=inv]').click();
  },'json').fail(function(x){ $b.prop('disabled',false); var m='建立失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m), true); });
});
var MV_ID=0;
$(document).on('click','.iv-manvch',function(){
  MV_ID=+$(this).data('id'); $('#mvTitle').text('#'+MV_ID); $('#mvNo,#mvNote').val(''); $('#mvDate').val(new Date().toISOString().slice(0,10)); openMask('mkManVch');
});
$('#btnMvOk').on('click',function(){
  var no=$.trim($('#mvNo').val()), d=$('#mvDate').val();
  if(!no){ toast('請填 ERP 傳票號碼', true); return; } if(!d){ toast('請選傳票日期', true); return; }
  var $b=$(this).prop('disabled',true);
  $.post(API+'?action=inv_manual_voucher',{csrf:CSRF,invoice_id:MV_ID,voucher_no:no,voucher_date:d,note:$('#mvNote').val()},function(r){
    $b.prop('disabled',false);
    if(!r.ok){ toast(esc(r.error||'開傳票失敗'), true); return; }
    toast('<b>'+esc(r.message)+'</b>'); closeMask('mkManVch'); invRows=[]; $('.tab-btn[data-tab=inv]').click();
  },'json').fail(function(x){ $b.prop('disabled',false); var m='開傳票失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m), true); });
});
/* 自己勾明細分組：同一客戶可分成多張發票（勾一組開一張，剩下的留在待開立再開下一張） */
var ITG=null, FRESH=[];
function updItSel(){
  if(!ITG) return;
  var n=0, amt=0; ITG.g.items.forEach(function(it,i){ if(ITG.sel[i]){ n++; amt+=Number(it.amount)||0; } });
  $('#itSelInfo').text(n?('已選 '+n+' 筆，未稅 '+nf(amt)):''); $('#btnItGroup').prop('disabled',!n);
}
$(document).on('change','.it-ck',function(){ var i=$(this).data('i'); if(this.checked) ITG.sel[i]=1; else delete ITG.sel[i]; $(this).closest('tr').toggleClass('pick',this.checked); updItSel(); });
$(document).on('change','#itCkAll',function(){ var on=this.checked; ITG.sel={}; $('.it-ck').each(function(){ $(this).prop('checked',on).closest('tr').toggleClass('pick',on); if(on) ITG.sel[$(this).data('i')]=1; }); updItSel(); });
$('#btnItGroup').on('click',function(){
  if(!ITG) return;
  var src=[]; ITG.g.items.forEach(function(it,i){ if(ITG.sel[i]) src.push({src_type:it.src_type,src_id:it.src_id}); });
  if(!src.length) return;
  var bm=ITG.g.billing_month||$('#candBm').val();
  if(!confirm('確定把勾選的 '+src.length+' 筆明細開成一張發票草稿？\n（沒勾的明細會留在待開立，可再分組開下一張）')) return;
  var $b=$(this).prop('disabled',true);
  $.post(API+'?action=inv_create',{csrf:CSRF,sel:JSON.stringify([{customer:ITG.g.customer,billing_month:bm,src:src}]),split_by_src:0,disc_mode:$('#discMode').val()||'net'},function(r){
    $b.prop('disabled',false);
    if(!r.ok){ toast(esc(r.error||'產生失敗'), true); return; }
    toast('<b>'+esc(r.message)+'</b>'); if(r.errors && r.errors.length) toast(r.errors.map(esc).join('<br>'), true);
    closeMask('mkItems'); candSel={}; loadCand(); invRows=[];
    var ids=(r.invoices||[]).map(function(x){ return x.invoice_id; });
    if(ids.length){ FRESH=ids.slice(); $('.tab-btn[data-tab=inv]').click(); openEinv(ids); } else $('.tab-btn[data-tab=inv]').click();
  },'json').fail(function(x){ $b.prop('disabled',false); var m='產生失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m), true); });
});
/* 剛產生草稿後在預覽視窗按 ✕／取消＝不要這張草稿：詢問後把剛建立的草稿作廢（明細釋放回待開立） */
$(document).on('click','[data-close="mkEinv"]',function(){
  if(!FRESH.length) return;
  var ids=FRESH.slice(); FRESH=[];
  if(!confirm('這 '+ids.length+' 張發票草稿剛建立、尚未下載或確認。\n要一併取消（直接刪除草稿，不留紀錄，明細回到待開立）嗎？\n按「取消」＝保留草稿')) return;
  var left=ids.length;
  ids.forEach(function(id){
    $.post(API+'?action=inv_draft_delete',{csrf:CSRF,invoice_id:id},function(){
      if(--left===0){ toast('已取消剛建立的 '+ids.length+' 張草稿'); invRows=[]; loadCand(); }
    },'json').fail(function(){ if(--left===0){ invRows=[]; loadCand(); } });
  });
});
$('#btnCdCreate').on('click',function(){
  var sel=Object.keys(candSel);
  if(!sel.length) return;
  var split=$('#candSplit').is(':checked');
  var payload=[], merged={};
  sel.forEach(function(k){
    var g=null; cand.forEach(function(x){ if((x.key||x.customer)===k) g=x; });
    var bmv=g?g.billing_month:$('#candBm').val(), cu=g?g.customer:k;
    if(g && g.batch_cnt){      // 分次鎖帳：同客戶同月勾選的多次合併成一張，只帶勾選那幾次的憑證
      var mk=cu+'|'+bmv;
      if(!merged[mk]){ merged[mk]={customer:cu, billing_month:bmv, src:[]}; payload.push(merged[mk]); }
      (g.items||[]).forEach(function(it){ merged[mk].src.push({src_type:it.src_type, src_id:it.src_id}); });
    } else payload.push({customer:cu, billing_month:bmv});
  });
  if(!confirm('確定為 '+payload.length+' 組客戶產生發票草稿？\n'
    +(split?'（每張出貨單各開一張發票）':'（一客戶一張，同期退貨已扣除）'))) return;
  var $b=$(this).prop('disabled',true).html('<i class="fa fa-spinner fa-spin"></i> 產生中…');
  $.post(API+'?action=inv_create',
    {csrf:CSRF, sel:JSON.stringify(payload), split_by_src:split?1:0, disc_mode:$('#discMode').val()||'net'},
    function(r){
      $b.prop('disabled',false).html('<i class="fa fa-file-text-o"></i> 產生發票草稿');
      if(!r.ok){ toast(esc(r.error||'產生失敗'), true); return; }
      toast('<b>'+esc(r.message)+'</b>');
      if(r.errors && r.errors.length) toast(r.errors.map(esc).join('<br>'), true);
      candSel={}; loadCand();
      invRows=[];
      var newIds=(r.invoices||[]).map(function(x){ return x.invoice_id; });
      if(newIds.length){ FRESH=newIds.slice(); $('.tab-btn[data-tab=inv]').click(); openEinv(newIds); } else $('.tab-btn[data-tab=inv]').click();
    },'json').fail(function(x){
      $b.prop('disabled',false).html('<i class="fa fa-file-text-o"></i> 產生發票草稿');
      var m='產生失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){}
      toast(esc(m), true);
    });
});
$(document).on('click','.iv-dmode',function(){
  var id=$(this).data('id'), to=($(this).data('mode')==='incl')?'net':'incl';
  if(!confirm('把這張草稿的折扣計算方式改為「'+(to==='incl'?'含稅維持原金額（折扣後加稅＝原金額）':'未稅扣％（原方式）')+'」並重算金額？')) return;
  $.post(API+'?action=inv_disc_mode',{csrf:CSRF,invoice_id:id,disc_mode:to},function(r){
    if(!r.ok){ toast(esc(r.error||'更新失敗'), true); return; }
    toast('<b>'+esc(r.message)+'</b>'); loadInv();
  },'json').fail(function(x){ var m='更新失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m), true); });
});
$(document).on('click','.iv-ddel',function(){
  var id=$(this).data('id');
  if(!confirm('刪除這張草稿？明細會回到待開立，不留紀錄。')) return;
  $.post(API+'?action=inv_draft_delete',{csrf:CSRF,invoice_id:id},function(r){
    if(!r.ok){ toast(esc(r.error||'刪除失敗'), true); return; }
    toast('<b>'+esc(r.message)+'</b>'); loadInv();
  },'json').fail(function(x){ var m='刪除失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m), true); });
});
/* 電子發票匯入檔預覽／下載 */
var einvIds=[], CAN_CFG=false, einvPreSplit=false;
$(document).on('change','#einvPreSplit',function(){ einvPreSplit=$(this).is(':checked'); einvLoad(); });
setTimeout(function(){ if(/[?&]open=einv/.test(location.search)) $('#btnEinvCfg').click(); },1200);   // 由「會計設定」頁連過來
/* 預收發票明細可人工修改：品名（預設料號）、數量（預設 1）、商品備註（預設 首次交易 客戶訂單編號 訂金 ?%）；
   單價＝未稅金額 ÷ 數量，改數量立即由後端重算；每次修改即存檔並重新預覽 */
function renderEinvPre(items){
  if(!items.length){ $('#einvPre').html(''); return; }
  var h='<div style="border:1px solid #E8C9A0;background:#FFF8EC;border-radius:6px;padding:8px 10px;margin-bottom:8px;"><b>預收發票明細（可修改）</b>　<label style="font-weight:normal;cursor:pointer;"><input type="checkbox" id="einvPreSplit" data-eg-skip'+(einvPreSplit?' checked':'')+'> 一個料號列一筆（品名有多個料號時拆開，金額均分）</label>　<span style="font-size:12px;color:#8a6d45;">品名預設為料號；數量預設 1，單價＝金額 ÷ 數量自動計算；商品備註最多 40 字，「?%」請填入實際訂金比例</span>'
    +'<table class="a-t" style="margin-top:6px;width:100%;"><thead><tr><th>品名</th><th style="width:80px;">數量</th><th style="width:130px;">單價(未稅)</th><th style="width:130px;">小計(未稅)</th><th>商品備註</th></tr></thead><tbody>';
  items.forEach(function(it){
    var ed=(it.inv_status==='draft'||it.inv_status==='exported')&&CAN_EDIT, dis=ed?'':' disabled';
    h+='<tr data-item="'+it.item_id+'"><td><input type="text" class="pre-f" data-k="spec" maxlength="120" value="'+esc(it.spec||'')+'"'+dis+' data-eg-skip style="width:100%;box-sizing:border-box;"></td>'
      +'<td><input type="text" class="pre-f" data-k="qty" value="'+esc(String(it.qty))+'"'+dis+' data-eg-skip style="width:100%;box-sizing:border-box;text-align:right;"></td>'
      +'<td class="r pre-price">'+esc(String(Number(it.unit_price)))+'</td><td class="r">'+esc(String(Number(it.amount)))+'</td>'
      +'<td><input type="text" class="pre-f" data-k="note" maxlength="40" value="'+esc(it.note||'')+'"'+dis+' data-eg-skip style="width:100%;box-sizing:border-box;"></td></tr>';
  });
  $('#einvPre').html(h+'</tbody></table><div class="pre-err" style="color:#DD5138;font-size:12.5px;"></div></div>');
}
var preTimer=null;
$(document).on('input change','.pre-f',function(){
  var el=this; clearTimeout(preTimer); preTimer=setTimeout(function(){ preSave(el); }, 600);
});
function preSave(el){
  var $tr=$(el).closest('tr'), data={csrf:CSRF,item_id:$tr.data('item')}, $e=$('#einvPre .pre-err').text('');
  data.spec=$tr.find('[data-k=spec]').val(); data.note=$tr.find('[data-k=note]').val(); data.qty=$.trim($tr.find('[data-k=qty]').val());
  if(!$.trim(data.spec)){ $e.text('品名不可空白'); return; }
  if(!/^\d+$/.test(data.qty)||+data.qty<1){ $e.text('數量須為 1 以上的整數'); return; }
  if(data.note.length>40){ $e.text('商品備註最多 40 字'); return; }
  $.post(API+'?action=inv_pre_edit',data,function(r){
    if(!r.ok){ $e.text(r.error||'儲存失敗'); return; }
    $tr.find('.pre-price').text(String(Number(r.item.unit_price)));
    einvLoad(true);   // 只更新下方預覽（不重畫上方輸入框，避免打字中途游標被洗掉）
  },'json').fail(function(x){ var m='儲存失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} $e.text(m); });
}
function einvLoad(keepPre){
  var d=$('#einvDate').val(), tm=$.trim($('#einvTime').val());
  if(!/^([01]\d|2[0-3]):[0-5]\d$/.test(tm)){ $('#btnEinvDl').prop('disabled',true); toast('發票時間格式須為 HH:MM（例 18:30）', true); return; }
  $('#tblEinv').html('<tr><td style="padding:18px;color:#8a6d45;">載入中…</td></tr>');
  $.post(API+'?action=inv_einv_preview',{ids:einvIds.join(','),inv_date:d,inv_time:tm,pre_split:einvPreSplit?1:0},function(r){
    if(!r.ok){ $('#tblEinv').html(''); toast(esc(r.error||'預覽失敗'), true); $('#btnEinvDl').prop('disabled',true); return; }
    $('#btnEinvDl').prop('disabled',false);
    var h='<thead><tr>'+r.header.map(function(t){ return '<th>'+esc(t)+'</th>'; }).join('')+'</tr></thead><tbody>';
    r.rows.forEach(function(row){
      h+='<tr>'+row.map(function(v,i){
        return '<td class="'+((i===14||i===16||i===17)?'r':'l')+'">'+esc(v==null?'':v)+'</td>'; }).join('')+'</tr>';
    });
    $('#tblEinv').html(h+'</tbody>');
    if(!keepPre) renderEinvPre(r.pre_items||[]);
    var noMail=r.invoices.filter(function(x){ return x.no_email; });
    $('#einvWarn').html(noMail.length
      ? '<div class="warn">買方電子信箱固定帶入客戶主檔標記為「本公司」的電子發票信箱，目前尚未設定（買方電子信箱會是空白）。請到客戶主檔編輯「本公司」那一筆，在「發票收件」填入電子發票信箱。</div>' : '');
    if(noMail.length) toast('「本公司」尚未設定電子發票信箱，買方電子信箱會是空白，請先到客戶主檔補上', true);
    var notes=[];
    r.invoices.forEach(function(x){
      if(x.mode==='merge_part') notes.push(esc(x.customer)+'：同料號合併，'+x.raw_rows+' 筆 → '+x.rows+' 筆');
      else if(x.mode==='same_qty') notes.push(esc(x.customer)+'：同出貨單同料號同數量金額加總，'+x.raw_rows+' 筆 → '+x.rows+' 筆');
      if(x.invoices_out>1) notes.push(esc(x.customer)+'：共 '+x.rows+' 筆，已切成 '+x.invoices_out+' 張發票');
    });
    var over=r.invoices.filter(function(x){ return x.over_pages; });
    $('#einvWarn').append((notes.length?'<div class="warn" style="background:#FFF3D1;color:#5b3a1e;">'+notes.join('<br>')+'</div>':'')
      +(over.length?'<div class="warn">'+over.map(function(x){return esc(x.customer);}).join('、')+' 壓縮後仍超過頁數上限，請檢查。</div>':''));
    var tot=r.invoices.reduce(function(a,x){return a+x.total;},0);
    $('#einvSum').text(r.invoices.length+' 張發票、'+r.rows.length+' 列明細、含稅合計 '+nf(tot));
  },'json').fail(function(x){
    var m='預覽失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){}
    toast(esc(m), true);
  });
}
function openEinv(ids){
  einvIds=ids; einvPreSplit=false;
  $.getJSON(API,{action:'inv_einv_range'},function(r){
    if(!r.ok){ toast(esc(r.error||'無法取得日期範圍'), true); return; }
    // 發票日期＝列表上設定的「開立日期」（多張不同日期時取第一張；超出可開立範圍就取最接近的並提示）
    var pick='', ds=[];
    einvIds.forEach(function(id){ invRows.forEach(function(v){ if(+v.invoice_id===+id && v.invoice_date) ds.push(v.invoice_date); }); });
    if(ds.length) pick=ds[0];
    var useD=pick||r.today;
    if(useD<r.min){ useD=r.min; toast('列表的開立日期 '+esc(pick)+' 早於可開立範圍，已改為 '+r.min, true); }
    else if(useD>r.max){ useD=r.max; toast('列表的開立日期 '+esc(pick)+' 晚於可開立範圍，已改為 '+r.max, true); }
    else if(ds.some(function(x){ return x!==ds[0]; })) toast('選取的發票開立日期不一致，預覽先用第一張的 '+esc(ds[0])+'，請確認', true);
    $('#einvDate').attr({min:r.min,max:r.max}).val(useD);
    $('#einvTime').val((r.settings&&r.settings.time)||'18:30');
    CAN_CFG=r.can_admin; $('#einvRange').text('可選 '+r.min+' ~ '+r.max+(r.backfill?'（今日補帳模式：往前不限，往後到本月月底）':'（往前最多 '+r.back_days+' 天，往後到本月月底）'));
    openMask('mkEinv'); einvLoad();
  });
}
$('#btnEinvCfg').on('click',function(){
  $.getJSON(API,{action:'inv_einv_range'},function(r){
    if(!r.ok){ toast(esc(r.error||'讀取失敗'), true); return; }
    $('#cfgMaxRows').val(r.settings.max_rows); $('#cfgBackDays').val(r.settings.back_days); $('#cfgTime').val(r.settings.time||'18:30'); $('#cfgBackfill').prop('checked',!!r.settings.backfill);
    openMask('mkEinvCfg');
  });
});
$('#btnEinvCfgSave').on('click',function(){
  var mr=$('#cfgMaxRows').val(), bd=$('#cfgBackDays').val(), tm=$.trim($('#cfgTime').val());
  if(!/^([01]\d|2[0-3]):[0-5]\d$/.test(tm)){ toast('發票時間格式須為 HH:MM（例 18:30）', true); return; }
  if(!/^\d+$/.test(mr)||+mr<1||+mr>500){ toast('每張發票筆數上限須為 1~500 的整數', true); return; }
  if(!/^\d+$/.test(bd)||+bd>60){ toast('可往前開立天數須為 0~60 的整數', true); return; }
  $.post(API+'?action=inv_einv_settings_save',{csrf:CSRF,max_rows:mr,back_days:bd,time:tm,backfill:$('#cfgBackfill').is(':checked')?1:0},function(r){
    if(!r.ok){ toast(esc(r.error||'儲存失敗'), true); return; }
    closeMask('mkEinvCfg'); toast('已儲存電子發票設定');
  },'json').fail(function(x){ var m='儲存失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m), true); });
});
$('#einvTime').on('change blur',function(){ einvLoad(); });
var einvDateTimer=null;
function einvDateCheck(quiet){
  var $d=$('#einvDate'), v=$d.val(), mn=$d.attr('min'), mx=$d.attr('max');
  if(!v || v<mn || v>mx){ $('#btnEinvDl').prop('disabled',true); if(!quiet) toast('開立日期須在 '+mn+' ~ '+mx+' 之間', true); return false; }
  return true;
}
// 手動輸入中不檢查：停手 1 秒後才檢查並重新預覽
$('#einvDate').on('input change',function(){
  clearTimeout(einvDateTimer);
  einvDateTimer=setTimeout(function(){ if(einvDateCheck(false)) einvLoad(); }, 1000);
});
$('#btnEinvDl').on('click',function(){
  if(!einvIds.length || !$('#mkEinv').hasClass('show')) return;     // 預覽視窗沒開（例如在別的欄位按 Enter 誤觸）時不處理
  clearTimeout(einvDateTimer);
  if(!einvDateCheck(false)) return;                 // 按下載時再檢查一次日期
  var d=$('#einvDate').val(), tm=$.trim($('#einvTime').val());
  if(!/^([01]\d|2[0-3]):[0-5]\d$/.test(tm)){ toast('發票時間格式須為 HH:MM（例 18:30）', true); return; }
  // 先把預覽的開立日期記回這些發票（列表的開立日期就是這個），成功後才下載與標記已轉出
  $.post(API+'?action=inv_set_date',{csrf:CSRF,ids:einvIds.join(','),inv_date:d},function(r0){
    if(!r0.ok){ toast(esc(r0.error||'開立日期儲存失敗'), true); return; }
    window.location=API+'?action=inv_einv_xlsx&ids='+einvIds.join(',')+'&inv_date='+encodeURIComponent(d)+'&inv_time='+encodeURIComponent(tm)+'&pre_split='+(einvPreSplit?1:0);
    setTimeout(function(){
      $.post(API+'?action=inv_export_mark',{csrf:CSRF, ids:JSON.stringify(einvIds)},function(r){
        FRESH=[]; closeMask('mkEinv');
        toast(r.ok?'已下載並標記為「已轉出」，開立日期 '+esc(d)+' 已帶入列表，開立後請回填發票號碼':esc(r.error||'標記失敗'), !r.ok);
        invRows=[]; $('.tab-btn[data-tab=inv]').click();
      },'json');
    },1200);
  },'json').fail(function(x){ var m='開立日期儲存失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m), true); });
});
// 按「確定(不下載)」：不下載、不標記已轉出，只把預覽的開立日期寫回這些發票（之後可直接填發票號碼）；取消／關閉＝不寫入
$('#btnEinvOk').on('click',function(){
  if(!einvIds.length || !$('#mkEinv').hasClass('show')) return;
  if(!einvDateCheck(false)) return;
  var d=$('#einvDate').val(), ids=einvIds.slice();
  $.post(API+'?action=inv_set_date',{csrf:CSRF,ids:ids.join(','),inv_date:d},function(r){
    if(!r.ok){ toast(esc(r.error||'開立日期儲存失敗'), true); return; }
    FRESH=[]; closeMask('mkEinv'); toast('已記錄開立日期 '+esc(d)+'（未下載），可直接填發票號碼');
    invRows=[]; $('.tab-btn[data-tab=inv]').click();
  },'json');
});
/* 發票管理頁的「轉出」也可走同一個預覽（選取後按鈕） */

$('#btnCandLoad').on('click', loadCand);
$('#candBm').on('change', loadCand);

/* ══════════════ 分頁2：發票管理 ══════════════ */
function invFilters(){
  return {bm_from:$('#invBmFrom').val(), bm_to:$('#invBmTo').val(),
          status:$('#invStatus').val(), doc_type:$('#invDocType').val(),
          kw:$('#invKw').val(), only_open:$('#invOnlyOpen').is(':checked')?1:0,
          amt_type:$('#invAmtType').val(), amt_min:$('#invAmtMin').val(), amt_max:$('#invAmtMax').val(),
          page:ivPage, per_page:ivPerPage};
}
function loadInv(){
  $('#ivBody').html('<tr><td colspan="16" style="padding:22px;color:#8a6d45;">查詢中…</td></tr>');
  invSel={};
  $.post(API+'?action=inv_list', invFilters(), function(r){
    if(!r.ok){ toast(esc(r.error||'查詢失敗'), true); return; }
    invRows=r.rows||[]; ivTotal=r.total||0;
    var s=r.summary||{};
    $('#ivCount').text(nf(s.count)); $('#ivDraft').text(nf(s.draft));
    $('#ivExported').text(nf(s.exported)); $('#ivIssued').text(nf(s.issued));
    $('#ivTotal').text(nf(s.total_amt)); $('#ivOpen').text(nf(s.open_amt));
    var a=s.age||{}, tot=(a['0-30']||0)+(a['31-60']||0)+(a['61-90']||0)+(a['90+']||0);
    $('#ivAge').html('<div class="info" style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;">'
      +'<span>'+(tot>0
        ? '未收帳齡：0–30天 <b>'+nf(a['0-30'])+'</b>　31–60天 <b>'+nf(a['31-60'])+'</b>　'
          +'61–90天 <b style="color:#d98a33;">'+nf(a['61-90'])+'</b>　'
          +'90天以上 <b style="color:#DD5138;">'+nf(a['90+'])+'</b>'
        : '')+'</span>'
      +'<a href="voucher.php" target="_blank" rel="noopener" title="新視窗開啟傳票管理" style="text-decoration:none;"><button type="button"><i class="fa fa-book"></i> 傳票管理</button></a></div>');
    renderInv(); renderIvPager();
    if(window.afterInv){ var f=window.afterInv; window.afterInv=null; f(); }
  },'json').fail(function(){ toast('查詢失敗', true); });
}

var FILL_OK_ID=0;   // 剛回填發票號碼的發票 ID（該列以淺綠底色標示）
function renderInv(){
  if(!invRows.length){
    $('#ivBody').html('<tr><td colspan="16" style="padding:22px;color:#8a6d45;">'
      +'此條件下沒有發票。請先到「1. 待開立」產生發票草稿。</td></tr>');
    updateIvSel(); return;
  }
  var h='';
  invRows.forEach(function(v,i){
    var id=v.invoice_id, isAllow=(v.doc_type==='ALLOWANCE'), isVoid=(v.status==='void');
    var canEditNo = CAN_EDIT && (v.status==='draft' || v.status==='exported');
    h+='<tr data-i="'+i+'" data-id="'+id+'" class="'+(invSel[id]?'on ':'')+(isVoid?'voided ':'')+(+id===FILL_OK_ID?'fill-ok':'')+'">'
      +'<td><input type="checkbox" class="iv-ck"'+(invSel[id]?' checked':'')+(isVoid?' disabled':'')+'></td>'
      +'<td>'+(isAllow?'<span class="pill dt-ALLOWANCE">折讓單</span>':'發票')+'</td>'
      +'<td><span class="pill st-'+v.status+'">'+esc(STATUS_LABEL[v.status]||v.status)+'</span></td>'
      +'<td style="white-space:nowrap;">'+(canEditNo
          ? '<input type="text" class="no-in" data-id="'+id+'" maxlength="10" value="'+esc(v.invoice_no||'')+'" data-eg-hint="英文2碼＋數字8碼，例 AB12345678" autocomplete="off">'
          : (Number(v.attach_cnt)>0 ? '<a href="#" class="att-open" data-id="'+id+'" title="開啟附件"><b>'+esc(v.invoice_no||'—')+'</b></a>' : '<b>'+esc(v.invoice_no||'—')+'</b>'))
        +' <span style="display:inline-block;width:30px;text-align:left;vertical-align:middle;">'+(Number(v.attach_cnt)>0 ? '<a href="#" class="att-open" data-id="'+id+'" title="有 '+v.attach_cnt+' 個附件，點選開啟" style="color:#B9793C;"><i class="fa fa-paperclip"></i>'+(v.attach_cnt>1?'<sup>'+v.attach_cnt+'</sup>':'')+'</a>' : '')+'</span></td>'
      +'<td>'+(v.invoice_date?esc(String(v.invoice_date).replace(/-/g,'.')):'—')+'</td>'
      +'<td class="l" style="max-width:84px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" title="'+esc(v.customer_full||v.customer_name)+'">'+esc(v.customer_name)+'</td>'
      +'<td>'+esc(v.tax_id||'—')+'</td>'
      +'<td>'+esc(v.billing_month)+'</td>'
      +'<td class="r">'+(isAllow?'-':'')+nf(v.sales_amount)
        +(Number(v.discount_amt)>0?' <span style="color:#DD5138;white-space:nowrap;">(已折 '+esc(String(Number(v.discount_pct)))+'% '+nf(v.discount_amt)+')</span>':'')+'</td>'
      +'<td class="r">'+(isAllow?'-':'')+nf(v.tax_amount)+'</td>'
      +'<td class="r"><b>'+(isAllow?'-':'')+nf(v.total_amount)+'</b></td>'
      +'<td class="r">'+(v.paid_amt>0?nf(v.paid_amt):'')+'</td>'
      +'<td class="r">'+(v.open_amt>0.005 && !isVoid?'<b style="color:#DD5138;">'+nf(v.open_amt)+'</b>':'')+'</td>'
      +'<td>'+(v.age_bucket?'<span class="pill age-'+v.age_bucket+'">'+v.age_days+'天</span>':'')+'</td>'
      +'<td><button class="btn-mini iv-detail" data-id="'+id+'">'+nf(v.item_cnt)+' 筆</button></td>'
      +'<td>'+(Number(v.vch_id)>0
          ? '<button class="btn-mini iv-vch-open" data-vch="'+Number(v.vch_id)+'" style="background:#DDEBCB;border-color:#B7CF98;color:#4F6B2E;" title="已開傳票，點選另開視窗查看傳票明細"><i class="fa fa-check-square-o"></i></button> '
          : (CAN_EDIT && v.status==='issued' && !isAllow
          ? '<button class="btn-mini iv-vch" data-bm="'+esc(v.billing_month)+'" data-c="'+esc(v.customer_name)+'" title="到傳票管理，帶入這家客戶與帳款月份">開傳票</button> ' : ''))
        +(CAN_EDIT && !isVoid && Number(v.man_cnt)>0 && !(Number(v.vch_id)>0)
          ? '<button class="btn-mini iv-manvch" data-id="'+id+'" style="background:#F6D0C4;border-color:#DD5138;color:#8a2b17;" title="無單據發票：還沒有傳票，請補開">補傳票</button> ' : '')
        +(CAN_EDIT && v.status==='issued' && !isAllow
          ? '<button class="btn-mini iv-chno" data-id="'+id+'" data-no="'+esc(v.invoice_no||'')+'" title="發票號碼或開立日期填錯時直接更正（已開傳票也可改，傳票以發票ID連動，會自動帶新號碼）">改號碼/日期</button> ' : '')
        +(CAN_EDIT && v.status==='draft' && !isAllow && Number(v.discount_pct)>0
          ? '<button class="btn-mini iv-dmode" data-id="'+id+'" data-mode="'+(v.discount_mode==='incl'?'incl':'net')+'" title="切換折扣計算方式">折扣：'+(v.discount_mode==='incl'?'含稅維持原額':'未稅扣%')+'</button> ' : '')
        +(CAN_EDIT && v.status==='draft' && !String(v.invoice_no||'').trim()
          ? '<button class="btn-mini iv-ddel" data-id="'+id+'" style="color:#DD5138;" title="直接刪除草稿，明細回到待開立">刪除草稿</button> ' : '')
        +(CAN_EDIT && !isVoid
          ? '<button class="btn-mini iv-void" data-id="'+id+'">作廢</button>' : '')+'</td>'
      +'</tr>';
  });
  $('#ivBody').html(h);
  updateIvSel();
  if(FILL_OK_ID){ var el=$('#ivBody tr.fill-ok')[0]; if(el&&el.scrollIntoView) el.scrollIntoView({block:'nearest'}); }
}

function renderIvPager(){
  var pages=Math.max(1,Math.ceil(ivTotal/ivPerPage));
  if(ivPage>pages) ivPage=pages;
  var from=ivTotal?(ivPage-1)*ivPerPage+1:0, to=Math.min(ivPage*ivPerPage,ivTotal);
  $('#ivPgInfo').text('顯示 '+from+'–'+to+'，共 '+nf(ivTotal)+' 張');
  if(pages<=1 && ivTotal<=10){ $('#ivPgBtns').html(''); return; }
  var h='<button data-p="1" '+(ivPage===1?'disabled':'')+'>«</button>'
      +'<button data-p="'+(ivPage-1)+'" '+(ivPage===1?'disabled':'')+'>‹</button>';
  var st=Math.max(1,ivPage-2), en=Math.min(pages,st+4); st=Math.max(1,en-4);
  for(var p=st;p<=en;p++) h+='<button data-p="'+p+'" class="'+(p===ivPage?'on':'')+'">'+p+'</button>';
  h+='<button data-p="'+(ivPage+1)+'" '+(ivPage===pages?'disabled':'')+'>›</button>'
   +'<button data-p="'+pages+'" '+(ivPage===pages?'disabled':'')+'>»</button>';
  $('#ivPgBtns').html(h);
}
$(document).on('click','#ivPgBtns button',function(){
  var p=parseInt($(this).data('p'),10); if(p>=1){ ivPage=p; loadInv(); }
});
$('#ivPerPage').on('change',function(){ ivPerPage=parseInt(this.value,10)||10; ivPage=1; loadInv(); });
$('#btnInvLoad').on('click',function(){ ivPage=1; loadInv(); });
$('#invKw').on('keydown',function(e){ if(e.key==='Enter'){ e.preventDefault(); ivPage=1; loadInv(); } });
var ivKwTimer=null, ivKwLast=$('#invKw').val();
$('#invKw').on('input',function(){
  clearTimeout(ivKwTimer);
  ivKwTimer=setTimeout(function(){ var v=$('#invKw').val(); if(v===ivKwLast) return; ivKwLast=v; ivPage=1; loadInv(); },300);
});
$('#invStatus,#invDocType,#invOnlyOpen,#invBmFrom,#invBmTo,#invAmtType,#invAmtMin,#invAmtMax').on('change',function(){ ivPage=1; loadInv(); });

$(document).on('change','.iv-ck',function(){
  var id=$(this).closest('tr').data('id');
  if(this.checked) invSel[id]=1; else delete invSel[id];
  $(this).closest('tr').toggleClass('on',this.checked);
  updateIvSel();
});
$('#ivChkAll').on('change',function(){
  var on=this.checked;
  $('#ivBody .iv-ck:not(:disabled)').prop('checked',on).each(function(){
    var id=$(this).closest('tr').data('id');
    if(on) invSel[id]=1; else delete invSel[id];
    $(this).closest('tr').toggleClass('on',on);
  });
  updateIvSel();
});
function updateIvSel(){
  var n=Object.keys(invSel).length;
  $('#ivSel').text(nf(n));
  $('#btnInvExport,#btnInvMark,#btnInvCsv,#btnRegroup').prop('disabled', n===0);
}

/* 拆併重開：載入選取發票的明細，逐筆指定組別 */
var RG_IDS=[], RG_ITEMS=[];
$('#btnRegroup').on('click',function(){
  RG_IDS=Object.keys(invSel).map(Number); RG_ITEMS=[];
  $('#rgBody').html('<div style="padding:12px;color:#8a6d45;">載入中…</div>'); $('#rgReason').val('');
  $('#rgKeep').prop('checked',RG_IDS.length===1); $('#rgKeepG').val(1); $('#rgKeepBox').toggle(RG_IDS.length===1); rgKeepTxt(); openMask('mkRegroup');
  var left=RG_IDS.length, bad='';
  RG_IDS.forEach(function(id){
    $.post(API+'?action=inv_items',{invoice_id:id},function(r){
      if(!r.ok){ bad=r.error||'載入失敗'; }
      else (r.items||[]).forEach(function(it){ if(it.src_type==='IS'||it.src_type==='IR') RG_ITEMS.push($.extend({inv:r.invoice.invoice_no||('#'+id),cust:r.invoice.customer_name,bm:r.invoice.billing_month},it)); });
    },'json').always(function(){ if(--left===0) rgRender(bad); });
  });
});
function rgRender(bad){
  if(bad){ $('#rgBody').html('<div style="color:#DD5138;padding:12px;">'+esc(bad)+'</div>'); return; }
  RG_ITEMS.sort(function(a,b){ return String(a.src_date).localeCompare(String(b.src_date))||a.item_id-b.item_id; });
  var h='<table class="a-t"><thead><tr><th>組別</th><th>歸屬</th><th>原發票</th><th>類型</th><th>來源單號</th><th>日期</th><th>料號</th><th>品名規格</th><th>數量</th><th>金額</th></tr></thead><tbody>';
  RG_ITEMS.forEach(function(it,i){
    h+='<tr><td><input type="number" min="1" step="1" class="rg-g" data-i="'+i+'" value="1" style="width:56px;"></td><td class="rg-own"></td><td>'+esc(it.inv)+'</td>'
      +'<td>'+(it.src_type==='IR'?'退貨':'出貨')+'</td><td>'+esc(it.src_no)+'</td><td>'+esc(it.src_date)+'</td><td class="l">'+esc(it.product_id)+'</td>'
      +'<td class="l">'+esc((it.spec||'').substr(0,24))+'</td><td class="r">'+nf(it.qty)+'</td><td class="r">'+nf(it.amount)+'</td></tr>';
  });
  $('#rgBody').html(h+'</tbody></table><div id="rgSum" style="text-align:right;margin-top:6px;"></div>'); rgSum();
}
function rgGroups(){ var m={}; $('.rg-g').each(function(){ var g=parseInt($(this).val(),10)||0, it=RG_ITEMS[$(this).data('i')]; (m[g]=m[g]||[]).push(it); }); return m; }
function rgKeepNo(){ return $('#rgKeep').is(':checked')&&RG_IDS.length===1 ? (parseInt($('#rgKeepG').val(),10)||1) : 0; }
function rgSum(){
  var m=rgGroups(), t=[], kg=rgKeepNo(), nm=RG_ITEMS.length?RG_ITEMS[0].inv:'';
  Object.keys(m).sort(function(a,b){return a-b;}).forEach(function(g){ var s=0; m[g].forEach(function(x){ s+=Number(x.amount); }); t.push('第 '+g+' 組 '+(kg&&Number(g)===kg?'【留原發票 '+esc(nm)+'】':'')+m[g].length+' 筆　未稅 '+nf(s)); });
  $('.rg-g').each(function(){ var g=parseInt($(this).val(),10)||0, c=$(this).closest('tr').find('.rg-own');
    if(!g) c.text(''); else if(kg) c.html(g===kg?'<b style="color:#DD5138;">留原發票</b>':'新發票'); else c.text('新發票'); });
  $('#rgSum').html(t.join('　｜　'));
}
function rgKeepTxt(){ rgSum(); $('#rgOkTxt').text($('#rgKeep').is(':checked')?'修改原發票並新開發票':'作廢原發票並重開'); }
$('#rgKeep').on('change',rgKeepTxt); $('#rgKeepG').on('input',rgSum);
$(document).on('input','.rg-g',rgSum);
$('#rgAll').on('click',function(){ $('.rg-g').val(1); rgSum(); });
$('#rgEach').on('click',function(){ $('.rg-g').each(function(i){ $(this).val(i+1); }); rgSum(); });
$('#btnRgOk').on('click',function(){
  var m=rgGroups(), groups=[];
  if(m[0]){ toast('每筆明細都要填大於 0 的組別', true); return; }
  var kg=rgKeepNo(), keptArr=null;
  if(kg&&!m[kg]){ toast('第 '+kg+' 組沒有任何明細，無法留原發票', true); return; }
  Object.keys(m).sort(function(a,b){return a-b;}).forEach(function(g){ var arr=m[g].map(function(x){ return Number(x.item_id); }); if(kg&&Number(g)===kg) keptArr=arr; else groups.push(arr); });
  if(keptArr) groups.unshift(keptArr);
  var reason=$.trim($('#rgReason').val()); if(!reason){ toast('請填寫拆併原因', true); $('#rgReason').focus(); return; }
  var keep=$('#rgKeep').is(':checked')&&RG_IDS.length===1;
  if(keep){
    if(groups.length<2){ toast('不作廢原發票時，至少要分成 2 組（第 1 組留在原發票）', true); return; }
    if(!confirm('原發票保留並修改為第 '+kg+' 組（'+groups[0].length+' 筆），其餘拆出 '+(groups.length-1)+' 張新發票草稿。確定？')) return;
  } else if(!confirm('原發票 '+RG_IDS.length+' 張將作廢，重開成 '+groups.length+' 張新發票草稿。確定？\n（已開立並上傳電子發票平台的，需另行辦理作廢／折讓）')) return;
  $.post(API+'?action=inv_regroup',{csrf:CSRF,ids:JSON.stringify(RG_IDS),groups:JSON.stringify(groups),reason:reason,keep:keep?1:0},function(r){
    if(!r.ok){ toast(esc(r.error||'拆併失敗'), true); return; }
    toast(esc(r.message)); closeMask('mkRegroup'); invSel={}; loadInv(); cand=[]; loadCand();
  },'json').fail(function(x){ var m='拆併失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m), true); });
});

/* 憑證明細 */
$(document).on('click','.iv-detail',function(){
  var id=$(this).data('id');
  $('#itBody').html('<div style="padding:16px;color:#8a6d45;">載入中…</div>');
  openMask('mkItems');
  $.post(API+'?action=inv_items',{invoice_id:id},function(r){
    if(!r.ok){ $('#itBody').html('<div style="padding:16px;color:#DD5138;">'+esc(r.error)+'</div>'); return; }
    var v=r.invoice;
    $('#itTitle').text((v.doc_type==='ALLOWANCE'?'折讓單':'發票')+'　'
      +(v.invoice_no||'#'+v.invoice_id)+'　'+v.customer_name);
    var h='<div class="info">客戶 <b>'+esc(v.customer_name)+'</b>　統編 '+esc(v.tax_id||'—')
      +'　發票開立日期 '+(v.invoice_date?esc(String(v.invoice_date).replace(/-/g,'.')):'—')
      +'　帳款月份 '+esc(v.billing_month)+'　狀態 '+esc(STATUS_LABEL[v.status]||v.status)
      +(v.void_reason?'　作廢原因：'+esc(v.void_reason):'')+'</div>'
      +'<table class="a-t"><thead><tr><th>#</th><th>類型</th><th>來源單號</th><th>日期</th>'
      +'<th>料號</th><th>品名規格</th><th>數量</th><th>單價</th><th>金額</th></tr></thead><tbody>';
    (r.items||[]).forEach(function(it,i){
      var ret=(it.src_type==='IR'||it.src_type==='DISC'||it.src_type==='PRP');
      h+='<tr'+(ret?' style="color:#DD5138;"':'')+'><td>'+(i+1)+'</td>'
        +'<td>'+(it.src_type==='DISC'?'折扣':(it.src_type==='PRE'?'預收':(it.src_type==='PRP'?'扣預收':(ret?'退貨':'出貨'))))+'</td><td>'+esc(it.src_no)+'</td><td>'+esc(it.src_date)+'</td>'
        +'<td class="l">'+esc(it.product_id)+'</td><td class="l">'+esc((it.spec||'').substr(0,24))+'</td>'
        +'<td class="r">'+nf(it.qty)+'</td><td class="r">'+np(it.unit_price)+'</td>'
        +'<td class="r">'+nf(it.amount)+'</td></tr>';
    });
    h+='</tbody></table><div style="text-align:right;margin-top:8px;font-size:14px;">'
      +'未稅 <b>'+nf(v.sales_amount)+'</b>　稅額 <b>'+nf(v.tax_amount)+'</b>　含稅 <b style="color:#DD5138;">'
      +nf(v.total_amount)+'</b></div>';
    $('#itBody').html(h);
  },'json').fail(function(){ $('#itBody').html('<div style="padding:16px;color:#DD5138;">載入失敗</div>'); });
});

/* 轉出 CSV / 標記已轉出 */
$('#btnInvExport').on('click',function(){
  var ids=Object.keys(invSel);
  if(!ids.length) return;
  openEinv(ids.map(Number));
});
$('#btnInvCsv').on('click',function(){
  var ids=Object.keys(invSel);
  if(!ids.length) return;
  window.location = API+'?action=inv_export_csv&ids='+ids.join(',')
    +($('#expByItem').is(':checked')?'&by_item=1':'');
});
$('#btnInvMark').on('click',function(){
  var ids=Object.keys(invSel).map(Number);
  if(!ids.length) return;
  if(!confirm('把 '+ids.length+' 張草稿標記為「已轉出」？\n（只有草稿狀態會被更新）')) return;
  var $b=$(this).prop('disabled',true);
  $.post(API+'?action=inv_export_mark',{csrf:CSRF, ids:JSON.stringify(ids)},function(r){
    $b.prop('disabled',false);
    if(!r.ok){ toast(esc(r.error||'標記失敗'), true); return; }
    toast(esc(r.message)); loadInv();
  },'json').fail(function(){ $b.prop('disabled',false); toast('標記失敗', true); });
});

/* 列表上的發票號碼欄位按 Enter＝自動回填（等同離開欄位，走下方 blur 的檢查與存檔）；
   同時擋掉共用規則把 Enter 當成觸發主要按鈕（會誤跳到下載） */
document.addEventListener('keydown',function(e){
  if(e.key!=='Enter') return;
  var t=e.target; if(t && t.classList && (t.classList.contains('no-in'))){ e.preventDefault(); e.stopPropagation(); t.blur(); }
},true);

/* ══ 發票附件 ══ */
var attNoOf=function(n){ var b=String(n).replace(/\.[^.]*$/,''); var m=b.match(/(?:^|[^A-Za-z0-9])([A-Za-z]{2})[-_ ]?(\d{8})(?!\d)/); return m?(m[1]+m[2]).toUpperCase():''; };
$('#btnAttUp').on('click',function(){ $('#attFiles').val(''); $('#attPreview,#attResult').empty(); $('#btnAttGo').prop('disabled',true); openMask('mkAtt'); });
$('#attFiles').on('change',function(){
  var fs=this.files, h='';
  $('#attResult').empty();
  if(fs.length){ h='<table class="a-t"><thead><tr><th>檔名</th><th style="width:140px;">發票號碼</th></tr></thead><tbody>';
    for(var i=0;i<fs.length;i++){ var no=attNoOf(fs[i].name);
      h+='<tr><td class="l">'+esc(fs[i].name)+'</td><td>'+(no?'<b>'+no+'</b>':'<span style="color:#DD5138;">檔名找不到號碼</span>')+'</td></tr>'; }
    h+='</tbody></table>'; }
  $('#attPreview').html(h); $('#btnAttGo').prop('disabled',!fs.length);
});
/* 一次選很多檔：PHP 單次請求最多收 20 個檔案（max_file_uploads），所以每 15 個一批依序送，結果合併顯示 */
$('#btnAttGo').on('click',function(){
  var fs=Array.prototype.slice.call($('#attFiles')[0].files); if(!fs.length) return;
  var BATCH=15, total=fs.length, okAll=0, failAll=[], $b=$(this).prop('disabled',true);
  function reset(){ $b.html('<i class="fa fa-upload"></i> 上傳'); }
  function sendNext(){
    if(!fs.length){
      reset();
      var h='<div style="color:#5C7A2E;"><b>已連結 '+okAll+' 個檔（共選 '+total+' 個）</b></div>';
      if(failAll.length){ h+='<div style="color:#DD5138;margin-top:6px;"><b>未寫入 '+failAll.length+' 個檔：</b></div><ul style="margin:2px 0 0 18px;">';
        failAll.forEach(function(f){ h+='<li>'+esc(f.name)+'：'+esc(f.reason)+'</li>'; }); h+='</ul>'; }
      $('#attResult').html(h); $('#attFiles').val(''); $('#attPreview').empty(); loadInv(); return;
    }
    var part=fs.splice(0,BATCH), fd=new FormData(); fd.append('csrf',CSRF); fd.append('action','inv_attach_upload');
    part.forEach(function(f){ fd.append('files[]',f); });
    $b.html('<i class="fa fa-spinner fa-spin"></i> 上傳中 '+(total-fs.length)+' / '+total);
    $.ajax({url:API,type:'POST',data:fd,processData:false,contentType:false,dataType:'json'}).done(function(r){
      if(!r.ok){ part.forEach(function(f){ failAll.push({name:f.name,reason:r.error||'上傳失敗'}); }); }
      else { okAll+=r.ok.length; (r.fail||[]).forEach(function(f){ failAll.push(f); }); }
      sendNext();
    }).fail(function(){ part.forEach(function(f){ failAll.push({name:f.name,reason:'上傳失敗（連線或檔案過大）'}); }); sendNext(); });
  }
  sendNext();
});
function openAtt(id, atts){
  var v=invRows.filter(function(x){ return x.invoice_id==id; })[0]||{};
  var h='<table class="a-t"><thead><tr><th>檔名</th><th style="width:90px;">大小</th><th style="width:110px;">上傳人</th><th style="width:130px;">上傳時間</th><th style="width:70px;"></th></tr></thead><tbody>';
  atts.forEach(function(a){
    h+='<tr><td class="l"><a href="'+API+'?action=inv_attach_download&att_id='+a.att_id+'" target="_blank" rel="noopener"><i class="fa fa-paperclip"></i> '+esc(a.orig_name)+'</a></td>'
      +'<td class="r">'+(a.file_size>1048576?(a.file_size/1048576).toFixed(1)+' MB':Math.max(1,Math.round(a.file_size/1024))+' KB')+'</td>'
      +'<td>'+esc(a.uploaded_by_name||'')+'</td><td>'+esc(String(a.uploaded_at||'').substr(0,16))+'</td>'
      +'<td>'+(CAN_EDIT?'<button class="btn-mini att-del" data-att="'+a.att_id+'" data-id="'+id+'">刪除</button>':'')+'</td></tr>';
  });
  $('#attListTitle').text('發票附件　'+(v.invoice_no||''));
  $('#attListBody').html(h+'</tbody></table>'); openMask('mkAttList');
}
$(document).on('click','.att-open',function(e){
  e.preventDefault(); var id=$(this).data('id');
  $.getJSON(API,{action:'inv_attach_list',invoice_id:id},function(r){
    if(!r.ok||!r.rows.length){ toast('沒有附件',true); loadInv(); return; }
    if(r.rows.length===1){ window.open(API+'?action=inv_attach_download&att_id='+r.rows[0].att_id,'_blank'); return; }
    openAtt(id,r.rows);
  });
});
$(document).on('click','.att-del',function(){
  var att=$(this).data('att'), id=$(this).data('id');
  if(!confirm('確定刪除這個附件？')) return;
  $.post(API,{action:'inv_attach_delete',csrf:CSRF,att_id:att},function(r){
    if(!r.ok){ toast(esc(r.error||'刪除失敗'),true); return; }
    loadInv(); $.getJSON(API,{action:'inv_attach_list',invoice_id:id},function(x){ if(x.rows&&x.rows.length) openAtt(id,x.rows); else closeMask('mkAttList'); });
  },'json');
});

/* 就地回填發票號碼：號碼與日期都填好且格式正確才送出 */
$(document).on('input','.no-in',function(){
  var v=this.value.toUpperCase(); this.value=v;
  var bad=(v!=='' && !validInvNo(v));
  $(this).toggleClass('bad', bad).attr('title', bad?'發票號碼須為英文 2 碼＋數字 8 碼（例 AB12345678），目前 '+v.length+' 碼':'');
});
$(document).on('blur','.no-in', function(){
  this.value=$.trim(this.value).toUpperCase();      // 輸入後自動修正：去空白、英文轉大寫
  if(!CAN_EDIT) return;
  var id=$(this).data('id');
  var $tr=$('#ivBody tr[data-id="'+id+'"]');
  var no=$.trim($tr.find('.no-in').val()||'').toUpperCase();
  if(no==='') return;
  if(!validInvNo(no)){ toast('發票號碼格式不正確：須為英文 2 碼＋數字 8 碼（例 AB12345678）', true); return; }   // 格式不對不送出
  var v0=null; invRows.forEach(function(x){ if(String(x.invoice_id)===String(id)) v0=x; });   // 依發票 id 找，不依列序（列表重載後列序會變、invRows 可能已清空）
  var send=function(dt){
    if(v0 && v0.invoice_no===no && v0.invoice_date===dt) return;
    $.post(API+'?action=inv_backfill',
      {csrf:CSRF, pairs:JSON.stringify([{invoice_id:id, invoice_no:no, invoice_date:dt}])},
      function(r){
        if(!r.ok){ toast(esc(r.error||'回填失敗'), true); return; }
        if(r.errors && r.errors.length){ toast(r.errors.map(esc).join('<br>'), true); return; }
        FILL_OK_ID=+id; toast(esc(r.message)); loadInv();
      },'json').fail(function(x){
        var m='回填失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){}
        toast(esc(m), true);
      });
  };
  var dt=(v0&&v0.invoice_date)||'';              // 開立日期不在列表手填：由「轉出電子發票」預覽的日期帶入
  if(dt!==''){ send(dt); return; }
  // 本機資料沒有日期：向伺服器重抓最新狀態再判斷（避免畫面快取過期而誤報沒日期）
  $.post(API+'?action=inv_list', $.extend({}, invFilters(), {per_page:200, page:1}), function(r){
    var f=null; (r.rows||[]).forEach(function(x){ if(String(x.invoice_id)===String(id)) f=x; });
    if(f){ v0=f; dt=f.invoice_date||''; }
    if(dt===''){                                   // 草稿還沒設過開立日期：預設帶入今天（可事後用「改號碼/日期」更正）
      var n=new Date(); dt=n.getFullYear()+'-'+('0'+(n.getMonth()+1)).slice(-2)+'-'+('0'+n.getDate()).slice(-2);
      toast('這張發票尚無開立日期，已自動帶入今天 '+dt+'，如需更正請按「改號碼/日期」');
    }
    send(dt);
  },'json').fail(function(){ toast('查詢發票日期失敗', true); });
});

$(document).on('click','.iv-chno',function(){
  var id=$(this).data('id'), old=String($(this).data('no')||''), od='';
  invRows.forEach(function(x){ if(String(x.invoice_id)===String(id)) od=x.invoice_date||''; });
  var no=prompt('更正發票號碼（英文2碼＋數字8碼）\n原號碼：'+old, old);
  if(no===null) return;
  no=$.trim(no).toUpperCase();
  if(!validInvNo(no)){ toast('發票號碼格式不正確：須為英文 2 碼＋數字 8 碼（例 AB12345678）', true); return; }
  var dt=prompt('開立日期（YYYY-MM-DD，不改請直接按確定）', od);
  if(dt===null) return;
  dt=$.trim(dt).replace(/[.\/]/g,'-');
  if(dt!=='' && !/^\d{4}-\d{2}-\d{2}$/.test(dt)){ toast('開立日期格式不正確，請輸入 YYYY-MM-DD', true); return; }
  if(no===old && (dt===''||dt===od)){ toast('號碼與日期都與原本相同', true); return; }
  if(!confirm('更正：\n號碼 '+old+' → '+no+'\n開立日期 '+(od||'—')+' → '+(dt||od||'—'))) return;
  $.post(API+'?action=inv_change_no',{csrf:CSRF, invoice_id:id, invoice_no:no, invoice_date:dt},function(r){
    if(!r.ok){ toast(esc(r.error||'更正失敗'), true); return; }
    FILL_OK_ID=+id; toast(esc(r.message)); loadInv();
  },'json').fail(function(x){
    var m='更正失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){}
    toast(esc(m), true);
  });
});
$(document).on('click','.iv-vch-open',function(){
  window.open('voucher.php?vch='+encodeURIComponent($(this).data('vch')),'_blank');
});
$(document).on('click','.iv-vch',function(){
  window.open('voucher.php?side=ar&bm='+encodeURIComponent($(this).data('bm'))+'&party='+encodeURIComponent($(this).data('c')),'_blank');
});
/* 作廢 */
$(document).on('click','.iv-void',function(){
  var id=$(this).data('id');
  var reason=prompt('作廢原因（會記錄下來，作廢後該發票的出貨憑證會回到待開立清單）：');
  if(reason===null) return;
  $.post(API+'?action=inv_void',{csrf:CSRF, invoice_id:id, reason:reason},function(r){
    if(!r.ok){ toast(esc(r.error||'作廢失敗'), true); return; }
    toast(esc(r.message)); loadInv(); cand=[]; loadCand();
  },'json').fail(function(x){
    var m='作廢失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){}
    toast(esc(m), true);
  });
});
$('#btnInvPrint').on('click',function(){ window.print(); });

/* ══ 匯入平台已開立清單 ══ */
if(CAN_EDIT){
  $('#btnBackfillCsv').on('click',function(){
    bfMatched=[]; $('#bfFile').val(''); $('#bfResult').empty(); $('#bfSummary').empty();
    $('#btnBfApply').prop('disabled',true); $('#bfSel').text('');
    openMask('mkBf');
  });
  $('#btnBfGo').on('click',function(){
    var f=$('#bfFile')[0].files[0];
    if(!f){ toast('請先選擇 CSV 檔', true); return; }
    var fd=new FormData(); fd.append('file',f); fd.append('csrf',CSRF);
    var $b=$(this).prop('disabled',true).text('比對中…');
    $.ajax({url:API+'?action=inv_backfill_csv', type:'POST', data:fd, processData:false,
      contentType:false, dataType:'json'})
    .done(function(r){
      $b.prop('disabled',false).html('<i class="fa fa-search"></i> 比對');
      if(!r.ok){ toast(esc(r.error||'比對失敗'), true); return; }
      bfMatched=r.matched||[];
      var s=r.summary||{};
      $('#bfSummary').html('CSV '+nf(s.csv_rows)+' 列：比對到 <b style="color:#8A5A2B;">'+nf(s.matched)
        +'</b> 張，未比對到 <b style="color:#DD5138;">'+nf(s.unmatched)+'</b> 列；系統待回填 '+nf(r.pending)+' 張');
      renderBf(r);
    })
    .fail(function(x){
      $b.prop('disabled',false).html('<i class="fa fa-search"></i> 比對');
      var m='比對失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){}
      toast(esc(m), true);
    });
  });

  function renderBf(r){
    var h='';
    if(bfMatched.length){
      h+='<table class="a-t"><thead><tr><th style="width:32px;"><input type="checkbox" id="bfAll" checked></th>'
        +'<th>CSV列</th><th>發票號碼</th><th>開立日期</th><th>客戶</th><th>帳款月份</th>'
        +'<th>系統含稅</th><th>CSV含稅</th></tr></thead><tbody>';
      bfMatched.forEach(function(m,i){
        var bad=(!m.no_ok||!m.date_ok);
        h+='<tr'+(bad?' style="color:#DD5138;"':'')+'>'
          +'<td><input type="checkbox" class="bf-ck" data-i="'+i+'"'+(bad?'':' checked')+'></td>'
          +'<td>'+m.row+'</td><td><b>'+esc(m.invoice_no)+'</b>'+(m.no_ok?'':' ✗格式')+'</td>'
          +'<td>'+esc(m.invoice_date||'')+(m.date_ok?'':' ✗日期')+'</td>'
          +'<td class="l">'+esc(m.customer)+'</td><td>'+esc(m.billing_month)+'</td>'
          +'<td class="r">'+nf(m.total_amount)+'</td>'
          +'<td class="r">'+(m.csv_amount>0?nf(m.csv_amount):'—')+'</td></tr>';
      });
      h+='</tbody></table>';
    } else {
      h+='<div style="padding:12px;color:#8a6d45;">沒有比對到任何待回填的發票。</div>';
    }
    var un=r.unmatched||[];
    if(un.length){
      h+='<div style="margin-top:10px;"><div style="font-size:13px;color:#DD5138;margin-bottom:4px;">'
        +'以下 '+nf(un.length)+' 列比對不到系統中待回填的發票（不會寫入）：</div>'
        +'<table class="a-t"><thead><tr><th>CSV列</th><th>發票號碼</th><th>日期</th><th>買方統編</th><th>含稅金額</th></tr></thead><tbody>';
      un.slice(0,100).forEach(function(u){
        h+='<tr><td>'+u.row+'</td><td>'+esc(u.invoice_no)+'</td><td>'+esc(u.invoice_date)
          +'</td><td>'+esc(u.tax_id)+'</td><td class="r">'+(u.amount>0?nf(u.amount):'—')+'</td></tr>';
      });
      h+='</tbody></table>'+(un.length>100?'<div class="a-hint">（只顯示前 100 列）</div>':'')+'</div>';
    }
    $('#bfResult').html(h);
    updateBfSel();
  }
  $(document).on('change','#bfAll',function(){ $('.bf-ck').prop('checked',this.checked); updateBfSel(); });
  $(document).on('change','.bf-ck', updateBfSel);
  function updateBfSel(){
    var n=$('.bf-ck:checked').length;
    $('#bfSel').text('已勾選 '+n+' 張');
    $('#btnBfApply').prop('disabled', n===0);
  }
  $('#btnBfApply').on('click',function(){
    var pairs=[];
    $('.bf-ck:checked').each(function(){
      var m=bfMatched[parseInt($(this).data('i'),10)];
      if(m) pairs.push({invoice_id:m.invoice_id, invoice_no:m.invoice_no, invoice_date:m.invoice_date});
    });
    if(!pairs.length) return;
    var $b=$(this).prop('disabled',true).html('<i class="fa fa-spinner fa-spin"></i> 回填中…');
    $.post(API+'?action=inv_backfill',{csrf:CSRF, pairs:JSON.stringify(pairs)},function(r){
      $b.prop('disabled',false).html('<i class="fa fa-check"></i> 回填勾選的發票號碼');
      if(!r.ok){ toast(esc(r.error||'回填失敗'), true); return; }
      closeMask('mkBf'); toast(esc(r.message));
      if(r.errors && r.errors.length) toast(r.errors.map(esc).join('<br>'), true);
      loadInv();
    },'json').fail(function(){ $b.prop('disabled',false).html('<i class="fa fa-check"></i> 回填勾選的發票號碼');
      toast('回填失敗', true); });
  });

  /* ══ 折讓單 ══ */
  $('#btnAllowance').on('click',function(){
    alData=null; $('#alBox').empty(); $('#alSel').text('');
    $('#btnAlCreate').prop('disabled',true);
    // 若清單中有選一張已開立發票，帶入其客戶
    var pre='';
    Object.keys(invSel).forEach(function(id){
      invRows.forEach(function(v){ if(String(v.invoice_id)===String(id) && v.status==='issued') pre=v.customer_name; });
    });
    $('#alCust').val(pre);
    openMask('mkAllow');
    if(pre) $('#btnAlLoad').click();
  });
  $('#alCust').on('keydown',function(e){ if(e.key==='Enter'){ e.preventDefault(); $('#btnAlLoad').click(); } });
  $('#btnAlLoad').on('click',function(){
    var cn=$.trim($('#alCust').val());
    if(!cn){ toast('請輸入客戶簡稱', true); return; }
    $('#alBox').html('<div style="padding:12px;color:#8a6d45;">查詢中…</div>');
    $.post(API+'?action=allow_options',{customer:cn},function(r){
      if(!r.ok){ toast(esc(r.error||'查詢失敗'), true); return; }
      alData=r;
      if(!r.invoices.length){
        $('#alBox').html('<div class="warn">此客戶目前沒有「已開立」的發票，無法開折讓單。'
          +'折讓單必須掛在一張已開立的發票之下。</div>');
        updateAlSel(); return;
      }
      if(!r.returns.length){
        $('#alBox').html('<div class="warn">此客戶沒有尚未入帳的退貨單。'
          +'（同期退貨已在發票中扣除，或已開過折讓單）</div>');
        updateAlSel(); return;
      }
      var h='<div style="font-size:13px;color:#5b3a1e;margin-bottom:5px;">選擇原發票：</div>'
        +'<select id="alInv" style="width:100%;height:32px;border:1px solid #D8BE93;border-radius:4px;">';
      r.invoices.forEach(function(v){
        h+='<option value="'+v.invoice_id+'">'+esc(v.invoice_no)+'　'+esc(v.invoice_date)
          +'　帳款月 '+esc(v.billing_month)+'　含稅 '+nf(v.total_amount)+'</option>';
      });
      h+='</select>';
      h+='<div style="font-size:13px;color:#5b3a1e;margin:10px 0 5px;">勾選要折讓的退貨單：</div>'
        +'<table class="a-t"><thead><tr><th style="width:32px;"><input type="checkbox" id="alAll"></th>'
        +'<th>退貨單號</th><th>日期</th><th>料號</th><th>品名規格</th><th>數量</th><th>單價</th><th>金額</th><th>退貨原因</th>'
        +'</tr></thead><tbody>';
      r.returns.forEach(function(x,i){
        h+='<tr><td><input type="checkbox" class="al-ck" data-i="'+i+'"></td>'
          +'<td>'+esc(x.IR_no)+'</td><td>'+esc(x.d)+'</td><td class="l">'+esc(x.d_id)+'</td>'
          +'<td class="l">'+esc((x.Specification||'').substr(0,22))+'</td>'
          +'<td class="r">'+nf(x.Qty)+'</td><td class="r">'+np(x.Unit_price)+'</td>'
          +'<td class="r"><b>'+nf(x.amount)+'</b></td>'
          +'<td class="l" style="font-size:11.5px;">'+esc((x.IR_ps||'').substr(0,24))+'</td></tr>';
      });
      $('#alBox').html(h+'</tbody></table>');
      updateAlSel();
    },'json').fail(function(){ toast('查詢失敗', true); });
  });
  $(document).on('change','#alAll',function(){ $('.al-ck').prop('checked',this.checked); updateAlSel(); });
  $(document).on('change','.al-ck', updateAlSel);
  function updateAlSel(){
    var n=$('.al-ck:checked').length, amt=0;
    $('.al-ck:checked').each(function(){
      var x=alData.returns[parseInt($(this).data('i'),10)];
      if(x) amt+=Number(x.amount)||0;
    });
    var tax=Math.round(amt*TAX_RATE);
    $('#alSel').html(n? '已選 '+n+' 筆　折讓未稅 <b>'+nf(amt)+'</b>　稅 <b>'+nf(tax)
      +'</b>　含稅 <b style="color:#DD5138;">'+nf(amt+tax)+'</b>' : '');
    $('#btnAlCreate').prop('disabled', n===0);
  }
  $('#btnAlCreate').on('click',function(){
    var ids=[];
    $('.al-ck:checked').each(function(){
      var x=alData.returns[parseInt($(this).data('i'),10)];
      if(x) ids.push(Number(x.IR_id));
    });
    if(!ids.length) return;
    var refId=$('#alInv').val();
    if(!refId){ toast('請選擇原發票', true); return; }
    var $b=$(this).prop('disabled',true).html('<i class="fa fa-spinner fa-spin"></i> 建立中…');
    $.post(API+'?action=allow_create',
      {csrf:CSRF, ref_invoice_id:refId, ir_ids:JSON.stringify(ids)},
      function(r){
        $b.prop('disabled',false).html('<i class="fa fa-check"></i> 建立折讓單');
        if(!r.ok){ toast(esc(r.error||'建立失敗'), true); return; }
        closeMask('mkAllow'); toast('<b>'+esc(r.message)+'</b>');
        if(r.errors && r.errors.length) toast(r.errors.map(esc).join('<br>'), true);
        loadInv();
      },'json').fail(function(x){
        $b.prop('disabled',false).html('<i class="fa fa-check"></i> 建立折讓單');
        var m='建立失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){}
        toast(esc(m), true);
      });
  });
}
})(jQuery);
</script>
</body>
</html>
