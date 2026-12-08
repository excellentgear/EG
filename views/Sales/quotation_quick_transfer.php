<?php
// quotation_quick_transfer.php — 報價單快速轉移頁（補建舊資料專用：快速設定製程/綁定料號ID/切換客戶，確認後批次轉入正式報價單）
session_start();
if (!isset($_SESSION['userName'])) { header("Location:../../index.php"); exit; }
include '../../src/common/DBConnection.php';
$conn = new DBConnection();
$pdo  = $conn->getPDO();
$uid  = intval($_SESSION['id'] ?? 0);

// 權限：沿用報價單管理頁的 module_code='quotation_list'，尚無任何權限記錄時視為全員開放（與 Quotation_API.php 既有慣例一致）
$canEdit = true;
try {
    $total = (int)$pdo->query("SELECT COUNT(*) FROM user_module_permissions WHERE module_code='quotation_list'")->fetchColumn();
    if ($total > 0) {
        $ck = $pdo->prepare("SELECT permission FROM user_module_permissions WHERE user_id=? AND module_code='quotation_list' LIMIT 1");
        $ck->execute([$uid]);
        $perm = (string)$ck->fetchColumn();
        $canEdit = (strpos($perm, 'A') !== false || strpos($perm, 'U') !== false);
    }
} catch (Exception $e) {}
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>報價單快速轉移</title>
    <link href="../../resource/css/bootstrap.css" rel="stylesheet">
    <link href="../../resource/css/font-awesome.css" rel="stylesheet">
    <link href="../../resource/css/nprogress.css" rel="stylesheet">
    <link href="../../resource/css/custom.css" rel="stylesheet">
    <style>
        #sidebar-menu { visibility: hidden; }
        .right_col .page-title { margin:8px 0 4px; overflow:hidden; clear:both; }
        .page-help-btn { height:30px; font-size:13px; padding:0 12px; border:1px solid #d98a33; border-radius:15px;
            background:#F0A24B; color:#fff; cursor:pointer; }
        .page-help-btn:hover { background:#d98a33; }
        @media print { .page-help-btn { display:none !important; } }
        .help-doc { font-size:13px; color:#5b3a1e; line-height:1.75; }
        .help-doc h4 { color:#8A5A2B; border-bottom:2px solid #F7E0BD; padding-bottom:3px; margin:14px 0 6px; font-size:15px; }
        .help-doc h4:first-child { margin-top:0; }
        .help-doc b { color:#8A5A2B; }
        .help-doc ul { margin:4px 0 8px; padding-left:20px; }
        .help-doc li { margin:2px 0; }
        .help-doc .tip { background:#FFF7E8; border:1px dashed #F0A24B; border-radius:6px; padding:6px 10px; margin:6px 0; }

        .va-mask { display:none; position:fixed; inset:0; background:rgba(60,40,20,.45); z-index:1050; }
        /* 標籤挑選是「從另一個跳窗裡再開一層」的（快速套用／偵測結果改標籤），
           跟其他跳窗同一個 z-index 就會被蓋在後面看不到 */
        #tagPickMask { z-index:1080; }
        /* 快速綁定料號ID 是「從搜尋修改跳窗裡再開一層」的，跟其他跳窗同一層就會被蓋在後面看不到 */
        #quickBindPartMask { z-index:1090; }
        .qs-searchbar { display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:10px; }
        .qs-hit { display:flex; align-items:center; gap:10px; flex-wrap:wrap; padding:6px 10px; border:1px solid #EADFC8;
            border-radius:6px; margin-bottom:5px; background:#fff; cursor:pointer; font-size:12px; }
        .qs-hit:hover { background:#FBF6EC; }
        .qs-hit.on { background:#F7E0BD; border-color:#F0A24B; }
        .qs-hit .qno { font-weight:700; color:#5b3a1e; }
        .qs-head { background:#FBF6EC; border:1px solid #E4C293; border-radius:6px; padding:8px 10px; margin:8px 0;
            display:flex; align-items:center; gap:12px; flex-wrap:wrap; font-size:12px; color:#5b3a1e; }
        .qs-head .qno { font-size:15px; font-weight:700; }
        .qs-tip { background:#FFF7E8; border:1px dashed #F0A24B; border-radius:6px; padding:6px 10px; margin-bottom:8px;
            font-size:11px; color:#6B471A; }
        table.qs-item-table { width:100%; border-collapse:collapse; font-size:12px; }
        table.qs-item-table th { background:#F7F4EE; color:#5b3a1e; padding:5px 6px; border-bottom:2px solid #E4C293; text-align:left; }
        table.qs-item-table td { padding:5px 6px; border-bottom:1px solid #F0E6D6; vertical-align:top; }
        .qs-partno-in { width:100%; max-width:190px; }
        .qs-partno-in.dirty { border-color:#F0A24B; background:#FFFDF6; }
        .qs-qty-wrap { display:flex; gap:4px; align-items:center; }
        .qs-qty-in { width:82px; text-align:right; }
        .qs-unit-in { width:74px; padding-left:4px; padding-right:4px; }
        .qs-qty-in.dirty, .qs-unit-in.dirty { border-color:#F0A24B; background:#FFFDF6; }
        .qs-qty-in[disabled] { background:#F2EDE4; color:#8a7a63; }
        .qs-batch { display:flex; align-items:center; gap:8px; flex-wrap:wrap; background:#FBF6EC; border:1px solid #E4C293;
                    border-radius:6px; padding:6px 10px; margin-bottom:8px; font-size:12px; }
        .qs-batch input[type=number] { width:90px; display:inline-block; }
        .qs-batch select { width:110px; display:inline-block; }
        .qs-batch .qs-batch-hint { flex-basis:100%; color:#8a5a2b; font-size:11px; }
        .qs-batch .qs-batch-res { color:#5b3a1e; }
        table.qs-item-table td.qs-chk-cell, table.qs-item-table th.qs-chk-cell { text-align:center; }
        .qs-err { color:#DD5138; font-size:11px; margin-top:2px; }
        .qs-warn { color:#a2703a; font-size:11px; margin-top:2px; }
        /* 改成階梯數量計價：從搜尋修改跳窗裡再開一層，同一層會被蓋在後面看不到 */
        #qsTierMask { z-index:1095; }
        table.qs-tier-table { width:100%; border-collapse:collapse; font-size:12px; }
        table.qs-tier-table th { background:#F7F4EE; color:#5b3a1e; padding:5px 6px; border-bottom:2px solid #E4C293;
            text-align:left; white-space:nowrap; }
        table.qs-tier-table td { padding:4px 6px; border-bottom:1px solid #F0E6D6; vertical-align:middle; }
        table.qs-tier-table input { height:26px; padding:2px 5px; font-size:12px; }
        table.qs-tier-table input.bad { border-color:#DD5138; background:#FFF6F3; }
        .qs-tier-qty { width:92px; text-align:right; }
        .qs-tier-price { width:100px; text-align:right; }
        .qs-tier-sub { color:#5b3a1e; white-space:nowrap; }
        .qs-tier-src { font-size:11px; color:#8a7a63; }
        .qs-tier-sum { background:#FBF6EC; border:1px solid #E4C293; border-radius:6px; padding:6px 10px;
            margin-top:8px; font-size:12px; color:#5b3a1e; }
        .qs-tier-drop { background:#FFF7E8; border:1px dashed #F0A24B; border-radius:6px; padding:6px 10px;
            margin-top:8px; font-size:11px; color:#6B471A; }
        .qs-tier-drop b { color:#8A5A2B; }
        /* 表格裡的小籤一定要自己指定 line-height（Gentelella 全站 td span{line-height:28px}） */
        .qs-tier-keep { font-size:11px; line-height:16px; display:inline-block; }
        /* 「套用到這裡為止」的指定模式：滑到哪一組/哪一列就標出來，點下去＝以那裡為界 */
        .pick-mode .kw-group-head, #qaRows.pick-mode tr { cursor:crosshair; }
        .pick-mode .kw-group-head:hover { background:#F7E0BD; box-shadow:inset 0 -3px 0 #DD5138; }
        /* 拖曳把手：從這裡拖到右側面板；拖列的其他地方＝框選勾選 */
        .kw-grip { cursor:grab; color:#a2703a; margin-right:5px; user-select:none; font-size:13px; }
        .kw-grip:active { cursor:grabbing; }
        #kwSidePanel.drop-hint { outline:2px dashed #E4C293; outline-offset:-4px; }
        #kwSidePanel.on-drop { outline:3px dashed #DD5138; outline-offset:-4px; background:#FFF7EC; }
        table.kw-item-table tr.drag-on td, #qaRows tr.drag-on td { background:#F7E0BD; }
        .pick-mode table.kw-item-table tr { cursor:crosshair; }
        .pick-mode table.kw-item-table tr:hover td { background:#F7E0BD; box-shadow:inset 0 -3px 0 #DD5138; }
        #qaRows.pick-mode tr:hover td { background:#F7E0BD; box-shadow:inset 0 -3px 0 #DD5138; }
        .pick-hint { background:#DD5138; color:#fff; font-size:12px; padding:4px 8px; border-radius:4px; margin-bottom:6px; }
        /* 批次標籤面板：貼在畫面右緣、蓋在跳窗之上但在標籤挑選跳窗之下 */
        #kwSidePanel { position:fixed; top:0; right:0; bottom:0; width:330px; background:#fff; z-index:1070;
            box-shadow:-4px 0 18px rgba(0,0,0,.25); display:none; flex-direction:column; }
        #kwSidePanel.on { display:flex; }
        #kwSidePanel .sp-head { padding:8px 10px; background:#FBF6EC; border-bottom:1px solid #E4C293; font-weight:700; color:#5b3a1e;
            display:flex; align-items:center; gap:6px; }
        #kwSidePanel .sp-body { flex:1; overflow:auto; padding:8px 10px; }
        #kwSidePanel .sp-slot { border:1px solid #E4C293; border-radius:6px; padding:6px 8px; margin-bottom:8px; background:#fff; }
        #kwSidePanel .sp-slot.on-drop { border-color:#DD5138; border-style:dashed; background:#FFF7EC; }
        #kwSidePanel .sp-slot h5 { margin:0 0 4px; font-size:12px; font-weight:700; color:#5b3a1e; }
        #kwSidePanel .sp-list { max-height:150px; overflow:auto; border:1px dashed #EADFC8; border-radius:4px; padding:3px 5px; font-size:11px; margin:5px 0; }
        #kwSidePanel .sp-list .x { color:#DD5138; cursor:pointer; margin-left:4px; }
        #kwSidePanel .sp-empty { color:#999; }
        .va-modal { background:#fff; border-radius:8px; max-width:560px; margin:36px auto; box-shadow:0 5px 25px rgba(0,0,0,.3);
            max-height:88vh; display:flex; flex-direction:column; }
        .va-modal.wide { max-width:860px; }
        .va-modal .m-head { background:#F7E0BD; color:#5b3a1e; font-weight:bold; padding:10px 15px; border-radius:8px 8px 0 0;
            display:flex; justify-content:space-between; align-items:center; }
        .va-modal .m-head .m-close { cursor:pointer; color:#b5762a; }
        .va-modal .m-body { padding:15px; overflow-y:auto; }
        .va-modal .m-foot { padding:10px 15px; border-top:1px solid #EADFC8; text-align:right; }

        .qt-stats { display:flex; gap:10px; margin-bottom:10px; flex-wrap:wrap; }
        .qt-stat-chip { background:#FFF7E8; border:1px solid #F0A24B; border-radius:6px; padding:6px 12px; font-size:12px; color:#6B471A; }
        .qt-stat-chip b { font-size:15px; }
        .qt-badge { display:inline-block; font-size:11px; padding:1px 7px; border-radius:10px; margin-right:3px; }
        .qt-badge.ok   { background:#E4F3E4; color:#2e7d32; }
        .qt-badge.warn { background:#FDEBD3; color:#a2703a; }
        .qt-badge.note { background:#8a5a2b; color:#fff; }
        .qt-bar { display:flex; align-items:center; flex-wrap:wrap; gap:8px; font-size:12px; margin-bottom:8px; }
        .qt-bar label { margin:0; font-weight:400; display:inline-flex; align-items:center; gap:4px; }
        .qt-bar-label { display:inline-block; min-width:34px; color:#8a5a2b; font-weight:700; }
        .qt-bar-sep { display:inline-block; width:1px; height:20px; background:#EADFC8; }
        .qt-note-only { background:#FBF3E6; border:1px dashed #E4C293; border-radius:6px; padding:4px 8px; color:#5b3a1e; }
        .qt-proc-done { background:#F7F4EE; border:1px solid #EADFC8; border-radius:6px; padding:4px 8px; }
        .qt-proc-chip.done { background:#EDE4D4; color:#6B471A; }

        /* 關鍵字自動偵測：依建議標籤組合分組確認 */
        .kw-group { border:1px solid #EADFC8; border-radius:6px; margin-bottom:8px; background:#fff; }
        .kw-group-head { display:flex; align-items:center; gap:8px; flex-wrap:wrap; padding:6px 10px; background:#FBF6EC; cursor:pointer; }
        .kw-group-head .kw-label { font-weight:700; color:#5b3a1e; }
        .kw-group-head .kw-rules { font-size:11px; color:#a2703a; }
        /* 多條規則同時命中同一筆規格時的候選方案：系統只標「建議」，一律由使用者自己選 */
        .kw-opts { border-top:1px dashed #EADFC8; background:#FFFDF8; padding:5px 10px 6px; }
        .kw-opts .kw-opts-hd { font-size:11px; color:#a2703a; margin-bottom:3px; }
        .kw-opts label.kw-opt { display:block; font-weight:400; font-size:12px; margin:0; padding:2px 4px; border-radius:4px; cursor:pointer; }
        .kw-opts label.kw-opt:hover { background:#F7E8D2; }
        .kw-opts label.kw-opt.on { background:#F7E0BD; }
        .kw-opts label.kw-opt b { color:#5b3a1e; }
        .kw-opts label.kw-opt .d { color:#8a5a2b; font-size:11px; }
        .kw-group-body { display:none; max-height:280px; overflow:auto; padding:4px 10px 8px; }
        .kw-group.open .kw-group-body { display:block; }
        table.kw-item-table { width:100%; border-collapse:collapse; font-size:12px; }
        table.kw-item-table td { padding:3px 5px; border-bottom:1px dashed #eee; }
        .kw-rule-row td { padding:4px 6px; border-bottom:1px solid #f0e6d6; font-size:12px; vertical-align:top; }
        .kw-cust-box { max-height:150px; overflow:auto; border:1px solid #E4C293; border-radius:4px; padding:4px 6px; font-size:12px; }
        .kw-err { color:#DD5138; font-size:11px; }
        .qt-row-chk:disabled { opacity:.35; cursor:not-allowed; }

        .qt-card { background:#fff; border:1px solid #EADFC8; border-radius:8px; margin-bottom:12px; overflow:hidden; }
        .qt-card-head { display:flex; align-items:center; flex-wrap:wrap; gap:10px; background:#FBF6EC; padding:8px 12px; border-bottom:1px solid #EADFC8; font-size:13px; }
        .qt-card-head .qno { font-weight:700; color:#5b3a1e; }
        .qt-card-body { padding:8px 12px; }

        table.qt-item-table { width:100%; border-collapse:collapse; font-size:12px; }
        table.qt-item-table th { text-align:left; color:#8a5a2b; padding:4px 6px; border-bottom:1px solid #E4C293; }
        table.qt-item-table td { padding:5px 6px; border-bottom:1px dashed #e9dcc4; vertical-align:top; }
        /* 料號＝可點開圖面查閱（views/pm/part_viewer.php）；用底線＋圖示標示，不要只靠顏色（ai-rules/10）*/
        a.qt-part-link { color:#8a5a2b; text-decoration:underline; text-underline-offset:2px; cursor:pointer; }
        a.qt-part-link:hover { color:#DD5138; background:#F7E0BD; }
        a.qt-part-link i { font-size:11px; opacity:.65; }

        .qt-proc-l1 button, .qt-proc-l2 button { font-size:11px; padding:1px 8px; margin:1px 2px 1px 0; border-radius:10px;
            border:1px solid #E4C293; background:#fff; color:#8a5a2b; cursor:pointer; }
        .qt-proc-l1 button.active { background:#E4C293; color:#4E2C0B; font-weight:700; }
        .qt-proc-l2 button.active { background:#8a5a2b; color:#fff; border-color:#8a5a2b; }
        .qt-proc-chips { margin-top:2px; }
        .qt-proc-chip { display:inline-block; background:#E4C293; color:#4E2C0B; font-size:11px; padding:1px 6px; border-radius:8px; margin:1px; }
        .qt-proc-chip .x { cursor:pointer; margin-left:3px; color:#8a5a2b; }

        .qt-search-box { position:relative; }
        .qt-search-results { position:absolute; z-index:20; background:#fff; border:1px solid #E4C293; border-radius:4px;
            max-height:220px; overflow-y:auto; width:280px; box-shadow:0 3px 12px rgba(0,0,0,.15); display:none; }
        .qt-search-results div.qt-sr-item { padding:5px 8px; font-size:12px; cursor:pointer; border-bottom:1px solid #f4ecd9; }
        .qt-search-results div.qt-sr-item:hover { background:#FFF7E8; }
        .qt-search-results .qt-sr-new { padding:6px 8px; font-size:12px; color:#2e7d32; cursor:pointer; background:#F3FAF3; }
        .qt-search-results .qt-sr-new:hover { background:#E4F3E4; }

        .qt-quickform { border:1px dashed #E4C293; border-radius:4px; padding:6px; margin-top:4px; background:#FFFBF3; }
        .qt-quickform input { font-size:11px; margin-bottom:3px; }

        .qt-pagination { margin-top:10px; text-align:right; }
        .qt-pagination button { margin-left:4px; }

        .qt-scroll-top { position:fixed; bottom:20px; right:20px; width:46px; height:46px; background:#F0A24B;
            color:#fff; border:none; border-radius:50%; text-align:center; line-height:46px; cursor:pointer;
            font-size:18px; box-shadow:0 4px 8px rgba(0,0,0,.25); transition:background .2s; z-index:1000; display:none; }
        .qt-scroll-top:hover { background:#d98a33; }
        @media print { .qt-scroll-top { display:none !important; } }
    </style>
</head>
<body class="nav-sm">
<button class="qt-scroll-top" id="qtScrollTop" onclick="window.scrollTo({top:0,behavior:'smooth'})" title="回頂端"><i class="fa fa-arrow-up"></i></button>
<div class="container body">
    <div class="main_container">
        <?php include '../partPage/sideAndTopBarMenu.html' ?>
        <div class="right_col" role="main">
            <div class="page-title" style="display:flex;align-items:center;">
                <div class="title_left"><h3>報價單快速轉移 <small>補建舊資料：設定製程／綁定料號ID／切換客戶，確認後轉入正式</small></h3></div>
                <button id="btnPageHelp" class="page-help-btn" style="margin-left:auto;"><i class="fa fa-question-circle"></i> 使用說明</button>
            </div>
            <div class="clearfix"></div>

            <div class="qt-stats" id="qtStats"></div>
            <!-- 上排＝篩選條件、下排＝動作按鈕：兩種東西混在一排時很難找（使用者回報排得很亂） -->
            <div class="qt-bar">
                <span class="qt-bar-label">篩選</span>
                <label>年份
                    <select id="qtYearFilter" class="form-control input-sm" style="display:inline-block;width:150px;"><option value="">全部</option></select>
                </label>
                <label>客戶
                    <select id="qtCustFilter" class="form-control input-sm" style="display:inline-block;width:240px;"
                            data-eg-filter="輸入客戶編號或名稱篩選…"><option value="">全部客戶</option></select>
                </label>
                <label><input type="checkbox" id="qtOnlyUnbound"> 只看未綁定料號ID的項目</label>
                <span class="qt-bar-sep"></span>
                <label><input type="checkbox" id="qtCheckAll"> 全選本頁</label>
                <span id="qtSelCount" style="color:#888;"></span>
            </div>
            <div class="qt-bar">
                <span class="qt-bar-label">動作</span>
                <button class="btn btn-warning btn-sm" id="btnBatchConfirm" <?= $canEdit ? '' : 'disabled' ?>>
                    <i class="fa fa-check"></i> 批次轉入正式報價單
                </button>
                <?php if ($canEdit): ?>
                <button class="btn btn-success btn-sm" id="btnTransferReady"
                        title="把目前篩選範圍內「料號ID與製程都已補齊」的報價單全部轉入正式報價單">
                    <i class="fa fa-check-square-o"></i> 一鍵轉入已補齊 <span id="qtReadyCnt">(0)</span>
                </button>
                <!-- 只有「篩選範圍外還有可轉的」時才出現：兩顆數字一樣的按鈕並排會被當成重複功能。
                     為什麼需要它：年份預設是最新一年，其他年份剩下的零星幾張補齊後在畫面上完全看不出來，
                     按左邊那顆永遠轉不到，會被無聲留在這一頁。 -->
                <button class="btn btn-default btn-sm" id="btnTransferReadyAll" style="display:none;border-color:#5cb85c;color:#3d8b3d;"
                        title="不受年份／客戶篩選影響，把目前尚待確認的報價單中「料號ID與製程都已補齊」的全部一次轉入正式報價單">
                    <i class="fa fa-check-square"></i> 轉入全部已補齊 <span class="cnt">(0)</span>
                </button>
                <button class="btn btn-default btn-sm" id="btnTransferNoProc" style="border-color:#d9822b;color:#a85a14;"
                        title="不管製程標籤有沒有設定，把目前所有「料號ID已綁齊」的待確認報價單全部轉入正式報價單">
                    <i class="fa fa-share"></i> 全部轉入（不套用製程標籤） <span class="cnt">(0)</span>
                </button>
                <span class="qt-bar-sep"></span>
                <!-- 只有真的存在「有客戶名稱但沒有客戶代碼」的單時才出現。放在建立料號按鈕前面，
                     因為它是那顆的前置條件：沒有客戶代碼就會被整張跳過並回報「尚未設定客戶」。 -->
                <button class="btn btn-default btn-sm" id="btnClientMap" style="display:none;border-color:#DD5138;color:#DD5138;"
                        title="ERP 匯入的舊報價單只有客戶名稱、沒有客戶代碼，會讓「一鍵建立並綁定料號」整張跳過；這裡可以一次對應到客戶主檔">
                    <i class="fa fa-exclamation-triangle"></i> 對應客戶主檔 <span class="cnt">(0)</span>
                </button>
                <button class="btn btn-success btn-sm" id="btnBatchAutoBind"
                        title="把目前年份篩選範圍內、所有還沒綁完料號ID的報價單一次處理完">
                    <i class="fa fa-magic"></i> 一鍵建立並綁定料號（全部）
                </button>
                <button class="btn btn-default btn-sm" id="btnBulkProc"
                        title="把同一組製程一次套用到目前篩選範圍內的項目">
                    <i class="fa fa-tags"></i> 批次設定製程
                </button>
                <button class="btn btn-warning btn-sm" id="btnKwScan"
                        title="依規格文字的關鍵字規則，一次建議整批項目的製程標籤，再由您分組確認">
                    <i class="fa fa-search"></i> 關鍵字自動偵測製程
                </button>
                <button class="btn btn-default btn-sm" id="btnQuickApply"
                        title="臨時關鍵字：不必存成規則，掃出來後多選，直接增加或移除製程標籤">
                    <i class="fa fa-bolt"></i> 快速套用
                </button>
                <button class="btn btn-default btn-sm" id="btnKwRules" title="設定關鍵字規則">
                    <i class="fa fa-cog"></i> 規則設定
                </button>
                <?php endif; ?>
                <?php if (!$canEdit): ?>
                    <span style="color:#c0392b;">您沒有編輯權限，僅供檢視</span>
                <?php endif; ?>
            </div>
            <!-- 依報價單號搜尋：本頁其他功能都只作用於「尚待確認」的匯入單，
                 這一列是唯一能碰到「已經轉成正式」報價單的入口（只開放料號／料號ID／製程標籤／數量與數量單位） -->
            <div class="qt-bar">
                <span class="qt-bar-label">搜尋</span>
                <input type="text" id="qtQnoSearch" class="form-control input-sm" style="width:200px;display:inline-block;"
                       maxlength="30" placeholder="報價單號（可只打一段）">
                <button class="btn btn-default btn-sm" id="btnQnoSearch" style="border-color:#8a5a2b;color:#8a5a2b;"
                        title="依報價單號搜尋（含已轉成正式的報價單），可修改料號、綁定的料號ID、製程標籤與數量／數量單位">
                    <i class="fa fa-search"></i> 依單號搜尋修改（含已轉正式）
                </button>
                <span style="color:#a2703a;font-size:11px;">匯入的舊單轉正式之後才發現料號打錯、綁錯料號ID、製程標籤點錯、數量或單位不對時，在這裡改</span>
            </div>

            <div id="qtCards"></div>
            <div class="qt-pagination" id="qtPagination"></div>

            <?php include '../partPage/footer.html' ?>
        </div>
    </div>
</div>

<!-- 使用說明 -->
<div class="va-mask" id="helpUseMask"><div class="va-modal wide">
    <div class="m-head"><span><i class="fa fa-question-circle"></i> 報價單快速轉移 使用說明</span><span class="m-close" onclick="closeMask('helpUseMask')">✕</span></div>
    <div class="m-body help-doc">
        <h4>功能說明</h4>
        <p>用於補建舊報價單資料（例如 ERP 直接匯入的歷史報價單）。這類資料匯入時只有料號/數量/單價，<b>沒有製程分類、沒有綁定正式的料號ID(d_setting)</b>，客戶代碼也可能因年代久遠而與現行代碼不同。本頁讓您逐張快速補齊這些資訊，確認後再轉入正式報價單清單。</p>
        <h4>操作步驟</h4>
        <ul>
            <li>清單只列出「尚待確認」的報價單，確認轉入後就會從本頁消失（不會刪除，只是不再顯示於此）。每張報價單的所有料號明細直接顯示，不需點開。</li>
            <li><b>設定製程</b>：跟報價單管理頁一樣的製程標籤（先選大類再選子標籤，可複選），點一下即存檔。<b>有些標籤（例如磨銳、鍍TIN、熱處理、刀具類）本身沒有對應到 ERP 的製程代號</b>，只要點了標籤就算已設定製程，一樣可以轉入正式報價單。</li>
            <li><b>綁定料號ID</b>：在「料號ID綁定」欄搜尋料號關鍵字，點選正確的項目即可綁定；<b>找不到就直接在搜尋結果下方按「＋新增料號」</b>快速建立並自動綁定。</li>
            <li><b>點料號看圖面</b>：明細裡的<b>料號</b>本身是連結（有底線＋小圖示），點下去會另開<b>料號圖面查閱</b>視窗（與生管、線上檢驗、個人工作紀錄點料號開的是同一頁），可以看該料號的圖面、ERP／資材報告與料號附件——補製程時想確認「這到底是什麼東西」不必再切到別的頁面去查。已經綁好料號ID的會直接鎖定那一筆主檔；還沒綁定的只用料號文字去找，同名多筆時由該頁上方的切換器選。<b>關鍵字自動偵測</b>的確認清單裡點料號也一樣。</li>
            <li><b>對應客戶主檔</b>（工具列紅色按鈕，有需要時才出現）：ERP 匯入的舊報價單只寫了<b>客戶名稱（全名）</b>、沒有<b>客戶代碼</b>。畫面上看得到客戶所以看起來完全正常，但「一鍵建立並綁定料號」需要客戶代碼才能建料號，會<b>整張跳過並回報「只有客戶名稱、沒有客戶代碼」</b>。<b>特別注意：在客戶主檔補建客戶並不會回頭補這一欄</b>，一定要在這裡（或逐張用「切換」）對應一次。跳窗依<b>客戶名稱</b>分組（一個名稱一次對應，涵蓋該名稱底下所有待確認的單），系統會給建議與理由（全名完全相同／簡稱完全相同／名稱含主檔簡稱…），<b>只建議、絕不自動對應</b>——「泓創綠能」與「泓創綠能科技」有可能是兩家；主檔有兩家一樣像時一律留空讓您自己挑。主檔裡沒有的客戶會標紅字「主檔沒有這家」，請先到<b>主檔管理</b>建立，再回來按「重新偵測」。套用只會補「本來就沒有客戶代碼」的單，已設好的不會被改動。</li>
            <li><b>切換客戶</b>：點客戶欄位旁的「切換」，搜尋並選擇正確的客戶；找不到一樣可以「＋新建客戶」；跳窗內按 <b>Enter</b> 等同直接送出（唯一符合的搜尋結果或已填妥的新建表單）。</li>
            <li>補齊後，可以用每張報價單右上角的「轉正式報價單」單張轉入，或勾選多張後用上方「批次轉入正式報價單」一次轉入。<b>料號ID或製程沒有全部補齊的報價單，按鈕與勾選框會是反灰的</b>，滑鼠移上去會說明還缺什麼、缺幾筆。</li>
            <li>清單右上角可篩選<b>年份</b>（<b>預設顯示最新年份</b>，可切到其他年份或「全部」）與<b>客戶</b>（下拉可直接打字，客戶編號或名稱都找得到，選項後面是該客戶還有幾張待確認）；報價單依日期新到舊排序。</li>
            <li><b>只看未綁定料號ID的項目</b>：勾起來之後清單只留還沒綁完料號的報價單，而且卡片裡也只列出還沒綁的那幾列，可以直接一列一列按「快速綁定」，不用在整張單裡找。</li>
            <li><b>批次設定製程</b>：先用上面的客戶／年份篩到一批（同一個客戶的單製程多半相同），再按「批次設定製程」選好標籤一次套用。套用範圍可選<b>目前篩選的全部報價單</b>（預設，會跨頁）或<b>只有目前這一頁</b>（想先套一頁確認結果再放大範圍時用）；套用對象可選<b>只套用到還沒設定製程的項目</b>（預設）或<b>全部項目</b>（會覆蓋原本設定）。跳窗上的「預計影響 N 筆」會依這兩個選擇即時重算。</li>
            <li><b>關鍵字自動偵測製程</b>（最快的補法）：先按「規則設定」訂好規則——規則只比對<b>規格</b>文字，「包含」用逗號連接＝這些字<b>全部都要有</b>（想表達「這個或那個」請在同一個關鍵字裡用 <code>|</code>，例 <code>冶具|治具</code>）、「不包含」用逗號連接＝<b>任何一個出現就不算命中</b>；可指定<b>只適用某幾個客戶</b>（多選，任一符合即可），不指定＝通用規則。第一次可按「載入建議規則範本」一次建好一組常見規則再自行增修。設好後按「關鍵字自動偵測製程」，系統把命中的項目<b>依建議的標籤組合分組</b>（顯示筆數與命中的規則），整組一次確認、也可以展開逐筆取消個別項目，按「套用已勾選的項目」才會真的寫進去——<b>系統只建議，絕不自動套用</b>。</li>
            <li><b>一筆規格同時命中多條規則時，由您選要帶哪一組</b>：例如規格「DP10T78PA14.5滾刀」會同時被「刀具-滾齒刀」（命中<b>滾刀</b>）和「粗滾」（包含關鍵字裡有單字<b>滾</b>）命中，兩條要帶的標籤不一樣。這種情況該組底下會列出<b>候選</b>（只用A／只用B／全部都要），每個候選都寫明「這條規則命中的是哪個字」，<b>選了哪一個就套用哪一個</b>。系統只把比較精確的那個<b>預選</b>起來並標「建議」——判斷方式是<b>短關鍵字被長關鍵字包住就讓位</b>（「滾」包在「滾刀」裡面）。若各條規則要帶的標籤本來就相同（例「代料成品」與「料到成品」都帶全製），就不算分歧、不會拿來打擾您。看到某條規則老是把不相干的項目撈進來，通常是它的「包含」關鍵字太短，到「規則設定」把該字拿掉、或在「不包含」補上排除字即可。</li>
            <li><b>直接改這一組的標籤</b>：偵測結果每一組標題右邊有「<b>改標籤</b>」，可以直接挑要帶入的製程標籤，不必回去改規則再重新掃一次。改過的組會標<b>「自訂」</b>徽章，套用時就以您選的為準；<b>不會動到規則本身</b>，下次偵測仍照規則走。</li>
            <li><b>快速套用</b>（工具列，臨時關鍵字）：臨時想到一組關鍵字時用這裡，<b>不必取規則名稱、不會存進規則表</b>。填「包含」「不包含」、選好要套用的標籤、按<b>掃描</b>，命中的項目會逐筆列出來（含<b>每一筆目前的製程標籤</b>，料號一樣可以點開圖面），預設全部勾選，可以「全部取消／反向勾選」，也可以<b>按住 Shift 點第二個勾選框連續選取一整段</b>。最後決定動作：<b>增加</b>（保留原有的）、<b>移除</b>（只拿掉這幾個、其餘保留）、<b>取代</b>（整組換成您選的，<b>原有的標籤會被清掉</b>）。「對象」可限定<b>只要還沒設定製程的</b>或<b>只要已經設定過的</b>。<br>
            <b>依「目前的製程標籤」篩選</b>（跟上面「要套用的標籤」是兩回事）：<b>包含</b>＝至少含有選的那幾個、可以還有別的；<b>絕對相同</b>＝標籤組合完全一樣，不能多也不能少（不管順序）。<b>有設標籤篩選時「包含」關鍵字可以留空</b>，例如「把所有『粗滾＋齒研』的項目移除齒研」就只要設絕對相同再選移除即可。關鍵字與標籤篩選同時設＝兩個條件都要成立；兩個都空會被擋下（那等於全部項目，不是篩選）。<br><b>套用之後「包含／不包含」與已選標籤都會自動清空</b>（掃描結果一併清掉），避免接著又按一次套用、用的卻是上一批的條件；要繼續處理剩下的請重新輸入關鍵字再按「掃描」。<br>三種動作的差別：<b>取代</b>＝與偵測跳窗按「套用」同一個行為（整組換掉）；<b>增加</b>不會刪掉原本的製程對照（舊資料有「有製程卻沒有標籤紀錄」的情況，整組重建會把原本的製程默默清掉）；<b>移除</b>會依剩下的標籤重建，所以只作用在「真的有標籤紀錄」的項目，其餘會略過並在結果告訴您幾筆沒動到。</li>
            <li><b>偵測結果預設一筆都不勾</b>（避免誤按整批套用出去）：要整批確認請按「全部勾選」，或用下面的「套用到這裡為止」逐段推進。</li>
            <li><b>套用到這裡為止</b>（資料很多時用）：按下之後進入<b>指定模式</b>，點<b>分組列</b>＝套用到那一組的最後一筆為止、<b>展開後點裡面的某一列</b>＝套用到那一筆為止；只有該位置<b>以上而且有勾選</b>的項目會被套用，後面的原封不動。確認到哪裡就套用到哪裡，不必一次全部押上去。「快速套用」也有同一顆。</li>
            <li><b>批次標籤面板</b>（偵測跳窗工具列）：開在畫面右緣，<b>分成上下兩組</b>，可以一次擺好兩批不同的標籤再各自套用（現場常是「這幾筆齒研、那幾筆滾齒」）。把左邊每一列最右邊的 <b>&#9776;</b> 拖進任一組即可，<b>拖進來的項目會從左邊清單移走</b>（避免同一筆重複處理），按項目後面的 <b>×</b> 可原樣放回原本那一組。每一組各自選標籤（可連續多選）、各自有「改用增加」（保留原有標籤）與「套用這一組」。拖曳時面板會自動打開。<br><b>套用之後那一組的項目與已選標籤都會自動清空</b>，避免下一批拖進來時沿用上一批的標籤而套錯（「改用增加」的勾選會保留）。</li>
            <li><b>選取手勢</b>：<b>按著列往下拖</b>＝一次框選一整段（跟 Excel 一樣，從已勾選的列起拖就是反過來取消）；<b>Shift</b> 點第二個勾選框＝連續選取整段；勾選框在每一列<b>最右邊</b>。點料號連結與勾選框本身不會被框選攔走。</li>
            <li><b>勾選欄在每一列的最右邊</b>：判斷要不要選是看右邊的「目前製程標籤」，勾選框放右邊不用來回看。</li>
            <li><b>全部年份掃描</b>：「關鍵字自動偵測製程」與「快速套用」的範圍都可以選<b>全部年份</b>——<b>完全不套用上方的年份／客戶篩選</b>，一次掃過所有尚待確認的報價單（資料量大，會跑幾秒）。年份預設只顯示最新一年，不用這個選項的話舊年份零星幾筆很容易一直被漏掉。</li>
            <li><b>帶入備註</b>：有些規格（例如「半月型六角口模 線割對半」）根本沒有對應的製程標籤，這時按製程欄的「帶入備註」，規格文字會帶進<b>整張報價單的備註欄</b>（自動維護的【規格備註】區塊，您自己寫的備註不會被動到），該列直接顯示為「備註」，<b>也算補齊了製程</b>可以轉入正式報價單；按「取消，改設定製程」即還原，備註那一行會自動消失。規則裡也可以勾「帶入備註」，讓某類關鍵字整批走這條路。</li>
            <li><b>已經設定好製程的列會反灰顯示「已確認」</b>，要按該列的「修改」才會變回可點選的標籤選擇器——避免把已經確認過的列誤當成還沒處理的又重新確認一次。<b>正在編輯的那一列不會中途被鎖回去</b>：只要您動過（點標籤或移除標籤），它就保持可編輯到清單下次重新載入為止，可以連續點好幾個標籤、也可以把標籤一個一個拿掉。套用自動偵測的建議之後，畫面是<b>就地更新</b>（跳窗留著、捲動位置不動），可以接著確認下一組。</li>
            <li><b>一鍵轉入已補齊</b>：依標籤分組確認之後，您不會知道哪幾張整張都補完了——按鈕上的數字就是目前篩選範圍內<b>料號ID與製程都補齊</b>的張數，按下去一次全部轉入正式報價單（<b>是整個篩選範圍、會跨頁，不是只有本頁</b>；「全選本頁＋批次轉入」才是只作用在這一頁）。</li>
            <li><b>轉入全部已補齊</b>：<b>不受年份／客戶篩選影響</b>，把目前尚待確認的報價單中所有已補齊的一次轉完。<b>只有在「篩選範圍外還有已補齊的單」時才會出現這顆</b>（兩顆數字一樣時沒有意義）——年份預設是最新一年，其他年份零星補齊的幾張在畫面上完全看不出來，只按左邊那顆會被無聲留在本頁。左邊那顆的確認視窗也會告訴您範圍外還剩幾張。</li>
            <li><b>分頁</b>可直接跳到<b>第一頁／最後一頁</b>；清單只要重畫（轉入、套用、換頁、改篩選），「全選本頁」的勾一律清空，避免誤以為還有選著的報價單。</li>
            <li><b>轉入正式之後不會跳回第一頁</b>：轉走的那幾張直接從清單移除，畫面停在原本的頁次與捲動位置，右下角以小提示告知結果，方便連續作業。</li>
            <li>上方統計列的「<b>最新資料日期</b>」是把目前尚待確認的所有報價單<b>由 OP 單號本身解析</b>出來的日期（OP＋民國年3碼＋月日4碼，例：OP1071228004 → 2018.12.28）取最新的一天，可用來看舊資料補到哪一天；括號內是該日期取自哪一張單號。此欄不受年份篩選影響，一律以全部尚待確認的報價單計算。</li>
        </ul>
        <div class="tip"><b>料號ID與製程都補齊的報價單才可以轉入正式報價單</b>——該張報價單每一筆項目都綁好料號ID、也都設好製程之後，「轉正式報價單」按鈕與勾選框才會自動解鎖（不必重新整理頁面），「全選本頁」也只會勾到可以轉入的那幾張。卡片上的兩個徽章就是這兩項的完成度。</div>
        <h4>加快補件速度</h4>
        <ul>
            <li><b>製程「複製上一筆」</b>：一鍵複製同報價單中前一項的製程設定。</li>
            <li><b>製程「套用到本單全部」</b>：把目前這筆的製程設定一次套用到同報價單其餘所有項目（會覆蓋原設定，套用前會再次確認）。</li>
            <li><b>只找到一筆完全相同的料號時直接綁定</b>：按「快速綁定」後，如果搜尋結果只有一筆、而且料號名稱與這一列的料號文字完全一樣，系統直接綁上、不再開跳窗要您按一次確認。唯一的例外是「本客戶底下找不到、退而求其次全範圍找到，而且那一筆已經綁在別的客戶底下」——那會照常開跳窗讓您確認，因為跨客戶綁定會把別家的圖面與檢驗標準一起接過來。</li>
            <li><b>整批一鍵建立並綁定料號</b>：頁面最上方的「一鍵建立並綁定料號（全部）」會把<b>目前年份篩選範圍內</b>所有還沒綁完料號的報價單一次處理完（規則與下方單張的完全相同），做完會列出處理了幾張、新建與沿用各幾筆、哪些因為多筆同名沒綁、哪些整張跳過（例如還沒設定客戶）。<b>刻意不做成一進頁面就自動執行</b>——這個動作會在料號主檔建立新料號、建立後不會自動刪除，每次開頁自動跑太危險（例如某張單客戶設錯，會一口氣建出一批掛錯客戶的料號），所以固定要按一次並確認。</li>
            <li><b>整張單一鍵建立並綁定料號</b>：料號ID還沒綁完的報價單，卡片右上角有「一鍵建立並綁定料號」。按下去會把這張單<b>所有</b>未綁定的項目一次處理完：依每一筆的料號文字先找既有料號（先找本單客戶的，再找沒有綁客戶的），<b>都找不到才以本單客戶新建一筆</b>再綁上——跟跳窗裡「找不到？新增此料號（綁此客戶）」同一條規則。同一張單裡重複出現的料號只會建立一筆；做完會列出新建了哪些、沿用了哪些。<b>比對用的是「完全同名」而不是模糊比對，所以不會撿到相似料號</b>；萬一料號主檔裡有多筆完全同名的登錄（舊資料有這種重複），系統無法判斷該用哪一筆，會<b>保持該筆未綁定並列出來</b>，請改用那一列的「快速綁定」自己挑。<b>這張單必須先設定客戶</b>（新建的料號要綁到客戶），還沒設定會擋下並提示先用「切換」設定。</li>
            <li><b>綁定料號後自動偵測同料號</b>：綁定或新增料號時，系統會找出「尚待確認」報價單中同料號文字、同客戶、還沒綁定的其他項目（常見於同一張報價單內同料號不同數量級距），跳窗列出讓您勾選是否一併綁定，不用逐筆重複搜尋。</li>
        </ul>
        <h4>重要行為</h4>
        <ul>
            <li>本頁清單上的所有操作（批次設定製程、關鍵字偵測、一鍵綁定、轉正式…）都只作用在「尚待確認」的報價單。已轉入正式的單要修正<b>料號、綁定的料號ID、製程標籤、數量與數量單位</b>請用工具列的<b>「依單號搜尋修改」</b>（見下一節）；其餘欄位（單價、客戶、備註）仍請回報價單管理頁編輯。</li>
            <li><b>為什麼料號ID與製程一定要補齊才能轉正</b>：料號ID(d_setting)是全系統判定「這筆報價屬於哪個料號」的唯一依據，沒綁定的話出貨統計、歷史單價、毛利分析都認不到這張報價單；製程則決定這筆報價的加工內容，沒設定的話報價單列印與後續轉訂單都看不出要做什麼。而且轉正之後這張單就不再出現在本頁，也無法再從這裡補，等於永久漏掉。因此兩項都是<b>強制擋下</b>，不是提示——後端同樣會擋，不能繞過畫面直接送出。</li>
            <li>綁定料號ID／設定製程／切換客戶都是<b>單張報價單/單筆項目</b>的修正，不會像料號管理頁的「移轉綁定」一樣影響全系統其他歷史資料。</li>
            <li>轉入正式時：若這張報價單本身沒有真實填表人資訊（ERP匯入本來就沒有這項資料），系統會自動標記為「業務公用」帳號製表；<b>核准欄位刻意留空不自動核准</b>——系統無法確認幾年前當時真正的業務主管是誰，與其虛構一筆假的核准紀錄，不如留白讓有需要的人自行判斷；也因此<b>不會</b>發送「待核准」通知給現在的主管。</li>
        </ul>
        <h4>依單號搜尋修改（含已轉成正式的報價單）</h4>
        <ul>
            <li><b>什麼時候用</b>：匯入的舊報價單已經轉成正式之後，才發現<b>料號打錯</b>、<b>綁到別的料號ID</b>、<b>製程標籤點錯</b>或<b>數量／數量單位不對</b>。這是本頁唯一能碰到已轉正式報價單的入口。</li>
            <li><b>怎麼用</b>：工具列「搜尋」列輸入<b>報價單號</b>（可只打一段，前後模糊比對）按 Enter 或按鈕；結果列會標示每張單是<b>已轉正式</b>還是<b>尚待確認</b>，點一列即開啟明細。<b>只找到一張時直接開啟</b>，不用再點一次。</li>
            <li><b>只開放四個欄位</b>：料號、綁定的料號ID、製程標籤、數量與數量單位。規格、單價、客戶、備註一律唯讀顯示（只是讓您認出是哪一列），要改請至報價單管理頁。</li>
            <li><b>改料號文字會自動解除料號ID綁定</b>：料號一改就代表這一列指到的東西變了，原本綁的那筆料號主檔（圖面、檢驗標準）一定是錯的，所以系統會一併解除綁定並提醒您重新綁定——避免留下「料號寫 A、實際綁到 B」這種畫面上完全看不出來的錯。<b>例外</b>：改成的文字剛好與目前綁定的主檔料號相同（只是把文字補正回一致，大小寫不同也算），綁定會保留。動手前會先跳出確認視窗告訴您綁定將被解除。</li>
            <li><b>綁定／解除</b>：「綁定／重新綁定」開的是跟清單上同一個快速綁定跳窗（可搜尋、找不到可新建料號）；已綁定的列另有紅色「解除」鈕。綁定時料號文字會自動同步成主檔的料號，兩者不會分岔。</li>
            <li><b>製程標籤</b>：跟清單上同一套標籤選擇器（先選大類再點子標籤，點一下即存檔）。已轉正式的單不提供「帶入備註」——那是轉入前用來補齊製程的手段。</li>
            <li><b>數量／數量單位</b>：數量直接改，單位由下拉選（選項與報價單管理頁同一份庫存單位主檔；<b>目前這一筆的單位一定保留在選項裡</b>，所以舊資料的單位不會被自動改掉）。改完按「儲存數量」，<b>這一筆的金額（數量×單價）與整張單的總金額會一併重算</b>，跳窗上方的總金額當場更新。<b>階梯報價</b>的項目數量是由各階距決定的，數量欄反灰不可改（只能改單位），要調整階距請勾選該列、按下面說的「改成階梯數量計價」。</li>
            <li><b>改成階梯數量計價</b>：舊匯入常把「分量計價」拆成<b>好幾列各自獨立的項目</b>（同一個料號，規格分別寫著 1-49、50-299、300-499、500以上），那其實是同一筆報價的幾段階距——而正式的階梯報價在系統裡只有一種形狀：<b>一筆項目＋多段階距</b>。
                <div class="tip"><b>怎麼用</b>：把<b>同一個料號</b>的那幾列勾起來 → 按<b>「改成階梯數量計價」</b>。跳窗會依數量由小到大先把階距填好（<b>數量＝該階下限</b>，上限取「下一階下限 −1」，若規格文字裡的區間與該列數量對得起來則以規格為準），您可以逐欄改、加一階或刪一階（<b>在最後一列按 ↓ 也會自動加一列</b>）。<b>最後一階的數量上限留空＝無上限</b>。</div>
                <ul>
                    <li><b>只會留一列</b>：勾多列時要選「保留哪一列當階梯項目」（預設第一列；已經是階梯的那一列會優先留下），<b>留下來那一列的規格、料號ID綁定與製程標籤會被沿用</b>，其餘列收成階距後就不再是獨立項目——不收的話整張單的總金額會把同一批貨<b>重複算好幾次</b>。被收掉的列（料號、規格、數量、單價）會完整寫進變更紀錄，事後查得到，但<b>畫面上不能復原</b>，所以套用前會把那幾列一列一列列出來給您確認。</li>
                    <li><b>已經綁了訂單的列</b>會在跳窗裡先標出來是哪幾張訂單，套用後<b>自動改綁到留下來的那一列</b>（訂單讀到的單價會變成「依訂購數量套用的階距單價」），不會留下指向已刪項目的死綁定。</li>
                    <li><b>勾一列</b>＝把那一列轉成階梯；勾的若<b>已經是階梯</b>，現有階距會整組帶出來直接改（容差設定原樣保留），不必再跑一趟報價單管理頁。</li>
                    <li><b>料號不同的列不給合併</b>（前端後端都擋）：階梯是「同一個料號在不同數量區間的價格」，治具、刀具那種不同料號的列不可以被收成階距。<b>階距也不可以重疊</b>，否則同一個訂購量會對到兩個單價。</li>
                    <li><b>階梯項目的金額</b>＝各階「下限 × 單價」的加總（與報價單管理頁同一套算法），數量與單價欄一律歸零、改由各階距決定。</li>
                </ul>
            </li>
            <li><b>批次修改數量／單位</b>：整張舊單常常是「單位整批打錯」或「數量整批是 0」，一列一列改沒有意義。勾選要改的列（表頭勾選框＝全選，<b>按住 Shift 點第二格可連續選取一整段</b>），在表格上方填<b>數量</b>或選<b>單位</b>（<b>兩個都可以留空＝那一項不變更</b>），按「套用到勾選的 N 筆」。規則與單筆完全一樣，<b>驗不過的那幾筆只會被略過並列出原因</b>（例如階梯報價的數量），不會整批卡住；金額與總金額一次算完，變更紀錄只留一筆。<b>套用之後條件與勾選會自動清空</b>，避免接著又按一次、用的卻是上一批的條件。</li>
            <li><b>每一次修改都會寫進該報價單的變更紀錄</b>（誰、什麼時候、把什麼改成什麼），正式報價單的改動都追得到。</li>
            <li>尚待確認的單也可以用這個入口找、一樣改得動，改的與清單上是同一份資料（兩邊同時開著會一起更新）。</li>
        </ul>
        <h4>權限</h4>
        <p>沿用報價單管理頁權限（module: quotation_list），需要 U（修改）或 A（管理）權限才能編輯，僅檢閱者唯讀。「依單號搜尋修改」同樣需要 U 或 A，沒有權限時只能檢視、後端也會擋下（不是只擋畫面）。</p>
    </div>
    <div class="m-foot"><button class="btn btn-warning" onclick="closeMask('helpUseMask')">我知道了</button></div>
</div></div>

<!-- 批次設定製程 -->
<div class="va-mask" id="bulkProcMask"><div class="va-modal wide">
    <div class="m-head"><span><i class="fa fa-tags"></i> 批次設定製程</span><span class="m-close" onclick="closeMask('bulkProcMask')">✕</span></div>
    <div class="m-body">
        <div style="font-size:12px;color:#8a5a2b;margin-bottom:8px;">套用範圍　<span id="bpScopeText"></span></div>
        <div style="margin-bottom:6px;font-size:12px;">
            <label style="margin-right:14px;"><input type="radio" name="bpScope" value="filtered" checked> 套用到<b>目前篩選的全部報價單</b>（<span id="bpScopeAllCnt">0</span> 張）</label>
            <label><input type="radio" name="bpScope" value="page"> 只套用到<b>目前這一頁</b>（<span id="bpScopePageCnt">0</span> 張）</label>
        </div>
        <div style="margin-bottom:8px;font-size:12px;">
            <label style="margin-right:14px;"><input type="radio" name="bpTarget" value="unset" checked> 只套用到<b>還沒設定製程</b>的項目</label>
            <label><input type="radio" name="bpTarget" value="all"> 套用到<b>全部</b>項目（會覆蓋原本設定）</label>
        </div>
        <div style="font-size:12px;margin-bottom:10px;">預計影響 <b id="bpCount">0</b> 筆項目
            <span id="bpNeedLoad" style="color:#a2703a;"></span></div>
        <div id="bpTagArea"></div>
    </div>
    <div class="m-foot">
        <button class="btn btn-default" onclick="closeMask('bulkProcMask')">取消</button>
        <button class="btn btn-warning" id="bpSubmitBtn" onclick="submitBulkProc()"><i class="fa fa-check"></i> 套用</button>
    </div>
</div></div>

<!-- 關鍵字自動偵測結果：依建議的標籤組合分組確認 -->
<div class="va-mask" id="kwScanMask"><div class="va-modal wide">
    <div class="m-head"><span><i class="fa fa-search"></i> 關鍵字自動偵測製程</span><span class="m-close" onclick="closeMask('kwScanMask')">✕</span></div>
    <div class="m-body">
        <div style="font-size:12px;color:#8a5a2b;margin-bottom:6px;" id="kwScanScope"></div>
        <div style="margin-bottom:6px;font-size:12px;">
            <label style="margin-right:14px;"><input type="radio" name="kwScope" value="filtered" checked> 掃描<b>目前篩選的全部報價單</b>（<span id="kwScopeAllCnt">0</span> 張）</label>
            <label style="margin-right:14px;"><input type="radio" name="kwScope" value="page"> 只掃描<b>目前這一頁</b>（<span id="kwScopePageCnt">0</span> 張）</label>
            <label style="margin-right:14px;"><input type="radio" name="kwScope" value="all"> 掃描<b>全部年份</b>（<span id="kwScopeYearCnt">0</span> 張，不套用上方的年份／客戶篩選）</label>
            <button class="btn btn-default btn-xs" onclick="runKwScan()"><i class="fa fa-refresh"></i> 重新偵測</button>
            <label style="margin-left:12px;"><input type="checkbox" id="kwIncludeSet"> 連<b>已經設定過製程</b>的項目也一起偵測（套用會覆蓋原設定）</label>
        </div>
        <div style="font-size:12px;margin-bottom:8px;" id="kwScanSummary"></div>
        <div style="margin-bottom:6px;font-size:12px;">
            <button class="btn btn-default btn-xs" onclick="kwSelectAll(true)">全部勾選</button>
            <button class="btn btn-default btn-xs" onclick="kwSelectAll(false)">全部取消</button>
            <span style="margin-left:10px;color:#8a5a2b;">已勾選 <b id="kwSelCount">0</b> 筆</span>
            <button class="btn btn-default btn-xs" id="btnKwUpto" onclick="kwTogglePick()" title="資料很多時可以分段套用：按下後點選要套用到哪一組為止">
                <i class="fa fa-hand-o-up"></i> 套用到這裡為止…</button>
            <button class="btn btn-default btn-xs" id="btnKwSide" onclick="kwSidePanelToggle()" title="開啟右側面板，指定一組標籤直接套用到目前勾選的項目">
                <i class="fa fa-tags"></i> 批次標籤面板</button>
            <span style="margin-left:10px;color:#888;">展開後：<b>按著列往下拖</b>＝一次框選一段、<b>Shift</b> 點第二個勾選框＝連續選取、最右邊的 <b>&#9776;</b> 可拖到右側面板</span>
        </div>
        <div class="pick-hint" id="kwPickHint" style="display:none;">
            <i class="fa fa-hand-o-up"></i> <b>指定模式</b>：點<b>分組列</b>＝套用到那一組的最後一筆為止；<b>展開後點裡面的某一列</b>＝套用到那一筆為止。只有該位置<b>以上而且有勾選</b>的項目會被套用，後面的原封不動。再按一次「套用到這裡為止…」可取消。
        </div>
        <div id="kwGroups"></div>
    </div>
    <div class="m-foot">
        <button class="btn btn-default" onclick="closeMask('kwScanMask')">關閉</button>
        <button class="btn btn-warning" id="kwApplyBtn" onclick="submitKwApply()"><i class="fa fa-check"></i> 套用已勾選的項目</button>
    </div>
</div></div>

<!-- 關鍵字規則設定 -->
<div class="va-mask" id="kwRuleMask"><div class="va-modal wide">
    <div class="m-head"><span><i class="fa fa-cog"></i> 關鍵字規則設定</span><span class="m-close" onclick="closeMask('kwRuleMask')">✕</span></div>
    <div class="m-body">
        <div style="font-size:12px;color:#8a5a2b;margin-bottom:8px;">
            規則只比對項目的<b>規格</b>文字，不分大小寫。<br>
            <b>「包含」用逗號連接＝這些字<u>全部都要有</u></b>（例 <code>齒研,冶具|治具</code> ＝ 要同時含「齒研」而且含「冶具」或「治具」）；
            想表達「這個<u>或</u>那個」請在<b>同一個關鍵字裡用 <code>|</code></b>（例 <code>冶具|治具</code>）；「任一即可／全部都要含」那顆選項<b>只管「包含」這一欄</b>。<br>
            <b>「不包含」用逗號連接＝其中<u>任何一個</u>出現就不算命中</b>（例 <code>冶具,治具,刀</code>）——這一欄<b>固定是「或」</b>，不受上面那顆選項影響。兩欄之間一律是「而且」：要「包含」成立、<b>同時</b>「不包含」一個都沒中，才算命中。<br>
            客戶不勾＝通用規則；勾了多個＝<u>任一</u>符合即成立。<br>
            多條規則同時命中同一筆規格、而且要帶的標籤不一樣時，<b>偵測畫面會把候選列出來讓你選</b>（系統只把比較精確的那個預選起來，
            例：規格「滾刀」被「粗滾」命中的是單字「滾」、被「刀具-滾齒刀」命中的是「滾刀」，「滾」包在「滾刀」裡面所以建議讓位）。
        </div>
        <div style="display:flex;gap:8px;align-items:center;margin-bottom:4px;flex-wrap:wrap;">
            <input type="text" class="form-control input-sm" id="krFilter" style="max-width:300px;"
                   placeholder="搜尋規則名稱／關鍵字／製程標籤／客戶…" data-eg-skip>
            <label style="font-size:12px;margin:0;font-weight:400;"><input type="checkbox" id="krOnlyActive"> 只看啟用中</label>
            <span style="font-size:12px;color:#a2703a;" id="krCount"></span>
        </div>
        <div id="krListBox" style="max-height:232px;overflow:auto;border:1px solid #EADFC8;border-radius:4px;">
        <table style="width:100%;border-collapse:collapse;font-size:12px;">
            <thead><tr style="color:#8a5a2b;background:#FBF6EC;position:sticky;top:0;z-index:1;box-shadow:0 1px 0 #E4C293;">
                <th style="text-align:left;padding:4px 6px;">規則名稱</th><th style="text-align:left;">包含</th>
                <th style="text-align:left;">不包含</th><th style="text-align:left;">客戶</th>
                <th style="text-align:left;">帶入</th><th style="text-align:left;width:110px;">操作</th>
            </tr></thead>
            <tbody id="kwRuleRows"></tbody>
        </table>
        </div>
        <hr style="margin:10px 0;">
        <div id="kwRuleForm">
            <div id="krFormHd" style="font-size:12px;font-weight:700;color:#5b3a1e;margin-bottom:4px;">新增規則</div>
            <input type="hidden" id="krRuleId" value="0">
            <div style="display:flex;gap:10px;flex-wrap:wrap;">
                <div style="flex:1;min-width:180px;"><label style="font-size:12px;">規則名稱 *</label>
                    <input type="text" class="form-control input-sm" id="krName" maxlength="60" placeholder="例：齒研">
                    <div class="kw-err" id="krNameErr"></div></div>
                <div style="flex:1;min-width:230px;"><label style="font-size:12px;">規格「包含」 *</label>
                    <input type="text" class="form-control input-sm" id="krInc" placeholder="例：整修,修整,修改">
                    <div style="font-size:11px;margin-top:2px;">
                        <span style="color:#8a5a2b;">上面這欄逗號的意思（只管「包含」）：</span>
                        <label style="margin-right:10px;"><input type="radio" name="krIncMode" value="any" checked> <b>任一即可</b>（逗號＝或）</label>
                        <label><input type="radio" name="krIncMode" value="all"> <b>全部都要含</b>（逗號＝且）</label>
                    </div>
                    <div class="kw-err" id="krIncErr"></div></div>
                <div style="flex:1;min-width:180px;"><label style="font-size:12px;">規格「不包含」 <span style="color:#888;font-weight:400;">逗號＝任一中就排除（固定，不受左邊選項影響）</span></label>
                    <input type="text" class="form-control input-sm" id="krExc" placeholder="冶具,治具,刀　＝ 含其中任一個就不算"></div>
                <div style="width:90px;"><label style="font-size:12px;">排序</label>
                    <input type="number" class="form-control input-sm" id="krPriority" value="0"></div>
            </div>
            <div id="krPreview" style="font-size:12px;margin-top:6px;color:#8a5a2b;min-height:20px;"></div>
            <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:8px;">
                <div style="flex:1;min-width:260px;">
                    <label style="font-size:12px;">命中時帶入的製程標籤 <span style="color:#888;">（不選＝改勾下方「帶入備註」）</span></label>
                    <div id="krTagArea"></div>
                    <div style="margin-top:4px;"><label style="font-size:12px;"><input type="checkbox" id="krToNote"> 帶入備註（把規格文字帶進整張報價單的備註欄，不設製程標籤）</label></div>
                    <div class="kw-err" id="krTagErr"></div>
                </div>
                <div style="flex:1;min-width:260px;">
                    <label style="font-size:12px;">只適用這些客戶（可多選，任一符合即可；不勾＝通用規則）</label>
                    <input type="text" class="form-control input-sm" id="krCustFilter" placeholder="輸入客戶編號或名稱篩選…" style="margin-bottom:4px;">
                    <div class="kw-cust-box" id="krCustBox"></div>
                </div>
            </div>
        </div>
    </div>
    <div class="m-foot">
        <button class="btn btn-default" onclick="closeMask('kwRuleMask')">關閉</button>
        <button class="btn btn-default" onclick="krSeed()" title="一次建立一組常見的製程關鍵字規則（同名的不會重複建立），建立後可自行增修或刪除">
            <i class="fa fa-magic"></i> 載入建議規則範本</button>
        <button class="btn btn-default" onclick="krResetForm()">清空表單</button>
        <button class="btn btn-warning" id="krSaveBtn" onclick="krSave()"><i class="fa fa-save"></i> 儲存規則</button>
    </div>
</div></div>

<!-- 批次標籤面板：在偵測跳窗裡跨組勾選後，直接指定一組標籤套用到所有已勾選的項目 -->
<div id="kwSidePanel">
    <div class="sp-head"><i class="fa fa-tags"></i> 批次帶入標籤（可分兩組）
        <span style="margin-left:auto;cursor:pointer;" onclick="kwSidePanelToggle()">✕</span></div>
    <div class="sp-body">
        <div style="font-size:11px;color:#8a5a2b;margin-bottom:6px;">
            從左邊每一列最右邊的 <b>&#9776;</b> 把項目拖進下面任一組（<b>拖進來的就從左邊清單移走</b>，避免重複處理）。
            兩組可以各自設定不同標籤、各自套用。
        </div>
        <div class="sp-slot" data-slot="0" id="kwSlot0"></div>
        <div class="sp-slot" data-slot="1" id="kwSlot1"></div>
    </div>
</div>

<!-- 共用的製程標籤挑選跳窗：偵測結果改標籤、快速套用選標籤都走這一個，不各刻一份 -->
<div class="va-mask" id="tagPickMask"><div class="va-modal" style="max-width:640px;">
    <div class="m-head"><span><i class="fa fa-tags"></i> <span id="tagPickTitle">選擇製程標籤</span></span><span class="m-close" onclick="closeMask('tagPickMask')">✕</span></div>
    <div class="m-body">
        <div style="font-size:12px;color:#8a5a2b;margin-bottom:6px;" id="tagPickHint"></div>
        <div id="tagPickArea"></div>
    </div>
    <div class="m-foot">
        <button class="btn btn-default" onclick="closeMask('tagPickMask')">取消</button>
        <button class="btn btn-default" onclick="tagPickClear()">清空</button>
        <button class="btn btn-warning" onclick="tagPickOk()"><i class="fa fa-check"></i> 確定</button>
    </div>
</div></div>

<!-- 快速套用：不存規則的臨時關鍵字，掃出來後多選、對標籤做增加／移除 -->
<div class="va-mask" id="quickApplyMask"><div class="va-modal wide">
    <div class="m-head"><span><i class="fa fa-bolt"></i> 快速套用（臨時關鍵字，不會存成規則）</span><span class="m-close" onclick="closeMask('quickApplyMask')">✕</span></div>
    <div class="m-body">
        <div style="font-size:12px;color:#8a5a2b;margin-bottom:6px;">
            臨時想到一組關鍵字時用這裡：<b>不必取規則名稱、不會存進規則表</b>。比對方式與正式規則完全相同（只比規格文字、不分大小寫）。
            掃出來之後可以逐筆勾選（支援 <b>Shift 連續選取</b>），再決定要<b>增加</b>還是<b>移除</b>標籤。
        </div>
        <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-start;">
            <div style="flex:1;min-width:230px;"><label style="font-size:12px;">規格「包含」 *</label>
                <input type="text" class="form-control input-sm" id="qaInc" placeholder="例：滾刀">
                <div style="font-size:11px;margin-top:2px;">
                    <span style="color:#8a5a2b;">上面這欄逗號的意思：</span>
                    <label style="margin-right:10px;"><input type="radio" name="qaIncMode" value="any" checked> <b>任一即可</b>（逗號＝或）</label>
                    <label><input type="radio" name="qaIncMode" value="all"> <b>全部都要含</b>（逗號＝且）</label>
                </div>
                <div class="kw-err" id="qaIncErr"></div></div>
            <div style="flex:1;min-width:200px;"><label style="font-size:12px;">規格「不包含」 <span style="color:#888;font-weight:400;">逗號＝任一中就排除</span></label>
                <input type="text" class="form-control input-sm" id="qaExc" placeholder="治具,冶具"></div>
            <div style="flex:1;min-width:230px;"><label style="font-size:12px;">要套用的製程標籤 *</label>
                <div><button class="btn btn-default btn-sm" onclick="qaPickTags()"><i class="fa fa-tags"></i> 選擇標籤</button>
                     <span id="qaTagText" style="font-size:12px;color:#8a5a2b;margin-left:6px;">尚未選擇</span></div>
                <div class="kw-err" id="qaTagErr"></div></div>
        </div>
        <div style="margin-top:8px;font-size:12px;display:flex;gap:14px;flex-wrap:wrap;align-items:center;
                    background:#FBF6EC;border:1px solid #EADFC8;border-radius:4px;padding:5px 8px;">
            <span><b>依「目前的製程標籤」篩選</b> <span style="color:#888;">（可不設；有設的話「包含」關鍵字可以留空）</span></span>
            <button class="btn btn-default btn-xs" onclick="qaPickFilterTags()"><i class="fa fa-filter"></i> 選擇標籤</button>
            <span id="qaFTagText" style="color:#8a5a2b;">未設定</span>
            <label><input type="radio" name="qaFMode" value="contains" checked> <b>包含</b>這些標籤（可以還有別的）</label>
            <label><input type="radio" name="qaFMode" value="exact"> <b>絕對相同</b>（組合完全一樣，不管順序）</label>
            <a href="javascript:void(0)" onclick="qaClearFilterTags()" style="font-size:11px;">清除</a>
        </div>
        <div style="margin-top:8px;font-size:12px;display:flex;gap:16px;flex-wrap:wrap;">
            <span><b>動作</b>
                <label style="margin-left:6px;"><input type="radio" name="qaMode" value="add" checked> <b>增加</b>這些標籤（保留原有的）</label>
                <label style="margin-left:8px;"><input type="radio" name="qaMode" value="remove"> <b>移除</b>這些標籤</label>
                <label style="margin-left:8px;"><input type="radio" name="qaMode" value="replace"> <b>取代</b>：設為這些標籤（<span style="color:#DD5138;">原有的會被清掉</span>）</label></span>
            <span><b>範圍</b>
                <label style="margin-left:6px;"><input type="radio" name="qaScope" value="filtered" checked> 目前篩選（<span id="qaScopeFilteredCnt">0</span> 張）</label>
                <label style="margin-left:8px;"><input type="radio" name="qaScope" value="all"> <b>全部年份</b>（<span id="qaScopeAllCnt">0</span> 張）</label></span>
            <span><b>對象</b>
                <label style="margin-left:6px;"><input type="radio" name="qaFilter" value="all" checked> 全部命中的</label>
                <label style="margin-left:8px;"><input type="radio" name="qaFilter" value="unset"> 只要還沒設定製程的</label>
                <label style="margin-left:8px;"><input type="radio" name="qaFilter" value="set"> 只要已經設定過的</label></span>
            <button class="btn btn-warning btn-sm" onclick="qaScan()"><i class="fa fa-search"></i> 掃描</button>
        </div>
        <div id="qaSummary" style="font-size:12px;margin:8px 0 4px;color:#8a5a2b;min-height:18px;"></div>
        <div style="font-size:12px;margin-bottom:4px;">
            <button class="btn btn-default btn-xs" onclick="qaSelectAll(true)">全部勾選</button>
            <button class="btn btn-default btn-xs" onclick="qaSelectAll(false)">全部取消</button>
            <button class="btn btn-default btn-xs" onclick="qaSelectInvert()">反向勾選</button>
            <span style="margin-left:10px;color:#8a5a2b;">已勾選 <b id="qaSelCnt">0</b> 筆</span>
            <button class="btn btn-default btn-xs" id="btnQaUpto" onclick="qaTogglePick()" title="資料很多時可以分段套用：按下後點選要套用到哪一列為止">
                <i class="fa fa-hand-o-up"></i> 套用到這裡為止…</button>
            <span style="margin-left:10px;color:#888;"><b>按著列往下拖</b>＝一次框選一段；按住 <b>Shift</b> 點第二個勾選框＝連續選取整段</span>
        </div>
        <div class="pick-hint" id="qaPickHint" style="display:none;">
            <i class="fa fa-hand-o-up"></i> <b>指定模式</b>：請點選要<b>套用到哪一列為止</b>（含該列）——只有那一列<b>以上而且有勾選</b>的項目會被套用。再按一次可取消。
        </div>
        <div style="max-height:380px;overflow:auto;border:1px solid #EADFC8;border-radius:4px;">
            <table class="kw-item-table"><thead><tr style="background:#FBF6EC;position:sticky;top:0;z-index:1;box-shadow:0 1px 0 #E4C293;">
                <th style="width:120px;padding:4px 6px;">報價單</th><th style="width:110px;">客戶</th>
                <th style="width:150px;">料號</th><th>規格</th><th style="width:170px;">目前的製程標籤</th>
                <th style="width:34px;text-align:center;">選取</th>
            </tr></thead><tbody id="qaRows"></tbody></table>
        </div>
    </div>
    <div class="m-foot">
        <button class="btn btn-default" onclick="closeMask('quickApplyMask')">關閉</button>
        <button class="btn btn-warning" id="qaApplyBtn" onclick="qaApply()" disabled><i class="fa fa-check"></i> 套用到已勾選的 <span id="qaSelCnt2">0</span> 筆</button>
    </div>
</div></div>

<!-- 對應客戶主檔（ERP 舊單只有客戶名稱、沒有客戶代碼）-->
<div class="va-mask" id="clientMapMask"><div class="va-modal wide">
    <div class="m-head"><span><i class="fa fa-exchange"></i> 把報價單上的客戶名稱對應到客戶主檔</span><span class="m-close" onclick="closeMask('clientMapMask')">✕</span></div>
    <div class="m-body">
        <div style="font-size:12px;color:#8a5a2b;margin-bottom:8px;">
            ERP 匯入的舊報價單只寫了<b>客戶名稱（全名）</b>、沒有<b>客戶代碼</b>。畫面上看得到客戶所以看起來正常，
            但「一鍵建立並綁定料號」需要客戶代碼才能建料號，會<b>整張跳過並回報「尚未設定客戶」</b>。<br>
            <b>在客戶主檔補建客戶並不會回頭補這一欄</b>，要在這裡對應一次（一個名稱一次對應，涵蓋該名稱底下所有待確認的報價單）。<br>
            <span style="color:#DD5138;">系統只給建議與理由、<b>絕不自動對應</b></span>——「泓創綠能」與「泓創綠能科技」有可能是兩家。
            主檔裡沒有的客戶請先到<a href="../pages/master_data_management.php" target="_blank">主檔管理</a>建立，再回來按「重新偵測」。
        </div>
        <div style="margin-bottom:6px;">
            <button class="btn btn-default btn-sm" onclick="cmLoad()"><i class="fa fa-refresh"></i> 重新偵測</button>
            <button class="btn btn-default btn-sm" onclick="cmPickAll(1)">全部套用建議</button>
            <button class="btn btn-default btn-sm" onclick="cmPickAll(0)">全部清空</button>
            <span id="cmSummary" style="font-size:12px;color:#a2703a;margin-left:6px;"></span>
        </div>
        <div style="max-height:420px;overflow:auto;border:1px solid #EADFC8;border-radius:4px;">
            <table style="width:100%;border-collapse:collapse;font-size:12px;">
                <thead><tr style="color:#8a5a2b;background:#FBF6EC;position:sticky;top:0;z-index:1;box-shadow:0 1px 0 #E4C293;">
                    <th style="text-align:left;padding:4px 6px;">報價單上的客戶名稱</th>
                    <th style="text-align:left;width:60px;">張數</th>
                    <th style="text-align:left;width:260px;">要對應到主檔的哪一家</th>
                    <th style="text-align:left;">建議理由</th>
                </tr></thead>
                <tbody id="cmRows"></tbody>
            </table>
        </div>
    </div>
    <div class="m-foot">
        <button class="btn btn-default" onclick="closeMask('clientMapMask')">關閉</button>
        <button class="btn btn-warning" id="cmApplyBtn" onclick="cmApply()"><i class="fa fa-check"></i> 套用已選的對應 <span id="cmSelCnt">(0)</span></button>
    </div>
</div></div>

<!-- 切換客戶 -->
<div class="va-mask" id="custSwitchMask"><div class="va-modal">
    <div class="m-head"><span><i class="fa fa-exchange"></i> 切換客戶</span><span class="m-close" onclick="closeMask('custSwitchMask')">✕</span></div>
    <div class="m-body">
        <div style="font-size:12px;color:#888;margin-bottom:8px;">報價單：<b id="custSwitchQuoteNo"></b>　目前客戶：<span id="custSwitchCurrent"></span></div>
        <div class="qt-search-box">
            <input type="text" id="custSwitchKw" class="form-control" placeholder="輸入客戶名稱或代碼搜尋…" autocomplete="off">
            <div class="qt-search-results" id="custSwitchResults"></div>
        </div>
        <div class="qt-quickform" id="custNewForm" style="display:none;">
            <input type="text" class="form-control input-sm" id="custNewId" placeholder="客戶代碼（新建用）">
            <input type="text" class="form-control input-sm" id="custNewName" placeholder="客戶名稱">
            <button class="btn btn-success btn-xs" onclick="submitNewCustomer()"><i class="fa fa-save"></i> 建立並套用</button>
            <div id="custNewErr" style="color:#c0392b;font-size:11px;margin-top:3px;"></div>
        </div>
    </div>
    <div class="m-foot"><button class="btn btn-default" onclick="closeMask('custSwitchMask')">關閉</button></div>
</div></div>

<!-- 快速綁定料號ID（比照 NewOrder_Track.php 快速綁定：自動判斷客戶與料號，Enter 即確認綁定） -->
<div class="va-mask" id="quickBindPartMask"><div class="va-modal">
    <div class="m-head"><span><i class="fa fa-link"></i> 快速綁定料號ID</span><span class="m-close" onclick="closeMask('quickBindPartMask')">✕</span></div>
    <div class="m-body">
        <div style="font-size:12px;color:#888;margin-bottom:8px;">料號原文：<b id="qbpOrigText"></b>　所屬客戶：<span id="qbpClientName"></span></div>
        <div id="qbpLoading" style="text-align:center;padding:15px;"><i class="fa fa-spinner fa-spin"></i></div>
        <div id="qbpResultArea" style="display:none;"></div>
    </div>
    <div class="m-foot">
        <button class="btn btn-default" onclick="closeMask('quickBindPartMask')">取消</button>
        <button class="btn btn-primary" id="qbpSaveBtn" style="display:none;" onclick="saveQuickBindPart()"><i class="fa fa-save"></i> 確認綁定</button>
    </div>
</div></div>

<!-- 綁定後偵測同料號+同客戶的其他未綁定項目，詢問是否一併綁定 -->
<div class="va-mask" id="batchBindMask"><div class="va-modal wide">
    <div class="m-head"><span><i class="fa fa-clone"></i> 發現相同料號的其他項目</span><span class="m-close" onclick="closeMask('batchBindMask')">✕</span></div>
    <div class="m-body">
        <p style="font-size:12px;color:#5b3a1e;">找到 <b id="bbCount"></b> 筆同料號「<b id="bbProductText"></b>」、同客戶、尚未綁定的項目，是否一併綁定為「<b id="bbTargetPart"></b>」？</p>
        <table class="qt-item-table" style="width:100%;">
            <thead><tr><th style="width:30px;"><input type="checkbox" id="bbCheckAll" checked></th><th>報價單號</th><th>規格</th><th>數量</th><th>單價</th></tr></thead>
            <tbody id="bbList"></tbody>
        </table>
    </div>
    <div class="m-foot">
        <button class="btn btn-default" onclick="closeMask('batchBindMask')">不用了</button>
        <button class="btn btn-primary" onclick="confirmBatchBind()"><i class="fa fa-check"></i> 一併綁定已勾選項目</button>
    </div>
</div></div>

<!-- 依報價單號搜尋 → 修改料號／綁定的料號ID／製程標籤（含已轉成正式的報價單） -->
<div class="va-mask" id="qsEditMask"><div class="va-modal wide" style="max-width:1180px;">
    <div class="m-head"><span><i class="fa fa-search"></i> 依單號搜尋修改　料號／料號ID／製程標籤／數量</span><span class="m-close" onclick="closeQsEdit()">✕</span></div>
    <div class="m-body">
        <div class="qs-searchbar">
            <input type="text" id="qsTerm" class="form-control input-sm" style="width:220px;display:inline-block;"
                   maxlength="30" placeholder="報價單號（可只打一段）">
            <button class="btn btn-warning btn-sm" id="qsSearchBtn"><i class="fa fa-search"></i> 搜尋</button>
            <span id="qsSearchMsg" style="font-size:12px;color:#8a5a2b;"></span>
        </div>
        <div id="qsResults"></div>
        <div id="qsDetail"></div>
    </div>
    <div class="m-foot"><button class="btn btn-default" onclick="closeQsEdit()">關閉</button></div>
</div></div>

<!-- 改成階梯數量計價（從搜尋修改跳窗裡再開一層）
     舊匯入把「分量計價」拆成好幾列獨立項目，這裡把它們收成一筆項目＋多段階距 -->
<div class="va-mask" id="qsTierMask"><div class="va-modal wide" style="max-width:1080px;">
    <div class="m-head"><span><i class="fa fa-sort-amount-asc"></i> 改成階梯數量計價</span><span class="m-close" onclick="closeMask('qsTierMask')">✕</span></div>
    <div class="m-body">
        <div id="qsTierBody"></div>
    </div>
    <div class="m-foot">
        <span id="qsTierErr" class="qs-err" style="float:left;text-align:left;max-width:640px;"></span>
        <button class="btn btn-default" onclick="closeMask('qsTierMask')">取消</button>
        <button class="btn btn-primary" id="qsTierApply"><i class="fa fa-check"></i> 套用</button>
    </div>
</div></div>

<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/fastclick.js"></script>
<script src="../../resource/js/nprogress.js"></script>
<script src="../../resource/js/custom.min.js"></script>
<script src="../../resource/js/eg_input_rules.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_input_rules.js') ?>"></script>
<script src="../../resource/js/eg_date_fmt.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_date_fmt.js') ?>"></script>
<script>
$(document).ready(function(){ $('#sidebar-menu').css('visibility','visible'); });
$(window).on('scroll', function(){ $('#qtScrollTop').toggle($(window).scrollTop() > 200); });
function closeMask(id){ document.getElementById(id).style.display='none'; }
function openMask(id){ document.getElementById(id).style.display='block'; }
$('#btnPageHelp').on('click', function(){ openMask('helpUseMask'); });

const API_URL = '../../src/store/Quotation_API.php';
const CAN_EDIT = <?= $canEdit ? 'true' : 'false' ?>;
let qtData = [];
let processTagTree = [];
let qtPage = 1;
const QT_PAGE_SIZE = 10;
let qtPageRows = [];        // 目前這一頁畫出來的報價單（批次設定製程的「只套用到目前這一頁」用）
let qtItemsCache = {};      // quote_id => items[]
let qtProcState  = {};      // item_id => { activeGid, selected:[sub_tag_id,...] }
let qtProcUnlocked = {};    // item_id => true（已確認的列被按了「修改」才解鎖成可編輯）
let custSwitchQuoteId = null;

function loadProcessTagTree(cb) {
    $.get(API_URL, { action: 'get_process_tag_tree' }, function(res) {
        if (res.success) processTagTree = res.tree || [];
        if (cb) cb();
    });
}

function loadPendingList(done) {
    // 清單重抓＝畫面上所有明細一律視為過期：批次綁定／批次設定製程之後，
    // 標頭徽章是由重抓的統計算出來的、項目列卻是吃 qtItemsCache，不清就會出現
    // 「標頭說料號ID已綁定、底下的列還是未綁定」這種兩邊對不起來的畫面
    qtItemsCache = {};
    qtProcState  = {};
    $('#qtCards').html('<div style="text-align:center;color:#999;padding:20px;"><i class="fa fa-spinner fa-spin"></i> 載入中…</div>');
    $.get(API_URL, { action: 'get_pending_transfer_list' }, function(res) {
        if (!res.success) { $('#qtCards').html('載入失敗：' + (res.message||'')); return; }
        qtData = res.data;
        qtPage = 1;
        populateYearFilter();
        populateCustFilter();
        renderStats();
        renderCards();
        if (typeof done === 'function') done();
    });
}
$('#qtYearFilter').on('change', function(){ qtPage = 1; renderCards(); });
$('#qtCustFilter').on('change', function(){ qtPage = 1; populateYearFilter(); renderCards(); });
$('#qtOnlyUnbound').on('change', function(){ qtPage = 1; renderCards(); });

function renderStats() {
    const total = qtData.length;
    const ready = qtData.filter(r => Number(r.items_no_dsetting) === 0 && Number(r.items_no_process) === 0).length;
    const latest = latestOpDate(qtData);
    $('#qtStats').html(
        '<div class="qt-stat-chip">尚待確認 <b>' + total + '</b> 張</div>' +
        '<div class="qt-stat-chip">已補齊(料號ID+製程) <b>' + ready + '</b> 張</div>' +
        (latest
            ? '<div class="qt-stat-chip" title="由 OP 單號本身解析出來的日期（OP＋民國年3碼＋月日4碼），不是資料表上的報價日期欄位">' +
                  '最新資料日期 <b>' + fmtDate(latest.date) + '</b> <small style="color:#a1834f;">(' + latest.quote_no + ')</small>' +
              '</div>'
            : '<div class="qt-stat-chip" title="OP 單號格式為 OP＋民國年3碼＋月日4碼">最新資料日期 <b>—</b> <small style="color:#a1834f;">(單號無法解析日期)</small></div>')
    );
}

// 由 OP 單號解析日期：OP + 民國年3碼 + MMDD + 流水號3碼（例：OP1071228004 → 2018-12-28）
function opDateOf(quoteNo) {
    const m = String(quoteNo || '').match(/^OP(\d{3})(\d{2})(\d{2})/);
    if (!m) return '';
    const y = parseInt(m[1], 10) + 1911, mo = parseInt(m[2], 10), d = parseInt(m[3], 10);
    if (mo < 1 || mo > 12 || d < 1 || d > 31) return '';
    const dt = new Date(y, mo - 1, d);
    if (dt.getFullYear() !== y || dt.getMonth() !== mo - 1 || dt.getDate() !== d) return '';   // 擋 02/31 這種不存在的日期
    return m[1] === '000' ? '' : (y + '-' + m[2] + '-' + m[3]);
}

// 取整份清單中「由 OP 單號解析出來」最新的一天（解析不到的單號略過）
function latestOpDate(rows) {
    let best = null;
    (rows || []).forEach(function(r) {
        const d = opDateOf(r.quote_no);
        if (!d) return;
        if (!best || d > best.date || (d === best.date && String(r.quote_no) > String(best.quote_no))) {
            best = { date: d, quote_no: r.quote_no };
        }
    });
    return best;
}

function fmtDate(d) { return egFmtDate(d); }
function yearOf(d) { return d ? String(d).substring(0, 4) : ''; }

let qtYearInit = false;   // 只有第一次載入才自動選最新年份，之後一律尊重使用者當下選的
function populateYearFilter() {
    // 只算目前選定客戶的資料：客戶篩掉之後沒有單的年份一律不列出來
    const cust = $('#qtCustFilter').val();
    const cnt = {};
    qtData.forEach(function(r) {
        if (cust && String(r.client_id || '') !== cust) return;
        const y = yearOf(r.quote_date);
        if (y) cnt[y] = (cnt[y] || 0) + 1;
    });
    const years = Object.keys(cnt).sort().reverse();
    const $sel = $('#qtYearFilter');
    const cur = $sel.val();
    const totalN = Object.keys(cnt).reduce(function(a, y){ return a + cnt[y]; }, 0);
    $sel.html('<option value="">全部（' + totalN + '）</option>' +
              years.map(y => '<option value="' + y + '">' + y + '（' + cnt[y] + '）</option>').join(''));
    if (!qtYearInit) {
        qtYearInit = true;
        if (years.length) $sel.val(years[0]);              // 預設＝最新年份
    } else if (years.indexOf(cur) !== -1) {
        $sel.val(cur);                                     // 使用者選的年份還在，維持不動
    } else if (cur !== '' && years.length) {
        $sel.val(years[0]);                                // 原本選的年份已經沒有待確認資料了，退回最新年份
    }
}

function getFilteredData() {
    const y = $('#qtYearFilter').val();
    const c = $('#qtCustFilter').val();
    const onlyUnbound = $('#qtOnlyUnbound').is(':checked');
    return qtData.filter(function(r) {
        if (y && yearOf(r.quote_date) !== y) return false;
        if (c && String(r.client_id || '') !== c) return false;
        if (onlyUnbound && Number(r.items_no_dsetting) === 0) return false;
        return true;
    });
}

// 客戶下拉：只列出目前尚待確認的報價單實際出現過的客戶（附張數），
// 打字篩選走共用檔 eg_input_rules.js 的 data-eg-filter（比對選項文字＝名稱＋編號，兩種都找得到）
function populateCustFilter() {
    const map = {};
    qtData.forEach(function(r) {
        const id = String(r.client_id || '');
        if (!id) return;
        if (!map[id]) map[id] = { id: id, name: r.client_name || '', n: 0 };
        map[id].n++;
    });
    const list = Object.keys(map).map(function(k){ return map[k]; })
        .sort(function(a, b){ return b.n - a.n || a.id.localeCompare(b.id); });
    const $sel = $('#qtCustFilter');
    const cur = $sel.val();
    $sel.html('<option value="">全部客戶</option>' + list.map(function(c) {
        return '<option value="' + c.id + '">' + c.name + '（' + c.id + '）— ' + c.n + ' 張</option>';
    }).join(''));
    if (cur && list.some(function(c){ return c.id === cur; })) $sel.val(cur);
}

// 「這一筆項目有沒有設定製程」的唯一判定（後端 get_pending_transfer_list／quick_confirm_transfer 同規則）。
// 一定要連 process_notes（實際點選的子標籤 id 清單）一起看：有 31 個啟用中的子標籤
// （磨銳／鍍TIN／熱處理／刀具類…）本來就沒有綁定 process_no，只看 processes 會變成
// 「明明點了標籤，系統卻說還沒設定製程」，而且那張報價單永遠轉不進正式報價單。
function itemHasProcess(it) {
    if (Number(it.note_only) === 1) return true;          // 以備註代替製程（規格文字已帶進報價單備註欄）
    if (it.processes && String(it.processes) !== '') return true;
    return String(it.process_notes || '').trim() !== '';
}

// 料號ID與製程都補齊的報價單才可以轉入正式報價單
//（後端 quick_confirm_transfer 會以同一規則再擋一次＝鐵律8）
function transferGate(noDs, cnt, noPc) {
    noDs = Number(noDs) || 0; noPc = Number(noPc) || 0; cnt = Number(cnt) || 0;
    const miss = [];
    if (noDs > 0) miss.push('料號ID尚未完全綁定（缺 ' + noDs + '/' + cnt + ' 筆）');
    if (noPc > 0) miss.push('製程尚未完全設定（缺 ' + noPc + '/' + cnt + ' 筆）');
    if (miss.length) return { ok:false, reason:miss.join('、') + '，補齊後才能轉入正式報價單' };
    return { ok:true, reason:'' };
}

// 綁定料號後即時解鎖／再度鎖上該張卡片的轉入入口，不必重新整理整頁
function applyTransferGate(qid, noDs, cnt, noPc) {
    const gate = transferGate(noDs, cnt, noPc);
    const $chk = $('#qtChk' + qid), $btn = $('#qtBtnTx' + qid);
    if (!gate.ok) $chk.prop('checked', false);
    $chk.prop('disabled', !gate.ok).attr('title', gate.ok ? null : gate.reason);
    $btn.prop('disabled', !gate.ok).attr('title', gate.ok ? null : gate.reason);
    $('#qtBtnAuto' + qid).toggle((Number(noDs) || 0) > 0);   // 這顆只管料號，與製程完成度無關
    updateSelCount();
}

function renderCards() {
    const filtered = getFilteredData();
    if (!qtData.length) {
        $('#qtCards').html('<div style="text-align:center;color:#999;padding:20px;">目前沒有尚待確認的報價單</div>');
        $('#qtPagination').html('');
        return;
    }
    if (!filtered.length) {
        $('#qtCards').html('<div style="text-align:center;color:#999;padding:20px;">此年份沒有尚待確認的報價單</div>');
        $('#qtPagination').html('');
        return;
    }
    const totalPages = Math.max(1, Math.ceil(filtered.length / QT_PAGE_SIZE));
    if (qtPage > totalPages) qtPage = totalPages;
    const start = (qtPage - 1) * QT_PAGE_SIZE;
    const pageRows = filtered.slice(start, start + QT_PAGE_SIZE);
    qtPageRows = pageRows;   // 批次設定製程的「只套用到目前這一頁」直接沿用畫面上這一批，不另外算一次

    let html = '';
    pageRows.forEach(function(r) {
        const noDs = Number(r.items_no_dsetting), noPc = Number(r.items_no_process), cnt = Number(r.item_count);
        let badge = '';
        badge += (noDs === 0) ? '<span class="qt-badge ok">料號ID已綁定</span>' : '<span class="qt-badge warn">料號ID缺 ' + noDs + '/' + cnt + '</span>';
        badge += (noPc === 0) ? '<span class="qt-badge ok">製程已設定</span>' : '<span class="qt-badge warn">製程缺 ' + noPc + '/' + cnt + '</span>';
        const gate = transferGate(noDs, cnt, noPc);
        html += '<div class="qt-card" data-qid="' + r.quote_id + '">' +
            '<div class="qt-card-head">' +
                '<input type="checkbox" class="qt-row-chk" id="qtChk' + r.quote_id + '" value="' + r.quote_id + '"' +
                    (gate.ok ? '' : ' disabled title="' + gate.reason + '"') + '>' +
                '<span class="qno">' + r.quote_no + '</span>' +
                '<span>' + fmtDate(r.quote_date) + '</span>' +
                '<span>客戶：' + (r.client_name || '<em style="color:#c0392b">未設定</em>') + (r.client_id ? ' <small style="color:#aaa">(' + r.client_id + ')</small>' : '') +
                    (CAN_EDIT ? ' <a href="javascript:void(0)" onclick="openCustSwitch(' + r.quote_id + ',\'' + r.quote_no + '\',\'' + (r.client_name||'').replace(/'/g,"") + '\')">切換</a>' : '') +
                '</span>' +
                '<span>項目數：' + cnt + '</span>' +
                '<span class="qt-badge-cell">' + badge + '</span>' +
                '<span style="margin-left:auto;display:flex;gap:6px;align-items:center;">' +
                    (CAN_EDIT ? '<button class="btn btn-success btn-xs" id="qtBtnAuto' + r.quote_id + '"' +
                            (noDs > 0 ? '' : ' style="display:none;"') +
                            ' title="把這張單所有未綁定的項目，依料號文字找既有料號；找不到就以本單客戶新建一筆再綁上"' +
                            ' onclick="autoBindQuote(' + r.quote_id + ',\'' + r.quote_no + '\')"><i class="fa fa-magic"></i> 一鍵建立並綁定料號</button>' : '') +
                    (CAN_EDIT ? '<button class="btn btn-warning btn-xs" id="qtBtnTx' + r.quote_id + '"' +
                            (gate.ok ? '' : ' disabled title="' + gate.reason + '"') +
                            ' onclick="confirmTransferOne(' + r.quote_id + ',\'' + r.quote_no + '\')"><i class="fa fa-check"></i> 轉正式報價單</button>' : '') +
                '</span>' +
            '</div>' +
            '<div class="qt-card-body" id="qtCardBody' + r.quote_id + '">載入項目中…</div>' +
            '</div>';
    });
    $('#qtCards').html(html);

    let pg = '';
    pg += '<button class="btn btn-default btn-xs" ' + (qtPage<=1?'disabled':'') + ' onclick="qtGoPage(1)" title="第一頁"><i class="fa fa-angle-double-left"></i> 第一頁</button> ';
    pg += '<button class="btn btn-default btn-xs" ' + (qtPage<=1?'disabled':'') + ' onclick="qtGoPage(' + (qtPage-1) + ')">上一頁</button>';
    pg += ' 第 ' + qtPage + ' / ' + totalPages + ' 頁（共 ' + filtered.length + ' 張） ';
    pg += '<button class="btn btn-default btn-xs" ' + (qtPage>=totalPages?'disabled':'') + ' onclick="qtGoPage(' + (qtPage+1) + ')">下一頁</button> ';
    pg += '<button class="btn btn-default btn-xs" ' + (qtPage>=totalPages?'disabled':'') + ' onclick="qtGoPage(' + totalPages + ')" title="最後一頁">最後一頁 <i class="fa fa-angle-double-right"></i></button>';
    $('#qtPagination').html(pg);

    pageRows.forEach(function(r) { renderItemBody(r.quote_id); });
    // 重畫清單＝勾選狀態一律歸零：轉入正式後那幾張已從清單移除，
    // 「全選本頁」若還留著勾，會讓人以為目前仍有選取的報價單
    $('#qtCheckAll').prop('checked', false);
    updateSelCount();
    updateReadyCount();
    updateClientMapBtn();
}

function qtGoPage(p) { qtPage = p; renderCards(); }

// 整張報價單一鍵建立並綁定料號：後端逐筆先找既有料號（本單客戶→無客戶），都找不到才以本單客戶新建，
// 與跳窗裡「找不到？新增此料號（綁此客戶）」同一條規則，只是一次做完整張單。
function autoBindQuote(quoteId, quoteNo) {
    const row = qtData.find(function(r){ return String(r.quote_id) === String(quoteId); });
    const noDs = row ? Number(row.items_no_dsetting) : 0;
    if (!noDs) { qtNotify('報價單 ' + quoteNo + ' 的料號ID已經全部綁定完成。', 'warn'); return; }
    if (!row.client_id) {
        // 這裡最容易被誤會：卡片上明明顯示著客戶名稱，訊息卻說「還沒有設定客戶」
        qtNotify('報價單 ' + quoteNo + ' 只有客戶名稱、沒有「客戶代碼」（ERP 匯入的舊資料都是這樣），無法自動建立料號（新建的料號要綁到客戶）。請用工具列紅色的「對應客戶主檔」一次對應，或按客戶欄旁的「切換」逐張設定。', 'warn');
        return;
    }
    const $b = $('#qtBtnAuto' + quoteId).prop('disabled', true);
    $.post(API_URL, { action: 'quick_autobind_quote', quote_id: quoteId }, function(res) {
        $b.prop('disabled', false);
        if (!res.success) { qtNotify('自動建立並綁定失敗：' + res.message, 'err'); return; }
        let msg = '報價單 ' + quoteNo + ' 已綁定 ' + res.bound + ' 筆';
        if (res.created) msg += '\n新建料號 ' + res.created + ' 筆：' + res.created_nos.join('、');
        if (res.reused)  msg += '\n沿用既有料號 ' + res.reused + ' 筆：' + res.reused_nos.join('、');
        if (res.skipped) msg += '\n略過 ' + res.skipped + ' 筆（料號欄是空的，無法建立）';
        if (res.ambiguous) msg += '\n\n以下 ' + res.ambiguous + ' 個料號在主檔裡有多筆完全同名的登錄，系統無法判斷該用哪一筆，\n已保持未綁定，請用該列的「快速綁定」自行挑選：\n' + res.ambiguous_nos.join('、');
        qtNotify(msg, 'ok');
        reloadQuoteItems(quoteId);
    });
}

// 重新抓這張報價單的明細並更新統計/閘門（不整頁重載，維持捲動位置與目前頁碼）
function reloadQuoteItems(qid) {
    delete qtItemsCache[qid];
    $('#qtCardBody' + qid).html('載入項目中…');
    $.get(API_URL, { action: 'get_detail', quote_id: qid }, function(res) {
        if (!res.success) { $('#qtCardBody' + qid).html('載入失敗：' + (res.message||'')); return; }
        qtItemsCache[qid] = res.data.items || [];
        drawItems(qid, qtItemsCache[qid]);
        if (qtItemsCache[qid].length) refreshStatsOnly(qtItemsCache[qid][0].item_id);
    });
}

function renderItemBody(qid) {
    const $body = $('#qtCardBody' + qid);
    if (!$body.length) return;
    if (qtItemsCache[qid]) { drawItems(qid, qtItemsCache[qid]); return; }
    $.get(API_URL, { action: 'get_detail', quote_id: qid }, function(res) {
        if (!res.success) { $body.html('載入失敗：' + (res.message||'')); return; }
        qtItemsCache[qid] = res.data.items || [];
        drawItems(qid, qtItemsCache[qid]);
    });
}

// 從已存的 process_no 清單推算目前選取的子標籤（跟主編輯頁 inferSubTagsFromProcessIds 邏輯一致）
function inferSubTagsFromProcessIds(processIds) {
    const result = [];
    processTagTree.forEach(g => {
        (g.sub_tags || []).forEach(st => {
            const pnos = (st.process_nos || []).map(String);
            if (pnos.length > 0 && pnos.every(p => processIds.includes(p))) result.push(st.sub_tag_id);
        });
    });
    return result;
}

function findQuoteIdByItemId(itemId) {
    let qid = null;
    Object.keys(qtItemsCache).forEach(function(k) {
        if (qtItemsCache[k].some(function(it){ return String(it.item_id) === String(itemId); })) qid = k;
    });
    return qid;
}

// 製程標籤的編輯狀態（目前展開的群組＋已選子標籤）初始化。
// 唯一實作：主清單的卡片（drawItems）與「依單號搜尋修改」跳窗（qsDrawItems）共用，
// 兩邊各寫一份的話「有 process_notes 就以它為準」這條規則遲早只會在其中一邊被遵守。
function ensureProcState(it) {
    if (qtProcState[it.item_id]) return;
    const procIds = (it.processes || '').split(',').filter(function(v){ return v !== ''; });
    // process_notes 就是當初實際點選的子標籤 id 清單，有存就以它為準；
    // 沒有（舊資料）才退回由 process_no 反推——但那是多對多、推不準的，
    // 會把所有含該 process_no 的子標籤全部點亮，只能當沒有更好資訊時的猜測。
    const savedSubIds = String(it.process_notes || '').split(',')
        .map(function(v){ return parseInt(v, 10); })
        .filter(function(v){ return !isNaN(v) && v > 0; });
    const selected = savedSubIds.length ? savedSubIds : inferSubTagsFromProcessIds(procIds);
    let activeGid = processTagTree.length ? processTagTree[0].group_id : null;
    for (const g of processTagTree) {
        if ((g.sub_tags || []).some(st => selected.includes(st.sub_tag_id))) { activeGid = g.group_id; break; }
    }
    qtProcState[it.item_id] = { activeGid: activeGid, selected: selected };
}

function drawItems(qid, allItems) {
    const row = qtData.find(function(r){ return String(r.quote_id) === String(qid); });
    // 勾了「只看未綁定料號ID的項目」時，卡片裡也只列還沒綁的那幾列，
    // 直接對著清單一列一列按「快速綁定」，不用在整張單裡找
    const onlyUnbound = $('#qtOnlyUnbound').is(':checked');
    const items = onlyUnbound ? allItems.filter(function(it){ return !it.d_setting_d_id; }) : allItems;
    if (!items.length) { $('#qtCardBody' + qid).html('<div style="color:#999;font-size:12px;">（此篩選條件下沒有要顯示的項目）</div>'); return; }
    let html = '<table class="qt-item-table"><thead><tr><th>料號</th><th>規格</th><th>數量</th><th>單價</th><th style="width:170px;">料號ID綁定</th><th style="min-width:260px;">製程</th></tr></thead><tbody>';
    items.forEach(function(it, idx) {
        const boundText = it.d_setting_d_id ? ('<span class="qt-badge ok">已綁定 #' + it.d_setting_d_id + '</span>') : '<span class="qt-badge warn">未綁定</span>';
        ensureProcState(it);
        const prevItemId = idx > 0 ? items[idx - 1].item_id : null;
        html += '<tr data-item="' + it.item_id + '">' +
            '<td>' + partLinkHtml(it.product_id, it.d_setting_d_id) + '</td>' +
            '<td>' + (it.specification || '') + '</td>' +
            '<td>' + it.quantity + '</td>' +
            '<td>' + it.unit_price + '</td>' +
            '<td>' + boundText + (CAN_EDIT ? renderPartBindWidget(it, row) : '') + '</td>' +
            '<td>' + (CAN_EDIT ? renderProcWidget(it.item_id, prevItemId, items.length) : '') + '</td>' +
            '</tr>';
    });
    html += '</tbody></table>';
    $('#qtCardBody' + qid).html(html);
    // 「依單號搜尋修改」跳窗正在看同一張單時一起重畫：套用到本單全部／帶入備註這些既有動作
    // 都是呼叫 drawItems 收尾的，不接這一行的話跳窗裡的內容會停在改動前的樣子（而且不會報錯）
    if (qsQuoteId !== null && String(qsQuoteId) === String(qid)) qsDrawItems();
}

// 點料號開圖面：走既有的料號圖面查閱頁（views/pm/part_viewer.php），不在本頁另刻一套預覽。
// 已綁定料號ID的話一併帶 pk＝d_setting.d_id，讓它精確鎖定那一筆主檔（同一個料號文字可能對到
// 多筆不同客戶／版次的主檔，只給文字的話那邊只能列出候選讓人再選一次）。
function partLinkHtml(productId, dSettingDId) {
    const txt = String(productId == null ? '' : productId);
    if (!txt.trim()) return escapeQt(txt);
    // 走 data 屬性＋事件委派，不用 inline onclick：料號文字裡有引號時會把 onclick="…" 屬性切斷
    // （實測 onclick 直接塞 JSON.stringify 的結果＝點下去噴 SyntaxError、完全沒反應）
    return '<a href="javascript:void(0)" class="qt-part-link" title="點料號開啟圖面查閱（另開視窗）" ' +
           'data-part="' + escapeQt(txt) + '" data-pk="' + (Number(dSettingDId) || 0) + '">' +
           escapeQt(txt) + ' <i class="fa fa-picture-o"></i></a>';
}
$(document).on('click', '.qt-part-link', function(e) {
    e.preventDefault(); e.stopPropagation();        // 不要連帶觸發所在列／分組的點擊行為
    openPartDrawing($(this).attr('data-part'), $(this).attr('data-pk'));
});

// 視窗大小與命名比照站上既有作法（personal_task.php / bom_tracking.php 的 openBomFiles）
function openPartDrawing(did, pk) {
    if (!did) return;
    const w = screen.availWidth, h = screen.availHeight;
    const pw = Math.min(1400, Math.round(w * 0.85)), ph = Math.min(900, Math.round(h * 0.88));
    const pl = Math.round((w - pw) / 2), pt = Math.round((h - ph) / 2);
    const url = '../pm/part_viewer.php?d_id=' + encodeURIComponent(did) + (Number(pk) > 0 ? ('&pk=' + Number(pk)) : '');
    window.open(url, 'part_dv_' + String(did).replace(/[^A-Za-z0-9_]/g, '_'),
        'width=' + pw + ',height=' + ph + ',left=' + pl + ',top=' + pt + ',resizable=yes,scrollbars=yes,menubar=no,toolbar=no,location=no,status=no');
}

function renderPartBindWidget(it, row) {
    const cid = row ? (row.client_id || '') : '';
    const cname = row ? (row.client_name || '') : '';
    return ' <button type="button" class="btn btn-default btn-xs" style="margin-top:3px;" ' +
        'onclick="openQuickBindPart(' + it.item_id + ',\'' + String(it.product_id).replace(/'/g,"") + '\',\'' + cid + '\',\'' + cname.replace(/'/g,"") + '\')">' +
        '<i class="fa fa-link"></i> ' + (it.d_setting_d_id ? '重新綁定' : '快速綁定') + '</button>';
}

function findItemById(itemId) {
    let found = null;
    Object.keys(qtItemsCache).forEach(function(k) {
        (qtItemsCache[k] || []).forEach(function(it) { if (String(it.item_id) === String(itemId)) found = it; });
    });
    return found;
}

function renderProcWidget(itemId, prevItemId, totalInQuote) {
    const state = qtProcState[itemId];
    const item  = findItemById(itemId);

    // 以備註代替製程：整格直接顯示為備註（規格文字已帶進整張報價單的備註欄），不再顯示標籤選擇器
    if (item && Number(item.note_only) === 1) {
        return '<div class="qt-note-only">' +
               '<span class="qt-badge note">備註</span> ' + escapeQt(item.specification || '') +
               '<div style="font-size:10px;margin-top:2px;">已帶入本張報價單的備註欄　' +
               '<a href="javascript:void(0)" onclick="setItemNoteOnly(' + itemId + ',false)">取消，改設定製程</a></div></div>';
    }

    // 已確認（已經有製程設定）且沒有按過「修改」＝反灰唯讀，避免與尚未確認的列混在一起
    if (item && itemHasProcess(item) && !qtProcUnlocked[itemId]) {
        let names = '';
        if (state && state.selected.length) {
            names = state.selected.map(function(sid) {
                let nm = String(sid);
                processTagTree.forEach(function(g2){ (g2.sub_tags||[]).forEach(function(st){ if (st.sub_tag_id === sid) nm = st.sub_tag_name; }); });
                return '<span class="qt-proc-chip done">' + escapeQt(nm) + '</span>';
            }).join('');
        } else {
            names = '<span style="color:#888;">（已設定製程）</span>';
        }
        return '<div class="qt-proc-done"><span class="qt-badge ok">已確認</span> ' + names +
               ' <a href="javascript:void(0)" style="margin-left:4px;" onclick="unlockProc(' + itemId + ')">修改</a></div>';
    }

    let toolbar = '';
    if (prevItemId || (totalInQuote && totalInQuote > 1)) {
        toolbar = '<div style="font-size:10px;margin-bottom:2px;">';
        if (prevItemId) toolbar += '<a href="javascript:void(0)" onclick="copyProcessFromItem(' + itemId + ',' + prevItemId + ')"><i class="fa fa-clone"></i> 複製上一筆</a>';
        if (totalInQuote && totalInQuote > 1) toolbar += (prevItemId ? '　' : '') + '<a href="javascript:void(0)" onclick="applyProcessToAllInQuote(' + itemId + ')"><i class="fa fa-copy"></i> 套用到本單全部</a>';
        toolbar += '</div>';
    }
    // 沒有對應製程標籤的項目（例如「半月型六角口模 線割對半」）走這顆：規格文字帶進報價單備註欄，
    // 該列改以備註表示，也算補齊了製程、可以轉入正式報價單。
    // 已轉正式的單不給這一顆：它是「轉入前的補齊手段」，而且後端 quick_set_item_note_only
    // 一律擋下正式報價單，留著只會是一顆按了就跳錯誤訊息的死按鈕。
    if (!qsIsFormalItem(itemId)) {
        toolbar += '<div style="font-size:10px;margin-bottom:2px;"><a href="javascript:void(0)" ' +
                   'title="把這一筆的規格文字帶進整張報價單的備註欄，本列改以備註表示" ' +
                   'onclick="setItemNoteOnly(' + itemId + ',true)"><i class="fa fa-comment-o"></i> 帶入備註</a></div>';
    }

    let l1 = '<div class="qt-proc-l1">';
    processTagTree.forEach(function(g) {
        l1 += '<button type="button" class="' + (g.group_id === state.activeGid ? 'active' : '') + '" onclick="procSetActiveGroup(' + itemId + ',' + g.group_id + ')">' + g.group_name + '</button>';
    });
    l1 += '</div>';

    let l2 = '<div class="qt-proc-l2">';
    const g = processTagTree.find(function(x){ return x.group_id === state.activeGid; });
    if (g) {
        (g.sub_tags || []).forEach(function(st) {
            const on = state.selected.indexOf(st.sub_tag_id) !== -1;
            l2 += '<button type="button" class="' + (on?'active':'') + '" onclick="procToggleSubTag(' + itemId + ',' + st.sub_tag_id + ')">' + st.sub_tag_name + '</button>';
        });
    }
    l2 += '</div>';

    let chips = '';
    if (state.selected.length) {
        chips = '<div class="qt-proc-chips">';
        state.selected.forEach(function(sid) {
            let name = String(sid);
            processTagTree.forEach(function(g2){ (g2.sub_tags||[]).forEach(function(st2){ if (st2.sub_tag_id === sid) name = st2.sub_tag_name; }); });
            chips += '<span class="qt-proc-chip">' + name + '<span class="x" onclick="procRemoveSubTag(' + itemId + ',' + sid + ')">&times;</span></span>';
        });
        chips += '</div>';
    }
    return toolbar + l1 + l2 + chips;
}

function copyProcessFromItem(itemId, sourceItemId) {
    const src = qtProcState[sourceItemId];
    if (!src) return;
    qtProcState[itemId] = { activeGid: src.activeGid, selected: src.selected.slice() };
    qtProcUnlocked[itemId] = true;      // 複製過來之後多半還要微調，不要馬上鎖起來
    saveItemProcess(itemId);
    redrawProcCell(itemId);
}

function applyProcessToAllInQuote(itemId) {
    const qid = findQuoteIdByItemId(itemId);
    if (!qid) return;
    const items = qtItemsCache[qid];
    const others = items.filter(function(it){ return String(it.item_id) !== String(itemId); });
    if (!others.length) return;
    if (!confirm('確定要把這筆的製程套用到本張報價單其餘 ' + others.length + ' 筆項目嗎？會覆蓋這些項目原有的製程設定。')) return;
    const src = qtProcState[itemId];
    others.forEach(function(it) {
        qtProcState[it.item_id] = { activeGid: src.activeGid, selected: src.selected.slice() };
    });
    drawItems(qid, items);
    others.forEach(function(it) { saveItemProcess(it.item_id); });
}

// 按「修改」才解鎖那一列（只在這次瀏覽有效，重新載入清單又會回到已確認的唯讀樣子）
function unlockProc(itemId) {
    qtProcUnlocked[itemId] = true;
    redrawProcCell(itemId);
}

function procSetActiveGroup(itemId, gid) {
    qtProcState[itemId].activeGid = gid;
    redrawProcCell(itemId);
}

// 只要使用者動手改過這一列，就讓它保持可編輯到清單下次重載為止。
// 不這樣做的話會這樣壞：saveItemProcess 是非同步的，成功後才把 processes 寫回快取，
// 於是「點第二個標籤」當下重畫時，這一列已經算「有製程」而且沒按過「修改」，
// 整格就翻成反灰的『已確認』——使用者根本還沒點完就被踢出編輯狀態；
// 逐一移除標籤時同理，會變成「已確認（已設定製程）」但其實一個標籤都不剩。
function procToggleSubTag(itemId, subTagId) {
    const state = qtProcState[itemId];
    const idx = state.selected.indexOf(subTagId);
    if (idx === -1) state.selected.push(subTagId); else state.selected.splice(idx, 1);
    qtProcUnlocked[itemId] = true;
    saveItemProcess(itemId);
    redrawProcCell(itemId);
}

function procRemoveSubTag(itemId, subTagId) {
    const state = qtProcState[itemId];
    state.selected = state.selected.filter(function(x){ return x !== subTagId; });
    qtProcUnlocked[itemId] = true;
    saveItemProcess(itemId);
    redrawProcCell(itemId);
}

function redrawProcCell(itemId) {
    const qid = findQuoteIdByItemId(itemId);
    const items = qid ? qtItemsCache[qid] : [];
    const idx = items.findIndex(function(it){ return String(it.item_id) === String(itemId); });
    const prevItemId = idx > 0 ? items[idx - 1].item_id : null;
    $('tr[data-item="' + itemId + '"] td:last-child').html(renderProcWidget(itemId, prevItemId, items.length));
}

function saveItemProcess(itemId) {
    const state = qtProcState[itemId];
    const procIds = new Set();
    state.selected.forEach(function(sid) {
        processTagTree.forEach(function(g){ (g.sub_tags||[]).forEach(function(st){ if (st.sub_tag_id === sid) (st.process_nos||[]).forEach(function(p){ procIds.add(p); }); }); });
    });
    let groupType = 'single_process';
    if (state.selected.length) {
        const g = processTagTree.find(function(x){ return x.group_id === state.activeGid; });
        if (g) groupType = g.group_type || 'single_process';
    }
    // sub_tag_ids 一定要送：報價單管理頁是靠 process_notes（子標籤 id 清單）決定顯示哪些製程標籤的，
    // 只送攤平後的 process_no 會讓那邊的檢視畫面空白、編輯畫面點亮一堆不相干的標籤
    const subIdsStr = state.selected.join(',');
    // 已轉正式的報價單走 qsedit_set_process（會驗權限並留變更紀錄）；
    // quick_set_item_process 一律擋下正式報價單，用錯的話畫面會跳「此報價單已是正式資料」
    const act = qsIsFormalItem(itemId) ? 'qsedit_set_process' : 'quick_set_item_process';
    $.post(API_URL, { action: act, item_id: itemId, process_nos: [...procIds].join(','), group_type: groupType, sub_tag_ids: subIdsStr }, function(res) {
        if (!res.success) { qtNotify('設定製程失敗：' + res.message, 'err'); return; }
        Object.keys(qtItemsCache).forEach(function(qid) {
            qtItemsCache[qid].forEach(function(it) {
                if (String(it.item_id) === String(itemId)) { it.processes = [...procIds].join(','); it.process_notes = subIdsStr; }
            });
        });
        // 只更新完成度統計不必整頁重載
        refreshStatsOnly(itemId);
    });
}

// 帶入備註／取消：後端會重建該報價單備註欄的【規格備註】區塊（使用者自己寫的備註不動）
function setItemNoteOnly(itemId, on) {
    const it = findItemById(itemId);
    if (on && !String(it && it.specification || '').trim()) { qtNotify('這一筆沒有規格文字，沒有內容可以帶入備註。', 'warn'); return; }
    $.post(API_URL, { action: 'quick_set_item_note_only', item_id: itemId, on: on ? '1' : '0' }, function(res) {
        if (!res.success) { qtNotify('設定失敗：' + res.message, 'err'); return; }
        if (it) { it.note_only = on ? 1 : 0; if (on) { it.processes = ''; it.process_notes = ''; } }
        if (on) delete qtProcState[itemId];
        const qid = findQuoteIdByItemId(itemId);
        if (qid) drawItems(qid, qtItemsCache[qid]);
        refreshStatsOnly(itemId);
        showQtToast(on ? '已帶入報價單備註' : '已取消備註，請設定製程');
    });
}

function escapeQt(t) {
    return String(t == null ? '' : t).replace(/&/g, '&amp;').replace(/</g, '&lt;')
        .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

// 局部更新該項目所屬報價單卡片的完成度徽章與頂端統計（避免重載整頁打斷正在操作的畫面）
function refreshStatsOnly(itemId) {
    let qid = null;
    Object.keys(qtItemsCache).forEach(function(k) {
        if (qtItemsCache[k].some(function(it){ return String(it.item_id) === String(itemId); })) qid = k;
    });
    if (!qid) return;
    const items = qtItemsCache[qid];
    const noDs = items.filter(function(it){ return !it.d_setting_d_id; }).length;
    const noPc = items.filter(function(it){ return !itemHasProcess(it); }).length;
    const row = qtData.find(function(r){ return String(r.quote_id) === String(qid); });
    if (row) { row.items_no_dsetting = noDs; row.items_no_process = noPc; }
    renderStats();
    const cnt = items.length;
    const badgeHtml =
        (noDs === 0 ? '<span class="qt-badge ok">料號ID已綁定</span>' : '<span class="qt-badge warn">料號ID缺 ' + noDs + '/' + cnt + '</span>') +
        (noPc === 0 ? '<span class="qt-badge ok">製程已設定</span>' : '<span class="qt-badge warn">製程缺 ' + noPc + '/' + cnt + '</span>');
    $('.qt-card[data-qid="' + qid + '"] .qt-badge-cell').html(badgeHtml);
    applyTransferGate(qid, noDs, cnt, noPc);
}

// ── 快速綁定料號ID：比照 NewOrder_Track.php 快速綁定 Modal，自動判斷客戶與料號 ──
let qbpItemId = null, qbpClientId = null, qbpSelectedPart = null, qbpParts = [], qbpOrigProductText = '';

function openQuickBindPart(itemId, productId, clientId, clientName) {
    qbpItemId = itemId; qbpClientId = clientId || null; qbpSelectedPart = null; qbpParts = [];
    qbpOrigProductText = productId;
    $('#qbpOrigText').text(productId);
    $('#qbpClientName').text(clientName || '（未設定）');
    $('#qbpLoading').show();
    $('#qbpResultArea').hide().empty();
    $('#qbpSaveBtn').hide();
    // 跳窗改由 renderQbpResults 決定要不要開：只找到一筆且料號完全相同時直接綁定，
    // 不必先把跳窗開起來再自己關掉（會閃一下）
    qbpLookup(productId);
}

function qbpLookup(term) {
    const params = { action: 'search_data', type: 'part', term: term };
    if (qbpClientId) params.customer_id = qbpClientId;
    $.get(API_URL, params, function(res) {
        const parts = res.success ? res.data : [];
        if (parts.length === 0 && qbpClientId) {
            // 此客戶底下找不到，退而求其次做全範圍搜尋（可能是屬於其他客戶或尚未綁客戶的料號）
            $.get(API_URL, { action: 'search_data', type: 'part', term: term }, function(res2) {
                $('#qbpLoading').hide();
                renderQbpResults(res2.success ? res2.data : [], term, true);
            });
        } else {
            $('#qbpLoading').hide();
            renderQbpResults(parts, term, false);
        }
    });
}

function renderQbpResults(parts, term, isFallback) {
    qbpParts = parts;
    const $area = $('#qbpResultArea').empty().show();
    let html = '';
    if (isFallback) html += '<div style="color:#a2703a;font-size:11px;margin-bottom:6px;">此客戶底下找不到符合的料號，以下是全範圍搜尋結果（可能屬於其他客戶）：</div>';

    if (parts.length === 0) {
        html += '<div style="color:#999;font-size:12px;margin-bottom:8px;">找不到符合的料號</div>';
    } else if (parts.length === 1) {
        qbpSelectedPart = parts[0];
        // 只找到一筆、而且料號名稱與原始料號文字完全相同 → 直接綁定，不用再按一次「確認綁定」。
        // 例外：全範圍退而求其次找到的那一筆若已經綁在「別的客戶」底下就不自動綁——
        // 那是跨客戶的判斷（別家的圖面/檢驗標準會一起接過來），一律交給使用者自己確認。
        const exact = String(parts[0].D_Setting_Id || '').trim().toUpperCase() === String(qbpOrigProductText || '').trim().toUpperCase();
        if (exact && (!isFallback || !parts[0].Client_Name)) { saveQuickBindPart(); return; }
        html += '<div><span class="label label-success"><i class="fa fa-check"></i> ' + parts[0].D_Setting_Id + (parts[0].Client_Name ? (' (' + parts[0].Client_Name + ')') : '') + '</span></div>';
    } else {
        html += '<div>';
        parts.forEach(function(p, i) {
            html += '<button type="button" class="btn btn-default btn-xs qbp-part-btn" style="margin:2px;" data-i="' + i + '">' + p.D_Setting_Id + (p.Client_Name ? (' (' + p.Client_Name + ')') : '') + '</button>';
        });
        html += '</div>';
    }

    html += '<div class="qt-quickform">' +
        '<input type="text" class="form-control input-sm qbp-new-no" placeholder="料號" value="' + String(term).replace(/"/g,'') + '">' +
        '<button type="button" class="btn btn-success btn-xs" onclick="submitQbpNewPart()"><i class="fa fa-plus"></i> 找不到？新增此料號' + (qbpClientId ? '（綁此客戶）' : '') + '</button>' +
        '<div class="qbp-new-err" style="color:#c0392b;font-size:11px;margin-top:3px;"></div>' +
        '</div>';

    $area.html(html);
    openMask('quickBindPartMask');
    $area.find('.qbp-part-btn').on('click', function() {
        $area.find('.qbp-part-btn').removeClass('btn-primary').addClass('btn-default');
        $(this).removeClass('btn-default').addClass('btn-primary');
        qbpSelectedPart = qbpParts[$(this).data('i')];
    });
    $('#qbpSaveBtn').toggle(parts.length > 0);
}

function submitQbpNewPart() {
    const $box = $('.qt-quickform');
    const no = $box.find('.qbp-new-no').val().trim();
    if (!no) { $box.find('.qbp-new-err').text('料號不可為空'); return; }
    $.post(API_URL, { action: 'save_part_info', part_no: no, type: 'N', customer_id: qbpClientId || '' }, function(res) {
        if (!res.success) { $box.find('.qbp-new-err').text(res.message || '建立失敗'); return; }
        qbpSelectedPart = { d_id: res.d_id, D_Setting_Id: no };
        saveQuickBindPart();
    });
}

function saveQuickBindPart() {
    if (!qbpSelectedPart) return;
    const boundItemId = qbpItemId, boundDId = qbpSelectedPart.d_id, boundProductText = qbpOrigProductText, boundClientId = qbpClientId;
    // 已轉正式的報價單走 qsedit_bind（驗權限＋留變更紀錄）；quick_bind_item_dsetting 一律擋下正式報價單
    const isFormal = qsIsFormalItem(boundItemId);
    $.post(API_URL, { action: isFormal ? 'qsedit_bind' : 'quick_bind_item_dsetting', item_id: boundItemId, d_id: boundDId }, function(res) {
        if (!res.success) { qtNotify('綁定失敗：' + res.message, 'err'); return; }
        const dSettingId = res.product_id || qbpSelectedPart.D_Setting_Id;
        Object.keys(qtItemsCache).forEach(function(qid) {
            qtItemsCache[qid].forEach(function(it) { if (String(it.item_id) === String(boundItemId)) { it.d_setting_d_id = boundDId; it.product_id = dSettingId; } });
        });
        closeMask('quickBindPartMask');
        const qid = findQuoteIdByItemId(boundItemId);
        if (qid) drawItems(qid, qtItemsCache[qid]);   // 跳窗開著同一張單時 drawItems 會順帶重畫跳窗
        refreshStatsOnly(boundItemId);
        // 「同料號的其他項目要不要一併綁定」只找 pending_review=1 的項目，
        // 從正式報價單這條路徑進來時一定是 0 筆，跳過不必多打一次 API
        if (!isFormal) checkBatchBindCandidates(boundProductText, boundClientId, boundDId, dSettingId, boundItemId);
        else qtNotify('已綁定料號ID #' + boundDId + '（' + dSettingId + '）', 'ok');
    });
}

// 綁定成功後，找出同料號文字＋同客戶、還沒綁定的其他項目，問是否一併綁定
function checkBatchBindCandidates(productText, clientId, dId, dSettingId, excludeItemId) {
    if (!productText) return;
    const params = { action: 'find_unbound_matches', product_text: productText, exclude_item_id: excludeItemId };
    if (clientId) params.client_id = clientId;
    $.get(API_URL, params, function(res) {
        if (!res.success || !res.data.length) return;
        bbCandidates = res.data;
        bbDId = dId; bbDSettingId = dSettingId;
        $('#bbCount').text(res.data.length);
        $('#bbProductText').text(productText);
        $('#bbTargetPart').text(dSettingId);
        let html = '';
        res.data.forEach(function(c, i) {
            html += '<tr><td><input type="checkbox" class="bb-chk" checked data-i="' + i + '"></td><td>' + c.quote_no + '</td><td>' + (c.specification || '') + '</td><td>' + c.quantity + '</td><td>' + c.unit_price + '</td></tr>';
        });
        $('#bbList').html(html);
        $('#bbCheckAll').prop('checked', true);
        openMask('batchBindMask');
    });
}

let bbCandidates = [], bbDId = null, bbDSettingId = '';
$(document).on('change', '#bbCheckAll', function() { $('.bb-chk').prop('checked', this.checked); });

function confirmBatchBind() {
    const ids = [];
    $('.bb-chk:checked').each(function() { ids.push(bbCandidates[$(this).data('i')].item_id); });
    if (!ids.length) { closeMask('batchBindMask'); return; }
    $.post(API_URL, { action: 'batch_bind_items_dsetting', item_ids: JSON.stringify(ids), d_id: bbDId }, function(res) {
        if (!res.success) { qtNotify('批次綁定失敗：' + res.message, 'err'); return; }
        const idSet = ids.map(String);
        const boundCandidates = bbCandidates.filter(function(c) { return idSet.indexOf(String(c.item_id)) !== -1; });

        // 更新已快取的項目明細（若該報價單卡片曾經渲染過）
        Object.keys(qtItemsCache).forEach(function(qid) {
            qtItemsCache[qid].forEach(function(it) { if (idSet.indexOf(String(it.item_id)) !== -1) { it.d_setting_d_id = bbDId; it.product_id = bbDSettingId; } });
        });

        // 只局部更新受影響的報價單卡片，不整頁重載，避免捲動位置/當前頁碼跳掉
        const byQuote = {};
        boundCandidates.forEach(function(c) { (byQuote[c.quote_id] = byQuote[c.quote_id] || []).push(c); });
        Object.keys(byQuote).forEach(function(qid) {
            if (qtItemsCache[qid]) {
                drawItems(qid, qtItemsCache[qid]);
                refreshStatsOnly(byQuote[qid][0].item_id);
            } else {
                // 該報價單卡片目前不在畫面上（尚未載入過明細），先更新統計數字，翻到那頁時會自然重新抓取正確明細
                const row = qtData.find(function(r) { return String(r.quote_id) === String(qid); });
                if (row) row.items_no_dsetting = Math.max(0, Number(row.items_no_dsetting) - byQuote[qid].length);
                renderStats();
            }
        });

        closeMask('batchBindMask');
    });
}

// Enter 鍵＝確認綁定（比照 NewOrder_Track.php 快速綁定 Modal；多選未選定時不觸發）
// 先 preventDefault+stopPropagation：eg_input_rules.js 的 containerOf() 認不得 .va-modal，會退化成把整個
// document.body 當成表單容器對整頁欄位做「Enter 跳下一欄」，導致跳窗內按 Enter 跳到頁面別處而不是送出。
$('#quickBindPartMask').on('keydown', function(e) {
    if (e.key !== 'Enter') return;
    e.preventDefault();
    e.stopPropagation();
    const $btn = $('#qbpSaveBtn');
    if (!$btn.is(':visible')) return;
    if (qbpParts.length > 1 && !qbpSelectedPart) return;
    saveQuickBindPart();
});

function openCustSwitch(quoteId, quoteNo, curName) {
    custSwitchQuoteId = quoteId;
    $('#custSwitchQuoteNo').text(quoteNo);
    $('#custSwitchCurrent').text(curName || '（未設定）');
    $('#custSwitchKw').val('');
    $('#custSwitchResults').hide().empty();
    custSwitchResults = [];
    $('#custNewForm').hide();
    $('#custNewId, #custNewName').val('');
    $('#custNewErr').text('');
    openMask('custSwitchMask');
}

let custSearchTimer = null;
let custSwitchResults = [];
$('#custSwitchKw').on('keyup', function(e) {
    if (e.key === 'Enter') return; // Enter 由下方 keydown 統一處理，避免重複觸發搜尋
    const kw = $(this).val().trim();
    clearTimeout(custSearchTimer);
    custSwitchResults = [];
    if (kw.length < 1) { $('#custSwitchResults').hide(); $('#custNewForm').hide(); return; }
    custSearchTimer = setTimeout(function() {
        $.get(API_URL, { action: 'search_data', type: 'customer', term: kw }, function(res) {
            const $r = $('#custSwitchResults');
            if (res.success && res.data.length) {
                custSwitchResults = res.data;
                let h = '';
                res.data.forEach(function(c, i) {
                    h += '<div class="qt-sr-item" data-i="' + i + '">' + c.customer + '　<small style="color:#aaa">' + c.customer_id + '</small></div>';
                });
                $r.html(h).show();
                $r.find('.qt-sr-item').on('click', function() {
                    const c = custSwitchResults[$(this).data('i')];
                    switchCustomer(c.customer_id, c.customer);
                });
                $('#custNewForm').hide();
            } else {
                $r.html('<div style="padding:5px 8px;color:#999;font-size:12px;">查無結果</div>').show();
                $('#custNewName').val(kw);
                $('#custNewForm').show();
            }
        });
    }, 300);
});

// Enter 鍵＝確認（唯一搜尋結果或已填妥新建表單時直接送出，比照 NewOrder_Track.php 快速綁定 Modal）
// 先 stopPropagation：eg_input_rules.js 的 containerOf() 認不得 .va-modal，會退化成把整個 document.body
// 當成表單容器、對整頁欄位做「Enter 跳下一欄」，導致跳窗內按 Enter 跳到頁面別處而不是送出。
$('#custSwitchMask').on('keydown', function(e) {
    if (e.key !== 'Enter') return;
    e.preventDefault();
    e.stopPropagation();
    if ($('#custNewForm').is(':visible')) {
        if ($('#custNewId').val().trim() && $('#custNewName').val().trim()) submitNewCustomer();
    } else if (custSwitchResults.length === 1) {
        switchCustomer(custSwitchResults[0].customer_id, custSwitchResults[0].customer);
    }
});

function submitNewCustomer() {
    const id = $('#custNewId').val().trim();
    const name = $('#custNewName').val().trim();
    if (!id || !name) { $('#custNewErr').text('客戶代碼與名稱都必填'); return; }
    $.post(API_URL, { action: 'save_customer', customer_id_new: id, customer_name_modal: name }, function(res) {
        if (!res.success) { $('#custNewErr').text(res.message || '建立失敗'); return; }
        switchCustomer(res.customer_id, name);
    });
}

function switchCustomer(customerId, customerName) {
    $.post(API_URL, { action: 'quick_switch_quote_customer', quote_id: custSwitchQuoteId, customer_id: customerId }, function(res) {
        if (!res.success) { qtNotify('切換失敗：' + res.message, 'err'); return; }
        closeMask('custSwitchMask');
        loadPendingList();
    });
}

function updateSelCount() {
    const n = $('.qt-row-chk:checked').length;
    $('#qtSelCount').text(n > 0 ? ('已選 ' + n + ' 張') : '');
}
$(document).on('change', '.qt-row-chk, #qtCheckAll', function() {
    if (this.id === 'qtCheckAll') $('.qt-row-chk:not(:disabled)').prop('checked', this.checked);
    updateSelCount();
});

function doConfirmTransfer(ids, doneMsg) {
    // 轉入成功後刻意「不」整頁重載：原本 loadPendingList() 會把頁碼歸零跳回第一頁，
    // 在第 8 頁處理到一半的人每轉一張就被丟回開頭。改成就地把轉走的那幾張從清單移除，
    // 停在原本的頁次與捲動位置繼續做（最後一張被移走造成頁數變少時才往前退一頁）。
    const keepPage   = qtPage;
    const keepScroll = window.scrollY;
    $.post(API_URL, { action: 'quick_confirm_transfer', quote_ids: JSON.stringify(ids) }, function(res) {
        if (!res.success) { qtNotify('轉入失敗：' + res.message, 'err'); return; }
        const gone = ids.map(String);
        qtData = qtData.filter(function(r){ return gone.indexOf(String(r.quote_id)) === -1; });
        gone.forEach(function(id){ delete qtItemsCache[id]; });
        populateYearFilter();
        populateCustFilter();
        renderStats();
        qtPage = keepPage;
        renderCards();                       // renderCards 內會把超出範圍的頁碼夾回最後一頁
        window.scrollTo(0, keepScroll);
        showQtToast(doneMsg || ('已轉入 ' + res.updated + ' 張報價單'));
    });
}

// 轉入成功用小提示帶過就好，不要用 alert 打斷連續作業（失敗才跳 alert）
// 全頁的訊息一律走右下角浮動提示，不用 alert（使用者要求：不要一直按 Enter 確認）。
// 三種語意：ok＝綠底（做完了）、warn＝橘底（擋下來的原因）、err＝紅底（失敗）。
// 多則會往上堆疊不互相覆蓋；預設 5 秒自動消失，內容長的自動延長，滑鼠移上去不會消失。
function qtNotify(msg, type) {
    let $wrap = $('#qtToastWrap');
    if (!$wrap.length) {
        $wrap = $('<div id="qtToastWrap" style="position:fixed;right:20px;bottom:24px;z-index:2000;' +
                  'display:flex;flex-direction:column-reverse;gap:8px;max-width:420px;"></div>').appendTo('body');
    }
    const c = { ok:   { bg:'#2e7d32', fg:'#fff' },
                warn: { bg:'#F0A24B', fg:'#4E2C0B' },
                err:  { bg:'#DD5138', fg:'#fff' } }[type || 'ok'] || { bg:'#2e7d32', fg:'#fff' };
    const $t = $('<div></div>').css({
        background: c.bg, color: c.fg, padding: '10px 16px', borderRadius: '6px', fontSize: '13px',
        boxShadow: '0 4px 12px rgba(0,0,0,.3)', whiteSpace: 'pre-line', lineHeight: '1.5', display: 'none'
    }).text(String(msg == null ? '' : msg)).appendTo($wrap);
    // 內容長的多留一點時間看（每 40 個字多 1 秒，最多 15 秒）
    const ms = Math.min(15000, 5000 + Math.floor(String(msg || '').length / 40) * 1000);
    let timer = setTimeout(function(){ $t.fadeOut(300, function(){ $t.remove(); }); }, ms);
    $t.on('mouseenter', function(){ clearTimeout(timer); })
      .on('mouseleave', function(){ timer = setTimeout(function(){ $t.fadeOut(300, function(){ $t.remove(); }); }, 2000); })
      .on('click', function(){ clearTimeout(timer); $t.fadeOut(150, function(){ $t.remove(); }); })
      .fadeIn(120);
}
function showQtToast(msg) { qtNotify(msg, 'ok'); }

function confirmTransferOne(quoteId, quoteNo) {
    const row = qtData.find(function(r){ return String(r.quote_id) === String(quoteId); });
    const gate = transferGate(row ? row.items_no_dsetting : 0, row ? row.item_count : 0, row ? row.items_no_process : 0);
    if (!gate.ok) { qtNotify('報價單 ' + quoteNo + ' 無法轉入正式報價單：\n' + gate.reason, 'warn'); return; }
    if (!confirm('確定要將報價單 ' + quoteNo + ' 轉入正式報價單嗎？轉入後將從本頁移除。')) return;
    doConfirmTransfer([quoteId]);
}

// ── 批次設定製程：把同一組製程一次套用到目前篩選範圍內的項目 ──
// 典型用法＝先用客戶下拉篩到某一家，該客戶的單製程多半相同，一次設完。
let bpState = { activeGid: null, selected: [] };

$('#btnBulkProc').on('click', function() {
    const rows = getFilteredData();
    if (!rows.length) { qtNotify('目前篩選範圍內沒有報價單。', 'warn'); return; }
    bpState = { activeGid: processTagTree.length ? processTagTree[0].group_id : null, selected: [] };
    const cust = $('#qtCustFilter').val();
    const custName = cust ? ($('#qtCustFilter option:selected').text().split('—')[0].trim()) : '全部客戶';
    $('#bpScopeText').text('年份：' + ($('#qtYearFilter').val() || '全部') + '　客戶：' + custName + '　報價單：' + rows.length + ' 張');
    $('#bpScopeAllCnt').text(rows.length);
    $('#bpScopePageCnt').text(qtPageRows.length);
    $('input[name="bpTarget"][value="unset"]').prop('checked', true);
    $('input[name="bpScope"][value="filtered"]').prop('checked', true);
    renderBpTags();
    updateBpCount();
    openMask('bulkProcMask');
});

function renderBpTags() {
    let l1 = '<div class="qt-proc-l1">';
    processTagTree.forEach(function(g) {
        l1 += '<button type="button" class="' + (g.group_id === bpState.activeGid ? 'active' : '') + '" onclick="bpSetGroup(' + g.group_id + ')">' + g.group_name + '</button>';
    });
    l1 += '</div>';
    let l2 = '<div class="qt-proc-l2" style="margin-top:4px;">';
    const g = processTagTree.find(function(x){ return x.group_id === bpState.activeGid; });
    if (g) (g.sub_tags || []).forEach(function(st) {
        l2 += '<button type="button" class="' + (bpState.selected.indexOf(st.sub_tag_id) !== -1 ? 'active' : '') + '" onclick="bpToggle(' + st.sub_tag_id + ')">' + st.sub_tag_name + '</button>';
    });
    l2 += '</div>';
    let chips = '<div class="qt-proc-chips">';
    bpState.selected.forEach(function(sid) {
        let nm = '';
        processTagTree.forEach(function(g2){ (g2.sub_tags||[]).forEach(function(st){ if (st.sub_tag_id === sid) nm = st.sub_tag_name; }); });
        chips += '<span class="qt-proc-chip">' + nm + '<span class="x" onclick="bpToggle(' + sid + ')">×</span></span>';
    });
    chips += '</div>';
    $('#bpTagArea').html(l1 + l2 + chips);
}
function bpSetGroup(gid) { bpState.activeGid = gid; renderBpTags(); }
function bpToggle(sid) {
    const i = bpState.selected.indexOf(sid);
    if (i === -1) bpState.selected.push(sid); else bpState.selected.splice(i, 1);
    renderBpTags();
}

// 套用範圍：預設「目前篩選的全部報價單」（可能跨很多頁），也可以只套用到目前這一頁——
// 先套一頁確認結果對不對，比一口氣套用幾百張安全。
function getBpRows() {
    return $('input[name="bpScope"]:checked').val() === 'page' ? qtPageRows : getFilteredData();
}

// 影響筆數＝選定範圍內的全部項目（選「篩選全部」時不是只算目前這一頁），用清單上的統計數字加總，
// 不必把每張報價單的明細都抓回來；實際要動哪些項目由後端自己挑（見 quick_set_process_bulk）
function updateBpCount() {
    const onlyUnset = $('input[name="bpTarget"]:checked').val() === 'unset';
    const n = getBpRows().reduce(function(a, r) {
        return a + Number(onlyUnset ? r.items_no_process : r.item_count);
    }, 0);
    $('#bpCount').text(n);
}
$(document).on('change', 'input[name="bpTarget"],input[name="bpScope"]', updateBpCount);
$(document).on('change', '#kwIncludeSet', runKwScan);

function submitBulkProc() {
    if (!bpState.selected.length) { qtNotify('請先選擇要套用的製程標籤。', 'warn'); return; }
    const onlyUnset = $('input[name="bpTarget"]:checked').val() === 'unset';
    const onlyPage  = $('input[name="bpScope"]:checked').val() === 'page';
    const rows = getBpRows();
    if (!rows.length) { qtNotify(onlyPage ? '目前這一頁沒有報價單。' : '目前篩選範圍內沒有報價單。', 'warn'); return; }
    const est = $('#bpCount').text();
    if (!confirm('將把選定的製程套用到' + (onlyPage ? '目前這一頁的 ' : '') + rows.length + ' 張報價單、約 ' + est + ' 筆項目' +
                 (onlyUnset ? '（只有還沒設定製程的）' : '（會覆蓋原本已設定的）') + '。\n\n確定要執行嗎？')) return;

    const $btn = $('#bpSubmitBtn').prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> 處理中…');
    const qids = rows.map(function(r){ return Number(r.quote_id); });
    $.post(API_URL, { action: 'quick_set_process_bulk', quote_ids: JSON.stringify(qids),
                      only_unset: onlyUnset ? '1' : '0', sub_tag_ids: bpState.selected.join(',') }, function(res) {
        $btn.prop('disabled', false).html('<i class="fa fa-check"></i> 套用');
        if (!res.success) { qtNotify('批次設定製程失敗：' + res.message, 'err'); return; }
        closeMask('bulkProcMask');
        showQtToast('已設定 ' + res.updated + ' 筆項目的製程');
        // 動到的範圍可能很大，快取一律作廢重抓，避免畫面與資料庫不一致
        qtItemsCache = {};
        qtProcState  = {};
        const keepPage = qtPage, keepScroll = window.scrollY;
        loadPendingList(function(){ qtPage = keepPage; renderCards(); window.scrollTo(0, keepScroll); });
    });
}

// 這些項目的製程狀態變了，清掉舊的畫面狀態讓它依新的 process_notes 重畫
function clearProcStateForQuote(qid) {
    (qtItemsCache[qid] || []).forEach(function(it){ delete qtProcState[it.item_id]; });
}


// 頁面最上方的一鍵：把目前年份篩選範圍內所有還沒綁完料號的報價單一次做完。
// 刻意不做成「一進頁面自動跑」——這個動作會在料號主檔建立新料號，是改不回來的，
// 每次開頁就自動建立料號太危險（例如某張單的客戶設錯，會一口氣建出一批掛錯客戶的料號）。
$('#btnBatchAutoBind').on('click', function() {
    const rows = getFilteredData().filter(function(r){ return Number(r.items_no_dsetting) > 0; });
    if (!rows.length) { qtNotify('目前篩選範圍內沒有需要綁定料號的報價單。', 'warn'); return; }
    const noCust = rows.filter(function(r){ return !r.client_id; });
    const items  = rows.reduce(function(a, r){ return a + Number(r.items_no_dsetting); }, 0);
    const scope  = $('#qtYearFilter').val() ? ($('#qtYearFilter').val() + ' 年') : '全部年份';
    let msg = '將對「' + scope + '」範圍內的 ' + rows.length + ' 張報價單、共 ' + items + ' 筆未綁定項目自動建立並綁定料號。\n\n';
    msg += '處理規則：\n・依料號文字先找既有料號（先找該單客戶的，再找沒綁客戶的）\n・都找不到才以該單客戶新建一筆\n・完全同名的既有料號超過一筆時不自動綁，會列出來\n';
    if (noCust.length) msg += '\n其中 ' + noCust.length + ' 張還沒設定客戶，會跳過不處理。\n';
    msg += '\n這會在料號主檔建立新料號（建立後不會自動刪除），確定要執行嗎？';
    if (!confirm(msg)) return;

    const $b = $(this).prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> 處理中，請稍候…');
    const ids = rows.map(function(r){ return Number(r.quote_id); });
    $.post(API_URL, { action: 'quick_autobind_quote', quote_ids: JSON.stringify(ids) }, function(res) {
        $b.prop('disabled', false).html('<i class="fa fa-magic"></i> 一鍵建立並綁定料號（全部）');
        if (!res.success) { qtNotify('自動建立並綁定失敗：' + res.message, 'err'); return; }
        let m = '已處理 ' + res.quotes + ' 張報價單，綁定 ' + res.bound + ' 筆項目。';
        if (res.created)   m += '\n新建料號 ' + res.created + ' 筆';
        if (res.reused)    m += '\n沿用既有料號 ' + res.reused + ' 筆';
        if (res.skipped)   m += '\n略過 ' + res.skipped + ' 筆（料號欄是空的）';
        if (res.ambiguous) m += '\n\n有 ' + res.ambiguous + ' 筆因為主檔裡存在多筆完全同名的料號而沒有自動綁定，\n請用該列的「快速綁定」自行挑選：\n' + res.ambiguous_nos.join('、');
        if (res.issue_count) m += '\n\n以下 ' + res.issue_count + ' 張沒有處理：\n' + res.issues.map(function(i){ return '・' + i.quote_no + '：' + i.reason; }).join('\n');
        qtNotify(m, 'ok');
        loadPendingList();
    });
});

$('#btnBatchConfirm').on('click', function() {
    const ids = $('.qt-row-chk:checked').map(function(){ return Number($(this).val()); }).get();
    if (!ids.length) { qtNotify('請先勾選要轉入正式報價單的項目', 'warn'); return; }
    const blocked = [];
    ids.forEach(function(id) {
        const row = qtData.find(function(r){ return Number(r.quote_id) === Number(id); });
        if (!row) return;
        const g = transferGate(row.items_no_dsetting, row.item_count, row.items_no_process);
        if (!g.ok) blocked.push('・' + row.quote_no + '：' + g.reason.replace('，補齊後才能轉入正式報價單', ''));
    });
    if (blocked.length) {
        qtNotify('以下 ' + blocked.length + ' 張報價單還沒補齊，不可轉入正式報價單：\n' + blocked.join('\n') + '\n\n請先補齊料號ID與製程後再轉入。', 'warn');
        return;
    }
    if (!confirm('確定要將這 ' + ids.length + ' 張報價單轉入正式報價單清單嗎？轉入後將從本頁移除。')) return;
    doConfirmTransfer(ids);
});

// ══════════════════════════════════════════════════════════════════
// 關鍵字自動偵測製程：依規格文字的規則建議標籤 → 依「建議的標籤組合」分組 → 人工確認後套用
// 系統只建議、絕不自動套用（「泓創綠能」與「泓創綠能科技」那種同理：像不代表是）。
// ══════════════════════════════════════════════════════════════════
let kwGroups = [];          // 後端回來的分組結果
let kwChecked = {};         // item_id => true（勾選狀態，跨分組共用一份）

$('#btnKwScan').on('click', function() {
    const rows = getFilteredData();
    if (!rows.length) { qtNotify('目前篩選範圍內沒有報價單。', 'warn'); return; }
    $('#kwScopeAllCnt').text(rows.length);
    $('#kwScopePageCnt').text(qtPageRows.length);
    $('#kwScopeYearCnt').text(qtData.length);
    $('input[name="kwScope"][value="filtered"]').prop('checked', true);
    $('#kwGroups').html('');
    $('#kwScanSummary').html('');
    openMask('kwScanMask');
    runKwScan();
});

function kwScanRows() {
    const sc = $('input[name="kwScope"]:checked').val();
    if (sc === 'page') return qtPageRows;
    if (sc === 'all')  return qtData;          // 全部年份＝完全不套用畫面上的篩選
    return getFilteredData();
}

function runKwScan() {
    const rows = kwScanRows();
    const cust = $('#qtCustFilter').val();
    const custName = cust ? ($('#qtCustFilter option:selected').text().split('—')[0].trim()) : '全部客戶';
    $('#kwScanScope').text('年份：' + ($('#qtYearFilter').val() || '全部') + '　客戶：' + custName + '　掃描 ' + rows.length + ' 張報價單');
    $('#kwGroups').html('<div style="color:#999;padding:14px;"><i class="fa fa-spinner fa-spin"></i> 偵測中…</div>');
    const onlyUnset = !$('#kwIncludeSet').is(':checked');
    const scopeAll = $('input[name="kwScope"]:checked').val() === 'all';
    $.post(API_URL, { action: 'qkw_scan', quote_ids: JSON.stringify(scopeAll ? [] : rows.map(function(r){ return Number(r.quote_id); })),
                      only_unset: onlyUnset ? '1' : '0' }, function(res) {
        if (!res.success) { $('#kwGroups').html('偵測失敗：' + (res.message || '')); return; }
        kwGroups = res.data.groups || [];
        kwChecked = {};
        // 預設一個都不勾（使用者要求）：套用會直接寫進資料，全部先勾起來很容易一按就整批套用出去。
        // 要整批確認請按「全部勾選」，或用「套用到這裡為止」逐段推進。
        $('#kwScanSummary').html(res.data.rules === 0
            ? '<span style="color:#DD5138;">尚未設定任何關鍵字規則，請先按工具列的「規則設定」新增。</span>'
            : ('掃描 ' + res.data.scanned + ' 筆未設定製程的項目，命中 <b>' + res.data.matched + '</b> 筆，共 ' + kwGroups.length + ' 種建議組合（使用 ' + res.data.rules + ' 條規則）' +
               (function(){
                   const c = kwGroups.filter(function(g){ return Number(g.conflict); });
                   if (!c.length) return '';
                   const n = c.reduce(function(a, g){ return a + g.count; }, 0);
                   return '<br><span style="color:#DD5138;">其中 <b>' + c.length + '</b> 種（' + n + ' 筆）同時命中多條規則、要帶的標籤不一樣，' +
                          '已在該組底下列出候選並預選建議值，<b>套用前請確認選的是哪一組</b>。</span>';
               })()));
        renderKwGroups();
    });
}

function renderKwGroups() {
    // 重畫前先記住「哪幾組是展開的」與捲動位置：套用完之後如果整個收合、捲回最上面，
    // 使用者會以為勾選被清掉了（實際上 kwChecked 還在），做到一半的確認等於被打斷
    const openKeys = {}, innerTop = {};
    $('#kwGroups .kw-group.open').each(function() {
        const k = $(this).attr('data-key');
        openKeys[k] = true;
        // 每一組的逐筆清單自己也是捲動區（max-height:280px），只還原外層的話
        // 會彈回該組最上面——使用者回報「跳掉、又顯示到某標籤建議的最上面」就是這個
        innerTop[k] = $(this).find('.kw-group-body').scrollTop() || 0;
    });
    const $sc = $('#kwScanMask .m-body');
    const keepTop = $sc.scrollTop();
    if (!kwGroups.length) { $('#kwGroups').html('<div style="color:#999;padding:14px;">沒有任何項目命中規則。</div>'); updateKwSel(); return; }
    let html = '';
    kwGroups.forEach(function(g, gi) {
        const checkedN = g.items.filter(function(it){ return kwChecked[it.item_id]; }).length;
        const hadN = g.items.filter(function(it){ return Number(it.had); }).length;
        html += '<div class="kw-group" id="kwG' + gi + '" data-key="' + escapeQt(g.key) + '">' +
            '<div class="kw-group-head" onclick="kwToggleOpen(' + gi + ')">' +
                '<input type="checkbox" onclick="event.stopPropagation();kwToggleGroup(' + gi + ',this.checked)" ' +
                    (checkedN === g.items.length ? 'checked' : '') + ' id="kwGChk' + gi + '">' +
                '<span class="kw-label" id="kwGLbl' + gi + '">' + kwGroupLabelHtml(g) + '</span>' +
                '<button type="button" class="btn btn-default btn-xs" title="直接改這一組要帶入的製程標籤（不會改到規則）" ' +
                    'onclick="event.stopPropagation();kwEditGroupTags(' + gi + ')"><i class="fa fa-pencil"></i> 改標籤</button>' +
                '<span style="color:#8a5a2b;" id="kwGCnt' + gi + '">' + g.count + ' 筆</span>' +
                (hadN ? '<span class="qt-badge warn">其中 ' + hadN + ' 筆原本已有設定，套用會覆蓋</span>' : '') +
                '<span class="kw-rules">命中規則：' + escapeQt((g.rules || []).join('、')) + '</span>' +
                '<span style="margin-left:auto;font-size:11px;color:#a2703a;" id="kwGSel' + gi + '">已勾 ' + checkedN + '</span>' +
                '<i class="fa fa-caret-down"></i>' +
            '</div>' +
            kwOptionsHtml(g, gi) +
            '<div class="kw-group-body" id="kwGBody' + gi + '"></div>' +
        '</div>';
    });
    $('#kwGroups').html(html);
    // 還原展開狀態與捲動位置（逐筆清單是展開時才畫的，所以要一併補畫回來）
    kwGroups.forEach(function(g, gi) {
        if (!openKeys[g.key]) return;
        kwDrawItems(gi);
        $('#kwG' + gi).addClass('open').data('drawn', 1);
        if (innerTop[g.key]) $('#kwGBody' + gi).scrollTop(innerTop[g.key]);
    });
    if (keepTop) $sc.scrollTop(keepTop);
    updateKwSel();
}

function kwGroupLabelHtml(g) {
    return (g.kind === 'note' ? '<span class="qt-badge note">備註</span> ' : '') +
           (Number(g.custom) ? '<span class="qt-badge ok">自訂</span> ' : '') + escapeQt(g.label);
}

// 一筆規格同時命中多條規則、而且各條要帶的標籤不一樣時，**不自作主張**取聯集或砍掉哪一條，
// 一律把候選列出來讓使用者選；系統只把「比較精確的那個」預選起來（短關鍵字被長關鍵字包住＝讓位）。
function kwOptionsHtml(g, gi) {
    if (!Number(g.conflict) || !(g.options || []).length) return '';
    let h = '<div class="kw-opts"><div class="kw-opts-hd"><i class="fa fa-question-circle"></i> ' +
            '這批同時命中 <b>' + (g.rules || []).length + '</b> 條規則、而且要帶的標籤不一樣，請選擇要帶入哪一組：</div>';
    g.options.forEach(function(o, oi) {
        const on = Number(g.pick != null ? g.pick : g.rec) === oi;
        h += '<label class="kw-opt' + (on ? ' on' : '') + '" id="kwOpt' + gi + '_' + oi + '">' +
             '<input type="radio" name="kwOpt' + gi + '" class="kw-opt-radio" data-gi="' + gi + '" data-oi="' + oi + '"' +
             (on ? ' checked' : '') + '> ' +
             '<b>' + (o.kind === 'note' ? '帶入備註' : escapeQt(o.label)) + '</b>' +
             (Number(o.recommend) ? ' <span class="qt-badge ok">建議</span>' : '') +
             ' <span class="d">' + escapeQt(o.desc || '') + '</span></label>';
    });
    return h + '</div>';
}

// 選了哪個候選就換掉這一組要套用的內容（套用時讀的是 g.kind / g.sub_tag_ids）
$(document).on('change', '.kw-opt-radio', function() {
    const gi = Number($(this).data('gi')), oi = Number($(this).data('oi'));
    const g = kwGroups[gi]; if (!g || !g.options || !g.options[oi]) return;
    const o = g.options[oi];
    g.pick = oi; g.kind = o.kind; g.sub_tag_ids = o.sub_tag_ids; g.label = o.label;
    $('#kwGLbl' + gi).html(kwGroupLabelHtml(g));
    g.options.forEach(function(_, i){ $('#kwOpt' + gi + '_' + i).toggleClass('on', i === oi); });
});

// 逐筆清單很大（單一組可能三千筆），展開時才畫，避免一次塞進 DOM 卡住整個跳窗
function kwToggleOpen(gi) {
    if (kwPickMode) { kwApplyUpto(gi); return; }   // 指定模式下點分組列＝以這一組為界，不是展開
    const $g = $('#kwG' + gi);
    const open = $g.hasClass('open');
    if (!open && !$g.data('drawn')) { kwDrawItems(gi); $g.data('drawn', 1); }
    $g.toggleClass('open', !open);
}

function kwDrawItems(gi) {
    const g = kwGroups[gi];
    let h = '<table class="kw-item-table">';
    g.items.forEach(function(it) {
        h += '<tr>' +
             '<td style="width:66px;">' + (Number(it.had) ? '<span class="qt-badge warn">會覆蓋</span>' : '') + '</td>' +
             '<td style="width:120px;color:#8a5a2b;">' + escapeQt(it.quote_no) + '</td>' +
             '<td style="width:110px;">' + escapeQt(it.client_name || '') + '</td>' +
             '<td style="width:150px;">' + partLinkHtml(it.product_id, it.d_setting_d_id) + '</td>' +
             '<td>' + escapeQt(it.spec || '') + '</td>' +
             '<td style="width:56px;text-align:center;white-space:nowrap;">' +
                 '<span class="kw-grip" draggable="true" data-id="' + it.item_id + '" title="拖到右側「批次標籤面板」">&#9776;</span>' +
                 '<input type="checkbox" class="kw-item-chk" data-gi="' + gi + '" value="' + it.item_id + '"' +
                 (kwChecked[it.item_id] ? ' checked' : '') + '></td></tr>';
    });
    $('#kwGBody' + gi).html(h + '</table>');
}

$(document).on('change', '.kw-item-chk', function() {
    kwChecked[this.value] = this.checked;
    const gi = Number($(this).data('gi'));
    kwSyncGroupHead(gi);
    updateKwSel();
});

function kwSyncGroupHead(gi) {
    const g = kwGroups[gi];
    const n = g.items.filter(function(it){ return kwChecked[it.item_id]; }).length;
    $('#kwGChk' + gi).prop('checked', n === g.items.length).prop('indeterminate', n > 0 && n < g.items.length);
    $('#kwGSel' + gi).text('已勾 ' + n);
}

function kwToggleGroup(gi, on) {
    kwGroups[gi].items.forEach(function(it){ kwChecked[it.item_id] = !!on; });
    $('#kwGBody' + gi).find('.kw-item-chk').prop('checked', !!on);
    kwSyncGroupHead(gi);
    updateKwSel();
}

function kwSelectAll(on) {
    kwGroups.forEach(function(g, gi){ kwToggleGroup(gi, on); });
}

function updateKwSel() {
    let n = 0;
    Object.keys(kwChecked).forEach(function(k){ if (kwChecked[k]) n++; });
    $('#kwSelCount').text(n);
    $('#kwApplyBtn').prop('disabled', n === 0);
    kwSideSync();
}

function submitKwApply(okFn) {
    const batches = [];
    const appliedSet = {};
    let total = 0;
    kwGroups.forEach(function(g, gi) {
        // okFn＝「套用到這裡為止」用的界線判斷；沒給就是全部已勾選的
        const ids = g.items.filter(function(it){ return kwChecked[it.item_id] && (!okFn || okFn(it, gi)); })
                           .map(function(it){ return it.item_id; });
        if (!ids.length) return;
        ids.forEach(function(id){ appliedSet[id] = true; });
        total += ids.length;
        batches.push(g.kind === 'note' ? { to_note: 1, item_ids: ids } : { sub_tag_ids: g.sub_tag_ids, item_ids: ids });
    });
    if (!total) { qtNotify('沒有勾選任何項目。', 'warn'); return; }
    if (!confirm('將把確認過的建議套用到 ' + total + ' 筆項目（' + batches.length + ' 種組合）。\n\n確定要執行嗎？')) return;
    const $btn = $('#kwApplyBtn').prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> 套用中…');
    $.post(API_URL, { action: 'qkw_apply', batches: JSON.stringify(batches) }, function(res) {
        $btn.prop('disabled', false).html('<i class="fa fa-check"></i> 套用已勾選的項目');
        if (!res.success) { qtNotify('套用失敗：' + res.message, 'err'); return; }
        // 刻意不重載整份清單（會把畫面捲回去、跳窗也關掉，沒辦法連續確認下一組）：
        // 直接就地把套用掉的項目從分組裡移除，並更新受影響的那幾張卡片
        const applied = [];
        kwGroups.forEach(function(g) {
            g.items.forEach(function(it){ if (appliedSet[it.item_id]) applied.push(it); });
        });
        kwApplyLocalUpdate(applied);
        kwGroups.forEach(function(g) {
            g.items = g.items.filter(function(it){ return !appliedSet[it.item_id]; });
            g.count = g.items.length;
        });
        kwGroups = kwGroups.filter(function(g){ return g.count > 0; });
        applied.forEach(function(it){ delete kwChecked[it.item_id]; });
        renderKwGroups();
        $('#kwScanSummary').html('已套用 <b>' + res.data.items + '</b> 筆；剩下 ' + kwGroups.length +
            ' 種建議組合、' + kwGroups.reduce(function(a, g){ return a + g.count; }, 0) + ' 筆待確認');
        showQtToast('已套用 ' + res.data.items + ' 筆項目' + (res.data.note_quotes ? ('，' + res.data.note_quotes + ' 張報價單已更新備註') : ''));
    });
}

// 就地更新：把剛套用掉的項目反映到清單統計與卡片上，不重抓整份清單
function kwApplyLocalUpdate(appliedItems) {
    const dec = {};      // quote_id => 這次真的從「未設定」變成「已設定」的筆數
    appliedItems.forEach(function(it) {
        if (Number(it.had)) return;            // 原本就有設定的不影響完成度統計
        dec[it.quote_id] = (dec[it.quote_id] || 0) + 1;
    });
    Object.keys(dec).forEach(function(qid) {
        const row = qtData.find(function(r){ return String(r.quote_id) === String(qid); });
        if (row) row.items_no_process = Math.max(0, Number(row.items_no_process) - dec[qid]);
        // 這張單的明細快取一定過期了；卡片還在畫面上就重抓它一張，不在就等下次展開時自然重抓。
        // 順序很重要：qtProcState 要在清掉 qtItemsCache **之前**依快取內容清除，
        // 先 delete 快取的話這一圈永遠是空的＝舊的標籤選取狀態留著，
        // 重抓回來的列會照舊狀態畫出來，看起來就像「套用了但畫面沒更新」
        (qtItemsCache[qid] || []).forEach(function(it){ delete qtProcState[it.item_id]; });
        delete qtItemsCache[qid];
        if ($('.qt-card[data-qid="' + qid + '"]').length) renderItemBody(qid);
        refreshCardBadges(qid);
    });
    renderStats();
    updateReadyCount();
}

// 依 qtData 上的統計重畫某一張卡片的完成度徽章與轉入閘門（不動其他卡片、不重載清單）
function refreshCardBadges(qid) {
    const row = qtData.find(function(r){ return String(r.quote_id) === String(qid); });
    if (!row) return;
    const noDs = Number(row.items_no_dsetting), noPc = Number(row.items_no_process), cnt = Number(row.item_count);
    $('.qt-card[data-qid="' + qid + '"] .qt-badge-cell').html(
        (noDs === 0 ? '<span class="qt-badge ok">料號ID已綁定</span>' : '<span class="qt-badge warn">料號ID缺 ' + noDs + '/' + cnt + '</span>') +
        (noPc === 0 ? '<span class="qt-badge ok">製程已設定</span>' : '<span class="qt-badge warn">製程缺 ' + noPc + '/' + cnt + '</span>'));
    applyTransferGate(qid, noDs, cnt, noPc);
}

// ── 關鍵字規則設定 ─────────────────────────────────────────
let krRules = [], krTagSel = [], krCustSel = {};

$('#btnKwRules').on('click', function() { openMask('kwRuleMask'); krLoad(); });

function krLoad() {
    $.get(API_URL, { action: 'qkw_rule_list' }, function(res) {
        if (!res.success) { qtNotify('讀取規則失敗：' + (res.message || ''), 'err'); return; }
        krRules = res.data || [];
        krRenderRows(res.tags || {});
        krResetForm();
    });
}

// 規則已經 50 條以上，整份列出來根本找不到要改的那條，所以列表可搜尋＋自己捲動（表頭釘住）
let krTagNames = {};
function krRenderRows(tagNames) {
    if (tagNames) krTagNames = tagNames;
    const kw = String($('#krFilter').val() || '').trim().toLowerCase();
    const onlyActive = $('#krOnlyActive').is(':checked');
    const editing = Number($('#krRuleId').val() || 0);
    const rows = krRules.filter(function(r) {
        if (onlyActive && !Number(r.is_active)) return false;
        if (!kw) return true;
        const tagTxt = String(r.sub_tag_ids || '').split(',').filter(Boolean)
            .map(function(id){ return krTagNames[id] || ''; }).join(' ');
        // 正在編輯的那條永遠留著，不然打字篩掉之後會看不到自己在改哪一條
        return Number(r.rule_id) === editing ||
               [r.rule_name, r.include_kw, r.exclude_kw, r.customer_ids, tagTxt].join(' ').toLowerCase().indexOf(kw) !== -1;
    });
    $('#krCount').text(rows.length === krRules.length ? ('共 ' + krRules.length + ' 條規則')
                                                     : ('符合 ' + rows.length + ' 條／共 ' + krRules.length + ' 條'));
    if (!rows.length) {
        $('#kwRuleRows').html('<tr><td colspan="6" style="color:#999;padding:8px;">' +
            (krRules.length ? '沒有符合搜尋條件的規則' : '尚未設定任何規則') + '</td></tr>');
        return;
    }
    let h = '';
    rows.forEach(function(r) {
        const tags = String(r.sub_tag_ids || '').split(',').filter(Boolean)
            .map(function(id){ return krTagNames[id] || ('#' + id); }).join('、');
        h += '<tr class="kw-rule-row" id="krRow' + r.rule_id + '"' +
             (Number(r.rule_id) === editing ? ' style="background:#F7E0BD;"' : '') + '>' +
            '<td>' + escapeQt(r.rule_name) + (Number(r.is_active) ? '' : ' <span class="qt-badge warn">停用</span>') + '</td>' +
            '<td>' + escapeQt(r.include_kw) +
                (String(r.include_kw).indexOf(',') >= 0
                    ? ' <span class="qt-badge ' + (r.include_mode === 'any' ? 'ok' : 'warn') + '">' +
                      (r.include_mode === 'any' ? '任一即可' : '全部都要含') + '</span>' : '') + '</td>' +
            '<td>' + escapeQt(r.exclude_kw) + '</td>' +
            '<td>' + (r.customer_ids ? escapeQt(r.customer_ids) : '<span style="color:#888;">通用</span>') + '</td>' +
            '<td>' + (Number(r.to_note) ? '<span class="qt-badge note">備註</span>' : escapeQt(tags)) + '</td>' +
            '<td><a href="javascript:void(0)" onclick="krEdit(' + r.rule_id + ')">編輯</a>　' +
                '<a href="javascript:void(0)" style="color:#DD5138;" onclick="krDelete(' + r.rule_id + ')">刪除</a></td>' +
        '</tr>';
    });
    $('#kwRuleRows').html(h);
}

// 與項目列上的製程選擇器同一種操作方式：先點大類、再點子標籤，已選的顯示在下方（可按 × 移除）
let krActiveGid = null;
function krRenderTagPicker() {
    if (krActiveGid === null && processTagTree.length) krActiveGid = processTagTree[0].group_id;
    let l1 = '<div class="qt-proc-l1">';
    processTagTree.forEach(function(g) {
        l1 += '<button type="button" class="' + (g.group_id === krActiveGid ? 'active' : '') +
              '" onclick="krSetGroup(' + g.group_id + ')">' + escapeQt(g.group_name) + '</button>';
    });
    l1 += '</div>';
    let l2 = '<div class="qt-proc-l2" style="margin-top:3px;">';
    const g = processTagTree.find(function(x){ return x.group_id === krActiveGid; });
    if (g) (g.sub_tags || []).forEach(function(st) {
        l2 += '<button type="button" class="' + (krTagSel.indexOf(st.sub_tag_id) !== -1 ? 'active' : '') +
              '" onclick="krToggleTag(' + st.sub_tag_id + ')">' + escapeQt(st.sub_tag_name) + '</button>';
    });
    l2 += '</div>';
    let chips = '<div class="qt-proc-chips" style="margin-top:4px;">';
    if (!krTagSel.length) {
        chips += '<span style="color:#888;">尚未選擇任何製程標籤</span>';
    } else {
        chips += '<span style="color:#8a5a2b;margin-right:4px;">已選：</span>';
        krTagSel.forEach(function(sid) {
            let nm = String(sid);
            processTagTree.forEach(function(g2){ (g2.sub_tags||[]).forEach(function(st){ if (st.sub_tag_id === sid) nm = st.sub_tag_name; }); });
            chips += '<span class="qt-proc-chip">' + escapeQt(nm) + '<span class="x" onclick="krToggleTag(' + sid + ')">&times;</span></span>';
        });
    }
    chips += '</div>';
    $('#krTagArea').html(l1 + l2 + chips);
}
function krSetGroup(gid) { krActiveGid = gid; krRenderTagPicker(); }

// 即時試算：邊打邊算「這條規則會命中幾筆」，避免存完才發現逗號語意搞錯、一筆都沒中
let krPvTimer = null;
function krPreview() {
    clearTimeout(krPvTimer);
    krPvTimer = setTimeout(function() {
        const inc = $('#krInc').val().trim();
        if (!inc) { $('#krPreview').text(''); return; }
        $('#krPreview').text('試算中…');
        $.post(API_URL, { action: 'qkw_rule_preview', include_kw: inc,
                          include_mode: $('input[name="krIncMode"]:checked').val(),
                          exclude_kw: $('#krExc').val().trim(),
                          customer_ids: Object.keys(krCustSel).join(',') }, function(res) {
            if (!res.success) { $('#krPreview').text(''); return; }
            const d = res.data;
            if (!d.matched) {
                $('#krPreview').html('<span style="color:#DD5138;">目前尚待確認的資料裡<b>一筆都沒有命中</b>' +
                    '——如果你要表達的是「這些字其中一個」，請把上面切成「任一即可」。</span>');
                return;
            }
            $('#krPreview').html('這條規則會命中 <b>' + d.matched + '</b> 筆（其中 <b>' + d.unset +
                '</b> 筆還沒設定製程）　例：' + d.samples.map(escapeQt).join(' ｜ '));
        });
    }, 350);
}
$(document).on('input', '#krInc,#krExc', krPreview);
$(document).on('change', 'input[name="krIncMode"]', krPreview);

function krToggleTag(sid) {
    const i = krTagSel.indexOf(sid);
    if (i === -1) krTagSel.push(sid); else krTagSel.splice(i, 1);
    if (krTagSel.length) $('#krToNote').prop('checked', false);
    krRenderTagPicker();
    krValidate();
}

// 客戶候選＝目前尚待確認的報價單實際出現過的客戶（與工具列下拉同一份來源）
function krRenderCustBox(filter) {
    const map = {};
    qtData.forEach(function(r) {
        const id = String(r.client_id || '');
        if (!id) return;
        if (!map[id]) map[id] = { id: id, name: r.client_name || '' };
    });
    const kw = String(filter || '').trim().toLowerCase();
    let h = '';
    Object.keys(map).sort().forEach(function(id) {
        const txt = map[id].name + '（' + id + '）';
        if (kw && txt.toLowerCase().indexOf(kw) === -1 && !krCustSel[id]) return;
        h += '<label style="display:block;"><input type="checkbox" class="kr-cust" value="' + id + '"' +
             (krCustSel[id] ? ' checked' : '') + '> ' + escapeQt(txt) + '</label>';
    });
    $('#krCustBox').html(h || '<span style="color:#999;">沒有符合的客戶</span>');
}
$(document).on('input', '#krCustFilter', function(){ krRenderCustBox(this.value); });
$(document).on('change', '.kr-cust', function(){ if (this.checked) krCustSel[this.value] = true; else delete krCustSel[this.value]; krPreview(); });
$(document).on('change', '#krToNote', function(){ if (this.checked) { krTagSel = []; krRenderTagPicker(); } krValidate(); });
$(document).on('input', '#krName,#krInc', krValidate);

// 前端即時驗證，後端 qkw_rule_validate() 同一套規則再擋一次（鐵律8）
function krValidate() {
    let ok = true;
    const name = $('#krName').val().trim(), inc = $('#krInc').val().trim();
    $('#krNameErr').text(name ? '' : '請填規則名稱'); if (!name) ok = false;
    $('#krIncErr').text(inc ? '' : '請至少填一個「包含」關鍵字'); if (!inc) ok = false;
    const toNote = $('#krToNote').is(':checked');
    let tagErr = '';
    if (!toNote && !krTagSel.length) tagErr = '請選擇要帶入的製程標籤，或改勾「帶入備註」';
    if (toNote && krTagSel.length) tagErr = '「帶入備註」與製程標籤只能擇一';
    $('#krTagErr').text(tagErr); if (tagErr) ok = false;
    $('#krSaveBtn').prop('disabled', !ok);
    return ok;
}

$(document).on('input', '#krFilter', function(){ krRenderRows(); });
$(document).on('change', '#krOnlyActive', function(){ krRenderRows(); });

function krResetForm() {
    $('#krRuleId').val(0); $('#krName').val(''); $('#krInc').val(''); $('#krExc').val('');
    $('#krPriority').val(0); $('#krToNote').prop('checked', false);
    $('input[name="krIncMode"][value="any"]').prop('checked', true); $('#krPreview').text('');
    krTagSel = []; krCustSel = {}; $('#krCustFilter').val('');
    $('#krFormHd').html('新增規則');
    $('#krSaveBtn').html('<i class="fa fa-save"></i> 儲存規則');
    krRenderTagPicker(); krRenderCustBox(''); krValidate();
    if (krRules.length) krRenderRows();      // 清掉列表上的「編輯中」標示
}

function krEdit(ruleId) {
    const r = krRules.find(function(x){ return Number(x.rule_id) === Number(ruleId); });
    if (!r) return;
    $('#krRuleId').val(r.rule_id); $('#krName').val(r.rule_name); $('#krInc').val(r.include_kw);
    $('#krExc').val(r.exclude_kw); $('#krPriority').val(r.priority);
    $('input[name="krIncMode"][value="' + (r.include_mode === 'any' ? 'any' : 'all') + '"]').prop('checked', true);
    krPreview();
    $('#krToNote').prop('checked', Number(r.to_note) === 1);
    krTagSel = String(r.sub_tag_ids || '').split(',').filter(Boolean).map(Number);
    krCustSel = {}; String(r.customer_ids || '').split(',').filter(Boolean).forEach(function(c){ krCustSel[c] = true; });
    $('#krCustFilter').val('');
    $('#krFormHd').html('修改規則：<span style="color:#DD5138;">' + escapeQt(r.rule_name) + '</span>' +
        '　<a href="javascript:void(0)" style="font-weight:400;font-size:11px;" onclick="krResetForm()">取消修改（改為新增一條）</a>');
    $('#krSaveBtn').html('<i class="fa fa-save"></i> 儲存修改');
    krRenderTagPicker(); krRenderCustBox(''); krValidate();
    krRenderRows();                                   // 讓列表上那一列標成編輯中
    // 按了編輯卻沒有任何反應（表單在下面看不到）是這個跳窗最難用的地方：捲到表單、聚焦、閃一下
    const box = document.getElementById('krListBox');
    const row = document.getElementById('krRow' + r.rule_id);
    if (box && row) box.scrollTop = Math.max(0, row.offsetTop - box.clientHeight / 2);
    const form = document.getElementById('kwRuleForm');
    if (form) {
        form.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        form.style.transition = 'background .25s';
        form.style.background = '#F7E0BD';
        setTimeout(function(){ form.style.background = ''; }, 700);
    }
    setTimeout(function(){ $('#krName').focus().select(); }, 60);
}

function krSave() {
    if (!krValidate()) return;
    $.post(API_URL, {
        action: 'qkw_rule_save', rule_id: $('#krRuleId').val(), rule_name: $('#krName').val().trim(),
        include_kw: $('#krInc').val().trim(), include_mode: $('input[name="krIncMode"]:checked').val(),
        exclude_kw: $('#krExc').val().trim(),
        customer_ids: Object.keys(krCustSel).join(','), sub_tag_ids: krTagSel.join(','),
        to_note: $('#krToNote').is(':checked') ? 1 : 0, priority: $('#krPriority').val() || 0, is_active: 1
    }, function(res) {
        if (!res.success) { qtNotify('儲存失敗：' + res.message, 'err'); return; }
        showQtToast('規則已儲存');
        krLoad();
    });
}

// 建議規則範本：常見的製程字對到對應標籤（例：規格含「齒研」但不含「冶具/治具/刀/全製」→ 齒研）。
// 只是起手式，建立後照樣可以改關鍵字、換標籤、指定客戶或停用。
function krSeed() {
    if (!confirm('將建立一組常見的製程關鍵字規則（同名的不會重複建立）。' + '\n' +
                 '建立後可自行增修或刪除，且一律仍要人工確認才會套用。' + '\n\n' +
                 '確定要載入嗎？')) return;
    $.post(API_URL, { action: 'qkw_rule_seed' }, function(res) {
        if (!res.success) { qtNotify('載入失敗：' + res.message, 'err'); return; }
        showQtToast(res.added ? ('已新增 ' + res.added + ' 條規則') : '沒有新增（範本規則都已存在）');
        krLoad();
    });
}

function krDelete(ruleId) {
    if (!confirm('確定要刪除這條規則嗎？（不影響已經套用出去的製程設定）')) return;
    $.post(API_URL, { action: 'qkw_rule_delete', rule_id: ruleId }, function(res) {
        if (!res.success) { qtNotify('刪除失敗：' + res.message, 'err'); return; }
        showQtToast('規則已刪除');
        krLoad();
    });
}

// ── 共用：製程標籤挑選跳窗 ──────────────────────────────────
// 偵測結果「改標籤」與「快速套用」都用這一個，不各刻一份（規則設定裡那個是綁在表單上的，不通用）
let tagPickSel = [], tagPickGid = null, tagPickCb = null;

function tagNamesOf(ids) {
    return (ids || []).map(function(sid) {
        let nm = '#' + sid;
        processTagTree.forEach(function(g){ (g.sub_tags || []).forEach(function(st){ if (st.sub_tag_id === Number(sid)) nm = st.sub_tag_name; }); });
        return nm;
    }).join(' ＋ ');
}

function tagPickOpen(title, hint, ids, cb) {
    tagPickSel = (ids || []).map(Number).filter(Boolean);
    tagPickCb = cb; tagPickGid = null;
    $('#tagPickTitle').text(title);
    $('#tagPickHint').html(hint || '');
    tagPickRender();
    openMask('tagPickMask');
}

// 兩層選擇器的 HTML 產生器：跳窗版與右側面板版共用同一份，只是把 onclick 指到不同的函式前綴
function tagPickerHtml(sel, gid, fn, arg) {
    const A = (arg === undefined || arg === null) ? '' : (arg + ', ');
    let h = '<div class="qt-proc-l1">';
    processTagTree.forEach(function(g) {
        h += '<button type="button" class="' + (g.group_id === gid ? 'active' : '') +
             '" onclick="' + fn + 'Group(' + A + g.group_id + ')">' + escapeQt(g.group_name) + '</button>';
    });
    h += '</div><div class="qt-proc-l2" style="margin-top:3px;">';
    const g = processTagTree.find(function(x){ return x.group_id === gid; });
    if (g) (g.sub_tags || []).forEach(function(st) {
        h += '<button type="button" class="' + (sel.indexOf(st.sub_tag_id) !== -1 ? 'active' : '') +
             '" onclick="' + fn + 'Toggle(' + A + st.sub_tag_id + ')">' + escapeQt(st.sub_tag_name) + '</button>';
    });
    h += '</div><div class="qt-proc-chips" style="margin-top:6px;">';
    if (!sel.length) h += '<span style="color:#888;">尚未選擇任何製程標籤</span>';
    else {
        h += '<span style="color:#8a5a2b;margin-right:4px;">已選：</span>';
        sel.forEach(function(sid) {
            h += '<span class="qt-proc-chip">' + escapeQt(tagNamesOf([sid])) + '<span class="x" onclick="' + fn + 'Toggle(' + A + sid + ')">&times;</span></span>';
        });
    }
    return h + '</div>';
}

// 已經選了標籤就先打開它所屬的大類，不要每次都停在第一個大類
function tagDefaultGid(sel) {
    if (!processTagTree.length) return null;
    let gid = processTagTree[0].group_id;
    if (sel && sel.length) processTagTree.forEach(function(g) {
        if ((g.sub_tags || []).some(function(st){ return st.sub_tag_id === sel[0]; })) gid = g.group_id;
    });
    return gid;
}

function tagPickRender() {
    if (tagPickGid === null) tagPickGid = tagDefaultGid(tagPickSel);
    $('#tagPickArea').html(tagPickerHtml(tagPickSel, tagPickGid, 'tagPick'));
}
function tagPickGroup(gid) { tagPickGid = gid; tagPickRender(); }
function tagPickToggle(sid) {
    const i = tagPickSel.indexOf(sid);
    if (i === -1) tagPickSel.push(sid); else tagPickSel.splice(i, 1);
    tagPickRender();
}
function tagPickClear() { tagPickSel = []; tagPickRender(); }
function tagPickOk() {
    const cb = tagPickCb, ids = tagPickSel.slice();
    closeMask('tagPickMask');
    if (cb) cb(ids);
}

// 偵測結果：直接改這一組要帶入的標籤（規則給的建議不一定剛好，總比回去改規則再重掃快）
function kwEditGroupTags(gi) {
    const g = kwGroups[gi];
    if (!g) return;
    const cur = String(g.sub_tag_ids || '').split(',').filter(Boolean).map(Number);
    tagPickOpen('改這一組要帶入的製程標籤',
        '這一組共 <b>' + g.count + '</b> 筆（命中規則：' + escapeQt((g.rules || []).join('、')) + '）。<br>' +
        '改成自訂之後，套用時就以您選的標籤為準，<b>不會改到規則本身</b>（下次偵測仍照規則走）。',
        cur, function(ids) {
            if (!ids.length) { qtNotify('至少要選一個製程標籤。', 'warn'); return; }
            g.custom = 1; g.kind = 'tags'; g.sub_tag_ids = ids.join(','); g.label = tagNamesOf(ids); g.pick = -1;
            $('#kwGLbl' + gi).html(kwGroupLabelHtml(g));
            $('#kwG' + gi + ' .kw-opt').removeClass('on');
            $('#kwG' + gi + ' .kw-opt-radio').prop('checked', false);
            showQtToast('這一組已改為自訂標籤：' + g.label);
        });
}

// ── 右側「批次帶入標籤」面板（上下兩組，各自標籤與各自清單）──────
// 為什麼要兩組：現場常常是「這幾筆是齒研、那幾筆是滾齒」，分兩組可以一次擺好再各自套用。
// 拖進來的項目會**從左邊清單移走**（避免同一筆重複處理），移除時原樣放回原本那一組。
let kwSlots = [{ tags: [], gid: null, items: [], add: false },
               { tags: [], gid: null, items: [], add: false }];

function kwSidePanelToggle() {
    const on = !$('#kwSidePanel').hasClass('on');
    $('#kwSidePanel').toggleClass('on', on);
    $('#btnKwSide').toggleClass('btn-warning', on).toggleClass('btn-default', !on);
    if (on) { kwSlotRender(0); kwSlotRender(1); }
}

function kwSlotRender(si) {
    const sl = kwSlots[si];
    if (sl.gid === null) sl.gid = tagDefaultGid(sl.tags);
    let list = '';
    if (!sl.items.length) list = '<span class="sp-empty">把左邊的項目拖進來…</span>';
    else sl.items.forEach(function(it) {
        list += '<div>' + escapeQt((it.product_id || '(無料號)') + '　' + (it.spec || '').substring(0, 24)) +
                '<span class="x" onclick="kwSlotRemove(' + si + ',' + it.item_id + ')" title="放回左邊清單">&times;</span></div>';
    });
    $('#kwSlot' + si).html(
        '<h5>第 ' + (si + 1) + ' 組　<span style="font-weight:400;color:#8a5a2b;">' + sl.items.length + ' 筆</span>' +
        (sl.items.length ? ' <a href="javascript:void(0)" style="font-size:11px;font-weight:400;" onclick="kwSlotClear(' + si + ')">全部放回</a>' : '') + '</h5>' +
        tagPickerHtml(sl.tags, sl.gid, 'kwSlot', si) +
        '<div class="sp-list">' + list + '</div>' +
        '<label style="font-size:11px;font-weight:400;display:block;margin-bottom:3px;">' +
        '<input type="checkbox" ' + (sl.add ? 'checked' : '') + ' onchange="kwSlots[' + si + '].add=this.checked"> ' +
        '改用「增加」：保留項目原有的標籤</label>' +
        '<button class="btn btn-warning btn-sm btn-block" onclick="kwSlotApply(' + si + ')"' +
        ((!sl.items.length || !sl.tags.length) ? ' disabled' : '') + '>' +
        '<i class="fa fa-check"></i> 套用這一組（' + sl.items.length + ' 筆）</button>');
}
function kwSlotGroup(si, gid) { kwSlots[si].gid = gid; kwSlotRender(si); }
function kwSlotToggle(si, sid) {
    const t = kwSlots[si].tags, i = t.indexOf(sid);
    if (i === -1) t.push(sid); else t.splice(i, 1);
    kwSlotRender(si);                    // 只重畫這一組，面板不會關掉、可以連續多選
}
function kwSlotClear(si) {
    kwSlots[si].items.slice().forEach(function(it){ kwSlotRestore(si, it.item_id); });
    kwSlotRender(si); renderKwGroups();
}
function kwSlotRemove(si, itemId) { kwSlotRestore(si, itemId); kwSlotRender(si); renderKwGroups(); }

// 把項目放回原本那一組（原本那組若已經空掉被移除，就依存下來的組資訊重建）
function kwSlotRestore(si, itemId) {
    const sl = kwSlots[si];
    const idx = sl.items.findIndex(function(it){ return it.item_id === itemId; });
    if (idx === -1) return;
    const it = sl.items.splice(idx, 1)[0];
    let g = kwGroups.find(function(x){ return x.key === it._g.key; });
    if (!g) { g = Object.assign({}, it._g, { items: [], count: 0 }); kwGroups.push(g); }
    g.items.push(it); g.count = g.items.length;
}

// 把拖進來的項目從左邊清單搬到指定的組
function kwMoveToSlot(si, ids) {
    const set = {};
    ids.forEach(function(id){ set[id] = true; });
    let moved = 0;
    kwGroups.forEach(function(g) {
        g.items = g.items.filter(function(it) {
            if (!set[it.item_id]) return true;
            // 存下這一筆原本屬於哪一組，按 × 才放得回去
            it._g = { key: g.key, kind: g.kind, label: g.label, sub_tag_ids: g.sub_tag_ids,
                      rules: g.rules, conflict: g.conflict, options: g.options, rec: g.rec, custom: g.custom };
            kwSlots[si].items.push(it);
            delete kwChecked[it.item_id];
            moved++;
            return false;
        });
        g.count = g.items.length;
    });
    // 有整組被搬空才需要重畫（組別數量變了）；否則就地把那幾列從畫面移除，
    // 這樣使用者停在哪裡就停在哪裡，不會彈回清單最上面
    const emptied = kwGroups.some(function(g){ return g.count === 0; });
    if (emptied) {
        kwGroups = kwGroups.filter(function(g){ return g.count > 0; });
        renderKwGroups();
    } else {
        ids.forEach(function(id){ $('#kwGroups .kw-item-chk[value="' + id + '"]').closest('tr').remove(); });
        kwGroups.forEach(function(g, gi) {
            $('#kwGCnt' + gi).text(g.count + ' 筆');
            kwSyncGroupHead(gi);
        });
        updateKwSel();
    }
    kwSlotRender(si);
    if (moved) showQtToast('已移入第 ' + (si + 1) + ' 組：' + moved + ' 筆');
}

function kwSlotApply(si) {
    const sl = kwSlots[si];
    const ids = sl.items.map(function(it){ return it.item_id; });
    if (!ids.length) { qtNotify('第 ' + (si + 1) + ' 組還沒有項目。', 'warn'); return; }
    if (!sl.tags.length) { qtNotify('第 ' + (si + 1) + ' 組還沒有選標籤。', 'warn'); return; }
    if (!confirm('將把「' + tagNamesOf(sl.tags) + '」' + (sl.add ? '增加到' : '設定為') + '第 ' + (si + 1) +
                 ' 組的 ' + ids.length + ' 筆項目。' + (sl.add ? '（原有標籤保留）' : '（會取代原本的設定）') + ' 確定嗎？')) return;
    const done = function(res, msg) {
        if (!res.success) { qtNotify('套用失敗：' + res.message, 'err'); return; }
        showQtToast(msg(res));
        kwApplyLocalUpdate(sl.items);      // 更新左邊卡片的完成度統計
        // 套用完連「已選的標籤」一起清掉（使用者要求）：標籤留著的話，
        // 下一批拖進來就會沿用上一批的標籤，很容易忘了改而套錯
        sl.items = []; sl.tags = [];
        kwSlotRender(si);
        $('#kwScanSummary').html('剩下 ' + kwGroups.length + ' 種建議組合、' +
            kwGroups.reduce(function(a, g){ return a + g.count; }, 0) + ' 筆待確認');
    };
    if (sl.add) {
        $.post(API_URL, { action: 'qkw_adjust_tags', item_ids: JSON.stringify(ids),
                          sub_tag_ids: JSON.stringify(sl.tags), mode: 'add' },
               function(res){ done(res, function(r){ return '已增加標籤：' + r.data.items + ' 筆'; }); });
    } else {
        $.post(API_URL, { action: 'qkw_apply', batches: JSON.stringify([{ sub_tag_ids: sl.tags.join(','), item_ids: ids }]) },
               function(res){ done(res, function(r){ return '已套用 ' + r.data.items + ' 筆項目'; }); });
    }
}

function kwCheckedIds() {
    const ids = [];
    kwGroups.forEach(function(g){ g.items.forEach(function(it){ if (kwChecked[it.item_id]) ids.push(it.item_id); }); });
    return ids;
}
function kwSideSync() {}     // 兩組各自有自己的按鈕，這裡不再需要全域計數

// ── 勾選操作：Shift 連續選取 ＋ 按著拖曳一次框選 ＋ 拖到右側面板 ──────
// 一筆一筆點太慢，這三種是同一件事的三種手勢：
//   Shift 點第二個勾選框＝那一段一次選起來
//   在列上按著往下拖＝經過的列一次選起來（以起點那一列的相反狀態為準，跟 Excel 一樣）
//   從最右邊的把手拖到右側面板＝把這些項目丟進批次標籤面板
let kwLastIdx = {};          // 每一組各自記住上次點的列（Shift 連續選取用）
let dragSel = null, dragIds = null;

// 把勾選狀態寫回資料模型（兩張表格的模型不同，統一在這裡分流）
function setRowChecked($chk, on) {
    const v = $chk.val();
    if ($chk.hasClass('kw-item-chk')) kwChecked[v] = on; else qaChecked[v] = on;
    $chk.prop('checked', on);
}
function syncAfterSelect(isKw) {
    if (isKw) { kwGroups.forEach(function(_, gi){ kwSyncGroupHead(gi); }); updateKwSel(); }
    else qaSync();
}

// Shift 連續選取（偵測跳窗的逐筆清單；快速套用本來就有）
$(document).on('click', '.kw-item-chk', function(e) {
    const gi = Number($(this).data('gi'));
    const $rows = $(this).closest('table').find('.kw-item-chk');
    const i = $rows.index(this);
    if (e.shiftKey && kwLastIdx[gi] !== undefined && kwLastIdx[gi] >= 0) {
        const a = Math.min(i, kwLastIdx[gi]), b = Math.max(i, kwLastIdx[gi]), on = this.checked;
        $rows.each(function(k){ if (k >= a && k <= b) setRowChecked($(this), on); });
        syncAfterSelect(true);
    }
    kwLastIdx[gi] = i;
});

// 按著往下拖＝框選勾選（指定模式與拖曳把手除外）
// 效能很重要：一組可能有七千列，每次 mousemove 都掃全部列會直接卡死瀏覽器，
// 所以只處理「新舊範圍的差集」，離開範圍的還原成原狀、進入範圍的才改。
$(document).on('mousedown', '#kwGroups table.kw-item-table tr, #qaRows tr', function(e) {
    if (e.which !== 1) return;
    if (kwPickMode || (typeof qaPickMode !== 'undefined' && qaPickMode)) return;   // 指定模式下點列是選界線
    if ($(e.target).closest('a,button,.kw-grip,input').length) return;
    const $chk = $(this).find('input[type=checkbox]');
    if (!$chk.length) return;
    const rowEls = $(this).closest('table').find('tr').filter(function(){ return $(this).find('input[type=checkbox]').length > 0; }).get();
    const from = rowEls.indexOf(this);
    dragSel = { rowEls: rowEls, from: from, to: from, want: !$chk.prop('checked'),
                isKw: $chk.hasClass('kw-item-chk'), moved: false, orig: {} };
    dragSel.orig[from] = $chk.prop('checked');
    dragMark(from, dragSel.want, true);
    e.preventDefault();      // 不要順便把整段文字反白選起來
});
function dragMark(k, on, inRange) {
    const tr = dragSel.rowEls[k];
    if (!tr) return;
    const $chk = $(tr).find('input[type=checkbox]');
    setRowChecked($chk, on);
    tr.classList.toggle('drag-on', !!inRange);
}
$(document).on('mousemove', function(e) {
    if (!dragSel) return;
    const tr = $(e.target).closest('tr')[0];
    if (!tr) return;
    const to = dragSel.rowEls.indexOf(tr);
    if (to < 0 || to === dragSel.to) return;
    dragSel.moved = true;
    const f = dragSel.from, prev = dragSel.to;
    const a = Math.min(f, to),   b = Math.max(f, to);
    const pa = Math.min(f, prev), pb = Math.max(f, prev);
    for (let k = pa; k <= pb; k++) if (k < a || k > b) dragMark(k, dragSel.orig[k], false);   // 離開範圍＝還原
    for (let k = a; k <= b; k++) if (k < pa || k > pb) {
        if (dragSel.orig[k] === undefined) dragSel.orig[k] = $(dragSel.rowEls[k]).find('input[type=checkbox]').prop('checked');
        dragMark(k, dragSel.want, true);
    }
    dragSel.to = to;
});
$(document).on('mouseup', function() {
    if (!dragSel) return;
    $('.drag-on').removeClass('drag-on');
    syncAfterSelect(dragSel.isKw);       // 只在放開時才重算一次分組表頭與計數
    dragSel = null;
});

// 從把手拖到右側「批次標籤面板」
$(document).on('dragstart', '.kw-grip', function(e) {
    const id = Number($(this).data('id'));
    const checked = kwCheckedIds();
    dragIds = checked.indexOf(id) !== -1 ? checked : [id];    // 拖已勾選的＝整批帶走；拖沒勾的＝只帶它自己
    try {
        e.originalEvent.dataTransfer.setData('text/plain', String(dragIds.length));
        e.originalEvent.dataTransfer.effectAllowed = 'copy';
    } catch (err) {}
    if (!$('#kwSidePanel').hasClass('on')) kwSidePanelToggle();     // 沒開面板就自動開，不然沒地方放
    $('#kwSidePanel').addClass('drop-hint');
});
$(document).on('dragend', '.kw-grip', function() {
    $('#kwSidePanel').removeClass('drop-hint on-drop');
    dragIds = null;
});
$(document).on('dragover', '.sp-slot', function(e) {
    if (!dragIds) return;
    e.preventDefault();
    try { e.originalEvent.dataTransfer.dropEffect = 'copy'; } catch (err) {}
    $('.sp-slot').removeClass('on-drop');
    $(this).addClass('on-drop');
});
$(document).on('dragleave', '.sp-slot', function(){ $(this).removeClass('on-drop'); });
$(document).on('drop', '.sp-slot', function(e) {
    e.preventDefault();
    $('.sp-slot').removeClass('on-drop');
    $('#kwSidePanel').removeClass('drop-hint');
    if (!dragIds || !dragIds.length) return;
    kwMoveToSlot(Number($(this).data('slot')), dragIds);
    dragIds = null;
});

// ── 「套用到這裡為止」：資料很多時分段推進 ────────────────
// 為什麼需要：一次幾千筆全部套用出去，中間有一組看錯就整批寫壞；
// 逐組確認完就套用到那裡，前面的先落地、後面的原封不動。
let kwPickMode = false;
function kwTogglePick() {
    kwPickMode = !kwPickMode;
    $('#kwGroups').toggleClass('pick-mode', kwPickMode);
    $('#kwPickHint').toggle(kwPickMode);
    $('#btnKwUpto').toggleClass('btn-warning', kwPickMode).toggleClass('btn-default', !kwPickMode);
}
// 界線以「項目」計算（不是以組），這樣點分組列或點組內的某一列都能當界線
function kwFlatOrder() {
    const map = {}; let k = 0;
    kwGroups.forEach(function(g){ g.items.forEach(function(it){ map[it.item_id] = k++; }); });
    return map;
}
function kwApplyUptoFlat(boundary, label) {
    const flat = kwFlatOrder();
    let n = 0;
    kwGroups.forEach(function(g){ g.items.forEach(function(it){ if (kwChecked[it.item_id] && flat[it.item_id] <= boundary) n++; }); });
    if (!n) { qtNotify('這個位置以上沒有勾選任何項目。', 'warn'); return; }
    if (!confirm('將只套用到「' + label + '」為止、已勾選的 ' + n + ' 筆項目。這個位置以後的完全不動，確定嗎？')) return;
    kwTogglePick();
    submitKwApply(function(it){ return flat[it.item_id] <= boundary; });
}
function kwApplyUpto(gi) {          // 點分組列＝到那一組的最後一筆為止
    const g = kwGroups[gi];
    if (!g || !g.items.length) { qtNotify('這一組沒有項目。', 'warn'); return; }
    kwApplyUptoFlat(kwFlatOrder()[g.items[g.items.length - 1].item_id], '第 ' + (gi + 1) + ' 組的最後一筆');
}
// 展開後點組內的某一列＝到那一筆為止（勾選框與料號連結照常運作）
$(document).on('click', '.pick-mode table.kw-item-table tr', function(e) {
    if ($(e.target).is('input,a') || $(e.target).closest('a').length) return;
    const iid = Number($(this).find('.kw-item-chk').val());
    if (!iid) return;
    const gi = Number($(this).find('.kw-item-chk').data('gi'));
    kwApplyUptoFlat(kwFlatOrder()[iid], '第 ' + (gi + 1) + ' 組裡的這一筆');
});

// ── 快速套用（臨時關鍵字，不存規則）────────────────────────
let qaTags = [], qaItems = [], qaChecked = {}, qaLastIdx = -1;
let qaFTags = [];      // 依「項目目前的製程標籤」篩選（與要套用的標籤是兩回事，不要混用）

function qaPickFilterTags() {
    tagPickOpen('選擇要篩選的製程標籤',
        '這是用來<b>找出目前已經掛著這些標籤的項目</b>，跟上面「要套用的標籤」是兩回事。<br>' +
        '<b>包含</b>＝至少含有這些（可以還有別的）；<b>絕對相同</b>＝標籤組合完全一樣，不能多也不能少。', qaFTags, function(ids) {
            qaFTags = ids;
            $('#qaFTagText').text(ids.length ? tagNamesOf(ids) : '未設定');
        });
}
function qaClearFilterTags() { qaFTags = []; $('#qaFTagText').text('未設定'); }

$('#btnQuickApply').on('click', function() {
    $('#qaScopeFilteredCnt').text(getFilteredData().length);
    $('#qaScopeAllCnt').text(qtData.length);
    openMask('quickApplyMask');
});

function qaPickTags() {
    tagPickOpen('選擇要套用的製程標籤',
        '掃描後可以逐筆勾選，再決定要<b>增加</b>還是<b>移除</b>這些標籤。', qaTags, function(ids) {
            qaTags = ids;
            $('#qaTagText').text(ids.length ? tagNamesOf(ids) : '尚未選擇');
            $('#qaTagErr').text('');
        });
}

function qaScan() {
    const inc = $('#qaInc').val().trim();
    // 有設標籤篩選時，關鍵字可以留空（例：把所有「粗滾＋齒研」的改成只有粗滾）
    const needKw = !inc && !qaFTags.length;
    $('#qaIncErr').text(needKw ? '請填「包含」關鍵字，或改用下方的標籤篩選' : '');
    $('#qaTagErr').text(qaTags.length ? '' : '請先選擇要套用的製程標籤');
    if (needKw || !qaTags.length) return;
    const all = $('input[name="qaScope"]:checked').val() === 'all';
    // 全部年份就送空陣列讓後端自己掃全部，不要把一萬多個 quote_id 塞進 POST
    const qids = all ? [] : getFilteredData().map(function(r){ return Number(r.quote_id); });
    $('#qaSummary').html('<i class="fa fa-spinner fa-spin"></i> 掃描中…');
    $('#qaRows').html('');
    $.post(API_URL, { action: 'qkw_quick_scan', include_kw: inc,
                      include_mode: $('input[name="qaIncMode"]:checked').val(),
                      exclude_kw: $('#qaExc').val().trim(),
                      quote_ids: JSON.stringify(qids),
                      filter: $('input[name="qaFilter"]:checked').val(),
                      filter_tags: JSON.stringify(qaFTags),
                      filter_mode: $('input[name="qaFMode"]:checked').val() }, function(res) {
        if (!res.success) { $('#qaSummary').text(''); qtNotify('掃描失敗：' + (res.message || ''), 'err'); return; }
        qaItems = res.data.items || []; qaChecked = {}; qaLastIdx = -1;
        qaItems.forEach(function(it){ qaChecked[it.item_id] = true; });   // 預設全選（逐筆取消比逐筆勾快）
        $('#qaSummary').html('命中 <b>' + res.data.total + '</b> 筆' +
            (Number(res.data.truncated) ? '（畫面只列出前 ' + qaItems.length + ' 筆，請把關鍵字縮小範圍）' : '') +
            '　範圍：' + (all ? '全部年份' : '目前篩選') +
            (qaFTags.length ? ('　標籤篩選：' + ($('input[name="qaFMode"]:checked').val() === 'exact' ? '絕對相同' : '包含') +
                               ' ' + escapeQt(tagNamesOf(qaFTags))) : ''));
        qaRender();
    });
}

function qaRender() {
    if (!qaItems.length) { $('#qaRows').html('<tr><td colspan="6" style="padding:8px;color:#999;">沒有命中任何項目。</td></tr>'); qaSync(); return; }
    let h = '';
    qaItems.forEach(function(it, i) {
        // 勾選欄放最右邊：使用者是對著右邊的「目前製程標籤」在判斷要不要選，勾選框在左邊要一直來回看
        h += '<tr>' +
            '<td style="color:#8a5a2b;">' + escapeQt(it.quote_no) + '</td>' +
            '<td>' + escapeQt(it.client_name || '') + '</td>' +
            '<td>' + partLinkHtml(it.product_id, it.d_setting_d_id) + '</td>' +
            '<td>' + escapeQt(it.spec || '') + '</td>' +
            '<td>' + (Number(it.note_only) ? '<span class="qt-badge note">備註</span>'
                     : (it.cur_names ? escapeQt(it.cur_names) : '<span style="color:#DD5138;">未設定</span>')) + '</td>' +
            '<td style="width:34px;text-align:center;"><input type="checkbox" class="qa-chk" data-i="' + i + '" value="' + it.item_id + '"' + (qaChecked[it.item_id] ? ' checked' : '') + '></td>' +
        '</tr>';
    });
    $('#qaRows').html(h);
    qaSync();
}

// Shift 連續選取：一筆一筆點太慢，這是「框選多選」在表格裡最順的做法
$(document).on('click', '.qa-chk', function(e) {
    const i = Number($(this).data('i'));
    if (e.shiftKey && qaLastIdx >= 0) {
        const a = Math.min(i, qaLastIdx), b = Math.max(i, qaLastIdx), on = this.checked;
        for (let k = a; k <= b; k++) {
            qaChecked[qaItems[k].item_id] = on;
            $('.qa-chk[data-i="' + k + '"]').prop('checked', on);
        }
    } else {
        qaChecked[this.value] = this.checked;
    }
    qaLastIdx = i;
    qaSync();
});

function qaSelectAll(on) {
    qaItems.forEach(function(it){ qaChecked[it.item_id] = !!on; });
    $('.qa-chk').prop('checked', !!on); qaSync();
}
function qaSelectInvert() {
    qaItems.forEach(function(it){ qaChecked[it.item_id] = !qaChecked[it.item_id]; });
    $('.qa-chk').each(function(){ this.checked = !!qaChecked[this.value]; });
    qaSync();
}
function qaSync() {
    const n = qaItems.filter(function(it){ return qaChecked[it.item_id]; }).length;
    $('#qaSelCnt').text(n); $('#qaSelCnt2').text(n);
    $('#qaApplyBtn').prop('disabled', n === 0 || !qaTags.length);
}

// 指定模式：點某一列＝只套用那一列以上（含）而且有勾選的
let qaPickMode = false;
function qaTogglePick() {
    qaPickMode = !qaPickMode;
    $('#qaRows').toggleClass('pick-mode', qaPickMode);
    $('#qaPickHint').toggle(qaPickMode);
    $('#btnQaUpto').toggleClass('btn-warning', qaPickMode).toggleClass('btn-default', !qaPickMode);
}
$(document).on('click', '#qaRows.pick-mode tr', function(e) {
    if ($(e.target).is('input,a') || $(e.target).closest('a').length) return;   // 勾選框與料號連結照常
    const i = Number($(this).find('.qa-chk').data('i'));
    if (isNaN(i)) return;
    const n = qaItems.slice(0, i + 1).filter(function(it){ return qaChecked[it.item_id]; }).length;
    if (!n) { qtNotify('這一列以上沒有勾選任何項目。', 'warn'); return; }
    if (!confirm('將只套用「第 1 列 ～ 第 ' + (i + 1) + ' 列」之間已勾選的 ' + n + ' 筆。第 ' + (i + 2) + ' 列以後完全不動，確定嗎？')) return;
    qaTogglePick();
    qaApply(i);
});

function qaApply(maxIdx) {
    const upto = (maxIdx === undefined || maxIdx === null) ? qaItems.length - 1 : Number(maxIdx);
    const ids = qaItems.slice(0, upto + 1).filter(function(it){ return qaChecked[it.item_id]; }).map(function(it){ return it.item_id; });
    if (!ids.length) { qtNotify('沒有勾選任何項目。', 'warn'); return; }
    if (!qaTags.length) { qtNotify('請先選擇要套用的製程標籤。', 'warn'); return; }
    const mode = $('input[name="qaMode"]:checked').val();
    const verb = mode === 'add' ? '增加' : (mode === 'remove' ? '移除' : '取代');
    const note = mode === 'add' ? '（原有的標籤會保留）'
               : (mode === 'remove' ? '（只會拿掉這些標籤，其餘保留）'
                                    : '（這些項目原本的標籤會被清掉，改成上面選的）');
    if (!confirm('將把已勾選的 ' + ids.length + ' 筆項目的製程標籤' + verb + '為「' + tagNamesOf(qaTags) + '」。' + note + ' 確定要執行嗎？')) return;
    const $btn = $('#qaApplyBtn').prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> 套用中…');
    // 「取代」就是既有 qkw_apply 的行為（整組換掉），直接沿用同一支，不在 adjust_tags 裡再刻一份
    const payload = (mode === 'replace')
        ? { action: 'qkw_apply', batches: JSON.stringify([{ sub_tag_ids: qaTags.join(','), item_ids: ids }]) }
        : { action: 'qkw_adjust_tags', item_ids: JSON.stringify(ids), sub_tag_ids: JSON.stringify(qaTags), mode: mode };
    $.post(API_URL, payload, function(res) {
        $btn.prop('disabled', false).html('<i class="fa fa-check"></i> 套用到已勾選的 <span id="qaSelCnt2">0</span> 筆');
        if (!res.success) { qtNotify('套用失敗：' + res.message, 'err'); return; }
        showQtToast('已' + verb + '標籤：' + res.data.items + ' 筆' +
                    (res.data.skipped ? ('（' + res.data.skipped + ' 筆本來就' + (mode === 'add' ? '有了' : '沒有這些標籤') + '，未變動）') : ''));
        qtItemsCache = {}; qtProcState = {};
        // 套用後不清除條件、標籤與勾選（使用者要求），方便接著調整或再套用其他模式
        qaSync();
        $('#qaSummary').html('<span style="color:#8a5a2b;">' + escapeQt('已' + verb + '標籤 ' + res.data.items + ' 筆。條件、標籤與勾選均保留。') + '</span>');
        const keepPage = qtPage;
        loadPendingList(function(){ qtPage = keepPage; renderCards(); });
    });
}

// 清空快速套用的條件、標籤與掃描結果（回到剛打開跳窗的狀態）
function qaReset(msg) {
    if (typeof qaPickMode !== 'undefined' && qaPickMode) qaTogglePick();
    $('#qaInc').val(''); $('#qaExc').val('');
    $('#qaIncErr').text(''); $('#qaTagErr').text('');
    qaTags = []; $('#qaTagText').text('尚未選擇');
    qaFTags = []; $('#qaFTagText').text('未設定');
    qaItems = []; qaChecked = {}; qaLastIdx = -1;
    $('#qaRows').html('');
    $('#qaSummary').html(msg ? ('<span style="color:#8a5a2b;">' + escapeQt(msg) + '</span>') : '');
    qaSync();
}

// ── 把「只有客戶名稱、沒有客戶代碼」的舊報價單對應到客戶主檔 ──────────
// 使用者實際踩到的狀況：在主檔管理補建了客戶，回來按「一鍵建立並綁定料號」還是被跳過，
// 因為報價單上的 client_id 仍是空的——補建客戶不會回頭補這一欄，要在這裡對應一次。
let cmRows = [], cmPick = {};

function updateClientMapBtn() {
    // 用清單本身的資料判斷要不要顯示按鈕，不必為了一顆按鈕多打一次 API
    const n = qtData.filter(function(r){ return !r.client_id && String(r.client_name || '').trim() !== ''; }).length;
    if (n > 0) $('#btnClientMap').show().find('.cnt').text('(' + n + ')');
    else       $('#btnClientMap').hide();
}

$('#btnClientMap').on('click', function(){ openMask('clientMapMask'); cmLoad(); });

function cmLoad() {
    $('#cmRows').html('<tr><td colspan="4" style="padding:8px;color:#999;"><i class="fa fa-spinner fa-spin"></i> 偵測中…</td></tr>');
    $.post(API_URL, { action: 'quick_client_map_scan' }, function(res) {
        if (!res.success) { qtNotify('偵測失敗：' + (res.message || ''), 'err'); return; }
        cmRows = res.data || []; cmPick = {};
        cmRows.forEach(function(r){ if (r.suggest) cmPick[r.client_name] = r.suggest; });   // 預帶建議，但仍要按套用才生效
        cmRender();
    });
}

function cmRender() {
    if (!cmRows.length) {
        $('#cmRows').html('<tr><td colspan="4" style="padding:8px;color:#999;">目前沒有「有客戶名稱但沒有客戶代碼」的待確認報價單。</td></tr>');
        $('#cmSummary').text(''); cmSyncCount(); return;
    }
    const withS = cmRows.filter(function(r){ return r.suggest; }).length;
    const quotes = cmRows.reduce(function(a, r){ return a + Number(r.cnt); }, 0);
    $('#cmSummary').html('共 <b>' + cmRows.length + '</b> 個客戶名稱、<b>' + quotes + '</b> 張報價單；其中 <b>' + withS +
        '</b> 個系統找得到建議對象，<b>' + (cmRows.length - withS) + '</b> 個主檔裡沒有（要先建客戶）。');
    let h = '';
    cmRows.forEach(function(r, i) {
        let sel;
        if (!r.candidates.length) {
            sel = '<span style="color:#DD5138;">主檔沒有這家</span>';
        } else {
            sel = '<select class="form-control input-sm cm-sel" data-i="' + i + '"' +
                  (r.candidates.length > 8 ? ' data-eg-filter="輸入客戶編號或名稱篩選…"' : '') + '>' +
                  '<option value="">— 不對應（略過）—</option>';
            r.candidates.forEach(function(c) {
                sel += '<option value="' + escapeQt(c.customer_id) + '"' + (cmPick[r.client_name] === c.customer_id ? ' selected' : '') + '>' +
                       escapeQt(c.customer + '（' + c.customer_id + '）' + (c.inactive ? ' ⚠已停用' : '')) + '</option>';
            });
            sel += '</select>';
        }
        h += '<tr>' +
            '<td style="padding:4px 6px;"><b>' + escapeQt(r.client_name) + '</b>' +
                '<div style="color:#999;font-size:11px;">' + escapeQt(r.quote_nos) + '</div></td>' +
            '<td>' + r.cnt + '</td>' +
            '<td>' + sel + '</td>' +
            '<td style="color:#8a5a2b;">' + escapeQt(r.suggest_why) + '</td>' +
        '</tr>';
    });
    $('#cmRows').html(h);
    cmSyncCount();
}

$(document).on('change', '.cm-sel', function() {
    const r = cmRows[Number($(this).data('i'))];
    if (!r) return;
    if (this.value) cmPick[r.client_name] = this.value; else delete cmPick[r.client_name];
    cmSyncCount();
});

function cmPickAll(on) {
    cmPick = {};
    if (on) cmRows.forEach(function(r){ if (r.suggest) cmPick[r.client_name] = r.suggest; });
    cmRender();
}

function cmSyncCount() {
    const n = Object.keys(cmPick).length;
    $('#cmSelCnt').text('(' + n + ')');
    $('#cmApplyBtn').prop('disabled', n === 0);
}

function cmApply() {
    const pairs = Object.keys(cmPick).map(function(nm){ return { client_name: nm, customer_id: cmPick[nm] }; });
    if (!pairs.length) { qtNotify('沒有選擇任何對應。', 'warn'); return; }
    const quotes = cmRows.filter(function(r){ return cmPick[r.client_name]; }).reduce(function(a, r){ return a + Number(r.cnt); }, 0);
    if (!confirm('將把 ' + pairs.length + ' 個客戶名稱對應到主檔，影響 ' + quotes + ' 張待確認報價單。\n\n' +
                 '※ 只會補「本來就沒有客戶代碼」的單，已經設好客戶的不會被改動。\n' +
                 '※ 報價單上的客戶名稱會一併換成主檔的簡稱（與逐張「切換」的行為相同）。\n\n確定要執行嗎？')) return;
    const $btn = $('#cmApplyBtn').prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> 對應中…');
    $.post(API_URL, { action: 'quick_client_map_apply', pairs: JSON.stringify(pairs) }, function(res) {
        $btn.prop('disabled', false).html('<i class="fa fa-check"></i> 套用已選的對應 <span id="cmSelCnt">(0)</span>');
        if (!res.success) { qtNotify('對應失敗：' + res.message, 'err'); return; }
        showQtToast('已對應 ' + res.names + ' 個客戶名稱、' + res.quotes + ' 張報價單');
        qtItemsCache = {}; qtProcState = {};
        const keepPage = qtPage;
        loadPendingList(function(){ qtPage = keepPage; renderCards(); cmLoad(); });
    });
}

// ── 一鍵轉入「已補齊」的報價單 ──────────────────────────
// 依標籤分組確認完之後，使用者不會知道哪幾張整張都補齊了，所以由系統直接算給他。
function readyQuotes() {
    return getFilteredData().filter(function(r) {
        return Number(r.items_no_dsetting) === 0 && Number(r.items_no_process) === 0 && Number(r.item_count) > 0;
    });
}

// 不受年份／客戶篩選影響的「全部可轉」——判定條件與 readyQuotes() 完全相同，只是不套篩選
function readyQuotesAll() {
    return qtData.filter(function(r) {
        return Number(r.items_no_dsetting) === 0 && Number(r.items_no_process) === 0 && Number(r.item_count) > 0;
    });
}

function updateReadyCount() {
    const n = readyQuotes().length, all = readyQuotesAll().length;
    $('#qtReadyCnt').text('(' + n + ')');
    if (all > n) $('#btnTransferReadyAll').show().find('.cnt').text('(' + all + ')');
    else         $('#btnTransferReadyAll').hide();
    $('#btnTransferNoProc .cnt').text('(' + readyNoProcQuotes().length + ')');
}

// 略過製程標籤：只要求每筆項目都已綁料號ID
function readyNoProcQuotes() {
    return qtData.filter(function(r) {
        return Number(r.items_no_dsetting) === 0 && Number(r.item_count) > 0;
    });
}

$('#btnTransferNoProc').on('click', function() {
    const rows = readyNoProcQuotes();
    if (!rows.length) { qtNotify('目前沒有「料號ID已綁齊」的待確認報價單。', 'warn'); return; }
    const items = rows.reduce(function(a, r){ return a + Number(r.item_count); }, 0);
    const noProc = rows.filter(function(r){ return Number(r.items_no_process) > 0; }).length;
    if (!confirm('將把【全部】料號ID已綁齊的 ' + rows.length + ' 張報價單（共 ' + items + ' 筆項目）轉入正式報價單，不要求製程標籤。\n\n' +
                 '※ 其中 ' + noProc + ' 張仍有項目沒有製程標籤，轉入後不會再出現在本頁，只能改用「依單號搜尋修改」補標籤。\n' +
                 '※ 範圍不受年份／客戶篩選影響。\n\n確定要執行嗎？')) return;
    const $btn = $(this), html = $btn.html();
    $btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> 轉入中…');
    $.post(API_URL, { action: 'quick_confirm_transfer', skip_process: 1,
                      quote_ids: JSON.stringify(rows.map(function(r){ return Number(r.quote_id); })) }, function(res) {
        $btn.prop('disabled', false).html(html);
        if (!res.success) { qtNotify('轉入失敗：' + res.message, 'err'); return; }
        showQtToast('已轉入 ' + res.updated + ' 張報價單');
        qtItemsCache = {}; qtProcState = {};
        const keepPage = qtPage;
        loadPendingList(function(){ qtPage = keepPage; renderCards(); });
    });
});

// 轉入的實際動作兩顆共用，差別只在「要送哪一批」與確認文字（規則走鐘的唯一防法是只有一份實作）
function doTransferQuotes(rows, $btn, btnHtml) {
    $btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> 轉入中…');
    $.post(API_URL, { action: 'quick_confirm_transfer', quote_ids: JSON.stringify(rows.map(function(r){ return Number(r.quote_id); })) }, function(res) {
        $btn.prop('disabled', false).html(btnHtml);
        if (!res.success) { qtNotify('轉入失敗：' + res.message, 'err'); return; }
        showQtToast('已轉入 ' + res.updated + ' 張報價單');
        qtItemsCache = {}; qtProcState = {};
        const keepPage = qtPage;
        loadPendingList(function(){ qtPage = keepPage; renderCards(); });
    });
}

$('#btnTransferReadyAll').on('click', function() {
    const rows = readyQuotesAll();
    if (!rows.length) { qtNotify('目前沒有「料號ID與製程都已補齊」的報價單。', 'warn'); return; }
    const items = rows.reduce(function(a, r){ return a + Number(r.item_count); }, 0);
    const years = rows.map(function(r){ return yearOf(r.quote_date); }).filter(Boolean).sort();
    const span  = years.length ? (years[0] === years[years.length - 1] ? (years[0] + ' 年')
                                                                      : (years[0] + '～' + years[years.length - 1] + ' 年')) : '';
    if (!confirm('將把【全部】已補齊的 ' + rows.length + ' 張報價單（' + span + '，共 ' + items + ' 筆項目）轉入正式報價單。\n\n' +
                 '※ 這一顆不受上面的年份／客戶篩選影響，範圍是目前尚待確認的所有報價單。\n' +
                 '※ 轉入後這些單不會再出現在本頁，也無法從本頁改回來。\n\n確定要執行嗎？')) return;
    doTransferQuotes(rows, $(this), '<i class="fa fa-check-square"></i> 轉入全部已補齊 <span class="cnt">(' + rows.length + ')</span>');
});

$('#btnTransferReady').on('click', function() {
    const rows = readyQuotes();
    if (!rows.length) { qtNotify('目前篩選範圍內沒有「料號ID與製程都已補齊」的報價單。', 'warn'); return; }
    const items = rows.reduce(function(a, r){ return a + Number(r.item_count); }, 0);
    const outside = readyQuotesAll().length - rows.length;
    if (!confirm('將把目前篩選範圍內已補齊的 ' + rows.length + ' 張報價單（共 ' + items + ' 筆項目）轉入正式報價單。\n\n' +
                 (outside > 0 ? ('※ 篩選範圍外還有 ' + outside + ' 張也已補齊、這次不會被轉入；要一次轉完請改按旁邊的「轉入全部已補齊」。\n\n') : '') +
                 '轉入後這些單就不會再出現在本頁，確定要執行嗎？')) return;
    doTransferQuotes(rows, $(this), '<i class="fa fa-check-square-o"></i> 一鍵轉入已補齊 <span id="qtReadyCnt">(' + rows.length + ')</span>');
});

// 點外部關閉搜尋結果下拉
$(document).on('click', function(e) {
    if (!$(e.target).closest('.qt-search-box').length) $('.qt-search-results').hide();
});

// ════════════════════════════════════════════════════════════════════════
// 依報價單號搜尋 → 修改料號／綁定的料號ID／製程標籤（2026-09-03）
//   本頁其他功能一律只作用於 pending_review=1（尚待確認的匯入單）；這個跳窗是唯一能碰到
//   「已經轉成正式」報價單的入口，而且只開放三個欄位（使用者拍板），後端走另一組 qsedit_* 動作，
//   會驗編輯權限並把每一次改動寫進 quotation_change_log。
//   刻意把項目放進 qtItemsCache／qtProcState：製程標籤選擇器（renderProcWidget／redrawProcCell／
//   saveItemProcess）就能整套沿用，不必為了跳窗再刻第二份製程 UI（鐵律4）。
// ════════════════════════════════════════════════════════════════════════
let qsQuoteId = null;          // 跳窗目前開著的報價單（null＝沒開）
let qsQuoteRow = null;         // 該報價單的表頭資料
let qsFormalQuotes = {};       // quote_id => true（已轉正式的單，寫入要走 qsedit_* 動作）
let qsHits = [];
let qsUnits = [];              // 數量單位主檔（stock_units），與報價單管理頁同一份來源，本頁只載一次

// 這一筆項目屬不屬於「已轉正式」的報價單。saveItemProcess／saveQuickBindPart 靠它決定要打哪一支 API，
// 打錯的話後端會回「此報價單已是正式資料，請至報價單管理頁編輯」。
function qsIsFormalItem(itemId) {
    const qid = findQuoteIdByItemId(itemId);
    return !!(qid && qsFormalQuotes[qid]);
}

function openQsEdit(term) {
    qsQuoteId = null; qsQuoteRow = null; qsHits = [];
    $('#qsResults').empty();
    $('#qsDetail').empty();
    $('#qsSearchMsg').text('');
    $('#qsTerm').val(term || '');
    qsBatchSel = {}; qsBatchQtyVal = ''; qsBatchUnitVal = ''; qsBatchMsgHtml = ''; qsLastChkIdx = null;
    openMask('qsEditMask');
    qsLoadUnits();
    if (String(term || '').trim() !== '') qsDoSearch();
    else setTimeout(function(){ $('#qsTerm').focus(); }, 50);
}

function closeQsEdit() {
    closeMask('qsEditMask');
    qsQuoteId = null; qsQuoteRow = null;
}

function qsDoSearch() {
    const term = $('#qsTerm').val().trim();
    if (!term) { $('#qsSearchMsg').html('<span style="color:#DD5138;">請輸入報價單號</span>'); $('#qsTerm').focus(); return; }
    $('#qsSearchMsg').html('<i class="fa fa-spinner fa-spin"></i> 搜尋中…');
    $('#qsResults').empty(); $('#qsDetail').empty(); qsQuoteId = null;
    $.get(API_URL, { action: 'qsedit_search', term: term }, function(res) {
        if (!res.success) { $('#qsSearchMsg').html('<span style="color:#DD5138;">搜尋失敗：' + escapeQt(res.message || '') + '</span>'); return; }
        qsHits = res.data || [];
        if (!qsHits.length) {
            $('#qsSearchMsg').html('<span style="color:#DD5138;">找不到單號含「' + escapeQt(term) + '」的報價單</span>');
            return;
        }
        $('#qsSearchMsg').text('找到 ' + qsHits.length + ' 張' + (res.truncated ? '（只顯示前 50 張，請再多打幾碼）' : ''));
        // 只有一張時直接開，不用再點一次（單號多半是整串貼進來的）
        if (qsHits.length === 1) { qsRenderHits(qsHits[0].quote_id); qsOpenQuote(qsHits[0].quote_id); }
        else qsRenderHits(null);
    });
}

function qsRenderHits(activeId) {
    let html = '';
    qsHits.forEach(function(r) {
        const noDs = Number(r.items_no_dsetting) || 0, noPc = Number(r.items_no_process) || 0, cnt = Number(r.item_count) || 0;
        html += '<div class="qs-hit' + (String(activeId) === String(r.quote_id) ? ' on' : '') + '" data-qid="' + r.quote_id + '">' +
            '<span class="qno">' + escapeQt(r.quote_no) + '</span>' +
            '<span>' + fmtDate(r.quote_date) + '</span>' +
            '<span>客戶：' + escapeQt(r.client_name || '（未設定）') + (r.client_id ? ' <small style="color:#aaa">(' + escapeQt(r.client_id) + ')</small>' : '') + '</span>' +
            '<span>項目 ' + cnt + ' 筆</span>' +
            (Number(r.pending_review) === 1
                ? '<span class="qt-badge warn">尚待確認</span>'
                : '<span class="qt-badge ok">已轉正式</span>') +
            (noDs > 0 ? '<span class="qt-badge warn">料號ID缺 ' + noDs + '</span>' : '') +
            (noPc > 0 ? '<span class="qt-badge warn">製程缺 ' + noPc + '</span>' : '') +
            '<span style="margin-left:auto;color:#8a5a2b;">開啟修改 <i class="fa fa-angle-right"></i></span>' +
            '</div>';
    });
    $('#qsResults').html(html);
}
$(document).on('click', '.qs-hit', function() { qsOpenQuote($(this).data('qid')); });

function qsOpenQuote(qid) {
    // 換一張單＝勾選與批次條件全部歸零（沿用上一張單的勾選會改到完全不相干的項目）
    if (String(qsQuoteId) !== String(qid)) {
        qsBatchSel = {}; qsBatchQtyVal = ''; qsBatchUnitVal = ''; qsBatchMsgHtml = ''; qsLastChkIdx = null;
    }
    qsQuoteId = qid;
    qsRenderHits(qid);
    const hit = qsHits.find(function(r){ return String(r.quote_id) === String(qid); });
    qsFormalQuotes[qid] = hit ? (Number(hit.pending_review) !== 1) : false;
    $('#qsDetail').html('<div style="padding:14px;color:#999;"><i class="fa fa-spinner fa-spin"></i> 載入項目中…</div>');
    // get_detail 不分 pending_review，正式與待確認的單都拿得到，不必另做一支載入用的 action
    $.get(API_URL, { action: 'get_detail', quote_id: qid }, function(res) {
        if (!res.success) { $('#qsDetail').html('<div style="color:#DD5138;padding:10px;">載入失敗：' + escapeQt(res.message || '') + '</div>'); return; }
        qsQuoteRow = res.data;
        qsFormalQuotes[qid] = Number(res.data.pending_review) !== 1;
        qtItemsCache[qid] = res.data.items || [];
        qsDrawItems();
    });
}

function qsDrawItems() {
    if (qsQuoteId === null) return;
    const items = qtItemsCache[qsQuoteId];
    // 清單重抓時 qtItemsCache 會被整個清空（loadPendingList），跳窗還開著就會沒東西可畫；
    // 這裡自己補抓一次，不要留一個空白跳窗讓人以為資料不見了
    if (!items) { qsOpenQuote(qsQuoteId); return; }
    const r = qsQuoteRow || {};
    const isFormal = !!qsFormalQuotes[qsQuoteId];

    let html = '<div class="qs-head">' +
        '<span class="qno">' + escapeQt(r.quote_no || '') + '</span>' +
        '<span>' + fmtDate(r.quote_date) + '</span>' +
        '<span>客戶：' + escapeQt(r.client_name || '（未設定）') + (r.client_id ? ' <small style="color:#aaa">(' + escapeQt(r.client_id) + ')</small>' : '') + '</span>' +
        '<span>項目 ' + items.length + ' 筆</span>' +
        '<span>總金額：<b id="qsTotalAmt">' + qtFmtMoney(r.total_amount) + '</b></span>' +
        (isFormal ? '<span class="qt-badge ok">已轉正式</span>' : '<span class="qt-badge warn">尚待確認</span>') +
        '</div>';

    html += '<div class="qs-tip">' +
        (isFormal
            ? '這是<b>已經轉成正式</b>的報價單，本畫面只開放修改<b>料號</b>、<b>綁定的料號ID</b>、<b>製程標籤</b>與<b>數量／數量單位</b>，其餘欄位請至報價單管理頁編輯。每一次修改都會記進該報價單的變更紀錄。'
            : '這張單還在「尚待確認」清單裡，本畫面的修改與清單上的操作是同一份資料。') +
        '　改了<b>料號文字</b>而它跟原本綁定的料號主檔不一樣時，<b>會自動解除料號ID綁定</b>並要求重新綁定（避免留下「料號寫 A、實際綁到 B 的圖面與檢驗標準」這種看不出來的錯）。' +
        '　改了<b>數量</b>時，這一筆的金額（數量×單價）與整張單的<b>總金額會一併重算</b>。</div>';

    if (!CAN_EDIT) html += '<div class="qs-err" style="margin-bottom:6px;">您沒有編輯權限，以下僅供檢視。</div>';
    if (CAN_EDIT) html += qsBatchBarHtml();

    html += '<table class="qs-item-table"><thead><tr>' +
        (CAN_EDIT ? '<th class="qs-chk-cell" style="width:28px;"><input type="checkbox" id="qsChkAll" title="全選／全部取消"></th>' : '') +
        '<th style="width:40px;">#</th>' +
        '<th style="width:230px;">料號</th>' +
        '<th>規格</th>' +
        '<th style="width:170px;">數量／單位</th>' +
        '<th style="width:70px;">單價</th>' +
        '<th style="width:190px;">料號ID綁定</th>' +
        '<th style="min-width:260px;">製程標籤</th>' +
        '</tr></thead><tbody>';

    items.forEach(function(it, idx) {
        ensureProcState(it);
        const prevItemId = idx > 0 ? items[idx - 1].item_id : null;
        html += '<tr data-item="' + it.item_id + '">' +
            (CAN_EDIT ? ('<td class="qs-chk-cell"><input type="checkbox" class="qs-row-chk" data-item="' + it.item_id +
                         '" data-idx="' + idx + '"' + (qsBatchSel[it.item_id] ? ' checked' : '') + '></td>') : '') +
            '<td>' + (idx + 1) + '</td>' +
            '<td>' + qsPartNoCell(it) + '</td>' +
            '<td>' + escapeQt(it.specification || '') + '</td>' +
            '<td>' + qsQtyCell(it) + '</td>' +
            '<td>' + escapeQt(it.unit_price) + '</td>' +
            '<td>' + qsBindCell(it) + '</td>' +
            '<td>' + (CAN_EDIT ? renderProcWidget(it.item_id, prevItemId, items.length) : qsProcReadOnly(it)) + '</td>' +
            '</tr>';
    });
    html += '</tbody></table>';
    $('#qsDetail').html(html);
    if (CAN_EDIT) qsBatchSync();
}

// 料號欄：文字框＋儲存。原文放在 data-orig，改過才讓儲存鈕亮起來（避免整表被無意義地重存一輪）
function qsPartNoCell(it) {
    const txt = String(it.product_id == null ? '' : it.product_id);
    if (!CAN_EDIT) return partLinkHtml(txt, it.d_setting_d_id);
    return '<div>' +
        '<input type="text" class="form-control input-sm qs-partno-in" maxlength="30" ' +
               'data-item="' + it.item_id + '" data-orig="' + escapeQt(txt) + '" value="' + escapeQt(txt) + '">' +
        '<div style="margin-top:3px;">' +
            '<button type="button" class="btn btn-primary btn-xs qs-partno-save" data-item="' + it.item_id + '" disabled>' +
                '<i class="fa fa-save"></i> 儲存料號</button> ' +
            partLinkHtml(txt, it.d_setting_d_id) +
        '</div>' +
        '<div class="qs-err" data-err="' + it.item_id + '"></div>' +
        '</div>';
}

// 數量／單位欄：做法與料號欄一致（原值放 data-orig、改過儲存鈕才亮、當場驗、錯誤原因寫在欄位下方）。
// 單位下拉的選項來源與報價單管理頁同一份（stock_units），並一律保留「目前這一筆的單位」——
// 舊匯入資料存的是大寫 PCS，單位主檔登記的符號卻是小寫 pcs，不保留的話一打開就被改掉了。
function qsQtyCell(it) {
    const qty  = String(it.quantity == null ? '' : it.quantity);
    const unit = String(it.unit || 'PCS');
    if (!CAN_EDIT) return escapeQt(qty) + ' ' + escapeQt(unit);
    // 階梯報價的數量是由各階距決定的（報價單管理頁的數量欄本來就是反灰），這裡同樣只開放單位；
    // 要改階距請勾選該列後按「改成階梯數量計價」（同一個跳窗，不必再跑一趟報價單管理頁）
    const tiered = Number(it.is_tiered) === 1;
    return '<div class="qs-qty-wrap">' +
            '<input type="number" min="0" step="1" class="form-control input-sm qs-qty-in" ' +
                   'data-item="' + it.item_id + '" data-orig="' + escapeQt(qty) + '" value="' + escapeQt(qty) + '"' +
                   (tiered ? ' disabled title="階梯報價的數量由各階距決定，勾選本列後按「改成階梯數量計價」即可調整階距"' : '') + '>' +
            '<select class="form-control input-sm qs-unit-in" data-item="' + it.item_id + '" ' +
                    'data-orig="' + escapeQt(unit) + '">' + qsUnitOptions(unit) + '</select>' +
        '</div>' +
        '<div style="margin-top:3px;">' +
            '<button type="button" class="btn btn-primary btn-xs qs-qty-save" data-item="' + it.item_id + '" disabled>' +
                '<i class="fa fa-save"></i> 儲存數量</button>' +
        '</div>' +
        (tiered ? '<div class="qs-warn">階梯報價，數量由階距決定（勾選本列可改階距）</div>' : '') +
        '<div class="qs-err" data-qerr="' + it.item_id + '"></div>';
}

// 單位下拉的選項（比照報價單管理頁 buildUnitOptions：unit_symbol 優先、沒有才用 unit_name；
// 清單裡沒有目前這個值時補一個，才不會一打開就把舊資料的單位改掉）
function qsUnitOptions(selectedUnit) {
    const sel = selectedUnit || 'PCS';
    let opts = '';
    qsUnits.forEach(function(u) {
        const val = u.unit_symbol || u.unit_name;
        opts += '<option value="' + escapeQt(val) + '"' + (val === sel ? ' selected' : '') + '>' + escapeQt(val) + '</option>';
    });
    if (!opts || !qsUnits.some(function(u){ return (u.unit_symbol || u.unit_name) === sel; })) {
        opts = '<option value="' + escapeQt(sel) + '" selected>' + escapeQt(sel) + '</option>' + opts;
    }
    return opts;
}

// 單位主檔只在本頁載入一次（跳窗每次重畫都要用）。載回來時跳窗已經開著就重畫一次，
// 不然使用者會看到一個只有一個選項的單位下拉。
function qsLoadUnits(cb) {
    if (qsUnits.length) { if (cb) cb(); return; }
    $.get(API_URL, { action: 'get_units' }, function(res) {
        if (res && res.success) qsUnits = res.units || [];
        if (qsQuoteId !== null) qsDrawItems();
        if (cb) cb();
    });
}

// ── 批次修改數量／單位 ──────────────────────────────────────────────
// 舊匯入的單子常常是「整張單的單位都打錯」或「整張單的數量都是 0」，一列一列改沒有意義。
// 勾選要改的列，填數量或單位（兩個各自可留空＝不變更），一次送出；規則與單筆完全相同
// （後端共用同一支 qsedit_apply_qty），驗不過的那幾筆會被略過並回報原因，不會整批卡住。
let qsBatchSel = {};      // item_id => true（勾選狀態，跳窗重畫時要還原，否則按一下單筆儲存就全部消失）
let qsBatchQtyVal = '';   // 批次列上填的數量／單位也要跨重畫保留
let qsBatchUnitVal = '';
let qsBatchMsgHtml = '';  // 上一次批次修改的結果（略過了哪幾筆）
let qsLastChkIdx = null;  // Shift 連續勾選的起點

function qsBatchBarHtml() {
    let uopt = '<option value="">（不變更）</option>';
    qsUnits.forEach(function(u) {
        const v = u.unit_symbol || u.unit_name;
        uopt += '<option value="' + escapeQt(v) + '"' + (v === qsBatchUnitVal ? ' selected' : '') + '>' + escapeQt(v) + '</option>';
    });
    return '<div class="qs-batch">' +
        '<b><i class="fa fa-list-ul"></i> 批次修改</b>' +
        '<span>數量 <input type="number" min="0" step="1" id="qsBatchQty" class="form-control input-sm" ' +
              'placeholder="不變更" value="' + escapeQt(qsBatchQtyVal) + '" data-eg-skip></span>' +
        '<span>單位 <select id="qsBatchUnit" class="form-control input-sm">' + uopt + '</select></span>' +
        '<button type="button" class="btn btn-warning btn-sm" id="qsBatchApply" disabled>' +
            '<i class="fa fa-check"></i> 套用到勾選的 <b id="qsBatchCnt">0</b> 筆</button>' +
        '<button type="button" class="btn btn-success btn-sm" id="qsTierBtn" disabled ' +
                'title="把勾選的那幾列收成一筆項目＋多段階距（同一個料號在不同數量區間的價格）">' +
            '<i class="fa fa-sort-amount-asc"></i> 改成階梯數量計價 <b id="qsTierCnt">0</b></button>' +
        '<span id="qsBatchMsg">' + qsBatchMsgHtml + '</span>' +
        '<div class="qs-batch-hint">數量與單位<b>留空＝不變更</b>；' +
            '<b>階梯報價</b>的項目會自動略過數量（單位照樣改得動），做完會列出哪幾筆略過了。' +
            '勾選框可按住 <b>Shift</b> 點第二格連續選取一整段。<br>' +
            '舊匯入常把「分量計價」拆成好幾列（1-49／50-299／300-499…），那其實是同一筆報價的幾段階距：' +
            '把那幾列<b>同一個料號</b>的勾起來，按<b>改成階梯數量計價</b>就會收成一筆項目＋多段階距；' +
            '勾<b>一列</b>則是把那一列轉成階梯，或改它現有的階距。</div>' +
        '</div>';
}

// 勾選數、按鈕狀態、即時驗證（與單筆同一組規則）。每次重畫或勾選變動都呼叫。
function qsBatchSync() {
    const $bar = $('#qsBatchApply');
    if (!$bar.length) return;
    const ids = qsBatchCheckedIds();
    $('#qsBatchCnt').text(ids.length);
    const qty = String($('#qsBatchQty').val() || '').trim();
    const unit = String($('#qsBatchUnit').val() || '');
    qsBatchQtyVal = qty; qsBatchUnitVal = unit;
    let msg = '';
    if (qty !== '' && !/^\d+$/.test(qty)) msg = '數量請填 0 以上的整數';
    else if (qty !== '' && Number(qty) > 999999999) msg = '數量超過上限（999,999,999）';
    $('#qsBatchQty').css('border-color', msg ? '#DD5138' : '');
    if (msg) { $('#qsBatchMsg').html('<span style="color:#DD5138;">' + escapeQt(msg) + '</span>'); }
    else if (qsBatchMsgHtml) { $('#qsBatchMsg').html(qsBatchMsgHtml); }
    else { $('#qsBatchMsg').empty(); }
    $bar.prop('disabled', !!msg || ids.length === 0 || (qty === '' && unit === ''));
    // 改成階梯：只看勾了幾列，與上面的數量／單位條件無關
    $('#qsTierCnt').text(ids.length ? '（' + ids.length + '）' : '');
    $('#qsTierBtn').prop('disabled', ids.length === 0);
    // 全選框：全部勾起來才打勾
    const $rows = $('.qs-row-chk');
    $('#qsChkAll').prop('checked', $rows.length > 0 && ids.length === $rows.length);
}

function qsBatchCheckedIds() {
    return $('.qs-row-chk:checked').map(function(){ return String($(this).data('item')); }).get();
}

$(document).on('change', '#qsChkAll', function() {
    const on = $(this).is(':checked');
    $('.qs-row-chk').each(function() {
        this.checked = on;
        qsBatchSel[$(this).data('item')] = on ? true : false;
    });
    qsLastChkIdx = null;
    qsBatchSync();
});
$(document).on('click', '.qs-row-chk', function(e) {
    const idx = Number($(this).data('idx'));
    // Shift 連續勾選：與「快速套用」掃描結果那邊同一個操作習慣
    if (e.shiftKey && qsLastChkIdx !== null && qsLastChkIdx !== idx) {
        const on = this.checked, a = Math.min(qsLastChkIdx, idx), b = Math.max(qsLastChkIdx, idx);
        $('.qs-row-chk').each(function() {
            const i = Number($(this).data('idx'));
            if (i >= a && i <= b) { this.checked = on; qsBatchSel[$(this).data('item')] = on ? true : false; }
        });
    }
    qsLastChkIdx = idx;
    qsBatchSel[$(this).data('item')] = this.checked ? true : false;
    qsBatchSync();
});
$(document).on('input', '#qsBatchQty', function() { qsBatchMsgHtml = ''; qsBatchSync(); });
$(document).on('change', '#qsBatchUnit', function() { qsBatchMsgHtml = ''; qsBatchSync(); });
$(document).on('keydown', '#qsBatchQty', function(e) {
    if (e.key === 'Enter') { e.preventDefault(); e.stopPropagation(); if (!$('#qsBatchApply').prop('disabled')) qsBatchApply(); }
});
$(document).on('click', '#qsBatchApply', function() { qsBatchApply(); });

function qsBatchApply() {
    const ids = qsBatchCheckedIds();
    const qty = String($('#qsBatchQty').val() || '').trim();
    const unit = String($('#qsBatchUnit').val() || '');
    if (!ids.length || (qty === '' && unit === '')) return;
    const what = [];
    if (qty !== '') what.push('數量改成 ' + qty);
    if (unit !== '') what.push('單位改成 ' + unit);
    if (!confirm('要把勾選的 ' + ids.length + ' 筆項目' + what.join('、') + ' 嗎？\n\n' +
                 '這一筆一筆的金額與整張單的總金額會一併重算，動作會記進報價單的變更紀錄。')) return;
    const $btn = $('#qsBatchApply').prop('disabled', true);
    const data = { action: 'qsedit_set_qty_batch', item_ids: JSON.stringify(ids) };
    // 留空的欄位「不送」而不是送空字串：後端以「有沒有這個參數」判定要不要變更
    if (qty !== '') data.quantity = qty;
    if (unit !== '') data.unit = unit;
    $.post(API_URL, data, function(res) {
        $btn.prop('disabled', false);
        if (!res.success) { qsBatchMsgHtml = '<span style="color:#DD5138;">' + escapeQt(res.message || '批次修改失敗') + '</span>'; qsBatchSync(); return; }
        const map = {};
        (res.items || []).forEach(function(x) { map[String(x.item_id)] = x['new']; });
        Object.keys(qtItemsCache).forEach(function(qid) {
            (qtItemsCache[qid] || []).forEach(function(x) {
                const n = map[String(x.item_id)];
                if (n) { x.quantity = n.quantity; x.unit = n.unit; x.amount = n.amount; }
            });
        });
        if (qsQuoteRow) qsQuoteRow.total_amount = res.total_amount;
        // 套用完把條件與勾選清空（比照本頁「快速套用」的既有做法）：不清的話接著再按一次
        // 用的會是上一批的條件與上一批的勾選，很容易多改一輪卻不自知
        qsBatchSel = {}; qsBatchQtyVal = ''; qsBatchUnitVal = ''; qsLastChkIdx = null;
        let m = '<span class="qs-batch-res">已修改 <b>' + res.applied + '</b> 筆';
        if (res.unchanged) m += '、內容相同未變動 ' + res.unchanged + ' 筆';
        if ((res.skipped || []).length) {
            m += '、<span style="color:#DD5138;">略過 ' + res.skipped.length + ' 筆</span>（' +
                 res.skipped.map(function(x){ return escapeQt(x.product_id) + '：' + escapeQt(x.reason); }).join('；') + '）';
        }
        m += (res.total_changed ? '，總金額重算為 ' + qtFmtMoney(res.total_amount) : '') + '</span>';
        qsBatchMsgHtml = m;
        const qid = qsQuoteId;
        if (qid) drawItems(qid, qtItemsCache[qid]);
        qsDrawItems();
        showQtToast('批次修改完成：成功 ' + res.applied + ' 筆' +
                    ((res.skipped || []).length ? '、略過 ' + res.skipped.length + ' 筆' : ''));
    });
}

// ════════════════════════════════════════════════════════════════════════
// 改成階梯數量計價（2026-09-21 使用者交辦）
//   舊匯入把「分量計價」拆成好幾列各自獨立的項目（同一個料號，規格寫著 1-49／50-299／300-499／500以上），
//   那其實是同一筆報價的幾段階距。正式的階梯報價只有一種形狀＝**一筆項目＋多段階距**
//   （與報價單管理頁的階梯模式同一份資料結構），所以勾選的那幾列會被收成階距、其餘列的項目就不再存在。
//   ・勾一列＝把那一列轉成階梯，或改它現有的階距（已經是階梯的項目會把階距整組帶出來給人改，
//     不必再跑一趟報價單管理頁——那一頁改完會動到簽核狀態）。
//   ・驗證（下限整數、上限不可小於下限、階距不可重疊、只有最後一階可以無上限）前端即時做一次，
//     後端 qsedit_tier_normalize() 以同一組規則再做一次（鐵律8）。
// ════════════════════════════════════════════════════════════════════════
let qsTierData = null;   // 後端回來的 { quote_id, quote_no, items[], orders{} }
let qsTierRows = [];     // 畫面上的階距列
let qsTierKeep = 0;      // 保留哪一列當階梯項目（其餘列會被收掉）

$(document).on('click', '#qsTierBtn', function() { qsOpenTier(); });

function qsOpenTier() {
    const ids = qsBatchCheckedIds();
    if (!ids.length) return;
    qsTierData = null; qsTierRows = []; qsTierKeep = 0;
    $('#qsTierErr').empty();
    $('#qsTierApply').prop('disabled', true);
    $('#qsTierBody').html('<div style="padding:14px;color:#999;"><i class="fa fa-spinner fa-spin"></i> 載入中…</div>');
    openMask('qsTierMask');
    $.post(API_URL, { action: 'qsedit_tier_info', item_ids: JSON.stringify(ids) }, function(res) {
        if (!res.success) {
            $('#qsTierBody').html('<div class="qs-err">' + escapeQt(res.message || '載入失敗') + '</div>');
            return;
        }
        qsTierData = res.data;
        qsTierInit();
        qsTierRender();
    });
}

// 數字顯示：去掉尾隨的 0（183.00 → 183），與本頁其他金額欄位一致
function qsTierNum(v) {
    const n = parseFloat(v);
    return isNaN(n) ? '0' : String(n);
}

// 規格文字裡的數量區間（「分量計價1-49」「500以上」）。
// **一定要與該列的數量交叉確認才採用**——料號與規格本來就常含數字與「-」（例 1P-5HP），
// 不確認就會把料號的一段數字當成階距，而且畫面上完全看不出來是怎麼跑出來的。
function qsTierParseSpec(spec, qty) {
    const s = String(spec || ''), q = Number(qty);
    let out = null, m;
    const re = /(\d+)\s*[-~〜～－–]\s*(\d+)/g;
    while ((m = re.exec(s)) !== null) {
        if (Number(m[1]) === q && Number(m[2]) >= q) out = { max: Number(m[2]) };
    }
    const re2 = /(\d+)\s*(?:以上|↑)/g;
    while ((m = re2.exec(s)) !== null) {
        if (Number(m[1]) === q) out = { max: null };
    }
    return out;
}

// 合併之後規格上那段「分量計價1-49」就不對了（階距已經自己一欄一欄列出來），
// 預設幫忙去掉，原文仍列在旁邊可以改回去
function qsTierCleanSpec(s) {
    return String(s || '')
        .replace(/\s*[^\s]*計價\s*\d+\s*(?:[-~〜～－–]\s*\d+|以上|↑)?\s*$/, '')
        .replace(/\s*\d+\s*(?:[-~〜～－–]\s*\d+|以上)\s*$/, '')
        .trim();
}

function qsTierInit() {
    const items = (qsTierData.items || []).slice();
    const tiered = items.filter(function(x){ return Number(x.is_tiered) === 1; });
    // 已經是階梯的那一列優先留下來（它身上已經掛著階距與訂單綁定）
    qsTierKeep = Number(tiered.length ? tiered[0].item_id : items[0].item_id);

    let rows = [];
    items.forEach(function(it) {
        if (Number(it.is_tiered) === 1 && (it.tiers || []).length) {
            // 既有階距整組帶出來（容差欄位本畫面沒有，原樣帶著走，不可以靜靜洗掉）
            (it.tiers || []).forEach(function(t) {
                rows.push({
                    qty_min: String(parseInt(t.qty_min, 10) || 0),
                    qty_max: (t.qty_max === null || t.qty_max === '') ? '' : String(parseInt(t.qty_max, 10)),
                    unit_price: qsTierNum(t.unit_price),
                    src: '原有階距',
                    tolerance_value: (t.tolerance_value === null || t.tolerance_value === '') ? '' : String(parseFloat(t.tolerance_value)),
                    tolerance_unit: t.tolerance_unit || '',
                    tolerance_note: t.tolerance_note || ''
                });
            });
        } else {
            rows.push({
                qty_min: String(Number(it.quantity) || 0),
                qty_max: '',
                unit_price: qsTierNum(it.unit_price),
                src: '第 ' + (it.sort_order || '?') + ' 列',
                _spec: it.specification, _qty: Number(it.quantity) || 0,
                tolerance_value: '', tolerance_unit: '', tolerance_note: ''
            });
        }
    });
    rows.sort(function(a, b){ return Number(a.qty_min) - Number(b.qty_min); });
    // 上限：規格文字對得起來就用它，否則用「下一階的下限 −1」；最後一階留空＝無上限
    rows.forEach(function(r, i) {
        if (r.qty_max !== '') return;
        if (r._spec !== undefined) {
            const p = qsTierParseSpec(r._spec, r._qty);
            if (p && p.max !== null) { r.qty_max = String(p.max); r.src += '（規格）'; return; }
            if (p && p.max === null) { r.src += '（規格：以上）'; return; }
        }
        if (i < rows.length - 1) {
            const nx = Number(rows[i + 1].qty_min);
            if (nx > Number(r.qty_min)) r.qty_max = String(nx - 1);
        }
    });
    qsTierRows = rows;
}

function qsTierRender() {
    const d = qsTierData || {}, items = d.items || [];
    const keep = items.filter(function(x){ return Number(x.item_id) === qsTierKeep; })[0] || items[0] || {};
    const multi = items.length > 1;
    const orders = d.orders || {};

    let html = '<div class="qs-head">' +
        '<span class="qno">' + escapeQt(d.quote_no || '') + '</span>' +
        '<span>料號：<b>' + escapeQt(keep.product_id || '') + '</b></span>' +
        '<span>勾選 ' + items.length + ' 列</span>' +
        (Number(d.pending_review) === 1 ? '<span class="qt-badge warn">尚待確認</span>' : '<span class="qt-badge ok">已轉正式</span>') +
        '</div>';

    html += '<div class="qs-tip">階梯報價＝<b>同一個料號在不同數量區間的價格</b>，在系統裡是「一筆項目＋多段階距」。' +
        (multi ? '勾選的 <b>' + items.length + '</b> 列會收成下面這幾段階距，<b>只留一列</b>當階梯項目、其餘列不再是獨立項目'
               + '——不收的話整張單的總金額會把同一批貨重複算好幾次。'
               : '這一列會轉成階梯項目，數量與單價改由各階距決定。') +
        '　階梯項目的金額＝<b>各階「下限 × 單價」的加總</b>（與報價單管理頁同一套算法）。</div>';

    // 保留哪一列（多列時才要選）
    if (multi) {
        html += '<div style="margin:8px 0;"><b style="color:#5b3a1e;font-size:12px;">保留哪一列當階梯項目？</b>' +
                '<span class="qs-tier-src">（留下來的那一列的規格、料號ID綁定與製程標籤會被沿用；其餘列會被收掉）</span>';
        html += '<table class="qs-item-table" style="margin-top:4px;"><thead><tr>' +
                '<th style="width:30px;"></th><th style="width:44px;">列</th><th>規格</th>' +
                '<th style="width:90px;">數量</th><th style="width:80px;">單價</th>' +
                '<th style="width:110px;">料號ID</th><th style="width:90px;">訂單</th>' +
                '</tr></thead><tbody>';
        items.forEach(function(it) {
            const iid = Number(it.item_id);
            const od  = orders[iid] || [];
            html += '<tr>' +
                '<td style="text-align:center;"><input type="radio" name="qsTierKeep" class="qs-tier-keep-rd" value="' + iid + '"' +
                    (iid === qsTierKeep ? ' checked' : '') + '></td>' +
                '<td>' + escapeQt(it.sort_order) + '</td>' +
                '<td style="font-size:11px;">' + escapeQt(it.specification || '') +
                    (Number(it.is_tiered) === 1 ? ' <span class="qt-badge ok qs-tier-keep">已是階梯</span>' : '') + '</td>' +
                '<td style="text-align:right;">' + escapeQt(it.quantity) + ' ' + escapeQt(it.unit || '') + '</td>' +
                '<td style="text-align:right;">' + escapeQt(qsTierNum(it.unit_price)) + '</td>' +
                '<td>' + (it.d_setting_d_id ? ('#' + it.d_setting_d_id) : '<span style="color:#999;">未綁定</span>') + '</td>' +
                '<td>' + (od.length ? ('<span class="qt-badge warn qs-tier-keep">' + od.length + ' 張</span>') : '<span style="color:#999;">—</span>') + '</td>' +
                '</tr>';
        });
        html += '</tbody></table></div>';
    }

    // 規格與單位
    const cleaned = qsTierCleanSpec(keep.specification);
    html += '<div style="margin:8px 0;display:flex;gap:10px;align-items:flex-start;flex-wrap:wrap;font-size:12px;color:#5b3a1e;">' +
        '<span>品名規格 <input type="text" id="qsTierSpec" class="form-control input-sm" style="width:380px;display:inline-block;" ' +
              'maxlength="100" value="' + escapeQt(cleaned) + '"></span>' +
        '<span>單位 <select id="qsTierUnit" class="form-control input-sm" style="width:110px;display:inline-block;">' +
              qsUnitOptions(keep.unit || 'PCS') + '</select></span>' +
        '</div>';
    if (cleaned !== String(keep.specification || '')) {
        html += '<div class="qs-tier-src" style="margin:-4px 0 8px;">規格原文「' + escapeQt(keep.specification || '') +
                '」的數量區間已經一階一階列在下面，預設去掉；' +
                '<a href="javascript:void(0)" id="qsTierSpecOrig">改回原文</a></div>';
    }

    // 階距表（增刪列走共用 eg_input_rules.js 的 data-eg-row-add／del，不自刻鍵盤處理）
    html += '<table class="qs-tier-table"><thead><tr>' +
        '<th style="width:40px;">階</th><th style="width:110px;">數量下限</th><th style="width:130px;">數量上限</th>' +
        '<th style="width:120px;">單價</th><th style="width:120px;">小計</th><th>來源</th><th style="width:40px;"></th>' +
        '</tr></thead><tbody id="qsTierRows" data-eg-row-add="qsTierAddRow" data-eg-row-del="qsTierDelRow">';
    qsTierRows.forEach(function(r, i) {
        html += '<tr>' +
            '<td>' + (i + 1) + '</td>' +
            '<td><input type="text" inputmode="numeric" class="form-control input-sm qs-tier-qty qt-min" data-i="' + i + '" value="' + escapeQt(r.qty_min) + '"></td>' +
            '<td><input type="text" inputmode="numeric" class="form-control input-sm qs-tier-qty qt-max" data-i="' + i + '" value="' + escapeQt(r.qty_max) + '" data-eg-hint="留空＝無上限"></td>' +
            '<td><input type="text" inputmode="decimal" class="form-control input-sm qs-tier-price qt-price" data-i="' + i + '" value="' + escapeQt(r.unit_price) + '"></td>' +
            '<td class="qs-tier-sub" data-sub="' + i + '"></td>' +
            '<td class="qs-tier-src">' + escapeQt(r.src || '') +
                ((r.tolerance_value !== '' && r.tolerance_value !== undefined) ? '　<b>保留容差 ' + escapeQt(r.tolerance_value) + escapeQt(r.tolerance_unit || '') + '</b>' : '') +
                '</td>' +
            '<td><button type="button" class="btn btn-default btn-xs qs-tier-del" data-i="' + i + '" title="刪除這一階">✕</button></td>' +
            '</tr>';
    });
    html += '</tbody></table>' +
        '<div style="margin-top:5px;"><button type="button" class="btn btn-default btn-xs" id="qsTierAdd">' +
        '<i class="fa fa-plus"></i> 新增一階</button> ' +
        '<span class="qs-tier-src">最後一階的<b>數量上限留空＝無上限</b>；階距不可以重疊。' +
        '在最後一列按 <b>↓</b> 也會自動加一列。</span></div>';

    html += '<div class="qs-tier-sum" id="qsTierSum"></div>';

    // 會被收掉的列 & 訂單綁定：按下去之前就要讓人看到
    const drops = items.filter(function(x){ return Number(x.item_id) !== qsTierKeep; });
    let odCnt = 0;
    drops.forEach(function(x){ odCnt += (orders[Number(x.item_id)] || []).length; });
    if (drops.length) {
        html += '<div class="qs-tier-drop"><b>套用後這 ' + drops.length + ' 列就不再是獨立項目</b>（內容會完整寫進這張報價單的變更紀錄，' +
                '但畫面上不能復原）：<br>' +
                drops.map(function(x){
                    return '　第 ' + escapeQt(x.sort_order) + ' 列　' + escapeQt(x.specification || '') +
                           '　數量 ' + escapeQt(x.quantity) + '　單價 ' + escapeQt(qsTierNum(x.unit_price));
                }).join('<br>') + '</div>';
        if (odCnt) {
            html += '<div class="qs-tier-drop"><b>其中 ' + odCnt + ' 張訂單綁在這幾列上</b>，' +
                    '套用後會自動改綁到留下來的那一列（訂單讀到的單價會變成「依訂購數量套用的階距單價」）：<br>' +
                    drops.map(function(x){
                        const od = orders[Number(x.item_id)] || [];
                        if (!od.length) return '';
                        return '　第 ' + escapeQt(x.sort_order) + ' 列 → ' +
                               od.map(function(o){ return escapeQt(o.Order_oo || ('#' + o.Order_id)); }).join('、');
                    }).filter(function(s){ return s; }).join('<br>') + '</div>';
        }
    }

    $('#qsTierBody').html(html);
    qsTierSync();
}

// 畫面 → qsTierRows（重繪前一定要先收，不然使用者剛打的字會被洗掉）
function qsTierCollect() {
    $('#qsTierRows tr').each(function(i) {
        if (!qsTierRows[i]) qsTierRows[i] = { src: '新增', tolerance_value: '', tolerance_unit: '', tolerance_note: '' };
        qsTierRows[i].qty_min    = String($(this).find('.qt-min').val() || '').trim();
        qsTierRows[i].qty_max    = String($(this).find('.qt-max').val() || '').trim();
        qsTierRows[i].unit_price = String($(this).find('.qt-price').val() || '').trim();
    });
    qsTierRows = qsTierRows.slice(0, $('#qsTierRows tr').length);
}

// 即時驗證＋小計＋合計（規則與後端 qsedit_tier_normalize() 相同）
// **重疊這種跨列的錯也一定要把欄位標紅**：只在下面寫一行原因，使用者還是得自己一列一列找是哪兩階撞到
function qsTierSync() {
    qsTierCollect();
    let err = '', sum = 0;
    const n = qsTierRows.length;
    const badMin = [], badMax = [], badP = [];

    // 第一輪：每一欄自己合不合法＋小計
    qsTierRows.forEach(function(r, i) {
        badMin[i] = !(/^\d+$/.test(r.qty_min) && Number(r.qty_min) <= 999999999);
        badMax[i] = !(r.qty_max === '' || (/^\d+$/.test(r.qty_max) && Number(r.qty_max) <= 999999999 && Number(r.qty_max) >= Number(r.qty_min)));
        badP[i]   = !/^\d+(\.\d{1,6})?$/.test(r.unit_price);
        const good = !badMin[i] && !badP[i];
        if (good) sum += Number(r.qty_min) * Number(r.unit_price);
        $('[data-sub="' + i + '"]').text(good ? qtFmtMoney(Number(r.qty_min) * Number(r.unit_price)) : '—');
        if (!err) {
            if (badMin[i]) err = '第 ' + (i + 1) + ' 階的「數量下限」請填 0 以上的整數';
            else if (badMax[i]) err = '第 ' + (i + 1) + ' 階的「數量上限」請填不小於下限的整數，或留空＝無上限';
            else if (badP[i]) err = '第 ' + (i + 1) + ' 階的「單價」請填 0 以上的數字（最多 6 位小數）';
        }
    });

    // 第二輪：跨列的錯（沒填上限／重疊／沒有由小到大），兩邊的欄位都標紅
    qsTierRows.forEach(function(r, i) {
        if (badMin[i] || badMax[i]) return;
        if (i < n - 1) {
            const nx = qsTierRows[i + 1];
            if (r.qty_max === '') {
                badMax[i] = true;
                if (!err) err = '第 ' + (i + 1) + ' 階沒有填數量上限，只有最後一階可以無上限';
            } else if (!badMin[i + 1] && Number(r.qty_max) >= Number(nx.qty_min)) {
                badMax[i] = true; badMin[i + 1] = true;
                if (!err) err = '第 ' + (i + 1) + ' 階（～' + r.qty_max + '）與第 ' + (i + 2) + ' 階（' + nx.qty_min +
                                ' 起）重疊了，同一個訂購量不可以對到兩個單價';
            } else if (!badMin[i + 1] && Number(nx.qty_min) <= Number(r.qty_min)) {
                badMin[i + 1] = true;
                if (!err) err = '第 ' + (i + 2) + ' 階的數量下限要大於第 ' + (i + 1) + ' 階（請由小到大填）';
            }
        }
    });

    $('#qsTierRows tr').each(function(i) {
        $(this).find('.qt-min').toggleClass('bad', !!badMin[i]);
        $(this).find('.qt-max').toggleClass('bad', !!badMax[i]);
        $(this).find('.qt-price').toggleClass('bad', !!badP[i]);
    });
    if (!n) err = '至少要有一段階距';
    $('#qsTierSum').html('階梯項目金額＝各階「下限 × 單價」加總＝<b>' + qtFmtMoney(sum) + '</b>' +
        '　（' + n + ' 段階距）' +
        (qsTierData && qsTierData.items.length > 1
            ? '　整張單的總金額會在套用後一併重算' : ''));
    $('#qsTierErr').text(err);
    $('#qsTierApply').prop('disabled', !!err);
    return !err;
}

$(document).on('input', '#qsTierRows input', function(){ qsTierSync(); });
$(document).on('change', '.qs-tier-keep-rd', function(){
    qsTierCollect();
    qsTierKeep = Number($(this).val());
    qsTierRender();
});
$(document).on('click', '#qsTierSpecOrig', function(){
    const items = (qsTierData || {}).items || [];
    const keep = items.filter(function(x){ return Number(x.item_id) === qsTierKeep; })[0] || items[0] || {};
    $('#qsTierSpec').val(String(keep.specification || ''));
});
$(document).on('click', '#qsTierAdd', function(){ qsTierAddRow(); });
$(document).on('click', '.qs-tier-del', function(){
    qsTierCollect();
    if (qsTierRows.length <= 1) return;
    qsTierRows.splice(Number($(this).data('i')), 1);
    qsTierRender();
});

// 共用 eg_input_rules.js 規則6 的介面：不帶參數、加/刪最後一列後自己重繪
function qsTierAddRow() {
    qsTierCollect();
    const last = qsTierRows[qsTierRows.length - 1];
    let nextMin = '';
    if (last && /^\d+$/.test(last.qty_max)) nextMin = String(Number(last.qty_max) + 1);
    qsTierRows.push({ qty_min: nextMin, qty_max: '', unit_price: last ? last.unit_price : '',
                      src: '新增', tolerance_value: '', tolerance_unit: '', tolerance_note: '' });
    qsTierRender();
}
function qsTierDelRow() {
    qsTierCollect();
    if (qsTierRows.length <= 1) return;
    qsTierRows.pop();
    qsTierRender();
}

$(document).on('click', '#qsTierApply', function() {
    if (!qsTierSync()) return;
    const items = (qsTierData || {}).items || [];
    const drops = items.filter(function(x){ return Number(x.item_id) !== qsTierKeep; });
    const keep  = items.filter(function(x){ return Number(x.item_id) === qsTierKeep; })[0] || {};
    let msg = '要把料號 ' + (keep.product_id || '') + ' 改成 ' + qsTierRows.length + ' 段階梯數量計價嗎？';
    if (drops.length) {
        msg += '\n\n※ 勾選的另外 ' + drops.length + ' 列（第 ' +
               drops.map(function(x){ return x.sort_order; }).join('、') + ' 列）會被收成階距，' +
               '之後不再是獨立項目，畫面上無法復原（內容會完整寫進變更紀錄）。';
        let od = 0; drops.forEach(function(x){ od += ((qsTierData.orders || {})[Number(x.item_id)] || []).length; });
        if (od) msg += '\n※ 綁在那幾列上的 ' + od + ' 張訂單會自動改綁到留下來的那一列。';
    }
    msg += '\n\n這張單的總金額會一併重算，動作會記進報價單的變更紀錄。';
    if (!confirm(msg)) return;

    const $btn = $(this).prop('disabled', true);
    $.post(API_URL, {
        action: 'qsedit_set_tiers',
        item_ids: JSON.stringify(items.map(function(x){ return Number(x.item_id); })),
        keep_item_id: qsTierKeep,
        specification: String($('#qsTierSpec').val() || '').trim(),
        unit: String($('#qsTierUnit').val() || ''),
        tiers: JSON.stringify(qsTierRows.map(function(r){
            return { qty_min: r.qty_min, qty_max: r.qty_max, unit_price: r.unit_price,
                     tolerance_value: r.tolerance_value || '', tolerance_unit: r.tolerance_unit || '',
                     tolerance_note: r.tolerance_note || '' };
        }))
    }, function(res) {
        $btn.prop('disabled', false);
        if (!res.success) { $('#qsTierErr').text(res.message || '套用失敗'); return; }
        closeMask('qsTierMask');
        // 項目結構變了（列會變少），一律跟後端重抓一次，不要自己在前端拼湊
        qsBatchSel = {}; qsLastChkIdx = null;
        qsBatchMsgHtml = '<span class="qs-batch-res">已改成階梯數量計價：<b>' + res.tiers + '</b> 段階距' +
            (res.dropped ? ('、收掉 ' + res.dropped + ' 列') : '') +
            '，項目金額 ' + qtFmtMoney(res.amount) +
            (res.total_changed ? ('，總金額重算為 ' + qtFmtMoney(res.total_amount)) : '') +
            ((res.orders_repointed || []).length ? ('，' + res.orders_repointed.length + ' 張訂單已改綁') : '') +
            '</span>';
        const qid = qsQuoteId;
        // 尚待確認的單要連外面的清單一起重抓（項目數與缺漏徽章都變了）；
        // loadPendingList() 會同步把 qtItemsCache 清空，所以一定要在 qsOpenQuote 之前呼叫，
        // 否則剛抓回來的明細會被它清掉、跳窗變成空白
        if (qid && !qsFormalQuotes[qid]) loadPendingList();
        if (qid) { delete qtItemsCache[qid]; qsOpenQuote(qid); }
        showQtToast('已改成階梯數量計價：' + res.tiers + ' 段階距' +
                    (res.dropped ? ('、收掉 ' + res.dropped + ' 列') : ''));
    });
});

function qtFmtMoney(n) {
    const v = parseFloat(n);
    if (isNaN(v)) return '0';
    return v.toLocaleString('en-US', { minimumFractionDigits: 0, maximumFractionDigits: 2 });
}

function qsBindCell(it) {
    let html = it.d_setting_d_id
        ? '<span class="qt-badge ok">已綁定 #' + it.d_setting_d_id + '</span>'
        : '<span class="qt-badge warn">未綁定</span>';
    if (!CAN_EDIT) return html;
    const cid = qsQuoteRow ? (qsQuoteRow.client_id || '') : '';
    const cname = qsQuoteRow ? (qsQuoteRow.client_name || '') : '';
    html += '<div style="margin-top:3px;">' +
        '<button type="button" class="btn btn-default btn-xs" ' +
            'onclick="openQuickBindPart(' + it.item_id + ',\'' + String(it.product_id).replace(/'/g, '') + '\',\'' + String(cid).replace(/'/g, '') + '\',\'' + String(cname).replace(/'/g, '') + '\')">' +
            '<i class="fa fa-link"></i> ' + (it.d_setting_d_id ? '重新綁定' : '綁定') + '</button>';
    if (it.d_setting_d_id) {
        html += ' <button type="button" class="btn btn-default btn-xs qs-unbind" data-item="' + it.item_id + '" ' +
                'style="border-color:#DD5138;color:#DD5138;"><i class="fa fa-chain-broken"></i> 解除</button>';
    }
    html += '</div>';
    return html;
}

// 沒有編輯權限時的製程顯示（純文字，不給選擇器）
function qsProcReadOnly(it) {
    const st = qtProcState[it.item_id];
    if (!st || !st.selected.length) return '<span style="color:#999;">（未設定）</span>';
    return st.selected.map(function(sid) {
        let nm = String(sid);
        processTagTree.forEach(function(g){ (g.sub_tags || []).forEach(function(s){ if (s.sub_tag_id === sid) nm = s.sub_tag_name; }); });
        return '<span class="qt-proc-chip done">' + escapeQt(nm) + '</span>';
    }).join('');
}

// 即時驗證：空白／超過 30 字（欄位是 varchar(30)，超過會被 MySQL 靜默截斷）當場說明原因，
// 後端 qsedit_set_partno 以同一規則再擋一次（鐵律8）
function qsValidatePartNo(itemId) {
    const $in = $('.qs-partno-in[data-item="' + itemId + '"]');
    const val = $in.val().trim(), orig = String($in.attr('data-orig'));
    const $err = $('.qs-err[data-err="' + itemId + '"]');
    const $btn = $('.qs-partno-save[data-item="' + itemId + '"]');
    let msg = '';
    if (val === '') msg = '料號不可為空白';
    else if (val.length > 30) msg = '料號最多 30 個字（目前 ' + val.length + ' 個字）';
    $err.text(msg);
    $in.toggleClass('dirty', val !== orig).css('border-color', msg ? '#DD5138' : '');
    $btn.prop('disabled', !!msg || val === orig);
    return !msg;
}
$(document).on('input', '.qs-partno-in', function() { qsValidatePartNo($(this).data('item')); });
$(document).on('keydown', '.qs-partno-in', function(e) {
    if (e.key === 'Enter') { e.preventDefault(); e.stopPropagation(); qsSavePartNo($(this).data('item')); }
});
$(document).on('click', '.qs-partno-save', function() { qsSavePartNo($(this).data('item')); });

function qsSavePartNo(itemId) {
    if (!qsValidatePartNo(itemId)) return;
    const $in = $('.qs-partno-in[data-item="' + itemId + '"]');
    const val = $in.val().trim(), orig = String($in.attr('data-orig'));
    if (val === orig) return;
    const it = findItemById(itemId);
    // 已綁定的列改文字＝這一列指到的東西變了，後端會自動解除綁定；先講清楚再做，不要事後才發現綁定不見了
    if (it && it.d_setting_d_id &&
        !confirm('料號要由「' + orig + '」改成「' + val + '」。\n\n' +
                 '這一列目前綁定料號ID #' + it.d_setting_d_id + '，改了之後綁定會自動解除，需要重新綁定。\n\n確定要修改嗎？')) return;
    const $btn = $('.qs-partno-save[data-item="' + itemId + '"]').prop('disabled', true);
    $.post(API_URL, { action: 'qsedit_set_partno', item_id: itemId, part_no: val }, function(res) {
        $btn.prop('disabled', false);
        if (!res.success) { $('.qs-err[data-err="' + itemId + '"]').text(res.message || '儲存失敗'); return; }
        Object.keys(qtItemsCache).forEach(function(qid) {
            (qtItemsCache[qid] || []).forEach(function(x) {
                if (String(x.item_id) === String(itemId)) { x.product_id = val; if (res.unbound) x.d_setting_d_id = null; }
            });
        });
        const qid = findQuoteIdByItemId(itemId);
        if (qid) drawItems(qid, qtItemsCache[qid]);   // 主清單也開著同一張單時一起更新
        qsDrawItems();
        refreshStatsOnly(itemId);
        showQtToast(res.unbound ? '料號已修改，原料號ID綁定已解除，請重新綁定' : '料號已修改');
    });
}

// 數量／單位即時驗證：整數、不可為負、不可超過欄位上限，金額（數量×單價）也不可超過 decimal(12,2)；
// 後端 qsedit_set_qty 以同一組規則再擋一次（鐵律8）
function qsValidateQty(itemId) {
    const $q = $('.qs-qty-in[data-item="' + itemId + '"]');
    const $u = $('.qs-unit-in[data-item="' + itemId + '"]');
    const $err = $('.qs-err[data-qerr="' + itemId + '"]');
    const $btn = $('.qs-qty-save[data-item="' + itemId + '"]');
    if (!$q.length || !$u.length) return false;
    const qty = String($q.val()).trim(), unit = String($u.val() || '');
    const origQty = String($q.attr('data-orig')), origUnit = String($u.attr('data-orig'));
    const it = findItemById(itemId);
    let msg = '';
    if (qty === '') msg = '數量不可為空白';
    else if (!/^\d+$/.test(qty)) msg = '數量請填 0 以上的整數';
    else if (Number(qty) > 999999999) msg = '數量超過上限（999,999,999）';
    else if (unit === '') msg = '請選擇數量單位';
    else if (it && Number(it.is_tiered) !== 1 &&
             Number(qty) * (parseFloat(it.unit_price) || 0) > 9999999999.99) msg = '數量 × 單價 超過金額欄位上限，請確認數量';
    const dirty = (qty !== origQty) || (unit !== origUnit);
    $err.text(msg);
    $q.toggleClass('dirty', qty !== origQty).css('border-color', msg ? '#DD5138' : '');
    $u.toggleClass('dirty', unit !== origUnit);
    $btn.prop('disabled', !!msg || !dirty);
    return !msg && dirty;
}
$(document).on('input', '.qs-qty-in', function() { qsValidateQty($(this).data('item')); });
$(document).on('change', '.qs-unit-in', function() { qsValidateQty($(this).data('item')); });
$(document).on('keydown', '.qs-qty-in', function(e) {
    if (e.key === 'Enter') { e.preventDefault(); e.stopPropagation(); qsSaveQty($(this).data('item')); }
});
$(document).on('click', '.qs-qty-save', function() { qsSaveQty($(this).data('item')); });

function qsSaveQty(itemId) {
    if (!qsValidateQty(itemId)) return;
    const $q = $('.qs-qty-in[data-item="' + itemId + '"]');
    const $u = $('.qs-unit-in[data-item="' + itemId + '"]');
    const qty = String($q.val()).trim(), unit = String($u.val() || '');
    const $btn = $('.qs-qty-save[data-item="' + itemId + '"]').prop('disabled', true);
    $.post(API_URL, { action: 'qsedit_set_qty', item_id: itemId, quantity: qty, unit: unit }, function(res) {
        $btn.prop('disabled', false);
        if (!res.success) { $('.qs-err[data-qerr="' + itemId + '"]').text(res.message || '儲存失敗'); return; }
        Object.keys(qtItemsCache).forEach(function(qid) {
            (qtItemsCache[qid] || []).forEach(function(x) {
                if (String(x.item_id) === String(itemId)) { x.quantity = res.quantity; x.unit = res.unit; x.amount = res.amount; }
            });
        });
        const qid = findQuoteIdByItemId(itemId);
        // 總金額由後端重算後回傳，畫面直接換上（自己在前端再算一次＝兩邊規則會走鐘）
        if (qsQuoteRow && qid && String(qsQuoteRow.quote_id) === String(qid)) qsQuoteRow.total_amount = res.total_amount;
        if (qid) drawItems(qid, qtItemsCache[qid]);   // 主清單也開著同一張單時一起更新
        qsDrawItems();
        showQtToast('數量已修改為 ' + res.quantity + ' ' + res.unit +
                    (res.total_changed ? '，整張單的總金額重算為 ' + qtFmtMoney(res.total_amount) : ''));
    });
}

$(document).on('click', '.qs-unbind', function() {
    const itemId = $(this).data('item');
    const it = findItemById(itemId);
    if (!it || !it.d_setting_d_id) return;
    if (!confirm('要解除「' + it.product_id + '」目前綁定的料號ID #' + it.d_setting_d_id + ' 嗎？\n\n解除後這一筆就查不到對應的料號主檔（圖面、檢驗標準）。')) return;
    $.post(API_URL, { action: 'qsedit_bind', item_id: itemId, d_id: 0 }, function(res) {
        if (!res.success) { qtNotify('解除綁定失敗：' + res.message, 'err'); return; }
        Object.keys(qtItemsCache).forEach(function(qid) {
            (qtItemsCache[qid] || []).forEach(function(x) { if (String(x.item_id) === String(itemId)) x.d_setting_d_id = null; });
        });
        const qid = findQuoteIdByItemId(itemId);
        if (qid) drawItems(qid, qtItemsCache[qid]);
        qsDrawItems();
        refreshStatsOnly(itemId);
        showQtToast('已解除料號ID綁定');
    });
});

$('#qsSearchBtn').on('click', qsDoSearch);
$('#qsTerm').on('keydown', function(e) { if (e.key === 'Enter') { e.preventDefault(); qsDoSearch(); } });
$('#btnQnoSearch').on('click', function() { openQsEdit($('#qtQnoSearch').val()); });
$('#qtQnoSearch').on('keydown', function(e) { if (e.key === 'Enter') { e.preventDefault(); openQsEdit($(this).val()); } });

loadProcessTagTree(function() { loadPendingList(); });
</script>
</body>
</html>
