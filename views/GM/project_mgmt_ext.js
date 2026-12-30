/* 專案管理延伸畫面（2026-12-30）：客戶告知紀錄／出貨後彙整與補登／事前審查／紀錄狀態／半年案數／設定
 * 依賴 project_mgmt_ui.js 的全域函式，以「包裝原函式」的方式掛上去，故一定要排在它後面載入。 */

function pjIsRetro() { return !!(CUR && CUR.project && num(CUR.project.is_retro)); }
function pjxDT(s) { s = String(s || ''); return s ? dispDate(s.substring(0, 10)) + ' ' + s.substring(11, 16) : ''; }
/** 彙整專案的「補登」標示（畫面用；列印版不帶） */
function pjxLate(at, by) {
    return '<span class="pjx-late">補登</span> <span class="pj-hint">'
         + (at ? esc(pjxDT(at)) : '輸入時間無紀錄') + (by ? '　' + esc(by) : '') + '</span>';
}
function pjxNone() { return '<span class="pj-hint">無紀錄</span>'; }

/* ══ 客戶告知紀錄（取代客戶首件確認書；只回填日期與方式） ══ */
function pjxNoticeTable(res, editable) {
    var list = res.notices || [], m = res.notice_methods || {};
    if (!list.length) return '';
    var h = '<table class="sub-tbl"><thead><tr><th style="width:110px;">確認日期</th><th style="width:90px;">方式</th>'
          + '<th style="width:120px;">客戶人員</th><th>備註</th><th style="width:200px;">登錄</th><th style="width:50px;"></th></tr></thead><tbody>';
    $.each(list, function (i, n) {
        h += '<tr><td>' + dispDate(n.notice_date) + '</td><td>' + esc(m[n.method] || n.method) + '</td>'
          + '<td>' + esc(n.customer_person || '') + '</td><td>' + esc(n.note || '') + '</td>'
          + '<td>' + (pjIsRetro() ? pjxLate(n.created_at, n.created_by_name)
                      : '<span class="pj-hint">' + esc(n.created_by_name || '') + '　' + esc(pjxDT(n.created_at)) + '</span>') + '</td>'
          + '<td>' + (editable ? '<span class="pj-op" data-ntdel="' + num(n.id) + '" style="color:#DD5138;">刪除</span>' : '') + '</td></tr>';
    });
    return h + '</tbody></table>';
}
function faiConfirmHtml(res) {
    var c = res.fai_confirm || {}, list = res.notices || [];
    if (!c.passed && !list.length) return '';
    var h = '<div style="margin-top:12px;border:1px solid #EADFC8;border-radius:6px;background:#fff;padding:10px;">'
          + '<div style="font-weight:600;color:#5b3a1e;margin-bottom:6px;">客戶告知紀錄</div>';
    if (c.need) {
        h += '<div style="border:2px solid #DD5138;background:#FCE4E4;color:#A32E1A;border-radius:6px;padding:8px 12px;margin-bottom:8px;">'
          + '<b>首件已通過，還沒有客戶告知紀錄。</b>沒有紀錄不能結案。</div>';
    }
    h += pjxNoticeTable(res, res.can_edit);
    if (res.can_edit) {
        var opt = '<option value="">（請選擇）</option>';
        $.each(res.notice_methods || {}, function (k, v) { opt += '<option value="' + k + '">' + esc(v) + '</option>'; });
        h += '<div style="margin-top:8px;display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;">'
          + '<div><label>確認日期</label><input type="date" id="ncDate" data-eg-skip="1" max="' + esc(META.today) + '" style="width:150px;"></div>'
          + '<div><label>方式</label><select id="ncMethod" data-eg-skip="1">' + opt + '</select></div>'
          + '<div><label>客戶人員（選填）</label><input type="text" id="ncPerson" data-eg-skip="1" style="width:130px;"></div>'
          + '<div style="flex:1;min-width:180px;"><label>備註（選填）</label><input type="text" id="ncNote" data-eg-skip="1"></div>'
          + '<button id="btnNcAdd" style="height:30px;padding:0 14px;border:1px solid #d98a33;border-radius:4px;background:#F0A24B;color:#fff;cursor:pointer;">新增紀錄</button></div>'
          + '<div class="pj-err" id="ncErr" style="display:none;"></div>';
    }
    return h + '</div>';
}
function faiConfirmCheckHtml() {
    var c = (CUR && CUR.fai_confirm) || {}, n = ((CUR && CUR.notices) || []).length;
    if (!c.passed) return '';
    if (c.need) {
        return '<div style="border:2px solid #DD5138;background:#FCE4E4;color:#A32E1A;border-radius:6px;padding:8px 12px;margin-bottom:10px;">'
             + '<b>還缺客戶告知紀錄</b>（負責單位：' + esc(((CUR.missing_owners || {}).notice) || '未設定') + '）。沒有紀錄不能結案；'
             + '請到「執行規劃表 → 首件檢驗」登錄。</div>';
    }
    return '<p class="pj-hint" style="color:#2F6B46;">✓ 客戶告知紀錄 ' + n + ' 筆。</p>';
}
function pjxNoticeApply(r) {
    CUR.notices = r.notices || [];
    CUR.fai_confirm = r.fai_confirm || CUR.fai_confirm;
    var dirty = PLAN_DIRTY;
    planSyncToCur();
    if (planLocked(CUR)) drawPlanLocked(CUR); else drawPlanEditor(CUR);
    pjxPlanExtra(CUR);
    renderCheck(CUR);
    PLAN_DIRTY = dirty;
    pjMsg(r.message, { ok: true });
}
$(document).on('click', '#btnNcAdd', function () {
    var d = { project_id: CUR.project.project_id, notice_date: $('#ncDate').val(), method: $('#ncMethod').val(),
              customer_person: $('#ncPerson').val(), note: $('#ncNote').val() };
    if (!d.notice_date || !d.method) { $('#ncErr').show().text('確認日期與方式都要填'); return; }
    if (d.notice_date > META.today) { $('#ncErr').show().text('確認日期不可以是未來'); return; }
    api('notice_save', d, 'POST').done(pjxNoticeApply);
});
$(document).on('click', '[data-ntdel]', function () {
    if (!confirm('刪除這筆客戶告知紀錄？')) return;
    api('notice_del', { project_id: CUR.project.project_id, notice_id: num($(this).data('ntdel')) }, 'POST').done(pjxNoticeApply);
});

