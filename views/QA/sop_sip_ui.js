/**
 * sop_sip_ui.js — 作業標準書(SOP)／標準檢驗指導書(SIP) 前端
 * 建立：2026-09-21　｜　2026-09-21（二次）依使用者交辦那一批大改
 *
 * 由 sop_sip.php 提供：SS_API／SS_CSRF／SS_PERMS／SS_KINDS／SS_SCOPES／SS_SLOTS／SS_SLOTS_D／SS_STATUSES／SS_TODAY
 *   SS_SLOTS＝簽核的先後順序（製表→審核→核准）；SS_SLOTS_D＝簽章格由左到右的排法（核准→審核→製表）
 * 規則的唯一來源在後端 sopsip_lib.php，這裡只做「即時提示」，存檔仍以後端回覆為準（鐵律8）。
 *
 * 這一版的幾個重點
 *   ① 製程＝紙本上的「工程名稱」，一律從製程主檔模糊搜尋挑（209 筆，不可用攤開的下拉）
 *   ② 設備操作說明書綁「機台型號」，選了型號自動把在用的機台全部帶進來、可逐台勾掉
 *   ③ 綁定對象一選好就即時檢查「是不是已經有一份了」，有就擋下並直接給連結去更新那一份
 *   ④ 文件名稱自動產生（使用者改過就不再蓋掉）
 *   ⑤ 圖面與段落附件可旋轉——**只轉這份文件，原檔不動**（料號附件那張圖全站都看得到）
 */
var TAB = 'sop';            // 目前分頁
var ROWS = [];              // 目前清單（全部，分頁在前端做）
var PAGE = 1, PER = 8;   // 每頁預設 8 筆（使用者 2026-09-21 指定）
var CUR = null;             // 目前打開的文件 detail
var NEW = {};               // 新增跳窗目前的狀態（綁定對象、自動名稱有沒有被改過）
/* 剛按「新增」建出來、**還沒存過任何內容**的文件；關掉文件跳窗就自動刪除
   （使用者 2026-09-22：「建立完文件未存檔就自動視為刪除」）。
   FRESH 只在「建立當下」設起來，之後只要對這份文件有任何一次寫入成功就清掉（見 api()）。 */
var FRESH = null;           // {doc_id, ver_id, title}
var DIRTY = false;          // 文件跳窗打開之後有沒有被動過（決定要不要問一句再刪）
var TPL_CLEAN_SNAPSHOT = null;   // 「檢驗項目預設值」(tpl) 這一組目前畫面狀態的快照，渲染完/存檔後重設

function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
}
function num(v) { return parseInt(v, 10) || 0; }
/** 日期顯示一律 YYYY.MM.DD（ai-rules/20），走共用 egFmtDate，不自寫 */
function dispDate(s) { return (window.egFmtDate ? egFmtDate(s) : (s || '')) || ''; }
/**
 * 打開跳窗。
 * **後開的一定要疊在先開的上面**——全站的 `.ss-mask` z-index 都一樣（10200），
 * 同層時是「DOM 在後面的贏」，所以從「設定」跳窗裡按「插入符號」時，
 * `#maskPick`（HTML 寫在前面）會被 `#maskSet` 整個壓在底下，看得到卻點不到
 * （使用者 2026-09-23 回報：「插入符號按了跳窗出現在目前跳窗底下，無法點擊」）。
 * 所以開啟時算一次「目前開著的最高層」，自己再疊上去；關掉時還原，免得越疊越高。
 */
function openMask(id) {
    var $m = $('#' + id);
    var top = 0;
    $('.ss-mask.on').each(function () {
        if (this.id === id) return;
        var z = parseInt($(this).css('z-index'), 10) || 0;
        if (z > top) top = z;
    });
    if (top) $m.css('z-index', top + 10);
    $m.addClass('on');
}
function closeMask(id) {
    /* 設定跳窗關掉前一樣要過「檢驗項目預設值這一組還沒存檔」那關——X／「關閉」鈕／
       點遮罩外面／按 Esc 全部都是走這支關掉的，顧這裡一處就涵蓋全部入口。 */
    if (id === 'maskSet') {
        if (tplIsDirty() && !confirm('目前這一組「檢驗項目預設值」已經改過，但還沒按「儲存這一組」。' + NLNL
                + '按【確定】放棄這些修改並關閉。\n按【取消】留在這裡繼續編輯。')) return;
        TPL_CLEAN_SNAPSHOT = null;   // 真的要關了，不留著舊快照給下次誤判（同 tplGuardLeave 的理由）
    }
    $('#' + id).removeClass('on').css('z-index', '');   // 還原疊層，不然每開一次就高 10
    /* #maskPick 是「改綁定／挑使用設備／挑檢具／挑圖面」共用的跳窗，內容由各自的按鈕當場組出來。
       關掉時一定要把內容清掉：不清的話，只要有哪一次跳窗被打開卻沒重組內容（例如按到一個
       其實不存在的按鈕），畫面上就會出現**上一次用剩的舊內容**，看起來像「下拉選單內容不一樣」。 */
    if (id === 'maskPick') { $('#pickBody').empty(); $('#pickTitle').text('挑選'); }
    /* 看圖視窗：關掉時一定要把「釘在旁邊」的狀態也還原，否則下次開會是一個釘在上次位置的小窗 */
    if (id === 'maskImg') {
        $('#maskImg').removeClass('pin').find('.ss-modal').css({ left: '', top: '' });
        $('#imgPin').text('釘在旁邊');
    }
    if (id === 'maskDoc') {
        closeMask('maskImg');       // 圖面看到一半關掉文件，那張浮在畫面上的圖要跟著收起來
        ssFreshDiscard();           // 建立完沒存檔＝自動刪除
    }
}
/** 右下角的小提示（沒有阻斷性，不必按確定） */
function ssToast(msg) {
    var $t = $('#ssToast');
    if (!$t.length) $t = $('<div id="ssToast"></div>').appendTo('body');
    $t.text(msg).addClass('on');
    clearTimeout(ssToast._t);
    ssToast._t = setTimeout(function () { $t.removeClass('on'); }, 4000);
}
/**
 * 建立完卻一個字都沒存過的文件，關掉文件跳窗時自動刪除（使用者 2026-09-22 要求）。
 * 不這樣做的話，按了「新增」又改變主意，清單上就會永遠留一份空殼草稿，而且它還會佔住
 * 「同一個對象＋同一個製程只能有一份」的名額，下次要建同一份時反而被自己擋下來。
 *
 * 動過但沒存的情形**刻意問一句**：那是使用者真的填了東西只是忘了按存檔，
 * 直接刪掉就是把人家打的字丟掉（自動刪除的本意是清空殼，不是清內容）。
 */
function ssFreshDiscard() {
    var f = FRESH;
    if (!f || !num(f.doc_id)) return;
    FRESH = null;
    if (DIRTY) {
        if (confirm('「' + (f.title || '這份文件') + '」還沒有存過檔。\n\n'
                  + '按【確定】先存檔留下來。\n'
                  + '按【取消】直接刪除這份文件，剛才填的內容不會留下。')) {
            openMask('maskDoc');    // 先開回來：存檔若被擋下（例如製程只打字沒挑），使用者才看得到要修哪裡
            saveDoc(function () { closeMask('maskDoc'); load(true); });
            return;
        }
    }
    post('doc_delete', { doc_id: num(f.doc_id) }, function () {
        load(true);
        ssToast('「' + (f.title || '未命名') + '」建立後沒有存檔，已自動刪除。');
    });
}
$(document).on('click', '[data-close]', function () { closeMask($(this).data('close')); });
/* 點跳窗外面（遮罩）才關閉，而且**一定要「按下」與「放開」都在遮罩上**。
   只看 click 的話有兩種情況會把跳窗莫名其妙關掉，使用者看起來就是「按了沒反應」：
   ⑴ 原生下拉（select）彈出的選單是瀏覽器自己畫的視窗，點選項時底下的頁面可能收到一個
      落在遮罩上的 click；⑵ 在跳窗裡框選文字、滑鼠放開時滑到跳窗外面。 */
var MASK_DOWN = null;
$(document).on('mousedown', '.ss-mask', function (e) { MASK_DOWN = (e.target === this) ? this : null; });
$(document).on('click', '.ss-mask', function (e) {
    /* **一定要走 closeMask()，不可以直接 removeClass**：closeMask 還負責把共用跳窗的內容清乾淨，
       直接 removeClass 的話「點外面關掉」這條路就跳過清理，下一次開啟會看到上一次用剩的舊內容
       （使用者 2026-09-22 連兩次回報「改綁定對象的下拉內容不正確」）。 */
    if (e.target === this && MASK_DOWN === this) closeMask($(this).attr('id'));
    MASK_DOWN = null;
});
/* Esc 一樣要走 closeMask（同上理由）——關最上面那一個 */
$(document).on('keydown', function (e) {
    if (e.key !== 'Escape') return;
    var $m = $('.ss-mask.on').last();
    if ($m.length) closeMask($m.attr('id'));
});

function api(action, data, cb, method) {
    var d = $.extend({ action: action }, data || {});
    if ((method || 'GET') === 'POST') d.csrf = SS_CSRF;
    $.ajax({ url: SS_API, type: method || 'GET', data: d, dataType: 'json' })
        .done(function (res) {
            if (!res || !res.success) { alert((res && res.message) || '操作失敗'); return; }
            /* 這份文件只要有過任何一次寫入成功（存檔、送簽、帶圖面、上傳附件、改綁定、手動刪除…），
               它就不再是「建立完沒存檔」的空殼，關掉時絕對不可以再自動刪掉它 */
            if ((method || 'GET') === 'POST' && FRESH && $('#maskDoc').hasClass('on')) FRESH = null;
            if (cb) cb(res);
        })
        .fail(function (x) { alert('連線失敗（' + x.status + '）' + (x.responseText || '').slice(0, 200)); });
}
function post(action, data, cb) { api(action, data, cb, 'POST'); }

/* ══════════════════════ 共用：打字搜尋的建議清單 ══════════════════════ */
/*
 * 建議清單一律用 position:fixed 由 JS 定位——跳窗的 .m-body 是 overflow:auto 的捲動容器，
 * absolute 會被整個裁掉，症狀是「打了字卻沒有清單可以選」，只數 DOM 節點的測試抓不到。
 * 另外**手動改字就自動解除綁定**，否則會出現「畫面寫 A、實際綁著 B」而且完全看不出來。
 */
var $AC = $('<div class="ac-list"></div>').appendTo('body');
var acTimer = null, acSeq = 0, acCur = null, acIn = null;

/**
 * 打字搜尋主檔的自動完成。
 * `opt.hidden` 是固定的選擇器；**同一種欄位會出現好幾列時**（注意事項範本的客戶欄）
 * 改用 `opt.hiddenOf($in)` 取「這一列自己的」隱藏欄位——
 * 用固定選擇器的話，第 2 列挑客戶會把第 1 列的 id 寫掉，而且完全看不出來。
 */
function acAttach(inputSel, opt) {
    $(document).on('input', inputSel, function () {
        var $in = $(this);
        acIn = $in;
        var $hid = opt.hiddenOf ? opt.hiddenOf($in) : (opt.hidden ? $(opt.hidden) : null);
        if ($hid && $hid.length) $hid.val('');
        if (opt.onClear) opt.onClear();
        var kw = $in.val().trim();
        clearTimeout(acTimer);
        if (!kw) { $AC.hide(); return; }
        var my = ++acSeq;
        acTimer = setTimeout(function () {
            var act = (typeof opt.action === 'function') ? opt.action() : opt.action;
            api(act, opt.params ? opt.params(kw) : { kw: kw }, function (res) {
                if (my !== acSeq) return;          // 打字很快時只採用最後一次查詢的結果
                var rows = res.rows || [], h = '';
                $.each(rows, function (i, r) { h += '<div class="it" data-i="' + i + '">' + opt.row(r) + '</div>'; });
                acCur = opt;
                $AC.html(h || '<div class="it muted-help">查無資料</div>').data('rows', rows);
                var o = $in.offset(), st = $(window).scrollTop();
                /* 建議清單一出現就把 data-eg-hint 的提示氣泡收掉：兩個都浮在欄位下方同一個位置，
                   不收的話氣泡會壓在第一筆建議上（使用者 2026-09-22 回報「文字被欄位說明遮蔽」）。 */
                $('.eg-hint-pop').hide();
                $AC.css({ left: o.left, top: o.top - st + $in.outerHeight() + 2,
                          width: Math.max(320, $in.outerWidth()) }).show();
            });
        }, 180);
    });
}
$AC.on('click', '.it', function () {
    var rows = $AC.data('rows') || [], r = rows[num($(this).data('i'))];
    $AC.hide();
    if (!r || !acCur) return;
    acCur.pick(r, acIn);       // 第二個參數＝剛剛在打字的那一格（多列共用同一種欄位時要用）
});
$(document).on('click', function (e) {
    if (!$(e.target).closest('input').length && !$(e.target).closest($AC).length) $AC.hide();
});

/* ══════════════════════ 清單 ══════════════════════ */

function kindOptions(sel, withAll) {
    var h = withAll ? '<option value="">全部</option>' : '';
    $.each(SS_KINDS, function (k, d) {
        if (d.tab !== TAB) return;
        h += '<option value="' + k + '">' + esc(d.label) + '</option>';
    });
    $(sel).html(h);
}

/** keepPage=true 時留在目前這一頁（存完檔重新載入清單不該把人踢回第一頁） */
function load(keepPage) {
    var want = keepPage ? PAGE : 1;
    api('list', {
        tab: TAB, kind: $('#fKind').val() || '', scope: $('#fScope').val() || '',
        status: $('#fStatus').val() || '', year: $('#fYear').val() || '', kw: $('#fKw').val() || ''
    }, function (res) {
        ROWS = res.rows || [];
        PAGE = Math.max(1, want);
        renderList();
    });
}

function renderList() {
    var total = ROWS.length, pages = Math.max(1, Math.ceil(total / PER));
    if (PAGE > pages) PAGE = pages;
    var from = (PAGE - 1) * PER, part = ROWS.slice(from, from + PER);

    $('#listNote').html(total
        ? '共 <b>' + total + '</b> 份文件。點一列可打開內容；<b>版次</b>欄顯示的是現行版，'
          + '同一份文件的舊版次在文件裡的「版次歷程」看得到。'
        : '目前沒有符合條件的文件。按右上角「新增」建立第一份。');

    var h = '';
    $.each(part, function (i, r) {
        var bind;
        if (r.scope === 'machine') {
            bind = '<b>' + esc(r.machine_model || '') + '</b>'
                 + (r.asset_text ? '<br><span class="muted-help">' + esc(r.asset_text) + '</span>' : '')
                 + (num(r.machine_missing_cnt)
                     ? '<br><span class="muted-help" style="color:#A4541A;">同型號還有 '
                       + num(r.machine_missing_cnt) + ' 台未納入</span>' : '');
        } else if (r.scope === 'part') {
            bind = esc(r.part_no_text || '');
        } else {
            bind = '<span class="muted-help">通用</span>';
        }
        h += '<tr data-doc="' + num(r.doc_id) + '" data-ver="' + num(r.ver_id) + '">'
          + '<td>' + esc(r.kind_label) + '<br><span class="muted-help">' + esc(r.tab_label) + '｜' + esc(r.scope_label) + '</span></td>'
          + '<td>' + bind + '</td>'
          + '<td><b>' + esc(r.title) + '</b></td>'
          + '<td class="c">' + esc(r.proc_name || '') + '</td>'
          + '<td>' + esc(r.customer_name || '') + '</td>'
          + '<td class="c">' + esc(r.ver_no) + (num(r.ver_cnt) > 1 ? '<br><span class="muted-help">共 ' + num(r.ver_cnt) + ' 版</span>' : '') + '</td>'
          + '<td class="c">' + dispDate(r.form_date) + '</td>'
          + '<td class="c"><span class="st st-' + esc(r.status) + '">' + esc(r.status_label) + '</span></td>'
          + '<td class="c">' + num(r.sign_cnt) + ' / ' + num(r.sign_total) + '</td>'
          + '<td class="c">'
              + '<button class="btn btn-xs btn-warm-o act-open">開啟</button> '
              + '<button class="btn btn-xs btn-warm-o act-print">列印</button> '
              + '<button class="btn btn-xs act-del">刪除</button>'
          + '</td></tr>';
    });
    $('#tblList tbody').html(h || '<tr><td colspan="10" class="c muted-help" style="padding:16px;">沒有資料</td></tr>');

    var pg = '';
    if (pages > 1) {
        pg += '<span class="muted-help">第 ' + PAGE + ' / ' + pages + ' 頁</span>';
        pg += '<button data-pg="1">&laquo;</button>';
        for (var p = Math.max(1, PAGE - 2); p <= Math.min(pages, PAGE + 2); p++)
            pg += '<button data-pg="' + p + '"' + (p === PAGE ? ' class="on"' : '') + '>' + p + '</button>';
        pg += '<button data-pg="' + pages + '">&raquo;</button>';
    }
    pg += '　<span class="muted-help">每頁</span> <select id="perSel" data-eg-skip>'
        + [5, 8, 10, 20, 50].map(function (n) { return '<option value="' + n + '"' + (n === PER ? ' selected' : '') + '>' + n + '</option>'; }).join('')
        + '</select>';
    $('#pagerTop').html(pg);   // 下方那排已移除，右上角一排就夠
}

$(document).on('click', '.pager button[data-pg]', function () { PAGE = num($(this).data('pg')); renderList(); });
$(document).on('change', '#perSel', function () { PER = num($(this).val()) || 8; PAGE = 1; renderList(); });
$(document).on('click', '.ss-tab', function () {
    $('.ss-tab').removeClass('on'); $(this).addClass('on');
    TAB = $(this).data('tab');
    kindOptions('#fKind', true);
    load();
});
/* 關鍵字改成**打字即時篩選**（使用者 2026-09-30：不需要查詢按鈕）。
   350ms 防抖，跟報工紀錄查詢同一個節奏；**只要值真的變了才送**，
   否則游標移進移出也會重打一次查詢。
   欄位裡有字時**雙擊清空並解除篩選**——清空是共用檔 eg_input_rules.js 規則1 做的，
   它清完會補送 input 事件，所以這裡掛 input 就順便涵蓋了，不必另外綁 dblclick。 */
var KW_T = null, KW_LAST = null;
function kwSchedule() {
    var v = $('#fKw').val() || '';
    if (v === KW_LAST) return;
    KW_LAST = v;
    clearTimeout(KW_T);
    KW_T = setTimeout(function () { load(); }, 350);
}
$('#fKind,#fScope,#fStatus,#fYear').on('change', load);
$('#fKw').on('input', kwSchedule);
// Enter 立刻查（不等防抖）
$('#fKw').on('keydown', function (e) {
    if (e.which !== 13) return;
    e.preventDefault(); clearTimeout(KW_T); KW_LAST = $('#fKw').val() || ''; load();
});
$(document).on('click', '#tblList tbody tr', function (e) {
    var $t = $(e.target);
    if ($t.hasClass('act-print')) { doPrint(num($(this).data('ver'))); return; }
    if ($t.hasClass('act-del')) { delDoc(num($(this).data('doc')), $(this).find('td').eq(2).text()); return; }
    openDoc(num($(this).data('ver')));
});

/** 刪除：能不能刪由後端判定（管理員一律可刪；一般人只能刪自己建立、還沒核准過的） */
function delDoc(docId, title) {
    if (!docId) return;
    if (!confirm('確定刪除「' + title + '」這份文件？\n\n連同它的所有版次都會從清單上移除。')) return;
    post('doc_delete', { doc_id: docId }, function () { load(true); });
}


/* ══════════════════════ 兩層挑選器（唯一實作，四個地方共用） ══════════════════════
   ① 先點分類（機台依綁定的製程、量具依種類）② 再點項目；也可以直接打字跨分類搜尋。
   與線上檢驗「選擇本單使用的量具」同一套操作方式（使用者 2026-09-22 指定）。
   用法：ssPick({ box:'#xxx', mode:'model|machine|tool', multi:true/false,
                  sel:[已選的 value…], onChange:function(list){} })
   沿用 .eqgrid/.eq-cat/.eq-no/.eq-chip 那組樣式，不另外再刻一份。 */
var SSPICK = {};
function ssPick(cfg) {
    var st = SSPICK[cfg.box] = {
        box: cfg.box, mode: cfg.mode, multi: !!cfg.multi, onChange: cfg.onChange || function () {},
        groups: [], sel: {}, order: [], cat: null, kw: ''
    };
    $(cfg.box).html('<div class="sspk">'
        + '<div class="sspk-sel"></div>'
        + '<input type="text" class="sspk-kw" data-eg-hint="打分類、型號、名稱或編號直接搜尋" style="margin-bottom:6px;">'
        + '<div class="sspk-pane"><span class="muted-help">載入中…</span></div></div>');
    // asof＝表單日期：停用的機台與量具在「那一天還沒停用」時照樣要挑得到（補舊資料用）
    api('equip_pick', { mode: cfg.mode, kw: '', asof: cfg.asof || $('#nDate').val() || '' }, function (res) {
        /* **回來的時候要先確認這個挑選器還是「現在這一個」**：切換適用範圍會重建挑選器，
           前一次的請求晚回來就會把上一個模式的卡片畫進去，畫面上就變成「內容跟選的不一樣」
           （使用者 2026-09-22 回報改綁定對象的內容不正確）。 */
        if (SSPICK[cfg.box] !== st) return;
        st.groups = res.groups || [];
        $.each(cfg.sel || [], function (i, v) { ssPickAdd(st, String(v)); });
        ssPickRender(st);
    });
    return st;
}
function ssPickFind(st, v) {
    var hit = null;
    $.each(st.groups, function (i, g) {
        $.each(g.rows || [], function (j, r) {
            if (String(r.value) === String(v) || (r.id && String(r.id) === String(v))) { hit = [g, r]; return false; }
        });
        return hit ? false : true;
    });
    return hit;
}
function ssPickAdd(st, v) {
    var f = ssPickFind(st, v); if (!f || st.sel[v]) return;
    st.sel[v] = { value: f[1].value, id: f[1].id || 0, no: f[1].no, name: f[1].name || '', cat: f[0].group };
    st.order.push(v);
}
function ssPickList(st) { return $.map(st.order, function (v) { return st.sel[v]; }); }
function ssPickRender(st) {
    var $b = $(st.box), kw = String($b.find('.sspk-kw').val() || '').trim().toLowerCase();
    var words = kw ? kw.split(/\s+/) : [], h = '';
    function hit(r, cat) {
        if (!words.length) return true;
        var hay = ((r.no || '') + ' ' + (r.name || '') + ' ' + (r.sub || '') + ' ' + cat).toLowerCase();
        for (var i = 0; i < words.length; i++) if (hay.indexOf(words[i]) < 0) return false;
        return true;
    }
    function btn(r, cat) {
        var on = !!st.sel[r.value];
        return '<button type="button" class="eq-no sspk-it' + (on ? ' on' : '') + '" data-v="' + esc(r.value) + '">'
             + esc(r.no) + '<small>' + (on ? '✔ 已選（再點一次取消）' : esc(r.name || r.sub || cat)) + '</small></button>';
    }
    if (words.length) {
        var rows = [];
        $.each(st.groups, function (i, g) { $.each(g.rows || [], function (j, r) { if (hit(r, g.group)) rows.push([g, r]); }); });
        h = '<div class="eq-sub">符合「' + esc(kw) + '」<b>' + rows.length + '</b> 項（清空搜尋回到分類）</div><div class="eqgrid">';
        $.each(rows, function (i, x) { h += btn(x[1], x[0].group); });
        h += '</div>';
        if (!rows.length) h = '<span class="muted-help">查無符合的項目。</span>';
    } else if (st.cat === null) {
        h = '<div class="eq-sub">① 先點分類</div><div class="eqgrid">';
        $.each(st.groups, function (i, g) {
            if (!g.rows || !g.rows.length) return;
            var n = 0; $.each(g.rows, function (j, r) { if (st.sel[r.value]) n++; });
            h += '<button type="button" class="eq-cat sspk-cat' + (n ? ' has-sel' : '') + '" data-i="' + i + '">'
               + esc(g.group) + '<small>' + (g.kind === 'tool' ? '量具　' : '機台　') + g.rows.length + ' 項'
               + (n ? '　已選 ' + n : '') + '</small></button>';
        });
        h += '</div>';
    } else {
        var g2 = st.groups[st.cat] || { rows: [] };
        h = '<div class="eq-sub">② 點' + (st.mode === 'tool' ? '量具' : (st.mode === 'model' ? '型號' : '機台'))
          + (st.multi ? '（可以連續點好幾項，再點一次取消）' : '') + '　'
          + '<button type="button" class="btn btn-xs btn-warm-o sspk-back">← 換一個分類</button></div><div class="eqgrid">';
        $.each(g2.rows || [], function (i, r) { h += btn(r, g2.group); });
        h += '</div>';
    }
    $b.find('.sspk-pane').html(h);
    var c = '';
    $.each(st.order, function (i, v) {
        var s = st.sel[v]; if (!s) return;
        c += '<span class="eq-chip"><span class="c">' + esc(s.cat) + '</span><span>' + esc(s.no) + '</span>'
           + '<button type="button" class="x sspk-rm" data-v="' + esc(v) + '">×</button></span>';
    });
    $b.find('.sspk-sel').html('<b class="muted-help">已選：</b>'
        + (c || '<span class="eq-none">（尚未選擇）</span>'));
    st.onChange(ssPickList(st));
}
function ssPickOf(el) { var $b = $(el).closest('.sspk').parent(); return SSPICK['#' + $b.attr('id')]; }
$(document).on('click', '.sspk-cat', function () { var st = ssPickOf(this); st.cat = num($(this).data('i')); ssPickRender(st); });
$(document).on('click', '.sspk-back', function () { var st = ssPickOf(this); st.cat = null; ssPickRender(st); });
$(document).on('click', '.sspk-it', function () {
    var st = ssPickOf(this), v = String($(this).data('v'));
    if (st.sel[v]) { delete st.sel[v]; st.order = st.order.filter(function (x) { return x !== v; }); }
    else {
        if (!st.multi) { st.sel = {}; st.order = []; }   // 單選：一次只留一個
        ssPickAdd(st, v);
    }
    ssPickRender(st);
});
$(document).on('click', '.sspk-rm', function (e) {
    e.stopPropagation();
    var st = ssPickOf(this), v = String($(this).data('v'));
    delete st.sel[v]; st.order = st.order.filter(function (x) { return x !== v; });
    ssPickRender(st);
});
$(document).on('input', '.sspk-kw', function () {
    var st = ssPickOf(this);
    clearTimeout(st._t);
    st._t = setTimeout(function () { ssPickRender(st); }, 150);
});

/* ══════════════════════ 新增 ══════════════════════ */

$('#btnNew').on('click', function () {
    kindOptions('#nKind', false);
    NEW = { titleTouched: false, machines: [], partMachines: [], dups: [] };
    $('#nErr').text(''); $('#nDup').html('');
    $('#nModelVal').val(''); $('#nToolId').val('');
    $('#nPart').val(''); $('#nPartId').val('');
    // 機台型號／量具／使用機台一律用兩層挑選器（先點分類再點項目），與線上檢驗挑量具同一套
    /* 機台型號**可以多選**（使用者 2026-09-23：「機台要可以多選型號」）——
       同一份 SOP 常常涵蓋好幾種型號的機器。挑到的型號底下的機台會全部帶進來再逐台勾。
       欄位裡存的是排序後以「、」串起來的型號字串，後端 ss_models_join() 會再正規化一次。 */
    ssPick({ box: '#nModelPick', mode: 'model', multi: true, onChange: function (l) {
        var vs = modelsJoin($.map(l, function (x) { return x.value; }));
        $('#nModelVal').val(vs);
        if (vs) loadModelMachines(vs);
        else { NEW.machines = []; $('#nMachines').html('先選機台型號（可以多選）。').addClass('muted-help'); }
        probe();
    } });
    ssPick({ box: '#nToolPick', mode: 'tool', multi: false, onChange: function (l) {
        $('#nToolId').val(l.length ? num(l[0].id) : '');   // 綁定存的是 Tool_id，不是編號文字
        probe();
    } });
    ssPick({ box: '#nPartMachines', mode: 'machine', multi: true, onChange: function (l) {
        NEW.partMachines = $.map(l, function (x) { return num(x.id); });
    } });
    ssProcSet('n', []);
    $('#nCus').val(''); $('#nCusId').val('');
    $('#nTitle').val(''); $('#nVer').val('01');
    $('#nVariant').val(''); fillVariantList();
    $('#nDate').val(SS_TODAY); $('#nNote').val('初訂');
    $('#nApplyTpl').prop('checked', true);
    $('#nMachines').html('先選機台型號（可以多選）。').addClass('muted-help');
    syncScope();
    /* 文件種類卡：預設選第一種，兩個原始下拉收起來（要手動改組合時才展開）。
       使用者 2026-09-30：三種 SOP 的建立模板要分開，不要混在同一組欄位裡。 */
    var _types = nTypeRender(null);
    if (_types.length) nTypePick(_types[0].kind, _types[0].scope, _types[0].layout);
    else $('.krow').show();
    openMask('maskNew');
});
/* 型式改了要重問一次重複——它是判定鍵的一部分，不重問就會「畫面說重複、其實不重複」 */
$(document).on('input', '#nVariant', probe);
/* 表單日期改了也要重問：停用的機台與量具是以這一天判在不在用的 */
$(document).on('change', '#nDate', function () {
    var v = $('#nModelVal').val();
    if (v) loadModelMachines(v);      // 停用機台的清單會跟著變
    probe();
});

/** 版面換了就重算「這個版面可以用哪些適用範圍」，並把分頁（SOP／SIP）標出來 */
/**
 * 多個機台型號 → 存起來的字串（**一定要排序**，與後端 ss_models_join() 同一套規則）。
 * 不排序的話，同樣兩個型號換個挑選順序就會變成不同的字串，重複判定會整個比不中而且不報錯。
 */
function modelsJoin(arr) {
    var out = [];
    $.each(arr || [], function (i, s) {
        s = $.trim(String(s || ''));
        if (s && out.indexOf(s) < 0) out.push(s);
    });
    out.sort();
    return out.join('、');
}
/** 新增跳窗的型式建議清單（datalist），開啟跳窗時填一次 */
function fillVariantList() {
    var opts = window.SS_VARIANTS || [];
    $('#nVariantList').html($.map(opts, function (s) { return '<option value="' + esc(s) + '">'; }).join(''));
}
function syncScope() {
    var kind = $('#nKind').val(), h = '';
    // 後備清單要跟後端 ss_kind_scopes() 一樣是四種全給，寫成別的內容就等於前端偷偷多了一套規則
    var allow = (window.SS_KIND_SCOPES && SS_KIND_SCOPES[kind]) || ['machine', 'tool', 'general', 'part'];
    $.each(allow, function (i, s) { h += '<option value="' + s + '">' + esc(SS_SCOPES[s]) + '</option>'; });
    $('#nScope').html(h);
    var tab = (SS_KINDS[kind] ? SS_KINDS[kind].tab : 'sop');
    $('#nTabTag').text(tab === 'sip' ? 'SIP 標準檢驗指導書' : 'SOP 作業標準書');
    syncScopeFields();
}

/** 適用範圍換了就決定哪幾列要出現（機台／料號／檢驗項目代入） */
function syncScopeFields() {
    var kind = $('#nKind').val(), s = $('#nScope').val();
    $('.mrow').toggle(s === 'machine');
    $('.trow').toggle(s === 'tool');
    $('.prow').toggle(s === 'part');
    /* 標準檢驗指導書**不綁機台**（使用者 2026-10-01：那是 QC 的檢驗指導書，
       本來就不需要綁機台）；判定與後端 ss_scope_has_machines() 同一條。 */
    $('.pmrow').toggle(s === 'part' && kind !== 'sip');
    $('.srow').toggle(kind === 'sip');
    // 客戶：綁料號時由料號主檔帶入，欄位唯讀；通用型才可以自己挑
    var byPart = (s === 'part');
    $('#nCus').prop('readonly', byPart).toggleClass('ro-auto', byPart);
    $('#nCusHint').text(byPart ? '綁了料號就由料號主檔自動帶入，不用也不可以自己打。'
                               : '通用型文件可以自己挑客戶（打編號或簡稱從清單選），不挑也可以。');
    /* 設備操作說明書不綁製程：machine_list 本來就有製程類別，再綁一次就是同一份資訊兩個來源。
       **綁量具的也不綁製程**（使用者 2026-09-23），後端 ss_doc_save 會再歸零一次。 */
    var noProc = (kind === 'equip' || s === 'tool');
    $('#nProcLab,#nProc').closest('.frm').find('#nProcLab').toggle(!noProc);
    $('#nProcCell').toggle(!noProc);
    if (noProc) ssProcSet('n', []);
    probe();
}
$('#nKind').on('change', syncScope);
$('#nScope').on('change', function () {
    $('#nPart').val(''); $('#nPartId').val('');
    $('#nToolId').val(''); $('#nModelVal').val('');
    $('#nMachines').html('先選機台型號（可以多選）。').addClass('muted-help');
    NEW.machines = []; NEW.partMachines = [];
    // 換了適用範圍＝前面挑的綁定對象已經不適用，三個挑選器一起重來（留著會送出對不上的 id）
    $.each(['#nModelPick', '#nToolPick', '#nPartMachines'], function (i, b) {
        var st = SSPICK[b]; if (!st) return;
        st.sel = {}; st.order = []; st.cat = null;
        $(b).find('.sspk-kw').val('');
        ssPickRender(st);
    });
    syncScopeFields();
});

/* 綁定對象：機台型號 */


/** 選了型號就把該型號在用的機台全部帶進來（使用者拍板），再逐台勾掉不適用的 */
function loadModelMachines(model) {
    // 帶表單日期：那一天還沒停用的機台照樣要列得出來（補舊 SOP 用，使用者 2026-09-23）
    api('machines_by_model', { model: model, asof: $('#nDate').val() || '' }, function (res) {
        NEW.machines = res.rows || [];
        var h = '';
        var multi = (NEW.machines || []).length && String(model).indexOf('、') >= 0;
        $.each(NEW.machines, function (i, m) {
            h += '<label><input type="checkbox" class="nmchk" value="' + num(m.machine_id) + '" checked> '
               + '<span class="mno">' + esc(m.asset_no || '(未編號)') + '</span> ' + esc(m.field_no || '')
               // 多選型號時一定要標出這一台是哪個型號的，不然一堆編號看不出誰是誰
               + (multi ? ' <span class="muted-help">' + esc(m.machine_model || '') + '</span>' : '')
               + (num(m.off) === 1 ? ' <span class="muted-help">（已停用 ' + esc(dispDate(m.off_date))
                    + '，表單日期在停用之前才列出來）</span>' : '') + '</label>';
        });
        $('#nMachines').removeClass('muted-help')
            .html(h || '<span class="muted-help">這些型號在表單日期當時沒有在用的機台。</span>');
        probe();
    });
}

/* 綁定對象：量具（檢驗設備一覽表） */

/* 綁定對象：料號 */
acAttach('#nPart', {
    action: 'search_part', hidden: '#nPartId',
    onClear: function () { $('#nCus').val(''); $('#nCusId').val(''); probe(); },
    row: function (r) {
        return '<span class="hit">' + esc(r.D_Setting_Id) + '</span>　' + esc(r.customer || r.Customer_Id || '')
             + '　<span class="muted-help">#' + num(r.d_id) + '</span>';
    },
    pick: function (r) { $('#nPart').val(r.D_Setting_Id); $('#nPartId').val(r.d_id); probe(); }
});

/* ══════════ 製程可以綁多個：挑一個加一個，畫成可移除的標籤 ══════════
   pfx＝n（新增跳窗）／f（文件跳窗）；#{pfx}Proc 只是「打字找製程」的輸入框，
   真正送出的是 #{pfx}ProcNo（逗號串起來的製程編號）。 */
var SSPROC = { n: [], f: [] };
function ssProcSet(pfx, list) {
    SSPROC[pfx] = list || [];
    $('#' + pfx + 'Proc').val('');
    ssProcRender(pfx);
}
function ssProcRender(pfx) {
    var ro = pfx === 'f' && !(CUR && CUR.can_edit), h = '';
    $.each(SSPROC[pfx], function (i, p) {
        h += '<span class="procchip">' + esc(p.name) + ' <span class="muted-help">#' + num(p.no) + '</span>'
           + (ro ? '' : '<b class="procchip-x" data-pfx="' + pfx + '" data-no="' + num(p.no) + '" title="移除">×</b>')
           + '</span>';
    });
    if (!h && ro) h = '<span class="muted-help">（未指定）</span>';
    $('#' + pfx + 'ProcChips').html(h);
    $('#' + pfx + 'ProcNo').val($.map(SSPROC[pfx], function (p) { return num(p.no); }).join(','));
}
function ssProcAdd(pfx, no, name) {
    no = num(no);
    if (!no) return;
    var has = $.grep(SSPROC[pfx], function (p) { return num(p.no) === no; }).length;
    if (!has) SSPROC[pfx].push({ no: no, name: name });
    $('#' + pfx + 'Proc').val('');
    ssProcRender(pfx);
}
function ssProcAfter(pfx) {
    if (pfx === 'n') probe();
    else { DIRTY = true; refreshBindTags(); }
}
$(document).on('click', '.procchip-x', function () {
    var pfx = $(this).data('pfx'), no = num($(this).data('no'));
    SSPROC[pfx] = $.grep(SSPROC[pfx], function (p) { return num(p.no) !== no; });
    ssProcRender(pfx);
    ssProcAfter(pfx);
});

