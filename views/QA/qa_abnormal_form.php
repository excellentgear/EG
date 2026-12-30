<?php
/**
 * qa_abnormal_form.php — 品質異常處理單 單張處理頁（2-QA-01-01）
 * 建立：2026-09-18
 *
 * 一張單從頭到尾都在這一頁完成，版面分區與紙本一致，各段由有權限的人接力填：
 *   ① 填寫區（表頭、責任單位、量測值、異常現象）  ② 異常原因分類（三層，結案前可改）
 *   ③ 相關單位意見（一次送一個單位，收到回覆再決定下一個或進決策）
 *   ④ 決策（業務／品管主管）  ⑤ 總經理裁示（含「是否扣款」）
 *   ⑥ 扣款確認（製程金額自動帶入＋加成、其他列、合計、三格簽章、核准）  ⑦ 結案（配發報廢單號）
 *
 * 資料一律走 src/store/QaAbnormal_API.php；共用規則在 src/common/qa_abnormal_lib.php。
 */
session_start();
if (!isset($_SESSION['id'])) {
    $_SESSION['lastpage'] = '/EGsystem/views/QA/qa_abnormal_form.php?id=' . (int)($_GET['id'] ?? 0);
    header('Location: /EGsystem/index.php');
    exit;
}
include_once '../../src/common/_config.php';
include_once '../../src/common/DBConnection.php';
include_once '../../src/common/qa_abnormal_lib.php';

$db = (new DBConnection())->getPDO();
qab_ensure_schema($db);
$uid   = (int)$_SESSION['id'];
$perms = qab_perms($db, $uid);
/* 最終裁示者的稱呼（管理員可在「設定 → 其他設定」指定部門，未指定時是「總經理」）——
   畫面上凡是提到裁示者的字一律用這個變數，不要再寫死「總經理」（2026-09-29 使用者交辦）。 */
