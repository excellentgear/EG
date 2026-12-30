/**
 * 管制計畫 CP 的表格檢視、表頭卡片、定稿前確認與站點範本設定（views/QA/control_plan.php 專用）。
 * 寫回 DOC 沿用該頁既有的 [data-if]／[data-pf]／[data-additem]／[data-delitem] 委派事件，不另寫一套。
 */
var CP_VIEW = 'grid', CP_SHOW_WARN = true, STCHARS = [], TOOLCATS = {}, TOOLTYPES = [], TOOLS = [], FREQOPTS = [], ASDOCS = [], TOOLMETHOD = {}, INSTTYPES = [];
try { CP_VIEW = localStorage.getItem('cp_view') || 'grid'; } catch (e) {}

var CP_GRID_HEAD = '<th style="width:68px;">BOM 製程</th><th style="width:58px;">站點編號</th><th style="width:260px;">站點名稱／細部作業步驟</th>'
    + '<th style="width:84px;">機器／廠商</th><th style="width:170px;">產品／製程特性</th>'
    + '<th style="width:70px;">分類<br>(KC/CC)</th><th style="width:140px;">規格／公差</th><th style="width:110px;">檢驗方法</th>'
    + '<th style="width:150px;">量具類型</th><th style="width:130px;">抽樣頻率</th><th style="width:150px;">管制方法</th><th style="width:200px;">反應計畫</th>';