/* 製程（＝工程名稱） */
acAttach('#nProc', {
    action: 'search_process',
    row: function (r) {
        return '<span class="hit">' + esc(r.process_name) + '</span>　<span class="muted-help">編號 '
             + num(r.process_no) + '　' + esc(r.process_type || '') + '</span>';
    },
    pick: function (r) { ssProcAdd('n', r.process_no, r.process_name); probe(); }
});

/* 客戶（只有通用型用得到） */
acAttach('#nCus', {
    action: 'search_customer', hidden: '#nCusId',
    row: function (r) {
        return '<span class="hit">' + esc(r.customer_id) + '</span>　' + esc(r.customer || '')
             + '　<span class="muted-help">' + esc(r.customer_full || '') + '</span>';
    },
    pick: function (r) { $('#nCus').val(r.customer); $('#nCusId').val(r.customer_id); }
});

/* 使用者自己動過文件名稱就不再自動蓋掉 */
$(document).on('input', '#nTitle', function () { NEW.titleTouched = true; });
$(document).on('change', '.nmchk', probe);

/**
 * 綁定對象一變就問後端三件事：會不會撞到既有文件、自動名稱是什麼、（綁料號時）客戶是誰。
 * 放同一支是刻意的——分兩支會送兩次一樣的參數。
 */
var probeTimer = null;
function probe() {
    clearTimeout(probeTimer);
    probeTimer = setTimeout(function () {
        var kind = $('#nKind').val(), s = $('#nScope').val();
        if (!kind || !s) return;
        // 重複判定要比機台集合、客戶與型式，所以這三樣也要一起送（與存檔時送的完全一樣）
        var mids = [];
        if (s === 'part') mids = (NEW.partMachines || []).slice();
        else $('.nmchk:checked').each(function () { mids.push(num($(this).val())); });
        var p = {
            kind: kind, scope: s,
            machine_model: $('#nModelVal').val() || '',
            part_d_id: num($('#nPartId').val()),
            tool_id: num($('#nToolId').val()),
            process_nos: $('#nProcNo').val() || '',
            machine_ids: JSON.stringify(mids),
            customer_id: s === 'part' ? '' : ($('#nCusId').val() || ''),
            variant: $('#nVariant').val() || '',
            asof: $('#nDate').val() || ''
        };
        if (s === 'machine' && !p.machine_model) { $('#nDup').html(''); return; }
        if (s === 'tool' && !p.tool_id) { $('#nDup').html(''); return; }
        if (s === 'part' && !p.part_d_id) { $('#nDup').html(''); return; }
        api('bind_probe', p, function (res) {
            NEW.dups = res.dups || [];
            NEW.siblings = res.siblings || [];
            NEW.variantsUsed = res.variants_used || [];
            NEW.variantMax = num(res.variant_max) || 3;
            if (!NEW.titleTouched && res.title) $('#nTitle').val(res.title);
            if (res.customer) {
                $('#nCus').val(res.customer.name || '');
                $('#nCusId').val(res.customer.id || '');
            }
            /* 綁料號時製程改從「這個料號的 BOM 上出現過的製程」挑
               ——使用者 2026-10-01 回報標準檢驗指導書新建時沒有這個挑選。
               查不到製令就維持原本的打字搜尋，不然新料號會變成選不到製程。 */
            if (s === 'part') nProcPick(res.part_processes || []);
            if (kind === 'sip') {
                var n = (res.default_items || []).length;
                var cfg = res.proc_cfg || {};
                $('#nApplyTpl').prop('checked', n > 0 && num(cfg.auto_apply) === 1);
                $('#nTplHint').text(n > 0
                    ? '這個製程目前有 ' + n + ' 個預設項目（含標準項目），代入之後仍然可以逐列刪掉不要的。'
                    : '這個製程還沒有設定預設的檢驗項目（要設定請按右上角「設定」→ 檢驗項目預設值）。');
            }
            renderDup();
        });
    }, 200);
}

/**
 * 重複判定的提示（使用者 2026-09-23 重新定調）：
 * **料號（或機台型號／量具）＋製程＋機台明細＋客戶＋型式，五項全部相同才算重複。**
 * 只有「真正五項都一樣」的才擋下；其餘同對象的文件列在下面當提醒，
 * 並標出是哪裡不一樣（機台／客戶／型式），不然使用者只看到「有一份一樣的」卻找不到差在哪。
 */
function renderDup() {
    var dups = NEW.dups || [], sib = NEW.siblings || [];
    if (!dups.length && !sib.length) { $('#nDup').html(''); return; }
    var h = '';
    if (dups.length) {
        h += '<div class="dup-box"><div class="t">已經有一份「料號／機台型號、製程、機台、客戶、型式」完全相同的文件，不可以再建一份</div>';
        $.each(dups, function (i, d) {
            h += '<div class="row"><b>' + esc(d.title) + '</b>　版次 ' + esc(d.ver_no || '')
               + '　' + esc(d.status_label || '') + '　<span class="muted-help">'
               + esc(d.created_by_name || '') + ' 建立於 ' + dispDate(d.created_at) + '</span>　'
               + '<button class="btn btn-xs btn-warm dup-go" data-ver="' + num(d.ver_id) + '">開啟並更新這一份</button></div>';
        });
        h += '<div class="muted-help" style="margin-top:5px;">'
           + '如果這其實是<b>不同的作業內容</b>（例如同一台機器的上下料／架機／偏擺確認），'
           + '請在下面的「型式」填上分別，就可以各建一份。</div></div>';
    }
    if (sib.length) {
        h += '<div class="note-box" style="margin-top:6px;"><b>同一個對象底下已經有這幾份</b>（不算重複，只是讓你確認沒有重覆做）：';
        $.each(sib, function (i, d) {
            h += '<div style="margin-top:3px;">・' + esc(d.title)
               + (d.variant ? '　型式：' + esc(d.variant) : '　<span class="muted-help">未分型式</span>')
               + (d.diff_why ? '　<span class="muted-help">（' + esc(d.diff_why) + '）</span>' : '')
               + '　<button class="btn btn-xs btn-warm-o dup-go" data-ver="' + num(d.ver_id) + '">開啟</button></div>';
        });
        var used = (NEW.variantsUsed || []).length;
        h += '<div class="muted-help" style="margin-top:4px;">已經用掉 ' + used + ' 種型式，'
           + '同一個對象＋製程＋機台＋客戶底下最多 ' + num(NEW.variantMax || 3) + ' 種。</div></div>';
    }
    $('#nDup').html(h);
}
$(document).on('click', '.dup-go', function () {
    var v = num($(this).data('ver'));
    closeMask('maskNew');
    if (v) openDoc(v);
});

$('#nSave').on('click', function () {
    var kind = $('#nKind').val(), s = $('#nScope').val(), err = [];
    if (!$('#nTitle').val().trim()) err.push('文件名稱');
    if (!$('#nDate').val()) err.push('表單日期');
    if (s === 'machine' && !$('#nModelVal').val()) err.push('機台型號（要從清單挑，打字不選不算）');
    if (s === 'tool' && !num($('#nToolId').val())) err.push('量具（要從清單挑，打字不選不算）');
    if (s === 'part' && !num($('#nPartId').val())) err.push('料號（要從清單挑，打字不選不算）');
    if ($('#nProc').val().trim()) err.push('製程（打了字但沒有從清單挑）');
    if (err.length) { $('#nErr').text('還沒填：' + err.join('、')); return; }
    if (NEW.dups && NEW.dups.length) {
        $('#nErr').text('已經有一份完全相同的文件了（料號／機台、製程、機台明細、客戶、型式都一樣）。'
                      + '請直接更新那一份，或在「型式」填上分別（例如 上下料／架機／偏擺確認）。');
        return;
    }
    $('#nErr').text('');

    var ids = [];
    if (s === 'part') {
        // 綁料號時的「使用機台」是選填，而且可以跨型號累加，所以另外記在 NEW.partMachines
        ids = (NEW.partMachines || []).slice();
    } else {
        $('.nmchk:checked').each(function () { ids.push(num($(this).val())); });
        if (s === 'machine' && !ids.length) { $('#nErr').text('至少要勾一台機器編號。'); return; }
    }

    if ($('#nDate').length && !ssDateHint($('#nDate'), 'nDateHint')) {
        $('#nErr').text('表單日期超過可接受的範圍，請先修正。'); $('#nDate').focus(); return;
    }
    post('doc_save', {
        kind: kind, scope: s,
        layout: (NEW && NEW.layout) || 'std',
        machine_model: s === 'machine' ? $('#nModelVal').val() : '',
        machine_ids: JSON.stringify(ids),
        tool_id: s === 'tool' ? num($('#nToolId').val()) : 0,
        part_d_id: s === 'part' ? num($('#nPartId').val()) : 0,
        process_nos: $('#nProcNo').val() || '',
        customer_id: s === 'part' ? '' : ($('#nCusId').val() || ''),
        variant: $('#nVariant').val() || '',
        title: $('#nTitle').val(),
        ver_no: $('#nVer').val(), form_date: $('#nDate').val(), rev_note: $('#nNote').val(),
        apply_default: $('#nApplyTpl').is(':checked') ? 1 : 0
    }, function (res) {
        closeMask('maskNew');
        /* 剛建出來、還沒存過內容：關掉文件跳窗就自動刪除（見 ssFreshDiscard 的說明） */
        FRESH = { doc_id: num(res.doc_id), ver_id: num(res.ver_id), title: $('#nTitle').val() || '' };
        load();
        openDoc(num(res.ver_id));
    });
});

/* ══════════════════════ 文件內容 ══════════════════════ */

function openDoc(verId) {
    if (!verId) return;
    api('detail', { ver_id: verId }, function (res) {
        CUR = res;
        renderDoc();
        openMask('maskDoc');
    });
}

function fileUrl(id) { return 'sopsip_file.php?id=' + num(id); }

/**
 * 綁定狀態小籤（唯一實作）。使用者 2026-09-22 要求：需要綁定的欄位，真的綁到主檔之後
 * 要看得到打勾與被綁定的編號，才確認得了。**只打字沒從清單挑不算綁定**——那種情況
 * 客戶會被後端安靜地不存、製程會被擋下，畫面上原本一點跡象都沒有。
 * @param ok   有沒有真的綁到（一律看「存下來的 id」，不是看輸入框有沒有字）
 * @param code 綁到什麼（客戶編號／製程編號／主檔 id），印出來給人核對
 * @param why  沒綁到時的原因或下一步
 */
function bindTag(ok, code, why) {
    return ok ? '<span class="bt bt-ok" title="已經綁到主檔">✓ 已綁定　' + esc(code) + '</span>'
              : '<span class="bt bt-no">未綁定' + (why ? '　' + esc(why) : '') + '</span>';
}

/** 製程與客戶是打字挑的，隨時可能變，所以每次改動都重畫一次小籤 */
function refreshBindTags() {
    if ($('#btProc').length) {
        var pnos = $.map(SSPROC.f, function (p) { return num(p.no); }), ptx = ($('#fProc').val() || '').trim();
        $('#btProc').html(bindTag(pnos.length > 0 && !ptx, '製程編號 ' + pnos.join('、'),
            ptx ? '打了字沒從清單挑，存檔會被擋下' : '尚未選擇'));
    }
    if ($('#btCus').length) {
        var cid = ($('#fCusId').val() || '').trim(), ctx = ($('#fCus').val() || '').trim();
        $('#btCus').html(bindTag(cid !== '', '客戶編號 ' + cid,
            ctx ? '打了字沒從清單挑，存檔不會存到客戶' : '尚未選擇'));
    }
}
/* 挑完之後又自己改字＝綁定已經對不上了，一律把綁定解除（不解除就會「畫面寫 A、實際綁著 B」，
   而且完全看不出來——溝通管理那個自動完成踩過同一個坑）。 */
$(document).on('input', '#fProc', refreshBindTags);
$(document).on('input', '#fCus', function () {
    if (($(this).val() || '') !== ($(this).data('picked') || '')) $('#fCusId').val('');
    refreshBindTags();
});

/** 表頭：三種版面各自的欄位 */
function headHtml() {
    var v = CUR.ver, d = CUR.doc, ro = CUR.can_edit ? '' : ' readonly';
    var h = '<div class="sec"><h5>表頭</h5><div class="frm">';
    h += '<label>文件名稱</label><div class="wide"><input id="fTitle" value="' + esc(d.title) + '"' + ro + '></div>';

    if (d.scope === 'tool') {
        var tm = CUR.machine_meta || {};
        h += '<label>量具編號</label><div class="bindline"><input value="' + esc(tm.asset_text || '') + '" readonly>'
           + bindTag(num(d.tool_id) > 0, '量具主檔 #' + num(d.tool_id)) + '</div>'
           + '<label>量具種類</label><div><input value="' + esc(tm.m_name || '') + '" readonly></div>';
    } else if (d.scope === 'machine') {
        var mm = CUR.machine_meta || {};
        var mcnt = (CUR.machines || []).length;
        h += '<label>機台型號</label><div class="bindline"><input value="' + esc(d.machine_model || '') + '" readonly>'
           + bindTag(!!(d.machine_model || ''), '機台主檔　' + mcnt + ' 台') + '</div>'
           + '<label>機器編號</label><div><input value="' + esc(mm.asset_text || '') + '" readonly></div>';
        if ((CUR.machine_missing || []).length) {
            var mis = [];
            $.each(CUR.machine_missing, function (i, m) { mis.push(m.asset_no || m.field_no); });
            h += '<div class="full muted-help" style="color:#A4541A;">同型號還有 ' + mis.length
               + ' 台沒有納入這份 SOP：' + esc(mis.join('、'))
               + (CUR.can_edit ? '　<button class="btn btn-xs btn-warm-o" id="btnEditMachines">調整機器編號</button>' : '')
               + '</div>';
        } else if (CUR.can_edit) {
            h += '<div class="full"><button class="btn btn-xs btn-warm-o" id="btnEditMachines">調整機器編號</button></div>';
        }
    } else if (d.scope === 'part') {
        var pm = CUR.machines || [];
        h += '<label>產品料號</label><div class="bindline"><input value="' + esc(d.part_no_text || '') + '" readonly>'
           + bindTag(num(d.part_d_id) > 0, '料號主檔 #' + num(d.part_d_id)) + '</div>'
           + '<label>使用機台</label><div class="bindline"><input value="'
           + esc(pm.length ? $.map(pm, function (m) { return (m.asset_no || m.field_no || m.machine || ''); }).join('、') : '')
           + '" readonly title="這個料號實際在哪幾台機器上做；要改請按下方「改綁定對象／適用範圍」">'
           + bindTag(pm.length > 0, '機台主檔　' + pm.length + ' 台', '選填，尚未指定') + '</div>'
           + '<label>客戶名稱</label><div class="bindline"><input class="ta-c" value="' + esc(d.customer_name || '') + '" readonly '
           + 'title="綁了料號就由料號主檔決定，不可手打">'
           + bindTag(!!(d.customer_id || ''), '客戶編號 ' + (d.customer_id || ''), '這個料號的主檔沒有綁客戶') + '</div>';
    } else {
        h += '<label>適用範圍</label><div><input value="通用（不綁特定機台或料號）" readonly></div>'
           + '<label>客戶名稱</label><div class="bindline"><span class="ac-wrap"><input id="fCus" class="ta-c" value="'
           + esc(d.customer_name || '') + '"' + ro + ' data-eg-hint="打客戶編號或簡稱"></span>'
           + '<input type="hidden" id="fCusId" value="' + esc(d.customer_id || '') + '">'
           + '<span id="btCus"></span></div>';
    }

    /* 製程＝紙本上的「工程名稱」。
       設備操作說明書不綁製程（機台主檔本來就有製程類別）；
       **綁量具的也不綁製程**（使用者 2026-09-23：「量具也不需要製程欄位」）——
       量具的操作說明書講的是「這支量具怎麼用」，跟走到哪一關製程無關。 */
    if (CUR.kind !== 'equip' && d.scope !== 'tool') {
        SSPROC.f = $.map(CUR.doc_procs || [], function (p) { return { no: num(p.process_no), name: p.process_name }; });
        h += '<label>製程</label><div class="wide"><div id="fProcChips"></div>'
           + '<input type="hidden" id="fProcNo">';
        if (CUR.can_edit) {
            if ((CUR.part_processes || []).length) {
                /* 使用者 2026-09-30：製程要顯示 BOM 製程提供選擇（此料號所有 BOM 出現過的製程）。
                   查不到 BOM 時仍退回打字搜尋，不然新料號會變成選不到製程。 */
                h += bomProcSelHtml(CUR.part_processes)
                   + '<div class="muted-help">清單就是這個料號的製令上實際跑過的製程（括號是幾張製令）；可以加好幾個。</div>';
            } else {
                h += '<div class="bindline"><span class="ac-wrap"><input id="fProc" data-eg-hint="打製程名稱或編號，可加好幾個"></span>'
                   + '<span id="btProc"></span></div>';
            }
        }
        h += '</div>';
    }
    /* 型式（使用者 2026-09-23）：同一個料號＋製程＋機台＋客戶底下可以再分最多三種型式，
       例如有隆齒／無隆齒，或同一台機器的上下料／架機／偏擺確認。
       **它是重複判定的一部分**——不填就代表「未分型式」，那本身也算一種。 */
    var vopt = CUR.variant_options || [];
    h += '<label>型式</label><div class="wide"><input id="fVariant" list="ssVariantList" value="'
       + esc(d.variant || '') + '"' + ro + ' data-eg-hint="例如 有隆齒／上下料，可留空" style="max-width:220px;">'
       + '<datalist id="ssVariantList">'
       + $.map(vopt, function (s) { return '<option value="' + esc(s) + '">'; }).join('')
       + '</datalist>'
       + '<span class="muted-help">　同一個料號＋製程＋機台＋客戶底下，'
       + '只要型式不同就可以各有一份（最多 ' + num(CUR.variant_max || 3) + ' 種）；留空＝未分型式。</span></div>';

    // 自動建立的文件可能綁錯適用範圍，開放管理員改（使用者 2026-09-22 要求）
    if (SS_PERMS.canAdmin && CUR.can_edit) {
        h += '<label>適用範圍</label><div class="wide">'
           + '<span class="muted-help">目前是「' + esc(SS_SCOPES[d.scope] || d.scope) + '」　</span>'
           + '<button class="btn btn-xs btn-warm-o" id="btnReScope">改綁定對象／適用範圍</button></div>';
    }
    // 列印紙張（預設：綁機台或量具＝A4 直式、料號相關＝A3 橫式）
    var pp = CUR.paper || {};
    h += '<label>列印紙張</label><div class="wide">'
       + '<select id="fPaper"' + (CUR.can_edit ? '' : ' disabled') + '>';
    $.each(CUR.papers || { A4: 'A4', A3: 'A3' }, function (k, lab) {
        h += '<option value="' + k + '"' + (k === pp.size ? ' selected' : '') + '>' + esc(lab) + '</option>';
    });
    h += '</select> <select id="fOrient"' + (CUR.can_edit ? '' : ' disabled') + '>';
    $.each(CUR.orients || { portrait: '直式', landscape: '橫式' }, function (k, lab) {
        h += '<option value="' + k + '"' + (k === pp.orient ? ' selected' : '') + '>' + esc(lab) + '</option>';
    });
    h += '</select><span class="muted-help">　沒特別改就用預設：綁機台或量具＝A4 直式，綁料號＝A3 橫式。</span></div>';
    h += '<label>版次</label><div><input id="fVer" value="' + esc(v.ver_no) + '"' + ro + '></div>'
       + '<label>表單日期</label><div><input type="date" id="fDate" value="' + esc(v.form_date || '') + '"' + ro + '></div>'
       + '<label>修改說明</label><div class="wide"><input id="fRev" value="' + esc(v.rev_note || '') + '"' + ro + '>'
       + '<div class="muted-help" style="margin-top:3px;">修改記錄上，<b>最舊的那一版固定印「制訂」</b>，'
       + '其餘印「修訂　＋　這裡填的內容」。匯入時自動填的「紙本匯入」「初訂」不會印出來。</div></div>';

    if (CUR.kind === 'equip') {
        h += '<label>機器製造商</label><div><input id="f_m_maker" value="' + esc(v.m_maker || '') + '"' + ro + '></div>'
           + '<label>機器名稱</label><div><input id="f_m_name" value="' + esc(v.m_name || '') + '"' + ro + '></div>'
           + '<label>型式規格</label><div><input id="f_m_spec" value="' + esc(v.m_spec || '') + '"' + ro + '></div>'
           + '<label>加工適用範圍</label><div><input id="f_m_range" value="' + esc(v.m_range || '') + '"' + ro + '></div>';
        if (CUR.can_edit) {
            h += '<div class="full muted-help">這四欄建立時已由機台主檔自動帶入，可以改成紙本上的寫法；'
               + '要重新照主檔帶一次請按 <button class="btn btn-xs btn-warm-o" id="btnRefillMachine">重新帶入</button></div>';
        }
    } else if (CUR.kind === 'process') {
        /* 綁機台的文件，上面的「機台型號／機器編號」就是使用設備，這裡不再重複開一個欄位
           （使用者 2026-09-22：「上方已經顯示機器編號，下方就不要重複有使用設備」）。
           **綁量具的同理**（使用者 2026-09-23：「綁定量具應該就不需要另外綁定使用設備
           跟不需要預計工時」）——上面的量具編號就是它用的設備，而量具的操作說明書
           講的是「怎麼用這支量具」，沒有工時可言。
           列印時的「使用設備」那一格改由綁定的機器編號直接帶出，所以紙本不會因此變空白。 */
        /* 標準作業流程SOP 一樣不開這兩欄（使用者 2026-09-30 回報「表頭已經有設定使用機台，
           為什麼下方又要有使用設備，整個讓人搞不清楚要填甚麼」）——它的加工機種就是上面
           綁的機台，紙本上也沒有預計工時這一格。 */
        if (d.scope !== 'machine' && d.scope !== 'tool' && !ssIsGsop()) {
            h += '<label>使用設備</label><div class="wide"><input id="f_use_equip" value="' + esc(v.use_equip || '') + '"' + ro + '>'
               + (CUR.can_edit ? '<div class="muted-help" style="margin-top:3px;">'
                   + '<button class="btn btn-xs btn-warm-o" id="btnPickEquip">從機台挑（可複選機器編號）</button>'
                   + '　也可以直接打字。</div>' : '') + '</div>';
        }
        if (d.scope !== 'tool' && !ssIsGsop()) {
            h += '<label>預計工時</label><div><input id="f_est_hours" value="' + esc(v.est_hours || '') + '"' + ro + '></div>';
        }
    }
    h += '</div></div>';
    return h;
}

/* ───────────── 段落（文字 ＋ 可加附件圖，列印時接在該段下方） ───────────── */

function secBox(id, key, label, val, hint) {
    var ro = CUR.can_edit ? '' : ' readonly';
    return '<div class="sec"><h5>' + esc(label) + '<span class="muted-help">' + esc(hint) + '</span></h5>'
         + '<textarea id="' + id + '" style="width:100%;min-height:96px;border:1px solid var(--line);'
         + 'border-radius:4px;padding:5px 7px;font-size:13px;line-height:1.7;"' + ro + '>' + esc(val || '') + '</textarea>'
         + '<div class="secwrap" data-sec="' + esc(key) + '">' + secFilesHtml(key) + '</div>'
         + '</div>';
}

/** 某一段的附件縮圖列（上傳後只重畫這一段，不整頁重載） */
function secFilesHtml(key) {
    var list = (CUR.section_files || {})[key] || [];
    var h = '<div class="secfiles">';
    $.each(list, function (i, f) {
        var nm = String(f.orig_name || f.file_name || '');
        var isImg = /\.(jpe?g|png|gif|bmp|webp)$/i.test(nm);
        h += '<div class="secfile" data-file="' + num(f.file_id) + '">'
           + (isImg
               ? '<img src="' + fileUrl(f.file_id) + '&t=' + (new Date()).getTime() + '" title="' + esc(nm) + '">'
               : '<a class="nofile" href="' + fileUrl(f.file_id) + '" target="_blank">'
                 + '<i class="fa fa-file-o fa-2x"></i><br>開啟檔案</a>')
           + '<div class="nm">' + esc(nm) + '</div>';
        if (CUR.can_edit) {
            h += '<div class="ops">'
               + (isImg
                   ? '<button class="btn btn-xs btn-warm-o f-rot" data-file="' + num(f.file_id) + '" data-deg="-90" title="左轉">↺</button> '
                     + '<button class="btn btn-xs btn-warm-o f-rot" data-file="' + num(f.file_id) + '" data-deg="90" title="右轉">↻</button> '
                   : '')
               + '<button class="btn btn-xs sf-del" data-file="' + num(f.file_id) + '">刪除</button></div>';
        }
        h += '</div>';
    });
    h += '</div>';
    if (CUR.can_edit) {
        h += '<div style="margin-top:5px;">'
           + '<button class="btn btn-xs btn-warm-o sec-up" data-sec="' + esc(key) + '">加附件圖</button>'
           + '<span class="muted-help">　加上去的圖列印時會接在這一段文字下方。</span></div>';
    }
    return h;
}

/** 設備操作說明書的三大段（都可以加附件圖） */
function equipHtml() {
    var v = CUR.ver;
    return secBox('f_op_method', 'op_method', '操作方法', v.op_method, '一行一個步驟')
         + secBox('f_cautions', 'cautions', '使用注意事項', v.cautions, '一行一條')
         + secBox('f_maintain', 'maintain', '保養維修要點', v.maintain, '一行一條');
}

/** 製造製程說明書的操作步驟明細 */
function stepsHtml() {
    var ro = CUR.can_edit ? '' : ' readonly', dis = CUR.can_edit ? '' : ' disabled';
    var h = '<div class="sec"><h5>操作步驟'
          + '<span class="muted-help">最後一列按 ↓ 自動加一列；沒填東西的末列按 ↑ 自動移除'
          + (CUR.can_edit ? '；<b>按住最左邊的「☰ 項次」上下拖曳可以調整順序</b>' : '') + '</span></h5>'
          + '<table class="grid" id="tblSteps"><thead><tr>'
          + '<th style="width:52px;">項次</th><th style="width:130px;">名稱</th><th style="width:170px;">參考圖示</th>'
          + '<th>操作步驟</th><th style="width:220px;">反應計畫</th><th style="width:200px;">說明</th>'
          + (CUR.can_edit ? '<th style="width:38px;"></th>' : '') + '</tr></thead><tbody data-eg-row-add="stepAdd" data-eg-row-del="stepDel">';
    var rows = CUR.steps.length ? CUR.steps : (CUR.can_edit ? [{}] : []);
    $.each(rows, function (i, s) { h += stepRow(i, s, ro, dis); });
    h += '</tbody></table></div>';
    return h;
}
function stepImgCell(fid) {
    var h = '';
    if (num(fid)) {
        h += '<img class="thumb" src="' + fileUrl(fid) + '&t=' + (new Date()).getTime() + '" data-file="' + num(fid) + '">';
        if (CUR.can_edit) {
            h += '<div style="margin-top:2px;">'
               + '<button class="btn btn-xs btn-warm-o f-rot" data-file="' + num(fid) + '" data-deg="-90" title="左轉">↺</button> '
               + '<button class="btn btn-xs btn-warm-o f-rot" data-file="' + num(fid) + '" data-deg="90" title="右轉">↻</button></div>';
        }
    } else h += '<span class="muted-help">無</span>';
    if (CUR.can_edit) {
        h += '<div style="margin-top:2px;"><button class="btn btn-xs btn-warm-o s-pick">挑圖</button>'
           + (num(fid) ? ' <button class="btn btn-xs s-clr">移除</button>' : '') + '</div>';
    }
    return h;
}
function stepRow(i, s, ro, dis) {
    s = s || {};
    return '<tr data-img="' + num(s.img_file_id) + '" data-id="' + num(s.step_id) + '">'
        + dragCell(i, !!CUR.can_edit)
        + '<td><input class="s-name" value="' + esc(s.step_name || '') + '"' + ro + '></td>'
        + '<td class="c">' + stepImgCell(s.img_file_id) + '</td>'
        + '<td><textarea class="s-text" rows="2"' + ro + '>' + esc(s.step_text || '') + '</textarea></td>'
        + '<td>' + reactCell(s.reaction_plan, reactRo(ro)) + '</td>'
        + '<td><textarea class="s-note" rows="2"' + ro + '>' + esc(s.note || '') + '</textarea></td>'
        + (CUR.can_edit ? '<td class="c"><button class="btn btn-xs s-del"' + dis + '>×</button></td>' : '')
        + '</tr>';
}
/* 共用檔 eg_input_rules.js 的可增列表格會呼叫這兩支（禁止各頁自刻增刪列邏輯）。
   ★ 共用檔是**不帶參數**呼叫的（規則 6：末列按 ↓ 加一列、空的末列按 ↑ 移除）。
     原本寫成 stepAdd($tbody)／stepDel($tr)，共用檔叫下去時參數是 undefined、當場丟例外，
     而共用檔的 callFn() 用 try/catch 把例外吃掉 → 畫面上就是「最後一列按 ↓ 完全沒反應」
     （使用者 2026-09-22 回報）。一律做成「沒給參數就自己找那張表／自己取最後一列」，
     × 按鈕那條路仍然照舊把 $tr 傳進來。 */
function stepAdd($tbody) {
    $tbody = ($tbody && $tbody.length) ? $tbody : $('#tblSteps tbody');
    if (!$tbody.length) return;
    $tbody.append(stepRow($tbody.children('tr').length, {}, '', ''));
    renumber($tbody);
}
function stepDel($tr) {
    var $tb = ($tr && $tr.length) ? $tr.closest('tbody') : $('#tblSteps tbody');
    if (!$tb.length) return;
    if (!$tr || !$tr.length) $tr = $tb.children('tr').last();   // 不帶參數＝移除最後一列
    if ($tb.children('tr').length <= 1) return;
    $tr.remove(); renumber($tb);
}
function renumber($tb) { $tb.children('tr').each(function (i) { $(this).children('td').first().text(i + 1); }); }

/**
 * 明細表格的拖曳排序（唯一實作，操作步驟／檢驗項目／檢驗項目預設值三張表共用）。
 * 使用者 2026-09-22 要求：檢驗項目與預設值都要能拖移調順序。
 *
 * ★ 把手一定要限定在最左邊那一格（`.dragh`），**不可以整列都能拖**：
 *   這幾張表整列都是輸入框，整列可拖等於「在欄位裡按住想反白一段文字」就變成拖列，
 *   使用者連複製一段品質特性都做不到（KPI 不符合標準明細那次踩過同一個坑）。
 * ★ 順序就是 DOM 順序，collectItems()／collectSteps()／tplSave 本來就是照 DOM 逐列讀，
 *   所以拖完只要按原本的「存檔／儲存這一組」就會存下去（後端 seq 也照送出的順序寫）。
 */
function ssSortable(tblSel, after) {
    var tb = document.querySelector(tblSel + ' tbody');
    if (!tb) return;
    if (tb._ssSortable) { try { tb._ssSortable.destroy(); } catch (e) {} tb._ssSortable = null; }
    if (typeof Sortable === 'undefined') return;             // 共用檔沒載到就只是不能拖，其他照常
    if (!tb.querySelector('td.dragh')) return;               // 唯讀（沒有把手）就不啟用
    tb._ssSortable = Sortable.create(tb, {
        animation: 140, draggable: 'tr', handle: 'td.dragh', ghostClass: 'ss-ghost',
        onEnd: function () { renumber($(tb)); if (after) after(); }
    });
}
/** 最左邊那一格＝拖曳把手（唯讀時不給把手）。序號仍由 renumber() 用 .text() 寫，
    所以 ☰ 一律走 CSS 的 ::before，寫進 HTML 會被下一次重新編號洗掉。 */
function dragCell(i, canDrag) {
    return canDrag ? '<td class="c dragh" title="按住這裡上下拖曳可以調整順序">' + (i + 1) + '</td>'
                   : '<td class="c">' + (i + 1) + '</td>';
}
$(document).on('click', '.s-del', function () { stepDel($(this).closest('tr')); });

/* ───────────── 標準檢驗指導書的檢驗項目 ───────────── */

/** 擔當者：只能挑部門，顯示文字由管理員設定（現場講「包裝」，組織上沒有這個部門） */
function ownerSel(val, ro) {
    var h = '<select class="i-own"' + (ro ? ' disabled' : '') + '><option value="">（未指定）</option>';
    $.each(CUR.owner_depts || [], function (i, d) {
        h += '<option value="' + num(d.dept_id) + '"' + (num(d.dept_id) === num(val) ? ' selected' : '') + '>'
           + esc(d.label) + '</option>';
    });
    return h + '</select>';
}
/** 檢驗方法：由管理員挑的幾個量具類型 ＋ 自建項目混合出來的清單 */
function methodSel(val, tt, ro) {
    var h = '<select class="i-mth"' + (ro ? ' disabled' : '') + '><option value="">（未指定）</option>';
    var hit = false;
    $.each(CUR.methods || [], function (i, m) {
        var sel = (String(m.text) === String(val || ''));
        if (sel) hit = true;
        h += '<option value="' + esc(m.text) + '" data-tt="' + num(m.tool_type_id) + '"' + (sel ? ' selected' : '') + '>'
           + esc(m.text) + '</option>';
    });
    // 舊資料寫的方法不在清單裡時仍要看得到（不可以安靜變成空白）
    if (!hit && val) h += '<option value="' + esc(val) + '" data-tt="' + num(tt) + '" selected>' + esc(val) + '（既有）</option>';
    return h + '</select>';
}
function itemsHtml() {
    var ro = CUR.can_edit ? '' : ' readonly';
    var h = '<div class="sec"><h5>檢驗項目'
          + '<span class="muted-help">最後一列按 ↓ 自動加一列；尺寸類填上下限，其餘填品質特性'
          + (CUR.can_edit ? '；<b>按住最左邊的「☰ #」上下拖曳可以調整順序</b>' : '') + '</span>'
          + (CUR.can_edit
              ? '<button class="btn btn-xs btn-warm-o" id="btnApplyTpl" style="margin-left:8px;">代入預設項目</button>'
              : '')
          + (CUR.can_edit && ssIsGsop()
              ? ' <button class="btn btn-xs btn-warm-o" id="btnResetTpl">整段換成製程預設項目</button>'
              : '')
          + '</h5>';
    if (CUR.can_edit) {
        h += '<div class="muted-help" style="margin-bottom:4px;">'
           + '「代入預設項目」會把這個製程設定好的專屬項目與標準項目接在現有內容後面，'
           + '代入之後仍然可以逐列刪掉不要的。</div>';
    }
    // 品質特性給明確寬度：不給的話它是唯一的彈性欄，欄位一多就會被壓成一條（表頭變直書）
    h += '<div class="gridwrap"><table class="grid" id="tblItems" style="min-width:1280px;"><thead><tr>'
          + '<th style="width:46px;">#</th><th style="width:140px;">管理重點</th><th style="width:200px;">品質特性</th>'
          + '<th style="width:74px;">上限</th><th style="width:74px;">下限</th>'
          + '<th style="width:86px;">擔當者</th><th style="width:122px;">檢驗方法</th>'
          + '<th style="width:130px;">檢具編號</th><th style="width:104px;">檢驗頻率</th><th style="width:220px;">反應計畫</th><th>備註</th>'
          + (CUR.can_edit ? '<th style="width:38px;"></th>' : '') + '</tr></thead><tbody data-eg-row-add="itemAdd" data-eg-row-del="itemDel">';
    var rows = CUR.items.length ? CUR.items : (CUR.can_edit ? [{}] : []);
    $.each(rows, function (i, r) { h += itemRow(i, r, ro); });
    h += '</tbody></table></div></div>';
    return h;
}
/* ── 可填空樣板（{} 變數）：與後端 ss_slot_parse()／ss_slot_compose() 完全同一套規則 ──
   「跨珠Ø{}」＝固定前綴「跨珠Ø」＋一個讓現場填的空格；{} 裡面可以寫提示字（只當 placeholder，不會印出來）。 */
