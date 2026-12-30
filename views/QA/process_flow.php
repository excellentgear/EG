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
        table.st .attr-cell label { display:block; margin:0 0 2px; }
        table.st .attr-cell .f-note { margin-top:3px; }
        @media (max-width:991px) { .lay { flex-direction:column; align-items:stretch; } .tree-pane { flex:0 0 auto; } #tree { max-height:220px; min-height:0; } }
        table.st .hnd { cursor:move; text-align:center; color:#8A5A2B; font-weight:bold; width:86px; white-space:nowrap; }
        table.st tr.bad td { background:#FBE3DD; }
        .btn-w { height:30px; font-size:13px; padding:0 12px; border:1px solid #d98a33; border-radius:4px; background:#F0A24B; color:#fff; cursor:pointer; }
        .btn-w2 { height:30px; font-size:13px; padding:0 12px; border:1px solid #d8c3a0; border-radius:4px; background:#FDF6EC; color:#8A5A2B; cursor:pointer; }
        .btn-w[disabled], .btn-w2[disabled] { opacity:.5; cursor:not-allowed; }
        .op-tag { font-weight:bold; color:#8A5A2B; white-space:nowrap; }
        .subs { list-style:none; margin:0; padding:0; min-height:6px; }
        .subs li { display:flex; gap:5px; align-items:center; margin-bottom:3px; }
        .sno { cursor:move; min-width:30px; text-align:right; color:#8A5A2B; white-space:nowrap; }
        .sub-del { color:#8c2d18; }
        .sub-add { font-size:12px; color:#b5762a; }
        table.st td { vertical-align:top; }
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
<?php if ($P['edit']): ?>
                <div style="display:flex;gap:5px;margin-top:6px;">
                    <input type="text" id="fixedName" maxlength="60" style="margin:0;" data-eg-hint="固定製程名稱，例：入庫">
                    <button type="button" class="btn-w2" id="btnFixedAdd" style="white-space:nowrap;">新增固定製程</button>
                </div>
<?php endif; ?>
            </div>
            <div class="main-pane">
                <div class="card-box">
                    <div class="card-hd">
                        <span id="nodeTitle">站點設定</span>
                        <span id="nodeHint" style="font-weight:normal;font-size:12px;"></span>
                        <span style="margin-left:auto;"></span>
<?php if ($P['edit']): ?>
                        <button type="button" class="btn-w2" id="btnFixedRename" style="display:none;">改名</button>
                        <button type="button" class="btn-w2" id="btnFixedDel" style="display:none;color:#8c2d18;">刪除固定製程</button>
<?php endif; ?>
<?php if ($P['edit']): ?>
                        <button type="button" class="btn-w2" id="btnCopy" disabled><i class="fa fa-copy"></i> 從其他製程帶入</button>
                        <button type="button" class="btn-w2" id="btnAdd" disabled><i class="fa fa-plus"></i> 新增站點</button>
                        <button type="button" class="btn-w" id="btnSave" disabled><i class="fa fa-save"></i> 儲存</button>
                        <button type="button" class="btn-w2" id="btnSop" disabled title="依已儲存的站點建一份「製造製程說明書」草稿"><i class="fa fa-file-text-o"></i> 產出 SOP 草稿</button>
<?php endif; ?>
                    </div>
                    <div class="card-bd">
                        <div id="nodeEmpty" style="color:#8a6d45;padding:14px 0;">← 請從左邊選一個製程大類或小類</div>
                        <table class="st" id="stTable" style="display:none;">
                            <thead><tr><th>站點編號</th><th style="width:170px;">站點名稱</th><th style="min-width:280px;">細部作業步驟</th><th style="width:130px;">屬性（可複選）</th><th></th></tr></thead>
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

<div class="m-mask" id="copyMask"><div class="m-win">
    <div class="m-hd">從其他製程大類／小類帶入</div>
    <div class="m-bd" style="font-size:13px;color:#5b3a1e;">
        <select id="copySel" size="12" style="width:100%;font-size:13px;border:1px solid #d8c3a0;border-radius:4px;" data-eg-filter="輸入製程名稱篩選…"></select>
        <div id="copyPreview" style="margin-top:8px;color:#8a6d45;font-size:12px;max-height:220px;overflow:auto;"></div>
    </div>
    <div class="m-ft">
        <button type="button" class="btn-w2" data-close="copyMask">取消</button>
        <button type="button" class="btn-w2" id="copyAppend" disabled>接在目前內容後面</button>
        <button type="button" class="btn-w" id="copyReplace" disabled>取代目前內容</button>
    </div>
</div></div>

<div class="m-mask" id="sopMask"><div class="m-win" style="width:460px;">
    <div class="m-hd">產出 SOP 草稿</div>
    <div class="m-bd" style="font-size:13px;color:#5b3a1e;">
        <p>會在「SOP／SIP」建一份<b>製造製程說明書</b>草稿：站點＝操作步驟、細部作業步驟＝步驟內容。</p>
        <div>製程：<select id="sopSel" style="height:30px;min-width:220px;border:1px solid #d8c3a0;border-radius:4px;"></select></div>
        <div id="sopMsg" style="margin-top:8px;"></div>
    </div>
    <div class="m-ft">
        <button type="button" class="btn-w2" data-close="sopMask">關閉</button>
        <button type="button" class="btn-w" id="sopOk">建立草稿</button>
    </div>
</div></div>

<div class="m-mask" id="helpUseMask"><div class="m-win">
    <div class="m-hd">使用說明</div>
    <div class="m-bd help-doc">
        <h4>這頁在做什麼</h4>
        <p>BOM 只寫大站點（例：客供料→齒研→包裝）。這裡把每個製程展開成品保要管的<b>站點、細部作業步驟、屬性</b>（搬運／檢驗／加工／儲存），之後 PFMEA 與管制計畫直接帶入，三邊用同一套 OP 編號。<b>不會改到 BOM、生管排程或現場報工。</b></p>
        <h4>操作步驟</h4>
        <ol>
            <li>左邊選製程<b>大類</b>（例：齒研），按「新增站點」填站點、步驟、勾屬性，按「儲存」。</li>
            <li>某個<b>小類</b>做法不同時，展開大類點那個小類另外設定；沒設定的小類<b>自動沿用大類</b>。</li>
            <li><b>細部作業步驟</b>：按 Enter 加下一步，拖左邊的編號調順序（也可拖到別的站點）；直接貼上多行「1. … 2. …」會自動拆開。</li>
            <li><b>固定製程</b>（例：出貨）：BOM 不會出現、但展開時固定排在包裝之後（沒有包裝的料號排在最後）。左下可新增、選取後可改名或刪除，站點設定方式相同。</li>
            <li>做法相近的製程用「<b>從其他製程帶入</b>」複製過來再改。</li>
            <li>儲存後可按「<b>產出 SOP 草稿</b>」，到 SOP／SIP 補圖面、檢查內容後送簽。同一製程已有通用 SOP 時不會重複建立；之後改這裡的站點<b>不會</b>回頭改已建的 SOP。固定製程（出貨）也可產出，建成以固定製程名稱命名的通用 SOP。</li>
            <li>上方切換列的「<b>SOP</b>」可直接到 SOP／SIP 頁，並自動帶入左邊目前選的製程名稱查詢（沒選製程時帶預覽中的料號）。</li>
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
var TREE = [], FIXED = [], OPEN = {}, CUR = null, INHERIT = [], SNAP = '[]', PV_PART = '';

function esc(s){ return $('<div>').text(s == null ? '' : String(s)).html().replace(/"/g, '&quot;'); }
function toast(msg, isErr){
    var $t = $('<div>').css({position:'fixed',right:'18px',bottom:'18px',zIndex:99999,background:isErr?'#DD5138':'#F0A24B',color:'#fff',padding:'9px 16px',borderRadius:'5px',fontSize:'13px',maxWidth:'420px'}).text(msg);
    $('body').append($t); setTimeout(function(){ $t.fadeOut(300, function(){ $t.remove(); }); }, isErr ? 4200 : 2200);
}
$(document).ajaxError(function(e, x){ if (x.status === 0) return; toast((x.responseJSON && x.responseJSON.message) || ('伺服器回應錯誤（HTTP ' + x.status + '）'), true); });
$('#btnPageHelp').on('click', function(){ $('#helpUseMask').show(); });
$('#helpClose').on('click', function(){ $('#helpUseMask').hide(); });
$('#helpUseMask').on('click', function(e){ if (e.target === this) $(this).hide(); });
window.apqpContext = function(){
    var p = CUR ? CUR.process_no : -1, n = p >= 0 ? nodeInfo(CUR.type_id, p) : {};
    var node = (CUR && p < 0 ? fixedOf(p) : null) || n.sub || n.type;
    return { part: PV_PART, editing: isDirty(), sopKw: node ? node.name : '' };
};

/* ── 左側樹 ── */
function loadTree(){
    $.getJSON(API, {action:'tree'}, function(res){ if (res.success) { TREE = res.rows; FIXED = res.fixed || []; renderTree(); } else toast(res.message, true); });
}
function renderTree(){
    var kw = ($('#treeKw').val() || '').trim().toLowerCase(), only = $('#onlySet').prop('checked'), h = '';
    var fx = FIXED.filter(function(f){ return (!only || f.n) && (!kw || f.name.toLowerCase().indexOf(kw) >= 0); });
    if (fx.length) {
        h += '<div style="font-size:12px;color:#8a6d45;padding:2px 4px;">固定製程（包裝後）</div>';
        fx.forEach(function(f){
            var on = CUR && CUR.process_no === -f.fixed_id;
            h += '<div class="nd'+(on?' on':'')+'" data-t="0" data-p="'+(-f.fixed_id)+'"><span class="car"><i class="fa fa-thumb-tack"></i></span><span class="nm">'+esc(f.name)+'</span>'
               + (f.n ? '<span class="badge-n">'+f.n+' 站</span>' : '') + '</div>';
        });
        h += '<div style="border-bottom:1px solid #F1E6D2;margin:4px 0;"></div>';
    }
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
    if (!p && t) OPEN[t] = true;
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
         + '<td><ol class="subs">' + (subsOf(r).length ? subsOf(r) : (CANEDIT ? [''] : [])).map(subHtml).join('') + '</ol>'
         +   (CANEDIT ? '<a href="#" class="sub-add"><i class="fa fa-plus"></i> 新增步驟</a>' : '') + '</td>'
         + '<td class="attr-cell">'+boxes
         +   '<input type="text" class="f-note" maxlength="60" title="屬性備註" value="'+esc(r.note)+'"'+dis+(CANEDIT ? ' data-eg-hint="屬性備註，例：加工準備、輔助"' : '')+'></td>'
         + '<td style="width:34px;text-align:center;">'+(CANEDIT ? '<a href="#" class="f-del" style="color:#8c2d18;"><i class="fa fa-times"></i></a>' : '')+'</td></tr>';
}
/* 站點編號自動產生：OP10 起每列 +5。料號展開時會接著整條製程順序往下編 */
function renumber(){ $('#stBody tr').each(function(i){ $(this).find('.hnd').text('☰ OP' + (10 + i*5)); }); }
function attrText(s){ return s.attrs.join('／') + (s.note ? '（' + s.note + '）' : ''); }
function subsOf(r){ return r.subs || String(r.step || '').split('\n').filter(function(t){ return t; }); }
function subHtml(t){
    var dis = CANEDIT ? '' : ' disabled';
    return '<li><span class="sno"></span><input type="text" class="f-sub" maxlength="100" data-eg-skip value="'+esc(t)+'"'+dis+'>'
         + (CANEDIT ? '<a href="#" class="sub-del" tabindex="-1"><i class="fa fa-times"></i></a>' : '') + '</li>';
}
/* 細部作業步驟編號 1. 2. 3.…，並替新畫出來的清單掛拖曳（可拖到別的站點） */
function subRefresh(){
    $('#stBody ol.subs').each(function(){
        $(this).find('> li > .sno').each(function(i){ $(this).text('⋮ ' + (i+1) + '.'); });
        if (window.Sortable && CANEDIT && !this.dataset.sort) {
            this.dataset.sort = '1';
            Sortable.create(this, {group:'subs', handle:'.sno', animation:120, onEnd:subRefresh});
        }
    });
}
function subInsert($li, texts){
    texts.forEach(function(t){ var $n = $(subHtml(t)); $li.after($n); $li = $n; });
    subRefresh();
    return $li;
}
function subLines(text){ return String(text).split(/\r?\n/).map(function(t){ return t.replace(/^\s*\d{1,2}\s*[.、．)](?!\d)\s*/, '').trim(); }).filter(function(t){ return t; }); }
$(document).on('click', '#stBody .sub-add', function(e){
    e.preventDefault();
    var $ol = $(this).siblings('ol.subs'), $n = $(subHtml(''));
    $ol.append($n); subRefresh(); $n.find('input').focus();
});
$(document).on('click', '#stBody .sub-del', function(e){ e.preventDefault(); $(this).closest('li').remove(); subRefresh(); });
/* Enter／↓ 最後一列＝新增；↑↓ 換列；空白列按 Backspace 或 ↑（末列）移除 */
$(document).on('keydown', '#stBody .f-sub', function(e){
    var $li = $(this).closest('li'), empty = !this.value.trim();
    if (e.originalEvent.isComposing || e.keyCode === 229) return;   // 中文輸入法選字中
    if (e.key === 'Enter' || (e.key === 'ArrowDown' && !$li.next().length)) {
        e.preventDefault();
        if (!empty) subInsert($li, ['']).find('input').focus();
    } else if (e.key === 'ArrowDown') { e.preventDefault(); $li.next().find('input').focus(); }
    else if (e.key === 'ArrowUp' || (e.key === 'Backspace' && empty)) {
        e.preventDefault();
        var $p = $li.prev();
        if (empty && $p.length && (e.key === 'Backspace' || !$li.next().length)) $li.remove();
        $p.find('input').focus(); subRefresh();
    }
});
/* 貼上多行（含 1. 2. 3.）自動拆成多個步驟 */
$(document).on('paste', '#stBody .f-sub', function(e){
    var cd = e.originalEvent.clipboardData, text = cd ? cd.getData('text') : '';
    if (text.indexOf('\n') < 0) return;
    var lines = subLines(text);
    if (!lines.length) return;
    e.preventDefault();
    var $li = $(this).closest('li');
    if (!this.value.trim()) this.value = lines.shift().substring(0, 100);
    subInsert($li, lines.map(function(t){ return t.substring(0, 100); }));
});
function collect(){
    return $('#stBody tr').map(function(){
        var $r = $(this);
        return { station: $r.find('.f-station').val().trim(), step: subLines($r.find('.f-sub').map(function(){ return this.value; }).get().join('\n')).join('\n'),
                 attrs: $r.find('.f-attr:checked').map(function(){ return this.value; }).get(),
                 note: $r.find('.f-note').val().trim() };
    }).get().filter(function(r){ return r.station || r.step || r.attrs.length || r.note; });
}
function isDirty(){ return !!CUR && CANEDIT && JSON.stringify(collect()) !== SNAP; }
function setRows(rows){ $('#stBody').html(rows.map(rowHtml).join('')); renumber(); subRefresh(); }
window.pfdRowAdd = function(){ if (!CUR || !CANEDIT) return false; $('#stBody').append(rowHtml()); renumber(); subRefresh(); return true; };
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
        var n = nodeInfo(t, p), fx = p < 0 ? fixedOf(p) : null;
        $('#nodeTitle').text(fx ? (fx.name + '（固定製程，排在包裝後）') : (p ? (n.type.name + ' › ' + n.sub.name) : (n.type.name + '（大類）')));
        $('#btnFixedRename,#btnFixedDel').toggle(!!fx);
        setRows(res.rows.length ? res.rows : (CANEDIT ? [null] : []));
        SNAP = JSON.stringify(collect());
        var hint = '';
        if (p > 0 && !res.rows.length) hint = INHERIT.length ? '目前沿用大類的 ' + INHERIT.length + ' 個站點；在下面填寫並儲存即改用這個小類自己的設定' : '大類也還沒有設定';
        $('#nodeHint').text(hint);
        $('#nodeEmpty').hide(); $('#stTable').show();
        $('#btnAdd,#btnSave,#btnCopy,#btnSop').prop('disabled', false);
        $('#btnSop').show();
        renderTree();
    });
}
/* ── 固定製程 ── */
function fixedOf(p){ return FIXED.filter(function(f){ return -f.fixed_id === p; })[0]; }
function fixedSave(id, name, done){
    $.post(API, {action:'fixed_save', csrf:CSRF, fixed_id:id, name:name}, function(res){
        if (!res.success) { toast(res.message, true); return; }
        done(res);
    }, 'json');
}
$('#btnFixedAdd').on('click', function(){
    var name = $('#fixedName').val().trim();
    if (!name) { toast('請輸入固定製程名稱。', true); return; }
    if (isDirty() && !confirm('目前的修改還沒儲存，確定要放棄嗎？')) return;
    fixedSave(0, name, function(res){
        $('#fixedName').val('');
        $.getJSON(API, {action:'tree'}, function(t){ TREE = t.rows; FIXED = t.fixed; loadNode(0, -res.fixed_id); });
    });
});
$('#btnFixedRename').on('click', function(){
    var f = CUR && fixedOf(CUR.process_no);
    if (!f) return;
    var name = prompt('固定製程名稱', f.name);
    if (name === null || !name.trim()) return;
    fixedSave(f.fixed_id, name.trim(), function(){ f.name = name.trim(); $('#nodeTitle').text(f.name + '（固定製程，排在包裝後）'); renderTree(); });
});
$('#btnFixedDel').on('click', function(){
    var f = CUR && fixedOf(CUR.process_no);
    if (!f || !confirm('刪除固定製程「' + f.name + '」及它的站點設定？\n（已帶入 PFMEA／CP 的內容不受影響）')) return;
    fixedSave(f.fixed_id, '', function(){
        CUR = null; SNAP = '[]';
        $('#stTable').hide(); $('#nodeEmpty').show(); $('#nodeTitle').text('站點設定'); $('#nodeHint').text('');
        $('#btnFixedRename,#btnFixedDel').hide(); $('#btnAdd,#btnSave,#btnCopy,#btnSop').prop('disabled', true);
        loadTree();
    });
});

/* ── 從其他製程帶入 ── */
var COPY_ROWS = [];
$(document).on('click', '[data-close]', function(){ $('#' + $(this).data('close')).hide(); });
$('#btnCopy').on('click', function(){
    var h = '';
    FIXED.forEach(function(f){
        if (f.n && CUR.process_no !== -f.fixed_id) h += '<option value="0:'+(-f.fixed_id)+'">固定製程 › '+esc(f.name)+'（'+f.n+' 站）</option>';
    });
    TREE.forEach(function(t){
        if (t.n && !(CUR.type_id === t.type_id && !CUR.process_no)) h += '<option value="'+t.type_id+':0">'+esc(t.name)+'（大類，'+t.n+' 站）</option>';
        t.subs.forEach(function(s){
            if (s.n && CUR.process_no !== s.process_no) h += '<option value="'+t.type_id+':'+s.process_no+'">'+esc(t.name)+' › '+esc(s.name)+'（'+s.n+' 站）</option>';
        });
    });
    if (!h) { toast('目前沒有其他已設定的製程可帶入。', true); return; }
    $('#copySel').html(h); COPY_ROWS = [];
    $('#copyPreview').text('選一個製程可先預覽內容。'); $('#copyAppend,#copyReplace').prop('disabled', true);
    $('#copyMask').show();
});
$(document).on('change', '#copySel', function(){
    var v = String(this.value).split(':');
    $.getJSON(API, {action:'node', type_id:v[0], process_no:v[1]}, function(res){
        if (!res.success) return;
        COPY_ROWS = res.rows;
        $('#copyPreview').html(res.rows.map(function(r, i){
            return '<div><b>OP'+(10+i*5)+' '+esc(r.station)+'</b>　'+esc(attrText(r))
                 + r.subs.map(function(t, k){ return '<div style="padding-left:20px;">'+(k+1)+'. '+esc(t)+'</div>'; }).join('') + '</div>';
        }).join(''));
        $('#copyAppend,#copyReplace').prop('disabled', !COPY_ROWS.length);
    });
});
function doCopy(append){
    var keep = append ? collect() : [];
    if (!append && collect().length && !confirm('目前的站點會被取代（按「儲存」前不會寫入），確定嗎？')) return;
    setRows(keep.concat(COPY_ROWS)); $('#copyMask').hide(); toast('已帶入，修改後請按「儲存」。');
}
$('#copyAppend').on('click', function(){ doCopy(true); });
$('#copyReplace').on('click', function(){ doCopy(false); });

/* ── 產出 SOP 草稿 ── */
$('#btnSop').on('click', function(){
    if (isDirty()) { toast('請先按「儲存」，SOP 依已儲存的站點產出。', true); return; }
    var fx = CUR.process_no < 0 ? fixedOf(CUR.process_no) : null;
    var n = fx ? null : nodeInfo(CUR.type_id, CUR.process_no);
    // SOP 綁的是製程小類；停在大類時讓使用者挑（只列沒有自己另外設定的小類，也就是沿用大類的）
    var list = fx ? [{process_no: CUR.process_no, name: fx.name}]
             : (CUR.process_no ? [n.sub] : n.type.subs.filter(function(s){ return !s.n; }));
    if (!list.length) { toast('這個大類底下沒有沿用大類設定的小類，請直接點要產出的小類。', true); return; }
    $('#sopSel').html(list.map(function(s){ return '<option value="'+s.process_no+'">'+esc(s.name)+(s.process_no > 0 ? ' #'+s.process_no : '（固定製程）')+'</option>'; }).join('')).prop('disabled', !!CUR.process_no);
    $('#sopMsg').empty(); $('#sopOk').prop('disabled', false); $('#sopMask').show();
});
$('#sopOk').on('click', function(){
    var $b = $(this).prop('disabled', true);
    $.post(API, {action:'make_sop', csrf:CSRF, process_no:$('#sopSel').val()}, function(res){
        if (!res.success) { $('#sopMsg').html('<span style="color:#8c2d18;">'+esc(res.message)+'</span>'); $b.prop('disabled', false); return; }
        $('#sopMsg').html('已建立草稿：<b>'+esc(res.title)+'</b>　<a href="sop_sip.php?tab=sop&kw='+encodeURIComponent(res.title)+'" target="_blank" style="color:#b5762a;text-decoration:underline;">開啟 SOP／SIP</a>');
    }, 'json').fail(function(){ $b.prop('disabled', false); });
});

$('#btnSave').on('click', function(){
    if (!CUR) return;
    var bad = 0;
    $('#stBody tr').each(function(){
        var $r = $(this), s = $r.find('.f-station').val().trim(), d = $r.find('.f-sub').map(function(){ return this.value.trim(); }).get().join(''), a = $r.find('.f-attr:checked').length, m = $r.find('.f-note').val().trim();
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
                   + '<td>'+esc(s.station)+'</td><td>'+s.subs.map(function(t, k){ return (k+1)+'. '+esc(t); }).join('<br>')+'</td><td>'+esc(attrText(s))+'</td></tr>';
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
