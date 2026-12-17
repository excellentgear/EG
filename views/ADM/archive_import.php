<?php
/**
 * 歷史檔案匯入 —— 2026-12-15
 * 把舊公告／舊會議記錄／舊版 AS 文件的掃描檔（PDF 或圖片）批次放回網頁，各自出現在原本的模組裡查詢
 * （公告清單、會議紀錄管理、AS 文件的歷史版本），不另開一個總歷史頁。
 * 儲存邏輯與設計理由見 src/common/archive_import_lib.php 檔頭。
 */
session_start();
if (!isset($_SESSION['userName'])) {
    $_SESSION['lastpage'] = "../../views/ADM/archive_import.php";
    header("Location:../../index.php");
    exit;
}
include_once '../../src/common/_config.php';
include_once '../../src/common/DBConnection.php';   // 側欄選單 include 需要這個 class
$db = (new DBConnection())->getPDO();
if (empty($_SESSION['ai_csrf'])) $_SESSION['ai_csrf'] = bin2hex(random_bytes(16));
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>歷史檔案匯入</title>
    <link href="../../resource/css/bootstrap.css" rel="stylesheet">
    <link href="../../resource/css/font-awesome.css" rel="stylesheet">
    <link href="../../resource/css/nprogress.css" rel="stylesheet">
    <link href="../../resource/css/custom.css" rel="stylesheet">
    <style>
        #sidebar-menu { visibility: hidden; }
        .right_col .page-title { margin:8px 0 4px; overflow:hidden; clear:both; }
        .page-help-btn { height:30px; font-size:13px; padding:0 12px; border:1px solid #d98a33; border-radius:15px; background:#F0A24B; color:#fff; cursor:pointer; }
        .page-help-btn:hover { background:#d98a33; }
        .help-doc { font-size:13px; color:#5b3a1e; line-height:1.75; }
        .help-doc h4 { color:#8A5A2B; border-bottom:2px solid #F7E0BD; padding-bottom:3px; margin:14px 0 6px; font-size:15px; }
        .help-doc h4:first-child { margin-top:0; }
        .help-doc ul { margin:4px 0 8px; padding-left:20px; }
        .help-doc .tip { background:#FFF7E8; border:1px dashed #F0A24B; border-radius:6px; padding:6px 10px; margin:6px 0; }
        .ai-tabs { display:flex; gap:4px; margin:10px 0 0; border-bottom:2px solid #F0A24B; flex-wrap:wrap; }
        .ai-tab { padding:7px 16px; border:1px solid #F0D9B5; border-bottom:none; border-radius:6px 6px 0 0; background:#FFF7E8; color:#5b3a1e; cursor:pointer; font-size:13px; text-decoration:none !important; }
        .ai-tab:hover { background:#F7E0BD; }
        .ai-tab.on { background:#F0A24B; color:#fff; font-weight:bold; border-color:#F0A24B; }
        .ai-tag { display:inline-block; font-size:11px; line-height:16px; padding:0 6px; border-radius:8px; background:#F0A24B; color:#fff; }
        .ai-cnt { font-size:12px; opacity:.9; }
        .ai-bar { display:flex; flex-wrap:wrap; gap:8px; align-items:center; justify-content:space-between; margin-bottom:8px; }
        .ai-pager { display:flex; align-items:center; gap:6px; font-size:13px; color:#5b3a1e; }
        .ai-role { display:inline-block; font-size:11px; line-height:16px; padding:0 6px; border-radius:8px; text-decoration:none; }
        .ai-role.main { background:#DD5138; color:#fff; } .ai-role.sub { background:#F7E0BD; color:#6b4a1e; }
        .ai-grp { margin-bottom:5px; } .ai-sub { margin-left:16px; } .ai-orph { font-size:12px; color:#8a6d3b; margin:2px 0; }
        .ai-file { display:inline-block; margin:1px 6px 1px 0; font-size:12px; word-break:break-all; }
        .ai-card { background:#fff; border:1px solid #F0D9B5; border-radius:8px; padding:12px 14px; margin:10px 0; }
        .ai-card h5 { margin:0 0 8px; color:#8A5A2B; font-weight:bold; }
        .ai-bulk { display:flex; flex-wrap:wrap; gap:8px; align-items:center; }
        .ai-bulk label { margin:0; font-weight:normal; color:#5b3a1e; font-size:13px; }
        .ai-tbl { width:100%; border-collapse:collapse; font-size:13px; }
        .ai-tbl th { background:#F7E0BD; color:#5b3a1e; padding:6px 6px; text-align:left; white-space:nowrap; border:1px solid #F0D9B5; }
        .ai-tbl td { padding:5px 6px; border:1px solid #F0D9B5; vertical-align:top; }
        .ai-tbl tr.merged td { background:#FFF7E8; color:#8a7355; }
        .ai-tbl tr.ok td { background:#EDF6E3; }
        .ai-tbl tr.err td { background:#FDEBE6; }
        .ai-tbl input[type=text], .ai-tbl input[type=date], .ai-tbl select { width:100%; height:28px; padding:2px 6px; font-size:13px; }
        .ai-tbl select[multiple] { height:84px; }
        .ai-fn { word-break:break-all; max-width:210px; }
        .ai-fn a.f-prev { cursor:pointer; text-decoration:underline; }
        .dept-btns { display:flex; flex-wrap:wrap; gap:4px; margin-top:3px; max-width:340px; }
        .dp-btn { border:1px solid #D9B98A; background:#fff; color:#5b3a1e; border-radius:14px; padding:1px 10px; font-size:12px; cursor:pointer; user-select:none; }
        .dp-btn:hover { background:#FBF0DC; }
        .dp-btn.on { background:#F0A24B; border-color:#C77F25; color:#3a2410; font-weight:bold; }
        .dp-btn.on::before { content:'✓ '; }
        .pt-chip { border:1px solid #C77F25; background:#F0A24B; color:#3a2410; border-radius:14px; padding:1px 10px; font-size:12px; cursor:pointer; font-weight:bold; }
        .pt-chip:hover { background:#DD5138; color:#fff; }
        .pt-list { max-height:150px; overflow:auto; border:1px solid #E5D3B3; border-radius:4px; background:#fff; margin-top:2px; }
        .pt-list:empty { display:none; }
        .pt-item { padding:2px 8px; font-size:12px; cursor:pointer; border-bottom:1px solid #F5ECDD; }
        .pt-item:hover { background:#FBF0DC; }
        .dp-sel { font-size:11.5px; color:#5b3a1e; margin-top:2px; }
        .ai-msg { font-size:12px; margin-top:3px; }
        .ai-msg.bad { color:#DD5138; } .ai-msg.good { color:#4f7a2a; }
        .ai-err { border-color:#DD5138 !important; background:#FDEBE6 !important; }
        .m-mask { position:fixed; inset:0; background:rgba(60,35,10,.45); z-index:10050; display:none; align-items:center; justify-content:center; }
        .m-mask.show { display:flex !important; }  /* Bootstrap3 的 .show{display:block!important} 會蓋掉 flex，跳窗就跑到左上角 */
        .m-box { background:#fff; border-radius:8px; max-width:92vw; max-height:88vh; display:flex; flex-direction:column; width:760px; }
        .m-head { padding:10px 14px; background:#F7E0BD; color:#5b3a1e; font-weight:bold; display:flex; justify-content:space-between; }
        .m-head .x { cursor:pointer; }
        .m-body { padding:12px 16px; overflow:auto; }
        .m-foot { padding:8px 14px; text-align:right; border-top:1px solid #F0D9B5; }
        .sc-preset { background:#FFF7E8; border:1px dashed #F0A24B; border-radius:6px; padding:6px 10px; margin-bottom:8px; font-size:13px; color:#5b3a1e; }
        .sc-preset b { margin-right:4px; }
        .sc-dept { border:1px solid #F0D9B5; border-radius:6px; padding:6px 10px; margin-bottom:6px; }
        .sc-dept label { font-weight:normal; margin:0 12px 0 0; color:#5b3a1e; }
        .sc-pos { margin:4px 0 0 18px; display:flex; flex-wrap:wrap; gap:2px 0; }
    </style>
</head>
<body class="nav-sm">
<div class="container body">
<div class="main_container">
    <?php include '../partPage/sideAndTopBarMenu.html' ?>
    <div class="right_col" role="main">
        <div class="page-title" style="display:flex;align-items:center;flex-wrap:wrap;">
            <h3 style="margin:0;color:#8A5A2B;"><i class="fa fa-archive"></i> 歷史檔案匯入</h3>
            <button id="btnPageHelp" class="page-help-btn" style="margin-left:auto;"><i class="fa fa-question-circle"></i> 使用說明</button>
        </div>
        <div id="noPerm" class="alert alert-warning" style="display:none;">你沒有任何類型的匯入權限（公告管理員／會議紀錄管理員／AS 文件管理員）。</div>

        <div id="mainArea" style="display:none;">
        <div class="ai-tabs" id="aiTabs"></div>
        <div id="paneList" style="display:none;">
            <div class="ai-card">
                <div class="ai-bar">
                    <div><input type="text" id="impKw" class="form-control input-sm" placeholder="搜尋名稱、編號、檔名…" style="width:260px;display:inline-block;" data-eg-skip>
                         <button class="btn btn-default btn-sm" id="impCancel" title="清除關鍵字，顯示全部"><i class="fa fa-times"></i> 取消</button></div>
                    <div class="ai-pager"><span id="impTotal"></span>
                        每頁 <select id="impSize" class="form-control input-sm" style="width:70px;display:inline-block;"><option>10</option><option>20</option><option>50</option></select>
                        <button class="btn btn-default btn-xs" id="impPrev">‹ 上一頁</button><span id="impPg"></span><button class="btn btn-default btn-xs" id="impNext">下一頁 ›</button></div>
                </div>
                <div style="overflow-x:auto;"><table class="ai-tbl"><thead id="impHead"></thead><tbody id="impBody"></tbody></table></div>
            </div>
        </div>
        <div id="paneImport">
        <div class="ai-card">
            <h5>① 選擇檔案（PDF、Word、Excel、jpg、png 等圖片，可一次多選）</h5>
            <input type="file" id="fileInput" multiple accept=".pdf,.doc,.docx,.xls,.xlsx,.jpg,.jpeg,.png,.gif,.webp,.bmp" style="display:inline-block;">
            <button class="btn btn-warning btn-sm" id="btnAdd"><i class="fa fa-plus"></i> 加入清單</button>
            <span class="text-muted" style="font-size:12px;">檔名（不含副檔名）會直接當作名稱；檔名<b>前面或後面</b>有日期（20240315、2024-03-15、113.03.15、1130315，可包在括號裡）會自動帶入日期，並<b>從名稱中拿掉</b>。</span>
        </div>

        <div class="ai-card" id="bulkCard" style="display:none;">
            <h5>② 套用到全部（只影響尚未匯入、非「併入」的列）</h5>
            <div class="ai-bulk">
                <label>類型 <select id="bkType" class="form-control input-sm" style="width:130px;display:inline-block;"></select></label>
                <label>日期 <input type="date" id="bkDate" class="form-control input-sm" style="width:150px;display:inline-block;" max="9999-12-31"></label>
                <label>對象 <select id="bkTarget" class="form-control input-sm" style="width:120px;display:inline-block;">
                    <option value="all">全體</option><option value="dept">指定部門</option></select></label>
                <span id="bkDeptWrap" style="display:none;"><span id="bkDepts" class="dept-btns" style="display:inline-flex;vertical-align:top;"></span></span>
                <label>公告到期日 <input type="date" id="bkEnd" class="form-control input-sm" style="width:150px;display:inline-block;" max="9999-12-31" title="留空＝不變更；各列可再個別修改，到期日留空＝長期"></label>
                <label>會議可看範圍 <select id="bkPreset" class="form-control input-sm" style="width:190px;display:inline-block;"><option value="">套用已存名單…</option></select>
                    <button type="button" class="btn btn-default btn-xs" id="bkScope"><i class="fa fa-users"></i> 自行選擇</button> <span id="bkScopeTxt" class="text-muted" style="font-size:12px;"></span></label>
                <label>AS 用途 <select id="bkPurpose" class="form-control input-sm" style="width:190px;display:inline-block;"><option value="">（不變更）</option></select></label>
                <button class="btn btn-default btn-sm" id="btnBulk">套用</button>
                <span class="text-muted" style="font-size:12px;">AS 文件要逐列選對應的文件編號；「對象」只影響公告，會議用右邊的範圍。</span>
            </div>
        </div>

        <div class="ai-card" id="listCard" style="display:none;">
            <h5>③ 逐筆確認 <span class="text-muted" style="font-weight:normal;font-size:12px;">（一份文件掃成好幾張圖時，勾「併入上一筆」把它們歸成同一份）</span></h5>
            <div style="overflow-x:auto;">
            <table class="ai-tbl">
                <thead><tr><th style="width:62px;">併入<br>上一筆</th><th>檔案</th><th style="width:110px;">類型</th><th style="width:210px;">名稱</th><th style="width:140px;">日期</th><th style="width:250px;">對象／對應文件</th><th style="width:46px;"></th></tr></thead>
                <tbody id="rows"></tbody>
            </table>
            </div>
            <div style="margin-top:10px;">
                <button class="btn btn-success" id="btnImport"><i class="fa fa-upload"></i> 開始匯入</button>
                <span id="sumMsg" style="margin-left:10px;font-size:13px;"></span>
            </div>
        </div>
        </div>
        </div>
    </div>
</div>
</div>

<div class="m-mask" id="prevMask"><div class="m-box" style="width:980px;height:88vh;">
    <div class="m-head"><span id="prevTitle">檔案預覽</span><span class="x" onclick="closePrev()"><i class="fa fa-times"></i></span></div>
    <div class="m-body" id="prevBody" style="flex:1 1 auto;padding:0;background:#f4efe6;display:flex;align-items:center;justify-content:center;overflow:auto;"></div>
</div></div>

<div class="m-mask" id="pickMask"><div class="m-box" style="width:820px;">
    <div class="m-head"><span id="pickTitle">選擇要併入的已匯入資料</span><span class="x" onclick="$('#pickMask').removeClass('show')"><i class="fa fa-times"></i></span></div>
    <div class="m-body">
        <div style="display:flex;gap:8px;margin-bottom:8px;">
            <input type="text" id="pickKw" class="form-control input-sm" placeholder="搜尋名稱、編號、檔名…" data-eg-skip>
            <button class="btn btn-default btn-sm" id="pickSearch"><i class="fa fa-search"></i></button></div>
        <table class="ai-tbl"><thead id="pickHead"></thead><tbody id="pickBody"></tbody></table>
        <div class="ai-pager" style="justify-content:flex-end;margin-top:6px;"><span id="pickTotal"></span>
            <button class="btn btn-default btn-xs" id="pickPrev">‹ 上一頁</button><span id="pickPg"></span><button class="btn btn-default btn-xs" id="pickNext">下一頁 ›</button></div>
    </div>
</div></div>

<div class="m-mask" id="appendMask"><div class="m-box" style="width:620px;">
    <div class="m-head"><span>追加檔案到已匯入的資料</span><span class="x" onclick="$('#appendMask').removeClass('show')"><i class="fa fa-times"></i></span></div>
    <div class="m-body">
        <div style="margin-bottom:8px;">加入到：<b id="appendName"></b></div>
        <input type="file" id="appendFile" multiple accept=".pdf,.doc,.docx,.xls,.xlsx,.jpg,.jpeg,.png,.gif,.webp,.bmp">
        <div style="margin-top:8px;">這些檔案是：
            <label style="font-weight:normal;margin:0 10px;"><input type="radio" name="appendRole" value="attach" checked> 附件（原本這份文件的附檔）</label>
            <label style="font-weight:normal;"><input type="radio" name="appendRole" value="main"> 主檔案（可以有多個）</label>
            <div id="appendParentWrap" style="margin-top:6px;">附件屬於：<select id="appendParent" class="form-control input-sm" style="display:inline-block;width:auto;max-width:380px;" data-eg-skip></select></div></div>
        <div class="text-muted" style="font-size:12px;margin-top:6px;">可一次選多個檔案（PDF、Word、Excel 或圖片，單檔 50MB）。檔名與已匯入過的完全相同者會被擋下。</div>
        <div id="appendMsg" class="ai-msg" style="margin-top:8px;"></div>
    </div>
    <div class="m-foot"><button class="btn btn-default btn-sm" onclick="$('#appendMask').removeClass('show')">關閉</button>
        <button class="btn btn-success btn-sm" id="appendGo"><i class="fa fa-upload"></i> 上傳並加入</button></div>
</div></div>

<div class="m-mask" id="scopeMask"><div class="m-box" style="width:760px;">
    <div class="m-head">選擇可看這份會議記錄的部門／職稱<span class="x" onclick="$('#scopeMask').removeClass('show')"><i class="fa fa-times"></i></span></div>
    <div class="m-body">
        <div class="text-muted" style="font-size:12px;margin-bottom:6px;">勾「全部職稱」＝該部門所有人；只勾職稱＝<b>該部門</b>且<b>是那個職稱</b>的人才看得到（兼任逐一判定）。管理員與具「檢視全部會議」權限者一律看得到。</div>
        <div class="sc-preset">
            <b>已存名單</b>
            <select id="scopePreset" class="form-control input-sm" style="width:200px;display:inline-block;"><option value="">— 選擇名單 —</option></select>
            <button class="btn btn-default btn-xs" id="presetApply">套用</button>
            <button class="btn btn-default btn-xs" id="presetDel" title="刪除所選名單"><i class="fa fa-trash"></i></button>
            <span style="margin-left:14px;">目前勾選另存為</span>
            <input type="text" id="presetName" class="form-control input-sm" maxlength="60" placeholder="名單名稱（自行命名，同名會覆蓋）" style="width:230px;display:inline-block;">
            <button class="btn btn-success btn-xs" id="presetSave"><i class="fa fa-save"></i> 儲存名單</button>
            <span id="presetMsg" style="font-size:12px;margin-left:6px;"></span>
        </div>
        <input type="text" id="scopeFilter" class="form-control input-sm" placeholder="輸入部門名稱篩選…" style="margin-bottom:8px;">
        <div id="scopeList"></div>
    </div>
    <div class="m-foot"><span id="scopeCnt" class="text-muted" style="float:left;font-size:12px;margin-top:6px;"></span>
        <button class="btn btn-default btn-sm" id="scopeClear">清除全部</button>
        <button class="btn btn-warning btn-sm" id="scopeOk">確定</button></div>
</div></div>

<div class="m-mask" id="helpUseMask"><div class="m-box">
    <div class="m-head">歷史檔案匯入 — 使用說明<span class="x" onclick="$('#helpUseMask').removeClass('show')"><i class="fa fa-times"></i></span></div>
    <div class="m-body help-doc">
        <h4>這個頁面做什麼</h4>
        <p>把舊公告、舊會議記錄、舊版 AS 文件的<b>掃描檔（PDF 或圖片）</b>放回網頁。匯入後<b>不會另外集中在一個歷史頁</b>，而是出現在各自原本的地方查詢：</p>
        <ul>
            <li><b>公告</b>：出現在公告清單，標題前來源顯示「歷史檔案」，可用關鍵字、對象搜尋，點開看附件。</li>
            <li><b>會議記錄</b>：出現在會議紀錄管理清單，內容是掃描檔附件。</li>
            <li><b>AS 文件</b>：要選<b>對應的 AS 文件編號（程序書／表單）</b>與<b>用途</b>（已作廢舊文件／文件紀錄／舊程序書含已作廢），版次標籤選填。出現在該份文件的「歷史版本」跳窗最下方「歷史掃描檔」，不影響現行版次與列印版次。</li>
            <li><b>內部稽核、管理審查的舊文件</b>（稽核報告、管理審查表、通知單、查檢表…）：選「會議記錄」。勾「同時列入內部稽核查詢」的（檔名含「稽核」預設會勾），也會出現在<b>內部稽核頁的「歷史掃描檔」</b>分頁；內稽事前／結束會議上的附件也一併列在那裡。</li>
        </ul>
        <h4>查看已匯入的資料</h4>
        <ul><li>頁面上方的分頁：<b>匯入</b>／<b>已匯入公告</b>／<b>已匯入會議記錄</b>／<b>已匯入 AS 文件舊版</b>（只顯示你有權限的類型，括號是筆數）。</li>
            <li>可用關鍵字搜尋名稱、編號、檔名；點檔名直接開啟預覽；每頁 10／20／50 筆。</li>
            <li>最右邊的 <b>＋</b> 可以<b>追加檔案</b>到那一筆（同一份文件的檔案不是同一次上傳時用）；垃圾桶可刪除該筆（含檔案，會留下刪除紀錄）；刪除後可以重新匯入同名檔案。</li></ul>
        <h4>操作步驟</h4>
        <ul>
            <li>選好檔案按「加入清單」，每個檔案一列。</li>
            <li>逐列選<b>類型</b>、確認<b>名稱</b>與<b>日期</b>；公告與會議要選<b>對象（全體或部門）</b>，AS 舊版要選<b>對應文件</b>與版次標籤。</li>
            <li>檔案要加到<b>先前已匯入的那一筆</b>（不是同一次上傳的）：在列上按類型下方的「併入已匯入的…」挑一筆，匯入時就會加到它的附件，不另建新的一筆。</li>
            <li>同一份文件掃成多張圖片時，第 2 張起勾「併入上一筆」，會歸入同一份。</li>
            <li>檔名含「公告」會自動設成公告、含「會議」「管理審查」「稽核」自動設成會議記錄（可再改）；清單依檔名排序。</li>
            <li><b>檔名完全相同（含日期相同）會被擋下並跳出提示</b>：清單裡已有、或先前已匯入過的同名檔案都不會再加入；要重新匯入請先把舊的那筆刪掉。</li>
            <li>檔案多、類型相同時，用「套用到全部」一次設定。</li>
            <li>按「開始匯入」，每筆結果會顯示在該列；失敗的可修正後再按一次（成功的不會重複匯入）。</li>
        </ul>
        <h4>重要提醒</h4>
        <div class="tip">日期必須早於今天（這裡是匯入歷史檔案，不是發新公告）。歷史公告不會觸發通知、也不會在任何人身上顯示為未閱。</div>
        <ul>
            <li>會議記錄的可看範圍＝「部門＋職稱」：按「選擇可看的部門／職稱」，勾<b>全部職稱</b>＝該部門所有人；只勾某職稱＝該部門<b>且</b>是那個職稱的人（兼任逐一判定）。沒選＝只有管理員與具「檢視全部會議」權限者看得到。</li>
            <li>範圍視窗上方可把目前勾選<b>另存成名單</b>（名稱自取），之後從「已存名單」一鍵套用再微調；名單所有匯入者共用，同名會覆蓋。</li>
            <li>公告的<b>到期日</b>＝公告的結束日期，<b>留空＝長期</b>；不可早於公告日期。</li>
            <li>匯入的公告與會議，<b>發布人／記錄人一律顯示「歷史檔案」</b>。</li>
            <li>你只會看到自己有權限匯入的類型（公告管理員／會議紀錄管理員／AS 文件管理員）。</li>
            <li>單檔上限 50MB。</li>
        </ul>
    </div>
    <div class="m-foot"><button class="btn btn-warning btn-sm" onclick="$('#helpUseMask').removeClass('show')">我知道了</button></div>
</div></div>

<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/fastclick.js"></script>
<script src="../../resource/js/nprogress.js"></script>
<script src="../../resource/js/custom.min.js"></script>
<script src="../../resource/js/eg_date_fmt.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_date_fmt.js') ?>"></script>
<script src="../../resource/js/eg_input_rules.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_input_rules.js') ?>"></script>
<script>
$(document).ready(function(){
    var $am = $('#sidebar-menu .nav.side-menu > li.active');
    if ($am.length) { $am.removeClass('active').find('ul.child_menu').hide(); $am.find('li.current-page').removeClass('current-page'); }
    $('#sidebar-menu').css('visibility','visible');
});

var API = '../../src/store/ArchiveImport_API.php';
var CSRF = <?= json_encode($_SESSION['ai_csrf']) ?>;
var META = null;
var ROWS = [];          // {file, type, title, date, merge, target, depts[], doc_id, ver, state:'', msg:''}
var TYPE_NAME = {announce:'公告', contact:'聯絡單', meeting:'會議記錄', asdoc:'AS文件'};
var TODAY = new Date().toISOString().substring(0,10);

function esc(s){ return $('<div>').text(s==null?'':String(s)).html(); }
function allowedTypes(){ var t=[]; ['announce','contact','meeting','asdoc'].forEach(function(k){ if (META.perms[k]) t.push(k); }); return t; }

/* 檔名 → [名稱, 日期]（與後端 ai_parse_filename 同規則，供即時帶入；後端仍會再驗日期）
   日期可在檔名「後方」（品質會議 20240315、品質會議_2024-03-15、品質會議(113.03.15)）或「前方」，
   找到就帶入並從名稱裡拿掉。前後不能緊接其他數字（避免把料號當日期）。 */
var DATE_FORMS = [
    {re:'(?<!\\d)(\\d{4})[-.\\/]?(\\d{2})[-.\\/]?(\\d{2})(?!\\d)', roc:false},
    {re:'(?<!\\d)(\\d{3})[-.\\/](\\d{1,2})[-.\\/](\\d{1,2})(?!\\d)', roc:true},
    {re:'(?<!\\d)(\\d{3})(\\d{2})(\\d{2})(?!\\d)', roc:true}];
function validYMD(y,m,d){ if (y<1990||y>2100) return false; var t=new Date(y,m-1,d); return t.getFullYear()===y && t.getMonth()===m-1 && t.getDate()===d; }
function parseName(fn){
    var base = fn.replace(/\.[^.]+$/, '').trim();
    var TRIM = /^[\s_\-　(\[（【)\]）】]+|[\s_\-　(\[（【)\]）】]+$/g;
    var where = ['tail','head'];
    for (var pi=0; pi<2; pi++) for (var fi=0; fi<DATE_FORMS.length; fi++) {
        var F = DATE_FORMS[fi];
        var rx = where[pi]==='tail'
            ? new RegExp('^(.*?)[\\s_\\-　(\\[（【]*' + F.re + '[)\\]）】]*$')
            : new RegExp('^[(\\[（【]*' + F.re + '[)\\]）】]*[\\s_\\-　]*(.*)$');
        var m = base.match(rx); if (!m) continue;
        var a = where[pi]==='tail' ? [m[2],m[3],m[4]] : [m[1],m[2],m[3]], title = where[pi]==='tail' ? m[1] : m[4];
        var y = +a[0] + (F.roc ? 1911 : 0), mo = +a[1], d = +a[2];
        if (!validYMD(y,mo,d)) continue;
        title = title.replace(TRIM, '');
        return [(title || base).substring(0,100), y+'-'+('0'+mo).slice(-2)+'-'+('0'+d).slice(-2)];
    }
    return [base.substring(0,100), ''];
}
/* 類型為 AS文件時：檔名開頭若是「AS文件編號 版次 日期」，自動對應文件並記下版次（只填空白欄位，不蓋掉手動選的） */
function autoAsdoc(r){
    if (r.type !== 'asdoc') return;
    var t = parseName(r.file.name)[0];
    var m = t.match(/^([A-Za-z0-9]+(?:-[A-Za-z0-9]+)+)(?:[\s_　]+(\S{1,30}))?/);
    if (!m) return;
    var no = m[1].toUpperCase();
    var d = (META.as_docs || []).filter(function(x){ return String(x.doc_no).toUpperCase() === no; })[0];
    if (!d) return;
    if (!r.doc_id) r.doc_id = String(d.id);
    if (!r.ver && m[2]) r.ver = m[2];
}
/* 聯絡單單號：檔名裡的 IO（或 OI）＋10 位數字（民國年3碼＋MMDD＋流水3碼）。日期與單號無關，另外從檔名取日期。
   回傳 [單號, 拿掉單號後的檔名]；沒有就 ['', 原檔名] */
function splitContactNo(fn){
    var m = fn.match(/(?<![A-Za-z0-9])((?:IO|OI)\d{10})(?!\d)/i);
    return m ? [m[1].toUpperCase(), fn.replace(m[1], ' ')] : ['', fn];
}
function deptName(id){ var r=META.depts.filter(function(d){return String(d.id)===String(id);})[0]; return r?r.name:('#'+id); }
function posName(did,pid){ var r=((META.positions||{})[did]||[]).filter(function(p){return String(p.id)===String(pid);})[0]; return r?r.name:('#'+pid); }
function scopeText(toks){
    var t=(toks||[]).map(function(x){ var q=String(x).split(':'); return q.length===2 ? deptName(q[0])+' '+posName(q[0],q[1]) : deptName(q[0])+'（全部職稱）'; }).join('、');
    return t.length>46 ? t.substring(0,46)+'…' : t;
}

function deptBtns(sel){
    return META.depts.map(function(d){ return '<span class="dp-btn'+((sel||[]).indexOf(String(d.id))>-1?' on':'')+'" data-d="'+d.id+'">'+esc(d.name)+'</span>'; }).join('');
}
function btnVals($c){ return $c.find('.dp-btn.on').map(function(){ return String($(this).data('d')); }).get(); }
function deptSelText(ids){ return ids.length ? '已選 '+ids.length+' 個：'+ids.map(deptName).join('、') : '尚未選擇部門'; }
$(document).on('click', '.dp-btn', function(){
    var $w = $(this).closest('.dept-btns'); if ($w.hasClass('dis')) return;
    $(this).toggleClass('on'); $w.next('.dp-sel').text(deptSelText(btnVals($w)));
    // 聯絡單：選了部門就自動取消「全體」（全體＝所有人，與指定部門互斥）
    if ($w.hasClass('f-depts') && $(this).hasClass('on')) $(this).closest('td').find('.sc-tg[data-k="all"]').removeClass('on');
});
// 聯絡單：選「全體」時清掉已選部門
$(document).on('click', '.sc-tg[data-k="all"]', function(){
    if (!$(this).hasClass('on')) return;
    var $d = $(this).closest('td').find('.f-depts');
    $d.find('.dp-btn.on').removeClass('on'); $d.next('.dp-sel').text(deptSelText([]));
});
function deptOpts(sel){
    return META.depts.map(function(d){ return '<option value="'+d.id+'"'+((sel||[]).indexOf(String(d.id))>-1?' selected':'')+'>'+esc(d.name)+'</option>'; }).join('');
}

function typeCell(r, dis){
    return '<td><select class="f-type"'+dis+'>'+allowedTypes().map(function(k){ return '<option value="'+k+'"'+(r.type===k?' selected':'')+'>'+TYPE_NAME[k]+'</option>'; }).join('')+'</select>'
        + (dis ? '' : '<div style="margin-top:3px;"><a href="#" class="f-pick btn btn-xs btn-warning" style="font-size:11px;"><i class="fa fa-plus-circle"></i> 追加到已匯入的資料…</a></div>') + '</td>';
}
function render(){
    var $tb = $('#rows').empty();
    ROWS.forEach(function(r, i){
        var cls = r.state==='ok' ? 'ok' : (r.state==='err' ? 'err' : (r.merge ? 'merged' : ''));
        var dis = (r.state==='ok') ? ' disabled' : '';
        var tr = '<tr class="'+cls+'" data-i="'+i+'">'
          + '<td style="text-align:center;">'+(i>0 ? '<input type="checkbox" class="f-merge"'+(r.merge?' checked':'')+dis+'>' : '')+'</td>'
          + '<td class="ai-fn"><a class="f-prev" title="點擊開啟預覽">'+esc(r.file.name)+'</a> <span class="text-muted">('+Math.round(r.file.size/1024)+' KB)</span>'
          + (r.msg ? '<div class="ai-msg '+(r.state==='ok'?'good':'bad')+'">'+esc(r.msg)+'</div>' : '')+'</td>';
        if (r.merge) {
            tr += '<td colspan="4" class="text-muted">併入上一筆（與上一筆同一份文件）</td>';
        } else if (r.appendTo) {
            tr += typeCell(r, dis) + '<td colspan="3"><i class="fa fa-link"></i> 將<b>加入已匯入的資料</b>：<b>'+esc(r.appendTo.name)+'</b>'
                + (r.state==='ok' ? '' : ' <a href="#" class="f-unappend">取消</a>')
                + '<div class="text-muted" style="font-size:11px;">不另建新的一筆；檔案會加到那一筆的附件裡（名稱、日期、對象沿用原本的）。</div></td>';
        } else {
            tr += typeCell(r, dis)
              + '<td><input type="text" class="f-title" maxlength="100" value="'+esc(r.title)+'"'+dis+'></td>'
              + '<td><input type="date" class="f-date" max="9999-12-31" value="'+esc(r.date)+'"'+dis+'></td>'
              + '<td>'+cellTarget(r, dis)+'</td>';
        }
        tr += '<td style="text-align:center;">'+(r.state==='ok'?'':'<a href="#" class="f-del text-danger" title="移出清單"><i class="fa fa-times"></i></a>')+'</td></tr>';
        $tb.append(tr);
    });
    $('#bulkCard,#listCard').toggle(ROWS.length>0);
    $('#bkType').html(allowedTypes().map(function(k){ return '<option value="'+k+'">'+TYPE_NAME[k]+'</option>'; }).join(''));
    if (!$('#bkDepts .dp-btn').length) $('#bkDepts').html(deptBtns([]));
    $('#bkPurpose').html('<option value="">（不變更）</option>' + Object.keys(META.purposes||{}).map(function(k){ return '<option value="'+k+'">'+esc(META.purposes[k])+'</option>'; }).join(''));
}
/* ── 聯絡單對象：全體／部門／廠商／全體廠商／客戶／全體客戶，廠商與客戶可用 ID 或名稱模糊查詢後挑選 ── */
function tgBtn(k, label, on){ return '<span class="dp-btn sc-tg'+(on?' on':'')+'" data-k="'+k+'">'+label+'</span>'; }
function partyBlock(t, label, list, all){
    return '<div style="font-size:12px;color:#5b3a1e;margin-top:5px;">'+label+'（輸入ID或名稱查詢後點選）'+(all?' <span class="text-muted">已選全體'+label+'</span>':'')+'</div>'
        + '<input type="text" class="pt-q" data-t="'+t+'" placeholder="輸入'+label+'ID或名稱…" autocomplete="off" data-eg-skip>'
        + '<div class="pt-list" data-t="'+t+'"></div>'
        + '<div class="dept-btns">'+(list||[]).map(function(x){ return '<span class="pt-chip" data-t="'+t+'" data-id="'+esc(x.id)+'" title="點擊移除">'+esc(x.id+' '+x.name)+' ×</span>'; }).join('')+'</div>';
}
function contactTarget(r, dis){
    var sc = r.sc;
    return '<div style="font-size:12px;color:#5b3a1e;">聯絡單單號（與日期不同，自檔名帶入或自行輸入）</div><input type="text" class="f-cno" maxlength="12" placeholder="IO1130105001" value="'+esc(r.cno||'')+'" style="text-transform:uppercase;margin-bottom:4px;"'+dis+'>'
        + '<div style="font-size:12px;color:#5b3a1e;">對象（可複選）</div>'
        + '<div class="dept-btns'+(dis?' dis':'')+'">'+tgBtn('all','全體',sc.all)+tgBtn('am','全體廠商',sc.am)+tgBtn('ac','全體客戶',sc.ac)+'</div>'
        + '<div style="font-size:12px;color:#5b3a1e;margin-top:5px;">部門</div>'
        + '<div class="dept-btns f-depts'+(dis?' dis':'')+'">'+deptBtns(sc.depts)+'</div><div class="dp-sel">'+esc(deptSelText(sc.depts||[]))+'</div>'
        + partyBlock('maker', '廠商', sc.mk, sc.am) + partyBlock('customer', '客戶', sc.cu, sc.ac)
        + '<div style="margin-top:4px;font-size:12px;color:#5b3a1e;">到期日（留空＝長期）</div><input type="date" class="f-end" max="9999-12-31" value="'+esc(r.end||'')+'"'+dis+'>';
}
var PT_TIMER = null;
$(document).on('input', '.pt-q', function(){
    var $q = $(this), t = $q.data('t'), $l = $q.siblings('.pt-list[data-t="'+t+'"]'), kw = $.trim($q.val());
    clearTimeout(PT_TIMER);
    if (!kw) { $l.empty(); return; }
    PT_TIMER = setTimeout(function(){
        $.getJSON(API, {action:'party_search', type:t, kw:kw}).done(function(res){
            if ($.trim($q.val()) !== kw) return;       // 打字很快時只採用最後一次的結果
            $l.html((res.rows||[]).map(function(x){ return '<div class="pt-item" data-t="'+t+'" data-id="'+esc(x.id)+'" data-name="'+esc(x.name||x.full)+'">'+esc(x.id)+'　'+esc(x.name||'')+(x.full && x.full!==x.name ? '（'+esc(x.full)+'）' : '')+'</div>'; }).join('')
                || '<div class="pt-item text-muted">查無符合的資料</div>');
        });
    }, 250);
});
$(document).on('click', '.pt-item[data-id]', function(){
    collect(); var r = ROWS[+$(this).closest('tr').data('i')], k = $(this).data('t')==='maker' ? 'mk' : 'cu', id = String($(this).data('id'));
    if (!r.sc[k].some(function(x){ return x.id===id; })) r.sc[k].push({id:id, name:String($(this).data('name'))});
    render();
});
$(document).on('click', '.pt-chip', function(){
    collect(); var r = ROWS[+$(this).closest('tr').data('i')], k = $(this).data('t')==='maker' ? 'mk' : 'cu', id = String($(this).data('id'));
    r.sc[k] = r.sc[k].filter(function(x){ return x.id!==id; }); render();
});
function cellTarget(r, dis){
    if (r.type === 'contact') return contactTarget(r, dis);
    if (r.type === 'asdoc') {
        var opts = '<option value="">— 選擇對應的 AS 文件編號（程序書／表單）—</option>' + META.as_docs.map(function(d){
            return '<option value="'+d.id+'"'+(String(r.doc_id)===String(d.id)?' selected':'')+'>'+esc(d.doc_no+'　'+d.doc_name)+'</option>'; }).join('');
        var pu = '<select class="f-purpose" style="margin-top:3px;"'+dis+'><option value="">— 選擇用途 —</option>'
            + Object.keys(META.purposes||{}).map(function(k){ return '<option value="'+k+'"'+(r.purpose===k?' selected':'')+'>'+esc(META.purposes[k])+'</option>'; }).join('') + '</select>';
        return '<select class="f-doc" data-eg-filter="輸入文件編號或名稱篩選…"'+dis+'>'+opts+'</select>' + pu
             + '<input type="text" class="f-ver" maxlength="30" placeholder="版次標籤（選填，如 A、第2版）" value="'+esc(r.ver)+'" style="margin-top:3px;"'+dis+'>';
    }
    if (r.type === 'meeting') {
        var n = (r.mt||[]).length;
        return '<select class="f-preset"'+dis+'><option value="">套用已存名單…</option>'
             + (PRESETS||[]).map(function(p){ return '<option value="'+p.id+'">'+esc(p.name)+'（'+p.tokens.length+' 項）</option>'; }).join('') + '</select>'
             + '<button type="button" class="btn btn-default btn-xs f-scope" style="margin-top:3px;"'+dis+'><i class="fa fa-users"></i> '
             + (n ? '已選 '+n+' 項，調整' : '自行選擇部門／職稱') + '</button>'
             + '<div class="text-muted" style="font-size:11px;">' + (n ? esc(scopeText(r.mt)) : '未選＝只有管理員與具「檢視全部會議」權限者看得到') + '</div>'
             + '<label style="margin:4px 0 0;font-weight:normal;font-size:12px;color:#5b3a1e;"><input type="checkbox" class="f-ia"'+(r.ia?' checked':'')+dis+'> 同時列入內部稽核查詢</label>';
    }
    var tgt = '<select class="f-target"'+dis+'><option value="all"'+(r.target==='all'?' selected':'')+'>全體</option>'
        + '<option value="dept"'+(r.target==='dept'?' selected':'')+'>指定部門</option></select>';
    if (r.target === 'dept') tgt += '<div class="dept-btns f-depts'+(dis?' dis':'')+'">'+deptBtns(r.depts)+'</div><div class="dp-sel">'+esc(deptSelText(r.depts||[]))+'</div>';
    tgt += '<div style="margin-top:4px;font-size:12px;color:#5b3a1e;">到期日（留空＝長期）</div>'
        + '<input type="date" class="f-end" max="9999-12-31" value="'+esc(r.end||'')+'"'+dis+'>';
    return tgt;
}

/* 把畫面上的值寫回 ROWS（render 前一律先收，避免重畫洗掉剛輸入的字） */
function collect(){
    $('#rows tr').each(function(){
        var i = +$(this).data('i'), r = ROWS[i]; if (!r || r.state==='ok') return;
        if (r.merge) return;
        var nt = $(this).find('.f-type').val() || r.type;
        if (r.appendTo && nt !== r.type) r.appendTo = null;     // 換了類型，原本選的已匯入資料就不適用
        r.type = nt;
        if (r.appendTo) return;
        r.title = $(this).find('.f-title').val();
        r.date = $(this).find('.f-date').val();
        if (r.type==='asdoc') { r.doc_id = $(this).find('.f-doc').val(); r.ver = $(this).find('.f-ver').val(); r.purpose = $(this).find('.f-purpose').val() || ''; }
        else if (r.type==='meeting') { r.ia = $(this).find('.f-ia').prop('checked'); }
        else if (r.type==='announce' || r.type==='contact') {
            if (r.type==='contact') {
                r.cno = ($(this).find('.f-cno').val() || '').toUpperCase().replace(/\s+/g, '');
                r.sc.all = $(this).find('.sc-tg[data-k="all"]').hasClass('on'); r.sc.am = $(this).find('.sc-tg[data-k="am"]').hasClass('on'); r.sc.ac = $(this).find('.sc-tg[data-k="ac"]').hasClass('on');
                r.sc.depts = btnVals($(this).find('.f-depts'));
            }
            r.target = $(this).find('.f-target').val() || r.target;
            if ($(this).find('.f-depts').length) r.depts = btnVals($(this).find('.f-depts'));
            r.end = $(this).find('.f-end').val() || '';
        }
    });
}

/* 檔名含「公告」→公告；含「會議／管理審查／稽核」→會議記錄（兩者都有以公告優先）；其餘用你有權限的第一個類型。只會選到你有權限的類型。 */
function guessType(fn){
    var a = allowedTypes();
    if ((splitContactNo(fn)[0] || /聯絡單/.test(fn)) && a.indexOf('contact') > -1) return 'contact';
    if (/公告/.test(fn) && a.indexOf('announce') > -1) return 'announce';
    if (/會議|管理審查|稽核/.test(fn) && a.indexOf('meeting') > -1) return 'meeting';   // 內稽與管理審查的舊文件歸在會議記錄底下
    return a[0];
}
function addFiles(){
    var fl = $('#fileInput')[0].files;       // 直接讀 input.files，不依賴 change 事件
    if (!fl || !fl.length) { alert('請先選擇檔案'); return; }
    var ok = /\.(pdf|docx?|xlsx?|jpe?g|png|gif|webp|bmp)$/i, skipped = [], dupIn = [], cand = [], have = {};
    collect();
    ROWS.forEach(function(r){ have[r.file.name] = true; });
    Array.prototype.forEach.call(fl, function(f){
        if (!ok.test(f.name)) { skipped.push(f.name + '（格式不支援）'); return; }
        if (f.size > 50*1024*1024) { skipped.push(f.name + '（超過 50MB）'); return; }
        if (have[f.name]) { dupIn.push(f.name); return; }          // 清單內（或同一批選了兩次）檔名完全相同
        have[f.name] = true; cand.push(f);
    });
    $('#fileInput').val('');
    var finish = function(dupDb){
        var dbNames = Object.keys(dupDb || {});
        cand = cand.filter(function(f){ return !dupDb || !dupDb[f.name]; });
        cand.forEach(function(f){
            var cs = splitContactNo(f.name), p = parseName(cs[1]);
            var nr = {file:f, type:guessType(f.name), cno:cs[0], sc:{all:true, depts:[], am:false, ac:false, mk:[], cu:[]}, title:p[0], date:p[1], merge:false,
                       target: 'all', depts:[], end:'', mt:[], ia:/稽核/.test(f.name), purpose:'', doc_id:'', ver:'', state:'', msg:''};
            autoAsdoc(nr);
            ROWS.push(nr);
        });
        // 清單一律依檔名排序（數字依大小：2 排在 10 前面）；排序後第一列不可「併入上一筆」
        ROWS.sort(function(x,y){ return x.file.name.localeCompare(y.file.name, 'zh-Hant', {numeric:true}); });
        if (ROWS[0]) ROWS[0].merge = false;
        render();
        var msg = [];
        if (dupIn.length) msg.push('下列檔名在清單中已有相同檔名（含日期相同），已略過：\n' + dupIn.map(function(n){ return '・' + n; }).join('\n'));
        if (dbNames.length) msg.push('下列檔名已經匯入過，為避免重複已擋下（要重新匯入請先刪除舊的那筆）：\n'
            + dbNames.map(function(n){ return '・' + n + '　→ ' + dupDb[n]; }).join('\n'));
        if (skipped.length) msg.push('下列檔案格式不支援或太大，已略過：\n' + skipped.join('\n'));
        if (msg.length) alert(msg.join('\n\n'));
    };
    if (!cand.length) { finish({}); return; }
    $.post(API, {action:'dup_check', names: JSON.stringify(cand.map(function(f){ return f.name; }))}, null, 'json')
      .done(function(res){ finish(res.dups || {}); })
      .fail(function(){ finish({}); });          // 查詢失敗不擋人；匯入時後端還會再擋一次
}

/* 類型改變：對象預設值跟著換（公告預設全體、會議預設不指定） */
$(document).on('change', '.f-type', function(){
    collect(); var r = ROWS[+$(this).closest('tr').data('i')];
    if ((r.type==='announce' || r.type==='contact') && r.target==='none') r.target='all';
    if (r.type==='contact' && !r.cno) r.cno = splitContactNo(r.file.name)[0];
    autoAsdoc(r);
    render();
});
$(document).on('change', '.f-target', function(){ collect(); render(); });
$(document).on('change', '.f-merge', function(){ collect(); ROWS[+$(this).closest('tr').data('i')].merge = this.checked; render(); });
$(document).on('click', '.f-del', function(e){ e.preventDefault(); collect(); ROWS.splice(+$(this).closest('tr').data('i'), 1); if (ROWS[0]) ROWS[0].merge=false; render(); });
$('#btnAdd').on('click', addFiles);
$('#fileInput').on('change', function(){ if (this.files && this.files.length) addFiles(); });
/* ───── 頁內分頁：已匯入的資料（每次切換都重新向後端取，點開即刷新）───── */
var TAB = 'import', LST = {type:'', page:1, size:10, kw:'', total:0};
var FILE_URL = {
    announce: function(f){ return '../../src/store/_eventFile.php?t=e&id='+f.id; },
    contact:  function(f){ return '../../src/store/_eventFile.php?t=e&id='+f.id; },
    meeting:  function(f){ return '../../src/store/Meeting_API.php?action=download_attach&attach_id='+f.id; },
    asdoc:    function(f){ return API+'?action=as_hist_file&id='+f.id; }
};
function buildTabs(){
    var h = '<a class="ai-tab on" data-k="import"><i class="fa fa-upload"></i> 匯入</a>';
    allowedTypes().forEach(function(k){ h += '<a class="ai-tab" data-k="'+k+'">已匯入'+TYPE_NAME[k]+' <span class="ai-cnt" data-c="'+k+'"></span></a>'; });
    $('#aiTabs').html(h); loadCounts();
}
function loadCounts(){
    $.getJSON(API, {action:'imp_counts'}).done(function(res){
        Object.keys(res.counts||{}).forEach(function(k){ $('.ai-cnt[data-c="'+k+'"]').text('（'+res.counts[k]+'）'); });
    });
}
function switchTab(k){
    TAB = k; $('.ai-tab').removeClass('on').filter('[data-k="'+k+'"]').addClass('on');
    if (k === 'import') { $('#paneImport').show(); $('#paneList').hide(); loadCounts(); return; }
    $('#paneImport').hide(); $('#paneList').show();
    $('#impKw').val(''); LST = {type:k, page:1, size:+$('#impSize').val()||10, kw:'', total:0};
    loadList();
}
function loadList(){
    $('#impBody').html('<tr><td colspan="9" class="text-muted">載入中…</td></tr>');
    $.getJSON(API, {action:'imp_list', type:LST.type, kw:LST.kw, page:LST.page, size:LST.size}).done(function(res){
        LST.total = res.total;
        var pages = Math.max(1, Math.ceil(res.total / LST.size));
        if (LST.page > pages) { LST.page = pages; loadList(); return; }
        $('#impTotal').text('共 '+res.total+' 筆　'); $('#impPg').text(' 第 '+LST.page+' / '+pages+' 頁 ');
        $('#impPrev').prop('disabled', LST.page<=1); $('#impNext').prop('disabled', LST.page>=pages);
        renderList(res.rows);
    }).fail(function(x){ $('#impBody').html('<tr><td colspan="9" class="ai-msg bad">'+esc((x.responseJSON&&x.responseJSON.error)||'載入失敗')+'</td></tr>'); });
}
function shortScope(sc){
    if (!sc) return '<span class="text-muted">未指定（僅管理員／檢視全部者）</span>';
    var parts = sc.split('、'), MAX = 5;
    if (parts.length <= MAX) return esc(sc);
    return '<span title="'+esc(sc)+'">'+esc(parts.slice(0, MAX).join('、'))+'… <b>等 '+parts.length+' 項</b></span>';
}
var IMPFILES = {};
function filesHtml(type, files, r){
    files = files || []; var rid = r ? r.id : 0; IMPFILES[rid] = files;
    var link = function(f){ var nm = String(f.name||'').replace(/\.[A-Za-z0-9]{1,5}$/, '');
        return '<a title="'+esc(f.name)+'" href="'+FILE_URL[type](f)+'" target="_blank" rel="noopener"><i class="fa fa-file-o"></i> '+esc(nm)+'</a>'; };
    var tag = function(f){ var mn = f.role === 'main';
        return '<a class="ai-role '+(mn?'main':'sub')+'" href="#" data-rid="'+rid+'" data-fid="'+f.id+'" data-role="'+(mn?'main':'attach')+'" title="'+(mn?'點一下改為附件':'點一下改歸屬的主檔案，或改為主檔案')+'">'+(mn?'主檔案':'附件')+'</a>'+' <a href="#" class="ai-ren text-info" data-fid="'+f.id+'" data-name="'+esc(f.name)+'" title="修改檔名（副檔名不變）"><i class="fa fa-pencil"></i></a>'+(type==='meeting'||type==='asdoc'?' <a href="#" class="ai-split text-warning" data-fid="'+f.id+'" data-name="'+esc(f.name)+'" title="放錯了？把這個檔案拆成獨立一筆"><i class="fa fa-share-square-o"></i></a>':''); };
    var mains = files.filter(function(f){ return f.role === 'main'; }), mid = {};
    mains.forEach(function(f){ mid[f.id] = true; });
    var orphan = files.filter(function(f){ return f.role !== 'main' && !mid[f.parent_id]; });
    var h = '';
    mains.forEach(function(m, i){
        h += '<div class="ai-grp"><div class="ai-file">'+tag(m)+' '+link(m)+'</div>';
        /* 沒指定歸屬的附件，視同這筆資料第一個主檔案的附件，放在一起 */
        files.filter(function(f){ return f.role !== 'main' && (f.parent_id == m.id || (i === 0 && orphan.indexOf(f) >= 0)); }).forEach(function(f){
            h += '<div class="ai-file ai-sub">└ '+tag(f)+' '+link(f)+'</div>'; });
        h += '</div>';
    });
    if (!mains.length) orphan.forEach(function(f){ h += '<div class="ai-file">'+tag(f)+' '+link(f)+'</div>'; });
    return h ? '<div style="max-width:420px;">'+h+'</div>' : '<span class="text-muted">—</span>';
}
function renderList(rows){
    var t = LST.type, head, fn;
    var D = function(d){ return d ? esc(egFmtDate(d)) : '—'; }, DT = function(d){ return d ? esc(egFmtDate(d, true)) : '—'; };
    if (t === 'announce') {
        head = '<tr><th>公告編號</th><th>公告日期</th><th>標題</th><th>對象</th><th>到期日</th><th>檔案</th><th>匯入時間</th><th></th></tr>';
        fn = function(r){ return '<td>'+esc(r.event_no)+'</td><td>'+D(r.eventdate)+'</td><td>'+esc(r.title)+'</td><td>'+esc(r.scope)+'</td><td>'+(r.enddate?D(r.enddate):'長期')+'</td><td>'+filesHtml(t,r.files,r)+'</td><td>'+DT(r.created_at)+'</td>'; };
    } else if (t === 'contact') {
        head = '<tr><th>聯絡單單號</th><th>聯絡單日期</th><th>標題</th><th>對象</th><th>到期日</th><th>檔案</th><th>匯入時間</th><th></th></tr>';
        fn = function(r){ return '<td>'+esc(r.contact_no||'')+'</td><td>'+D(r.eventdate)+'</td><td>'+esc(r.title)+'</td><td>'+esc(r.scope)+'</td><td>'+(r.enddate?D(r.enddate):'長期')+'</td><td>'+filesHtml(t,r.files,r)+'</td><td>'+DT(r.created_at)+'</td>'; };
    } else if (t === 'meeting') {
        head = '<tr><th>會議日期</th><th>名稱</th><th>內稽</th><th>非會議</th><th>可看範圍</th><th>檔案</th><th>匯入時間</th><th></th></tr>';
        fn = function(r){ return '<td>'+D(r.meeting_date)+'</td><td>'+esc(r.title)+'</td><td style="text-align:center;"><input type="checkbox" class="imp-ia" data-eg-skip'+(+r.ia_flag?' checked':'')+' title="勾選＝同時列入內部稽核查詢"></td><td style="text-align:center;"><input type="checkbox" class="imp-ia" data-col="non_meeting" data-eg-skip'+(+r.non_meeting?' checked':'')+' title="勾選＝這不是會議（附屬文件），不列在會議記錄頁"></td><td>'+(r.scope_name?'<span title="'+esc(r.scope)+'"><i class="fa fa-list-alt"></i> '+esc(r.scope_name)+'</span>':shortScope(r.scope))+'</td><td>'+filesHtml(t,r.files,r)+'</td><td>'+DT(r.created_at)+'</td>'; };
    } else {
        head = '<tr><th>對應 AS 文件</th><th>用途</th><th>版次</th><th>日期</th><th>名稱</th><th>檔案</th><th>匯入時間</th><th></th></tr>';
        fn = function(r){ return '<td>'+esc((r.doc_no||'')+' '+(r.doc_name||''))+'</td><td>'+esc((META.purposes||{})[r.purpose]||'—')+'</td><td>'+esc(r.version_label||'—')+'</td><td>'+D(r.file_date)+'</td><td>'+esc(r.title||'')+'</td><td>'+filesHtml(t,r.files,r)+'</td><td>'+DT(r.created_at)+'</td>'; };
    }
    $('#impHead').html(head);
    var h = rows.map(function(r){
        return '<tr data-id="'+r.id+'" data-name="'+esc((r.contact_no ? r.contact_no+' ' : '')+(r.title||r.doc_no||''))+'" data-title="'+esc(r.title||'')+'">'+fn(r)
            + '<td style="text-align:center;white-space:nowrap;"><a href="#" class="imp-add text-success" title="追加檔案到這一筆"><i class="fa fa-plus-circle"></i></a> '
            + ' <a href="#" class="imp-ren text-info" title="修改這一筆的名稱"><i class="fa fa-pencil"></i></a> '
            + '<a href="#" class="imp-merge text-warning" title="併入其他已匯入的資料（檔名保留）"><i class="fa fa-compress"></i></a> '
            + '<a href="#" class="imp-del text-danger" title="刪除（含檔案）"><i class="fa fa-trash"></i></a></td></tr>'; }).join('');
    $('#impBody').html(h || '<tr><td colspan="9" class="text-muted">'+(LST.kw?'沒有符合的資料':'尚無已匯入的資料')+'</td></tr>');
}
$(document).on('click', '.ai-tab', function(e){ e.preventDefault(); switchTab($(this).data('k')); });
var KW_T = null;
function applyKw(){ var v = $.trim($('#impKw').val()); if (v === LST.kw) return; LST.kw = v; LST.page = 1; loadList(); }
$('#impKw').on('input', function(){ clearTimeout(KW_T); KW_T = setTimeout(applyKw, 300); });
$('#impKw').on('keydown', function(e){ if (e.which===13) { e.preventDefault(); clearTimeout(KW_T); applyKw(); } });
$('#impCancel').on('click', function(){ clearTimeout(KW_T); $('#impKw').val('').focus(); applyKw(); });
$('#impSize').on('change', function(){ LST.size = +this.value; LST.page = 1; loadList(); });
$('#impPrev').on('click', function(){ if (LST.page>1) { LST.page--; loadList(); } });
$('#impNext').on('click', function(){ LST.page++; loadList(); });
$(document).on('change', '.imp-ia', function(){
    var $c = $(this), on = this.checked ? 1 : 0, id = $c.closest('tr').data('id');
    $c.prop('disabled', true);
    $.post(API, {action:'imp_ia_flag', csrf:CSRF, id:id, on:on, col:$c.data('col')||'ia_flag'}, null, 'json')
      .fail(function(x){ $c.prop('checked', !on); alert((x.responseJSON && x.responseJSON.error) || '更新失敗'); })
      .always(function(){ $c.prop('disabled', false); });
});
$(document).on('click', '.imp-del', function(e){
    e.preventDefault();
    var $tr = $(this).closest('tr'), id = $tr.data('id'), nm = $tr.data('name');
    if (!confirm('確定刪除「'+nm+'」？\n\n檔案會一併移除、無法復原（會留下刪除紀錄）。刪除後可以重新匯入同名檔案。')) return;
    $.post(API, {action:'imp_delete', csrf:CSRF, type:LST.type, id:id}, null, 'json')
      .done(function(){ loadList(); loadCounts(); })
      .fail(function(x){ alert((x.responseJSON && x.responseJSON.error) || '刪除失敗'); loadList(); });
});

/* ───── 併入已匯入的資料（匯入列用）：挑一筆已匯入的，之後這列的檔案會加到它的附件裡 ───── */
var PK = {i:null, type:'', page:1, kw:''};
function pickLabel(type, r){ if (type==='contact') return ((r.contact_no||'')+' '+(r.title||'')).trim(); return type==='asdoc' ? ((r.doc_no||'')+' '+(r.title||'')+(r.version_label?'（'+r.version_label+'）':'')).trim() : (r.title||''); }
function openPick(i){
    collect(); PK = {i:i, from:null, type:ROWS[i].type, page:1, kw:''};
    $('#pickTitle').text('選擇要併入的已匯入'+TYPE_NAME[PK.type]); $('#pickKw').val(''); $('#pickMask').addClass('show'); loadPick();
}
function loadPick(){
    $('#pickBody').html('<tr><td colspan="4" class="text-muted">載入中…</td></tr>');
    $.getJSON(API, {action:'imp_list', type:PK.type, kw:PK.kw, page:PK.page, size:10}).done(function(res){
        var pages = Math.max(1, Math.ceil(res.total/10));
        if (PK.page > pages) { PK.page = pages; loadPick(); return; }
        $('#pickTotal').text('共 '+res.total+' 筆　'); $('#pickPg').text(' 第 '+PK.page+' / '+pages+' 頁 ');
        $('#pickPrev').prop('disabled', PK.page<=1); $('#pickNext').prop('disabled', PK.page>=pages);
        $('#pickHead').html('<tr><th>日期</th><th>名稱</th><th>檔案數</th><th></th></tr>');
        $('#pickBody').html(res.rows.map(function(r){
            var d = r.eventdate || r.meeting_date || r.file_date;
            return '<tr><td>'+(d?esc(egFmtDate(d)):'—')+'</td><td>'+esc(pickLabel(PK.type, r))+'</td><td>'+(r.files||[]).length+'</td>'
                 + '<td>'+(PK.from && +PK.from.id===+r.id ? '<span class="text-muted">（本筆）</span>'
                     : '<button class="btn btn-warning btn-xs pk-sel" data-id="'+r.id+'" data-name="'+esc(pickLabel(PK.type, r))+'">選取</button>')+'</td></tr>'; }).join('')
            || '<tr><td colspan="4" class="text-muted">'+(PK.kw?'沒有符合的資料':'這個類型還沒有已匯入的資料')+'</td></tr>');
    });
}
/* 檔案預覽：直接用瀏覽器本機的 File 物件（尚未上傳也能看）；PDF 用內建檢視、圖片直接顯示 */
var PREV_URL = null;
function closePrev(){ $('#prevMask').removeClass('show'); $('#prevBody').empty(); if (PREV_URL) { URL.revokeObjectURL(PREV_URL); PREV_URL = null; } }
$(document).on('click', '.f-prev', function(e){
    e.preventDefault();
    var r = ROWS[+$(this).closest('tr').data('i')]; if (!r) return;
    closePrev(); PREV_URL = URL.createObjectURL(r.file);
    $('#prevTitle').text(r.file.name);
    if (/\.(docx?|xlsx?)$/i.test(r.file.name)) {
        $('#prevBody').html('<div style="padding:30px;text-align:center;color:#555;">Word／Excel 檔無法在瀏覽器內預覽，匯入後可下載開啟。<br><br><a class="btn btn-default btn-sm" href="'+PREV_URL+'" download="'+r.file.name.replace(/"/g,'')+'">下載這個檔案</a></div>');
        $('#prevMask').addClass('show'); return;
    }
    $('#prevBody').html(/\.pdf$/i.test(r.file.name)
        ? '<iframe src="'+PREV_URL+'" style="width:100%;height:100%;border:0;background:#fff;"></iframe>'
        : '<img src="'+PREV_URL+'" style="max-width:100%;max-height:100%;object-fit:contain;">');
    $('#prevMask').addClass('show');
});
$(document).on('keydown', function(e){ if (e.which===27 && $('#prevMask').hasClass('show')) closePrev(); });
$(document).on('click', '.f-pick', function(e){ e.preventDefault(); openPick(+$(this).closest('tr').data('i')); });
$(document).on('click', '.f-unappend', function(e){ e.preventDefault(); collect(); ROWS[+$(this).closest('tr').data('i')].appendTo = null; render(); });
/* 已匯入分頁：把這一筆併入另一筆已匯入的（檔案原檔名保留，這一筆表頭刪除） */
$(document).on('click', '.imp-merge', function(e){
    e.preventDefault(); var $tr = $(this).closest('tr');
    PK = {i:null, type:LST.type, page:1, kw:'', from:{id:$tr.data('id'), name:String($tr.data('name'))}};
    $('#pickTitle').text('把「'+PK.from.name+'」併入哪一筆已匯入'+TYPE_NAME[PK.type]+'？'); $('#pickKw').val(''); $('#pickMask').addClass('show'); loadPick();
});
$(document).on('click', '.pk-sel', function(){
    if (PK.from) {
        var from = PK.from, toId = $(this).data('id'), toName = String($(this).data('name'));
        if (!confirm('把「'+from.name+'」併入「'+toName+'」？\n\n它的檔案會原檔名保留、成為「'+toName+'」的追加資料；「'+from.name+'」這一筆本身會消失（無法復原，會留紀錄）。')) return;
        $.post(API, {action:'imp_merge', csrf:CSRF, type:PK.type, from_id:from.id, to_id:toId}, null, 'json')
          .done(function(res){ $('#pickMask').removeClass('show'); PK.from = null; loadList(); loadCounts(); })
          .fail(function(x){ alert((x.responseJSON && x.responseJSON.error) || '併入失敗'); });
        return;
    }
    ROWS[PK.i].appendTo = {id:$(this).data('id'), name:String($(this).data('name'))};
    ROWS[PK.i].merge = false; $('#pickMask').removeClass('show'); render();
});
$('#pickSearch').on('click', function(){ PK.kw = $.trim($('#pickKw').val()); PK.page = 1; loadPick(); });
$('#pickKw').on('keydown', function(e){ if (e.which===13) { e.preventDefault(); $('#pickSearch').click(); } });
$('#pickPrev').on('click', function(){ if (PK.page>1) { PK.page--; loadPick(); } });
$('#pickNext').on('click', function(){ PK.page++; loadPick(); });

function doRename(scope, id, cur){
    var nv = prompt(scope === 'file' ? '修改檔名（副檔名不變）：' : '修改名稱：', cur);
    if (nv === null || $.trim(nv) === '' || $.trim(nv) === cur) return;
    $.post(API, {action:'imp_rename', csrf:CSRF, type:LST.type, scope:scope, id:id, name:nv}, null, 'json')
     .done(function(){ loadList(); }).fail(function(x){ alert((x.responseJSON && x.responseJSON.error) || '修改失敗'); });
}
$(document).on('click', '.ai-ren', function(e){ e.preventDefault(); doRename('file', $(this).data('fid'), String($(this).data('name'))); });
$(document).on('click', '.imp-ren', function(e){ e.preventDefault(); var $tr = $(this).closest('tr'); doRename('record', $tr.data('id'), String($tr.data('title') || '')); });
$(document).on('click', '.ai-split', function(e){
    e.preventDefault(); var fid = $(this).data('fid'), nm = $(this).data('name');
    if (!confirm('把「'+nm+'」（連同歸屬它的附件）拆成獨立一筆？\n新的一筆名稱與日期取自檔名，可看範圍沿用原本這一筆。')) return;
    $.post(API, {action:'imp_split', csrf:CSRF, type:LST.type, file_id:fid}, null, 'json')
     .done(function(r){ alert('已拆出：'+r.name); loadList(); })
     .fail(function(x){ alert((x.responseJSON && x.responseJSON.error) || '拆出失敗'); });
});
/* 點標籤：主檔案→改為附件；附件→挑它屬於哪個主檔案（或整筆資料）／改為主檔案 */
function setRole(fid, role, parent){
    $.post(API, {action:'imp_file_role', csrf:CSRF, type:LST.type, file_id:fid, role:role, parent_id:parent||0}, null, 'json')
     .done(function(){ loadList(); }).fail(function(x){ alert((x.responseJSON && x.responseJSON.error) || '切換失敗'); loadList(); });
}
$(document).on('click', '.ai-role', function(e){
    e.preventDefault(); var $a = $(this), fid = $a.data('fid');
    if ($a.data('role') === 'main') { setRole(fid, 'attach', 0); return; }
    var files = IMPFILES[$a.data('rid')] || [], cur = 0;
    files.forEach(function(f){ if (f.id == fid) cur = f.parent_id || 0; });
    var o = '<option value="">屬於第一個主檔案（預設）</option>';
    files.forEach(function(f){ if (f.role === 'main') o += '<option value="'+f.id+'"'+(cur==f.id?' selected':'')+'>屬於主檔案：'+esc(String(f.name).slice(0,30))+'</option>'; });
    o += '<option value="__main">改為主檔案</option>';
    var $s = $('<select class="form-control input-sm" style="display:inline-block;width:auto;max-width:300px;" data-eg-skip>'+o+'</select>');
    $a.replaceWith($s); $s.focus();
    $s.on('change', function(){ var v = this.value; v === '__main' ? setRole(fid, 'main', 0) : setRole(fid, 'attach', v); })
      .on('blur', function(){ loadList(); });
});
/* ───── 已匯入分頁的「追加檔案」 ───── */
var AP = {type:'', id:0};
$(document).on('click', '.imp-add', function(e){
    e.preventDefault(); var $tr = $(this).closest('tr');
    AP = {type:LST.type, id:$tr.data('id')}; $('#appendName').text($tr.data('name')); $('#appendFile').val(''); $('#appendMsg').text('').removeClass('good bad');
    var o = '<option value="">第一個主檔案（預設）</option>';
    (IMPFILES[AP.id] || []).forEach(function(f){ if (f.role === 'main') o += '<option value="'+f.id+'">'+esc(f.name)+'</option>'; });
    $('#appendParent').html(o); $('input[name=appendRole][value=attach]').prop('checked', true); $('#appendParentWrap').show();
    $('#appendMask').addClass('show');
});
$(document).on('change', 'input[name=appendRole]', function(){ $('#appendParentWrap').toggle($('input[name=appendRole]:checked').val() === 'attach'); });
$('#appendGo').on('click', function(){
    var fl = $('#appendFile')[0].files;      // 直接讀 input.files，不依賴 change 事件
    if (!fl || !fl.length) { $('#appendMsg').text('請先選擇檔案').addClass('bad'); return; }
    var fd = new FormData(); fd.append('action','imp_append'); fd.append('csrf', CSRF); fd.append('type', AP.type); fd.append('id', AP.id); fd.append('role', $('input[name=appendRole]:checked').val() || 'attach'); fd.append('parent_id', $('#appendParent').val() || 0);
    var idx = []; Array.prototype.forEach.call(fl, function(f, k){ fd.append('files[]', f); idx.push(k); }); fd.append('idx', idx.join(','));
    $('#appendGo').prop('disabled', true); $('#appendMsg').text('上傳中…').removeClass('good bad');
    $.ajax({url:API, type:'POST', data:fd, processData:false, contentType:false, dataType:'json'})
      .done(function(res){ $('#appendMsg').text('已加入 '+res.count+' 個檔案').removeClass('bad').addClass('good'); $('#appendFile').val(''); loadList(); })
      .fail(function(x){ $('#appendMsg').text((x.responseJSON && x.responseJSON.error) || '追加失敗').removeClass('good').addClass('bad'); })
      .always(function(){ $('#appendGo').prop('disabled', false); });
});

var SC = {which:null, tok:{}}, BK_MT = [];
function openScope(which){
    collect(); SC.which = which; SC.tok = {};
    (which==='bulk' ? BK_MT : (ROWS[which].mt||[])).forEach(function(t){ SC.tok[t] = true; });
    $('#scopeFilter').val(''); $('#presetName').val(''); $('#presetMsg').text(''); renderScope(); $('#scopeMask').addClass('show');
    loadPresets();
}
var PRESETS = [];
function loadPresets(selId){
    $.getJSON(API, {action:'preset_list'}).done(function(res){
        PRESETS = res.presets || [];
        $('#scopePreset').html('<option value="">— 選擇名單 —</option>' + PRESETS.map(function(p){
            return '<option value="'+p.id+'">'+esc(p.name)+'（'+p.tokens.length+' 項）</option>'; }).join(''));
        if (selId) $('#scopePreset').val(String(selId));
        $('#bkPreset').html('<option value="">套用已存名單…</option>' + PRESETS.map(function(p){
            return '<option value="'+p.id+'">'+esc(p.name)+'（'+p.tokens.length+' 項）</option>'; }).join(''));
        if (ROWS.length) { collect(); render(); }
    });
}
function presetMsg(t, bad){ $('#presetMsg').text(t).css('color', bad ? '#DD5138' : '#4f7a2a'); }
$('#presetApply').on('click', function(){
    var p = PRESETS.filter(function(x){ return String(x.id)===$('#scopePreset').val(); })[0];
    if (!p) { presetMsg('請先選擇名單', true); return; }
    SC.tok = {}; p.tokens.forEach(function(t){ SC.tok[t] = true; });
    renderScope(); presetMsg('已套用「'+p.name+'」（'+p.tokens.length+' 項），可再調整後按確定', false);
});
$('#presetSave').on('click', function(){
    var name = $.trim($('#presetName').val()), toks = Object.keys(SC.tok);
    if (!name) { presetMsg('請輸入名單名稱', true); return; }
    if (!toks.length) { presetMsg('請先勾選至少一個部門或職稱', true); return; }
    var dup = PRESETS.filter(function(x){ return x.name===name; })[0];
    if (dup && !confirm('已有名為「'+name+'」的名單，要用目前的勾選覆蓋它嗎？')) return;
    $.post(API, {action:'preset_save', csrf:CSRF, name:name, tokens:toks.join(',')}, null, 'json')
      .done(function(){ presetMsg('已儲存「'+name+'」（'+toks.length+' 項）', false); $('#presetName').val(''); loadPresets(); })
      .fail(function(x){ presetMsg((x.responseJSON && x.responseJSON.error) || '儲存失敗', true); });
});
$('#presetDel').on('click', function(){
    var id = $('#scopePreset').val(); if (!id) { presetMsg('請先選擇要刪除的名單', true); return; }
    var p = PRESETS.filter(function(x){ return String(x.id)===id; })[0];
    if (!confirm('確定刪除名單「'+(p?p.name:'')+'」？（已匯入的會議不受影響）')) return;
    $.post(API, {action:'preset_delete', csrf:CSRF, id:id}, null, 'json')
      .done(function(){ presetMsg('已刪除', false); loadPresets(); })
      .fail(function(x){ presetMsg((x.responseJSON && x.responseJSON.error) || '刪除失敗', true); });
});
function renderScope(){
    var kw = ($('#scopeFilter').val()||'').trim(), h = '';
    META.depts.forEach(function(d){
        if (kw && d.name.indexOf(kw) < 0) return;
        var all = !!SC.tok[String(d.id)];
        h += '<div class="sc-dept"><label><input type="checkbox" class="sc-all" data-d="'+d.id+'"'+(all?' checked':'')+'> <b>'+esc(d.name)+'</b> <span class="text-muted">全部職稱</span></label><div class="sc-pos">';
        ((META.positions||{})[d.id]||[]).forEach(function(p){
            var t = d.id+':'+p.id;
            h += '<label><input type="checkbox" class="sc-pp" data-t="'+t+'"'+((SC.tok[t]||all)?' checked':'')+(all?' disabled':'')+'> '+esc(p.name)+'</label>';
        });
        h += '</div></div>';
    });
    $('#scopeList').html(h || '<div class="text-muted">沒有符合的部門</div>');
    $('#scopeCnt').text('已選 '+Object.keys(SC.tok).length+' 項');
}
$(document).on('change', '.sc-all', function(){
    var d = String($(this).data('d'));
    if (this.checked) { SC.tok[d] = true; Object.keys(SC.tok).forEach(function(k){ if (k.indexOf(d+':')===0) delete SC.tok[k]; }); }
    else delete SC.tok[d];
    renderScope();
});
$(document).on('change', '.sc-pp', function(){ var t = String($(this).data('t')); if (this.checked) SC.tok[t] = true; else delete SC.tok[t]; $('#scopeCnt').text('已選 '+Object.keys(SC.tok).length+' 項'); });
$('#scopeFilter').on('input', renderScope);
$('#scopeClear').on('click', function(){ SC.tok = {}; renderScope(); });
$('#scopeOk').on('click', function(){
    var toks = Object.keys(SC.tok);
    if (SC.which==='bulk') { BK_MT = toks; $('#bkScopeTxt').text(toks.length ? '已選 '+toks.length+' 項：'+scopeText(toks) : ''); }
    else { ROWS[SC.which].mt = toks; render(); }
    $('#scopeMask').removeClass('show');
});
$(document).on('change', '.f-preset', function(){
    collect(); var r = ROWS[+$(this).closest('tr').data('i')], id = $(this).val();
    var pr = PRESETS.filter(function(x){ return String(x.id)===id; })[0];
    if (pr) r.mt = pr.tokens.map(String);
    render();
});
$(document).on('click', '.f-scope', function(){ openScope(+$(this).closest('tr').data('i')); });
$('#bkScope').on('click', function(){ openScope('bulk'); });
$('#bkPreset').on('change', function(){
    var pr = PRESETS.filter(function(x){ return String(x.id)===$('#bkPreset').val(); })[0];
    if (pr) { BK_MT = pr.tokens.map(String); $('#bkScopeTxt').text('已選 '+BK_MT.length+' 項：'+scopeText(BK_MT)); }
});
$('#btnPageHelp').on('click', function(){ $('#helpUseMask').addClass('show'); });
$('#bkTarget').on('change', function(){ $('#bkDeptWrap').toggle(this.value==='dept'); });
$('#btnBulk').on('click', function(){
    collect();
    var t = $('#bkType').val(), d = $('#bkDate').val(), tg = $('#bkTarget').val(), dp = btnVals($('#bkDepts')), en = $('#bkEnd').val();
    if (d && d >= TODAY) { alert('日期必須早於今天'); return; }
    ROWS.forEach(function(r){
        if (r.state==='ok' || r.merge) return;
        if (t) r.type = t;
        if (d) r.date = d;
        if (r.type==='contact') { r.sc.all = tg!=='dept'; r.sc.depts = tg==='dept' ? dp.slice() : []; if (en) r.end = en; }
        if (r.type==='announce' || r.type==='contact') { r.target = tg==='dept' ? 'dept' : 'all'; if (tg==='dept') r.depts = dp; if (en) r.end = en; }
        else if (r.type==='meeting' && BK_MT.length) { r.mt = BK_MT.slice(); }
        autoAsdoc(r);
        if (r.type==='asdoc' && $('#bkPurpose').val()) r.purpose = $('#bkPurpose').val();
    });
    render();
});

/* 把 ROWS 歸成「記錄」：併入上一筆者歸到前面最近一筆非併入列 */
function buildRecords(){
    var recs = [];
    ROWS.forEach(function(r, i){
        if (r.state==='ok') return;
        if (r.merge && recs.length && recs[recs.length-1].last === i-1) { recs[recs.length-1].items.push(i); recs[recs.length-1].last = i; return; }
        if (r.merge) { // 上一筆已匯入成功（不在 recs 內）→ 無法再併，視為獨立一筆
            recs.push({head:i, items:[i], last:i, orphan:true}); return;
        }
        recs.push({head:i, items:[i], last:i});
    });
    return recs;
}
function validate(rec){
    var r = ROWS[rec.head];
    if (r.appendTo && !rec.orphan) return '';
    if (rec.orphan) return '上一筆已匯入，這張不能再併入，請取消勾選「併入上一筆」';
    if (!r.title || !r.title.trim()) return '名稱必填';
    if (r.type==='asdoc') {
        if (!r.doc_id) return '請選擇對應的 AS 文件編號（程序書／表單）';
        if (!r.purpose) return '請選擇用途（已作廢舊文件／文件紀錄／舊程序書）';
        if (r.date && r.date >= TODAY) return '日期必須早於今天';
        return '';
    }
    if (r.type==='contact' && !/^(IO|OI)\d{10}$/.test(String(r.cno||'').toUpperCase())) return '聯絡單單號必填，格式：IO＋民國年3碼＋MMDD＋流水號3碼（例 IO1130105001）';
    if (!r.date) return '日期必填（會作為' + (r.type==='announce'?'公告':(r.type==='contact'?'聯絡單':'會議')) + '日期，方便查詢；聯絡單的日期與單號不同）';
    if (r.date >= TODAY) return '日期必須早於今天';
    if (r.type==='contact' && !(r.sc.all || r.sc.am || r.sc.ac || r.sc.depts.length || r.sc.mk.length || r.sc.cu.length)) return '請選擇對象（全體／部門／廠商／客戶，至少一項）';
    if (r.type==='announce' && r.target==='dept' && !(r.depts||[]).length) return '請至少選擇一個部門';
    if ((r.type==='announce' || r.type==='contact') && r.end && r.end < r.date) return '到期日不可早於公告日期';
    return '';
}

$('#btnImport').on('click', function(){
    collect();
    var recs = buildRecords();
    if (!recs.length) { alert('沒有需要匯入的資料'); return; }
    var bad = 0;
    recs.forEach(function(rec){ var e = validate(rec); var r = ROWS[rec.head];
        if (e) { r.state='err'; r.msg=e; bad++; } else { if (r.state==='err') { r.state=''; r.msg=''; } } });
    if (bad) { render(); alert('有 ' + bad + ' 筆資料不完整，請依紅色提示修正後再匯入'); return; }
    if (!confirm('將匯入 ' + recs.length + ' 筆（共 ' + recs.reduce(function(a,x){return a+x.items.length;},0) + ' 個檔案）。\n匯入後會出現在各自的模組裡，確定要開始嗎？')) return;
    $('#btnImport').prop('disabled', true);
    var ok = 0, fail = 0, n = 0;
    (function next(){
        if (n >= recs.length) {
            $('#btnImport').prop('disabled', false);
            $('#sumMsg').html('<b>完成：成功 ' + ok + ' 筆' + (fail ? '，失敗 ' + fail + ' 筆（見紅色列）' : '') + '</b>'); loadCounts();
            render(); return;
        }
        var rec = recs[n++], r = ROWS[rec.head];
        var fd = new FormData();
        if (r.appendTo) {
            fd.append('action','imp_append'); fd.append('csrf', CSRF); fd.append('type', r.type); fd.append('id', r.appendTo.id);
            rec.items.forEach(function(ix){ fd.append('files[]', ROWS[ix].file); });
            fd.append('idx', rec.items.map(function(x,k){return k;}).join(','));
            $.ajax({url:API, type:'POST', data:fd, processData:false, contentType:false, dataType:'json'})
              .done(function(){ rec.items.forEach(function(ix){ ROWS[ix].state='ok'; ROWS[ix].msg = '已加入「'+r.appendTo.name+'」'; }); ok++; })
              .fail(function(x){ ROWS[rec.head].state='err'; ROWS[rec.head].msg = (x.responseJSON && x.responseJSON.error) || '追加失敗'; fail++; })
              .always(function(){ $('#sumMsg').text('進行中… ' + n + ' / ' + recs.length); next(); });
            return;
        }
        fd.append('action','import'); fd.append('csrf', CSRF); fd.append('type', r.type);
        fd.append('title', r.title.trim()); fd.append('date', r.date || '');
        rec.items.forEach(function(ix, k){ fd.append('files[]', ROWS[ix].file); });
        fd.append('idx', rec.items.map(function(x,k){return k;}).join(','));
        if (r.type==='asdoc') { fd.append('doc_id', r.doc_id); fd.append('version_label', r.ver||''); fd.append('purpose', r.purpose||''); }
        else if (r.type==='contact') {
            fd.append('contact_no', String(r.cno||'').toUpperCase()); fd.append('end_date', r.end || '');
            fd.append('scope', JSON.stringify({all:r.sc.all, depts:r.sc.depts, all_maker:r.sc.am, all_cust:r.sc.ac,
                makers:r.sc.mk.map(function(x){return x.id;}), custs:r.sc.cu.map(function(x){return x.id;})}));
        }
        else if (r.type==='announce') { fd.append('target', r.target==='all' ? 'all' : 'dept'); fd.append('depts', r.target==='dept' ? (r.depts||[]).join(',') : ''); fd.append('end_date', r.end || ''); }
        else { fd.append('target', 'dept'); fd.append('depts', (r.mt||[]).join(',')); if (r.ia) fd.append('in_ia', '1'); }
        $.ajax({url:API, type:'POST', data:fd, processData:false, contentType:false, dataType:'json'})
          .done(function(res){
              rec.items.forEach(function(ix){ ROWS[ix].state='ok'; ROWS[ix].msg = (ix===rec.head ? '已匯入' : '已併入'); });
              ok++;
          })
          .fail(function(x){
              var m = (x.responseJSON && x.responseJSON.error) || '匯入失敗（網路或伺服器錯誤）';
              ROWS[rec.head].state='err'; ROWS[rec.head].msg = m; fail++;
          })
          .always(function(){ $('#sumMsg').text('進行中… ' + n + ' / ' + recs.length); next(); });
    })();
});

$.getJSON(API, {action:'meta'}).done(function(res){
    META = res;
    if (!allowedTypes().length) { $('#noPerm').show(); return; }
    $('#mainArea').show(); buildTabs();
    if (META.perms.meeting) loadPresets();
}).fail(function(x){ $('#noPerm').text((x.responseJSON && x.responseJSON.error) || '無法載入').show(); });
</script>
</body>
</html>