/* ── 量具類型（大類 qc_tool_list／小類 qc_tool） ── */
function toolTypeName(it) {
    var id = +it.tool_type_id, hit = TOOLTYPES.filter(function (t) { return +t.id === id; })[0];
    return hit ? hit.name : (TOOLCATS[it.tool_id] || '');
}
/* 兩行：類型、指定的量具編號（沒指定就只有類型） */
function toolParts(it) {
    var type = toolTypeName(it), no = String(it.tool_no || '');
    if (type && (no === 'N/A' || no === type)) no = '';
    if (!type && !no) no = 'N/A';          // 沒填量具類型一律顯示 N/A（後端存檔同規則）
    return [type, no];
}
function toolPickHtml(pi, ii, it) {
    var key = ' data-pi="' + pi + '" data-ii="' + ii + '"';
    var p = toolParts(it), shown = p.filter(Boolean).join(' › ');
    return '<input type="text" class="tool-pick"' + key + ' value="' + esc(shown).replace(/"/g, '&quot;') + '" data-eg-skip autocomplete="off" title="' + esc(shown).replace(/"/g, '&quot;') + '" data-eg-hint="點一下挑量具大類或小類，可打字篩選" style="font-size:12px;height:26px;width:100%;">';
}
function toolSet(pi, ii, typeId, toolId, toolNo) {
    var it = DOC && DOC.processes[pi] && DOC.processes[pi].items[ii];
    if (!it) return;
    var old = TOOLMETHOD[toolTypeId(it)];
    it.tool_type_id = typeId || null; it.tool_id = toolId || null; it.tool_no = toolNo || '';
    var m = TOOLMETHOD[toolTypeId(it)];
    if (m) it.eval_method = m;
    else if (old && it.eval_method === old) it.eval_method = '';
}
function toolTypeId(it) {
    if (+it.tool_type_id) return +it.tool_type_id;
    var t = TOOLS.filter(function (x) { return +x.tool_id === +it.tool_id; })[0];
    return t ? +t.type_id : 0;
}
/* 料號專用 SOP／SIP 帶出的欄位唯讀、列不可刪（通用文件帶出的可自由改） */
function isLocked(it, f) { return !!it && (it.src_fields || []).indexOf(f) >= 0; }
function lockSource() {
    var tip = '由料號專用 SOP／SIP 帶出，要修改請要求至該文件修改（點特性下方的來源標籤）';
    var rowsOf = function ($el) {
        var p = DOC.processes[+$el.data('pi')], ii = +$el.data('ii');
        return p ? p.items.slice(ii, ii + (+$el.data('n') || 1)) : [];
    };
    $('#procWrap [data-if], #procWrap .freq-pick').each(function () {
        var $e = $(this), f = $e.hasClass('freq-pick') ? 'sample_freq' : $e.data('if');
        if (!rowsOf($e).some(function (it) { return isLocked(it, f); })) return;
        if ($e.is('select')) $e.prop('disabled', true); else $e.prop('readonly', true);
        $e.addClass('ro').attr('title', tip);
    });
    $('#procWrap .tool-pick').each(function () {
        var it = rowsOf($(this))[0];
        if (it && +it.src_tool === 1) $(this).prop('disabled', true).addClass('ro').attr('title', tip);
        else if (it && +it.src_tool === 2) $(this).prop('readonly', true).attr('title', '大類由 SOP／SIP 指定，點一下挑這個大類的量具編號');
    });
    $('#procWrap [data-delitem]').each(function () {
        var it = rowsOf($(this))[0];
        if (it && (it.src === 'sop' || it.src === 'sip') && it.src_fields) $(this).hide();
    });
}
/* 有選量具大類的列：檢驗方法由大類推導、唯讀（後端 cp_derive_method 同規則） */
function lockToolMethod() {
    $('#procWrap [data-if="eval_method"]').each(function () {
        var p = DOC.processes[+$(this).data('pi')], it = p && p.items[+$(this).data('ii')];
        var m = it && TOOLMETHOD[toolTypeId(it)];
        if (m && DOC.status !== 'approved') { it.eval_method = m; $(this).val(m); }
        $(this).prop('readonly', !!m).toggleClass('ro', !!m).attr('title', m ? '由量具類型帶出' : '');
    });
}
function toolList($me, kw) {
    kw = String(kw || '').toLowerCase().split(/\s+/).filter(Boolean);
    var hit = function (s) { s = s.toLowerCase(); return kw.every(function (k) { return s.indexOf(k) >= 0; }); };
    var rows = [], item = DOC.processes[+$me.data('pi')].items[+$me.data('ii')];
    var cur = item ? toolTypeId(item) : 0;
    // 沒打字時只列大類（已選大類者接著列它底下的量具編號），打字才搜全部
    var typeOnly = item && +item.src_tool === 2;      // 來源只指定大類：只能在該大類內挑
    TOOLTYPES.forEach(function (t) {
        if (typeOnly && +t.id !== cur) return;
        var kids = TOOLS.filter(function (x) { return +x.type_id === +t.id && +x.usable === 1; });
        if (hit(t.name)) rows.push({ type: t, tool: null });
        if (!kw.length && +t.id !== cur) return;
        kids.forEach(function (x) { if (hit(t.name + ' ' + x.tool_no + ' ' + x.label)) rows.push({ type: t, tool: x }); });
    });
    acShow($me, rows.slice(0, 200), function (r) {
        return r.tool ? '<span style="padding-left:16px;">' + esc(r.tool.tool_no) + ' <small>' + esc(r.tool.label) + '</small></span>'
                      : '<b>' + esc(r.type.name) + '</b> <small>（大類）</small>';
    }, function (r) {
        var pi = +$me.data('pi'), ii = +$me.data('ii');
        toolSet(pi, ii, +r.type.id, r.tool ? +r.tool.tool_id : null, r.tool ? r.tool.tool_no : '');
        renderProcs();
    });
}
$(document).on('focus click', '.tool-pick', function () {
    var el = this;
    if (el.value === 'N/A') setTimeout(function () { if (document.activeElement === el) el.select(); }, 0);   // 打字直接蓋掉 N/A
    toolList($(this), '');
});
$(document).on('blur', '.tool-pick', function () { if (!$.trim(this.value)) this.value = 'N/A'; });
$(document).on('input', '.tool-pick', function () {
    var $me = $(this), pi = +$me.data('pi'), ii = +$me.data('ii');
    toolSet(pi, ii, null, null, $me.val().trim());   // 自己打的字照存（主檔沒有的治具等）
    var $ev = $('#procWrap [data-if="eval_method"][data-pi="' + pi + '"][data-ii="' + ii + '"]');
    $ev.val(DOC.processes[pi].items[ii].eval_method || '');
    lockToolMethod();
    toolList($me, $me.val());
});

