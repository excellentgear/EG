<?php
/**
 * 申請採購（含採購入帳與入庫）
 * 流程：申請(金額可留白) → 採購詢價填實際金額 → 依總額判定簽核 → 核准 → 下單
 *       → 到貨(入庫待領/直接交付請購人/不列管) → 記帳(發票、付款) → 結案
 * 採購品主檔三層：類別 → 品項 → 規格變體(=採購料號)，另有標籤與依類別自訂的規格屬性
 * 資料一律走 src/store/Purchase_API.php；權限 src/common/purchase_lib.php
 */
session_start();
if (!isset($_SESSION['userName'])) {
    $_SESSION['lastpage'] = "../../views/pages/purchase_request.php";
    header("Location:../../index.php");
    exit;
}
include_once '../../src/common/_config.php';
include_once '../../src/common/DBConnection.php';
include_once '../../src/common/purchase_lib.php';

$db = (new DBConnection())->getPDO();
purchase_ensure_schema($db);
$pqUser = purchase_current_user($db);
$perms  = purchase_perms($db, $pqUser);
$roleLabel = purchase_role_names($db, (int)($pqUser['id'] ?? 0), $perms);   // 顯示管理員自訂的角色名稱
$pureApplicant = purchase_is_pure_applicant($perms);
$showSignTab = purchase_sign_tab_visible($db, (int)($pqUser['id'] ?? 0), $perms);
$av = @filemtime(__FILE__) ?: time();
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>申請採購</title>
    <link href="../../resource/css/bootstrap.css" rel="stylesheet">
    <link href="../../resource/css/font-awesome.css" rel="stylesheet">
    <link href="../../resource/css/nprogress.css" rel="stylesheet">
    <link href="../../resource/css/custom.css" rel="stylesheet">
<style>
/* ── 暖色系調色盤（ai-rules/10）：淺底深棕字、深底白字 ── */
:root{
  --pq-line:#E8D5B5; --pq-bg:#FDF8EF; --pq-bg2:#FFF7E8; --pq-ink:#5b3a1e; --pq-ink2:#8a6d45;
  --pq-warm:#F0A24B; --pq-warm-d:#d98a33; --pq-soft:#F7E0BD; --pq-deep:#8A5A2B; --pq-red:#DD5138;
}
#sidebar-menu{visibility:hidden;}
.right_col .page-title{margin:8px 0 4px;overflow:hidden;}
.pq-tabs{display:flex;flex-wrap:wrap;gap:6px;margin:6px 0 10px;border-bottom:2px solid var(--pq-line);padding-bottom:6px;}
.pq-tab{border:1.5px solid var(--pq-line);background:#fff;color:var(--pq-ink);border-radius:6px 6px 0 0;
  padding:6px 14px;font-size:14px;cursor:pointer;position:relative;}
