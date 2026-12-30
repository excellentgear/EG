<?php
/**
 * qa_abnormal_list.php — 品質異常處理單 清單（2-QA-01-01）
 * 建立：2026-09-18
 *
 * 這一頁是異常單的入口：查詢／開新單（客退 IR 來源、製程 BOM 來源）／進入處理頁／列印／管理員設定。
 * 單張的填寫與決策都在 qa_abnormal_form.php；不合格品管制記錄表(2-QA-01-03) 只唯讀顯示本模組的狀態。
 */
session_start();
if (!isset($_SESSION['userName'])) {
    $_SESSION['lastpage'] = "../../views/QA/qa_abnormal_list.php";
    header("Location:../../index.php");
    exit;
}
include_once '../../src/common/_config.php';
include_once '../../src/common/DBConnection.php';
include_once '../../src/common/qa_abnormal_lib.php';
include_once '../../src/common/asdoc_lib.php';

$db = (new DBConnection())->getPDO();
qab_ensure_schema($db);
$uid   = (int)($_SESSION['id'] ?? 0);
$perms = qab_perms($db, $uid);
if (empty($_SESSION['qab_csrf'])) $_SESSION['qab_csrf'] = bin2hex(random_bytes(16));
$CSRF = $_SESSION['qab_csrf'];
$asDoc = eg_asdoc_get($db, QAB_ASDOC_MODULE);
$asNo  = $asDoc ? eg_asdoc_no($asDoc) : '2-QA-01-01';
/* 最終裁示者的稱呼（管理員可在「設定 → 其他設定」指定部門；未指定時是「總經理」）——
   畫面上凡是提到裁示者一律用這個變數，不要再寫死（2026-09-29 使用者交辦）。
   **一定要在 $roleLabel 之前算**：原本寫在下面，裁示者本人登入時那個角色籤會變成
   「（最終裁示）」前面一片空白（未定義變數），2026-10-02 順手修掉。 */
$gmLabel = qab_gm_label($db);
$roleLabel = $perms['isAdmin'] ? '系統管理者' : ($perms['canAdmin'] ? '異常單管理員'
            : ($perms['canGm'] ? ($gmLabel . '（最終裁示）') : ($perms['canDecide'] ? '決策主管'
            : ($perms['canCreate'] ? '開單／填寫' : ($perms['canView'] ? '檢閱' : '無權限')))));
$thisYear = (int)date('Y');
$years = qab_years($db);               // 年度下拉只列真的有資料的年度（由新到舊）
/* 預設停在「最新有資料的那一年」（使用者要求）——今年還沒有任何單時，
   預設今年會看到空白清單，那看起來像資料不見了。今年仍留在選單裡可以切過去。 */
