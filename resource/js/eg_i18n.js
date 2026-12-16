/**
 * 介面雙語（越南文為主、中文為小字說明）— 全站共用引擎（2026-11-30）
 *
 * 用法：頁面先設 window.EG_UI_LANG（後端 eg_ui_lang() 依員工國籍算出 'vi' 或 'zh'），再載入本檔與字典檔：
 *   <script>window.EG_UI_LANG='<?= eg_ui_lang($pdo,$uid) ?>';</script>
 *   <script src="../../resource/js/eg_i18n.js"></script>
 *   <script src="../../resource/js/eg_i18n_packing.js"></script>   // 呼叫 EGI18N.add({中文:'Tiếng Việt',…})
 * 語系不是 'vi' 時本檔什麼都不做（零成本）。
 *
 * 規則：
 *  - 只翻「字典裡有的完整字串」（整個文字節點比對，可帶結尾冒號），使用者資料、單號、料號不會被誤翻。
 *  - 按鈕／表頭等「該元素只有這一段文字」→ 越南文在上、中文小字在下；與其他內容混排時 → 「越南文（中文）」同一行。
 *  - <option> 只能純文字 → 「越南文（中文）」，value 不變；placeholder／title → 「越南文 / 中文」。
 *  - MutationObserver 涵蓋 AJAX 之後才畫出的內容；字典沒有的字串維持中文。
 *  - 列印視窗（另開文件）不受影響，正式表單一律維持中文。
 */
