<?php
/**
 * views/ACC/voucher.php — 傳票（請款）
 *
 * 開完發票後，選定要請款的出貨單／退貨單（應付側為加工移轉憑單）開傳票。
 * 傳票日期可改；ERP 傳票號碼可建立時填、也可事後補填。
 * 有傳票的明細視為已做帳（請款），金額／數量／料號鎖定（ERP 對帳單匯入等功能會檢查）。
 * 資料一律走 src/store/Acc_API.php（vch_*），邏輯在 src/common/acc_voucher_lib.php。
 */
session_start();
if (!isset($_SESSION['userName'])) {
    $_SESSION['lastpage'] = "../../views/ACC/voucher.php";
    header("Location:../../index.php");
    exit;
}
include_once '../../src/common/_config.php';
include_once '../../src/common/DBConnection.php';
include_once '../../src/common/acc_lib.php';
include_once '../../src/common/acc_voucher_lib.php';

$db = (new DBConnection())->getPDO();
acc_ensure_schema($db);
acc_voucher_ensure($db);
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
<title>傳票管理</title>
<link href="../../resource/css/bootstrap.css" rel="stylesheet">
<link href="../../resource/css/font-awesome.css" rel="stylesheet">
<link href="../../resource/css/nprogress.css" rel="stylesheet">
<link href="../../resource/css/custom.css" rel="stylesheet">
<link href="_acc_pages.css?v=<?= @filemtime(__DIR__ . '/_acc_pages.css') ?: time() ?>" rel="stylesheet">
<style>
.obj2{display:flex;align-items:center;text-align:left;}.obj2 .o-id{flex:0 0 76px;padding-right:8px;}.obj2 .o-nm{flex:1 1 auto;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}

