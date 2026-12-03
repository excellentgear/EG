<?php
// c:\MAMP\htdocs\EGsystem\views\Sales\_iso_fit_tool_ui.php
// ── ISO 286 公差配合查詢（孔 大寫／軸 小寫）：獨立外掛檔，純前端、不讀寫任何資料表 ───────────
// 用法：在 </body> 前 $ISO_TOOL_PDO = $pdo; include __DIR__.'/_iso_fit_tool_ui.php';
//       自己放按鈕 <button onclick="openIsoTool()">ISO</button>（顯示與否看 $can_iso_tool，本檔會算好）
// 帶入：呼叫端若定義了 window.egIsoInsert(text) 就用它把「Ø32F7+0.050^+0.025」送進畫布，
//       沒定義則複製到剪貼簿。
// 權限：沿用齒輪計算（系統管理員或 ot_gear_calc），不另開角色。
require_once __DIR__ . '/../../src/common/gear_tool_lib.php';
if (!isset($can_iso_tool)) {
    if (isset($show_gear_tool)) {
        $can_iso_tool = (bool)$show_gear_tool;
    } else {
        $__iso_pdo = null;
        foreach ([$ISO_TOOL_PDO ?? null, $pdo ?? null, $db ?? null] as $__iso_c) {
            if ($__iso_c instanceof PDO) { $__iso_pdo = $__iso_c; break; }
        }
        $can_iso_tool = $__iso_pdo ? gear_tool_can_use($__iso_pdo, intval($_SESSION['id'] ?? 0)) : false;
    }
}
if (!isset($iso_tool_dock_offset)) $iso_tool_dock_offset = '';   // 同容器內另一個也貼右緣的面板（批圖編輯器的標籤庫）＝它開著就往左讓開
if (!empty($GLOBALS['__iso_tool_included'])) { $can_iso_tool = false; }
$GLOBALS['__iso_tool_included'] = true;
?>
<?php if ($can_iso_tool): ?>
<style>
    #iso-win { position:absolute; top:0; right:0; bottom:0; width:360px; max-width:100%; z-index:626; display:none; flex-direction:column;
        background:#fff; color:#333; border-left:1px solid #e0b27a; box-shadow:-6px 0 18px rgba(0,0,0,.30);
        font-family:"Microsoft JhengHei","PingFang TC",sans-serif; font-size:12px; line-height:1.4; box-sizing:border-box; }
    #iso-win * { box-sizing:border-box; }
    #iso-hdr { background:linear-gradient(135deg,#5b3a1a,#e67e22); color:#fff; padding:7px 10px; display:flex; align-items:center; justify-content:space-between; }
    #iso-hdr b { font-size:13px; }
    #iso-hdr button { background:rgba(255,255,255,.18); color:#fff; border:1px solid rgba(255,255,255,.5); border-radius:4px; padding:2px 9px; font-size:12px; cursor:pointer; }
    #iso-body { padding:8px 10px; overflow-y:auto; flex:1 1 auto; }
    #iso-win .iso-f { display:flex; flex-direction:column; }
    #iso-win .iso-f label { font-size:11px; color:#6b4423; font-weight:600; margin-bottom:2px; }
    #iso-win .iso-in { width:100%; padding:3px 6px; border:1px solid #c9b79c; border-radius:4px; background:#fff; font-size:12px; font-family:Consolas,monospace; color:#333; }
    #iso-win .iso-in:focus { outline:none; border-color:#e67e22; }
    #iso-win .iso-in.iso-empty { background:#fdeeea; }
    #iso-win .iso-in.iso-bad { border-color:#DD5138; background:#fdeeea; }
    #iso-win .iso-err { font-size:11px; color:#DD5138; min-height:15px; margin-top:2px; }
    #iso-win .iso-card { border:1px solid #e3d3b8; border-radius:6px; margin-top:8px; overflow:hidden; }
    #iso-win .iso-ch { background:#F7E0BD; color:#5a3a12; font-weight:700; padding:3px 8px; font-size:11.5px; }
    #iso-win .iso-cb { padding:6px 8px; }
    #iso-win .iso-sel { display:flex; gap:6px; margin-bottom:6px; }
    #iso-win .iso-sel > div { flex:1; }
    #iso-win table.iso-t { width:100%; border-collapse:collapse; }
    #iso-win table.iso-t td { padding:2px 4px; }
    #iso-win table.iso-t td.k { color:#6b4423; }
    #iso-win table.iso-t td.v { font-family:Consolas,monospace; font-weight:700; text-align:right; }
    #iso-win .iso-btn { margin-top:6px; width:100%; padding:4px 9px; border:1px solid #e0b27a; background:#FBF1E1; color:#b85c0d; border-radius:4px; font-size:12px; font-weight:700; cursor:pointer; }
    #iso-win .iso-btn:hover { background:#F7E0BD; }
    #iso-win .iso-btn:disabled { opacity:.45; cursor:not-allowed; }
    #iso-win .iso-prev { font-family:Consolas,monospace; font-size:12px; color:#5a3a12; margin-top:5px; word-break:break-all; }
    #iso-win .iso-note { font-size:10.5px; color:#6b4423; background:#FBF1E1; border:1px solid #F0D2A0; border-radius:4px; padding:3px 8px; margin-bottom:4px; }
