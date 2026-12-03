<?php
/**
 * 批次發單（外發加工單）— 2026-11-12 建立
 * 一次挑多張 BOM 的多個製程 → 依廠商合併成一廠一張 → 發單並列印（點陣式中一刀）。
 * 資料走 src/store/OdDispatch_API.php；共用邏輯 src/common/od_dispatch_lib.php
 */
session_start();
if (!isset($_SESSION['userName'])) {
    $_SESSION['lastpage'] = "../../views/pm/od_dispatch.php";
    header("Location:../../index.php");
    exit;
}
include_once '../../src/common/_config.php';
include_once '../../src/common/DBConnection.php';
include_once '../../src/common/od_dispatch_lib.php';

$db = (new DBConnection())->getPDO();
od_ensure_schema($db);
$odUser = od_current_user($db);
$perms  = od_perms($db, $odUser);
$roleLabel = $perms['isAdmin'] ? '管理者' : ($perms['canAdmin'] ? '批次發單管理員' : ($perms['canIssue'] ? '發單人員' : ($perms['canView'] ? '檢閱' : '無角色')));
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>批次發單</title>
    <link href="../../resource/css/bootstrap.css" rel="stylesheet">
    <link href="../../resource/css/font-awesome.css" rel="stylesheet">
    <link href="../../resource/css/nprogress.css" rel="stylesheet">
    <link href="../../resource/css/custom.css" rel="stylesheet">
    <style>
        #sidebar-menu { visibility: hidden; }
        .right_col .page-title { margin:8px 0 4px; overflow:hidden; clear:both; }
        .page-help-btn { height:30px; font-size:13px; padding:0 12px; border:1px solid #d98a33; border-radius:15px; background:#F0A24B; color:#fff; cursor:pointer; }
        .page-help-btn:hover { background:#d98a33; }
        @media print { .page-help-btn { display:none !important; } }
        .help-doc { font-size:13px; color:#5b3a1e; line-height:1.75; }
        .help-doc h4 { color:#8A5A2B; border-bottom:2px solid #F7E0BD; padding-bottom:3px; margin:14px 0 6px; font-size:15px; }
        .help-doc h4:first-child { margin-top:0; }
        .help-doc ul { padding-left:20px; margin:4px 0; }

        .od-tabs { display:flex; flex-wrap:wrap; gap:4px; border-bottom:2px solid #E0BE86; margin:6px 0 10px; clear:both; }
        .od-tab { padding:7px 16px; font-size:14px; color:#8a6d45; background:#FBF5EA; border:1px solid #E8D5B5; border-bottom:none; border-radius:6px 6px 0 0; cursor:pointer; margin-bottom:-2px; }
        .od-tab:hover { background:#F7E0BD; }
        .od-tab.on { background:#F0A24B; color:#fff; border-color:#d98a33; font-weight:bold; }
        .od-pane { display:none; } .od-pane.on { display:block; }
        .od-card { background:#fff; border:1px solid #EADFC8; border-radius:6px; padding:10px 12px; margin-bottom:10px; min-width:0; }
        .od-card h4 { margin:0 0 8px; font-size:15px; color:#8A5A2B; }
        .hint { font-size:12px; color:#8a6d45; line-height:1.6; }
        .od-filters { display:flex; flex-wrap:wrap; gap:8px; align-items:flex-end; margin-bottom:8px; }
        .od-filters label { font-size:12px; color:#8a6d45; display:flex; flex-direction:column; gap:2px; margin:0; font-weight:normal; }
        .od-filters input, .od-filters select, .od-inp { border:1px solid #D8BE93; border-radius:4px; padding:4px 7px; font-size:13px; background:#FFFDF8; color:#5b3a1e; max-width:100%; }
        .btn-o { height:30px; padding:0 14px; border-radius:4px; font-size:13px; cursor:pointer; border:1px solid #D8BE93; background:#fff; color:#5b3a1e; }
        .btn-o:hover { background:#F7E0BD; }
        .btn-o.pri { background:#F0A24B; border-color:#d98a33; color:#fff; font-weight:bold; }
        .btn-o.pri:hover { background:#d98a33; }
        .btn-o.sm { height:24px; padding:0 8px; font-size:12px; }
        .btn-o:disabled { opacity:.5; cursor:not-allowed; }

        .lg { display:flex; flex-wrap:wrap; gap:6px; align-items:center; font-size:12px; margin-bottom:6px; }
        .pc { display:inline-flex; flex-direction:column; border:2px solid #CDB89B; border-radius:5px; padding:1px 8px; min-width:84px; font-size:12px; cursor:pointer; user-select:none; background:#fff; color:#3E2B1A; line-height:1.2; }
        .lg .pc { min-width:0; cursor:default; display:inline-block; }
        .pc i { font-style:normal; font-weight:700; }
        .pc small { font-size:10.5px; opacity:.9; display:block; line-height:1.2; }
        .pc.s-partial { background:#FBEBC0; color:#4a2c0a; }
        .pc.s-done { background:#E3F0D3; color:#2f6b1f; border-color:#A9C47C; }
        .pc.s-skip { background:#F1ECE4; color:#8A7F72; border-style:dashed; cursor:default; }
        .pc.sug { border-color:transparent; background-image:linear-gradient(90deg,#2F6FB5 50%,transparent 50%),linear-gradient(180deg,#2F6FB5 50%,transparent 50%),linear-gradient(270deg,#2F6FB5 50%,transparent 50%),linear-gradient(0deg,#2F6FB5 50%,transparent 50%); background-size:12px 2px,2px 12px,12px 2px,2px 12px; background-position:0 0,100% 0,100% 100%,0 100%; background-repeat:repeat-x,repeat-y,repeat-x,repeat-y; animation:odcw .7s linear infinite; }
        @keyframes odcw { to { background-position:12px 0,100% 12px,calc(100% - 12px) 100%,0 calc(100% - 12px); } }
        @media (prefers-reduced-motion:reduce) { .pc.sug { animation:none; } }
        .pc.sel { padding-top:0; padding-bottom:0; background-color:#DCE9F5; background-image:none; color:#1f3a56; border:3px solid #2F6FB5; padding:0 7px; animation:none; }
        .pc.sel::after { content:"✓ 已選取"; font-size:10px; font-weight:700; }
        .pc small.qcl { font-weight:700; color:#2f6b1f; }
        .pc small.qcl.qp { color:#111; }
        .bomcard { border:1px solid #EADFC8; border-radius:6px; padding:4px 8px; margin-bottom:5px; background:#fff; }
        .bh { display:flex; flex-wrap:wrap; gap:2px 10px; align-items:center; margin-bottom:3px; font-size:13px; line-height:1.25; }
        .bh .btn-o.sm { height:22px; }
        .chain { display:flex; flex-wrap:wrap; gap:4px; }
        .qtybox { margin-top:5px; padding:4px 10px; background:#FDF3E3; border:1px solid #E4D3BC; border-radius:5px; font-size:13px; }
        .qtybox input { width:90px; text-align:right; border:1px solid #D8BE93; border-radius:4px; padding:3px 6px; }
        .qtybox input.bad, .od-tbl input.bad { border:2px solid #DD5138; background:#FDE8E2; }
        .warn { color:#B8431F; font-size:12px; }
        .rwrow { margin:4px 0 2px; padding:4px 8px; background:#FBE9E3; border-left:3px solid #DD5138; font-size:12px; color:#5b3a12; }
        .pill { display:inline-block; padding:0 7px; border-radius:9px; font-size:11px; line-height:18px; background:#F7E0BD; color:#5b3a12; }
        .pill.u { background:#F0A24B; } .pill.e { background:#DD5138; color:#fff; }

        .od-tbl { width:100%; border-collapse:collapse; font-size:12.5px; }
        .od-tbl th, .od-tbl td { border-bottom:1px solid #EADFC8; padding:5px 7px; text-align:left; vertical-align:middle; white-space:nowrap; }
        .od-tbl th { background:#F7E0BD; color:#5b3a1e; }
        .od-tbl .num { text-align:right; font-variant-numeric:tabular-nums; }
        .od-tbl input[type=number] { width:76px; text-align:right; border:1px solid #D8BE93; border-radius:4px; padding:2px 5px; }
        .od-tbl input[type=date], .od-tbl input.rm { border:1px solid #D8BE93; border-radius:4px; padding:2px 5px; }
        .od-tbl input.rm { width:160px; }
        .od-tbl tr.grp td { background:#FDF3E3; font-weight:bold; color:#B8431F; }
        .od-tbl tr.mkgrp td { background:#F0A24B; color:#3b2a10; font-size:15px; padding:7px 8px; border-top:3px solid #fff; }
        .od-tbl tr.mkgrp td .mkname { font-size:17px; color:#3b2a10; }
        .od-tbl tr.mkgrp.none td { background:#F7E0BD; color:#B8431F; }
        .od-tbl tr.sub td { background:#FDF3E3; color:#6b4a1f; font-size:12px; padding:3px 8px; }
        .od-tbl tr[draggable=true] { cursor:grab; }
        .tw { overflow-x:auto; }
        .tray { display:flex; gap:8px; flex-wrap:wrap; align-items:center; padding:8px; border:1px dashed #d98a33; border-radius:6px; background:#FDF3E3; margin-bottom:8px; }
        .vchip { border:1px solid #d98a33; background:#fff; border-radius:14px; padding:3px 12px; font-size:13px; cursor:pointer; font-weight:700; color:#5b3a1e; }
        .vchip.drop { background:#F0A24B; color:#fff; }
        .vchip.armed { background:#2F6FB5; color:#fff; border-color:#2F6FB5; }
        .od-tbl tr.armed-row { cursor:copy; }
        .vchip small { font-weight:normal; color:#8a6d45; margin-left:4px; }
        .vtag { padding:0 8px; border-radius:9px; background:#fff; border:1px solid #d98a33; font-size:12px; }
        .vtag.x { border-color:#DD5138; color:#DD5138; }
        .vtag.none { border-color:#DD5138; color:#DD5138; border-style:dashed; }
        .od-bar { position:sticky; bottom:0; background:#fff; border:1px solid #d98a33; border-radius:6px; padding:8px 12px; display:flex; gap:10px; align-items:center; flex-wrap:wrap; justify-content:space-between; z-index:5; }
        .slipbox { border:1px solid #d98a33; border-radius:6px; padding:8px; background:#FDF3E3; margin-bottom:10px; }
        .slipbox .hd { display:flex; justify-content:space-between; gap:8px; flex-wrap:wrap; margin-bottom:6px; font-weight:bold; color:#5b3a1e; }
        .slip-prev { background:#fff; color:#222; border:1px solid #999; padding:8px 12px; font-family:"MingLiU","Noto Sans TC",monospace; font-size:12px; overflow-x:auto; }
        .slip-prev .pg { box-sizing:border-box; position:relative; background:#fff; color:#000; font-family:"MingLiU","Noto Sans TC",monospace; font-size:12px; border:1px solid #bbb; margin:0 0 8px; overflow:hidden; zoom:.8; }
        .slip-prev .t1 { text-align:center; font-size:16px; font-weight:bold; } .slip-prev .t2 { text-align:center; font-size:14px; margin-bottom:4px; text-decoration:underline; text-underline-offset:3px; }
        .slip-prev .cp { font-size:11px; border:1px solid #000; padding:0 4px; }
        .slip-prev table { border-collapse:collapse; width:100%; } .slip-prev table.shd td { vertical-align:top; border:0; padding:0 2px; }
        .slip-prev .vname { font-size:15px; font-weight:bold; } .slip-prev td.mt { text-align:right; width:45%; }
        .slip-prev table.ln { margin-top:4px; } .slip-prev table.ln th, .slip-prev table.ln td { border:0; border-top:1px solid #000; border-bottom:1px solid #000; padding:1px 4px; font-size:12px; background:#fff; color:#000; }
        .slip-prev .ct{display:flex;justify-content:center;gap:18px;margin-bottom:2px} .slip-prev .inf{margin:3px 0} .slip-prev .inf .r1{display:flex;justify-content:space-between;gap:10px} .slip-prev .inf .r2{display:flex;gap:10px;align-items:flex-start} .slip-prev .inf .tl{flex:0 0 45%} .slip-prev .inf .ad{flex:1 1 auto;word-break:break-all} .slip-prev .fbar{display:flex;margin-top:4px}.slip-prev .fbar .fl{flex:0 0 75%;box-sizing:border-box;padding:2px 4px;white-space:pre-line}.slip-prev .fbar .fr{flex:1 1 auto;padding:2px 4px;display:flex;flex-direction:column;justify-content:space-between;min-height:1.8em} .slip-prev .ft2 { font-size:11px; margin-top:4px; white-space:pre-line; }
        .slip-prev .bt { position:absolute; left:9mm; right:9mm; bottom:4mm; display:flex; justify-content:space-between; font-size:10px; }
        .od-mask { display:none; position:fixed; inset:0; background:rgba(0,0,0,.45); z-index:10500; align-items:center; justify-content:center; }
        .od-mask.on { display:flex; }
        .od-modal { background:#fff; border-radius:6px; box-shadow:0 6px 32px rgba(0,0,0,.25); width:760px; max-width:96vw; max-height:90vh; display:flex; flex-direction:column; }
        .od-mhd { padding:10px 16px; border-bottom:1px solid #E8D5B5; display:flex; justify-content:space-between; font-weight:bold; color:#5b3a1e; }
        .od-mhd .x { cursor:pointer; font-size:20px; color:#aaa; line-height:1; }
        .od-mbd { padding:12px 16px; overflow:auto; }
        .od-mft { padding:8px 16px; border-top:1px solid #E8D5B5; text-align:right; }
        .fld { display:flex; gap:8px; align-items:center; margin:6px 0; font-size:13px; flex-wrap:wrap; }
        .fld b { min-width:96px; font-weight:600; color:#5b3a1e; }
        .chip { border:1px solid #D8BE93; border-radius:14px; padding:2px 10px; font-size:12px; background:#fff; cursor:pointer; display:inline-block; margin:2px; }
        .chip.on { background:#F0A24B; color:#fff; border-color:#d98a33; }
        .err { color:#DD5138; font-size:12px; }
    </style>
</head>
<body class="nav-sm">
<div class="container body">
<div class="main_container">
    <?php include '../partPage/sideAndTopBarMenu.html' ?>
    <div class="right_col" role="main">
        <div class="page-title" style="display:flex;align-items:center;flex-wrap:wrap;">
            <h2 style="margin:6px 0;">批次發單
                <small style="color:#8a6d45;">一次挑多個製程，依廠商合併成一廠一張外發單並列印</small></h2>
            <button id="btnPageHelp" class="page-help-btn" style="margin-left:auto;"><i class="fa fa-question-circle"></i> 使用說明</button>
        </div>
        <div class="clearfix"></div>
<?php if (!$perms['canView']): ?>
        <div class="od-card" style="margin-top:12px;">
            <h4 style="color:#DD5138;"><i class="fa fa-lock"></i> 沒有批次發單權限</h4>
            請洽管理員在「使用者權限設定」指派「批次發單」角色（檢閱／發單人員／管理員）。
        </div>
<?php else: ?>
        <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:6px 0;">
            <span class="hint">目前角色：<b><?= htmlspecialchars($roleLabel) ?></b></span>
            <span id="asdocHint" class="hint"></span>
            <?php if ($perms['canAdmin']): ?><button id="btnAsdoc" class="btn-o sm">綁定 AS 文件</button><?php endif; ?>
            <?php if ($perms['canAdmin']): ?><a class="btn-o sm" href="../user/user_permissions.php#od-role-section" target="_blank" title="開新分頁：指派檢閱／發單人員／管理員角色"><i class="fa fa-users"></i> 角色設定</a><?php endif; ?>
        </div>
        <div class="od-tabs" id="tabs">
            <?php if ($perms['canIssue']): ?>
            <span class="od-tab on" data-t="p1">① 挑製程加入</span>
            <span class="od-tab" data-t="p2">② 發單清單・指派廠商</span>
            <span class="od-tab" data-t="p3">③ 依廠商分張・列印</span>
            <span class="od-tab" data-t="p6">⑥ 加工價格表</span>
            <?php endif; ?>
            <?php if ($perms['canAdmin']): ?><span class="od-tab" data-t="p4">④ 列印格式設定</span><?php endif; ?>
            <span class="od-tab<?= $perms['canIssue'] ? '' : ' on' ?>" data-t="p5">⑤ 發單與列印紀錄</span>
        </div>

        <!-- ① 挑製程 -->
        <div class="od-pane<?= $perms['canIssue'] ? ' on' : '' ?>" id="p1">
          <div class="od-card">
            <h4>加入發單：每張 BOM 的製程一覽，直接點製程挑選</h4>
            <div class="od-filters">
                <label>料號<input id="fPart" size="12" placeholder="打字篩選"></label>
                <label>BOM<input id="fBom" size="12" placeholder="B-1151…"></label>
                <label>客戶<input id="fClient" size="10"></label>
                <label>製程大類<select id="fType" data-eg-filter="輸入製程大類篩選…"><option value="">全部</option></select></label>
                <label>上一關回廠／QC進度<select id="fQc">
                    <option value="issuable">可以發單的（預設）</option>
                    <option value="any_returned">已有回廠的（QC全部或部分完成皆可）</option>
                    <option value="all">全部</option><option value="qc_full">本批QC全數檢驗完成</option>
                    <option value="qc_partial">本批QC部分檢驗完成</option><option value="no_qc">回廠後尚未檢驗</option>
                    <option value="none">尚未發單的製程</option></select></label>
                <label>急件<select id="fUrg"><option value="">全部</option><option value="U">U 急件</option><option value="E">E 特急</option></select></label>
                <button class="btn-o pri" id="btnSearch"><i class="fa fa-search"></i> 查詢</button>
            </div>
            <div class="lg"><b>顏色：</b>
                <span class="pc">尚未發單</span><span class="pc s-partial">已發出一部分或尚未回齊</span>
                <span class="pc s-done"><i>全數回廠</i><small>✓ 發500</small></span><span class="pc s-skip">跳過</span>
                <span class="pc sug">本次建議</span><span class="pc sel">已選取</span>
            </div>
            <div class="hint" style="margin:4px 0 8px;">點製程方塊＝選取（再點取消，可多選，也可跨 BOM）。藍色虛線是依上一關進度建議現在該發的製程。可發量＝上一關<b>已驗合格數</b>－本製程已發量；第一關客供料（製程 138）實收數量可多於或少於 BOM，只提醒不擋。</div>
            <div id="sugBar" class="od-filters" style="display:none;margin:0 0 8px;"></div>
            <div id="chainBox"><div class="hint">按「查詢」載入。</div></div>
            <div id="moreBox" style="margin-top:6px;"></div>
          </div>
          <div class="od-bar"><span id="selinfo">已選 <b>0</b> 個製程（<b>0</b> 張 BOM）</span><button class="btn-o pri" id="btnToList">加入發單清單 ▶</button></div>
        </div>

        <!-- ② 發單清單 -->
        <div class="od-pane" id="p2">
          <div class="od-card">
            <h4>發單清單：把製程指派給廠商</h4>
            <div class="fld"><b>發單日</b><input type="date" id="issueDate" class="od-inp"> <span class="hint">交期預設＝發單日＋5 個工作日（依公司行事曆，可逐列修改）</span></div>
            <div class="tray" id="tray"><span class="hint">加入製程後這裡會出現常用廠商</span></div>
            <div class="hint" style="margin-bottom:6px;">把列拖到廠商上；或先勾列再點廠商；<b>也可以先點廠商，再逐列點下去指派</b>。<span id="armHint" class="warn"></span><br>選到不是這個製程大類歷史上用過的廠商，會標紅色「非此製程廠商」提醒，但允許發單。</div>
            <div class="tw"><table class="od-tbl" id="listTbl"></table></div>
          </div>
          <div class="od-bar"><span id="listInfo"></span>
            <span><button class="btn-o" data-go="p1">◀ 回上一步</button> <button class="btn-o pri" id="btnToSlips">下一步：依廠商分張預覽 ▶</button></span></div>
        </div>

        <!-- ③ 分張 -->
        <div class="od-pane" id="p3">
          <div class="od-card">
            <div class="fld"><b>列印格式</b><select id="fmtSel" class="od-inp"></select>
              <label style="font-weight:normal;"><input type="checkbox" id="twoPart"> 印成兩聯（中一刀為兩聯紙；預設否）</label></div>
            <div class="hint">每間廠商一張單、不同廠商換紙；同廠商所有列印在同一張（列數太多才自動續頁，每頁都印表頭）。可逐張檢視後個別列印，或全部列印。</div>
          </div>
          <div id="slipPrev"></div>
          <div class="od-bar"><span class="hint">按「確認發單」才會真的寫入製程發包資料並配單號；預覽不會異動任何資料。</span>
            <span><button class="btn-o" data-go="p2">◀ 回上一步</button>
              <button class="btn-o" id="btnIssueOnly">只發單不列印</button>
              <button class="btn-o pri" id="btnIssuePrint">確認發單・全部列印</button></span></div>
          <div id="issuedBox"></div>
        </div>

        <!-- ⑥ 加工價格表 -->
        <div class="od-pane" id="p6">
          <div class="od-card">
            <h4>外包加工價格表</h4>
            <div class="hint" style="margin-bottom:6px;">
              <b>製令價格</b>：選定某張 BOM → 點該 BOM 的製程 → 模糊篩選廠商 → 輸入價格與備註。綁定料號 ID、製程 ID、廠商 ID，並記錄 BOM（每批加工數量與日期不同，報價也不同）。發單時<b>同一張 BOM＋同製程＋同廠商</b>會自動帶入單價。<br>
              <b>報價詢價</b>：報價階段廠商回覆的詢價，只綁料號、數量、廠商、價格與備註，發單時只列為參考，不會自動帶入。
            </div>
            <div class="od-filters">
              <label>料號／客戶／廠商／BOM／備註<input id="pKw" size="20"></label>
              <label>類型<select id="pKind"><option value="">全部</option><option value="bom">製令價格</option><option value="quote">報價詢價</option><option value="history">加工紀錄（移轉憑單）</option></select></label>
              <button class="btn-o pri" id="pSearch">查詢</button>
              <button class="btn-o" id="pNewBom">＋ 新增製令價格</button><button class="btn-o" id="pNewQuote">＋ 新增報價詢價</button>
            </div>
            <div class="tw"><table class="od-tbl" id="priceTbl"></table></div>
          </div>
        </div>

        <!-- ④ 格式 -->
        <div class="od-pane" id="p4">
          <div style="display:flex;gap:10px;flex-wrap:wrap;">
            <div class="od-card" style="flex:1 1 240px;"><h4>格式清單</h4><div id="fmtList"></div>
              <div style="margin-top:8px;"><button class="btn-o sm" id="fmtNew">＋ 新增</button></div></div>
            <div class="od-card" style="flex:2 1 420px;"><h4 id="fmtTitle">編輯格式</h4><div id="fmtForm"><span class="hint">請從左側選一個格式。</span></div></div>
          </div>
        </div>

        <!-- ⑤ 紀錄 -->
        <div class="od-pane<?= $perms['canIssue'] ? '' : ' on' ?>" id="p5">
          <div class="od-card">
            <div class="od-filters">
              <label>發單日（起）<input type="date" id="rFrom"></label><label>（迄）<input type="date" id="rTo"></label>
              <label>單號／廠商／BOM／料號<input id="rKw" size="18"></label>
              <button class="btn-o pri" id="btnRecs">查詢</button>
            </div>
            <div class="tw"><table class="od-tbl" id="recTbl"></table></div>
            <div class="hint" style="margin-top:6px;">每次列印都會記到「列印與簽核紀錄」（列印人、時間、登入電腦）。重印會累加次數。</div>
          </div>
        </div>
<?php endif; ?>
    </div>
</div>
</div>

<!-- 使用說明 -->
<div class="od-mask" id="helpMask"><div class="od-modal"><div class="od-mhd"><span><i class="fa fa-question-circle"></i> 批次發單　使用說明</span><span class="x" data-close>&times;</span></div>
<div class="od-mbd help-doc">
<h4>這個頁面做什麼</h4>
<p>一次挑多張 BOM 的多個製程發給外包廠商。<b>同一廠商自動合併成一張單</b>，不同廠商各一張，列印時換紙。發單的結果與 BOM 總覽的「發單」相同（寫入發包日、廠商、狀態轉加工中、開一批流水帳），BOM 總覽原有的單筆發單不受影響。</p>
<h4>操作步驟</h4>
<ul><li><b>① 挑製程</b>：篩選後點每張 BOM 的製程方塊（可多選、可跨 BOM）。同一張 BOM 選的多個製程共用同一個發單量，預設＝上一關已驗合格數－已發量，可修改；超過會即時變紅。</li>
<li><b>② 指派廠商</b>：把列拖到廠商盤，或勾列後點廠商。可用「其他廠商」搜尋全部廠商。</li>
<li><b>③ 分張列印</b>：檢視每間廠商的單，確認後發單並列印。可選「印成兩聯」。</li>
<li><b>④ 列印格式</b>（管理員）：自訂欄位順序、每頁列數、表尾文字、紙張；可存多種並設預設。表頭固定為本公司全名，表單名稱綁定 AS 文件。</li></ul>
<h4>注意</h4>
<ul><li>已全數發單回廠的製程預設發單量 0；只有後段報廢補料或訂單追加（須先改 BOM 數量）才需重發。</li>
<li>發單量少於 BOM 總量時，該站回廠結清後請到 BOM 總覽按「發單完成（其餘不再發）」，與原本分批發單相同。</li>
<li>備註欄預設帶入 BOM 製程列的備註（ps），可逐列修改，會印在單上。</li></ul>
<h4>權限（三種角色的差別）</h4><ul><li><b>批次發單檢閱</b>：只能看「⑤ 發單與列印紀錄」，不能發單。</li><li><b>發單人員</b>：檢閱＋① 挑製程、② 指派廠商、③ 分張列印與重印、⑥ 加工價格表（新增／作廢價格）。</li><li><b>管理員</b>：發單人員＋④ 列印格式設定（欄位順序、每頁列數、表尾、紙張）與「綁定 AS 文件」，並可點頁首「角色設定」替其他人指派角色。</li></ul><p>沒有指派角色就看不到本頁；全站管理者固定全權。</p>
</div></div></div>

<!-- 價格編輯 -->
<div class="od-mask" id="prMask"><div class="od-modal" style="width:660px;"><div class="od-mhd"><span id="prTitle">新增價格</span><span class="x" data-close>&times;</span></div>
<div class="od-mbd">
  <div id="prBomBox">
    <div class="fld"><b>BOM</b><input id="prBomQ" class="od-inp" size="26" placeholder="輸入 BOM 編號或料號後點選"><span id="prBomSel" class="hint"></span></div>
    <div id="prBomList" style="margin-left:104px;"></div>
    <div class="fld"><b>製程</b><span id="prProcBox" class="hint">請先選擇 BOM，再點要報價的製程</span></div>
  </div>
  <div id="prQuoteBox">
    <div class="fld"><b>料號</b><input id="prPartQ" class="od-inp" size="26" placeholder="輸入料號或圖號後點選"><span id="prPartSel" class="hint"></span></div>
    <div id="prPartList" style="margin-left:104px;"></div>
    <div class="fld"><b>詢價數量</b><input id="prQty" type="number" min="0" step="any" class="od-inp" style="width:110px;text-align:right;"> 件</div>
  </div>
  <div class="fld"><b>廠商</b><input id="prMakerQ" class="od-inp" size="22" placeholder="輸入廠商編號或名稱，從清單點選"><span id="prMakerSel" class="hint"></span></div>
  <div id="prMakerList" style="margin-left:104px;"></div>
  <div class="fld"><b>單價</b><input id="prPrice" type="number" min="0" step="0.01" class="od-inp" style="width:110px;text-align:right;"> 元／件</div>
  <div class="fld"><b>備註</b><input id="prNote" class="od-inp" size="44" maxlength="200"></div>
  <div class="err" id="prErr"></div>
</div><div class="od-mft"><button class="btn-o" data-close>取消</button> <button class="btn-o pri" id="prSave">儲存</button></div></div></div>

<!-- 歷史價格 -->
<div class="od-mask" id="hsMask"><div class="od-modal" style="width:720px;"><div class="od-mhd"><span id="hsTitle">歷史加工價格</span><span class="x" data-close>&times;</span></div>
<div class="od-mbd"><div id="hsBody"></div></div></div></div>

<!-- 其他廠商搜尋 -->
<div class="od-mask" id="mkMask"><div class="od-modal" style="width:720px;"><div class="od-mhd"><span>選擇廠商（與 BOM 總覽移轉時相同，列出全部未停用廠商；右側為廠商主檔設定的加工項目）</span><span class="x" data-close>&times;</span></div>
<div class="od-mbd"><input id="mkQ" class="od-inp" style="width:100%;" placeholder="輸入廠商編號或名稱…"><div id="mkList" style="margin-top:8px;"></div></div></div></div>

<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/fastclick.js"></script>
<script src="../../resource/js/nprogress.js"></script>
<script src="../../resource/js/custom.min.js"></script>
<script src="../../resource/js/eg_date_fmt.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_date_fmt.js') ?>"></script>
<script src="../../resource/js/eg_asdoc_picker.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_asdoc_picker.js') ?>"></script>
<script src="../../resource/js/eg_input_rules.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_input_rules.js') ?>"></script>
<script>
$(document).ready(function(){ $('#sidebar-menu').css('visibility','visible'); });
<?php if ($perms['canView']): ?>
(function(){
var API='../../src/store/OdDispatch_API.php', META=null, CSRF='';
var CHAIN=[], CHAINTOTAL=0, OFFSET=0, MORE=false, ARMED=null, EXTRA=[];      // ① 查詢結果
var SELQ={};                                // bomIndex -> 使用者改過的發單量
var LINES=[];                               // ② 發單清單
var ISSUED=[];                              // ③ 已發的單
var FMT=null;                               // ④ 編輯中的格式
function esc(s){return String(s==null?'':s).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];});}
function fd(d){return d?(window.egFmtDate?egFmtDate(d):d):'';}
function num(v){var n=+v;return isFinite(n)?n:0;}
function fmtQ(v){return String(Math.round(num(v)*1000)/1000);}
function snL(n){n=+n;return (n%10===0)?String(n/10):String(n);}
function get(p,cb){$.getJSON(API,p,function(r){if(r&&r.ok)cb(r);else alert((r&&r.error)||'失敗');}).fail(xhrErr);}
function post(p,cb){p.csrf=CSRF;$.post(API,p,function(r){if(r&&r.ok)cb(r);else alert((r&&r.error)||'失敗');},'json').fail(xhrErr);}
function xhrErr(x){var m='連線失敗';try{m=JSON.parse(x.responseText).error||m;}catch(e){}alert(m);}
function openM(id){$('#'+id).addClass('on');}
$(document).on('click','[data-close]',function(){$(this).closest('.od-mask').removeClass('on');});
$('#btnPageHelp').on('click',function(){openM('helpMask');});
function go(t){$('.od-tab').removeClass('on');$('.od-tab[data-t='+t+']').addClass('on');$('.od-pane').removeClass('on');$('#'+t).addClass('on');
  if(t==='p2')renderList();if(t==='p3')renderSlipPrev();if(t==='p4')loadFmtTab();if(t==='p5')loadRecs();if(t==='p6')loadPrices();}
$('#tabs').on('click','.od-tab',function(){go($(this).data('t'));});
$(document).on('click','[data-go]',function(){go($(this).data('go'));});

/* ───── meta ───── */
get({action:'meta'},function(m){
  META=m;CSRF=m.csrf;
  $.each(m.process_types,function(i,t){$('#fType').append('<option value="'+t.id+'">'+esc(t.name)+'</option>');});
  $('#issueDate').val(m.today);
  renderAsdoc();renderFmtSel();
  var t=new Date();var r=new Date(t.getTime()-30*864e5);
  $('#rFrom').val(r.toISOString().slice(0,10));$('#rTo').val(m.today);
  if(m.perms.canIssue)search(true);else loadRecs();
});
function renderAsdoc(){var d=META.asdoc;$('#asdocHint').text(d?('表單名稱：'+d.doc_name+'　編號：'+d.doc_no):'尚未綁定 AS 文件（列印表單名稱暫用「外發加工單」，無編號）');}
$('#btnAsdoc').on('click',function(){EGAsDoc.open({docs:META.asdoc_list,current:META.asdoc?META.asdoc.id:0,title:'AS 文件編號綁定　外發加工單',
  onSave:function(id){post({action:'asdoc_save',doc_id:id||0},function(r){META.asdoc=r.asdoc;renderAsdoc();});}});});

/* ───── ① 挑製程 ───── */
var QCG='<svg width="13" height="13" viewBox="0 0 14 14" style="vertical-align:-2px"><path d="M2 7.5l3.5 3.5L12 3" fill="none" stroke="#2f6b1f" stroke-width="2.2"/></svg>';
var QCH='<svg width="15" height="15" viewBox="0 0 16 16" style="vertical-align:-3px"><path d="M8 1.5L15 14H1z" fill="#F0A24B" stroke="#111" stroke-width="1.3" stroke-linejoin="round"/><path d="M8 6v4" stroke="#111" stroke-width="1.8" stroke-linecap="round"/><circle cx="8" cy="12" r="1" fill="#111"/></svg>';
function chipHtml(c){
  var cls='pc';var sub='';
  if(c.state==='skip'){cls+=' s-skip';sub='跳過';}
  else if(c.state==='done'){cls+=' s-done';sub='✓ 發'+fmtQ(c.sent);}
  else if(c.state==='partial'){cls+=' s-partial';sub='發'+fmtQ(c.sent)+' 回'+fmtQ(c.ret)+(c.scrap>0?' 廢'+fmtQ(c.scrap):'');}
  else{sub=c.suggest?'未發・建議':'未發';}
  if(c.suggest)cls+=' sug';
  var qc='';
  var qd=c.qc.date?' '+esc(c.qc.date):'';
  if(c.qc.mode==='full')qc='<small class="qcl">'+QCG+' QC檢驗'+qd+'</small>';
  else if(c.qc.mode==='partial')qc='<small class="qcl qp">'+QCH+' QC檢驗'+qd+' '+fmtQ(c.qc.insp)+'/'+fmtQ(c.qc.ret)+'</small>';
  return '<span class="'+cls+'" data-fid="'+c.bom_ing_fid+'" data-pt="'+(+c.ptype_id||0)+'"><i>'+esc(snL(c.bom_sn))+' '+esc(c.name)+'</i><small>'+sub+'</small>'+qc+'</span>';
}
/* 建議發單的製程大類快篩：只列「本次建議」製程所屬的大類，點了只留有該類建議製程的 BOM（用顯示／隱藏，不重畫，已選取的不會掉） */
var SUGT=0;
function buildSugBar(){
  var cnt={},nm={},total=0;
  $.each(CHAIN,function(bi,b){var seen={},any=false;
    $.each(b.chain,function(i,c){if(!c.suggest||c.state==='skip')return;any=true;var t=+c.ptype_id||0;nm[t]=c.ptype||'未分類';if(!seen[t]){seen[t]=1;cnt[t]=(cnt[t]||0)+1;}});
    if(any)total++;});
  var ids=Object.keys(cnt).sort(function(a,b){return cnt[b]-cnt[a];});
  if(!ids.length){SUGT=0;$('#sugBar').hide().empty();return;}
  if(SUGT&&!cnt[SUGT])SUGT=0;
  var h='<b>建議發單的製程大類：</b><button class="btn-o sm sugF'+(SUGT?'':' pri')+'" data-t="0">全部（'+CHAIN.length+'）</button>';
  $.each(ids,function(i,t){h+=' <button class="btn-o sm sugF'+(SUGT==t?' pri':'')+'" data-t="'+t+'">'+esc(nm[t])+'（'+cnt[t]+'）</button>';});
  $('#sugBar').html(h).show();applySugFilter();
}
function applySugFilter(){
  $('#sugBar .sugF').each(function(){$(this).toggleClass('pri',+$(this).data('t')===SUGT);});
  $('#chainBox .pc').removeClass('sugdim');
  $('.bomcard').each(function(){
    var $c=$(this),ok=!SUGT||$c.find('.pc.sug[data-pt="'+SUGT+'"]').length>0;
    $c.toggle(ok);
  });
}
$(document).on('click','.sugF',function(){SUGT=+$(this).data('t')||0;applySugFilter();});
function renderChain(){
  var h='';
  $.each(CHAIN,function(bi,b){
    var urg=b.priority_type==='U'?'<span class="pill u">U</span>':(b.priority_type==='E'?'<span class="pill e">E</span>':'');
    h+='<div class="bomcard" data-bi="'+bi+'"><div class="bh"><a href="#" class="lnkBom" data-bom="'+esc(b.bom)+'" title="新視窗開啟 BOM 總覽並篩選此筆"><b>'+esc(b.bom)+'</b></a> '
      +'<a href="#" class="lnkPart" data-bom="'+esc(b.bom)+'" data-did="'+(+b.did||0)+'" title="開啟圖面（同 BOM 總覽）">'+esc(b.part_no)+'</a>　'+esc(b.client)+' '+urg
      +'<span class="hint">BOM總量 '+fmtQ(b.sqty)+(b.Delivery_date?'　交期 '+fd(b.Delivery_date):'')+'</span>'
      +'<span style="margin-left:auto;"><button class="btn-o sm" data-sug="'+bi+'">選建議製程</button></span></div><div class="chain">';
    $.each(b.chain,function(i,c){h+=chipHtml(c);});
    h+='</div>';
    /* 重工發單：異常單判定重工的件數才能發（數量鎖定＝重工數量－已發，不可多發或錯發）；一般發單的製程挑選與此無關 */
    $.each(b.chain,function(i,c){if(!c.rework)return;
      h+='<div class="rwrow"><span class="pill e">重工</span> <b>'+esc(snL(c.bom_sn)+' '+c.name)+'</b>　異常單 '+esc(c.rework.no)+'（第'+c.rework.round+'次）判定重工 '+fmtQ(c.rework.qty)
        +(c.rework.issued>0?'、已發 '+fmtQ(c.rework.issued):'')+'，<b>尚可發 '+fmtQ(c.rework.left)+' 件</b>　<button class="btn-o sm rwAdd" data-fid="'+c.bom_ing_fid+'">加入重工發單</button></div>';});
    h+='<div class="qtyslot"></div></div>';
  });
  $('#chainBox').html(h||'<div class="hint">沒有符合的 BOM。</div>');
  buildSugBar();
  $('#moreBox').html(MORE?'<button class="btn-o" id="btnMore">再載入更多（已列出 '+CHAIN.length+' 張；BOM 共 '+CHAINTOTAL+' 張，依條件往後掃描）</button>':(CHAIN.length?'<span class="hint">已列出全部符合條件的 BOM（共 '+CHAIN.length+' 張）</span>':''));
  refreshSel();
}
$(document).on('click','.lnkBom',function(e){e.preventDefault();e.stopPropagation();
  window.open('OreadyReply_ForPm_BaseOfTime.php?bom_only='+encodeURIComponent($(this).data('bom')),'_blank');});
$(document).on('click','.lnkPart',function(e){e.preventDefault();e.stopPropagation();
  var bom=String($(this).data('bom')||''),did=+$(this).data('did')||0;
  var w=screen.availWidth,h=screen.availHeight,pw=Math.min(1400,Math.round(w*0.85)),ph=Math.min(900,Math.round(h*0.88));
  var url=did?'part_viewer.php?d_id='+encodeURIComponent(did)+(bom?'&bom='+encodeURIComponent(bom):''):'bom_viewer.php?bom='+encodeURIComponent(bom);
  window.open(url,did?('part_dv_'+did):('bom_viewer_'+bom),'width='+pw+',height='+ph+',left='+Math.round((w-pw)/2)+',top='+Math.round((h-ph)/2)+',resizable=yes,scrollbars=yes');});
function search(reset){
  if(reset){OFFSET=0;CHAIN=[];SELQ={};}
  get({action:'chain',part:$('#fPart').val(),bom:$('#fBom').val(),client:$('#fClient').val(),process_type_id:$('#fType').val(),
       urgent:$('#fUrg').val(),qc_mode:$('#fQc').val(),limit:30,offset:OFFSET},function(r){
    $.each(r.rows,function(i,b){CHAIN.push(b);});CHAINTOTAL=r.total;OFFSET=r.next_offset;MORE=!!r.more;renderChain();});
}
$('#btnSearch').on('click',function(){search(true);});
$('#fPart,#fBom,#fClient').on('keydown',function(e){if(e.which===13)search(true);});
$(document).on('click','#btnMore',function(){search(false);});
$(document).on('click','.chain .pc',function(){
  if($(this).hasClass('s-skip'))return;
  var fid=+$(this).data('fid'),c=findChip(fid);
  if(c&&c.state==='done'&&!$(this).hasClass('sel')&&!confirm('此製程已全數發單且回廠。只有「後段關卡報廢補料」或「訂單追加（須先修改 BOM 數量）」才需要重發，確定要選取？'))return;
  $(this).toggleClass('sel');refreshSel();
});
$(document).on('click','.rwAdd',function(){
  var fid=+$(this).data('fid'),c=findChip(fid),b=null;
  $.each(CHAIN,function(bi,x){$.each(x.chain,function(i,y){if(y.bom_ing_fid===fid)b=x;});});
  if(!c||!c.rework||!b)return;
  if(LINES.some(function(x){return x.fid===fid&&x.rw;})){alert('這筆重工已在發單清單內。');return;}
  LINES.push({fid:fid,rw:{id:c.rework.order_id,no:c.rework.no,round:c.rework.round,left:c.rework.left},bom:b.bom,part:b.part_no,client:b.client,name:c.name+'（重工）',pno:c.process_no,sn:c.bom_sn,ptype:c.ptype_id,ptypeName:c.ptype,
    qty:c.rework.left,price:'',priceAuto:false,sug:null,ct:c.container||'',lim:c.rework.left,first:false,maker_no:c.maker_no||'',maker:c.maker||'',flag:false,remark:'',due:'',sel:false});
  var add=[LINES[LINES.length-1]];
  $.getJSON(API,{action:'due_date',from:$('#issueDate').val()||META.today,days:META.due_days},function(r){
    $.each(LINES,function(i,l){if(!l.due)l.due=r.due;});
    suggestPrices(add,function(){go('p2');});});
});
$(document).on('click','[data-sug]',function(){var bi=+$(this).data('sug');$('.bomcard[data-bi='+bi+'] .pc.sug').addClass('sel');refreshSel();});
function findChip(fid){var r=null;$.each(CHAIN,function(bi,b){$.each(b.chain,function(i,c){if(c.bom_ing_fid===fid)r={b:b,c:c,bi:bi};});});return r?r.c:null;}
function selOfBom(bi){var out=[];$('.bomcard[data-bi='+bi+'] .pc.sel').each(function(){out.push(findChip(+$(this).data('fid')));});return out;}
/* 發單量規則：同一張 BOM 選多個製程共用一個量；預設＝可發量（done=0）；第一關客供料不設上限 */
function bomLimit(sel){
  var lim=null,done=false,first=false;
  $.each(sel,function(i,c){
    if(c.state==='done')done=true;
    if(c.is_customer_material||c.avail===null){first=true;return;}
    lim=(lim===null)?c.avail:Math.min(lim,c.avail);
  });
  if(done)lim=0;
  return {lim:lim,done:done,first:first};
}
function refreshSel(){
  var n=0,nb=0;
  $('.bomcard').each(function(){
    var bi=+$(this).data('bi'),sel=selOfBom(bi),slot=$(this).find('.qtyslot');slot.empty();
    if(!sel.length)return;n+=sel.length;nb++;
    var L=bomLimit(sel),b=CHAIN[bi],def=(L.lim===null)?b.sqty:L.lim;
    if(SELQ[bi]===undefined||!SELQ[bi].edited)SELQ[bi]={v:def,edited:false};
    var why=L.done?'已全數發單且回廠，預設 0。只有後段報廢補料或訂單追加（須先修改 BOM 數量）才需要重新發。'
      :(L.lim===null?'客供料／第一關：不設可發上限，預設帶 BOM 總量':'＝ 上一關已驗合格數－本製程已發量 ＝ '+fmtQ(L.lim)+'（可修改）');
    slot.html('<div class="qtybox"><b>此次發單量</b> <input type="number" min="0" step="any" class="qtyin" value="'+SELQ[bi].v+'"> 件　<span class="hint">'+why
      +'</span>　<span class="hint">已選：'+$.map(sel,function(c){return esc(snL(c.bom_sn)+' '+c.name);}).join('、')+'（同一發單量）</span><div class="warn qerr"></div></div>');
    checkQty(slot.find('.qtyin'),L);
  });
  $('#selinfo').html('已選 <b>'+n+'</b> 個製程（<b>'+nb+'</b> 張 BOM）');
}
function checkQty($i,L){
  var v=num($i.val()),er=$i.closest('.qtybox').find('.qerr');$i.removeClass('bad');er.text('');
  if(v<0){$i.addClass('bad');er.text('發單量不可為負數');return false;}
  if(L.lim!==null&&v>L.lim+1e-9){
    if(L.first){er.text('提醒：高於可發量 '+fmtQ(L.lim)+'（客供料以實收為準，可繼續）');return true;}
    $i.addClass('bad');er.text(L.done?'此製程已全數發單，若要追加請先到 BOM 修改數量；目前最多只能發 0 件':'超過可發量：最多只能發 '+fmtQ(L.lim)+' 件');return false;}
  if(v===0){er.text('發單量為 0 時無法加入發單清單');return false;}
  return true;
}
$(document).on('input','.qtyin',function(){
  var bi=+$(this).closest('.bomcard').data('bi');SELQ[bi]={v:$(this).val(),edited:true};checkQty($(this),bomLimit(selOfBom(bi)));
});
$(document).on('focus click','.qtyin',function(){var t=this;setTimeout(function(){t.select();},0);});

$('#btnToList').on('click',function(){
  var add=[],bad='';
  $('.bomcard').each(function(){
    var bi=+$(this).data('bi'),sel=selOfBom(bi);if(!sel.length)return;
    var b=CHAIN[bi],L=bomLimit(sel),inp=$(this).find('.qtyin'),v=num(inp.val());
    if(!checkQty(inp,L)){bad=bad||('「'+b.bom+'」發單量不合法，請修正紅框');return;}
    $.each(sel,function(i,c){
      if(LINES.some(function(x){return x.fid===c.bom_ing_fid&&!x.rw;}))return;
      add.push({fid:c.bom_ing_fid,bom:b.bom,part:b.part_no,client:b.client,name:c.name,pno:c.process_no,sn:c.bom_sn,ptype:c.ptype_id,ptypeName:c.ptype,
        qty:v,price:'',priceAuto:false,sug:null,ct:c.container||'',lim:L.lim,first:L.first,maker_no:c.maker_no||'',maker:c.maker||'',flag:false,remark:[c.remark,c.remark2].filter(function(x){return x;}).join(' '),due:'',sel:false});
    });
  });
  if(bad){alert(bad);return;}
  if(!add.length){alert('請先點選要發單的製程（已在清單內的不會重複加入）。');return;}
  LINES=LINES.concat(add);
  $.getJSON(API,{action:'due_date',from:$('#issueDate').val()||META.today,days:META.due_days},function(r){
    $.each(LINES,function(i,l){if(!l.due)l.due=r.due;});
    suggestPrices(add,function(){go('p2');});});
});

/* ───── ② 發單清單 ───── */
var COMMON={};
function ensureCommon(cb){
  var need=[];$.each(LINES,function(i,l){if(l.ptype&&COMMON[l.ptype]===undefined&&need.indexOf(l.ptype)<0)need.push(l.ptype);});
  if(!need.length)return cb();
  get({action:'common_makers',ptypes:need.join(',')},function(r){$.each(need,function(i,t){COMMON[t]=r.by_type[t]||[];});cb();});
}
function renderTray(){
  var seen={},h='';
  $.each(LINES,function(i,l){$.each(COMMON[l.ptype]||[],function(j,m){if(seen[m.maker_id_no])return;seen[m.maker_id_no]=1;
    h+='<span class="vchip" data-no="'+esc(m.maker_id_no)+'" data-nm="'+esc(m.maker_id)+'" title="'+esc(m.items||'')+'">'+esc(m.maker_id)+'<small>'+esc(l.ptypeName)+'常用'+(m.items?'・'+esc(m.items.length>14?m.items.slice(0,14)+'…':m.items):'')+'</small></span>';});});
  $.each(EXTRA,function(i,m){if(seen[m.no])return;seen[m.no]=1;h+='<span class="vchip" data-no="'+esc(m.no)+'" data-nm="'+esc(m.nm)+'">'+esc(m.nm)+'<small>已加入</small></span>';});
  h+='<span class="vchip" id="mkOther" style="border-style:dashed;">＋其他廠商…</span>';
  $('#tray').html(h);
  $('#tray .vchip[data-no]').each(function(){if(ARMED&&String($(this).data('no'))===ARMED.no)$(this).addClass('armed');});
  $('#armHint').text(ARMED?'已選廠商「'+ARMED.nm+'」：直接點下方的列（或勾選的列再點廠商）即可指派，再點一次廠商取消。':'');
}
function isCommon(l,no){var f=false;$.each(COMMON[l.ptype]||[],function(i,m){if(m.maker_id_no===no)f=true;});return f;}
function renderList(){
  ensureCommon(function(){
    renderTray();
    var h='<tr><th></th><th><input type="checkbox" id="selAll"></th><th>BOM／料號</th><th>製程</th><th>廠商</th><th class="num">發包數量</th><th>容器</th><th class="num">單價</th><th>交期</th><th>備註（BOM_ING）</th><th></th></tr>';
    /* 同一個廠商＝同一張發單：先依廠商分組（尚未指定的排最前），組內再依製程分小標；改廠商後重畫就會自動換組、重排 */
    var order=LINES.map(function(l,i){return i;}).sort(function(a,b){var A=LINES[a],B=LINES[b];
      return (A.maker_no?1:0)-(B.maker_no?1:0)||(A.maker||'').localeCompare(B.maker||'')||(A.maker_no||'').localeCompare(B.maker_no||'')
        ||(A.ptypeName||'').localeCompare(B.ptypeName||'')||(+A.pno||0)-(+B.pno||0)||A.bom.localeCompare(B.bom)||A.sn-B.sn;});
    var cntM={};$.each(LINES,function(i,l){var k=l.maker_no||'';cntM[k]=(cntM[k]||0)+1;});
    var lastM=null,lastP=null;
    $.each(order,function(k,i){var l=LINES[i],mk=l.maker_no||'';
      if(mk!==lastM){lastM=mk;lastP=null;
        h+='<tr class="grp mkgrp'+(mk?'':' none')+'"><td colspan="11"><span class="mkname">'+(mk?'🏭 '+esc(l.maker):'⚠ 尚未指定廠商')+'</span>'
          +(mk?'　<small>'+esc(mk)+(l.flag?'　<b style="color:#DD5138;">非此製程廠商</b>':'')+'</small>':'')+'　<small>共 '+cntM[mk]+' 列'+(mk?'（同一張發單）':'')+'</small></td></tr>';}
      if(l.name!==lastP){lastP=l.name;
        var gi=$.grep(LINES,function(x){return (x.maker_no||'')===mk&&x.name===l.name;}),allSel=gi.length&&gi.every(function(x){return x.sel;});
        h+='<tr class="sub"><td></td><td><input type="checkbox" class="grpSel" data-mk="'+esc(mk)+'" data-nm="'+esc(l.name)+'" title="一次勾選／取消此製程底下全部列"'+(allSel?' checked':'')+'></td>'
          +'<td colspan="9">製程：<b>'+esc(l.name)+'</b>　<small>'+esc(l.ptypeName||'')+'　共 '+gi.length+' 列</small></td></tr>';}
      var tag=l.maker_no?'<span class="vtag'+(l.flag?' x':'')+'">'+esc(l.maker)+(l.flag?'　非此製程廠商':'')+'</span>':'<span class="vtag none">尚未指定</span>';
      h+='<tr draggable="true" data-i="'+i+'"><td>⠿</td><td><input type="checkbox" class="rowSel"'+(l.sel?' checked':'')+'></td><td><b>'+esc(l.bom)+'</b><div style="color:#6b4a1f;margin-top:2px;">'+esc(l.part)+'</div></td><td>'+(l.rw?'<span class="pill e">重工</span> ':'')+esc(snL(l.sn)+' '+l.name)+(l.rw?'<div class="hint">異常單 '+esc(l.rw.no)+'，數量鎖定</div>':'')+'</td><td>'+tag+'</td>'
        +'<td class="num"><input type="number" min="0" step="any" class="rowQty" value="'+esc(l.qty)+'"'+(l.rw?' readonly title="重工發單數量依異常單判定，不可修改"':'')+'><div class="warn rowErr"></div></td>'
        +'<td><input class="rm rowCt" style="width:96px" maxlength="60" placeholder="容器" value="'+esc(l.ct)+'"></td>'
        +'<td class="num">'+priceCell(l)+'</td>'
        +'<td><input type="date" class="rowDue" value="'+esc(l.due)+'"></td><td><input class="rm rowRm" maxlength="200" value="'+esc(l.remark)+'"></td>'
        +'<td><button class="btn-o sm rowDel">移除</button></td></tr>';});
    $('#listTbl').html(LINES.length?h:'<tr><td class="hint">發單清單是空的，請回「① 挑製程」加入。</td></tr>');
    $('#listTbl .rowQty').each(function(){validRow($(this));});
    $('#listInfo').html('共 <b>'+LINES.length+'</b> 列，<b>'+groupCount()+'</b> 間廠商'+(LINES.some(function(l){return !l.maker_no;})?'　<span class="warn">有列尚未指定廠商</span>':''));
  });
}
/* ───── 單價：核定價自動帶入／歷史價參考（沒填價格就是空白，不顯示 0；後續對帳再補） ───── */
function priceCell(l){
  var h='<input type="number" min="0" step="0.01" class="rowPrice" placeholder="未定價" value="'+esc(l.price)+'">';
  var s=l.sug,tip='';
  if(s&&s.approved)tip+='<div class="hint">'+(l.priceAuto?'✓ 老闆核價 ':'核價 ')+fmtP(s.approved.price)+(s.approved.maker?'（'+esc(s.approved.maker)+'）':'')+'</div>';
  if(s&&s.last)tip+='<div class="hint"><a href="#" class="useLast" title="帶入此歷史價">上次 '+fmtP(s.last.price)+'</a>（'+esc(s.last.maker)+' '+esc(fd(s.last.d).slice(0,7))+'）</div>';
  if(s&&s.quotes>0)tip+='<div class="hint">有 '+s.quotes+' 筆報價詢價可參考</div>';
  return h+tip+'<div><a href="#" class="showHist hint">歷史價格</a></div>';
}
function fmtP(v){var n=num(v);return n?String(Math.round(n*100)/100):'';}
function suggestPrices(lines,cb){
  if(!lines.length)return cb&&cb();
  var items=$.map(lines,function(l){return {key:l.fid,bom:l.bom,process_no:l.pno,maker_no:l.maker_no};});
  $.post(API,{action:'price_suggest',items:JSON.stringify(items)},function(r){
    if(r&&r.ok){$.each(lines,function(i,l){var s=r.suggest[l.fid];l.sug=s||null;
      if(s&&s.approved&&(l.price===''||l.priceAuto)){l.price=String(s.approved.price);l.priceAuto=true;}
      else if(l.priceAuto&&!(s&&s.approved)){l.price='';l.priceAuto=false;}});}
    cb&&cb();},'json').fail(function(){cb&&cb();});
}
$(document).on('input','.rowPrice',function(){var l=LINES[+$(this).closest('tr').data('i')];l.price=$(this).val();l.priceAuto=false;});
$(document).on('focus click','.rowPrice',function(){var t=this;setTimeout(function(){t.select();},0);});
$(document).on('click','.useLast',function(e){e.preventDefault();var l=LINES[+$(this).closest('tr').data('i')];l.price=fmtP(l.sug.last.price);l.priceAuto=false;renderList();});
$(document).on('click','.showHist',function(e){
  e.preventDefault();var i=+$(this).closest('tr').data('i'),l=LINES[i];
  $('#hsTitle').text('參考價格　'+l.part+'　'+l.name);$('#hsBody').html('<span class="hint">載入中…</span>');openM('hsMask');
  get({action:'price_history',bom:l.bom,process_no:l.pno},function(r){
    var bomRows=$.grep(r.table,function(t){return t.kind==='bom';}),quoteRows=$.grep(r.table,function(t){return t.kind==='quote';});
    var h='<h4 style="margin:0 0 4px;">製令價格（同料號、同製程）</h4>';
    if(bomRows.length){h+='<table class="od-tbl"><tr><th>BOM</th><th>廠商</th><th class="num">數量</th><th class="num">單價</th><th>備註</th><th></th></tr>';
      $.each(bomRows,function(k,t){h+='<tr><td>'+esc(t.bom)+(t.bom===l.bom?' <span class="pill">本張</span>':'')+'</td><td>'+esc(t.maker)+'</td><td class="num">'+esc(fmtQ(t.qty))+'</td><td class="num">'+fmtP(t.unit_price)+'</td><td>'+esc(t.note||'')+'</td><td><button class="btn-o sm hsUse" data-i="'+i+'" data-p="'+fmtP(t.unit_price)+'">帶入</button></td></tr>';});h+='</table>';}
    else h+='<div class="hint">沒有製令價格（可到「⑥ 加工價格表」建立）。</div>';
    h+='<h4 style="margin:10px 0 4px;">報價詢價（同料號）</h4>';
    if(quoteRows.length){h+='<table class="od-tbl"><tr><th>廠商</th><th class="num">詢價數量</th><th class="num">單價</th><th>備註</th><th></th></tr>';
      $.each(quoteRows,function(k,t){h+='<tr><td>'+esc(t.maker)+'</td><td class="num">'+esc(fmtQ(t.qty))+'</td><td class="num">'+fmtP(t.unit_price)+'</td><td>'+esc(t.note||'')+'</td><td><button class="btn-o sm hsUse" data-i="'+i+'" data-p="'+fmtP(t.unit_price)+'">帶入</button></td></tr>';});h+='</table>';}
    else h+='<div class="hint">沒有報價詢價紀錄。</div>';
    h+='<h4 style="margin:10px 0 4px;">歷史實際單價（取自製程移轉憑單，同料號同製程）</h4>';
    if(r.history.length){h+='<table class="od-tbl"><tr><th>日期</th><th>廠商</th><th class="num">單價</th><th class="num">數量</th><th>BOM</th><th></th></tr>';
      $.each(r.history,function(k,t){h+='<tr><td>'+esc(fd(t.d))+'</td><td>'+esc(t.maker)+'</td><td class="num">'+fmtP(t.price)+'</td><td class="num">'+esc(t.qty)+'</td><td>'+esc(t.bom)+'</td><td><button class="btn-o sm hsUse" data-i="'+i+'" data-p="'+fmtP(t.price)+'">帶入</button></td></tr>';});h+='</table>';}
    else h+='<div class="hint">沒有歷史價格紀錄。</div>';
    $('#hsBody').html(h);});
});
$(document).on('click','.hsUse',function(){var l=LINES[+$(this).data('i')];l.price=String($(this).data('p'));l.priceAuto=false;$('#hsMask').removeClass('on');renderList();});

function groupCount(){var m={};$.each(LINES,function(i,l){if(l.maker_no)m[l.maker_no]=1;});return Object.keys(m).length;}
function validRow($q){
  var i=+$q.closest('tr').data('i'),l=LINES[i],v=num($q.val()),er=$q.next('.rowErr');l.qty=$q.val();$q.removeClass('bad');er.text('');
  if(v<=0){$q.addClass('bad');er.text('需大於 0');return false;}
  if(l.lim!==null&&!l.first&&v>l.lim+1e-9){$q.addClass('bad');er.text('超過可發 '+fmtQ(l.lim));return false;}
  if(l.lim!==null&&l.first&&v>l.lim+1e-9){er.text('高於 BOM 可發量（客供料提醒）');}
  return true;
}
$(document).on('input','.rowQty',function(){validRow($(this));});
$(document).on('focus click','.rowQty',function(){var t=this;setTimeout(function(){t.select();},0);});
$(document).on('input','.rowDue',function(){LINES[+$(this).closest('tr').data('i')].due=$(this).val();});
$(document).on('input','.rowCt',function(){LINES[+$(this).closest('tr').data('i')].ct=$(this).val();});
$(document).on('input','.rowRm',function(){LINES[+$(this).closest('tr').data('i')].remark=$(this).val();});
$(document).on('change','.rowSel',function(){LINES[+$(this).closest('tr').data('i')].sel=this.checked;});
$(document).on('change','.grpSel',function(){var mk=String($(this).data('mk')||''),nm=String($(this).data('nm')),c=this.checked;
  $.each(LINES,function(i,l){if((l.maker_no||'')===mk&&l.name===nm)l.sel=c;});
  $(this).closest('tr').nextUntil('tr.sub,tr.grp').find('.rowSel').prop('checked',c);});
$(document).on('change','#selAll',function(){var c=this.checked;$.each(LINES,function(i,l){l.sel=c;});$('.rowSel').prop('checked',c);});
$(document).on('click','.rowDel',function(){LINES.splice(+$(this).closest('tr').data('i'),1);renderList();});
$('#issueDate').on('change',function(){ // 發單日改了，交期跟著重算（只重算尚未手動改過的？一律重算，提示使用者）
  var d=$(this).val();if(!d)return;
  $.getJSON(API,{action:'due_date',from:d,days:META.due_days},function(r){$.each(LINES,function(i,l){l.due=r.due;});if($('#p2').hasClass('on'))renderList();});
});
var _asgT=null;
function assign(rows,no,nm){$.each(rows,function(i,l){l.maker_no=no;l.maker=nm;l.flag=!isCommon(l,no)&&!l._other;l.sel=false;});   // 指派完就取消勾選，避免之後點別的廠商誤改
  clearTimeout(_asgT);_asgT=setTimeout(function(){suggestPrices(LINES,function(){if($('#p2').hasClass('on'))renderList();});},150);}
$(document).on('click','#tray .vchip[data-no]',function(){
  var no=String($(this).data('no')),nm=String($(this).data('nm'));
  var rows=LINES.filter(function(l){return l.sel;});
  if(rows.length){assign(rows,no,nm);ARMED=null;renderList();return;}
  ARMED=(ARMED&&ARMED.no===no)?null:{no:no,nm:nm};renderList();   // 沒勾列：先選廠商，之後逐列點下去指派
});
$(document).on('click','#listTbl tr[data-i]',function(e){
  if(!ARMED||$(e.target).is('input,button,a'))return;
  assign([LINES[+$(this).data('i')]],ARMED.no,ARMED.nm);renderList();
});
var dragI=null;
$(document).on('dragstart','#listTbl tr[draggable]',function(){dragI=+$(this).data('i');});
$(document).on('dragover','#tray .vchip[data-no]',function(e){e.preventDefault();$(this).addClass('drop');});
$(document).on('dragleave','#tray .vchip',function(){$(this).removeClass('drop');});
$(document).on('drop','#tray .vchip[data-no]',function(e){e.preventDefault();$(this).removeClass('drop');if(dragI===null)return;
  var rows=LINES[dragI].sel?LINES.filter(function(l){return l.sel;}):[LINES[dragI]];assign(rows,String($(this).data('no')),String($(this).data('nm')));dragI=null;renderList();});
$(document).on('click','#mkOther',function(){openM('mkMask');$('#mkQ').val('').focus();loadMk('');});
var mkT=null;$('#mkQ').on('input',function(){clearTimeout(mkT);var q=$(this).val();mkT=setTimeout(function(){loadMk(q);},250);});
function loadMk(q){
  var pt=0;$.each(LINES,function(i,l){if(l.sel&&!pt)pt=l.ptype;});if(!pt&&LINES.length)pt=LINES[0].ptype;
  get({action:'makers',q:q,ptype:pt},function(r){
    var h='';$.each(r.makers,function(i,m){h+='<div style="padding:4px 0;border-bottom:1px solid #EADFC8;display:flex;gap:8px;align-items:baseline;"><button class="btn-o sm mkPick" data-no="'+esc(m.maker_id_no)+'" data-nm="'+esc(m.maker_id)+'">選用</button><b style="white-space:nowrap;">'+esc(m.maker_id)+'</b><span class="hint" style="white-space:nowrap;">'+esc(m.maker_id_no)+(m.internal?'　廠內':'')+(m.used_for_type>0?'　此製程大類用過 '+m.used_for_type+' 次':'')+'</span><span style="color:#8A5A2B;font-size:12px;">'+esc(m.items||'')+'</span></div>';});
    $('#mkList').html(h||'<span class="hint">查無廠商</span>');});
}
$(document).on('click','.mkPick',function(){
  var no=String($(this).data('no')),nm=String($(this).data('nm'));
  if(!EXTRA.some(function(m){return m.no===no;}))EXTRA.push({no:no,nm:nm});   // 挑過的廠商加進廠商盤，之後免再搜尋
  var rows=LINES.filter(function(l){return l.sel;});
  $('#mkMask').removeClass('on');
  if(rows.length){var fl=!isCommon(rows[0],no);assign(rows,no,nm);if(fl)$.each(rows,function(i,l){l.flag=!isCommon(l,no);});ARMED=null;}
  else{ARMED={no:no,nm:nm};}   // 沒勾列：先選好廠商，再逐列點下去指派
  renderList();
});
$('#btnToSlips').on('click',function(){
  if(!LINES.length){alert('發單清單是空的');return;}
  var bad='';$.each(LINES,function(i,l){if(!bad){if(!l.maker_no)bad='「'+l.bom+' '+l.name+'」尚未指定廠商';else if(num(l.qty)<=0)bad='「'+l.bom+' '+l.name+'」發單量必須大於 0';else if(l.lim!==null&&!l.first&&num(l.qty)>l.lim+1e-9)bad='「'+l.bom+' '+l.name+'」發單量超過可發量 '+fmtQ(l.lim);}});
  if(bad){alert(bad);return;}
  go('p3');
});

/* ───── ③ 分張預覽／發單／列印 ───── */
function renderFmtSel(){var h='';$.each(META.formats,function(i,f){h+='<option value="'+f.format_id+'"'+(f.is_default==1?' selected':'')+'>'+esc(f.name)+(f.is_default==1?'（預設）':'')+'</option>';});$('#fmtSel').html(h);fmtChanged();}
function curFmt(){var id=+$('#fmtSel').val(),r=null;$.each(META.formats,function(i,f){if(+f.format_id===id)r=f;});return r||META.formats[0];}
function fmtChanged(){var f=curFmt();if(f)$('#twoPart').prop('checked',!!+f.config.two_part);}
$('#fmtSel').on('change',function(){fmtChanged();renderSlipPrev();});
function groups(){var g={};$.each(LINES,function(i,l){(g[l.maker_no]=g[l.maker_no]||{no:l.maker_no,name:l.maker,lines:[]}).lines.push(l);});return $.map(g,function(v){return v;});}
function renderSlipPrev(){
  var f=curFmt(),h='';
  $.each(groups(),function(i,g){
    var pay={print_date:META.today,company_addr:(META.company_info||{}).addr||'',company_tel:(META.company_info||{}).tel||'',company_fax:(META.company_info||{}).fax||'',slip:{slip_no:'（確認發單後配號）',maker_id:g.name,maker_addr:'（取自廠商主檔）',maker_tel:'',issue_date:$('#issueDate').val(),issued_by_name:META.perms.name,
      lines:$.map(g.lines,function(l,k){return {sort_no:k+1,bom:l.bom,part_no:l.part,client_name:l.client,process_name:l.name,qty:l.qty,unit_price:l.price,container:l.ct,due_date:l.due,remark:l.remark};})},
      config:f.config,company:META.company||'（本公司全名）',form_name:META.asdoc?META.asdoc.doc_name:'外發加工單',doc_no:META.asdoc?META.asdoc.doc_no:'',columns:META.columns};
    h+='<div class="slipbox"><div class="hd"><span>'+esc(g.name)+'　'+g.lines.length+' 列／合計 '+fmtQ(g.lines.reduce(function(a,l){return a+num(l.qty);},0))+' 件</span></div><div class="slip-prev">'+slipBody(pay,0,1,false)+'</div></div>';
  });
  $('#slipPrev').html(h||'<div class="hint">沒有資料</div>');sizePrev($('#slipPrev'),f.config);
}
function doIssue(thenPrint){
  var items=$.map(LINES,function(l){return {bom_ing_fid:l.fid,rework_order_id:(l.rw?l.rw.id:0),qty:num(l.qty),maker_no:l.maker_no,price:l.price,container:l.ct,due_date:l.due,remark:l.remark};});
  if(!confirm('確認發單？將寫入 '+items.length+' 個製程的發包資料（發包日、廠商、狀態轉加工中），依廠商分成 '+groupCount()+' 張單。'))return;
  $('#btnIssueOnly,#btnIssuePrint').prop('disabled',true);
  $.post(API,{action:'issue',csrf:CSRF,items:JSON.stringify(items),issue_date:$('#issueDate').val(),format_id:curFmt().format_id,two_part:$('#twoPart').is(':checked')?1:0},function(r){
    $('#btnIssueOnly,#btnIssuePrint').prop('disabled',false);
    if(!r.ok){alert(r.error);return;}
    ISSUED=r.slips;LINES=[];CHAIN=[];SELQ={};
    $('#chainBox .pc.sel').removeClass('sel');
    search(true);   // 重新載入製程鏈：清掉已選並反映剛發單後的最新狀態
    var h='<div class="od-card"><h4>已發單 '+r.slips.length+' 張</h4>';
    $.each(r.slips,function(i,s){
      h+='<div class="fld" style="display:block;border:1px solid #EADFC8;border-radius:6px;padding:6px 10px;margin-bottom:8px;background:#fff;">'
        +'<div><b>'+esc(s.slip_no)+'</b>　<b style="color:#B8431F;font-size:15px;">'+esc(s.maker)+'</b>　'+s.lines+' 列　<button class="btn-o sm pr1" data-id="'+s.slip_id+'">列印此張</button></div>';
      $.each(s.detail||[],function(k,d){
        h+='<div class="hint" style="color:#4a3a22;margin-top:2px;">・<b>'+esc(d.bom)+'</b>　'+esc(d.part_no||'')+'　'+esc(d.process)+'　<b>'+esc(fmtQ(d.qty))+'</b> 件'
          +(d.due?'　交期 '+esc(fd(d.due)):'')+(d.price?'　單價 '+esc(fmtP(d.price)):'')+'</div>';});
      h+='</div>';});
    h+='<button class="btn-o pri" id="prAll">全部列印（'+r.slips.length+' 張，每廠商換紙）</button></div>';
    $('#issuedBox').html(h);$('#slipPrev').empty();
    if(thenPrint)printSlips($.map(r.slips,function(s){return s.slip_id;}));
  },'json').fail(function(x){$('#btnIssueOnly,#btnIssuePrint').prop('disabled',false);xhrErr(x);});
}
$('#btnIssueOnly').on('click',function(){doIssue(false);});
$('#btnIssuePrint').on('click',function(){doIssue(true);});
$(document).on('click','.pr1',function(){printSlips([+$(this).data('id')]);});
$(document).on('click','#prAll',function(){printSlips($.map(ISSUED,function(s){return s.slip_id;}));});

/* ───── 列印版（單頁一廠商；列數太多才續頁） ───── */
function wrapLong(v,n){v=String(v||'');var o=[];for(var i=0;i<v.length;i+=n)o.push(esc(v.substr(i,n)));return o.join('<br>');}
function fontFam(cfg){var q=function(n){return '\''+String(n).replace(/[^\w\- ]/g,'')+'\'';},a=[];
  if(cfg.font_latin)a.push(q(cfg.font_latin));if(cfg.font_cjk)a.push(q(cfg.font_cjk));a.push('\'Noto Sans TC\'','\'Microsoft JhengHei\'','sans-serif');return a.join(',');}
function slipBody(p,pageIdx,pages,forPrint,copyLabel){
  var s=p.slip,cfg=p.config,cols=cfg.cols,C=p.columns,lines=s.lines,per=cfg.rows_per_page;
  var chunks=[];for(var i=0;i<lines.length;i+=per)chunks.push(lines.slice(i,i+per));if(!chunks.length)chunks=[[]];
  var h='';
  $.each(chunks,function(ci,ch){
    var last=ci===chunks.length-1;
    h+='<div class="pg'+(forPrint?'':' pgprev')+'" style="font-family:'+fontFam(cfg)+(+cfg.weight>=1?';font-weight:bold':'')+(+cfg.weight>=2?';-webkit-text-stroke:.35px #000':'')+';color:#000">';
    h+='<div class="t1" style="font-size:'+cfg.fs_company+'px">'+esc(p.company)+'</div>'
      +'<div class="ct" style="font-size:'+cfg.fs_contact+'px"><span>'+(p.company_addr?'地址：'+esc(p.company_addr):'')+'</span><span>'+(p.company_tel?'電話：'+esc(p.company_tel):'')+'</span><span>'+(p.company_fax?'傳真：'+esc(p.company_fax):'')+'</span></div>'
      +'<div class="t2" style="font-size:'+cfg.fs_form+'px">'+esc(p.form_name)+(copyLabel?'　<span class="cp">'+esc(copyLabel)+'</span>':'')+'</div>';
    h+='<div class="inf" style="font-size:'+cfg.fs_info+'px"><div class="r1"><span><b>印表日期：</b>'+esc(fd(p.print_date))+'</span></div>'
      +'<div class="r1"><span><b>加工廠商：</b>'+esc(s.maker_id)+(chunks.length>1?'　（第 '+(ci+1)+' / '+chunks.length+' 頁）':'')+'</span><span class="isu1">發單人：'+esc(s.issued_by_name||'')+'</span></div>'
      +'<div class="r2"><span class="tl"><b>聯絡電話：</b>'+esc(s.maker_tel||'')+'</span><span class="ad"><b>工廠地址：</b>'+esc(s.maker_addr||'')+'</span></div></div>';
    h+='<table class="ln" style="font-size:'+cfg.fs_table+'px"><tr>';$.each(cols,function(k,c){h+='<th>'+esc(C[c])+'</th>';});h+='</tr>';
    $.each(ch,function(k,l){var longRm=cols.indexOf('remark')>=0&&String(l.remark||'').length>12;h+='<tr>';$.each(cols,function(j,c){var v='';
      if(c==='no')v=l.sort_no;else if(c==='bom')v=l.bom;else if(c==='part_no')v=l.part_no;else if(c==='drawing_no')v=l.drawing_no||'';else if(c==='client')v=l.client_name;
      else if(c==='process')v=l.process_name;else if(c==='qty')v=fmtQ(l.qty);else if(c==='unit')v='PCS';else if(c==='container')v=l.container||'';
      else if(c==='price')v=num(l.unit_price)>0?fmtP(l.unit_price):'';else if(c==='amount')v=num(l.unit_price)>0?String(Math.round(num(l.unit_price)*num(l.qty)*100)/100):'';else if(c==='due')v=l.due_date?fd(l.due_date).slice(5):'';else if(c==='remark')v=longRm?'':l.remark;
      h+='<td style="'+((c==='qty'||c==='price'||c==='amount')?'text-align:right;':'')+'font-size:'+(c==='remark'?cfg.fs_remark:cfg.fs_body)+'px;white-space:nowrap;'+(longRm?'border-bottom:0;':'')+'">'+((c==='part_no'||c==='drawing_no')?wrapLong(v,20):esc(v))+'</td>';});h+='</tr>';
      if(longRm)h+='<tr class="rmrow"><td colspan="'+cols.length+'" style="font-size:'+cfg.fs_remark+'px;border-top:0;word-break:break-all;white-space:normal">備註：'+esc(l.remark)+'</td></tr>';});
    h+='</table>';
    if(last){
      var tot=0;$.each(lines,function(i,l){tot+=num(l.qty);});
      h+='<div class="fbar"><div class="fl" style="font-size:'+cfg.fs_footer+'px">'+esc(cfg.footer_text||'')+'</div>'
        +'<div class="fr" style="font-size:'+cfg.fs_table+'px">'+(cfg.show_total?'<div>合計　'+fmtQ(tot)+' PCS</div>':'')+(cfg.show_sign?'<div>收貨簽收：</div>':'')+'</div></div>';
    }
    h+='<div class="bt" style="font-size:'+cfg.fs_table+'px"><span>'+(chunks.length>1?'第 '+(ci+1)+' 頁／共 '+chunks.length+' 頁':'')+'</span><span>'+esc(p.doc_no||'')+'</span></div></div>';
  });
  return h;
}
function paperCss(cfg){
  if(cfg.paper==='a4p')return '@page{size:210mm 297mm;margin:0}.pg{width:210mm;height:297mm;padding:12mm 12mm 14mm;}';
  if(cfg.paper==='a5l')return '@page{size:210mm 148mm;margin:0}.pg{width:210mm;height:148mm;padding:8mm 10mm 10mm;}';
  return '@page{size:214mm 140mm;margin:0}.pg{width:214mm;height:140mm;padding:6mm 9mm 8mm;}'; // 中一刀實際列印範圍 21.4×14 公分
}
var PCSS='body{margin:0;font-family:"MingLiU","Noto Sans TC","Microsoft JhengHei",monospace;color:#000;font-size:12px}.pg{box-sizing:border-box;page-break-after:always;position:relative;overflow:hidden}'
 +'.t1{text-align:center;font-size:16px;font-weight:bold}.t2{text-align:center;font-size:14px;margin-bottom:4px;text-decoration:underline;text-underline-offset:3px}.cp{font-size:11px;border:1px solid #000;padding:0 4px}'
 +'table{border-collapse:collapse;width:100%}table.shd td{vertical-align:top;border:0;padding:0 2px}.vname{font-size:15px;font-weight:bold}td.mt{text-align:right;width:45%}'
 +'table.ln{margin-top:4px}table.ln th,table.ln td{word-break:break-all;border:0;border-top:1px solid #000;border-bottom:1px solid #000;padding:1px 4px;font-size:12px}table.ln th{font-weight:bold}'
 +'.ct{display:flex;justify-content:center;gap:18px;margin-bottom:2px}.inf{margin:3px 0}.inf .r1{display:flex;justify-content:space-between;gap:10px}.inf .r2{display:flex;gap:10px;align-items:flex-start}.inf .tl{flex:0 0 45%}.inf .ad{flex:1 1 auto;word-break:break-all}.fbar{display:flex;margin-top:4px}.fbar .fl{flex:0 0 75%;box-sizing:border-box;padding:2px 4px;white-space:pre-line}.fbar .fr{flex:1 1 auto;padding:2px 4px;display:flex;flex-direction:column;justify-content:space-between;min-height:1.8em}.ft2{font-size:11px;margin-top:4px;white-space:pre-line}.bt{position:absolute;left:9mm;right:9mm;bottom:4mm;display:flex;justify-content:space-between;font-size:10px}';
function printSlips(ids){
  var w=window.open('','_blank');if(!w){alert('瀏覽器擋住了列印視窗，請允許本站的彈出視窗後再按一次。');return;}
  w.document.write('<html><body style="font-family:sans-serif">準備列印中…</body></html>');
  var docs=[],idx=0;
  (function next(){
    if(idx>=ids.length){finish();return;}
    var id=ids[idx++];
    $.getJSON(API,{action:'slip_print',slip_id:id},function(r){
      if(!r.ok){w.close();alert(r.error);return;}
      r.print_date=META.today;docs.push(r);
      $.post(API,{action:'print_record',csrf:CSRF,slip_id:id},function(){},'json');
      next();
    }).fail(function(x){w.close();xhrErr(x);});
  })();
  function finish(){
    var body='',cfg0=docs[0].config;
    $.each(docs,function(i,p){
      var two=!!+p.slip.two_part;
      body+=slipBody(p,0,1,true,two?'廠商聯':'');
      if(two)body+=slipBody(p,0,1,true,'存根聯');
    });
    w.document.open();
    w.document.write('<!DOCTYPE html><html><head><meta charset="utf-8"><title>外發加工單</title><style>'+PCSS+paperCss(cfg0)+'.pg:last-of-type{page-break-after:auto}</style></head><body>'+body+'<scr'+'ipt>window.onload=function(){setTimeout(function(){window.print();},250);};</scr'+'ipt></body></html>');
    w.document.close();
  }
}

/* ───── 格式預覽（編輯時即時更新；③ 分張預覽共用同一套尺寸） ───── */
var PAPER={continuous:[214,140],a4p:[210,297],a5l:[210,148]};
function sizePrev($el,cfg){var d=PAPER[cfg.paper]||PAPER.continuous;$el.find('.pg').css({width:d[0]+'mm',height:d[1]+'mm',padding:cfg.paper==='a4p'?'12mm 12mm 14mm':'6mm 9mm 8mm'});}
function savedToast(){var d=new Date(),z=function(n){return ('0'+n).slice(-2);},t=d.getFullYear()+'.'+z(d.getMonth()+1)+'.'+z(d.getDate())+' '+z(d.getHours())+':'+z(d.getMinutes())+':'+z(d.getSeconds());
  $('#savedToast').remove();var $t=$('<div id="savedToast" style="position:fixed;right:20px;bottom:20px;z-index:20000;background:#7FB069;color:#fff;padding:10px 18px;border-radius:6px;box-shadow:0 2px 8px rgba(0,0,0,.25);font-size:14px;font-weight:bold;">已儲存　'+t+'</div>').appendTo('body');
  setTimeout(function(){$t.fadeOut(300,function(){$t.remove();});},5000);}
function fsv(id,d){var v=+$(id).val();return v>0?v:d;}
function fmtCfg(){return {paper:$('#fmP').val(),rows_per_page:+$('#fmR').val()||8,cols:FMT.config.cols,footer_text:$('#fmF').val(),two_part:$('#fm2').is(':checked')?1:0,show_total:$('#fmT').is(':checked')?1:0,show_sign:$('#fmS').is(':checked')?1:0,
  fs_company:fsv('#fsC',16),fs_contact:fsv('#fsK',11),fs_form:fsv('#fsF',14),fs_info:fsv('#fsI',12),fs_table:fsv('#fsT',12),fs_remark:fsv('#fsR',12),fs_body:fsv('#fsD',12),fs_footer:fsv('#fsB',11),font_cjk:$('#fnC').val(),font_latin:$('#fnL').val(),weight:+$('#fnW').val()||0};}
function fmtPreview(){
  if(!FMT||!$('#fmtPrev').length)return;
  var cfg=fmtCfg();
  var sample=[['B-1151103012','OB321500200','熱處理',492,12.5,'11/19','硬度 HRC58-62'],['B-1151103012','OB321500200','倒角',492,3,'11/19',''],['B-1151105004','OB321500310','熱處理',197,'','11/19',''],['B-1151106008','OB3215002003-LONG-PART-NO-ABCDEFG-1234567890','精滾齒',1250,8,'11/21','（長備註範例）請依圖面規定進行熱處理後須檢驗硬度 HRC58-62，齒面不可有裂紋、黑皮及碰傷，包裝時需逐件隔離防撞，出貨前附上材質證明與檢驗報告。']];
  var lines=$.map(sample,function(x,k){return {sort_no:k+1,bom:x[0],part_no:x[1],drawing_no:'',client_name:'範例客戶',process_name:x[2],qty:x[3],unit_price:x[4],due_date:'2026-'+x[5].replace('/','-'),remark:x[6],container:k===0?'3 PP箱':''};});
  var pay={print_date:META.today,company_addr:(META.company_info||{}).addr||'',company_tel:(META.company_info||{}).tel||'',company_fax:(META.company_info||{}).fax||'',slip:{slip_no:'D1151112-001（範例）',maker_id:'範例廠商',maker_addr:'台中市○○區○○路 123 號',maker_tel:'04-2xxx-xxxx',issue_date:META.today,issued_by_name:META.perms.name,lines:lines},
    config:cfg,company:META.company||'（本公司全名）',form_name:META.asdoc?META.asdoc.doc_name:'外發加工單',doc_no:META.asdoc?META.asdoc.doc_no:'',columns:META.columns};
  var h=slipBody(pay,0,1,false,cfg.two_part?'廠商聯':'');
  $('#fmtPrev').html(h);sizePrev($('#fmtPrev'),cfg);
  var over=0;$('#fmtPrev .pg').each(function(){if(this.scrollHeight>this.clientHeight+1)over++;});
  $('#fmtOver').remove();
  if(over)$('#fmtPrev').before('<div id="fmtOver" class="err" style="margin:4px 0;font-weight:bold;">⚠ 目前設定下，內容超出紙張範圍（'+(cfg.paper==='continuous'?'中一刀可印範圍 21.4×14 公分':'此紙張範圍')+'），下方內容無法完整顯示／印出。請減少「每頁列數」、縮小字級或拿掉部分欄位。</div>');
}
$(document).on('input change','#fmtForm input,#fmtForm select,#fmtForm textarea',fmtPreview);

/* ───── ④ 格式設定（管理員） ───── */
function loadFmtTab(){if(!META.perms.canAdmin)return;renderFmtList();}
function renderFmtList(){
  var h='';$.each(META.formats,function(i,f){h+='<div class="fld"><span class="chip'+(FMT&&+FMT.format_id===+f.format_id?' on':'')+'" data-fid="'+f.format_id+'">'+esc(f.name)+(f.is_default==1?' ★預設':'')+'</span></div>';});
  $('#fmtList').html(h);
}
$(document).on('click','#fmtList .chip',function(){var id=+$(this).data('fid');$.each(META.formats,function(i,f){if(+f.format_id===id)editFmt($.extend(true,{},f));});});
$('#fmtNew').on('click',function(){editFmt({format_id:0,name:'',is_default:0,config:{paper:'continuous',rows_per_page:8,cols:['bom','part_no','process','qty','unit','due','remark'],footer_text:'',two_part:0,show_total:1,show_sign:1,fs_company:16,fs_contact:11,fs_form:14,fs_info:12,fs_table:12,fs_remark:12,fs_body:12,fs_footer:11},maker_ids:[]});});
function editFmt(f){
  FMT=f;renderFmtList();$('#fmtTitle').text(f.format_id?'編輯：'+f.name:'新增格式');
  var C=META.columns,cfg=f.config,h='<div class="fld"><b>格式名稱</b><input id="fmN" class="od-inp" size="26" maxlength="60" value="'+esc(f.name)+'"></div>'
   +(!f.format_id?'<div class="fld"><b>從舊格式複製</b><select id="fmCopy" class="od-inp"><option value="">（不複製，使用預設值）</option>'+$.map(META.formats,function(x){return '<option value="'+x.format_id+'">'+esc(x.name)+'</option>';}).join('')+'</select> <span class="hint">選了就把該格式的全部設定帶進來，再自行修改</span></div>':'<div class="fld"><b></b><button class="btn-o sm" id="fmDup">複製成新格式</button> <span class="hint">以目前畫面上的設定另存成新格式（廠商指定不帶入）</span></div>')
   +'<div class="fld"><b>表頭大標題</b><span class="hint">自動帶入本公司全名（客戶主檔「本公司」），不可改</span></div>'
   +'<div class="fld"><b>表單名稱</b><span class="hint">取自綁定的 AS 文件（上方「綁定 AS 文件」）</span></div>'
   +'<div class="fld"><b>紙張</b><select id="fmP" class="od-inp"><option value="continuous">中一刀 9.5"×5.5"（點陣）</option><option value="a4p">A4 直式</option><option value="a5l">A5 橫式</option></select></div>'
   +'<div class="fld"><b>每頁列數</b><input id="fmR" type="number" min="3" max="40" class="od-inp" style="width:70px;" value="'+cfg.rows_per_page+'"> <span class="hint">同廠商超過才續頁，每頁都印表頭</span></div>'
   +'<div class="fld"><b>欄位（勾選＋排序）</b><div id="fmCols"></div></div>'
   +'<div class="fld"><b>文字大小(px)</b><span class="hint">統一調整各區塊字級</span></div>'
   +'<div class="fld"><b></b>'+[['fsC','公司名稱',cfg.fs_company],['fsK','公司地址/電話/傳真列',cfg.fs_contact],['fsF','AS 文件標題',cfg.fs_form],['fsI','印表日期＋加工廠商資訊',cfg.fs_info],['fsT','表格標題＋AS編號＋合計簽收',cfg.fs_table],['fsD','表格內容',cfg.fs_body||cfg.fs_remark],['fsR','備註',cfg.fs_remark],['fsB','表尾文字',cfg.fs_footer||11]].map(function(x){return '<label style="font-weight:normal;">'+x[1]+' <input id="'+x[0]+'" type="number" min="7" max="40" class="od-inp" style="width:60px;" value="'+x[2]+'"></label>';}).join('　')+'</div>'
   +'<div class="fld"><b>全表字體</b><label style="font-weight:normal;">中文 <select id="fnC" class="od-inp">'+$.map(META.fonts.cjk,function(v,k){return '<option value="'+esc(v)+'"'+(cfg.font_cjk===v?' selected':'')+'>'+esc(k)+'</option>';}).join('')+'</select></label>　<label style="font-weight:normal;">英數 <select id="fnL" class="od-inp">'+$.map(META.fonts.latin,function(v,k){return '<option value="'+esc(v)+'"'+((cfg.font_latin||'')===v?' selected':'')+'>'+esc(k)+'</option>';}).join('')+'</select></label>　<label style="font-weight:normal;">字重 <select id="fnW" class="od-inp"><option value="0"'+(+cfg.weight===0?' selected':'')+'>標準</option><option value="1"'+(+cfg.weight===1?' selected':'')+'>粗體</option><option value="2"'+(+cfg.weight===2?' selected':'')+'>加深（粗體＋描邊）</option></select></label></div>'
   +'<div class="fld"><b></b><span class="hint">點陣印表機列印顏色偏淡時：改選「微軟正黑體」＋「粗體／加深」，字級不要小於 12。</span></div>'
   +'<div class="fld"><b>表尾文字</b><textarea id="fmF" class="od-inp" rows="3" cols="46" maxlength="500" placeholder="可多行；印在明細表格下方、合計與簽收之上">'+esc(cfg.footer_text)+'</textarea></div>'
   +'<div class="fld"><b>其他</b><label><input type="checkbox" id="fmT"'+(cfg.show_total?' checked':'')+'> 印合計</label> <label><input type="checkbox" id="fmS"'+(cfg.show_sign?' checked':'')+'> 印收貨簽收欄</label> <label><input type="checkbox" id="fm2"'+(+cfg.two_part?' checked':'')+'> 預設印成兩聯</label></div>'
   +'<div class="fld"><b>預覽</b><span class="hint">依目前設定即時更新（範例資料）；最後一列是「長料號＋長備註」範例，用來看過長文字會自動換行的樣子</span></div><div id="fmtPrev" class="slip-prev" style="overflow:auto;"></div>'
   +'<div style="margin-top:10px;"><button class="btn-o pri" id="fmSave">儲存格式</button> '+(f.format_id&&!+f.is_default?'<button class="btn-o" id="fmDef">設為預設</button> <button class="btn-o" id="fmDel">刪除</button>':'')+'</div><div class="err" id="fmErr"></div>';
  $('#fmtForm').html(h);$('#fmP').val(cfg.paper);renderFmCols();fmtPreview();
}
$(document).on('change','#fmCopy',function(){var id=+$(this).val();if(!id)return;var src=null;$.each(META.formats,function(i,f){if(+f.format_id===id)src=f;});if(!src)return;
  editFmt({format_id:0,name:$('#fmN').val()||('複製 '+src.name),is_default:0,config:$.extend(true,{},src.config),maker_ids:[]});$('#fmCopy').val(String(id));});
$(document).on('click','#fmDup',function(){var c=fmtCfg();editFmt({format_id:0,name:'複製 '+$('#fmN').val(),is_default:0,config:c,maker_ids:[]});$('#fmErr').css('color','').text('');});
function renderFmCols(){
  var C=META.columns,cols=FMT.config.cols,h='';
  $.each(cols,function(i,k){h+='<span class="chip on">'+esc(C[k])+' <a href="#" class="fmUp" data-k="'+k+'">↑</a> <a href="#" class="fmDn" data-k="'+k+'">↓</a> <a href="#" class="fmRm" data-k="'+k+'">×</a></span>';});
  h+='<br>';$.each(C,function(k,t){if(cols.indexOf(k)<0)h+='<span class="chip fmAdd" data-k="'+k+'">＋'+esc(t)+'</span>';});
  $('#fmCols').html(h);fmtPreview();
}
$(document).on('click','.fmUp,.fmDn,.fmRm',function(e){e.preventDefault();var k=$(this).data('k'),c=FMT.config.cols,i=c.indexOf(k);
  if($(this).hasClass('fmRm')){if(c.length<=1)return;c.splice(i,1);}else if($(this).hasClass('fmUp')&&i>0){c.splice(i,1);c.splice(i-1,0,k);}else if($(this).hasClass('fmDn')&&i<c.length-1){c.splice(i,1);c.splice(i+1,0,k);}
  renderFmCols();});
$(document).on('click','.fmAdd',function(){FMT.config.cols.push($(this).data('k'));renderFmCols();});
$(document).on('click','#fmSave',function(){
  var n=$.trim($('#fmN').val());if(!n){$('#fmErr').text('請輸入格式名稱');return;}
  var cfg=fmtCfg();
  post({action:'format_save',format_id:FMT.format_id,name:n,config:JSON.stringify(cfg),maker_ids:JSON.stringify(FMT.maker_ids||[])},function(r){META.formats=r.formats;renderFmtSel();var sv=null;$.each(META.formats,function(i,f){if(+f.format_id===+r.format_id)sv=$.extend(true,{},f);});if(sv)editFmt(sv);else{FMT=null;renderFmtList();}$('#fmErr').text('');savedToast();});
});
$(document).on('click','#fmDef',function(){post({action:'format_default',format_id:FMT.format_id},function(r){META.formats=r.formats;renderFmtSel();FMT=null;renderFmtList();$('#fmtForm').html('<span class="hint">已設為預設。</span>');});});
$(document).on('click','#fmDel',function(){if(!confirm('刪除此格式？（已印過的單據不受影響）'))return;post({action:'format_delete',format_id:FMT.format_id},function(r){META.formats=r.formats;renderFmtSel();FMT=null;renderFmtList();$('#fmtForm').html('<span class="hint">已刪除。</span>');});});

/* ───── ⑥ 加工價格表 ───── */
var PR_KIND='bom',PR_PART=0,PR_MAKER='',PR_EDIT=0,PR_BOM='',PR_PROC=0;
function loadPrices(){
  get({action:'price_list',kw:$('#pKw').val(),kind:$('#pKind').val()},function(r){
    var h='<tr><th>類型</th><th>BOM</th><th>料號</th><th>客戶</th><th>製程</th><th>廠商</th><th class="num">數量</th><th class="num">單價</th><th>備註</th><th>建立</th><th></th></tr>';
    $.each(r.prices,function(i,p){var hist=p.kind==='history';h+='<tr><td>'+(hist?'<span class="pill" style="background:#EADFC8;color:#5a4630;">加工紀錄</span>':p.kind==='bom'?'<span class="pill">製令價格</span>':'<span class="pill u">報價詢價</span>')+'</td><td>'+esc(p.bom||'')+'</td><td>'+esc(p.part_no)+'</td><td>'+esc(p.client_name)+'</td><td>'+esc(p.ProcessName||'')+'</td><td>'+esc(p.maker)+'</td><td class="num">'+esc(fmtQ(p.qty))+'</td><td class="num"><b>'+fmtP(p.unit_price)+'</b></td><td>'+esc(p.note||'')+'</td><td>'+esc(p.created_by_name||'')+'</td>'
      +'<td>'+(hist?'<span class="hint">唯讀</span>':'<button class="btn-o sm prEdit" data-i="'+i+'">編輯</button> <button class="btn-o sm prVoid" data-id="'+p.price_id+'">作廢</button>')+'</td></tr>';});
    window.__PRICES=r.prices;
    $('#priceTbl').html(r.prices.length?h:'<tr><td class="hint">沒有符合的價格。</td></tr>');});
}
$('#pSearch').on('click',loadPrices);
$('#pKw').on('keydown',function(e){if(e.which===13)loadPrices();});
function openPrice(kind,p){
  PR_KIND=kind;PR_EDIT=p?+p.price_id:0;PR_PART=p?+p.d_id:0;PR_MAKER=p?(p.maker_id_no||''):'';PR_BOM=p?(p.bom||''):'';PR_PROC=p?+p.process_no:0;
  $('#prTitle').text((p?'編輯':'新增')+(kind==='bom'?'製令價格':'報價詢價'));$('#prErr').text('');
  $('#prBomBox').toggle(kind==='bom');$('#prQuoteBox').toggle(kind==='quote');
  $('#prBomQ').val(PR_BOM);$('#prBomSel').text(PR_BOM?('已選：'+PR_BOM+(p?'　'+p.part_no+' '+(p.client_name||''):'')):'');$('#prBomList').empty();
  $('#prProcBox').html(PR_BOM?'<span class="pill">'+esc(p&&p.ProcessName?p.ProcessName:'製程 '+PR_PROC)+'</span> <span class="hint">（要換製程請重新選 BOM）</span>':'請先選擇 BOM，再點要報價的製程');
  $('#prPartQ').val(p&&kind==='quote'?p.part_no:'');$('#prPartSel').text(p&&kind==='quote'?('已選：'+p.part_no+'　'+(p.client_name||'')):'');$('#prPartList').empty();
  $('#prQty').val(p&&kind==='quote'?p.qty:'');
  $('#prMakerQ').val(p?(p.maker||''):'');$('#prMakerSel').text(p&&p.maker?'已選：'+p.maker:'');$('#prMakerList').empty();
  $('#prPrice').val(p?p.unit_price:'');$('#prNote').val(p?p.note:'');
  openM('prMask');
}
$('#pNewBom').on('click',function(){openPrice('bom',null);});
$('#pNewQuote').on('click',function(){openPrice('quote',null);});
$(document).on('click','.prEdit',function(){var p=window.__PRICES[+$(this).data('i')];openPrice(p.kind,p);});
/* BOM 搜尋 → 點選後列出該 BOM 的製程，點製程選定 */
var pbT=null;
$('#prBomQ').on('input',function(){
  PR_BOM='';PR_PROC=0;$('#prBomSel').text('');$('#prProcBox').text('請先選擇 BOM，再點要報價的製程');clearTimeout(pbT);var q=$(this).val();
  pbT=setTimeout(function(){
    if(!$.trim(q)){$('#prBomList').empty();return;}
    get({action:'bom_search',q:q},function(r){var h='';
      $.each(r.boms,function(i,b){h+='<div><a href="#" class="pbPick" data-bom="'+esc(b.bom)+'">'+esc(b.bom)+'</a> <span class="hint">'+esc(b.part_no)+'　'+esc(b.client)+'　數量 '+esc(b.sqty)+'</span></div>';});
      $('#prBomList').html(h||'<span class="hint">查無 BOM</span>');});
  },250);
});
$(document).on('click','.pbPick',function(e){
  e.preventDefault();PR_BOM=String($(this).data('bom'));$('#prBomQ').val(PR_BOM);$('#prBomSel').text('已選：'+PR_BOM);$('#prBomList').empty();
  get({action:'bom_procs',bom:PR_BOM},function(r){var h='';
    $.each(r.procs,function(i,c){if(c.state==='skip')return;h+='<span class="chip pbProc" data-no="'+c.process_no+'">'+esc(snL(c.bom_sn)+' '+c.name)+'</span>';});
    $('#prProcBox').html(h||'<span class="hint">這張 BOM 沒有製程</span>');});
});
$(document).on('click','.pbProc',function(){PR_PROC=+$(this).data('no');$('.pbProc').removeClass('on');$(this).addClass('on');});
var pqT=null;
$('#prPartQ').on('input',function(){
  PR_PART=0;$('#prPartSel').text('');clearTimeout(pqT);var q=$(this).val();
  pqT=setTimeout(function(){
    if(!$.trim(q)){$('#prPartList').empty();return;}
    get({action:'part_search',q:q},function(r){var h='';
      $.each(r.parts,function(i,x){h+='<div><a href="#" class="prPick" data-id="'+x.d_id+'" data-no="'+esc(x.part_no)+'" data-cl="'+esc(x.client)+'">'+esc(x.part_no)+'</a> <span class="hint">'+esc(x.Drawing_No||'')+'　'+esc(x.client)+'（主檔 #'+x.d_id+'）</span></div>';});
      $('#prPartList').html(h||'<span class="hint">查無料號</span>');});
  },250);
});
$(document).on('click','.prPick',function(e){
  e.preventDefault();PR_PART=+$(this).data('id');$('#prPartQ').val($(this).data('no'));
  $('#prPartSel').text('已選：'+$(this).data('no')+'　'+$(this).data('cl')+'（主檔 #'+PR_PART+'）');$('#prPartList').empty();
});
var pmT=null;
$('#prMakerQ').on('input',function(){
  PR_MAKER='';$('#prMakerSel').text('');clearTimeout(pmT);var q=$(this).val();
  pmT=setTimeout(function(){
    if(!$.trim(q)){$('#prMakerList').empty();return;}
    get({action:'makers',q:q},function(r){var h='';
      $.each(r.makers.slice(0,12),function(i,m){h+='<div><a href="#" class="pmPick" data-no="'+esc(m.maker_id_no)+'" data-nm="'+esc(m.maker_id)+'">'+esc(m.maker_id)+'</a> <span class="hint">'+esc(m.maker_id_no)+'　'+esc(m.items||'')+'</span></div>';});
      $('#prMakerList').html(h||'<span class="hint">查無廠商</span>');});
  },250);
});
$(document).on('click','.pmPick',function(e){
  e.preventDefault();PR_MAKER=String($(this).data('no'));$('#prMakerQ').val($(this).data('nm'));$('#prMakerSel').text('已選：'+$(this).data('nm'));$('#prMakerList').empty();
});
$('#prSave').on('click',function(){
  var price=num($('#prPrice').val());
  if(PR_KIND==='bom'){if(!PR_BOM){$('#prErr').text('請先選擇 BOM（從清單點選）');return;}if(!PR_PROC){$('#prErr').text('請點選要報價的製程');return;}}
  else{if(!PR_PART){$('#prErr').text('請從清單點選料號（不能只打字）');return;}if(num($('#prQty').val())<=0){$('#prErr').text('請輸入詢價數量');return;}}
  if(!PR_MAKER){$('#prErr').text('請從清單點選廠商');return;}
  if(price<=0){$('#prErr').text('單價必須大於 0');return;}
  post({action:'price_save',price_id:PR_EDIT,kind:PR_KIND,bom:PR_BOM,process_no:PR_PROC,d_id:PR_PART,qty:$('#prQty').val(),maker_id_no:PR_MAKER,unit_price:price,note:$('#prNote').val()},
    function(){$('#prMask').removeClass('on');loadPrices();});
});
$(document).on('click','.prVoid',function(){if(confirm('作廢這筆價格？（不會影響已發出的單據）'))post({action:'price_void',price_id:$(this).data('id')},loadPrices);});

/* ───── ⑤ 紀錄 ───── */
function loadRecs(){
  get({action:'slips',from:$('#rFrom').val(),to:$('#rTo').val(),kw:$('#rKw').val()},function(r){
    var h='<tr><th>單號</th><th>廠商</th><th>內容</th><th>發單人</th><th>發單日</th><th class="num">列印次數</th><th>最後列印</th><th></th></tr>';
    $.each(r.slips,function(i,s){h+='<tr class="slipRow" data-id="'+s.slip_id+'"><td><a href="#" class="slipOpen" title="點開看這張單的明細">▸ '+esc(s.slip_no)+'</a></td><td>'+esc(s.maker_id)+'</td><td>'+s.line_count+' 列／'+fmtQ(s.total_qty)+' 件</td><td>'+esc(s.issued_by_name)+'</td><td>'+esc(fd(s.issue_date))+'</td><td class="num">'+s.print_count+'</td><td>'+esc(s.last_printed_at||'尚未列印')+'</td>'
      +'<td>'+(META.perms.canIssue?'<button class="btn-o sm pr1" data-id="'+s.slip_id+'">'+(+s.print_count>0?'重印':'列印')+'</button>':'')+'</td></tr>';});
    $('#recTbl').html(r.slips.length?h:'<tr><td class="hint">沒有符合的單據</td></tr>');});
}
/* 點單號展開明細：欄位同列印版（項／BOM／料號／客戶／製程／數量／容器／單價／交期／備註） */
$(document).on('click','.slipOpen',function(e){
  e.preventDefault();var $tr=$(this).closest('tr'),id=$tr.data('id'),$nx=$tr.next('tr.slipDetail');
  if($nx.length){$nx.remove();$(this).text($(this).text().replace('▾','▸'));return;}
  var $a=$(this);$a.text($a.text().replace('▸','▾'));
  var $d=$('<tr class="slipDetail"><td colspan="8" class="hint">載入中…</td></tr>').insertAfter($tr);
  get({action:'slip_print',slip_id:id},function(r){
    var s=r.slip,h='<div style="padding:6px 8px;background:#FDF3E3;"><div class="hint" style="margin-bottom:4px;">廠商：<b>'+esc(s.maker_id)+'</b>　'+esc(s.maker_tel||'')+'　'+esc(s.maker_addr||'')+'　發單日 '+esc(fd(s.issue_date))+'</div>'
      +'<table class="od-tbl"><tr><th>項</th><th>客戶</th><th>BOM</th><th>料號</th><th>製程</th><th class="num">數量</th><th>容器</th><th class="num">單價</th><th>交期</th><th>備註</th></tr>';
    $.each(s.lines,function(i,l){h+='<tr><td>'+l.sort_no+'</td><td>'+esc(l.client_name||'')+'</td><td>'+esc(l.bom)+'</td><td>'+esc(l.part_no||'')+'</td><td>'+esc(l.process_name||'')+'</td>'
      +'<td class="num"><b>'+esc(fmtQ(l.qty))+'</b></td><td>'+esc(l.container||'')+'</td><td class="num">'+(l.unit_price?fmtP(l.unit_price):'')+'</td><td>'+esc(l.due_date?fd(l.due_date):'')+'</td><td>'+esc(l.remark||'')+'</td></tr>';});
    $d.find('td').removeClass('hint').html(h+'</table></div>');});
});
$('#btnRecs').on('click',loadRecs);
})();
<?php endif; ?>
</script>
</body>
</html>