.page-help-btn{margin-left:auto;height:30px;padding:0 12px;border:1px solid var(--a-line2);border-radius:15px;background:#fff;color:var(--a-ink);cursor:pointer;}
.help-doc{font-size:13.5px;line-height:1.9;color:var(--a-ink);}
.help-doc h5{margin:10px 0 2px;color:var(--a-brand);font-weight:bold;}
.sd-pill{display:inline-block;padding:2px 12px;border-radius:12px;color:#fff;font-size:12.5px;font-weight:bold;line-height:18px;}
.sd-ar{background:#5C7A2E;} .sd-ap{background:#DD5138;} td.amt-ap{color:#DD5138;font-weight:bold;}
.st-open{background:var(--a-ok);color:#6b4522;} .st-void{background:#C9B69F;color:#fff;}
.lk{color:#8a6d45;} tr.lockedrow{color:#a08a6a;background:#F6EFE2 !important;}
#lWrap{overflow-x:hidden !important;}
#lWrap table.a-t{table-layout:fixed;width:100%;}
#lWrap td,#lWrap th{word-break:break-all;white-space:normal;overflow:hidden;}
#lWrap th:nth-child(1){width:120px;}#lWrap th:nth-child(2){width:90px;}#lWrap th:nth-child(3){width:74px;}
#lWrap th:nth-child(4){width:100px;}#lWrap th:nth-child(5){width:76px;}#lWrap th:nth-child(6){width:90px;}
#lWrap th:nth-child(7){width:150px;}#lWrap th:nth-child(8){width:64px;}#lWrap th:nth-child(10){width:150px;}
#lWrap td.l-note .note-clip{max-width:100%;}
.note-clip{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;line-height:1.5;}
.note-more{color:#B9793C;cursor:pointer;font-size:12px;white-space:nowrap;}
#noteMoreMask{display:none;position:fixed;inset:0;background:rgba(60,40,20,.45);z-index:10600;align-items:center;justify-content:center;}
#noteMoreBox{background:#fff;border-radius:8px;width:560px;max-width:92vw;max-height:80vh;display:flex;flex-direction:column;box-shadow:0 8px 30px rgba(0,0,0,.3);}
#noteMoreBox .nm-h{padding:10px 16px;border-bottom:1px solid #E5D5BC;font-weight:bold;display:flex;justify-content:space-between;}
#noteMoreBox .nm-b{padding:14px 16px;overflow:auto;white-space:pre-wrap;word-break:break-all;line-height:1.8;font-size:13.5px;}
.vno-in{width:150px;height:28px;border:1px solid var(--a-line2);border-radius:4px;padding:0 6px;color:var(--a-ink);}
</style>
</head>
<body class="nav-sm">
<div class="container body">
<div class="main_container">
  <?php include '../partPage/sideAndTopBarMenu.html' ?>
  <div class="right_col" role="main">
    <div class="page-title" style="display:flex;align-items:center;flex-wrap:wrap;">
      <h2 style="margin:6px 0;"><i class="fa fa-book" style="color:#F0A24B;"></i> 傳票管理
        <small style="color:#8a6d45;">選定請款的出貨／退貨（廠商＝移轉憑單）開傳票，填入 ERP 傳票號碼後鎖定</small></h2>
      <a class="page-help-btn" href="invoice_export.php" target="_blank" rel="noopener" style="margin-left:auto;margin-right:8px;line-height:28px;text-decoration:none;"><i class="fa fa-file-text-o"></i> 開發票</a>
      <a class="page-help-btn" href="receipt.php" target="_blank" rel="noopener" style="margin-left:0;margin-right:8px;line-height:28px;text-decoration:none;"><i class="fa fa-money"></i> 收款沖帳</a>
      <a class="page-help-btn" href="payment.php" target="_blank" rel="noopener" style="margin-left:0;margin-right:8px;line-height:28px;text-decoration:none;"><i class="fa fa-credit-card"></i> 付款沖帳</a>
      <button class="page-help-btn" id="btnHelp" style="margin-left:0;"><i class="fa fa-question-circle"></i> 使用說明</button>
    </div>
    <div class="clearfix"></div>
<?php if (!$perms['canView']): ?>
    <div class="a-noperm"><h4><i class="fa fa-lock"></i> 無會計模組檢閱權限</h4>
      <p>請洽管理者於「使用者權限設定」指派會計角色。</p></div>
<?php else: ?>
    <div class="a-tabs">
      <button class="tab-btn on" data-tab="new"><i class="fa fa-plus-square-o"></i> 1. 開立傳票</button>
      <button class="tab-btn" data-tab="list"><i class="fa fa-search"></i> 2. 傳票查詢</button>
      <?php if ($perms['canEdit']): ?><button class="tab-btn" data-tab="man"><i class="fa fa-pencil-square-o"></i> 3. 訂單預收／無單據</button><?php endif; ?>
      <?php if ($perms['canEdit']): ?><button id="btnAcctCfg" style="align-self:center;"><i class="fa fa-cog"></i> 科目設定</button><?php endif; ?>
      <?php if ($perms['canEdit']): ?><button id="btnCoAcct" style="align-self:center;"><i class="fa fa-bank"></i> 本公司入帳帳戶</button><?php endif; ?>
      <span class="a-role" style="align-self:center;">目前角色：<b><?= htmlspecialchars($roleLbl) ?></b></span>
    </div>

    <div id="tabNew">
      <div class="a-bar">
        <label>對象</label>
        <select id="vSide"><option value="ar">客戶（應收）</option><option value="ap">廠商（應付）</option></select>
        <label>帳款月份</label><input type="month" id="vBm">
        <button id="btnVAllM" title="不限帳款月份">全部資料</button><button id="btnVYear">今年</button><button id="btnVThis">本月</button><button id="btnVPrev">上月</button>
        <button id="btnVParties" class="btn-warm"><i class="fa fa-refresh"></i> 載入對象</button>
        <label>客戶／廠商</label>
        <select id="vParty" data-eg-filter="輸入名稱或代號篩選…" style="min-width:260px;"><option value="">（請先載入）</option></select>
      </div>
      <div class="a-bar">
        <label>直接輸入出貨單號</label>
        <input type="text" id="vDocNo" autocomplete="off" maxlength="30" style="width:190px;text-transform:uppercase;" data-eg-skip>
        <button id="btnVDoc" class="btn-warm"><i class="fa fa-search"></i> 找到並選定</button>
        <span id="vDocMsg" style="color:#DD5138;font-size:12.5px;"></span>
      </div>
      <div class="a-bar" style="margin-bottom:0;">
        <b>待開傳票（還有明細未開傳票）</b><span id="vPScope" style="background:#F0A24B;color:#4a2e0e;border-radius:10px;padding:1px 10px;font-weight:bold;font-size:12.5px;"></span>
        <span style="color:#8a6d45;font-size:12.5px;">只列已確認鎖帳的對帳單；傳票是依「對象＋帳款月份」開立，所以同一對象不同月份分列；點一列載入明細</span>
        <span class="a-pager" style="margin-left:auto;"><span id="vPInfo" style="color:#8a6d45;margin-right:8px;"></span><span id="vPPg"></span></span>
      </div>
      <div class="a-wrap" style="margin-bottom:10px;">
        <table class="a-t" style="width:auto;min-width:760px;"><thead>
          <tr><?php if ($perms['canEdit']): ?><th style="width:34px;"><input type="checkbox" id="pCkAll" title="勾選／取消本頁全部"></th><?php endif; ?>
            <th style="text-align:left;min-width:230px;">對象</th><th>帳款月份</th><th>筆數</th><th title="已扣除客戶折扣後的金額（未稅）">未開金額（扣折扣後）</th><th>折扣%</th></tr></thead>
          <tbody id="vPBody"><tr><td colspan="6" style="padding:14px;color:#8a6d45;">載入中…</td></tr></tbody></table>
        <?php if ($perms['canEdit']): ?>
        <div class="a-bar" style="margin:6px 0 0;">
          <button id="btnPAllKeys" type="button">全選全部符合的（跨頁）</button><button id="btnPNone" type="button">清除勾選</button>
          <button id="btnPBatch" type="button" class="btn-warm" disabled><i class="fa fa-book"></i> 批次開立傳票</button>
          <span style="color:#8a6d45;font-size:12.5px;">已勾 <b id="pSelN" style="color:var(--a-bad);">0</b> 組（可跨頁、跨月）</span>
        </div>
        <?php endif; ?>
      </div>
      <div id="vInfo"></div>
      <div id="vBox" style="display:none;">
        <div class="a-bar" style="background:var(--a-bg2);">
          <label>傳票日期<span style="color:#DD5138;">＊</span></label><input type="date" id="vDate">
          <label>ERP傳票號碼<span style="color:#DD5138;">＊</span></label><input type="text" id="vNo" maxlength="12" class="vno-in" autocomplete="off" data-eg-hint="完整 V-1151126001；只輸入 1~3 碼＝流水號（年月日取自傳票日期）；也可只輸入 MMDD＋流水3碼（1126001）或 民國年MMDD流水3碼，自動補 V- 與民國年">
          <span id="vNoErr" style="color:#DD5138;font-size:12.5px;"></span>
          <label>備註</label><input type="text" id="vNote" maxlength="200" style="width:200px;">
          <label>篩選單號／料號</label><input type="text" id="vKw" autocomplete="off" style="width:170px;" data-eg-hint="輸入出貨單號、料號或規格（可只取部分）；只篩選畫面，已勾選的不會因此消失">
          <button id="btnVAll">全選可開立</button><button id="btnVNone">清除</button>
          <button id="btnVInv" title="列出這個對象這個月的發票（含沒有單據的發票），勾發票就把整張發票的明細一起勾選，同一張傳票開立"><i class="fa fa-files-o"></i> 依發票勾選</button>
          <?php if ($perms['canEdit']): ?>
          <button id="btnVCreate" class="btn-warm" disabled><i class="fa fa-book"></i> 開立傳票</button>
          <?php endif; ?>
          <span style="margin-left:auto;font-size:13px;">已選 <b id="vSelN" style="color:var(--a-bad);">0</b> 筆　合計 <b id="vSelAmt">0</b></span>
        </div>
        <div class="a-wrap" style="max-height:60vh;overflow:auto;">
          <table class="a-t"><thead><tr><th style="width:30px;"><input type="checkbox" id="vCkAll"></th><th>類型</th><th>單號</th><th>日期</th>
            <th id="vColPid">料號</th><th>品名規格</th><th>數量</th><th>單價</th><th>金額</th><th>發票</th><th>傳票</th></tr></thead>
            <tbody id="vBody"></tbody><tfoot id="vFoot"></tfoot></table>
        </div>
      </div>
    </div>

    <div id="tabMan" style="display:none;">
      <div class="a-bar">
        <label><input type="radio" name="mKind" value="order" checked> 依訂單開立（預收訂金）</label>
        <label><input type="radio" name="mKind" value="free"> 無單據開立（例：賣廢料）</label>
      </div>
      <div id="mOrderPick">
        <div class="a-bar"><label>客戶</label>
          <input type="text" id="mCust" placeholder="客戶ID或名稱（模糊）" style="width:190px;" autocomplete="off">
          <label>搜尋訂單</label>
          <input type="text" id="mKw" placeholder="訂單編號／料號／客戶單號（可空白分隔多個關鍵字）" style="width:340px;" autocomplete="off">
          <button id="btnMSearch" class="btn-warm"><i class="fa fa-search"></i> 搜尋</button>
          <span id="mHit" style="color:#8a6d45;font-size:12.5px;"></span></div>
        <div class="a-wrap" style="max-height:260px;overflow:auto;"><table class="a-t"><thead><tr><th><input type="checkbox" id="mAll" title="全選（同一客戶才能併成一張）" data-eg-skip></th><th>客戶</th><th>訂單編號</th><th>客戶單號</th><th>料號</th><th>數量</th><th>訂單日</th><th>已預收</th><th>客戶溢繳</th><th></th></tr></thead>
          <tbody id="mBody"><tr><td colspan="10" style="padding:14px;color:#8a6d45;">輸入關鍵字搜尋訂單</td></tr></tbody></table></div>
        <div style="margin-top:6px;"><button class="btn-mini" id="btnMUse" type="button" disabled>併成一張傳票開立（已勾 0 筆）</button> <span style="color:#8a6d45;font-size:12px;">可勾選多張同一客戶的訂單，各自填預收金額，合開一張傳票</span></div>
        <div id="mPicked" class="info" style="display:none;margin-top:6px;"></div>
      </div>
      <div id="mFreeParty" class="a-bar" style="display:none;"><label>對象（選填）</label><input type="text" id="mParty" maxlength="60" style="width:260px;" placeholder="客戶／廠商名稱或代號（可空白）" autocomplete="off" list="mPartyList"><datalist id="mPartyList"></datalist></div>
      <div id="mForm" style="display:none;margin-top:8px;">
        <div class="a-bar">
          <label>傳票日期<span style="color:#DD5138;">＊</span></label><input type="date" id="mDate">
          <label>ERP傳票號碼<span style="color:#DD5138;">＊</span></label><input type="text" id="mNo" maxlength="12" class="vno-in" autocomplete="off" data-eg-hint="完整 V-1151126001；或只輸入流水號 1~3 碼（年月日取自傳票日期）">
          <span id="mNoErr" style="color:#DD5138;font-size:12.5px;"></span>
          <label>備註</label><input type="text" id="mNote" maxlength="300" style="width:360px;">
        </div>
        <table class="a-t" style="max-width:900px;"><thead><tr><th style="width:120px;">會計科目</th><th>科目名稱</th><th style="width:90px;">借貸</th><th style="width:130px;">金額</th><th style="width:200px;">摘要</th><th style="width:60px;"></th></tr></thead>
          <tbody id="mLines"></tbody>
          <tfoot><tr><td colspan="3" style="text-align:right;font-weight:700;">借方 <span id="mD">0</span>　貸方 <span id="mC">0</span></td><td colspan="3" id="mBal"></td></tr></tfoot></table>
        <div class="a-bar" style="margin-top:6px;"><button id="btnMAdd"><i class="fa fa-plus"></i> 加一列</button>
          <span id="mErr" style="color:#DD5138;font-size:12.5px;"></span>
          <button id="btnMCreate" class="btn-warm" style="margin-left:auto;" disabled><i class="fa fa-book"></i> 開立傳票</button></div>
      </div>
    </div>
    <div id="tabList" style="display:none;">
      <div class="a-bar">
        <label>帳款月份</label><input type="month" id="lFrom"> ~ <input type="month" id="lTo">
        <select id="lSide"><option value="">全部傳票</option><option value="ar">客戶（應收）</option><option value="ap">廠商（應付）</option><option value="rcpt">收款／入帳傳票</option><option value="pay">付款傳票</option><option value="order">訂單預收</option><option value="free">無單據</option></select>
        <select id="lStatus"><option value="">全部狀態</option><option value="open">有效</option><option value="void">已作廢</option></select>
        <label><input type="checkbox" id="lNoNo"> 只看尚未填傳票號碼</label>
        <input type="text" id="lKw" placeholder="傳票號碼／客戶ID或名稱（打字出清單可選）／單號／料號／發票號碼" style="width:380px;" autocomplete="off">
      </div>
      <div class="a-pager"><span id="lInfo" style="margin-right:auto;color:#8a6d45;"></span>
        每頁 <select id="lPer"><option>5</option><option>10</option><option selected>20</option><option>50</option></select> 筆 <span id="lPg"></span></div>
      <div class="a-wrap" id="lWrap"><table class="a-t"><thead><tr><th>傳票號碼</th><th>傳票日期</th><th>類別</th><th>對象</th><th>帳款月份</th>
        <th>傳票金額</th><th>發票號碼</th><th>狀態</th><th>備註</th><th>操作</th></tr></thead><tbody id="lBody"></tbody></table></div>
    </div>
<?php endif; ?>
  </div>
</div>
</div>

<div class="a-mask" id="mkInvPick"><div class="a-modal" style="width:900px;max-width:96vw;">
  <div class="m-head"><i class="fa fa-files-o"></i>&nbsp;依發票勾選（可多張合開一張傳票）
    <span class="m-close" data-close="mkInvPick">✕</span></div>
  <div class="m-body">
    <div style="font-size:13px;color:#8a6d45;margin-bottom:6px;">勾選發票＝把該張發票的全部明細一起勾進傳票（同一張發票一定在同一張傳票）。點「內容」可看發票底下的明細。已開過傳票的發票不能再勾。</div>
    <table class="a-t" style="width:100%;"><thead><tr><th style="width:34px;"><input type="checkbox" id="ipAll"></th><th>發票號碼</th><th>類型</th><th>明細</th><th>未稅</th><th>含稅</th><th style="width:70px;">內容</th></tr></thead>
      <tbody id="ipBody"></tbody></table>
  </div>
  <div class="m-foot"><span id="ipInfo" style="float:left;font-size:13px;color:#8a6d45;line-height:30px;"></span>
    <button data-close="mkInvPick">取消</button><button class="go" id="btnIpOk">勾選這些發票的明細</button></div>
</div></div>

<div class="a-mask" id="mkAtt"><div class="a-modal" style="width:520px;max-width:96vw;">
  <div class="m-head"><i class="fa fa-paperclip"></i>&nbsp;發票附件<span class="m-close" data-close="mkAtt">✕</span></div>
  <div class="m-body" id="attBody"></div>
  <div class="m-foot"><button data-close="mkAtt">關閉</button></div>
</div></div>
<div class="a-mask" id="mkBatch"><div class="a-modal" style="width:860px;max-width:96vw;">
  <div class="m-head"><i class="fa fa-book"></i>&nbsp;批次開立傳票<span class="m-close" data-close="mkBatch">✕</span></div>
  <div class="m-body">
    <div class="a-bar">
      <label>傳票日期<span style="color:#DD5138;">＊</span></label><input type="date" id="bDate">
      <label>流水號起始</label><input type="number" id="bSerial" min="1" max="999" value="1" style="width:80px;" data-eg-hint="傳票號碼＝V-民國年MMDD＋3碼流水號；從這個號碼起依序使用，已被用過的號碼自動跳過">
      <span id="bNoPrev" style="color:#8a6d45;font-size:12.5px;"></span>
    </div>
    <div style="color:#8a6d45;font-size:12.5px;margin-bottom:6px;">依下列順序逐一開立，每個對象各一張傳票；開立方式與單筆相同（四捨五入、自動沖預收）。需要人工調整分錄的對象會跳過並列出原因；中途失敗時，前面已開立的不會回復，其餘照樣繼續。</div>
    <div class="a-wrap" style="max-height:50vh;overflow:auto;"><table class="a-t"><thead><tr><th style="width:34px;">#</th><th style="text-align:left;">對象</th><th style="width:80px;">帳款月份</th><th style="width:60px;">折扣%</th><th style="width:130px;">指定號碼<br><span style="font-weight:400;font-size:11px;">（空白＝自動流水）</span></th><th>結果</th></tr></thead><tbody id="bBody"></tbody></table></div>
    <div id="bSum" style="margin-top:8px;font-size:13px;"></div>
  </div>
  <div class="m-foot"><button data-close="mkBatch" id="btnBClose">關閉</button><button class="go" id="btnBGo"><i class="fa fa-play"></i> 開始批次開立</button></div>
</div></div>
<div class="a-mask" id="mkJ"><div class="a-modal" style="width:900px;max-width:96vw;">
  <div class="m-head"><i class="fa fa-book"></i>&nbsp;<span id="jTitle">確認傳票</span><span class="m-close" data-close="mkJ">✕</span></div>
  <div class="m-body">
    <div id="jHead" class="info" style="margin-bottom:8px;"></div>
    <div style="font-weight:700;color:#5b3a1e;margin-bottom:6px;"><i class="fa fa-book"></i> 會計分錄　<span style="font-weight:400;font-size:12.5px;color:#8a6d45;">依勾選明細自動帶出（科目可直接點選修改）；匯費、手續費等請在下方加入科目，借貸方向依科目代號首碼自動判定（1／5／6＝借方，2／3／4＝貸方）</span></div>
    <input type="hidden" id="jRound" value="round">
    <div style="margin-bottom:6px;font-size:12.5px;color:#8a6d45;">金額一律逐列四捨五入至整數，稅額以四捨五入後的未稅金額計算</div>
    <div id="jExp" class="info" style="display:none;margin-bottom:6px;"></div>
    <table class="a-t" id="tblJ"><thead><tr><th style="width:120px;">會計科目</th><th style="white-space:nowrap;">科目名稱</th><th style="width:190px;">摘要</th><th style="width:105px;">借方金額</th><th style="width:105px;">貸方金額</th><th style="width:60px;"></th></tr></thead>
      <tbody id="jBody"></tbody>
      <tfoot><tr><td colspan="3"style="text-align:right;font-weight:700;">合計</td><td class="r" id="jDsum" style="font-weight:700;">0</td><td class="r" id="jCsum" style="font-weight:700;">0</td><td id="jBal"></td></tr></tfoot></table>
    <div class="a-bar" style="margin-top:6px;">
      <input type="text" id="jCode" list="dlAcct" maxlength="10" placeholder="科目代號" style="width:110px;" autocomplete="off">
      <input type="text" id="jName" readonly tabindex="-1" data-eg-skip placeholder="科目名稱（輸入代號自動帶入）" style="width:200px;background:#f3ece0;cursor:default;" autocomplete="off">
      <input type="text" id="jAmt" placeholder="金額" style="width:110px;text-align:right;" autocomplete="off">
      <select id="jSide" title="借貸方向：依科目代號自動帶入預設，可更改"><option value="D">借方</option><option value="C">貸方</option></select>
      <input type="text" id="jMemo" maxlength="100" placeholder="備註（選填）" style="width:150px;" autocomplete="off">
      <button id="btnJAdd"><i class="fa fa-plus"></i> 加入科目</button>
      <span id="jErr" style="color:#DD5138;font-size:12.5px;"></span>
    </div>
    <datalist id="dlAcct"></datalist>
    <div id="vSigns" style="display:flex;margin-top:8px;border:1px solid var(--a-line2);"></div>
  </div>
  <div class="m-foot"><button data-close="mkJ">取消</button><button class="go" id="btnJConfirm"><i class="fa fa-check"></i> 確定開立</button></div>
</div></div>
<div class="a-mask" id="mkCoAcct"><div class="a-modal" style="width:1100px;max-width:96vw;">
  <div class="m-head"><i class="fa fa-bank"></i>&nbsp;本公司入帳帳戶（收款登錄時匯款要選的帳戶）<span class="m-close" data-close="mkCoAcct">✕</span></div>
  <div class="m-body">
    <div class="a-hint" style="margin-bottom:8px;">每個帳戶要有設定編號、名稱、銀行、帳號；「對應科目」是收款傳票借方的銀行存款科目（例 1102600 台新銀行）。可指定一個預設帳戶，收款時自動帶入。<?php if (!$perms['canAdmin']): ?><b>只有會計管理員可以修改。</b><?php endif; ?></div>
    <table class="a-t" id="coTbl"><thead><tr><th style="width:90px;">設定編號</th><th>名稱</th><th>銀行</th><th>帳號</th><th style="width:110px;">對應科目</th><th>備註</th><th style="width:50px;">預設</th><th style="width:50px;">啟用</th><th style="width:130px;"></th></tr></thead><tbody id="coBody"></tbody></table>
  </div>
  <div class="m-foot"><button data-close="mkCoAcct">關閉</button></div>
</div></div>
<div class="a-mask" id="mkAcct"><div class="a-modal" style="width:1180px;max-width:96vw;">
  <div class="m-head"><i class="fa fa-cog"></i>&nbsp;預設會計科目<span class="m-close" data-close="mkAcct">✕</span></div>
  <div class="m-body" id="acctBody" style="overflow-x:hidden;"></div>
  <div class="m-foot"><button data-close="mkAcct">關閉</button><?php if ($perms['canAdmin']): ?><button class="go" id="btnAcctSaveAll"><i class="fa fa-check"></i> 儲存（只存有變動的部分）</button><?php endif; ?></div>
</div></div>
<div class="a-mask" id="mkV"><div class="a-modal">
  <div class="m-head"><i class="fa fa-book"></i>&nbsp;<span id="mvTitle">傳票</span><span class="m-close" data-close="mkV">✕</span></div>
  <div class="m-body" id="mvBody"></div>
  <div class="m-foot" id="mvFoot"></div>
</div></div>
<div class="a-mask" id="mkHelp"><div class="a-modal narrow">
  <div class="m-head"><i class="fa fa-question-circle"></i>&nbsp;使用說明<span class="m-close" data-close="mkHelp">✕</span></div>
  <div class="m-body help-doc">
    <h5>流程</h5>開完發票後：選對象與帳款月份 → 勾選要請款的出貨單／退貨單（廠商＝移轉憑單）→ 填傳票日期與 ERP 傳票號碼（<b>兩者都必須先填</b>，號碼格式 V-民國年3碼＋MMDD＋流水3碼，日期須與傳票日期一致）→ 按「開立傳票」，在跳出的視窗確認會計分錄（可加匯費、手續費等科目）→ 確定開立。傳票查詢可列印傳票、看明細。ERP 開出傳票後，把 ERP 傳票號碼填進來（可建立時填、也可事後到「傳票查詢」補填）。
    <h5>鎖定</h5>明細只要掛在有效傳票上，就視為「已做帳（請款）」：金額、數量、料號鎖定，不會再被 ERP 對帳單匯入等功能修改，也不能重複開傳票。刪除傳票（未覆核、未收付款沖帳才可刪；已覆核須先取消覆核）會釋放明細。不提供作廢。
    <h5>查詢</h5>傳票號碼、對象、出貨／退貨／移轉單號、料號、<b>發票號碼</b>都可以搜尋；也可只列出尚未填傳票號碼的。
    <h5>權限</h5>檢閱：查詢。登錄：開立、修改傳票號碼／日期／備註。刪除傳票需有登錄權限。
  </div>
</div></div>
<div class="a-msg" id="msg"></div>

<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/fastclick.js"></script>
<script src="../../resource/js/nprogress.js"></script>
<script src="../../resource/js/custom.min.js"></script>
<script src="../../resource/js/eg_print_log.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_print_log.js') ?: time() ?>"></script>
<script src="../../resource/js/eg_input_rules.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_input_rules.js') ?: time() ?>"></script>
<script>
$(document).ready(function () { $('#sidebar-menu').css('visibility', 'visible'); });
(function ($) {
'use strict';
var API='../../src/store/Acc_API.php', CSRF='', CAN_EDIT=<?= $perms['canEdit']?'true':'false' ?>, CAN_ADMIN=<?= $perms['canAdmin']?'true':'false' ?>, CAN_REVIEW=<?= !empty($perms['canReview'])?'true':'false' ?>;
var items=[], SEL={}, lPage=1, PARTY_NAME='', DISCPCT=0, VINVG={};   // DISCPCT：此客戶的折扣%（主檔「接受扣%」）
function esc(s){ return String(s==null?'':s).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];}); }
function nf(n){ return Math.round(Number(n)||0).toLocaleString('en-US'); }
function np(n){ return String(parseFloat(Number(n||0).toFixed(4))); }
function dd(s){ return s?String(s).replace(/-/g,'.'):''; }
function toast(m,bad){ var $m=$('#msg').removeClass('ok bad').addClass(bad?'bad':'ok').html(m).stop(true,true).fadeIn(150);
  clearTimeout($m.data('t')); $m.data('t',setTimeout(function(){ $m.fadeOut(400); },bad?8000:4000)); }
function openMask(id){ $('#'+id).addClass('show'); } function closeMask(id){ $('#'+id).removeClass('show'); }
$(document).on('click','[data-close]',function(){ closeMask($(this).data('close')); });
$(document).on('click','.a-mask',function(e){ if(e.target===this) $(this).removeClass('show'); });
$('#btnHelp').on('click',function(){ openMask('mkHelp'); });
var SRC_LBL={IS:'出貨',IR:'退貨',TLOG:'委外加工',PURC:'採購',MAN:'無單據',APA:'進項折讓'};
function srcLbl(t){ return esc(SRC_LBL[t]||t); }
function failMsg(x,d){ var m=d||'操作失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m), true); }

$.getJSON(API,{action:'meta'},function(r){
  if(r.ok) CSRF=r.csrf;
  /* 由發票管理「開傳票」帶來（?side=ar&bm=2026-11&party=德士）：載入對象→選定→列出明細→勾選可開立的 */
  var q=new URLSearchParams(location.search), qb=q.get('bm'), qp=(q.get('party')||'').trim();
  if(/^\d{4}-\d{2}$/.test(qb||'') && qp){
    $('#vSide').val(q.get('side')==='ap'?'ap':'ar'); $('#vBm').val(qb);
    window.afterParties=function(){
      if(!$('#vParty option').filter(function(){ return this.value===qp; }).length){ toast(esc(qp)+' 在 '+esc(qb)+' 沒有可開傳票的明細'+(q.get('side')==='ap'?'（若付款方式為現金／零用金，系統視為不進應付，需先在對帳作業改判為月結；也可能帳款月份被指定到別月或已全數開立）':''), true); return; }
      window.afterItems=function(){
        $('#btnVAll').trigger('click');
        var inv=q.get('inv'), idt=q.get('idate');
        if(inv && !$('#vNote').val()) $('#vNote').val(('廠商發票 '+(idt?dd(idt):inv)).slice(0,200));
      };
      $('#vParty').val(qp).trigger('change');
    };
    loadParties();
  }
});
(function(){
  // 開立頁的帳款月份預設留空＝不限月份（待開清單載入全部）
  var t=new Date(); $('#vDate').val(t.getFullYear()+'-'+('0'+(t.getMonth()+1)).slice(-2)+'-'+('0'+t.getDate()).slice(-2));
})();
$('.tab-btn').on('click',function(){
  var t=$(this).data('tab'); $('.tab-btn').removeClass('on'); $(this).addClass('on');
  $('#tabNew').toggle(t==='new'); $('#tabList').toggle(t==='list'); $('#tabMan').toggle(t==='man');
  if(t==='list') loadList();
});


/* ── 訂單預收／無單據 ── */
var M_ORDERS=[], M_LINES=[];
function mKind(){ return $('input[name=mKind]:checked').val(); }
function mDefaultLines(){
  if(mKind()==='order') M_LINES=[{code:'1102000',side:'D',amount:'',memo:''},{code:'2251000',side:'C',amount:'',memo:''}];
  else M_LINES=[{code:'',side:'D',amount:'',memo:''},{code:'',side:'C',amount:'',memo:''}];
}
function mAcctName(c){ var a=ACCT.filter(function(x){ return x.code===c; })[0]; return a?a.name:''; }
function mNum(v){ return parseFloat(String(v).replace(/,/g,''))||0; }
function mRender(){
  var h='', d=0, c=0;
  M_LINES.forEach(function(l,i){
    var a=mNum(l.amount); if(l.side==='D') d+=a; else c+=a;
    h+='<tr><td><input type="text" class="m-code" data-i="'+i+'" list="dlAcct" value="'+esc(l.code)+'" maxlength="10" autocomplete="off" data-eg-skip style="width:100%;box-sizing:border-box;"></td>'
      +'<td class="l">'+esc(mAcctName(l.code))+'</td>'
      +'<td><select class="m-side" data-i="'+i+'" data-eg-skip><option value="D"'+(l.side==='D'?' selected':'')+'>借方</option><option value="C"'+(l.side==='C'?' selected':'')+'>貸方</option></select></td>'
      +'<td><input type="text" class="m-amt" data-i="'+i+'" value="'+esc(l.amount)+'" autocomplete="off" data-eg-skip style="width:100%;box-sizing:border-box;text-align:right;"></td>'
      +'<td><input type="text" class="m-memo" data-i="'+i+'" value="'+esc(l.memo)+'" maxlength="100" autocomplete="off" data-eg-skip style="width:100%;box-sizing:border-box;"></td>'
      +'<td>'+(M_LINES.length>2?'<button class="btn-mini m-del" data-i="'+i+'">移除</button>':'')+'</td></tr>';
  });
  $('#mLines').html(h); d=Math.round(d*100)/100; c=Math.round(c*100)/100;
  $('#mD').text(nf2(d)); $('#mC').text(nf2(c));
  var bad=M_LINES.some(function(l){ return !mAcctName(l.code) || !(mNum(l.amount)>0); });
  var ok=d>0 && Math.abs(d-c)<0.009 && !bad;
  $('#mBal').html(Math.abs(d-c)<0.009&&d>0?'<span style="color:#5C7A2E;">✓ 平衡</span>':'<span style="color:#DD5138;">借貸不平衡或未填金額</span>');
  var needOrder=(mKind()==='order'&&!M_ORDERS.length);
  $('#btnMCreate').prop('disabled', !ok||needOrder);
  $('#mErr').text(needOrder?'請先選定訂單':'');
}
function mSwitch(){
  var o=(mKind()==='order');
  $('#mOrderPick').toggle(o); $('#mFreeParty').toggle(!o); $('#mForm').toggle(!o||!!M_ORDERS.length);
  mDefaultLines(); mRender();
}
$(document).on('change','input[name=mKind]',function(){ M_ORDERS=[]; $('#mPicked').hide(); mSwitch(); });
function mSearch(){
  var kw=$.trim($('#mKw').val()), cust=$.trim($('#mCust').val()); if(!kw&&!cust){ $('#mBody').html('<tr><td colspan="10" style="padding:14px;color:#8a6d45;">輸入客戶或關鍵字搜尋訂單</td></tr>'); return; }
  $.post(API+'?action=vch_order_search',{kw:kw,cust:cust},function(r){
    if(!r.ok){ toast(esc(r.error||'查詢失敗'),true); return; }
    window.M_ROWS=r.rows;
    var h=r.rows.length?'':'<tr><td colspan="10" style="padding:14px;color:#8a6d45;">找不到符合的訂單</td></tr>';
    r.rows.forEach(function(o,i){
      h+='<tr><td><input type="checkbox" class="m-chk" data-i="'+i+'" data-eg-skip></td><td class="l">'+esc(o.client_display)+' <span class="lk">'+esc(o.customer_id||o.Client_name_ID||'')+'</span></td><td>'+esc(o.Order_oo)+'</td><td>'+esc(o.c_order)+'</td><td class="l">'+esc(o.d_id)+'</td>'
        +'<td class="r">'+nf(o.Qty)+'</td><td>'+dd(o.order_date)+'</td><td class="r">'+(+o.prepaid?'<b style="color:#5C7A2E;">'+nf(o.prepaid)+'</b>':'')+'</td>'
        +'<td class="r">'+(+o.overpaid?'<b style="color:#B9793C;">'+nf(o.overpaid)+'</b>':'')+'</td><td><button class="btn-mini m-pick" data-i="'+i+'">選取</button></td></tr>';
    });
    $('#mAll').prop('checked',false); mChkCount();
    $('#mBody').html(h); $('#mHit').text(r.rows.length>=60?'僅列前 60 筆，請加關鍵字縮小':'共 '+r.rows.length+' 筆');
  },'json').fail(function(x){ failMsg(x,'查詢失敗'); });
}
$('#btnMSearch').on('click',mSearch);
/* 客戶欄：打字即時模糊比對客戶ID／名稱，出清單點選 */
var M_CUSTS=null;
function mCustMenu(){
  var $i=$('#mCust'), $m=$('#mCustMenu');
  if(!$m.length){ $m=$('<div id="mCustMenu" style="display:none;position:fixed;z-index:10600;background:#fff;border:1px solid #D9B98A;box-shadow:0 4px 12px rgba(0,0,0,.18);max-height:260px;overflow:auto;min-width:260px;font-size:13px;"></div>').appendTo('body'); }
  var words=$.trim($i.val()).toLowerCase().split(/\s+/).filter(Boolean);
  var list=(M_CUSTS||[]).filter(function(c){ var s=(c.name+' '+c.id).toLowerCase(); return words.every(function(w){ return s.indexOf(w)>=0; }); }).slice(0,50);
  if(!list.length){ $m.hide(); return; }
  var h=''; list.forEach(function(c){ h+='<div class="m-cust-opt" data-name="'+esc(c.name)+'" style="padding:5px 10px;cursor:pointer;border-bottom:1px solid #F3E6D0;">'+esc(c.name)+' <span style="color:#8a6d45;">'+esc(c.id)+'</span></div>'; });
  var r=$i[0].getBoundingClientRect();
  $m.html(h).css({left:r.left,top:r.bottom+2,width:Math.max(r.width,260)}).show();
}
function mCustLoad(cb){
  if(M_CUSTS){ cb(); return; }
  $.post(API+'?action=vch_party_names',{only_customer:1},function(r){ M_CUSTS=(r&&r.names)||[]; cb(); },'json');
}
$('#mCust').on('focus input',function(){ mCustLoad(mCustMenu); });
$(document).on('mousedown','.m-cust-opt',function(e){ e.preventDefault(); $('#mCust').val($(this).data('name')); $('#mCustMenu').hide(); mSearch(); });
$('#mCust').on('blur',function(){ setTimeout(function(){ $('#mCustMenu').hide(); },150); });
$('#mCust').on('keydown',function(e){ if(e.which===27) $('#mCustMenu').hide(); });
$('#mKw,#mCust').on('keydown',function(e){ if(e.which===13){ e.preventDefault(); mSearch(); } });
function mChkCount(){ var n=$('.m-chk:checked').length; $('#btnMUse').prop('disabled',!n).text('併成一張傳票開立（已勾 '+n+' 筆）'); }
$(document).on('change','.m-chk',mChkCount);
$(document).on('change','#mAll',function(){ $('.m-chk').prop('checked',this.checked); mChkCount(); });
function mCliKey(o){ return String(o.customer_id||o.Client_name_ID||o.client_display||''); }
function mUseOrders(list){
  var keys={}; list.forEach(function(o){ keys[mCliKey(o)]=1; });
  if(Object.keys(keys).length>1){ toast('一張傳票只能包含同一個客戶的訂單，請重新勾選',true); return; }
  M_ORDERS=list.map(function(o){ return $.extend({},o,{amt:''}); });
  mPickedRender(); $('#mForm').show(); mBuildOrderLines(); mRender();
}
function mPickedRender(keep){
  var o0=M_ORDERS[0], h='', sTot=$('#mAllocTot').val(), sPct=$('#mAllocPct').val();
  if(M_ORDERS.length===1){
    var o=o0;
    h='已選訂單：<b>'+esc(o.Order_oo)+'</b>　客戶單號 <b>'+esc(o.c_order||'—')+'</b>　客戶 <b>'+esc(o.client_display)+'</b>　料號 '+esc(o.d_id)
    +(+o.prepaid?'　<span style="color:#5C7A2E;">已預收 '+nf(o.prepaid)+'</span>':'')+(+o.overpaid?'　<span style="color:#B9793C;">客戶尚有溢繳款 '+nf(o.overpaid)+'（可考慮沖用）</span>':'');
  } else {
    var tot=0; M_ORDERS.forEach(function(o){ tot+=(+o.order_amt||0); });
    h='已選 <b>'+M_ORDERS.length+'</b> 張訂單（客戶 <b>'+esc(o0.client_display)+'</b>），訂單金額合計 <b>'+nf(tot)+'</b>。請填各訂單預收金額，或用下方自動分配（分配後仍可逐筆修改）：'
      +'<div style="margin:6px 0;">預收總額（含稅） <input type="text" id="mAllocTot" placeholder="總額" autocomplete="off" data-eg-skip style="width:110px;text-align:right;"> '
      +'<button class="btn-mini" type="button" id="btnAllocTot">依訂單金額比例分配</button>　或　訂單金額的 <input type="text" id="mAllocPct" value="30" autocomplete="off" data-eg-skip style="width:50px;text-align:right;"> % '
      +'<button class="btn-mini" type="button" id="btnAllocPct">套用比例</button></div>'
      +'<table class="a-t" style="margin-top:4px;width:auto;"><thead><tr><th>訂單號</th><th>客戶單號</th><th>料號</th><th>數量</th><th>訂單金額</th><th>已預收</th><th>本次預收（含稅）</th></tr></thead><tbody>';
    M_ORDERS.forEach(function(o,i){ h+='<tr><td>'+esc(o.Order_oo)+'</td><td>'+esc(o.c_order||'—')+'</td><td class="l">'+esc(o.d_id)+'</td><td class="r">'+nf(o.Qty)+'</td>'
      +'<td class="r">'+((+o.order_amt)?nf(o.order_amt):'<span style="color:#DD5138;">未開價</span>')+'</td><td>'+(+o.prepaid?nf(o.prepaid):'')+'</td>'
      +'<td><input type="text" class="m-oamt" data-i="'+i+'" value="'+esc(o.amt)+'" placeholder="預收金額" autocomplete="off" data-eg-skip style="width:110px;text-align:right;"></td></tr>'; });
    h+='</tbody></table>';
  }
  $('#mPicked').show().html(h);
  if(keep){ if(sTot!==undefined&&sTot!==null) $('#mAllocTot').val(sTot); if(sPct) $('#mAllocPct').val(sPct); return; }
  var note=M_ORDERS.map(function(o){ return o.Order_oo+(o.c_order?'／'+o.c_order:''); }).join('、');
  $('#mNote').val(('訂單 '+note+' '+o0.client_display).slice(0,300));
}
// 多張訂單：借 銀行存款 合計、貸 預收貨款 每張訂單一列（摘要帶訂單號）
function mBuildOrderLines(){
  if(M_ORDERS.length<2){ mDefaultLines(); return; }
  var tot=0, memo=mOrderRangeMemo();
  M_ORDERS.forEach(function(o){ tot+=mNum(o.amt); });
  tot=Math.round(tot);
  // 各訂單本次預收為含稅金額；借 應收帳款＝預收總額／貸 預收貨款（未稅，四捨五入）＋貸 銷項稅額（差額）
  var net=Math.round(tot/1.05), tax=tot-net;
  M_LINES=[{code:'1144000',side:'D',amount:tot?String(tot):'',memo:memo},
           {code:'2251000',side:'C',amount:tot?String(net):'',memo:memo},
           {code:'2281000',side:'C',amount:tot?String(tax):'',memo:memo}];
}
// 訂單號摘要：同前綴且尾碼連號合成區間（OO1150827001~OO1150827004、OO1150827009）
function mOrderRangeMemo(){
  var L=M_ORDERS.map(function(o){ var m=/^(.*?)(\d+)$/.exec(String(o.Order_oo||'')); return {no:String(o.Order_oo||''),p:m?m[1]:null,n:m?m[2]:null}; });
  L.sort(function(a,b){ if(a.p!==b.p) return a.no<b.no?-1:1; if(a.n.length!==b.n.length) return a.n.length-b.n.length; return a.n<b.n?-1:(a.n>b.n?1:0); });
  var out=[], i=0;
  while(i<L.length){
    var j=i;
    while(j+1<L.length && L[i].p!==null && L[j+1].p===L[i].p && L[j+1].n.length===L[j].n.length && +L[j+1].n===+L[j].n+1) j++;
    out.push(j>i+0 ? L[i].no+'~'+L[j].no : L[i].no); i=j+1;
  }
  return ('訂單 '+out.join('、')).slice(0,100);
}
// 依訂單金額比例分配總額（最後一筆吃尾差；全部未開價則平均分）
function mAllocate(total){
  total=Math.round(total); if(!(total>0)){ toast('請輸入大於 0 的金額',true); return; }
  var w=M_ORDERS.map(function(o){ return +o.order_amt||0; }), sw=w.reduce(function(a,b){return a+b;},0);
  if(!(sw>0)) w=M_ORDERS.map(function(){ return 1; }), sw=w.length;
  var left=total;
  M_ORDERS.forEach(function(o,i){
    var a=(i===M_ORDERS.length-1)?left:Math.round(total*w[i]/sw);
    left=left-a; o.amt=a>0?String(a):'';
  });
  mPickedRender(true); mBuildOrderLines(); mRender();
}
$(document).on('click','#btnAllocTot',function(){ mAllocate(mNum($('#mAllocTot').val())); });
$(document).on('click','#btnAllocPct',function(){
  var p=mNum($('#mAllocPct').val()); if(!(p>0&&p<=100)){ toast('比例請輸入 1~100',true); return; }
  var sw=0; M_ORDERS.forEach(function(o){ sw+=(+o.order_amt||0); });
  if(!(sw>0)){ toast('訂單皆未開價，無法依比例計算，請改輸入預收總額',true); return; }
  var t=Math.round(sw*1.05*p/100); $('#mAllocTot').val(t); mAllocate(t);   // 訂單金額為未稅，預收總額含稅
});
$(document).on('click','.m-pick',function(){ mUseOrders([window.M_ROWS[+$(this).data('i')]]); });
$('#btnMUse').on('click',function(){ var l=[]; $('.m-chk:checked').each(function(){ l.push(window.M_ROWS[+$(this).data('i')]); }); if(l.length) mUseOrders(l); });
$(document).on('change','.m-oamt',function(){ M_ORDERS[+$(this).data('i')].amt=this.value; mBuildOrderLines(); mRender(); });
$(document).on('input change','.m-code',function(e){
  var i=+$(this).data('i'); M_LINES[i].code=$.trim(this.value);
  var f=sideOfCode(M_LINES[i].code); if(f) M_LINES[i].side=f;
  if(e.type==='change') mRender(); else $(this).closest('tr').find('td.l').text(mAcctName(M_LINES[i].code));
});
$(document).on('change','.m-side',function(){ M_LINES[+$(this).data('i')].side=this.value; mRender(); });
$(document).on('change','.m-amt',function(){
  var i=+$(this).data('i'); M_LINES[i].amount=this.value;
  if(mKind()==='order'&&M_LINES.length===2) M_LINES[1-i].amount=this.value;   // 預收：一借一貸同額
  mRender();
});
$(document).on('change','.m-memo',function(){ M_LINES[+$(this).data('i')].memo=this.value; });
$(document).on('click','.m-del',function(){ M_LINES.splice(+$(this).data('i'),1); mRender(); });
$('#btnMAdd').on('click',function(){ M_LINES.push({code:'',side:'D',amount:'',memo:''}); mRender(); });
/* 對象：輸入代號或名稱模糊比對；選到「名稱（代號）」時只留名稱 */
var M_PARTY_NAMES=null;
function mPartyLoad(){
  if(M_PARTY_NAMES) return; M_PARTY_NAMES=[];
  $.post(API+'?action=vch_party_names',{},function(r){ M_PARTY_NAMES=(r&&r.names)||[]; mPartyFill($('#mParty').val()); },'json');
}
function mPartyFill(kw){
  kw=(kw||'').toLowerCase().trim(); var h='', n=0;
  for(var i=0;i<(M_PARTY_NAMES||[]).length&&n<30;i++){
    var p=M_PARTY_NAMES[i];
    if(kw&&(p.name+' '+p.id).toLowerCase().indexOf(kw)<0) continue;
    h+='<option value="'+esc(p.name+'（'+p.id+'）')+'"></option>'; n++;
  }
  $('#mPartyList').html(h);
}
$('#mParty').on('focus',mPartyLoad).on('input',function(){ mPartyFill(this.value); });
$('#mParty').on('change blur',function(){ var v=this.value.replace(/（[^（）]*）\s*$/,'').trim(); if(v!==this.value) this.value=v; });
function mNoState(){
  var no=normNo($('#mNo').val(), $('#mDate').val()); if($('#mNo').val()!==no) $('#mNo').val(no);
  var e=no?noCheck(no,$('#mDate').val()):''; $('#mNoErr').text(e||''); return !e&&!!no;
}
$('#mNo').on('blur change',mNoState); $('#mDate').on('change',function(){ if($('#mNo').val()) mNoState(); });
function mOrderAmts(){
  if(mKind()!=='order') return [];
  if(M_ORDERS.length===1){ var t=0; M_LINES.forEach(function(l){ if(l.code==='2251000'&&l.side==='C') t+=mNum(l.amount); }); return [{order_id:M_ORDERS[0].Order_id,amount:Math.round(t*100)/100}]; }
  return M_ORDERS.map(function(o){ return {order_id:o.Order_id,amount:mNum(o.amt)}; });
}
$('#btnMCreate').on('click',function(){
  if(!mNoState()){ if(!$('#mNoErr').text()) $('#mNoErr').text('請填 ERP 傳票號碼'); return; }
  var $b=$(this).prop('disabled',true);
  $.post(API+'?action=vch_create_manual',{csrf:CSRF,kind:mKind(),orders:JSON.stringify(mOrderAmts()),party_name:$('#mParty').val(),
    voucher_date:$('#mDate').val(),voucher_no:$('#mNo').val(),note:$('#mNote').val(),
    lines:JSON.stringify(M_LINES.map(function(l){ return {code:l.code,side:l.side,amount:mNum(l.amount),memo:l.memo}; }))},function(r){
    if(!r.ok){ toast(esc(r.error||'開立失敗'),true); $b.prop('disabled',false); return; }
    toast('已開立傳票 '+esc($('#mNo').val())+'，合計 '+nf(r.total));
    M_ORDERS=[]; $('#mPicked').hide(); mChkCount(); $('#mNo').val(''); $('#mNote').val(''); if(mKind()==='order'){ $('#mForm').hide(); mSearch(); } mDefaultLines(); mRender();
  },'json').fail(function(x){ failMsg(x,'開立失敗'); $b.prop('disabled',false); });
});
(function(){ var t=new Date(); $('#mDate').val(t.getFullYear()+'-'+('0'+(t.getMonth()+1)).slice(-2)+'-'+('0'+t.getDate()).slice(-2)); mDefaultLines(); })();

/* ── 開立 ── */
function loadParties(){
  var side=$('#vSide').val(), bm=$('#vBm').val();
  if(!bm){ toast('請選擇帳款月份', true); return; }
  $('#vParty').html('<option value="">載入中…</option>');
  $.post(API+'?action=vch_parties',{side:side,bm:bm},function(r){
    if(!r.ok){ toast(esc(r.error||'載入失敗'), true); return; }
    var h='<option value="">（選擇'+(side==='ar'?'客戶':'廠商')+'，共 '+r.parties.length+' 家）</option>';
    r.parties.forEach(function(p){ h+='<option value="'+esc(p.id)+'">'+esc(p.name)+'　'+esc(p.code||'')+'　'+nf(p.amount)+' 元／'+p.cnt+'筆</option>'; });
    $('#vParty').html(h);
    var ps=$('#vParty')[0]; if(ps && ps.egFilterResnap) ps.egFilterResnap();   // 打字篩選框重新取得這批選項（框內已有關鍵字時也會立刻套用）
    if(window.afterParties){ var f=window.afterParties; window.afterParties=null; f(); }
  },'json').fail(function(x){ failMsg(x,'載入失敗'); });
}
$('#btnVParties').on('click',loadParties);
/* 待開傳票清單：帳款月份可留空；只載入目前這一頁（每頁 10 筆），換頁／篩選才再查 */
var pPage=1, pSeq=0, pTimer=null, PMODE='all';   // 待開清單的月份範圍：all 不限／year 今年／month 依帳款月份欄
function pendRange(o){
  if(PMODE==='year'){ var y=new Date().getFullYear(); o.bm_from=y+'-01'; o.bm_to=y+'-12'; }
  else if(PMODE==='month'){ o.bm_from=o.bm_to=$('#vBm').val(); }
  return o;
}
function pendScope(){
  var y=new Date().getFullYear(), m=$('#vBm').val();
  $('#vPScope').text(PMODE==='year'?('範圍：'+y+' 年全部月份'):(PMODE==='month'?('範圍：僅 '+m+' 一個月'):'範圍：全部月份（不限）'));
  $('#btnVAllM').toggleClass('btn-warm',PMODE==='all'); $('#btnVYear').toggleClass('btn-warm',PMODE==='year');
  $('#btnVThis,#btnVPrev').removeClass('btn-warm');
  if(PMODE==='month'){ var d=new Date(); d.setDate(1); var t=d.getFullYear()+'-'+('0'+(d.getMonth()+1)).slice(-2); d.setMonth(d.getMonth()-1); var pv=d.getFullYear()+'-'+('0'+(d.getMonth()+1)).slice(-2); if(m===t) $('#btnVThis').addClass('btn-warm'); else if(m===pv) $('#btnVPrev').addClass('btn-warm'); }
}
function loadPending(){
  var my=++pSeq; pendScope();
  var PCOLS=CAN_EDIT?6:5;
  $('#vPBody').html('<tr><td colspan="'+PCOLS+'" style="padding:14px;color:#8a6d45;">載入中…</td></tr>');
  $.post(API+'?action=vch_pending',pendRange({side:$('#vSide').val(),kw:$.trim($('#vParty').prev('.eg-filter-box').val()||''),page:pPage}),function(r){
    if(my!==pSeq) return;
    if(!r.ok){ toast(esc(r.error||'載入失敗'), true); return; }
    if(!r.rows.length && r.total>0 && pPage>1){ pPage--; loadPending(); return; }   // 目前這頁被開完了，退回上一頁
    var h='';
    if(!r.rows.length) h='<tr><td colspan="'+PCOLS+'" style="padding:14px;color:#8a6d45;">沒有未開傳票的資料</td></tr>';
    PALL=r.all||[]; PPAGE=r.rows;
    r.rows.forEach(function(p){
      var k=pKey(p);
      h+='<tr class="pend-row" style="cursor:pointer;" data-id="'+esc(p.id)+'" data-bm="'+esc(p.bm)+'">'
        +(CAN_EDIT?'<td class="p-ckc" style="text-align:center;"><input type="checkbox" class="p-ck" data-k="'+esc(k)+'"'+(PSEL[k]?' checked':'')+'></td>':'')
        +'<td class="l"><div class="obj2"><span class="o-id">'+esc(p.code||p.id)+'</span><span class="o-nm" title="'+esc(p.name)+'"><b>'+esc(p.name)+'</b></span></div></td><td>'+esc(p.bm)+'</td><td class="r">'+p.cnt+'</td><td class="r">'+nf(p.amount)+'</td><td class="r">'+discTxt(p.disc_pct)+'</td></tr>';
    });
    $('#vPBody').html(h); pSelRefresh();
    var pages=Math.max(1,Math.ceil(r.total/r.per_page)); $('#vPInfo').text('共 '+r.total+' 組');
    var pg=''; for(var q=Math.max(1,r.page-2);q<=Math.min(pages,r.page+2);q++) pg+='<button class="'+(q===r.page?'on':'')+'" data-p="'+q+'">'+q+'</button>';
    $('#vPPg').html(pg);
  },'json').fail(function(x){ failMsg(x,'載入失敗'); });
}
function loadPendingLive(){ pPage=1; loadPending(); }
$(document).on('click','#vPPg button',function(){ pPage=+$(this).data('p'); loadPending(); });
// 上方「客戶／廠商」的打字篩選框同時篩選待開清單（輸入即查，不必按鈕）
$(document).on('input','.eg-filter-box',function(){ if(!$(this).next('#vParty').length) return; clearTimeout(pTimer); pTimer=setTimeout(loadPendingLive,350); });
/* ── 待開清單：勾選與批次開立（依序逐個開立，失敗或跳過不影響其他） ── */
function discTxt(v){ v=Number(v)||0; return v>0?'<b style="color:#b9770e;">'+(Math.round(v*100)/100)+'%</b>':'—'; }
var PSEL={}, PALL=[], PPAGE=[], PORDER=[];
function pKey(p){ return String(p.id)+'|'+String(p.bm); }
function pSelRefresh(){
  var n=Object.keys(PSEL).length; $('#pSelN').text(n); $('#btnPBatch').prop('disabled',!n);
  var all=PPAGE.length>0 && PPAGE.every(function(p){ return PSEL[pKey(p)]; }); $('#pCkAll').prop('checked',all);
}
$(document).on('change','.p-ck',function(){
  var k=String($(this).data('k')), p=PPAGE.filter(function(x){ return pKey(x)===k; })[0]||PALL.filter(function(x){ return pKey(x)===k; })[0];
  if(this.checked && p) PSEL[k]=p; else delete PSEL[k]; pSelRefresh();
});
$('#pCkAll').on('change',function(){ var on=this.checked; PPAGE.forEach(function(p){ if(on) PSEL[pKey(p)]=p; else delete PSEL[pKey(p)]; }); $('.p-ck').prop('checked',on); pSelRefresh(); });
$('#btnPAllKeys').on('click',function(){ PALL.forEach(function(p){ PSEL[pKey(p)]=p; }); $('.p-ck').prop('checked',true); pSelRefresh(); });
$('#btnPNone').on('click',function(){ PSEL={}; $('.p-ck,#pCkAll').prop('checked',false); pSelRefresh(); });
$('#vSide').on('change',function(){ PSEL={}; pSelRefresh(); });
var BRUN=false, BLIST=[], BCB=null;
function bConfirmFlow(p,side,d,no,cb){
  BCB=cb; DOCNO=''; $('#vSide').val(side); $('#vBm').val(p.bm); $('#vBox').hide();
  function fail(m){ var f=BCB; BCB=null; if(f) f({error:m}); }
  window.afterParties=function(){
    if(!$('#vParty option').filter(function(){ return this.value===String(p.id); }).length){ fail('找不到此對象'); return; }
    $('#vParty').val(String(p.id));
    window.afterItems=function(){
      SEL={}; items.forEach(function(it,ix){ if(!it.locked) SEL[ix]=1; });
      if(!Object.keys(SEL).length){ fail('沒有可開立的明細'); return; }
      renderItems(); $('#vDate').val(d); $('#vNo').val(no); $('#btnVCreate').prop('disabled',false).trigger('click');
    };
    loadItems();
  };
  loadParties();
}
$(document).on('click','[data-close="mkJ"]',function(){ if(BCB){ var f=BCB; BCB=null; f({cancel:1}); } });
function bNoPrev(){
  var d=$('#bDate').val(), s=parseInt($('#bSerial').val(),10)||1;
  $('#bNoPrev').text(d?('第一張約為 '+normNo(String(s),d)+'（實際以未被使用的號碼為準）'):'');
}
$('#bDate,#bSerial').on('input change',bNoPrev);
$('#btnPBatch').on('click',function(){
  BLIST=Object.keys(PSEL).map(function(k){ return PSEL[k]; });
  BLIST.sort(function(a,b){ return String(a.bm).localeCompare(String(b.bm)) || String(a.name).localeCompare(String(b.name),'zh-Hant'); });   // 帳款月份由舊到新
  var t=new Date(), ds=t.getFullYear()+'-'+('0'+(t.getMonth()+1)).slice(-2)+'-'+('0'+t.getDate()).slice(-2);
  if(!$('#bDate').val()) $('#bDate').val(ds);
  var h=''; BLIST.forEach(function(p,i){
    h+='<tr data-i="'+i+'"><td>'+(i+1)+'</td><td class="l"><div class="obj2"><span class="o-id">'+esc(p.code||p.id)+'</span><span class="o-nm" title="'+esc(p.name)+'"><b>'+esc(p.name)+'</b></span></div></td><td>'+esc(p.bm)+'</td><td class="r">'+discTxt(p.disc_pct)+'</td><td><input type="text" class="b-fix" maxlength="30" style="width:120px;" data-eg-hint="填流水號（如 5）或完整傳票號碼；已被使用會失敗"></td><td class="l b-res" style="color:#8a6d45;">等待開立</td></tr>';
  });
  $('#bBody').html(h); $('#bSum').text('共 '+BLIST.length+' 組'); $('#btnBGo').prop('disabled',false).show(); bNoPrev(); openMask('mkBatch');
});
$('#btnBGo').on('click',function(){
  if(BRUN) return;
  var d=$('#bDate').val(); if(!d){ toast('請先填傳票日期', true); return; }
  var serial=parseInt($('#bSerial').val(),10); if(!(serial>=1&&serial<=999)){ toast('流水號起始須為 1~999', true); return; }
  if(!confirm('將依序開立 '+BLIST.length+' 組傳票，傳票日期 '+dd(d)+'。\n開立後無法一次復原（只能逐張刪除），確定開始？')) return;
  BRUN=true; $(this).prop('disabled',true); $('#btnBClose').prop('disabled',true);
  var ok=0, sk=0, fl=0, i=0, side=$('#vSide').val();
  function done(){
    BRUN=false; $('#btnBClose').prop('disabled',false); $('#btnBGo').hide();
    $('#bSum').html('完成：開立 <b style="color:#3f5a1c;">'+ok+'</b> 張、跳過 <b style="color:#b9770e;">'+sk+'</b> 組、失敗 <b style="color:#DD5138;">'+fl+'</b> 組。');
    BLIST.forEach(function(p,x){ var s=$('#bBody tr[data-i="'+x+'"]'); if(s.data('st')==='ok') delete PSEL[pKey(p)]; });
    pSelRefresh(); loadPending();
  }
  function next(){
    if(i>=BLIST.length){ done(); return; }
    var p=BLIST[i], $tr=$('#bBody tr[data-i="'+i+'"]'), $r=$tr.find('.b-res'); $r.css('color','#8a6d45').text('處理中…');
    var fixNo=$.trim($tr.find('.b-fix').val()); $tr.find('.b-fix').prop('disabled',true);
    function money(v){ return Number(v||0).toLocaleString('en-US',{maximumFractionDigits:2}); }
    function send(confirmed){
    $.post(API+'?action=vch_batch_one',{csrf:CSRF,side:side,party_id:p.id,bm:p.bm,voucher_date:d,serial_from:serial,fixed_no:fixNo,confirmed:confirmed?1:0},function(r){
      if(r.ok && r.status==='confirm'){
        // 含退貨／折扣：開出「確認傳票」視窗（會計分錄可檢查、修改），確定後才開立；取消＝跳過此對象
        $r.css('color','#b9770e').text('等待確認分錄…');
        bConfirmFlow(p,side,d,r.voucher_no,function(res){
          if(res.ok){ ok++; serial=(Number(r.serial)||serial)+1; $tr.data('st','ok'); $r.css('color','#3f5a1c').html('<b>已開立 <a href="#" class="v-open" data-id="'+res.voucher_id+'">'+esc(res.voucher_no)+'</a></b>　'+esc(res.message||'')); }
          else if(res.cancel){ sk++; $tr.data('st','skip'); $r.css('color','#b9770e').text('跳過：未確認傳票分錄'); }
          else { fl++; $tr.data('st','fail'); $r.css('color','#DD5138').text('失敗：'+(res.error||'無法載入明細')); }
          i++; next();
        });
        return;
      }
      if(!r.ok){ fl++; $tr.data('st','fail'); $r.css('color','#DD5138').text('失敗：'+(r.error||'')); }
      else if(r.status==='ok'){ ok++; serial=r.serial+1; $tr.data('st','ok'); $r.css('color','#3f5a1c').html('<b>已開立 <a href="#" class="v-open" data-id="'+(r.voucher_id||'')+'" title="點一下看傳票明細">'+esc(r.voucher_no)+'</a></b>　'+esc(r.message||'')); }
      else if(r.status==='skip'){ sk++; $tr.data('st','skip'); $r.css('color','#b9770e').text('跳過：'+r.message); }
      else { fl++; $tr.data('st','fail'); $r.css('color','#DD5138').text('失敗：'+r.message); }
      i++; next();
    },'json').fail(function(x){ fl++; $tr.data('st','fail'); $r.css('color','#DD5138').text('失敗：連線或伺服器錯誤'); i++; next(); });
    }
    send(false);
  }
  next();
});
$(document).on('click','.pend-row',function(e){
  if($(e.target).closest('.p-ckc').length) return;   // 點勾選格不載入明細
  var id=String($(this).data('id')), bm=String($(this).data('bm'));
  DOCNO=''; $('#vBm').val(bm); $('#vBox').hide();
  $('#vPScope').text('目前開立：'+id+'　'+bm+'（清單仍顯示'+({all:'全部月份',year:'今年',month:'該月'}[PMODE])+'）');
  window.afterParties=function(){
    if(!$('#vParty option').filter(function(){ return this.value===id; }).length){ toast(esc(id)+' 在 '+esc(bm)+' 沒有可開傳票的明細', true); return; }
    $('#vParty').val(id).trigger('change');
  };
  loadParties();
});
// 頁面一開先載入待開清單第 1 頁（帶 party／bm 參數進來時也要載入；帶 bm 則範圍預設為該月）
setTimeout(function(){ if($('#vBm').val() && /[?&]bm=/.test(location.search)) PMODE='month'; loadPending(); },400);
$('#vSide,#vBm').on('change',function(e){
  if(e.originalEvent) DOCNO='';
  $('#vBox').hide();
  if(e.originalEvent){ PMODE=$('#vBm').val()?'month':'all'; loadPendingLive(); }
  if($('#vBm').val()) loadParties(); else $('#vParty').html('<option value="">（請先選帳款月份，或由上方待開清單點選）</option>');
});
$('#btnVThis,#btnVPrev').on('click',function(){
  var d=new Date(); d.setDate(1); if(this.id==='btnVPrev') d.setMonth(d.getMonth()-1);
  $('#vBm').val(d.getFullYear()+'-'+('0'+(d.getMonth()+1)).slice(-2)).trigger('change');
  PMODE='month'; loadPendingLive();
});
$('#btnVAllM,#btnVYear').on('click',function(){
  PMODE=(this.id==='btnVYear')?'year':'all'; $('#vBm').val(''); $('#vBox').hide();
  $('#vParty').html('<option value="">（請先選帳款月份，或由上方待開清單點選）</option>');
  loadPendingLive();
});
// 選定（或篩選到只剩一家而自動選起）客戶／廠商後直接列出明細
$('#vParty').on('change',function(e){ if(e.originalEvent){ DOCNO=''; $('#vKw').val(''); } if($(this).val()) loadItems(); });
var DOCNO='';   // 直接輸入單號開立時的單號（空＝一般依客戶＋帳款月份）
function loadItems(){
  var pid=$('#vParty').val(); if(!pid){ toast('請先選擇客戶／廠商', true); return; }
  $.post(API+'?action=vch_candidates',{side:$('#vSide').val(),party_id:pid,bm:$('#vBm').val(),doc_no:DOCNO},function(r){
    if(!r.ok){ toast(esc(r.error||'查詢失敗'), true); return; }
    items=r.items||[]; if(DOCNO) items=items.filter(function(i){ return !i.invoiced; });   // 單號模式：只列這張單尚未開發票的明細
    DISCPCT=Number(r.disc_pct)||0; VINVG=r.vinv_gross||{}; SEL={}; $('#vKw').val(''); $('#vBox').show();
    PARTY_NAME=r.party_name||''; $('#vColPid').text($('#vSide').val()==='ap'?'廠商':'料號');
    var lk=items.filter(function(i){return i.locked;}).length;
    $('#vInfo').html('<div class="info"><b style="font-size:20px;">'+esc(r.party_name)+'</b>　共 '+items.length+' 筆明細'+(lk?'，其中 '+lk+' 筆已有傳票（灰底，不可重複開立）':'')+'。</div>'
      +(Number(r.allow_pct)>0?'<div class="warn">此廠商主檔設定有折讓 '+(Math.round(Number(r.allow_pct)*100)/100)+'%（廠商折給我們的），請確認是否需要開立折讓單（若已直接扣在單價內可不開）。</div>':''));
    renderItems();
    if(window.afterItems){ var f=window.afterItems; window.afterItems=null; f(); }
  },'json').fail(function(x){ failMsg(x,'查詢失敗'); });
}
/* 直接輸入單號：查出客戶與帳款月份 → 載入對象 → 列出明細 → 只勾選該單 */
function findDoc(){
  var no=$.trim($('#vDocNo').val()).toUpperCase(); $('#vDocMsg').text('');
  if(!no){ $('#vDocMsg').text('請輸入單號'); return; }
  $.post(API+'?action=vch_find_doc',{no:no},function(r){
    if(!r.ok){ $('#vDocMsg').text(r.error||'查詢失敗'); return; }
    $('#vSide').val('ar'); $('#vBm').val(r.bm); $('#vBox').hide();
    window.afterParties=function(){
      if(!$('#vParty option').filter(function(){ return this.value===r.party_id; }).length){ $('#vDocMsg').text(r.party_id+' 在 '+r.bm+' 沒有可開傳票的明細（可能帳款月份被指定到別月，或已全數開立）'); return; }
      DOCNO=r.no;
      window.afterItems=function(){
        SEL={}; $('#vKw').val('');
        if(!items.length) $('#vDocMsg').text(r.no+' 沒有尚未開發票的明細');
        renderItems();
      };
      $('#vParty').val(r.party_id).trigger('change');
    };
    loadParties();
  },'json').fail(function(x){ failMsg(x,'查詢失敗'); });
}
$('#btnVDoc').on('click',findDoc);
$('#vDocNo').on('keydown',function(e){ if(e.key==='Enter'){ e.preventDefault(); findDoc(); } });
function renderItems(){
  var h='';
  if(!items.length) h='<tr><td colspan="11" style="padding:20px;color:#8a6d45;">此對象在該帳款月份沒有明細</td></tr>';
  var kw=$.trim($('#vKw').val()||'').toLowerCase(), shown=0;
  items.forEach(function(it,i){
    if(!vMatch(it,kw)) return;
    shown++;
    var ret=(it.src_type==='IR');
    h+='<tr data-i="'+i+'" class="'+(it.locked?'lockedrow ':'')+(SEL[i]?'on':'')+'"'+(ret?' style="color:#DD5138;background:#FADADD;"':'')+'>'
      +'<td>'+(it.locked||!CAN_EDIT?'':'<input type="checkbox" class="vck"'+(SEL[i]?' checked':'')+'>')+'</td>'
      +'<td>'+srcLbl(it.src_type)+'</td><td>'+esc(it.src_no)+'</td><td>'+dd(it.src_date)+'</td>'
      +'<td class="l">'+esc($('#vSide').val()==='ap'?PARTY_NAME:it.product_id)+'</td><td class="l">'+esc((it.spec||'').substr(0,26))+'</td>'
      +'<td class="r">'+nf(it.qty)+'</td><td class="r">'+np(it.unit_price)+'</td><td class="r">'+nf(it.amount)+'</td>'
      +'<td>'+esc(it.invoice_no||(it.invoiced?'已開（未回填號碼）':''))+'</td>'
      +'<td>'+(it.locked?'<span class="lk"><i class="fa fa-lock"></i> '+esc(it.voucher_no||'(未填號)')+'</span>':'')+'</td></tr>';
  });
  if(items.length && !shown) h='<tr><td colspan="11" style="padding:20px;color:#8a6d45;">沒有符合篩選的明細</td></tr>';
  $('#vBody').html(h); updSel();
}
function vMatch(it,kw){
  if(!kw) return true;
  var hay=String((it.src_no||'')+' '+(it.product_id||'')+' '+(it.spec||'')).toLowerCase();
  return kw.split(/\s+/).every(function(w){ return hay.indexOf(w)>=0; });
}
$(document).on('input','#vKw',function(){ renderItems(); });
function updSel(){
  var k=Object.keys(SEL), amt=0; k.forEach(function(i){ amt+=Number(items[i].amount)||0; });
  $('#vSelN').text(k.length); $('#vSelAmt').text(nf(amt)); $('#btnVCreate').prop('disabled',!k.length);
  // 客戶有折扣%：在明細下方列出折扣那一列（依已選明細；沒勾選時依全部未開明細）
  var ft='';
  if($('#vSide').val()==='ar' && DISCPCT>0 && items.length){
    var base=0, lab;
    if(k.length){ base=amt; lab='已選明細'; } else { items.forEach(function(it){ if(!it.locked) base+=Number(it.amount)||0; }); lab='全部未開明細'; }
    var dc=base>0?Math.round(base*DISCPCT/100):0;
    // 已開發票者：折扣以發票實際金額為準（發票可選「含稅維持原金額」，不一定是未稅×%）
    var seenI={}, idc=0, hasI=false;
    items.forEach(function(it,ix){ if(it.locked) return; if(k.length && !SEL[ix]) return; var iid=Number(it.invoice_id)||0; if(iid>0 && Number(it.inv_total)>0 && !seenI[iid]){ seenI[iid]=1; hasI=true; idc+=Number(it.inv_disc)||0; } });
    if(hasI) dc=Math.round(idc);
    ft='<tr style="background:#FFF3D1;"><td></td><td colspan="7" class="r"><b>折扣 '+(Math.round(DISCPCT*100)/100)+'%</b>（'+lab+' '+nf(base)+'）</td><td class="r"><b>'+(dc?'-'+nf(dc):'0')+'</b></td><td colspan="2" class="l">銷貨折讓，扣除後 '+nf(base-dc)+'</td></tr>';
  }
  $('#vFoot').html(ft);
}
/* ══ 會計分錄／傳票號碼檢查 ══ */
var ACCT=[], ACFG={}, JX=[], TAXR=0.05, ME='', SLOTS={}, COMPANY='';
function sideOfCode(c){ var f=String(c||'').charAt(0); return (f&&'156'.indexOf(f)>=0)?'D':((f&&'234'.indexOf(f)>=0)?'C':null); }
function nf2(n){ return Number(n||0).toLocaleString('en-US',{minimumFractionDigits:0,maximumFractionDigits:2}); }
/* 簡寫補全：MMDD＋流水3碼（7碼）→ 補傳票日期的民國年與 V-；民國年MMDD流水3碼（10碼）→ 補 V- */
function normNo(v, date){
  v=$.trim(String(v||'')).toUpperCase();
  if(/^\d{10}$/.test(v)) return 'V-'+v;
  var m=/^(\d{4})-(\d{2})-(\d{2})$/.exec(date||'');
  if(/^\d{7}$/.test(v) && m) return 'V-'+('00'+(+m[1]-1911)).slice(-3)+v;
  /* 只輸入 1~3 碼＝流水號：民國年與 MMDD 取自傳票日期 */
  if(/^\d{1,3}$/.test(v) && m) return 'V-'+('00'+(+m[1]-1911)).slice(-3)+m[2]+m[3]+('00'+v).slice(-3);
  return v;
}
function noCheck(no, date){
  if(!no) return '請填 ERP 傳票號碼';
  var m=/^V-(\d{3})(\d{2})(\d{2})(\d{3})$/.exec(no);
  if(!m) return '格式須為 V-民國年3碼＋MMDD＋流水3碼（例 V-1151126001）';
  var y=+m[1]+1911, mo=+m[2], d=+m[3], dt=new Date(y,mo-1,d);
  if(dt.getFullYear()!==y || dt.getMonth()!==mo-1 || dt.getDate()!==d) return '號碼裡的日期 '+m[1]+m[2]+m[3]+' 不是有效日期';
  var iso=y+'-'+('0'+mo).slice(-2)+'-'+('0'+d).slice(-2);
  if(date && iso!==date) return '號碼裡的日期（'+iso.replace(/-/g,'.')+'）與傳票日期（'+dd(date)+'）不一致';
  return '';
}
function vNoState(){
  var no=$.trim($('#vNo').val()).toUpperCase();
  var e = no==='' ? '' : noCheck(no, $('#vDate').val());
  $('#vNoErr').text(e); $('#vNo').toggleClass('bad', !!e);
  return no!=='' && !e;
}
$('#vNo').on('input',function(){ this.value=this.value.toUpperCase(); vNoState(); });
$('#vNo').on('blur change',function(){ this.value=normNo(this.value, $('#vDate').val()); vNoState(); });
$('#vDate').on('input change',function(){ var $n=$('#vNo'); if(/^\d{7}$/.test($.trim($n.val()))) $n.val(normNo($n.val(), $(this).val())); vNoState(); });
function loadAcct(cb){
  $.getJSON(API,{action:'vch_accounts'},function(r){
    if(!r.ok) return; ACCT=r.accounts||[]; ACFG=r.cfg||{}; TAXR=Number(r.tax_rate)||0.05; ME=r.me||''; PRULES=r.prefix_rules||[]; PBIND=r.proc_bind||[]; SLOTS=r.slots||{}; COMPANY=r.company||'';
    $('#dlAcct').html(ACCT.map(function(a){ return '<option value="'+esc(a.code)+'">'+esc(a.name)+'</option>'; }).join(''));
    if(cb) cb(r);
  });
}
loadAcct();
var PRULES=[], PBIND=[], EXPSEL={}, TAXFREE={};
/* 應付：移轉單（J單）製程 → 加工費科目（與後端 acc_vch_proc_account 同一規則：製程小類＞大類＞剩餘製程）；找不到回 null 退回單號開頭規則 */
function procAcct(it){
  if(String(it.src_type).toUpperCase()!=='TLOG') return null;
  var pn=Number(it.proc_no)||0, pt=Number(it.proc_type)||0, byT=null, rest=null, hit=null;
  PBIND.forEach(function(b){ if(!hit && pn>0 && (b.procs||[]).map(Number).indexOf(pn)>=0) hit={code:b.code,name:b.name};
    if(!byT && pt>0 && (b.types||[]).map(Number).indexOf(pt)>=0) byT={code:b.code,name:b.name}; if(Number(b.rest)) rest={code:b.code,name:b.name}; });
  return hit||byT||rest;
}
function itKey(it){ return String(it.src_type).toUpperCase()+'-'+it.src_id; }
function isTaxFree(it){ var k=itKey(it); return TAXFREE.hasOwnProperty(k) ? !!TAXFREE[k] : !!Number(it.tax_free); }
function taxBase(){ var s=0; Object.keys(SEL).forEach(function(i){ var it=items[i]; if(!isTaxFree(it)) s+=Number(it.amount)||0; }); return Math.round(s*100)/100; }
function ruleFor(no){ var best=null; PRULES.forEach(function(r){ if(r.prefix && String(no||'').toUpperCase().indexOf(String(r.prefix).toUpperCase())===0 && (!best||r.prefix.length>best.prefix.length)) best=r; }); return best; }
function expGroups(){   // 應付：依單號開頭分組 → [{key,rule,amount}]
  var m=$('#jRound').val(), f=function(n){ return m==='round'?Math.round(n):(m==='floor'?Math.floor(n+1e-9):n); }, g={}, order=[];
  Object.keys(SEL).forEach(function(i){ var it=items[i], r=ruleFor(it.src_no), k=r?r.prefix:'', v=Number(it.amount)||0;
    if(String(it.src_type).toUpperCase()==='APA') return;   // 折讓單走 5204000，不分進貨科目
    var fx=procAcct(it); if(fx){ r=null; k='P:'+fx.code; }
    if(!g[k]){ g[k]={key:k,rule:r,fixed:fx||null,pos:0,neg:0}; order.push(k); } if(v>=0) g[k].pos+=v; else g[k].neg+=-v; });
  var out=order.map(function(k){ var x=g[k]; x.amount=f(Math.round(x.pos*100)/100)-f(Math.round(x.neg*100)/100); return x; });
  var diff=Math.round((selNet()-out.reduce(function(a,x){ return a+x.amount; },0))*100)/100;
  if(Math.abs(diff)>0.001 && out.length){ var mi=0; out.forEach(function(x,i){ if(Math.abs(x.amount)>Math.abs(out[mi].amount)) mi=i; }); out[mi].amount=Math.round((out[mi].amount+diff)*100)/100; }
  return out;
}
function expAcct(x){ if(x.fixed) return x.fixed; if(!x.rule) return ACFG.ap_exp||{code:'',name:''}; var a=x.rule.accounts, c=EXPSEL[x.key]; return a.filter(function(y){ return y.code===c; })[0]||a[0]; }
function renderExp(){
  if($('#vSide').val()!=='ap'){
    var nRet=Object.keys(SEL).filter(function(i){ return (Number(items[i].amount)||0)<0; }).length;
    if(nRet>1) $('#jExp').show().html('<div style="margin:4px 0 8px;"><b>銷貨退回分錄</b>：<select id="jRetMode" style="width:auto;"><option value="merge"'+(RETMODE==='merge'?' selected':'')+'>合併（一列，摘要列出 IR 單號）</option><option value="split"'+(RETMODE==='split'?' selected':'')+'>每個 IR 單號分開顯示（同一 IR 單號合併一列，摘要寫 IR 單號）</option></select><span style="color:#8a6d45;margin-left:6px;">本次 '+nRet+' 筆退貨</span></div>');
    else $('#jExp').hide().empty();
    return; }
  if(APMODE===null) APMODE=apInvCount()>1?'split':'merge';
  var h='<div style="margin:4px 0 8px;"><b>應付分錄</b>：<select id="jApMode" style="width:auto;"><option value="split"'+(APMODE==='split'?' selected':'')+'>依廠商發票分開（每張發票各自的進貨、進項稅額、應付帳款）</option><option value="merge"'+(APMODE==='merge'?' selected':'')+'>全部合併加總（一組進貨／進項稅額／應付帳款）</option></select>'
    +(apInvCount()?'<span style="color:#8a6d45;margin-left:6px;">本次涉及 '+apInvCount()+' 張發票</span>':'')+'</div>';
  var nApa=Object.keys(SEL).filter(function(i){ return String(items[i].src_type).toUpperCase()==='APA'; }).length;
  if(nApa) h+='<div style="margin:4px 0 8px;"><b>折讓分錄</b>：<select id="jApaMode" style="width:auto;"><option value="merge"'+(APAMODE==='merge'?' selected':'')+'>合併（全部折讓單一組：進貨折讓 5204000、折讓稅額）</option><option value="split"'+(APAMODE==='split'?' selected':'')+'>分開（每張折讓單各自一組，摘要寫折讓單號）</option></select><span style="color:#8a6d45;margin-left:6px;">本次 '+nApa+' 張折讓單</span></div>';
  // 免稅（不計進項稅額）：代購、廠商沒開發票稅額的明細取消「計稅」
  var tk=Object.keys(SEL);
  if(tk.length){
    h+='<div style="margin:4px 0 8px;"><b>進項稅額計稅</b>：勾選的明細才計 5% 進項稅額，代購或廠商沒開稅額的請取消勾選。<div style="max-height:130px;overflow:auto;margin-top:4px;">'
      +tk.map(function(i){ var it=items[i]; return '<label style="display:block;cursor:pointer;margin:1px 0;"><input type="checkbox" class="jtax" data-i="'+i+'"'+(isTaxFree(it)?'':' checked')+'> 計稅　'
        +esc(it.src_no||'')+'　'+esc(String(it.spec||'').slice(0,28))+'　<span style="color:#8a6d45;">'+nf2(it.amount)+'</span></label>'; }).join('')+'</div></div>';
  }
  expGroups().forEach(function(x){ if(!x.rule || x.rule.accounts.length<2) return;
    h+='<div style="margin:4px 0;">單號「'+esc(x.key)+'」開頭的明細，進貨會計科目：<select class="jexp" data-k="'+esc(x.key)+'" style="width:auto;">'
      +x.rule.accounts.map(function(a){ return '<option value="'+esc(a.code)+'"'+(expAcct(x).code===a.code?' selected':'')+'>'+esc(a.code+' '+a.name)+'</option>'; }).join('')+'</select></div>'; });
  $('#jExp').html(h).toggle(!!h);
}
$(document).on('change','.jexp',function(){ EXPSEL[$(this).data('k')]=this.value; journalRender(); });
$(document).on('change','.jtax',function(){ TAXFREE[itKey(items[+$(this).data('i')])]=this.checked?0:1; journalRender(); });
/* 應付自動分錄（與後端 acc_vch_ap_build 同一規則）：merge 合併一組；split 依廠商發票號碼各一組；折讓單貸 5204000 與進項稅額 */
var APMODE=null, APAMODE='merge', RETMODE='merge';
$(document).on('change','#jApaMode',function(){ APAMODE=this.value; journalRender(); });
$(document).on('change','#jRetMode',function(){ RETMODE=this.value; AOVR={}; journalRender(); });
/* 銷貨退回分錄（與後端 acc_vch_ret_fix／acc_vch_ret_rows 同一規則）：合併＝一列、摘要列 IR 單號；分開＝每筆退貨各一列 */
function retFix(rets,ff,retRf){ if(!rets.length) return []; var ag={}, ao=[]; rets.forEach(function(r){ var k=String(r.no); if(!ag[k]){ ag[k]={no:k,amt:0}; ao.push(ag[k]); } ag[k].amt+=r.amt; }); rets=ao; var sum=0, mi=0; rets.forEach(function(r,i){ r.amt=ff(Math.round(r.amt*100)/100); sum+=r.amt; if(r.amt>rets[mi].amt) mi=i; });
  var d=Math.round((retRf-sum)*100)/100; if(Math.abs(d)>0.001) rets[mi].amt=Math.round((rets[mi].amt+d)*100)/100; return rets; }
function retRows(A,ret,rets,fallback){
  if(ret<=0.004) return [];
  var mk=function(amt,memo){ return {code:A('ar_ret').code,name:A('ar_ret').name,side:'D',amount:amt,memo:memo}; };
  if(RETMODE==='split' && rets.length>1) return rets.map(function(r){ return mk(r.amt,r.no||fallback); });
  var seen={}, nos=[]; rets.forEach(function(r){ if(r.no && !seen[r.no]){ seen[r.no]=1; nos.push(r.no); } });
  return [mk(ret,nos.length?nos.join('、').slice(0,100):fallback)]; }
function apInvCount(){ var m={}; Object.keys(SEL).forEach(function(i){ var v=$.trim(items[i].invoice_no||'').toUpperCase(); if(v) m[v]=1; }); return Object.keys(m).length; }
function apBuild(){
  var mode=APMODE||'merge', rate=TAXR, L=[], rm=$('#jRound').val(), f=function(n){ return rm==='round'?Math.round(n):(rm==='floor'?Math.floor(n+1e-9):n); };
  var groups={}, order=[], payTot=0, apaIts=[];
  Object.keys(SEL).forEach(function(i){ var it=items[i]; if(String(it.src_type).toUpperCase()==='APA'){ apaIts.push(it); return; }   // 折讓單另依「折讓分錄」設定合併或分開
    var inv=(mode==='split')?$.trim(it.invoice_no||'').toUpperCase():''; if(!groups[inv]){ groups[inv]=[]; order.push(inv); } groups[inv].push(it); });
  if(order.length>1 && order.indexOf('')>=0) order=order.filter(function(x){ return x!==''; }).concat(['']);
  // 對帳單登錄的發票金額（每張都在本次勾選內）：分錄直接依發票未稅／稅額，不依明細歸屬（與後端同一規則）
  var useV=false, vk=Object.keys(VINVG||{});
  if(mode==='split' && vk.length>1){ useV=vk.every(function(n){ return order.indexOf(n)>=0; }) && order.every(function(n){ return n!=='' && VINVG[n]!==undefined && groups[n].every(function(it){ return String(it.src_type).toUpperCase()!=='APA'; }); }); }
  var exNet=0, exTax=0; JX.forEach(function(x){ var v=x.side==='D'?x.amount:-x.amount; exNet+=v; if(x.tax) exTax+=v; });
  order.forEach(function(inv,gi){
    var its=groups[inv], memo=(mode==='split'&&inv)?('發票 '+inv):'', g={}, go=[], posAll=0, negAll=0, tb=0, sumA=0, sumTA=0, nos=[];
    its.forEach(function(it){ var v=Number(it.amount)||0;
      if(String(it.src_type).toUpperCase()==='APA'){ sumA+=Math.abs(v); if(!isTaxFree(it)) sumTA+=Number(it.apa_tax)||0; nos.push(it.src_no); return; }   // 折讓單取消「計稅」＝不記折讓稅額
      var r=ruleFor(it.src_no), k=r?r.prefix:'', fx=procAcct(it); if(fx){ r=null; k='P:'+fx.code; } if(!g[k]){ g[k]={key:k,rule:r,fixed:fx||null,pos:0,neg:0}; go.push(k); }
      if(v>=0){ g[k].pos+=v; posAll+=v; } else { g[k].neg+=-v; negAll+=-v; }
      if(!isTaxFree(it)) tb+=v; });
    if(gi===0) tb+=exTax;
    var net=f(Math.round(posAll*100)/100)-f(Math.round(negAll*100)/100), eg=[], sumG=0, vTax=null;
    if(useV){ var gv=Number(VINVG[inv]); net=Math.round(gv/(1+rate)); vTax=Math.round((gv-net)*100)/100; }
    go.forEach(function(k){ var x=g[k]; x.amount=f(Math.round(x.pos*100)/100)-f(Math.round(x.neg*100)/100); eg.push(x); sumG+=x.amount; });
    var diff=Math.round((net-sumG)*100)/100;
    if(Math.abs(diff)>0.001 && eg.length){ var mi=0; eg.forEach(function(x,i){ if(Math.abs(x.amount)>Math.abs(eg[mi].amount)) mi=i; }); eg[mi].amount=Math.round((eg[mi].amount+diff)*100)/100; }
    var by={}, ord=[]; eg.forEach(function(x){ var a=expAcct(x); if(!by[a.code]){ by[a.code]={name:a.name,amt:0}; ord.push(a.code); } by[a.code].amt+=x.amount; });
    var neg=net<0, abs=Math.abs(net), tax=(vTax!==null)?vTax:Math.round(Math.max(0,neg?-tb:tb)*rate), A=function(k){ return ACFG[k]||{code:'',name:''}; };
    ord.forEach(function(c){ L.push({code:c,name:by[c].name,side:by[c].amt<0?'C':'D',amount:Math.round(Math.abs(by[c].amt)*100)/100,memo:memo}); });
    L.push({code:'5204000',name:'進貨折讓',side:'C',amount:Math.round(sumA*100)/100,memo:nos.join('、').slice(0,100)});
    L.push({code:A('ap_tax').code,name:A('ap_tax').name,side:neg?'C':'D',amount:tax,memo:memo});
    L.push({code:A('ap_tax').code,name:A('ap_tax').name,side:'C',amount:Math.round(sumTA*100)/100,memo:nos.length?('折讓稅額 '+nos.join('、').slice(0,80)):''});
    payTot+=(neg?-1:1)*(abs+tax)-sumA-sumTA+(gi===0?exNet:0);   // 應付帳款全部合併成一行
  });
  if(apaIts.length){
    var mkA=function(its,label){ var sA=0, sT=0; its.forEach(function(it){ sA+=Math.abs(Number(it.amount)||0); if(!isTaxFree(it)) sT+=Number(it.apa_tax)||0; });
      L.push({code:'5204000',name:'進貨折讓',side:'C',amount:Math.round(sA*100)/100,memo:label.slice(0,100)});
      L.push({code:(ACFG.ap_tax||{}).code||'',name:(ACFG.ap_tax||{}).name||'',side:'C',amount:Math.round(sT*100)/100,memo:'折讓稅額 '+label.slice(0,80)});
      payTot-=sA+sT; };
    if(APAMODE==='split') apaIts.forEach(function(it){ mkA([it],String(it.src_no||'')); });
    else mkA(apaIts,apaIts.map(function(it){ return it.src_no; }).join('、'));
  }
  L.push({code:(ACFG.ap_pay||{}).code||'',name:(ACFG.ap_pay||{}).name||'',side:payTot<0?'D':'C',amount:Math.round(Math.abs(payTot)*100)/100,memo:''});
  return L;
}
$(document).on('change','#jApMode',function(){ APMODE=this.value; journalRender(); });
function selParts(){
  var sh=0, rt=0; Object.keys(SEL).forEach(function(i){ var v=Number(items[i].amount)||0; if(v>=0) sh+=v; else rt+=-v; });
  sh=Math.round(sh*100)/100; rt=Math.round(rt*100)/100;
  var m=$('#jRound').val(), f=function(n){ return m==='round'?Math.round(n):(m==='floor'?Math.floor(n+1e-9):n); };
  return {ship:f(sh), ret:f(rt)};
}
function selNet(){ var p=selParts(); return Math.round((p.ship-p.ret)*100)/100; }
function autoLines(){
  var P=selParts(), net=selNet(), side=$('#vSide').val(), L=[];
  // 客戶折扣：（出貨－退貨）淨額 × 折扣%，借銷貨折讓 4103000（與後端 acc_vch_auto_lines 同一規則）
  var disc=(side==='ar' && DISCPCT>0 && net>0)?Math.round(net*DISCPCT/100):0;
  // 多張發票：每張發票各一筆應收帳款（與後端同一規則；各張淨額正負不一時退回單一列）
  var IG=null;
  if(side==='ar'){
    var gm={}, go=[], mf=$('#jRound').val(), ff=function(n){ return mf==='round'?Math.round(n):(mf==='floor'?Math.floor(n+1e-9):n); };
    Object.keys(SEL).forEach(function(i){ var it=items[i], iid=Number(it.invoice_id)||0, k=iid>0?('I'+iid):$.trim(it.invoice_no||''), v=Number(it.amount)||0, ok2=iid>0&&Number(it.inv_total)>0;
      if(!gm[k]){ gm[k]={inv:$.trim(it.invoice_no||''),ship:0,ret:0,rets:[],man:false,inv_tot:ok2?Math.round(Number(it.inv_total)):0,inv_tax:ok2?Math.round(Number(it.inv_tax)):0,inv_disc:ok2?Math.round(Number(it.inv_disc)||0):0}; go.push(k); } if(v>=0) gm[k].ship+=v; else { gm[k].ret+=-v; gm[k].rets.push({no:String(it.src_no||''),amt:-v}); } if(it.src_type==='MAN') gm[k].man=true; });
    var hasIT=go.some(function(k){ return gm[k].inv_tot>0; });
    if(go.filter(function(k){ return k!==''; }).length>1 || hasIT){
      var ok=true, sg=null, sd=0, sn=0, gl=[];
      go.forEach(function(k){ var g=gm[k]; g.ship=ff(Math.round(g.ship*100)/100); g.ret=ff(Math.round(g.ret*100)/100); g.rets=retFix(g.rets,ff,g.ret);
        var n=Math.round((g.ship-g.ret)*100)/100; g.disc=(DISCPCT>0&&n>0)?Math.round(n*DISCPCT/100):0; if(g.inv_tot>0) g.disc=g.inv_disc; sd+=g.disc;
        if(g.inv_tot>0){ sn+=g.inv_tot-g.inv_tax; gl.push(g); return; }
        sn+=n-g.disc;
        var s=(n-g.disc)<0; if(sg!==null&&sg!==s) ok=false; sg=s; gl.push(g); });
      if(ok){ IG=gl; disc=Math.round(sd*100)/100; net=Math.round(sn*100)/100; }
    }
  }
  if(!IG && disc>0) net=Math.round((net-disc)*100)/100;
  var abs=Math.abs(net), tax=Math.round(abs*TAXR), neg=net<0, exNet=0;
  if(side==='ap'){ var tb=taxBase();   // 進項稅額只算勾選「計稅」的明細；追加科目勾計稅者一併計入
    JX.forEach(function(x){ var v=x.side==='D'?x.amount:-x.amount; exNet+=v; if(x.tax) tb+=v; });
    tax=Math.round(Math.max(0,neg?-tb:tb)*TAXR); }
  var A=function(k){ return ACFG[k]||{code:'',name:''}; };
  if(side==='ar'){
    // 收入與退回分開列示、銷項稅額分兩行，應收帳款以含稅淨額入帳
    if(IG){
      IG.forEach(function(g){
        var st0=L.length, markMan=function(){ if(g.man) for(var q=st0;q<L.length;q++) L[q].man=1; };
        if(g.inv_tot>0){ var gm0=g.inv?('發票 '+g.inv):'';
          L.push({code:A('ar_recv').code,name:A('ar_recv').name,side:'D',amount:g.inv_tot,memo:gm0});
          retRows(A,g.ret,g.rets,gm0).forEach(function(x){ L.push(x); });
          L.push({code:'4103000',name:'銷貨折讓',side:'D',amount:g.disc,memo:g.disc>0?(String(Math.round(DISCPCT*1000)/1000)+'%折扣'):''});
          L.push({code:A('ar_tax').code,name:A('ar_tax').name,side:'C',amount:g.inv_tax,memo:gm0});
          L.push({code:A('ar_rev').code,name:A('ar_rev').name,side:'C',amount:Math.round((g.inv_tot+g.ret+g.disc-g.inv_tax)*100)/100,memo:gm0});
          markMan(); return; }
        var gn=Math.round((g.ship-g.ret-g.disc)*100)/100, gt=Math.round(Math.abs(gn)*TAXR), gm=g.inv?('發票 '+g.inv):'';
        L.push({code:A('ar_recv').code,name:A('ar_recv').name,side:gn<0?'C':'D',amount:Math.round((Math.abs(gn)+gt)*100)/100,memo:gm});
        retRows(A,g.ret,g.rets,gm).forEach(function(x){ L.push(x); });
        L.push({code:'4103000',name:'銷貨折讓',side:'D',amount:g.disc,memo:g.disc>0?(String(Math.round(DISCPCT*1000)/1000)+'%折扣'):''});
        L.push({code:A('ar_tax').code,name:A('ar_tax').name,side:gn<0?'D':'C',amount:gt,memo:gm});
        L.push({code:A('ar_rev').code,name:A('ar_rev').name,side:'C',amount:g.ship,memo:gm}); markMan(); });
    } else {
    L.push({code:A('ar_recv').code,name:A('ar_recv').name,side:neg?'C':'D',amount:Math.round((abs+tax)*100)/100});
    var mf2=$('#jRound').val(), ff2=function(n){ return mf2==='round'?Math.round(n):(mf2==='floor'?Math.floor(n+1e-9):n); }, rl0=[];
    Object.keys(SEL).forEach(function(i){ var v=Number(items[i].amount)||0; if(v<0) rl0.push({no:String(items[i].src_no||''),amt:-v}); });
    retRows(A,P.ret,retFix(rl0,ff2,P.ret),'').forEach(function(x){ L.push(x); });
    L.push({code:'4103000',name:'銷貨折讓',side:'D',amount:disc,memo:disc>0?(String(Math.round(DISCPCT*1000)/1000)+'%折扣'):''});
    L.push({code:A('ar_tax').code,name:A('ar_tax').name,side:neg?'D':'C',amount:tax});
    L.push({code:A('ar_rev').code,name:A('ar_rev').name,side:'C',amount:P.ship});
    }
  } else {
    L=apBuild();
  }
  L=L.filter(function(l){ return l.amount>0.004; });
  var recvIx=[]; if(side==='ar') L.forEach(function(l,i){ if(l.code===A('ar_recv').code&&l.side==='D') recvIx.push(i); });
  // 使用者手改的科目（以該列順序為鍵；借貸方向維持原分錄結構不變）
  L.forEach(function(l,i){ l.ai=i; l.sysmemo=l.memo||''; var o=AOVR[i];
    if(o && o.code && !(l.code==='4103000' && l.sysmemo)){ l.code=o.code; l.name=o.name; l.edited=1; }
    if(o && o.memo!=null){ l.memo=o.memo; }
    if(o && (o.side==='D'||o.side==='C') && !(l.code==='4103000' && l.sysmemo)){ if(o.side!==l.side) l.sideEdited=1; l.side=o.side; }
    if(o && Number(o.amt)>0){ l.amount=Math.round(Number(o.amt)*100)/100; l.amtEdited=1; }   // 所有自動帶出的列都可手改金額（借貸須自行平衡）
    if(o && o.del && !(l.code==='4103000' && l.sysmemo)) l.del=1; });
  recvIx=recvIx.filter(function(i){ return !L[i].del; });
  // 訂單預收自動沖抵（與後端同一規則）：應收帳款減少、借預收貨款 2251000
  if(side==='ar' && PP_AVAIL>0 && recvIx.length){
    var rt=0; recvIx.forEach(function(i){ rt+=L[i].amount; });
    var off=Math.round(Math.min(PP_AVAIL,rt)*100)/100, left=off;
    if(off>0.004){
      recvIx.forEach(function(i){ var t=Math.min(left,L[i].amount); L[i].amount=Math.round((L[i].amount-t)*100)/100; left=Math.round((left-t)*100)/100; });
      L=L.filter(function(l){ return l.amount>0.004; });
      L.push({code:'2251000',name:'預收貨款',side:'D',amount:off,memo:'沖預收 '+PP_NOS,ai:-1,sysmemo:'沖預收 '+PP_NOS,pp:1});
    }
  }
  // 發票上已扣除的預收：應收維持發票金額，銷貨收入加回、另借預收貨款（與後端同一規則）
  if(side==='ar' && PP_DED>0 && IG){
    var rvIx=-1; L.forEach(function(l,i){ if(rvIx<0 && !l.del && l.code===A('ar_rev').code && l.side==='C') rvIx=i; });
    if(rvIx>=0){
      L[rvIx].amount=Math.round((L[rvIx].amount+PP_DED)*100)/100;
      L.push({code:'2251000',name:'預收貨款',side:'D',amount:PP_DED,memo:'沖預收 '+PP_DNOS,ai:-1,sysmemo:'沖預收 '+PP_DNOS,pp:1});
    }
  }
  return L;
}
var jBalanced=false, AOVR={}, PP_AVAIL=0, PP_NOS='', PP_DED=0, PP_DNOS='';
/* 自動帶出的會計科目可直接手改：輸入代號或名稱，下方出現符合的科目清單可選；離開欄位時驗證必須在科目表內 */
$(document).on('change','.j-acode',function(){
  var ai=+$(this).data('ai'), v=$.trim(this.value), a=null, up=v.toUpperCase();
  if(v){
    a=ACCT.filter(function(x){ return x.code===v; })[0]
      || ACCT.filter(function(x){ return x.name===v; })[0]
      || (function(){ var m=ACCT.filter(function(x){ return (x.code+' '+x.name).toUpperCase().indexOf(up)>=0; }); return m.length===1?m[0]:null; })();
    if(!a){ toast('科目「'+esc(v)+'」不在科目表（或符合多筆），請從清單選擇或輸入完整科目代號', true); journalRender(); return; }
  }
  var old=AOVR[ai]||{}, keep=old.memo!=null?old.memo:null, ex={}; if(old.amt!=null) ex.amt=old.amt; if(old.del) ex.del=1; if(old.side) ex.side=old.side;
  if(!a){ delete AOVR[ai]; if(keep!=null||old.amt!=null||old.del||old.side) AOVR[ai]=$.extend({memo:keep},ex); } else AOVR[ai]=$.extend({code:a.code,name:a.name,memo:keep},ex);
  journalRender();
});
/* 無單據發票的分錄列：可改金額、可刪列（還原後回到系統帶出的金額）；借貸仍須平衡，可用「加入科目」補其他收入等 */
$(document).on('change','.j-aamt',function(){
  var ai=+$(this).data('ai'), v=parseFloat(String(this.value).replace(/,/g,''));
  if(!(v>0)){ toast('金額須大於 0（要拿掉這一列請按「刪除」）', true); journalRender(); return; }
  var prev=AOVR[ai]; var o=$.extend({},prev||{}); o.amt=Math.round(v*100)/100; AOVR[ai]=o;
  // 改完金額立即自動平衡：差額自動落在「應付／應收帳款」列（改的就是該列時，改落在對側金額最大的一列）
  var L=autoLines(), cur=null, d=0, c=0;
  L.forEach(function(l){ if(l.ai===ai) cur=l; });
  // 稅額連動：改的是未稅金額列（費用／折讓／銷貨），緊接其後同方向的稅額列（1281000 等）依稅率重算
  var taxCode=($('#vSide').val()==='ap'?(ACFG.ap_tax||{}).code:(ACFG.ar_tax||{}).code)||'';
  if(cur && taxCode && cur.code!==taxCode){
    var nx=null; L.forEach(function(l){ if(l.ai===ai+1) nx=l; });
    if(nx && nx.code===taxCode && String(nx.name||'').indexOf('稅額')>=0 && nx.side===cur.side && !nx.pp && !nx.del){
      var tv=Math.round(o.amt*TAXR*100)/100;
      if(tv>0.004){ var tt=$.extend({},AOVR[nx.ai]||{}); tt.amt=tv; AOVR[nx.ai]=tt; L=autoLines(); L.forEach(function(l){ if(l.ai===ai) cur=l; }); }
    }
  }
  JX.forEach(function(l){ if(l.side==='D') d+=l.amount; else c+=l.amount; });
  L.forEach(function(l){ if(l.del) return; if(l.side==='D') d+=l.amount; else c+=l.amount; });
  var diff=Math.round((d-c)*100)/100;
  if(Math.abs(diff)>=0.009 && cur){
    var payCode=($('#vSide').val()==='ap'?(ACFG.ap_pay||{}).code:(ACFG.ar_recv||{}).code)||'', tgt=null;
    L.forEach(function(l){ if(!l.pp && !l.del && l.ai!==ai && l.code===payCode && l.side!==cur.side) tgt=tgt||l; });
    if(!tgt || cur.code===payCode){ tgt=null; L.forEach(function(l){ if(!l.pp && !l.del && l.ai!==ai && l.side!==cur.side && (!tgt||l.amount>tgt.amount)) tgt=l; }); }
    if(tgt){
      var nv=Math.round((tgt.amount+(tgt.side==='C'?diff:-diff))*100)/100;
      if(nv>0.004){ var t=$.extend({},AOVR[tgt.ai]||{}); t.amt=nv; AOVR[tgt.ai]=t; toast('已自動調整「'+esc(tgt.name)+'」為 '+nf2(nv)+' 以維持借貸平衡'); }
    }
  }
  journalRender();
});
/* 自動帶出的分錄列可改借貸方向（改了之後借貸須自行平衡） */
$(document).on('change','.j-aside',function(){
  var ai=+$(this).data('ai'), o=AOVR[ai]||{}; o.side=this.value; AOVR[ai]=o; journalRender();
});
$(document).on('click','.j-adel',function(){ var ai=+$(this).data('ai'), o=AOVR[ai]||{}; o.del=1; AOVR[ai]=o; journalRender(); });
$(document).on('click','.j-aundo',function(){ var ai=+$(this).data('ai'), o=AOVR[ai]||{}; delete o.del; AOVR[ai]=o; journalRender(); });
/* 摘要：可手動補充；系統帶出的「?%折扣」不可刪除（被刪掉會自動補回） */
$(document).on('change','.j-amemo',function(){
  var ai=+$(this).data('ai'), sys=String($(this).data('sys')||''), v=$.trim(this.value);
  if(sys){ v=sys+(v?' '+v:''); }   // 輸入框只放補充文字，系統摘要固定在前
  var o=AOVR[ai]||{}; o.memo=v; AOVR[ai]=o;
  journalRender();
});
/* 點到會計科目欄自動全選，方便直接覆寫（mouseup 會取消選取，故延後到下一個 tick） */
$(document).on('focus click','.j-acode,.j-aamt',function(){ var el=this; setTimeout(function(){ if(document.activeElement===el) el.select(); },0); });
function signBoxes(signs, maker, canClear, canSign, id){
  var sg='', ks=Object.keys(SLOTS);
  ks.forEach(function(k){ var g=(signs||{})[k];
    sg+='<div style="flex:1;text-align:center;border-right:1px solid var(--a-line2);"><div style="background:var(--a-bg2);padding:3px;">'+esc(SLOTS[k])+'</div><div style="min-height:44px;padding:2px;">'
      +(g?'<b>'+esc(g.name)+'</b><div style="font-size:11.5px;color:#8a6d45;">'+dd(g.date)+'</div>'+(canClear?'<button class="btn-mini v-sign" data-mode="clear" data-slot="'+k+'" data-id="'+id+'">取消</button>':'')
        :(canSign?'<button class="btn-mini v-sign" data-mode="sign" data-slot="'+k+'" data-id="'+id+'" style="margin-top:8px;">簽章</button>':''))+'</div></div>'; });
  sg+='<div style="flex:1;text-align:center;"><div style="background:var(--a-bg2);padding:3px;">製單</div><div style="min-height:44px;line-height:44px;">'+esc(maker||'')+'</div></div>';
  return sg;
}
function journalRender(){
  var rows=autoLines().map(function(l){ return $.extend({auto:1},l); }).concat(JX.map(function(l,i){ return $.extend({auto:0,ix:i},l); }));
  var d=0,c=0,h='';
  rows.forEach(function(l){
    if(!l.del){ if(l.side==='D') d+=l.amount; else c+=l.amount; }
    var lock=((l.auto && l.code==='4103000' && l.sysmemo) || l.pp);   // 系統帶出的客戶折扣列：科目固定、「?%折扣」不可刪
    var sysM=l.auto?String(l.sysmemo||''):'';
    var sufM=sysM?String(l.memo||'').slice(sysM.length).replace(/^\s+/,''):'';
    var memoCell = sysM
      ? '<div style="display:flex;flex-wrap:wrap;gap:4px;align-items:center;min-width:0;"><span style="white-space:normal;word-break:break-all;max-width:100%;">'+esc(sysM)+' <span class="lk">🔒</span></span>'
        +(CAN_EDIT?'<input type="text" class="j-amemo" data-ai="'+l.ai+'" data-sys="'+esc(sysM)+'" maxlength="80" value="'+esc(sufM)+'" placeholder="補充文字" data-eg-skip style="flex:1 1 120px;min-width:0;box-sizing:border-box;">':esc(sufM))+'</div>'
      : l.auto
      ? (CAN_EDIT?'<input type="text" class="j-amemo" data-ai="'+l.ai+'" data-sys="'+esc(l.sysmemo||'')+'" maxlength="100" value="'+esc(l.memo||'')+'" data-eg-skip style="width:100%;box-sizing:border-box;">':esc(l.memo||''))
      : esc(l.memo||'');
    var amtIn=(l.auto&&!l.pp&&CAN_EDIT&&!l.del)?'<input type="text" class="j-aamt" data-ai="'+l.ai+'" value="'+esc(String(l.amount))+'" data-eg-skip title="可直接改金額（借貸須平衡，例如用來調整尾差；開立後留有修改紀錄）" style="width:96px;text-align:right;box-sizing:border-box;'+(l.amtEdited?'background:#FFF3D1;':'')+'">':null;
    h+='<tr'+(l.del?' style="opacity:.45;text-decoration:line-through;"':'')+'><td>'+(l.auto&&CAN_EDIT&&!lock&&!l.del?'<input type="text" class="j-acode" list="dlAcct" data-ai="'+l.ai+'" value="'+esc(l.code)+'" maxlength="40" autocomplete="off" data-eg-skip title="可直接改：輸入科目代號或名稱，從清單選擇" style="width:100%;box-sizing:border-box;'+(l.edited?'background:#FFF3D1;':'')+'">':esc(l.code))+'</td><td class="l" style="'+(l.side==='C'?'padding-left:26px;':'')+'">'+esc(l.name)+(lock?' <span class="lk">🔒</span>':'')+(l.auto?((CAN_EDIT&&!lock&&!l.pp&&!l.del)?' <select class="j-aside" data-ai="'+l.ai+'" data-eg-skip title="借貸方向，可更改（改了須自行維持借貸平衡）" style="font-size:12px;'+(l.sideEdited?'background:#FFF3D1;':'')+'"><option value="D"'+(l.side==='D'?' selected':'')+'>借</option><option value="C"'+(l.side==='C'?' selected':'')+'>貸</option></select>':''):' <span class="lk">（追加）</span> <select class="jxside" data-i="'+l.ix+'" title="借貸方向，可更改" style="font-size:12px;"><option value="D"'+(l.side==='D'?' selected':'')+'>借</option><option value="C"'+(l.side==='C'?' selected':'')+'>貸</option></select>'+($('#vSide').val()==='ap'?' <label style="font-weight:400;cursor:pointer;white-space:nowrap;"><input type="checkbox" class="jxtax" data-i="'+l.ix+'"'+(l.tax?' checked':'')+'> 計稅</label>':''))+'</td>'
      +'<td>'+memoCell+'</td>'
      +'<td class="r">'+(l.side==='D'?(amtIn||nf2(l.amount)):'')+'</td><td class="r">'+(l.side==='C'?(amtIn||nf2(l.amount)):'')+'</td>'
      +'<td>'+(l.auto?(CAN_EDIT&&!lock?(l.del?'<button class="btn-mini j-aundo" data-ai="'+l.ai+'">還原</button>':'<button class="btn-mini j-adel" data-ai="'+l.ai+'" title="刪除這一列自動帶入的分錄（借貸須自行平衡）">刪除</button>'):''):'<button class="btn-mini j-del" data-i="'+l.ix+'">移除</button>')+'</td></tr>';
  });
  $('#jBody').html(h); d=Math.round(d*100)/100; c=Math.round(c*100)/100;
  $('#jDsum').text(nf2(d)); $('#jCsum').text(nf2(c));
  jBalanced=Math.abs(d-c)<0.009;
  $('#jBal').html(jBalanced?'<span style="color:#5C7A2E;">✓ 平衡</span>':'<span style="color:#DD5138;">不平衡</span>');
  $('#btnJConfirm').prop('disabled', !jBalanced);
  $('#vSigns').html(signBoxes({}, ME, false, false, 0));
}
$('#jRound').on('change',function(){ journalRender(); });
$('#jCode').on('input change',function(){
  var code=$.trim(this.value), a=ACCT.filter(function(x){ return x.code===code; })[0];
  $('#jName').val(a?a.name:'');
  var sd=sideOfCode(code); if(sd) $('#jSide').val(sd);
});
$('#btnJAdd').on('click',function(){
  var code=$.trim($('#jCode').val()), name=$.trim($('#jName').val()), amt=parseFloat(String($('#jAmt').val()).replace(/,/g,''));
  var e='';
  if(!/^\d{4,10}$/.test(code)) e='科目代號須為 4~10 位數字';
  else if(!(amt>0)) e='金額須大於 0';
  else { var a=ACCT.filter(function(x){ return x.code===code; })[0]; if(!a) e='科目 '+code+' 不在科目表，請先到科目表新增'; else name=a.name; }
  $('#jErr').text(e); if(e) return;
  JX.push({code:code,name:name,side:$('#jSide').val(),amount:Math.round(amt*100)/100,memo:$.trim($('#jMemo').val())});
  $('#jCode,#jName,#jAmt,#jMemo').val(''); $('#jSide').val('D'); journalRender();
});
$('#jCode,#jAmt,#jMemo').on('keydown',function(e){ if(e.key==='Enter'){ e.preventDefault(); e.stopPropagation(); if(this.id==='jCode'){ $('#jAmt').focus().select(); return; } if(this.id==='jAmt'){ $('#jMemo').focus().select(); return; } $('#btnJAdd').trigger('click'); if(!$('#jErr').text()) $('#jCode').focus(); } });
$(document).on('change','.jxtax',function(){ var x=JX[+$(this).data('i')]; if(x){ x.tax=this.checked?1:0; journalRender(); } });
$(document).on('change','.jxside',function(){ var x=JX[+$(this).data('i')]; if(x){ x.side=this.value; journalRender(); } });
$(document).on('click','.j-del',function(){ JX.splice(+$(this).data('i'),1); journalRender(); });
var CATS=[];
function catOpts(sel){ var h=''; CATS.forEach(function(c){ h+='<option value="'+esc(c.code)+'"'+(c.code===sel?' selected':'')+'>'+esc(c.code+' '+c.name)+'</option>'; }); return h; }
var IN='style="width:100%;box-sizing:border-box;"';
function acRow(a){
  var sd=a.side||sideOfCode(a.code), on=(a.active===undefined||Number(a.active)), dis=CAN_ADMIN?'':' disabled', cat=a.category||String(a.code).substr(0,2);
  var delc=CAN_ADMIN?('<td>'+(Number(a.used)?'<span style="color:#8a6d45;font-size:12px;" title="已有傳票使用，只能取消啟用">使用中</span>':'<input type="checkbox" class="al-del" title="刪除">')+'</td>'):'';
  return '<tr><td>'+esc(a.code)+'<input type="hidden" class="al-code" value="'+esc(a.code)+'"></td><td><input type="text" class="al-name" maxlength="60" value="'+esc(a.name)+'" '+IN+dis+'></td>'
    +'<td><select class="al-cat" '+IN+dis+'>'+catOpts(cat)+'</select></td><td style="text-align:center;">'+(sd==='D'?'借':(sd==='C'?'貸':'<span style="color:#8a6d45;">自選</span>'))+'</td>'
    +'<td><input type="text" class="al-sum" maxlength="200" value="'+esc(a.summary||'')+'" '+IN+dis+'></td><td><input type="text" class="al-note" maxlength="200" value="'+esc(a.note||'')+'" '+IN+dis+'></td>'
    +'<td><input type="text" class="al-par" maxlength="10" value="'+esc(a.parent_code||'')+'" '+IN+dis+'></td><td style="text-align:center;"><input type="checkbox" class="al-on"'+(on?' checked':'')+dis+'></td>'+delc+'</tr>';
}
/* 由「會計設定」頁連過來：?open=acct／coacct 自動開啟對應設定視窗 */
setTimeout(function(){ var m2=/[?&]vch=(\d+)/.exec(location.search); if(m2) $('<button class="v-open" data-id="'+m2[1]+'">').appendTo('body').hide().click().remove(); },900);
setTimeout(function(){ var m=/[?&]open=(acct|coacct)/.exec(location.search); if(m) $(m[1]==='acct'?'#btnAcctCfg':'#btnCoAcct').click(); },900);
/* 本公司入帳帳戶 */
var CO=[];
function coRow(a){
  var id=a.acct_id||0, ro=CAN_ADMIN?'':' disabled';
  var f=function(k,w,ph){ return '<td><input type="text" class="co-'+k+'" value="'+esc(a[k]||'')+'" style="width:'+w+';"'+ro+(ph?' placeholder="'+ph+'"':'')+' data-eg-skip></td>'; };
  return '<tr data-id="'+id+'">'+f('code','86px')+f('name','100%')+f('bank','100%')+f('account_no','100%')
    +'<td><input type="text" class="co-gl" list="dlAcct" value="'+esc(a.gl_code||'1102000')+'" style="width:100px;"'+ro+' data-eg-skip></td>'+f('note','100%')
    +'<td><input type="radio" name="coDef" class="co-def"'+(Number(a.is_default)?' checked':'')+ro+'></td>'
    +'<td><input type="checkbox" class="co-act"'+((id===0||Number(a.active))?' checked':'')+ro+'></td>'
    +'<td>'+(CAN_ADMIN?'<button class="btn-mini co-save">儲存</button>'+(id?' <button class="btn-mini co-del">刪除</button>':''):'')+'</td></tr>';
}
function coRender(){ $('#coBody').html(CO.map(coRow).join('')+(CAN_ADMIN?coRow({acct_id:0,gl_code:'1102000'}):'')); }
$('#btnCoAcct').on('click',function(){
  $('#coBody').html('<tr><td colspan="9" style="padding:14px;color:#8a6d45;">載入中…</td></tr>'); openMask('mkCoAcct');
  $.getJSON(API,{action:'rcpt_accts',all:1},function(r){ if(!r.ok){ toast(esc(r.error||'載入失敗'),true); return; } CO=r.accts||[]; coRender(); });
});
$(document).on('click','.co-save',function(){
  var $r=$(this).closest('tr'), d={acct_id:Number($r.data('id'))||0, code:$.trim($r.find('.co-code').val()), name:$.trim($r.find('.co-name').val()),
    bank:$.trim($r.find('.co-bank').val()), account_no:$.trim($r.find('.co-account_no').val()), gl_code:$.trim($r.find('.co-gl').val()),
    note:$.trim($r.find('.co-note').val()), is_default:$r.find('.co-def').is(':checked')?1:0, active:$r.find('.co-act').is(':checked')?1:0};
  if(!d.code){ toast('請填設定編號',true); return; } if(!d.name){ toast('請填名稱',true); return; } if(!d.account_no){ toast('請填帳號',true); return; }
  if(!/^\d{4,10}$/.test(d.gl_code)){ toast('對應科目代號須為 4~10 位數字',true); return; }
  $.post(API+'?action=rcpt_acct_save',{csrf:CSRF,data:JSON.stringify(d)},function(r){
    if(!r.ok){ toast(esc(r.error||'儲存失敗'),true); return; } toast('已儲存'); CO=r.accts||[]; coRender();
  },'json').fail(function(x){ var m='儲存失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m),true); });
});
$(document).on('click','.co-del',function(){
  if(!confirm('確定刪除這個帳戶？（已被收款單使用的只能改為停用）')) return;
  $.post(API+'?action=rcpt_acct_del',{csrf:CSRF,acct_id:$(this).closest('tr').data('id')},function(r){
    if(!r.ok){ toast(esc(r.error||'刪除失敗'),true); return; } toast('已刪除'); CO=r.accts||[]; coRender();
  },'json').fail(function(x){ var m='刪除失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m),true); });
});
$('#btnAcctCfg').on('click',function(){
  $.getJSON(API,{action:'vch_accounts'},function(r){
    var dis=CAN_ADMIN?'':' disabled'; CATS=r.categories||[];
    var h='<div style="font-weight:700;margin-bottom:4px;">① 預設會計科目（開傳票時自動帶出）'+(CAN_ADMIN?'':'<span style="font-weight:400;color:#8a6d45;font-size:12.5px;">　僅會計管理員可修改</span>')+'</div>'
      +'<table class="a-t"><thead><tr><th>用途</th><th>科目代號</th><th>科目名稱</th></tr></thead><tbody>';
    var L=r.labels||{}; Object.keys(L).forEach(function(k){ var c=(r.cfg||{})[k]||{};
      h+='<tr><td class="l">'+esc(L[k])+'</td><td><input type="text" class="ac-code" data-k="'+k+'" maxlength="10" value="'+esc(c.code||'')+'" style="width:100px;"'+dis+'></td><td><input type="text" class="ac-name" data-k="'+k+'" maxlength="40" value="'+esc(c.name||'')+'" style="width:150px;"'+dis+'></td></tr>'; });
    h+='</tbody></table><div class="a-hint" style="margin:4px 0 12px;">借貸方向固定：應收＝應收帳款借／銷項稅額、銷貨收入貸；應付＝進貨／加工費、進項稅額借／應付帳款貸。</div>';
    h+='<div style="font-weight:700;margin-bottom:4px;">② 科目表（追加科目時可選；新增科目代號＋名稱後按「儲存科目表」）'+(CAN_ADMIN?'':'<span style="font-weight:400;color:#8a6d45;font-size:12.5px;">　唯讀，僅會計管理員可修改</span>')+'</div>'
      +'<table class="a-t" style="table-layout:fixed;width:100%;"><colgroup><col style="width:90px;"><col style="width:170px;"><col style="width:190px;"><col style="width:48px;"><col><col><col style="width:95px;"><col style="width:48px;">'+(CAN_ADMIN?'<col style="width:60px;">':'')+'</colgroup><thead><tr><th>科目代號</th><th>科目名稱</th><th>類別</th><th>借貸</th><th>摘要</th><th>備註</th><th>所屬科目</th><th>啟用</th>'+(CAN_ADMIN?'<th>刪除</th>':'')+'</tr></thead><tbody id="acListBody">';
    (r.all_accounts||[]).forEach(function(a){ h+=acRow(a); });
    h+='</tbody></table>'+(!CAN_ADMIN?'':'<div class="a-bar" style="margin-top:6px;"><input type="text" id="alNewCode" maxlength="10" placeholder="新科目代號" style="width:110px;" autocomplete="off"><input type="text" id="alNewName" maxlength="60" placeholder="新科目名稱" style="width:200px;" autocomplete="off"><button id="btnAlAdd"><i class="fa fa-plus"></i> 加入科目表</button><span id="alErr" style="color:#DD5138;font-size:12.5px;"></span></div>');
    h+='<div style="font-weight:700;margin:14px 0 4px;">③ 科目分類（前兩碼；1~3 開頭＝資產負債表、4~9 開頭＝損益表，之後報表依此彙總。改完按下方「儲存科目表」一併存）</div>'
      +'<table class="a-t" style="table-layout:fixed;width:100%;"><colgroup><col style="width:90px;"><col style="width:300px;"><col><col style="width:70px;">'+(CAN_ADMIN?'<col style="width:60px;">':'')+'</colgroup><thead><tr><th>分類代號</th><th>分類名稱</th><th>備註</th><th>科目數</th>'+(CAN_ADMIN?'<th>刪除</th>':'')+'</tr></thead><tbody id="catBody">';
    (r.categories||[]).forEach(function(c){ h+=catRow(c); });
    h+='</tbody></table>'+(!CAN_ADMIN?'':'<div class="a-bar" style="margin-top:6px;"><input type="text" id="catNewCode" maxlength="2" placeholder="2位代號" style="width:80px;" autocomplete="off"><input type="text" id="catNewName" maxlength="60" placeholder="新分類名稱" style="width:200px;" autocomplete="off"><button id="btnCatAdd"><i class="fa fa-plus"></i> 加入分類</button><span id="catErr" style="color:#DD5138;font-size:12.5px;"></span></div>');
    PRULES=r.prefix_rules||[];
    h+='<div style="font-weight:700;margin:14px 0 4px;">④ 應付：單號開頭對應進貨會計科目'+(CAN_ADMIN?'':'<span style="font-weight:400;color:#8a6d45;font-size:12.5px;">　僅會計管理員可修改</span>')+'</div>'
      +'<div class="a-hint" style="margin-bottom:4px;">明細單號以「單號開頭」起頭時，傳票的進貨借方科目改用這裡設定的科目；設多個科目時，確認傳票時可下拉選擇（第一個為預設）。沒有符合的單號開頭，仍用上方「應付：進貨」。每行一個科目：代號 名稱（名稱可省略，會從科目表帶入）。</div>'
      +'<table class="a-t"><thead><tr><th style="width:110px;">單號開頭</th><th>會計科目（一行一個）</th>'+(CAN_ADMIN?'<th style="width:60px;">刪除</th>':'')+'</tr></thead><tbody id="prBody">';
    PRULES.forEach(function(x){ h+=prRow(x); });
    h+='</tbody></table>'+(CAN_ADMIN?'<div class="a-bar" style="margin-top:6px;"><button id="btnPrAdd"><i class="fa fa-plus"></i> 新增單號開頭</button></div>':'');
    PBIND=r.proc_bind||[]; PLISTS=r.proc_lists||{types:[],procs:[]};
    h+=pbSection(r.all_accounts||[]);
    $('#acctBody').html(h); openMask('mkAcct'); acSnapNow();
  });
});
var PLISTS={types:[],procs:[]};
/* ⑤ 加工費科目（類別 54）綁定製程大類／小類；可設一個「剩餘製程」科目，沒綁定的製程都歸它。
   同一個大類／小類可同時出現在多個科目（複合製程），傳票取清單中最前面的科目；小類優先於大類 */
function pbChip(kind,id){
  var n=(kind==='t'?PLISTS.types.filter(function(t){ return Number(t.id)===Number(id); })[0]:PLISTS.procs.filter(function(p){ return Number(p.no)===Number(id); })[0]);
  var nm=n?(kind==='t'?n.name:(n.no+' '+(n.name||''))):('#'+id);
  return '<span class="pb-chip" data-k="'+kind+'" data-id="'+id+'" style="display:inline-block;margin:2px 4px 2px 0;padding:2px 4px 2px 8px;border-radius:11px;background:'+(kind==='t'?'#F0A24B':'#F7E0BD')+';color:#5a3a12;white-space:normal;max-width:100%;box-sizing:border-box;word-break:break-all;">'+(kind==='t'?'大類 ':'小類 ')+esc(nm)+(CAN_ADMIN?' <a href="javascript:;" class="pb-x" style="color:#5a3a12;text-decoration:none;font-weight:700;padding:0 4px;">×</a>':'')+'</span>';
}
function pbSection(accts){
  var dis=CAN_ADMIN?'':' disabled', A=accts.filter(function(a){ return String(a.category||String(a.code).substr(0,2))==='54' && Number(a.active)!==0; });
  var h='<div style="font-weight:700;margin:14px 0 4px;">⑤ 加工費科目（類別 54）對應製程'+(CAN_ADMIN?'':'<span style="font-weight:400;color:#8a6d45;font-size:12.5px;">　僅會計管理員可修改</span>')+'</div>'
   +'<div class="a-hint" style="margin-bottom:4px;">傳票遇到加工移轉單（J 單號）時，依該單的製程自動選借方科目：<b>製程小類</b>優先，其次<b>製程大類</b>，都沒綁的歸<b>剩餘製程</b>科目（只能設一個）。在「新增」欄打字篩選或直接下拉選取，已設定的項目顯示在該科目上方，點 × 移除。同一個項目可綁在多個科目（複合製程），傳票只帶入<b>科目編號最小</b>的那一個；不綁定的科目仍可手動追加。</div>'

   +'<table class="a-t" style="table-layout:fixed;width:100%;"><colgroup><col style="width:170px;"><col><col style="width:70px;"></colgroup><thead><tr><th>科目</th><th>已設定的製程（大類／小類）＋新增</th><th>剩餘製程</th></tr></thead><tbody id="pbBody">';
  A.forEach(function(a){ var b=(PBIND.filter(function(x){ return x.code===a.code; })[0])||{types:[],procs:[],rest:0};
    h+='<tr class="pb-row" data-code="'+esc(a.code)+'"><td class="l">'+esc(a.code+' '+a.name)+'</td><td style="text-align:left;white-space:normal;overflow:hidden;"><div class="pb-chips" style="white-space:normal;word-break:break-all;max-width:100%;">'
      +(b.types||[]).map(function(i){ return pbChip('t',i); }).join('')+(b.procs||[]).map(function(i){ return pbChip('p',i); }).join('')+'</div>'
      +(CAN_ADMIN?'<input type="text" class="pb-add" placeholder="點一下選製程，或打字篩選（可連續點選多個）" autocomplete="off" style="width:100%;margin-top:3px;">':'')+'</td>'
      +'<td style="text-align:center;"><input type="checkbox" class="pb-r"'+(Number(b.rest)?' checked':'')+dis+'></td></tr>'; });
  if(!A.length) h+='<tr><td colspan="3" style="color:#8a6d45;">科目表裡還沒有類別 54 的科目</td></tr>';
  h+='</tbody></table>'+(CAN_ADMIN?'<div class="a-bar" style="margin-top:6px;"></div>':'');
  return h;
}
$(document).on('change','.pb-r',function(){ if(this.checked) $('.pb-r').not(this).prop('checked',false); });   // 剩餘製程只能一個科目
$(document).on('click','.pb-x',function(){ $(this).closest('.pb-chip').remove(); });
function prRow(x){
  var dis=CAN_ADMIN?'':' disabled', t=(x.accounts||[]).map(function(a){ return a.code+' '+a.name; }).join('\n');
  return '<tr class="pr-row"><td><input type="text" class="pr-pf" maxlength="10" value="'+esc(x.prefix||'')+'" style="width:90px;"'+dis+'></td>'
    +'<td><textarea class="pr-acc" rows="2" style="width:100%;" list="dlAcct"'+dis+'>'+esc(t)+'</textarea></td>'+(CAN_ADMIN?'<td style="text-align:center;"><input type="checkbox" class="pr-del"></td>':'')+'</tr>';
}
$(document).on('click','#btnPrAdd',function(){ $('#prBody').append(prRow({prefix:'',accounts:[]})); });
function catRow(c){
  var dis=CAN_ADMIN?'':' disabled';
  return '<tr data-code="'+esc(c.code)+'"><td>'+esc(c.code)+'</td><td><input type="text" class="ct-name" maxlength="60" value="'+esc(c.name)+'" '+IN+dis+'></td><td><input type="text" class="ct-note" maxlength="200" value="'+esc(c.note||'')+'" '+IN+dis+'></td><td style="text-align:center;">'+(c.n||0)+'</td>'
    +(CAN_ADMIN?'<td style="text-align:center;">'+((c.n||0)?'<span style="color:#8a6d45;font-size:12px;">使用中</span>':'<input type="checkbox" class="ct-del">')+'</td>':'')+'</tr>';
}
$(document).on('click','#btnCatAdd',function(){
  var c=$.trim($('#catNewCode').val()), n=$.trim($('#catNewName').val()), e='';
  if(!/^\d{2}$/.test(c)) e='分類代號須為 2 位數字'; else if(!n) e='請填分類名稱';
  else if($('#catBody tr[data-code='+c+']').length) e='分類 '+c+' 已存在';
  $('#catErr').text(e); if(e) return;
  $('#catBody').append(catRow({code:c,name:n,note:'',n:0})); CATS.push({code:c,name:n}); $('.al-cat').append('<option value="'+esc(c)+'">'+esc(c+' '+n)+'</option>'); $('#catNewCode,#catNewName').val('');
});
$(document).on('click','#btnAlAdd',function(){
  var c=$.trim($('#alNewCode').val()), n=$.trim($('#alNewName').val()), e='';
  if(!/^\d{4,10}$/.test(c)) e='科目代號須為 4~10 位數字'; else if(!n) e='請填科目名稱';
  else if($('.al-code').filter(function(){ return this.value===c; }).length) e='科目 '+c+' 已在科目表';
  $('#alErr').text(e); if(e) return;
  $('#acListBody').append(acRow({code:c,name:n}));
  $('#alNewCode,#alNewName').val('');
});
/* ── 預設會計科目彈窗：一顆「儲存」，只送有變動的區塊（科目表→預設科目→單號對應→製程對應） ── */
function acCollect(){
  var cfg={}; $('.ac-code').each(function(){ var k=$(this).data('k'); cfg[k]={code:$.trim(this.value), name:$.trim($('.ac-name[data-k='+k+']').val())}; });
  var rows=[], delA=[]; $('#acListBody tr').each(function(){ var $t=$(this); if($t.find('.al-del').is(':checked')){ delA.push(String($t.find('.al-code').val())); return; } rows.push({code:$t.find('.al-code').val(), category:$t.find('.al-cat').val(), name:$.trim($t.find('.al-name').val()), summary:$.trim($t.find('.al-sum').val()), note:$.trim($t.find('.al-note').val()), parent_code:$.trim($t.find('.al-par').val()), active:$t.find('.al-on').is(':checked')?1:0}); });
  var cats=[], del=[]; $('#catBody tr').each(function(){ var $t=$(this), c=$t.data('code'); if($t.find('.ct-del').is(':checked')) del.push(String(c)); else cats.push({code:String(c), name:$.trim($t.find('.ct-name').val()), note:$.trim($t.find('.ct-note').val())}); });
  var rules=[]; $('#prBody .pr-row').each(function(){ var $t=$(this); if($t.find('.pr-del').is(':checked')) return;
    var accs=[]; String($t.find('.pr-acc').val()).split(/\n/).forEach(function(ln){ ln=$.trim(ln); if(!ln) return; var m=ln.match(/^(\d+)\s*(.*)$/); accs.push(m?{code:m[1],name:m[2]}:{code:ln,name:''}); });
    rules.push({prefix:$.trim($t.find('.pr-pf').val()), accounts:accs}); });
  var pb=[]; $('#pbBody .pb-row').each(function(){ var $t=$(this), ty=[], pr=[];
    $t.find('.pb-chip').each(function(){ var id=+$(this).data('id'); if($(this).data('k')==='t') ty.push(id); else pr.push(id); });
    pb.push({code:$t.data('code'), types:ty, procs:pr, rest:$t.find('.pb-r').is(':checked')?1:0}); });
  return {cfg:cfg, list:{rows:rows,del:delA,cats:cats,catdel:del}, pr:rules, pb:pb};
}
var ACSNAP=null;
function acSnapNow(){ var a=acCollect(); ACSNAP={cfg:JSON.stringify(a.cfg), list:JSON.stringify(a.list), pr:JSON.stringify(a.pr), pb:JSON.stringify(a.pb)}; }
$('#btnAcctSaveAll').on('click',function(){
  if(!CAN_ADMIN) return;
  var a=acCollect(), S=ACSNAP||{}, jobs=[], $b=$(this);
  if(JSON.stringify(a.list)!==S.list) jobs.push(function(nx){
    $.post(API+'?action=vch_categories_save',{csrf:CSRF,rows:JSON.stringify(a.list.cats),del:JSON.stringify(a.list.catdel)},function(r0){
      if(!r0.ok){ toast(esc(r0.error||'科目分類儲存失敗'), true); return; }
      $.post(API+'?action=vch_accounts_save',{csrf:CSRF,rows:JSON.stringify(a.list.rows),del:JSON.stringify(a.list.del)},function(r){ if(!r.ok){ toast(esc(r.error||'科目表儲存失敗'), true); return; } nx(); },'json').fail(function(x){ failMsg(x,'科目表儲存失敗'); });
    },'json').fail(function(x){ failMsg(x,'科目分類儲存失敗'); }); });
  if(JSON.stringify(a.cfg)!==S.cfg) jobs.push(function(nx){ $.post(API+'?action=vch_acct_cfg_save',{csrf:CSRF,cfg:JSON.stringify(a.cfg)},function(r){ if(!r.ok){ toast(esc(r.error||'預設科目儲存失敗'), true); return; } nx(); },'json').fail(function(x){ failMsg(x,'預設科目儲存失敗'); }); });
  if(JSON.stringify(a.pr)!==S.pr) jobs.push(function(nx){ $.post(API+'?action=vch_prefix_rules_save',{csrf:CSRF,rules:JSON.stringify(a.pr)},function(r){ if(!r.ok){ toast(esc(r.error||'單號對應科目儲存失敗'), true); return; } nx(); },'json').fail(function(x){ failMsg(x,'單號對應科目儲存失敗'); }); });
  if(JSON.stringify(a.pb)!==S.pb) jobs.push(function(nx){ $.post(API+'?action=vch_proc_bind_save',{csrf:CSRF,rows:JSON.stringify(a.pb)},function(r){ if(!r.ok){ toast(esc(r.error||'製程對應科目儲存失敗'), true); return; } nx(); },'json').fail(function(x){ failMsg(x,'製程對應科目儲存失敗'); }); });
  if(!jobs.length){ toast('沒有變動'); return; }
  $b.prop('disabled',true);
  (function run(i){ if(i>=jobs.length){ $b.prop('disabled',false); toast('已儲存（'+jobs.length+' 個區塊有變動）'); loadAcct(); $('#btnAcctCfg').click(); return; }
    jobs[i](function(){ run(i+1); }); })(0);
  setTimeout(function(){ $b.prop('disabled',false); },15000);
});
/* 製程挑選：自訂清單（可打字篩選、可連續點選加入／取消） */
var $pbPop=null, pbCur=null;
function pbPopShow($inp){
  pbCur=$inp; var q=$.trim($inp.val()).toLowerCase(), $td=$inp.closest('td');
  var has=function(k,id){ return $td.find('.pb-chip[data-k='+k+'][data-id='+id+']').length>0; };
  var T=PLISTS.types.filter(function(t){ return !q||String(t.name).toLowerCase().indexOf(q)>=0; });
  var P=PLISTS.procs.filter(function(p){ return !q||(p.no+' '+(p.name||'')).toLowerCase().indexOf(q)>=0; });
  var it=function(k,id,txt){ var on=has(k,id); return '<div class="pb-opt" data-k="'+k+'" data-id="'+id+'" style="padding:4px 10px;cursor:pointer;white-space:nowrap;'+(on?'background:#F7E0BD;':'')+'">'+(on?'✔ ':'　')+esc(txt)+'</div>'; };
  var h=(T.length?'<div style="padding:3px 10px;font-weight:700;color:#8a6d45;background:#faf3e6;">製程大類</div>'+T.map(function(t){ return it('t',t.id,t.name); }).join(''):'')
       +(P.length?'<div style="padding:3px 10px;font-weight:700;color:#8a6d45;background:#faf3e6;">製程小類</div>'+P.map(function(p){ return it('p',p.no,p.no+' '+(p.name||'')); }).join(''):'');
  if(!h) h='<div style="padding:8px 10px;color:#8a6d45;">沒有符合的製程</div>';
  if(!$pbPop){ $pbPop=$('<div id="pbPop" style="position:fixed;z-index:100000;max-height:260px;overflow:auto;background:#fff;border:1px solid #c9a56a;box-shadow:0 4px 14px rgba(0,0,0,.25);font-size:13px;"></div>').appendTo('body'); }
  var r=$inp[0].getBoundingClientRect(), below=window.innerHeight-r.bottom, up=below<270 && r.top>below;
  $pbPop.html(h).css({left:r.left,width:Math.max(r.width,320),top:up?'auto':r.bottom+2,bottom:up?(window.innerHeight-r.top+2):'auto'}).show();
}
$(document).on('focus input click','.pb-add',function(){ pbPopShow($(this)); });
$(document).on('mousedown','.pb-opt',function(e){ e.preventDefault();
  if(!pbCur) return; var k=$(this).data('k'), id=+$(this).data('id'), $c=pbCur.closest('td').find('.pb-chips'), $x=$c.find('.pb-chip[data-k='+k+'][data-id='+id+']');
  if($x.length) $x.remove(); else $c.append(pbChip(k,id));
  pbPopShow(pbCur); });
$(document).on('mousedown',function(e){ if($pbPop && !$(e.target).closest('#pbPop,.pb-add').length) $pbPop.hide(); });
$(document).on('keydown','.pb-add',function(e){ if(e.key==='Escape'||e.key==='Tab'){ if($pbPop) $pbPop.hide(); } });
/* 傳票列印（隱藏 iframe，不開新分頁） */
function voucherPrintHtml(r){
  var v=r.voucher, jd=0, jc=0, rows='';
  (r.lines||[]).forEach(function(l){ var D=(l.side==='D'), a=Number(l.amount)||0; if(D) jd+=a; else jc+=a;
    rows+='<tr><td>'+esc(l.code)+'</td><td style="text-align:left;'+(D?'':'padding-left:22px;')+'">'+esc(l.name)+(l.memo?'　'+esc(l.memo):'')+'</td><td class="r">'+(D?nf2(a):'')+'</td><td class="r">'+(D?'':nf2(a))+'</td></tr>'; });
  var SG=r.signs||{}, sgs='', hd='';
  Object.keys(SLOTS).forEach(function(k){ hd+='<td class="h">'+esc(SLOTS[k])+'</td>'; var g=SG[k]; sgs+='<td>'+(g?esc(g.name)+'<br><span style="font-size:11px;">'+dd(g.date)+'</span>':'')+'</td>'; });
  hd+='<td class="h">製單</td>'; sgs+='<td>'+esc(v.maker_name||v.created_by||'')+'</td>';
  return '<!doctype html><html><head><meta charset="utf-8"><title>轉帳傳票 '+esc(v.voucher_no||'')+'</title><style>'
    +'@page{size:A4 portrait;margin:0}body{margin:0;font-family:"Microsoft JhengHei","PingFang TC",sans-serif;color:#222}'
    +'.sheet{box-sizing:border-box;width:210mm;min-height:297mm;padding:16mm 14mm}'
    +'h1{text-align:center;font-size:20px;margin:0}h2{text-align:center;font-size:17px;margin:4px 0 12px;letter-spacing:8px}'
    +'.meta{display:flex;flex-wrap:wrap;gap:4px 24px;font-size:13px;margin-bottom:8px}'
    +'table{border-collapse:collapse;width:100%;table-layout:fixed;font-size:13px}th,td{border:1px solid #444;padding:6px 8px;text-align:center}'
    +'td.r{text-align:right}tfoot td{font-weight:700}.sign td{height:56px}.sign td.h{height:auto;background:#f2ece2;font-size:12.5px;padding:3px}'
    +'</style></head><body><div class="sheet"><h1>'+esc(COMPANY)+'</h1><h2>轉帳傳票</h2>'
    +'<div class="meta"><span>傳票號碼：<b>'+esc(v.voucher_no||'')+'</b></span><span>傳票日期：'+dd(v.voucher_date)+'</span><span>'+(v.side==='ap'?'廠商':'客戶')+'：'+esc(v.party_name)+'</span><span>帳款月份：'+esc(v.billing_month||'')+'</span></div>'
    +'<table><colgroup><col style="width:22%"><col style="width:38%"><col style="width:20%"><col style="width:20%"></colgroup><thead><tr><th>會計科目</th><th>科目名稱</th><th>借方金額</th><th>貸方金額</th></tr></thead><tbody>'+rows+'</tbody>'
    +'<tfoot><tr><td colspan="2" style="text-align:right;">合計</td><td class="r">'+nf2(jd)+'</td><td class="r">'+nf2(jc)+'</td></tr></tfoot></table>'
    +(v.note?'<div style="margin-top:8px;font-size:13px;">備註：'+esc(v.note)+'</div>':'')
    +'<table class="sign" style="margin-top:14px;"><tr>'+hd+'</tr><tr>'+sgs+'</tr></table></div></body></html>';
}
function printVoucher(id){
  $.post(API+'?action=vch_get',{voucher_id:id},function(r){
    if(!r.ok){ toast(esc(r.error||'讀取失敗'), true); return; }
    var f=document.getElementById('vPrintFrame'); if(f) f.remove();
    f=document.createElement('iframe'); f.id='vPrintFrame'; f.style.cssText='position:fixed;right:0;bottom:0;width:0;height:0;border:0;';
    document.body.appendChild(f);
    var doc=f.contentWindow.document; doc.open(); doc.write(voucherPrintHtml(r)); doc.close();
    if(window.EGPrintLog) EGPrintLog.record({source:'acc_voucher', doc_kind:'form', doc_name:'轉帳傳票 '+(r.voucher.voucher_no||'')+' '+r.voucher.party_name, ref_table:'acc_voucher', ref_id:id});
    setTimeout(function(){ f.contentWindow.focus(); f.contentWindow.print(); }, 250);
  },'json').fail(function(x){ failMsg(x,'讀取失敗'); });
}
$(document).on('click','.v-print',function(){ printVoucher($(this).data('id')); });
$(document).on('change','.vck',function(){
  var i=$(this).closest('tr').data('i'); if(this.checked) SEL[i]=1; else delete SEL[i];
  $(this).closest('tr').toggleClass('on',this.checked); updSel();
});
$('#vCkAll,#btnVAll').on('click change',function(){
  if(this.id==='vCkAll' && this.type!=='checkbox') return;
  var on=(this.id==='vCkAll')?this.checked:true;
  var kw=$.trim($('#vKw').val()||'').toLowerCase();
  items.forEach(function(it,i){ if(!it.locked && vMatch(it,kw)){ if(on) SEL[i]=1; else delete SEL[i]; } }); renderItems();
});
$('#btnVNone').on('click',function(){ SEL={}; $('#vCkAll').prop('checked',false); renderItems(); });
/* 依發票勾選：發票為單位列出，整張發票的明細一起勾（同一發票同一張傳票） */
var IPG=[], XITEMS=[], ILEN=0, IPSRC=[];
function ipBuild(){
  var m={}, ord=[];
  ILEN=items.length; IPSRC=items.concat(XITEMS);
  IPSRC.forEach(function(it,i){
    var iid=Number(it.invoice_id)||0;
    if($('#vSide').val()==='ap'){ var vn=$.trim(it.invoice_no||'').toUpperCase(); iid='V'+vn; }   // 沒對應到發票的明細也列成一組「未對應發票」，不要整批消失   // 應付：以廠商發票號碼分組（含折讓單）
    else if(iid<=0) return;
    if(!m[iid]){ m[iid]={id:iid,no:it.invoice_no||'',tax:Number(it.inv_tax)||0,tot:Number(it.inv_total)||0,idx:[],man:false,net:0,bm:it.bm||$('#vBm').val()}; ord.push(iid); }
    m[iid].idx.push(i); m[iid].net+=Number(it.amount)||0; if(it.src_type==='MAN') m[iid].man=true;
  });
  IPG=ord.map(function(k){ return m[k]; });
}
function ipOpen(){
  ipBuild();
  if(!IPG.length){ toast($('#vSide').val()==='ap'?'這個對象的明細沒有登錄廠商發票號碼（請先在對帳單登錄），無法依發票勾選':'這個對象沒有已開立發票、尚未開傳票的明細可勾選', true); return; }
  var h='';
  IPG.forEach(function(g,gi){
    var locked=g.idx.every(function(i){ return IPSRC[i].locked; });
    var pre=g.idx.every(function(i){ return SEL[i]; });
    h+='<tr data-g="'+gi+'"><td>'+(locked||!CAN_EDIT?'':'<input type="checkbox" class="ip-ck"'+(pre?' checked':'')+'>')+'</td>'
      +'<td><b>'+esc(g.no||($('#vSide').val()==='ap'?'（未逐筆對應發票的明細）':('草稿 #'+g.id)))+'</b><div style="font-size:11px;color:#8a6d45;">帳款月份 '+esc(g.bm||'')+'</div></td><td>'+(g.man?'<span style="color:#8a2b17;">無單據</span>':'出貨／退貨')+'</td>'
      +'<td>'+g.idx.length+' 筆</td><td class="r">'+nf(g.tot>0?g.tot-g.tax:g.net)+'</td><td class="r">'+nf(g.tot>0?g.tot:Math.round(g.net*(1+TAXR)))+'</td>'
      +'<td>'+(locked?'<span class="lk"><i class="fa fa-lock"></i> 已開傳票</span>':'<button class="btn-mini ip-open">內容</button>')+'</td></tr>'
      +'<tr class="ip-sub" data-g="'+gi+'" style="display:none;"><td></td><td colspan="6" class="l"></td></tr>';
  });
  $('#ipBody').html(h); $('#ipAll').prop('checked',false); ipSum(); openMask('mkInvPick');
}
// 不分帳款月份：同一客戶所有已開發票、尚未開傳票的都列出（其他月份的向後端補查）
$('#btnVInv').on('click',function(){
  var pid=$('#vParty').val(), bm=$('#vBm').val(), side=$('#vSide').val();
  if(side!=='ar' || !pid){ ipOpen(); return; }
  $.post(API+'?action=vch_other_invoices',{party_id:pid,bm:bm},function(r){
    var have={}; items.forEach(function(it){ have[String(it.src_type).toUpperCase()+'-'+it.src_id]=1; });
    XITEMS=((r&&r.items)||[]).filter(function(it){ return !have[String(it.src_type).toUpperCase()+'-'+it.src_id]; });
    ipOpen();
  },'json').fail(function(){ XITEMS=[]; ipOpen(); });
});
$(document).on('click','.ip-open',function(){
  var $tr=$(this).closest('tr'), gi=$tr.data('g'), $sub=$('#ipBody tr.ip-sub[data-g="'+gi+'"]');
  if($sub.is(':visible')){ $sub.hide(); return; }
  var g=IPG[gi], t='<table class="a-t" style="width:100%;"><thead><tr><th>類型</th><th>單號</th><th>日期</th><th>料號</th><th>品名規格</th><th>數量</th><th>單價</th><th>金額</th></tr></thead><tbody>';
  var gnet=0; g.idx.forEach(function(i){ gnet+=Number(IPSRC[i].amount)||0; });
  g.idx.forEach(function(i){ var it=IPSRC[i]; t+='<tr><td>'+srcLbl(it.src_type)+'</td><td>'+esc(it.src_no)+'</td><td>'+dd(it.src_date)+'</td><td class="l">'+esc(it.product_id)+'</td><td class="l">'+esc((it.spec||'').substr(0,30))+'</td><td class="r">'+nf(it.qty)+'</td><td class="r">'+np(it.unit_price)+'</td><td class="r">'+nf(it.amount)+'</td></tr>'; });
  if($('#vSide').val()==='ar' && DISCPCT>0 && gnet>0){ var gd=Math.round(gnet*DISCPCT/100); t+='<tr style="background:#FFF3D1;"><td colspan="7" class="r"><b>折扣 '+(Math.round(DISCPCT*100)/100)+'%</b>（銷貨折讓）</td><td class="r"><b>-'+nf(gd)+'</b></td></tr><tr><td colspan="7" class="r">扣折扣後金額</td><td class="r">'+nf(gnet-gd)+'</td></tr>'; }
  $sub.find('td').eq(1).html(t+'</tbody></table>'); $sub.show();
});
function ipSum(){ var n=$('#ipBody .ip-ck:checked').length; $('#ipInfo').text(n?('已選 '+n+' 張發票'):''); }
$(document).on('change','.ip-ck',ipSum);
$('#ipAll').on('change',function(){ $('#ipBody .ip-ck').prop('checked',this.checked); ipSum(); });
$('#btnIpOk').on('click',function(){
  var n=0;
  $('#ipBody tr[data-g]').not('.ip-sub').each(function(){
    if(!$(this).find('.ip-ck').is(':checked')) return;
    IPG[$(this).data('g')].idx.forEach(function(i){
      var it=IPSRC[i]; if(it.locked) return;
      if(i>=ILEN){   // 其他帳款月份的明細：併入本頁清單再勾選
        var k=String(it.src_type).toUpperCase()+'-'+it.src_id, at=-1;
        items.forEach(function(x,xi){ if(String(x.src_type).toUpperCase()+'-'+x.src_id===k) at=xi; });
        if(at<0){ items.push(it); at=items.length-1; }
        SEL[at]=1; n++;
      } else { SEL[i]=1; n++; }
    });
  });
  XITEMS=XITEMS.filter(function(x){ return items.indexOf(x)<0; });
  closeMask('mkInvPick'); renderItems(); toast('已勾選 '+n+' 筆發票明細，確認傳票號碼與日期後按「開立傳票」');
});
$('#btnVCreate').on('click',function(){
  var k=Object.keys(SEL); if(!k.length) return;
  var d=$('#vDate').val(); if(!d){ toast('請先填傳票日期', true); $('#vDate').focus(); return; }
  var noV=normNo($('#vNo').val(), d), noE=noCheck(noV, d); $('#vNo').val(noV);
  if(noE){ toast('傳票號碼：'+esc(noE), true); $('#vNo').focus(); return; }
  JX=[]; AOVR={}; $('#jErr').text('');
  $('#jTitle').text('確認傳票 '+noV);
  $('#jRound').val('round'); EXPSEL={}; TAXFREE={}; APMODE=null; APAMODE='merge'; RETMODE='merge'; renderExp();
  $('#jHead').html('<b>'+esc($('#vParty option:selected').text().split('　')[0])+'</b>　帳款月份 '+esc($('#vBm').val())+'　傳票日期 '+dd(d)+'　共 '+k.length+' 筆憑證、未稅合計 '+nf2(selNet()));
  PP_AVAIL=0; PP_NOS=''; PP_DED=0; PP_DNOS='';
  journalRender(); openMask('mkJ');
  if($('#vSide').val()==='ar'){
    $.post(API+'?action=vch_prepay_avail',{sel:JSON.stringify(k.map(function(i){ return {src_type:items[i].src_type, src_id:items[i].src_id}; }))},function(r){
      if(r.ok && Number(r.ded)>0){ PP_DED=Number(r.ded); PP_DNOS=(r.ded_nos||[]).join('、'); journalRender();
        $('#jHead').append('　<span style="color:#3f5a1c;background:#EAF1DA;border:1px solid #B7CC8C;border-radius:3px;padding:1px 6px;">發票已扣預收 '+nf2(PP_DED)+'，已帶入借 預收貨款</span>'); }
      if(r.ok && Number(r.avail)>0){ PP_AVAIL=Number(r.avail); PP_NOS=Object.keys(r.orders||{}).map(function(o){ return r.orders[o].no; }).join('、'); journalRender();
        $('#jHead').append('　<span style="color:#3f5a1c;background:#EAF1DA;border:1px solid #B7CC8C;border-radius:3px;padding:1px 6px;">此客戶訂單有預收 '+nf2(PP_AVAIL)+'，已自動沖抵應收</span>'); }
    },'json');
  }
});
$('#btnJConfirm').on('click',function(){
  var k=Object.keys(SEL); if(!k.length) return;
  var d=$('#vDate').val(), noV=normNo($('#vNo').val(), d), noE=noCheck(noV, d);
  if(noE){ toast('傳票號碼：'+esc(noE), true); return; }
  if(!jBalanced){ toast('會計分錄借貸不平衡，請調整追加的科目', true); return; }
  var sel=k.map(function(i){ return {src_type:items[i].src_type, src_id:items[i].src_id}; });
  var $b=$(this).prop('disabled',true);
  $.post(API+'?action=vch_create',{csrf:CSRF,side:$('#vSide').val(),party_id:$('#vParty').val(),bm:$('#vBm').val(),
    voucher_date:d,voucher_no:noV,doc_no:DOCNO,note:$('#vNote').val(),sel:JSON.stringify(sel),extra:JSON.stringify(JX),auto_ovr:JSON.stringify(AOVR),rounding:$('#jRound').val(),exp_choice:JSON.stringify(EXPSEL),tax_free:JSON.stringify(TAXFREE),ap_mode:($('#vSide').val()==='ap'?(APMODE||'merge'):'auto'),apa_mode:APAMODE,ret_mode:RETMODE},function(r){
    $b.prop('disabled',false);
    if(!r.ok){ toast(esc(r.error||'開立失敗'), true); return; }
    closeMask('mkJ'); toast('<b>'+esc(r.message)+'</b>　可到「傳票查詢」列印或看明細');
    if(BCB){ var bf=BCB; BCB=null; bf({ok:1,voucher_id:r.voucher_id,voucher_no:noV,message:r.message}); }
    $('#vNo').val(''); $('#vNote').val(''); JX=[]; vNoState(); loadItems(); loadPending();   // 待開清單同步更新（已開完的對象×月份自動消失）
  },'json').fail(function(x){ $b.prop('disabled',false); failMsg(x,'開立失敗'); });
});
/* 傳票查詢：點發票號碼／迴紋針開啟該傳票對應發票的附件（一個直接開，多個列清單） */
$(document).on('click','.att-open',function(e){
  e.preventDefault();
  var ids=String($(this).data('inv')||'').split(',').filter(Boolean), all=[], n=0;
  if(!ids.length) return;
  ids.forEach(function(id){
    $.getJSON(API,{action:'inv_attach_list',invoice_id:id},function(r){
      (r.rows||[]).forEach(function(a){ all.push(a); });
      if(++n<ids.length) return;
      if(!all.length){ toast('沒有附件', true); return; }
      if(all.length===1){ window.open(API+'?action=inv_attach_download&att_id='+all[0].att_id,'_blank'); return; }
      $('#attBody').html(all.map(function(a){ return '<div style="padding:5px 0;"><a href="'+API+'?action=inv_attach_download&att_id='+a.att_id+'" target="_blank" rel="noopener"><i class="fa fa-paperclip"></i> '+esc(a.orig_name)+'</a></div>'; }).join(''));
      openMask('mkAtt');
    });
  });
});
/* ── 查詢 ── */
var lSeq=0;
function noteCell(n){
  n=String(n||''); if(!n) return '';
  return '<div class="note-clip">'+esc(n)+'</div>'+(n.length>40?'<a class="note-more" data-note="'+esc(n)+'">顯示更多</a>':'');
}
$(document).on('click','.note-more',function(){
  if(!$('#noteMoreMask').length) $('body').append('<div id="noteMoreMask"><div id="noteMoreBox"><div class="nm-h"><span>備註</span><a href="#" id="noteMoreX" style="color:#8a6d45;">✕ 關閉</a></div><div class="nm-b"></div></div></div>');
  $('#noteMoreMask .nm-b').text($(this).attr('data-note')); $('#noteMoreMask').css('display','flex');
});
$(document).on('click','#noteMoreX',function(e){ e.preventDefault(); $('#noteMoreMask').hide(); });
$(document).on('click','#noteMoreMask',function(e){ if(e.target===this) $(this).hide(); });
$(document).on('keydown',function(e){ if(e.which===27) $('#noteMoreMask').hide(); });
function loadList(){
  var mySeq=++lSeq;
  $('#lBody').html('<tr><td colspan="10" style="padding:18px;color:#8a6d45;">查詢中…</td></tr>');
  $.post(API+'?action=vch_list',{bm_from:$('#lFrom').val(),bm_to:$('#lTo').val(),side:$('#lSide').val(),status:$('#lStatus').val(),
    no_number:$('#lNoNo').is(':checked')?'1':'',kw:L_SEL?'':$('#lKw').val(),party_id:L_SEL?L_SEL.id:'',party_name:L_SEL?L_SEL.name:'',page:lPage,per_page:$('#lPer').val()},function(r){
    if(mySeq!==lSeq) return;   // 打字很快時只採用最後一次查詢
    if(!r.ok){ toast(esc(r.error||'查詢失敗'), true); return; }
    var h='';
    if(!r.rows.length) h='<tr><td colspan="10" style="padding:18px;color:#8a6d45;">沒有符合的傳票</td></tr>';
    r.rows.forEach(function(v){
      if(v.vx){
        var kl={rcpt:['收款','#5C7A2E'],deposit:['入帳','#8B6B2E'],pay:['付款','#B9793C']}[v.kind]||['收付款','#5C7A2E'];
        h+='<tr class="'+(v.status==='void'?'voided':'')+'"><td><b>'+esc(v.voucher_no||'')+'</b></td><td>'+dd(v.voucher_date)+'</td>'
          +'<td><span class="sd-pill" style="background:'+kl[1]+';color:#fff;">'+kl[0]+'</span></td><td class="l">'+esc(v.party_name||'')+'</td><td></td>'
          +'<td class="r">'+nf(v.voucher_amount)+'</td><td></td>'
          +'<td><span class="pill st-'+v.status+'">'+(v.status==='void'?'已作廢':(v.stale?'<span style="color:#DD5138;font-weight:700;">需重作</span>':(v.review?'已覆核':'有效')))+'</span></td><td class="l l-note">'+esc(v.note||'')+'</td>'
          +'<td><button class="btn-mini vx-open" data-kind="'+v.vx_kind+'" data-id="'+v.voucher_id+'">明細／修改</button></td></tr>';
        return;
      }
      h+='<tr class="'+(v.status==='void'?'voided':'')+'"><td><b>'+esc(v.voucher_no||'')+'</b>'+(v.voucher_no?'':'<span class="lk">（未填）</span>')+'</td>'
        +'<td>'+dd(v.voucher_date)+'</td><td><span class="sd-pill '+(v.kind==='order'?'sd-ar">預收':(v.kind==='free'?'sd-ar" style="background:#B9793C;">無單據':(v.side==='ap'?'sd-ap">應付':'sd-ar">應收')))+'</span></td><td class="l">'+esc(v.party_name)+'</td>'
        +'<td>'+esc(v.billing_month||'')+'</td><td class="r'+(v.side==='ap'?' amt-ap':'')+'">'+nf(v.voucher_amount!=null?v.voucher_amount:v.total_amount)+'</td>'
        +'<td style="white-space:nowrap;">'+(v.att_invs?'<a href="#" class="att-open" data-inv="'+esc(v.att_invs)+'" title="點選開啟發票附件">'+esc(v.invoice_nos||'')+'</a>':esc(v.invoice_nos||''))
        +((v.kind==='order'&&v.status!=='void')?(v.pre_inv_id?(v.invoice_nos?'':'<span title="預收發票" style="color:#5C7A2E;">'+esc(v.pre_inv_no||('預收發票草稿 #'+v.pre_inv_id))+'</span>'):(CAN_EDIT?'<button class="btn-mini v-preinv" data-id="'+v.voucher_id+'">開預收發票</button>':'')):'')
        +' <span style="display:inline-block;width:20px;text-align:left;">'+(v.att_invs?'<a href="#" class="att-open" data-inv="'+esc(v.att_invs)+'" style="color:#B9793C;" title="有附件，點選開啟"><i class="fa fa-paperclip"></i></a>':'')+'</span></td>'
        +'<td><span class="pill st-'+v.status+'">'+(v.status==='void'?'已作廢':'有效')+'</span></td><td class="l l-note">'+noteCell(v.note)+'</td>'
        +'<td><button class="btn-mini v-open" data-id="'+v.voucher_id+'">明細</button> <button class="btn-mini v-print" data-id="'+v.voucher_id+'"><i class="fa fa-print"></i> 列印</button></td></tr>';
    });
    $('#lBody').html(h);
    var pages=Math.max(1,Math.ceil(r.total/r.per_page)); $('#lInfo').text('共 '+r.total+' 張');
    var pg=''; for(var p=Math.max(1,r.page-2);p<=Math.min(pages,r.page+2);p++) pg+='<button class="'+(p===r.page?'on':'')+'" data-p="'+p+'">'+p+'</button>';
    $('#lPg').html(pg);
  },'json').fail(function(x){ failMsg(x,'查詢失敗'); });
}
var lTimer=null;
function loadListLive(){ lPage=1; loadList(); }
$('#lPer,#lSide,#lStatus,#lNoNo,#lFrom,#lTo').on('change',loadListLive);
$('#lKw').on('input',function(){ clearTimeout(lTimer); lTimer=setTimeout(loadListLive,350); })
  .on('keydown',function(e){ if(e.which===13){ clearTimeout(lTimer); loadListLive(); } });
/* 查詢關鍵字：打客戶／廠商 ID 或名稱即時模糊比對，出清單點選後以該 ID 篩選 */
var L_PARTIES=null, L_SEL=null;   // L_SEL＝已從清單選定的客戶／廠商（精準篩選）
function lPartyMenu(){
  var $i=$('#lKw'), $m=$('#lPartyMenu');
  if(!$m.length){ $m=$('<div id="lPartyMenu" style="display:none;position:fixed;z-index:10600;background:#fff;border:1px solid #D9B98A;box-shadow:0 4px 12px rgba(0,0,0,.18);max-height:260px;overflow:auto;min-width:300px;font-size:13px;"></div>').appendTo('body'); }
  var words=$.trim($i.val()).toLowerCase().split(/\s+/).filter(Boolean);
  if(!words.length){ $m.hide(); return; }
  var list=(L_PARTIES||[]).filter(function(c){ var s=(c.name+' '+c.id).toLowerCase(); return words.every(function(w){ return s.indexOf(w)>=0; }); }).slice(0,50);
  if(!list.length){ $m.hide(); return; }
  var h=''; list.forEach(function(c){ h+='<div class="l-party-opt" data-id="'+esc(c.id)+'" data-name="'+esc(c.name)+'" style="padding:5px 10px;cursor:pointer;border-bottom:1px solid #F3E6D0;">'+esc(c.name)+' <span style="color:#8a6d45;">'+esc(c.id)+'</span></div>'; });
  var r=$i[0].getBoundingClientRect();
  $m.html(h).css({left:r.left,top:r.bottom+2,width:Math.max(r.width,300)}).show();
}
function lPartyLoad(){
  if(L_PARTIES){ lPartyMenu(); return; }
  $.post(API+'?action=vch_party_names',{},function(r){ L_PARTIES=(r&&r.names)||[]; lPartyMenu(); },'json');
}
$('#lKw').on('input',function(){ L_SEL=null; lPartyLoad(); });
$(document).on('mousedown','.l-party-opt',function(e){ e.preventDefault(); L_SEL={id:String($(this).data('id')),name:String($(this).data('name'))}; $('#lKw').val(L_SEL.name); $('#lPartyMenu').hide(); clearTimeout(lTimer); loadListLive(); });
$('#lKw').on('blur',function(){ setTimeout(function(){ $('#lPartyMenu').hide(); },150); }).on('keydown',function(e){ if(e.which===27||e.which===13) $('#lPartyMenu').hide(); });
$(document).on('click','#lPg button',function(){ lPage=+$(this).data('p'); loadList(); });
$(document).on('click','.v-preinv',function(){
  var $b=$(this), id=$b.data('id');
  if(!confirm('依此傳票的預收貨款與銷項稅額，建立一張預收發票草稿？'+String.fromCharCode(10)+'（發票日期於匯出電子發票檔時另外指定，可與傳票日期不同；之後出貨發票會自動扣除這筆預收，只開差額）')) return;
  $b.prop('disabled',true);
  var w=window.open('about:blank','_blank');   // 在點擊當下先開分頁，建立完成後再導向（非同步才開會被瀏覽器擋）
  $.post(API+'?action=vch_prepay_invoice',{csrf:CSRF,voucher_id:id},function(r){
    if(!r.ok){ if(w) w.close(); toast(esc(r.error||'建立失敗'),true); $b.prop('disabled',false); return; }
    toast(esc(r.message||'已建立預收發票草稿')); loadList();
    var u='invoice_export.php?inv='+encodeURIComponent(r.invoice_id)+'&bm='+encodeURIComponent(r.billing_month||'');
    if(w) w.location.href=u; else window.open(u,'_blank');
  },'json').fail(function(x){ if(w) w.close(); failMsg(x,'建立失敗'); $b.prop('disabled',false); });
});
$(document).on('click','.v-open',function(){
  var id=$(this).data('id');
  $.post(API+'?action=vch_get',{voucher_id:id},function(r){
    if(!r.ok){ toast(esc(r.error||'讀取失敗'), true); return; }
    var v=r.voucher, void_=(v.status==='void'), settled=(+v.settled===1), rev=v.review||null, ed=CAN_EDIT&&!void_&&!settled&&!rev;
    $('#mvTitle').text('傳票 '+(v.voucher_no||'(未填號碼)')+'　'+v.party_name+'　'+v.billing_month);
    var h='<div class="a-bar"><label>傳票號碼</label><input type="text" id="evNo" class="vno-in" maxlength="40" value="'+esc(v.voucher_no||'')+'"'+(ed?'':' disabled')+'>'
      +'<label>傳票日期</label><input type="date" id="evDate" value="'+esc(v.voucher_date)+'"'+(ed?'':' disabled')+'>'
      +'<label>備註</label><input type="text" id="evNote" maxlength="200" style="width:240px;" value="'+esc(v.note||'')+'"'+(ed?'':' disabled')+'></div>'
      +((!void_&&rev)?'<div class="info" style="background:#EEF3E4;"><b>已覆核鎖定</b>　覆核人員：'+esc(rev.by)+'　覆核日期：'+dd(rev.date)+'　（不可修改；需由覆核人員取消覆核）</div>':'')
      +(void_?'<div class="warn">此傳票已作廢：'+esc(v.void_reason||'')+'</div>':'')
      +((!void_&&Number(v.allow_pct)>0)?'<div class="warn">此廠商主檔設定有折讓 '+(Math.round(Number(v.allow_pct)*100)/100)+'%（廠商折給我們的），請確認是否需要開立折讓單（若已直接扣在單價內可不開）。</div>':'')
      +((settled&&!void_)?'<div class="warn">此傳票已沖帳（'+esc(v.settled_reason||'')+'），不可修改。</div>':'')
      +'<table class="a-t"><thead><tr><th>類型</th><th>單號</th><th>日期</th><th>料號</th><th>品名規格</th><th>數量</th><th>單價</th><th>金額</th><th>發票</th></tr></thead><tbody>';
    r.items.forEach(function(it){ h+='<tr'+(it.src_type==='IR'?' style="background:#FADADD;"':'')+'><td>'+srcLbl(it.src_type)+'</td><td>'+esc(it.src_no)+'</td><td>'+dd(it.src_date)+'</td><td class="l">'+esc(it.product_id)+'</td>'
      +'<td class="l">'+esc((it.spec||'').substr(0,26))+'</td><td class="r">'+nf(it.qty)+'</td><td class="r">'+np(it.unit_price)+'</td><td class="r">'+nf(it.amount)+'</td><td>'+esc(it.invoice_no||'')+'</td></tr>'; });
    h+='</tbody></table><div style="text-align:right;margin-top:6px;">合計 <b>'+nf(v.total_amount)+'</b></div>';
    var jd=0,jc=0, jh='<div style="font-weight:700;margin:12px 0 4px;"><i class="fa fa-book"></i> 會計分錄</div><table class="a-t" style="max-width:780px;"><thead><tr><th>會計科目</th><th>科目名稱</th><th>借方金額</th><th>貸方金額</th></tr></thead><tbody>';
    if(ed){
      jh='<div style="font-weight:700;margin:12px 0 4px;"><i class="fa fa-book"></i> 會計分錄（未沖帳，可修改）</div><table class="a-t" style="max-width:860px;"><thead><tr><th>科目代號</th><th>備註</th><th style="width:130px;">借方金額</th><th style="width:130px;">貸方金額</th><th></th></tr></thead><tbody id="evLines">';
      (r.lines||[]).forEach(function(l){ jh+=evLineRow(l); });
      jh+='</tbody></table><div class="a-bar" style="margin-top:6px;"><button id="btnEvLineAdd"><i class="fa fa-plus"></i> 加一列</button><span id="evBal" style="font-size:12.5px;"></span></div>';
    } else {
    (r.lines||[]).forEach(function(l){ var D=(l.side==='D'), a=Number(l.amount)||0; if(D) jd+=a; else jc+=a;
      jh+='<tr><td>'+esc(l.code)+'</td><td class="l" style="'+(D?'':'padding-left:26px;')+'">'+esc(l.name)+(l.memo?'　<span style="color:#8a6d45;font-size:12px;">'+esc(l.memo)+'</span>':'')+'</td><td class="r">'+(D?nf2(a):'')+'</td><td class="r">'+(D?'':nf2(a))+'</td></tr>'; });
    jh+='<tr><td colspan="2" style="text-align:right;font-weight:700;">合計</td><td class="r"><b>'+nf2(jd)+'</b></td><td class="r"><b>'+nf2(jc)+'</b></td></tr></tbody></table>';
    }
    h+=jh+'<div style="display:flex;max-width:780px;margin-top:8px;border:1px solid var(--a-line2);">'+signBoxes(r.signs||{}, v.maker_name||v.created_by, CAN_ADMIN&&!void_, ed, id)+'</div>';
    $('#mvBody').html(h); if(ed) evBalance();
    var f='<button data-close="mkV">關閉</button>';
    if(ed) f+='<button class="go" id="btnVSave" data-id="'+id+'"><i class="fa fa-check"></i> 儲存</button>';
    if(CAN_REVIEW&&!void_) f+='<button class="v-rev" data-mode="'+(rev?'off':'on')+'" data-id="'+id+'" style="color:#5C7A2E;">'+(rev?'取消覆核':'覆核')+'</button> ';
    if(CAN_EDIT&&!void_&&!rev&&!settled) f+='<button id="btnVDel" data-id="'+id+'" style="color:#DD5138;">刪除傳票</button>';
    f+=' <button class="v-print" data-id="'+id+'"><i class="fa fa-print"></i> 列印</button>'; $('#mvFoot').html(f); openMask('mkV');
  },'json').fail(function(x){ failMsg(x,'讀取失敗'); });
});
/* ══ 收款／入帳／付款傳票：查看與修改（整張傳票；已覆核者鎖定） ══ */
var VX=null;
function vxRow(l){
  l=l||{};
  return '<tr class="vx-ln" data-rid="'+(l.rid||0)+'"><td><input type="text" class="vx-code" list="dlAcct" maxlength="10" style="width:96px;" value="'+esc(l.code||'')+'" data-eg-skip></td>'
    +'<td><input type="text" class="vx-memo" maxlength="100" style="width:100%;box-sizing:border-box;" value="'+esc(l.memo||'')+'" data-eg-skip></td>'
    +'<td><select class="vx-side"><option value="D"'+(l.side!=='C'?' selected':'')+'>借</option><option value="C"'+(l.side==='C'?' selected':'')+'>貸</option></select></td>'
    +'<td><input type="text" class="vx-amt" style="width:110px;text-align:right;" value="'+esc(l.amount!=null?String(l.amount):'')+'" data-eg-skip></td>'
    +'<td><button type="button" class="btn-mini vx-del">✕</button></td></tr>';
}
function vxBal(){
  var d=0,c=0; $('#vxBody .vx-ln').each(function(){ var a=parseFloat($(this).find('.vx-amt').val())||0; if($(this).find('.vx-side').val()==='C') c+=a; else d+=a; });
  d=Math.round(d*100)/100; c=Math.round(c*100)/100;
  $('#vxBal').html(Math.abs(d-c)<0.005?'<span style="color:#5C7A2E;">✓ 借貸平衡　'+nf2(d)+'</span>':'<span style="color:#DD5138;">借 '+nf2(d)+'　貸 '+nf2(c)+'　差 '+nf2(d-c)+'</span>');
}
$(document).on('input change','#vxBody .vx-amt,#vxBody .vx-side',vxBal);
$(document).on('click','#vxBody .vx-del',function(){ $(this).closest('tr').remove(); vxBal(); });
$(document).on('click','#btnVxAdd',function(){ $('#vxBody').append(vxRow({side:'D'})); vxBal(); });
$(document).on('click','.vx-open',function(){
  var kind=$(this).data('kind'), id=$(this).data('id');
  $.post(API+'?action=vch_x_get',{kind:kind,id:id},function(r){
    if(!r.ok){ toast(esc(r.error||'讀取失敗'), true); return; }
    var v=r.voucher; VX={kind:kind,id:id}; var rev=v.review||null, void_=(v.status==='void'), ed=CAN_EDIT&&!void_&&!rev;
    var tl={rcpt:'收款傳票',deposit:'入帳傳票',pay:'付款傳票'}[v.kind]||'傳票';
    $('#mvTitle').text(tl+' '+(v.voucher_no||'')+'　'+(v.party_name||''));
    var h='<div class="a-bar"><label>傳票號碼</label><input type="text" id="vxNo" class="vno-in" maxlength="40" value="'+esc(v.voucher_no||'')+'"'+(ed?'':' disabled')+'>'
      +'<label>傳票日期</label><input type="date" id="vxDate" value="'+esc(v.voucher_date)+'"'+(ed?'':' disabled')+'>'
      +'<span style="color:#8a6d45;font-size:12.5px;">對應單據：'+esc(v.note||'')+'</span></div>'
      +((!void_&&rev)?'<div class="info" style="background:#EEF3E4;"><b>已覆核鎖定</b>　覆核人員：'+esc(rev.by)+'　覆核日期：'+dd(rev.date)+'　（不可修改；需由覆核人員取消覆核）</div>':'')
      +(void_?'<div class="warn">此傳票已作廢</div>':'')
      +((!void_&&!rev&&v.stale)?'<div class="warn"><b>對應的'+(kind==='pay'?'付款':'收款')+'單已修改，這張傳票的分錄與單據對不起來，需要重作。</b>　'+(CAN_EDIT?'<button class="vx-redo">重作傳票（沿用原傳票單號）</button>':'')+'</div>':'')
      +((!void_&&!v.stale)?'<div style="color:#8a6d45;font-size:12.5px;margin:4px 0;">分錄來自'+(kind==='pay'?'付款':'收款')+'單，不能在這裡直接改：要修改請先到「'+(kind==='pay'?'付款與沖帳':'收款與沖帳')+'」修改該筆單據，傳票會標示「需重作」，再按「重作傳票」（單號不變）。'+((v.ids||[]).length>1?'（合併傳票，共 '+v.ids.length+' 張單據）':'')+'</div>':'')
      +'<table class="a-t" style="max-width:900px;"><thead><tr><th style="width:110px;">科目代號</th><th>科目名稱／摘要</th><th style="width:60px;">借貸</th><th style="width:120px;">金額</th><th style="width:44px;"></th></tr></thead><tbody>';
    {
      var d=0,c=0; (v.lines||[]).forEach(function(l){ var D=(l.side==='D'), a=Number(l.amount)||0; if(D) d+=a; else c+=a;
        h+='<tr><td>'+esc(l.code)+'</td><td class="l" style="'+(D?'':'padding-left:26px;')+'">'+esc(l.name)+(l.memo?'　<span style="color:#8a6d45;font-size:12px;">'+esc(l.memo)+'</span>':'')+'</td><td>'+(D?'借':'貸')+'</td><td class="r">'+nf2(a)+'</td><td></td></tr>'; });
      h+='<tr><td colspan="3" class="r"><b>合計</b></td><td class="r"><b>借 '+nf2(d)+' ／ 貸 '+nf2(c)+'</b></td><td></td></tr></tbody></table>';
    }
    $('#mvBody').html(h);
    var f='<button data-close="mkV">關閉</button>';
    if(ed) f+='<button class="go" id="btnVxSave"><i class="fa fa-check"></i> 儲存</button>';
    if(CAN_REVIEW&&!void_) f+=' <button class="vx-rev" data-mode="'+(rev?'off':'on')+'" style="color:#5C7A2E;">'+(rev?'取消覆核':'覆核')+'</button>';
    $('#mvFoot').html(f); openMask('mkV');
  },'json').fail(function(x){ failMsg(x,'讀取失敗'); });
});
$(document).on('click','#btnVxSave',function(){
  var $b=$(this).prop('disabled',true);
  $.post(API+'?action=vch_x_update',{csrf:CSRF,kind:VX.kind,id:VX.id,voucher_no:$('#vxNo').val(),voucher_date:$('#vxDate').val()},function(r){
    $b.prop('disabled',false); if(!r.ok){ toast(esc(r.error||'儲存失敗'), true); return; }
    toast('已儲存'); $('#mkV').removeClass('show'); loadList();
  },'json').fail(function(x){ $b.prop('disabled',false); failMsg(x,'儲存失敗'); });
});
$(document).on('click','.vx-redo',function(){
  if(!confirm('依目前的單據資料重新產生分錄，傳票單號與日期不變。確定重作？')) return;
  var $b=$(this).prop('disabled',true);
  $.post(API+'?action=vch_x_redo',{csrf:CSRF,kind:VX.kind,id:VX.id},function(r){
    if(!r.ok){ $b.prop('disabled',false); toast(esc(r.error||'重作失敗'), true); return; }
    toast(esc(r.message)); $('.vx-open[data-id='+VX.id+'][data-kind='+VX.kind+']').first().trigger('click'); loadList();
  },'json').fail(function(x){ $b.prop('disabled',false); failMsg(x,'重作失敗'); });
});
$(document).on('click','.vx-rev',function(){
  var on=$(this).data('mode')==='on';
  if(!confirm(on?'覆核後這張傳票會鎖定，不可修改。確定覆核？':'取消覆核後傳票才可修改。確定取消覆核？')) return;
  $.post(API+'?action=vch_review',{csrf:CSRF,kind:VX.kind,id:VX.id,mode:on?'on':'off'},function(r){
    if(!r.ok){ toast(esc(r.error||'失敗'), true); return; }
    toast(esc(r.message)); $('.vx-open[data-id='+VX.id+'][data-kind='+VX.kind+']').first().trigger('click'); loadList();
  },'json').fail(function(x){ failMsg(x,'失敗'); });
});
$(document).on('click','.v-rev',function(){
  var $b=$(this), id=$b.data('id'), on=$b.data('mode')==='on';
  if(!confirm(on?'覆核後這張傳票會鎖定，不可修改或刪除。確定覆核？':'取消覆核後傳票才可修改。確定取消覆核？')) return;
  $b.prop('disabled',true);
  $.post(API+'?action=vch_review',{csrf:CSRF,kind:'voucher',id:id,mode:on?'on':'off'},function(r){
    if(!r.ok){ $b.prop('disabled',false); toast(esc(r.error||'失敗'), true); return; }
    toast(esc(r.message)); $('.v-open[data-id='+id+']').first().trigger('click');
  },'json').fail(function(x){ $b.prop('disabled',false); failMsg(x,'失敗'); });
});
$(document).on('click','.v-sign',function(){
  var id=$(this).data('id');
  $.post(API+'?action=vch_sign',{csrf:CSRF,voucher_id:id,slot:$(this).data('slot'),mode:$(this).data('mode')},function(r){
    if(!r.ok){ toast(esc(r.error||'簽章失敗'), true); return; }
    $('.v-open[data-id='+id+']').first().trigger('click');
  },'json').fail(function(x){ failMsg(x,'簽章失敗'); });
});
function evLineRow(l){
  l=l||{}; var auto=(+l.is_auto===1), disc=(auto&&l.code==='4103000'), sysM=disc?String(l.memo||''):'';
  var memoCell = sysM
    ? '<span style="white-space:nowrap;">'+esc(sysM)+' 🔒</span> <input type="text" class="ev-memo" data-sys="'+esc(sysM)+'" maxlength="80" style="width:130px;" placeholder="補充文字" value="'+esc(String(l.memo||'').slice(sysM.length).replace(/^\s+/,''))+'">'
    : '<input type="text" class="ev-memo" maxlength="100" style="width:220px;" value="'+esc(l.memo||'')+'">';
  if(disc){   // 客戶折扣列：科目、借貸、金額鎖定成文字（隱藏欄位供儲存時讀取）
    return '<tr data-auto="1" data-disc="1"><td><b>'+esc(l.code)+'</b> 🔒<input type="hidden" class="ev-code" value="'+esc(l.code)+'"><div class="ev-nm" style="font-size:11.5px;color:#8a6d45;">'+esc(l.name||'')+'</div></td>'
      +'<td>'+memoCell+'</td>'
      +'<td style="text-align:right;">'+(l.side==='C'?'':nf2(Number(l.amount)||0))+'<input type="hidden" class="ev-side" value="'+esc(l.side||'D')+'"><input type="hidden" class="ev-amt" value="'+esc(l.amount)+'"></td>'
      +'<td style="text-align:right;">'+(l.side==='C'?nf2(Number(l.amount)||0):'')+'</td><td></td></tr>';
  }
  return '<tr data-auto="'+(auto?1:0)+'"><td><input type="text" class="ev-code" list="dlAcct" maxlength="10" style="width:100px;" value="'+esc(l.code||'')+'">'+(l.name?'<div class="ev-nm" style="font-size:11.5px;color:#8a6d45;">'+esc(l.name)+'</div>':'')+'</td>'
    +'<td>'+memoCell+'</td>'
    +'<td><input type="number" step="0.01" class="ev-d" style="width:120px;text-align:right;" value="'+(l.side==='C'?'':(l.amount!=null?l.amount:''))+'"></td>'
    +'<td><input type="number" step="0.01" class="ev-c" style="width:120px;text-align:right;" value="'+(l.side==='C'?(l.amount!=null?l.amount:''):'')+'"></td>'
    +'<td><button class="ev-del" title="刪除此列">×</button></td></tr>';
}
/* 一列的借貸方向與金額：折扣列用隱藏欄位，其餘依借方／貸方哪一欄有填 */
function evSA($t){
  var $s=$t.find('.ev-side'); if($s.length) return {side:$s.val(),amount:$t.find('.ev-amt').val()};
  var d=$t.find('.ev-d').val(), c=$t.find('.ev-c').val();
  if(Number(c)>0 && !(Number(d)>0)) return {side:'C',amount:c};
  return {side:'D',amount:(d!==''?d:c)};
}
$(document).on('input','#evLines .ev-d,#evLines .ev-c',function(){ if(Number(this.value)>0) $(this).closest('tr').find(this.className==='ev-d'?'.ev-c':'.ev-d').val(''); });
function evBalance(){
  var d=0,c=0; $('#evLines tr').each(function(){ var x=evSA($(this)), a=Number(x.amount)||0; if(x.side==='D') d+=a; else c+=a; });
  var ok=Math.abs(d-c)<0.01; $('#evBal').html('借方 <b>'+nf2(d)+'</b>　貸方 <b>'+nf2(c)+'</b>　<span style="color:'+(ok?'#5B7F3A':'#DD5138')+';">'+(ok?'平衡':'不平衡')+'</span>');
}
/* 改科目代號 → 即時帶出科目名稱（先查已載入的科目表，沒有再向後端查含停用的全部科目） */
function evShowName($inp, name){
  var $d=$inp.siblings('.ev-nm'); if(!$d.length) $d=$('<div class="ev-nm" style="font-size:11.5px;"></div>').insertAfter($inp);
  if(name){ $d.css('color','#8a6d45').text(name); } else { $d.css('color','#DD5138').text('科目表查無此代號'); }
}
$(document).on('input change','.ev-code',function(){
  var $i=$(this), c=$.trim($i.val()), seq=($i.data('seq')||0)+1; $i.data('seq',seq);
  if(!/^\d{4,10}$/.test(c)){ $i.siblings('.ev-nm').remove(); return; }
  var hit=ACCT.filter(function(a){ return String(a.code)===c; })[0];
  if(hit){ evShowName($i, hit.name); return; }
  $.getJSON(API,{action:'vch_accounts'},function(r){
    if($i.data('seq')!==seq) return;                       // 打字很快時只採用最後一次查詢
    var all=(r&&r.all_accounts)||[], h=all.filter(function(a){ return String(a.code)===c; })[0];
    evShowName($i, h?h.name:'');
  });
});
$(document).on('click','#btnEvLineAdd',function(){ $('#evLines').append(evLineRow({side:'D'})); evBalance(); });
$(document).on('click','.ev-del',function(){ $(this).closest('tr').remove(); evBalance(); });
$(document).on('input change','#evLines input,#evLines select',evBalance);
$(document).on('click','#btnVSave',function(){
  var id=$(this).data('id'), d=$('#evDate').val(); if(!d){ toast('請填傳票日期', true); return; }
  var lines=[]; $('#evLines tr').each(function(){ var $t=$(this); var sa=evSA($t); lines.push({code:$.trim($t.find('.ev-code').val()),side:sa.side,amount:sa.amount,memo:(function(){ var $m=$t.find('.ev-memo'), sys=String($m.data('sys')||''), v=$.trim($m.val()); return sys?(sys+(v?' '+v:'')):$m.val(); })(),is_auto:$t.data('auto')}); });
  var post={csrf:CSRF,voucher_id:id,voucher_no:normNo($('#evNo').val(), d),voucher_date:d,note:$('#evNote').val()};
  if($('#evLines').length) post.lines=JSON.stringify(lines);
  $.post(API+'?action=vch_update',post,function(r){
    if(!r.ok){ toast(esc(r.error||'儲存失敗'), true); return; }
    toast('已儲存'); closeMask('mkV'); loadList();
  },'json').fail(function(x){ failMsg(x,'儲存失敗'); });
});
$(document).on('click','#btnVDel',function(){
  var id=$(this).data('id'), $b=$(this);
  if(!confirm('確定刪除這張傳票？刪除後無法復原，明細會釋放、可重新開立。')) return;
  $b.prop('disabled',true);
  $.post(API+'?action=vch_delete',{csrf:CSRF,voucher_id:id},function(r){
    if(!r.ok){ $b.prop('disabled',false); toast(esc(r.error||'刪除失敗'), true); return; }
    toast(esc(r.message)); closeMask('mkV'); loadList();
  },'json').fail(function(x){ $b.prop('disabled',false); failMsg(x,'刪除失敗'); });
});
})(jQuery);
</script>
</body>
</html>
