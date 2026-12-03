<?php
/**
 * views/ACC/erp_stmt_import.php — 匯入 ERP 客戶對帳單，以 ERP 為準更新網頁出貨明細
 *
 * 對應鍵：出貨單號 + 料號 + 數量（單價常被業務在對帳時改過，所以單價不是對應條件而是被更新的對象）。
 * 資料一律走 src/store/Acc_API.php（erp_stmt_upload / erp_stmt_apply），邏輯在 src/common/acc_erp_stmt_lib.php。
 */
session_start();
if (!isset($_SESSION['userName'])) {
    $_SESSION['lastpage'] = "../../views/ACC/erp_stmt_import.php";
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
<title>匯入ERP對帳單</title>
<link href="../../resource/css/bootstrap.css" rel="stylesheet">
<link href="../../resource/css/font-awesome.css" rel="stylesheet">
<link href="../../resource/css/nprogress.css" rel="stylesheet">
<link href="../../resource/css/custom.css" rel="stylesheet">
<link href="_acc_pages.css?v=<?= @filemtime(__DIR__ . '/_acc_pages.css') ?: time() ?>" rel="stylesheet">
<style>
.st-same{background:#EFE6D6;color:#8a6d45;}
.st-price{background:var(--a-acc);color:#fff;}
.st-qty{background:var(--a-bad);color:#fff;}
.st-erp_only{background:#8A5A2B;color:#fff;}
.st-adj{background:#F7E0BD;color:#5A3A12;}
.st-site_only{background:#C9B69F;color:#fff;}
.st-locked{background:#5b3a1e;color:#fff;}
.chg{color:var(--a-bad);font-weight:bold;}
.page-help-btn{margin-left:auto;height:30px;padding:0 12px;border:1px solid var(--a-line2);border-radius:15px;background:#fff;color:var(--a-ink);cursor:pointer;}
.help-doc{font-size:13.5px;line-height:1.9;color:var(--a-ink);}
.help-doc h5{margin:10px 0 2px;color:var(--a-brand);font-weight:bold;}
</style>
</head>
<body class="nav-sm">
<div class="container body">
<div class="main_container">
  <?php include '../partPage/sideAndTopBarMenu.html' ?>
  <div class="right_col" role="main">
    <div class="page-title" style="display:flex;align-items:center;flex-wrap:wrap;">
      <h2 style="margin:6px 0;"><i class="fa fa-upload" style="color:#F0A24B;"></i> 匯入ERP對帳單
        <small style="color:#8a6d45;">以 ERP 為準，依「出貨單號＋料號＋數量」更新網頁出貨明細的單價</small></h2>
      <button class="page-help-btn" id="btnHelp"><i class="fa fa-question-circle"></i> 使用說明</button>
    </div>
    <div class="clearfix"></div>

<?php if (!$perms['canView']): ?>
    <div class="a-noperm"><h4><i class="fa fa-lock"></i> 無會計模組檢閱權限</h4>
      <p>請洽管理者於「使用者權限設定」指派會計角色。</p></div>
<?php else: ?>
    <div class="a-bar">
      <span class="a-role" style="margin-left:0;margin-right:8px;">目前角色：<b><?= htmlspecialchars($roleLbl) ?></b></span>
      <label>ERP 客戶對帳單檔</label>
      <input type="file" id="stmtFile" accept=".xls,.xlsx" style="font-size:13px;">
      <button id="btnUpload" class="btn-warm"<?= $perms['canEdit'] ? '' : ' disabled' ?>><i class="fa fa-search"></i> 上傳並比對</button>
      <span style="margin-left:14px;border-left:1px solid #d8c9ad;padding-left:14px;display:inline-flex;align-items:center;gap:6px;flex-wrap:wrap;">
        <label style="margin:0;">批次（多客戶）</label>
        <input type="file" id="batchFiles" accept=".xls,.xlsx" multiple style="font-size:13px;max-width:220px;">
        <button id="btnBatchUp" class="btn-warm"<?= $perms['canEdit'] ? '' : ' disabled' ?>><i class="fa fa-th-list"></i> 批次上傳並比對</button>
        <button id="btnBatchOpen" style="display:none;"><i class="fa fa-window-restore"></i> 開啟批次視窗</button>
      </span>
      <a href="reconcile.php" style="margin-left:auto;text-decoration:none;"><button type="button"><i class="fa fa-balance-scale"></i> 對帳作業</button></a>
    </div>
    <div id="sumBox" style="display:none;">
      <div class="a-stat" id="sumStat"></div>
      <div id="sumWarn"></div>
      <div class="a-bar" style="background:#fff7e8;">
        <button id="btnToRecon" class="btn-warm" data-side="ar"><i class="fa fa-balance-scale"></i> 帶到對帳作業核對</button>
        <button id="btnToReconAp" class="btn-warm" data-side="ap" style="display:none;"><i class="fa fa-balance-scale"></i> 帶到應付對帳核對</button>
        <span id="reconTip" style="color:#8a6d45;font-size:13px;">自動開啟這家客戶、這個帳款月份的對帳底稿，把 ERP 對帳單的「本期應收合計」填入「對方紙本合計」，並把與 ERP 一致的明細自動標成「已對到」後暫存；核對無誤再按「確認正確」。建議先把單價／數量差異更新完再帶過去。</span>
      </div>
      <div class="a-bar" style="background:var(--a-bg2);">
        <label>狀態</label>
        <select id="fStatus">
          <option value="diff">有差異（單價／數量／查無）</option>
          <option value="all">全部</option>
          <option value="price">單價不同</option>
          <option value="qty">數量不同</option>
          <option value="erp_only">網頁查無（ERP 有）</option>
          <option value="site_only">ERP 沒有（網頁有）</option>
          <option value="locked">已鎖定</option>
          <option value="same">一致</option>
          <option value="return">只看退貨單</option>
          <option value="ar">只看應收（IS／IR）</option>
          <option value="ap">只看應付（J／II）</option>
        </select>
        <input type="text" id="fKw" placeholder="搜尋單號／料號" style="width:170px;">
        <button id="btnSelPrice">勾選全部單價差異</button>
        <button id="btnSelNone">清除勾選</button>
        <?php if ($perms['canEdit']): ?>
        <button id="btnApply" class="btn-warm" disabled><i class="fa fa-check"></i> 以 ERP 為準更新勾選的明細</button>
        <?php endif; ?>
        <span id="selInfo" style="color:#8a6d45;font-size:13px;"></span>
      </div>
      <div class="a-wrap" style="max-height:62vh;overflow:auto;">
        <table class="a-t" id="tblE">
          <thead><tr><th style="width:30px;"><input type="checkbox" id="ckAll"></th><th>狀態</th><th>出貨單號</th><th>ERP日期</th>
            <th>料號／品名規格（ERP）</th><th>ERP數量</th><th>網頁數量</th><th>ERP單價</th><th>網頁單價</th><th>金額差</th><th>備註</th></tr></thead>
          <tbody id="eBody"></tbody>
        </table>
      </div>
    </div>
<?php endif; ?>
  </div>
</div>
</div>

<div class="a-mask" id="mkTl"><div class="a-modal" style="width:1100px;">
  <div class="m-head"><i class="fa fa-link"></i>&nbsp;選擇要綁定的 BOM（製程移轉憑單）<span class="m-close" data-close="mkTl">✕</span></div>
  <div class="m-body" style="max-height:68vh;overflow:auto;">
    <div class="info" style="margin-bottom:8px;">ERP 對帳單沒有 BOM 號碼。系統用「這份對帳單的廠商＋料號」找可對應的 BOM 製程；剛好一筆的已自動綁定，下列是<b>沒有或有多筆</b>、需要你挑選的。每列只挑一個；不想新增就選「略過」。</div>
    <div id="tlList"></div>
  </div>
  <div class="m-foot"><button data-close="mkTl">取消</button> <button id="btnTlOk" class="btn-warm"><i class="fa fa-check"></i> 確定並新增</button></div>
</div></div>
<div class="a-mask" id="mkHelp"><div class="a-modal narrow">
  <div class="m-head"><i class="fa fa-question-circle"></i>&nbsp;使用說明<span class="m-close" data-close="mkHelp">✕</span></div>
  <div class="m-body help-doc">
    <h5>用途</h5>網頁上的出貨單可能跟 ERP 實際轉出的有誤差，這裡匯入 ERP 轉出的「客戶對帳單」（.xls／.xlsx，有規格或只有料號兩種都可），系統自動對應出貨單，並以 ERP 為準更新網頁。
    <h5>對應方式</h5>用「出貨單號＋料號＋數量」對應，單價不納入對應條件（業務常在對帳時改單價）。同一張出貨單裡同料號同數量出現多筆時，優先配對單價相同的，其餘依序配對。
    <h5>狀態說明</h5>
    <b>一致</b>：不需處理。<b>單價不同</b>：料號與數量相同、單價不同，預設可勾選更新。<b>數量不同</b>：只有料號對得上，數量（與單價）都不同，請確認後再勾選。<b>網頁查無</b>：ERP 有、網頁找不到這張出貨單或料號，可勾選後按「以 ERP 為準更新」自動新增出貨明細（料號對不到主檔如「模具費」，以品名建立）。<b>ERP 沒有</b>：網頁有、ERP 對帳單沒有，只提示。<b>已鎖定</b>：已有傳票，或發票已轉出／開立，不可修改。
    <h5>退貨單</h5>對帳單裡數量／金額為負、或單號 IR 開頭的明細視為退貨，會跟網頁退貨單（依單號＋料號＋數量）核對並標「退貨」。退貨單每天由 ERP 自動同步，數量為負、單價為正，金額＝數量×單價（負數）；單價或數量有差異時可勾選後按「以 ERP 為準更新」（網頁退貨單內部數量、單價存正數，金額由系統取負）；若顯示「網頁查無」，代表同步可能漏掉那筆退貨。
    <h5>應收與應付（依單號開頭自動分流）</h5>同一份 ERP 對帳單可同時含應收與應付，系統依單號開頭自動辨識，不必分開匯入：<b>IS／IR</b>＝應收（出貨單／退貨單）；<b>J</b>＝應付，對應「製程移轉憑單」（加工費）；<b>II</b>＝應付，對應採購進貨單（以進貨單上填的 ERP 進貨單號對應）。同時是客戶也是廠商的對象，兩種帳各自處理、互不混合。
    J 單可更新單價（數量不同時一併更新，加工費與稅額自動重算並留稽核）；II 單只更新單價，數量不同請回「申請採購」頁修改進貨；已有傳票或所屬對帳單已鎖帳的一律鎖定。J 單網頁查無時不會自動新增（移轉憑單來自 ERP 匯入）；II 單網頁查無時，勾選後按「以 ERP 為準更新」會補登成「無申請單據」的進貨單（在申請採購的單據列表，申請日欄會顯示「無單據」）。「帶到對帳作業核對」兩邊都支援：應收開客戶對帳底稿；應付（只有 J／II 時）開廠商應付對帳底稿，同一份檔兩種都有時會多一顆「帶到應付對帳核對」。帶過去前會先依 ERP 更正 J／II 單價、補登網頁查無的 II 進貨單（J 單只在 BOM 能唯一綁定時新增），並把與 ERP 數量與單價一致的移轉憑單與進貨單自動勾成「已對到」。
    <h5>帶到對帳作業</h5>比對完（或更新完）按「帶到對帳作業核對」，會自動開啟該客戶、該帳款月份的對帳底稿，並把 ERP 檔的「本期應收合計」填入「對方紙本合計」，差額一目了然；核對無誤再按「確認正確」鎖帳。對帳底稿的帳款月份依客戶結帳日自動判定。
    <h5>注意</h5>更新只改出貨明細的數量與單價；若該筆還在「草稿發票」中，草稿發票的金額會同步更新。每次更新都會留下紀錄（舊值→新值）。
    <h5>權限</h5>檢閱可上傳比對（不需寫入），更新需「會計登錄」以上。
  </div>
</div></div>
<div class="a-mask" id="mkBatch"><div class="a-modal" style="width:1380px;">
  <div class="m-head"><i class="fa fa-th-list"></i>&nbsp;批次處理 ERP 對帳單<span class="m-close" data-close="mkBatch">✕</span></div>
  <div class="m-body" style="max-height:72vh;">
    <style>
    .bb-steps{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin-bottom:8px;}
    .bb-step{border:1px solid #e3d4b8;border-radius:6px;background:#fff7e8;padding:8px 10px;display:flex;flex-direction:column;gap:6px;}
    .bb-step .t{font-size:12px;color:#8a6d45;}
    .bb-step .r{display:flex;gap:6px;align-items:center;flex-wrap:wrap;}
    .bb-step button{height:30px;}
    #bbWrap{overflow:auto;max-height:46vh;border:1px solid #e3d4b8;}
    #tblB{border-collapse:separate;border-spacing:0;margin:0;}
    #tblB thead th{position:sticky;top:0;z-index:3;background:#F7E0BD;white-space:nowrap;}
    #tblB tbody td{background:#fff;}
    #tblB th:nth-child(1),#tblB td:nth-child(1){position:sticky;left:0;z-index:2;min-width:34px;width:34px;}
    #tblB th:nth-child(2),#tblB td:nth-child(2){position:sticky;left:34px;z-index:2;min-width:210px;max-width:210px;box-shadow:2px 0 0 #e3d4b8;}
    #tblB thead th:nth-child(1),#tblB thead th:nth-child(2){z-index:4;}
    #tblB tbody tr.sel td{background:#FFF3D9;}
    .bb-step input[type=date]{width:136px;}
    </style>
    <div style="margin:0 0 8px;font-size:12.5px;color:#5b3a1e;">
      <b>同客戶同月有多份對帳單時：</b>
      <select id="bbMode" style="width:auto;min-width:260px;">
        <option value="split">分開開立（每份對帳單各開自己的發票、傳票）</option>
        <option value="merge">合併開立（同客戶同月合成一組發票、傳票）</option>
      </select>
      <span style="color:#8a6d45;">只有同客戶同月真的有 2 份以上才會生效；依「這份對帳單涵蓋哪些出貨單」分，與日期區間是否重疊無關。分開開立前請先對所有份數按「帶到對帳作業」，再一起鎖帳。</span>
    </div>
    <div class="bb-steps">
      <div class="bb-step"><div class="t">① 全部客戶</div>
        <div class="r"><button id="bbPrep" class="btn-warm"><i class="fa fa-balance-scale"></i> 帶到對帳作業</button>
        <button id="bbRefresh"><i class="fa fa-refresh"></i> 重新整理狀態</button></div>
        <label style="margin:0;font-size:12px;font-weight:normal;cursor:pointer;"><input type="checkbox" id="bbAutoSync" checked> 帶入時自動以 ERP 更正單價／補明細<br><span style="color:#8a6d45;">取消勾選＝先到「差異」欄逐客戶勾選要更新的明細</span></label></div>
      <div class="bb-step"><div class="t">② 勾選的客戶</div>
        <div class="r"><button id="bbLock" class="btn-warm"><i class="fa fa-lock"></i> 批次鎖帳</button></div></div>
      <div class="bb-step"><div class="t">③ 勾選的客戶・發票日期</div>
        <div class="r"><input type="date" id="bbInvAll"><button id="bbInvApply">套用全部</button>
        <input type="text" id="bbInvPre" maxlength="8" autocomplete="off" style="width:112px;text-transform:uppercase;" data-eg-hint="發票前 8 碼：2 英文＋6 數字（選填）">
        <span id="bbInvPreMsg" style="font-size:11.5px;"></span>
        <button id="bbInv" class="btn-warm"><i class="fa fa-file-text-o"></i> 批次開發票</button></div></div>
      <div class="bb-step"><div class="t">④ 勾選的客戶・傳票日期</div>
        <div class="r"><input type="date" id="bbVchAll"><button id="bbVchApply">套用全部</button>
        <button id="bbVch" class="btn-warm"><i class="fa fa-book"></i> 批次轉傳票</button></div></div>
    </div>

    <div style="color:#8a6d45;font-size:12.5px;margin-bottom:6px;">
      ①會先依 ERP 更正單價、補上網頁漏掉的出貨明細，再把與 ERP 一致的明細標成「已對到」暫存；點客戶名稱可另開分頁核對（核對完回來按「重新整理狀態」）。
      ②只鎖已對到的明細，沒對到的會移出底稿。③發票日期可各別填。④傳票只需填 ERP 流水號（1~3 碼，欄位下方即時顯示完整號碼，年月日取自該列傳票日期），填完離開欄位會依號碼由舊到新排序。發票號碼可選填（2 英文＋8 數字），有填就直接標為已開立。上方日期改了就全部套用同一天。
      金額欄「ERP 檔」是檔內明細合計；「已對到」是網頁對帳底稿中已勾選對到的明細，兩邊不同代表還有差異要核對。</div>
    <div style="margin-bottom:6px;"><input type="text" id="bbKw" placeholder="篩選：客戶編號／客戶名稱／檔名（可打一部分）" style="width:320px;" autocomplete="off"> <span id="bbCnt" style="color:#8a6d45;font-size:12px;"></span> <span id="bbSelCnt" style="margin-left:10px;font-weight:bold;color:#5b3a1e;"></span></div>
    <div id="bbWrap"><table class="a-t" id="tblB">
      <thead><tr><th style="width:28px;"><input type="checkbox" id="bbAll"></th><th>客戶／檔案</th><th>帳款月</th>
        <th>ERP 未稅</th><th>ERP 稅金</th><th>ERP 含稅</th>
        <th>已對到 未稅</th><th>稅金</th><th>含稅</th><th>未對到</th><th>差異</th>
        <th>底稿</th><th>發票</th><th>傳票</th><th>發票日期</th><th>發票號碼</th><th>傳票日期</th><th>ERP傳票號碼（只填流水號）</th><th>結果</th></tr></thead>
      <tbody id="bbBody"></tbody></table></div>
  </div>
</div></div>
<div class="a-mask" id="mkBDiff" style="z-index:100000;"><div class="a-modal" style="width:1180px;">
  <div class="m-head"><i class="fa fa-exchange"></i>&nbsp;<span id="bdTitle">差異明細</span><span class="m-close" data-close="mkBDiff">✕</span></div>
  <div class="m-body" style="max-height:68vh;">
    <div style="margin-bottom:8px;font-size:12.5px;color:#8a6d45;">勾選要「以 ERP 為準」更新的明細（單價／數量改成 ERP 的值、網頁查無的依 ERP 新增）；已鎖定或網頁資料被改過的會自動略過。</div>
    <div style="margin-bottom:6px;"><button id="bdSelAll">全選可更新</button> <button id="bdSelNone">全不選</button> <span id="bdSelN" style="margin-left:8px;font-weight:bold;color:#5b3a1e;"></span></div>
    <div style="overflow:auto;max-height:50vh;"><table class="a-t"><thead><tr><th style="width:28px;"></th><th>狀態</th><th>單號</th><th>日期</th><th>品名規格</th><th>ERP數量</th><th>網頁數量</th><th>ERP單價</th><th>網頁單價</th></tr></thead><tbody id="bdBody"></tbody></table></div>
  </div>
  <div class="m-foot"><button id="bdApply" class="btn-warm" disabled><i class="fa fa-check"></i> 以 ERP 為準更新勾選明細</button> <button data-close="mkBDiff">關閉</button></div>
</div></div>
<div class="a-mask" id="mkWarn" style="z-index:100001;"><div class="a-modal narrow">
  <div class="m-head" style="background:#DD5138;color:#fff;"><i class="fa fa-exclamation-triangle"></i>&nbsp;有對帳單對應不到客戶<span class="m-close" data-close="mkWarn">✕</span></div>
  <div class="m-body" id="warnBody" style="font-size:13.5px;line-height:1.7;"></div>
  <div class="m-foot"><button data-close="mkWarn">知道了</button></div>
</div></div>
<div class="a-msg" id="msg"></div>

<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/fastclick.js"></script>
<script src="../../resource/js/nprogress.js"></script>
<script src="../../resource/js/custom.min.js"></script>
<script src="../../resource/js/eg_input_rules.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_input_rules.js') ?: time() ?>"></script>
<script>
$(document).ready(function () { $('#sidebar-menu').css('visibility', 'visible'); });
(function ($) {
'use strict';
var API='../../src/store/Acc_API.php', CSRF='', TOKEN='', ENT=[], SEL={}, KEEP={};
var ST={same:'一致',price:'單價不同',qty:'數量不同',erp_only:'網頁查無',site_only:'ERP沒有',locked:'已鎖定',adj:'人工加項'};
function esc(s){ return String(s==null?'':s).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];}); }
function nf(n){ return Math.round(Number(n)||0).toLocaleString('en-US'); }
function np(n){ return n==null?'':String(parseFloat(Number(n).toFixed(4))); }
function toast(m,bad){ var $m=$('#msg').removeClass('ok bad').addClass(bad?'bad':'ok').html(m).stop(true,true).fadeIn(150);
  clearTimeout($m.data('t')); $m.data('t',setTimeout(function(){ $m.fadeOut(400); },bad?8000:4000)); }
function openMask(id){ $('#'+id).addClass('show'); } function closeMask(id){ $('#'+id).removeClass('show'); }
/* 批次視窗內的逐列輸入欄：Enter 只代表「這一欄打完」，不觸發「帶到對帳作業」等主要動作鈕
   （綁在 #mkBatch 上，比共用檔 eg_input_rules.js 的 document 委派先處理；已 preventDefault 共用檔就不插手） */
document.getElementById('mkBatch').addEventListener('keydown',function(e){
  if(e.key!=='Enter'||e.isComposing) return;
  var t=e.target;
  if(!t||t.tagName!=='INPUT'||!/^(bdi|bin|bdv|bvn)$/.test(t.className.split(' ')[0])) return;
  e.preventDefault();
  t.dispatchEvent(new Event('change',{bubbles:true}));
  /* 發票日期→發票號碼→傳票日期→ERP傳票號碼：Enter 跳到同列下一個輸入框；ERP傳票號碼是最後一欄，停在原處 */
  if(!/^(bdi|bin|bdv)$/.test(t.className.split(' ')[0])) return;
  var tr=t.closest('tr'), ins=tr?tr.querySelectorAll('input.bdi,input.bin,input.bdv,input.bvn'):[];
  for(var i=0;i<ins.length;i++){ if(ins[i]===t && ins[i+1]){ ins[i+1].focus(); if(ins[i+1].select) try{ins[i+1].select();}catch(x){} break; } }
});
$(document).on('click','[data-close]',function(){ closeMask($(this).data('close')); });
$(document).on('click','.a-mask',function(e){ if(e.target===this) $(this).removeClass('show'); });
$('#btnHelp').on('click',function(){ openMask('mkHelp'); });
$.getJSON(API,{action:'meta'},function(r){ if(r.ok) CSRF=r.csrf; });

/* 重新選檔就清空上一份比對結果，避免誤以為新檔已上傳比對 */
function clearResult(){
  TOKEN=''; ENT=[]; SEL={}; KEEP={};
  $('#sumBox').hide(); $('#sumStat,#sumWarn,#eBody').empty(); $('#ckAll').prop('checked',false); upd();
}
$('#stmtFile').on('change',clearResult);
$('#btnUpload').on('click',function(){
  var f=$('#stmtFile')[0].files[0];
  if(!f){ toast('請先選擇 ERP 對帳單檔案', true); return; }
  if(!/\.xlsx?$/i.test(f.name)){ toast('只接受 .xls 或 .xlsx 檔案', true); return; }
  clearResult();
  var fd=new FormData(); fd.append('file',f); fd.append('csrf',CSRF);
  var $b=$(this).prop('disabled',true).html('<i class="fa fa-spinner fa-spin"></i> 比對中…');
  $.ajax({url:API+'?action=erp_stmt_upload',method:'POST',data:fd,processData:false,contentType:false,dataType:'json'})
  .done(function(r){
    $b.prop('disabled',false).html('<i class="fa fa-search"></i> 上傳並比對');
    if(!r.ok){ toast(esc(r.error||'比對失敗'), true); return; }
    TOKEN=r.token; ENT=r.entries||[]; SEL={}; KEEP={};
    var s=r.summary||{};
    $('#sumStat').html('<div><b>'+esc(r.customer_id)+' '+esc(r.customer_name)+'</b> <span class="l">'+esc(r.range)+'</span></div><div class="sep"></div>'
      +'<div><span class="n">'+nf(r.line_cnt)+'</span> <span class="l">ERP 明細</span></div>'
      +'<div><span class="n">'+nf(s.same)+'</span> <span class="l">一致</span></div>'
      +'<div><span class="n bad">'+nf(s.price)+'</span> <span class="l">單價不同</span></div>'
      +'<div><span class="n bad">'+nf(s.qty)+'</span> <span class="l">數量不同</span></div>'
      +'<div><span class="n bad">'+nf(s.erp_only)+'</span> <span class="l">網頁查無</span></div>'
      +'<div><span class="n">'+nf(s.site_only)+'</span> <span class="l">ERP沒有</span></div>'
      +'<div><span class="n">'+nf(s.locked)+'</span> <span class="l">已鎖定</span></div>'
      +'<div><span class="n">'+nf(s.adj)+'</span> <span class="l">人工加項（折扣）</span></div>'
      +'<div><span class="n">'+nf((r.entries||[]).filter(function(e){return e.kind==='return';}).length)+'</span> <span class="l">退貨列（僅核對）</span></div>'
      +'<div><span class="n">'+nf((r.entries||[]).filter(function(e){return e.kind==='tlog'||e.kind==='purc';}).length)+'</span> <span class="l">應付列（J／II）</span></div>'
      +'<div class="sel">已選 <b id="selN">0</b> 筆</div>');
    var w='';
    if(r.declared_total!=null && Math.abs(r.declared_total-r.lines_amount)>0.5)
      w+='<div class="warn">檔案明細金額合計 '+nf(r.lines_amount)+' 與檔內「本期應收合計」'+nf(r.declared_total)+' 不符，可能有明細沒讀到，請確認檔案。</div>';
    if(r.declared_total!=null && Math.abs(r.declared_total-r.lines_amount)<=0.5)
      w+='<div class="info">檔案明細合計 '+nf(r.lines_amount)+' 與「本期應收合計」相符，涵蓋 '+nf(r.is_numbers)+' 張出貨單。</div>';
    $('#sumWarn').html(w);
    ENT.forEach(function(e,i){ if(canPick(e)) SEL[i]=1; });   // 比對完自動勾選全部差異，直接按「以 ERP 為準更新」
    $('#sumBox').show(); render(); paintReconBtns();
  }).fail(function(x){
    $b.prop('disabled',false).html('<i class="fa fa-search"></i> 上傳並比對');
    var m='比對失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m), true);
  });
});

function visible(){
  var f=$('#fStatus').val(), kw=($('#fKw').val()||'').trim().toLowerCase();
  return ENT.map(function(e,i){ e._i=i; return e; }).filter(function(e){
    var st=e.lock?'locked':e.status;
    if(e._gone) return false;
    if(f==='return'){ if(e.kind!=='return') return false; }
    else if(f==='ap'){ if(e.kind!=='tlog' && e.kind!=='purc') return false; }
    else if(f==='ar'){ if(e.kind==='tlog' || e.kind==='purc') return false; }
    else if(f==='diff'){ if(st==='same') return false; }
    else if(f!=='all' && st!==f) return false;
    if(kw && (e.no+' '+e.erp_spec+' '+e.site_part).toLowerCase().indexOf(kw)<0) return false;
    return true;
  });
}
function canPick(e){
  if((e.kind==='ship'||e.kind==='purc'||e.kind==='tlog') && e.status==='erp_only' && e.erp_qty>0) return true;   // 網頁查無：勾選後自動新增出貨明細／補登進貨單
  if(e.kind==='return' && e.status==='erp_only' && e.erp_qty) return true;   // 網頁查無的退貨：勾選後自動新增退貨明細
  if(e.status==='site_only') return (e.kind==='ship'&&!!e.is_id) || (e.kind==='return'&&!!e.ir_id);   // ERP 沒有：勾選後可刪除網頁這筆
  if(e.lock || !(e.status==='price'||e.status==='qty')) return false;
  if(e.kind==='return') return !!e.ir_id;
  if(e.kind==='tlog') return !!e.tl_id;
  if(e.kind==='purc') return !!e.rcpt_id && e.status==='price';
  return !!e.is_id;
}
function render(){
  var list=visible(), h='';
  if(!list.length) h='<tr><td colspan="11" style="padding:22px;color:#8a6d45;">沒有符合條件的資料</td></tr>';
  list.forEach(function(e){
    var st=e.lock?'locked':e.status;
    var diff=(e.erp_amount!=null && e.site_qty!=null)? (e.erp_amount - e.site_qty*e.site_price) : null;
    var qchg=(e.erp_qty!=null && e.site_qty!=null && Math.abs(e.erp_qty)!==Math.abs(e.site_qty));
    var pchg=(e.erp_price!=null && e.site_price!=null && Math.abs(e.erp_price-e.site_price)>0.00005);
    var note=e.lock?esc(e.lock):(st==='erp_only'?'網頁沒有這張出貨單／料號，可勾選後按「以 ERP 為準更新」自動新增':(st==='site_only'?'ERP 對帳單沒有這筆；勾選後按「以 ERP 為準更新」會刪除網頁這筆（已有傳票／發票／對帳底稿者略過）':(st==='qty'?'數量不同，請確認':'')));
    if(e.kind==='adj'){
      note='<label style="cursor:pointer;font-weight:600;"><input type="checkbox" class="adjEx"'+(KEEP[e.erp_row]?'':' checked')+' data-row="'+e.erp_row+'"> 排除（不計入核對合計）</label>'
        +'<br><span style="font-weight:400;">人工加項：給客戶對帳用，網頁出貨單沒有這筆；折扣會在開立發票時依客戶設定自動建立，勾排除才不會因此差額鎖不了帳</span>';
    }
    if(e.kind==='tlog' && !e.lock){
      note=(st==='erp_only'?(e.erp_qty>0?'網頁沒有這張製程移轉憑單，勾選後按「以 ERP 為準更新」可新增（自動綁定廠商與料號；BOM 只有一筆符合時自動綁，否則請你挑）':'這一列沒有品名／數量／單價（品名欄只有「'+esc(e.erp_spec)+'」，疑似備註或小計列），不新增；ERP 金額欄是 '+nf(e.erp_amount)+'，請對照 ERP 原檔確認'):(st==='site_only'?'網頁有、ERP 對帳單沒有':(st==='same'?'':'製程移轉憑單：勾選後可「以 ERP 為準更新」單價'+(st==='qty'?'與數量':''))));
    }
    if(e.kind==='purc' && !e.lock){
      note=(st==='erp_only'?'網頁沒有這張進貨單，勾選後按「以 ERP 為準更新」會補登成「無申請單據」的進貨單':(st==='site_only'?'網頁有、ERP 對帳單沒有':(st==='same'?'':(st==='qty'?'數量不同，請到申請採購頁修改進貨':'採購進貨單：勾選後可「以 ERP 為準更新」單價'))));
    }
    if(e.kind==='return'){
      note='退貨單：數量為負、單價為正，金額＝數量×單價（負數）'+(st==='erp_only'?'（網頁查無這筆退貨，可勾選後按「以 ERP 為準更新」自動新增）':(st==='site_only'?'（網頁有、ERP 對帳單沒有；勾選後按「以 ERP 為準更新」會刪除網頁這筆）':(st==='same'?'':'（勾選後可「以 ERP 為準更新」）')));
    }
    h+='<tr data-i="'+e._i+'" class="'+(SEL[e._i]?'on':'')+'">'
      +'<td>'+(canPick(e)?'<input type="checkbox" class="ck"'+(SEL[e._i]?' checked':'')+'>':'')+'</td>'
      +'<td><span class="pill st-'+st+'">'+ST[st]+'</span></td>'
      +'<td>'+(e.kind==='return'?'<span class="pill st-site_only" style="margin-right:4px;">退貨</span>':'')+(e.kind==='tlog'?'<span class="pill st-price" style="margin-right:4px;">應付·移轉</span>':'')+(e.kind==='purc'?'<span class="pill st-price" style="margin-right:4px;">應付·進貨</span>':'')+esc(e.no)+'</td><td>'+esc(e.erp_date||e.site_date)+'</td>'
      +'<td class="l">'+esc(e.erp_spec||e.site_part)+'</td>'
      +'<td class="r'+(qchg?' chg':'')+'">'+(e.erp_qty==null?'':nf(e.erp_qty))+'</td>'
      +'<td class="r">'+(e.site_qty==null?'':nf(e.site_qty))+'</td>'
      +'<td class="r'+(pchg?' chg':'')+'">'+np(e.erp_price)+'</td>'
      +'<td class="r">'+np(e.site_price)+'</td>'
      +'<td class="r'+(diff&&Math.abs(diff)>0.5?' chg':'')+'">'+(diff==null?'':nf(diff))+'</td>'
      +'<td class="l">'+note+'</td></tr>';
  });
  $('#eBody').html(h); upd();
}
function SELIDX(st){ return Object.keys(SEL).map(Number).filter(function(i){ return ENT[i].status===st; }); }
function upd(){
  var n=Object.keys(SEL).length; $('#selN').text(n); $('#selInfo').text(n? '':'');
  $('#btnApply').prop('disabled', n===0);
}
$('#fStatus,#fKw').on('input change',render);
// 只更新 Qty／Unit_price，不碰任何綁定（訂單／製令／報價對應）；數量不同的可能牽動綁定分配，不自動改
/* 這份檔有哪些帳：IS／IR＝應收、J／II＝應付。兩種都有就出現兩顆「帶到對帳」鈕，只有應付時預設鈕改帶應付 */
function reconSides(){
  return {ar:ENT.some(function(e){ return e.kind==='ship'||e.kind==='return'; }), ap:ENT.some(function(e){ return e.kind==='tlog'||e.kind==='purc'; })};
}
function paintReconBtns(){
  var s=reconSides(), onlyAp=s.ap&&!s.ar;
  $('#btnToRecon').data('side', onlyAp?'ap':'ar').html('<i class="fa fa-balance-scale"></i> '+(onlyAp?'帶到應付對帳核對':'帶到對帳作業核對'));
  $('#btnToReconAp').toggle(s.ar&&s.ap);
  $('#reconTip').text(onlyAp
    ? '自動開啟這家廠商、這個帳款月份的應付對帳底稿（移轉憑單 J、進貨單 II），把 ERP 的合計填入「對方紙本合計」，並把與 ERP 一致的明細自動勾成「已對到」後暫存；核對無誤再按「確認正確」。'
    : '自動開啟這家客戶、這個帳款月份的對帳底稿，把 ERP 對帳單的「本期應收合計」填入「對方紙本合計」，並把與 ERP 一致的明細自動標成「已對到」後暫存；核對無誤再按「確認正確」。建議先把單價／數量差異更新完再帶過去。'
      +(s.ap?'　這份檔同時有應付（J／II）明細，請另按「帶到應付對帳核對」。':''));
}
function autoSyncPrice(done){
  var idx=[];
  ENT.forEach(function(e,i){
    if(e.kind==='ship' && e.is_id && e.status==='price' && (!e.lock||e.lock==='已鎖定')) idx.push(i);
    else if((e.kind==='tlog'||e.kind==='purc') && e.status==='price' && !e.lock && (e.tl_id||e.rcpt_id)) idx.push(i);
  });
  var hasNew=ENT.some(function(e){ return (e.kind==='ship'||e.kind==='tlog'||e.kind==='purc') && e.status==='erp_only' && e.erp_qty>0; });
  if(!idx.length && !hasNew){ done(0,[]); return; }
  $.post(API+'?action=erp_stmt_sync',{csrf:CSRF,token:TOKEN},function(r){
    if(!r.ok){ toast(esc(r.error||'同步單價失敗'), true); done(-1,[]); return; }
    idx.forEach(function(i){
      var e=ENT[i], sk=(r.skipped||[]).some(function(s){ return s.indexOf(e.no+' '+e.site_part)===0; });
      if(!sk){ e.status='same'; e.site_price=e.erp_price; }
    });
    SEL={}; render(); done(r.updated||0, r.skipped||[], r.created||0);
  },'json').fail(function(){ toast('同步單價失敗', true); done(-1,[]); });
}
$('#btnToRecon,#btnToReconAp').on('click',function(){
  var side=$(this).data('side')||'ar';
  var $b=$('#btnToRecon,#btnToReconAp').prop('disabled',true);
  var w=window.open('','_blank');   // 先在點擊當下開好分頁，免得非同步回來後被彈出視窗封鎖擋掉
  autoSyncPrice(function(n,sk,cr){
  if(n<0){ $b.prop('disabled',false); if(w) w.close(); return; }
  if(n>0||sk.length||cr) toast('已先依 ERP 同步：更正 '+n+' 筆單價'+(cr?'、自動新增 '+cr+' 筆出貨明細':'')+(sk.length?'；略過 '+sk.length+' 筆：'+sk.slice(0,3).map(esc).join('；'):'')+'（出貨單備註已註記）', false);
  $.post(API+'?action=erp_stmt_recon_link',{token:TOKEN,side:side,keep_adj:JSON.stringify(Object.keys(KEEP).map(Number))},function(r){
    $b.prop('disabled',false);
    if(!r.ok){ toast(esc(r.error||'無法帶入'), true); if(w) w.close(); return; }
    // 注意：此時已先開了空白分頁（成為前景分頁），本頁的 confirm() 會被瀏覽器直接抑制並回 false，所以只用提示，不再詢問
    if(r.multi_party||r.multi_month) toast('這份對帳單涵蓋'+(r.multi_party?'多個客戶名稱':'')+(r.multi_party&&r.multi_month?'、':'')+(r.multi_month?'多個帳款月份':'')
      +'，已以筆數最多的「'+esc(r.party_id)+'／'+esc(r.bm)+'」開啟', false);
    var url='reconcile.php?side='+(r.side==='ap'?'ap':'ar')+'&party_id='+encodeURIComponent(r.party_id)+'&bm='+encodeURIComponent(r.bm)
      +(r.their_total==null?'':'&their='+encodeURIComponent(r.their_total))+'&erp='+encodeURIComponent(r.token)
      +(r.date_from&&r.date_to?'&rg_from='+encodeURIComponent(r.date_from)+'&rg_to='+encodeURIComponent(r.date_to):'');
    if(w) w.location=url; else window.open(url,'_blank');
  },'json').fail(function(x){ $b.prop('disabled',false); if(w) w.close(); var m='無法帶入'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m), true); });
  });
});
$(document).on('change','.adjEx',function(){
  var r=$(this).data('row'); if(this.checked) delete KEEP[r]; else KEEP[r]=1;
});
$(document).on('change','.ck',function(){
  var i=$(this).closest('tr').data('i');
  if(this.checked) SEL[i]=1; else delete SEL[i];
  $(this).closest('tr').toggleClass('on',this.checked); upd();
});
$('#ckAll').on('change',function(){
  var on=this.checked;
  $('#eBody .ck').each(function(){ var i=$(this).closest('tr').data('i');
    $(this).prop('checked',on).closest('tr').toggleClass('on',on); if(on) SEL[i]=1; else delete SEL[i]; });
  upd();
});
$('#btnSelPrice').on('click',function(){
  ENT.forEach(function(e,i){ if(canPick(e)&&e.status==='price') SEL[i]=1; }); render();
});
$('#btnSelNone').on('click',function(){ SEL={}; $('#ckAll').prop('checked',false); render(); });
$('#btnApply').on('click',function(){
  var newIdx=SELIDX('erp_only');
  var delIdx=Object.keys(SEL).map(Number).filter(function(i){ return ENT[i].status==='site_only'; });
  var idx=Object.keys(SEL).map(Number).filter(function(i){ return ENT[i].status!=='erp_only' && ENT[i].status!=='site_only'; });
  var ids=idx.filter(function(i){ return ENT[i].kind==='ship'; }).map(function(i){ return ENT[i].is_id; });
  var irIds=idx.filter(function(i){ return ENT[i].kind==='return'; }).map(function(i){ return ENT[i].ir_id; });
  var tlIds=idx.filter(function(i){ return ENT[i].kind==='tlog'; }).map(function(i){ return ENT[i].tl_id; });
  var puIds=idx.filter(function(i){ return ENT[i].kind==='purc'; }).map(function(i){ return ENT[i].rcpt_id; });
  var nPur=newIdx.filter(function(i){ return ENT[i].kind==='purc'; }).length;
  var nRet=newIdx.filter(function(i){ return ENT[i].kind==='return'; }).length;
  if(!ids.length && !irIds.length && !newIdx.length && !tlIds.length && !puIds.length && !delIdx.length) return;
  var q=idx.filter(function(i){ return ENT[i].status==='qty'; }).length;
  if(!confirm((delIdx.length?'⚠ 刪除 '+delIdx.length+' 筆「ERP 沒有」的網頁明細（出貨／退貨，數量回到原訂單，無法復原）\n':'')
    +(ids.length||irIds.length?'以 ERP 為準更新 '+ids.length+' 筆出貨明細'+(irIds.length?'、'+irIds.length+' 筆退貨明細':'')+'\n':'')
    +(tlIds.length?'更新 '+tlIds.length+' 筆製程移轉憑單（應付）\n':'')
    +(puIds.length?'更新 '+puIds.length+' 筆採購進貨單單價（應付）\n':'')
    +(newIdx.length-nPur-nRet>0?'依 ERP 新增 '+(newIdx.length-nPur-nRet)+' 筆網頁查無的出貨明細（料號對不到主檔者以品名建立，備註註記「匯入ERP自動新增」）\n':'')
    +(nRet?'依 ERP 新增 '+nRet+' 筆網頁查無的退貨明細（數量、單價以正數存放，金額由系統取負）\n':'')
    +(nPur?'補登 '+nPur+' 筆網頁查無的採購進貨明細（建立「無申請單據」的進貨單，之後可再補掛採購單）\n':'')
    +(q?('其中 '+q+' 筆是「數量不同」，數量與單價都會改成 ERP 的值。\n'):'')
    +'（已鎖定或網頁資料已被改過的會自動略過）\n確定執行？')) return;
  var $b=$(this).prop('disabled',true);
  var nTl=newIdx.filter(function(i){ return ENT[i].kind==='tlog'; });
  var doApply=function(picks){
  $.post(API+'?action=erp_stmt_apply',{csrf:CSRF,token:TOKEN,tl_pick:JSON.stringify(picks||{}),is_ids:JSON.stringify(ids),ir_ids:JSON.stringify(irIds),tl_ids:JSON.stringify(tlIds),rcpt_ids:JSON.stringify(puIds),new_idx:JSON.stringify(newIdx),del_idx:JSON.stringify(delIdx)},function(r){
    $b.prop('disabled',false);
    if(!r.ok){ toast(esc(r.error||'更新失敗'), true); return; }
    toast('<b>'+esc(r.message)+'</b>'+((r.skipped&&r.skipped.length)?'<br>'+r.skipped.map(esc).join('<br>'):''), !!(r.skipped&&r.skipped.length&&!r.updated));
    // 新增成功的列改成一致（被略過的維持網頁查無）
    newIdx.forEach(function(i){
      var e=ENT[i], sk=(r.skipped||[]).some(function(s){ return s.indexOf(e.no+' '+e.erp_spec)===0; });
      if(!sk){ e.status='same'; e.site_qty=e.erp_qty; e.site_price=e.erp_price; e.site_part=e.erp_spec; }
    });
    // 已刪除的列：從畫面移除（被略過的保留）
    var gone={};
    delIdx.forEach(function(i){
      var e=ENT[i], sk=(r.skipped||[]).some(function(s){ return s.indexOf(e.no+' '+e.site_part)===0; });
      if(!sk) gone[i]=1;
    });
    if(Object.keys(gone).length){
      ENT.forEach(function(e,i){ if(gone[i]) e._gone=true; });
    }
    // 已更新的列改成一致
    idx.forEach(function(i){
      var e=ENT[i]; if(e.status==='price'||e.status==='qty'){
        var skipped=(r.skipped||[]).some(function(s){ return s.indexOf(e.no+' '+e.site_part)===0; });
        if(!skipped){ e.status='same'; e.site_qty=e.erp_qty; e.site_price=e.erp_price; }
      }
    });
    SEL={}; render();
  },'json').fail(function(x){ $b.prop('disabled',false); var m='更新失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m), true); });
  };
  if(!nTl.length){ doApply({}); return; }
  // 新增 J 單前先找 BOM：剛好一筆的後端自動綁定；沒有或多筆的請使用者挑
  $.post(API+'?action=erp_stmt_tl_cands',{csrf:CSRF,token:TOKEN,idx:JSON.stringify(nTl)},function(r){
    if(!r.ok){ $b.prop('disabled',false); toast(esc(r.error||'查詢 BOM 失敗'), true); return; }
    var need=Object.keys(r.cands||{}).filter(function(i){ return !r.cands[i].auto; });
    if(!need.length){ doApply({}); return; }
    openTlPicker(r.cands, need, doApply, function(){ $b.prop('disabled',false); });
  },'json').fail(function(x){ $b.prop('disabled',false); var m='查詢 BOM 失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m), true); });
});
var TLPICK={ ok:null, cancel:null };
function openTlPicker(cands, need, onOk, onCancel){
  var h='';
  need.forEach(function(i){
    var c=cands[i], rows='';
    (c.cands||[]).forEach(function(x){
      rows+='<tr><td><input type="radio" name="tlp'+i+'" value="'+esc(x.bom+'|'+x.sn)+'"></td>'
        +'<td>'+esc(x.bom)+'</td><td>'+esc(x.part)+'</td><td class="r'+(x.qty_match?'':' chg')+'">'+nf(x.sqty)+'</td>'
        +'<td>'+esc((x.process_name||'')+(x.process_no!=null?'（'+x.process_no+'）':''))+'</td><td>'+esc(x.od||'')+'</td><td>'+esc(x.client||'')+'</td>'
        +'<td class="l">'+(x.qty_match?'數量相符 ':'')+(x.logged?'已有 '+x.logged+' 張移轉單':'')+'</td></tr>';
    });
    if(!rows) rows='<tr><td colspan="8" class="l" style="color:#8a6d45;">找不到可對應的 BOM（這份對帳單的廠商＋料號在 BOM 製程裡沒有符合的），只能略過</td></tr>';
    h+='<div style="margin:0 0 12px;"><div style="font-weight:600;margin-bottom:4px;">'+esc(c.no)+'　'+esc(c.spec)+'　數量 '+nf(c.qty)+' × 單價 '+np(c.price)+'　'+(c.cands.length?('共 '+c.cands.length+' 筆可對應'):'')+'</div>'
      +'<table class="a-t"><thead><tr><th style="width:30px;"></th><th>BOM 號碼</th><th>料號</th><th>數量</th><th>製程</th><th>發包日</th><th>客戶</th><th>備註</th></tr></thead><tbody>'+rows
      +'<tr><td><input type="radio" name="tlp'+i+'" value="-"'+((c.cands||[]).length?'':' checked')+'></td><td colspan="7" class="l">略過這一列（不新增）</td></tr></tbody></table></div>';
  });
  $('#tlList').html(h);
  TLPICK.ok=function(){
    var picks={}, miss=0;
    need.forEach(function(i){ var v=$('input[name=tlp'+i+']:checked').val(); if(v==null) miss++; else picks[i]=v; });
    if(miss){ toast('還有 '+miss+' 筆沒有選擇 BOM（不想新增請選「略過」）', true); return; }
    closeMask('mkTl'); TLPICK.cancel=null; onOk(picks);
  };
  TLPICK.cancel=onCancel;
  openMask('mkTl');
}
$('#btnTlOk').on('click',function(){ if(TLPICK.ok) TLPICK.ok(); });
$(document).on('click','#mkTl [data-close]',function(){ if(TLPICK.cancel){ var f=TLPICK.cancel; TLPICK.cancel=null; f(); } });
/* ═══ 批次 ═══ */
var BR=[], TODAY=(function(){var d=new Date();return d.getFullYear()+'-'+('0'+(d.getMonth()+1)).slice(-2)+'-'+('0'+d.getDate()).slice(-2);})();
function bPost(act,data,cb,fail){
  data=$.extend({csrf:CSRF},data);
  $.post(API+'?action='+act,data,function(r){ if(!r.ok){ fail(r.error||'失敗'); return; } cb(r); },'json')
   .fail(function(x){ var m='失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} fail(m); });
}
/* 同客戶同月同側有幾份對帳單；≥2 份且選「分開開立」時，發票／傳票／狀態都只看這份對帳單自己的明細（帶 token） */
function grpN(r){
  if(!r||!r.ok||!r.party_id) return 1;
  return BR.filter(function(x){ return x.ok&&x.party_id===r.party_id&&x.bm===r.bm&&(x.side||'ar')===(r.side||'ar'); }).length;
}
function grpNo(r){
  var l=BR.filter(function(x){ return x.ok&&x.party_id===r.party_id&&x.bm===r.bm&&(x.side||'ar')===(r.side||'ar'); });
  return l.indexOf(r)+1;
}
function bySplit(r){ return $('#bbMode').val()==='split'&&grpN(r)>1; }
function stTxt(st){
  if(!st) return {sheet:'—',inv:'—',vch:'—'};
  var sh={none:'未建立',draft:'暫存中',confirmed:'已鎖帳'}[st.sheet_status]||st.sheet_status;
  var inv=(st.invoices||[]).length?('<span class="pill st-same">已開 '+st.invoices.length+' 張</span>'):'—';
  var vch=(st.vouchers||[]).length?('<span class="pill st-same">'+esc(st.vouchers.map(function(v){return v.voucher_no||'(未填號)';}).join('、'))+'</span>'):'—';
  return {sheet:'<span class="pill '+(st.sheet_status==='confirmed'?'st-locked':(st.sheet_status==='draft'?'st-price':'st-site_only'))+'">'+sh+'</span>',inv:inv,vch:vch};
}
/* 只輸入 1~3 碼＝流水號 → V-民國年3碼＋MMDD＋流水3碼（年月日取自該列傳票日期）；其餘（7／10 碼或完整號碼）交後端補齊 */
function vFull(r){
  var n=String(r.vch_no||'').trim().toUpperCase(), d=String(r.vch_date||'');
  if(!n) return '';
  var m=d.match(/^(\d{4})-(\d{2})-(\d{2})$/);
  if(/^\d{1,3}$/.test(n)&&m) return 'V-'+('00'+(parseInt(m[1],10)-1911)).slice(-3)+m[2]+m[3]+('00'+n).slice(-3);
  if(/^\d{10}$/.test(n)) return 'V-'+n;
  if(/^\d{7}$/.test(n)&&m) return 'V-'+('00'+(parseInt(m[1],10)-1911)).slice(-3)+n;
  return n;
}
function sortByVch(){   // 有傳票號碼者由舊到新（號碼小到大），沒填的排最後；同號依原順序
  var o=BR.map(function(r,i){ return {r:r,i:i,k:vFull(r)}; });
  o.sort(function(a,b){ if(!a.k&&!b.k) return a.i-b.i; if(!a.k) return 1; if(!b.k) return -1; return a.k<b.k?-1:(a.k>b.k?1:a.i-b.i); });
  BR=o.map(function(x){ return x.r; });
}
function invPre(){ var p=String($('#bbInvPre').val()||'').trim().toUpperCase(); return /^[A-Z]{2}\d{6}$/.test(p)?p:''; }
function invFull(r){   // 有設前 8 碼且只輸入 1~2 位數字 → 前綴＋補滿兩碼（1→01、29→29）；其餘原樣
  var n=String(r.inv_no||'').trim().toUpperCase(), p=invPre();
  if(p&&/^\d{1,2}$/.test(n)) return p+('0'+n).slice(-2);
  if(p&&/^\d{8}$/.test(n)) return p.slice(0,2)+n;   // 直接填 8 碼數字：不套批次設定的 6 位數字，只沿用 2 個英文字母
  return n;
}
$('#bbInvPre').on('input',function(){
  var v=String(this.value||'').trim().toUpperCase(), ok=!v||/^[A-Z]{2}\d{6}$/.test(v);
  $('#bbInvPreMsg').text(v&&!ok?'須為 2 英文＋6 數字':'').css('color','#DD5138');
  $(this).css('border-color',v&&!ok?'#DD5138':'');
  BR.forEach(function(r,i){ $('#bbBody tr[data-i="'+i+'"] .bif').text(invPre()&&r.inv_no?invFull(r):''); });
});
function bRender(){
  var h='', kw=($('#bbKw').val()||'').trim().toLowerCase(), shown=0;
  BR.forEach(function(r,i){
    if(kw && (String(r.customer_id||'')+' '+String(r.party_id||'')+' '+String(r.customer_name||'')+' '+String(r.file_name||'')).toLowerCase().indexOf(kw)<0) return;
    shown++;
    if(!r.ok){ h+='<tr><td></td><td class="l" colspan="17" style="color:#DD5138;">'+esc(r.file_name)+'：'+esc(r.error||'讀取失敗')+'</td><td></td></tr>'; return; }
    var st=r.status, t=stTxt(st), ok=!!st&&st.sheet_status!=='none';
    var diff=(ok&&r.net!=null)?(st.net-r.net):0;
    h+='<tr data-i="'+i+'"'+(r.sel?' class="sel"':'')+'><td><input type="checkbox" class="bck"'+(r.sel?' checked':'')+'></td>'
      +'<td class="l">'+(r.side==='ap'?'<span class="pill st-price" style="margin-right:4px;">應付</span>':'')+'<b'+(r.miss?' style="color:#DD5138;"':'')+'>'+(r.party_id?'<a href="'+esc(r.link||'#')+'" target="_blank" title="另開分頁核對"'+(r.miss?' style="color:#DD5138;"':'')+'>'+esc(r.party_id)+'</a>':esc(r.customer_name||''))+'</b>'
      +(r.miss?' <a href="customer_invoice_data.php" target="_blank" rel="noopener" title="另開分頁補客戶發票資料" style="text-decoration:none;"><button type="button" style="font-size:11px;padding:1px 6px;border:1px solid #DD5138;color:#DD5138;background:#fff;border-radius:4px;cursor:pointer;">'+({no_tax:'缺統編',bad_tax:'統編錯誤',no_full:'缺發票全名'}[r.miss]||'發票資料不完整')+'</button></a>':'')
      +(grpN(r)>1?' <span class="pill st-price" title="同客戶同月共 '+grpN(r)+' 份對帳單，'+(bySplit(r)?'分開開立':'合併開立')+'">同月第'+grpNo(r)+'/'+grpN(r)+'份</span>':'')
      +'<div style="font-size:11px;color:#8a6d45;">'+esc(r.customer_id||'')+' '+esc(r.file_name)+'</div></td>'
      +'<td>'+esc(r.bm||'')+'</td>'
      +'<td class="r">'+nf(r.net)+'</td><td class="r">'+nf(r.tax)+'</td><td class="r">'+nf(r.total)+'</td>'
      +'<td class="r'+(ok&&Math.abs(diff)>0.5?' chg':'')+'">'+(ok?nf(st.net):'')+'</td><td class="r">'+(ok?nf(st.tax):'')+'</td><td class="r">'+(ok?nf(st.total):'')+'</td>'
      +'<td class="r'+(ok&&st.unchecked_cnt?' chg':'')+'">'+(ok?st.unchecked_cnt:'')+'</td>'
      +'<td>'+(r.token?'<button type="button" class="bdf" style="font-size:12px;padding:1px 8px;'+(r.diff_cnt?'border:1px solid #DD5138;color:#DD5138;background:#fff;':'')+'">'+(r.diff_cnt?'差異 '+r.diff_cnt+' 筆':'查看')+'</button>':'')+'</td>'
      +'<td>'+t.sheet+'</td><td>'+t.inv+'</td><td>'+t.vch+'</td>'
      +'<td><input type="date" class="bdi" value="'+esc(r.inv_date||'')+'" style="width:132px;"></td>'
      +'<td><input type="text" class="bin" value="'+esc(r.inv_no||'')+'" style="width:110px;text-transform:uppercase;" maxlength="10" autocomplete="off" data-eg-hint="例：AB12345678（2 英文＋8 數字）；上方設了前 8 碼時只填最後兩碼">'
      +'<div class="bif" style="font-size:11px;color:#8a6d45;">'+esc(invPre()&&r.inv_no?invFull(r):'')+'</div></td>'
      +'<td><input type="date" class="bdv" value="'+esc(r.vch_date||'')+'" style="width:132px;"></td>'
      +'<td><input type="text" class="bvn" value="'+esc(r.vch_no||'')+'" style="width:84px;" maxlength="12" autocomplete="off" data-eg-hint="只填流水號 1~3 碼">'
      +'<div class="bvf" style="font-size:11px;color:#8a6d45;">'+esc(vFull(r))+'</div></td>'
      +'<td class="l" style="font-size:12px;color:'+((r.bad||(r.warn&&!r.msg))?'#DD5138':'#5b3a1e')+';">'+(r.warn?'<b>⚠ 對應不到：</b>':'')+esc(r.msg||r.warn||'')+'</td></tr>';
  });
  updSel();
  $('#bbCnt').text(kw?('顯示 '+shown+' / '+BR.length+' 筆'):'');
  $('#bbBody').html(h||'<tr><td colspan="19" style="padding:20px;color:#8a6d45;">沒有資料</td></tr>');
}
/* 批次：單一客戶的差異明細 → 勾選後以 ERP 為準更新（沿用 erp_stmt_apply，新值取自伺服器暫存） */
var BD={r:null,ents:[],sel:{}};
function bdCan(e){ if(e.kind==='tlog'&&e.status==='erp_only') return false; return canPick(e); }   // 網頁查無的 J 單要先綁 BOM，請用單檔匯入處理
function bdRender(){
  var h='', n=0;
  BD.ents.forEach(function(e){
    if(e.status==='same'&&!e.lock) return;
    if(e.kind==='adj') return;
    var st=e.lock?'locked':e.status, can=bdCan(e);
    h+='<tr data-i="'+e._i+'"><td>'+(can?'<input type="checkbox" class="bdc"'+(BD.sel[e._i]?' checked':'')+'>':'')+'</td>'
      +'<td><span class="pill st-'+st+'">'+(ST[st]||st)+'</span></td><td>'+esc(e.no)+'</td><td>'+esc(e.erp_date||e.site_date)+'</td>'
      +'<td class="l">'+esc(e.erp_spec||e.site_part)+'</td><td class="r">'+(e.erp_qty==null?'':nf(e.erp_qty))+'</td><td class="r">'+(e.site_qty==null?'':nf(e.site_qty))+'</td>'
      +'<td class="r">'+np(e.erp_price)+'</td><td class="r">'+np(e.site_price)+'</td></tr>';
    n++;
  });
  $('#bdBody').html(h||'<tr><td colspan="9" style="padding:18px;color:#8a6d45;">沒有差異</td></tr>');
  var c=Object.keys(BD.sel).length; $('#bdSelN').text('已勾選 '+c+' 筆'); $('#bdApply').prop('disabled',!c);
}
$(document).on('click','#bbBody .bdf',function(){
  var r=BR[$(this).closest('tr').data('i')]; BD={r:r,ents:[],sel:{}};
  $('#bdTitle').text('差異明細：'+(r.customer_name||r.file_name)+'（'+r.file_name+'）');
  if(r._ents){ BD.ents=r._ents; bdRender(); openMask('mkBDiff'); return; }   // 已在本機標過更新結果，不再向暫存重抓（暫存不會跟著更新）
  bPost('erp_batch_diffs',{token:r.token},function(x){ BD.ents=r._ents=x.entries||[]; bdRender(); openMask('mkBDiff'); },function(m){ toast(esc(m),true); });
});
$(document).on('change','#bdBody .bdc',function(){ var i=$(this).closest('tr').data('i'); if(this.checked) BD.sel[i]=1; else delete BD.sel[i]; bdRender(); });
$('#bdSelAll').on('click',function(){ BD.ents.forEach(function(e){ if(bdCan(e)) BD.sel[e._i]=1; }); bdRender(); });
$('#bdSelNone').on('click',function(){ BD.sel={}; bdRender(); });
$('#bdApply').on('click',function(){
  var idx=Object.keys(BD.sel).map(Number), by={};
  BD.ents.forEach(function(e){ by[e._i]=e; });
  var newIdx=idx.filter(function(i){ return by[i].status==='erp_only'; });
  var old=idx.filter(function(i){ return by[i].status!=='erp_only'; }).map(function(i){ return by[i]; });
  var ids=old.filter(function(e){ return e.kind==='ship'; }).map(function(e){ return e.is_id; });
  var irIds=old.filter(function(e){ return e.kind==='return'; }).map(function(e){ return e.ir_id; });
  var tlIds=old.filter(function(e){ return e.kind==='tlog'; }).map(function(e){ return e.tl_id; });
  var puIds=old.filter(function(e){ return e.kind==='purc'; }).map(function(e){ return e.rcpt_id; });
  if(!idx.length) return;
  if(!confirm('以 ERP 為準更新勾選的 '+idx.length+' 筆明細？（單價／數量改成 ERP 的值，網頁查無的新增；已鎖定或被改過的自動略過）')) return;
  var $b=$(this).prop('disabled',true);
  $.post(API+'?action=erp_stmt_apply',{csrf:CSRF,token:BD.r.token,tl_pick:'{}',is_ids:JSON.stringify(ids),ir_ids:JSON.stringify(irIds),tl_ids:JSON.stringify(tlIds),rcpt_ids:JSON.stringify(puIds),new_idx:JSON.stringify(newIdx)},function(r){
    if(!r.ok){ $b.prop('disabled',false); toast(esc(r.error||'更新失敗'),true); return; }
    toast('<b>'+esc(r.message)+'</b>'+((r.skipped&&r.skipped.length)?'<br>'+r.skipped.map(esc).join('<br>'):''),!!(r.skipped&&r.skipped.length&&!r.updated));
    // 暫存的比對結果不會隨更新改變，所以在本機把已更新的列改成一致（被略過的維持原狀）
    idx.forEach(function(i){
      var e=by[i], lab=e.no+' '+(e.status==='erp_only'?e.erp_spec:e.site_part);
      if((r.skipped||[]).some(function(s){ return s.indexOf(lab)===0; })) return;
      e.status='same'; e.site_qty=e.erp_qty; e.site_price=e.erp_price; if(e.erp_spec) e.site_part=e.erp_spec;
    });
    BD.sel={}; bdRender();
    BD.r.diff_cnt=BD.ents.filter(function(e){ return (e.status==='price'||e.status==='qty'||e.status==='erp_only')&&!e.lock; }).length;
    bRender();
  },'json').fail(function(x){ $b.prop('disabled',false); var m='更新失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m),true); });
});
$(document).on('change','#bbBody .bck',function(){ BR[$(this).closest('tr').data('i')].sel=this.checked; });
$(document).on('input change','#bbBody .bdi',function(){ BR[$(this).closest('tr').data('i')].inv_date=this.value; });
$(document).on('input change','#bbBody .bdv',function(){ var r=BR[$(this).closest('tr').data('i')]; r.vch_date=this.value; $(this).closest('tr').find('.bvf').text(vFull(r)); });
$(document).on('input','#bbBody .bin',function(){ var r=BR[$(this).closest('tr').data('i')]; r.inv_no=this.value.toUpperCase(); $(this).closest('tr').find('.bif').text(invPre()&&r.inv_no?invFull(r):''); });
$(document).on('input','#bbBody .bvn',function(){ var r=BR[$(this).closest('tr').data('i')]; r.vch_no=this.value; $(this).closest('tr').find('.bvf').text(vFull(r)); });
$(document).on('change','#bbBody .bvn',function(){ sortByVch(); bRender(); });   // 打完號碼離開欄位時才依號碼由舊到新排序（邊打邊排會跳行）
$('#bbKw').on('input',bRender);
$('#bbVchAll').on('change',function(){ var v=this.value; if(!v) return; BR.forEach(function(r){ r.vch_date=v; }); bRender(); });   // 改上方傳票日期＝全部同一天
$('#bbInvAll').on('change',function(){ var v=this.value; if(!v) return; BR.forEach(function(r){ r.inv_date=v; }); bRender(); });
function updSel(){ var ok=BR.filter(function(r){ return r.ok; }); $('#bbSelCnt').text('已勾選 '+ok.filter(function(r){ return r.sel; }).length+' / 全部 '+ok.length+' 家'); }
function autoSel(el,filled){ var $tr=$(el).closest('tr'), r=BR[$tr.data('i')]; if(filled&&!r.sel){ r.sel=true; $tr.addClass('sel').find('.bck').prop('checked',true); updSel(); } }
$(document).on('input','#bbBody .bvn',function(){ autoSel(this,!!String(this.value).trim()); });
$(document).on('input','#bbBody .bin',function(){ autoSel(this,!!String(this.value).trim()); });
$(document).on('change','#bbBody .bck',function(){ $(this).closest('tr').toggleClass('sel',this.checked); updSel(); });
$('#bbAll').on('change',function(){ var on=this.checked; BR.forEach(function(r){ if(r.ok) r.sel=on; }); bRender(); });
$('#bbInvApply').on('click',function(){ var v=$('#bbInvAll').val(); if(!v) return; BR.forEach(function(r){ r.inv_date=v; }); bRender(); });
$('#bbVchApply').on('click',function(){ var v=$('#bbVchAll').val(); if(!v) return; BR.forEach(function(r){ r.vch_date=v; }); bRender(); });
$('#btnBatchOpen').on('click',function(){ openMask('mkBatch'); });
$('#btnBatchUp').on('click',function(){
  var fl=Array.prototype.slice.call($('#batchFiles')[0].files);
  if(!fl.length){ toast('請先選擇多個 ERP 對帳單檔案', true); return; }
  var $b=$(this).prop('disabled',true), all=[], done=0, errs=[], pos=0, CH=15;   // PHP 單次請求最多收 20 個檔案，所以分批送
  function reset(){ $b.prop('disabled',false).html('<i class="fa fa-th-list"></i> 批次上傳並比對'); }
  (function nx(){
    if(pos>=fl.length){
      reset();
      BR=all.filter(function(x){ if(x.done){ done++; return false; } return true; });
      BR.forEach(function(x){ x.inv_date=TODAY; x.vch_date=TODAY; x.vch_no=''; });
      $('#bbInvAll,#bbVchAll').val(TODAY);
      bRender(); $('#btnBatchOpen').show(); openMask('mkBatch');
      var wl=BR.filter(function(x){ return x.warn; });
      if(wl.length){
        $('#warnBody').html('<div style="margin-bottom:8px;">以下 <b>'+wl.length+'</b> 份對帳單對應不到網頁的客戶或出貨明細，請先處理再繼續（其餘的仍可照常批次處理）：</div>'
          +wl.map(function(x){ return '<div style="border-left:3px solid #DD5138;padding:4px 8px;margin-bottom:6px;background:#fff7f3;"><b>'+esc(x.customer_name||x.file_name)+'</b>'
            +' <span style="color:#8a6d45;font-size:12px;">'+esc(x.file_name)+'</span><div>'+esc(x.warn)+'</div></div>'; }).join(''));
        openMask('mkWarn');
      }
      toast('共 '+fl.length+' 個檔案，列出 '+BR.length+' 個'+(done?('；'+done+' 個客戶已鎖帳且發票、傳票都辦完，未列出'):''), false);
      return;
    }
    var part=fl.slice(pos,pos+CH); pos+=CH;
    var fd=new FormData(); fd.append('csrf',CSRF);
    part.forEach(function(f){ fd.append('files[]',f); });
    $b.html('<i class="fa fa-spinner fa-spin"></i> 比對中 '+Math.min(pos,fl.length)+'/'+fl.length+'…');
    $.ajax({url:API+'?action=erp_batch_upload',method:'POST',data:fd,processData:false,contentType:false,dataType:'json'})
    .done(function(r){
      if(!r.ok){ reset(); toast(esc(r.error||'上傳失敗'), true); return; }
      all=all.concat(r.rows||[]); nx();
    }).fail(function(x){ reset(); var m='上傳失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m), true); });
  })();
});
function seq(list,fn,done){ var k=0; (function nx(){ if(k>=list.length){ if(done) done(); return; } var r=list[k++]; fn(r,function(){ bRender(); nx(); }); })(); }
function setMsg(r,m,bad){ r.msg=m; r.bad=!!bad; }
$('#bbPrep').on('click',function(){
  var list=BR.filter(function(r){ return r.ok; });
  if(!list.length) return;
  if(!confirm('把 '+list.length+' 份對帳單依序帶到對帳作業？\n會先依 ERP 更正出貨單價、補上網頁漏掉的明細，再建立（或更新）對帳底稿並標示已對到。')) return;
  var $b=$(this).prop('disabled',true);
  seq(list,function(r,next){
    setMsg(r,'處理中…'); bRender();
    bPost('erp_batch_prepare',{token:r.token,side:r.side||'ar',nosync:$('#bbAutoSync').prop('checked')?'':'1'},function(x){
      r.party_id=x.party_id; r.bm=x.bm; r.link=x.link||''; r.status=x.status;
      setMsg(r,(x.already?'已鎖帳（未更動）':('單價更正 '+x.synced+'、補明細 '+x.created))+(x.multi_party||x.multi_month?'；涵蓋多客戶／多月份，已取筆數最多者':'')+((x.skipped||[]).length?'；略過 '+x.skipped.length+' 筆':''), x.skipped&&x.skipped.length);
      next();
    },function(m){ setMsg(r,m,true); next(); });
  },function(){
    $b.prop('disabled',false);
    refreshStatus(function(){ toast('已帶到對帳作業，請點客戶名稱確認各別對帳，完成後回來鎖帳'+(BR.some(function(r){ return grpN(r)>1; })?'（同客戶同月有多份對帳單，已併入同一份底稿）':''),false); });
  });
});
$('#bbMode').on('change',function(){ bRender(); refreshStatus(); });
function refreshStatus(cb){
  var pairs=BR.filter(function(r){ return r.ok&&r.party_id; }).map(function(r){ return {party_id:r.party_id,bm:r.bm,side:r.side||'ar',token:bySplit(r)?r.token:''}; });
  if(!pairs.length){ if(cb) cb(); return; }
  $.post(API+'?action=erp_batch_status',{pairs:JSON.stringify(pairs)},function(x){
    if(x.ok) (x.rows||[]).forEach(function(s){ BR.forEach(function(r){ if(r.party_id===s.party_id&&r.bm===s.bm&&(r.side||'ar')===s.side&&(r.token===s.token||!s.token)) r.status=s.status; }); });
    bRender(); if(cb) cb();
  },'json');
}
$('#bbRefresh').on('click',function(){ refreshStatus(function(){ toast('狀態已更新',false); }); });
function picked(){
  var l=BR.filter(function(r){ return r.ok&&r.sel; });
  if(!l.length){ toast('請先勾選客戶',true); return null; }
  var miss=l.filter(function(r){ return !r.party_id; });
  if(miss.length){ toast('尚未「帶到對帳作業」：'+esc(miss[0].customer_name||miss[0].file_name),true); return null; }
  return l;
}
function stepRun(l,act,label,make,okTxt){
  if(!confirm('對勾選的 '+l.length+' 個客戶執行「'+label+'」？')) return;
  var n=0, firstErr='';
  seq(l,function(r,next){
    var d=make(r); if(d===false){ next(); return; }
    setMsg(r,'處理中…'); bRender();
    function go(){
      bPost(act,d,function(x){ r.status=x.status; r.miss=null; n++; setMsg(r,okTxt(x)); next(); },
        function(m){ setMsg(r,m,true); var mm=/發票資料不完整（(no_tax|bad_tax|no_full)）/.exec(m); r.miss=mm?mm[1]:null; if(!firstErr) firstErr=(r.party_id||r.customer_name||'')+'：'+m; next(); });
    }
    // 還沒建立對帳底稿就要鎖帳：先自動帶到對帳作業（依 ERP 標示已對到）再鎖
    if(act==='erp_batch_lock' && r.status && r.status.sheet_status==='none'){
      bPost('erp_batch_prepare',{token:r.token,side:r.side||'ar'},function(x){ r.status=x.status; r.link=x.link||r.link; go(); },
        function(m){ setMsg(r,'帶到對帳作業失敗：'+m,true); if(!firstErr) firstErr=(r.party_id||'')+'：'+m; next(); });
    } else go();
  },function(){ toast(label+'：成功 '+n+' 筆'+(firstErr?'；'+esc(firstErr):'（失敗或略過的請看「結果」欄）'),n<l.length); });
}
$('#bbLock').on('click',function(){
  var l=picked(); if(!l) return;
  stepRun(l,'erp_batch_lock','批次鎖帳',function(r){
    if(r.status&&r.status.sheet_status==='confirmed'){ setMsg(r,'已是鎖帳狀態'); return false; }
    return {party_id:r.party_id,bm:r.bm,side:r.side||'ar'};
  },function(){ return '已鎖帳'; });
});
$('#bbInv').on('click',function(){
  var l=picked(); if(!l) return;
  // 應付列的「發票」＝廠商開來的發票，沒有發票（如代購）可留空，不需日期
  var bad=l.filter(function(r){ return !r.inv_date && !(r.side==='ap' && !String(r.inv_no||'').trim()); });
  if(bad.length){ toast('請填 '+esc(bad[0].party_id)+' 的發票日期',true); return; }
  var pre=String($('#bbInvPre').val()||'').trim();
  if(pre&&!invPre()){ toast('發票前 8 碼須為 2 英文＋6 數字',true); return; }
  var badNo=l.filter(function(r){ var n=invFull(r); return n&&!/^[A-Z]{2}\d{8}$/.test(n); });
  if(badNo.length){ toast(esc(badNo[0].party_id)+' 的發票號碼格式不正確（'+esc(invFull(badNo[0]))+'）',true); return; }
  stepRun(l,'erp_batch_invoice','批次開發票',function(r){
    if(r.status&&r.status.invoices&&r.status.invoices.length){ setMsg(r,r.side==='ap'?'已登錄廠商發票，略過':'已開過發票，略過'); return false; }
    if(r.side==='ap'&&!String(r.inv_no||'').trim()){ setMsg(r,'未填廠商發票號碼，略過（沒有發票可直接轉傳票）'); return false; }
    if(r.side==='ap'&&!(r.status&&r.status.sheet_status==='confirmed')){ setMsg(r,'請先批次鎖帳再登錄廠商發票',true); return false; }
    var d={party_id:r.party_id,bm:r.bm,side:r.side||'ar',date:r.inv_date,invoice_no:invFull(r)};
    if(bySplit(r)) d.token=r.token;   // 同客戶同月多份對帳單：只開這一份的明細
    return d;
  },function(x){ return x.message||'已建立發票'; });
});
$('#bbVch').on('click',function(){
  var l=picked(); if(!l) return;
  var bad=l.filter(function(r){ return !r.vch_date||!String(r.vch_no||'').trim(); });
  if(bad.length){ toast('請填 '+esc(bad[0].party_id)+' 的傳票日期與 ERP 傳票號碼',true); return; }
  stepRun(l,'erp_batch_voucher','批次轉傳票',function(r){
    if(r.status&&r.status.vouchers&&r.status.vouchers.length){ setMsg(r,'已有傳票，略過'); return false; }
    var d={party_id:r.party_id,bm:r.bm,side:r.side||'ar',date:r.vch_date,voucher_no:vFull(r)};
    if(bySplit(r)) d.token=r.token;
    return d;
  },function(x){ return x.message||'已建立傳票'; });
});
})(jQuery);
</script>
</body>
</html>