function slotParse(pat) {
    var parts = [], hints = [], buf = '';
    for (var i = 0; i < pat.length; i++) {
        var ch = pat.charAt(i);
        if (ch === '{') {
            var end = pat.indexOf('}', i);
            if (end < 0) { buf += ch; continue; }
            parts.push(buf); buf = '';
            hints.push($.trim(pat.substring(i + 1, end)));
            i = end;
        } else buf += ch;
    }
    parts.push(buf);
    return { parts: parts, hints: hints, n: hints.length };
}
function slotHas(pat) { return !!pat && pat.indexOf('{') >= 0 && pat.indexOf('}') >= 0; }
function slotCompose(pat, vals) {
    var p = slotParse(pat), out = '';
    for (var i = 0; i < p.parts.length; i++) {
        out += p.parts[i];
        if (i < p.n) out += $.trim(vals[i] || '');
    }
    return $.trim(out);
}
/** 把「已經填好的完整字串」拆回各空格的值；對不起來回 null（不可以硬拆，會把字切爛） */
function slotExtract(pat, full) {
    var p = slotParse(pat);
    if (!p.n) return [];
    full = full || '';
    var vals = [], pos = 0, head = p.parts[0];
    if (head && full.indexOf(head) !== 0) return null;
    pos = head.length;
    for (var i = 0; i < p.n; i++) {
        var next = p.parts[i + 1] || '';
        if (!next) { vals.push(full.substring(pos)); pos = full.length; continue; }
        var at = full.indexOf(next, pos);
        if (at < 0) return null;
        vals.push(full.substring(pos, at));
        pos = at + next.length;
    }
    return vals;
}
/**
 * 鎖住的欄位（管理重點／品質特性）：固定文字直接印出來、{} 的位置才給一個輸入格。
 * 使用者 2026-09-23：「檢驗項目預設值的管理重點跟品質特性不可修改內容，除非有設定可填空」。
 * 沒有 {} 的就整格唯讀，只看得到不改得動。
 */
function lockedCell(cls, pat, full, ro) {
    var p = slotParse(pat);
    if (!p.n) {
        return '<div class="lk-fix" title="這一欄由檢驗項目預設值決定，不可修改">' + esc(pat) + '</div>'
             + '<input type="hidden" class="' + cls + '-pat" value="' + esc(pat) + '">';
    }
    var vals = slotExtract(pat, full || '');
    if (!vals) vals = [];
    var h = '<div class="lk-row">';
    for (var i = 0; i < p.parts.length; i++) {
        if (p.parts[i] !== '') h += '<span class="lk-fix">' + esc(p.parts[i]) + '</span>';
        if (i < p.n) {
            h += '<input class="' + cls + '-slot lk-slot" value="' + esc(vals[i] || '') + '"'
               + (p.hints[i] ? ' data-eg-hint="' + esc(p.hints[i]) + '"' : '') + ro + '>';
        }
    }
    h += (ro ? '' : '<button class="btn btn-xs btn-warm-o sym-open" title="插入符號（Ø ± 幾何公差…）">Ø±</button>');
    h += '</div><input type="hidden" class="' + cls + '-pat" value="' + esc(pat) + '">';
    return h;
}
/** 檢驗頻率：管理員維護的下拉；清單裡沒有的舊值仍要看得到，另有「其他…」可自行輸入 */
function freqCell(val, ro) {
    var opts = CUR.freq_options || [];
    val = val || '';
    var hit = false;
    var h = '<select class="i-freq-sel"' + (ro ? ' disabled' : '') + '><option value="">（未指定）</option>';
    $.each(opts, function (i, s) {
        if (s === val) hit = true;
        h += '<option value="' + esc(s) + '"' + (s === val ? ' selected' : '') + '>' + esc(s) + '</option>';
    });
    if (val && !hit) h += '<option value="' + esc(val) + '" selected>' + esc(val) + '（既有）</option>';
    h += '<option value="__other">其他（自行輸入）…</option></select>'
       + '<input class="i-freq-txt" value="' + esc(val) + '" style="display:none;margin-top:2px;"' + ro + '>';
    return h;
}
/**
 * 品質特性欄。三種型態：
 *   ① 輸入方式＝齒輪精度等級 → **只能從對照表挑**（使用者 2026-09-23），欄位唯讀＋「挑等級」
 *   ② 鎖定且有 {} 樣板 → 固定文字＋可填空格
 *   ③ 其餘 → 自由文字＋符號鈕
 */
function qCharCell(r, ro) {
    if ((r.input_kind || '') === 'gear_grade') {
        return '<input class="i-q" value="' + esc(r.q_char || '') + '" readonly'
             + ' title="精度等級只能從主檔管理設定的齒輪等級對照表挑，不可手打">'
             + (ro ? '' : '<div style="margin-top:2px;">'
                        + '<button class="btn btn-xs btn-warm-o q-grade">挑等級</button>'
                        + ' <button class="btn btn-xs q-gradeclr" title="清空">清除</button></div>');
    }
    if ((r.input_kind || '') === 'gear_grade_opt') {
        /* 可挑也可打：挑等級填進去，也可以自己打「依圖面」這種圖面上寫的字 */
        return '<input class="i-q" value="' + esc(r.q_char || '') + '"' + ro
             + ' data-eg-hint="可按「挑等級」或自己打，例如 依圖面">'
             + (ro ? '' : '<div style="margin-top:2px;">'
                        + '<button class="btn btn-xs btn-warm-o q-grade">挑等級</button>'
                        + ' <button class="btn btn-xs q-gradeclr" title="清空">清除</button>'
                        + ' <button class="btn btn-xs btn-warm-o sym-open" title="插入符號">Ø±</button></div>');
    }
    if (num(r.lock_q) === 1 && (r.q_pat || '') !== '') return lockedCell('i-q', r.q_pat, r.q_char, ro);
    return '<input class="i-q" value="' + esc(r.q_char || '') + '"' + ro + '>'
         + (ro ? '' : '<button class="btn btn-xs btn-warm-o sym-open" style="margin-top:2px;"'
                    + ' title="插入符號（Ø ± 幾何公差…）">Ø±</button>');
}
/** 反應計畫：常用語下拉（管制計畫「設定」維護的同一份）挑了就帶進文字框，也可以直接自己打 */
function reactCell(val, ro) {
    var h = '';
    if (!ro) {
        h = '<select class="i-react-sel" data-eg-skip><option value="">選常用語…</option>';
        $.each(CUR.reaction_opts || [], function (i, s) { h += '<option value="' + esc(s) + '">' + esc(s) + '</option>'; });
        h += '</select>';
    }
    return h + '<textarea class="i-react" rows="3" maxlength="500" style="width:100%;margin-top:2px;"' + ro + '>'
             + esc(val || '') + '</textarea>';
}
$(document).on('change', '.i-react-sel', function () {
    var v = $(this).val();
    if (v) $(this).siblings('.i-react').val(v);
    $(this).val('');
});
/** 已送簽／核准的版次：管理員只有反應計畫這一欄可以改 */
function reactRo(ro) { return (CUR && num(CUR.can_fill_react)) ? '' : ro; }
$(document).on('click', '#btnReactSave', function () {
    var pick = function (sel) {
        return $(sel).map(function () {
            var $t = $(this);
            return num($t.attr('data-id')) ? { id: num($t.attr('data-id')), reaction_plan: $t.find('.i-react').val() || '' } : null;
        }).get();
    };
    post('react_fill', { ver_id: num(CUR.ver.ver_id),
        items: JSON.stringify(pick('#tblItems > tbody > tr')),
        steps: JSON.stringify(pick('#tblSteps > tbody > tr, #tblSoft > tbody > tr, #tblHard > tbody > tr'))
    }, function (res) {
        ssToast(num(res.changed) ? '已補上 ' + num(res.changed) + ' 筆反應計畫。' : '沒有任何變更。');
        openDoc(num(CUR.ver.ver_id));
    });
});
function itemRow(i, r, ro) {
    r = r || {};
    var dis = ro ? ' disabled' : '';
    var lc = num(r.lock_ctrl) === 1 && (r.ctrl_pat || '') !== '';
    var lq = num(r.lock_q) === 1 && (r.q_pat || '') !== '';
    var toolTxt = r.tool_label || r.tool_no || '';
    return '<tr data-tt="' + num(r.tool_type_id) + '" data-tool="' + num(r.tool_id) + '"'
        + ' data-tpl="' + num(r.tpl_id) + '" data-lc="' + (lc ? 1 : 0) + '" data-lq="' + (lq ? 1 : 0) + '"'
        + ' data-ik="' + esc(r.input_kind || '') + '" data-id="' + num(r.item_id) + '">'
        + dragCell(i, !!CUR.can_edit)
        + '<td>' + (lc ? lockedCell('i-ctrl', r.ctrl_pat, r.ctrl_point, ro)
                       : '<input class="i-ctrl" value="' + esc(r.ctrl_point || '') + '"' + ro + '>') + '</td>'
        + '<td>' + qCharCell(r, ro) + '</td>'
        + '<td><input class="i-up" value="' + esc(r.up_limit || '') + '"' + ro + '></td>'
        + '<td><input class="i-lo" value="' + esc(r.lo_limit || '') + '"' + ro + '></td>'
        + '<td>' + ownerSel(r.owner_dept_id, ro) + '</td>'
        + '<td>' + methodSel(r.method, r.tool_type_id, ro) + '</td>'
        /* 檢具編號**一律不給手打**（使用者 2026-09-23：避免輸入錯誤，請限制使用點選）。
           欄位唯讀、只能按「挑檢具」，沒挑就是 N/A。實際存的是 qc_tool.Tool_id。 */
        + '<td><input class="i-tool" value="' + esc(toolTxt || 'N/A') + '" readonly'
            + ' title="檢具只能從量具主檔挑，不可手打">'
            + (ro ? '' : '<div style="margin-top:2px;"><button class="btn btn-xs btn-warm-o i-pick">挑檢具</button>'
                       + ' <button class="btn btn-xs i-toolclr" title="改成 N/A">清除</button></div>') + '</td>'
        + '<td>' + freqCell(r.freq, ro) + '</td>'
        + '<td>' + reactCell(r.reaction_plan, reactRo(ro)) + '</td>'
        + '<td><input class="i-note" value="' + esc(r.note || '') + '"' + ro + '></td>'
        + (CUR.can_edit ? '<td class="c"><button class="btn btn-xs i-del"' + dis + '>×</button></td>' : '')
        + '</tr>';
}
/* 頻率下拉選「其他」才長出輸入框；選既有選項就直接用那個值 */
$(document).on('change', '.i-freq-sel', function () {
    var $t = $(this), $x = $t.siblings('.i-freq-txt');
    if ($t.val() === '__other') { $x.show().focus(); }
    else { $x.hide().val($t.val()); }
});
$(document).on('click', '.i-toolclr', function () {
    var $tr = $(this).closest('tr');
    $tr.attr('data-tool', 0).find('.i-tool').val('N/A');
});
/* 同 stepAdd／stepDel：共用檔是不帶參數呼叫的，一定要自己找得到那張表（見上方說明） */
function itemAdd($tbody) {
    $tbody = ($tbody && $tbody.length) ? $tbody : $('#tblItems tbody');
    if (!$tbody.length) return;
    $tbody.append(itemRow($tbody.children('tr').length, {}, ''));
    renumber($tbody);
}
function itemDel($tr) {
    var $tb = ($tr && $tr.length) ? $tr.closest('tbody') : $('#tblItems tbody');
    if (!$tb.length) return;
    if (!$tr || !$tr.length) $tr = $tb.children('tr').last();
    if ($tb.children('tr').length <= 1) { $tb.children('tr').first().replaceWith(itemRow(0, {}, '')); return; }
    $tr.remove(); renumber($tb);
}
$(document).on('click', '.i-del', function () { itemDel($(this).closest('tr')); });
/* 檢驗方法選到的如果本身就是一種量具類型，檢具編號的挑選就直接限定在那個類型底下 */
$(document).on('change', '.i-mth', function () {
    var $tr = $(this).closest('tr'), tt = num($(this).find('option:selected').data('tt'));
    if (tt && tt !== num($tr.attr('data-tt')) && toolIsCat($tr)) $tr.find('.i-tool').val('N/A');   // 換了類型，舊大類不算數
    if (!tt && toolIsCat($tr)) return;          // 方法不是量具類型：保留指定的大類
    $tr.attr('data-tt', tt);
});

/** 代入預設項目（接在現有內容後面，不覆蓋使用者已經填好的） */
$(document).on('click', '#btnApplyTpl', function () {
    api('default_items', { process_nos: ssCurProcNos() }, function (res) {
        var rows = res.rows || [];
        if (!rows.length) {
            alert('這個製程還沒有設定預設的檢驗項目。\n\n要設定請到右上角「設定」→「檢驗項目預設值」。');
            return;
        }
        var $tb = $('#tblItems tbody');
        /* 整列都還空白的先拿掉，免得代入後中間夾一列空的。
           **只能看得見的輸入框算數**——鎖定欄位有 .i-ctrl-pat 這種隱藏欄位永遠有值，
           連隱藏欄位一起算的話「空白列」就永遠判不出來。 */
        $tb.children('tr').each(function () {
            var any = false;
            $(this).find('input:not([type=hidden]), textarea').each(function () {
                var v = $.trim($(this).val() || '');
                if (v !== '' && v !== 'N/A') any = true;
            });
            if (!any) $(this).remove();
        });
        $.each(rows, function (i, r) { $tb.append(itemRow($tb.children('tr').length, r, '')); });
        renumber($tb);
    });
});

/** SIP 的圖面與注意事項 */
function sipExtraHtml() {
    var v = CUR.ver;
    var h = drawBoxHtml();
    h += secBox('f_notice', 'notice', '注意事項', v.notice, '一行一條；留空就印設定裡那份固定的注意事項');
    /* 注意事項可以存成範本再點開帶入（使用者 2026-09-23），範本可以綁客戶。
       綁到這份文件客戶的排在最前面並標出來——建立文件時本來就會自動帶第一筆。 */
    if (CUR.can_edit && (CUR.notice_tpls || []).length) {
        var nh = '<div class="muted-help" style="margin:-8px 0 10px;">帶入範本：';
        $.each(CUR.notice_tpls, function (i, t) {
            nh += '<button class="btn btn-xs btn-warm-o nt-go" data-i="' + i + '" style="margin:0 4px 4px 0;">'
                + esc(t.name) + (num(t.for_customer) ? '（本客戶）' : '') + '</button>';
        });
        nh += '　<span>點一下接在現有內容後面；要整段換掉請先清空欄位。</span></div>';
        h += nh;
    }
    return h;
}

/** 圖面那一塊（SIP 與標準作業流程SOP 共用同一份，不要各刻一次） */
function drawBoxHtml() {
    var v = CUR.ver;
    var draw = num(v.draw_file_id);
    var h = '<div class="sec"><h5>圖面'
          + '<span class="muted-help">從這個料號的料號附件挑一個帶入（只建立關聯，不複製檔案）</span></h5>';
    h += draw ? '<img class="thumb" style="max-width:340px;max-height:250px;" src="' + fileUrl(draw)
                + '&t=' + (new Date()).getTime() + '" data-file="' + draw + '">'
              : '<span class="muted-help">尚未帶入圖面</span>';
    if (CUR.can_edit) {
        h += '<div style="margin-top:6px;">';
        if (draw) {
            h += '<button class="btn btn-xs btn-warm-o f-rot" data-file="' + draw + '" data-deg="-90">↺ 左轉</button> '
               + '<button class="btn btn-xs btn-warm-o f-rot" data-file="' + draw + '" data-deg="90">↻ 右轉</button> ';
        }
        h += '<button class="btn btn-xs btn-warm-o" id="btnPickDraw">挑圖面</button>'
           + (draw ? ' <button class="btn btn-xs" id="btnClrDraw">移除圖面</button>' : '')
           + ' <button class="btn btn-xs btn-warm-o" id="btnUpDraw">上傳新圖</button>'
           + '<input type="file" id="fileDraw" accept="image/*,.pdf" style="display:none;">'
           + '<span class="muted-help">　旋轉只會影響這份文件的畫面與列印，不會動到料號附件那張原圖。</span></div>';
    }
    /* 發行日期：**自動由所選圖面的發行章日期帶入，不給手填**（使用者 2026-09-30 指定）。
       取不到就留白並寫清楚為什麼——留白是刻意的，湊一個日期出來比沒有更糟。 */
    if (ssIsGsop()) {
        var iss = CUR.issue || {};
        h += '<div class="frm" style="margin-top:8px;"><label>發行日期</label><div class="wide">'
           + (iss.date ? '<b>' + esc(egFmtDate(iss.date)) + '</b>'
                       : '<span style="color:#B4560A;">（留白）</span>')
           + '<div class="muted-help">'
           + (iss.date ? '自動取自所選圖面的發行章日期，改選別張圖面就會跟著變。'
                       : '取不到發行章日期：' + esc(iss.why || '') + '。'
                         + '請到料號主檔的附件補登該張圖面的發行章日期，或改選已登錄過的圖面；'
                         + '在那之前列印出來的發行日期欄會是「—」。')
           + '</div></div></div>';
    }
    h += '</div>';
    return h;
}
$(document).on('click', '.nt-go', function () {
    var t = (CUR.notice_tpls || [])[num($(this).data('i'))];
    if (!t) return;
    var $x = $('#f_notice');
    var cur = $.trim($x.val() || '');
    $x.val(cur ? (cur + '\n' + t.body) : t.body).trigger('input').focus();
});

/* ── 操作步驟的項次編號一律由系統代入（使用者 2026-09-22：手打最容易跳號或重號） ──
   規則與後端 ss_renumber_lines() 完全相同：認得出來的舊寫法（1. 1、 1) (1) 全形數字…）
   先剝掉再重編成「1.內容」，空行不佔號。前端只是讓人邊打邊看得到，存檔時後端仍會再編一次。 */
function ssRenumber(text) {
    var PAT = /^\(?\s*\d{1,3}\s*[\.、,．)）]\s*/;
    function half(s) { return s.replace(/[０-９]/g, function (c) { return String('０１２３４５６７８９'.indexOf(c)); }); }
    var raw = String(text == null ? '' : text).split(/\r\n|\r|\n/);
    // 這一欄本來有沒有人打編號：有的話，沒編號的那一行是「上一項被折行的下半段」不是新的一項
    var numbered = raw.some(function (l) { return PAT.test(half(String(l).trim())); });
    var out = [], n = 0;
    raw.forEach(function (line) {
        var t = half(String(line).trim());
        if (!t) return;
        if (numbered && !PAT.test(t) && out.length) { out.push(t); return; }
        t = t.replace(PAT, '').trim();
        if (!t) return;
        out.push((++n) + '.' + t);
    });
    return out.join('\n');
}
/** 按 Enter 換行時直接把下一個項次編號打好，游標停在編號後面 */
$(document).on('keydown', '.s-text', function (e) {
    if (e.key !== 'Enter' || e.shiftKey || e.ctrlKey || e.altKey || e.metaKey) return;
    e.preventDefault();
    e.stopPropagation();                 // 共用輸入規則的 Enter＝跳下一欄，這裡要留給換行
    var el = this, v = el.value, p = el.selectionStart;
    var before = v.slice(0, p), after = v.slice(el.selectionEnd);
    // 游標之前有幾個非空行，下一個就是幾號＋1
    var n = before.split(/\r\n|\r|\n/).filter(function (x) { return x.trim() !== ''; }).length;
    var ins = '\n' + (n + 1) + '.';
    el.value = before + ins + after;
    var caret = before.length + ins.length;
    el.selectionStart = el.selectionEnd = caret;
    /* **這裡刻意不 trigger('input')**：全站共用的輸入規則掛了 input 監聽，它一重寫 value，
       游標就被打回開頭（實測 selectionStart 變 0），接著打的字會跑到第一個字前面去。
       這一欄沒有任何東西需要即時重算，不必發這個事件；仍用 setTimeout 再釘一次游標當保險。 */
    setTimeout(function () { try { el.selectionStart = el.selectionEnd = caret; } catch (err) {} }, 0);
});
/* 離開欄位就整欄重編一次：中間插一行、刪一行之後號碼才不會亂
   （這也把「原本已經打好、格式不一致」的內容一併統一，使用者 2026-09-22 要求） */
$(document).on('blur', '.s-text', function () {
    var v = ssRenumber(this.value);
    if (v !== this.value) { this.value = v; $(this).trigger('input'); }
});

/**
 * 內容裡寫到的 AS 文件編號＝自動綁定那份文件（使用者 2026-09-22 指定）。
 * 這裡只負責「看得到綁到了什麼」；**存的是文件 id 不是那串編號**，所以編號日後改了，
 * 畫面與列印都會自動換成新的編號，舊資料不必回頭改。
 */
function asRefHtml() {
    var rs = CUR.as_refs || [];
    var h = '<div class="sec"><h5>內容裡引用的 AS 文件'
          + '<span class="muted-help">內容只要寫到 AS 編號就自動綁定，列印時會印出「現行編號　文件名稱」</span></h5>';
    if (!rs.length) {
        h += '<span class="muted-help">目前內容沒有寫到任何 AS 文件編號。'
           + '（在操作步驟、說明、注意事項…任何一欄打上編號，例如 3-TD-02-02，存檔後就會出現在這裡）</span>';
    } else {
        h += '<div style="display:flex;flex-wrap:wrap;gap:5px;">';
        $.each(rs, function (i, r) {
            h += '<span class="bt bt-ok" style="font-size:12px;">✓ 已綁定　' + esc(r.no) + '　' + esc(r.name)
               + (r.raw !== r.no ? '<span class="muted-help">（原本打的是 ' + esc(r.raw) + '）</span>' : '')
               + '</span>';
        });
        h += '</div>';
    }
    return h + '</div>';
}

/** 簽章格：**簽的順序是製表→審核→核准，排出來由左到右是核准→審核→製表**（職位高的在左，比照紙本） */
function signHtml() {
    var h = '<div class="sec"><h5>簽核'
          + '<span class="muted-help">簽的順序是 製表 → 審核 → 核准（欄位由左到右是核准、審核、製表，與列印版相同）；'
          + '可簽的人限表單日期當時在職、且簽章當天沒請整天假</span></h5>'
          + '<div class="sign-row">';
    $.each(SS_SLOTS_D, function (k, def) {
        var s = CUR.signs[k];
        h += '<div class="sign-box"><div class="t"><b>' + esc(def.label) + '</b></div>';
        if (s && num(s.user_id)) {
            h += '<div class="who">' + esc(s.dept_name || '') + '　' + esc(s.position_name || '') + '<br>'
               + '<b>' + esc(s.user_name || '') + '</b>　' + dispDate(s.sign_date) + '</div>';
            /* 刻意沒有「清除這一格」：只清掉其中一格會讓這一版停在「簽核中、卻一個章都沒有」，
               而重蓋時是以登入者本人的身分蓋，超級管理員這種特殊帳號蓋不上去就整個卡死。
               要重來一律用頁尾的「取消送簽（退回草稿）」整版退回再重送（使用者 2026-09-22 指定）。 */
        } else if (CUR.ver.status === 'draft') {
            h += '<div class="muted-help">送簽後才會出現</div>';
        } else if (CUR.can_sign) {
            h += '<div style="margin-top:4px;"><button class="btn btn-xs btn-warm sg-go" data-slot="' + k + '">蓋這一格</button></div>';
        } else {
            h += '<div class="muted-help">尚未簽核</div>';
        }
        h += '</div>';
    });
    h += '</div></div>';
    return h;
}

/** 版次歷程＝紙本上的修訂履歷（不另外手打，由各版次組出來） */
function versHtml() {
    var isAdmin = !!SS_PERMS.canAdmin;
    var h = '<div class="sec"><h5>版次歷程<span class="muted-help">紙本的「修訂履歷／修改記錄」就是這一份</span></h5>'
          + '<table class="grid"><thead><tr><th style="width:70px;">版次</th><th style="width:110px;">日期</th>'
          + '<th>說明</th><th style="width:90px;">狀態</th><th' + (isAdmin ? ' style="width:190px;"' : ' style="width:80px;"') + '></th></tr></thead><tbody>';
    var vers = CUR.vers || [];
    $.each(vers, function (i, v) {
        var cur = num(v.ver_id) === num(CUR.ver.ver_id);
        var hasPrev = i < vers.length - 1;   // 排序是新→舊，最後一列（最舊）沒有「上一版」可合併
        var ops = cur ? '' : '<button class="btn btn-xs btn-warm-o v-open" data-ver="' + num(v.ver_id) + '">開啟</button>';
        if (isAdmin) {
            if (hasPrev) {
                ops += ' <button class="btn btn-xs v-merge-prev" data-ver="' + num(v.ver_id) + '" data-no="' + esc(v.ver_no) + '"'
                     + ' title="把這一版的內容收進上一版，這一版整筆刪除（給遷移腳本/修正多出來的版次用）">合併進上一版</button>';
            }
            ops += ' <button class="btn btn-xs btn-danger-o v-del" data-ver="' + num(v.ver_id) + '" data-no="' + esc(v.ver_no) + '">刪除</button>';
        }
        h += '<tr' + (cur ? ' style="background:#FFF6E6;"' : '') + '>'
           + '<td class="c">' + esc(v.ver_no) + (cur ? '　<span class="muted-help">目前</span>' : '') + '</td>'
           + '<td class="c">' + dispDate(v.form_date) + '</td>'
           + '<td>' + esc(v.rev_text || v.rev_note || '') + '</td>'
           + '<td class="c"><span class="st st-' + esc(v.status) + '">' + esc(SS_STATUSES[v.status] || v.status) + '</span></td>'
           + '<td class="c">' + ops + '</td>'
           + '</tr>';
    });
    h += '</tbody></table>'
       + (isAdmin ? '<div class="muted-help" style="margin-top:4px;">'
            + '「合併進上一版」：把這一版的內容直接覆蓋進它的上一版（目標版次的狀態／簽核不會變動，視為同一次修改），這一版隨即整筆刪除。'
            + '「刪除」：任何狀態的版次都可以永久刪除，需輸入操作確認密碼；版次號不會自動往前遞補。兩者皆不可復原，請先確認清楚。</div>' : '')
       + '</div>';
    return h;
}

/** 附件（掃描檔與其他檔案） */
function filesHtml() {
    var list = (CUR.files || []).filter(function (f) { return f.usage_kind === 'scan' || f.usage_kind === 'other'; });
    var canAtt = num(CUR.can_attach) === 1;        // 核准之後只有管理員補得了附件
    if (!list.length && !canAtt) return '';
    var h = '<div class="sec"><h5>附件<span class="muted-help">紙本掃描檔、已簽核的紙本</span></h5>';
    if (list.length) {
        h += '<ul style="margin:0 0 6px 18px;font-size:12.5px;">';
        $.each(list, function (i, f) {
            h += '<li><a href="' + fileUrl(f.file_id) + '" target="_blank">' + esc(f.orig_name || f.file_name) + '</a>'
               + ' <a class="muted-help" href="' + fileUrl(f.file_id) + '&dl=1">下載</a>'
               + (canAtt ? ' <button class="btn btn-xs f-del" data-file="' + num(f.file_id) + '">刪除</button>' : '')
               + '</li>';
        });
        h += '</ul>';
    } else h += '<div class="muted-help">沒有附件</div>';
    if (canAtt) {
        h += '<button class="btn btn-xs btn-warm-o" id="btnUpScan">上傳附件</button>'
           + '<input type="file" id="fileScan" style="display:none;" '
           + 'accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv,.zip,image/*">'
           + '<span class="muted-help">　可以放 PDF、Word、Excel、圖片…（不可執行檔）。</span>';
        if (!CUR.can_edit) h += '<div class="muted-help">這一版已經送簽或核准了，這裡只能補附件，內容不可修改。</div>';
    }
    h += '</div>';
    return h;
}

function renderDoc() {
    var d = CUR.doc, v = CUR.ver;
    var tab = (SS_KINDS[CUR.kind] ? SS_KINDS[CUR.kind].tab : 'sop') === 'sip' ? 'SIP' : 'SOP';
    $('#docTitle').text(tab + '　' + (SS_KINDS[CUR.kind] ? SS_KINDS[CUR.kind].label : '') + '　' + (d.title || ''));
    $('#docAsNo').text(CUR.as_no || '');
    $('#docStatus').attr('class', 'st st-' + v.status).text(SS_STATUSES[v.status] || v.status);

    var body = headHtml();
    /* 標準作業流程SOP 走自己那一套（圖面＋軟體步驟＋硬體步驟＋檢驗項目），
       **不可以退回用通用的操作步驟表**——兩段步驟會照 seq 交錯排在一起，分不出哪列屬於哪段
       （使用者 2026-09-30 回報「根本無法填寫，不知道哪邊是哪邊」）。 */
    if (ssIsGsop()) body += gsopHtml() + itemsHtml();
    else if (CUR.kind === 'equip') body += equipHtml();
    else if (CUR.kind === 'process') body += stepsHtml();
    else body += sipExtraHtml() + itemsHtml();
    body += asRefHtml() + signHtml() + versHtml() + filesHtml();
    $('#docBody').html(body);
    /* 明細表格的拖曳排序（唯讀的版次沒有把手，ssSortable 會自己不啟用） */
    ssSortable('#tblSteps');
    ssSortable('#tblSoft');
    ssSortable('#tblHard');
    ssSortable('#tblItems');
    ssGsopItemTweak();      // 標準作業流程SOP：擔當者固定生產、隱藏檢驗頻率欄
    gsGearHintAll();        // 工件規格：算得出來就提示根徑／轉位係數建議值（不自動填）
    gsSpanSyncAll(0);       // 工件規格的跨齒厚／跨銷徑帶到檢驗項目（開啟文件時不覆蓋已經填好的）
    // 表單日期防呆：上限由後端算（依行事曆的工作天），開文件時先畫一次提示
    if (CUR.date_check && CUR.date_check.limit) SS_DATE_LIMIT = CUR.date_check.limit;
    if ($('#fDate').length) ssDateHint($('#fDate'), 'fDateHint');
    DIRTY = false;              // 每次重畫（含存檔後重新開啟）都重新起算
    // 打字挑的那兩欄：先把「目前畫面上的字」記成已挑過的值，否則使用者一動就被判成改過而解除綁定
    ssProcRender('f');
    $('#fCus').data('picked', $('#fCus').val() || '');
    refreshBindTags();

    var foot = '<span class="muted-help">' + (CUR.can_edit ? '草稿可以直接改，改完記得存檔。'
             : (v.status === 'approved' ? '已核准的版次不可修改，要改請建立新版次。' : '目前沒有修改權限。')) + '</span><span class="sp"></span>';
    foot += '<button class="btn btn-sm btn-warm-o" id="btnPrint">列印</button>';
    if (num(CUR.can_fill_react) && $('#docBody .i-react').length) {
        foot += ' <button class="btn btn-sm btn-warm" id="btnReactSave">儲存反應計畫</button>';
    }
    if (CUR.can_edit) {
        foot += ' <button class="btn btn-sm btn-warm-o" id="btnSave">存檔</button>'
              + ' <button class="btn btn-sm btn-warm" id="btnSubmit">送出簽核</button>';
    }
    if (ssCanEditKind()) foot += ' <button class="btn btn-sm btn-warm-o" id="btnNewVer">建立新版次</button>';
    if (num(CUR.can_unsubmit)) {
        foot += ' <button class="btn btn-sm btn-warm-o" id="btnUnsubmit">取消送簽（退回草稿）</button>';
    }
    if (num(CUR.can_delete)) foot += ' <button class="btn btn-sm" id="btnDelDoc">刪除文件</button>';
    foot += ' <button class="btn btn-sm" data-close="maskDoc">關閉</button>';
    $('#docFoot').html(foot);
}
function ssCanEditKind() {
    var tab = SS_KINDS[CUR.kind] ? SS_KINDS[CUR.kind].tab : 'sop';
    return tab === 'sip' ? !!SS_PERMS.canEditSip : !!SS_PERMS.canEditSop;
}

$(document).on('click', '.v-open', function (e) { e.stopPropagation(); openDoc(num($(this).data('ver'))); });
/** 整版退回草稿（管理員限定）＝唯一的重來方式；沒有「只取消其中一格」那種做法 */
$(document).on('click', '#btnUnsubmit', function () {
    var n = 0;
    $.each(SS_SLOTS, function (k) { if (CUR.signs[k] && num(CUR.signs[k].user_id)) n++; });
    if (!confirm('確定把這一版退回「尚未送審」？\n\n'
        + '目前已經蓋好的 ' + n + ' 個簽章（含人工蓋的）會全部清掉，狀態回到草稿。\n'
        + '退回後可以重新編輯，再按「送出簽核」一次重送（管理員可勾「自動簽核」一次蓋滿三格）。')) return;
    post('unsubmit', { ver_id: num(CUR.ver.ver_id) }, function () {
        openDoc(num(CUR.ver.ver_id)); load(true);
    });
});

$(document).on('click', '#btnDelDoc', function () {
    if (!confirm('確定刪除「' + (CUR.doc.title || '') + '」這份文件？\n\n連同它的所有版次都會從清單上移除。')) return;
    post('doc_delete', { doc_id: num(CUR.doc.doc_id) }, function () { closeMask('maskDoc'); load(true); });
});

/**
 * 改綁定對象／適用範圍（管理員限定）。
 * 自動建立的文件可能綁錯，沒有這個就只能刪掉重建（使用者 2026-09-22 要求）。
 * 存檔一樣走 doc_save，所以重複判定與「綁定對象要存在」在後端仍然會再擋一次。
 */
/* 點開即刷新（ai-rules/08 第六節）：按下當下先跟後端要這一版的最新狀態再組跳窗。
   不刷新的話，只要 CUR 因為任何原因是舊的（別的分頁改過、前一份文件的快取…），
   「適用範圍」的選項就會是上一份文件的版面算出來的，看起來就是「下拉內容不正確」。 */
