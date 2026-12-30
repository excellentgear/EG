/**
 * 管制計畫 CP 的表格檢視、表頭卡片、定稿前確認與站點範本設定（views/QA/control_plan.php 專用）。
 * 寫回 DOC 沿用該頁既有的 [data-if]／[data-pf]／[data-additem]／[data-delitem] 委派事件，不另寫一套。
 */
var CP_VIEW = 'grid', CP_SHOW_WARN = true, STCHARS = [], TOOLCATS = {};
try { CP_VIEW = localStorage.getItem('cp_view') || 'grid'; } catch (e) {}

var CP_GRID_HEAD = '<th style="width:58px;">站點編號</th><th style="width:68px;">BOM 製程</th><th style="width:260px;">站點名稱／細部作業步驟</th>'
    + '<th style="width:80px;">屬性</th><th style="width:84px;">機器／廠商</th><th style="width:170px;">產品／製程特性</th>'
    + '<th style="width:70px;">分類<br>(KC/CC)</th><th style="width:140px;">規格／公差</th><th style="width:110px;">檢驗方法</th>'
    + '<th style="width:94px;">檢具編號</th><th style="width:130px;">抽樣頻率</th><th style="width:150px;">管制方法</th><th style="width:200px;">反應計畫</th>';

/* 一列特性還缺什麼（畫面提示用，不擋存檔；送出核准的必填仍由後端判定） */
function cpIssues(it) {
    var r = {}, m = String(it.eval_method || ''), no = String(it.tool_no || '');
    if (!String(it.reaction_plan || '').trim()) r.react = '缺反應計畫';
    if (!String(it.control_method || '').trim()) r.ctrl = '缺管制方法';
    if (!String(it.sample_freq || '').trim() && !String(it.sample_size || '').trim()) r.freq = '缺抽樣頻率';
    if (m && !/目視|核對|點檢|包裝/.test(m) && (!no || no === 'N/A')) r.tool = '待補檢具編號';
    var cat = TOOLCATS[it.tool_id];
    if (cat && m) {
        var groups = [['分厘卡'], ['卡尺'], ['千分錶', '量錶'], ['缸徑規'], ['量測儀', '檢測機']];
        var has = function (s) { return function (g) { return g.some(function (k) { return s.indexOf(k) >= 0; }); }; };
        var want = groups.filter(has(m));
        if (want.length && !want.some(has(String(cat)))) r.tool = '檢具（' + cat + '）與檢驗方法不符';
    }
    return r;
}

function cpChain(d) {
    var out = [];
    (d.processes || []).forEach(function (p) {
        var n = p.bom_process || (p.op_no ? '' : p.process_name);
        if (n && out[out.length - 1] !== n) out.push(n);
    });
    return out.join(' → ') || '—';
}

function renderCpHead() {
    if (!DOC) return;
    var v = function (id) { return $('#' + id).val() || ''; };
    var cell = function (k, t) { return '<div><span>' + k + '</span><b>' + esc(t || '—') + '</b></div>'; };
    var part = v('eScope') === 'family' ? v('eFamily') : v('ePart');
    $('#cpHeadCard').html('<div class="t">管制計畫 (CONTROL PLAN)　<span class="tag-s sg-' + (+v('eStage') || 'x') + '">' + esc($('#eStage option:selected').text()) + '</span></div><div class="g">'
        + cell('公司名稱', COMPANY)
        + cell('文件編號／版次', (DOC.cp_no || '儲存後產生') + ' / Rev.' + (v('eVer') || 'A'))
        + cell('料號／品名', [part, v('eProdName')].filter(Boolean).join(' / '))
        + cell('核心小組', v('eCoreTeam'))
        + cell('生效日期／客戶核准', (v('eFormDate') ? dispDate(v('eFormDate')) : '—') + ' / ' + (v('eCustQa') || v('eCustEng') || '待確認'))
        + cell('編製／審查／核准', [DOC.created_by_name, DOC.submitted_by_name, DOC.approved_by_name].map(function (n) { return n || '＿＿'; }).join(' / '))
        + '</div>');
}
$(document).on('input change', '#eScope,#eFamily,#eProdName,#eCoreTeam,#eFormDate,#eCustQa,#eCustEng,#eStage,#ePart', renderCpHead);