/* ══ 基本資料：出貨後彙整＋事前審查 ══ */
function pjxRetroHtml(res) {
    var p = res.project, h = '';
    if (num(p.is_retro)) {
        h += '<div class="pjx-retro"><b>出貨後彙整</b>　彙整日期：' + dispDate(p.retro_date)
           + '<span class="pj-hint">　標記人：' + esc(p.retro_by_name || '') + '（實際標記時間 ' + esc(pjxDT(p.retro_at)) + '）</span>';
        if (p.approve_input_at) {
            h += '<div class="pj-hint">核准日 ' + dispDate(p.approved_date) + '　' + pjxLate(p.approve_input_at, p.approve_input_by) + '</div>';
        } else if (p.approved_date) {
            h += '<div class="pj-hint">核准日 ' + dispDate(p.approved_date) + '　專案建立於 ' + esc(pjxDT(p.created_at)) + '</div>';
        }
        var del = res.retro_deleted || [], lab = { task: '任務', goal: '目標', attach: '附件', notice: '告知紀錄' };
        if (del.length) {
            h += '<div class="pj-hint" style="margin-top:4px;">已刪除：';
            $.each(del, function (i, d) {
                h += '<div>［' + (lab[d.item_type] || d.item_type) + '］' + esc(d.item_name) + '　' + esc(d.deleted_by) + ' ' + esc(pjxDT(d.deleted_at)) + '</div>';
            });
            h += '</div>';
        }
        return h + '</div>';
    }
    if (res.first_ship_date && String(p.created_at || '').substring(0, 10) > res.first_ship_date) {
        h += '<div class="pj-warn" style="margin-bottom:8px;">本專案建立於 ' + dispDate(String(p.created_at).substring(0, 10))
           + '，晚於首次出貨日 ' + dispDate(res.first_ship_date) + '，請確認是否為出貨後彙整。</div>';
    }
    if (res.can_edit) h += '<div style="margin-bottom:8px;"><button id="btnRetroMark">標記為「出貨後彙整」</button></div>';
    return h;
}
function pjxReviewHtml(res) {
    var list = res.pre_reviews || [];
    var h = '<div class="sec"><h5>事前審查</h5>';
    if (!list.length) return h + '<div class="pj-hint">沒有綁定訂單。</div></div>';
    var cp = res.can_process_opts || {}, fx = res.fixture_opts || {};
    $.each(list, function (i, r) {
        var q = r.quote || {};
        var opt = '<option value="0">（' + (r.order_quote_no ? '依訂單綁定 ' + esc(r.order_quote_no) : '未指定') + '）</option>';
        $.each(r.quote_candidates || [], function (j, c) {
            opt += '<option value="' + c.quote_id + '"' + (num(r.quote_id) === num(c.quote_id) ? ' selected' : '') + '>'
                 + esc(c.quote_no) + '　' + dispDate(c.quote_date) + '</option>';
        });
        var v = function (x) { return x ? esc(x) : pjxNone(); };
        h += '<div data-rv="' + num(r.order_id) + '" style="margin-bottom:10px;">'
          + '<div class="pj-hint">訂單 ' + esc(r.Order_oo || '') + '　料號 ' + esc(r.part_no || '') + '</div>'
          + '<table class="sub-tbl"><thead><tr><th style="width:80px;">審查</th><th>內容</th></tr></thead><tbody>'
          + '<tr><td>報價審查</td><td>日期：' + (q.review_date ? dispDate(q.review_date) : pjxNone())
          + '　報價單：' + (q.quote_no ? esc(q.quote_no) : pjxNone())
          + '　可否加工：' + v(cp[q.can_process]) + '　治具：' + v(fx[q.fixture_type])
          + '　審查人：' + v(q.reviewer_name) + '</td></tr>'
          + '<tr><td>訂單審查</td><td>接單日：' + (r.Order_date ? dispDate(r.Order_date) : pjxNone())
          + '　圖面版次：' + v(r.drawing_rev) + '　數量：' + v(r.Qty)
          + '　交期：' + (r.Delivery_date ? dispDate(r.Delivery_date) : pjxNone()) + '</td></tr></tbody></table>';
        if (res.can_edit) {
            h += '<div style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;margin-top:4px;">'
              + '<div><label>採用的報價單</label><select class="rv-q" data-eg-skip="1">' + opt + '</select></div>'
              + '<div><label>接單時圖面版次</label><input type="text" class="rv-rev" data-eg-skip="1" maxlength="40" value="' + esc(r.drawing_rev || '') + '"></div>'
              + '<button class="rv-save">儲存</button>'
              + '<span class="pj-hint">可否加工、治具、審查人請在報價單上填寫。</span></div>';
        }
        if (r.review_at) {
            h += '<div class="pj-hint">' + (num(res.project.is_retro) ? pjxLate(r.review_at, r.review_by)
                 : '最後登錄：' + esc(r.review_by || '') + ' ' + esc(pjxDT(r.review_at))) + '</div>';
        }
        h += '</div>';
    });
    return h + '</div>';
}
var _pjxRenderBase = renderBase;
renderBase = function (res) {
    _pjxRenderBase(res);
    if (!num(res.project.project_id)) return;
    $('#paneBase').prepend(pjxRetroHtml(res)).append(pjxReviewHtml(res));
};
$(document).on('click', '#btnRetroMark', function () {
    if (!confirm('標記為「出貨後彙整」？\n\n標記後無法取消。列印的表單會顯示彙整日期。')) return;
    api('retro_mark', { project_id: CUR.project.project_id }, 'POST').done(function () {
        openProject(num(CUR.project.project_id)); loadList();
    });
});
$(document).on('click', '#paneBase .rv-save', function () {
    var $b = $(this).closest('[data-rv]');
    api('review_save', { project_id: CUR.project.project_id, order_id: num($b.data('rv')),
                         quote_id: $b.find('.rv-q').val(), drawing_rev: $b.find('.rv-rev').val() }, 'POST')
        .done(function (r) {
            CUR.pre_reviews = r.pre_reviews;
            $('#paneBase .rv-save').closest('.sec').replaceWith(pjxReviewHtml(CUR));
            pjMsg(r.message, { ok: true });
        });
});