.pq-tab:hover{background:var(--pq-soft);}
.pq-tab.on{background:var(--pq-warm);color:#fff;border-color:var(--pq-warm-d);font-weight:bold;}
.pq-tab .badge-n{background:var(--pq-red);color:#fff;border-radius:9px;font-size:11px;padding:0 6px;margin-left:5px;}
.pq-tab.on .badge-n{background:#fff;color:var(--pq-red);}
.pq-toolbar{display:flex;flex-wrap:wrap;gap:6px;align-items:center;border:1.5px solid var(--pq-line);
  border-radius:8px;padding:8px 10px;margin-bottom:10px;background:var(--pq-bg);}
.pq-toolbar label{margin:0;font-size:13px;color:var(--pq-ink);font-weight:normal;}
.pq-toolbar select,.pq-toolbar input,.pq-btn{height:30px;font-size:13px;line-height:1;padding:0 10px;
  border:1px solid #D8BE93;border-radius:4px;background:#fff;color:var(--pq-ink);}
.pq-btn{cursor:pointer;}
.pq-btn:hover{background:var(--pq-soft);}
.pq-btn.warm{background:var(--pq-warm);color:#fff;border-color:var(--pq-warm-d);}
.pq-btn.warm:hover{background:var(--pq-warm-d);}
.pq-btn.danger{background:var(--pq-red);color:#fff;border-color:#b8412c;}
.pq-btn:disabled{opacity:.5;cursor:not-allowed;}
.pq-role{margin-left:auto;font-size:13px;color:var(--pq-ink);background:var(--pq-soft);border-radius:12px;padding:4px 12px;}
.pq-role .fa-question-circle{cursor:pointer;color:#b5762a;margin-left:5px;}
.pq-stat{display:flex;flex-wrap:wrap;gap:20px;align-items:center;margin-bottom:8px;
  border:1.5px solid var(--pq-line);border-radius:8px;padding:10px 14px;background:var(--pq-bg2);}
.pq-udlist{display:grid;grid-template-columns:repeat(2,1fr);gap:4px 12px;max-height:340px;overflow:auto;}
.pq-udrow{display:flex;align-items:center;gap:6px;margin:0;font-weight:normal;font-size:14px;cursor:pointer;padding:3px 4px;border-radius:4px;}
.pq-udrow:hover{background:var(--pq-bg2);}
.pq-udchip{display:inline-block;background:#F7E0BD;color:#5b3a1e;border-radius:10px;padding:1px 10px;font-size:12px;margin:0 4px 2px 0;}
.pq-ppbtns{display:flex;flex-wrap:wrap;gap:8px;}
.pq-ppbtn{border:1.5px solid var(--pq-line);background:#fff;color:var(--pq-ink);border-radius:6px;padding:7px 16px;font-size:14px;cursor:pointer;}
.pq-ppbtn:hover{background:var(--pq-bg2);}
.pq-ppbtn.on{background:#F0A24B;border-color:#D98A2E;color:#fff;font-weight:bold;}
.pq-phase{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-bottom:8px;}
.pq-card{border:1.5px solid var(--pq-line);background:#fff;color:var(--pq-ink);border-radius:8px;padding:6px 16px;cursor:pointer;display:flex;align-items:baseline;gap:8px;}
.pq-card .n{font-size:20px;font-weight:bold;color:var(--pq-deep);}
.pq-card .l{font-size:13px;}
.pq-card.on{background:#F0A24B;border-color:#D98A2E;color:#fff;}
.pq-card.on .n{color:#fff;}
.pq-chk{margin:0 0 0 6px;font-size:13px;color:var(--pq-ink);cursor:pointer;font-weight:normal;}
.pq-chk input{margin-right:4px;vertical-align:-2px;}
.pq-stat .n{font-size:20px;font-weight:bold;color:var(--pq-deep);}
.pq-stat .l{font-size:12px;color:var(--pq-ink2);}
.pq-pager{display:flex;justify-content:flex-end;align-items:center;gap:6px;margin-bottom:6px;font-size:13px;color:var(--pq-ink);}
.pq-pager button{border:1px solid #D8BE93;background:#fff;border-radius:4px;height:26px;min-width:28px;cursor:pointer;color:var(--pq-ink);}
.pq-pager button.on{background:var(--pq-warm);color:#fff;border-color:var(--pq-warm-d);}
.pq-pager button:disabled{opacity:.4;cursor:not-allowed;}
.pq-wrap{overflow-x:auto;border:1px solid var(--pq-line);border-radius:6px;background:#fff;}
table.pq-table{width:100%;border-collapse:collapse;font-size:13px;}
table.pq-table th,table.pq-table td{border:1px solid #EADFC8;padding:5px 8px;text-align:center;white-space:nowrap;}
table.pq-table th{background:var(--pq-soft);color:var(--pq-ink);font-weight:bold;}
table.pq-table tbody tr:hover{background:#FFFBF3;}
/* 單據清單：緊湊列高，單號欄只佔內容寬 */
#listTable th,#listTable td{padding:2px 6px;line-height:1.35;}
#listTable th:first-child,#listTable td:first-child{width:1%;}
#listTable .pq-btn{height:22px;padding:0 8px;line-height:20px;}
#listTable .pill{padding:0 8px;line-height:18px;}
table.pq-table td.l{text-align:left;} table.pq-table td.r{text-align:right;}
.pq-empty{padding:22px;color:var(--pq-ink2);text-align:center;}
/* 狀態 pill：顏色不是唯一資訊，一律配文字 */
.pill{display:inline-block;border-radius:10px;padding:1px 9px;font-size:12px;border:1px solid transparent;}
.pill.submitted{background:#FFF3E0;color:#8A5A2B;border-color:#E8D5B5;}
.pill.pending_sup,.pill.pending_top{background:#FBE3C4;color:#8A4A0F;border-color:#EBB878;}
.pill.quoting{background:#E8F1FB;color:#2D5F8B;border-color:#B7D0E8;}
.q-cheap{background:#EAF6E3;border:1px solid #9CC585;border-radius:4px;padding:1px 6px;font-weight:bold;color:#3E6F26;}
.q-other{display:inline-block;margin:1px 4px 1px 0;padding:0 6px;border:1px solid #E0D2B8;border-radius:4px;color:#6b4415;font-size:12px;}
.pill.quoted{background:var(--pq-soft);color:#7a4a12;border-color:#dcbf8c;}
.pill.approved{background:#F3E2C7;color:#6b4415;border-color:#dcbf8c;}
.pill.ordered{background:var(--pq-warm);color:#fff;}
.pill.partial{background:#E8A87C;color:#fff;}
.pill.received{background:var(--pq-deep);color:#fff;}
.pill.closed{background:#EFE6D7;color:#7b6448;border-color:#ddd0b8;}
.pill.rejected{background:var(--pq-red);color:#fff;}
.pill.canceled{background:#CFC3B0;color:#4a3c2a;}
.pill.paid{background:var(--pq-deep);color:#fff;} .pill.unpaid{background:#FFF3E0;color:#8A5A2B;border-color:#E8D5B5;}
.urg{background:var(--pq-warm);color:#fff;border-radius:8px;padding:0 6px;font-size:11px;}
.kw-tag{cursor:pointer;display:inline-block;background:#FFF3E0;color:#8A5A2B;border:1px solid #E8D5B5;border-radius:10px;padding:0 7px;margin:2px 3px 0 0;font-size:11px;line-height:17px;}
.kw-tag:hover{background:#F0A24B;color:#fff;}
.tag-chip{display:inline-block;background:var(--pq-soft);color:var(--pq-ink);border:1px solid #dcbf8c;
  border-radius:9px;padding:0 7px;font-size:11px;margin:1px;}
/* 遮罩 / 跳窗 */
.pq-mask{display:none;position:fixed;inset:0;background:rgba(60,40,20,.45);z-index:2000;overflow:auto;padding:24px 10px;}
.pq-mask.show{display:block;}
.pq-modal{background:#fff;max-width:820px;margin:0 auto;border-radius:8px;box-shadow:0 8px 30px rgba(0,0,0,.3);}
.pq-modal.wide{max-width:1140px;}
.pq-modal .m-head{background:var(--pq-deep);color:#fff;padding:9px 14px;border-radius:8px 8px 0 0;
  font-size:15px;display:flex;align-items:center;}
.pq-modal .m-close{margin-left:auto;cursor:pointer;font-size:18px;line-height:1;}
.pq-modal .m-body{padding:14px 16px;max-height:74vh;overflow:auto;}
.pq-modal .m-foot{padding:10px 16px;border-top:1px solid var(--pq-line);text-align:right;background:var(--pq-bg);border-radius:0 0 8px 8px;}
.pq-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px;margin-bottom:10px;}
.pq-fld label{display:block;font-size:12px;color:var(--pq-ink2);margin-bottom:2px;}
.pq-fld input,.pq-fld select,.pq-fld textarea{width:100%;border:1px solid #D8BE93;border-radius:4px;
  padding:4px 8px;font-size:13px;color:var(--pq-ink);background:#fff;}
.pq-fld textarea{min-height:56px;}
.pq-sec{border:1px solid var(--pq-line);border-radius:6px;padding:10px;margin-bottom:12px;background:var(--pq-bg);}
.pq-sec h5{margin:0 0 8px;font-size:14px;color:var(--pq-deep);font-weight:bold;}
/* 數字欄：不要上下增減鈕 */
input[type=number]{-moz-appearance:textfield;}
input[type=number]::-webkit-outer-spin-button,input[type=number]::-webkit-inner-spin-button{-webkit-appearance:none;margin:0;}
.money{font-variant-numeric:tabular-nums;}
.flow{display:flex;flex-wrap:wrap;gap:4px;align-items:center;font-size:12px;color:var(--pq-ink2);margin-bottom:8px;}
.flow i{color:#c9ad80;}
.flow .cur{background:var(--pq-warm);color:#fff;border-radius:9px;padding:1px 8px;}
.flow .dn{background:var(--pq-soft);color:var(--pq-ink);border-radius:9px;padding:1px 8px;}
.hint{font-size:12px;color:var(--pq-ink2);}
/* 角色權限設定：三欄（角色清單／角色內容／擁有者） */
.pq-role-mgr{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-start;}
.pq-role-col{border:1px solid var(--pq-line);border-radius:6px;background:#fff;min-width:200px;}
.pq-role-hd{background:var(--pq-soft);color:var(--pq-deep);font-size:12px;font-weight:bold;
  padding:5px 10px;border-radius:6px 6px 0 0;display:flex;justify-content:space-between;align-items:center;}
.pq-role-item{padding:6px 10px;border-bottom:1px solid var(--pq-line);cursor:pointer;font-size:13px;}
.pq-role-item:hover{background:#FFF3E0;}
.pq-role-item.on{background:#F0A24B;color:#fff;font-weight:bold;}
.pq-role-item.sys{color:#a5866a;cursor:not-allowed;}
.pq-feat{display:block;font-size:13px;font-weight:normal;padding:2px 0;cursor:pointer;}
.pq-feat input{width:auto;margin:0 6px 0 0;}
/* 附件類別：改成標籤直接點，比下拉少一次操作 */
.att-tag{display:inline-block;border:1px solid #D8BE93;background:#fff;color:var(--pq-ink);
  border-radius:12px;padding:2px 12px;font-size:12px;cursor:pointer;margin-right:4px;}
.att-tag.on{background:#F0A24B;border-color:#F0A24B;color:#fff;font-weight:bold;}
/* 用途選擇是「開在申請單之上」的第二層 modal，明確墊高避免被蓋住 */
#mPurpose{z-index:2100;}
/* 用途歸屬：申請單最重要的一格，給它獨立區塊 */
.pq-purpose{border:1px solid #E2C58F;background:#FFF7EA;border-radius:6px;padding:10px 12px;margin-bottom:12px;}
.pq-purpose-lb{display:block;font-size:13px;font-weight:bold;color:var(--pq-deep);margin-bottom:6px;}
.pq-purpose-box{display:flex;gap:8px;align-items:center;flex-wrap:wrap;}
.pq-purpose-box .pq-purpose-none{color:#a5866a;font-size:13px;}
.pq-purpose-tag{display:inline-flex;align-items:center;gap:6px;background:#F0A24B;color:#fff;
  border-radius:12px;padding:3px 12px;font-size:13px;}
.pq-purpose-tag .k{background:rgba(255,255,255,.28);border-radius:8px;padding:0 7px;font-size:11px;}
/* 逐列覆寫用的小標籤 */
.pq-pp-cell{display:flex;align-items:center;gap:4px;flex-wrap:wrap;font-size:12px;}
.pq-pp-same{color:#a5866a;cursor:pointer;text-decoration:underline dotted;}
.pq-pp-set{background:#F7E0BD;color:#6b4415;border-radius:10px;padding:1px 8px;cursor:pointer;}
.pq-pp-clr{color:#DD5138;cursor:pointer;font-weight:bold;}
/* 用途選擇 modal 的搜尋結果 */
.pp-row{padding:5px 8px;border-bottom:1px solid var(--pq-line);cursor:pointer;font-size:13px;}
.pp-row:hover{background:#FFF3E0;}
.pp-row .m{font-weight:bold;color:var(--pq-deep);}
.pp-row .s{color:var(--pq-ink);}
.pp-row .x{color:var(--pq-ink2);font-size:12px;}
#ppList{max-height:300px;overflow:auto;border:1px solid var(--pq-line);border-radius:4px;background:#fff;margin-top:6px;}
.sug{border:1px solid var(--pq-line);border-radius:4px;background:#FFFBF3;padding:6px 8px;font-size:12px;color:#8a5a1e;margin-top:4px;}
.print-only{display:none;}
@media print{
  .pq-tabs,.pq-toolbar,.nav_menu,.left_col,footer,.pq-pager,.pq-role,.no-print,.pq-mask{display:none !important;}
  .right_col{margin-left:0 !important;padding:0 !important;}
  .print-only{display:block;}
  table.pq-table{font-size:11px;} .pq-wrap{border:none;}
  body{background:#fff;}
}
</style>
</head>
<body class="nav-sm">
<div class="container body">
<div class="main_container">
    <?php include '../partPage/sideAndTopBarMenu.html' ?>
    <div class="right_col" role="main">
        <div class="page-title" style="display:flex;align-items:center;flex-wrap:wrap;">
            <h2 style="margin:6px 0;">申請採購
                <small style="color:#8a6d45;">申請 → 採購詢價 → 依金額簽核 → 下單 → 到貨入帳入庫</small></h2>
            <span class="pq-role" id="pqRoleTop">目前角色：<b><?= htmlspecialchars($roleLabel) ?></b>
                <i class="fa fa-question-circle" id="btnRoleHelp" title="角色權限說明"></i></span>
        </div>
        <div class="clearfix"></div>
        <div class="print-only" id="printHead" style="text-align:center;font-size:16px;font-weight:bold;margin-bottom:6px;"></div>

<?php if (!$perms['canEnter']): ?>
        <div class="pq-sec" style="text-align:center;padding:30px;">
            <h4 style="color:#8A5A2B;"><i class="fa fa-lock"></i> 無申請採購權限</h4>
            <p class="hint">請洽管理者於「使用者權限設定」指派「申請採購／採購作業／到貨入庫／採購檢閱」等角色。</p>
        </div>
<?php else: ?>
        <div class="pq-tabs" id="tabs">
            <button class="pq-tab on" data-tab="mine">📋 我的申請 <span class="badge-n" id="bg-mine" style="display:none;"></span></button>
            <?php if ($perms['canBuy']): ?>
            <button class="pq-tab" data-tab="buy">🛒 採購作業 <span class="badge-n" id="bg-buy" style="display:none;"></span></button>
            <?php endif; ?>
            <?php if ($showSignTab): ?>
            <button class="pq-tab" data-tab="sign">✍️ 待我簽核 <span class="badge-n" id="bg-sign" style="display:none;"></span></button>
            <?php endif; ?>
            <?php if ($perms['canBuy']): ?>
            <button class="pq-tab" data-tab="unpaid">💰 未付款 <span class="badge-n" id="bg-unpaid" style="display:none;"></span></button>
            <?php endif; ?>
            <?php if ($perms['canView']): ?>
            <button class="pq-tab" data-tab="all">📚 全部單據</button>
            <?php endif; ?>
            <?php if (!$pureApplicant): ?>
            <button class="pq-tab" data-tab="master">🏷️ 採購品主檔</button>
            <?php endif; ?>
            <?php if ($perms['canAdmin']): ?>
            <button class="pq-tab" data-tab="setting">⚙️ 設定</button>
            <?php endif; ?>
        </div>

        <!-- ═══ 單據清單（我的/採購/簽核/未付款/全部 共用）═══ -->
        <div id="view-list">
            <div class="pq-toolbar">
                <?php if ($perms['canApply']): ?>
                <button class="pq-btn warm" id="btnNew"><i class="fa fa-plus"></i> 提出採購申請</button>
                <?php endif; ?>
<?php if (!$pureApplicant): ?>
                <label>狀態</label>
                <select id="fStatus"><option value="">全部</option></select>
                <label>付款</label>
                <select id="fPay"><option value="">全部</option><option value="unpaid">未付</option><option value="paid">已付</option></select>
<?php endif; ?>
                <label>申請日</label>
                <input type="date" id="fFrom" title="起日"> ~ <input type="date" id="fTo" title="迄日">
                <input type="text" id="fKw" placeholder="單號/品名/廠商/發票號" style="width:190px;">
                <button class="pq-btn" id="btnSearch"><i class="fa fa-search"></i> 查詢</button>
                <button class="pq-btn" id="btnCsv"><i class="fa fa-file-text-o"></i> 匯出CSV</button>
                <?php if (!$pureApplicant): ?><button class="pq-btn" onclick="window.print()"><i class="fa fa-print"></i> 列印</button><?php endif; ?>
            </div>

            <div class="pq-phase" id="phaseBar" style="display:none;">
                <button type="button" class="pq-card on" data-phase="active"><span class="n" id="phActive">—</span><span class="l" id="phActiveL">進行中</span></button>
                <button type="button" class="pq-card" data-phase="done"><span class="n" id="phDone">—</span><span class="l" id="phDoneL">已完成</span></button>
                <label class="pq-chk"><input type="checkbox" id="chkDone"> 顯示已完成<span class="hint" id="phHint"></span></label>
            </div>

            <div class="pq-stat">
                <div><span class="n" id="stCnt">—</span> <span class="l">筆數</span></div>
                <?php if (!$pureApplicant): ?><div><span class="n money" id="stSum">—</span> <span class="l">含稅總額合計</span></div><?php endif; ?>
                <?php if (!$pureApplicant): ?><div><span class="n money" id="stUnpaid">—</span> <span class="l">其中未付款</span></div><?php endif; ?>
                <div class="l" style="margin-left:auto;" id="stHint"></div>
            </div>

            <div class="pq-pager">
                <span>每頁</span>
                <select id="pageSize" style="height:26px;border:1px solid #D8BE93;border-radius:4px;">
                    <option>5</option><option selected>10</option><option>20</option><option>50</option>
                </select>
                <span id="pgInfo"></span>
                <span id="pgBtns"></span>
            </div>

            <div class="pq-wrap">
                <table class="pq-table" id="listTable">
                    <thead><tr>
                        <th>單號</th><th>標題</th><th>用途</th><th>申請人</th><th>部門</th><th>品項</th>
                        <th>廠商</th><?php if (!$pureApplicant): ?><th>含稅總額</th><?php endif; ?><th>狀態</th><?php if (!$pureApplicant): ?><th>付款</th><?php endif; ?><th>申請日</th><th class="no-print">操作</th>
                    </tr></thead>
                    <tbody id="listBody"><tr><td colspan="12" class="pq-empty">載入中…</td></tr></tbody>
                </table>
            </div>
            <div class="hint" style="margin-top:5px;" id="listFoot"></div>
        </div>

        <!-- ═══ 採購品主檔 ═══ -->
        <div id="view-master" style="display:none;">
            <div class="pq-toolbar">
                <?php if ($perms['canBuy']): ?>
                <button class="pq-btn warm" id="btnNewItem"><i class="fa fa-plus"></i> 新增品項</button>
                <button class="pq-btn" id="btnBrands"><i class="fa fa-copyright"></i> 品牌清單</button>
                <?php endif; ?>
                <?php if ($perms['canAdmin']): ?>
                <button class="pq-btn" id="btnTags"><i class="fa fa-tags"></i> 標籤管理</button>
                <button class="pq-btn" id="btnAttrs"><i class="fa fa-list-ul"></i> 規格屬性設定</button>
                <button class="pq-btn" id="btnPurposes"><i class="fa fa-crosshairs"></i> 用途設定</button>
                <?php endif; ?>
                <label>類別</label><select id="mCat"><option value="">全部</option></select>
                <label>標籤</label><select id="mTag"><option value="">全部</option></select>
                <input type="text" id="mKw" placeholder="品名/編碼/規格" style="width:180px;">
                <button class="pq-btn" id="mSearch"><i class="fa fa-search"></i> 查詢</button>
                <span class="hint" style="margin-left:auto;">同一個「鑽頭」只建一次品項，不同尺寸＝底下多個規格，不必重複建料號</span>
            </div>
            <div class="pq-pager">
                <span>每頁</span>
                <select id="mPageSize" style="height:26px;border:1px solid #D8BE93;border-radius:4px;">
                    <option>5</option><option>10</option><option selected>20</option><option>50</option>
                </select>
                <span id="mPgInfo"></span><span id="mPgBtns"></span>
            </div>
            <div class="pq-wrap">
                <table class="pq-table" id="itemTable">
                    <thead><tr><th>品項編碼</th><th>類別</th><th>品名</th><th>標籤</th>
                        <th>規格數</th><th>目前庫存</th><th>預設廠商</th><th class="no-print">操作</th></tr></thead>
                    <tbody id="itemBody"><tr><td colspan="8" class="pq-empty">載入中…</td></tr></tbody>
                </table>
            </div>
        </div>

        <!-- ═══ 設定 ═══ -->
        <?php if ($perms['canAdmin']): ?>
        <div id="view-setting" style="display:none;">
            <div class="pq-sec" style="max-width:760px;">
                <h5>申請後的主管簽核範圍（任一位簽核即通過）</h5>
                <div class="pq-grid">
                    <div class="pq-fld"><label>誰可以簽「申請人主管」這一關</label>
                        <select id="cfgSupMode">
                            <option value="any">上方任一位主管（本單位職位高於申請人者＋往上各層單位主管，到課級為止）</option>
                            <option value="level">限定職級以上的主管</option>
                            <option value="direct">只有正上方的直屬單位主管</option>
                        </select></div>
                    <div class="pq-fld" id="cfgSupLvWrap"><label>職級上限（1＝最高；3＝組長級以上都可簽）</label>
                        <input type="number" id="cfgSupLv" min="1" max="10" step="1"></div>
                </div>
                <p class="hint">主管不在時自動走代理人。找不到任何主管時改由最高主管簽核。改動只影響之後才送簽的單。</p>
                <h5 style="margin-top:14px;">詢價後給最高主管的方式</h5>
                <div class="pq-grid">
                    <div class="pq-fld" style="grid-column:1/-1;"><label>採購按「詢價送簽」之後</label>
                        <select id="cfgTopMode">
                            <option value="threshold">只有超過金額門檻的單才給最高主管簽核（不需簽核的不通知）</option>
                            <option value="all">每一張都給最高主管簽核（不論金額）</option>
                            <option value="notify">超過門檻的給最高主管簽核；不需簽核的單據僅通知最高主管</option>
                        </select></div>
                </div>
                <p class="hint">用途屬於「自動簽核」類別的單據不受影響。</p>
                <h5 style="margin-top:14px;">詢價後簽核金額門檻（超過免簽上限時，再給最高主管簽一次）</h5>
                <div class="pq-grid">
                    <div class="pq-fld"><label>免簽上限（含稅總額 ≤ 此金額免簽核）</label>
                        <input type="number" id="cfgL1" step="1"></div>
                    <div class="pq-fld"><label>一層簽核上限（超過此金額需主管＋高階核准兩層）</label>
                        <input type="number" id="cfgL2" step="1"></div>
                </div>
                <p class="hint">第一層＝申請人的部門主管（主管不在時自動走代理人／權責分離規則）；
                   第二層＝具「高階核准」角色者。門檻改動只影響之後才送簽的單。</p>
            </div>
            <div class="pq-sec" style="max-width:760px;">
                <h5>列印表單綁定的 AS 文件</h5>
                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    <span id="cfgAsLabel" class="hint">尚未綁定</span>
                    <button class="pq-btn" id="btnCfgAs" type="button"><i class="fa fa-link"></i> 選擇 AS 文件</button>
                </div>
                <p class="hint">列印的表單名稱取自這份文件，頁尾右下角印文件編號（版次依申請日期回推）。</p>
            </div>
            <div class="pq-sec" style="max-width:760px;">
                <h5>到貨入庫可選的儲位</h5>
                <input type="text" id="cfgRecvLocKw" autocomplete="off" placeholder="輸入部分儲位代碼篩選" style="max-width:260px;margin-bottom:6px;">
                <span class="hint" id="cfgRecvLocCnt"></span>
                <div id="cfgRecvLocs" style="max-height:200px;overflow:auto;border:1px solid #e8d9bf;border-radius:4px;padding:6px 8px;background:#fff;"></div>
                <p class="hint">「登錄到貨」選「入庫待領」時，入庫儲位只能從這裡勾選的儲位挑（輸入部分字元可篩選）。<b>一個都不勾＝不限，所有儲位都可選</b>。儲位本身在庫存管理的主資料設定維護。</p>
            </div>
            <div class="pq-sec" style="max-width:760px;">
                <h5>自動簽核的用途類別</h5>
                <div id="cfgAutoTypes"></div>
                <p class="hint">勾選的用途，採購詢完價後<b>不論金額都直接視為核准、不通知簽核者，也不通知送單人</b>。
                   整張單的用途（含各品項另外指定的用途）都要在勾選範圍內才適用，有一項不在就照原本的金額門檻簽核。
                   沒勾選任何類別＝全部照金額門檻。只影響之後才詢價的單。</p>
            </div>
            <div class="pq-sec" style="max-width:760px;">
                <h5>附件儲存路徑（DB 只存檔名，完整路徑由此設定即時組出）</h5>
                <div class="pq-fld">
                    <label>實體存放路徑（磁碟或網路資料夾）</label>
                    <input type="text" id="cfgNas" placeholder="例：\\excellentnas\AS9100維護\ERP AS9100文件(勿刪)\採購　或　\\excellentnas\AS9100維護\ERP AS9100文件(勿刪)\採購">
                </div>
                <div id="cfgNasState" class="hint" style="margin-top:6px;"></div>
                <p class="hint" style="margin-top:6px;">
                    只需要填這一個。附件下載一律由系統讀檔後送出（會檢查權限），
                    <b>所以網路磁碟代號（Z:\…）和 UNC 路徑（\\\\主機\\分享\\…）都可以直接填</b>，不必是能被瀏覽器直接開的位置。<br>
                    換 NAS 或搬資料夾時，把資料夾原封不動複製過去、改這裡即可，舊附件立刻讀得到。
                    每張單會在底下自動開一個以單號命名的子資料夾（新增中還沒存檔的附件先放 <code>_temp</code>）。
                </p>
            </div>
            <div class="pq-sec" style="max-width:760px;">
                <h5>詢價單下拉選項（一行一個）</h5>
                <div class="pq-grid">
                    <div class="pq-fld"><label>付款方式</label><textarea id="cfgPayM" rows="6" style="width:100%;resize:both;"></textarea></div>
                    <div class="pq-fld"><label>發票方式</label><textarea id="cfgInvM" rows="6" style="width:100%;resize:both;"></textarea></div>
                </div>
                <p class="hint">採購詢價時的「付款方式」「發票方式」下拉會照這裡的順序顯示。「現金」固定會出現在付款方式裡，「無發票」固定會出現在發票方式裡。已存在單據上的舊選項不受影響。</p>
            </div>
            <div class="pq-sec" style="max-width:760px;">
                <h5>列印表頭／表尾</h5>
                <div class="pq-grid">
                    <div class="pq-fld"><label>表頭</label><input type="text" id="cfgPh"></div>
                    <div class="pq-fld"><label>表尾</label><input type="text" id="cfgPf"></div>
                </div>
                <button class="pq-btn warm" id="btnSaveCfg"><i class="fa fa-save"></i> 儲存設定</button>
            </div>

            <?php if ($perms['isAdmin']): ?>
            <!-- 角色權限：名稱與可操作/可視內容都由管理員自訂（沿用全站 Roles_API + role_features） -->
            <div class="pq-sec">
                <h5>角色權限設定（角色名稱與能做／看得到什麼，都由你自己定）</h5>
                <p class="hint" style="margin-bottom:8px;">
                    左邊選或新增角色 → 右邊改名稱、勾這個角色能看到什麼／能做什麼。
                    <b>權限由上而下包含</b>：勾了「詢價下單」就自動含到貨入庫、申請、檢閱，不必逐個勾。
                    此處為本頁專用角色，與其他頁面不連動；「管理者」固定擁有全部權限、不可修改。
                </p>
                <p class="hint" style="margin-bottom:8px;padding:6px 10px;background:#FFF7EA;border:1px solid #E2C58F;border-radius:4px;">
                    <i class="fa fa-info-circle"></i> <b>「誰擁有這個角色」不在這裡設定</b>——人員對應角色全站統一在
                    <a href="../user/user_permissions.php#purc-role-section" target="_blank"><b>人員權限設定頁</b></a>
                    的「申請採購 角色指派」區塊，才不會兩個地方各改一半。這裡只負責定義角色的名稱與內容。
                </p>
                <div class="pq-role-mgr">
                    <div class="pq-role-col" style="flex:0 0 210px;">
                        <div class="pq-role-hd">角色
                            <button class="pq-btn warm" id="btnRoleAdd" style="padding:1px 8px;">＋ 新增</button></div>
                        <div id="roleList"></div>
                    </div>
                    <div class="pq-role-col" style="flex:1;">
                        <div class="pq-role-hd">角色內容</div>
                        <div id="roleEdit" style="display:none;padding:10px;">
                            <div class="pq-fld" style="margin-bottom:8px;"><label>角色名稱</label>
                                <div style="display:flex;gap:6px;">
                                    <input type="text" id="roleName" style="flex:1;">
                                    <button class="pq-btn" id="btnRoleRename">改名</button>
                                    <button class="pq-btn danger" id="btnRoleDel">刪除</button>
                                </div>
                            </div>
                            <div style="font-size:12px;font-weight:bold;color:var(--pq-deep);margin:8px 0 4px;">可視內容（看得到什麼）</div>
                            <div id="featView"></div>
                            <div style="font-size:12px;font-weight:bold;color:var(--pq-deep);margin:10px 0 4px;">可操作（能做什麼）</div>
                            <div id="featOp"></div>
                            <button class="pq-btn warm" id="btnRoleFeatSave" style="margin-top:10px;">
                                <i class="fa fa-save"></i> 儲存功能</button>
                            <p class="hint" style="margin-top:6px;">「看得到金額／廠商」沒勾的人，連 API 回應裡都拿不到這些欄位；
                               但<b>自己提的單</b>與<b>輪到自己簽核的單</b>一律看得到（不然沒辦法簽）。</p>
                        </div>
                        <div id="roleEditHint" class="hint" style="padding:24px;text-align:center;">請在左側選一個角色，或按「＋ 新增」</div>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
<?php endif; ?>
    </div>
    <?php include '../partPage/footer.html' ?>
</div>
</div>

<!-- ══ 申請單編輯 ══ -->
<div class="pq-mask" id="mReq"><div class="pq-modal wide">
    <div class="m-head"><span id="reqTitle">提出採購申請</span><span class="m-close" onclick="closeMask('mReq')">✕</span></div>
    <div class="m-body">
        <div class="pq-purpose">
            <label class="pq-purpose-lb">這筆採購是為了什麼？ <span style="color:#DD5138;">*</span></label>
            <div id="rTypeBtns" class="pq-ppbtns" style="margin-bottom:6px;"></div>
            <div class="pq-purpose-box">
                <span id="rPurposeShow" class="pq-purpose-none">請點選上方用途</span>
                <button class="pq-btn warm" id="btnPickPurpose" style="display:none;"><i class="fa fa-crosshairs"></i> 選擇用途</button>
            </div>
            <p class="hint" style="margin:4px 0 0;">選了訂單／BOM／料號，這筆花費才算得進該筆的成本；耗材、辦公用品請選「常備品補貨」。</p>
        </div>
        <div class="pq-purpose" style="background:#fff;">
            <label class="pq-purpose-lb">使用部門（選填，可複選）</label>
            <div class="pq-purpose-box">
                <span id="rUdShow" class="pq-purpose-none">未指定</span>
                <button class="pq-btn" type="button" id="btnPickUd"><i class="fa fa-sitemap"></i> 選擇使用部門</button>
            </div>
            <p class="hint" style="margin:4px 0 0;">被選到的部門，其主管可在「我的申請」看到這筆採購的品項與進度。個別品項的使用部門不同時，在下方品項的「使用部門」欄另設。</p>
        </div>
        <div class="pq-fld" style="margin-bottom:10px;"><label>指定廠商（選填）</label>
            <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
                <input type="text" id="rDVendor" autocomplete="off" style="width:260px;" title="客戶或主管指定要向這家買時才填；輸入廠商名稱或編號，從清單點選">
                <button class="pq-btn" id="rDVendorClr" type="button" title="清除指定廠商">清除</button>
                <span class="hint">整張單都向這家買。個別品項要指定別家，在下面品項的「指定廠商」欄填。</span>
            </div>
            <div id="rDVendorList"></div>
        </div>
        <div class="pq-grid">
            <div class="pq-fld"><label>申請日期 <span id="rBackTag" style="display:none;background:#F0A24B;color:#fff;border-radius:8px;padding:0 8px;font-size:11px;">補單</span></label>
                <input type="date" id="rApply"><span class="hint" id="rApplyHint">補過去的單可改日期，早於今天會標示為補單</span></div>
            <div class="pq-fld pq-req-detail"><label>希望到貨日</label><input type="date" id="rNeed"></div>
            <div class="pq-fld"><label>申請人／部門 <span id="rProxyTag" style="display:none;background:#F0A24B;color:#fff;border-radius:8px;padding:0 8px;font-size:11px;">補單</span></label>
                <input type="text" id="rWho" readonly style="background:#F5EEE2;">
                <select id="rRequester" data-eg-filter="輸入姓名或部門篩選…" style="display:none;"></select>
                <span class="hint" id="rRequesterHint" style="display:none;">替別人補單時改選申請人；單據會註記是誰補單</span></div>
            <div class="pq-fld pq-req-detail"><label>急件</label>
                <label style="display:flex;align-items:center;gap:6px;height:30px;font-weight:normal;cursor:pointer;">
                    <input type="checkbox" id="rUrgent" style="width:auto;margin:0;"> 整張單都是急件
                </label>
                <span class="hint">也可以只勾下面某幾項</span></div>
        </div>
        <div class="pq-fld" style="margin-bottom:10px;"><label>補充說明（選填）</label><textarea id="rReason" placeholder="有特別要求再寫，例：要同一廠牌、附發票"></textarea></div>
        <!-- 標題由後端自動組（用途＋品名），一般使用者看不到也不用填；採購版才開放手改 -->
        <div class="pq-fld pq-full-only pq-req-detail" style="margin-bottom:10px;"><label>標題（留白＝自動帶入用途＋品名）</label><input type="text" id="rTitle" placeholder="留白就好"></div>

        <p id="reqSimpleNote" class="hint" style="display:none;margin:0 0 10px;">這類申請不用填品項和希望到貨日，採購收到後會在詢價時填實際金額；有估價單或照片可以在下面上傳。</p>
        <div class="pq-sec pq-req-detail">
            <h5 id="reqItemSecTitle">要買什麼</h5>
            <!-- 找採購品：一般使用者不必先查主檔，直接打品名就好；採購版才需要綁採購料號 -->
            <div class="pq-full-only" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin-bottom:8px;">
                <select id="pkCat" style="height:28px;border:1px solid #D8BE93;border-radius:4px;"><option value="">全部類別</option></select>
                <select id="pkTag" style="height:28px;border:1px solid #D8BE93;border-radius:4px;"><option value="">全部標籤</option></select>
                <input type="text" id="pkKw" placeholder="搜採購品（例：鑽頭 5）" style="height:28px;border:1px solid #D8BE93;border-radius:4px;padding:0 8px;width:220px;">
                <button class="pq-btn" id="pkGo"><i class="fa fa-search"></i> 找採購品</button>
                <button class="pq-btn" id="pkFree"><i class="fa fa-pencil"></i> 直接手打</button>
            </div>
            <div id="pkResult" class="hint pq-full-only">在上方搜尋採購品後點選加入；主檔沒有的東西可直接手打。</div>
            <div class="pq-wrap" style="margin-top:8px;">
                <table class="pq-table" id="reqItemTable">
                    <thead><tr id="reqItemHead"></tr></thead>
                    <tbody id="reqItemBody"></tbody>
                </table>
            </div>
            <div style="margin-top:6px;">
                <button class="pq-btn" id="btnAddRow"><i class="fa fa-plus"></i> 再加一項</button>
            </div>
            <p class="hint" style="margin-top:4px;">「用途」預設沿用上面選的，整張單同一個用途就不用理它；某一項是為了別的訂單／料號才點開改。「急」可以只勾其中幾項。</p>
        </div>

        <div class="pq-sec">
            <h5>附件（選填，現在就能上傳）</h5>
            <!-- 附件分類改成標籤直接點（不用下拉）；一般使用者連分類都不必選，一律歸「其他」 -->
            <div class="pq-full-only" id="attTagWrap" style="margin-bottom:6px;">
                <span class="hint" style="margin-right:6px;">類別</span>
                <span class="att-tag" data-v="quote">估價單</span>
                <span class="att-tag" data-v="invoice">發票</span>
                <span class="att-tag" data-v="receipt">收據</span>
                <span class="att-tag on" data-v="other">其他</span>
            </div>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                <!-- 選檔與上傳合成一個動作：選好就自動送，不必再按一次「上傳」 -->
                <label class="pq-btn warm" id="attPick" style="margin:0;display:inline-flex;align-items:center;gap:6px;cursor:pointer;">
                    <i class="fa fa-paperclip"></i> 選擇檔案（可多選）
                    <input type="file" id="attFile" multiple style="display:none;">
                </label>
                <span class="hint" id="attHint">選好就自動上傳．支援圖片／PDF／Office，單檔 20MB 內</span>
            </div>
            <div id="attList" style="margin-top:6px;"></div>
        </div>
    </div>
    <div class="m-foot">
        <button class="pq-btn" onclick="closeMask('mReq')">取消</button>
        <button class="pq-btn warm" id="btnSaveReq"><i class="fa fa-save"></i> 送出申請</button>
    </div>
</div></div>

<!-- ══ 使用部門選擇（單頭與逐列共用） ══ -->
<div class="pq-mask" id="mUseDept"><div class="pq-modal">
    <div class="m-head"><span id="udTitle">選擇使用部門</span><span class="m-close" onclick="closeMask('mUseDept')">✕</span></div>
    <div class="m-body">
        <input type="text" id="udKw" placeholder="輸入部門名稱篩選" autocomplete="off" style="width:100%;margin-bottom:8px;">
        <div id="udList" class="pq-udlist"></div>
    </div>
    <div class="m-foot">
        <button class="pq-btn" id="udClear" type="button">清除</button>
        <button class="pq-btn" onclick="closeMask('mUseDept')">取消</button>
        <button class="pq-btn warm" id="udOk"><i class="fa fa-check"></i> 確定</button>
    </div>
</div></div>

<!-- ══ 用途歸屬選擇（單頭與逐列共用同一個） ══ -->
<div class="pq-mask" id="mPurpose"><div class="pq-modal">
    <div class="m-head"><span id="ppTitle">選擇用途</span><span class="m-close" onclick="closeMask('mPurpose')">✕</span></div>
    <div class="m-body">
        <div class="pq-fld" style="margin-bottom:10px;">
            <label>用途類別</label>
            <div id="ppTypeBtns" class="pq-ppbtns"></div>
            <select id="ppType" style="display:none;"></select>
        </div>
        <div id="ppPickWrap" style="display:none;">
            <div class="pq-fld">
                <label id="ppKwLabel">搜尋</label>
                <input type="text" id="ppKw" placeholder="邊打邊找，不必按按鈕" autocomplete="off">
            </div>
            <div id="ppList"></div>
            <p class="hint" style="margin-top:4px;" id="ppPickHint"></p>
            <div id="ppVehAdd" style="display:none;margin-top:8px;padding:8px 10px;border:1px dashed #E2C58F;border-radius:4px;">
                <div class="hint" style="margin-bottom:6px;">新增車輛</div>
                <div style="display:flex;gap:6px;flex-wrap:wrap;">
                    <input type="text" id="ppVehPlate" placeholder="車牌（必填）" style="width:120px;" autocomplete="off">
                    <input type="text" id="ppVehName" placeholder="車型／稱呼" style="width:140px;" autocomplete="off">
                    <input type="text" id="ppVehCard" placeholder="車隊卡號（選填）" style="width:150px;" autocomplete="off">
                    <button class="pq-btn warm" id="ppVehSave" type="button"><i class="fa fa-plus"></i> 新增</button>
                </div>
                <div id="ppVehMsg" class="hint" style="margin-top:4px;"></div>
            </div>
        </div>
        <div id="ppMaintWrap" style="display:none;margin-top:10px;">
            <div class="pq-fld"><label>保養類別 <span style="color:#DD5138;">*</span></label>
                <div id="ppMaintList"></div>
                <p class="hint" style="margin:2px 0 0;">定期保養做進貨時，還可以在同一張單另外加「更換零件」等品項。</p>
            </div>
            <div id="ppMaintAdd" style="display:none;margin-top:4px;">
                <input type="text" id="ppMaintNew" placeholder="沒有想要的類別？直接輸入新增" style="width:220px;" autocomplete="off">
                <label style="font-weight:normal;margin:0 6px;cursor:pointer;"><input type="checkbox" id="ppMaintSimple" style="width:auto;margin:0 3px 0 0;">簡易申請（免填品項與到貨日）</label>
                <button class="pq-btn warm" id="ppMaintNewBtn" type="button"><i class="fa fa-plus"></i> 新增類別</button>
                <span id="ppMaintMsg" class="hint"></span>
            </div>
        </div>
        <div class="pq-fld" id="ppNoteWrap" style="display:none;margin-top:10px;">
            <label id="ppNoteLabel">說明</label>
            <input type="text" id="ppNote" placeholder="簡單寫一下是為了什麼">
        </div>
        <div style="margin-top:10px;padding:8px 10px;background:var(--pq-bg);border-radius:4px;">
            目前選擇：<span id="ppPreview" class="hint">尚未選擇</span>
        </div>
    </div>
    <div class="m-foot">
        <button class="pq-btn" id="ppClear" style="float:left;">改回沿用單頭</button>
        <button class="pq-btn" onclick="closeMask('mPurpose')">取消</button>
        <button class="pq-btn warm" id="ppOk"><i class="fa fa-check"></i> 確定</button>
    </div>
</div></div>

<!-- ══ 單據詳情 ══ -->
<div class="pq-mask" id="mDetail"><div class="pq-modal wide">
    <div class="m-head"><span id="dtTitle">採購單</span><span class="m-close" onclick="closeMask('mDetail')">✕</span></div>
    <div class="m-body" id="dtBody"></div>
    <div class="m-foot" id="dtFoot"></div>
</div></div>

<!-- ══ 採購詢價填價 ══ -->
<div class="pq-mask" id="mQuote"><div class="pq-modal wide">
    <div class="m-head"><span>採購詢價／填入實際金額</span><span class="m-close" onclick="closeMask('mQuote')">✕</span></div>
    <div class="m-body">
        <div class="pq-grid">
            <div class="pq-fld"><label>廠商</label>
                <input type="text" id="qVendor" placeholder="輸入廠商名稱搜尋" autocomplete="off">
                <div id="qVendorList"></div></div>
            <div class="pq-fld"><label>稅別</label><select id="qTax"></select></div>
            <div class="pq-fld"><label>付款方式</label><select id="qPayMethod"></select></div>
            <div class="pq-fld"><label>訂金（選填）</label><input type="number" id="qDeposit" min="0" step="1" placeholder="沒有就留空"></div>
            <div class="pq-fld"><label>發票方式</label><select id="qInvoice"></select></div>
            <div class="pq-fld"><label>報價單有效期限（選填）</label><input type="date" id="qValid"></div>
            <div class="pq-fld"><label>預計到貨日</label><input type="date" id="qExpect"></div>
            <div class="pq-fld" style="grid-column:1/-1;"><label>詢價附件（估價單等，可複選；主管可點閱）</label>
                <div id="qAtts" class="hint"></div>
                <input type="file" id="qFiles" multiple accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.bmp,.xls,.xlsx,.doc,.docx"></div>
            <div class="pq-fld" style="grid-column:1/-1;"><label>本張詢價單備註（選填）</label>
                <textarea id="qNote" rows="2" maxlength="500" style="width:100%;min-height:48px;resize:both;" placeholder="例：A 廠商交期較快；含運費…（可多行，右下角可拖曳放大）"></textarea></div>
        </div>
        <div class="pq-wrap">
            <table class="pq-table" id="quoteTable">
                <thead>
                    <tr>
                        <th colspan="5" style="background:#F3E2C7;">申請內容（唯讀，不可修改）</th>
                        <th colspan="7" style="background:var(--pq-soft);">採購實際登錄（品名／規格／數量留白＝同申請）</th>
                    </tr>
                    <tr><th title="沒勾的品項不在這張單報價，會自動拆成新單，可另找廠商詢價">本次報價</th><th>品名</th><th>規格</th><th>數量</th><th>單位</th>
                        <th>採購料號</th><th>實際品名</th><th>實際規格</th><th>數量</th>
                        <th>實際單價</th><th>採購備註</th><th>小計</th></tr>
                </thead>
                <tbody id="quoteBody"></tbody>
            </table>
        </div>
        <div class="pq-stat" style="margin-top:10px;">
            <div><span class="n money" id="qSub">0</span> <span class="l">未稅小計</span></div>
            <div><span class="n money" id="qTaxAmt">0</span> <span class="l">稅額</span></div>
            <div><span class="n money" id="qGrand">0</span> <span class="l">含稅總額</span></div>
            <div class="l hint" id="qLevelHint" style="margin-left:auto;">這裡只是記錄一家廠商的報價；各家都詢完後，到單據詳情按「詢價送簽」才會送最高主管。</div>
        </div>
    </div>
    <div class="m-foot">
        <button class="pq-btn" onclick="closeMask('mQuote')">取消</button>
        <button class="pq-btn warm" id="btnSaveQuote"><i class="fa fa-save"></i> 儲存這筆詢價</button>
    </div>
</div></div>

<!-- ══ 下單 ══ -->
<div class="pq-mask" id="mOrder"><div class="pq-modal">
    <div class="m-head"><span>已下單</span><span class="m-close" onclick="closeMask('mOrder')">✕</span></div>
    <div class="m-body">
        <div class="pq-grid">
            <div class="pq-fld"><label>下訂日期</label><input type="date" id="odDate"></div>
            <div class="pq-fld"><label>預計到貨日（選填）</label><input type="date" id="odExp"></div>
            <div class="pq-fld"><label>或：幾天後到貨（選填）</label><input type="text" id="odDays" inputmode="numeric" autocomplete="off" data-eg-hint="填天數，由下訂日往後推算預計到貨日"></div>
        </div>
        <p class="hint">預計到貨日與天數擇一即可，都不填也可以。</p>
    </div>
    <div class="m-foot">
        <button class="pq-btn" onclick="closeMask('mOrder')">取消</button>
        <button class="pq-btn warm" id="btnOrderGo"><i class="fa fa-check"></i> 確認已下單</button>
    </div>
</div></div>

<!-- ══ 進貨後修改金額（對帳鎖帳前） ══ -->
<div class="pq-mask" id="mAmend"><div class="pq-modal">
    <div class="m-head"><span>修改金額</span><span class="m-close" onclick="closeMask('mAmend')">✕</span></div>
    <div class="m-body">
        <div class="pq-wrap"><table class="pq-table"><thead><tr><th>品名</th><th style="width:15%;">數量</th><th style="width:28%;">單價（未稅，可輸入算式）</th></tr></thead>
            <tbody id="amBody"></tbody></table></div>
        <div class="pq-grid" style="margin-top:8px;">
            <div class="pq-fld"><label>未稅</label><div id="amSub" class="money" style="font-size:14px;"></div></div>
            <div class="pq-fld"><label>稅額（5%）</label><div id="amTax" class="money" style="font-size:14px;"></div></div>
            <div class="pq-fld"><label>含稅總額（可調整）</label>
                <input type="text" id="amGrand" inputmode="decimal" autocomplete="off" data-eg-skip style="text-align:right;font-weight:bold;">
                <span class="hint" id="amHint"></span></div>
        </div>
        <div style="margin-top:10px;"><b>進貨單</b>（對帳鎖帳前都可更正）<table class="pq-table" style="margin-top:4px;"><thead><tr><th style="width:28%;">到貨日期</th><th>ERP 進貨單號</th></tr></thead><tbody id="amErpBody"></tbody></table><div style="margin-top:6px;"><span id="amAttList"></span></div><div style="margin-top:4px;"><input type="file" id="amAttFile" multiple> <button type="button" class="pq-btn" id="amAttGo"><i class="fa fa-upload"></i> 上傳進貨單</button> <span class="hint" id="amAttHint"></span></div></div>
        <p class="hint">對帳鎖帳前都可修改；鎖帳後要改請會計先解鎖該月對帳。含稅總額與系統算出的差額限 ±50 元（廠商四捨五入／捨去用）。</p>
    </div>
    <div class="m-foot">
        <button class="pq-btn" onclick="closeMask('mAmend')">取消</button>
        <button class="pq-btn warm" id="btnAmendGo"><i class="fa fa-check"></i> 儲存修改</button>
    </div>
</div></div>

<!-- ══ 到貨 ══ -->
<div class="pq-mask" id="mRecv"><div class="pq-modal wide">
    <div class="m-head"><span>登錄到貨</span><span class="m-close" onclick="closeMask('mRecv')">✕</span></div>
    <div class="m-body">
        <div class="pq-grid"><div class="pq-fld"><label>到貨日期</label><input type="date" id="rcDate"></div>
            <div class="pq-fld"><label>廠商 <span style="color:#DD5138;">*</span></label>
                <input type="text" id="rcVendor" autocomplete="off">
                <div id="rcVendorList"></div>
                <span class="hint" id="rcVendorHint">輸入廠商名稱或編號，從清單點選後才算綁定</span></div>
            <div class="pq-fld"><label>ERP 進貨單號（選填）</label>
                <input type="text" id="rcErp" autocomplete="off" data-eg-hint="格式：II＋民國年＋月日＋流水號三碼，例 II1151126001">
                <span class="hint" id="rcErpHint" style="color:#B8741A;">建議填寫 ERP 進貨單號，日後對帳比對用（不填也可以登錄）</span></div>
            <div class="pq-fld" id="rcMileWrap" style="display:none;"><label>里程數（公里，選填）</label>
                <input type="text" id="rcMileage" inputmode="numeric" data-eg-hint="車輛保養時填目前里程，方便日後查紀錄；不確定可以留白" autocomplete="off"></div></div>
        <div class="pq-wrap">
            <table class="pq-table" id="recvTable">
                <thead><tr><th>品名</th><th>規格</th><th style="width:13%;">採購料號</th><th>已到／應到</th><th style="width:8%;">本次到貨</th>
                    <th style="width:11%;">單價（未稅）</th>
                    <th style="width:11%;">到貨處理</th><th style="width:14%;">入庫儲位／種類</th><th style="width:14%;">交付對象</th><th>備註</th></tr></thead>
                <tbody id="recvBody"></tbody>
            </table>
        </div>
        <div class="pq-sec" style="margin-top:8px;">
            <h5>進貨單／送貨單（選填）</h5>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                <input type="file" id="rcAttFile" multiple>
                <button class="pq-btn warm" id="rcAttGo" type="button"><i class="fa fa-upload"></i> 上傳</button>
                <span class="hint" id="rcAttHint"></span>
            </div>
            <div id="rcAttList" style="margin-top:6px;"></div>
        </div>
        <div class="pq-sec" id="rcExtraSec" style="margin-top:8px;display:none;">
            <h5>保養／維修細項（選填）</h5>
            <p class="hint" style="margin:0 0 6px;">這次實際做了哪些項目、更換了什麼，逐項記下來日後才方便追查。有金額就填單價（未稅），會一起算進這張單的金額。</p>
            <div class="pq-wrap">
                <table class="pq-table">
                    <thead><tr><th style="width:24%;">品名／項目</th><th style="width:18%;">規格</th><th style="width:8%;">數量</th>
                        <th style="width:12%;">單價（未稅）</th><th>備註</th><th style="width:4%;"></th></tr></thead>
                    <tbody id="rcExtraBody"></tbody>
                </table>
            </div>
            <button class="pq-btn" id="rcExtraAdd" type="button" style="margin-top:6px;"><i class="fa fa-plus"></i> 新增細項</button>
        </div>
        <div class="pq-sec" id="rcTotals" style="margin-top:8px;">
            <h5>金額核對</h5>
            <div class="pq-grid" style="margin:0;">
                <div class="pq-fld"><label>未稅</label><div id="rcSub" class="money" style="font-size:14px;"></div></div>
                <div class="pq-fld"><label>稅額（5%）</label><div id="rcTax" class="money" style="font-size:14px;"></div></div>
                <div class="pq-fld"><label>含稅總額（可調整）</label>
                    <input type="text" id="rcGrand" inputmode="decimal" autocomplete="off" data-eg-skip style="text-align:right;font-weight:bold;" title="廠商四捨五入或無條件捨去時，直接改這裡（可輸入算式；與系統算出的差額限 ±50 元）">
                    <span class="hint" id="rcGrandHint"></span></div>
            </div>
        </div>
        <p class="hint" style="margin-top:6px;">沒有採購料號的品項無法入庫：請按該列「綁定料號」，把它綁到既有採購料號、或當場建一支新的（或把該列改成「不列管」）。</p>
    </div>
    <div class="m-foot">
        <button class="pq-btn" onclick="closeMask('mRecv')">取消</button>
        <button class="pq-btn warm" id="btnSaveRecv"><i class="fa fa-check"></i> 確認到貨</button>
    </div>
</div></div>

<!-- ══ 綁定採購料號（採購在詢價／到貨時用；可綁既有料號，也可以真的建一個新料號） ══ -->
<div class="pq-mask" id="mBind"><div class="pq-modal wide">
    <div class="m-head"><span>採購料號</span><span class="m-close" onclick="closeMask('mBind')">✕</span></div>
    <div class="m-body">
        <div id="bdInfo" style="background:var(--pq-bg);border:1px solid var(--pq-line);border-radius:4px;padding:8px 10px;margin-bottom:8px;"></div>
        <div class="pq-tabs" id="bdTabs" style="margin:0 0 10px;">
            <button class="pq-tab on" data-bd="exist"><i class="fa fa-search"></i> 綁定現有採購料號</button>
            <button class="pq-tab" data-bd="new"><i class="fa fa-plus"></i> 建立新採購料號</button>
        </div>

        <!-- ── 綁既有 ── -->
        <div id="bdExist">
            <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin-bottom:8px;">
                <select id="bdFCat" style="height:28px;border:1px solid #D8BE93;border-radius:4px;"><option value="">全部類別</option></select>
                <select id="bdFTag" style="height:28px;border:1px solid #D8BE93;border-radius:4px;"><option value="">全部標籤</option></select>
                <input type="text" id="bdFKw" placeholder="料號／品名／規格（邊打邊找）" autocomplete="off"
                       style="height:28px;border:1px solid #D8BE93;border-radius:4px;padding:0 8px;width:260px;">
                <button class="pq-btn" id="bdFGo"><i class="fa fa-search"></i> 查詢</button>
            </div>
            <div id="bdResult" class="hint">預設帶入申請的品名去找；找不到就切到「建立新採購料號」。</div>
        </div>

        <!-- ── 建新的 ── -->
        <div id="bdNew" style="display:none;">
            <div class="pq-grid">
                <div class="pq-fld"><label>類別 <span style="color:#DD5138;">*</span></label><select id="bdCat"></select></div>
                <div class="pq-fld"><label>品項要掛哪裡 <span style="color:#DD5138;">*</span></label>
                    <div style="display:flex;gap:12px;align-items:center;height:30px;font-weight:normal;">
                        <label style="margin:0;font-weight:normal;cursor:pointer;"><input type="radio" name="bdItemMode" value="exist" style="width:auto;margin:0 4px 0 0;" checked> 掛在既有品項</label>
                        <label style="margin:0;font-weight:normal;cursor:pointer;"><input type="radio" name="bdItemMode" value="new" style="width:auto;margin:0 4px 0 0;"> 建立新品項</label>
                    </div>
                </div>
            </div>
            <div class="pq-grid" id="bdItemExistWrap">
                <div class="pq-fld" style="grid-column:1/-1;"><label>選既有品項（同一種東西的不同尺寸請掛在同一個品項下）</label>
                    <select id="bdItemSel"></select>
                    <div id="bdItemSpecs" class="hint" style="margin-top:4px;"></div>
                </div>
            </div>
            <div class="pq-grid" id="bdItemNewWrap" style="display:none;">
                <div class="pq-fld"><label>新品項品名 <span style="color:#DD5138;">*</span></label>
                    <input type="text" id="bdItemName" placeholder="例：鑽頭（尺寸放在下面規格，不要寫在品名裡）" autocomplete="off">
                    <div id="bdItemDup"></div></div>
            </div>

            <div class="pq-sec" style="margin-top:4px;">
                <h5>規格（＝這一筆採購料號代表什麼）</h5>
                <div id="bdAttrs" class="pq-grid"></div>
                <div class="pq-grid">
                    <div class="pq-fld"><label>規格說明 <span style="color:#DD5138;">*</span></label>
                        <input type="text" id="bdSpecText" placeholder="留白則由上方屬性自動組出">
                        <span class="hint" id="bdSpecHint"></span></div>
                    <div class="pq-fld"><label>採購料號</label>
                        <div style="display:flex;gap:4px;">
                            <input type="text" id="bdSpecCode" placeholder="留白＝系統自動編號" maxlength="40">
                            <button class="pq-btn" id="bdCodeAuto" title="重新取得系統建議編號" style="white-space:nowrap;">建議號</button>
                        </div>
                        <span class="hint" id="bdCodeHint">可自行輸入公司慣用編號，全系統不可重複。</span></div>
                    <div class="pq-fld"><label>單位</label><select id="bdUnit"></select></div>
                    <div class="pq-fld"><label>預設儲位</label><select id="bdLoc"></select></div>
                    <div class="pq-fld"><label>安全存量</label><input type="number" id="bdSafe" step="0.01"></div>
                </div>
                <div id="bdErr" style="display:none;color:#DD5138;font-size:13px;margin-top:4px;"></div>
            </div>
        </div>
    </div>
    <div class="m-foot">
        <button class="pq-btn danger" id="bdClear" style="float:left;display:none;"><i class="fa fa-unlink"></i> 解除綁定</button>
        <button class="pq-btn" onclick="closeMask('mBind')">取消</button>
        <button class="pq-btn warm" id="bdSave" style="display:none;"><i class="fa fa-save"></i> 建立並綁定</button>
    </div>
</div></div>

<!-- ══ 記帳 ══ -->
<div class="pq-mask" id="mAcct"><div class="pq-modal">
    <div class="m-head"><span>發票與付款</span><span class="m-close" onclick="closeMask('mAcct')">✕</span></div>
    <div class="m-body">
        <div class="pq-grid">
            <div class="pq-fld"><label>發票號碼</label><input type="text" id="aInvNo" maxlength="11" autocomplete="off" style="text-transform:uppercase;">
                <span class="hint" id="aInvErr"></span></div>
            <div class="pq-fld"><label>發票日期</label><input type="date" id="aInvDate"></div>
            <div class="pq-fld"><label>付款方式</label><select id="aPayMethod" style="height:30px;"></select>
                <span class="hint">含「現金」「零用金」會視為現金單、不進應付；現金單若是轉帳請改選匯款</span></div>
            <div class="pq-fld"><label>付款狀態</label><div id="aPayInfo" style="height:30px;line-height:30px;font-weight:bold;"></div>
                <span class="hint">付款由會計「付款沖帳」決定，這裡只顯示結果</span></div>
        </div>
        <p class="hint">存了發票之後，系統會自動建立該廠商當月的應付對帳並鎖帳、登錄廠商發票，會計可以直接開傳票。發票可以事後補。</p>
    </div>
    <div class="m-foot">
        <button class="pq-btn" onclick="closeMask('mAcct')">取消</button>
        <button class="pq-btn warm" id="btnSaveAcct"><i class="fa fa-save"></i> 儲存</button>
    </div>
</div></div>

<!-- ══ 簽核 ══ -->
<div class="pq-mask" id="mSign"><div class="pq-modal">
    <div class="m-head"><span>採購簽核</span><span class="m-close" onclick="closeMask('mSign')">✕</span></div>
    <div class="m-body" id="signBody"></div>
    <div class="m-foot">
        <button class="pq-btn" onclick="closeMask('mSign')">取消</button>
        <button class="pq-btn danger" id="btnReject"><i class="fa fa-times"></i> 駁回</button>
        <button class="pq-btn warm" id="btnApprove"><i class="fa fa-check"></i> 核准</button>
    </div>
</div></div>

<!-- ══ 品項編輯 ══ -->
<div class="pq-mask" id="mItem"><div class="pq-modal wide">
    <div class="m-head"><span id="itTitle">新增品項</span><span class="m-close" onclick="closeMask('mItem')">✕</span></div>
    <div class="m-body">
        <div class="pq-grid">
            <div class="pq-fld"><label>歸類（二選一） <span style="color:#DD5138;">*</span></label>
                <div style="display:flex;gap:14px;margin-bottom:4px;">
                    <label style="font-weight:normal;cursor:pointer;margin:0;"><input type="radio" name="itGroup" value="category" checked style="width:auto;margin:0 4px 0 0;">類別</label>
                    <label style="font-weight:normal;cursor:pointer;margin:0;"><input type="radio" name="itGroup" value="purpose" style="width:auto;margin:0 4px 0 0;">用途類別</label>
                </div>
                <select id="itCat"></select>
                <select id="itPurp" style="display:none;"></select>
                <span class="hint" id="itGroupHint">類別＝庫存分類</span></div>
            <div class="pq-fld"><label>大類／小類（選填，可不設定）</label>
                <div style="display:flex;gap:4px;">
                    <select id="itGrp1" style="flex:1;min-width:0;"></select>
                    <button class="pq-btn" type="button" id="itGrp1Add" title="新增大類">＋</button>
                </div>
                <div style="display:flex;gap:4px;margin-top:4px;">
                    <select id="itGrp2" style="flex:1;min-width:0;"></select>
                    <button class="pq-btn" type="button" id="itGrp2Add" title="在所選大類底下新增小類">＋</button>
                </div>
                <span class="hint">例：大類「包裝」→小類「紙箱」。與左邊「類別」(庫存分類)不同，只用來整理與查找</span></div>
            <div class="pq-fld"><label>品名 <span style="color:#DD5138;">*</span></label>
                <input type="text" id="itName" placeholder="例：鑽頭（尺寸請放在下方規格）" autocomplete="off">
                <div id="itDup"></div></div>
            <div class="pq-fld"><label>預設單位</label><select id="itUnit"></select></div>
            <div class="pq-fld"><label>預設廠商</label><input type="text" id="itVendor" placeholder="輸入搜尋" autocomplete="off">
                <div id="itVendorList"></div></div>
        </div>
        <div class="pq-fld" style="margin-bottom:10px;"><label>#標籤（可複選；一個品項可有多個，搜尋時打 # 開頭即可，例：#常備品）</label>
            <div id="itTags" style="border:1px solid #D8BE93;border-radius:4px;padding:6px;min-height:32px;"></div>
            <div style="display:flex;gap:6px;margin-top:4px;">
                <input type="text" id="itTagNew" maxlength="40" placeholder="輸入 #新標籤 後按 Enter 或「加入」，沒有就直接建立" autocomplete="off" style="flex:1;">
                <button class="pq-btn" type="button" id="itTagAdd">加入</button>
            </div></div>
        <div class="pq-fld" style="margin-bottom:10px;"><label>備註</label><input type="text" id="itNote"></div>

        <div class="pq-sec" id="specSec">
            <h5>規格變體（＝實際採購料號；同一品項的不同尺寸放這裡，不用另建品項）</h5>
            <div class="pq-wrap">
                <table class="pq-table" id="specTable">
                    <thead><tr><th>採購料號</th><th>規格</th><th>品牌</th><th>供應商</th><th>單位</th><th>預設儲位</th>
                        <th>安全存量</th><th>目前庫存</th><th>最近採購價</th><th class="no-print">操作</th></tr></thead>
                    <tbody id="specBody"></tbody>
                </table>
            </div>
            <button class="pq-btn warm" id="btnAddSpec" style="margin-top:8px;"><i class="fa fa-plus"></i> 新增規格</button>
            <span class="hint" id="specHint" style="margin-left:8px;"></span>
        </div>
    </div>
    <div class="m-foot">
        <button class="pq-btn" onclick="closeMask('mItem')">關閉</button>
        <button class="pq-btn" id="btnSaveItemNext" title="存好後保留類別、大小類、單位、標籤，直接開下一筆"><i class="fa fa-plus"></i> 儲存並新增下一筆</button>
        <button class="pq-btn warm" id="btnSaveItem"><i class="fa fa-save"></i> 儲存品項</button>
    </div>
</div></div>

<!-- ══ 規格編輯 ══ -->
<div class="pq-mask" id="mSpec"><div class="pq-modal wide">
    <div class="m-head"><span id="spTitle">新增規格</span><span class="m-close" onclick="closeMask('mSpec')">✕</span></div>
    <div class="m-body">
        <div id="spAttrs" class="pq-grid"></div>
        <div class="pq-grid">
            <div class="pq-fld"><label>規格說明（留白則由上方屬性自動組出）</label><input type="text" id="spText"></div>
            <div class="pq-fld"><label>採購料號（留白＝自動編號，可自行輸入公司慣用編號）</label>
                <input type="text" id="spCode" maxlength="40" placeholder="留白＝自動編號"></div>
            <div class="pq-fld"><label>品牌（可直接打字，或從清單選）</label>
                <input type="text" id="spBrand" list="brandOptions" maxlength="60" placeholder="例：Mitutoyo" autocomplete="off">
                <datalist id="brandOptions"></datalist></div>
            <div class="pq-fld"><label>單位</label><select id="spUnit"></select></div>
            <div class="pq-fld"><label>預設儲位</label><select id="spLoc"></select></div>
            <div class="pq-fld"><label>安全存量</label><input type="number" id="spSafe" step="0.01"></div>
        </div>

        <div class="pq-sec">
            <h5>供應商（同一個規格可以跟不同廠商買，這裡全部列出來）</h5>
            <div class="pq-wrap">
                <table class="pq-table" id="svTable">
                    <thead><tr><th style="width:52px;">主要</th><th>廠商</th><th>廠商料號</th>
                        <th>參考單價</th><th>報價日</th><th>備註</th><th class="no-print">操作</th></tr></thead>
                    <tbody id="svBody"></tbody>
                </table>
            </div>
            <div style="display:flex;gap:6px;align-items:center;margin-top:8px;flex-wrap:wrap;">
                <input type="text" id="svKw" placeholder="輸入廠商ID或名稱搜尋…" autocomplete="off"
                       style="width:240px;border:1px solid #D8BE93;border-radius:4px;padding:4px 8px;">
                <div id="svVendorList"></div>
            </div>
            <p class="hint">「主要供應商」只會有一家（勾了別家會自動改過去）。<b>品牌不等於供應商</b>——品牌是誰做的，供應商是跟誰買的，同一個品牌也可能跟好幾家買。</p>
        </div>

        <p class="hint">屬性欄位是依「類別」設定的（設定 → 規格屬性設定），這樣同類別的規格命名才會一致、之後也能依屬性篩選。</p>
    </div>
    <div class="m-foot">
        <button class="pq-btn" onclick="closeMask('mSpec')">取消</button>
        <button class="pq-btn warm" id="btnSaveSpec"><i class="fa fa-save"></i> 儲存規格</button>
    </div>
</div></div>

<!-- ══ 品牌清單（由採購維護；其他模組只能選不能建） ══ -->
<div class="pq-mask" id="mBrandMgr"><div class="pq-modal">
    <div class="m-head"><span>品牌清單</span><span class="m-close" onclick="closeMask('mBrandMgr')">✕</span></div>
    <div class="m-body">
        <p class="hint" style="margin-top:0;"><b>品牌 ≠ 購買廠商</b>：品牌是「誰做的」（Mitutoyo、三豐…），
            廠商是「跟誰買的」（在規格的供應商那裡設定）。這份清單由採購維護，其他模組（例如量測儀器校驗的量具料號對應）只能選、不能新增。</p>
        <div style="display:flex;gap:6px;margin-bottom:8px;">
            <input type="text" id="bdName" placeholder="新品牌名稱（例：Mitutoyo）" maxlength="60"
                   style="flex:1;border:1px solid #D8BE93;border-radius:4px;padding:4px 8px;">
            <input type="text" id="bdNote" placeholder="備註（選填）" maxlength="200"
                   style="flex:1;border:1px solid #D8BE93;border-radius:4px;padding:4px 8px;">
            <button class="pq-btn warm" id="bdAdd"><i class="fa fa-plus"></i> 新增</button>
        </div>
        <div class="pq-wrap"><table class="pq-table"><thead><tr><th>品牌</th><th>備註</th><th>使用中規格</th><th>狀態</th><th>操作</th></tr></thead>
            <tbody id="bdBody"></tbody></table></div>
    </div>
    <div class="m-foot"><button class="pq-btn" onclick="closeMask('mBrandMgr')">關閉</button></div>
</div></div>

<!-- ══ 標籤管理 ══ -->
<div class="pq-mask" id="mTagMgr"><div class="pq-modal">
    <div class="m-head"><span>標籤管理</span><span class="m-close" onclick="closeMask('mTagMgr')">✕</span></div>
    <div class="m-body">
        <div style="display:flex;gap:6px;margin-bottom:8px;">
            <input type="text" id="tgName" placeholder="新標籤名稱（例：常備品、危險品）" style="flex:1;border:1px solid #D8BE93;border-radius:4px;padding:4px 8px;">
            <button class="pq-btn warm" id="tgAdd"><i class="fa fa-plus"></i> 新增</button>
        </div>
        <div class="pq-wrap"><table class="pq-table"><thead><tr><th>標籤</th><th>色碼</th><th>操作</th></tr></thead>
            <tbody id="tgBody"></tbody></table></div>
    </div>
    <div class="m-foot"><button class="pq-btn" onclick="closeMask('mTagMgr')">關閉</button></div>
</div></div>

<!-- ══ 規格屬性設定 ══ -->
<div class="pq-mask" id="mAttrMgr"><div class="pq-modal">
    <div class="m-head"><span>規格屬性設定（依類別）</span><span class="m-close" onclick="closeMask('mAttrMgr')">✕</span></div>
    <div class="m-body">
        <div class="pq-grid">
            <div class="pq-fld"><label>類別</label><select id="amCat"></select></div>
        </div>
        <div class="pq-wrap"><table class="pq-table"><thead><tr><th>屬性名稱</th><th>型別</th><th>選項</th><th>單位</th><th>操作</th></tr></thead>
            <tbody id="amBody"></tbody></table></div>
        <div class="pq-grid" style="margin-top:10px;">
            <div class="pq-fld"><label>新屬性名稱</label><input type="text" id="amName" placeholder="例：直徑"></div>
            <div class="pq-fld"><label>型別</label><select id="amType">
                <option value="text">文字</option><option value="number">數值</option><option value="select">下拉選項</option></select></div>
            <div class="pq-fld"><label>選項（下拉用，逗號分隔）</label><input type="text" id="amOpts" placeholder="HSS,鎢鋼"></div>
            <div class="pq-fld"><label>單位提示</label><input type="text" id="amUnit" placeholder="mm"></div>
        </div>
        <button class="pq-btn warm" id="amAdd"><i class="fa fa-plus"></i> 新增屬性</button>
    </div>
    <div class="m-foot"><button class="pq-btn" onclick="closeMask('mAttrMgr')">關閉</button></div>
</div></div>

<!-- ══ 用途設定 ══ -->
<div class="pq-mask" id="mPurposeMgr"><div class="pq-modal" style="max-width:980px;">
    <div class="m-head"><span>用途設定（申請採購「這筆採購是為了什麼」的選項）</span><span class="m-close" onclick="closePurposeMgr()">✕</span></div>
    <div class="m-body">
        <p class="hint" style="margin-top:0;">
            <b>綁定資料</b>＝選了這個用途後，申請人還要指定哪一種資料（客戶訂單、製令 BOM、料號、公司車輛、設備），成本才歸得了戶；「不綁定」＝選了就好。<br>
            <b>說明欄</b>＝不綁資料的用途可讓申請人再寫一段說明（選填或必填）。<br>
            <b>已被單據或採購品使用的用途不可刪除</b>（只能停用，舊單照常顯示），也不能改「綁定資料」——舊單綁的是原本種類的 ID。
            停用的用途不再出現在申請畫面。改完請按該列的「儲存」，關閉視窗後頁面會重新整理。</p>
        <div class="pq-wrap"><table class="pq-table"><thead><tr><th style="width:62px;">順序</th><th>名稱</th><th>綁定資料</th><th>說明欄</th><th>狀態</th><th>使用中</th><th>操作</th></tr></thead>
            <tbody id="pmBody"></tbody></table></div>
        <div class="pq-grid" style="margin-top:10px;">
            <div class="pq-fld"><label>新用途名稱</label><input type="text" id="pmName" maxlength="20" placeholder="例：樣品製作"></div>
            <div class="pq-fld"><label>綁定資料</label><select id="pmBind"></select></div>
            <div class="pq-fld"><label>說明欄</label><select id="pmNote"><option value="0">不顯示</option><option value="1">選填</option><option value="2">必填</option></select></div>
        </div>
        <button class="pq-btn warm" id="pmAdd"><i class="fa fa-plus"></i> 新增用途</button>
    </div>
    <div class="m-foot"><button class="pq-btn" onclick="closePurposeMgr()">關閉</button></div>
</div></div>

<!-- ══ 刪除原因 ══ -->
<div class="pq-mask" id="mDel"><div class="pq-modal" style="max-width:520px;">
    <div class="m-head"><span>刪除採購單</span><span class="m-close" onclick="closeMask('mDel')">✕</span></div>
    <div class="m-body">
        <p id="delWho" class="hint"></p>
        <div class="pq-fld"><label>刪除原因（必填）</label><textarea id="delReason"></textarea></div>
    </div>
    <div class="m-foot">
        <button class="pq-btn" onclick="closeMask('mDel')">取消</button>
        <button class="pq-btn danger" id="btnDoDel"><i class="fa fa-trash"></i> 確認刪除</button>
    </div>
</div></div>

<!-- ══ 角色說明 ══ -->
<div class="pq-mask" id="mRole"><div class="pq-modal">
    <div class="m-head"><span>角色權限說明</span><span class="m-close" onclick="closeMask('mRole')">✕</span></div>
    <div class="m-body">
        <p class="hint" style="margin-bottom:8px;">角色名稱與內容都是管理員自己設定的，以下是<b>目前實際的設定</b>。
            管理員可在「設定」分頁的「角色權限設定」改角色名稱與內容；
            <b>人員對應角色</b>則統一在<a href="../user/user_permissions.php#purc-role-section" target="_blank">人員權限設定頁</a>指派。</p>
        <div class="pq-wrap">
            <table class="pq-table"><thead><tr><th style="width:24%;">角色</th><th>看得到什麼</th><th>能做什麼</th></tr></thead>
                <tbody id="roleHelpBody"><tr><td colspan="3" class="pq-empty">載入中…</td></tr></tbody>
            </table>
        </div>
        <p class="hint" style="margin-top:8px;">
            權限<b>由上而下包含</b>：勾了「詢價下單」就自動含到貨入庫、申請、檢閱。<br>
            <b>沒有任何角色</b>的人進不了本頁；<b>管理者</b>固定擁有全部權限。<br>
            「看得到金額／廠商」沒勾的人，<b>自己提的單</b>與<b>輪到自己簽核的單</b>仍然看得到（不然沒辦法簽）。<br>
            簽核第一層＝申請人的部門主管，由系統依代理人設定自動解析（主管當日有行程時交代理人；代理人就是申請人時自動升一級迴避）。
        </p>
    </div>
    <div class="m-foot"><button class="pq-btn" onclick="closeMask('mRole')">關閉</button></div>
</div></div>

<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/fastclick.js"></script>
<script src="../../resource/js/nprogress.js"></script>
<script src="../../resource/js/custom.min.js"></script>
<script>
/* 左側欄：上方 CSS 先把 #sidebar-menu 設 visibility:hidden 以避免子選單全展開的閃爍，
   custom.min.js 收合完成後必須在這裡手動還原 visible——這兩段是成套的，
   只抄 hidden 沒抄還原，整個左側欄會消失（2026-07-29 本頁踩過）。 */
$(document).ready(function () {
    var $am = $('#sidebar-menu .nav.side-menu > li.active');
    if ($am.length) { $am.removeClass('active').find('ul.child_menu').hide(); $am.find('li.current-page').removeClass('current-page'); }
    $('#sidebar-menu').css('visibility', 'visible');
});
</script>
<?php
// 介面語系：越南籍員工（eg_ui_lang()＝vi）→ 越南文為主、中文小字；其他人完全不載入、零影響。
// ?lang=vi|zh 僅供預覽，不寫入任何資料。列印出來的採購申請單屬正式表單，維持中文。
$__uiLang = 'zh';
try {
    require_once __DIR__ . '/../../src/common/nationality_lib.php';
    $__uiLang = eg_ui_lang($db, $_SESSION['id'] ?? 0);
    if (isset($_GET['lang']) && in_array($_GET['lang'], ['vi', 'zh'], true)) $__uiLang = $_GET['lang'];
} catch (Throwable $e) { $__uiLang = 'zh'; }
if ($__uiLang === 'vi'): ?>
<script>window.EG_UI_LANG = "vi";</script>
<script src="../../resource/js/eg_i18n.js?v=<?= @filemtime(__DIR__ . '/../../resource/js/eg_i18n.js') ?: time() ?>"></script>
<script src="../../resource/js/eg_i18n_purchase.js?v=<?= @filemtime(__DIR__ . '/../../resource/js/eg_i18n_purchase.js') ?: time() ?>"></script>
<?php endif; ?>
<script src="../../resource/js/eg_print_log.js?v=<?= @filemtime(__DIR__ . '/../../resource/js/eg_print_log.js') ?: time() ?>"></script>
<script src="../../resource/js/eg_asdoc_picker.js?v=<?= @filemtime(__DIR__ . '/../../resource/js/eg_asdoc_picker.js') ?: time() ?>"></script>
<script src="../../resource/js/purchase_request.js?v=<?= @filemtime(__DIR__ . '/../../resource/js/purchase_request.js') ?: time() ?>"></script>
</body>
</html>
