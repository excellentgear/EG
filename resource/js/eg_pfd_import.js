/**
 * 「從製程流程帶入」跳窗（PFMEA 與管制計畫共用）。需要 jQuery。
 * EGPfd.open({ processNos:[..] 或 partDId/partNo/customer, onApply:function(chain){} })
 * chain = [{process_no, process_name, source, steps:[{op, station, step, attrs}]}]，只含有勾選的製程。
 * OP 編號一律以整條鏈計算，取消勾選不會讓其他站重新編號（PFMEA 與 CP 才對得起來）。
 */
window.EGPfd = (function ($) {
    'use strict';
    var API = '../../src/store/ProcessFlow_API.php';
    var SETUP = '../QA/process_flow.php';
    var chain = [], cb = null;

    function esc(s) { return $('<div>').text(s == null ? '' : String(s)).html().replace(/"/g, '&quot;'); }

    function ensureDom() {
        if ($('#egPfdMask').length) return;
        $('body').append(
            '<div id="egPfdMask" style="display:none;position:fixed;left:0;top:0;right:0;bottom:0;background:rgba(60,40,20,.45);z-index:10500;">' +
            '<div style="background:#fff;border-radius:8px;width:720px;max-width:calc(100% - 30px);margin:40px auto;display:flex;flex-direction:column;max-height:calc(100vh - 80px);">' +
            '<div style="background:#F7E0BD;color:#5b3a1e;font-weight:bold;padding:10px 15px;border-radius:8px 8px 0 0;">從製程流程帶入</div>' +
            '<div id="egPfdBody" style="padding:12px 15px;overflow:auto;font-size:13px;color:#5b3a1e;"></div>' +
            '<div style="padding:9px 15px;border-top:1px solid #e6d5bb;text-align:right;">' +
            '<a href="' + SETUP + '" target="_blank" style="float:left;line-height:30px;color:#b5762a;text-decoration:underline;">開啟製程流程設定</a>' +
            '<button type="button" id="egPfdCancel" style="height:30px;padding:0 14px;border:1px solid #d8c3a0;border-radius:4px;background:#FDF6EC;color:#8A5A2B;">取消</button> ' +
            '<button type="button" id="egPfdOk" style="height:30px;padding:0 14px;border:1px solid #d98a33;border-radius:4px;background:#F0A24B;color:#fff;">帶入</button>' +
            '</div></div></div>');
        $('#egPfdCancel').on('click', close);
        $('#egPfdOk').on('click', function () {
            var picked = chain.filter(function (p, i) { return $('#egPfdBody input[data-i="' + i + '"]').prop('checked'); });
            if (!picked.length) { alert('請至少勾選一個製程'); return; }
            close();
            cb(picked);
        });
    }
    function close() { $('#egPfdMask').hide(); }

    function render(res) {
        chain = res.chain || [];
        if (!chain.length) {
            $('#egPfdBody').html('<div style="padding:10px;">找不到可展開的製程（這個料號查不到製令，或目前沒有任何製程列）。</div>');
            $('#egPfdOk').prop('disabled', true);
            return;
        }
        var h = res.bom ? '<div style="margin-bottom:8px;color:#B5762A;">製程順序取自最近一張製令 <b>' + esc(res.bom) + '</b>（以' + esc(res.match_by) + '比對）</div>' : '';
        var none = 0;
        chain.forEach(function (p, i) {
            var set = p.source !== 'none';
            if (!set) none++;
            h += '<div style="border-bottom:1px solid #F1E6D2;padding:6px 0;">' +
                 '<label style="margin:0;cursor:pointer;"><input type="checkbox" data-i="' + i + '" data-eg-skip ' + (set ? 'checked' : '') + '> <b>' + esc(p.process_name) + '</b></label> ' +
                 '<span style="color:#A8906E;font-size:12px;">' + (p.source === 'sub' ? '小類設定' : (p.source === 'type' ? '沿用大類設定' : '尚未設定站點（勾選只帶製程名稱）')) + '</span>' +
                 '<div style="padding:2px 0 0 22px;font-size:12px;color:#8a6d45;">' +
                 p.steps.map(function (s) {
                     return '<div>' + esc(s.op) + '　' + esc(s.station) +
                            (s.attrs.length ? '　［' + esc(s.attrs.join('/') + (s.note ? '（' + s.note + '）' : '')) + '］' : '') +
                            (s.subs || []).map(function (t, k) { return '<div style="padding-left:52px;">' + (k + 1) + '. ' + esc(t) + '</div>'; }).join('') + '</div>';
                 }).join('') + '</div></div>';
        });
        if (none) h += '<div style="margin-top:8px;color:#8c2d18;">有 ' + none + ' 個製程還沒設定站點，建議先到「製程流程設定」補齊再帶入。</div>';
        $('#egPfdBody').html(h);
        $('#egPfdOk').prop('disabled', false);
    }

    return {
        open: function (opt) {
            ensureDom();
            cb = opt.onApply;
            $('#egPfdBody').html('載入中…');
            $('#egPfdOk').prop('disabled', true);
            $('#egPfdMask').show();
            var q = { action: 'expand' };
            if (opt.processNos) {
                if (!opt.processNos.length) { render({ chain: [] }); return; }
                q.process_nos = opt.processNos.join(',');
            } else {
                q.part_d_id = opt.partDId || 0; q.part_no = opt.partNo || ''; q.customer_name = opt.customer || '';
            }
            $.getJSON(API, q)
             .done(function (res) { if (res.success) render(res); else $('#egPfdBody').text(res.message || '載入失敗'); })
             .fail(function (x) { $('#egPfdBody').text((x.responseJSON && x.responseJSON.message) || ('載入失敗（HTTP ' + x.status + '）')); });
        }
    };
})(window.jQuery);