/* ══ 執行規劃表下方：各步驟的紀錄狀態 ══ */
function pjxAfterFai(res, kinds) {
    var map = res.docs_after_fai || {}, hit = [];
    $.each({ doc_pfmea: 'pfmea', doc_sop: 'sop', doc_sip: 'sip' }, function (ak, k) {
        if ($.inArray(ak, kinds) < 0) return;
        var d = null;
        $.each(map[k] || {}, function (pk, v) { if (!d || v < d) d = v; });
        if (d) hit.push(k.toUpperCase() + ' 建檔 ' + dispDate(d));
    });
    return hit;
}
function pjxRecordHtml(res) {
    var tasks = res.tasks || [];
    if (!tasks.length) return '';
    var cnt = res.attach_counts || {}, retro = num(res.project.is_retro);
    var h = '<div class="sec" id="prjxRecBox"><h5>紀錄狀態</h5><table class="sub-tbl"><thead><tr><th>步驟</th>'
          + '<th style="width:40%;">佐證</th>' + (retro ? '<th style="width:240px;">輸入紀錄</th>' : '') + '</tr></thead><tbody>';
    $.each(tasks, function (i, t) {
        var ev = parseEvidence(t.evidence_json), n = num(cnt[t.task_id]), s = [];
        $.each(ev, function (j, e) { s.push(esc(dispDate(e.date) + '　' + String(e.label || '').replace(/<[^>]*>/g, ''))); });
        if (n) s.push('附件 ' + n + ' 份');
        var late = pjxAfterFai(res, autoKindsOf(t));
        h += '<tr><td class="l">' + esc(t.task_name) + '</td><td class="l">' + (s.length ? s.join('<br>') : pjxNone())
          + (late.length ? '<br><span class="pjx-after">首件後建立</span> <span class="pj-hint">' + esc(late.join('、')) + '</span>' : '')
          + '</td>' + (retro ? '<td class="l">' + pjxLate(t.input_at || t.reported_at, t.input_by || t.reported_by_name) + '</td>' : '') + '</tr>';
    });
    return h + '</tbody></table></div>';
}
function pjxPlanExtra(res) {
    $('#prjxRecBox').remove();
    if (num(res.project.project_id)) $('#panePlan').append(pjxRecordHtml(res));
}
var _pjxRenderPlan = renderPlan;
renderPlan = function (res) { _pjxRenderPlan(res); pjxPlanExtra(res); };
/* ══ 清單：彙整標記＋半年案數 ══ */
var PJX_QUOTA = null;
function pjxQuotaBar() {
    var q = PJX_QUOTA, $b = $('#quotaBar');
    if (!$b.length) { $b = $('<div id="quotaBar" style="margin:4px 0 8px;"></div>'); $('#tagFilterBar').before($b); }
    if (!q || !q.active) { $b.empty(); return; }
    var h = '<span class="pj-hint">' + esc(q.label) + '專案：</span>';
    $.each(q.rows || [], function (i, r) {
        h += '<span class="' + (num(r.count) ? 'pj-ok-badge' : 'pj-miss-badge') + '" style="margin-right:6px;" title="'
           + esc((r.projects || []).join('、')) + '">' + esc(r.name) + ' ' + num(r.count) + ' 案</span>';
    });
    $b.html(h);
}
loadList = function () {
    $('#listBody').html('<tr><td colspan="14" style="padding:18px;color:#8a6d45;">載入中…</td></tr>');
    api('list', listQuery()).done(function (res) { LIST = res.rows || []; PJX_QUOTA = res.quota; renderList(); pjxQuotaBar(); });
};
var _pjxRenderList = renderList;
renderList = function () {
    _pjxRenderList();
    $.each(LIST, function (i, r) {
        if (!num(r.is_retro)) return;
        $('#listBody tr.pj-row[data-pid="' + r.project_id + '"] td').eq(2)
            .append('<br><span class="pjx-late">出貨後彙整</span> <span class="pj-hint">' + dispDate(r.retro_date) + '</span>');
    });
};