</style>
<div id="iso-win">
    <div id="iso-hdr"><b><i class="fa fa-calculator"></i> ISO 286 公差配合</b><button type="button" onclick="closeIsoTool()">✕ 關閉</button></div>
    <div id="iso-body">
        <div class="iso-f"><label>公稱尺寸（mm）</label><input class="iso-in" id="iso-d" type="text" inputmode="decimal" placeholder="例：32" autocomplete="off"></div>
        <div class="iso-err" id="iso-err"></div>
        <datalist id="iso-grades"><option value="1"><option value="2"><option value="3"><option value="4"><option value="5"><option value="6"><option value="7"><option value="8"><option value="9"><option value="10"><option value="11"><option value="12"><option value="13"><option value="14"><option value="15"><option value="16"></datalist>

        <div class="iso-card"><div class="iso-ch">公差－孔（大寫英文）</div><div class="iso-cb">
            <div class="iso-sel">
                <div class="iso-f"><label>基本偏差</label><input class="iso-in" id="iso-hl" type="text" list="iso-hl-dl" maxlength="3" autocomplete="off"><datalist id="iso-hl-dl"></datalist></div>
                <div class="iso-f"><label>公差等級 IT</label><input class="iso-in" id="iso-hg" type="text" inputmode="numeric" list="iso-grades" autocomplete="off"></div>
            </div>
            <table class="iso-t"><tr><td class="k">上偏差 ES</td><td class="v" id="iso-h-up">—</td></tr>
            <tr><td class="k">下偏差 EI</td><td class="v" id="iso-h-lo">—</td></tr>
            <tr><td class="k">最小值~最大值</td><td class="v" id="iso-h-mm">—</td></tr></table>
            <div class="iso-prev" id="iso-h-prev"></div>
            <button type="button" class="iso-btn" id="iso-h-ins" onmousedown="event.preventDefault()" onclick="isoInsert('h')">帶入孔</button>
        </div></div>

        <div class="iso-card"><div class="iso-ch">公差－軸（小寫英文）</div><div class="iso-cb">
            <div class="iso-sel">
                <div class="iso-f"><label>基本偏差</label><input class="iso-in" id="iso-sl" type="text" list="iso-sl-dl" maxlength="3" autocomplete="off"><datalist id="iso-sl-dl"></datalist></div>
                <div class="iso-f"><label>公差等級 IT</label><input class="iso-in" id="iso-sg" type="text" inputmode="numeric" list="iso-grades" autocomplete="off"></div>
            </div>
            <table class="iso-t"><tr><td class="k">上偏差 es</td><td class="v" id="iso-s-up">—</td></tr>
            <tr><td class="k">下偏差 ei</td><td class="v" id="iso-s-lo">—</td></tr>
            <tr><td class="k">最小值~最大值</td><td class="v" id="iso-s-mm">—</td></tr></table>
            <div class="iso-prev" id="iso-s-prev"></div>
            <button type="button" class="iso-btn" id="iso-s-ins" onmousedown="event.preventDefault()" onclick="isoInsert('s')">帶入軸</button>
        </div></div>

        <div class="iso-card"><div class="iso-ch">配合判定（孔與軸）</div><div class="iso-cb">
            <div id="iso-fit-type" style="font-size:14px;font-weight:700;color:#5a3a12;">—</div>
            <table class="iso-t">
            <tr><td class="k" id="iso-fit-k1">最小間隙</td><td class="v" id="iso-fit-v1">—</td></tr>
            <tr><td class="k" id="iso-fit-k2">最大間隙</td><td class="v" id="iso-fit-v2">—</td></tr>
            <tr><td class="k">配合量（最大−最小）</td><td class="v" id="iso-fit-v3">—</td></tr></table>
            <div class="iso-prev" id="iso-fit-txt"></div>
        </div></div>
    </div>