$(document).on('click', '#btnReScope', function () {
    api('detail', { ver_id: num(CUR.ver.ver_id) }, function (res) { CUR = res; rsOpen(); });
});
function rsOpen() {
    var d = CUR.doc;
    // 與新增文件的 syncScope() 同一份來源（SS_KIND_SCOPES）、同一份後備清單——
    // 使用者 2026-09-22 指定這個下拉要跟「新增文件」的適用範圍完全一樣
    var allow = (window.SS_KIND_SCOPES && SS_KIND_SCOPES[CUR.kind]) || ['machine', 'tool', 'general', 'part'];
    var h = '<div class="note-box">改了之後這份文件會重新判定「有沒有跟別份撞到」（同一個對象＋同一個製程只能有一份）。'
          + '版次、內容與簽核紀錄都不會動到。<br>'
          // 把「這個跳窗現在認定的是哪一份文件」直接寫在畫面上：內容萬一不對，一眼就看得出
          // 是認錯文件還是選項算錯，不必再回頭猜（使用者連兩次回報內容不正確）
          + '目前這一份：<b>' + esc(d.title || '') + '</b>　版面 <b>'
          + esc((SS_KINDS[CUR.kind] ? SS_KINDS[CUR.kind].label : CUR.kind) || '') + '</b>　'
          + '目前適用範圍 <b>' + esc(SS_SCOPES[d.scope] || d.scope || '') + '</b>'
          + '<span class="muted-help">（版次 ' + esc(CUR.ver.ver_no || '') + '）</span>'
          + '</div><div class="frm">'
          + '<label>適用範圍</label><div class="wide"><select id="rsScope">';
    $.each(allow, function (i, k) {
        h += '<option value="' + k + '"' + (k === d.scope ? ' selected' : '') + '>' + esc(SS_SCOPES[k]) + '</option>';
    });
    h += '</select></div>'
       + '<label id="rsLab">綁定對象</label><div class="wide">'
       + '<div id="rsPick"></div>'                       // 機台型號／量具：兩層挑選器
       + '<div class="ac-wrap" id="rsPartWrap"><input type="text" id="rsBind" data-eg-hint="打料號從清單挑"></div>'
       + '<input type="hidden" id="rsBindId">'
       + '<div class="muted-help" id="rsHint"></div></div>'
       + '<label id="rsPMLab">機器編號</label><div class="wide">'
       + '<div id="rsMachines" class="pickbox muted-help">先選機台型號（可以多選）。</div>'
       + '<div id="rsPartMachines"></div>'               // 綁料號時的「使用機台」（可複選）
       + '<div class="muted-help" id="rsPMHint"></div></div>'
       + '</div><div class="err" id="rsErr" style="margin-top:6px;"></div>'
       + '<div style="margin-top:8px;"><button class="btn btn-sm btn-warm" id="rsSave">套用</button></div>';
    $('#pickTitle').text('改綁定對象／適用範圍');
    $('#pickBody').html(h);
    openMask('maskPick');
    // 原本就綁好的機台要先記下來再畫，不然改個適用範圍就把已經綁好的機台清掉了
    RSPM0 = $.map(CUR.machines || [], function (m) { return num(m.machine_id); });
    RSPM = RSPM0.slice();
    rsSync();
    if (d.scope === 'part' && RSPM0.length) $('#rsPMHint').text('原本已綁 ' + RSPM0.length + ' 台；可以換分類再加別的。');
}
function rsSync() {
    var k = $('#rsScope').val();
    $('#rsBind').val(''); $('#rsBindId').val('');
    // 綁料號時把「原本已經綁好的機台」帶回來當起點；換成別的適用範圍才真的清空
    RSPM = (k === 'part') ? (RSPM0 || []).slice() : [];
    $('#rsMachines').html('先選機台型號（可以多選）。').addClass('muted-help');
    // 機台型號與量具走兩層挑選器（先點製程／量具種類再點項目）；料號仍然是打字挑（幾千筆，卡片排不下）
    var isPick = (k === 'machine' || k === 'tool');
    $('#rsPick').toggle(isPick);
    $('#rsPartWrap').toggle(k === 'part');
    if (isPick) {
        /* 機台型號可以多選（使用者 2026-09-23），量具仍然只綁一支。
           機台綁的是「型號文字」，量具綁的是 Tool_id——兩種不一樣，不可以都用 value。 */
        var isM = (k === 'machine');
        ssPick({ box: '#rsPick', mode: (isM ? 'model' : 'tool'), multi: isM,
                 sel: isM ? rsCurModels() : [],
                 asof: (CUR.ver && CUR.ver.form_date) || '',
                 onChange: function (l) {
                     if (isM) {
                         var vs = modelsJoin($.map(l, function (x) { return x.value; }));
                         $('#rsBindId').val(vs);
                         $('#rsBind').val(vs);
                         if (vs) rsLoadMachines(vs);
                         else $('#rsMachines').html('先選機台型號（可以多選）。').addClass('muted-help');
                     } else {
                         $('#rsBindId').val(l.length ? num(l[0].id) : '');
                         $('#rsBind').val(l.length ? l[0].no : '');
                     }
                 } });
    } else { $('#rsPick').empty(); }
    // 機台：機器編號跟著型號；料號：可以再挑「用哪幾台機器」（選填、可跨型號累加）
    var showM = (k === 'machine' || k === 'part');
    $('#rsPMLab').toggle(showM).text(k === 'part' ? '使用機台' : '機器編號');
    $('#rsMachines').closest('.wide').toggle(showM);
    $('#rsMachines').toggle(k === 'machine');
    $('#rsPartMachines').toggle(k === 'part');
    if (k === 'part') {
        ssPick({ box: '#rsPartMachines', mode: 'machine', multi: true, sel: RSPM0 || [],
                 onChange: function (l) { RSPM = $.map(l, function (x) { return num(x.id); }); } });
    } else { $('#rsPartMachines').empty(); }
    $('#rsPMHint').text(k === 'part'
        ? '選填：這個料號實際在哪幾台機器上做；不影響重複判定。'
        : '');
    var lab = { machine: '機台型號', tool: '量具', part: '料號', general: '綁定對象' }[k] || '綁定對象';
    $('#rsLab').text(lab);
    // #rsBind 現在只有「料號」在用，所以顯示條件是 part 不是「不是 general」
    // （舊條件會在機台／量具時把料號輸入框一起顯示出來，畫面上就出現一個沒有用的輸入框）
    $('#rsPartWrap').toggle(k === 'part');
    $('#rsHint').text(k === 'machine' ? '打型號、機台名稱或機器編號，從清單挑。'
        : (k === 'tool' ? '打量具編號或種類，從清單挑。'
        : (k === 'part' ? '打料號從清單挑；同一個料號文字可能分屬好幾家客戶。' : '')));
}
var RSPM = [], RSPM0 = [];   // 改綁定跳窗裡「綁料號時要用的機台」（跨型號累加，不能只看畫面上的勾）
$(document).on('change', '#rsScope', rsSync);
/* 一個輸入框要查三種主檔，所以 action 給成函式，依目前選的適用範圍決定要打哪一支 */
/* #rsBind 現在只剩「料號」在用（機台型號與量具都改走兩層挑選器），
   料號有幾千筆、卡片排不下，所以維持打字挑 */
acAttach('#rsBind', {
    hidden: '#rsBindId',
    action: 'search_part',
    row: function (r) { return rsRow(r); },
    pick: function (r) { rsPick(r); }
});
function rsRow(r) {
    var k = $('#rsScope').val();
    if (k === 'machine') return '<span class="hit">' + esc(r.machine_model) + '</span>　' + esc(r.machine || '')
        + '　<span class="muted-help">' + num(r.cnt) + ' 台：' + esc(r.asset_nos || '') + '</span>';
    if (k === 'tool') return '<span class="hit">' + esc(r.tool_no) + '</span>　' + esc(r.tool_type || '');
    return '<span class="hit">' + esc(r.D_Setting_Id) + '</span>　' + esc(r.customer || '')
        + '　<span class="muted-help">#' + num(r.d_id) + '</span>';
}
/** 這份文件目前綁了哪幾個型號（改綁定跳窗開啟時要把它們先勾起來） */
function rsCurModels() {
    var s = (CUR.doc && CUR.doc.machine_model) || '';
    return s ? String(s).split('、').filter(function (x) { return $.trim(x) !== ''; }) : [];
}
/** 選了型號（可多個）就把那些型號的機台全部帶進來，再逐台勾掉不適用的 */
function rsLoadMachines(model) {
    // 帶表單日期：停用的機台在「那一天還沒停用」時照樣要掛得上去（補舊資料用）
    var have = {};
    $.each(CUR.machines || [], function (i, m) { have[num(m.machine_id)] = 1; });
    var first = !$('#rsMachines .rschk').length;    // 第一次載入才照原綁定勾，之後尊重畫面上的勾
    if (!first) $('#rsMachines .rschk').each(function () { have[num($(this).val())] = $(this).is(':checked') ? 1 : 0; });
    api('machines_by_model', { model: model, asof: (CUR.ver && CUR.ver.form_date) || '' }, function (res) {
        var h = '', multi = String(model).indexOf('、') >= 0;
        $.each(res.rows || [], function (i, m) {
            var id = num(m.machine_id);
            var on = first ? (have[id] ? 1 : 1) : (have[id] ? 1 : 0);   // 新帶進來的型號預設全勾
            h += '<label><input type="checkbox" class="rschk" value="' + id + '"' + (on ? ' checked' : '') + '> '
               + '<span class="mno">' + esc(m.asset_no || '(未編號)') + '</span> ' + esc(m.field_no || '')
               + (multi ? ' <span class="muted-help">' + esc(m.machine_model || '') + '</span>' : '')
               + (num(m.off) === 1 ? ' <span class="muted-help">（已停用 ' + esc(dispDate(m.off_date)) + '）</span>' : '')
               + '</label>';
        });
        $('#rsMachines').removeClass('muted-help').html(h || '<span class="muted-help">這些型號沒有在用的機台。</span>');
    });
}
function rsPick(r) {
    var k = $('#rsScope').val();
    if (k === 'machine' || k === 'tool') { return; }   // 這兩種改走兩層挑選器，不再打字挑
    else { $('#rsBind').val(r.D_Setting_Id); $('#rsBindId').val(r.d_id); }
}
$(document).on('click', '#rsSave', function () {
    var k = $('#rsScope').val(), id = $('#rsBindId').val();
    if (k !== 'general' && !id) { $('#rsErr').text('要從清單挑一個綁定對象（打字不選不算）。'); return; }
    var ids = [];
    if (k === 'part') { ids = (RSPM || []).slice(); }
    else $('.rschk:checked').each(function () { ids.push(num($(this).val())); });
    // 與新增文件同一條規則：綁機台型號一定要留下至少一台機器編號，
    // 全部勾掉就會變成「綁著型號、底下一台都沒有」，清單上只會顯示「還有 N 台未納入」
    if (k === 'machine' && !ids.length) { $('#rsErr').text('至少要勾一台機器編號。'); return; }
    post('doc_save', {
        doc_id: num(CUR.doc.doc_id), kind: CUR.kind, scope: k,
        machine_model: k === 'machine' ? id : '',      // 多選型號時是「A、B」，後端會正規化
        form_date: (CUR.ver && CUR.ver.form_date) || '',
        machine_ids: JSON.stringify(ids),
        tool_id: k === 'tool' ? num(id) : 0,
        part_d_id: k === 'part' ? num(id) : 0,
        title: CUR.doc.title, process_nos: ssCurProcNos()
    }, function () { closeMask('maskPick'); openDoc(num(CUR.ver.ver_id)); load(true); });
});

/* 文件內的製程與客戶也可以改（改製程等於換了一份文件的定位，後端會再檢查會不會撞到既有文件） */
/** 目前開著的這份文件綁了哪些製程（已存檔的值） */
function ssCurProcNos() {
    return $.map((CUR && CUR.doc_procs) || [], function (p) { return num(p.process_no); }).join(',');
}
acAttach('#fProc', {
    action: 'search_process',
    row: function (r) {
        return '<span class="hit">' + esc(r.process_name) + '</span>　<span class="muted-help">編號 '
             + num(r.process_no) + '　' + esc(r.process_type || '') + '</span>';
    },
    pick: function (r) { ssProcAdd('f', r.process_no, r.process_name); ssProcAfter('f'); }
});
acAttach('#fCus', {
    action: 'search_customer', hidden: '#fCusId',
    row: function (r) {
        return '<span class="hit">' + esc(r.customer_id) + '</span>　' + esc(r.customer || '');
    },
    pick: function (r) {
        $('#fCus').val(r.customer).data('picked', r.customer);
        $('#fCusId').val(r.customer_id); refreshBindTags();
    }
});

/* ══════════════════════ 存檔 ══════════════════════ */

function collectSteps() {
    var out = [];
    $('#tblSteps tbody tr').each(function () {
        var $t = $(this);
        out.push({ step_name: $t.find('.s-name').val() || '', img_file_id: num($t.data('img')),
                   step_text: $t.find('.s-text').val() || '', note: $t.find('.s-note').val() || '',
                   reaction_plan: $t.find('.i-react').val() || '' });
    });
    return out;
}
function collectItems() {
    var out = [];
    $('#tblItems tbody tr').each(function () {
        var $t = $(this);
        var ik = $t.attr('data-ik') || '';
        // 齒輪等級是從對照表挑進來的完整字串（例「AGMA 11」），不走 {} 樣板那一套
        var lc = num($t.attr('data-lc')) === 1;
        var lq = num($t.attr('data-lq')) === 1 && ik !== 'gear_grade' && ik !== 'gear_grade_opt';
        var ctrlPat = $t.find('.i-ctrl-pat').val() || '', qPat = $t.find('.i-q-pat').val() || '';
        var ctrlSlots = $t.find('.i-ctrl-slot').map(function () { return $(this).val() || ''; }).get();
        var qSlots    = $t.find('.i-q-slot').map(function () { return $(this).val() || ''; }).get();
        // 鎖住的欄位：完整字串由「樣板＋空格」現場組出來（後端會用同一套規則再組一次＝鐵律8）
        var ctrl = lc ? slotCompose(ctrlPat, ctrlSlots) : ($t.find('.i-ctrl').val() || '');
        var q    = lq ? slotCompose(qPat, qSlots)       : ($t.find('.i-q').val() || '');
        // 頻率：選了「其他」才吃輸入框的值
        var $fs = $t.find('.i-freq-sel'), fv = $fs.val() || '';
        if (fv === '__other') fv = $t.find('.i-freq-txt').val() || '';
        out.push({ ctrl_point: ctrl, q_char: q,
                   ctrl_pat: lc ? ctrlPat : '', q_pat: lq ? qPat : '',
                   ctrl_slots: JSON.stringify(ctrlSlots), q_slots: JSON.stringify(qSlots),
                   lock_ctrl: lc ? 1 : 0, lock_q: lq ? 1 : 0, tpl_id: num($t.attr('data-tpl')),
                   input_kind: ik,
                   up_limit: $t.find('.i-up').val() || '', lo_limit: $t.find('.i-lo').val() || '',
                   owner_dept_id: num($t.find('.i-own').val()), method: $t.find('.i-mth').val() || '',
                   tool_type_id: num($t.attr('data-tt')),
                   tool_id: num($t.attr('data-tool')),
                   tool_no: $t.find('.i-tool').val() || '', freq: fv,
                   reaction_plan: $t.find('.i-react').val() || '',
                   note: $t.find('.i-note').val() || '' });
    });
    return out;
}

function saveDoc(cb) {
    if (!CUR || !CUR.can_edit) return;
    // 表單日期超過上限就不要送出去（後端也會再擋一次）
    if ($('#fDate').length && !ssDateHint($('#fDate'), 'fDateHint')) {
        alert('表單日期超過可接受的範圍，請先修正再存檔。');
        $('#fDate').focus(); return;
    }
    var d = CUR.doc;
    if ($('#fProc').length && $('#fProc').val().trim()) {
        alert('製程打了字卻沒有從清單挑，請重新挑一次。'); return;
    }
    // 客戶同理：後端只認客戶編號，只打字不挑會被安靜地丟掉（存完客戶欄變空的還不報錯）
    if ($('#fCus').length && $('#fCus').val().trim() && !($('#fCusId').val() || '').trim()) {
        alert('客戶打了字卻沒有從清單挑，請重新挑一次（只打字不挑，存檔不會存到客戶）。'); return;
    }
    var ids = [];
    $.each(CUR.machines || [], function (i, m) { ids.push(num(m.machine_id)); });
    // 主檔（名稱／製程／客戶／機台）與版次分兩支存：主檔是整份文件共用的，版次才是這一版的內容
    post('doc_save', {
        doc_id: num(d.doc_id), kind: CUR.kind, scope: d.scope,
        machine_model: d.machine_model || '', machine_ids: JSON.stringify(ids),
        part_d_id: num(d.part_d_id),
        process_nos: $('#fProcNo').length ? ($('#fProcNo').val() || '') : ssCurProcNos(),
        customer_id: $('#fCusId').length ? ($('#fCusId').val() || '') : (d.customer_id || ''),
        variant: $('#fVariant').length ? ($('#fVariant').val() || '') : (d.variant || ''),
        // 表單日期一起送：機台與量具「在不在用」以它為準，停用的機台才補得了舊資料
        form_date: $('#fDate').val() || CUR.ver.form_date || '',
        title: $('#fTitle').val()
    }, function () {
        var p = { ver_id: num(CUR.ver.ver_id), ver_no: $('#fVer').val(), form_date: $('#fDate').val(),
                  rev_note: $('#fRev').val(),
                  paper: $('#fPaper').val() || '', orient: $('#fOrient').val() || '' };
        if (CUR.kind === 'equip') {
            $.each(['m_maker', 'm_name', 'm_spec', 'm_range', 'op_method', 'cautions', 'maintain'], function (i, k) {
                p[k] = $('#f_' + k).val() || '';
            });
        } else if (ssIsGsop()) {
            // 兩段步驟各送各的（沒送的那一段後端不會動它）；檢驗項目就是紙本左下那張表
            p.steps_soft = JSON.stringify(collectSoft());
            p.steps_hard = JSON.stringify(collectHard());
            p.items = JSON.stringify(collectItems());
        } else if (CUR.kind === 'process') {
            // 綁機台時畫面上沒有這個欄位，**就不要送**——送空字串會把既有的使用設備洗成空的
            // （ss_ver_save 是用 array_key_exists 判「有沒有送這個欄位」）
            if ($('#f_use_equip').length) p.use_equip = $('#f_use_equip').val() || '';
            // 同理：綁量具時畫面上沒有預計工時，沒送就不要動它
            if ($('#f_est_hours').length) p.est_hours = $('#f_est_hours').val() || '';
            p.steps = JSON.stringify(collectSteps());
        } else {
            p.notice = $('#f_notice').val() || '';
            p.items = JSON.stringify(collectItems());
        }
        post('ver_save', p, function () {
            if (cb) cb(); else { openDoc(num(CUR.ver.ver_id)); load(true); }
        });
    });
}
$(document).on('click', '#btnSave', function () { saveDoc(); });

/* 文件跳窗裡只要動過任何一個欄位就記起來：決定「建立完沒存檔」要不要先問一句再刪 */
$(document).on('input change', '#docBody', function () { DIRTY = true; });
/* 直接關掉整個分頁時也要收乾淨——beforeunload 沒辦法等 AJAX 回來，改用 sendBeacon 送一筆刪除。
   真的填過東西的（DIRTY）先讓瀏覽器問一句，免得辛苦填的內容就這樣不見。 */
$(window).on('beforeunload', function (e) {
    if (FRESH && DIRTY) {
        (e.originalEvent || e).returnValue = '這份文件還沒有存檔，離開就會被刪除。';
        return '這份文件還沒有存檔，離開就會被刪除。';
    }
});
window.addEventListener('pagehide', function () {
    if (!FRESH || !navigator.sendBeacon) return;
    var fd = new FormData();
    fd.append('action', 'doc_delete'); fd.append('csrf', SS_CSRF); fd.append('doc_id', num(FRESH.doc_id));
    try { navigator.sendBeacon(SS_API, fd); } catch (err) {}
    FRESH = null;
});

/* ══════════════════════ 機台：調整機器編號／重新帶入／使用設備 ══════════════════════ */

/** 同型號的機台一次列出來勾（使用者拍板：自動帶全部、可勾掉） */
$(document).on('click', '#btnEditMachines', function () {
    // 帶表單日期：停用的機台在「那一天還沒停用」時照樣要掛得上去
    api('machines_by_model', { model: CUR.doc.machine_model || '',
                               asof: (CUR.ver && CUR.ver.form_date) || '' }, function (res) {
        var have = {};
        $.each(CUR.machines || [], function (i, m) { have[num(m.machine_id)] = 1; });
        var models = String(CUR.doc.machine_model || '').split('、').filter(function (x) { return $.trim(x) !== ''; });
        var multi = models.length > 1;
        var h = '<div class="note-box">這份 SOP 綁的是<b>型號 ' + esc(models.join('、')) + '</b>'
              + (multi ? '（共 ' + models.length + ' 種型號）' : '') + '，'
              + '下面勾的是它涵蓋哪幾台機器。同型號新買的機台不會自動加進來，要自己勾。'
              + '<br>要<b>增減型號</b>請用表頭的「改綁定對象／適用範圍」。</div><div class="pickbox">';
        $.each(res.rows || [], function (i, m) {
            h += '<label><input type="checkbox" class="emchk" value="' + num(m.machine_id) + '"'
               + (have[num(m.machine_id)] ? ' checked' : '') + '> <span class="mno">'
               + esc(m.asset_no || '(未編號)') + '</span> ' + esc(m.field_no || '')
               + (multi ? ' <span class="muted-help">' + esc(m.machine_model || '') + '</span>' : '')
               + (num(m.off) === 1 ? ' <span class="muted-help">（已停用 ' + esc(dispDate(m.off_date)) + '）</span>' : '')
               + '</label>';
        });
        h += '</div><div style="margin-top:8px;"><button class="btn btn-sm btn-warm" id="emSave">套用</button></div>';
        $('#pickTitle').text('調整機器編號');
        $('#pickBody').html(h);
        openMask('maskPick');
    });
});
$(document).on('click', '#emSave', function () {
    var ids = [];
    $('.emchk:checked').each(function () { ids.push(num($(this).val())); });
    if (!ids.length) { alert('至少要勾一台。'); return; }
    post('doc_save', {
        doc_id: num(CUR.doc.doc_id), kind: CUR.kind, scope: CUR.doc.scope,
        machine_model: CUR.doc.machine_model || '', machine_ids: JSON.stringify(ids),
        form_date: (CUR.ver && CUR.ver.form_date) || '',
        title: CUR.doc.title, process_nos: ssCurProcNos(),
        variant: CUR.doc.variant || ''
    }, function () { closeMask('maskPick'); openDoc(num(CUR.ver.ver_id)); load(true); });
});

/** 機台四欄重新照主檔帶一次 */
$(document).on('click', '#btnRefillMachine', function () {
    var mm = CUR.machine_meta || {};
    $('#f_m_maker').val(mm.m_maker || '');
    $('#f_m_name').val(mm.m_name || '');
    $('#f_m_spec').val(mm.m_spec || '');
    $('#f_m_range').val(mm.m_range || '');
    alert('已照機台主檔重新帶入，確認沒問題請按「存檔」。');
});

/** 製造製程說明書的「使用設備」：可複選機器編號（使用者要求） */
/* ── 挑使用設備：① 先點分類 ② 再點設備（比照線上檢驗「選擇本單使用的量具」那一頁的兩層大按鈕）
   分類＝機台依綁定的製程、量具依種類；打字則直接跨分類列出符合的設備。 */
var EQ = { groups: [], sel: {}, order: [], cat: null };

$(document).on('click', '#btnPickEquip', function () {
    EQ = { groups: [], sel: {}, order: [], cat: null };
    // 欄位裡原本就有的字，逐項對回設備清單，已經在裡面的先勾起來（不會一開跳窗就把人填的清掉）
    var had = String($('#f_use_equip').val() || '').split(/[、,，\s]+/).filter(function (x) { return x; });
    $('#pickTitle').text('挑使用設備');
    $('#pickBody').html('<div class="note-box">設備是綁在<b>這一份說明書</b>上（不逐列指定）：先點分類、再點設備。'
        + '一個分類可以連續點好幾項，選完這一類點「← 換一個分類」繼續加。</div>'
        + '<div id="eqPicked"></div>'
        + '<div class="frm" style="margin-bottom:8px;"><label>搜尋</label><div class="wide">'
        + '<input type="text" id="eqKw" data-eg-hint="打分類、型號、機台名稱、機器編號或量具編號"></div></div>'
        + '<div id="eqPane"><span class="muted-help">載入中…</span></div>'
        + '<div style="margin-top:10px;display:flex;gap:8px;align-items:center;">'
        + '<button class="btn btn-sm" id="eqClear">清除全部</button><span style="margin-left:auto;"></span>'
        + '<button class="btn btn-sm btn-warm" id="eqApply">帶入（已選 <b id="eqApplyN">0</b> 項）</button></div>');
    openMask('maskPick');
    api('equip_pick', { kw: '' }, function (res) {
        EQ.groups = res.groups || [];
        $.each(EQ.groups, function (i, g) {
            $.each(g.rows || [], function (j, r) {
                if (had.indexOf(r.value) >= 0 && !EQ.sel[r.value]) {
                    EQ.sel[r.value] = { value: r.value, no: r.no, cat: g.group }; EQ.order.push(r.value);
                }
            });
        });
        eqRender();
    });
});

/** 這一列符不符合關鍵字（多個關鍵字＝每一個都要命中，可以分散在不同欄位） */
function eqHit(r, cat, words) {
    if (!words.length) return true;
    var hay = ((r.no || '') + ' ' + (r.name || '') + ' ' + (r.sub || '') + ' ' + cat).toLowerCase();
    for (var i = 0; i < words.length; i++) if (hay.indexOf(words[i]) < 0) return false;
    return true;
}
function eqRender() {
    var kw = String($('#eqKw').val() || '').trim().toLowerCase();
    var words = kw ? kw.split(/\s+/) : [];
    var h = '';
    if (words.length) {
        // 打字＝跨分類直接列出符合的設備（不必先猜它在哪一類）
        var rows = [];
        $.each(EQ.groups, function (i, g) {
            $.each(g.rows || [], function (j, r) { if (eqHit(r, g.group, words)) rows.push([g, r]); });
        });
        h = '<div class="eq-sub">符合「' + esc(kw) + '」的設備 <b>' + rows.length + '</b> 項'
          + '（清空搜尋可回到分類）</div><div class="eqgrid">';
        $.each(rows, function (i, x) { h += eqItemBtn(x[1], x[0].group); });
        h += '</div>';
        if (!rows.length) h = '<span class="muted-help">查無符合的機台或量具。</span>';
    } else if (EQ.cat === null) {
        h = '<div class="eq-sub">① 先點分類</div><div class="eqgrid">';
        $.each(EQ.groups, function (i, g) {
            if (!g.rows || !g.rows.length) return;
            var n = 0;
            $.each(g.rows, function (j, r) { if (EQ.sel[r.value]) n++; });
            h += '<button class="eq-cat' + (n ? ' has-sel' : '') + '" data-i="' + i + '">'
               + esc(g.group) + '<small>' + (g.kind === 'tool' ? '量具　' : '機台　') + g.rows.length + ' 項'
               + (n ? '　已選 ' + n : '') + '</small></button>';
        });
        h += '</div>';
    } else {
        var g2 = EQ.groups[EQ.cat] || { rows: [] };
        h = '<div class="eq-sub">② 點設備（可以連續點好幾項，再點一次取消）　'
          + '<button class="btn btn-xs btn-warm-o" id="eqBack">← 換一個分類</button></div><div class="eqgrid">';
        $.each(g2.rows || [], function (i, r) { h += eqItemBtn(r, g2.group); });
        h += '</div>';
    }
    $('#eqPane').html(h);
    eqChips();
}
function eqItemBtn(r, cat) {
    var on = !!EQ.sel[r.value];
    return '<button class="eq-no' + (on ? ' on' : '') + '" data-v="' + esc(r.value) + '" data-cat="' + esc(cat) + '"'
         + ' data-no="' + esc(r.no) + '">' + esc(r.no)
         + '<small>' + (on ? '✔ 已選（再點一次取消）' : esc(r.name || r.sub || cat)) + '</small></button>';
}
function eqChips() {
    var h = '';
    $.each(EQ.order, function (i, v) {
        var s = EQ.sel[v]; if (!s) return;
        h += '<span class="eq-chip"><span class="c">' + esc(s.cat) + '</span><span>' + esc(s.no) + '</span>'
           + '<button class="x eq-rm" data-v="' + esc(v) + '" title="移除">×</button></span>';
    });
    $('#eqPicked').html('<b class="muted-help">已選：</b>' + (h || '<span class="eq-none">（尚未選擇）</span>'));
    $('#eqApplyN').text(EQ.order.length);
}
$(document).on('click', '.eq-cat', function () { EQ.cat = num($(this).data('i')); eqRender(); });
$(document).on('click', '#eqBack', function () { EQ.cat = null; eqRender(); });
$(document).on('click', '.eq-no', function () {
    var v = String($(this).data('v'));
    if (EQ.sel[v]) { delete EQ.sel[v]; EQ.order = EQ.order.filter(function (x) { return x !== v; }); }
    else { EQ.sel[v] = { value: v, no: String($(this).data('no')), cat: String($(this).data('cat')) }; EQ.order.push(v); }
    eqRender();
});
$(document).on('click', '.eq-rm', function (e) {
    e.stopPropagation();
    var v = String($(this).data('v'));
    delete EQ.sel[v]; EQ.order = EQ.order.filter(function (x) { return x !== v; });
    eqRender();
});
$(document).on('input', '#eqKw', function () {
    clearTimeout(window._eqT);
    window._eqT = setTimeout(eqRender, 150);    // 全部資料都在前端，篩選不必再打後端
});
$(document).on('click', '#eqClear', function () { EQ.sel = {}; EQ.order = []; eqRender(); });
$(document).on('click', '#eqApply', function () {
    if (!EQ.order.length) { alert('至少要選一項設備。'); return; }
    $('#f_use_equip').val(EQ.order.join('、'));
    closeMask('maskPick');
});

/* ══════════════════════ 檢具編號：先選類型再選編號 ══════════════════════ */

var TOOL_FOR = null;
$(document).on('click', '.i-pick', function () {
    TOOL_FOR = $(this).closest('tr');
    var tt = num(TOOL_FOR.attr('data-tt'));
    $('#pickTitle').text('挑檢具編號');
    openMask('maskPick');
    if (tt) toolNums(tt); else toolTypes();
});
function toolTypes() {
    var h = '<div class="note-box">先選<b>量具類型</b>，再選編號。'
          + '（檢驗方法那一欄如果選的本來就是一種量具，這裡會直接跳到該類型的編號）<br>'
          + '檢具編號<b>只能從這裡挑，不可以手打</b>；沒有適用的檢具就按欄位下面的「清除」，會填成 N/A。</div><div class="tpick">';
    $.each(CUR.tool_types || [], function (i, t) {
        h += '<button class="btn btn-sm btn-warm-o tt-go" data-id="' + num(t.id) + '">' + esc(t.name) + '</button>';
    });
    h += '</div>';
    $('#pickBody').html(h);
}
$(document).on('click', '.tt-go', function () { toolNums(num($(this).data('id'))); });
function toolNums(typeId) {
    /* 一律帶表單日期：停用的量具在「那一天還沒停用」的文件上照樣挑得到（補舊資料用）。
       顯示文字由量測儀器校驗頁的類別設定決定（ai-rules/25），
       所以齒輪檢測機看得到「QC-001 TTi 齒輪量測機」而不是光一個編號。 */
    var asof = $('#fDate').val() || (CUR.ver && CUR.ver.form_date) || '';
    api('tools_by_type', { type_id: typeId, asof: asof }, function (res) {
        var name = '';
        $.each(res.types || CUR.tool_types || [], function (i, t) { if (num(t.id) === typeId) name = t.name; });
        var h = '<div class="note-box"><b>' + esc(name) + '</b>　'
              + '<button class="btn btn-xs btn-warm-o" id="ttBack">← 換一個類型</button></div><div class="tpick">';
        var usable = 0, off = 0;
        $.each(res.rows || [], function (i, t) {
            var ok = num(t.usable) === 1;
            if (ok) usable++;
            if (num(t.disabled) === 1) off++;
            h += '<button class="btn btn-sm ' + (ok ? 'btn-warm-o' : 'btn-warm-o tn-off') + ' tn-go"'
               + ' data-id="' + num(t.id) + '" data-no="' + esc(t.tool_no) + '" data-lab="' + esc(t.label || t.tool_no) + '"'
               + ' data-tt="' + typeId + '"' + (ok ? '' : ' disabled title="這支量具在表單日期之後才停用以外的情況不可選"') + '>'
               + esc(t.label || t.tool_no)
               + (num(t.disabled) === 1 ? ' <span class="muted-help">（' + (ok ? '當時仍在用，' : '') + '已停用 '
                    + esc(dispDate(t.disabled_date)) + '）</span>' : '')
               + '</button>';
        });
        h += '</div>';
        h += '<div style="margin-top:8px;"><button class="btn btn-sm btn-warm tc-go" data-id="' + typeId + '" data-name="' + esc(name) + '">只指定大類「'
           + esc(name) + '」</button> <span class="muted-help">不指定編號，管制計畫可在這個大類內自由選</span></div>';
        if (!(res.rows || []).length) {
            h += '<div class="muted-help" style="margin-top:6px;">這個類型底下一支量具都沒有。'
               + '請先到「量測儀器校驗管理」建立，或按欄位下面的「清除」填成 N/A。</div>';
        } else if (!usable) {
            h += '<div class="muted-help" style="margin-top:6px;color:#A4541A;">'
               + '這個類型底下的 ' + off + ' 支量具在表單日期（' + esc(dispDate(asof) || '未填') + '）都已經停用了。</div>';
        }
        $('#pickBody').html(h);
    });
}
$(document).on('click', '#ttBack', toolTypes);
/* 只指定大類：tool_id=0、檢具欄寫大類名稱 */
$(document).on('click', '.tc-go', function () {
    if (TOOL_FOR) {
        var tt = num($(this).data('id'));
        TOOL_FOR.attr('data-tool', 0).attr('data-tt', tt).attr('data-toolauto', 0);
        TOOL_FOR.find('.i-tool').val(String($(this).data('name')));
        TOOL_FOR.find('.toolhint').remove();
        var $m = TOOL_FOR.find('.i-mth');
        if ($m.length && !$m.val()) $m.val($m.find('option[data-tt="' + tt + '"]').first().val() || '');
    }
    closeMask('maskPick');
});
/** 這一列的檢具是不是「只指定大類」 */
function toolIsCat($tr) {
    if (num($tr.attr('data-tool'))) return false;
    var tt = num($tr.attr('data-tt')), v = $tr.find('.i-tool').val(), hit = false;
    $.each((CUR && CUR.tool_types) || [], function (i, t) { if (num(t.id) === tt && String(t.name) === v) hit = true; });
    return hit;
}
$(document).on('click', '.tn-go', function () {
    if (TOOL_FOR) {
        // 存的是 Tool_id（量具改名不會失聯），畫面上顯示的是設定好的那組欄位
        TOOL_FOR.attr('data-tool', num($(this).data('id')));
        TOOL_FOR.attr('data-tt', num($(this).data('tt')));
        TOOL_FOR.find('.i-tool').val($(this).data('lab') || $(this).data('no'));
    }
    closeMask('maskPick');
});

/* ══════════════════ 精度等級：先選標準（ISO／DIN…）再點數字 ══════════════════
   使用者 2026-09-23：「精度等級可以固定只能選取主檔管理內設定之齒輪等級嗎？
   要跟選擇機台一樣先出現大選項（像是 ISO、DIN…標題），才進去點數字」。
   等級清單**一律即時取自主檔管理的齒輪等級對照表**（dict_gear_quality_ref），
   這裡不另外寫一份（鐵律4：那邊改了這裡才會跟著改）。 */
var GRADE_FOR = null;
$(document).on('click', '.q-grade', function () {
    GRADE_FOR = $(this).closest('tr');
    gradeStds();
    $('#pickTitle').text('挑精度等級');
    openMask('maskPick');
});
$(document).on('click', '.q-gradeclr', function () {
    $(this).closest('tr').find('.i-q').val('');
});
function gradeStds() {
    var g = (CUR.gear_grades || {}), def = g.default || {};
    var h = '<div class="note-box">① 先選<b>標準</b>，再點等級數字。'
          + '等級清單取自<b>主檔管理 →「類別字典設定」→ 齒輪等級</b>的對照表，'
          + '要增減等級請到那裡改，這一頁會跟著變。'
          + (def.std ? '<br>主檔設定的預設等級是 <b>' + esc(def.std) + ' ' + esc(def.grade) + '</b>。' : '')
          + '</div><div class="tpick">';
    $.each(g.stds || [], function (i, s) {
        h += '<button class="btn btn-sm btn-warm-o gs-go" data-i="' + i + '">' + esc(s.std)
           + ' <span class="muted-help">' + (s.grades || []).length + ' 級</span></button>';
    });
    h += '</div>';
    if (!(g.stds || []).length) {
        h += '<div class="muted-help" style="margin-top:6px;">齒輪等級對照表還沒有資料，'
           + '請到主檔管理 →「類別字典設定」→ 齒輪等級 建立。</div>';
    }
    $('#pickBody').html(h);
}
$(document).on('click', '.gs-go', function () {
    var g = (CUR.gear_grades || {}), def = g.default || {};
    var s = (g.stds || [])[num($(this).data('i'))];
    if (!s) return;
    var h = '<div class="note-box">② 點<b>' + esc(s.std) + '</b> 的等級　'
          + '<button class="btn btn-xs btn-warm-o" id="gsBack">← 換一個標準</button></div><div class="tpick">';
    $.each(s.grades || [], function (i, v) {
        var isDef = (String(def.std) === String(s.std) && String(def.grade) === String(v));
        h += '<button class="btn btn-sm btn-warm-o gv-go" data-v="' + esc(s.std + ' ' + v) + '">'
           + esc(v) + (isDef ? ' <span class="muted-help">預設</span>' : '') + '</button>';
    });
    $('#pickBody').html(h + '</div>');
});
$(document).on('click', '#gsBack', gradeStds);
$(document).on('click', '.gv-go', function () {
    if (GRADE_FOR) GRADE_FOR.find('.i-q').val($(this).data('v'));
    closeMask('maskPick');
});

/* ══════════════════════ 符號面板（工程符號＋幾何公差） ══════════════════════
   使用者 2026-09-23：品質特性要能插入批圖編輯器那條工程符號，以及線上檢驗
   「幾何公差與特殊項目設定」裡的符號，兩者重複的只出現一次。
   符號清單由後端合併（ss_symbols()：工程符號 ＋ qc_special_characteristic 主檔）。 */
