<?php
/**
 * 整合首頁（home_dashboard.php）— 依登入者所屬部門顯示對應卡片，卡片以「頁中分頁」分類
 * 資料全部由 src/store/HomeDash_API.php 逐張卡片載入（唯讀）；卡片登錄與查詢在 src/common/home_dash_lib.php。
 * 表格內的 BOM／訂單號／料號可點選（BOM總表篩選、訂單追蹤篩選、圖面查閱），有沒有連結由後端依權限決定。
 * 要用的部門或個人在「首頁設定」（views/admin/home_page_setting.php）指定；不滿意改回原本的頁面即可。
 */
session_start();
if (!isset($_SESSION['id'])) {                 // 未登入 → 登入頁（沒登入才設 lastpage，已登入者不會走到這）
    $_SESSION['lastpage'] = "../../views/admin/home_dashboard.php";
    header("Location:../../index.php");
    exit();
}
include_once '../../src/common/DBConnection.php';   // 側欄選單 include 需要它，沒載入整頁會 500
$db = (new DBConnection())->getPDO();
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Excellentgear 超正齒輪</title>
    <link href="../../resource/css/bootstrap.css" rel="stylesheet">
    <link href="../../resource/css/font-awesome.css" rel="stylesheet">
    <link href="../../resource/css/nprogress.css" rel="stylesheet">
    <link href="../../resource/css/green.css" rel="stylesheet">
    <link href="../../resource/css/custom.css" rel="stylesheet">
    <style>
        /* 暖色系（ai-rules/10）：一般 #F7E0BD／急 #F0A24B／特急 #DD5138；深底配白字、淺底配深棕字 */
        .hd-wrap { color:#4a3520; }
        .hd-top { display:flex; align-items:center; flex-wrap:wrap; gap:8px; margin:6px 0 14px; }
        .hd-top .hd-btn { flex:0 0 auto; }
        .hd-top h2 { margin:0; font-size:20px; color:#4a3520; }
        .hd-who { font-size:13px; color:#8a6a45; }
        .hd-top .hd-sp { flex:1; }
        .hd-btn { box-sizing:border-box; height:30px; margin:0; font:inherit; font-size:13px; line-height:1; padding:0 12px; border:1px solid #d98a33; border-radius:15px; background:#fff; color:#8a4b0f; cursor:pointer; text-decoration:none; display:inline-flex; align-items:center; justify-content:center; gap:5px; vertical-align:middle; white-space:nowrap; }
        .hd-btn:hover { background:#d98a33; color:#fff; text-decoration:none; }
        @media print { .hd-btn { display:none !important; } }

        .hd-tabs { display:flex; flex-wrap:wrap; gap:4px; margin:0 0 12px; border-bottom:2px solid #ead9bd; }
        .hd-tab { border:0; background:transparent; padding:8px 16px; font-size:14px; color:#8a6a45; cursor:pointer; border-radius:6px 6px 0 0; margin-bottom:-2px; border-bottom:2px solid transparent; }
        .hd-tab:hover { background:#f7ebd2; }
        .hd-tab.on { color:#4a3520; font-weight:600; background:#fffaf2; border-bottom-color:#d98a33; }
        .hd-pane { display:none; } .hd-pane.on { display:block; }

        .hd-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(520px, 1fr)); gap:14px; align-items:start; }
        @media (max-width: 600px) { .hd-grid { grid-template-columns:minmax(0,1fr); } }
        .hd-card { background:#fffaf2; border:1px solid #ead9bd; border-radius:8px; overflow:hidden; min-width:0; }
        .hd-card.wide { grid-column:1 / -1; }
        .hd-ch { display:flex; align-items:center; gap:8px; padding:9px 12px; background:#f3e3c4; color:#4a3520; font-weight:600; font-size:14px; }
        .hd-ch i { color:#b06a1b; width:16px; text-align:center; }
        .hd-ch .hd-go { margin-left:auto; font-weight:normal; font-size:12px; color:#8a4b0f; }
        .hd-ch .hd-go:hover { text-decoration:underline; }
        .hd-cb { padding:10px 12px; font-size:13px; }
        .hd-kpis { display:flex; flex-wrap:wrap; gap:8px; margin-bottom:8px; }
        .hd-kpi { border-radius:6px; padding:5px 12px; min-width:92px; background:#f3ede3; color:#4a3520; line-height:1.25; }
        .hd-my { margin-left:auto; display:flex; gap:8px; align-items:stretch; flex-wrap:wrap; justify-content:flex-end; }
        .hd-myb { display:flex; align-items:stretch; border-radius:6px; background:#f3ede3; color:#4a3520; padding:4px 8px 4px 6px; }
        .hd-myb .vt { writing-mode:vertical-rl; letter-spacing:3px; font-size:12px; font-weight:bold; padding-right:6px; margin-right:6px; border-right:1px solid #d9c9aa; display:flex; align-items:center; justify-content:center; }
        .hd-myc { text-align:right; min-width:74px; padding:2px 8px; border-radius:5px; line-height:1.25; }
        .hd-myc b { display:block; font-size:20px; line-height:1.2; } .hd-myc span { font-size:12px; }
        .hd-myc.near { background:#FFF1C9; } .hd-myc.over { background:#F9D6CF; }
        .hd-mylim { display:none; margin:0 0 8px; padding:6px 10px; background:#fff; border:1px solid #ecdcbc; border-radius:6px; font-size:12px; text-align:right; }
        .hd-mylim input { width:64px; text-align:right; }
        .hd-kpi b { display:block; font-size:20px; line-height:1.2; }
        .hd-kpi span { font-size:12px; }
        .hd-kpi.ok   { background:#F7E0BD; }
        .hd-kpi.warn { background:#F0A24B; }
        .hd-kpi.bad  { background:#DD5138; color:#fff; }
        .hd-kpi[data-kf] { cursor:pointer; user-select:none; transition:box-shadow .12s; }
        .hd-kpi[data-kf]:hover { box-shadow:0 0 0 2px #c98a3a; }
        .hd-kpi.sel { box-shadow:0 0 0 3px #6b4a22; }
        .hd-tbl tr.urg td { background:#FBE4DE; }            /* 急件：淺紅底 */
        .hd-tbl tr.urg.e td { background:#F6CFC5; }          /* 特急：稍深一點 */
        .hd-tbl { width:100%; border-collapse:collapse; table-layout:auto; }
        .hd-tbl th { background:#f7ebd2; color:#6b4a22; font-weight:600; padding:4px 6px; text-align:left; white-space:nowrap; border-bottom:1px solid #e3cfa8; font-size:12px; }
        .hd-tbl td { padding:4px 6px; border-bottom:1px solid #f0e4cc; vertical-align:top; line-height:1.4; }
        .hd-tbl td span, .hd-tbl td b { line-height:1.4; }          /* Gentelella 的 td span{line-height:28px} 會把列撐高 */
        .hd-tbl tr:last-child td { border-bottom:0; }
        .hd-tbl a { color:#8a4b0f; text-decoration:underline; text-decoration-style:dotted; }
        .hd-tbl a:hover { color:#DD5138; }
        .hd-tag { display:inline-block; border-radius:9px; padding:0 8px; font-size:11px; line-height:18px; background:#F0A24B; color:#4a3520; white-space:nowrap; }
        .hd-tag.e { background:#DD5138; color:#fff; }
        .hd-note { color:#8a6a45; font-size:12px; margin-top:6px; }
        .hd-more { color:#8a6a45; font-size:12px; margin-top:4px; }
        .hd-empty { color:#8a6a45; padding:6px 0; }
        .hd-err { color:#b03a1f; }
        .hd-load { color:#8a6a45; }
        .hd-nt { padding:6px 0; border-bottom:1px solid #f0e4cc; display:flex; gap:8px; align-items:flex-start; }
        .hd-nt:last-child { border-bottom:0; }
        .hd-nt .t { flex:1; min-width:0; }
        .hd-nt .t b { color:#4a3520; }
        .hd-nt.unread .t b { color:#a8350f; }
        .hd-nt .s { color:#8a6a45; font-size:12px; }
        .hd-nt .rd { white-space:nowrap; }
        .hd-dot { display:inline-block; width:8px; height:8px; border-radius:50%; background:#DD5138; margin-right:4px; }
        .hd-sub { color:#6b4a22; font-weight:600; margin:8px 0 3px; }

        /* 請假月曆 */
        .lc-bar { display:flex; flex-wrap:wrap; align-items:center; gap:8px; margin-bottom:8px; }
        .lc-bar b { font-size:15px; color:#4a3520; min-width:92px; text-align:center; }
        .lc-bar select { height:30px; border:1px solid #d9c29a; border-radius:4px; background:#fff; color:#4a3520; padding:0 6px; }
        .lc-cal { width:100%; table-layout:fixed; border-collapse:collapse; }
        .lc-cal th { background:#f7ebd2; color:#6b4a22; text-align:center; padding:4px 0; font-size:12px; border:1px solid #ecdcbc; }
        .lc-cal th.we { color:#b03a1f; }
        .lc-cal td { border:1px solid #ecdcbc; vertical-align:top; height:112px; padding:2px 3px; background:#fff; overflow:hidden; cursor:pointer; }
        .lc-cal td.we { background:#faf3e6; }
        .lc-cal td.out { background:#f6f1e8; opacity:.55; cursor:default; }
        .lc-cal td.today { box-shadow:inset 0 0 0 2px #DD5138; }
        .lc-cal td.pick { background:#fde9c8; }
        .lc-cal td .dn { font-size:12px; color:#6b4a22; line-height:1.3; }
        .lc-cal td.today .dn { color:#DD5138; font-weight:700; }
        .lc-p { font-size:11px; line-height:1.35; margin-top:1px; padding:0 4px; border-radius:3px; background:#F7E0BD; color:#4a3520; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .lc-p.ev { background:#e8dcc6; }
        .lc-p.part { opacity:.8; font-style:italic; }
        .lc-p.hol { font-weight:600; }
        .lc-cal td.holi { background:#fbe4de; }
        .lc-more { font-size:11px; color:#8a4b0f; padding:0 4px; }
        .lc-day { margin-top:8px; padding:8px 10px; background:#fff; border:1px solid #ecdcbc; border-radius:6px; font-size:13px; line-height:1.6; }

        .wkh { display:grid; grid-template-columns:repeat(7,minmax(0,1fr)); background:#f7ebd2; border:1px solid #ecdcbc; border-bottom:0; }
        .wkh div { text-align:center; padding:4px 0; font-size:12px; color:#6b4a22; border-right:1px solid #ecdcbc; } .wkh div.we { color:#b03a1f; }
        .wk { display:grid; grid-template-columns:repeat(7,minmax(0,1fr)); border-left:1px solid #ecdcbc; border-top:1px solid #ecdcbc; min-height:96px; cursor:pointer; }
        .wk .bg { border-right:1px solid #ecdcbc; border-bottom:1px solid #ecdcbc; background:#fff; }
        .wk .bg.we { background:#faf3e6; } .wk .bg.holi { background:#fbe4de; }
        .wk .bg.today { box-shadow:inset 0 0 0 2px #DD5138; } .wk .bg.pick { background:#fde9c8; }
        .wk .dn { z-index:1; pointer-events:none; font-size:12px; color:#6b4a22; padding:1px 4px; line-height:20px; white-space:nowrap; overflow:hidden; }
        .wk .dn.td { color:#DD5138; font-weight:700; }
        .wk .dn .hl { font-size:11px; border-radius:3px; padding:0 4px; line-height:16px; display:inline-block; vertical-align:top; margin-top:2px; }
        .wk .bar { z-index:2; pointer-events:auto; cursor:pointer; margin:1px 2px; padding:0 5px; font-size:11px; line-height:18px; border-radius:4px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .wk .bar.cl { margin-left:0; border-top-left-radius:0; border-bottom-left-radius:0; }
        .wk .bar.cr { margin-right:0; border-top-right-radius:0; border-bottom-right-radius:0; }
        .wk .bar.part { font-style:italic; opacity:.88; }
        .hd-help h4 { color:#6b4a22; margin:14px 0 6px; font-size:15px; }
        .hd-help li { margin-bottom:4px; line-height:1.55; }
        .hd-mask { position:fixed; inset:0; background:rgba(0,0,0,.45); z-index:2000; display:none; align-items:flex-start; justify-content:center; padding:40px 12px; overflow:auto; }
        .hd-mask.on { display:flex; }
        .hd-modal { background:#fff; width:720px; max-width:100%; border-radius:8px; }
        .hd-modal .mh { padding:12px 16px; background:#f3e3c4; font-weight:600; border-radius:8px 8px 0 0; display:flex; }
        .hd-modal .mh span.x { margin-left:auto; cursor:pointer; }
        .hd-modal .mb { padding:14px 18px; font-size:13px; color:#4a3520; }
        .hd-modal .mf { padding:10px 16px; text-align:right; border-top:1px solid #eee; }
    </style>
</head>
<body class="nav-sm"><!-- 側邊欄預設收起（使用者可用左上角摺疊鈕展開） -->
<div class="container body">
    <div class="main_container">
        <?php include '../partPage/sideAndTopBarMenu.html' ?>

        <div class="right_col" role="main" style="clear:both;">
            <div class="hd-wrap">
                <div class="hd-top">
                    <h2><i class="fa fa-home"></i> 首頁</h2>
                    <span class="hd-who" id="hdWho"></span>
                    <span class="hd-sp"></span>
                    <a class="hd-btn" id="hdCalBtn" href="../pages/calendar.php" style="display:none;"><i class="fa fa-calendar"></i> 行事曆</a>
                    <button class="hd-btn" id="hdRefresh"><i class="fa fa-refresh"></i> 重新整理</button>
                    <a class="hd-btn" href="dashboard.php" title="回到舊版首頁（行事曆＋員工特休）"><i class="fa fa-undo"></i> 舊版首頁</a>
                    <button class="hd-btn" id="btnPageHelp"><i class="fa fa-question-circle"></i> 使用說明</button>
                </div>
                <div class="hd-tabs" id="hdTabs"></div>
                <div id="hdPanes"><div class="hd-load">載入中…</div></div>
            </div>
        </div>
    </div>
</div>

<div class="hd-mask" id="helpUseMask"><div class="hd-modal">
    <div class="mh"><span><i class="fa fa-question-circle"></i> 首頁 使用說明</span><span class="x" onclick="document.getElementById('helpUseMask').classList.remove('on')">✕</span></div>
    <div class="mb hd-help">
        <h4>這個首頁是什麼</h4>
        <ul>
            <li>依<b>你所屬的部門</b>自動顯示相關資訊卡片（生管、業務、技術、生產、品管、管理課、總經理）。同時屬於多個部門的人，會看到所有相關部門的卡片，不重複。</li>
            <li>卡片分成幾個<b>頁中分頁</b>：公告與請假／交期與生產／品質／訂單與報價／請購（你沒有的分頁不會顯示）。只在切到該分頁時才載入，首頁開得比較快；系統會記住你上次看的分頁。</li>
            <li>每張卡片右上角的「前往」可直接進入完整頁面處理；卡片本身只是摘要（最多列前 10～14 筆）。</li>
        </ul>
        <h4>可以點的欄位（依你的權限）</h4>
        <ul>
            <li><b>BOM 號碼</b>：開啟 BOM 總表，只顯示那一張 BOM（需要 BOM 總表權限，沒有權限就只顯示文字）。</li>
            <li><b>訂單號碼</b>：開啟訂單追蹤並直接篩選該訂單（需要訂單追蹤權限）。</li>
            <li><b>料號</b>：開啟圖面查閱，看該料號的圖面與附件。</li>
        </ul>
        <h4>各項說明</h4>
        <ul>
            <li><b>請假與行事曆</b>：從<b>本週（週日起）</b>往後共 4 週，顯示各部門已核准的請假，（請假全公司公開），以及你看得到的行事曆事件（會議等，可見範圍與行事曆頁相同，沒有權限的事件不會出現）；可按「上週／下週」移動，點某一天在下方看當天完整名單（兼任兩個部門的人，在兩個部門都會出現）。</li>
            <li><b>BOM 表格</b>統一顯示：客戶、BOM、料號、數量、狀態（目前在第幾關、什麼狀態）。只算未結案的製令。</li>
            <li><b>可移轉到下一關</b>：目前製程檢驗已完成、等生管移轉的製令。<b>停留過久</b>：目前製程待驗或待移轉超過 3 天、外發加工中超過 14 天。<b>可出貨</b>：已完工扣掉已出貨與報廢後還能出的量（與快速出貨同一口徑）。</li>
            <li><b>公告・通知・聯絡單</b>：發給你、你的部門或全體的（近 30 天），未閱的紅點置頂；<b>沒有任何內容時這張卡片不會出現</b>。一般項目可直接按「已閱」；需要簽收或回覆的請按「前往」處理。</li>
            <li><b>請購品狀態</b>：一般人只看自己申請的未到貨請購；總經理看全公司。<b>員工特休</b>：你所屬部門每位同仁今年的特休，規則與請假系統相同。</li>
        </ul>
        <h4>設定與復原</h4>
        <ul>
            <li>指定誰使用這個首頁：<b>首頁設定</b>頁（個人或部門都可指定）。覺得不合用：在首頁設定改回原本的頁面即可；或點上方「舊版首頁」暫時回到行事曆＋特休頁。</li>
            <li>卡片的部門歸屬依「組織角色綁定」（品管部門、業務部門…）判定，換人或調部門自動跟著變。</li>
        </ul>
    </div>
    <div class="mf"><button class="hd-btn" onclick="document.getElementById('helpUseMask').classList.remove('on')">我知道了</button></div>
</div></div>

<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/fastclick.js"></script>
<script src="../../resource/js/nprogress.js"></script>
<script src="../../resource/js/custom.min.js"></script>
<?php
// 越南籍員工：載入越南文字典（引擎本身由側欄載入；其他人完全不載入）。生管/排程字典共用製程與 BOM 用語。
require_once '../../src/common/nationality_lib.php';
if (eg_ui_lang($db, (int)$_SESSION['id']) === 'vi') {
    foreach (['eg_i18n_packing.js', 'eg_i18n_schedule.js', 'eg_i18n_home.js'] as $__f) {
        echo '<script src="../../resource/js/' . $__f . '?v=' . @filemtime(__DIR__ . '/../../resource/js/' . $__f) . '"></script>' . "\n";
    }
}
?>
<script>
(function () {
    var API = '../../src/store/HomeDash_API.php';
    var BASE = '../../';
    var WIDE = { notice: 1, leave_status: 1, annual_leave: 1 };   // 內容多的卡片佔整列
    var calState = { start: '', dept: 0, pick: '' }, calData = null, calItems = [];
    var W = [], loaded = {}, curTab = '', seq = 0;

    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    function pad(n) { return (n < 10 ? '0' : '') + n; }
    // ── 越南文：組合字串逐段查字典（表格欄位、月曆條、明細）。非越南籍時全部原樣返回 ──
    var VI = (window.EG_UI_LANG === 'vi');
    function tv(s) { return (VI && window.EGI18N && EGI18N.t) ? EGI18N.t(s) : null; }
    function tk(text) {
        text = String(text == null ? '' : text);
        if (!VI || !/[一-鿿]/.test(text)) return text;
        var whole = tv(text.trim()); if (whole) return whole;
        return text.split(/(\s+|[\/／・、（）():：,，-])/).map(function (tok) { return (tok.trim() && /[一-鿿]/.test(tok)) ? (tv(tok) || tok) : tok; }).join('');
    }
    function kv(v) { return VI ? tk(String(v).replace(/(\d+)\s*人/, '$1 người')) : v; }
    var GRP_VI = { '生管': 'Quản lý SX', '業務': 'Kinh doanh', '技術': 'Kỹ thuật', '生產': 'Sản xuất', '品管': 'QC', '管理課': 'Phòng hành chính', '總經理': 'Tổng giám đốc', '管理員': 'Quản trị viên' };

    var kfState = {};                                   // 各卡片目前選到的數字卡（點同一張再點一次＝取消）
    function kpis(list, kf, extra) {
        if (!list || !list.length) return '';
        return '<div class="hd-kpis">' + list.map(function (k) {
            var can = k.key ? ' data-kf="' + esc(k.key) + '" title="' + esc(TX('點一下只看這一類，再點一次取消', 'Bấm để lọc, bấm lần nữa để bỏ')) + '"' : '';
            return '<div class="hd-kpi ' + esc(k.tone || '') + (k.key && k.key === kf ? ' sel' : '') + '"' + can + '><b>' + esc(kv(k.value)) + '</b><span>' + esc(tk(k.label)) + '</span></div>';
        }).join('') + (extra || '') + '</div>';
    }
    function myBlock(m) {                               // 我的請假天數：本月／本年（直式標籤＋大數字＋下方假別），靠右；年度病假／事假接近上限淺黃、超過淺紅
        if (!m) return '';
        function blk(o) {
            return '<div class="hd-myb"><div class="vt">' + esc(tk(o.t)) + '</div>' + o.c.map(function (c) {
                return '<div class="hd-myc ' + esc(c.s) + '"' + (c.tip ? ' title="' + esc(c.tip) + '"' : '') + '><b>' + esc(c.v) + ' ' + esc(TX('天', 'ngày')) + '</b><span>' + esc(tk(c.l)) + '</span></div>';
            }).join('') + '</div>';
        }
        return '<div class="hd-my">' + blk(m.m) + blk(m.y) + (m.can_set ? '<button class="hd-btn" id="hdLimBtn" title="設定病假、事假全年度上限（僅管理員）">上限設定</button>' : '') + '</div>';
    }
    function limPanel(m) {
        if (!m || !m.can_set || !calState.lim) return '';
        return '<div class="hd-mylim">病假上限 <input type="number" step="0.5" id="limSick" value="' + m.lim.sick + '"> 天　事假上限 <input type="number" step="0.5" id="limPer" value="' + m.lim.personal + '"> 天　達 <input type="number" step="1" id="limWarn" value="' + m.lim.warn + '"> % 顯示淺黃（超過上限顯示淺紅）　<button class="hd-btn" id="hdLimSave">儲存</button></div>';
    }
    function TX(zh, vi) { return (typeof VI !== 'undefined' && VI) ? vi : zh; }
    function cell(v) {
        if (v && typeof v === 'object') return '<a href="' + BASE + esc(v.h) + '" target="_blank" rel="noopener">' + esc(v.t) + '</a>';   // 後端依權限才會給 h
        var t = String(v == null ? '' : v);
        if (t === '特急') return '<span class="hd-tag e">特急</span>';
        if (t === '急件' || t === '急') return '<span class="hd-tag">' + esc(t) + '</span>';
        if (/^急件・|^特急・/.test(t)) return '<span class="hd-tag">' + esc(t.split('・')[0]) + '</span> ' + esc(tk(t.split('・').slice(1).join('・')));
        var z = tk(t);
        return z !== t ? '<span title="' + esc(t) + '">' + esc(z) + '</span>' : esc(t);
    }
    function table(cols, rows) {
        if (!rows || !rows.length) return '';
        var h = '<table class="hd-tbl"><thead><tr>' + cols.map(function (c) { return '<th>' + esc(tk(c)) + '</th>'; }).join('') + '</tr></thead><tbody>';
        rows.forEach(function (r) {
            var urg = '';
            r.forEach(function (v) { if (typeof v === 'string') { if (/^特急(・|$)/.test(v)) urg = 'urg e'; else if (!urg && /^(急件|急)(・|$)/.test(v)) urg = 'urg'; } });
            h += '<tr' + (urg ? ' class="' + urg + '"' : '') + '>' + r.map(function (v) { return '<td>' + cell(v) + '</td>'; }).join('') + '</tr>';
        });
        return h + '</tbody></table>';
    }

    /* ── 請假＋行事曆（本週起 4 週，週日為一週之始）── */
    function calEntries(d) {
        return ((calData.days || {})[d] || []).filter(function (e) { return !calState.dept || e.d.indexOf(calState.dept) >= 0; });
    }
    function dayDetail(ds) {
        var l = calEntries(ds), ev = (calData.events || {})[ds] || [], hol = (calData.hol || {})[ds] || [];
        return '<b>' + esc(ds.replace(/-/g, '.')) + '</b>　' + hol.map(function (x) { return '<span class="hd-tag' + (x.k === 's' ? ' e' : '') + '">' + esc((x.k === 'm' ? '補班・' : '假日・') + x.t) + '</span>'; }).join(' ')
            + '<div>請假：' + (l.length ? l.map(function (e) { return esc(e.n) + '（' + esc(tk(e.t)) + (e.h ? ' ' + esc(e.h) : '') + '）'; }).join('、') : esc(tk('沒有人請假'))) + '</div>'
            + '<div>行事曆：' + (ev.length ? ev.map(function (e) { return (e.h ? esc(e.h) + ' ' : '') + esc(e.t) + (e.c ? '（' + esc(tk(e.c)) + '）' : ''); }).join('、') : esc(tk('沒有事件'))) + '</div>';
    }
    function tc(hex) {                                   // 依底色亮度選字色（行事曆類別色可能很淺或很深）
        var m = /^#?([0-9a-f]{6})$/i.exec(String(hex || '')); if (!m) return '#4a3520';
        var n = parseInt(m[1], 16), r = n >> 16, g = (n >> 8) & 255, b = n & 255;
        return (r * 299 + g * 587 + b * 114) / 1000 > 180 ? '#4a3520' : '#fff';   // 中深色一律白字才清楚
    }
    function chip(cls, color, text, title) {
        var st = color ? ' style="background:' + esc(color) + ';color:' + tc(color) + ';"' : '';
        return '<div class="lc-p ' + cls + '"' + st + ' title="' + esc(title || text) + '">' + text + '</div>';
    }
    function fd(ds) { return ds.replace(/-/g, '.'); }
    function itemDetail(it) {                           // 點條時下方顯示完整內容
        var x = it.src, h = '';
        if (it.k === 'ev') {
            h = '<b>' + esc(x.t) + '</b>' + (x.c ? '　<span class="hd-tag" style="background:' + esc(x.k) + ';color:' + tc(x.k) + ';">' + esc(tk(x.c)) + '</span>' : '')
              + '<div>時間：' + fd(x.s) + (x.e !== x.s ? ' ～ ' + fd(x.e) : '') + (x.h ? ' ' + esc(x.h) : '　全天') + '</div>'
              + '<div>參與人員：' + (x.p && x.p.length ? x.p.map(esc).join('、') : '（未指定）') + '</div>'
              + (x.g && x.g.length ? '<div>廣播對象：' + x.g.map(esc).join('、') + '</div>' : '')
              + '<div style="white-space:pre-wrap;">內容：' + (x.r ? esc(x.r) : '（無）') + '</div>';
        } else if (it.k === 'hol') {
            h = '<b>' + esc(x.t) + '</b>　' + fd(x.s) + (x.e !== x.s ? ' ～ ' + fd(x.e) : '') + '　' + (x.m ? '補班日' : '假日');
        } else {
            var dn = (x.d || []).map(function (id) { var f = (calData.depts || []).filter(function (d) { return d.id == id; })[0]; return f ? f.name : ''; }).filter(Boolean).join('、');
            h = '<b>' + esc(x.n) + '</b>' + (dn ? '（' + esc(dn) + '）' : '') + '　' + esc(tk(x.t))
              + '<div>期間：' + fd(x.s) + (x.e !== x.s ? ' ～ ' + fd(x.e) : '') + (x.h ? '　' + esc(x.h) : '　整天') + '</div>';
        }
        return h;
    }
    function shiftDate(ds, n) { var p = ds.split('-'), d = new Date(+p[0], +p[1] - 1, +p[2] + n); return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
    function dIdx(ds) { var p = ds.split('-'); return Math.round((Date.UTC(+p[0], +p[1] - 1, +p[2]) - Date.UTC.apply(null, calStart())) / 86400000); }
    function calStart() { var p = calData.start.split('-'); return [+p[0], +p[1] - 1, +p[2]]; }
    function renderCal() {
        var c = calData, pick = calState.pick || c.today;
        var h = '<div class="lc-bar"><button class="hd-btn" data-lc="-7">‹ 上週</button><b>' + esc(c.start.slice(5).replace('-', '/')) + ' ～ ' + esc(c.end.slice(5).replace('-', '/')) + '</b><button class="hd-btn" data-lc="7">下週 ›</button>'
              + '<button class="hd-btn" data-lc="0">本週</button>'
              + '<span class="hd-note" style="margin:0;">請假全公司公開；其他事件依你在行事曆頁的可見範圍。顏色同行事曆頁，跨日整列顯示，非整天標出時段，假日整格淡紅</span></div>';
        h += '<div class="wkh">' + (VI ? ['CN', 'T2', 'T3', 'T4', 'T5', 'T6', 'T7'] : ['日', '一', '二', '三', '四', '五', '六']).map(function (w, i) { return '<div' + (i % 6 === 0 ? ' class="we"' : '') + '>' + w + '</div>'; }).join('') + '</div>';
        // 把請假與事件統一成「區間條」：事件在上、請假在下
        var items = [];
        (c.evs || []).forEach(function (e) { items.push({ i: items.length, src: e, k: 'ev', s: dIdx(e.s), e: dIdx(e.e), color: e.k, text: (e.h ? e.h + ' ' : '') + e.t, title: (e.h ? e.h + ' ' : '') + e.t + (e.c ? '（' + e.c + '）' : ''), part: false }); });
        (c.leaves || []).forEach(function (l) {
            if (calState.dept && l.d.indexOf(calState.dept) < 0) return;
            var t = l.n + '・' + tk(l.t) + (l.h ? ' ' + l.h : '');
            if (l.x && l.x.length) {
                // 連續請假只畫在上班日：不上班的日子（週六日、國定假日，依排班）切開，每一段各畫一條，點哪一條都看得到完整期間
                var off = {}; l.x.forEach(function (d) { off[dIdx(d)] = 1; });
                var a = Math.max(dIdx(l.s), 0), z = Math.min(dIdx(l.e), 27), run = null;
                for (var di = a; di <= z + 1; di++) {
                    if (di <= z && !off[di]) { if (run === null) run = di; continue; }
                    if (run !== null) { items.push({ i: items.length, src: l, k: 'lv', s: run, e: di - 1, color: c.leave_color, text: t, title: t, part: !!l.h }); run = null; }
                }
                return;
            }
            items.push({ i: items.length, src: l, k: 'lv', s: dIdx(l.s), e: dIdx(l.e), color: c.leave_color, text: t, title: t, part: !!l.h });
        });
        // 國定假日／補班日也畫成一條（像請假那樣顯示在日期下方），連續同名的日子併成一條
        var hk = Object.keys(c.hol || {}).sort(), hrun = null;
        function holFlush() { if (hrun) { items.push({ i: items.length, src: hrun, k: 'hol', s: dIdx(hrun.s), e: dIdx(hrun.e), color: hrun.c, text: (hrun.m ? tk('補班') + '・' : '') + tk(hrun.t), title: (hrun.m ? '補班日：' : '假日：') + hrun.t, part: false }); hrun = null; } }
        hk.forEach(function (d) {
            (c.hol[d] || []).forEach(function (x) {
                if (hrun && hrun.t === x.t && hrun.k === x.k && hrun.e === shiftDate(d, -1)) { hrun.e = d; return; }
                holFlush(); hrun = { s: d, e: d, t: x.t, k: x.k, c: x.c, m: x.k === 'm' };
            });
        });
        holFlush();
        calItems = items;
        for (var r = 0; r < 4; r++) {
            var lo = r * 7, hi = lo + 6, segs = [];
            items.forEach(function (it) {
                if (it.e < lo || it.s > hi) return;
                segs.push({ it: it, a: Math.max(it.s, lo) - lo, b: Math.min(it.e, hi) - lo, l: it.s < lo, r: it.e > hi });
            });
            // 排序規則與行事曆頁（FullCalendar）完全相同：事件與請假混在一起，先比「這一週可見的長度」（長的在上），
            // 再比開始時間（整天＝00:00 排在時段假前面，時段依時間早晚）；都一樣時假日 → 事件 → 請假
            var rk = { hol: 0, ev: 1, lv: 2 };
            function startKey(sg) {
                var h = sg.it.k === 'hol' ? '' : String(sg.it.k === 'lv' ? (sg.it.src.h || '') : (sg.it.src.h || ''));
                var m = /^(\d{1,2}):(\d{2})/.exec(h);
                return sg.it.s * 10000 + (m ? (+m[1]) * 60 + (+m[2]) : 0);
            }
            segs.sort(function (x, y) {
                return ((y.b - y.a) - (x.b - x.a)) || (startKey(x) - startKey(y)) || (rk[x.it.k] - rk[y.it.k]);
            });
            var lanes = [];                                   // 每條車道的 7 欄佔用情形（與 FullCalendar 一樣：依序放進第一條放得下的車道）
            segs.forEach(function (sg) {
                for (var i = 0; i < lanes.length; i++) {
                    var free = true; for (var q = sg.a; q <= sg.b; q++) if (lanes[i][q]) { free = false; break; }
                    if (free) { sg.lane = i; for (var q2 = sg.a; q2 <= sg.b; q2++) lanes[i][q2] = 1; return; }
                }
                sg.lane = lanes.length; var arr = []; for (var q3 = sg.a; q3 <= sg.b; q3++) arr[q3] = 1; lanes.push(arr);
            });
            var rows = lanes.length + 1;
            h += '<div class="wk" data-w="' + r + '" style="grid-template-rows:22px repeat(' + Math.max(lanes.length, 3) + ',20px) 4px;">';
            for (var w = 0; w < 7; w++) {
                var ds = shiftDate(c.start, r * 7 + w), hol = (c.hol || {})[ds] || [], dp = ds.split('-');
                var cls = (w % 6 === 0 ? 'we ' : '') + (hol.some(function (x) { return x.k === 's'; }) ? 'holi ' : '') + (ds === c.today ? 'today ' : '') + (ds === pick ? 'pick' : '');
                h += '<div class="bg ' + cls + '" data-day="' + ds + '" style="grid-column:' + (w + 1) + ';grid-row:1 / span ' + (Math.max(lanes.length, 3) + 2) + ';"></div>';
                h += '<div class="dn' + (ds === c.today ? ' td' : '') + '" style="grid-column:' + (w + 1) + ';grid-row:1;">' + (+dp[1]) + '/' + (+dp[2])
                   + '</div>';
            }
            segs.forEach(function (sg) {
                h += '<div class="bar' + (sg.it.part ? ' part' : '') + (sg.l ? ' cl' : '') + (sg.r ? ' cr' : '') + '" data-i="' + sg.it.i + '" style="grid-column:' + (sg.a + 1) + ' / ' + (sg.b + 2) + ';grid-row:' + (sg.lane + 2) + ';background:' + esc(sg.it.color) + ';color:' + tc(sg.it.color) + ';" title="' + esc(sg.it.title) + '">' + esc(sg.it.text) + '</div>';
            });
            h += '</div>';
        }
        return h + '<div class="lc-day" id="lcDay">' + dayDetail(pick) + '</div>';
    }
    function redrawCal() { $('#hdc-leave_status .hd-cb').html(kpis(calData.kpis, '', myBlock(calData.mine)) + limPanel(calData.mine) + renderCal()); }

    function render(key, d) {
        var h = kpis(d.kpis, d.kf);
        if (key === 'notice') {
            if (d.empty) { $('#hdc-notice').hide().addClass('empty'); checkPane('home'); return ''; }   // 沒有任何公告／通知／聯絡單就整張卡片不顯示
            $('#hdc-notice').show().removeClass('empty');
            (d.groups || []).forEach(function (g) {
                h += '<div class="hd-sub">' + esc(g.kind) + '</div>';
                g.items.forEach(function (n) {
                    h += '<div class="hd-nt' + (n.unread ? ' unread' : '') + '" data-id="' + n.id + '"><div class="t">'
                      + (n.unread ? '<span class="hd-dot"></span>' : '') + '<b>' + esc(VI && n.title_vi ? n.title_vi : n.title) + '</b>' + (VI && n.title_vi ? '<div class="s">' + esc(n.title) + '</div>' : '')
                      + '<div class="s">' + esc(n.date) + '　' + esc(n.creator) + ((VI && n.snippet_vi ? n.snippet_vi : n.snippet) ? '　' + esc(VI && n.snippet_vi ? n.snippet_vi : n.snippet) : '') + '</div></div>'
                      + (n.unread ? '<button class="hd-btn rd" data-read="' + n.id + '">已閱</button>' : '') + '</div>';
                });
            });
        } else if (key === 'leave_status') {
            calData = { kpis: d.kpis, start: d.cal.start, end: d.cal.end, days: d.cal.days, events: d.cal.events, leaves: d.cal.leaves, evs: d.cal.evs, hol: d.cal.hol, leave_color: d.cal.leave_color, depts: d.cal.depts, today: d.cal.today, mine: d.mine };
            calState.start = d.cal.start; calState.lim = !!(d.mine && d.mine.can_set);
            return kpis(d.kpis, '', myBlock(d.mine)) + limPanel(d.mine) + renderCal();
        } else if (key === 'annual_leave') {
            if (d.can_set) h += '<label class="hd-note" style="display:block;margin:0 0 6px;cursor:pointer;"><input type="checkbox" id="hdLeaveDetail"' + (d.detail_on ? ' checked' : '') + '> 顯示特休「已休／送審中／剩餘」，並讓「我的請假」分開顯示事假與特休（目前仍人工送假單，假別可能不正確，預設關閉；僅管理員看得到此選項）</label>';
            (d.tables || []).forEach(function (t) { h += '<div class="hd-sub">' + esc(t.dept) + '</div>' + (t.rows.length ? table(t.cols, t.rows) : '<div class="hd-empty">這個部門目前沒有在職人員</div>'); });
        } else if (d.rows && d.rows.length) {
            h += table(d.cols, d.rows);
        } else if (d.rows) {
            h += '<div class="hd-empty">目前沒有資料</div>';
        }
        if (d.more) h += '<div class="hd-more">…還有 ' + d.more + ' 筆，請按「前往」查看全部</div>';
        if (d.note) h += '<div class="hd-note">' + esc(d.note) + '</div>';
        return h;
    }

    function loadWidget(w, extra) {
        var $b = $('#hdc-' + w.key + ' .hd-cb');
        if (!$b.length) return;
        var my = ++seq; $b.data('seq', my);
        var ex = $.extend({}, extra || {}); if (kfState[w.key]) ex.kf = kfState[w.key];
        $.getJSON(API, $.extend({ action: 'widget', key: w.key }, ex)).done(function (d) {
            if ($b.data('seq') !== my) return;
            $b.html(d.ok ? render(w.key, d) : '<div class="hd-err">' + esc(d.error || '讀取失敗') + '</div>');
        }).fail(function () { $b.html('<div class="hd-err">這張卡片暫時讀不到資料</div>'); });
    }
    $(document).on('click', '.hd-kpi[data-kf]', function () {
        var $c = $(this).closest('.hd-card'); var key = ($c.attr('id') || '').replace('hdc-', '');
        var w = W.filter(function (x) { return x.key === key; })[0]; if (!w) return;
        var f = $(this).data('kf'); kfState[key] = (kfState[key] === f) ? '' : f;
        loadWidget(w, null);
    });
    function checkPane(t) {                          // 分頁內所有卡片都被隱藏（例如只有公告卡片且沒有公告）→ 分頁鈕也不顯示
        var $p = $('.hd-pane[data-pane="' + t + '"]');
        var any = $p.find('.hd-card').filter(function () { return !$(this).hasClass('empty'); }).length > 0;
        $('.hd-tab[data-tab="' + t + '"]').toggle(any);
    }
    function loadTab(t) {
        W.filter(function (w) { return w.tab === t; }).forEach(function (w) { loadWidget(w, w.key === 'leave_status' ? { start: calState.start } : null); });
    }
    function showTab(t) {
        curTab = t;
        $('.hd-tab').removeClass('on').filter('[data-tab="' + t + '"]').addClass('on');
        $('.hd-pane').removeClass('on').filter('[data-pane="' + t + '"]').addClass('on');
        try { localStorage.setItem('hd_tab', t); } catch (e) {}
        if (!loaded[t]) { loaded[t] = 1; loadTab(t); }          // 只在第一次開啟該分頁時才載入它的卡片
    }

    function boot() {
        $.getJSON(API, { action: 'boot' }).done(function (d) {
            if (!d.ok) { $('#hdPanes').html('<div class="hd-err">' + esc(d.error || '載入失敗') + '</div>'); return; }
            $('#hdWho').text(d.groups.length ? (VI ? 'Hiển thị theo bộ phận của bạn: ' + d.groups.map(function (g) { return GRP_VI[g] || g; }).join(', ') : '依你的部門顯示：' + d.groups.join('、')) : '');
            W = d.widgets;
            $('#hdCalBtn').toggle(!!d.cal_ok);          // 有行事曆頁權限才顯示按鈕
            var tabs = [], th = '', ph = '';
            Object.keys(d.tabs).forEach(function (t) {
                var ws = W.filter(function (w) { return w.tab === t; });
                if (!ws.length) return;
                tabs.push(t);
                th += '<button class="hd-tab" data-tab="' + t + '">' + esc(d.tabs[t]) + '</button>';
                ph += '<div class="hd-pane" data-pane="' + t + '"><div class="hd-grid">' + ws.map(function (w) {
                    return '<div class="hd-card' + (WIDE[w.key] ? ' wide' : '') + '" id="hdc-' + w.key + '"><div class="hd-ch"><i class="fa ' + esc(w.icon) + '"></i>' + esc(w.title)
                         + (w.link ? '<a class="hd-go" href="' + BASE + esc(w.link) + '">前往 <i class="fa fa-angle-right"></i></a>' : '')
                         + '</div><div class="hd-cb"><div class="hd-load">載入中…</div></div></div>';
                }).join('') + '</div></div>';
            });
            $('#hdTabs').html(th); $('#hdPanes').html(ph);
            var last = ''; try { last = localStorage.getItem('hd_tab') || ''; } catch (e) {}
            showTab(tabs.indexOf(last) >= 0 ? last : tabs[0]);
        }).fail(function () { $('#hdPanes').html('<div class="hd-err">首頁載入失敗，請重新整理</div>'); });
    }

    function refreshAll() { loaded = {}; loaded[curTab] = 1; loadTab(curTab); }   // 只重載目前分頁；其他分頁下次切過去時會重新載入

    $(document).on('click', '.hd-tab', function () { showTab($(this).data('tab')); });
    $(document).on('click', '[data-lc]', function () {
        var v = +$(this).data('lc');
        calState.pick = '';
        loadWidget({ key: 'leave_status' }, { start: v === 0 ? '' : shiftDate(calState.start, v) });
    });
    $(document).on('click', '.wk', function (ev) {            // 條與格子都可點：依游標 x 座標換算是這週的哪一天
        var r = this.getBoundingClientRect(), col = Math.min(6, Math.max(0, Math.floor((ev.clientX - r.left) / r.width * 7)));
        calState.pick = shiftDate(calState.start, (+$(this).data('w')) * 7 + col);
        $('.wk .bg.pick').removeClass('pick'); $('.wk .bg[data-day="' + calState.pick + '"]').addClass('pick');
        $('#lcDay').html(dayDetail(calState.pick));
    });
    $(document).on('click', '[data-read]', function () {
        var $btn = $(this), id = $btn.data('read');
        $btn.prop('disabled', true);
        $.post(API, { action: 'notice_read', id: id }, null, 'json').done(function () {
            loadWidget({ key: 'notice' });
        }).fail(function (x) {
            var m = (x.responseJSON && x.responseJSON.error) || '無法標示已閱';
            $btn.prop('disabled', false).replaceWith('<a class="hd-btn rd" href="' + BASE + 'views/liveEvent/notice_simple.php" title="' + esc(m) + '">前往處理</a>');
        });
    });

    $(document).on('click', '#hdLimBtn', function () { $('.hd-mylim').toggle(); });
    $(document).on('click', '#hdLimSave', function () {
        $.post(API, { action: 'set_leave_limits', sick: $('#limSick').val(), personal: $('#limPer').val(), warn: $('#limWarn').val() }).done(function (r) {
            if (r && r.ok) loadWidget(W.filter(function (w) { return w.key === 'leave_status'; })[0]); else alert((r && r.error) || '設定失敗');
        }).fail(function () { alert('設定失敗'); });
    });
    $(document).on('change', '#hdLeaveDetail', function () {
        var on = this.checked ? 1 : 0;
        $.post(API, { action: 'set_leave_detail', on: on }).done(function (r) {
            if (r && r.ok) { loadWidget(W.filter(function (w) { return w.key === 'annual_leave'; })[0]); loadWidget(W.filter(function (w) { return w.key === 'leave_status'; })[0]); }
            else alert((r && r.error) || '設定失敗');
        }).fail(function () { alert('設定失敗'); });
    });
    $(document).on('click', '.wk .bar', function (ev) {
        ev.stopPropagation();
        var it = calItems[+$(this).data('i')];
        if (it) $('#lcDay').html(itemDetail(it));
    });
    $('#hdRefresh').on('click', refreshAll);
    $('#btnPageHelp').on('click', function () { document.getElementById('helpUseMask').classList.add('on'); });
    setInterval(function () { if (!document.hidden) refreshAll(); }, 300000);       // 5 分鐘自動更新目前分頁（分頁在背景時不查）
    boot();
})();
</script>
</body>
</html>
