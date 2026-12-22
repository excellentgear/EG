/* 申請採購 —— 前端（views/pages/purchase_request.php 專用）
 * 資料一律走 src/store/Purchase_API.php；金額、統計、匯出都由後端算全量，前端只負責顯示。
 */
(function () {
'use strict';

var API = '../../src/store/Purchase_API.php';
var META = null, PHASE = 'active', TAB = 'mine', PAGE = 1, PS = 10, MPAGE = 1, MPS = 20;
var CUR = null;                 // 目前開啟的單據
var EDIT = { id: 0, items: [], atts: [], tempAtts: [] };
var ITEMEDIT = { id: 0, specs: [], attrs: [], tags: [] };
var DELID = 0;
var FULL = false;               // 申請單版型：true=採購版（多找採購品/標題/預估單價/到貨處理/附件分類）
var ATT_TYPE = 'other';         // 附件類別（精簡版一律 other，採購版由標籤點選）
var REQUD = [], UD = { target: null };   // 使用部門（單頭）／選擇中的暫存
var REQPP = null;               // 單頭用途歸屬 {type, order_id, bom, d_id, note, label}
var PP = { target: null, cur: null };   // 用途選擇 modal 的當下狀態（target='req' 或某個 <tr>）

/* ── 共用小工具 ─────────────────────────────── */
function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
    return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
/** 小數尾 0 省略：3.50→3.5、3.00→3 */
function nz(v) { if (v === null || v === '' || v === undefined) return ''; var n = parseFloat(v);
    if (isNaN(n)) return ''; return String(parseFloat(n.toFixed(4))); }
// 金額：null＝角色沒有「看得到金額」權限，後端已挖掉，顯示遮蔽符號而不是 0
function money(v) {
    if (v === null || v === undefined) return '＊＊＊';
    var n = parseFloat(v || 0); return n.toLocaleString('zh-TW', { minimumFractionDigits: 0, maximumFractionDigits: 2 });
}
function api(action, data, method) {
    var opt = { url: API, dataType: 'json' };
    if (method === 'POST') { opt.type = 'POST'; opt.data = $.extend({ action: action }, data || {}); }
    else { opt.type = 'GET'; opt.data = $.extend({ action: action }, data || {}); }
    return $.ajax(opt).then(function (r) {
        if (!r || !r.ok) return $.Deferred().reject(r && r.error ? r.error : '未知錯誤');
        return r;
    }, function (xhr) {
        var msg = '連線失敗';
        try { var j = JSON.parse(xhr.responseText); if (j.error) msg = j.error; } catch (e) {}
        return $.Deferred().reject(msg);
    });
}
function fail(msg) { alert('操作失敗：' + msg); }
window.closeMask = function (id) { $('#' + id).removeClass('show'); };
function openMask(id) { $('#' + id).addClass('show'); }
function apprLvName(l) { return { S1: '主管簽核', S2: '最高主管簽核', L1: '詢價後最高主管簽核', L2: '詢價後最高主管簽核' }[l] || l; }
function pill(st) { return '<span class="pill ' + esc(st) + '">' + esc((META.statuses || {})[st] || st) + '</span>'; }
function unitLabel(uid) { var u = (META.units || []).filter(function (x) { return String(x.unit_id) === String(uid); })[0];
    return u ? (u.unit_symbol || u.unit_name) : ''; }
function locName(lid) { var l = (META.locations || []).filter(function (x) { return String(x.location_id) === String(lid); })[0];
    return l ? l.location_code : ''; }
function optList(arr, valKey, txtKey, sel, blank) {
    var h = blank ? '<option value="">' + esc(blank) + '</option>' : '';
    (arr || []).forEach(function (o) {
        h += '<option value="' + esc(o[valKey]) + '"' + (String(o[valKey]) === String(sel) ? ' selected' : '') + '>' +
             esc(o[txtKey]) + '</option>';
    });
    return h;
}

/* ── UI 規範：雙擊清空 / 聚焦全選 / Enter 跳下一欄 / 表格上下鍵 ── */
function bindInputUX() {
    var $doc = $(document);
    // 聚焦已有資料的欄位自動全選
    $doc.on('focus', 'input[type=text],input[type=number],input[type=date]', function () {
        var el = this;
        if (el.value) { try { el.select(); } catch (e) {} }
    });
    // 有值雙擊清空（篩選欄同時解除該欄篩選＝重查）
    $doc.on('dblclick', 'input[type=text],input[type=number],input[type=date],select', function () {
        var $t = $(this);
        if ($t.is('select')) { if (!$t.val()) return; $t.val(''); } else { if (!this.value) return; this.value = ''; }
        if ($t.closest('.pq-toolbar').length) { $t.trigger('change'); reload(); }
    });
    // Enter 跳下一欄；最後一欄 Enter＝送出（textarea 內 Enter 仍為換行）
    $doc.on('keydown', 'input,select', function (e) {
        if (e.key !== 'Enter') return;
        var $mask = $(this).closest('.pq-mask');
        var scope = $mask.length ? $mask : $('#view-list,#view-master');
        var $f = scope.find('input:visible:not([type=file]),select:visible').filter(':enabled');
        var i = $f.index(this);
        e.preventDefault();
        if (i > -1 && i < $f.length - 1) { $f.eq(i + 1).focus(); }
        else {
            var $go = $mask.length ? $mask.find('.m-foot .warm') : $('#btnSearch');
            if ($go.length) $go.first().click();
        }
    });
    // 多列輸入表格：↑↓ 切換上下列同欄
    $doc.on('keydown', 'table.pq-table tbody input,table.pq-table tbody select', function (e) {
        if (e.key !== 'ArrowUp' && e.key !== 'ArrowDown') return;
        var $td = $(this).closest('td'), $tr = $td.closest('tr');
        var col = $tr.children('td').index($td);
        var $next = e.key === 'ArrowDown' ? $tr.next('tr') : $tr.prev('tr');
        if (!$next.length) return;
        var $tgt = $next.children('td').eq(col).find('input,select').first();
        if (!$tgt.length) return;
        e.preventDefault(); $tgt.focus();
    });
}

/* ── 啟動 ─────────────────────────────────── */
$(function () {
    bindInputUX();
    api('meta').done(function (r) {
        META = r;
        $('#printHead').text(r.print_header || '');
        var stOpts = '';
        $.each(r.statuses, function (k, v) { stOpts += '<option value="' + esc(k) + '">' + esc(v) + '</option>'; });
        $('#fStatus').append(stOpts);
        $('#fPay,#fStatus').val('');
        $('#mCat,#pkCat,#bdFCat,#itCat,#amCat').html(optList(r.categories, 'category_id', 'category_name', '', '全部類別'));
        $('#itCat,#amCat,#bdCat').html(optList(r.categories, 'category_id', 'category_name', '', ''));
        // 品項歸類的「用途類別」選單，以及採購品清單的篩選（類別之外多一組用途類別）
        var po = '', pf = '<optgroup label="用途類別">';
        $.each(r.purpose_types, function (k, v) { po += '<option value="' + esc(k) + '">' + esc(v) + '</option>'; pf += '<option value="P:' + esc(k) + '">' + esc(v) + '</option>'; });
        $('#itPurp').html('<option value="">— 請選擇 —</option>' + po);
        $('#mCat').append(pf + '</optgroup>');
        $('#mTag,#pkTag,#bdFTag').html(optList(r.tags, 'tag_id', 'tag_name', '', '全部標籤'));
        $('#itUnit,#spUnit,#bdUnit').html(optList(r.units, 'unit_id', 'unit_name', '', '（未指定）'));
        $('#spLoc,#bdLoc').html(optList(r.locations, 'location_id', 'location_code', '', '（未指定）'));
        var taxOpts = ''; $.each(r.tax_types, function (k, v) { taxOpts += '<option value="' + esc(k) + '">' + esc(v) + '</option>'; });
        $('#qTax').html(taxOpts);
        $('#rWho').val(r.me.name + (r.me.dept_name ? '／' + r.me.dept_name : ''));
        applyFormMode();
        if (r.perms.canAdmin) {
            $('#cfgL1').val(r.thresholds.l1); $('#cfgL2').val(r.thresholds.l2);
            $('#cfgTopMode').val(r.top_mode || 'threshold');
            $('#cfgSupMode').val(r.sup_mode || 'any'); $('#cfgSupLv').val(r.sup_level_max || 3);
            $('#cfgSupLvWrap').toggle($('#cfgSupMode').val() === 'level');
            $('#cfgNas').val(r.attach_nas_raw || r.attach_nas_dir || '');
            renderNasState(r);
            $('#cfgPayM').val((r.pay_methods || []).join('\n')); $('#cfgInvM').val((r.invoice_methods || []).join('\n'));
            $('#cfgPh').val(r.print_header || ''); $('#cfgPf').val(r.print_footer || '');
            CFG_AS = { docs: r.as_docs || [], id: r.as_doc_id || 0 };
            $('#cfgAsLabel').text(r.as_doc ? r.as_doc.doc_no + '（' + r.as_doc.doc_name + '）' : '尚未綁定');
            var ah = '', cur = r.auto_approve_types || [];
            $.each(r.purpose_names, function (k, v) {
                if (!r.purpose_types[k] && cur.indexOf(k) < 0) return;   // 已停用且沒勾的不必列
                ah +='<label style="display:inline-flex;align-items:center;gap:4px;margin:0 14px 6px 0;font-weight:normal;cursor:pointer;">'
                    + '<input type="checkbox" class="cfgAutoType" value="' + esc(k) + '" style="width:auto;margin:0;"'
                    + (cur.indexOf(k) > -1 ? ' checked' : '') + '> ' + esc(v) + '</label>';
            });
            $('#cfgAutoTypes').html(ah);
            var rl = '', sel = (r.recv_loc_ids || []).map(String);
            (r.locations || []).forEach(function (l) {
                rl += '<label class="cfgLocRow" data-code="' + esc(String(l.location_code).toLowerCase()) + '" style="display:inline-flex;align-items:center;gap:4px;margin:0 12px 4px 0;font-weight:normal;cursor:pointer;">' +
                      '<input type="checkbox" class="cfgRecvLoc" value="' + l.location_id + '" style="width:auto;margin:0;"' + (sel.indexOf(String(l.location_id)) > -1 ? ' checked' : '') + '> ' + esc(l.location_code) + '</label>';
            });
            $('#cfgRecvLocs').html(rl);
            countRecvLoc();
        }
        bindAll();
        reload(); loadBadges();
        // 通知深連結：?tab=sign|buy|mine&req=單據ID → 切到該分頁並顯示這張單
        var qp = new URLSearchParams(location.search), dlTab = qp.get('tab'), dlReq = parseInt(qp.get('req'), 10) || 0;
        if (dlTab && $('.pq-tab[data-tab="' + dlTab + '"]').length) $('.pq-tab[data-tab="' + dlTab + '"]').trigger('click');
        if (dlReq) openDetail(dlReq);
    }).fail(function (m) { $('#listBody').html('<tr><td colspan="11" class="pq-empty">' + esc(m) + '</td></tr>'); });
});

function countRecvLoc() {
    var n = $('.cfgRecvLoc:checked').length;
    $('#cfgRecvLocCnt').text(n ? '已勾選 ' + n + ' 個儲位' : '未勾選＝不限（所有儲位都可選）');
}
$(document).on('change', '.cfgRecvLoc', countRecvLoc);
$(document).on('input', '#cfgRecvLocKw', function () {
    var kw = $.trim($(this).val()).toLowerCase().split(/\s+/).filter(Boolean);
    $('.cfgLocRow').each(function () {
        var c = $(this).data('code') || '', ok = kw.every(function (k) { return String(c).indexOf(k) > -1; });
        $(this).toggle(ok || $(this).find('input').is(':checked'));
    });
});
/* 附件路徑目前的實際狀態：填錯路徑最怕的是「存下去沒事、等有人上傳才爆」，
   所以直接把實際生效路徑與可否寫入攤在設定頁上。 */
function renderNasState(r) {
    if (!$('#cfgNasState').length) return;
    var eff = r.attach_nas_dir || '';
    var h = '目前實際使用：<code>' + esc(eff) + '</code>';
    if (!r.attach_nas_raw) {
        h += '<br><span style="color:#DD5138;"><b>你還沒設定過</b>，現在用的是系統預設值——附件會寫到上面這個位置。</span>';
    }
    if (!r.attach_nas_exists) {
        h += '<br><span style="color:#DD5138;"><b>這個資料夾現在讀不到</b>（不存在、或執行網站的帳號沒有存取權）。上傳附件會失敗。</span>';
    } else if (!r.attach_nas_writable) {
        h += '<br><span style="color:#DD5138;"><b>資料夾存在但不可寫入</b>，上傳附件會失敗。</span>';
    } else {
        h += '　<span style="color:#2e7d32;">✔ 讀寫正常</span>';
    }
    $('#cfgNasState').html(h);
}

/* 申請單兩種版型（角色 purchase_form_full 或採購作業以上＝採購版）：
   一般使用者的版本只留「買什麼、為了什麼」，其餘欄位隱藏並由採購後續補。 */
function applyFormMode() {
    FULL = !!(META && META.perms && META.perms.canFormFull);
    $('.pq-full-only').toggle(FULL);
    ATT_TYPE = FULL ? ($('#attTagWrap .att-tag.on').data('v') || 'other') : 'other';
    $('#reqItemSecTitle').text(FULL ? '要買什麼（可綁採購料號、填預估單價與到貨處理）'
                                    : '要買什麼（只填品名、數量就好；價格與入庫方式由採購接手）');
    var th = '<th style="width:17%;">品名</th><th style="width:12%;">規格</th><th style="width:7%;">數量</th>' +
             '<th style="width:6%;">單位</th>';
    if (FULL) th += '<th style="width:10%;">預估單價</th><th style="width:11%;">到貨處理</th>';
    th += '<th style="width:12%;">指定廠商</th><th style="width:12%;">用途</th><th style="width:9%;">使用部門</th><th style="width:4%;">急</th><th style="width:18%;">備註</th><th style="width:3%;"></th>';
    $('#reqItemHead').html(th);
}

function bindAll() {
    $('#tabs').on('click', '.pq-tab', function () {
        $('.pq-tab').removeClass('on'); $(this).addClass('on');
        TAB = $(this).data('tab'); PAGE = 1; PHASE = 'active';
        $('#view-list').toggle(['mine', 'buy', 'sign', 'unpaid', 'all'].indexOf(TAB) > -1);
        $('#view-master').toggle(TAB === 'master');
        $('#view-setting').toggle(TAB === 'setting');
        if (TAB === 'master') loadItems();
        else if (TAB === 'setting') { if ($('#roleList').length) loadRoles(); }
        else reload();
    });
    $('#btnSearch').on('click', function () { PAGE = 1; reload(); });
    // 進行中／已完成卡片＋「顯示已完成」勾選（我的申請、待我簽核、全部單據）
    $('#phaseBar').on('click', '.pq-card', function () {
        var p = $(this).data('phase');
        PHASE = (PHASE === p) ? (p === 'done' ? 'active' : PHASE) : p; PAGE = 1; reload();
    });
    $('#chkDone').on('change', function () { PHASE = this.checked ? 'all' : 'active'; PAGE = 1; reload(); });
    $('#pageSize').on('change', function () { PS = parseInt(this.value, 10) || 10; PAGE = 1; reload(); });
    $('#btnCsv').on('click', exportCsv);
    $('#btnRoleHelp').on('click', function () { openMask('mRole'); loadRoleHelp(); });
    $('#btnNew').on('click', function () { openReq(0); });
    $('#btnSaveReq').on('click', saveReq);
    $('#pkGo').on('click', searchSpecs);
    $('#pkFree').on('click', function () { addItemRow(null); });
    $('#btnAddRow').on('click', function () { addItemRow(null); });
    // 單頭急件＝一次勾滿／清空所有品項，之後仍可逐項微調
    $('#rUrgent').on('change', function () {
        $('#reqItemBody .i-urg').prop('checked', $(this).prop('checked'));
    });
    // 逐項改動時同步單頭勾選狀態（全部勾滿才算整張單急件）
    $(document).on('change', '#reqItemBody .i-urg', function () {
        var $all = $('#reqItemBody .i-urg');
        $('#rUrgent').prop('checked', $all.length > 0 && $all.length === $all.filter(':checked').length);
    });
    // 附件類別改成標籤點選（採購版才顯示；精簡版一律 other）
    $('#attTagWrap').on('click', '.att-tag', function () {
        $('#attTagWrap .att-tag').removeClass('on'); $(this).addClass('on');
        ATT_TYPE = $(this).data('v') || 'other';
    });
    $('#attUp').on('click', uploadAtt);
    $('#btnSaveQuote').on('click', saveQuote);
    $('#btnSaveRecv').on('click', saveRecv);
    // 綁定採購料號：查既有 / 建新的（詳細理由見 openBind 上方註解）
    $(document).on('click', '.bind-spec', function () { openBind($(this).data('id')); });
    $(document).on('click', '.bind-hint', function () { openBind($(this).data('id')); });
    $(document).on('click', '.bind-quick', function () { openBind($(this).data('id'), true); });
    // 清單上的品名 #標籤：點一下就以該品名篩選
    $(document).on('click', '.kw-tag', function () { $('#fKw').val($(this).data('kw')); PAGE = 1; reload(); });
    $('#bdTabs').on('click', '.pq-tab', function () { bdTab($(this).data('bd')); });
    $('#bdFGo').on('click', bdSearch);
    var bdT = null;
    $('#bdFKw').on('input', function () { clearTimeout(bdT); bdT = setTimeout(bdSearch, 300); });
    $('#bdFCat,#bdFTag').on('change', bdSearch);
    // 雙擊清空篩選欄＝同時解除該欄篩選（共用清空handler跑在後面，所以延一個 tick 再查）
    $('#bdFKw,#bdFCat,#bdFTag').on('dblclick', function () { setTimeout(bdSearch, 0); });
    $('#bdCat').on('change', function () { BIND.codeTouched = false; bdCatChanged(); });
    $('input[name=bdItemMode]').on('change', bdItemChanged);
    $('#bdItemSel').on('change', function () { BIND.codeTouched = false; bdItemChanged(); });
    $('#bdCodeAuto').on('click', function () { BIND.codeTouched = false; bdCodeSuggest(); });
    $('#bdSpecCode').on('input', function () { BIND.codeTouched = true; });
    $('#bdSpecText').on('input', function () { BIND.textTouched = ($.trim(this.value) !== ''); });
    $(document).on('input change', '.bd-attr', bdCompose);
    $('#bdSave').on('click', bdSaveNew);
    $('#bdClear').on('click', function () {
        if (!confirm('解除這一列的採購料號綁定？（主檔的料號不會被刪除）')) return;
        bdSubmit({ mode: 'clear' }, '已解除綁定');
    });
    // 新品項品名打字即時防重複（同類別同名不可再建一個，否則以後找不到料號）
    var bdDupT = null;
    $('#bdItemName').on('input', function () {
        clearTimeout(bdDupT); var kw = $.trim($(this).val());
        if (kw.length < 1) { $('#bdItemDup').empty(); return; }
        bdDupT = setTimeout(function () {
            api('item_check_dup', { item_name: kw, category_id: $('#bdCat').val() }).done(function (r) {
                if (!r.similar.length) { $('#bdItemDup').empty(); return; }
                var h = '<div class="sug"><i class="fa fa-exclamation-triangle"></i> 已有類似品項，確定不是同一個嗎？<br>';
                r.similar.forEach(function (s) {
                    h += '<a href="javascript:;" class="bd-dup-pick" data-id="' + s.item_id + '">' +
                         esc(s.item_code + ' ' + s.item_name) + '（' + s.category_name + '，' + s.spec_cnt + ' 個料號）</a><br>';
                });
                $('#bdItemDup').html(h + '<span class="hint">同一個品項只要加規格就好，不必重建。</span></div>');
            });
        }, 300);
    });
    $('#bdItemDup').on('click', '.bd-dup-pick', function () {
        $('input[name=bdItemMode][value=exist]').prop('checked', true);
        BIND.codeTouched = false;
        if ($('#bdItemSel option[value="' + $(this).data('id') + '"]').length) {
            $('#bdItemSel').val($(this).data('id')); bdItemChanged();
        } else { bdCatChanged(); }
        $('#bdItemDup').empty();
    });
    $('#btnSaveAcct').on('click', saveAcct);
    $('#btnApprove').on('click', function () { doSign('approved'); });
    $('#btnReject').on('click', function () { doSign('rejected'); });
    $('#btnDoDel').on('click', doDelete);
    $('#mSearch').on('click', function () { MPAGE = 1; loadItems(); });
    $('#mPageSize').on('change', function () { MPS = parseInt(this.value, 10) || 20; MPAGE = 1; loadItems(); });
    $('#btnNewItem').on('click', function () { openItem(0); });
    $('#btnSaveItem').on('click', function () { saveItem(); });
    $('#btnSaveItemNext').on('click', function () { saveItem(true); });
    $('#btnAddSpec').on('click', function () { openSpec(0); });
    $('#btnSaveSpec').on('click', saveSpec);
    $('#btnBrands').on('click', openBrandMgr);
    $('#btnTags').on('click', openTagMgr);
    $('#tgAdd').on('click', addTag);
    $('#btnAttrs').on('click', openAttrMgr);
    $('#amCat').on('change', loadAttrMgr);
    $('#amAdd').on('click', addAttr);
    $('#btnSaveCfg').on('click', saveCfg);
    // 廠商 / 品名即時搜尋
    bindSearch('#qVendor', '#qVendorList', 'search_vendor', function (v) { return v.maker_id + '（' + v.maker_id_no + '）'; },
        function (v) { $('#qVendor').val(v.maker_id).data('vid', v.maker_id_no);
                       if (v.payment_method && !$('#qPayMethod').val()) fillPayMethod(v.payment_method); });
    // 指定廠商（整張單／各品項）：ID 或名稱模糊搜尋、點選才算；手動改字就解除綁定
    bindSearch('#rDVendor', '#rDVendorList', 'search_vendor', function (v) { return v.maker_id + '（' + v.maker_id_no + '）'; },
        function (v) { $('#rDVendor').val(v.maker_id).data('vid', v.maker_id_no); });
    $(document).on('input', '#rDVendor', function () { $(this).data('vid', ''); });
    $(document).on('click', '#rDVendorClr', function () { $('#rDVendor').val('').data('vid', ''); $('#rDVendorList').empty(); });
    var dvT = null;
    $(document).on('input', '.i-dv', function () {
        var $in = $(this), $ls = $in.siblings('.i-dv-list'); $in.data('vid', '');
        clearTimeout(dvT); var kw = $.trim($in.val());
        if (!kw) { $ls.empty(); return; }
        dvT = setTimeout(function () {
            api('search_vendor', { kw: kw }).done(function (r) {
                var rows = r.vendors || [];
                if (!rows.length) { $ls.html('<div class="sug">查無資料</div>'); return; }
                var h = '<div class="sug">';
                rows.forEach(function (v, i) { h += '<a href="javascript:;" class="i-dv-pick" data-i="' + i + '">' + esc(v.maker_id + '（' + v.maker_id_no + '）') + '</a><br>'; });
                $ls.html(h + '</div>').data('rows', rows);
            });
        }, 300);
    });
    $(document).on('click', '.i-dv-pick', function () {
        var $ls = $(this).closest('.i-dv-list'), v = ($ls.data('rows') || [])[$(this).data('i')];
        if (v) { $ls.siblings('.i-dv').val(v.maker_id).data('vid', v.maker_id_no); $ls.empty(); }
    });
    // 到貨：廠商一定要綁定（ID 或名稱模糊搜尋、點選才算）；手動改字就解除綁定，免得畫面寫 A 實際綁著 B
    bindSearch('#rcVendor', '#rcVendorList', 'search_vendor', function (v) { return v.maker_id + '（' + v.maker_id_no + '）'; },
        function (v) { $('#rcVendor').val(v.maker_id).data('vid', v.maker_id_no); syncRcVendor(); });
    $(document).on('input', '#rcVendor', function () { $(this).data('vid', ''); syncRcVendor(); });
    bindSearch('#itVendor', '#itVendorList', 'search_vendor', function (v) { return v.maker_id + '（' + v.maker_id_no + '）'; },
        function (v) { $('#itVendor').val(v.maker_id).data('vid', v.maker_id_no); });
    // 品名打字即時防重複
    var dupT = null;
    $('#itName').on('input', function () {
        clearTimeout(dupT); var kw = $(this).val().trim();
        if (ITEMEDIT.id > 0 || kw.length < 1) { $('#itDup').empty(); return; }
        dupT = setTimeout(function () {
            api('item_check_dup', { item_name: kw, category_id: $('#itCat').val() }).done(function (r) {
                if (!r.similar.length) { $('#itDup').empty(); return; }
                var h = '<div class="sug"><i class="fa fa-exclamation-triangle"></i> 已有類似品項，確定不是同一個嗎？<br>';
                r.similar.forEach(function (s) {
                    h += '<a href="javascript:;" class="dup-pick" data-id="' + s.item_id + '">' +
                         esc(s.item_code + ' ' + s.item_name) + '（' + s.category_name + '，' + s.spec_cnt + ' 個規格）</a><br>';
                });
                $('#itDup').html(h + '<span class="hint">同一個品項只要加規格就好，不必重建。</span></div>');
            });
        }, 300);
    });
    $('#itDup').on('click', '.dup-pick', function () { closeMask('mItem'); openItem($(this).data('id')); });
}

function bindSearch(inputSel, listSel, action, labelFn, pickFn) {
    var t = null;
    $(document).on('input', inputSel, function () {
        clearTimeout(t); var kw = $(this).val().trim();
        if (kw.length < 1) { $(listSel).empty(); return; }
        t = setTimeout(function () {
            api(action, { kw: kw }).done(function (r) {
                var rows = r.vendors || r.users || [];
                if (!rows.length) { $(listSel).html('<div class="sug">查無資料</div>'); return; }
                var h = '<div class="sug">';
                rows.forEach(function (v, i) { h += '<a href="javascript:;" class="pick-one" data-i="' + i + '">' + esc(labelFn(v)) + '</a><br>'; });
                $(listSel).html(h + '</div>').data('rows', rows);
            });
        }, 300);
    });
    $(document).on('click', listSel + ' .pick-one', function () {
        var rows = $(listSel).data('rows') || [];
        pickFn(rows[$(this).data('i')]); $(listSel).empty();
    });
}

/* ── 單據清單 ─────────────────────────────── */
function listParams() {
    return { scope: TAB, status: $('#fStatus').val() || '', pay_status: $('#fPay').val() || '',
             date_from: $('#fFrom').val() || '', date_to: $('#fTo').val() || '',
             kw: $('#fKw').val() || '', page: PAGE, page_size: PS,
             phase: (['mine', 'sign', 'all'].indexOf(TAB) > -1 ? PHASE : '') };
}
function reload() {
    if (['mine', 'buy', 'sign', 'unpaid', 'all'].indexOf(TAB) < 0) return;
    $('#listBody').html('<tr><td colspan="11" class="pq-empty">載入中…</td></tr>');
    api('req_list', listParams()).done(function (r) {
        renderList(r); loadBadges();
    }).fail(function (m) { $('#listBody').html('<tr><td colspan="11" class="pq-empty">' + esc(m) + '</td></tr>'); });
}
// 申請人填的品名當 #標籤（最多顯示 4 個），點了就用該品名篩選
function kwTags(names) {
    var a = String(names || '').split('||').filter(function (n) { return n; });
    if (!a.length) return '';
    var h = '<br>' + a.slice(0, 4).map(function (n) { return '<span class="kw-tag" data-kw="' + esc(n) + '" title="點選以此品名篩選">#' + esc(n) + '</span>'; }).join('');
    return h + (a.length > 4 ? '<span class="hint">＋' + (a.length - 4) + '</span>' : '');
}
function renderPhaseBar(r) {
    var on = ['mine', 'sign', 'all'].indexOf(TAB) > -1 && r.phase_counts;
    $('#phaseBar').toggle(!!on);
    if (!on) return;
    var sg = TAB === 'sign';
    $('#phActive').text(r.phase_counts.active); $('#phDone').text(r.phase_counts.done);
    $('#phActiveL').text(sg ? '待我簽核' : '進行中'); $('#phDoneL').text(sg ? '我簽過的' : '已完成');
    $('#phaseBar .pq-card').removeClass('on').filter('[data-phase="' + (r.phase === 'all' ? '' : r.phase) + '"]').addClass('on');
    $('#chkDone').prop('checked', r.phase !== 'active');
    $('#phHint').text(sg ? '' : '（含已結案／已駁回／已取消，以及已到貨滿 7 天的單）');
}
function renderList(r) {
    renderPhaseBar(r);
    var PURE = !!(META && META.pure_applicant), NC = PURE ? 10 : 12;
    $('.pq-stat').toggle(TAB !== 'mine');   // 我的申請不需要筆數／合計列（分頁列已有「共 N 筆」）
    $('#stCnt').text(r.stats.cnt || 0);
    if (!PURE) $('#stSum').text(money(r.stats.sum_total));
    $('#stUnpaid').text(money(r.stats.sum_unpaid));
    $('#stHint').text(TAB === 'sign' ? '只列出目前輪到您簽核的單' :
                     (TAB === 'buy' ? '簽核中（僅供查看）／待詢價／待下單／待到貨的單' : '統計為所有符合篩選條件的資料，不只本頁'));
    if (!r.rows.length) { $('#listBody').html('<tr><td colspan="' + NC + '" class="pq-empty">沒有符合條件的單據</td></tr>');
        renderPager(r); return; }
    var h = '';
    r.rows.forEach(function (x) {
        var urg = parseInt(x.is_urgent, 10) || parseInt(x.urgent_cnt, 10);
        h += '<tr>' +
            '<td><a href="javascript:;" class="op-detail" data-id="' + x.req_id + '">' + esc(dispNo(x)) + '</a></td>' +
            '<td class="l">' + esc(x.title || '') + (urg ? ' <span class="urg">急</span>' : '') + '</td>' +
            '<td class="l">' + (x.purpose_type
                ? '<span class="hint">' + esc(ppTypeName(x.purpose_type)) + '</span>' +
                  (ppRest(x.purpose_type, x.purpose_label) ? '：' + esc(ppRest(x.purpose_type, x.purpose_label)) : '')
                : '<span class="hint">—</span>') + '</td>' +
            '<td>' + esc(x.requester_name || '') + ((META && META.me && String(x.requester_id) !== String(META.me.id) && String(x.proxy_by_id || '') !== String(META.me.id)) ? ' <span class="hint" style="color:#8A5A2B;">(部門單)</span>' : '') + (x.proxy_by_name ? ' <span class="hint">(' + esc(x.proxy_by_name) + ' 補單)</span>' : '') + '</td><td>' + esc(x.dept_name || '') + '</td>' +
            '<td>' + esc(x.item_cnt) + '</td>' +
            '<td class="l">' + (x.masked_vendor ? '＊＊＊' : esc(x.vendor_name || '')) + '</td>' +
            (PURE ? '' : '<td class="r money">' + (x.masked_amount ? '＊＊＊'
                : (parseFloat(x.grand_total) ? money(x.grand_total) : '—')) + '</td>') +
            '<td>' + pill(x.status) + '</td>' +
            (PURE ? '' : '<td><span class="pill ' + (x.pay_status === 'paid' ? 'paid' : 'unpaid') + '">' +
                (x.pay_status === 'paid' ? '已付' : '未付') + '</span></td>') +
            '<td>' + (parseInt(x.no_doc, 10) === 1
                ? '<button type="button" class="pq-btn op-detail" data-id="' + x.req_id + '" title="ERP 進貨單補登（' + esc(applyDateOf(x)) + '），沒有對應的採購申請單據；點開檢視" style="background:#F0A24B;color:#fff;border-color:#F0A24B;height:24px;padding:0 10px;">無單據</button>'
                : esc(applyDateOf(x)) + backTagHtml(x)) + '</td>' +
            '<td class="no-print"><button class="pq-btn op-detail" data-id="' + x.req_id + '">檢視</button></td></tr>';
    });
    $('#listBody').html(h);
    $('#listFoot').text(META.print_footer || '');
    renderPager(r);
}
function renderPager(r) {
    $('#pgInfo').text('共 ' + (r.total || 0) + ' 筆，第 ' + (r.page || 1) + '/' + (r.pages || 1) + ' 頁');
    var h = '<button ' + (r.page <= 1 ? 'disabled' : '') + ' data-p="' + (r.page - 1) + '">‹</button>';
    var from = Math.max(1, r.page - 2), to = Math.min(r.pages, from + 4);
    for (var i = from; i <= to; i++) h += '<button class="' + (i === r.page ? 'on' : '') + '" data-p="' + i + '">' + i + '</button>';
    h += '<button ' + (r.page >= r.pages ? 'disabled' : '') + ' data-p="' + (r.page + 1) + '">›</button>';
    $('#pgBtns').html(h);
}
$(document).on('click', '#pgBtns button', function () { PAGE = parseInt($(this).data('p'), 10) || 1; reload(); });
$(document).on('click', '.op-detail', function () { openDetail($(this).data('id')); });

function loadBadges() {
    api('req_badges').done(function (r) {
        $.each(r.badges, function (k, v) {
            var $b = $('#bg-' + k);
            if (!$b.length) return;
            if (v > 0) $b.text(v).show(); else $b.hide();
        });
    });
}

function exportCsv() {
    api('req_export', listParams()).done(function (r) {
        var head = ['單號', '標題', '用途類別', '用途對象', '申請人', '部門', '品項數', '廠商', '稅別', '未稅小計', '稅額', '含稅總額',
                    '狀態', '發票號碼', '發票日期', '付款狀態', '付款日', '付款方式', '申請日', '核准日', '下單日'];
        var lines = [head.join(',')];
        r.rows.forEach(function (x) {
            lines.push([dispNo(x), x.title, ppTypeName(x.purpose_type), ppRest(x.purpose_type, x.purpose_label),
                x.requester_name, x.dept_name, x.item_cnt, x.vendor_name,
                (META.tax_types[x.tax_type] || x.tax_type), x.subtotal, x.tax_amount, x.grand_total,
                (META.statuses[x.status] || x.status), x.invoice_no, x.invoice_date,
                (x.pay_status === 'paid' ? '已付' : '未付'), x.pay_date, x.pay_method,
                applyDateOf(x) + (isBackfill(x) ? '（補單）' : ''), String(x.approved_at || '').substr(0, 10),
                String(x.ordered_at || '').substr(0, 10)
            ].map(function (v) { return '"' + String(v == null ? '' : v).replace(/"/g, '""') + '"'; }).join(','));
        });
        lines.push('');
        // 合計金額要落在「含稅總額」那一欄——用 head 反查欄位位置，日後增欄不會再對錯格
        var foot = [];
        for (var fi = 0; fi < head.length; fi++) foot.push('');
        foot[0] = '合計'; foot[1] = r.rows.length + ' 筆';
        foot[head.indexOf('含稅總額')] = (r.stats.sum_total || 0);
        lines.push(foot.map(function (v) { return '"' + String(v).replace(/"/g, '""') + '"'; }).join(','));
        var blob = new Blob(['﻿' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
        var a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = '採購單_' + new Date().toISOString().substr(0, 10) + '.csv';
        a.click();
    }).fail(fail);
}

/* ── 申請單編輯 ───────────────────────────── */
/** 補單：有權限者可改申請人（預設本人）。人員清單與到貨交付對象共用 recv_people，同一人只留一列 */
function setupRequesterPick(selId) {
    var canP = !!(META && META.perms && META.perms.canProxy);
    $('#rRequester').toggle(canP); $('#rRequesterHint').toggle(canP); $('#rWho').toggle(!canP);
    if (!canP) return;
    loadRecvPeople(function () {
        var seen = {}, h = '';
        (RECV_PEOPLE || []).forEach(function (p) {
            if (seen[p.id]) return; seen[p.id] = 1;
            h += '<option value="' + p.id + '" data-n="' + esc(p.name) + '" data-d="' + esc(p.dept_name || '') + '">' +
                 esc((p.dept_name ? p.dept_name + '　' : '') + p.name) + '</option>';
        });
        $('#rRequester').html(h);
        $('#rRequester').val(selId || META.me.id);
        syncProxyTag();
    });
}
function syncProxyTag() {
    var v = parseInt($('#rRequester').val(), 10) || 0;
    $('#rProxyTag').toggle(!!v && v !== parseInt(META.me.id, 10) && $('#rRequester').is(':visible'));
}
$(document).on('change', '#rRequester', syncProxyTag);

function openReq(id) {
    EDIT = { id: id || 0, items: [], atts: [], tempAtts: [] };
    $('#rProxyTag').hide(); setupRequesterPick(0);
    $('#reqTitle').text(id ? '修改採購申請' : '提出採購申請');
    $('#btnSaveReq').html('<i class="fa fa-save"></i> ' + (id ? '儲存修改' : '送出申請'));
    $('#rTitle,#rNeed,#rReason,#pkKw').val('');
    $('#rApply').val(META.today).attr('max', META.today); syncBackTag();
    $('#rDVendor').val('').data('vid', ''); $('#rDVendorList').empty();
    $('#rUrgent').prop('checked', false);
    REQPP = null; REQUD = []; renderReqPurpose(); renderReqUd();
    $('#pkResult').html('<span class="hint">在上方搜尋採購品後點選加入；主檔沒有的東西可直接手打，採購到貨前再建檔。</span>');
    $('#attList').empty(); $('#reqItemBody').empty();
    if (id) {
        api('req_detail', { req_id: id }).done(function (r) {
            var q = r.req;
            $('#rTitle').val(q.title || ''); $('#rNeed').val(q.need_date || ''); $('#rReason').val(q.reason || '');
            if (META.perms.canProxy) setupRequesterPick(q.requester_id);
            $('#rApply').val(q.apply_date || String(q.Created_At || '').substr(0, 10)); syncBackTag();
            $('#rDVendor').val(q.designated_vendor_id ? (q.designated_vendor_name || '') : '').data('vid', q.designated_vendor_id || '');
            $('#rUrgent').prop('checked', false);   // 品項載入後再依「是否全部急件」回推
            if (q.purpose_type) {
                REQPP = { type: q.purpose_type, order_id: q.purpose_order_id || 0, bom: q.purpose_bom || '',
                          d_id: q.purpose_d_id || 0, vehicle_id: q.purpose_vehicle_id || 0, equip_kind: q.purpose_equip_kind || '', equip_id: q.purpose_equip_id || 0, maint_id: q.purpose_maint_id || 0, note: q.purpose_note || '', label: q.purpose_label || '' };
            }
            renderReqPurpose();
            REQUD = (q.use_depts || []).map(function (d) { return parseInt(d.id, 10); }); renderReqUd();
            if (REQPP && REQPP.maint_id) {
                api('maint_list', { scope: 'all' }).done(function (mr) {
                    REQPP.maint_simple = mr.rows.some(function (m) { return m.maint_id == REQPP.maint_id && parseInt(m.simple_form, 10) === 1; }) ? 1 : 0;
                    applyReqMode();
                });
            }
            q.items.forEach(function (it) {
                addItemRow(it.spec_id ? { spec_id: it.spec_id, item_name: it.item_name, spec_text: it.spec_text,
                    category_id: it.category_id, unit_id: it.unit_id } : null, it);
            });
            $('#reqItemBody .i-urg').first().trigger('change');   // 同步單頭勾選狀態
            renderAtts(q.attachments || [], false);
            openMask('mReq');
        }).fail(fail);
    } else { addItemRow(null); openMask('mReq'); }
}

function searchSpecs() {
    api('spec_search', { kw: $('#pkKw').val(), category_id: $('#pkCat').val(), tag_id: $('#pkTag').val() })
    .done(function (r) {
        if (!r.specs.length) { $('#pkResult').html('<span class="hint">查無採購品——可按「主檔沒有，直接手打」，或請採購事後建檔。</span>'); return; }
        var h = '<div class="pq-wrap"><table class="pq-table"><thead><tr><th>採購料號</th><th>品名</th><th>規格</th>' +
                '<th>類別</th><th>目前庫存</th><th>最近採購價</th><th></th></tr></thead><tbody>';
        r.specs.forEach(function (s, i) {
            var low = s.safety_qty && parseFloat(s.stock_qty) < parseFloat(s.safety_qty);
            h += '<tr><td>' + esc(s.spec_code) + '</td><td class="l">' + esc(s.item_name) + '</td>' +
                 '<td class="l">' + esc(s.spec_text) + '</td><td>' + esc(s.category_name) + '</td>' +
                 '<td class="r">' + nz(s.stock_qty) + ' ' + esc(s.unit_label || '') +
                 (low ? ' <span class="urg">低於安全量</span>' : '') +
                 (s.stock_locs ? '<br><span class="hint">儲位 ' + esc(s.stock_locs) + '</span>' : '') + '</td>' +
                 '<td class="r money">' + (s.last_price ? money(s.last_price) : '—') + '</td>' +
                 '<td><button class="pq-btn warm pick-spec" data-i="' + i + '">加入</button></td></tr>';
        });
        $('#pkResult').html(h + '</tbody></table></div>').data('specs', r.specs);
    }).fail(fail);
}
$(document).on('click', '.pick-spec', function () {
    var s = ($('#pkResult').data('specs') || [])[$(this).data('i')];
    if (s) addItemRow(s);
});

/** 庫存提示：有綁採購料號才有；「庫存 3（儲位 A-01×3）」 */
function stockText(x) {
    if (!x || x.stock_qty === undefined || x.stock_qty === null) return '';
    return '庫存 ' + (nz(x.stock_qty) || '0') + (x.stock_locs ? '（儲位 ' + x.stock_locs + '）' : '（無儲位資料）');
}
/** 品名旁的標記：指定廠商、到貨時新增、庫存 */
function itemTags(it) {
    var h = '';
    if (it.designated_vendor_name) h += ' <span class="tag-chip">指定：' + esc(it.designated_vendor_name) + '</span>';
    if (parseInt(it.added_at_receive, 10) === 1) h += ' <span class="tag-chip">到貨時新增</span>';
    var st = stockText(it);
    if (st) h += '<br><span class="hint">' + esc(st) + '</span>';
    return h;
}
function addItemRow(spec, prefill) {
    // 精簡版只問「買什麼、幾個」；預估單價／到貨處理屬採購與倉管的語言，只在採購版出現
    var uid = spec ? (spec.unit_id || spec.default_unit_id || '') : '';
    var modes = '';
    if (FULL) $.each(META.receive_modes, function (k, v) { modes += '<option value="' + esc(k) + '">' + esc(v) + '</option>'; });
    var h = '<tr data-spec="' + esc(spec ? spec.spec_id : '') + '">' +
        '<td class="l">' + (spec ? '<b>' + esc(spec.item_name) + '</b><br><span class="hint">' + esc(spec.spec_code || '') + '</span>' +
                                 (function () { var st = stockText(prefill && prefill.stock_locs !== undefined ? prefill : spec);
                                                return st ? '<br><span class="hint">' + esc(st) + '</span>' : ''; })()
                                 : '<input type="text" class="i-name" placeholder="品名（例：白板筆）">') + '</td>' +
        '<td class="l">' + (spec ? esc(spec.spec_text || '') : '<input type="text" class="i-spec" placeholder="規格／顏色">') + '</td>' +
        '<td><input type="number" class="i-qty" step="0.01" style="width:70px;text-align:right;" value="1"></td>' +
        '<td>' + (spec ? esc(unitLabel(uid)) : '<select class="i-unit" style="width:80px;">' +
                  optList(META.units, 'unit_id', 'unit_name', '', '—') + '</select>') + '</td>' +
        (FULL ? '<td><input type="number" class="i-est" step="0.01" style="width:85px;text-align:right;" placeholder="可留白"></td>' +
                '<td><select class="i-mode">' + modes + '</select></td>' : '') +
        '<td class="l"><input type="text" class="i-dv" autocomplete="off" style="width:100%;" title="這一項要指定向哪家買才填；沒填＝沿用整張單的指定廠商">' +
            '<div class="i-dv-list"></div></td>' +
        '<td class="l"><div class="pq-pp-cell"></div></td>' +
        '<td class="l"><div class="pq-ud-cell"></div></td>' +
        '<td><input type="checkbox" class="i-urg" title="這一項是急件"></td>' +
        '<td><textarea class="i-remark" rows="2" style="width:100%;min-height:54px;resize:vertical;"></textarea></td>' +
        '<td><button class="pq-btn danger i-del" title="移除">✕</button></td></tr>';
    var $tr = $(h).appendTo('#reqItemBody');
    $tr.data('meta', spec ? { spec_id: spec.spec_id, item_name: spec.item_name, spec_text: spec.spec_text,
                              category_id: spec.category_id, unit_id: uid } : null);
    $tr.data('pp', null);   // null = 沿用單頭用途
    if ($('#rUrgent').prop('checked')) $tr.find('.i-urg').prop('checked', true);
    if (prefill) {
        $tr.find('.i-qty').val(nz(prefill.qty_requested));
        $tr.find('.i-remark').val(prefill.remark || '');
        if (prefill.designated_vendor_id) $tr.find('.i-dv').val(prefill.designated_vendor_name || '').data('vid', prefill.designated_vendor_id);
        $tr.find('.i-urg').prop('checked', parseInt(prefill.is_urgent, 10) === 1);
        if (FULL) {
            $tr.find('.i-est').val(prefill.est_price === null ? '' : nz(prefill.est_price));
            $tr.find('.i-mode').val(prefill.receive_mode || 'stock');
        }
        if (prefill.purpose_type) {
            $tr.data('pp', { type: prefill.purpose_type, order_id: prefill.purpose_order_id || 0,
                             bom: prefill.purpose_bom || '', d_id: prefill.purpose_d_id || 0, vehicle_id: prefill.purpose_vehicle_id || 0,
                             equip_kind: prefill.purpose_equip_kind || '', equip_id: prefill.purpose_equip_id || 0, maint_id: prefill.purpose_maint_id || 0,
                             note: prefill.purpose_note || '', label: prefill.purpose_label || '' });
        }
        if (!spec) { $tr.find('.i-name').val(prefill.item_name || ''); $tr.find('.i-spec').val(prefill.spec_text || '');
                     $tr.find('.i-unit').val(prefill.unit_id || ''); }
    }
    renderPpCell($tr);
    if (prefill && prefill.use_depts) $tr.data('ud', prefill.use_depts.map(function (d) { return parseInt(d.id, 10); }));
    renderUdCell($tr);
    if (!spec) $tr.find('.i-name').focus();
}
$(document).on('click', '.i-del', function () { $(this).closest('tr').remove(); });

function collectItems() {
    var items = [], bad = '';
    $('#reqItemBody tr').each(function () {
        var $t = $(this), m = $t.data('meta');
        var qty = parseFloat($t.find('.i-qty').val() || 0);
        var name = m ? m.item_name : ($t.find('.i-name').val() || '').trim();
        if (!name) return;
        if (!(qty > 0)) { bad = name + ' 的數量要大於 0'; return; }
        var pp = $t.data('pp') || {};
        if ($.trim($t.find('.i-dv').val() || '') && !$t.find('.i-dv').data('vid')) { bad = name + ' 的指定廠商請從清單點選（或清空）'; return; }
        items.push({
            spec_id: m ? m.spec_id : 0,
            item_name: name,
            spec_text: m ? (m.spec_text || '') : ($t.find('.i-spec').val() || ''),
            category_id: m ? (m.category_id || 0) : 0,
            unit_id: m ? (m.unit_id || 0) : ($t.find('.i-unit').val() || 0),
            qty: qty,
            remark: $t.find('.i-remark').val() || '',
            is_urgent: $t.find('.i-urg').prop('checked') ? 1 : 0,
            // 精簡版沒有這兩欄，留白讓後端沿用預設（採購在詢價頁補）
            est_price: FULL ? ($t.find('.i-est').val() || '') : '',
            receive_mode: FULL ? $t.find('.i-mode').val() : '',
            // 留白＝沿用單頭；後端會重新驗 ID 並自行重建顯示名稱
            purpose_type: pp.type || '',
            purpose_order_id: pp.order_id || '',
            purpose_bom: pp.bom || '',
            purpose_d_id: pp.d_id || '',
            purpose_vehicle_id: pp.vehicle_id || '',
            purpose_equip_kind: pp.equip_kind || '', purpose_equip_id: pp.equip_id || '', purpose_maint_id: pp.maint_id || '',
            purpose_note: pp.note || '',
            use_depts: $t.data('ud') || [],
            designated_vendor_id: $t.find('.i-dv').data('vid') || ''
        });
    });
    if (bad) { alert(bad); return null; }
    if (!items.length) { alert('請至少填一筆品項'); return null; }
    return items;
}

function saveReq() {
    if (!REQPP || !REQPP.type) { alert('請先選擇這筆採購的用途'); openPurpose('req'); return; }
    if ($.trim($('#rDVendor').val() || '') && !$('#rDVendor').data('vid')) { alert('指定廠商請從清單點選（或清空）'); $('#rDVendor').focus(); return; }
    var items = reqIsSimple() ? [] : collectItems(); if (!items) return;
    // 精簡版不顯示標題，一律留白交給後端自動組（用途＋品名）
    var d = { req_id: EDIT.id, is_new: EDIT.id ? '0' : '1', title: FULL ? $('#rTitle').val() : '',
              requester_id: META.perms.canProxy ? ($('#rRequester').val() || '') : '',
              apply_date: $('#rApply').val() || META.today,
              designated_vendor_id: $('#rDVendor').data('vid') || '',
              need_date: reqIsSimple() ? '' : $('#rNeed').val(), reason: $('#rReason').val(),
              // 單頭急件＝任一項急件（列表與通知看單頭這個旗標）
              is_urgent: ($('#rUrgent').prop('checked') || $('#reqItemBody .i-urg:checked').length) ? 1 : 0,
              purpose_type: REQPP.type, purpose_order_id: REQPP.order_id || '',
              purpose_bom: REQPP.bom || '', purpose_d_id: REQPP.d_id || '', purpose_vehicle_id: REQPP.vehicle_id || '',
              purpose_equip_kind: REQPP.equip_kind || '', purpose_equip_id: REQPP.equip_id || '', purpose_maint_id: REQPP.maint_id || '',
              purpose_note: REQPP.note || '',
              use_depts: JSON.stringify(REQUD),
              items: JSON.stringify(items), temp_att_ids: JSON.stringify(EDIT.tempAtts) };
    $('#btnSaveReq').prop('disabled', true);
    api('req_save', d, 'POST').done(function (r) {
        closeMask('mReq'); reload(); loadBadges();
        alert('已' + (EDIT.id ? '儲存' : '送出') + '：' + r.req_no + ((r.status === 'pending_sup' || r.status === 'pending_top') ? '\n已送出簽核（' + META.statuses[r.status] + '）' : ''));
    }).fail(fail).always(function () { $('#btnSaveReq').prop('disabled', false); });
}

/* ── 角色權限說明（動態產生：角色可改名／可改內容，寫死的說明表會失真） ── */
function loadRoleHelp() {
    api('role_matrix').done(function (r) {
        var byGroup = { view: [], op: [] };
        (r.features || []).forEach(function (f) { byGroup[f.group].push(f); });
        // 「由上而下包含」的鏈：勾了上層就自動有下層，說明要一起列出來才不會誤解
        var chain = { purchase_admin: ['purchase_buy', 'purchase_receive', 'purchase_apply', 'purchase_view'],
                      purchase_buy: ['purchase_receive', 'purchase_apply', 'purchase_view'],
                      purchase_receive: ['purchase_apply', 'purchase_view'],
                      purchase_apply: [] };
        var h = '';
        (r.roles || []).forEach(function (ro) {
            var codes = ro.codes.slice();
            if (ro.is_system) codes = ['all'];
            // 展開包含關係
            codes.slice().forEach(function (c) { (chain[c] || []).forEach(function (x) {
                if (codes.indexOf(x) < 0) codes.push(x); }); });
            if (codes.indexOf('purchase_buy') > -1 && codes.indexOf('purchase_form_full') < 0) codes.push('purchase_form_full');
            function labels(list) {
                if (codes.indexOf('all') > -1) return '<span style="color:#8A5A2B;">全部</span>';
                var t = list.filter(function (f) { return codes.indexOf(f.code) > -1; })
                            .map(function (f) { return esc(f.label); });
                return t.length ? t.join('<br>') : '<span class="hint">—</span>';
            }
            h += '<tr><td><b>' + esc(ro.role_name) + '</b>' +
                 (ro.is_system ? '<br><span class="hint">系統角色．固定全權</span>' : '') + '</td>' +
                 '<td class="l">' + labels(byGroup.view) + '</td>' +
                 '<td class="l">' + labels(byGroup.op) + '</td></tr>';
        });
        $('#roleHelpBody').html(h || '<tr><td colspan="3" class="pq-empty">尚無角色</td></tr>');
    }).fail(function (m) {
        $('#roleHelpBody').html('<tr><td colspan="3" class="pq-empty">' + esc(m) + '</td></tr>');
    });
}

/* ── 角色權限設定（沿用全站 Roles_API + role_features，module=purchase） ──
   角色名稱與功能勾選都由管理員自訂；程式不再依賴固定的 role_code。 */
var RAPI = '../../src/store/Roles_API.php';
var ROLES = [], CURROLE = 0;

function loadRoles(then) {
    $.getJSON(RAPI, { action: 'get_roles', module: 'purchase' }, function (res) {
        ROLES = res.data || [];
        var h = '';
        ROLES.forEach(function (r) {
            var sys = String(r.is_system) === '1';
            h += '<div class="pq-role-item' + (sys ? ' sys' : '') + '" data-id="' + r.role_id + '">' +
                 esc(r.role_name) + (sys ? '（系統．固定全權）' : '') + '</div>';
        });
        $('#roleList').html(h || '<div class="hint" style="padding:10px;">尚無角色</div>');
        if (CURROLE) $('.pq-role-item[data-id="' + CURROLE + '"]').addClass('on');
        if (typeof then === 'function') then();
    });
}

function selRole(id) {
    var r = ROLES.filter(function (x) { return String(x.role_id) === String(id); })[0];
    if (!r) return;
    if (String(r.is_system) === '1') { alert('系統角色「' + r.role_name + '」固定擁有全部權限，不可修改'); return; }
    CURROLE = id;
    $('.pq-role-item').removeClass('on');
    $('.pq-role-item[data-id="' + id + '"]').addClass('on');
    $('#roleEditHint').hide(); $('#roleEdit').show();
    $('#roleName').val(r.role_name);

    var vh = '', oh = '';
    (META.features || []).forEach(function (f) {
        var row = '<label class="pq-feat"><input type="checkbox" class="featcb" value="' + esc(f.code) + '"> ' +
                  esc(f.label) + '</label>';
        if (f.group === 'view') vh += row; else oh += row;
    });
    $('#featView').html(vh); $('#featOp').html(oh);
    $.getJSON(RAPI, { action: 'get_role_features', role_id: id }, function (res) {
        var has = res.data || [];
        $('.featcb').each(function () {
            $(this).prop('checked', has.indexOf(this.value) > -1 || has.indexOf('all') > -1);
        });
    });
}

$(document).on('click', '#roleList .pq-role-item', function () { selRole($(this).data('id')); });
$(document).on('click', '#btnRoleAdd', function () {
    var n = prompt('新角色名稱（例：倉管、廠務、只看報表）：');
    if (!n || !$.trim(n)) return;
    $.post(RAPI, { action: 'save_role', role_name: $.trim(n), module: 'purchase' }, function (r) {
        if (!r.success) { alert(r.message); return; }
        // 新角色一開始沒有任何功能，載完直接開起來讓管理員勾
        loadRoles(function () { selRole(r.role_id); });
    }, 'json');
});
$(document).on('click', '#btnRoleRename', function () {
    if (!CURROLE) return;
    var n = $.trim($('#roleName').val() || '');
    if (!n) { alert('請輸入角色名稱'); return; }
    $.post(RAPI, { action: 'save_role', role_id: CURROLE, role_name: n }, function (r) {
        if (!r.success) { alert(r.message); return; }
        loadRoles(); alert('已改名');
    }, 'json');
});
$(document).on('click', '#btnRoleDel', function () {
    if (!CURROLE) return;
    if (!confirm('確定刪除此角色？擁有此角色的人會失去對應權限（不會刪到使用者本身）。')) return;
    $.post(RAPI, { action: 'delete_role', role_id: CURROLE }, function (r) {
        if (!r.success) { alert(r.message); return; }
        CURROLE = 0; $('#roleEdit').hide(); $('#roleEditHint').show();
        loadRoles();
    }, 'json');
});
$(document).on('click', '#btnRoleFeatSave', function () {
    if (!CURROLE) return;
    var feats = $('.featcb:checked').map(function () { return this.value; }).get();
    $.post(RAPI, { action: 'save_role_features', role_id: CURROLE, features: JSON.stringify(feats) },
        function (r) { alert(r.success ? '已儲存。受影響的人重新整理頁面後生效。' : r.message); }, 'json');
});
/* ── 用途歸屬（單頭與逐列共用同一個選擇器） ── */
// 成本要歸得了戶，訂單一律綁 order_track.Order_id、料號一律綁 d_setting.d_id，
// 絕不存訂單號／料號字串（一個訂單號最多對到 25 列、料號字串有 159 個重複）。
// 每個用途要綁哪種資料、有沒有說明欄，由採購品主檔的「用途設定」決定（META.purpose_binds／purpose_notes），這裡不寫死代碼
function ppBind(t) { return (META && META.purpose_binds && META.purpose_binds[t]) || 'none'; }
function ppNeedPick(t) { return !!t && ppBind(t) !== 'none'; }
// 需要選「保養類別」的用途（回傳類別的適用範圍；不需要回空字串）
function ppMaintScope(t) { var b = ppBind(t); return b === 'vehicle' ? 'vehicle' : (b === 'equip' ? 'equip' : ''); }
function ppNoteMode(t) { return (META && META.purpose_notes && parseInt(META.purpose_notes[t], 10)) || 0; }
function ppIsMaint(t) { return !!ppMaintScope(t); }
var PP_MAINT_ROWS = [];
var CFG_AS = { docs: [], id: 0 };
var PP_PICK_CFG = {
    order: { label: '搜尋訂單（訂單號／料號／客戶）', hint: '一個訂單號可能有多列料號，請點到你要的那一列。' },
    bom:   { label: '搜尋 BOM（BOM 單號／料號／客戶）', hint: '點選要歸屬的 BOM 單。' },
    part:  { label: '搜尋料號（料號／圖號）', hint: '點選要歸屬的料號。' },
    equip: { label: '搜尋設備（機台編號／名稱／量具編號，不打字＝列出全部）', hint: '機台來自機台設備一覽表，量具來自檢驗設備一覽表；點選要保養或維修的那一台。' },
    vehicle: { label: '搜尋車輛（車牌／車型，不打字＝列出全部）', hint: '點選是哪一台車；車子不在清單時，採購人員可在下方直接新增。' }
};

/** 用途標籤去掉與類別名稱重複的部分（不綁資料的類別標籤就是類別名，直接接會顯示成「治工具　治工具」） */
function ppRest(t, lb) { var nm = ppTypeName(t); lb = lb == null ? '' : String(lb); if (!lb || lb === nm) return ''; return lb.indexOf(nm + '：') === 0 ? lb.slice(nm.length + 1) : lb; }
function ppTypeName(t) { return (META && ((META.purpose_names && META.purpose_names[t]) || (META.purpose_types && META.purpose_types[t]))) || t || ''; }

function ppText(pp) {
    if (!pp || !pp.type) return '';
    return ppTypeName(pp.type) + (ppRest(pp.type, pp.label) ? '：' + ppRest(pp.type, pp.label) : '');
}

/** 單頭用途的顯示 */
function renderReqPurpose() {
    applyReqMode();
    var t = REQPP && REQPP.type, needs = t && (ppNeedPick(t) || ppNoteMode(t) === 2);
    var b = '';
    $.each((META && META.purpose_types) || {}, function (k, v) {
        b += '<button type="button" class="pq-ppbtn' + (k === t ? ' on' : '') + '" data-v="' + esc(k) + '">' + esc(v) + '</button>';
    });
    $('#rTypeBtns').html(b);
    if (t && REQPP.label) {
        $('#rPurposeShow').replaceWith('<span id="rPurposeShow" class="pq-purpose-tag"><span class="k">' + esc(ppTypeName(t)) + '</span>' + esc(ppRest(t, REQPP.label)) + '</span>');
    } else {
        $('#rPurposeShow').replaceWith('<span id="rPurposeShow" class="pq-purpose-none">' + (t ? '' : '請點選上方用途') + '</span>');
    }
    $('#btnPickPurpose').toggle(!!needs).html(REQPP && REQPP.label ? '<i class="fa fa-pencil"></i> 更改' : '<i class="fa fa-crosshairs"></i> 選擇對象');
}
// 單頭用途按鈕：不需指定對象的直接套用；要挑訂單／車輛／保養類別或寫說明的，開出視窗並預選該類別
$(document).on('click', '#rTypeBtns .pq-ppbtn', function () {
    var t = String($(this).data('v')), needs = ppNeedPick(t) || ppNoteMode(t) === 2;
    if (REQPP && REQPP.type === t) { if (needs) openPurpose('req'); return; }
    if (!needs) {
        REQPP = { type: t, order_id: 0, bom: '', d_id: 0, vehicle_id: 0, equip_kind: '', equip_id: 0, maint_id: 0, note: '', label: '' };
        renderReqPurpose(); return;
    }
    openPurpose('req'); $('#ppType').val(t).trigger('change'); ppTypeBtns();
});

/* ── 使用部門（單頭與逐列共用同一個選擇視窗） ── */
function deptNameOf(id) {
    var n = ''; ((META && META.departments) || []).forEach(function (d) { if (parseInt(d.id, 10) === parseInt(id, 10)) n = d.name; });
    return n;
}
function udChips(ids) { return (ids || []).map(function (i) { return '<span class="pq-udchip">' + esc(deptNameOf(i)) + '</span>'; }).join(''); }
function renderReqUd() { $('#rUdShow').replaceWith('<span id="rUdShow" class="' + (REQUD.length ? '' : 'pq-purpose-none') + '">' + (REQUD.length ? udChips(REQUD) : '未指定') + '</span>'); }
function renderUdCell($tr) {
    var ids = $tr.data('ud') || [];
    $tr.find('.pq-ud-cell').html('<span class="i-ud" style="cursor:pointer;" title="點擊設定這一項的使用部門">' + (ids.length ? udChips(ids) : '<span class="pq-pp-same">同單頭（點此改）</span>') + '</span>');
}
function openUd(target) {
    UD.target = target;
    var cur = (target === 'req') ? REQUD : (target.data('ud') || []);
    var h = '';
    ((META && META.departments) || []).forEach(function (d) {
        h += '<label class="pq-udrow"><input type="checkbox" value="' + d.id + '"' + (cur.indexOf(parseInt(d.id, 10)) >= 0 ? ' checked' : '') + '> ' + esc(d.name) + '</label>';
    });
    $('#udList').html(h); $('#udKw').val('');
    $('#udTitle').text(target === 'req' ? '這張申請單的使用部門（可複選）' : '這一項的使用部門（與單頭不同時才設）');
    openMask('mUseDept');
}
$(document).on('click', '#btnPickUd', function () { openUd('req'); });
$(document).on('click', '.i-ud', function () { openUd($(this).closest('tr')); });
$(document).on('input', '#udKw', function () {
    var kw = $.trim($(this).val() || '').toLowerCase();
    $('#udList .pq-udrow').each(function () { $(this).toggle(!kw || $(this).text().toLowerCase().indexOf(kw) >= 0); });
});
$(document).on('click', '#udClear', function () { $('#udList input').prop('checked', false); });
$(document).on('click', '#udOk', function () {
    var ids = []; $('#udList input:checked').each(function () { ids.push(parseInt(this.value, 10)); });
    if (UD.target === 'req') { REQUD = ids; renderReqUd(); } else { UD.target.data('ud', ids); renderUdCell(UD.target); }
    closeMask('mUseDept');
});

/** 簡易申請（例：定期保養）：品項、希望到貨日、急件、標題都不用填，只留用途、補充說明與附件 */
function applyReqMode() {
    var simple = !!(REQPP && parseInt(REQPP.maint_simple, 10) === 1);
    $('.pq-req-detail').toggle(!simple);
    $('#reqSimpleNote').toggle(simple);
}
/** 申請日期早於今天＝補單：即時標出來，免得補單被誤當成當天的單 */
function syncBackTag() {
    var d = $('#rApply').val() || META.today;
    var back = d < META.today;
    $('#rBackTag').toggle(back);
    $('#rApplyHint').text(d > META.today ? '申請日期不可晚於今天' : (back ? '這是補單（申請日期早於今天）' : '補過去的單可改日期，早於今天會標示為補單'))
        .css('color', d > META.today ? '#DD5138' : '');
}
$(document).on('input change', '#rApply', syncBackTag);
/** 申請日期（舊單沒有就用建立日）與補單標籤 */
function applyDateOf(x) { return String(x.apply_date || String(x.Created_At || '').substr(0, 10)); }
function isBackfill(x) { return !!x.apply_date && x.apply_date < String(x.Created_At || '').substr(0, 10); }
function backTagHtml(x) { return isBackfill(x) ? ' <span class="urg" style="background:#F0A24B;color:#fff;">補單</span>' : ''; }
function reqIsSimple() { return !!(REQPP && parseInt(REQPP.maint_simple, 10) === 1); }

/** 品項列用途的顯示（留白＝沿用單頭） */
function renderPpCell($tr) {
    var pp = $tr.data('pp');
    var h = (pp && pp.type)
        ? '<span class="pq-pp-set i-pp" title="點擊修改">' + esc(ppText(pp)) + '</span>' +
          '<span class="pq-pp-clr i-pp-clr" title="改回沿用單頭">✕</span>'
        : '<span class="pq-pp-same i-pp">同單頭（點此改）</span>';
    $tr.find('.pq-pp-cell').html(h);
}

function openPurpose(target) {
    PP.target = target;
    var cur = (target === 'req') ? REQPP : target.data('pp');
    PP.cur = cur ? $.extend({}, cur) : { type: '', order_id: 0, bom: '', d_id: 0, vehicle_id: 0, equip_kind: '', equip_id: 0, maint_id: 0, note: '', label: '' };

    var isReq = (target === 'req');
    $('#ppTitle').text(isReq ? '這筆採購是為了什麼？' : '這一項的用途（與單頭不同時才設）');
    $('#ppClear').toggle(!isReq);

    var opts = isReq ? '<option value="">— 請選擇 —</option>' : '<option value="">（沿用單頭）</option>';
    $.each((META && META.purpose_types) || {}, function (k, v) {
        opts += '<option value="' + esc(k) + '">' + esc(v) + '</option>';
    });
    // 這張單原本用的類別已被停用：仍列出來（否則一開視窗就被洗成空白），只是新單選不到
    if (PP.cur.type && !((META.purpose_types || {})[PP.cur.type])) {
        opts += '<option value="' + esc(PP.cur.type) + '">' + esc(ppTypeName(PP.cur.type)) + '（已停用）</option>';
    }
    // label 是「對象｜保養類別」合成的；拆回來才能只改其中一邊
    PP.cur.base = PP.cur.label || ''; PP.cur.maint_name = '';
    if (PP.cur.maint_id && PP.cur.base.lastIndexOf('｜') >= 0) {
        var ix = PP.cur.base.lastIndexOf('｜');
        PP.cur.maint_name = PP.cur.base.slice(ix + 1); PP.cur.base = PP.cur.base.slice(0, ix);
    }
    $('#ppType').html(opts).val(PP.cur.type || '');
    ppTypeBtns();
    $('#ppNote').val(PP.cur.note || '');
    $('#ppKw').val(''); $('#ppList').empty();
    ppSyncType();
    openMask('mPurpose');
    if (ppIsMaint(PP.cur.type)) ppSearch();
}

/** 依類別切換：要不要挑對象、要不要填說明 */
function ppSyncType() {
    var t = $('#ppType').val() || '';
    var needPick = ppNeedPick(t);
    $('#ppPickWrap').toggle(needPick);
    if (needPick) {
        $('#ppKwLabel').text(PP_PICK_CFG[ppBind(t)].label);
        $('#ppPickHint').text(PP_PICK_CFG[ppBind(t)].hint);
    }
    $('#ppVehAdd').toggle(ppBind(t) === 'vehicle' && !!(META && META.perms && META.perms.canVehicle));
    // 說明欄：由用途設定決定（不顯示／選填／必填）；綁了資料的類別一律不顯示
    $('#ppNoteWrap').toggle(!needPick && ppNoteMode(t) > 0);
    ppMaintSync(t);
    $('#ppNoteLabel').text(ppNoteMode(t) === 2 ? '說明（必填）' : '說明（選填）');
    ppPreview();
}

function ppPreview() {
    var t = $('#ppType').val() || '';
    if (!t) { $('#ppPreview').text(PP.target === 'req' ? '尚未選擇' : '沿用單頭'); return; }
    var lb = PP.cur.label || '';
    if (ppNeedPick(t) && !lb) { $('#ppPreview').text(ppTypeName(t) + '（尚未指定對象）'); return; }
    $('#ppPreview').text(ppTypeName(t) + (ppRest(t, lb) ? '：' + ppRest(t, lb) : ''));
}

function ppSearch() {
    var t = $('#ppType').val() || '', kw = $.trim($('#ppKw').val() || '');
    if (!ppNeedPick(t)) return;
    if (!kw && !ppIsMaint(t)) { $('#ppList').empty(); return; }
    var seq = ++ppSeq;
    $('#ppList').html('<div class="pp-row x">搜尋中…</div>');
    api('purpose_search', { type: t, kw: kw }).done(function (r) {
        if (seq !== ppSeq) return;   // 已有更新的查詢，這批結果丟掉
        if (!r.rows.length) { $('#ppList').html('<div class="pp-row x">查無資料，換個關鍵字試試</div>'); return; }
        var h = '';
        r.rows.forEach(function (o, i) {
            h += '<div class="pp-row pp-pick" data-i="' + i + '">' +
                 '<span class="m">' + esc(o.main) + '</span>' +
                 (o.sub ? ' <span class="s">' + esc(o.sub) + '</span>' : '') +
                 (o.extra ? '<br><span class="x">' + esc(o.extra) + '</span>' : '') + '</div>';
        });
        $('#ppList').html(h).data('rows', r.rows);
    }).fail(fail);
}

// 用途類別：按鈕式點選（底層仍是 #ppType，沿用原本的 change 處理）；逐列用途可再點一次已選的＝改回沿用單頭
function ppTypeBtns() {
    var cur = $('#ppType').val() || '', h = '';
    $('#ppType option').each(function () {
        var v = this.value;
        if (v === '') return;
        h += '<button type="button" class="pq-ppbtn' + (v === cur ? ' on' : '') + '" data-v="' + esc(v) + '">' + esc($(this).text()) + '</button>';
    });
    $('#ppTypeBtns').html(h);
}
$(document).on('click', '#ppTypeBtns .pq-ppbtn', function () {
    var v = String($(this).data('v')), canClear = $('#ppType option[value=""]').text().indexOf('沿用') >= 0;
    $('#ppType').val(($('#ppType').val() === v && canClear) ? '' : v).trigger('change');
    ppTypeBtns();
});
$(document).on('change', '#ppType', function () {
    // 換類別＝先前挑的對象作廢，免得殘留舊 ID
    PP.cur.type = $(this).val() || '';
    PP.cur.order_id = 0; PP.cur.bom = ''; PP.cur.d_id = 0; PP.cur.vehicle_id = 0; PP.cur.equip_kind = ''; PP.cur.equip_id = 0; PP.cur.maint_id = 0;
    PP.cur.base = ''; PP.cur.maint_name = ''; PP.cur.label = '';
    $('#ppList').empty(); $('#ppKw').val('');
    ppSyncType();
    if (ppIsMaint(PP.cur.type)) ppSearch();
});
// 即時搜尋：邊打邊找，不必按按鈕。300ms 去抖動，並丟棄比較舊的回應避免結果亂序
var ppT = null, ppSeq = 0;
$(document).on('input', '#ppKw', function () {
    clearTimeout(ppT);
    var kw = $.trim($(this).val() || '');
    if (!kw && !ppIsMaint($('#ppType').val())) { $('#ppList').empty(); return; }
    ppT = setTimeout(ppSearch, 300);
});
$(document).on('keydown', '#ppKw', function (e) {
    if (e.keyCode === 13) { e.preventDefault(); clearTimeout(ppT); ppSearch(); }
});
$(document).on('click', '.pp-pick', function () {
    var o = ($('#ppList').data('rows') || [])[$(this).data('i')];
    if (!o) return;
    var t = $('#ppType').val();
    var bk = ppBind(t);
    if (bk === 'order') PP.cur.order_id = o.id;
    else if (bk === 'bom') PP.cur.bom = o.id;
    else if (bk === 'part') PP.cur.d_id = o.id;
    else if (bk === 'vehicle') PP.cur.vehicle_id = o.id;
    else if (bk === 'equip') { PP.cur.equip_id = o.id; PP.cur.equip_kind = o.kind; }
    PP.cur.base = o.label; ppRelabel();
    $('.pp-pick').css('background', ''); $(this).css('background', '#F7E0BD');
    ppPreview();
});
// 車子不在清單時，採購／管理員直接新增（車牌必填；保管人只是開去開回，不維護主檔）
$(document).on('click', '#ppVehSave', function () {
    var plate = $.trim($('#ppVehPlate').val() || '');
    if (!plate) { $('#ppVehMsg').text('請填車牌').css('color', '#DD5138'); return; }
    api('vehicle_save', { plate_no: plate, vehicle_name: $('#ppVehName').val() || '', fuel_card_no: $('#ppVehCard').val() || '' }, 'POST')
        .done(function () {
            $('#ppVehPlate,#ppVehName,#ppVehCard').val('');
            $('#ppVehMsg').text('已新增 ' + plate).css('color', '#7a5a3a');
            $('#ppKw').val(plate); ppSearch();
        }).fail(function (e) { $('#ppVehMsg').text(e).css('color', '#DD5138'); });
});
/* ── 保養類別（定期保養／維修…）：管理員預先建立，採購可增減 ── */
function ppRelabel() {
    var b = PP.cur.base || '';
    PP.cur.label = b ? b + (PP.cur.maint_id && PP.cur.maint_name ? '｜' + PP.cur.maint_name : '') : '';
    ppPreview();
}
function ppMaintSync(t) {
    var scope = ppMaintScope(t);
    $('#ppMaintWrap').toggle(!!scope);
    if (!scope) return;
    $('#ppMaintAdd').toggle(!!(META && META.perms && META.perms.canMaint));
    api('maint_list', { scope: scope }).done(function (r) { PP_MAINT_ROWS = r.rows; ppMaintRender(); });
}
function ppMaintRender() {
    var canEdit = !!(META && META.perms && META.perms.canMaint);
    var h = '';
    PP_MAINT_ROWS.forEach(function (m) {
        var on = String(m.maint_id) === String(PP.cur.maint_id);
        h += '<span class="pq-purpose-tag pp-maint" data-id="' + m.maint_id + '" data-name="' + esc(m.maint_name) + '" style="cursor:pointer;margin:0 6px 6px 0;'
           + (on ? '' : 'background:#F7E0BD;color:#6b4a2a;') + '">' + esc(m.maint_name)
           + (canEdit ? ' <span class="pp-maint-off" title="停用這個類別" style="margin-left:4px;opacity:.7;">✕</span>' : '') + '</span>';
    });
    $('#ppMaintList').html(h || '<span class="hint">還沒有類別，請在下方新增</span>');
}
$(document).on('click', '.pp-maint', function () {
    PP.cur.maint_id = parseInt($(this).data('id'), 10); PP.cur.maint_name = String($(this).data('name'));
    PP.cur.maint_simple = PP_MAINT_ROWS.some(function (m) { return m.maint_id == PP.cur.maint_id && parseInt(m.simple_form, 10) === 1; }) ? 1 : 0;
    ppMaintRender(); ppRelabel();
});
$(document).on('click', '.pp-maint-off', function (e) {
    e.stopPropagation();
    var $c = $(this).closest('.pp-maint');
    if (!confirm('停用「' + $c.data('name') + '」？已經用過它的單據不受影響。')) return;
    api('maint_save', { maint_id: $c.data('id'), is_active: 0 }, 'POST').done(function () {
        if (String(PP.cur.maint_id) === String($c.data('id'))) { PP.cur.maint_id = 0; PP.cur.maint_name = ''; ppRelabel(); }
        ppMaintSync($('#ppType').val());
    }).fail(fail);
});
$(document).on('click', '#ppMaintNewBtn', function () {
    var nm = $.trim($('#ppMaintNew').val() || '');
    if (!nm) { $('#ppMaintMsg').text('請填類別名稱').css('color', '#DD5138'); return; }
    api('maint_save', { maint_name: nm, scope: ppMaintScope($('#ppType').val()) || 'both', simple_form: $('#ppMaintSimple').prop('checked') ? 1 : 0 }, 'POST').done(function (r) {
        $('#ppMaintNew').val(''); $('#ppMaintSimple').prop('checked', false); $('#ppMaintMsg').text('');
        PP.cur.maint_id = r.maint_id; PP.cur.maint_name = nm;
        api('maint_list', { scope: ppMaintScope($('#ppType').val()) }).done(function (rr) {
            PP_MAINT_ROWS = rr.rows;
            PP.cur.maint_simple = PP_MAINT_ROWS.some(function (m) { return m.maint_id == PP.cur.maint_id && parseInt(m.simple_form, 10) === 1; }) ? 1 : 0;
            ppMaintRender(); ppRelabel();
        });
    }).fail(function (e) { $('#ppMaintMsg').text(e).css('color', '#DD5138'); });
});
$(document).on('input', '#ppNote', function () { PP.cur.note = $(this).val(); ppPreview(); });

$(document).on('click', '#ppOk', function () {
    var t = $('#ppType').val() || '';
    if (PP.target === 'req' && !t) { alert('請選擇用途類別'); return; }
    if (ppNeedPick(t) && !PP.cur.label) { alert('請在下方搜尋並點選要歸屬的對象'); return; }
    if (ppMaintScope(t) && !PP.cur.maint_id) { alert('請選擇保養類別（例：定期保養、維修）'); return; }
    if (!ppNeedPick(t) && ppNoteMode(t) === 2 && !$.trim($('#ppNote').val() || '')) { alert('選「' + ppTypeName(t) + '」請簡單寫一下用途'); return; }
    PP.cur.type = t; PP.cur.note = $('#ppNote').val() || '';
    if (!t) {                                   // 品項列選「沿用單頭」
        PP.target.data('pp', null); renderPpCell(PP.target);
    } else if (PP.target === 'req') {
        REQPP = $.extend({}, PP.cur); renderReqPurpose();
    } else {
        PP.target.data('pp', $.extend({}, PP.cur)); renderPpCell(PP.target);
    }
    closeMask('mPurpose');
});
$(document).on('click', '#ppClear', function () {
    if (PP.target && PP.target !== 'req') { PP.target.data('pp', null); renderPpCell(PP.target); }
    closeMask('mPurpose');
});
$(document).on('click', '#btnPickPurpose', function () { openPurpose('req'); });
$(document).on('click', '.i-pp', function () { openPurpose($(this).closest('tr')); });
$(document).on('click', '.i-pp-clr', function (e) {
    e.stopPropagation();
    var $tr = $(this).closest('tr'); $tr.data('pp', null); renderPpCell($tr);
});

/* ── 附件 ─────────────────────────────────── */
// 選檔即上傳（不再有獨立的「上傳」按鈕），多檔逐一送出、一個失敗不影響其餘
function uploadAtt() {
    var el = document.getElementById('attFile');
    var files = el && el.files ? Array.prototype.slice.call(el.files) : [];
    if (!files.length) return;
    $('#attPick').css('opacity', .5);
    var done = 0, okCnt = 0, badNames = [];
    function finish() {
        if (++done < files.length) return;
        el.value = '';
        $('#attPick').css('opacity', 1);
        $('#attHint').text(badNames.length
            ? '已上傳 ' + okCnt + ' 個；失敗：' + badNames.join('、')
            : '已上傳 ' + okCnt + ' 個檔案');
    }
    files.forEach(function (file) {
        var fd = new FormData();
        fd.append('action', 'att_upload'); fd.append('req_id', EDIT.id || 0);
        fd.append('att_type', ATT_TYPE); fd.append('file', file);
        $.ajax({ url: API, type: 'POST', data: fd, processData: false, contentType: false, dataType: 'json' })
        .done(function (r) {
            if (!r.ok) { badNames.push(file.name + '（' + r.error + '）'); finish(); return; }
            if (!EDIT.id) EDIT.tempAtts.push(r.att_id);
            EDIT.atts.push({ att_id: r.att_id, original_name: r.original_name, url: r.url, att_type: ATT_TYPE });
            renderAtts(EDIT.atts, true); okCnt++; finish();
        }).fail(function () { badNames.push(file.name); finish(); });
    });
}
$(document).on('change', '#attFile', uploadAtt);
function renderAtts(list, keep) {
    if (keep) EDIT.atts = list; else EDIT.atts = list.slice();
    var types = { quote: '估價單', invoice: '發票', receipt: '收據', delivery: '進貨單', other: '其他' };
    var h = '';
    EDIT.atts.forEach(function (a) {
        h += '<span class="tag-chip">' + esc(types[a.att_type] || '') + '｜' +
             '<a href="' + esc(a.url || '#') + '" target="_blank">' + esc(a.original_name || a.file_name) + '</a> ' +
             '<a href="javascript:;" class="att-del" data-id="' + a.att_id + '" style="color:#DD5138;">✕</a></span> ';
    });
    $('#attList').html(h || '<span class="hint">尚未上傳附件</span>');
}
$(document).on('click', '.att-del', function () {
    var id = $(this).data('id');
    if (!confirm('確定刪除這個附件？')) return;
    api('att_delete', { att_id: id }, 'POST').done(function () {
        EDIT.atts = EDIT.atts.filter(function (a) { return String(a.att_id) !== String(id); });
        EDIT.tempAtts = EDIT.tempAtts.filter(function (x) { return String(x) !== String(id); });
        renderAtts(EDIT.atts, true);
        if (CUR) openDetail(CUR.req_id);
    }).fail(fail);
});

/* ── 單據詳情 ─────────────────────────────── */
function openDetail(id) {
    api('req_detail', { req_id: id }).done(function (r) {
        CUR = r.req; renderDetail(r.req); openMask('mDetail');
    }).fail(fail);
}
function flowBar(q) {
    var waived = !!q.top_waived_by;
    var steps = [['x', '申請'], ['x', '主管簽核'], ['x', waived ? '免最高主管簽核' : '最高主管簽核'], ['x', '詢價'],
                 ['x', '下單'], ['x', '到貨'], ['x', '結案']];
    var order = { pending_sup: 1, pending_top: 2, submitted: 3, quoting: 3, quoted: 3, rejected: 1, approved: 4, ordered: 4, partial: 5, received: 5, closed: 6, canceled: 6 };
    if (q.status === 'rejected' && !parseInt(q.pre_reject, 10)) order.rejected = 3;
    if (parseInt(q.skip_quote, 10) === 1) steps[3][1] = '免詢價';
    var cur = order[q.status] === undefined ? 0 : order[q.status];
    var h = '';
    steps.forEach(function (s, i) {
        if (i) h += '<i class="fa fa-angle-right"></i>';
        h += '<span class="' + (i < cur ? 'dn' : (i === cur ? 'cur' : '')) + '">' + esc(s[1]) + '</span>';
    });
    if (q.status === 'rejected') h += ' <span class="pill rejected">已駁回：' + esc(q.reject_reason || '') + '</span>';
    return '<div class="flow">' + h + '</div>';
}
function renderDetail(q) {
    $('#dtTitle').text('採購單 ' + dispNo(q) + '　' + (q.title || ''));
    var types = { quote: '估價單', invoice: '發票', receipt: '收據', delivery: '進貨單', other: '其他' };
    var h = flowBar(q);
    // 簽核人（輪到自己簽主管／最高主管這一關）只看申請內容；採購實際、稅額、發票、付款等與簽核無關，不顯示
    var simple = !!(q.can && q.can.sign && ['pending_sup', 'pending_top'].indexOf(q.status) >= 0);
    var APPL = !!q.applicant_view;   // 單純申請採購者：只看申請內容、廠商、採購量與進度
    h += '<div class="pq-sec"><div class="pq-grid" style="margin:0;">' +
        fld('狀態', (parseInt(q.skip_quote, 10) === 1 && q.status === 'approved' ? '<span class="pill approved">免詢價</span>' : pill(q.status)) + (parseInt(q.is_urgent, 10) ? ' <span class="urg">急件</span>' : '')) +
        fld('用途', q.purpose_type
            ? '<b>' + esc(ppTypeName(q.purpose_type)) + '</b>' + (ppRest(q.purpose_type, q.purpose_label) ? '　' + esc(ppRest(q.purpose_type, q.purpose_label)) : '')
            : '<span class="hint">未指定</span>') +
        (q.vehicle_mileage ? fld('里程數', esc(String(q.vehicle_mileage).replace(/\B(?=(\d{3})+(?!\d))/g, ',')) + ' 公里' + (q.vehicle_mileage_date ? '　(' + esc(q.vehicle_mileage_date.replace(/-/g, '.')) + ')' : '')) : '') +
        fld('申請人', esc(q.requester_name) + '／' + esc(q.dept_name || '') + (q.proxy_by_name ? ' <span class="urg" style="background:#F0A24B;color:#fff;">補單：' + esc(q.proxy_by_name) + '</span>' : '')) +
        fld('申請日', esc(applyDateOf(q)) + backTagHtml(q) + (isBackfill(q) ? ' <span class="hint">（建立於 ' + esc(String(q.Created_At || '').substr(0, 16)) + '）</span>' : '')) + fld('希望到貨日', q.need_date || '—') +
        fld('廠商', q.masked_vendor ? '＊＊＊' : esc(q.vendor_name || '—')) +
        ((simple || APPL) ? '' : fld('稅別', esc(META.tax_types[q.tax_type] || '')) +
        fld('未稅小計', '<span class="money">' + money(q.subtotal) + '</span>') +
        fld('稅額', '<span class="money">' + money(q.tax_amount) + '</span>') +
        fld('含稅總額', '<b class="money" style="font-size:16px;color:#8A5A2B;">' + money(q.grand_total) + '</b>')) +
        (APPL ? '' : fld('簽核', (['pending_sup', 'pending_top'].indexOf(q.status) >= 0
            ? '<b>' + esc(META.statuses[q.status]) + '</b>' + (q.pending_signers ? '（待簽：' + esc(q.pending_signers) + '）' : '')
            : (q.need_levels > 0 ? '需 ' + q.need_levels + ' 層，已完成 ' + q.level_done + ' 層' + (q.pending_signers ? '（待簽：' + esc(q.pending_signers) + '）' : '')
               : (parseInt(q.skip_quote, 10) === 1 ? '免詢價' : '主管／最高主管簽核流程'))) +
            (q.top_waived_by ? '<div class="hint" style="color:#8A4A0F;">不須最高主管簽核：' + esc(q.top_waived_name || '') + ' 於 ' + esc(dotDate(q.top_waived_at)) + ' ' + esc(String(q.top_waived_at || '').substr(11, 5)) + ' 設定</div>' : ''))) +
        (q.designated_vendor_name ? fld('指定廠商', esc(q.designated_vendor_name)) : '') +
        ((simple || APPL) ? '' : fld('採購', esc(q.buyer_name || '—')) + fld('預計到貨', q.expected_date || '—') +
        (q.quote_valid_until ? fld('報價有效期限', esc(dotDate(q.quote_valid_until))) : '') +
        (q.invoice_method ? fld('發票方式', esc(q.invoice_method)) : '') +
        (q.deposit_amount !== null && q.deposit_amount !== undefined && parseFloat(q.deposit_amount) > 0 ? fld('訂金', '<span class="money">' + money(q.deposit_amount) + '</span>') : '') +
        (q.quote_note ? fld('詢價備註', '<span style="white-space:pre-wrap;">' + esc(q.quote_note) + '</span>') : '') +
        fld('發票', q.masked_vendor ? '＊＊＊' : esc(q.invoice_no || (q.invoice_method === '無發票' ? '無發票' : '—')) + (q.invoice_date ? '（' + q.invoice_date + '）' : '')) +
        fld('付款', q.masked_vendor ? '＊＊＊'
            : '<span class="pill ' + (q.pay_status === 'paid' ? 'paid' : 'unpaid') + '">' +
              (q.pay_status === 'paid' ? '已付' : '未付') + '</span> ' + esc(q.pay_date || '') + ' ' + esc(q.pay_method || ''))) +
        '</div>' + (q.reason ? '<div class="hint" style="margin-top:6px;">事由：' + esc(q.reason) + '</div>' : '') + '</div>';

    if (APPL) {
        var vend = q.vendor_name ? esc(q.vendor_name) : '<span class="hint">—</span>';
        h += '<div class="pq-wrap"><table class="pq-table"><thead><tr><th>申請內容</th><th>規格</th><th>數量</th><th>單位</th><th>備註</th>' +
             '<th>廠商</th><th>採購量</th><th>進度</th></tr></thead><tbody>';
        q.items.forEach(function (it) {
            var bq = (it.buy_qty === null || it.buy_qty === undefined || it.buy_qty === '') ? it.qty_requested : it.buy_qty;
            var got = parseFloat(it.qty_received) || 0, need = parseFloat(bq) || 0, prog;
            if (got > 0 && need > 0 && got >= need) prog = '<span class="pill received">已到貨</span>';
            else if (got > 0) prog = '<span class="pill partial">部分到貨 ' + nz(got) + '/' + nz(bq) + '</span>';
            else prog = pill(q.status);
            h += '<tr><td class="l">' + esc(it.item_name) + (parseInt(it.is_urgent, 10) ? ' <span class="urg">急</span>' : '') + '</td>' +
                 '<td class="l">' + esc(it.spec_text || '') + '</td><td class="r">' + nz(it.qty_requested) + '</td><td>' + esc(it.unit_label || '') + '</td>' +
                 '<td class="l">' + esc(it.remark || '') + '</td><td class="l">' + vend + '</td>' +
                 '<td class="r">' + nz(bq) + '</td><td>' + prog + '</td></tr>';
        });
        h += '</tbody></table></div>';
    } else if (simple) {
        // 簽核人檢視：只列申請內容；單價／小計有填才顯示；用途「同單頭」直接帶出表頭用途與事由
        var hasPrice = q.items.some(function (it) { return it.unit_price !== null && it.unit_price !== undefined && parseFloat(it.unit_price) > 0; });
        var hdrPurpose = (q.purpose_type ? esc(ppTypeName(q.purpose_type)) + (ppRest(q.purpose_type, q.purpose_label) ? '　' + esc(ppRest(q.purpose_type, q.purpose_label)) : '') : '')
                       + (q.reason ? '<div class="hint">備註：' + esc(q.reason) + '</div>' : '');
        h += '<div class="pq-wrap"><table class="pq-table"><thead><tr><th>品名</th><th>規格</th><th>數量</th><th>單位</th>' +
             (hasPrice ? '<th>單價</th><th>小計</th>' : '') + '<th>備註</th><th>用途</th></tr></thead><tbody>';
        q.items.forEach(function (it) {
            h += '<tr><td class="l">' + esc(it.item_name) + (parseInt(it.is_urgent, 10) ? ' <span class="urg">急</span>' : '') + itemTags(it) + '</td>' +
                 '<td class="l">' + esc(it.spec_text || '') + '</td><td class="r">' + nz(it.qty_requested) + '</td><td>' + esc(it.unit_label || '') + '</td>' +
                 (hasPrice ? '<td class="r money">' + (it.unit_price === null || !parseFloat(it.unit_price) ? '—' : money(it.unit_price)) + '</td>' +
                             '<td class="r money">' + (it.amount === null || !parseFloat(it.amount) ? '—' : money(it.amount)) + '</td>' : '') +
                 '<td class="l">' + esc(it.remark || '') + '</td>' +
                 '<td class="l">' + (it.purpose_type ? esc(ppTypeName(it.purpose_type) + (ppRest(it.purpose_type, it.purpose_label) ? '：' + ppRest(it.purpose_type, it.purpose_label) : '')) : hdrPurpose) + '</td></tr>';
        });
        h += '</tbody></table></div>';
        if (hasPrice && q.grand_total !== null && parseFloat(q.grand_total) > 0)
            h += '<div class="pq-sec" style="margin-top:8px;text-align:right;font-size:14px;color:#5b3a1e;">含稅總額 <b class="money" style="font-size:17px;color:#8A5A2B;">' + money(q.grand_total) + '</b></div>';
    } else {
    h += '<div class="pq-wrap"><table class="pq-table"><thead>' +
         '<tr><th colspan="4" style="background:#F3E2C7;">申請內容</th>' +
         '<th colspan="4" style="background:var(--pq-soft);">採購實際</th>' +
         '<th colspan="6"></th></tr>' +
         '<tr><th>品名</th><th>規格</th><th>數量</th><th>單位</th>' +
         '<th>採購料號</th><th>實際品名／規格</th><th>數量</th><th>單價</th>' +
         '<th>小計</th><th>到貨處理</th><th>已到貨</th><th>儲位</th><th>備註</th><th>用途</th></tr></thead><tbody>';
    q.items.forEach(function (it) {
        // 申請內容與採購實際並列；採購沒改的欄位顯示「同申請」，一眼看得出買到的是不是他要的
        var bn = it.buy_item_name || '', bs = it.buy_spec_text || '';
        var bothSame = (!bn && !bs);
        h += '<tr><td class="l">' + esc(it.item_name) + (parseInt(it.is_urgent, 10) ? ' <span class="urg">急</span>' : '') + itemTags(it) + '</td>' +
             '<td class="l">' + esc(it.spec_text || '') + '</td>' +
             '<td class="r">' + nz(it.qty_requested) + '</td><td>' + esc(it.unit_label || '') + '</td>' +
             '<td>' + esc(it.buy_spec_code || it.spec_code || '（未綁定）') + '</td>' +
             '<td class="l">' + (bothSame ? '<span class="hint">同申請</span>'
                 : esc(bn || it.item_name) + (bs ? '／' + esc(bs) : '')) + '</td>' +
             '<td class="r">' + (it.buy_qty === null || it.buy_qty === undefined || it.buy_qty === ''
                 ? '<span class="hint">同申請</span>' : nz(it.buy_qty)) + '</td>' +
             '<td class="r money">' + (it.unit_price === null ? '—' : money(it.unit_price)) + '</td>' +
             '<td class="r money">' + (it.amount === null ? '—' : money(it.amount)) + '</td>' +
             '<td>' + esc(META.receive_modes[it.receive_mode] || '') + '</td>' +
             '<td class="r">' + nz(it.qty_received) + '</td><td>' + esc(it.location_code || '') + '</td>' +
             '<td class="l">' + esc(it.remark || '') +
                 (it.buy_remark ? '<br><span class="hint">採購：' + esc(it.buy_remark) + '</span>' : '') + '</td>' +
             '<td class="l">' + (it.purpose_type
                 ? esc(ppTypeName(it.purpose_type) + (ppRest(it.purpose_type, it.purpose_label) ? '：' + ppRest(it.purpose_type, it.purpose_label) : ''))
                 : '<span class="hint">同單頭</span>') + '</td></tr>';
    });
    h += '</tbody></table></div>';
    }   // end if (simple) else
    // 金額核對：總金額 未稅 稅額 含稅（含稅可能有人工調整）
    if (!simple && !APPL && !q.masked_vendor && q.grand_total !== null && q.grand_total !== undefined) {
        var adjN = parseFloat(q.total_adjust) || 0;
        h += '<div class="pq-sec" style="margin-top:8px;text-align:right;font-size:14px;color:#5b3a1e;">' +
             '未稅 <b class="money">' + money(q.subtotal) + '</b>　稅額 <b class="money">' + money(q.tax_amount) + '</b>' +
             (adjN ? '　調整 <b class="money">' + (adjN > 0 ? '+' : '') + money(adjN) + '</b>' : '') +
             '　含稅總額 <b class="money" style="font-size:17px;color:#8A5A2B;">' + money(q.grand_total) + '</b></div>';
    }

    if (q.receipts && q.receipts.length) {
        var canUndo = q.can.receipt_edit && !parseInt(q.acc_locked, 10);   // 已全數到貨的單也要能修改／撤銷
        var svc = q.receipts.filter(function (rc) { return rc.receive_mode === 'service'; });
        var gen = q.receipts.filter(function (rc) { return rc.receive_mode !== 'service'; });
        var undoBtn = function (rc) { return canUndo ? '<td style="white-space:nowrap;"><a href="javascript:;" class="rc-edit" data-key="' + esc(rc.Created_At + '|' + rc.Created_By) + '" style="color:#8A5A2B;">修改</a>　<a href="javascript:;" class="rc-undo" data-id="' + rc.rcpt_id + '" style="color:#DD5138;">撤銷</a></td>' : ''; };
        // 保養／維修（服務完成）：不是「收到貨」，記的是「哪台車／機台、哪天、做了什麼」＋下面的項目，所以合併成一張紀錄
        if (svc.length) {
            var tgt = q.purpose_label || '';
            if (!tgt) { q.items.some(function (it) { if (it.purpose_label) { tgt = it.purpose_label; return true; } return false; }); }
            var mt = q.purpose_type ? ppTypeName(q.purpose_type) : '';
            var d0 = svc[0].rcpt_date, v0 = svc[0].vendor_name || q.vendor_name || '';
            var erp0 = ''; svc.forEach(function (rc) { if (rc.erp_rcpt_no) erp0 = rc.erp_rcpt_no; });
            h += '<div class="pq-sec" style="margin-top:10px;"><h5>保養／維修紀錄</h5>' +
                 '<div style="font-size:13px;color:#5b3a1e;margin-bottom:6px;">' +
                 '<b>' + esc(tgt || mt || '—') + '</b>　完成日 ' + esc(String(d0).replace(/-/g, '.')) +
                 (v0 ? '　廠商 ' + esc(v0) : '') + (q.vehicle_mileage ? '　里程 ' + esc(String(q.vehicle_mileage).replace(/\B(?=(\d{3})+(?!\d))/g, ',')) + ' 公里' : '') +
                 (erp0 ? '　ERP 進貨單 ' + esc(erp0) : '') + '</div>' +
                 '<div class="pq-wrap"><table class="pq-table"><thead><tr><th>項目</th><th>規格</th><th>數量</th><th>單價</th><th>小計</th><th>備註</th>' + (canUndo ? '<th></th>' : '') + '</tr></thead><tbody>';
            svc.forEach(function (rc) {
                var it = null; q.items.forEach(function (x) { if (String(x.pr_item_id) === String(rc.pr_item_id)) it = x; });
                h += '<tr><td class="l">' + esc(it ? (it.buy_item_name || it.item_name) : '') + '</td><td class="l">' + esc(it ? (it.buy_spec_text || it.spec_text || '') : '') + '</td>' +
                     '<td class="r">' + nz(rc.qty) + '</td><td class="r money">' + (it && it.unit_price !== null ? money(it.unit_price) : '—') + '</td>' +
                     '<td class="r money">' + (it && it.unit_price !== null ? money(Math.round(parseFloat(rc.qty) * parseFloat(it.unit_price) * 100) / 100) : '—') + '</td>' +
                     '<td class="l">' + esc(rc.remark || '') + '</td>' + undoBtn(rc) + '</tr>';
            });
            h += '</tbody></table></div></div>';
        }
        if (gen.length) {
            h += '<div class="pq-sec" style="margin-top:10px;"><h5>到貨紀錄</h5><div class="pq-wrap"><table class="pq-table">' +
                 '<thead><tr><th>日期</th><th>廠商</th><th>ERP 進貨單</th><th>數量</th><th>處理方式</th><th>儲位</th><th>交付對象</th><th>登錄人</th><th>備註</th>' + (canUndo ? '<th></th>' : '') + '</tr></thead><tbody>';
            gen.forEach(function (rc) {
                h += '<tr><td>' + esc(rc.rcpt_date) + '</td><td class="l">' + esc(rc.vendor_name || '') + '</td><td>' + esc(rc.erp_rcpt_no || '') + '</td>' +
                     '<td class="r">' + nz(rc.qty) + '</td>' +
                     '<td>' + esc(META.receive_modes[rc.receive_mode] || '') + '</td><td>' + esc(rc.location_code || '') + '</td>' +
                     '<td>' + esc(rc.receiver_name || '') + '</td><td>' + esc(rc.created_name || '') + '</td>' +
                     '<td class="l">' + esc(rc.remark || '') + '</td>' + undoBtn(rc) + '</tr>';
            });
            h += '</tbody></table></div></div>';
        }
        if (parseInt(q.acc_locked, 10)) h += '<div class="hint" style="margin-top:4px;">這張單已進入對帳並鎖帳，到貨與金額不可修改（要改請會計先解鎖該月對帳）。</div>';
    }
    h += quotesSection(q);
    if (q.sign_notes && q.sign_notes.length) {
        h += '<div class="pq-sec"><h5>簽核人逐項備註</h5><div class="pq-wrap"><table class="pq-table"><thead><tr><th>品項</th><th>關卡</th><th>簽核人</th><th>時間</th><th>備註</th></tr></thead><tbody>';
        q.sign_notes.forEach(function (n) {
            var nm = ''; (q.items || []).forEach(function (x) { if (String(x.pr_item_id) === String(n.pr_item_id)) nm = x.item_name; });
            h += '<tr><td class="l">' + esc(nm) + '</td><td>' + esc(apprLvName(n.level_key)) + '</td><td>' + esc(n.user_name || '') +
                 '</td><td>' + esc(dotDate(n.Created_At)) + '</td><td class="l">' + esc(n.note) + '</td></tr>';
        });
        h += '</tbody></table></div></div>';
    }
    if (APPL && q.approvals && q.approvals.length) {
        // 單純申請人：簽核紀錄只用一行行簡述（關卡／簽核人／結果／日期），駁回才附原因
        h += '<div class="pq-sec"><h5>簽核紀錄</h5>';
        q.approvals.forEach(function (a) {
            var ok = a.status === 'approved', rj = a.status === 'rejected';
            h += '<div style="font-size:13px;color:#5b3a1e;padding:2px 0;">' +
                 (ok ? '✔' : rj ? '✘' : '⏳') + ' ' + esc(apprLvName(a.level)) + '：' +
                 (a.approver_name ? esc(a.approver_name) + ' ' : '') + (ok ? '已核准' : rj ? '已駁回' : '待簽核') +
                 (a.decided_at ? '　<span class="hint">' + esc(dotDate(a.decided_at)) + '</span>' : '') +
                 (rj && a.note ? '　<span style="color:#DD5138;">' + esc(a.note) + '</span>' : '') + '</div>';
        });
        h += '</div>';
    } else if (q.approvals && q.approvals.length) {
        h += '<div class="pq-sec"><h5>簽核紀錄</h5><div class="pq-wrap"><table class="pq-table">' +
             '<thead><tr><th>關卡</th><th>結果</th><th>簽核人</th><th>時間</th><th>意見</th></tr></thead><tbody>';
        q.approvals.forEach(function (a) {
            h += '<tr><td>' + esc(apprLvName(a.level)) + '</td><td>' +
                 (a.status === 'approved' ? '<span class="pill received">核准</span>' :
                  a.status === 'rejected' ? '<span class="pill rejected">駁回</span>' : '<span class="pill quoted">待簽</span>') +
                 '</td><td>' + esc(a.approver_name || '') + '</td><td>' + esc(a.decided_at || '') + '</td>' +
                 '<td class="l">' + esc(a.note || '') + '</td></tr>';
        });
        h += '</tbody></table></div></div>';
    }
    var ah = '';
    (q.attachments || []).forEach(function (a) {
        ah += '<span class="tag-chip">' + esc(types[a.att_type] || '') + '｜<a href="' + esc(a.url) + '" target="_blank">' +
              esc(a.original_name || a.file_name) + '</a></span> ';
    });
    // 到貨之後仍可補傳附件（進貨單／送貨單／發票／收據…），採購、會計、管理員可用
    var canLateAtt = (q.receipts && q.receipts.length) && META.perms && (META.perms.canBuy || META.perms.canAdmin || META.perms.canApply) && !q.applicant_view;
    if (canLateAtt) {
        ah += '<div style="margin-top:8px;"><span class="hint">到貨後補傳：</span> ' +
              '<select id="dtAttType" style="height:28px;"><option value="delivery">進貨單</option><option value="invoice">發票</option><option value="receipt">收據</option><option value="other">其他</option></select> ' +
              '<input type="file" id="dtAttFile" multiple> <button class="pq-btn warm" id="dtAttGo"><i class="fa fa-upload"></i> 上傳</button> <span id="dtAttHint" class="hint"></span></div>';
    }
    h += '<div class="pq-sec"><h5>附件</h5>' + (ah || '<span class="hint">無</span>') + '</div>';
    $('#dtBody').html(h);

    var f = '<button class="pq-btn" onclick="closeMask(\'mDetail\')">關閉</button> ';
    if (!q.applicant_view) f += '<button class="pq-btn" id="dtPrint"><i class="fa fa-print"></i> 列印</button> ';   // 單純申請人不提供列印
    if (q.can.edit)    f += '<button class="pq-btn" id="dtEdit">修改申請</button> ';
    if (q.can.delete)  f += '<button class="pq-btn danger" id="dtDel">刪除</button> ';
    if (q.can.quote_send) f += '<button class="pq-btn warm" id="dtQuoteSend" title="所有廠商都詢完後，把詢價資料一次送最高主管，由主管挑選採用哪一家"><i class="fa fa-paper-plane"></i> 詢價送簽</button> ';
    if (q.can.quote)   f += '<button class="pq-btn warm" id="dtQuote"><i class="fa fa-usd"></i> ' + ((q.quotes || []).length ? '再新增一家詢價' : '詢價填金額') + '</button> ' +
                            '<button class="pq-btn" id="dtSkipQuote" title="不用詢價：以申請人預估單價（沒填就是 0）直接核價"><i class="fa fa-forward"></i> 免詢價，直接核價</button> ';
    if (q.can.sign)    f += '<button class="pq-btn warm" id="dtSign"><i class="fa fa-pencil-square-o"></i> 簽核</button> ';
    if (q.can.waive_top) f += '<button class="pq-btn" id="dtWaive" title="設定後不需最高主管簽核，會留下設定人與時間"><i class="fa fa-fast-forward"></i> 設為免最高主管簽核</button> ';
    if (q.can.order)   f += '<button class="pq-btn warm" id="dtOrder"><i class="fa fa-shopping-cart"></i> 已下單（有向廠商訂貨才需要）</button> ';
    if (q.can.receive) f += '<button class="pq-btn warm" id="dtRecv"><i class="fa fa-truck"></i> ' + (q.status === 'approved' ? '直接登錄到貨（沒有訂貨）' : '登錄到貨') + '</button> ';
    if (q.can.amend && q.receipts && q.receipts.length) f += '<button class="pq-btn" id="dtAmend" title="更正各品項單價或含稅總額（對帳鎖帳前都可修改）"><i class="fa fa-pencil"></i> 修改金額</button> ';
    if (q.can.account) f += '<button class="pq-btn" id="dtAcct"><i class="fa fa-file-text"></i> 發票</button> ';
    // 已有發票與廠商：給會計一個直接開傳票的入口（開到傳票頁，條件已帶好；權限由傳票頁自己把關）
    if (q.invoice_no && q.invoice_date && q.vendor_id && !q.masked_vendor && META.perms && (META.perms.canBuy || META.perms.canAdmin)) {
        var isCash = (q.settle_mode === 'CASH');
        f += '<a class="pq-btn warm" target="_blank" rel="noopener"' +
             (isCash ? ' onclick="return confirm(\'這張單的結帳方式被判為現金／零用金（' + esc(q.settle_reason || '').replace(/\'/g, '') + '），不進應付，傳票頁會找不到明細。\\n\\n要開應付傳票請先由會計在「對帳作業」的現金／零用金清單改判為月結。\\n仍要前往傳票頁嗎？\');"' : '') +
             ' href="../ACC/voucher.php?side=ap&bm=' + encodeURIComponent(String(q.invoice_date).substr(0, 7)) +
             '&party=' + encodeURIComponent(q.vendor_id) + '&inv=' + encodeURIComponent(q.invoice_no) + '&idate=' + encodeURIComponent(q.invoice_date) +
             '"><i class="fa fa-file-text-o"></i> 開傳票（會計）</a> ';
    }
    if (q.can.close)   f += '<button class="pq-btn" id="dtClose">結案</button> ';
    $('#dtFoot').html(f);
}
/** 顯示用單號：有登錄 ERP 進貨單號就用它（req_no 是系統內部鍵、附件資料夾依它，不改存值） */
function dispNo(x) {
    var e = x.erp_nos;
    if (!e && x.receipts) { var a = []; x.receipts.forEach(function (rc) { if (rc.erp_rcpt_no && a.indexOf(rc.erp_rcpt_no) < 0) a.push(rc.erp_rcpt_no); }); e = a.join('、'); }
    return e || x.req_no;
}
function fld(l, v) { return '<div class="pq-fld"><label>' + esc(l) + '</label><div style="font-size:13px;color:#5b3a1e;">' + v + '</div></div>'; }

$(document).on('click', '#dtAttGo', function () {
    var el = document.getElementById('dtAttFile'), files = el && el.files ? Array.prototype.slice.call(el.files) : [];
    if (!files.length) { $('#dtAttHint').text('請先選擇檔案').css('color', '#DD5138'); return; }
    var type = $('#dtAttType').val() || 'other', done = 0, bad = [], reqId = CUR.req_id;
    files.forEach(function (file) {
        var fd = new FormData();
        fd.append('action', 'att_upload'); fd.append('req_id', reqId); fd.append('att_type', type); fd.append('file', file);
        $.ajax({ url: API, type: 'POST', data: fd, processData: false, contentType: false, dataType: 'json' }).done(function (r) {
            if (!r.ok) bad.push(file.name + '（' + r.error + '）');
        }).fail(function () { bad.push(file.name); }).always(function () {
            if (++done < files.length) return;
            if (bad.length) { $('#dtAttHint').text('失敗：' + bad.join('、')).css('color', '#DD5138'); }
            if (typeof openDetail === 'function') openDetail(reqId);   // 重新載入明細，附件清單即時更新
        });
    });
});
$(document).on('click', '#dtEdit', function () { closeMask('mDetail'); openReq(CUR.req_id); });
$(document).on('click', '#dtDel', function () { DELID = CUR.req_id; $('#delWho').text('單號 ' + dispNo(CUR));
    $('#delReason').val(''); openMask('mDel'); });
$(document).on('click', '#dtQuote', function () { closeMask('mDetail'); openQuote(); });
$(document).on('click', '.q-edit', function () { closeMask('mDetail'); openQuote($(this).data('id')); });
$(document).on('click', '.q-del', function () {
    if (!confirm('刪除這筆詢價（含附件）？')) return;
    api('quote_delete', { quote_id: $(this).data('id') }, 'POST').done(function () { reload(); openDetail(CUR.req_id); }).fail(fail);
});
$(document).on('click', '.q-att-del', function () {
    if (!confirm('刪除這個附件？')) return;
    var $c = $(this).closest('.tag-chip');
    api('att_delete', { att_id: $(this).data('id') }, 'POST').done(function () { $c.remove(); }).fail(fail);
});
$(document).on('click', '#dtQuoteSend', function () {
    if (!confirm('確定詢價完畢，把所有詢價資料送出給最高主管？\n（金額未達門檻時會直接採用最便宜的報價，不需簽核）')) return;
    api('quote_send', { req_id: CUR.req_id }, 'POST').done(function (r) {
        closeMask('mDetail'); reload(); loadBadges();
        alert(r.need_sign ? '已送出給最高主管，由主管挑選採用的廠商。'
                          : '金額未達簽核門檻，已直接採用最便宜的報價，可下單。' + ((r.split || []).length ? '\n不同廠商已拆成：' + r.split.join('、') : ''));
    }).fail(fail);
});
// 詢價紀錄＋比價（每個品項最便宜的排最前面並標示，其他廠商報價也列出來給主管比較）
function quotesSection(q, pickMode) {
    var Q = q.quotes || []; if (!Q.length) return '';
    var editable = q.can && q.can.quote && ['quoting', 'submitted', 'rejected'].indexOf(q.status) >= 0;
    var h = '<div class="pq-sec"><h5>詢價紀錄（共 ' + Q.length + ' 家）</h5><div class="pq-wrap"><table class="pq-table"><thead><tr><th>廠商</th><th>含稅小計</th><th>稅別</th><th>付款</th><th>發票</th><th>訂金</th><th>有效期限</th><th>預計到貨</th><th>備註</th><th>附件</th>' + (editable ? '<th></th>' : '') + '</tr></thead><tbody>';
    Q.forEach(function (x) {
        h += '<tr><td class="l"><b>' + esc(x.vendor_name || '') + '</b></td><td class="r money">' + money(x.grand_total) + '</td>' +
             '<td>' + esc((META.tax_types || {})[x.tax_type] || '') + '</td><td>' + esc(x.pay_method || '') + '</td><td>' + esc(x.invoice_method || '') + '</td>' +
             '<td class="r">' + (x.deposit_amount !== null && parseFloat(x.deposit_amount) > 0 ? money(x.deposit_amount) : '') + '</td>' +
             '<td>' + esc(dotDate(x.quote_valid_until)) + '</td><td>' + esc(dotDate(x.expected_date)) + '</td>' +
             '<td class="l" style="white-space:pre-wrap;">' + esc(x.quote_note || '') + '</td>' +
             '<td class="l">' + ((x.atts || []).map(function (a) { return '<a href="' + esc(a.url) + '" target="_blank">' + esc(a.original_name || a.file_name) + '</a>'; }).join('<br>') || '<span class="hint">—</span>') + '</td>' +
             (editable ? '<td><button class="pq-btn q-edit" data-id="' + x.quote_id + '">修改</button> <button class="pq-btn danger q-del" data-id="' + x.quote_id + '">刪除</button></td>' : '') + '</tr>';
    });
    h += '</tbody></table></div>';
    // 逐品項比價：最低價在前（綠底），其他廠商報價接在後面
    h += '<div class="pq-wrap" style="margin-top:8px;"><table class="pq-table"><thead><tr><th>品項</th><th>最低報價</th><th>其他廠商報價</th></tr></thead><tbody>';
    (q.items || []).forEach(function (it) {
        var offers = [];
        Q.forEach(function (x) { (x.items || []).forEach(function (qi) { if (String(qi.pr_item_id) === String(it.pr_item_id)) offers.push({ q: x, qi: qi }); }); });
        offers.sort(function (a, b) { return parseFloat(a.qi.unit_price) - parseFloat(b.qi.unit_price); });
        var fmt = function (o) { return esc(o.q.vendor_name || '') + '　單價 ' + money(o.qi.unit_price) + '　小計 ' + money(o.qi.amount) + (parseInt(o.qi.adopted, 10) ? ' ✔採用' : ''); };
        h += '<tr><td class="l">' + esc(it.item_name) + ' <span class="hint">× ' + nz(it.qty_requested) + '</span></td>' +
             '<td class="l">' + (offers.length ? '<span class="q-cheap">' + fmt(offers[0]) + '</span>' : '<span class="hint">尚無報價</span>') + '</td>' +
             '<td class="l">' + (offers.slice(1).map(function (o) { return '<span class="q-other">' + fmt(o) + '</span>'; }).join('') || '<span class="hint">—</span>') + '</td></tr>';
    });
    return h + '</tbody></table></div></div>';
}
// 免詢價：以申請人的預估單價直接算總額並進入簽核流程（金額沒填就是 0，依用途／門檻可能直接核准）
$(document).on('click', '#dtSkipQuote', function () {
    if (!confirm('不經詢價，直接以申請人預估單價核價？\n（預估單價沒填的品項金額會是 0；之後仍可在到貨後補發票與付款資料）')) return;
    var prices = (CUR.items || []).map(function (it) {
        return { pr_item_id: it.pr_item_id, unit_price: it.est_price === null || it.est_price === undefined ? '' : it.est_price,
                 receive_mode: it.receive_mode || 'stock', location_id: it.location_id || 0 };
    });
    api('save_quote', { req_id: CUR.req_id, tax_type: 'taxable', skip_quote: '1', prices: JSON.stringify(prices) }, 'POST').done(function (r) {
        closeMask('mDetail'); reload(); loadBadges();
        alert(r.status === 'approved' ? '已免詢價，可直接下單或登錄到貨' : '已送出簽核');
    }).fail(fail);
});
/* ── 列印（單張採購單）：A4 獨立文件，不再連同背後的清單一起印 ──
   依 ai-rules/16：公司全名、表頭取綁定的 AS 文件名稱、頁碼左下（多頁才印）、AS 編號右下；
   依 ai-rules/28：用 Blob＋noopener 開獨立分頁，資料此時已備好所以可同步開（不會被擋彈出視窗） */
function dotDate(s) { return String(s || '').substr(0, 10).replace(/-/g, '.'); }
function cssStr(s) { return String(s || '').replace(/\\/g, '\\\\').replace(/"/g, '\\"'); }
$(document).on('click', '#dtPrint', function () {
    var q = CUR; if (!q) return;
    var pm = q.print_meta || {};
    var title = pm.doc_name || (META.print_header ? String(META.print_header).replace(/^.*[\s　]/, '') : '') || '採購申請單';
    var showAmt = q.grand_total !== null && q.grand_total !== undefined;
    var T = function (l, v) { return '<td class="k">' + esc(l) + '</td><td>' + v + '</td>'; };
    var h = '<div class="co">' + esc(pm.company || '') + '</div><div class="ti">' + esc(title) + '</div>' +
        '<table class="g"><tr>' + T('單號', esc(dispNo(q))) + T('狀態', esc((META.statuses || {})[q.status] || q.status)) + '</tr>' +
        '<tr>' + T('申請日期', esc(dotDate(applyDateOf(q))) + (isBackfill(q) ? '　<b>【補單】</b>' : '')) +
        T('希望到貨日', esc(dotDate(q.need_date) || '—')) + '</tr>' +
        '<tr>' + T('申請人／部門', esc(q.requester_name || '') + '／' + esc(q.dept_name || '') + (q.proxy_by_name ? '（' + esc(q.proxy_by_name) + ' 補單）' : '')) +
        T('用途', q.purpose_type ? (q.purpose_label && String(q.purpose_label).indexOf(ppTypeName(q.purpose_type)) === 0 ? esc(q.purpose_label) : esc(ppTypeName(q.purpose_type)) + (q.purpose_label ? '：' + esc(q.purpose_label) : '')) : '—') + '</tr>' +
        '<tr>' + T('採購', esc(q.buyer_name || '—')) + T('廠商', q.masked_vendor ? '＊＊＊' : esc(q.vendor_name || '—') + (q.designated_vendor_name ? '　（指定：' + esc(q.designated_vendor_name) + '）' : '')) + '</tr>' +
        (q.vehicle_mileage ? '<tr>' + T('里程數', esc(String(q.vehicle_mileage).replace(/\B(?=(\d{3})+(?!\d))/g, ',')) + ' 公里') +
            T('到貨日', esc(dotDate(q.vehicle_mileage_date))) + '</tr>' : '') +
        (q.reason ? '<tr>' + T('補充說明', esc(q.reason)).replace('<td>', '<td colspan="3">') + '</tr>' : '') + '</table>';
    var anyStock = (q.items || []).some(function (it) { return stockText(it) !== ''; });
    h += '<table class="d"><thead><tr><th style="width:3%;">#</th><th>品名</th><th>規格</th>' + (anyStock ? '<th>庫存／儲位</th>' : '') +
         '<th>數量</th><th>單位</th>' +
         (showAmt ? '<th>單價</th><th>小計</th>' : '') + '<th>到貨處理</th><th>已到貨</th><th>備註</th></tr></thead><tbody>';
    (q.items || []).forEach(function (it, i) {
        var nm = it.buy_item_name || it.item_name, sp = it.buy_spec_text || it.spec_text || '';
        var qty = (it.buy_qty === null || it.buy_qty === undefined || it.buy_qty === '') ? it.qty_requested : it.buy_qty;
        h += '<tr><td>' + (i + 1) + '</td><td class="l">' + esc(nm) + (it.designated_vendor_name ? '<br>（指定：' + esc(it.designated_vendor_name) + '）' : '') +
             (parseInt(it.added_at_receive, 10) === 1 ? '<br>（到貨時新增）' : '') + '</td><td class="l">' + esc(sp) + '</td>' +
             (anyStock ? '<td class="l">' + esc(stockText(it).replace(/^庫存 /, '')) + '</td>' : '') + '<td class="r">' + nz(qty) +
             '</td><td>' + esc(it.unit_label || '') + '</td>' +
             (showAmt ? '<td class="r">' + (it.unit_price === null ? '' : money(it.unit_price)) + '</td><td class="r">' + (it.amount === null ? '' : money(it.amount)) + '</td>' : '') +
             '<td>' + esc((META.receive_modes || {})[it.receive_mode] || '') + '</td><td class="r">' + nz(it.qty_received) +
             '</td><td class="l">' + esc(it.remark || '') + '</td></tr>';
    });
    h += '</tbody></table>';
    if (showAmt) h += '<div class="tot">未稅 ' + money(q.subtotal) + '　稅額 ' + money(q.tax_amount) + '　<b>含稅總額 ' + money(q.grand_total) + '</b></div>';
    if (q.receipts && q.receipts.length) {
        h += '<div class="sec">到貨紀錄</div><table class="d"><thead><tr><th>日期</th><th>數量</th><th>處理方式</th><th>交付對象</th><th>備註</th></tr></thead><tbody>';
        q.receipts.forEach(function (rc) {
            h += '<tr><td>' + esc(dotDate(rc.rcpt_date)) + '</td><td class="r">' + nz(rc.qty) + '</td><td>' + esc((META.receive_modes || {})[rc.receive_mode] || '') +
                 '</td><td>' + esc(rc.receiver_name || '') + '</td><td class="l">' + esc(rc.remark || '') + '</td></tr>';
        });
        h += '</tbody></table>';
    }
    if (q.approvals && q.approvals.length) {
        h += '<div class="sec">簽核紀錄</div><table class="d"><thead><tr><th>關卡</th><th>結果</th><th>簽核人</th><th>日期</th><th>意見</th></tr></thead><tbody>';
        q.approvals.forEach(function (a) {
            h += '<tr><td>' + esc(apprLvName(a.level)) + '</td><td>' + (a.status === 'approved' ? '核准' : a.status === 'rejected' ? '駁回' : '待簽') + '</td><td>' +
                 esc(a.approver_name || '') + '</td><td>' + esc(dotDate(a.decided_at)) + '</td><td class="l">' + esc(a.note || '') + '</td></tr>';
        });
        h += '</tbody></table>';
    }
    h += '<div class="foot">列印：' + esc($('#rWho').val() || '') + '　' + dotDate(META.today) + '</div>';
    var css = '@page{size:A4 landscape;margin:12mm 12mm 18mm;' +
        (pm.doc_no ? '@bottom-right{content:"' + cssStr(pm.doc_no) + '";font-size:11px;color:#333;}' : '') + '}' +
        '*{box-sizing:border-box;}body{margin:0;font-family:"Microsoft JhengHei","PingFang TC",sans-serif;font-size:12px;color:#222;}' +
        '.co{text-align:center;font-size:20px;font-weight:bold;}.ti{text-align:center;font-size:16px;margin:2px 0 10px;}' +
        'table{width:100%;border-collapse:collapse;table-layout:fixed;margin-bottom:8px;}th,td{border:1px solid #777;padding:4px 6px;word-break:break-all;vertical-align:top;}' +
        'th{background:#F3E2C7;}td.k{background:#FAF1E2;width:14%;font-weight:bold;}table.g td:not(.k){width:36%;}' +
        '.l{text-align:left;}.r{text-align:right;}table.d td{text-align:center;}table.d td.l{text-align:left;}table.d td.r{text-align:right;}' +
        'thead{display:table-header-group;}tr{page-break-inside:avoid;}.sec{font-weight:bold;margin:8px 0 3px;}.tot{text-align:right;margin:2px 0 8px;}' +
        '.foot{margin-top:10px;color:#666;font-size:11px;}';
    // 多頁才印頁碼：用列印寬度量高度（視窗寬度與列印寬度不同，量到的頁數會不準）
    var js = 'window.onload=function(){document.body.style.width="273mm";var multi=document.body.scrollHeight>660;document.body.style.width="";' +
        'if(multi){var s=document.createElement("style");s.textContent="@page{@bottom-left{content:\\"第 \\" counter(page) \\" 頁／共 \\" counter(pages) \\" 頁\\";font-size:11px;color:#333;}}";document.head.appendChild(s);}' +
        'setTimeout(function(){window.print();},250);};';
    var doc = '<!doctype html><html><head><meta charset="utf-8"><title>' + esc(q.req_no + ' ' + title) + '</title><style>' + css + '</style></head><body>' + h +
              '<script>' + js + '<\/script></body></html>';
    if (window.EGPrintLog) EGPrintLog.record({ source: 'purchase_req', doc_name: q.req_no + ' ' + (q.title || title), doc_kind: 'form', ref_table: 'purchase_request', ref_id: q.req_id });
    var url = URL.createObjectURL(new Blob([doc], { type: 'text/html;charset=utf-8' }));
    window.open(url, '_blank', 'noopener');
    setTimeout(function () { URL.revokeObjectURL(url); }, 120000);
});
$(document).on('click', '#dtSign', function () { closeMask('mDetail'); openSign(); });
$(document).on('click', '#dtWaive', function () {
    if (!confirm('確定這張單不需要給最高主管簽核？\n（系統會記錄由誰、什麼時候設定）')) return;
    api('waive_top', { req_id: CUR.req_id }, 'POST').done(function (r) {
        closeMask('mDetail'); reload(); loadBadges();
        alert(r.status === 'submitted' ? '已設定免最高主管簽核，簽核完成，已通知採購詢價。' : '已設定免最高主管簽核。');
    }).fail(fail);
});
$(document).on('click', '#dtRecv', function () { closeMask('mDetail'); openRecv(); });
$(document).on('click', '#dtAcct', function () { closeMask('mDetail'); openAcct(); });
// 已下單：下訂日期（不填＝今天）、預計到貨（填日期，或填「幾天後到貨」；都可不填）
$(document).on('click', '#dtOrder', function () {
    $('#odDate').val(META.today); $('#odExp').val(CUR.expected_date || ''); $('#odDays').val('');
    openMask('mOrder');
});
$(document).on('input', '#odDays', function () { if ($(this).val() !== '') $('#odExp').val(''); });
$(document).on('change', '#odExp', function () { if ($(this).val() !== '') $('#odDays').val(''); });
$(document).on('click', '#btnOrderGo', function () {
    var d = $('#odDate').val(), days = $.trim($('#odDays').val() || '');
    if (days !== '' && !/^\d{1,4}$/.test(days)) { alert('「幾天後到貨」請填整數天數'); return; }
    var exp = $('#odExp').val();
    if (exp && d && exp < d) { alert('預計到貨日不可早於下訂日期'); return; }
    $('#btnOrderGo').prop('disabled', true);
    api('mark_ordered', { req_id: CUR.req_id, order_date: d, expected_date: exp, lead_days: exp ? '' : days }, 'POST').done(function () {
        closeMask('mOrder'); closeMask('mDetail'); reload(); loadBadges();
    }).fail(fail).always(function () { $('#btnOrderGo').prop('disabled', false); });
});
// 撤銷到貨、修改金額（對帳鎖帳前）
$(document).on('click', '.rc-undo', function () {
    var id = $(this).data('id');
    if (!confirm('撤銷這筆到貨？\n庫存會沖回、已到數量扣回，之後可重新登錄。')) return;
    api('receipt_cancel', { rcpt_id: id }, 'POST').done(function () { openDetail(CUR.req_id); reload(); loadBadges(); }).fail(fail);
});
$(document).on('click', '.rc-edit', function () { var k = $(this).data('key'); closeMask('mDetail'); openRecv(k); });
$(document).on('click', '#dtAmend', function () {
    var h = '';
    CUR.items.forEach(function (it) {
        var basis = (it.buy_qty === null || it.buy_qty === undefined || it.buy_qty === '') ? it.qty_requested : it.buy_qty;
        h += '<tr data-id="' + it.pr_item_id + '" data-basis="' + parseFloat(basis) + '"><td class="l">' + esc(it.buy_item_name || it.item_name) + '</td>' +
             '<td class="r">' + nz(basis) + '</td><td><div style="position:relative;"><input type="text" class="am-price" data-eg-skip inputmode="decimal" autocomplete="off" ' +
             'value="' + (it.unit_price === null ? '' : nz(it.unit_price)) + '" style="width:100%;text-align:right;padding-right:22px;">' +
             '<i class="fa fa-calculator am-calc" style="position:absolute;right:6px;top:50%;margin-top:-7px;cursor:pointer;color:#B8741A;"></i></div></td></tr>';
    });
    $('#amBody').html(h);
    $('#amGrand').removeData('touched').val('');
    var eh = '';
    (CUR.receipts || []).forEach(function (rc) { eh += '<tr data-rc="' + rc.rcpt_id + '"><td>' + esc(rc.rcpt_date) + '</td><td><input type="text" class="am-erp" data-eg-skip autocomplete="off" style="width:100%;" value="' + esc(rc.erp_rcpt_no || '') + '"></td></tr>'; });
    $('#amErpBody').html(eh || '<tr><td colspan="2" class="hint">尚無到貨紀錄</td></tr>'); $('#amAttFile').val(''); $('#amAttHint').text(''); renderAmAtts();
    updateAmTotals(); openMask('mAmend');
});
function renderAmAtts() {
    var h = '';
    (CUR.attachments || []).filter(function (a) { return a.att_type === 'delivery'; }).forEach(function (a) {
        h += '<span class="tag-chip">進貨單｜<a href="' + esc(a.url) + '" target="_blank">' + esc(a.original_name || a.file_name) + '</a> <a href="javascript:;" class="am-att-del" data-id="' + a.att_id + '" style="color:#DD5138;">✕</a></span> ';
    });
    $('#amAttList').html(h || '<span class="hint">尚未上傳進貨單</span>');
}
$(document).on('click', '.am-att-del', function () {
    var id = $(this).data('id');
    if (!confirm('確定刪除這個進貨單附件？')) return;
    api('att_delete', { att_id: id }, 'POST').done(function () {
        CUR.attachments = (CUR.attachments || []).filter(function (a) { return String(a.att_id) !== String(id); }); renderAmAtts();
    }).fail(fail);
});
$(document).on('click', '#amAttGo', function () {
    var el = document.getElementById('amAttFile'), files = el && el.files ? Array.prototype.slice.call(el.files) : [];
    if (!files.length) { $('#amAttHint').text('請先選擇檔案').css('color', '#DD5138'); return; }
    var done = 0, bad = [];
    files.forEach(function (file) {
        var fd = new FormData();
        fd.append('action', 'att_upload'); fd.append('req_id', CUR.req_id); fd.append('att_type', 'delivery'); fd.append('file', file);
        $.ajax({ url: API, type: 'POST', data: fd, processData: false, contentType: false, dataType: 'json' }).done(function (r) {
            if (!r.ok) bad.push(file.name + '（' + r.error + '）');
            else (CUR.attachments = CUR.attachments || []).push({ att_id: r.att_id, att_type: 'delivery', original_name: r.original_name, url: r.url });
        }).fail(function () { bad.push(file.name); }).always(function () {
            if (++done < files.length) return;
            el.value = ''; renderAmAtts(); $('#amAttHint').text(bad.length ? '失敗：' + bad.join('、') : '已上傳').css('color', bad.length ? '#DD5138' : '');
        });
    });
});
function updateAmTotals() {
    var sub = 0;
    $('#amBody tr').each(function () {
        var p = evalPriceExpr($(this).find('.am-price').val());
        if (p === null || p === '') return;
        sub += Math.round(parseFloat($(this).data('basis') || 0) * p * 100) / 100;
    });
    sub = Math.round(sub * 100) / 100;
    var tax = (CUR.tax_type === 'taxable' || !CUR.tax_type) ? Math.round(sub * 0.05 * 100) / 100 : 0;
    var base = Math.round((sub + tax) * 100) / 100;
    $('#amSub').text(money(sub)); $('#amTax').text(money(tax));
    var $g = $('#amGrand');
    if (!$g.data('touched')) $g.val(nz(Math.round((base + (parseFloat(CUR.total_adjust) || 0)) * 100) / 100));
    var gv = evalPriceExpr($g.val()), diff = (gv === null || gv === '') ? 0 : Math.round((gv - base) * 100) / 100;
    $('#amHint').text('系統算出 ' + money(base) + (diff ? '，調整 ' + (diff > 0 ? '+' : '') + diff : '') + (Math.abs(diff) > 50 ? '（超出 ±50，無法儲存）' : ''))
        .css('color', Math.abs(diff) > 50 ? '#DD5138' : '#8a6d3b');
}
$(document).on('input', '#amBody .am-price', updateAmTotals);
$(document).on('change blur', '#amBody .am-price, #amGrand', function () { calcPriceInput($(this)); if (this.id === 'amGrand') $(this).data('touched', 1); updateAmTotals(); });
$(document).on('click', '#amBody .am-calc', function () { calcPriceInput($(this).siblings('.am-price')); updateAmTotals(); });
$(document).on('click', '#btnAmendGo', function () {
    var prices = [], bad = '';
    $('#amBody tr').each(function () {
        if (!calcPriceInput($(this).find('.am-price'))) { bad = '單價算式有誤'; return; }
        var v = $(this).find('.am-price').val();
        if (v !== '') prices.push({ pr_item_id: $(this).data('id'), unit_price: v });
    });
    var gf = '';
    if ($('#amGrand').data('touched')) { if (!calcPriceInput($('#amGrand'))) bad = '含稅總額的算式有誤'; gf = $('#amGrand').val(); }
    if (bad) { alert(bad); return; }
    $('#btnAmendGo').prop('disabled', true);
    var erps = []; $('#amErpBody tr[data-rc]').each(function () { erps.push({ rcpt_id: $(this).data('rc'), erp_rcpt_no: $.trim($(this).find('.am-erp').val()) }); });
    api('adjust_amounts', { req_id: CUR.req_id, prices: JSON.stringify(prices), erp: JSON.stringify(erps), grand_total_final: gf }, 'POST').done(function () {
        closeMask('mAmend'); openDetail(CUR.req_id); reload(); loadBadges();
    }).fail(fail).always(function () { $('#btnAmendGo').prop('disabled', false); });
});
$(document).on('click', '#dtClose', function () {
    if (!confirm('確認結案？結案後不再列入待辦。')) return;
    api('close_req', { req_id: CUR.req_id }, 'POST').done(function () {
        closeMask('mDetail'); reload(); loadBadges();
    }).fail(fail);
});
function doDelete() {
    var reason = $('#delReason').val().trim();
    if (!reason) { alert('請輸入刪除原因'); return; }
    api('req_delete', { req_id: DELID, delete_reason: reason }, 'POST').done(function () {
        closeMask('mDel'); closeMask('mDetail'); reload(); loadBadges();
    }).fail(fail);
}

/* ── 詢價填價 ─────────────────────────────── */
/** 採購料號欄：顯示目前綁到哪一支＋一個入口（綁定／改綁或新建）。沒有採購權限的人只看得到料號 */
function bindCell(it) {
    var code = it.buy_spec_code || it.spec_code || '';
    var h = code ? '<b style="color:#8A5A2B;">' + esc(code) + '</b>' : '<span class="hint">未綁定</span>';
    if (!(META.perms && META.perms.canBuy)) return h + (code ? '' : '<br><span class="hint">請採購綁定</span>');
    return h + '<br><button class="pq-btn bind-spec" data-id="' + it.pr_item_id + '">' +
           '<i class="fa fa-link"></i> ' + (code ? '改綁／新建' : '綁定料號') + '</button> ' +
           '<button class="pq-btn warm bind-quick" data-id="' + it.pr_item_id + '" title="用右邊填的實際品名／規格直接建立新採購料號並綁定">' +
           '<i class="fa fa-bolt"></i> 快速建立</button>';
}

// 付款方式選單：沿用主檔管理「廠商付款設定」的選項（匯款／支票／現金／信用狀），現金一定要有
function fillPayMethod(cur) {
    var list = ((META && META.pay_methods) || ['匯款', '支票', '現金', '信用狀', '貨到付款']).slice();
    if (cur && list.indexOf(cur) < 0) list.push(cur);   // 舊資料寫的是別種說法時照樣保留，不會被洗掉
    $('#qPayMethod').html('<option value="">（未指定）</option>' + list.map(function (m) { return '<option value="' + esc(m) + '">' + esc(m) + '</option>'; }).join('')).val(cur || '');
}
// 已綁定採購料號：實際品名／規格由採購品主檔帶入，這裡不可改（要改請到「採購品主檔」改）
function boundAttr(it) { return it.buy_spec_id ? ' readonly title="已綁定採購料號，品名與規格由採購品主檔帶入；要修改請到「採購品主檔」"' : ''; }
function boundCss(it) { return it.buy_spec_id ? 'background:#EEE;color:#777;cursor:not-allowed;' : ''; }
// 單位旁的 + 圖示：採購品主檔查得到類似品項（還沒綁定的才提示），點了直接開綁定視窗
function quoteBindHints(items) {
    items.forEach(function (it) {
        if (it.buy_spec_id || !it.item_name) return;
        api('spec_search', { kw: it.item_name }).done(function (r) {
            var n = (r.specs || []).length;
            if (!n) return;
            var $td = $('#quoteBody tr[data-id="' + it.pr_item_id + '"]').children('td').eq(4);
            if ($td.find('.bind-hint').length) return;
            $td.append(' <a href="javascript:;" class="bind-hint" data-id="' + it.pr_item_id + '" title="採購品主檔有 ' + n + ' 筆類似的採購料號，點此查看並綁定" style="color:#F0A24B;font-size:16px;"><i class="fa fa-plus-circle"></i></a>');
        });
    });
}
function fillInvoiceMethod(cur) {
    var list = ((META && META.invoice_methods) || ['隨貨附發票', '無發票']).slice();
    if (list.indexOf('無發票') < 0) list.push('無發票');
    if (cur && list.indexOf(cur) < 0) list.push(cur);
    $('#qInvoice').html('<option value="">（未指定）</option>' + list.map(function (m) { return '<option value="' + esc(m) + '">' + esc(m) + '</option>'; }).join('')).val(cur || '');
}
var QUOTE_EDIT = 0;
function openQuote(quoteId) {
    var q = CUR, qt = null;
    if (quoteId) (q.quotes || []).forEach(function (x) { if (String(x.quote_id) === String(quoteId)) qt = x; });
    QUOTE_EDIT = qt ? parseInt(qt.quote_id, 10) : 0;
    $('#btnSaveQuote').html('<i class="fa fa-save"></i> ' + (qt ? '儲存修改' : '儲存這筆詢價'));
    // 一次記錄一家廠商的報價；申請人有指定廠商時預設帶那一家
    $('#qVendor').val(qt ? (qt.vendor_name || '') : (q.designated_vendor_name || '')).data('vid', qt ? (qt.vendor_id || '') : (q.designated_vendor_id || ''));
    $('#qTax').val(qt ? qt.tax_type : 'taxable');
    fillPayMethod(qt ? (qt.pay_method || '') : ''); fillInvoiceMethod(qt ? (qt.invoice_method || '') : '');
    $('#qDeposit').val(qt && qt.deposit_amount !== null ? nz(qt.deposit_amount) : ''); $('#qNote').val(qt ? (qt.quote_note || '') : '');
    $('#qValid').val(qt ? (qt.quote_valid_until || '') : ''); $('#qExpect').val(qt ? (qt.expected_date || '') : '');
    $('#qFiles').val('');
    $('#qAtts').html(qt && qt.atts && qt.atts.length ? '已上傳：' + qt.atts.map(function (a) {
        return '<span class="tag-chip"><a href="' + esc(a.url) + '" target="_blank">' + esc(a.original_name || a.file_name) + '</a> ' +
               '<a href="javascript:;" class="q-att-del" data-id="' + a.att_id + '" style="color:#DD5138;" title="刪除">✕</a></span> ';
    }).join('') : '');
    var modes = ''; $.each(META.receive_modes, function (k, v) { modes += '<option value="' + esc(k) + '">' + esc(v) + '</option>'; });
    var h = '';
    var QI = {}; if (qt) (qt.items || []).forEach(function (x) { QI[x.pr_item_id] = x; });
    q.items.forEach(function (it) {
        var qi = QI[it.pr_item_id];
        // 左半＝申請人填的，唯讀；右半＝這家廠商的報價（品名／規格／數量／單價…）
        h += '<tr data-id="' + it.pr_item_id + '" data-qty="' + it.qty_requested + '">' +
            '<td><input type="checkbox" class="q-on"' + (!qt || qi ? ' checked' : '') + ' title="這家廠商有報價的品項才勾；沒報的不用勾（其他廠商可以另外詢）"></td>' +
            '<td class="l">' + esc(it.item_name) +
                (parseInt(it.is_urgent, 10) ? ' <span class="urg">急</span>' : '') + itemTags(it) + '</td>' +
            '<td class="l">' + esc(it.spec_text || '') + '</td>' +
            '<td class="r">' + nz(it.qty_requested) + '</td><td>' + esc(it.unit_label || '') + '</td>' +
            // 採購料號一律可點：沒綁的來綁，綁錯的可改綁或另建一支（申請人選的也可能買到別支）
            '<td class="l">' + bindCell(it) + '</td>' +
            '<td><input type="text" class="q-bname"' + boundAttr(it) + ' style="width:100%;min-width:190px;' + boundCss(it) + '" placeholder="同申請" value="' +
                esc(it.buy_spec_id ? (it.buy_item_name || '') : (qi ? (qi.buy_item_name || '') : (it.buy_item_name || ''))) + '"></td>' +
            '<td><textarea class="q-bspec" rows="2"' + boundAttr(it) + ' style="width:100%;min-width:260px;min-height:48px;resize:both;' + boundCss(it) + '" placeholder="同申請（可多行，右下角可拖曳放大）">' +
                esc(it.buy_spec_id ? (it.buy_spec_text || '') : (qi ? (qi.buy_spec_text || '') : (it.buy_spec_text || ''))) + '</textarea></td>' +
            '<td><input type="number" class="q-bqty" step="0.01" style="width:70px;text-align:right;" placeholder="同申請" value="' +
                nz(qi ? qi.buy_qty : it.buy_qty) + '"></td>' +
            '<td><input type="number" class="q-price" step="0.0001" style="width:100%;text-align:right;" value="' +
                (qi ? nz(qi.unit_price) : (it.est_price === null ? '' : nz(it.est_price))) + '"></td>' +
            '<td style="display:none"><select class="q-mode">' + modes + '</select></td>' +
            '<td style="display:none"><select class="q-loc">' + optList(META.locations, 'location_id', 'location_code', qi ? qi.location_id : it.location_id, '（未指定）') + '</select></td>' +
            '<td><textarea class="q-bremark" rows="2" style="width:100%;min-width:200px;min-height:48px;resize:both;" placeholder="選填（可多行，右下角可拖曳放大）">' +
                esc(qi ? (qi.buy_remark || '') : '') + '</textarea></td>' +
            '<td class="r money q-amt">0</td></tr>';
        });
    $('#quoteBody').html(h);
    q.items.forEach(function (it, i) { $('#quoteBody tr').eq(i).find('.q-mode').val((QI[it.pr_item_id] && QI[it.pr_item_id].receive_mode) || it.receive_mode || 'stock'); });
    $('#quoteBody tr').each(function () { $(this).css('opacity', $(this).find('.q-on').is(':checked') ? 1 : 0.45); });
    calcQuote();
    openMask('mQuote');
    quoteBindHints(q.items);
}
$(document).on('input change', '.q-price,.q-bqty,#qTax,.q-on', calcQuote);
$(document).on('change', '.q-on', function () { $(this).closest('tr').css('opacity', this.checked ? 1 : 0.45); });
function calcQuote() {
    var sub = 0;
    $('#quoteBody tr').each(function () {
        var $t = $(this);
        if (!$t.find('.q-on').is(':checked')) { $t.find('.q-amt').text('—'); return; }
        // 小計用採購實際數量；留白就是申請數量（與後端 COALESCE(buy_qty, qty_requested) 一致）
        var bq = $t.find('.q-bqty').val();
        var qty = (bq === '' || bq === undefined) ? (parseFloat($t.data('qty')) || 0) : (parseFloat(bq) || 0);
        var p = parseFloat($t.find('.q-price').val() || 0) || 0;
        var amt = Math.round(qty * p * 100) / 100;
        $t.find('.q-amt').text(money(amt)); sub += amt;
    });
    sub = Math.round(sub * 100) / 100;
    var tax = $('#qTax').val() === 'taxable' ? Math.round(sub * 5) / 100 : 0;
    var grand = Math.round((sub + tax) * 100) / 100;
    $('#qSub').text(money(sub)); $('#qTaxAmt').text(money(tax)); $('#qGrand').text(money(grand));
    var l1 = parseFloat(META.thresholds.l1), l2 = parseFloat(META.thresholds.l2);
    var msg = grand <= l1 ? '未達 ' + money(l1) + ' → 免再簽核，送出後可直接下單'
                          : '超過 ' + money(l1) + ' → 需再給最高主管簽核一次';

}
function saveQuote() {
    var prices = [], bad = '';
    $('#quoteBody tr').each(function () {
        var $t = $(this), v = $t.find('.q-price').val();
        if (!$t.find('.q-on').is(':checked')) return;
        if (v === '' || parseFloat(v) < 0) bad = '勾選「本次報價」的每一列都要填實際單價（沒有就填 0）';
        prices.push({ pr_item_id: $t.data('id'), unit_price: v, receive_mode: $t.find('.q-mode').val(),
                      location_id: $t.find('.q-loc').val() || 0,
                      // 採購自己那一層；留白＝同申請（後端存 NULL）
                      buy_item_name: $t.find('.q-bname').val() || '',
                      buy_spec_text: $t.find('.q-bspec').val() || '',
                      buy_qty: $t.find('.q-bqty').val() || '',
                      buy_remark: $t.find('.q-bremark').val() || '' });
    });
    if (bad) { alert(bad); return; }
    if (!prices.length) { alert('至少要勾選一項來報價'); return; }
    if (!$.trim($('#qVendor').val())) { alert('請填廠商'); $('#qVendor').focus(); return; }
    var d = { quote_id: QUOTE_EDIT, req_id: CUR.req_id, vendor_name: $('#qVendor').val(), vendor_id: $('#qVendor').data('vid') || '',
              tax_type: $('#qTax').val(), pay_method: $('#qPayMethod').val(), quote_valid_until: $('#qValid').val(), deposit_amount: $('#qDeposit').val(), invoice_method: $('#qInvoice').val(), quote_note: $('#qNote').val(), expected_date: $('#qExpect').val(),
              prices: JSON.stringify(prices) };
    $('#btnSaveQuote').prop('disabled', true);
    api('quote_save', d, 'POST').done(function (r) {
        // 先把選好的附件傳完，再回到詳情頁（詢價記錄與附件一起看得到）
        var files = $('#qFiles')[0].files ? [].slice.call($('#qFiles')[0].files) : [], bad = [];
        var next = function () {
            var f = files.shift();
            if (!f) {
                closeMask('mQuote'); reload(); loadBadges(); openDetail(CUR.req_id);
                if (bad.length) alert('下列附件上傳失敗：\n' + bad.join('\n'));
                return;
            }
            var fd = new FormData();
            fd.append('action', 'att_upload'); fd.append('req_id', CUR.req_id); fd.append('quote_id', r.quote_id); fd.append('file', f);
            $.ajax({ url: API, type: 'POST', data: fd, processData: false, contentType: false, dataType: 'json' })
            .done(function (x) { if (!x.ok) bad.push(f.name + '（' + x.error + '）'); next(); })
            .fail(function () { bad.push(f.name); next(); });
        };
        next();
    }).fail(fail).always(function () { $('#btnSaveQuote').prop('disabled', false); });
}

/* ── 到貨 ─────────────────────────────────── */
function syncRcVendor() {
    var ok = !!$('#rcVendor').data('vid');
    $('#rcVendorHint').text(ok ? '已綁定廠商編號 ' + $('#rcVendor').data('vid') : '輸入廠商名稱或編號，從清單點選後才算綁定')
        .css('color', ok ? '#4a7a2b' : '#DD5138');
}
var RC_EDIT = null;   // 修改進貨：{key, rows:[該批 receipt]}
function openRecv(editKey) {
    RC_EDIT = null;
    if (editKey) { var er = (CUR.receipts || []).filter(function (rc) { return (rc.Created_At + '|' + rc.Created_By) === editKey; }); if (er.length) RC_EDIT = { key: editKey, rows: er }; }
    // 廠商預設帶申請單的廠商（詢價定的；沒有就用指定廠商，再沒有就取品項上第一個指定廠商）；可改，同一張單可分多張進貨單各自不同廠商
    var dv = { id: CUR.vendor_id || CUR.designated_vendor_id || '', name: CUR.vendor_id ? CUR.vendor_name : CUR.designated_vendor_name };
    if (!dv.id) { CUR.items.some(function (it) { if (it.designated_vendor_id) { dv = { id: it.designated_vendor_id, name: it.designated_vendor_name }; return true; } return false; }); }
    $('#rcVendor').val(dv.id ? (dv.name || '') : '').data('vid', dv.id || ''); $('#rcVendorList').empty(); syncRcVendor();
    $('#rcErp').val(RC_EDIT ? (RC_EDIT.rows[0].erp_rcpt_no || '') : ''); syncRcErp();
    $('#rcGrand').removeData('touched').val('');
    if (!$('#rcLocList').length) $('body').append('<datalist id="rcLocList"></datalist>');
    var locOpts = ''; (META.recv_locations || META.locations || []).forEach(function (l) { locOpts += '<option value="' + esc(l.location_code) + '">'; });
    $('#rcLocList').html(locOpts);
    $('#rcDate').val(RC_EDIT ? RC_EDIT.rows[0].rcpt_date : META.today);
    if (RC_EDIT && RC_EDIT.rows[0].vendor_id) { $('#rcVendor').val(RC_EDIT.rows[0].vendor_name || '').data('vid', RC_EDIT.rows[0].vendor_id); syncRcVendor(); }
    $('#recvEditNote').remove(); if (RC_EDIT) $('#mRecv .m-body').first().prepend('<div id="recvEditNote" class="hint" style="background:#FFF3D1;padding:6px 8px;margin-bottom:6px;color:#8A5A2B;">修改進貨：按「確認到貨」時，這一批原本的到貨會先沖回（庫存一併沖回），再依下面的內容重新登錄。</div>');
    // 用途是公司車輛（單頭或任一品項）時，才出現里程數欄
    var isVeh = !!CUR.purpose_vehicle_id || CUR.items.some(function (it) { return !!it.purpose_vehicle_id; });
    $('#rcMileWrap').toggle(isVeh);
    // 公司車輛／設備維修保養：到貨時可新增細項（做了什麼、換了什麼）
    var pt0 = CUR.purpose_type || '';
    var isMaint = ppIsMaint(pt0) ||
        CUR.items.some(function (it) { return ppIsMaint(it.purpose_type); });
    $('#rcExtraBody').empty(); $('#rcExtraSec').toggle(isMaint);
    loadExtraNameList(isMaint ? [pt0].concat(CUR.items.map(function (it) { return it.purpose_type; })) : []);
    $('#rcMileage').val(CUR.vehicle_mileage || '');
    var modes = ''; $.each(META.receive_modes, function (k, v) { modes += '<option value="' + esc(k) + '">' + esc(v) + '</option>'; });
    var h = '';
    var editRc = {};   // pr_item_id → 該批到貨
    if (RC_EDIT) RC_EDIT.rows.forEach(function (rc) { editRc[rc.pr_item_id] = rc; });
    CUR.items.forEach(function (it) {
        if (RC_EDIT && editRc[it.pr_item_id] && parseInt(it.added_at_receive, 10)) return;   // 這批到貨時才加的細項：改成下方「細項」列帶入
        // 到貨要對「採購實際」買的東西與數量；採購沒改才等於申請內容
        var target = (it.buy_qty === null || it.buy_qty === undefined || it.buy_qty === '')
            ? parseFloat(it.qty_requested) : parseFloat(it.buy_qty);
        var left = target - parseFloat(it.qty_received) + (editRc[it.pr_item_id] ? parseFloat(editRc[it.pr_item_id].qty) : 0);
        var boundSpec = it.buy_spec_id || it.spec_id;
        var shownName = it.buy_item_name || it.item_name;
        var shownSpec = it.buy_spec_text || it.spec_text || '';
        var locCode = '';
        (META.recv_locations || META.locations || []).forEach(function (l) { if (String(l.location_id) === String(it.location_id)) locCode = l.location_code; });
        var catOpts = '<option value="">' + ((it.buy_spec_id || it.spec_id) ? '（依採購料號的種類）' : '（選品項種類）') + '</option>';
        (META.categories || []).forEach(function (c) { catOpts += '<option value="' + c.category_id + '"' + (String(c.category_id) === String(it.stock_category_id || '') ? ' selected' : '') + '>' + esc(c.category_name) + '</option>'; });
        var basis = (it.buy_qty === null || it.buy_qty === undefined || it.buy_qty === '') ? parseFloat(it.qty_requested) : parseFloat(it.buy_qty);
        h += '<tr data-id="' + it.pr_item_id + '" data-left="' + left + '" data-spec="' + (boundSpec || '') + '" data-basis="' + basis + '">' +
            '<td class="l">' + esc(shownName) +
                (it.buy_item_name ? ' <span class="hint">（申請：' + esc(it.item_name) + '）</span>' : '') + '</td>' +
            '<td class="l">' + esc(shownSpec) + '</td>' +
            '<td class="l">' + bindCell(it) + '</td>' +
            '<td class="r">' + nz(it.qty_received) + ' / ' + nz(target) + '</td>' +
            '<td><input type="number" class="rc-qty" step="0.01" style="width:100%;text-align:right;" value="' +
                (left > 0 ? nz(left) : '') + '"' + (left <= 0 ? ' disabled' : '') + '></td>' +
            '<td><div style="position:relative;"><input type="text" class="rc-price" inputmode="decimal" autocomplete="off" data-eg-skip ' +
                'title="可輸入算式，例如 1200-200+50" value="' + (it.unit_price === null || it.unit_price === undefined ? '' : nz(it.unit_price)) + '" ' +
                'style="width:100%;text-align:right;padding-right:22px;">' +
                '<i class="fa fa-calculator x-calc" title="計算算式（也可按 Enter）" style="position:absolute;right:6px;top:50%;margin-top:-7px;cursor:pointer;color:#B8741A;"></i></div></td>' +
            '<td><select class="rc-mode">' + modes + '</select></td>' +
            '<td><input type="text" class="rc-loc" list="rcLocList" autocomplete="off" data-eg-skip placeholder="輸入或選擇儲位" value="' + esc(locCode) + '" style="width:100%;">' +
                '<select class="rc-cat" style="width:100%;margin-top:3px;display:none;" title="這個品項沒有採購料號：入庫要選「品項種類」（不會建立料號）">' + catOpts + '</select></td>' +
            '<td class="rc-recv-cell"><select class="rc-recv" data-eg-skip style="width:100%;"><option value="">（預設：請購人）</option></select></td>' +
            '<td><input type="text" class="rc-remark" style="width:100%;"></td></tr>';
    });
    $('#recvBody').html(h);
    $('#recvBody tr').each(function () {
        var $t = $(this), it = null;
        CUR.items.forEach(function (x) { if (String(x.pr_item_id) === String($t.data('id'))) it = x; });
        if (!it) return;
        // 用途是公司車輛／設備維修保養的品項，預設「服務完成」（買的是服務，沒有東西要入庫）；到貨時仍可改
        var pt = it.purpose_type || CUR.purpose_type || '';
        var m = it.receive_mode || 'stock';
        if (m === 'stock' && ppIsMaint(pt)) m = 'service';
        var rc = editRc[it.pr_item_id];
        if (rc) {   // 修改進貨：帶入這一批原本登錄的內容
            m = rc.receive_mode; $t.find('.rc-qty').val(nz(rc.qty)).prop('disabled', false);
            $t.find('.rc-loc').val(rc.location_code || ''); $t.find('.rc-remark').val(rc.remark || '');
            if (rc.receiver_id) $t.data('recvId', rc.receiver_id);
        }
        $t.find('.rc-mode').val(m);
    });
    if (RC_EDIT) RC_EDIT.rows.forEach(function (rc) {   // 到貨時才加的細項 → 細項列
        var it = null; CUR.items.forEach(function (x) { if (String(x.pr_item_id) === String(rc.pr_item_id)) it = x; });
        if (!it || !parseInt(it.added_at_receive, 10)) return;
        addExtraRow();
        var $x = $('#rcExtraBody tr:last');
        $x.find('.x-name').val(it.item_name); $x.find('.x-spec').val(it.spec_text || ''); $x.find('.x-qty').val(nz(rc.qty));
        $x.find('.x-price').val(it.unit_price === null || it.unit_price === undefined ? '' : nz(it.unit_price)); $x.find('.x-remark').val(rc.remark || '');
    });
    toggleRecvCols(); updateRecvTotals();
    if (RC_EDIT) restoreRecvPeople();
    $('#rcAttFile').val(''); $('#rcAttHint').text('選好檔案後按「上傳」；圖片／PDF／Office，單檔 20MB 內');
    renderRcAtts();
    openMask('mRecv');
}
$(document).on('change', '.rc-mode', toggleRecvCols);
/* 細項品名：可從「用途類別」底下設定的品項清單挑選，也可直接輸入（原生 datalist＝輸入即模糊篩選） */
function loadExtraNameList(types) {
    if (!$('#rcExtraNames').length) $('body').append('<datalist id="rcExtraNames"></datalist>');
    var $dl = $('#rcExtraNames').empty();
    var seen = {};
    types.forEach(function (t) {
        if (!t || seen[t]) return; seen[t] = 1;
        api('item_list', { purpose_type: t, page_size: 50 }).done(function (r) {
            (r.rows || []).forEach(function (x) { $dl.append($('<option>').attr('value', x.item_name)); });
        });
    });
}
function addExtraRow() {
    $('#rcExtraBody').append('<tr><td><input type="text" class="x-name" list="rcExtraNames" placeholder="點選或輸入關鍵字篩選" style="width:100%;" autocomplete="off"></td>' +
        '<td><input type="text" class="x-spec" style="width:100%;" autocomplete="off"></td>' +
        '<td><input type="number" class="x-qty" step="0.01" value="1" style="width:100%;text-align:right;"></td>' +
        '<td><div style="position:relative;"><input type="text" class="x-price" inputmode="decimal" autocomplete="off" data-eg-skip title="可輸入算式，例如 1200-200+50" style="width:100%;text-align:right;padding-right:24px;">' +
        '<i class="fa fa-calculator x-calc" title="計算算式（也可按 Enter）" style="position:absolute;right:7px;top:50%;margin-top:-7px;cursor:pointer;color:#B8741A;"></i></div></td>' +
        '<td><input type="text" class="x-remark" style="width:100%;" autocomplete="off"></td>' +
        '<td><button class="pq-btn danger x-del" type="button" title="移除">✕</button></td></tr>');
    $('#rcExtraBody tr:last .x-name').focus();
}
/* 單價可輸入算式（+ - * / 與括號）；離開欄位、按 Enter 或點計算機圖示即換成結果。算不出來就紅框 */
function evalPriceExpr(s) {
    s = String(s == null ? '' : s).replace(/[，,\s]/g, '').replace(/×/g, '*').replace(/÷/g, '/').replace(/[（]/g, '(').replace(/[）]/g, ')');
    if (s === '') return '';
    if (!/^[0-9+\-*/().]+$/.test(s)) return null;
    try {
        var v = Function('"use strict";return (' + s + ')')();
        if (typeof v !== 'number' || !isFinite(v)) return null;
        return Math.round(v * 100) / 100;
    } catch (e) { return null; }
}
function calcPriceInput($in) {
    var v = evalPriceExpr($in.val());
    if (v === null) { $in.css('border-color', '#DD5138'); return false; }
    $in.css('border-color', '').val(v);
    return true;
}
var PRICE_SEL = '#rcExtraBody .x-price, #recvBody .rc-price, #rcGrand';
$(document).on('change blur', PRICE_SEL, function () { calcPriceInput($(this)); if (this.id === 'rcGrand') { $(this).data('touched', 1); } updateRecvTotals(); });
$(document).on('keydown', PRICE_SEL, function (e) { if (e.which === 13) { calcPriceInput($(this)); if (this.id === 'rcGrand') $(this).data('touched', 1); updateRecvTotals(); } });
$(document).on('click', '#recvBody .x-calc, #rcExtraBody .x-calc', function () { calcPriceInput($(this).siblings('.x-price, .rc-price')); updateRecvTotals(); });
$(document).on('input', '#recvBody .rc-price, #rcExtraBody .x-price, #rcExtraBody .x-qty', function () { updateRecvTotals(); });
$(document).on('click', '#rcExtraBody .x-del', function () { setTimeout(updateRecvTotals, 0); });
$(document).on('input', '#rcErp', syncRcErp);
function syncRcErp() {
    var v = $.trim($('#rcErp').val() || '').toUpperCase(), $h = $('#rcErpHint');
    if (v === '') $h.text('建議填寫 ERP 進貨單號，日後對帳比對用（不填也可以登錄）').css('color', '#B8741A');
    else if (/^II\d{10}$/.test(v)) $h.text('格式正確').css('color', '#4a7a2b');
    else $h.text('格式看起來不太對（應為 II＋民國年三碼＋MMDD＋流水號三碼，例 II1151126001）；仍可登錄').css('color', '#DD5138');
}
/* 金額核對：未稅＝各品項（採購實際數量×單價）＋到貨細項；含稅總額可人工調整（廠商四捨五入／捨去），差額限 ±50 */
function updateRecvTotals() {
    if (!CUR || !$('#recvBody').length) return;
    var sub = 0;
    $('#recvBody tr').each(function () {
        var p = evalPriceExpr($(this).find('.rc-price').val());
        if (p === null || p === '') return;
        sub += Math.round(parseFloat($(this).data('basis') || 0) * p * 100) / 100;
    });
    $('#rcExtraBody tr').each(function () {
        var p = evalPriceExpr($(this).find('.x-price').val()), q = parseFloat($(this).find('.x-qty').val() || 0);
        if (p === null || p === '' || !(q > 0)) return;
        sub += Math.round(q * p * 100) / 100;
    });
    sub = Math.round(sub * 100) / 100;
    var tax = (CUR.tax_type === 'taxable' || !CUR.tax_type) ? Math.round(sub * 0.05 * 100) / 100 : 0;
    var base = Math.round((sub + tax) * 100) / 100;
    $('#rcSub').text(money(sub)); $('#rcTax').text(money(tax));
    var $g = $('#rcGrand');
    if (!$g.data('touched')) $g.val(nz(Math.round((base + (parseFloat(CUR.total_adjust) || 0)) * 100) / 100));
    var gv = evalPriceExpr($g.val());
    var diff = (gv === null || gv === '') ? 0 : Math.round((gv - base) * 100) / 100;
    $('#rcGrandHint').text('系統算出 ' + money(base) + (diff ? '，調整 ' + (diff > 0 ? '+' : '') + diff : '') + (Math.abs(diff) > 50 ? '（超出 ±50，無法儲存）' : ''))
        .css('color', Math.abs(diff) > 50 ? '#DD5138' : '#8a6d3b');
}
$(document).on('click', '#rcExtraAdd', addExtraRow);
$(document).on('click', '.x-del', function () { $(this).closest('tr').remove(); });
/* 登錄到貨時上傳進貨單（送貨單）：直接存成這張單的附件，類別＝進貨單，與申請時的附件放在一起 */
function renderRcAtts() {
    var h = '';
    (CUR.attachments || []).filter(function (a) { return a.att_type === 'delivery'; }).forEach(function (a) {
        h += '<span class="tag-chip">進貨單｜<a href="' + esc(a.url) + '" target="_blank">' + esc(a.original_name || a.file_name) + '</a></span> ';
    });
    $('#rcAttList').html(h || '<span class="hint">尚未上傳</span>');
}
$(document).on('click', '#rcAttGo', function () {
    var el = document.getElementById('rcAttFile');
    var files = el && el.files ? Array.prototype.slice.call(el.files) : [];   // 送出時直讀 input.files，不靠 change 事件
    if (!files.length) { $('#rcAttHint').text('請先選擇檔案').css('color', '#DD5138'); return; }
    var done = 0, ok = 0, bad = [];
    $('#rcAttGo').prop('disabled', true);
    function fin() {
        if (++done < files.length) return;
        $('#rcAttGo').prop('disabled', false); el.value = ''; renderRcAtts();
        $('#rcAttHint').text(bad.length ? '已上傳 ' + ok + ' 個；失敗：' + bad.join('、') : '已上傳 ' + ok + ' 個檔案')
            .css('color', bad.length ? '#DD5138' : '');
    }
    files.forEach(function (file) {
        var fd = new FormData();
        fd.append('action', 'att_upload'); fd.append('req_id', CUR.req_id); fd.append('att_type', 'delivery'); fd.append('file', file);
        $.ajax({ url: API, type: 'POST', data: fd, processData: false, contentType: false, dataType: 'json' })
        .done(function (r) {
            if (!r.ok) { bad.push(file.name + '（' + r.error + '）'); fin(); return; }
            (CUR.attachments = CUR.attachments || []).push({ att_id: r.att_id, att_type: 'delivery', original_name: r.original_name, url: r.url });
            ok++; fin();
        }).fail(function () { bad.push(file.name); fin(); });
    });
});
function toggleRecvCols() {
    $('#recvBody tr').each(function () {
        var m = $(this).find('.rc-mode').val();
        // 只有「入庫待領」才顯示入庫儲位與品項種類；只有「直接交付」才顯示交付對象
        var isStock = (m === 'stock'), isDirect = (m === 'direct');
        $(this).find('.rc-loc').toggle(isStock);
        $(this).find('.rc-cat').toggle(isStock);
        $(this).find('.rc-recv').toggle(isDirect);
        if (!isStock) $(this).find('.rc-loc').val('');
        if (!isDirect) $(this).find('.rc-recv').html('<option value="">（預設：請購人）</option>').val('');
        else fillRecvPeople($(this));
    });
}
// 交付對象：先選部門再選人，或直接輸入部分姓名（datalist 模糊篩選）；不填＝請購人（後端預設）
var RECV_PEOPLE = null;
function loadRecvPeople(cb) {
    if (RECV_PEOPLE) { cb(); return; }
    api('recv_people', {}).done(function (r) { RECV_PEOPLE = r.people || []; cb(); }).fail(function () { RECV_PEOPLE = []; cb(); });
}
function recvPeopleLabel(p) { return p.name + (p.dept_name ? '（' + p.dept_name + '）' : ''); }
// 同一個下拉：先列部門，選了部門後同位置換成該部門人員（第一項可回到部門清單）；選到數字＝人員 id
function recvDeptOpts() {
    var seen = {}, h = '<option value="">（預設：請購人）</option>';
    RECV_PEOPLE.forEach(function (p) { if (p.dept_name && !seen[p.dept_name]) { seen[p.dept_name] = 1; h += '<option value="d:' + esc(p.dept_name) + '">' + esc(p.dept_name) + '</option>'; } });
    return h;
}
function fillRecvPeople($tr) {
    loadRecvPeople(function () {
        var $s = $tr.find('.rc-recv');
        if ($s.find('option').length <= 1) $s.html(recvDeptOpts());
    });
}
$(document).on('change', '.rc-recv', function () {
    var $s = $(this), v = String($s.val() || '');
    if (v === 'back') { $s.html(recvDeptOpts()).val(''); return; }
    if (v.indexOf('d:') !== 0) return;
    var dn = v.slice(2), h = '<option value="back">← 重選部門（' + esc(dn) + '）</option><option value="" selected>請選擇人員</option>';
    (RECV_PEOPLE || []).forEach(function (p) { if (p.dept_name === dn) h += '<option value="' + p.id + '">' + esc(p.name) + '</option>'; });
    $s.html(h).val('');
});
// 修改進貨：把原本選的交付對象（部門→人員）還原到下拉
function restoreRecvPeople() {
    loadRecvPeople(function () {
        $('#recvBody tr').each(function () {
            var $t = $(this), uid = $t.data('recvId'); if (!uid || $t.find('.rc-mode').val() !== 'direct') return;
            var p = null; RECV_PEOPLE.forEach(function (x) { if (String(x.id) === String(uid)) p = x; });
            if (!p) return;
            var $s = $t.find('.rc-recv'); $s.html(recvDeptOpts()).val('d:' + p.dept_name).trigger('change'); $s.val(String(p.id));
        });
    });
}
/* ── 綁定採購料號（採購側）─────────────────────────────
   申請人手打的品名沒有採購料號，由採購在「詢價」或「登錄到貨」時決定它是哪一支。
   舊版只用 prompt 問類別就自動建品項＋自動配號，主檔於是長出一堆同名品項、
   號碼沒人看過也沒人記得，之後根本找不到採購料號（2026-07-30 使用者退回）。
   現在給兩條明路：①綁既有料號（查得到就不要重建） ②真的建一個新料號
   （類別／掛哪個品項／規格屬性／料號自己決定，可自訂編號），重複一律當場擋下並指出是哪一筆。 */
var BIND = { prItemId: 0, back: '', boundId: 0, codeTouched: false, textTouched: false, attrs: [], items: [] };

function openBind(prItemId, quick) {
    var it = ((CUR && CUR.items) || []).filter(function (x) { return String(x.pr_item_id) === String(prItemId); })[0];
    if (!it) return;
    BIND = { prItemId: prItemId, boundId: parseInt(it.buy_spec_id, 10) || 0,
             // 綁完要回到原本那個視窗（詢價 or 到貨），不能寫死其中一個
             back: $('#mQuote').hasClass('show') ? 'quote' : ($('#mRecv').hasClass('show') ? 'recv' : ''),
             codeTouched: false, textTouched: false, attrs: [], items: [] };
    var curCode = it.buy_spec_code || it.spec_code || '';
    $('#bdInfo').html('<b>申請內容</b>：' + esc(it.item_name) + (it.spec_text ? '／' + esc(it.spec_text) : '') +
        '　數量 ' + nz(it.qty_requested) + ' ' + esc(it.unit_label || '') +
        '<br><b>目前採購料號</b>：' + (curCode ? '<b style="color:#8A5A2B;">' + esc(curCode) + '</b>' +
            (it.buy_spec_code ? '（採購綁定）' : '（申請人選的）') : '<span class="hint">尚未綁定</span>'));
    $('#bdClear').toggle(!!it.buy_spec_id);
    // 預設先查既有：帶申請的品名去找，找得到就不該再建一支新料號
    bdTab('exist');
    $('#bdFCat,#bdFTag').val('');
    $('#bdFKw').val(it.item_name || '');
    bdSearch();
    // 建新的那一頁：類別預設沿用申請時帶的類別，品名預設帶申請人寫的
    $('#bdCat').val(it.category_id || (META.categories.length ? META.categories[0].category_id : ''));
    $('input[name=bdItemMode][value=exist]').prop('checked', true);
    $('#bdItemName').val(it.item_name || ''); $('#bdItemDup').empty();
    $('#bdSpecText').val(it.spec_text || ''); $('#bdSpecCode').val('');
    $('#bdUnit').val(it.unit_id || ''); $('#bdLoc').val(it.location_id || ''); $('#bdSafe').val('');
    $('#bdErr').hide().empty();
    if (quick) {
        // 快速建立：直接帶採購在詢價畫面填的實際品名／規格，切到「建立新採購料號」，只要確認類別就能建立並綁定
        var $qr = $('#quoteBody tr[data-id="' + prItemId + '"]');
        var qn = $.trim($qr.find('.q-bname').val() || ''), qs = $.trim($qr.find('.q-bspec').val() || '');
        if (qn) $('#bdItemName').val(qn);
        if (qs) { $('#bdSpecText').val(qs); BIND.textTouched = true; }
        $('#bdFKw').val(qn || it.item_name || '');
        bdTab('new');
    }
    // textTouched 只在採購自己動過規格說明時才成立：帶進來的申請人原文可以被屬性組合覆蓋
    bdCatChanged();
    openMask('mBind');
}
function bdTab(which) {
    $('#bdTabs .pq-tab').removeClass('on').filter('[data-bd=' + which + ']').addClass('on');
    $('#bdExist').toggle(which === 'exist');
    $('#bdNew').toggle(which === 'new');
    $('#bdSave').toggle(which === 'new');
}
/** 綁既有：查詢結果 */
function bdSearch() {
    $('#bdResult').html('<span class="hint">查詢中…</span>');
    api('spec_search', { kw: $('#bdFKw').val(), category_id: $('#bdFCat').val(), tag_id: $('#bdFTag').val() })
    .done(function (r) {
        if (!r.specs.length) {
            $('#bdResult').html('<span class="hint">查無採購料號——請改關鍵字（少打幾個字），或切到「建立新採購料號」。</span>');
            return;
        }
        var h = '<div class="pq-wrap"><table class="pq-table"><thead><tr><th>採購料號</th><th>品名</th><th>規格</th>' +
                '<th>類別</th><th>目前庫存</th><th>最近採購價</th><th></th></tr></thead><tbody>';
        r.specs.forEach(function (s, i) {
            var isCur = String(s.spec_id) === String(BIND.boundId);
            h += '<tr' + (isCur ? ' style="background:#FFF3DF;"' : '') + '><td><b>' + esc(s.spec_code) + '</b></td>' +
                 '<td class="l">' + esc(s.item_name) + '</td><td class="l">' + esc(s.spec_text) + '</td>' +
                 '<td>' + esc(s.category_name) + '</td>' +
                 '<td class="r">' + nz(s.stock_qty) + ' ' + esc(s.unit_label || '') + '</td>' +
                 '<td class="r money">' + (s.last_price ? money(s.last_price) : '—') + '</td>' +
                 '<td>' + (isCur ? '<span class="hint">目前綁定</span>'
                     : '<button class="pq-btn warm bd-pick" data-id="' + s.spec_id + '">綁定這筆</button>') + '</td></tr>';
        });
        $('#bdResult').html(h + '</tbody></table></div>');
    }).fail(function (m) { $('#bdResult').html('<span style="color:#DD5138;">' + esc(m) + '</span>'); });
}
$(document).on('click', '.bd-pick', function () {
    bdSubmit({ mode: 'existing', spec_id: $(this).data('id') }, '已綁定採購料號');
});
/** 建新的：類別換了 → 重載該類別的品項與規格屬性、重取建議編號 */
function bdCatChanged() {
    var cat = $('#bdCat').val();
    api('item_search', { category_id: cat }).done(function (r) {
        BIND.items = r.items || [];
        var h = '<option value="">（請選擇品項）</option>';
        BIND.items.forEach(function (o) {
            h += '<option value="' + o.item_id + '">' + esc(o.item_code + '　' + o.item_name) +
                 '（' + (o.specs || []).length + ' 個料號）</option>';
        });
        $('#bdItemSel').html(h);
        // 沒有既有品項可掛時，自動切到「建立新品項」，不要讓人卡在空下拉
        if (!BIND.items.length) {
            $('input[name=bdItemMode][value=new]').prop('checked', true).trigger('change');
        } else {
            // 品名一樣的直接幫他選好（最常見情況：同一種東西買不同尺寸）
            var name = $.trim($('#bdItemName').val());
            var hit = BIND.items.filter(function (o) { return o.item_name === name; })[0];
            if (hit) $('#bdItemSel').val(hit.item_id);
        }
        bdItemChanged();
    }).fail(fail);
    api('attr_list', { category_id: cat }).done(function (r) {
        BIND.attrs = r.attrs || [];
        $('#bdAttrs').html(bdAttrHtml(BIND.attrs));
        $('#bdSpecHint').text(BIND.attrs.length ? '上面填了屬性就會自動組出規格說明，也可以自己改。'
                                                : '這個類別還沒設定規格屬性（設定→規格屬性設定可加），直接寫規格說明即可。');
    }).fail(fail);
}
function bdAttrHtml(attrs) {
    if (!attrs.length) return '';
    var h = '';
    attrs.forEach(function (a) {
        h += '<div class="pq-fld"><label>' + esc(a.attr_name) + (a.attr_unit ? '（' + esc(a.attr_unit) + '）' : '') + '</label>';
        if (a.attr_type === 'select') {
            h += '<select class="bd-attr" data-id="' + a.attr_id + '"><option value="">—</option>';
            String(a.attr_options || '').split(',').forEach(function (o) {
                o = o.trim(); if (!o) return;
                h += '<option value="' + esc(o) + '">' + esc(o) + '</option>';
            });
            h += '</select>';
        } else {
            h += '<input type="' + (a.attr_type === 'number' ? 'number' : 'text') +
                 '" class="bd-attr" data-id="' + a.attr_id + '" step="any">';
        }
        h += '</div>';
    });
    return h;
}
/** 選了哪個品項 → 顯示它現有的料號（避免又建一支一樣的）＋重取建議編號 */
function bdItemChanged() {
    var isNew = $('input[name=bdItemMode]:checked').val() === 'new';
    $('#bdItemExistWrap').toggle(!isNew);
    $('#bdItemNewWrap').toggle(isNew);
    var itemId = isNew ? 0 : (parseInt($('#bdItemSel').val(), 10) || 0);
    if (!isNew && itemId) {
        var o = BIND.items.filter(function (x) { return String(x.item_id) === String(itemId); })[0];
        var sp = (o && o.specs) || [];
        $('#bdItemSpecs').html(sp.length
            ? '這個品項現有料號：' + sp.map(function (s) {
                  return '<a href="javascript:;" class="bd-pick" data-id="' + s.spec_id + '" title="直接綁定這筆">' +
                         esc(s.spec_code + '（' + s.spec_text + '）') + '</a>'; }).join('、') +
              '　<span class="hint">要買的就是其中一筆的話直接點它，不要再建新的。</span>'
            : '<span class="hint">這個品項還沒有任何料號。</span>');
        if (o && o.default_unit_id && !$('#bdUnit').val()) $('#bdUnit').val(o.default_unit_id);
    } else {
        $('#bdItemSpecs').empty();
    }
    if (!BIND.codeTouched) bdCodeSuggest();
}
/** 建議編號：先讓採購看到會拿到什麼號碼（可自己改成公司慣用編號） */
function bdCodeSuggest() {
    var isNew = $('input[name=bdItemMode]:checked').val() === 'new';
    var itemId = isNew ? 0 : (parseInt($('#bdItemSel').val(), 10) || 0);
    if (!isNew && !itemId) { $('#bdSpecCode').val(''); return; }
    api('code_preview', { item_id: itemId, category_id: $('#bdCat').val() }).done(function (r) {
        $('#bdSpecCode').val(r.spec_code || '');
        BIND.codeTouched = false;
        $('#bdCodeHint').text(r.is_new_item
            ? '新品項編碼 ' + r.item_code + '，料號建議 ' + r.spec_code + '（可改，全系統不可重複）'
            : '建議 ' + r.spec_code + '（可改成公司慣用編號，全系統不可重複）');
    });
}
/** 屬性填一填就即時組出規格說明；除非採購自己動過那一欄 */
function bdCompose() {
    if (BIND.textTouched) return;
    var parts = [];
    BIND.attrs.forEach(function (a) {
        var v = $.trim(String($('.bd-attr[data-id="' + a.attr_id + '"]').val() || ''));
        if (v !== '') parts.push(a.attr_name + v + (a.attr_unit || ''));
    });
    $('#bdSpecText').val(parts.join(' '));
}
function bdSaveNew() {
    // 「綁既有」分頁時共用檔的 Enter 規則會去點 .m-foot 的主要動作鈕（此時是隱藏的建立鈕），
    // 若不擋，在搜尋框按 Enter 會憑隱藏欄位建出一支料號——改成當成「再查一次」
    if (!$('#bdNew').is(':visible')) { bdSearch(); return; }
    var isNew = $('input[name=bdItemMode]:checked').val() === 'new';
    var d = { mode: 'new', pr_item_id: BIND.prItemId, category_id: $('#bdCat').val(),
              spec_text: $.trim($('#bdSpecText').val()), spec_code: $.trim($('#bdSpecCode').val()),
              unit_id: $('#bdUnit').val() || 0, location_id: $('#bdLoc').val() || 0,
              safety_qty: $('#bdSafe').val() || '' };
    var vals = {};
    $('.bd-attr').each(function () { var v = $.trim(String($(this).val() || '')); if (v !== '') vals[$(this).data('id')] = v; });
    d.attr_vals = JSON.stringify(vals);
    if (isNew) {
        d.item_id = 0; d.item_name = $.trim($('#bdItemName').val());
        if (!d.item_name) { bdErr('請輸入新品項的品名'); return; }
    } else {
        d.item_id = parseInt($('#bdItemSel').val(), 10) || 0;
        if (!d.item_id) { bdErr('請選一個既有品項，或改成「建立新品項」'); return; }
    }
    if (!d.spec_text) { bdErr('請填規格說明（例：Ø5 長100 HSS）——它是這支料號代表的東西'); return; }
    $('#bdErr').hide();
    bdSubmit(d, '已建立採購料號並綁定');
}
/** 綁完只更新那一列的料號欄（詢價／到貨兩張表格都有這一欄，欄位位置不同） */
function bdRefreshRow(prItemId) {
    var it = ((CUR && CUR.items) || []).filter(function (x) { return String(x.pr_item_id) === String(prItemId); })[0];
    if (!it) return;
    var $q = $('#quoteBody tr[data-id="' + prItemId + '"]');
    if ($q.length) {
        $q.children('td').eq(5).html(bindCell(it));            // 欄位：0 勾選 1 品名 2 規格 3 數量 4 單位 5 採購料號
        $q.children('td').eq(4).find('.bind-hint').remove();
        var lock = !!it.buy_spec_id;
        $q.find('.q-bname').val(it.buy_item_name || '').prop('readonly', lock).css({ background: lock ? '#EEE' : '', color: lock ? '#777' : '', cursor: lock ? 'not-allowed' : '' });
        $q.find('.q-bspec').val(it.buy_spec_text || '').prop('readonly', lock).css({ background: lock ? '#EEE' : '', color: lock ? '#777' : '', cursor: lock ? 'not-allowed' : '' });
    }
    var $r = $('#recvBody tr[data-id="' + prItemId + '"]');
    if ($r.length) {
        // data-spec 是「能不能入庫」的判定依據，跟著一起更新
        $r.attr('data-spec', it.buy_spec_id || it.spec_id || '').data('spec', it.buy_spec_id || it.spec_id || '');
        $r.children('td').eq(2).html(bindCell(it));
    }
}
function bdErr(msg, extraHtml) {
    $('#bdErr').html(esc(msg) + (extraHtml || '')).show();
}
/** 綁定共用出口：成功就回到原本那個視窗；重複則當場說明是哪一筆、可一鍵改綁 */
function bdSubmit(data, okMsg) {
    var d = $.extend({ pr_item_id: BIND.prItemId }, data);
    $('#bdSave,#bdClear').prop('disabled', true);
    api('bind_spec', d, 'POST').done(function (r) {
        if (r.conflict) {
            bdTab('new');
            bdErr(r.msg, r.spec_id ? ' <button class="pq-btn warm bd-pick" data-id="' + r.spec_id + '">改綁這筆</button>' : '');
            if (r.conflict === 'item' && r.item_id) {
                // 幫他切到「掛在既有品項」並選好那個同名品項，少一步手動找
                $('input[name=bdItemMode][value=exist]').prop('checked', true);
                if (!$('#bdItemSel option[value="' + r.item_id + '"]').length) { bdCatChanged(); }
                else { $('#bdItemSel').val(r.item_id); bdItemChanged(); }
            }
            return;
        }
        var prId = BIND.prItemId;
        api('req_detail', { req_id: CUR.req_id }).done(function (rr) {
            CUR = rr.req;
            closeMask('mBind');
            // 只換那一列的料號欄，不整個重畫——重畫會把採購剛打好還沒送出的單價／數量清掉
            if (BIND.back === 'quote' || BIND.back === 'recv') bdRefreshRow(prId);
            else openDetail(CUR.req_id);
        });
    }).fail(function (m) { bdErr('操作失敗：' + m); })
      .always(function () { $('#bdSave,#bdClear').prop('disabled', false); });
}
function saveRecv() {
    var lines = [], bad = '';
    $('#recvBody tr').each(function () {
        var $t = $(this);
        var qty = parseFloat($t.find('.rc-qty').val() || 0);
        if (!(qty > 0)) return;
        var left = parseFloat($t.data('left')) || 0;
        if (qty > left + 0.0001) { bad = '到貨數量不可超過未到量'; return; }
        var mode = $t.find('.rc-mode').val();
        var nmRow = $.trim($t.find('td:first').text());
        // 單價（可輸入算式）
        if (!calcPriceInput($t.find('.rc-price'))) { bad = '「' + nmRow + '」的單價算式有誤'; return; }
        // 入庫儲位：輸入文字要對得上開放的儲位清單（只有「入庫待領」必填）
        var locTxt = $.trim($t.find('.rc-loc').val() || ''), locId = 0;
        if (locTxt) {
            (META.recv_locations || META.locations || []).forEach(function (l) { if (l.location_code === locTxt) locId = parseInt(l.location_id, 10); });
            if (!locId && (mode === 'stock' || mode === 'direct')) { bad = '「' + nmRow + '」的入庫儲位「' + locTxt + '」不在可選清單內，請從清單挑選'; return; }
        }
        if (mode === 'stock' && !locId) { bad = '「' + nmRow + '」選了入庫待領，要指定入庫儲位'; return; }
        var catId = parseInt($t.find('.rc-cat').val() || 0, 10) || 0;
        if (mode === 'stock' && !$t.data('spec') && !catId) { bad = '「' + nmRow + '」沒有採購料號，入庫要選「品項種類」（不會建立料號）'; return; }
        lines.push({ pr_item_id: $t.data('id'), qty: qty, receive_mode: mode,
                     location_id: locId || 0, stock_category_id: catId || 0,
                     unit_price: $t.find('.rc-price').val() || '',
                     receiver_id: parseInt($t.find('.rc-recv').val(), 10) || 0,
                     remark: $t.find('.rc-remark').val() || '' });
    });
    var extras = [];
    $('#rcExtraBody tr').each(function () {
        var $t = $(this), nm = $.trim($t.find('.x-name').val() || '');
        if (!nm) return;
        var q = parseFloat($t.find('.x-qty').val() || 0);
        if (!(q > 0)) { bad = '細項「' + nm + '」的數量要大於 0'; return; }
        if (!calcPriceInput($t.find('.x-price'))) { bad = '細項「' + nm + '」的單價算式有誤'; return; }
        extras.push({ item_name: nm, spec_text: $t.find('.x-spec').val() || '', qty: q,
                      unit_price: $t.find('.x-price').val() || '', remark: $t.find('.x-remark').val() || '' });
    });
    if (bad) { alert(bad); return; }
    if (!lines.length && !extras.length) { alert('請至少填一筆到貨數量，或新增一筆細項'); return; }
    var vid = $('#rcVendor').data('vid') || '';
    if (!vid) { alert('請先綁定廠商：輸入廠商名稱或編號搜尋後，從清單點選'); $('#rcVendor').focus(); return; }
    var mil = $.trim($('#rcMileage').val() || '');
    if ($('#rcMileWrap').is(':visible') && mil !== '' && !/^\d{1,7}$/.test(mil)) { alert('里程數請填整數（公里），不確定可以留白'); return; }
    var grandFinal = '';
    if ($('#rcGrand').data('touched')) {
        if (!calcPriceInput($('#rcGrand'))) { alert('含稅總額的算式有誤'); return; }
        grandFinal = $('#rcGrand').val();
    }
    $('#btnSaveRecv').prop('disabled', true);
    api('receive', { req_id: CUR.req_id, replace_key: RC_EDIT ? RC_EDIT.key : '', rcpt_date: $('#rcDate').val(), vehicle_mileage: mil, vendor_id: vid,
                     erp_rcpt_no: $.trim($('#rcErp').val() || ''), grand_total_final: grandFinal,
                     extra_items: JSON.stringify(extras), lines: JSON.stringify(lines) }, 'POST')
    .done(function (r) {
        closeMask('mRecv'); reload(); loadBadges();
        alert(RC_EDIT ? '已修改進貨' : (r.status === 'received' ? '已全數到貨' : '已登錄部分到貨'));
    }).fail(fail).always(function () { $('#btnSaveRecv').prop('disabled', false); });
}

/* ── 記帳 / 簽核 ──────────────────────────── */
function openAcct() {
    var pms = ((META && META.pay_methods) || ['匯款', '支票', '現金', '信用狀', '貨到付款']).slice(), cur = CUR.pay_method || '';
    if (cur && pms.indexOf(cur) < 0) pms.unshift(cur);
    $('#aPayMethod').html('<option value="">（未填）</option>' + pms.map(function (m) { return '<option value="' + esc(m) + '">' + esc(m) + '</option>'; }).join('')).val(cur);
    $('#aInvNo').val(CUR.invoice_no || ''); $('#aInvDate').val(CUR.invoice_date || '');
    $('#aPayInfo').text(CUR.masked_vendor ? '＊＊＊' : (CUR.pay_status === 'paid' ? '已付（會計已沖帳）' : '未付')); checkInvNo();
    openMask('mAcct');
}
/** 發票號碼：輸入當下轉大寫、去空白並即時檢查格式（2 碼英文＋8 碼數字） */
function normInvNo() {
    var v = String($('#aInvNo').val() || '').toUpperCase().replace(/[\s-]+/g, '');
    return v;   // 不帶連字號：AB12345678
}
function checkInvNo() {
    var v = normInvNo(); $('#aInvNo').val(v);
    var bad = v !== '' && !/^[A-Z]{2}\d{8}$/.test(v);
    $('#aInvErr').text(bad ? '格式不正確：要是 2 碼英文加 8 碼數字，例如 AB12345678' : '').css('color', '#DD5138');
    $('#aInvNo').css('border-color', bad ? '#DD5138' : '');
    return !bad;
}
$(document).on('input', '#aInvNo', checkInvNo);
function saveAcct() {
    if (!checkInvNo()) { $('#aInvNo').focus(); return; }
    if (normInvNo() !== '' && !$('#aInvDate').val()) { alert('有發票號碼時請一併填發票日期（帳款月份要依發票日期判定）'); $('#aInvDate').focus(); return; }
    api('save_account', { req_id: CUR.req_id, invoice_no: normInvNo(), invoice_date: $('#aInvDate').val(), pay_method: $('#aPayMethod').val(),
        }, 'POST')
    .done(function (r) {
        closeMask('mAcct'); reload(); loadBadges();
        // 自動建立應付對帳的結果一定要講清楚（成功、或為什麼沒建），不然會計不知道要不要手動補
        if (r.acc && r.acc.message) alert((r.acc.warn ? '發票已儲存。\n注意：' : '發票已儲存。\n') + r.acc.message);
    }).fail(fail);
}
function openSign() {
    var q = CUR;
    var h = '<div class="pq-sec"><div class="pq-grid" style="margin:0;">' +
        fld('單號', esc(dispNo(q)) + (parseInt(q.is_urgent, 10) ? ' <span class="urg">急件</span>' : '')) +
        fld('申請人', esc(q.requester_name) + '／' + esc(q.dept_name || '') + (q.proxy_by_name ? ' <span class="urg" style="background:#F0A24B;color:#fff;">補單：' + esc(q.proxy_by_name) + '</span>' : '')) +
        fld('用途', q.purpose_type
            ? '<b>' + esc(ppTypeName(q.purpose_type)) + '</b>' + (ppRest(q.purpose_type, q.purpose_label) ? '　' + esc(ppRest(q.purpose_type, q.purpose_label)) : '')
            : '<span class="hint">未指定</span>') +
        (q.vehicle_mileage ? fld('里程數', esc(String(q.vehicle_mileage).replace(/\B(?=(\d{3})+(?!\d))/g, ',')) + ' 公里' + (q.vehicle_mileage_date ? '　(' + esc(q.vehicle_mileage_date.replace(/-/g, '.')) + ')' : '')) : '') +
        fld('廠商', esc(q.vendor_name || '—')) +
        fld('含稅總額', '<b class="money" style="font-size:18px;color:#8A5A2B;">' + money(q.grand_total) + '</b>') +
        fld('關卡', ['pending_sup', 'pending_top'].indexOf(q.status) >= 0 ? esc(META.statuses[q.status])
            : '第 ' + (q.pending_level || 1) + ' 關 / 共 ' + q.need_levels + ' 關') + '</div></div>';
    if (q.status === 'quoted' && (q.quotes || []).length) {
        // 詢價簽核：每個品項列出各家報價，預設最便宜；最高主管逐項挑要採用哪一家（不同廠商會自動拆單）
        h += '<div class="pq-wrap"><table class="pq-table"><thead><tr><th>品名</th><th>數量</th><th>採用哪一家報價</th><th>此品項備註（選填）</th></tr></thead><tbody>';
        q.items.forEach(function (it) {
            var offers = [];
            q.quotes.forEach(function (x) { (x.items || []).forEach(function (qi) { if (String(qi.pr_item_id) === String(it.pr_item_id)) offers.push({ q: x, qi: qi }); }); });
            offers.sort(function (a, b) { return parseFloat(a.qi.unit_price) - parseFloat(b.qi.unit_price); });
            h += '<tr><td class="l">' + esc(it.item_name) + '</td><td class="r">' + nz(it.qty_requested) + '</td><td class="l">' +
                 offers.map(function (o, i) {
                     return '<label style="display:block;margin:2px 0;font-weight:normal;cursor:pointer;"><input type="radio" class="adopt-radio" name="adopt_' + it.pr_item_id + '" data-item="' + it.pr_item_id + '" value="' + o.q.quote_id + '"' + (i === 0 ? ' checked' : '') + '> ' +
                            '<span class="' + (i === 0 ? 'q-cheap' : '') + '">' + esc(o.q.vendor_name || '') + '　單價 ' + money(o.qi.unit_price) + '　小計 ' + money(o.qi.amount) + (i === 0 ? '（最低）' : '') + '</span></label>';
                 }).join('') +
                 (offers.length === 1 ? '<label style="display:block;margin:2px 0;font-weight:normal;cursor:pointer;"><input type="radio" class="adopt-radio" name="adopt_' + it.pr_item_id + '" data-item="' + it.pr_item_id + '" value="-2"> 不採購</label>' : '') +
                 '<label style="display:block;margin:2px 0;font-weight:normal;cursor:pointer;"><input type="radio" class="adopt-radio" name="adopt_' + it.pr_item_id + '" data-item="' + it.pr_item_id + '" value="-1"> 退回重新詢價</label>' +
                 '</td>' +
                 '<td><input type="text" class="signItemNote" data-id="' + it.pr_item_id + '" maxlength="500" style="width:100%;min-width:160px;" autocomplete="off"></td></tr>';
        });
        h += '</tbody></table></div><div class="hint" style="margin-top:4px;">選了不同廠商的品項，核准後會自動拆成各廠商一張單；選「退回重新詢價」或「不採購」的品項會拆成另一張單（前者回到待詢價）。各家報價與附件請看單據詳情的「詢價紀錄」。</div>' +
             '<div class="pq-fld" style="margin-top:10px;"><label>整張單據的簽核意見（駁回必填）</label><textarea id="signNote"></textarea></div>';
        $('#signBody').html(h);
        openMask('mSign');
        return;
    }
    h += '<div class="pq-wrap"><table class="pq-table"><thead><tr><th>品名</th><th>規格</th><th>數量</th>' +
         '<th>單價</th><th>小計</th><th>此品項備註（選填）</th></tr></thead><tbody>';
    q.items.forEach(function (it) {
        h += '<tr><td class="l">' + esc(it.item_name) + '</td><td class="l">' + esc(it.spec_text || '') + '</td>' +
             '<td class="r">' + nz(it.qty_requested) + '</td><td class="r money">' + money(it.unit_price) + '</td>' +
             '<td class="r money">' + money(it.amount) + '</td>' +
             '<td><input type="text" class="signItemNote" data-id="' + it.pr_item_id + '" maxlength="500" style="width:100%;min-width:160px;" autocomplete="off"></td></tr>';
    });
    h += '</tbody></table></div><div class="pq-fld" style="margin-top:10px;"><label>整張單據的簽核意見（駁回必填）</label>' +
         '<textarea id="signNote"></textarea></div>';
    if (q.status === 'pending_sup' && !q.top_waived_by)
        h += '<label style="display:block;margin-top:8px;"><input type="checkbox" id="signSkipTop"> 核准後不須再給最高主管簽核（會記錄您與設定時間）</label>';
    $('#signBody').html(h);
    openMask('mSign');
}
function doSign(decision) {
    var note = $('#signNote').val().trim();
    if (decision === 'rejected' && !note) { alert('駁回必須填寫原因'); return; }
    var wasQuoted = CUR.status === 'quoted';
    if (!confirm(decision === 'approved' ? '確認核准這張採購單？' : '確認駁回？')) return;
    var itemNotes = $('.signItemNote').map(function () { var v = $.trim(this.value); return v ? { pr_item_id: $(this).data('id'), note: v } : null; }).get();
    api('sign', { req_id: CUR.req_id, decision: decision, note: note, item_notes: JSON.stringify(itemNotes), adopt: JSON.stringify((function () { var m = {}; $('.adopt-radio:checked').each(function () { m[$(this).data('item')] = parseInt(this.value, 10); }); return m; })()), skip_top: $('#signSkipTop').is(':checked') ? 1 : 0 }, 'POST').done(function (r) {
        closeMask('mSign'); reload(); loadBadges();
        alert((r.split || []).length && wasQuoted ? '已送出決定，並拆出新單：' + r.split.join('、') : r.status === 'canceled' ? '已決定不採購' : r.status === 'submitted' && wasQuoted ? '已退回重新詢價' : r.status === 'submitted' ? '已簽核完成，已通知採購詢價' : r.status === 'approved' ? '已核准，採購可下單' :
              r.status === 'rejected' ? '已駁回' : r.status === 'pending_top' ? '主管已核准，已轉送最高主管簽核' : '已核准第一關，已轉送下一關簽核');
    }).fail(fail);
}

/* ── 採購品主檔 ───────────────────────────── */
function loadItems() {
    $('#itemBody').html('<tr><td colspan="8" class="pq-empty">載入中…</td></tr>');
    var mc = String($('#mCat').val() || '');
    api('item_list', { kw: $('#mKw').val(), category_id: mc.indexOf('P:') === 0 ? '' : mc, purpose_type: mc.indexOf('P:') === 0 ? mc.substr(2) : '', tag_id: $('#mTag').val(),
                       page: MPAGE, page_size: MPS }).done(function (r) {
        if (!r.rows.length) { $('#itemBody').html('<tr><td colspan="8" class="pq-empty">尚無採購品，按「新增品項」建立</td></tr>'); }
        else {
            var h = '';
            r.rows.forEach(function (x) {
                var tg = (x.tags || []).map(function (t) { return '<span class="tag-chip">' + esc(t.tag_name) + '</span>'; }).join('');
                h += '<tr><td>' + esc(x.item_code) + '</td><td>' + (x.purpose_type ? '用途：' + esc(ppTypeName(x.purpose_type)) : esc(x.category_name)) +
                     (x.group_label ? '<div class="hint">' + esc(x.group_label) + '</div>' : '') + '</td>' +
                     '<td class="l"><a href="javascript:;" class="op-item" data-id="' + x.item_id + '">' + esc(x.item_name) + '</a></td>' +
                     '<td class="l">' + tg + '</td><td class="r">' + x.spec_cnt + '</td>' +
                     '<td class="r">' + nz(x.stock_qty) + '</td><td class="l">' + esc(x.default_vendor_name || '') + '</td>' +
                     '<td class="no-print"><button class="pq-btn op-item" data-id="' + x.item_id + '">編輯／規格</button></td></tr>';
            });
            $('#itemBody').html(h);
        }
        $('#mPgInfo').text('共 ' + r.total + ' 筆，第 ' + r.page + '/' + r.pages + ' 頁');
        var b = '<button ' + (r.page <= 1 ? 'disabled' : '') + ' data-p="' + (r.page - 1) + '">‹</button>';
        var from = Math.max(1, r.page - 2), to = Math.min(r.pages, from + 4);
        for (var i = from; i <= to; i++) b += '<button class="' + (i === r.page ? 'on' : '') + '" data-p="' + i + '">' + i + '</button>';
        b += '<button ' + (r.page >= r.pages ? 'disabled' : '') + ' data-p="' + (r.page + 1) + '">›</button>';
        $('#mPgBtns').html(b);
    }).fail(fail);
}
$(document).on('click', '#mPgBtns button', function () { MPAGE = parseInt($(this).data('p'), 10) || 1; loadItems(); });
$(document).on('click', '.op-item', function () { openItem($(this).data('id')); });

function showSavedToast(msg) {
    var $t = $('<div style="position:fixed;bottom:24px;left:50%;transform:translateX(-50%);background:#5b3a1e;color:#fff;padding:8px 16px;border-radius:6px;z-index:99999;font-size:13px;"></div>').text(msg).appendTo('body');
    setTimeout(function () { $t.fadeOut(300, function () { $t.remove(); }); }, 2600);
}
function openItem(id) {
    ITEMEDIT = { id: id || 0, specs: [], attrs: [], tags: [] };
    $('#itTitle').text(id ? '編輯品項' : '新增品項');
    $('#itName,#itNote,#itVendor').val(''); $('#itDup').empty();
    $('#itCat').val(META.categories.length ? META.categories[0].category_id : '');
    $('#itPurp').val(''); setItGroup('category');
    $('#itUnit').val(''); renderTagPick([]); $('#itTagNew').val('');
    renderGrpPick(0);
    $('#specSec').toggle(!!id);
    $('#specHint').text(id ? '' : '');
    if (!id) { $('#specBody').empty(); openMask('mItem'); return; }
    api('item_detail', { item_id: id }).done(function (r) {
        var it = r.item;
        $('#itCat').val(it.category_id); $('#itName').val(it.item_name);
        if (it.purpose_type) {
            if (!$('#itPurp option[value="' + it.purpose_type + '"]').length) $('#itPurp').append('<option value="' + esc(it.purpose_type) + '">' + esc(ppTypeName(it.purpose_type)) + '（已停用）</option>');
            $('#itPurp').val(it.purpose_type); setItGroup('purpose');
        } else setItGroup('category');
        $('#itUnit').val(it.default_unit_id || ''); $('#itNote').val(it.note || '');
        renderGrpPick(parseInt(it.group_id, 10) || 0);
        $('#itVendor').val(it.default_vendor_name || '').data('vid', it.default_vendor_id || '');
        ITEMEDIT.specs = it.specs || []; ITEMEDIT.attrs = it.attrs || [];
        if (it.brands) { BRANDS = it.brands; renderBrandOptions(); }   // 規格編輯的品牌下拉來源
        renderTagPick(it.tag_ids || []);
        renderSpecs();
        openMask('mItem');
    }).fail(fail);
}
/** 大類／小類下拉（選填）：gid 可為大類或小類 id */
function renderGrpPick(gid) {
    var G = META.groups || [], g1 = 0, g2 = 0;
    G.forEach(function (g) { if (parseInt(g.group_id, 10) === gid) { if (parseInt(g.parent_id, 10) > 0) { g1 = parseInt(g.parent_id, 10); g2 = gid; } else g1 = gid; } });
    var h = '<option value="">（大類：不設定）</option>';
    G.filter(function (g) { return parseInt(g.parent_id, 10) === 0; }).forEach(function (g) { h += '<option value="' + g.group_id + '">' + esc(g.group_name) + '</option>'; });
    $('#itGrp1').html(h).val(g1 || '');
    fillGrp2(g1, g2);
}
function fillGrp2(g1, g2) {
    var h = '<option value="">（小類：不設定）</option>';
    (META.groups || []).filter(function (g) { return g1 && parseInt(g.parent_id, 10) === g1; })
        .forEach(function (g) { h += '<option value="' + g.group_id + '">' + esc(g.group_name) + '</option>'; });
    $('#itGrp2').html(h).val(g2 || '').prop('disabled', !g1);
}
$(document).on('change', '#itGrp1', function () { fillGrp2(parseInt(this.value, 10) || 0, 0); });
function itGroupId() { return parseInt($('#itGrp2').val(), 10) || parseInt($('#itGrp1').val(), 10) || 0; }
$(document).on('click', '#itGrp1Add,#itGrp2Add', function () {
    var isSub = this.id === 'itGrp2Add', parent = isSub ? (parseInt($('#itGrp1').val(), 10) || 0) : 0;
    if (isSub && !parent) { alert('請先選大類，再新增它底下的小類'); return; }
    var name = $.trim(prompt(isSub ? '新小類名稱：' : '新大類名稱：') || '');
    if (!name) return;
    api('group_save', { group_name: name, parent_id: parent }, 'POST').done(function (r) {
        api('meta').done(function (m) {
            META.groups = m.groups;
            var gid = parseInt(r.group_id, 10);
            renderGrpPick(isSub ? gid : gid);
        });
    }).fail(fail);
});
function addQuickTag() {
    var v = $.trim($('#itTagNew').val() || '');
    if (!v) return;
    var cur = $('.tg-pick:checked').map(function () { return parseInt(this.value, 10); }).get();
    api('tag_quick', { tag_name: v }, 'POST').done(function (r) {
        var t = r.tag, tid = parseInt(t.tag_id, 10);
        if (!(META.tags || []).some(function (x) { return parseInt(x.tag_id, 10) === tid; })) META.tags.push(t);
        if (cur.indexOf(tid) < 0) cur.push(tid);
        renderTagPick(cur); $('#itTagNew').val('').focus();
        $('#mTag,#pkTag').html(optList(META.tags, 'tag_id', 'tag_name', '', '全部標籤'));
    }).fail(fail);
}
$(document).on('click', '#itTagAdd', addQuickTag);
$(document).on('keydown', '#itTagNew', function (e) { if (e.key === 'Enter') { e.preventDefault(); addQuickTag(); } });

function renderTagPick(sel) {
    var h = '';
    (META.tags || []).forEach(function (t) {
        h += '<label style="margin-right:10px;font-size:12px;font-weight:normal;color:#5b3a1e;">' +
             '<input type="checkbox" class="tg-pick" value="' + t.tag_id + '"' +
             (sel.indexOf(parseInt(t.tag_id, 10)) > -1 ? ' checked' : '') + '> #' + esc(t.tag_name) + '</label>';
    });
    $('#itTags').html(h || '<span class="hint">尚未建立標籤——在下方輸入框打 #標籤名稱 就能直接建立</span>');
}
function renderSpecs() {
    if (!ITEMEDIT.specs.length) {
        $('#specBody').html('<tr><td colspan="10" class="pq-empty">尚無規格——按「新增規格」加尺寸／顏色等變體</td></tr>'); return;
    }
    var h = '';
    ITEMEDIT.specs.forEach(function (s, i) {
        var low = s.safety_qty && parseFloat(s.stock_qty) < parseFloat(s.safety_qty);
        // 供應商：主要那家標星號，其餘只顯示家數（同規格可跟多家買）
        var vs = s.vendors || [], pri = vs.filter(function (v) { return v.is_primary === 1; })[0] || vs[0];
        var vTxt = !vs.length ? '<span class="hint">未設定</span>'
            : (esc(pri.vendor_name || pri.vendor_id) + (pri.vendor_part_no ? ' <span class="tag-chip">廠商料號 ' + esc(pri.vendor_part_no) + '</span>' : '') +
               (vs.length > 1 ? ' <span class="hint">等 ' + vs.length + ' 家</span>' : ''));
        h += '<tr><td>' + esc(s.spec_code) + '</td><td class="l">' + esc(s.spec_text) + '</td>' +
             '<td>' + (s.brand ? esc(s.brand) : '<span class="hint">—</span>') + '</td>' +
             '<td class="l">' + vTxt + '</td>' +
             '<td>' + esc(unitLabel(s.unit_id)) + '</td><td>' + esc(s.location_code || '') + '</td>' +
             '<td class="r">' + nz(s.safety_qty) + '</td>' +
             '<td class="r">' + nz(s.stock_qty) + (low ? ' <span class="urg">低於安全量</span>' : '') + '</td>' +
             '<td class="r money">' + (s.last_price ? money(s.last_price) : '—') + '</td>' +
             '<td class="no-print"><button class="pq-btn sp-edit" data-i="' + i + '">編輯</button> ' +
             (META.perms.canAdmin ? '<button class="pq-btn danger sp-del" data-id="' + s.spec_id + '">停用</button>' : '') +
             '</td></tr>';
    });
    $('#specBody').html(h);
}
$(document).on('click', '.sp-edit', function () { openSpec(ITEMEDIT.specs[$(this).data('i')]); });
$(document).on('click', '.sp-del', function () {
    if (!confirm('確定停用這個規格？（有庫存者不可停用）')) return;
    api('spec_delete', { spec_id: $(this).data('id') }, 'POST').done(function () { openItem(ITEMEDIT.id); }).fail(fail);
});

/** 歸類二選一：類別（庫存分類）或用途類別（只供採購這邊查詢，不是建立料號） */
function setItGroup(g) {
    $('input[name=itGroup][value=' + g + ']').prop('checked', true);
    $('#itCat').toggle(g === 'category'); $('#itPurp').toggle(g === 'purpose');
    $('#itGroupHint').text(g === 'purpose' ? '用途類別＝只在採購這邊方便查詢，不是建立料號，也不會產生庫存分類'
                                           : '類別＝庫存分類');
}
$(document).on('change', 'input[name=itGroup]', function () { setItGroup(this.value); });
function saveItem(next) {
    var name = $('#itName').val().trim();
    if (!name) { alert('請輸入品名'); return; }
    var grp = $('input[name=itGroup]:checked').val() || 'category';
    if (grp === 'purpose' && !$('#itPurp').val()) { alert('請選擇用途類別'); $('#itPurp').focus(); return; }
    var tags = $('.tg-pick:checked').map(function () { return parseInt(this.value, 10); }).get();
    api('item_save', { item_id: ITEMEDIT.id, group_by: grp, purpose_type: grp === 'purpose' ? $('#itPurp').val() : '',
        category_id: grp === 'category' ? $('#itCat').val() : '', item_name: name, group_id: itGroupId() || 0,
        default_unit_id: $('#itUnit').val() || 0, default_vendor_name: $('#itVendor').val(),
        default_vendor_id: $('#itVendor').data('vid') || '', note: $('#itNote').val(),
        tag_ids: JSON.stringify(tags) }, 'POST').done(function (r) {
        if (next === true) {
            // 連續建立：保留歸類／大小類／單位／標籤，只清掉品名、備註、廠商，立刻開下一筆
            var keep = { grp: grp, cat: $('#itCat').val(), purp: $('#itPurp').val(), g: itGroupId(),
                         unit: $('#itUnit').val(), tags: tags };
            loadItems(); openItem(0);
            setItGroup(keep.grp); $('#itCat').val(keep.cat); $('#itPurp').val(keep.purp);
            renderGrpPick(keep.g); $('#itUnit').val(keep.unit); renderTagPick(keep.tags);
            showSavedToast('已建立 ' + r.item_code + '「' + name + '」，可繼續輸入下一筆');
            $('#itName').focus();
            return;
        }
        if (!ITEMEDIT.id) { loadItems(); openItem(r.item_id); }
        else { alert('已儲存'); loadItems(); }
    }).fail(fail);
}

function openSpec(spec) {
    var s = spec || null;
    $('#spTitle').text(s ? '編輯規格' : '新增規格');
    $('#spText').val(s ? s.spec_text : ''); $('#spUnit').val(s ? (s.unit_id || '') : ($('#itUnit').val() || ''));
    $('#spCode').val(s ? (s.spec_code || '') : '');   // 新增時留白＝自動編號；編輯時可改號
    $('#spLoc').val(s ? (s.location_id || '') : ''); $('#spSafe').val(s ? nz(s.safety_qty) : '');
    var vals = {};
    if (s && s.attr_json) { try { vals = JSON.parse(s.attr_json) || {}; } catch (e) {} }
    var h = '';
    (ITEMEDIT.attrs || []).forEach(function (a) {
        var v = vals[a.attr_id] === undefined ? '' : vals[a.attr_id];
        h += '<div class="pq-fld"><label>' + esc(a.attr_name) + (a.attr_unit ? '（' + esc(a.attr_unit) + '）' : '') + '</label>';
        if (a.attr_type === 'select') {
            h += '<select class="sp-attr" data-id="' + a.attr_id + '"><option value="">—</option>';
            String(a.attr_options || '').split(',').forEach(function (o) {
                o = o.trim(); if (!o) return;
                h += '<option value="' + esc(o) + '"' + (o === v ? ' selected' : '') + '>' + esc(o) + '</option>';
            });
            h += '</select>';
        } else {
            h += '<input type="' + (a.attr_type === 'number' ? 'number' : 'text') + '" class="sp-attr" data-id="' +
                 a.attr_id + '" value="' + esc(v) + '" step="any">';
        }
        h += '</div>';
    });
    $('#spAttrs').html(h || '<div class="hint" style="grid-column:1/-1;">這個類別還沒設定規格屬性——可到「規格屬性設定」加（例：刀具＝直徑／長度／材質），或直接在下方輸入規格說明。</div>');
    $('#spAttrs').data('spec_id', s ? s.spec_id : 0);
    // 品牌（可打字或從清單選）＋ 供應商（同規格可跟多家買）
    $('#spBrand').val(s ? (s.brand || '') : '');
    renderBrandOptions();
    SV_ROWS = (s && s.vendors) ? s.vendors.map(function (v) { return $.extend({}, v); }) : [];
    // 新增規格時，品項若有預設廠商就先帶一列（只要補「廠商料號」，進貨時才對得到對方的品號）
    if (!s && !SV_ROWS.length && $('#itVendor').data('vid')) {
        SV_ROWS.push({ vendor_id: $('#itVendor').data('vid'), vendor_name: $('#itVendor').val(), vendor_part_no: '', ref_price: '', quote_date: '', is_primary: 1, note: '' });
    }
    $('#svKw').val(''); $('#svVendorList').empty();
    renderSpecVendors();
    openMask('mSpec');
}
function saveSpec() {
    var vals = {};
    $('.sp-attr').each(function () { var v = $(this).val(); if (v !== '') vals[$(this).data('id')] = v; });
    api('spec_save', { spec_id: $('#spAttrs').data('spec_id') || 0, item_id: ITEMEDIT.id,
        spec_text: $('#spText').val(), spec_code: $.trim($('#spCode').val()),
        attr_vals: JSON.stringify(vals), unit_id: $('#spUnit').val() || 0,
        location_id: $('#spLoc').val() || 0, safety_qty: $('#spSafe').val(),
        brand: $.trim($('#spBrand').val()), vendors: JSON.stringify(SV_ROWS) }, 'POST')
    .done(function (r) { closeMask('mSpec'); openItem(ITEMEDIT.id); }).fail(fail);
}

/* ── 用途設定（採購品主檔工具列；僅採購管理員） ── */
var PUR_ROWS = [], PUR_KINDS = {}, PUR_CHANGED = false;
function purSelHtml(obj, cur) {
    return Object.keys(obj).map(function (k) { return '<option value="' + esc(k) + '"' + (String(k) === String(cur) ? ' selected' : '') + '>' + esc(obj[k]) + '</option>'; }).join('');
}
function renderPurposes() {
    var h = PUR_ROWS.map(function (r, i) {
        var used = r.use_cnt > 0;
        return '<tr data-code="' + esc(r.code) + '">' +
            '<td><button class="pq-btn pm-up"' + (i === 0 ? ' disabled' : '') + '>▲</button><button class="pq-btn pm-dn"' + (i === PUR_ROWS.length - 1 ? ' disabled' : '') + '>▼</button></td>' +
            '<td class="l"><input type="text" class="pm-name" maxlength="20" value="' + esc(r.name) + '" style="width:100%;"></td>' +
            '<td class="l"><select class="pm-bind"' + (used ? ' disabled title="已有單據使用，不能改綁定資料"' : '') + '>' + purSelHtml(PUR_KINDS, r.bind_kind) + '</select></td>' +
            '<td><select class="pm-note"><option value="0"' + (r.note_mode === 0 ? ' selected' : '') + '>不顯示</option><option value="1"' + (r.note_mode === 1 ? ' selected' : '') + '>選填</option><option value="2"' + (r.note_mode === 2 ? ' selected' : '') + '>必填</option></select></td>' +
            '<td><select class="pm-act"><option value="1"' + (r.is_active ? ' selected' : '') + '>啟用</option><option value="0"' + (r.is_active ? '' : ' selected') + '>停用</option></select></td>' +
            '<td>' + (used ? r.use_cnt + ' 筆' : '<span class="hint">未使用</span>') + '</td>' +
            '<td><button class="pq-btn warm pm-save">儲存</button> ' +
            (used ? '<button class="pq-btn" disabled title="已被使用，不可刪除（可改停用）">不可刪除</button>' : '<button class="pq-btn danger pm-del">刪除</button>') + '</td></tr>';
    }).join('');
    $('#pmBody').html(h || '<tr><td colspan="7" class="pq-empty">尚未建立用途</td></tr>');
}
function openPurposeMgr() {
    api('purpose_list').done(function (r) {
        PUR_ROWS = r.rows; PUR_KINDS = r.bind_kinds; PUR_CHANGED = false;
        $('#pmBind').html(purSelHtml(PUR_KINDS, 'none'));
        renderPurposes(); openMask('mPurposeMgr');
    }).fail(fail);
}
// 用途會影響申請畫面、採購品篩選與自動簽核設定，關閉時有改過就整頁重新載入，讓所有選單吃到最新設定
window.closePurposeMgr = function () { closeMask('mPurposeMgr'); if (PUR_CHANGED) location.reload(); };
function purApply(r) { PUR_ROWS = r.rows; PUR_CHANGED = true; renderPurposes(); }
$(document).on('click', '#btnPurposes', openPurposeMgr);
$(document).on('click', '#pmAdd', function () {
    var n = $.trim($('#pmName').val());
    if (!n) { alert('請輸入用途名稱'); $('#pmName').focus(); return; }
    api('purpose_save', { name: n, bind_kind: $('#pmBind').val(), note_mode: $('#pmNote').val() }, 'POST')
        .done(function (r) { $('#pmName').val(''); purApply(r); }).fail(fail);
});
$(document).on('click', '.pm-save', function () {
    var $tr = $(this).closest('tr'), n = $.trim($tr.find('.pm-name').val());
    if (!n) { alert('請輸入用途名稱'); return; }
    api('purpose_save', { code: $tr.data('code'), name: n, bind_kind: $tr.find('.pm-bind').val(),
        note_mode: $tr.find('.pm-note').val(), is_active: $tr.find('.pm-act').val() }, 'POST')
        .done(function (r) { purApply(r); }).fail(fail);
});
$(document).on('click', '.pm-del', function () {
    var $tr = $(this).closest('tr');
    if (!confirm('刪除用途「' + $tr.find('.pm-name').val() + '」？\n（只有沒被任何單據或採購品使用過的才刪得掉）')) return;
    api('purpose_delete', { code: $tr.data('code') }, 'POST').done(function (r) { purApply(r); }).fail(fail);
});
$(document).on('click', '.pm-up,.pm-dn', function () {
    var $tr = $(this).closest('tr'), codes = PUR_ROWS.map(function (r) { return r.code; });
    var i = codes.indexOf(String($tr.data('code'))), j = $(this).hasClass('pm-up') ? i - 1 : i + 1;
    if (i < 0 || j < 0 || j >= codes.length) return;
    var t = codes[i]; codes[i] = codes[j]; codes[j] = t;
    api('purpose_sort', { codes: JSON.stringify(codes) }, 'POST').done(function (r) { purApply(r); }).fail(fail);
});

/* ── 品牌清單（採購維護）＋ 規格的供應商 ─────────────────
 * 使用者 2026-07-30 指示：品牌 ≠ 購買廠商；品牌可手動輸入或從清單選，清單由採購建立。
 */
var BRANDS = [], SV_ROWS = [];
function renderBrandOptions() {
    $('#brandOptions').html(BRANDS.filter(function (b) { return b.is_active === 1; })
        .map(function (b) { return '<option value="' + esc(b.brand_name) + '">'; }).join(''));
}
function loadBrands(cb) {
    api('brand_list', { all: 1 }).done(function (r) {
        BRANDS = r.brands || []; renderBrandOptions(); if (cb) cb();
    }).fail(function () { if (cb) cb(); });
}
function openBrandMgr() { loadBrands(function () { renderBrands(); openMask('mBrandMgr'); }); }
function renderBrands() {
    var h = BRANDS.map(function (b) {
        return '<tr data-id="' + b.brand_id + '"><td class="l">' + esc(b.brand_name) + '</td>' +
               '<td class="l">' + esc(b.note || '') + '</td>' +
               '<td>' + (b.use_cnt || 0) + '</td>' +
               '<td>' + (b.is_active === 1 ? '啟用' : '<span class="hint">已停用</span>') + '</td>' +
               '<td><button class="pq-btn bd-ren">改名</button> ' +
               (b.is_active === 1 ? '<button class="pq-btn danger bd-del">刪除</button>'
                                  : '<button class="pq-btn bd-on">啟用</button>') + '</td></tr>';
    }).join('');
    $('#bdBody').html(h || '<tr><td colspan="5" class="pq-empty">尚未建立品牌</td></tr>');
}
function addBrand() {
    var n = $.trim($('#bdName').val());
    if (!n) { alert('請輸入品牌名稱'); $('#bdName').focus(); return; }
    api('brand_save', { brand_name: n, note: $.trim($('#bdNote').val()) }, 'POST').done(function (r) {
        BRANDS = r.brands || []; $('#bdName,#bdNote').val(''); renderBrands(); renderBrandOptions();
    }).fail(fail);
}
$(document).on('click', '#bdAdd', addBrand);
$(document).on('click', '.bd-ren', function () {
    var id = $(this).closest('tr').data('id');
    var b = BRANDS.filter(function (x) { return String(x.brand_id) === String(id); })[0] || {};
    var n = prompt('品牌改名：', b.brand_name || '');
    if (n === null) return;
    n = $.trim(n); if (!n) return;
    if (b.use_cnt > 0 && !confirm('已有 ' + b.use_cnt + ' 個規格用這個品牌。\n改名只會改清單，既有規格上存的品牌名稱不會跟著改，確定？')) return;
    api('brand_save', { brand_id: id, brand_name: n, note: b.note || '', is_active: b.is_active }, 'POST')
        .done(function (r) { BRANDS = r.brands || []; renderBrands(); renderBrandOptions(); }).fail(fail);
});
$(document).on('click', '.bd-on', function () {
    var id = $(this).closest('tr').data('id');
    var b = BRANDS.filter(function (x) { return String(x.brand_id) === String(id); })[0] || {};
    api('brand_save', { brand_id: id, brand_name: b.brand_name, note: b.note || '', is_active: 1 }, 'POST')
        .done(function (r) { BRANDS = r.brands || []; renderBrands(); renderBrandOptions(); }).fail(fail);
});
$(document).on('click', '.bd-del', function () {
    var id = $(this).closest('tr').data('id');
    var b = BRANDS.filter(function (x) { return String(x.brand_id) === String(id); })[0] || {};
    if (!confirm('刪除品牌「' + (b.brand_name || '') + '」？\n若已有規格使用，會改成「停用」而不是真的刪掉（既有規格顯示不受影響）。')) return;
    api('brand_delete', { brand_id: id }, 'POST').done(function (r) {
        BRANDS = r.brands || [];
        if (r.disabled) alert('已有 ' + r.used + ' 個規格使用此品牌，已改為停用（不再出現在選單，既有資料不動）。');
        renderBrands(); renderBrandOptions();
    }).fail(fail);
});

/* 規格的供應商小表格 */
function renderSpecVendors() {
    if (!SV_ROWS.length) {
        $('#svBody').html('<tr><td colspan="7" class="pq-empty">尚未設定供應商——用下方搜尋加入廠商</td></tr>');
        return;
    }
    var h = SV_ROWS.map(function (v, i) {
        return '<tr data-i="' + i + '">' +
            '<td><input type="radio" name="svPri" class="sv-pri"' + (v.is_primary === 1 ? ' checked' : '') + '></td>' +
            '<td class="l">' + esc(v.vendor_name || '') + ' <span class="hint">' + esc(v.vendor_id || '') + '</span></td>' +
            '<td><input type="text" class="sv-pn" value="' + esc(v.vendor_part_no || '') + '" maxlength="60" style="width:110px;"></td>' +
            '<td><input type="number" class="sv-price" value="' + (v.ref_price == null ? '' : v.ref_price) + '" step="0.0001" style="width:100px;"></td>' +
            '<td><input type="date" class="sv-qd" value="' + esc((v.quote_date || '').substr(0, 10)) + '" style="width:140px;"></td>' +
            '<td><input type="text" class="sv-note" value="' + esc(v.note || '') + '" maxlength="200" style="width:130px;"></td>' +
            '<td class="no-print"><button class="pq-btn danger sv-del">移除</button></td></tr>';
    }).join('');
    $('#svBody').html(h);
}
$(document).on('change', '.sv-pri', function () {
    var i = $(this).closest('tr').data('i');
    SV_ROWS.forEach(function (v, k) { v.is_primary = (k === i) ? 1 : 0; });
});
$(document).on('input change', '.sv-pn, .sv-price, .sv-qd, .sv-note', function () {
    var $tr = $(this).closest('tr'), v = SV_ROWS[$tr.data('i')];
    if (!v) return;
    v.vendor_part_no = $tr.find('.sv-pn').val();
    v.ref_price      = $tr.find('.sv-price').val();
    v.quote_date     = $tr.find('.sv-qd').val();
    v.note           = $tr.find('.sv-note').val();
});
$(document).on('click', '.sv-del', function () {
    SV_ROWS.splice($(this).closest('tr').data('i'), 1);
    renderSpecVendors();
});
var _svTimer = null;
$(document).on('input', '#svKw', function () {
    var kw = $.trim(this.value);
    clearTimeout(_svTimer);
    if (!kw) { $('#svVendorList').empty(); return; }
    _svTimer = setTimeout(function () {
        api('search_vendor', { kw: kw }).done(function (r) {
            var h = (r.vendors || []).map(function (v) {
                return '<a href="#" class="sv-pick" data-id="' + esc(v.maker_id_no) + '" data-nm="' + esc(v.maker_id) + '" ' +
                       'style="display:inline-block;margin:2px 6px 2px 0;color:#b5762a;">' +
                       esc(v.maker_id) + '（' + esc(v.maker_id_no) + '）</a>';
            }).join('');
            $('#svVendorList').html(h || '<span class="hint">查無廠商</span>');
        }).fail(function () { $('#svVendorList').html('<span class="hint">搜尋失敗</span>'); });
    }, 250);
});
$(document).on('click', '.sv-pick', function (e) {
    e.preventDefault();
    var id = $(this).data('id'), nm = $(this).data('nm');
    if (SV_ROWS.some(function (v) { return String(v.vendor_id) === String(id); })) { alert('這家廠商已經在清單裡了'); return; }
    SV_ROWS.push({ vendor_id: id, vendor_name: nm, vendor_part_no: '', ref_price: '', quote_date: '',
                   is_primary: SV_ROWS.length ? 0 : 1, note: '' });   // 第一家自動當主要供應商
    $('#svKw').val(''); $('#svVendorList').empty();
    renderSpecVendors();
});

/* ── 標籤 / 屬性 / 設定 ───────────────────── */
function openTagMgr() { renderTags(); openMask('mTagMgr'); }
function renderTags() {
    var h = '';
    (META.tags || []).forEach(function (t) {
        h += '<tr><td class="l">' + esc(t.tag_name) + '</td><td>' + esc(t.color || '') + '</td>' +
             '<td><button class="pq-btn danger tg-del" data-id="' + t.tag_id + '">刪除</button></td></tr>';
    });
    $('#tgBody').html(h || '<tr><td colspan="3" class="pq-empty">尚無標籤</td></tr>');
}
function addTag() {
    var n = $('#tgName').val().trim();
    if (!n) { alert('請輸入標籤名稱'); return; }
    api('tag_save', { tag_name: n, color: '#F7E0BD' }, 'POST').done(function () {
        $('#tgName').val(''); refreshMetaTags();
    }).fail(fail);
}
$(document).on('click', '.tg-del', function () {
    if (!confirm('刪除標籤會一併解除所有品項上的這個標籤，確定？')) return;
    api('tag_delete', { tag_id: $(this).data('id') }, 'POST').done(refreshMetaTags).fail(fail);
});
function refreshMetaTags() {
    api('meta').done(function (r) {
        META.tags = r.tags;
        $('#mTag,#pkTag').html(optList(r.tags, 'tag_id', 'tag_name', '', '全部標籤'));
        renderTags();
        if ($('#mItem').hasClass('show')) renderTagPick($('.tg-pick:checked').map(function () { return parseInt(this.value, 10); }).get());
    });
}
function openAttrMgr() { loadAttrMgr(); openMask('mAttrMgr'); }
function loadAttrMgr() {
    api('attr_list', { category_id: $('#amCat').val() }).done(function (r) {
        var h = '';
        (r.attrs || []).forEach(function (a) {
            var t = { text: '文字', number: '數值', select: '下拉' }[a.attr_type] || a.attr_type;
            h += '<tr><td class="l">' + esc(a.attr_name) + '</td><td>' + esc(t) + '</td>' +
                 '<td class="l">' + esc(a.attr_options || '') + '</td><td>' + esc(a.attr_unit || '') + '</td>' +
                 '<td><button class="pq-btn danger am-del" data-id="' + a.attr_id + '">停用</button></td></tr>';
        });
        $('#amBody').html(h || '<tr><td colspan="5" class="pq-empty">這個類別尚未設定屬性</td></tr>');
    }).fail(fail);
}
function addAttr() {
    var n = $('#amName').val().trim();
    if (!n) { alert('請輸入屬性名稱'); return; }
    api('attr_save', { category_id: $('#amCat').val(), attr_name: n, attr_type: $('#amType').val(),
        attr_options: $('#amOpts').val(), attr_unit: $('#amUnit').val() }, 'POST').done(function () {
        $('#amName,#amOpts,#amUnit').val(''); loadAttrMgr();
    }).fail(fail);
}
$(document).on('click', '.am-del', function () {
    if (!confirm('停用此屬性？已存在的規格文字不受影響。')) return;
    api('attr_delete', { attr_id: $(this).data('id') }, 'POST').done(loadAttrMgr).fail(fail);
});
$(document).on('click', '#btnCfgAs', function () {
    EGAsDoc.open({ docs: CFG_AS.docs, current: CFG_AS.id, title: '採購單－AS 文件編號綁定', onSave: function (id, doc) {
        CFG_AS.id = id || 0;
        $('#cfgAsLabel').text(doc ? doc.doc_no + '（' + doc.doc_name + '）' : '尚未綁定');
    } });
});
$(document).on('change', '#cfgSupMode', function () { $('#cfgSupLvWrap').toggle($(this).val() === 'level'); });
function saveCfg() {
    api('save_settings', { top_mode: $('#cfgTopMode').val(), sup_mode: $('#cfgSupMode').val(), sup_level_max: $('#cfgSupLv').val(), as_doc_id: CFG_AS.id, l1: $('#cfgL1').val(), l2: $('#cfgL2').val(), nas_dir: $('#cfgNas').val(),
        auto_approve_types: JSON.stringify($('.cfgAutoType:checked').map(function () { return this.value; }).get()),
        recv_loc_ids: JSON.stringify($('.cfgRecvLoc:checked').map(function () { return parseInt(this.value, 10); }).get()),
        pay_methods: $('#cfgPayM').val(), invoice_methods: $('#cfgInvM').val(),
        print_header: $('#cfgPh').val(), print_footer: $('#cfgPf').val() }, 'POST')
    .done(function () {
        META.thresholds.l1 = parseFloat($('#cfgL1').val()); META.thresholds.l2 = parseFloat($('#cfgL2').val());
        META.print_header = $('#cfgPh').val(); META.print_footer = $('#cfgPf').val();
        $('#printHead').text(META.print_header || '');
        // 重撈一次，讓「目前實際使用／可否寫入」立刻反映剛存的路徑
        api('meta').done(function (r) { renderNasState(r); META.pay_methods = r.pay_methods; META.invoice_methods = r.invoice_methods; $('#cfgPayM').val((r.pay_methods || []).join('\n')); $('#cfgInvM').val((r.invoice_methods || []).join('\n')); });
        alert('已儲存設定');
    }).fail(fail);
}

})();
