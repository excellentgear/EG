<?php
/**
 * 報廢重製追蹤 —— 2026-12-02 使用者交辦
 * 異常單判定報廢、業務回覆「補做」之後的追蹤：已通知設計 → 已出圖 → 開 BOM → 完工(已完結)。
 * 邏輯：src/common/qab_remake_track_lib.php；API：src/store/QabRemakeTrack_API.php
 * 角色（roles.module='qab_remake_track'）：qrt_admin 管理員／qrt_user 一般使用者／qrt_view 唯讀
 */
session_start();
if (!isset($_SESSION['userName'])) {
    $_SESSION['lastpage'] = "../../views/QA/remake_track.php";
    header("Location:../../index.php");
    exit;
}
include_once '../../src/common/_config.php';
include_once '../../src/common/DBConnection.php';
include_once '../../src/common/qab_remake_track_lib.php';

$db = (new DBConnection())->getPDO();
qrt_schema($db);
$uid = (int)($_SESSION['id'] ?? 0);
$P = qrt_perms($db, $uid);
if (empty($_SESSION['qrt_csrf'])) $_SESSION['qrt_csrf'] = bin2hex(random_bytes(16));
$roleLabel = $P['role'] !== '' ? $P['role'] : '無權限';
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>報廢重製追蹤</title>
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
        .help-doc b { color:#8A5A2B; }
        .help-doc ul { margin:4px 0 8px; padding-left:20px; }
        .qt-card { background:#fff; border:1px solid #E4D3BC; border-radius:6px; padding:10px 12px; margin-bottom:10px; }
        .qt-filters { display:flex; flex-wrap:wrap; gap:8px; align-items:flex-end; }
        .qt-filters .fg { display:flex; flex-direction:column; }
        .qt-filters label { font-size:12px; color:#8A5A2B; margin:0 0 2px; }
        .qt-filters input { width:150px; height:30px; font-size:13px; padding:2px 6px; border:1px solid #D9C4A5; border-radius:3px; }
        .qt-tabs { display:flex; gap:4px; border-bottom:2px solid #F0A24B; margin-bottom:8px; }
        .qt-tab { padding:6px 16px; cursor:pointer; background:#F7E0BD; color:#5b3a1e; border-radius:4px 4px 0 0; font-size:13px; }
        .qt-tab.on { background:#F0A24B; color:#fff; font-weight:bold; }
        .qt-bar { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:6px; }
        .qt-pager { display:flex; align-items:center; gap:6px; font-size:13px; color:#5b3a1e; }
        .qt-pager button { height:28px; min-width:30px; border:1px solid #D9C4A5; background:#fff; border-radius:3px; cursor:pointer; color:#5b3a1e; }
        .qt-pager button:disabled { opacity:.4; cursor:default; }
        .qt-pager select { height:28px; border:1px solid #D9C4A5; border-radius:3px; }
        table.qt { width:100%; border-collapse:collapse; background:#fff; font-size:13px; }
        table.qt th { background:#8A5A2B; color:#fff; padding:6px 8px; text-align:left; white-space:nowrap; }
        table.qt td { padding:6px 8px; border-bottom:1px solid #EFE3CF; color:#3b2a14; vertical-align:middle; }
        table.qt tr.pin td { background:#FFF3E2; }
        .qt-badge { display:inline-block; font-size:12px; line-height:16px; padding:2px 8px; border-radius:10px; white-space:nowrap; }
        .qt-b-notified { background:#DD5138; color:#fff; }
        .qt-b-drawn { background:#F0A24B; color:#3b2203; }
        .qt-b-bom { background:#F7E0BD; color:#5b3a1e; border:1px solid #D9C4A5; }
        .qt-empty { text-align:center; color:#8a6d45; padding:24px; }
        .qt-mask { position:fixed; inset:0; background:rgba(0,0,0,.4); display:none; z-index:10050; align-items:center; justify-content:center; }
        .qt-mask.on { display:flex; }
        .qt-modal { background:#fff; border-radius:6px; width:720px; max-width:96vw; max-height:90vh; display:flex; flex-direction:column; }
        .qt-modal .hd { padding:10px 14px; background:#8A5A2B; color:#fff; border-radius:6px 6px 0 0; display:flex; justify-content:space-between; }
        .qt-modal .bd { padding:12px 14px; overflow:auto; }
        .qt-modal .ft { padding:8px 14px; border-top:1px solid #EFE3CF; text-align:right; }
        .qt-chip { display:inline-block; background:#F7E0BD; border:1px solid #D9C4A5; border-radius:12px; padding:1px 8px; margin:2px 3px 2px 0; font-size:12px; }
        .qt-chip a { margin-left:4px; color:#DD5138; cursor:pointer; }
        .qt-btn { height:30px; padding:0 14px; border:1px solid #d98a33; background:#F0A24B; color:#fff; border-radius:3px; cursor:pointer; }
        .qt-btn.o { background:#fff; color:#8A5A2B; }
        .qt-err { color:#DD5138; font-size:12px; }
    </style>
</head>
<body class="nav-sm">
<div class="container body">
<div class="main_container">
    <?php include '../partPage/sideAndTopBarMenu.html' ?>
    <div class="right_col" role="main">
        <div class="page-title" style="display:flex;align-items:center;flex-wrap:wrap;">
            <h2 style="margin:6px 0;">報廢重製追蹤
                <small style="color:#8a6d45;">異常單判定報廢、業務判定要補 → 設計補發圖 → 生管開 BOM</small>
                <small style="color:#8a6d45;">｜您的角色：<?= htmlspecialchars($roleLabel) ?></small></h2>
            <button id="btnPageHelp" class="page-help-btn" style="margin-left:auto;"><i class="fa fa-question-circle"></i> 使用說明</button>
        </div>
        <div class="clearfix"></div>

<?php if (!$P['canView']): ?>
        <div class="qt-card" style="color:#8c2d18;border-color:#DD5138;background:#FBE3DD;">
            您沒有「報廢重製追蹤」的使用權限。請管理員在「使用者權限設定」指派「報廢重製追蹤」的管理員／一般使用者／唯讀角色。
        </div>
<?php else: ?>
        <div class="qt-card">
            <div class="qt-filters">
                <div class="fg"><label>異常單號</label><input type="text" id="fAbn" data-k="abn" class="qf" autocomplete="off"></div>
                <div class="fg"><label>客戶ID</label><input type="text" id="fCid" data-k="cust_id" class="qf" autocomplete="off"></div>
                <div class="fg"><label>客戶名稱</label><input type="text" id="fCname" data-k="cust_name" class="qf" autocomplete="off"></div>
                <div class="fg"><label>料號</label><input type="text" id="fPart" data-k="part" class="qf" autocomplete="off"></div>
                <div class="fg"><label>原BOM號碼</label><input type="text" id="fBom" data-k="bom" class="qf" autocomplete="off"></div>
                <div style="margin-left:auto;"><button type="button" class="qt-btn o" id="btnSet"><i class="fa fa-cog"></i> 提醒設定</button></div>
            </div>
        </div>

        <div class="qt-tabs">
            <div class="qt-tab on" data-tab="open">追蹤中 <span id="cntOpen"></span></div>
            <div class="qt-tab" data-tab="done">已完結 <span id="cntDone"></span></div>
        </div>
        <div class="qt-bar">
            <div id="qtSum" style="font-size:13px;color:#8a6d45;"></div>
            <div class="qt-pager">
                <span>每頁</span>
                <select id="qtPer"><option>10</option><option>20</option><option>50</option></select>
                <button id="pgPrev">‹</button><span id="pgInfo"></span><button id="pgNext">›</button>
            </div>
        </div>
        <table class="qt">
            <thead><tr><th>異常單號</th><th>客戶</th><th>狀態</th><th>料號</th><th>報廢數量</th><th>重補數量</th><th>業務備註</th><th>原BOM號碼</th></tr></thead>
            <tbody id="qtBody"><tr><td colspan="8" class="qt-empty">載入中…</td></tr></tbody>
        </table>
<?php endif; ?>
    </div>
</div>
</div>

<!-- 提醒設定 -->
<div class="qt-mask" id="maskSet"><div class="qt-modal">
    <div class="hd"><b>提醒設定</b><a href="#" id="setX" style="color:#fff;">✕</a></div>
    <div class="bd">
        <div style="margin-bottom:10px;">
            <label><b>逾期工作天數</b>：自通知設計那天起算，往後</label>
            <input type="number" id="setDays" min="1" max="60" style="width:70px;height:28px;" data-eg-skip>
            個工作天仍未開立重補 BOM，就通知下列人員。
            <div class="qt-err" id="errDays"></div>
            <div style="font-size:12px;color:#8a6d45;">管理員與一般使用者可修改；每次修改都會記錄是誰、什麼時候改的。</div>
        </div>
        <div style="margin-bottom:10px;">
            <b>通知人員</b>（可複選；僅管理員可修改）
            <div id="setPeople" style="margin:4px 0;"></div>
            <div id="setPick" style="display:none;">
                <select id="pickDept" data-eg-filter="輸入部門名稱篩選…" style="height:28px;"></select>
                <select id="pickPerson" data-eg-filter="輸入姓名篩選…" style="height:28px;"></select>
                <button type="button" class="qt-btn o" id="btnAddPerson">加入</button>
            </div>
        </div>
        <div><b>修改紀錄</b>
            <table class="qt" style="margin-top:4px;"><thead><tr><th>時間</th><th>修改人</th><th>項目</th><th>舊值</th><th>新值</th></tr></thead><tbody id="setLog"></tbody></table>
        </div>
    </div>
    <div class="ft"><span class="qt-err" id="errSet" style="float:left;"></span><button class="qt-btn o" id="setClose">關閉</button> <button class="qt-btn" id="setSave">儲存</button></div>
</div></div>

<!-- 使用說明 -->
<div class="qt-mask" id="helpUseMask"><div class="qt-modal">
    <div class="hd"><b>使用說明：報廢重製追蹤</b><a href="#" id="helpX" style="color:#fff;">✕</a></div>
    <div class="bd help-doc">
        <h4>這一頁做什麼</h4>
        <p>品質異常處理單判定<b>報廢</b>、業務回覆<b>補做</b>之後，追蹤補件做到哪一步：<b>已通知設計 → 已出圖 MM/DD → BOM 號碼</b>。開完 BOM 算完成；BOM 完工後移到「已完結」分頁。</p>
        <h4>流程（自動）</h4>
        <ul>
            <li>業務回覆「補做」且<b>原訂單已轉生管</b>：系統不再另建訂單、也不再通知設計，而是把<b>原訂單</b>標成需補件——訂單追蹤該列<b>自動置頂</b>、轉生管欄多一顆<b>【補發圖】</b>、業務備註最上方出現標籤「異常報廢重補 N PCS」與異常單號（系統顯示，刪不掉；點異常單號開異常單清單並篩選該筆）。</li>
            <li>設計按【補發圖】→ 取消置頂，本頁狀態變成「已出圖 月/日」。</li>
            <li>生管重新開 BOM 並綁到原訂單（BOM 總覽綁定訂單時，該訂單會多出「異常報廢重補 N PCS」，<b>綁定數量＝重補數量</b>）→ 本頁狀態直接顯示 BOM 號碼（點開 BOM 總覽並篩選該 BOM）。</li>
            <li>原訂單還在設計手上、或判定不出原訂單時，仍照原本做法另建補做訂單（通知設計），同樣出現在本頁：設計把補做訂單轉生管視為「已出圖」，之後綁 BOM 的流程相同。</li>
            <li>業務可把「補做」改回「不補」：本頁紀錄取消；若已開出重補 BOM，會通知生管，BOM 總覽上用紅字註記「報廢已改不補，此BOM應取消」。</li>
        </ul>
        <h4>列表</h4>
        <ul>
            <li>欄位：異常單號（點了開異常單）、客戶、狀態、料號（點了開圖面）、報廢數量、重補數量、原 BOM 號碼。</li>
            <li>尚未開 BOM 的置頂顯示（淺橘底）。篩選欄輸入即時篩選（異常單號／客戶ID／客戶名稱／料號／原BOM號碼，皆模糊比對）。每頁預設 10 筆，切換在列表右上角。</li>
        </ul>
        <h4>逾期提醒與設定</h4>
        <ul>
            <li>「提醒設定」：自通知設計那天起算，滿 N 個工作天仍未開 BOM（滿的當天就提醒），就通知指定人員（站內通知＋推播＋Telegram，每筆只提醒一次）。</li>
            <li>角色：<b>管理員</b>（改工作天數與通知人員）、<b>一般使用者</b>（可改工作天數）、<b>唯讀</b>。工作天數的每次修改都留紀錄。</li>
        </ul>
    </div>
    <div class="ft"><button class="qt-btn" id="helpClose">關閉</button></div>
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
<?php if ($P['canView']): ?>
var API = '../../src/store/QabRemakeTrack_API.php';
var CAN_DAYS = <?= json_encode($P['canEditDays']) ?>, CAN_PEOPLE = <?= json_encode($P['canEditPeople']) ?>;
var TAB = 'open', PAGE = 1, TOTAL = 0, REQ = 0, TMR = null;
function esc(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }

function load(){
    var req = ++REQ, q = { action: 'list', tab: TAB, page: PAGE, per: $('#qtPer').val() };
    $('.qf').each(function(){ q[$(this).data('k')] = $(this).val(); });
    $.get(API, q, function(r){
        if (req !== REQ) return;   // 打字很快時只採用最後一次查詢的結果
        if (!r.success) { $('#qtBody').html('<tr><td colspan="8" class="qt-empty">' + esc(r.message) + '</td></tr>'); return; }
        TOTAL = r.total;
        $('#cntOpen').text('(' + (TAB === 'open' ? r.total : r.other_total) + ')');
        $('#cntDone').text('(' + (TAB === 'done' ? r.total : r.other_total) + ')');
        var h = '';
        r.rows.forEach(function(x){
            var st = x.status_kind === 'bom'
                ? '<a href="../pm/OreadyReply_ForPm_BaseOfTime.php?bom_only=' + encodeURIComponent(x.status) + '" target="_blank" rel="noopener" class="qt-badge qt-b-bom" title="開啟BOM總覽並篩選此BOM">' + esc(x.status) + '</a>'
                : '<span class="qt-badge ' + (x.status_kind === 'drawn' ? 'qt-b-drawn' : 'qt-b-notified') + '">' + esc(x.status) + '</span>';
            var part = x.part ? (x.part_pk ? '<a href="../pm/bom_viewer.php?pk=' + x.part_pk + '" target="_blank" rel="noopener" title="開啟圖面">' + esc(x.part) + '</a>' : esc(x.part)) : '';
            h += '<tr' + (x.pinned ? ' class="pin"' : '') + '>'
              + '<td><a href="qa_abnormal_form.php?id=' + x.abn_id + '" target="_blank" rel="noopener">' + esc(x.abn_no) + '</a></td>'
              + '<td>' + esc(x.cust_name) + (x.cust_id ? ' <span style="color:#999;font-size:11px;">' + esc(x.cust_id) + '</span>' : '') + '</td>'
              + '<td>' + st + '</td><td>' + part + '</td>'
              + '<td>' + x.scrap_qty + '</td><td>' + x.remake_qty + '</td><td style="white-space:pre-wrap;word-break:break-all;">' + esc(x.note || '') + '</td><td>' + esc(x.orig_bom) + '</td></tr>';
        });
        $('#qtBody').html(h || '<tr><td colspan="8" class="qt-empty">沒有符合條件的資料</td></tr>');
        var pages = Math.max(1, Math.ceil(r.total / r.per));
        if (PAGE > pages) { PAGE = pages; load(); return; }
        $('#pgInfo').text(PAGE + ' / ' + pages);
        $('#pgPrev').prop('disabled', PAGE <= 1); $('#pgNext').prop('disabled', PAGE >= pages);
        $('#qtSum').text('共 ' + r.total + ' 筆');
    }, 'json').fail(function(x){ $('#qtBody').html('<tr><td colspan="8" class="qt-empty">' + esc((x.responseJSON && x.responseJSON.message) || '載入失敗') + '</td></tr>'); });
}
$(document).on('input', '.qf', function(){ clearTimeout(TMR); TMR = setTimeout(function(){ PAGE = 1; load(); }, 300); });
$('#qtPer').on('change', function(){ PAGE = 1; load(); });
$('#pgPrev').on('click', function(){ if (PAGE > 1) { PAGE--; load(); } });
$('#pgNext').on('click', function(){ PAGE++; load(); });
$('.qt-tab').on('click', function(){ TAB = $(this).data('tab'); PAGE = 1; $('.qt-tab').removeClass('on'); $(this).addClass('on'); load(); });

/* ── 提醒設定 ── */
var CSRF = '', SET_PEOPLE = [];
function drawPeople(){
    var h = '';
    SET_PEOPLE.forEach(function(p, i){ h += '<span class="qt-chip">' + esc(p.dept ? p.dept + ' ' : '') + esc(p.name) + (CAN_PEOPLE ? '<a data-i="' + i + '" class="rmP">✕</a>' : '') + '</span>'; });
    $('#setPeople').html(h || '<span style="color:#999;">（尚未設定，未設定時不會發送提醒）</span>');
}
$(document).on('click', '.rmP', function(){ SET_PEOPLE.splice($(this).data('i'), 1); drawPeople(); });
$('#btnSet').on('click', function(){
    $('#errDays,#errSet').text('');
    $.get(API, { action: 'settings_get' }, function(r){
        if (!r.success) { alert(r.message); return; }
        CSRF = r.csrf; SET_PEOPLE = r.people;
        $('#setDays').val(r.days).prop('disabled', !r.can_days);
        $('#setSave').toggle(r.can_days || r.can_people);
        $('#setPick').toggle(!!r.can_people);
        var o = '<option value="">（先選部門）</option>';
        r.depts.forEach(function(d){ o += '<option value="' + d.id + '">' + esc(d.name) + '</option>'; });
        $('#pickDept').html(o); $('#pickPerson').html('<option value="">（再選人員）</option>');
        var lg = '';
        r.log.forEach(function(l){
            var f = function(v){ if (l.k === 'days') return esc(v); try { var a = JSON.parse(v || '[]'); return a.length + ' 人'; } catch (e) { return esc(v); } };
            lg += '<tr><td>' + esc(l.when.replace(/-/g, '.')) + '</td><td>' + esc(l.who) + '</td><td>' + esc(l.what) + '</td><td>' + (l.old === '' ? '—' : f(l.old)) + '</td><td>' + f(l.new) + '</td></tr>';
        });
        $('#setLog').html(lg || '<tr><td colspan="5" class="qt-empty">尚無修改紀錄</td></tr>');
        drawPeople(); $('#maskSet').addClass('on');
    }, 'json');
});
$('#pickDept').on('change', function(){
    var id = $(this).val();
    $('#pickPerson').html('<option value="">（再選人員）</option>');
    if (!id) return;
    $.get(API, { action: 'dept_people', dept_id: id }, function(r){
        var o = '<option value="">（再選人員）</option>';
        (r.people || []).forEach(function(p){ o += '<option value="' + p.id + '">' + esc(p.pos ? p.pos + '　' : '') + esc(p.name) + '</option>'; });
        $('#pickPerson').html(o);
    }, 'json');
});
$('#btnAddPerson').on('click', function(){
    var id = parseInt($('#pickPerson').val(), 10);
    if (!id) { $('#errSet').text('請先選部門，再選人員'); return; }
    $('#errSet').text('');
    if (SET_PEOPLE.some(function(p){ return p.id === id; })) return;
    SET_PEOPLE.push({ id: id, name: $('#pickPerson option:selected').text().replace(/^.*　/, ''), dept: $('#pickDept option:selected').text() });
    drawPeople();
});
$('#setDays').on('input', function(){ var v = $(this).val(); $('#errDays').text(/^\d+$/.test(v) && +v >= 1 && +v <= 60 ? '' : '工作天數請填 1～60 的整數'); });
$('#setSave').on('click', function(){
    var d = $('#setDays').val();
    if (CAN_DAYS && !(/^\d+$/.test(d) && +d >= 1 && +d <= 60)) { $('#errDays').text('工作天數請填 1～60 的整數'); return; }
    var data = { action: 'settings_save', csrf: CSRF };
    if (CAN_DAYS) data.days = d;
    if (CAN_PEOPLE) data.notify_uids = JSON.stringify(SET_PEOPLE.map(function(p){ return p.id; }));
    $.post(API, data, function(r){
        if (r.success) { $('#maskSet').removeClass('on'); } else { $('#errSet').text(r.message); }
    }, 'json').fail(function(x){ $('#errSet').text((x.responseJSON && x.responseJSON.message) || '儲存失敗'); });
});
$('#setX,#setClose').on('click', function(e){ e.preventDefault(); $('#maskSet').removeClass('on'); });
$('#btnPageHelp').on('click', function(){ $('#helpUseMask').addClass('on'); });
$('#helpX,#helpClose').on('click', function(e){ e.preventDefault(); $('#helpUseMask').removeClass('on'); });
load();
<?php endif; ?>
</script>
</body>
</html>
