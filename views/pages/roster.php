<?php
/**
 * roster.php — 通用輪值排班表（掃地/值日/現場班別皆共用）
 * 後端：src/store/store_Roster_API.php ｜ 引擎：src/common/roster_lib.php
 */
ini_set('display_errors', 1);
error_reporting(E_ALL);
session_set_cookie_params(43200);
session_start();

require_once __DIR__ . '/../../src/common/DBConnection.php';
require_once __DIR__ . '/../../src/common/rbac.php';
require_once __DIR__ . '/../../src/common/roster_lib.php';

if (!isset($_SESSION['userName']) && !isset($_SESSION['id'])) {
    header('Location: ../../index.php');
    exit;
}

$conn = new DBConnection();
$pdo  = $conn->getPDO();
$me   = roster_current_user($pdo);
$MYID = (int)$me['id'];
$features = rbac_user_features($pdo, $MYID);

$CAN_VIEW   = rbac_has($features, 'roster_view');
$CAN_CREATE = rbac_has($features, 'roster_create');
$IS_ADMIN   = rbac_has($features, 'roster_admin') || rbac_has($features, 'all');
$hasAccess  = $CAN_VIEW || $IS_ADMIN;

$permParts = [];
if ($CAN_VIEW)   $permParts[] = '檢閱';
if ($CAN_CREATE) $permParts[] = '建立';
if (rbac_has($features, 'roster_edit'))   $permParts[] = '修改';
if (rbac_has($features, 'roster_delete')) $permParts[] = '刪除';
if ($IS_ADMIN)   $permParts[] = '管理';
$permBadge = $permParts ? implode('+', $permParts) : '無';