var SYM_FOR = null;
$(document).on('click', '.sym-open', function () {
    var $tr = $(this).closest('tr');
    // 插到「剛剛在打字的那一格」：同一列裡最後聚焦過的輸入框，沒有就用第一個可填的
    SYM_FOR = $tr.data('lastInput') || $tr.find('.i-q, .i-q-slot, .i-ctrl-slot').filter(':visible').first();
    if (!SYM_FOR || !SYM_FOR.length) return;
    var groups = {};
    $.each(CUR.symbols || [], function (i, s) { (groups[s.group] = groups[s.group] || []).push(s); });
    var h = '<div class="note-box">點一下就插到游標的位置。'
          + '（工程符號與幾何公差合併成一份，重複的只會出現一次）</div>';
    $.each(groups, function (g, list) {
        h += '<div style="margin-bottom:6px;"><div class="muted-help" style="margin-bottom:3px;">' + esc(g) + '</div><div class="tpick">';
        $.each(list, function (i, s) {
            h += '<button class="btn btn-sm btn-warm-o sym-go" data-s="' + esc(s.sym) + '" title="' + esc(s.name) + '">'
               + esc(s.sym) + ' <span class="muted-help">' + esc(s.name) + '</span></button>';
        });
        h += '</div></div>';
    });
    $('#pickTitle').text('插入符號');
    $('#pickBody').html(h);
    openMask('maskPick');
});
/* 記住游標停在哪一格，符號才插得到「剛剛在打的那一欄」 */
$(document).on('focus', '#tblItems input', function () {
    $(this).closest('tr').data('lastInput', $(this));
});
$(document).on('click', '.sym-go', function () {
    var s = $(this).data('s');
    if (SYM_FOR && SYM_FOR.length) {
        var el = SYM_FOR[0], v = el.value || '';
        var a = (el.selectionStart == null) ? v.length : el.selectionStart;
        var b = (el.selectionEnd == null) ? v.length : el.selectionEnd;
        el.value = v.substring(0, a) + s + v.substring(b);
        try { el.selectionStart = el.selectionEnd = a + String(s).length; } catch (e) {}
        $(el).trigger('input');
    }
    closeMask('maskPick');
    if (SYM_FOR && SYM_FOR.length) SYM_FOR.focus();
});

/* ══════════════════════ 圖面／附件 ══════════════════════ */

var PICK_FOR = null;        // 'draw' 或 步驟的 <tr>

function openDrawPick(forWhat) {
    PICK_FOR = forWhat;
    var list = CUR.draw_candidates || [];
    var h = '<div class="note-box">清單就是<b>這個料號的料號附件</b>。挑一個帶入，只建立關聯不會複製檔案；'
          + '料號附件那邊換了圖，這裡也會跟著是新的。帶入之後可以在這一頁轉方向，<b>不會動到原圖</b>。</div>';
    if (!list.length) {
        h += '<div class="muted-help">這個料號目前沒有可帶入的圖檔（只列圖片與 PDF，批圖暫存檔不列）。'
           + '可以改用「上傳新圖」。</div>';
    } else {
        h += '<div style="display:flex;flex-wrap:wrap;gap:8px;">';
        $.each(list, function (i, f) {
            h += '<div style="border:1px solid var(--line);border-radius:6px;padding:6px;width:180px;text-align:center;cursor:pointer;"'
               + ' class="dp-item" data-id="' + num(f.id) + '">'
               + (num(f.is_image) ? '<img src="../../src/store/Part_Attachment_API.php?action=download&id=' + num(f.id)
                                     + '&thumb=1" style="max-width:100%;max-height:96px;">'
                                  : '<div style="padding:24px 0;color:#9A8A7A;"><i class="fa fa-file-pdf-o fa-2x"></i></div>')
               + '<div style="font-size:11.5px;margin-top:4px;word-break:break-all;">' + esc(f.name) + '</div>'
               + '<div class="muted-help" style="font-size:11px;">' + esc((f.tags || []).join('／')) + '　' + dispDate(f.uploaded_on) + '</div>'
               + '</div>';
        });
        h += '</div>';
    }
    $('#pickTitle').text('挑選圖面');
    $('#pickBody').html(h);
    openMask('maskPick');
}
$(document).on('click', '.dp-item', function () {
    var id = num($(this).data('id'));
    post('file_link_part', { doc_id: num(CUR.doc.doc_id), ver_id: num(CUR.ver.ver_id),
                             part_attach_id: id, usage: PICK_FOR === 'draw' ? 'draw' : 'step' },
    function (res) {
        closeMask('maskPick');
        if (PICK_FOR === 'draw') {
            post('ver_save', { ver_id: num(CUR.ver.ver_id), draw_file_id: num(res.file_id) },
                 function () { openDoc(num(CUR.ver.ver_id)); });
        } else if (PICK_FOR && PICK_FOR.length) {
            PICK_FOR.data('img', num(res.file_id));
            PICK_FOR.find('td').eq(2).html(stepImgCell(res.file_id));
        }
    });
});
$(document).on('click', '#btnPickDraw', function () { openDrawPick('draw'); });
$(document).on('click', '.s-pick', function () { openDrawPick($(this).closest('tr')); });
$(document).on('click', '.s-clr', function () {
    var $tr = $(this).closest('tr');
    $tr.data('img', 0);
    $tr.find('td').eq(2).html(stepImgCell(0));
});
$(document).on('click', '#btnClrDraw', function () {
    post('ver_save', { ver_id: num(CUR.ver.ver_id), draw_file_id: 0 }, function () { openDoc(num(CUR.ver.ver_id)); });
});

/**
 * 旋轉：只轉這份文件，不動原檔（使用者拍板）。
 * 轉完只換掉那一張 img 的網址（加時間戳避開瀏覽器快取），不整頁重載。
 */
$(document).on('click', '.f-rot', function (e) {
    e.stopPropagation();
    var fid = num($(this).data('file')), deg = num($(this).data('deg'));
    post('file_rotate', { file_id: fid, deg: deg }, function () {
        $('img[src*="id=' + fid + '"]').each(function () {
            $(this).attr('src', fileUrl(fid) + '&t=' + (new Date()).getTime());
        });
    });
});

/* ══════════════════════ 圖面放大檢視（跳窗） ══════════════════════
 * 使用者 2026-09-22：「點圖面要可以使用跳窗放大顯示，方便看圖填寫相關資料」。
 * 縮圖只有 120×70（SIP 的圖面 340×250），圖面上的尺寸根本看不清楚，等於要另開分頁才讀得到。
 *
 * 三件刻意這樣做的事：
 *  ① 滾輪縮放是**以游標下面那一點為準**放大，不是以圖片中心——看圖填資料時多半是盯著某一個
 *     尺寸標註放大，以中心放大的話那個標註會跑出畫面外，還要再拖回來。
 *  ② 可以「釘在旁邊」：釘住之後遮罩變透明且 pointer-events:none，底下的文件跳窗照樣打得了字，
 *     等於一邊看圖一邊填（這就是使用者說的「方便看圖填寫相關資料」）。標題列可以拖著搬位置。
 *  ③ 圖轉方向的按鈕**刻意不放進來**：那幾顆是真的去轉檔案（file_rotate），跟「只是看大一點」
 *     不是同一件事，混在同一個視窗裡很容易按錯而動到文件內容。
 */
var IMGV = { fid: 0, zoom: 1, fit: true, drag: null, win: null };

function imgViewOpen(fid, label) {
    fid = num(fid);
    if (!fid) return;
    IMGV.fid = fid; IMGV.zoom = 1; IMGV.fit = true;
    $('#imgName').text(label || '');
    $('#imgErr').hide();
    $('#imgBig').show().addClass('fit').css({ width: '', height: '' })
        .off('load.iv error.iv')
        .on('load.iv', function () { $(this).show(); $('#imgErr').hide(); imgViewLabel(); })
        /* 挑到的圖面也可能是 PDF（挑圖面的清單本來就含 PDF），那種 <img> 一定載不出來——
           不處理的話畫面上是一個破圖示，看起來像系統壞掉 */
        .on('error.iv', function () { $(this).hide(); $('#imgErr').show(); })
        .attr('src', fileUrl(fid) + '&t=' + (new Date()).getTime());
    $('#imgOpenNew').attr('href', fileUrl(fid));
    $('#imgBody').scrollTop(0).scrollLeft(0);
    imgViewLabel();
    openMask('maskImg');
}
function imgViewLabel() {
    var $i = $('#imgBig'), nw = $i.length ? ($i[0].naturalWidth || 0) : 0;
    var z = IMGV.fit ? (nw ? ($i.width() / nw) : 1) : IMGV.zoom;
    $('#imgZoom').text(Math.round(z * 100) + '%');
    $('#imgFit').toggleClass('btn-warm', !!IMGV.fit).toggleClass('btn-warm-o', !IMGV.fit);
}
function imgViewApply() {
    var $i = $('#imgBig');
    /* .fit＝交給 CSS 的 max-width/max-height 把整張圖縮進畫面；
       放大模式一定要拿掉它，否則 inline width 會被 max-width:100% 夾住＝按了放大沒反應 */
    if (IMGV.fit) $i.addClass('fit').css({ width: '', height: '' });
    else $i.removeClass('fit').css({ width: Math.round(($i[0].naturalWidth || $i.width()) * IMGV.zoom) + 'px', height: 'auto' });
    imgViewLabel();
}
/** 倍率調整；從「符合視窗」切過來時，以目前看到的大小當起點，才不會一按就跳一大格 */
function imgViewZoom(mul) {
    var $i = $('#imgBig');
    if (IMGV.fit) {
        var nw = $i[0].naturalWidth || 0;
        IMGV.zoom = nw ? ($i.width() / nw) : 1;
        IMGV.fit = false;
    }
    IMGV.zoom = Math.min(8, Math.max(0.1, IMGV.zoom * mul));
    imgViewApply();
}
$(document).on('click', '#imgIn',  function () { imgViewZoom(1.25); });
$(document).on('click', '#imgOut', function () { imgViewZoom(1 / 1.25); });
$(document).on('click', '#img100', function () { IMGV.fit = false; IMGV.zoom = 1; imgViewApply(); });
$(document).on('click', '#imgFit', function () { IMGV.fit = true; imgViewApply(); });
/* load／error **不會往上冒泡**，所以這兩個不可以用 $(document).on(...) 委派
   （委派靠的就是冒泡），一律在 imgViewOpen() 裡直接綁在那張 img 上。 */
/* 滾輪縮放：以游標那一點為準（見上方說明①） */
$(document).on('wheel', '#imgBody', function (e) {
    var ev = e.originalEvent, el = this, im = document.getElementById('imgBig');
    if (!im || !$(im).is(':visible')) return;
    ev.preventDefault();
    var r = im.getBoundingClientRect();
    var px = r.width ? (ev.clientX - r.left) / r.width : .5;
    var py = r.height ? (ev.clientY - r.top) / r.height : .5;
    imgViewZoom(ev.deltaY < 0 ? 1.2 : 1 / 1.2);
    var r2 = im.getBoundingClientRect();
    el.scrollLeft += (r2.left + px * r2.width) - ev.clientX;
    el.scrollTop  += (r2.top  + py * r2.height) - ev.clientY;
});
/* 按住拖曳平移 */
$(document).on('mousedown', '#imgBody', function (e) {
    if (e.which !== 1) return;
    IMGV.drag = { x: e.clientX, y: e.clientY, sl: this.scrollLeft, st: this.scrollTop };
    $(this).addClass('grabbing');
    e.preventDefault();                       // 不讓瀏覽器把圖當成可以拖放的檔案
});
/* 釘在旁邊：遮罩讓路，底下的文件跳窗照樣可以打字（見上方說明②） */
$(document).on('click', '#imgPin', function () {
    var $m = $('#maskImg'), on = !$m.hasClass('pin'), $w = $m.find('.ss-modal');
    if (on) {
        $m.addClass('pin');
        /* 「釘在旁邊」就要真的靠到旁邊去：留在原本置中的位置等於還是壓在表單上面，
           使用者得先拖開才填得了字（測試實際量到它蓋住第一列的管理重點欄）。
           一律貼右緣，再自己拖到順手的位置。 */
        $w.css({ left: Math.max(8, $(window).width() - $w.outerWidth() - 18), top: 74 });
    } else {
        $m.removeClass('pin');
        $w.css({ left: '', top: '' });
    }
    $(this).text(on ? '取消釘選' : '釘在旁邊').attr('title',
        on ? '回到一般跳窗（會蓋住下面的表單）' : '把這張圖縮到旁邊，一邊看圖一邊填表');
    imgViewApply();
});
/* 釘住時可以拖著標題列搬位置 */
$(document).on('mousedown', '#imgHead', function (e) {
    if (!$('#maskImg').hasClass('pin')) return;
    if ($(e.target).closest('button,a,input,select').length) return;
    var $w = $('#maskImg .ss-modal'), o = $w.offset();
    IMGV.win = { x: e.clientX, y: e.clientY,
                 l: o.left - $(window).scrollLeft(), t: o.top - $(window).scrollTop() };
    e.preventDefault();
});
$(document).on('mousemove', function (e) {
    if (IMGV.drag) {
        var el = document.getElementById('imgBody');
        if (el) { el.scrollLeft = IMGV.drag.sl - (e.clientX - IMGV.drag.x);
                  el.scrollTop  = IMGV.drag.st - (e.clientY - IMGV.drag.y); }
    }
    if (IMGV.win) {
        var $w = $('#maskImg .ss-modal');
        $w.css({ left: Math.max(0, IMGV.win.l + (e.clientX - IMGV.win.x)),
                 top:  Math.max(0, IMGV.win.t + (e.clientY - IMGV.win.y)) });
    }
});
$(document).on('mouseup', function () {
    if (IMGV.drag) { IMGV.drag = null; $('#imgBody').removeClass('grabbing'); }
    IMGV.win = null;
});
/* 點縮圖就放大：SIP 的圖面、操作步驟的參考圖示、各段落的附件圖都算 */
$(document).on('click', '.thumb', function (e) {
    e.stopPropagation();
    var $t = $(this), lab = '圖面';
    var $tr = $t.closest('#tblSteps tbody tr');
    if ($tr.length) lab = '參考圖示　第 ' + ($tr.index() + 1) + ' 項';
    imgViewOpen($t.data('file'), lab);
});
$(document).on('click', '.secfile img', function (e) {
    e.stopPropagation();
    var $b = $(this).closest('.secfile');
    imgViewOpen($b.data('file'), $b.find('.nm').text());
});

/* 上傳：依記憶 file_upload_change_event 三鐵則——送出時直讀 input.files，不倚賴 change 事件被觸發 */
function doUpload(inputEl, usage, secKey, after) {
    var el = inputEl;
    if (!el || !el.files || !el.files.length) return;
    var fd = new FormData();
    fd.append('action', 'file_upload'); fd.append('csrf', SS_CSRF);
    fd.append('doc_id', num(CUR.doc.doc_id)); fd.append('ver_id', num(CUR.ver.ver_id));
    fd.append('usage', usage);
    if (secKey) fd.append('sec_key', secKey);
    fd.append('file', el.files[0]);
    $.ajax({ url: SS_API, type: 'POST', data: fd, processData: false, contentType: false, dataType: 'json' })
        .done(function (res) {
            el.value = '';
            if (!res || !res.success) { alert((res && res.message) || '上傳失敗'); return; }
            if (after) after(res); else openDoc(num(CUR.ver.ver_id));
        })
        .fail(function (x) { alert('上傳失敗（' + x.status + '）'); });
}
$(document).on('click', '#btnUpDraw', function () { $('#fileDraw').trigger('click'); });
$(document).on('change', '#fileDraw', function () {
    doUpload(this, 'draw', '', function (res) {
        post('ver_save', { ver_id: num(CUR.ver.ver_id), draw_file_id: num(res.file_id) },
             function () { openDoc(num(CUR.ver.ver_id)); });
    });
});
$(document).on('click', '#btnUpScan', function () { $('#fileScan').trigger('click'); });
$(document).on('change', '#fileScan', function () { doUpload(this, 'scan', ''); });
$(document).on('click', '.f-del', function () {
    if (!confirm('確定刪除這個附件？')) return;
    post('file_delete', { file_id: num($(this).data('file')) }, function () { openDoc(num(CUR.ver.ver_id)); });
});

/* 段落附件：上傳後**只重畫那一段**的縮圖列（使用者要求 AJAX 更新，不要整頁跳掉） */
$(document).on('click', '.sec-up', function () {
    var key = $(this).data('sec');
    var $f = $('<input type="file" accept="image/*,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv" '
             + 'style="display:none;">').appendTo('body');
    $f.on('change', function () {
        var el = this;
        doUpload(el, 'sec', key, function () {
            api('detail', { ver_id: num(CUR.ver.ver_id) }, function (res) {
                CUR = res;
                $('.secwrap[data-sec="' + key + '"]').html(secFilesHtml(key));
                $f.remove();
            });
        });
    });
    $f.trigger('click');
});
$(document).on('click', '.sf-del', function () {
    if (!confirm('確定刪除這張圖？')) return;
    var key = $(this).closest('.secwrap').data('sec');
    post('file_delete', { file_id: num($(this).data('file')) }, function () {
        api('detail', { ver_id: num(CUR.ver.ver_id) }, function (res) {
            CUR = res;
            $('.secwrap[data-sec="' + key + '"]').html(secFilesHtml(key));
        });
    });
});

/* ══════════════════════ 送簽與簽核 ══════════════════════ */

/* 送簽視窗的人員名單與自動簽核的解析結果（一律跟著「簽章日期」重抓，見 ai-rules/22） */
var SB = { people: [], resolve: {}, auto: 0 };

/** 重畫三個人員下拉：勾了自動簽核就把解析到的人先填好，管理員仍可改成別人 */
function sbRenderPeople(keepPick) {
    if (!SS_PERMS.canAdmin) return;
    var auto = $('#sbAuto').is(':checked');
    $.each([['sbMaker', 'maker'], ['sbReview', 'review'], ['sbApprove', 'approve']], function (i, x) {
        var id = x[0], slot = x[1], $s = $('#' + id);
        var cur = keepPick ? num($s.val()) : 0;
        // 這個人在新的日期還在不在名單裡？不在就不要留著（那一天他還沒到職或已離職）
        var ok = false;
        $.each(SB.people, function (j, p) { if (num(p.id) === cur && !num(p.blocked)) ok = true; });
        var want = ok ? cur : 0;
        if (!want) {
            if (slot === 'maker') want = num(SS_PERMS.uid);      // 送出的人就是製表
            else if (auto) want = num((SB.resolve[slot] || {}).id);
        }
        // 解析到的人剛好那天請整天假就不要硬填（畫面上他是不可選的）
        var fine = false;
        $.each(SB.people, function (j, p) { if (num(p.id) === want && !num(p.blocked)) fine = true; });
        // 只換選項、不換 select 本身——換掉的話打字篩選框會留在原地指著一個已經不存在的下拉
        $s.html(peopleOpts(SB.people, fine ? want : 0)).val(fine && want ? String(want) : '');
        if (slot !== 'maker') {
            // 說明一律講「設定解析到誰、能不能用」，跟現在下拉選了誰分開講，不然管理員改過人之後會看不懂
            var r = SB.resolve[slot] || {}, inList = false, blocked = false;
            $.each(SB.people, function (j, p) {
                if (num(p.id) !== num(r.id)) return;
                inList = true; if (num(p.blocked)) blocked = true;
            });
            var msg;
            if (!auto) {
                msg = '沒有勾自動簽核就留白，之後由本人一格一格蓋。';
            } else if (!num(r.id)) {
                msg = '<span style="color:#9C3312;">' + esc(r.why || '設定裡沒有解析到人') + '，請自己挑一位。</span>';
            } else if (!inList) {
                // 設定解析到的人在這個日期還沒到職（或已離職）＝不可以把他的章蓋在這一版上（ai-rules/22）
                msg = '<span style="color:#9C3312;">設定解析到 <b>' + esc(r.name || ('#' + num(r.id)))
                    + '</b>，但他在這個簽章日期<b>還不在職（或已離職）</b>，不能蓋在這一版上，請自己挑一位。</span>';
            } else if (blocked) {
                msg = '<span style="color:#9C3312;">設定解析到 <b>' + esc(r.name || '')
                    + '</b>，但他那天請整天假不可簽，請自己挑一位。</span>';
            } else {
                msg = '依設定解析到：<b>' + esc(r.name || '') + '</b>（' + esc(r.why || '') + '）　可以直接改成別人。';
            }
            $('#sbWhy_' + slot).html(msg);
        }
    });
}

/** 向後端要「這個日期當時」的人員名單與解析結果，回來再重畫 */
function sbLoad(signDate, keepPick, cb) {
    api('signer_candidates', { form_date: $('#fDate').val() || CUR.ver.form_date,
                               sign_date: signDate || '', kind: CUR.kind }, function (res) {
        SB.people  = res.rows || [];
        SB.resolve = res.resolve || {};
        SB.auto    = num(res.auto_on);
        sbRenderPeople(keepPick);
        if (cb) cb();
    });
}

$(document).on('click', '#btnSubmit', function () {
    saveDoc(function () {
        var d0 = $('#fDate').val() || CUR.ver.form_date || SS_TODAY;
        api('signer_candidates', { form_date: d0, sign_date: d0, kind: CUR.kind }, function (res) {
            SB.people = res.rows || []; SB.resolve = res.resolve || {}; SB.auto = num(res.auto_on);
            var h = '<div class="note-box">送出後「製表」那一格立刻成立，業務日期＝表單日期。'
                  + '可以簽的人限<b>表單日期當時在職</b>（當時在職、現在已離職的人也挑得到），'
                  + '且<b>簽章當天沒有請整天假</b>——請假的人仍然列出來，但會標明假別並不可選。'
                  + '<b>改簽章日期會整份重抓</b>，因為那一天的部門職稱與請假都不一樣。</div><div class="frm">';
            h += '<label>簽章日期</label><div class="wide"><input type="date" id="sbDate" value="'
               + esc(d0) + '"' + (SS_PERMS.canAdmin ? '' : ' readonly') + '></div>';
            if (SS_PERMS.canAdmin) {
                h += '<label>自動簽核</label><div class="wide"><label style="font-weight:normal;text-align:left;">'
                   + '<input type="checkbox" id="sbAuto"' + (SB.auto ? ' checked' : '')
                   + '> 送出當下把審核與核准一起蓋好（時間會錯開且不跨日）</label>'
                   + '<div class="muted-help">預設跟著「設定」裡這個版面的自動簽核開關；'
                   + '勾起來會自動帶出依設定解析到的人，<b>要換人直接改下面的下拉就好</b>。</div></div>'
                   + '<label>製表（填表人）</label><div class="wide">' + peopleSel('sbMaker', SB.people, 0) + '</div>'
                   + '<label>審核</label><div class="wide">' + peopleSel('sbReview', SB.people, 0)
                   + '<div class="muted-help" id="sbWhy_review"></div></div>'
                   + '<label>核准</label><div class="wide">' + peopleSel('sbApprove', SB.people, 0)
                   + '<div class="muted-help" id="sbWhy_approve"></div></div>';
            } else {
                h += '<label>製表</label><div class="wide"><input value="' + esc(SS_PERMS.name) + '" readonly></div>';
            }
            h += '</div>';
            $('#submitBody').html(h);
            $('#maskSubmit .m-head').contents().first().replaceWith('送出簽核');
            $('#sbGo').show();
            openMask('maskSubmit');
            sbRenderPeople(false);
        });
    });
});
/* 改日期＝那一天的在職者、職稱與請假全都不一樣，一定要整份重抓（ai-rules/22） */
$(document).on('change', '#sbDate', function () { sbLoad($(this).val(), true); });
/* 勾／取消自動簽核：勾起來就把解析到的人填進去，取消不動已經挑好的人 */
$(document).on('change', '#sbAuto', function () { sbRenderPeople(true); });
/** 人員下拉的選項（請假者仍然列出來，只是標明假別並不可選——不是安靜地消失） */
function peopleOpts(people, sel) {
    var h = '<option value="">（不指定）</option>';
    $.each(people || [], function (i, p) {
        h += '<option value="' + num(p.id) + '"' + (num(p.id) === num(sel) ? ' selected' : '')
           + (num(p.blocked) ? ' disabled' : '') + '>'
           + esc(p.dept) + '　' + esc(p.position) + '　' + esc(p.name)
           + (num(p.blocked) ? '（' + esc(p.block_why) + '，不可簽）' : '')
           + (num(p.is_former) ? '（當時在職・現已離職）' : '') + '</option>';
    });
    return h;
}
function peopleSel(id, people, sel) {
    return '<select id="' + id + '" data-eg-filter="輸入姓名或部門篩選…">' + peopleOpts(people, sel) + '</select>';
}
$('#sbGo').on('click', function () {
    var p = { ver_id: num(CUR.ver.ver_id), sign_date: $('#sbDate').val() || '' };
    if (SS_PERMS.canAdmin) {
        p.maker_id = num($('#sbMaker').val());
        p.review_id = num($('#sbReview').val());
        p.approve_id = num($('#sbApprove').val());
        p.auto = $('#sbAuto').is(':checked') ? 1 : 0;
    }
    post('submit', p, function (res) {
        closeMask('maskSubmit');
        openDoc(num(CUR.ver.ver_id));
        load(true);
    });
});

$(document).on('click', '.sg-go', function () {
    var slot = $(this).data('slot');
    // 點開即刷新：按下當下先跟後端要最新狀態，不一致就擋下並重畫
    api('detail', { ver_id: num(CUR.ver.ver_id) }, function (res) {
        if (res.next_slot && res.next_slot !== slot) {
            CUR = res; renderDoc();
            alert('這一格的狀態已經變了（目前輪到「' + (SS_SLOTS[res.next_slot] ? SS_SLOTS[res.next_slot].label : res.next_slot) + '」），畫面已更新。');
            return;
        }
        post('sign', { ver_id: num(CUR.ver.ver_id), slot: slot, sign_date: '' }, function () {
            openDoc(num(CUR.ver.ver_id)); load();
        });
    });
});
$(document).on('click', '#btnNewVer', function () {
    var v = prompt('新版次的版次號（留空＝自動遞增）', '');
    if (v === null) return;
    post('ver_new', { from_ver_id: num(CUR.ver.ver_id), ver_no: v || '', form_date: SS_TODAY, rev_note: '' },
         function (res) {
             if (res.merged) alert('日期跟目前這一版相同，認定為同一次修改：已直接重新打開這一版繼續編輯，不會新增版次列。');
             openDoc(num(res.ver_id)); load(true);
         });
});

/** 管理員：把這一版合併進上一版（整筆收回去），給遷移腳本/手動修正多出一筆不想要的版次用 */
$(document).on('click', '.v-merge-prev', function () {
    var verId = num($(this).data('ver')), no = $(this).data('no');
    if (!confirm('確定把「版次 ' + no + '」的內容合併進它的上一版？\n\n'
        + '這一版的內容會直接覆蓋進上一版（上一版的狀態／簽核不會變動），\n'
        + '合併完「版次 ' + no + '」就整筆刪除，無法復原。')) return;
    post('ver_merge_prev', { ver_id: verId }, function (res) {
        // 合併掉的正是目前打開看的那一版才需要換頁，合併別筆只要重畫版次歷程就好
        openDoc(verId === num(CUR.ver.ver_id) ? num(res.target_ver_id) : num(CUR.ver.ver_id));
        load(true);
    });
});

/** 管理員：永久刪除一筆版次（任何狀態都可以），需輸入操作確認密碼 */
$(document).on('click', '.v-del', function () {
    var verId = num($(this).data('ver')), no = $(this).data('no');
    $('#pickTitle').text('刪除版次');
    $('#pickBody').html(
        '<div class="note-box" style="color:#A5301E;">'
        + '確定要<b>永久刪除「版次 ' + esc(no) + '」</b>嗎？連同它的檢驗項目／簽章／附件一併刪除，無法復原。<br>'
        + '版次號不會自動往前遞補，刪除後版次歷程上原本的號碼會留一個缺口。</div>'
        + '<div style="margin-top:10px;"><label>操作確認密碼</label>'
        + '<input type="password" id="vDelPw" class="form-control input-sm" autocomplete="off" placeholder="請輸入您的操作確認密碼" style="max-width:260px;"></div>'
        + '<div class="text-muted" style="font-size:11px;margin-top:4px;">與登入密碼不同；未設定過請到「修改個人密碼」頁設定。連續錯誤 3 次會鎖定 7 天。</div>'
        + '<div id="vDelMsg" class="text-danger" style="font-size:12px;margin-top:6px;"></div>'
        + '<div style="margin-top:8px;"><button class="btn btn-sm btn-danger-o" id="vDelOk" data-ver="' + verId + '">確定刪除</button></div>'
    );
    openMask('maskPick');
    setTimeout(function () { $('#vDelPw').focus(); }, 50);
});
$(document).on('click', '#vDelOk', function () {
    var verId = num($(this).data('ver')), pw = $('#vDelPw').val() || '';
    if (!pw) { $('#vDelMsg').text('請輸入操作確認密碼'); return; }
    post('ver_delete', { ver_id: verId, password: pw }, function (res) {
        closeMask('maskPick');
        load(true);
        // 刪掉的正是目前打開看的那一版才需要換頁，刪別筆只要重畫版次歷程就好
        if (verId === num(CUR.ver.ver_id)) openDoc(num(res.cur_ver_id));
        else openDoc(num(CUR.ver.ver_id));
    });
});

/* ══════════════════════ 列印 ══════════════════════ */

function doPrint(verId) {
    // 一定要由使用者點擊直接開視窗，不然會被彈出視窗封鎖擋掉而「按了完全沒反應」
    window.open('sop_sip_print.php?ver_id=' + num(verId), '_blank');
}
$(document).on('click', '#btnPrint', function () { doPrint(num(CUR.ver.ver_id)); });

/* ══════════════════════ 設定 ══════════════════════ */

var SET = null;

$('#btnSetting').on('click', function () {
    api('settings_get', {}, function (res) {
        SET = res;
        var h = '<div class="ss-tabs" style="margin-bottom:8px;">'
              + '<div class="ss-tab on" data-set="base">簽核與圖章</div>'
              + '<div class="ss-tab" data-set="owner">擔當者與檢驗方法</div>'
              + '<div class="ss-tab" data-set="tpl">檢驗項目預設值</div>'
              + '<div class="ss-tab" data-set="msop">機種步驟範本</div>'
              + '<div class="ss-tab" data-set="kvopt">參數選單</div>'
              + '<div class="ss-tab" data-set="list">頻率／型式／注意事項</div></div>'
              + '<div id="setPane"></div>';
        $('#setBody').html(h);
        setPane('base');
        openMask('maskSet');
    });
});
$(document).on('click', '.ss-tab[data-set]', function () {
    var $tab = $(this), which = $tab.data('set');
    tplGuardLeave(function () {
        $('.ss-tab[data-set]').removeClass('on'); $tab.addClass('on');
        setPane(which);
    });
});

function setPane(which) {
    if (which === 'base') return setPaneBase();
    if (which === 'owner') return setPaneOwner();
    if (which === 'list') return setPaneList();
    if (which === 'msop') return setPaneMsop('');
    if (which === 'kvopt') return setPaneKvOpt(KVOPT.model || '');
    return setPaneTpl(0);
}

/**
 * 頻率／型式／注意事項範本（使用者 2026-09-23 交辦的三件設定）。
 * 三樣都是「現場一直在用、但寫法會變」的清單，所以一律由管理員維護，程式裡不寫死。
 */
function setPaneList() {
    var res = SET;
    var h = '<div class="note-box">這三樣都是給現場「點選」用的清單，'
          + '<b>仍然可以自行輸入</b>——現場一定會有還沒登記的寫法，只給固定選項會變成填不下去。</div>';

    h += '<div class="sec"><h5>檢驗頻率的下拉選項'
       + '<span class="muted-help">一行一個；檢驗項目那一欄會依這份清單長出下拉</span></h5>'
       + '<textarea id="stFreq" style="width:100%;min-height:110px;border:1px solid var(--line);border-radius:4px;'
       + 'padding:5px 7px;font-size:13px;line-height:1.7;">'
       + esc((res.freq_options || []).join('\n')) + '</textarea></div>';

    h += '<div class="sec"><h5>型式'
       + '<span class="muted-help">同一個料號（或機台型號／量具）＋製程＋機台＋客戶底下可以分幾種型式</span></h5>'
       + '<div class="frm" style="margin-bottom:6px;"><label>型式上限</label><div class="wide">'
       + '<input type="number" id="stVarMax" min="1" max="20" value="' + num(res.variant_max || 3) + '" '
       + 'style="width:80px;"> 種'
       + '<div class="muted-help">超過這個數量就不給再建（含「未分型式」那一種）。1~20。</div></div></div>'
       + '<div class="muted-help" style="margin-bottom:3px;">建議選項（一行一個，仍然可以自己打）：</div>'
       + '<textarea id="stVariant" style="width:100%;min-height:90px;border:1px solid var(--line);border-radius:4px;'
       + 'padding:5px 7px;font-size:13px;line-height:1.7;">'
       + esc((res.variant_options || []).join('\n')) + '</textarea></div>';

    h += '<div class="sec"><h5>注意事項範本'
       + '<span class="muted-help">可以綁客戶；綁了客戶的範本在該客戶的文件上會自動帶入，'
       + '其餘的一律列在「帶入範本」讓人點</span>'
       + ' <button class="btn btn-xs btn-warm-o" id="ntAdd" style="margin-left:8px;">新增一筆</button></h5>'
       + '<div id="ntBox"></div></div>';
    $('#setPane').html(h);
    NTROWS = (res.notice_tpls || []).slice();
    ntRender();
}
var NTROWS = [];
function ntRender() {
    var h = '';
    if (!NTROWS.length) h = '<div class="muted-help">還沒有任何範本。按上面的「新增一筆」開始。</div>';
    $.each(NTROWS, function (i, t) {
        h += '<div class="nt-row" data-i="' + i + '" style="border:1px solid var(--line);border-radius:4px;'
           + 'padding:6px 8px;margin-bottom:6px;">'
           + '<div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">'
           + '<input class="nt-name" value="' + esc(t.name || '') + '" data-eg-hint="範本名稱，例如 熱處理件" style="width:180px;">'
           + '<span class="ac-wrap" style="position:relative;"><input class="nt-cus" value="'
           + esc(t.customer_name || '') + '" data-eg-hint="綁客戶（留空＝通用）" style="width:190px;"></span>'
           + '<input type="hidden" class="nt-cusid" value="' + esc(t.customer_id || '') + '">'
           + '<button class="btn btn-xs nt-cusclr">清除客戶</button>'
           + '<span class="sp" style="flex:1;"></span>'
           + '<button class="btn btn-xs nt-rm">刪除</button></div>'
           + '<textarea class="nt-body" style="width:100%;min-height:70px;margin-top:5px;border:1px solid var(--line);'
           + 'border-radius:4px;padding:5px 7px;font-size:12.5px;line-height:1.7;">' + esc(t.body || '') + '</textarea>'
           + '</div>';
    });
    $('#ntBox').html(h);
}
/* 客戶欄的自動完成**只掛一次**（事件委派到 document），每一列各自找自己的隱藏欄位。
   放在 ntRender() 裡逐列掛的話，每重畫一次就多一組 handler，打一個字會送好幾支查詢。 */
acAttach('#ntBox .nt-cus', {
    action: 'search_customer',
    hiddenOf: function ($in) { return $in.closest('.nt-row').find('.nt-cusid'); },
    row: function (r) {
        return '<span class="hit">' + esc(r.customer_id) + '</span>　' + esc(r.customer || '')
             + '　<span class="muted-help">' + esc(r.customer_full || '') + '</span>';
    },
    pick: function (r, $in) {
        if (!$in || !$in.length) return;
        $in.val(r.customer);
        $in.closest('.nt-row').find('.nt-cusid').val(r.customer_id);
    }
});
$(document).on('click', '#ntAdd', function () { ntCollect(); NTROWS.push({ name: '', body: '', customer_id: '', customer_name: '' }); ntRender(); });
$(document).on('click', '.nt-rm', function () {
    ntCollect();
    NTROWS.splice(num($(this).closest('.nt-row').attr('data-i')), 1);
    ntRender();
});
$(document).on('click', '.nt-cusclr', function () {
    var $r = $(this).closest('.nt-row');
    $r.find('.nt-cus').val(''); $r.find('.nt-cusid').val('');
});
/** 把畫面上的值收回 NTROWS（新增／刪除前一定要先收，不然剛打的字會被重畫洗掉） */
function ntCollect() {
    $('#ntBox .nt-row').each(function () {
        var i = num($(this).attr('data-i'));
        if (!NTROWS[i]) return;
        NTROWS[i].name = $(this).find('.nt-name').val() || '';
        NTROWS[i].body = $(this).find('.nt-body').val() || '';
        NTROWS[i].customer_id = $(this).find('.nt-cusid').val() || '';
        NTROWS[i].customer_name = $(this).find('.nt-cus').val() || '';
    });
}

/** 下拉的共用產生器（key=>label 的物件） */
function selOpts(id, map, sel, blank) {
    var h = '<select id="' + id + '" data-eg-skip>';
    if (blank) h += '<option value="0">' + esc(blank) + '</option>';
    $.each(map, function (k, lab) {
        h += '<option value="' + esc(k) + '"' + (String(k) === String(sel) ? ' selected' : '') + '>' + esc(lab) + '</option>';
    });
    return h + '</select>';
}

/**
 * 依序輸出選項的下拉（**不要用 selOpts 的物件**）。
 * 物件的鍵是數字時，JS 會依數字大小跑 $.each，後端排好的順序會被整個打亂——
 * 部門下拉原本就是這樣變成「依 department.id 排序」的（技術課 1、品管課 2…），
 * 而且完全不報錯，光看程式碼也看不出來（使用者 2026-09-22 回報）。
 * @param rows [{v, label, indent}]
 */
