<?php
/**
 * 刀具詢價 UI 片段（2026-11-18）——由 views/pm/inquiry_sheet.php 分三段 include：
 *   $TI_PART = 'style'   → CSS（放在 <style> 內）
 *   $TI_PART = 'pane'    → 「刀具詢價」分頁本體（放在 .right_col 內）
 *   $TI_PART = 'modals'  → 新增／編輯、廠商回覆、設定三個跳窗（放在 body 內）
 *   $TI_PART = 'script'  → JS（放在主 script 之後，沿用主頁的 esc／openMask／closeMask／CSRF／PERM）
 * 資料介面 src/store/ToolInq_API.php；共用邏輯 src/common/tool_inq_lib.php。
 */
$TI_PART = $TI_PART ?? '';
if ($TI_PART === 'style') { ?>
.ti-tabs { display:flex; gap:4px; border-bottom:2px solid #E8D5B5; margin:6px 0 10px; clear:both; }
.ti-tabs button { height:34px; padding:0 18px; border:1px solid #E8D5B5; border-bottom:none; border-radius:6px 6px 0 0; background:#FDF8EF; color:#8A5A2B; font-size:14px; cursor:pointer; margin-bottom:-2px; }
.ti-sub { display:flex; gap:6px; margin:4px 0 8px; }
.ti-sub button { height:30px; padding:0 16px; border:1px solid #D8BE93; border-radius:15px; background:#fff; color:#8A5A2B; font-size:13px; cursor:pointer; }
.ti-sub button.on { background:#8A5A2B; color:#fff; border-color:#8A5A2B; font-weight:bold; }
.ti-dl td { vertical-align:top; } .ti-dl pre { white-space:pre-wrap; word-break:break-all; font-size:11.5px; background:#FDF8EF; border:1px solid #E8D5B5; border-radius:4px; padding:6px 8px; margin:4px 0; max-height:260px; overflow:auto; }
.ti-tabs button.on { background:#F0A24B; color:#fff; border-color:#d98a33; font-weight:bold; }
.ti-sec { border:1px solid #E8D5B5; border-radius:6px; margin:12px 0; background:#fff; }
.ti-sec > h5 { margin:0; padding:7px 12px; background:#FBF2DE; color:#8A5A2B; font-size:14px; font-weight:bold; border-bottom:1px solid #E8D5B5; border-radius:6px 6px 0 0; display:flex; align-items:center; gap:10px; flex-wrap:wrap; }
.ti-sec > h5 small { font-weight:normal; color:#8a6d45; font-size:12px; }
.ti-row { display:grid; grid-template-columns:230px minmax(0,1fr); gap:8px; align-items:start; padding:6px 12px; border-top:1px dashed #EADFC8; }
.ti-row:first-of-type { border-top:none; }
.ti-row > label { margin:0; padding-top:5px; font-size:13px; color:#5b3a1e; line-height:1.35; }
.ti-row > label small { display:block; color:#8a6d45; font-size:11.5px; }
.ti-cell { display:flex; gap:8px; flex-wrap:wrap; align-items:center; min-width:0; }
#tsBody { overflow-x:hidden; }
#tsBody .ti-ck, #tvMask .ti-ck { white-space:normal; align-items:flex-start; }
#tsBody .ti-unit, #tsBody label small { white-space:normal; word-break:break-word; }
.ti-cell input[type=text], .ti-cell input[type=number], .ti-cell select { height:30px; border:1px solid #D8BE93; border-radius:4px; padding:0 8px; font-size:13px; color:#5b3a1e; background:#fff; }
.ti-cell input.w80 { width:80px; } .ti-cell input.w110 { width:110px; } .ti-cell input.w160 { width:160px; } .ti-cell select.w110 { width:110px; }
.ti-cell textarea { width:100%; min-height:62px; border:1px solid #D8BE93; border-radius:4px; padding:6px 8px; font-size:13px; }
.ti-cell .ti-unit { font-size:12px; color:#8a6d45; }
.ti-cell .ti-ck { display:inline-flex; align-items:center; gap:3px; font-size:12.5px; color:#5b3a1e; margin:0; white-space:nowrap; cursor:pointer; }
.ti-cell .ti-ck input { margin:0; }
.ti-cell input.ti-bad, .ti-cell select.ti-bad { border-color:#DD5138 !important; background:#FFF1EE; }
.ti-err { color:#C4442D; font-size:12px; width:100%; display:none; }
.ti-err.show { display:block; }
.ti-badge { font-size:11px; border-radius:3px; padding:1px 7px; color:#8A5A2B; background:#F7E0BD; white-space:nowrap; }
.ti-badge.confirmed { background:#F0A24B; color:#fff; } .ti-badge.manual { background:#8A5A2B; color:#fff; } .ti-badge.standard { background:#d6c3a3; color:#5b3a1e; }
.ti-mini { height:26px; padding:0 8px; border:1px solid #D8BE93; border-radius:4px; background:#fff; color:#8A5A2B; font-size:12px; cursor:pointer; }
.ti-mini:hover { background:#F7E0BD; }
.ti-bind { display:inline-flex; align-items:center; gap:6px; background:#F7E0BD; color:#5b3a1e; border-radius:12px; padding:2px 10px; font-size:12.5px; }
.ti-bind b { color:#8A5A2B; } .ti-bind span.x { cursor:pointer; color:#DD5138; font-weight:bold; }
.ti-sug { position:fixed; z-index:9600; background:#fff; border:1px solid #D8BE93; border-radius:5px; box-shadow:0 6px 18px rgba(0,0,0,.2); max-height:260px; overflow:auto; display:none; min-width:320px; }
.ti-sug div { padding:6px 10px; font-size:13px; color:#5b3a1e; cursor:pointer; border-bottom:1px solid #F3EADB; }
.ti-sug div:hover { background:#FBF2DE; } .ti-sug div small { color:#8a6d45; margin-left:6px; }
.ti-chips { display:flex; gap:6px; flex-wrap:wrap; }
.ti-chip { display:inline-flex; align-items:center; gap:5px; background:#FBF2DE; border:1px solid #E8D5B5; border-radius:14px; padding:2px 10px; font-size:12.5px; color:#5b3a1e; }
.ti-chip span.x { cursor:pointer; color:#DD5138; font-weight:bold; } .ti-chip.lock span.x { display:none; }
.ti-att { display:flex; align-items:center; gap:8px; font-size:12.5px; padding:3px 0; flex-wrap:wrap; }
.ti-att .cat { background:#8A5A2B; color:#fff; border-radius:3px; padding:0 7px; font-size:11px; white-space:nowrap; }
.ti-att a { color:#b5762a; } .ti-att .del { color:#DD5138; cursor:pointer; font-weight:bold; }
.ti-upl { display:flex; gap:8px; align-items:center; flex-wrap:wrap; margin-top:6px; padding-top:6px; border-top:1px dashed #EADFC8; }
.ti-upl select, .ti-upl input[type=text] { height:30px; border:1px solid #D8BE93; border-radius:4px; padding:0 8px; font-size:13px; }
.ti-card { border:1px solid #E8D5B5; border-radius:6px; background:#fff; margin-bottom:8px; }
.ti-card-hd { display:flex; align-items:center; gap:12px; flex-wrap:wrap; padding:8px 12px; background:#FBF2DE; border-bottom:1px solid #E8D5B5; border-radius:6px 6px 0 0; }
.ti-card-hd .no { font-weight:bold; color:#b5762a; font-size:13.5px; } .ti-card-hd .dt { font-size:11px; color:#999; display:block; }
.ti-card-hd .ti-part-link { cursor:pointer; text-decoration:underline dotted; } .ti-card-hd .ti-part-link:hover { color:#DD5138; }
.ti-card-hd .part { font-weight:bold; color:#5b3a1e; font-size:14px; } .ti-card-hd .cust { font-size:12px; color:#8a6d45; }
.ti-type { font-size:11px; font-weight:bold; color:#fff; background:#8A5A2B; border-radius:3px; padding:2px 8px; white-space:nowrap; }
.ti-tagpill { display:inline-block; font-size:12px; font-weight:bold; border-radius:10px; padding:1px 10px; line-height:1.5; }
/* 刀種：滾刀＝琥珀橘、鉋齒刀＝赭紅；齒型：外齒＝淺砂（深棕字）、內齒＝深棕 */
.ti-tag-hob { background:#D98A33; color:#fff; } .ti-tag-shaper { background:#A33F2A; color:#fff; }
.ti-tag-ext { background:#F7E0BD; color:#5b3a1e; border:1px solid #D8BE93; } .ti-tag-int { background:#6B4423; color:#fff; } .ti-tag-dresser { background:#2E7D4F; color:#fff; }
.ti-st { font-size:11px; border-radius:10px; padding:2px 10px; background:#F7E0BD; color:#5b3a1e; font-weight:bold; }
.ti-st.waiting { background:#F7E0BD; } .ti-st.replied { background:#F0A24B; color:#fff; } .ti-st.ordered { background:#d98a33; color:#fff; } .ti-st.received { background:#8A5A2B; color:#fff; } .ti-st.closed, .ti-st.void, .ti-st.none { background:#e6dccb; color:#7a6446; }
.ti-card-sum { padding:6px 12px; font-size:12.5px; color:#5b3a1e; }
.ti-kv { display:inline-block; margin:1px 12px 1px 0; font-size:12.5px; color:#5b3a1e; white-space:nowrap; }
.ti-kv .k { color:#8a6d45; font-size:11.5px; margin-right:4px; }
.ti-vt { width:100%; border-collapse:collapse; font-size:12.5px; }
.ti-vt th { background:#FDF8EF; color:#8A5A2B; text-align:left; padding:4px 8px; border-top:1px solid #EADFC8; font-weight:bold; }
.ti-vt td { padding:4px 8px; border-top:1px solid #F3EADB; color:#5b3a1e; vertical-align:middle; } .ti-vt td span { line-height:1.3; }
.ti-vt tr.void td { color:#aaa; text-decoration:line-through; }
.ti-late { color:#C4442D; font-weight:bold; }
.ti-card.overdue { border:2px solid #DD5138; box-shadow:0 0 0 2px #FBE1DB; }
.ti-card.overdue .ti-card-hd { background:#FBE1DB; border-bottom-color:#DD5138; }
.ti-flag { font-size:11px; font-weight:bold; color:#fff; border-radius:3px; padding:2px 8px; white-space:nowrap; background:#D98A33; }
.ti-flag.hold { background:#6B4423; }
.ti-pin { font-size:11px; font-weight:bold; color:#fff; background:#DD5138; border-radius:3px; padding:2px 8px; white-space:nowrap; }
.ti-od-note { padding:6px 12px; background:#FFF1EE; color:#C4442D; font-size:12.5px; font-weight:bold; border-bottom:1px solid #F6C9BF; }
#tOverdueBar { margin:0 0 8px; padding:8px 12px; background:#FBE1DB; border:1px solid #DD5138; border-radius:6px; color:#8f2b18; font-size:13px; font-weight:bold; }
.ti-catbtns { display:inline-flex; gap:6px; flex-wrap:wrap; }
.ti-catbtn { height:30px; padding:0 14px; border:1px solid #D8BE93; border-radius:15px; background:#fff; color:#8A5A2B; font-size:13px; cursor:pointer; }
.ti-catbtn:hover { background:#F7E0BD; } .ti-catbtn.on { background:#F0A24B; color:#fff; border-color:#d98a33; font-weight:bold; }
.ti-stage { display:flex; gap:8px; align-items:center; flex-wrap:wrap; padding:8px 12px; background:#FDF8EF; border:1px dashed #D8BE93; border-radius:6px; margin:12px 0; font-size:13px; color:#5b3a1e; }
#paneTool .iq-toolbar { flex-wrap:nowrap; }
#paneTool .iq-toolbar input[type=text], #paneTool .iq-toolbar select { min-width:0; flex:0 1 auto; }
#paneTool .iq-toolbar button, #paneTool .iq-toolbar label { flex:none; white-space:nowrap; }
.ti-opt-row { display:flex; gap:6px; align-items:center; margin:4px 0; flex-wrap:wrap; }
.ti-opt-row input[type=text] { height:28px; border:1px solid #D8BE93; border-radius:4px; padding:0 8px; width:170px; }
@media (max-width:760px){ .ti-row { grid-template-columns:1fr; } }
<?php return; }

if ($TI_PART === 'pane') { ?>
<div id="paneTool" style="display:none;">
    <div class="ti-sub"><button type="button" data-sub="main" class="on">詢價單</button><button type="button" data-sub="dellog">刪除紀錄</button><button type="button" data-sub="nobuy">未下訂</button></div>
    <div id="tMain">
    <div class="iq-toolbar">
        <label>年度</label><select id="tfYear"><option value="<?= date('Y') ?>" selected><?= date('Y') ?></option><option value="">全部</option></select>
        <label>刀種</label><select id="tfType"><option value="">全部</option><option value="shaper">鉋齒刀</option><option value="hob">滾刀</option><option value="dresser">鑽石修整輪</option></select>
        <label>狀態</label><select id="tfStatus"><option value="">全部</option><option value="waiting">等待報價</option><option value="replied">尚未下訂</option><option value="ordered">尚未到貨</option><option value="received">已到貨</option><option value="pending">到貨待處理（未入庫／出貨）</option><option value="closed">已結案</option></select>
        <input type="text" id="tfCust" placeholder="客戶" style="width:120px;" title="客戶名稱（簡稱或全名）"><input type="text" id="tfPart" placeholder="料號／圖號" style="width:140px;"><input type="text" id="tfVendor" placeholder="廠商編號／名稱" style="width:140px;"><input type="text" id="tfKw" placeholder="其他：單號／建單人／備註" style="width:180px;">
        <label>每頁</label><select id="tfPsize"><option>5</option><option selected>10</option><option>20</option><option>50</option></select>
        <?php if (!empty($perms['canToolAdmin'])): ?><button id="tBtnSet" type="button"><i class="fa fa-cog"></i> 設定</button><?php endif; ?>
        <?php if ($perms['canCreate'] || !empty($perms['canToolAdmin'])): ?><button id="tBtnNew" type="button" class="btn-warm" style="margin-left:auto;"><i class="fa fa-plus"></i> 新增刀具詢價</button><?php endif; ?>
    </div>
    <div id="tOverdueBar" style="display:none;"></div>
    <div class="iq-pager" id="tPager"></div>
    <div id="tList"><div style="text-align:center;color:#999;padding:20px;">載入中…</div></div>
    </div>
    <div id="tNoBuyPane" style="display:none;">
        <div class="ti-unit" style="display:block;margin:6px 0;">被設為「客戶未下訂」的刀具詢價單會從詢價單清單隱藏（篩選狀態／客戶／料號／廠商／其他時才會出現），並在這裡集中列出。可取消未下訂狀態，或修改綁定的報價單（OP單）。</div>
        <div class="iq-pager" id="tNbPager"></div>
        <div id="tNbList"></div>
    </div>
    <div id="tDelPane" style="display:none;">
        <div class="ti-unit" style="display:block;margin:6px 0;">被刪除的刀具詢價單會保留單據內容、刪除日期時間與刪除人員。刀具詢價管理員／管理員看得到全部，其他人只看得到自己建立的單。</div>
        <div class="iq-pager" id="tDelPager"></div>
        <div id="tDelList"></div>
    </div>
</div>
<?php return; }

if ($TI_PART === 'modals') { ?>
<!-- ══ 刀具詢價：新增／編輯 ══ -->
<div class="iq-mask" id="tiMask"><div class="iq-modal" style="max-width:1020px;">
    <div class="m-head"><span id="tiTitle">新增刀具詢價</span><span class="m-close" onclick="closeMask('tiMask')">✕</span></div>
    <div class="m-body" id="tiBody" style="max-height:74vh;">
        <div class="ti-sec"><h5>基本資料</h5>
            <div class="ti-row"><label>詢價單號／日期／詢價人</label><div class="ti-cell"><input type="text" id="tiNo" class="w110 ro-auto" readonly><input type="text" id="tiDate" class="w110 ro-auto" readonly><input type="text" id="tiWho" class="w110 ro-auto" readonly></div></div>
            <div class="ti-row"><label>工件編號 Workpiece No.<small>輸入料號搜尋主檔並挑選＝綁定料號，客戶自動帶入</small></label>
                <div class="ti-cell"><input type="text" id="tiPart" class="w160" placeholder="輸入料號或圖號搜尋…" autocomplete="off" style="width:260px;">
                    <span id="tiPartTag" class="ti-bind" style="display:none;"></span><span id="tiPartOk" title="已綁定主檔料號" style="display:none;color:#2e9d4f;font-size:20px;font-weight:bold;line-height:1;">✔</span>
                    <select id="tiGearSel" style="display:none;" title="這個料號有多組齒輪規格，選一組帶入"></select><div class="ti-err" id="tiErrPart"></div></div></div>
            <div class="ti-row"><label>客戶</label><div class="ti-cell"><input type="text" id="tiCust" class="ro-auto" readonly style="width:260px;" placeholder="綁定料號後自動帶入（不可自行輸入）"><span class="ti-unit" id="tiCustHint"></span></div></div>
            <div class="ti-row"><label>需求支數</label><div class="ti-cell"><input type="number" id="tiQty" class="w110" min="1" step="1" inputmode="numeric"><span class="ti-unit">支（選填）</span><div class="ti-err" id="tiErrQty"></div></div></div>
        </div>

        <div class="ti-sec"><h5>工件規格 <small>有料號齒輪資料會自動帶入，皆可手動修改；齒頂徑～齒面寬可勾「已確認」或「標準」</small></h5>
            <div class="ti-row"><label>外齒輪 ／ 內齒輪<small>External / Internal Gear</small></label><div class="ti-cell">
                <label class="ti-ck"><input type="radio" name="tiIo" value="ext" checked> <span class="ti-tagpill ti-tag-ext">外齒</span></label><label class="ti-ck"><input type="radio" name="tiIo" value="int"> <span class="ti-tagpill ti-tag-int">內齒</span></label></div></div>
            <div class="ti-row"><label>模數<small>Module</small></label><div class="ti-cell">
                <select id="tiModT" class="w80" style="width:80px"><option value="M">M</option><option value="CP">CP</option><option value="DP">DP</option></select>
                <input type="number" id="tiModV" class="w110" step="any" min="0"><span id="tiModStub" style="display:none;"> ／ <input type="number" id="tiModV2" class="w110" step="any" min="0" data-eg-hint="短齒的齒深，如 20/40 填 40（選填）" style="width:90px"></span><span class="ti-unit" id="tiModHint"></span><div class="ti-err" id="tiErrMod"></div></div></div>
            <div class="ti-row"><label>壓力角<small>Pressure angle</small></label><div class="ti-cell"><input type="number" id="tiPa" class="w110" step="any" value="20"><span class="ti-unit">度</span><div class="ti-err" id="tiErrPa"></div></div></div>
            <div class="ti-row"><label>齒數<small>No. of teeth</small></label><div class="ti-cell"><input type="number" id="tiZ" class="w110" step="1" min="1"><div class="ti-err" id="tiErrZ"></div></div></div>
            <div class="ti-row"><label>螺旋角<small>Helix angle（未填＝0）</small></label><div class="ti-cell">
                <label class="ti-ck"><input type="radio" name="tiHx" value="dec" checked> 十進位</label><label class="ti-ck"><input type="radio" name="tiHx" value="dms"> 度分秒</label>
                <span id="tiHxDec"><input type="number" id="tiHxD" class="w110" step="any" min="0"> <span class="ti-unit">度</span></span>
                <span id="tiHxDms" style="display:none;"><input type="number" id="tiHxDd" class="w80" min="0" step="1" style="width:64px"> °
                    <input type="number" id="tiHxMm" class="w80" min="0" max="59" step="1" style="width:64px"> ′ <input type="number" id="tiHxSs" class="w80" min="0" max="59.99" step="any" style="width:72px"> ″</span>
                <span class="ti-unit" id="tiHxConv"></span>
                <select id="tiHxDir" class="w110"><option value="">方向：—</option><option value="RH">右旋 RH</option><option value="LH">左旋 LH</option></select><div class="ti-err" id="tiErrHx"></div></div></div>
            <div class="ti-row"><label>轉位係數 x<small>供自動計算用（選填，預設 0）</small></label><div class="ti-cell"><input type="number" id="tiX" class="w110" step="any"><div class="ti-err" id="tiErrX"></div></div></div>
            <div id="tiCalcWrap"></div>
        </div>

        <div class="ti-sec"><h5>刀具 <small>鉋齒刀或滾刀擇一（皆選填）</small></h5>
            <div class="ti-row"><label>刀具種類</label><div class="ti-cell">
                <label class="ti-ck"><input type="radio" name="tiTt" value="shaper"> <span class="ti-tagpill ti-tag-shaper">鉋齒刀 Shaper</span></label><label class="ti-ck"><input type="radio" name="tiTt" value="hob"> <span class="ti-tagpill ti-tag-hob">滾刀 HOB</span></label><label class="ti-ck"><input type="radio" name="tiTt" value="dresser"> <span class="ti-tagpill ti-tag-dresser">鑽石修整輪 Diamond Dresser</span></label>
                <button type="button" class="ti-mini" id="tiTtClr">清除選擇</button><span class="ti-unit" id="tiToolHint" style="color:#b5762a;"></span></div></div>
            <div id="tiToolWrap"></div>
        </div>

        <div class="ti-sec"><h5>特殊修整要求 <small>Special modification requirement</small></h5>
            <div class="ti-row"><label>倒角量<small>Semi-topping amount</small></label><div class="ti-cell"><input type="text" id="tiChamfer" class="w160" maxlength="60" placeholder="例：依設計"></div></div>
            <div class="ti-row"><label>放磨量<small>Stock removal</small></label><div class="ti-cell"><input type="text" id="tiStock" class="w160" maxlength="60"></div></div>
            <div class="ti-row"><label>備註<small>Remark（例：工件硬度 HRC29-32）</small></label><div class="ti-cell"><textarea id="tiToolRemark" maxlength="1000"></textarea></div></div>
        </div>

        <div class="ti-sec"><h5>詢價廠商 <small>輸入廠商編號／名稱模糊搜尋後點選；可多家</small></h5>
            <div class="ti-row"><label>加入廠商</label><div class="ti-cell"><input type="text" id="tiVSearch" placeholder="輸入廠商編號或名稱…" autocomplete="off" style="width:320px;"><div class="ti-chips" id="tiChips" style="width:100%;"></div></div></div>
        </div>

        <div class="ti-sec"><h5>詢價附件 <small>圖面、規格書、刀圖…（新增時就能上傳，存檔後才正式歸屬）</small></h5>
            <div style="padding:6px 12px;"><div id="tiAtt"></div>
                <div class="ti-upl"><span class="ti-unit">類別（必選）</span><span class="ti-catbtns" id="tiAttCat" data-val=""></span>
                    <input type="file" id="tiAttFile"><input type="text" id="tiAttNote" placeholder="說明（選填）" style="width:180px;"><button type="button" class="ti-mini" id="tiAttBtn">上傳</button><span class="ti-unit" id="tiAttMsg"></span></div></div>
        </div>
    </div>
    <div class="m-foot"><button onclick="closeMask('tiMask')">取消</button><button class="b-ok" id="tiSave">儲存</button></div>
</div></div>

<!-- ══ 刀具詢價：廠商回覆／下單／交期 ══ -->
<div class="iq-mask" id="tvMask"><div class="iq-modal" style="max-width:820px;">
    <div class="m-head"><span id="tvTitle">廠商回覆</span><span class="m-close" onclick="closeMask('tvMask')">✕</span></div>
    <div class="m-body" style="max-height:74vh;">
        <div id="tvInfo" style="font-size:12.5px;color:#8a6d45;margin-bottom:6px;"></div>
        <div class="ti-sec"><h5>① 廠商回覆內容 <small>廠商回覆後先填這裡</small></h5>
            <div class="ti-row"><label>廠商回覆日<small>預設今天</small></label><div class="ti-cell"><input type="date" id="tvReply"></div></div>
            <div class="ti-row"><label>廠商單價</label><div class="ti-cell"><select id="tvCur" class="w80" style="width:80px"></select><input type="number" id="tvPrice" class="w110" step="any" min="0"><div class="ti-err" id="tvErrPrice"></div></div></div>
            <div class="ti-row"><label>交期天數<small>廠商回覆的交貨天數</small></label><div class="ti-cell"><input type="number" id="tvLead" class="w110" step="1" min="0"><span class="ti-unit">天</span>
                <label class="ti-ck"><input type="radio" name="tvUnit" value="work" checked> 上班日</label><label class="ti-ck"><input type="radio" name="tvUnit" value="cal"> 日曆日</label></div></div>
            <div class="ti-row"><label>廠商備註</label><div class="ti-cell"><textarea id="tvNote" maxlength="1000"></textarea></div></div>
            <div class="ti-row"><label>廠商提供的附件<small>報價單、刀圖…</small></label><div class="ti-cell" style="display:block;"><div id="tvAtt"></div>
                <div class="ti-upl" style="border-top:none;margin-top:0;"><span class="ti-unit">類別（必選）</span><span class="ti-catbtns" id="tvAttCat" data-val=""></span>
                    <input type="file" id="tvAttFile"><input type="text" id="tvAttNote" placeholder="說明（選填）" style="width:160px;"><button type="button" class="ti-mini" id="tvAttBtn">上傳</button><span class="ti-unit" id="tvAttMsg"></span></div></div></div>
        </div>
        <div class="ti-stage" id="tvOrderBar"><span>決定向這家廠商下單時：</span><button type="button" class="ti-mini warm" id="tvDoOrder" style="height:30px;">② 下訂</button></div>
        <div class="ti-sec" id="tvOrderSec" style="display:none;"><h5>② 下訂與交期提醒</h5>
            <div class="ti-row"><label>下訂日</label><div class="ti-cell"><input type="date" id="tvOrder"></div></div>
            <div class="ti-row"><label>交期<small>留空時，儲存會依「下訂日＋交期天數」自動算出</small></label><div class="ti-cell"><input type="date" id="tvDue"><button type="button" class="ti-mini" id="tvDueCalc">依交期天數算出</button></div></div>
            <div class="ti-row"><label>交期前提醒<small>交期前 N 天、以及逾期各通知一次（建單人＋其單位主管）</small></label><div class="ti-cell"><input type="number" id="tvRemind" class="w80" style="width:80px" step="1" min="0" max="60" value="3"><span class="ti-unit">天（0＝交期當天才提醒）</span><div class="ti-err" id="tvErrRemind"></div></div></div>
            <div class="ti-row" id="tvToolRow"><label>刀號<small>廠商的刀號；下訂後可自動在主檔建立刀具料號</small></label><div class="ti-cell">
                <input type="text" id="tvToolNo" maxlength="100" style="width:200px;" placeholder="輸入刀號">
                <button type="button" class="ti-mini warm" id="tvToolMake" style="height:30px;">建立料號並綁定</button>
                <button type="button" class="ti-mini" id="tvToolUnbind" style="display:none;">解除綁定</button>
                <span class="ti-unit" id="tvToolMsg"></span></div></div>
        </div>
        <div class="ti-stage" id="tvRecvBar" style="display:none;"><input type="hidden" id="tvRecv"><span id="tvRecvTxt"></span><span id="tvQtyWrap">到貨數量 <input type="number" id="tvRecvQty" step="1" min="1" style="width:90px;height:30px;border:1px solid #D8BE93;border-radius:4px;padding:0 6px;"> 個　</span><button type="button" class="ti-mini warm" id="tvDoRecv" style="height:30px;">③ 已到貨</button><button type="button" class="ti-mini" id="tvUndoRecv" style="display:none;">取消到貨</button></div>
        <div class="ti-sec" id="tvAllocSec" style="display:none;"><h5>④ 到貨處理 <small>一批到貨可以部分出貨、部分入庫</small></h5>
            <div style="padding:8px 12px;" id="tvAllocSum"></div>
            <div id="tvAllocAct">
            <div class="ti-row"><label>入庫<small>選儲位與數量（可選的儲位由刀具詢價管理員設定）</small></label><div class="ti-cell">
                <select id="tvLoc" style="min-width:260px;height:30px;border:1px solid #D8BE93;border-radius:4px;"></select>
                <input type="number" id="tvStockQty" step="1" min="1" style="width:80px;height:30px;border:1px solid #D8BE93;border-radius:4px;padding:0 6px;"> 個
                <input type="date" id="tvStockDate" style="height:30px;border:1px solid #D8BE93;border-radius:4px;">
                <button type="button" class="ti-mini warm" id="tvDoStock" style="height:30px;">入庫</button><span class="ti-unit" id="tvLocMsg"></span></div></div>
            <div class="ti-row"><label>出貨<small>用快速出貨開立出貨單，一定要綁定訂單；還不出貨可先「預留待出貨」</small></label><div class="ti-cell" style="display:block;">
                <div style="margin-bottom:5px;"><input type="text" id="tvOrdKw" placeholder="搜尋訂單號／客戶／料號（預設列出這支料號的訂單）" style="width:300px;height:30px;border:1px solid #D8BE93;border-radius:4px;padding:0 8px;"> <button type="button" class="ti-mini" id="tvOrdSearch">搜尋</button></div>
                <div style="margin-bottom:5px;"><select id="tvOrd" style="min-width:520px;max-width:100%;height:30px;border:1px solid #D8BE93;border-radius:4px;"></select></div>
                <div>出貨數量 <input type="number" id="tvShipQty" step="1" min="1" style="width:80px;height:30px;border:1px solid #D8BE93;border-radius:4px;padding:0 6px;"> 個　出貨日 <input type="date" id="tvShipDate" style="height:30px;border:1px solid #D8BE93;border-radius:4px;">
                <button type="button" class="ti-mini warm" id="tvDoShip" style="height:30px;">開立出貨單</button>
                <button type="button" class="ti-mini" id="tvDoHold" style="height:30px;" title="貨已到但還沒要出（或還沒有出貨權限）：先記錄預留給這張訂單，快速出貨的待出貨清單會看得到">預留待出貨</button></div></div></div>
            </div>
            <div style="padding:4px 12px 8px;" id="tvAllocList"></div>
        </div>
        <div class="ti-sec"><h5>其他</h5><div class="ti-row"><label>不採用這家廠商</label><div class="ti-cell"><label class="ti-ck"><input type="checkbox" id="tvVoid"> 這次不採用這家廠商（例如報價太高、交期太長或婉拒）</label>
            <span class="ti-unit" style="width:100%;">勾選後這家的紀錄會保留，但不計入整張詢價的進度、也不再發交期提醒；已經回覆或有附件的廠商不能直接從詢價單移除，要用這個標記代替。</span></div></div></div>
        <div class="ti-sec"><h5>詢價單附件（唯讀）</h5><div style="padding:6px 12px;" id="tvInqAtt"></div></div>
    </div>
    <div class="m-foot"><button onclick="closeMask('tvMask')">關閉</button><button class="b-ok" id="tvSave">儲存</button></div>
</div></div>

<!-- ══ 刀具選項設定（管理員） ══ -->
<div class="iq-mask" id="tsMask"><div class="iq-modal" style="max-width:640px;">
    <div class="m-head"><span>刀具選項設定</span><span class="m-close" onclick="closeMask('tsMask')">✕</span></div>
    <div class="m-body" id="tsBody" style="max-height:74vh;"></div>
    <div class="m-foot"><button class="b-ok" onclick="closeMask('tsMask')">關閉</button></div>
</div></div>
<!-- ══ 刀具詢價：使用說明（與一般詢價的說明分開；右上角「使用說明」依目前分頁開對應的視窗） ══ -->
<div class="iq-mask" id="helpToolMask"><div class="iq-modal">
    <div class="m-head"><span>使用說明　刀具詢價</span><span class="m-close" onclick="closeMask('helpToolMask')">✕</span></div>
    <div class="m-body help-doc">
        <h4>功能說明</h4>
        <p>業務專用的刀具詢價單：記錄要詢價的刀具（<b>鉋齒刀或滾刀</b>）與工件規格，一次可問多家廠商，廠商回覆後回填單價、報價單與刀圖，再記錄下訂、交期與到貨。
        除了「料號」外所有欄位都是選填。</p>
        <h4>建立刀具詢價</h4>
        <p><b>綁定料號</b>：在「工件編號」輸入料號或圖號並從清單挑選＝綁定，<b>客戶自動帶入</b>（客戶只認料號主檔，不另存；手動改料號文字會自動解除綁定）。
        料號有齒輪規格就自動帶入模數／壓力角／齒數／螺旋角／齒寬；綁到<b>刀具料號</b>（主檔管理「刀具規格設定」）會自動帶入刀種、外徑、長度、內徑、牙口數、材質、塗層。帶入後都可以手動修改。</p>
        <p><b>工件規格</b>：外齒／內齒擇一；模數可選 M、CP、DP；螺旋角可選十進位或度分秒（切換時自動換算，未填＝0）。</p>
        <p><b>自動計算欄位</b>：齒頂徑、齒底徑、全齒深、跨齒厚／跨齒數、跨銷值／跨銷徑，依模數、壓力角、齒數、螺旋角、轉位係數 x 即時算出（公式與齒輪計算工具相同；外齒與內齒不同）。
        跨齒厚與跨銷<b>擇一</b>（外齒預設跨齒厚、內齒預設跨銷）。每一列可勾<b>已確認</b>（鎖住目前數值）、勾<b>標準</b>（印成「標準」），或直接改數字＝人工修改（自動視為已確認）；按「↺ 自動」放棄修改、回到自動計算。齒面寬同樣可確認或手改。</p>
        <p><b>刀具</b>：鉋齒刀或滾刀擇一，齒型六種擇一。滾刀有槽數、牙口數（未填＝1）、左右旋（不選＝無）；牙口數、槽數只能填正整數，且需大於 0、小於管理員設定的上限。精度、材質、鍍層由管理員維護選項。</p>
        <p><b>附件</b>：圖面、規格書、刀圖等可在新增時直接上傳；每份附件必須先用按鈕選類別。</p>
        <h4>廠商與進度</h4>
        <p>輸入廠商編號或名稱模糊搜尋後點選，可加多家。廠商回覆後按該廠商那一列的「回覆／下單」，依序處理：
        <b>① 廠商回覆內容</b>（回覆日預設今天、單價、交期天數可選「上班日」或「日曆日」，上傳<b>廠商報價單／刀圖</b>）→
        <b>② 下訂</b>（按「下訂」才展開下訂日、交期與提醒天數；交期依下訂日＋交期天數自動算出）→
        <b>③ 已到貨</b>（按「已到貨」自動記錄今天為到貨日）。「不採用這家廠商」只是標記：紀錄保留，但不計入進度、也不再提醒；已經回覆或有附件的廠商不能直接從名單移除，要用這個標記。</p>
        <h4>刀號與刀具料號（下訂後）</h4>
        <p>下訂並儲存下訂日後，在「② 下訂」區填入<b>廠商的刀號</b>，按「建立料號並綁定」，系統會在主檔管理自動新建一筆<b>刀具料號</b>（工件種類 H，客戶為本公司），
        並把這張詢價單的刀具規格（刀種、模數、壓力角、牙口數、外徑－長度、內徑、類型、材質、塗層、備註）帶進「刀具規格設定」。</p>
        <p><b>重複的處理</b>：只有「<b>所有條件都相同</b>」（刀號、刀種、模數、壓力角、牙口數、外徑-長度、D+F、內徑、類型、材質、塗層、廠商）才算同一支刀，這時會列出既有料號讓您選「綁定這個」（同一支刀重複採購，不重複建立）或「確定是不同的刀，仍要新建」。
        <b>只要有任何一項不同就視為不同的刀、一律建立新料號</b>（刀號被占用時自動加後綴 -2、-3…）。管理員可在設定把判定改成「一律新建」。綁定後可按「解除綁定」更換（主檔裡的料號不會被刪除）。</p>
        <p><b>自動貼標籤與規格</b>：建立料號時同時建立「刀具規格設定」，並自動貼上主檔的標籤（模數、滾齒刀規格／插齒刀規格、材質（刀具）——材質、類型只有在主檔已有該選項時才會貼）。料號的<b>工件小類</b>會自動選好（設定裡可指定滾刀、鉋齒刀各對應哪個小類；沒指定就依名稱找：滾刀→滾齒刀、鉋齒刀→插齒刀），「規格」欄也填小類名稱。</p>
        <h4>到貨後：入庫或出貨</h4>
        <p>按「③ 已到貨」時填<b>到貨數量</b>。到貨後出現「④ 到貨處理」：一批貨可以<b>部分入庫、部分出貨</b>，每次處理的數量合計不能超過到貨數量。</p>
        <p><b>預留待出貨</b>：貨已到但還沒開出貨單（客戶還沒要、或您沒有出貨權限）時，可選訂單與數量先「預留待出貨」。這筆數量會顯示在詢價清單（📦到貨未處理、待出貨 N），
        也會算進<b>快速出貨「待出貨」清單</b>該訂單的可出量並標出「刀具已到貨 N」；之後不論從詢價單或快速出貨開出貨單，系統都會自動把預留扣掉。預留可以「開立出貨單」或「取消預留」。清單上方狀態選「到貨待處理」可找出還沒入庫／出貨的。</p>
        <p><b>入庫</b>：選儲位與數量，寫進庫存管理的刀具庫存（可選的儲位由刀具詢價管理員在「刀具選項設定」勾選）。<b>出貨</b>：選訂單與數量，直接用「快速出貨」開立出貨單，<b>一定要綁定訂單</b>（預設列出這支刀具料號的待出貨訂單，也可用關鍵字搜尋其他訂單）。
        <b>刪除</b>：刀具詢價管理員／管理員可刪除任何人的單，其他人只能刪自己建立的單；按下刪除後須輸入大寫 Y 才會刪除，刪除的單據內容、刪除時間與人員會保留在上方「刪除紀錄」分頁（管理員看全部，其他人只看自己建立的單）。
        已入庫或出貨的詢價單不能刪除、也不能取消到貨；入庫或出貨的調整請到庫存管理／快速出貨處理。</p>
        <h4>狀態與篩選</h4>
        <p>狀態分為：<b>等待報價</b>（還沒有廠商回覆）→ <b>尚未下訂</b>（已報價、尚未下單）→ <b>尚未到貨</b>（已下單、貨還沒到）→ <b>已到貨</b>；多家廠商時以進度最前面的那一家為準。
        清單可依狀態、刀種、年度篩選；客戶、料號、廠商與其他關鍵字（單號／建單人／備註）是各自獨立的篩選欄位，可同時使用。</p>
        <h4>交期逾期與提醒</h4>
        <p>可設定「交期前 N 天」提前提醒一次。<b>交期已過仍未到貨</b>的詢價單會<b>自動置頂並標紅</b>，清單上方也有提示列，並發出通知（建單人＋其單位主管：站內通知、推播、Telegram）；
        按「已到貨」或結案後自動取消置頂。</p>
        <h4>列印</h4>
        <p><b>轉存 PDF</b>：按「轉存PDF」，版面與列印相同，<b>一家廠商存成一個 PDF 檔</b>，檔名＝廠商名稱_工件編號（檔名不能用的字元會自動略過）。有多家廠商時同樣可選全部或勾選。
        若瀏覽器網址是 HTTPS，會讓您先選要存的資料夾；一般 http 內網網址瀏覽器不開放網頁直接選資料夾，檔案會存到瀏覽器的下載位置（要每次自己選位置，請在瀏覽器設定開啟「下載前詢問儲存位置」）。</p>
        <p>每張詢價單按「列印」，<b>一家廠商一頁</b>，頁首帶該廠商的聯絡人、電話、傳真；給廠商的版本不印客戶名稱。廠商有多家時，會先讓您選擇「全部列印」或勾選要印的廠商。
        列印版有公司抬頭、頁尾右下角的 AS 文件編號（沿用詢價單綁定、依詢價日回推版次），並留列印紀錄；「審核」欄預設隱藏，可由管理員設定是否顯示。</p>
        <h4>設定（刀具詢價管理員）</h4>
        <p>按「刀具選項設定」可維護精度、材質、鍍層選項（<b>已被詢價單選用的選項不可刪除，但可以改名或停用</b>），設定牙口數、槽數的上限，以及列印是否顯示「審核」欄。</p>
        <h4>權限與角色</h4>
        <p>工具列右側會顯示您目前的角色。業務（以及生管、採購）可以建立並編輯刀具詢價；<b>刀具詢價管理員</b>可以編輯所有刀具詢價單並更改上述刀具詢價設定，<b>但不能更改一般詢價的設定</b>（AS 文件綁定、各部門使用規則、單號前綴等）；詢價單管理員與系統管理者兩邊都可以。</p>
    </div>
    <div class="m-foot"><button class="b-ok" onclick="closeMask('helpToolMask')">我知道了</button></div>
</div></div>

<!-- ══ 刀具詢價：客戶未下訂—選擇綁定的報價單 ══ -->
<div class="iq-mask" id="tnbMask" style="z-index:9500;"><div class="iq-modal" style="max-width:820px;">
    <div class="m-head"><span id="tnbTitle">客戶未下訂</span><span class="m-close" onclick="closeMask('tnbMask')">✕</span></div>
    <div class="m-body"><div id="tnbInfo" style="font-size:13px;margin-bottom:8px;"></div><div id="tnbList"></div></div>
    <div class="m-foot"><button onclick="closeMask('tnbMask')">取消</button><button type="button" id="tnbNoQuote" title="沒有對應的報價單時，只標記客戶未下訂">不綁定報價單，直接標記</button></div>
</div></div>

<!-- ══ 刀具詢價：刀號重複時的處理方式 ══ -->
<div class="iq-mask" id="tnMask" style="z-index:9500;"><div class="iq-modal" style="max-width:760px;">
    <div class="m-head"><span>這個刀號已有相同或相似的料號</span><span class="m-close" onclick="closeMask('tnMask')">✕</span></div>
    <div class="m-body"><div id="tnInfo" style="font-size:13px;margin-bottom:8px;"></div><div id="tnList"></div></div>
    <div class="m-foot"><button onclick="closeMask('tnMask')">取消（改刀號）</button><button type="button" id="tnSuffix">確定是不同的刀，仍要新建</button></div>
</div></div>

<!-- ══ 刀具詢價：列印選擇（多家廠商時） ══ -->
<div class="iq-mask" id="tiPartEmbed" style="z-index:9600;"><div class="iq-modal" style="max-width:1000px;">
    <div class="m-head"><span>新增料號（主檔管理）</span><span class="m-close" id="tiPartEmbedClose">✕</span></div>
    <div style="padding:0;"><iframe id="tiPartEmbedFrame" style="width:100%;height:80vh;border:0;display:block;"></iframe></div></div></div>
<div class="iq-mask" id="tpMask"><div class="iq-modal" style="max-width:520px;">
    <div class="m-head"><span id="tpTitle">列印刀具詢價單</span><span class="m-close" onclick="closeMask('tpMask')">✕</span></div>
    <div class="m-body">
        <div id="tpInfo" style="font-size:12.5px;color:#8a6d45;margin-bottom:8px;"></div>
        <div style="margin-bottom:6px;"><button type="button" class="ti-mini" id="tpAll">全選</button> <button type="button" class="ti-mini" id="tpNone">全不選</button></div>
        <div id="tpList"></div>
        <div class="ti-unit" id="tpHint" style="margin-top:8px;display:block;">每家廠商各印一頁（頁首帶該廠商的聯絡人、電話、傳真）。「全部列印」不含已標記不採用的廠商。</div>
    </div>
    <div class="m-foot"><button onclick="closeMask('tpMask')">取消</button><button type="button" id="tpPrintAll">全部列印</button><button class="b-ok" id="tpPrintSel">列印勾選的</button></div>
</div></div>
<div class="ti-sug" id="tiSug"></div>
<?php return; }

if ($TI_PART === 'script') { ?>
<script>
(function(){
var TAPI = '../../src/store/ToolInq_API.php';
var CUR_TAB = 'gen';
var T = { init:null, page:1, pages:1, loaded:false, cur:null, tempKey:'', vendors:[], partId:0, gears:[], fwAuto:null, canEdit:true, vcur:null };
var PI = Math.PI;
var CALC = {}, CALC_DEF = {
  da:{lb:'齒頂徑', en:'Out. Dia.', two:false, std:true}, df:{lb:'齒底徑', en:'Root dia.', two:false, std:true},
  depth:{lb:'全齒深', en:'D+F', two:false, std:true},
  wk:{lb:'跨齒厚 ／ 跨齒數', en:'Spanned t. thickness / tooth no.', two:true, l1:'跨齒厚', l2:'跨齒數', std:true},
  pin:{lb:'跨銷值 ／ 跨銷徑', en:'Over pin value / pin dia.', two:true, l1:'跨銷值', l2:'跨銷徑', std:true},
  fw:{lb:'齒面寬', en:'Face width', two:false, std:false}
};
var STAGE = {waiting:'等待報價', replied:'尚未下訂', ordered:'尚未到貨', received:'已到貨', void:'不採用'};   // 已報價但未下訂＝尚未下訂；已下訂但未到貨＝尚未到貨
var OVERALL = {none:'尚未選廠商', waiting:'等待報價', replied:'尚未下訂', ordered:'尚未到貨', received:'已到貨', void:'廠商皆不採用', closed:'已結案'};
var TYPE_LB = {shaper:'鉋齒刀', hob:'滾刀', dresser:'鑽石修整輪'};

function tget(action, data, cb){
  $.getJSON(TAPI, $.extend({action:action}, data||{}), function(res){ if(!res.success){ alert(res.message||'操作失敗'); return; } cb && cb(res); }).fail(function(){ alert('連線失敗'); });
}
function tpost(action, data, cb, errcb){
  $.post(TAPI, $.extend({action:action, csrf:CSRF}, data||{}), function(res){
    if(!res.success){ if(errcb) errcb(res); else alert(res.message||'操作失敗'); return; } cb && cb(res);
  }, 'json').fail(function(){ alert('連線失敗'); });
}
function nz(v){ return (v===null||v===undefined||v==='') ? '' : v; }
function rnd(v,n){ if(v===null||!isFinite(v)) return null; var f=Math.pow(10,n||4); return Math.round(v*f)/f; }
function dt(v){ return v ? egFmtDate(v) : ''; }

/* ───────── 分頁切換 ───────── */
function showTab(tab){
  CUR_TAB = tab;
  $('#hdrRole').text($('#hdrRole').attr('data-'+tab));   // 角色顯示在頁首「使用說明」左側，依分頁顯示該分頁的角色
  $('.ti-tabs button').removeClass('on').filter('[data-tab="'+tab+'"]').addClass('on');
  $('#paneGen').toggle(tab==='gen'); $('#paneTool').toggle(tab==='tool'); $('#btnSettings').toggle(tab==='gen');
  try { history.replaceState(null,'',location.pathname+(tab==='tool'?'?tab=tool':'')); } catch(e){}
  if (tab==='tool' && !T.loaded) { T.loaded = true; tget('init', {}, function(r){ T.init = r; fillYears(r.years); applyUrlFilter(); loadList(1); deepLink(); }); }
}
$('.ti-tabs button').on('click', function(){ showTab($(this).data('tab')); });
$('#btnPageHelp').off('click').on('click', function(){ openMask(CUR_TAB==='tool' ? 'helpToolMask' : 'helpUseMask'); });   // 兩個分頁各有自己的使用說明
function fillYears(ys){
  var $s = $('#tfYear'), cur = $s.val(); $s.empty();
  var thisY = String(new Date().getFullYear()), set = {}; set[thisY] = 1; (ys||[]).forEach(function(y){ set[y]=1; });
  Object.keys(set).sort().reverse().forEach(function(y){ $s.append('<option value="'+y+'">'+y+'</option>'); });
  $s.append('<option value="">全部</option>'); $s.val(cur===''?'':(set[cur]?cur:thisY));
}
var URLQ = location.search;   /* 先記下原始網址參數：showTab() 會用 replaceState 把 ?kw= 清掉 */
function deepLink(){ var m = URLQ.match(/[?&]id=(\d+)/); if (m) openEdit(parseInt(m[1],10)); }
/* 網址 ?kw=詢價單號：把關鍵字放進「其他」篩選並顯示全部年度（從報價單／未下訂清單連過來時篩出該筆） */
function applyUrlFilter(){ var m = URLQ.match(/[?&]kw=([^&]+)/); if (!m) return; $('#tfYear').val(''); $('#tfKw').val(decodeURIComponent(m[1].replace(/\+/g,' '))); }

/* ───────── 清單 ───────── */
function filters(){ return {year:$('#tfYear').val(), status:$('#tfStatus').val(), tool_type:$('#tfType').val(), customer:$('#tfCust').val(), part:$('#tfPart').val(), vendor:$('#tfVendor').val(), kw:$('#tfKw').val(), psize:$('#tfPsize').val()}; }
var LSEQ = 0;
function loadList(page){
  T.page = page || 1; var seq = ++LSEQ;
  $.getJSON(TAPI, $.extend({action:'list', page:T.page}, filters()), function(res){
    if (seq !== LSEQ) return;
    if (!res.success) { alert(res.message||'載入失敗'); return; }
    T.pages = res.pages; T.page = res.page; renderList(res.rows, res.total); renderPager();
    var $ob = $('#tOverdueBar'); if (res.overdue_total>0) $ob.text('⚠ 有 '+res.overdue_total+' 張刀具詢價的交期已逾期，已自動置頂（填寫「已到貨」或結案後自動取消置頂）').show(); else $ob.hide();
  });
}
$('#tfYear,#tfStatus,#tfType,#tfPsize').on('change', function(){ loadList(1); });
var kwTimer; $('#tfKw,#tfCust,#tfPart,#tfVendor').on('input', function(){ clearTimeout(kwTimer); kwTimer = setTimeout(function(){ loadList(1); }, 300); });
function renderPager(){
  var $p = $('#tPager').empty();
  for (var i=1;i<=T.pages;i++) (function(i){ $('<button>'+i+'</button>').toggleClass('on', i===T.page).on('click', function(){ loadList(i); }).appendTo($p); })(i);
}
function specSum(r){
  var s = r.spec||{}, a=[];
  if (s.module_val) a.push(s.module_type+s.module_val+(s.module_val2?'/'+s.module_val2:''));
  if (s.teeth) a.push('z'+s.teeth);
  if (s.pa) a.push('α'+s.pa+'°');
  if (s.helix_deg) a.push('β'+s.helix_deg+'°'+(s.helix_dir||''));
  if (s.fw && s.fw.v) a.push('齒寬'+s.fw.v);
  return a.join('　');
}
function toolSum(r){
  var t = r.tool||{}, a=[];
  if (r.tool_type) a.push(TYPE_LB[r.tool_type]);
  if (t.od) a.push('外徑'+t.od); if (t.len) a.push('長'+t.len); if (t.bore) a.push('孔'+t.bore);
  if (r.accuracy_name) a.push('精度'+r.accuracy_name); if (r.material_name) a.push(r.material_name); if (r.coating_name) a.push(r.coating_name);
  return a.join('　');
}
function kv(k, v){ return '<span class="ti-kv"><span class="k">'+esc(k)+'</span>'+esc(v)+'</span>'; }
function calcTxt(c, two){
  if (!c) return '—'; if (c.st==='standard') return '標準';
  var a = c.v, b = c.v2; if (a===null||a===undefined||a==='') return '—';
  return (two && b!==null && b!==undefined && b!=='') ? a+' ／ '+b : String(a);
}
function specHtml(r){   // 工件規格：模數、壓力角、齒數、螺旋角、齒頂徑、齒底徑、全齒深、跨量測、齒面寬（沒算出來的顯示「—」，一眼看得出缺哪一項）
  var s = r.spec||{}, h = '';
  h += kv('模數', s.module_val ? s.module_type+' '+s.module_val+(s.module_val2?'/'+s.module_val2:'') : '—');
  h += kv('壓力角', s.pa ? s.pa+'°' : '—'); h += kv('齒數', s.teeth ? s.teeth : '—');
  h += kv('螺旋角', (s.helix_deg ? s.helix_deg : 0)+'°'+(s.helix_deg && s.helix_dir ? ' '+s.helix_dir : ''));
  h += kv('齒頂徑', calcTxt(s.da)) + kv('齒底徑', calcTxt(s.df)) + kv('全齒深', calcTxt(s.depth));
  var meas = s.meas || (r.gear_io==='int' ? 'pin' : 'wk');
  h += meas==='pin' ? kv('跨銷值／跨銷徑', calcTxt(s.pin, true)) : kv('跨齒厚／跨齒數', calcTxt(s.wk, true));
  return h + kv('齒面寬', calcTxt(s.fw));
}
function toolHtml(r){   // 刀具規格：滾刀一定列出槽數、牙口數、左右旋；鉋齒刀一定列出齒數
  var t = r.tool||{}, sp = r.special||{}, h = '';
  if (t.profile && T.init && T.init.profiles[t.profile]) h += kv('齒型', T.init.profiles[t.profile].split(' ')[0]);
  if (r.tool_type==='shaper') h += kv('型式', {disk:'盤式', bell:'鐘式', shank:'帶柄式'}[t.form] || '—');
  h += kv('外徑', t.od ? t.od : '—') + kv('長度', t.len ? t.len : '—') + kv('孔徑', t.bore ? t.bore : '—');
  if (r.tool_type==='shaper') h += kv('齒數', t.teeth ? t.teeth : '—');
  else { h += kv('槽數', t.slots ? t.slots : '—') + kv('牙口數', t.starts ? t.starts : 1) + kv('左右旋', {LH:'左旋 LH', RH:'右旋 RH'}[t.hand] || '無'); if (t.helix_text) h += kv('螺旋角(PCD)', t.helix_text); }
  h += kv('精度', r.accuracy_name || '—') + kv('材質', r.material_name || '—') + kv('鍍層', r.coating_name || '—');
  if (sp.chamfer) h += kv('倒角量', sp.chamfer); if (sp.stock) h += kv('放磨量', sp.stock);
  var rm = [sp.tool_remark, sp.work_remark, r.remark].filter(function(x){ return !!x; }).join(' ');
  if (rm) h += kv('備註', rm.length > 40 ? rm.slice(0, 40)+'…' : rm);
  return h;
}
function renderList(rows, total){
  var $l = $('#tList').empty();
  if (!rows.length) { $l.append('<div style="text-align:center;color:#999;padding:20px;">沒有符合條件的刀具詢價單</div>'); return; }
  rows.forEach(function(r){
    var canEdit = PERM.canToolAdmin || r.created_by===PERM.uid || (PERM.myDepts||[]).indexOf('sales')>=0;
    var od = (r.overdue||[]); var $c = $('<div class="ti-card'+(od.length?' overdue':'')+'"></div>');
    var hd = '<div class="ti-card-hd"><div><span class="no">'+esc(r.inq_no)+'</span><span class="dt">'+esc(dt(r.inq_date))+'</span></div>'
      + '<div><span class="part ti-part-link" data-pid="'+(r.part_id||0)+'" data-no="'+esc(r.part_no)+'" title="點一下開啟料號圖面">'+esc(r.part_no)+'</span><br><span class="cust">'+esc(r.customer||'（未填客戶）')+'</span></div>'
      + (r.gear_io?'<span class="ti-type ti-tag-'+(r.gear_io==='int'?'int':'ext')+'">'+(r.gear_io==='int'?'內齒':'外齒')+'</span>':'')
      + (r.tool_type?'<span class="ti-type ti-tag-'+r.tool_type+'">'+TYPE_LB[r.tool_type]+'</span>':'')
      + (r.qty?'<span style="font-size:12px;">×'+r.qty+' 支</span>':'')
      + '<span style="font-size:12px;color:#8a6d45;">'+esc(r.created_by_name)+'</span>'
      + (od.length?'<span class="ti-pin">📌 交期逾期</span>':'')
      + (r.pending_qty>0?'<span class="ti-flag" title="已到貨、還沒入庫也還沒出貨或預留的數量">📦 到貨未處理 '+r.pending_qty+'</span>':'')
      + (r.hold_qty>0?'<span class="ti-flag hold" title="已預留給訂單、尚未開出貨單的數量（快速出貨的待出貨清單看得到）">待出貨 '+r.hold_qty+'</span>':'')
      + '<span class="ti-st '+r.status+'">'+OVERALL[r.status]+'</span>'
      + '<span style="margin-left:auto;display:flex;gap:6px;">'
      + '<button class="ti-mini" data-act="print" data-id="'+r.id+'">列印</button>'
      + '<button class="ti-mini" data-act="pdf" data-id="'+r.id+'" title="每家廠商存成一個 PDF 檔（檔名＝廠商名稱_工件編號）">轉存PDF</button>'
      + '<button class="ti-mini" data-act="edit" data-id="'+r.id+'">'+(canEdit?'編輯':'檢視')+'</button>'
      + (canEdit?'<button class="ti-mini" data-act="close" data-id="'+r.id+'" data-v="'+(r.is_closed?0:1)+'">'+(r.is_closed?'重新開啟':'結案')+'</button>':'') + (canEdit?'<button class="ti-mini" data-act="qbind" data-id="'+r.id+'" title="'+(r.nb_quote_no?'已綁定報價單 '+esc(r.nb_quote_no)+'，點此修改':'綁定此料號的報價單（OP單）')+'">'+(r.nb_quote_no?'報價單 '+esc(r.nb_quote_no):'綁定報價單')+'</button>':'') + (canEdit?'<button class="ti-mini" data-act="nobuy" data-id="'+r.id+'" data-bound="'+(r.nb_quote_no?1:0)+'" title="客戶沒有下訂：從清單隱藏，集中到「未下訂」分頁">客戶未下訂</button>':'') + ((PERM.canToolAdmin || r.created_by===PERM.uid)?'<button class="ti-mini" style="color:#DD5138;" data-act="del" data-id="'+r.id+'">刪除</button>':'')
      + '</span></div>';
    $c.append(hd);
    if (od.length) $c.append('<div class="ti-od-note">⚠ '+od.map(function(x){ return esc(x.vendor)+' 交期 '+esc(dt(x.due))+' 已逾期 '+x.days+' 天'; }).join('；')+'　（已置頂，到貨後自動取消）</div>');
    $c.append('<div class="ti-card-sum"><div>'+specHtml(r)+'</div>'
      + (r.tool_type ? '<div style="margin-top:3px;padding-top:3px;border-top:1px dashed #EADFC8;">'+toolHtml(r)+'</div>' : '<div style="color:#999;margin-top:3px;">（未選刀具種類）</div>')
      + (r.att_count ? '<span style="color:#8a6d45;font-size:12px;">📎'+r.att_count+'</span>' : '') + '</div>');
    if (r.vendors.length) {
      var t = '<table class="ti-vt"><tr><th>廠商</th><th>狀態</th><th>回覆日</th><th>單價</th><th>下訂日</th><th>交期</th><th>填寫人</th><th></th></tr>';
      r.vendors.forEach(function(v){
        var late = v.due_date && !v.received_date && v.stage!=='void' && v.due_date < todayStr();
        t += '<tr class="'+(v.stage==='void'?'void':'')+'"><td>'+esc(v.vendor_id_no)+' '+esc(v.vendor_name)+(v.tool_no?'<br><small style="color:#8a6d45;">刀號 '+esc(v.tool_no)+(v.tool_part_id?' → 料號 #'+v.tool_part_id:'')+'</small>':'')+'</td><td>'+STAGE[v.stage]+'</td><td>'+esc(dt(v.reply_date))+'</td>'
          + '<td>'+(v.unit_price!==null?esc(v.currency||'')+' '+v.unit_price:'')+'</td><td>'+esc(dt(v.order_date))+'</td>'
          + '<td'+(late?' class="ti-late"':'')+'>'+esc(dt(v.due_date))+(late?'（逾期）':'')+'</td>'
          + '<td style="font-size:12px;white-space:nowrap;">'+(v.filled_by_name?esc(v.filled_by_name)+'<br><small style="color:#8a6d45;">'+esc(String(v.filled_at||'').slice(0,16).replace(/-/g,'.'))+'</small>':'')+'</td>'
          + '<td><button class="ti-mini" data-act="vendor" data-id="'+r.id+'" data-vid="'+v.vid+'">'+(canEdit?'回覆／下單':'檢視')+'</button></td></tr>';
      });
      $c.append(t+'</table>');
    }
    $l.append($c);
  });
}
function todayStr(){ var d=new Date(); return d.getFullYear()+'-'+('0'+(d.getMonth()+1)).slice(-2)+'-'+('0'+d.getDate()).slice(-2); }
/* 點料號＝開圖面查閱彈出視窗（bom_viewer.php，含報價單附件；有綁主檔就用精確主鍵 pk，沒綁才用料號文字） */
$('#tList').on('click', '.ti-part-link', function(){
  var pid = parseInt($(this).attr('data-pid'),10) || 0, no = String($(this).attr('data-no')||'');
  if (!pid && !no) return;
  var w = Math.min(1100, Math.round(screen.availWidth * 0.8)), h = Math.min(900, Math.round(screen.availHeight * 0.88));
  var l = Math.round((screen.availWidth - w) / 2), t = Math.round((screen.availHeight - h) / 2);
  var url = '../pm/bom_viewer.php?' + (pid ? 'pk=' + pid : 'd_id=' + encodeURIComponent(no));   // 圖面查閱：圖面／訂單報價／其他附件三分頁，自動挑第一個有資料的分頁並預選第一個檔
  window.open(url, 'ti_part_' + (pid || 'x'), 'width='+w+',height='+h+',left='+l+',top='+t+',resizable=yes,scrollbars=yes');
});
$('#tList').on('click', '[data-act]', function(){
  var id = parseInt($(this).data('id'),10), act = $(this).data('act');
  if (act==='edit') openEdit(id);
  else if (act==='print') startPrint(id);
  else if (act==='pdf') startPdf(id);
  else if (act==='vendor') openVendor(id, parseInt($(this).data('vid'),10));
  else if (act==='close') tpost('set_closed', {id:id, closed:$(this).data('v')}, function(){ loadList(T.page); });
  else if (act==='qbind') openNoBuy(id, 'bind');
  else if (act==='nobuy') {
    if (parseInt($(this).data('bound'),10)) { if (confirm('這張詢價單已綁定報價單，直接設為「客戶未下訂」並沿用該綁定？')) tpost('nobuy_set', {id:id, keep:1}, function(){ loadList(T.page); }); }   // 已綁定者不用重新選報價單
    else openNoBuy(id, 'nobuy');
  }
  else if (act==='del') {
    var ans = prompt('確定刪除這張刀具詢價單？廠商回覆與附件會一併刪除，無法復原（會保留刪除紀錄）。' + String.fromCharCode(10,10) + '請輸入大寫 Y 確認刪除：');
    if (ans === null) return;
    if (ans !== 'Y') { alert('必須輸入大寫 Y 才能刪除（目前輸入：' + ans + '），已取消。'); return; }
    tpost('delete', {id:id, confirm:'Y'}, function(){ loadList(T.page); });
  }
});
$('#tBtnNew').on('click', function(){ openNew(); });
/* ───────── 刪除紀錄（頁內分頁） ───────── */
var DL = {page:1, pages:1};
$('.ti-sub button').on('click', function(){
  var sub = $(this).data('sub'); $('.ti-sub button').removeClass('on'); $(this).addClass('on');
  $('#tMain').toggle(sub==='main'); $('#tDelPane').toggle(sub==='dellog'); $('#tNoBuyPane').toggle(sub==='nobuy');
  if (sub==='dellog') loadDelLog(1); else if (sub==='nobuy') loadNoBuy(1); else loadList(T.page);   // 切換就重新抓最新資料
});
function loadDelLog(pg){
  $('#tDelList').html('<div style="text-align:center;color:#999;padding:20px;">載入中…</div>');
  $.getJSON(TAPI, {action:'del_log', page:pg, per:10}, function(res){
    if (!res.success) { $('#tDelList').html('<div style="padding:16px;color:#C4442D;">'+esc(res.message||'載入失敗')+'</div>'); return; }
    DL.page = res.page; DL.pages = res.pages;
    $('#tDelPager').html('共 '+res.total+' 筆　<button class="ti-mini" id="dlPrev"'+(res.page<=1?' disabled':'')+'>上一頁</button> 第 '+res.page+' / '+res.pages+' 頁 <button class="ti-mini" id="dlNext"'+(res.page>=res.pages?' disabled':'')+'>下一頁</button>');
    if (!res.rows.length) { $('#tDelList').html('<div style="text-align:center;color:#999;padding:24px;">目前沒有刪除紀錄</div>'); return; }
    $('#tDelList').html('<table class="ti-vt ti-dl"><tr><th>刪除時間</th><th>刪除人員</th><th>詢價單號</th><th>工件編號</th><th>客戶</th><th>建單人</th><th>單據內容</th></tr>' + res.rows.map(function(x){
      var sn = x.snapshot||{}, i = sn.inq||{}, vs = sn.vendors||[];
      var vt = vs.length ? '<table class="ti-vt"><tr><th>廠商</th><th>單價</th><th>下訂日</th><th>到貨日</th></tr>' + vs.map(function(v){ return '<tr><td>'+esc(v.vendor_id_no)+' '+esc(v.vendor_name)+'</td><td>'+esc(v.unit_price==null?'':v.unit_price)+'</td><td>'+esc(dt(v.order_date))+'</td><td>'+esc(dt(v.recv_date))+'</td></tr>'; }).join('') + '</table>' : '（無廠商）';
      var raw = JSON.stringify({詢價單:i, 附件:sn.attach||[]}, null, 1);
      return '<tr><td>'+esc(x.deleted_at)+'</td><td>'+esc(x.deleted_by_name)+'</td><td><b>'+esc(x.inq_no)+'</b></td><td>'+esc(x.part_no)+'</td><td>'+esc(x.customer)+'</td><td>'+esc(x.created_by_name)+'</td>'
        + '<td><details><summary style="cursor:pointer;color:#8A5A2B;">查看內容（詢價日 '+esc(dt(i.inq_date))+'、需求 '+esc(i.qty==null?'':i.qty)+' 支、'+vs.length+' 家廠商）</summary>'+vt+'<pre>'+esc(raw)+'</pre></details></td></tr>';
    }).join('') + '</table>');
  });
}
$('#tDelPager').on('click', '#dlPrev', function(){ loadDelLog(DL.page-1); }).on('click', '#dlNext', function(){ loadDelLog(DL.page+1); });

/* ───────── 客戶未下訂 ───────── */
var NB = {id:0, page:1, pages:1};
function openNoBuy(id, mode){
  NB.id = id; NB.mode = mode || 'nobuy';
  var bind = NB.mode === 'bind';
  $('#tnbTitle').text(bind ? '綁定／修改報價單' : '客戶未下訂：選擇要綁定的報價單');
  $('#tnbInfo').text(bind ? '以下是此料號的報價單，點選其中一筆即綁定（不會改變是否未下訂）。' : '以下是此料號的報價單，點選其中一筆即綁定並設為客戶未下訂。'); $('#tnbList').html('<div style="padding:16px;color:#999;text-align:center;">載入中…</div>');
  $('#tnbNoQuote').text(bind ? '解除報價單綁定' : '不綁定報價單，直接標記');
  openMask('tnbMask');
  $.getJSON(TAPI, {action:'nobuy_quotes', id:id}, function(res){
    if (!res.success) { $('#tnbList').html('<div style="padding:16px;color:#C4442D;">'+esc(res.message||'載入失敗')+'</div>'); return; }
    if (!res.rows.length) { $('#tnbList').html('<div style="padding:16px;color:#999;text-align:center;">這個料號目前沒有報價單（或詢價單沒有綁定料號）。可按下方「不綁定報價單，直接標記」。</div>'); return; }
    $('#tnbList').html('<table class="ti-vt"><tr><th>報價單號</th><th>報價日</th><th>客戶</th><th>數量</th><th>單價</th><th>規格／備註</th><th></th></tr>' + res.rows.map(function(q){
      return '<tr><td><b>'+esc(q.quote_no)+'</b></td><td>'+esc(dt(q.quote_date))+'</td><td>'+esc(q.client_name)+'</td><td>'+esc(q.qty==null?'':q.qty)+'</td><td>'+esc(q.unit_price==null?'':q.unit_price)+'</td><td style="max-width:200px;">'+esc(q.spec||'')+'</td>'
        + '<td><button class="ti-mini nb-pick" data-q="'+q.quote_id+'">選用</button></td></tr>';
    }).join('') + '</table>');
  });
}
function nbSave(qid){
  tpost(NB.mode==='bind' ? 'quote_bind' : 'nobuy_set', {id:NB.id, quote_id:qid}, function(){ closeMask('tnbMask'); if ($('#tNoBuyPane').is(':visible')) loadNoBuy(NB.page); else loadList(T.page); });
}
$('#tnbList').on('click', '.nb-pick', function(){ nbSave(parseInt($(this).data('q'),10)); });
$('#tnbNoQuote').on('click', function(){ nbSave(0); });
function loadNoBuy(pg){
  $('#tNbList').html('<div style="text-align:center;color:#999;padding:20px;">載入中…</div>');
  $.getJSON(TAPI, {action:'nobuy_list', page:pg, per:10}, function(res){
    if (!res.success) { $('#tNbList').html('<div style="padding:16px;color:#C4442D;">'+esc(res.message||'載入失敗')+'</div>'); return; }
    NB.page = res.page; NB.pages = res.pages; NB.canQuote = !!res.can_quote;
    $('#tNbPager').html('共 '+res.total+' 筆　<button class="ti-mini" id="nbPrev"'+(res.page<=1?' disabled':'')+'>上一頁</button> 第 '+res.page+' / '+res.pages+' 頁 <button class="ti-mini" id="nbNext"'+(res.page>=res.pages?' disabled':'')+'>下一頁</button>');
    if (!res.rows.length) { $('#tNbList').html('<div style="text-align:center;color:#999;padding:24px;">目前沒有客戶未下訂的刀具詢價</div>'); return; }
    $('#tNbList').html('<table class="ti-vt"><tr><th>詢價單號</th><th>工件編號</th><th>客戶</th><th>刀種</th><th>支數</th><th>綁定報價單</th><th>設為未下訂</th><th>綁定修改</th><th></th></tr>' + res.rows.map(function(x){
      return '<tr><td><a href="?tab=tool&kw='+encodeURIComponent(x.inq_no)+'" target="_blank" title="篩選此筆詢價單"><b>'+esc(x.inq_no)+'</b></a></td><td>'+esc(x.part_no)+'</td><td>'+esc(x.customer)+'</td><td>'+esc(TYPE_LB[x.tool_type]||'')+'</td><td>'+esc(x.qty==null?'':x.qty)+'</td>'
        + '<td>'+(x.quote_no?(NB.canQuote?'<a href="../Sales/quotation_list_NEW.php?kw='+encodeURIComponent(x.quote_no)+(x.quote_year?'&year='+x.quote_year:'')+'" target="_blank" rel="noopener" title="開啟報價單頁面並篩選此單"><b>'+esc(x.quote_no)+'</b></a>':'<b>'+esc(x.quote_no)+'</b>'):'<span style="color:#999;">未綁定</span>')+'</td>'
        + '<td style="font-size:12px;">'+esc(x.marked_by_name||'')+'<br><small style="color:#8a6d45;">'+esc(String(x.marked_at||'').slice(0,16).replace(/-/g,'.'))+'</small></td>'
        + '<td style="font-size:12px;">'+(x.bound_by_name?esc(x.bound_by_name)+'<br><small style="color:#8a6d45;">'+esc(String(x.bound_at||'').slice(0,16).replace(/-/g,'.'))+'</small>':'')+'</td>'
        + '<td style="white-space:nowrap;">'+(x.can_edit?'<button class="ti-mini nb-rebind" data-id="'+x.inq_id+'">修改綁定報價單</button> <button class="ti-mini nb-cancel" data-id="'+x.inq_id+'">取消未下訂</button>':'')+'</td></tr>';
    }).join('') + '</table>');
  });
}
$('#tNbPager').on('click', '#nbPrev', function(){ loadNoBuy(NB.page-1); }).on('click', '#nbNext', function(){ loadNoBuy(NB.page+1); });
$('#tNbList').on('click', '.nb-rebind', function(){ openNoBuy(parseInt($(this).data('id'),10), 'bind'); })
  .on('click', '.nb-cancel', function(){
    if (!confirm('確定取消「客戶未下訂」？這張詢價單會回到詢價單清單。')) return;
    tpost('nobuy_cancel', {id:parseInt($(this).data('id'),10)}, function(){ loadNoBuy(NB.page); });
  });

/* ───────── 計算（沿用齒輪計算工具同一套公式；外齒／內齒） ───────── */
function inv(a){ return Math.tan(a)-a; }
function newton(invp){
  var LIM = 89*PI/180, ap = Math.cbrt(3*invp); if (ap>=LIM) return null;
  for (var i=0;i<100;i++){ if (ap>=LIM||ap<=0) return null; var fp=Math.tan(ap)*Math.tan(ap); if(fp===0)break; var an=ap-(Math.tan(ap)-ap-invp)/fp; var df=Math.abs(an-ap); ap=an; if(df<=1e-10)break; }
  return (ap>=LIM||ap<=0) ? null : ap;
}
function params(){
  var v = parseFloat($('#tiModV').val()), t = $('#tiModT').val();
  var mn = !(v>0) ? null : (t==='CP' ? v/PI : (t==='DP' ? 25.4/v : v));
  var z = parseInt($('#tiZ').val(),10), an = parseFloat($('#tiPa').val()), beta = helixDeg();
  var x = parseFloat($('#tiX').val());
  return {mn:mn, z:(z>=2?z:null), an:(an>0&&an<90?an:null), beta:(beta>=0&&beta<90?beta:0), x:(isNaN(x)?0:x), ext:$('input[name=tiIo]:checked').val()!=='int'};
}
function autoValues(){
  var p = params(), o = {da:[null,null], df:[null,null], depth:[null,null], wk:[null,null], pin:[null,null], fw:[T.fwAuto,null]};
  if (!p.mn || !p.z || !p.an) return o;
  var an = p.an*PI/180, beta = p.beta*PI/180, cb = Math.cos(beta), mt = p.mn/cb, d = mt*p.z, at = Math.atan(Math.tan(an)/cb), db = d*Math.cos(at);
  var dp = rnd(1.68*p.mn, 2), sbb = Math.sin(beta)*Math.cos(an), cbb = Math.sqrt(1-sbb*sbb);
  if (p.ext) {
    var da = d+2*p.mn*(1+p.x), df = d-2*p.mn*(1.25-p.x);
    o.da[0]=rnd(da,3); o.df[0]=rnd(df,3); o.depth[0]=rnd((da-df)/2,3);
    var k = Math.max(1, Math.round(p.z*p.an/180+0.5));
    o.wk = [rnd(p.mn*Math.cos(an)*(PI*(k-0.5)+p.z*inv(at))+2*p.x*p.mn*Math.sin(an),3), k];
    var sd = PI/(2*p.z)+2*p.x*Math.tan(an)/p.z, ip = sd+inv(at)+dp/(db*cbb)-PI/p.z, ap = ip>0 ? newton(ip) : null;
    if (ap) { var dc = db/Math.cos(ap); o.pin = [rnd((p.z%2===0)? dc+dp : dc*Math.cos(PI/(2*p.z))+dp, 3), dp]; }
  } else {
    var di = d-2*p.mn*(1+p.x), Df = d+2*p.mn*(1.25-p.x);
    o.da[0]=rnd(di,3); o.df[0]=rnd(Df,3); o.depth[0]=rnd((Df-di)/2,3);
    if (di>db) {
      var ed = PI/(2*p.z)-2*p.x*Math.tan(an)/p.z, ip2 = ed+inv(at)-dp/(db*cbb), ap2 = ip2>0 ? newton(ip2) : null;
      if (ap2) { var dc2 = db/Math.cos(ap2); o.pin = [rnd((p.z%2===0)? dc2-dp : dc2*Math.cos(PI/(2*p.z))-dp, 3), dp]; }
    }
  }
  return o;
}
function initCalc(){ Object.keys(CALC_DEF).forEach(function(k){ CALC[k] = {st:'auto', v:null, v2:null}; }); }
function buildCalcRows(){
  var h = '';
  Object.keys(CALC_DEF).forEach(function(k){
    var c = CALC_DEF[k];
    if (k==='wk') h += '<div class="ti-row" id="tiMeasRow"><label>跨量測方式<small>跨齒厚或跨銷，擇一</small></label><div class="ti-cell"><label class="ti-ck"><input type="radio" name="tiMeas" value="wk" checked> 跨齒厚／跨齒數</label><label class="ti-ck"><input type="radio" name="tiMeas" value="pin"> 跨銷值／跨銷徑</label></div></div>';
    h += '<div class="ti-row ti-calc" data-k="'+k+'"><label>'+c.lb+'<small>'+c.en+'</small></label><div class="ti-cell">'
      + (c.two?'<span class="ti-unit">'+c.l1+'</span>':'')+'<input type="number" step="any" class="w110 cv1">'
      + (c.two?'<span class="ti-unit">'+c.l2+'</span><input type="number" step="any" class="w80 cv2">':'')
      + '<label class="ti-ck"><input type="checkbox" class="cck"> 已確認</label>'
      + (c.std?'<label class="ti-ck"><input type="checkbox" class="cstd"> 標準</label>':'')
      + '<button type="button" class="ti-mini crst" title="放棄修改，回到自動計算">↺ 自動</button><span class="ti-badge"></span><div class="ti-err"></div></div></div>';
  });
  $('#tiCalcWrap').html(h);
}
var BLB = {auto:'自動計算', confirmed:'已確認', manual:'人工修改', standard:'標準'};
function paintCalc(k){
  var c = CALC[k], $r = $('#tiCalcWrap .ti-calc[data-k="'+k+'"]'), std = c.st==='standard';
  $r.find('.cv1').val(std?'':nz(c.v)).prop('disabled', std||!T.canEdit).attr('placeholder', std?'標準':'');
  $r.find('.cv2').val(std?'':nz(c.v2)).prop('disabled', std||!T.canEdit);
  $r.find('.cck').prop('checked', c.st==='confirmed'||c.st==='manual').prop('disabled', std||!T.canEdit);
  $r.find('.cstd').prop('checked', std).prop('disabled', !T.canEdit);
  $r.find('.ti-badge').attr('class','ti-badge '+c.st).text(BLB[c.st]);
}
var MEAS = 'wk', MEAS_USER = false;   // 跨量測方式：沒手動選過就跟著外齒（跨齒厚）／內齒（跨銷）
function setMeas(m, user){
  MEAS = m; if (user) MEAS_USER = true;
  $('input[name=tiMeas][value='+m+']').prop('checked', true);
  $('#tiCalcWrap .ti-calc[data-k=wk]').toggle(m==='wk'); $('#tiCalcWrap .ti-calc[data-k=pin]').toggle(m==='pin');
}
$('#tiCalcWrap').on('change', 'input[name=tiMeas]', function(){ setMeas(this.value, true); });
function defaultMeas(){ if (!MEAS_USER) setMeas($('input[name=tiIo]:checked').val()==='int' ? 'pin' : 'wk', false); }
function recalc(){
  var a = autoValues();
  Object.keys(CALC).forEach(function(k){ if (CALC[k].st==='auto') { CALC[k].v = a[k][0]; CALC[k].v2 = a[k][1]; } paintCalc(k); });
  paintIntAlerts();
}
$('#tiCalcWrap').on('input change click', '.cv1,.cv2,.cck,.cstd,.crst', function(){ setTimeout(paintIntAlerts, 0); });
$('#tiCalcWrap').on('input', '.cv1,.cv2', function(){
  var k = $(this).closest('.ti-calc').data('k'), $r = $(this).closest('.ti-calc'), c = CALC[k];
  c.st = 'manual'; var v1 = $r.find('.cv1').val(), v2 = $r.find('.cv2').length ? $r.find('.cv2').val() : '';
  c.v = v1===''?null:parseFloat(v1); c.v2 = v2===''?null:parseFloat(v2);
  var bad = (v1!==''&&!(parseFloat(v1)>=0))||(v2!==''&&!(parseFloat(v2)>=0));
  $r.find('.ti-err').text(bad?'請填 0 以上的數字':'').toggleClass('show', bad);
  $r.find('.cck').prop('checked', true); $r.find('.cstd').prop('checked', false); $r.find('.ti-badge').attr('class','ti-badge manual').text(BLB.manual);   // 人工修改＝自動視為已確認
});
$('#tiCalcWrap').on('change', '.cck', function(){ var k=$(this).closest('.ti-calc').data('k'); if (this.checked) { if (CALC[k].st==='auto') CALC[k].st='confirmed'; } else { CALC[k].st='auto'; recalc(); return; } paintCalc(k); });
$('#tiCalcWrap').on('change', '.cstd', function(){ var k=$(this).closest('.ti-calc').data('k'); if (this.checked) { CALC[k].st='standard'; CALC[k].v=null; CALC[k].v2=null; } else { CALC[k].st='auto'; recalc(); return; } paintCalc(k); });
$('#tiCalcWrap').on('click', '.crst', function(){ var k=$(this).closest('.ti-calc').data('k'); CALC[k].st='auto'; recalc(); });

/* 螺旋角：十進位 ⇄ 度分秒 自動換算（唯一真值是十進位度數） */
function helixDeg(){
  if ($('input[name=tiHx]:checked').val()==='dms') {
    var d=parseFloat($('#tiHxDd').val())||0, m=parseFloat($('#tiHxMm').val())||0, s=parseFloat($('#tiHxSs').val())||0;
    return ($('#tiHxDd').val()===''&&$('#tiHxMm').val()===''&&$('#tiHxSs').val()==='') ? null : d+m/60+s/3600;
  }
  var v=parseFloat($('#tiHxD').val()); return isNaN(v)?null:v;
}
function toDms(deg){
  var d=Math.floor(deg), mf=(deg-d)*60, m=Math.floor(mf), s=rnd((mf-m)*60,2);
  if (s>=60){ s=0; m++; } if (m>=60){ m=0; d++; } return {d:d,m:m,s:s};
}
var HXDEG = null;   // 螺旋角真值（十進位度數）；十進位／度分秒兩種輸入共用，切換模式時從它換算
function setHelix(deg, mode){
  if (deg===undefined||deg===null||isNaN(deg)) deg = 0;   // 螺旋角未填＝0
  HXDEG = deg;
  if (mode) $('input[name=tiHx][value='+mode+']').prop('checked', true);
  var dms = $('input[name=tiHx]:checked').val()==='dms';
  $('#tiHxDec').toggle(!dms); $('#tiHxDms').toggle(dms);
  if (deg===null||deg===undefined||isNaN(deg)) { $('#tiHxD,#tiHxDd,#tiHxMm,#tiHxSs').val(''); $('#tiHxConv').text(''); return; }
  var x = toDms(deg);
  $('#tiHxD').val(rnd(deg,6)); $('#tiHxDd').val(x.d); $('#tiHxMm').val(x.m); $('#tiHxSs').val(x.s);
  $('#tiHxConv').text(dms ? '＝ '+rnd(deg,6)+' 度' : '＝ '+x.d+'° '+x.m+'′ '+x.s+'″');
}
$('input[name=tiHx]').on('change', function(){ setHelix(HXDEG, null); recalc(); });
$('#tiHxD,#tiHxDd,#tiHxMm,#tiHxSs').on('input', function(){
  var deg = helixDeg(), dms = $('input[name=tiHx]:checked').val()==='dms';
  HXDEG = deg;
  $('#tiHxConv').text(deg===null?'':(dms ? '＝ '+rnd(deg,6)+' 度' : (function(){ var x=toDms(deg); return '＝ '+x.d+'° '+x.m+'′ '+x.s+'″'; })()));
  check('#tiHxD', function(){ return deg!==null && (deg<0||deg>=90) ? '螺旋角必須在 0 ～ 90 度之間' : ''; }, '#tiErrHx');
  recalc();
});
$('#tiModT,#tiModV,#tiPa,#tiZ,#tiX,input[name=tiIo]').on('input change', function(){ defaultMeas(); recalc(); updModHint(); });
$('#tiModV2').on('input change', updModHint);
function updModHint(){
  var p = params(), t = $('#tiModT').val();
  $('#tiModStub').toggle(t==='DP');
  if (t!=='DP') $('#tiModV2').val('');
  var v2 = parseFloat($('#tiModV2').val());
  $('#tiModHint').text(p.mn && t!=='M' ? '＝ M'+rnd(p.mn,4)+(t==='DP'&&v2>0 ? '（短齒 '+$('#tiModV').val()+'/'+v2+'）' : '') : '');
}

/* ───────── 即時驗證（前端擋一次，後端同規則再擋） ───────── */
function check(sel, fn, errSel){
  var msg = fn() || '', $e = $(errSel);
  $(sel).toggleClass('ti-bad', !!msg); $e.text(msg).toggleClass('show', !!msg); return msg;
}
function posInt(v, label, exclMax){
  if (v==='') return ''; if (!/^\d+$/.test(v)) return label+'只能填正整數（不可有小數、負號）';
  var n = parseInt(v,10); if (n<1) return label+'必須大於 0';
  if (exclMax && n>=exclMax) return label+'必須小於 '+exclMax+'（管理員設定的上限）'; return '';
}
function posNum(v, label){ if (v==='') return ''; var n=parseFloat(v); return (isNaN(n)||n<=0) ? label+'必須大於 0' : ''; }
var VAL = [
  ['#tiQty', function(){ return posInt($('#tiQty').val(), '需求支數'); }, '#tiErrQty'],
  ['#tiModV', function(){ return posNum($('#tiModV').val(), '模數'); }, '#tiErrMod'],
  ['#tiPa', function(){ var n=parseFloat($('#tiPa').val()); return $('#tiPa').val()!=='' && (isNaN(n)||n<=0||n>=90) ? '壓力角必須在 0 ～ 90 度之間' : ''; }, '#tiErrPa'],
  ['#tiZ', function(){ return posInt($('#tiZ').val(), '齒數'); }, '#tiErrZ'],
  ['#tiX', function(){ var v=$('#tiX').val(); return v!=='' && (isNaN(parseFloat(v))||Math.abs(parseFloat(v))>5) ? '轉位係數請填 -5 ～ 5' : ''; }, '#tiErrX']
];
VAL.forEach(function(v){ $(v[0]).on('input blur', function(){ check(v[0], v[1], v[2]); }); });
function toolVal(){   // 刀具區欄位（動態產生）：回傳 [selector, 錯誤訊息] 清單
  var s = T.init.settings, out = [];
  var type = $('input[name=tiTt]:checked').val();
  ['tiOd:外徑','tiLen:長度','tiBore:孔徑'].forEach(function(x){ var p=x.split(':'); out.push(['#'+p[0], posNum($('#'+p[0]).val(), p[1]), '#err'+p[0]]); });
  if (type==='shaper') out.push(['#tiShTeeth', posInt($('#tiShTeeth').val(),'齒數'), '#errtiShTeeth']);
  if (type==='hob') { out.push(['#tiSlots', posInt($('#tiSlots').val(),'槽數',s.slots_max), '#errtiSlots']); out.push(['#tiStarts', posInt($('#tiStarts').val(),'牙口數',s.starts_max), '#errtiStarts']); }
  return out;
}
function checkTool(){ var first=''; toolVal().forEach(function(x){ var m=x[1]; $(x[0]).toggleClass('ti-bad',!!m); $(x[2]).text(m).toggleClass('show',!!m); if(m&&!first) first=m; }); return first; }
$('#tiToolWrap').on('input blur', 'input', function(){ checkTool(); });

/* ───────── 刀具欄位（鉋齒刀／滾刀） ───────── */
function optHtml(kind, sel){
  var h = '<option value="">—</option>', list = (T.init.opts[kind]||[]).slice();
  if (sel && !list.some(function(o){ return o.opt_id===sel; }) && T.cur && T.cur[kind+'_name']) list.push({opt_id:sel, name:T.cur[kind+'_name']+'（已停用）'});
  list.forEach(function(o){ h += '<option value="'+o.opt_id+'"'+(o.opt_id===sel?' selected':'')+'>'+esc(o.name)+'</option>'; });
  return h;
}
function numRow(id, lb, en, unit, val){
  return '<div class="ti-row"><label>'+lb+'<small>'+en+'</small></label><div class="ti-cell"><input type="number" id="'+id+'" class="w110" step="any" min="0" value="'+esc(nz(val))+'"><span class="ti-unit">'+unit+'</span><div class="ti-err" id="err'+id+'"></div></div></div>';
}
function buildTool(type, t, ids){
  t = t || {}; ids = ids || {}; var s = T.init.settings, h = '';
  if (!type) { $('#tiToolWrap').html('<div style="padding:8px 12px;color:#8a6d45;font-size:12.5px;">尚未選擇刀具種類（選填）</div>'); return; }
  var prof = '<option value="">— 不選 —</option>'; Object.keys(T.init.profiles).forEach(function(k){ prof += '<option value="'+k+'"'+(t.profile===k?' selected':'')+'>'+esc(T.init.profiles[k])+'</option>'; });
  if (type!=='dresser') h += '<div class="ti-row"><label>齒型<small>六種擇一</small></label><div class="ti-cell"><select id="tiProfile" style="min-width:300px;">'+prof+'</select></div></div>';
  if (type==='shaper') {
    h += '<div class="ti-row"><label>盤式 ／ 鐘式 ／ 帶柄式<small>Disk / Bell / Shank Type</small></label><div class="ti-cell"><select id="tiForm" class="w110"><option value="">—</option>'
       + [['disk','盤式 Disk'],['bell','鐘式 Bell'],['shank','帶柄式 Shank']].map(function(x){ return '<option value="'+x[0]+'"'+(t.form===x[0]?' selected':'')+'>'+x[1]+'</option>'; }).join('')+'</select></div></div>';
  }
  h += numRow('tiOd','外徑','Out. Dia.','mm',t.od) + numRow('tiLen','長度','Total length','mm',t.len) + numRow('tiBore','孔徑','Bore Dia.','mm',t.bore);
  if (type==='dresser') {
    // 鑽石修整輪：只有外徑／長度／孔徑與精度、材質、鍍層，沒有齒數／槽數／牙口數
  } else if (type==='shaper') {
    h += '<div class="ti-row"><label>齒數<small>No. of teeth</small></label><div class="ti-cell"><input type="number" id="tiShTeeth" class="w110" step="1" min="1" value="'+esc(nz(t.teeth))+'"><div class="ti-err" id="errtiShTeeth"></div></div></div>';
  } else {
    h += '<div class="ti-row"><label>槽數<small>No. of teeth（需 &gt;0 且 &lt;'+s.slots_max+'）</small></label><div class="ti-cell"><input type="number" id="tiSlots" class="w110" step="1" min="1" value="'+esc(nz(t.slots))+'"><div class="ti-err" id="errtiSlots"></div></div></div>'
       + '<div class="ti-row"><label>螺旋角<small>Helical angle on PCD</small></label><div class="ti-cell"><input type="text" id="tiHelixText" class="w160" maxlength="40" placeholder="例：依設計" value="'+esc(nz(t.helix_text))+'"></div></div>'
       + '<div class="ti-row"><label>牙口數 ／ 左右旋<small>牙口數需 &gt;0 且 &lt;'+s.starts_max+'，未填＝1；不選左右旋＝無</small></label><div class="ti-cell"><input type="number" id="tiStarts" class="w80" style="width:80px" step="1" min="1" value="'+esc(nz(t.starts)===''?1:t.starts)+'">'
       + '<select id="tiHand" class="w110"><option value="">無</option><option value="LH"'+(t.hand==='LH'?' selected':'')+'>左旋 LH</option><option value="RH"'+(t.hand==='RH'?' selected':'')+'>右旋 RH</option></select><div class="ti-err" id="errtiStarts"></div></div></div>';
  }
  h += '<div class="ti-row"><label>精度<small>Class of accuracy</small></label><div class="ti-cell"><select id="tiAcc" class="w110">'+optHtml('accuracy', ids.accuracy_id)+'</select></div></div>'
     + '<div class="ti-row"><label>材質<small>Material</small></label><div class="ti-cell"><select id="tiMat" class="w110">'+optHtml('material', ids.material_id)+'</select></div></div>'
     + '<div class="ti-row"><label>鍍層<small>Coating</small></label><div class="ti-cell"><select id="tiCoat" class="w110">'+optHtml('coating', ids.coating_id)+'</select></div></div>';
  $('#tiToolWrap').html(h);
  if (!T.canEdit) $('#tiToolWrap :input').prop('disabled', true);
}
var LASTTOOL = {};   // 切換刀種時保留共同欄位（外徑／長度／孔徑／齒型／精度／材質／鍍層）
function readTool(){
  var type = $('input[name=tiTt]:checked').val() || '', t = {};
  if (!type) return {type:'', t:{}, ids:{}};
  t.profile = $('#tiProfile').val()||''; t.od=$('#tiOd').val(); t.len=$('#tiLen').val(); t.bore=$('#tiBore').val();
  if (type==='shaper') { t.form=$('#tiForm').val()||''; t.teeth=$('#tiShTeeth').val(); }
  else if (type==='hob') { t.slots=$('#tiSlots').val(); t.starts=$('#tiStarts').val()||'1'; t.hand=$('#tiHand').val()||''; t.helix_text=$('#tiHelixText').val()||''; }
  t.accuracy_id=$('#tiAcc').val()||''; t.material_id=$('#tiMat').val()||''; t.coating_id=$('#tiCoat').val()||'';
  return {type:type, t:t, ids:{accuracy_id:parseInt(t.accuracy_id,10)||null, material_id:parseInt(t.material_id,10)||null, coating_id:parseInt(t.coating_id,10)||null}};
}
$('input[name=tiTt]').on('change', function(){
  var old = readTool(); var keep = {profile:old.t.profile, od:old.t.od, len:old.t.len, bore:old.t.bore};
  buildTool(this.value, keep, old.ids);
});
$('#tiTtClr').on('click', function(){ $('input[name=tiTt]').prop('checked', false); buildTool('', {}, {}); $('#tiToolHint').text(''); });

/* ───────── 料號／廠商搜尋（輸入即模糊搜尋，下拉用 fixed 定位避免被跳窗捲動容器裁切） ───────── */
function showSug($inp, html){
  var $s = $('#tiSug'), r = $inp[0].getBoundingClientRect();
  $s.css({left:r.left, top:r.bottom+2, minWidth:Math.max(320, r.width)}).html(html).show();
}
function hideSug(){ $('#tiSug').hide().empty(); }
$(document).on('click', function(e){ if (!$(e.target).closest('#tiSug,#tiPart,#tiVSearch').length) hideSug(); });
var partTimer, vTimer, PSEQ = 0;
$('#tiPart').on('input', function(){
  if (T.partId) { unbindPart(); }   // 手動改字＝解除綁定，免得畫面寫 A、實際綁著 B
  var kw = $.trim(this.value), $i = $(this); clearTimeout(partTimer);
  if (!kw) { hideSug(); return; }
  partTimer = setTimeout(function(){
    var seq = ++PSEQ;
    $.getJSON(TAPI, {action:'part_search', kw:kw}, function(res){
      if (seq!==PSEQ || !res.success) return;
      var mk = '<div data-create="1" data-term="'+esc(kw)+'" style="color:#8A5A2B;font-weight:bold;border-top:1px dashed #D8BE93;">＋ 建立新料號「'+esc(kw)+'」（建立後自動綁定）</div>';
      if (!res.rows.length) { showSug($i, '<div style="color:#999;cursor:default;">主檔查無此料號（必須是主檔內的料號才能儲存）</div>'+mk); return; }
      showSug($i, res.rows.map(function(r){ return '<div data-pid="'+r.part_id+'" data-no="'+esc(r.part_no)+'"><b>'+esc(r.part_no)+'</b><small>'+esc(r.drawing_no)+'　'+esc(r.customer||'（未綁客戶）')+'　#'+r.part_id+'</small></div>'; }).join('') + mk);
    });
  }, 250);
});
/* ── 快速建立料號（內嵌主檔管理「新增料號」，比照報價單；建立完成自動綁定回本欄位） ── */
$('#tiSug').on('click', 'div[data-create]', function(){
  var term = String($(this).data('term')||''); hideSug();
  $('#tiPartEmbedFrame').attr('src', '../pages/master_data_management.php?' + $.param({part_embed:1, new_part_no:term}));
  openMask('tiPartEmbed');
});
function closePartEmbed(){ closeMask('tiPartEmbed'); $('#tiPartEmbedFrame').attr('src','about:blank'); }
$('#tiPartEmbedClose').on('click', closePartEmbed);
window.addEventListener('message', function(e){
  if (e.origin !== location.origin) return;
  var fr = document.getElementById('tiPartEmbedFrame');
  if (!fr || e.source !== fr.contentWindow || !e.data) return;
  if (e.data.type === 'eg_part_saved' && e.data.d_id) { closePartEmbed(); bindPart(parseInt(e.data.d_id,10), String(e.data.part_no||'')); }
  else if (e.data.type === 'eg_part_cancel') { closePartEmbed(); if (e.data.reason==='noperm') alert('您沒有在主檔新增料號的權限，請請有權限的人建立後再從清單挑選'); }
});
$('#tiSug').on('click', 'div[data-pid]', function(){ bindPart(parseInt($(this).data('pid'),10), String($(this).data('no'))); hideSug(); });
function unbindPart(){
  T.partId = 0; $('#tiPartOk').hide(); $('#tiPartTag').hide().empty(); $('#tiGearSel').hide().empty(); T.gears = [];
  $('#tiCust').val('').prop('readonly', true).addClass('ro-auto'); $('#tiCustHint').text('');
}
function bindPart(pid, no, keepValues){
  T.partId = pid; $('#tiPart').val(no);
  $('#tiPartTag').html('已綁定 <b>'+esc(no)+'</b> #'+pid+' <span class="x" title="解除綁定">✕</span>').show(); $('#tiPartOk').show();
  $('#tiErrPart').removeClass('show');
  $.getJSON(TAPI, {action:'part_gear', part_id:pid}, function(res){
    if (!res.success || T.partId!==pid) return;
    var c = res.customer||{};
    if (res.nobuy && res.nobuy.length && !(T.cur && T.cur.id)) alert('提醒：此料號已在「客戶未下訂」清單內（'+res.nobuy.map(function(n){ return n.inq_no+(n.quote_no?'／報價單 '+n.quote_no:''); }).join('、')+'），請確認客戶是否已決定下訂。');
    $('#tiCust').val(c.customer||'').prop('readonly', true).addClass('ro-auto');
    $('#tiCustHint').text(c.customer ? '（由料號自動帶入）' : '（此料號主檔未綁客戶）');
    T.gears = res.gears||[];
    var $g = $('#tiGearSel').empty();
    if (T.gears.length>1) { T.gears.forEach(function(g,i){ $g.append('<option value="'+i+'">'+esc('帶入：'+(g.label||('齒型'+(i+1))))+'</option>'); }); $g.show(); } else $g.hide();
    if (!keepValues && T.gears.length) applyGear(T.gears[0]);
    if (!keepValues && res.tool && res.tool.tool_type) applyTool(res.tool);
  });
}
$('#tiPartTag').on('click', '.x', function(){ unbindPart(); $('#tiPart').val('').focus(); });
$('#tiGearSel').on('change', function(){ var g = T.gears[parseInt(this.value,10)]; if (g) applyGear(g); });
function applyTool(t){   // 料號主檔有刀具規格（d_setting_tool）就帶入刀具欄位，之後仍可手動修改
  $('input[name=tiTt][value='+t.tool_type+']').prop('checked', true);
  buildTool(t.tool_type, {profile:t.profile, od:t.od, len:t.len, bore:t.bore, teeth:t.teeth, starts:t.starts, hand:t.hand}, {accuracy_id:null, material_id:t.material_id||null, coating_id:t.coating_id||null});
  if (t.tool_remark && !$('#tiToolRemark').val()) $('#tiToolRemark').val(t.tool_remark);
  $('#tiToolHint').text('已由料號主檔的刀具規格帶入'+(t.hint?'（'+t.hint+'）':''));
  checkTool();
}
function applyGear(g){   // 料號有齒輪資料就帶入，之後仍可手動修改
  $('input[name=tiIo][value='+g.io+']').prop('checked', true);
  $('#tiModT').val(g.module_type); $('#tiModV').val(nz(g.module_val)); updModHint(); $('#tiPa').val(nz(g.pa)); $('#tiZ').val(nz(g.teeth));
  $('#tiX').val(g.x===null?'':g.x); $('#tiHxDir').val(g.helix_dir||'');
  setHelix(g.helix_deg>0 ? g.helix_deg : (g.helix_deg===0?0:null), 'dec');
  T.fwAuto = g.face_width;
  initCalc(); recalc(); updModHint();
}
var VSEQ = 0;
$('#tiVSearch').on('input', function(){
  var kw = $.trim(this.value), $i = $(this); clearTimeout(vTimer);
  if (!kw) { hideSug(); return; }
  vTimer = setTimeout(function(){
    var seq = ++VSEQ;
    $.getJSON(TAPI, {action:'vendor_search', kw:kw}, function(res){
      if (seq!==VSEQ || !res.success) return;
      if (!res.rows.length) { showSug($i, '<div style="color:#999;cursor:default;">查無符合的廠商</div>'); return; }
      showSug($i, res.rows.map(function(r){ var added = T.vendors.some(function(v){ return v.vendor_id===r.vendor_id; });
        return '<div data-vid="'+esc(r.vendor_id)+'" data-name="'+esc(r.vendor_name)+'"'+(added?' style="color:#aaa;"':'')+'><b>'+esc(r.vendor_id)+'</b> '+esc(r.vendor_name)+(added?'（已加入）':'')+'<small>'+esc(r.contact)+' '+esc(r.phone)+' '+esc(r.items)+'</small></div>'; }).join(''));
    });
  }, 250);
});
$('#tiSug').on('click', 'div[data-vid]', function(){
  var id = String($(this).data('vid'));
  if (!T.vendors.some(function(v){ return v.vendor_id===id; })) T.vendors.push({vendor_id:id, vendor_name:String($(this).data('name')), locked:false});
  renderChips(); $('#tiVSearch').val(''); hideSug();
});
function renderChips(){
  $('#tiChips').html(T.vendors.map(function(v,i){ return '<span class="ti-chip'+(v.locked||!T.canEdit?' lock':'')+'" title="'+(v.locked?'已有回覆／下單／附件資料，不能移除；請到「廠商回覆」勾選不再使用':'')+'">'+esc(v.vendor_id)+' '+esc(v.vendor_name)+'<span class="x" data-i="'+i+'">✕</span></span>'; }).join('') || '<span style="color:#999;font-size:12.5px;">尚未選廠商（可之後再補）</span>');
}
$('#tiChips').on('click', '.x', function(){ T.vendors.splice(parseInt($(this).data('i'),10), 1); renderChips(); });

/* ───────── 附件（temp/active；類別必選） ───────── */
function attHtml(rows, canDel){
  if (!rows.length) return '<span style="color:#999;font-size:12.5px;">尚無附件</span>';
  var cats = T.init.att_cats;
  return rows.map(function(a){ return '<div class="ti-att"><span class="cat">'+esc(cats[a.category]||a.category)+'</span><a href="'+TAPI+'?action=att_download&att_id='+a.att_id+'" target="_blank">'+esc(a.name)+'</a>'
    + (a.note?'<span style="color:#8a6d45;">'+esc(a.note)+'</span>':'')+'<span style="color:#aaa;font-size:11.5px;">'+esc(a.by)+' '+esc(dt((a.at||'').slice(0,10)))+'</span>'
    + (canDel?'<span class="del" data-att="'+a.att_id+'" title="刪除">✕</span>':'')+'</div>'; }).join('');
}
function loadAtt(){
  var inqId = T.cur ? T.cur.id : 0;
  tget('att_list', {inq_id:inqId, temp_key:inqId?'':T.tempKey}, function(r){
    var rows = r.rows.filter(function(a){ return !a.vid; });
    $('#tiAtt').html(attHtml(rows, T.canEdit));
  });
}
function upload(prefix, extra, msgSel, done){
  var cat = $('#'+prefix+'Cat').attr('data-val'), f = $('#'+prefix+'File')[0].files[0];
  if (!cat) { $(msgSel).css('color','#C4442D').text('請先選擇附件類別'); return; }
  if (!f) { $(msgSel).css('color','#C4442D').text('請選擇要上傳的檔案'); return; }
  var fd = new FormData(); fd.append('action','att_upload'); fd.append('csrf',CSRF); fd.append('category',cat); fd.append('note',$('#'+prefix+'Note').val()); fd.append('file',f);
  Object.keys(extra).forEach(function(k){ fd.append(k, extra[k]); });
  $(msgSel).css('color','#8a6d45').text('上傳中…');
  $.ajax({url:TAPI, method:'POST', data:fd, processData:false, contentType:false, dataType:'json'}).done(function(res){
    if (!res.success) { $(msgSel).css('color','#C4442D').text(res.message||'上傳失敗'); return; }
    $(msgSel).text(''); $('#'+prefix+'File').val(''); $('#'+prefix+'Note').val(''); done();
  }).fail(function(){ $(msgSel).css('color','#C4442D').text('連線失敗'); });
}
function fillCats($sel, keys){ $sel.attr('data-val','').html(keys.map(function(k){ return '<button type="button" class="ti-catbtn" data-v="'+k+'">'+esc(T.init.att_cats[k])+'</button>'; }).join('')); }
$(document).on('click', '.ti-catbtn', function(){ var $g = $(this).parent(); $g.attr('data-val', $(this).data('v')); $g.find('.ti-catbtn').removeClass('on'); $(this).addClass('on'); });
$('#tiAttBtn').on('click', function(){ upload('tiAtt', {inq_id:T.cur?T.cur.id:0, temp_key:T.tempKey}, '#tiAttMsg', loadAtt); });
$('#tiAtt').on('click', '.del', function(){ if (confirm('刪除這份附件？')) tpost('att_delete', {att_id:$(this).data('att')}, loadAtt); });

/* ───────── 新增／編輯 ───────── */
function resetForm(){
  initCalc(); MEAS_USER = false; T.fwAuto = null; T.partId = 0; T.gears = []; T.vendors = []; LASTTOOL = {};
  $('#tiBody input[type=text],#tiBody input[type=number],#tiBody textarea').val(''); $('#tiPa').val(20);
  $('input[name=tiIo][value=ext]').prop('checked', true); $('#tiModT').val('M'); $('#tiModV2').val(''); $('#tiModStub').hide(); $('#tiHxDir').val('');
  $('input[name=tiHx][value=dec]').prop('checked', true); setHelix(null,'dec'); $('input[name=tiTt]').prop('checked', false);
  $('#tiToolHint').text(''); $('#tiPartTag').hide(); $('#tiPartOk').hide(); $('#tiGearSel').hide(); $('#tiCust').val('').prop('readonly', true).addClass('ro-auto'); $('#tiCustHint').text('');
  $('.ti-err').removeClass('show').text(''); $('.ti-bad').removeClass('ti-bad'); $('#tiAttMsg').text('');
  $('#tiBody :input').prop('disabled', false); $('#tiNo,#tiDate,#tiWho').prop('readonly', true); $('#tiSave').show();
  buildCalcRows(); setMeas('wk', false); buildTool('', {}, {}); fillCats($('#tiAttCat'), ['inquiry','drawing','other']); renderChips(); updModHint();
}
function openNew(){
  if (!T.init) { tget('init', {}, function(r){ T.init = r; openNew(); }); return; }
  T.cur = null; T.canEdit = true; T.tempKey = 'ti' + Date.now().toString(36) + Math.random().toString(36).slice(2,8);
  resetForm();
  $('#tiTitle').text('新增刀具詢價'); $('#tiNo').val('（儲存後產生）'); $('#tiDate').val(egFmtDate(todayStr())); $('#tiWho').val(MY_NAME);
  recalc(); loadAtt(); openMask('tiMask');
}
function openEdit(id){
  if (!T.init) { tget('init', {}, function(r){ T.init = r; openEdit(id); }); return; }
  tget('get', {id:id}, function(res){
    var r = res.inq; T.cur = r; T.canEdit = !!r.can_edit; T.tempKey = '';
    resetForm();
    $('#tiTitle').text((T.canEdit?'編輯':'檢視')+'刀具詢價　'+r.inq_no);
    $('#tiNo').val(r.inq_no); $('#tiDate').val(egFmtDate(r.inq_date)); $('#tiWho').val(r.created_by_name);
    $('#tiPart').val(r.part_no); $('#tiCust').val(r.customer||''); $('#tiQty').val(nz(r.qty));
    if (r.part_id) { T.partId = r.part_id; $('#tiPartTag').html('已綁定 <b>'+esc(r.part_no)+'</b> #'+r.part_id+' <span class="x" title="解除綁定">✕</span>').show(); $('#tiPartOk').show(); $('#tiCust').prop('readonly', true).addClass('ro-auto'); $('#tiCustHint').text('（由料號自動帶入）');
      $.getJSON(TAPI, {action:'part_gear', part_id:r.part_id}, function(g){ if (g.success) { T.gears = g.gears||[]; if (!T.fwAuto && T.gears.length) { T.fwAuto = T.gears[0].face_width; recalc(); }
        var $g = $('#tiGearSel').empty(); if (T.gears.length>1) { T.gears.forEach(function(x,i){ $g.append('<option value="'+i+'">'+esc('帶入：'+(x.label||('齒型'+(i+1))))+'</option>'); }); $g.show(); } } }); }
    $('input[name=tiIo][value='+(r.gear_io||'ext')+']').prop('checked', true);
    var s = r.spec||{};
    $('#tiModT').val(s.module_type||'M'); $('#tiModV').val(nz(s.module_val)); $('#tiModV2').val(nz(s.module_val2)); updModHint(); $('#tiPa').val(nz(s.pa)); $('#tiZ').val(nz(s.teeth)); $('#tiX').val(nz(s.x)); $('#tiHxDir').val(s.helix_dir||'');
    setHelix(s.helix_deg===undefined?null:s.helix_deg, s.helix_mode||'dec');
    Object.keys(CALC_DEF).forEach(function(k){ var c = s[k]; if (c) CALC[k] = {st:c.st||'auto', v:c.v===undefined?null:c.v, v2:c.v2===undefined?null:c.v2}; });
    if (s.meas) setMeas(s.meas, true); else { MEAS_USER = false; defaultMeas(); }
    recalc();
    if (r.tool_type) { $('input[name=tiTt][value='+r.tool_type+']').prop('checked', true); var t = r.tool||{}; buildTool(r.tool_type, t, {accuracy_id:r.accuracy_id, material_id:r.material_id, coating_id:r.coating_id}); }
    var sp = r.special||{}; $('#tiChamfer').val(sp.chamfer||''); $('#tiStock').val(sp.stock||''); $('#tiToolRemark').val([sp.tool_remark, sp.work_remark, r.remark].filter(function(x){ return !!x; }).join('\n'));   // 舊資料的工件備註／詢價備註併入這一個
    T.vendors = r.vendors.map(function(v){ return {vendor_id:v.vendor_id_no, vendor_name:v.vendor_name, locked: !!(v.reply_date||v.unit_price!==null||v.order_date)}; });
    renderChips(); updModHint(); loadAtt();
    if (!T.canEdit) { $('#tiBody :input').prop('disabled', true); $('#tiSave').hide(); $('.ti-upl').hide(); }
    else $('.ti-upl').show();
    $('#tiBody :input[readonly]').prop('readonly', true);
    openMask('tiMask');
  });
}
$('#tiSave').on('click', function(){
  var errs = [];
  VAL.forEach(function(v){ var m = check(v[0], v[1], v[2]); if (m) errs.push(m); });
  var m2 = checkTool(); if (m2) errs.push(m2);
  var partTxt = $.trim($('#tiPart').val());
  if (!T.partId) {
    $('#tiErrPart').text(partTxt ? '這個料號尚未從主檔挑選綁定：請從下拉清單點選料號（綁定後右側會出現綠色勾勾）' : '請輸入料號並從主檔清單挑選綁定').addClass('show');
    alert('料號尚未綁定，無法儲存。\n\n請在「工件編號」欄輸入料號，並從下拉清單中點選主檔料號；綁定成功後右側會出現綠色 ✔。');
    $('#tiPart').focus(); return;
  }
  Object.keys(CALC).forEach(function(k){ var c = CALC[k]; if ((c.v!==null&&c.v<0)||(c.v2!==null&&c.v2<0)) errs.push(CALC_DEF[k].lb+'請填 0 以上的數字'); });
  if (errs.length) { alert('尚有欄位需要修正：\n・'+errs.slice(0,6).join('\n・')); return; }
  var s = params(), spec = {module_type:$('#tiModT').val(), module_val:$('#tiModV').val(), module_val2:($('#tiModT').val()==='DP'?$('#tiModV2').val():''), pa:$('#tiPa').val(), teeth:$('#tiZ').val(), x:$('#tiX').val(),
      meas:MEAS, helix_mode:$('input[name=tiHx]:checked').val(), helix_deg:(helixDeg()===null?0:rnd(helixDeg(),6)), helix_dir:$('#tiHxDir').val()};
  Object.keys(CALC).forEach(function(k){ spec[k] = {st:CALC[k].st, v:CALC[k].v, v2:CALC[k].v2}; });
  var tool = readTool();
  var data = {id:T.cur?T.cur.id:0, part_id:T.partId, part_no_text:partTxt, customer_text:'', qty:$('#tiQty').val(),
      gear_io:$('input[name=tiIo]:checked').val(), spec:JSON.stringify(spec), tool_type:tool.type, tool:JSON.stringify(tool.t),
      special:JSON.stringify({chamfer:$('#tiChamfer').val(), stock:$('#tiStock').val(), tool_remark:$('#tiToolRemark').val(), work_remark:''}),
      remark:'', vendors:JSON.stringify(T.vendors.map(function(v){ return v.vendor_id; })), temp_key:T.tempKey};
  var $b = $(this).prop('disabled', true);
  tpost('save', data, function(res){ $b.prop('disabled', false); closeMask('tiMask'); loadList(T.page); }, function(res){ $b.prop('disabled', false); alert(res.message||'儲存失敗'); });
});

/* ───────── 廠商回覆 ───────── */
var DUE_AUTO = true;   // 交期是系統依「下訂日＋交期天數」算的；使用者手動改過就不再自動覆蓋
function vCan(){ return !!(T.vcur && T.vcur.inq.can_edit); }
function paintRecv(){
  var r = $('#tvRecv').val();
  if (r) { $('#tvRecvTxt').html('✔ 已到貨，到貨日 <b>'+esc(dt(r))+'</b>　'); $('#tvDoRecv').hide(); $('#tvUndoRecv').toggle(vCan()); }
  else { $('#tvRecvTxt').text('貨到了就填到貨數量並按「已到貨」，系統自動記錄今天為到貨日並停止交期提醒：'); $('#tvDoRecv').toggle(vCan()); $('#tvUndoRecv').hide(); }
}
/* ───── ④ 到貨處理：一批到貨可部分出貨（快速出貨，綁訂單）、部分入庫（選儲位與數量） ───── */
function paintAlloc(){
  var v = T.vcur.v, can = vCan(), a = v.alloc || {recv:0, stock:0, ship:0, remain:0, rows:[]}, on = !!v.received_date;
  $('#tvAllocSec').toggle(on); if (!on) return;
  var bound = !!v.tool_part_id;
  $('#tvAllocSum').html('到貨 <b>'+a.recv+'</b> 個　已入庫 <b>'+a.stock+'</b>　已出貨 <b>'+a.ship+'</b>　待出貨（預留）<b>'+(a.hold||0)+'</b>　<span class="'+(a.remain>0?'ti-late':'')+'">尚未處理 <b>'+a.remain+'</b></span>'
    + (bound ? '' : '<br><span class="ti-late">請先在「② 下訂」填刀號並建立／綁定刀具料號，才能入庫或出貨。</span>'));
  var KL = {stock:'入庫', ship:'出貨', hold:'預留待出貨'};
  $('#tvAllocList').html(a.rows.length ? '<table class="ti-vt"><tr><th>日期</th><th>處理</th><th>數量</th><th>去向</th><th></th></tr>' + a.rows.map(function(x){
    var dest = x.kind==='stock' ? '儲位 '+esc(x.loc_code) : (x.kind==='ship' ? '出貨單 '+esc(x.is_number)+'（訂單 '+esc(x.order_no||('#'+x.order_id))+'）' : '訂單 '+esc(x.order_no||('#'+x.order_id)));
    var btn = (x.kind==='hold' && can) ? '<button type="button" class="ti-mini warm hs" data-a="'+x.alloc_id+'">開立出貨單</button> <button type="button" class="ti-mini hc" data-a="'+x.alloc_id+'">取消預留</button>' : '';
    return '<tr><td>'+esc(dt(x.alloc_date))+'</td><td>'+KL[x.kind]+'</td><td>'+x.qty+'</td><td>'+dest+'</td><td>'+btn+'</td></tr>'; }).join('') + '</table>' : '');
  var act = can && bound && a.remain > 0; $('#tvAllocAct').toggle(act); if (!act) return;
  var locs = T.init.locs || [], $l = $('#tvLoc').empty();
  locs.forEach(function(l){ $l.append('<option value="'+l.location_id+'">'+esc(l.label)+'</option>'); });
  $('#tvLoc,#tvStockQty,#tvDoStock').prop('disabled', !locs.length);
  $('#tvLocMsg').css('color','#C4442D').text(locs.length ? '' : '尚未設定可選儲位，請刀具詢價管理員到「刀具選項設定」勾選');
  $('#tvStockQty,#tvShipQty').val(a.remain); $('#tvStockDate,#tvShipDate').val(todayStr()); $('#tvOrdKw').val(''); loadShipOrders('');
}
function loadShipOrders(kw){
  tget('ship_orders', {vid:T.vcur.v.vid, kw:kw}, function(res){
    var $s = $('#tvOrd').empty();
    if (!res.rows.length) { $s.append('<option value="">'+(kw ? '查無符合的訂單' : '這支料號目前沒有待出貨的訂單，可用上方關鍵字搜尋其他訂單')+'</option>'); return; }
    res.rows.forEach(function(o){
      $s.append('<option value="'+o.Order_id+'" data-remain="'+o.remain+'">'+(o.same_part?'★ ':'')+esc('訂單 '+o.Order_oo+'｜'+o.client_display+'｜'+o.d_id+'｜訂 '+o.Qty+' 待出 '+o.remain+(o.delivery?'｜交期 '+o.delivery:''))+'</option>');
    });
    $s.trigger('change');
  });
}
$('#tvOrd').on('change', function(){ var rm = parseInt($(this).find(':selected').data('remain'),10)||0, a = (T.vcur.v.alloc||{remain:0}); if (rm) $('#tvShipQty').val(Math.min(rm, a.remain)); });
$('#tvOrdSearch').on('click', function(){ loadShipOrders($.trim($('#tvOrdKw').val())); });
$('#tvDoStock').on('click', function(){
  var q = parseInt($('#tvStockQty').val(),10), loc = parseInt($('#tvLoc').val(),10)||0;
  if (!loc) { alert('請選擇儲位'); return; } if (!(q>=1)) { alert('請填入庫數量（大於 0 的整數）'); return; }
  tpost('alloc_stock', {vid:T.vcur.v.vid, loc_id:loc, qty:q, date:$('#tvStockDate').val()}, function(res){ alert(res.message); refreshVendor(); });
});
$('#tvDoHold').on('click', function(){
  var q = parseInt($('#tvShipQty').val(),10), oid = parseInt($('#tvOrd').val(),10)||0;
  if (!oid) { alert('請選擇要預留給哪張訂單'); return; } if (!(q>=1)) { alert('請填預留數量（大於 0 的整數）'); return; }
  tpost('alloc_hold', {vid:T.vcur.v.vid, order_id:oid, qty:q, date:$('#tvShipDate').val()}, function(res){ alert(res.message); refreshVendor(); });
});
$('#tvAllocList').on('click', '.hs', function(){ tpost('alloc_hold_ship', {alloc_id:$(this).data('a'), date:todayStr()}, function(res){ alert(res.message); refreshVendor(); }); });
$('#tvAllocList').on('click', '.hc', function(){ if (confirm('取消這筆預留？數量會回到「尚未處理」。')) tpost('alloc_hold_cancel', {alloc_id:$(this).data('a')}, function(res){ alert(res.message); refreshVendor(); }); });
$('#tvDoShip').on('click', function(){
  var q = parseInt($('#tvShipQty').val(),10), oid = parseInt($('#tvOrd').val(),10)||0;
  if (!oid) { alert('請選擇要綁定的訂單（出貨單一定要綁定訂單）'); return; } if (!(q>=1)) { alert('請填出貨數量（大於 0 的整數）'); return; }
  tpost('alloc_ship', {vid:T.vcur.v.vid, order_id:oid, qty:q, date:$('#tvShipDate').val()}, function(res){ alert(res.message); refreshVendor(); });
});
function showOrder(on){
  $('#tvOrderSec').toggle(on); $('#tvOrderBar').toggle(!on && vCan()); $('#tvRecvBar').toggle(on); paintRecv();
}
function openVendor(inqId, vid){
  if (!T.init) { tget('init', {}, function(r){ T.init = r; openVendor(inqId, vid); }); return; }
  tget('get', {id:inqId}, function(res){
    var r = res.inq, v = r.vendors.filter(function(x){ return x.vid===vid; })[0]; if (!v) return;
    T.vcur = {inq:r, v:v}; var can = !!r.can_edit;
    $('#tvTitle').text('廠商回覆／下單　'+v.vendor_id_no+' '+v.vendor_name);
    $('#tvInfo').html('詢價單 <b>'+esc(r.inq_no)+'</b>　'+esc(r.part_no)+'　'+esc(r.customer||'')+'　詢價日 '+esc(dt(r.inq_date)));
    var $c = $('#tvCur').empty(); T.init.currencies.forEach(function(c){ $c.append('<option>'+c+'</option>'); }); $c.val(v.currency||'NTD');
    $('#tvReply').val(v.reply_date || (can ? todayStr() : ''));   // 回覆日預設今天
    $('#tvPrice').val(nz(v.unit_price)); $('#tvLead').val(nz(v.lead_days)); $('#tvNote').val(v.reply_note||'');
    $('input[name=tvUnit][value='+(v.lead_unit||'work')+']').prop('checked', true);
    $('#tvOrder').val(v.order_date||''); $('#tvDue').val(v.due_date||''); $('#tvRemind').val(v.remind_days); $('#tvRecv').val(v.received_date||''); $('#tvRecvQty').val(v.recv_qty||r.qty||1); $('#tvVoid').prop('checked', !!v.is_void);
    DUE_AUTO = !v.due_date;
    $('.ti-err').removeClass('show').text(''); $('#tvAttMsg').text('');
    $('#tvMask :input').not('#tvAttFile,#tvAttNote,#tvAttBtn').prop('disabled', !can); $('#tvSave').toggle(can); $('#tvMask .ti-upl').toggle(can);
    fillCats($('#tvAttCat'), ['quote','drawing','other']);
    $('#tvInqAtt').html(attHtml(r.attaches.filter(function(a){ return !a.vid; }), false));
    showOrder(!!v.order_date); paintTool(); paintAlloc();
    loadVAtt(); openMask('tvMask');
  });
}
function loadVAtt(){
  var r = T.vcur.inq; tget('att_list', {inq_id:r.id}, function(x){ T.vcur.inq.attaches = x.rows;
    $('#tvAtt').html(attHtml(x.rows.filter(function(a){ return a.vid===T.vcur.v.vid; }), !!r.can_edit)); });
}
$('#tvAttBtn').on('click', function(){ upload('tvAtt', {vid:T.vcur.v.vid}, '#tvAttMsg', function(){ loadVAtt(); loadList(T.page); }); });
$('#tvAtt').on('click', '.del', function(){ if (confirm('刪除這份附件？')) tpost('att_delete', {att_id:$(this).data('att')}, function(){ loadVAtt(); loadList(T.page); }); });
$('#tvPrice').on('input', function(){ var v=$(this).val(), bad = v!=='' && !(parseFloat(v)>=0); $('#tvErrPrice').text(bad?'單價請填 0 以上的數字':'').toggleClass('show',bad); $(this).toggleClass('ti-bad',bad); });
$('#tvRemind').on('input', function(){ var v=$(this).val(), bad = !/^\d+$/.test(v)||parseInt(v,10)>60; $('#tvErrRemind').text(bad?'請填 0～60 的整數':'').toggleClass('show',bad); $(this).toggleClass('ti-bad',bad); });
function calcDue(quiet){
  var o = $('#tvOrder').val(), l = $('#tvLead').val();
  if (!o || l==='') { if (!quiet) alert('請先填下訂日與交期天數'); return; }
  tget('calc_due', {order:o, days:l, unit:$('input[name=tvUnit]:checked').val()}, function(r){ $('#tvDue').val(r.due); DUE_AUTO = true; });
}
$('#tvDueCalc').on('click', function(){ calcDue(false); });
$('#tvDue').on('input', function(){ DUE_AUTO = false; });
$('#tvLead,#tvOrder,input[name=tvUnit]').on('change', function(){ if (DUE_AUTO && $('#tvOrderSec').is(':visible')) calcDue(true); });
$('#tvDoOrder').on('click', function(){   // ② 下訂：展開下訂區，下訂日預設今天
  showOrder(true); if (!$('#tvOrder').val()) $('#tvOrder').val(todayStr()); DUE_AUTO = !$('#tvDue').val(); calcDue(true);
});
/* ───── 下訂後填刀號 → 建立刀具料號；同廠商同刀號／主檔已有同編號時讓使用者決定 ───── */
function paintTool(){
  var v = T.vcur.v, can = vCan();
  if (v.tool_part_id) {
    $('#tvToolNo').val(v.tool_no).prop('readonly', true); $('#tvToolMake').hide(); $('#tvToolUnbind').toggle(can);
    $('#tvToolMsg').html('✔ 已綁定刀具料號 #'+v.tool_part_id);
  } else {
    $('#tvToolNo').val(v.tool_no||'').prop('readonly', !can); $('#tvToolMake').toggle(can).prop('disabled', !v.order_date); $('#tvToolUnbind').hide();
    $('#tvToolMsg').text(v.order_date ? '' : '請先儲存下訂日，才能建立料號');
  }
}
function refreshVendor(){ var r = T.vcur; openVendor(r.inq.id, r.v.vid); loadList(T.page); }
function toolPartCall(mode, dId, toolNo){
  tpost('tool_part', {vid:T.vcur.v.vid, tool_no:toolNo, mode:mode, d_id:dId||0}, function(res){
    closeMask('tnMask'); alert(res.message); refreshVendor();
  }, function(res){
    if (res.conflict) showToolConflict(res.matches||[], toolNo, res.others||0); else alert(res.message||'操作失敗');
  });
}
function showToolConflict(ms, toolNo, others){
  var r = T.vcur.inq;
  $('#tnInfo').html('主檔已有一支料號，<b>刀號與所有規格條件都跟這次完全相同</b>（刀種、模數、壓力角、牙口數、外徑-長度、D+F、內徑、類型、材質、塗層、廠商）。<b>請確認是不是同一支刀</b>：是就「綁定這個」（不會重複建立）；確定是不同的刀才按「仍要新建」（刀號會自動加後綴，例如 '+esc(toolNo)+'-2）。'
    + (others ? '<br><span style="color:#8a6d45;">另有 '+others+' 個同刀號但規格不同的料號，不視為同一支刀，這裡不列出。</span>' : '')
    + '<br>這次詢價的刀具：<b>'+esc(toolSum(r)||'（未填刀具規格）')+'</b>');
  $('#tnList').html('<table class="ti-vt"><tr><th>料號</th><th>客戶</th><th>主檔規格</th><th>說明</th><th></th></tr>'
    + ms.map(function(m){
        return '<tr><td><b>'+esc(m.part_no)+'</b> #'+m.d_id+'<br><small>'+esc(m.spec_no)+' '+esc(m.revision)+'</small></td><td>'+esc(m.customer)+'</td><td>'+esc(m.summary)+'</td>'
          + '<td><span class="ti-late">所有條件相同</span>'+(m.same_vendor_inq?'<br><small>同廠商已用於 '+esc(m.same_vendor_inq)+'</small>':'')+'</td>'
          + '<td><button type="button" class="ti-mini warm tnBind" data-d="'+m.d_id+'" style="height:28px;">綁定這個</button></td></tr>'; }).join('')
    + '</table>');
  $('#tnMask').data('tool', toolNo); openMask('tnMask');
}
$('#tvToolMake').on('click', function(){
  var no = $.trim($('#tvToolNo').val());
  if (!no) { $('#tvToolMsg').css('color','#C4442D').text('請先填刀號'); return; }
  $('#tvToolMsg').css('color','#8a6d45').text('');
  toolPartCall('create', 0, no);
});
$('#tnList').on('click', '.tnBind', function(){ toolPartCall('bind', parseInt($(this).data('d'),10), String($('#tnMask').data('tool'))); });
$('#tnSuffix').on('click', function(){ if (confirm('確定要另外新建料號（刀號加後綴）？若其實是同一支刀，請改按「綁定這個」。')) toolPartCall('suffix', 0, String($('#tnMask').data('tool'))); });
$('#tvToolUnbind').on('click', function(){ if (confirm('解除這家廠商與刀具料號的綁定？主檔裡的料號不會被刪除。')) toolPartCall('unbind', 0, ''); });
function saveVendor(done){
  if ($('#tvErrPrice').hasClass('show')||$('#tvErrRemind').hasClass('show')) { alert('尚有欄位需要修正'); return; }
  var data = {vid:T.vcur.v.vid, reply_date:$('#tvReply').val(), currency:$('#tvCur').val(), unit_price:$('#tvPrice').val(), lead_days:$('#tvLead').val(), lead_unit:$('input[name=tvUnit]:checked').val(), reply_note:$('#tvNote').val(),
      order_date:$('#tvOrder').val(), due_date:$('#tvDue').val(), remind_days:$('#tvRemind').val(), received_date:$('#tvRecv').val(), recv_qty:$('#tvRecvQty').val(), is_void:$('#tvVoid').prop('checked')?1:0};
  $('#tvSave,#tvDoRecv,#tvUndoRecv').prop('disabled', true);
  tpost('vendor_save', data, function(){ $('#tvSave,#tvDoRecv,#tvUndoRecv').prop('disabled', false); closeMask('tvMask'); loadList(T.page); },
    function(res){ $('#tvSave,#tvDoRecv,#tvUndoRecv').prop('disabled', false); alert(res.message||'儲存失敗'); });
}
$('#tvSave').on('click', function(){ saveVendor(); });
$('#tvDoRecv').on('click', function(){   // ③ 已到貨：自動記錄今天為到貨日
  if (!$('#tvOrder').val()) { alert('請先填下訂日'); return; }
  if (!(parseInt($('#tvRecvQty').val(),10) >= 1)) { alert('請填到貨數量（大於 0 的整數）'); return; }
  if (!confirm('確定這家廠商已到貨？系統會記錄今天（'+egFmtDate(todayStr())+'）為到貨日，並停止交期提醒。')) return;
  $('#tvRecv').val(todayStr()); paintRecv(); saveVendor();
});
$('#tvUndoRecv').on('click', function(){ if (!confirm('取消到貨紀錄？交期提醒會恢復。')) return; $('#tvRecv').val(''); paintRecv(); saveVendor(); });

/* ───────── 管理員：選項與上限設定 ───────── */
$('#tBtnSet').on('click', function(){ renderSettings(); openMask('tsMask'); });
var TS_LOCS = [], TS_SEL = {};
function drawLocs(){
  var kw = $.trim($('#tsLocKw').val()).toLowerCase(), only = $('#tsLocTool').prop('checked'), h = '', shown = 0;
  TS_LOCS.forEach(function(l){
    if (only && !l.is_tool && !TS_SEL[l.location_id]) return;      // 已勾選的一律顯示，免得篩選後看不到
    if (kw && l.label.toLowerCase().indexOf(kw) < 0) return;
    shown++;
    h += '<label class="ti-ck" style="display:flex;padding:2px 0;"><input type="checkbox" class="tsLoc" value="'+l.location_id+'"'+(TS_SEL[l.location_id]?' checked':'')+'> '+esc(l.label)+(l.is_tool?' <span class="ti-badge">刀具類別</span>':'')+'</label>';
  });
  $('#tsLocList').html(h || '<span style="color:#999;font-size:12.5px;">沒有符合的儲位</span>');
  $('#tsLocCnt').text('已選 '+Object.keys(TS_SEL).length+' 個儲位，目前顯示 '+shown+' 個');
}
function subSel(id, list, cur, autoName){   // 工件小類下拉；0＝依名稱自動找
  var h = '<select id="'+id+'" style="min-width:220px;max-width:100%;height:30px;border:1px solid #D8BE93;border-radius:4px;"><option value="0">（依名稱自動：'+esc(autoName)+'）</option>';
  (list||[]).forEach(function(x){ h += '<option value="'+x.sub_type_id+'"'+(parseInt(cur,10)===parseInt(x.sub_type_id,10)?' selected':'')+'>'+esc(x.sub_type_name)+'</option>'; });
  return h + '</select>';
}
function renderSettings(){
  tget('settings_get', {}, function(r){
    var st = r.settings;
    TS_LOCS = r.locations || []; TS_SEL = {};
    String(st.stock_locs||'').split(',').forEach(function(x){ x = parseInt(x,10); if (x>0) TS_SEL[x] = 1; });
    var save = '<button type="button" class="ti-mini warm tsSaveAll" style="height:30px;">儲存設定</button>';
    var h = '<div class="ti-sec"><h5>數值上限與列印 <small>牙口數、槽數：需 &gt;0 且 &lt; 上限</small></h5>'
      + '<div class="ti-row"><label>牙口數上限</label><div class="ti-cell"><input type="number" id="tsStarts" class="w80" style="width:90px" min="2" value="'+st.starts_max+'"></div></div>'
      + '<div class="ti-row"><label>槽數上限</label><div class="ti-cell"><input type="number" id="tsSlots" class="w80" style="width:90px" min="2" value="'+st.slots_max+'"></div></div>'
      + '<div class="ti-row"><label>列印簽章欄<small>預設隱藏「審核」，只印經辦與簽收</small></label><div class="ti-cell"><label class="ti-ck"><input type="checkbox" id="tsReview"'+(st.print_review?' checked':'')+'> 列印時顯示「審核」欄</label></div></div>'
      + '<div class="ti-row"><label>單號前綴<small>目前：'+esc(st.no_prefix)+'</small></label><div class="ti-cell"><span class="ti-unit">刀具詢價的單號前綴在「一般詢價 → 模組設定」設定（只有詢價單管理員可以改）</span></div></div>'
      + '<div style="padding:6px 12px;">'+save+'</div></div>'
      + '<div class="ti-sec"><h5>內齒提示 <small>工件為內齒時，齒頂徑／齒底徑符合條件就在該欄下方顯示提示（只提醒，不擋存檔）</small></h5><div style="padding:6px 12px;">'
      + '<div id="tsAlertList"></div><div style="margin-top:6px;"><button type="button" class="ti-mini" id="tsAlertAdd">＋ 新增一條提示</button> '+save+'</div></div></div>'
      + '<div class="ti-sec"><h5>自動建立刀具料號 <small>下訂後填刀號時，在主檔管理建立料號</small></h5>'
      + '<div class="ti-row"><label>滾刀 → 工件小類<small>建立料號時自動選這個小類，「規格」欄也填小類名稱</small></label><div class="ti-cell">'+subSel('tsSubHob', r.sub_types, st.sub_hob, '滾齒刀')+'</div></div>'
      + '<div class="ti-row"><label>鉋齒刀 → 工件小類<small>主檔稱「插齒刀」</small></label><div class="ti-cell">'+subSel('tsSubShaper', r.sub_types, st.sub_shaper, '插齒刀')+'</div></div>'
      + '<div class="ti-row"><label>重複判定<small>什麼情況才算同一支刀</small></label><div class="ti-cell" style="display:block;">'
      + '<label class="ti-ck" style="display:flex;"><input type="radio" name="tsDup" value="strict"'+(st.dup_mode!=='always_new'?' checked':'')+'> 所有條件都相同才算同一支刀（刀號、規格、廠商全部相同才詢問是否綁定；有任何一項不同就直接新建）</label>'
      + '<label class="ti-ck" style="display:flex;"><input type="radio" name="tsDup" value="always_new"'+(st.dup_mode==='always_new'?' checked':'')+'> 一律新建（不比對、不詢問，每次都建立新料號，刀號被占用時自動加後綴）</label></div></div>'
      + '<div style="padding:6px 12px;">'+save+'</div></div>'
      + '<div class="ti-sec"><h5>到貨入庫的可選儲位 <small>勾選後，詢價單的「入庫」只能選這些儲位（儲位資料來自庫存管理）</small></h5><div style="padding:6px 12px;">'
      + '<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:6px;"><input type="text" id="tsLocKw" placeholder="輸入儲位名稱或區域篩選" style="height:30px;border:1px solid #D8BE93;border-radius:4px;padding:0 8px;width:220px;">'
      + '<label class="ti-ck"><input type="checkbox" id="tsLocTool" checked> 只列刀具類別可用的儲位</label><span class="ti-unit" id="tsLocCnt"></span>'+save+'</div>'
      + '<div id="tsLocList" style="max-height:220px;overflow:auto;border:1px solid #EADFC8;border-radius:4px;padding:4px 8px;"></div></div></div>';
    Object.keys(r.kinds).forEach(function(k){
      h += '<div class="ti-sec"><h5>'+r.kinds[k]+'選項 <small>已被詢價單選用的不可刪除、但可改名；也可取消「啟用」讓新單不再出現</small></h5><div style="padding:6px 12px;">';
      r.opts[k].forEach(function(o){
        h += '<div class="ti-opt-row" data-id="'+o.opt_id+'" data-kind="'+k+'"><input type="text" class="on" value="'+esc(o.name)+'" maxlength="60"><label class="ti-ck"><input type="checkbox" class="oa"'+(o.is_active?' checked':'')+'> 啟用</label>'
          + '<button type="button" class="ti-mini osave">儲存</button><button type="button" class="ti-mini odel" style="color:#DD5138;" '+(o.used?'disabled title="已被 '+o.used+' 張詢價單選用，不可刪除"':'')+'>刪除</button>'+(o.used?'<span class="ti-unit">已用 '+o.used+' 張</span>':'')+'</div>';
      });
      h += '<div class="ti-opt-row" data-id="0" data-kind="'+k+'"><input type="text" class="on" placeholder="新增'+r.kinds[k]+'選項" maxlength="60"><input type="hidden" class="oa" value="1"><button type="button" class="ti-mini osave warm">新增</button></div></div></div>';
    });
    $('#tsBody').html(h); drawLocs();
    var al = []; try { al = JSON.parse(st.int_alerts||'[]')||[]; } catch(e){}
    $('#tsAlertList').html(''); al.forEach(function(a){ addAlertRow(a); });
  });
}
function addAlertRow(a){
  a = a || {f:'da', op:'gt', v:'', msg:''};
  var sel = function(cls, opts, cur){ return '<select class="'+cls+'" style="height:30px;border:1px solid #D8BE93;border-radius:4px;">'+opts.map(function(o){ return '<option value="'+o[0]+'"'+(o[0]===cur?' selected':'')+'>'+o[1]+'</option>'; }).join('')+'</select>'; };
  $('#tsAlertList').append('<div class="ti-alert-row" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-bottom:6px;"><span class="ti-unit">內齒</span>'
    + sel('af',[['da','齒頂徑'],['df','齒底徑']],a.f) + sel('ao',[['gt','大於'],['lt','小於']],a.op)
    + '<input type="number" step="any" min="0" class="av" style="width:90px;height:30px;border:1px solid #D8BE93;border-radius:4px;" value="'+esc(a.v)+'"><span class="ti-unit">mm 時提示</span>'
    + '<input type="text" class="am" maxlength="200" placeholder="提示內容" style="flex:1;min-width:240px;height:30px;border:1px solid #D8BE93;border-radius:4px;padding:0 8px;" value="'+esc(a.msg)+'">'
    + '<button type="button" class="ti-mini aDel" style="color:#DD5138;">刪除</button></div>');
}
$('#tsBody').on('click', '#tsAlertAdd', function(){ addAlertRow(); });
$('#tsBody').on('click', '.aDel', function(){ $(this).closest('.ti-alert-row').remove(); });
function collectAlerts(){
  return JSON.stringify($('#tsAlertList .ti-alert-row').map(function(){ var $r=$(this); return {f:$r.find('.af').val(), op:$r.find('.ao').val(), v:$r.find('.av').val(), msg:$.trim($r.find('.am').val())}; }).get());
}
/* 內齒提示：依設定規則，在齒頂徑／齒底徑下方顯示（只提醒） */
function paintIntAlerts(){
  var rules = []; try { rules = JSON.parse((T.init&&T.init.settings&&T.init.settings.int_alerts)||'[]')||[]; } catch(e){}
  var isInt = $('input[name=tiIo]:checked').val()==='int';
  ['da','df'].forEach(function(k){
    var $r = $('#tiCalcWrap .ti-calc[data-k="'+k+'"]'), c = CALC[k], msgs = [];
    if (isInt && c && c.st!=='standard' && c.v!==null && c.v!==undefined && !isNaN(c.v)) rules.forEach(function(a){
      if (a.f===k && ((a.op==='gt' && c.v>a.v) || (a.op==='lt' && c.v<a.v))) msgs.push(a.msg);
    });
    var $a = $r.find('.ti-ialert'); if (!$a.length) $a = $('<div class="ti-ialert" style="color:#C4442D;font-size:12.5px;margin-top:2px;width:100%;"></div>').appendTo($r.find('.ti-cell'));
    $a.html(msgs.map(function(m){ return '⚠ '+esc(m); }).join('<br>'));
  });
}
$('#tsBody').on('input', '#tsLocKw', drawLocs).on('change', '#tsLocTool', drawLocs);
$('#tsBody').on('change', '.tsLoc', function(){ var id = parseInt(this.value,10); if (this.checked) TS_SEL[id] = 1; else delete TS_SEL[id]; $('#tsLocCnt').text($('#tsLocCnt').text().replace(/已選 \d+ 個/, '已選 '+Object.keys(TS_SEL).length+' 個')); });
$('#tsBody').on('click', '.tsSaveAll', function(){
  tpost('setting_save', {int_alerts:collectAlerts(), starts_max:$('#tsStarts').val(), slots_max:$('#tsSlots').val(), print_review:$('#tsReview').prop('checked')?1:0,
      sub_hob:$('#tsSubHob').val(), sub_shaper:$('#tsSubShaper').val(), dup_mode:$('input[name=tsDup]:checked').val(), stock_locs:Object.keys(TS_SEL).join(',')},
    function(){ alert('已儲存'); tget('init', {}, function(r){ T.init = r; }); });
});
$('#tsBody').on('click', '.osave', function(){
  var $r = $(this).closest('.ti-opt-row'), $a = $r.find('.oa'), act = $a.is(':checkbox') ? ($a.prop('checked')?1:0) : 1;
  tpost('opt_save', {opt_id:$r.data('id'), kind:$r.data('kind'), name:$r.find('.on').val(), is_active:act}, function(){ renderSettings(); tget('init', {}, function(r){ T.init = r; }); });
});
$('#tsBody').on('click', '.odel', function(){
  var $r = $(this).closest('.ti-opt-row'); if (!confirm('確定刪除「'+$r.find('.on').val()+'」？')) return;
  tpost('opt_delete', {opt_id:$r.data('id')}, function(){ renderSettings(); tget('init', {}, function(r){ T.init = r; }); });
});

/* ───────── 列印：一家廠商一頁；多家時可「全部列印」或勾選要印的 ───────── */
var TP = {id:0, vendors:[]};
function startPrint(id){
  var w = window.open('', '_blank');   // 一定要在使用者點擊當下開窗，等資料回來才開會被彈出視窗封鎖擋掉
  if (!w) { alert('請允許彈出視窗'); return; }
  w.document.write('<p style="font:14px sans-serif;padding:20px;">準備列印…</p>');
  $.getJSON(TAPI, {action:'get', id:id}, function(res){
    if (!res.success) { w.close(); alert(res.message||'取得資料失敗'); return; }
    var vs = res.inq.vendors;
    if (vs.length <= 1) { doPrint(id, [], w); return; }
    w.close(); TP = {id:id, vendors:vs, mode:'print'}; tpModeTexts('print');
    $('#tpInfo').html('詢價單 <b>'+esc(res.inq.inq_no)+'</b>　'+esc(res.inq.part_no)+'　共 '+vs.length+' 家廠商，請選擇要列印的廠商：');
    $('#tpList').html(vs.map(function(v){
      return '<label class="ti-ck" style="display:flex;padding:4px 0;"><input type="checkbox" class="tpck" value="'+v.vid+'"'+(v.is_void?'':' checked')+'> '+esc(v.vendor_id_no)+' '+esc(v.vendor_name)+(v.is_void?'（不採用）':'')+'</label>';
    }).join(''));
    openMask('tpMask'); tpSync();
  }).fail(function(){ w.close(); alert('連線失敗'); });
}
$('#tpAll').on('click', function(){ $('#tpList .tpck').prop('checked', true); tpSync(); });
$('#tpNone').on('click', function(){ $('#tpList .tpck').prop('checked', false); tpSync(); });
/* 全部勾選＝只留「全部」；有取消任何一家＝只留「勾選的」（一個都沒勾時按鈕停用） */
function tpSync(){ var n = $('#tpList .tpck').length, c = $('#tpList .tpck:checked').length, all = n>0 && c===n;
  $('#tpPrintAll').toggle(all); $('#tpPrintSel').toggle(!all).prop('disabled', c===0); }
$('#tpList').on('change', '.tpck', tpSync);
function tpModeTexts(mode){
  var pdf = mode==='pdf';
  $('#tpTitle').text(pdf ? '轉存 PDF（刀具詢價單）' : '列印刀具詢價單');
  $('#tpPrintAll').text(pdf ? '全部轉存' : '全部列印'); $('#tpPrintSel').text(pdf ? '轉存勾選的' : '列印勾選的');
  $('#tpHint').html(pdf ? '每家廠商存成<b>一個 PDF 檔</b>，檔名＝廠商名稱_工件編號（檔名不能用的字元會自動略過）。<br><b style="color:#C4442D;">選存放位置時：不能直接選「桌面」「下載」「文件」等系統資料夾，請先在裡面新增一個子資料夾，再選那個子資料夾。</b>「全部轉存」不含已標記不採用的廠商。'
                        : '每家廠商各印一頁（頁首帶該廠商的聯絡人、電話、傳真）。「全部列印」不含已標記不採用的廠商。');
}
function tpPick(all){
  var ids;
  if (all) { ids = TP.vendors.filter(function(v){ return !v.is_void; }).map(function(v){ return v.vid; }); if (!ids.length) ids = TP.vendors.map(function(v){ return v.vid; }); }
  else { ids = $('#tpList .tpck:checked').map(function(){ return parseInt(this.value,10); }).get(); if (!ids.length) { alert('請至少勾選一家廠商'); return; } }
  if (TP.mode === 'pdf') { closeMask('tpMask'); exportPdfs(TP.id, ids); return; }   // 轉存 PDF 不開新視窗；選資料夾要在使用者點擊當下呼叫
  var w = window.open('', '_blank'); if (!w) { alert('請允許彈出視窗'); return; }
  closeMask('tpMask'); doPrint(TP.id, ids, w);
}
$('#tpPrintAll').on('click', function(){ tpPick(true); });
$('#tpPrintSel').on('click', function(){ tpPick(false); });

/* ───────── 轉存 PDF：一家廠商一個檔，檔名＝廠商名稱_工件編號 ───────── */
function startPdf(id){
  $.getJSON(TAPI, {action:'get', id:id}, function(res){
    if (!res.success) { alert(res.message||'取得資料失敗'); return; }
    var vs = res.inq.vendors;
    if (vs.length <= 1) { exportPdfs(id, []); return; }
    TP = {id:id, vendors:vs, mode:'pdf'}; tpModeTexts('pdf');
    $('#tpInfo').html('詢價單 <b>'+esc(res.inq.inq_no)+'</b>　'+esc(res.inq.part_no)+'　共 '+vs.length+' 家廠商，請選擇要轉存的廠商：');
    $('#tpList').html(vs.map(function(v){
      return '<label class="ti-ck" style="display:flex;padding:4px 0;"><input type="checkbox" class="tpck" value="'+v.vid+'"'+(v.is_void?'':' checked')+'> '+esc(v.vendor_id_no)+' '+esc(v.vendor_name)+(v.is_void?'（不採用）':'')+'</label>';
    }).join(''));
    openMask('tpMask'); tpSync();
  }).fail(function(){ alert('連線失敗'); });
}
function tpSafe(x){   // 檔名不能用的字元（\ / : * ? " < > | 與控制字元、零寬字元）一律略過
  return String(x==null?'':x).replace(/[\\\/:*?"<>|\x00-\x1f]/g, '').replace(/[\u200b-\u200f\u2028\u2029\ufeff]/g, '').replace(/\s+/g, ' ').trim().replace(/^\.+|\.+$/g, '').trim();
}
function tpFileName(vendor, part, used){
  var a = tpSafe(vendor), b = tpSafe(part), n = (a && b) ? a+'_'+b : (a || b || '刀具詢價單');
  if (/^(con|prn|aux|nul|com[1-9]|lpt[1-9])$/i.test(n)) n += '_';      // Windows 保留名稱
  if (n.length > 120) n = n.slice(0, 120).trim();
  var name = n+'.pdf', i = 2; while (used[name]) { name = n+'('+i+').pdf'; i++; }
  used[name] = 1; return name;
}
function tpBusy(msg){
  var $b = $('#tpBusy'); if (!msg) { $b.remove(); return; }
  if (!$b.length) $b = $('<div id="tpBusy" style="position:fixed;left:50%;bottom:30px;transform:translateX(-50%);z-index:10000;background:#5b3a1e;color:#fff;border-radius:6px;padding:10px 20px;font-size:14px;box-shadow:0 4px 14px rgba(0,0,0,.3);"></div>').appendTo('body');
  $b.text(msg);
}
function tpSaveBlob(dir, name, blob){
  if (dir) return dir.getFileHandle(name, {create:true}).then(function(h){ return h.createWritable(); }).then(function(w){ return w.write(blob).then(function(){ return w.close(); }); })
    .catch(function(){ return tpSaveBlob(null, name, blob); });   // 資料夾寫不進去（權限被拒等）就退回一般下載，不讓檔案白做
  var a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = name; document.body.appendChild(a); a.click();
  setTimeout(function(){ URL.revokeObjectURL(a.href); a.remove(); }, 2000);
  return new Promise(function(r){ setTimeout(r, 600); });   // 連續下載之間留一點間隔，瀏覽器才不會擋掉後面的檔案
}
function exportPdfs(id, vids){
  // 挑資料夾時 Chrome 不接受「下載」「桌面」等系統資料夾本身，請在其底下新增一個子資料夾再選
  // 網頁要「讓使用者挑資料夾」只有在 HTTPS／localhost 才有這個功能；一般 http 內網網址瀏覽器不開放，改走一般下載
  var canPick = !!(window.showDirectoryPicker && window.isSecureContext);
  var dirP = canPick ? window.showDirectoryPicker({mode:'readwrite', id:'tiqpdf'}).catch(function(e){ return (e && e.name==='AbortError') ? 'cancel' : null; }) : Promise.resolve(null);
  tpBusy(canPick ? '請選擇存放 PDF 的資料夾：不能直接選「桌面」「下載」「文件」，請先在裡面新增一個子資料夾（例如「刀具詢價PDF」），再選那個子資料夾' : '準備中…');
  dirP.then(function(dir){
    if (dir === 'cancel') {   // 沒選資料夾（或選到被瀏覽器拒絕的系統資料夾而取消）：問要不要改用一般下載，不直接中斷
      if (!confirm('沒有選到可用的資料夾。' + String.fromCharCode(10,10) + '原因：瀏覽器不允許直接選「桌面」「下載」「文件」等系統資料夾，需要選一個您自己新增的資料夾（例如在文件裡新增「刀具詢價PDF」）。' + String.fromCharCode(10,10) + '要改用瀏覽器一般下載（存到下載資料夾）嗎？按「取消」可重新操作。')) { tpBusy(''); return; }
      dir = null;
    }
    $.getJSON(TAPI, {action:'print_data', id:id, vids:vids.join(',')}).done(function(res){
      if (!res.success) { tpBusy(''); alert(res.message||'取得列印資料失敗'); return; }
      var vs = res.vendors.length ? res.vendors : [null], used = {}, saved = [], failed = [], i = 0;
      var css = tpBaseCss() + tpFooterCss(res.as_no, false);
      (function next(){
        if (i >= vs.length) {
          tpBusy('');
          if (saved.length) tpost('print_log', {id:id, vids:vids.join(','), kind:'pdf'});
          alert((saved.length ? '已轉存 '+saved.length+' 個 PDF：\n・'+saved.join('\n・') : '沒有成功轉存任何檔案')
            + (saved.length && !dir ? '\n\n（目前網址不是 HTTPS，瀏覽器不開放網頁直接選資料夾，檔案已存到瀏覽器的下載位置。若要每次自己選存放位置，請到瀏覽器設定開啟「下載前詢問儲存位置」。）' : '')
            + (failed.length ? '\n\n失敗：\n・'+failed.join('\n・') : ''));
          return;
        }
        var v = vs[i++]; tpBusy('正在產生 PDF '+i+' / '+vs.length+'…');
        var name = tpFileName(v ? v.vendor_name : '', res.inq.part_no, used);
        fetch(TAPI, {method:'POST', credentials:'same-origin', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:$.param({action:'pdf_render', csrf:CSRF, html:tpPage(res, v), css:css})})
          .then(function(r){
            if ((r.headers.get('Content-Type')||'').indexOf('application/pdf') < 0) return r.json().then(function(j){ throw new Error(j.message || '轉 PDF 失敗'); });
            return r.blob();
          })
          .then(function(blob){ return tpSaveBlob(dir, name, blob); })
          .then(function(){ saved.push(name); }, function(e){ failed.push((v ? v.vendor_name : '')+'：'+(e && e.message || e)); })
          .then(next);
      })();
    }).fail(function(){ tpBusy(''); alert('連線失敗'); });
  });
}
function doPrint(id, vids, w){
  $.getJSON(TAPI, {action:'print_data', id:id, vids:vids.join(',')}, function(res){
    if (!res.success) { w.close(); alert(res.message||'取得列印資料失敗'); return; }
    var vs = res.vendors.length ? res.vendors : [null];
    var html = vs.map(function(v){ return tpPage(res, v); }).join('');
    tpWrite(w, '刀具詢價單 '+res.inq.inq_no, html, res.as_no, vs.length>1);
    tpost('print_log', {id:id, vids:vids.join(',')});
  }).fail(function(){ w.close(); alert('連線失敗'); });
}
function tpCalc(sp, k, two){
  var c = sp[k]; if (!c) return '';
  if (c.st==='standard') return '標準';
  var a = nz(c.v), b = nz(c.v2);
  if (!two) return a===''?'':String(a);
  return (a===''?'':a) + (b!==''?' ／ '+b:'');
}
function tpMm(v){ return (v===null||v===undefined||v==='') ? '' : esc(v)+' mm'; }
function tpPage(res, v){
  var i = res.inq, c = res.company, sp = i.spec||{}, tl = i.tool||{}, spc = i.special||{}, prof = T.init.profiles;
  var stamp = (window.EGStamp && EGStamp.stamp) ? EGStamp.stamp(i.created_by_name, egFmtDate(i.inq_date), false, null) : esc(i.created_by_name);
  var pair = function(l1,v1,l2,v2){ return '<tr><td class="lb">'+l1+'</td><td>'+(v1===undefined||v1===null?'':v1)+'</td><td class="lb">'+l2+'</td><td>'+(v2===undefined||v2===null?'':v2)+'</td></tr>'; };
  var full = function(l,val,h){ return '<tr><td class="lb">'+l+'</td><td colspan="3"'+(h?' style="height:'+h+'px;vertical-align:top;white-space:pre-wrap;"':'')+'>'+(val||'')+'</td></tr>'; };
  var hd = (sp.helix_deg!==undefined && sp.helix_deg!==null && sp.helix_deg!=='') ? parseFloat(sp.helix_deg) : 0;   // 未填顯示 0
  var hx = esc(hd)+'°'+(hd>0 && sp.helix_dir ? ' '+esc(sp.helix_dir) : '');
  var meas = sp.meas || (i.gear_io==='int'?'pin':'wk');
  var h = '<div class="tp-sheet"><div class="co">'+esc(c.customer_full)+'</div>'
    + '<div class="addr">'+esc(c.customer_address)+'　電話：'+esc(c.customer_tel)+'　傳真：'+esc(c.customer_fax)+'</div>'
    + '<div class="tt">刀　具　詢　價　單</div>'
    + '<table class="tp"><tr><td class="lb">廠商名稱：</td><td>'+esc(v?v.vendor_name:'')+'</td><td class="lb">詢價日期：</td><td>'+esc(egFmtDate(i.inq_date))+'</td></tr>'
    + '<tr><td class="lb">聯絡人員：</td><td>'+esc(v?v.contact:'')+'</td><td class="lb">單　　號：</td><td>'+esc(i.inq_no)+'</td></tr>'
    + '<tr><td class="lb">聯絡電話：</td><td>'+esc(v?v.tel:'')+'</td><td class="lb">詢價人員：</td><td>'+esc(i.created_by_name)+'</td></tr>'
    + '<tr><td class="lb">傳真號碼：</td><td>'+esc(v?v.fax:'')+'</td><td class="lb">需求支數：</td><td>'+(i.qty?esc(i.qty)+' 支':'')+'</td></tr></table>'
    // 工件規格（客戶名稱不印在給廠商的詢價單上，只印工件編號）
    + '<div class="sec">工件規格　Workpiece</div><table class="tp">'
    + full('工件編號<br>Workpiece No.', esc(i.part_no))
    + pair('外齒／內齒<br>External / Internal', i.gear_io==='int'?'內齒 Internal':'外齒 External', '模數<br>Module', sp.module_val?esc(sp.module_type+' '+sp.module_val+(sp.module_val2?'/'+sp.module_val2:'')):'')
    + pair('壓力角<br>Pressure angle', sp.pa?esc(sp.pa)+'°':'', '齒數<br>No. of teeth', esc(nz(sp.teeth)))
    + pair('螺旋角<br>Helix angle', hx, '齒面寬<br>Face width', esc(tpCalc(sp,'fw',false)))
    + pair('齒頂徑<br>Out. Dia.', esc(tpCalc(sp,'da',false)), '齒底徑<br>Root dia.', esc(tpCalc(sp,'df',false)))
    + pair('全齒深<br>D+F', esc(tpCalc(sp,'depth',false)), meas==='pin'?'跨銷值／跨銷徑<br>Over pin value / pin dia.':'跨齒厚／跨齒數<br>Spanned t. thickness / tooth no.', esc(tpCalc(sp, meas==='pin'?'pin':'wk', true)))
    + '</table>';
  // 刀具
  if (i.tool_type) {
    h += '<div class="sec">'+(i.tool_type==='hob'?'滾刀　HOB':(i.tool_type==='dresser'?'鑽石修整輪　Diamond Dresser':'鉋齒刀　Shaper'))+'</div><table class="tp">'
      + (i.tool_type!=='dresser' && tl.profile && prof[tl.profile] ? full('齒型<br>Tooth profile', esc(prof[tl.profile])) : '');   // 六種齒型只印使用者選的那一項
    if (i.tool_type==='shaper') {
      var form = {disk:'盤式 Disk', bell:'鐘式 Bell', shank:'帶柄式 Shank'}[tl.form]||'';
      h += pair('盤式／鐘式／帶柄式<br>Disk / Bell / Shank', form, '外徑 Out. Dia.', tpMm(tl.od))
        + pair('長度 Total length', tpMm(tl.len), '孔徑 Bore Dia.', tpMm(tl.bore))
        + pair('齒數 No. of teeth', esc(nz(tl.teeth)), '精度 Class of accuracy', esc(i.accuracy_name))
        + pair('材質 Material', esc(i.material_name), '鍍層 Coating', esc(i.coating_name));
    } else if (i.tool_type==='dresser') {
      h += pair('外徑 Out. Dia.', tpMm(tl.od), '長度 Total length', tpMm(tl.len))
        + pair('孔徑 Bore Dia.', tpMm(tl.bore), '精度 Class of accuracy', esc(i.accuracy_name))
        + pair('材質 Material', esc(i.material_name), '鍍層 Coating', esc(i.coating_name));
    } else {
      h += pair('外徑 Out. Dia.', tpMm(tl.od), '長度 Total length', tpMm(tl.len))
        + pair('孔徑 Bore Dia.', tpMm(tl.bore), '槽數 No. of teeth', esc(nz(tl.slots)))
        + pair('螺旋角<br>Helical angle on PCD', esc(tl.helix_text||''), '牙口數／左右旋', esc(nz(tl.starts))+' ／ '+({LH:'左旋 LH', RH:'右旋 RH'}[tl.hand]||'無'))
        + pair('精度 Class of accuracy', esc(i.accuracy_name), '材質 Material', esc(i.material_name))
        + pair('鍍層 Coating', esc(i.coating_name), '', '');
    }
    h += '</table>';
  }
  h += '<div class="sec">特殊修整要求　Special modification requirement</div><table class="tp">'
    + pair('倒角量<br>Semi-topping amount', esc(spc.chamfer||''), '放磨量<br>Stock removal', esc(spc.stock||''))
    + full('備註<br>Remark', esc([spc.tool_remark, spc.work_remark, i.remark].filter(function(x){ return !!x; }).join('\n')), 70);
  var atts = (i.attaches||[]).filter(function(a){ return !a.vid; }).map(function(a){ return esc(a.name); });
  if (atts.length) h += full('隨附資料', atts.join('、'));
  var showRev = !!(T.init && T.init.settings && T.init.settings.print_review), cw = showRev ? '33.33%' : '50%';
  h += '</table><table class="sg"><tr><td style="width:'+cw+'"><div class="lb">經辦：</div><div class="sb">'+stamp+'</div></td>'
    + (showRev ? '<td style="width:'+cw+'"><div class="lb">審核：</div></td>' : '')
    + '<td style="width:'+cw+'"><div class="lb">簽收：</div></td></tr></table></div>';
  return h;
}
function tpBaseCss(){
  return printCss()
    + '.tp-sheet{page-break-after:always;}.tp-sheet:last-child{page-break-after:auto;}'
    + '.tp-sheet .tt{margin:6px 0;}.tp-sheet .co{font-size:19px;}'
    + '.sec{font-size:12.5px;font-weight:bold;background:#EFEFEF;border:1px solid #999;border-bottom:none;padding:2px 7px;margin-top:6px;}'
    + 'table.tp{width:100%;border-collapse:collapse;font-size:11.5px;table-layout:fixed;}'
    + 'table.tp td{border:1px solid #999;padding:3px 6px;word-break:break-all;line-height:1.3;}'
    + 'table.tp td.lb{background:#F7F7F7;font-weight:bold;width:21%;}'
    + 'table.tp td.chk{font-size:11px;width:33.33%;}'
    + 'table.sg td{height:62px;}';
}
function tpFooterCss(asNo, multi){   // 頁尾：AS 編號放右下；多頁時左下加頁碼
  var doc = String(asNo||'').replace(/[\'\\]/g, '');
  return multi ? "@page{ @bottom-left{ content:'第 ' counter(page) ' 頁／共 ' counter(pages) ' 頁'; font-size:9pt; color:#333; } @bottom-right{ content:'"+doc+"'; font-size:9pt; color:#333; } }"
               : "@page{ @bottom-right{ content:'"+doc+"'; font-size:9pt; color:#333; } }";
}
function tpWrite(w, title, bodyHtml, asNo, multi){
  var js = 'var st=document.createElement("style");st.textContent='+JSON.stringify(tpFooterCss(asNo, multi))+';document.head.appendChild(st);setTimeout(function(){window.print();},250);';
  w.document.open();
  w.document.write('<!DOCTYPE html><html><head><meta charset="utf-8"><title>'+esc(title)+'</title><style>'+tpBaseCss()+'</style></head><body>'
    + bodyHtml + '<scr'+'ipt>window.onload=function(){'+js+'};</scr'+'ipt></body></html>');
  w.document.close();
}

/* 網址 ?tab=tool 直接開刀具詢價分頁 */
$(function(){ if (/[?&]tab=tool/.test(location.search)) showTab('tool'); });
})();
</script>
<?php return; }