function renderCpCheck() {
    if (!DOC) return;
    var n = { empty: 0, react: 0, ctrl: 0, freq: 0, tool: 0, miss: 0 };
    (DOC.processes || []).forEach(function (p) {
        if (!(p.items || []).length) n.empty++;
        (p.items || []).forEach(function (it) {
            var r = cpIssues(it);
            if (r.react) n.react++;
            if (r.ctrl) n.ctrl++;
            if (r.freq) n.freq++;
            if (r.tool) { if (r.tool.indexOf('不符') >= 0) n.miss++; else n.tool++; }
        });
    });
    var list = [['沒有管制特性的站點', n.empty], ['缺反應計畫', n.react], ['缺管制方法', n.ctrl],
                ['缺抽樣頻率', n.freq], ['待補檢具編號', n.tool], ['檢具與方法不符', n.miss]];
    $('#cpCheck').html('<b>定稿前確認</b><button type="button" class="btn-w2 btn-xs2" id="btnWarnToggle" style="float:right;">黃底標示：' + (CP_SHOW_WARN ? '開' : '關') + '</button><div>'
        + list.map(function (x, i) { return '<span class="chip' + (x[1] ? ' bad' : '') + '">' + (i + 1) + '. ' + x[0] + '：' + x[1] + '</span>'; }).join('') + '</div>');
    $('#procWrap').toggleClass('cp-hide-warn', !CP_SHOW_WARN);
}
$(document).on('click', '#btnWarnToggle', function () { CP_SHOW_WARN = !CP_SHOW_WARN; renderCpCheck(); });
$(document).on('change', '#procWrap [data-if], #procWrap [data-pf]', renderCpCheck);

function syncViewUi() {
    $('.cp-view button').removeClass('on').filter('[data-view="' + CP_VIEW + '"]').addClass('on');
    $('#cpFilters').toggle(CP_VIEW === 'grid');
}
$(document).on('click', '.cp-view button', function () {
    CP_VIEW = $(this).data('view');
    try { localStorage.setItem('cp_view', CP_VIEW); } catch (e) {}
    renderProcs();
});

