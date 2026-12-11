<?php
// c:\MAMP\htdocs\EGsystem\views\Sales\_gear_mesh_tool_ui.php
// ── 兩齒輪互咬計算（基本計算＋建議跨齒厚／跨球徑與公差＋轉動動畫）：畫面共用檔，唯一實作 ──────
// 2026-12-11 新增。比照錐度／內齒計算的「外掛」做法：獨立檔案、不依賴 jQuery、不引用呼叫端任何
// 全域函式；計算全部走後端 API（views/Sales/gear_mesh_api.php → src/common/gear_mesh_lib.php），
// 本檔只負責輸入、顯示與 canvas 動畫。
// 用法（任何頁面）：
//   1) 在 </body> 前： $GEARMESH_TOOL_PDO = $pdo; include __DIR__.'/_gear_mesh_tool_ui.php';
//   2) 自己放一顆按鈕： <button onclick="openGearMeshTool()">兩齒輪互咬</button>
//      （要不要顯示用 $can_gearmesh_calc 判斷，本檔會自動算好；沿用齒輪計算權限，不另開角色）
require_once __DIR__ . '/../../src/common/gear_tool_lib.php';

if (!isset($can_gearmesh_calc)) {
    if (isset($show_gear_tool)) {
        $can_gearmesh_calc = (bool)$show_gear_tool;
    } else {
        $__gm_pdo = null;
        foreach ([$GEARMESH_TOOL_PDO ?? null, $pdo ?? null, $db ?? null] as $__gm_c) {
            if ($__gm_c instanceof PDO) { $__gm_pdo = $__gm_c; break; }
        }
        $can_gearmesh_calc = $__gm_pdo ? gear_tool_can_use($__gm_pdo, intval($_SESSION['id'] ?? 0)) : false;
    }
}
$__gm_dir  = str_replace(chr(92), '/', __DIR__);
$__gm_root = rtrim(str_replace(chr(92), '/', $_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
$__gm_api  = (strpos($__gm_dir, $__gm_root) === 0 ? substr($__gm_dir, strlen($__gm_root)) : '/EGsystem/views/Sales') . '/gear_mesh_api.php';
?>
<?php if ($can_gearmesh_calc): ?>
<style>
    #gm-win { position:fixed; z-index:10430; display:none; width:1040px; max-width:97vw; top:8px; left:50%; transform:translateX(-50%);
        background:#fff; color:#333; border-radius:8px; box-shadow:0 12px 40px rgba(0,0,0,.35); border:1px solid #e0b27a;
        font-family:"Microsoft JhengHei","PingFang TC",sans-serif; font-size:12px; line-height:1.4; box-sizing:border-box; max-height:97vh; overflow:auto; }
    #gm-win * { box-sizing:border-box; }
    #gm-hdr { border-radius:8px 8px 0 0; background:linear-gradient(135deg,#5b3a1a,#e67e22); color:#fff; padding:7px 12px; display:flex; align-items:center; justify-content:space-between; cursor:move; user-select:none; position:sticky; top:0; z-index:3; }
    #gm-hdr .gm-title { font-weight:700; font-size:13px; }
    #gm-hdr button { background:rgba(255,255,255,.18); color:#fff; border:1px solid rgba(255,255,255,.5); border-radius:4px; padding:2px 9px; font-size:12px; cursor:pointer; margin-left:5px; }
    #gm-hdr button:hover { background:rgba(255,255,255,.32); }
    #gm-body { padding:8px 12px 10px; }
    #gm-cols { display:flex; gap:12px; align-items:flex-start; }
    #gm-left { width:330px; flex-shrink:0; }
    #gm-right { flex:1; min-width:0; }
    #gm-win .gm-card { border:1px solid #e3d3b8; border-radius:6px; margin-bottom:7px; overflow:hidden; }
    #gm-win .gm-ch { background:#F7E0BD; color:#5a3a12; font-weight:700; padding:3px 8px; font-size:11.5px; }
    #gm-win .gm-cb { padding:6px 8px; }
    #gm-win .gm-g { display:grid; grid-template-columns:86px 1fr 1fr; gap:4px 6px; align-items:center; }
    #gm-win .gm-g .h { font-size:10.5px; color:#8a6a3f; text-align:center; }
    #gm-win .gm-g .k { color:#6b4423; font-weight:600; font-size:11.5px; }
    #gm-win .gm-in { width:100%; min-width:0; padding:3px 4px; border:1px solid #c9b79c; border-radius:4px; background:#f3f3f3; font-size:12px; font-family:Consolas,monospace; color:#333; }
    #gm-win .gm-in:focus { outline:none; border-color:#e67e22; background:#fff; }
    #gm-win .gm-in:disabled { background:#e6e0d6; color:#999; }
    #gm-win select.gm-in { font-family:inherit; background:#fff; }
    #gm-win .gm-note { font-size:10.5px; color:#6b4423; background:#FBF1E1; border:1px solid #F0D2A0; border-radius:4px; padding:3px 8px; margin:4px 0 0; }
    #gm-win .gm-err { font-size:11px; color:#DD5138; min-height:15px; margin-top:2px; font-weight:600; }
    #gm-win .gm-warn { background:#F0A24B; color:#3d2200; border-radius:5px; padding:4px 8px; margin:0 0 6px; font-size:11px; }
    #gm-win .gm-warn div { margin:1px 0; }
    #gm-win canvas { display:block; width:100%; background:#fffdf9; border:1px solid #e3d3b8; border-radius:6px; }
    #gm-win .gm-ctl { display:flex; flex-wrap:wrap; gap:4px 10px; align-items:center; margin:4px 0 6px; font-size:11px; color:#6b4423; }
    #gm-win .gm-ctl label { margin:0; font-weight:400; display:inline-flex; align-items:center; gap:3px; cursor:pointer; }
    #gm-win .gm-ctl select { padding:1px 3px; font-size:11px; border:1px solid #c9b79c; border-radius:4px; background:#fff; }
    #gm-win .gm-btn { padding:2px 9px; border:1px solid #e0b27a; background:#fff; color:#b85c0d; border-radius:4px; font-size:11px; font-weight:600; cursor:pointer; }
    #gm-win .gm-btn:hover { background:#FBF1E1; }
    #gm-win .gm-tabs { display:flex; gap:2px; border-bottom:2px solid #e0b27a; margin-bottom:5px; }
    #gm-win .gm-tab { padding:3px 12px; border:1px solid #e3d3b8; border-bottom:none; border-radius:5px 5px 0 0; background:#FBF1E1; color:#6b4423; font-size:11.5px; font-weight:600; cursor:pointer; }
    #gm-win .gm-tab.on { background:#e67e22; color:#fff; border-color:#e67e22; }
    #gm-win table.gm-t { width:100%; border-collapse:collapse; }
    #gm-win table.gm-t th { background:#F7E0BD; color:#5a3a12; padding:2px 6px; font-size:11px; text-align:center; }
    #gm-win table.gm-t td { padding:2px 6px; border-bottom:1px solid #f0e6d4; font-family:Consolas,monospace; text-align:right; font-weight:600; }
    #gm-win table.gm-t td.k { font-family:inherit; text-align:left; color:#6b4423; font-weight:400; }
    #gm-win table.gm-t tr.sec td { background:#FBF1E1; font-family:inherit; text-align:left; font-weight:700; color:#8a5a2b; }
    #gm-win .gm-big { color:#b85c0d; font-size:13px; }
    #gm-win .gm-tol { color:#8a5a2b; font-size:10.5px; font-weight:400; }
    @media (max-width: 860px) { #gm-cols { flex-direction:column; } #gm-left { width:100%; } }
</style>

<template id="gm-tpl"><div id="gm-win">
  <div id="gm-hdr"><span class="gm-title"><i class="fa fa-cogs"></i> 兩齒輪互咬計算（基本計算＋建議跨齒厚／跨球徑與公差＋動畫）</span>
    <span><button type="button" id="gm-copy" title="把輸入與計算結果複製成文字，可貼到圖面備註或訂單備註">複製結果</button><button type="button" id="gm-close">✕ 關閉</button></span></div>
  <div id="gm-body">
    <div id="gm-cols">
      <div id="gm-left">
        <div class="gm-card"><div class="gm-ch">① 齒輪規格（兩齒輪必須相同）</div><div class="gm-cb">
          <div class="gm-g">
            <span class="k">法面模數 mn</span><input class="gm-in" id="gm-mn" inputmode="decimal" autocomplete="off"><span></span>
            <span class="k">壓力角 αn °</span><input class="gm-in" id="gm-an" inputmode="decimal" autocomplete="off" value="20"><span></span>
            <span class="k">螺旋角 β °</span><input class="gm-in" id="gm-be" inputmode="decimal" autocomplete="off" value="0"><span class="h" style="text-align:left">正＝齒輪1右旋</span>
            <span class="k">齒頂高係數</span><input class="gm-in" id="gm-ha" inputmode="decimal" autocomplete="off" value="1"><span></span>
            <span class="k">頂隙係數 c*</span><input class="gm-in" id="gm-cs" inputmode="decimal" autocomplete="off" value="0.25"><span></span>
            <span class="k">齒寬 b</span><input class="gm-in" id="gm-b" inputmode="decimal" autocomplete="off"><span class="h" style="text-align:left">選填（算接觸比）</span>
          </div>
          <div class="gm-note"><b>齒頂高係數</b>＝齒頂高 ÷ 模數（標準齒 1）；<b>頂隙係數 c*</b>＝齒頂與對方齒根之間的間隙 ÷ 模數（標準 0.25），齒根圓用它算；<b>齒寬 b</b>＝齒的軸向寬度，只用來算斜齒的重合度與檢查跨齒厚量得到。標準齒不用改，齒寬可不填。</div>
        </div></div>

        <div class="gm-card"><div class="gm-ch">② 齒數與中心距</div><div class="gm-cb">
          <div class="gm-g">
            <span></span><span class="h">齒輪 1</span><span class="h">齒輪 2</span>
            <span class="k">齒數 z</span><input class="gm-in" id="gm-z1" inputmode="numeric" autocomplete="off"><input class="gm-in" id="gm-z2" inputmode="numeric" autocomplete="off">
          </div>
          <div class="gm-g" style="margin-top:6px;grid-template-columns:86px 1fr;">
            <span class="k">計算方式</span>
            <select class="gm-in" id="gm-mode"><option value="x">依轉位係數 → 算出中心距</option><option value="a">依中心距 → 算出轉位係數</option></select>
          </div>
          <div class="gm-g" style="margin-top:6px;">
            <span></span><span class="h">齒輪 1</span><span class="h">齒輪 2</span>
            <span class="k">轉位係數 x</span><input class="gm-in" id="gm-x1" inputmode="decimal" autocomplete="off"><input class="gm-in" id="gm-x2" inputmode="decimal" autocomplete="off">
          </div>
          <div class="gm-g" style="margin-top:6px;">
            <span class="k">中心距 a</span><input class="gm-in" id="gm-a" inputmode="decimal" autocomplete="off"><span class="h" style="text-align:left">設定中心距</span>
          </div>
          <div class="gm-note" id="gm-modenote"></div>
        </div></div>

        <div class="gm-card"><div class="gm-ch">③ 背隙與公差（用來反推齒厚公差）</div><div class="gm-cb">
          <div class="gm-g">
            <span class="k">法向背隙 jn</span><input class="gm-in" id="gm-jmin" inputmode="decimal" autocomplete="off" value="0.05"><input class="gm-in" id="gm-jmax" inputmode="decimal" autocomplete="off" value="0.12">
            <span class="k"></span><span class="h">最小</span><span class="h">最大</span>
            <span class="k">中心距公差 ±</span><input class="gm-in" id="gm-atol" inputmode="decimal" autocomplete="off" value="0"><span></span>
            <span class="k">齒輪1分攤 %</span><input class="gm-in" id="gm-share" inputmode="decimal" autocomplete="off" value="50"><span class="h" style="text-align:left">齒厚減薄分配</span>
          </div>
          <div class="gm-note">背隙範圍＋中心距公差 → 兩齒輪各自的<b>齒厚上下偏差</b> → 換成跨齒厚／跨球的尺寸與公差。</div>
        </div></div>

        <div class="gm-card"><div class="gm-ch">④ 跨球（跨銷）徑</div><div class="gm-cb">
          <div class="gm-g">
            <span></span><span class="h">齒輪 1</span><span class="h">齒輪 2</span>
            <span class="k">球徑 dp</span><input class="gm-in" id="gm-pin1" inputmode="decimal" autocomplete="off"><input class="gm-in" id="gm-pin2" inputmode="decimal" autocomplete="off">
          </div>
          <div class="gm-note">留空＝系統自動建議（接觸點落在節圓附近、不碰齒根的 0.1 mm 規格）。斜齒輪用<b>球</b>量測。</div>
        </div></div>
        <div class="gm-card"><div class="gm-ch">⑤ 已有齒輪的實測／圖面尺寸（反算中心距）</div><div class="gm-cb">
          <div class="gm-g">
            <span></span><span class="h">齒輪 1</span><span class="h">齒輪 2</span>
            <span class="k">跨齒數 k</span><input class="gm-in" id="gm-k1" inputmode="numeric" autocomplete="off"><input class="gm-in" id="gm-k2" inputmode="numeric" autocomplete="off">
            <span class="k">跨齒厚 W</span><input class="gm-in" id="gm-w1" inputmode="decimal" autocomplete="off"><input class="gm-in" id="gm-w2" inputmode="decimal" autocomplete="off">
            <span class="k">W 上偏差</span><input class="gm-in" id="gm-wu1" inputmode="decimal" autocomplete="off"><input class="gm-in" id="gm-wu2" inputmode="decimal" autocomplete="off">
            <span class="k">W 下偏差</span><input class="gm-in" id="gm-wl1" inputmode="decimal" autocomplete="off"><input class="gm-in" id="gm-wl2" inputmode="decimal" autocomplete="off">
            <span class="k">跨球值 M</span><input class="gm-in" id="gm-m1" inputmode="decimal" autocomplete="off"><input class="gm-in" id="gm-m2" inputmode="decimal" autocomplete="off">
            <span class="k">M 上偏差</span><input class="gm-in" id="gm-mu1" inputmode="decimal" autocomplete="off"><input class="gm-in" id="gm-mu2" inputmode="decimal" autocomplete="off">
            <span class="k">M 下偏差</span><input class="gm-in" id="gm-ml1" inputmode="decimal" autocomplete="off"><input class="gm-in" id="gm-ml2" inputmode="decimal" autocomplete="off">
          </div>
          <div class="gm-note">兩顆齒輪都要填<b>跨齒厚</b>或<b>跨球值</b>（球徑填在④）才會反算，可混用（齒輪1 用跨齒厚、齒輪2 用跨球）。偏差帶正負號，例 −0.03。算出這組齒輪<b>可用的中心距範圍</b>；若上方②也填了中心距，會判斷這個中心距行不行。</div>
        </div></div>
        <div class="gm-err" id="gm-err"></div>
      </div>

      <div id="gm-right">
        <div class="gm-warn" id="gm-warn" style="display:none"></div>
        <canvas id="gm-cv" width="640" height="300"></canvas>
        <div class="gm-ctl">
          <button type="button" class="gm-btn" id="gm-play">⏸ 暫停</button>
          <label><input type="checkbox" id="gm-sc-p" checked> 節圓</label>
          <label><input type="checkbox" id="gm-sc-b"> 基圓</label>
          <label><input type="checkbox" id="gm-sc-l"> 嚙合線</label>
        </div>
        <div style="font-size:10.5px;color:#8a6a3f;margin:-2px 0 6px;" id="gm-cvnote">動畫為橫截面示意（斜齒輪顯示端面齒形），固定慢速；齒厚已含背隙減薄。</div>
        <div class="gm-tabs"><span class="gm-tab on" data-t="base">基本計算</span><span class="gm-tab" data-t="span">跨齒厚（建議）</span><span class="gm-tab" data-t="pin">跨球／跨銷（建議）</span><span class="gm-tab" data-t="meas">實測反算中心距</span></div>
        <div id="gm-res"></div>
      </div>
    </div>
  </div>
</div></template>
<div id="gm-container"></div>

<script>
(function(){
    'use strict';
    var API = <?= json_encode($__gm_api) ?>;
    var MEAS_IDS = []; ['k','w','wu','wl','m','mu','ml'].forEach(function(n){ MEAS_IDS.push('gm-' + n + '1', 'gm-' + n + '2'); });
    var IDS = ['gm-mn','gm-an','gm-be','gm-ha','gm-cs','gm-b','gm-z1','gm-z2','gm-x1','gm-x2','gm-a','gm-jmin','gm-jmax','gm-atol','gm-share','gm-pin1','gm-pin2'].concat(MEAS_IDS);
    var KEY = { 'gm-mn':'mn','gm-an':'an','gm-be':'beta','gm-ha':'ha','gm-cs':'cs','gm-b':'b','gm-z1':'z1','gm-z2':'z2','gm-x1':'x1','gm-x2':'x2','gm-a':'a','gm-jmin':'jn_min','gm-jmax':'jn_max','gm-atol':'a_tol','gm-share':'share1','gm-pin1':'pin1','gm-pin2':'pin2' };
    var inited = false, seq = 0, timer = null, R = null, tab = 'base', lastCopy = '';
    var aManual = false;   // 中心距欄位是使用者親自輸入的才算（自動帶入的會隨規格變動）
    var theta = 0, last = 0, playing = true, raf = 0, cache = null;

    function $(id){ return document.getElementById(id); }
    function f(v, n){ if (v == null || isNaN(v)) return '—'; n = n == null ? 3 : n; var r = Number(v.toFixed(n)); if (Object.is(r, -0)) r = 0; return String(r); }
    function sg(v, n){ if (v == null || isNaN(v)) return '—'; return (v >= 0 ? '+' : '') + f(v, n); }
    function esc(s){ return String(s).replace(/[&<>"]/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }

    // ── 呼叫後端計算（輸入即算，300ms 防抖；舊回應丟棄）──
    function schedule(){ if (timer) clearTimeout(timer); timer = setTimeout(run, 300); }
    function run(){
        syncMode();
        var p = { mode: $('gm-mode').value };
        IDS.forEach(function(id){ p[KEY[id] || id.slice(3)] = ($(id).value || '').trim(); });
        if (p.mode === 'a' && !aManual) { p.mode = 'x'; p.a = ''; }   // 沒親自輸入中心距＝跟著規格算標準／無背隙中心距
        if (p.mn === '' || p.z1 === '' || p.z2 === '') { R = null; $('gm-err').textContent = ''; $('gm-warn').style.display = 'none'; $('gm-res').innerHTML = '<div class="gm-note">請填法面模數與兩齒輪齒數，其餘用預設值即可立即計算。</div>'; cache = null; return; }
        var my = ++seq;
        var fd = new FormData(); fd.append('action', 'calc'); fd.append('p', JSON.stringify(p));
        fetch(API, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function(r){ return r.json(); }).then(function(j){
            if (my !== seq) return;
            if (!j.success) { R = null; cache = null; $('gm-err').textContent = j.message || '計算失敗'; $('gm-warn').style.display = 'none'; $('gm-res').innerHTML = ''; return; }
            $('gm-err').textContent = ''; R = j; fillAuto(j); showWarn(j); render(); buildCache();
        }).catch(function(){ if (my === seq) $('gm-err').textContent = '連線失敗，請稍後再試'; });
    }
    // 依中心距模式：自動算出的 x 回填到「留空」的欄位旁提示，不改使用者輸入
    function syncMode(){
        var m = $('gm-mode').value;
        if (m === 'x') aManual = false;
        $('gm-a').disabled = (m === 'x');
        $('gm-modenote').textContent = m === 'x'
            ? '填兩齒輪的轉位係數（沒填視為 0），系統算出無背隙的中心距；背隙由齒厚減薄取得。'
            : '填設定的中心距：轉位係數合計由中心距反推；x 兩格都留空＝平均分配，只填一格＝另一格自動補足；兩格都填＝照填的算（背隙會含中心距加大的部分）。';
    }
    function fillAuto(j){
        if ($('gm-mode').value === 'x' || !aManual) { $('gm-a').value = f(j.pair.a, 4); }
    }
    function showWarn(j){
        var w = $('gm-warn');
        if (j.warn && j.warn.length) { w.style.display = ''; w.innerHTML = j.warn.map(function(t){ return t.indexOf('【干涉】') === 0 ? '<div style="background:#DD5138;color:#fff;border-radius:3px;padding:1px 5px;font-weight:700">⛔ ' + esc(t) + '</div>' : '<div>⚠ ' + esc(t) + '</div>'; }).join(''); }
        else w.style.display = 'none';
    }

    // ── 結果表 ──
    function render(){
        if (!R) return;
        var p = R.pair, g1 = R.gears[1], g2 = R.gears[2], h = '', c = [];
        function row(k, a, b){ return '<tr><td class="k">' + k + '</td><td>' + a + '</td><td>' + b + '</td></tr>'; }
        function sec(t){ return '<tr class="sec"><td colspan="3">' + t + '</td></tr>'; }
        var T = [];
        document.querySelectorAll('#gm-win .gm-tab').forEach(function(el){ el.classList.toggle('on', el.getAttribute('data-t') === tab); });
        if (tab === 'base') {
            h += '<table class="gm-t"><tr><th style="width:38%"></th><th>齒輪 1</th><th>齒輪 2</th></tr>';
            h += sec('嚙合（工作狀態）');
            h += row('中心距 a', '<span class="gm-big">' + f(p.a, 4) + '</span>', '標準中心距 a0 ＝ ' + f(p.a0, 4));
            h += row('中心距變位 y', f(p.y, 4), '轉位係數合計 ' + f(p.xsum, 4));
            h += row('工作壓力角 αwt', f(p.awt_deg, 4) + '°', '端面壓力角 αt ＝ ' + f(p.at_deg, 4) + '°');
            h += row('齒數比', f(p.ratio, 4), '旋向 ' + p.hand1 + ' / ' + p.hand2);
            h += row('橫向接觸比 εα', f(p.ea, 3), '重合度 εβ ' + f(p.eb, 3) + '　總 ' + f(p.e, 3));
            h += row('徑向頂隙（最小）', f(p.clr, 3), '');
            var cj = 1 / (Math.cos(p.awt_deg * Math.PI / 180) * Math.cos(p.bb_deg * Math.PI / 180));
            h += row('法向背隙 jn（齒厚減薄後，設定值）', '<span class="gm-big">' + f(R.input.jn_min, 3) + ' ～ ' + f(R.input.jn_max, 3) + '</span>', '含中心距公差 ±' + f(R.input.a_tol, 3));
            h += row('節圓圓周背隙 jt（換算）', f(R.input.jn_min * cj, 3) + ' ～ ' + f(R.input.jn_max * cj, 3), 'jt ＝ jn ÷ (cosαwt·cosβb)');
            h += row('齒厚不減薄時的背隙 jn0', f(p.jn0, 4), p.jn0 > 0.0005 ? '（中心距比無背隙大，已有背隙）' : (p.jn0 < -0.0005 ? '⛔ 負值＝卡死' : '（無背隙中心距）'));
            h += row('漸開線干涉餘裕', f(R.intf.m1, 3) + (R.intf.m1 < 0 ? ' ⛔' : ''), f(R.intf.m2, 3) + (R.intf.m2 < 0 ? ' ⛔' : ''));
            h += sec('齒輪尺寸');
            h += row('齒數 z', g1.z, g2.z);
            h += row('轉位係數 x', f(g1.x, 4), f(g2.x, 4));
            h += row('基準節圓徑 d', f(g1.d, 4), f(g2.d, 4));
            h += row('工作節圓徑 dw', f(g1.dw, 4), f(g2.dw, 4));
            h += row('基圓徑 db', f(g1.db, 4), f(g2.db, 4));
            h += row('齒頂圓徑 da', '<span class="gm-big">' + f(g1.da, 3) + '</span>', '<span class="gm-big">' + f(g2.da, 3) + '</span>');
            h += row('齒根圓徑 df', f(g1.df, 3), f(g2.df, 3));
            h += row('法向弧齒厚 sn', f(g1.sn, 4), f(g2.sn, 4));
            h += row('齒頂厚（端面）', f(g1.sat, 3), f(g2.sat, 3));
            h += row('不切齒最小 x', f(g1.x_min, 3), f(g2.x_min, 3));
            h += sec('齒厚公差（由背隙反推，法向）');
            h += row('齒厚上偏差 Es', sg(g1.Es, 4), sg(g2.Es, 4));
            h += row('齒厚下偏差 Ei', sg(g1.Ei, 4), sg(g2.Ei, 4));
            h += '</table>';
        } else if (tab === 'span') {
            h += '<table class="gm-t"><tr><th style="width:38%"></th><th>齒輪 1</th><th>齒輪 2</th></tr>';
            function sp(g){ return g.span; }
            h += row('建議跨齒數 k', '<span class="gm-big">' + sp(g1).k + '</span>', '<span class="gm-big">' + sp(g2).k + '</span>');
            h += row('跨齒厚 W（公稱，未減薄）', f(sp(g1).W, 3), f(sp(g2).W, 3));
            h += row('跨齒厚上限', '<span class="gm-big">' + f(sp(g1).W_max, 3) + '</span>', '<span class="gm-big">' + f(sp(g2).W_max, 3) + '</span>');
            h += row('跨齒厚下限', '<span class="gm-big">' + f(sp(g1).W_min, 3) + '</span>', '<span class="gm-big">' + f(sp(g2).W_min, 3) + '</span>');
            h += row('圖面標註', f(sp(g1).W_max, 3) + '<span class="gm-tol"> 公差 ' + f(sp(g1).W_max - sp(g1).W_min, 3) + '</span>', f(sp(g2).W_max, 3) + '<span class="gm-tol"> 公差 ' + f(sp(g2).W_max - sp(g2).W_min, 3) + '</span>');
            h += row('偏差（對公稱 W）', sg(sp(g1).W_max - sp(g1).W, 3) + ' / ' + sg(sp(g1).W_min - sp(g1).W, 3), sg(sp(g2).W_max - sp(g2).W, 3) + ' / ' + sg(sp(g2).W_min - sp(g2).W, 3));
            h += row('量測接觸點半徑', f(sp(g1).rc, 2), f(sp(g2).rc, 2));
            if (sp(g1).b_need > 0) h += row('斜齒所需最小齒寬', f(sp(g1).b_need, 1), f(sp(g2).b_need, 1));
            h += '</table><div class="gm-note">W ＝ mn·cosαn·[π(k−0.5)+z·invαt]+2·x·mn·sinαn；齒厚偏差 ΔSn → ΔW ＝ ΔSn·cosαn。k 取接觸點落在節圓附近且位於齒面有效範圍者。</div>';
        } else if (tab === 'meas') {
            var m = R.meas;
            if (!m) h += '<div class="gm-note">在左邊⑤填入兩顆齒輪的跨齒厚（或跨球值）與上下偏差，就會反算這組齒輪能用的中心距範圍。</div>';
            else if (m.partial) h += '<div class="gm-warn">' + m.warn.map(esc).join('<br>') + '</div>';
            else {
                h += '<table class="gm-t"><tr><th style="width:46%"></th><th colspan="2">結果</th></tr>';
                h += '<tr><td class="k">實測等效轉位係數 x（名義）</td><td>' + f(m.x[1], 4) + '</td><td>' + f(m.x[2], 4) + '</td></tr>';
                h += '<tr><td class="k">最小可用中心距（最厚齒、背隙＝下限）</td><td colspan="2"><span class="gm-big">' + f(m.a_min, 4) + '</span></td></tr>';
                h += '<tr><td class="k">建議中心距（名義齒厚、背隙取中間）</td><td colspan="2"><span class="gm-big">' + f(m.a_nom, 4) + '</span></td></tr>';
                h += '<tr><td class="k">最大可用中心距（最薄齒、背隙＝上限）</td><td colspan="2"><span class="gm-big">' + f(m.a_max, 4) + '</span></td></tr>';
                h += '<tr><td class="k">零背隙中心距（名義齒厚）</td><td colspan="2">' + f(m.a_zero, 4) + '</td></tr>';
                if (m.target) h += '<tr><td class="k">目標中心距 ' + f(m.target.a, 4) + ' 的背隙範圍</td><td colspan="2"><b style="color:' + (m.target.ok ? '#1e7e34' : '#DD5138') + '">' + f(m.target.jn_lo, 4) + ' ～ ' + f(m.target.jn_hi, 4) + (m.target.ok ? '　✔ 在範圍內' : '　✘ 超出 ' + f($('gm-jmin').value, 3) + '～' + f($('gm-jmax').value, 3)) + '</b></td></tr>';
                h += '</table>';
                if (m.ea != null) h += '<div class="gm-note">以建議中心距估算的橫向接觸比 ' + f(m.ea, 3) + '。</div>';
                (m.warn || []).concat(m.intf || []).forEach(function(t){ h += '<div class="gm-warn" style="margin-top:4px">' + (t.indexOf('【干涉】') === 0 ? '⛔ ' : '⚠ ') + esc(t) + '</div>'; });
            }
        } else {
            h += '<table class="gm-t"><tr><th style="width:38%"></th><th>齒輪 1</th><th>齒輪 2</th></tr>';
            var a1 = g1.pin, a2 = g2.pin;
            function pv(o, k, n){ return o ? f(o[k], n) : '—'; }
            h += row('球（銷）徑 dp', a1 ? '<span class="gm-big">' + f(a1.dp, 2) + '</span>' + (a1.auto ? '<span class="gm-tol"> 建議</span>' : '<span class="gm-tol"> 自填</span>') : '—',
                                      a2 ? '<span class="gm-big">' + f(a2.dp, 2) + '</span>' + (a2.auto ? '<span class="gm-tol"> 建議</span>' : '<span class="gm-tol"> 自填</span>') : '—');
            h += row('跨球值 M（公稱，未減薄）', pv(a1, 'M', 3), pv(a2, 'M', 3));
            h += row('M 上限', a1 ? '<span class="gm-big">' + f(a1.M_max, 3) + '</span>' : '—', a2 ? '<span class="gm-big">' + f(a2.M_max, 3) + '</span>' : '—');
            h += row('M 下限', a1 ? '<span class="gm-big">' + f(a1.M_min, 3) + '</span>' : '—', a2 ? '<span class="gm-big">' + f(a2.M_min, 3) + '</span>' : '—');
            h += row('圖面標註', a1 ? f(a1.M_max, 3) + '<span class="gm-tol"> 公差 ' + f(a1.M_max - a1.M_min, 3) + '</span>' : '—', a2 ? f(a2.M_max, 3) + '<span class="gm-tol"> 公差 ' + f(a2.M_max - a2.M_min, 3) + '</span>' : '—');
            h += row('偏差（對公稱 M）', a1 ? sg(a1.M_max - a1.M, 3) + ' / ' + sg(a1.M_min - a1.M, 3) : '—', a2 ? sg(a2.M_max - a2.M, 3) + ' / ' + sg(a2.M_min - a2.M, 3) : '—');
            h += row('球心接觸角 αk', a1 ? f(a1.ak, 3) + '°' : '—', a2 ? f(a2.ak, 3) + '°' : '—');
            h += row('接觸點半徑', a1 ? f(a1.rc, 2) : '—', a2 ? f(a2.rc, 2) : '—');
            h += '</table><div class="gm-note">偶數齒 M ＝ db/cosαk + dp；奇數齒再乘 cos(90°/z)。球徑自動建議＝接觸點最靠近節圓、球底不碰齒根的 0.1 mm 規格；要用現場現有的球／銷，直接在左邊④填球徑。</div>';
        }
        $('gm-res').innerHTML = h;
        lastCopy = buildCopy();
    }
    function buildCopy(){
        if (!R) return '';
        var p = R.pair, i = R.input, g1 = R.gears[1], g2 = R.gears[2], t = [];
        t.push('兩齒輪互咬：mn ' + i.mn + '  αn ' + i.an + '°  β ' + i.beta + '°  z1/z2 ' + i.z1 + '/' + i.z2);
        t.push('x1/x2 ' + f(g1.x, 4) + '/' + f(g2.x, 4) + '  中心距 a ' + f(p.a, 4) + '  αwt ' + f(p.awt_deg, 4) + '°  εα ' + f(p.ea, 3));
        t.push('背隙 jn ' + i.jn_min + '～' + i.jn_max + '  中心距公差 ±' + i.a_tol);
        [g1, g2].forEach(function(g){
            t.push('齒輪' + g.no + '：da ' + f(g.da, 3) + '  df ' + f(g.df, 3) + '  齒厚偏差 ' + sg(g.Es, 4) + '/' + sg(g.Ei, 4));
            t.push('　跨 ' + g.span.k + ' 齒 W ' + f(g.span.W_max, 3) + '（下限 ' + f(g.span.W_min, 3) + '）');
            if (g.pin) t.push('　跨球 dp ' + f(g.pin.dp, 2) + '  M ' + f(g.pin.M_max, 3) + '（下限 ' + f(g.pin.M_min, 3) + '）');
        });
        return t.join('\n');
    }

    // ── 動畫：齒形由後端回傳的半齒角與半徑建立（端面視角）──
    function invf(a){ return Math.tan(a) - a; }
    function outline(g){
        var z = g.z, pts = [], rb = g.rb, ra = g.ra, rf = g.rf, psi = g.psi_b, N = 10, r0 = Math.max(rb, rf);
        function off(r){ var al = Math.acos(Math.min(1, rb / r)); return psi - invf(al); }
        var offS = off(r0);
        for (var j = 0; j < z; j++) {
            var b = 2 * Math.PI * j / z;
            if (rf < rb) pts.push([rf, b - psi]);
            for (var i = 0; i <= N; i++) { var r = r0 + (ra - r0) * i / N; pts.push([r, b - off(r)]); }
            var ot = Math.max(0, off(ra));
            for (var i2 = N; i2 >= 0; i2--) { var r2 = r0 + (ra - r0) * i2 / N; pts.push([r2, b + off(r2)]); }
            if (rf < rb) pts.push([rf, b + psi]);
            var e = b + (rf < rb ? psi : offS), s = b + 2 * Math.PI / z - (rf < rb ? psi : offS);
            for (var k = 1; k <= 3; k++) { if (s > e) pts.push([rf, e + (s - e) * k / 4]); }
        }
        return pts;
    }
    function buildCache(){
        if (!R) { cache = null; return; }
        var g1 = R.gears[1], g2 = R.gears[2];
        cache = { g1: g1, g2: g2, o1: outline(g1), o2: outline(g2), a: R.pair.a, awt: R.pair.awt_deg * Math.PI / 180 };
        draw();
    }
    function path(ctx, pts){
        ctx.beginPath();
        for (var i = 0; i < pts.length; i++) { var x = pts[i][0] * Math.cos(pts[i][1]), y = pts[i][0] * Math.sin(pts[i][1]); if (i) ctx.lineTo(x, y); else ctx.moveTo(x, y); }
        ctx.closePath();
    }
    function circ(ctx, r, dash, col){ ctx.beginPath(); ctx.arc(0, 0, r, 0, 2 * Math.PI); ctx.setLineDash(dash || []); ctx.strokeStyle = col; ctx.stroke(); ctx.setLineDash([]); }
    function overlay(ctx, g, kind, sc){
        var z = g.z;
        ctx.lineWidth = 1.6 / sc;
        if (kind === 'span') {
            var k = g.span.k, phi = (k % 2 === 1) ? 0 : Math.PI / z, u = g.span.W / Math.cos(g.bb) / 2;
            var tx = g.rb * Math.cos(phi), ty = g.rb * Math.sin(phi), dx = -Math.sin(phi), dy = Math.cos(phi);
            ctx.strokeStyle = '#DD5138'; ctx.fillStyle = '#DD5138';
            ctx.beginPath(); ctx.moveTo(tx - dx * (u + 0.6), ty - dy * (u + 0.6)); ctx.lineTo(tx + dx * (u + 0.6), ty + dy * (u + 0.6)); ctx.stroke();
            [-u, u].forEach(function(s){ ctx.beginPath(); ctx.arc(tx + dx * s, ty + dy * s, 2.6 / sc, 0, 2 * Math.PI); ctx.fill(); });
        } else if (kind === 'pin' && g.pin) {
            var dp = g.pin.dp, rm = g.pin.dm / 2, a1 = Math.PI / z, a2 = (z % 2 === 0) ? a1 + Math.PI : Math.PI;
            ctx.strokeStyle = '#DD5138'; ctx.fillStyle = 'rgba(221,81,56,.35)';
            [a1, a2].forEach(function(a){ ctx.beginPath(); ctx.arc(rm * Math.cos(a), rm * Math.sin(a), dp / 2, 0, 2 * Math.PI); ctx.fill(); ctx.stroke(); });
            ctx.setLineDash([4 / sc, 3 / sc]); ctx.beginPath(); ctx.moveTo(rm * Math.cos(a1), rm * Math.sin(a1)); ctx.lineTo(rm * Math.cos(a2), rm * Math.sin(a2)); ctx.stroke(); ctx.setLineDash([]);
        }
    }
    function draw(){
        var cv = $('gm-cv'); if (!cv) return;
        var dpr = window.devicePixelRatio || 1, cw = cv.clientWidth || 640, ch = 300;
        if (cv.width !== Math.round(cw * dpr) || cv.height !== Math.round(ch * dpr)) { cv.width = Math.round(cw * dpr); cv.height = Math.round(ch * dpr); cv.style.height = ch + 'px'; }
        var ctx = cv.getContext('2d'); ctx.setTransform(dpr, 0, 0, dpr, 0, 0); ctx.clearRect(0, 0, cw, ch);
        if (!cache) { ctx.fillStyle = '#b8a283'; ctx.font = '13px sans-serif'; ctx.fillText('填入模數與齒數後顯示齒輪動畫', 20, ch / 2); return; }
        var g1 = cache.g1, g2 = cache.g2, a = cache.a;
        var totW = g1.ra + a + g2.ra, totH = 2 * Math.max(g1.ra, g2.ra), sc = Math.min((cw - 24) / totW, (ch - 24) / totH);
        var x1 = 12 + g1.ra * sc, y0 = ch / 2, x2 = x1 + a * sc;
        var t1 = theta, t2 = -theta * g1.z / g2.z;
        var showP = $('gm-sc-p').checked, showB = $('gm-sc-b').checked, showL = $('gm-sc-l').checked, ov = '', ovg = '';
        [[g1, cache.o1, x1, t1, 'rgba(247,224,189,.95)', 1], [g2, cache.o2, x2, t2 + Math.PI - Math.PI / g2.z, 'rgba(240,162,75,.55)', 2]].forEach(function(e){
            var g = e[0];
            ctx.save(); ctx.translate(e[2], y0); ctx.scale(sc, sc);
            ctx.rotate(e[3]);
            path(ctx, e[1]); ctx.fillStyle = e[4]; ctx.fill(); ctx.lineWidth = 1.2 / sc; ctx.strokeStyle = '#8a5a2b'; ctx.stroke();
            if (showP) circ(ctx, g.dw / 2, [5 / sc, 4 / sc], '#c0711a');
            if (showB) circ(ctx, g.rb, [2 / sc, 3 / sc], '#6b4423');
            ctx.beginPath(); ctx.arc(0, 0, 2.2 / sc, 0, 2 * Math.PI); ctx.fillStyle = '#8a5a2b'; ctx.fill();
            // 方向標記：齒輪0號齒畫一個小圓點，轉動時看得出角度
            ctx.beginPath(); ctx.arc((g.rf + 0.55 * (g.ra - g.rf)) , 0, 1.8 / sc, 0, 2 * Math.PI); ctx.fillStyle = '#DD5138'; ctx.fill();
            if (ov && String(e[5]) === ovg) overlay(ctx, g, ov, sc);
            ctx.restore();
        });
        if (showL) {
            var cw1 = cache.awt, rb1 = g1.rb * sc, rb2 = g2.rb * sc;
            // 嚙合線：切於兩基圓，與連心線夾 αwt
            var tx1 = x1 + rb1 * Math.cos(cw1), ty1 = y0 - rb1 * Math.sin(cw1), tx2 = x2 - rb2 * Math.cos(cw1), ty2 = y0 + rb2 * Math.sin(cw1);
            ctx.strokeStyle = '#DD5138'; ctx.lineWidth = 1.2; ctx.setLineDash([6, 3]); ctx.beginPath(); ctx.moveTo(tx1, ty1); ctx.lineTo(tx2, ty2); ctx.stroke(); ctx.setLineDash([]);
        }
        ctx.fillStyle = '#6b4423'; ctx.font = '11px sans-serif';
        ctx.fillText('齒輪1  z=' + g1.z, 8, 14); ctx.fillText('齒輪2  z=' + g2.z, cw - 70, 14);
        ctx.fillText('中心距 ' + f(a, 3), cw / 2 - 40, ch - 6);
    }
    function loop(ts){
        raf = 0;
        var w = $('gm-win'); if (!w || w.style.display === 'none') return;
        if (!last) last = ts; var dt = Math.min(0.1, (ts - last) / 1000); last = ts;
        if (playing) theta += dt * 0.1;
        draw(); raf = requestAnimationFrame(loop);
    }
    function start(){ if (!raf) { last = 0; raf = requestAnimationFrame(loop); } }

    function clearAll(){ aManual = false; ['gm-mn','gm-b','gm-z1','gm-z2','gm-x1','gm-x2','gm-a','gm-pin1','gm-pin2'].concat(MEAS_IDS).forEach(function(id){ $(id).value = ''; }); run(); $('gm-mn').focus(); }
    function copyText(){
        if (!lastCopy) { alert('目前沒有可複製的結果，請先填入模數與齒數。'); return; }
        function done(){ var b = $('gm-copy'); var o = b.textContent; b.textContent = '已複製'; setTimeout(function(){ b.textContent = o; }, 1200); }
        function fb(){ var ta = document.createElement('textarea'); ta.value = lastCopy; ta.style.position = 'fixed'; ta.style.opacity = '0'; document.body.appendChild(ta); ta.select(); try { document.execCommand('copy'); done(); } catch(e) {} document.body.removeChild(ta); }
        if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(lastCopy).then(done, fb); else fb();
    }
    function wireKeys(win){
        var pend = null;
        win.addEventListener('focusin', function(e){ var el = e.target; if (!el || el.tagName !== 'INPUT' || el.type === 'range' || el.type === 'checkbox') return; if (pend) clearTimeout(pend); pend = setTimeout(function(){ pend = null; if (document.activeElement === el) { try { el.select(); } catch(x){} } }, 0); });
        win.addEventListener('dblclick', function(e){ var el = e.target; if (el && el.tagName === 'INPUT' && el.type !== 'range' && el.type !== 'checkbox' && el.value !== '' && !el.disabled) { el.value = ''; if (el.id === 'gm-a') aManual = false; schedule(); } });
        win.addEventListener('keydown', function(e){
            if (e.key !== 'Enter') return; var el = e.target; if (!el || (el.tagName !== 'INPUT' && el.tagName !== 'SELECT') || el.type === 'range') return;
            var list = Array.prototype.slice.call(win.querySelectorAll('input.gm-in, select.gm-in')).filter(function(x){ return !x.disabled; });
            var i = list.indexOf(el); e.preventDefault(); if (i >= 0 && i < list.length - 1) list[i + 1].focus(); else el.blur();
        });
    }
    function drag(){
        var hdr = $('gm-hdr'), win = $('gm-win'), sx, sy, sl, st;
        hdr.addEventListener('mousedown', function(e){
            if (e.target.tagName === 'BUTTON') return;
            var r = win.getBoundingClientRect(); sx = e.clientX; sy = e.clientY; sl = r.left; st = r.top;
            win.style.transform = 'none'; win.style.left = sl + 'px'; win.style.top = st + 'px';
            document.addEventListener('mousemove', mv); document.addEventListener('mouseup', up); e.preventDefault();
        });
        function mv(e){ win.style.left = (sl + e.clientX - sx) + 'px'; win.style.top = Math.max(0, st + e.clientY - sy) + 'px'; }
        function up(){ document.removeEventListener('mousemove', mv); document.removeEventListener('mouseup', up); }
    }
    function ensure(){
        if (inited) return; inited = true;
        var tpl = $('gm-tpl'), cont = $('gm-container');
        if (tpl && cont) { cont.appendChild(document.importNode(tpl.content, true)); if (tpl.parentNode) tpl.parentNode.removeChild(tpl); }
        var win = $('gm-win');
        IDS.concat(['gm-mode']).forEach(function(id){ var el = $(id); el.addEventListener('input', schedule); el.addEventListener('change', schedule); });
        ['gm-sc-p','gm-sc-b','gm-sc-l'].forEach(function(id){ $(id).addEventListener('change', draw); });
        $('gm-play').addEventListener('click', function(){ playing = !playing; this.textContent = playing ? '⏸ 暫停' : '▶ 播放'; });
        win.querySelectorAll('.gm-tab').forEach(function(el){ el.addEventListener('click', function(){ tab = el.getAttribute('data-t'); render(); }); });
        $('gm-close').addEventListener('click', function(){ win.style.display = 'none'; });
        $('gm-copy').addEventListener('click', copyText);
        $('gm-a').addEventListener('input', function(e){ if (e.isTrusted) aManual = this.value.trim() !== ''; });
        wireKeys(win); drag(); syncMode(); run();
    }
    // opt.values：{mn, an, beta, z1, z2, x1, x2, a} 預帶值（選填）
    window.openGearMeshTool = function(opt){
        ensure();
        if (opt && opt.values) { var m = { mn:'gm-mn', an:'gm-an', beta:'gm-be', z1:'gm-z1', z2:'gm-z2', x1:'gm-x1', x2:'gm-x2', a:'gm-a', b:'gm-b' }; Object.keys(m).forEach(function(k){ if (opt.values[k] != null && $(m[k])) $(m[k]).value = opt.values[k]; }); run(); }
        var w = $('gm-win'); w.style.display = 'block'; start(); draw();
        setTimeout(function(){ var el = $('gm-mn'); if (el && !el.value) el.focus(); }, 60);
    };
    window.closeGearMeshTool = function(){ var w = $('gm-win'); if (w) w.style.display = 'none'; };
})();
</script>
<?php endif; ?>