$gmLabel = qab_gm_label($db);
if (empty($_SESSION['qab_csrf'])) $_SESSION['qab_csrf'] = bin2hex(random_bytes(16));
$CSRF = $_SESSION['qab_csrf'];
$oid  = (int)($_GET['id'] ?? 0);
// 沒有模組檢視權時，只要「跟這張單有關」（被徵詢的人、開單人、共編、追蹤人）就看得到
if (!$perms['canView'] && !qab_can_view_order($db, $perms, $oid)) {
    http_response_code(403);
    exit('沒有這張品質異常單的檢視權限');
}
$roleLabel = $perms['isAdmin'] ? '系統管理者' : ($perms['canAdmin'] ? '異常單管理員'
            : ($perms['canGm'] ? '最終決策者' : ($perms['canDecide'] ? '決策主管'
            : ($perms['canCreate'] ? '開單／填寫' : ($perms['canView'] ? '檢閱' : '無權限')))));
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>品質異常處理單</title>
    <link href="../../resource/css/bootstrap.css" rel="stylesheet">
    <link href="../../resource/css/font-awesome.css" rel="stylesheet">
    <link href="../../resource/css/nprogress.css" rel="stylesheet">
    <link href="../../resource/css/custom.css" rel="stylesheet">
    <style>
        /* 側欄：CSS 藏起來、ready 時再顯示（鐵律6，CSS 與 JS 必須成對） */
        #sidebar-menu { visibility: hidden; }
        :root{ --ink:#4A3524; --ink2:#6B4423; --cream:#FCF7F0; --sand:#F7E0BD; --amber:#F0A24B;
               --amber-d:#C77C1A; --coral:#DD5138; --line:#E4D3BC; }
        body { background:#F6F1EA; }
        .right_col .page-title { margin:8px 0 6px; overflow:hidden; clear:both; }
        .page-title h3 { color:var(--ink); margin:0; display:flex; align-items:center; gap:10px; flex-wrap:wrap; font-size:20px; }
        .page-help-btn { height:30px; font-size:13px; padding:0 12px; border:1px solid var(--amber-d);
                         border-radius:15px; background:#fff; color:var(--amber-d); }
        .page-help-btn:hover { background:var(--amber-d); color:#fff; }
        @media print { .page-help-btn { display:none !important; } }
        .as-tag,.role-tag { font-size:12px; background:var(--sand); color:var(--ink2); border-radius:10px; padding:2px 10px; font-weight:normal; }
        .role-tag { background:#EFE3CF; }
        .btn-warm { background:var(--amber); border:1px solid var(--amber-d); color:var(--ink); font-weight:bold; }
        .btn-warm:hover,.btn-warm:focus { background:var(--amber-d); color:#fff; }
        .btn-warm-o { background:#fff; border:1px solid var(--amber-d); color:var(--amber-d); }
        .btn-warm-o:hover { background:var(--sand); color:var(--ink); }
        .sec { background:#fff; border:1px solid var(--line); border-radius:8px; margin-bottom:12px; }
        .sec > h4 { margin:0; padding:8px 12px; background:var(--sand); color:var(--ink2); font-size:14px;
                    font-weight:bold; border-radius:7px 7px 0 0; display:flex; align-items:center; gap:10px; flex-wrap:wrap; }
        .sec > h4 .sub { font-size:12px; font-weight:normal; color:#8a7560; }
        .sec > h4 .spacer { margin-left:auto; }
        .sec-body { padding:10px 12px; }
        .fgrid { display:grid; grid-template-columns:repeat(auto-fill,minmax(230px,1fr)); gap:8px 14px; }
        .fld label { display:block; font-size:12px; color:#8a7560; margin:0 0 2px; font-weight:normal; }
        .fld input[type=text], .fld input[type=number], .fld input[type=date], .fld select, .fld textarea {
            width:100%; border:1px solid var(--line); border-radius:4px; padding:3px 6px; font-size:13px; background:#fff; }
        .fld textarea { resize:vertical; }
        #secHead > .hl-hide { display:none !important; }
        #viewPanel .vw-sec { margin-bottom:10px; }
        #viewPanel .vw-body { padding:10px 18px 14px; color:#3b2a18; }
        #viewPanel .hl-grid, #headLockedBox .hl-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(240px,1fr)); gap:6px 24px; }
        #viewPanel .hl-kv { font-size:14px; line-height:1.7; color:#3b2a18; }
        #viewPanel .hl-kv b { color:#7a6650; font-weight:600; margin-right:8px; white-space:nowrap; }
        #viewPanel .hl-lbl { font-size:12.5px; color:#7a6650; font-weight:600; margin:10px 0 3px; }
        #viewPanel .hl-text { background:#fff; border:1px solid #E3D3B8; border-radius:6px; padding:8px 12px; white-space:pre-line; word-break:break-word; font-size:14px; color:#3b2a18; }
        #headLockedBox { padding:10px 18px 14px; color:#3b2a18; opacity:1; }
        #headLockedBox .hl-note { font-size:12px; color:#8a5a2b; background:#FFF3E3; border-radius:6px; padding:4px 10px; margin-bottom:10px; }
        #headLockedBox .hl-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(240px,1fr)); gap:6px 24px; }
        #headLockedBox .hl-kv { font-size:14px; line-height:1.7; color:#3b2a18; }
        #headLockedBox .hl-kv b { color:#7a6650; font-weight:600; margin-right:8px; white-space:nowrap; }
        #headLockedBox .hl-lbl { font-size:12.5px; color:#7a6650; font-weight:600; margin:10px 0 3px; }
        #headLockedBox .hl-text { background:#fff; border:1px solid #E3D3B8; border-radius:6px; padding:8px 12px; white-space:pre-line; word-break:break-word; font-size:14px; color:#3b2a18; }
        .fld input[readonly], .fld textarea[readonly] { background:#F5F0E8; color:#5b4a36; }
        /* 鎖定欄位一律靠這條規則變灰，不要靠整區 opacity——那樣連「這個人這格其實能填」的欄位也會一起變淡看不出來 */
        .fld input:disabled, .fld select:disabled, .fld textarea:disabled { background:#EFE9DC; color:#a89a86; cursor:not-allowed; }
        .fld textarea.qc-editable:not(:disabled) { border-color:var(--amber-d); background:#FFFDF5; box-shadow:0 0 0 1px var(--amber-d) inset; }
        .ro-note { font-size:12px; color:#8a7560; }
        .qk-ro { padding:3px 0; min-height:20px; color:var(--ink); font-size:13px; white-space:pre-wrap; word-break:break-all; }
        .qk-hide { display:none !important; }
        body.qk-concise #secHead .muted-help, body.qk-concise #secHead .ro-note, body.qk-concise #secHead h4 .sub,
        body.qk-concise #secCause .muted-help, body.qk-concise #secCause h4 .sub, body.qk-concise #secDisp h4 .sub,
        body.qk-concise #secDisp .muted-help:not(#quickWhy), body.qk-concise #secDisp .ro-note,
        body.qk-concise #secGm .muted-help, body.qk-concise #secGm h4 .sub { display:none !important; }
        .muted-help { font-size:12px; color:#8a7560; }
        .note-box { font-size:12px; color:var(--ink2); background:var(--cream); border:1px solid var(--line);
                    border-radius:6px; padding:7px 10px; margin-bottom:8px; line-height:1.7; }
        .stat-bar { display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-bottom:10px; }
        .st { border-radius:12px; padding:2px 12px; font-size:12.5px; border:1px solid var(--line); background:#fff; }
        .st-closed { background:#EFE3CF; color:var(--ink2); }
        .st-reply  { background:var(--sand); color:var(--ink2); }
        .st-decide { background:var(--amber); color:#3b2a18; }
        .st-gm     { background:var(--coral); color:#fff; }
        .st-deduct { background:#F0A24B; color:#3b2a18; }
        .st-ready  { background:#DDEBD6; color:#2c5c2c; }
        /* 量測表 */
        table.mtb { width:100%; border-collapse:collapse; font-size:12px; table-layout:fixed; }
        table.mtb th, table.mtb td { border:1px solid var(--line); padding:1px 2px; text-align:center; }
        table.mtb th { background:var(--cream); color:var(--ink2); font-weight:normal; }
        table.mtb input { width:100%; border:0; text-align:center; font-size:12px; padding:2px 1px; background:transparent; }
        table.mtb input.m-ng { background:#FBD9D2; color:#8F3016; font-weight:bold; border-radius:3px; }
        table.mtb input.m-dim { text-align:left; font-size:12px; flex:1; min-width:0; }
        table.mtb td.m-dimtd { text-align:left; padding:2px 3px; }
        table.mtb .m-l1, table.mtb .m-l2 { display:flex; align-items:center; gap:3px; flex-wrap:wrap; margin-bottom:2px; }
        table.mtb .m-l1 input, table.mtb .m-l2 input { border:1px solid var(--line); background:#fff; }
        table.mtb .m-l2 input { width:54px; padding:1px 2px; }
        table.mtb .m-l2 select { font-size:11px; padding:0 1px; height:22px; }
        table.mtb .m-tol, table.mtb .m-rng { display:inline-flex; gap:2px; align-items:center; }
        table.mtb button.m-sym, table.mtb button.m-mode, table.mtb button.m-type { font-size:11px; padding:1px 6px; border:1px solid var(--amber); background:#FFF6E8; color:#7A4A12; border-radius:4px; cursor:pointer; }
        table.mtb .m-rangetxt { font-size:11px; color:#7A5A35; }
        table.mtb input:focus { background:#FFF8EC; outline:1px solid var(--amber); }
        /* 原因分類樹 */
        .chips { display:flex; flex-wrap:wrap; gap:6px; margin-top:6px; }
        .chip { display:inline-flex; align-items:center; gap:6px; background:var(--cream); border:1px solid var(--line);
                border-radius:12px; padding:2px 10px; font-size:12.5px; color:var(--ink2); line-height:18px; }
        .chip .x { color:var(--coral); cursor:pointer; font-weight:bold; }
        /* 勾選選項 */
        .opts { display:flex; flex-wrap:wrap; gap:8px; }
        .opts label { font-weight:normal; margin:0; padding:4px 12px; border:1px solid var(--line); border-radius:15px;
                      background:#fff; cursor:pointer; font-size:13px; display:inline-flex; align-items:center; gap:6px; }
        .opts label.on { background:var(--sand); border-color:var(--amber-d); color:var(--ink2); font-weight:bold; }
        /* 意見輪次 */
        .rnd { border:1px solid var(--line); border-radius:6px; margin-bottom:8px; }
        .rnd .hd { background:var(--cream); padding:5px 10px; font-size:13px; color:var(--ink2);
                   display:flex; gap:10px; align-items:center; flex-wrap:wrap; }
        .rnd .bd { padding:8px 10px; font-size:13px; white-space:pre-wrap; }
        .rnd .hd .spacer { margin-left:auto; }
        /* 類別名稱刻意不叫 .tag：Gentelella 的 custom.css 有一個全域 .tag 元件，
           它的 .tag:after 會在右側畫一個 11px 的三角形（left:100% 絕對定位），
           實測讓整頁多出 11px 橫向捲動，而且 color:#fff !important 會蓋掉暖色系配色。 */
        .saved{font-size:11px;color:#7a8f5a;font-weight:normal;margin-right:8px;}
.ask-pos{display:flex;flex-wrap:wrap;gap:2px 8px;}
.ask-pos label{font-weight:normal;margin:0;font-size:11.5px;}
.sg-res label{font-weight:normal;margin:0 8px 0 0;font-size:12px;white-space:nowrap;}
#signTb textarea{width:100%;min-height:62px;resize:vertical;}
#signTb td{vertical-align:top;}
#signTb tr.sg-ask td{background:#FFFDF8;}
.sg-res{display:flex;flex-wrap:wrap;align-items:center;gap:2px;}
.bom-chip{display:inline-flex;align-items:center;gap:4px;background:var(--cream);border:1px solid var(--line);
    border-radius:10px;padding:1px 8px;font-size:12px;margin:2px 4px 2px 0;}
.bom-chip .x{cursor:pointer;color:var(--coral);}
.rtg { font-size:11px; border-radius:9px; padding:1px 8px; line-height:17px; display:inline-block; }
        .rtg-wait { background:var(--amber); color:#3b2a18; }
        .rtg-done { background:#DDEBD6; color:#2c5c2c; }
        /* 扣款表 */
        table.dtb { width:100%; border-collapse:collapse; font-size:12.5px; }
        table.dtb th, table.dtb td { border:1px solid var(--line); padding:3px 6px; }
        table.dtb th { background:var(--cream); color:var(--ink2); font-weight:normal; text-align:center; }
        table.dtb td.c { text-align:center; }
        table.dtb td.r { text-align:right; }
        table.dtb input[type=text], table.dtb input[type=number] { width:100%; border:1px solid var(--line);
                      border-radius:3px; padding:1px 4px; font-size:12.5px; }
        table.dtb tr.off { background:#F7F3EC; color:#9b8a75; }
        table.dtb td.chg { background:#FFE3A8 !important; }
        .tp-diff { background:#DD5138; color:#fff !important; padding:0 6px; border-radius:3px; }
        .sel-wrap { margin-top:10px; border:1px solid var(--line); border-radius:4px; background:#fffaf1; padding:8px 10px; }
        .sel-wrap .sel-ttl { font-weight:bold; margin-bottom:5px; color:var(--ink); }
        .sel-grid { display:grid; grid-template-columns:repeat(3, minmax(0,1fr)); gap:3px 16px; font-size:12.5px; }
        .sel-grid .it { border-bottom:1px dotted #e4d3bc; padding:2px 0; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .sel-grid .it .sn { display:inline-block; min-width:30px; font-weight:bold; color:#8a5a2b; }
        .sel-grid .it b { float:right; margin-left:8px; }
        .fakein { border:1px solid var(--line); border-radius:3px; padding:6px 8px; min-height:32px; background:#faf7f1; font-weight:bold; font-size:13px; }
        input.chg-in, .fakein.chg-in { background:#FFE3A8 !important; border:2px solid #F0A24B !important; font-weight:bold; }
        .chgv { background:#FFE3A8; border-radius:3px; padding:0 4px; }
        table.dtb input.neg, input.neg { background:#F8B4A8 !important; border:2px solid #DD5138 !important; color:#7a1d0e !important; font-weight:bold; }
        .sumline { display:flex; gap:16px; flex-wrap:wrap; align-items:center; justify-content:flex-end;
                   font-size:13px; margin-top:6px; color:var(--ink2); }
        .sumline b { font-size:16px; color:var(--ink); }
        /* 自動完成 */
        .ac-wrap { position:relative; }
        .ac-list { position:fixed; z-index:10400; background:#fff; border:1px solid var(--line); border-radius:4px;
                   box-shadow:0 4px 14px rgba(120,90,50,.22); max-height:240px; overflow:auto; display:none; min-width:240px; }
        .ac-list div { padding:5px 10px; font-size:13px; cursor:pointer; border-bottom:1px solid #F3EADC; }
        .ac-list div:hover { background:var(--cream); }
        .ac-list .hit { color:var(--amber-d); font-weight:bold; }
        /* 跳窗 */
        .m-mask { position:fixed; inset:0; background:rgba(74,53,36,.45); z-index:10300; display:none; }
        .m-box { position:absolute; left:50%; top:6vh; transform:translateX(-50%); background:#fff; border-radius:8px;
                 box-shadow:0 10px 30px rgba(0,0,0,.3); display:flex; flex-direction:column; max-height:88vh; }
        .m-hd { padding:10px 14px; border-bottom:1px solid var(--line); font-weight:bold; color:var(--ink2);
                display:flex; align-items:center; gap:10px; }
        .m-hd .x { margin-left:auto; cursor:pointer; color:#8a7560; }
        .m-bd { padding:12px 14px; overflow:auto; }
        .m-ft { padding:9px 14px; border-top:1px solid var(--line); text-align:right; }
        .help-doc { font-size:13px; color:#5b3a1e; line-height:1.75; }
        .help-doc h4 { color:#8A5A2B; border-bottom:2px solid #F7E0BD; padding-bottom:3px; margin:14px 0 6px; font-size:15px; }
        .help-doc h4:first-child { margin-top:0; }
        .help-doc b { color:#8A5A2B; }
        .help-doc ul { margin:4px 0 8px; padding-left:20px; }
        .err { color:var(--coral); font-size:12px; margin-top:2px; }
        .locked { opacity:.72; }
    </style>
</head>
<body class="nav-sm">
<div class="container body"><div class="main_container">
    <?php include '../partPage/sideAndTopBarMenu.html'; ?>

    <div class="right_col" role="main">
        <div class="page-title">
            <h3><i class="fa fa-exclamation-triangle" style="color:var(--coral);"></i>
                品質異常處理單
                <span class="as-tag" id="asTag">2-QA-01-01</span>
                <span class="role-tag"><?= htmlspecialchars($roleLabel) ?></span>
                <span id="noTag" style="font-size:15px;color:var(--amber-d);"></span>
                <button class="page-help-btn" id="btnPageHelp" style="margin-left:auto;"><i class="fa fa-question-circle"></i> 使用說明</button>
            </h3>
        </div>

        <div class="stat-bar">
            <a href="qa_abnormal_list.php" class="btn btn-warm-o btn-sm"><i class="fa fa-list"></i> 回清單</a>
            <span id="stBox"></span>
            <span id="scrapBox"></span>
            <span style="margin-left:auto;"></span>
            <button class="btn btn-warm-o btn-sm" id="btnAttach"><i class="fa fa-paperclip"></i> 附件</button>
            <button class="btn btn-warm-o btn-sm" id="btnPrint"><i class="fa fa-print"></i> 列印</button>
            <button class="btn btn-warm btn-sm" id="btnClose2"><i class="fa fa-archive"></i> 結案</button>
            <button class="btn btn-warm-o btn-sm" id="btnReopen" style="display:none;"><i class="fa fa-undo"></i> 取消結案</button>
        </div>

        <div id="loadBox" class="note-box">載入中…</div>
        <div id="bfBox" class="note-box" style="display:none;border-color:var(--amber-d);background:#FFF6E8;"></div>
        <div id="formBox" style="display:none;">
            <!-- 附件區（2026-10-29）：選檔、拖曳到這一頁、或在任何輸入框按 Ctrl+V 貼圖都會直接上傳到這張單 -->
            <div id="attPanel" style="margin-bottom:10px;padding:8px 12px;border:1px solid var(--line);border-radius:6px;background:#fff;">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                    <b><i class="fa fa-paperclip"></i> 附件</b><span id="attCount" class="muted-help"></span>
                    <button type="button" class="btn btn-warm-o btn-xs" id="btnAttPick"><i class="fa fa-upload"></i> 上傳檔案</button>
                    <input type="file" id="attFiles2" multiple style="display:none;" accept="image/*,.pdf,.xls,.xlsx,.doc,.docx">
                    <span class="muted-help" id="attHint">在任何輸入框按 Ctrl+V 可直接貼上圖片，也可以把檔案拖進這一頁（圖片／PDF／Excel／Word，單檔 20MB 內）</span>
                </div>
                <div id="attThumbs" style="display:flex;flex-wrap:wrap;gap:8px;margin-top:6px;"></div>
            </div>

            <!-- 補登簽章（只有補資料的單、且只有異常單管理員看得到） -->
            <div class="sec" id="secSign" style="display:none;">
                <h4><i class="fa fa-pencil-square-o"></i> 補登簽章
                    <span class="sub">補舊資料時指定「當時是誰簽的、蓋的是哪一天」，結果與內容也在這裡補</span>
                    <span class="spacer"></span><span class="saved" id="savedSign"></span>
                </h4>
                <div class="sec-body">
                    <div class="note-box">補舊資料時，<b>結果與簽章都在這一張表填完</b>（不必再到下面的決策區）。
                        人員清單依你填的<b>印章日期</b>只列<b>該格該簽的部門、當天在職、而且當天沒有請整天假或整天外出</b>的人；
                        找不到人時可以勾「顯示全部人員」放寬。印章日期不可以是未來；同一天有多格時系統會把時間依序錯開，
                        不會出現「核准早於承辦」這種順序。<b>改完就自動存檔，不必按存檔鈕。</b></div>
                    <div id="qabSignUnlockBox" style="display:none;padding:8px 10px;margin-bottom:8px;border:1px solid var(--coral);border-radius:6px;background:#FFF0EC;">
                        <b><i class="fa fa-lock"></i> 此單為自動開立（非傳統補資料）</b>，代填代簽前請先輸入操作確認密碼解鎖（解鎖後 30 分鐘內可連續代填多個項目）。
                        <button class="btn btn-warm btn-xs" id="btnQabSignUnlock" style="margin-left:6px;"><i class="fa fa-unlock"></i> 輸入密碼解鎖</button>
                    </div>
                    <div id="qabSignHint" class="muted-help" style="display:none;margin-bottom:6px;"></div>
                    <label style="font-weight:normal;font-size:12px;"><input type="checkbox" id="sgAll"> 顯示全部人員（不限該格的部門）</label>
                    <table class="dtb" id="signTb">
                        <thead><tr><th style="width:150px;">簽章格</th><th style="width:150px;">目前</th>
                            <th style="width:135px;">印章日期</th><th style="width:210px;">補章人員</th>
                            <th>結果與內容</th><th style="width:84px;">動作</th></tr></thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>

            <!-- ① 填寫區 -->
            <div class="sec" id="secHead">
                <h4><i class="fa fa-file-text-o"></i> 基本資料
                    <span class="sub">表頭與責任單位</span>
                    <span class="spacer"></span>
                    <span class="saved" id="savedHead"></span>
                    <button class="btn btn-warm-o btn-xs" id="btnSaveHead" title="欄位改完就會自動存，這顆只是要立刻存的時候用"><i class="fa fa-save"></i> 立即儲存</button>
                </h4>
                <div class="sec-body">
                    <div class="fgrid">
                        <div class="fld"><label>類別 <span style="color:var(--coral)">*</span>
                                <span class="muted-help" id="catHint"></span></label>
                            <select id="f_cat"><option value="">請選擇…</option></select>
                            <div class="muted-help" id="catBindHint"></div>
                            <div class="err" id="catErr" style="display:none;"></div></div>
                        <div class="fld"><label>填寫日期</label><input type="date" id="f_fill_date"></div>
                        <div class="fld"><label>異常發生日期</label><input type="date" id="f_occ_date"></div>
                        <div class="fld"><label>客戶 <span id="clientReq" style="color:var(--coral);display:none;">*</span>
                                <span class="muted-help" id="clientSrc"></span></label>
                            <div class="ac-wrap"><input type="text" id="f_client" autocomplete="off"></div>
                            <input type="hidden" id="f_client_id">
                            <div class="err" id="clientErr" style="display:none;"></div></div>
                        <div class="fld"><label>料號 <span class="muted-help" id="partSrc"></span></label><input type="text" id="f_part">
                            <a href="#" id="partLink" style="display:none;font-size:12px;"><i class="fa fa-picture-o"></i> 開啟圖面</a></div>
                        <div class="fld"><label>開單人員 <span class="muted-help" id="openerSrc"></span></label><div id="openerName" style="padding:5px 2px;font-weight:bold;"></div></div>
                        <div class="fld"><label>製令編號 <span id="bomReq" style="color:var(--coral);display:none;">*</span>
                                <span class="muted-help">（主製令；綁了才能自動帶客戶、料號與扣款金額）</span></label>
                            <div class="ac-wrap"><input type="text" id="f_bom" autocomplete="off" placeholder="輸入製令／料號／客戶後從清單選"></div>
                            <a href="#" id="bomLink" target="_blank" rel="noopener" style="display:none;font-size:12px;"><i class="fa fa-external-link"></i> 開啟 BOM 總覽（僅此製令）</a>
                            <div class="err" id="bomErr" style="display:none;"></div></div>
                        <div class="fld"><label>客退單號 (IR) <span id="irReq" style="color:var(--coral);display:none;">*</span></label>
                            <div class="ac-wrap"><input type="text" id="f_ir" autocomplete="off" placeholder="輸入單號／客戶／料號後從清單選"></div>
                            <input type="hidden" id="f_ir_id">
                            <div class="err" id="irErr" style="display:none;"></div></div>
                        <div class="fld"><label>批量</label><input type="number" id="f_batch"></div>
                        <div class="fld"><label>檢驗數 <span class="muted-help" id="sampleHint"></span></label><input type="number" id="f_insp"></div>
                        <div class="fld"><label>不良數</label><input type="number" id="f_ng"><div class="ro-note" id="ngRate"></div></div>
                    </div>

                    <div style="margin-top:10px;border-top:1px dashed var(--line);padding-top:8px;" id="bomMoreBox">
                        <div class="muted-help" style="margin-bottom:4px;"><b>相關製令</b>（選填）：
                            退貨的如果是<b>組合件</b>，底下會有好幾張製令，這裡可以一起綁起來——
                            扣款的製程金額會把這幾張<b>一起加總</b>，責任製程也可以從這幾張的製程裡挑。
                            清單依這張單的料號自動列出（含組合件的子件），也可以打字搜尋。</div>
                        <div class="chips" id="bomChips"></div>
                        <div style="display:flex;gap:6px;align-items:center;margin-top:4px;">
                            <input type="text" id="bomKw" placeholder="輸入製令／料號／客戶搜尋…" style="flex:1;max-width:320px;">
                            <button class="btn btn-warm-o btn-xs" id="btnBomPick"><i class="fa fa-list"></i> 列出可綁的製令</button>
                        </div>
                        <div id="bomCandBox" style="display:none;margin-top:6px;max-height:190px;overflow:auto;border:1px solid var(--line);padding:6px;border-radius:4px;"></div>
                    </div>

                    <div style="margin-top:10px;border-top:1px dashed var(--line);padding-top:8px;">
                        <div class="muted-help" style="margin-bottom:4px;"><b>責任單位</b>：先選製程，再選廠商；選到的廠商若是<b>廠內加工廠商</b>（主檔管理→廠商編輯的「廠內加工廠商」）才會出現部門與人員（可複選、非必填）。</div>
                        <div class="fgrid">
                            <div class="fld"><label>製程 <span class="muted-help" id="procSrc"></span></label>
                                <select id="f_proc_pick" data-eg-skip style="margin-bottom:4px;display:none;"></select>
                                <div class="ac-wrap"><input type="text" id="f_proc" placeholder="輸入製程編號或名稱" autocomplete="off"></div>
                                <input type="hidden" id="f_proc_no"></div>
                            <div class="fld"><label>廠商 <span class="muted-help" id="vendorSrc"></span></label>
                                <div class="ac-wrap"><input type="text" id="f_vendor" placeholder="輸入廠商編號或名稱" autocomplete="off"></div>
                                <input type="hidden" id="f_vendor_id"><div class="ro-note" id="vendorNote"></div></div>
                        </div>
                        <div id="respPeopleBox" style="display:none;margin-top:8px;">
                            <div class="fgrid">
                                <div class="fld"><label>部門</label><select id="f_resp_dept"><option value="">選擇部門…</option></select></div>
                                <div class="fld"><label>人員（選填）</label>
                                    <div style="display:flex;gap:6px;">
                                        <select id="f_resp_user" style="flex:1;"><option value="">整個部門</option></select>
                                        <button class="btn btn-warm-o btn-xs" id="btnAddResp" style="white-space:nowrap;"><i class="fa fa-plus"></i> 加入</button>
                                    </div></div>
                            </div>
                            <div class="chips" id="respChips"></div>
                        </div>
                    </div>

                    <div style="margin-top:10px;border-top:1px dashed var(--line);padding-top:8px;">
                        <div class="muted-help" style="margin-bottom:4px;"><b>決策者</b>：這張單要送給誰做處置判定（業務主管／品管主管）；可選的範圍由管理員在清單頁的「設定」維護。主管無法決定時，在決策區勾「轉<?= htmlspecialchars($gmLabel) ?>裁示」即送最終裁示者。</div>
                        <div class="fgrid">
                            <div class="fld"><label>決策者（部門／職稱）</label><select id="f_decider"><option value="">未指定</option></select></div>
                            <div class="fld"><label>指定人員（選填）</label><select id="f_decider_user"><option value="">該範圍任一人皆可</option></select></div>
                        </div>
                    </div>

                    <div style="margin-top:10px;">
                        <div class="muted-help" style="margin-bottom:3px;display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                            <span><b>量測尺寸與實測值</b>（比照紙本三列 × 12 值，沒有量測值就留空；最後一列按 ↓ 可再加一列、空白的最後一列按 ↑ 可移除）</span>
                            <button type="button" class="btn btn-warm-o btn-xs" id="btnQcMeasurePick" style="display:none;"><i class="fa fa-download"></i> 由檢驗紀錄帶入</button>
                        </div>
                        <table class="mtb" id="mtb">
                            <thead><tr><th style="width:5%" title="帶入時是檢驗表2.0上該尺寸的編號；人工新增的列會建議下一個沒用過的編號">編號</th><th style="width:36%">量測尺寸（檢驗項目／標準值／公差／型態）</th>
                                <?php for ($i = 1; $i <= 12; $i++) echo '<th>' . $i . '</th>'; ?></tr></thead>
                            <tbody data-eg-row-add="mtAddRow" data-eg-row-del="mtDelRow"></tbody>
                        </table>
                        <div id="markThumbs" style="display:none;margin-top:6px;">
                            <div class="muted-help" style="margin-bottom:3px;"><i class="fa fa-picture-o"></i> 圖面標註（品管在線上檢驗時標出的問題尺寸，點圖可放大、拖曳移動）</div>
                            <div id="markThumbList" style="display:flex;gap:8px;flex-wrap:wrap;"></div>
                        </div>
                    </div>

                    <div class="fgrid" style="margin-top:10px;grid-template-columns:1fr;">
                        <div class="fld"><label>異常現象</label><textarea id="f_phe" rows="3"></textarea>
                            <div id="qcBaseNote" class="muted-help" style="display:none;margin-top:2px;"></div>
                            <div id="qcReviewBox" style="display:none;margin-top:6px;padding:8px 10px;border:1px solid var(--amber-d);border-radius:6px;background:#FFF6E8;">
                                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                                    <b><i class="fa fa-flag-checkered"></i> 品管確認說明</b>
                                    <span id="qcReviewWho" class="muted-help"></span>
                                    <button class="btn btn-warm btn-xs" id="btnQcReviewDone"><i class="fa fa-check"></i> 確認完成，可送決策</button>
                                    <button class="btn btn-warm-o btn-xs" id="btnQcReviewClear" style="display:none;">清除確認</button>
                                </div>
                                <div class="muted-help" style="margin-top:4px;">品管部門通知名單成員在上方異常現象補充說明後按此確認；確認完成前這張單不能送出主管決策。</div>
                            </div>
                            <div class="ro-note" style="display:flex;align-items:center;gap:8px;margin-top:4px;">
                                <b>(業務/品管) 承辦 簽章</b>
                                <span id="ownerWho" class="muted-help">（未簽）</span>
                                <button class="btn btn-warm btn-xs" id="btnOwnerSign"><i class="fa fa-pencil"></i> 簽章</button>
                                <button class="btn btn-warm-o btn-xs" id="btnOwnerClear" style="display:none;">取消簽章</button>
                            </div>
                        </div>
                    </div>
                    <div class="fgrid" style="grid-template-columns:1fr 1fr;">
                        <div class="fld"><label>原因分析</label><textarea id="f_detail" rows="2"></textarea></div>
                        <div class="fld"><label>品管備註</label><textarea id="f_qaps" rows="2"></textarea></div>
                    </div>
                </div>
            </div>

            <!-- ② 異常原因分類 -->
            <div class="sec" id="secCause">
                <h4><i class="fa fa-sitemap"></i> 異常原因分類
                    <span class="sub">可複選、結案前都可以改（後面的異常分析與報告會用這一欄）</span>
                    <span class="spacer"></span>
                    <span class="saved" id="savedCause"></span>
                </h4>
                <div class="sec-body">
                    <div style="margin-bottom:6px;">
                        <button type="button" class="btn btn-default btn-sm" id="btnPickCause">
                            <i class="fa fa-sitemap"></i> 選擇分類</button>
                        <span class="muted-help" style="margin-left:6px;">先點第一層 → 第二層 → 第三層，逐層往下選；可以選好幾個</span>
                    </div>
                    <div class="chips" id="causeChips"></div>
                    <div class="fld" style="margin-top:8px;"><label>簡易說明 <span class="muted-help">（備註，選填；會印在紙本的「異常原因分類」欄底下）</span></label>
                        <textarea id="f_cause_note" rows="2" maxlength="255"></textarea>
                        <div class="muted-help" style="display:flex;gap:8px;">
                            <span>例：CNC 程式 G54 補正值輸入錯誤</span>
                            <span id="causeNoteCnt" style="margin-left:auto;"></span></div></div>
                </div>
            </div>

            <!-- ③ 相關單位意見（勾部門即可，一次可勾好幾個） -->
            <div class="sec" id="secRound">
                <h4><i class="fa fa-comments-o"></i> <span id="roundTitle">相關單位意見</span>
                    <span class="sub" id="roundSub">左側勾部門就會通知該部門的預設回覆職稱，多人只要一人回覆並簽章即可</span>
                    <span class="spacer"></span>
                    <span class="saved" id="savedRound"></span>
                    <button class="btn btn-warm btn-xs" id="btnAskSendAll"><i class="fa fa-paper-plane"></i> 送出勾選的徵詢</button>
                </h4>
                <div class="sec-body">
                    <div class="note-box" id="roundNote"></div>
                    <table class="dtb" id="askTb">
                        <thead><tr><th style="width:52px;">徵詢</th><th style="width:130px;">部門</th>
                            <th style="width:230px;">回覆職稱／指定人員</th><th style="width:96px;">狀態</th>
                            <th>回覆內容</th><th style="width:96px;">動作</th></tr></thead>
                        <tbody></tbody>
                    </table>
                    <div style="margin-top:6px;display:flex;gap:6px;align-items:center;">
                        <select id="askAddDept" data-eg-filter="輸入部門名稱篩選…" style="max-width:260px;"><option value="">加入其他部門…</option></select>
                        <span class="muted-help">沒有設定預設職稱的部門＝通知整個部門。</span>
                    </div>
                </div>
            </div>

            <!-- 已拆分／子單來源提示 -->
            <div class="sec" id="secSplitInfo" style="display:none;border-color:var(--amber-d);background:#FFF6E8;">
                <div class="sec-body" id="splitInfoBody"></div>
            </div>

            <!-- ④ 決策 -->
            <div class="sec" id="secDisp">
                <h4><i class="fa fa-gavel"></i> 異常處置方式
                    <span class="sub">(業務/品管) 主管決策</span>
                    <span class="spacer"></span>
                    <span class="saved" id="savedDisp"></span>
                </h4>
                <div class="sec-body">
                    <!-- 雙層快速決策（2026-10-29）：精簡成一行文字；第一層才有裁決按鈕，第二層用下方原本的決策選項 -->
                    <div id="quickBox" style="display:none;margin-bottom:8px;font-size:13px;color:var(--ink2);">
                        <div id="quickLine"></div>
                        <div id="quickAct" style="display:none;margin-top:6px;">
                            <textarea id="quickNote" rows="1" placeholder="裁決說明（選填）" style="width:100%;border:1px solid var(--line);border-radius:4px;padding:3px 6px;"></textarea>
                            <div id="quickBtns" style="display:flex;gap:6px;flex-wrap:wrap;margin-top:6px;"></div>
                        </div>
                        <label id="quickAsk" style="display:none;margin:6px 0 0;font-weight:normal;"><input type="checkbox" id="qkAskChk" style="width:auto;margin-right:4px;"> 送相關單位填寫意見<span class="muted-help"> （決策前、決策後都可以填，結案前要回完）</span></label>
                        <div id="quickCause" style="display:none;margin-top:4px;color:var(--coral);font-weight:bold;"><i class="fa fa-exclamation-circle"></i> 報工開立的單：請先在下方「異常原因分類」選擇分類（由決策者填寫），再做決策。</div>
                        <div class="muted-help" id="quickWhy" style="margin-top:4px;"></div>
                        <div id="quickQc" style="display:none;margin-top:4px;"><a id="quickQcLink" target="_blank" href="#"><i class="fa fa-external-link"></i> 查看相關檢驗紀錄</a></div>
                        <div id="qkNotice" style="display:none;margin-top:8px;padding:6px 8px;border:1px solid var(--line);border-radius:6px;background:#fff;">
                            <div style="font-weight:bold;margin-bottom:4px;">待裁決通知對象 <span class="muted-help" style="font-weight:normal;">（第一層或第二層任一人決策後即完成，其餘通知自動收回）</span></div>
                            <div id="qkNoticeList" style="display:flex;flex-wrap:wrap;gap:6px;"></div>
                            <div id="qkNoticeAct" style="display:none;margin-top:6px;gap:6px;align-items:center;flex-wrap:wrap;">
                                <select id="qkNoticeAdd" data-eg-filter="輸入姓名篩選…" style="min-width:200px;"></select>
                                <button type="button" class="btn btn-warm-o btn-sm" id="qkNoticeAddBtn">追加通知</button>
                                <button type="button" class="btn btn-warm-o btn-sm" id="qkNoticeRecallBtn">收回全部通知</button>
                            </div>
                        </div>
                    </div>
                    <div id="dispNoPerm" class="note-box" style="display:none;color:var(--coral);"></div>
                    <label style="font-weight:normal;display:flex;align-items:center;gap:6px;margin-bottom:8px;padding:6px 10px;border:1px solid var(--line);border-radius:6px;background:#fff;">
                        <input type="checkbox" id="f_escalate_gm">
                        <b>整批轉呈<?= htmlspecialchars($gmLabel) ?>裁示</b>
                        <span class="muted-help">主管無法決定時勾選——這批NG不由主管自行判定，直接由<?= htmlspecialchars($gmLabel) ?>決定怎麼處置（含要不要拆分）</span>
                    </label>
                    <div id="dispOptsWrap">
                        <div class="opts" id="dispOpts"></div>
                        <div id="dispQtyBox" style="display:none;margin-top:8px;padding:8px 10px;border:1px dashed var(--line);border-radius:6px;">
                            <div class="muted-help" style="margin-bottom:4px;">勾選超過一項時，這批NG會依數量拆成好幾張子單——請分別填入各項數量，加總要等於不良數。</div>
                            <div id="dispQtyRows"></div>
                            <div class="ro-note" id="dispQtySum"></div>
                            <button class="btn btn-warm btn-xs" id="btnDispSplitSave" style="margin-top:6px;" disabled><i class="fa fa-random"></i> 確認數量，依決策拆單</button>
                        </div>
                        <div class="fld" style="margin-top:8px;"><label>處置說明</label><textarea id="f_disp_note" rows="2"></textarea></div>
                    </div>
                    <div class="ro-note" id="dispWho"></div>
                    <div id="dispWithdrawBox" style="display:none;margin-top:8px;">
                        <button class="btn btn-warm-o btn-sm" id="btnDispWithdraw"><i class="fa fa-undo"></i> 撤回決策</button>
                        <span class="muted-help">決策做錯或情況改變時使用：單子回到「待決策」，還沒人處理的後續通知會自動收回；已經回覆的人會收到「退回重新決策」通知。</span>
                    </div>
                </div>
            </div>

            <!-- ⑤ 最終裁示（總經理／管理員指定的○○主管） -->
            <div class="sec" id="secGm">
                <h4><i class="fa fa-university"></i> <?= htmlspecialchars($gmLabel) ?>裁示
                    <span class="sub">有裁示時以裁示為最終決策</span>
                    <span class="spacer"></span>
                    <span class="saved" id="savedGm"></span>
                </h4>
                <div class="sec-body">
                    <div id="gmWho2" class="note-box"></div>
                    <div id="gmNoPerm" class="note-box" style="display:none;color:var(--coral);"></div>
                    <div class="opts" id="gmOpts"></div>
                    <div id="gmQtyBox" style="display:none;margin-top:8px;padding:8px 10px;border:1px dashed var(--line);border-radius:6px;">
                        <div class="muted-help" style="margin-bottom:4px;">勾選超過一項時，這批NG會依數量拆成好幾張子單——請分別填入各項數量，加總要等於不良數。</div>
                        <div id="gmQtyRows"></div>
                        <div class="ro-note" id="gmQtySum"></div>
                        <button class="btn btn-warm btn-xs" id="btnGmSplitSave" style="margin-top:6px;" disabled><i class="fa fa-random"></i> 確認數量，依裁示拆單</button>
                    </div>
                    <div class="fgrid" style="margin-top:8px;grid-template-columns:1fr 240px;">
                        <div class="fld"><label>裁示說明</label><textarea id="f_gm_note" rows="2"></textarea></div>
                        <div class="fld"><label>矯正單號</label><input type="text" id="f_capa"></div>
                    </div>
                    <div class="ro-note" id="gmWho"></div>
                </div>
            </div>

            <!-- 5.5 報廢後業務回填：補做／不補（2026-11-05；只有判定報廢的單才會出現） -->
            <div class="sec" id="secRemake" style="display:none;border-color:var(--coral);">
                <h4><i class="fa fa-repeat"></i> 報廢後補做／不補（業務回填）<span class="sub" id="rmSub"></span></h4>
                <div class="sec-body"><div id="rmBody"></div>
                    <div class="katt" data-kind="remake" style="margin-top:10px;border-top:1px dashed var(--line);padding-top:8px;"></div>
                </div>
            </div>

            <!-- ⑥ 扣款確認 -->
            <div class="sec" id="secDeduct">
                <h4><i class="fa fa-calculator"></i> 扣款確認
                    <span class="sub">判定報廢、或<?= htmlspecialchars($gmLabel) ?>裁示勾了「扣款」時才要填</span>
                    <span class="spacer"></span>
                    <button class="btn btn-warm-o btn-xs" id="btnAutoPreview"><i class="fa fa-search"></i> 看自動帶入哪些金額</button>
                    <button class="btn btn-warm-o btn-xs" id="btnAutoFill"><i class="fa fa-download"></i> 自動帶入製程金額</button>
                    <span class="saved" id="savedDeduct"></span>
                    <button class="btn btn-warm-o btn-xs" id="btnSaveDeduct" title="欄位改完約 1 秒會自動存，右下角會顯示存檔時間；這顆是要立刻存的時候用"><i class="fa fa-save"></i> 立即儲存</button>
                </h4>
                <div class="sec-body">
                    <div id="deductHint" class="note-box"></div>
                    <table class="dtb" id="dtb">
                        <thead><tr>
                            <th style="width:30px;">計入</th><th style="width:34px;">順序</th><th style="width:15%;">製程／名稱</th><th style="width:90px;">單價(未稅)</th><th>說明（單號／數量／金額／備註）</th>
                            <th style="width:30px;">計入</th><th style="width:34px;">順序</th><th style="width:15%;">製程／名稱</th><th style="width:90px;">單價(未稅)</th><th>說明（單號／數量／金額／備註）</th>
                        </tr></thead>
                        <tbody></tbody>
                    </table>
                    <div style="margin-top:6px;">
                        <button class="btn btn-warm-o btn-xs" id="btnAddOther"><i class="fa fa-plus"></i> 新增「其他」一列</button>
                        <span class="muted-help">　「其他」由生管或業務直接填金額與說明；製程列請用上方「自動帶入製程金額」。</span>
                    </div>
                    <div class="sel-wrap" id="dSelWrap" style="display:none;"><div class="sel-ttl" id="dSelTtl"></div><div class="sel-grid" id="dSelGrid"></div></div>
                    <div class="fgrid" style="margin-top:10px;">
                        <div class="fld"><label>加成（1.1＝總金額×110%）</label>
                            <div style="display:flex;gap:6px;"><input type="number" step="0.01" min="1" max="3" id="f_rate" style="flex:1;">
                                <button type="button" class="btn btn-warm-o btn-xs" id="btnRateDefault" title="把目前的加成倍數存成「預設值」，之後新開的單自動帶入（已存的單不變）">設為預設</button></div>
                            <div class="muted-help" id="rateHint"></div></div>
                        <div class="fld"><label>數量 (PCS)</label><input type="number" step="0.001" id="f_dqty"></div>
                        <div class="fld"><label>扣款單價 (元/PCS)</label><input type="number" step="0.01" id="f_dunit" autocomplete="off"><div id="f_dunit_view" class="fakein" style="display:none;"></div></div>
                        <div class="fld"><label>總扣款金額（單價×數量×加成）</label><div id="f_dtotal" class="fakein" title="扣款單價(元/PCS) × 數量(PCS) × 加成，自動計算"></div></div>
                        <div class="fld"><label>執行(生管簽章)</label><input type="text" id="f_dexec" readonly placeholder="填妥金額與通知扣款單號後自動簽章" title="生管填完金額與通知扣款單號後，系統自動簽章"></div>
                        <div class="fld" style="grid-column:1/-1;"><label>通知扣款（移轉單號，可加註備註）</label><div style="display:flex;gap:14px;align-items:flex-start;flex-wrap:wrap;"><div style="width:33%;min-width:260px;"><div style="display:flex;gap:6px;"><input type="text" id="f_dnotify" name="qab_transfer_ref" autocomplete="off" autocorrect="off" spellcheck="false" data-lpignore="true" data-1p-ignore="true" data-form-type="other" data-eg-hint="J-1151030044" style="flex:1;"><button type="button" class="btn btn-warm btn-sm" id="btnDnotifyConfirm" title="確認後自動簽章（生管）並通知核准人員">確認</button></div><div id="dnotifyErr" style="display:none;color:#DD5138;font-size:12px;margin-top:2px;"></div><div class="muted-help">格式：J-＋民國年3碼＋月日4碼＋流水3碼（例 J-1151030044），後面可空一格加註備註</div></div><div id="autoSignNote" class="muted-help" style="padding-top:6px;flex:1;min-width:240px;"><i class="fa fa-pencil"></i> 填妥正確格式的通知扣款單號，且已有<b>總扣款金額</b>（扣款單價、數量都有值）後，按「<b>確認</b>」→ <b>自動簽章（生管）</b>並<b>通知核准人員</b>（管理課 會計／主管）。</div></div><div class="katt" data-kind="deduct" style="margin-top:10px;border-top:1px dashed var(--line);padding-top:8px;"></div></div>
                    </div>
                    <div class="sumline" id="dSum"></div>
                    <div id="dCalcErr" style="color:#DD5138;font-size:12px;text-align:right;"></div>
                    <div style="color:#bbb;font-size:11px;text-align:right;">金額計算版本 2026-11-02 v6</div>
                    <div style="margin-top:10px;border-top:1px dashed var(--line);padding-top:8px;display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
                        <button class="btn btn-warm-o btn-xs" id="btnSignQc"><i class="fa fa-pencil"></i> (品管) 簽章</button>
                        <button class="btn btn-warm btn-xs" id="btnApprove"><i class="fa fa-check"></i> 核准扣款金額（管理課 會計／主管）</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php include '../partPage/footer.html'; ?>
</div></div>

<!-- 回覆 -->
<div class="m-mask" id="rplMask">
    <div class="m-box" style="width:560px;">
        <div class="m-hd"><i class="fa fa-reply"></i> 回覆相關單位意見<span class="x" data-close="rplMask">&times;</span></div>
        <div class="m-bd">
            <div class="fld"><label>回覆內容 <span style="color:var(--coral)">*</span></label><textarea id="r_content" rows="5"></textarea></div>
            <div class="err" id="rplErr"></div>
        </div>
        <div class="m-ft">
            <button class="btn btn-default btn-sm" data-close="rplMask">取消</button>
            <button class="btn btn-warm btn-sm" id="btnRplSend"><i class="fa fa-check"></i> 送出回覆</button>
        </div>
    </div>
</div>

<!-- 自動帶入預覽 -->
<div class="m-mask" id="pvMask">
    <div class="m-box" style="width:760px;">
        <div class="m-hd"><i class="fa fa-search"></i> 這張製令會自動帶入的製程金額<span class="x" data-close="pvMask">&times;</span></div>
        <div class="m-bd">
            <div class="note-box">來源＝製程移轉一覽表讀的同一張表（<code>bom_ing_transfer_log</code>）。金額優先取憑單上的加工金額，為 0 才用「數量 × 單價」回推。</div>
            <div id="pvBody"></div>
        </div>
        <div class="m-ft"><button class="btn btn-default btn-sm" data-close="pvMask">關閉</button></div>
    </div>
</div>

<!-- 標註圖放大檢視：滾輪縮放、拖曳移動 -->
<div class="m-mask" id="markViewMask">
    <div class="m-box" style="width:1100px;height:720px;max-width:98%;max-height:96%;min-width:480px;min-height:340px;resize:both;overflow:hidden;display:flex;flex-direction:column;">
        <div class="m-hd"><i class="fa fa-search-plus"></i> 圖面標註<span class="x" data-close="markViewMask">&times;</span></div>
        <div class="m-bd" style="padding:6px;flex:1;min-height:0;display:flex;flex-direction:column;">
            <div style="margin-bottom:4px;display:flex;gap:6px;align-items:center;">
                <button class="btn btn-default btn-xs" id="mvIn"><i class="fa fa-plus"></i></button>
                <button class="btn btn-default btn-xs" id="mvOut"><i class="fa fa-minus"></i></button>
                <button class="btn btn-default btn-xs" id="mvFit">符合視窗</button>
                <span class="muted-help">滾輪縮放、按住拖曳移動</span>
            </div>
            <div id="mvBox" style="position:relative;flex:1;min-height:0;overflow:hidden;background:#eee;border:1px solid var(--line);cursor:grab;">
                <img id="mvImg" src="" draggable="false" style="position:absolute;left:0;top:0;transform-origin:0 0;max-width:none;user-select:none;">
            </div>
        </div>
    </div>
</div>
<!-- 結案確認：列出結案後會通知的人員，決策者可加人（2026-10-30） -->
<div class="m-mask" id="closeMask">
    <div class="m-box" style="width:640px;">
        <div class="m-hd"><i class="fa fa-archive"></i> 結案確認<span class="x" data-close="closeMask">&times;</span></div>
        <div class="m-bd">
            <div class="note-box">結案後這張單就不能再修改（要改須由管理員取消結案）；最終決策含「報廢」時會在此刻配發報廢單號。<br>結案後<b>不另外發送通知</b>（裁決結果與已結案不再通知；報廢的扣款確認與補做、重工的生管通知，在決策當下就已發出）。</div>
            <div id="closeNotifyList" style="display:none;"></div>
            <div style="display:none;">
                <select id="closeAddSel" data-eg-filter="輸入姓名／部門篩選…" style="flex:1;"><option value="">加入通知人員…</option></select>
                <button class="btn btn-warm-o btn-sm" id="btnCloseAdd"><i class="fa fa-plus"></i> 加入</button>
            </div>
        </div>
        <div class="m-ft">
            <button class="btn btn-default btn-sm" data-close="closeMask">返回修改</button>
            <button class="btn btn-warm btn-sm" id="btnCloseGo"><i class="fa fa-check"></i> 確認結案</button>
        </div>
    </div>
</div>
<!-- 可移動的圖面檢視視窗（料號圖面，part_viewer.php） -->
<div id="pvWin" style="display:none;position:fixed;right:40px;top:80px;width:760px;height:560px;z-index:10050;background:#fff;border:2px solid #C0762B;border-radius:6px;box-shadow:0 6px 24px rgba(0,0,0,.35);resize:both;overflow:hidden;">
    <div id="pvHd" style="cursor:move;background:#C0762B;color:#fff;padding:5px 10px;display:flex;align-items:center;user-select:none;">
        <b><i class="fa fa-picture-o"></i> 圖面檢視</b><span id="pvTitle" style="margin-left:8px;font-size:12px;"></span>
        <span style="margin-left:auto;cursor:pointer;font-size:18px;" id="pvX">&times;</span></div>
    <iframe id="pvFrame" style="width:100%;height:calc(100% - 32px);border:0;"></iframe>
</div>

<!-- 由檢驗紀錄帶入「量測尺寸與實測值」（2026-10-06，只有線上檢驗NG自動開立的單看得到這顆按鈕） -->
<div class="m-mask" id="qcMeasurePickMask">
    <div class="m-box" style="width:720px;">
        <div class="m-hd"><i class="fa fa-download"></i> 由檢驗紀錄帶入量測項目<span class="x" data-close="qcMeasurePickMask">&times;</span></div>
        <div class="m-bd">
            <div class="note-box">勾選要列入「量測尺寸與實測值」的項目（<b>不限筆數</b>），套用後會<b>整個取代</b>目前的量測表內容並立即存檔。</div>
            <div id="qcMeasurePickList" style="max-height:440px;overflow:auto;"></div>
        </div>
        <div class="m-ft">
            <button class="btn btn-default btn-sm" data-close="qcMeasurePickMask">取消</button>
            <button class="btn btn-warm btn-sm" id="btnQcMeasureApply"><i class="fa fa-check"></i> 套用並儲存</button>
        </div>
    </div>
</div>

<!-- 異常單附件（2026-10-06 使用者要求補上；沿用既有 store_QA_Abnormal_API.php 的附件表與下載端點） -->
<div class="m-mask" id="attachMask">
    <div class="m-box" style="width:560px;">
        <div class="m-hd"><i class="fa fa-paperclip"></i> 異常單附件<span class="x" data-close="attachMask">&times;</span></div>
        <div class="m-bd">
            <div class="note-box">支援圖片／PDF／Excel／Word，單檔 20MB 以內。</div>
            <div style="margin-bottom:8px;"><input type="file" id="attFile"></div>
            <div id="attList"></div>
        </div>
        <div class="m-ft"><button class="btn btn-default btn-sm" data-close="attachMask">關閉</button></div>
    </div>
</div>

<!-- 管理員代填代簽解鎖（自動開立單，非傳統補資料） -->
<div class="m-mask" id="qabUnlockMask">
    <div class="m-box" style="width:440px;">
        <div class="m-hd"><i class="fa fa-lock"></i> 輸入操作確認密碼解鎖<span class="x" data-close="qabUnlockMask">&times;</span></div>
        <div class="m-bd">
            <div class="note-box">解鎖後 30 分鐘內可以連續代填代簽這張單的多個項目（簽章者、日期、內容皆可指定）。</div>
            <div class="fld"><label>操作確認密碼 <span style="color:var(--coral)">*</span></label>
                <span id="qabUnlockPwHost"></span></div>
            <div class="err" id="qabUnlockErr"></div>
        </div>
        <div class="m-ft">
            <button class="btn btn-default btn-sm" data-close="qabUnlockMask">取消</button>
            <button class="btn btn-warm btn-sm" id="btnQabUnlockGo"><i class="fa fa-unlock"></i> 解鎖</button>
        </div>
    </div>
</div>

<!-- 使用說明（鐵律7） -->
<div class="m-mask" id="helpUseMask">
    <div class="m-box" style="width:820px;">
        <div class="m-hd"><i class="fa fa-question-circle"></i> 使用說明－品質異常處理單<span class="x" data-close="helpUseMask">&times;</span></div>
        <div class="m-bd help-doc">
            <h4>這一頁在做什麼</h4>
            <p>紙本 <b>2-QA-01-01 品質異常處理單</b> 的線上版。一張單從開立、徵詢相關單位意見、主管決策、<?= htmlspecialchars($gmLabel) ?>裁示、扣款確認到結案都在這一頁完成，列印版與紙本欄位一致。</p>
            <h4>操作步驟</h4>
            <ul>
                <li><b>① 基本資料</b>：填表頭、責任單位（先製程再廠商；廠商是「廠內加工廠商」時才可再指定部門與人員）、量測值與異常現象，按「儲存填寫內容」。</li>
                <li><b>① 類別</b>（必填）：這張單算 IQC／FQC／製程不良／客訴／退貨——<b>清單會依類別分開顯示</b>，
                    而且<b>類別決定這張單一定要綁什麼</b>：<b>IQC・FQC・製程不良＝綁製令</b>、<b>客訴＝綁客戶</b>（直接從客戶主檔選一家）、
                    <b>退貨＝綁客退單(IR)＋製令</b>。該綁的沒綁（或只打字沒從清單選）時存不進去，欄位旁會寫明是哪一類要求的；
                    要綁什麼是管理員可以逐類調整的（清單頁「設定 → 異常單類別」）。<br>
                    類別還可以由管理員設定一個<b>單號後綴詞</b>（例 -IR），設了之後這一類的單號會長成 <code>Q1150929001-IR</code>。
                    <b>換類別時單號的後綴會自動跟著換</b>（本體與流水號不變；已結案的單不動）。
                    報工NG累積自動開立的單一律歸到管理員勾了「報工NG自動開立」的那一類（預設＝製程不良）。</li>
                <li><b>② 異常原因分類</b>：勾選分類（可複選、可到第三層），底下可以再填一段<b>簡易說明</b>（備註，會印在紙本的原因分類欄底下）。<b>結案前都能改</b>，一開始判斷錯了可以回來修正。</li>
                <li><b>③ 相關單位意見</b>：按「送出徵詢」選一個部門（可指定職稱或某一位）→ 對方收到通知後到這一頁回覆 → 再決定下一個問誰，或直接進決策。<b>同一時間只會有一個未回覆的徵詢。</b></li>
                <li><b>④ 異常處置方式</b>：由決策者（業務／品管主管）勾選。主管無法決定時勾最上方<b>「整批轉呈<?= htmlspecialchars($gmLabel) ?>裁示」</b>
                    （獨立開關，勾了這區處置方式就不用填，直接由<?= htmlspecialchars($gmLabel) ?>決定），系統會通知最終裁示者。
                    <b>同一批NG可以部分特採、部分重工、部分報廢</b>——勾超過一個選項時會出現數量欄，逐項填數量（加總要等於不良數，
                    報廐項目可另填「其中扣款」的數量），按「確認數量，依決策拆單」後<b>系統自動拆成好幾張子單</b>，各自獨立結案；
                    只勾一項就跟原本一樣直接存檔、不會拆單。</li>
                <li><b>⑤ <?= htmlspecialchars($gmLabel) ?>裁示</b>：只有勾了「整批轉呈<?= htmlspecialchars($gmLabel) ?>裁示」才會出現。有裁示時<b>以裁示為最終決策</b>；同樣支援勾選超過一項時依數量拆單。
                    <b>誰可以裁示</b>由管理員在清單頁的「設定 → 其他設定 → 最終裁示者」指定一個<b>部門＋職級門檻</b>，
                    該部門（含下轄）裡職級不低於門檻的主管<b>任何一位都可以裁示與簽章</b>；沒有指定部門時則是全站「組織角色綁定 → 最高核准人員」（總經理）。
                    裁示區的「扣款」勾了就可以填左下角的扣款確認，與報廢與否無關。</li>
                <li><b>⑥ 扣款確認</b>：有綁製令時按「自動帶入製程金額」，可先按「看自動帶入哪些金額」確認來源；每一列都能改金額或取消計入，下方加成（例 1.1＝×110%）只作用在製程小計。「其他」列由生管或業務自行填金額與說明，合計自動加總。</li>
                <li>拆單後的<b>子單</b>沒有決策區塊，改顯示「這張單源自 ○○」的提示（異常現象、原因分類、相關單位意見請看原始單）；
                    <b>原始單</b>則列出所有子單的連結，右上角「列印」時<b>自動一併開視窗列印每張子單</b>，子單也能各自用自己的單號獨立列印。</li>
                <li><b>補舊資料</b>：填寫日期在<b>今天往前 N 天（預設 10 天）以前</b>的單，系統自動視為「補資料」。
                    這種單會多出「補登簽章」區，<b>只有「異常單管理員」</b>可以逐格指定<b>當時是誰簽的、印章蓋哪一天</b>；
                    人員清單依印章日期回推當時在職者（當時在職、現已離職的人也選得到），印章日期不可以是未來。
                    相關單位意見在補資料模式下也改成直接補登（填回覆人、回覆日期與內容，<b>不會發通知</b>）。天數可在設定調整。</li>
                <li><b>⑦ 結案</b>：原因分類與處置（或裁示）都要先選好、沒有未回覆的徵詢才能結案。<b>最終決策含「報廢」時，結案當下自動配發報廢單號</b>（F＋民國年3碼＋MMDD＋流水3碼）並寫入資料庫，此號需登記到不合格品管制記錄表。</li>
            </ul>
            <h4>重要行為</h4>
            <ul>
                <li><b>通知規則</b>：裁決結果與已結案不再發通知（報廢會通知填扣款確認與業務回覆補做／不補；重工會通知生管部門）。部門回覆意見時一定通知當初送出徵詢的人；做出決策時，還沒回覆的徵詢自動撤銷並註記「未回覆」。要填資料的通知（扣款、核准扣款、補做、補登廠商、裁決、品管確認）要填完才會從鈴鐺消失。</li>
                <li><b>製令編號與客退單號一定要從清單選</b>：只打字不選就存不進去（客戶、料號、扣款金額都是靠這個綁定帶出來的）。
                    同一個客退單號可能有好幾筆明細，所以一定要選到是哪一筆。</li>
                <li><b>檢驗數</b>依線上檢驗的<b>抽樣規則</b>自動帶建議值（與 QC 用同一份規則）；自己改過就不再自動蓋掉。
                    填了不良數會即時算出<b>不良率</b>。</li>
                <li><b>客戶與料號不給手打</b>：綁了製令或客退單，兩者都由來源的<b>料號主檔</b>自動帶（同一個料號文字在主檔常分屬好幾家客戶，手打一定會歪）；兩者都沒綁才可以自行填。</li>
                <li>已結案的單一律不可修改，要改請管理員先「取消結案」；<b>取消結案不會收回已配發的報廢單號</b>（號碼可能已被其他單據引用）。</li>
                <li>所有選項（異常單類別／原因分類／處置方式／<?= htmlspecialchars($gmLabel) ?>裁示）都<b>存 id 不存文字</b>，管理員改名不會讓舊單失去連動。</li>
                <li>本單的狀態與內容會自動出現在<b>不合格品管制記錄表</b>（2-QA-01-03），那一頁只顯示、不可修改。</li>
                <li><b>自動開立（報工累積NG）的單，幾個欄位一律鎖定，畫面上會反灰並標明</b>：<b>製令編號</b>任何人都不可改（連管理員也不行）；<b>責任單位</b>（製程／廠商／部門人員，開單時已自動帶入該製令該站登記的廠商）只有<b>異常單管理員</b>可以改；<b>批量／檢驗數／不良數</b>任何人都不可改，是報工累積直接加總出來的（批量＝良品＋NG、檢驗數＝同批量、不良數＝NG總數）。其餘欄位（異常現象、原因分類、處置、裁示、扣款…）不受影響，一樣正常填寫。</li>
                <li><b>自動開立的單，決策者自動帶入品管主管</b>（沿用清單頁「設定→決策者」品管課那一列）。異常現象下方會出現<b>「品管確認說明」</b>區塊：<b>管理員設定的品管通知名單成員</b>可以在上方異常現象欄補充說明（<b>系統自動填入的底稿文字不可整段移除，只能在後面加字</b>），補完按「確認完成」；<b>沒有確認完成之前這張單不能送出主管決策（不會自動送決策，連異常單管理員直接送決策也會被擋）</b>。</li>
                <li><b>決策者會收到通知</b>：品管確認說明完成、或人工開單時指定／換了「決策者」欄位，若這張單當下剛好就是「待決策」（沒有未回覆的徵詢、也還沒勾處置方式），系統會自動通知該決策者送出決策；清單與本頁上方狀態列旁會另外出現一個「決策者：○○」徽章（只設了範圍時列出目前範圍內在職的每一位）。沒有指定決策者（或範圍內查無在職人員）時不會加註也不會發通知。</li>
                <li><b>管理員代填代簽</b>：異常單管理員可在「補登簽章」區代填代簽自動開立的單（不限傳統補資料），<b>簽章者、日期、內容（僅品管確認那一格）都可以指定</b>；第一次代填前要<b>輸入操作確認密碼解鎖</b>，解鎖後 30 分鐘內可連續代填多個項目，不必每項都重新輸入密碼。</li>
            </ul>
            <h4>設定入口</h4>
            <ul>
                <li>清單頁右上「設定」（限管理員）：<b>異常單類別</b>（名稱、<b>一定要綁製令／客退單／客戶</b>、單號後綴詞、報工NG自動歸哪一類）、異常原因分類三層、異常處置方式、<?= htmlspecialchars($gmLabel) ?>裁示選項、決策者可選的部門與職稱、<b>最終裁示者的部門與職級門檻</b>、扣款加成預設值、AS 文件綁定。</li>
                <li>廠商是否為「廠內加工廠商」＝主檔管理 → 廠商編輯 → 勾選「廠內加工廠商」。</li>
            </ul>
            <h4>權限角色</h4>
            <ul>
                <li><b>開單／填寫</b>：品管或業務部門成員、或指派 <code>qab_fill</code> 角色。</li>
                <li><b>決策主管</b>：落在管理員設定的「決策者」部門＋職稱範圍內，或指派 <code>qab_decide</code>。</li>
                <li><b>最終決策者</b>：組織角色的「最高核准人員」，或設定為「最高決策者」範圍，或指派 <code>qab_gm</code>。</li>
                <li><b>扣款填寫</b>：生管或業務部門，或 <code>qab_deduct_fill</code>；<b>扣款核准</b>：會計部門，或 <code>qab_deduct_approve</code>。</li>
            </ul>
        </div>
        <div class="m-ft"><button class="btn btn-default btn-sm" data-close="helpUseMask">關閉</button></div>
    </div>
</div>

<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/fastclick.js"></script>
<script src="../../resource/js/nprogress.js"></script>
<script src="../../resource/js/custom.min.js"></script>
<script src="../../resource/js/eg_input_rules.js?v=<?= @filemtime(__DIR__ . '/../../resource/js/eg_input_rules.js') ?>"></script>
<script src="../../resource/js/eg_date_fmt.js?v=<?= @filemtime(__DIR__ . '/../../resource/js/eg_date_fmt.js') ?>"></script>
<script src="../../resource/js/eg_cause_picker.js?v=<?= @filemtime(__DIR__ . '/../../resource/js/eg_cause_picker.js') ?>"></script>
<script>
var API  = '../../src/store/QaAbnormal_API.php';
var CSRF = '<?= $CSRF ?>';
var OID  = <?= (int)$oid ?>;
var D = null;          // 後端回來的整包（order / perms / 代碼表）
var QAB_SIGN_MERGE_ASK = false;  // 補登簽章表是否併入「相關單位意見」——只有真正補資料(is_backfill)才併，自動開立單不併
var QAB_UNLOCKED = false;        // 自動開立單的代填代簽是否已通過操作確認密碼解鎖（每次載入頁面歸零）
var CAUSE_SEL = [];    // 目前勾選的原因分類 id
var GM_LABEL = <?= json_encode($gmLabel, JSON_UNESCAPED_UNICODE) ?>;   // 最終裁示者的稱呼（管理員可設定）
var DEDUCT_ROWS = [];  // 畫面上的扣款列
var DEDUCT_BASE = null;  // 開啟頁面時各列的「計入／金額」基準，跟它不同的列標底色（只在第一次載入時記下，自動存檔後仍保留）
var RPL_FLOW = 0;
var BOM_OK = false;                    // 製令欄位現在的值是不是「從清單選到的」

function esc(s){ return $('<div>').text(s == null ? '' : s).html(); }
function dispDate(s){ try { return window.egFmtDate ? egFmtDate(s) : (s || ''); } catch(e){ return s || ''; } }
function openMask(id){ $('#' + id).show(); }
function closeMask(id){ $('#' + id).hide(); if (id === 'qabUnlockMask') $('#qabUnlockPwHost').empty(); }
$(document).on('click', '[data-close]', function(){ closeMask($(this).data('close')); });

/* quiet=true：自動存檔用——存好只更新資料、**不重畫畫面**。
   重畫會把使用者正在打字的欄位連同游標一起洗掉（自動存檔一定要避開這件事）。 */
function post(action, data, cb, quiet){
    data = data || {};
    data.action = action; data.csrf = CSRF;
    $.post(API, data, function(res){
        if (!res || !res.success) { alert((res && res.message) || '操作失敗'); return; }
        if (res.order) { D.order = res.order; if (!quiet) { render(); renderViewOnly(); } }
        if (cb) cb(res);
        // 決策／撤回之後，「能不能撤回／能不能再改」這些權限旗標要跟著更新（post 只回單據，旗標在 get 才有）
        if (action === 'save_disposition' || action === 'decision_withdraw' || action === 'save_gm') {
            $.get(API, { action:'get', id:OID }, function(r){
                if (!r || !r.success) return;
                var chg = (D.can_withdraw !== r.can_withdraw) || (D.can_ask !== r.can_ask) || (D.can_change_decision !== r.can_change_decision) || (JSON.stringify(D.perms) !== JSON.stringify(r.perms));
                D.can_withdraw = r.can_withdraw; D.can_ask = r.can_ask; D.can_change_decision = r.can_change_decision; D.perms = r.perms; D.head_locked = r.head_locked;
                if (chg && !quiet) { render(); renderViewOnly(); }
            }, 'json');
        }
    }, 'json').fail(function(){ alert('連線失敗，請稍後再試'); });
}

/* ───────── 載入 ───────── */
function load(){
    $.get(API, { action:'get', id:OID }, function(res){
        if (!res || !res.success) { $('#loadBox').text((res && res.message) || '載入失敗'); return; }
        D = res;
        $('#loadBox').hide(); $('#formBox').show();
        buildStaticOpts();
        render();
        qattLoad(); kattLoadAll();
        renderViewOnly();
    }, 'json').fail(function(){ $('#loadBox').text('連線失敗'); });
}

function buildStaticOpts(){
    // 決策者下拉
    var h = '<option value="">未指定</option>';
    (D.deciders || []).forEach(function(c){ h += '<option value="' + c.cfg_id + '">' + esc(c.show_name) + '</option>'; });
    $('#f_decider').html(h);
    // 原因分類：逐層挑選（共用元件 eg_cause_picker.js），這裡只要一顆按鈕
    $('#btnPickCause').prop('disabled', !((D.causes || []).length))
        .attr('title', (D.causes || []).length ? '' : '管理員尚未建立任何異常原因分類（清單頁 → 設定）');
    // 處置／裁示選項
    $('#dispOpts').html((D.disp_opts || []).map(function(o){
        return '<label data-opt="' + o.opt_id + '"><input type="checkbox" class="dchk" value="' + o.opt_id + '"> ' + esc(o.name) + '</label>';
    }).join(''));
    $('#gmOpts').html((D.gm_opts || []).map(function(o){
        return '<label data-opt="' + o.opt_id + '"><input type="checkbox" class="gchk" value="' + o.opt_id + '"> ' + esc(o.name) + '</label>';
    }).join(''));   // 2026-11-02：技術課主管裁示不再有「扣款」（扣款屬矯正單，異常單報廢才走扣款確認）
    // 量測列：預設先給 3 列（比照紙本），之後 render() 依實際筆數改用 mtRenderRows()
    mtRenderRows(3);
    // 部門下拉（徵詢用）
    $.get(API, { action:'depts' }, function(res){
        if (!res || !res.success) return;
        var hh = '<option value="">請選擇…</option>';
        res.rows.forEach(function(d){ hh += '<option value="' + d.id + '">' + esc(d.department_name) + '</option>'; });
        var keep = $('#f_resp_dept').val();
        $('#f_resp_dept').html(hh.replace('請選擇…', '選擇部門…')).val(keep);
    }, 'json');
}

/* ───────── 量測尺寸與實測值：列數改成動態（2026-10-06） ─────────
   原本紙本固定三列，qa_abnormal_measure 本來就是一張單對多列、沒有筆數限制——
   「由檢驗紀錄帶入」可能帶進任意筆數，手動增刪列則走共用鍵盤規則(eg_input_rules.js
   的 data-eg-row-add/del，↓在最後一列加一列、↑在空白的最後一列移除)，不自己刻一套。
   重畫時盡量保留使用者已經打的值，不要整欄清空重建。 */
/* 量測規格（與線上檢驗2.0 新增檢驗項目同款）：檢驗項目、標準值＋上下公差（或切換成上下限範圍）、型態（數值／OK-NG）；
   實測值依規格自動判定，超出範圍標紅。規格存在列的 data-spec（JSON），重畫列時一併保留。 */
function mtDefaultSpec(){ return { mode:'TOL', type:'NUM', std:'', up:'', lo:'', min:'', max:'' }; }
function mtGetSpec($tr){
    var sp = mtDefaultSpec();
    try { sp = $.extend(sp, JSON.parse($tr.attr('data-spec') || '{}')); } catch (e) {}
    return sp;
}
function mtReadSpecUI($tr){
    return { mode: $tr.find('.m-mode').attr('data-mode') === 'RANGE' ? 'RANGE' : 'TOL', type: $tr.find('.m-type').attr('data-type') === 'OKNG' ? 'OKNG' : 'NUM',
             std: $.trim($tr.find('.m-std').val()), up: $.trim($tr.find('.m-up').val()), lo: $.trim($tr.find('.m-lo').val()),
             min: $.trim($tr.find('.m-min').val()), max: $.trim($tr.find('.m-max').val()) };
}
function mtApplySpecUI($tr, sp){
    sp = $.extend(mtDefaultSpec(), sp || {});
    $tr.find('.m-type').attr('data-type', sp.type).text(sp.type === 'OKNG' ? 'OK/NG' : '數值');
    $tr.find('.m-mode').attr('data-mode', sp.mode).text(sp.mode === 'RANGE' ? '範圍' : '標準值');
    $tr.find('.m-std').val(sp.std); $tr.find('.m-up').val(sp.up); $tr.find('.m-lo').val(sp.lo);
    $tr.find('.m-min').val(sp.min); $tr.find('.m-max').val(sp.max);
    mtSpecLayout($tr);
}
function mtLimits(sp){
    if (sp.type === 'OKNG') return null;
    var lo, hi;
    if (sp.mode === 'RANGE') { lo = parseFloat(sp.min); hi = parseFloat(sp.max); }
    else { var b = parseFloat(sp.std); if (isNaN(b)) return null; lo = b + (parseFloat(sp.lo) || 0); hi = b + (parseFloat(sp.up) || 0); }
    return (isNaN(lo) || isNaN(hi)) ? null : { lo: +lo.toFixed(5), hi: +hi.toFixed(5) };
}
function mtSpecLayout($tr){
    var sp = mtReadSpecUI($tr), isNum = sp.type === 'NUM';
    $tr.find('.m-mode').toggle(isNum);
    $tr.find('.m-tol').toggle(isNum && sp.mode === 'TOL');
    $tr.find('.m-rng').toggle(isNum && sp.mode === 'RANGE');
    var L = mtLimits(sp);
    $tr.find('.m-rangetxt').text(L ? ('[' + L.lo + ' ~ ' + L.hi + ']') : '');
    $tr.attr('data-spec', JSON.stringify(sp)).attr({ 'data-lo': L ? L.lo : '', 'data-hi': L ? L.hi : '' });
}
function mtCollectRows(){
    var out = [];
    $('#mtb tbody tr').each(function(){
        var $tr = $(this);
        out.push({ code: $tr.find('.m-code').val() || '', dim: $tr.find('.m-dim').val() || '',
                   spec: mtGetSpec($tr), lo: $tr.attr('data-lo') || '', hi: $tr.attr('data-hi') || '',
                   hasSpec: !!$tr.attr('data-spec'),
                   vals: $tr.find('.m-val').map(function(){ return $(this).val() || ''; }).get() });
    });
    return out;
}
function mtRowHtml(r){
    var h = '<tr data-lo="" data-hi="" data-spec=""><td><input type="text" class="m-code" data-r="' + r + '" maxlength="12"></td>'
        + '<td class="m-dimtd"><div class="m-l1"><input type="text" class="m-dim" data-r="' + r + '" placeholder="檢驗項目">'
        + '<button type="button" class="m-sym" tabindex="-1" title="插入工程符號（Ø ± ▽ …）到游標處">Ø±</button></div>'
        + '<div class="m-l2"><button type="button" class="m-type" data-type="NUM" tabindex="-1" title="按一下切換：數值／OK-NG">數值</button>'
        + '<button type="button" class="m-mode" data-mode="TOL" tabindex="-1" title="切換：標準值＋公差／上下限範圍">標準值</button>'
        + '<span class="m-tol"><input type="text" class="m-std" placeholder="標準值"><input type="text" class="m-up" placeholder="上公差"><input type="text" class="m-lo" placeholder="下公差"></span>'
        + '<span class="m-rng" style="display:none;"><input type="text" class="m-min" placeholder="下限"><span>~</span><input type="text" class="m-max" placeholder="上限"></span>'
        + '<span class="m-rangetxt"></span></div></td>';
    for (var i = 0; i < 12; i++) h += '<td><input type="text" class="m-val" data-r="' + r + '" data-i="' + i + '"></td>';
    return h + '</tr>';
}
function mtRenderRows(n){
    var keep = mtCollectRows();
    n = Math.max(1, n || 1);
    var mt = '';
    for (var r = 0; r < n; r++) mt += mtRowHtml(r);
    $('#mtb tbody').html(mt);
    keep.forEach(function(row, r){
        if (r >= n) return;
        var $tr = $('#mtb tbody tr').eq(r);
        $('.m-code[data-r="' + r + '"]').val(row.code);
        $('.m-dim[data-r="' + r + '"]').val(row.dim);
        mtApplySpecUI($tr, row.spec);
        if (row.lo !== '' || row.hi !== '') $tr.attr({ 'data-lo': row.lo, 'data-hi': row.hi });   // 舊資料（無規格、只有上下限）保留
        row.vals.forEach(function(v, i){ $('.m-val[data-r="' + r + '"][data-i="' + i + '"]').val(v); });
    });
    $('#mtb tbody tr').each(function(){ if (!$(this).attr('data-spec')) mtApplySpecUI($(this), null); });
    mtMarkNg();
}
/* 實測值依規格自動判定：超出範圍（或填 NG）標紅，與線上檢驗2.0 同一個紅底 */
function mtMarkNg(){
    $('#mtb tbody tr').each(function(){
        var $tr = $(this), lo = parseFloat($tr.attr('data-lo')), hi = parseFloat($tr.attr('data-hi'));
        var $dm = $tr.find('.m-dim'); $dm.attr('title', $dm.val());
        var okng = mtGetSpec($tr).type === 'OKNG';
        $tr.find('.m-val').each(function(){
            var raw = $.trim($(this).val()), v = parseFloat(raw), ng = false;
            if (raw !== '') {
                if (raw.toUpperCase() === 'NG') ng = true;
                else if (!okng && !isNaN(v) && !isNaN(lo) && !isNaN(hi)) ng = (v < lo || v > hi);
            }
            $(this).toggleClass('m-ng', ng);
        });
    });
}
$(document).on('input change', '#mtb .m-val', mtMarkNg);
$(document).on('click', '#mtb .m-type', function(){
    var $b = $(this), t = $b.attr('data-type') === 'OKNG' ? 'NUM' : 'OKNG';
    $b.attr('data-type', t).text(t === 'OKNG' ? 'OK/NG' : '數值');
    var $tr = $b.closest('tr'); mtSpecLayout($tr); mtMarkNg();
});
$(document).on('input change', '#mtb .m-std, #mtb .m-up, #mtb .m-lo, #mtb .m-min, #mtb .m-max', function(){ mtSpecLayout($(this).closest('tr')); mtMarkNg(); });
$(document).on('click', '#mtb .m-mode', function(){
    var $b = $(this), m = $b.attr('data-mode') === 'RANGE' ? 'TOL' : 'RANGE', $tr = $b.closest('tr');
    $b.attr('data-mode', m).text(m === 'RANGE' ? '範圍' : '標準值');
    mtSpecLayout($tr); mtMarkNg();
});
/* 工程符號：沿用線上檢驗2.0 的符號主檔（sym_list），抓不到時用內建常用符號 */
var MT_SYMS = null, MT_LASTIN = null;
$(document).on('focusin', '#mtb input[type=text]', function(){ MT_LASTIN = this; });
function mtSymPad(anchor){
    var $pad = $('#mtSymPad');
    if (!$pad.length) {
        $pad = $('<div id="mtSymPad" style="display:none;position:fixed;z-index:10060;background:#fff;border:1px solid #E4D3BC;border-radius:8px;padding:8px;box-shadow:0 4px 14px rgba(120,90,50,.3);width:260px;max-height:300px;overflow:auto;"><div class="muted-help" style="margin-bottom:6px;">點一下插入到剛才的輸入欄游標處</div><div id="mtSymList" style="display:flex;flex-wrap:wrap;gap:4px;"></div></div>').appendTo('body');
        $pad.on('mousedown', function(e){ e.preventDefault(); });
    }
    function draw(list){
        $('#mtSymList').html(list.map(function(x){ return '<button type="button" class="btn btn-default btn-sm mt-sym-ins" style="min-width:34px;font-size:16px;" title="' + esc(x.label || '') + '" data-s="' + esc(x.symbol) + '">' + esc(x.symbol) + '</button>'; }).join(''));
    }
    var r = anchor.getBoundingClientRect();
    $pad.css({ left: Math.min(r.left, window.innerWidth - 280) + 'px', top: (r.bottom + 4) + 'px' }).show();
    if (MT_SYMS) { draw(MT_SYMS); return; }
    draw(['Ø', '⌀', '±', '°', '▽', '⊥', '∥', '⌭', '○', '≤', '≥', 'μ', 'Φ', 'R', 'M'].map(function(c){ return { symbol: c, label: '' }; }));
    $.post('../QC/inspection_entry_v2.php', { action:'sym_list' }, function(res){
        if (res && res.success && res.rows && res.rows.length) { MT_SYMS = res.rows; draw(MT_SYMS); }
    }, 'json');
}
$(document).on('click', '#mtb .m-sym', function(e){ e.stopPropagation(); mtSymPad(this); });
$(document).on('click', '.mt-sym-ins', function(){
    var el = MT_LASTIN; if (!el) { toast('請先點一下要插入符號的欄位'); return; }
    var sym = $(this).attr('data-s'), a = el.selectionStart, b = el.selectionEnd, v = el.value;
    el.value = v.slice(0, a) + sym + v.slice(b); el.focus(); el.setSelectionRange(a + sym.length, a + sym.length);
    $(el).trigger('input');
});
$(document).on('click', function(e){ if (!$(e.target).closest('#mtSymPad,.m-sym').length) $('#mtSymPad').hide(); });
/* ───────── 圖面標註縮圖（線上檢驗開單時品管標註的圖，附件檔名以「圖面標註」開頭） ───────── */
function markThumbsLoad(){
    if (!Number((D.order || {}).src_qc_form_id)) { $('#markThumbs').hide(); return; }
    $.get(API, { action:'att_list', id:OID }, function(res){
        var rows = ((res && res.success) ? (res.rows || []) : []).filter(function(a){ return a.is_image && String(a.name).indexOf('圖面標註') === 0; });
        $('#markThumbs').toggle(rows.length > 0);
        $('#markThumbList').html(rows.map(function(a){
            var u = '../../src/store/qa_attachment_download.php?id=' + a.id;
            return '<img class="mark-thumb" src="' + u + '" data-u="' + u + '" title="點擊放大" style="height:110px;border:1px solid var(--line);border-radius:4px;cursor:zoom-in;background:#fff;">';
        }).join(''));
    }, 'json');
}
/* 圖面標註視窗：拖曳標題列可移動 */
(function(){
    var d = null;
    $('#markViewMask .m-hd').css({ cursor:'move', userSelect:'none' }).on('mousedown', function(e){
        if ($(e.target).closest('.x').length) return;
        var m = /translate\(([-\d.]+)px,\s*([-\d.]+)px\)/.exec($('#markViewMask .m-box').css('transform') === 'none' ? '' : ($('#markViewMask .m-box')[0].style.transform || '')) || [0, 0, 0];
        d = { x:e.clientX, y:e.clientY, ox:parseFloat(m[1]) || 0, oy:parseFloat(m[2]) || 0 }; e.preventDefault();
    });
    $(document).on('mousemove', function(e){ if (d) $('#markViewMask .m-box').css('transform', 'translate(' + (d.ox + e.clientX - d.x) + 'px,' + (d.oy + e.clientY - d.y) + 'px)'); })
               .on('mouseup', function(){ d = null; });
})();
var MV = { s:1, x:0, y:0, nw:0, nh:0 };
function mvApply(){ $('#mvImg').css('transform', 'translate(' + MV.x + 'px,' + MV.y + 'px) scale(' + MV.s + ')'); }
function mvFit(){
    var bw = $('#mvBox').width(), bh = $('#mvBox').height();
    MV.s = Math.min(bw / MV.nw, bh / MV.nh, 1); MV.x = (bw - MV.nw * MV.s) / 2; MV.y = (bh - MV.nh * MV.s) / 2; mvApply();
}
function mvZoom(f, cx, cy){
    var ns = Math.max(0.05, Math.min(12, MV.s * f)), k = ns / MV.s;
    MV.x = cx - (cx - MV.x) * k; MV.y = cy - (cy - MV.y) * k; MV.s = ns; mvApply();
}
$(document).on('click', '.mark-thumb', function(){
    $('#markViewMask .m-box').css('transform', '');   // 每次開啟回到置中
    openMask('markViewMask');
    var img = $('#mvImg')[0];
    img.onload = function(){ MV.nw = img.naturalWidth; MV.nh = img.naturalHeight; mvFit(); };
    img.src = $(this).data('u');
});
$('#mvIn').on('click', function(){ mvZoom(1.25, $('#mvBox').width() / 2, $('#mvBox').height() / 2); });
$('#mvOut').on('click', function(){ mvZoom(0.8, $('#mvBox').width() / 2, $('#mvBox').height() / 2); });
$('#mvFit').on('click', mvFit);
$('#mvBox').on('wheel', function(e){
    e.preventDefault();
    var r = this.getBoundingClientRect(), oe = e.originalEvent;
    mvZoom(oe.deltaY < 0 ? 1.15 : 1 / 1.15, oe.clientX - r.left, oe.clientY - r.top);
});
(function(){
    var d = null;
    $('#mvBox').on('mousedown', function(e){ d = { x:e.clientX - MV.x, y:e.clientY - MV.y }; $(this).css('cursor', 'grabbing'); e.preventDefault(); });
    $(document).on('mousemove', function(e){ if (d) { MV.x = e.clientX - d.x; MV.y = e.clientY - d.y; mvApply(); } })
               .on('mouseup', function(){ d = null; $('#mvBox').css('cursor', 'grab'); });
})();
/* 建議編號：人工新增、還沒有編號的列，顯示「下一個沒用過的編號」當提示（placeholder，不會自動寫入）；
   已有的編號若是數字就接著 1,2,3…，否則接著 A,B,C…。帶入的列一律保留檢驗表上的原編號。 */
function mtLetter(i){ var s = '', n = i; while (n > 0) { var r = (n - 1) % 26; s = String.fromCharCode(65 + r) + s; n = Math.floor((n - 1) / 26); } return s; }
function mtSuggestCodes(){
    var used = {}, numeric = false;
    $('#mtb .m-code').each(function(){ var v = $.trim($(this).val()); if (v) { used[v.toUpperCase()] = 1; if (/^\d+$/.test(v)) numeric = true; } });
    var n = 0;
    $('#mtb tbody tr').each(function(){
        var $c = $(this).find('.m-code');
        if ($.trim($c.val())) { $c.attr('placeholder', ''); return; }
        do { n++; } while (used[numeric ? String(n) : mtLetter(n)]);
        var sug = numeric ? String(n) : mtLetter(n);
        used[sug] = 1;
        $c.attr('placeholder', sug).attr('title', '建議編號 ' + sug + '（點進去按 Tab 不會自動填入，要用請自己輸入）');
    });
}
$(document).on('input change', '#mtb .m-code', mtSuggestCodes);
function mtAddRow(){ mtRenderRows($('#mtb tbody tr').length + 1); mtSuggestCodes(); }
function mtDelRow(){
    var n = $('#mtb tbody tr').length;
    if (n <= 1) return;   // 至少留一列
    mtRenderRows(n - 1);
}

/* ───────── 由檢驗紀錄帶入「量測尺寸與實測值」（2026-10-06） ─────────
   只有線上檢驗NG自動開立的單（D.order.src_qc_form_id 有值）才看得到這顆按鈕。項目資料
   直接向 QC 模組既有的 get_history_record 要（inspection_combined_prototype.php，與開單
   當下用的是同一支，鐵律4：不要在這裡另外重寫一次「怎麼把檢驗項目組成文字」的邏輯）。
   套用後整個取代量測表內容並立即存檔——QCM_LAST_SEL 給 saveHead() 讀，送出後清空。 */
var QCM_ITEMS = [], QCM_SEL = {}, QCM_LAST_SEL = null;
function qcMeasureOpenPicker(){
    var qid = Number((D.order || {}).src_qc_form_id || 0);
    if (!qid) return;
    $('#qcMeasurePickList').html('<div class="muted-help">載入中…</div>');
    openMask('qcMeasurePickMask');
    $.post('../QC/inspection_combined_prototype.php', { action:'get_history_record', qc_form_id: qid }, function(res){
        if (!res || !res.success) {
            $('#qcMeasurePickList').html('<div class="err" style="display:block;">載入失敗：' + esc((res && res.message) || '') + '</div>');
            return;
        }
        QCM_ITEMS = res.items || [];
        var prevSel = [];
        try { prevSel = JSON.parse(D.order.src_qc_item_sel || '[]') || []; } catch (e) { prevSel = []; }
        QCM_SEL = {};
        if (prevSel.length) prevSel.forEach(function(i){ QCM_SEL[i] = true; });
        else QCM_ITEMS.forEach(function(it, idx){ if (it.verdict === 'NG') QCM_SEL[idx] = true; });
        qcMeasureRenderPicker();
    }, 'json').fail(function(){ $('#qcMeasurePickList').html('<div class="err" style="display:block;">連線失敗</div>'); });
}
function qcMeasureValsText(it){
    return (it.samples || []).map(function(sv){ return (sv && sv.v != null) ? String(sv.v) : ''; })
                              .filter(function(v){ return v !== ''; }).join(', ');
}
// OK/NG（是非判定）項目沒有數值標準，「標準」文字只給數值型項目——2026-10-07 使用者回報：
// OK/NG項目印出「標準 -」很怪，那個 - 只是 std 欄位沒填的佔位符，項目名稱本身就是判定標準了。
function qcMeasureStdPart(it){
    if (it.type === 'OKNG') return '';
    var tol = (it.up || it.lo) ? ('（公差 ' + (it.up ? '+' + it.up : '') + (it.lo ? ' / ' + it.lo : '') + '）') : '';
    return '　標準 ' + (it.std || '-') + tol;
}
function qcMeasureLim(it){
    if (it.type === 'OKNG') return { lo: '', hi: '' };
    var lo, hi;
    if (it.mode === 'RANGE') { lo = parseFloat(it.min); hi = parseFloat(it.max); }
    else { var b = parseFloat(it.std); if (isNaN(b)) return { lo: '', hi: '' };
           lo = b + (parseFloat(it.lo) || 0); hi = b + (parseFloat(it.up) || 0); }
    return (isNaN(lo) || isNaN(hi)) ? { lo: '', hi: '' } : { lo: +lo.toFixed(5), hi: +hi.toFixed(5) };
}
// 「63.5 (0.03/0) [63.5 ~ 63.53]」——與線上檢驗歷史簡化檢視同一套說法
function qcMeasureDimLabel(it){
    var nm = $.trim(it.name || '');
    if (it.type === 'OKNG') return nm;
    var lim = qcMeasureLim(it), isRange = it.mode === 'RANGE';
    var st = isRange ? (lim.lo !== '' ? (lim.lo + ' ~ ' + lim.hi) : '') : ((it.std || '') + ((it.up || it.lo) ? (' (' + (it.up || 0) + '/' + (it.lo || 0) + ')') : ''));
    st = $.trim(st);
    var same = !nm || nm === st || (st && st.indexOf(nm) === 0);
    var out = !st ? nm : (same ? st : nm + '　' + st);
    if (!isRange && lim.lo !== '') out += ' [' + lim.lo + ' ~ ' + lim.hi + ']';
    return out;
}
function qcMeasureRenderPicker(){
    var rows = QCM_ITEMS.map(function(it, idx){
        var vals = qcMeasureValsText(it);
        return '<label style="display:block;padding:6px 8px;border-bottom:1px solid var(--line);' + (it.verdict === 'NG' ? 'background:#FFF6F4;' : '') + '">'
            + '<input type="checkbox" class="qcm-pick-chk" data-i="' + idx + '" ' + (QCM_SEL[idx] ? 'checked' : '') + '> '
            + '<b>' + (idx + 1) + '. ' + esc(it.name || '（未命名項目）') + '</b>' + esc(qcMeasureStdPart(it))
            + (vals ? ('　實測：' + esc(vals)) : '')
            + (it.verdict === 'NG' ? ' <span style="color:#fff;background:var(--coral);border-radius:3px;padding:0 5px;font-size:11px;">NG</span>' : '')
            + '</label>';
    }).join('');
    $('#qcMeasurePickList').html(rows || '<div class="muted-help">這筆檢驗紀錄沒有檢驗項目</div>');
}
$(document).on('change', '.qcm-pick-chk', function(){
    var i = +$(this).data('i');
    if ($(this).is(':checked')) QCM_SEL[i] = true; else delete QCM_SEL[i];
});
$('#btnQcMeasureApply').on('click', function(){
    var sel = Object.keys(QCM_SEL).map(Number).sort(function(a, b){ return a - b; });
    if (!sel.length) { alert('請至少勾選一個量測項目。'); return; }
    var rows = sel.map(function(idx){
        var it = QCM_ITEMS[idx] || {};
        return { code: mtLetter(idx + 1), dim: (it.name || ''),
                 spec: { mode: it.mode === 'RANGE' ? 'RANGE' : 'TOL', type: it.type === 'OKNG' ? 'OKNG' : 'NUM',
                         std: it.std || '', up: it.up || '', lo: it.lo || '', min: it.min || '', max: it.max || '' },
                 vals: (it.samples || []).map(function(sv){ return (sv && sv.v != null) ? String(sv.v) : ''; }).slice(0, 12) };
    });
    mtRenderRows(rows.length);
    rows.forEach(function(row, r){
        $('.m-code[data-r="' + r + '"]').val(row.code);
        $('.m-dim[data-r="' + r + '"]').val(row.dim);
        mtApplySpecUI($('#mtb tbody tr').eq(r), row.spec);
        row.vals.forEach(function(v, i){ $('.m-val[data-r="' + r + '"][data-i="' + i + '"]').val(v); });
    });
    mtMarkNg();
    QCM_LAST_SEL = sel;
    closeMask('qcMeasurePickMask');
    saveHead(true);
});
$('#btnQcMeasurePick').on('click', qcMeasureOpenPicker);

/* ───────── 異常單附件（2026-10-06）：沿用既有 store_QA_Abnormal_API.php 的
   upload_attachment／get_attachments／delete_attachment 與下載端點 qa_attachment_download.php
   （鐵律4：這一套已經是本模組附件的唯一實作，不要在 QaAbnormal_API.php 另開一份）。
   field_type 固定用 'phenomenon'——這裡做的是整張單共用的附件區，不是逐欄位各自一顆上傳鈕。 */
var ATT_API = '../../src/store/store_QA_Abnormal_API.php';
function attLoad(){
    $.post(ATT_API, { action:'get_attachments', abnormal_order_id: OID }, function(res){
        var rows = (res && res.success) ? (res.data || []) : [];
        $('#attList').html(rows.length ? rows.map(function(a){
            return '<div style="display:flex;align-items:center;gap:8px;padding:4px 0;border-bottom:1px solid var(--line);">'
                + '<a href="../../src/store/qa_attachment_download.php?id=' + a.id + '" target="_blank" style="flex:1;"><i class="fa fa-paperclip"></i> ' + esc(a.file_name) + '</a>'
                + '<button type="button" class="btn btn-default btn-xs att-del" data-id="' + a.id + '"><i class="fa fa-trash"></i></button></div>';
        }).join('') : '<div class="muted-help">尚無附件</div>');
    }, 'json');
}
function openAttachMask(){ openMask('attachMask'); attLoad(); }
$('#btnAttach').on('click', function(){ var p = document.getElementById('attPanel'); if (p) p.scrollIntoView({ block:'center' }); });
$('#attFile').on('change', function(){
    var f = this.files && this.files[0];
    if (!f) return;
    var fd = new FormData();
    fd.append('action', 'upload_attachment'); fd.append('file', f);
    fd.append('field_type', 'phenomenon');
    fd.append('abnormal_order_id', OID); fd.append('abnormal_order_no', (D.order || {}).abnormal_order_no || '');
    $.ajax({ url: ATT_API, type: 'POST', data: fd, processData: false, contentType: false, dataType: 'json' })
        .done(function(res){ if (!res || !res.success) { alert((res && res.message) || '上傳失敗'); return; } attLoad(); })
        .fail(function(){ alert('上傳失敗，請稍後再試'); })
        .always(function(){ $('#attFile').val(''); });
});
$(document).on('click', '.att-del', function(){
    if (!confirm('確定刪除這個附件？')) return;
    $.post(ATT_API, { action:'delete_attachment', id: $(this).data('id') }, function(res){
        if (!res || !res.success) { alert((res && res.message) || '刪除失敗'); return; }
        attLoad();
    }, 'json');
});

/* ───────── 附件區：貼圖（Ctrl+V）／拖曳／選檔，一律即時上傳到這張單（新 API att_upload） ───────── */

/* 扣款確認／報廢補做不補 各自的附件（含附件說明；結案後仍可上傳，2026-12-17） */
function kattLoad(kind){
    var $b = $('.katt[data-kind="' + kind + '"]');
    if (!$b.length) return;
    $.get(API, { action:'att_list', id:OID, kind:kind }, function(res){
        var rows = (res && res.success) ? (res.rows || []) : [];
        var h = '<div style="font-weight:bold;margin-bottom:4px;"><i class="fa fa-paperclip"></i> 附件' + (rows.length ? '（' + rows.length + '）' : '（尚無）') + '</div>';
        h += rows.map(function(a){
            var href = '../../src/store/qa_attachment_download.php?id=' + a.id;
            return '<div style="display:flex;gap:8px;align-items:center;padding:3px 0;border-bottom:1px solid var(--line);">'
                + '<a href="' + href + '" target="_blank" style="flex:0 1 38%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="' + esc(a.name + '　' + (a.by || '') + '　' + (a.at || '')) + '"><i class="fa fa-file-o"></i> ' + esc(a.name) + '</a>'
                + '<span style="flex:1;color:var(--ink2);">' + (a.desc ? esc(a.desc) : '<span class="muted-help">（無說明）</span>') + '</span>'
                + (Number(a.can_del) ? '<button type="button" class="btn btn-default btn-xs katt-ed" data-id="' + a.id + '" data-desc="' + esc(a.desc || '') + '" title="修改說明">說明</button>'
                    + '<button type="button" class="btn btn-default btn-xs katt-del" data-id="' + a.id + '" title="刪除">×</button>' : '')
                + '</div>';
        }).join('');
        if (Number(res && res.can_up)) h += '<div style="display:flex;gap:6px;align-items:center;margin-top:6px;flex-wrap:wrap;">'
           + '<input type="file" class="katt-file" multiple style="max-width:240px;">'
           + '<input type="text" class="katt-desc" maxlength="255" placeholder="附件說明（選填，同一次上傳的檔案共用）" style="flex:1;min-width:200px;">'
           + '<button type="button" class="btn btn-warm-o btn-xs katt-up"><i class="fa fa-upload"></i> 上傳</button></div>';
        $b.html(h);
    }, 'json');
}
function kattLoadAll(){ kattLoad('deduct'); kattLoad('remake'); }
$(document).on('click', '.katt-up', function(){
    var $b = $(this).closest('.katt'), kind = $b.data('kind'), files = $b.find('.katt-file')[0].files, desc = $.trim($b.find('.katt-desc').val());
    if (!files || !files.length) { alert('請先選擇要上傳的檔案'); return; }
    var list = Array.prototype.slice.call(files), i = 0, fail = '', $btn = $(this).prop('disabled', true);
    (function next(){
        if (i >= list.length) { $btn.prop('disabled', false); if (fail) alert(fail); kattLoad(kind); return; }
        var fd = new FormData();
        fd.append('action', 'att_upload'); fd.append('csrf', CSRF); fd.append('id', OID); fd.append('kind', kind); fd.append('description', desc);
        fd.append('file', list[i], list[i].name);
        $.ajax({ url:API, type:'POST', data:fd, processData:false, contentType:false, dataType:'json' })
            .done(function(res){ if (!res || !res.success) fail += list[i].name + '：' + ((res && res.message) || '上傳失敗') + '\n'; })
            .fail(function(){ fail += list[i].name + '：上傳失敗，請稍後再試\n'; })
            .always(function(){ i++; next(); });
    })();
});
$(document).on('click', '.katt-del', function(){
    var kind = $(this).closest('.katt').data('kind');
    if (!confirm('確定刪除這個附件？')) return;
    $.post(API, { action:'att_delete', csrf:CSRF, id:OID, att_id:$(this).data('id') }, function(res){
        if (!res || !res.success) { alert((res && res.message) || '刪除失敗'); return; }
        kattLoad(kind);
    }, 'json');
});
$(document).on('click', '.katt-ed', function(){
    var kind = $(this).closest('.katt').data('kind'), d = prompt('附件說明：', $(this).data('desc') || '');
    if (d === null) return;
    $.post(API, { action:'att_desc_save', csrf:CSRF, id:OID, att_id:$(this).data('id'), description:d }, function(res){
        if (!res || !res.success) { alert((res && res.message) || '儲存失敗'); return; }
        kattLoad(kind);
    }, 'json');
});

var QATT_BUSY = false;
function qattLoad(){
    $.get(API, { action:'att_list', id:OID }, function(res){
        var rows = (res && res.success) ? (res.rows || []) : [];
        var closed = !!(D.order && Number(D.order.is_closed));
        $('#attCount').text(rows.length ? '（' + rows.length + '）' : '（尚無）');
        $('#btnAttPick, #attHint').toggle(!closed);
        $('#attThumbs').html(rows.map(function(a){
            var href = '../../src/store/qa_attachment_download.php?id=' + a.id;
            var thumb = Number(a.is_image)
                ? '<a href="' + href + '" target="_blank"><img src="' + href + '" style="height:64px;max-width:120px;object-fit:cover;border:1px solid var(--line);border-radius:4px;display:block;"></a>'
                : '<a href="' + href + '" target="_blank" style="display:flex;align-items:center;justify-content:center;height:64px;width:64px;border:1px solid var(--line);border-radius:4px;background:var(--cream);color:var(--ink2);font-size:11px;">' + esc((a.ext || 'file').toUpperCase()) + '</a>';
            return '<div style="position:relative;font-size:11px;max-width:120px;" title="' + esc(a.name + '　' + (a.by || '') + '　' + (a.at || '')) + '">' + thumb
                + '<div style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' + esc(a.name) + '</div>'
                + (Number(a.can_del) && !closed ? '<button type="button" class="btn btn-default btn-xs qatt-del" data-id="' + a.id + '" style="position:absolute;top:0;right:0;padding:0 4px;line-height:16px;" title="刪除">×</button>' : '')
                + '</div>';
        }).join(''));
    }, 'json');
}
function qattUpload(files){
    if (!files || !files.length || QATT_BUSY) return;
    if (D.order && Number(D.order.is_closed)) { alert('這張單已結案，不可再上傳附件。'); return; }
    QATT_BUSY = true;
    var list = Array.prototype.slice.call(files), i = 0, fail = '';
    $('#attHint').text('上傳中…');
    (function next(){
        if (i >= list.length) {
            QATT_BUSY = false;
            $('#attHint').text('在任何輸入框按 Ctrl+V 可直接貼上圖片，也可以把檔案拖進這一頁（圖片／PDF／Excel／Word，單檔 20MB 內）');
            if (fail) alert(fail);
            qattLoad();
            return;
        }
        var fd = new FormData();
        fd.append('action', 'att_upload'); fd.append('csrf', CSRF); fd.append('id', OID);
        fd.append('file', list[i], list[i].name);
        $.ajax({ url:API, type:'POST', data:fd, processData:false, contentType:false, dataType:'json' })
            .done(function(res){ if (!res || !res.success) fail += (list[i].name + '：' + ((res && res.message) || '上傳失敗') + '\n'); })
            .fail(function(){ fail += list[i].name + '：上傳失敗，請稍後再試\n'; })
            .always(function(){ i++; next(); });
    })();
}
$('#btnAttPick').on('click', function(){ $('#attFiles2').click(); });
$('#attFiles2').on('change', function(){ qattUpload(this.files); $(this).val(''); });
$(document).on('click', '.qatt-del', function(){
    if (!confirm('確定刪除這個附件？')) return;
    $.post(API, { action:'att_delete', csrf:CSRF, att_id:$(this).data('id') }, function(res){
        if (!res || !res.success) { alert((res && res.message) || '刪除失敗'); return; }
        qattLoad();
    }, 'json');
});
// 在這一頁任何文字輸入框按 Ctrl+V：剪貼簿裡有檔案／圖片就直接上傳（純文字貼上不攔截）
$(document).on('paste', function(e){
    var t = e.target;
    if (!$(t).closest('#formBox').length || !$(t).is('textarea, input[type=text], input[type=number], input:not([type])')) return;
    var cd = e.originalEvent && e.originalEvent.clipboardData;
    if (!cd || !cd.files || !cd.files.length) return;
    e.preventDefault();
    var d = new Date(), pad = function(n){ return (n < 10 ? '0' : '') + n; }, out = [];
    Array.prototype.forEach.call(cd.files, function(f, i){
        var ext = ((f.type || 'image/png').split('/')[1] || 'png').replace('jpeg', 'jpg');
        out.push(new File([f], '貼上圖片_' + pad(d.getHours()) + pad(d.getMinutes()) + pad(d.getSeconds()) + (i ? '_' + i : '') + '.' + ext, { type: f.type }));
    });
    qattUpload(out);
});
$(document).on('dragover', '#formBox', function(e){ if (e.originalEvent.dataTransfer && e.originalEvent.dataTransfer.types.indexOf('Files') >= 0) e.preventDefault(); });
$(document).on('drop', '#formBox', function(e){
    var dt = e.originalEvent && e.originalEvent.dataTransfer;
    if (!dt || !dt.files || !dt.files.length) return;
    e.preventDefault();
    qattUpload(dt.files);
});

/* ───────── 畫面 ───────── */
/* 雙層快速決策區塊：狀態一律由後端 D.quick 決定（權限判定在 qab_quick_view，這裡只負責畫）。
   第一層：特採／報廢／重工／轉呈決策按鈕；第二層：用下方原本的決策選項（含轉技術課主管裁示），這裡只留「轉回第一層」。 */
function renderQuickBox(){
    var q = D.quick || {};
    if (!q.on) { $('#quickBox').hide(); return; }
    $('#quickBox').show();
    var done = Number(q.done) === 1, o = D.order || {};
    loadQuickNotice();
    var state;
    if (done) {
        state = (o.disp_names || []).length
            ? ('裁決：' + o.disp_names.join('、') + (o.decided_name ? '（' + o.decided_name + (Number(o.disp_by_deputy) ? ' 代' : '') + '）' + (o.disp_decided_at ? ' ' + dispDate(o.disp_decided_at) + ' ' + String(o.disp_decided_at).substring(11, 16) : '') : ''))
            : (Number(o.escalate_gm) ? '已轉呈技術課主管裁示' : '已裁決');
    } else {
        state = (q.wait === 'l1' ? '目前由第一層裁決' : '目前由第二層決策');
        if (!Number(q.open_for_l1)) state += '（此製程大類未開放第一層）';
        if (q.escalated_by) state += '，' + q.escalated_by + ' 已轉呈';
    }
    $('#quickLine').html('<b>雙層快速決策</b>　第一層：' + esc((q.l1_names || []).filter(Boolean).join('、'))
        + '　第二層：' + esc((q.l2_names || []).filter(Boolean).join('、')) + (Number(q.l2_deputy) ? '（代理）' : '')
        + '　｜　' + esc(state));
    var can = q.can || {}, l1Acting = q.layer === 'l1';
    // 第一層只看快速決策按鈕；第二層／管理員／其他有決策權的人看原本的決策選項
    var hideOld = l1Acting || (!D.perms.canDecide && !D.perms.canAdmin);
    $('#dispOptsWrap').toggle(!hideOld);
    $('#f_escalate_gm').closest('label').toggle(!hideOld);
    var h = '';
    if (!done && l1Acting && can.decide) (q.actions || []).forEach(function(a){ h += '<button class="btn btn-warm btn-sm" data-qact="' + esc(a.key) + '">' + esc(a.name) + '</button>'; });
    if (!done && l1Acting && can.escalate) h += '<button class="btn btn-warm-o btn-sm" data-qact="escalate">轉呈決策</button>';
    if (!done && can.grant) h += '<button class="btn btn-warm-o btn-sm" data-qact="grant">轉回第一層決策</button>';
    $('#quickBtns').html(h);
    $('#quickAct').toggle(!!h);
    $('#quickNote').toggle(l1Acting);
    $('#quickWhy').text(h || done ? '' : (q.why || ''));
    // 報工開立的單：原因分類沒填之前，提醒決策者先填（後端也擋）
    var needCause = !done && Number(q.cause_required) === 1 && Number(q.has_cause) !== 1 && (can.decide || D.perms.canDecide);
    $('#quickCause').toggle(!!needCause);
    $('#quickQc').toggle(!!q.qc_url); if (q.qc_url) $('#quickQcLink').attr('href', q.qc_url);
    // 第二層（有決策權者）可以勾選是否送相關單位填寫意見；已經有徵詢紀錄就固定勾起（區塊一定看得到）
    var hasRounds = (o.rounds || []).length > 0;
    var canAsk = !o.is_closed && Number(D.can_ask) === 1;
    var askKey = 'qkAsk_' + OID, saved = false;
    try { saved = sessionStorage.getItem(askKey) === '1'; } catch (e) {}
    $('#quickAsk').toggle(canAsk || hasRounds);
    $('#qkAskChk').prop('checked', hasRounds || saved).prop('disabled', hasRounds || !canAsk);
}
$(document).on('change', '#qkAskChk', function(){
    try { sessionStorage.setItem('qkAsk_' + OID, this.checked ? '1' : '0'); } catch (e) {}
    applyConcise();
    if (this.checked) { var s = document.getElementById('secRound'); if (s) s.scrollIntoView({ block:'center' }); }
});
/* 雙層快速決策的單只留重點：說明文字、用不到的欄位與區塊收掉；
   扣款確認只有技術課主管勾了「扣款」才出現；相關單位意見只有真的有徵詢紀錄才出現。 */
function applyConcise(){
    $('.qk-hide').removeClass('qk-hide');
    var q = !!(D.order && Number(D.order.quick_mode) === 1);
    $('body').toggleClass('qk-concise', q);
    if (!q) return;
    var o = D.order;
    if (!o.ir_id) $('#f_ir').closest('.fld').addClass('qk-hide');
    // 類別、填寫日期、異常發生日期：反灰不可修改（保留灰色輸入框外觀，不轉成純文字）
    $('#f_cat, #f_fill_date, #f_occ_date').prop('disabled', true).attr('data-qk-keep', 1).attr('title', '雙層快速決策的單由系統開立，不可修改');
    $('#bomMoreBox, #respPeopleBox, #qcReviewBox').addClass('qk-hide');
    $('#f_decider').closest('.fgrid').addClass('qk-hide');
    if (!(o.rounds || []).length && !$('#qkAskChk').is(':checked')) $('#secRound').addClass('qk-hide');   // 勾了「送相關單位填寫意見」才出現
    if (Number(o.gm_deduct) !== 1 && !(o.final && o.final.is_scrap)) $('#secDeduct').addClass('qk-hide');
}
/* 決策送出後基本資料鎖定（沒有權限改決策的人）：不要灰掉的輸入框，改成像「檢視」頁那樣只列重點文字。
   原本的欄位只是藏起來（值仍在），有權限的人或決策被取消後會自動還原成可編輯。 */
/* 基本資料重點（鎖定畫面與「檢視」模式共用）：只列有值的欄位；製令與料號可點開（BOM總覽只有這一筆／料號圖面） */
function hlKv(k, v){ v = (v === null || v === undefined || String(v).trim() === '') ? '' : String(v); return v === '' ? '' : '<div class="hl-kv"><b>' + esc(k) + '</b>' + esc(v) + '</div>'; }
function hlKvHtml(k, html){ return html ? '<div class="hl-kv"><b>' + esc(k) + '</b>' + html + '</div>' : ''; }
function headSummaryHtml(){
    var o = D.order || {};
    var cat = (catRowOf(o.cat_id) || {}).name || '';
    var dt = function(v){ return v ? dispDate(v) : ''; };
    var resp = [o.resp_process_name, o.resp_vendor_name].filter(function(x){ return x; }).join('／') || o.responsible_unit || '';
    var qty = [o.batch_qty != null ? '批量 ' + o.batch_qty : '', o.insp_qty != null ? '檢驗 ' + o.insp_qty : '', o.ng_qty != null ? '不良 ' + o.ng_qty : ''].filter(function(x){ return x; }).join('　');
    var bomHtml = '';
    if (o.bom_no) {
        bomHtml = /^[A-Za-z0-9\-]{3,40}$/.test(o.bom_no)
            ? '<a href="../pm/OreadyReply_ForPm_BaseOfTime.php?bom_only=' + encodeURIComponent(o.bom_no) + '" target="_blank" rel="noopener" title="開新視窗：只有這一筆 BOM 的 BOM 總覽">' + esc(o.bom_no) + '</a>'
            : esc(o.bom_no);
    }
    var partHtml = '';
    if (o.part_no) {
        partHtml = '<a href="' + partViewerUrl(o.part_d_id, o.part_no, o.bom_no) + '" target="_blank" rel="noopener" title="開新視窗：料號圖面">' + esc(o.part_no) + '</a>';
    }
    return '<div class="hl-grid">'
        + hlKv('類別', cat) + hlKv('客戶', o.client_name) + hlKvHtml('料號', partHtml)
        + hlKvHtml('來源製令', bomHtml) + hlKv('客退單號', o.ir_no)
        + hlKv('填寫日期', dt(o.fill_date)) + hlKv('異常發生日期', dt(o.occurrence_date))
        + hlKv('數量', qty) + hlKv('責任單位', resp) + hlKv('開單人', o.created_name)
        + '</div>'
        + (o.abnormal_phenomenon ? '<div class="hl-lbl">異常現象</div><div class="hl-text">' + esc(o.abnormal_phenomenon) + '</div>' : '')
        + (o.defect_detail ? '<div class="hl-lbl">原因分析</div><div class="hl-text">' + esc(o.defect_detail) + '</div>' : '')
        + (o.qa_ps ? '<div class="hl-lbl">品管備註</div><div class="hl-text">' + esc(o.qa_ps) + '</div>' : '');
}
/* 「檢視」模式（?view=1）：沿用異常單自己的版面與分區，但只列重點文字、不能修改 */
var VIEW_ONLY = /[?&]view=1(&|$)/.test(location.search);
function renderViewOnly(){
    if (!D) return;
    var o = D.order || {};
    /* 已結案的單也用同一套簡易畫面（不要一堆反灰的輸入框）；扣款確認與報廢補做因為結案後還要填，
       維持原本的區塊（結案後才填扣款是正常流程）。 */
    var closedMode = !VIEW_ONLY && Number(o.is_closed) === 1;
    if (!VIEW_ONLY && !closedMode) { $('#viewPanel').remove(); return; }
    var fmt = function(v){ return v ? dispDate(v) + ' ' + String(v).substring(11, 16) : ''; };
    var sec = function(icon, title, body){ return body ? '<div class="sec vw-sec"><h4><i class="fa ' + icon + '"></i> ' + title + '</h4><div class="vw-body">' + body + '</div></div>' : ''; };
    var h = '';
    h += sec('fa-file-text-o', '基本資料', headSummaryHtml());
    var causes = (o.cause_ids || []).map(function(id){ return '<div class="hl-text" style="margin-bottom:4px;">' + esc(causePath(id)) + '</div>'; }).join('');
    h += sec('fa-sitemap', '異常原因分類', causes + (o.cause_note ? '<div class="hl-lbl">簡易說明</div><div class="hl-text">' + esc(o.cause_note) + '</div>' : ''));
    var rows = (o.rounds || []).map(function(r){
        var done = r.status === 'Returned';
        if (r.status === 'Voided') return '<div class="hl-kv"><b>' + esc(askDeptName(Number(r.dept_id))) + '</b>未回覆（已決策，徵詢撤銷　' + esc(dispDate(r.voided_at)) + '）</div>';
        return '<div class="hl-kv"><b>' + esc(askDeptName(Number(r.dept_id))) + '</b>' + (done ? '已回覆　' + esc(r.replied_name || '') + '　' + esc(dispDate(r.return_date)) + (r.reply_content ? '：' + esc(r.reply_content) : '') : '等待回覆') + '</div>';
    }).join('');
    h += sec('fa-comments-o', '相關單位意見', rows);
    var dec = '';
    var disp = (o.disp_names || []).join('、') || (Number(o.escalate_gm) ? '轉呈' + GM_LABEL + '裁示' : '');
    dec += '<div class="hl-grid">' + hlKv('處置方式', disp || '待決策')
        + hlKv('決策者', o.decided_name ? o.decided_name + (Number(o.disp_by_deputy) ? '（代）' : '') + '　' + fmt(o.disp_decided_at) : '')
        + hlKv(GM_LABEL + '裁示', (o.gm_names || []).join('、')) + hlKv('裁示人', o.gm_decided_name ? o.gm_decided_name + '　' + fmt(o.gm_decided_at) : '')
        + hlKv('報廢單號', o.scrap_no) + '</div>';
    if (o.disposition_note) dec += '<div class="hl-lbl">處置說明</div><div class="hl-text">' + esc(o.disposition_note) + '</div>';
    if (o.gm_note) dec += '<div class="hl-lbl">裁示說明</div><div class="hl-text">' + esc(o.gm_note) + '</div>';
    h += sec('fa-gavel', '決策', dec);
    if (!closedMode && String(o.deduct_notify_no || '').trim() !== '') {
        var t = o.deduct_totals || {};
        h += sec('fa-calculator', '扣款確認', '<div class="hl-grid">' + hlKv('扣款合計(未稅)', t.total != null ? Number(t.total).toLocaleString() : '')
            + hlKv('通知扣款單號', o.deduct_notify_no) + hlKv('數量', o.deduct_qty) + '</div>');
    }
    $('#formBox > .sec').not(closedMode ? '#secDeduct, #secRemake' : '').hide();
    $('#formBox > #bfBox').hide();
    $('#viewPanel').remove();
    $('#attPanel').after('<div id="viewPanel">' + h + '</div>');
    if (VIEW_ONLY) {
        $('#btnClose2, #btnReopen, #btnAttPick').hide();
        $('#attHint').text('');
        $('#attThumbs').find('button, .att-del').hide();
    }
}
function renderHeadLocked(){
    var $sec = $('#secHead');
    $sec.find('#headLockedBox').remove();
    $sec.children().not('h4').removeClass('hl-hide');
    $sec.find('h4 .saved, h4 #btnSaveHead').show();
    if (!Number(D.head_locked)) return;
    var h = '<div id="headLockedBox"><div class="hl-note"><i class="fa fa-lock"></i> 已送出決策，基本資料已鎖定（僅供檢視）</div>' + headSummaryHtml() + '</div>';
    $sec.children().not('h4').addClass('hl-hide');
    $sec.find('h4 .saved, h4 #btnSaveHead').hide();
    $sec.find('h4').after(h);
}
/* 雙層快速決策的單：不可更改的欄位直接顯示文字，不要灰掉的輸入框（畫面精簡）。
   只加一個純顯示元素＋把原控制項藏起來（值仍在，存檔照舊讀得到）；每次 render 後重做。 */
function textifyLocked(){
    $('.qk-ro').remove();
    $('[data-qk-hid]').show().removeAttr('data-qk-hid');
    // 快速決策的單一律文字化；其他單只對「沒有填寫權限的人」文字化（不要讓他們看一堆反灰的輸入框）
    if (!(D.order && Number(D.order.quick_mode)) && (Number(D.can_edit) === 1 || (D.perms && D.perms.canAdmin))) return;
    $('#formBox .fld').each(function(){
        $(this).find('input, select, textarea').each(function(){
            var $c = $(this), t = ($c.attr('type') || '').toLowerCase();
            if (t === 'checkbox' || t === 'radio' || t === 'hidden' || t === 'button' || t === 'file') return;
            if ($c.attr('data-qk-keep')) return;   // 要維持反灰輸入框外觀的欄位
            if (!($c.prop('disabled') || $c.prop('readonly'))) return;
            if ($c.css('display') === 'none' || !$c.closest('.fld').is(':visible')) return;
            var v = $c.is('select') ? $.trim($c.find('option:selected').text()) : $.trim($c.val());
            if ($c.is('select') && $c.val() === '') v = '';
            $c.attr('data-qk-hid', 1).hide().after('<div class="qk-ro">' + (v !== '' ? esc(v) : '—') + '</div>');
        });
    });
}
/* 待裁決通知管理：看誰收到、誰已讀、誰已決策；可移除個別對象、追加對象、收回全部（權限由後端 quick_notice 判定） */
function loadQuickNotice(){
    var q = D.quick || {};
    $('#qkNotice').hide();
    if (!q.on) return;
    $.post(API, { action:'quick_notice', sub:'get', csrf:CSRF, id:OID }, function(res){
        if (!res || !res.success) return;   // 沒有管理權限就不顯示
        drawQuickNotice(res, true);
    }, 'json');
}
function drawQuickNotice(res, withPeople){
    var us = (res.notice && res.notice.users) || [], done = Number((D.quick || {}).done) === 1, closed = Number(res.done) === 1;
    var h = '';
    us.forEach(function(u){
        var st = u.decided ? '已決策' : (u.removed ? '已收回' : (Number(u.read) ? '已讀' : '未讀'));
        var col = u.decided ? '#DDEBD6' : (u.removed ? '#eee' : (Number(u.read) ? '#F7E0BD' : '#F0A24B'));
        var ly = u.layer === 'l1' ? '第一層' : (u.layer === 'l2' ? '第二層' : '');
        h += '<span style="background:' + col + ';color:#3b2a18;border-radius:12px;padding:2px 10px;font-size:12px;">'
          + esc(u.name) + (ly ? '（' + ly + '）' : '') + '　' + st
          + (!u.decided && !u.removed && !closed ? ' <a href="#" data-qkrm="' + Number(u.id) + '" title="移除這位的通知" style="color:#DD5138;font-weight:bold;">×</a>' : '') + '</span>';
    });
    if (!us.length) h = '<span class="muted-help">目前沒有有效的待裁決通知' + (done ? '（已決策，通知已自動收回）' : '') + '</span>';
    $('#qkNoticeList').html(h);
    if (withPeople) {
        var o = '<option value="">選擇要追加通知的人…</option>';
        (res.people || []).forEach(function(p){ o += '<option value="' + Number(p.id) + '">' + esc(p.label) + '</option>'; });
        $('#qkNoticeAdd').html(o);
    }
    $('#qkNoticeAct').css('display', closed || done ? 'none' : 'flex');
    $('#qkNotice').show();
}
function qkNoticeCall(sub, uids){
    $.post(API, { action:'quick_notice', sub:sub, csrf:CSRF, id:OID, uids:uids }, function(res){
        if (!res || !res.success) { alert((res && res.message) || '操作失敗'); load(); return; }
        drawQuickNotice(res, false);
    }, 'json').fail(function(){ alert('連線失敗，請稍後再試'); });
}
$(document).on('click', '#qkNoticeList [data-qkrm]', function(e){
    e.preventDefault();
    if (confirm('確定移除這位的待裁決通知？對方的通知會立即消失。')) qkNoticeCall('remove', [$(this).attr('data-qkrm')]);
});
$(document).on('click', '#qkNoticeAddBtn', function(){
    var v = $('#qkNoticeAdd').val();
    if (!v) { alert('請先選擇要追加通知的人'); return; }
    qkNoticeCall('add', [v]); $('#qkNoticeAdd').val('');
});
$(document).on('click', '#qkNoticeRecallBtn', function(){
    if (confirm('確定收回全部待裁決通知？所有人的通知會立即消失（可再用「追加通知」補發）。')) qkNoticeCall('recall', []);
});
$(document).on('click', '#quickBtns [data-qact]', function(){
    var act = $(this).attr('data-qact'), name = $.trim($(this).text());
    var qq = D.quick || {};
    if ((act !== 'grant') && Number(qq.cause_required) === 1 && Number(qq.has_cause) !== 1) {
        alert('報工開立的單，請先在下方「異常原因分類」選擇分類，再做決策。');
        var sc = document.getElementById('secCause'); if (sc) sc.scrollIntoView({ block:'center' });
        return;
    }
    if (!confirm('確定要「' + name + '」？送出後會通知相關人員，且無法由您自行撤回。')) return;
    var $b = $('#quickBtns button').prop('disabled', true);
    $.post(API, { action:'quick_decide', csrf:CSRF, id:OID, act:act, note:$('#quickNote').val() }, function(res){
        if (!res || !res.success) { $b.prop('disabled', false); alert((res && res.message) || '操作失敗'); load(); return; }
        $('#quickNote').val(''); load();
    }, 'json').fail(function(){ $b.prop('disabled', false); alert('連線失敗，請稍後再試'); });
});

function render(){
    var o = D.order, p = D.perms, canEdit = D.can_edit && !o.is_closed && !Number(D.head_locked);
    // 自動開立（報工NG累積）的單，責任單位只有異常單管理員可以改——RESP_LOCKED 要在 renderRespChips()
    // 之前就設好，drawResp() 才會照這個值決定要不要出現「×」移除鈕。
    var isAuto = !!Number(o.auto_opened);
    RESP_LOCKED = isAuto && !p.canAdmin && !Number(o.vendor_pending);   // 廠商待補的單要讓品管能補填
    $('#noTag').text(o.abnormal_order_no || '');
    $('#asTag').remove();
    if (Number(o.is_as) === 1) $('#noTag').after(' <span id="asTag" class="st" style="background:#F0A24B;color:#3b2203;font-weight:bold;" title="AS 認證製程：' + esc(o.as_name || '') + '">AS</span>');
    document.title = '品質異常處理單 ' + (o.abnormal_order_no || '');

    var st = o.status || { code:'', label:'' };
    $('#stBox').html('<span class="st st-' + st.code + '">' + esc(st.label) + '</span>'
        + (st.decider ? ' <span class="st" style="background:#fff;border:1px solid var(--amber-d);color:var(--amber-d);">決策者：' + esc(st.decider.label) + '</span>' : '')
        + (o.final && o.final.names.length ? ' <span class="st">最終處置：' + esc(o.final.names.join('、'))
            + (o.final.from === 'gm' ? '（' + esc(GM_LABEL) + '裁示）' : '（主管處置）') + '</span>' : ''));
    $('#scrapBox').html(o.scrap_no ? '<span class="st" style="background:var(--coral);color:#fff;">報廢單號 ' + esc(o.scrap_no) + '</span>' : '');
    $('#btnClose2').toggle(!o.is_closed);
    $('#btnReopen').toggle(!!o.is_closed && !!p.canAdmin);

    // ① 表頭：類別（必填；含停用的也要列出來，否則舊單指到停用類別時下拉會變空白）
    (function(){
        var cats = D.cats || [], cur = Number(o.cat_id || 0);
        var h = '<option value="">請選擇…</option>';
        cats.forEach(function(c){
            if (!Number(c.is_active) && Number(c.cat_id) !== cur) return;   // 停用的只留「目前這一張正在用」的那個
            h += '<option value="' + c.cat_id + '"' + (Number(c.cat_id) === cur ? ' selected' : '') + '>'
               + esc(c.name) + (c.suffix ? '（單號後綴 ' + esc(c.suffix) + '）' : '')
               + (Number(c.is_active) ? '' : '（已停用）') + '</option>';
        });
        $('#f_cat').html(h).val(cur ? String(cur) : '');
        var cr = cats.filter(function(c){ return Number(c.cat_id) === cur; })[0];
        $('#catHint').text(cr && cr.suffix ? '（本類單號後綴：' + cr.suffix + '）' : '');
        $('#catErr').toggle(!cur && canEdit).text(cur ? '' : '這張單還沒有類別，請選一個（清單是依類別分開顯示的）');
    })();
    $('#f_client_id').val(o.client_id || '');
    $('#f_fill_date').val(o.fill_date || '');
    $('#f_occ_date').val(o.occurrence_date || '');
    $('#f_client').val(o.client_name || '');
    $('#f_part').val(o.part_no || '');
    $('#f_bom').val(o.bom_no || '');
    if (/^[A-Za-z0-9\-]{3,40}$/.test(o.bom_no || '')) {
        $('#bomLink').attr('href', '../pm/OreadyReply_ForPm_BaseOfTime.php?bom_only=' + encodeURIComponent(o.bom_no)).show();
    } else { $('#bomLink').hide().attr('href', '#'); }
    // 開單人員（編輯與結案後都顯示）；線上檢驗自動開立的單＝那張檢驗單的檢驗人員
    $('#openerName').text(o.created_name || ('#' + (o.created_by || '')));
    $('#openerSrc').text(Number(o.src_qc_form_id) ? '（線上檢驗自動開立・檢驗人員）' : (Number(o.auto_opened) ? '（系統自動開立）' : ''));
    $('#partLink').toggle(!!(o.part_d_id || o.part_no)).data({ pk: o.part_d_id || '', no: o.part_no || '' });
    // 客戶由來源綁定：綁了製令或客退單就唯讀（同一個料號文字在料號主檔常分屬不同客戶，手打一定會歪）
    var bound = Number(o.client_bound) === 1;
    // 料號跟客戶一樣：綁了來源就由來源決定並鎖起來（使用者要求）
    $('#f_part').prop('readonly', bound);
    $('#partSrc').text(bound ? ('（由' + (o.ir_id ? '客退單' : '製令') + '自動綁定'
        + (o.part_d_id ? '：主檔 #' + o.part_d_id : '') + '）') : '（未綁來源，可自行填寫）');
    $('#clientSrc').text(bound ? ('（由' + (o.ir_id ? '客退單' : '製令') + '自動綁定'
        + (o.client_id ? '：' + o.client_id : '') + '，要改請改上面的來源單號）') : '（未綁來源，可自行填寫）');
    $('#f_ir').val(o.ir_no || '');
    if (Number(o.ir_missing)) {
        $('#irErr').show().text('這張客退單（' + (o.ir_no || '') + '）在退貨單資料裡已經找不到了'
            + '——ERP 重新匯入會換一組編號，請重新從清單選一次，客戶與料號才帶得回來。');
    }
    $('#f_ir_id').val(o.ir_id || '');
    BOM_OK = !!(o.bom_no || '');          // 存在資料庫裡的一定是綁定過的
    $('#bomErr,#irErr').hide();
    $('#f_batch').val(o.batch_qty == null ? '' : o.batch_qty);
    $('#f_insp').val(o.insp_qty == null ? '' : o.insp_qty);
    $('#f_ng').val(o.ng_qty == null ? '' : o.ng_qty);
    calcRate();
    refreshSampleHint(false);
    $('#f_proc_no').val(o.resp_process_no || '');
    $('#f_proc').val(o.resp_process_name || '');
    $('#f_vendor_id').val(o.responsible_vendor_id || '');
    $('#f_vendor').val(o.resp_vendor_name || '');
    $('#vendorNote').html(Number(o.resp_is_internal) === 1
        ? '<span style="color:var(--amber-d);"><i class="fa fa-home"></i> '
          + (o.responsible_vendor_id ? '廠內加工廠商' : '廠內自製（該製程站未登記廠商）') + ' — 可再指定部門與人員</span>' : '');
    $('#respPeopleBox').toggle(Number(o.resp_is_internal) === 1);
    renderRespChips();
    $('#f_decider').val(o.decider_cfg_id || '');
    loadDeciderUsers(o.decider_user_id || '');
    $('#f_phe').val(o.abnormal_phenomenon || '');
    // 自動開立的底稿說明＋品管確認說明（2026-09-24 使用者拍板）
    if (o.auto_phenomenon_base) {
        $('#qcBaseNote').show().text('系統自動填入「' + o.auto_phenomenon_base + '」，可在後面補充說明，但這段文字不可整段移除。');
    } else {
        $('#qcBaseNote').hide().text('');
    }
    var qcReviewShow = isAuto && !o.is_closed;
    $('#qcReviewBox').toggle(qcReviewShow);
    if (qcReviewShow) {
        var qs = o.signs && o.signs.qcreview ? o.signs.qcreview : {};
        if (qs.user_id) {
            $('#qcReviewWho').text('已由 ' + (qs.name || '') + '　' + dispDate(qs.at) + ' 確認');
            $('#btnQcReviewDone').hide();
            $('#btnQcReviewClear').toggle(!!p.canAdmin);
        } else {
            $('#qcReviewWho').text('（尚未確認，送決策前必須先完成）');
            $('#btnQcReviewDone').toggle(!!p.canQcNotify);
            $('#btnQcReviewClear').hide();
        }
        if (!p.canQcNotify && !qs.user_id) {
            $('#qcReviewWho').text('（尚未確認——您不在品管通知名單內，請聯絡管理員設定，或由管理員代為完成）');
        }
    }
    $('#f_detail').val(o.defect_detail || '');
    $('#f_qaps').val(o.qa_ps || '');
    // 量測尺寸與實測值：列數不再寫死 3（2026-10-06，使用者要求「由檢驗紀錄帶入」不限筆數）——
    // 紙本預設仍是 3 列可手填，筆數多於 3 時（多半是帶入自線上檢驗）就照實際筆數畫出來。
    // 線上檢驗自動開立的單只列實際帶入的尺寸（不再補預設空白列 A、B 造成編號混亂）；人工單維持至少 3 列
    mtRenderRows(Number(o.src_qc_form_id) && (o.measures || []).length ? (o.measures || []).length : Math.max(3, (o.measures || []).length));
    (o.measures || []).forEach(function(m){
        var r = m.seq - 1;
        var $mtr = $('#mtb tbody tr').eq(r);
        $mtr.attr({ 'data-lo': m.lim_lo != null ? m.lim_lo : '', 'data-hi': m.lim_hi != null ? m.lim_hi : '' });
        if (m.spec) mtApplySpecUI($mtr, m.spec);
        $('.m-code[data-r="' + r + '"]').val(m.dim_code || '');
        $('.m-dim[data-r="' + r + '"]').val(m.dim_name || '');
        (m.vals || []).forEach(function(v, i){ $('.m-val[data-r="' + r + '"][data-i="' + i + '"]').val(v); });
    });
    mtSuggestCodes();
    mtMarkNg();
    markThumbsLoad();
    // 「由檢驗紀錄帶入」只給線上檢驗NG自動開立的單（src_qc_form_id 有值）使用
    $('#btnQcMeasurePick').toggle(!!Number(o.src_qc_form_id) && canEdit);
    // 補資料模式（業務日期在 N 天以前）
    var bf = Number(o.is_backfill) === 1;
    $('#bfBox').toggle(bf).html(!bf ? '' :
        ('<b><i class="fa fa-clock-o"></i> 這是補資料</b>：填寫日期 ' + dispDate(o.fill_date)
         + ' 已超過 ' + o.backfill_days + ' 天，'
         + (p.canBackfill ? '可以在下方「補登簽章」逐格指定當時是誰簽的、蓋哪一天；相關單位意見也改成直接補登（不發通知）。'
                          : '只有「異常單管理員」可以補登簽章與補登單位意見。')));
    /* 自動開立、但不算真正補資料的單（業務日期就是今天），也開放管理員在這張表代填代簽——
       2026-09-24 使用者拍板；差別是**不合併相關單位意見**（那一段仍走下面 ③ 正常的逐輪徵詢，
       自動開立不預設勾選任何部門），且改動時要先用操作確認密碼解鎖（見 qabEnsureUnlock）。 */
    var adminFillMode = !!p.canBackfill && !o.is_closed && (bf || isAuto);
    QAB_SIGN_MERGE_ASK = bf;   // 只有真正補資料才把「相關單位意見」併進這張表
    $('#secSign').toggle(adminFillMode);
    if (adminFillMode) renderSignTable();

    renderBoms();
    renderProcPick();

    /* 承辦簽章（紙本「異常現象」右邊那一格）——畫面上原本沒有入口，等於永遠簽不了 */
    $('#ownerWho').text(o.owner_sign_name
        ? (o.owner_sign_name + '　' + dispDate(o.owner_sign_at))
        : '（未簽）');
    $('#btnOwnerSign').toggle(canEdit && !o.owner_sign_at).prop('disabled', false);
    $('#btnOwnerClear').toggle(canEdit && !!o.owner_sign_at);

    // 品管通知名單成員：一般編輯權限之外，仍可在自動開立、未結案的單上補充異常現象說明
    var qcNoteEdit = isAuto && !o.is_closed && !!p.canQcNotify;
    $('#secHead').toggleClass('locked', !canEdit && !qcNoteEdit);
    $('#secHead input,#secHead textarea,#secHead select').prop('disabled', !canEdit);
    if (qcNoteEdit) $('#f_phe').prop('disabled', false);
    /* 整區沒有 canEdit 時（.locked 拿掉了）鎖定欄位改靠上面新增的 :disabled 樣式單獨變灰，
       不然這裡完全不鎖住的話，使用者會看不出「只有異常現象這一格能填、其他都還是鎖住的」。
       f_phe 額外套一個提示樣式，區分「能填」跟「一般唯讀」。 */
    $('#f_phe').toggleClass('qc-editable', qcNoteEdit && !canEdit);
    $('#btnSaveHead').toggle(canEdit || qcNoteEdit);

    /* 自動開立（報工NG累積）的單，幾個欄位一律鎖定——2026-09-24 使用者拍板：
       ①製令編號：任何人都不可改（連管理員也不行）②責任單位（製程／廠商／部門人員）：只有異常單
       管理員可以改（RESP_LOCKED 已在本函式開頭設好，drawResp() 也讀同一個值）③批量／檢驗數／
       不良數：任何人都不可改（是報工累積直接算出來的）。
       後端 QaAbnormal_API.php 的 save_head 同規則再擋一次（鐵律8），這裡只是讓畫面看得出來、
       不用送出才知道存不進去。 */
    $('#f_bom').prop('disabled', $('#f_bom').prop('disabled') || isAuto);
    $('#f_batch,#f_insp,#f_ng').prop('disabled', function(i, v){ return v || isAuto; });
    $('#f_proc,#f_proc_pick,#f_vendor').prop('disabled', function(i, v){ return v || RESP_LOCKED; });
    $('#f_resp_dept,#f_resp_user').prop('disabled', function(i, v){ return v || RESP_LOCKED; });
    $('#btnAddResp').toggle(canEdit && !RESP_LOCKED);
    $('#bomFixedNote').remove();
    if (isAuto) {
        $('#f_bom').closest('.fld').append(
            '<div id="bomFixedNote" class="muted-help" style="margin-top:2px;">（自動開立時鎖定，不可修改）</div>');
    }
    $('#respFixedNote').remove();
    if (isAuto) {
        $('#f_vendor').closest('.fld').parent().append('<div id="respFixedNote" class="muted-help" style="margin-top:2px;">'
            + (p.canAdmin ? '（自動開立時已帶入製令該站的製程與廠商，異常單管理員仍可修改）'
                          : '（自動開立時已帶入製令該站的製程與廠商並鎖定，只有異常單管理員可以修改）')
            + '</div>');
    }
    $('#batchFixedNote').remove();
    if (isAuto) {
        $('#f_ng').closest('.fld').append(
            '<div id="batchFixedNote" class="muted-help" style="margin-top:2px;">（自動＝報工累積的良品＋NG／不良數＝NG總數，鎖定不可修改）</div>');
    }
    /* 類別決定的綁定規則一定要在上面那些鎖定邏輯**之後**才套用——
       客戶那一格在「要綁客戶」的類別下必須可以輸入，寫在前面會被 readonly 蓋回去。 */
    applyCatBinds();
    renderHeadLocked();

    // ② 原因分類
    CAUSE_SEL = (o.cause_ids || []).slice();
    CAUSE_CAN_EDIT = (canEdit || (p.canDecide && !o.is_closed) || (Number(D.can_cause_extra) === 1)
        || !!(D.quick && D.quick.on && !Number(D.quick.done) && D.quick.can && D.quick.can.decide));   // 第一層／第二層決策前要能填原因分類
    $('#btnPickCause').toggle(CAUSE_CAN_EDIT && (D.causes || []).length > 0);
    $('#f_cause_note').val(o.cause_note || '').prop('readonly', !CAUSE_CAN_EDIT);
    causeNoteCnt();
    renderCauseChips();
    $('#btnSaveCause').toggle(!o.is_closed && (D.can_edit || p.canDecide || Number(D.can_cause_extra) === 1));

    // ③ 相關單位意見
    renderRounds();

    // 已拆分／子單來源提示：這張是原始單、已經拆成好幾張子單了，或這張本身就是拆分出來的子單——
    // 兩種情況都不需要（也不該再）顯示決策區塊，改用這個提示區塊取代
    var isSplitParent = !!(o.split_children && o.split_children.length);
    var isSplitChild = !!o.split_parent;
    $('#secSplitInfo').toggle(isSplitParent || isSplitChild);
    if (isSplitParent) {
        var rows = o.split_children.map(function(c){
            return '<li><a href="?id=' + c.id + '" target="_blank">' + esc(c.no) + '</a>　'
                 + esc(c.name) + ' ' + c.ng_qty + ' pcs'
                 + (c.is_scrap && c.scrap_no ? '　報廢單號 ' + esc(c.scrap_no) : '')
                 + (c.deduct_qty != null ? '　其中 ' + c.deduct_qty + ' pcs 需扣款' : '') + '</li>';
        }).join('');
        $('#splitInfoBody').html('<b><i class="fa fa-random"></i> 這張單已經依決策拆分為 ' + o.split_children.length + ' 張子單</b>'
            + '（原始的異常現象、原因分類、相關單位意見都留在這張單上，決策與後續結案各自在子單完成）：'
            + '<ul style="margin:6px 0 0 18px;">' + rows + '</ul>');
    } else if (isSplitChild) {
        $('#splitInfoBody').html('<b><i class="fa fa-random"></i> 這張單是分割單</b>，源自 '
            + '<a href="?id=' + o.split_parent.id + '" target="_blank">' + esc(o.split_parent.no) + '</a>'
            + '——異常現象、原因分類、相關單位意見請看原始單；這張單只承擔「' + (o.disp_names.concat(o.gm_names).join('、') || '（決策）')
            + '　' + o.ng_qty + ' pcs」這一份處置的結案與扣款。');
    }
    $('#secDisp,#secGm').toggle(!isSplitParent && !isSplitChild);

    // ④ 決策
    $('#f_escalate_gm').prop('checked', Number(o.escalate_gm) === 1);
    $('.dchk').prop('checked', false);
    (o.disp_ids || []).forEach(function(id){ $('.dchk[value="' + id + '"]').prop('checked', true); });
    syncOptStyle();
    $('#f_disp_note').val(o.disposition_note || '');
    var canDisp = p.canDecide && !o.is_closed && Number(D.can_change_decision) !== 0;
    $('#f_escalate_gm,#dispOpts input,.dec-qty,.dec-ded,#f_disp_note').prop('disabled', !canDisp);
    var escalating = Number(o.escalate_gm) === 1;
    $('#dispOptsWrap').toggle(!escalating);
    renderQuickBox();
    setTimeout(function(){ applyConcise(); textifyLocked(); }, 0);
    $('#dispNoPerm').toggle((!p.canDecide && !(D.quick && D.quick.on)) || (p.canDecide && !o.is_closed && Number(D.can_change_decision) === 0)).text(Number(D.can_change_decision) === 0 ? '這張單已經有人做過決策，只有當初決策的人、指定決策者或他們的單位主管可以修改。' : '您不在可決策的名單內（由管理員在清單頁「設定 → 決策者」指定部門與職稱）。');
    $('#dispWho').text(o.decided_name ? ('決策：' + o.decided_name + '　' + dispDate(o.disp_decided_at)) : '');
    $('#dispWithdrawBox').toggle(Number(D.can_withdraw) === 1);
    // 不能決策的人：沒勾的選項不必看到，只留已選的結果（直接看文字，不要一排反灰的選項）
    $('#dispOpts label').each(function(){ var on = $(this).find('input').prop('checked'); $(this).toggle(canDisp || on); });
    refreshDecQty('disp');

    // ⑤ 最終裁示：主管勾了「整批轉呈○○裁示」，或已經有裁示紀錄的舊單，才出現——
    // 沒勾的話這區跟這張單無關，一直顯示會讓人誤以為每張單都要填這裡。
    var gmVisible = escalating || !!(o.gm_ids && o.gm_ids.length) || !!o.gm_decided_at;
    $('#secGm').toggle(gmVisible && !isSplitParent && !isSplitChild);

    $('.gchk').prop('checked', false);
    (o.gm_ids || []).forEach(function(id){ $('.gchk[value="' + id + '"]').prop('checked', true); });
    $('#g_deduct').prop('checked', Number(o.gm_deduct) === 1);
    syncOptStyle();
    $('#f_gm_note').val(o.gm_note || '');
    $('#f_capa').val(o.capa_order_no || '');
    var canGm = p.canGm && !o.is_closed;
    $('#gmOpts input,.dec-qty,.dec-ded,#f_gm_note,#f_capa').prop('disabled', !canGm);
    refreshDecQty('gm');
    var gp = o.gm_person || D.gm_person || {};
    /* 誰可以做最終裁示：管理員指定了部門時是「該部門（含下轄）職級不低於門檻的主管，任一位皆可」，
       沒指定時仍是全站「組織角色綁定 → 最高核准人員」（總經理）。兩種都把「現在實際上是誰」列出來——
       只印一個職稱看不出到底誰要處理（與決策者那一格同一個判斷）。 */
    var gpPool = (gp.pool || []).map(function(x){ return x.name + (x.position_name ? '（' + x.position_name + '）' : ''); });
    $('#gmWho2').html(!gp.bound
        ? ('<span style="color:var(--coral);">'
           + (gp.mode === 'dept'
               ? ('設定的裁示部門目前查不到符合職級門檻的在職主管，所以現在沒有人可以做最終裁示（請到清單頁「設定 → 其他設定 → 最終裁示者」確認）。')
               : ('全站的「組織角色綁定 → 最高核准人員」還沒設定，所以現在沒有人可以做最終裁示。'))
           + '</span>')
        : (esc(GM_LABEL) + '：<b>' + esc(gp.name || '') + '</b>'
           + (gp.is_delegated ? '（' + esc(gp.base_name || '') + ' 目前不在，由代理人簽，圖章會加「代」字）' : '')
           + (gp.mode === 'dept'
               ? ('　<span class="muted-help">' + (gpPool.length > 1
                     ? ('這個範圍內的主管任何一位都可以裁示與簽章：' + esc(gpPool.join('、')))
                     : '由管理員在「設定 → 其他設定 → 最終裁示者」指定的部門與職級門檻決定')
                  + '</span>')
               : '　<span class="muted-help">取自全站統一的「組織角色綁定 → 最高核准人員」，要換人請到那一頁改。</span>')));
    $('#gmNoPerm').toggle(!p.canGm).text('您不是' + GM_LABEL
        + '（可裁示的人由管理員在「設定 → 其他設定 → 最終裁示者」指定的部門與職級門檻決定；未指定時為組織角色綁定的最高核准人員）。');
    $('#gmWho').text(o.gm_name ? ('裁示：' + o.gm_name + '　' + dispDate(o.gm_decided_at)) : '');

    // ⑥ 扣款
    DEDUCT_ROWS = (o.deducts || []).map(function(r){ return $.extend({}, r); });
    if (DEDUCT_BASE === null) { DEDUCT_BASE = {}; DEDUCT_ROWS.forEach(function(r){ DEDUCT_BASE[r.id] = { inc: Number(r.included) ? 1 : 0, amt: parseFloat(r.amount) }; }); }
    $('#f_rate').val(o.surcharge_rate == null ? (D.rate_default || 1) : o.surcharge_rate);
    $('#rateHint').text('目前預設：' + (D.rate_default || 1));
    UNIT_MANUAL = Number(o.deduct_unit_manual) === 1;   // 只認「人工填過」的記號，不再比對數值（儲存後重畫不會把自動值誤判成人工）
    $('#f_dqty').val(o.deduct_qty == null || o.deduct_qty === '' ? '' : String(Number(o.deduct_qty)));   // 21.000 → 21（小數點後全是 0 就不顯示）
    setUnitVal(o.deduct_unit_amt == null ? '' : o.deduct_unit_amt);
    $('#f_dexec').val(o.deduct_pm_name ? (o.deduct_pm_name + '　' + dispDate(o.deduct_pm_at)) : (o.deduct_exec || ''));
    $('#f_dnotify').val(o.deduct_notify_no || '');
    renderDeduct();
    renderRemake();
    // 扣款確認：只有「決策＝報廢」或裁示勾了扣款才出現，而且只給能填／能核准扣款的人看（其他人不需要看到）
    var needDeduct = Number(o.gm_deduct) === 1 || !!(o.final && o.final.is_scrap);
    $('#secDeduct').toggle(needDeduct && !!(p.canDeductFill || p.canDeductApprove || p.canAdmin));
}

/* ───────── 報廢後業務回填：補做／不補（2026-11-05）───────── */
function renderRemake(){
    var r = D.remake, $s = $('#secRemake');
    if (!r) { $s.hide(); return; }
    $s.show();
    var h = '', atTxt = r.at ? (dispDate(String(r.at).substr(0, 10)) + ' ' + String(r.at).substr(11, 5)) : '';
    $('#rmSub').text(r.status === 'pending' ? '尚待業務回覆' : r.label);
    if (r.status === 'pending') $('#rmSub').css({background:'#DD5138', color:'#fff', padding:'2px 8px', borderRadius:'10px', fontWeight:'600', marginLeft:'8px'});
    else $('#rmSub').removeAttr('style');
    var edit = RM_EDIT && r.can_edit;
    if (r.status === 'pending' || edit) {
        if (edit) {
            h += '<div class="note-box">修改業務回覆（報廢 <b>' + r.scrap_qty + ' PCS</b>）。'
               + (r.status === 'remake' ? '已建立的補做訂單尚未轉生管時，數量與備註會一併更新；改成「不補」請先到訂單追蹤刪除該補做訂單。' : '改成「補做」會自動建立補做訂單。')
               + '修改後會再通知原訂單的設計出圖。</div>';
        } else {
            h += '<div class="note-box">本單已判定報廢 <b>' + r.scrap_qty + ' PCS</b>。請被通知的業務人員回填<b>需要補做幾 PCS，或不補</b>。'
               + '被通知：' + esc((r.notify_names || []).join('、') || '—') + '（其中一人回覆即可，其他人的通知會自動取消）。</div>';
            if (!r.can_respond) { h += '<div class="muted-help">您不在被通知的業務人員名單內，這一段由業務人員回填。</div>'; $('#rmBody').html(h); return; }
        }
        h += '<div class="fgrid">'
           + '<div class="fld"><label>回填</label><div><label style="margin-right:14px;"><input type="radio" name="rmMode" value="remake"> 補做</label>'
           + '<label><input type="radio" name="rmMode" value="skip"> 不補</label></div></div>'
           + '<div class="fld rm-q"><label>補做數量 (PCS)</label><input type="number" min="1" step="1" id="rmQty" value="' + (edit && r.remake_qty ? r.remake_qty : r.scrap_qty) + '"></div>'
           + '<div class="fld" style="grid-column:1/-1;"><label>備註（選填）</label><textarea id="rmNote" rows="2" maxlength="1000" placeholder="例如：客戶同意不補／數量改由下一批一併補足">' + esc(edit ? (r.note || '') : '') + '</textarea></div>';
        if (edit && r.status === 'remake') {
            // 補做訂單已建立：只改數量與備註，不需要料號／製程／交貨日
        } else if (r.src_order_id) {
            h += '<div class="fld rm-q" style="grid-column:1/-1;"><div class="muted-help">會沿用原訂單 <b>' + esc(r.src_oo) + '</b> 的訂單編號與所有資料（製程、客戶單號…），<b>單價自動 0</b>。交貨日期預設同原訂單，需要改再填：</div>'
               + '<input type="date" id="rmDelivery" style="max-width:170px;"></div>';
        } else {
            var pf = r.prefill || {};
            h += '<div class="fld rm-q" style="grid-column:1/-1;border:1px dashed var(--coral);border-radius:4px;padding:8px;">'
               + '<div class="muted-help" style="color:var(--coral);margin-bottom:6px;"><b>無法判定原訂單</b>（' + esc(r.src_why || '') + '）→ 訂單編號將顯示 <b>NA</b>，單價自動 0。請填寫完整才能建立訂單：</div>'
               + '<div class="fgrid"><div class="fld"><label>料號 <span style="color:var(--coral);">*</span>（打字搜尋後點選）</label>'
               + '<input type="text" id="rmPart" autocomplete="off" value="' + esc(pf.part_no ? (pf.part_no + '　' + (pf.client || '')) : '') + '"><input type="hidden" id="rmPartId" value="' + (pf.d_id || '') + '">'
               + '<div id="rmPartList" style="max-height:140px;overflow:auto;"></div></div>'
               + '<div class="fld"><label>製程 <span style="color:var(--coral);">*</span></label><input type="text" id="rmProc" maxlength="255" placeholder="例如：全製 / 齒研"></div>'
               + '<div class="fld"><label>交貨日期 <span style="color:var(--coral);">*</span></label><input type="date" id="rmDelivery"></div></div></div>';
        }
        h += '</div><div id="rmErr" style="color:var(--coral);font-size:12px;min-height:16px;"></div>'
           + '<button class="btn btn-warm btn-sm" id="btnRemakeGo"><i class="fa fa-check"></i> ' + (edit ? '儲存修改' : '送出回覆') + '</button>'
           + (edit ? ' <button class="btn btn-sm" id="btnRemakeCancel">取消</button>' : '');
        $('#rmBody').html(h);
        if (edit) $('input[name=rmMode][value=' + r.status + ']').prop('checked', true);
        $('#rmBody .rm-q').toggle(edit && r.status === 'remake');   // 新回覆：尚未選擇「補做／不補」前不預選、不顯示補做欄位
        return;
    }
    // 已回覆
    h += '<div><span class="st" style="background:' + (r.status === 'remake' ? '#F0A24B' : '#8C5A2B') + ';color:' + (r.status === 'remake' ? '#3b2203' : '#fff') + ';">' + esc(r.label) + '</span>'
       + '　業務：' + esc(r.who || '') + '　' + esc(atTxt) + '</div>';
    if (r.note) h += '<div style="margin-top:4px;">備註：' + esc(r.note) + '</div>';
    if (r.status === 'remake') h += '<div class="muted-help" style="margin-top:4px;">已在訂單追蹤建立補做訂單（訂單編號 <b>' + esc(r.new_oo || 'NA') + '</b>，單價 0）。</div>';
    if (r.cancel_reason) h += '<div style="margin-top:4px;color:var(--coral);">補做訂單已被刪除（' + esc(r.cancel_who || '') + '　' + esc(r.cancel_at || '') + '）：' + esc(r.cancel_reason) + ' → 改為「報廢不補」</div>';
    if (r.can_edit) h += '<div style="margin-top:8px;"><button class="btn btn-sm" id="btnRemakeEdit"><i class="fa fa-pencil"></i> 修改回覆</button></div>';
    $('#rmBody').html(h);
}
var RM_EDIT = false;
$(document).on('click', '#btnRemakeEdit', function(){ RM_EDIT = true; renderRemake(); });
$(document).on('click', '#btnRemakeCancel', function(){ RM_EDIT = false; renderRemake(); });
$(document).on('change', 'input[name=rmMode]', function(){ $('#rmBody .rm-q').toggle($('input[name=rmMode]:checked').val() === 'remake'); });
(function(){
    var tmr = null;
    $(document).on('input', '#rmPart', function(){
        $('#rmPartId').val('');
        var kw = $.trim($(this).val());
        clearTimeout(tmr);
        if (!kw) { $('#rmPartList').empty(); return; }
        tmr = setTimeout(function(){
            $.get(API, { action:'remake_part_search', kw:kw }, function(res){
                $('#rmPartList').html(((res && res.rows) || []).map(function(p){
                    return '<div class="rm-pick" data-id="' + p.d_id + '" data-t="' + esc(p.part_no + '　' + (p.client || '')) + '" style="padding:3px 6px;cursor:pointer;border-bottom:1px solid var(--line);">'
                         + esc(p.part_no) + '　<span class="muted-help">' + esc(p.client || '（未綁客戶）') + '</span></div>';
                }).join('') || '<div class="muted-help">查無料號</div>');
            }, 'json');
        }, 250);
    });
    $(document).on('click', '.rm-pick', function(){ $('#rmPart').val($(this).data('t')); $('#rmPartId').val($(this).data('id')); $('#rmPartList').empty(); });
})();
$(document).on('click', '#btnRemakeGo', function(){
    var mode = $('input[name=rmMode]:checked').val(), r = D.remake || {};
    var isEdit = RM_EDIT && r.can_edit;
    var data = { action:isEdit ? 'remake_update' : 'remake_respond', csrf:CSRF, id:OID, mode:mode, note:$('#rmNote').val() };
    var msg = '';
    if (!mode) msg = '請先選擇「補做」或「不補」';
    if (mode === 'remake') {
        data.qty = $.trim($('#rmQty').val());
        if (!/^[1-9]\d*$/.test(data.qty)) msg = '補做數量請填大於 0 的整數';
        data.delivery = $('#rmDelivery').val() || '';
        if (!r.src_order_id && !(isEdit && r.status === 'remake')) {
            data.part_d_id = $('#rmPartId').val(); data.process = $.trim($('#rmProc').val());
            if (!msg && !data.part_d_id) msg = '請從清單點選料號（無法判定原訂單，必填）';
            if (!msg && !data.process) msg = '請填寫製程（無法判定原訂單，必填）';
            if (!msg && !data.delivery) msg = '請填寫交貨日期（無法判定原訂單，必填）';
        }
    }
    $('#rmErr').text(msg);
    if (msg) return;
    var over = mode === 'remake' && (+data.qty) > (+r.scrap_qty);
    var ask = mode === 'remake'
        ? (over ? ('⚠ 補做數量 ' + data.qty + ' PCS 超過本單報廢數量 ' + r.scrap_qty + ' PCS（多 ' + (data.qty - r.scrap_qty) + ' PCS）。\n\n') : '')
          + (isEdit ? ('確定將補做數量改為 ' + data.qty + ' PCS？') : ('確定要補做 ' + data.qty + ' PCS？按下後會自動在訂單追蹤建立一張訂單（單價 0）。'))
        : (isEdit ? '確定改為「不補」？' : '確定不補？');
    if (!confirm(ask)) return;
    var $b = $(this).prop('disabled', true);
    $.post(API, data, function(res){
        $b.prop('disabled', false);
        if (!res || !res.success) { $('#rmErr').text((res && res.message) || '送出失敗'); return; }
        toast(isEdit ? '已修改回覆' : (mode === 'remake' ? '已回覆並建立補做訂單' : '已回覆：不補'));
        RM_EDIT = false;
        load();
    }, 'json').fail(function(){ $b.prop('disabled', false); $('#rmErr').text('連線失敗，請稍後再試'); });
});

/* ───────── 自動存檔（使用者要求：輸入完就存，不要存檔鈕，免得忘記按） ─────────
   同一個區塊連續改很多欄時只送最後一次；存好在該區塊標題右邊標「已自動儲存 hh:mm:ss」。 */
var AS_TIMER = {};
function autoSave(key, fn, ms){
    clearTimeout(AS_TIMER[key]);
    AS_TIMER[key] = setTimeout(fn, ms === undefined ? 700 : ms);
}
function savedAt(sel){
    var t = new Date();
    $(sel).text('已自動儲存 ' + ('0' + t.getHours()).slice(-2) + ':' + ('0' + t.getMinutes()).slice(-2) + ':' + ('0' + t.getSeconds()).slice(-2));
}

/* ───────── 製令：可綁多張（退貨的是組合件時底下好幾張） ───────── */
function renderBoms(){
    var o = D.order, canEdit = D.can_edit && !o.is_closed;
    var main = (o.bom_no || '').trim();
    var extra = (o.bom_list || []).filter(function(b){ return b !== main; });
    var h = '';
    if (main) h += '<span class="bom-chip"><b>主</b> ' + esc(main) + '</span>';
    extra.forEach(function(b){
        h += '<span class="bom-chip">' + esc(b)
           + (canEdit ? ('<span class="x" data-bomdel="' + esc(b) + '" title="解除綁定">&times;</span>') : '') + '</span>';
    });
    if (!h) h = '<span class="muted-help">尚未綁定任何製令</span>';
    $('#bomChips').html(h);
    $('#bomMoreBox').toggle(!!main || extra.length > 0 || canEdit);
    $('#btnBomPick,#bomKw').prop('disabled', !canEdit);
}
function bindBoms(list){
    post('bom_bind', { id:OID, boms:JSON.stringify(list) }, function(){ toast('製令綁定已更新'); savedAt('#savedHead'); });
}
$('#btnBomPick').on('click', function(){
    var $box = $('#bomCandBox');
    $box.show().html('<span class="muted-help">查詢中…</span>');
    $.get(API, { action:'bom_candidates', id:OID, kw:$('#bomKw').val() }, function(res){
        var rows = (res && res.rows) || [];
        if (!rows.length) { $box.html('<span class="muted-help">查不到相關製令（可以改用上面的關鍵字搜尋）</span>'); return; }
        var cur = D.order.bom_list || [];
        $box.html(rows.map(function(r){
            return '<label style="display:block;font-weight:normal;font-size:12px;margin:1px 0;">'
                 + '<input type="checkbox" class="bom-cand" value="' + esc(r.bom) + '"'
                 + (cur.indexOf(r.bom) >= 0 ? ' checked' : '') + '> '
                 + '<b>' + esc(r.bom) + '</b>　' + esc(r.d_id || '') + '　' + esc(r.Client_Name || '')
                 + '　<span class="muted-help">' + esc(r.rel_note) + (r.sqty ? ('／' + r.sqty + ' 支') : '') + '</span></label>';
        }).join('') + '<div style="margin-top:6px;"><button class="btn btn-warm btn-xs" id="btnBomApply">套用勾選的製令</button> '
          + '<span class="muted-help">主製令（表頭那一張）一律保留。</span></div>');
    }, 'json');
});
$('#bomKw').on('keydown', function(e){ if (e.key === 'Enter') { e.preventDefault(); $('#btnBomPick').click(); } });
$(document).on('click', '#btnBomApply', function(){
    var list = $('.bom-cand:checked').map(function(){ return this.value; }).get();
    var main = (D.order.bom_no || '').trim();
    if (main && list.indexOf(main) < 0) list.unshift(main);
    bindBoms(list);
    $('#bomCandBox').hide();
});
$(document).on('click', '[data-bomdel]', function(){
    var b = $(this).data('bomdel');
    bindBoms((D.order.bom_list || []).filter(function(x){ return x !== b; }));
});

/* ───────── 責任單位：有綁製令時，製程直接從製令的製程挑，廠商跟著自動帶 ───────── */
function renderProcPick(){
    var o = D.order, rows = o.bom_processes || [];
    var $sel = $('#f_proc_pick');
    if (!rows.length) { $sel.hide(); $('#procSrc').text(''); return; }
    var multi = (o.bom_list || []).length > 1;
    var h = '<option value="">從製令的製程挑…（' + rows.length + ' 站）</option>';
    rows.forEach(function(r, i){
        h += '<option value="' + i + '"' + (Number(r.process_no) === Number(o.resp_process_no) ? ' selected' : '') + '>'
           + esc((multi ? (r.bom + '　') : '') + '第' + r.bom_sn + '站　' + (r.process_name || '(未命名製程)')
                 + (r.vendor_name ? ('　' + r.vendor_name) : '')) + '</option>';
    });
    $sel.html(h).show();
    $('#procSrc').text(Number(o.resp_process_manual) ? '（人工指定，不在製令的製程裡）' : '');
    $('#vendorSrc').html(Number(o.resp_vendor_manual)
        ? '<span style="color:var(--coral);">（人工修改，非製令自動帶入）</span>'
        : (o.responsible_vendor_id ? '（由製令的該站自動帶）' : ''));
}
$(document).on('change', '#f_proc_pick', function(){
    var i = $(this).val();
    if (i === '') return;
    var r = (D.order.bom_processes || [])[Number(i)];
    if (!r) return;
    $('#f_proc').val(r.process_name || '');
    $('#f_proc_no').val(r.process_no || '');
    if (r.vendor_id) { $('#f_vendor').val(r.vendor_name || ''); $('#f_vendor_id').val(r.vendor_id); }
    autoSave('head', saveHead);
});

/* ───────── 補登簽章（結果與簽章一次補完） ───────── */
var PEOPLE_CACHE = {};                 // 日期 -> 當時在職人員（一天只跟後端要一次）
function peopleAsOf(date, cb){
    if (PEOPLE_CACHE[date]) { cb(PEOPLE_CACHE[date]); return; }
    $.get(API, { action:'people_asof', date:date }, function(res){
        PEOPLE_CACHE[date] = (res && res.rows) || [];
        cb(PEOPLE_CACHE[date]);
    }, 'json');
}
function fillPeopleSelect($sel, date, sel){
    peopleAsOf(date, function(rows){
        var h = '<option value="">請選擇…</option>';
        rows.forEach(function(u){
            h += '<option value="' + u.id + '"' + (String(u.id) === String(sel || '') ? ' selected' : '') + '>'
               + esc((u.dept_name || '') + '　' + (u.position_name || '') + '　' + u.name) + '</option>';
        });
        $sel.html(h);
    });
}
/* 每個簽章格的候選人：後端依「這一格該簽的部門＋那天在職＋那天沒請整天假／整天外出」篩好 */
function fillSlotPeople($sel, slot, date, sel, $note, deptId){
    $sel.html('<option value="">載入中…</option>');
    $.get(API, { action:'sign_candidates', id:OID, slot:slot || 'owner', dept_id:deptId || '',
                 date:date, all:(deptId ? '' : ($('#sgAll').prop('checked') ? 1 : '')) }, function(res){
        var rows = (res && res.rows) || [];
        var h = '<option value="">請選擇…</option>';
        rows.forEach(function(u){
            h += '<option value="' + u.id + '"' + (String(u.id) === String(sel || '') ? ' selected' : '') + '>'
               + esc((u.dept_name || '') + '　' + (u.position_name || '') + '　' + u.name) + '</option>';
        });
        $sel.html(h);
        if ($note) {
            var scope = (res && res.scope) || [];
            $note.text(!rows.length
                ? (scope.length ? ('「' + scope.join('、') + '」當天沒有可簽的人，可勾上面「顯示全部人員」') : '當天沒有可簽的人')
                : (scope.length ? ('範圍：' + scope.join('、')) : '不限部門'));
        }
    }, 'json');
}
/* 這一格要不要多出「結果與內容」（使用者要求：補登時不要再跑到下面的決策區填一次） */
function slotResultHtml(k){
    var o = D.order;
    if (k === 'qcreview') {
        return '<textarea class="sg-qcnote" rows="2" placeholder="補充異常現象說明（會接在後面，不可整段替換底稿）"></textarea>'
             + (o.auto_phenomenon_base ? '<div class="muted-help" style="font-size:11px;">底稿：' + esc(o.auto_phenomenon_base) + '</div>' : '');
    }
    if (k === 'disp') {
        return '<div class="sg-res">' + (D.disp_opts || []).map(function(op){
                return '<label><input type="checkbox" class="sg-disp" value="' + op.opt_id + '"'
                     + ((o.disp_ids || []).indexOf(Number(op.opt_id)) >= 0 ? ' checked' : '') + '> ' + esc(op.name) + '</label>'; }).join('')
             + '</div><div class="sg-qtybox" style="display:none;margin:4px 0;"></div>'
             + '<textarea class="sg-dispnote" rows="2" placeholder="處置說明">' + esc(o.disposition_note || '') + '</textarea>'
             + '<div class="muted-help" style="font-size:11px;">勾選超過一項＝依數量拆成好幾張子單，跟上面④區同一套規則</div>';
    }
    if (k === 'gm') {
        return '<div class="sg-res">' + (D.gm_opts || []).map(function(op){
                return '<label><input type="checkbox" class="sg-gm" value="' + op.opt_id + '"'
                     + ((o.gm_ids || []).indexOf(Number(op.opt_id)) >= 0 ? ' checked' : '') + '> ' + esc(op.name) + '</label>'; }).join('')
             + '</div><div class="sg-qtybox" style="display:none;margin:4px 0;"></div>'
             + '<textarea class="sg-gmnote" rows="2" placeholder="裁示說明">' + esc(o.gm_note || '') + '</textarea>'
             + '<div class="muted-help" style="font-size:11px;">勾選超過一項＝依數量拆成好幾張子單，跟上面⑤區同一套規則</div>';
    }
    return '<span class="muted-help">（這一格只有簽章）</span>';
}
function renderSignTable(){
    var o = D.order, biz = o.fill_date || '';
    var isAutoNotBf = !!Number(o.auto_opened) && Number(o.is_backfill) !== 1;
    var needUnlock = isAutoNotBf && !QAB_UNLOCKED;
    $('#qabSignUnlockBox').toggle(needUnlock);
    $('#qabSignHint').toggle(isAutoNotBf && !needUnlock)
        .text('此單為自動開立（非傳統補資料），已解鎖，30 分鐘內可繼續代填代簽。');
    var h = '';
    Object.keys(o.signs || {}).forEach(function(k){
        var sg = o.signs[k];
        var d = sg.at ? String(sg.at).substring(0, 10) : biz;
        h += '<tr data-slot="' + k + '">'
           + '<td>' + esc(sg.label) + '</td>'
           + '<td>' + (sg.name ? (esc(sg.name) + '<br><span class="muted-help">' + dispDate(sg.at) + '</span>')
                              : '<span class="muted-help">（未簽）</span>') + '</td>'
           + '<td><input type="date" class="sg-date" value="' + esc(d) + '"' + (needUnlock ? ' disabled' : '') + '></td>'
           + '<td><select class="sg-who" data-eg-skip' + (needUnlock ? ' disabled' : '') + '><option value="">載入中…</option></select>'
           + '<div class="muted-help sg-scope" style="font-size:11px;"></div></td>'
           + '<td>' + slotResultHtml(k) + '</td>'
           + '<td class="c">' + (sg.user_id ? '<button class="btn btn-warm-o btn-xs sg-clear"' + (needUnlock ? ' disabled' : '') + '>清除</button>' : '<span class="muted-help">自動存</span>') + '</td></tr>';
    });
    /* 相關單位意見只有「真正補資料」才併進這張表（使用者要求：補資料要填的東西全部在這裡，不要分兩邊）；
       自動開立但非補資料的單刻意不併——那一段仍走下面③正常的逐輪徵詢，不預設勾選任何部門。
       右邊的人員清單只會出現「那一天在職、沒請整天假、而且屬於這個部門」的人。 */
    if (QAB_SIGN_MERGE_ASK) {
        var cfg = D.ask_cfg || {}, seen = {}, order = [];
        Object.keys(cfg).forEach(function(d){ if (!seen[d]) { seen[d] = 1; order.push(Number(d)); } });
        (o.rounds || []).forEach(function(r){ if (!seen[r.dept_id]) { seen[r.dept_id] = 1; order.push(Number(r.dept_id)); } });
        (ASK_EXTRA || []).forEach(function(d){ if (!seen[d]) { seen[d] = 1; order.push(Number(d)); } });
        order.forEach(function(deptId){
            var r = (o.rounds || []).filter(function(x){ return Number(x.dept_id) === deptId; }).slice(-1)[0];
            if (r && r.status === 'Voided') r = null;
            var done = r && r.status === 'Returned';
            var dt = done ? String(r.return_date || '').substring(0, 10) : biz;
            h += '<tr class="sg-ask" data-askdept="' + deptId + '"' + (r ? (' data-flow="' + r.flow_id + '"') : '') + '>'
               + '<td>相關單位意見<br><b>' + esc(askDeptName(deptId)) + '</b>' + askSlotNote(deptId) + '</td>'
               + '<td>' + (done ? (esc(r.replied_name || '') + '<br><span class="muted-help">' + dispDate(r.return_date) + '</span>')
                                : '<span class="muted-help">（未補登）</span>') + '</td>'
               + '<td><input type="date" class="sg-date" value="' + esc(dt) + '"' + (done ? ' disabled' : '') + '></td>'
               + '<td><select class="sg-who" data-eg-skip' + (done ? ' disabled' : '') + '><option value="">載入中…</option></select>'
               + '<div class="muted-help sg-scope" style="font-size:11px;"></div></td>'
               + '<td><textarea class="sg-asktext" rows="3" placeholder="當時這個單位回了什麼"' + (done ? ' disabled' : '') + '>'
               + esc(done ? (r.reply_content || '') : '') + '</textarea></td>'
               + '<td class="c">' + (done ? '<button class="btn btn-warm-o btn-xs sg-askdel">清除</button>' : '<span class="muted-help">自動存</span>') + '</td></tr>';
        });
    }

    $('#signTb tbody').html(h);
    if (needUnlock) return;   // 未解鎖：欄位都停用，不必浪費請求去載人員清單
    $('#signTb tbody tr').each(function(){
        var $tr = $(this);
        if ($tr.hasClass('sg-ask')) {
            var dId = Number($tr.data('askdept'));
            var cur = (o.rounds || []).filter(function(x){ return Number(x.dept_id) === dId; }).slice(-1)[0];
            fillSlotPeople($tr.find('.sg-who'), '', $tr.find('.sg-date').val() || biz,
                           cur ? cur.replied_by : '', $tr.find('.sg-scope'), dId);
            return;
        }
        var k = $tr.data('slot');
        fillSlotPeople($tr.find('.sg-who'), k, $tr.find('.sg-date').val() || biz,
                       (D.order.signs[k] || {}).user_id, $tr.find('.sg-scope'));
    });
    /* 這張表已經涵蓋相關單位意見（僅真正補資料時），這種情況下面那一區就不再顯示（避免兩邊填同一件事） */
    $('#secRound').toggle(!QAB_SIGN_MERGE_ASK);
}
$(document).on('change', '#sgAll', function(){ renderSignTable(); });
/* 密碼欄只在解鎖視窗開啟時才建立、關閉就移除：頁面上平常不能有 type=password 的欄位，
   否則 Chrome 會把旁邊的文字欄（例如通知扣款單號）當成「帳號欄」，跳出已儲存的帳號密碼選單 */
$('#btnQabSignUnlock').on('click', function(){
    $('#qabUnlockPwHost').html('<input type="password" id="qabUnlockPw" autocomplete="new-password" data-eg-skip>');
    $('#qabUnlockErr').text(''); openMask('qabUnlockMask');
});
$(document).on('keydown', '#qabUnlockPw', function(e){
    if (e.which === 13 || e.keyCode === 13) { e.preventDefault(); $('#btnQabUnlockGo').click(); }
});
$('#btnQabUnlockGo').on('click', function(){
    var pw = $('#qabUnlockPw').val();
    if (!pw) { $('#qabUnlockErr').text('請輸入操作確認密碼'); return; }
    $.post(API, { action:'qab_admin_unlock', id:OID, csrf:CSRF, confirm_password:pw }, function(res){
        if (!res || !res.success) { $('#qabUnlockErr').text((res && res.message) || '解鎖失敗'); return; }
        QAB_UNLOCKED = true;
        closeMask('qabUnlockMask');
        toast('已解鎖，可以開始代填代簽');
        renderSignTable();
    }, 'json').fail(function(){ $('#qabUnlockErr').text('連線失敗，請稍後再試'); });
});
$(document).on('change', '.sg-date', function(){
    var $tr = $(this).closest('tr');
    if (!this.value) return;
    fillSlotPeople($tr.find('.sg-who'), $tr.data('slot'), this.value, $tr.find('.sg-who').val(),
                   $tr.find('.sg-scope'), $tr.hasClass('sg-ask') ? Number($tr.data('askdept')) : 0);
});

/* 補登簽章表的處置／裁示格也支援依數量拆單（使用者要求跟上面④⑤區一樣）——這裡是獨立的一小套
   （scope 限定在該 <tr> 內，跟主決策區的 #dispQtyBox 等各自獨立，不會互相干擾）。 */
function sgRebuildQty($tr, which){
    var cls = which === 'disp' ? 'sg-disp' : 'sg-gm';
    var ids = $tr.find('.' + cls + ':checked').map(function(){ return this.value; }).get();
    var $box = $tr.find('.sg-qtybox');
    if (ids.length <= 1) { $box.hide().empty(); return; }
    var optMap = decOptMap(which);
    $box.html(ids.map(function(oid){
        var op = optMap[oid] || {};
        return '<div style="display:flex;align-items:center;gap:6px;margin-bottom:3px;font-size:12px;">'
             + '<span style="min-width:56px;">' + esc(op.name || '') + '</span>'
             + '數量 <input type="number" class="sg-qty" data-opt="' + oid + '" min="1" style="width:64px;">'
             + (Number(op.is_scrap) === 1 ? ' <span style="color:var(--coral);">扣款 <input type="number" class="sg-ded" data-opt="'
               + oid + '" min="0" style="width:64px;"></span>' : '')
             + '</div>';
    }).join(''));
    $box.show();
}
function sgCollectItems($tr, which){
    var cls = which === 'disp' ? 'sg-disp' : 'sg-gm';
    var items = [];
    $tr.find('.' + cls + ':checked').each(function(){
        var oid = this.value, it = { opt_id: parseInt(oid, 10) };
        var $q = $tr.find('.sg-qty[data-opt="' + oid + '"]');
        if ($q.length && $q.val() !== '') it.qty = Number($q.val());
        var $d = $tr.find('.sg-ded[data-opt="' + oid + '"]');
        if ($d.length && $d.val() !== '') it.deduct_qty = Number($d.val());
        items.push(it);
    });
    return items;
}
function sgItemsValid(items){
    if (items.length <= 1) return true;
    var ngQty = Number((D.order && D.order.ng_qty) || 0), sum = 0, ok = true;
    items.forEach(function(it){
        if (!(it.qty > 0)) ok = false;
        sum += (it.qty || 0);
        if (it.deduct_qty != null && it.deduct_qty > it.qty) ok = false;
    });
    return ok && sum === ngQty;
}
$(document).on('change', '.sg-disp', function(){ sgRebuildQty($(this).closest('tr'), 'disp'); });
$(document).on('change', '.sg-gm', function(){ sgRebuildQty($(this).closest('tr'), 'gm'); });
/* 日期、人員、結果任何一個改了就自動存（補登不必按鈕） */
function saveSignRow($tr){
    var date = $tr.find('.sg-date').val(), who = $tr.find('.sg-who').val();
    if (!date) return;
    if ($tr.hasClass('sg-ask')) {                       // 相關單位意見（補登）
        if ($tr.data('flow')) return;                   // 已經補過的不重覆寫
        var txt = $tr.find('.sg-asktext').val();
        if (!txt || !txt.trim() || !who) return;        // 三個都齊了才存
        post('round_add', { id:OID, items:JSON.stringify([{ dept_id:Number($tr.data('askdept')), position_ids:[],
                            replied_on:date, replied_by:who, reply_content:txt }]) },
            function(){ savedAt('#savedSign'); }, true);
        return;
    }
    var slot = $tr.data('slot');
    if (slot === 'disp') {
        var items = sgCollectItems($tr, 'disp');
        if (!items.length) return;
        if (!sgItemsValid(items)) return;    // 勾超過一項時數量還沒填齊加總相符，先不送出
        post('save_disposition', { id:OID, items:JSON.stringify(items), disposition_note:$tr.find('.sg-dispnote').val(),
                                   sign_date:date, sign_by:who || '' },
            function(res){
                savedAt('#savedSign');
                if (items.length > 1) { render(); renderViewOnly(); }   // 拆分後這張單已結案，補登區要整個重畫成拆分結果
            }, items.length > 1 ? false : true);
        return;
    }
    if (slot === 'gm') {
        var gitems = sgCollectItems($tr, 'gm');
        if (!gitems.length) return;
        if (!sgItemsValid(gitems)) return;
        post('save_gm', { id:OID, items:JSON.stringify(gitems), gm_note:$tr.find('.sg-gmnote').val(),
                          sign_date:date, sign_by:who || '' },
            function(res){
                savedAt('#savedSign');
                if (gitems.length > 1) { render(); renderViewOnly(); }
            }, gitems.length > 1 ? false : true);
        return;
    }
    if (!who) return;                    // 其他格只有簽章，沒選人就先不存
    var extra = { id:OID, slot:slot, date:date, user_id:who };
    if (slot === 'qcreview') {
        var note = $tr.find('.sg-qcnote').val();
        if (note && note.trim()) extra.phenomenon_note = note.trim();
    }
    post('sign_set', extra, function(){ savedAt('#savedSign'); }, true);
}
function signKey($tr){ return 'sign' + ($tr.data('slot') || ('ask' + $tr.data('askdept'))); }
$(document).on('change', '#signTb .sg-date, #signTb .sg-who, #signTb .sg-disp, #signTb .sg-gm, #signTb .sg-gmded', function(){
    var $tr = $(this).closest('tr');
    autoSave(signKey($tr), function(){ saveSignRow($tr); });
});
$(document).on('input', '#signTb .sg-dispnote, #signTb .sg-gmnote, #signTb .sg-asktext, #signTb .sg-qcnote, #signTb .sg-qty, #signTb .sg-ded', function(){
    var $tr = $(this).closest('tr');
    autoSave(signKey($tr), function(){ saveSignRow($tr); }, 1200);
});
$(document).on('click', '.sg-askdel', function(){
    var $tr = $(this).closest('tr');
    if (!confirm('清除「' + askDeptName($tr.data('askdept')) + '」這一則補登的意見？')) return;
    post('round_cancel', { id:OID, flow_id:$tr.data('flow') }, function(){ toast('已清除'); });
});
$(document).on('click', '.sg-clear', function(){
    post('sign_set', { id:OID, slot:$(this).closest('tr').data('slot'), clear:1 }, function(){ toast('已清除'); });
});

/* 檢驗數：依線上檢驗的「抽樣規則設定」自動帶建議值（同一支 qc_suggest_sample_qty）。
   人工改過就不再自動蓋掉，只留建議值提示——那是他刻意填的數字。 */
var SAMPLE_TOUCHED = false, SAMPLE_LAST = null;
function refreshSampleHint(autoFill){
    var q = parseInt($('#f_batch').val(), 10);
    if (!(q > 0)) { $('#sampleHint').text(''); return; }
    $.get(API, { action:'suggest_sample', qty:q }, function(res){
        if (!res || !res.success) return;
        var sug = Number(res.sample) || 0;
        $('#sampleHint').text(sug ? ('（抽樣規則建議 ' + sug + ' 件）') : '');
        var cur = $('#f_insp').val();
        if (autoFill && sug && (!cur || !SAMPLE_TOUCHED || String(cur) === String(SAMPLE_LAST))) {
            $('#f_insp').val(sug);
            SAMPLE_LAST = sug;
            calcRate();
        }
        if (SAMPLE_LAST === null) SAMPLE_LAST = sug;
    }, 'json');
}
$(document).on('change', '#f_batch', function(){ refreshSampleHint(true); });
$(document).on('input', '#f_insp', function(){ SAMPLE_TOUCHED = true; });

function calcRate(){
    var iq = parseFloat($('#f_insp').val()), ng = parseFloat($('#f_ng').val());
    if (!(iq > 0) || isNaN(ng)) { $('#ngRate').text(''); return; }
    var pct = ng / iq * 100;
    $('#ngRate').html('不良率 <b style="color:' + (pct > 0 ? 'var(--coral)' : 'var(--ink2)') + ';">'
        + pct.toFixed(2) + '%</b>（' + ng + ' / ' + iq + '）');
}
$(document).on('input', '#f_insp,#f_ng', calcRate);

function syncOptStyle(){
    $('.opts label').each(function(){ $(this).toggleClass('on', $(this).find('input').prop('checked')); });
}
$(document).on('change', '.opts input', syncOptStyle);

/* 決策／裁示勾選超過一項＝依數量拆單：只有這裡會觸發拆分，見 qab_save_decision()。
   結構（勾了哪些項目）改變才重畫輸入框（rebuildDecRows），單純打字只重算加總與按鈕狀態
   （recalcDecSum，不動 DOM），否則每打一個字輸入框就被整組換掉、游標焦點會被踢掉。 */
function decOptMap(which){
    var m = {};
    (which === 'disp' ? (D.disp_opts || []) : (D.gm_opts || [])).forEach(function(o){ m[o.opt_id] = o; });
    return m;
}
function rebuildDecRows(which){
    var cls = which === 'disp' ? 'dchk' : 'gchk';
    var boxId = which === 'disp' ? '#dispQtyBox' : '#gmQtyBox';
    var rowsId = which === 'disp' ? '#dispQtyRows' : '#gmQtyRows';
    var ids = $('.' + cls + ':checked').map(function(){ return this.value; }).get();
    if (ids.length <= 1) { $(boxId).hide(); $(rowsId).empty(); return; }
    var optMap = decOptMap(which);
    $(rowsId).html(ids.map(function(oid){
        var op = optMap[oid] || {};
        return '<div style="display:flex;align-items:center;gap:8px;margin-bottom:4px;">'
             + '<span style="min-width:64px;">' + esc(op.name || '') + '</span>'
             + '數量 <input type="number" class="dec-qty" data-which="' + which + '" data-opt="' + oid + '" min="1" style="width:80px;">'
             + (Number(op.is_scrap) === 1 ? ' <span style="color:var(--coral);">其中扣款 <input type="number" class="dec-ded" data-which="'
               + which + '" data-opt="' + oid + '" min="0" style="width:80px;"> pcs</span>' : '')
             + '</div>';
    }).join(''));
    $(boxId).show();
    recalcDecSum(which);
}
function recalcDecSum(which){
    var cls = which === 'disp' ? 'dchk' : 'gchk';
    var n = $('.' + cls + ':checked').length;
    if (n <= 1) return;
    var sumId = which === 'disp' ? '#dispQtySum' : '#gmQtySum';
    var btnId = which === 'disp' ? '#btnDispSplitSave' : '#btnGmSplitSave';
    var ngQty = Number((D.order && D.order.ng_qty) || 0);
    var sum = 0, ok = true;
    $('.dec-qty[data-which="' + which + '"]').each(function(){
        var q = Number($(this).val() || 0);
        if (!(q > 0)) ok = false;
        sum += q;
    });
    $('.dec-ded[data-which="' + which + '"]').each(function(){
        var oid = $(this).data('opt');
        var q = Number($('.dec-qty[data-which="' + which + '"][data-opt="' + oid + '"]').val() || 0);
        var dv = $(this).val();
        if (dv !== '' && Number(dv) > q) ok = false;
    });
    if (sum !== ngQty) ok = false;
    $(sumId).html('已分配 <b>' + sum + '</b> / 不良數 ' + ngQty
        + (sum === ngQty ? '　<span style="color:var(--amber-d);">✓ 加總相符</span>' : '　<span style="color:var(--coral);">尚未分配完成</span>'));
    $(btnId).prop('disabled', !ok);
}
function refreshDecQty(which){ rebuildDecRows(which); }
function collectDecItems(which){
    var cls = which === 'disp' ? 'dchk' : 'gchk';
    var items = [];
    $('.' + cls + ':checked').each(function(){
        var oid = this.value, it = { opt_id: parseInt(oid, 10) };
        var $q = $('.dec-qty[data-which="' + which + '"][data-opt="' + oid + '"]');
        if ($q.length && $q.val() !== '') it.qty = Number($q.val());
        var $d = $('.dec-ded[data-which="' + which + '"][data-opt="' + oid + '"]');
        if ($d.length && $d.val() !== '') it.deduct_qty = Number($d.val());
        items.push(it);
    });
    return items;
}

/* 原因分類：逐層挑選（先第一層 → 第二層 → 第三層），全站共用 eg_cause_picker.js */
var CAUSE_CAN_EDIT = false;
function causePath(id){ return EGCausePicker.pathOf(D.causes || [], id) || ('#' + id); }
function renderCauseChips(){
    $('#causeChips').html(CAUSE_SEL.length
        ? EGCausePicker.chipsHtml(D.causes || [], CAUSE_SEL, { removable: CAUSE_CAN_EDIT })
        : '<span class="muted-help">尚未選擇（結案前一定要選）</span>');
}
function causeChanged(){ renderCauseChips(); autoSave('cause', saveCause, 400); }
$(document).on('click', '#btnPickCause', function(){
    if (!CAUSE_CAN_EDIT) return;
    EGCausePicker.open({
        tree: D.causes || [], selected: CAUSE_SEL, multi: true, title: '選擇異常原因分類',
        add: { url: API, csrf: CSRF, can: !!(D.perms && D.perms.canAdmin) },
        onTreeChange: function(t){ D.causes = t; },
        onApply: function(ids){ CAUSE_SEL = ids; causeChanged(); }
    });
});
$(document).on('click', '#causeChips .egcp-chip-x', function(){
    if (!CAUSE_CAN_EDIT) return;
    var id = parseInt($(this).data('id'), 10);
    CAUSE_SEL = CAUSE_SEL.filter(function(x){ return Number(x) !== id; });
    causeChanged();
});
function saveCause(){
    post('save_cause', { id:OID, cause_ids: JSON.stringify(CAUSE_SEL),
                         cause_note: $('#f_cause_note').val() },
        function(){ savedAt('#savedCause'); }, true);
}
function causeNoteCnt(){
    var n = ($('#f_cause_note').val() || '').length;
    $('#causeNoteCnt').text(n ? (n + ' / 255 字') : '');
}
$(document).on('input', '#f_cause_note', function(){ causeNoteCnt(); autoSave('cause', saveCause, 1200); });

/* 責任單位：部門／人員（自動開立時鎖定，只有異常單管理員可以改，RESP_LOCKED 由 render() 設定） */
var RESP = [], RESP_LOCKED = false;
function renderRespChips(){
    RESP = (D.order.resp_people || []).map(function(r){
        return { dept_id:Number(r.dept_id), user_id: r.user_id ? Number(r.user_id) : 0,
                 label: (r.department_name || '') + (r.user_cname ? ('　' + r.user_cname) : '（整個部門）') };
    });
    drawResp();
}
function drawResp(){
    var removable = D.can_edit && !D.order.is_closed && !RESP_LOCKED;
    $('#respChips').html(RESP.length ? RESP.map(function(r, i){
        return '<span class="chip">' + esc(r.label) + (removable ? ' <span class="x" data-resp="' + i + '">×</span>' : '') + '</span>';
    }).join('') : '<span class="muted-help">未指定（非必填）</span>');
}
$(document).on('click', '[data-resp]', function(){ if (RESP_LOCKED) return; RESP.splice(parseInt($(this).data('resp'), 10), 1); drawResp(); });
$('#f_resp_dept').on('change', function(){
    var d = $(this).val();
    $('#f_resp_user').html('<option value="">整個部門</option>');
    if (!d) return;
    $.get(API, { action:'dept_people', dept_id:d }, function(res){
        if (!res || !res.success) return;
        var h = '<option value="">整個部門</option>';
        res.rows.forEach(function(u){ h += '<option value="' + u.id + '">' + esc(u.name + (u.position_name ? '（' + u.position_name + '）' : '')) + '</option>'; });
        $('#f_resp_user').html(h);
    }, 'json');
});
$('#btnAddResp').on('click', function(){
    var d = $('#f_resp_dept').val(), u = $('#f_resp_user').val();
    if (!d) { alert('請先選部門'); return; }
    var label = $('#f_resp_dept option:selected').text() + (u ? ('　' + $('#f_resp_user option:selected').text()) : '（整個部門）');
    if (RESP.some(function(r){ return r.dept_id === Number(d) && r.user_id === Number(u || 0); })) return;
    RESP.push({ dept_id:Number(d), user_id:Number(u || 0), label:label });
    drawResp();
});

/* 決策者指定人員 */
$('#f_decider').on('change', function(){ loadDeciderUsers(''); });
function loadDeciderUsers(sel){
    var cfg = $('#f_decider').val();
    if (!cfg) { $('#f_decider_user').html('<option value="">該範圍任一人皆可</option>'); return; }
    $.get(API, { action:'decider_people', cfg_id:cfg }, function(res){
        var h = '<option value="">該範圍任一人皆可</option>';
        ((res && res.rows) || []).forEach(function(u){
            h += '<option value="' + u.id + '">' + esc(u.name + '（' + (u.dept_name || '') + ' ' + (u.position_name || '') + '）') + '</option>';
        });
        $('#f_decider_user').html(h).val(sel || '');
    }, 'json');
}

/* ───────── 類別決定「這張單一定要綁什麼」（與清單頁開新單同一套規則） ─────────
   規則來自後端旗標（qab_cat_binds 的唯一判定），**不比對類別名稱**（鐵律4）；
   前端只負責即時提示與擋在送出之前，後端 save_head 會用同一組規則再擋一次（鐵律8）。 */
function catRowOf(id){
    id = Number(id || 0);
    return ((D && D.cats) || []).filter(function(c){ return Number(c.cat_id) === id; })[0] || null;
}
function catBinds(){
    var c = catRowOf($('#f_cat').val());
    var b = !!(c && Number(c.need_bom)), i = !!(c && Number(c.need_ir)), k = !!(c && Number(c.need_client));
    return { row:c, bom:b, ir:i, client:k, legacy:(!!c && !b && !i && !k) };
}
function applyCatBinds(){
    var bd = catBinds();
    $('#catBindHint').text(bd.row ? (bd.row.bind_label || '') : '');
    $('#bomReq').toggle(bd.bom);
    $('#irReq').toggle(bd.ir);
    /* 類別不是「客退」類（不要求綁客退單）時，不列客退單號欄；已經綁了客退單的單（或舊類別）仍保留顯示 */
    $('#f_ir').closest('.fld').toggle(bd.ir || bd.legacy || !bd.row || !!($('#f_ir_id').val() || $('#f_ir').val().trim()));
    $('#clientReq').toggle(bd.client);
    /* 客戶欄位：類別要求綁客戶、而且沒有製令／客退單可以回推客戶時（＝「客訴」）才給挑，
       其餘一律維持「由來源自動綁定的唯讀欄」。這一格永遠不給自由打字——打出來的名稱
       對不到客戶主檔時，統計與對帳會漏掉這一張而且畫面上看不出來。 */
    var srcBound = !!($('#f_bom').val().trim() || $('#f_ir_id').val());
    var pickCli = bd.client && !srcBound;
    var disabled = $('#f_client').prop('disabled');
    $('#f_client').prop('readonly', !pickCli).css('background', (pickCli && !disabled) ? '' : '#F5F0E8');
    if (pickCli) {
        $('#clientSrc').text($('#f_client_id').val()
            ? ('（已綁客戶主檔：' + $('#f_client_id').val() + '；要換請打字搜尋後重新選）')
            : '（打字搜尋客戶編號或簡稱後從清單選）');
    }
    checkBind(true);
}
$(document).on('change', '#f_cat', function(){ applyCatBinds(); });
// 客戶欄手動改字就視同還沒選主檔（避免「畫面上寫 A、實際綁著 B」）
$(document).on('input', '#f_client', function(){
    if (!$('#f_client').prop('readonly')) { $('#f_client_id').val(''); $('#clientErr').hide(); }
});

/* 儲存填寫區 */
function checkBind(quiet){
    var ok = true;
    var bd = catBinds();
    var bom = $('#f_bom').val().trim();
    if (bom && !BOM_OK) {
        $('#bomErr').show().text('請從清單中選擇既有的製令（只打字不選，客戶、料號與扣款金額都帶不出來）');
        ok = false;
    } else if (bd.bom && !bom) {
        // 類別要求綁製令（IQC／FQC／製程不良／退貨）——空的一律擋下並講明是哪一類要求的
        $('#bomErr').show().text('類別「' + bd.row.name + '」一定要綁製令編號，請從清單選一張（或改選其他類別）');
        ok = false;
    } else $('#bomErr').hide();
    var ir = $('#f_ir').val().trim();
    if (ir && !$('#f_ir_id').val()) {
        $('#irErr').show().text('請從清單中選擇既有的客退單（同一個單號可能有好幾筆，一定要選到是哪一筆）');
        ok = false;
    } else if (bd.ir && !$('#f_ir_id').val()) {
        $('#irErr').show().text('類別「' + bd.row.name + '」一定要綁客退單(IR)，請從清單選一張（或改選其他類別）');
        ok = false;
    } else if (!Number(((D && D.order) || {}).ir_missing)) $('#irErr').hide();
    // 類別要求綁客戶，而且沒有製令／客退單可以回推客戶時，一定要綁到客戶主檔
    var srcBound = !!(bom || $('#f_ir_id').val());
    if (bd.client && !srcBound && !$('#f_client_id').val()) {
        $('#clientErr').show().text('類別「' + bd.row.name + '」一定要綁客戶，請打字搜尋後從清單選一家'
            + '（只打名稱不選主檔，統計與對帳都對不到這一張）');
        ok = false;
    } else $('#clientErr').hide();
    if (quiet) return ok;
    return ok;
}
$(document).on('input', '#f_bom', function(){ BOM_OK = false; $('#bomErr').hide(); });
$(document).on('input', '#f_ir', function(){ $('#f_ir_id').val(''); $('#irErr').hide(); });
$(document).on('blur', '#f_bom, #f_ir', function(){ checkBind(); });

function saveHead(silent){
    if (!checkBind()) {
        if (!silent) alert('綁定還沒完成：' + ($('#bomErr:visible').text() || $('#irErr:visible').text()
                            || $('#clientErr:visible').text() || '製令編號或客退單號要從清單中選擇綁定'));
        return;
    }
    // 類別是必填（後端 save_head 同規則再擋一次）——沒選就不送出，免得把其他欄位存進去卻被整批退回
    if (!$('#f_cat').val()) {
        $('#catErr').show().text('請選擇類別（必填）');
        if (!silent) { alert('請先選擇異常單類別'); $('#f_cat').focus(); }
        return;
    }
    $('#catErr').hide();
    // 列數改成動態讀（不再寫死 3，見 mtRenderRows()/mtCollectRows()，2026-10-06）
    var ms = mtCollectRows().map(function(row){ return { dim_code: row.code, dim_name: row.dim, vals: row.vals, lim_lo: row.lo, lim_hi: row.hi, spec: row.spec }; });
    var payload = {
        id:OID, cat_id: $('#f_cat').val(),
        fill_date: $('#f_fill_date').val(), occurrence_date: $('#f_occ_date').val(),
        client_name: $('#f_client').val(), client_id: $('#f_client_id').val(), part_no: $('#f_part').val(),
        bom_no: $('#f_bom').val(), ir_id: $('#f_ir_id').val(),
        batch_qty: $('#f_batch').val(), insp_qty: $('#f_insp').val(), ng_qty: $('#f_ng').val(),
        abnormal_phenomenon: $('#f_phe').val(), defect_detail: $('#f_detail').val(), qa_ps: $('#f_qaps').val(),
        resp_process_no: $('#f_proc_no').val(), responsible_vendor_id: $('#f_vendor_id').val(),
        resp_people: JSON.stringify(RESP),
        decider_cfg_id: $('#f_decider').val(), decider_user_id: $('#f_decider_user').val(),
        measures: JSON.stringify(ms)
    };
    // 「由檢驗紀錄帶入」套用當下記下這次選了哪幾項，隨下一次存檔一起送出；一送出就清掉
    // 旗標，不會在往後每一次自動存檔都重複送同一包（QCM_LAST_SEL 見 qcMeasureOpenPicker 區塊）。
    if (typeof QCM_LAST_SEL !== 'undefined' && QCM_LAST_SEL !== null) {
        payload.selected_qc_items = JSON.stringify(QCM_LAST_SEL);
        QCM_LAST_SEL = null;
    }
    post('save_head', payload, function(){ savedAt('#savedHead'); if (!silent) toast('已儲存'); }, !!silent);
}
$('#btnSaveHead').on('click', function(){ saveHead(false); });
$('#btnOwnerSign').on('click', function(){ post('owner_sign', { id:OID }, function(){ toast('已簽章'); }); });
$('#btnOwnerClear').on('click', function(){
    if (!confirm('取消承辦簽章？')) return;
    post('owner_sign', { id:OID, clear:1 }, function(){ toast('已取消簽章'); });
});
$('#btnQcReviewDone').on('click', function(){
    if (!confirm('確認異常現象說明已補充完整，可以送出主管決策？')) return;
    post('qc_review_complete', { id:OID }, function(){ toast('已確認，可以送決策'); });
});
$('#btnQcReviewClear').on('click', function(){
    if (!confirm('清除品管確認？清除後要重新確認才能送決策。')) return;
    post('qc_review_clear', { id:OID }, function(){ toast('已清除'); });
});
/* 欄位改完（離開欄位或改選）就自動存——使用者要求不要再有「忘記按存檔」這種事。
   打字中的欄位用 input 事件延後久一點再存，免得每打一個字就送一次。 */
$(document).on('change', '#secHead input, #secHead select', function(){
    if ($(this).is('#f_bom, #f_ir')) return;          // 這兩個要先從清單選到才算數，由 acSetup 存
    autoSave('head', function(){ saveHead(true); });
});
$(document).on('input', '#secHead textarea', function(){ autoSave('head', function(){ saveHead(true); }, 1500); });

/* ③ 相關單位意見：左側勾部門就送出（可一次勾好幾個）。
   **未勾選的部門一樣列出來**（使用者要求），這樣每張單的版面固定，也看得出問過誰、沒問誰。 */
function askDeptName(id){
    var d = (D.depts || []).filter(function(x){ return Number(x.id) === Number(id); })[0];
    return d ? d.department_name : ('部門#' + id);
}
/* 紙本「相關單位意見」是固定五格，對應不到就不會印在紙本上——畫面要講出來，
   不然管理員會以為勾了就一定印得出來（使用者回報：印出董事長室是錯的）。 */
function askSlotNote(deptId){
    var cfg = (D.ask_cfg || {})[deptId] || [];
    var k = (cfg[0] || {}).paper_slot || '';
    var slots = D.ask_slots || {};
    if (k && slots[k]) return '<div class="muted-help" style="font-size:11px;">紙本：' + esc(slots[k].label) + '</div>';
    return '<div class="muted-help" style="font-size:11px;color:var(--coral);">紙本未對應（不會印出）</div>';
}
function renderRounds(){
    var o = D.order, rows = o.rounds || [];
    var bf = Number(o.is_backfill) === 1 && !!D.perms.canBackfill;
    var canAsk = !o.is_closed && Number(D.can_ask) === 1;   // 只有這張單指定的決策者（或本人請假時的代理人）可以勾選／送出徵詢

    /* 要列出來的部門＝管理員設定過的 ∪ 這張單已經問過的（設定後來被拿掉也不能讓舊資料消失） */
    var cfg = D.ask_cfg || {};
    var order = [], seen = {};
    Object.keys(cfg).forEach(function(d){ if (!seen[d]) { seen[d] = 1; order.push(Number(d)); } });
    rows.forEach(function(r){ if (!seen[r.dept_id]) { seen[r.dept_id] = 1; order.push(Number(r.dept_id)); } });
    (ASK_EXTRA || []).forEach(function(d){ if (!seen[d]) { seen[d] = 1; order.push(Number(d)); } });

    var h = '';
    order.forEach(function(deptId){
        var r = rows.filter(function(x){ return Number(x.dept_id) === deptId; }).slice(-1)[0];
        var voided = null;
        if (r && r.status === 'Voided') { voided = r; r = null; }   // 已撤銷：可重新送出，狀態欄註記未回覆
        var done = r && r.status === 'Returned';
        var defs = cfg[deptId] || [];
        var sel = r ? (r.position_id_list || []) : defs.map(function(x){ return x.position_id; });
        var posHtml = defs.length
            ? ('<div class="ask-pos">' + defs.map(function(x){
                  return '<label><input type="checkbox" class="ak-pos" value="' + x.position_id + '"'
                       + (sel.indexOf(Number(x.position_id)) >= 0 ? ' checked' : '')
                       + (r ? ' disabled' : '') + '> ' + esc(x.position_name) + '</label>'; }).join('') + '</div>')
            : '<span class="muted-help">（未設定預設職稱＝通知整個部門）</span>';
        if (r && (r.position_names || []).length) posHtml = esc(r.position_names.join('／')) + (r.user_cname ? ('　' + esc(r.user_cname)) : '');

        h += '<tr data-dept="' + deptId + '"' + (r ? (' data-flow="' + r.flow_id + '"') : '') + '>'
           + '<td class="c"><input type="checkbox" class="ak-on"' + (r ? ' checked' : '') + (canAsk ? '' : ' disabled') + '></td>'
           + '<td>' + esc(askDeptName(deptId)) + askSlotNote(deptId) + '</td>'
           + '<td>' + posHtml + '</td>'
           + '<td class="c">' + (r ? ('<span class="rtg ' + (done ? 'rtg-done' : 'rtg-wait') + '">' + (done ? '已回覆' : '等待回覆') + '</span>'
                                      + '<div class="muted-help" style="font-size:11px;">' + dispDate(r.asked_at) + '</div>')
                                   : (voided ? '<span class="rtg rtg-wait">未回覆</span><div class="muted-help" style="font-size:11px;">已決策，' + dispDate(voided.voided_at) + ' 撤銷</div>'
                                             : '<span class="muted-help">未徵詢</span>')) + '</td>'
           + '<td>' + (done
                ? ('<div>' + esc(r.reply_content || '') + '</div><div class="muted-help">' + dispDate(r.return_date) + '　' + esc(r.replied_name || '') + '</div>')
                : (bf && !r
                    ? ('<div style="display:flex;gap:4px;flex-wrap:wrap;">'
                       + '<input type="date" class="ak-rdate" value="' + esc(o.fill_date || '') + '" style="width:130px;">'
                       + '<select class="ak-rby" data-eg-skip style="width:190px;"><option value="">回覆人…</option></select>'
                       + '</div><textarea class="ak-rtext" rows="2" placeholder="當時這個單位回了什麼"></textarea>')
                    : '<span class="muted-help">—</span>')) + '</td>'
           + '<td class="c">'
           + (r && !done && !o.is_closed
                ? ((canReply(r) ? '<button class="btn btn-warm btn-xs" data-reply="' + r.flow_id + '">回覆</button> ' : '')
                   + (canAsk ? '<button class="btn btn-warm-o btn-xs" data-cancel="' + r.flow_id + '">取消</button>' : ''))
                : '') + '</td></tr>';
    });
    $('#askTb tbody').html(h || '<tr><td colspan="6" class="c muted-help">還沒有可以徵詢的部門——請管理員到清單頁「設定 → 相關單位意見」加上部門，或用下方「加入其他部門」。</td></tr>');

    /* 補登模式：回覆人依回覆日期回推當時在職者 */
    if (bf) $('#askTb tbody tr').each(function(){
        var $tr = $(this);
        if ($tr.find('.ak-rby').length) fillPeopleSelect($tr.find('.ak-rby'), $tr.find('.ak-rdate').val() || o.fill_date, '');
    });

    $('#roundTitle').text(bf ? '相關單位意見（補登）' : '相關單位意見');
    $('#roundSub').text(bf ? '直接把「當時哪個單位回了什麼、誰回的、哪一天回的」補進去，不會發通知'
                           : '左側勾部門就會通知該部門的預設回覆職稱，多人只要一人回覆並簽章即可');
    $('#roundNote').html(bf
        ? '<b>補資料</b>：勾起要補的部門，填回覆日期、回覆人與內容，按「補登勾選的意見」。<b>不會發通知</b>——幾年前的事件再發一次通知只會吵到人，對方也無從回覆。'
        : '勾起來的部門會收到通知；同一個部門<b>被通知的可能有好幾位，其中一位回覆並簽章即可</b>。已經送出、對方還沒回覆的可以「取消」。');
    $('#btnAskSendAll').html(bf ? '<i class="fa fa-check"></i> 補登勾選的意見' : '<i class="fa fa-paper-plane"></i> 送出勾選的徵詢').toggle(canAsk);

    /* 「加入其他部門」：設定以外的部門偶爾也要問 */
    var opt = '<option value="">加入其他部門…</option>';
    (D.depts || []).forEach(function(d){ if (!seen[d.id]) opt += '<option value="' + d.id + '">' + esc(d.department_name) + '</option>'; });
    $('#askAddDept').html(opt).toggle(canAsk);
}
var ASK_EXTRA = [];
$(document).on('change', '#askAddDept', function(){
    var v = Number($(this).val());
    if (v > 0 && ASK_EXTRA.indexOf(v) < 0) { ASK_EXTRA.push(v); renderRounds(); }
});
$(document).on('change', '#askTb .ak-rdate', function(){
    var $tr = $(this).closest('tr');
    if (this.value) fillPeopleSelect($tr.find('.ak-rby'), this.value, $tr.find('.ak-rby').val());
});
function canReply(r){
    var p = D.perms;
    if (p.canAdmin) return true;
    if (Number(r.user_id) > 0) return Number(r.user_id) === Number(p.uid);
    return (D.my_dept_ids || []).indexOf(Number(r.dept_id)) >= 0;
}
$('#btnAskSendAll').on('click', function(){
    var bf = Number(D.order.is_backfill) === 1 && !!D.perms.canBackfill;
    var items = [], bad = '';
    $('#askTb tbody tr[data-dept]').each(function(){
        var $tr = $(this);
        if (!$tr.find('.ak-on').prop('checked')) return;
        if ($tr.data('flow')) return;                       // 已經送出過的那幾列不重送
        var it = { dept_id:Number($tr.data('dept')),
                   position_ids:$tr.find('.ak-pos:checked').map(function(){ return Number(this.value); }).get() };
        if (bf) {
            it.replied_on = $tr.find('.ak-rdate').val();
            it.replied_by = $tr.find('.ak-rby').val();
            it.reply_content = $tr.find('.ak-rtext').val();
            if (!it.reply_content || !it.reply_content.trim()) { bad = askDeptName(it.dept_id) + '：請填回覆內容'; return; }
            if (!it.replied_on) { bad = askDeptName(it.dept_id) + '：請選回覆日期'; return; }
            if (!it.replied_by) { bad = askDeptName(it.dept_id) + '：請選回覆人'; return; }
        }
        items.push(it);
    });
    if (bad) { alert(bad); return; }
    if (!items.length) { alert('請先勾選要徵詢的部門（已經送出過的不會重送）'); return; }
    post('round_add', { id:OID, items:JSON.stringify(items) }, function(res){
        toast(bf ? ('已補登 ' + res.count + ' 則意見') : ('已送出 ' + res.count + ' 個單位的徵詢並通知'));
        savedAt('#savedRound');
    });
});
/* 取消勾選＝取消那一輪（還沒回覆的才可以） */
$(document).on('change', '#askTb .ak-on', function(){
    var $tr = $(this).closest('tr');
    if (this.checked || !$tr.data('flow')) return;
    var r = (D.order.rounds || []).filter(function(x){ return Number(x.flow_id) === Number($tr.data('flow')); })[0];
    if (r && r.status === 'Returned') { alert('已經回覆的不可以取消（要改內容請由該單位重新回覆）'); $(this).prop('checked', true); return; }
    if (!confirm('取消對「' + askDeptName($tr.data('dept')) + '」的徵詢？')) { $(this).prop('checked', true); return; }
    post('round_cancel', { id:OID, flow_id:$tr.data('flow') }, function(){ toast('已取消'); });
});
$(document).on('click', '[data-cancel]', function(){
    if (!confirm('確定取消這一輪徵詢？（尚未回覆的才可以取消）')) return;
    post('round_cancel', { id:OID, flow_id:$(this).data('cancel') }, function(){ toast('已取消'); });
});

$(document).on('click', '[data-reply]', function(){ RPL_FLOW = $(this).data('reply'); $('#r_content').val(''); $('#rplErr').text(''); openMask('rplMask'); });
$('#btnRplSend').on('click', function(){
    if (!$('#r_content').val().trim()) { $('#rplErr').text('請填寫回覆內容'); return; }
    post('round_reply', { id:OID, flow_id:RPL_FLOW, reply_content:$('#r_content').val() },
        function(){ closeMask('rplMask'); toast('已回覆'); });
});
$(document).on('click', '[data-cancel]', function(){
    if (!confirm('確定取消這一輪徵詢？（尚未回覆的才可以取消）')) return;
    post('round_cancel', { id:OID, flow_id:$(this).data('cancel') }, function(){ toast('已取消'); });
});

/* ④⑤ 決策／裁示：只勾一項＝比照原本行為直接存檔；勾超過一項＝要先把每項數量填到加總等於
   不良數、按下「確認數量，依決策拆單」才會存檔（見 qab_save_decision()，唯一觸發拆分的地方）。 */
function saveDisp(){
    if ($('#f_escalate_gm').prop('checked')) {
        post('save_disposition', { id:OID, escalate_gm:1, disposition_note: $('#f_disp_note').val() },
            function(){ savedAt('#savedDisp'); });
        return;
    }
    var items = collectDecItems('disp');
    if (!items.length) return;                         // 還沒勾任何一項，維持「待決策」不送出
    if (items.length > 1) { recalcDecSum('disp'); if ($('#btnDispSplitSave').prop('disabled')) return; }
    post('save_disposition', { id:OID, items: JSON.stringify(items), disposition_note: $('#f_disp_note').val() },
        function(res){
            savedAt('#savedDisp');
            if (res.order && res.order.split_children && res.order.split_children.length) {
                toast('已依決策拆分為 ' + res.order.split_children.length + ' 張子單');
            }
        });
}
function saveGm(){
    var items = collectDecItems('gm');
    if (!items.length) return;
    if (items.length > 1) { recalcDecSum('gm'); if ($('#btnGmSplitSave').prop('disabled')) return; }
    post('save_gm', { id:OID, items: JSON.stringify(items), gm_note: $('#f_gm_note').val(),
                      capa_order_no: $('#f_capa').val() },
        function(res){
            savedAt('#savedGm'); renderDeduct();
            if (res.order && res.order.split_children && res.order.split_children.length) {
                toast('已依裁示拆分為 ' + res.order.split_children.length + ' 張子單');
            }
        });
}
$(document).on('click', '#btnDispWithdraw', function(){
    var o = D.order || {};
    var scrap = o.final && o.final.is_scrap;
    var NL = String.fromCharCode(10);
    if (!confirm('確定撤回這次決策？' + NL + '單子會回到「待決策」重新判定。' + (scrap ? NL + '・已通知業務填寫「補做／不補」的通知，尚未填寫的會直接收回；已填寫的會通知對方此件退回重新決策。' + NL + '・暫時保留的報廢單號與尚未確認的扣款資料會一併撤回。' : '') + NL + '再次通知決策者重新決策。')) return;
    var $b = $(this).prop('disabled', true);
    post('decision_withdraw', { id:OID }, function(res){
        $b.prop('disabled', false);
        toast('已撤回決策' + (res.recalled ? '，收回 ' + res.recalled + ' 則通知' : '') + (res.informed ? '，已通知 ' + res.informed + ' 人退回重新決策' : ''));
    });
    setTimeout(function(){ $b.prop('disabled', false); }, 4000);
});
$('#btnDispSplitSave').on('click', saveDisp);
$('#btnGmSplitSave').on('click', saveGm);
$(document).on('change', '#f_escalate_gm', function(){
    if (this.checked) {
        post('save_disposition', { id:OID, escalate_gm:1, disposition_note: $('#f_disp_note').val() }, function(){ savedAt('#savedDisp'); });
    } else {
        $('#dispOptsWrap').show();   // 取消轉呈：等使用者勾好決策項目存檔後，escalate_gm 才會一併改回 0
    }
});
$(document).on('change', '.dchk', function(){
    refreshDecQty('disp');
    if ($('.dchk:checked').length === 1) autoSave('disp', saveDisp, 400);
});
$(document).on('input', '#f_disp_note', function(){ if ($('.dchk:checked').length <= 1) autoSave('disp', saveDisp, 1500); });
$(document).on('change', '.gchk, #g_deduct', function(){
    refreshDecQty('gm');
    if ($('.gchk:checked').length === 1) autoSave('gm', saveGm, 400);
});
$(document).on('input', '#f_gm_note, #f_capa', function(){ if ($('.gchk:checked').length <= 1) autoSave('gm', saveGm, 1500); });
$(document).on('input', '.dec-qty,.dec-ded', function(){ recalcDecSum($(this).data('which')); });

/* ⑥ 扣款 */
function renderDeduct(){
    var o = D.order, p = D.perms;
    var need = Number(o.gm_deduct) === 1 || (o.final && o.final.is_scrap);
    // 報廢單常是先結案、再填扣款：已結案但需要扣款且會計還沒核准，扣款區塊仍可操作
    var dOpen = !o.is_closed || (!!need && !o.deduct_appr_at);
    var canFill = p.canDeductFill && dOpen;
    $('#deductHint').html(need
        ? '這張單<b>需要填扣款確認</b>（' + (o.final && o.final.is_scrap ? '最終決策含報廢' : '') + (Number(o.gm_deduct) === 1 ? (o.final && o.final.is_scrap ? '，且' : '') + GM_LABEL + '裁示勾了扣款' : '') + '）。'
          + (o.bom_no ? '' : '<br><span style="color:var(--coral);">這張單沒有綁製令，製程金額無法自動帶入，請在上方基本資料補上製令編號。</span>')
        : ('目前不需要扣款確認（' + GM_LABEL + '裁示沒有勾「扣款」，最終決策也不是報廢）。仍可先填，結案不會被擋。'));
    // 這張單的識別資訊：製令／料號／不良數（唯讀顯示，方便對照扣款金額）
    $('#deductHint').append('<div style="margin-top:6px;padding-top:6px;border-top:1px dashed var(--line);">'
        + '<b>製令(BOM)</b>：' + esc(o.bom_no || '（未綁定）')
        + '　<b>料號</b>：' + esc(o.part_no || '—')
        + '　<b>NG數量</b>：' + (o.ng_qty == null || o.ng_qty === '' ? '—' : esc(Number(o.ng_qty).toLocaleString()) + ' pcs')
        + '<br><b>開立異常單的製程</b>：' + (o.resp_process_name ? ('<span style="color:var(--coral);font-weight:700;">' + esc(o.resp_process_name) + '</span>（下表以「⚠ 異常製程」標出，該站已付款的加工費請確認有計入扣回）') : '（未指定）')
        + '</div>');

    // 兩欄並列：一列放兩筆，先左後右，標上順序（製程列在前、「其他」列在後）
    var order = [];
    DEDUCT_ROWS.forEach(function(r, i){ if ((r.kind || 'process') !== 'other') order.push(i); });
    // 製程列依 BOM_SN 由小到大（沒有移轉單的工序也在裡面，同一個 SN 的列靠在一起）
    order.sort(function(a, b){
        var ra = DEDUCT_ROWS[a], rb = DEDUCT_ROWS[b];
        return (String(ra.bom_no || '').localeCompare(String(rb.bom_no || '')))
            || ((parseInt(ra.bom_sn, 10) || 0) - (parseInt(rb.bom_sn, 10) || 0)) || (a - b);
    });
    DEDUCT_ROWS.forEach(function(r, i){ if ((r.kind || 'process') === 'other') order.push(i); });
    var originIdx = -1;
    if (o.resp_process_name) DEDUCT_ROWS.forEach(function(r, i){
        if ((r.kind || 'process') === 'other' || String(r.process_name || '') !== String(o.resp_process_name)) return;
        if (originIdx < 0 || (parseInt(r.bom_sn, 10) || 0) < (parseInt(DEDUCT_ROWS[originIdx].bom_sn, 10) || 0)) originIdx = i;
    });
    var cell = function(i, seq){
        var r = DEDUCT_ROWS[i], isProc = (r.kind || 'process') !== 'other';
        var qtyTxt = (isProc && r.qty != null && r.qty !== '') ? ('　數量 ' + Number(r.qty).toLocaleString()) : '';
        var snTxt = (isProc && r.bom_sn) ? ('第' + r.bom_sn + '站') : '';
        var qn = parseFloat(r.qty), an = parseFloat(r.amount);
        var remarkTxt = isProc ? $.trim(String(r.tl_note || '')) : '';   // 只顯示移轉單的「備註」，不含備註二
        // 移轉單價：取自移轉單的單價；移轉單沒有單價就用「金額÷數量」（不顯示此製程總金額）
        var tp = parseFloat(r.tl_price);
        if (tp > 0 && an < 0) tp = -tp;   // 退回／負數的移轉單：移轉單價也顯示負數，才跟扣款單價（負數）對得起來
        var transferPrice = (tp > 0) ? String(Math.round(tp * 100) / 100) : ((qn > 0 && !isNaN(an)) ? String(Math.round(an / qn * 100) / 100) : '');
        var byUnit = (isProc && qn > 0);
        var unitVal = (byUnit && !isNaN(an)) ? (Math.round(an / qn * 100) / 100) : '';
        return '<td class="c"><input type="checkbox" class="d-inc" data-i="' + i + '" ' + (Number(r.included) ? 'checked' : '') + '></td>'
             + '<td class="c" title="' + (isProc ? '製程順序 BOM_SN（相同代表同一關）' : '其他') + '"><b>' + (isProc ? (r.bom_sn == null ? '' : r.bom_sn) : '其他') + '</b></td>'
             + '<td>' + (isProc
                  ? (esc(r.process_name || '') + (i === originIdx ? ' <span class="tag-origin" style="background:var(--coral);color:#fff;border-radius:3px;padding:0 5px;font-size:11px;line-height:16px;display:inline-block;">⚠ 異常製程</span>' : '') + (r.vendor_name ? ('<br><span class="muted-help">' + esc(r.vendor_name) + '</span>') : '')
                     )
                  : ('<input type="text" class="d-nm" data-i="' + i + '" value="' + esc(r.process_name || '') + '" placeholder="其他項目名稱">'
                     + '<span class="x" style="color:var(--coral);cursor:pointer;" data-drm="' + i + '">× 移除這列</span>')) + '</td>'
             + (byUnit
                  ? '<td class="r"><div class="muted-help" style="text-align:left;">單價</div><input type="number" step="0.01" class="d-unit' + (unitVal !== '' && unitVal < 0 ? ' neg' : '') + '" data-i="' + i + '" value="' + unitVal + '"></td>'
                  : '<td class="r"><div class="muted-help" style="text-align:left;">金額</div><input type="number" step="0.01" class="d-amt' + (parseFloat(r.amount) < 0 ? ' neg' : '') + '" data-i="' + i + '" value="' + (r.amount == null ? '' : r.amount) + '"></td>')
             + '<td>' + (isProc
                  ? '<span class="muted-help">' + (r.transfer_no ? esc(r.transfer_no) : '<i>無移轉單（請填單價並勾選）</i>') + qtyTxt + (r.transfer_no && transferPrice !== '' ? ('　移轉單價 <b class="d-tp' + ((unitVal !== '' && Math.abs(parseFloat(unitVal) - parseFloat(transferPrice)) >= 0.005) ? ' tp-diff' : '') + '" data-i="' + i + '" data-tp="' + transferPrice + '" title="' + (unitVal !== '' && Math.abs(parseFloat(unitVal) - parseFloat(transferPrice)) >= 0.005 ? '扣款單價已人工改成與移轉單價不同' : '') + '">' + transferPrice + '</b>') : '') + (remarkTxt ? ('　備註：<span style="color:var(--ink);">' + esc(remarkTxt) + '</span>') : '') + '</span>' : '')
                  + '<input type="text" class="d-note" data-i="' + i + '" value="' + esc(r.note || '') + '" style="margin-top:2px;"></td>';
    };
    var h = '', half = Math.ceil(order.length / 2);
    for (var k = 0; k < half; k++) {
        var i1 = order[k], i2 = order[k + half];
        h += '<tr class="' + (Number(DEDUCT_ROWS[i1].included) ? '' : 'off') + '">' + cell(i1, k + 1)
           + (i2 !== undefined ? cell(i2, k + 1 + half).replace(/^<td class="c">/, '<td class="c' + (Number(DEDUCT_ROWS[i2].included) ? '' : ' off') + '">') : '<td colspan="5" style="background:#faf7f1;"></td>')
           + '</tr>';
    }
    if (!DEDUCT_ROWS.length) h = '<tr><td colspan="10" class="c muted-help">尚未有扣款明細</td></tr>';
    $('#dtb tbody').html(h);
    // 跟開啟時不同的列（勾選／取消勾選、改金額、新增的列）整塊標底色，方便確認改了哪些
    DEDUCT_ROWS.forEach(function(r, i){
        var b = DEDUCT_BASE ? DEDUCT_BASE[r.id] : null;
        var cur = parseFloat(r.amount);
        var changed = !b || b.inc !== (Number(r.included) ? 1 : 0) || !(Math.abs((isNaN(b.amt) ? 0 : b.amt) - (isNaN(cur) ? 0 : cur)) < 0.005);
        if (!changed) return;
        var $td = $('#dtb .d-inc[data-i="' + i + '"]').closest('td');
        $td.add($td.nextAll().slice(0, 4)).addClass('chg');
    });
    $('#dtb input, #f_rate, #f_dqty, #f_dexec, #f_dnotify').prop('disabled', !canFill);
    $('#btnRateDefault').toggle(canFill);
    var unitEditable = !!(p.canDeductApprove && dOpen);
    $('#f_dunit').prop('disabled', !unitEditable);
    // 不能改單價的人（例如生管）：改用文字顯示（文字節點一定會即時重繪，也不會被瀏覽器的自動填入蓋掉）
    $('#f_dunit').toggle(unitEditable); $('#f_dunit_view').toggle(!unitEditable);
    $('#secDeduct input').attr('autocomplete', 'off');
    $('#btnAddOther,#btnSaveDeduct,#btnAutoFill').toggle(canFill);
    $('#btnDnotifyConfirm').toggle(!!(p.canDeductFill && dOpen && !o.deduct_pm_at));
    $('#btnSignQc').toggle(p.canQcSign && dOpen);
    $('#btnApprove').toggle(p.canDeductApprove && (dOpen || (!!need && !!o.is_closed)));
    $('#pmWho').text(o.deduct_pm_name ? (o.deduct_pm_name + '　' + dispDate(o.deduct_pm_at)) : '（未簽）');
    $('#qcWho').text(o.deduct_qc_name ? (o.deduct_qc_name + '　' + dispDate(o.deduct_qc_at)) : '（未簽）');
    $('#apprWho').text(o.deduct_appr_name ? (o.deduct_appr_name + '　' + dispDate(o.deduct_appr_at)) : '（未核准）');
    calcSum();
}
function calcSum(){
    var rate = parseFloat($('#f_rate').val()); if (!(rate > 0)) rate = 1;
    var proc = 0, other = 0;
    DEDUCT_ROWS.forEach(function(r){
        if (!Number(r.included)) return;
        var a = parseFloat(r.amount); if (isNaN(a)) return;
        if ((r.kind || 'process') === 'other') other += a; else proc += a;
    });
    var pr = Math.round(proc * rate * 100) / 100;
    // 每一步各自 try/catch：任何一步出錯都不會讓後面的金額停止更新，並把錯誤顯示在畫面上（方便回報）
    var uNow = NaN, errs = [];
    try { uNow = calcUnit(proc, other, rate); } catch (e) { errs.push('單價：' + e.message); uNow = parseFloat($('#f_dunit').val()); }
    try { calcTotalDeduct(uNow); } catch (e) { errs.push('總扣款：' + e.message); }
    $('#dCalcErr').text(errs.length ? ('⚠ 計算錯誤（請截圖回報）：' + errs.join('；')) : '');
    // 保險：下一個 tick 再用畫面上最新的單價、數量、加成算一次，確保「總扣款金額」一定跟單價同步
    setTimeout(function(){ calcTotalDeduct(); }, 0);
    var tot = Math.round((pr + other) * 100) / 100;
    $('#dSum').html('製程小計 <span class="sv" data-k="proc">' + proc.toLocaleString() + '</span>　× 加成 ' + rate + ' ＝ <b class="sv" data-k="pr">' + pr.toLocaleString() + '</b>'
        + '　｜　其他 <b class="sv" data-k="other">' + other.toLocaleString() + '</b>'
        + '　｜　合計 <b class="sv" data-k="sum">' + tot.toLocaleString() + '</b>');
    try { renderSelList(); } catch (e) {}
    DSUM_CUR = { proc: proc, pr: pr, other: other, sum: tot, unit: parseFloat($('#f_dunit').val()), tot: DTOTAL_NUM };
    if (!DSUM_BASE) DSUM_BASE = $.extend({}, DSUM_CUR);   // 開啟頁面後第一次算出的值當基準
    markDerived();
}
/* 核准扣款金額(元/PCS)＝合計(製程×加成＋其他)÷數量(PCS)：加成與數量都有值就自動帶出。
   已核准的單、或核准人手動填過與自動值不同的數字，就不再自動覆蓋（尊重人工決定）。 */
var UNIT_MANUAL = false, UNIT_INIT = false;
function calcUnit(proc, other, rate){
    var o = D.order || {}, q = parseFloat($('#f_dqty').val());
    // 核准單價(元/PCS)＝「有勾選計入」的各製程單價相加（各列單價＝該列金額÷該列數量，與表格顯示的單價相同），
    // 「其他」列沒有數量，用 金額÷扣款數量 換成每 PCS；不含加成，總扣款金額再由「單價 × 數量 × 加成」算出
    var sumUnit = 0, any = false;
    (DEDUCT_ROWS || []).forEach(function(r){
        if (!Number(r.included)) return;
        var a = parseFloat(r.amount); if (isNaN(a)) return;
        if ((r.kind || 'process') === 'other') { if (q > 0) { sumUnit += Math.round(a / q * 100) / 100; any = true; } return; }
        var rq = parseFloat(r.qty);
        if (rq > 0) { sumUnit += Math.round(a / rq * 100) / 100; any = true; }
    });
    var auto = (any && sumUnit > 0) ? Math.round(sumUnit * 100) / 100 : '';
    if (o.deduct_appr_at || UNIT_MANUAL) return parseFloat($('#f_dunit').val());
    setUnitVal(auto === '' ? '' : String(auto));
    return auto === '' ? NaN : auto;
}
$(document).on('input', '#f_dunit', function(){ UNIT_MANUAL = true; calcTotalDeduct(); });
/* 保險機制：每 0.3 秒用畫面上目前的單價、數量、加成重算一次「總扣款金額」。
   不論單價是被哪個動作改掉的（勾選、取消勾選、手動、自動帶入），總扣款金額最慢 0.3 秒內一定跟上。 */
setInterval(function(){
    try { if (D && D.order && $('#f_dtotal').length) calcTotalDeduct(); } catch (e) {}
}, 300);
/* 總扣款金額以「伺服器 AJAX 重新計算」的結果為準：核准單價、數量、加成任一個變動就送出，回來後覆寫欄位 */
/* 已勾選計入的製程／其他，列在扣款表格下方（三欄），方便一眼確認扣哪些 */
function renderSelList(){
    var items = [];
    (DEDUCT_ROWS || []).forEach(function(r){
        if (!Number(r.included)) return;
        var isProc = (r.kind || 'process') !== 'other';
        var a = parseFloat(r.amount), q = parseFloat(r.qty);
        if (isProc) {
            var u = (q > 0 && !isNaN(a)) ? Math.round(a / q * 100) / 100 : null;
            items.push({ sn: parseInt(r.bom_sn, 10) || 0, tag: String(r.bom_sn == null ? '' : r.bom_sn),
                         nm: (r.process_name || '') + (r.vendor_name ? '／' + r.vendor_name : ''), v: u, kind: 0 });
        } else {
            items.push({ sn: 99999, tag: '其他', nm: r.process_name || '', v: isNaN(a) ? null : a, kind: 1 });
        }
    });
    items.sort(function(x, y){ return (x.kind - y.kind) || (x.sn - y.sn); });
    var $w = $('#dSelWrap');
    if (!items.length) { $w.hide(); return; }
    var sum = 0; items.forEach(function(it){ if (it.kind === 0 && it.v != null) sum += it.v; });
    $('#dSelTtl').text('計入扣款的製程（' + items.length + ' 項）　製程單價合計 ' + fmtMoney(Math.round(sum * 100) / 100) + ' 元/PCS');
    // 排序同扣款表格：先填滿左欄再右欄（5 項以內 2 欄，超過 5 項才用 3 欄）
    var nI = items.length, sizes = [];
    if (nI <= 15) { for (var ci = 0; ci * 5 < nI; ci++) sizes.push(Math.min(5, nI - ci * 5)); }
    else { var bs = Math.floor(nI / 3); sizes = [bs + nI % 3, bs, bs]; }
    var cols = sizes.length, per = Math.max.apply(null, sizes), ordered = [], gp = 0;
    sizes.forEach(function(sz){ var col = items.slice(gp, gp + sz); gp += sz; while (col.length < per) col.push(null); ordered = ordered.concat(col); });
    items = ordered;
    $('#dSelGrid').css({ 'grid-template-columns': 'repeat(' + cols + ', minmax(0,1fr))', 'grid-template-rows': 'repeat(' + per + ', auto)', 'grid-auto-flow': 'column' });
    $('#dSelGrid').html(items.map(function(it){
        return '<div class="it" title=""' + esc(it.nm) + '"><span class="sn">' + esc(it.tag) + '</span>' + esc(it.nm)
             + '<b>' + (it.v == null ? '' : (it.v < 0 ? '-$' : '$') + fmtMoney(Math.abs(it.v))) + '</b></div>';
    }).join(''));
    $w.show();
}
function setUnitVal(v){
    $('#f_dunit').val(v);
    $('#f_dunit_view').text(v === '' || v == null ? '' : fmtMoney(v));
}
var DCALC_LAST = '', DCALC_TIMER = null, DCALC_VER = 'v6';
function ajaxTotal(){
    var u = $('#f_dunit').val(), q = $('#f_dqty').val(), r = $('#f_rate').val();
    var key = u + '|' + q + '|' + r;
    if (key === DCALC_LAST) return;
    DCALC_LAST = key;
    clearTimeout(DCALC_TIMER);
    DCALC_TIMER = setTimeout(function(){
        $.post(API, { action: 'deduct_calc', csrf: CSRF, id: OID, unit: u, qty: q, rate: r, ver: DCALC_VER,
                      shown: $('#f_dtotal').text(), ua: navigator.userAgent }, function(res){
            if (!res || !res.success) return;
            // 回來時單價、數量、加成又變了就丟掉這筆（會有下一筆）
            if ($('#f_dunit').val() + '|' + $('#f_dqty').val() + '|' + $('#f_rate').val() !== key) return;
            DTOTAL_NUM = res.total;
            $('#f_dtotal').text(res.total === null ? '' : fmtMoney(res.total));
            try { markDerived(); } catch (e) {}
        }, 'json');
    }, 120);
}
function fmtMoney(n){
    var p = String(n).split('.');
    p[0] = p[0].replace(/\B(?=(\d{3})+$)/g, ',');
    return p.join('.');
}
function calcTotalDeduct(uIn){
    var u = (uIn === undefined) ? parseFloat($('#f_dunit').val()) : uIn, q = parseFloat($('#f_dqty').val()), r = parseFloat($('#f_rate').val());
    if (!(r > 0)) r = 1;
    DTOTAL_NUM = (u > 0 && q > 0) ? Math.round(u * q * r * 100) / 100 : null;
    $('#f_dtotal').text(DTOTAL_NUM === null ? '' : fmtMoney(DTOTAL_NUM));   // 先把數字寫進欄位，不依賴其他函式
    try { $('#f_dtotal, #f_dunit, #f_dunit_view').toggleClass('neg', parseFloat($('#f_dunit').val()) < 0); markDerived(); } catch (e) { console.error(e); }
    ajaxTotal();
}
/* 跟開啟頁面時不同的「相對應金額」（單價、總扣款、製程小計、其他、合計）標橘黃底色，方便確認 */
var DTOTAL_NUM = null, DSUM_BASE = null, DSUM_CUR = null;
function markDerived(){
    if (!DSUM_BASE || !DSUM_CUR) return;
    var diff = function(a, b){ return !(Math.abs((a == null || isNaN(a) ? 0 : a) - (b == null || isNaN(b) ? 0 : b)) < 0.005); };
    var u = parseFloat($('#f_dunit').val());
    $('#f_dunit, #f_dunit_view').toggleClass('chg-in', diff(u, DSUM_BASE.unit));
    $('#f_dtotal').toggleClass('chg-in', diff(DTOTAL_NUM, DSUM_BASE.tot));
    $('#dSum .sv').each(function(){
        var k = $(this).data('k');
        $(this).toggleClass('chgv', diff(DSUM_CUR[k], DSUM_BASE[k]));
    });
}
$(document).on('input', '#f_rate, #f_dqty', calcSum);
/* 預設加成（生管可設）：前後端都限 1~3 倍，最多 4 位小數 */
$(document).on('click', '#btnRateDefault', function(){
    var v = $.trim($('#f_rate').val()), n = parseFloat(v);
    if (v === '' || isNaN(n)) { alert('請先填寫加成倍數（數字，例 1.1）'); return; }
    if (n < 1 || n > 3) { alert('預設加成要在 1 ~ 3 倍之間（例 1.1 表示 ×110%）'); return; }
    if (!confirm('要把「' + n + '」設成預設加成嗎？\n之後新開的異常單會帶入這個值，已存的單不受影響。')) return;
    post('rate_default_save', { rate: n }, function(res){
        D.rate_default = res.rate; $('#rateHint').text('目前預設：' + res.rate); toast('已設定預設加成 ' + res.rate);
    });
});
$(document).on('change', '.d-inc', function(){ DEDUCT_ROWS[$(this).data('i')].included = $(this).prop('checked') ? 1 : 0; renderDeduct(); });
$(document).on('input', '.d-amt', function(){ DEDUCT_ROWS[$(this).data('i')].amount = this.value; $(this).toggleClass('neg', parseFloat(this.value) < 0); calcSum(); });
// 製程列以「單價」輸入：金額＝單價×數量（四捨五入到分），跟下方 PCS 數量對得起來
$(document).on('input', '.d-unit', function(){
    var i = $(this).data('i'), r = DEDUCT_ROWS[i], u = parseFloat(this.value), q = parseFloat(r.qty);
    $(this).toggleClass('neg', u < 0);
    var $tp = $('.d-tp[data-i="' + i + '"]');
    if ($tp.length) { var tpv = parseFloat($tp.data('tp')); var diff = !isNaN(u) && !isNaN(tpv) && Math.abs(u - tpv) >= 0.005; $tp.toggleClass('tp-diff', diff).attr('title', diff ? '扣款單價已人工改成與移轉單價不同' : ''); }
    r.amount = isNaN(u) ? '' : (Math.round(u * q * 100) / 100);
    if (!isNaN(u) && u > 0 && !Number(r.included)) {   // 填了單價就自動勾選計入（沒移轉單的工序預設不計入）
        r.included = 1;
        $('.d-inc[data-i="' + i + '"]').prop('checked', true).closest('tr').removeClass('off');   // 不重畫整張表，避免打字到一半失去游標
    }
    $('.d-amtshow[data-i="' + i + '"]').text(r.amount === '' ? '' : Number(r.amount).toLocaleString());
    calcSum();
});
$(document).on('input', '.d-note', function(){ DEDUCT_ROWS[$(this).data('i')].note = this.value; });
$(document).on('input', '.d-nm', function(){ DEDUCT_ROWS[$(this).data('i')].process_name = this.value; });
$(document).on('click', '[data-drm]', function(){ DEDUCT_ROWS.splice(parseInt($(this).data('drm'), 10), 1); renderDeduct(); DEDUCT_DIRTY = true; deductBadge('dirty'); autoSave('deduct', function(){ saveDeduct(true); }); });
$('#btnAddOther').on('click', function(){
    DEDUCT_ROWS.push({ id:0, kind:'other', process_name:'', amount:'', note:'', included:1 });
    renderDeduct(); DEDUCT_DIRTY = true; deductBadge('dirty');
});
$('#btnAutoPreview').on('click', function(){
    if (!(D.order.bom_list || []).length) { alert('這張單沒有綁製令'); return; }
    $('#pvBody').html('載入中…'); openMask('pvMask');
    $.get(API, { action:'deduct_preview', id:OID }, function(res){
        if (!res || !res.success) { $('#pvBody').text('查詢失敗'); return; }
        if (!res.rows.length) { $('#pvBody').html('<div class="muted-help">這張製令目前沒有任何製程移轉憑單。</div>'); return; }
        var t = '<table class="dtb"><thead><tr><th>製令</th><th>站別</th><th>製程</th><th>廠商</th><th>移轉單號</th><th>數量</th><th>金額</th><th>備註</th></tr></thead><tbody>';
        var sum = 0;
        res.rows.forEach(function(r){
            sum += Number(r.amount) || 0;
            t += '<tr><td class="c">' + esc(r.bom_no || '') + '</td><td class="c">' + r.bom_sn + '</td><td>' + esc(r.process_name) + '</td><td>' + esc(r.vendor_name) + '</td>'
               + '<td class="c">' + esc(r.transfer_no) + '</td><td class="r">' + Number(r.qty).toLocaleString() + '</td>'
               + '<td class="r">' + Number(r.amount).toLocaleString() + '</td><td>' + esc(r.remark || '') + '</td></tr>';
        });
        t += '</tbody></table><div class="sumline">合計 <b>' + sum.toLocaleString() + '</b></div>';
        $('#pvBody').html(t);
    }, 'json');
});
$('#btnAutoFill').on('click', function(){
    if (!confirm('會用這張製令的製程移轉金額重建「製程」明細（手動加的「其他」列不受影響）。要繼續嗎？')) return;
    post('deduct_autofill', { id:OID }, function(res){ toast('已帶入 ' + res.count + ' 站'); });
});
function dnotifyCheck(){
    var v = $.trim($('#f_dnotify').val()), msg = '';
    if (v !== '') {
        var m = v.match(/^J-(\d{3})(\d{2})(\d{2})(\d{3})(?:\s.*)?$/);
        if (!m) msg = '通知扣款單號格式要是 J-民國年3碼＋月日4碼＋流水3碼，例如 J-1151030044';
        else { var mm = +m[2], dd = +m[3]; if (mm < 1 || mm > 12 || dd < 1 || dd > 31) msg = '單號裡的月日不正確（第 5~8 碼要是 MMDD）'; }
    }
    $('#f_dnotify').css('border-color', msg ? '#DD5138' : '');
    $('#dnotifyErr').text(msg).toggle(!!msg);
    return msg === '';
}
$(document).on('input blur', '#f_dnotify', dnotifyCheck);
function saveDeduct(silent, after){
    if (!dnotifyCheck()) { if (!silent) alert('通知扣款單號格式不正確，請修正後再儲存'); return; }
    post('deduct_save', { id:OID, rows: JSON.stringify(DEDUCT_ROWS), surcharge_rate:$('#f_rate').val(),
                          deduct_qty:$('#f_dqty').val(), deduct_unit_amt:$('#f_dunit').val(),
                          deduct_notify_no:$('#f_dnotify').val(), unit_manual: UNIT_MANUAL ? 1 : 0 },
        function(){ DEDUCT_DIRTY = false; deductBadge('saved', silent); savedAt('#savedDeduct'); if (!silent) toast('扣款明細已儲存'); if (after) after(); }, !!silent);
}
/* 扣款確認有改動、還沒存成功時，右下角明顯標示「未儲存」（自動存檔成功後消失；離開頁面前會提醒） */
var DEDUCT_DIRTY = false;
$(document).on('input change', '#secDeduct input, #secDeduct select, #secDeduct textarea', function(e){
    if ($(this).prop('readonly') || $(this).prop('disabled')) return;
    DEDUCT_DIRTY = true; deductBadge('dirty');
});
/* 右下角狀態：有改動未存＝紅「未儲存」；存好之後留著顯示「已於 hh:mm:ss 自動存檔」（直到下一次修改） */
function deductBadge(state, silent){
    var $b = $('#deductDirty');
    if (state === 'dirty') {
        $b.css('background', '#DD5138').text('● 未儲存（稍後自動存檔）').show();
    } else {
        var d = new Date(), p2 = function(n){ return (n < 10 ? '0' : '') + n; };
        $b.css('background', '#6B8E4E').text('✔ 已於 ' + p2(d.getHours()) + ':' + p2(d.getMinutes()) + ':' + p2(d.getSeconds()) + (silent ? ' 自動存檔' : ' 儲存')).show();
    }
}
$(window).on('beforeunload', function(){ if (DEDUCT_DIRTY) return '扣款確認還有未儲存的內容'; });
$('#btnSaveDeduct').on('click', function(){ saveDeduct(false); });
/* 「確認」：先存檔 → 後端檢查（單號格式、總扣款金額）→ 自動簽章（生管）並通知核准人員 → 畫面 AJAX 更新（不重新載入頁面） */
$(document).on('click', '#btnDnotifyConfirm', function(){
    var $b = $(this);
    if (!dnotifyCheck() || $.trim($('#f_dnotify').val()) === '') { alert('請先填寫格式正確的通知扣款單號'); return; }
    $b.prop('disabled', true);
    saveDeduct(true, function(){
        post('deduct_confirm', { id: OID }, function(res){
            $b.prop('disabled', false);
            toast('已確認，已自動簽章（生管）並通知核准人員');
        });
    });
    setTimeout(function(){ $b.prop('disabled', false); }, 8000);
});
$(document).on('click', '#deductDirty', function(){ saveDeduct(false); });
// 扣款確認自動存檔（約 0.7 秒），存好後右下角顯示「已於 hh:mm:ss 自動存檔」；金額都是畫面即時重算
$(document).on('change', '#secDeduct input, #secDeduct select', function(){
    if ($(this).prop('readonly') || $(this).prop('disabled')) return;
    autoSave('deduct', function(){ saveDeduct(true); });
});
$(document).on('input', '#secDeduct textarea', function(){ autoSave('deduct', function(){ saveDeduct(true); }, 1500); });
$('#btnSignPm').on('click', function(){ post('deduct_sign', { id:OID, who:'pm', clear: D.order.deduct_pm_at ? 1 : '' }); });
$('#btnSignQc').on('click', function(){ post('deduct_sign', { id:OID, who:'qc', clear: D.order.deduct_qc_at ? 1 : '' }); });
$('#btnApprove').on('click', function(){
    post('deduct_approve', { id:OID, clear: D.order.deduct_appr_at ? 1 : '',
                             deduct_unit_amt:$('#f_dunit').val(), deduct_qty:$('#f_dqty').val() });
});

/* ⑦ 結案：先顯示結案後會通知誰，決策者可加人，再確認結案 */
var CLOSE_PEOPLE = [];
function renderCloseList(list){
    $('#closeNotifyList').html((list || []).length ? list.map(function(r){
        return '<span style="display:inline-block;margin:2px 4px 2px 0;padding:3px 8px;border:1px solid var(--line);border-radius:12px;background:#FFF6E8;">'
            + esc(r.name || ('#' + r.id)) + ' <span class="muted-help">' + esc(r.why) + '</span>'
            + (r.fixed ? '' : ' <b class="cn-del" data-u="' + r.id + '" style="cursor:pointer;color:var(--coral);" title="移除">×</b>') + '</span>';
    }).join('') : '<span class="muted-help">依目前的決策，沒有需要通知的人員（可在下方加入）。</span>');
    window.CLOSE_LIST = list || [];
}
function closeSaveExtra(ids){
    post('close_notify_save', { id:OID, uids:JSON.stringify(ids) }, function(res){ renderCloseList(res.list); }, true);
}
function closeExtraIds(){ return (window.CLOSE_LIST || []).filter(function(r){ return !r.fixed; }).map(function(r){ return r.id; }); }
$('#btnClose2').on('click', function(){
    /* 相關單位意見：勾了部門卻還沒按「送出勾選的徵詢」＝這些單位根本沒收到通知，不能就這樣結案；
       已送出但還沒回覆的，後端 close 也會擋（要收到所有回覆才能結案） */
    var unsent = [], waiting = [];
    $('#askTb tbody tr[data-dept]').each(function(){
        var $tr = $(this);
        if ($tr.find('.ak-on').prop('checked') && !$tr.attr('data-flow')) unsent.push($.trim($tr.children('td').eq(1).text()));
    });
    ((D.order && D.order.rounds) || []).forEach(function(x){ if (x.status !== 'Returned' && x.status !== 'Voided') waiting.push(x.department_name || ''); });
    if (unsent.length) { alert('相關單位意見：「' + unsent.join('、') + '」已勾選但還沒送出徵詢。\n請先按「送出勾選的徵詢」，等所有單位回覆後再結案（或取消勾選）。'); return; }
    if (waiting.length) { alert('還有單位尚未回覆相關單位意見：' + waiting.join('、') + '。\n收到所有回覆後才能結案（也可先取消該輪徵詢）。'); return; }
    post('close_preview', { id:OID }, function(res){
        CLOSE_PEOPLE = res.people || [];
        $('#closeAddSel').html('<option value="">加入通知人員…</option>' + CLOSE_PEOPLE.map(function(p){ return '<option value="' + p.id + '">' + esc(p.label) + '</option>'; }).join(''));
        renderCloseList(res.list);
        openMask('closeMask');
    }, true);
});
$('#btnCloseAdd').on('click', function(){
    var u = Number($('#closeAddSel').val()); if (!u) return;
    if ((window.CLOSE_LIST || []).some(function(r){ return r.id === u; })) { toast('已在通知名單內'); return; }
    var ids = closeExtraIds(); ids.push(u); closeSaveExtra(ids);
});
$(document).on('click', '.cn-del', function(){
    var u = Number($(this).data('u'));
    closeSaveExtra(closeExtraIds().filter(function(x){ return x !== u; }));
});
$('#btnCloseGo').on('click', function(){
    var $b = $(this).prop('disabled', true);
    post('close', { id:OID }, function(res){
        $b.prop('disabled', false); closeMask('closeMask');
        toast(res.scrap_no ? ('已結案，報廢單號 ' + res.scrap_no) : '已結案');
    });
    setTimeout(function(){ $b.prop('disabled', false); }, 4000);
});
/* 料號圖面網址：有製令就帶 bom（才看得到該製令的 BOM 圖，與圖面查閱同一個畫面）；沒有製令才用料號主檔 pk */
function partViewerUrl(pk, partNo, bomNo){
    bomNo = String(bomNo || '').split(/[,，、\s]+/)[0] || '';
    if (partNo && /^[A-Za-z0-9\-]{3,40}$/.test(bomNo)) return '../pm/part_viewer.php?d_id=' + encodeURIComponent(partNo) + '&bom=' + encodeURIComponent(bomNo);
    return '../pm/part_viewer.php?' + (pk ? 'pk=' + encodeURIComponent(pk) : 'd_id=' + encodeURIComponent(partNo));
}
/* 可移動圖面檢視 */
function openPartViewer(pk, partNo){
    var url = partViewerUrl(pk, partNo, (D && D.order && D.order.bom_no) || '');
    $('#pvTitle').text(partNo || ''); $('#pvFrame').attr('src', url); $('#pvWin').show();
}
$('#partLink').on('click', function(e){ e.preventDefault(); openPartViewer($(this).data('pk'), $(this).data('no')); });
$('#pvX').on('click', function(){ $('#pvWin').hide(); $('#pvFrame').attr('src', 'about:blank'); });
(function(){
    var dr = null;
    $('#pvHd').on('mousedown', function(e){ var r = $('#pvWin')[0].getBoundingClientRect(); dr = { x:e.clientX - r.left, y:e.clientY - r.top }; $('#pvFrame').css('pointer-events', 'none'); e.preventDefault(); });
    $(document).on('mousemove', function(e){ if (dr) $('#pvWin').css({ left:(e.clientX - dr.x) + 'px', top:(e.clientY - dr.y) + 'px', right:'auto' }); })
               .on('mouseup', function(){ if (dr) { dr = null; $('#pvFrame').css('pointer-events', ''); } });
})();
$('#btnReopen').on('click', function(){
    if (!confirm('取消結案？（已配發的報廢單號不會收回）')) return;
    post('reopen', { id:OID }, function(){ toast('已取消結案'); });
});
$('#btnPrint').on('click', function(){ window.open('qa_abnormal_print.php?id=' + OID + '&auto=1', '_blank'); });
$('#btnPageHelp').on('click', function(){ openMask('helpUseMask'); });

/* 自動完成：製程／廠商／製令／IR */
function acSetup(inputSel, action, fmt, pick){
    var $in = $(inputSel), tmr = null, $list = $('<div class="ac-list"></div>').appendTo('body');
    function place(){
        var r = $in[0].getBoundingClientRect();
        $list.css({ left:r.left + 'px', top:(r.bottom + 2) + 'px', width:Math.max(r.width, 240) + 'px' });
    }
    $in.on('input focus', function(){
        // 唯讀／鎖定的欄位不要彈清單：客戶那一格只有「類別要求綁客戶」時才給挑
        if ($in.prop('readonly') || $in.prop('disabled')) { $list.hide(); return; }
        var kw = $in.val().trim();
        clearTimeout(tmr);
        tmr = setTimeout(function(){
            $.get(API, { action:action, kw:kw }, function(res){
                if (!res || !res.success || !res.rows.length) { $list.hide(); return; }
                $list.html(res.rows.map(function(r, i){ return '<div data-i="' + i + '">' + fmt(r) + '</div>'; }).join(''));
                $list.data('rows', res.rows); place(); $list.show();
            }, 'json');
        }, 220);
    });
    $list.on('mousedown', 'div', function(e){
        e.preventDefault();
        var rows = $list.data('rows') || [];
        pick(rows[$(this).data('i')]); $list.hide();
    });
    $in.on('blur', function(){ setTimeout(function(){ $list.hide(); }, 180); });
    $(window).on('scroll resize', function(){ if ($list.is(':visible')) place(); });
}
$(function(){
    $('#sidebar-menu').css('visibility', 'visible');
    acSetup('#f_proc', 'search_process',
        function(r){ return '<span class="hit">' + esc(r.ProcessNo) + '</span>　' + esc(r.ProcessName); },
        function(r){ $('#f_proc').val(r.ProcessName); $('#f_proc_no').val(r.ProcessNo); });
    acSetup('#f_vendor', 'search_vendor',
        function(r){ return '<span class="hit">' + esc(r.maker_id_no) + '</span>　' + esc(r.maker_id)
                            + (Number(r.internal) === 1 ? ' <span style="color:#C77C1A;">[廠內]</span>' : ''); },
        function(r){
            $('#f_vendor').val(r.maker_id); $('#f_vendor_id').val(r.maker_id_no);
            var isIn = Number(r.internal) === 1;
            $('#vendorNote').html(isIn ? '<span style="color:var(--amber-d);"><i class="fa fa-home"></i> 廠內加工廠商 — 可再指定部門與人員</span>' : '');
            $('#respPeopleBox').toggle(isIn);
            if (!isIn) { RESP = []; drawResp(); }
        });
    acSetup('#f_bom', 'search_bom',
        function(r){ return '<span class="hit">' + esc(r.bom) + '</span>　' + esc(r.d_id) + '　' + esc(r.Client_Name); },
        function(r){
            $('#f_bom').val(r.bom);
            BOM_OK = true; $('#bomErr').hide();
            $('#f_ir').val(''); $('#f_ir_id').val('');
            // 客戶與料號一律由來源覆蓋（存檔時後端會再以料號主檔解析一次，畫面只是先讓人看到）
            $('#f_client').val(r.Client_Name || '').prop('readonly', true);
            $('#clientSrc').text('（由製令自動綁定，存檔後以料號主檔的客戶為準）');
            $('#f_part').val(r.d_id || '').prop('readonly', true);
            $('#partSrc').text('（由製令自動綁定）');
            if (r.sqty) { $('#f_batch').val(r.sqty); refreshSampleHint(true); }
            applyCatBinds();      // 綁了製令之後客戶改由來源帶，客戶挑選器要收回去
        });
    acSetup('#f_ir', 'search_ir',
        function(r){ return '<span class="hit">' + esc(r.IR_no) + '</span>　' + esc(r.Client_name) + '　' + esc(r.d_id); },
        function(r){
            $('#f_ir').val(r.IR_no);
            $('#f_ir_id').val(r.IR_id);           // 同一個 IR 單號可能有好幾筆，一定要記住是哪一筆
            $('#irErr').hide();
            $('#f_client').val(r.Client_name || '').prop('readonly', true);
            $('#clientSrc').text('（由客退單自動綁定，存檔後以料號主檔的客戶為準）');
            $('#f_part').val(r.d_id || '').prop('readonly', true);
            $('#partSrc').text('（由客退單自動綁定）');
            if (r.Qty) { $('#f_batch').val(r.Qty); refreshSampleHint(true); }
            applyCatBinds();
        });
    // 客戶主檔挑選（類別「客訴」這種只綁客戶的單用）——存的是客戶編號，不是打進去的那串字
    acSetup('#f_client', 'search_client',
        function(r){ return '<span class="hit">' + esc(r.customer_id) + '</span>　' + esc(r.customer)
            + (r.customer_full && r.customer_full !== r.customer ? '　<span class="muted-help">' + esc(r.customer_full) + '</span>' : '')
            + (Number(r.is_inactive) ? '　<span class="muted-help">（已停用）</span>' : ''); },
        function(r){
            $('#f_client').val(r.customer || '');
            $('#f_client_id').val(r.customer_id || '');
            $('#clientErr').hide();
            $('#clientSrc').text('（已綁客戶主檔：' + (r.customer_id || '') + '）');
            saveHead(true);       // 挑完就存（這一格是 acSetup 填的，不會觸發 change 自動存檔）
        });
    load();
});

function toast(msg){
    var $t = $('#egToast');
    if (!$t.length) $t = $('<div id="egToast" style="position:fixed;left:50%;transform:translateX(-50%);bottom:40px;'
        + 'background:#4A3524;color:#fff;padding:8px 18px;border-radius:18px;z-index:10600;font-size:14px;display:none;"></div>').appendTo('body');
    $t.text(msg).fadeIn(120);
    clearTimeout($t.data('t'));
    $t.data('t', setTimeout(function(){ $t.fadeOut(200); }, 1800));
}
</script>
<div id="deductDirty" style="display:none;position:fixed;right:20px;bottom:24px;z-index:99999;background:#DD5138;color:#fff;font-weight:bold;font-size:15px;padding:10px 18px;border-radius:6px;box-shadow:0 2px 10px rgba(0,0,0,.35);cursor:pointer;" title="扣款確認的存檔狀態（點一下立即儲存）">● 未儲存</div>
</body>
</html>
