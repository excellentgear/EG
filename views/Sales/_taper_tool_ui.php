<?php
// c:\MAMP\htdocs\EGsystem\views\Sales\_taper_tool_ui.php
// ── 錐度計算工具（內錐孔／外錐：合檢具深度與車床預留）：畫面共用檔，唯一實作 ─────────
// 2026-12-07 新增。比照內齒計算（_ingear_tool_ui.php）、鍵槽計算的「外掛」做法：
// 獨立檔案、純前端、不依賴 jQuery、不引用呼叫端任何全域函式、不讀寫任何資料表，
// 所以任何頁面 include 都能用（批圖編輯器、訂單追蹤）。
// 用法（任何頁面）：
//   1) 在 </body> 前： $TAPER_TOOL_PDO = $pdo; include __DIR__.'/_taper_tool_ui.php';
//   2) 自己放一顆按鈕： <button onclick="openTaperTool()">錐度計算</button>
//      （要不要顯示用 $can_taper_calc 判斷，本檔會自動算好）
// 權限：沿用「齒輪計算」的規則（系統管理員或持有 ot_gear_calc 的角色＝設計專用），不另開角色。
//
// ── 算法（使用者 2026-12-07 定義的口徑）──────────────────────────────────────
//   錐度 1:K ＝ (大徑−小徑)/錐長 ＝ 1/K；半錐角 α：tanα ＝ (大徑−小徑)/(2·錐長) ＝ 1/(2K)
//   檢具距離 s（有號）：檢具基準面直徑 Dg ＝ 基準徑 + 2·t·s，t＝tanα
//     內錐孔：基準徑＝大徑，檢具從大徑進去，量「檢具端面到大徑面」的距離
//     外錐　：基準徑＝小徑，檢具（環規）從小徑進去，量「檢具端面到小徑面」的距離
//   車床尺寸（研磨前）的檢具距離：s_l ＝ s + (成品基準徑 − 車床基準徑)/(2t)
//   （內孔車床孔較小→檢具停得較外面；外錐車床較粗→檢具套得較淺）
//   車床尺寸公差只當「尺寸公差」，錐角以成品錐度為準（程式固定走同一個角度）。
require_once __DIR__ . '/../../src/common/gear_tool_lib.php';