$defYear = $years ? (int)$years[0] : $thisYear;
if (!in_array($thisYear, $years, true)) array_unshift($years, $thisYear);
$backfillDays = qab_backfill_days($db);
$cats    = qab_cats($db, true);        // 工具列的類別篩選只列啟用中的
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>品質異常處理單</title>
    <link href="../../resource/css/bootstrap.css" rel="stylesheet">
    <link href="../../resource/css/font-awesome.css" rel="stylesheet">
    <link href="../../resource/css/nprogress.css" rel="stylesheet">
    <link href="../../resource/css/custom.css" rel="stylesheet">
    <style>
        #sidebar-menu { visibility: hidden; }
        :root{ --ink:#4A3524; --ink2:#6B4423; --cream:#FCF7F0; --sand:#F7E0BD; --amber:#F0A24B;
               --amber-d:#C77C1A; --coral:#DD5138; --line:#E4D3BC; }
        body { background:#F6F1EA; }
        .right_col .page-title { margin:8px 0 6px; overflow:hidden; clear:both; }
        .page-title h3 { color:var(--ink); margin:0; display:flex; align-items:center; gap:10px; flex-wrap:wrap; font-size:20px; }
        .page-help-btn { height:30px; font-size:13px; padding:0 12px; border:1px solid var(--amber-d);
                         border-radius:15px; background:#fff; color:var(--amber-d); }
        .page-help-btn:hover { background:var(--amber-d); color:#fff; }
        @media print { .page-help-btn, .toolbar { display:none !important; } }
        .as-tag,.role-tag { font-size:12px; background:var(--sand); color:var(--ink2); border-radius:10px; padding:2px 10px; font-weight:normal; }
        .role-tag { background:#EFE3CF; }
        .btn-warm { background:var(--amber); border:1px solid var(--amber-d); color:var(--ink); font-weight:bold; }
        .btn-warm:hover,.btn-warm:focus { background:var(--amber-d); color:#fff; }
        .btn-warm-o { background:#fff; border:1px solid var(--amber-d); color:var(--amber-d); }
        .btn-warm-o:hover { background:var(--sand); color:var(--ink); }
        .warm-panel { background:#fff; border:1px solid var(--line); border-radius:8px; padding:10px 12px; margin-bottom:10px; }
        .toolbar { display:flex; gap:8px; align-items:flex-end; flex-wrap:wrap; }
        .fg label { display:block; font-size:12px; color:#8a7560; margin-bottom:2px; }
        .fg input, .fg select { border:1px solid var(--line); border-radius:4px; padding:3px 6px; font-size:13px; height:30px; }
        .muted-help { font-size:12px; color:#8a7560; }
        .note-box { font-size:12px; color:var(--ink2); background:var(--cream); border:1px solid var(--line);
                    border-radius:6px; padding:7px 10px; margin-bottom:8px; line-height:1.7; }
        table.lst { width:100%; border-collapse:collapse; font-size:12.5px; background:#fff; table-layout:fixed; }
        table.lst th, table.lst td { border:1px solid var(--line); padding:4px 6px; vertical-align:top;
                                     overflow-wrap:break-word; word-break:break-word; }
        table.lst thead th { background:var(--sand); color:var(--ink2); text-align:center; position:sticky; top:0; z-index:2; }
        table.lst td.c { text-align:center; }
        table.lst tbody tr:hover { background:#FFFDF8; }
        table.lst td.ninfo { background:#FFFAF0; padding:3px 6px; line-height:1.55; }
        .nt { display:block; margin:1px 0; font-size:12px; color:var(--ink2); }
        .nt b { color:var(--ink); }
        .nt i { font-style:normal; padding:0 5px; border-radius:3px; background:#F7E0BD; color:#6b4a1f; }
        .nt-read i { background:#F0A24B; color:#fff; }
        .nt-acted i { background:#8a5a2b; color:#fff; }
        .nt-recalled { opacity:.65; text-decoration:line-through; } .nt-recalled i { background:#B8A58C; color:#fff; text-decoration:none; display:inline-block; }
        .cat-tabs { display:flex; flex-wrap:wrap; gap:4px; margin:6px 0 0; border-bottom:2px solid var(--line); }
        .cat-tab { border:1px solid var(--line); border-bottom:0; border-radius:6px 6px 0 0; background:var(--sand); color:var(--ink2);
                   padding:5px 12px; font-size:13px; cursor:pointer; line-height:18px; }
        .cat-tab .n { font-size:11px; margin-left:4px; opacity:.85; }
        .cat-tab.on { background:#fff; color:var(--ink); font-weight:bold; position:relative; top:2px; border-bottom:2px solid #fff; }
        .cat-tab.todo.on { background:var(--amber); color:#3b2a18; border-bottom-color:var(--amber); }
        .st-cat { background:#EFD9BF; color:#7a4a1e; }
        .lst-wrap { max-height:64vh; overflow:auto; border:1px solid var(--line); border-radius:6px; }
        .st { border-radius:11px; padding:1px 9px; font-size:11.5px; display:inline-block; line-height:18px; white-space:nowrap; }
        .st-closed { background:#EFE3CF; color:var(--ink2); }
        .st-reply  { background:var(--sand); color:var(--ink2); }
        .st-decide { background:var(--amber); color:#3b2a18; }
        .st-gm     { background:var(--coral); color:#fff; }
        .st-deduct { background:#F0A24B; color:#3b2a18; }
        .st-ready  { background:#DDEBD6; color:#2c5c2c; }
        .st-auto   { background:var(--sand); color:var(--ink2); }
        .st.st-s   { font-size:10.5px; padding:0 6px; line-height:17px; border-radius:8px; }
        .st-qcreview { background:#F0A24B; color:#3b2a18; white-space:normal; }
        .st-as     { background:#F0A24B; color:#3b2203; font-weight:bold; letter-spacing:.5px; }
        .st-split  { background:#EFD9BF; color:#7a4a1e; }
        /* 清單依類別分區顯示：每一區一條標題列（使用者交辦「清單也要依照不同類別分開顯示」） */
        table.lst tr.grp td { background:var(--sand); color:var(--ink2); font-weight:bold; padding:5px 8px;
                              position:sticky; top:26px; z-index:1; border-top:2px solid var(--amber-d); }
        table.lst tr.grp .gn { font-size:13.5px; }
        table.lst tr.grp .gx { font-weight:normal; font-size:11.5px; color:#8a7560; margin-left:8px; }
        .cat-tag { font-size:10.5px; border-radius:8px; padding:0 6px; line-height:17px; display:inline-block;
                   background:#EFE3CF; color:var(--ink2); }
        /* 最終裁示者的職級階梯：哪幾階被門檻涵蓋要一眼看得出來（使用者回報「只寫 3 階看不出是哪些職稱」） */
        .lvl-lad { margin-top:6px; border:1px solid var(--line); border-radius:6px; overflow:hidden; }
        .lvl-row { display:flex; align-items:flex-start; gap:8px; padding:4px 8px; font-size:12.5px; line-height:20px;
                   border-top:1px solid var(--line); }
        .lvl-row:first-child { border-top:0; }
        .lvl-row.on  { background:#FFF6E8; color:var(--ink2); }
        .lvl-row.off { background:#FAF7F2; color:#a2937f; }
        .lvl-k { flex:0 0 118px; font-weight:bold; }
        .lvl-v { flex:1; }
        .lvl-chk { flex:0 0 46px; text-align:right; font-size:11.5px; }
        .src { font-size:10.5px; border-radius:8px; padding:0 6px; line-height:17px; display:inline-block; }
        .src-IR  { background:var(--coral); color:#fff; }
        .src-BOM { background:var(--sand); color:var(--ink2); }
        .src-QC  { background:#EFE3CF; color:var(--ink2); }
        .m-mask { position:fixed; inset:0; background:rgba(74,53,36,.45); z-index:10300; display:none; }
        .m-box { position:absolute; left:50%; top:5vh; transform:translateX(-50%); background:#fff; border-radius:8px;
                 box-shadow:0 10px 30px rgba(0,0,0,.3); display:flex; flex-direction:column; max-height:90vh; }
        .m-hd { padding:10px 14px; border-bottom:1px solid var(--line); font-weight:bold; color:var(--ink2);
                display:flex; align-items:center; gap:10px; }
        .m-hd .x { margin-left:auto; cursor:pointer; color:#8a7560; }
        .m-bd { padding:12px 14px; overflow:auto; }
        .m-ft { padding:9px 14px; border-top:1px solid var(--line); text-align:right; }
        .fld label { display:block; font-size:12px; color:#8a7560; margin:0 0 2px; font-weight:normal; }
        .fld input, .fld select { width:100%; border:1px solid var(--line); border-radius:4px; padding:3px 6px; font-size:13px; }
        .fgrid { display:grid; grid-template-columns:repeat(auto-fill,minmax(210px,1fr)); gap:8px 12px; }
        .ac-list { position:fixed; z-index:10400; background:#fff; border:1px solid var(--line); border-radius:4px;
                   box-shadow:0 4px 14px rgba(120,90,50,.22); max-height:240px; overflow:auto; display:none; min-width:260px; }
        .ac-list div { padding:5px 10px; font-size:13px; cursor:pointer; border-bottom:1px solid #F3EADC; }
        .ac-list div:hover { background:var(--cream); }
        .ac-list .hit { color:var(--amber-d); font-weight:bold; }
        .tabs { display:flex; gap:6px; border-bottom:2px solid var(--line); margin-bottom:10px; flex-wrap:wrap; }
        .tabs button { border:1px solid var(--line); border-bottom:0; background:#F3EADC; color:var(--ink2);
                       border-radius:6px 6px 0 0; padding:5px 14px; font-size:13px; }
        .tabs button.on { background:#fff; color:var(--amber-d); font-weight:bold; }
        table.cfg { width:100%; border-collapse:collapse; font-size:12.5px; }
.cfg td.drag{cursor:grab;color:#c8a882;text-align:center;font-size:14px;user-select:none;}
.cfg tr.dragging{opacity:.45;}
.cfg tr.drop-before td{box-shadow:inset 0 2px 0 var(--amber-d);}
.cfg tr.drop-after td{box-shadow:inset 0 -2px 0 var(--amber-d);}
#cfgSaved{color:#7a8f5a;font-size:12px;margin-right:auto;}
.ask-pos{display:flex;flex-wrap:wrap;gap:4px 10px;}
.ask-pos label{font-weight:normal;margin:0;font-size:12px;}
.qk-sec{margin:10px 0;padding:8px 10px;border:1px solid var(--line);border-radius:6px;background:#fff;}
.qk-h{font-size:13px;font-weight:bold;color:var(--ink);margin-bottom:6px;}
.qk-h .muted-help{font-weight:normal;}
.qk-sw{display:flex;align-items:center;gap:8px;margin:0;font-weight:normal;}
.qk-sw input{width:auto;margin:0;}
.qk-chips{display:flex;flex-wrap:wrap;gap:6px;}
.qk-chip{display:inline-block;padding:3px 10px;border:1px solid var(--line);border-radius:14px;background:#fff;color:var(--ink2);font-size:12px;cursor:pointer;user-select:none;line-height:18px;}
.qk-chip:hover{background:var(--sand);}
.qk-chip.on{background:var(--amber-d);border-color:var(--amber-d);color:#fff;}
.qk-chip.x{cursor:default;background:var(--cream);}
.qk-chip.x b{cursor:pointer;margin-left:6px;color:#DD5138;}
.qk-act{border:1px solid var(--line);border-radius:6px;padding:8px;margin-bottom:8px;background:var(--cream);}
.qk-act.off{opacity:.6;}
.qk-act-top{display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-bottom:6px;}
.qk-act-top input[type=text]{width:140px;border:1px solid var(--line);border-radius:4px;padding:3px 6px;font-size:13px;}
.qk-act-top label{margin:0;font-weight:normal;font-size:12px;display:flex;align-items:center;gap:4px;}
.qk-act-top input[type=checkbox]{width:auto;margin:0;}
.qk-sub{font-size:12px;color:#8a7560;margin:6px 0 3px;}
.qk-pick{display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin-top:4px;}
.qk-pick select{border:1px solid var(--line);border-radius:4px;padding:3px 6px;font-size:12px;max-width:230px;}
        table.cfg th, table.cfg td { border:1px solid var(--line); padding:3px 6px; }
        table.cfg th { background:var(--cream); color:var(--ink2); font-weight:normal; text-align:center; }
        table.cfg input[type=text], table.cfg input[type=number], table.cfg select { width:100%; border:1px solid var(--line);
                       border-radius:3px; padding:1px 4px; font-size:12.5px; }
        table.cfg td.c { text-align:center; }
        .lv-in { padding-left:0; } .lv-in2 { padding-left:22px; } .lv-in3 { padding-left:44px; }
        /* 異常原因分類總覽（唯讀；維護一律開 EGCausePicker 的維護模式） */
        .cause-ov .ov-grid { display:flex; flex-wrap:wrap; gap:8px; }
        .cause-ov .ov-card { flex:1 1 220px; min-width:200px; border:1px solid var(--line); border-radius:8px;
                             background:#fff; padding:8px 10px; cursor:pointer; }
        .cause-ov .ov-card:hover { border-color:var(--amber-d); background:#FFFDF8; }
        .cause-ov .ov-h { font-weight:bold; color:var(--ink); border-bottom:1px solid var(--line);
                          padding-bottom:4px; margin-bottom:5px; }
        .cause-ov .ov-l2 { font-size:12.5px; color:var(--ink2); margin:4px 0 0; }
        .cause-ov .ov-l3 { display:flex; flex-wrap:wrap; gap:3px; margin:2px 0 4px 10px; }
        .cause-ov .ov-t { background:var(--cream); border:1px solid var(--line); border-radius:9px;
                          padding:0 6px; font-size:11.5px; line-height:18px; color:var(--ink2); }
        .cause-ov .ov-off { color:#9c8b76; border-style:dashed; }
        .cause-ov .ov-x { font-size:10.5px; color:#9c8b76; margin-left:4px; }
        .help-doc { font-size:13px; color:#5b3a1e; line-height:1.75; }
        .help-doc h4 { color:#8A5A2B; border-bottom:2px solid #F7E0BD; padding-bottom:3px; margin:14px 0 6px; font-size:15px; }
        .help-doc h4:first-child { margin-top:0; }
        .help-doc b { color:#8A5A2B; }
        .help-doc ul { margin:4px 0 8px; padding-left:20px; }
        .err { color:var(--coral); font-size:12px; margin-top:2px; }
    </style>
</head>
<body class="nav-sm">
<div class="container body">
<div class="main_container">
    <?php include '../partPage/sideAndTopBarMenu.html' ?>
    <div class="right_col" role="main">

        <div class="page-title">
            <h3><i class="fa fa-exclamation-triangle" style="color:var(--coral);"></i> 品質異常處理單
                <span class="as-tag"><?= htmlspecialchars($asNo) ?></span>
                <span class="role-tag">目前身分：<?= htmlspecialchars($roleLabel) ?></span>
                <a href="qa_abnormal_analysis.php" class="btn btn-default btn-sm" style="margin-left:auto;"
                   title="品質異常分析：柏拉圖／趨勢／COPQ／時效監控／重複發生偵測"><i class="fa fa-line-chart"></i> 品質異常分析</a>
                <a href="ncr_control_log.php" class="btn btn-default btn-sm"
                   title="切換到不合格品管制記錄表"><i class="fa fa-exchange"></i> 不合格品管制記錄表</a>
                <button id="btnPageHelp" class="page-help-btn"><i class="fa fa-question-circle"></i> 使用說明</button>
            </h3>
        </div>

        <?php if (!$perms['canView']): ?>
        <div class="warm-panel">您沒有品質異常處理單的檢視權限，請洽系統管理員指派角色。</div>
        <?php else: ?>

        <div class="warm-panel">
            <div class="toolbar">
                <div class="fg"><label>年度</label>
                    <select id="fYear">
                        <option value="">全部</option>
                        <?php foreach ($years as $y): ?>
                        <option value="<?= $y ?>" <?= $y === $defYear ? 'selected' : '' ?>><?= $y ?></option>
                        <?php endforeach; ?>
                    </select></div>
                <div class="fg"><label>月份</label>
                    <select id="fMonth"><option value="">全部</option>
                        <?php for ($m = 1; $m <= 12; $m++) echo '<option value="' . $m . '">' . $m . '月</option>'; ?>
                    </select></div>
                <div class="fg"><label>狀態</label>
                    <select id="fClosed"><option value="">全部</option><option value="0">未結案</option><option value="1">已結案</option></select></div>
                <div class="fg"><label>來源</label>
                    <select id="fSource"><option value="">全部</option>
                        <option value="IR">客退 (IR)</option><option value="BOM">製程 (製令)</option>
                        <option value="CS">客訴 (只綁客戶)</option><option value="QC">檢驗單</option></select></div>
                <div class="fg"><label>類別</label>
                    <select id="fCat"><option value="">全部（依類別分區顯示）</option>
                        <?php foreach ($cats as $c): ?>
                        <option value="<?= (int)$c['cat_id'] ?>"><?= htmlspecialchars($c['name']) ?><?= $c['suffix'] !== '' ? '（' . htmlspecialchars($c['suffix']) . '）' : '' ?></option>
                        <?php endforeach; ?>
                        <option value="none">未指定類別</option>
                    </select></div>
                <div class="fg" style="flex:1;min-width:200px;"><label>關鍵字（單號／製令／客退單／料號／客戶／現象／責任單位／報廢單號／開單人員）</label>
                    <input type="text" id="fKw" style="width:100%;"></div>
                <button class="btn btn-warm-o btn-sm" id="btnAsFilter" title="只看 AS 認證（稽核）製程的異常單；認證製程在「訂單追蹤 → 設定」維護"><b>AS</b> 認證製程</button>
                <button class="btn btn-warm btn-sm" id="btnSearch"><i class="fa fa-search"></i> 查詢</button>
                <button class="btn btn-warm-o btn-sm" id="btnMonthPrint"><i class="fa fa-print"></i> 批次月報列印</button>
                <?php if ($perms['canCreate']): ?>
                <button class="btn btn-warm btn-sm" id="btnNew"><i class="fa fa-plus"></i> 開立異常單</button>
                <?php endif; ?>
                <label class="fg" style="flex-direction:row;align-items:center;gap:4px;margin-bottom:0;" title="在每張單下方列出已發出的通知：誰、哪天、已通知／已讀／已回覆">
                    <input type="checkbox" id="fNotify" checked> 顯示通知資訊</label>
                <?php if ($perms['canAdmin']): ?>
                <label class="fg" style="flex-direction:row;align-items:center;gap:4px;margin-bottom:0;">
                    <input type="checkbox" id="fDeleted"> 顯示已刪除</label>
                <button class="btn btn-warm-o btn-sm" id="btnCfg"><i class="fa fa-cog"></i> 設定</button>
                <?php endif; ?>
            </div>
        </div>

        <div id="sumBox" class="note-box"></div>
        <div id="catTabs" class="cat-tabs"></div>
        <div class="lst-wrap">
            <table class="lst">
                <colgroup>
                    <col style="width:150px"><col style="width:76px"><col style="width:92px"><col style="width:96px"><col style="width:118px">
                    <col style="width:120px"><col><col style="width:130px"><col style="width:120px">
                    <col style="width:150px"><col style="width:96px">
                </colgroup>
                <thead><tr>
                    <th>異常單號</th><th>日期</th><th>開單人員</th><th>客戶</th><th>製令／客退單</th>
                    <th>料號</th><th>異常現象</th><th>製程/責任單位</th><th>最終處置</th>
                    <th>狀態</th><th>操作</th>
                </tr></thead>
                <tbody id="lstBody"><tr><td colspan="11" class="c">載入中…</td></tr></tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
    <?php include '../partPage/footer.html' ?>
</div>
</div>

<!-- 開新單 -->
<div class="m-mask" id="newMask">
    <div class="m-box" style="width:640px;">
        <div class="m-hd"><i class="fa fa-plus"></i> 開立品質異常處理單<span class="x" data-close="newMask">&times;</span></div>
        <div class="m-bd">
            <div class="note-box"><b>先選類別</b>——類別決定這張單一定要綁什麼，底下的欄位會跟著出現：<br>
                <span id="nCatRules"></span>
                <b>綁了製令</b>，扣款區才能自動帶入該製令的製程移轉金額；<b>客戶與料號</b>一律由綁到的來源自動帶出，不給手打。</div>
            <div class="fgrid">
                <div class="fld"><label>類別 <span style="color:var(--coral)">*</span>
                        <span class="muted-help">（清單依類別分區；可帶單號後綴詞）</span></label>
                    <select id="n_cat"><option value="">請選擇…</option>
                        <?php foreach ($cats as $c): ?>
                        <option value="<?= (int)$c['cat_id'] ?>"><?= htmlspecialchars($c['name']) ?><?= $c['suffix'] !== '' ? '（單號後綴 ' . htmlspecialchars($c['suffix']) . '）' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="muted-help" id="nCatBind"></div></div>
                <div class="fld"><label>填寫日期</label><input type="date" id="n_date"></div>
                <div class="fld" id="nIrBox" style="display:none;"><label>客退單號 (IR) <span style="color:var(--coral)" id="nIrReq">*</span>
                        <span class="muted-help">（要從清單選）</span></label>
                    <input type="text" id="n_ir" autocomplete="off" placeholder="輸入單號／客戶／料號搜尋">
                    <input type="hidden" id="n_ir_id"></div>
                <div class="fld" id="nBomBox"><label>製令編號 <span style="color:var(--coral)" id="nBomReq">*</span>
                        <span class="muted-help">（要從清單選）</span></label>
                    <input type="text" id="n_bom" autocomplete="off" placeholder="輸入製令／料號／客戶後從清單選"></div>
                <div class="fld" id="nClientBox"><label>客戶 <span id="nClientReq" style="color:var(--coral);display:none;">*</span>
                        <span class="muted-help" id="nClientHint">（由來源自動綁定）</span></label>
                    <input type="text" id="n_client" readonly style="background:#F5F0E8;">
                    <input type="hidden" id="n_client_id"></div>
                <div class="fld"><label>料號 <span class="muted-help">（由來源自動綁定）</span></label>
                    <input type="text" id="n_part" readonly style="background:#F5F0E8;"></div>
                <div class="fld"><label>批量</label><input type="number" id="n_batch"></div>
                <div class="fld"><label>檢驗數 <span class="muted-help" id="nSampleHint"></span></label><input type="number" id="n_insp"></div>
                <div class="fld"><label>不良數</label><input type="number" id="n_ng"></div>
            </div>
            <div class="fld" style="margin-top:8px;"><label>異常現象（可之後再補）</label>
                <textarea id="n_phe" rows="3" style="width:100%;border:1px solid var(--line);border-radius:4px;padding:4px 6px;"></textarea></div>
            <div id="newBf" class="note-box" style="display:none;border-color:var(--amber-d);background:#FFF6E8;"></div>
            <div class="err" id="newErr"></div>
        </div>
        <div class="m-ft">
            <button class="btn btn-default btn-sm" data-close="newMask">取消</button>
            <button class="btn btn-warm btn-sm" id="btnNewGo"><i class="fa fa-check"></i> 建立並開始填寫</button>
        </div>
    </div>
</div>

<?php if ($perms['canAdmin']): ?>
<!-- 設定 -->
<div class="m-mask" id="cfgMask">
    <div class="m-box" style="width:900px;">
        <div class="m-hd"><i class="fa fa-cog"></i> 品質異常處理單 設定<span class="x" data-close="cfgMask">&times;</span></div>
        <div class="m-bd">
            <div class="tabs">
                <button data-tab="abcat" class="on">異常單類別</button>
                <button data-tab="cause">異常原因分類</button>
                <button data-tab="disp">異常處置方式</button>
                <button data-tab="gm"><?= htmlspecialchars($gmLabel) ?>裁示</button>
                <button data-tab="dec">決策者</button>
                <button data-tab="qc">品管通知名單</button>
                <button data-tab="quick">雙層快速決策</button>
                <button data-tab="ask">相關單位意見</button>
                <button data-tab="etc">其他設定</button>
            </div>

            <div class="tabp" id="tab-abcat">
                <div class="note-box">開單時<b>必填</b>的類別（預設：IQC／FQC／製程不良／客訴／退貨），<b>清單會依類別分區顯示</b>。<br>
                    <b>一定要綁</b>：決定這一類的單開立時非綁不可的來源，可以複選——
                    <b>製令</b>（IQC／FQC／製程不良／退貨）、<b>客退單</b>(IR)（退貨）、<b>客戶</b>（客訴，直接綁客戶主檔）。
                    三個都不勾＝沿用舊規則（製令或客退單任一即可）。
                    <b>判定看的是這幾個勾選不是名稱</b>，所以類別改名、或自己新增類別都照樣有效；
                    前端擋下之後<b>後端會用同一組規則再擋一次</b>。<br>
                    <b>單號後綴詞</b>：填了之後這一類的單號會長成 <code>Q1150929001-IR</code>（只能用英文、數字與 <code>- _ .</code>，最多 10 字元；留空＝不加後綴）。
                    <b>單號本體與流水號全日共用一組、不分類別</b>，所以換類別時只會換後綴、流水號不變，
                    而且<b>已結案的單不會被改號</b>（紙本已經印出去了）。<br>
                    <b>報工NG自動開立</b>：勾起來的那一類就是報工累積NG自動開單時要歸入的類別（<b>只能勾一個</b>，勾了別列會自動取消；
                    那一類<b>一定要同時勾「製令」</b>，因為自動開單本來就是從某一張製令的某一站累積NG來的）。<br>
                    <b>線上檢驗NG自動開立</b>：品管在線上檢驗判定NG時，<b>系統全自動判定</b>要歸入哪一類（不會再跳窗讓品管自己選），分三種情境、各自獨立設定（各自<b>只能勾一個</b>，同一類可以同時身兼多種情境）：
                    <b>出貨檢驗</b>＝插出貨檢驗(SHIP)判定NG；<b>廠內製程</b>＝其餘檢驗時，該製程站登記的廠商是廠內加工廠商或完全沒登記廠商；<b>外包廠商</b>＝其餘檢驗時，該製程站登記的廠商是外包廠商（即一般認知的 IQC 進料檢驗）。
                    三種情境同樣一定要同時勾「製令」。<br>
                    <b>已經有單在用的類別不可刪除</b>，請改成取消「啟用」——既有的單仍看得到，新單不再出現這個選項。</div>
                <table class="cfg"><thead><tr><th style="width:28px"></th><th style="width:15%">名稱</th>
                    <th style="width:11%">單號後綴詞</th>
                    <th style="width:6%">綁製令</th><th style="width:7%">綁客退單</th><th style="width:6%">綁客戶</th>
                    <th style="width:9%">報工NG<br>自動開立</th>
                    <th style="width:8%" title="線上出貨檢驗(insp_kind=SHIP)判定NG">NG自動開立<br>：出貨檢驗</th>
                    <th style="width:8%" title="非出貨檢驗，該製程站廠商為廠內或未登記廠商">NG自動開立<br>：廠內製程</th>
                    <th style="width:8%" title="非出貨檢驗，該製程站廠商為外包（即IQC進料檢驗）">NG自動開立<br>：外包廠商</th>
                    <th style="width:5%">啟用</th><th style="width:8%">操作</th></tr></thead>
                    <tbody id="cfgAbCat" data-sortgrp="abcat"></tbody></table>
                <div style="margin-top:8px;display:flex;gap:6px;flex-wrap:wrap;">
                    <button class="btn btn-warm-o btn-sm" id="btnAbCatAdd"><i class="fa fa-plus"></i> 新增一個類別</button>
                    <span style="margin-left:auto;"></span>
                    <button class="btn btn-warm btn-sm" data-saveall="cat"><i class="fa fa-save"></i> 一鍵存檔（本頁全部）</button>
                </div>
            </div>

            <div class="tabp" id="tab-cause" style="display:none;">
                <div class="note-box">最多三層（例：<b>人 → 方法 → 程式</b>）。這一欄會延伸到之後的異常分析與報告，所以<b>沒有「其他」這個選項</b>。<br>
                    新增／修改／停用／排序／刪除<b>全部在「維護分類」裡面做</b>，操作方式與各表單挑選分類時<b>完全一樣</b>（逐層大方塊）：
                    點方塊進去下一層、<b>右上角的 ✎ 改這一個</b>、刪除在 ✎ 裡面。
                    <b>改名與刪除前會自動查「有沒有異常單／矯正單已經選了它」</b>；要刪除有單據在用的分類時，
                    會請你指定移轉到哪一個分類，按下去就把那些單據<b>全部自動移轉</b>再刪除。</div>
                <div style="margin:10px 0;display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    <button class="btn btn-warm btn-sm" id="btnCauseMgr"><i class="fa fa-sitemap"></i> 維護分類（逐層挑選畫面）</button>
                    <span class="muted-help">下方是目前的分類總覽（唯讀）；點任何一列也可以直接開啟維護畫面。</span>
                </div>
                <div id="causeOv" class="cause-ov"></div>
            </div>

            <div class="tabp" id="tab-disp" style="display:none;">
                <div class="note-box">紙本的「異常處置方式」勾選框。<b>「是報廢」「轉呈裁示」不是比對名稱而是這兩個旗標</b>——改名不會讓判定失效，但旗標一定要勾對：
                    勾「是報廢」的選項會讓這張單在結案時配發報廢單號；勾「轉呈裁示」的選項會在存檔時通知最終裁示者（<?= htmlspecialchars($gmLabel) ?>）。</div>
                <table class="cfg"><thead><tr><th style="width:28px"></th><th style="width:36%">名稱</th><th>是報廢</th><th>轉呈裁示</th><th>需矯正</th>
                    <th style="width:9%">啟用</th><th style="width:11%">操作</th></tr></thead>
                    <tbody id="cfgDisp" data-sortgrp="disp"></tbody></table>
                <div style="margin-top:8px;display:flex;gap:6px;flex-wrap:wrap;">
                    <button class="btn btn-warm-o btn-sm" data-optadd="disp"><i class="fa fa-plus"></i> 新增一個選項</button>
                    <span style="margin-left:auto;"></span>
                    <button class="btn btn-warm btn-sm" data-saveall="disp"><i class="fa fa-save"></i> 一鍵存檔（本頁全部）</button>
                </div>
            </div>

            <div class="tabp" id="tab-gm" style="display:none;">
                <div class="note-box">紙本最下方那一格「<?= htmlspecialchars($gmLabel) ?>裁示」的勾選框。<b>有裁示時以裁示為最終決策</b>（優先於主管的處置方式）。<br>
                    <b>誰可以裁示</b>在「其他設定 → 最終裁示者」指定。</div>
                <table class="cfg"><thead><tr><th style="width:28px"></th><th style="width:36%">名稱</th><th>是報廢</th><th>轉呈裁示</th><th>需矯正</th>
                    <th style="width:9%">啟用</th><th style="width:11%">操作</th></tr></thead>
                    <tbody id="cfgGm" data-sortgrp="gm"></tbody></table>
                <div style="margin-top:8px;display:flex;gap:6px;flex-wrap:wrap;">
                    <button class="btn btn-warm-o btn-sm" data-optadd="gm"><i class="fa fa-plus"></i> 新增一個選項</button>
                    <span style="margin-left:auto;"></span>
                    <button class="btn btn-warm btn-sm" data-saveall="gm"><i class="fa fa-save"></i> 一鍵存檔（本頁全部）</button>
                </div>
            </div>

            <div class="tabp" id="tab-dec" style="display:none;">
                <div class="note-box"><b>決策主管</b>＝填表人可以選來做處置判定的範圍（業務主管／品管主管…）。設定的是「部門＋職稱」，人員異動不必回來改。</div>
                <div class="note-box" id="cfgGmBox" style="border-color:var(--amber-d);background:#FFF6E8;"></div>
                <table class="cfg"><thead><tr><th style="width:28px"></th><th style="width:12%">類別</th><th style="width:21%">顯示名稱<br><span class="muted-help" style="font-weight:normal;">（自動＝部門＋職稱）</span></th><th style="width:19%">部門</th>
                    <th style="width:17%">職稱</th><th style="width:8%">含下轄</th><th style="width:7%">啟用</th><th style="width:10%">操作</th></tr></thead>
                    <tbody id="cfgDec" data-sortgrp="decider"></tbody></table>
                <div style="margin-top:8px;display:flex;gap:6px;flex-wrap:wrap;">
                    <button class="btn btn-warm-o btn-sm" data-decadd="decider"><i class="fa fa-plus"></i> 新增決策主管範圍</button>
                    <span style="margin-left:auto;"></span>
                    <button class="btn btn-warm btn-sm" data-saveall="decider"><i class="fa fa-save"></i> 一鍵存檔（本頁全部）</button>
                </div>
                <div id="decPeople" class="muted-help" style="margin-top:6px;"></div>
            </div>

            <div class="tabp" id="tab-qc" style="display:none;">
                <div class="note-box">報工NG累積自動開立異常單時，<b>決策者自動帶入品管主管</b>（沿用「決策者」分頁裡品管課那一列，不必在這裡另外設定）；
                    這裡設定的是<b>要通知哪幾位品管部門人員補充異常現象說明</b>——系統開單後會通知勾選的人，
                    <b>其中任何一位</b>補充說明並按「確認完成」，這張單才能送出主管決策（品管沒填完不會自動送決策）。
                    候選名單＝目前在職的品管部門人員；沒有勾選任何人時，單子會停在「待品管確認說明」，只能由異常單管理員在單張裡代為完成。</div>
                <div id="qcNotifyList" class="muted-help">載入中…</div>
                <div style="margin-top:10px;"><button class="btn btn-warm btn-sm" id="btnQcNotifySave"><i class="fa fa-save"></i> 儲存通知名單</button>
                    <span id="qcNotifySaved" class="muted-help" style="margin-left:8px;"></span></div>
                <hr>
                <div class="note-box"><b>異常原因額外可填人員</b>：勾選的人（或被指派角色 <code>qab_cause_edit</code> 者）可對<b>未結案的自動開立單</b>選／改「異常原因分類」。
                    這是額外放行，不會收回原本開單人、決策者、管理員的權限。候選＝全公司在職人員（一個職務一列）。</div>
                <input type="text" id="causeEditFilter" class="form-control input-sm" placeholder="輸入姓名／部門篩選" style="max-width:260px;margin-bottom:6px;" data-eg-skip>
                <div id="causeEditList" class="muted-help">載入中…</div>
                <div style="margin-top:10px;"><button class="btn btn-warm btn-sm" id="btnCauseEditSave"><i class="fa fa-save"></i> 儲存異常原因可填人員</button>
                    <span id="causeEditSaved" class="muted-help" style="margin-left:8px;"></span></div>
                <hr>
                <div class="note-box"><b>報廢後通知誰填扣款確認</b>：異常單決策含報廢（決策有更動也會再通知）時，系統會通知這裡勾選的人去填扣款確認。
                    <b>沒有勾選任何人時，通知整個生管部門</b>。候選＝生管部門與業務部門的在職人員。</div>
                <div id="deductNotifyList" class="muted-help">載入中…</div>
                <div style="margin-top:10px;"><button class="btn btn-warm btn-sm" id="btnDeductNotifySave"><i class="fa fa-save"></i> 儲存扣款通知對象</button>
                    <span id="deductNotifySaved" class="muted-help" style="margin-left:8px;"></span></div>
            </div>

            <div class="tabp" id="tab-quick" style="display:none;">
                <div class="note-box">品管檢驗 NG 後的<b>雙層快速決策</b>：<b>第一層裁決者</b>（品管部門人員）可直接裁決特採／重工／報廢，或<b>轉呈決策</b>給第二層。
                    <b>第二層</b>＝「決策者」分頁已設定的決策主管（不另設名單）；第二層請假或整天外出時，由品管檢驗表 2.0「異常單處置決策設定」的<b>次要決策者</b>代理。
                    同一張單的第一層與第二層<b>必須是不同人</b>。<br>
                    <b>目前這一頁只是設定</b>，總開關「NG儲存後自動開立」<b>預設關閉</b>；關閉時品管檢驗表 2.0 維持現有的「開立異常單」按鈕流程，完全不受影響。</div>
                <div class="qk-sec"><label class="qk-sw"><input type="checkbox" id="qkEnabled"> <b>品管檢驗 NG 儲存後自動開立異常單</b>
                    <span class="muted-help">（需先設定第一層裁決者與至少一個裁決項目）</span></label></div>
                <div class="qk-sec"><div class="qk-h">① 第一層裁決者<span class="muted-help">　只能選品管部門在職人員，可複選（點選切換）</span></div><div id="qkL1" class="qk-chips"></div></div>
                <div class="qk-sec"><div class="qk-h">② 第二層決策者<span class="muted-help">　從「決策者」分頁已設定的人員中選<b>一位</b>；必須與第一層不同人</span></div>
                    <div id="qkL2" class="qk-chips"></div>
                    <label class="qk-sw" style="margin-top:6px;display:block;"><input type="checkbox" id="qkL2Notify"> 第二層決策後，同步通知第一層裁決者 <span class="muted-help">（預設開啟）</span></label>
                    <div class="muted-help" style="margin-top:4px;">請假或整天外出時，由品管檢驗表 2.0「異常單處置決策設定」的次要決策者代理。</div></div>
                <div class="qk-sec"><div class="qk-h">③ 開放第一層直接決策的製程大類<span class="muted-help">　沒選的大類被驗出異常時，第二層先收到通知，可自己決策或轉回第一層</span></div><div id="qkPt" class="qk-chips"></div></div>
                <div class="qk-sec"><div class="qk-h">④ 第一層裁決項目與通知對象<span class="muted-help">　2026-12-30 起不再發裁決結果通知，只有「重工」會通知生管部門（下面的通知對象設定目前不使用）；「轉呈決策」是固定項目，一律通知第二層</span></div>
                    <div id="qkActs"></div>
                    <button class="btn btn-warm-o btn-sm" id="qkAdd" style="margin-top:6px;"><i class="fa fa-plus"></i> 新增裁決項目</button></div>
                <div class="qk-sec"><div class="qk-h">⑤ 圖面標註可選的料號附件類別<span class="muted-help">　品管在線上檢驗開立異常單、標註問題尺寸時，除了 BOM 圖面，也可從這些類別的料號附件挑圖（圖片／PDF）；點選切換</span></div>
                    <div id="qkMarkCats" class="qk-chips"></div>
                    <button class="btn btn-warm-o btn-sm" id="qkMarkSave" style="margin-top:6px;"><i class="fa fa-save"></i> 儲存可選類別</button> <span id="qkMarkSaved" class="muted-help"></span></div>
                <div style="margin-top:10px;display:flex;gap:6px;align-items:center;border-top:1px dashed var(--line);padding-top:10px;">
                    <span id="qkSaved" class="muted-help"></span><span style="margin-left:auto;"></span>
                    <button class="btn btn-warm btn-sm" id="qkSave"><i class="fa fa-save"></i> 儲存雙層快速決策設定</button>
                </div>
            </div>

            <div class="tabp" id="tab-ask" style="display:none;">
                <div class="note-box">處理頁的「相關單位意見」左側會列出這裡設定的部門，<b>勾起來就自動帶入該部門的預設回覆職稱</b>。
                    同一個部門可以設好幾個職稱（例：課長＋組長），<b>系統會通知這些人，其中一位回覆並簽章即可</b>；
                    沒有設定職稱的部門＝通知整個部門。<br>
                    <b>紙本欄位</b>：紙本 2-QA-01-01 的「相關單位意見」是<b>固定五格</b>（發生單位／技術／生管·採購／品保／業務），
                    所以要指定這個部門的意見要印在哪一格。<b>沒有指定的部門不會印在紙本上</b>（畫面上仍看得到）。
                    留空時系統會用「組織角色綁定」自動對應（技術→技術、生管→生管、採購→採購、品管→品保、業務→業務）。</div>
                <table class="cfg"><thead><tr><th style="width:24%">部門</th><th style="width:20%">紙本欄位</th>
                    <th>預設回覆職稱（可多選）</th><th style="width:10%">操作</th></tr></thead>
                    <tbody id="cfgAsk"></tbody></table>
                <div style="margin-top:8px;"><button class="btn btn-warm-o btn-sm" id="btnAskAdd"><i class="fa fa-plus"></i> 新增一個部門</button></div>
            </div>

            <div class="tabp" id="tab-etc" style="display:none;">
                <div class="fgrid">
                    <div class="fld"><label>扣款「加成」預設值（1.1＝總金額×110%）</label><input type="number" step="0.01" id="cfgRate"></div>
                    <div class="fld"><label>補資料天數（今日往前幾天以前算補資料）</label><input type="number" id="cfgBfDays"></div>
                    <div class="fld"><label>列印用圖章模板（一般簽章）</label>
                        <select id="cfgStampTpl" data-eg-skip><option value="0">系統預設（回墨印）</option></select></div>
                    <div class="fld"><label>相關單位意見的圖章模板</label>
                        <select id="cfgStampTplAsk" data-eg-skip><option value="0">同「一般簽章」</option></select></div>
                </div>
                <div class="muted-help" style="margin-top:4px;">加成：新開的單會帶這個值，單張仍可自行修改。<br>
                    <b>圖章模板</b>：這張表單一頁上有 <b>9 個簽章格</b>，圓章依規定是固定 91px（約 2.4cm）不縮小，
                    九個疊起來會把下面的欄位擠掉——<b>建議選「人員簽章(長方)」這類長方章</b>；
                    「相關單位意見」那五格格子最矮，可以再單獨指定一個更扁的模板。<br>
                    補資料天數：填寫日期在「今天往前這麼多天」以前的單，會多出「補登簽章」區，
                    由<b>異常單管理員</b>指定當時的簽章人員與印章日期（預設 10 天）。</div>
                <div style="margin-top:12px;border-top:1px dashed var(--line);padding-top:10px;">
                    <div class="note-box" style="margin-bottom:8px;"><b>最終裁示者</b>（原本固定是「總經理」）：
                        指定一個<b>部門</b>與<b>職級門檻</b>，該部門（<b>含下轄</b>）裡職級不低於門檻的主管
                        <b>任何一位都可以做最終裁示與簽章</b>，畫面與列印上的文字會自動變成「<b>○○主管</b>」
                        （例：技術課 → <b>技術課主管</b>），紙本簽章欄只印「簽章：」。<br>
                        <b>部門留空＝維持原本的做法</b>：裁示者是全站「組織角色綁定 → 最高核准人員」（總經理），文字也印「總經理」。<br>
                        部門名稱是<b>即時查</b>的，部門改名或主管換人都會自動跟著變，不必回來改這裡。<br>
                        <b>「N 階主管」是哪些職稱</b>由「員工管理 → 職級設定」維護，下方階梯會即時列出來；
                        改了部門或門檻<b>不必先存檔</b>，底下就會直接算出目前符合的人是誰。</div>
                    <div class="fgrid">
                        <div class="fld"><label>裁示部門</label>
                            <select id="cfgGmDept" data-eg-filter="輸入部門名稱篩選…"><option value="0">（不指定＝用全站最高核准人員「總經理」）</option></select></div>
                        <div class="fld"><label>職級門檻（含以上皆可簽）</label>
                            <!-- 選項由 renderGmCfg() 即時組出（要把每一階有哪些職稱寫進選項文字），
                                 這裡不放寫死的清單，免得跟職級設定對不起來 -->
                            <select id="cfgGmLevel" data-eg-skip></select></div>
                    </div>
                    <div class="lvl-lad" id="cfgGmLadder"></div>
                    <div class="muted-help" id="cfgGmPool" style="margin-top:6px;"></div>
                </div>
                <div style="margin-top:12px;border-top:1px dashed var(--line);padding-top:10px;">
                    <div class="fld"><label>AS 文件綁定（表頭表單名稱與頁尾編號由此推導）</label>
                        <div style="display:flex;gap:8px;align-items:center;">
                            <span id="asShow" class="as-tag"><?= htmlspecialchars($asNo) ?></span>
                            <button class="btn btn-warm-o btn-xs" id="btnAsPick"><i class="fa fa-link"></i> 選擇 AS 文件</button>
                        </div>
                    </div>
                </div>
                <div style="margin-top:12px;border-top:1px dashed var(--line);padding-top:10px;">
                    <div class="fld"><label>首頁批次月報列印標題（不綁 AS 文件，獨立設定）</label>
                        <input type="text" id="cfgListPrintTitle" maxlength="60">
                        <div class="muted-help">留空＝用預設標題「品質異常處理單彙總清單」</div></div>
                    <div class="muted-help" style="margin-top:2px;">首頁「批次列印」依年月印出的彙總清單用這個標題，跟上面的 AS 文件綁定無關；
                        列印出來的樣子是「大標題：本公司全名」→「YYYY.MM　這個標題」。</div>
                </div>
                <div style="margin-top:10px;"><button class="btn btn-warm btn-sm" id="btnSaveEtc"><i class="fa fa-save"></i> 儲存其他設定</button></div>
            </div>
        </div>
        <div class="m-ft"><span id="cfgSaved"></span>
            <button class="btn btn-default btn-sm" data-close="cfgMask">完成，關閉</button></div>
    </div>
</div>
<?php endif; ?>

<!-- 刪除／還原（只有異常單管理員；軟刪除，資料留著可查可還原） -->
<div class="m-mask" id="delMask">
    <div class="m-box" style="width:520px;">
        <div class="m-hd"><i class="fa fa-trash-o"></i> <span id="delTitle">刪除異常單</span><span class="x" data-close="delMask">&times;</span></div>
        <div class="m-bd">
            <div class="note-box" id="delNote"></div>
            <div class="fld"><label>原因 <span style="color:var(--coral)" id="delReq">*</span></label>
                <textarea id="delReason" rows="3"></textarea>
                <div class="muted-help">例：重複開單／料號填錯，已重開一張</div></div>
            <div class="fld" id="delPwWrap" style="display:none;">
                <label>操作確認密碼 <span style="color:var(--coral)">*</span></label>
                <input type="password" id="delPw" autocomplete="off">
                <div class="muted-help">這張單是系統自動開立的，刪除前要先輸入<b>全站管理員</b>的操作確認密碼——避免報工紀錄或線上檢驗紀錄還連著它，刪了造成資料前後不一致。</div>
            </div>
            <div class="err" id="delErr"></div>
        </div>
        <div class="m-ft">
            <button class="btn btn-default btn-sm" data-close="delMask">取消</button>
            <button class="btn btn-warm btn-sm" id="btnDelGo"><i class="fa fa-check"></i> 確定</button>
        </div>
    </div>
</div>

<!-- 批次月報列印（依年月，只有有資料的月份才給勾） -->
<div class="m-mask" id="mpMask">
    <div class="m-box" style="width:520px;">
        <div class="m-hd"><i class="fa fa-print"></i> 批次月報列印<span class="x" data-close="mpMask">&times;</span></div>
        <div class="m-bd">
            <div class="note-box">選一個年度，只有<b>真的有資料的月份</b>才能勾選；可以一次勾好幾個月，
                每個月各自印成一份獨立的彙總清單（排序最舊日期在最上面），逐份開視窗排隊列印。
                這份列印<b>不綁定 AS 文件編號</b>，標題可在「設定 → 其他設定」自訂。</div>
            <div class="fld"><label>年度</label>
                <select id="mpYear" style="width:160px;">
                    <?php foreach ($years as $y): ?>
                    <option value="<?= $y ?>" <?= $y === $defYear ? 'selected' : '' ?>><?= $y ?></option>
                    <?php endforeach; ?>
                </select></div>
            <div class="fld" style="margin-top:8px;"><label>月份（僅列出有資料的月份）</label>
                <div id="mpMonths" class="muted-help">載入中…</div>
            </div>
            <div class="err" id="mpErr"></div>
        </div>
        <div class="m-ft">
            <button class="btn btn-default btn-sm" data-close="mpMask">取消</button>
            <button class="btn btn-warm btn-sm" id="btnMpGo"><i class="fa fa-print"></i> 開始列印</button>
        </div>
    </div>
</div>

<!-- 使用說明（鐵律7） -->
<div class="m-mask" id="helpUseMask">
    <div class="m-box" style="width:820px;">
        <div class="m-hd"><i class="fa fa-question-circle"></i> 使用說明－品質異常處理單<span class="x" data-close="helpUseMask">&times;</span></div>
        <div class="m-bd help-doc">
            <h4>這一頁在做什麼</h4>
            <p>紙本 <b>2-QA-01-01 品質異常處理單</b> 的清單與入口。查詢舊單、開立新單、進入單張處理頁或直接列印。</p>
            <h4>操作步驟</h4>
            <ul>
                <li><b>開立異常單</b>：<b>先選類別，類別決定這張單一定要綁什麼</b>，底下的欄位會跟著出現——
                    <b>IQC／FQC／製程不良＝綁製令</b>、<b>客訴＝綁客戶</b>（直接從客戶主檔選一家）、<b>退貨＝綁客退單(IR)＋製令</b>。
                    <b>一律要從清單選到既有的單據或客戶</b>，只打字不選會被擋下（客戶、料號與扣款金額都是靠這個綁定帶出來的，
                    客戶只打名稱沒選主檔的話統計與對帳也會對不到這一張）；綁了來源之後<b>客戶與料號會自動帶、不給手打</b>，
                    <b>檢驗數</b>則依線上檢驗的抽樣規則自動建議。建立後自動跳到處理頁填其餘內容。
                    要綁什麼是管理員可以逐類調整的（設定 → 異常單類別）。</li>
                <li><b>報廢後業務回填「補做／不補」</b>：最終決策判定報廢時，系統會通知業務人員（報廢通知名單內的業務，沒設定就是整個業務部門＋原訂單的打單人員）；處理頁會出現「報廢後補做／不補」區塊，業務回填<b>補做幾 PCS（可加備註）</b>或<b>不補</b>。<b>被通知的人只要有一人回覆，其他人的通知就自動收回</b>。選「不補」→ BOM總覽（BOM／製程備註）、退貨追蹤（部門處理狀況）、訂單追蹤（業務備註）都會標出異常單號與「報廢不補」；選「補做」→ 自動在訂單追蹤建立一張訂單（<b>單價 0</b>，其餘沿用原訂單；原訂單以製令綁定的訂單判定，沒綁或綁多張無法判定時訂單編號顯示 <b>NA</b>，並要求業務填妥料號、製程、交貨日期才會建立）。補做訂單<b>不能直接刪除</b>：要刪除必須填寫原因，刪除後該異常單改顯示「報廢不補」。只對新判定報廢的單生效，不會回頭動既有已結案的單。</li>
                <li><b>右下角提醒</b>：清單頁右下角會列出<b>尚未決策</b>與<b>已處理但尚未結案</b>的張數（避免勾完處理忘了結案），以及等您回填補做的單；可按 × 先收起來。<b>結案前</b>：相關單位意見若有勾選卻還沒送出，或已送出但還有單位沒回覆，一律不能結案。</li>
                <li><b>從退貨追蹤開單</b>：退貨追蹤按「開立」會直接開啟本頁的開單畫面並自動帶入該客退單的資料。</li>
                <li><b>進入處理</b>：點該列「處理」。填寫、徵詢相關單位意見、決策、<?= htmlspecialchars($gmLabel) ?>裁示、扣款確認、結案都在那一頁。</li>
                <li><b>清單依類別分區顯示</b>（IQC／FQC／製程不良／客訴／退貨）：每一區上方有一條標題列，寫著這一類幾張、未結案幾張、單號後綴詞是什麼。
                    分區順序照管理員在「設定 → 異常單類別」排的順序；<b>類別功能上線前建立的舊單</b>會集中在最後的「未指定類別」區，請進單張處理頁補選。
                    上方的「類別」篩選可以只看某一類。</li>
                <li><b>列印</b>：點「列印」開出照紙本版面的正式表單（公司全名、表單名稱、AS 編號與版次都自動帶）；
                    <b>母單（已依決策拆成好幾張子單的原始單）列印時會自動一併開視窗列印每張子單</b>，子單本身也可以用自己的單號獨立列印。</li>
                <li><b>批次月報列印</b>：工具列「批次月報列印」→ 選年度 → 勾選要印的月份（<b>只有真的有資料的月份才能勾</b>）→
                    每個月各自印成一份獨立的彙總清單（<b>最舊日期在最上面</b>），逐份開視窗排隊列印。
                    這份列印<b>不綁定 AS 文件編號</b>，標題在下方「設定 → 其他設定」自訂；隱藏開單人員，印出總筆數／總檢驗數／總不良數／整體不良率。</li>
                <li>右上角<b>「不合格品管制記錄表」</b>按鈕可快速切換過去（該頁也有按鈕切回來）。</li>
            </ul>
            <h4>補舊資料</h4>
            <ul>
                <li>填寫日期在<b>今天往前 N 天（預設 10 天，可在設定調整）以前</b>的單，系統自動視為「補資料」。</li>
                <li>補資料的單在處理頁會多出<b>「補登簽章」</b>區：<b>只有「異常單管理員」</b>可以逐格指定
                    <b>當時是誰簽的、印章蓋哪一天</b>；人員清單依印章日期回推當時在職者（當時在職、現已離職的人也選得到）。</li>
                <li>補資料時的「相關單位意見」改成直接補登（填回覆人、回覆日期與內容），<b>不會發通知</b>。</li>
            </ul>
            <h4>刪除／還原</h4>
            <ul>
                <li>一般的單（異常單管理員開的）<b>只要有刪除原因即可刪除</b>（軟刪除，資料留著可還原）。</li>
                <li><b>系統自動開立的單（報工NG累積或線上檢驗NG自動判定）刪除要多一道防線</b>：
                    這種單背後還連著報工紀錄或線上檢驗紀錄，一般刪除容易讓那邊「看起來還開著一張已經不見的單」。
                    <b>只有系統管理員</b>可以刪，且要輸入<b>操作確認密碼</b>；刪除當下連著的報工紀錄／線上檢驗紀錄
                    會一併解除連結，重新變回「尚未歸入」／「待開立」，還原時也會把它們接回來（除非期間已被別張新單認領走）。</li>
            </ul>
            <h4>狀態怎麼判讀</h4>
            <ul>
                <li><b>待品管確認說明</b>：只有自動開立（報工累積NG觸發）的單才會有這個狀態——決策者已自動帶入品管主管，
                    但要等「品管通知名單」裡的任何一位補充異常現象說明並按「確認完成」，才能往下送決策；<b>不會自動送決策</b>。</li>
                <li><b>等待單位回覆</b>：已送出徵詢、對方還沒回。<b>待決策</b>：還沒勾處置方式也沒有裁示——
                    如果這張單有指定決策者（表頭「決策者」欄），狀態徽章下方會另起一行小字顯示決策者的部門與姓名；
                    <b>單子一送到這個狀態（自動開立單品管確認完成、或人工開單指定/換了決策者）系統會自動通知該決策者</b>，
                    沒指定決策者時不會加註也不會發通知。</li>
                <li><b>待<?= htmlspecialchars($gmLabel) ?>裁示</b>：主管勾了「整批轉呈<?= htmlspecialchars($gmLabel) ?>裁示」（獨立開關，不是處置方式清單裡的選項）但還沒裁示。
                    <b>扣款確認中</b>：要扣款但還沒核准。<b>可結案</b>：該做的都做完了。</li>
                <li><b>已拆分為 N 張</b>：主管或<?= htmlspecialchars($gmLabel) ?>決策時勾選超過一項（例如同一批NG部分特採、部分重工、部分報廢），
                    系統依填入的數量自動拆成 N 張子單，各自獨立結案（含報廢子單自動配發報廐單號）；
                    原始單本身不再需要決策，點進去可以看到每張子單的連結。</li>
            </ul>
            <h4>設定（限管理員）</h4>
            <ul>
                <li><b>異常原因分類</b>：最多三層。按「維護分類」開啟的畫面<b>和填表時挑分類的畫面一模一樣</b>——
                    點方塊進去下一層、<b>右上角 ✎</b> 改這一個（名稱、停用、排序，<b>刪除也在 ✎ 裡面</b>）、<b>＋</b> 新增。
                    改名／刪除前會自動查「有沒有異常單、矯正單已經選了它」並列出單號；
                    要刪除有單據在用的分類時，會請你選一個移轉對象，按下去就<b>把那些單據全部自動移轉</b>再刪除。
                    只是想讓它不再出現在新單上，請用<b>停用</b>（既有單仍看得到）。</li>
                <li><b>異常單類別</b>：開單時必填的類別（預設 IQC／FQC／製程不良／客訴／退貨）。每一類可逐項勾選
                    <b>「一定要綁」什麼</b>——製令／客退單(IR)／客戶，可以複選；預設是
                    <b>IQC・FQC・製程不良＝綁製令</b>、<b>客訴＝綁客戶</b>、<b>退貨＝綁客退單＋製令</b>，三個都不勾＝沿用舊規則（製令或客退單任一即可）。
                    也可以設<b>單號後綴詞</b>（例 -IR，這一類的單號會變成 <code>Q1150929001-IR</code>），
                    並指定<b>哪一類是報工NG自動開立要歸入的</b>（只能勾一個，而且一定要同時勾「製令」；判定看旗標不看名稱，所以改名不會讓自動開單失效）。
                    <b>已經有單在用的類別不可刪除</b>，請改成取消「啟用」。</li>
                <li><b>異常處置方式／<?= htmlspecialchars($gmLabel) ?>裁示</b>：選項可增修；「是報廢」旗標決定結案時要不要配發報廢單號，「轉呈裁示」旗標決定要不要通知最終裁示者。</li>
                <li><b>決策者</b>：設定可以做處置判定的「部門＋職稱」範圍。
                    <b>最終裁示者不在這裡設定</b>，在「其他設定 → 最終裁示者」——指定一個<b>部門＋職級門檻</b>，
                    該部門（含下轄）裡職級不低於門檻的主管<b>任何一位都可以裁示與簽章</b>，畫面與紙本的文字會自動變成「○○主管」。
                    部門留空時則自動套用全站「組織角色綁定 → 最高核准人員」（總經理），
                    要換人請到<a href="../admin/org_role_setting.php" target="_blank" style="color:#b5762a;">組織角色綁定設定</a>改一次，全站表單一起跟著換。</li>
                <li><b>品管通知名單</b>：勾選要通知的品管部門人員，報工NG累積自動開立異常單時會通知他們補充異常現象說明；
                    <b>任何一位</b>完成確認即可送決策，不必每個人都確認。決策者自動＝品管主管沿用「決策者」分頁裡品管課那一列，不必另外設定。</li>
                <li><b>其他設定</b>：<b>最終裁示者（部門＋職級門檻）</b>、扣款加成預設值、<b>補資料天數</b>、AS 文件綁定、<b>首頁批次月報列印標題</b>（供上面「批次月報列印」用，跟 AS 文件綁定無關）。</li>
                <li>每個設定分頁右下角都有<b>「一鍵存檔（本頁全部）」</b>，不必一列一列按「存」；
                    有任何一列填錯會整批不儲存並告訴你是第幾列（不會只存一半）。
                    決策者的<b>顯示名稱是自動的</b>＝「部門＋職稱」，部門或職稱改名時跟著變，不會留舊名稱。</li>
            </ul>
            <h4>權限角色</h4>
            <ul>
                <li><b>開單／填寫</b>：品管或業務部門成員，或指派 <code>qab_fill</code>。<b>檢閱</b>：<code>qab_view</code>。</li>
                <li><b>決策主管</b>：落在設定的決策者範圍內，或 <code>qab_decide</code>。<b>最終裁示者（<?= htmlspecialchars($gmLabel) ?>）</b>：「其他設定 → 最終裁示者」指定的部門＋職級門檻範圍內的主管（未指定時為全站最高核准人員）／<code>qab_gm</code>。</li>
                <li><b>扣款填寫</b>：生管或業務部門，或 <code>qab_deduct_fill</code>；<b>扣款核准</b>：會計部門，或 <code>qab_deduct_approve</code>。</li>
                <li><b>管理員</b>：<code>qab_admin</code>（代碼表與設定）。管理者固定擁有全部權限。</li>
            </ul>
        </div>
        <div class="m-ft"><button class="btn btn-default btn-sm" data-close="helpUseMask">關閉</button></div>
    </div>
</div>

<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/fastclick.js"></script>
<script src="../../resource/js/nprogress.js"></script>
<script src="../../resource/js/custom.min.js"></script>
<script src="../../resource/js/eg_input_rules.js?v=<?= @filemtime(__DIR__ . '/../../resource/js/eg_input_rules.js') ?>"></script>
<script src="../../resource/js/eg_date_fmt.js?v=<?= @filemtime(__DIR__ . '/../../resource/js/eg_date_fmt.js') ?>"></script>
<script src="../../resource/js/eg_asdoc_picker.js?v=<?= @filemtime(__DIR__ . '/../../resource/js/eg_asdoc_picker.js') ?>"></script>
<!-- 異常原因分類的維護畫面＝各表單挑選用的那一套逐層方塊（共用元件，禁止本頁自刻） -->
<script src="../../resource/js/eg_cause_picker.js?v=<?= @filemtime(__DIR__ . '/../../resource/js/eg_cause_picker.js') ?>"></script>
<script>
var API = '../../src/store/QaAbnormal_API.php';
var CSRF = '<?= $CSRF ?>';
var CAN_ADMIN = <?= $perms['canAdmin'] ? 'true' : 'false' ?>;
var IS_ADMIN = <?= $perms['isAdmin'] ? 'true' : 'false' ?>;  // 全站管理員（刪除自動開立的單需要這個身分＋操作確認密碼）
var BF_DAYS = <?= (int)$backfillDays ?>;
var N_BOM_OK = false;           // 開新單的製令欄位現在的值是不是「從清單選到的」
function nSuggestSample(){
    var q = parseInt($('#n_batch').val(), 10);
    if (!(q > 0)) { $('#nSampleHint').text(''); return; }
    $.get(API, { action:'suggest_sample', qty:q }, function(res){
        if (!res || !res.success) return;
        var sug = Number(res.sample) || 0;
        $('#nSampleHint').text(sug ? ('（抽樣規則建議 ' + sug + ' 件）') : '');
        if (sug && !$('#n_insp').val()) $('#n_insp').val(sug);   // 空的才自動帶，不蓋掉人填的
    }, 'json');
}
$(document).on('change', '#n_batch', nSuggestSample);
$(document).on('input', '#n_bom', function(){ N_BOM_OK = false; });
var CFG = null, DEPTS = [], POSITIONS = [];
var CATS = <?= json_encode(qab_cats($db, false), JSON_UNESCAPED_UNICODE) ?>;   // 異常單類別（含停用，舊單指到停用類別時標題才不會空白）
var GM_LABEL = <?= json_encode($gmLabel, JSON_UNESCAPED_UNICODE) ?>;
var POS_LEVELS = <?= json_encode(qab_pos_level_names($db), JSON_UNESCAPED_UNICODE) ?>;   // 職級階梯：哪些職稱算第幾階

function esc(s){ return $('<div>').text(s == null ? '' : s).html(); }
function dispDate(s){ try { return window.egFmtDate ? egFmtDate(s) : (s || ''); } catch(e){ return s || ''; } }
/* 來源小籤的文字（CS＝客訴，只綁客戶沒有客退單也沒有製令）——新增來源一定要補進這裡，
   不補的話會掉進最後那個預設值顯示成別的來源，看起來像資料錯了 */
function srcLabel(t){
    return t === 'IR' ? '客退' : (t === 'BOM' ? '製程' : (t === 'CS' ? '客訴' : (t === 'QC' ? '檢驗' : (t || ''))));
}
/* 最終處置依結果上色（固定暖色盤：報廢＝特急紅、重工＝急件橙、其他如特採＝淺琥珀）；顏色不是唯一資訊，文字照留 */
function finalChips(r){
    var items = (r.final && r.final.items) || [];
    if (!items.length) return esc(r.final_label || '');
    var sty = { scrap:'background:#DD5138;color:#fff;', rework:'background:#F0A24B;color:#4a2a08;', other:'background:#F7E0BD;color:#7a4a1e;' };
    return items.map(function(it){
        return '<span class="st st-s" style="' + (sty[it.kind] || sty.other) + '">' + esc(it.name) + '</span>';
    }).join(' ');
}
function openMask(id){ $('#' + id).show(); }
function closeMask(id){ $('#' + id).hide(); }
$(document).on('click', '[data-close]', function(){ closeMask($(this).data('close')); });

function post(action, data, cb, errCb){
    data = data || {}; data.action = action; data.csrf = CSRF;
    $.post(API, data, function(res){
        if (!res || !res.success) {
            var m = (res && res.message) || '操作失敗';
            if (errCb) errCb(m); else alert(m);
            return;
        }
        if (cb) cb(res);
    }, 'json').fail(function(){ if (errCb) errCb('連線失敗'); else alert('連線失敗'); });
}

/* ───────── 清單 ───────── */
var AS_ONLY = false;
$(document).on('click', '#btnAsFilter', function(){
    AS_ONLY = !AS_ONLY;
    $(this).toggleClass('btn-warm', AS_ONLY).toggleClass('btn-warm-o', !AS_ONLY);
    load();
});
var ROW_HTML = null, LIST_ROWS = [], CUR_TAB = 'todo';
function load(){
    $('#lstBody').html('<tr><td colspan="11" class="c">載入中…</td></tr>');
    $.get(API, { action:'list', year:$('#fYear').val(), month:$('#fMonth').val(),
                 closed:$('#fClosed').val(), source:$('#fSource').val(), cat:$('#fCat').val(),
                 kw:$('#fKw').val(), as:AS_ONLY ? 1 : '',
                 deleted:$('#fDeleted').prop('checked') ? 1 : '' }, function(res){
        if (!res || !res.success) { $('#lstBody').html('<tr><td colspan="11" class="c">' + esc((res && res.message) || '載入失敗') + '</td></tr>'); return; }
        var rows = res.rows || [];
        syncYears(res.years);
        var del = $('#fDeleted').prop('checked');
        var open = rows.filter(function(r){ return !Number(r.is_closed); }).length;
        var scrap = rows.filter(function(r){ return r.scrap_no; }).length;
        $('#sumBox').html(del
            ? ('已刪除 <b>' + rows.length + '</b> 張（資料仍留著，可還原）')
            : ('共 <b>' + rows.length + '</b> 張　未結案 <b>' + open + '</b> 張　已配發報廢單號 <b>' + scrap + '</b> 張'));
        CATS = res.cats || CATS;
        ROW_HTML = (function(r){
            var inCatTab = (CUR_TAB !== 'todo') && !$('#fDeleted').prop('checked');
            var bomIr = (r.bom_no ? esc(r.bom_no) : '') + (r.ir_no ? ((r.bom_no ? '<br>' : '') + esc(r.ir_no)) : '');
            /* 類別分頁內：與分頁名稱相同（或已包含在分頁名稱裡）的標籤、以及「製程」來源標籤（製令欄已看得出來）不重複顯示 */
            var hideSrc = inCatTab && (catNameOf(r).indexOf(srcLabel(r.source_type)) >= 0 || srcLabel(r.source_type) === '製程');
            var l1 = (hideSrc ? '' : '<span class="src src-' + esc(r.source_type) + '">' + srcLabel(r.source_type) + '</span> ')
                   + (inCatTab ? '' : '<span class="st st-s st-cat" title="異常單類別">' + esc(catNameOf(r)) + '</span>')
                   + (Number(r.is_as) === 1 ? ' <span class="st st-s st-as" title="AS 認證製程：' + esc(r.as_name || '') + '">AS</span>' : '');
            var l2 = (Number(r.quick_mode) === 1 ? '<span class="st st-s st-auto" title="品管檢驗2.0 自動開立，走雙層快速決策">快速決策</span>' : '')
                   + (Number(r.vendor_pending) === 1 ? ' <span class="st st-s st-gm" style="background:#DD5138;color:#fff;" title="該製程站沒有登記廠商，已通知生管補登">廠商待補</span>' : '');
            var l3 = (r.src_qc_form_id && r.qc_bom_ing_fid ? '<a class="qc-rec-link" target="_blank" href="../QC/inspection_entry_v2.php?popup=1&bom_ing_fid=' + encodeURIComponent(r.qc_bom_ing_fid) + '&view_form=' + encodeURIComponent(r.src_qc_form_id) + '" title="開啟品管檢驗表 2.0 的這筆檢驗紀錄"><i class="fa fa-external-link"></i> 檢驗紀錄</a>' : '');
            var tagLines = [l1.trim(), l2.trim(), l3].filter(function(x){ return x; });
            var info = $('#fNotify').prop('checked') && !$('#fDeleted').prop('checked');
            var RS = info ? ' rowspan="2"' : '';
            return '<tr' + (info ? ' class="nrow1"' : '') + '>'
                + '<td' + RS + ' class="c"><b style="white-space:nowrap;">' + esc(r.abnormal_order_no) + '</b>'
                    + (tagLines.length ? '<br>' + tagLines.join('<br>') : '')
                    + '</td>'
                + '<td' + RS + ' class="c">' + esc(dispDate(r.fill_date || r.occurrence_date)) + '</td>'
                + '<td' + RS + '>' + esc(r.created_name || '') + (Number(r.auto_opened) === 1 ? '<br><span class="st st-auto">系統自動</span>' : '') + '</td>'
                + '<td' + RS + '>' + esc(r.client_name) + '</td>'
                + '<td' + RS + '>' + bomIr + '</td>'
                + '<td>' + (r.part_no ? '<a href="#" class="pv-open" data-pk="' + esc(r.part_d_id || '') + '" data-no="' + esc(r.part_no) + '" title="開啟圖面">' + esc(r.part_no) + '</a>' : '') + '</td>'
                + '<td>' + esc((r.abnormal_phenomenon || '').substring(0, 60)) + '</td>'
                + '<td' + RS + '>' + esc(r.responsible_unit) + '</td>'
                + '<td' + RS + '>' + finalChips(r) + (r.scrap_no ? '<br><span class="st st-gm">' + esc(r.scrap_no) + '</span>' : '') + '</td>'
                + '<td' + RS + ' class="c"><span class="st st-' + r.status.code + '">' + esc(r.status.label) + '</span>'
                    + (r.status.decider ? '<br><span class="muted-help" style="font-size:10.5px;white-space:normal;">' + esc(r.status.decider.label) + '</span>' : '')
                    + (Number(r.is_closed) === 1 && r.closed_at ? '<div class="muted-help" style="font-size:10.5px;line-height:1.25;margin-top:0;white-space:normal;">' + esc(r.closed_name || '') + ' 結案<br>' + esc(dispDate(r.closed_at)) + ' ' + esc(String(r.closed_at).substring(11, 16)) + '</div>' : '')
                + '</td>'
                + '<td' + RS + ' class="c">'
                + (r.deleted_at
                    ? ('<span class="muted-help">' + esc(dispDate(r.deleted_at)) + ' 由 ' + esc(r.deleted_name || '') + ' 刪除</span>'
                       + (CAN_ADMIN ? ' <button class="btn btn-warm btn-xs act-restore" data-id="' + r.id + '" data-no="' + esc(r.abnormal_order_no) + '">還原</button>' : ''))
                    : ('<a href="qa_abnormal_form.php?id=' + r.id + '" class="btn btn-warm-o btn-xs">處理</a> '
                       + '<a href="qa_abnormal_form.php?id=' + r.id + '&view=1" target="_blank" rel="noopener" class="btn btn-warm-o btn-xs" title="檢視（異常單格式、只列重點，不能修改）"><i class="fa fa-eye"></i> 檢視</a> '
                       + '<a href="qa_abnormal_print.php?id=' + r.id + '&auto=1" target="_blank" class="btn btn-warm-o btn-xs" title="開啟列印預覽"><i class="fa fa-print"></i></a>'
                       + (CAN_ADMIN ? ' <button class="btn btn-warm-o btn-xs act-del" data-id="' + r.id + '" data-no="' + esc(r.abnormal_order_no) + '" data-auto="' + Number(r.auto_opened) + '"><i class="fa fa-trash-o"></i></button>' : '')))
                + '</td></tr>'
                + (info ? ('<tr class="nrow2"><td colspan="2" class="ninfo" data-id="' + r.id + '">' + notifyHtml(r.id) + '</td></tr>') : '');
        });
        LIST_ROWS = rows;
        renderTabs();
        loadNotify(rows);
    }, 'json').fail(function(){ $('#lstBody').html('<tr><td colspan="11" class="c">連線失敗</td></tr>'); });
}
/* 類別名稱（列上標示用）：沒有類別的舊單一律標「未指定類別」，不混進某一類 */
function catNameOf(r){
    var k = Number(r.cat_id) || 0;
    if (!k) return '未指定類別';
    var cr = (CATS || []).filter(function(c){ return Number(c.cat_id) === k; })[0];
    return cr ? cr.name : (r.cat_name || ('類別 #' + k));
}
/* 頁內分頁：第一頁＝尚未處理（未結案、未拆分）的單，依類別分區並在每列標類別；
   其餘每個類別一頁（依管理員設定的類別排序），沒有資料的類別不顯示；沒有類別的舊單排最後。
   顯示已刪除時沒有「處理狀態」可言，第一頁改成「全部已刪除」。 */
function renderTabs(){
    var del = $('#fDeleted').prop('checked');
    var todo = del ? LIST_ROWS : LIST_ROWS.filter(function(r){
        var c = r.status && r.status.code; return !Number(r.is_closed) && c !== 'closed' && c !== 'split'; });
    var order = (CATS || []).map(function(c){ return Number(c.cat_id); });
    var by = {}, keys = [];
    LIST_ROWS.forEach(function(r){ var k = Number(r.cat_id) || 0; if (!by[k]) { by[k] = []; keys.push(k); } by[k].push(r); });
    keys.sort(function(a, b){
        if (a === 0) return 1; if (b === 0) return -1;
        var ia = order.indexOf(a), ib = order.indexOf(b); return (ia < 0 ? 9999 : ia) - (ib < 0 ? 9999 : ib);
    });
    var tabs = [{ id:'todo', label:(del ? '全部已刪除' : '尚未處理'), n:todo.length, cls:'todo' }];
    keys.forEach(function(k){
        tabs.push({ id:'c' + k, label:catNameOf(by[k][0]), n:by[k].length, cls:'' });
    });
    if (!tabs.some(function(t){ return t.id === CUR_TAB; })) CUR_TAB = 'todo';
    $('#catTabs').html(tabs.map(function(t){
        return '<div class="cat-tab ' + t.cls + (t.id === CUR_TAB ? ' on' : '') + '" data-tab="' + t.id + '">' + esc(t.label)
             + '<span class="n">(' + t.n + ')</span></div>';
    }).join(''));
    var h;
    if (CUR_TAB === 'todo') {
        h = todo.length ? groupByCat(todo, ROW_HTML)
                        : '<tr><td colspan="11" class="c">' + (LIST_ROWS.length ? '沒有尚未處理的異常單' : '沒有符合條件的異常單') + '</td></tr>';
    } else {
        var k = Number(CUR_TAB.substring(1));
        h = (by[k] || []).map(ROW_HTML).join('');
    }
    $('#lstBody').html(h);
    if (LIST_RESTORE) {   // 從處理頁回來：回到離開時的分頁與捲動位置（只還原一次）
        var rs = LIST_RESTORE; LIST_RESTORE = null;
        $('.lst-wrap').scrollTop(rs.wrap || 0);
        window.scrollTo(0, rs.win || 0);
    } else {
        $('.lst-wrap').scrollTop(0);
    }
}
/* 通知資訊（勾選「顯示通知資訊」時才查；唯讀，查不到不影響清單） */
var NOTIFY_MAP = {}, NOTIFY_SEQ = 0;
function notifyHtml(id){
    var l = NOTIFY_MAP[id];
    if (l === undefined) return '<span class="muted-help">載入通知資訊…</span>';
    if (l === null) return '<span class="muted-help">通知資訊載入失敗，請重新整理</span>';
    if (!l.length) return '<span class="muted-help">尚無通知紀錄</span>';
    /* 同標籤、同日期、同狀態的人合併成一行（人名用「、」串接） */
    var groups = [], idx = {};
    l.forEach(function(x){
        var k = [x.label, x.date, x.status, x.state].join('|');
        if (idx[k] === undefined) { idx[k] = groups.length; groups.push({ label:x.label, date:x.date, status:x.status, state:x.state, names:[] }); }
        if (groups[idx[k]].names.indexOf(x.name) < 0) groups[idx[k]].names.push(x.name);
    });
    return groups.map(function(g){
        return '<span class="nt nt-' + esc(g.state) + '"><b>' + esc(g.label) + '</b> ' + esc(g.names.join('、')) + ' ' + esc(g.date) + ' <i>' + esc(g.status) + '</i></span>';
    }).join('');
}
function loadNotify(rows){
    if (!$('#fNotify').prop('checked') || $('#fDeleted').prop('checked') || !rows.length) return;
    var seq = ++NOTIFY_SEQ;
    $.post(API, { action:'notify_info', csrf:CSRF, ids: rows.map(function(r){ return Number(r.id); }) }, function(res){
        if (seq !== NOTIFY_SEQ) return;
        var info = (res && res.success && res.info) || {};
        if (!res || !res.success) { rows.forEach(function(r){ if (NOTIFY_MAP[r.id] === undefined) NOTIFY_MAP[r.id] = null; }); }
        else rows.forEach(function(r){ NOTIFY_MAP[r.id] = info[r.id] || []; });
        $('#lstBody td.ninfo').each(function(){ $(this).html(notifyHtml($(this).data('id'))); });
    }, 'json').fail(function(){
        rows.forEach(function(r){ if (NOTIFY_MAP[r.id] === undefined) NOTIFY_MAP[r.id] = null; });
        $('#lstBody td.ninfo').each(function(){ $(this).html(notifyHtml($(this).data('id'))); });
    });
}
/* 清單位置記憶（sessionStorage，壞掉或被停用時不影響清單運作） */
var LIST_STATE_KEY = 'qab_list_state', LIST_RESTORE = null;
function listStateSave(){
    try { sessionStorage.setItem(LIST_STATE_KEY, JSON.stringify({ tab:CUR_TAB, wrap:$('.lst-wrap').scrollTop() || 0, win:window.pageYOffset || 0, t:Date.now() })); } catch(e){}
}
function listStateLoad(){
    try {
        var s = JSON.parse(sessionStorage.getItem(LIST_STATE_KEY) || 'null');
        sessionStorage.removeItem(LIST_STATE_KEY);
        if (s && s.tab && (Date.now() - Number(s.t || 0)) < 6 * 3600 * 1000) { CUR_TAB = String(s.tab); LIST_RESTORE = s; }
    } catch(e){}
}
$(document).on('click', '.cat-tab', function(){ CUR_TAB = String($(this).data('tab')); LIST_RESTORE = null; renderTabs(); });
$(document).on('click', '#lstBody a[href^="qa_abnormal_form.php"], #lstBody a.btn[href^="qa_abnormal_print.php"]', listStateSave);
/* 用瀏覽器上一頁回來時頁面可能是舊的快取畫面（新開的單不會出現在「尚未處理」）→ 重新載入清單並回到原位置 */
window.addEventListener('pageshow', function(ev){
    if (ev.persisted) { listStateLoad(); load(); }
});
/* 依類別分區：每一區一條標題列（類別名稱＋張數＋未結案數＋單號後綴詞）。
   分區順序照管理員設定的排序，沒有類別的舊單一律排在最後獨立一區——
   **不要把它們混進某一類**，那會讓使用者以為它們已經分好類了。 */
function groupByCat(rows, rowHtml){
    var order = (CATS || []).map(function(c){ return Number(c.cat_id); });
    var buckets = {}, seen = [];
    rows.forEach(function(r){
        var k = Number(r.cat_id) || 0;
        if (!buckets[k]) { buckets[k] = []; seen.push(k); }
        buckets[k].push(r);
    });
    seen.sort(function(a, b){
        if (a === 0) return 1;            // 未指定類別永遠排最後
        if (b === 0) return -1;
        var ia = order.indexOf(a), ib = order.indexOf(b);
        return (ia < 0 ? 9999 : ia) - (ib < 0 ? 9999 : ib);
    });
    var h = '';
    seen.forEach(function(k){
        var list = buckets[k];
        var cr = (CATS || []).filter(function(c){ return Number(c.cat_id) === k; })[0];
        var nm = k === 0 ? '未指定類別' : (cr ? cr.name : (list[0].cat_name || ('類別 #' + k)));
        var open = list.filter(function(r){ return !Number(r.is_closed); }).length;
        h += '<tr class="grp"><td colspan="11">'
           + '<span class="gn">' + esc(nm) + '</span>'
           + '<span class="gx">' + list.length + ' 張'
           + (open ? ('　未結案 ' + open + ' 張') : '')
           + (cr && cr.suffix ? ('　單號後綴 ' + esc(cr.suffix)) : '')
           + (cr && cr.bind_label ? ('　' + esc(cr.bind_label)) : '')
           + (cr && !Number(cr.is_active) ? '　（此類別已停用）' : '')
           + (k === 0 ? '　這些單是類別功能上線前建立的，請進單張處理頁補選類別' : '')
           + '</span></td></tr>';
        h += list.map(rowHtml).join('');
    });
    return h;
}
/* 年度下拉只列真的有資料的年度；後端每次都回最新的一份，這裡只在內容不同時重畫 */
function syncYears(years){
    if (!years || !years.length) return;
    var cur = $('#fYear').val();
    var have = $('#fYear option').map(function(){ return this.value; }).get().filter(function(v){ return v !== ''; }).join(',');
    if (have === years.join(',')) return;
    $('#fYear').html('<option value="">全部</option>' + years.map(function(y){
        return '<option value="' + y + '"' + (String(y) === String(cur) ? ' selected' : '') + '>' + y + '</option>'; }).join(''));
}
$('#btnSearch').on('click', load);
$('#fYear,#fMonth,#fClosed,#fSource,#fCat,#fDeleted').on('change', load);
$('#fNotify').on('change', function(){ NOTIFY_MAP = {}; load(); });

/* ───────── 刪除／還原（軟刪除，一律留紀錄） ───────── */
// 2026-10-07 使用者交辦：自動開立的單背後還連著報工紀錄或線上檢驗紀錄，刪除容易造成資料
// 前後不一致——只有「全站管理員」(IS_ADMIN) 輸入操作確認密碼才能刪，一般異常單管理員不行。
var DEL = { id:0, act:'delete', auto:0 };
$(document).on('click', '.act-del', function(){
    DEL = { id:Number($(this).data('id')), act:'delete', auto:Number($(this).data('auto')) };
    $('#delTitle').text('刪除異常單 ' + $(this).data('no'));
    $('#delReason').val(''); $('#delPw').val(''); $('#delErr').text('');
    if (DEL.auto && !IS_ADMIN) {
        $('#delNote').html('<b style="color:var(--coral);">這張單是系統自動開立的，只有系統管理員可以刪除</b>（避免報工紀錄或線上檢驗紀錄還連著它，造成資料前後不一致）。請改請系統管理員操作。');
        $('#delReq').hide(); $('#delPwWrap').hide();
        $('#btnDelGo').prop('disabled', true);
    } else {
        $('#delNote').html('這張單會從清單上移除，<b>資料仍然留著</b>（勾「顯示已刪除」可以看到，必要時還原）。'
            + '刪除一定會記下是誰、什麼時候、為什麼刪的。'
            + (DEL.auto ? '<br><b style="color:var(--coral);">這張單是自動開立的，連著的報工紀錄／線上檢驗紀錄也會一併解除連結，重新變回待開立狀態。</b>' : ''));
        $('#delReq').show(); $('#delPwWrap').toggle(!!DEL.auto);
        $('#btnDelGo').prop('disabled', false);
    }
    openMask('delMask');
});
$(document).on('click', '.act-restore', function(){
    DEL = { id:Number($(this).data('id')), act:'restore', auto:0 };
    $('#delTitle').text('還原異常單 ' + $(this).data('no'));
    $('#delNote').html('把這張單放回清單。原因可留空。');
    $('#delReq').hide(); $('#delPwWrap').hide(); $('#delReason').val(''); $('#delErr').text('');
    $('#btnDelGo').prop('disabled', false);
    openMask('delMask');
});
$('#btnDelGo').on('click', function(){
    var reason = $('#delReason').val().trim();
    if (DEL.act === 'delete' && !reason) { $('#delErr').text('請填寫刪除原因'); return; }
    var payload = { id:DEL.id, reason:reason };
    if (DEL.act === 'delete' && DEL.auto) {
        var pw = $('#delPw').val();
        if (!pw) { $('#delErr').text('請輸入操作確認密碼'); return; }
        payload.confirm_password = pw;
    }
    post(DEL.act === 'delete' ? 'order_delete' : 'order_restore', payload, function(){
        closeMask('delMask'); load();
    }, function(msg){ $('#delErr').text(msg); });
});
$('#fKw').on('keydown', function(e){ if (e.key === 'Enter') load(); });

/* ───────── 開新單 ───────── */
function bfHint(){
    var d = $('#n_date').val();
    if (!d) { $('#newBf').hide(); return; }
    var cut = new Date(); cut.setDate(cut.getDate() - BF_DAYS);
    var isBf = d < cut.toISOString().slice(0, 10);
    $('#newBf').toggle(isBf).html(!isBf ? '' :
        ('<b><i class="fa fa-clock-o"></i> 這張會被視為補資料</b>（填寫日期在 ' + BF_DAYS
         + ' 天以前）：建立後可以在處理頁的「補登簽章」逐格指定當時的簽章人員與印章日期，'
         + '相關單位意見也會改成直接補登、不發通知。'));
}
$(document).on('change', '#n_date', bfHint);
$('#btnNew').on('click', function(){
    $('#newErr').text('');
    $('#n_date').val(new Date().toISOString().slice(0, 10));
    $('#newBf').hide();
    $('#n_ir,#n_ir_id,#n_bom,#n_client,#n_client_id,#n_part,#n_batch,#n_insp,#n_ng,#n_phe,#n_cat').val('');
    $('#nSampleHint').text('');
    N_BOM_OK = false;
    nCatRulesHtml();
    nApplyCatBinds();
    openMask('newMask');
});

/* ───────── 類別決定「這張單一定要綁什麼」 ─────────
   規則來自後端的旗標（qab_cat_binds 的唯一判定），**不在這裡比對類別名稱**——
   管理員改名或自己新增類別時，畫面與後端才不會各講一套（鐵律4／鐵律8）。 */
function nCatOf(id){
    id = Number(id || 0);
    var hit = (CATS || []).filter(function(c){ return Number(c.cat_id) === id; })[0];
    return hit || null;
}
/* 跳窗頂端把每一類要綁什麼一次列清楚（使用者一打開就知道該選哪一類），
   同時依目前的 CATS 重建類別下拉——管理員剛在設定頁加／改／停用的類別要立刻反映，
   不然會出現「設定頁已經有了、開單下拉卻找不到」而且看不出原因。 */
function nCatRulesHtml(){
    var rows = (CATS || []).filter(function(c){ return Number(c.is_active); });
    $('#nCatRules').html(rows.length
        ? rows.map(function(c){ return '<b>' + esc(c.name) + '</b>＝' + esc(c.bind_label || ''); }).join('；') + '。<br>'
        : '');
    var $sel = $('#n_cat');
    if ($sel.length) {
        var keep = $sel.val();
        $sel.html('<option value="">請選擇…</option>' + rows.map(function(c){
            return '<option value="' + c.cat_id + '">' + esc(c.name)
                 + (c.suffix ? '（單號後綴 ' + esc(c.suffix) + '）' : '') + '</option>';
        }).join(''));
        if (keep && $sel.find('option[value="' + keep + '"]').length) $sel.val(keep);
    }
}
function nApplyCatBinds(){
    var c = nCatOf($('#n_cat').val());
    // 沒選類別，或這一類三個旗標都沒勾（舊規則）＝製令可填可不填、客退單也可填可不填
    var needBom = !!(c && Number(c.need_bom)), needIr = !!(c && Number(c.need_ir)),
        needCli = !!(c && Number(c.need_client));
    var legacy  = !!c && !needBom && !needIr && !needCli;

    $('#nBomBox').toggle(needBom || legacy || !c);
    $('#nBomReq').toggle(needBom);
    $('#nIrBox').toggle(needIr || legacy);
    $('#nIrReq').toggle(needIr);
    $('#nClientReq').toggle(needCli);
    // 客戶：要綁客戶的類別改成「從客戶主檔挑」（可輸入可搜尋）；其餘仍是由來源帶出來的唯讀欄
    $('#n_client').prop('readonly', !needCli).css('background', needCli ? '#fff' : '#F5F0E8');
    $('#nClientHint').text(needCli ? '（打字搜尋客戶編號或簡稱後從清單選）' : '（由來源自動綁定）');
    // 不再需要的綁定一律清掉——留著會在換類別之後默默綁上一個使用者以為已經取消的來源
    if (!(needBom || legacy || !c)) { $('#n_bom').val(''); N_BOM_OK = false; }
    if (!(needIr || legacy))        { $('#n_ir').val(''); $('#n_ir_id').val(''); }
    if (!needCli) $('#n_client_id').val('');
    if (!needCli && !$('#n_bom').val() && !$('#n_ir_id').val()) $('#n_client').val('');
    $('#nCatBind').text(c ? (c.bind_label || '') : '');
}
$(document).on('change', '#n_cat', function(){ $('#newErr').text(''); nApplyCatBinds(); });
$(document).on('input', '#n_client', function(){ if (!$('#n_client').prop('readonly')) $('#n_client_id').val(''); });

$('#btnNewGo').on('click', function(){
    var c = nCatOf($('#n_cat').val());
    if (!c) { $('#newErr').text('請選擇類別（必填）——清單是依類別分開顯示的，類別還會決定這張單一定要綁什麼'); return; }
    var needBom = !!Number(c.need_bom), needIr = !!Number(c.need_ir), needCli = !!Number(c.need_client);
    var legacy  = !needBom && !needIr && !needCli;
    if (needIr && !$('#n_ir_id').val()) {
        $('#newErr').text('類別「' + c.name + '」一定要綁客退單(IR)，請從清單選一張——同一個單號可能有好幾筆，一定要選到是哪一筆'); return;
    }
    if (needBom && !$('#n_bom').val().trim()) { $('#newErr').text('類別「' + c.name + '」一定要綁製令編號，請從清單選一張'); return; }
    if (needCli && !$('#n_client_id').val()) {
        $('#newErr').text('類別「' + c.name + '」一定要綁客戶，請打字搜尋後從清單選一家（只打名稱不選，統計與對帳都對不到這一張）'); return;
    }
    // 舊規則的類別（三個旗標都沒勾）至少要有一個來源，否則客戶、料號與扣款金額全都帶不出來
    if (legacy && !$('#n_bom').val().trim() && !$('#n_ir_id').val()) {
        $('#newErr').text('請綁製令編號或客退單(IR) 其中一個'); return;
    }
    if ($('#n_bom').val().trim() && !N_BOM_OK) { $('#newErr').text('製令編號請從清單中選擇（只打字不選，客戶、料號與扣款金額都帶不出來）'); return; }
    post('create', { cat_id:$('#n_cat').val(), fill_date:$('#n_date').val(), ir_id:$('#n_ir_id').val(), bom_no:$('#n_bom').val(),
                     client_id:$('#n_client_id').val(), client_name:$('#n_client').val(), part_no:$('#n_part').val(),
                     batch_qty:$('#n_batch').val(),
                     insp_qty:$('#n_insp').val(), ng_qty:$('#n_ng').val(), abnormal_phenomenon:$('#n_phe').val() },
        function(res){ location.href = 'qa_abnormal_form.php?id=' + res.id; });
});

/* 自動完成 */
function acSetup(inputSel, action, fmt, pick){
    var $in = $(inputSel), tmr = null, $list = $('<div class="ac-list"></div>').appendTo('body');
    function place(){ var r = $in[0].getBoundingClientRect();
        $list.css({ left:r.left + 'px', top:(r.bottom + 2) + 'px', width:Math.max(r.width, 260) + 'px' }); }
    $in.on('input focus', function(){
        // 唯讀的欄位不要彈清單：客戶那一格只有「類別要求綁客戶」時才給挑，其餘是由來源帶出來的
        if ($in.prop('readonly') || $in.prop('disabled')) { $list.hide(); return; }
        var kw = $in.val().trim();
        clearTimeout(tmr);
        tmr = setTimeout(function(){
            $.get(API, { action:action, kw:kw }, function(res){
                if (!res || !res.success || !res.rows.length) { $list.hide(); return; }
                $list.html(res.rows.map(function(r, i){ return '<div data-i="' + i + '">' + fmt(r) + '</div>'; }).join(''));
                $list.data('rows', res.rows); place(); $list.show();
            }, 'json');
        }, 220);
    });
    $list.on('mousedown', 'div', function(e){ e.preventDefault(); pick(($list.data('rows') || [])[$(this).data('i')]); $list.hide(); });
    $in.on('blur', function(){ setTimeout(function(){ $list.hide(); }, 180); });
    $(window).on('scroll resize', function(){ if ($list.is(':visible')) place(); });
}

/* ───────── 批次月報列印（依年月，只列有資料的月份） ───────── */
function mpLoadMonths(){
    var y = $('#mpYear').val();
    $('#mpMonths').text('載入中…');
    $.get(API, { action:'year_months', year:y }, function(res){
        if (!res || !res.success) { $('#mpMonths').text('載入失敗'); return; }
        var h = '';
        for (var m = 1; m <= 12; m++) {
            var c = res.counts[m] || 0;
            h += '<label style="display:inline-block;width:90px;font-weight:normal;' + (c ? '' : 'color:#bbb;') + '">'
               + '<input type="checkbox" class="mpM" value="' + m + '"' + (c ? '' : ' disabled') + '> '
               + m + '月' + (c ? '（' + c + '筆）' : '（無資料）') + '</label>';
        }
        $('#mpMonths').html(h);
    }, 'json').fail(function(){ $('#mpMonths').text('連線失敗'); });
}
$('#btnMonthPrint').on('click', function(){ $('#mpErr').text(''); mpLoadMonths(); openMask('mpMask'); });
$(document).on('change', '#mpYear', mpLoadMonths);
$('#btnMpGo').on('click', function(){
    var y = Number($('#mpYear').val());
    var months = $('.mpM:checked').map(function(){ return Number(this.value); }).get();
    if (!months.length) { $('#mpErr').text('請至少勾選一個有資料的月份'); return; }
    $('#mpErr').text('');
    months.forEach(function(m, i){
        setTimeout(function(){
            window.open('qa_abnormal_list_print.php?year=' + y + '&month=' + m + '&auto=1', '_blank');
        }, i * 700);
    });
    closeMask('mpMask');
});

/* ───────── 設定 ───────── */
<?php if ($perms['canAdmin']): ?>
$('#btnCfg').on('click', function(){ loadCfg(); openMask('cfgMask'); });
$(document).on('click', '.tabs button', function(){
    $('.tabs button').removeClass('on'); $(this).addClass('on');
    $('.tabp').hide(); $('#tab-' + $(this).data('tab')).show();
});
function savedTick(){
    var t = new Date();
    $('#cfgSaved').text('已自動儲存 ' + ('0' + t.getHours()).slice(-2) + ':' + ('0' + t.getMinutes()).slice(-2) + ':' + ('0' + t.getSeconds()).slice(-2));
}

/* ───────── 拖曳排序：放開之後重新編號（10,20,30…）再整批存 ─────────
   排序號畫面上不顯示，使用者只管順序；同一層之內才可以互換（分類是三層樹，
   跨層互換等於改上層，那要另外挑「上層」欄位）。 */
var DRAG_TR = null;
$(document).on('dragstart', '.cfg td.drag', function(e){
    DRAG_TR = $(this).closest('tr')[0];
    $(DRAG_TR).addClass('dragging');
    try { e.originalEvent.dataTransfer.effectAllowed = 'move'; e.originalEvent.dataTransfer.setData('text/plain', 'row'); } catch (err) {}
});
$(document).on('dragend', '.cfg td.drag', function(){ $('.cfg tr').removeClass('dragging drop-before drop-after'); DRAG_TR = null; });
$(document).on('dragover', '.cfg tbody tr', function(e){
    if (!DRAG_TR || this === DRAG_TR) return;
    if ($(this).closest('tbody')[0] !== $(DRAG_TR).closest('tbody')[0]) return;
    e.preventDefault();
    var r = this.getBoundingClientRect();
    var after = (e.originalEvent.clientY - r.top) > r.height / 2;
    $('.cfg tr').removeClass('drop-before drop-after');
    $(this).addClass(after ? 'drop-after' : 'drop-before');
});
$(document).on('drop', '.cfg tbody tr', function(e){
    if (!DRAG_TR || this === DRAG_TR) return;
    e.preventDefault();
    var $tb = $(this).closest('tbody');
    if ($tb[0] !== $(DRAG_TR).closest('tbody')[0]) return;
    var grp = $tb.data('sortgrp');
    if (grp === 'cause' && String($(this).data('parent')) !== String($(DRAG_TR).data('parent'))) {
        alert('只能在同一層（同一個上層）之間調整順序；要換到別的上層請用「上層」欄位。');
        $('.cfg tr').removeClass('drop-before drop-after');
        return;
    }
    if ($(this).hasClass('drop-after')) $(this).after(DRAG_TR); else $(this).before(DRAG_TR);
    $('.cfg tr').removeClass('drop-before drop-after');
    renumberAndSave(grp, $tb);
});
function renumberAndSave(grp, $tb){
    var sortCls = grp === 'cause' ? '.c-sort' : (grp === 'decider' ? '.d-sort' : (grp === 'abcat' ? '.k-sort' : '.o-sort'));
    var seen = {};
    $tb.find('tr').each(function(){
        var key = grp === 'cause' ? String($(this).data('parent') || 0) : 'x';
        seen[key] = (seen[key] || 0) + 10;
        $(this).find(sortCls).val(seen[key]);
    });
    post('cfg_save_all', { what:(grp === 'abcat' ? 'cat' : grp), rows:JSON.stringify(collectCfgRows(grp)) }, function(res){
        if (res.causes) CFG.causes = res.causes;
        if (res.cats) { CFG.cats = res.cats; CATS = res.cats; nCatRulesHtml(); nApplyCatBinds(); }
        if (res.disp_opts) { CFG.disp_opts = res.disp_opts; CFG.gm_opts = res.gm_opts; }
        if (res.deciders) CFG.deciders = res.deciders;
        if (grp === 'cause') renderCause();
        else if (grp === 'abcat') renderAbCat();
        else if (grp === 'decider') renderDec();
        else renderOpts();
        savedTick();
    });
}

/* ───────── 相關單位意見：各部門的預設回覆職稱 ───────── */
var ASK_POS = {};        // dept_id => [職稱清單]（逐部門向後端要一次就好）
function askRow(deptId, posIds, slot){
    var dopt = DEPTS.map(function(d){ return '<option value="' + d.id + '"' + (Number(d.id) === Number(deptId) ? ' selected' : '') + '>' + esc(d.department_name) + '</option>'; }).join('');
    var slots = (CFG && CFG.ask_slots) || {};
    var sopt = '<option value="">（自動對應／不印在紙本）</option>' + Object.keys(slots).map(function(k){
        return '<option value="' + k + '"' + (k === (slot || '') ? ' selected' : '') + '>' + esc(slots[k].label) + '</option>'; }).join('');
    return '<tr data-dept="' + (deptId || 0) + '">'
        + '<td><select class="a-dept" data-eg-filter="輸入部門名稱篩選…"><option value="">請選擇…</option>' + dopt + '</select></td>'
        + '<td><select class="a-slot" data-eg-skip>' + sopt + '</select></td>'
        + '<td class="a-pos-td" data-sel="' + (posIds || []).join(',') + '"><span class="muted-help">請先選部門</span></td>'
        + '<td class="c"><button class="btn btn-warm-o btn-xs a-del">刪</button></td></tr>';
}
function renderAsk(){
    var cfg = (CFG && CFG.ask_cfg) || {};
    var keys = Object.keys(cfg);
    $('#cfgAsk').html(keys.length ? keys.map(function(d){
        return askRow(d, cfg[d].map(function(x){ return x.position_id; }).filter(function(x){ return x > 0; }),
                      (cfg[d][0] || {}).paper_slot || '');
    }).join('') : '');
    if (!keys.length) $('#cfgAsk').html('<tr><td colspan="4" class="c">尚未設定（沒設定的部門＝通知整個部門）</td></tr>');
    $('#cfgAsk tr[data-dept]').each(function(){ loadAskPos($(this)); });
}
function loadAskPos($tr){
    var d = $tr.find('.a-dept').val();
    var sel = String($tr.find('.a-pos-td').data('sel') || '').split(',').filter(Boolean);
    if (!d) { $tr.find('.a-pos-td').html('<span class="muted-help">請先選部門</span>'); return; }
    $.get(API, { action:'dept_positions', dept_id:d }, function(res){
        var rows = (res && res.rows) || [];
        $tr.find('.a-pos-td').html(rows.length ? ('<div class="ask-pos">' + rows.map(function(p){
            return '<label><input type="checkbox" class="a-pos" value="' + p.id + '"'
                 + (sel.indexOf(String(p.id)) >= 0 ? ' checked' : '') + '> ' + esc(p.position_name) + '</label>';
        }).join('') + '</div>') : '<span class="muted-help">這個部門目前沒有在職人員</span>');
    }, 'json');
}
function saveAsk(){
    var rows = [];
    $('#cfgAsk tr[data-dept]').each(function(){
        var d = $(this).find('.a-dept').val();
        if (!d) return;
        var ps = $(this).find('.a-pos:checked').map(function(){ return Number(this.value); }).get();
        rows.push({ dept_id:Number(d), position_ids:ps, paper_slot:$(this).find('.a-slot').val() || '' });
    });
    post('ask_cfg_save', { rows:JSON.stringify(rows) }, function(res){ CFG.ask_cfg = res.cfg; savedTick(); });
}
$('#btnAskAdd').on('click', function(){
    if ($('#cfgAsk').find('td[colspan]').length) $('#cfgAsk').empty();
    $('#cfgAsk').append(askRow(0, [], ''));
});
$(document).on('change', '#cfgAsk .a-dept', function(){
    var $tr = $(this).closest('tr');
    $tr.attr('data-dept', $(this).val() || 0).find('.a-pos-td').attr('data-sel', '').data('sel', '');
    loadAskPos($tr);
    saveAsk();
});
$(document).on('change', '#cfgAsk .a-pos, #cfgAsk .a-slot', saveAsk);
$(document).on('click', '#cfgAsk .a-del', function(){ $(this).closest('tr').remove(); saveAsk(); });

function loadCfg(){
    $.get(API, { action:'settings_get' }, function(res){
        if (!res || !res.success) { alert('載入設定失敗'); return; }
        CFG = res;
        $('#cfgRate').val(res.rate);
        $('#cfgBfDays').val(res.backfill_days);
        $('#cfgListPrintTitle').val(res.list_print_title || '');
        $('#cfgStampTpl').html('<option value="0">系統預設（回墨印）</option>' + (res.stamp_tpls || []).map(function(t){
            return '<option value="' + t.id + '"' + (Number(t.id) === Number(res.stamp_tpl_id) ? ' selected' : '') + '>'
                 + esc(t.tpl_name) + '</option>'; }).join(''));
        $('#cfgStampTplAsk').html('<option value="0">同「一般簽章」</option>' + (res.stamp_tpls || []).map(function(t){
            return '<option value="' + t.id + '"' + (Number(t.id) === Number(res.stamp_tpl_ask_id) ? ' selected' : '') + '>'
                 + esc(t.tpl_name) + '</option>'; }).join(''));
        renderCause(); renderAbCat(); renderOpts(); renderDec(); renderAsk(); renderGmCfg();
    }, 'json');
    if (!DEPTS.length) $.get(API, { action:'depts' }, function(res){ if (res && res.success) { DEPTS = res.rows; renderDec(); renderAsk(); renderGmCfg(); } }, 'json');
    // 職稱清單要先載好，否則已存的那幾列會顯示成「不限職稱」（看起來像設定不見了）
    if (!POSITIONS.length) $.get(API, { action:'positions' }, function(res){ if (res && res.success) { POSITIONS = res.rows; renderDec(); } }, 'json');
    loadQcNotify(); loadDeductNotify(); loadCauseEdit();
    loadQuick();
}

/* ───────── 品管通知名單（自動開立異常單要通知哪幾位品管部門人員） ───────── */
function loadQcNotify(){
    $.get(API, { action:'qc_notify_meta' }, function(res){
        if (!res || !res.success) { $('#qcNotifyList').text('載入失敗'); return; }
        var selected = {};
        (res.selected || []).forEach(function(p){ selected[p.id] = 1; });
        var rows = res.candidates || [];
        $('#qcNotifyList').html(rows.length
            ? ('<div class="ask-pos">' + rows.map(function(p){
                return '<label><input type="checkbox" class="qc-notify-ck" value="' + p.id + '"'
                     + (selected[p.id] ? ' checked' : '') + '> '
                     + esc(p.name + (p.position_name ? '（' + p.dept_name + ' ' + p.position_name + '）' : '（' + p.dept_name + '）')) + '</label>'; }).join('') + '</div>')
            : '<span class="muted-help">目前品管部門沒有在職人員（先到「組織角色綁定」確認品管部門設定）</span>');
    }, 'json');
}
function loadCauseEdit(){
    $.get(API, { action:'cause_edit_meta' }, function(res){
        if (!res || !res.success) { $('#causeEditList').text('載入失敗'); return; }
        var sel = {}; (res.selected || []).forEach(function(i){ sel[i] = 1; });
        var rows = res.candidates || [];
        $('#causeEditList').html('<div class="ask-pos">' + rows.map(function(p){
            var t = p.name + '（' + p.dept_name + (p.position_name ? ' ' + p.position_name : '') + '）';
            return '<label data-t="' + esc(t) + '"><input type="checkbox" class="ce-ck" value="' + p.id + '"' + (sel[p.id] ? ' checked' : '') + '> ' + esc(t) + '</label>'; }).join('') + '</div>');
    }, 'json');
}
$('#causeEditFilter').on('input', function(){
    var q = $.trim(this.value);
    $('#causeEditList label').each(function(){ $(this).toggle(!q || String($(this).data('t')).indexOf(q) >= 0); });
});
$('#btnCauseEditSave').on('click', function(){
    // 同一人多個職務列會重複，去重後送出
    var seen = {}, ids = [];
    $('.ce-ck:checked').each(function(){ var v = Number(this.value); if (!seen[v]) { seen[v] = 1; ids.push(v); } });
    post('cause_edit_save', { user_ids:JSON.stringify(ids) }, function(){ $('#causeEditSaved').text('已儲存（' + ids.length + ' 人）'); });
});
function loadDeductNotify(){
    $.get(API, { action:'deduct_notify_meta' }, function(res){
        if (!res || !res.success) { $('#deductNotifyList').text('載入失敗'); return; }
        var sel = {}; (res.selected || []).forEach(function(i){ sel[i] = 1; });
        var rows = res.candidates || [];
        $('#deductNotifyList').html(rows.length
            ? ('<div class="ask-pos">' + rows.map(function(p){
                return '<label><input type="checkbox" class="dn-ck" value="' + p.id + '"' + (sel[p.id] ? ' checked' : '') + '> '
                     + esc(p.name + '（' + p.dept_name + (p.position_name ? ' ' + p.position_name : '') + '）') + '</label>'; }).join('') + '</div>')
            : '<span class="muted-help">目前生管／業務部門沒有在職人員</span>');
    }, 'json');
}
$('#btnDeductNotifySave').on('click', function(){
    var ids = $('.dn-ck:checked').map(function(){ return Number(this.value); }).get();
    post('deduct_notify_save', { user_ids:JSON.stringify(ids) }, function(){
        $('#deductNotifySaved').text(ids.length ? ('已儲存（' + ids.length + ' 人）') : '已儲存（未指定＝通知整個生管部門）');
    });
});
$('#btnQcNotifySave').on('click', function(){
    var ids = $('.qc-notify-ck:checked').map(function(){ return Number(this.value); }).get();
    post('qc_notify_save', { user_ids:JSON.stringify(ids) }, function(){
        $('#qcNotifySaved').text('已儲存（' + ids.length + ' 人）');
    });
});
/* ───────── 雙層快速決策設定（2026-10-29）：所有狀態放 QK.cfg，點選即改、整區重繪 ───────── */
var QK = null;
function qkHas(arr, v){ return (arr || []).indexOf(Number(v)) >= 0; }
function qkToggle(arr, v){
    v = Number(v); var i = arr.indexOf(v);
    if (i >= 0) arr.splice(i, 1); else arr.push(v);
}
function qkPersonLabel(p){ return p.name + '（' + p.dept_name + (p.position_name ? ' ' + p.position_name : '') + '）'; }
function qkPerson(id){ var r = null; (QK.people || []).forEach(function(p){ if (Number(p.id) === Number(id)) r = p; }); return r; }
function qkActHtml(a, i){
    var cfg = QK.cfg;
    var deptChips = (QK.depts || []).map(function(d){
        return '<span class="qk-chip' + (qkHas(a.notify_depts, d.id) ? ' on' : '') + '" data-i="' + i + '" data-dept="' + d.id + '">' + esc(d.name) + '</span>'; }).join('');
    var userChips = (a.notify_users || []).map(function(u){
        var p = qkPerson(u);
        return '<span class="qk-chip x">' + esc(p ? qkPersonLabel(p) : ('人員#' + u)) + '<b class="qk-udel" data-i="' + i + '" data-u="' + u + '" title="移除">×</b></span>'; }).join('')
        || '<span class="muted-help">尚未指定人員</span>';
    var deptOpts = '<option value="">先選部門…</option>' + (QK.depts || []).map(function(d){
        return '<option value="' + d.id + '"' + (Number(a._pickDept) === Number(d.id) ? ' selected' : '') + '>' + esc(d.name) + '</option>'; }).join('');
    var pplOpts = '<option value="">再選人員…</option>' + (QK.people || []).filter(function(p){ return Number(p.dept_id) === Number(a._pickDept); }).map(function(p){
        return '<option value="' + p.id + '">' + esc((p.position_name ? p.position_name + ' ' : '') + p.name) + '</option>'; }).join('');
    return '<div class="qk-act' + (Number(a.active) ? '' : ' off') + '">'
        + '<div class="qk-act-top"><input type="text" class="qk-name" data-i="' + i + '" maxlength="20" placeholder="裁決項目名稱" value="' + esc(a.name || '') + '">'
        + '<label><input type="checkbox" class="qk-scrap" data-i="' + i + '"' + (Number(a.is_scrap) ? ' checked' : '') + '> 是報廢</label>'
        + '<label><input type="checkbox" class="qk-active" data-i="' + i + '"' + (Number(a.active) ? ' checked' : '') + '> 啟用</label>'
        + '<span style="margin-left:auto;"></span><button class="btn btn-default btn-xs qk-del" type="button" data-i="' + i + '">刪除此項目</button></div>'
        + '<div class="qk-sub">通知部門（點選切換，整個部門都會收到）</div><div class="qk-chips">' + deptChips + '</div>'
        + '<div class="qk-sub">通知指定人員（先選該人所屬部門，再選人員）</div><div class="qk-chips">' + userChips + '</div>'
        + '<div class="qk-pick"><select class="qk-pdept" data-i="' + i + '" data-eg-skip>' + deptOpts + '</select>'
        + '<select class="qk-pperson" data-i="' + i + '" data-eg-skip>' + pplOpts + '</select></div></div>';
}
function renderQuick(){
    if (!QK) return;
    var c = QK.cfg;
    $('#qkEnabled').prop('checked', !!Number(c.enabled));
    $('#qkL2Notify').prop('checked', Number(c.l2_notify_l1) !== 0);
    $('#qkL1').html(QK.candidates.length
        ? QK.candidates.map(function(p){
            return '<span class="qk-chip' + (qkHas(c.l1_users, p.id) ? ' on' : '') + '" data-l1="' + p.id + '">' + esc(qkPersonLabel(p)) + '</span>'; }).join('')
        : '<span class="muted-help">目前品管部門沒有在職人員（先到「組織角色綁定」確認品管部門設定）</span>');
    $('#qkL2').html((QK.l2_people || []).length
        ? QK.l2_people.map(function(p){
            return '<span class="qk-chip' + (Number(c.l2_user) === Number(p.id) ? ' on' : '') + '" data-l2="' + p.id + '">' + esc(qkPersonLabel(p)) + '</span>'; }).join('')
        : '<span class="muted-help">「決策者」分頁尚未設定決策主管，或範圍內沒有在職人員</span>');
    $('#qkPt').html((QK.ptypes || []).map(function(t){
        return '<span class="qk-chip' + (qkHas(c.l1_ptypes, t.id) ? ' on' : '') + '" data-pt="' + t.id + '">' + esc(t.name) + '</span>'; }).join(''));
    $('#qkActs').html((c.actions || []).map(qkActHtml).join('') || '<div class="muted-help">尚無裁決項目</div>');
}
var QMARK = { cats: [], selected: [] };
function renderMarkCats(){
    $('#qkMarkCats').html(QMARK.cats.map(function(c){
        return '<span class="qk-chip' + (QMARK.selected.indexOf(Number(c.id)) >= 0 ? ' on' : '') + '" data-mc="' + c.id + '">' + esc(c.category_name) + '</span>'; }).join('') || '<span class="muted-help">尚無附件類別</span>');
}
$(document).on('click', '#qkMarkCats .qk-chip', function(){
    var v = Number($(this).data('mc')), i = QMARK.selected.indexOf(v);
    if (i >= 0) QMARK.selected.splice(i, 1); else QMARK.selected.push(v);
    renderMarkCats();
});
$('#qkMarkSave').on('click', function(){
    post('mark_cfg_save', { cats: JSON.stringify(QMARK.selected) }, function(res){
        QMARK.selected = res.selected || []; renderMarkCats(); $('#qkMarkSaved').text('已儲存 ' + new Date().toLocaleTimeString());
    });
});
function loadQuick(){
    post('mark_cfg_get', {}, function(res){ QMARK.cats = res.cats || []; QMARK.selected = (res.selected || []).map(Number); renderMarkCats(); });
    $.get(API, { action:'quick_meta' }, function(res){
        if (!res || !res.success) { $('#qkL1').text('載入失敗'); return; }
        QK = res; renderQuick();
    }, 'json');
}
$(document).on('click', '#qkL1 .qk-chip', function(){ qkToggle(QK.cfg.l1_users, $(this).data('l1')); renderQuick(); });
$(document).on('click', '#qkL2 .qk-chip', function(){
    var v = Number($(this).data('l2'));
    QK.cfg.l2_user = Number(QK.cfg.l2_user) === v ? 0 : v; renderQuick();
});
$(document).on('click', '#qkPt .qk-chip', function(){ qkToggle(QK.cfg.l1_ptypes, $(this).data('pt')); renderQuick(); });
$(document).on('click', '#qkActs .qk-chip[data-dept]', function(){
    qkToggle(QK.cfg.actions[$(this).data('i')].notify_depts, $(this).data('dept')); renderQuick();
});
$(document).on('click', '#qkActs .qk-udel', function(){
    qkToggle(QK.cfg.actions[$(this).data('i')].notify_users, $(this).data('u')); renderQuick();
});
$(document).on('change', '#qkActs .qk-pdept', function(){ QK.cfg.actions[$(this).data('i')]._pickDept = Number($(this).val()) || 0; renderQuick(); });
$(document).on('change', '#qkActs .qk-pperson', function(){
    var a = QK.cfg.actions[$(this).data('i')], v = Number($(this).val());
    if (v && !qkHas(a.notify_users, v)) a.notify_users.push(v);
    renderQuick();
});
$(document).on('input', '#qkActs .qk-name', function(){ QK.cfg.actions[$(this).data('i')].name = $(this).val(); });
$(document).on('change', '#qkActs .qk-scrap', function(){ QK.cfg.actions[$(this).data('i')].is_scrap = $(this).is(':checked') ? 1 : 0; });
$(document).on('change', '#qkActs .qk-active', function(){ QK.cfg.actions[$(this).data('i')].active = $(this).is(':checked') ? 1 : 0; renderQuick(); });
$(document).on('click', '#qkActs .qk-del', function(){
    if (confirm('刪除這個裁決項目？（按「儲存」後才生效）')) { QK.cfg.actions.splice($(this).data('i'), 1); renderQuick(); }
});
$('#qkAdd').on('click', function(){
    if (QK) { QK.cfg.actions.push({ key:'', name:'', is_scrap:0, active:1, notify_depts:[], notify_users:[] }); renderQuick(); }
});
$('#qkEnabled').on('change', function(){ if (QK) QK.cfg.enabled = $(this).is(':checked') ? 1 : 0; });
$('#qkSave').on('click', function(){
    var c = QK.cfg, bad = '';
    if (c.enabled && !c.l1_users.length) bad = '要開啟自動開立，請先選至少一位第一層裁決者';
    if (c.enabled && !Number(c.l2_user)) bad = bad || '要開啟自動開立，請先選定第二層決策者';
    if (Number(c.l2_user) && qkHas(c.l1_users, c.l2_user)) bad = bad || '第二層決策者不可同時是第一層裁決者，請取消其中一邊';
    c.actions.forEach(function(a, i){ if (!$.trim(a.name)) bad = bad || ('第 ' + (i + 1) + ' 個裁決項目名稱不可空白'); });
    if (bad) { alert(bad); return; }
    var out = { enabled:c.enabled, l1_users:c.l1_users, l2_user:c.l2_user || 0, l1_ptypes:c.l1_ptypes, l2_notify_l1:$('#qkL2Notify').is(':checked') ? 1 : 0,
        actions:c.actions.map(function(a){ return { key:a.key, name:$.trim(a.name), is_scrap:a.is_scrap, active:a.active,
            notify_depts:a.notify_depts, notify_users:a.notify_users }; }) };
    post('quick_save', { cfg:JSON.stringify(out) }, function(res){
        QK.cfg = res.cfg; renderQuick(); $('#qkSaved').text('已儲存 ' + new Date().toLocaleTimeString());
    });
});
/* ───────── 最終裁示者：部門＋職級門檻（該範圍內的主管任一位皆可裁示） ───────── */
function renderGmCfg(){
    if (!CFG || !DEPTS.length) return;
    var cur = Number(CFG.gm_dept_id || 0);
    $('#cfgGmDept').html('<option value="0">（不指定＝用全站最高核准人員「總經理」）</option>'
        + DEPTS.map(function(d){
            return '<option value="' + d.id + '"' + (Number(d.id) === cur ? ' selected' : '') + '>'
                 + esc(d.department_name) + '</option>'; }).join(''));
    /* 職級門檻的選項直接把該階有哪些職稱寫進去——只寫「3 階主管以上」沒有人知道是誰（使用者回報）。
       職稱是由「員工管理 → 職級設定」(position_level) 維護的，這裡一律即時查，不寫死一份對照表。 */
    var lv = (CFG.pos_levels || POS_LEVELS || {});
    $('#cfgGmLevel').html([0, 1, 2, 3].map(function(n){
        var names = (lv[n] || []).map(function(x){ return x.name; });
        return '<option value="' + n + '">' + (n === 0 ? '0 階（最高決策者）' : (n + ' 階主管以上'))
             + (names.length ? '：' + esc(names.join('、')) : '：（這一階目前沒有職稱）') + '</option>';
    }).join(''));
    $('#cfgGmLevel').val(String(CFG.gm_pos_level == null ? 3 : CFG.gm_pos_level));
    renderGmLadder(lv, Number($('#cfgGmLevel').val()));
    gmPoolHint(CFG.gm_label, CFG.gm_pool);
}
/* 階梯：0~3 階各有哪些職稱、門檻涵蓋到哪裡（涵蓋的亮底打勾、沒涵蓋的灰掉），
   這樣「3 階主管以上」到底包含誰一眼就看得出來。 */
function renderGmLadder(lv, threshold){
    lv = lv || {};
    var h = [0, 1, 2, 3].map(function(n){
        var names = (lv[n] || []).map(function(x){ return x.name; });
        var on = n <= threshold;
        return '<div class="lvl-row ' + (on ? 'on' : 'off') + '">'
             + '<span class="lvl-k">' + (n === 0 ? '0 階 最高決策者' : (n + ' 階主管')) + '</span>'
             + '<span class="lvl-v">' + (names.length ? esc(names.join('、')) : '（無）') + '</span>'
             + '<span class="lvl-chk">' + (on ? '✔ 可簽' : '不可簽') + '</span></div>';
    }).join('');
    var all = [];
    for (var n = 0; n <= threshold; n++) (lv[n] || []).forEach(function(x){ all.push(x.name); });
    h += '<div class="lvl-row on" style="border-top:1px dashed var(--amber-d);">'
       + '<span class="lvl-k">合計</span><span class="lvl-v">門檻「' + threshold + ' 階主管以上」共涵蓋 '
       + all.length + ' 個職稱：' + esc(all.join('、')) + '</span></div>';
    $('#cfgGmLadder').html(h);
}
function gmPoolHint(label, pool){
    pool = pool || [];
    $('#cfgGmPool').html('目前顯示的文字：<b>' + esc(label || '總經理') + '</b>　'
        + (Number($('#cfgGmDept').val()) > 0
            ? (pool.length
                ? ('這個部門（含下轄）符合門檻的在職主管共 ' + pool.length + ' 位，<b>任何一位都可以裁示與簽章</b>：'
                   + esc(pool.map(function(x){ return x.name + (x.position_name ? '（' + x.position_name + '）' : ''); }).join('、')))
                : '<span style="color:var(--coral);">這個部門目前查不到符合職級門檻的在職主管——維持這樣設定的話沒有人能做最終裁示，請改部門或放寬職級門檻。</span>')
            : '裁示者＝全站「組織角色綁定 → 最高核准人員」及其代理人。'));
}
/* 改了部門或門檻：**還沒按儲存就先算給他看**是誰能簽（不然要存下去才知道設錯了） */
var GM_PV_TMR = null;
$(document).on('change', '#cfgGmDept, #cfgGmLevel', function(){
    renderGmLadder((CFG && CFG.pos_levels) || POS_LEVELS, Number($('#cfgGmLevel').val()));
    $('#cfgGmPool').html('<span class="muted-help">計算中…</span>');
    clearTimeout(GM_PV_TMR);
    GM_PV_TMR = setTimeout(function(){
        $.get(API, { action:'gm_preview', gm_dept_id:$('#cfgGmDept').val(), gm_pos_level:$('#cfgGmLevel').val() },
            function(res){
                if (!res || !res.success) { $('#cfgGmPool').html('<span style="color:var(--coral);">預覽失敗</span>'); return; }
                if (res.pos_levels) { if (CFG) CFG.pos_levels = res.pos_levels; POS_LEVELS = res.pos_levels; }
                gmPoolHint(res.gm_label, res.gm_pool);
                $('#cfgGmPool').append('<span class="muted-help">　（尚未儲存，按下方「儲存其他設定」才生效）</span>');
            }, 'json').fail(function(){ $('#cfgGmPool').html('<span style="color:var(--coral);">連線失敗</span>'); });
    }, 250);
});

function flatCause(){
    var out = [];
    (function walk(ns, lv){ (ns || []).forEach(function(n){ n._lv = lv; out.push(n); walk(n.children, lv + 1); }); })(CFG.causes, 1);
    return out;
}
/* ───────── 異常原因分類：總覽（唯讀）＋維護畫面 ─────────
   2026-09-23 使用者要求：原本那張「一列一個輸入框＋刪」的表格不好用，改成與各表單挑選
   分類時完全一樣的逐層大方塊（共用元件 eg_cause_picker.js 的維護模式）——新增／改名／
   停用／排序／刪除全部在那裡做，本頁只負責顯示目前有哪些分類。
   **刻意不在這裡再寫一份維護 UI**：挑選與維護是同一棵樹、同一種操作，兩份遲早長出兩種
   操作方式（鐵律4）。 */
function renderCause(){
    var rows = flatCause();
    rows.forEach(function(n){ n._kids = rows.some(function(x){ return Number(x.parent_id) === Number(n.cat_id); }); });
    if (!rows.length) {
        $('#causeOv').html('<div class="muted-help" style="padding:10px;">尚未建立任何分類，請按上方的「維護分類」新增。</div>');
        return;
    }
    var off = 0;
    $('#causeOv').html('<div class="ov-grid">' + rows.filter(function(n){ return n._lv === 1; }).map(function(a){
        var subs = rows.filter(function(x){ return Number(x.parent_id) === Number(a.cat_id); });
        return '<div class="ov-card' + (Number(a.is_active) ? '' : ' ov-off') + '" data-cat="' + a.cat_id + '">'
            + '<div class="ov-h">' + esc(a.name) + (Number(a.is_active) ? '' : '<span class="ov-x">已停用</span>') + '</div>'
            + (subs.length ? subs.map(function(b){
                    var thirds = rows.filter(function(x){ return Number(x.parent_id) === Number(b.cat_id); });
                    if (!Number(b.is_active)) off++;
                    return '<div class="ov-l2' + (Number(b.is_active) ? '' : ' ov-off') + '">' + esc(b.name)
                        + (Number(b.is_active) ? '' : '<span class="ov-x">停用</span>')
                        + (thirds.length ? ('<div class="ov-l3">' + thirds.map(function(c){
                              if (!Number(c.is_active)) off++;
                              return '<span class="ov-t' + (Number(c.is_active) ? '' : ' ov-off') + '">' + esc(c.name) + '</span>';
                          }).join('') + '</div>') : '');
                }).join('') : '<div class="muted-help" style="font-size:12px;">（底下沒有下層）</div>')
            + '</div>';
    }).join('') + '</div>'
    + '<div class="muted-help" style="margin-top:6px;">共 ' + rows.length + ' 個分類'
    + '（第一層 ' + rows.filter(function(n){ return n._lv === 1; }).length + '、'
    + '第二層 ' + rows.filter(function(n){ return n._lv === 2; }).length + '、'
    + '第三層 ' + rows.filter(function(n){ return n._lv === 3; }).length + '）'
    + '；灰色虛線＝已停用（既有單據仍看得到，新單不再出現）。</div>');
}
/** 開啟維護畫面（＝各表單挑選分類的同一套介面，只是多了 ✎ 與 ＋） */
function openCauseMgr(){
    EGCausePicker.open({
        title: '維護異常原因分類',
        tree: CFG.causes || [],                        // 維護模式要連停用的一起看得到
        manage: { can: true, url: API, csrf: CSRF },
        onTreeChange: function(t){ CFG.causes = t; renderCause(); },
        onClose: function(t){ CFG.causes = t || CFG.causes; renderCause(); savedTick(); }
    });
}
$(document).on('click', '#btnCauseMgr', openCauseMgr);
$(document).on('click', '#causeOv .ov-card', openCauseMgr);
function nextSort(list, parentId){
    var mx = 0;
    (list || []).forEach(function(n){
        if (parentId !== undefined && Number(n.parent_id || 0) !== Number(parentId || 0)) return;
        mx = Math.max(mx, Number(n.sort_order) || 0);
    });
    return mx + 10;                       // 排序號自動跳，畫面上不必顯示
}
/* 新增分類已收進維護畫面（EGCausePicker 維護模式的「＋ 在○○底下新增」），本頁不再各留一份 */

/* ───────── 異常單類別（名稱／單號後綴詞／一定要綁什麼／報工NG自動歸類／啟用／拖曳排序） ───────── */
function abCatRow(c){
    return '<tr data-abcat="' + c.cat_id + '">'
        + '<td class="drag" draggable="true" title="按住拖曳可以調整順序（清單分區也照這個順序）">&#x2822;</td>'
        + '<td><input type="text" class="k-name" maxlength="40" value="' + esc(c.name) + '"></td>'
        + '<td><input type="text" class="k-suffix" maxlength="10" value="' + esc(c.suffix || '') + '">'
        + '<div class="muted-help k-prev"></div></td>'
        + '<td class="c"><input type="checkbox" class="k-nbom" ' + (Number(c.need_bom) ? 'checked' : '') + '></td>'
        + '<td class="c"><input type="checkbox" class="k-nir" ' + (Number(c.need_ir) ? 'checked' : '') + '></td>'
        + '<td class="c"><input type="checkbox" class="k-ncli" ' + (Number(c.need_client) ? 'checked' : '') + '></td>'
        + '<td class="c"><input type="radio" name="abcatauto" class="k-auto" ' + (Number(c.is_pm_auto) ? 'checked' : '') + '></td>'
        + '<td class="c"><input type="radio" name="abcatqcship" class="k-qcship" ' + (Number(c.qc_auto_ship) ? 'checked' : '') + '></td>'
        + '<td class="c"><input type="radio" name="abcatqcint" class="k-qcint" ' + (Number(c.qc_auto_internal) ? 'checked' : '') + '></td>'
        + '<td class="c"><input type="radio" name="abcatqcext" class="k-qcext" ' + (Number(c.qc_auto_external) ? 'checked' : '') + '></td>'
        + '<td class="c"><input type="checkbox" class="k-act" ' + (Number(c.is_active) ? 'checked' : '') + '></td>'
        + '<td class="c"><input type="hidden" class="k-sort" value="' + (c.sort_order || 0) + '">'
        + '<button class="btn btn-warm-o btn-xs k-del">刪</button></td></tr>';
}
function renderAbCat(){
    var rows = (CFG && CFG.cats) || CATS || [];
    $('#cfgAbCat').html(rows.length ? rows.map(abCatRow).join('')
        : '<tr><td colspan="12" class="c">尚未建立任何類別（開單時類別是必填的，請至少留一個）</td></tr>');
    abCatPreview();
}
/* 後綴詞打進去當下就讓使用者看到單號長什麼樣子——只看一個「-IR」很難想像整串的結果。
   **說明一律放在欄位「下方」不可以放 placeholder**（使用者回報：放在欄位裡會被當成已經填好的值，
   ai-rules/08 第一之三節本來就規定提示唸起來像合法的值就不能當 placeholder）。 */
function abCatPreview(){
    var t = new Date(), roc = String(t.getFullYear() - 1911);
    var base = 'Q' + ('00' + roc).slice(-3)
             + ('0' + (t.getMonth() + 1)).slice(-2) + ('0' + t.getDate()).slice(-2) + '001';
    $('#cfgAbCat tr[data-abcat]').each(function(){
        var sfx = ($(this).find('.k-suffix').val() || '').trim();
        // 一行就好，不要囉嗦（使用者回報字太多）：沒填給個例子，填了就直接把單號長相顯示出來
        $(this).find('.k-prev').html(sfx ? ('<b>' + esc(base + sfx) + '</b>') : '例：-IR（留空＝不加）');
    });
}
$(document).on('click', '#btnAbCatAdd', function(){
    var $tb = $('#cfgAbCat');
    if ($tb.find('td[colspan]').length) $tb.empty();
    $tb.append(abCatRow({ cat_id:0, name:'', suffix:'', is_pm_auto:0,
                          qc_auto_ship:0, qc_auto_internal:0, qc_auto_external:0,
                          need_bom:0, need_ir:0, need_client:0, is_active:1,
                          sort_order:nextSort((CFG && CFG.cats) || CATS) }));
    $tb.find('tr:last .k-name').focus();
});
function saveAbCatRow($tr, silent){
    if (!$tr.find('.k-name').val().trim()) return;
    post('cat_save', { cat_id:$tr.data('abcat'), name:$tr.find('.k-name').val(),
                       suffix:$tr.find('.k-suffix').val(),
                       need_bom:$tr.find('.k-nbom').prop('checked') ? 1 : '',
                       need_ir:$tr.find('.k-nir').prop('checked') ? 1 : '',
                       need_client:$tr.find('.k-ncli').prop('checked') ? 1 : '',
                       is_pm_auto:$tr.find('.k-auto').prop('checked') ? 1 : '',
                       qc_auto_ship:$tr.find('.k-qcship').prop('checked') ? 1 : '',
                       qc_auto_internal:$tr.find('.k-qcint').prop('checked') ? 1 : '',
                       qc_auto_external:$tr.find('.k-qcext').prop('checked') ? 1 : '',
                       sort_order:$tr.find('.k-sort').val(),
                       is_active:$tr.find('.k-act').prop('checked') ? 1 : '' },
        function(res){
            CFG.cats = res.cats; CATS = res.cats;
            if (!silent || !$tr.data('abcat')) renderAbCat();
            // 開新單跳窗的欄位顯示與必填規則都是從 CATS 來的，改完設定要立刻跟著變
            nCatRulesHtml(); nApplyCatBinds();
            savedTick();
        },
        function(msg){ alert(msg); renderAbCat(); });
}
$(document).on('change', '#cfgAbCat input', function(){ saveAbCatRow($(this).closest('tr'), true); });
$(document).on('input', '#cfgAbCat .k-suffix', abCatPreview);
$(document).on('click', '.k-del', function(){
    var $tr = $(this).closest('tr');
    if (!$tr.data('abcat')) { $tr.remove(); return; }
    if (!confirm('刪除這個類別？（已經有單在用的不會讓你刪，請改成取消「啟用」）')) return;
    post('cat_del', { cat_id:$tr.data('abcat') }, function(res){
        CFG.cats = res.cats; CATS = res.cats; renderAbCat();
    });
});

function optRow(o, kind){
    return '<tr data-opt="' + o.opt_id + '" data-kind="' + kind + '">'
        + '<td class="drag" draggable="true" title="按住拖曳可以調整順序">&#x2822;</td>'
        + '<td><input type="text" class="o-name" value="' + esc(o.name) + '"></td>'
        + '<td class="c"><input type="checkbox" class="o-scrap" ' + (Number(o.is_scrap) ? 'checked' : '') + '></td>'
        + '<td class="c"><input type="checkbox" class="o-esc" ' + (Number(o.is_escalate) ? 'checked' : '') + '></td>'
        + '<td class="c"><input type="checkbox" class="o-capa" ' + (Number(o.need_capa) ? 'checked' : '') + '></td>'
        + '<td class="c"><input type="checkbox" class="o-act" ' + (Number(o.is_active) ? 'checked' : '') + '></td>'
        + '<td class="c"><input type="hidden" class="o-sort" value="' + o.sort_order + '">'
        + '<button class="btn btn-warm-o btn-xs o-del">刪</button></td></tr>';
}
function renderOpts(){
    $('#cfgDisp').html((CFG.disp_opts || []).map(function(o){ return optRow(o, 'disp'); }).join('') || '<tr><td colspan="7" class="c">尚未建立</td></tr>');
    $('#cfgGm').html((CFG.gm_opts || []).map(function(o){ return optRow(o, 'gm'); }).join('') || '<tr><td colspan="7" class="c">尚未建立</td></tr>');
}
$(document).on('click', '[data-optadd]', function(){
    var kind = $(this).data('optadd');
    var $tb = $(kind === 'gm' ? '#cfgGm' : '#cfgDisp');
    if ($tb.find('td[colspan]').length) $tb.empty();
    $tb.append(optRow({ opt_id:0, name:'', is_scrap:0, is_escalate:0, need_capa:0,
                        sort_order:nextSort(kind === 'gm' ? CFG.gm_opts : CFG.disp_opts), is_active:1 }, kind));
    $tb.find('tr:last .o-name').focus();
});
/* 打完名稱（或改了任何一個勾選）就自動存檔，不必再按「存」 */
function saveOptRow($tr, silent){
    if (!$tr.find('.o-name').val().trim()) return;
    post('opt_save', { opt_id:$tr.data('opt'), kind:$tr.data('kind'), name:$tr.find('.o-name').val(),
        is_scrap:$tr.find('.o-scrap').prop('checked') ? 1 : '', is_escalate:$tr.find('.o-esc').prop('checked') ? 1 : '',
        need_capa:$tr.find('.o-capa').prop('checked') ? 1 : '', sort_order:$tr.find('.o-sort').val(),
        is_active:$tr.find('.o-act').prop('checked') ? 1 : '' },
        function(res){ CFG.disp_opts = res.disp_opts; CFG.gm_opts = res.gm_opts;
                       if (!silent || !$tr.data('opt')) renderOpts(); savedTick(); });
}
$(document).on('change', '#cfgDisp input, #cfgGm input', function(){ saveOptRow($(this).closest('tr'), true); });
$(document).on('click', '.o-del', function(){
    var $tr = $(this).closest('tr');
    if (!$tr.data('opt')) { $tr.remove(); return; }
    if (!confirm('刪除這個選項？')) return;
    post('opt_del', { opt_id:$tr.data('opt') }, function(res){ CFG.disp_opts = res.disp_opts; CFG.gm_opts = res.gm_opts; renderOpts(); });
});

function decRow(c){
    var dopt = DEPTS.map(function(d){ return '<option value="' + d.id + '"' + (Number(d.id) === Number(c.dept_id) ? ' selected' : '') + '>' + esc(d.department_name) + '</option>'; }).join('');
    var popt = '<option value="">不限職稱</option>' + POSITIONS.map(function(p){
        return '<option value="' + p.id + '"' + (Number(p.id) === Number(c.position_id) ? ' selected' : '') + '>' + esc(p.position_name) + '</option>'; }).join('');
    return '<tr data-cfg="' + c.cfg_id + '">'
        + '<td class="drag" draggable="true" title="按住拖曳可以調整順序">&#x2822;</td>'
        + '<td class="c"><select class="d-kind" data-eg-skip><option value="decider" selected>決策主管</option></select></td>'
        + '<td class="d-show muted-help">' + esc(c.show_name || '（選好部門與職稱後自動帶出）') + '</td>'
        + '<td><select class="d-dept" data-eg-skip><option value="">請選擇…</option>' + dopt + '</select></td>'
        + '<td><select class="d-pos" data-eg-skip>' + popt + '</select></td>'
        + '<td class="c"><input type="checkbox" class="d-sub" ' + (Number(c.include_sub) ? 'checked' : '') + '></td>'
        + '<td class="c"><input type="checkbox" class="d-act" ' + (Number(c.is_active) ? 'checked' : '') + '></td>'
        + '<td class="c"><input type="hidden" class="d-sort" value="' + (c.sort_order || 0) + '">'
        + '<button class="btn btn-warm-o btn-xs d-del">刪</button>'
        + (c.cfg_id ? ' <button class="btn btn-warm-o btn-xs d-who" title="看這一列目前涵蓋誰"><i class="fa fa-users"></i></button>' : '') + '</td></tr>';
}
function renderDec(){
    if (!CFG) return;
    var all = (CFG.deciders || []);
    $('#cfgDec').html(all.length ? all.map(decRow).join('') : '<tr><td colspan="8" class="c">尚未設定（沒設定時由 qab_decide 角色判定）</td></tr>');
    var g = CFG.gm_person || {};
    var gPool = (g.pool || []).map(function(x){ return x.name + (x.position_name ? '（' + x.position_name + '）' : ''); });
    $('#cfgGmBox').html('<b>最終裁示者（' + esc(CFG.gm_label || GM_LABEL) + '裁示）</b>：'
        + (g.bound ? ('<b>' + esc(g.name || '') + '</b>'
              + (g.is_delegated ? '（' + esc(g.base_name || '') + ' 目前不在，由代理人簽）' : ''))
            : '<span style="color:var(--coral);">尚未設定</span>')
        + '　—　'
        + (g.mode === 'dept'
            ? ('在<b>「其他設定 → 最終裁示者」</b>指定的部門與職級門檻決定，'
               + (gPool.length > 1 ? ('這個範圍內的主管<b>任何一位都可以裁示與簽章</b>：' + esc(gPool.join('、'))) : '本分頁不設定。'))
            : ('<b>自動套用全站統一設定</b>。要換人請到 '
               + '<a href="../admin/org_role_setting.php" target="_blank" style="color:#b5762a;">組織角色綁定設定</a>'
               + ' 改「最高核准人員」，全站表單會一起跟著換；'
               + '或到<b>「其他設定 → 最終裁示者」</b>改成指定某個部門的主管。')));
}
$(document).on('click', '[data-decadd]', function(){
    var kind = $(this).data('decadd');
    if ($('#cfgDec').find('td[colspan]').length) $('#cfgDec').empty();
    $('#cfgDec').append(decRow({ cfg_id:0, kind:kind, label:'', dept_id:0, position_id:0, include_sub:0,
                                 sort_order:nextSort(CFG.deciders), is_active:1 }));
    refreshDecShow($('#cfgDec tr').last());
});
/* 顯示名稱＝部門＋職稱，選到什麼就即時顯示什麼（存檔時後端也是即時組，不存文字） */
function refreshDecShow($tr){
    var d = $tr.find('.d-dept option:selected').text().trim();
    var p = $tr.find('.d-pos option:selected').text().trim();
    if (!p || p === '不限職稱') p = '不限職稱';
    $tr.find('.d-show').text(d ? (d + ' ' + p) : '（選好部門與職稱後自動帶出）');
}
$(document).on('change', '.d-dept, .d-pos', function(){ refreshDecShow($(this).closest('tr')); });
$(document).on('change', '.d-dept', function(){
    var $tr = $(this).closest('tr'), d = $(this).val();
    if (!d) return;
    $.get(API, { action:'dept_positions', dept_id:d }, function(res){
        var cur = $tr.find('.d-pos').val();
        var h = '<option value="">不限職稱</option>' + ((res && res.rows) || []).map(function(p){
            return '<option value="' + p.id + '"' + (String(p.id) === String(cur) ? ' selected' : '') + '>' + esc(p.position_name) + '</option>'; }).join('');
        $tr.find('.d-pos').html(h);
        refreshDecShow($tr);
    }, 'json');
});
function saveDecRow($tr, silent){
    if (!$tr.find('.d-dept').val()) return;
    post('decider_save', { cfg_id:$tr.data('cfg'), kind:$tr.find('.d-kind').val(),
        dept_id:$tr.find('.d-dept').val(), position_id:$tr.find('.d-pos').val(),
        include_sub:$tr.find('.d-sub').prop('checked') ? 1 : '', sort_order:$tr.find('.d-sort').val(),
        is_active:$tr.find('.d-act').prop('checked') ? 1 : '' },
        function(res){ CFG.deciders = res.deciders; if (!silent || !$tr.data('cfg')) renderDec(); savedTick(); });
}
/* 部門的 change 另有一支「重抓該部門職稱」的處理，所以這裡延後一點再存，
   免得存到還沒換好的舊職稱 */
$(document).on('change', '#cfgDec .d-dept', function(){
    var $tr = $(this).closest('tr');
    setTimeout(function(){ saveDecRow($tr, true); }, 350);
});
$(document).on('change', '#cfgDec .d-pos, #cfgDec .d-sub, #cfgDec .d-act', function(){ saveDecRow($(this).closest('tr'), true); });
$(document).on('click', '.d-del', function(){
    var $tr = $(this).closest('tr');
    if (!$tr.data('cfg')) { $tr.remove(); return; }
    if (!confirm('刪除這一列設定？')) return;
    post('decider_del', { cfg_id:$tr.data('cfg') }, function(res){ CFG.deciders = res.deciders; renderDec(); });
});
$(document).on('click', '.d-who', function(){
    var id = $(this).closest('tr').data('cfg');
    $.get(API, { action:'decider_people', cfg_id:id }, function(res){
        var rows = (res && res.rows) || [];
        $('#decPeople').html(rows.length
            ? ('這一列目前涵蓋 ' + rows.length + ' 人：' + rows.map(function(u){ return esc(u.name + '（' + (u.dept_name || '') + ' ' + (u.position_name || '') + '）'); }).join('、'))
            : '這一列目前沒有涵蓋任何在職人員（部門或職稱可能沒有人）。');
    }, 'json');
});
/* 一鍵存檔：把該分頁每一列的值收成一包送出，後端逐列套用與單列存檔相同的規則。
   任何一列不合法就整批不寫入並指出是第幾列——存一半會讓畫面與資料庫對不起來。 */
function collectCfgRows(what){
    var rows = [];
    if (what === 'cat' || what === 'abcat') {
        $('#cfgAbCat tr[data-abcat]').each(function(){
            var $tr = $(this);
            rows.push({ cat_id:Number($tr.data('abcat')), name:$tr.find('.k-name').val(),
                        suffix:$tr.find('.k-suffix').val(),
                        need_bom:$tr.find('.k-nbom').prop('checked') ? 1 : 0,
                        need_ir:$tr.find('.k-nir').prop('checked') ? 1 : 0,
                        need_client:$tr.find('.k-ncli').prop('checked') ? 1 : 0,
                        is_pm_auto:$tr.find('.k-auto').prop('checked') ? 1 : 0,
                        qc_auto_ship:$tr.find('.k-qcship').prop('checked') ? 1 : 0,
                        qc_auto_internal:$tr.find('.k-qcint').prop('checked') ? 1 : 0,
                        qc_auto_external:$tr.find('.k-qcext').prop('checked') ? 1 : 0,
                        sort_order:$tr.find('.k-sort').val(),
                        is_active:$tr.find('.k-act').prop('checked') ? 1 : 0 });
        });
    } else if (what === 'cause') {
        var flat = flatCause();
        $('#cfgCause tr[data-cat]').each(function(){
            var $tr = $(this), id = Number($tr.data('cat'));
            var cur = flat.filter(function(x){ return Number(x.cat_id) === id; })[0] || {};
            rows.push({ cat_id:id, name:$tr.find('.c-name').val(), parent_id:cur.parent_id || '',
                        sort_order:$tr.find('.c-sort').val(), is_active:$tr.find('.c-act').prop('checked') ? 1 : 0 });
        });
    } else if (what === 'decider') {
        $('#cfgDec tr[data-cfg]').each(function(){
            var $tr = $(this);
            rows.push({ cfg_id:Number($tr.data('cfg')), kind:'decider',
                        dept_id:$tr.find('.d-dept').val(), position_id:$tr.find('.d-pos').val(),
                        include_sub:$tr.find('.d-sub').prop('checked') ? 1 : 0,
                        sort_order:$tr.find('.d-sort').val(),
                        is_active:$tr.find('.d-act').prop('checked') ? 1 : 0 });
        });
    } else {
        $((what === 'gm' ? '#cfgGm' : '#cfgDisp') + ' tr[data-opt]').each(function(){
            var $tr = $(this);
            rows.push({ opt_id:Number($tr.data('opt')), name:$tr.find('.o-name').val(),
                        is_scrap:$tr.find('.o-scrap').prop('checked') ? 1 : 0,
                        is_escalate:$tr.find('.o-esc').prop('checked') ? 1 : 0,
                        need_capa:$tr.find('.o-capa').prop('checked') ? 1 : 0,
                        sort_order:$tr.find('.o-sort').val(),
                        is_active:$tr.find('.o-act').prop('checked') ? 1 : 0 });
        });
    }
    return rows;
}
$(document).on('click', '[data-saveall]', function(){
    var what = $(this).data('saveall');
    var rows = collectCfgRows(what);
    if (!rows.length) { alert('這一頁沒有可以儲存的列'); return; }
    post('cfg_save_all', { what:what, rows:JSON.stringify(rows) }, function(res){
        CFG.causes = res.causes; CFG.disp_opts = res.disp_opts; CFG.gm_opts = res.gm_opts;
        CFG.deciders = res.deciders; CFG.gm_person = res.gm_person;
        if (res.cats) { CFG.cats = res.cats; CATS = res.cats; nCatRulesHtml(); nApplyCatBinds(); }
        renderCause(); renderAbCat(); renderOpts(); renderDec();
        alert('已儲存 ' + res.saved + ' 列');
    });
});

$('#btnSaveEtc').on('click', function(){
    post('setting_save', { surcharge_rate:$('#cfgRate').val(), backfill_days:$('#cfgBfDays').val(),
                           stamp_tpl_id:$('#cfgStampTpl').val(),
                           stamp_tpl_ask_id:$('#cfgStampTplAsk').val(),
                           list_print_title:$('#cfgListPrintTitle').val(),
                           gm_dept_id:$('#cfgGmDept').val(), gm_pos_level:$('#cfgGmLevel').val() }, function(res){
        BF_DAYS = Number(res.backfill_days);
        CFG.gm_dept_id = res.gm_dept_id; CFG.gm_pos_level = res.gm_pos_level;
        CFG.gm_label = res.gm_label; CFG.gm_pool = res.gm_pool;
        renderGmLadder((CFG && CFG.pos_levels) || POS_LEVELS, Number($('#cfgGmLevel').val()));
        gmPoolHint(res.gm_label, res.gm_pool);
        /* 裁示者的稱呼會出現在清單、處理頁與列印版好幾個地方（分頁標題、勾選框、紙本欄位名稱），
           那些字是頁面載入時由 PHP 印出來的——改了之後一定要重新整理才會全部一致，
           只改這個跳窗裡的字會變成「有些地方新、有些地方舊」，比沒改還難懂。 */
        if (String(res.gm_label) !== String(GM_LABEL)) {
            alert('已儲存。最終裁示者的稱呼改成「' + res.gm_label + '」，頁面會重新整理讓各處文字一致。');
            location.reload();
            return;
        }
        alert('已儲存');
    });
});
$('#btnAsPick').on('click', function(){
    if (!window.EGAsDoc) { alert('AS 文件挑選器未載入'); return; }
    $.get(API, { action:'asdoc_list' }, function(res){
        if (!res || !res.success) { alert('載入 AS 文件清單失敗'); return; }
        EGAsDoc.open({ docs:res.docs, current:res.current, title:'品質異常處理單－AS 文件編號綁定',
            onSave:function(id){
                post('asdoc_save', { doc_id:id }, function(r){ $('#asShow').text(r.doc_no || '未綁定'); });
            }});
    }, 'json');
});
<?php endif; ?>

$('#btnPageHelp').on('click', function(){ openMask('helpUseMask'); });
/* 從退貨追蹤按「開立」進來（?new_ir=IR_id）：自動打開開單畫面並帶入這張客退單的資料（2026-11-05） */
function irPrefillFromUrl(){
    var m = /[?&]new_ir=(\d+)/.exec(location.search);
    if (!m || !$('#btnNew').length) return;
    var irId = m[1], noM = /[?&]new_ir_no=([^&]*)/.exec(location.search), no = noM ? decodeURIComponent(noM[1]) : '';
    try { history.replaceState(null, '', location.pathname); } catch (e) {}   // 重新整理不會再重複彈出
    $.get(API, { action:'search_ir', kw:no || irId }, function(res){
        var r = ((res && res.rows) || []).filter(function(x){ return String(x.IR_id) === String(irId); })[0];
        if (!r) { alert('找不到這張客退單（' + (no || irId) + '），請改用「開立異常單」手動選擇'); return; }
        $('#btnNew').trigger('click');
        var c = (CATS || []).filter(function(x){ return Number(x.is_active) && Number(x.need_ir); })[0];
        if (c) { $('#n_cat').val(String(c.cat_id)); nApplyCatBinds(); }
        $('#n_ir').val(r.IR_no); $('#n_ir_id').val(r.IR_id);
        $('#n_client').val(r.Client_name || ''); $('#n_part').val(r.d_id || ''); $('#n_batch').val(r.Qty || '');
        $('#newErr').text(c && Number(c.need_bom) ? '已帶入客退單資料；這一類還要綁製令，請在下方選擇製令後再按「建立並開始填寫」' : '已帶入客退單資料，確認後按「建立並開始填寫」');
        nSuggestSample();
    }, 'json');
}
/* 右下角提醒（2026-11-05）：勾完處理忘記結案、或還沒決策的單，不要等人想到才去翻清單 */
function loadPending(){
    $.get(API, { action:'pending_summary' }, function(res){
        if (!res || !res.success) return;
        var c = res.count || {}, rm = res.remake || [], h = '';
        if (Number(c.decide)) h += '<div><i class="fa fa-exclamation-circle" style="color:#DD5138;"></i> <b>' + c.decide + '</b> 張<b style="color:#DD5138;">尚未決策</b>' + ((res.sample.decide || []).length ? '<div class="muted-help" style="font-size:11px;">' + esc(res.sample.decide.join('、')) + (c.decide > res.sample.decide.length ? '…' : '') + '</div>' : '') + '</div>';
        if (Number(c.unclosed)) h += '<div><i class="fa fa-flag" style="color:#C0762B;"></i> <b>' + c.unclosed + '</b> 張<b style="color:#C0762B;">已處理但尚未結案</b>' + ((res.sample.unclosed || []).length ? '<div class="muted-help" style="font-size:11px;">' + esc(res.sample.unclosed.join('、')) + (c.unclosed > res.sample.unclosed.length ? '…' : '') + '</div>' : '') + '</div>';
        if (Number(c.reply)) h += '<div><i class="fa fa-clock-o"></i> <b>' + c.reply + '</b> 張等待單位回覆</div>';
        if (rm.length) h += '<div><i class="fa fa-repeat" style="color:#DD5138;"></i> <b>' + rm.length + '</b> 張等您回填<b style="color:#DD5138;">報廢補做／不補</b>：'
            + rm.slice(0, 5).map(function(x){ return '<a href="qa_abnormal_form.php?id=' + x.id + '" target="_blank" rel="noopener">' + esc(x.no) + '</a>'; }).join('、') + '</div>';
        if (!h) { $('#pendBadge').hide(); return; }
        $('#pendBody').html(h + ((Number(c.decide) || Number(c.unclosed)) ? '<div style="margin-top:3px;"><a href="#" id="pendShow">只看未結案的單</a></div>' : ''));
        if (!window.__pendClosed) $('#pendBadge').show();
    }, 'json');
}
$(document).on('click', '#pendX', function(){ window.__pendClosed = true; $('#pendBadge').hide(); });
$(document).on('click', '#pendShow', function(e){ e.preventDefault(); $('#fClosed').val('0'); $('#fKw').val(''); load(); window.scrollTo(0, 0); });
setInterval(loadPending, 180000);

$(function(){
    $('#sidebar-menu').css('visibility', 'visible');
    acSetup('#n_ir', 'search_ir',
        function(r){ return '<span class="hit">' + esc(r.IR_no) + '</span>　' + esc(r.Client_name) + '　' + esc(r.d_id); },
        function(r){ $('#n_ir').val(r.IR_no); $('#n_ir_id').val(r.IR_id);
            $('#n_client').val(r.Client_name || ''); $('#n_part').val(r.d_id || '');
            $('#n_batch').val(r.Qty || ''); $('#newErr').text(''); nSuggestSample(); });
    acSetup('#n_bom', 'search_bom',
        function(r){ return '<span class="hit">' + esc(r.bom) + '</span>　' + esc(r.d_id) + '　' + esc(r.Client_Name); },
        function(r){ $('#n_bom').val(r.bom); N_BOM_OK = true;
            $('#n_client').val(r.Client_Name || ''); $('#n_part').val(r.d_id || '');
            $('#n_batch').val(r.sqty || ''); $('#newErr').text(''); nSuggestSample(); });
    // 客戶主檔挑選（類別「客訴」這種只綁客戶的單用）——存的是客戶編號，不是打進去的那串字
    acSetup('#n_client', 'search_client',
        function(r){ return '<span class="hit">' + esc(r.customer_id) + '</span>　' + esc(r.customer)
            + (r.customer_full && r.customer_full !== r.customer ? '　<span class="muted-help">' + esc(r.customer_full) + '</span>' : '')
            + (Number(r.is_inactive) ? '　<span class="muted-help">（已停用）</span>' : ''); },
        function(r){ $('#n_client').val(r.customer || ''); $('#n_client_id').val(r.customer_id || ''); $('#newErr').text(''); });
    nCatRulesHtml();
    nApplyCatBinds();
    <?php if ($perms['canView']): ?>listStateLoad();
    /* ?kw=異常單號：從「報廢重製追蹤」／訂單追蹤業務備註標籤進來，直接篩選這一筆（不受年度／結案篩選限制） */
    (function(){ var m = /[?&]kw=([^&]*)/.exec(location.search); if (m && m[1]) { $('#fKw').val(decodeURIComponent(m[1].replace(/\+/g, ' '))); $('#fYear').val(''); $('#fClosed').val(''); } })();
    load(); loadPending(); irPrefillFromUrl();<?php endif; ?>
});
</script>
<!-- 右下角提醒：還沒決策／處理完忘了結案／等我回填補做（2026-11-05） -->
<div id="pendBadge" style="display:none;position:fixed;right:16px;bottom:16px;z-index:10200;max-width:300px;background:#FFF6E8;border:2px solid #C0762B;border-radius:6px;box-shadow:0 4px 16px rgba(0,0,0,.25);padding:8px 12px 8px 10px;font-size:12.5px;line-height:1.6;color:#4a3524;">
    <span id="pendX" style="position:absolute;right:6px;top:2px;cursor:pointer;color:#8C5A2B;font-size:16px;" title="先收起來（重新整理頁面會再出現）">&times;</span>
    <div id="pendBody"></div>
</div>
<div id="pvWin" style="display:none;position:fixed;right:40px;top:80px;width:760px;height:560px;z-index:10050;background:#fff;border:2px solid #C0762B;border-radius:6px;box-shadow:0 6px 24px rgba(0,0,0,.35);resize:both;overflow:hidden;">
    <div id="pvHd" style="cursor:move;background:#C0762B;color:#fff;padding:5px 10px;display:flex;align-items:center;user-select:none;">
        <b><i class="fa fa-picture-o"></i> 圖面檢視</b><span id="pvTitle" style="margin-left:8px;font-size:12px;"></span>
        <span style="margin-left:auto;cursor:pointer;font-size:18px;" id="pvX">&times;</span></div>
    <iframe id="pvFrame" style="width:100%;height:calc(100% - 32px);border:0;"></iframe>
</div>
<script>
$(document).on('click', '.pv-open', function(e){
    e.preventDefault(); e.stopPropagation();
    var pk = $(this).data('pk'), no = $(this).data('no');
    $('#pvTitle').text(no); $('#pvFrame').attr('src', '../pm/part_viewer.php?' + (pk ? 'pk=' + encodeURIComponent(pk) : 'd_id=' + encodeURIComponent(no))); $('#pvWin').show();
});
$('#pvX').on('click', function(){ $('#pvWin').hide(); $('#pvFrame').attr('src', 'about:blank'); });
(function(){
    var dr = null;
    $('#pvHd').on('mousedown', function(e){ var r = $('#pvWin')[0].getBoundingClientRect(); dr = { x:e.clientX - r.left, y:e.clientY - r.top }; $('#pvFrame').css('pointer-events', 'none'); e.preventDefault(); });
    $(document).on('mousemove', function(e){ if (dr) $('#pvWin').css({ left:(e.clientX - dr.x) + 'px', top:(e.clientY - dr.y) + 'px', right:'auto' }); })
               .on('mouseup', function(){ if (dr) { dr = null; $('#pvFrame').css('pointer-events', ''); } });
})();
</script>
</body>
</html>
