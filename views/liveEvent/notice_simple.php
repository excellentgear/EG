<?php
/**
 * 公告／通知（簡易版）— 給一般使用者：發一則、看自己相關的。
 * 進階功能（回簽、多語、共同編輯、核准設定…）請用管理頁 createEvent.php。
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
        #sidebar-menu { visibility: hidden; }
        .right_col .page-title { margin:8px 0 4px; overflow:hidden; clear:both; }
        .page-help-btn { height:30px; font-size:13px; padding:0 12px; border:1px solid #d98a33; border-radius:15px; background:#F0A24B; color:#fff; cursor:pointer; }
        .page-help-btn:hover { background:#d98a33; }
        .ns-wrap { max-width:980px; margin:0 auto; clear:both; }
        .ns-tabs { display:flex; gap:8px; margin:10px 0 12px; }
        .ns-tab { flex:0 0 auto; padding:8px 26px; border:1.5px solid #D8BE93; border-radius:20px; background:#fff; color:#5b3a1e; font-size:15px; cursor:pointer; }
        .ns-tab.on { background:#F0A24B; border-color:#d98a33; color:#fff; font-weight:bold; }
        .ns-card { background:#FDF8EF; border:1.5px solid #E8D5B5; border-radius:10px; padding:14px 16px; margin-bottom:14px; }
        .ns-card h3 { margin:0 0 10px; font-size:16px; color:#5b3a1e; }
        .ns-row { margin-bottom:10px; }
        .ns-row label.ns-lb { display:block; font-size:13px; color:#8a6d45; margin-bottom:3px; }
        .ns-in { width:100%; box-sizing:border-box; border:1px solid #D8BE93; border-radius:5px; padding:7px 9px; font-size:14px; background:#fff; }
        textarea.ns-in { min-height:110px; resize:vertical; }
        .ns-err { color:#DD5138; font-size:12px; margin-top:3px; min-height:0; }
        .ns-in.bad { border-color:#DD5138; background:#fff5f3; }
        .ns-chips { display:flex; flex-wrap:wrap; gap:6px; margin:6px 0; }
        .ns-chip { background:#F7E0BD; color:#5b3a1e; border-radius:14px; padding:3px 10px; font-size:13px; }
        .ns-chip b { cursor:pointer; margin-left:6px; color:#a15a1c; }
        .ns-chip.all { background:#F0A24B; color:#fff; }
        .ns-pick { display:flex; gap:8px; flex-wrap:wrap; }
        .ns-pick select { flex:1 1 220px; min-width:0; }
        .ns-btn { border:1px solid #d98a33; background:#F0A24B; color:#fff; border-radius:6px; padding:8px 22px; font-size:14px; cursor:pointer; }
        .ns-btn:hover { background:#d98a33; }
        .ns-btn[disabled] { opacity:.55; cursor:default; }
        .ns-btn.alt { background:#fff; color:#5b3a1e; border-color:#D8BE93; }
        .ns-bar { display:flex; gap:8px; align-items:center; margin-bottom:8px; flex-wrap:wrap; }
        .ns-bar input { flex:1 1 200px; }
        .ns-item { background:#fff; border:1px solid #EADFC8; border-radius:8px; margin-bottom:8px; }
        .ns-hd { display:flex; gap:10px; align-items:flex-start; padding:10px 12px; cursor:pointer; }
        .ns-date { flex:0 0 86px; font-size:13px; color:#8a6d45; padding-top:1px; }
        .ns-main { flex:1 1 auto; min-width:0; }
        .ns-ttl { font-size:15px; color:#3d2a14; font-weight:bold; word-break:break-all; }
        .ns-meta { font-size:12px; color:#8a6d45; margin-top:3px; }
        .ns-tag { display:inline-block; padding:0 8px; border-radius:10px; font-size:11px; line-height:18px; background:#F7E0BD; color:#5b3a1e; margin-right:4px; }
        .ns-tag.exp { background:#e6e0d8; color:#7a6a58; }
        .ns-body { display:none; padding:2px 14px 12px 108px; color:#333; font-size:14px; line-height:1.7; word-break:break-all; }
        .ns-body img { max-width:100%; height:auto; }
        .ns-item.open .ns-body { display:block; }
        .ns-del { flex:0 0 auto; border:1px solid #DD5138; color:#DD5138; background:#fff; border-radius:5px; font-size:12px; padding:2px 10px; cursor:pointer; }
        .ns-empty { text-align:center; color:#8a6d45; padding:30px 0; }
        .ns-pager { display:flex; justify-content:center; gap:10px; align-items:center; margin:10px 0; font-size:13px; color:#5b3a1e; }
        .ns-msg { padding:8px 12px; border-radius:6px; margin-bottom:10px; display:none; font-size:14px; }
        .ns-msg.ok { background:#F7E0BD; color:#5b3a1e; display:block; }
        .ns-msg.no { background:#fbe3dd; color:#a8321f; display:block; }
        .help-doc h4 { margin:14px 0 4px; color:#5b3a1e; }
        .help-doc li { margin:3px 0; }
        .ns-mask { position:fixed; inset:0; background:rgba(0,0,0,.4); display:none; z-index:10050; align-items:center; justify-content:center; }
        .ns-mask.on { display:flex; }
        .ns-modal { background:#fff; border-radius:10px; width:600px; max-width:94vw; max-height:88vh; overflow:auto; padding:18px 20px; }
        @media (max-width:640px) { .ns-body { padding-left:14px; } .ns-date { flex-basis:70px; } }
        @media print { .page-help-btn, .ns-card { display:none !important; } }
    </style>
</head>
<body class="nav-sm">
<div class="container body">
<div class="main_container">
    <?php include '../partPage/sideAndTopBarMenu.html' ?>
    <div class="right_col" role="main">
        <div class="page-title" style="display:flex;align-items:center;flex-wrap:wrap;">
            <h2 style="margin:6px 0;">公告通知
                <small style="color:#8a6d45;">發佈給同事的公告或通知</small></h2>
            <?php if ($__adv): ?>
            <a href="createEvent.php" style="margin-left:auto;margin-right:10px;font-size:13px;color:#8a6d45;">進階管理頁 »</a>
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
            </div>

            <div id="nsMsg" class="ns-msg"></div>

            <div class="ns-card" id="nsForm" style="display:none;">
                <h3 id="nsFormTitle">發布公告</h3>
                <div class="ns-row">
                    <label class="ns-lb" for="nsTitle">標題</label>
                    <input type="text" id="nsTitle" class="ns-in" maxlength="100" autocomplete="off">
                    <div class="ns-err" id="nsTitleErr"></div>
                </div>
                <div class="ns-row">
                    <label class="ns-lb" for="nsBody">內容 <span id="nsCnt" style="color:#a99070;">0 / 2000</span></label>
                    <textarea id="nsBody" class="ns-in" maxlength="2000"></textarea>
                    <div class="ns-err" id="nsBodyErr"></div>
                </div>
                <div class="ns-row">
                    <label class="ns-lb">對象　<span style="color:#a99070;">不選＝全體同仁；可加入部門或個人</span></label>
                    <div class="ns-chips" id="nsChips"></div>
                    <div class="ns-pick">
                        <select id="nsDept" class="ns-in" data-eg-filter="輸入部門名稱篩選…"><option value="">＋ 加入部門…</option></select>
                        <select id="nsUser" class="ns-in" data-eg-filter="輸入姓名篩選…"><option value="">＋ 加入人員…</option></select>
                    </div>
                </div>
                <div class="ns-row" id="nsUntilRow">
                    <label class="ns-lb" for="nsUntil">公告至　<span style="color:#a99070;">留空＝長期張貼</span></label>
                    <input type="date" id="nsUntil" class="ns-in" style="max-width:200px;">
                    <div class="ns-err" id="nsUntilErr"></div>
                </div>
                <div class="ns-row">
                    <label class="ns-lb" for="nsFiles">附件（選填，可多個）</label>
                    <input type="file" id="nsFiles" multiple>
                </div>
                <button type="button" class="ns-btn" id="nsSend"><i class="fa fa-paper-plane"></i> 發布</button>
            </div>
            <div class="ns-card" id="nsNoPost" style="display:none;color:#8a6d45;">您目前沒有發布權限，只能查看。需要發布請洽管理員開通「新增公告/通知」。</div>

            <div class="ns-bar">
                <input type="text" id="nsKw" class="ns-in" placeholder="搜尋標題、內容或發布人">
            </div>
            <div id="nsList"></div>
            <div class="ns-pager" id="nsPager"></div>
        </div>
    </div>
    <?php include '../partPage/footer.html' ?>
</div></div>

<div class="ns-mask" id="helpUseMask"><div class="ns-modal help-doc">
    <h3 style="margin-top:0;">使用說明</h3>
    <h4>這是什麼</h4>
    <p>發佈給同事的訊息。「公告」是公開張貼、可設張貼期限；「通知」是單純告知。兩者都會推播到同事的手機／系統鈴鐺。</p>
    <h4>怎麼發</h4>
    <ol>
        <li>先選上方「公告」或「通知」。</li>
        <li>填標題、內容；對象不選就是全體同仁，也可加入指定部門或個人。</li>
        <li>需要附檔就選檔案，按「發布」即可。</li>
    </ol>
    <h4>下方清單</h4>
    <ul>
        <li>只列人工發佈的訊息，系統自動產生的通知（簽核、異常單…）不會出現。</li>
        <li>點一則可展開內容與附件；自己發的可看「已閱人數」，也能刪除。</li>
    </ul>
    <h4>注意</h4>
    <ul>
        <li>若公司設定公告需要核准，按發布後會先送給核准人，核准後才正式發出。</li>
        <li>已通過核准的訊息只有全站管理員能刪除。</li>
        <li>回簽、翻譯、共同編輯等進階功能請洽管理員使用進階管理頁。</li>
    </ul>
    <div style="text-align:right;"><button class="ns-btn alt" id="helpClose">關閉</button></div>
</div></div>

<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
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
(function () {
    var API = '../../src/store/NoticeSimple_API.php';
    var S = { kind: 'announce', page: 1, csrf: '', canPost: false, isAdmin: false, targets: [], names: {}, today: '', appr: {} };
    var kwTimer = null;

    function esc(s) { return $('<i>').text(s == null ? '' : s).html(); }
    function fd(s) { return window.egFmtDate ? egFmtDate(s) : (s || ''); }
    function msg(t, ok) { $('#nsMsg').attr('class', 'ns-msg ' + (ok ? 'ok' : 'no')).text(t); if (ok) setTimeout(function () { $('#nsMsg').attr('class', 'ns-msg'); }, 5000); }
    function fail(x) { var m = ''; try { m = JSON.parse(x.responseText).error; } catch (e) {} msg(m || '操作失敗（' + x.status + '）', false); }

    function applyKind() {
        var isA = S.kind === 'announce';
        $('.ns-tab').removeClass('on').filter('[data-kind=' + S.kind + ']').addClass('on');
        $('#nsFormTitle').text(isA ? '發布公告' : '發布通知');
        $('#nsUntilRow').toggle(isA);
    }

    function renderChips() {
        var h = '';
        if (!S.targets.length) h = '<span class="ns-chip all">全體同仁</span>';
        S.targets.forEach(function (t, i) { h += '<span class="ns-chip">' + esc(S.names[t] || t) + '<b data-i="' + i + '">×</b></span>'; });
        $('#nsChips').html(h);
    }
    $('#nsChips').on('click', 'b', function () { S.targets.splice(+$(this).data('i'), 1); renderChips(); });
    function addTarget(v, name) { if (v && S.targets.indexOf(v) < 0) { S.targets.push(v); S.names[v] = name; renderChips(); } }
    $('#nsDept').on('change', function () { var v = this.value; if (v) addTarget('dept-' + v, '部門：' + $(this).find('option:selected').text()); this.selectedIndex = 0; });
    $('#nsUser').on('change', function () {
        var $o = $(this).find('option:selected');
        if (this.value) addTarget('user-' + this.value, $o.attr('data-name'));
        this.selectedIndex = 0;
    });

    $('#nsBody').on('input', function () { $('#nsCnt').text(this.value.length + ' / 2000'); });

    function load() {
        $.get(API, { action: 'list', kind: S.kind, page: S.page, kw: $('#nsKw').val() }, function (r) {
            var h = '';
            (r.rows || []).forEach(function (x) {
                var body = x.html ? x.html : esc(x.text).replace(/\n/g, '<br>');
                var meta = '發布人：' + esc(x.creator || '') + '　對象：' + esc((x.targets || []).join('、') || '—');
                if (x.read != null) meta += '　已閱 ' + x.read + (x.should != null ? ' / ' + x.should : '') + ' 人';
                var tags = '';
                if (x.until) tags += '<span class="ns-tag' + (x.expired ? ' exp' : '') + '">' + (x.expired ? '已過期 ' : '公告至 ') + fd(x.until) + '</span>';
                var files = '';
                (x.files || []).forEach(function (f) { files += '<a href="../../src/store/_eventFile.php?t=e&id=' + f.id + '&dl=1"><i class="fa fa-paperclip"></i> ' + esc(f.name) + '</a>　'; });
                h += '<div class="ns-item" data-id="' + x.id + '"><div class="ns-hd"><div class="ns-date">' + fd(x.date) + '</div>'
                   + '<div class="ns-main"><div class="ns-ttl">' + tags + esc(x.title) + (x.files.length ? ' <i class="fa fa-paperclip" style="color:#a99070;"></i>' : '') + '</div>'
                   + '<div class="ns-meta">' + meta + '</div></div>'
                   + (x.can_delete ? '<button type="button" class="ns-del" data-id="' + x.id + '">刪除</button>' : '') + '</div>'
                   + '<div class="ns-body">' + body + (files ? '<div style="margin-top:8px;">' + files + '</div>' : '') + '</div></div>';
            });
            $('#nsList').html(h || '<div class="ns-empty">目前沒有' + (S.kind === 'announce' ? '公告' : '通知') + '</div>');
            var pages = Math.max(1, Math.ceil(r.total / r.per));
            $('#nsPager').html(r.total > r.per
                ? '<button class="ns-btn alt" data-p="' + (r.page - 1) + '"' + (r.page <= 1 ? ' disabled' : '') + '>上一頁</button>第 ' + r.page + ' / ' + pages + ' 頁（共 ' + r.total + ' 則）<button class="ns-btn alt" data-p="' + (r.page + 1) + '"' + (r.page >= pages ? ' disabled' : '') + '>下一頁</button>'
                : (r.total ? '共 ' + r.total + ' 則' : ''));
        }, 'json').fail(fail);
    }
    $('#nsPager').on('click', 'button', function () { if (!this.disabled) { S.page = +$(this).data('p'); load(); } });
    $('#nsList').on('click', '.ns-hd', function (e) { if ($(e.target).closest('.ns-del').length) return; $(this).parent().toggleClass('open'); });
    $('#nsList').on('click', '.ns-del', function () {
        if (!confirm('確定要刪除這則嗎？刪除後同仁將看不到，無法復原。')) return;
        $.post(API, { action: 'delete', id: $(this).data('id'), csrf: S.csrf }, function () { msg('已刪除', true); load(); }, 'json').fail(fail);
    });
    $('#nsKw').on('input', function () { clearTimeout(kwTimer); kwTimer = setTimeout(function () { S.page = 1; load(); }, 350); });
    $('.ns-tab').on('click', function () { S.kind = $(this).data('kind'); S.page = 1; applyKind(); load(); });

    function bad(sel, errSel, t) { $(sel).addClass('bad'); $(errSel).text(t); }
    function clean() { $('.ns-in').removeClass('bad'); $('.ns-err').text(''); }
    $('#nsTitle,#nsBody,#nsUntil').on('input change', function () { $(this).removeClass('bad'); $('#' + this.id + 'Err').text(''); });
    $('#nsSend').on('click', function () {
        clean();
        var t = $.trim($('#nsTitle').val()), b = $.trim($('#nsBody').val()), u = $('#nsUntil').val(), ok = true;
        if (!t) { bad('#nsTitle', '#nsTitleErr', '請輸入標題'); ok = false; }
        if (!b) { bad('#nsBody', '#nsBodyErr', '請輸入內容'); ok = false; }
        if (S.kind === 'announce' && u && u < S.today) { bad('#nsUntil', '#nsUntilErr', '「公告至」不可早於今天'); ok = false; }
        if (!ok) return;
        var fd2 = new FormData();
        fd2.append('action', 'post'); fd2.append('csrf', S.csrf); fd2.append('kind', S.kind);
        fd2.append('title', t); fd2.append('body', b);
        if (S.kind === 'announce' && u) fd2.append('until', u);
        S.targets.forEach(function (x) { fd2.append('targets[]', x); });
        var fs = $('#nsFiles')[0].files;
        for (var i = 0; i < fs.length; i++) fd2.append('notice_files[]', fs[i]);
        var $b = $(this).prop('disabled', true);
        $.ajax({ url: API, method: 'POST', data: fd2, processData: false, contentType: false, dataType: 'json' })
         .done(function (r) {
            msg(r.msg || '已發布', true);
            $('#nsTitle,#nsBody,#nsUntil').val(''); $('#nsFiles').val(''); $('#nsCnt').text('0 / 2000');
            S.targets = []; renderChips(); S.page = 1; load();
         }).fail(fail).always(function () { $b.prop('disabled', false); });
    });

    $('#btnPageHelp').on('click', function () { $('#helpUseMask').addClass('on'); });
    $('#helpClose').on('click', function () { $('#helpUseMask').removeClass('on'); });
    $('#helpUseMask').on('mousedown', function (e) { if (e.target === this) $(this).removeClass('on'); });

    $.get(API, { action: 'boot' }, function (r) {
        S.csrf = r.csrf; S.canPost = r.can_post; S.isAdmin = r.is_admin; S.today = r.today; S.appr = r.appr || {};
        r.depts.forEach(function (d) { $('#nsDept').append($('<option>').val(d.id).text(d.name)); });
        r.people.forEach(function (p) { $('#nsUser').append($('<option>').val(p.id).text(p.label).attr('data-name', p.label.replace(/　+/g, ' '))); });
        $('#nsUntil').attr('min', S.today);
        $('#nsForm').toggle(S.canPost); $('#nsNoPost').toggle(!S.canPost);
        renderChips(); applyKind(); load();
    }, 'json').fail(fail);
})();
</script>
</body>
</html>