if (!isset($can_taper_calc)) {
    if (isset($show_gear_tool)) {
        $can_taper_calc = (bool)$show_gear_tool;
    } else {
        $__tp_pdo = null;
        foreach ([$TAPER_TOOL_PDO ?? null, $pdo ?? null, $db ?? null] as $__tp_c) {
            if ($__tp_c instanceof PDO) { $__tp_pdo = $__tp_c; break; }
        }
        $can_taper_calc = $__tp_pdo ? gear_tool_can_use($__tp_pdo, intval($_SESSION['id'] ?? 0)) : false;
    }
}
// API 網址：由本檔所在資料夾對 DOCUMENT_ROOT 推導成網站絕對路徑（任何頁面 include 都指得到）
$__tp_dir  = str_replace(chr(92), '/', __DIR__);
$__tp_root = rtrim(str_replace(chr(92), '/', $_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
$__tp_api  = (strpos($__tp_dir, $__tp_root) === 0 ? substr($__tp_dir, strlen($__tp_root)) : '/EGsystem/views/Sales') . '/taper_tool_api.php';
?>
<?php if ($can_taper_calc): ?>
<style>
    #tp-win { position:fixed; z-index:10420; display:none; width:960px; max-width:96vw; top:8px; left:50%; transform:translateX(-50%);
        background:#fff; color:#333; border-radius:8px; box-shadow:0 12px 40px rgba(0,0,0,.35); border:1px solid #e0b27a;
        font-family:"Microsoft JhengHei","PingFang TC",sans-serif; font-size:12px; line-height:1.4; box-sizing:border-box; max-height:97vh; overflow:auto; }
    #tp-win * { box-sizing:border-box; }
    #tp-hdr { border-radius:8px 8px 0 0; background:linear-gradient(135deg,#4a2c0a,#c0711a); color:#fff; padding:7px 12px; display:flex; align-items:center; justify-content:space-between; cursor:move; user-select:none; position:sticky; top:0; z-index:2; }
    #tp-hdr .tp-title { font-weight:700; font-size:13px; }
    #tp-hdr button { background:rgba(255,255,255,.18); color:#fff; border:1px solid rgba(255,255,255,.5); border-radius:4px; padding:2px 9px; font-size:12px; cursor:pointer; margin-left:5px; }
    #tp-hdr button:hover { background:rgba(255,255,255,.32); }
    #tp-body { padding:8px 12px 10px; }
    #tp-cols { display:flex; gap:12px; align-items:flex-start; }
    #tp-left { width:430px; flex-shrink:0; }
    #tp-right { flex:1; min-width:0; }
    #tp-win .tp-card { border:1px solid #e3d3b8; border-radius:6px; margin-bottom:7px; overflow:hidden; }
    #tp-win .tp-ch { background:#F7E0BD; color:#5a3a12; font-weight:700; padding:3px 8px; font-size:11.5px; }
    #tp-win .tp-cb { padding:6px 8px; }
    #tp-win .tp-g { display:grid; grid-template-columns:78px 1fr 1fr 1fr; gap:4px 6px; align-items:center; }
    #tp-win .tp-g .h { font-size:10.5px; color:#8a6a3f; text-align:center; }
    #tp-win .tp-g .k { color:#6b4423; font-weight:600; font-size:11.5px; }
    #tp-win .tp-in { width:100%; padding:3px 5px; border:1px solid #c9b79c; border-radius:4px; background:#f3f3f3; font-size:12px; font-family:Consolas,monospace; color:#333; }
    #tp-win .tp-in:focus { outline:none; border-color:#c0711a; background:#fff; }
    #tp-win .tp-in.tp-bad { border-color:#DD5138; background:#fdeeea; }
    #tp-win select.tp-in { font-family:inherit; background:#fff; }
    #tp-win .tp-note { font-size:10.5px; color:#6b4423; background:#FBF1E1; border:1px solid #F0D2A0; border-radius:4px; padding:3px 8px; margin:4px 0 0; }
    #tp-win .tp-err { font-size:11px; color:#DD5138; min-height:15px; margin-top:2px; }
    #tp-win .tp-ref { color:#DD5138; font-weight:700; }
    #tp-win table.tp-t { width:100%; border-collapse:collapse; }
    #tp-win table.tp-t td { padding:2px 4px; vertical-align:top; }
    #tp-win table.tp-t td.k { color:#6b4423; width:44%; }
    #tp-win table.tp-t td.v { font-family:Consolas,monospace; font-weight:700; text-align:right; }
    #tp-win .tp-big { font-size:16px; color:#b85c0d; }
    #tp-win .tp-badge { display:block; margin:5px 0 2px; padding:4px 8px; border-radius:5px; font-weight:700; font-size:11.5px; }
    #tp-win .tp-ok   { background:#F7E0BD; color:#5a3a12; border:1px solid #e0b27a; }
    #tp-win .tp-warn { background:#F0A24B; color:#3d2200; }
    #tp-win .tp-ng   { background:#DD5138; color:#fff; }
    #tp-win .tp-btn { padding:3px 9px; border:1px solid #e0b27a; background:#fff; color:#b85c0d; border-radius:4px; font-size:11px; font-weight:600; cursor:pointer; }
    #tp-win .tp-btn:hover { background:#FBF1E1; }
    #tp-win svg { display:block; background:#fffdf9; border:1px solid #e3d3b8; border-radius:6px; width:100%; height:auto; margin-bottom:7px; }
    @media (max-width: 900px) { #tp-cols { flex-direction:column; } #tp-left { width:100%; } }
</style>

<template id="tp-tpl"><div id="tp-win">
  <div id="tp-hdr"><span class="tp-title"><i class="fa fa-cog"></i> 錐度計算（內錐孔／外錐　檢具深度與車床預留）</span>
    <span><button type="button" id="tp-save" title="把目前輸入的錐度基本資料記在這個料號上，下次開工具自動帶入" style="display:none">存入料號</button><button type="button" id="tp-copy" title="把目前輸入與計算結果複製成文字，可貼到圖面備註或訂單備註">複製結果</button><button type="button" id="tp-clear">清除</button><button type="button" id="tp-close">✕ 關閉</button></span></div>
  <div id="tp-body">
    <div class="tp-note" id="tp-part" style="display:none;margin:0 0 6px;"></div>
    <div id="tp-cols">
      <div id="tp-left">
        <div class="tp-card"><div class="tp-ch">① 型式與成品錐度（圖面標示）</div><div class="tp-cb">
          <div class="tp-g" style="grid-template-columns:78px 1fr;">
            <span class="k">型式</span>
            <select class="tp-in" id="tp-type"><option value="inner">內錐孔（檢具從大徑進去）</option><option value="outer">外錐（檢具從小徑進去）</option></select>
          </div>
          <div class="tp-g" style="margin-top:6px;"><span></span><span class="h">基本尺寸</span><span class="h">上偏差</span><span class="h">下偏差</span>
            <span class="k" id="tp-kD">大徑 Ø</span><input class="tp-in" id="tp-D" inputmode="decimal" autocomplete="off"><input class="tp-in" id="tp-Du" inputmode="decimal" autocomplete="off"><input class="tp-in" id="tp-Dl" inputmode="decimal" autocomplete="off">
            <span class="k" id="tp-kd">小徑 Ø</span><input class="tp-in" id="tp-d" inputmode="decimal" autocomplete="off"><input class="tp-in" id="tp-du" inputmode="decimal" autocomplete="off"><input class="tp-in" id="tp-dl" inputmode="decimal" autocomplete="off">
          </div>
          <div class="tp-g" style="margin-top:6px;grid-template-columns:78px 1fr 1fr 1fr;">
            <span class="k">錐長 L</span><input class="tp-in" id="tp-L" inputmode="decimal" autocomplete="off"><span></span><span></span>
            <span class="k">錐度 1 :</span><input class="tp-in" id="tp-K" inputmode="decimal" autocomplete="off"><span class="h" style="text-align:left;grid-column:span 2;">例 10 ＝ 1:10</span>
            <span class="k">半錐角 °</span><input class="tp-in" id="tp-A" inputmode="decimal" autocomplete="off"><span class="h" style="text-align:left;grid-column:span 2;">例 2.862</span>
          </div>
          <div class="tp-note">錐度三種填法擇一即可：<b>錐度 1:K</b>、<b>半錐角</b>、或<b>大徑＋小徑＋錐長</b>；缺的尺寸（如小徑、錐長）由系統自動推算。<span class="tp-ref">紅字端</span>＝檢具量測基準端。</div>
        </div></div>

        <div class="tp-card"><div class="tp-ch">② 合檢具的成品尺寸（圖面要求的檢具距離）</div><div class="tp-cb">
          <div class="tp-g" style="grid-template-columns:78px 1fr;"><span class="k">檢具位置</span><select class="tp-in" id="tp-sdir"></select></div>
          <div class="tp-g" style="margin-top:6px;"><span></span><span class="h">距離 s</span><span class="h">上偏差</span><span class="h">下偏差</span>
            <span class="k">成品距離</span><input class="tp-in" id="tp-s" inputmode="decimal" autocomplete="off"><input class="tp-in" id="tp-su" inputmode="decimal" autocomplete="off"><input class="tp-in" id="tp-sl" inputmode="decimal" autocomplete="off">
          </div>
          <div class="tp-note" id="tp-snote"></div>
        </div></div>

        <div class="tp-card"><div class="tp-ch">③ 車床尺寸（研磨前）</div><div class="tp-cb">
          <div class="tp-g"><span></span><span class="h">基本尺寸</span><span class="h">上偏差</span><span class="h">下偏差</span>
            <span class="k" id="tp-kLD">車床大徑 Ø</span><input class="tp-in" id="tp-LD" inputmode="decimal" autocomplete="off"><input class="tp-in" id="tp-LDu" inputmode="decimal" autocomplete="off"><input class="tp-in" id="tp-LDl" inputmode="decimal" autocomplete="off">
            <span class="k" id="tp-kLd">車床小徑 Ø</span><input class="tp-in" id="tp-Ld" inputmode="decimal" autocomplete="off"><input class="tp-in" id="tp-Ldu" inputmode="decimal" autocomplete="off"><input class="tp-in" id="tp-Ldl" inputmode="decimal" autocomplete="off">
          
            <span class="k" id="tp-kFA">大徑面預留</span><input class="tp-in" id="tp-FA" inputmode="decimal" autocomplete="off"><input class="tp-in" id="tp-FAu" inputmode="decimal" autocomplete="off"><input class="tp-in" id="tp-FAl" inputmode="decimal" autocomplete="off">
          </div>
          <div class="tp-note">只需填<span class="tp-ref">紅字基準端</span>的車床尺寸即可；<b>平面預留</b>＝該端量檢具距離的那個面，車床多留的軸向長度（之後要車／磨掉，<b>會影響錐長與檢具距離</b>；沒有就留空）。車床徑指<b>成品平面位置</b>處的錐面直徑，預留面的直徑由系統另外算出；另一端不填時依成品錐度自動建議。內錐孔車床孔要比成品小、外錐車床要比成品粗（留研磨量）。</div>
        </div></div>
        <div class="tp-err" id="tp-err"></div>
      </div>

      <div id="tp-right">
        <svg id="tp-svg" viewBox="0 0 460 310" aria-label="錐度示意圖"></svg>
        <div id="tp-r1" style="display:none"></div>
        <div class="tp-card"><div class="tp-ch">車床尺寸合進去的檢具距離</div><div class="tp-cb" id="tp-r2"></div></div>
      </div>
    </div>
  </div>
</div></template>
<div id="tp-container"></div>

<script>
(function(){
    'use strict';
    var inited = false, ctxD = 0, ctxNo = '';
    var API = <?= json_encode($__tp_api) ?>;
    var IDS = ['tp-D','tp-Du','tp-Dl','tp-d','tp-du','tp-dl','tp-L','tp-K','tp-A','tp-s','tp-su','tp-sl','tp-LD','tp-LDu','tp-LDl','tp-Ld','tp-Ldu','tp-Ldl','tp-FA','tp-FAu','tp-FAl'];
    function $(id){ return document.getElementById(id); }

    // 讀數值：空白＝null、格式不對＝NaN（全形正負號容錯）
    function num(id){
        var el = $(id); if (!el) return null;
        var s = el.value.trim().replace(/＋/g,'+').replace(/[－−]/g,'-');
        if (s === '') return null;
        var v = Number(s);
        return isFinite(v) ? v : NaN;
    }
    function f(v, n){ n = n == null ? 3 : n; var r = Number(v.toFixed(n)); if (Object.is(r,-0)) r = 0; return String(r); }
    function sf(v, n){ return (v >= 0 ? '+' : '') + f(v, n); }
    function z(v){ return v == null ? 0 : v; }   // 公差空白視為 0
    var DEG = 180 / Math.PI;

    function setLabels(type){
        var inner = type === 'inner';
        $('tp-kD').innerHTML = inner ? '<span class="tp-ref">★大徑 Ø</span>' : '大徑 Ø';
        $('tp-kd').innerHTML = inner ? '小徑 Ø' : '<span class="tp-ref">★小徑 Ø</span>';
        $('tp-kLD').innerHTML = inner ? '<span class="tp-ref">★車床大徑 Ø</span>' : '車床大徑 Ø';
        $('tp-kLd').innerHTML = inner ? '車床小徑 Ø' : '<span class="tp-ref">★車床小徑 Ø</span>';
        $('tp-kFA').textContent = inner ? '大徑面預留' : '小徑面預留';
        var sd = $('tp-sdir'), cur = sd.value || 'pos';
        sd.innerHTML = inner
          ? '<option value="pos">檢具端面伸出大徑面之外（s＞0）</option><option value="neg">檢具端面凹入大徑面之內（s＜0）</option>'
          : '<option value="pos">工件小徑面伸出檢具之外（s＞0）</option><option value="neg">工件小徑面凹入檢具之內（s＜0）</option>';
        sd.value = cur;
        $('tp-snote').innerHTML = inner
          ? '內孔：檢具<b>從大徑進去</b>，量<b>檢具端面到工件大徑面</b>的距離（填絕對值，位置用上面選單）。'
          : '外錐：檢具（環規）<b>從小徑進去</b>，量<b>檢具端面到工件小徑面</b>的距離（填絕對值，位置用上面選單）。';
    }

    function mark(id, bad){ var el = $(id); if (el) el.classList.toggle('tp-bad', !!bad); }

    function calc(){
        var type = $('tp-type').value, inner = type === 'inner';
        setLabels(type);
        var errs = [], bad = {};
        var v = {};
        IDS.forEach(function(id){ v[id] = num(id); if (Number.isNaN(v[id])) { bad[id] = 1; errs.push('有欄位不是有效數字'); } });
        // 正值檢查
        ['tp-D','tp-d','tp-L','tp-K','tp-A','tp-LD','tp-Ld'].forEach(function(id){
            if (v[id] != null && !Number.isNaN(v[id]) && v[id] <= 0) { bad[id] = 1; errs.push('尺寸必須大於 0'); }
        });
        if (v['tp-A'] != null && v['tp-A'] >= 89) { bad['tp-A'] = 1; errs.push('半錐角需小於 89°'); }
        // 偏差：下偏差不可大於上偏差
        [['tp-Du','tp-Dl'],['tp-du','tp-dl'],['tp-su','tp-sl'],['tp-LDu','tp-LDl'],['tp-Ldu','tp-Ldl'],['tp-FAu','tp-FAl']].forEach(function(p){
            if (v[p[0]] != null && v[p[1]] != null && v[p[1]] > v[p[0]]) { bad[p[1]] = 1; errs.push('下偏差不能大於上偏差（下偏差通常填負值）'); }
        });
        if (v['tp-FA'] != null && v['tp-FA'] < 0) { bad['tp-FA'] = 1; errs.push('平面預留不可為負值'); }
        IDS.forEach(function(id){ mark(id, bad[id]); });

        var D = v['tp-D'], d = v['tp-d'], L = v['tp-L'], K = v['tp-K'], A = v['tp-A'];
        var t = null, warn = [];
        if (K > 0) t = 1 / (2 * K);
        else if (A > 0 && A < 89) t = Math.tan(A / DEG);
        else if (D > 0 && d > 0 && L > 0 && D > d) t = (D - d) / (2 * L);
        if (K > 0 && A > 0 && Math.abs(Math.tan(A / DEG) - t) / t > 0.002) warn.push('半錐角與錐度 1:K 不一致，以錐度 1:K 為準');
        if (t != null && D > 0 && d > 0 && L > 0) {
            var t3 = (D - d) / (2 * L);
            if (Math.abs(t3 - t) / t > 0.002) warn.push('大徑、小徑、錐長算出的錐度（1:' + f(1/(2*t3), 3) + '）與填寫的錐度不一致，以錐度／半錐角為準');
        }
        if (D > 0 && d > 0 && D <= d) { bad['tp-d'] = 1; mark('tp-d', 1); errs.push('大徑必須大於小徑'); }

        var Dv = D, dv = d, Lv = L;
        if (t > 0) {
            if (Dv == null && dv != null && Lv != null) Dv = dv + 2 * Lv * t;
            if (dv == null && Dv != null && Lv != null) dv = Dv - 2 * Lv * t;
            if (Lv == null && Dv != null && dv != null && Dv > dv) Lv = (Dv - dv) / (2 * t);
        }
        var ang = t > 0 ? Math.atan(t) * DEG : null;
        var r1 = '';
        if (t > 0) {
            var inf = '';
            if (D == null && Dv != null) inf += '<tr><td class="k">大徑 Ø（推算）</td><td class="v">' + f(Dv) + '</td></tr>';
            if (d == null && dv != null) inf += '<tr><td class="k">小徑 Ø（推算）</td><td class="v">' + f(dv) + '</td></tr>';
            if (L == null && Lv != null) inf += '<tr><td class="k">錐長 L（推算）</td><td class="v">' + f(Lv) + '</td></tr>';
            if (K == null) inf += '<tr><td class="k">錐度（推算）</td><td class="v">1 : ' + f(1/(2*t), 3) + '</td></tr>';
            if (A == null) inf += '<tr><td class="k">半錐角（推算）</td><td class="v">' + f(ang, 4) + '°（' + f(Math.floor(ang)) + '° ' + f(((ang - Math.floor(ang)) * 60), 2) + '′）</td></tr>';
            inf += '<tr><td class="k">全錐角 2α</td><td class="v">' + f(ang * 2, 4) + '°</td></tr>';
            r1 = '<table class="tp-t">' + inf + '</table>';
        } else {
            r1 = '<div class="tp-note">請至少填：錐度 1:K、半錐角，或 大徑＋小徑＋錐長。</div>';
        }
        $('tp-r1').innerHTML = r1;

        // ── 檢具距離與車床 ──
        var refN = inner ? Dv : dv;
        var refUp = z(inner ? v['tp-Du'] : v['tp-du']), refLo = z(inner ? v['tp-Dl'] : v['tp-dl']);
        var sg = $('tp-sdir').value === 'neg' ? -1 : 1;
        var s = v['tp-s'], su = z(v['tp-su']), sl = z(v['tp-sl']);
        var rlN = inner ? v['tp-LD'] : v['tp-Ld'];
        var rlUp = z(inner ? v['tp-LDu'] : v['tp-Ldu']), rlLo = z(inner ? v['tp-LDl'] : v['tp-Ldl']);
        var r2 = '', calcOK = false, res = {};
        if (!(t > 0)) {
            r2 = '<div class="tp-note">先在左側填好成品錐度。</div>';
        } else if (refN == null) {
            r2 = '<div class="tp-note">請填<b>' + (inner ? '大徑' : '小徑') + '</b>（檢具基準端）。</div>';
        } else if (s == null) {
            r2 = '<div class="tp-note">請填「② 合檢具的成品尺寸」的成品距離。</div>';
        } else {
            var sN = sg * s, sA = sg * (s + sl), sB = sg * (s + su);
            var sLo = Math.min(sA, sB), sHi = Math.max(sA, sB);
            var Dg = refN + 2 * t * sN;
            r2 += '<table class="tp-t">'
              + '<tr><td class="k">成品檢具距離</td><td class="v">' + (sN < 0 ? '−' : '') + f(Math.abs(sN)) + ' ' + sf(su) + ' / ' + sf(sl) + '</td></tr>'
              + '<tr><td class="k">檢具基準面直徑 Ø（推算）</td><td class="v">' + f(Dg, 3) + '</td></tr>';
            // 由檢具距離公差反推基準端直徑容許範圍
            var bandUp = -2 * t * (sLo - sN), bandLo = -2 * t * (sHi - sN);
            var inBand = refUp <= bandUp + 1e-9 && refLo >= bandLo - 1e-9;
            r2 += '<tr><td class="k">距離公差容許的' + (inner ? '大' : '小') + '徑偏差</td><td class="v">' + sf(bandUp, 4) + ' / ' + sf(bandLo, 4) + '</td></tr></table>';
            r2 += '<span class="tp-badge ' + (inBand ? 'tp-ok' : 'tp-warn') + '">'
               + (inBand ? '✔ 圖面' + (inner ? '大' : '小') + '徑公差（' + sf(refUp) + ' / ' + sf(refLo) + '）在檢具距離公差容許範圍內'
                         : '⚠ 圖面' + (inner ? '大' : '小') + '徑公差（' + sf(refUp) + ' / ' + sf(refLo) + '）比檢具距離公差容許的更寬，距離公差可能無法保證') + '</span>';

            if (rlN != null) {
                var slN = sN + (refN - rlN) / (2 * t);
                var slA = sN + (refN - (rlN + rlLo)) / (2 * t);   // 車床徑最小
                var slB = sN + (refN - (rlN + rlUp)) / (2 * t);   // 車床徑最大
                // 平面預留 a：量檢具距離的面比成品面再多出 a（內孔往外、外錐往小徑端外），
                // 內孔量到的距離＝s − a、外錐＝s + a（沒填＝0）
                var fa = v['tp-FA'] != null ? v['tp-FA'] : 0, faMin = fa + z(v['tp-FAl']), faMax = fa + z(v['tp-FAu']);
                var fm = inner ? -1 : 1;
                var slM = slN + fm * fa;
                var mv = [slA + fm * faMin, slA + fm * faMax, slB + fm * faMin, slB + fm * faMax];
                var sgn = slM >= 0 ? 1 : -1;
                var dN = sgn * slM;
                var dLo = Math.min.apply(null, mv.map(function(x){ return sgn * x; })), dHi = Math.max.apply(null, mv.map(function(x){ return sgn * x; }));
                var pos = inner ? (sgn > 0 ? '檢具端面在大徑面外（伸出）' : '檢具端面在大徑面內（凹入）')
                                : (sgn > 0 ? '工件小徑面伸出檢具外' : '工件小徑面凹入檢具內');
                var stN, stMin, stMax;
                if (inner) { stN = (refN - rlN) / 2; stMin = ((refN + refLo) - (rlN + rlUp)) / 2; stMax = ((refN + refUp) - (rlN + rlLo)) / 2; }
                else       { stN = (rlN - refN) / 2; stMin = ((rlN + rlLo) - (refN + refUp)) / 2; stMax = ((rlN + rlUp) - (refN + refLo)) / 2; }
                r2 += '<hr style="margin:6px 0;border-top:1px dashed #e3d3b8">'
                  + '<table class="tp-t">'
                  + '<tr><td class="k">車床檢具距離（單向公差）</td><td class="v tp-big">' + f(dLo) + ' +' + f(dHi - dLo) + ' / 0</td></tr>'
                  + '<tr><td class="k">另一種標法</td><td class="v">' + f(dHi) + ' 0 / −' + f(dHi - dLo) + '</td></tr>'
                  + '<tr><td class="k">位置</td><td class="v" style="font-family:inherit;">' + pos + '</td></tr>'
                  + '<tr><td class="k">距離範圍</td><td class="v">' + f(dLo) + ' ～ ' + f(dHi) + '</td></tr>'
                  + (dHi - dLo > 1e-9 ? '<tr><td class="k">取中間值標註</td><td class="v">' + f((dLo + dHi) / 2) + ' ±' + f((dHi - dLo) / 2) + '</td></tr>' : '')
                  + (fa > 0 ? '<tr><td class="k">' + (inner ? '大' : '小') + '徑面預留</td><td class="v">' + f(fa) + ' ' + sf(z(v['tp-FAu'])) + ' / ' + sf(z(v['tp-FAl'])) + '</td></tr>'
                      + '<tr><td class="k">預留面處車床徑 Ø</td><td class="v">' + f(rlN + (inner ? 1 : -1) * 2 * t * fa, 3) + '</td></tr>' : '')
                  + '<tr><td class="k">車床錐面軸向位移</td><td class="v">' + sf(slN - sN) + '（相對成品錐面）</td></tr>'
                  + '<tr><td class="k">單邊研磨量（徑向）</td><td class="v">' + f(stN, 4) + '（最小 ' + f(stMin, 4) + ' ／ 最大 ' + f(stMax, 4) + '）</td></tr></table>';
                if (stMin <= 0) r2 += '<span class="tp-badge tp-ng">✖ 車床尺寸' + (stN <= 0 ? '沒有留研磨量（' + (inner ? '車床孔應比成品小' : '車床外徑應比成品粗') + '）' : '加上公差後可能沒有研磨量') + '</span>';
                else r2 += '<span class="tp-badge tp-ok">✔ 車床尺寸含公差後仍有研磨量（最小單邊 ' + f(stMin, 4) + '）</span>';
                // 另一端車床尺寸
                var othN = inner ? dv : Dv;
                var lthEnt = inner ? v['tp-Ld'] : v['tp-LD'];
                if (othN != null) {
                    var sug = othN + (rlN - refN);
                    r2 += '<div class="tp-note">另一端（' + (inner ? '小' : '大') + '徑）依成品錐度、兩端研磨量相同 → 建議車床尺寸 <b>Ø' + f(sug, 3) + '</b>'
                        + (lthEnt != null ? '；你填的 Ø' + f(lthEnt, 3) + '，差 ' + sf(lthEnt - sug, 3) : '') + '</div>';
                }
                var othL = lthEnt != null ? lthEnt : (othN != null ? othN + (rlN - refN) : null);
                var Ll = othL != null ? Math.abs(rlN - othL) / (2 * t) : null;
                if (Ll != null) {
                    if (fa > 0) r2 += '<div class="tp-note">含' + (inner ? '大' : '小') + '徑面預留，<b>從車床平面起算的錐長 ' + f(Ll + fa, 3) + '</b>（' + f(Ll, 3) + ' ＋ 預留 ' + f(fa, 3) + (faMax > faMin ? '，預留公差使錐長在 ' + f(Ll + faMin, 3) + ' ～ ' + f(Ll + faMax, 3) + '）' : '）') + '</div>';
                    r2 += '<div class="tp-note">車床錐長（成品平面起算） <b>' + f(Ll, 3) + '</b>' + (Lv != null ? '（成品錐長 ' + f(Lv, 3) + '，差 ' + sf(Ll - Lv, 3) + '）' : '')
                        + (Lv != null && Ll < Lv - 0.0005 ? '；其餘 ' + f(Lv - Ll, 3) + ' 為' + (inner ? '直孔' : '直圓') : '')
                        + (Lv != null && Ll > Lv + 0.0005 ? '；⚠ 車床錐長超過成品錐長' : '') + '（依' + (lthEnt != null ? '你填的' : '建議的') + '另一端車床徑 Ø' + f(othL, 3) + '）</div>';
                }
                res = { fa: fa, slM: slM, dN: dLo, up: dHi - dLo, lo: 0, pos: pos, rlN: rlN, slN: slN, stN: stN, Ll: Ll, sug: othN != null ? sug : null };
                calcOK = true;
            } else {
                r2 += '<div class="tp-note">填入<b>' + (inner ? '車床大徑' : '車床小徑') + '</b>即可算出車床尺寸合進去的檢具距離。</div>';
            }
            res.t = t; res.sN = sN; res.Dg = Dg;
        }
        if (warn.length) r2 += '<span class="tp-badge tp-warn">⚠ ' + warn.join('；') + '</span>';
        $('tp-r2').innerHTML = r2;
        var eu = {}; errs = errs.filter(function(e){ if (eu[e]) return false; eu[e] = 1; return true; });
        $('tp-err').textContent = errs.join('；');
        draw({ inner: inner, t: t, D: Dv, d: dv, L: Lv, ang: ang, sN: (s != null ? sg * s : null), s: s, sg: sg, res: res });
        lastCopy = buildCopy(type, Dv, dv, Lv, t, ang, s, sg, su, sl, res, v);
    }

    // ── 示意圖：依目前尺寸比例（有誇張限制）畫剖面 ──
    function draw(m){
        var svg = $('tp-svg'); if (!svg) return;
        var inner = m.inner, cy = 170, x0 = 160, Lv = 180, rL = 56, R = m.res || {};
        var ratio = (m.D > 0 && m.d > 0) ? Math.min(0.92, Math.max(0.45, m.d / m.D)) : 0.75;
        var rS = rL * ratio, slope = (rL - rS) / Lv;
        var scale = m.L > 0 ? Lv / m.L : 3;
        function px(v0){ if (v0 == null) return 30; var v = v0 * scale; if (v !== 0) v = Math.max(-46, Math.min(90, v)); if (Math.abs(v) < 14 && v !== 0) v = v < 0 ? -14 : 14; return v; }
        var sv = m.sN != null ? px(m.sN) : 30;
        var svl = R.slN != null ? px(R.slN) : null;
        var c = '#b85c0d', fillG = '#F7E0BD', fillW = '#EBD8B8', red = '#DD5138', tx = '#5a3a12', ora = '#c0711a';
        var o = '<defs><marker id="tpA" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="6" markerHeight="6" orient="auto-start-reverse"><path d="M0,1 L10,5 L0,9 Z" fill="' + red + '"/></marker>'
              + '<marker id="tpB" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="6" markerHeight="6" orient="auto-start-reverse"><path d="M0,1 L10,5 L0,9 Z" fill="' + ora + '"/></marker></defs>';
        o += '<line x1="20" y1="' + cy + '" x2="450" y2="' + cy + '" stroke="#999" stroke-dasharray="10 3 2 3"/>';
        function T(x, y, s, a, col){ return '<text x="' + x + '" y="' + y + '" font-size="11" font-weight="700" fill="' + (col || tx) + '" text-anchor="' + (a || 'middle') + '" font-family="Microsoft JhengHei,sans-serif">' + s + '</text>'; }
        function DIM(x1, y1, x2, y2, col, mk){ return '<line x1="' + x1 + '" y1="' + y1 + '" x2="' + x2 + '" y2="' + y2 + '" stroke="' + col + '" stroke-width="1.6" marker-start="url(#' + mk + ')" marker-end="url(#' + mk + ')"/>'; }
        function EXT(x, y1, y2, col){ return '<line x1="' + x + '" y1="' + y1 + '" x2="' + x + '" y2="' + y2 + '" stroke="' + col + '" stroke-dasharray="3 2"/>'; }
        // 車床面：與成品錐面平行、徑向偏移 off（內孔往內縮、外錐往外加粗），示意偏移放大成 5~14px
        var stock = R.stN != null ? R.stN : null;
        var off = stock != null ? Math.max(5, Math.min(14, Math.abs(stock) * 40)) * (stock >= 0 ? 1 : -1) : 0;
        var llx = (R.Ll != null && m.L > 0) ? Math.max(0, Math.min(Lv, R.Ll / m.L * Lv)) : Lv;
        var ap = (R.fa > 0) ? Math.max(8, Math.min(26, R.fa * scale)) : 0;
        var sLbl = function(n, v){ return n + (v != null ? '＝' + f(Math.abs(v)) : ''); };
        if (inner) {
            o += '<rect x="' + x0 + '" y="' + (cy - 86) + '" width="' + Lv + '" height="172" fill="' + fillW + '" stroke="#5a3a12" stroke-width="2"/>';
            o += '<polygon points="' + x0 + ',' + (cy - rL) + ' ' + (x0 + Lv) + ',' + (cy - rS) + ' ' + (x0 + Lv) + ',' + (cy + rS) + ' ' + x0 + ',' + (cy + rL) + '" fill="#fff" stroke="#5a3a12" stroke-width="2"/>';
            if (stock != null) {
                var rA = rL - off, rB = rA - slope * llx, rAf = rA + slope * ap;
                o += '<polygon points="' + (x0 - ap) + ',' + (cy - rAf) + ' ' + (x0 + llx) + ',' + (cy - rB) + ' ' + (x0 + Lv) + ',' + (cy - rB) + ' ' + (x0 + Lv) + ',' + (cy + rB) + ' ' + (x0 + llx) + ',' + (cy + rB) + ' ' + (x0 - ap) + ',' + (cy + rAf) + '" fill="rgba(192,113,26,.12)" stroke="' + ora + '" stroke-width="1.6" stroke-dasharray="5 3"/>';
                if (llx < Lv - 1) o += T(x0 + (llx + Lv) / 2, cy + 4, '直孔', 'middle', ora);
                if (ap > 0) o += T(x0 - ap - 2, cy + rAf + 14, '預留' + f(R.fa), 'end', ora);
                o += EXT(x0 + llx, cy - rB, cy - rB - 10, ora);
            }
            var xg = x0 - sv, rg = rL + (x0 - xg) * slope;
            o += '<polygon points="' + xg + ',' + (cy - rg) + ' ' + (x0 + Lv) + ',' + (cy - rS) + ' ' + (x0 + Lv) + ',' + (cy + rS) + ' ' + xg + ',' + (cy + rg) + '" fill="' + fillG + '" fill-opacity=".85" stroke="' + c + '" stroke-width="2"/>';
            var fl = sv >= 0 ? 12 : 0;   // 檢具外徑要比孔大（伸出時）才好量；凹入時才會比孔小
            o += '<rect x="' + (xg - 62) + '" y="' + (cy - 22) + '" width="62" height="44" fill="' + fillG + '" stroke="' + c + '" stroke-width="2"/>';
            o += '<rect x="' + (xg - 10) + '" y="' + (cy - rg - fl) + '" width="10" height="' + (2 * (rg + fl)) + '" fill="' + fillG + '" stroke="' + c + '" stroke-width="2"/>';
            var yTop = cy - rg - fl - 12;
            o += EXT(x0, cy - 86, yTop - 2, red) + EXT(xg, cy - rg - fl, yTop - 2, red);
            if (Math.abs(x0 - xg) > 1) o += DIM(xg, yTop, x0, yTop, red, 'tpA');
            o += T((xg + x0) / 2, yTop - 5, sLbl('成品 s', m.s), 'middle', red);
            if (svl != null) {
                var xl = x0 - svl, y2 = yTop - 22, xf = x0 - ap;
                o += '<line x1="' + xl + '" y1="' + (cy - rg - fl - 2) + '" x2="' + xl + '" y2="' + (y2 - 2) + '" stroke="' + ora + '" stroke-width="1.6" stroke-dasharray="5 3"/>';
                o += EXT(xf, yTop - 2, y2 - 2, ora);
                if (Math.abs(xf - xl) > 1) o += DIM(xl, y2, xf, y2, ora, 'tpB');
                o += T((xl + xf) / 2, y2 - 5, '車床 s′＝' + f(Math.abs(R.slM)), 'middle', ora);
            }
            o += T(x0 + 4, cy + rL + 16, '大徑 Ø' + (m.D != null ? f(m.D) : '?') + ' ★', 'start', red);
            o += T(x0 + Lv - 4, cy + rS + 16, '小徑 Ø' + (m.d != null ? f(m.d) : '?'), 'end');
            o += T(xg - 31, cy + 4, '檢具', 'middle');
        } else {
            var rSm = rL * ratio * 0.9, rLm = rL * 0.95, sl2 = (rLm - rSm) / Lv, x1 = x0 + 10;
            o += '<polygon points="' + x1 + ',' + (cy - rSm) + ' ' + (x1 + Lv) + ',' + (cy - rLm) + ' ' + (x1 + Lv) + ',' + (cy + rLm) + ' ' + x1 + ',' + (cy + rSm) + '" fill="' + fillW + '" stroke="#5a3a12" stroke-width="2"/>';
            if (stock != null) {
                var rA2 = rSm + off, rB2 = rA2 + sl2 * llx, rA2f = rA2 - sl2 * ap;
                o += '<polygon points="' + (x1 - ap) + ',' + (cy - rA2f) + ' ' + (x1 + llx) + ',' + (cy - rB2) + ' ' + (x1 + Lv) + ',' + (cy - rB2) + ' ' + (x1 + Lv) + ',' + (cy + rB2) + ' ' + (x1 + llx) + ',' + (cy + rB2) + ' ' + (x1 - ap) + ',' + (cy + rA2f) + '" fill="rgba(192,113,26,.12)" stroke="' + ora + '" stroke-width="1.6" stroke-dasharray="5 3"/>';
                if (llx < Lv - 1) o += T(x1 + (llx + Lv) / 2, cy + 4, '直圓', 'middle', ora);
                if (ap > 0) o += T(x1 - ap / 2, cy + rA2 + 30, '預留' + f(R.fa), 'middle', ora);
                o += EXT(x1 + llx, cy - rB2, cy - rB2 - 10, ora);
            }
            var xg2 = x1 + sv, rr = rSm + (xg2 - x1) * sl2, rw = 30;
            var xe = Math.min(x1 + Lv + 8, xg2 + 84), re = rSm + (xe - x1) * sl2;
            o += '<polygon points="' + xg2 + ',' + (cy - rr - rw) + ' ' + xe + ',' + (cy - re - rw) + ' ' + xe + ',' + (cy - re) + ' ' + xg2 + ',' + (cy - rr) + '" fill="' + fillG + '" stroke="' + c + '" stroke-width="2"/>';
            o += '<polygon points="' + xg2 + ',' + (cy + rr + rw) + ' ' + xe + ',' + (cy + re + rw) + ' ' + xe + ',' + (cy + re) + ' ' + xg2 + ',' + (cy + rr) + '" fill="' + fillG + '" stroke="' + c + '" stroke-width="2"/>';
            var yTop2 = cy - rr - rw - 12;
            o += EXT(x1, cy - rSm - 6, yTop2 - 2, red) + EXT(xg2, cy - rr - rw, yTop2 - 2, red);
            if (Math.abs(xg2 - x1) > 1) o += DIM(x1, yTop2, xg2, yTop2, red, 'tpA');
            o += T((x1 + xg2) / 2, yTop2 - 5, sLbl('成品 s', m.s), 'middle', red);
            if (svl != null) {
                var xl2 = x1 + svl, y22 = yTop2 - 22, xf2 = x1 - ap;
                o += '<line x1="' + xl2 + '" y1="' + (cy - rr - rw - 2) + '" x2="' + xl2 + '" y2="' + (y22 - 2) + '" stroke="' + ora + '" stroke-width="1.6" stroke-dasharray="5 3"/>';
                o += EXT(xf2, yTop2 - 2, y22 - 2, ora);
                if (Math.abs(xl2 - xf2) > 1) o += DIM(xf2, y22, xl2, y22, ora, 'tpB');
                o += T((xf2 + xl2) / 2, y22 - 5, '車床 s′＝' + f(Math.abs(R.slM)), 'middle', ora);
            }
            o += T(x1 - 4, cy + rSm + 16, '小徑 Ø' + (m.d != null ? f(m.d) : '?') + ' ★', 'end', red);
            o += T(x1 + Lv - 2, cy + rLm + 16, '大徑 Ø' + (m.D != null ? f(m.D) : '?'), 'end');
            o += T(xg2 + 40, cy - rr - 10, '檢具', 'middle');
        }
        var lx0 = inner ? x0 : x0 + 10;
        o += '<line x1="' + lx0 + '" y1="' + (cy + 98) + '" x2="' + (lx0 + Lv) + '" y2="' + (cy + 98) + '" stroke="#5a3a12" stroke-width="1.2" marker-start="url(#tpA)" marker-end="url(#tpA)"/>';
        o += T(lx0 + Lv / 2, cy + 112, '成品錐長 L＝' + (m.L != null ? f(m.L) : '?') + (R.Ll != null ? '　車床錐長＝' + f(R.Ll) : ''));
        o += T(10, 16, m.t > 0 ? ('錐度 1:' + f(1 / (2 * m.t), 3) + '　半錐角 ' + f(m.ang, 3) + '°　全錐角 2α ' + f(m.ang * 2, 4) + '°') : '（請填錐度）', 'start');
        o += T(10, 32, (inner ? '內錐孔剖面' : '外錐剖面') + '（示意，比例已誇張；虛線＝車床尺寸）', 'start', '#8a6a3f');
        svg.innerHTML = o;
    }

    var lastCopy = '';
    function buildCopy(type, D, d, L, t, ang, s, sg, su, sl, res, v){
        if (!(t > 0)) return '';
        var inner = type === 'inner';
        var a = (inner ? '內錐孔' : '外錐') + '　錐度 1:' + f(1 / (2 * t), 3) + '　半錐角 ' + f(ang, 4) + '°';
        if (D != null) a += '　大徑Ø' + f(D) + (v['tp-D'] != null && (v['tp-Du'] != null || v['tp-Dl'] != null) ? ' ' + sf(z(v['tp-Du'])) + '/' + sf(z(v['tp-Dl'])) : '');
        if (d != null) a += '　小徑Ø' + f(d) + (v['tp-d'] != null && (v['tp-du'] != null || v['tp-dl'] != null) ? ' ' + sf(z(v['tp-du'])) + '/' + sf(z(v['tp-dl'])) : '');
        if (L != null) a += '　錐長 ' + f(L);
        if (s != null) a += '\n成品檢具距離 ' + (sg < 0 ? '−' : '') + f(s) + ' ' + sf(su) + '/' + sf(sl) + '（' + (inner ? '檢具從大徑進，量檢具端面到大徑面' : '檢具從小徑進，量檢具端面到小徑面') + '）';
        if (res && res.dN != null) a += '\n車床' + (inner ? '大徑Ø' : '小徑Ø') + f(res.rlN) + ' → 合檢具距離 ' + f(res.dN) + ' ' + sf(res.up) + '/' + sf(res.lo) + '（' + res.pos + '）'
            + (res.sug != null ? '；另一端建議車床Ø' + f(res.sug) : '');
        return a;
    }

    function clearAll(){
        IDS.forEach(function(id){ var el = $(id); if (el) el.value = ''; });
        calc(); var el = $('tp-D'); if (el) el.focus();
    }

    function copyText(){
        if (!lastCopy) { alert('目前沒有可複製的結果，請先填入錐度與尺寸。'); return; }
        function done(){ var b = $('tp-copy'); if (!b) return; var o = b.textContent; b.textContent = '已複製'; setTimeout(function(){ b.textContent = o; }, 1200); }
        if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(lastCopy).then(done, fallback); else fallback();
        function fallback(){ var ta = document.createElement('textarea'); ta.value = lastCopy; ta.style.position = 'fixed'; ta.style.opacity = '0'; document.body.appendChild(ta); ta.select(); try { document.execCommand('copy'); done(); } catch(e) {} document.body.removeChild(ta); }
    }

    // Enter 跳下一欄（只綁在本視窗內，不動 document）；欄位聚焦自動全選（同一時間只留一個待執行）
    function wireKeys(win){
        var pend = null;
        win.addEventListener('focusin', function(e){
            var el = e.target; if (!el || el.tagName !== 'INPUT') return;
            if (pend) clearTimeout(pend);
            pend = setTimeout(function(){ pend = null; if (document.activeElement === el) { try { el.select(); } catch(x){} } }, 0);
        });
        win.addEventListener('dblclick', function(e){ var el = e.target; if (el && el.tagName === 'INPUT' && el.value !== '') { el.value = ''; calc(); } });
        win.addEventListener('keydown', function(e){
            if (e.key !== 'Enter') return;
            var el = e.target; if (!el || (el.tagName !== 'INPUT' && el.tagName !== 'SELECT')) return;
            var list = Array.prototype.slice.call(win.querySelectorAll('input.tp-in, select.tp-in'));
            var i = list.indexOf(el);
            e.preventDefault();
            if (i >= 0 && i < list.length - 1) list[i + 1].focus(); else el.blur();
        });
    }

    function drag(){
        var hdr = $('tp-hdr'), win = $('tp-win'); if (!hdr || !win) return;
        var sx, sy, sl, st;
        hdr.addEventListener('mousedown', function(e){
            if (e.target.tagName === 'BUTTON') return;
            var r = win.getBoundingClientRect();
            sx = e.clientX; sy = e.clientY; sl = r.left; st = r.top;
            win.style.transform = 'none'; win.style.left = sl + 'px'; win.style.top = st + 'px';
            document.addEventListener('mousemove', mv); document.addEventListener('mouseup', up);
            e.preventDefault();
        });
        function mv(e){ win.style.left = (sl + e.clientX - sx) + 'px'; win.style.top = Math.max(0, st + e.clientY - sy) + 'px'; }
        function up(){ document.removeEventListener('mousemove', mv); document.removeEventListener('mouseup', up); }
    }

    function ensure(){
        if (inited) return; inited = true;
        var tpl = $('tp-tpl'), cont = $('tp-container');
        if (tpl && cont) { cont.appendChild(document.importNode(tpl.content, true)); if (tpl.parentNode) tpl.parentNode.removeChild(tpl); }
        var win = $('tp-win');
        IDS.concat(['tp-type','tp-sdir']).forEach(function(id){ var el = $(id); if (el) { el.addEventListener('input', calc); el.addEventListener('change', calc); } });
        $('tp-clear').addEventListener('click', clearAll);
        $('tp-close').addEventListener('click', function(){ win.style.display = 'none'; });
        $('tp-copy').addEventListener('click', copyText);
        $('tp-save').addEventListener('click', savePart);
        wireKeys(win); drag(); calc();
    }

    // ── 料號記憶：呼叫端用 openTaperTool({dId, partNo}) 帶入料號主檔 id，才會出現「存入料號」並自動載入 ──
    function partMsg(t, bad){ var n = $('tp-part'); if (!n) return; n.style.display = t ? '' : 'none'; n.textContent = t || ''; n.style.color = bad ? '#DD5138' : ''; }
    function loadPart(){
        if (!ctxD) { partMsg(''); $('tp-save').style.display = 'none'; return; }
        $('tp-save').style.display = '';
        partMsg('料號 ' + (ctxNo || ('#' + ctxD)) + '：讀取已記憶的錐度資料…');
        fetch(API + '?action=get&d_id=' + ctxD, { credentials: 'same-origin' }).then(function(r){ return r.json(); }).then(function(j){
            if (!j.success) { partMsg(j.message || '讀取失敗', 1); return; }
            if (!j.found) { partMsg('料號 ' + (ctxNo || ('#' + ctxD)) + '：尚未記憶錐度資料，填好後按右上「存入料號」即可記住。'); return; }
            IDS.forEach(function(id){ var el = $(id); if (el) el.value = j.data[id] || ''; });
            if (j.data.type) $('tp-type').value = j.data.type;
            calc(); if (j.data.sdir) { $('tp-sdir').value = j.data.sdir; calc(); }
            partMsg('料號 ' + (ctxNo || ('#' + ctxD)) + '：已帶入記憶的錐度資料（' + (j.updated_by || '') + ' ' + (j.updated_at || '') + '）。');
        }).catch(function(){ partMsg('讀取失敗，請稍後再試', 1); });
    }
    function savePart(){
        if (!ctxD) return;
        var d = { type: $('tp-type').value, sdir: $('tp-sdir').value };
        IDS.forEach(function(id){ d[id] = ($(id).value || '').trim(); });
        var fd = new FormData(); fd.append('action', 'save'); fd.append('d_id', ctxD); fd.append('data', JSON.stringify(d));
        fetch(API, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function(r){ return r.json(); }).then(function(j){
            partMsg(j.success ? '料號 ' + (ctxNo || ('#' + ctxD)) + '：已記憶，下次開啟自動帶入。' : (j.message || '儲存失敗'), !j.success);
        }).catch(function(){ partMsg('儲存失敗，請稍後再試', 1); });
    }

    window.openTaperTool = function(opt){
        ensure();
        var nd = (opt && opt.dId) ? parseInt(opt.dId, 10) || 0 : 0;
        if (opt !== undefined || ctxD) { var changed = nd !== ctxD; ctxD = nd; ctxNo = (opt && opt.partNo) || ''; if (changed || nd) loadPart(); }
        var w = $('tp-win'); if (w) w.style.display = 'block';
        setTimeout(function(){ var el = $('tp-D'); if (el) el.focus(); }, 60);
    };
    window.closeTaperTool = function(){ var w = $('tp-win'); if (w) w.style.display = 'none'; };
})();
</script>
<?php endif; ?>