function selList(id, rows, sel, blank, cls) {
    var h = '<select id="' + id + '"' + (cls ? ' class="' + cls + '"' : '') + '>';
    if (blank !== undefined) h += '<option value="0">' + esc(blank) + '</option>';
    $.each(rows || [], function (i, r) {
        h += '<option value="' + esc(r.v) + '"' + (String(r.v) === String(sel) ? ' selected' : '') + '>'
           + (r.indent ? new Array(r.indent + 1).join('　') : '') + esc(r.label) + '</option>';
    });
    return h + '</select>';
}
/** 這個部門底下實際登記的職稱；沒登記過的部門就退回全部職稱（不然會一個都挑不到） */
function posRowsOfDept(deptId) {
    var res = SET, all = [];
    $.each(res.positions || [], function (i, p) { all.push({ v: num(p.id), label: p.name }); });
    var ids = (res.dept_positions || {})[String(num(deptId))] || (res.dept_positions || {})[num(deptId)];
    if (!deptId || !ids || !ids.length) return all;
    var set = {};
    $.each(ids, function (i, x) { set[num(x)] = 1; });
    var hit = [];
    $.each(all, function (i, p) { if (set[num(p.v)]) hit.push(p); });
    return hit.length ? hit : all;
}

function setPaneBase() {
    var res = SET;
    // 部門依組織樹順序（含董事長室／總經理室），職稱依 sort_order；兩個都要保序故用陣列
    var deptRows = [];
    $.each(res.departments || [], function (i, d) {
        deptRows.push({ v: num(d.id), label: d.name, indent: num(d.depth) });
    });
    var h = '<div class="note-box">這裡設定的是<b>全站共用</b>的：自動簽核、各關預設簽核人、圖章模板、'
          + 'AS 文件編號綁定與上班時段。上班時段只用來判定「請整天假」——請假涵蓋整個上班時段才算整天。</div>';
    h += '<div class="frm" style="margin-bottom:10px;">'
       + '<label>上班時段</label><div class="wide">'
       + '<input type="text" id="stWs" value="' + esc(res.work_start) + '" style="width:80px;display:inline-block;"> ~ '
       + '<input type="text" id="stWe" value="' + esc(res.work_end) + '" style="width:80px;display:inline-block;"></div>'
       + '</div>';
    $.each(SS_SLOTS, function (k, def) {
        h += '<div class="frm" style="margin-bottom:4px;"><label>' + esc(def.label) + '圖章模板</label><div class="wide">'
           + '<select id="stTpl_' + k + '"><option value="0">（預設回墨印）</option>';
        $.each(res.stamp_templates || [], function (i, t) {
            h += '<option value="' + num(t.id) + '"' + (num((res.stamp || {})[k]) === num(t.id) ? ' selected' : '') + '>'
               + esc(t.tpl_name) + '</option>';
        });
        h += '</select></div></div>';
    });
    $.each(SS_KINDS, function (k, def) {
        var cfg = (res.kinds || {})[k] || {};
        h += '<div class="sec"><h5>' + esc(def.label) + '　<span class="as-tag">'
           + esc(cfg.as_no || '未綁定') + '</span>'
           + '<button class="btn btn-xs btn-warm-o st-as" data-kind="' + k + '">綁定 AS 文件</button></h5><div class="frm">'
           + '<label>自動簽核</label><div class="wide"><label style="font-weight:normal;text-align:left;">'
           + '<input type="checkbox" class="st-auto" data-kind="' + k + '"' + (num(cfg.auto_sign) ? ' checked' : '')
           + '> 送出時自動完成審核與核准</label></div>';
        // 列印紙張（逐版面的預設；綁機台／量具的一律 A4 直式，不吃這裡的設定）
        var pp = cfg.paper || {};
        h += '<label>列印紙張</label><div class="wide">'
           + selOpts('stPaper_' + k, res.papers || {}, pp.size || 'A3')
           + ' ' + selOpts('stOrient_' + k, res.orients || {}, pp.orient || 'landscape')
           + '<span class="muted-help">　綁機台或量具的一律 A4 直式，綁料號的預設 A3 橫式。</span></div>';
        // 簽核人改設「部門＋職稱」，不設人（補歷史單據時那個人可能還沒到職、之後也可能離職）
        $.each(SS_SLOTS, function (slot, sd) {
            if (slot === 'maker') return;
            var sc = (cfg.signer_cfg || {})[slot] || {};
            h += '<label>' + esc(sd.label) + '</label><div class="wide sgcfg" data-kind="' + k + '" data-slot="' + slot + '">'
               + selList('sgD_' + k + '_' + slot, deptRows, num(sc.dept_id), '（不限部門）', 'sg-dept')
               + ' ' + selList('sgP_' + k + '_' + slot, posRowsOfDept(num(sc.dept_id)), num(sc.position_id), '（不限職稱）')
               + '<br><span class="muted-help">代理：</span> '
               + selList('sgDD_' + k + '_' + slot, deptRows, num(sc.dep_dept_id), '（不設代理）', 'sg-dept')
               + ' ' + selList('sgPP_' + k + '_' + slot, posRowsOfDept(num(sc.dep_dept_id)), num(sc.dep_position_id), '（不限職稱）')
               + '<div class="muted-help">今天會解析到：<b>' + esc(sc.preview_name || '（找不到人）') + '</b>'
               + '（' + esc(sc.preview_why || '') + '）'
               + (num(sc.legacy_user_id) ? '　※ 這一關還是舊的「指定人員」設定，改成部門＋職稱後才會依日期解析' : '')
               + '</div></div>';
        });
        h += '</div></div>';
    });
    $('#setPane').html(h);
}

/* 換部門就把旁邊的「職稱」收斂成那個部門真的有的職稱（使用者 2026-09-22 要求）。
   原本選的職稱在新部門也有就留著，沒有才退回「不限職稱」——留一個那個部門沒有的職稱
   等於設了一條永遠解析不到人的規則，而且畫面上看起來完全正常。 */
$(document).on('change', '#setPane .sg-dept', function () {
    var $d = $(this), id = $d.attr('id');
    var pid = id.indexOf('sgDD_') === 0 ? id.replace('sgDD_', 'sgPP_') : id.replace('sgD_', 'sgP_');
    var $p = $('#' + pid);
    if (!$p.length) return;
    var keep = num($p.val());
    var rows = posRowsOfDept(num($d.val())), hit = false;
    var h = '<option value="0">（不限職稱）</option>';
    $.each(rows, function (i, r) {
        if (num(r.v) === keep) hit = true;
        h += '<option value="' + num(r.v) + '"' + (num(r.v) === keep ? ' selected' : '') + '>' + esc(r.label) + '</option>';
    });
    $p.html(h).val(hit ? String(keep) : '0');
});

/** 擔當者部門的顯示文字＋檢驗方法的可選項目 */
function setPaneOwner() {
    var res = SET;
    var cur = {};
    $.each(res.owner_depts || [], function (i, d) { cur[num(d.dept_id)] = d; });
    var h = '<div class="note-box">'
          + '<b>擔當者</b>只能挑部門，但現場講的是「品管／生產／<b>包裝</b>」——組織上沒有包裝這個部門，'
          + '所以這裡可以逐個部門指定「前端要顯示成什麼字」，勾起來的才會出現在檢驗項目的擔當者下拉裡。'
          + '部門名稱一律即時查，部門改名這裡會跟著改。</div>';
    h += '<table class="grid" style="margin-bottom:12px;"><thead><tr>'
       + '<th style="width:60px;">啟用</th><th style="width:180px;">部門</th><th>顯示文字（留空＝用部門名稱）</th>'
       + '</tr></thead><tbody>';
    $.each(res.departments || [], function (i, d) {
        if (num(d.level) < 3) return;
        var c = cur[num(d.id)] || {};
        var on = (res.owner_depts && res.owner_depts.length) ? num(c.on) : 1;
        h += '<tr><td class="c"><input type="checkbox" class="od-on" data-id="' + num(d.id) + '"' + (on ? ' checked' : '') + '></td>'
           + '<td>' + esc(d.name) + '</td>'
           + '<td><input class="od-lab" data-id="' + num(d.id) + '" value="'
           + esc((c.label && c.label !== d.name) ? c.label : '') + '" placeholder=""></td></tr>';
    });
    h += '</tbody></table>';

    var sel = {};
    $.each((res.methods || {}).tool_type_ids || [], function (i, id) { sel[num(id)] = 1; });
    h += '<div class="note-box"><b>檢驗方法</b>的下拉要出現哪些選項：勾量具類型（清單來自量具主檔，'
       + '類型改名這裡會跟著改），再加上自己打的項目（例如「依包裝指導書要求」）。'
       + '選到的方法本身是一種量具時，檢具編號可以直接從那個類型底下挑。</div>';
    h += '<div class="pickbox" style="max-height:180px;">';
    $.each(res.tool_types || [], function (i, t) {
        h += '<label><input type="checkbox" class="mt-chk" value="' + num(t.id) + '"' + (sel[num(t.id)] ? ' checked' : '') + '> '
           + esc(t.name) + '</label>';
    });
    h += '</div>';
    h += '<div class="frm" style="margin-top:8px;"><label>自建項目</label><div class="wide">'
       + '<textarea id="mtExtra" style="min-height:70px;">' + esc(((res.methods || {}).extra || []).join('\n')) + '</textarea>'
       + '<div class="muted-help">一行一個。</div></div></div>';
    /* 跨齒厚／跨銷徑各自預設用哪一種檢驗方法（使用者 2026-10-01）。
       標準作業流程SOP 的軟體步驟切到哪一種，檢驗項目那一列就自動換成對應的方法與量具，
       **現場仍然可以自己改**。 */
    var sm = res.span_methods || { w: {}, p: {} };
    h += '<div class="note-box" style="margin-top:10px;">'
       + '<b>跨齒厚／跨銷徑的預設檢驗方法</b>：標準作業流程SOP 的「工件規格」切換量測型式時，'
       + '檢驗項目那一列的檢驗方法與檢具會自動跟著換（現場仍可自行修改）。'
       + '選到的方法本身是一種量具時，系統會依量測值自動挑出量程涵蓋得到的那一支'
       + '（例：量 34.75 → 盤式分厘卡 25-50mm 那一支）。</div>';
    h += '<div class="frm"><label>跨齒厚</label><div class="wide">' + spanMethodSel('w', sm.w || {}, res) + '</div></div>'
       + '<div class="frm"><label>跨銷徑</label><div class="wide">' + spanMethodSel('p', sm.p || {}, res) + '</div></div>';
    // 標準檢驗指導書左下角那塊固定的「注意事項」——每一份都一樣，所以設定一次就好
    h += '<div class="note-box" style="margin-top:10px;">'
       + '<b>標準檢驗指導書的「注意事項」</b>印在左下角圖面下方，每一份都一樣，所以在這裡設一次就好。'
       + '個別文件如果自己填了注意事項，就以那一份自己填的為準。</div>'
       + '<div class="frm"><label>注意事項</label><div class="wide">'
       + '<textarea id="sipNotice" style="min-height:96px;">' + esc(res.sip_notice_default || '') + '</textarea>'
       + '<div class="muted-help">一行一條，列印時自動編號。留空會用系統內建的那五條。</div></div></div>';
    $('#setPane').html(h);
}

/** 檢驗項目預設值：標準項目（全站）＋ 逐製程的專屬項目 */
/* 檢驗項目預設值分成兩套：SIP 用與標準作業流程SOP 用（使用者 2026-09-30 指定要分開）。
   實際存的 tpl_kind 由後端 ss_tpl_kinds() 決定（proc/std 與 gproc/gstd），前端只送用途代碼。 */
var TPL_USE = 'sip';
function tplKindOf(pno) {
    var fam = (window.SS_TPL_KINDS || {})[TPL_USE] || { proc: 'proc', std: 'std' };
    return pno ? fam.proc : fam.std;
}
/**
 * 「SOP／SIP 設定」裡「檢驗項目預設值」(tpl) 這一組改了卻沒按「儲存這一組」的離開保護
 * （使用者 2026-10-05 要求）。**用畫面目前的實際欄位值比對，不用事件監聽**——
 * 這張表的互動太多種（打字、拖曳排序、挑等級、插入符號、清除檢具、「找出重複的項目」
 * 整批代入…），逐一掛 change/input 很容易漏掉其中一種而悄悄沒抓到；
 * 直接序列化「現在長什麼樣子」跟「剛渲染完的樣子」比對，不管改法是什麼都抓得到。
 */
var TPL_SNAP_SEP1 = String.fromCharCode(1);   // 欄位分隔（同一列內）
var TPL_SNAP_SEP2 = String.fromCharCode(2);   // 列分隔
function tplSnapshot() {
    if (!$('#tblTpl').length) return null;
    var parts = [$('#tplAuto').is(':checked') ? '1' : '0',
                 $('#tplStd').length ? ($('#tplStd').is(':checked') ? '1' : '0') : ''];
    $('#tblTpl tbody tr').each(function () {
        var $t = $(this);
        parts.push([$t.find('.i-ctrl').val() || '', $t.find('.i-q').val() || '',
            $t.find('.i-up').val() || '', $t.find('.i-lo').val() || '',
            $t.find('.i-own').val() || '', $t.find('.i-mth').val() || '', $t.find('.i-tool').val() || '',
            $t.find('.i-freq-sel').val() || '', $t.find('.i-freq-txt').val() || '',
            $t.find('.i-lc').is(':checked') ? '1' : '0', $t.find('.i-lq').is(':checked') ? '1' : '0',
            $t.find('.i-ik').val() || '', $t.find('.i-note').val() || '',
            $t.find('.i-react').val() || ''].join(TPL_SNAP_SEP1));
    });
    return parts.join(TPL_SNAP_SEP2);
}
function tplMarkClean() { TPL_CLEAN_SNAPSHOT = tplSnapshot(); }
function tplIsDirty() { return TPL_CLEAN_SNAPSHOT !== null && tplSnapshot() !== TPL_CLEAN_SNAPSHOT; }
/** 要離開目前這一組（換另一個製程／換標準項目／切 SIP↔SOP／關掉設定跳窗）之前都要先過這關 */
function tplGuardLeave(next) {
    if (tplIsDirty() && !confirm('目前這一組「檢驗項目預設值」已經改過，但還沒按「儲存這一組」。' + NLNL
            + '按【確定】放棄這些修改並離開。\n按【取消】留在這裡繼續編輯。')) return;
    /* 離開就不用再追蹤了（不管要不要離開都先清掉）——換到別的分頁時 #tblTpl 會被整個換掉，
       沒有這一步的話 tplSnapshot() 之後回傳 null、拿去跟剛才那份非 null 的舊快照比對，
       會被誤判成「還是髒的」，之後連去關掉設定跳窗都會被擋下一句假警告。
       next() 若是重新渲染 tpl（換製程／換用途）會立刻由 setPaneTpl() 自己重設成正確的新快照。 */
    TPL_CLEAN_SNAPSHOT = null;
    next();
}

function setPaneTpl(pno) {
    api('tpl_get', { tpl_kind: tplKindOf(pno), process_no: pno, tpl_use: TPL_USE }, function (res) {
        if (res.tpl_kinds) window.SS_TPL_KINDS = res.tpl_kinds;
        TPLCTX = { owner_depts: res.owner_depts || [], methods: res.methods || [], tool_types: res.tool_types || [],
                   input_kinds: res.input_kinds || { '': '自由文字' } };
        // 頻率下拉與符號面板：設定頁的表格也要用，所以先掛到 CUR 上（tplRow 會暫時把 CUR 換成 TPLCTX）
        CUR = CUR || {};
        CUR.freq_options = res.freq_options || CUR.freq_options || [];
        CUR.reaction_opts = res.reaction_opts || CUR.reaction_opts || [];
        TPLCTX.reaction_opts = CUR.reaction_opts;
        CUR.symbols      = res.symbols || CUR.symbols || [];
        CUR.tool_types   = res.tool_types || CUR.tool_types || [];
        CUR.gear_grades  = res.gear_grades || CUR.gear_grades || {};
        CUR.input_kinds  = TPLCTX.input_kinds;
        TPLCTX.freq_options = CUR.freq_options;
        TPLCTX.symbols      = CUR.symbols;
        var h = '<div class="note-box">'
              + '<b>標準項目</b>是每一份檢驗指導書都會有的那幾列（精度等級、外觀、包裝…）；'
              + '<b>製程專屬項目</b>是某個製程才有的（例如齒研的跨齒厚）。'
              + '<b>這個製程只要設過專屬項目，建立文件時就只帶它自己的</b>，'
              + '一列都沒設才退回帶全站共用的標準項目；代入之後仍然可以逐列刪掉不要的。'
              + '<br><b>鎖定</b>：勾起來的欄位帶進文件之後不可以被改掉。要讓現場填數字，'
              + '就在品質特性裡用 <b>{ }</b> 圈出可以填的位置——例如 <b>跨珠Ø{}</b> ＝'
              + '固定印「跨珠Ø」、後面那一格由現場填（{ } 裡面可以寫提示字，不會印出來）。'
              + '<br><b>順序＝代入之後的排列順序</b>：按住最左邊的「☰ #」上下拖曳就可以調整，'
              + '最後一列按 ↓ 自動加一列，改完記得按下面的「儲存這一組」。</div>';
        var fams = window.SS_TPL_KINDS || { sip: { label: '標準檢驗指導書 SIP' }, gsop: { label: '標準作業流程 SOP' } };
        h += '<div class="note-box" style="background:#FFF8E1;border-color:#E6C34A;">'
           + '<b>這一組預設值是給哪一種文件用的？</b>　'
           + '標準檢驗指導書與標準作業流程 SOP 的檢驗項目<b>本來就不一樣，兩套各自獨立維護</b>'
           + '（使用者 2026-09-30 指定）——在這裡改一套，不會動到另一套。</div>';
        h += '<div class="frm" style="margin-bottom:8px;">'
           + '<label>用途</label><div class="wide">';
        $.each(fams, function (k, f) {
            h += '<button class="btn btn-xs ' + (TPL_USE === k ? 'btn-warm' : 'btn-warm-o')
               + ' tpl-use" data-use="' + esc(k) + '" style="margin-right:6px;">' + esc(f.label) + '</button>';
        });
        h += '</div></div>';
        h += '<div class="frm" style="margin-bottom:8px;">'
           + '<label>要編哪一組</label><div class="wide">'
           + '<button class="btn btn-xs ' + (pno ? 'btn-warm-o' : 'btn-warm') + ' tpl-std">標準項目（全站共用）</button>　'
           + '<span class="muted-help">製程專屬：</span>'
           + '<input type="text" id="tplProc" style="width:180px;display:inline-block;" data-eg-hint="打製程名稱或編號">'
           + '<input type="hidden" id="tplProcNo" value="' + num(pno) + '">'
           + '</div></div>';
        if ((res.processes || []).length) {
            h += '<div class="muted-help" style="margin-bottom:6px;">已經設過專屬項目的製程：';
            $.each(res.processes, function (i, p) {
                h += '<button class="btn btn-xs ' + (num(p.process_no) === num(pno) ? 'btn-warm' : 'btn-warm-o')
                   + ' tpl-go" data-no="' + num(p.process_no) + '">' + esc(p.process_name || p.process_no)
                   + '（' + num(p.cnt) + '）</button> ';
            });
            h += '</div>';
        }
        if (pno) {
            var cfg = res.cfg || {};
            h += '<div class="frm" style="margin-bottom:8px;">'
               + '<label>代入設定</label><div class="wide">'
               + '<label style="font-weight:normal;text-align:left;margin-right:14px;">'
               + '<input type="checkbox" id="tplAuto"' + (num(cfg.auto_apply) ? ' checked' : '') + '> 新文件綁到這個製程時自動代入</label>'
               + '<label style="font-weight:normal;text-align:left;">'
               + '<input type="checkbox" id="tplStd"' + (num(cfg.with_std) ? ' checked' : '') + '> 另外再帶一份全站共用的標準項目</label>'
               + '<div class="muted-help">這個製程只要設過專屬項目，預設<b>只帶它自己的</b>'
               + '（使用者 2026-09-23 指定）；真的兩套都要才勾這一項。</div>'
               + '</div></div>';
        }
        // 欄位與文件裡的檢驗項目一樣多，品質特性一定要給寬度，否則會被擠成一條（表頭變直書）
        h += '<div class="gridwrap"><table class="grid" id="tblTpl" style="min-width:1280px;"><thead><tr>'
           + '<th style="width:46px;">#</th><th style="width:140px;">管理重點</th><th style="width:200px;">品質特性</th>'
           + '<th style="width:74px;">上限</th><th style="width:74px;">下限</th>'
           + '<th style="width:86px;">擔當者</th><th style="width:122px;">檢驗方法</th>'
           + '<th style="width:130px;">檢具編號</th><th style="width:104px;">檢驗頻率</th><th style="width:220px;">反應計畫</th><th>備註</th>'
           + '<th style="width:38px;"></th></tr></thead><tbody data-eg-row-add="tplAdd" data-eg-row-del="tplDel">';
        var rows = (res.rows || []).length ? res.rows : [{}];
        // TPLCTX（ownerSel/methodSel 讀的替身）在這支函式開頭就建好了，這裡不要再建第二份
        $.each(rows, function (i, r) { h += tplRow(i, r); });
        h += '</tbody></table></div>';
        h += '<div style="margin-top:8px;"><button class="btn btn-sm btn-warm" id="tplSave">儲存這一組</button> '
           + '<button class="btn btn-sm btn-warm-o" id="tplSuggest">從既有文件找出重複的項目</button>'
           + '<span class="muted-help">　儲存的是目前編輯的這一組（標準項目或某一個製程）。'
           + '「找出重複的項目」會統計既有的檢驗指導書裡每一份都有的那幾列（有上下限的尺寸列不算，'
           + '那是各料號自己的），列出來讓你挑，<b>按了儲存才會真的存下去</b>。</span></div>';
        $('#setPane').html(h);
        ssSortable('#tblTpl');          // 拖曳排序（順序就是代入文件時的順序）
        tplMarkClean();                 // 剛渲染完＝乾淨狀態，往後比對都以這次為基準
    });
}
var TPLCTX = null;
/** 品質特性的輸入方式（可選項由後端 ss_input_kinds() 給，前端不寫死一份） */
function inputKindSel(val) {
    var kinds = (TPLCTX && TPLCTX.input_kinds) || (CUR && CUR.input_kinds) || { '': '自由文字' };
    var h = '<select class="i-ik" style="font-size:11px;height:22px;padding:0 2px;">';
    $.each(kinds, function (k, lab) {
        h += '<option value="' + esc(k) + '"' + (String(k) === String(val || '') ? ' selected' : '') + '>'
           + esc(lab) + '</option>';
    });
    return h + '</select>';
}
function tplRow(i, r) {
    r = r || {};
    var save = CUR;
    CUR = TPLCTX;                                   // ownerSel/methodSel 讀的是 CUR，暫時換成樣板的選項
    var own = ownerSel(r.owner_dept_id, ''), mth = methodSel(r.method, r.tool_type_id, '');
    CUR = save;
    // 沒設定過的一律預設「鎖住」（使用者 2026-09-23：預設值帶進文件之後不可以被改掉）
    var lc = (r.lock_ctrl === undefined) ? 1 : (num(r.lock_ctrl) === 1 ? 1 : 0);
    var lq = (r.lock_q === undefined) ? 1 : (num(r.lock_q) === 1 ? 1 : 0);
    var toolTxt = r.tool_label || r.tool_no || '';
    return '<tr data-tt="' + num(r.tool_type_id) + '" data-tool="' + num(r.tool_id) + '">' + dragCell(i, true)
        + '<td><input class="i-ctrl" value="' + esc(r.ctrl_point || '') + '">'
            + '<label class="tpl-lk"><input type="checkbox" class="i-lc"' + (lc ? ' checked' : '') + '> 鎖定</label></td>'
        + '<td><input class="i-q" value="' + esc(r.q_char || '') + '">'
            + '<div style="margin-top:2px;">'
            + '<label class="tpl-lk"><input type="checkbox" class="i-lq"' + (lq ? ' checked' : '') + '> 鎖定</label>'
            + ' <button class="btn btn-xs btn-warm-o sym-open" title="插入符號（Ø ± 幾何公差…）">Ø±</button>'
            + ' <button class="btn btn-xs btn-warm-o tpl-slot" title="在游標處插入一個「可填空」">{ }</button>'
            + '</div>'
            /* 輸入方式：選「齒輪精度等級」之後，文件上那一格就只能從主檔管理的對照表挑，
               不再是自由文字（使用者 2026-09-23 要精度等級固定只能選取設定好的等級）。 */
            + '<div style="margin-top:2px;">' + inputKindSel(r.input_kind) + '</div></td>'
        + '<td><input class="i-up" value="' + esc(r.up_limit || '') + '"></td>'
        + '<td><input class="i-lo" value="' + esc(r.lo_limit || '') + '"></td>'
        + '<td>' + own + '</td><td>' + mth + '</td>'
        + '<td><input class="i-tool" value="' + esc(toolTxt || 'N/A') + '" readonly title="檢具只能從量具主檔挑，不可手打">'
            + '<div style="margin-top:2px;"><button class="btn btn-xs btn-warm-o i-pick">挑檢具</button>'
            + ' <button class="btn btn-xs i-toolclr" title="改成 N/A">清除</button></div></td>'
        + '<td>' + freqCell(r.freq, '') + '</td>'
        + '<td>' + reactCell(r.reaction_plan, '') + '</td>'
        + '<td><input class="i-note" value="' + esc(r.note || '') + '"></td>'
        + '<td class="c"><button class="btn btn-xs tpl-rm">×</button></td></tr>';
}
/* 在游標處插入一組 {}＝「這裡讓現場填」。大括號外面的字就是固定的前綴／後綴，
   例如「跨珠Ø{}」＝固定印「跨珠Ø」，後面那一格由現場填 7.3152。 */
$(document).on('click', '.tpl-slot', function () {
    var $tr = $(this).closest('tr');
    var $in = $tr.data('lastInput');
    if (!$in || !$in.length || !$in.hasClass('i-q')) $in = $tr.find('.i-q').first();
    if (!$in.length) return;
    var el = $in[0], v = el.value || '';
    var a = (el.selectionStart == null) ? v.length : el.selectionStart;
    var b = (el.selectionEnd == null) ? v.length : el.selectionEnd;
    el.value = v.substring(0, a) + '{}' + v.substring(b);
    try { el.selectionStart = el.selectionEnd = a + 1; } catch (e) {}
    $in.focus();
});
/* 設定頁的表格也要記住游標停在哪一格，符號才插得到正確的欄位 */
$(document).on('focus', '#tblTpl input', function () {
    $(this).closest('tr').data('lastInput', $(this));
});
/* 同 stepAdd／stepDel：共用檔是不帶參數呼叫的，一定要自己找得到那張表（見上方說明） */
function tplAdd($tbody) {
    $tbody = ($tbody && $tbody.length) ? $tbody : $('#tblTpl tbody');
    if (!$tbody.length) return;
    $tbody.append(tplRow($tbody.children('tr').length, {}));
    renumber($tbody);
}
function tplDel($tr) {
    var $tb = ($tr && $tr.length) ? $tr.closest('tbody') : $('#tblTpl tbody');
    if (!$tb.length) return;
    if (!$tr || !$tr.length) $tr = $tb.children('tr').last();
    if ($tb.children('tr').length <= 1) { $tb.children('tr').first().replaceWith(tplRow(0, {})); return; }
    $tr.remove(); renumber($tb);
}
$(document).on('click', '.tpl-rm', function () { tplDel($(this).closest('tr')); });
$(document).on('click', '#tplSuggest', function () {
    var pno = num($('#tplProcNo').val());
    api('tpl_suggest', { tpl_kind: tplKindOf(pno), process_no: pno }, function (res) {
        var rows = res.rows || [];
        if (!rows.length) { alert('既有文件裡找不到重複出現兩次以上的項目。'); return; }
        var $tb = $('#tblTpl tbody');
        $tb.children('tr').each(function () {
            var any = false;
            $(this).find('input, textarea').each(function () { if ($(this).val().trim() !== '') any = true; });
            if (!any) $(this).remove();
        });
        $.each(rows, function (i, r) { $tb.append(tplRow($tb.children('tr').length, r)); });
        renumber($tb);
        alert('找到 ' + rows.length + ' 個重複出現的項目，已經列在表格裡。\n\n'
            + '刪掉不要的之後，按「儲存這一組」才會真的存下去。');
    });
});
$(document).on('click', '.tpl-std', function () { tplGuardLeave(function () { setPaneTpl(0); }); });
$(document).on('click', '.tpl-go', function () {
    var no = num($(this).data('no'));
    tplGuardLeave(function () { setPaneTpl(no); });
});
acAttach('#tplProc', {
    action: 'search_process', hidden: '#tplProcNo',
    row: function (r) {
        return '<span class="hit">' + esc(r.process_name) + '</span>　<span class="muted-help">編號 '
             + num(r.process_no) + '</span>';
    },
    pick: function (r) { tplGuardLeave(function () { setPaneTpl(num(r.process_no)); }); }
});
$(document).on('click', '#tplSave', function () {
    var pno = num($('#tplProcNo').val());
    var rows = [];
    $('#tblTpl tbody tr').each(function () {
        var $t = $(this);
        var $fs = $t.find('.i-freq-sel'), fv = $fs.val() || '';
        if (fv === '__other') fv = $t.find('.i-freq-txt').val() || '';
        rows.push({ ctrl_point: $t.find('.i-ctrl').val() || '', q_char: $t.find('.i-q').val() || '',
                    up_limit: $t.find('.i-up').val() || '', lo_limit: $t.find('.i-lo').val() || '',
                    owner_dept_id: num($t.find('.i-own').val()), method: $t.find('.i-mth').val() || '',
                    tool_type_id: num($t.attr('data-tt')) || num($t.find('.i-mth option:selected').data('tt')),
                    tool_id: num($t.attr('data-tool')),
                    tool_no: $t.find('.i-tool').val() || '', freq: fv,
                    lock_ctrl: $t.find('.i-lc').is(':checked') ? 1 : 0,
                    lock_q: $t.find('.i-lq').is(':checked') ? 1 : 0,
                    input_kind: $t.find('.i-ik').val() || '',
                    reaction_plan: $t.find('.i-react').val() || '',
                    note: $t.find('.i-note').val() || '' });
    });
    post('tpl_save', {
        tpl_kind: tplKindOf(pno), process_no: pno, rows: JSON.stringify(rows),
        auto_apply: $('#tplAuto').is(':checked') ? 1 : 0,
        with_std: $('#tplStd').length ? ($('#tplStd').is(':checked') ? 1 : 0) : 0
    }, function () { alert('已儲存'); setPaneTpl(pno); });
});

$(document).on('click', '.st-as', function () {
    var kind = $(this).data('kind');
    if (!window.EGAsDoc) { alert('AS 文件挑選器未載入'); return; }
    api('asdoc_list', { kind: kind }, function (res) {
        EGAsDoc.open({ docs: res.docs, current: res.current,
            title: (SS_KINDS[kind] ? SS_KINDS[kind].label : '') + '－AS 文件編號綁定',
            onSave: function (id) { post('asdoc_save', { kind: kind, doc_id: id }, function () { $('#btnSetting').trigger('click'); }); } });
    });
});
$('#setSave').on('click', function () {
    var p = {};
    // 只送目前這個分頁上真的有的欄位（後端一律用 array_key_exists 判「有沒有送」，沒送就不動）
    if ($('#stWs').length) {
        p.work_start = $('#stWs').val(); p.work_end = $('#stWe').val();
        $.each(SS_SLOTS, function (k) { p['stamp_' + k] = num($('#stTpl_' + k).val()); });
        $.each(SS_KINDS, function (k) {
            p['auto_' + k] = $('.st-auto[data-kind="' + k + '"]').is(':checked') ? 1 : 0;
            p['paper_' + k] = JSON.stringify({ size: $('#stPaper_' + k).val(), orient: $('#stOrient_' + k).val() });
            $.each(SS_SLOTS, function (slot) {
                if (slot === 'maker') return;
                p['signercfg_' + k + '_' + slot] = JSON.stringify({
                    dept_id: num($('#sgD_' + k + '_' + slot).val()),
                    position_id: num($('#sgP_' + k + '_' + slot).val()),
                    dep_dept_id: num($('#sgDD_' + k + '_' + slot).val()),
                    dep_position_id: num($('#sgPP_' + k + '_' + slot).val())
                });
            });
        });
    }
    if ($('.od-on').length) {
        var od = [];
        $('.od-on').each(function () {
            var id = num($(this).data('id'));
            od.push({ dept_id: id, on: $(this).is(':checked') ? 1 : 0,
                      label: $('.od-lab[data-id="' + id + '"]').val() || '' });
        });
        p.owner_depts = JSON.stringify(od);
        var tt = [];
        $('.mt-chk:checked').each(function () { tt.push(num($(this).val())); });
        p.method_tool_types = JSON.stringify(tt);
        p.method_extra = JSON.stringify(($('#mtExtra').val() || '').split('\n'));
        if ($('#spMth_w').length) {
            p.span_methods = JSON.stringify({ w: spanMethodVal('w'), p: spanMethodVal('p') });
        }
        p.sip_notice_default = $('#sipNotice').val() || '';
    }
    // 參數選單這一頁（一次只顯示一個機種，collect 會把其他機種原本的設定原樣帶回去）
    if ($('#kvoptPane').length && KVOPT.model) {
        p.kv_opt_cfg = JSON.stringify(kvOptCollect());
    }
    // 頻率／型式／注意事項範本這一頁
    if ($('#stFreq').length) {
        ntCollect();
        p.freq_options    = JSON.stringify(($('#stFreq').val() || '').split('\n'));
        p.variant_options = JSON.stringify(($('#stVariant').val() || '').split('\n'));
        p.variant_max     = num($('#stVarMax').val()) || 3;
        p.notice_tpls     = JSON.stringify(NTROWS);
    }
    if (!Object.keys(p).length) { alert('「檢驗項目預設值」請用該分頁裡的「儲存這一組」。'); return; }
    post('settings_save', p, function () { alert('已儲存'); });
});

/* ══════════════════════ 起動 ══════════════════════ */

/**
 * 由別的頁面帶參數連過來（專案管理「文件檢核」的 SOP／SIP 欄就是這樣連進來的）：
 *   ?tab=sop|sip  直接開在那一個分頁上
 *   ?kw=料號      帶進關鍵字並查詢
 * **分頁一定要在 kindOptions() 之前切好**——「版面」下拉是依目前分頁長出來的，
 * 先長再切會先閃出另一個分頁的版面選項，而且 load() 會送出錯的 tab。
 */
function applyUrlParams() {
    try {
        var q = new URLSearchParams(location.search);
        var t = String(q.get('tab') || '').toLowerCase();
        if (t === 'sop' || t === 'sip') {
            TAB = t;
            $('.ss-tab').removeClass('on').filter('[data-tab="' + t + '"]').addClass('on');
        }
        var kw = q.get('kw');
        if (kw) $('#fKw').val(kw);
    } catch (e) { /* 網址參數有問題時照常開頁面，不可以讓整頁掛掉 */ }
}

$(function () {
    if (!SS_PERMS.canView) return;
    applyUrlParams();
    kindOptions('#fKind', true);
    load();
});
$('#btnPageHelp').on('click', function () { openMask('helpUseMask'); });

/* ══════════════════ 標準作業流程 SOP（gsop 版式）的編輯畫面 ══════════════════
   2026-09-30 使用者回報「這樣根本無法填寫，不知道哪邊是哪邊」——原本沿用通用的
   「操作步驟」一張表，軟體步驟與硬體步驟兩段的項目照 seq 交錯排在一起（工件規格、
   更換砂輪、齒型/導程修整、更換C軸底座…），根本分不出哪一列屬於哪一段。
   改成兩段各一張表、各自標題、各自增刪列，並照紙本把參數做成「鍵｜值」的格子。
   同一批也把「沒有讓我選擇左上角的圖面」補上（gsop 原本沒有輸出圖面那一塊）。 */

function ssIsGsop() { return !!(CUR && String(CUR.layout || '') === 'gsop'); }
function ssSectRows(sect) { return (CUR && CUR.sects && CUR.sects[sect]) ? CUR.sects[sect] : []; }
function ssKvMaxCols() { return 3; }

