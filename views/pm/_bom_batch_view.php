<?php
/**
 * 批次檢視（Phase 1：只做顯示，絕不寫入任何資料）
 * ─────────────────────────────────────────────────────────────────────
 * 用途：BOM 拆成多批（batch_label A/B/C…）之後，讓「哪一批走到哪一關、
 *       目前什麼狀態」一眼看得出來。使用者 2026-09-04 交辦。
 *
 * 設計上最重要的三件事（都是為了「絕對不影響現有 18 位使用者」）：
 *   1. 預設全部關閉，開關存在 localStorage＝每個人自己的瀏覽器，
 *      不可能因為我開了而讓別人的畫面改變，也沒有任何後端設定要存。
 *   2. 正式頁 OreadyReply_ForPm_BaseOfTime.php 只有兩處改動：
 *      一行 include，以及 tbody.appendChild(tr) 前的一個 decorateRow() 掛勾
 *      （而且包在 try/catch 裡）。這支檔案就算整個爆掉，原本的列照樣畫得出來。
 *   3. 只處理「真的有 batch_label 的 BOM」。沒拆批的 BOM 一律原封不動，
 *      連一個像素都不會變（使用者指定）。
 *
 * 資料來源：window.bomPSList 的 split_batches / all_split_batches
 *          （製程欄本來就在用這份，不另外查、不新增任何 API）。
 *
 * ⚠ Phase 1 的已知限制：資料庫目前沒有「這批是從哪一批分出來的」父子欄位，
 *   所以流程圖是用「同一個批號跨站相連」畫的。真正的樹狀分流／合併連線
 *   要等 Phase 2 建立父子關聯後才畫得出來，畫面上會標示出來不會騙人。
 */
