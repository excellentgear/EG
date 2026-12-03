<?php
/**
 * views/ACC/payment.php — 付款與沖帳（應付側，與 receipt.php 對稱）
 *
 * 為什麼需要這一層：purchase_request.pay_status／pay_date 是單頭單一欄位，
 * 表達不了「月結廠商一次匯款付掉五張採購單」或「先付一半」。
 * 付款單＋沖帳明細（acc_payment / acc_payment_alloc）才做得到一對多與部分付款。
 *
 * 只處理**月結**採購單：現金／零用金採購不經會計（採購自己記零用金帳），
 * 判定與改判在「應付對帳單」頁，沖帳時若挑到現金單後端會直接擋下。
 *
 * 沖完會回寫 purchase_request.pay_status／pay_date——使用者已拍板：
 * 月結採購走會計，會計的沖帳結果就是付款狀態的唯一真相，採購頁只顯示結果。
 *
 * 三道守門（後端 acc_payment_alloc_save 內）：
 *   1) 沖帳總額不可超過付款金額
 *   2) 單張採購單不可超過其未付餘額
 *   3) 採購單廠商必須與付款單廠商一致（且不可是現金單）
 *
 * 資料一律走 src/store/Acc_API.php；權限 acc_lib.php（roles module='accounting'）
 */
session_start();
if (!isset($_SESSION['userName'])) {
    $_SESSION['lastpage'] = "../../views/ACC/payment.php";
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
         : ($perms['reconAp'] ? '應付對帳(生管)'
         : ($perms['canView'] ? '會計檢閱' : '無權限'))));
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>付款與沖帳</title>
<link href="../../resource/css/bootstrap.css" rel="stylesheet">
<link href="../../resource/css/font-awesome.css" rel="stylesheet">
<link href="../../resource/css/nprogress.css" rel="stylesheet">
<link href="../../resource/css/custom.css" rel="stylesheet">
<style>
/* 應付＝暖棕赭（錢出去），與收款頁的琥珀橘明顯不同，避免兩頁看起來一樣而誤操作 */
:root{
  --a-line:#DFCBA9; --a-line2:#C9AE85; --a-bg:#FBF5EC; --a-bg2:#F6EBDA;
  --a-ink:#4E2C0B; --a-ink2:#7d6242; --a-brand:#7A4A1E;
  --a-acc:#A2703A; --a-acc-d:#8A5A2B; --a-ok:#E8D3B4; --a-bad:#C0392B;
}
#sidebar-menu{visibility:hidden;}
.right_col .page-title{margin:8px 0 4px;overflow:hidden;}