/** 參數格：一列最多三組「鍵＝值」，照紙本的樣子排 */
/** 值樣板 → 固定文字與空格交錯的 HTML（「單趟{}mm/{}次/轉速{}rpm」只開放 {} 那三格） */
function kvSlotHtml(p, ro) {
    var pat = String(p.p || ''), parts = [], hints = [], buf = '';
    for (var i = 0; i < pat.length; i++) {
        var ch = pat.charAt(i);
        if (ch === '{') {
            var e = pat.indexOf('}', i);
            if (e < 0) { buf += ch; continue; }
            parts.push(buf); buf = ''; hints.push($.trim(pat.substring(i + 1, e))); i = e;
        } else buf += ch;
    }
    parts.push(buf);
    if (!hints.length) return null;                       // 樣板裡沒有 {}＝當自由文字
    var slots = p.slots || [], h = '<span class="kvslot">';
    for (var j = 0; j < parts.length; j++) {
        if (parts[j] !== '') h += '<span class="kvfix">' + esc(parts[j]) + '</span>';
        if (j < hints.length) {
            h += '<input class="kv-s" value="' + esc(slots[j] || '') + '"'
               + (hints[j] ? ' data-eg-hint="' + esc(hints[j]) + '"' : '') + ro + '>';
        }
    }
    return h + '</span>';
}

function kvCellHtml(p, ro, keyRo, stepName) {
    p = p || { k: '', v: '', p: '', slots: [] };
    if (p.st) return kvSpanCell(p, ro);        // 跨齒厚／跨銷徑那一格走自己的樣子
    var slotH = kvSlotHtml(p, ro);
    // 砂輪／修砂／研磨參數：數值旁給一顆「▾」挑同機種用過的常用值（仍可自己打）
    var pick = (!ro && gsIsOptStep(stepName))
        ? ' <button class="btn btn-xs btn-warm-o kv-pick" title="挑常用值（同機種用過的＋管理員設定的）">▾</button>' : '';
    var h = '<td class="kvk"><input class="kv-k" value="' + esc(p.k || '') + '" data-eg-hint="參數名稱"'
          + (keyRo || ro ? ' readonly' : '') + (keyRo ? ' title="標題由範本帶入；要改請按右上角的鎖頭"' : '') + '>'
          + '<input type="hidden" class="kv-p" value="' + esc(p.p || '') + '"></td>';
    h += '<td class="kvv">' + (slotH !== null
            ? slotH
            : '<input class="kv-v" value="' + esc(p.v || '') + '" data-eg-hint="數值"' + ro + '>') + pick + '</td>';
    return h;
}

function kvRowHtml(pairs, ro, dis, keyRo, stepName) {
    var n = ssKvMaxCols(), h = '<tr class="kvr">';
    for (var i = 0; i < n; i++) h += kvCellHtml(pairs[i], ro, keyRo, stepName);
    h += (CUR.can_edit ? '<td class="kvx"><button class="btn btn-xs kv-del" title="刪除這一列參數"' + dis + '>×</button></td>' : '')
       + '</tr>';
    return h;
}

function kvTableHtml(kv, ro, dis, keyRo, stepName) {
    var h = '<table class="kvgrid" data-step="' + esc(stepName || '') + '"><tbody>';
    var rows = (kv && kv.length) ? kv : (CUR.can_edit ? [[]] : []);
    $.each(rows, function (i, r) { h += kvRowHtml(r || [], ro, dis, keyRo, stepName); });
    h += '</tbody></table>';
    if (CUR.can_edit && !keyRo) h += '<button class="btn btn-xs btn-warm-o kv-add" style="margin-top:3px;">＋參數列</button>';
    return h;
}

/** 軟體步驟的一列（名稱＋參數格＋備註） */
function softRowHtml(i, s, ro, dis) {
    s = s || {};
    return '<tr data-id="' + num(s.step_id) + '">'
        + dragCell(i, !!CUR.can_edit)
        + '<td><input class="g-name" value="' + esc(s.step_name || '') + '" data-eg-hint="例如 工件規格"'
        + (ssKeyLocked() ? ' readonly title="標題由範本帶入；要改請按右上角的鎖頭"' : ro) + '></td>'
        + '<td class="g-kvcell">' + kvTableHtml(s.kv || [], ro, dis, ssKeyLocked(), s.step_name || '') + '</td>'
        + '<td>' + reactCell(s.reaction_plan, reactRo(ro)) + '</td>'
        + '<td><textarea class="g-note" rows="3"' + ro + '>' + esc(s.note || '') + '</textarea></td>'
        + (CUR.can_edit ? '<td class="c"><button class="btn btn-xs g-del"' + dis + '>×</button></td>' : '')
        + '</tr>';
}

/** 硬體步驟的一列（名稱＋要點＋備註） */
function hardRowHtml(i, s, ro, dis) {
    s = s || {};
    return '<tr data-id="' + num(s.step_id) + '">'
        + dragCell(i, !!CUR.can_edit)
        + '<td><input class="g-name" value="' + esc(s.step_name || '') + '" data-eg-hint="例如 更換砂輪"'
        + (ssKeyLocked() ? ' readonly title="標題由範本帶入；要改請按右上角的鎖頭"' : ro) + '></td>'
        + '<td><textarea class="g-text" rows="3"'
        + (ssKeyLocked() ? ' readonly title="要點由範本帶入；要改請按右上角的鎖頭"' : ro) + '>'
        + esc(s.step_text || '') + '</textarea></td>'
        + '<td>' + reactCell(s.reaction_plan, reactRo(ro)) + '</td>'
        + '<td><textarea class="g-note" rows="3"' + ro + '>' + esc(s.note || '') + '</textarea></td>'
        + (CUR.can_edit ? '<td class="c"><button class="btn btn-xs g-del"' + dis + '>×</button></td>' : '')
        + '</tr>';
}

function gsopSectHtml(sect) {
    var ro = CUR.can_edit ? '' : ' readonly', dis = CUR.can_edit ? '' : ' disabled';
    var soft = sect === 'soft';
    var lbl  = soft ? '軟體步驟' : '硬體步驟';
    var hint = soft ? '機台畫面上要設定的參數（工件規格、砂輪參數、研磨參數…），一格參數名稱一格數值'
                    : '現場的實體動作（更換砂輪、更換C軸底座…），要點一行一個動作';
    var tplN = (CUR.msop_tpl && CUR.msop_tpl[sect]) ? CUR.msop_tpl[sect].length : 0;
    var models = (CUR.msop_models || []).join('、');

    var h = '<div class="sec gsop-sec" data-sect="' + sect + '"><h5>' + lbl
          + '<span class="muted-help">' + hint + '</span>';
    if (CUR.can_edit) {
        h += ' <button class="btn btn-xs btn-warm-o g-tpl" data-sect="' + sect + '"'
           + (tplN ? '' : ' disabled') + ' title="'
           + (tplN ? '整段換成「' + esc(models) + '」的機種範本' : '這個機種還沒有建立範本') + '">'
           + '帶入機種範本' + (tplN ? '（' + tplN + ' 項）' : '（無）') + '</button>';
    }
    if (CUR.can_edit) {
        /* 標題（參數名稱／硬體步驟的名稱與要點）是範本帶進來的，平常唯讀避免不小心改到；
           要改先按鎖頭驗本人密碼（改了只影響這一份文件，不會動到範本）。 */
        h += ' <button class="btn btn-xs ' + (ssKeyLocked() ? 'btn-warm-o' : 'btn-warm') + ' g-lock" '
           + 'title="' + (ssKeyLocked() ? '標題目前鎖住，點一下輸入本人密碼才能修改' : '標題已解鎖，點一下重新鎖上') + '">'
           + (ssKeyLocked() ? '🔒 標題鎖定' : '🔓 標題可改') + '</button>';
    }
    h += '</h5>';
    h += '<div class="muted-help" style="margin:-4px 0 6px;">最後一列按 ↓ 自動加一列；沒填東西的末列按 ↑ 自動移除'
       + (CUR.can_edit ? '；<b>按住最左邊的「☰ 項次」上下拖曳可以調整順序</b>' : '') + '</div>';
    h += '<table class="grid gsop-grid" id="tbl' + (soft ? 'Soft' : 'Hard') + '"><thead><tr>'
       + '<th style="width:52px;">項次</th><th style="width:130px;">' + lbl + '</th>'
       + '<th>要　點</th><th style="width:220px;">反應計畫</th><th style="width:210px;">備註</th>'
       + (CUR.can_edit ? '<th style="width:38px;"></th>' : '') + '</tr></thead>'
       + '<tbody data-eg-row-add="' + (soft ? 'softAdd' : 'hardAdd') + '" data-eg-row-del="'
       + (soft ? 'softDel' : 'hardDel') + '">';
    var rows = ssSectRows(sect);
    if (!rows.length && CUR.can_edit) rows = [{}];
    $.each(rows, function (i, s) { h += soft ? softRowHtml(i, s, ro, dis) : hardRowHtml(i, s, ro, dis); });
    h += '</tbody></table></div>';
    return h;
}

/** 整個 gsop 的編輯區：圖面（含發行日期）→ 軟體步驟 → 硬體步驟（檢驗項目由 itemsHtml 接在後面） */
function gsopHtml() {
    return '<div class="note-box">這一份是<b>標準作業流程 SOP</b>（特定料號 × 機台）。'
         + '列印時<b>左半邊</b>是下面挑的<b>圖面</b>與<b>檢驗項目</b>，<b>右半邊</b>是<b>軟體步驟</b>與<b>硬體步驟</b>；'
         + '表頭的加工機種就是上面綁定的機台，所以這裡不再另外填使用設備與預計工時。</div>'
         + drawBoxHtml() + gsopSectHtml('soft') + gsopSectHtml('hard');
}

/* ── 增刪列（共用檔 eg_input_rules.js 是**不帶參數**呼叫的，一律做成自己找表／自己取末列） ──
   ★ 這兩張表裡面還**巢狀**一張參數格小表（table.kvgrid），所以選擇器一律要寫成
     `#tblSoft > tbody > tr`。寫成 `#tblSoft tbody` 會連 10 個參數格的 tbody 一起選到，
     按一次 ↓ 就把步驟列塞進每一個參數格裡（實測踩到）。 */

/** 把「游標所在的那一列」正規化成步驟列——游標可能在參數格的小表裡 */
function gsopOwnRow(sel, $tr) {
    if (!$tr || !$tr.length) return $();
    var $own = $tr.closest(sel + ' > tbody > tr');
    return $own.length ? $own : $tr.parents(sel + ' > tbody > tr').first();
}
function gsopAdd(sel, soft, $tbody) {
    var $tb = $(sel + ' > tbody');
    if (!$tb.length || !CUR || !CUR.can_edit) return;
    $tb.append(soft ? softRowHtml($tb.children('tr').length, {}, '', '')
                    : hardRowHtml($tb.children('tr').length, {}, '', ''));
    renumber($tb);
}
function gsopDel(sel, $tr) {
    var $tb = $(sel + ' > tbody');
    if (!$tb.length) return;
    $tr = gsopOwnRow(sel, $tr);
    if (!$tr.length) $tr = $tb.children('tr').last();           // 不帶參數＝移除最後一列
    if ($tb.children('tr').length <= 1) return;
    $tr.remove(); renumber($tb);
}
function softAdd($tbody) { gsopAdd('#tblSoft', true, $tbody); }
function softDel($tr)    { gsopDel('#tblSoft', $tr); }
function hardAdd($tbody) { gsopAdd('#tblHard', false, $tbody); }
function hardDel($tr)    { gsopDel('#tblHard', $tr); }

$(document).on('click', '.gsop-grid .g-del', function () {
    gsopDel('#' + $(this).closest('table.gsop-grid').attr('id'), $(this).closest('tr'));
});
$(document).on('click', '.kv-add', function () {
    var $box = $(this).prev('.kvgrid');
    $box.find('tbody').append(kvRowHtml([], '', '', ssKeyLocked(), $box.find('table.kvgrid').data('step') || ''));
    $box.find('tbody tr').last().find('input').first().focus();
});
$(document).on('click', '.kv-del', function () {
    var $tb = $(this).closest('tbody');
    if ($tb.children('tr').length <= 1) { $tb.find('input').val(''); return; }
    $(this).closest('tr').remove();
});

/* 帶入機種範本：整段換掉，所以一定要先問一句（現場可能已經填了一半） */
$(document).on('click', '.g-tpl', function () {
    if (!CUR || !CUR.can_edit) return;
    var sect = $(this).data('sect');
    var lbl = sect === 'soft' ? '軟體步驟' : '硬體步驟';
    if (!confirm('要把「' + lbl + '」整段換成「' + (CUR.msop_models || []).join('、') + '」的機種範本嗎？\n\n'
               + '目前這一段已經填的內容會被取代（軟體步驟只會帶入參數名稱，數值留空給你填）。')) return;
    post('msop_apply', { ver_id: num(CUR.ver.ver_id), sect: sect, mode: 'replace' }, function (res) {
        if (!CUR.sects) CUR.sects = {};
        CUR.sects[sect] = res.steps || [];
        renderDoc();
        ssToast('已帶入 ' + num(res.applied) + ' 項' + lbl + '。');
    });
});

/* ── 收集 ── */
function collectKv($cell) {
    var out = [];
    $cell.find('.kvgrid > tbody > tr').each(function () {
        var row = [];
        $(this).children('td.kvk').each(function () {
            var $k = $(this), $v = $k.next('td.kvv');
            // 跨齒厚／跨銷徑那一格：型式、跨幾齒／銷徑、上下限或範圍
            if ($k.hasClass('kvspan')) {
                var st = $k.find('.kv-stv').val() || 'w';
                var vm = $v.find('.kv-vmv').val() || 'lim';
                row.push({ k: (st === 'p' ? '跨銷徑' : '跨齒厚'), p: '', st: st, vm: vm,
                           sn: $k.find('.kv-sn').val() || '',
                           v:  $v.find('.kv-v1').val() || '',
                           v2: $v.find('.kv-v2').val() || '' });
                return;
            }
            var k = $k.find('.kv-k').val() || '', pat = $k.find('.kv-p').val() || '';
            var slots = $v.find('.kv-s').map(function () { return $(this).val() || ''; }).get();
            var v = slots.length ? '' : ($v.find('.kv-v').val() || '');
            if (!$.trim(k) && !$.trim(v) && !slots.join('')) return;
            row.push({ k: k, p: pat, v: v, slots: slots });
        });
        if (row.length) out.push(row);
    });
    return out;
}
function collectSoft() {
    var out = [];
    $('#tblSoft > tbody > tr').each(function () {
        var $t = $(this);
        var nm = $t.find('.g-name').val() || '';
        var kv = collectKv($t.find('.g-kvcell'));
        if (gsIsNaStep(nm)) kv = gsKvFillNa(kv);     // 齒型/導程修整：沒填的一律帶 NA
        out.push({ step_name: nm, kv: kv, note: $t.find('.g-note').val() || '',
                   reaction_plan: $t.find('.i-react').val() || '' });
    });
    return out;
}
function collectHard() {
    var out = [];
    $('#tblHard > tbody > tr').each(function () {
        var $t = $(this);
        out.push({ step_name: $t.find('.g-name').val() || '',
                   step_text: $t.find('.g-text').val() || '',
                   note: $t.find('.g-note').val() || '',
                   reaction_plan: $t.find('.i-react').val() || '' });
    });
    return out;
}

/* ══════════════ 新增文件的「文件種類」卡 ══════════════
   2026-09-30 使用者回報：原本「表單版面」＋「適用範圍」兩個下拉要自己在腦中組合，
   而且三種 SOP 混在同一組欄位裡，選錯也看不出來（「混用反而很難用」）。
   改成一張一張明確的種類卡，點一下就把版面／適用範圍／版式三件事一起設定好。
   **卡片是由 SS_KINDS × SS_KIND_SCOPES × SS_LAYOUT_ALLOWED 現算出來的**，
   不是另外寫死一份清單——後端加一種版面或版式，這裡自動長出來（鐵律4）。 */

/** 這一張卡要顯示的說明；沒登記的組合一律回空字串（不編一個說明出來） */
function nTypeDesc(kind, scope, layout) {
    if (layout === 'gsop') return '紙本「標準作業流程 SOP」：左邊圖面＋檢驗項目，右邊軟體步驟＋硬體步驟。';
    if (kind === 'equip')   return scope === 'tool' ? '這一支量具怎麼操作。' : '這一台（型號）機器怎麼操作。';
    if (kind === 'process') {
        if (scope === 'machine') return '這個製程在這一型機台上怎麼做（不分料號）。';
        if (scope === 'tool')    return '這個製程要用到這一支量具時怎麼做。';
        if (scope === 'part')    return '這個料號的製程說明（逐步驟＋參考圖示）。';
        return '這個製程的通用做法，不分機台也不分料號。';
    }
    if (scope === 'part') return '這個料號要檢驗什麼、用什麼檢具、標準是多少。';
    return '不分料號的通用檢驗指導書。';
}

/** 卡片標題：版面名稱（適用範圍）；gsop 直接用它自己的名字，不要再掛「製造製程說明書」 */
function nTypeTitle(kind, scope, layout) {
    if (layout === 'gsop') return (SS_LAYOUTS && SS_LAYOUTS.gsop ? SS_LAYOUTS.gsop : '標準作業流程 SOP')
                                + '（特定料號 × 機台）';
    return (SS_KINDS[kind] ? SS_KINDS[kind].label : kind) + '（' + (SS_SCOPES[scope] || scope) + '）';
}

/** 這個版面在不在目前的分頁、而且有沒有填寫權限（與 kindOptions() 同一套判斷） */
function nTypeUsable(kind) {
    var d = SS_KINDS[kind];
    if (!d || d.tab !== TAB) return false;
    return d.tab === 'sip' ? !!SS_PERMS.canEditSip : !!SS_PERMS.canEditSop;
}

function nTypeList() {
    var out = [];
    $.each(SS_KINDS, function (kind, def) {
        if (!nTypeUsable(kind)) return;            // 不在這個分頁、或沒有填寫權限就不列出來
        // 新增只列 ss_kind_scopes_new() 放行的那幾種（既有文件仍可維持原本的適用範圍）
        var scopes = (window.SS_KIND_SCOPES_NEW && SS_KIND_SCOPES_NEW[kind])
                  || (window.SS_KIND_SCOPES && SS_KIND_SCOPES[kind]) || ['machine', 'tool', 'general', 'part'];
        $.each(scopes, function (i, scope) {
            var lays = (window.SS_LAYOUT_ALLOWED && SS_LAYOUT_ALLOWED[kind + '|' + scope]) || ['std'];
            $.each(lays, function (j, layout) {
                var nt = (window.SS_SCOPE_NOTE || {})[kind + '|' + scope] || null;
                out.push({ kind: kind, scope: scope, layout: layout,
                           title: nTypeTitle(kind, scope, layout),
                           desc: nTypeDesc(kind, scope, layout),
                           flag: (layout === 'std' && nt) ? nt.flag : '',
                           flagNote: (layout === 'std' && nt) ? nt.note : '',
                           as_no: def.as_no || '' });
            });
        });
    });
    return out;
}

function nTypeRender(sel) {
    var list = nTypeList(), h = '';
    $.each(list, function (i, t) {
        var on = sel && sel.kind === t.kind && sel.scope === t.scope && sel.layout === t.layout;
        h += '<div class="ntype' + (on ? ' on' : '') + (t.flag === 'warn' ? ' warn' : '')
           + '" data-kind="' + esc(t.kind) + '" data-scope="'
           + esc(t.scope) + '" data-layout="' + esc(t.layout) + '">'
           + '<div class="t">' + esc(t.title) + '</div>'
           + '<div class="d">' + esc(t.desc) + '</div>'
           + (t.flagNote ? '<div class="wn">⚠ ' + esc(t.flagNote) + '</div>' : '')
           + '<div class="as">' + esc(t.as_no) + '</div></div>';
    });
    $('#nTypeBox').html(h || '<div class="muted-help">目前沒有任何可以建立的文件種類（權限不足）。</div>');
    return list;
}

/** 選定一種文件種類：把兩個下拉一起設好，欄位顯示規則仍然走既有的 syncScope() */
function nTypePick(kind, scope, layout) {
    NEW = NEW || {};
    NEW.layout = layout || 'std';
    $('#nKind').val(kind);
    syncScope();                 // 會重建適用範圍下拉
    $('#nScope').val(scope);
    syncScopeFields();
    nTypeRender({ kind: kind, scope: scope, layout: NEW.layout });
    /* 兩個下拉留著但收起來——選錯種類時還是要有地方看得出「現在選的是什麼」，
       而且管理員偶爾需要手動改成清單以外的組合。 */
    $('.krow').toggle(!!(window.SS_SHOW_RAW_KIND));
}

$(document).on('click', '.ntype', function () {
    nTypePick($(this).data('kind'), $(this).data('scope'), String($(this).data('layout') || 'std'));
});
/* 手動改下拉時，卡片的選取狀態要跟著走，不然畫面會自相矛盾 */
$(document).on('change', '#nKind, #nScope', function () {
    var kind = $('#nKind').val(), scope = $('#nScope').val();
    var lays = (window.SS_LAYOUT_ALLOWED && SS_LAYOUT_ALLOWED[kind + '|' + scope]) || ['std'];
    if (lays.indexOf(NEW && NEW.layout) < 0) NEW.layout = lays[0] || 'std';
    nTypeRender({ kind: kind, scope: scope, layout: NEW.layout });
});

/* ══════════════ 設定 → 機種步驟範本 ══════════════
   硬體步驟與軟體步驟的項目本來就隨機種不同（同一顆「更換砂輪」，KX500 是
   「調整→更換序列→…」、LHG-3040 是「手輪→刀把進退→…」），所以逐機種維護一套。
   **改範本不會動到已經建立的文件**——範本只在建立文件或按「帶入機種範本」時複製過去。 */

var MSOP = { model: '', rows: { soft: [], hard: [] } };

function setPaneMsop(model) {
    api('msop_get', { model: model || '' }, function (res) {
        MSOP.model = res.model || '';
        MSOP.rows = { soft: [], hard: [] };
        $.each(res.rows || [], function (i, r) {
            (MSOP.rows[r.sect] || (MSOP.rows[r.sect] = [])).push(r);
        });
        var h = '<div class="note-box">這裡維護的是<b>標準作業流程 SOP</b>（料號 × 機台）的步驟範本。'
              + '建立文件時會依綁定的機台型號自動帶入，之後在文件裡改不會回頭影響範本，'
              + '<b>改這裡也不會動到已經建立的文件</b>。'
              + '軟體步驟的參數<b>可以連數值一起填＝這台機的預設值</b>，建立文件綁定機台時自動帶入，'
              + '現場仍可逐份修改（使用者 2026-10-01）；不想給預設值就只填參數名稱。</div>';
        h += '<div class="frm" style="margin-bottom:10px;"><label>機種型號</label><div class="wide">'
           + '<select id="msModel" data-eg-filter="輸入型號篩選…"><option value="">（請選機種型號）</option>';
        var seen = {};
        $.each(res.models || [], function (i, m) {
            seen[m.machine_model] = 1;
            h += '<option value="' + esc(m.machine_model) + '"' + (m.machine_model === MSOP.model ? ' selected' : '') + '>'
               + esc(m.machine_model) + '（軟 ' + num(m.soft_n) + '／硬 ' + num(m.hard_n) + '）</option>';
        });
        // 還沒建過範本的型號也要列得出來，不然新機種永遠建不了第一筆
        $.each(res.all_models || [], function (i, m) {
            var v = m.model || m.machine_model || m.value || '';
            if (!v || seen[v]) return;
            h += '<option value="' + esc(v) + '"' + (v === MSOP.model ? ' selected' : '') + '>'
               + esc(v) + '（尚未建立）</option>';
        });
        h += '</select></div></div>';
        h += '<div id="msBox"></div>';
        $('#setPane').html(h);
        msRender();
    });
}

function msSectHtml(sect) {
    var soft = sect === 'soft';
    var lbl = soft ? '軟體步驟' : '硬體步驟';
    var rows = MSOP.rows[sect] || [];
    var h = '<div class="sec"><h5>' + lbl
          + '<span class="muted-help">' + (soft ? '只填參數名稱（模數／螺旋角／跨齒厚…），一列最多三個'
                                                : '要點與備註會整段帶進文件') + '</span>'
          + ' <button class="btn btn-xs btn-warm-o ms-add" data-sect="' + sect + '">新增一項</button></h5>';
    if (!rows.length) h += '<div class="muted-help">這個機種還沒有' + lbl + '範本。</div>';
    $.each(rows, function (i, r) {
        h += '<div class="ms-row" data-sect="' + sect + '" data-i="' + i + '" style="border:1px solid var(--line);'
           + 'border-radius:4px;padding:6px 8px;margin-bottom:6px;">'
           + '<div style="display:flex;gap:6px;align-items:center;">'
           + '<input class="ms-name" value="' + esc(r.step_name || '') + '" data-eg-hint="項目名稱，例如 工件規格" style="width:200px;">'
           + '<span class="sp" style="flex:1;"></span>'
           + '<button class="btn btn-xs ms-up">↑</button> <button class="btn btn-xs ms-dn">↓</button> '
           + '<button class="btn btn-xs ms-rm">刪除</button></div>';
        if (soft) {
            h += '<div class="muted-help" style="margin:4px 0 2px;">參數名稱（一行一列，同一列用「、」分隔最多三個）；'
               + '要固定格式就寫「名稱=樣板」、用 <b>{}</b> 標出開放填的地方（例 <code>粗修砂=單趟{}mm/{}次/轉速{}rpm</code>）；'
               + '寫「名稱=值」則是這台機器的<b>預設值</b>，綁定機台時自動帶入、仍可手動改。</div>'
               + '<textarea class="ms-keys" style="width:100%;min-height:56px;border:1px solid var(--line);'
               + 'border-radius:4px;padding:4px 6px;font-size:12.5px;line-height:1.7;">'
               + esc(msKeysText(r.kv || [])) + '</textarea>';
        } else {
            h += '<textarea class="ms-text" style="width:100%;min-height:56px;border:1px solid var(--line);'
               + 'border-radius:4px;padding:4px 6px;font-size:12.5px;line-height:1.7;" '
               + 'data-eg-hint="要點，一行一個動作">' + esc(r.step_text || '') + '</textarea>';
        }
        h += '<textarea class="ms-note" style="width:100%;min-height:40px;margin-top:4px;border:1px solid var(--line);'
           + 'border-radius:4px;padding:4px 6px;font-size:12px;line-height:1.7;" '
           + 'data-eg-hint="備註（選填）">' + esc(r.note || '') + '</textarea></div>';
    });
    h += '<button class="btn btn-sm btn-warm ms-save" data-sect="' + sect + '">儲存' + lbl + '範本</button></div>';
    return h;
}

/** 參數名稱 ⇄ 文字：一行一列，同一列以「、」分隔（現場就是這樣念的） */
function msKeysText(kv) {
    var lines = [];
    $.each(kv || [], function (i, row) {
        var ks = [];
        $.each(row || [], function (j, p) {
            if (!p) return;
            var k = p.k || '', pat = p.p || '', v = p.v || '';
            if (!k && !pat && !v) return;
            ks.push(k + (pat ? '=' + pat : (v ? '=' + v : '')));
        });
        if (ks.length) lines.push(ks.join('、'));
    });
    return lines.join(String.fromCharCode(10));
}
/* 每一格可以寫「名稱」「名稱=值樣板」或「名稱=預設值」：
   樣板用 {} 標出開放填的地方（例 粗修砂=單趟{}mm/{}次/轉速{}rpm），固定文字在文件上不給改；
   沒有 {} 就當成這台機器的預設值，綁定機台時自動帶入、仍可手動改（使用者 2026-09-30）。
   名稱可留空（只寫 =樣板），用在「磨削參數II 要並排兩個填入欄位」那種情況。 */
function msTextKeys(t) {
    var out = [];
    $.each(String(t || '').split(/\r?\n/), function (i, line) {
        var row = [];
        $.each(line.split(/[、,，]/), function (j, cell) {
            cell = $.trim(cell);
            if (!cell || row.length >= 3) return;
            var eq = cell.indexOf('=');
            var k = eq >= 0 ? $.trim(cell.substring(0, eq)) : cell;
            var rest = eq >= 0 ? $.trim(cell.substring(eq + 1)) : '';
            if (rest && rest.indexOf('{') >= 0) row.push({ k: k, p: rest, v: '' });
            else row.push({ k: k, p: '', v: rest });
        });
        if (row.length) out.push(row);
    });
    return out;
}

function msRender() {
    if (!MSOP.model) { $('#msBox').html('<div class="muted-help">請先在上面選一個機種型號。</div>'); return; }
    $('#msBox').html(msSectHtml('soft') + msSectHtml('hard'));
}
function msCollect(sect) {
    var out = [];
    $('.ms-row[data-sect="' + sect + '"]').each(function () {
        var $r = $(this);
        out.push({ step_name: $r.find('.ms-name').val() || '',
                   kv: sect === 'soft' ? msTextKeys($r.find('.ms-keys').val()) : [],
                   step_text: sect === 'hard' ? ($r.find('.ms-text').val() || '') : '',
                   note: $r.find('.ms-note').val() || '' });
    });
    return out;
}
function msSync() { $.each(['soft', 'hard'], function (i, s) { if ($('.ms-row[data-sect="' + s + '"]').length) MSOP.rows[s] = msCollect(s); }); }

$(document).on('change', '#msModel', function () { setPaneMsop($(this).val()); });
$(document).on('click', '.ms-add', function () {
    var s = $(this).data('sect'); msSync();
    (MSOP.rows[s] || (MSOP.rows[s] = [])).push({ step_name: '', kv: [], step_text: '', note: '' });
    msRender();
});
$(document).on('click', '.ms-rm', function () {
    var $r = $(this).closest('.ms-row'), s = $r.data('sect'), i = num($r.attr('data-i'));
    msSync(); MSOP.rows[s].splice(i, 1); msRender();
});
$(document).on('click', '.ms-up, .ms-dn', function () {
    var $r = $(this).closest('.ms-row'), s = $r.data('sect'), i = num($r.attr('data-i'));
    var j = $(this).hasClass('ms-up') ? i - 1 : i + 1;
    msSync();
    if (j < 0 || j >= MSOP.rows[s].length) return;
    var t = MSOP.rows[s][i]; MSOP.rows[s][i] = MSOP.rows[s][j]; MSOP.rows[s][j] = t;
    msRender();
});
$(document).on('click', '.ms-save', function () {
    var s = $(this).data('sect');
    if (!MSOP.model) { alert('請先選機種型號。'); return; }
    post('msop_save', { model: MSOP.model, sect: s, rows: JSON.stringify(msCollect(s)) }, function (res) {
        ssToast('已儲存 ' + num(res.saved) + ' 項' + (s === 'soft' ? '軟體步驟' : '硬體步驟') + '範本。'
              + '（已建立的文件不受影響）');
        setPaneMsop(MSOP.model);
    });
});

/* ══════════════ 標題鎖 ＋ 檢驗項目固定擔當者 ＋ BOM 製程挑選 ══════════════
   2026-09-30 使用者交辦：
   ①「要點」上面那一排是標題（砂輪外徑、螺旋角…），由範本帶入，**平常不給改**；
     要改按「要點」右側的鎖頭、輸入本人密碼才解鎖，改了只影響這一份文件、不動範本。
   ② 硬體步驟同樣要鎖。
   ③ SOP 特定料號的檢驗項目擔當者固定「生產」、隱藏檢驗頻率欄。
   ④ 製程改成從「這個料號的 BOM 上出現過的製程」挑。 */

/** 目前這一版的標題有沒有鎖住（解鎖 30 分鐘，由後端 ss_unlock_valid 認定） */
function ssKeyLocked() { return !(CUR && num(CUR.key_unlocked) === 1); }

$(document).on('click', '.g-lock', function () {
    if (!CUR || !CUR.can_edit) return;
    if (!ssKeyLocked()) {                       // 已解鎖 → 點一下立刻鎖回去（不必再驗密碼）
        CUR.key_unlocked = 0; renderDoc();
        ssToast('標題已重新鎖上。');
        return;
    }
    var pw = prompt('要修改「標題」（參數名稱／硬體步驟的名稱與要點）請輸入您本人的登入密碼。\n\n'
                  + '解鎖後 30 分鐘內都可以改；改的內容只會影響這一份文件，不會動到機種範本。');
    if (pw === null || $.trim(pw) === '') return;
    post('ss_unlock', { ver_id: num(CUR.ver.ver_id), password: pw }, function (res) {
        CUR.key_unlocked = 1; renderDoc();
        ssToast('已解鎖，' + num(res.minutes) + ' 分鐘內可以修改標題。');
    });
});

/* ── 檢驗項目：gsop 的擔當者固定、頻率欄隱藏 ── */
$(document).on('ss:items-rendered', function () { ssGsopItemTweak(); });

/**
 * 把檢驗項目表調成標準作業流程SOP 的樣子。
 * **用 CSS 隱藏而不是把欄位拿掉**（使用者：請隱藏，避免後續需要）——欄位與資料都還在，
 * 之後要恢復只要把這一段拿掉即可。
 */
function ssGsopItemTweak() {
    if (!ssIsGsop()) return;
    var $t = $('#tblItems');
    if (!$t.length) return;
    // 找出「檢驗頻率」是第幾欄，整欄（表頭＋每一列）隱藏
    var idx = -1;
    $t.find('thead th').each(function (i) { if ($.trim($(this).text()) === '檢驗頻率') idx = i; });
    if (idx >= 0) {
        $t.find('thead tr').each(function () { $(this).children().eq(idx).hide(); });
        $t.find('tbody tr').each(function () { $(this).children().eq(idx).hide(); });
    }
    // 擔當者固定「生產」：下拉選好、停用，並附一個 hidden 讓 collectItems 仍讀得到值
    var own = num(CUR.fixed_owner_dept);
    if (own > 0) {
        $t.find('tbody tr').each(function () {
            var $s = $(this).find('.i-own');
            if (!$s.length) return;
            $s.val(String(own));
            if (!$s.prop('disabled')) {
                $s.prop('disabled', true).attr('title', '標準作業流程 SOP 的擔當者固定為「生產」');
                // disabled 的 select 在 collectItems 仍讀得到 val()，所以不必另外補 hidden
            }
        });
    }
}

/* ── 製程：從這個料號的 BOM 挑 ── */

/** 把 BOM 製程做成「挑一個加一個」的下拉（沒有 BOM 紀錄時呼叫端退回打字搜尋） */
function bomProcSelHtml(list) {
    var h = '<select id="fProcSel" data-eg-filter="輸入製程名稱或編號篩選…" style="width:100%;">'
          + '<option value="">＋ 加入製程…</option>';
    $.each(list || [], function (i, p) {
        h += '<option value="' + num(p.process_no) + '" data-nm="' + esc(p.name) + '">'
           + esc(p.name) + '　#' + num(p.process_no) + '（' + num(p.bom_n) + ' 張製令）</option>';
    });
    return h + '</select>';
}

$(document).on('change', '#fProcSel', function () {
    var v = $(this).val() || '';
    if (!v) return;
    ssProcAdd('f', v, $(this).find('option:selected').data('nm'));
    $(this).val('');
    ssProcAfter('f');
});

/* 標準作業流程SOP：把檢驗項目整段換成「這個料號製程」的預設項目（使用者 2026-09-30）。
   **整段取代所以一定要先問一句**——匯進來的那幾份裡有從紙本抓到的實際上下限。 */
var NLNL = String.fromCharCode(10) + String.fromCharCode(10);
$(document).on('click', '#btnResetTpl', function () {
    if (!CUR || !CUR.can_edit) return;
    if (!confirm('要把「檢驗項目」整段換成製程「' + (CUR.doc.proc_name || '') + '」的預設項目嗎？' + NLNL
               + '目前表上已經填的內容（含上下限）會被取代，這個動作無法復原。')) return;
    post('items_default_apply', { ver_id: num(CUR.ver.ver_id) }, function (res) {
        ssToast('已帶入 ' + num(res.applied) + ' 個檢驗項目。');
        openDoc(num(CUR.ver.ver_id));
    });
});

/* 切換「這一組預設值給哪一種文件用」——兩套各自獨立，切過去看到的是另一套的內容 */
$(document).on('click', '.tpl-use', function () {
    var u = $(this).data('use');
    if (u === TPL_USE) return;
    var pno = num($('#tplProcNo').val());
    tplGuardLeave(function () { TPL_USE = u; setPaneTpl(pno); });
});

/* ══════════════ 參數格的 Enter：**直向**跳格 ══════════════
   使用者 2026-09-30：「軟體步驟 輸入欄位按下 ENTER 時應該自動往下跳到下面的欄位，
   都跳完才往右側同項次第一格跳。」
   共用檔 eg_input_rules.js 的規則 3 是照 DOM 順序（橫向：模數→螺旋角→跨齒厚）跳，
   但參數格是一欄一個參數、一列一組，現場是**照著同一欄由上往下填**的。
   所以這裡在**捕獲階段**先接手（共用檔掛在 document 的冒泡階段），
   只在參數格裡改成直向；跳到最後一格就不攔，交回共用規則往下一個欄位走。 */