?>
<style>
/* ── 批次檢視：暖色系為主（ai-rules/10），狀態色沿用使用者指定的圖例 ── */
.eg-bv-legend{display:none;align-items:center;flex-wrap:wrap;gap:10px;padding:5px 9px;margin:0 0 6px;
    background:#FFFDF8;border:1px solid #E0B77A;border-radius:4px;font-size:11px;color:#7A4A12;line-height:1.5;}
.eg-bv-legend.on{display:flex;}
.eg-bv-legend b{font-weight:600;}
.eg-bv-dot{display:inline-block;width:8px;height:8px;border-radius:50%;margin-right:3px;vertical-align:middle;}

/* 狀態色塊：字級小一定要自己寫 line-height，否則會繼承表格列行高把整列撐高 */
.eg-bv-badge{display:inline-block;padding:1px 6px;border-radius:3px;font-size:10px;line-height:15px;
    white-space:nowrap;border:1px solid transparent;font-weight:600;}
.eg-bv-ing {background:#E8F0FE;border-color:#B7CDEB;color:#2E6DA4;}   /* 加工中 */
.eg-bv-qc  {background:#F7E0BD;border-color:#E0B77A;color:#7A4A12;}   /* QC待驗 */
.eg-bv-ok  {background:#EAF3EA;border-color:#CFE3CF;color:#4A7A4A;}   /* 待移轉（本站已驗完） */
.eg-bv-mv  {background:#F1EBE1;border-color:#D8C7AE;color:#7A5A2E;}   /* 已移轉（已走到下一站） */
.eg-bv-ng  {background:#DD5138;border-color:#DD5138;color:#fff;}      /* 判定NG（附加標，不蓋掉狀態） */
.eg-bv-na  {background:#F5F5F5;border-color:#E2E2E2;color:#999;}      /* 待發包 */
.eg-bv-done{opacity:.55;}                                             /* 本站已做完 → 整列淡化 */

/* 發單日欄的「同時進行中」摘要 */
.eg-bv-sum{margin:0 0 4px;padding:3px 5px;background:#FFFDF8;border:1px dashed #E0B77A;border-radius:3px;
    font-size:10px;line-height:1.5;color:#7A4A12;}
.eg-bv-sum-t{font-weight:600;display:block;margin-bottom:1px;}
.eg-bv-sum-i{display:block;white-space:nowrap;}

/* 製程欄的批次列 */
.eg-bv-cell-h{font-size:10.5px;font-weight:600;color:#444;margin-bottom:3px;}
.eg-bv-chip{font-size:9px;font-weight:normal;background:#F7E0BD;color:#7A4A12;border-radius:8px;padding:1px 5px;margin-left:3px;}
.eg-bv-row{display:flex;align-items:center;gap:4px;margin:2px 0;padding:2px 0 2px 5px;
    border-left:2px solid #E0B77A;font-size:10px;line-height:1.4;}
.eg-bv-lbl{font-weight:700;color:#7A4A12;min-width:12px;}
.eg-bv-qty{font-weight:600;color:#333;}
.eg-bv-sub{color:#777;font-size:9px;}

/* 欄標題旁的「此欄有進行中批次」圓點 */
.eg-bv-hdot{display:inline-block;width:7px;height:7px;border-radius:50%;background:#F0A24B;margin-left:4px;vertical-align:middle;}

/* ── 流程圖列 ── */
tr.eg-bv-flow-row > td{background:#FFFDF8 !important;border-top:2px solid #E0B77A !important;padding:7px 10px !important;}
.eg-bv-flow-wrap{overflow-x:auto;}
.eg-bv-flow-t{font-size:11px;font-weight:600;color:#7A4A12;margin-bottom:5px;}
.eg-bv-lane{display:flex;align-items:stretch;margin-bottom:5px;}
.eg-bv-lane-lbl{flex:0 0 34px;display:flex;align-items:center;justify-content:center;font-weight:700;
    font-size:11px;color:#7A4A12;background:#F7E0BD;border:1px solid #E0B77A;border-radius:3px;margin-right:4px;}
.eg-bv-station{flex:0 0 168px;display:flex;align-items:center;}
.eg-bv-node{flex:1;min-width:0;border:1px solid #E0B77A;border-radius:4px;background:#fff;padding:3px 5px;font-size:10px;line-height:1.35;}
.eg-bv-node.na{border-style:dashed;border-color:#E2E2E2;background:transparent;}
/* 已經過此關（待移轉／已移轉）：淺暖底＋較深的暖色框線 */
.eg-bv-node.eg-bv-passed{background:#FBF3E6;border-color:#C9A063;}
/* 目前關卡：另一個淺暖底＋較粗的左框線，一眼看得出「現在在這裡」 */
.eg-bv-node.eg-bv-current{background:#FDF6EC;border-color:#F0A24B;box-shadow:inset 3px 0 0 #F0A24B;}
/* 節點內的備註（廠商下方）*/
.eg-bv-note-ro{font-size:9px;color:#7A4A12;line-height:1.35;margin-top:2px;
    white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.eg-bv-note-raw{font-size:9px;color:#999;line-height:1.35;margin-top:1px;
    white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.eg-bv-note-in{width:100%;box-sizing:border-box;margin-top:2px;padding:1px 3px;font-size:9px;
    line-height:1.35;border:1px solid #E0B77A;border-radius:2px;background:#fff;color:#333;}
.eg-bv-note-in:focus{outline:none;border-color:#F0A24B;}
/* 從發單日欄搬進來的狀態按鈕／檢驗燈號 */
.eg-bv-node-act{display:flex;flex-wrap:wrap;align-items:center;justify-content:flex-end;gap:3px;}
.eg-bv-node-act:empty{display:none;}
.eg-bv-node-act .bv-btnrow{margin-top:2px !important;}
.eg-bv-node-t{font-weight:600;color:#333;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.eg-bv-node-s{color:#777;font-size:9px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.eg-bv-node-r{color:#2a7ae2;font-weight:bold;font-size:9px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.eg-bv-link{flex:0 0 22px;height:1px;background:#C9A063;position:relative;align-self:center;}
.eg-bv-link:after{content:'';position:absolute;right:0;top:-3px;border:3px solid transparent;border-left-color:#C9A063;}
.eg-bv-link.off{background:transparent;}
.eg-bv-link.off:after{display:none;}
.eg-bv-branch{color:#DD5138;font-size:9px;font-weight:600;}
.eg-bv-note{font-size:10px;color:#A8814A;margin-top:3px;}

/* 流程圖開啟時，發單日欄留下的「目前這一關」摘要 */
.eg-bv-cur-line{margin-top:2px;line-height:1.25;}
.eg-bv-cur-t{font-weight:600;font-size:12px;color:#333;}
.eg-bv-cur-s{color:#555;font-size:11px;}
.eg-bv-cur-h{color:#A8814A;font-size:10px;margin-top:2px;}

/* 開關鈕 */
#eg-bv-toggle{margin-left:6px;}
.eg-bv-menu{position:absolute;z-index:12000;background:#fff;border:1px solid #E0B77A;border-radius:4px;
    box-shadow:0 3px 10px rgba(0,0,0,.15);padding:7px 10px;font-size:12px;min-width:210px;}
.eg-bv-menu label{display:block;font-weight:normal;margin:0 0 5px;cursor:pointer;color:#333;}
.eg-bv-menu label:last-of-type{margin-bottom:0;}
.eg-bv-menu input{margin-right:5px;}
.eg-bv-menu hr{margin:7px 0;border-top:1px solid #eee;}
.eg-bv-menu .eg-bv-hint{font-size:10.5px;color:#A8814A;line-height:1.5;}
/* BOM篩選標示下拉（批次檢視右側） */
/* 外觀與篩選列的「全部狀態」下拉完全相同（同 class: form-control input-sm，不另外調尺寸） */
#eg-bv-tagwrap{display:inline-block;vertical-align:middle;}
#eg-bv-tagwrap select{max-width:220px;}
/* 篩選中提示：固定在畫面右下角、半透明（不擋內容，滑過變清楚，點一下取消篩選） */
#eg-bv-tagbadge{display:none;position:fixed;right:18px;bottom:18px;z-index:11000;padding:8px 16px;border-radius:20px;
    background:rgba(240,162,75,.72);color:#5B3A12;border:1px solid rgba(221,81,56,.6);
    font-size:16px;font-weight:700;line-height:1.3;cursor:pointer;box-shadow:0 2px 8px rgba(0,0,0,.18);}
#eg-bv-tagbadge:hover{background:rgba(240,162,75,.95);}
#eg-bv-tagbadge.on{display:block;}
/* ── 緊湊製程模式＋關卡流向圖抽屜 ── */
td.eg-cp-td{vertical-align:top;}
.eg-cp-wrap{line-height:1.25;}
.eg-cp-pill{display:inline-flex;align-items:center;flex-wrap:wrap;gap:3px;max-width:100%;box-sizing:border-box;padding:2px 7px;border-radius:12px;border:1px solid #E0B77A;
    background:#FDF6EC;font-size:10.5px;line-height:16px;cursor:pointer;color:#4a3320;}
.eg-cp-pill:hover{box-shadow:0 0 0 2px rgba(240,162,75,.45);}
.eg-cp-pill.live{background:#FDF6EC;border-color:#F0A24B;border-width:2px;}
.eg-cp-pill.wait{background:#FBF3E6;border-color:#C9A063;}
.eg-cp-pill.done{background:#EAF3EA;border-color:#4A7A4A;}
.eg-cp-pill.ng{background:#FDECEA;border-color:#DD5138;border-width:2px;}
.eg-cp-pill.na{background:transparent;border:1px dashed #BDBDBD;color:#999;font-size:10px;padding:0 6px;cursor:default;}
.eg-cp-nm{font-weight:700;}
.eg-cp-q{font-weight:600;color:#333;}
.eg-cp-ch{background:#F7E0BD;color:#7A4A12;border-radius:8px;padding:0 5px;font-size:9px;line-height:14px;}
.eg-cp-ch.bad{background:#DD5138;color:#fff;font-weight:700;}
.eg-cp-tg{display:block;font-size:10px;color:#A8814A;margin:1px 0 0 4px;}
.eg-cp-detail{margin-top:3px;padding-top:3px;border-top:1px dotted #E0B77A;}
.eg-cp-fold{border:1px solid #4A7A4A;background:#EAF3EA;color:#2f5f2f;border-radius:12px;font-size:11px;font-weight:700;line-height:18px;padding:1px 10px;cursor:pointer;white-space:nowrap;}
.eg-cp-fold.open{display:block;margin:0 0 3px;font-weight:600;}
#eg-cp-drawer{position:fixed;top:0;right:0;height:100%;width:760px;max-width:96vw;background:#fff;z-index:10650;box-shadow:-4px 0 18px rgba(0,0,0,.22);
    transform:translateX(105%);transition:transform .22s ease;display:flex;flex-direction:column;font-size:13px;color:#4a3320;}
#eg-cp-drawer.open{transform:translateX(0);}
.eg-cp-dh{padding:10px 14px;border-bottom:1px solid #E0B77A;background:#F7E0BD;display:flex;justify-content:space-between;align-items:center;}
.eg-cp-dt{padding:8px 14px;border-bottom:1px solid #EEE0CC;background:#FDF3E3;display:flex;flex-wrap:wrap;gap:8px 18px;}
.eg-cp-seg{display:inline-flex;align-items:center;gap:0;}
.eg-cp-seg b{margin-right:6px;font-size:12px;color:#7A4A12;}
.eg-cp-seg button{border:1px solid #E0B77A;background:#fff;color:#7A4A12;font-size:12px;padding:2px 10px;cursor:pointer;line-height:20px;}
.eg-cp-seg button:first-of-type{border-radius:4px 0 0 4px;}
.eg-cp-seg button:last-of-type{border-radius:0 4px 4px 0;border-left:none;}
.eg-cp-seg button.on{background:#F0A24B;color:#fff;border-color:#F0A24B;font-weight:700;}
.eg-cp-db{flex:1;overflow:auto;padding:12px 14px 30px;}
.eg-cp-svgw{overflow-x:auto;border:1px solid #EEE0CC;border-radius:6px;background:#FFFDF8;padding:4px 0;}
.eg-cp-hint{font-size:11px;color:#A8814A;margin:6px 0 10px;}
.eg-cp-tb{width:100%;border-collapse:collapse;font-size:12px;margin-top:6px;}
.eg-cp-tb th{background:#FDF3E3;color:#7A4A12;text-align:left;padding:5px 8px;border-bottom:1px solid #E0B77A;}
.eg-cp-tb td{padding:5px 8px;border-bottom:1px solid #F3E9D8;}
.eg-cp-ok{display:inline-block;border-radius:10px;padding:0 8px;background:#EAF3EA;color:#2f5f2f;font-size:11px;line-height:18px;}
.eg-cp-ok.bad{background:#FDECEA;color:#B8431F;}
.eg-cp-ok.mute{background:#F5F5F5;color:#999;}
.eg-cp-strip{display:flex;flex-wrap:wrap;gap:4px 5px;align-items:center;}
.eg-cp-pill{display:inline-flex;flex-wrap:nowrap;align-items:center;gap:4px;white-space:nowrap;padding:1px 8px;line-height:18px;}
.eg-cp-pill .price-history-trigger{margin:0 !important;line-height:18px !important;}
.eg-cp-s{font-size:10px;color:#7A4A12;}
.eg-cp-pill.live .eg-cp-s{color:#B35A00;font-weight:700;}
.eg-cp-tg{display:inline;margin:0 0 0 2px;font-size:11px;color:#A8814A;padding:0 2px;}
.eg-cp-dets{margin-top:4px;}
.eg-cp-dcard{display:inline-block;vertical-align:top;margin:2px 6px 2px 0;padding:4px 8px;border:1px solid #E0B77A;border-radius:6px;background:#FFFDF8;font-size:11px;max-width:260px;}
.eg-cp-dh2{font-weight:700;color:#7A4A12;margin-bottom:2px;}
.eg-cp-fold{white-space:nowrap;}
.eg-cp-strip{gap:4px 3px;}
.eg-cp-ar{color:#C9A063;font-weight:700;font-size:16px;line-height:18px;}
.eg-cp-dets{max-width:560px;}
body.eg-cp-on .x_title .title{flex-wrap:wrap;row-gap:4px;}
body.eg-cp-on .x_title h2{max-width:100%;}
.eg-cp-dcard{display:block;width:360px;max-width:100%;box-sizing:border-box;margin:4px 0;padding:6px 9px;border:1px solid #E0B77A;border-radius:7px;background:#FFFDF8;font-size:11.5px;line-height:1.45;text-align:left;}
.eg-cp-dh2{display:flex;align-items:center;gap:6px;margin-bottom:4px;}
.eg-cp-dh2 b{font-size:13px;color:#4a3320;}
.eg-cp-st{border-radius:9px;padding:0 8px;font-size:10.5px;line-height:17px;background:#F7E0BD;color:#7A4A12;border:1px solid #E0B77A;}
.eg-cp-st.done{background:#EAF3EA;color:#2f5f2f;border-color:#4A7A4A;}
.eg-cp-st.live,.eg-cp-st.part{background:#FDF6EC;color:#B35A00;border-color:#F0A24B;font-weight:700;}
.eg-cp-st.na{background:#F5F5F5;color:#999;border-color:#ccc;}
.eg-cp-qt{margin-left:auto;border:1px solid #C0561F;background:#fff;color:#C0561F;border-radius:4px;font-size:11px;padding:0 8px;line-height:20px;cursor:pointer;}
.eg-cp-qt:hover{background:#C0561F;color:#fff;}
.eg-cp-bar{height:7px;background:#F1E6D2;border-radius:4px;overflow:hidden;}
.eg-cp-bar i{display:block;height:100%;background:#F0A24B;}
.eg-cp-sum{margin:3px 0 4px;color:#555;}
.eg-cp-dt2{width:100%;border-collapse:collapse;font-size:11px;}
.eg-cp-dt2 th{background:#FDF3E3;color:#7A4A12;text-align:left;padding:2px 5px;font-weight:600;}
.eg-cp-dt2 td{padding:2px 5px;border-top:1px solid #F3E9D8;}
.eg-cp-orig{margin-top:5px;font-size:11px;color:#A8814A;}
.eg-cp-orig summary{cursor:pointer;}
.eg-cp-orig-b{margin-top:3px;padding:4px 6px;border:1px dotted #E0B77A;border-radius:4px;background:#fff;color:#333;}
@media print{#eg-cp-drawer{display:none !important;}}
@media print{.eg-bv-legend,#eg-bv-toggle,#eg-bv-tagwrap,#eg-bv-tagbadge{display:none !important;}}
</style>
<script>
/* 批次檢視：全部程式碼在這個 IIFE 內，對外只暴露 window.EGBatchView */
(function () {
    'use strict';

    var LS_KEY = 'eg_bom_batch_view_v1';

    // 快取：decorateRow 是「每一列每一次重繪」都會呼叫的，而本頁每 5 秒自動更新一次；
    // 每列都去讀一次 localStorage 是不必要的固定成本，故快取起來、寫入時才失效。
    var _pref = null;
    // 公司預設（管理員設定）：none / lane / flow / both。
    // 個人「沒自己動過開關」時套用它；動過的人以自己的選擇為準（使用者拍板）。
    function companyDefault() { return 'none'; }   // 泳道／流程圖已移除，公司預設一律視為「都不開啟」
    function defaultPref() {
        var d = companyDefault();
        return { compact: false, _from: 'company' };
    }
    function readPref() {
        if (_pref) return _pref;
        var raw = null;
        try { raw = localStorage.getItem(LS_KEY); } catch (e) { raw = null; }  // 私密視窗會丟例外
        if (raw === null || raw === '') { _pref = defaultPref(); return _pref; }
        try { _pref = JSON.parse(raw) || defaultPref(); }
        catch (e) { _pref = defaultPref(); }
        return _pref;
    }
    function writePref(p) {
        _pref = p || {};
        delete _pref._from;   // 一旦自己動過就不再是「跟著公司預設」
        try { localStorage.setItem(LS_KEY, JSON.stringify(_pref)); } catch (e) {}
    }
    function usingCompanyDefault() { return readPref()._from === 'company'; }
    function resetToCompanyDefault() {
        try { localStorage.removeItem(LS_KEY); } catch (e) {}
        _pref = null;
    }
    function on(k) { if (k !== 'compact') return false; return !!readPref()[k]; }   // 「流程圖」功能已取消（2026-12-17 使用者指示），舊設定一律視為關閉
    function anyOn() { return !!readPref().compact; }

    function esc(s) {
        if (s === null || s === undefined) return '';
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;')
                        .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    /* ── 一個批次的狀態判定（唯一實作，泳道與流程圖共用）──
       ⚠ 狀態文字一律比照「發單日」欄目前顯示的說法，兩邊不可以各講各的
       （使用者 2026-09-07 回報：泳道寫「已結」「OK」，發單日同一批寫「已移轉」「待移轉」）。
       欄位語意見資料字典：N=待發包 P=待移轉 Q=QC待驗 ing=加工中 E=已移轉。
       另兩條規則同樣照抄發單日欄：
         ① qc_completed=1 但狀態還停在 Q → 一律視為 P（待移轉）
         ② QC 判定 NG 不是一種「狀態」，狀態照原本顯示，NG 另外加一個紅標
            （舊版直接用 NG 蓋掉狀態，看不出那批到底走到哪裡） */
    function statusOf(b) {
        var st  = String(b.processing_state || '');
        var eff = (st === 'Q' && b.qc_completed == 1) ? 'P' : st;
        var r;
        if (eff === 'ing')                              r = { k: 'ing',  t: '加工中', cls: 'eg-bv-ing' };
        else if (eff === 'Q')                           r = { k: 'qc',   t: 'QC待驗', cls: 'eg-bv-qc'  };
        else if (eff === 'P')                           r = { k: 'wait', t: '待移轉', cls: 'eg-bv-ok'  };
        else if (eff === 'E' || eff === '1' || eff === 1) r = { k: 'done', t: '已移轉', cls: 'eg-bv-mv' };
        else if (eff === 'N')                           r = { k: 'na',   t: '待發包', cls: 'eg-bv-na'  };
        else                                            r = { k: 'na',   t: eff || '—', cls: 'eg-bv-na' };
        r.ng   = (String(b.QC_check || '') === 'ng');   // 判定 NG（額外紅標，不蓋掉狀態）
        r.dim  = (r.k === 'done' || r.k === 'wait');    // 這一站已經做完 → 整列淡化
        return r;
    }
    // 「進行中」＝加工中／QC待驗，或判定 NG（NG 要跳出來讓人看到）
    function isLive(s) { return s.k === 'ing' || s.k === 'qc' || !!s.ng; }
    // 狀態標籤（含 NG 紅標）的 HTML，泳道與流程圖共用
    function badgeHtml(s) {
        return '<span class="eg-bv-badge ' + s.cls + '">' + esc(s.t) + '</span>'
             + (s.ng ? '<span class="eg-bv-badge eg-bv-ng" style="margin-left:3px;">NG</span>' : '');
    }

    /* ── 取這支 BOM 的逐站批次結構 ──
       來源就是製程欄本來在用的 window.bomPSList，不另外查資料 */
    function stationsOf(bom) {
        var key = String(bom || '').trim();
        if (!key) return [];
        var list = (window.bomPSList || []).filter(function (p) {
            return p && p.bom && String(p.bom).trim() === key;
        });
        list.sort(function (a, b) { return (parseInt(a.bom_sn, 10) || 0) - (parseInt(b.bom_sn, 10) || 0); });
        return list.map(function (p) {
            var bs = (p.split_batches && p.split_batches.length > 1) ? p.split_batches
                   : (p.all_split_batches && p.all_split_batches.length > 1) ? p.all_split_batches
                   : null;
            return {
                bom_sn: p.bom_sn,
                name: p.ProcessName || '',
                p: p,         // 緊湊模式／流向圖要讀狀態與數量
                batches: bs   // null＝這一站沒有拆批
            };
        });
    }
    function hasSplit(sts) {
        for (var i = 0; i < sts.length; i++) if (sts[i].batches) return true;
        return false;
    }

    function fmtDate(d) {
        if (!d) return '';
        var m = String(d).match(/^(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})/);
        return m ? (parseInt(m[2], 10) + '/' + parseInt(m[3], 10)) : String(d);
    }

    /* ── 緊湊製程模式：上方「1 2 3 … N」的製程編號表頭合併成一格（每列的膠囊整排橫跨所有製程欄，編號已無意義）── */
    function syncCpHeader() {
        if (document.body) document.body.classList.toggle('eg-cp-on', on('compact'));   // 緊湊模式時頁首工具列允許換行，避免整頁出現左右拉桿
        var tbl = document.getElementById('table-DOWN');
        var hrow = tbl && tbl.querySelector('thead tr');
        if (!hrow) return;
        var proc = [].filter.call(hrow.children, function (th) {
            return /^\d+$/.test(String(th.getAttribute('data-eg-cp-o') != null ? th.getAttribute('data-eg-cp-o') : th.textContent).trim());
        });
        if (!proc.length) return;
        if (on('compact')) {
            proc.forEach(function (th, i) {
                if (th.getAttribute('data-eg-cp-o') == null) th.setAttribute('data-eg-cp-o', String(th.textContent).trim());
                if (i === 0) { th.colSpan = proc.length; th.textContent = '製程狀況（點膠囊看流向圖）'; th.style.display = ''; th.style.textAlign = 'left'; th.style.width = 'auto'; }
                else th.style.display = 'none';
            });
        } else {
            proc.forEach(function (th) {
                var o = th.getAttribute('data-eg-cp-o');
                if (o == null) return;
                th.textContent = ' ' + o; th.colSpan = 1; th.style.display = ''; th.style.textAlign = ''; th.style.width = '5px';
                th.removeAttribute('data-eg-cp-o');
            });
        }
    }

    /* ── 表格每次重繪後都要同步圖例與欄標題圓點 ──
       清單有很多條重繪路徑（篩選、換頁、排序、5 秒自動更新），
       只在按開關時更新會出現「換頁後圓點不見了」。用 MutationObserver
       盯 tbody，任何一條路徑重繪都涵蓋得到，且只在真的重畫時才跑。 */
    var _syncTimer = null;
    function scheduleSync() {
        if (_syncTimer) clearTimeout(_syncTimer);
        _syncTimer = setTimeout(function () {
            _syncTimer = null;
            try { syncCpHeader(); } catch (e) {}
        }, 80);
    }
    function watchTable() {
        var tbl = document.getElementById('table-DOWN');
        var body = tbl && tbl.querySelector('tbody');
        if (!body || body.__egBvWatched) return;
        body.__egBvWatched = true;
        try {
            new MutationObserver(scheduleSync).observe(body, { childList: true });
        } catch (e) { /* 舊瀏覽器沒有 MutationObserver 就算了，不影響其他功能 */ }
        scheduleSync();
    }

    /* ══ 緊湊製程模式＋關卡級流向圖抽屜（2026-12-17 使用者交辦；與泳道／流程圖並存，預設關閉）══
       原則：只「重新排版」主列表的製程欄，原本每一格的內容（單價標籤、快速移轉按鈕、批次按鈕…）
       一律原封不動「搬」進膠囊下方的明細區，不重畫、不複製，所以權限判斷與事件都還在。 */
    var _cpDone = {};     // 展開過的「已完工群組」：bom|起始sn → true（5 秒自動更新重繪後仍維持展開）
    var _cpDetail = {};   // 展開明細的關卡：bom|sn → true
    function obOf(p) { return p && p.bom_ing_fid ? (window.obBatchMap || {})[String(p.bom_ing_fid)] : null; }
    function num(v) { v = parseFloat(v); return isNaN(v) ? 0 : v; }
    function qtyTxt(v) { v = Math.round(num(v) * 1000) / 1000; return String(v); }
    // 一關的「數量是否真的做完」：狀態是已移轉還不夠，還要這一關的量都發出去了、也都回來了
    //（使用者回報：熱處理還有 299 件沒發，卻被收進「已完 4 關」）
    function qtyComplete(s) {
        var m = obOf(s.p);
        if (!m) return true;                                    // 沒有分批回廠資料時，只能信狀態
        if (num(m.unsent) > 1e-9) return false;                 // 還有沒發出去的
        if (num(m.outside) > 1e-9) return false;                // 還有在廠商那邊沒回來的
        return true;
    }
    function stationState(s) {
        var list = s.batches ? s.batches.map(statusOf) : [statusOf(s.p || {})];
        var allDone = list.length > 0, anyLive = false, anyWait = false, anyNg = false, anyAct = false;
        list.forEach(function (x) {
            if (x.k !== 'done') allDone = false;
            if (isLive(x)) anyLive = true;
            if (x.k === 'wait') anyWait = true;
            if (x.ng) anyNg = true;
            if (x.k !== 'na') anyAct = true;
        });
        var k = allDone ? 'done' : (anyLive ? 'live' : (anyWait ? 'wait' : (anyAct ? 'live' : 'na')));
        var t = k === 'done' ? '已移轉' : k === 'wait' ? '待移轉' : k === 'na' ? '待發包' : (list.filter(function (x) { return x.k === 'qc'; }).length && !list.filter(function (x) { return x.k === 'ing'; }).length ? 'QC待驗' : '加工中');
        if (k === 'done' && !qtyComplete(s)) { k = 'part'; t = '部分完成'; }
        return { k: k, t: t, ng: anyNg };
    }
    // 關卡數量：總量／已回廠／報廢／批數（優先用分批回廠彙總，沒有就用製程列本身的 sqty）
    function stationQty(s) {
        var m = obOf(s.p);
        var sum = 0;
        if (s.batches) s.batches.forEach(function (b) { sum += num(b.sqty); });
        var total = m ? (num(m.total) || num(m.send)) : (sum || num(s.p && s.p.sqty));
        return { hasMap: !!m, total: total, send: m ? num(m.send) : total, ret: m ? num(m.ret) : 0, scrap: m ? num(m.scrap) : 0,
                 unsent: m ? num(m.unsent) : 0,
                 nb: s.batches ? s.batches.length : ((m && m.batches && m.batches.length > 1) ? m.batches.length : 0) };
    }
    // 膠囊：一行顯示「製程 已回/總量 批數 報廢 狀態」
    function pillInner(s, stt, q) {
        var h = '<span class="eg-cp-nm">' + esc(s.bom_sn) + ' ' + esc(s.name) + '</span>';
        if (stt.k !== 'na') {
            h += '<span class="eg-cp-q">' + (q.hasMap && q.ret > 0 ? esc(qtyTxt(q.ret)) + '/' : '') + esc(qtyTxt(q.total)) + '</span>';
            if (q.nb > 1) h += '<span class="eg-cp-ch">' + q.nb + '批</span>';
            if (q.scrap > 0) h += '<span class="eg-cp-ch bad">廢' + esc(qtyTxt(q.scrap)) + '</span>';
            if (stt.k !== 'done') h += '<span class="eg-cp-s">' + esc(stt.t) + (stt.ng ? '・NG' : '') + '</span>';
        }
        return h;
    }
    // 點膠囊上的「▾」展開的明細卡：用資料重新整理成「進度＋逐批表格」，原本整格的雜亂內容收在最底下的「原始內容」
    function detailHtml(s, stt, q, canQT) {
        var m = obOf(s.p), rows = [], i;
        if (m && m.batches && m.batches.length) {
            m.batches.forEach(function (b) { rows.push({ mk: b.maker || '未登記', d: b.send_date, send: num(b.send), ret: num(b.ret), sc: num(b.scrap), o: num(b.outside) > 0 ? '在外 ' + qtyTxt(b.outside) : '已回齊' }); });
        } else if (s.batches) {
            s.batches.forEach(function (b) { rows.push({ mk: (b.batch_label ? b.batch_label + '批 ' : '') + (b.maker_id || '未登記'), d: b.outsource_date, send: num(b.sqty), ret: null, sc: null, o: statusOf(b).t }); });
        } else if (s.p && (s.p.maker_id || s.p.outsource_date)) {
            rows.push({ mk: s.p.maker_id || '—', d: s.p.outsource_date, send: q.total, ret: q.hasMap ? q.ret : null, sc: q.hasMap ? q.scrap : null, o: stt.t });
        }
        var pct = q.total > 0 ? Math.max(0, Math.min(100, Math.round(q.ret / q.total * 100))) : 0;
        var sum = '已回廠 <b>' + esc(qtyTxt(q.ret)) + '</b> / 總量 <b>' + esc(qtyTxt(q.total)) + '</b>';
        if (q.scrap > 0) sum += '　<span style="color:#B8431F;">報廢 <b>' + esc(qtyTxt(q.scrap)) + '</b></span>';
        if (q.hasMap && q.unsent > 0) sum += '　<span style="color:#B35A00;">還沒發出 <b>' + esc(qtyTxt(q.unsent)) + '</b></span>';
        var h = '<div class="eg-cp-dh2"><b>' + esc(s.bom_sn + ' ' + s.name) + '</b><span class="eg-cp-st ' + stt.k + '">' + esc(stt.t) + (stt.ng ? '・NG' : '') + '</span>'
              + (canQT ? '<button type="button" class="eg-cp-qt" title="開啟這一關的快速移轉視窗">快速移轉</button>' : '') + '</div>';
        if (stt.k !== 'na') h += '<div class="eg-cp-bar"><i style="width:' + pct + '%"></i></div><div class="eg-cp-sum">' + sum + '</div>';
        if (rows.length) {
            h += '<table class="eg-cp-dt2"><thead><tr><th>廠商</th><th>發單日</th><th>發</th><th>回</th><th>廢</th><th>狀況</th></tr></thead><tbody>';
            rows.forEach(function (r) {
                h += '<tr><td>' + esc(r.mk) + '</td><td>' + esc(fmtDate(r.d) || '—') + '</td><td>' + esc(qtyTxt(r.send)) + '</td><td>' + (r.ret == null ? '—' : esc(qtyTxt(r.ret))) + '</td>'
                   + '<td' + (r.sc > 0 ? ' style="color:#B8431F;font-weight:700;"' : '') + '>' + (r.sc == null ? '—' : esc(qtyTxt(r.sc))) + '</td><td>' + esc(r.o) + '</td></tr>';
            });
            h += '</tbody></table>';
        }
        h += '<details class="eg-cp-orig"><summary>原始內容（按鈕、備註、日期）</summary><div class="eg-cp-orig-b"></div></details>';
        return h;
    }
    function compactRow(tr, row, sts) {
        var pcs = tr.querySelectorAll('td.process-col');
        if (!pcs.length || !sts.length) return;
        var n = Math.min(pcs.length, sts.length), st = [], q = [], i, bomKey = String(row.bom).trim();
        for (i = 0; i < n; i++) { st[i] = stationState(sts[i]); q[i] = stationQty(sts[i]); }
        tr.setAttribute('data-eg-cp', '1');
        // 連續「真正做完」的關卡收成一顆綠鈕
        var runs = [], cur = null;
        for (i = 0; i < n; i++) {
            if (st[i].k === 'done') { if (!cur) { cur = { a: i, b: i }; runs.push(cur); } else cur.b = i; } else cur = null;
        }
        var strip = document.createElement('div'); strip.className = 'eg-cp-strip';
        var dets = document.createElement('div'); dets.className = 'eg-cp-dets';
        function refresh_() { if (typeof window.processAndRenderData === 'function') window.processAndRenderData(); }
        function addPill(k) {
            var td = pcs[k], s = sts[k], key = bomKey + '|' + s.bom_sn;
            var cls = st[k].k === 'na' ? 'na' : (st[k].ng ? 'ng' : (st[k].k === 'part' ? 'live' : st[k].k));
            var pill = document.createElement('div');
            pill.className = 'eg-cp-pill ' + cls;
            pill.title = s.bom_sn + ' ' + s.name + '：' + st[k].t + (st[k].k !== 'na' ? '（點一下看流向圖）' : '');
            pill.innerHTML = pillInner(s, st[k], q[k]);
            if (st[k].k !== 'na') {
                var price = td.querySelector('.price-history-trigger');
                if (price) {
                    price.style.display = 'inline-block';
                    price.addEventListener('click', function (e) { e.stopPropagation(); });   // 點單價只開單價歷史，不連帶開流向圖
                    pill.appendChild(price);
                }
                // 原本整格的內容（按鈕、備註、日期…）搬進明細卡，點膠囊上的「▾」才展開
                var canQT = (td.style.cursor === 'pointer');   // 原本那一格有掛「快速移轉」才給按鈕（權限判斷沿用原本的）
                var card = document.createElement('div');
                card.className = 'eg-cp-dcard';
                card.innerHTML = detailHtml(s, st[k], q[k], canQT);
                var origBox = card.querySelector('.eg-cp-orig-b');
                while (td.firstChild) origBox.appendChild(td.firstChild);
                var qtb = card.querySelector('.eg-cp-qt');
                if (qtb) qtb.addEventListener('click', function (e) { e.stopPropagation(); td.dispatchEvent(new MouseEvent('click', { bubbles: false, cancelable: true })); });
                var open = !!_cpDetail[key];
                card.style.display = open ? 'block' : 'none';
                var tg = document.createElement('span');
                tg.className = 'eg-cp-tg';
                tg.textContent = open ? '▴' : '▾';
                tg.title = '展開／收合這一關原本的完整內容（按鈕、備註、日期…）';
                tg.addEventListener('click', function (e) {
                    e.stopPropagation();
                    var o = card.style.display === 'none';
                    card.style.display = o ? 'block' : 'none';
                    tg.textContent = o ? '▴' : '▾';
                    if (o) _cpDetail[key] = true; else delete _cpDetail[key];
                });
                pill.appendChild(tg);
                dets.appendChild(card);
                pill.addEventListener('click', function (e) { e.stopPropagation(); openFlow(row, k); });
            }
            strip.appendChild(pill);
        }
        i = 0;
        while (i < n) {
            var run = null;
            runs.forEach(function (r) { if (r.a === i) run = r; });
            if (run) {
                var rk = bomKey + '|' + sts[run.a].bom_sn, cnt = run.b - run.a + 1, names = [];
                for (var j = run.a; j <= run.b; j++) names.push(sts[j].bom_sn + ' ' + sts[j].name);
                var fb = document.createElement('button');
                fb.type = 'button'; fb.className = 'eg-cp-fold';
                fb.title = names.join('、');
                if (_cpDone[rk]) {
                    fb.textContent = '✓ 收合已完 ' + cnt + ' 關 ◂';
                    fb.addEventListener('click', function (e) { e.stopPropagation(); delete _cpDone[rk]; refresh_(); });
                    strip.appendChild(fb);
                } else {
                    fb.textContent = '✓ 已完 ' + cnt + ' 關 ▸';
                    fb.addEventListener('click', function (e) { e.stopPropagation(); _cpDone[rk] = true; refresh_(); });
                    strip.appendChild(fb);
                    i = run.b + 1;
                    continue;
                }
            }
            addPill(i);
            i++;
        }
        // 整排膠囊放進第一格並橫跨所有製程欄，其餘製程格移除（內容已搬進明細卡，不遺失）
        // 第一格原本掛著「快速移轉」的點擊事件：整列膠囊放在同一格裡，點空白處不該開出第 1 關的移轉視窗，
        // 所以換一個全新的格子（舊格子留在記憶體，供各關明細卡的「快速移轉」按鈕使用）
        var td0 = pcs[0], nt = document.createElement('td');
        for (i = 1; i < pcs.length; i++) pcs[i].parentNode.removeChild(pcs[i]);
        nt.className = 'process-col eg-cp-td';
        nt.colSpan = pcs.length;
        nt.style.textAlign = 'left';
        nt.style.minWidth = '560px';
        td0.parentNode.replaceChild(nt, td0);
        // 關卡之間加箭頭，讀起來像一路往右流動的流程
        [].slice.call(strip.children).forEach(function (el, idx, all) {
            if (idx < all.length - 1) { var ar = document.createElement('span'); ar.className = 'eg-cp-ar'; ar.textContent = '›'; strip.insertBefore(ar, el.nextSibling); }
        });
        nt.appendChild(strip);
        nt.appendChild(dets);
    }

    /* ── 右側滑出：關卡級流向圖抽屜 ───────────────────────────────────────── */
    var _drawer = null, _cp = { row: null, idx: 0, scope: 'after', gran: 'total' };
    function ensureDrawer() {
        if (_drawer) return _drawer;
        _drawer = document.createElement('div');
        _drawer.id = 'eg-cp-drawer';
        _drawer.innerHTML = '<div class="eg-cp-dh"><strong id="eg-cp-title">關卡流向圖</strong>'
            + '<button type="button" id="eg-cp-x" title="關閉" style="border:none;background:none;font-size:22px;line-height:1;cursor:pointer;color:#999;">×</button></div>'
            + '<div class="eg-cp-dt"><span class="eg-cp-seg" id="eg-cp-scope"><b>範圍</b>'
            + '<button type="button" data-v="all">全部製程</button><button type="button" data-v="after">只看此關往後</button></span>'
            + '<span class="eg-cp-seg" id="eg-cp-gran"><b>粒度</b>'
            + '<button type="button" data-v="total">關卡總量視圖</button><button type="button" data-v="batch">細部批號追查</button></span></div>'
            + '<div class="eg-cp-db" id="eg-cp-body"></div>';
        document.body.appendChild(_drawer);
        _drawer.querySelector('#eg-cp-x').onclick = closeFlow;
        [].forEach.call(_drawer.querySelectorAll('#eg-cp-scope button'), function (b) { b.onclick = function () { _cp.scope = b.getAttribute('data-v'); paintFlow(); }; });
        [].forEach.call(_drawer.querySelectorAll('#eg-cp-gran button'), function (b) { b.onclick = function () { _cp.gran = b.getAttribute('data-v'); paintFlow(); }; });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && _drawer.classList.contains('open')) closeFlow(); });
        return _drawer;
    }
    function closeFlow() { if (_drawer) _drawer.classList.remove('open'); }
    function openFlow(row, idx) {
        ensureDrawer();
        _cp.row = row; _cp.idx = idx; _cp.scope = 'after';
        _drawer.classList.add('open');
        paintFlow();
    }
    function paintFlow() {
        var row = _cp.row; if (!row) return;
        var sts = stationsOf(row.bom);
        var info = sts.map(function (s, i) { return { s: s, i: i, st: stationState(s), q: stationQty(s) }; });
        var list = _cp.scope === 'after' ? info.slice(_cp.idx) : info;
        _drawer.querySelector('#eg-cp-title').textContent = '關卡流向圖　' + String(row.bom).trim() + (row.d_display || row.d_id ? '　' + (row.d_display || row.d_id) : '');
        [].forEach.call(_drawer.querySelectorAll('.eg-cp-seg button'), function (b) {
            var on_ = (b.parentNode.id === 'eg-cp-scope' ? _cp.scope : _cp.gran) === b.getAttribute('data-v');
            b.className = on_ ? 'on' : '';
        });
        var body = _drawer.querySelector('#eg-cp-body');
        if (!list.length) { body.innerHTML = '<div style="color:#999;padding:16px;">這個 BOM 沒有製程資料</div>'; return; }
        body.innerHTML = (_cp.gran === 'batch' ? batchDetailHtml(list, row) : totalFlowHtml(list));
        [].forEach.call(body.querySelectorAll('[data-cp-node]'), function (g) {
            g.style.cursor = 'pointer';
            g.addEventListener('click', function () { _cp.idx = parseInt(g.getAttribute('data-cp-node'), 10); _cp.scope = 'after'; paintFlow(); });
        });
    }
    // 每一關要畫幾個方塊：有分批回廠資料就一批一個；其次用拆批資料；都沒有就整關一個
    function boxesOf(it) {
        var s = it.s, m = obOf(s.p), eps = 1e-9, out = [];
        if (m && m.batches && m.batches.length > 1) {
            m.batches.forEach(function (b) {
                var send = num(b.send), ret = num(b.ret), sc = num(b.scrap), outn = num(b.outside);
                out.push({ maker: b.maker || '未登記', send: send, ret: ret, scrap: sc, out: outn, k: (outn <= eps && ret + sc >= send - eps && send > 0) ? 'done' : (send > 0 ? 'live' : 'na') });
            });
        } else if (s.batches) {
            s.batches.forEach(function (b) {
                var x = statusOf(b);
                out.push({ maker: b.maker_id || '未登記', lbl: b.batch_label || '', send: num(b.sqty), ret: null, scrap: 0, out: null, k: x.k === 'done' ? 'done' : (x.k === 'na' ? 'na' : 'live') });
            });
        } else {
            out.push({ maker: (s.p && s.p.maker_id) || '', send: it.q.send || it.q.total, ret: it.q.hasMap ? it.q.ret : null, scrap: it.q.scrap, out: null, whole: true,
                       k: it.st.k === 'part' ? 'live' : it.st.k });
        }
        return out;
    }
    // 關卡總量視圖：一欄＝一個製程、一個方塊＝一批；欄與欄之間用匯流點連接（多批→合流→再分流），線越粗數量越多
    function totalFlowHtml(list) {
        var W = 158, H = 52, VG = 10, GAP = 110, X0 = 16, TOP = 44, n = list.length, i, k;
        var cols = list.map(function (it) { return { it: it, boxes: boxesOf(it) }; });
        var maxK = 1, maxQ = 1;
        cols.forEach(function (c) { maxK = Math.max(maxK, c.boxes.length); c.boxes.forEach(function (b) { maxQ = Math.max(maxQ, b.ret != null && b.ret > 0 ? b.ret : b.send); }); });
        var colH = maxK * (H + VG) - VG, width = X0 * 2 + n * W + (n - 1) * GAP, height = TOP + colH + 74;
        var clr = { done: ['#EAF3EA', '#4A7A4A'], live: ['#FDF6EC', '#F0A24B'], wait: ['#FBF3E6', '#C9A063'], na: ['#F7F7F7', '#BDBDBD'] };
        var svg = '<defs><marker id="eg-cp-ar2" markerWidth="9" markerHeight="9" refX="8" refY="4.5" orient="auto"><path d="M0,0 L9,4.5 L0,9 z" fill="#DD5138"/></marker></defs>';
        function colX(c) { return X0 + c * (W + GAP); }
        function boxY(cIdx, b) { var kk = cols[cIdx].boxes.length, top = TOP + (colH - (kk * (H + VG) - VG)) / 2; return top + b * (H + VG); }
        var tbl = [];
        for (i = 0; i < n; i++) {
            var c = cols[i], it = c.it, x = colX(i), hc = (clr[it.st.k === 'part' ? 'live' : it.st.k] || clr.na)[1];
            var title = it.s.bom_sn + '.' + it.s.name; if (title.length > 12) title = title.slice(0, 11) + '…';
            svg += '<g data-cp-node="' + it.i + '"><text x="' + x + '" y="16" font-size="13" font-weight="700" fill="#4a3320">' + esc(title) + '</text>'
                + '<text x="' + x + '" y="32" font-size="11" font-weight="700" fill="' + (it.st.ng ? '#DD5138' : hc) + '">' + esc(it.st.t) + (it.st.ng ? '・NG' : '') + (c.boxes.length > 1 ? '　共 ' + c.boxes.length + ' 批' : '') + '</text></g>';
            // 連線（畫在方塊底下，所以先畫）
            if (i < n - 1) {
                var nx = cols[i + 1], jx = x + W + GAP / 2, ys = [], j;
                c.boxes.forEach(function (b, bi) { ys.push(boxY(i, bi) + H / 2); });
                nx.boxes.forEach(function (b, bi) { ys.push(boxY(i + 1, bi) + H / 2); });
                var jy = (Math.min.apply(null, ys) + Math.max.apply(null, ys)) / 2;
                var active = it.st.k !== 'na' && nx.it.st.k !== 'na';
                var col = active ? '#C0561F' : '#CFCFCF';
                c.boxes.forEach(function (b, bi) {
                    var q1 = b.ret != null && b.ret > 0 ? b.ret : b.send, w = Math.max(2.5, Math.min(16, q1 / maxQ * 16)), y = boxY(i, bi) + H / 2, xr = x + W;
                    svg += '<path d="M' + xr + ',' + y + ' C' + (xr + GAP / 4) + ',' + y + ' ' + (jx - GAP / 4) + ',' + jy + ' ' + jx + ',' + jy + '" fill="none" stroke="' + col + '" stroke-opacity="0.75" stroke-width="' + w.toFixed(1) + '"' + (active ? '' : ' stroke-dasharray="5 4"') + '/>';
                });
                nx.boxes.forEach(function (b, bi) {
                    var w = Math.max(2.5, Math.min(16, b.send / maxQ * 16)), y = boxY(i + 1, bi) + H / 2, xl = colX(i + 1);
                    svg += '<path d="M' + jx + ',' + jy + ' C' + (jx + GAP / 4) + ',' + jy + ' ' + (xl - GAP / 4) + ',' + y + ' ' + xl + ',' + y + '" fill="none" stroke="' + col + '" stroke-opacity="0.75" stroke-width="' + w.toFixed(1) + '"' + (active ? '' : ' stroke-dasharray="5 4"') + '/>';
                });
                var flow = it.q.ret > 0 ? it.q.ret : num(nx.it.q.send || nx.it.q.total);
                var kind = c.boxes.length > 1 && nx.boxes.length > 1 ? '合流再分流' : c.boxes.length > 1 ? '合流' : nx.boxes.length > 1 ? '分流' : '';
                svg += '<circle cx="' + jx + '" cy="' + jy + '" r="4" fill="' + col + '"/>';
                if (active && flow > 0) svg += '<text x="' + jx + '" y="' + (jy - 10) + '" text-anchor="middle" font-size="12" font-weight="700" fill="#C0561F" style="paint-order:stroke;stroke:#fff;stroke-width:3px;">' + esc(qtyTxt(flow)) + ' 件</text>';
                if (kind) svg += '<text x="' + jx + '" y="' + (jy + 20) + '" text-anchor="middle" font-size="10" fill="#A8814A" style="paint-order:stroke;stroke:#fff;stroke-width:3px;">' + kind + '</text>';
                var dn = num(nx.it.q.send), diff = dn - it.q.ret;
                tbl.push({ a: it, b: nx.it, flow: flow, over: (it.q.hasMap && nx.it.q.hasMap && it.q.ret > 0 && nx.it.q.send > 0 && diff > 1e-9) ? diff : 0, upRet: it.q.ret, dn: dn, unk: !(it.q.ret > 0) });
            }
        }
        for (i = 0; i < n; i++) {
            var cc = cols[i], x2 = colX(i);
            cc.boxes.forEach(function (b, bi) {
                var y = boxY(i, bi), cl = clr[b.k] || clr.na, lab = (b.lbl ? b.lbl + '批 ' : '') + (b.maker || ''); if (lab.length > 9) lab = lab.slice(0, 8) + '…';
                svg += '<g data-cp-node="' + cc.it.i + '"><rect x="' + x2 + '" y="' + y + '" width="' + W + '" height="' + H + '" rx="8" fill="' + cl[0] + '" stroke="' + cl[1] + '" stroke-width="' + (b.k === 'live' ? 2.2 : 1.4) + '"' + (b.k === 'na' ? ' stroke-dasharray="5 4"' : '') + '/>'
                    + '<text x="' + (x2 + 8) + '" y="' + (y + 18) + '" font-size="12" font-weight="700" fill="#4a3320">' + esc(lab || '—') + '</text>'
                    + '<text x="' + (x2 + 8) + '" y="' + (y + 34) + '" font-size="11" fill="#6b5a45">' + (b.k === 'na' && !b.send ? '尚未發包' : '發 ' + esc(qtyTxt(b.send)) + (b.ret != null ? '　回 ' + esc(qtyTxt(b.ret)) : '')) + '</text>'
                    + '<text x="' + (x2 + 8) + '" y="' + (y + 47) + '" font-size="10.5" fill="#6b5a45">' + (b.out != null && b.out > 0 ? '仍在外 ' + esc(qtyTxt(b.out)) : (b.k === 'done' ? '已做完' : '')) + (b.scrap > 0 ? '<tspan fill="#B8431F" font-weight="700">　報廢 ' + esc(qtyTxt(b.scrap)) + '</tspan>' : '') + '</text></g>';
            });
            var sc = cc.it.q.scrap;
            if (sc > 0) {
                var by = TOP + colH + 8, cx = x2 + W / 2;
                svg += '<path d="M' + cx + ',' + (TOP + colH) + ' L' + cx + ',' + (by + 16)+ '" stroke="#DD5138" stroke-width="2" stroke-dasharray="5 3" fill="none" marker-end="url(#eg-cp-ar2)"/>'
                    + '<rect x="' + (x2 + 12) + '" y="' + (by + 18) + '" width="' + (W - 24) + '" height="30" rx="7" fill="#FDECEA" stroke="#DD5138" stroke-dasharray="5 3"/>'
                    + '<text x="' + cx + '" y="' + (by + 37) + '" text-anchor="middle" font-size="12" font-weight="700" fill="#B8431F">報廢 ' + esc(qtyTxt(sc)) + ' 件</text>';
            }
        }
        var h = '<div class="eg-cp-svgw"><svg width="' + width + '" height="' + height + '" viewBox="0 0 ' + width + ' ' + height + '" xmlns="http://www.w3.org/2000/svg" style="font-family:inherit;">' + svg + '</svg></div>'
              + '<div class="eg-cp-hint">怎麼看：每一欄是一個製程，欄裡每個方塊是一批（沒分批就只有一個方塊）；線越粗代表數量越多。'
              + '同一欄有好幾批時，線會先匯到中間的圓點（合流），再分出去到下一欄的各批（分流）。'
              + '※ 系統沒有記錄「哪一批接到哪一批」，所以用中間圓點表示。點任一方塊＝改成只看這一關往後。數量取自分批回廠登錄，這裡只讀不改。</div>';
        if (tbl.length) {
            h += '<table class="eg-cp-tb"><thead><tr><th>上一關 → 下一關</th><th>上一關已收回</th><th>下一關已發出</th><th>上一關報廢</th><th>數量有沒有對得上</th></tr></thead><tbody>';
            tbl.forEach(function (t) {
                var chk = t.unk ? '<span class="eg-cp-ok mute">上一關還沒登錄回廠，無法核對</span>'
                    : t.over ? '<span class="eg-cp-ok bad">⚠ 下一關發出的比上一關收回的多 ' + esc(qtyTxt(t.over)) + ' 件，請檢查回廠或發單數量</span>'
                    : '<span class="eg-cp-ok">✓ 沒問題（下一關發出的沒有超過上一關收回的）</span>';
                h += '<tr><td>' + esc(t.a.s.bom_sn + '.' + t.a.s.name) + ' → ' + esc(t.b.s.bom_sn + '.' + t.b.s.name) + '</td><td><b>' + (t.unk ? '—' : esc(qtyTxt(t.upRet))) + '</b></td><td>' + (t.dn > 0 ? esc(qtyTxt(t.dn)) : '—') + '</td><td' + (t.a.q.scrap > 0 ? ' style="color:#B8431F;font-weight:700;"' : '') + '>' + esc(qtyTxt(t.a.q.scrap)) + '</td><td>' + chk + '</td></tr>';
            });
            h += '</tbody></table>';
        }
        return h;
    }
    // 細部批號追查：沿用既有「批次流程」泳道＋逐批明細（發單／回廠／報廢／在外）
    function batchDetailHtml(list, row) {
        var h = '';
        var rows = '';
        list.forEach(function (x) {
            var m = obOf(x.s.p);
            if (!m || !m.batches || !m.batches.length) return;
            m.batches.forEach(function (b) {
                rows += '<tr><td>' + esc(x.s.bom_sn + '.' + x.s.name) + '</td><td>' + esc(b.maker || '未登記') + '</td><td>' + esc(b.send_date || '') + '</td><td>' + esc(qtyTxt(b.send)) + '</td><td>' + esc(qtyTxt(b.ret)) + '</td>'
                    + '<td' + (num(b.scrap) > 0 ? ' style="color:#B8431F;font-weight:700;"' : '') + '>' + esc(qtyTxt(b.scrap)) + '</td><td>' + esc(qtyTxt(b.outside)) + '</td></tr>';
            });
        });
        if (rows) h += '<div class="eg-bv-flow-t" style="margin-top:4px;">逐批流水（發單／回廠／報廢／仍在外）</div><table class="eg-cp-tb"><thead><tr><th>關卡</th><th>廠商</th><th>發單日</th><th>發單</th><th>回廠</th><th>報廢</th><th>在外</th></tr></thead><tbody>' + rows + '</tbody></table>';
        if (!h) h = '<div style="color:#999;padding:16px;">這個 BOM 在所選範圍內沒有拆批或分批回廠紀錄，請切回「關卡總量視圖」。</div>';
        return h;
    }

    /* ── 對外唯一入口：正式頁在 tbody.appendChild(tr) 前呼叫（泳道表格／流程圖已於 2026-12-17 移除，只剩緊湊製程模式）── */
    function decorateRow(tr, row, tbody) {
        if (!anyOn()) return;
        if (on('compact') && tr && row && row.bom) {
            try { compactRow(tr, row, stationsOf(row.bom)); }
            catch (e) { console.error('[緊湊製程] compactRow 失敗，已略過：', e); }
        }
    }

    /* ── 開關 UI（自己注入工具列，正式頁不必為了這顆按鈕改任何一行）── */
    function refresh() {
        var b = document.getElementById('eg-bv-toggle');
        if (b) {
            var n = on('compact') ? 1 : 0;
            b.className = 'btn btn-xs ' + (n ? 'btn-warning' : 'btn-default');
            b.innerHTML = '<i class="fa fa-sitemap"></i> 批次檢視' + (n ? '（開）' : '');
        }
        if (typeof window.processAndRenderData === 'function') window.processAndRenderData();
        scheduleSync();
    }

    function buildMenu(btn) {
        var old = document.getElementById('eg-bv-menu');
        if (old) { old.remove(); return; }
        var p = readPref();
        var m = document.createElement('div');
        m.id = 'eg-bv-menu';
        m.className = 'eg-bv-menu';
        m.innerHTML =
            '<label><input type="checkbox" id="eg-bv-compact"' + (p.compact ? ' checked' : '') + '>啟用流向圖與緊湊製程模式</label>' +
            '<hr><div class="eg-bv-hint">所有 BOM 的製程欄改成一排膠囊（已完工的收成一顆綠鈕），點膠囊從右側滑出該 BOM 的關卡流向圖。<br>' +
            '設定只存在你自己的瀏覽器，<b>不會影響其他人</b>。</div>';
        document.body.appendChild(m);
        var r = btn.getBoundingClientRect();
        m.style.left = Math.max(6, Math.min(r.left, window.innerWidth - m.offsetWidth - 10)) + 'px';
        m.style.top  = (r.bottom + window.scrollY + 4) + 'px';
        m.querySelector('#eg-bv-compact').onchange = function () { var q = readPref(); q.compact = this.checked; writePref(q); if (!this.checked) closeFlow(); refresh(); };
        setTimeout(function () {
            document.addEventListener('mousedown', function h(e) {
                var mm = document.getElementById('eg-bv-menu');
                if (mm && !mm.contains(e.target) && e.target !== btn) { mm.remove(); document.removeEventListener('mousedown', h); }
            });
        }, 0);
    }

    // ── BOM篩選標示下拉（標示由訂單帶入，BOM總覽唯讀；與批次檢視的開關無關，獨立運作）──
    // 選項＝「套用其他所有篩選之後」目前看得到的標示（由頁面 processAndRenderData 傳進來）。
    // 完全沒有標示、也沒選任何標示時整個隱藏，沒用到這功能的人畫面不會多任何東西。
    var _tagList = [], _tagSig = '';
    function renderTag() {
        var w = document.getElementById('eg-bv-tagwrap');
        if (!w) return;
        var cur = String(window.bomTagFilter || '');
        var list = _tagList.slice();
        if (cur && !list.some(function (x) { return x.t === cur; })) list.push({ t: cur, n: 0 });
        w.style.display = (list.length || cur) ? '' : 'none';
        var sig = cur + '|' + list.map(function (x) { return x.t + ':' + x.n; }).join(',');
        if (sig === _tagSig) return;      // 沒變就不重建，避免自動更新時把使用者正在開著的下拉收掉
        _tagSig = sig;
        var sel = w.querySelector('select'), bd = document.getElementById('eg-bv-tagbadge');
        sel.innerHTML = '<option value="">--全部篩選標示--</option>' + list.map(function (x) {
            return '<option value="' + esc(x.t) + '">' + esc(x.t) + '（' + x.n + '）</option>';
        }).join('');
        sel.value = cur;
        if (bd) {
            bd.textContent = 'BOM篩選標示「' + cur + '」篩選中 ✕';
            bd.className = cur ? 'on' : '';
        }
    }
    function setTagOptions(rows) {
        var cnt = {};
        (rows || []).forEach(function (r) {
            var t = r && r.bom_filter_tag ? String(r.bom_filter_tag) : '';
            if (t) cnt[t] = (cnt[t] || 0) + 1;
        });
        _tagList = Object.keys(cnt).sort(function (a, b) { return a.localeCompare(b, 'zh-Hant'); })
            .map(function (t) { return { t: t, n: cnt[t] }; });
        renderTag();
    }
    function injectTag(btn) {
        if (document.getElementById('eg-bv-tagwrap')) return;
        var w = document.createElement('span');
        w.id = 'eg-bv-tagwrap';
        w.style.display = 'none';
        w.innerHTML = '<select class="form-control input-sm" style="display:inline-block; width:auto;" title="依訂單上填的「BOM篩選標示」篩選（選項只列目前篩選結果內有的標示）"></select>';
        // 放在篩選列「全部狀態」下拉的右側（與它同一排、同一種下拉）；找不到才退回批次檢視鈕旁
        var stSel = document.getElementById('qc-date-filter') || document.getElementById('status-filter');
        (stSel || btn).insertAdjacentElement('afterend', w);
        w.querySelector('select').onchange = function () {
            if (window.bomTagFilterApply) window.bomTagFilterApply(this.value);
        };
        var bd = document.createElement('div');
        bd.id = 'eg-bv-tagbadge';
        bd.title = '點一下取消 BOM篩選標示 篩選';
        bd.onclick = function () { if (window.bomTagFilterApply) window.bomTagFilterApply(''); };
        document.body.appendChild(bd);
        _tagSig = '';
        renderTag();
    }

    function inject() {
        if (document.getElementById('eg-bv-toggle')) return;
        // 掛在「通知廠商圖」右側（使用者指定）。刻意不掛在「顯示製程／設定業務」
        // 那一列，那一列多一顆鈕會把排版擠掉。
        var anchor = document.getElementById('btn-vendor-notify-img');
        if (anchor && anchor.parentNode && anchor.parentNode.tagName === 'A') anchor = anchor.parentNode;
        if (!anchor) anchor = document.querySelector('button[onclick="scrollToProcesses()"]');  // 退路
        if (!anchor) return;
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.id = 'eg-bv-toggle';
        btn.title = '製程欄改成膠囊、點膠囊看關卡流向圖，設定只存在你自己的瀏覽器';
        btn.onclick = function (e) { e.stopPropagation(); buildMenu(btn); };
        anchor.insertAdjacentElement('afterend', btn);
        // 「未設定齒輪規格」篩選鈕（批次檢視右側）：只看工件種類G且沒有齒輪規格的料號
        try {
            var gb = document.createElement('button');
            gb.type = 'button';
            gb.id = 'eg-gear-missing-btn';
            gb.className = 'btn btn-xs btn-default';
            gb.style.marginLeft = '4px';
            gb.title = '只顯示「可能沒設定過」的料號：①工件種類為齒輪(G)但沒有齒輪規格 ②非齒輪但沒有設定任何料號標籤；再按一次取消';
            var gbPaint = function () { gb.className = 'btn btn-xs ' + (window.gearMissingFilter ? 'btn-warning' : 'btn-default'); gb.innerHTML = '<i class="fa fa-cog"></i> 未設定規格/標籤'; };   // 不加「（篩選中）」字樣：按鈕變寬會把篩選列撐出頁面邊界，整頁多出一條橫向捲軸；篩選中改由橘色底表示
            gb.onclick = function (e) { e.stopPropagation(); if (window.gearMissingToggle) window.gearMissingToggle(); gbPaint(); };
            gbPaint();
            btn.insertAdjacentElement('afterend', gb);
        } catch (e) { console.error('[未設定齒輪規格] 建立按鈕失敗，已略過：', e); }
        try { injectTag(btn); } catch (e) { console.error('[BOM篩選標示] 建立下拉失敗，已略過：', e); }

        // 只更新按鈕外觀，不在載入當下觸發重繪（避免多跑一次 processAndRenderData）
        var n = on('compact') ? 1 : 0;
        btn.className = 'btn btn-xs ' + (n ? 'btn-warning' : 'btn-default');
        btn.innerHTML = '<i class="fa fa-sitemap"></i> 批次檢視' + (n ? '（開）' : '');
        watchTable();
    }

    window.EGBatchView = {
        decorateRow: decorateRow,
        syncHeader: syncCpHeader,
        isOn: anyOn,
        setTagOptions: setTagOptions,
        // 設定被本頁以外的地方改掉時（其他分頁、或手動改 localStorage）用來讓快取失效
        reload: function () { _pref = null; scheduleSync(); }
    };
    // 另一個分頁改了設定 → 這一頁的快取要失效，不然兩邊會不一致
    window.addEventListener('storage', function (e) {
        if (e && e.key === LS_KEY) { _pref = null; scheduleSync(); }
    });

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { setTimeout(inject, 300); });
    else setTimeout(inject, 300);
})();
</script>
