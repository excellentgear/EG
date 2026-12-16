<?php
/**
 * 整合首頁（home_dashboard.php）— 依登入者所屬部門自動顯示對應卡片（公告、請假、BOM、QC、訂單、報價、請購、特休…）
 * 資料全部由 src/store/HomeDash_API.php 逐張卡片載入（唯讀）；卡片登錄與查詢在 src/common/home_dash_lib.php。
 * 這是「新增」的首頁選項，不取代 dashboard.php／NN_dashboard.php：要用的部門或個人在
 * 「首頁設定」（views/admin/home_page_setting.php）指定即可，不滿意改回原本的頁面就恢復。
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
        .hd-top h2 { margin:0; font-size:20px; color:#4a3520; }
        .hd-who { font-size:13px; color:#8a6a45; }
        .hd-top .hd-sp { flex:1; }
        .hd-btn { height:30px; font-size:13px; padding:0 12px; border:1px solid #d98a33; border-radius:15px; background:#fff; color:#8a4b0f; cursor:pointer; text-decoration:none; display:inline-flex; align-items:center; gap:5px; }
        .hd-btn:hover { background:#d98a33; color:#fff; text-decoration:none; }
        .page-help-btn { height:30px; font-size:13px; padding:0 12px; border:1px solid #d98a33; border-radius:15px; background:#fff; color:#8a4b0f; cursor:pointer; }
        .page-help-btn:hover { background:#d98a33; color:#fff; }
        @media print { .page-help-btn, .hd-btn { display:none !important; } }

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
        .hd-kpi b { display:block; font-size:20px; line-height:1.2; }
        .hd-kpi span { font-size:12px; }
        .hd-kpi.ok   { background:#F7E0BD; }
        .hd-kpi.warn { background:#F0A24B; }
        .hd-kpi.bad  { background:#DD5138; color:#fff; }
        .hd-tbl { width:100%; border-collapse:collapse; table-layout:auto; }
        .hd-tbl th { background:#f7ebd2; color:#6b4a22; font-weight:600; padding:4px 6px; text-align:left; white-space:nowrap; border-bottom:1px solid #e3cfa8; font-size:12px; }
        .hd-tbl td { padding:4px 6px; border-bottom:1px solid #f0e4cc; vertical-align:top; line-height:1.4; }
        .hd-tbl td span, .hd-tbl td b { line-height:1.4; }          /* Gentelella 的 td span{line-height:28px} 會把列撐高 */
        .hd-tbl tr:last-child td { border-bottom:0; }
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
        .hd-dept { padding:5px 0; border-bottom:1px solid #f0e4cc; }
        .hd-dept:last-child { border-bottom:0; }
        .hd-dept b { color:#6b4a22; }
        .hd-sub { color:#6b4a22; font-weight:600; margin:8px 0 3px; }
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
<body class="nav-md">
<div class="container body">
    <div class="main_container">
        <?php include '../partPage/sideAndTopBarMenu.html' ?>

        <div class="right_col" role="main" style="clear:both;">
            <div class="hd-wrap">
                <div class="hd-top">
                    <h2><i class="fa fa-home"></i> 首頁</h2>
                    <span class="hd-who" id="hdWho"></span>
                    <span class="hd-sp"></span>
                    <a class="hd-btn" href="../pages/calendar.php"><i class="fa fa-calendar"></i> 行事曆</a>
                    <button class="hd-btn" id="hdRefresh"><i class="fa fa-refresh"></i> 重新整理</button>
                    <a class="hd-btn" href="dashboard.php" title="回到舊版首頁（行事曆＋員工特休）"><i class="fa fa-undo"></i> 舊版首頁</a>
                    <button class="page-help-btn" id="btnPageHelp"><i class="fa fa-question-circle"></i> 使用說明</button>
                </div>
                <div class="hd-grid" id="hdGrid"><div class="hd-load">載入中…</div></div>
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
            <li>卡片依<b>需要處理的急迫程度</b>由上往下排：公告 → 請假 → 已過交期／急件／即將到期 → 可移轉／QC／停留過久 → 可出貨 → 訂單／報價 → 請購 → 特休。</li>
            <li>每張卡片右上角的「前往」可直接進入完整頁面處理；卡片本身只是摘要（最多列前 10～14 筆）。</li>
        </ul>
        <h4>各項說明</h4>
        <ul>
            <li><b>公告</b>：發給你、你的部門或全體的公告（近 30 天），未閱的紅點置頂。一般公告可直接按「已閱」；需要簽收或回覆的請按「前往」到公告頁處理。</li>
            <li><b>請假狀況</b>：各部門今天與未來 7 天已核准的假（兼任兩個部門的人，在兩個部門都會出現）。</li>
            <li><b>BOM 交期／急件</b>：只算未結案的製令；「已過交期」「7 天內到期」依製令交期；急件／特急件取自製令的急件標記。</li>
            <li><b>可移轉到下一關</b>：目前製程檢驗已完成、等生管移轉的製令。<b>QC 檢驗狀態</b>：目前製程待驗的數量與今天／近 7 天已驗筆數。</li>
            <li><b>停留過久</b>：目前製程待驗或待移轉超過 3 天、外發加工中超過 14 天。<b>可出貨</b>：已完工扣掉已出貨與報廢後還能出的量（與快速出貨同一口徑）。</li>
            <li><b>報價未下訂</b>：近 90 天已核准、仍在有效期內、系統找不到對應訂單的報價。</li>
            <li><b>請購品狀態</b>：一般人只看自己申請的未到貨請購；總經理看全公司。</li>
            <li><b>員工特休</b>：顯示你所屬部門每位同仁今年的特休（同時有 3 個部門就顯示 3 張表），規則與請假系統相同。</li>
        </ul>
        <h4>設定與復原</h4>
        <ul>
            <li>指定誰使用這個首頁：<b>首頁設定</b>頁（個人或部門都可指定）。其他人完全不受影響，仍進原本的首頁。</li>
            <li>覺得不合用：在首頁設定改回原本的頁面即可；或點上方「舊版首頁」暫時回到行事曆＋特休頁。</li>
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
<script>
(function () {
    var API = '../../src/store/HomeDash_API.php';
    var BASE = '../../';
    var WIDE = { notice: 0, leave_status: 1, annual_leave: 1 };   // 內容多的卡片佔整列
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }

    function kpis(list) {
        if (!list || !list.length) return '';
        return '<div class="hd-kpis">' + list.map(function (k) {
            return '<div class="hd-kpi ' + esc(k.tone || '') + '"><b>' + esc(k.value) + '</b><span>' + esc(k.label) + '</span></div>';
        }).join('') + '</div>';
    }
    function cell(v) {
        var t = String(v == null ? '' : v);
        if (t === '特急') return '<span class="hd-tag e">特急</span>';
        if (t === '急件' || t === '急') return '<span class="hd-tag">' + esc(t) + '</span>';
        if (/^急件・|特急・/.test(t)) return '<span class="hd-tag">' + esc(t.split('・')[0]) + '</span> ' + esc(t.split('・').slice(1).join('・'));
        return esc(t);
    }
    function table(cols, rows) {
        if (!rows || !rows.length) return '';
        var h = '<table class="hd-tbl"><thead><tr>' + cols.map(function (c) { return '<th>' + esc(c) + '</th>'; }).join('') + '</tr></thead><tbody>';
        rows.forEach(function (r) { h += '<tr>' + r.map(function (v) { return '<td>' + cell(v) + '</td>'; }).join('') + '</tr>'; });
        return h + '</tbody></table>';
    }

    function render(key, d) {
        var h = kpis(d.kpis);
        if (key === 'notice') {
            (d.notices || []).forEach(function (n) {
                h += '<div class="hd-nt' + (n.unread ? ' unread' : '') + '" data-id="' + n.id + '"><div class="t">'
                  + (n.unread ? '<span class="hd-dot"></span>' : '') + '<b>' + esc(n.title) + '</b>'
                  + '<div class="s">' + esc(n.date) + '　' + esc(n.creator) + (n.snippet ? '　' + esc(n.snippet) : '') + '</div></div>'
                  + (n.unread ? '<button class="hd-btn rd" data-read="' + n.id + '">已閱</button>' : '') + '</div>';
            });
        } else if (key === 'leave_status') {
            (d.leave_depts || []).forEach(function (x) {
                h += '<div class="hd-dept"><b>' + esc(x.dept) + '</b>'
                  + (x.today.length ? '<div>今天：' + x.today.map(esc).join('、') + '</div>' : '')
                  + (x.soon.length ? '<div style="color:#8a6a45;">未來 7 天：' + x.soon.map(esc).join('、') + '</div>' : '') + '</div>';
            });
        } else if (key === 'annual_leave') {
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

    var seq = 0;
    function loadWidget(w) {
        var $b = $('#hdc-' + w.key + ' .hd-cb');
        var my = ++seq; $b.data('seq', my);
        $.getJSON(API, { action: 'widget', key: w.key }).done(function (d) {
            if ($b.data('seq') !== my) return;
            $b.html(d.ok ? render(w.key, d) : '<div class="hd-err">' + esc(d.error || '讀取失敗') + '</div>');
        }).fail(function () { $b.html('<div class="hd-err">這張卡片暫時讀不到資料</div>'); });
    }

    function boot() {
        $.getJSON(API, { action: 'boot' }).done(function (d) {
            if (!d.ok) { $('#hdGrid').html('<div class="hd-err">' + esc(d.error || '載入失敗') + '</div>'); return; }
            $('#hdWho').text(d.groups.length ? '依你的部門顯示：' + d.groups.join('、') : '');
            var html = '';
            d.widgets.forEach(function (w) {
                html += '<div class="hd-card' + (WIDE[w.key] ? ' wide' : '') + '" id="hdc-' + w.key + '"><div class="hd-ch"><i class="fa ' + esc(w.icon) + '"></i>' + esc(w.title)
                     + (w.link ? '<a class="hd-go" href="' + BASE + esc(w.link) + '">前往 <i class="fa fa-angle-right"></i></a>' : '')
                     + '</div><div class="hd-cb"><div class="hd-load">載入中…</div></div></div>';
            });
            $('#hdGrid').html(html);
            window.__hdWidgets = d.widgets;
            d.widgets.forEach(loadWidget);
        }).fail(function () { $('#hdGrid').html('<div class="hd-err">首頁載入失敗，請重新整理</div>'); });
    }

    function refreshAll() { (window.__hdWidgets || []).forEach(loadWidget); }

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

    $('#hdRefresh').on('click', refreshAll);
    $('#btnPageHelp').on('click', function () { document.getElementById('helpUseMask').classList.add('on'); });
    setInterval(function () { if (!document.hidden) refreshAll(); }, 300000);       // 5 分鐘自動更新（分頁在背景時不查）
    boot();
})();
</script>
</body>
</html>
