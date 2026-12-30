<?php
/**
 * 製程流程設定（PFD）—— PFMEA 與管制計畫 CP 的共同上游
 * 依製程大類／小類設定展開後的站點、細部作業步驟與屬性。判定在 src/common/process_flow_lib.php。
 */
session_start();
if (!isset($_SESSION['userName'])) {
    $_SESSION['lastpage'] = "../../views/QA/process_flow.php";
    header("Location:../../index.php");
    exit;
}
include_once '../../src/common/_config.php';
include_once '../../src/common/DBConnection.php';
include_once '../../src/common/process_flow_lib.php';

$db = (new DBConnection())->getPDO();
pfd_ensure_schema($db);
$P = pfd_perms($db);
if (empty($_SESSION['pfd_csrf'])) $_SESSION['pfd_csrf'] = bin2hex(random_bytes(16));
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>製程流程設定</title>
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
        .pf-note { font-size:12.5px; color:#6b4a28; background:#FDF6EC; border:1px solid #e6d5bb; border-left:4px solid #F0A24B; border-radius:4px; padding:7px 10px; margin-bottom:8px; }
        .lay { display:flex; gap:12px; align-items:flex-start; }
        .tree-pane { flex:0 0 280px; border:1px solid #e6d5bb; border-radius:6px; background:#fff; padding:8px; }
        .main-pane { flex:1 1 auto; min-width:0; }
        .tree-pane input[type=text] { width:100%; height:30px; font-size:13px; padding:2px 8px; border:1px solid #d8c3a0; border-radius:4px; margin-bottom:5px; }
        .tree-pane label { font-weight:normal; font-size:12px; color:#8a6d45; margin:0 0 5px; }
        #tree { max-height:calc(100vh - 280px); min-height:260px; overflow:auto; }
        .nd { padding:4px 6px; border-radius:4px; cursor:pointer; font-size:13px; color:#5b3a1e; display:flex; gap:4px; align-items:center; }
        .nd:hover { background:#FDF6EC; }
        .nd.on { background:#F0A24B; color:#fff; }
        .nd.sub { padding-left:28px; }
        .nd .car { width:14px; text-align:center; color:#B5762A; }
        .nd.on .car { color:#fff; }
        .nd .nm { flex:1; }
        .badge-n { font-size:11px; line-height:16px; padding:0 6px; border-radius:8px; background:#F7E0BD; color:#6b4a28; }
        .card-box { border:1px solid #e6d5bb; border-radius:6px; background:#fff; margin-bottom:10px; }
        .card-hd { display:flex; flex-wrap:wrap; gap:8px; align-items:center; padding:8px 10px; background:#F7E0BD; color:#6b4a28; font-weight:bold; border-radius:6px 6px 0 0; }
        .card-bd { padding:8px 10px; overflow-x:auto; }
        table.st { width:100%; border-collapse:collapse; font-size:13px; }
        table.st th, table.st td { border:1px solid #e6d5bb; padding:4px 6px; vertical-align:middle; }
        table.st th { background:#FDF6EC; color:#6b4a28; text-align:center; white-space:nowrap; }
        table.st input[type=text] { width:100%; height:28px; font-size:13px; padding:2px 7px; border:1px solid #d8c3a0; border-radius:4px; }
        table.st label { font-weight:normal; margin:0 8px 0 0; white-space:nowrap; }
        table.st .hnd { cursor:move; text-align:center; color:#8A5A2B; font-weight:bold; width:86px; white-space:nowrap; }
        table.st tr.bad td { background:#FBE3DD; }
        .btn-w { height:30px; font-size:13px; padding:0 12px; border:1px solid #d98a33; border-radius:4px; background:#F0A24B; color:#fff; cursor:pointer; }
        .btn-w2 { height:30px; font-size:13px; padding:0 12px; border:1px solid #d8c3a0; border-radius:4px; background:#FDF6EC; color:#8A5A2B; cursor:pointer; }
        .btn-w[disabled], .btn-w2[disabled] { opacity:.5; cursor:not-allowed; }
        .op-tag { font-weight:bold; color:#8A5A2B; white-space:nowrap; }
        .ac-wrap { position:relative; display:inline-block; }
        .ac-list { position:absolute; left:0; top:32px; z-index:50; background:#fff; border:1px solid #d8c3a0; border-radius:4px; max-height:260px; overflow:auto; min-width:360px; box-shadow:0 4px 14px rgba(0,0,0,.18); display:none; }
        .ac-item { padding:5px 9px; font-size:13px; cursor:pointer; border-bottom:1px solid #f3ead9; font-weight:normal; }
        .ac-item:hover { background:#F7E0BD; }
        .m-mask { display:none; position:fixed; left:0; top:0; right:0; bottom:0; background:rgba(0,0,0,.45); z-index:9000; }
        .m-win { width:640px; max-width:calc(100% - 30px); margin:40px auto; background:#fff; border-radius:8px; max-height:calc(100vh - 80px); display:flex; flex-direction:column; }
        .m-hd { padding:10px 14px; background:#F7E0BD; border-radius:8px 8px 0 0; font-weight:bold; color:#6b4a28; }
        .m-bd { padding:12px 14px; overflow:auto; }
        .m-ft { padding:9px 14px; border-top:1px solid #e6d5bb; text-align:right; }
    </style>
</head>
<body class="nav-sm">
<div class="container body">
<div class="main_container">
    <?php include '../partPage/sideAndTopBarMenu.html' ?>
    <div class="right_col" role="main">
        <div class="page-title" style="display:flex;align-items:center;flex-wrap:wrap;">
            <h2 style="margin:6px 0;">製程流程設定 <small style="color:#8a6d45;">製程大類／小類展開成站點、細部作業步驟、屬性，供 PFMEA 與 CP 帶入</small></h2>
            <button type="button" id="btnPageHelp" class="page-help-btn" style="margin-left:auto;"><i class="fa fa-question-circle"></i> 使用說明</button>
        </div>
        <div class="clearfix"></div>
        <?php $APQP_CUR = 'flow'; include '../partPage/apqp_switch.php'; ?>

<?php if (!$P['view']): ?>
        <div class="pf-note">您沒有檢視權限。具備「PFMEA」或「管制計畫」任一角色即可使用本頁，請管理員在使用者權限設定指派。</div>
<?php else: ?>
        <div class="lay">
            <div class="tree-pane">
                <input type="text" id="treeKw" placeholder="搜尋製程大類／小類／代號">
                <label><input type="checkbox" id="onlySet" data-eg-skip> 只看已設定</label>
                <div id="tree">載入中…</div>
            </div>
            <div class="main-pane">
                <div class="card-box">
                    <div class="card-hd">
                        <span id="nodeTitle">站點設定</span>
                        <span id="nodeHint" style="font-weight:normal;font-size:12px;"></span>
                        <span style="margin-left:auto;"></span>
<?php if ($P['edit']): ?>
                        <button type="button" class="btn-w2" id="btnCopyType" style="display:none;"><i class="fa fa-copy"></i> 複製大類內容來改</button>
                        <button type="button" class="btn-w2" id="btnAdd" disabled><i class="fa fa-plus"></i> 新增站點</button>
                        <button type="button" class="btn-w" id="btnSave" disabled><i class="fa fa-save"></i> 儲存</button>
<?php endif; ?>
                    </div>
                    <div class="card-bd">
                        <div id="nodeEmpty" style="color:#8a6d45;padding:14px 0;">← 請從左邊選一個製程大類或小類</div>
                        <table class="st" id="stTable" style="display:none;">
                            <thead><tr><th>站點編號</th><th style="width:220px;">站點</th><th>細部作業步驟</th><th>屬性（可複選）</th><th style="width:170px;">屬性備註</th><th></th></tr></thead>
                            <tbody id="stBody" data-eg-row-add="pfdRowAdd" data-eg-row-del="pfdRowDel"></tbody>
                        </table>
                    </div>
                </div>

                <div class="card-box">
                    <div class="card-hd">
                        <span>料號展開預覽</span>
                        <span class="ac-wrap"><input type="text" id="pvKw" placeholder="輸入料號或圖號" style="height:30px;width:260px;font-size:13px;padding:2px 8px;border:1px solid #d8c3a0;border-radius:4px;font-weight:normal;"><div class="ac-list" id="pvList"></div></span>
                        <span id="pvInfo" style="font-weight:normal;font-size:12px;"></span>
                    </div>
                    <div class="card-bd" id="pvBody"><div style="color:#8a6d45;">選一個料號，依它最近一張製令的製程順序展開並編 OP 號。</div></div>
                </div>
            </div>
        </div>
<?php endif; ?>
    </div>
</div>
</div>

<div class="m-mask" id="helpUseMask"><div class="m-win">
    <div class="m-hd">使用說明</div>
    <div class="m-bd help-doc">
        <h4>這頁在做什麼</h4>
        <p>BOM 只寫大站點（例：客供料→齒研→包裝）。這裡把每個製程展開成品保要管的<b>站點、細部作業步驟、屬性</b>（搬運／檢驗／加工／儲存），之後 PFMEA 與管制計畫直接帶入，三邊用同一套 OP 編號。<b>不會改到 BOM、生管排程或現場報工。</b></p>
        <h4>操作步驟</h4>
        <ol>
            <li>左邊選製程<b>大類</b>（例：齒研），按「新增站點」填站點、步驟、勾屬性，按「儲存」。</li>
            <li>某個<b>小類</b>做法不同時，展開大類點那個小類另外設定；沒設定的小類<b>自動沿用大類</b>。</li>
            <li>到 PFMEA 或管制計畫的編輯畫面，按「<b>從製程流程帶入</b>」。</li>
        </ol>
        <h4>常見問題</h4>
        <ul>
            <li><b>站點編號不用填</b>：設定表格由 OP10 起、每列加 5 自動編，增刪或拖曳後自動重排。依料號展開或帶入 PFMEA／CP 時，會接著整條製程順序往下編，所以號碼可能比這裡大。</li>
            <li><b>屬性備註</b>：勾了屬性後可補充說明，例如勾「加工」、備註填「加工準備」。</li>
            <li>最後一列按 ↓ 新增一列；沒填東西的末列按 ↑ 移除；拖最左邊的 ☰ 調整順序。</li>
            <li>把某節點的列全部刪掉再儲存＝清除設定（小類回到沿用大類）。</li>
            <li>修改這裡<b>不會回頭改動</b>已經帶入的 PFMEA／CP 內容。</li>
        </ul>
        <h4>權限</h4>
        <p>沿用「PFMEA」與「管制計畫」的角色：任一邊可檢閱即可看本頁，任一邊可建立修改即可設定。</p>
    </div>
    <div class="m-ft"><button type="button" class="btn-w2" id="helpClose">關閉</button></div>
</div></div>

<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/fastclick.js"></script>
<script src="../../resource/js/nprogress.js"></script>
<script src="../../resource/js/custom.min.js"></script>
<script src="../../resource/js/Sortable.min.js"></script>
<script src="../../resource/js/eg_input_rules.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_input_rules.js') ?>"></script>
<script>
$(document).ready(function(){
    var $am = $('#sidebar-menu .nav.side-menu > li.active');
    if ($am.length) { $am.removeClass('active').find('ul.child_menu').hide(); $am.find('li.current-page').removeClass('current-page'); }
    $('#sidebar-menu').css('visibility','visible');
});

var API = '../../src/store/ProcessFlow_API.php';
var CSRF = <?= json_encode($_SESSION['pfd_csrf']) ?>;
var CANEDIT = <?= $P['edit'] ? 'true' : 'false' ?>;
var CANVIEW = <?= $P['view'] ? 'true' : 'false' ?>;
var ATTRS = <?= json_encode(PFD_ATTRS, JSON_UNESCAPED_UNICODE) ?>;
var TREE = [], OPEN = {}, CUR = null, INHERIT = [], SNAP = '[]', PV_PART = '';

function esc(s){ return $('<div>').text(s == null ? '' : String(s)).html().replace(/"/g, '&quot;'); }
function toast(msg, isErr){
    var $t = $('<div>').css({position:'fixed',right:'18px',bottom:'18px',zIndex:99999,background:isErr?'#DD5138':'#F0A24B',color:'#fff',padding:'9px 16px',borderRadius:'5px',fontSize:'13px',maxWidth:'420px'}).text(msg);
    $('body').append($t); setTimeout(function(){ $t.fadeOut(300, function(){ $t.remove(); }); }, isErr ? 4200 : 2200);
}
$(document).ajaxError(function(e, x){ if (x.status === 0) return; toast((x.responseJSON && x.responseJSON.message) || ('伺服器回應錯誤（HTTP ' + x.status + '）'), true); });
$('#btnPageHelp').on('click', function(){ $('#helpUseMask').show(); });
$('#helpClose').on('click', function(){ $('#helpUseMask').hide(); });
$('#helpUseMask').on('click', function(e){ if (e.target === this) $(this).hide(); });
window.apqpContext = function(){ return { part: PV_PART, editing: isDirty() }; };

/* ── 左側樹 ── */
function loadTree(){
    $.getJSON(API, {action:'tree'}, function(res){ if (res.success) { TREE = res.rows; renderTree(); } else toast(res.message, true); });
}
function renderTree(){
    var kw = ($('#treeKw').val() || '').trim().toLowerCase(), only = $('#onlySet').prop('checked'), h = '';
    TREE.forEach(function(t){
        var typeHit = !kw || t.name.toLowerCase().indexOf(kw) >= 0;
        var subs = t.subs.filter(function(s){
            if (only && !s.n) return false;
            return typeHit || (s.name + ' ' + s.process_no).toLowerCase().indexOf(kw) >= 0;
        });
        if (only && !t.n && !subs.length) return;
        if (kw && !typeHit && !subs.length) return;
        var open = OPEN[t.type_id] || (kw && !typeHit);
        var on = CUR && !CUR.process_no && CUR.type_id === t.type_id;
        h += '<div class="nd'+(on?' on':'')+'" data-t="'+t.type_id+'" data-p="0"><span class="car" data-tg="'+t.type_id+'"><i class="fa fa-caret-'+(open?'down':'right')+'"></i></span>'
           + '<span class="nm">'+esc(t.name)+'</span>' + (t.n ? '<span class="badge-n">'+t.n+' 站</span>' : '') + '</div>';
        if (!open) return;
        subs.forEach(function(s){
            var son = CUR && CUR.process_no === s.process_no;
            h += '<div class="nd sub'+(son?' on':'')+'" data-t="'+t.type_id+'" data-p="'+s.process_no+'"><span class="nm">'+esc(s.name)+' <small>#'+s.process_no+'</small></span>'
               + (s.n ? '<span class="badge-n">'+s.n+' 站</span>' : '') + '</div>';
        });
    });
    $('#tree').html(h || '<div style="color:#8a6d45;padding:8px;">沒有符合的製程</div>');
}
$('#treeKw').on('input', renderTree);
$('#onlySet').on('change', renderTree);
$(document).on('click', '#tree .car', function(e){
    e.stopPropagation();
    var id = +$(this).data('tg'); OPEN[id] = !OPEN[id]; renderTree();
});
$(document).on('click', '#tree .nd', function(){
    var t = +$(this).data('t'), p = +$(this).data('p');
    if (isDirty() && !confirm('目前的修改還沒儲存，確定要放棄嗎？')) return;
    if (!p) OPEN[t] = true;
    loadNode(t, p);
});

/* ── 站點表格 ── */
function rowHtml(r){
    r = r || {station:'', step:'', attrs:[], note:''};
    var dis = CANEDIT ? '' : ' disabled';
    var boxes = ATTRS.map(function(a){
        return '<label><input type="checkbox" class="f-attr" value="'+a+'"'+((r.attrs||[]).indexOf(a) >= 0 ? ' checked' : '')+dis+'> '+a+'</label>';
    }).join('');
    return '<tr><td class="hnd"></td>'
         + '<td><input type="text" class="f-station" maxlength="60" value="'+esc(r.station)+'"'+dis+'></td>'
         + '<td><input type="text" class="f-step" maxlength="100" value="'+esc(r.step)+'"'+dis+'></td>'
         + '<td style="white-space:nowrap;">'+boxes+'</td>'
         + '<td><input type="text" class="f-note" maxlength="60" value="'+esc(r.note)+'"'+dis+(CANEDIT ? ' data-eg-hint="例：加工準備、輔助"' : '')+'></td>'
         + '<td style="width:34px;text-align:center;">'+(CANEDIT ? '<a href="#" class="f-del" style="color:#8c2d18;"><i class="fa fa-times"></i></a>' : '')+'</td></tr>';
}
/* 站點編號自動產生：OP10 起每列 +5。料號展開時會接著整條製程順序往下編 */
function renumber(){ $('#stBody tr').each(function(i){ $(this).find('.hnd').text('☰ OP' + (10 + i*5)); }); }
function attrText(s){ return s.attrs.join('／') + (s.note ? '（' + s.note + '）' : ''); }
function collect(){
    return $('#stBody tr').map(function(){
        var $r = $(this);
        return { station: $r.find('.f-station').val().trim(), step: $r.find('.f-step').val().trim(),
                 attrs: $r.find('.f-attr:checked').map(function(){ return this.value; }).get(),
                 note: $r.find('.f-note').val().trim() };
    }).get().filter(function(r){ return r.station || r.step || r.attrs.length || r.note; });
}
function isDirty(){ return !!CUR && CANEDIT && JSON.stringify(collect()) !== SNAP; }
function setRows(rows){ $('#stBody').html(rows.map(rowHtml).join('')); renumber(); }
window.pfdRowAdd = function(){ if (!CUR || !CANEDIT) return false; $('#stBody').append(rowHtml()); renumber(); return true; };
window.pfdRowDel = function(tr){
    var $tr = tr ? $(tr).closest('tr') : $('#stBody tr').last();
    if ($('#stBody tr').length <= 1) return false;
    $tr.remove(); renumber(); return true;
};
$('#btnAdd').on('click', function(){ pfdRowAdd(); $('#stBody .f-station').last().focus(); });
$(document).on('click', '#stBody .f-del', function(e){ e.preventDefault(); $(this).closest('tr').remove(); renumber(); });
$(document).on('input change', '#stBody input', function(){ $(this).closest('tr').removeClass('bad'); });

function nodeInfo(t, p){
    var type = TREE.filter(function(x){ return x.type_id === t; })[0];
    var sub = type && p ? type.subs.filter(function(x){ return x.process_no === p; })[0] : null;
    return { type: type, sub: sub };
}
function loadNode(t, p){
    $.getJSON(API, {action:'node', type_id:t, process_no:p}, function(res){
        if (!res.success) { toast(res.message, true); return; }
        CUR = { type_id:t, process_no:p };
        INHERIT = res.inherit || [];
        var n = nodeInfo(t, p);
        $('#nodeTitle').text(p ? (n.type.name + ' › ' + n.sub.name) : (n.type.name + '（大類）'));
        setRows(res.rows.length ? res.rows : (CANEDIT ? [null] : []));
        SNAP = JSON.stringify(collect());
        var hint = '';
        if (p && !res.rows.length) hint = INHERIT.length ? '目前沿用大類的 ' + INHERIT.length + ' 個站點；在下面填寫並儲存即改用這個小類自己的設定' : '大類也還沒有設定';
        $('#nodeHint').text(hint);
        $('#btnCopyType').toggle(!!(p && !res.rows.length && INHERIT.length));
        $('#nodeEmpty').hide(); $('#stTable').show();
        $('#btnAdd,#btnSave').prop('disabled', false);
        renderTree();
    });
}
$('#btnCopyType').on('click', function(){ setRows(INHERIT); $(this).hide(); toast('已複製大類內容，修改後按「儲存」。'); });

$('#btnSave').on('click', function(){
    if (!CUR) return;
    var bad = 0;
    $('#stBody tr').each(function(){
        var $r = $(this), s = $r.find('.f-station').val().trim(), d = $r.find('.f-step').val().trim(), a = $r.find('.f-attr:checked').length, m = $r.find('.f-note').val().trim();
        var err = (s || d || a || m) && (!s || !a);
        $r.toggleClass('bad', !!err);
        if (err) bad++;
    });
    if (bad) { toast('紅底的列缺少「站點」或沒有勾屬性。', true); return; }
    var rows = collect();
    if (!rows.length && !confirm('沒有任何站點，儲存等於清除這個節點的設定。確定嗎？')) return;
    var node = CUR;
    $.post(API, {action:'save', csrf:CSRF, type_id:node.type_id, process_no:node.process_no, rows:JSON.stringify(rows)}, function(res){
        if (!res.success) { toast(res.message, true); return; }
        SNAP = JSON.stringify(collect());
        toast('已儲存 ' + res.count + ' 個站點。');
        loadTree(); loadNode(node.type_id, node.process_no);
        if (PV_DID !== null) preview(PV_DID, PV_PART);
    }, 'json');
});
window.addEventListener('beforeunload', function(e){ if (isDirty()) { e.preventDefault(); e.returnValue = ''; } });

/* ── 料號展開預覽 ── */
var PV_DID = null, pvTimer = null, PV_ROWS = [];
$('#pvKw').on('input', function(){
    var kw = this.value.trim();
    clearTimeout(pvTimer);
    if (!kw) { $('#pvList').hide(); return; }
    pvTimer = setTimeout(function(){ searchPart(kw); }, 300);
});
function searchPart(kw, auto){
    $.getJSON(API, {action:'search_part', kw:kw}, function(res){
        if (!res.success) return;
        PV_ROWS = res.rows;
        var exact = PV_ROWS.filter(function(r){ return r.D_Setting_Id === kw; });
        if (auto && exact.length === 1) { pick(exact[0]); return; }
        $('#pvList').html(PV_ROWS.length ? PV_ROWS.map(function(r, i){
            return '<div class="ac-item" data-i="'+i+'">'+esc(r.D_Setting_Id)+'　<small>'+esc(r.customer || '')+'　'+esc(r.Drawing_No || '')+'</small></div>';
        }).join('') : '<div class="ac-item">查無料號</div>').show();
    });
}
function pick(r){
    $('#pvList').hide(); $('#pvKw').val(r.D_Setting_Id);
    preview(+r.d_id, r.D_Setting_Id, r.customer || '');
}
$(document).on('click', '#pvList .ac-item[data-i]', function(){ pick(PV_ROWS[+$(this).data('i')]); });
$(document).on('click', function(e){ if (!$(e.target).closest('.ac-wrap').length) $('#pvList').hide(); });
var PV_CUST = '';
function preview(dId, partNo, cust){
    PV_DID = dId; PV_PART = partNo; if (cust !== undefined) PV_CUST = cust;
    $.getJSON(API, {action:'expand', part_d_id:dId, part_no:partNo, customer_name:PV_CUST}, function(res){
        if (!res.success) { toast(res.message, true); return; }
        $('#pvInfo').text(res.bom ? ('製令 ' + res.bom + '（' + res.match_by + '）') : '');
        if (!res.chain.length) { $('#pvBody').html('<div style="color:#8a6d45;">這個料號查不到製令製程。</div>'); return; }
        var h = '<table class="st"><thead><tr><th>站點編號</th><th>BOM 製程</th><th>站點</th><th>細部作業步驟</th><th>屬性</th></tr></thead><tbody>';
        res.chain.forEach(function(p){
            p.steps.forEach(function(s, i){
                h += '<tr>' + '<td class="op-tag">'+esc(s.op)+'</td>'
                   + (i ? '' : '<td rowspan="'+p.steps.length+'">'+esc(p.process_name)+(p.source === 'none' ? '<div style="color:#8c2d18;font-size:12px;">尚未設定</div>' : '')+'</td>')
                   + '<td>'+esc(s.station)+'</td><td>'+esc(s.step)+'</td><td>'+esc(attrText(s))+'</td></tr>';
            });
        });
        $('#pvBody').html(h + '</tbody></table>');
    });
}

if (CANVIEW) {
    loadTree();
    if (window.Sortable && CANEDIT) Sortable.create(document.getElementById('stBody'), {handle:'.hnd', animation:120, onEnd:renumber});
    var kw0 = new URLSearchParams(location.search).get('kw');
    if (kw0) { $('#pvKw').val(kw0); searchPart(kw0, true); }
}
</script>
</body>
</html>