// 公開對象 / 輪值項目 / 成員 選單資料
$pickers = roster_load_pickers($pdo);
// 部門階層路徑
$deptMap = [];
foreach ($pickers['departments'] as $d) $deptMap[$d['id']] = $d;
function rosterDeptPath($id, $map) {
    $path = []; $guard = 0;
    while ($id && isset($map[$id]) && $guard++ < 10) { array_unshift($path, $map[$id]['name']); $id = $map[$id]['parent_id']; }
    return implode(' / ', $path);
}
// 暖色系輪值項目調色盤（鐵律：暖色，禁冷暖混雜）
// 暖色系但彼此差異大（磚紅/珊瑚橘/南瓜/金黃/暖棕/赭土/深棕/暖玫瑰）
$lanePalette = ['#C0392B', '#E0592B', '#F0872B', '#E0A400', '#9C6B30', '#C77D4A', '#6E4326', '#D94F70'];
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>輪值排班表 | EGsystem</title>
    <link href="../../resource/css/bootstrap.css" rel="stylesheet">
    <link href="../../resource/css/font-awesome.css" rel="stylesheet">
    <link href="../../resource/css/custom.css" rel="stylesheet">
    <style>
        :root{ --warm-line:#e4d8c6; --warm-bg:#faf6ef; --warm-head:#8c5a3c; --amber:#C0762C; --coral:#DD5138; }
        /* 月曆表格(table-layout:fixed)在極小內容時會讓 <html> 的 scrollWidth 多出幾像素（瀏覽器量測怪異，非實際可見溢出），
           .roster-wrap 的 overflow-x:hidden 管不到最外層 html/body 自己的捲動軸，這裡直接鎖掉頁面層級的水平捲軸 */
        /* 只鎖 html：body 也設 overflow-x:hidden 會讓 body 變成第二個捲動容器（右側出現兩條垂直拉桿） */
        html{ overflow-x:hidden; }
        body{ overflow-x:clip; }
        .roster-wrap{ padding:0 14px; overflow-x:hidden; }
        .rst-flex{ display:flex; gap:14px; align-items:flex-start; flex-wrap:wrap; }
        .rst-left{ flex:0 0 300px; max-width:320px; min-width:0; }
        .rst-right{ flex:1 1 520px; min-width:0; }
        .cal-months{ max-width:100%; }
        .rst-panel{ background:#fff; border:1px solid var(--warm-line); border-radius:6px; }
        .rst-panel-h{ background:var(--warm-bg); border-bottom:1px solid var(--warm-line); padding:8px 12px; font-weight:bold; color:var(--warm-head); display:flex; justify-content:space-between; align-items:center; }
        .rst-tabs{ display:flex; border-bottom:1px solid var(--warm-line); }
        .rst-tab{ flex:1; text-align:center; padding:7px; cursor:pointer; color:#8a7a63; }
        .rst-tab.active{ color:var(--amber); border-bottom:2px solid var(--amber); font-weight:bold; }
        .board-item{ padding:9px 12px; border-bottom:1px solid #f0e9dc; cursor:pointer; }
        .board-item:hover{ background:var(--warm-bg); }
        .board-item.sel{ background:#f6ead8; border-left:3px solid var(--amber); }
        .board-item .bname{ font-weight:bold; color:#5a4632; }
        .board-item .bmeta{ font-size:12px; color:#a08c72; margin-top:2px; }
        .board-item .bnext{ font-size:12px; color:var(--coral); margin-top:2px; }
        .rst-cal-head{ display:flex; gap:10px; align-items:center; flex-wrap:wrap; margin-bottom:10px; }
        .cal-months{ display:flex; gap:16px; flex-wrap:wrap; }
        .cal-month{ flex:1 1 340px; min-width:300px; }
        .cal-month h4{ text-align:center; color:var(--warm-head); margin:4px 0 8px; }
        table.cal{ width:100%; border-collapse:collapse; table-layout:fixed; }
        table.cal th{ background:var(--warm-bg); color:var(--warm-head); font-size:12px; padding:4px 0; border:1px solid var(--warm-line); font-weight:normal; }
        table.cal td{ border:1px solid var(--warm-line); vertical-align:top; height:58px; padding:1px 2px; cursor:pointer; overflow:hidden; max-width:0; }
        table.cal td.empty{ background:#fbfbfb; cursor:default; }
        table.cal td.holiday{ background:#efe6d8; }
        table.cal td.makeup{ background:#fff6e8; }
        table.cal td.today{ box-shadow:inset 0 0 0 2px var(--amber); }
        table.cal td.sun .dnum{ color:#c0562c; }
        .dnum{ font-size:12px; color:#7a6a52; }
        .dnum .tag{ font-size:10px; color:#b08a5a; margin-left:2px; }
        .chip{ display:flex; align-items:center; gap:2px; font-size:10px; line-height:1.35; margin-top:1px; padding:0 3px; border-radius:2px; color:#4a3a28; background:#f3ead9;
               white-space:nowrap; overflow:hidden; border-left:3px solid #ccc; min-width:0; max-width:100%; }
        .chip .chip-nm{ flex:1; min-width:0; overflow:hidden; text-overflow:ellipsis; }
        .chip .chip-lane{ font-size:8px; color:#fff; padding:0 3px; border-radius:2px; white-space:nowrap; flex:none; }
        .lane-bar{ display:flex; flex-wrap:wrap; gap:5px; margin-bottom:8px; }
        .lane-tag{ font-size:12px; padding:2px 9px; border-radius:11px; cursor:pointer; color:#fff; user-select:none; }
        .lane-tag.off{ opacity:.35; text-decoration:line-through; }
        .chip-more{ font-size:9px; color:#8c5a3c; background:#f3ead9; border-radius:2px; margin-top:1px; padding:0 3px; text-align:center; cursor:pointer; }
        .chip.chip-sum{ background:#f6ead8; font-weight:bold; }
        .chip .chip-cnt{ font-size:10px; color:#8c5320; flex:none; }
        .chip-more:hover{ background:#e9dcc4; }
        .chip.signed{ background:var(--amber); color:#fff; border-left-color:#8c5320; }
        .chip.left{ text-decoration:line-through; opacity:.6; }
        .chip.adj::after{ content:'調'; font-size:8px; background:#fff; color:#2E6FB7; border:1px solid #2E6FB7; border-radius:2px; padding:0 2px; margin-left:2px; flex:none; font-weight:bold; }
        .chip.dim{ opacity:.2; }
        .chip.mine{ box-shadow:inset 0 0 0 2px #8c5320; font-weight:bold; }
        .chip.pending{ background:repeating-linear-gradient(45deg,#f6e2c2,#f6e2c2 6px,#efd3a6 6px,#efd3a6 12px); color:#7a4a1a; }
        .swap-item{ padding:4px 0; border-bottom:1px dashed #e4d8c6; font-size:13px; }
        .swap-item:last-child{ border-bottom:none; }
        .rst-logtabs{ display:flex; border-bottom:1px solid var(--warm-line); margin-bottom:8px; }
        .rst-logtabs div{ padding:6px 14px; cursor:pointer; color:#8a7a63; }
        .rst-logtabs div.active{ color:var(--amber); border-bottom:2px solid var(--amber); font-weight:bold; }
        .chip .stamp{ display:inline-block; min-width:15px; height:15px; line-height:13px; text-align:center; border:1px solid #c0392b; color:#c0392b; background:#fff; border-radius:50%; font-size:9px; transform:rotate(-8deg); margin-right:3px; vertical-align:middle; }
        .chip.signed .stamp{ border-color:#fff; color:#fff; background:transparent; }
        .leave-stamp{ display:inline-block; min-width:13px; height:13px; line-height:11px; text-align:center; border:1.2px solid #c0392b; color:#c0392b; background:#fff; border-radius:50%; font-size:8px; font-weight:bold; transform:rotate(-8deg); flex:none; }
        .leave-stamp.half{ border-color:#C77D1A; color:#C77D1A; }
        .chip.onleave{ background:#f7e2dc; }
        .chip.onleave.half{ background:#f9edd8; }
        .chip.onleave.signed{ background:var(--amber); }
        #editorModal .modal-body{ max-height:72vh; overflow-y:auto; overflow-x:hidden; }
        #editorModal .modal-body .row{ margin-left:0; margin-right:0; }
        .legend{ font-size:12px; color:#a08c72; }
        .legend b{ display:inline-block; width:12px; height:12px; border-radius:2px; vertical-align:middle; margin:0 3px 0 8px; }
        /* 列表 */
        table.rst-list{ width:100%; border-collapse:collapse; }
        table.rst-list th{ background:var(--warm-bg); color:var(--warm-head); padding:6px 8px; border:1px solid var(--warm-line); font-size:13px; }
        table.rst-list td{ padding:5px 8px; border:1px solid var(--warm-line); font-size:13px; }
        /* 編輯器 */
        .lane-row{ display:flex; gap:6px; align-items:flex-start; margin-bottom:8px; padding:8px; background:var(--warm-bg); border-radius:5px; }
        .pk-grid{ display:grid; grid-template-columns:repeat(3,1fr); gap:4px; margin-top:6px; }
        .pk-item{ display:flex; align-items:center; gap:4px; background:#fff; border:1px solid var(--warm-line); border-radius:4px; padding:3px 6px; font-size:12px; cursor:grab; min-width:0; }
        .pk-item.sortable-ghost{ opacity:.4; background:#f6ead8; }
        .pk-item .nm{ flex:1; min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
        .pk-item .pos{ color:#a08c72; }
        .pk-item .idx{ color:#b5651d; font-weight:bold; }
        .pk-item .pk-rm{ color:#c0392b; text-decoration:none; }
        .pk-empty{ color:#b7a789; font-size:12px; grid-column:1/-1; padding:4px; }
        .vis-box{ max-height:230px; overflow:auto; border:1px solid var(--warm-line); border-radius:5px; padding:6px; }
        .vis-items{ display:grid; grid-template-columns:repeat(3,1fr); gap:1px 8px; }
        .vis-box label{ font-weight:normal; margin:1px 0; font-size:13px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .vis-grp{ font-weight:bold; color:var(--warm-head); margin:6px 0 2px; font-size:12px; }
        input[type=number].no-spin::-webkit-outer-spin-button,
        input[type=number].no-spin::-webkit-inner-spin-button{ -webkit-appearance:none; margin:0; }
        input[type=number].no-spin{ -moz-appearance:textfield; }
        .swatch{ width:20px; height:20px; border-radius:3px; display:inline-block; border:1px solid #0002; cursor:pointer; margin:1px; vertical-align:middle; }
        .swatch.on{ box-shadow:0 0 0 2px var(--warm-head); }
    </style>
</head>
<body class="nav-sm">
<div class="container body"><div class="main_container">
    <?php include '../partPage/sideAndTopBarMenu.html'; ?>
    <div class="right_col" role="main">
        <div class="roster-wrap">
            <div class="page-title">
                <div class="title_left">
                    <h3>輪值排班表
                        <small>（權限：<?= htmlspecialchars($permBadge) ?>）
                            <a href="#" id="btn-perm-help" title="各角色權限說明"><i class="fa fa-question-circle"></i></a>
                        </small>
                    </h3>
                </div>
            </div>
            <div class="clearfix"></div>

            <?php if (!$hasAccess): ?>
                <div class="alert alert-warning" style="margin-top:20px;">您沒有檢閱此頁的權限，請洽管理者於「使用者權限設定」指派「輪值排班」角色。</div>
            <?php else: ?>
            <ul class="nav nav-tabs" style="margin-bottom:12px;">
                <li class="active"><a href="#tab-rotation" data-toggle="tab"><i class="fa fa-refresh"></i> 輪值排班</a></li>
                <li><a href="#tab-shift" data-toggle="tab" onclick="R.initShiftTab()"><i class="fa fa-clock-o"></i> 固定班別排班</a></li>
            </ul>
            <div class="tab-content">
            <div class="tab-pane active" id="tab-rotation">
            <div id="swapBar" style="display:none;margin:6px 0;padding:8px 12px;background:#fff6e8;border:1px solid #e4d8c6;border-radius:6px;">
                <b style="color:#b5651d"><i class="fa fa-exchange"></i> 調班申請</b>
                <div id="swapInboxBox" style="margin-top:4px;"></div>
            </div>
            <div class="rst-flex">
                <!-- 左：表清單 -->
                <div class="rst-left">
                    <div class="rst-panel">
                        <div class="rst-panel-h">排班表
                            <span>
                                <button class="btn btn-xs btn-default" style="margin:0" onclick="R.openLogs()"><i class="fa fa-history"></i> 紀錄</button>
                                <?php if ($CAN_CREATE || $IS_ADMIN): ?>
                                <button class="btn btn-xs btn-warning" style="margin:0" onclick="R.openEditor(0)"><i class="fa fa-plus"></i> 新增</button>
                                <?php endif; ?>
                            </span>
                        </div>
                        <div class="rst-tabs">
                            <div class="rst-tab active" data-scope="all" onclick="R.switchScope(this)">全部</div>
                            <div class="rst-tab" data-scope="mine" onclick="R.switchScope(this)">我建立</div>
                            <div class="rst-tab" data-scope="shared" onclick="R.switchScope(this)">分享給我</div>
                        </div>
                        <div id="boardList"><div style="padding:14px;color:#a08c72;">載入中…</div></div>
                    </div>
                </div>

                <!-- 右：月曆 / 列表 -->
                <div class="rst-right">
                    <div class="rst-panel" style="padding:12px;">
                        <div id="calEmpty" style="color:#a08c72;padding:20px;text-align:center;">← 請從左側選擇一張排班表</div>
                        <div id="calArea" style="display:none;">
                            <div class="rst-cal-head">
                                <button class="btn btn-default btn-sm" onclick="R.moveMonth(-1)"><i class="fa fa-chevron-left"></i></button>
                                <button class="btn btn-default btn-sm" onclick="R.goToday()">本月</button>
                                <button class="btn btn-default btn-sm" onclick="R.moveMonth(1)"><i class="fa fa-chevron-right"></i></button>
                                <span style="font-weight:bold;color:#5a4632;" id="calBoardName"></span>
                                <span style="flex:1"></span>
                                <select id="filterPerson" class="form-control input-sm" style="width:130px" onchange="R.reloadCal()">
                                    <option value="0">全部人員</option>
                                </select>
                                <div class="btn-group" data-toggle="buttons">
                                    <button class="btn btn-sm btn-warning" id="viewCal" onclick="R.setView('cal')">月曆</button>
                                    <button class="btn btn-sm btn-default" id="viewList" onclick="R.setView('list')">列表</button>
                                </div>
                                <span style="font-size:12px;color:#a08c72;white-space:nowrap;">每日顯示
                                    <input type="number" id="prefLimit" class="no-spin form-control input-sm" style="width:48px;display:inline-block;" min="1" max="30" value="4" onchange="R.prefApply()"> 人
                                    <label style="font-weight:400;margin:0 0 0 6px;"><input type="checkbox" id="prefExpand" onchange="R.prefApply()"> 預設展開</label>
                                </span>
                                <button class="btn btn-sm btn-default" onclick="R.exportPdf()" title="匯出目前兩個月完整排班"><i class="fa fa-file-pdf-o"></i> PDF</button>
                                <button class="btn btn-sm btn-default" onclick="R.openWeekPrint()" title="A4 直式・依週分段・逐日確認格，可選擇列印區間"><i class="fa fa-print"></i> 簽名表</button>
                                <span id="ownerTools" style="display:none">
                                    <button class="btn btn-sm btn-default" onclick="R.openRange()" title="區間調班"><i class="fa fa-random"></i> 區間調班</button>
                                    <button class="btn btn-sm btn-default" onclick="R.openPlan()" title="從某一週起：新人加入、人員離開、調整輪值順序（過去的排班不動）"><i class="fa fa-users"></i> 名單異動</button>
                                </span>
                            </div>
                            <div class="legend" style="margin-bottom:8px;">
                                圖例：<b style="background:#efe6d8"></b>休假 <b style="background:#fff6e8"></b>補班 <b style="background:var(--amber)"></b>已簽核 <b style="background:#f3ead9"></b>未簽核 <b style="background:#fff;box-shadow:inset 0 0 0 2px #8c5320"></b>我的班 ・<span class="leave-stamp" style="width:14px;height:14px;line-height:11px">休</span>整天請假(需調班) ・<span class="leave-stamp half" style="width:14px;height:14px;line-height:11px">半</span>半天/部分工時 ・「調」＝已調班
                            </div>
                            <div class="lane-bar" id="laneBar"></div>
                            <div id="calView"><div class="cal-months" id="calMonths"></div></div>
                            <div id="listView" style="display:none;"></div>
                        </div>
                    </div>
                </div>
            </div>
            </div><!-- /tab-rotation -->

            <div class="tab-pane" id="tab-shift">
                <div class="rst-panel" style="padding:12px;">
                <div class="rst-flex">
                    <!-- 左：班別清單 -->
                    <div class="rst-left">
                        <div class="rst-panel">
                            <div class="rst-panel-h">班別
                                <button class="btn btn-xs btn-warning" style="margin:0" onclick="R.openShiftEdit(0)"><i class="fa fa-plus"></i> 新增</button>
                                <button class="btn btn-xs btn-default" style="margin:0 4px 0 0" onclick="R.openMatrix()" title="一次看到所有人每天的班別"><i class="fa fa-table"></i> 全員總表</button>
                            </div>
                            <div style="padding:5px 12px;font-size:12px;color:#a08c72;border-bottom:1px solid #f0e9dc;">
                                點班別可看它的排班；<label style="font-weight:400;margin:0;"><input type="checkbox" id="shiftShowAll" onchange="R.loadShiftTypes()"> 顯示未列排班表的班別</label>
                            </div>
                            <div id="shiftTypeList"><div style="padding:12px;color:#a08c72;">載入中…</div></div>
                        </div>
                    </div>

                    <!-- 右：該班別的月曆與排班單 -->
                    <div class="rst-right">
                        <div class="rst-panel" style="padding:12px;">
                            <div id="shiftEmpty" style="color:#a08c72;padding:20px;text-align:center;">← 請從左側選擇一個班別</div>
                            <div id="shiftArea" style="display:none;">
                                <div class="rst-cal-head">
                                    <button class="btn btn-default btn-sm" onclick="R.shiftMoveMonth(-1)"><i class="fa fa-chevron-left"></i></button>
                                    <button class="btn btn-default btn-sm" onclick="R.shiftGoToday()">本月</button>
                                    <button class="btn btn-default btn-sm" onclick="R.shiftMoveMonth(1)"><i class="fa fa-chevron-right"></i></button>
                                    <span style="font-weight:bold;color:#5a4632;" id="shiftCurName"></span>
                                    <span style="flex:1"></span>
                                    <select id="shiftFilterDept" class="form-control input-sm" style="width:112px" onchange="R.loadShiftCal()">
                                        <option value="0">全部部門</option>
                                        <?php foreach ($pickers['departments'] as $d): ?><option value="<?= (int)$d['id'] ?>"><?= htmlspecialchars($d['name']) ?></option><?php endforeach; ?>
                                    </select>
                                    <select id="shiftFilterPerson" class="form-control input-sm" style="width:112px" onchange="R.loadShiftCal()"><option value="0">全部人員</option></select>
                                    <button class="btn btn-sm btn-default" onclick="R.exportShiftPdf()" title="匯出目前兩個月完整班表"><i class="fa fa-file-pdf-o"></i> PDF</button>
                                    <span id="shiftEditTools" style="display:none">
                                        <button class="btn btn-sm btn-default" onclick="R.openShiftDefault()" title="依部門／個人自動套用固定班別"><i class="fa fa-magic"></i> 自動套用設定</button>
                                        <button class="btn btn-sm btn-default" onclick="R.fixOverlap()" title="找出同一人同一天有多個班別的舊資料，依排入先後（後排為準）整理"><i class="fa fa-compress"></i> 整理重疊</button>
                                        <button class="btn btn-sm btn-default" onclick="R.openShiftBatch()" title="批次修改/移除已建立的排班"><i class="fa fa-pencil-square-o"></i> 批次編輯</button>
                                        <button class="btn btn-sm btn-warning" onclick="R.openShiftAssign()"><i class="fa fa-user-plus"></i> 排班</button>
                                    </span>
                                </div>
                                <div class="legend" style="margin-bottom:8px;">
                                    圖例：<b style="background:#efe6d8"></b>休假 <b style="background:#fff6e8"></b>補班 <b style="background:#fff;box-shadow:inset 0 0 0 2px #8c5320"></b>我的班 ・<span class="leave-stamp" style="width:14px;height:14px;line-height:11px">休</span>整天請假 ・<span class="leave-stamp half" style="width:14px;height:14px;line-height:11px">半</span>半天 ・「代」＝代理補班
                                </div>
                                <div id="shiftAbsentBox" style="display:none;margin-bottom:8px;padding:7px 10px;background:#f7e2dc;border:1px solid #e0b8ab;border-radius:5px;font-size:12px;color:#8a3b28;"></div>
                                <div class="cal-months" id="shiftMonths"></div>

                                <div style="margin-top:14px;border-top:1px solid var(--warm-line);padding-top:10px;">
                                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
                                        <b style="color:var(--warm-head);">此班別的排班單</b>
                                        <span style="color:#a08c72;font-size:12px;">連續排班會合併成一張單，點「編輯」可像新增排班一樣修改整段</span>
                                    </div>
                                    <div id="blockList"><div style="color:#a08c72;padding:8px;">載入中…</div></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div><!-- /tab-shift -->
            </div><!-- /tab-content -->
            <?php endif; ?>
        </div>
    </div>
    <?php include '../partPage/footer.html'; ?>
</div></div>

<!-- 權限說明 modal -->
<div class="modal fade" id="permHelp" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
    <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button><h4 class="modal-title">輪值排班・角色權限</h4></div>
    <div class="modal-body">
        <ul>
            <li><b>檢閱</b>：可開啟本頁，看到「自己建立」與「被設為公開對象」的排班表。</li>
            <li><b>建立</b>：可新增自己的排班表（每人各自建立、互不干擾）。</li>
            <li><b>修改 / 刪除</b>：對自己建立的表可編輯 / 刪除。</li>
            <li><b>管理</b>：可檢視所有表、代替他人補簽、對任何表調班。</li>
            <li>值勤本人可對自己的班別點選「簽核」。公開對象名單內的人才看得到該表內容。</li>
        </ul>
    </div>
    <div class="modal-footer"><button class="btn btn-default" data-dismiss="modal">關閉</button></div>
</div></div></div>

<!-- 表編輯器 modal -->
<div class="modal fade" id="editorModal" tabindex="-1" data-backdrop="static"><div class="modal-dialog modal-lg"><div class="modal-content">
    <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button><h4 class="modal-title" id="edTitle">新增排班表</h4></div>
    <div class="modal-body">
        <input type="hidden" id="ed_id">
        <div class="row">
            <div class="col-sm-6 form-group"><label>表名稱 *</label><input type="text" id="ed_name" class="form-control" placeholder="例：一樓廁所打掃"></div>
            <div class="col-sm-6 form-group"><label>用途說明</label><input type="text" id="ed_purpose" class="form-control" placeholder="選填"></div>
        </div>
        <div class="row">
            <div class="col-sm-3 form-group"><label>起始日 *</label><input type="date" id="ed_start" class="form-control"></div>
            <div class="col-sm-3 form-group"><label>終止日</label><input type="date" id="ed_end" class="form-control" placeholder="留空＝無終止日"><small style="color:#a08c72">留空＝一直排下去</small></div>
            <div class="col-sm-3 form-group"><label>人員歸屬</label>
                <select id="ed_member_mode" class="form-control" onchange="R.onModeChange()">
                    <option value="per_lane">各輪值項目各自一份名單</option>
                    <option value="shared_pool">全表共用一池・輪流換到不同欄</option>
                </select>
            </div>
            <div class="col-sm-3 form-group"><label>換手頻率</label>
                <div style="display:flex;gap:4px;align-items:center;">
                    <span id="rotEvery" style="display:none;color:#8a7a63;">每</span>
                    <input type="number" id="ed_rotate_n" class="no-spin form-control" style="width:56px;display:none;" min="1" value="1" oninput="R.onRotateChange()">
                    <select id="ed_rotate" class="form-control" onchange="R.onRotateChange()">
                        <option value="each">每次執行就換</option>
                        <option value="week"><?= $IS_ADMIN ? '週換手' : '每週換' ?></option>
                        <option value="month"><?= $IS_ADMIN ? '月換手' : '每月換' ?></option>
                        <?php if ($IS_ADMIN): ?>
                        <option value="day">個工作天換手</option>
                        <?php endif; ?>
                    </select>
                </div>
                <small id="rotHint" style="color:#a08c72;"></small>
            </div>
        </div>
        <div class="row">
            <div class="col-sm-4 form-group"><label>執行週期</label>
                <select id="ed_cadence" class="form-control" onchange="R.onCadenceChange()">
                    <option value="daily">每個工作天</option>
                    <option value="weekly">每週</option>
                    <option value="monthly">每月</option>
                </select>
            </div>
            <div class="col-sm-8" id="cadenceExtra"></div>
        </div>
        <div class="checkbox"><label><input type="checkbox" id="ed_sign" checked> 需要值勤本人簽核（掃完/做完點選）</label></div>

        <hr>
        <div id="sharedPoolBox" style="display:none;">
            <label>共用人員名單（依序輪值）</label>
            <div id="sharedPicker" class="picker"></div>
        </div>

        <label>輪值項目（男廁/女廁、早班/晚班…可多欄）</label>
        <div id="lanesBox"></div>
        <button class="btn btn-default btn-sm" onclick="R.addLane()"><i class="fa fa-plus"></i> 新增輪值項目</button>

        <hr>
        <label>公開對象（只有名單內的人看得到此表）</label>
        <div style="display:flex;gap:6px;margin-bottom:6px;">
            <input type="text" class="form-control input-sm" id="visSearch" placeholder="搜尋部門/身分/姓名…" oninput="R.filterVis()" style="flex:1">
            <button type="button" class="btn btn-default btn-xs" onclick="R.selectAllRostered()"><i class="fa fa-users"></i> 全選被排班者</button>
        </div>
        <div class="vis-box" id="visBox"></div>
    </div>
    <div class="modal-footer">
        <button class="btn btn-default" data-dismiss="modal">取消</button>
        <button class="btn btn-warning" onclick="R.saveBoard()"><i class="fa fa-save"></i> 儲存</button>
    </div>
</div></div></div>

<!-- 當日排班 modal -->
<div class="modal fade" id="dayModal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
    <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button><h4 class="modal-title" id="dayTitle"></h4></div>
    <div class="modal-body" id="dayBody"></div>
    <div class="modal-footer"><button class="btn btn-default" data-dismiss="modal">關閉</button></div>
</div></div></div>

<!-- 區間調班 modal -->
<div class="modal fade" id="rangeModal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
    <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button><h4 class="modal-title">區間對調（建立者/管理員）</h4></div>
    <div class="modal-body">
        <p style="color:#8a7a63;font-size:12px;">把「甲」和「乙」在這段期間內的班全部互換（免對方同意）。</p>
        <div class="row">
            <div class="col-sm-6 form-group"><label>起</label><input type="date" id="rg_from" class="form-control"></div>
            <div class="col-sm-6 form-group"><label>迄</label><input type="date" id="rg_to" class="form-control"></div>
        </div>
        <div class="form-group"><label>輪值項目</label><select id="rg_lane" class="form-control" onchange="R.rgLaneChange()"></select></div>
        <div class="form-group"><label>甲（原負責人）*</label><select id="rg_from_user" class="form-control"></select></div>
        <div class="form-group"><label>乙（對調對象）*</label><select id="rg_to_user" class="form-control"></select></div>
        <div class="form-group"><label>備註</label><input type="text" id="rg_note" class="form-control" placeholder="例：兩人互調本週"></div>
    </div>
    <div class="modal-footer"><button class="btn btn-default" data-dismiss="modal">取消</button><button class="btn btn-warning" onclick="R.submitRange()">套用</button></div>
</div></div></div>

<!-- 名單異動（從某週起） modal -->
<div class="modal fade" id="planModal" tabindex="-1"><div class="modal-dialog" style="width:720px;max-width:96%"><div class="modal-content">
    <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button><h4 class="modal-title">名單異動（從某一週起）</h4></div>
    <div class="modal-body">
        <p style="color:#8a7a63;font-size:12px;margin-top:0;">新人加入、有人離開、或調整輪值順序，<b>從選定的那一週起生效</b>；之前的排班（含已過去的）完全不動，之後依新的順序繼續輪。新人可指定「首次輪到日」，例如本週加入、但 12/14 那週才輪到他。</p>
        <div class="row">
            <div class="col-sm-6 form-group" id="pl_lane_wrap"><label>輪值項目</label><select id="pl_lane" class="form-control" onchange="R.planLoad()"></select></div>
            <div class="col-sm-6 form-group"><label>生效日期（自動對齊到該輪值週期的第一天）</label><input type="date" id="pl_date" class="form-control" onchange="R.planLoad()"></div>
        </div>
        <div id="pl_info" style="font-size:12px;color:#b5651d;margin-bottom:6px;"></div>
        <div style="font-weight:bold;color:#5a4632;margin-bottom:4px;">此週起的輪值名單（由上而下輪；選「先值」＝生效那一週由誰先值）</div>
        <div id="pl_list" style="border:1px solid var(--warm-line);border-radius:5px;max-height:240px;overflow:auto;"></div>
        <div style="margin-top:10px;padding:8px;border:1px dashed var(--warm-line);border-radius:5px;">
            <div class="row">
                <div class="col-sm-5 form-group" style="margin-bottom:4px"><label>新增人員</label><select id="pl_add_user" class="form-control input-sm" data-eg-filter="輸入姓名篩選…"></select></div>
                <div class="col-sm-4 form-group" style="margin-bottom:4px"><label>首次輪到日（空白＝排在最後）</label><input type="date" id="pl_add_turn" class="form-control input-sm"></div>
                <div class="col-sm-3 form-group" style="margin-bottom:4px"><label>&nbsp;</label><br><button class="btn btn-sm btn-default" onclick="R.planAdd()"><i class="fa fa-plus"></i> 加入</button></div>
            </div>
            <div id="pl_adds" style="font-size:12px;color:#5a4632;"></div>
        </div>
        <div class="form-group" style="margin-top:10px"><label>備註</label><input type="text" id="pl_note" class="form-control" placeholder="例：新進人員加入"></div>
        <div id="pl_history" style="font-size:12px;color:#8a7a63;"></div>
    </div>
    <div class="modal-footer"><button class="btn btn-default" data-dismiss="modal">取消</button><button class="btn btn-warning" onclick="R.planSave()">套用從此週起的異動</button></div>
</div></div></div>

<!-- 簽名表列印（A4直式・依週分段）modal -->
<div class="modal fade" id="weekPrintModal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
    <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button><h4 class="modal-title">簽名表列印（A4 直式）</h4></div>
    <div class="modal-body">
        <p style="color:#8a7a63;font-size:12px;margin-top:0;">依「排班人員」連續的日期自動合併成一列：日期區間／排班人員／確認（依天數畫出一天一格，格內左上角標日期，留空供現場逐日簽名確認；遇國定假日/補假/調假當天直接顯示「休」）。勾選的每個輪值項目各自列印一頁。</p>
        <div class="row">
            <div class="col-sm-6 form-group"><label>列印起日 *</label><input type="date" id="wp_from" class="form-control"></div>
            <div class="col-sm-6 form-group"><label>列印迄日 *</label><input type="date" id="wp_to" class="form-control"></div>
        </div>
        <div class="form-group"><label>輪值項目（勾選要列印的，各自一頁）</label>
            <div id="wp_lanes" style="border:1px solid var(--warm-line);border-radius:5px;padding:8px;max-height:160px;overflow:auto;"></div>
        </div>
        <div id="wp_hint" style="color:#b5651d;font-size:12px;"></div>
    </div>
    <div class="modal-footer"><button class="btn btn-default" data-dismiss="modal">取消</button><button class="btn btn-warning" onclick="R.submitWeekPrint()"><i class="fa fa-print"></i> 產生列印</button></div>
</div></div></div>

<!-- 排班 modal -->
<div class="modal fade" id="shiftAssignModal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
    <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button><h4 class="modal-title" id="saTitle">排班（指定人員上班別）</h4></div>
    <div class="modal-body">
        <input type="hidden" id="sa_oldids">
        <div id="sa_editnote" style="display:none;background:#fff6e8;border:1px solid #e4d8c6;border-radius:5px;padding:7px;margin-bottom:8px;font-size:12px;color:#8a5a2b;">
            <i class="fa fa-info-circle"></i> <b>整張排班單編輯</b>：下方人員已勾選這張單的全部人（可增減）；改期間／星期／人員後存檔會<b>重建整張單</b>。預設<b>已過去的日期不會變動</b>。
            <?php if ($IS_ADMIN): ?>
            <div class="checkbox" style="margin:4px 0 0;"><label style="color:#c0392b;font-weight:bold;">
                <input type="checkbox" id="sa_include_past"> 連同過去日期一起修改（測試用，僅管理員）
            </label></div>
            <?php endif; ?>
        </div>
        <div class="form-group"><label>班別 *</label><select id="sa_shift" class="form-control"></select></div>
        <div class="row">
            <div class="col-sm-6 form-group"><label>起 *</label><input type="date" id="sa_from" class="form-control"></div>
            <div class="col-sm-6 form-group"><label>迄</label><input type="date" id="sa_to" class="form-control">
                <small style="color:#a08c72">留空＝<b>長期單</b>（先排 12 個月，之後自動延伸）</small></div>
        </div>
        <div class="form-group"><label>只排這些星期（不選＝每天）</label><div id="sa_weekdays">
            <?php foreach (['一','二','三','四','五','六','日'] as $i => $w): ?><label class="checkbox-inline"><input type="checkbox" class="sa-wd" value="<?= $i+1 ?>"><?= $w ?></label><?php endforeach; ?>
        </div></div>
        <div class="checkbox"><label><input type="checkbox" id="sa_skipholiday" checked> 略過行事曆假日（只排上班日）</label></div>
        <div class="form-group"><label>人員（可多選）</label>
            <input type="text" class="form-control input-sm" id="sa_search" placeholder="搜尋姓名/部門/職稱" oninput="R.saFilter()" style="margin-bottom:5px">
            <div style="margin-bottom:4px;display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                <a href="#" onclick="R.saAll(true);return false;">全選(目前顯示)</a> ｜
                <a href="#" onclick="R.saAll(false);return false;">全不選(目前顯示)</a> ｜
                <a href="#" onclick="R.saClearAll();return false;" style="color:#c0392b">清除全部已選</a>
                <span style="flex:1"></span>
                <span id="sa_count" style="color:#b5651d;font-weight:bold;">已選 0 人</span>
            </div>
            <div id="sa_selected" style="margin-bottom:5px;"></div>
            <div id="sa_users" style="max-height:220px;overflow:auto;border:1px solid var(--warm-line);border-radius:5px;padding:6px"></div>
        </div>
    </div>
    <div class="modal-footer"><button class="btn btn-default" data-dismiss="modal">取消</button><button class="btn btn-warning" onclick="R.submitShiftAssign()"><i class="fa fa-save"></i> 排入</button></div>
</div></div></div>

<!-- 批次編輯排班 modal -->
<div class="modal fade" id="shiftBatchModal" tabindex="-1"><div class="modal-dialog modal-lg"><div class="modal-content">
    <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button><h4 class="modal-title">批次編輯排班</h4></div>
    <div class="modal-body">
        <div style="color:#a08c72;font-size:12px;margin-bottom:8px;"><i class="fa fa-info-circle"></i> 先設定「要改哪些排班」的條件 → 預覽 → 選擇動作套用。</div>
        <div style="background:var(--warm-bg);border:1px solid var(--warm-line);border-radius:5px;padding:10px;margin-bottom:10px;">
            <b style="color:var(--warm-head)">① 條件（找出要修改的排班）</b>
            <div class="row" style="margin-top:6px;">
                <div class="col-sm-4 form-group"><label>班別</label><select id="bt_shift" class="form-control"></select></div>
                <div class="col-sm-4 form-group"><label>起 *</label><input type="date" id="bt_from" class="form-control"></div>
                <div class="col-sm-4 form-group"><label>迄 *</label><input type="date" id="bt_to" class="form-control"></div>
            </div>
            <div class="form-group"><label>只找這些星期（不選＝全部）</label><div>
                <?php foreach (['一','二','三','四','五','六','日'] as $i => $w): ?><label class="checkbox-inline"><input type="checkbox" class="bt-wd" value="<?= $i+1 ?>"><?= $w ?></label><?php endforeach; ?>
            </div></div>
            <div class="form-group"><label>人員（不選＝該班別全部人）</label>
                <input type="text" class="form-control input-sm" id="bt_search" placeholder="搜尋姓名/部門/職稱" oninput="R.btFilter()" style="margin-bottom:5px">
                <div style="margin-bottom:4px"><a href="#" onclick="R.btAll(true);return false;">全選(目前顯示)</a> ｜ <a href="#" onclick="R.btAll(false);return false;">全不選</a> <span id="bt_count" style="color:#b5651d;font-weight:bold;margin-left:8px;">已選 0 人</span></div>
                <div id="bt_users" style="max-height:150px;overflow:auto;border:1px solid var(--warm-line);border-radius:5px;padding:6px"></div>
            </div>
            <button class="btn btn-default btn-sm" onclick="R.btPreview()"><i class="fa fa-search"></i> 預覽符合的排班</button>
            <span id="bt_result" style="margin-left:8px;color:#b5651d;font-weight:bold;"></span>
        </div>
        <div id="bt_list" style="max-height:200px;overflow:auto;margin-bottom:10px;"></div>
        <div style="background:var(--warm-bg);border:1px solid var(--warm-line);border-radius:5px;padding:10px;">
            <b style="color:var(--warm-head)">② 要做什麼</b>
            <div style="margin-top:6px;">
                <label style="font-weight:400;display:block"><input type="radio" name="btOp" value="shift" checked onchange="R.btOpChange()"> 改成別的班別</label>
                <div id="bt_op_shift" style="margin:4px 0 8px 22px;"><select id="bt_new_shift" class="form-control" style="max-width:340px"></select></div>
                <label style="font-weight:400;display:block"><input type="radio" name="btOp" value="user" onchange="R.btOpChange()"> 換成別的人員</label>
                <div id="bt_op_user" style="display:none;margin:4px 0 8px 22px;">
                    <select id="bt_new_user" class="form-control" style="max-width:340px"></select>
                    <div class="checkbox"><label><input type="checkbox" id="bt_agent"> 標記為代理</label></div>
                </div>
                <label style="font-weight:400;display:block;color:#c0392b"><input type="radio" name="btOp" value="delete" onchange="R.btOpChange()"> 移除這些排班</label>
            </div>
        </div>
    </div>
    <div class="modal-footer"><button class="btn btn-default" data-dismiss="modal">取消</button><button class="btn btn-warning" onclick="R.btApply()"><i class="fa fa-check"></i> 套用</button></div>
</div></div></div>

<!-- 取代確認 modal（排班預覽／舊資料整理共用） -->
<div class="modal fade" id="replaceModal" tabindex="-1" style="z-index:1075"><div class="modal-dialog modal-lg"><div class="modal-content">
    <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button><h4 class="modal-title" id="rpTitle">確認取代</h4></div>
    <div class="modal-body"><div id="rpNote" style="margin-bottom:8px;color:#8a5a2b;font-size:13px;"></div><div id="rpBody" style="max-height:380px;overflow:auto;"></div></div>
    <div class="modal-footer"><button class="btn btn-default" data-dismiss="modal">取消</button><button class="btn btn-warning" id="rpOk"><i class="fa fa-check"></i> 確定</button></div>
</div></div></div>

<!-- 全員班別總表 modal -->
<div class="modal fade" id="matrixModal" tabindex="-1"><div class="modal-dialog" style="width:1180px;max-width:98%"><div class="modal-content">
    <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button><h4 class="modal-title">全員班別總表</h4></div>
    <div class="modal-body">
        <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-bottom:8px;">
            <button class="btn btn-default btn-sm" onclick="R.matrixMove(-1)"><i class="fa fa-chevron-left"></i></button>
            <b id="mxYm" style="min-width:90px;text-align:center"></b>
            <button class="btn btn-default btn-sm" onclick="R.matrixMove(1)"><i class="fa fa-chevron-right"></i></button>
            <button class="btn btn-default btn-sm" onclick="R.matrixMove(0)">本月</button>
            <select id="mxDept" class="form-control input-sm" style="width:130px" onchange="R.loadMatrix()"><option value="0">全部部門</option>
                <?php foreach ($pickers['departments'] as $d): ?><option value="<?= (int)$d['id'] ?>"><?= htmlspecialchars($d['name']) ?></option><?php endforeach; ?>
            </select>
            <button class="btn btn-default btn-sm" onclick="R.printMatrix()"><i class="fa fa-print"></i> 列印</button>
            <span id="mxLegend" style="font-size:12px"></span>
        </div>
        <div id="mxBody" style="overflow:auto;max-height:560px;border:1px solid var(--warm-line);border-radius:5px;"></div>
        <div style="color:#a08c72;font-size:12px;margin-top:6px;">一格一天；同一天排到兩個以上班別會以紅框標示。「代」＝代理補班。只列當月有排班的人；離職者依當時的部門顯示，中途調部門者會在兩個部門各列一行並標出在該部門的日期，兼任職位寫在姓名下方。</div>
    </div>
    <div class="modal-footer"><button class="btn btn-default" data-dismiss="modal">關閉</button></div>
</div></div></div>

<!-- 班別當日 modal -->
<div class="modal fade" id="shiftDayModal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
    <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button><h4 class="modal-title" id="shiftDayTitle"></h4></div>
    <div class="modal-body" id="shiftDayBody"></div>
    <div class="modal-footer"><button class="btn btn-default" data-dismiss="modal">關閉</button></div>
</div></div></div>

<!-- 班別定義 modal -->
<div class="modal fade" id="shiftModal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
    <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button><h4 class="modal-title" id="shTitle">新增班別</h4></div>
    <div class="modal-body">
        <input type="hidden" id="sh_id">
        <div class="row">
            <div class="col-sm-8 form-group"><label>班別名稱 *</label><input type="text" id="sh_name" class="form-control" placeholder="例：一般日班"></div>
            <div class="col-sm-4 form-group"><label>代碼</label><input type="text" id="sh_code" class="form-control" placeholder="D08"></div>
        </div>
        <div class="row">
            <div class="col-sm-4 form-group"><label>上班 *</label><input type="time" id="sh_start" class="form-control"></div>
            <div class="col-sm-4 form-group"><label>下班 *</label><input type="time" id="sh_end" class="form-control"></div>
            <div class="col-sm-4 form-group"><label>&nbsp;</label><div class="checkbox" style="margin:6px 0"><label><input type="checkbox" id="sh_overnight"> 跨夜(下班為隔日)</label></div></div>
        </div>
        <div class="form-group">
            <label>上班時間內的休息時段</label>
            <div style="color:#a08c72;font-size:12px;margin-bottom:4px;">例：午休 12:00~13:00。設定後會<b>自動扣除</b>算出有效工時；也供安排課程/會議避開或利用。</div>
            <div id="sh_breaks"></div>
            <button type="button" class="btn btn-xs btn-default" onclick="R.addBreak()"><i class="fa fa-plus"></i> 新增休息時段</button>
            <span style="margin-left:8px;color:#b5651d;" id="sh_breaksum"></span>
        </div>
        <div class="row">
            <div class="col-sm-4 form-group"><label>休息扣除(分)</label><input type="number" id="sh_break" class="no-spin form-control" min="0" value="0" oninput="R.updShiftHint()"><small style="color:#a08c72">有設時段時自動以時段計算</small></div>
            <div class="col-sm-4 form-group"><label>固定加班(分)</label><input type="number" id="sh_ot" class="no-spin form-control" min="0" value="0"></div>
            <div class="col-sm-4 form-group"><label>排序</label><input type="number" id="sh_sort" class="no-spin form-control" min="0" value="0"></div>
        </div>
        <div class="form-group"><label>顏色</label><div id="sh_colorbox"></div></div>
        <div class="checkbox"><label><input type="checkbox" id="sh_active" checked> 啟用</label></div>
        <div class="checkbox"><label><input type="checkbox" id="sh_allow_holiday" checked> 可假日加班（取消勾選＝假日不排此班；月曆上假日也不顯示，長假不會整排標請假）</label></div>
        <div class="form-group"><label>生效起日</label>
            <input type="date" id="sh_effective" class="form-control" style="max-width:200px">
            <div style="color:#a08c72;font-size:12px">留空＝不限。設定後，這個班別只能排在該日（含）之後；批次改成此班別、自動套用也會略過生效日之前的日期。</div></div>
        <div class="checkbox"><label><input type="checkbox" id="sh_replace" checked> 日期重疊時取代（排入此班別時，同一人同一天已有的其他班別改成此班別；預設取代）</label>
            <div style="color:#a08c72;font-size:12px;margin-left:20px">取消勾選＝允許與其他班別並存（例如值班加排）。代理補班、已簽到、換班申請中的排班一律不被取代。排入前會先列出「哪段期間、哪個班別改成哪個班別」讓你確認。</div></div>
        <div class="checkbox"><label><input type="checkbox" id="sh_show_roster" checked> 顯示在排班表（月曆／排班單）　<span class="text-muted">取消勾選＝隱藏的日常班（如辦公室人員），不佔排班表版面</span></label>
            <div style="color:#a08c72;font-size:12px;margin-left:20px">不勾＝此班別只用於「定義正常上班時間」，不出現在排班表。適合辦公室固定日班等沒有換班需求者。</div></div>
        <hr style="margin:10px 0">
        <div class="checkbox"><label><input type="checkbox" id="sh_notify" checked onchange="R.updShiftHint()"> 排班後通知人員</label>
            <div style="color:#a08c72;font-size:12px;margin-left:20px">連續排班只在<b>第一天前一日</b>通知一次（遇假日提前到前一個工作日），期間內不重複洗版。</div></div>
        <div class="checkbox"><label><input type="checkbox" id="sh_notify_group"> 集體通知（一則列出此班別所有人員、日期、時間）</label>
            <div style="color:#a08c72;font-size:12px;margin-left:20px">不勾＝每人各收自己的班別通知；勾選＝同班別同期間的人收到同一則含完整名單。</div></div>
        <div style="color:#a08c72;font-size:12px;" id="sh_hint"></div>
    </div>
    <div class="modal-footer"><button class="btn btn-default" data-dismiss="modal">取消</button><button class="btn btn-warning" onclick="R.saveShift()"><i class="fa fa-save"></i> 儲存</button></div>
</div></div></div>

<!-- 紀錄 modal -->
<div class="modal fade" id="logModal" tabindex="-1"><div class="modal-dialog modal-lg"><div class="modal-content">
    <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button><h4 class="modal-title">紀錄</h4></div>
    <div class="modal-body">
        <div class="rst-logtabs">
            <div class="active" data-tab="board" onclick="R.logTab(this)">建立 / 刪除紀錄</div>
            <div data-tab="adjust" onclick="R.logTab(this)">調班紀錄（目前選取的表）</div>
        </div>
        <div id="logBoard"></div>
        <div id="logAdjust" style="display:none;"></div>
    </div>
    <div class="modal-footer"><button class="btn btn-default" data-dismiss="modal">關閉</button></div>
</div></div></div>

<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/fastclick.js"></script>
<script src="../../resource/js/nprogress.js"></script>
<script src="../../resource/js/custom.min.js"></script>
<script src="../../resource/js/Sortable.min.js"></script>
<script src="../../resource/js/eg_date_fmt.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_date_fmt.js') ?>"></script>
<script>
var RD = {
    api: '../../src/store/store_Roster_API.php',
    users: <?= json_encode($pickers['users'], JSON_UNESCAPED_UNICODE) ?>,
    shifts: <?= json_encode($pickers['shift_types'], JSON_UNESCAPED_UNICODE) ?>,
    palette: <?= json_encode($lanePalette) ?>,
    myid: <?= $MYID ?>,
    canCreate: <?= ($CAN_CREATE || $IS_ADMIN) ? 'true' : 'false' ?>,
    isAdmin: <?= $IS_ADMIN ? 'true' : 'false' ?>
};
var R = (function(){
    var scope='all', boards=[], curBoard=null, curYm=null, view='cal', calData=null, selIds=[], overlay=false, hiddenLanes={}, calExpanded={}, shiftExpanded={};

    function post(action,data){ data=data||{}; data.action=action;
        return $.post(RD.api,data,null,'json').fail(function(x){
            var m='操作失敗（'+x.status+'）'; try{ m=(JSON.parse(x.responseText).message)||m; }catch(e){}
            alert(m);
        });
    }
    /* ── 個人化顯示偏好（存 localStorage，每個使用者各自）── */
    var PREF={limit:4, expand:false};
    function prefKey(){ return 'roster_pref_'+RD.myid; }
    function prefLoad(){ try{ var v=JSON.parse(localStorage.getItem(prefKey())||'{}');
        if(v && typeof v==='object'){ if(+v.limit>0) PREF.limit=Math.min(30,+v.limit); PREF.expand=!!v.expand; } }catch(e){} }
    function prefSave(){ try{ localStorage.setItem(prefKey(), JSON.stringify(PREF)); }catch(e){} }
    function prefApply(){
        PREF.limit=Math.max(1,Math.min(30,+$('#prefLimit').val()||4));
        PREF.expand=$('#prefExpand').is(':checked');
        $('#prefLimit').val(PREF.limit);
        prefSave(); calExpanded={}; shiftExpanded={};
        if(calData) (view==='cal'?renderCalendar():renderList());
        if(shiftCalData) renderShiftCal();
    }
    function dayOpen(map,ds){ return (map[ds]===undefined) ? PREF.expand : map[ds]; }   // 未手動切換過→依個人預設

    function esc(s){ return $('<div>').text(s==null?'':s).html(); }
    function ym(d){ return d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0'); }
    function leaveHtml(c){ if(!c.leave) return '';
        return c.leave_full ? '<span class="leave-stamp" title="整天請假：'+esc(c.leave)+'（需調班）">休</span>'
                            : '<span class="leave-stamp half" title="半天/部分工時：'+esc(c.leave)+'">半</span>'; }

    /* ── 表清單 ── */
    function loadBoards(){
        post('list_boards',{scope:scope}).done(function(r){
            if(!r.success){ $('#boardList').html('<div style="padding:14px;color:#c0392b">'+esc(r.message)+'</div>'); return; }
            boards=r.boards; renderBoards();
        });
    }
    function renderBoards(){
        if(!boards.length){ $('#boardList').html('<div style="padding:14px;color:#a08c72;">尚無排班表'+(RD.canCreate?'，點右上「新增」建立':'')+'</div>'); return; }
        var h='<div style="padding:4px 12px;font-size:12px;color:#a08c72;border-bottom:1px solid #f0e9dc;">勾選多張＝疊加同曆檢視</div>';
        boards.forEach(function(b){
            var nmJs=esc(b.name).replace(/'/g,"\\\x27");
            var btns='';
            if(RD.canCreate) btns+='<button class="btn btn-xs btn-default" onclick="event.stopPropagation();R.copyBoard('+b.id+',\''+nmJs+'\')"><i class="fa fa-files-o"></i> 複製</button> ';
            if(b.can_edit) btns+='<button class="btn btn-xs btn-default" onclick="event.stopPropagation();R.openEditor('+b.id+')"><i class="fa fa-cog"></i> 編輯</button> '
                +'<button class="btn btn-xs btn-default" style="color:#c0392b" onclick="event.stopPropagation();R.deleteBoard('+b.id+',\''+nmJs+'\')"><i class="fa fa-trash"></i> 刪除</button>';
            var tools = btns ? '<div style="margin-top:5px">'+btns+'</div>' : '';
            h+='<div class="board-item'+(selIds.indexOf(b.id)>=0?' sel':'')+'" onclick="R.selectBoard('+b.id+')">'
              +'<div class="bname"><input type="checkbox" class="bsel" data-id="'+b.id+'" onclick="event.stopPropagation();R.onBsel()" '+(selIds.indexOf(b.id)>=0?'checked':'')+'> '+esc(b.name)+(b.status==='archived'?' <span class="label label-default">已封存</span>':'')+'</div>'
              +'<div class="bmeta">'+(b.is_mine?'我建立':'由 '+esc(b.owner_name))+' ・ '+b.lane_count+'欄 / '+b.member_count+'人</div>'
              +(b.next_my_duty?'<div class="bnext"><i class="fa fa-bell"></i> 我的下次值勤：'+b.next_my_duty+'</div>':'')
              +tools
              +'</div>';
        });
        $('#boardList').html(h);
    }
    function switchScope(el){ $('.rst-tab').removeClass('active'); $(el).addClass('active'); scope=$(el).data('scope'); loadBoards(); }
    function selectBoard(id){   // 點整列＝單選（含全功能）
        selIds=[id]; overlay=false; hiddenLanes={};
        curBoard=boards.find(function(b){return b.id===id;});
        curYm=curYm||ym(new Date());
        renderBoards();
        $('#calEmpty').hide(); $('#calArea').show();
        $('#ownerTools').toggle(!!(curBoard&&curBoard.can_edit));
        loadCalendar();
    }
    function onBsel(){
        selIds=$('.bsel:checked').map(function(){return +$(this).data('id');}).get();
        renderBoards();
        if(selIds.length===0){ overlay=false; curBoard=null; $('#calArea').hide(); $('#calEmpty').show(); return; }
        if(selIds.length===1){ selectBoard(selIds[0]); return; }
        // 多選 → 疊加唯讀
        overlay=true; curBoard=null; curYm=curYm||ym(new Date());
        $('#calEmpty').hide(); $('#calArea').show(); $('#ownerTools').hide();
        loadCalendarMulti();
    }
    function reloadCal(){ overlay?loadCalendarMulti():loadCalendar(); }

    /* ── 月曆 ── */
    function loadCalendar(){
        if(!curBoard) return;
        var fu=$('#filterPerson').val()||0;
        post('get_calendar',{id:curBoard.id, ym:curYm, filter_user:fu}).done(function(r){
            if(!r.success){ alert(r.message); return; }
            calData=r; $('#calBoardName').text(r.board.name);
            // 人員篩選下拉
            var cur=$('#filterPerson').val();
            var opt='<option value="0">全部人員</option>';
            r.people.forEach(function(p){ opt+='<option value="'+p.id+'">'+esc(p.name)+(p.left?'（已離職）':'')+'</option>'; });
            $('#filterPerson').html(opt).val(cur);
            if(view==='cal') renderCalendar(); else renderList();
        });
    }
    function loadCalendarMulti(){
        if(selIds.length<2) return;
        var fu=$('#filterPerson').val()||0;
        post('get_calendar_multi',{ids:selIds.join(','), ym:curYm, filter_user:fu}).done(function(r){
            if(!r.success){ alert(r.message); return; }
            calData=r;
            var key=(r.boards_meta||[]).map(function(m){return '<span style="margin-right:10px"><span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:'+m.color+';margin-right:3px"></span>'+esc(m.name)+'</span>';}).join('');
            $('#calBoardName').html('<span style="font-weight:normal">疊加：</span>'+key);
            var cur=$('#filterPerson').val();
            var opt='<option value="0">全部人員</option>';
            r.people.forEach(function(p){ opt+='<option value="'+p.id+'">'+esc(p.name)+(p.left?'（已離職）':'')+'</option>'; });
            $('#filterPerson').html(opt).val(cur);
            if(view==='cal') renderCalendar(); else renderList();
        });
    }
    function laneMap(){ var m={}; (calData.lanes||[]).forEach(function(l){ m[l.id]=l; }); return m; }
    function laneColor(l,i){ return (l&&l.color)||RD.palette[i%RD.palette.length]; }

    function renderCalendar(){
        $('#calView').show(); $('#listView').hide();
        var lm=laneMap(), hol={}, mk={};
        (calData.holidays||[]).forEach(function(d){hol[d]=1;}); (calData.makeup||[]).forEach(function(d){mk[d]=1;});
        renderLaneBar();
        var html='';
        calData.months.forEach(function(mo){ html+=monthGrid(mo,lm,hol,mk); });
        $('#calMonths').html(html);
    }
    function renderLaneBar(){
        var lanes=calData.lanes||[];
        if(overlay || lanes.length<2){ $('#laneBar').empty(); return; }
        var h='<span style="font-size:12px;color:#a08c72;align-self:center;margin-right:2px">項目（點擊顯示/隱藏）：</span>';
        lanes.forEach(function(l,i){
            var col=laneColor(l,i), off=hiddenLanes[l.id]?' off':'';
            h+='<span class="lane-tag'+off+'" style="background:'+col+'" onclick="R.toggleLane('+l.id+')">'+esc(l.lane_name)+'</span>';
        });
        $('#laneBar').html(h);
    }
    function toggleLane(id){ hiddenLanes[id]=!hiddenLanes[id]; if(view==='cal') renderCalendar(); else renderList(); }
    function monthGrid(mo,lm,hol,mk){
        var y=+mo.slice(0,4), m=+mo.slice(5,7);
        var first=new Date(y,m-1,1), start=first.getDay(), dim=new Date(y,m,0).getDate();
        var wd=['日','一','二','三','四','五','六'];
        var h='<div class="cal-month"><h4>'+y+' 年 '+m+' 月</h4><table class="cal"><tr>';
        wd.forEach(function(w,i){ h+='<th'+(i===0?' style="color:#c0562c"':'')+'>'+w+'</th>'; });
        h+='</tr><tr>';
        var col=0;
        for(var i=0;i<start;i++){ h+='<td class="empty"></td>'; col++; }
        for(var day=1;day<=dim;day++){
            var ds=mo+'-'+String(day).padStart(2,'0');
            var dow=new Date(y,m-1,day).getDay();
            var cls='';
            if(hol[ds]) cls+=' holiday'; if(mk[ds]) cls+=' makeup'; if(dow===0) cls+=' sun';
            if(ds===calData.today) cls+=' today';
            var tag=hol[ds]?'<span class="tag">休</span>':(mk[ds]?'<span class="tag">補</span>':'');
            h+='<td class="'+cls.trim()+'" onclick="R.openDay(\''+ds+'\')"><div class="dnum">'+day+tag+'</div>';
            var cells=(calData.cells[ds]||[]).filter(function(c){ return !hiddenLanes[c.lane_id]; });
            var open=dayOpen(calExpanded,ds), shown=0, more=0;
            cells.forEach(function(c){
                if(!open && shown>=PREF.limit){ more++; return; }
                shown++;
                var l=lm[c.lane_id], idx=(calData.lanes||[]).indexOf(l);
                var lcol=c.color||laneColor(l,idx);
                var tag=c.color?(c.board_name||c.lane_name||''):(l?l.lane_name:''); // 單表=項目名;多表=表名
                var tip=tag+'：'+c.name+(c.leave?'（'+(c.leave_full?'整天請假,未調班':'半天/部分:'+c.leave)+'）':'')+(c.pending?'（申請調班中）':'')+(c.sign&&c.signed_at?'（已簽 '+c.signed_at+'）':'')+(c.mine?'（我）':'');
                h+='<div class="chip'+(c.sign?' signed':'')+(c.left?' left':'')+(c.adjusted?' adj':'')+(c.mine?' mine':'')+(c.pending?' pending':'')+(c.leave?(c.leave_full?' onleave':' onleave half'):'')+'" style="border-left-color:'+lcol+'" title="'+esc(tip)+'">'
                  +(c.pending?'<i class="fa fa-clock-o"></i>':(c.sign?'<span class="stamp">簽</span>':''))
                  +'<span class="chip-nm">'+esc(c.name)+'</span>'
                  +leaveHtml(c)
                  +'</div>';
            });
            if(more>0) h+='<div class="chip-more" onclick="event.stopPropagation();R.calExpand(\''+ds+'\')">⋯ 還有 '+more+' 人</div>';
            else if(open && cells.length>PREF.limit) h+='<div class="chip-more" onclick="event.stopPropagation();R.calExpand(\''+ds+'\')">收合</div>';
            h+='</td>'; col++;
            if(col%7===0 && day<dim) h+='</tr><tr>';
        }
        while(col%7!==0){ h+='<td class="empty"></td>'; col++; }
        h+='</tr></table></div>';
        return h;
    }

    function renderList(){
        $('#calView').hide(); $('#listView').show(); renderLaneBar();
        var lm=laneMap(), rows=[];
        Object.keys(calData.cells).sort().forEach(function(d){
            calData.cells[d].forEach(function(c){ if(!hiddenLanes[c.lane_id]) rows.push({d:d,c:c}); });
        });
        if(!rows.length){ $('#listView').html('<div style="color:#a08c72;padding:16px">此區間無排班</div>'); return; }
        var h='<table class="rst-list"><tr><th>日期</th><th>'+(calData.board.multi?'表 · 項目':'輪值項目')+'</th><th>負責人</th><th>狀態</th><th>操作</th></tr>';
        rows.forEach(function(x){
            var l=lm[x.c.lane_id]; var lbl=x.c.color?((x.c.board_name?x.c.board_name+' · ':'')+(x.c.lane_name||'')):(l?l.lane_name:'');
            h+='<tr><td>'+x.d+'</td><td>'+(x.c.color?'<span style="display:inline-block;width:9px;height:9px;border-radius:2px;background:'+x.c.color+';margin-right:4px"></span>':'')+esc(lbl)+'</td>'
              +'<td>'+esc(x.c.name)+' '+leaveHtml(x.c)+(x.c.left?' <span class="label label-default">離職</span>':'')+(x.c.adjusted?' <span class="label label-warning">調</span>':'')+'</td>'
              +'<td>'+(x.c.sign?'<span style="color:#C0762C"><span class="stamp" style="color:#c0392b;border-color:#c0392b">簽</span> 已簽 '+(x.c.signed_at||'')+'</span>':'<span style="color:#a08c72">未簽</span>')+'</td>'
              +'<td>'+actionBtns(x.c,x.d)+'</td></tr>';
        });
        h+='</table>';
        $('#listView').html(h);
    }
    function actionBtns(c,d){
        if(calData.board.multi) return '<span style="color:#a08c72">疊加檢視（唯讀）</span>';
        if(c.pending){
            var pb='<span class="label" style="background:#b5651d">申請調班中</span>';
            if(c.mine || calData.board.can_edit) pb+=' <button class="btn btn-xs btn-default" onclick="R.cancelSwap('+c.pending+')">取消申請</button>';
            return pb;
        }
        var b='';
        if(calData.board.sign_required && c.can_sign){   // 只能簽自己負責的
            b+= c.sign? '<button class="btn btn-xs btn-default" onclick="R.sign('+c.aid+',0)">取消簽核</button>'
                      : '<button class="btn btn-xs btn-warning" onclick="R.sign('+c.aid+',1)">簽核</button> ';
        }
        // 只能對調自己的班；管理員/建立者也可對任何格發起（免對方同意）
        if(c.mine || calData.board.swap_bypass) b+=' <button class="btn btn-xs btn-default" onclick="R.openSwap('+c.aid+')">對調</button>';
        return b||'—';
    }

    /* ── 當日 modal ── */
    function openDay(ds){
        if(!calData) return;
        var cells=calData.cells[ds]||[], lm=laneMap();
        $('#dayTitle').text(ds+' 排班');
        if(!cells.length){ $('#dayBody').html('<div style="color:#a08c72">當天無排班</div>'); }
        else{
            var h='<table class="rst-list" style="width:100%"><tr><th>'+(calData.board.multi?'表 · 項目':'輪值項目')+'</th><th>負責人</th><th>狀態</th><th>操作</th></tr>';
            cells.forEach(function(c){ var l=lm[c.lane_id]; var lbl=c.color?((c.board_name?c.board_name+' · ':'')+(c.lane_name||'')):(l?l.lane_name:'');
                h+='<tr'+(c.mine?' style="background:#fbf3e6"':'')+'><td>'+(c.color?'<span style="display:inline-block;width:9px;height:9px;border-radius:2px;background:'+c.color+';margin-right:4px"></span>':'')+esc(lbl)+'</td><td>'+esc(c.name)+' '+leaveHtml(c)+(c.mine?' <span class="label label-warning">我</span>':'')+(c.left?'（離職）':'')+'</td>'
                  +'<td>'+(c.sign?'<span style="color:#C0762C">已簽 '+(c.signed_at||'')+'</span>':'未簽')+'</td><td>'+actionBtns(c,ds)+'</td></tr>';
            });
            h+='</table>'; $('#dayBody').html(h);
        }
        $('#dayModal').modal('show');
    }
    function sign(aid,to){
        post(to?'sign':'unsign',{aid:aid}).done(function(r){ if(!r.success){alert(r.message);return;} loadCalendar(); refreshDay(); });
    }
    function refreshDay(){ if($('#dayModal').is(':visible')){ var t=$('#dayTitle').text().slice(0,10); setTimeout(function(){openDay(t);},200);} }
    function findCell(aid){ var f=null; Object.keys(calData.cells).forEach(function(d){ calData.cells[d].forEach(function(c){ if(c.aid===aid){f=c;f.__d=d;} }); }); return f; }
    function laneName(id){ var l=laneMap()[id]; return l?l.lane_name:''; }
    // 找出「這一格所屬的換手單位（連續同一人的整段）」的起訖
    function blockRange(laneId, userId, date){
        var arr=[];
        Object.keys(calData.cells).forEach(function(d){ (calData.cells[d]||[]).forEach(function(c){ if(c.lane_id===laneId) arr.push({d:d,u:c.user_id}); }); });
        arr.sort(function(a,b){return a.d<b.d?-1:1;});
        var idx=-1; for(var k=0;k<arr.length;k++){ if(arr[k].d===date){ idx=k; break; } }
        if(idx<0) return {from:date,to:date};
        var i=idx,j=idx;
        while(i>0 && arr[i-1].u===userId) i--;
        while(j<arr.length-1 && arr[j+1].u===userId) j++;
        return {from:arr[i].d, to:arr[j].d};
    }
    function openSwap(aid){
        var c=findCell(aid); if(!c) return;
        var mem=(calData.lane_members&&calData.lane_members[c.lane_id])||[];
        var others=mem.filter(function(m){return m.id!==c.user_id;});
        if(!others.length){ alert('此輪值項目沒有其他同組人員可對調'); return; }
        var blk=blockRange(c.lane_id, c.user_id, c.__d);   // 該換手單位整段（如整週）
        window.__sw={aid:aid, lane:c.lane_id, myUser:c.user_id};
        var opts=others.map(function(m){return '<option value="'+m.id+'">'+esc(m.name)+'</option>';}).join('');
        var bypass=calData.board.swap_bypass;
        var html='<div style="margin-bottom:6px">'+(c.mine?'你':esc(c.name))+'的班：<b>'+c.__d+'</b>（'+esc(laneName(c.lane_id))+'）</div>'
            +'<label>跟哪位同組人員對調</label><select id="swU" class="form-control" onchange="R.swDays()">'+opts+'</select>'
            +'<div style="margin-top:8px"><label style="font-weight:400"><input type="radio" name="swScope" value="single" checked onchange="R.swScope()"> 只換這一天，選對方的某一天對調</label></div>'
            +'<div><label style="font-weight:400"><input type="radio" name="swScope" value="range" onchange="R.swScope()"> 整段對調（換手單位 '+blk.from+' ~ '+blk.to+' 整段互換）</label></div>'
            +'<div id="swSingle" style="margin-top:4px"><label>對方的哪一天</label><select id="swDay" class="form-control"></select></div>'
            +'<div id="swRange" style="display:none;margin-top:4px"><div class="row"><div class="col-xs-6"><label>起</label><input type="date" id="swFrom" class="form-control" value="'+blk.from+'"></div><div class="col-xs-6"><label>迄</label><input type="date" id="swTo" class="form-control" value="'+blk.to+'"></div></div></div>'
            +'<input id="swNote" class="form-control" placeholder="備註（選填）" style="margin-top:8px">'
            +(bypass?'<div style="color:#8a7a63;font-size:12px;margin-top:6px"><i class="fa fa-info-circle"></i> 你是管理員/建立者，將直接對調，免對方同意。</div>':'<div style="color:#8a7a63;font-size:12px;margin-top:6px"><i class="fa fa-info-circle"></i> 送出後需對方按「同意」才會生效。</div>');
        showPrompt('申請對調', html, submitSwap);
        swDays();
    }
    function swScope(){ var r=$('[name=swScope]:checked').val()==='range'; $('#swRange').toggle(r); $('#swSingle').toggle(!r); }
    function swDays(){
        var u=+$('#swU').val(), lane=window.__sw.lane, opts='';
        Object.keys(calData.cells).sort().forEach(function(d){
            if(d<calData.today) return;
            calData.cells[d].forEach(function(cc){ if(cc.lane_id===lane && cc.user_id===u && !cc.pending) opts+='<option value="'+cc.aid+'">'+d+'</option>'; });
        });
        $('#swDay').html(opts||'<option value="">（此人目前月份無可對調的班，改用整段對調）</option>');
    }
    function submitSwap(){
        var scope=$('[name=swScope]:checked').val(), note=$('#swNote').val(), u=+$('#swU').val(), sw=window.__sw;
        if(scope==='single'){
            var toAid=+$('#swDay').val(); if(!toAid){ alert('請選對方的一天，或改用整段對調'); return; }
            post('request_swap',{from_aid:sw.aid,to_aid:toAid,note:note}).done(afterSwap);
        } else {
            var f=$('#swFrom').val(), t=$('#swTo').val(); if(!f||!t){ alert('請選起訖日'); return; }
            post('request_swap_range',{board_id:curBoard.id,lane_id:sw.lane,date_from:f,date_to:t,counterpart_id:u,from_user_id:sw.myUser,note:note}).done(afterSwap);
        }
    }
    function afterSwap(r){ if(!r.success){ alert(r.message); return; } $('#promptModal').modal('hide');
        alert(r.mode==='done'?('已對調'+(r.affected?('（'+r.affected+' 筆）'):'')):'已送出對調申請，待對方同意'); loadCalendar(); refreshDay(); loadMySwaps(); }
    function cancelSwap(id){ post('cancel_swap',{req_id:id}).done(function(r){ if(!r.success){alert(r.message);return;} loadCalendar(); refreshDay(); loadMySwaps(); }); }
    function respondSwap(id,agree){ post('respond_swap',{req_id:id,decision:agree?'agree':'reject'}).done(function(r){ if(!r.success){alert(r.message);return;} loadMySwaps(); if(curBoard) loadCalendar(); }); }
    function loadMySwaps(){
        post('list_my_swaps',{}).done(function(r){ if(!r.success) return;
            var inbox=r.inbox||[], sent=r.sent||[];
            if(!inbox.length && !sent.length){ $('#swapBar').hide(); return; }
            var h='';
            inbox.forEach(function(s){ h+='<div class="swap-item"><i class="fa fa-inbox"></i> <b>'+esc(s.requester)+'</b> 想跟你對調 '+(s.scope==='range'?(s.date_from+'~'+s.date_to):s.date_from)+'（'+esc(s.board_name)+(s.lane_name?' / '+esc(s.lane_name):'')+'）'+(s.note?'　備註：'+esc(s.note):'')+' <button class="btn btn-xs btn-warning" onclick="R.respondSwap('+s.id+',1)">同意</button> <button class="btn btn-xs btn-default" onclick="R.respondSwap('+s.id+',0)">不同意</button></div>'; });
            sent.forEach(function(s){ h+='<div class="swap-item" style="color:#8a7a63"><i class="fa fa-paper-plane-o"></i> 你申請跟 '+esc(s.counterpart)+' 對調 '+(s.scope==='range'?(s.date_from+'~'+s.date_to):s.date_from)+'（等待同意）<button class="btn btn-xs btn-default" onclick="R.cancelSwap('+s.id+')">取消</button></div>'; });
            $('#swapInboxBox').html(h); $('#swapBar').show();
        });
    }

    /* ── 區間對調（建立者/管理員：兩人在區間內互換，免同意）── */
    function openRange(){
        if(!curBoard) return;
        var lo=''; (calData.lanes||[]).forEach(function(l){ lo+='<option value="'+l.id+'">'+esc(l.lane_name)+'</option>'; });
        $('#rg_lane').html(lo);
        $('#rg_from').val(calData.today); $('#rg_to').val(calData.today); $('#rg_note').val('');
        rgLaneChange();
        $('#rangeModal').modal('show');
    }
    function rgLaneChange(){
        var lid=+$('#rg_lane').val()||0;
        var list=(calData.lane_members&&calData.lane_members[lid])||[];
        var opt=list.map(function(m){return '<option value="'+m.id+'">'+esc(m.name)+'</option>';}).join('');
        $('#rg_from_user,#rg_to_user').html(opt||'<option value="">（此項目尚未設定人員）</option>');
    }
    function submitRange(){
        var a=$('#rg_from_user').val(), b=$('#rg_to_user').val();
        if(a===b){ alert('甲乙不能是同一人'); return; }
        post('request_swap_range',{board_id:curBoard.id,lane_id:$('#rg_lane').val(),date_from:$('#rg_from').val(),date_to:$('#rg_to').val(),
            from_user_id:a,counterpart_id:b,note:$('#rg_note').val()}).done(function(r){
            if(!r.success){alert(r.message);return;} $('#rangeModal').modal('hide');
            alert(r.mode==='done'?('已對調 '+(r.affected||0)+' 筆'):'已送出對調申請'); loadCalendar();
        });
    }
    /* ── 名單異動（從某週起）── */
    var PL={members:[],adds:[],start:0,laneShared:false};
    function openPlan(){
        if(!curBoard||!calData) return;
        PL.laneShared=(calData.board.member_mode==='shared_pool');
        var lo=''; (calData.lanes||[]).forEach(function(l){ lo+='<option value="'+l.id+'">'+esc(l.lane_name)+'</option>'; });
        $('#pl_lane').html(lo); $('#pl_lane_wrap').toggle(!PL.laneShared);
        $('#pl_date').val(calData.today); $('#pl_note').val(''); $('#pl_add_turn').val('');
        $('#pl_add_user').html('<option value="">請選擇</option>'+userOptions());
        PL.adds=[]; planLoad(); $('#planModal').modal('show');
    }
    function planLoad(){
        var d=$('#pl_date').val(); if(!d) return;
        PL.adds=[];
        post('plan_info',{board_id:curBoard.id,lane_id:PL.laneShared?0:$('#pl_lane').val(),date:d}).done(function(r){
            if(!r.success){ alert(r.message); return; }
            PL.members=r.members; PL.start=r.holder;
            var hn=''; r.members.forEach(function(m){ if(m.id===r.holder) hn=m.name; });
            $('#pl_info').html('異動將從 <b>'+egFmtDate(r.effective)+'</b> 這一週起生效'+(hn?'；此週原本由 <b>'+esc(hn)+'</b> 值班':'')+'。'+(r.can_past?' <span style="color:#8a7a63">（超級管理員可改過去的週，已簽到的班不會被更動）</span>':''));
            var h='';
            if(r.plans&&r.plans.length){ h='<b>已設定的異動：</b>'; r.plans.forEach(function(p){
                h+='<div>・'+egFmtDate(p.from)+' 起　先值：'+esc(p.start)+'　名單：'+esc(p.members.join('、'))+(p.note?'　（'+esc(p.note)+'）':'')
                  +' <a href="#" onclick="R.planDel('+p.id+');return false;" style="color:#c0392b">取消這筆異動</a></div>'; }); }
            $('#pl_history').html(h);
            planRender();
        });
    }
    function planRender(){
        var h='<table class="table table-condensed" style="margin:0"><tbody>';
        PL.members.forEach(function(m,i){
            h+='<tr><td style="width:34px;text-align:center">'+(i+1)+'</td>'
              +'<td><label style="margin:0;font-weight:400"><input type="radio" name="pl_start" value="'+m.id+'" '+(m.id===PL.start?'checked':'')+' onchange="R.planStart('+m.id+')"> 先值</label></td>'
              +'<td>'+esc(m.name)+'</td>'
              +'<td style="text-align:right;white-space:nowrap">'
              +'<button class="btn btn-xs btn-default" onclick="R.planMove('+i+',-1)"'+(i===0?' disabled':'')+'>↑</button> '
              +'<button class="btn btn-xs btn-default" onclick="R.planMove('+i+',1)"'+(i===PL.members.length-1?' disabled':'')+'>↓</button> '
              +'<button class="btn btn-xs btn-default" style="color:#c0392b" onclick="R.planRemove('+i+')">離開</button></td></tr>';
        });
        if(!PL.members.length) h+='<tr><td style="color:#a08c72;padding:10px">（名單目前是空的，請在下方加入人員）</td></tr>';
        $('#pl_list').html(h+'</tbody></table>');
        var a=''; PL.adds.forEach(function(x,i){
            a+='<div>＋新人 <b>'+esc(x.name)+'</b>　'+(x.turn?('首次輪到：'+egFmtDate(x.turn)):'排在名單最後')
              +' <a href="#" onclick="R.planAddDel('+i+');return false;" style="color:#c0392b">移除</a></div>'; });
        $('#pl_adds').html(a);
        // 新增人員只列「不在目前名單」的人（含剛加入、尚未套用的新人）
        var used={}; PL.members.forEach(function(m){used[m.id]=1;}); PL.adds.forEach(function(x){used[x.uid]=1;});
        var o='<option value="">請選擇</option>'; RD.users.forEach(function(u){ if(!used[u.id]) o+='<option value="'+u.id+'">'+esc(u.user_cname+posText(u))+'</option>'; });
        $('#pl_add_user').html(o);
    }
    function planStart(id){ PL.start=id; }
    function planMove(i,dir){ var j=i+dir; if(j<0||j>=PL.members.length) return; var t=PL.members[i]; PL.members[i]=PL.members[j]; PL.members[j]=t; planRender(); }
    function planRemove(i){ var m=PL.members.splice(i,1)[0]; if(m&&m.id===PL.start) PL.start=0; planRender(); }
    function planAdd(){
        var u=+$('#pl_add_user').val(); if(!u){ alert('請先選要加入的人'); return; }
        if(PL.members.some(function(m){return m.id===u;})||PL.adds.some(function(x){return x.uid===u;})){ alert('此人已在名單中'); return; }
        var nm=''; RD.users.forEach(function(x){ if(+x.id===u) nm=x.user_cname; });
        PL.adds.push({uid:u,name:nm,turn:$('#pl_add_turn').val()});
        $('#pl_add_user').val(''); $('#pl_add_turn').val(''); planRender();
    }
    function planAddDel(i){ PL.adds.splice(i,1); planRender(); }
    function planSave(){
        if(!PL.members.length && !PL.adds.length){ alert('異動後名單不能是空的'); return; }
        post('plan_save',{board_id:curBoard.id,lane_id:PL.laneShared?0:$('#pl_lane').val(),date:$('#pl_date').val(),
            members:JSON.stringify(PL.members.map(function(m){return m.id;})),
            adds:JSON.stringify(PL.adds.map(function(x){return {uid:x.uid,turn_date:x.turn||''};})),
            start_uid:PL.start||0,note:$('#pl_note').val()}).done(function(r){
            if(!r.success){ alert(r.message); return; }
            $('#planModal').modal('hide'); alert('已套用：從 '+egFmtDate(r.effective)+' 起的名單異動'); loadCalendar();
        });
    }
    function planDel(id){
        if(!confirm('取消這筆名單異動？之後的排班會依異動前的順序重新排。')) return;
        post('plan_delete',{id:id}).done(function(r){ if(!r.success){alert(r.message);return;} planLoad(); loadCalendar(); });
    }
    function posText(u){ var p=[u.position_name,u.department_name].filter(Boolean).join('・'); return p?'（'+p+'）':''; }
    // 留職停薪／育嬰留停者標記假別與期間（仍可排班，但班表上不顯示）
    function leaveTag(u){
        if(!u || !+u.on_leave) return '';
        var period=(u.leave_start||u.leave_end)?((u.leave_start||'—')+'~'+(u.leave_end||'未定')):'期間未登錄請假單';
        return ' <span class="label" style="background:#C0392B;font-size:10px">'+esc(u.leave_label||'長期請假')+' '+esc(period)+'</span>';
    }
    function posLabel(u){ var t=posText(u); return (t?' <span class="pos">'+esc(t)+'</span>':'')+leaveTag(u); }
    function userOptions(mode){ // mode -1: 不含空; 0: 一般
        var o=''; RD.users.forEach(function(u){ o+='<option value="'+u.id+'">'+esc(u.user_cname+posText(u))+'</option>'; }); return o;
    }

    /* ── 通用 prompt modal（動態） ── */
    function showPrompt(title,bodyHtml,onOk){
        if(!$('#promptModal').length){
            $('body').append('<div class="modal fade" id="promptModal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">'
              +'<div class="modal-header"><button class="close" data-dismiss="modal">&times;</button><h4 class="modal-title" id="pmTitle"></h4></div>'
              +'<div class="modal-body" id="pmBody"></div>'
              +'<div class="modal-footer"><button class="btn btn-default" data-dismiss="modal">取消</button><button class="btn btn-warning" id="pmOk">確定</button></div>'
              +'</div></div></div>');
        }
        $('#pmTitle').text(title); $('#pmBody').html(bodyHtml); $('#pmOk').off('click').on('click',onOk); $('#promptModal').modal('show');
    }

    /* ── 編輯器 ── */
    function openEditor(id){
        resetEditor();
        if(id){ post('get_board',{id:id}).done(function(r){ if(!r.success){alert(r.message);return;} fillEditor(r); $('#editorModal').modal('show'); }); }
        else { $('#edTitle').text('新增排班表'); $('#ed_start').val(calData?calData.today:new Date().toISOString().slice(0,10)); addLane(); onModeChange(); onCadenceChange(); onRotateChange(); renderVis([]); $('#editorModal').modal('show'); }
    }
    function openEditorCurrent(){ if(curBoard) openEditor(curBoard.id); }
    function resetEditor(){ $('#ed_id,#ed_name,#ed_purpose,#ed_end').val(''); $('#lanesBox').empty(); $('#ed_member_mode').val('per_lane'); $('#ed_cadence').val('daily'); $('#ed_rotate').val('each'); $('#ed_rotate_n').val(1); $('#ed_sign').prop('checked',true); }
    function fillEditor(r){
        var b=r.board;
        var rot=b.rotate_unit; if(rot==='weekly')rot='week'; if(rot==='monthly')rot='month'; // 舊值相容
        $('#edTitle').text('編輯：'+b.name);
        $('#ed_id').val(b.id); $('#ed_name').val(b.name); $('#ed_purpose').val(b.purpose); $('#ed_start').val(b.start_date); $('#ed_end').val(b.end_date||'');
        $('#ed_member_mode').val(b.member_mode); $('#ed_cadence').val(b.exec_cadence);
        $('#ed_rotate').val(rot); $('#ed_rotate_n').val(b.rotate_n||1); $('#ed_sign').prop('checked',b.sign_required==1);
        $('#lanesBox').empty();
        (r.lanes||[]).forEach(function(l){ addLane(l); });
        onModeChange(); onCadenceChange(b); onRotateChange();
        if(b.member_mode==='shared_pool') buildPicker($('#sharedPicker'), r.shared_members);
        renderVis(r.visibility||[]);
    }
    function onRotateChange(){
        var v=$('#ed_rotate').val(), showN=(v!=='each')&&RD.isAdmin;
        $('#rotEvery').toggle(showN); $('#ed_rotate_n').toggle(showN);
        var n=RD.isAdmin?($('#ed_rotate_n').val()||1):1;
        var unit={week:'週',month:'月',day:'個工作天'}[v]||'';
        $('#rotHint').text(v==='each'?'每個排班日就輪下一人。':('同一人連續 '+n+' '+unit+' 後換下一人。'));
    }
    function onModeChange(){
        var per = $('#ed_member_mode').val()==='per_lane';
        $('#sharedPoolBox').toggle(!per);
        $('.lane-members').toggle(per);
        if(!per && !$('#sharedPicker').data('built')) buildPicker($('#sharedPicker'), []);
    }
    function onCadenceChange(b){
        var c=$('#ed_cadence').val(), h='';
        if(c==='weekly'){
            h='<label>每週方式</label><div style="margin-bottom:6px"><label style="font-weight:normal"><input type="radio" name="wkmode" value="days" checked onchange="R.toggleWk()"> 指定星期幾</label> &nbsp;'
             +'<label style="font-weight:normal"><input type="radio" name="wkmode" value="auto" onchange="R.toggleWk()"> 自動平均分散</label></div>'
             +'<div id="wkDays">'+['一','二','三','四','五','六','日'].map(function(w,i){return '<label class="checkbox-inline"><input type="checkbox" class="wkd" value="'+(i+1)+'">'+w+'</label>';}).join('')+'</div>'
             +'<div id="wkAuto" style="display:none">每週 <input type="number" id="ed_count" class="no-spin form-control" style="width:70px;display:inline-block" min="1" value="1"> 次</div>'
             +holidayPolicy();
        } else if(c==='monthly'){
            h='<label>每月方式</label><div style="margin-bottom:6px"><label style="font-weight:normal"><input type="radio" name="momode" value="days" checked onchange="R.toggleMo()"> 指定每月幾號</label> &nbsp;'
             +'<label style="font-weight:normal"><input type="radio" name="momode" value="auto" onchange="R.toggleMo()"> 自動平均分散</label></div>'
             +'<div id="moDays"><input type="text" id="ed_monthdays" class="form-control" placeholder="例：1,15,28（逗號分隔）"></div>'
             +'<div id="moAuto" style="display:none">每月 <input type="number" id="ed_count" class="no-spin form-control" style="width:70px;display:inline-block" min="1" value="1"> 次</div>'
             +holidayPolicy();
        } else { h='<div style="color:#a08c72;padding-top:24px">每個工作天都排班（依行事曆自動略過假日）。</div>'; }
        $('#cadenceExtra').html(h);
        if(b){ // 回填
            if(c==='weekly'){
                if(b.exec_weekdays){ $('[name=wkmode][value=days]').prop('checked',true); b.exec_weekdays.split(',').forEach(function(d){ $('.wkd[value="'+d+'"]').prop('checked',true); }); }
                else { $('[name=wkmode][value=auto]').prop('checked',true); $('#ed_count').val(b.exec_count); } toggleWk();
            } else if(c==='monthly'){
                if(b.exec_monthdays){ $('[name=momode][value=days]').prop('checked',true); $('#ed_monthdays').val(b.exec_monthdays); }
                else { $('[name=momode][value=auto]').prop('checked',true); $('#ed_count').val(b.exec_count); } toggleMo();
            }
            $('#ed_policy').val(b.holiday_policy);
        }
    }
    function holidayPolicy(){ return '<div style="margin-top:8px"><label>遇假日</label> <select id="ed_policy" class="form-control input-sm" style="width:150px;display:inline-block">'
        +'<option value="skip">跳過不排</option><option value="postpone">順延到下個工作天</option><option value="advance">提前到上個工作天</option></select></div>'; }
    function toggleWk(){ var a=$('[name=wkmode]:checked').val()==='auto'; $('#wkAuto').toggle(a); $('#wkDays').toggle(!a); }
    function toggleMo(){ var a=$('[name=momode]:checked').val()==='auto'; $('#moAuto').toggle(a); $('#moDays').toggle(!a); }

    // 輪值項目
    function addLane(l){
        l=l||{}; var i=$('#lanesBox .lane-row').length;
        var color=l.color||RD.palette[i%RD.palette.length];
        var sw=RD.palette.map(function(c){ return '<span class="swatch'+(c===color?' on':'')+'" style="background:'+c+'" data-c="'+c+'" onclick="R.pickColor(this)"></span>'; }).join('');
        var shiftOpt='<option value="">（不綁班別）</option>'+RD.shifts.map(function(s){ return '<option value="'+s.shift_type_id+'"'+(l.shift_type_id==s.shift_type_id?' selected':'')+'>'+esc(s.shift_name)+'</option>'; }).join('');
        var $row=$('<div class="lane-row">'
            +'<div style="flex:1">'
              +'<input type="hidden" class="lane-id" value="'+(l.id||'')+'">'
              +'<div class="row"><div class="col-sm-5"><input type="text" class="form-control input-sm lane-name" placeholder="輪值項目名稱(男廁/早班…)" value="'+esc(l.lane_name||'')+'"></div>'
              +'<div class="col-sm-4"><div class="lane-color" data-color="'+color+'">'+sw+'</div></div>'
              +'<div class="col-sm-3"><select class="form-control input-sm lane-shift">'+shiftOpt+'</select></div></div>'
              +'<div class="lane-members" style="margin-top:6px"><small>此欄人員（依序輪值）</small><div class="picker lane-picker"></div></div>'
            +'</div>'
            +'<button class="btn btn-xs btn-default" onclick="R.delLane(this)"><i class="fa fa-trash"></i></button>'
            +'</div>');
        $('#lanesBox').append($row);
        buildPicker($row.find('.lane-picker'), l.members||[]);
        onModeChange();
    }
    function delLane(btn){ $(btn).closest('.lane-row').remove(); }
    function pickColor(sp){ var $w=$(sp).closest('.lane-color'); $w.find('.swatch').removeClass('on'); $(sp).addClass('on'); $w.attr('data-color',$(sp).data('c')); }

    // 人員 picker widget（可多選加入、拖拉排序、三欄、顯示職稱）
    function buildPicker($box, ids){
        $box.data('built',true);
        $box.html('<button type="button" class="btn btn-xs btn-warning pk-addbtn"><i class="fa fa-user-plus"></i> 加入人員（可多選）</button><div class="pk-grid"></div>');
        $box.find('.pk-addbtn').on('click',function(){ openAddMembers($box); });
        var grid=$box.find('.pk-grid')[0];
        if(window.Sortable) Sortable.create(grid,{animation:150,ghostClass:'sortable-ghost',onEnd:function(){renumber($box);}});
        (ids||[]).forEach(function(id){ addToPicker($box,id); });
        renumber($box);
    }
    function openAddMembers($box){
        var have={}; pickerIds($box).forEach(function(id){have[id]=1;});
        var list=RD.users.filter(function(u){return !have[u.id];});
        if(!list.length){ alert('沒有可加入的人員（都已加入或無在職人員）'); return; }
        var body='<input class="form-control input-sm" id="msSearch" placeholder="搜尋姓名 / 部門 / 職稱" oninput="R.msFilter()" style="margin-bottom:6px">'
            +'<div style="margin-bottom:4px"><a href="#" onclick="R.msAll(true);return false;">全選</a> ｜ <a href="#" onclick="R.msAll(false);return false;">全不選</a></div>'
            +'<div style="max-height:320px;overflow:auto;border:1px solid #e4d8c6;border-radius:4px;padding:4px" id="msList">'
            + list.map(function(u){ return '<label class="msitem" style="display:block;font-weight:normal;margin:1px 0"><input type="checkbox" value="'+u.id+'"> '+esc(u.user_cname)+posLabel(u)+'</label>'; }).join('')
            +'</div>';
        showPrompt('加入人員（可多選）', body, function(){
            $('#msList input:checked').each(function(){ addToPicker($box, this.value); });
            renumber($box); $('#promptModal').modal('hide');
        });
    }
    function msFilter(){ var q=$('#msSearch').val().toLowerCase(); $('#msList .msitem').each(function(){ $(this).toggle($(this).text().toLowerCase().indexOf(q)>=0); }); }
    function msAll(v){ $('#msList .msitem:visible input').prop('checked',v); }
    function addToPicker($box,id){
        id=String(id); if($box.find('.pk-item[data-id="'+id+'"]').length) return;
        var u=RD.users.find(function(x){return String(x.id)===id;});
        var nm=u?u.user_cname:('#'+id);
        var $it=$('<div class="pk-item" data-id="'+id+'"><span class="idx"></span><span class="nm">'+esc(nm)+posLabel(u||{})+'</span><a href="#" class="pk-rm" title="移除">✕</a></div>');
        $box.find('.pk-grid').append($it); renumber($box);
        $it.find('.pk-rm').on('click',function(e){e.preventDefault();$it.remove();renumber($box);});
    }
    function renumber($box){
        var $g=$box.find('.pk-grid'); $g.find('.pk-empty').remove();
        var items=$g.find('.pk-item');
        items.each(function(i){ $(this).find('.idx').text((i+1)+'.'); });
        if(!items.length) $g.append('<div class="pk-empty">尚未加入人員，點上方按鈕加入；可拖拉調整順序</div>');
    }
    function pickerIds($box){ return $box.find('.pk-item').map(function(){return +$(this).attr('data-id');}).get(); }

    // 公開對象
    function renderVis(selected){
        var set={}; (selected||[]).forEach(function(v){set[v]=1;});
        var h='<label><input type="checkbox" class="vischk" value="all"'+(set['all']?' checked':'')+' onchange="R.onAllVis(this)"> <b>全體（所有人可見）</b></label>';
        <?php if ($IS_ADMIN): ?>
        h+='<div class="vis-grp">測試（僅管理員可見）</div><div class="vis-items">'
          +'<label class="visitem"><input type="checkbox" class="vischk" value="user-1"'+(set['user-1']?' checked':'')+'> 超級管理員（此選項僅供測試使用）</label></div>';
        <?php endif; ?>
        h+='<div class="vis-grp">部門</div><div class="vis-items">';
        <?php foreach ($pickers['departments'] as $d): ?>
        h+='<label class="visitem"><input type="checkbox" class="vischk" value="dept-<?= $d['id'] ?>"'+(set['dept-<?= $d['id'] ?>']?' checked':'')+'> <?= htmlspecialchars(addslashes($d['name'])) ?></label>';
        <?php endforeach; ?>
        h+='</div><div class="vis-grp">身分別</div><div class="vis-items">';
        <?php foreach ($pickers['statuses'] as $s): ?>
        h+='<label class="visitem"><input type="checkbox" class="vischk" value="status-<?= $s['id'] ?>"'+(set['status-<?= $s['id'] ?>']?' checked':'')+'> <?= htmlspecialchars(addslashes($s['title'])) ?></label>';
        <?php endforeach; ?>
        h+='</div><div class="vis-grp">人員</div><div class="vis-items">';
        <?php foreach ($pickers['users'] as $u): ?>
        h+='<label class="visitem"><input type="checkbox" class="vischk" value="user-<?= $u['id'] ?>"'+(set['user-<?= $u['id'] ?>']?' checked':'')+'> <?= htmlspecialchars(addslashes($u['user_cname'])) ?></label>';
        <?php endforeach; ?>
        h+='</div>';
        $('#visBox').html(h); onAllVisState();
    }
    function onAllVis(el){ onAllVisState(); }
    function onAllVisState(){ var all=$('.vischk[value=all]').is(':checked'); $('.visitem input').prop('disabled',all); }
    function filterVis(){ var q=$('#visSearch').val().toLowerCase(); $('#visBox .visitem').each(function(){ $(this).toggle($(this).text().toLowerCase().indexOf(q)>=0); }); }
    function selectAllRostered(){
        var s={};
        if($('#ed_member_mode').val()==='shared_pool'){ pickerIds($('#sharedPicker')).forEach(function(id){s[id]=1;}); }
        else { $('#lanesBox .lane-picker').each(function(){ pickerIds($(this)).forEach(function(id){s[id]=1;}); }); }
        var ids=Object.keys(s);
        if(!ids.length){ alert('目前尚未加入任何排班人員'); return; }
        if($('.vischk[value=all]').is(':checked')){ alert('已勾「全體」，請先取消才能指定個人'); return; }
        ids.forEach(function(id){ $('.vischk[value="user-'+id+'"]').prop('checked',true); });
    }

    function collectVis(){ var seen={},out=[]; $('.vischk:checked').each(function(){ var v=$(this).val(); if(!seen[v]){seen[v]=1;out.push(v);} }); return out; }

    function saveBoard(){
        var mode=$('#ed_member_mode').val();
        var lanes=[];
        $('#lanesBox .lane-row').each(function(){
            var $r=$(this);
            lanes.push({ id:$r.find('.lane-id').val()||0, lane_name:$r.find('.lane-name').val(), color:$r.find('.lane-color').attr('data-color'),
                shift_type_id:$r.find('.lane-shift').val(), members: mode==='per_lane'?pickerIds($r.find('.lane-picker')):[] });
        });
        if(!lanes.length){ alert('至少要有一個輪值項目'); return; }
        var cadence=$('#ed_cadence').val(), payload={
            id:+($('#ed_id').val()||0), name:$('#ed_name').val(), purpose:$('#ed_purpose').val(),
            member_mode:mode, rotate_unit:$('#ed_rotate').val(), rotate_n:(RD.isAdmin?(+$('#ed_rotate_n').val()||1):1), exec_cadence:cadence,
            holiday_policy: $('#ed_policy').length?$('#ed_policy').val():'skip',
            start_date:$('#ed_start').val(), end_date:$('#ed_end').val(), sign_required:$('#ed_sign').is(':checked')?1:0,
            lanes:lanes, shared_members: mode==='shared_pool'?pickerIds($('#sharedPicker')):[],
            visibility: collectVis(), exec_weekdays:[], exec_monthdays:[], exec_count:1
        };
        if(cadence==='weekly'){
            if($('[name=wkmode]:checked').val()==='auto') payload.exec_count=+$('#ed_count').val()||1;
            else payload.exec_weekdays=$('.wkd:checked').map(function(){return +this.value;}).get();
        } else if(cadence==='monthly'){
            if($('[name=momode]:checked').val()==='auto') payload.exec_count=+$('#ed_count').val()||1;
            else payload.exec_monthdays=($('#ed_monthdays').val()||'').split(',').map(function(x){return +x.trim();}).filter(Boolean);
        }
        if(!payload.name.trim()){ alert('請輸入表名稱'); return; }
        post('save_board',{payload:JSON.stringify(payload)}).done(function(r){
            if(!r.success){ alert(r.message); return; }
            $('#editorModal').modal('hide');
            curYm = curYm || ym(new Date());
            var savedId = r.id;
            post('list_boards',{scope:scope}).done(function(rr){
                if(!rr.success) return;
                boards = rr.boards || []; renderBoards();
                var b = boards.find(function(x){return x.id===savedId;});
                if(b) selectBoard(savedId);   // 重新載入最新排班到月曆
                else if(curBoard) loadCalendar();
            });
        });
    }

    function copyBoard(id,name){
        if(!confirm('複製「'+name+'」為你自己的新表（複本）？\n（設定、項目、人員、公開對象都會複製；你可再進去修改）')) return;
        post('copy_board',{id:id}).done(function(r){ if(!r.success){alert(r.message);return;}
            post('list_boards',{scope:scope}).done(function(rr){ boards=rr.boards||[]; renderBoards();
                if(boards.find(function(x){return x.id===r.id;})) selectBoard(r.id);
                alert('已複製為「'+r.name+'」，可點「編輯」調整。');
            });
        });
    }
    function deleteBoard(id,name){
        var t=prompt('刪除「'+name+'」會一併刪除此表所有排班與紀錄，無法復原。\n\n請輸入大寫「Y」確認刪除：');
        if(t===null) return;
        if(t!=='Y'){ alert('未輸入大寫 Y，已取消刪除'); return; }
        post('delete_board',{id:id}).done(function(r){ if(!r.success){alert(r.message);return;}
            if(curBoard&&curBoard.id===id){ curBoard=null; $('#calArea').hide(); $('#calEmpty').show(); }
            loadBoards();
        });
    }

    function moveMonth(n){ var d=new Date(curYm+'-01'); d.setMonth(d.getMonth()+n); curYm=ym(d); reloadCal(); }
    function goToday(){ curYm=ym(new Date()); reloadCal(); }
    function setView(v){ view=v; $('#viewCal').toggleClass('btn-warning',v==='cal').toggleClass('btn-default',v!=='cal');
        $('#viewList').toggleClass('btn-warning',v==='list').toggleClass('btn-default',v!=='list'); if(calData){ v==='cal'?renderCalendar():renderList(); } }

    /* ── PDF 匯出（走瀏覽器列印→另存PDF；中文字型正確，且列出完整排班不受「顯示3人」限制）── */
    function pdfWindow(title, bodyHtml){
        var w=window.open('','_blank');
        if(!w){ alert('瀏覽器封鎖了彈出視窗，請允許後再試'); return; }
        w.document.write('<!DOCTYPE html><html lang="zh-Hant"><head><meta charset="utf-8"><title>'+title+'</title><style>'
          +'@page{size:A4 landscape;margin:10mm}'
          +'body{font-family:"Microsoft JhengHei","PingFang TC",sans-serif;color:#3a2e20;margin:0}'
          +'h2{font-size:16px;margin:0 0 4px}.sub{font-size:11px;color:#7a6a52;margin-bottom:8px}'
          +'table{width:100%;border-collapse:collapse;table-layout:fixed;page-break-inside:auto}'
          +'th{background:#f6ead8;border:1px solid #c9b99f;font-size:11px;padding:3px}'
          +'td{border:1px solid #c9b99f;vertical-align:top;height:78px;padding:2px;font-size:10px}'
          +'td.empty{background:#fafafa}td.hol{background:#efe6d8}td.mk{background:#fff6e8}'
          +'.dn{font-size:10px;color:#7a6a52;font-weight:bold}'
          +'.it{display:block;border-left:3px solid #999;padding:0 3px;margin-top:1px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}'
          +'.mon{page-break-inside:avoid;margin-bottom:10px}'
          +'.key{margin:0 0 8px;font-size:11px}'
          +'.key span{display:inline-block;margin-right:12px;white-space:nowrap}'
          +'.key i{display:inline-block;width:10px;height:10px;border-radius:2px;vertical-align:middle;margin-right:4px}'
          +'.it.grp{font-weight:bold;background:#f6ead8}'
          +'.it small.fn{display:block;font-size:8px;color:#7a6a52;line-height:1.1;font-weight:normal}'
          +'.it.sub{border-left:none;padding-left:12px;color:#4a3a28}'
          +'</style></head><body>'+bodyHtml+'</body></html>');
        w.document.close();
        w.onload=function(){ w.focus(); w.print(); };
        setTimeout(function(){ try{ w.focus(); w.print(); }catch(e){} }, 600);
    }
    // 依「班別/項目」分組輸出：班別當小標，其下列人名；該班別只有一人時併成一行
    function fnOf(c){ return c.fname?'<small class="fn">'+esc(c.fname)+'</small>':''; }
    function pdfGrouped(list, keyOf, colOf, nameOf, extraOf){
        var grp={}, ord=[];
        list.forEach(function(c){ var k=keyOf(c); if(!grp[k]){ grp[k]={col:colOf(c), items:[]}; ord.push(k); } grp[k].items.push(c); });
        var s='';
        ord.forEach(function(k){
            var g=grp[k];
            if(g.items.length===1){
                s+='<span class="it" style="border-left-color:'+g.col+'">'+esc(k)+'　'+esc(nameOf(g.items[0]))+extraOf(g.items[0])+fnOf(g.items[0])+'</span>';
            } else {
                s+='<span class="it grp" style="border-left-color:'+g.col+'">'+esc(k)+'（'+g.items.length+'）</span>';
                g.items.forEach(function(c){ s+='<span class="it sub">'+esc(nameOf(c))+extraOf(c)+fnOf(c)+'</span>'; });
            }
        });
        return s;
    }
    function pdfMonthGrouped(mo, cells, hol, mk, keyOf, colOf, nameOf, extraOf){
        return pdfMonth(mo, cells, hol, mk, null, function(list){ return pdfGrouped(list, keyOf, colOf, nameOf, extraOf); });
    }
    function pdfMonth(mo, cells, hol, mk, labelFn, groupFn){
        var y=+mo.slice(0,4), m=+mo.slice(5,7);
        var start=new Date(y,m-1,1).getDay(), dim=new Date(y,m,0).getDate();
        var wd=['日','一','二','三','四','五','六'];
        var h='<div class="mon"><h2>'+y+' 年 '+m+' 月</h2><table><tr>'+wd.map(function(w){return '<th>'+w+'</th>';}).join('')+'</tr><tr>';
        var col=0;
        for(var i=0;i<start;i++){ h+='<td class="empty"></td>'; col++; }
        for(var d=1;d<=dim;d++){
            var ds=mo+'-'+String(d).padStart(2,'0');
            var cls=hol[ds]?'hol':(mk[ds]?'mk':'');
            h+='<td class="'+cls+'"><div class="dn">'+d+(hol[ds]?' 休':(mk[ds]?' 補':''))+'</div>';
            var list=(cells[ds]||[]);                                  // 完整列出，不受畫面顯示上限影響
            if(groupFn) h+=groupFn(list);
            else list.forEach(function(c){ h+=labelFn(c); });
            h+='</td>'; col++;
            if(col%7===0 && d<dim) h+='</tr><tr>';
        }
        while(col%7!==0){ h+='<td class="empty"></td>'; col++; }
        return h+'</tr></table></div>';
    }
    function exportPdf(){
        if(!calData){ alert('請先選擇排班表'); return; }
        var hol={},mk={}; (calData.holidays||[]).forEach(function(d){hol[d]=1;}); (calData.makeup||[]).forEach(function(d){mk[d]=1;});
        var lm=laneMap();
        var name=(calData.board&&calData.board.name)||'輪值排班表';
        var body='<h2>'+esc(name)+'</h2><div class="sub">列印日期：'+new Date().toLocaleString('zh-TW')+'　範圍：'+calData.months[0]+' ~ '+calData.months[1]+'</div>';
        // 上方對照圖例：項目（或多表疊加時的各表）
        var keyHtml='';
        if(calData.board&&calData.board.multi){
            (calData.boards_meta||[]).forEach(function(m){ keyHtml+='<span><i style="background:'+m.color+'"></i>'+esc(m.name)+'</span>'; });
        } else {
            (calData.lanes||[]).forEach(function(l,i){ keyHtml+='<span><i style="background:'+laneColor(l,i)+'"></i>'+esc(l.lane_name)+'</span>'; });
        }
        if(keyHtml) body+='<div class="key">'+keyHtml+'</div>';
        calData.months.forEach(function(mo){
            body+=pdfMonthGrouped(mo, calData.cells, hol, mk,
                function(c){ var l=lm[c.lane_id]; return c.color?(c.board_name||c.lane_name||'排班'):((l&&l.lane_name)||'排班'); },
                function(c){ var l=lm[c.lane_id], idx=(calData.lanes||[]).indexOf(l); return c.color||laneColor(l,idx); },
                function(c){ return c.name; },
                function(c){ return (c.sign?' ✔':'')+(c.leave?(c.leave_full?' [休]':' [半]'):''); });
        });
        pdfWindow(name, body);
    }
    function exportShiftPdf(){
        if(!shiftCalData){ alert('尚無班表資料'); return; }
        var hol={},mk={}; (shiftCalData.holidays||[]).forEach(function(d){hol[d]=1;}); (shiftCalData.makeup||[]).forEach(function(d){mk[d]=1;});
        var body='<h2>固定班別排班表</h2><div class="sub">列印日期：'+new Date().toLocaleString('zh-TW')+'　範圍：'+shiftCalData.months[0]+' ~ '+shiftCalData.months[1]+'</div>';
        // 上方班別對照（名稱＋時間），格內就不必再重複時間
        var keyHtml='';
        (shiftCalData.shifts||[]).forEach(function(s){
            keyHtml+='<span><i style="background:'+(s.color||'#C0762C')+'"></i>'+esc(s.name)+'　'
                   +String(s.start_time).substring(0,5)+'~'+String(s.end_time).substring(0,5)+(+s.is_overnight?'(跨夜)':'')+'</span>';
        });
        if(keyHtml) body+='<div class="key">'+keyHtml+'</div>';
        shiftCalData.months.forEach(function(mo){
            body+=pdfMonthGrouped(mo, shiftCalData.cells, hol, mk,
                function(c){ return c.lane_name||'班別'; },
                function(c){ return c.color; },
                function(c){ return c.name; },
                function(c){ return (c.is_agent?' [代]':'')+(c.leave?(c.leave_full?' [休]':' [半]'):''); });
        });
        pdfWindow('固定班別排班表', body);
    }

    /* ── 簽名表列印（A4 直式・依週分段，含簽名欄）── */
    function wpNowStr(){
        var n=new Date(), p=function(x){return String(x).padStart(2,'0');};
        return n.getFullYear()+'-'+p(n.getMonth()+1)+'-'+p(n.getDate())+' '+p(n.getHours())+':'+p(n.getMinutes());
    }
    function mdFmt(ds, baseYear){   // 同一年省略年份（10.12），跨年才顯示年份
        var full=(typeof egFmtDate==='function')?egFmtDate(ds):ds;
        return (ds.slice(0,4)===baseYear) ? full.slice(5) : full;
    }
    function wpRangeLabel(start,end){
        var full=(typeof egFmtDate==='function')?egFmtDate(start):start;
        return full+'~'+mdFmt(end, start.slice(0,4));
    }
    function ymdLocal(d){ return d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0')+'-'+String(d.getDate()).padStart(2,'0'); }   // 不可用 toISOString()：UTC+8 下午夜整點會被換成前一天
    function wpDateAdd(ds,n){ var d=new Date(ds+'T00:00:00'); d.setDate(d.getDate()+n); return ymdLocal(d); }
    function wpIsoWeekKey(ds){   // ISO 週一~週日 為一週
        var d=new Date(ds+'T00:00:00');
        var dow=(d.getDay()+6)%7;             // 0=一..6=日
        d.setDate(d.getDate()-dow+3);          // 移到本週週四
        var firstThu=new Date(d.getFullYear(),0,4);
        var fdow=(firstThu.getDay()+6)%7;
        firstThu.setDate(firstThu.getDate()-fdow+3);
        return d.getFullYear()+'-'+(1+Math.round((d-firstThu)/(7*86400000)));
    }
    function mmddFmt(ds){ return ds.slice(5,7)+'/'+ds.slice(8,10); }   // 格內小字角標，刻意不用 YYYY.MM.DD（空間太小，年份已由該列日期區間標示）
    /** 依 ISO 週把同一輪值項目的連續負責人合併成一列；每一列附上該範圍內逐日清單（days），
     *  供「確認」欄畫出一天一格的小格子；國定假日那一天直接標記 hol=true 改顯示「休」。
     *  一週內出現多人（非週輪值的班表）時，各自連續區段各一列。 */
    function wpBuildLaneRows(dateFrom, dateTo, cellsByDate, laneId, holSet, mkSet){
        var weeks={}, order=[], d=dateFrom;
        while(d<=dateTo){
            var dow=new Date(d+'T00:00:00').getDay();
            var bizPattern = mkSet[d] || (dow!==0 && dow!==6);   // 平日或補班日才算這週的範圍
            if(bizPattern){
                var wk=wpIsoWeekKey(d);
                if(!weeks[wk]){ weeks[wk]={dates:[]}; order.push(wk); }
                weeks[wk].dates.push(d);
            }
            d=wpDateAdd(d,1);
        }
        function mkDays(span,rs,re){
            return span.filter(function(ds){ return ds>=rs && ds<=re; })
                .map(function(ds){ return {date:ds, hol:!!holSet[ds]}; });
        }
        var rows=[];
        order.forEach(function(wk){
            var span=weeks[wk].dates, assigned=[];
            span.forEach(function(ds){
                var list=cellsByDate[ds]||[];
                for(var i=0;i<list.length;i++){ if(+list[i].lane_id===+laneId){ assigned.push({date:ds,uid:list[i].user_id,name:list[i].name,fname:list[i].fname||'',left:list[i].left}); break; } }
            });
            if(!assigned.length) return;   // 這週此項目完全沒排班（如表尚未開始），略過
            var uidSet={}; assigned.forEach(function(a){ uidSet[a.uid]=a; });
            var uidKeys=Object.keys(uidSet);
            if(uidKeys.length===1){
                var p=uidSet[uidKeys[0]], rs1=span[0], re1=span[span.length-1];
                rows.push({start:rs1, end:re1, name:p.name, fname:p.fname, left:p.left, days:mkDays(span,rs1,re1)});
            } else {
                var i=0;
                while(i<assigned.length){
                    var j=i; while(j+1<assigned.length && assigned[j+1].uid===assigned[i].uid) j++;
                    var rs=assigned[i].date, re=assigned[j].date;
                    rows.push({start:rs, end:re, name:assigned[i].name, fname:assigned[i].fname, left:assigned[i].left, days:mkDays(span,rs,re)});
                    i=j+1;
                }
            }
        });
        return rows;
    }
    function openWeekPrint(){
        if(!curBoard){ alert('請先在左側選擇一張排班表'); return; }
        if(selIds.length>1){ alert('此列印僅支援單一排班表，請先只勾選一張表再列印'); return; }
        var from=curYm?(curYm+'-01'):new Date().toISOString().slice(0,10);
        var toD=new Date(from+'T00:00:00'); toD.setMonth(toD.getMonth()+3); toD.setDate(0);
        $('#wp_from').val(from); $('#wp_to').val(ymdLocal(toD));
        var lanes=(calData&&calData.lanes)||[];
        var h = lanes.length ? '' : '<div style="color:#a08c72">此表沒有輪值項目</div>';
        lanes.forEach(function(l){
            h+='<label style="display:block;font-weight:400;margin:2px 0;"><input type="checkbox" class="wp-lane" value="'+l.id+'" '+(!hiddenLanes[l.id]?'checked':'')+'> '+esc(l.lane_name)+'</label>';
        });
        $('#wp_lanes').html(h);
        $('#wp_from,#wp_to').off('change').on('change', wpUpdateHint);
        wpUpdateHint();
        $('#weekPrintModal').modal('show');
    }
    function wpUpdateHint(){
        var f=$('#wp_from').val(), t=$('#wp_to').val();
        if(!f || !t || f>t){ $('#wp_hint').text(''); return; }
        var days=Math.round((new Date(t+'T00:00:00')-new Date(f+'T00:00:00'))/86400000)+1;
        $('#wp_hint').text('約 '+Math.ceil(days/7)+' 週／每個輪值項目各自列印一頁，實際可印頁數依印表機與紙張設定略有不同（僅供參考）。');
    }
    function submitWeekPrint(){
        if(!curBoard) return;
        var from=$('#wp_from').val(), to=$('#wp_to').val();
        if(!from || !to){ alert('請選擇起迄日期'); return; }
        if(from>to){ alert('起日不可晚於迄日'); return; }
        var laneIds=$('.wp-lane:checked').map(function(){return +$(this).val();}).get();
        if(!laneIds.length){ alert('請至少勾選一個輪值項目'); return; }
        post('get_print_range',{id:curBoard.id, date_from:from, date_to:to}).done(function(r){
            if(!r.success){ alert(r.message); return; }
            weekPrintBuild(r, laneIds);
        });
    }
    function weekPrintBuild(data, laneIds){
        var holSet={}, mkSet={};
        (data.holidays||[]).forEach(function(d){holSet[d]=1;}); (data.makeup||[]).forEach(function(d){mkSet[d]=1;});
        var laneMap={}; (data.lanes||[]).forEach(function(l){laneMap[l.id]=l;});
        var boardName=(data.board&&data.board.name)||'輪值排班表';
        var genTime=(typeof egFmtDate==='function') ? egFmtDate(wpNowStr(), true) : wpNowStr();
        var body='', first=true;
        laneIds.forEach(function(lid){
            var lane=laneMap[lid]; if(!lane) return;
            var rows=wpBuildLaneRows(data.grid_from||data.date_from, data.grid_to||data.date_to, data.cells||{}, lid, holSet, mkSet);
            body+='<div class="wp-page'+(first?'':' brk')+'">'
                +'<h2>'+esc(boardName)+(lane.lane_name?'　－　'+esc(lane.lane_name):'')+'</h2>'
                +'<div class="sub">列印範圍：'+wpRangeLabel(data.date_from,data.date_to)+'　列印時間：'+esc(genTime)+'</div>';
            if(!rows.length){
                body+='<div style="color:#999;padding:10px 0;">此範圍內尚無排班資料</div>';
            } else {
                body+='<table><colgroup><col style="width:27%"><col style="width:18%"><col style="width:55%"></colgroup>'
                    +'<thead><tr><th>日期區間</th><th>排班人員</th><th>確認</th></tr></thead><tbody>';
                rows.forEach(function(rw){
                    var gridHtml = rw.days.map(function(dd){
                        return '<div class="cbox'+(dd.hol?' hol':'')+'"><span class="cd">'+mmddFmt(dd.date)+'</span>'+(dd.hol?'<span class="cm">休</span>':'')+'</div>';
                    }).join('');
                    body+='<tr><td class="dr">'+wpRangeLabel(rw.start,rw.end)+'</td>'
                        +'<td class="pn">'+esc(rw.name)+(rw.left?'（已離職）':'')+(rw.fname?'<div class="fn">'+esc(rw.fname)+'</div>':'')+'</td>'
                        +'<td class="cf"><div class="confirm-grid">'+gridHtml+'</div></td></tr>';
                });
                body+='</tbody></table>';
            }
            body+='</div>';
            first=false;
        });
        if(!body){ alert('沒有可列印的項目'); return; }
        weekPrintWindow(boardName, body);
        $('#weekPrintModal').modal('hide');
    }
    function weekPrintWindow(title, bodyHtml){
        var w=window.open('','_blank');
        if(!w){ alert('瀏覽器封鎖了彈出視窗，請允許後再試'); return; }
        w.document.write('<!DOCTYPE html><html lang="zh-Hant"><head><meta charset="utf-8"><title>'+esc(title)+'</title><style>'
          +'*{box-sizing:border-box}'
          +'@page{size:A4 portrait;margin:14mm 12mm}'
          +'body{font-family:"Microsoft JhengHei","PingFang TC",sans-serif;color:#3a2e20;margin:0}'
          +'.wp-page.brk{page-break-before:always}'
          +'h2{font-size:17px;margin:0 0 4px}'
          +'.sub{font-size:12px;color:#7a6a52;margin-bottom:10px}'
          // table-layout:fixed 的欄寬必須用 colgroup 設定，不可只靠 th 的 inline width（會算錯欄寬造成欄位溢出框線）
          +'table{width:100%;border-collapse:collapse;table-layout:fixed}'
          +'thead{display:table-header-group}'
          +'th{background:#f6ead8;border:1px solid #c9b99f;font-size:13px;padding:7px 8px;text-align:left}'
          +'td{border:1px solid #c9b99f;vertical-align:middle;page-break-inside:avoid}'
          +'td.dr,td.pn{padding:9px 8px}'
          +'td.dr{font-size:16px;white-space:nowrap}'
          +'td.pn{font-size:16px;font-weight:bold}'
          +'.fn{font-size:11px;font-weight:normal;color:#7a6a52;margin-top:1px}'
          +'td.cf{padding:0}'
          +'.confirm-grid{display:flex;min-height:46px}'
          +'.cbox{flex:1 1 0;min-width:0;border-right:1px solid #c9b99f;position:relative}'
          +'.cbox:last-child{border-right:none}'
          +'.cbox.hol{background:#efe6d8}'
          +'.cd{position:absolute;top:2px;left:3px;font-size:10px;color:#7a6a52}'
          +'.cm{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;font-size:17px;font-weight:bold;color:#8a5a2b}'
          +'</style></head><body>'+bodyHtml+'</body></html>');
        w.document.close();
        w.onload=function(){ w.focus(); w.print(); };
        setTimeout(function(){ try{ w.focus(); w.print(); }catch(e){} }, 600);
    }

    /* ── 紀錄 ── */
    function openLogs(){ $('#logModal').modal('show'); $('.rst-logtabs div').removeClass('active').filter('[data-tab=board]').addClass('active'); $('#logBoard').show(); $('#logAdjust').hide(); loadBoardLog(); loadAdjustLog(); }
    function logTab(el){ $('.rst-logtabs div').removeClass('active'); $(el).addClass('active'); var t=$(el).data('tab'); $('#logBoard').toggle(t==='board'); $('#logAdjust').toggle(t==='adjust'); }
    function loadBoardLog(){
        post('list_board_log',{}).done(function(r){ if(!r.success)return;
            var rows=r.rows||[]; if(!rows.length){ $('#logBoard').html('<div style="color:#a08c72;padding:8px">尚無建立/刪除紀錄</div>'); return; }
            var h='<table class="rst-list"><tr><th>時間</th><th>動作</th><th>排班表</th><th>操作人</th></tr>';
            rows.forEach(function(x){ h+='<tr><td>'+x.created_at.substring(0,16)+'</td><td>'+(x.action==='create'?'<span class="label label-success">建立</span>':'<span class="label label-danger">刪除</span>')+'</td><td>'+esc(x.board_name)+'</td><td>'+esc(x.operator_name)+'</td></tr>'; });
            $('#logBoard').html(h+'</table>');
        });
    }
    function loadAdjustLog(){
        if(!curBoard){ $('#logAdjust').html('<div style="color:#a08c72;padding:8px">請先在左側選一張表，再看它的調班紀錄</div>'); return; }
        post('list_adjust_log',{id:curBoard.id}).done(function(r){ if(!r.success)return;
            var rows=r.rows||[]; if(!rows.length){ $('#logAdjust').html('<div style="color:#a08c72;padding:8px">此表尚無調班紀錄</div>'); return; }
            var h='<table class="rst-list"><tr><th>時間</th><th>類型</th><th>輪值項目</th><th>期間</th><th>對調</th><th>操作人</th><th>備註</th></tr>';
            var typ={swap:'對調',swap_range:'區間對調',single:'調班',range:'區間調班'};
            rows.forEach(function(x){ h+='<tr><td>'+x.created_at.substring(0,16)+'</td><td>'+(typ[x.scope]||x.scope)+'</td><td>'+esc(x.lane_name||'')+'</td><td>'+x.date_from+(x.date_to&&x.date_to!==x.date_from?'~'+x.date_to:'')+'</td><td>'+esc(x.from_name)+' ⇄ '+esc(x.to_name)+'</td><td>'+esc(x.op_name)+'</td><td>'+esc(x.note||'')+'</td></tr>'; });
            $('#logAdjust').html(h+'</table>');
        });
    }

    /* ── 固定班別排班：班別定義 ── */
    var shiftLoaded=false, shiftColor='', shiftCalYm=null, shiftCalData=null, shiftHidden={}, curShift=null;
    function initShiftTab(){ if(shiftLoaded) return; shiftLoaded=true; loadShiftTypes(); }
    function toMin(t){ if(!t) return 0; var p=String(t).split(':'); return (+p[0])*60+(+p[1]||0); }
    function shiftDur(s){ var st=toMin(s.start_time), en=toMin(s.end_time); if(+s.is_overnight) en+=1440; var span=en-st; if(span<0) span+=1440; return span-(+s.break_minutes||0)+(+s.overtime_minutes||0); }
    function durText(m){ m=Math.max(0,m); return Math.floor(m/60)+'h'+(m%60?(' '+(m%60)+'m'):''); }
    function loadShiftTypes(){
        post('shift_type_list',{}).done(function(r){ if(!r.success)return; renderShiftTypes(r.rows||[], r.can_edit); });
    }
    function renderShiftTypes(rows, canEdit){
        window.__shifts=rows;
        var showAll=$('#shiftShowAll').is(':checked');
        var list=rows.filter(function(s){ return showAll || +s.show_in_roster!==0; });
        if(!list.length){ $('#shiftTypeList').html('<div style="padding:12px;color:#a08c72;">'+(rows.length?'目前班別都設為不列排班表，可勾上方選項顯示。':'尚無班別，點右上「新增」建立。')+'</div>'); return; }
        var h='';
        list.forEach(function(s){
            var col=s.color||'#C0762C', sel=(curShift&&+curShift.id===+s.id);
            var brk=''; try{ var b=JSON.parse(s.break_json||'[]')||[]; if(b.length) brk=b.map(function(x){return x.s+'~'+x.e;}).join('、'); }catch(e){}
            h+='<div class="board-item'+(sel?' sel':'')+(+s.is_active===0?'" style="opacity:.55':'')+'" onclick="R.selectShift('+s.id+')">'
              +'<div class="bname"><span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:'+col+';margin-right:5px"></span>'+esc(s.name)
              +(s.code?' <span style="color:#a08c72;font-weight:normal">('+esc(s.code)+')</span>':'')
              +(+s.is_active===0?' <span class="label label-default">停用</span>':'')
              +(+s.show_in_roster===0?' <span class="label" style="background:#b5651d">不列表</span>':'')
              +(+s.replace_overlap===0?' <span class="label label-default">可並存</span>':'')
              +(s.effective_from?' <span class="label" style="background:#8c5a3c">'+egFmtDate(s.effective_from)+' 起</span>':'')+'</div>'
              +'<div class="bmeta">'+String(s.start_time).substring(0,5)+'~'+String(s.end_time).substring(0,5)+(+s.is_overnight?'（跨夜）':'')
              +'　工時 '+durText(shiftDur(s))+'</div>'
              +'<div class="bmeta">休息 '+s.break_minutes+' 分'+(brk?'（'+esc(brk)+'）':'')+(+s.overtime_minutes?'　加班 +'+s.overtime_minutes+' 分':'')
              +'　通知：'+(+s.notify_enabled===0?'不通知':(+s.notify_group===1?'集體':'個別'))+'</div>'
              +(canEdit?'<div style="margin-top:5px">'
                +'<button class="btn btn-xs btn-default" onclick="event.stopPropagation();R.openShiftEdit('+s.id+')"><i class="fa fa-cog"></i> 編輯</button> '
                +'<button class="btn btn-xs btn-default" style="color:#c0392b" onclick="event.stopPropagation();R.delShift('+s.id+',\''+esc(s.name).replace(/'/g,"\\\x27")+'\')"><i class="fa fa-trash"></i> 刪除</button>'
                +'</div>':'')
              +'</div>';
        });
        $('#shiftTypeList').html(h);
    }
    function selectShift(id){
        curShift=(window.__shifts||[]).find(function(s){return +s.id===+id;}) || null;
        if(!curShift) return;
        renderShiftTypes(window.__shifts, true);
        $('#shiftEmpty').hide(); $('#shiftArea').show();
        $('#shiftCurName').text(curShift.name+'（'+String(curShift.start_time).substring(0,5)+'~'+String(curShift.end_time).substring(0,5)+'）');
        shiftCalYm = shiftCalYm || ym(new Date());
        loadShiftCal(); loadBlocks();
    }
    function shiftColorBox(sel){ shiftColor=sel||RD.palette[0]; $('#sh_colorbox').html(RD.palette.map(function(c){return '<span class="swatch'+(c===shiftColor?' on':'')+'" style="background:'+c+'" data-c="'+c+'" onclick="R.pickShiftColor(this)"></span>';}).join('')); }
    function pickShiftColor(sp){ $('#sh_colorbox .swatch').removeClass('on'); $(sp).addClass('on'); shiftColor=$(sp).data('c'); }
    /* 休息時段（多段）：有設時段就以時段加總覆蓋休息分鐘 */
    function addBreak(s,e){
        var row=$('<div class="brk-row" style="display:flex;gap:5px;align-items:center;margin-bottom:4px;">'
            +'<input type="time" class="form-control input-sm brk-s" style="width:110px" value="'+(s||'12:00')+'">'
            +'<span style="color:#a08c72">~</span>'
            +'<input type="time" class="form-control input-sm brk-e" style="width:110px" value="'+(e||'13:00')+'">'
            +'<button type="button" class="btn btn-xs btn-default" style="color:#c0392b" onclick="$(this).closest(\'.brk-row\').remove();R.updShiftHint();"><i class="fa fa-times"></i></button>'
            +'</div>');
        row.find('input').on('input change',updShiftHint);
        $('#sh_breaks').append(row); updShiftHint();
    }
    function breakList(){ return $('#sh_breaks .brk-row').map(function(){ return {s:$(this).find('.brk-s').val(), e:$(this).find('.brk-e').val()}; }).get()
        .filter(function(b){ return b.s && b.e; }); }
    function breakMins(list){ var t=0; (list||[]).forEach(function(b){
        var p1=b.s.split(':'), p2=b.e.split(':');
        var m=((+p2[0])*60+(+p2[1]))-((+p1[0])*60+(+p1[1])); if(m<0) m+=1440; t+=m; }); return t; }
    function updShiftHint(){
        var bl=breakList(), bm=bl.length?breakMins(bl):(+$('#sh_break').val()||0);
        if(bl.length){ $('#sh_break').val(bm).prop('readonly',true); $('#sh_breaksum').text('休息合計 '+bm+' 分'); }
        else { $('#sh_break').prop('readonly',false); $('#sh_breaksum').text(''); }
        var s={start_time:$('#sh_start').val(),end_time:$('#sh_end').val(),is_overnight:$('#sh_overnight').is(':checked')?1:0,break_minutes:bm,overtime_minutes:+$('#sh_ot').val()||0};
        if(s.start_time&&s.end_time) $('#sh_hint').text('有效工時約 '+durText(shiftDur(s))+'（已扣休息 '+bm+' 分'+((+$('#sh_ot').val()||0)?('、加班 '+(+$('#sh_ot').val())+' 分'):'')+'）');
        else $('#sh_hint').text('');
    }
    function openShiftEdit(id){
        var s=(window.__shifts||[]).find(function(x){return x.id===id;});
        $('#sh_id').val(id||''); $('#shTitle').text(id?'編輯班別':'新增班別');
        $('#sh_breaks').empty();
        if(s){ $('#sh_name').val(s.name);$('#sh_code').val(s.code);$('#sh_start').val(String(s.start_time).substring(0,5));$('#sh_end').val(String(s.end_time).substring(0,5));$('#sh_overnight').prop('checked',+s.is_overnight===1);$('#sh_break').val(s.break_minutes);$('#sh_ot').val(s.overtime_minutes);$('#sh_sort').val(s.sort_order);$('#sh_active').prop('checked',+s.is_active===1);
               $('#sh_show_roster').prop('checked',+s.show_in_roster!==0); $('#sh_allow_holiday').prop('checked',+s.allow_holiday_work!==0); $('#sh_replace').prop('checked',+s.replace_overlap!==0); $('#sh_effective').val(s.effective_from||'');
               $('#sh_notify').prop('checked',+s.notify_enabled!==0);$('#sh_notify_group').prop('checked',+s.notify_group===1); shiftColorBox(s.color);
               try{ (JSON.parse(s.break_json||'[]')||[]).forEach(function(b){ addBreak(b.s,b.e); }); }catch(e){} }
        else { $('#sh_name,#sh_code').val('');$('#sh_start').val('08:00');$('#sh_end').val('17:00');$('#sh_overnight').prop('checked',false);$('#sh_break').val(60);$('#sh_ot').val(0);$('#sh_sort').val(0);$('#sh_active').prop('checked',true);
               $('#sh_show_roster').prop('checked',true); $('#sh_allow_holiday').prop('checked',true); $('#sh_replace').prop('checked',true); $('#sh_effective').val('');
               $('#sh_notify').prop('checked',true);$('#sh_notify_group').prop('checked',false); shiftColorBox(''); }
        updShiftHint(); $('#shiftModal').modal('show');
    }
    function saveShift(){
        var p={id:+($('#sh_id').val()||0),name:$('#sh_name').val(),code:$('#sh_code').val(),start_time:$('#sh_start').val(),end_time:$('#sh_end').val(),is_overnight:$('#sh_overnight').is(':checked')?1:0,break_minutes:+$('#sh_break').val()||0,overtime_minutes:+$('#sh_ot').val()||0,color:shiftColor,sort_order:+$('#sh_sort').val()||0,is_active:$('#sh_active').is(':checked')?1:0,
            notify_enabled:$('#sh_notify').is(':checked')?1:0,notify_group:$('#sh_notify_group').is(':checked')?1:0,
            show_in_roster:$('#sh_show_roster').is(':checked')?1:0, allow_holiday_work:$('#sh_allow_holiday').is(':checked')?1:0, replace_overlap:$('#sh_replace').is(':checked')?1:0, effective_from:$('#sh_effective').val()||'', breaks:breakList()};
        if(!p.name.trim()){alert('請輸入班別名稱');return;} if(!p.start_time||!p.end_time){alert('請輸入上下班時間');return;}
        post('shift_type_save',{payload:JSON.stringify(p)}).done(function(r){
            if(!r.success){alert(r.message);return;}
            $('#shiftModal').modal('hide');
            post('shift_type_list',{}).done(function(rr){
                if(!rr.success) return;
                window.__shifts=rr.rows||[];
                if(curShift){ var f=window.__shifts.find(function(s){return +s.id===+curShift.id;}); curShift=f||null; }
                renderShiftTypes(window.__shifts, rr.can_edit);
                if(curShift){ $('#shiftCurName').text(curShift.name+'（'+String(curShift.start_time).substring(0,5)+'~'+String(curShift.end_time).substring(0,5)+'）'); loadShiftCal(); }
                else { $('#shiftArea').hide(); $('#shiftEmpty').show(); }
            });
        });
    }
    function delShift(id,name){ if(!confirm('刪除班別「'+name+'」？（若已被排班使用會改為停用）')) return;
        post('shift_type_delete',{id:id}).done(function(r){ if(!r.success){alert(r.message);return;}
            if(r.softDeleted) alert('此班別已被排班使用，已改為「停用」。');
            if(curShift && +curShift.id===+id){ curShift=null; $('#shiftArea').hide(); $('#shiftEmpty').show(); }
            loadShiftTypes();
        }); }

    /* ── 固定班別排班：人員排班月曆 ── */
    function loadShiftCal(){
        if(!curShift) return;
        shiftCalYm = shiftCalYm || ym(new Date());
        post('get_shift_calendar',{ym:shiftCalYm, filter_shift:curShift.id, show_all:1,
             filter_user:$('#shiftFilterPerson').val()||0, filter_dept:$('#shiftFilterDept').val()||0}).done(function(r){
            if(!r.success) return; shiftCalData=r;
            $('#shiftEditTools').toggle(!!r.can_edit);
            var cur=$('#shiftFilterPerson').val(), opt='<option value="0">全部人員</option>';
            (r.people||[]).forEach(function(p){ opt+='<option value="'+p.id+'">'+esc(p.name)+'</option>'; });
            $('#shiftFilterPerson').html(opt).val(cur);
            renderAbsent(r.absent||[]);
            renderShiftCal();
        });
    }
    function shiftLaneBar(){
        var ss=shiftCalData.shifts||[]; if(!ss.length){ $('#shiftLaneBar').empty(); return; }
        var h='<span style="font-size:12px;color:#a08c72;align-self:center;margin-right:2px">班別（點擊顯示/隱藏）：</span>';
        ss.forEach(function(s){ var off=shiftHidden[s.id]?' off':''; h+='<span class="lane-tag'+off+'" style="background:'+(s.color||'#C0762C')+'" onclick="R.toggleShiftLane('+s.id+')">'+esc(s.name)+'</span>'; });
        $('#shiftLaneBar').html(h);
    }
    function toggleShiftLane(id){ shiftHidden[id]=!shiftHidden[id]; renderShiftCal(); }
    /* 被排班但長期不到班者（離職/留停/育嬰留停）：班表已抽離，於上方告知 */
    function renderAbsent(list){
        if(!list.length){ $('#shiftAbsentBox').hide().empty(); return; }
        var h='<b><i class="fa fa-user-times"></i> 以下人員已排班但期間內不會到班（班表已自動不顯示）：</b><div style="margin-top:3px">';
        list.forEach(function(a){
            var period=(a.start||a.end) ? (( a.start||'—')+' ~ '+(a.end||'未定')) : '期間未登錄請假單';
            h+='<div>・<b>'+esc(a.name)+'</b>　'+esc(a.label)+'　'+esc(period)
              +'　<span style="color:#a86b57">（已隱藏 '+(a.hidden||0)+' 天班）</span></div>';
        });
        $('#shiftAbsentBox').html(h+'</div>').show();
    }
    function renderShiftCal(){
        var hol={},mk={}; (shiftCalData.holidays||[]).forEach(function(d){hol[d]=1;}); (shiftCalData.makeup||[]).forEach(function(d){mk[d]=1;});
        // 已改為「一次只看一個班別」，不需班別過濾列
        var html=''; shiftCalData.months.forEach(function(mo){ html+=shiftMonthGrid(mo,hol,mk); });
        $('#shiftMonths').html(html);
    }
    function shiftMonthGrid(mo,hol,mk){
        var y=+mo.slice(0,4), m=+mo.slice(5,7);
        var start=new Date(y,m-1,1).getDay(), dim=new Date(y,m,0).getDate();
        var wd=['日','一','二','三','四','五','六'];
        var h='<div class="cal-month"><h4>'+y+' 年 '+m+' 月</h4><table class="cal"><tr>';
        wd.forEach(function(w,i){ h+='<th'+(i===0?' style="color:#c0562c"':'')+'>'+w+'</th>'; });
        h+='</tr><tr>'; var col=0;
        for(var i=0;i<start;i++){ h+='<td class="empty"></td>'; col++; }
        for(var day=1;day<=dim;day++){
            var ds=mo+'-'+String(day).padStart(2,'0'), dow=new Date(y,m-1,day).getDay(), cls='';
            if(hol[ds])cls+=' holiday'; if(mk[ds])cls+=' makeup'; if(dow===0)cls+=' sun'; if(ds===shiftCalData.today)cls+=' today';
            var tg=hol[ds]?'<span class="tag">休</span>':(mk[ds]?'<span class="tag">補</span>':'');
            h+='<td class="'+cls.trim()+'" onclick="R.openShiftDay(\''+ds+'\')"><div class="dnum">'+day+tg+'</div>';
            var scells=[], gseen={};
            (shiftCalData.cells[ds]||[]).filter(function(c){ return !shiftHidden[c.shift_id]; }).forEach(function(c){
                if(!c.dept_all){ scells.push(c); return; }
                var gk=c.shift_id+'|'+c.dept_all, g=gseen[gk];
                if(!g){ g=gseen[gk]={shift_id:c.shift_id,color:c.color,lane_name:c.lane_name,time:c.time,name:c.dept_all,mine:false,is_agent:0,leave:null,leave_full:false,_n:0,_names:[]}; scells.push(g); }
                g._n++; g._names.push(c.name+(c.leave?'（'+(c.leave_full?'請假':'半天')+'）':'')); if(c.mine) g.mine=true;
            });
            scells.forEach(function(c){ if(c._n){ c.name=c.name+'（全部'+c._n+'人）'; c._tip=c._names.join('、'); } });
            var sopen=dayOpen(shiftExpanded,ds), sshown=0, smore=0;
            scells.forEach(function(c){
                if(!sopen && sshown>=PREF.limit){ smore++; return; }
                sshown++;
                var tip=c.lane_name+(c.time?'('+c.time+')':'')+'：'+(c._tip||c.name)+(c.is_agent?'（代理）':'')+(c.leave?'（'+(c.leave_full?'整天請假':'半天')+'）':'');
                h+='<div class="chip'+(c.mine?' mine':'')+(c.leave?(c.leave_full?' onleave':' onleave half'):'')+'" style="border-left-color:'+c.color+'" title="'+esc(tip)+'">'
                  +'<span class="chip-nm">'+esc(c.name)+'</span>'
                  +leaveHtml(c)
                  +(c.is_agent?'<span class="chip-lane" style="background:#8c5a3c">代</span>':'')
                  +'</div>';
            });
            if(smore>0) h+='<div class="chip-more" onclick="event.stopPropagation();R.shiftExpand(\''+ds+'\')">⋯ 還有 '+smore+' 人</div>';
            else if(sopen && scells.length>PREF.limit) h+='<div class="chip-more" onclick="event.stopPropagation();R.shiftExpand(\''+ds+'\')">收合</div>';
            h+='</td>'; col++; if(col%7===0&&day<dim) h+='</tr><tr>';
        }
        while(col%7!==0){ h+='<td class="empty"></td>'; col++; }
        return h+'</tr></table></div>';
    }
    function shiftMoveMonth(n){ var d=new Date(shiftCalYm+'-01'); d.setMonth(d.getMonth()+n); shiftCalYm=ym(d); loadShiftCal(); }
    function shiftGoToday(){ shiftCalYm=ym(new Date()); loadShiftCal(); }
    function openShiftAssign(block){
        var ss=(window.__shifts||[]).filter(function(s){return +s.is_active===1 || (block && +s.id===+block.shift_type_id);});
        if(!ss.length){ alert('請先在上方建立至少一個啟用的班別'); return; }
        $('#sa_shift').html(ss.map(function(s){return '<option value="'+s.id+'">'+esc(s.name)+'（'+String(s.start_time).substring(0,5)+'~'+String(s.end_time).substring(0,5)+'）</option>';}).join(''));
        var t=shiftCalData?shiftCalData.today:new Date().toISOString().slice(0,10);
        $('#saTitle').text(block?('整張編輯排班單　'+block.date_from+' ~ '+block.date_to+'（共 '+(block.person_count||0)+' 人）'):'排班（指定人員上班別）');
        $('#sa_editnote').toggle(!!block);
        $('#sa_oldids').val(block?JSON.stringify(block.ids):'');
        if(block){
            $('#sa_shift').val(block.shift_type_id);
            $('#sa_from').val(block.date_from); $('#sa_to').val(block.date_to);
            $('.sa-wd').prop('checked',false);
            // 只有「非每天」時才回填星期條件（7天全含＝視為每天）
            if(block.weekdays && block.weekdays.length && block.weekdays.length<7)
                block.weekdays.forEach(function(w){ $('.sa-wd[value="'+w+'"]').prop('checked',true); });
            $('#sa_skipholiday').prop('checked',true); $('#sa_search').val(''); $('#sa_include_past').prop('checked',false);
            var mem={}; (block.user_ids||[]).forEach(function(u){ mem[+u]=1; });   // 整張單的全部人員都預先勾選
            $('#sa_users').html(RD.users.map(function(u){return '<label class="msitem" style="display:block;font-weight:normal;margin:1px 0"><input type="checkbox" value="'+u.id+'"'+(mem[+u.id]?' checked':'')+' onchange="R.saSync()"> '+esc(u.user_cname)+posLabel(u)+'</label>';}).join(''));
            saSync();
            $('#shiftAssignModal').modal('show');
            return;
        }
        if(curShift) $('#sa_shift').val(curShift.id);   // 預設＝目前選取的班別
        $('#sa_from').val(t); $('#sa_to').val(t); $('.sa-wd').prop('checked',false); $('#sa_skipholiday').prop('checked',true); $('#sa_search').val('');
        $('#sa_users').html(RD.users.map(function(u){return '<label class="msitem" style="display:block;font-weight:normal;margin:1px 0"><input type="checkbox" value="'+u.id+'" onchange="R.saSync()"> '+esc(u.user_cname)+posLabel(u)+'</label>';}).join(''));
        saSync();
        $('#shiftAssignModal').modal('show');
    }
    function saFilter(){ var q=$('#sa_search').val().toLowerCase(); $('#sa_users .msitem').each(function(){ $(this).toggle($(this).text().toLowerCase().indexOf(q)>=0); }); }
    function saAll(v){ $('#sa_users .msitem:visible input').prop('checked',v); saSync(); }
    function saClearAll(){ $('#sa_users input').prop('checked',false); saSync(); }
    function saToggle(id){ $('#sa_users input[value="'+id+'"]').prop('checked',false); saSync(); }
    function saSync(){
        var ids=$('#sa_users input:checked').map(function(){return +this.value;}).get();
        $('#sa_count').text('已選 '+ids.length+' 人');
        if(!ids.length){ $('#sa_selected').empty(); return; }
        var h='<div style="border:1px solid var(--warm-line);border-radius:5px;padding:5px;background:var(--warm-bg);max-height:78px;overflow:auto;">';
        ids.forEach(function(id){
            var u=RD.users.find(function(x){return +x.id===id;});
            h+='<span class="label" style="background:#C0762C;display:inline-block;margin:2px;font-size:12px;">'+esc(u?u.user_cname:('#'+id))
              +' <a href="#" onclick="R.saToggle('+id+');return false;" style="color:#fff;opacity:.85;">×</a></span>';
        });
        $('#sa_selected').html(h+'</div>');
    }
    function submitShiftAssign(){
        var users=$('#sa_users input:checked').map(function(){return +this.value;}).get();
        if(!users.length){ alert('請選人員'); return; }
        var p={shift_type_id:+$('#sa_shift').val(), user_ids:users, date_from:$('#sa_from').val(), date_to:$('#sa_to').val(),
               weekdays:$('.sa-wd:checked').map(function(){return +this.value;}).get(), skip_holiday:$('#sa_skipholiday').is(':checked')?1:0};
        if(!p.date_from){ alert('請選起始日'); return; }
        var sh=(window.__shifts||[]).find(function(x){return +x.id===+p.shift_type_id;});
        if(sh && sh.effective_from && p.date_from<sh.effective_from && !confirm('「'+sh.name+'」自 '+egFmtDate(sh.effective_from)+' 起才生效，'+egFmtDate(p.date_from)+' 到生效日之前的日期不會排入。要繼續嗎？')) return;
        if(!p.date_to && !confirm('「迄」未設定＝長期單，將先排 12 個月（之後自動延伸）。要繼續嗎？')) return;
        var oldIds=$('#sa_oldids').val();
        if(oldIds){   // 編輯模式：重建這張排班單
            p.old_ids=JSON.parse(oldIds);
            p.include_past=$('#sa_include_past').is(':checked')?1:0;
            previewThen(p,function(){
                post('update_shift_block',{payload:JSON.stringify(p)}).done(function(r){
                    if(!r.success){alert(r.message);return;}
                    $('#shiftAssignModal').modal('hide');
                    alert('已更新：移除 '+r.deleted+' 筆、重建 '+r.inserted+' 筆'+(r.replaced?('，取代原有其他班別 '+r.replaced+' 筆'):'')+(p.include_past?'':'（過去日期未變動）'));
                    loadShiftCal(); loadBlocks();
                });
            });
            return;
        }
        previewThen(p,function(){
            post('add_shift_assign',{payload:JSON.stringify(p)}).done(function(r){ if(!r.success){alert(r.message);return;} $('#shiftAssignModal').modal('hide');
                alert('已排入 '+r.inserted+' 筆'+(r.replaced?('，取代原有其他班別 '+r.replaced+' 筆'):'')+(r.long_term?('（長期單，已先排到 '+r.date_to+'）'):'')); loadShiftCal(); loadBlocks(); });
        });
    }
    /* 排入前先預覽「會取代哪些既有排班」；沒有重疊就直接執行 */
    function rpTable(groups){
        var h='<table class="rst-list"><tr><th>人員</th><th>期間</th><th>天數</th><th>原班別</th><th></th><th>改成</th></tr>';
        groups.forEach(function(g){
            h+='<tr><td>'+esc(g.name)+'</td><td>'+egFmtDate(g.date_from)+(g.date_to!==g.date_from?' ~ '+egFmtDate(g.date_to):'')+'</td><td>'+g.days+' 天</td>'
              +'<td>'+esc(g.from_name)+'</td><td style="text-align:center;color:#b5651d">→</td><td><b>'+esc(g.to_name)+'</b></td></tr>';
        });
        return h+'</table>';
    }
    function previewThen(p,go){
        var q=$.extend({},p); if(p.old_ids) q.include_past=p.include_past||0;
        post('preview_shift_assign',{payload:JSON.stringify(q)}).done(function(r){
            if(!r.success){ alert(r.message); return; }
            if(!r.total){ go(); return; }
            $('#rpTitle').text('日期重疊：將取代原有班別');
            $('#rpNote').html(r.replace_on
                ? '「'+esc(r.to_name)+'」設為<b>日期重疊時取代</b>，以下共 <b style="color:#c0392b">'+r.total+'</b> 筆原有排班會被改成「'+esc(r.to_name)+'」：'
                : '「'+esc(r.to_name)+'」設為<b>可並存</b>，以下 '+r.total+' 筆與既有班別重疊，將<b>同時存在</b>（不取代）：');
            $('#rpBody').html(rpTable(r.groups));
            $('#rpOk').off('click').on('click',function(){ $('#replaceModal').modal('hide'); go(); });
            $('#replaceModal').modal('show');
        });
    }
    /* 整理舊資料：同一人同一天多個班別 → 以最後排入者為準 */
    function fixOverlap(){
        post('fix_shift_overlap',{dry:1}).done(function(r){
            if(!r.success){ alert(r.message); return; }
            if(!r.total){ alert('沒有發現日期重疊的排班。'); return; }
            $('#rpTitle').text('整理日期重疊的舊排班');
            $('#rpNote').html('發現 <b style="color:#c0392b">'+r.total+'</b> 筆重疊排班（同一人同一天有多個班別）。依排入先後，<b>後排入的班別為準</b>，較早排入的改掉（班別設為「可並存」、代理補班、已簽到、換班中者不動）：');
            $('#rpBody').html(rpTable(r.groups));
            $('#rpOk').off('click').on('click',function(){
                post('fix_shift_overlap',{}).done(function(x){ if(!x.success){alert(x.message);return;}
                    $('#replaceModal').modal('hide'); alert('已整理 '+x.done+' 筆'); loadShiftCal(); loadBlocks(); });
            });
            $('#replaceModal').modal('show');
        });
    }
    /* 全員班別總表（人 × 日） */
    $(document).on('hidden.bs.modal','#replaceModal',function(){ if($('.modal.in').length) $('body').addClass('modal-open'); });
    var mxYm=null;
    function openMatrix(){ mxYm=mxYm||ym(new Date()); $('#matrixModal').modal('show'); loadMatrix(); }
    function matrixMove(n){ if(n===0){ mxYm=ym(new Date()); } else { var d=new Date(mxYm+'-01'); d.setMonth(d.getMonth()+n); mxYm=ym(d); } loadMatrix(); }
    function loadMatrix(){
        post('get_shift_matrix',{ym:mxYm, filter_dept:$('#mxDept').val()||0}).done(function(r){
            if(!r.success) return;
            $('#mxYm').text(r.ym.replace('-',' 年 ')+' 月');
            var sm={}; r.shifts.forEach(function(s){ sm[s.id]=s; });
            var hol={},mk={}; (r.holidays||[]).forEach(function(d){hol[d]=1;}); (r.makeup||[]).forEach(function(d){mk[d]=1;});
            var used={}; r.people.forEach(function(p){ Object.keys(p.cells).forEach(function(d){ p.cells[d].forEach(function(c){ used[c.s]=1; }); }); });
            $('#mxLegend').html(r.shifts.filter(function(s){return used[s.id];}).map(function(s){
                return '<span style="display:inline-block;padding:1px 7px;border-radius:3px;background:'+(s.color||'#C0762C')+';color:#fff;margin-right:4px">'+esc(s.name)+'</span>'; }).join(''));
            var wd=['日','一','二','三','四','五','六'], y=+r.ym.slice(0,4), m=+r.ym.slice(5,7);
            var h='<table class="rst-list" style="width:auto;border-collapse:separate;border-spacing:0"><thead><tr><th style="position:sticky;left:0;top:0;z-index:3;min-width:120px">人員</th>';
            for(var d=1;d<=r.days;d++){ var ds=r.ym+'-'+String(d).padStart(2,'0'), dw=new Date(y,m-1,d).getDay(), off=hol[ds]||((dw===0||dw===6)&&!mk[ds]);
                h+='<th style="position:sticky;top:0;z-index:2;min-width:34px;text-align:center;padding:3px 2px;'+(off?'background:#efe6d8;':'')+(ds===r.today?'box-shadow:inset 0 -3px #8c5320;':'')+'">'+d+'<br><span style="font-weight:normal;font-size:11px">'+wd[dw]+'</span></th>'; }
            h+='</tr></thead><tbody>';
            if(!r.people.length) h+='<tr><td colspan="'+(r.days+1)+'" style="padding:14px;color:#a08c72">這個月沒有排班資料</td></tr>';
            var lastDept=null;
            r.people.forEach(function(p){
                if(p.dept!==lastDept){ lastDept=p.dept; h+='<tr><td colspan="'+(r.days+1)+'" style="background:var(--warm-bg);color:var(--warm-head);font-weight:bold;position:sticky;left:0">'+esc(p.dept||'（未分部門）')+'</td></tr>'; }
                var part=(p.d1>1||p.d2<r.days)?('<div style="color:#c0562c;font-size:11px">'+(+r.ym.slice(5,7))+'/'+p.d1+'~'+(+r.ym.slice(5,7))+'/'+p.d2+' 在此部門</div>'):'';
                var ex=(p.extra&&p.extra.length)?('<div style="color:#8a5a2b;font-size:11px">兼任：'+p.extra.map(esc).join('、')+'</div>'):'';
                h+='<tr><td style="position:sticky;left:0;background:#fff;z-index:1;white-space:nowrap"><b>'+esc(p.name)+'</b> <span style="color:#a08c72;font-size:11px">'+esc(p.pos||'')+'</span>'+ex+part+'</td>';
                for(var d=1;d<=r.days;d++){
                    var ds=r.ym+'-'+String(d).padStart(2,'0'), dw=new Date(y,m-1,d).getDay(), off=hol[ds]||((dw===0||dw===6)&&!mk[ds]);
                    var inSeg=(d>=p.d1&&d<=p.d2), cs=inSeg?(p.cells[d]||[]):[], inner='';
                    cs.forEach(function(c){ var s=sm[c.s]||{name:'?',color:'#999'};
                        inner+='<div title="'+esc(s.name+(c.ag?'（代理）':''))+'" style="background:'+(s.color||'#C0762C')+';color:#fff;border-radius:3px;font-size:11px;line-height:15px;margin:1px 0;white-space:nowrap;overflow:hidden">'+esc(String(s.name).replace(/[（(].*$/,'').substr(0,3))+(c.ag?'代':'')+'</div>'; });
                    h+='<td style="padding:1px 2px;text-align:center;'+(!inSeg?'background:repeating-linear-gradient(45deg,#f3f3f3,#f3f3f3 4px,#e6e6e6 4px,#e6e6e6 8px);':(off?'background:#f6f0e6;':''))+(cs.length>1?'outline:2px solid #DD5138;outline-offset:-2px;':'')+'">'+inner+'</td>';
                }
                h+='</tr>';
            });
            $('#mxBody').html(h+'</tbody></table>');
            mxData=r;
        });
    }
    var mxData=null;
    /* 列印（A4 橫式、表頭每頁重複、頁碼左下）；內容與畫面同一份資料 */
    function printMatrix(){
        var r=mxData; if(!r){ alert('尚無資料'); return; }
        var w=window.open('','_blank'); if(!w){ alert('瀏覽器封鎖了彈出視窗，請允許後再試'); return; }
        var sm={}; r.shifts.forEach(function(s){ sm[s.id]=s; });
        var hol={},mk={}; (r.holidays||[]).forEach(function(d){hol[d]=1;}); (r.makeup||[]).forEach(function(d){mk[d]=1;});
        var y=+r.ym.slice(0,4), m=+r.ym.slice(5,7), wd=['日','一','二','三','四','五','六'], used={};
        r.people.forEach(function(p){ Object.keys(p.cells).forEach(function(d){ if(d>=p.d1&&d<=p.d2) p.cells[d].forEach(function(c){ used[c.s]=1; }); }); });
        var key=r.shifts.filter(function(s){return used[s.id];}).map(function(s){ return '<span><i style="background:'+(s.color||'#C0762C')+'"></i>'+esc(s.name)+'　'+String(s.start_time).substring(0,5)+'~'+String(s.end_time).substring(0,5)+'</span>'; }).join('');
        var h='<table><thead><tr><th class="nm">人員</th>';
        for(var d=1;d<=r.days;d++){ var ds=r.ym+'-'+String(d).padStart(2,'0'), dw=new Date(y,m-1,d).getDay(), off=hol[ds]||((dw===0||dw===6)&&!mk[ds]);
            h+='<th'+(off?' class="off"':'')+'>'+d+'<br>'+wd[dw]+'</th>'; }
        h+='</tr></thead><tbody>'; var last=null;
        r.people.forEach(function(p){
            if(p.dept!==last){ last=p.dept; h+='<tr><td colspan="'+(r.days+1)+'" class="grp">'+esc(p.dept)+'</td></tr>'; }
            var part=(p.d1>1||p.d2<r.days)?('<br><small>'+m+'/'+p.d1+'~'+m+'/'+p.d2+' 在此部門</small>'):'';
            var ex=(p.extra&&p.extra.length)?('<br><small>兼任：'+p.extra.map(esc).join('、')+'</small>'):'';
            h+='<tr><td class="nm"><b>'+esc(p.name)+'</b> '+esc(p.pos||'')+ex+part+'</td>';
            for(var d=1;d<=r.days;d++){
                var ds=r.ym+'-'+String(d).padStart(2,'0'), dw=new Date(y,m-1,d).getDay(), off=hol[ds]||((dw===0||dw===6)&&!mk[ds]), inSeg=(d>=p.d1&&d<=p.d2);
                var cs=inSeg?(p.cells[d]||[]):[];
                h+='<td class="'+(!inSeg?'na':(off?'off':''))+(cs.length>1?' dup':'')+'">'+cs.map(function(c){ var s=sm[c.s]||{name:'?',color:'#999'};
                    return '<div class="c" style="background:'+(s.color||'#C0762C')+'">'+esc(String(s.name).replace(/[（(].*$/,'').substr(0,3))+(c.ag?'代':'')+'</div>'; }).join('')+'</td>';
            }
            h+='</tr>';
        });
        h+='</tbody></table>';
        var title=(r.company?esc(r.company)+'　':'')+'全員班別總表';
        w.document.write('<!DOCTYPE html><html lang="zh-Hant"><head><meta charset="utf-8"><title>全員班別總表 '+r.ym+'</title><style>'
          +'@page{size:A4 landscape;margin:10mm 8mm 14mm 8mm;@bottom-left{content:"第 "counter(page)" 頁／共 "counter(pages)" 頁";font-size:10px}}'
          +'body{font-family:"Microsoft JhengHei","PingFang TC",sans-serif;color:#3a2e20;margin:0}'
          +'h2{font-size:16px;margin:0 0 3px;text-align:center}.sub{font-size:11px;color:#7a6a52;margin-bottom:6px;text-align:center}'
          +'.key{font-size:10px;margin-bottom:6px}.key span{display:inline-block;margin-right:10px}.key i{display:inline-block;width:9px;height:9px;border-radius:2px;margin-right:3px;vertical-align:middle}'
          +'table{width:100%;border-collapse:collapse;table-layout:fixed}thead{display:table-header-group}tr{page-break-inside:avoid}'
          +'th,td{border:1px solid #c9b99f;font-size:8px;padding:1px;text-align:center;overflow:hidden}th{background:#f6ead8}'
          +'.nm{width:30mm;text-align:left;font-size:8.5px;padding:1px 3px}small{font-size:7px;color:#7a6a52}'
          +'.grp{background:#f6ead8;text-align:left;font-weight:bold;font-size:9px;padding:2px 4px}'
          +'.off{background:#efe6d8}.na{background:#e9e9e9}.dup{outline:1.5px solid #DD5138;outline-offset:-1.5px}'
          +'.c{color:#fff;border-radius:2px;margin:1px 0;white-space:nowrap;overflow:hidden;-webkit-print-color-adjust:exact;print-color-adjust:exact}'
          +'th,td,.grp{-webkit-print-color-adjust:exact;print-color-adjust:exact}'
          +'</style></head><body><h2>'+title+'</h2><div class="sub">'+r.ym.replace('-',' 年 ')+' 月　'+($('#mxDept option:selected').text())+'　列印日期：'+new Date().toLocaleDateString('zh-TW')+'</div>'
          +'<div class="key">'+key+'</div>'+h+'</body></html>');
        w.document.close();
        setTimeout(function(){ try{ w.focus(); w.print(); }catch(e){} },500);
    }

    /* ── 排班單清單（連續排班合併成一張單，可點編輯）── */
    var blockData=[];
    function loadBlocks(){
        if(!curShift) return;
        post('list_shift_blocks',{shift_type_id:curShift.id}).done(function(r){
            if(!r.success) return;
            blockData=r.blocks||[];
            if(!blockData.length){ $('#blockList').html('<div style="color:#a08c72;padding:8px;">尚無排班，請按上方「排班」建立。</div>'); return; }
            var wdn=['','一','二','三','四','五','六','日'];
            var h='<table class="rst-list"><tr><th>期間</th><th>星期</th><th>天數</th><th>人員</th><th>操作</th></tr>';
            blockData.forEach(function(b,i){
                var past=(b.date_to < r.today);
                var wd=(b.weekdays&&b.weekdays.length&&b.weekdays.length<7)?b.weekdays.map(function(w){return wdn[w];}).join('、'):'每天';
                var names=(b.user_names||[]);
                var who=names.length<=4 ? names.map(esc).join('、')
                       : (names.slice(0,4).map(esc).join('、')+' …等 '+names.length+' 人');
                h+='<tr'+(past?' style="opacity:.55"':'')+'>'
                  +'<td><span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:'+b.color+';margin-right:4px"></span>'
                    +b.date_from+(b.date_to!==b.date_from?' ~ '+b.date_to:'')+(past?' <span class="label label-default">已過</span>':'')+'</td>'
                  +'<td>'+wd+'</td><td>'+b.days+' 天</td>'
                  +'<td><b style="color:#b5651d">共 '+(b.person_count||names.length)+' 人</b>　<span style="font-size:12px">'+who+'</span></td>'
                  +'<td>'+(r.can_edit?'<button class="btn btn-xs btn-warning" onclick="R.editBlock('+i+')"><i class="fa fa-pencil"></i> 整張編輯</button> <button class="btn btn-xs btn-default" style="color:#c0392b" onclick="R.delBlock('+i+')"><i class="fa fa-trash"></i> 整張刪除</button>':'—')+'</td></tr>';
            });
            $('#blockList').html(h+'</table>');
        });
    }
    function editBlock(i){ var b=blockData[i]; if(b) openShiftAssign(b); }
    function delBlock(i){
        var b=blockData[i]; if(!b) return;
        var info=b.shift_name+'\n'+b.date_from+' ~ '+b.date_to+'（'+b.days+' 天）\n人員：'+(b.user_names||[]).join('、')+'（共 '+(b.person_count||0)+' 人）';
        var inc=0;
        if(RD.isAdmin){
            if(!confirm('刪除整張排班單？\n\n'+info)) return;
            inc=confirm('要「連同已過去的日期」一起刪除嗎？\n\n確定＝全部刪除（測試用）\n取消＝只刪今天以後（保留歷史）')?1:0;
        } else {
            if(!confirm('刪除整張排班單？\n\n'+info+'\n\n（已過去的日期不會刪除）')) return;
        }
        post('delete_shift_block',{ids:b.ids, include_past:inc}).done(function(r){ if(!r.success){alert(r.message);return;} alert('已刪除 '+r.deleted+' 筆'); loadShiftCal(); loadBlocks(); });
    }
    function openShiftDay(ds){
        if(!shiftCalData) return;
        var cells=(shiftCalData.cells[ds]||[]).filter(function(c){return !shiftHidden[c.shift_id];});
        $('#shiftDayTitle').text(ds+' 班別排班');
        if(!cells.length){ $('#shiftDayBody').html('<div style="color:#a08c72">當天無排班</div>'); }
        else{
            var h='<table class="rst-list" style="width:100%"><tr><th>班別</th><th>人員</th><th>操作</th></tr>';
            cells.forEach(function(c){
                var act='';
                if(shiftCalData.can_edit){
                    if(c.leave) act+=' <button class="btn btn-xs btn-warning" onclick="R.fillAgent('+c.aid+',\''+esc(c.name).replace(/'/g,"\\\x27")+'\')" title="以其代理人補此班"><i class="fa fa-user-md"></i> 代理補班</button>';
                    act+=' <button class="btn btn-xs btn-default" onclick="R.editShiftAssign('+c.aid+')"><i class="fa fa-pencil"></i> 編輯</button>';
                    act+=' <button class="btn btn-xs btn-default" onclick="R.shiftChange('+c.aid+',\''+esc(c.name).replace(/'/g,"\\\x27")+'\')">調班</button>';
                    act+=' <button class="btn btn-xs btn-default" style="color:#c0392b" onclick="R.delShiftAssign('+c.aid+')">移除</button>';
                }
                h+='<tr'+(c.mine?' style="background:#fbf3e6"':'')+'><td><span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:'+c.color+';margin-right:4px"></span>'+esc(c.lane_name)+(c.time?' <span style="color:#a08c72">'+c.time+'</span>':'')+'</td>'
                  +'<td>'+esc(c.name)+' '+leaveHtml(c)+(c.is_agent?' <span class="label" style="background:#8c5a3c">代</span>':'')+(c.mine?' <span class="label label-warning">我</span>':'')+'</td>'
                  +'<td>'+(act||'—')+'</td></tr>';
            });
            $('#shiftDayBody').html(h+'</table>');
        }
        $('#shiftDayModal').modal('show');
    }
    function refreshShiftDay(){ if($('#shiftDayModal').is(':visible')){ var t=$('#shiftDayTitle').text().slice(0,10); setTimeout(function(){openShiftDay(t);},150); } }
    function shiftSign(aid,to){ post(to?'shift_sign':'shift_unsign',{aid:aid}).done(function(r){ if(!r.success){alert(r.message);return;} loadShiftCal(); refreshShiftDay(); }); }
    function delShiftAssign(aid){ if(!confirm('移除這筆排班？')) return; post('del_shift_assign',{aid:aid}).done(function(r){ if(!r.success){alert(r.message);return;} loadShiftCal(); refreshShiftDay(); }); }
    /* ── 自動套用設定：部門預設班別＋個人例外 ── */
    function sdShiftOpts(sel){
        return '<option value="0">— 不自動排 —</option>'+(window.__shifts||[]).filter(function(s){return +s.is_active===1;}).map(function(s){
            return '<option value="'+s.id+'"'+(+sel===+s.id?' selected':'')+'>'+esc(s.name)+'</option>'; }).join('');
    }
    function sdSave(scope,ref,sel){
        post('shift_default_save',{scope:scope,ref_id:ref,shift_type_id:$(sel).val()}).done(function(r){
            if(!r.success){ alert(r.message); return; }
            $('#sdMsg').text('已套用：新增 '+r.inserted+' 筆、移除 '+r.deleted+' 筆（今天起 12 個月，只排上班日）');
            loadShiftCal(); sdLoad();
        });
    }
    function sdLoad(){
        post('shift_default_get',{}).done(function(r){
            if(!r.success){ alert(r.message); return; }
            var dm=r.dept_map||{}, shiftName={}; (window.__shifts||[]).forEach(function(s){shiftName[s.id]=s.name;});
            var h='<p class="help-block" style="margin-top:0">部門設定預設班別後，該部門人員（以主要部門為準）自動排入，不用逐人設定；只有班別和部門不同的人才需要下方「個人例外」。</p>'
                 +'<table class="rst-list"><tr><th>部門</th><th>預設班別</th></tr>';
            r.depts.forEach(function(d){ h+='<tr><td>'+esc(d.name)+'</td><td><select class="form-control input-sm" onchange="R.sdSave(\'dept\','+d.id+',this)">'+sdShiftOpts(dm[d.id]||0)+'</select></td></tr>'; });
            h+='</table><h5 style="margin-top:14px">個人例外</h5>';
            if(r.conflicts.length){ h+='<div class="alert alert-warning" style="padding:6px 10px">以下人員主要與兼任部門的預設班別不同，系統不會自動排，請在此指定：</div>'; }
            var rows=r.conflicts.map(function(c){return {user_id:c.user_id,name:c.name,shift_id:0,warn:1};}).concat(r.users.map(function(u){return {user_id:u.user_id,name:u.name,shift_id:u.shift_id};}));
            h+='<table class="rst-list"><tr><th>人員</th><th>班別</th></tr>';
            rows.forEach(function(u){ h+='<tr><td>'+esc(u.name)+(u.warn?' <span class="label label-warning">兼任衝突</span>':'')+'</td><td><select class="form-control input-sm" onchange="R.sdSave(\'user\','+u.user_id+',this)">'+sdShiftOpts(u.shift_id)+'</select></td></tr>'; });
            h+='</table><div style="margin-top:8px"><select id="sdNewUser" class="form-control input-sm" style="display:inline-block;width:200px" data-eg-filter="輸入人員姓名篩選…">'+userOptions(0)+'</select> '
              +'<select id="sdNewShift" class="form-control input-sm" style="display:inline-block;width:160px">'+sdShiftOpts(0)+'</select> '
              +'<button class="btn btn-sm btn-warning" onclick="R.sdSave(\'user\',$(\'#sdNewUser\').val(),\'#sdNewShift\')">新增例外</button></div>'
              +'<div id="sdMsg" class="text-muted" style="margin-top:8px"></div>';
            $('#sdBody').html(h);
        });
    }
    function openShiftDefault(){
        if(!$('#shiftDefaultModal').length){
            $('body').append('<div class="modal fade" id="shiftDefaultModal" tabindex="-1"><div class="modal-dialog"><div class="modal-content"><div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button><h4 class="modal-title">自動套用固定班別</h4></div><div class="modal-body" id="sdBody" style="max-height:70vh;overflow-y:auto"></div></div></div></div>');
        }
        sdLoad(); $('#shiftDefaultModal').modal('show');
    }
    /* ── 批次編輯排班 ── */
    var btRows=[];
    function openShiftBatch(){
        var ss=(window.__shifts||[]);
        if(!ss.length){ alert('尚無班別'); return; }
        var opt=ss.map(function(s){return '<option value="'+s.id+'">'+esc(s.name)+'（'+String(s.start_time).substring(0,5)+'~'+String(s.end_time).substring(0,5)+'）</option>';}).join('');
        $('#bt_shift').html('<option value="0">— 全部班別 —</option>'+opt);
        if(curShift) $('#bt_shift').val(curShift.id);   // 預設＝目前選取的班別
        $('#bt_new_shift').html(ss.filter(function(s){return +s.is_active===1;}).map(function(s){return '<option value="'+s.id+'">'+esc(s.name)+'（'+String(s.start_time).substring(0,5)+'~'+String(s.end_time).substring(0,5)+'）</option>';}).join(''));
        $('#bt_new_user').html(userOptions(0));
        var t=shiftCalData?shiftCalData.today:new Date().toISOString().slice(0,10);
        $('#bt_from').val(t); $('#bt_to').val((new Date(new Date(t).getTime()+30*864e5)).toISOString().slice(0,10));
        $('.bt-wd').prop('checked',false); $('#bt_search').val(''); $('#bt_agent').prop('checked',false);
        $('#bt_users').html(RD.users.map(function(u){return '<label class="btitem" style="display:block;font-weight:normal;margin:1px 0"><input type="checkbox" value="'+u.id+'" onchange="R.btSync()"> '+esc(u.user_cname)+posLabel(u)+'</label>';}).join(''));
        btRows=[]; $('#bt_list').empty(); $('#bt_result').text(''); btSync(); btOpChange();
        $('#shiftBatchModal').modal('show');
    }
    function btFilter(){ var q=$('#bt_search').val().toLowerCase(); $('#bt_users .btitem').each(function(){ $(this).toggle($(this).text().toLowerCase().indexOf(q)>=0); }); }
    function btAll(v){ $('#bt_users .btitem:visible input').prop('checked',v); btSync(); }
    function btSync(){ $('#bt_count').text('已選 '+$('#bt_users input:checked').length+' 人'); }
    function btOpChange(){ var v=$('[name=btOp]:checked').val(); $('#bt_op_shift').toggle(v==='shift'); $('#bt_op_user').toggle(v==='user'); }
    function btPreview(){
        var p={shift_type_id:+$('#bt_shift').val()||0, user_ids:$('#bt_users input:checked').map(function(){return +this.value;}).get(),
               date_from:$('#bt_from').val(), date_to:$('#bt_to').val(), weekdays:$('.bt-wd:checked').map(function(){return +this.value;}).get()};
        if(!p.date_from||!p.date_to){ alert('請選日期區間'); return; }
        post('preview_shift_batch',p).done(function(r){
            if(!r.success){ alert(r.message); return; }
            btRows=r.rows||[];
            $('#bt_result').text('符合 '+r.count+' 筆');
            if(!btRows.length){ $('#bt_list').html('<div style="color:#a08c72;padding:8px">沒有符合條件的排班</div>'); return; }
            var h='<table class="rst-list"><tr><th>日期</th><th>班別</th><th>人員</th></tr>';
            btRows.forEach(function(x){ h+='<tr><td>'+x.work_date+'</td><td>'+esc(x.shift_name)+'</td><td>'+esc(x.user_name)+'</td></tr>'; });
            $('#bt_list').html(h+'</table>');
        });
    }
    function btApply(){
        if(!btRows.length){ alert('請先按「預覽符合的排班」，確認要修改哪些'); return; }
        var op=$('[name=btOp]:checked').val();
        var ids=btRows.map(function(x){return x.id;});
        var d={ids:ids, op:op};
        var msg='';
        if(op==='shift'){ d.new_shift_type_id=+$('#bt_new_shift').val(); msg='把這 '+ids.length+' 筆改成「'+$('#bt_new_shift option:selected').text()+'」？'; }
        else if(op==='user'){ d.new_user_id=+$('#bt_new_user').val(); d.is_agent=$('#bt_agent').is(':checked')?1:0; msg='把這 '+ids.length+' 筆換成「'+$('#bt_new_user option:selected').text()+'」？'; }
        else { msg='確定移除這 '+ids.length+' 筆排班？此動作無法復原。'; }
        if(!confirm(msg)) return;
        post('apply_shift_batch',d).done(function(r){
            if(!r.success){ alert(r.message); return; }
            $('#shiftBatchModal').modal('hide');
            alert('已處理 '+r.affected+' 筆'+(r.skipped?('，略過 '+r.skipped+' 筆（重複或已相同）'):''));
            loadShiftCal();
        });
    }

    function editShiftAssign(aid){
        var c=null; Object.keys(shiftCalData.cells).forEach(function(d){ (shiftCalData.cells[d]||[]).forEach(function(x){ if(x.aid===aid){c=x;c.__d=d;} }); });
        if(!c) return;
        var ss=(window.__shifts||[]).filter(function(s){return +s.is_active===1;});
        var html='<div class="form-group"><label>班別</label><select id="esShift" class="form-control">'
            +ss.map(function(s){return '<option value="'+s.id+'"'+(+s.id===+c.shift_id?' selected':'')+'>'+esc(s.name)+'（'+String(s.start_time).substring(0,5)+'~'+String(s.end_time).substring(0,5)+'）</option>';}).join('')+'</select></div>'
            +'<div class="form-group"><label>人員</label><select id="esUser" class="form-control">'+userOptions(0)+'</select></div>'
            +'<div class="form-group"><label>日期</label><input type="date" id="esDate" class="form-control" value="'+c.__d+'"></div>';
        showPrompt('編輯排班', html, function(){
            post('update_shift_assign',{aid:aid,shift_type_id:$('#esShift').val(),user_id:$('#esUser').val(),work_date:$('#esDate').val()}).done(function(r){
                if(!r.success){alert(r.message);return;} $('#promptModal').modal('hide'); loadShiftCal(); refreshShiftDay();
            });
        });
        $('#esUser').val(c.user_id);
    }
    function shiftChange(aid,cur){
        var html='<div style="margin-bottom:8px">把「'+esc(cur)+'」這天的班改由：</div>'
            +'<select id="scUser" class="form-control">'+userOptions(0)+'</select>'
            +'<div class="checkbox"><label><input type="checkbox" id="scAgent"> 標記為代理（原負責人保留於紀錄）</label></div>'
            +'<input id="scNote" class="form-control" placeholder="備註（選填）">';
        showPrompt('調班（換人）', html, function(){
            post('shift_change_user',{aid:aid,new_user_id:$('#scUser').val(),is_agent:$('#scAgent').is(':checked')?1:0,note:$('#scNote').val()}).done(function(r){
                if(!r.success){alert(r.message);return;} $('#promptModal').modal('hide'); loadShiftCal(); refreshShiftDay();
            });
        });
    }
    function fillAgent(aid,cur){
        post('shift_agent_candidates',{aid:aid}).done(function(r){
            if(!r.success){alert(r.message);return;}
            var cands=r.candidates||[];
            var html='<div style="margin-bottom:8px">「'+esc(cur)+'」當天請假，選擇代理人補此班：</div>';
            if(cands.length){
                html+='<select id="faUser" class="form-control">'+cands.map(function(c){return '<option value="'+c.user_id+'">'+esc(c.user_cname)+(c.source==='BY_POSITION'?'（職稱代理）':'（指定代理）')+'</option>';}).join('')+'</select>'
                    +'<div style="color:#8a7a63;font-size:12px;margin-top:6px"><i class="fa fa-info-circle"></i> 名單來自 HR 代理人設定（delegate）。</div>';
            } else {
                html+='<div style="color:#c0392b;margin-bottom:6px"><i class="fa fa-exclamation-triangle"></i> 此人未設定代理人（HR 設定→代理人），改為手動選人：</div>'
                    +'<select id="faUser" class="form-control">'+userOptions(0)+'</select>';
            }
            showPrompt('代理補班', html, function(){
                post('shift_fill_agent',{aid:aid,agent_id:$('#faUser').val()}).done(function(rr){
                    if(!rr.success){alert(rr.message);return;} $('#promptModal').modal('hide'); loadShiftCal(); refreshShiftDay();
                });
            });
        });
    }

    $(function(){
        prefLoad(); $('#prefLimit').val(PREF.limit); $('#prefExpand').prop('checked',PREF.expand);
        $('#btn-perm-help').on('click',function(e){e.preventDefault();$('#permHelp').modal('show');});
        $('#sh_start,#sh_end,#sh_break,#sh_ot').on('input',updShiftHint); $('#sh_overnight').on('change',updShiftHint);
        <?php if ($hasAccess): ?>loadBoards(); loadMySwaps();<?php endif; ?>
    });

    return { loadBoards:loadBoards, switchScope:switchScope, selectBoard:selectBoard, loadCalendar:loadCalendar, onBsel:onBsel, reloadCal:reloadCal,
        openDay:openDay, sign:sign, openSwap:openSwap, swScope:swScope, swDays:swDays, cancelSwap:cancelSwap, respondSwap:respondSwap,
        openPlan:openPlan, planLoad:planLoad, planStart:planStart, planMove:planMove, planRemove:planRemove, planAdd:planAdd, planAddDel:planAddDel, planSave:planSave, planDel:planDel,
        openRange:openRange, rgLaneChange:rgLaneChange, submitRange:submitRange, openEditor:openEditor, openEditorCurrent:openEditorCurrent, saveBoard:saveBoard, deleteBoard:deleteBoard, copyBoard:copyBoard,
        addLane:addLane, delLane:delLane, pickColor:pickColor, onModeChange:onModeChange, onCadenceChange:onCadenceChange, onRotateChange:onRotateChange,
        toggleWk:toggleWk, toggleMo:toggleMo, onAllVis:onAllVis, filterVis:filterVis, moveMonth:moveMonth, goToday:goToday, setView:setView,
        msFilter:msFilter, msAll:msAll, selectAllRostered:selectAllRostered, openLogs:openLogs, logTab:logTab, toggleLane:toggleLane,
        calExpand:function(d){ calExpanded[d]=!dayOpen(calExpanded,d); renderCalendar(); },
        shiftExpand:function(d){ shiftExpanded[d]=!dayOpen(shiftExpanded,d); renderShiftCal(); },
        prefApply:prefApply,
        exportPdf:exportPdf, exportShiftPdf:exportShiftPdf,
        openWeekPrint:openWeekPrint, submitWeekPrint:submitWeekPrint,
        saSync:saSync, saClearAll:saClearAll, saToggle:saToggle, editShiftAssign:editShiftAssign,
        openShiftDefault:openShiftDefault, sdSave:sdSave,
        openShiftBatch:openShiftBatch, fixOverlap:fixOverlap, openMatrix:openMatrix, printMatrix:printMatrix, matrixMove:matrixMove, loadMatrix:loadMatrix, btFilter:btFilter, btAll:btAll, btSync:btSync, btOpChange:btOpChange, btPreview:btPreview, btApply:btApply,
        loadBlocks:loadBlocks, editBlock:editBlock, delBlock:delBlock,
        initShiftTab:initShiftTab, openShiftEdit:openShiftEdit, pickShiftColor:pickShiftColor, saveShift:saveShift, delShift:delShift, updShiftHint:updShiftHint, addBreak:addBreak,
        loadShiftCal:loadShiftCal, loadShiftTypes:loadShiftTypes, selectShift:selectShift, toggleShiftLane:toggleShiftLane, shiftMoveMonth:shiftMoveMonth, shiftGoToday:shiftGoToday,
        openShiftAssign:openShiftAssign, saFilter:saFilter, saAll:saAll, submitShiftAssign:submitShiftAssign, openShiftDay:openShiftDay, shiftSign:shiftSign, delShiftAssign:delShiftAssign,
        shiftChange:shiftChange, fillAgent:fillAgent };
})();
</script>
</body>
</html>