.side-band{display:flex;align-items:center;gap:10px;clear:both;margin-bottom:8px;color:#fff;
  border-radius:8px;padding:7px 14px;font-size:15px;box-shadow:inset 0 -3px 0 rgba(0,0,0,.14);
  background:linear-gradient(90deg,#8A5A2B 0%,#6E4520 100%);}
.side-band .sb-sub{font-size:12.5px;opacity:.92;font-weight:normal;}
.side-band .sb-lnk{margin-left:auto;display:flex;gap:6px;}
.side-band .sb-lnk a{font-size:13px;color:#fff;background:rgba(255,255,255,.18);
  border:1px solid rgba(255,255,255,.55);border-radius:14px;padding:4px 13px;
  text-decoration:none;white-space:nowrap;}
.side-band .sb-lnk a:hover{background:rgba(255,255,255,.34);color:#fff;text-decoration:none;}

.a-bar{display:flex;flex-wrap:wrap;gap:6px;align-items:center;clear:both;
  border:1.5px solid var(--a-line);border-radius:8px;padding:8px 10px;margin-bottom:8px;background:var(--a-bg);}
.a-bar label{margin:0;font-size:13px;color:var(--a-ink);font-weight:normal;}
.a-bar input[type=text],.a-bar input[type=date],.a-bar input[type=number],.a-bar select,.a-bar button{
  height:32px;font-size:13px;line-height:1;padding:0 10px;border:1px solid var(--a-line2);
  border-radius:4px;background:#fff;color:var(--a-ink);}
.a-bar button{cursor:pointer;}
.a-bar button:hover{background:var(--a-ok);}
.a-bar .btn-warm{background:var(--a-acc);color:#fff;border-color:var(--a-acc-d);font-weight:bold;}
.a-bar .btn-warm:hover{background:var(--a-acc-d);}
.a-role{margin-left:auto;font-size:13px;color:var(--a-ink);background:var(--a-ok);
  border-radius:12px;padding:5px 12px;white-space:nowrap;}
.a-role .fa-question-circle{cursor:pointer;color:#8a5a2b;margin-left:5px;}

.a-stat{display:flex;flex-wrap:wrap;gap:20px;align-items:center;margin-bottom:8px;
  border:1.5px solid var(--a-line);border-radius:8px;padding:9px 14px;background:var(--a-bg2);}
.a-stat .n{font-size:19px;font-weight:bold;color:var(--a-brand);}
.a-stat .n.big{font-size:23px;}
.a-stat .n.bad{color:var(--a-bad);}
.a-stat .l{font-size:12px;color:var(--a-ink2);}
.a-stat .sep{width:1px;height:30px;background:var(--a-line);}

.a-pager{display:flex;justify-content:flex-end;align-items:center;gap:6px;margin-bottom:4px;
  font-size:13px;color:var(--a-ink);}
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
table.a-t tbody tr:nth-child(even){background:#FDFAF4;}
table.a-t tbody tr:hover{background:#F6EBDA;}

.pill{display:inline-block;padding:1px 8px;border-radius:9px;font-size:11px;line-height:17px;}
.p-full{background:#5C7A2E;color:#fff;}
.p-part{background:var(--a-acc);color:#fff;}
.p-none{background:var(--a-bad);color:#fff;}
.btn-mini{height:24px;padding:0 8px;border:1px solid var(--a-line2);border-radius:4px;
  background:#fff;cursor:pointer;color:var(--a-ink);font-size:12px;}
.btn-mini:hover{background:var(--a-ok);}

.rv-t{width:100%;border-collapse:collapse;font-size:13px;}
.rv-t th,.rv-t td{border:1px solid var(--a-line);padding:4px 8px;}
.rv-t th{background:var(--a-bg2);}
.rv-t td.r{text-align:right;}
.rv-f{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-top:8px;}
.rv-f input{height:30px;border:1px solid var(--a-line2);border-radius:4px;padding:0 6px;}
.a-mask{display:none;position:fixed;top:0;left:0;right:0;bottom:0;width:100%;height:100%;
  background:rgba(60,40,20,.45);z-index:9999;overflow:auto;padding:34px 12px;}
.a-mask.show{display:block;}
.a-modal{background:#fff;border-radius:8px;width:940px;max-width:100%;margin:0 auto;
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

.frm{display:grid;grid-template-columns:100px 1fr 100px 1fr;gap:8px 10px;align-items:center;
  font-size:13px;color:var(--a-ink);}
.frm input,.frm select{height:31px;border:1px solid var(--a-line2);border-radius:4px;padding:0 8px;
  font-size:13px;color:var(--a-ink);width:100%;}
.frm .full{grid-column:2 / span 3;}
.frm label{margin:0;font-weight:normal;}
/* 錯誤即時顯示：紅框＋欄位旁寫「為什麼錯」 */
.frm input.bad,.frm select.bad{border-color:var(--a-bad);background:#FDECE7;}
.f-err{grid-column:2 / span 3;color:var(--a-bad);font-size:12px;margin:-4px 0 2px;min-height:16px;}

.alloc-in{width:110px;height:25px;text-align:right;border:1px solid var(--a-line2);
  border-radius:4px;font-size:12.5px;padding:0 5px;color:var(--a-ink);}
.alloc-in:focus{border-color:var(--a-acc);background:#FFFBF3;outline:none;}
.alloc-in.over{border-color:var(--a-bad);background:#FDECE7;}

.info{background:var(--a-bg2);border-left:5px solid var(--a-acc);color:var(--a-ink);
  padding:8px 12px;border-radius:4px;font-size:13px;margin-bottom:8px;line-height:1.6;}
.warn{background:#FBE3DC;color:#7a2c17;border-left:5px solid var(--a-bad);
  padding:8px 12px;border-radius:4px;font-size:13px;margin-bottom:8px;}

.a-msg{position:fixed;top:64px;right:18px;z-index:12000;min-width:250px;max-width:440px;
  padding:11px 15px;border-radius:6px;display:none;font-size:14px;box-shadow:0 3px 12px rgba(0,0,0,.2);}
.a-msg.ok{background:#E8D3B4;color:#4E2C0B;border-left:5px solid var(--a-acc);}
.a-msg.bad{background:#FBE3DC;color:#7a2c17;border-left:5px solid var(--a-bad);}
.a-noperm{border:1.5px solid var(--a-line);background:var(--a-bg);border-radius:8px;padding:26px;color:var(--a-ink);}
.a-hint{font-size:11.5px;color:var(--a-ink2);margin-top:5px;line-height:1.6;}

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
      <h2 style="margin:6px 0;"><i class="fa fa-credit-card" style="color:#8A5A2B;"></i> 付款與沖帳
        <small style="color:#7d6242;">一筆付款可沖多張採購單、一張採購單可分次付；沒沖完的部分視為暫付款</small></h2>
    </div>
    <div class="clearfix"></div>

    <div class="side-band">
      <i class="fa fa-arrow-circle-up"></i>
      <b>應付帳款</b><span class="sb-sub">錢出去 · 付給廠商（只處理月結採購，現金／零用金不經會計）</span>
      <span class="sb-lnk">
        <a href="ap_statement.php">應付對帳單</a>
        <a href="receipt.php">收款與沖帳</a>
      </span>
    </div>

<?php if (!$perms['canView']): ?>
    <div class="a-noperm">
      <h4><i class="fa fa-lock"></i> 無會計模組檢閱權限</h4>
      <p>請洽管理者於「使用者權限設定」指派「會計檢閱／會計登錄／會計管理員」角色。</p>
    </div>
<?php else: ?>
    <div class="a-bar">
      <label>出帳日</label>
      <input type="date" id="dFrom" style="width:145px;"> ~ <input type="date" id="dTo" style="width:145px;">
      <input type="text" id="kw" placeholder="付款單號／廠商／銀行／支票號" style="width:230px;">
      <label><input type="checkbox" id="onlyUn"> 只看有暫付款的</label>
      <button id="btnSearch" class="btn-warm"><i class="fa fa-search"></i> 查詢</button>
      <span class="a-role">目前角色：<b><?= htmlspecialchars($roleLbl) ?></b>
        <i class="fa fa-question-circle" id="btnRoleHelp" title="角色權限說明"></i></span>
    </div>

    <div class="a-bar" style="background:var(--a-bg2);">
      <?php if ($perms['canEdit']): ?>
      <button id="btnNew" class="btn-warm"><i class="fa fa-plus"></i> 登錄付款</button>
      <?php endif; ?>
      <?php if ($perms['canEdit']): ?>
      <button id="btnBatchVch" class="btn-warm" title="勾選多張付款單（可不同廠商），合併開成一張傳票"><i class="fa fa-files-o"></i> 合併開傳票（<span id="selCnt">0</span>）</button>
      <?php endif; ?>
      <button id="btnUnpaid" class="btn-warm" data-lock="1" title="對帳單已確認鎖帳、但還沒付款的應付（發票金額／傳票金額），可勾選同廠商一起登錄付款"><i class="fa fa-lock"></i> 已鎖帳未付款</button>
      <button id="btnUnpaid0" class="btn-warm" data-lock="0" title="對帳單還沒鎖帳的未付款應付"><i class="fa fa-unlock"></i> 未鎖帳未付款</button>
      <button id="btnExport"><i class="fa fa-file-text-o"></i> 匯出CSV</button>
      <button id="btnPrint"><i class="fa fa-print"></i> 列印／PDF</button>
      <a href="ap_statement.php" style="text-decoration:none;">
        <button type="button"><i class="fa fa-truck"></i> 應付對帳單</button></a>
      <a href="recon_overview.php" style="text-decoration:none;">
        <button type="button"><i class="fa fa-list-alt"></i> 對帳單總覽</button></a>
    </div>

    <div id="upPanel" class="a-wrap" style="display:none;margin-bottom:12px;padding:8px;">
      <div class="a-bar" style="padding:6px 8px;">
        <b id="upTitle">未付款應付</b>
        <input type="text" id="upKw" placeholder="廠商／單號／發票號碼" style="width:200px;">
        <span id="upSum" style="margin-left:auto;font-size:13px;"></span>
        <?php if ($perms['canEdit']): ?>
        <button id="btnUpPay" class="btn-warm"><i class="fa fa-credit-card"></i> 勾選登錄付款（限同廠商）</button>
        <?php endif; ?>
      </div>
      <div style="max-height:380px;overflow:auto;">
      <table class="a-t" id="upTbl">
        <thead><tr><?php if ($perms['canEdit']): ?><th style="width:28px;"><input type="checkbox" id="upAll" title="全選（目前篩選的全部）"></th><?php endif; ?>
          <th>廠商</th><th>單號</th><th>標題</th><th>帳款月份</th><th>發票號碼</th>
          <th>發票金額<br>(含稅)</th><th>傳票金額<br>(含稅)</th><th>傳票號</th><th>已付</th><th>未付</th></tr></thead>
        <tbody id="upBody"></tbody>
      </table></div>
      <div class="a-hint">傳票金額＝該單據在未作廢傳票中的明細合計，依單據稅率換算為含稅（與發票金額不同時標紅）；「—」代表尚未開傳票。勾選後按「勾選登錄付款」，會帶入廠商與未付合計，存檔即自動沖帳到所勾選的單據。</div>
    </div>

    <div class="a-stat">
      <div><span class="n" id="stCount">—</span> <span class="l">筆付款</span></div>
      <div class="sep"></div>
      <div><span class="n big" id="stAmount">—</span> <span class="l">付款總額</span></div>
      <div><span class="n" id="stAlloc">—</span> <span class="l">已沖帳</span></div>
      <div><span class="n bad" id="stUnalloc">—</span> <span class="l">暫付款（未分配）</span></div>
      <div><span class="n" id="stFee">—</span> <span class="l">匯費</span></div>
    </div>

    <div class="a-pager">
      <span id="pgInfo" style="margin-right:auto;color:#7d6242;"></span>
      每頁 <select id="perPage"><option>5</option><option>10</option><option selected>20</option><option>50</option></select> 筆
      <span id="pgBtns"></span>
    </div>

    <div class="a-wrap">
      <table class="a-t" id="tbl">
        <thead><tr>
          <?php if ($perms['canEdit']): ?><th style="width:28px;"><input type="checkbox" id="chkAll" title="全選本頁（已開傳票的不會被勾）"></th><?php endif; ?>
          <th>付款單號</th><th>出帳日</th><th>廠商</th><th>方式</th>
          <th>付款金額</th><th>匯費</th><th>已沖帳</th><th>暫付款</th><th>狀態</th>
          <th>銀行／票號</th><th>票期</th><th>備註</th><th>操作</th>
        </tr></thead>
        <tbody id="tbody"><tr><td colspan="14" style="padding:22px;color:#7d6242;">載入中…</td></tr></tbody>
      </table>
    </div>
    <div class="a-hint">
      「暫付款」＝錢付出去了但還沒指定要沖哪張採購單的金額，點<b>沖帳</b>去分配。
      沖帳時系統會擋下四種錯誤：沖帳總額超過付款金額、單張採購單超過其未付餘額、
      採購單廠商與付款單廠商不符、挑到現金／零用金採購單。
      沖完會自動回寫採購單的付款狀態（全額付清＝已付、部分＝未付），採購頁看到的就是這裡的結果。
    </div>
<?php endif; ?>
  </div>
  <?php include '../partPage/footer.html' ?>
</div>
</div>

<?php if ($perms['canEdit']): ?>
<!-- 合併開傳票 -->
<div class="a-mask" id="mkBv"><div class="a-modal" style="width:1040px;max-width:96vw;">
  <div class="m-head"><i class="fa fa-files-o"></i>&nbsp;<span>合併付款傳票</span>
    <span class="m-close" data-close="mkBv">✕</span></div>
  <div class="m-body"><div id="bvBody"></div></div>
  <div class="m-foot"><button data-close="mkBv">關閉</button></div>
</div></div>
<!-- 付款單傳票 -->
<div class="a-mask" id="mkPv"><div class="a-modal" style="width:1040px;max-width:96vw;">
  <div class="m-head"><i class="fa fa-file-text-o"></i>&nbsp;<span id="pvTitle">傳票</span>
    <span class="m-close" data-close="mkPv">✕</span></div>
  <div class="m-body"><div id="pvBody"></div></div>
  <div class="m-foot"><button data-close="mkPv">關閉</button></div>
</div></div>
<!-- 付款單編輯 -->
<div class="a-mask" id="mkPy"><div class="a-modal narrow">
  <div class="m-head"><i class="fa fa-credit-card"></i>&nbsp;<span id="pyTitle">登錄付款</span>
    <span class="m-close" data-close="mkPy">✕</span></div>
  <div class="m-body">
    <div class="frm">
      <label>廠商 <span style="color:#C0392B;">*</span></label>
      <div class="full">
        <input type="text" id="pyVendor" list="vendList" placeholder="輸入或選擇廠商（有未付採購單的排前面）">
        <datalist id="vendList"></datalist>
      </div>
      <div class="f-err" id="errVendor"></div>
      <label>出帳日 <span style="color:#C0392B;">*</span></label>
      <input type="date" id="pyDate">
      <label>付款方式</label>
      <select id="pyMethod">
        <option>匯款</option><option>支票</option><option>現金</option><option>其他</option>
      </select>
      <div class="f-err" id="errDate"></div>
      <label>付款金額 <span style="color:#C0392B;">*</span></label>
      <input type="number" id="pyAmount" step="0.01" min="0">
      <label>匯費</label>
      <input type="number" id="pyFee" step="0.01" min="0" value="0">
      <div class="f-err" id="errAmount"></div>
      <label>銀行</label>
      <input type="text" id="pyBank">
      <label>支票號碼</label>
      <input type="text" id="pyCheckNo">
      <label>票期</label>
      <input type="date" id="pyCheckDue">
      <label>備註</label>
      <input type="text" id="pyNote" class="full" maxlength="200">
    </div>
    <div class="a-hint" style="margin-top:8px;">
      存檔後會直接接著開沖帳畫面。匯費是我方另外負擔的手續費，不影響沖帳金額。
      廠商要與採購單上的廠商一致，沖帳時才挑得到那些單。
    </div>
  </div>
  <div class="m-foot">
    <button data-close="mkPy">取消</button>
    <button class="go" id="btnPySave"><i class="fa fa-check"></i> 存檔</button>
  </div>
</div></div>

<!-- 多廠商批次登錄付款 -->
<div class="a-mask" id="mkMulti"><div class="a-modal narrow">
  <div class="m-head"><i class="fa fa-credit-card"></i>&nbsp;<span>批次登錄付款（每家廠商一張付款單）</span>
    <span class="m-close" data-close="mkMulti">✕</span></div>
  <div class="m-body">
    <table class="a-t"><thead><tr><th>廠商</th><th>單據</th><th>付款金額（未付合計）</th></tr></thead><tbody id="mtBody"></tbody></table>
    <div class="frm" style="margin-top:8px;">
      <label>出帳日</label><input type="date" id="mtDate">
      <label>付款方式</label><select id="mtMethod"><option>匯款</option><option>支票</option><option>現金</option><option>其他</option></select>
    </div>
    <div class="a-hint">每家廠商建立一張付款單，金額＝所勾選單據的未付合計，並自動沖帳。匯費、銀行等日後可到各付款單按「修改」補。</div>
    <div id="mtMsg" style="color:#C0392B;font-size:13px;"></div>
  </div>
  <div class="m-foot"><button data-close="mkMulti">取消</button>
    <button class="go" id="btnMtSave"><i class="fa fa-check"></i> 建立付款單並沖帳</button></div>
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
      <span id="alTally" style="margin-left:auto;font-size:13px;color:var(--a-ink);"></span>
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
  <div class="m-body" style="font-size:13.5px;color:#4E2C0B;line-height:1.9;">
    <b>管理者</b>：固定擁有全部權限。<br>
    <b>會計管理員</b>：會計登錄的全部權限，另可<b>刪除付款單</b>（刪除後相關採購單付款狀態會重算）。<br>
    <b>會計登錄</b>：可登錄付款、執行沖帳。<br>
    <b>會計檢閱／應付對帳(生管)</b>：僅可查詢與匯出，不能付款。<br>
    <span style="color:#7d6242;font-size:12.5px;">角色於「使用者權限設定」頁指派（模組 accounting）。</span>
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
var vendors = [], alData = null;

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
function qs(o){ return Object.keys(o).map(function(k){
  return k+'='+encodeURIComponent(o[k]==null?'':o[k]); }).join('&'); }

/* 預設近三個月 */
(function(){
  var t=new Date(), f=new Date(); f.setMonth(f.getMonth()-3);
  $('#dTo').val(t.toISOString().slice(0,10));
  $('#dFrom').val(f.toISOString().slice(0,10));
})();

$.getJSON(API,{action:'meta'},function(r){
  if(!r.ok){ toast(esc(r.error||'初始化失敗'), true); return; }
  CSRF=r.csrf;
  $.getJSON(API,{action:'ap_vendors'},function(vr){
    if(vr.ok){
      vendors = vr.vendors||[];
      $('#vendList').html(vendors.map(function(v){
        return '<option value="'+esc(v.vendor_name)+'">'+esc(v.vendor_id)
             + '　未付 '+nf(v.open)+'（'+v.cnt+' 張）</option>'; }).join(''));
    }
  });
  load();
}).fail(function(){ toast('無法連線到會計 API', true); });

function filters(){
  return {date_from:$('#dFrom').val(), date_to:$('#dTo').val(), kw:$('#kw').val(),
          only_unalloc:$('#onlyUn').is(':checked')?1:0, page:page, per_page:perPage};
}

function load(){
  $('#tbody').html('<tr><td colspan="14" style="padding:22px;color:#7d6242;">查詢中…</td></tr>');
  $.post(API+'?action=payment_list', filters(), function(r){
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
    $('#tbody').html('<tr><td colspan="14" style="padding:22px;color:#7d6242;">'
      +'此條件下沒有付款紀錄。'+(CAN_EDIT?'按「登錄付款」新增。':'')+'</td></tr>');
    return;
  }
  var h='';
  rows.forEach(function(v,i){
    var st = (v.unallocated<=0.005) ? '<span class="pill p-full">已全數沖帳</span>'
           : (v.allocated>0.005 ? '<span class="pill p-part">部分沖帳</span>'
                                : '<span class="pill p-none">未沖帳</span>');
    h+='<tr data-i="'+i+'" data-id="'+v.payment_id+'">'
      +(CAN_EDIT?'<td>'+(v.has_pay_vch?'<span title="已開傳票 '+esc(v.pay_vch_no||'')+'" style="color:#5C7A2E;">✓</span>'
          :'<input type="checkbox" class="sel-py" data-id="'+v.payment_id+'"'+(SEL[v.payment_id]?' checked':'')+'>')+'</td>':'')
      +'<td><b>'+esc(v.payment_no)+'</b></td>'
      +'<td>'+esc(v.pay_date)+'</td>'
      +'<td class="l">'+esc(v.vendor_name)
        +(v.vendor_id?' <span style="color:#a08a6a;font-size:11px;">'+esc(v.vendor_id)+'</span>':'')+'</td>'
      +'<td>'+esc(v.method||'')+'</td>'
      +'<td class="r"><b>'+nf(v.amount)+'</b></td>'
      +'<td class="r">'+(v.fee>0?nf(v.fee):'')+'</td>'
      +'<td class="r">'+nf(v.allocated)+'</td>'
      +'<td class="r">'+(v.unallocated>0.005?'<b style="color:#C0392B;">'+nf(v.unallocated)+'</b>':'')+'</td>'
      +'<td>'+st+'</td>'
      +'<td class="l">'+esc(v.bank||'')+(v.check_no?' / '+esc(v.check_no):'')+'</td>'
      +'<td>'+esc(v.check_due||'')+'</td>'
      +'<td class="l" style="font-size:11.5px;">'+esc((v.note||'').substr(0,18))+'</td>'
      +'<td>'
        +(CAN_EDIT?'<button class="btn-mini py-alloc" data-id="'+v.payment_id+'">沖帳'
          +(v.alloc_cnt?'('+v.alloc_cnt+')':'')+'</button> '
          +'<button class="btn-mini py-edit" data-i="'+i+'">修改</button> '
          +'<button class="btn-mini py-vch" data-id="'+v.payment_id+'" data-no="'+esc(v.payment_no)+'">傳票'+(v.has_pay_vch?'✓':'')+'</button> ':'')
        +(CAN_ADMIN?'<button class="btn-mini py-del" data-id="'+v.payment_id+'">刪除</button>':'')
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
  window.location = API+'?action=payment_export&'+qs(f);
});
$('#btnPrint').on('click',function(){ window.print(); });

/* ══ 付款單編輯 ══ */
if(CAN_EDIT){
  var editId = 0;

  /* 錯誤即時偵測：輸入當下就驗，紅框＋欄位旁寫「為什麼錯」，不等送出才報 */
  function setErr($el, id, msg){
    $el.toggleClass('bad', !!msg);
    $('#'+id).text(msg||'');
    return !msg;
  }
  function vVendor(){
    var v=$.trim($('#pyVendor').val());
    if(v==='') return setErr($('#pyVendor'),'errVendor','請填廠商；沖帳時只挑得到這家廠商的採購單');
    return setErr($('#pyVendor'),'errVendor','');
  }
  function vDate(){
    var v=$('#pyDate').val();
    if(!v) return setErr($('#pyDate'),'errDate','請填出帳日');
    if(!/^\d{4}-\d{2}-\d{2}$/.test(v)) return setErr($('#pyDate'),'errDate','日期格式要是 YYYY-MM-DD');
    return setErr($('#pyDate'),'errDate','');
  }
  function vAmount(){
    var raw=$.trim($('#pyAmount').val());
    if(raw==='')          return setErr($('#pyAmount'),'errAmount','請填付款金額');
    var v=parseFloat(raw);
    if(isNaN(v))          return setErr($('#pyAmount'),'errAmount','付款金額只能填數字');
    if(v<=0)              return setErr($('#pyAmount'),'errAmount','付款金額必須大於 0');
    return setErr($('#pyAmount'),'errAmount','');
  }
  $('#pyVendor').on('input change', vVendor);
  $('#pyDate').on('input change', vDate);
  $('#pyAmount').on('input change', vAmount);

  function openPy(v){
    editId = v ? Number(v.payment_id) : 0;
    $('#pyTitle').text(v ? ('修改付款單 '+v.payment_no) : '登錄付款');
    $('#pyVendor').val(v?v.vendor_name:'').data('vid', v?(v.vendor_id||''):'');
    $('#pyDate').val(v?v.pay_date:new Date().toISOString().slice(0,10));
    $('#pyMethod').val(v?(v.method||'匯款'):'匯款');
    $('#pyAmount').val(v?v.amount:'');
    $('#pyFee').val(v?v.fee:0);
    $('#pyBank').val(v?(v.bank||''):'');
    $('#pyCheckNo').val(v?(v.check_no||''):'');
    $('#pyCheckDue').val(v?(v.check_due||''):'');
    $('#pyNote').val(v?(v.note||''):'');
    $('.f-err').text(''); $('#mkPy .frm input,#mkPy .frm select').removeClass('bad');
    openMask('mkPy');
    setTimeout(function(){ $('#pyVendor').focus(); },80);
  }
  $('#btnNew').on('click',function(){ pendingAlloc=null; openPy(null); });
  $(document).on('click','.py-edit',function(){ openPy(rows[parseInt($(this).data('i'),10)]); });

  $('#btnPySave').on('click',function(){
    var okAll = [vVendor(), vDate(), vAmount()].every(Boolean);
    if(!okAll){ $('#mkPy .frm .bad').first().focus(); return; }
    var name=$.trim($('#pyVendor').val());
    var vid='';
    vendors.forEach(function(v){ if(v.vendor_name===name) vid=v.vendor_id; });
    var pa=(!editId && pendingAlloc && pendingAlloc.name===name)?pendingAlloc:null;
    if(pa && pa.vid) vid=pa.vid;
    var d={payment_id:editId, vendor_id:vid, vendor_name:name,
           pay_date:$('#pyDate').val(), method:$('#pyMethod').val(),
           amount:parseFloat($('#pyAmount').val())||0, fee:parseFloat($('#pyFee').val())||0,
           bank:$.trim($('#pyBank').val()), check_no:$.trim($('#pyCheckNo').val()),
           check_due:$('#pyCheckDue').val(), note:$.trim($('#pyNote').val()), csrf:CSRF};
    var $b=$(this).prop('disabled',true).html('<i class="fa fa-spinner fa-spin"></i> 存檔中…');
    $.post(API+'?action=payment_save', d, function(r){
      $b.prop('disabled',false).html('<i class="fa fa-check"></i> 存檔');
      if(!r.ok){ toast(esc(r.error||'存檔失敗'), true); return; }
      closeMask('mkPy'); toast(esc(r.message)); load();
      if(pa && r.payment_id){
        pendingAlloc=null;
        $.post(API+'?action=payment_alloc_save',{csrf:CSRF,payment_id:r.payment_id,allocs:JSON.stringify(pa.allocs)},function(r2){
          if(!r2.ok){ toast(esc(r2.error||'自動沖帳失敗，請到付款單按「沖帳」手動處理'), true); return; }
          toast(esc(r.message+'；'+r2.message)); load(); if($('#upPanel').is(':visible')) upLoad();
        },'json').fail(function(){ toast('自動沖帳失敗，請到付款單按「沖帳」手動處理', true); });
        return;
      }
      if(!editId && r.payment_id) setTimeout(function(){ openAlloc(r.payment_id); },400);
    },'json').fail(function(x){
      $b.prop('disabled',false).html('<i class="fa fa-check"></i> 存檔');
      var m='存檔失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){}
      toast(esc(m), true);
    });
  });

  $('#btnUpPay').on('click',function(){
    var sel=Object.keys(UPSEL).map(function(k){ return UPSEL[k]; });
    if(!sel.length){ toast('請先勾選要付款的單據', true); return; }
    var vids={}; sel.forEach(function(r){ vids[r.vendor_id||r.vendor_name]=1; });
    if(Object.keys(vids).length>1){ openMulti(sel); return; }
    var sum=0; sel.forEach(function(r){ sum+=r.open_amt; });
    pendingAlloc = {name:sel[0].vendor_name, vid:sel[0].vendor_id, allocs:sel.map(function(r){ return {req_id:r.req_id, src:r.src, amount:r.open_amt}; })};
    openPy(null);
    $('#pyVendor').val(sel[0].vendor_name).data('vid',sel[0].vendor_id);
    $('#pyAmount').val(Math.round(sum*100)/100);
    $('#pyNote').val('沖 '+sel.map(function(r){ return r.req_no; }).join('、').substr(0,150));
    vVendor(); vAmount();
  });
  /* 勾了多家廠商：每家廠商各建一張付款單，金額＝該廠商勾選單據的未付合計，並自動沖帳 */
  var multiGroups=[];
  function openMulti(sel){
    var g={}; sel.forEach(function(r){ var k=r.vendor_id||r.vendor_name; (g[k]=g[k]||{vid:r.vendor_id,name:r.vendor_name,sum:0,allocs:[]});
      g[k].sum+=r.open_amt; g[k].allocs.push({req_id:r.req_id,src:r.src,amount:r.open_amt}); });
    multiGroups=Object.keys(g).map(function(k){ g[k].sum=Math.round(g[k].sum*100)/100; return g[k]; });
    var tot=0, h=multiGroups.map(function(x){ tot+=x.sum; return '<tr><td class="l">'+esc(x.name)+'</td><td>'+x.allocs.length+' 張</td><td class="r"><b>'+nf(x.sum)+'</b></td></tr>'; }).join('');
    $('#mtBody').html(h+'<tr><td colspan="2" class="r"><b>合計</b></td><td class="r"><b>'+nf(tot)+'</b></td></tr>');
    $('#mtDate').val(new Date().toISOString().slice(0,10)); $('#mtMsg').text('');
    openMask('mkMulti');
  }
  $('#btnMtSave').on('click',function(){
    var date=$('#mtDate').val(), method=$('#mtMethod').val();
    if(!date){ $('#mtMsg').text('請填出帳日'); return; }
    var $b=$(this).prop('disabled',true), i=0, ok=0, errs=[];
    (function next(){
      if(i>=multiGroups.length){
        $b.prop('disabled',false); closeMask('mkMulti');
        toast('已建立並沖帳 '+ok+' 張付款單'+(errs.length?'；失敗：'+esc(errs.join('；')):''), errs.length>0);
        load(); upLoad(); return;
      }
      var x=multiGroups[i++]; $('#mtMsg').text('處理中 '+i+'/'+multiGroups.length+'：'+x.name);
      $.post(API+'?action=payment_save',{csrf:CSRF,payment_id:0,vendor_id:x.vid,vendor_name:x.name,pay_date:date,method:method,amount:x.sum,fee:0,
        note:'批次登錄付款（'+x.allocs.length+' 張）'},function(r){
        if(!r.ok){ errs.push(x.name+'：'+(r.error||'建立失敗')); next(); return; }
        $.post(API+'?action=payment_alloc_save',{csrf:CSRF,payment_id:r.payment_id,allocs:JSON.stringify(x.allocs)},function(r2){
          if(!r2.ok) errs.push(x.name+'：付款單已建立但沖帳失敗（'+(r2.error||'')+'）'); else ok++;
          next();
        },'json').fail(function(){ errs.push(x.name+'：沖帳失敗'); next(); });
      },'json').fail(function(){ errs.push(x.name+'：建立失敗'); next(); });
    })();
  });

  /* ══ 沖帳 ══ */
  function openAlloc(pid){
    $('#alHead').html(''); $('#alBox').html('<div style="padding:14px;color:#7d6242;">載入中…</div>');
    $('#alTally').text('');
    openMask('mkAl');
    $.post(API+'?action=payment_alloc_options',{payment_id:pid},function(r){
      if(!r.ok){ $('#alBox').html('<div class="warn">'+esc(r.error||'載入失敗')+'</div>'); return; }
      alData=r;
      var p=r.payment;
      $('#alTitle').text('沖帳　'+p.payment_no+'　'+p.vendor_name);
      $('#alHead').html('<div class="info">付款 <b>'+nf(p.amount)+'</b> 元（'+esc(p.pay_date)
        +'　'+esc(p.method||'')+'）　廠商 <b>'+esc(p.vendor_name)+'</b><br>'
        +'把金額填到下面各張採購單的「本次沖帳」欄；沒填完的部分會留作暫付款。'
        +'全額沖完的採購單會自動標記為已付。</div>');
      renderAlloc();
    },'json').fail(function(){ $('#alBox').html('<div class="warn">載入失敗</div>'); });
  }
  $(document).on('click','.py-alloc',function(){ openAlloc($(this).data('id')); });

  /* ══ 付款傳票：勾選多張付款單（可跨廠商、可跨頁）→ 一張傳票 ══ */
  function vTable(lines){
    var d=0,c=0,h='<table class="rv-t"><thead><tr><th style="width:150px;">會計科目</th><th>摘要</th><th style="width:110px;">借方</th><th style="width:110px;">貸方</th></tr></thead><tbody>';
    (lines||[]).forEach(function(l){
      if(l.side==='D') d+=Number(l.amount); else c+=Number(l.amount);
      h+='<tr><td>'+esc(l.code+' '+l.name)+'</td><td class="l" style="'+(l.side==='C'?'padding-left:22px;':'')+'">'+esc(l.memo||'')+'</td>'
        +'<td class="r">'+(l.side==='D'?Number(l.amount).toLocaleString('en-US',{minimumFractionDigits:0,maximumFractionDigits:2}):'')+'</td>'
        +'<td class="r">'+(l.side==='C'?Number(l.amount).toLocaleString('en-US',{minimumFractionDigits:0,maximumFractionDigits:2}):'')+'</td></tr>';
    });
    d=Math.round(d*100)/100; c=Math.round(c*100)/100;
    return h+'<tr><td colspan="2" class="r"><b>合計</b>'+(Math.abs(d-c)<0.01?' <span style="color:#5C7A2E;">✓ 平衡</span>':' <span style="color:#C0392B;">不平衡</span>')+'</td><td class="r"><b>'+nf(d)+'</b></td><td class="r"><b>'+nf(c)+'</b></td></tr></tbody></table>';
  }
  function selIds(){ return Object.keys(SEL).map(Number); }
  function selRefresh(){ $('#selCnt').text(selIds().length); }
  $(document).on('change','.sel-py',function(){
    var id=Number($(this).data('id')); if(this.checked) SEL[id]=1; else delete SEL[id]; selRefresh();
  });
  $(document).on('change','#chkAll',function(){
    var on=this.checked; $('.sel-py').each(function(){ this.checked=on; var id=Number($(this).data('id')); if(on) SEL[id]=1; else delete SEL[id]; }); selRefresh();
  });
  $('#btnBatchVch').on('click',function(){
    var ids=selIds();
    if(!ids.length){ toast('請先勾選要開傳票的付款單（可跨廠商、可換頁繼續勾）', true); return; }
    openMask('mkBv'); $('#bvBody').html('<div style="padding:14px;color:#7d6242;">產生分錄中…</div>');
    $.post(API+'?action=pay_vch_batch_preview',{ids:JSON.stringify(ids)},function(r){
      if(!r.ok){ $('#bvBody').html('<div class="warn">'+esc(r.error||'無法產生')+'</div>'); return; }
      $('#bvBody').html('<div style="margin-bottom:8px;color:#6b5a45;font-size:13px;">共 <b>'+r.payments.length+'</b> 張付款單、合計 <b>'+nf(r.debit)+'</b>：'
        +r.payments.map(function(x){ return esc(x.payment_no)+'（'+esc(x.vendor)+' '+nf(x.amount)+'）'; }).join('、')+'</div>'
        +vTable(r.lines)
        +'<div class="rv-f"><label>傳票日期</label><input type="date" id="bvDate" value="'+esc(r.pay_date)+'">'
        +'<label>ERP 傳票號碼</label><input type="text" id="bvNo" maxlength="14" placeholder="V-1151126001，或只輸入流水號" data-eg-skip>'
        +'<button class="btn-mini" id="bvSave"'+(r.balanced?'':' disabled')+'>建立合併傳票</button></div>'
        +'<div style="color:#7d6242;font-size:12px;margin-top:6px;">借＝應付帳款（逐採購單）、沒沖到的餘額借預付貨款、匯費借銀行手續費；貸＝現金／應付票據（支票）／銀行存款。</div>');
    },'json').fail(function(x){ var m='產生失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} $('#bvBody').html('<div class="warn">'+esc(m)+'</div>'); });
  });
  $(document).on('click','#bvSave',function(){
    var $b=$(this); $b.prop('disabled',true);
    $.post(API+'?action=pay_vch_batch_save',{csrf:CSRF,ids:JSON.stringify(selIds()),voucher_date:$('#bvDate').val(),voucher_no:$('#bvNo').val()},function(r){
      if(!r.ok){ $b.prop('disabled',false); toast(esc(r.error||'建立失敗'), true); return; }
      toast(esc(r.message)); SEL={}; selRefresh(); $('#mkBv').removeClass('show'); load();
    },'json').fail(function(x){ $b.prop('disabled',false); var m='建立失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m), true); });
  });
  $(document).on('click','.py-vch',function(){
    var pid=$(this).data('id'); $('#pvTitle').text('付款傳票　'+$(this).data('no')); openMask('mkPv');
    $('#pvBody').html('<div style="padding:14px;color:#7d6242;">載入中…</div>');
    $.post(API+'?action=pay_vch_of',{payment_id:pid},function(r){
      var v=(r.vouchers||[]).filter(function(x){ return x.status==='ok'; })[0];
      if(!v){ $('#pvBody').html('<div style="padding:10px;color:#7d6242;">這張付款單還沒開傳票。請在清單勾選後按「合併開傳票」（只勾一張就是單張傳票）。</div>'); return; }
      $('#pvBody').html((Number(v.stale)&&!v.review?'<div class="warn"><b>這張付款單已修改，傳票分錄需要重作。</b>　<button class="btn-mini pv-redo" data-id="'+v.pv_id+'">重作傳票（沿用原傳票單號）</button></div>':'')+vTable(v.lines)+'<div class="rv-f"><b>傳票 '+esc(v.voucher_no)+'</b>　'+esc(String(v.voucher_date).replace(/-/g,'.'))
        +(v.batch_cnt>1?'　<span style="color:#7d6242;">（合併傳票：與其他 '+(v.batch_cnt-1)+' 張付款單共用，上表只列本張的分錄）</span>':'')
        +'　'+(v.review?('<span style="color:#5C7A2E;"><b>已覆核</b>　'+esc(v.review.by)+'　'+esc(String(v.review.date).replace(/-/g,'.'))+'</span>'+(CAN_REVIEW?'　<button class="btn-mini pv-rev" data-mode="off" data-id="'+v.pv_id+'">取消覆核</button>':''))
          :((CAN_REVIEW?'<button class="btn-mini pv-rev" data-mode="on" data-id="'+v.pv_id+'" style="color:#5C7A2E;">覆核</button>　':'')
            +'<button class="btn-mini pv-void" data-id="'+v.pv_id+'">'+(v.batch_cnt>1?'作廢整張合併傳票':'作廢傳票')+'</button>'))
        +'<span style="color:#7d6242;font-size:12px;">　覆核後鎖定；作廢（或取消覆核）後才可修改付款單／沖帳</span></div>');
    },'json').fail(function(){ $('#pvBody').html('<div class="warn">載入失敗</div>'); });
  });
  $(document).on('click','.pv-redo',function(){
    if(!confirm('依目前的付款資料重新產生分錄，傳票單號與日期不變。確定重作？')) return;
    var $b=$(this).prop('disabled',true);
    $.post(API+'?action=vch_x_redo',{csrf:CSRF,kind:'pay',id:$b.data('id')},function(r){
      if(!r.ok){ $b.prop('disabled',false); toast(esc(r.error||'重作失敗'), true); return; }
      toast(esc(r.message)); $('#mkPv').removeClass('show'); load();
    },'json').fail(function(x){ $b.prop('disabled',false); var m='重作失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m), true); });
  });
  $(document).on('click','.pv-rev',function(){
    var $b=$(this), on=$b.data('mode')==='on';
    if(!confirm(on?'覆核後這張傳票會鎖定，不可修改或作廢。確定覆核？':'取消覆核後傳票才可修改。確定取消覆核？')) return;
    $b.prop('disabled',true);
    $.post(API+'?action=vch_review',{csrf:CSRF,kind:'pay',id:$b.data('id'),mode:on?'on':'off'},function(r){
      if(!r.ok){ $b.prop('disabled',false); toast(esc(r.error||'失敗'), true); return; }
      toast(esc(r.message)); $('#mkPv').removeClass('show'); load();
    },'json').fail(function(x){ $b.prop('disabled',false); var m='失敗'; try{ m=JSON.parse(x.responseText).error||m; }catch(e){} toast(esc(m), true); });
  });
  $(document).on('click','.pv-void',function(){
    if(!confirm('確定作廢這張傳票？作廢後可重新開立。（若是合併傳票，整張一起作廢）')) return;
    $.post(API+'?action=pay_vch_void',{csrf:CSRF,pv_id:$(this).data('id')},function(r){
      if(!r.ok){ toast(esc(r.error||'作廢失敗'), true); return; } toast(esc(r.message)); $('#mkPv').removeClass('show'); load();
    },'json');
  });

  function renderAlloc(){
    var ps=alData.purchases||[], allocs=alData.allocs||[];
    var cur={};
    ps.forEach(function(v){ if(Number(v.this_paid)>0.005) cur[v.src+':'+v.req_id]=Number(v.this_paid); });

    if(!ps.length){
      $('#alBox').html('<div class="warn">這家廠商目前沒有未付完的月結採購單、進貨單或加工移轉憑單。<br>'
        +'可能原因：採購單還沒下單（詢價／簽核中不算應付）、已經付清、'
        +'或被判定成現金／零用金（到「應付對帳單」頁按「現金／零用金（未列入）」可查看並改判）。</div>');
      updateTally(); return;
    }
    var h='<table class="a-t"><thead><tr><th>單號（採購／進貨／加工）</th><th>標題</th><th>帳款月份</th><th>發票號碼</th>'
        +'<th>含稅總額</th><th>已付(其他)</th><th>可沖額度</th><th>本次沖帳<br>未稅</th><th>稅額</th><th>本次沖帳<br>含稅</th></tr></thead><tbody>';
    ps.forEach(function(v,i){
      var other=Number(v.paid_amt)-Number(v.this_paid);
      var ck=v.src+':'+v.req_id;
      h+='<tr><td><b>'+esc(v.req_no)+'</b>'+(v.src==='TLOG'?' <span style="font-size:11px;color:#8A5A2B;">（整月）</span>':'')+'</td>'
        +'<td class="l">'+esc((v.title||'').substr(0,18))+'</td>'
        +'<td>'+esc(v.billing_month)+'</td>'
        +'<td>'+esc(v.invoice_no||'—')+'</td>'
        +'<td class="r">'+nf(v.grand_total)+'</td>'
        +'<td class="r">'+(Math.abs(other)>0.005?nf(other):'')+'</td>'
        +'<td class="r"><b>'+nf(v.available)+'</b></td>'
        +'<td><input type="number" class="alloc-net" data-i="'+i+'" step="0.01" value="'
          +(cur[ck]!==undefined?netOf(v,cur[ck]):'')+'"></td>'
        +'<td class="r alloc-tax" data-i="'+i+'">'
          +(cur[ck]!==undefined?nf(Math.round((cur[ck]-netOf(v,cur[ck]))*100)/100):'')+'</td>'
        +'<td><input type="number" class="alloc-in" data-i="'+i+'" data-id="'+v.req_id+'" data-src="'+v.src+'" step="0.01" value="'
          +(cur[ck]!==undefined?cur[ck]:'')+'"></td></tr>';
    });
    $('#alBox').html(h+'</tbody></table>');
    updateTally();
  }

  /* 含稅金額 → 未稅（依該採購單的稅率；全額＝其未稅小計，避免四捨五入差 1 元） */
  function netOf(v,gross){
    var gt=Number(v.grand_total)||0, sub=Number(v.subtotal)||0;
    if(gt<=0) return gross;
    if(Math.abs(gross-gt)<0.005) return sub;
    return Math.round(gross*sub/gt*100)/100;
  }
  /* 未稅 → 含稅：輸入的未稅等於或超過這張單剩餘未稅額，就直接取可沖額度（整張沖完不留 1 元尾差） */
  function grossOf(v,net){
    var gt=Number(v.grand_total)||0, sub=Number(v.subtotal)||0, av=Number(v.available)||0;
    if(sub<=0) return net;
    var netAv=Math.round(av*sub/gt*100)/100;
    if(net>=netAv-0.005 && net<=netAv+0.005) return av;
    return Math.round(net*gt/sub);
  }
  $(document).on('input','.alloc-net',function(){
    var i=parseInt($(this).data('i'),10), v=alData.purchases[i];
    var $g=$('.alloc-in[data-i="'+i+'"]'), $t=$('.alloc-tax[data-i="'+i+'"]');
    if(this.value===''){ $g.val(''); $t.text(''); updateTally(); return; }
    var net=parseFloat(this.value)||0, gross=grossOf(v,net);
    $g.val(gross); $t.text(nf(Math.round((gross-net)*100)/100));
    updateTally();
  });
  $(document).on('input','.alloc-in',function(){
    var i=parseInt($(this).data('i'),10), v=alData.purchases[i];
    var $n=$('.alloc-net[data-i="'+i+'"]'), $t=$('.alloc-tax[data-i="'+i+'"]');
    if(this.value===''){ $n.val(''); $t.text(''); return; }
    var g=parseFloat(this.value)||0, n=netOf(v,g);
    $n.val(n); $t.text(nf(Math.round((g-n)*100)/100));
  });

  function updateTally(){
    var p=alData.payment, sum=0, over=false;
    $('.alloc-in').each(function(){
      var v=parseFloat(this.value)||0;
      var i=parseInt($(this).data('i'),10);
      var av=Number((alData.purchases[i]||{}).available)||0;
      var bad=(v>av+0.005) || (v<-0.005);
      $(this).toggleClass('over', bad);
      if(bad) over=true;
      sum+=v;
    });
    var left=Math.round((Number(p.amount)-sum)*100)/100;
    var msg='已分配 <b>'+nf(sum)+'</b>　／　付款 '+nf(p.amount);
    if(left>0.005)       msg+='　／　暫付款 <b style="color:#C0392B;">'+nf(left)+'</b>';
    else if(left<-0.005) msg+='　／　<b style="color:#C0392B;">超過付款金額 '+nf(-left)+'</b>';
    if(over) msg+='　／　<b style="color:#C0392B;">有欄位超過可沖額度</b>';
    $('#alTally').html(msg);
    $('#btnAlSave').prop('disabled', over || left<-0.005);
  }
  $(document).on('input','.alloc-in', updateTally);

  $('#btnAlAuto').on('click',function(){
    if(!alData) return;
    var left=Number(alData.payment.amount)||0;
    $('.alloc-in').each(function(){
      var i=parseInt($(this).data('i'),10), av=Number(alData.purchases[i].available)||0;
      if(av<=0 || left<=0.005){ this.value=''; return; }
      var take=Math.min(av,left);
      this.value=Math.round(take*100)/100;
      left-=take;
    });
    $('.alloc-in').trigger('input');
    updateTally();
  });
  $('#btnAlClear').on('click',function(){ $('.alloc-in,.alloc-net').val(''); $('.alloc-tax').text(''); updateTally(); });

  $('#btnAlSave').on('click',function(){
    var allocs=[];
    $('.alloc-in').each(function(){
      var v=parseFloat(this.value);
      if(!isNaN(v) && Math.abs(v)>0.005) allocs.push({req_id:Number($(this).data('id')), src:$(this).data('src'), amount:v});
    });
    var $b=$(this).prop('disabled',true).html('<i class="fa fa-spinner fa-spin"></i> 儲存中…');
    $.post(API+'?action=payment_alloc_save',
      {csrf:CSRF, payment_id:alData.payment.payment_id, allocs:JSON.stringify(allocs)},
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


/* ══ 未付款應付清單 ══ */
var UP = [], UPSEL = {}, pendingAlloc = null, UPLOCK = '1';
function upKey(r){ return r.src+':'+r.req_id+':'+r.vendor_id; }
function upLoad(){
  $('#upBody').html('<tr><td colspan="11" style="padding:14px;color:#7d6242;">載入中…</td></tr>');
  $.post(API+'?action=ap_unpaid',{lock:UPLOCK},function(r){
    if(!r.ok){ $('#upBody').html('<tr><td colspan="11">'+esc(r.error||'載入失敗')+'</td></tr>'); return; }
    UP=r.rows||[]; UPSEL={}; upRender();
  },'json').fail(function(){ $('#upBody').html('<tr><td colspan="11">載入失敗</td></tr>'); });
}
function upRender(){
  var kw=$.trim($('#upKw').val()).toLowerCase(), h='', tot={g:0,v:0,o:0}, n=0;
  UP.forEach(function(r,i){
    var hay=(r.vendor_name+' '+r.vendor_id+' '+r.req_no+' '+(r.title||'')+' '+(r.invoice_no||'')).toLowerCase();
    if(kw && hay.indexOf(kw)<0) return;
    n++; tot.g+=r.grand_total; tot.v+=Number(r.voucher_amt)||0; tot.o+=r.open_amt;
    var diff = r.voucher_amt!==null && Math.abs(r.voucher_amt-r.grand_total)>0.5;
    h+='<tr>'+(CAN_EDIT?'<td><input type="checkbox" class="up-sel" data-i="'+i+'"'+(UPSEL[upKey(r)]?' checked':'')+'></td>':'')
      +'<td class="l">'+esc(r.vendor_name)+'</td><td><b>'+esc(r.req_no)+'</b></td>'
      +'<td class="l">'+esc((r.title||'').substr(0,18))+'</td><td>'+esc(r.billing_month)+'</td>'
      +'<td>'+esc(r.invoice_no||'—')+'</td><td class="r">'+nf(r.grand_total)+'</td>'
      +'<td class="r"'+(diff?' style="color:#C0392B;" title="傳票金額（含稅）與發票金額不同"':'')+'>'+(r.voucher_amt===null?'—':nf(r.voucher_amt))+'</td>'
      +'<td>'+esc(r.voucher_no||'')+'</td><td class="r">'+(r.paid_amt>0.005?nf(r.paid_amt):'')+'</td>'
      +'<td class="r"><b style="color:#C0392B;">'+nf(r.open_amt)+'</b></td></tr>';
  });
  $('#upBody').html(h||'<tr><td colspan="11" style="padding:14px;color:#7d6242;">沒有未付款的應付</td></tr>');
  $('#upSum').html('共 <b>'+n+'</b> 筆　發票 '+nf(tot.g)+'　傳票 '+nf(tot.v)+'　未付 <b style="color:#C0392B;">'+nf(tot.o)+'</b>');
}
$('#btnUnpaid,#btnUnpaid0').on('click',function(){
  var lk=String($(this).data('lock')), $p=$('#upPanel');
  if($p.is(':visible') && UPLOCK===lk){ $p.hide(); return; }
  UPLOCK=lk; $('#upTitle').text(lk==='1'?'已鎖帳・未付款應付':'未鎖帳・未付款應付'); $p.show(); upLoad();
});
$('#upKw').on('input',upRender);
$(document).on('change','#upAll',function(){
  var on=this.checked, kw=$.trim($('#upKw').val()).toLowerCase();
  UP.forEach(function(r){
    var hay=(r.vendor_name+' '+r.vendor_id+' '+r.req_no+' '+(r.title||'')+' '+(r.invoice_no||'')).toLowerCase();
    if(kw && hay.indexOf(kw)<0) return;
    if(on) UPSEL[upKey(r)]=r; else delete UPSEL[upKey(r)];
  });
  $('.up-sel').prop('checked',on);
});
$(document).on('change','.up-sel',function(){
  var r=UP[parseInt($(this).data('i'),10)]; if(this.checked) UPSEL[upKey(r)]=r; else delete UPSEL[upKey(r)];
});

/* 刪除（僅會計管理員） */
if(CAN_ADMIN){
  $(document).on('click','.py-del',function(){
    var id=$(this).data('id');
    if(!confirm('確定刪除這筆付款單？其沖帳明細會一併刪除，相關採購單的付款狀態會重算回未付。')) return;
    $.post(API+'?action=payment_delete',{csrf:CSRF, payment_id:id},function(r){
      if(!r.ok){ toast(esc(r.error||'刪除失敗'), true); return; }
      toast(esc(r.message)); load();
    },'json').fail(function(){ toast('刪除失敗', true); });
  });
}
})(jQuery);
</script>
</body>
</html>