/* ══ 模組設定：半年專案提醒、缺件負責部門、兩份範本 ══ */
var SEED_KEY = '', SEED_BUF = { '': { rows: [], custom: false }, 'short': { rows: [], custom: false } };
function pjxSeedStash() {
    seedSyncFromDom();
    SEED_BUF[SEED_KEY] = { rows: SEED_TPL, custom: SEED_CUSTOM };
}
/** 儲存設定時取某一份範本（目前畫面上的那份以畫面為準） */
function pjxSeedFor(key) {
    pjxSeedStash();
    var out = [];
    $.each(SEED_BUF[key].rows || [], function (i, g) {
        if (!g.goal) return;
        var ts = $.grep(g.tasks || [], function (t) { return !!t.name; });
        if (ts.length) out.push({ goal: g.goal, dept_id: num(g.dept_id), tasks: ts });
    });
    return out;
}
$(document).on('change', '#setSeedKey', function () {
    pjxSeedStash();
    SEED_KEY = String($(this).val() || '');
    SEED_TPL = SEED_BUF[SEED_KEY].rows || [];
    SEED_CUSTOM = !!SEED_BUF[SEED_KEY].custom;
    renderSeedTpl();
});
function pjxLoadSetting(res) {
    var s = res.setting || {};
    SEED_KEY = ''; $('#setSeedKey').val('');
    SEED_BUF = { '': { rows: res.seed_template || [], custom: !!num(res.seed_is_custom) },
                 'short': { rows: res.seed_template_short || [], custom: !!num(res.seed_short_is_custom) } };
    $('#setQuotaOn').prop('checked', String(s.quota_enabled) === '1');
    $('#setQuotaMonth').val(s.quota_start_month);
    $('#setQuotaDay').val(s.quota_start_day);
    $('#setQuotaRepeat').val(s.quota_repeat_days);

    var users = String(s.quota_notify_users || '').split(',').map(num), uh = '';
    $.each(META.people || [], function (i, x) {
        uh += '<option value="' + x.id + '"' + ($.inArray(num(x.id), users) >= 0 ? ' selected' : '') + '>' + esc(peopleLabel(x)) + '</option>';
    });
    $('#setQuotaUserAdd').html('<option value="">（選擇人員加入）</option>' + uh.replace(/ selected/g, ''));
    pjxQuotaUsers($.grep(users, function (u) { return u > 0; }));

    var procs = String(s.quota_processes || '').split(','), ph = '';
    $.each(res.quota_process_options || [], function (i, n) {
        ph += '<span class="pj-tag' + ($.inArray(n, procs) >= 0 ? ' on' : '') + '" data-qproc="' + esc(n) + '">' + esc(n) + '</span>';
    });
    $('#setQuotaProcs').html(ph);

    var own = {};
    try { own = JSON.parse(s.missing_owner_depts || '{}') || {}; } catch (e) { own = {}; }
    var mh = '';
    $.each(res.missing_keys || {}, function (k, label) {
        var o = '<option value="0">（未設定）</option>';
        $.each(META.depts || [], function (i, d) { o += '<option value="' + d.id + '"' + (num(own[k]) === num(d.id) ? ' selected' : '') + '>' + esc(d.name) + '</option>'; });
        mh += '<div><label>' + esc(label) + '</label><select class="set-miss" data-miss="' + k + '" data-eg-skip="1">' + o + '</select></div>';
    });
    $('#setMissBox').html(mh);
}
var PJX_QUOTA_USERS = [];
function pjxQuotaUsers(ids) {
    PJX_QUOTA_USERS = ids;
    var h = '';
    $.each(ids, function (i, id) {
        var p = $.grep(META.people || [], function (x) { return num(x.id) === id; })[0];
        h += '<span class="pj-tag on" data-quser="' + id + '" title="點一下移除">' + esc(p ? peopleLabel(p) : '#' + id) + ' ✕</span>';
    });
    $('#setQuotaUsers').html(h || '<span class="pj-hint">未指定（發給專案負責人順序的第一位）</span>');
}
$(document).on('change', '#setQuotaUserAdd', function () {
    var v = num($(this).val());
    if (v && $.inArray(v, PJX_QUOTA_USERS) < 0) pjxQuotaUsers(PJX_QUOTA_USERS.concat([v]));
    $(this).val('');
});
$(document).on('click', '#setQuotaUsers [data-quser]', function () {
    var id = num($(this).data('quser'));
    pjxQuotaUsers($.grep(PJX_QUOTA_USERS, function (x) { return x !== id; }));
});
$(document).on('click', '#setQuotaProcs [data-qproc]', function () { $(this).toggleClass('on'); });
function pjxSettingPayload() {
    var own = {};
    $('#setMissBox .set-miss').each(function () { if (num($(this).val())) own[$(this).data('miss')] = num($(this).val()); });
    return {
        quota_enabled: $('#setQuotaOn').is(':checked') ? '1' : '0',
        quota_start_month: $('#setQuotaMonth').val(), quota_start_day: $('#setQuotaDay').val(),
        quota_repeat_days: $('#setQuotaRepeat').val(), quota_notify_users: PJX_QUOTA_USERS.join(','),
        quota_processes: $('#setQuotaProcs .pj-tag.on').map(function () { return String($(this).data('qproc')); }).get().join(','),
        missing_owner_depts: JSON.stringify(own),
        seed_template: JSON.stringify(pjxSeedFor('')), seed_template_short: JSON.stringify(pjxSeedFor('short'))
    };
}
