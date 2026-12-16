<?php
/**
 * 公告／通知（簡易版）— 給一般使用者：發一則、看自己相關的。
 * 版面與編輯器比照 createEvent.php；進階功能（回簽、多語、共同編輯、核准設定…）請用管理頁。
 * 資料一律走 src/store/NoticeSimple_API.php。
 */
session_start();
if (!isset($_SESSION['userName']) && !isset($_SESSION['id'])) {
    $_SESSION['lastpage'] = "../../views/liveEvent/notice_simple.php";
    header("Location:../../index.php");
    exit;
}
include_once '../../src/common/_config.php';
include_once '../../src/common/DBConnection.php';
require_once '../../src/common/rbac.php';
$__db = (new DBConnection())->getPDO();
$__fx = rbac_user_features($__db, (int)($_SESSION['id'] ?? 0));
$__adv = rbac_has($__fx, 'notice_view') || rbac_has($__fx, 'notice_edit') || rbac_has($__fx, 'all');
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>公告通知</title>
    <link href="../../resource/css/bootstrap.css" rel="stylesheet">
    <link href="../../resource/css/font-awesome.css" rel="stylesheet">
    <link href="../../resource/css/nprogress.css" rel="stylesheet">
    <link href="../../resource/css/custom.css" rel="stylesheet">
    <style>
        :root { --eg-accent:#1ABB9C; --eg-accent-d:#169a80; --eg-dark:#2A3F54; --eg-bg:#f4f7f9; --eg-line:#e6ecf1; --eg-text:#34495e; --eg-muted:#8a9bab; }
        #sidebar-menu { visibility: hidden; }
        .right_col .page-title { margin:8px 0 4px; overflow:hidden; clear:both; }
        .page-help-btn { height:30px; font-size:13px; padding:0 12px; border:1px solid var(--eg-line); border-radius:15px; background:#fff; color:var(--eg-dark); cursor:pointer; font-weight:600; }
        .page-help-btn:hover { border-color:var(--eg-accent); color:var(--eg-accent-d); }
        .ns-wrap { clear:both; color:var(--eg-text); }
        .ns-tabs { display:flex; gap:8px; margin:10px 0 14px; }
        .ns-tab { padding:7px 26px; border:1px solid var(--eg-line); border-radius:30px; background:#fff; color:var(--eg-dark); font-size:14px; font-weight:600; cursor:pointer; }
        .ns-tab:hover { border-color:var(--eg-accent); }
        .ns-tab.on { background:var(--eg-accent); border-color:var(--eg-accent); color:#fff; }
        .ns-card { background:#fff; border:1px solid var(--eg-line); border-radius:11px; box-shadow:0 2px 8px rgba(42,63,84,.05); margin-bottom:18px; overflow:hidden; }
        .ns-card-head { display:flex; align-items:center; gap:8px; padding:12px 18px; border-bottom:1px solid var(--eg-line); }
        .ns-card-head .fa { color:var(--eg-accent); font-size:15px; }
        .ns-card-head h2 { margin:0; font-size:15px; font-weight:700; color:var(--eg-dark); }
        .ns-card-body { padding:16px 18px; }
        .ns-2col { display:grid; grid-template-columns:1.25fr 1fr; gap:22px; }
        .ns-col { display:flex; flex-direction:column; gap:12px; min-width:0; }
        @media (max-width:992px) { .ns-2col { grid-template-columns:1fr; } }
        .ns-f { display:flex; flex-direction:column; }
        .ns-f label { font-size:12.5px; font-weight:600; color:var(--eg-text); margin-bottom:5px; }
        .ns-f label .req { color:#e74c3c; margin-left:2px; }
        .ns-f label .hint { font-weight:400; color:var(--eg-muted); margin-left:6px; }
        .ns-in { width:100%; box-sizing:border-box; border:1px solid var(--eg-line); border-radius:8px; padding:8px 11px; font-size:13.5px; color:var(--eg-text); background:#fff; font-family:inherit; }
        .ns-in:focus { border-color:var(--eg-accent); box-shadow:0 0 0 3px rgba(26,187,156,.15); outline:none; }
        .ns-in.bad { border-color:#e74c3c; background:#fff7f6; }
        .ns-err { color:#e74c3c; font-size:12px; margin-top:3px; }
        .ns-chips { display:flex; flex-wrap:wrap; gap:6px; }
        .ns-chip { display:inline-flex; align-items:center; font-size:12px; font-weight:600; padding:2px 10px; border-radius:20px; background:rgba(26,187,156,.14); color:var(--eg-accent-d); }
        .ns-chip b { cursor:pointer; margin-left:6px; color:#aab4bd; }
        .ns-chip.all { background:var(--eg-accent); color:#fff; }
        .ns-pick { display:flex; flex-direction:column; gap:8px; }
        .ns-btn { border:none; border-radius:8px; padding:8px 22px; font-size:13.5px; font-weight:600; cursor:pointer; background:var(--eg-accent); color:#fff; }
        .ns-btn:hover { background:var(--eg-accent-d); box-shadow:0 4px 12px rgba(26,187,156,.3); }
        .ns-btn[disabled] { opacity:.5; cursor:not-allowed; box-shadow:none; }
        .ns-btn.alt { background:#fff; color:var(--eg-dark); border:1px solid var(--eg-line); }
        .ns-btn.alt:hover { border-color:var(--eg-accent); box-shadow:none; }
        .ns-actions { display:flex; justify-content:flex-end; gap:9px; margin-top:16px; padding-top:14px; border-top:1px solid var(--eg-line); }
        .ns-msg { padding:8px 12px; border-radius:8px; margin-bottom:12px; display:none; font-size:13.5px; }
        .ns-msg.ok { background:rgba(26,187,156,.14); color:var(--eg-accent-d); display:block; }
        .ns-msg.no { background:#fdecea; color:#a33; display:block; }
        .ns-bar { display:flex; gap:8px; padding:12px 18px; border-bottom:1px solid var(--eg-line); }
        .ns-item { border-bottom:1px solid var(--eg-line); }
        .ns-item:last-child { border-bottom:0; }
        .ns-hd { display:flex; gap:12px; align-items:flex-start; padding:12px 18px; cursor:pointer; }
        .ns-hd:hover { background:#fafcfd; }
        .ns-date { flex:0 0 92px; font-size:12.5px; color:var(--eg-muted); }
        .ns-date small { display:block; font-size:11px; }
        .ns-main { flex:1 1 auto; min-width:0; }
        .ns-ttl { font-size:14.5px; color:var(--eg-dark); font-weight:700; word-break:break-all; }
        .ns-meta { font-size:12px; color:var(--eg-muted); margin-top:3px; }
        .ns-tag { display:inline-block; padding:0 8px; border-radius:10px; font-size:11px; line-height:18px; background:#eef2f5; color:#5a6b7b; margin-right:5px; font-weight:600; }
        .ns-tag.exp { background:#f3e3e0; color:#a33; }
        .ns-acts { flex:0 0 auto; display:flex; gap:6px; }
        .ns-mini { border:1px solid var(--eg-line); background:#fff; color:var(--eg-dark); border-radius:6px; font-size:12px; padding:2px 10px; cursor:pointer; white-space:nowrap; }
        .ns-mini:hover { border-color:var(--eg-accent); color:var(--eg-accent-d); }
        .ns-mini.del { color:#e74c3c; }
        .ns-chip.party { background:rgba(240,162,75,.2); color:#8a5a14; }
        .ns-chip.none { background:#f1f3f5; color:#8a9bab; }
        .ns-quick { display:flex; flex-wrap:wrap; gap:6px; margin-bottom:8px; }
        .ns-quick button.on { background:var(--eg-accent); border-color:var(--eg-accent); color:#fff; }
        .ns-sr { position:relative; }
        .ns-sr-list { border:1px solid var(--eg-line); border-radius:8px; background:#fff; max-height:190px; overflow:auto; margin-top:3px; }
        .ns-sr-list div { padding:5px 10px; font-size:13px; cursor:pointer; border-bottom:1px solid var(--eg-line); }
        .ns-sr-list div:last-child { border-bottom:0; }
        .ns-sr-list div:hover { background:#f0faf7; }
        .ns-sr-list small { color:var(--eg-muted); margin-left:6px; }
        .ns-scan { background:#fff8ec; border:1px dashed #e8b96a; border-radius:8px; padding:6px 10px; margin-top:8px; font-size:13px; }
        .ns-scan .del { color:#e74c3c; cursor:pointer; margin-left:6px; }
        .ns-tag.no { background:#F7E0BD; color:#6B471A; }
        .ns-mini.del:hover { border-color:#e74c3c; color:#e74c3c; }
        .ns-body { display:none; padding:4px 18px 16px 122px; color:#333; font-size:14px; line-height:1.7; word-break:break-word; overflow-x:auto; }
        .ns-body img { max-width:100%; height:auto; }
        .ns-body table { border-collapse:collapse; }
        .ns-body td, .ns-body th { border:1px solid #ccc; padding:3px 6px; }
        .ns-item.open .ns-body { display:block; }
        .ns-empty { text-align:center; color:var(--eg-muted); padding:30px 0; }
        .ns-pager { display:flex; justify-content:center; gap:10px; align-items:center; padding:12px; font-size:13px; }
        .help-doc h4 { margin:14px 0 4px; color:var(--eg-dark); }
        .help-doc li { margin:3px 0; }
        .ns-mask { position:fixed; top:0; left:0; right:0; bottom:0; background:rgba(0,0,0,.4); display:none; z-index:10050; align-items:center; justify-content:center; }
        .ns-mask.on { display:flex; }
        .ns-modal { background:#fff; border-radius:11px; width:640px; max-width:94vw; max-height:88vh; overflow:auto; padding:18px 20px; }
        table.ns-rd { width:100%; border-collapse:collapse; font-size:13px; margin-bottom:12px; }
        table.ns-rd th, table.ns-rd td { border-bottom:1px solid var(--eg-line); padding:6px 8px; text-align:left; }
        table.ns-rd th { background:#f8f9fa; color:var(--eg-dark); }
        .ns-un { display:flex; flex-wrap:wrap; gap:6px; margin-bottom:12px; }
        .ns-un span { background:#f3e3e0; color:#a33; border-radius:14px; padding:2px 10px; font-size:12px; }
        @media (max-width:640px) { .ns-body { padding-left:18px; } .ns-date { flex-basis:76px; } }
        @media print { .page-help-btn, .ns-card-form { display:none !important; } }
    </style>
</head>
<body class="nav-sm">
<div class="container body">
<div class="main_container">
    <?php include '../partPage/sideAndTopBarMenu.html' ?>
    <div class="right_col" role="main">
        <div class="page-title" style="display:flex;align-items:center;flex-wrap:wrap;">
            <h2 style="margin:6px 0;">公告通知
                <small style="color:#8a9bab;">發佈給同事的公告或通知</small></h2>
            <?php if ($__adv): ?>
            <a href="createEvent.php" style="margin-left:auto;margin-right:10px;font-size:13px;color:#8a9bab;">進階管理頁 »</a>
            <button id="btnPageHelp" class="page-help-btn"><i class="fa fa-question-circle"></i> 使用說明</button>
            <?php else: ?>
            <button id="btnPageHelp" class="page-help-btn" style="margin-left:auto;"><i class="fa fa-question-circle"></i> 使用說明</button>
            <?php endif; ?>
        </div>
        <div class="clearfix"></div>

        <div class="ns-wrap">
            <div class="ns-tabs">
                <button type="button" class="ns-tab on" data-kind="announce">公告</button>
                <button type="button" class="ns-tab" data-kind="notice">通知</button>
                <button type="button" class="ns-tab" data-kind="contact">聯絡單</button>
            </div>
            <div id="nsMsg" class="ns-msg"></div>

            <div class="ns-card ns-card-form" id="nsForm" style="display:none;">
                <div class="ns-card-head"><i class="fa fa-plus-circle"></i><h2 id="nsFormTitle">新增公告</h2></div>
                <div class="ns-card-body">
                    <div class="ns-2col">
                        <div class="ns-col">
                            <div class="ns-f">
                                <label for="nsTitle">標題 <span class="req">*</span></label>
                                <input type="text" id="nsTitle" class="ns-in" maxlength="100" autocomplete="off">
                                <div class="ns-err" id="nsTitleErr"></div>
                            </div>
                            <div class="ns-f">
                                <label>內容 <span class="req">*</span><span class="hint" id="nsCnt"></span>
                                    <span class="hint">可貼上 Word 的表格與格式；工具列「圖片」或直接貼上截圖即可把圖放在文字中間</span></label>
                                <div id="nsEditor"></div>
                                <div class="ns-err" id="nsBodyErr"></div>
                            </div>
                        </div>
                        <div class="ns-col">
                            <div class="ns-f">
                                <label>對象 <span class="req">*</span><span class="hint" id="nsTgHint">不選＝全體同仁；可加入部門或個人</span></label>
                                <div class="ns-chips" id="nsChips" style="margin-bottom:8px;"></div>
                                <div class="ns-quick" id="nsQuick" style="display:none;">
                                    <button type="button" class="ns-mini" data-q="all">全體同仁</button>
                                    <button type="button" class="ns-mini" data-q="am">全體廠商</button>
                                    <button type="button" class="ns-mini" data-q="ac">全體客戶</button>
                                </div>
                                <div class="ns-pick">
                                    <select id="nsDept" class="ns-in" data-eg-filter="輸入部門名稱篩選…"><option value="">＋ 加入部門…</option></select>
                                    <select id="nsUser" class="ns-in" data-eg-filter="輸入姓名篩選…"><option value="">＋ 加入人員…</option></select>
                                    <div class="ns-sr" id="nsMakerBox" style="display:none;">
                                        <input type="text" id="nsMakerKw" class="ns-in" placeholder="＋ 加入廠商：輸入廠商編號或名稱查詢…" autocomplete="off" data-eg-skip>
                                        <div class="ns-sr-list" id="nsMakerList" style="display:none;"></div>
                                    </div>
                                    <div class="ns-sr" id="nsCustBox" style="display:none;">
                                        <input type="text" id="nsCustKw" class="ns-in" placeholder="＋ 加入客戶：輸入客戶編號或名稱查詢…" autocomplete="off" data-eg-skip>
                                        <div class="ns-sr-list" id="nsCustList" style="display:none;"></div>
                                    </div>
                                </div>
                            </div>
                            <div class="ns-f" id="nsModeRow" style="display:none;">
                                <label for="nsMode">同仁通知方式<span class="hint">廠商、客戶不在系統內，請列印後送出並於收回簽名後掃描存檔</span></label>
                                <select id="nsMode" class="ns-in">
                                    <option value="read">已閱（同仁按「確認已閱」）</option>
                                    <option value="sign">回簽（同仁需按回簽，列印時蓋章）</option>
                                    <option value="reply">回覆＋回簽</option>
                                </select>
                            </div>
                            <div class="ns-f" id="nsUntilRow">
                                <label for="nsUntil">公告至<span class="hint">留空＝長期張貼</span></label>
                                <input type="date" id="nsUntil" class="ns-in">
                                <div class="ns-err" id="nsUntilErr"></div>
                            </div>
                            <div class="ns-f">
                                <label for="nsFiles">附件<span class="hint">選填，可多個；單檔 ≤ 20MB</span></label>
                                <input type="file" id="nsFiles" class="ns-in" multiple>
                            </div>
                        </div>
                    </div>
                    <div class="ns-actions"><button type="button" class="ns-btn" id="nsSend"><i class="fa fa-paper-plane"></i> 發布</button></div>
                </div>
            </div>
            <div class="ns-card" id="nsNoPost" style="display:none;"><div class="ns-card-body" style="color:var(--eg-muted);">您目前沒有發布權限，只能查看。需要發布請洽管理員開通「新增公告/通知」。</div></div>

            <div class="ns-card">
                <div class="ns-card-head"><i class="fa fa-list"></i><h2 id="nsListTitle">公告列表</h2></div>
                <div class="ns-bar"><input type="text" id="nsKw" class="ns-in" placeholder="搜尋標題、內容或發布人"></div>
                <div id="nsList"></div>
                <div class="ns-pager" id="nsPager"></div>
            </div>
        </div>
    </div>
    <?php include '../partPage/footer.html' ?>
</div></div>

<div class="ns-mask" id="helpUseMask"><div class="ns-modal help-doc">
    <h3 style="margin-top:0;">使用說明</h3>
    <h4>這是什麼</h4>
    <p>發佈給同事的訊息。「公告」是公開張貼、可設張貼期限；「通知」是單純告知；「聯絡單」是正式的聯絡單據（單號 OI＋民國年3碼＋MMDD＋流水3碼），除了同仁還可以指定廠商、客戶（含全體廠商／全體客戶）。公告與通知會推播到同事的手機／系統鈴鐺；聯絡單的同仁可設「已閱」或「回簽」。</p>
    <h4>怎麼發</h4>
    <ol>
        <li>先選上方「公告」或「通知」。</li>
        <li>填標題、內容（可像 Word 一樣設定格式、貼表格與圖片）；對象不選就是全體同仁，也可加入指定部門或個人。</li>
        <li>需要附檔就選檔案，按「發布」即可。</li>
    </ol>
    <h4>聯絡單</h4>
    <ul>
        <li>對象至少選一項：全體同仁、部門、人員、廠商、客戶（可複選，也可只發給廠商或客戶，這時不會通知任何同仁）。</li>
        <li>廠商、客戶不在系統內，沒有通知可收：請按清單的「列印」印出聯絡單（回簽的同仁會蓋章）送出，對方簽回後再按「存回簽」把掃描檔存回這張聯絡單。</li>
        <li>歷史檔案匯入的舊聯絡單也在這裡一起查詢（單號、標題、廠商／客戶名稱都能搜尋）。</li>
    </ul>
    <h4>下方清單</h4>
    <ul>
        <li>只列人工發佈的訊息，系統自動產生的通知（簽核、異常單…）不會出現。</li>
        <li>點一則可展開內容與附件。</li>
        <li>自己發的可按「已閱 N/M」查看誰已閱、閱讀時間與還沒讀的人；也能刪除。</li>
    </ul>
    <h4>注意</h4>
    <ul>
        <li>若公司設定公告需要核准，按發布後會先送給核准人，核准後才正式發出。</li>
        <li>已通過核准的訊息只有全站管理員能刪除。</li>
        <li>回簽、翻譯、共同編輯等進階功能請洽管理員使用進階管理頁。</li>
    </ul>
    <div style="text-align:right;"><button class="ns-btn alt" id="helpClose">關閉</button></div>
</div></div>

<div class="ns-mask" id="pvMask"><div style="background:#fff;width:900px;max-width:96vw;height:86vh;border-radius:6px;display:flex;flex-direction:column;overflow:hidden;">
    <div style="display:flex;align-items:center;gap:10px;padding:8px 14px;border-bottom:1px solid #e5e5e5;">
        <b id="pvTitle" style="flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"></b>
        <a id="pvDl" class="ns-btn alt" href="#"><i class="fa fa-download"></i> 下載</a>
        <button type="button" id="pvClose" class="ns-btn alt">關閉</button>
    </div>
    <div id="pvBody" style="flex:1;min-height:0;overflow:auto;background:#f4f4f4;padding:6px;"></div>
</div></div>
<div class="ns-mask" id="rdMask"><div class="ns-modal">
    <h3 style="margin-top:0;font-size:16px;color:var(--eg-dark);" id="rdTitle"></h3>
    <div id="rdBody"></div>
    <div style="text-align:right;"><button class="ns-btn alt" id="rdClose">關閉</button></div>
</div></div>

<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/nprogress.js"></script>
<script src="../../resource/js/custom.min.js"></script>
<script src="../../resource/js/eg_date_fmt.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_date_fmt.js') ?>"></script>
<script src="../../resource/js/eg_richtext.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_richtext.js') ?>"></script>
<script src="../../resource/js/eg_input_rules.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_input_rules.js') ?>"></script>
<script>
$(document).ready(function(){
    var $am = $('#sidebar-menu .nav.side-menu > li.active');
    if ($am.length) { $am.removeClass('active').find('ul.child_menu').hide(); $am.find('li.current-page').removeClass('current-page'); }
    $('#sidebar-menu').css('visibility','visible');
});
(function () {
    var API = '../../src/store/NoticeSimple_API.php';
    var DOC_API = '../../src/store/NoticeDoc_API.php';
    var S = { kind: 'announce', page: 1, csrf: '', canPost: false, isAdmin: false, targets: [], names: {}, today: '', allStaff: false, allMaker: false, allCust: false, makers: {}, custs: {} };
    var KN = { announce: '公告', notice: '通知', contact: '聯絡單' };
    var ed = null, kwTimer = null;

    function esc(s) { return $('<i>').text(s == null ? '' : s).html(); }
    function fd(s) { return window.egFmtDate ? egFmtDate((s || '').substr(0, 10)) : (s || ''); }
    function ft(s) { return s ? fd(s) + ' ' + String(s).substr(11, 5) : ''; }
    function msg(t, ok) { $('#nsMsg').attr('class', 'ns-msg ' + (ok ? 'ok' : 'no')).text(t); if (ok) setTimeout(function () { $('#nsMsg').attr('class', 'ns-msg'); }, 5000); }
    function fail(x) { var m = ''; try { m = JSON.parse(x.responseText).error; } catch (e) {} msg(m || '操作失敗（' + x.status + '）', false); }

    function applyKind() {
        var isA = S.kind === 'announce', isC = S.kind === 'contact', nm = KN[S.kind];
        $('.ns-tab').removeClass('on').filter('[data-kind=' + S.kind + ']').addClass('on');
        $('#nsFormTitle').text('新增' + nm); $('#nsListTitle').text(nm + '列表');
        $('#nsUntilRow').toggle(isA);
        $('#nsQuick,#nsMakerBox,#nsCustBox,#nsModeRow').toggle(isC);
        $('#nsTgHint').text(isC ? '必選：全體同仁、部門、人員、廠商、客戶皆可複選' : '不選＝全體同仁；可加入部門或個人');
        renderChips();
    }

    function renderChips() {
        var h = '', isC = S.kind === 'contact', any = false;
        if (isC) {
            if (S.allStaff) { h += '<span class="ns-chip all">全體同仁<b data-k="all">×</b></span>'; any = true; }
            if (S.allMaker) { h += '<span class="ns-chip party">全體廠商<b data-k="am">×</b></span>'; any = true; }
            if (S.allCust)  { h += '<span class="ns-chip party">全體客戶<b data-k="ac">×</b></span>'; any = true; }
            Object.keys(S.makers).forEach(function (id) { h += '<span class="ns-chip party">廠商：' + esc(S.makers[id]) + '<b data-k="m:' + esc(id) + '">×</b></span>'; any = true; });
            Object.keys(S.custs).forEach(function (id) { h += '<span class="ns-chip party">客戶：' + esc(S.custs[id]) + '<b data-k="c:' + esc(id) + '">×</b></span>'; any = true; });
        } else if (!S.targets.length) h = '<span class="ns-chip all">全體同仁</span>';
        S.targets.forEach(function (t, i) { h += '<span class="ns-chip">' + esc(S.names[t] || t) + '<b data-k="t:' + i + '">×</b></span>'; any = true; });
        if (isC && !any) h = '<span class="ns-chip none">尚未選擇對象</span>';
        $('#nsChips').html(h);
        $('#nsQuick button').each(function () { var q = $(this).data('q'); $(this).toggleClass('on', q === 'all' ? S.allStaff : (q === 'am' ? S.allMaker : S.allCust)); });
    }
    $('#nsChips').on('click', 'b', function () {
        var k = String($(this).data('k'));
        if (k === 'all') S.allStaff = false; else if (k === 'am') S.allMaker = false; else if (k === 'ac') S.allCust = false;
        else if (k.indexOf('m:') === 0) delete S.makers[k.substr(2)];
        else if (k.indexOf('c:') === 0) delete S.custs[k.substr(2)];
        else if (k.indexOf('t:') === 0) S.targets.splice(+k.substr(2), 1);
        renderChips();
    });
    $('#nsQuick').on('click', 'button', function () {
        var q = $(this).data('q');
        if (q === 'all') S.allStaff = !S.allStaff; else if (q === 'am') S.allMaker = !S.allMaker; else S.allCust = !S.allCust;
        renderChips();
    });
    // 廠商／客戶：輸入編號或名稱即時查（後端 ai_party_search）
    function partySearch(type, kwSel, listSel, store) {
        var t = null;
        $(kwSel).on('input', function () {
            var kw = $.trim(this.value), $l = $(listSel);
            clearTimeout(t);
            if (!kw) { $l.hide().empty(); return; }
            t = setTimeout(function () {
                $.get(API, { action: 'party_search', type: type, kw: kw }, function (r) {
                    var h = '';
                    (r.rows || []).forEach(function (x) {
                        h += '<div data-id="' + esc(x.id) + '" data-name="' + esc(x.full || x.name) + '">' + esc(x.full || x.name) + '<small>' + esc(x.id) + '</small></div>';
                    });
                    $l.html(h || '<div style="cursor:default;color:#8a9bab;">查無符合的資料</div>').show();
                }, 'json');
            }, 250);
        });
        $(listSel).on('click', 'div[data-id]', function () {
            S[store][String($(this).data('id'))] = String($(this).data('name'));
            $(listSel).hide().empty(); $(kwSel).val(''); renderChips();
        });
    }
    partySearch('maker', '#nsMakerKw', '#nsMakerList', 'makers');
    partySearch('customer', '#nsCustKw', '#nsCustList', 'custs');
    function addTarget(v, name) { if (v && S.targets.indexOf(v) < 0) { S.targets.push(v); S.names[v] = name; renderChips(); } }
    $('#nsDept').on('change', function () { var v = this.value; if (v) addTarget('dept-' + v, '部門：' + $(this).find('option:selected').text()); this.selectedIndex = 0; });
    $('#nsUser').on('change', function () {
        var $o = $(this).find('option:selected');
        if (this.value) addTarget('user-' + this.value, $o.attr('data-name'));
        this.selectedIndex = 0;
    });

    /* ---------- 圖文編輯器（同管理頁：EGRichText doc 模式；圖片走 NoticeDoc_API） ---------- */
    function upload(file, done) {
        var f = new FormData();
        f.append('action', 'asset_upload'); f.append('csrf', S.csrf); f.append('file', file);
        $.ajax({ url: DOC_API, type: 'POST', data: f, processData: false, contentType: false, dataType: 'json' })
         .done(function (r) { if (r && r.ok) done(r.id); else alert((r && r.error) || '圖片上傳失敗'); })
         .fail(function (x) { var m = ''; try { m = JSON.parse(x.responseText).error; } catch (e) {} alert(m || '圖片上傳失敗'); });
    }
    function pickImage(insert) {
        var inp = $('<input type="file" accept="image/jpeg,image/png,image/gif" style="position:fixed;left:-9999px;">').appendTo('body');
        inp.on('change', function () {
            var f = this.files && this.files[0];
            inp.remove();
            if (f) upload(f, function (id) { insert(id, { width: '60%' }); });
        });
        inp.trigger('click');
    }
    function initEditor() {
        if (ed || !window.EGRichText) return;
        ed = EGRichText.attach('#nsEditor', {
            profile: 'doc', pageSize: 'A4', orientation: 'portrait', height: 460,
            placeholder: '在這裡輸入內容…（可直接貼上 Word 的表格與格式；圖片請按工具列的圖片鈕或直接貼上截圖）',
            assetUrl: function (id) { return DOC_API + '?action=asset&id=' + id; },
            onInsertImage: pickImage,
            onChange: function () {
                var n = ((ed.text() || '').replace(/\s+/g, ' ')).trim().length;
                $('#nsCnt').text(n + ' / 2000').css('color', n > 2000 ? '#e74c3c' : '');
                $('#nsBodyErr').text('');
            }
        });
    }

    function load() {
        $.get(API, { action: 'list', kind: S.kind, page: S.page, kw: $('#nsKw').val() }, function (r) {
            var h = '';
            (r.rows || []).forEach(function (x) {
                var body = x.html ? x.html : esc(x.text).replace(/\n/g, '<br>');
                var tg = x.targets || {}, meta = '發布人：' + esc(x.creator || '');
                if (tg.all) meta += '　全體同仁';
                if (tg.dept && tg.dept.length) meta += '　部門：' + esc(tg.dept.join('、'));
                if (tg.user && tg.user.length) meta += '　人員：' + esc(tg.user.join('、'));
                if (x.parties && x.parties.length) meta += '　' + esc(x.parties.join('、'));
                var tags = '';
                if (x.contact_no) tags += '<span class="ns-tag">' + esc(x.contact_no) + '</span>';
                if (x.archive) tags += '<span class="ns-tag no">歷史檔案</span>';
                if (x.until) tags += '<span class="ns-tag' + (x.expired ? ' exp' : '') + '">' + (x.expired ? '已過期 ' : '公告至 ') + fd(x.until) + '</span>';
                var files = '', scans = '';
                (x.files || []).forEach(function (f) {
                    if (f.scan) {
                        scans += '<a class="ns-file" data-pv="' + (/\.(jpe?g|png|gif|webp|bmp|pdf)$/i.test(f.name || '') ? 1 : 0) + '" data-id="' + f.id + '" data-name="' + esc(f.name) + '" href="../../src/store/_eventFile.php?t=e&id=' + f.id + '&dl=1"><i class="fa fa-paperclip"></i> ' + esc(f.name) + '</a>'
                              + (x.can_scan ? '<span class="del" data-fid="' + f.id + '" title="刪除這個掃描檔">×</span>' : '') + '　';
                        return;
                    }
                    var pv = /\.(jpe?g|png|gif|webp|bmp|pdf)$/i.test(f.name || '');
                    files += '<a class="ns-file" data-pv="' + (pv ? 1 : 0) + '" data-id="' + f.id + '" data-name="' + esc(f.name) + '" href="../../src/store/_eventFile.php?t=e&id=' + f.id + '&dl=1"><i class="fa fa-paperclip"></i> ' + esc(f.name) + '</a>　';
                });
                var acts = '';
                if (x.read != null) acts += '<button type="button" class="ns-mini rd" data-id="' + x.id + '"><i class="fa fa-eye"></i> 已閱 ' + x.read + (x.should != null ? '/' + x.should : '') + '</button>';
                if (x.can_print) acts += '<a class="ns-mini" target="_blank" rel="noopener" href="createEvent.php?print_contact=' + x.id + '"><i class="fa fa-print"></i> 列印</a>';
                if (x.can_scan) acts += '<button type="button" class="ns-mini scan" data-id="' + x.id + '"><i class="fa fa-upload"></i> 存回簽</button>';
                if (x.can_delete) acts += '<button type="button" class="ns-mini del" data-id="' + x.id + '">刪除</button>';
                h += '<div class="ns-item" data-id="' + x.id + '"><div class="ns-hd"><div class="ns-date">' + fd(x.date)
                   + (x.created_at ? '<small>' + String(x.created_at).substr(11, 5) + '</small>' : '') + '</div>'
                   + '<div class="ns-main"><div class="ns-ttl">' + tags + esc(x.title) + (x.files.length ? ' <i class="fa fa-paperclip" style="color:#8a9bab;"></i>' : '') + '</div>'
                   + '<div class="ns-meta">' + meta + '</div></div><div class="ns-acts">' + acts + '</div></div>'
                   + '<div class="ns-body">' + body + (files ? '<div style="margin-top:8px;">' + files + '</div>' : '')
                   + (scans ? '<div class="ns-scan"><b>回簽掃描檔：</b>' + scans + '</div>' : '') + '</div></div>';
            });
            $('#nsList').html(h || '<div class="ns-empty">目前沒有' + KN[S.kind] + '</div>');
            var pages = Math.max(1, Math.ceil(r.total / r.per));
            $('#nsPager').html(r.total > r.per
                ? '<button class="ns-btn alt" data-p="' + (r.page - 1) + '"' + (r.page <= 1 ? ' disabled' : '') + '>上一頁</button>第 ' + r.page + ' / ' + pages + ' 頁（共 ' + r.total + ' 則）<button class="ns-btn alt" data-p="' + (r.page + 1) + '"' + (r.page >= pages ? ' disabled' : '') + '>下一頁</button>'
                : (r.total ? '共 ' + r.total + ' 則' : ''));
        }, 'json').fail(fail);
    }
    // 附件：圖片/PDF 以跳窗檢視（跳窗內另附下載鈕），其他格式維持下載
    $('#nsList').on('click', 'a.ns-file', function (e) {
        if (String($(this).data('pv')) !== '1') return;
        e.preventDefault();
        var id = $(this).data('id'), nm = String($(this).data('name') || '');
        var u = '../../src/store/_eventFile.php?t=e&id=' + id;
        $('#pvTitle').text(nm);
        $('#pvDl').attr('href', u + '&dl=1');
        $('#pvBody').html(/\.pdf$/i.test(nm)
            ? '<iframe src="' + u + '" style="width:100%;height:100%;border:0;"></iframe>'
            : '<img src="' + u + '" alt="" style="max-width:100%;max-height:100%;display:block;margin:auto;">');
        $('#pvMask').addClass('on');
    });
    $('#pvMask').on('click', function (e) { if (e.target === this || $(e.target).closest('#pvClose').length) { $(this).removeClass('on'); $('#pvBody').empty(); } });
    $(document).on('keydown', function (e) { if (e.key === 'Escape' && $('#pvMask').hasClass('on')) { $('#pvMask').removeClass('on'); $('#pvBody').empty(); } });
    $('#nsPager').on('click', 'button', function () { if (!this.disabled) { S.page = +$(this).data('p'); load(); } });
    $('#nsList').on('click', '.ns-hd', function (e) { if ($(e.target).closest('.ns-acts').length) return; $(this).parent().toggleClass('open'); });
    $('#nsList').on('click', '.ns-mini.del', function () {
        if (!confirm('確定要刪除這則嗎？刪除後同仁將看不到，無法復原。')) return;
        $.post(API, { action: 'delete', id: $(this).data('id'), csrf: S.csrf }, function () { msg('已刪除', true); load(); }, 'json').fail(fail);
    });
    $('#nsList').on('click', '.ns-mini.rd', function () {
        var id = $(this).data('id');
        // 點開即刷新：每次都向後端取最新名單
        $.get(API, { action: 'readers', id: id }, function (r) {
            var h = '<div style="font-size:12.5px;color:var(--eg-muted);margin-bottom:8px;">發布時間：' + (ft(r.published_at) || '—') + '</div>';
            h += '<div style="font-weight:700;color:var(--eg-dark);margin-bottom:4px;">已閱（' + r.read.length + ' 人）</div>';
            if (r.read.length) {
                h += '<table class="ns-rd"><thead><tr><th>部門</th><th>姓名</th><th>收到原因</th><th>閱讀時間</th><th>回簽／回覆</th></tr></thead><tbody>';
                r.read.forEach(function (p) {
                    var more = [];
                    if (p.signed_at) more.push('回簽 ' + ft(p.signed_at));
                    if (p.replied_at) more.push('回覆 ' + ft(p.replied_at));
                    h += '<tr><td>' + esc(p.dept) + '</td><td>' + esc(p.name) + '</td><td>' + esc(p.why || '') + '</td><td>' + (ft(p.read_at) || '—') + '</td><td>' + (more.join('<br>') || '') + '</td></tr>';
                });
                h += '</tbody></table>';
            } else h += '<div style="color:var(--eg-muted);margin-bottom:12px;">還沒有人已閱</div>';
            h += '<div style="font-weight:700;color:var(--eg-dark);margin-bottom:4px;">尚未閱讀（' + r.unread.length + ' 人）</div><div class="ns-un">';
            r.unread.forEach(function (p) { h += '<span>' + (p.dept ? esc(p.dept) + ' ' : '') + esc(p.name) + (p.why ? '（' + esc(p.why) + '）' : '') + '</span>'; });
            h += r.unread.length ? '</div>' : '<span style="color:var(--eg-muted);">全部已閱</span></div>';
            $('#rdTitle').text(r.title); $('#rdBody').html(h); $('#rdMask').addClass('on');
        }, 'json').fail(fail);
    });
    // 儲存印出回簽之聯絡單：選掃描檔 → 存回這張聯絡單
    $('#nsList').on('click', '.ns-mini.scan', function () {
        var id = $(this).data('id');
        var inp = $('<input type="file" multiple accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.bmp" style="position:fixed;left:-9999px;">').appendTo('body');
        inp.on('change', function () {
            var fs = this.files; if (!fs || !fs.length) { inp.remove(); return; }
            var f = new FormData(); f.append('action', 'scan_upload'); f.append('csrf', S.csrf); f.append('id', id);
            for (var i = 0; i < fs.length; i++) f.append('scan_files[]', fs[i]);
            inp.remove();
            $.ajax({ url: API, method: 'POST', data: f, processData: false, contentType: false, dataType: 'json' })
             .done(function (r) { msg(r.msg || '已儲存', true); load(); }).fail(fail);
        });
        inp.trigger('click');
    });
    $('#nsList').on('click', '.ns-scan .del', function () {
        if (!confirm('確定要刪除這個回簽掃描檔嗎？')) return;
        $.post(API, { action: 'scan_delete', file_id: $(this).data('fid'), csrf: S.csrf }, function () { msg('已刪除', true); load(); }, 'json').fail(fail);
    });
    $('#rdClose').on('click', function () { $('#rdMask').removeClass('on'); });
    $('#rdMask').on('mousedown', function (e) { if (e.target === this) $(this).removeClass('on'); });
    $('#nsKw').on('input', function () { clearTimeout(kwTimer); kwTimer = setTimeout(function () { S.page = 1; load(); }, 350); });
    $('.ns-tab').on('click', function () { S.kind = $(this).data('kind'); S.page = 1; applyKind(); load(); });

    function bad(sel, errSel, t) { $(sel).addClass('bad'); $(errSel).text(t); }
    $('#nsTitle,#nsUntil').on('input change', function () { $(this).removeClass('bad'); $('#' + this.id + 'Err').text(''); });
    $('#nsSend').on('click', function () {
        $('.ns-in').removeClass('bad'); $('.ns-err').text('');
        var t = $.trim($('#nsTitle').val()), u = $('#nsUntil').val(), ok = true;
        var html = ed ? ed.get() : '', txt = ed ? $.trim(ed.text() || '') : '';
        if (!t) { bad('#nsTitle', '#nsTitleErr', '請輸入標題'); ok = false; }
        if (!txt && !/<img\b/i.test(html)) { $('#nsBodyErr').text('請輸入內容'); ok = false; }
        else if (txt.replace(/\s+/g, ' ').length > 2000) { $('#nsBodyErr').text('內容最多 2000 字（目前 ' + txt.replace(/\s+/g, ' ').length + ' 字）'); ok = false; }
        if (S.kind === 'contact' && !S.allStaff && !S.targets.length && !S.allMaker && !S.allCust && !Object.keys(S.makers).length && !Object.keys(S.custs).length) {
            $('#nsChips').after('<div class="ns-err" id="nsTgErr">請至少選擇一個對象</div>'); setTimeout(function () { $('#nsTgErr').remove(); }, 4000); ok = false;
        }
        if (S.kind === 'announce' && u && u < S.today) { bad('#nsUntil', '#nsUntilErr', '「公告至」不可早於今天'); ok = false; }
        if (!ok) return;
        var f = new FormData();
        f.append('action', 'post'); f.append('csrf', S.csrf); f.append('kind', S.kind);
        f.append('title', t); f.append('content_html', html);
        if (S.kind === 'announce' && u) f.append('until', u);
        S.targets.forEach(function (x) { f.append('targets[]', x); });
        if (S.kind === 'contact') {
            if (S.allStaff) f.append('targets[]', 'all');
            f.append('mode', $('#nsMode').val());
            if (S.allMaker) f.append('all_maker', 1);
            if (S.allCust) f.append('all_cust', 1);
            Object.keys(S.makers).forEach(function (id) { f.append('makers[]', id); });
            Object.keys(S.custs).forEach(function (id) { f.append('custs[]', id); });
        }
        var fs = $('#nsFiles')[0].files;
        for (var i = 0; i < fs.length; i++) f.append('notice_files[]', fs[i]);
        var $b = $(this).prop('disabled', true);
        $.ajax({ url: API, method: 'POST', data: f, processData: false, contentType: false, dataType: 'json' })
         .done(function (r) {
            msg(r.msg || '已發布', true);
            $('#nsTitle,#nsUntil').val(''); $('#nsFiles').val(''); if (ed) ed.set(''); $('#nsCnt').text('');
            S.targets = []; S.allStaff = S.allMaker = S.allCust = false; S.makers = {}; S.custs = {}; renderChips(); S.page = 1; load();
         }).fail(fail).always(function () { $b.prop('disabled', false); });
    });

    $('#btnPageHelp').on('click', function () { $('#helpUseMask').addClass('on'); });
    $('#helpClose').on('click', function () { $('#helpUseMask').removeClass('on'); });
    $('#helpUseMask').on('mousedown', function (e) { if (e.target === this) $(this).removeClass('on'); });

    $.get(API, { action: 'boot' }, function (r) {
        S.csrf = r.csrf; S.canPost = r.can_post; S.isAdmin = r.is_admin; S.today = r.today;
        r.depts.forEach(function (d) { $('#nsDept').append($('<option>').val(d.id).text(d.name)); });
        r.people.forEach(function (p) { $('#nsUser').append($('<option>').val(p.id).text(p.label).attr('data-name', p.label.replace(/　+/g, ' '))); });
        $('#nsUntil').attr('min', S.today);
        $('#nsForm').toggle(S.canPost); $('#nsNoPost').toggle(!S.canPost);
        if (S.canPost) initEditor();
        renderChips(); applyKind(); load();
    }, 'json').fail(fail);
})();
</script>
</body>
</html>