(function () {
    'use strict';
    // 側欄與頁面都可能載入本檔：第一次載入者生效，後面的只補字典
    if (window.EGI18N) return;
    var lang = window.EG_UI_LANG || 'zh';
    var D = {};
    var N = {};   // 人名：中文 => 外文姓名（員工資料的外文姓名欄）
    window.EGI18N = {
        lang: lang,
        addNames: function (o) { for (var k in o) { if (Object.prototype.hasOwnProperty.call(o, k)) N[k] = o[k]; } if (ready) scan(document.body); },
        add: function (o) { for (var k in o) { if (Object.prototype.hasOwnProperty.call(o, k)) D[k] = o[k]; } if (ready) scan(document.body); }
    };
    if (lang !== 'vi') return;

    var ready = false;
    var SKIP = { SCRIPT: 1, STYLE: 1, TEXTAREA: 1, NOSCRIPT: 1, OPTION: 1, SELECT: 1, CODE: 1 };

    var css = document.createElement('style');
    css.textContent =
        '.vi-t{display:inline}' +
        '.vi-t .vi-zh{display:block;font-size:.78em;font-weight:normal;opacity:.72;line-height:1.15;white-space:normal}' +
        '.vi-t.vi-inline .vi-zh{display:inline}' +
        '.vi-t.vi-inline .vi-zh:before{content:"（"}.vi-t.vi-inline .vi-zh:after{content:"）"}';
    document.head.appendChild(css);

    function lookup(raw) {
        var t = raw.replace(/\s+/g, ' ').trim();
        if (!t) return null;
        if (D[t] !== undefined) return { vi: D[t], zh: t };
        if (N[t] !== undefined) return { vi: N[t], zh: t };
        var m = t.match(/^(.+?)\s*([：:])$/);
        if (m && D[m[1]] !== undefined) return { vi: D[m[1]] + ':', zh: t };
        // 「部門-職稱」「部門-職稱(兼任)」這類組合字串：每一段都查得到才翻
        var c = t.match(/^(.+?)-(.+?)(\(兼任\))?$/);
        if (c && D[c[1]] !== undefined && D[c[2]] !== undefined) {
            return { vi: D[c[1]] + ' - ' + D[c[2]] + (c[3] ? ' (kiêm nhiệm)' : ''), zh: t };
        }
        return null;
    }

    // 供頁面自己組字串時查字典（回傳越南文，查不到回 null）。首頁的表格欄位、月曆條等「組合字串」要用
    window.EGI18N.t = function (zh) { var r = lookup(String(zh == null ? '' : zh)); return r ? r.vi : null; };

    function onlyText(node) {
        var p = node.parentNode;
        for (var c = p.firstChild; c; c = c.nextSibling) {
            if (c === node) continue;
            if (c.nodeType === 3 && !c.nodeValue.trim()) continue;
            return false;
        }
        return true;
    }

    // 混排文字（資料夾雜說明字）：人名換外文姓名（右側附中文）、「數量: 37」這類標籤前綴翻成越南文
    var done = (typeof WeakSet !== 'undefined') ? new WeakSet() : null;
    var nameRe = null, nameReCount = -1;
    function buildNameRe() {
        var ks = Object.keys(N).filter(function (k) { return k.length >= 2; }).sort(function (a, b) { return b.length - a.length; });
        nameReCount = ks.length;
        nameRe = ks.length ? new RegExp(ks.map(function (k) { return k.replace(/[.*+?^$|(){}\[\]\\]/g, '\\$&'); }).join('|'), 'g') : null;
    }
    function inlineFix(node) {
        var v = node.nodeValue;
        if (!v || !/[一-鿿]/.test(v) || (done && done.has(node))) return;
        var out = v;
        if (Object.keys(N).length !== nameReCount) buildNameRe();
        if (nameRe) out = out.replace(nameRe, function (m) { return N[m] + '（' + m + '）'; });
        if (/[：:]/.test(out)) {
            out = out.replace(/([^\s|:：（）()]{2,12})([：:])/g, function (m, a, c) { return D[a] !== undefined ? D[a] + ':' : m; });
        }
        if (out !== v) { node.nodeValue = out; if (done) done.add(node); }
    }

    function doText(node) {
        var p = node.parentNode;
        if (!p || SKIP[p.nodeName] || (p.closest && p.closest('.vi-t'))) return;
        var r = lookup(node.nodeValue);
        if (!r) { inlineFix(node); return; }
        var span = document.createElement('span');
        // 徽章／行內小標籤（父層是 span）一律單行，免得小標籤被撐成兩行
        // 側欄選單連結（前面常有圖示）一律上下兩行；其餘徽章（span）單行
        var inMenu = p.nodeName === 'A' && p.closest && p.closest('#sidebar-menu');
        span.className = 'vi-t' + ((inMenu || (onlyText(node) && p.nodeName !== 'SPAN')) ? '' : ' vi-inline');
        span.appendChild(document.createTextNode(r.vi));
        var z = document.createElement('small');
        z.className = 'vi-zh';
        z.textContent = r.zh;
        span.appendChild(z);
        p.replaceChild(span, node);
    }

    function doAttrs(el) {
        ['placeholder', 'title'].forEach(function (a) {
            if (!el.hasAttribute || !el.hasAttribute(a) || el.hasAttribute('data-vi-' + a)) return;
            var v = el.getAttribute(a), r = lookup(v);
            if (!r) return;
            el.setAttribute('data-vi-' + a, v);
            el.setAttribute(a, r.vi + ' / ' + r.zh);
        });
        if (el.nodeName === 'OPTION' && !el.hasAttribute('data-vi-opt')) {
            var r2 = lookup(el.textContent);
            if (r2) { el.setAttribute('data-vi-opt', el.textContent); el.textContent = r2.vi + '（' + r2.zh + '）'; }
            else {
                // 「部門 職稱 姓名」這類以空白分隔的選項：部門／職稱翻越南文，人名只顯示外文姓名（下拉選項無法放小字，故不附中文）
                var raw = el.textContent, hit = false;
                var out = raw.split(/(\s+)/).map(function (tok) {
                    if (!tok.trim()) return tok;
                    if (N[tok] !== undefined) { hit = true; return N[tok] + '（' + tok + '）'; }
                    if (D[tok] !== undefined) { hit = true; return D[tok]; }
                    return tok;
                }).join('');
                if (hit) { el.setAttribute('data-vi-opt', raw); el.textContent = out; }
            }
        }
    }

    function scan(root) {
        if (!root) return;
        if (root.nodeType === 3) { doText(root); return; }
        if (root.nodeType !== 1 || SKIP[root.nodeName] && root.nodeName !== 'OPTION' && root.nodeName !== 'SELECT') return;
        if (root.closest && root.closest('.vi-t')) return;
        var w = document.createTreeWalker(root, 1 | 4, null);
        var texts = [], els = [root], n;
        while ((n = w.nextNode())) { if (n.nodeType === 3) texts.push(n); else els.push(n); }
        els.forEach(doAttrs);
        texts.forEach(doText);
    }

    var busy = false;
    var obs = new MutationObserver(function (muts) {
        if (busy) return;
        busy = true;
        try {
            muts.forEach(function (m) {
                m.addedNodes.forEach(function (n) { scan(n); });
                // select 的選項被重建（innerHTML）時，option 是新節點，已由 addedNodes 處理
            });
        } finally { busy = false; }
    });

    function start() {
        ready = true;
        scan(document.body);
        obs.observe(document.body, { childList: true, subtree: true });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