</div>
<script>
(function(){
    'use strict';
    function $(id){ return document.getElementById(id); }
    // 主尺寸段（IT 值用）：上限 mm
    var GB = [3,6,10,18,30,50,80,120,180,250,315,400,500];
    // 細分段（基本偏差用）：上限 mm
    var FB = [3,6,10,14,18,24,30,40,50,65,80,100,120,140,160,180,200,225,250,280,315,355,400,450,500];
    // IT 值（µm），依 GB 十三段
    var IT = {
        1:[0.8,1,1,1.2,1.5,1.5,2,2.5,3.5,4.5,6,7,8],
        2:[1.2,1.5,1.5,2,2.5,2.5,3,4,5,7,8,9,10],
        3:[2,2.5,2.5,3,4,4,5,6,8,10,12,13,15],
        4:[3,4,4,5,6,7,8,10,12,14,16,18,20],
        5:[4,5,6,8,9,11,13,15,18,20,23,25,27],
        6:[6,8,9,11,13,16,19,22,25,29,32,36,40],
        7:[10,12,15,18,21,25,30,35,40,46,52,57,63],
        8:[14,18,22,27,33,39,46,54,63,72,81,89,97],
        9:[25,30,36,43,52,62,74,87,100,115,130,140,155],
        10:[40,48,58,70,84,100,120,140,160,185,210,230,250],
        11:[60,75,90,110,130,160,190,220,250,290,320,360,400],
        12:[100,120,150,180,210,250,300,350,400,460,520,570,630],
        13:[140,180,220,270,330,390,460,540,630,720,810,890,970],
        14:[250,300,360,430,520,620,740,870,1000,1150,1300,1400,1550],
        15:[400,480,580,700,840,1000,1200,1400,1600,1850,2100,2300,2500],
        16:[600,750,900,1100,1300,1600,1900,2200,2500,2900,3200,3600,4000]
    };
    // 軸基本偏差（µm），依 FB 二十五段。a~g 為上偏差 es（負），k~u 為下偏差 ei
    var FD = {
        a:[-270,-270,-280,-290,-290,-300,-300,-310,-320,-340,-360,-380,-410,-460,-520,-580,-660,-740,-820,-920,-1050,-1200,-1350,-1500,-1650],
        b:[-140,-140,-150,-150,-150,-160,-160,-170,-180,-190,-200,-220,-240,-260,-280,-310,-340,-380,-420,-480,-540,-600,-680,-760,-840],
        c:[-60,-70,-80,-95,-95,-110,-110,-120,-130,-140,-150,-170,-180,-200,-210,-230,-240,-260,-280,-300,-330,-360,-400,-440,-480],
        d:[-20,-30,-40,-50,-50,-65,-65,-80,-80,-100,-100,-120,-120,-145,-145,-145,-170,-170,-170,-190,-190,-210,-210,-230,-230],
        e:[-14,-20,-25,-32,-32,-40,-40,-50,-50,-60,-60,-72,-72,-85,-85,-85,-100,-100,-100,-110,-110,-125,-125,-135,-135],
        f:[-6,-10,-13,-16,-16,-20,-20,-25,-25,-30,-30,-36,-36,-43,-43,-43,-50,-50,-50,-56,-56,-62,-62,-68,-68],
        g:[-2,-4,-5,-6,-6,-7,-7,-9,-9,-10,-10,-12,-12,-14,-14,-14,-15,-15,-15,-17,-17,-18,-18,-20,-20],
        h:[0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0],
        k:[0,1,1,1,1,2,2,2,2,2,2,3,3,3,3,3,4,4,4,4,4,4,4,5,5],
        m:[2,4,6,7,7,8,8,9,9,11,11,13,13,15,15,15,17,17,17,20,20,21,21,23,23],
        n:[4,8,10,12,12,15,15,17,17,20,20,23,23,27,27,27,31,31,31,34,34,37,37,40,40],
        p:[6,12,15,18,18,22,22,26,26,32,32,37,37,43,43,43,50,50,50,56,56,62,62,68,68],
        r:[10,15,19,23,23,28,28,34,34,41,43,51,54,63,65,68,77,80,84,94,98,108,114,126,132],
        s:[14,19,23,28,28,35,35,43,43,53,59,71,79,92,100,108,122,130,140,158,170,190,208,232,252],
        t:[null,null,null,null,null,null,41,48,54,66,75,91,104,122,134,146,166,180,196,218,240,268,294,330,360],
        u:[18,23,28,33,33,41,48,60,70,87,102,124,144,170,190,210,236,258,284,315,350,390,435,490,540]
    };
    var SHAFT_L = ['a','b','c','d','e','f','g','h','js','k','m','n','p','r','s','t','u'];
    var HOLE_L  = ['A','B','C','D','E','F','G','H','JS','K','M','N','P','R','S','T','U'];
    var GRADES  = [1,2,3,4,5,6,7,8,9,10,11,12,13,14,15,16];

    function seg(arr, d){ for (var i = 0; i < arr.length; i++) if (d <= arr[i]) return i; return -1; }
    function itVal(g, d){ var i = seg(GB, d); return i < 0 ? null : IT[g][i]; }
    // 軸：回傳 {es, ei}（µm）或 {err}
    function shaftDev(L, g, d){
        var t = itVal(g, d), f = seg(FB, d);
        if (t == null || f < 0) return {err:'公稱尺寸超出範圍（0～500mm）'};
        if (L === 'js') return {es:t/2, ei:-t/2};
        var v = FD[L][f];
        if (v == null) return {err:'公稱尺寸 ' + d + 'mm 無 ' + L + ' 這個基本偏差'};
        if (L <= 'h') return {es:v, ei:v - t};          // a~h：基本偏差＝上偏差
        if (L === 'k' && (g < 4 || g > 7)) v = 0;      // k 只在 IT4~7 有值
        return {es:v + t, ei:v};                        // k~u：基本偏差＝下偏差
    }
    // 孔：回傳 {ES, EI}（µm）或 {err}
    function holeDev(L, g, d){
        var t = itVal(g, d), f = seg(FB, d), l = L.toLowerCase();
        if (t == null || f < 0) return {err:'公稱尺寸超出範圍（0～500mm）'};
        if (L === 'JS') return {ES:t/2, EI:-t/2};
        var v = FD[l][f];
        if (v == null) return {err:'公稱尺寸 ' + d + 'mm 無 ' + L + ' 這個基本偏差'};
        if (l <= 'h') return {ES:-v + t, EI:-v};       // A~H：EI＝-es
        // K~U：ES＝-ei（＋Δ）
        var kv = v;
        if (l === 'k' && (g < 4 || g > 7)) kv = 0;
        var delta = 0, applyDelta = false;
        if (l === 'k' || l === 'm' || l === 'n') applyDelta = (g <= 8);
        else applyDelta = (g <= 7);                     // P~U 只到 IT7
        if (applyDelta && d > 3 && g >= 3) delta = IT[g][seg(GB, d)] - IT[g - 1][seg(GB, d)];
        var ES;
        if (l === 'k') ES = (g <= 8) ? -kv + delta : 0;
        else if (l === 'm') ES = (g <= 8) ? -v + delta : (d <= 3 ? -2 : 0);
        else if (l === 'n') ES = (g <= 8) ? -v + delta : (d <= 3 ? -4 : 0);
        else ES = -v + delta;
        return {ES:ES, EI:ES - t};
    }
    function mm(u){ return u / 1000; }
    function sgn(u){          // µm → "+0.050"／"-0.025"／"0"
        if (Math.abs(u) < 1e-9) return '0';
        return (u > 0 ? '+' : '-') + Math.abs(u / 1000).toFixed(3);
    }
    function fmt(x){ return (Math.round(x * 1000) / 1000).toFixed(3); }
    var cur = {h:null, s:null}, curDev = {h:null, s:null};

    function fillSel(id, arr, sel){
        var el = $(id + '-dl'), h = '';
        arr.forEach(function(v){ h += '<option value="' + v + '"' + (v === sel ? ' selected' : '') + '>' + v + '</option>'; });
        el.innerHTML = h;
    }
    function readD(){
        var raw = ($('iso-d').value || '').replace(/,/g, '.').trim();
        var inp = $('iso-d'), err = $('iso-err');
        inp.classList.remove('iso-bad', 'iso-empty'); err.textContent = '';
        if (raw === '') { inp.classList.add('iso-empty'); return null; }
        var d = parseFloat(raw);
        if (!/^\d+(\.\d+)?$/.test(raw) || !isFinite(d)) { inp.classList.add('iso-bad'); err.textContent = '請輸入數字（mm）'; return null; }
        if (d <= 0 || d > 500) { inp.classList.add('iso-bad'); err.textContent = '公稱尺寸須大於 0 且不超過 500 mm'; return null; }
        return d;
    }
    function show(kind, d){
        var isH = (kind === 'h');
        var L = $(isH ? 'iso-hl' : 'iso-sl').value;
        var gIn = $(isH ? 'iso-hg' : 'iso-sg'), gRaw = (gIn.value || '').trim();
        var g = parseInt(gRaw, 10);
        var p = isH ? 'iso-h-' : 'iso-s-';
        cur[kind] = null; curDev[kind] = null;
        $(p + 'ins').disabled = true; $(p + 'prev').textContent = '';
        ['up','lo','mm'].forEach(function(k){ $(p + k).textContent = '—'; });
        gIn.classList.remove('iso-bad');
        var lIn = $(isH ? 'iso-hl' : 'iso-sl');
        lIn.classList.remove('iso-bad');
        if (L !== '' && (isH ? HOLE_L : SHAFT_L).indexOf(L) < 0) {
            lIn.classList.add('iso-bad');
            $(p + 'prev').textContent = '無此基本偏差代號「' + L + '」';
            return;
        }
        if (L === '' || gRaw === '') return;               // 尚未選擇：不顯示、不報錯
        if (!/^\d+$/.test(gRaw) || g < 1 || g > 16) {
            gIn.classList.add('iso-bad');
            $(p + 'prev').textContent = '公差等級須為 1～16 的整數';
            return;
        }
        if (d == null) return;
        var r = isH ? holeDev(L, g, d) : shaftDev(L, g, d);
        if (r.err) { $(p + 'prev').textContent = r.err; return; }
        var up = isH ? r.ES : r.es, lo = isH ? r.EI : r.ei;
        $(p + 'up').textContent = sgn(up); $(p + 'lo').textContent = sgn(lo);
        $(p + 'mm').textContent = fmt(d + mm(lo)) + '~' + fmt(d + mm(up));
        var dTxt = String(parseFloat(d));
        var txt = 'Ø' + dTxt + L + g + '(' + sgn(up) + '^' + sgn(lo) + ')';
        cur[kind] = txt; curDev[kind] = {up:up, lo:lo}; $(p + 'prev').textContent = txt; $(p + 'ins').disabled = false;
    }
    function showFit(){
        var t = $('iso-fit-type'), tx = $('iso-fit-txt');
        ['v1','v2','v3'].forEach(function(k){ $('iso-fit-' + k).textContent = '—'; });
        tx.textContent = '';
        var h = curDev.h, s = curDev.s;
        if (!h || !s) { t.textContent = '孔與軸都設定完成後顯示'; return; }
        var minC = h.lo - s.up, maxC = h.up - s.lo;      // µm，正＝間隙、負＝干涉
        var kind = minC >= 0 ? '間隙配合' : (maxC <= 0 ? '干涉配合（過盈）' : '過渡配合');
        t.textContent = kind;
        function lab(u){ return (u >= 0 ? '間隙 ' : '干涉 ') + Math.abs(u / 1000).toFixed(3); }
        $('iso-fit-k1').textContent = '最小間隙（負＝干涉）'; $('iso-fit-k2').textContent = '最大間隙（負＝干涉）';
        $('iso-fit-v1').textContent = (minC / 1000).toFixed(3) + '（' + lab(minC) + '）';
        $('iso-fit-v2').textContent = (maxC / 1000).toFixed(3) + '（' + lab(maxC) + '）';
        $('iso-fit-v3').textContent = ((maxC - minC) / 1000).toFixed(3);
        tx.textContent = ($('iso-hl').value + $('iso-hg').value.trim()) + '/' + ($('iso-sl').value + $('iso-sg').value.trim());
    }
    function calc(){ var d = readD(); show('h', d); show('s', d); showFit(); }

    window.isoInsert = function(kind){
        var txt = cur[kind]; if (!txt) return;
        if (typeof window.egIsoInsert === 'function') { window.egIsoInsert(txt); return; }
        if (navigator.clipboard) { navigator.clipboard.writeText(txt).catch(function(){}); }
    };
    var OFFSET_SEL = <?= json_encode($iso_tool_dock_offset) ?>;
    function visW(el){ return (el && el.offsetParent !== null) ? Math.round(el.getBoundingClientRect().width) : 0; }
    function applyOffset(){
        var w = $('iso-win'); if (!w || w.style.display === 'none') return;
        var off = OFFSET_SEL ? visW(document.querySelector(OFFSET_SEL)) : 0;
        var g = $('gear-tool-window');          // 齒輪計算若也停靠開著，一併讓開，不互相遮住
        if (g && g.classList.contains('gear-docked')) off += visW(g);
        w.style.right = off + 'px';
    }
    var inited = false;
    window.openIsoTool = function(){
        var w = $('iso-win'); if (!w) return;
        if (!inited) {
            inited = true;
            fillSel('iso-hl', HOLE_L, '');
            fillSel('iso-sl', SHAFT_L, '');
            var justFocus = false;
            $('iso-d').addEventListener('focus', function(){ var el = this; justFocus = true; setTimeout(function(){ el.select(); }, 0); });
            $('iso-d').addEventListener('mouseup', function(e){ if (justFocus) { e.preventDefault(); justFocus = false; } });
            // 基本偏差：只取最後輸入的一個字（JS 例外），孔自動轉大寫、軸自動轉小寫
            [['iso-hl', 1], ['iso-sl', 0]].forEach(function(x){
                $(x[0]).addEventListener('input', function(){
                    var v = (this.value || '').replace(/\s/g, ''), n = v.length, out = v;
                    if (n >= 2) out = (/j/i.test(v.charAt(n - 2)) && /s/i.test(v.charAt(n - 1))) ? v.slice(-2) : v.slice(-1);
                    this.value = x[1] ? out.toUpperCase() : out.toLowerCase();
                });
            });
            ['iso-d','iso-hl','iso-hg','iso-sl','iso-sg'].forEach(function(id){
                $(id).addEventListener('input', calc); $(id).addEventListener('change', calc);
            });
            // Enter 依序往下一欄：公稱尺寸 → 孔基本偏差 → 孔等級 → 軸基本偏差 → 軸等級
            var ORDER = ['iso-d','iso-hl','iso-hg','iso-sl','iso-sg'];
            ORDER.forEach(function(id, i){
                var el = $(id);
                el.addEventListener('keydown', function(e){
                    if (e.key !== 'Enter') return;
                    e.preventDefault();
                    var nx = $(ORDER[i + 1]); if (nx) { nx.focus(); } else { el.blur(); }
                });
                if (id !== 'iso-d') el.addEventListener('focus', function(){ var t = this; setTimeout(function(){ t.select(); }, 0); });
            });
        }
        var host = document.getElementById('canvas-wrap');
        if (host && w.parentNode !== host) {
            if (getComputedStyle(host).position === 'static') host.style.position = 'relative';
            host.appendChild(w);
        }
        w.style.display = 'flex'; applyOffset(); calc();
        if (!w.getAttribute('data-off')) {
            w.setAttribute('data-off', '1');
            var mo = new MutationObserver(applyOffset);
            [OFFSET_SEL ? document.querySelector(OFFSET_SEL) : null, $('gear-tool-window')].forEach(function(el){
                if (el) mo.observe(el, { attributes: true, attributeFilter: ['class', 'style'] });
            });
            window.addEventListener('resize', applyOffset);
        }
        setTimeout(function(){ $('iso-d').focus(); }, 60);
    };
    window.closeIsoTool = function(){ var w = $('iso-win'); if (w) { w.style.display = 'none'; w.style.right = ''; } };
})();
</script>
<?php endif; ?>