/* ── 表格檢視 ── */
function renderGrid() {
    var procs = DOC.processes || [];
    var ro = (DOC.status === 'approved' && !CANADMIN) || !CANEDIT;
    var sel = $('#gStation').val() || '';
    var opts = '<option value="">所有站點</option>';
    procs.forEach(function (p, i) { opts += '<option value="' + i + '">' + esc([p.op_no, p.process_name].filter(Boolean).join(' ')) + '</option>'; });
    $('#gStation').html(opts).val(sel);
    sel = $('#gStation').val() || '';
    var kw = ($('#gKw').val() || '').trim().toLowerCase(), attr = $('#gAttr').val() || '';

    var total = 0, shown = 0, list = [];
    procs.forEach(function (p, pi) {
        var n = (p.items || []).length;
        total += n;
        var text = [p.op_no, p.bom_process, p.process_name, p.op_desc, p.machine, p.maker_name].concat(
            (p.items || []).map(function (i) { return [i.char_product, i.spec_text, i.eval_method, i.tool_no, i.sample_freq, i.control_method, i.reaction_plan].join(' '); })
        ).join(' ').toLowerCase();
        if (sel !== '' && +sel !== pi) return;
        if (attr && String(p.step_attrs || '').indexOf(attr) < 0) return;
        if (kw && text.indexOf(kw) < 0) return;
        shown += n;
        list.push(pi);
    });
    $('#gCount').text('顯示 ' + shown + ' / ' + total + ' 筆管制項目');

    var keyOf = function (pi) { var p = procs[pi]; return p.process_no && p.bom_process ? p.process_no + '|' + p.bom_process : 'r' + pi; };
    var lines = function (pi) { return Math.max(1, (procs[pi].items || []).length); };
    var span = {}, i = 0;
    while (i < list.length) {
        var j = i, c = 0;
        while (j < list.length && keyOf(list[j]) === keyOf(list[i])) { c += lines(list[j]); j++; }
        span[list[i]] = c; i = j;
    }

    var area = function (attrs, val, rows) { return '<textarea ' + attrs + ' rows="' + rows + '">' + esc(val || '') + '</textarea>'; };
    var h = '';
    list.forEach(function (pi) {
        var p = procs[pi], items = (p.items || []).length ? p.items : [null], rs = ' rowspan="' + items.length + '"';
        items.forEach(function (it, ii) {
            h += '<tr>';
            if (ii === 0) {
                h += '<td' + rs + ' style="text-align:center;"><b>' + esc(p.op_no || (pi + 1)) + '</b></td>';
                if (span[pi]) h += '<td rowspan="' + span[pi] + '">' + esc(p.bom_process || '') + (+p.is_outsource ? '<div><span class="tag-s sg-2">委外</span></div>' : '') + '</td>';
                h += '<td' + rs + '><input type="text" data-pf="process_name" data-pi="' + pi + '" value="' + esc(p.process_name || '').replace(/"/g, '&quot;') + '" style="font-weight:bold;">'
                   + area('data-pf="op_desc" data-pi="' + pi + '"', p.op_desc, opRows(p.op_desc) + 1)
                   + inspBadge(p.insp_stage, p.insp_gap, DOC.part_no_text)
                   + (ro ? '' : ' <button type="button" class="btn-w2 btn-xs2" data-additem="' + pi + '"><i class="fa fa-plus"></i> 特性</button>')
                   + '</td>';
                var attrs = String(p.step_attrs || '').split(',').filter(Boolean).join('／');
                h += '<td' + rs + ' style="text-align:center;">' + (attrs ? '<span class="attr-tag">' + esc(attrs) + '</span>' : '') + (p.attr_note ? '<div class="muted">' + esc(p.attr_note) + '</div>' : '') + '</td>';
                h += '<td' + rs + '>' + area('data-pf="machine" data-pi="' + pi + '"', p.machine, 2) + (p.maker_name ? '<div class="muted">' + esc(p.maker_name) + '</div>' : '') + '</td>';
            }
            if (!it) { h += '<td colspan="8" class="cp-warn">' + esc(p.hint || '這個站點還沒有管制特性') + '</td></tr>'; return; }
            var bad = cpIssues(it), key = ' data-pi="' + pi + '" data-ii="' + ii + '"';
            var w = function (k) { return bad[k] ? ' class="cp-warn" title="' + esc(bad[k]) + '"' : ''; };
            var cls = '<option value="">—</option>';
            CLASSES.forEach(function (x) {
                var on = +it.special_class_id === +x.class_id || (!it.special_class_id && it.special_class_text && String(it.special_class_text).indexOf(x.class_name) >= 0);
                cls += '<option value="' + x.class_id + '"' + (on ? ' selected' : '') + '>' + esc((x.symbol ? x.symbol + ' ' : '') + x.class_name) + '</option>';
            });
            var reacts = REACTS.filter(function (o) { return +o.is_active === 1; }).map(function (o) { return o.opt_text; });
            if (it.reaction_plan && reacts.indexOf(it.reaction_plan) < 0) reacts.push(it.reaction_plan);
            var reOpt = '<option value="">（未填）</option>' + reacts.map(function (t) { return '<option' + (t === it.reaction_plan ? ' selected' : '') + '>' + esc(t) + '</option>'; }).join('');
            h += '<td>' + area('data-if="char_product"' + key, it.char_product, 2)
               + '<span class="src-tag">' + esc(itemSrcLabel(it.src)) + '</span>'
               + (ro ? '' : ' <a href="#" data-delitem="1"' + key + ' title="刪除這一列" style="color:#8c2d18;"><i class="fa fa-times"></i></a>') + '</td>'
               + '<td><select data-if="special_class_id"' + key + '>' + cls + '</select></td>'
               + '<td>' + area('data-if="spec_text"' + key, it.spec_text, 2) + '</td>'
               + '<td>' + area('data-if="eval_method"' + key, it.eval_method, 2) + '</td>'
               + '<td' + w('tool') + '><input type="text" class="tool-pick" data-if="tool_no"' + key + ' value="' + esc(it.tool_no || '').replace(/"/g, '&quot;') + '" autocomplete="off">'
               + '<input type="hidden" data-if="tool_id"' + key + ' value="' + (+it.tool_id || '') + '">' + (bad.tool ? '<div>' + esc(bad.tool) + '</div>' : '') + '</td>'
               + '<td' + w('freq') + '>' + area('data-if="sample_freq"' + key, it.sample_freq, 2) + '</td>'
               + '<td' + w('ctrl') + '>' + area('data-if="control_method"' + key, it.control_method, 2) + '</td>'
               + '<td' + w('react') + '><select data-if="reaction_plan"' + key + '>' + reOpt + '</select>'
               + (it.reaction_plan ? '<div>' + esc(it.reaction_plan) + '</div>' : '') + '</td></tr>';
        });
    });
    if (!h) h = '<tr><td colspan="13" style="text-align:center;color:#8a6d45;">' + (procs.length ? '沒有符合篩選的站點' : '還沒有製程列，請切到「區塊編輯」新增，或用「自動帶入」') + '</td></tr>';
    $('#procWrap').html('<div class="cp-scroll"><table class="cp-t cp-grid"><thead><tr>' + CP_GRID_HEAD + '</tr></thead><tbody>' + h + '</tbody></table></div>');
    if (ro) $('#procWrap').find('input,select,textarea').prop('disabled', true);
}
var gTimer = null;
$(document).on('input', '#gKw', function () { clearTimeout(gTimer); gTimer = setTimeout(renderGrid, 250); });
$(document).on('change', '#gStation,#gAttr', renderGrid);

/* ── 設定：站點管制特性範本 ── */
var ST_COLS = ['station_name', 'char_product', 'spec_text', 'eval_method', 'freq_proto', 'freq_prod', 'control_method', 'reaction_plan'];
function stCharRow(r) {
    r = r || {};
    return '<tr>' + ST_COLS.map(function (c) { return '<td><input type="text" data-stc="' + c + '" value="' + esc(r[c] || '').replace(/"/g, '&quot;') + '" style="width:100%;height:26px;font-size:13px;"></td>'; }).join('')
        + '<td style="text-align:center;"><a href="#" data-stcdel="1" style="color:#8c2d18;"><i class="fa fa-times"></i></a></td></tr>';
}
function renderStChar() { $('#tStChar tbody').html((STCHARS.length ? STCHARS : [null]).map(stCharRow).join('')); }
function stCharAdd() { $('#tStChar tbody').append(stCharRow()); }
function stCharDel($tr) {
    $tr = $tr && $tr.length ? $tr : $('#tStChar tbody tr:last');
    if ($('#tStChar tbody tr').length > 1) $tr.remove();
}
$(document).on('click', '#btnAddStChar', stCharAdd);
$(document).on('click', '[data-stcdel]', function (e) {
    e.preventDefault();
    var $tr = $(this).closest('tr');
    if ($('#tStChar tbody tr').length > 1) $tr.remove(); else $tr.find('input').val('');
});
$(document).on('click', '#btnSaveStChar', function () {
    var rows = $('#tStChar tbody tr').map(function () {
        var o = {};
        $(this).find('[data-stc]').each(function () { o[$(this).data('stc')] = this.value.trim(); });
        return o;
    }).get();
    post('station_char_save', { rows: JSON.stringify(rows) }, function (res) { STCHARS = res.rows || []; renderStChar(); toast(res.message); });
});