/* ── 快選（抽樣頻率／檢驗方法）與插入 AS 文件編號 ── */
function freqOptions() {
    var out = [];
    STCHARS.forEach(function (r) { out.push(r.freq_proto, r.freq_prod); });
    return out.concat(FREQOPTS).filter(function (v, i, a) { return v && a.indexOf(v) === i; });
}
function freqPickHtml(pi, ii, n) {
    return '<select class="freq-pick" data-pi="' + pi + '" data-ii="' + ii + '" data-n="' + (n || 1) + '" data-eg-skip style="width:100%;font-size:11px;height:20px;"><option value="">快選頻率…</option>'
        + freqOptions().map(function (f) { return '<option>' + esc(f) + '</option>'; }).join('') + '</select>';
}
$(document).on('change', '.freq-pick', function () {
    if (this.value) { setSpan($(this), 'sample_freq', this.value); renderProcs(); }
});
function asBtnHtml(attrs) {
    return '<button type="button" class="btn-w2 btn-xs2 cp-as"' + attrs + ' title="插入 AS 文件編號"><i class="fa fa-file-text-o"></i> +AS</button>';
}
function asPick(done) {
    EGAsDoc.open({ docs: ASDOCS, title: '插入 AS 文件編號', okText: '插入', emptyText: '（不插入）',
        onSave: function (id, d) { if (d) done(d.doc_name + '（' + d.doc_no + '）', d.doc_no); } });
}
/* 欄位裡已經寫了同名文件就只補編號，否則接在後面 */
function asAppend(text, full, no) {
    text = String(text || '').trim();
    if (text.indexOf(no) >= 0) return text;
    var name = full.replace('（' + no + '）', '');
    if (name && text.indexOf(name) >= 0) return text.replace(name, full);
    return text ? text + '／' + full : full;
}
$(document).on('click', '.cp-as[data-ii]', function () {
    var $b = $(this), pi = +$b.data('pi'), ii = +$b.data('ii');
    asPick(function (full, no) {
        setSpan($b, 'control_method', asAppend(DOC.processes[pi].items[ii].control_method, full, no));
        renderProcs();
    });
});
$(document).on('click', '.cp-as[data-stcas]', function () {
    var $in = $(this).closest('td').find('[data-stc]');
    asPick(function (full, no) { $in.val(asAppend($in.val(), full, no)); });
});

$(document).on('click', '.cp-as[data-cmas]', function () {
    var $in = $(this).closest('td').find('[data-cmf=control_method]');
    asPick(function (full, no) { $in.val(asAppend($in.val(), full, no)); });
});

/* 特性列的資料來源：可點開去改原始資料 */
function srcTagHtml(it) {
    var s = String(it.src || ''), url = '', label = esc(itemSrcLabel(s));
    var kw = encodeURIComponent(s === 'sip' || s === 'sop' ? (DOC.part_no_text || '') : '');
    if (s.indexOf('sop') === 0) url = '../QA/sop_sip.php?tab=sop&kw=' + kw;
    else if (s.indexOf('sip') === 0 || s.indexOf('tpl') === 0) url = '../QA/sop_sip.php?tab=sip&kw=' + kw;
    else if (s === 'qcv2' || s === 'ship') url = '../QC/inspection_entry_v2.php';
    else if (s === 'station' && CANADMIN) return '<a href="#" class="src-tag cp-go-cfg">' + label + '</a>';
    return url ? '<a class="src-tag" target="_blank" title="到資料來源修改" href="' + url + '">' + label + ' <i class="fa fa-external-link"></i></a>'
               : '<span class="src-tag">' + label + '</span>';
}
$(document).on('click', '.cp-go-cfg', function (e) {
    e.preventDefault();
    gotoPane('cfg');
    setTimeout(function () { var el = document.getElementById('tStChar'); if (el) el.scrollIntoView({ block: 'center' }); }, 50);
});

