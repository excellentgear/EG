/**
 * 客戶／廠商共用：「別名與更名歷史」＋「額外地址」編輯元件（唯一實作，客戶與廠商共用）
 * 後端：src/common/party_name_lib.php
 *
 * 版面預留：<div id="{p}-pe-alias"></div>、<div id="{p}-pe-addr"></div>
 * 隱藏欄位：<input type="hidden" id="{p}-party_aliases" name="party_aliases">
 *           <input type="hidden" id="{p}-party_addrs"   name="party_addrs">
 * 更名日期欄位由元件自己長在別名區塊（id="{p}-rename_date" name="rename_date"）
 *
 * EGPartyExtra.load(p, data)  載入 get_customer / get_maker 回傳的 name_aliases、extra_addrs
 * EGPartyExtra.reset(p)       新增模式：清空
 */
(function (w) {
    'use strict';
    var ST = {};
    var CSS = '#__pe_css';
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    function el(id) { return document.getElementById(id); }
    function ensureCss() {
        if (el('__pe_css')) return;
        var st = document.createElement('style'); st.id = '__pe_css';
        st.textContent =
            '.pe-box{border:1px solid #E4D3BC;background:#FFFBF4;border-radius:6px;padding:8px 10px;margin:4px 0 10px}' +
            '.pe-title{font-size:12px;font-weight:600;color:#5b3a12;margin-bottom:4px}' +
            '.pe-hint{font-size:11px;color:#8a6d4b;margin:2px 0 6px;line-height:1.5}' +
            '.pe-hist{width:100%;border-collapse:collapse;font-size:12px;margin-bottom:6px}' +
            '.pe-hist th,.pe-hist td{border:1px solid #E4D3BC;padding:3px 6px;text-align:left;vertical-align:top}' +
            '.pe-hist th{background:#F7E7CE;color:#5b3a12;font-weight:600}' +
            '.pe-row{display:flex;gap:6px;align-items:center;margin-bottom:5px}' +
            '.pe-row input{min-width:0}' +
            '.pe-card{border:1px solid #E4D3BC;background:#fff;border-radius:5px;padding:6px 8px;margin-bottom:6px;position:relative}' +
            '.pe-card .pe-g{display:grid;grid-template-columns:repeat(6,1fr);gap:6px;margin-bottom:4px}' +
            '.pe-card label{font-size:11px;color:#8a6d4b;margin:0 0 1px;display:block}' +
            '.pe-btn{border:1px solid #d9a86c;background:#FFF3E0;color:#8a4b0f;border-radius:4px;padding:2px 10px;font-size:12px;cursor:pointer}' +
            '.pe-del{border:0;background:transparent;color:#DD5138;font-size:16px;line-height:1;cursor:pointer;padding:0 4px}' +
            '.pe-types{display:flex;flex-wrap:wrap;gap:4px 14px;padding:2px 0 4px}' +
            '.pe-chk{font-weight:normal !important;font-size:12px !important;color:#5b3a12 !important;margin:0 !important;cursor:pointer;display:inline-flex !important;align-items:center;gap:3px}' +
            '.pe-chk input{margin:0}' +
            '.pna-list{display:flex;flex-wrap:wrap;gap:8px;margin:6px 0 4px}' +
            '.pna-item{display:flex;align-items:center;gap:6px;border:1px solid #E4D3BC;background:#FFFBF4;border-radius:5px;padding:4px 6px;width:290px}' +
            '.pna-th{width:56px;height:56px;flex:0 0 56px;display:flex;align-items:center;justify-content:center;background:#fff;border:1px solid #E4D3BC;border-radius:4px;overflow:hidden;color:#8a6d4b;font-size:24px}' +
            '.pna-th img{max-width:100%;max-height:100%;object-fit:cover}' +
            '.pna-title{flex:1;min-width:0}' +
            '.pna-add{display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin:4px 0}' +
            '.pna-add input[type=text]{max-width:220px}' +
            '.view-readonly .pe-edit{display:none !important}';
        document.head.appendChild(st);
    }
    function sync(p) {
        var s = ST[p]; if (!s) return;
        var a = el(p + '-party_aliases'), d = el(p + '-party_addrs'), mt = el(p + '-party_main_types');
        if (mt) mt.value = (s.main || []).join(',');
        if (a) a.value = JSON.stringify(s.manual.filter(function (r) { return String(r.alias_name || '').trim() !== ''; }));
        if (d) d.value = JSON.stringify(s.addrs);
    }
    function renderAlias(p) {
        var box = el(p + '-pe-alias'); if (!box) return;
        var s = ST[p];
        var oldRd = el(p + '-rename_date'); oldRd = oldRd ? oldRd.value : '';
        var h = '<div class="pe-box"><div class="pe-title"><i class="fa fa-history"></i> 別名與更名紀錄</div>';
        h += '<div class="pe-hint">編號永遠不變。公司改名時直接改上面的簡稱／全名即可，舊名稱會<b>自動留存</b>在下方（含誰、何時修改），搜尋與 ERP 匯入仍找得到；歷史單據列印用當時名稱。</div>';
        if (s.hist.length) {
            h += '<table class="pe-hist"><tr><th>舊簡稱</th><th>舊全名</th><th>使用至</th><th>說明</th><th>修改人／時間</th></tr>';
            s.hist.forEach(function (r) {
                h += '<tr><td>' + esc(r.alias_name) + '</td><td>' + esc(r.alias_full) + '</td><td>' + esc(String(r.used_until || '').replace(/-/g, '.')) + '</td><td>' + esc(r.note) + '</td><td>' + esc(r.created_by_name) + '<br>' + esc(r.created_at_txt) + '</td></tr>';
            });
            h += '</table>';
        }
        h += '<div class="pe-title" style="margin-top:4px">手動別名（例如 ERP 慣用寫法、客戶口頭稱呼）</div>';
        s.manual.forEach(function (r, i) {
            h += '<div class="pe-row"><input type="text" class="form-control input-sm" style="flex:2" maxlength="100" placeholder="別名" data-pe="alias_name" data-i="' + i + '" value="' + esc(r.alias_name) + '" data-eg-skip>' +
                 '<input type="text" class="form-control input-sm" style="flex:3" maxlength="200" placeholder="說明（選填）" data-pe="note" data-i="' + i + '" value="' + esc(r.note) + '" data-eg-skip>' +
                 '<button type="button" class="pe-del pe-edit" data-pe-delalias="' + i + '" title="刪除">&times;</button></div>';
        });
        h += '<button type="button" class="pe-btn pe-edit" data-pe-addalias="1"><i class="fa fa-plus"></i> 新增別名</button>';
        h += '<div class="pe-row pe-edit" style="margin-top:8px"><label style="margin:0;font-size:12px;color:#5b3a12">更名生效日</label>' +
             '<input type="date" class="form-control input-sm" style="width:160px" id="' + p + '-rename_date" name="rename_date" data-eg-skip>' +
             '<span class="pe-hint" style="margin:0">只有改了簡稱或全名時才用到；空白＝今天</span></div>';
        h += '</div>';
        box.innerHTML = h;
        var nr = el(p + '-rename_date'); if (nr && oldRd) nr.value = oldRd;
    }
    function cfg() { return w.EGPartyExtra.cfg || {}; }
    function toast(msg, ok) { if (typeof w.showToast === 'function') w.showToast(msg, ok ? 'success' : 'error'); else alert(msg); }
    /** 地址類別（可複選）：核取方塊；i＝其他地址索引，'main'＝標準地址 */
    function typeChips(s, i, cur) {
        var sel = (cur || []).map(String);
        var h = '<div class="pe-types">';
        (s.types || []).forEach(function (t) {
            h += '<label class="pe-chk"><input type="checkbox" data-peat="' + i + '" value="' + t.type_id + '"' + (sel.indexOf(String(t.type_id)) >= 0 ? ' checked' : '') + ' data-eg-skip> ' + esc(t.type_name) + '</label>';
        });
        if (!(s.types || []).length) h += '<span class="pe-hint" style="margin:0">尚未設定地址類別</span>';
        return h + '</div>';
    }
    function renderMain(p) {
        var box = el(p + '-pe-main'); if (!box) return;
        var s = ST[p];
        box.innerHTML = '<div class="pe-box" style="padding:5px 10px"><div class="pe-title" style="margin:0 0 2px">上方標準地址的類別（可複選）</div>' + typeChips(s, 'main', s.main) + '</div>';
    }
    /** 地址類別管理面板：被使用的類別只能看、不可改名或刪除（後端同規則擋） */
    function renderTypeMgr(p) {
        var s = ST[p], h = '<div class="pe-card" style="background:#FFF8EC"><div class="pe-title">地址類別設定（客戶、廠商共用；已被使用的類別不可修改、不可刪除）</div>';
        (s.types || []).forEach(function (t) {
            var used = parseInt(t.used, 10) || 0;
            h += '<div class="pe-row"><input type="text" class="form-control input-sm" style="flex:1" maxlength="30" value="' + esc(t.type_name) + '" data-pet-name="' + t.type_id + '"' + (used ? ' readonly' : '') + ' data-eg-skip>' +
                 (used ? '<span class="pe-hint" style="margin:0;white-space:nowrap">使用中 ' + used + ' 筆</span>'
                       : '<button type="button" class="pe-btn" data-pet-save="' + t.type_id + '">儲存名稱</button><button type="button" class="pe-btn" style="color:#DD5138" data-pet-del="' + t.type_id + '">刪除</button>') + '</div>';
        });
        h += '<div class="pe-row"><input type="text" class="form-control input-sm" style="flex:1" maxlength="30" placeholder="新類別名稱（例：報關地址）" data-pet-new="1" data-eg-skip><button type="button" class="pe-btn" data-pet-add="1">新增類別</button></div></div>';
        return h;
    }
    function typeCall(p, data) {
        var c = cfg(); if (!c.call) return;
        c.call(data).done(function (r) {
            toast(r.message || (r.success ? '已儲存' : '失敗'), !!r.success);
            if (r.addr_types) {
                var s = ST[p]; s.types = r.addr_types; if (w.EGPartyExtra.cfg) w.EGPartyExtra.cfg.types = r.addr_types;
                var ok = function (id) { return s.types.some(function (t) { return String(t.type_id) === String(id); }); };
                s.addrs.forEach(function (a) { a.addr_type_ids = (a.addr_type_ids || []).filter(ok); });
                s.main = (s.main || []).filter(ok);
                renderMain(p); renderAddr(p); sync(p);
            }
        }).fail(function () { toast('網路錯誤', false); });
    }
    function renderAddr(p) {
        var box = el(p + '-pe-addr'); if (!box) return;
        var s = ST[p];
        var h = '<div class="pe-box"><div class="pe-title"><i class="fa fa-map-marker"></i> 其他地址（發票地址、送貨地址、不同廠區…）' +
                (cfg().canManage ? '<button type="button" class="pe-btn pe-edit" style="float:right" data-pe-typemgr="1"><i class="fa fa-cog"></i> 管理地址類別</button>' : '') + '</div>' +
                '<div class="pe-hint">上面是標準地址；這裡可另外加任意多組。「地址類別」從設定好的清單選（例如發票地址、送貨地址），「類別說明」可自由補充（例如：第二廠區）。</div>';
        if (s.mgr && cfg().canManage) h += renderTypeMgr(p);
        s.addrs.forEach(function (r, i) {
            h += '<div class="pe-card"><button type="button" class="pe-del pe-edit" style="position:absolute;right:6px;top:2px" data-pe-deladdr="' + i + '" title="刪除此地址">&times;</button>' +
                 '<div class="pe-g" style="grid-template-columns:1.7fr 1fr 3.5fr">' +
                 '<div style="grid-column:1/-1"><label>地址類別（可複選）</label>' + typeChips(s, i, r.addr_type_ids) + '</div>' +
                 f(i, 'addr_label', '類別說明', r.addr_label, 60, '例：第二廠區') + f(i, 'zip', '郵遞區號', r.zip, 20, '') + f(i, 'address', '地址', r.address, 255, '') + '</div>' +
                 '<div class="pe-g" style="grid-template-columns:1fr 1fr 1fr">' +
                 f(i, 'tel', '電話', r.tel, 50, '') + f(i, 'fax', '傳真', r.fax, 50, '') + f(i, 'contact', '聯絡人', r.contact, 60, '') + '</div></div>';
        });
        h += '<button type="button" class="pe-btn pe-edit" data-pe-addaddr="1"><i class="fa fa-plus"></i> 新增其他地址</button></div>';
        box.innerHTML = h;
        function f(i, k, lab, v, max, ph) {
            return '<div><label>' + lab + '</label><input type="text" class="form-control input-sm" maxlength="' + max + '" data-pea="' + k + '" data-i="' + i + '" value="' + esc(v) + '"' + (ph ? ' data-eg-hint="' + esc(ph) + '"' : '') + ' data-eg-skip></div>';
        }
    }
    function bind(p) {
        [p + '-pe-alias', p + '-pe-addr', p + '-pe-main'].forEach(function (id) {
            var box = el(id); if (!box || box.__peBound) return; box.__peBound = true;
            // 地址類別核取方塊（可複選）
            box.addEventListener('change', function (e) {
                var t = e.target, s = ST[p]; if (!s || !t.hasAttribute || !t.hasAttribute('data-peat')) return;
                var k = t.getAttribute('data-peat'), list = (k === 'main') ? s.main : (s.addrs[parseInt(k, 10)] || {}).addr_type_ids;
                if (!list) return;
                var v = String(t.value), ix = list.indexOf(v);
                if (t.checked && ix < 0) list.push(v); else if (!t.checked && ix >= 0) list.splice(ix, 1);
                sync(p);
            });
            // Enter＝跳到下一個輸入欄（此區輸入框都標了 data-eg-skip，共用檔不接手，這裡自己處理；最後一欄只吃掉 Enter，不送出表單）
            box.addEventListener('keydown', function (e) {
                if (e.key !== 'Enter' || e.isComposing || e.shiftKey) return;
                var t = e.target; if (!t || t.tagName !== 'INPUT' || t.type === 'checkbox' || t.type === 'button') return;
                e.preventDefault();
                var all = Array.prototype.slice.call(box.querySelectorAll('input[type=text],input[type=date],input:not([type])')).filter(function (x) { return !x.disabled && !x.readOnly && x.offsetParent !== null; });
                var ix = all.indexOf(t);
                if (ix >= 0 && ix < all.length - 1) { all[ix + 1].focus(); try { all[ix + 1].select(); } catch (_) {} }
            });
            box.addEventListener('input', function (e) {
                var t = e.target, s = ST[p]; if (!s) return;
                var i = parseInt(t.getAttribute('data-i'), 10);
                if (t.hasAttribute('data-pe') && s.manual[i]) s.manual[i][t.getAttribute('data-pe')] = t.value;
                else if (t.hasAttribute('data-pea') && s.addrs[i]) s.addrs[i][t.getAttribute('data-pea')] = t.value;
                sync(p);
            });
            box.addEventListener('click', function (e) {
                var b = e.target.closest('button'); if (!b) return; var s = ST[p];
                if (b.hasAttribute('data-pe-typemgr')) { s.mgr = !s.mgr; renderAddr(p); return; }
                if (b.hasAttribute('data-pet-save') || b.hasAttribute('data-pet-del') || b.hasAttribute('data-pet-add')) {
                    var tid = b.getAttribute('data-pet-save') || b.getAttribute('data-pet-del') || '0';
                    if (b.hasAttribute('data-pet-del')) {
                        if (!confirm('確定刪除這個地址類別？')) return;
                        typeCall(p, { action: 'party_addr_type_delete', type_id: tid });
                    } else {
                        var inp = box.querySelector(b.hasAttribute('data-pet-add') ? '[data-pet-new]' : '[data-pet-name="' + tid + '"]');
                        typeCall(p, { action: 'party_addr_type_save', type_id: b.hasAttribute('data-pet-add') ? 0 : tid, type_name: inp ? inp.value : '' });
                    }
                    return;
                }
                if (b.hasAttribute('data-pe-addalias')) { s.manual.push({ alias_id: 0, alias_name: '', note: '' }); renderAlias(p); }
                else if (b.hasAttribute('data-pe-delalias')) { s.manual.splice(parseInt(b.getAttribute('data-pe-delalias'), 10), 1); renderAlias(p); }
                else if (b.hasAttribute('data-pe-addaddr')) { s.addrs.push({ addr_type_ids: [], addr_label: '', zip: '', address: '', tel: '', fax: '', contact: '' }); renderAddr(p); }
                else if (b.hasAttribute('data-pe-deladdr')) { s.addrs.splice(parseInt(b.getAttribute('data-pe-deladdr'), 10), 1); renderAddr(p); }
                else return;
                sync(p);
            });
        });
    }
    function load(p, d) {
        ensureCss();
        d = d || {};
        var al = d.name_aliases || [];
        ST[p] = {
            hist: al.filter(function (r) { return r.kind === 'history'; }),
            manual: al.filter(function (r) { return r.kind !== 'history'; }).map(function (r) { return { alias_id: r.alias_id, alias_name: r.alias_name, note: r.note || '' }; }),
            types: d.addr_types || (w.EGPartyExtra.cfg && w.EGPartyExtra.cfg.types) || [],
            mgr: false,
            main: String(d.main_addr_type_ids || '').split(',').filter(Boolean),
            addrs: (d.extra_addrs || []).map(function (r) { return { addr_type_ids: String(r.addr_type_ids || r.addr_type_id || '').split(',').filter(Boolean), addr_label: r.addr_label || '', zip: r.zip || '', address: r.address || '', tel: r.tel || '', fax: r.fax || '', contact: r.contact || '' }; })
        };
        renderAlias(p); renderMain(p); renderAddr(p); bind(p); sync(p);
    }

    /* ══ 客戶「帳務備註／出貨要求」附件（縮圖＋可輸入附件名稱）══
       標記：<div class="pna-box" data-pna="billing|shipping"></div>
       EGPartyExtra.noteAttach.init({url, getId, isNew, canEdit}) 後呼叫 .reload()；後端 party_note_attach_lib.php */
    var NA = { cfg: null };
    function naBoxes() { return document.querySelectorAll('.pna-box[data-pna]'); }
    function naCall(data, file) {
        var fd = new FormData();
        Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
        if (file) fd.append('file', file);
        return fetch(NA.cfg.url, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); });
    }
    function naRender(box, rows) {
        var kind = box.getAttribute('data-pna'), c = NA.cfg, can = c.canEdit();
        var h = '<div class="pna-list">';
        rows.forEach(function (r) {
            var u = c.url + (c.url.indexOf('?') >= 0 ? '&' : '?') + 'pna_dl=' + r.id;
            h += '<div class="pna-item">' +
                 '<a href="' + u + '" target="_blank" class="pna-th" title="開啟原檔">' +
                 (parseInt(r.is_img, 10) ? '<img src="' + u + '" alt="">' : '<i class="fa fa-file-o"></i>') + '</a>' +
                 '<input type="text" class="form-control input-sm pna-title" maxlength="100" value="' + esc(r.title || r.orig_name) + '" data-pna-id="' + r.id + '" data-eg-skip' + (can ? '' : ' readonly') + ' title="附件名稱">' +
                 (can ? '<button type="button" class="pe-del" data-pna-del="' + r.id + '" title="刪除附件">&times;</button>' : '') + '</div>';
        });
        h += '</div>';
        if (can) h += '<div class="pna-add"><input type="text" class="form-control input-sm" maxlength="100" data-eg-hint="附件名稱（可不填，預設用檔名）" data-pna-newtitle data-eg-skip>' +
                      '<input type="file" data-pna-file style="max-width:230px;font-size:12px"> <button type="button" class="pe-btn" data-pna-up="1"><i class="fa fa-upload"></i> 上傳附件</button></div>';
        box.innerHTML = h;
    }
    function naReload(box) {
        var c = NA.cfg; if (!c) return;
        var id = (c.getId() || '').toUpperCase();
        if (!id) { naRender(box, []); return; }
        naCall({ action: 'pna_list', customer_id: id, kind: box.getAttribute('data-pna') }).then(function (r) { naRender(box, (r && r.rows) || []); });
    }
    function naBind(box) {
        if (box.__naBound) return; box.__naBound = true;
        box.addEventListener('click', function (e) {
            var b = e.target.closest('button'); if (!b) return;
            var id = (NA.cfg.getId() || '').toUpperCase();
            if (b.hasAttribute('data-pna-del')) {
                if (!confirm('確定刪除這個附件？')) return;
                naCall({ action: 'pna_delete', id: b.getAttribute('data-pna-del'), customer_id: id, is_new: NA.cfg.isNew() ? 1 : '' }).then(function (r) { toast(r.message, r.success); naReload(box); });
            } else if (b.hasAttribute('data-pna-up')) {
                var f = box.querySelector('[data-pna-file]').files[0];
                if (!id) { toast('請先填寫客戶代碼再上傳附件', false); return; }
                if (!f) { toast('請先選擇檔案', false); return; }
                b.disabled = true;
                naCall({ action: 'pna_upload', customer_id: id, kind: box.getAttribute('data-pna'), is_new: NA.cfg.isNew() ? 1 : '', title: box.querySelector('[data-pna-newtitle]').value }, f)
                    .then(function (r) { b.disabled = false; toast(r.message, r.success); naReload(box); })
                    .catch(function () { b.disabled = false; toast('網路錯誤', false); });
            }
        });
        box.addEventListener('change', function (e) {   // 改附件名稱：離開欄位即存
            var t = e.target; if (!t.hasAttribute || !t.hasAttribute('data-pna-id')) return;
            naCall({ action: 'pna_rename', id: t.getAttribute('data-pna-id'), title: t.value, customer_id: (NA.cfg.getId() || '').toUpperCase(), is_new: NA.cfg.isNew() ? 1 : '' }).then(function (r) { if (!r.success) toast(r.message, false); });
        });
        box.addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target.tagName === 'INPUT' && e.target.type !== 'file') { e.preventDefault(); e.target.blur(); } });
    }
    NA.init = function (cfg) { NA.cfg = cfg; naBoxes().forEach(naBind); };
    NA.reload = function () { naBoxes().forEach(function (b) { naBind(b); naReload(b); }); };

    w.EGPartyExtra = { load: load, reset: function (p) { load(p, {}); }, noteAttach: NA };
})(window);