/** 這張參數格裡的所有輸入框，依「先同一欄由上往下、再換下一欄」排好 */
function kvColumnOrder($grid) {
    var rows = $grid.children('tbody').children('tr').get();
    var maxCol = 0;
    var cells = [];        // cells[col][row] = [input, input…]
    $.each(rows, function (ri, tr) {
        var $vs = $(tr).children('td.kvv');
        if ($vs.length > maxCol) maxCol = $vs.length;
        $vs.each(function (ci) {
            var list = $(this).find('input.kv-s, input.kv-v').get();
            if (!list.length) return;
            cells[ci] = cells[ci] || [];
            cells[ci][ri] = list;
        });
    });
    var out = [];
    for (var c = 0; c < maxCol; c++) {
        var col = cells[c] || [];
        for (var r = 0; r < col.length; r++) {
            if (!col[r]) continue;
            for (var k = 0; k < col[r].length; k++) out.push(col[r][k]);
        }
    }
    return out;
}

document.addEventListener('keydown', function (e) {
    if (e.key !== 'Enter' && e.keyCode !== 13) return;
    var el = e.target;
    if (!el || !el.classList) return;
    if (!el.classList.contains('kv-s') && !el.classList.contains('kv-v')) return;
    var $g = $(el).closest('table.kvgrid');
    if (!$g.length) return;
    var order = kvColumnOrder($g);
    var i = order.indexOf(el);
    if (i < 0 || i + 1 >= order.length) return;    // 最後一格：不攔，讓共用規則帶去下一個欄位
    e.preventDefault();
    e.stopPropagation();
    var nx = order[i + 1];
    nx.focus();
    try { nx.select(); } catch (err) {}
}, true);

/* ══════════ 表單日期防呆（使用者 2026-10-01）══════════
   · 比今天晚 → 黃字提醒，仍然存得進去（現場會先把明天要用的建好）
   · 超過「今天 + 5 個工作天」→ 紅字並擋下存檔（多半是年份打錯）
   · 今天或更早 → 不囉嗦（補歷史紙本是正常作業）
   工作天的上限由後端 ss_form_date_check() 算（依行事曆的假日與補班日），
   前端只拿它回來的 limit 做即時比對，**存檔時後端會用同一支再擋一次**（鐵律8）。 */
var SS_DATE_LIMIT = (window.SS_DATE_LIMIT_INIT || '');   // 開文件時會再以該文件回傳的為準
function ssDateState(v) {
    v = $.trim(v || '');
    if (!/^\d{4}-\d{2}-\d{2}$/.test(v)) return { level: '', msg: '' };
    var today = (window.SS_TODAY || '');
    if (!today || v <= today) return { level: '', msg: '' };
    if (SS_DATE_LIMIT && v > SS_DATE_LIMIT) {
        return { level: 'error', msg: '表單日期不可以超過今天往後 5 個工作天（'
               + (window.egFmtDate ? egFmtDate(SS_DATE_LIMIT) : SS_DATE_LIMIT) + '）。請確認年份月份有沒有打錯。' };
    }
    return { level: 'warn', msg: '這是未來日期（今天 '
           + (window.egFmtDate ? egFmtDate(today) : today) + '），確定要先建起來就繼續，打錯請改掉。' };
}
/** 把提示畫在日期欄下面；回傳 true＝可以存檔 */
function ssDateHint($input, boxId) {
    var st = ssDateState($input.val());
    var $b = $('#' + boxId);
    if (!$b.length) { $b = $('<div id="' + boxId + '" style="margin-top:3px;font-size:12px;"></div>'); $input.after($b); }
    if (!st.level) { $b.text('').hide(); $input.css('border-color', ''); return true; }
    $b.text((st.level === 'error' ? '✘ ' : '⚠ ') + st.msg)
      .css('color', st.level === 'error' ? 'var(--coral)' : '#B4560A').show();
    $input.css('border-color', st.level === 'error' ? 'var(--coral)' : '#E6A23C');
    return st.level !== 'error';
}
$(document).on('input change', '#fDate', function () { ssDateHint($(this), 'fDateHint'); });
$(document).on('input change', '#nDate', function () { ssDateHint($(this), 'nDateHint'); });

/* ══════════ 新增跳窗：從 BOM 製程挑 ══════════ */
function nProcPick(list) {
    var $wrap = $('#nProc').closest('.ac-wrap');
    if (!$wrap.length) return;
    if (!list.length) {                       // 查不到製令 → 還原成打字搜尋
        $('#nProcBom').prev('.eg-filter-box').remove();
        $('#nProcBom, #nProcBomHint').remove();
        $wrap.show();
        return;
    }
    $wrap.hide();                             // 有 BOM 製程就不給自由打字（打錯對不到製程主檔）
    var h = '<select id="nProcBom" data-eg-filter="輸入製程名稱或編號篩選…" style="width:100%;">'
          + '<option value="">＋ 加入製程…</option>';
    var inList = {};
    $.each(list, function (i, p) {
        inList[num(p.process_no)] = 1;
        h += '<option value="' + num(p.process_no) + '" data-nm="' + esc(p.name) + '"'
           + '>' + esc(p.name) + '　#' + num(p.process_no) + '（' + num(p.bom_n) + ' 張製令）</option>';
    });
    h += '</select>';
    /* 清單沒變就不重建：重建會讓打字篩選框（插在下拉前面）越長越多 */
    var sig = $.map(list, function (p) { return num(p.process_no); }).join(',');
    if ($('#nProcBom').attr('data-sig') !== sig) {
        $('#nProcBom').prev('.eg-filter-box').remove();
        $('#nProcBom').remove();
        $wrap.after(h);
        $('#nProcBom').attr('data-sig', sig);
    }
    if (!$('#nProcBomHint').length) {
        $('#nProcBom').after('<div id="nProcBomHint" class="muted-help">'
            + '清單就是這個料號的製令上實際跑過的製程（括號是幾張製令）；可以加好幾個。</div>');
    }
    // 換了料號：不在新料號 BOM 上的舊選擇拿掉
    var keep = $.grep(SSPROC.n, function (p) { return inList[num(p.no)]; });
    if (keep.length !== SSPROC.n.length) { SSPROC.n = keep; ssProcRender('n'); probe(); }
}
$(document).on('change', '#nProcBom', function () {
    var v = $(this).val() || '';
    if (!v) return;
    ssProcAdd('n', v, $(this).find('option:selected').data('nm'));
    $(this).val('');
    probe();
});

/* ══════════════ 跨齒厚 ⇄ 跨銷徑、上下限 ⇄ 範圍 ══════════════
   使用者 2026-09-30／10-01：
   · 跨齒厚欄位點一下切換 跨齒厚／跨銷徑，旁邊一個小欄位填跨幾齒或銷徑
   · 切成跨銷徑時左邊自動帶**不可刪除**的 Ø（所以 Ø 是畫出來的文字、不在輸入框裡）
   · 右邊的值有「上下限」與「範圍」兩種，一樣點一下切換
   · 這幾個都是**這一份文件自己的資料，不必解鎖**（解鎖管的是範本帶進來的標題文字）
   列印時：上下限上下兩行顯示、範圍用 ?~? 顯示（見 sop_sip_print.php 的 gsSpan()）。 */

function kvSpanCell(p, ro) {
    var st = (p.st === 'p') ? 'p' : 'w';
    var vm = (p.vm === 'rng') ? 'rng' : 'lim';
    var dis = ro ? ' disabled' : '';
    // 標題在上、輸入框在下（使用者 2026-10-01：「跨齒厚(5齒)」擠成一行很難看）
    var h = '<td class="kvk kvspan"><div class="spk">'
          + '<button type="button" class="kv-st"' + dis + ' title="點一下切換 跨齒厚／跨銷徑">'
          + (st === 'p' ? '跨銷徑' : '跨齒厚') + '</button>'
          + '<div class="spln">'
          + (st === 'p' ? '<span class="spfx">Ø</span>' : '')
          + '<input class="kv-sn" value="' + esc(p.sn || '') + '"' + ro + '>'
          + (st === 'p' ? '' : '<span class="spfx">齒</span>')
          + '</div>'
          + '<input type="hidden" class="kv-stv" value="' + st + '">'
          + '</div></td>';
    h += '<td class="kvv kvspanv"><div class="spv">'
       + '<button type="button" class="kv-vm"' + dis + ' title="點一下切換 上下限／範圍">'
       + (vm === 'rng' ? '範圍' : '上下限') + '</button>'
       + (vm === 'rng'
           ? ('<div class="spln"><input class="kv-v1" value="' + esc(p.v || '') + '"' + ro + '>'
              + '<span class="spfx">~</span>'
              + '<input class="kv-v2" value="' + esc(p.v2 || '') + '"' + ro + '></div>')
           : ('<div class="spln"><span class="lb">上限</span>'
              + '<input class="kv-v1" value="' + esc(p.v || '') + '"' + ro + '></div>'
              + '<div class="spln"><span class="lb">下限</span>'
              + '<input class="kv-v2" value="' + esc(p.v2 || '') + '"' + ro + '></div>'))
       + '<input type="hidden" class="kv-vmv" value="' + vm + '">'
       + '</div></td>';
    return h;
}

/** 只重畫這一格（不要整頁重畫——使用者正在打字的其他欄位會被洗掉） */
function kvSpanRedraw($kcell, patch) {
    var $v = $kcell.next('td.kvv');
    var cur = {
        st: $kcell.find('.kv-stv').val() || 'w',
        sn: $kcell.find('.kv-sn').val() || '',
        vm: $v.find('.kv-vmv').val() || 'lim',
        v:  $v.find('.kv-v1').val() || '',
        v2: $v.find('.kv-v2').val() || ''
    };
    $.extend(cur, patch || {});
    var ro = CUR && CUR.can_edit ? '' : ' readonly';
    var $tmp = $('<tr>' + kvSpanCell(cur, ro) + '</tr>');
    $kcell.replaceWith($tmp.children('td.kvk'));
    $v.replaceWith($tmp.children('td.kvv'));
}

$(document).on('click', '.kv-st', function () {
    if (!CUR || !CUR.can_edit) return;
    var $k = $(this).closest('td.kvk');
    var next = ($k.find('.kv-stv').val() === 'p') ? 'w' : 'p';
    kvSpanRedraw($k, { st: next });
    gsSpanSyncAll(1);                 // 換量測型式＝檢驗方法與檢具都要跟著換
    DIRTY = true;
});
$(document).on('click', '.kv-vm', function () {
    if (!CUR || !CUR.can_edit) return;
    var $v = $(this).closest('td.kvv');
    var next = ($v.find('.kv-vmv').val() === 'rng') ? 'lim' : 'rng';
    kvSpanRedraw($v.prev('td.kvk'), { vm: next });
    gsSpanSyncAll(1);
    DIRTY = true;
});

/* ══════════════ 根徑（齒根徑）自動計算建議 ══════════════
   使用者 2026-09-30：「軟體步驟可以仿照齒輪計算工具自動計算根徑嗎? 要增加轉位係數欄位」

   **刻意只「建議」不自動填**：拿 8 份紙本實際驗算過，只有 2 份的根徑與公式算出來的
   完全相同（KKYC58207901 x≈0.4667、NM4401-51 x=0.4），其餘 6 份都對不起來——
   現場的根徑常常是依客戶圖面直接給的、或是用不同的齒根係數。
   自動覆蓋等於把圖面上的正確值換成算出來的值，而且沒有人會發現。
   所以：算得出來就在欄位底下顯示一行建議，**點了才填**，已經有值的要再確認一次。

   公式一律呼叫共用庫 EGGear（resource/js/eg_gear_calc.js），不在這裡再抄一份。 */

var GS_GK = {                      // 欄位名稱的別名（紙本上寫法不一）
    mn:   ['模數', '法向模數', 'mn'],
    z:    ['齒數', 'z'],
    an:   ['壓力角', '法向壓力角'],
    beta: ['螺旋角', '螺旋角度'],
    x:    ['轉位係數', '轉位係'],
    da:   ['外徑', '齒頂圓直徑', '齒頂圓'],
    df:   ['根徑', '齒根徑', '齒根圓直徑']
};

/** 把一張參數格的每一格讀成 {k, $k, $v}（跨齒厚那種特別格沒有 kv-k，k 會是空字串） */
function gsKvCells($grid) {
    var out = [];
    $grid.find('td.kvk').each(function () {
        var $k = $(this);
        out.push({ k: $.trim($k.find('.kv-k').val() || ''), $k: $k, $v: $k.next('td.kvv') });
    });
    return out;
}
function gsPick(cells, names) {
    var i, j;
    for (i = 0; i < cells.length; i++) for (j = 0; j < names.length; j++)
        if (cells[i].k === names[j]) return cells[i];
    for (i = 0; i < cells.length; i++) for (j = 0; j < names.length; j++)
        if (cells[i].k && cells[i].k.indexOf(names[j]) >= 0) return cells[i];
    return null;
}
/** 這一格目前的值（有填空樣板時把各小格串起來） */
function gsCellVal(c) {
    if (!c) return '';
    var $s = c.$v.find('.kv-s');
    if ($s.length) return $.trim($s.map(function () { return $(this).val() || ''; }).get().join(''));
    return $.trim(c.$v.find('.kv-v').val() || '');
}
function gsCellInput(c) {
    var $s = c.$v.find('.kv-s');
    return $s.length ? $s.first() : c.$v.find('.kv-v').first();
}
function gsHintHtml(val, why) {
    return '<div class="dfhint">建議 <b title="點一下填入">' + esc(String(val)) + '</b>'
         + (why ? '<span class="muted-help">（' + esc(why) + '）</span>' : '') + '</div>';
}

/** 重算一張參數格的建議值 */
function gsGearHint($grid) {
    $grid.find('.dfhint').remove();
    if (!window.EGGear || !CUR || !CUR.can_edit) return;
    var cells = gsKvCells($grid);
    var cMn = gsPick(cells, GS_GK.mn), cZ = gsPick(cells, GS_GK.z);
    if (!cMn || !cZ) return;
    var mn = gsCellVal(cMn), z = gsCellVal(cZ);
    if (mn === '' || z === '') return;

    var cAn = gsPick(cells, GS_GK.an), cB = gsPick(cells, GS_GK.beta);
    var cX  = gsPick(cells, GS_GK.x),  cDa = gsPick(cells, GS_GK.da), cDf = gsPick(cells, GS_GK.df);
    var an = cAn ? gsCellVal(cAn) : '', beta = cB ? gsCellVal(cB) : '';
    var xs = cX ? gsCellVal(cX) : '',   da = cDa ? gsCellVal(cDa) : '';

    // ── 轉位係數沒填、但圖面給了外徑 → 回推一個建議值 ──
    var xUse = xs, why = '';
    if (xs === '' && da !== '') {
        var xr = EGGear.solveX({ mn: mn, z: z, beta: beta, da: da });
        if (xr !== null) {
            xUse = xr; why = '由外徑 ' + da + ' 回推';
            if (cX) cX.$v.append(gsHintHtml(xr, '由外徑 ' + da + ' 回推'));
        }
    }
    // ── 根徑 ──
    if (!cDf) return;
    var r = EGGear.basic({ mn: mn, z: z, alpha_n: an, beta: beta, x: xUse });
    if (!r || r.df === null) return;
    var df = EGGear.round(r.df, 3);
    var cur = gsCellVal(cDf);
    if (cur !== '' && Math.abs(parseFloat(cur) - df) < 0.0005) return;   // 已經相同就不囉嗦
    cDf.$v.append(gsHintHtml(df, why || ('模數 ' + mn + '×齒數 ' + z + (xUse !== '' ? '，轉位 ' + xUse : ''))));
}
function gsGearHintAll() {
    if (!ssIsGsop()) return;
    $('#tblSoft > tbody > tr').each(function () {
        $(this).find('table.kvgrid').each(function () { gsGearHint($(this)); });
    });
}

/* 改了任何一格就重算（只重算那一張格，不動使用者正在打字的其他欄位） */
$(document).on('input change', 'table.kvgrid input', function () {
    var $g = $(this).closest('table.kvgrid');
    if ($g.length) gsGearHint($g);
});
/* 點建議值才填——**絕不自動覆蓋**，已經有值的再問一次 */
$(document).on('click', '.dfhint b', function () {
    if (!CUR || !CUR.can_edit) return;
    var $cell = $(this).closest('td.kvv');
    var $in = $cell.find('.kv-s').first();
    if (!$in.length) $in = $cell.find('.kv-v').first();
    if (!$in.length) return;
    var v = $.trim($(this).text());
    if ($.trim($in.val() || '') !== '' && !confirm('這一格已經有值（' + $in.val() + '），要換成 ' + v + ' 嗎？')) return;
    $in.val(v).trigger('change');
    DIRTY = true;
});

/* ══════════ 設定頁：跨齒厚／跨銷徑的預設檢驗方法 ══════════ */
function spanMethodSel(k, cur, res) {
    var h = '<select id="spMth_' + k + '" data-eg-filter="輸入檢驗方法篩選…"><option value="">（不自動帶）</option>';
    $.each(((res.methods || {}).list) || [], function (i, m) {
        var v = num(m.tool_type_id) ? ('t:' + num(m.tool_type_id)) : ('x:' + m.text);
        var sel = num(m.tool_type_id) ? (num(m.tool_type_id) === num(cur.tt))
                                      : (!num(cur.tt) && String(m.text) === String(cur.text || ''));
        h += '<option value="' + esc(v) + '"' + (sel ? ' selected' : '') + '>' + esc(m.text)
           + (num(m.tool_type_id) ? '' : '（自建）') + '</option>';
    });
    return h + '</select>';
}
function spanMethodVal(k) {
    var v = $('#spMth_' + k).val() || '';
    if (v.indexOf('t:') === 0) return { tt: num(v.substring(2)), text: '' };
    if (v.indexOf('x:') === 0) return { tt: 0, text: v.substring(2) };
    return { tt: 0, text: '' };
}

/* ══════════ 軟體步驟的跨齒厚／跨銷徑 → 檢驗項目第一列 ══════════
   使用者 2026-10-01：「SOP 綁定料號會有兩處都有跨齒跟跨銷相關資料，應該在軟體那輸入過後，
   下方檢驗項目第一項自動帶入相關資料包含上下限或數值範圍…量具編號也要可以自動對應出來，
   因為量具都有設定規格」。

   **同一件事只在軟體步驟填一次**，檢驗項目那一列跟著走（兩邊各填一次遲早對不起來）。
   仍然可以人工改：`force=0`（開啟文件、改數值）只補空的；`force=1`（**使用者自己按了切換鈕**）
   才覆蓋——那是他明確表示「這一列換成另一種量測方式」。 */

/** 讀軟體步驟裡那一格的跨齒厚／跨銷徑設定；沒有就回 null */
function gsSpanRead() {
    var out = null;
    $('#tblSoft > tbody > tr').each(function () {
        if (out) return;
        var $k = $(this).find('td.kvspan').first();
        if (!$k.length) return;
        var $v = $k.next('td.kvv');
        out = { st: $k.find('.kv-stv').val() || 'w', sn: $.trim($k.find('.kv-sn').val() || ''),
                vm: $v.find('.kv-vmv').val() || 'lim',
                v1: $.trim($v.find('.kv-v1').val() || ''), v2: $.trim($v.find('.kv-v2').val() || '') };
    });
    return out;
}
/** 檢驗項目裡哪一列是跨齒厚／跨銷徑那一列（管理重點開頭就認得出來） */
function gsSpanItemRow() {
    var $hit = null;
    $('#tblItems tbody tr').each(function () {
        if ($hit) return;
        var $t = $(this);
        var txt = ($t.find('.i-ctrl-pat').val() || '') + ' ' + ($t.find('.i-ctrl').val() || '')
                + ' ' + $t.find('.lk-fix').map(function () { return $(this).text(); }).get().join('');
        if (/跨齒|跨銷|跨珠|跨梢/.test(txt)) $hit = $t;
    });
    return $hit;
}
function gsSpanSyncAll(force) {
    if (!ssIsGsop() || !CUR || !CUR.can_edit) return;
    var sp = gsSpanRead(); if (!sp) return;
    var $tr = gsSpanItemRow(); if (!$tr || !$tr.length) return;

    /* ── 管理重點：跨齒厚(?齒) ⇄ 跨銷徑Ø? ── */
    var pat = (sp.st === 'p') ? '跨銷徑Ø{銷徑}' : '跨齒厚({跨幾齒}齒)';
    var $pat = $tr.find('.i-ctrl-pat');
    if ($pat.length) {
        /* **型式沒換就不要動原本的樣板**——預設項目寫的是「跨齒厚({}齒)」，
           只因為提示字不一樣就重寫，會讓每一份文件都跟預設項目長得不一樣（而且看不出差在哪）。 */
        var cp = $pat.val() || '';
        var okNow = (sp.st === 'p') ? /^跨(銷|珠|梢)/.test(cp) : /^跨齒/.test(cp);
        if (!okNow) {
            // 型式換了就要整格重畫（固定文字是畫出來的，不是輸入框）
            var ro = CUR.can_edit ? '' : ' readonly';
            $tr.children('td').eq(1).html(lockedCell('i-ctrl', pat, '', ro));
            $tr.attr('data-lc', 1);
        }
        var $slot = $tr.find('.i-ctrl-slot').first();
        if ($slot.length && (force || $.trim($slot.val() || '') === '') && sp.sn !== '') $slot.val(sp.sn);
    }
    /* ── 上下限／範圍 ── */
    var up = $tr.find('.i-up'), lo = $tr.find('.i-lo');
    var a = sp.v1, b = sp.v2;                    // 上下限：v1＝上限、v2＝下限
    if (sp.vm === 'rng') {                       // 範圍 起~迄：大的當上限、小的當下限
        var na = parseFloat(sp.v1), nb = parseFloat(sp.v2);
        if (isFinite(na) && isFinite(nb)) { a = String(Math.max(na, nb)); b = String(Math.min(na, nb)); }
        else { a = sp.v2; b = sp.v1; }
    }
    if (up.length && (force || $.trim(up.val() || '') === '')) up.val(a);
    if (lo.length && (force || $.trim(lo.val() || '') === '')) lo.val(b);

    /* ── 檢驗方法（管理員設定的那一個） ── */
    var sm = (CUR.span_methods || {})[sp.st] || {};
    var $m = $tr.find('.i-mth');
    if ($m.length && (sm.text || '')) {
        var curM = $.trim($m.val() || '');
        if (force || curM === '') {
            $m.val(sm.text);
            if (($m.val() || '') !== sm.text) {   // 清單裡沒有就補一個選項，不要安靜地選不到
                $m.append('<option value="' + esc(sm.text) + '" data-tt="' + num(sm.tt) + '">' + esc(sm.text) + '</option>')
                  .val(sm.text);
            }
            $tr.attr('data-tt', num(sm.tt) || num($m.find('option:selected').data('tt')));
        }
    }
    /* **data-tt 一律跟著目前選到的方法重算**：舊文件存的 tool_type_id 是 0，
       不重算的話量具永遠對應不出來，而且畫面上完全看不出為什麼（實測踩到）。 */
    if (!force && toolIsCat($tr)) return;       // 只指定大類的列，不自動代入編號
    if ($m.length) {
        var tt0 = num($m.find('option:selected').data('tt'));
        if (tt0) $tr.attr('data-tt', tt0);
    }
    gsToolAuto($tr, force);
}

/** 依量測值自動對應量具（量程涵蓋得到、範圍最小的那一支） */
function gsToolAuto($tr, force) {
    var tt = num($tr.attr('data-tt'));
    if (!tt) return;
    /* 量測值＝品質特性那一格的數字（紙本上的標稱值，例 34.7521）。
       沒填標稱值時改用上下限的中間值——紙本上有兩種寫法：
       上下限直接寫絕對尺寸（21.836／21.812）或寫偏差（-0.005／-0.015）。
       偏差那種算出來是負的，量程比對自然對不到任何一支，不會亂挑。 */
    var q = $.trim($tr.find('.i-q').val() || ($tr.find('.i-q-slot').map(function () { return $(this).val() || ''; }).get().join('')));
    var mv = (q.match(/-?\d+(\.\d+)?/) || [])[0];
    if (mv === undefined) {
        var hu = parseFloat($tr.find('.i-up').val()), hl = parseFloat($tr.find('.i-lo').val());
        if (isFinite(hu) && isFinite(hl)) mv = String((hu + hl) / 2);
        else if (isFinite(hu)) mv = String(hu);
        else return;
    }
    var asof = $('#fDate').val() || (CUR.ver && CUR.ver.form_date) || '';
    api('tool_match', { type_id: tt, value: mv, asof: asof }, function (res) {
        var best = res.best;
        $tr.find('.toolhint').remove();
        if (!best) return;
        var curId = num($tr.attr('data-tool'));
        var auto  = num($tr.attr('data-toolauto')) === 1;
        if (!curId || auto || force) {
            $tr.attr('data-tool', num(best.id)).attr('data-toolauto', 1)
               .find('.i-tool').val(best.label || best.tool_no);
        } else if (curId !== num(best.id)) {
            // 自己挑過的就不覆蓋，只提示（點一下才換）
            $tr.find('.i-tool').after('<div class="dfhint toolhint">建議 <b data-id="' + num(best.id)
                + '" title="點一下改用這一支">' + esc(best.label || best.tool_no) + '</b>'
                + '<span class="muted-help">（量 ' + esc(mv) + ' 落在 ' + best.lo + '~' + best.hi + '）</span></div>');
        }
    });
}
/* 使用者自己按「挑檢具」挑過的，就不再被自動對應覆蓋 */
$(document).on('click', '.tn-go', function () { if (TOOL_FOR) TOOL_FOR.attr('data-toolauto', 0); });
$(document).on('click', '.toolhint b', function () {
    var $tr = $(this).closest('tr');
    $tr.attr('data-tool', num($(this).data('id'))).attr('data-toolauto', 0)
       .find('.i-tool').val($.trim($(this).text()));
    $tr.find('.toolhint').remove();
    DIRTY = true;
});
/* 品質特性（標稱值）或檢驗方法改了，量具要重新對應 */
$(document).on('change', '#tblItems .i-q, #tblItems .i-q-slot', function () {
    gsToolAuto($(this).closest('tr'), 0);
});
$(document).on('change', '#tblItems .i-mth', function () {
    var $tr = $(this).closest('tr');
    $tr.attr('data-toolauto', 1);           // 換了方法＝原本那支量具多半不適用，讓它重新對應
    gsToolAuto($tr, 1);
});
/* 軟體步驟的跨齒數／上下限改了也要同步過去（只補空的，不覆蓋手改過的） */
$(document).on('change', '.kv-sn, .kv-v1, .kv-v2', function () { gsSpanSyncAll(0); });

/* ══════════ 齒型/導程修整：沒填的自動帶 NA ══════════
   使用者 2026-10-01。紙本上這一段不用調整時寫的就是 NA，留白會讓現場分不出
   「不用做」還是「忘了填」。判定與後端 ss_is_na_step()／ss_kv_fill_na() 同一套規則。 */
function gsIsNaStep(name) {
    var x = $.trim(String(name || '')).replace(/／/g, '/').replace(/\s/g, '');
    return x === '齒型/導程修整' || x === '齒型/導程修正';
}
/** 哪些參數名稱要補 NA＝這個機種的範本在這一段定義的那幾個（後端 ss_na_keys() 算好送來） */
function gsNaKeys() { return (CUR && CUR.na_keys) || []; }
function gsIsNaKey(k) { return $.inArray($.trim(String(k || '')), gsNaKeys()) >= 0; }
function gsKvFillNa(kv) {
    $.each(kv || [], function (ri, row) {
        $.each(row || [], function (ci, p) {
            if (!p || !$.trim(p.k || '') || p.st) return;
            if (!gsIsNaKey(p.k)) return;      // 現場自己加的註記格留白就留白
            if (p.slots && p.slots.length) {
                for (var i = 0; i < p.slots.length; i++) if (!$.trim(p.slots[i] || '')) p.slots[i] = 'NA';
                return;
            }
            if (!$.trim(p.v || '')) p.v = 'NA';
        });
    });
    return kv;
}
/* 離開欄位當下就補上，使用者看得到（不是存檔後才默默變成 NA） */
$(document).on('blur', '#tblSoft .kv-v, #tblSoft .kv-s', function () {
    if (!CUR || !CUR.can_edit) return;
    var $in = $(this), $tr = $in.closest('#tblSoft > tbody > tr');
    if (!$tr.length || !gsIsNaStep($tr.find('.g-name').val())) return;
    var $k = $in.closest('td.kvv').prev('td.kvk');
    var kname = $.trim($k.find('.kv-k').val() || '');
    if (kname === '' || !gsIsNaKey(kname)) return;   // 只補範本帶進來的那幾個參數
    if (!$.trim($in.val() || '')) { $in.val('NA'); DIRTY = true; }
});

/* ══════════ 砂輪／修砂／研磨參數：常用值選單 ══════════
   使用者 2026-10-01：「要自動把此機台設定過的都存成選單，管理員可以手動增加、
   也可以設定自動收集的哪一項不顯示，亦可設定固定提供選擇的項目」。
   **選項是後端即時從同機種既有文件算出來的**（不是存一份清單），所以別的文件存了新值，
   這裡下次開就看得到；管理員的增刪在 設定 →「參數選單」。 */
function gsIsOptStep(name) {
    var list = (CUR && CUR.kv_opt_steps) || ['砂輪參數', '修砂參數', '研磨參數'];
    return $.inArray($.trim(String(name || '')), list) >= 0;
}
function gsKvOptions(step, key) {
    var o = (CUR && CUR.kv_options) || {};
    return ((o[$.trim(step || '')] || {})[$.trim(key || '')]) || [];
}
$(document).on('click', '.kv-pick', function (e) {
    e.preventDefault();
    var $btn = $(this), $v = $btn.closest('td.kvv'), $k = $v.prev('td.kvk');
    var step = $btn.closest('table.kvgrid').data('step') || '';
    var $tr = $btn.closest('#tblSoft > tbody > tr');
    if ($tr.length) step = $tr.find('.g-name').val() || step;    // 步驟改過名以畫面上的為準
    var key = $k.find('.kv-k').val() || '';
    var opts = gsKvOptions(step, key);
    $('.kvopts').remove();
    var h = '<div class="kvopts"><div class="kvopts-h">' + esc(step) + '　<b>' + esc(key || '（未命名）') + '</b></div>';
    if (!opts.length) {
        h += '<div class="kvopts-e">這個參數還沒有常用值。<br>同機種的文件存過之後會自動出現，'
           + '也可以在「設定 →參數選單」自行新增。</div>';
    } else {
        $.each(opts, function (i, v) { h += '<div class="kvopt" data-v="' + esc(v) + '">' + esc(v) + '</div>'; });
    }
    h += '</div>';
    var $box = $(h).appendTo('body');
    var r = $btn[0].getBoundingClientRect();
    var top = r.bottom + 4, left = Math.max(8, Math.min(r.left, $(window).width() - $box.outerWidth() - 8));
    if (top + $box.outerHeight() > $(window).height() - 8) top = Math.max(8, r.top - $box.outerHeight() - 4);
    $box.css({ top: top + 'px', left: left + 'px' }).data('cell', $v);
});
$(document).on('click', '.kvopt', function () {
    var v = String($(this).data('v') || '');
    var $v = $('.kvopts').data('cell');
    if ($v && $v.length) {
        var $slots = $v.find('.kv-s');
        if ($slots.length) {
            // 有填空樣板：把選到的完整字串依樣板拆回各空格（拆不開就整串放第一格）
            var vals = slotExtract($v.prev('td.kvk').find('.kv-p').val() || '', v);
            $slots.each(function (i) { $(this).val(vals && vals.length ? (vals[i] || '') : (i === 0 ? v : '')); });
        } else {
            $v.find('.kv-v').val(v);
        }
        DIRTY = true;
    }
    $('.kvopts').remove();
});
$(document).on('mousedown', function (e) {
    if (!$(e.target).closest('.kvopts, .kv-pick').length) $('.kvopts').remove();
});

/* ══════════ 設定頁：參數選單 ══════════ */
var KVOPT = { model: '', auto: {}, cfg: {} };
function setPaneKvOpt(model) {
    var models = SET.kv_opt_models || [];
    var h = '<div class="note-box">砂輪參數／修砂參數／研磨參數的「數值」在填寫時會給常用值選單。'
          + '<b>清單是即時從同機種既有文件算出來的</b>（別的文件存過的值這裡就會出現），'
          + '這一頁只負責「哪幾項不要出現」與「額外固定提供哪幾項」。<br>'
          + '機台<b>預設值</b>是另一件事——那是「機種步驟範本」裡填的值，建立文件綁定機台時會自動帶入。</div>';
    h += '<div class="frm"><label>機種</label><div class="wide">'
       + '<select id="kvoptModel" data-eg-filter="輸入機種篩選…"><option value="">（請選擇機種）</option>';
    var seenM = {};
    $.each(models, function (i, r) {
        var m = (r && r.machine_model !== undefined) ? r.machine_model : r;   // ss_msop_models() 回的是列
        if (!m || seenM[m]) return; seenM[m] = 1;
        h += '<option value="' + esc(m) + '"' + (String(m) === String(model) ? ' selected' : '') + '>' + esc(m) + '</option>';
    });
    h += '</select></div></div><div id="kvoptPane"></div>';
    $('#setPane').html(h);
    if (model) kvOptLoad(model);
}
function kvOptLoad(model) {
    api('kv_opt_auto', { model: model }, function (res) {
        KVOPT = { model: model, auto: res.auto || {}, cfg: res.cfg || {} };
        kvOptRender();
    });
}
function kvOptRender() {
    var steps = SET.kv_opt_steps || ['砂輪參數', '修砂參數', '研磨參數'];
    var h = '';
    $.each(steps, function (i, st) {
        var keys = KVOPT.auto[st] || {};
        var cfgS = KVOPT.cfg[st] || {};
        // 自動收集不到、但管理員自己加過的參數名稱也要列出來（不然加了就再也找不到）
        var names = [];
        $.each(keys, function (k) { names.push(k); });
        $.each(cfgS, function (k) { if ($.inArray(k, names) < 0) names.push(k); });
        h += '<div class="sec"><h5>' + esc(st) + '</h5>';
        if (!names.length) {
            h += '<div class="muted-help">這個機種還沒有任何文件填過這一段的參數。</div></div>';
            return;
        }
        h += '<table class="grid"><thead><tr><th style="width:140px;">參數名稱</th>'
           + '<th>自動收集到的值（取消勾選＝不出現在選單）</th>'
           + '<th style="width:260px;">固定提供的值（一行一個）</th></tr></thead><tbody>';
        $.each(names, function (j, k) {
            var vs = keys[k] || {}, one = cfgS[k] || {}, hide = one.hide || [], add = one.add || [];
            h += '<tr data-st="' + esc(st) + '" data-k="' + esc(k) + '"><td>' + esc(k) + '</td><td><div class="pickbox" style="max-height:150px;">';
            var n = 0;
            $.each(vs, function (v, c) {
                n++;
                h += '<label><input type="checkbox" class="kvo-on" data-v="' + esc(v) + '"'
                   + ($.inArray(String(v), hide.map(String)) < 0 ? ' checked' : '') + '> '
                   + esc(v) + ' <span class="muted-help">用過 ' + num(c) + ' 次</span></label>';
            });
            if (!n) h += '<div class="muted-help">（沒有自動收集到的值）</div>';
            h += '</div></td><td><textarea class="kvo-add" rows="3" data-eg-hint="一行一個，例如 單趟0.03mm/8次/轉速110rpm">'
               + esc(add.join('\n')) + '</textarea></td></tr>';
        });
        h += '</tbody></table></div>';
    });
    $('#kvoptPane').html(h);
}
function kvOptCollect() {
    var cfg = {}, model = KVOPT.model;
    if (!model) return cfg;
    $('#kvoptPane tr[data-k]').each(function () {
        var $t = $(this), st = $t.data('st'), k = String($t.data('k'));
        var hide = [], add = [];
        $t.find('.kvo-on').each(function () {
            if (!$(this).is(':checked')) hide.push(String($(this).data('v')));
        });
        $.each(($t.find('.kvo-add').val() || '').split('\n'), function (i, x) {
            x = $.trim(x); if (x) add.push(x);
        });
        if (hide.length || add.length) {
            cfg[model] = cfg[model] || {};
            cfg[model][st] = cfg[model][st] || {};
            cfg[model][st][k] = { hide: hide, add: add };
        }
    });
    // 其他機種原本的設定不可以被這次存檔洗掉（這一頁一次只顯示一個機種）
    $.each(SET.kv_opt_cfg || {}, function (m, v) { if (String(m) !== String(model)) cfg[m] = v; });
    return cfg;
}
$(document).on('change', '#kvoptModel', function () {
    var m = $(this).val() || '';
    KVOPT = { model: m, auto: {}, cfg: {} };
    if (m) kvOptLoad(m); else $('#kvoptPane').html('');
});