/* 一列特性還缺什麼（畫面提示用，不擋存檔；送出核准的必填仍由後端判定） */
function cpIssues(it) {
    var r = {}, m = String(it.eval_method || ''), no = String(it.tool_no || '');
    if (!String(it.reaction_plan || '').trim()) r.react = '缺反應計畫';
    if (!String(it.control_method || '').trim()) r.ctrl = '缺管制方法';
    if (!String(it.sample_freq || '').trim() && !String(it.sample_size || '').trim()) r.freq = '缺抽樣頻率';
    var cat = toolTypeName(it);
    if (m && !/目視|核對|點檢|包裝/.test(m) && !cat && (!no || no === 'N/A')) r.tool = '待選量具類型';
    if (cat && m && m !== TOOLMETHOD[toolTypeId(it)]) {
        var groups = [['分厘卡'], ['卡尺'], ['千分錶', '量錶', '千分表'], ['缸徑規'], ['量測儀', '檢測機']];
        var has = function (s) { return function (g) { return g.some(function (k) { return s.indexOf(k) >= 0; }); }; };
        var want = groups.filter(has(m));
        if (want.length && !want.some(has(String(cat)))) r.tool = '量具（' + cat + '）與檢驗方法不符';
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
        + cell('料號', part)
        + cell('生效日期／客戶核准', (v('eFormDate') ? dispDate(v('eFormDate')) : '—') + ' / ' + (v('eCustEng') || '待確認'))
        + cell('編製／審查／核准', [DOC.created_by_name, DOC.submitted_by_name, DOC.approved_by_name].map(function (n) { return n || '＿＿'; }).join(' / '))
        + '</div>');
}
$(document).on('input change', '#eScope,#eFamily,#eFormDate,#eCustEng,#eStage,#ePart', renderCpHead);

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
                ['缺抽樣頻率', n.freq], ['待選量具類型', n.tool], ['量具與方法不符', n.miss]];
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

/* 同一站點內、相鄰且內容相同的欄位合併儲存格：回傳每列的 rowspan（0＝被上一列併掉）。空白不併 */
function cellSpans(items, f) {
    var sp = [], i = 0;
    var t = function (it) {
        if (!it) return '';
        if (f !== 'sample_freq') return String(it[f] || '').trim();
        var s = String(it.sample_size || '').trim(), q = String(it.sample_freq || '').trim();
        return s || q ? s + '|' + q : '';
    };
    while (i < items.length) {
        var j = i + 1;
        while (t(items[i]) && j < items.length && t(items[j]) === t(items[i])) { sp[j] = 0; j++; }
        sp[i] = j - i; i = j;
    }
    return sp;
}
/* 合併格的值寫回它涵蓋的每一列 */
function setSpan($el, f, v) {
    var pi = +$el.data('pi'), ii = +$el.data('ii'), n = +$el.data('n') || 1;
    for (var k = ii; k < ii + n; k++) if (DOC.processes[pi].items[k] && !isLocked(DOC.processes[pi].items[k], f)) DOC.processes[pi].items[k][f] = v;
}
$(document).on('input change', '#procWrap textarea[data-n]', function () { setSpan($(this), $(this).data('if'), $(this).val()); });
$(document).on('change', '#procWrap select[data-if="reaction_plan"][data-n]', function () {
    setSpan($(this), 'reaction_plan', $(this).val());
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
        var rsp = cellSpans(items, 'reaction_plan'), fsp = cellSpans(items, 'sample_freq'), csp = cellSpans(items, 'control_method');
        var sp = function (n) { return n > 1 ? ' rowspan="' + n + '"' : ''; };
        items.forEach(function (it, ii) {
            h += '<tr>';
            if (ii === 0) {
                if (span[pi]) h += '<td rowspan="' + span[pi] + '">' + esc(p.bom_process || '') + (+p.is_outsource ? '<div><span class="tag-s sg-2">委外</span></div>' : '') + '</td>';
                h += '<td' + rs + ' style="text-align:center;"><b>' + esc(p.op_no || (pi + 1)) + '</b></td>';
                h += '<td' + rs + '><input type="text" data-pf="process_name" data-pi="' + pi + '" value="' + esc(p.process_name || '').replace(/"/g, '&quot;') + '" style="font-weight:bold;">'
                   + area('data-pf="op_desc" data-pi="' + pi + '"', p.op_desc, opRows(p.op_desc) + 1)
                   + inspBadge(p.insp_stage, p.insp_gap, DOC.part_no_text)
                   + (ro ? '' : ' <button type="button" class="btn-w2 btn-xs2" data-additem="' + pi + '"><i class="fa fa-plus"></i> 特性</button>')
                   + '</td>';
                h += '<td' + rs + '>' + area('data-pf="machine" data-pi="' + pi + '"', p.machine, 2) + (p.maker_name ? '<div class="muted">' + esc(p.maker_name) + '</div>' : '') + '</td>';
            }
            if (!it) { h += '<td colspan="8" class="cp-warn">' + esc(p.hint || '這個站點還沒有管制特性') + '</td></tr>'; return; }
            var bad = cpIssues(it), key = ' data-pi="' + pi + '" data-ii="' + ii + '"';
            var w = function (k) { return bad[k] ? ' class="cp-warn" title="' + esc(bad[k]) + '"' : ''; };
            var cls = '<option value="">-</option>';
            CLASSES.forEach(function (x) {
                var on = +it.special_class_id === +x.class_id || (!it.special_class_id && it.special_class_text && String(it.special_class_text).indexOf(x.class_name) >= 0);
                cls += '<option value="' + x.class_id + '"' + (on ? ' selected' : '') + '>' + esc((x.symbol ? x.symbol + ' ' : '') + x.class_name) + '</option>';
            });
            var reacts = REACTS.filter(function (o) { return +o.is_active === 1; }).map(function (o) { return o.opt_text; });
            if (it.reaction_plan && reacts.indexOf(it.reaction_plan) < 0) reacts.push(it.reaction_plan);
            var reOpt = '<option value="">（未填）</option>' + reacts.map(function (t) { return '<option' + (t === it.reaction_plan ? ' selected' : '') + '>' + esc(t) + '</option>'; }).join('');
            h += '<td>' + area('data-if="char_product"' + key, it.char_product, 2)
               + srcTagHtml(it)
               + (ro ? '' : ' <a href="#" data-delitem="1"' + key + ' title="刪除這一列" style="color:#8c2d18;"><i class="fa fa-times"></i></a>') + '</td>'
               + '<td><select data-if="special_class_id"' + key + '>' + cls + '</select></td>'
               + '<td>' + area('data-if="spec_text"' + key, it.spec_text, 2) + '</td>'
               + '<td>' + area('data-if="eval_method"' + key, it.eval_method, 2) + '</td>'
               + '<td' + w('tool') + '>' + toolPickHtml(pi, ii, it) + (bad.tool ? '<div>' + esc(bad.tool) + '</div>' : '') + '</td>'
               + (fsp[ii] ? '<td' + sp(fsp[ii]) + w('freq') + '>' + freqPickHtml(pi, ii, fsp[ii]) + area('data-if="sample_freq" data-n="' + fsp[ii] + '"' + key, it.sample_freq, 2) + '</td>' : '')
               + (csp[ii] ? '<td' + sp(csp[ii]) + w('ctrl') + '>' + area('data-if="control_method" data-n="' + csp[ii] + '"' + key, it.control_method, 2) + asBtnHtml(key + ' data-n="' + csp[ii] + '"') + '</td>' : '')
               + (rsp[ii] ? '<td' + sp(rsp[ii]) + w('react') + '><select data-if="reaction_plan" data-n="' + rsp[ii] + '"' + key + '>' + reOpt + '</select>'
               + (it.reaction_plan ? '<div>' + esc(it.reaction_plan) + '</div>' : '') + '</td>' : '') + '</tr>';
        });
    });
    if (!h) h = '<tr><td colspan="12" style="text-align:center;color:#8a6d45;">' + (procs.length ? '沒有符合篩選的站點' : '還沒有製程列，請切到「區塊編輯」新增，或用「自動帶入」') + '</td></tr>';
    $('#procWrap').html('<div class="cp-scroll"><table class="cp-t cp-grid"><thead><tr>' + CP_GRID_HEAD + '</tr></thead><tbody>' + h + '</tbody></table></div>');
    lockToolMethod();
    lockSource();
    if (ro) $('#procWrap').find('input,select,textarea,.cp-as').prop('disabled', true);
}
var gTimer = null;
$(document).on('input', '#gKw', function () { clearTimeout(gTimer); gTimer = setTimeout(renderGrid, 250); });
$(document).on('change', '#gStation,#gAttr', renderGrid);

/* ── 設定：站點管制特性範本 ── */
var ST_COLS = ['station_name', 'char_product', 'spec_text', 'eval_method', 'freq_proto', 'freq_prod', 'control_method', 'reaction_plan'];
function stCharRow(r) {
    r = r || {};
    return '<tr>' + ST_COLS.map(function (c) { return '<td><input type="text" data-stc="' + c + '" value="' + esc(r[c] || '').replace(/"/g, '&quot;') + '" style="width:100%;height:26px;font-size:13px;">' + (c === 'control_method' ? asBtnHtml(' data-stcas="1"') : '') + '</td>'; }).join('')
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
