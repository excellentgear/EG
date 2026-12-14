<?php
/**
 * 會議紀錄管理（2-GM-05-01 會議記錄／2-GM-05-03 會議通知單）
 * 資料一律走 src/store/Meeting_API.php；權限 src/common/meeting_lib.php
 * 草稿(未完成)除記錄人本人／管理員外，出席人員／主席／總經理／項目負責部門或指定人員(需簽名的人)也看得到；「檢視全部」角色僅適用已送出的會議紀錄
 *（見 meeting_can_view）。列印則另外收斂：僅記錄人本人／管理員／已完成(status=done)可印，避免他人印出草稿或簽核中的未定案內容（見 meeting_can_print）。
 */
session_start();
if (!isset($_SESSION['userName'])) {
    $_SESSION['lastpage'] = "../../views/ADM/meeting_record.php";
    header("Location:../../index.php");
    exit;
}
include_once '../../src/common/_config.php';
include_once '../../src/common/DBConnection.php';
include_once '../../src/common/meeting_lib.php';

$db = (new DBConnection())->getPDO();
meeting_ensure_schema($db);
$mUser = meeting_current_user($db);
$perms = meeting_perms($db, $mUser);

// 角色說明一律當下查資料庫現況組出，不寫死角色清單（鐵律4；比照 training_record.php）
$roleRows = [];
try {
    $roleRows = $db->query("SELECT role_id, role_code, role_name, is_system FROM roles
                            WHERE module='meeting' OR is_system=1 ORDER BY is_system DESC, role_id")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}
$featLabel = [];
foreach (MEETING_FEATURES as $f) $featLabel[$f['code']] = $f['label'];
$roleExplain = [];
foreach ($roleRows as $rr) {
    if ((int)$rr['is_system'] === 1) { $roleExplain[] = [$rr['role_name'], '系統角色，固定擁有全部權限（不可修改）']; continue; }
    $codes = [];
    try {
        $fc = $db->prepare("SELECT feature_code FROM role_features WHERE role_id=?");
        $fc->execute([(int)$rr['role_id']]);
        $codes = $fc->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {}
    if (in_array('all', $codes, true)) $desc = '固定擁有全部權限';
    else {
        $labels = [];
        foreach ($codes as $c) if (isset($featLabel[$c])) $labels[] = $featLabel[$c];
        $desc = $labels ? implode('；', $labels) : '（尚未勾選任何功能）';
    }
    $roleExplain[] = [$rr['role_name'], $desc];
}
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>會議紀錄管理</title>
    <link href="../../resource/css/bootstrap.css" rel="stylesheet">
    <link href="../../resource/css/font-awesome.css" rel="stylesheet">
    <link href="../../resource/css/nprogress.css" rel="stylesheet">
    <link href="../../resource/css/custom.css" rel="stylesheet">
    <style>
        #sidebar-menu { visibility: hidden; }
        .right_col .page-title { margin:8px 0 4px; overflow:hidden; clear:both; }
        .mt-toolbar { display:flex; flex-wrap:wrap; gap:6px; align-items:center; clear:both;
            border:1.5px solid #E8D5B5; border-radius:8px; padding:8px 10px; margin-bottom:10px; background:#FDF8EF; }
        .mt-toolbar label { margin:0; font-size:13px; color:#5b3a1e; }
        .mt-toolbar select, .mt-toolbar input[type=text], .mt-toolbar button {
            height:30px; font-size:13px; line-height:1; padding:0 10px; border:1px solid #D8BE93;
            border-radius:4px; background:#fff; color:#5b3a1e; cursor:pointer; }
        .mt-toolbar button:hover { background:#F7E0BD; }
        .mt-toolbar .btn-warm { background:#F0A24B; color:#fff; border-color:#d98a33; }
        .mt-toolbar .btn-warm:hover { background:#d98a33; }
        .page-help-btn { margin-left:auto; height:30px; font-size:13px; padding:0 14px; border:1px solid #D8BE93;
            border-radius:4px; background:#fff; color:#5b3a1e; cursor:pointer; }
        .page-help-btn:hover { background:#F7E0BD; }
        .help-doc h4 { font-size:14px; color:#8A5A2B; margin:10px 0 4px; }
        input[type=number]::-webkit-outer-spin-button, input[type=number]::-webkit-inner-spin-button { -webkit-appearance:none; margin:0; }
        input[type=number] { -moz-appearance:textfield; }
        .mt-mask { display:none; position:fixed; inset:0; background:rgba(60,40,20,.45); z-index:1050; }
        .mt-modal { background:#fff; border-radius:8px; max-width:600px; margin:40px auto; box-shadow:0 5px 25px rgba(0,0,0,.3);
            max-height:88vh; display:flex; flex-direction:column; }
        .mt-modal .m-head { background:#F7E0BD; color:#5b3a1e; font-weight:bold; padding:10px 15px; border-radius:8px 8px 0 0;
            display:flex; justify-content:space-between; }
        .mt-modal .m-head .m-close { cursor:pointer; color:#b5762a; }
        .mt-modal .m-body { padding:15px; overflow-y:auto; }
        .mt-modal .m-body label { display:block; font-size:13px; color:#5b3a1e; margin:9px 0 3px; }
        .mt-modal .m-body input[type=text], .mt-modal .m-body input[type=number], .mt-modal .m-body input[type=date],
        .mt-modal .m-body select, .mt-modal .m-body textarea { width:100%; border:1px solid #D8BE93; border-radius:4px;
            padding:5px 8px; font-size:13px; box-sizing:border-box; }
        .mt-modal .m-foot { padding:10px 15px; border-top:1px solid #EADFC8; text-align:right; }
        .mt-modal .m-foot button { height:30px; padding:0 16px; border-radius:4px; font-size:13px; border:1px solid #d98a33; cursor:pointer; }
        .mt-modal .m-foot .b-ok { background:#F0A24B; color:#fff; }
        .mt-modal .m-foot .b-cancel { background:#fff; color:#5b3a1e; border-color:#D8BE93; margin-right:6px; }
        .mt-modal .m-foot .b-danger { background:#DD5138; color:#fff; border-color:#c23f28; }
        .mt-modal.wide { max-width:920px; }
        .grid2 { display:grid; grid-template-columns:1fr 1fr; gap:0 14px; }
        .grid3 { display:grid; grid-template-columns:1fr 1fr 1fr; gap:0 14px; }
        .errmsg { color:#DD5138; font-size:11.5px; line-height:1.5; }
        input.ro-auto, input.ro-auto:focus { background:#EFEAE1 !important; color:#7a7166 !important;
            border-color:#D9D1C4 !important; cursor:not-allowed; }
        .time-in { letter-spacing:.5px; text-align:center; }
        .stat-filter { display:flex; gap:5px; flex-wrap:wrap; }
        .sf-btn { cursor:pointer; font-size:12px; border:1.5px solid transparent; border-radius:12px; padding:3px 10px;
            opacity:.55; transition:opacity .15s; }
        .sf-btn:hover { opacity:.85; }
        .sf-btn.on { opacity:1; border-color:#8A5A2B; box-shadow:inset 0 0 0 1px #fff; font-weight:bold; }
        .sf-btn b { margin-left:3px; font-weight:normal; }
        .mt-modal .m-body input.inv, .mt-modal .m-body select.inv { border-color:#DD5138 !important; background:#FFF4F0; }
        .mt-hint { margin-top:10px; font-size:12px; color:#8a6d45; background:#FDF8EF; border:1px dashed #E8D5B5;
            border-radius:6px; padding:7px 10px; line-height:1.6; }
        .mt-hint b { color:#8A5A2B; }
        .mt-sec { border-top:1px dashed #EADFC8; margin-top:10px; padding-top:6px; }
        .mt-sec-title { font-weight:bold; color:#5b3a1e; margin:6px 0 4px; }
        .mr-box { border:1px solid #E0BE86; border-radius:6px; background:#FFFBF1; padding:8px 10px; font-size:12.5px; color:#5b3a1e; }
        .mr-box .mr-sum b.bad { color:#DD5138; } .mr-box .mr-sum b.ok { color:#2e7d32; }
        .mr-row { border-top:1px dashed #E5D3B3; padding:6px 0; } .mr-row:first-of-type { border-top:0; }
        .mr-row .mr-no { font-weight:bold; color:#8A5A2B; } .mr-row .mr-tp { display:inline-block; font-size:11px; padding:0 6px; border-radius:8px; border:1px solid #D6BE94; background:#F3EBDD; color:#7a6a50; margin-left:4px; }
        .mr-row .mr-st { display:inline-block; font-size:11px; padding:0 7px; border-radius:8px; margin-left:6px; border:1px solid; white-space:nowrap; }
        .mr-ok { background:#E8F3E6; color:#2e7d32; border-color:#9CC79A; } .mr-miss { background:#FBE3D6; color:#A33A1A; border-color:#DD5138; } .mr-wv { background:#F3EBDD; color:#7a6a50; border-color:#D6BE94; }
        .mr-row .mr-ex { margin-top:3px; color:#5b3a1e; line-height:1.55; } .mr-row .mr-fact { margin-top:2px; padding:3px 7px; border-left:3px solid #F0A24B; background:#FDF8EF; }
        .mr-row .mr-duty { color:#8a7a5a; font-size:12px; } .mr-row .b-att { margin:3px 4px 0 0; }
        /* 2026-08-26：名字右方要接「當天行程」，改為一人一列的直式清單（橫排會被長字串擠爆） */
        .att-people { max-height:200px; overflow-y:auto; border:1px solid #EADFC8; border-radius:6px; padding:6px 8px;
            display:flex; flex-direction:column; gap:3px; margin-bottom:6px; min-height:20px; }
        .att-people label { font-size:12px; color:#5b3a1e; margin:0; font-weight:normal; cursor:pointer;
            display:flex; align-items:baseline; gap:5px; line-height:1.5; }
        .att-people label.blocked { color:#b0a390; cursor:not-allowed; }
        .att-people .empty { color:#b0a390; font-size:12px; }
        /* 當天行程提示：一般行程暖棕字，與會議時段重疊改用急件紅(ai-rules/10 固定三色的 E)，不可勾選者加刪節線提示 */
        .att-sched { font-size:11px; color:#8a6d45; }
        .att-sched.ov { color:#DD5138; font-weight:bold; }
        .att-sched.blk { color:#DD5138; }
        .att-pos { color:#8a6d45; }
        .sched-src { font-size:12px; color:#5b3a1e; display:block; margin:3px 0; font-weight:normal; }
        .sched-src small { color:#8a6d45; }
        button.b-att { height:28px; font-size:12px; border:1px solid #d98a33; background:#F0A24B; color:#fff; border-radius:4px; cursor:pointer; padding:0 10px; }
        button.b-att.wt { background:#fff; color:#8A5A2B; }
        .att-list-wrap { max-height:190px; overflow-y:auto; border:1px solid #EADFC8; border-radius:6px; }
        table.att-tbl { width:100%; border-collapse:collapse; font-size:12px; }
        table.att-tbl th, table.att-tbl td { border-bottom:1px solid #F0E7D5; padding:3px 8px; text-align:center; }
        table.att-tbl thead th { position:sticky; top:0; background:#F7E0BD; color:#5b3a1e; }
        table.att-tbl td.t-left { text-align:left; }
        .att-del { color:#DD5138; cursor:pointer; }
        table.itm-tbl { width:100%; border-collapse:collapse; font-size:12.5px; margin-bottom:8px; }
        table.itm-tbl th, table.itm-tbl td { border:1px solid #EADFC8; padding:4px 6px; vertical-align:top; }
        table.itm-tbl thead th { background:#F7E0BD; color:#5b3a1e; }
        table.itm-tbl textarea { width:100%; min-height:44px; border:1px solid #D8BE93; border-radius:4px; padding:4px 6px; font-size:12.5px; box-sizing:border-box; }
        table.itm-tbl input[type=text], table.itm-tbl input[type=date] { width:100%; border:1px solid #D8BE93; border-radius:4px; padding:3px 5px; font-size:12px; box-sizing:border-box; }
        /* （原本儲存格內的 .dp-pick/.dp-list 下拉已於 2026-09-02 全部改成挑選跳窗，樣式一併移除） */
        /* 負責部門／指定人員挑選跳窗（2026-09-02 使用者回報「負責人員的選單很糟糕」）：
           原本是把候選清單塞在表格儲存格內的 .dp-list（position:absolute + left/right:0），
           寬度只能等於那一欄（約 130px），「康信銘（總經理室 廠長）」這種字串整個擠成一團，
           而且它還被外層會捲動的 .m-body 裁掉。改成獨立跳窗＝有足夠寬度，且先選部門再選人。 */
        .pick-mask { z-index:1060; }                 /* 疊在編輯／調整負責人跳窗之上 */
        .pick-sel { display:flex; flex-wrap:wrap; gap:4px; min-height:26px; border:1px solid #EADFC8;
            border-radius:6px; padding:5px 7px; background:#FBF6EC; }
        .pick-sel .tg { background:#F7E0BD; color:#5b3a1e; border-radius:10px; font-size:12px; padding:2px 7px 2px 9px; white-space:nowrap; }
        .pick-sel .tg i { cursor:pointer; color:#b5762a; margin-left:4px; }
        .pick-sel .empty { color:#b0a390; font-size:12px; }
        .pick-list { max-height:300px; overflow-y:auto; border:1px solid #EADFC8; border-radius:6px; margin-top:8px; }
        /* 一定要連 .mt-modal .m-body 一起寫：本頁既有的 `.mt-modal .m-body label{display:block;margin:9px 0 3px}`
           特異度(0,2,1)高過單一 class 的 .pick-row(0,1,0)，只寫 .pick-row 的話 display:flex 會被蓋掉、
           整列退回 block，裡面的 span 變成 inline ＝ min-width 完全無效，部門/職稱/姓名 三欄會黏成一串
           「生管組組長何沐桐」。這個只有實際渲染量 rect 才看得出來，看原始碼與 node --check 都抓不到。 */
        .mt-modal .m-body label.pick-row { display:flex; align-items:baseline; gap:8px; padding:5px 10px;
            font-size:12.5px; color:#5b3a1e; cursor:pointer; border-bottom:1px solid #F5EDDF; margin:0; font-weight:normal; }
        .mt-modal .m-body label.pick-row:last-child { border-bottom:none; }
        .mt-modal .m-body label.pick-row:hover { background:#FBF0DD; }
        .mt-modal .m-body label.pick-row.on { background:#FDF3E2; }
        .mt-modal .m-body label.pick-row.lock { color:#8a6d45; cursor:not-allowed; background:#F5EFE4; }
        .mt-modal .m-body label.pick-row input { margin:0; width:auto; flex:0 0 auto; }
        .mt-modal .m-body label.pick-row .p-dept { color:#8a6d45; flex:0 0 88px; }
        .mt-modal .m-body label.pick-row .p-pos  { color:#8a6d45; flex:0 0 66px; }
        .mt-modal .m-body label.pick-row .p-name { font-weight:bold; flex:0 0 auto; }
        .mt-modal .m-body label.pick-row .p-more { color:#b0956f; font-size:11.5px; }
        .pick-empty { color:#b0a390; font-size:12px; padding:10px; }
        .pick-count { font-size:12px; color:#8a6d45; margin-top:6px; }
        /* 儲存格內只留已選標籤＋一顆按鈕，不再塞下拉清單 */
        .own-cell .tg { background:#F7E0BD; color:#5b3a1e; border-radius:9px; font-size:11px; padding:1px 5px 1px 7px;
            white-space:nowrap; display:inline-block; margin:0 2px 2px 0; }
        .own-cell .tg i { cursor:pointer; color:#b5762a; margin-left:3px; }
        .own-btn { font-size:11px; border:1px dashed #D8BE93; background:#fff; color:#8A5A2B; border-radius:4px;
            cursor:pointer; padding:2px 7px; width:100%; }
        .own-btn:hover { background:#FBF0DD; }
        .cf-more-btn { display:inline-block; font-size:11px; color:#8A5A2B; background:#FBF0DD; border:1px solid #E8D5B5;
            border-radius:10px; padding:1px 8px; margin-top:3px; cursor:pointer; }
        .cf-more-btn:hover { background:#F7E0BD; text-decoration:none; }
        .confirm-yes { color:#7a5217; font-weight:bold; font-size:11.5px; }
        .confirm-no { color:#b0a390; font-size:11.5px; }
        .mt-table-wrap { overflow-x:auto; border:1px solid #E8D5B5; border-radius:6px; background:#fff; }
        table.mt-table { width:100%; border-collapse:collapse; font-size:13px; }
        table.mt-table th, table.mt-table td { border:1px solid #EADFC8; padding:6px 8px; text-align:center; }
        table.mt-table thead th { background:#F7E0BD; color:#5b3a1e; font-weight:bold; }
        table.mt-table tbody tr:nth-child(even) { background:#FBF6EC; }
        table.mt-table tbody tr:hover { background:#FBF0DD; }
        table.mt-table td.t-left { text-align:left; }
        .st-pill { display:inline-block; font-size:12px; border-radius:10px; padding:2px 9px; }
        .st-draft { background:#efe7d8; color:#7a6d5a; }
        .st-notifying { background:#F0C987; color:#5C3D00; }
        .st-ready { background:#E8B77A; color:#4d2f10; font-weight:bold; }
        .st-submitted { background:#F2C86D; color:#5C3D00; font-weight:bold; }
        .st-chair_done { background:#E8B77A; color:#4d2f10; font-weight:bold; }
        .st-done { background:#F0A24B; color:#fff; }
        .st-rejected { background:#DD5138; color:#fff; }
        .mt-op { color:#b5762a; cursor:pointer; }
        .mt-op:hover { color:#8A5A2B; text-decoration:underline; }
        .mt-op-wrap { display:flex; gap:12px; align-items:center; white-space:nowrap; }
        .view-box { font-size:12.5px; color:#5b3a1e; line-height:1.7; }
        .view-box h5 { margin:10px 0 4px; font-size:13px; color:#8A5A2B; font-weight:bold; }
        .view-box .kv { margin-bottom:6px; }
        .view-box .kv b { color:#8A5A2B; }
        .view-box table { width:100%; border-collapse:collapse; font-size:12px; background:#fff; margin-bottom:8px; }
        .view-box table th, .view-box table td { border:1px solid #EADFC8; padding:4px 7px; text-align:left; }
        .view-box table th { background:#F7E0BD; color:#5b3a1e; text-align:center; }
        .sign-row { display:flex; gap:5px; align-items:center; flex-wrap:wrap; padding:3px 0; }
        .sign-row input[type=password] { width:120px; height:26px; border:1px solid #D8BE93; border-radius:4px; padding:0 6px; font-size:12px; }
        .sign-row button { height:26px; font-size:11.5px; border:1px solid #d98a33; background:#F0A24B; color:#fff; border-radius:4px; cursor:pointer; padding:0 8px; }
        .sign-ok { color:#7a5217; font-size:11.5px; }
        .decide-box { border:1.5px solid #F0A24B; border-radius:8px; background:#FFF7E8; padding:10px 12px; margin-top:10px; }
        .decide-box textarea { width:100%; min-height:56px; border:1px solid #D8BE93; border-radius:4px; padding:5px 8px; font-size:12.5px; box-sizing:border-box; margin-top:4px; }
        .kpi-box { border:1.5px solid #D8BE93; border-radius:6px; background:#FDF8EF; padding:8px 10px; margin-top:8px; font-size:12.5px; }
        .kpi-box table { width:100%; border-collapse:collapse; font-size:12px; margin-top:4px; }
        .kpi-box table th, .kpi-box table td { border:1px solid #EADFC8; padding:4px 7px; text-align:center; }
        .kpi-meta { font-size:12px; margin-bottom:4px; }
        .kpi-week-tbl { width:100%; border-collapse:collapse; font-size:11.5px; }
        .kpi-week-tbl th, .kpi-week-tbl td { border:1px solid #D8BE93; padding:4px 6px; text-align:center; }
        .kpi-total-row { font-weight:bold; background:#FFF3DE; }
        .kpi-top3-wrap { display:flex; gap:10px; margin-top:8px; flex-wrap:wrap; }
        .kpi-top3 { flex:1 1 220px; padding-left:6px; }
        .kpi-top3-tt { font-weight:bold; font-size:12px; margin-bottom:3px; }
        .kpi-top3-tbl { width:100%; border-collapse:collapse; font-size:11px; }
        .kpi-top3-tbl th, .kpi-top3-tbl td { border:1px solid #EADFC8; padding:3px 5px; text-align:center; }
        .item-confirm-box { display:flex; gap:3px; align-items:center; flex-wrap:wrap; justify-content:center; }
        .item-confirm-box select, .item-confirm-box input, .item-confirm-box button { font-size:11.5px; }
        .item-notify-status { font-size:10.5px; color:#8a6d45; margin-top:3px; }
        /* 會議通知單（2-GM-05-03）：狀態籤配色沿用 ai-rules/10 的暖色盤，語意與會議記錄那組一致
           （灰＝還沒開始、琥珀＝等人處理、綠＝完成、急件紅＝被退回要處理） */
        /* 狀態籤＋入口按鈕同一行：這一欄不可以讓列變高（.nt-pill 自己指定 line-height，
           否則會繼承 Gentelella 全站 td span{line-height:28px} 把整列撐高，已是本專案第 N 次） */
        .nt-cell { white-space:nowrap; }
        .nt-cell .mt-op { margin-left:6px; line-height:1.6; }
        .nt-pill { display:inline-block; font-size:11px; border-radius:10px; padding:1px 8px; line-height:1.6; white-space:nowrap; }
        .nt-none { background:#EFEAE1; color:#7a7166; }
        .nt-draft { background:#F7E0BD; color:#5b3a1e; }
        .nt-submitted { background:#F0A24B; color:#fff; }
        .nt-done { background:#4E8A5A; color:#fff; }
        .nt-rejected { background:#DD5138; color:#fff; }
        .nt-units { display:grid; grid-template-columns:repeat(auto-fill, minmax(118px, 1fr)); gap:3px 8px;
            border:1px solid #EADFC8; border-radius:6px; padding:7px 9px; max-height:190px; overflow-y:auto; }
        .nt-units label { display:flex; align-items:baseline; gap:5px; margin:0; font-size:12px; color:#5b3a1e;
            font-weight:normal; cursor:pointer; line-height:1.6; }
        .nt-ro { border:1px solid #EADFC8; border-radius:6px; background:#FDF8EF; padding:8px 10px; font-size:12.5px;
            color:#5b3a1e; line-height:1.9; }
        .nt-ro b { color:#8A5A2B; }
        .nt-sign { display:flex; gap:14px; flex-wrap:wrap; align-items:center; }
        .nt-sign .nt-slot { border:1px solid #EADFC8; border-radius:6px; padding:6px 10px; min-width:170px; background:#fff; }
        .nt-sign .nt-slot .nt-slot-t { font-size:11.5px; color:#8a6d45; margin-bottom:2px; }
        .mt-noperm { margin:40px auto; max-width:520px; text-align:center; border:1.5px solid #E8D5B5; border-radius:10px;
            padding:30px; background:#FDF8EF; color:#5b3a1e; }
        @media print {
            .mt-toolbar, .nav_menu, .left_col, footer, .mt-op { display:none !important; }
            .right_col { margin:0 !important; padding:0 !important; }
        }
            .note-warn{background:#FFF3D6;border:1px solid #F0A24B;color:#6b4a16;border-radius:4px;padding:6px 10px;font-size:12px;margin:8px 0;}
</style>
</head>
<body class="nav-sm">
<div class="container body">
<div class="main_container">
    <?php include '../partPage/sideAndTopBarMenu.html' ?>
    <div class="right_col" role="main">
        <div class="page-title" style="display:flex;align-items:center;flex-wrap:wrap;">
            <h2 style="margin:6px 0;">會議紀錄管理
                <small style="color:#8a6d45;"><span id="mtHeaderDocNo"></span>會議記錄／<span id="mtHeaderNoticeDocNo"></span>會議通知單</small></h2>
            <button class="page-help-btn" id="btnPageHelp" style="margin-left:auto;"><i class="fa fa-question-circle"></i> 使用說明</button>
        </div>
        <div class="clearfix"></div>

<?php if (!$perms['canView']): ?>
        <div class="mt-noperm">
            <h4><i class="fa fa-lock"></i> 無會議記錄檢閱權限</h4>
            <p>請洽系統管理者於「使用者權限設定」指派「會議記錄」相關角色。</p>
        </div>
<?php else: ?>
        <div class="mt-toolbar">
            <label>年度</label><select id="yearSel"></select>
            <label>狀態（可複選篩選）</label>
            <div class="stat-filter" id="statFilter"></div>
            <button id="btnMtSetting" style="display:none;margin-left:auto;"><i class="fa fa-cog"></i> 模組設定</button>
            <button class="btn-warm" id="btnAddNotice" style="display:none;"><i class="fa fa-bullhorn"></i> 新增會議通知單</button>
            <button id="btnAdd" style="display:none;"><i class="fa fa-plus"></i> 新增會議紀錄</button>
        </div>
        <div id="mtPager" style="display:flex;justify-content:flex-end;align-items:center;gap:6px;margin:4px 0;font-size:13px;color:#5b3a1e;"></div>
        <div class="mt-table-wrap">
            <table class="mt-table">
                <thead><tr><th style="width:100px;">日期</th><th style="width:30%;">主題</th><th style="width:90px;">主席</th>
                    <th style="width:90px;">記錄</th><th style="width:100px;">狀態</th>
                    <th style="width:120px;">會議通知單</th><th style="width:200px;">操作</th></tr></thead>
                <tbody id="listBody"></tbody>
            </table>
        </div>
<?php endif; ?>
    </div>
</div></div>

<!-- 建立/編輯 modal -->
<div class="mt-mask" id="edMask"><div class="mt-modal wide">
    <div class="m-head"><span id="edTitle">新增會議紀錄</span><span class="m-close" onclick="edClose()">✕</span></div>
    <div class="m-body">
        <div class="grid3">
            <div style="grid-column:span 2;"><label>會議主題 *
                <select id="edPreset" style="width:auto;display:inline-block;height:20px;font-size:11px;padding:0 4px;margin-left:6px;"><option value="">套用常用設定…</option></select>
                <select id="edTpl" style="width:auto;display:inline-block;height:20px;font-size:11px;padding:0 4px;margin-left:6px;" title="套用會議範本：帶入主題／時間／地點／預設要項（管理審查等制式會議）"><option value="">套用會議範本…</option></select>
                <a href="javascript:;" id="btnTplMgr" style="display:none;font-size:11px;color:#b5762a;margin-left:4px;" onclick="openTplMgr()"><i class="fa fa-cog"></i> 範本管理</a>
                <a href="javascript:;" id="btnPresetMgr" style="display:none;font-size:11px;color:#b5762a;margin-left:4px;" onclick="openPresetMgr()"><i class="fa fa-cog"></i> 管理</a>
                <select id="edCalPick" style="width:auto;display:inline-block;height:20px;font-size:11px;padding:0 4px;margin-left:6px;" title="只列出今天的行事曆會議，自動帶入日期/時間/主題/出席人員"><option value="">從行事曆選今天的會議…</option></select></label>
                <input type="text" id="edSubject" maxlength="100" list="edSubjectTags"><datalist id="edSubjectTags"></datalist>
                <div class="errmsg" id="errEdSubject"></div></div>
            <div><label>會議日期 *</label><input type="date" id="edDate" max="9999-12-31">
                <div class="errmsg" id="errEdDate"></div></div>
            <div><label>開始時間 *</label><input type="text" id="edStart" class="time-in" maxlength="5"
                    data-eg-hint="送出前必填。24 小時制，可直接打 0900 / 900 / 9，離開欄位自動轉成 09:00">
                <div class="errmsg" id="errEdStart"></div></div>
            <div><label>結束時間 *</label><input type="text" id="edEnd" class="time-in" maxlength="5"
                    data-eg-hint="送出前必填。24 小時制，可直接打 1700 / 17，離開欄位自動轉成 17:00">
                <div class="errmsg" id="errEdEnd"></div></div>
            <div><label>地點 * <a href="javascript:void(0)" id="btnPlaceMgr" style="display:none;font-size:12px;font-weight:normal;margin-left:6px;">管理地點</a></label><select id="edLoc" class="plsel" data-eg-filter="輸入地點名稱篩選…"></select>
                <div class="errmsg" id="errEdLoc"></div></div>
            <div><label>主席（出席人員內選一位） *</label><select id="edChair"><option value="">請先加入出席人員</option></select></div>
            <div><label>記錄</label><input type="text" id="edRecorder" maxlength="50" class="ro-auto" readonly tabindex="-1" data-eg-skip title="自動帶入目前登入者，不可修改"></div>
        </div>

        <div class="mt-sec">
            <div class="mt-sec-title">出席人員 <small id="attCount" style="color:#8a6d45;font-weight:normal;"></small></div>
            <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-bottom:4px;">
                <select id="attGroupSel" style="width:170px;height:28px;border:1px solid #D8BE93;border-radius:4px;"><option value="">套用已存的群組…</option></select>
                <button type="button" class="b-att wt" onclick="groupApply()"><i class="fa fa-users"></i> 套用</button>
                <button type="button" class="b-att wt" onclick="openGroupSave()" title="把目前出席人員清單存成群組，下次可直接套用"><i class="fa fa-save"></i> 另存為群組</button>
            </div>
            <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-bottom:4px;">
                <select id="attDept" style="width:150px;height:28px;border:1px solid #D8BE93;border-radius:4px;"><option value="">選部門載入人員…</option></select>
                <button type="button" class="b-att" onclick="attAddChecked()"><i class="fa fa-user-plus"></i> 加入勾選人員</button>
                <label style="margin:0;font-size:12px;color:#8a6d45;"><input type="checkbox" id="attPickAll"> 全選</label>
                <button type="button" class="b-att" style="margin-left:auto;" onclick="edOpenSign()" title="跳窗檢視出席人員／簽到（會先自動存草稿）"><i class="fa fa-pencil-square-o"></i> 簽章／簽到</button>
            </div>
            <div id="attPeopleBox" class="att-people"></div>
            <div class="att-list-wrap">
                <table class="att-tbl"><thead><tr><th>部門</th><th>職稱</th><th>姓名</th><th style="width:26px;"></th></tr></thead>
                <tbody id="attBody"></tbody></table>
            </div>
        </div>

        <div class="mt-sec" id="edSecMr" style="display:none;">
            <div class="mt-sec-title">管理審查條文檢查（2-GM-05）<span class="mr-sum" id="mrSum" style="font-weight:normal;margin-left:8px;"></span></div>
            <div class="mr-box"><div class="hint" id="mrProc" style="margin-bottom:4px;"></div><div id="mrList"><span class="hint">載入中…</span></div></div>
        </div>
        <div class="mt-sec" id="edSecAnnounce">
            <div class="mt-sec-title">宣布事項</div>
            <table class="itm-tbl">
                <thead><tr><th style="width:30px;">NO</th><th>內容</th><th style="width:160px;">備註</th><th style="width:24px;"></th></tr></thead>
                <tbody id="itmBodyA" data-eg-row-add="itemAddAnnounce" data-eg-row-del="itemDelLastAnnounce"></tbody>
            </table>
            <button type="button" class="b-att wt" onclick="itemAdd('announce')"><i class="fa fa-plus"></i> 新增宣布事項</button>
        </div>
        <div class="mt-sec" id="edSecDirective">
            <div class="mt-sec-title">上級指示要項</div>
            <table class="itm-tbl">
                <thead><tr><th style="width:30px;">NO</th><th>報告要點及決議事項</th><th style="width:96px;">應完成日期</th>
                    <th style="width:130px;">負責部門</th><th style="width:120px;">備註</th><th style="width:24px;"></th></tr></thead>
                <tbody id="itmBodyD" data-eg-row-add="itemAddDirective" data-eg-row-del="itemDelLastDirective"></tbody>
            </table>
            <button type="button" class="b-att wt" onclick="itemAdd('directive')"><i class="fa fa-plus"></i> 新增上級指示項目</button>
            <button type="button" class="b-att wt ai-draft-btn" data-aidraft="meeting_items" data-itemkind="directive" title="AI 草稿（僅全站管理員；只限內部稽核與管理審查會議）"><i class="fa fa-magic"></i> AI 草稿（內稽／管審）</button>
        </div>
        <div class="mt-sec" id="edSecGeneral">
            <div class="mt-sec-title">會議要項</div>
            <table class="itm-tbl">
                <thead><tr><th style="width:30px;">NO</th><th>報告要點及決議事項</th><th style="width:96px;">應完成日期</th>
                    <th style="width:130px;">負責部門</th><th style="width:120px;">備註</th><th style="width:24px;"></th></tr></thead>
                <tbody id="itmBodyG" data-eg-row-add="itemAddGeneral" data-eg-row-del="itemDelLastGeneral"></tbody>
            </table>
            <button type="button" class="b-att wt" onclick="itemAdd('general')"><i class="fa fa-plus"></i> 新增會議要項</button>
            <button type="button" class="b-att wt ai-draft-btn" data-aidraft="meeting_items" data-itemkind="general" title="AI 草稿（僅全站管理員；只限內部稽核與管理審查會議）：依系統資料產生會議要項草稿，加在表格後面，請確認並指定負責部門"><i class="fa fa-magic"></i> AI 草稿（內稽／管審）</button>
        </div>

        <div class="mt-sec" id="edSecDisc">
            <div class="mt-sec-title">討論過程紀錄（選填：只記錄有討論的上級指示／會議要項，不必每項都寫）</div>
            <label style="font-weight:normal;margin:0 0 4px;"><input type="checkbox" id="discAutoDept" data-eg-skip> 新增討論列時自動代入與會者部門（各部門一行，供填寫意見）</label>
            <table class="itm-tbl">
                <thead><tr><th style="width:240px;">對應要項</th><th>討論內容</th><th style="width:24px;"></th></tr></thead>
                <tbody id="discBody"></tbody>
            </table>
            <button type="button" class="b-att wt" onclick="discAdd()"><i class="fa fa-plus"></i> 新增討論項目</button>
        </div>

        <div class="mt-sec" id="edSecSum" style="display:none;">
            <div class="mt-sec-title">管理審查結果摘要（管理審查會議必填：整場會議的整體判斷與管理階層決策）</div>
            <p style="font-size:12px;color:#8a6d45;margin:0 0 6px;">前面的要項記錄各項檢討內容；這裡只回答 5 個問題，呈現管理階層的整體判斷與決策，<b>請依實際會議討論與決議填寫</b>（不得預填未經會議確認的結論，也不是把前面欄位串起來）。
                <button type="button" class="b-att wt" onclick="mrSumDraft()" title="只用本次已經填好的要項輸入與決議整理成草稿，帶入空白的欄位；整體狀況（第 1 題）要由主席／管理代表自己判斷，系統不代為產生"><i class="fa fa-magic"></i> 依本次內容整理草稿</button></p>
            <div id="mrSumBox"></div>
        </div>

        <div class="mt-sec" id="edSecKpi">
            <div class="mt-sec-title">出貨目標達成率（產銷會議可插入本月數據佐證，非必要可略過）</div>
            <div id="kpiBox"></div>
        </div>

        <div class="mt-sec" id="edSecAttach">
            <div class="mt-sec-title">附件</div>
            <div id="edAttachList" style="font-size:12px;"></div>
            <div style="margin-top:5px;display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
                <input type="file" id="edAttachFile" style="font-size:12px;">
                <input type="text" id="edAttachType" maxlength="100" placeholder="附件類型／說明(自由輸入，選填)" style="width:220px;">
                <button type="button" class="b-att" onclick="edUploadAttach()"><i class="fa fa-upload"></i> 上傳</button>
                <button type="button" class="b-att" id="btnMrAttach" style="display:none;" onclick="mrAttachImport()" title="把相關表單的資料（關鍵績效指標 2-GM-04-01、客戶滿意度、供應商定期評核表、稽核報告表、異常矯正處理單、品質異常處理單、風險與機會因應措施管制表…）各自轉成 PDF，標題與右下角編號依會議日期回推該表單當時版次，自動成為這場會議的附件；重複按會取代上一次系統產生的附件，人工上傳的不動"><i class="fa fa-file-pdf-o"></i> 匯入管審附件資料（自動轉 PDF）</button>
                <span style="font-size:11px;color:#8a6d45;">單檔上限 20MB</span>
            </div>
        </div>
    </div>
    <div class="m-foot">
        <div id="edNoticeHint" style="display:none;text-align:left;font-size:11.5px;color:#8a6d45;line-height:1.6;margin-bottom:6px;">
            開會<b>前</b>發的通知單：這裡只要填<b>會議基本資料與出席人員</b>（宣布事項、上級指示要項、會議要項等開完會才有的內容先不用填）。
            按下右邊按鈕會建立這場會議並直接開啟<b>通知單</b>填寫畫面；開完會之後，再從通知單或清單的「編輯」把會議記錄內容補上即可，<b>不必重打一次基本資料</b>。
        </div>
        <div id="edFootHint" style="text-align:left;font-size:11.5px;color:#8a6d45;line-height:1.6;margin-bottom:6px;">
            <b style="color:#8A5A2B;">存草稿</b>＝可隨時再修改；出席人員全部簽到且負責部門/指定人員全部確認回簽後，右下角按鈕才會變成<b style="color:#8A5A2B;">送出</b>並鎖定內容通知主席確認簽章（之後需退回才能再改）；負責人尚未確認完成前，按鈕是<b style="color:#8A5A2B;">存檔並通知</b>，只發通知不會送交主席。
        </div>
        <div id="edSaveState" style="text-align:left;font-size:12px;margin-bottom:6px;min-height:18px;color:#8a6d45;"></div>
        <button class="b-cancel" onclick="edClose()">取消</button>
        <button class="b-ok" id="btnEdSaveDraft" style="background:#fff;color:#8A5A2B;" onclick="saveDraft(false)">存草稿</button>
        <button class="b-ok" id="btnEdSubmit" onclick="saveDraft(true)"><i class="fa fa-paper-plane"></i> 存檔並送出</button>
    </div>
</div></div>

<!-- 檢視/簽核/列印 modal -->
<div class="mt-mask" id="viewMask"><div class="mt-modal wide">
    <div class="m-head"><span id="viewTitle">會議紀錄</span><span class="m-close" onclick="closeMask('viewMask')">✕</span></div>
    <div class="m-body view-box" id="viewBody"></div>
    <div class="m-foot">
        <button class="b-cancel" id="btnPrintBlank" onclick="printBlankSignSheet()"><i class="fa fa-file-o"></i> 列印空白簽到表</button>
        <button class="b-cancel" id="btnPrintSignedSheet" style="display:none;" onclick="printSignedSignSheet()"><i class="fa fa-file-text-o"></i> 列印簽到表</button>
        <button class="b-cancel" id="btnPrintRecord" onclick="printMeetingRecord()"><i class="fa fa-print"></i> 列印會議紀錄(預覽用)</button>
        <button class="b-cancel" id="btnPrintKpi" style="display:none;" onclick="printKpiOnly()"><i class="fa fa-line-chart"></i> 列印出貨目標達成率</button>
        <button class="b-ok" onclick="closeMask('viewMask')">關閉</button>
    </div>
</div></div>

<!-- 更換記錄人員（超級管理員限定，2026-09-18 使用者明確要求：補舊資料用，已完成核准的也要能改） -->
<div class="mt-mask" id="recMask"><div class="mt-modal">
    <div class="m-head"><span>更換記錄人員</span><span class="m-close" onclick="closeMask('recMask')">✕</span></div>
    <div class="m-body">
        <div id="recHint" style="font-size:12px;color:#5b3a1e;margin-bottom:8px;"></div>
        <label>記錄人員</label>
        <select id="recPick" data-eg-filter="輸入姓名／部門／職稱篩選…" style="width:100%;"></select>
        <label style="margin-top:8px;display:block;">超級管理員密碼</label>
        <input type="password" id="recPw" autocomplete="new-password" style="width:100%;">
        <div style="font-size:11.5px;margin-top:8px;color:#8a6d45;">人員清單依<b>會議日期當時</b>的在職狀態與職稱列出（當時在職、現已離職者也列得出來，補舊資料才挑得到人）。更換後會議紀錄列印版的「製表」圖章會跟著換成新的記錄人員。</div>
    </div>
    <div class="m-foot">
        <button class="b-cancel" onclick="closeMask('recMask')">取消</button>
        <button class="b-ok" onclick="saveRecorder()"><i class="fa fa-check"></i> 確定更換</button>
    </div>
</div></div>

<!-- 會議範本管理（管理審查等制式會議：預設主題／要項／負責單位／通知單內容，2026-10-15） -->
<div class="mt-mask" id="tplMask"><div class="mt-modal" style="max-width:980px;">
    <div class="m-head"><span id="tplMgrTitle">會議範本管理</span><span class="m-close" onclick="closeMask('tplMask')">✕</span></div>
    <div class="m-body">
        <div id="tplListBox">
            <table class="att-tbl"><thead><tr><th>範本名稱</th><th>會議主題</th><th style="width:70px;">項目數</th><th style="width:120px;"></th></tr></thead>
            <tbody id="tplListBody"></tbody></table>
            <div style="margin-top:8px;"><button type="button" class="b-att" onclick="tplEdit(0)"><i class="fa fa-plus"></i> 新增範本</button></div>
        </div>
        <div id="tplEditBox" style="display:none;">
            <div class="grid3">
                <div><label>範本名稱 *</label><input type="text" id="tpName" maxlength="100" placeholder="例：管理審查會議"></div>
                <div style="grid-column:span 2;"><label>帶入的會議主題 *</label><input type="text" id="tpSubject" maxlength="100"></div>
            </div>
            <div class="grid3">
                <div><label>地點</label><select id="tpLoc" class="plsel"></select></div>
                <div><label>開始時間</label><input type="text" id="tpStart" class="time-in" maxlength="5" data-eg-hint="24 小時制；可直接打 0900 / 900 / 9"></div>
                <div><label>結束時間</label><input type="text" id="tpEnd" class="time-in" maxlength="5" data-eg-hint="24 小時制；可直接打 1700 / 17"></div>
            </div>
            <label>會議通知單的「會議要項」制式文字</label>
            <textarea id="tpNotice" rows="3" maxlength="5000"></textarea>
            <label>會議通知單的應出席單位 <span id="tpUnitCnt" style="color:#8a6d45;font-weight:normal;"></span></label>
            <div id="tpUnitBox" style="display:flex;flex-wrap:wrap;gap:4px 12px;max-height:110px;overflow:auto;border:1px solid #EADFC8;padding:6px;border-radius:4px;"></div>
            <div id="tpSyncBox"></div>
            <label style="margin-top:12px;">範本項目（套用後長成會議記錄裡的項目）</label>
            <div style="font-size:11.5px;color:#8a6d45;margin-bottom:4px;">
                內容裡寫 <b>【待填：提示文字】</b> 代表「需要記錄人填入的內容」，沒填完就不能送出；
                每個項目可多選<b>對應的 AS 表單</b>：有 <b>★</b> 的表單已登記系統資料，套用當下依<b>會議日期</b>自動算出統計附在內容後面（仍可修改）；
                也可另外指定「系統資料」（KPI 可只帶指定的幾項指標）。1～2 月召開的會議，統計的是上一個完整年度。
                有「條文編號」的項目對應 AS 文件線上版，線上版更動時這裡會提醒、可一鍵更新。</div>
            <div id="tpItemBox"></div>
            <div style="margin-top:6px;">
                <button type="button" class="b-att" onclick="tplItemAdd('directive')">＋上級指示要項</button>
                <button type="button" class="b-att" onclick="tplItemAdd('general')">＋會議要項</button>
                <button type="button" class="b-att" onclick="tplItemAdd('announce')">＋宣布事項</button>
            </div>
        </div>
    </div>
    <div class="m-foot">
        <button class="b-cancel" id="tplBackBtn" style="display:none;" onclick="tplBack()">← 回範本清單</button>
        <button class="b-ok" id="tplSaveBtn" style="display:none;" onclick="tplSave()"><i class="fa fa-check"></i> 儲存範本</button>
        <button class="b-ok" id="tplCloseBtn" onclick="closeMask('tplMask')">關閉</button>
    </div>
</div></div>

<!-- 共用地點選單管理（與訪談記錄共用；使用中的地點不可改名／刪除） -->
<div class="mt-mask" id="placeMask"><div class="mt-modal">
    <div class="m-head"><span>地點選單管理</span><span class="m-close" onclick="closeMask('placeMask')">✕</span></div>
    <div class="m-body">
        <div style="font-size:12px;color:#8a6d45;line-height:1.7;margin-bottom:8px;">會議紀錄與訪談記錄共用同一份地點。已被單據使用的地點不可改名或刪除，只能取消勾選（停用＝不再出現在新單）。</div>
        <div id="placeMgrBox"></div>
        <button type="button" class="b-att" id="btnPlaceAdd"><i class="fa fa-plus"></i> 新增地點</button>
    </div>
    <div class="m-foot"><button class="b-ok" id="btnPlaceOk">儲存</button><button onclick="closeMask('placeMask')">取消</button></div>
</div></div>

<!-- 常用設定管理（主題綁地點綁時間，管理員維護，套用後仍可自行修改） -->
<div class="mt-mask" id="presetMask"><div class="mt-modal">
    <div class="m-head"><span>常用設定管理</span><span class="m-close" onclick="closeMask('presetMask')">✕</span></div>
    <div class="m-body">
        <div class="att-list-wrap" style="max-height:220px;">
            <table class="att-tbl"><thead><tr><th>主題</th><th>地點</th><th style="width:100px;">時間</th><th style="width:26px;"></th></tr></thead>
            <tbody id="presetBody"></tbody></table>
        </div>
        <div style="display:flex;gap:5px;flex-wrap:wrap;margin-top:8px;">
            <input type="text" id="pstSubject" placeholder="主題" style="flex:1 1 120px;">
            <select id="pstLoc" class="plsel" style="flex:1 1 100px;"></select>
            <input type="text" id="pstStart" class="time-in" maxlength="5" placeholder="開始" style="width:66px;"
                   data-eg-hint="開始時間，24 小時制；可直接打 0900 / 900 / 9，離開欄位自動轉成 09:00">
            <input type="text" id="pstEnd" class="time-in" maxlength="5" placeholder="結束" style="width:66px;"
                   data-eg-hint="結束時間，24 小時制；可直接打 1700 / 17，離開欄位自動轉成 17:00">
            <button type="button" class="b-att" onclick="presetAdd()"><i class="fa fa-plus"></i> 新增</button>
        </div>
    </div>
    <div class="m-foot"><button class="b-ok" onclick="closeMask('presetMask')">關閉</button></div>
</div></div>

<!-- 模組設定（管理員）：角色設定／附件與AS文件綁定，兩個分頁在同一顆按鈕內 -->
<div class="mt-mask" id="mtSetMask"><div class="mt-modal wide">
    <div class="m-head"><span>模組設定</span><span class="m-close" onclick="closeMask('mtSetMask')">✕</span></div>
    <div class="m-body">
        <div class="va-tabs" style="display:flex;gap:4px;margin-bottom:10px;border-bottom:2px solid #E8D5B5;">
            <button type="button" class="set-tab active" data-tab="role" onclick="setTabSwitch('role')">角色設定</button>
            <button type="button" class="set-tab" data-tab="attach" onclick="setTabSwitch('attach')">附件與簽到表AS文件綁定</button>
            <button type="button" class="set-tab" data-tab="notice" onclick="setTabSwitch('notice')">會議通知單</button>
        </div>
        <div id="setPaneRole">
            <p style="font-size:12px;color:#8a6d45;margin:0 0 8px;">左邊選或新增角色 → 右邊改名稱、勾這個角色能看到什麼／能做什麼。權限由上而下包含：勾了「會議記錄管理員」自動含登錄與檢閱。「誰擁有這個角色」在<a href="../user/user_permissions.php" target="_blank">人員權限設定頁</a>設定，這裡只定義角色內容。</p>
            <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-start;">
                <div style="border:1px solid #E8D5B5;border-radius:6px;background:#fff;flex:0 0 190px;">
                    <div style="background:#F7E0BD;color:#5b3a1e;font-size:12px;font-weight:bold;padding:5px 10px;border-radius:6px 6px 0 0;display:flex;justify-content:space-between;align-items:center;">角色
                        <button type="button" class="b-att" id="btnRoleAdd" style="padding:1px 8px;">＋ 新增</button></div>
                    <div id="roleList" style="max-height:280px;overflow-y:auto;"></div>
                </div>
                <div style="border:1px solid #E8D5B5;border-radius:6px;background:#fff;flex:1;min-width:260px;">
                    <div style="background:#F7E0BD;color:#5b3a1e;font-size:12px;font-weight:bold;padding:5px 10px;border-radius:6px 6px 0 0;">角色內容</div>
                    <div id="roleEdit" style="display:none;padding:10px;">
                        <label>角色名稱</label>
                        <div style="display:flex;gap:6px;">
                            <input type="text" id="roleName" style="flex:1;">
                            <button type="button" class="b-att" id="btnRoleRename">改名</button>
                            <button type="button" class="b-att" style="color:#DD5138;" id="btnRoleDel">刪除</button>
                        </div>
                        <div style="font-size:12px;font-weight:bold;color:#8A5A2B;margin:10px 0 4px;">可視內容（看得到什麼）</div>
                        <div id="featView"></div>
                        <div style="font-size:12px;font-weight:bold;color:#8A5A2B;margin:10px 0 4px;">可操作（能做什麼）</div>
                        <div id="featOp"></div>
                        <button type="button" class="b-att" id="btnRoleFeatSave" style="margin-top:10px;background:#F0A24B;color:#fff;"><i class="fa fa-save"></i> 儲存功能</button>
                    </div>
                    <div id="roleEditHint" style="padding:24px;text-align:center;color:#8a6d45;">請在左側選一個角色，或按「＋ 新增」</div>
                </div>
            </div>
        </div>
        <div id="setPaneAttach" style="display:none;">
            <div style="border:1px solid #E8D5B5;border-radius:6px;background:#FFF7E8;padding:8px 10px;margin-bottom:14px;">
                <label style="display:flex;align-items:center;gap:6px;margin:0;cursor:pointer;">
                    <input type="checkbox" id="setAutoSubmit" data-eg-skip onchange="submitAutoSubmit()" style="margin:0;">
                    <span>回簽全部完成時，自動送出主席簽核</span>
                </label>
                <p class="text-muted" style="font-size:11.5px;margin:4px 0 0;">出席人員全部簽到、負責部門／指定人員全部回簽、且已指定主席——三個條件都到齊的那一刻，系統直接送交主席確認簽章，記錄人不必再手動按一次「送出」（簽核紀錄上的送出人仍記記錄人本人，跟手動送出完全一樣，並會發一則通知告知記錄人）。關掉＝維持原本要手動按送出。</p>
            </div>
            <div style="border:1px solid #E8D5B5;border-radius:6px;background:#FFF7E8;padding:8px 10px;margin-bottom:14px;">
                <label style="margin:0 0 2px;">挑選出席人員時，要提示哪些「當天行程」</label>
                <p class="text-muted" style="font-size:11.5px;margin:0 0 6px;">
                    勾選的來源會顯示在人員名稱右方（例：<b>陳俊宏（總經理）10:00~11:00 會議</b>），
                    並自動判定與會議的開始～結束時間有沒有重疊。<b>「請假」與會議時段重疊者一律不可勾選</b>，
                    其餘來源只提示、仍可加入名單。<br>
                    這是<b>全站共用</b>的設定，日後其他要挑人的頁面也會吃同一份。
                </p>
                <div id="schedSrcBox"></div>
                <button type="button" class="b-att" style="margin-top:6px;" onclick="submitSchedSrc()">儲存行程來源</button>
            </div>
            <label>附件儲存路徑（留空＝用全站預設根目錄＋「會議紀錄」子資料夾）</label>
            <input type="text" id="setNasDir" style="width:100%;" placeholder="\\excellentnas\...\會議紀錄">
            <button type="button" class="b-att" style="margin-top:6px;" onclick="submitNasDir()">儲存路徑</button>
            <div style="margin-top:16px;">
                <label>會議記錄 AS 文件編號綁定</label>
                <div style="display:flex;gap:6px;align-items:center;">
                    <span id="recordDocLabel" style="flex:1;padding:6px 8px;border:1px solid #D8BE93;border-radius:4px;background:#FFF7E8;">（尚未綁定）</span>
                    <button type="button" class="b-att" onclick="openRecordDocPicker()">選擇</button>
                </div>
            </div>
            <div style="margin-top:16px;">
                <label>簽到表 AS 文件編號綁定</label>
                <div style="display:flex;gap:6px;align-items:center;">
                    <span id="signsheetDocLabel" style="flex:1;padding:6px 8px;border:1px solid #D8BE93;border-radius:4px;background:#FFF7E8;">（尚未綁定）</span>
                    <button type="button" class="b-att" onclick="openSignsheetPicker()">選擇</button>
                </div>
            </div>
            <div style="margin-top:16px;">
                <label>出席人員／簽到、負責人／確認簽名 的簽名圖章樣式</label>
                <div style="display:flex;gap:6px;align-items:center;">
                    <select id="setStampTpl" style="flex:1;"><option value="0">（預設印章樣式）</option></select>
                    <button type="button" class="b-att" onclick="submitStampTpl()">儲存</button>
                </div>
                <p class="text-muted" style="font-size:11.5px;margin:4px 0 0;">逐列表格用的簽名章（建議用長方章，欄位窄）。套用哪個模板請到「圖章管理 → 線上圖章設計」建立/挑選；有上傳掃描實體章的人一律優先用掃描章，這裡只影響沒掃描章時自動產生的印章樣式。</p>
            </div>
            <div style="margin-top:16px;">
                <label>主席／總經理／製表 簽核欄的圖章樣式</label>
                <div style="display:flex;gap:6px;align-items:center;">
                    <select id="setApprovalStampTpl" style="flex:1;"><option value="0">（預設印章樣式）</option></select>
                    <button type="button" class="b-att" onclick="submitApprovalStampTpl()">儲存</button>
                </div>
                <p class="text-muted" style="font-size:11.5px;margin:4px 0 0;">簽核欄空間大，建議用<b>圓形個人章</b>（站上其他模組的簽核欄也是用「本人簽章(圓)」）。<b>沒設定＝用系統預設回墨印，字級會跟模板不一樣</b>——這正是先前會議記錄的簽核章跟內部稽核對不起來的原因。</p>
            </div>
            <div style="margin-top:16px;">
                <label>出貨目標達成率 基礎設定（週目標金額／帳款起始日）</label>
                <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
                    <select id="kpiTgtYear" style="width:80px;"></select>
                    <select id="kpiTgtMonth" style="width:70px;"></select>
                    <span>週目標金額</span><input type="number" id="kpiTgtAmount" style="width:120px;" min="0">
                    <span>帳款起始日</span><input type="number" id="kpiTgtStartDay" style="width:60px;" min="1" max="28">
                    <button type="button" class="b-att" onclick="submitKpiTarget()">儲存</button>
                </div>
                <p class="text-muted" style="font-size:11.5px;margin:4px 0 0;">此設定與 KPI 設定頁（AS9100 關鍵績效指標）共用同一組設定，兩邊改其中一處即可，出貨目標達成率週報頁面(Shipping_Analysis_new.php)存廢不影響。</p>
            </div>
        </div>
        <!-- 會議通知單（2-GM-05-03）設定 -->
        <div id="setPaneNotice" style="display:none;">
            <div style="margin-bottom:16px;">
                <label>會議通知單 AS 文件編號綁定</label>
                <div style="display:flex;gap:6px;align-items:center;">
                    <span id="noticeDocLabel" style="flex:1;padding:6px 8px;border:1px solid #D8BE93;border-radius:4px;background:#FFF7E8;">（尚未綁定）</span>
                    <button type="button" class="b-att" onclick="openNoticeDocPicker()">選擇</button>
                </div>
                <p class="text-muted" style="font-size:11.5px;margin:4px 0 0;">綁定後，通知單列印版的表頭會用該文件的<b>表單名稱</b>、頁尾右下角印<b>文件編號</b>，版次一律依<b>會議日期</b>回推當時生效的那一版（ai-rules/16）。</p>
            </div>
            <div>
                <label>通知單上要列出哪些「應出席單位」</label>
                <p class="text-muted" style="font-size:11.5px;margin:0 0 6px;">
                    這裡決定<b>紙本上那一排勾選欄有哪幾格</b>；實際某一場會議要求哪些單位出席，是在通知單畫面逐張勾選。<br>
                    單位名稱與排列順序一律取自<b>部門主檔</b>（依主檔的排序值），改名或調整順序請到
                    <a href="../pages/department_job_title_settings.php" target="_blank">部門職稱設定</a>，這裡只決定「列不列出來」。
                    全部不勾＝列出主檔所有部門。
                </p>
                <div class="nt-units" id="setNoticeUnits" style="max-height:230px;"></div>
                <button type="button" class="b-att" style="margin-top:6px;" onclick="submitNoticeUnits()"><i class="fa fa-save"></i> 儲存應出席單位</button>
                <span id="setNoticeUnitsMsg" style="font-size:11.5px;color:#8a6d45;margin-left:8px;"></span>
            </div>
        </div>
    </div>
    <div class="m-foot"><button class="b-ok" onclick="closeMask('mtSetMask')">關閉</button></div>
</div></div>

<!-- 出席人員群組（仿通知功能：公開/私人自訂群組，重用共用 co_editor_preset） -->
<div class="mt-mask" id="groupSaveMask"><div class="mt-modal" style="max-width:380px;">
    <div class="m-head"><span>另存為群組</span><span class="m-close" onclick="closeMask('groupSaveMask')">✕</span></div>
    <div class="m-body">
        <label>群組名稱</label><input type="text" id="grpName" maxlength="50">
        <label style="margin-top:10px;"><input type="checkbox" id="grpPublic" style="width:auto;margin-right:5px;"> 公開（所有人可選用；不勾＝僅自己看得到）</label>
    </div>
    <div class="m-foot"><button class="b-cancel" onclick="closeMask('groupSaveMask')">取消</button>
        <button class="b-ok" onclick="groupSaveConfirm()">儲存</button></div>
</div></div>

<!-- 回簽中調整負責人（2026-09-01 使用者明確要求）：只動一個項目的負責部門／指定人員，不解除整張記錄的鎖定 -->
<div class="mt-mask" id="ownerAdjMask"><div class="mt-modal" style="max-width:520px;">
    <div class="m-head"><span>調整負責人（回簽中）</span><span class="m-close" onclick="closeMask('ownerAdjMask')">✕</span></div>
    <div class="m-body">
        <div id="oadjItem" style="font-size:12px;color:#5b3a1e;background:#FBF0DD;border:1px solid #E7D2AE;border-radius:4px;padding:6px 8px;margin-bottom:10px;"></div>
        <div id="oadjBody"></div>
        <div style="font-size:11.5px;color:#8a6d45;margin-top:10px;line-height:1.7;">
            ・<b>已回簽的不可移除</b>（移除了他的確認簽名會跟著失效）；要改請先按「撤回」解除鎖定。<br>
            ・新加入的人會併進<b>這一項原本那則通知</b>的收件人並收到推播，不會另發第二則、也不會重複打擾已收到的人。<br>
            ・移除後若剩下的負責人都已回簽，這一項就算完成；整張都完成時會自動送交主席簽章。<br>
            ・<b>不可切換「負責部門↔指定人員」</b>，那等於整項重新定義，請走撤回改草稿。
        </div>
    </div>
    <div class="m-foot"><button class="b-cancel" onclick="closeMask('ownerAdjMask')">取消</button>
        <button class="b-ok" onclick="ownerAdjustSave()">儲存並通知</button></div>
</div></div>

<!-- 負責部門／指定人員挑選（2026-09-02 使用者回報選單很糟糕）：先選部門再選人，放在最後面才能疊在其他跳窗之上 -->
<div class="mt-mask pick-mask" id="pickMask"><div class="mt-modal" style="max-width:600px;">
    <div class="m-head"><span id="pickTitle">選擇人員</span><span class="m-close" onclick="closeMask('pickMask')">✕</span></div>
    <div class="m-body">
        <label style="margin-top:0;">已選擇</label>
        <div class="pick-sel" id="pickSel"></div>
        <div id="pickDeptRow">
            <label>先選部門<span style="font-weight:normal;color:#8a6d45;font-size:11.5px;">（含子部門；兼任該部門的人也會列出）</span></label>
            <select id="pickDept" data-eg-filter="輸入部門名稱篩選…"></select>
        </div>
        <div id="pickAttRow" style="margin:6px 0;display:none;">
            <button type="button" class="own-btn" onclick="pickAddAttendees(false)"><i class="fa fa-users"></i> 一次選取本次全部與會人員</button>
            <button type="button" class="own-btn" onclick="pickAddAttendees(true)">只選屬於目前部門篩選的與會人員</button>
            <button type="button" class="own-btn" onclick="pickClearAll()">清除全部</button>
            <span style="font-size:11.5px;color:#8a6d45;">選完仍可在下方逐一取消勾選</span>
        </div>
        <label>關鍵字（姓名／部門／職稱）</label>
        <input type="text" id="pickKw" placeholder="不確定在哪個部門時直接打姓名…" autocomplete="off">
        <div class="pick-list" id="pickList"></div>
        <div class="pick-count" id="pickCount"></div>
    </div>
    <div class="m-foot"><button class="b-cancel" onclick="closeMask('pickMask')">取消</button>
        <button class="b-ok" onclick="pickConfirm()">確定</button></div>
</div></div>

<!-- 會議通知單（2-GM-05-03，2026-09-29 使用者交辦）：與會議記錄同一筆資料，表頭共用故此處唯讀，
     只填「會議要項」與「應出席單位」；簽章一格主席確認、一格製表（＝記錄人）。 -->
<div class="mt-mask" id="noticeMask"><div class="mt-modal wide">
    <div class="m-head"><span id="ntTitle">會議通知單</span><span class="m-close" onclick="closeMask('noticeMask')">✕</span></div>
    <div class="m-body">
        <div class="nt-ro" id="ntHeadBox"></div>
        <div class="mt-sec">
            <div class="mt-sec-title">通知日期 *</div>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                <input type="date" id="ntDate" max="9999-12-31" style="width:170px;" onchange="ntDateCheck()">
                <button type="button" class="b-att wt" onclick="ntDateUseSuggest()" title="自動挑一個符合規定的日期"><i class="fa fa-magic"></i> 自動帶入可用日期</button>
                <span id="ntDateOk" style="font-size:12px;color:#4E8A5A;"></span>
            </div>
            <div class="errmsg" id="errNtDate"></div>
            <div style="font-size:11.5px;color:#8a6d45;margin-top:4px;line-height:1.7;">
                這一天就是紙本上的發文日，<b>主席確認與製表兩格圖章都印它</b>。必須<b>早於會議日期</b>、是<b>工作日</b>，
                且<b>主席與製表人當天都要有上班</b>（整天請假、整天公出、當天不在職者都不行）。補以前的紙本時請直接選當時那一天。
            </div>
        </div>
        <div class="mt-sec">
            <div class="mt-sec-title">會議要項</div>
            <textarea id="ntItems" rows="4" maxlength="5000"
                data-eg-hint="開會前要請大家準備什麼、先讀哪一份程序書。可分行，一行一件；紙本上就是這一格多行文字"></textarea>
        </div>
        <div class="mt-sec">
            <div class="mt-sec-title">應出席單位 * <small id="ntUnitCount" style="color:#8a6d45;font-weight:normal;"></small></div>
            <div class="nt-units" id="ntUnitBox"></div>
            <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-top:5px;">
                <button type="button" class="b-att" onclick="ntUnitsFromAttendees()" title="依目前出席人員名單所屬的部門自動勾選"><i class="fa fa-magic"></i> 依出席人員自動勾選</button>
                <button type="button" class="b-att wt" onclick="ntUnitsSet(true)">全選</button>
                <button type="button" class="b-att wt" onclick="ntUnitsSet(false)">全部取消</button>
                <span style="font-size:11px;color:#8a6d45;">要增減這裡列出的單位，請到「模組設定 → 會議通知單」調整。</span>
            </div>
            <div class="errmsg" id="errNtUnits"></div>
        </div>
        <div class="mt-sec" id="ntSignBox"></div>
    </div>
    <div class="m-foot">
        <div id="ntFootHint" style="text-align:left;font-size:11.5px;color:#8a6d45;line-height:1.6;margin-bottom:6px;"></div>
        <button class="b-cancel" onclick="closeMask('noticeMask')">關閉</button>
        <button class="b-cancel" id="btnNtToRecord" style="display:none;" onclick="noticeToRecord()"><i class="fa fa-file-text-o"></i> 建立會議紀錄</button>
        <button class="b-cancel" id="btnNtPrint" style="display:none;" onclick="printNotice()"><i class="fa fa-print"></i> 列印通知單</button>
        <button class="b-ok" id="btnNtSave" style="display:none;background:#fff;color:#8A5A2B;" onclick="noticeSave(false)">存草稿</button>
        <button class="b-ok" id="btnNtSubmit" style="display:none;" onclick="noticeSave(true)"><i class="fa fa-paper-plane"></i> 存檔並送出</button>
    </div>
</div></div>

<!-- 使用說明 modal（鐵律7） -->
<div class="mt-mask" id="helpUseMask"><div class="mt-modal wide">
    <div class="m-head"><span>使用說明 — 會議紀錄管理</span><span class="m-close" onclick="closeMask('helpUseMask')">✕</span></div>
    <div class="m-body help-doc" style="font-size:13px;color:#5b3a1e;line-height:1.8;display:flex;gap:16px;align-items:flex-start;">
    <div id="helpRoleBox" style="flex:0 0 170px;position:sticky;top:0;background:#FFF3D1;border:1px solid #E8C98A;border-radius:6px;padding:10px 12px;line-height:1.6;">
        <b style="color:#8A5A2B;">您目前的角色</b>
        <div id="helpRoleList" style="margin-top:6px;">載入中…</div>
        <div style="margin-top:8px;font-size:12px;color:#8A5A2B;">可看到的會議：<span id="helpRoleScope"></span></div>
    </div>
    <div style="flex:1;min-width:0;">
        <h4 style="margin-top:0;">功能說明</h4>
        會議記錄（2-GM-05-01）線上化：建立會議基本資料與出席名單、現場密碼簽到、上級指示要項／會議要項雙表格、
        主席與總經理雙層簽核、產銷會議可自動插入本月出貨目標達成率佐證。<br>
        <b>會議通知單（2-GM-05-03）</b>：開會<b>前</b>發的通知單也在這一頁，與會議記錄<b>共用同一筆資料</b>（同一場會議＝清單上同一列），
        所以主題／日期／時間／地點／主席／記錄／出席人員只要輸入一次；通知單自己只要填「會議要項」與勾「應出席單位」，
        經主席確認簽章後系統自動把會議通知發給應出席人員。
        <h4>操作步驟</h4>
        <b>①新增</b>：填主題/日期/時間/地點（主題、地點可打字自由輸入，也可從曾用過的建議清單挑；有設定「常用設定」時可一鍵套用主題+地點+時間，套用後仍可自行修改）。<b>會議主題、會議日期、開始時間、結束時間、地點都是必填</b>——主題存草稿就要有，<b>日期／開始時間／結束時間／地點則是「送出前」必填</b>（草稿可以先空著慢慢補，按下送出時系統會逐欄標紅告訴你缺哪一欄；後端同樣會擋）。接著加入出席人員（依部門挑選，或套用已存的<b>公開/私人群組</b>——把常開會的一批人存成群組，下次直接套用，也可另存新群組），指定主席。日期時間存檔前後端都會檢查合理性（結束不可早於或等於開始）。「記錄」欄固定為目前登入者，不可修改。<br>
        　－<b>開始／結束時間欄位本身永遠是空的</b>（不再印灰色的 09:00、17:00 當提示，避免被誤會成「已經填好時間了」）；<b>點一下欄位才會浮出格式提示</b>。輸入採 24 小時制，可直接打 <b>0900</b>／<b>900</b>／<b>9</b>，離開欄位自動轉成 <b>09:00</b>；小時或分鐘不合理會當場紅字說明原因。<br>
        　－<b>人員名單依「會議日期當天」的狀態產生</b>：那天之後才入職、或那天之前就已離職的人一律不出現；那天還在職、之後才離職的人<b>仍會出現</b>（所以補打舊會議紀錄時選得到當時的人）。部門與職稱也是回推<b>當時</b>的（有登錄職務異動紀錄者），不是現在的。<br>
        　－<b>名字右方會顯示他當天的行程</b>（例：<b>陳俊宏（總經理）10:00~11:00 會議</b>），來源包含請假、公出單、教育訓練/外訓、已排定的其他會議；系統會自動比對會議的開始～結束時間，<b>有重疊會標紅並註明「（時間重疊）」</b>。<br>
        　－<b>只有「請假且與會議時段重疊」（含全天假）不可勾選</b>，會以灰字標示；公出／外訓／其他會議只是提示，仍可加入名單（現場常有人開完前一場再過來）。套用群組與從行事曆帶入時套用同一套規則，會直接告訴你誰沒被加入、誰的時間重疊。<br>
　－<b>職稱顯示</b>：<b>依部門挑選</b>加入的人，顯示<b>該部門</b>的職稱（那份名單本來就是在講那個部門）；<b>套用群組</b>與<b>從行事曆帶入</b>沒有部門情境，一律顯示該員的<b>主要職務</b>，跟行事曆上看到的職稱一致。名單存檔後職稱就固定下來，日後職務異動不會回頭改動已存的舊紀錄。<br>
        　－要顯示哪些行程來源，管理員可在<b>模組設定 → 附件與簽到表AS文件綁定</b>調整（此為全站共用設定）。<br>
        <b>②建立要項</b>：分「上級指示要項」與「會議要項」兩張表，每項可填應完成日期、負責部門（可多選）、備註。<br>
        <b>③現場簽到</b>：開啟「檢視」，出席人員名單旁各自輸入<b>本人密碼</b>簽到（共用一台裝置輪流簽，用選人不用密碼反查身分，不會有密碼重複無法辨識的問題）。<br>
        <b>刪除</b>：清單上的「刪除」會連同出席簽到、項目確認簽名與附件一併刪除且<b>無法復原</b>，因此需要<b>手動輸入大寫 Y</b> 才會執行。<br>
        <b>④存草稿或送出</b>：草稿只有記錄人自己看得到，可隨時修改。<b>出席人員全部簽到、且負責部門/指定人員也全部確認回簽後</b>才能真正<b>送簽核</b>，鎖定內容並通知主席確認簽章 → 主席簽章後自動通知總經理確認簽章（總經理可逐筆或整體回覆意見）→ 完成。
        負責人尚未全部確認回簽時，按鈕會改標<b>「存檔並通知」</b>：只發通知請對方回覆確認，<b>不會</b>送交主席簽核；全部確認完成後按鈕才會變回「送簽核」。任一階段可退回，退回後記錄人可修改並重新送出。<br>
        <b>自動送簽核</b>：預設開啟——<b>出席全部簽到＋負責部門/指定人員全部回簽＋已指定主席</b>三個條件到齊的那一刻（不論最後補齊的是哪一項、由誰完成），系統會<b>直接送交主席簽核</b>，記錄人不必再手動按一次；簽核紀錄上的送出人仍記<b>記錄人本人</b>，跟手動送出完全相同，並會發一則通知告知記錄人已自動送出。若想改回手動，管理員可到「模組設定 → 附件與簽到表AS文件綁定」把這個勾選拿掉。<br>
        按下「存檔並通知」後，狀態會變成<b>「回簽中」</b>，內容<b>鎖定不可編輯</b>（避免對方回覆的是已經被改掉的舊內容）；待負責人全部回覆確認後自動解鎖可送簽核，或記錄人可按「撤回」提前解除鎖定改回可編輯草稿（已完成的簽到/確認簽名不會被清除；之後若真的改了某項目的內容或負責部門/指定人員，只有<b>該項目</b>的舊確認會被清空要求重新確認，其餘項目不受影響）。<br>
        　－<b>回簽中要增減負責人不必整張撤回</b>：檢視畫面每個項目的「負責人/部門」欄下方有<b>「調整負責人」</b>（記錄人本人或管理員），可單獨增減<b>這一項</b>尚未回簽的負責部門／指定人員，其餘內容與其他項目完全不動。<b>已經回簽的對象不可移除</b>（移除了他的確認簽名會跟著失效），<b>也不可切換「負責部門↔指定人員」模式</b>（那等於整項重新定義，請走撤回）。新加入的人會併進<b>這一項原本那則通知</b>的收件人並收到推播（不另發第二則、不重複打擾已收到的人），被移除且尚未回覆的人手上那則通知會同時失效；移除後若剩下的都已回簽，該項目即算完成，整張都完成時會自動送交主席簽章。<br>
        <b>⑤負責人/部門項目確認</b>：要項的「負責人/部門」欄可點連結<b>切換兩種模式（二擇一，切換會清空另一種的選擇）</b>：<br>
        　－<b>選部門</b>（可多選）：<b>每個負責部門各要一位代表簽名</b>，系統依序自動算出誰要簽（現場只有算出的那位本人能輸入密碼簽這格）：①該部門本次以<b>主要角色</b>出席的主管優先（有設職級的職稱，如經理/副理/課長/組長等）②該部門沒有主要角色主管出席，才由<b>兼任</b>該部門主管的出席者代簽 ③連兼任主管都沒有，才由該部門出席人員中職稱排序最高者代簽（②③兩種情況章旁都標示「(代)」，不特別區分是否兼任）。<br>
        　－<b>指定人員</b>（可多選）：直接指名的人只要本次有出席就是必簽者，不套用主管優先判定；沒指定到部門，不論那位人員屬於哪個部門都是他本人簽。<br>
        　－<b>怎麼挑</b>：儲存格內只顯示已選的人（按標籤上的 × 可直接移除），按<b>「選擇人員」</b>開挑選跳窗——<b>先選部門、再從該部門的人裡面挑</b>（部門<b>含子部門</b>，例如選「資材部」會一併列出生管組／採購組／倉管組的人；<b>兼任</b>該部門的人也會出現，並顯示他在<b>該部門</b>的職稱）。不確定在哪個部門時，把部門留在「全部部門」直接打姓名即可，關鍵字也吃部門與職稱。清單一列一人、<b>部門／職稱／姓名</b>分欄對齊，兼多個職務的人會標「＋另有 N 個職務」（滑鼠移上去看全部）。「選擇負責部門」是同一個跳窗。<br>
        　－<b>負責人／負責部門是必填</b>（宣布事項除外）：沒有指定的項目在畫面上會整列標紅，<b>存檔並通知／送簽核都會被擋下</b>並列出是哪幾項。理由很實際——沒有負責人就不會有人收到通知、也不會有人簽名，那一格在紙本上就是空白，事後沒有人知道這件事該找誰。單純要宣布、不需要任何人負責的內容，請改建在<b>「宣布事項」</b>表格（沒有應完成日期／負責人／確認簽名欄）。<br>
        兩種模式下，負責人（部門或指定人員）本次沒有人出席、或現場代表尚未來得及簽名時，「存檔並通知」都會改發通知（該部門本次所有出席人員＋部門主管，或指定人員本人）請對方回覆確認，回覆內容會顯示在項目下方。<b>完成的條件兩種模式不一樣</b>：<b>選部門</b>＝<b>該部門任一人</b>回覆即完成該部門那一格；<b>指定人員</b>＝<b>每一位被指名的人都要各自回簽</b>（一人一格簽名，不是任一人回覆就好），回覆內容可自行決定寫不寫，直接按通知上的<b>「僅回簽（不留言）」</b>也算完成。整項全部到齊後那則通知才會自動關閉，其他人之後開啟只會看到唯讀狀態。<br>
        　－<b>為什麼只有某些人有「密碼回簽」欄</b>：現場輸入密碼簽名只開放給<b>本次有出席</b>的人（沒出席的人不在現場，不可能當場輸入自己的密碼）；沒出席的負責人一律走通知回簽，畫面上會標明「本次未出席，已發通知請本人在系統內回簽」。兩種方式完成的效力完全相同。<br>
        　－<b>確認簽名一多時怎麼顯示</b>：畫面上每一項<b>預設只顯示前 3 顆簽名章</b>，其餘收起來按「還有 N 位，展開」才出現（尚未回簽、還要輸入密碼的欄位一律不收，以免找不到地方簽）。<b>列印</b>時該欄放得下 1 顆章，超過就改印<b>「已確認 N 位（詳見附表）」</b>，全部簽名章移到最後面的<b>「確認簽名附表」</b>逐項列出——原本超出的章會被<b>安靜裁掉、紙上完全看不出少了人</b>，這在管制文件上不可接受，故一律改走附表。只有 1 位確認的項目維持直接蓋在表內，不會多印附表那一頁。<br>
        <b>⑥會議通知單（2-GM-05-03，開會前發的那一張）</b><br>
        　－<b>正常順序是「先通知單、後會議記錄」</b>，所以工具列第一顆就是<b>「新增會議通知單」</b>：按下去只要填<b>會議基本資料與出席人員</b>（宣布事項／上級指示要項／會議要項那幾段會先收起來，那是開完會才有的），存檔後直接進通知單填寫畫面。開完會之後，在通知單上按<b>「建立會議紀錄」</b>（或清單的「編輯」）就能接著補記錄內容，<b>基本資料完全不必重打</b>——因為通知單與會議記錄本來就是同一筆資料。已經有一場會議了，也可以從清單「會議通知單」欄按<b>「建立」</b>補一張通知單（已建立則是「開啟」）。<br>
        　－<b>表頭是唯讀的</b>：主題／日期／時間／地點／主席／記錄／出席人員與會議記錄<b>是同一筆資料</b>，要改請回清單按「編輯」改（改完通知單跟著變，不必重做）。通知單這裡只填三塊：<b>通知日期</b>、<b>會議要項</b>（開會前請大家準備什麼、先讀哪一份程序書，可多行）與<b>應出席單位</b>（紙本上那一排勾選欄）。<br>
        　－<b>通知日期（發文日）＝本單的業務日期，主席確認與製表兩格圖章都印它</b>。系統會自動帶一個可用的日期，也可以自己選，選完當場檢查三件事：<b>①必須早於會議日期</b>（開會前才叫通知）<b>②必須是工作日</b>（走請假系統同一套假日／補班設定）<b>③主席與製表人（記錄）當天都要有上班</b>——<b>整天請假、整天公出在外、當天還沒到職或已離職</b>都不行，會直接紅字寫出是哪一位、為什麼。<b>半天假、下午才出去的人不擋</b>（那天他還是有到班）；外訓目前只當提示不擋。不合法的日期<b>存不進去</b>（後端會再擋一次），按「自動帶入可用日期」可讓系統往前找第一個符合的工作日。<b>補以前的紙本</b>時直接選當時那一天即可，系統一樣會用上面三條檢查。<br>
        　－<b>應出席單位</b>可按<b>「依出席人員自動勾選」</b>由目前出席名單的所屬部門（含兼任）自動帶；<b>刻意做成按一下才套用而不是自動連動</b>——有些單位是「要求它派人來」但名單還沒指定到人，自動重算會把手動勾的洗掉。要增減這裡列出哪些單位，管理員到<b>模組設定 → 會議通知單</b>調整（預設＝紙本上那幾個單位；單位名稱與排列順序一律取自部門主檔）。<br>
        　－<b>流程</b>：存草稿 →<b>存檔並送出</b>（通知主席確認簽章，此時<b>還不會</b>吵到其他人）→ 主席按<b>「確認簽章並發出通知」</b>→ <b>這一刻</b>系統才把會議通知發給出席名單上的每一位（站內通知＋推播，內容含日期時間地點主席記錄應出席單位與會議要項）。主席可<b>退回</b>（必填原因），記錄人改完重新送出，所以不會出現「兩個版本的通知都發出去過」。送出後若發現送早了／送錯了，記錄人可<b>撤回</b>改回草稿。<br>
        　－<b>已確認後</b>出席名單有增減、或有人反映沒收到，可按<b>「重新發送會議通知給出席人員」</b>；同一場會議只保留最新一則通知，鈴鐺上不會累積好幾則。<br>
        　－通知單的狀態（未建立／草稿／待主席確認／已確認／已退回）與會議記錄的狀態<b>各自獨立</b>——<b>「通知單已確認、會議記錄還是草稿」是正常的</b>（通知單開會前發、記錄開完會才填），不是資料錯誤。<br>
        <b>⑦插入出貨目標達成率</b>：草稿階段可按「插入本月數據」，系統會先確認出貨資料已更新至前一個工作天，未達標會提示還差幾天，不會插入不完整的數字；插入後的數字是<b>當下的快照</b>，之後不會再變動。已完成核准的會議記錄在「檢視」畫面也能再插入/更新：一般人插入後會<b>清空目前簽核紀錄改回草稿</b>，需重新送出取得主席／總經理簽章；<b>超級管理員</b>插入後<b>維持已核准狀態</b>，不需重新送審。
        <h4>重要行為</h4>
        ・草稿（未完成）除記錄人本人／管理員外，<b>出席人員／主席／總經理／項目負責部門或指定人員（需簽名的人）</b>也自動有唯讀權限可以檢視；一般「檢視全部」角色僅適用<b>已送出</b>的會議記錄，不含草稿。<br>
        ・<b>列印權限比檢視更嚴格</b>：不論是否看得到，只有<b>記錄人本人／管理員／已完成核准（狀態＝已完成）</b>的會議記錄才能列印，其餘人檢視他人尚未完成的會議記錄時看不到任何列印按鈕，避免印出還在簽核中、之後可能被退回或修改的內容。<br>
        ・列印的會議記錄／空白簽到表<b>不含電子簽章</b>，供現場紙本簽名或掃描存查；主席／總經理的簽核仍在系統內完成並自動蓋章存證；出席人員<b>全部完成電子簽到</b>後會多一顆「列印簽到表」按鈕，印出來的是已蓋章版；有插入出貨目標達成率時會多一顆「列印出貨目標達成率」按鈕。<b>每顆列印按鈕各自印一份文件</b>（不提供多份文件合併列印），確保各自的AS文件編號都能正確印在頁面右下角。<br>
        ・主席或總經理今日若有請假等行程，會自動由代理人處理（依「代理系統設定」解析，不必自己找人代簽）。<br>
        ・清單上方「狀態」按鈕可複選篩選（點選切換開關），每顆按鈕會顯示目前年度符合筆數。<br>
        ・出席簽到蓋章的日期一律顯示<b>會議日期</b>（不論實際點擊簽到當下是哪一天），實際簽到時間僅另外標示供稽核參考。<br>
        ・「存檔並通知」發出的回簽通知，<b>公告者一律記這份會議記錄的「記錄」人</b>（即使是管理員代為按下按鈕），收到的人才看得出這是誰的會議、要找誰問。<br>
        ・<b>宣布事項</b>在檢視畫面與列印版都會獨立列在最前面一張表（欄位只有序號／宣布事項／備註），不需要應完成日期、負責人與確認簽名。
        <h4>設定入口</h4>
        「常用設定」（主題旁的齒輪連結，僅管理員看得到）：維護主題+地點+時間的組合，供新增會議時一鍵套用（套用後仍可自行修改，不會鎖死）。<br>
        「模組設定 → <b>會議通知單</b>」（僅管理員）：①<b>AS 文件編號綁定</b>（2-GM-05-03；綁定後列印版表頭用該文件的表單名稱、右下角印文件編號，版次依<b>會議日期</b>回推當時生效的那一版）②<b>通知單上要列出哪些「應出席單位」</b>。
        <h4>管理審查會議的條文檢查（2-GM-05）</h4>
        ・會議主題含「管理審查」時，編輯畫面上方會出現「<b>管理審查條文檢查</b>」：列出 2-GM-05 管理審查<b>輸入（6.1.4）</b>與<b>輸出（6.1.5）</b>的每一條，條號與文字<b>即時取自 AS 文件線上版目前的內容</b>（程序書改版自動跟著變）。<br>
        ・每一條都有<b>解說</b>（要報告什麼、權責單位）與<b>系統查到的資料</b>（稽核不符合、客訴與退貨、KPI 達標、供應商績效、矯正單、組織處境分析表與風險表、措施追蹤逾期…），1～3 月開的管理審查看的是前一年度資料。<br>
        ・會議要項／討論紀錄裡出現該條的號碼或關鍵字就算<b>已列入</b>；沒列入的可按「<b>加入會議要項（帶入系統資料）</b>」，或按「已檢視，本次不需列入」並寫一句原因（隨會議存檔）。送出時若仍有沒列入的條文會提醒一次，可先存草稿補齊再送。<br>
        <h4>管理審查會議：範本輸入框與結果摘要</h4>
        ・套用「管理審查會議」範本後，每個要項裡的 <b>【待填：提示】</b> 會變成一個<b>獨立輸入框</b>（標題就是提示文字），直接在框內填寫；條文與系統資料以灰底顯示。要項內容仍組成完整文字，<b>列印與檢視和其他會議紀錄相同</b>。沒填的輸入框送出前仍會被擋下；要把整段當一般文字自由改寫，按該項下方的「改為整段文字自由編輯」。<br>
        ・範本的項目取自程序書 2-GM-05 線上版（輸入 6.1.4、輸出 6.1.5）；程序書改版時，範本管理會提醒並可一鍵同步。「6.1.4.8 前次管理審查決議事項」會自動列出前一場管理審查的決議（負責單位、應完成日、確認狀態）。<br>
        ・要項內的系統資料只留<b>重點摘要</b>（KPI 與不良率只列<b>未達標</b>的指標與月份）；完整明細按附件區的「<b>匯入管審附件資料（自動轉 PDF）</b>」：系統依已存檔的會議日期，把 KPI 逐月達成、客訴退貨、供應商評核、製造過程能力、不符合與異常統計、風險與機會、前次決議各產生一份 PDF 成為本會議附件（附件清單依<b>範本各項目掛的系統資料來源與 AS 表單</b>自動決定，沒有資料的不產生；範本新增項目或換掛表單，附件跟著變。<b>套用管審範本新建的會議，第一次存草稿後會自動匯入</b>；之後要更新按按鈕，重複按會取代上一次系統產生的，人工上傳的不動）。<br>
        ・會議主題含「管理審查」時，編輯畫面最下方多一個<b>管理審查結果摘要</b>，要回答 5 個問題（整體狀況、重要問題、管理階層決定、資源、後續追蹤），<b>送出前必填</b>（前後端都會檢查）。「依本次內容整理草稿」只整理已填的輸入與決議並帶入空白欄位，第 1 題整體判斷要由主席／管理代表自己填。列印時摘要另成一頁。<br>
        <h4>權限角色</h4>
        <b>可看到哪些會議記錄</b>：①<b>會議記錄登錄</b>＝只看得到<b>自己建立或與自己相關</b>（出席／主席／總經理／負責簽名）的會議記錄；②<b>產銷會議人員</b>（功能碼「檢視產銷會議」）＝<b>全部產銷會議</b>（主題含「產銷」、已送出者）＋自己建立或相關的其他會議；③<b>會議記錄檢索</b>（功能碼「檢索全部」）＝不限是否相關、可檢索全部已送出的會議記錄；④會議記錄管理員＝全部＋刪除、修改他人已送出記錄、維護常用設定；管理者全權。任何角色都<b>看不到他人尚未送出的草稿</b>（除非是自己建立或需要自己簽名）。新增/編輯/送出需「會議記錄登錄」。<br>
        ・<b>超級管理員（帳號e）專屬</b>：檢視畫面內出席簽到／項目確認簽名旁會多出「[改日期/補簽]」連結，可個別或用「一鍵補齊全部簽章日期」批次補齊漏簽/校正日期，尚未簽核的部分會視同已完成一併補簽；主席／總經理若該場會議從未送出過，也會自動送審＋自動核准（總經理階段會先確保主席已核准），不會卡在「查無紀錄無法補」。操作前需輸入超級管理員密碼，且會留下 page_change_log 紀錄可追溯。另在「主席／記錄」那一列的記錄人員右方有「[更換記錄人]」，補舊資料時可把記錄人員改成紙本上的那一位——<b>不限狀態，已完成核准的也改得動</b>（不必把整張退回重簽），人員清單依<b>會議日期當時</b>的在職狀態與職稱列出（當時在職、現已離職的人也挑得到），更換後列印版的「製表」圖章會跟著換。<br>
        ・<b>超級管理員自動簽章（會議通知單）</b>：通知單畫面下方有「超級管理員工具 — 自動簽章」，<b>不必等主席實際操作</b>就能把通知單簽成已確認，並可<b>指定通知日期</b>（補歷史紙本時跟紙上那一天對得起來；那裡填的就是通知日期，兩格章都印它，一樣要通過「早於會議日期／工作日／簽章者當天有上班」三條檢查）。蓋出來的仍是<b>主席本人的章</b>——紙本上那一格本來就是主席的章，改蓋超管的章會讓文件對不上紙本。是否同時發出會議通知可勾選：<b>會議日期還沒到</b>時預設會發，<b>日期已過</b>（研判是補歷史資料）預設<b>不</b>發，避免事後再吵人。需輸入超級管理員密碼，並留下 page_change_log 紀錄可追溯。<br>
        ・<b>列印紀錄</b>：本頁四種列印（會議記錄／空白簽到表／已簽署簽到表／出貨目標達成率）與<b>會議通知單</b>，按下列印都會留下列印時間、列印人、登入電腦與文件名稱，可在<a href="../admin/print_sign_log.php" target="_blank">列印與簽核紀錄</a>查詢（ai-rules/23）。<br>
        ・<b>AI 草稿（僅全站管理員）</b>：主題含「管理審查」或「內部稽核」的會議，在「會議要項」「上級指示要項」旁有「AI 草稿」鈕，由本機 Ollama 依系統實際資料（風險與機會管制表、措施追蹤逾期、內稽不符合單）寫要項草稿，<b>一行一項加在表格後面，負責部門仍要自己指定</b>，確認後再存檔。<br>
        ・<b>任何動作都會即時更新畫面</b>：補簽、更換記錄人、回簽確認等操作完成後，檢視視窗與背後的清單／狀態篩選筆數會一起重抓，所以「一次補齊全部簽章」之後清單上的狀態會直接變成<b>已完成</b>，不需要重新整理整頁。
    </div></div>
    <div class="m-foot"><button class="b-ok" onclick="closeMask('helpUseMask')">關閉</button></div>
</div></div>

<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/nprogress.js"></script>
<script src="../../resource/js/custom.min.js"></script>
<script src="../../resource/js/eg_ai_draft.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_ai_draft.js') ?>"></script>
<script src="../../resource/js/eg_input_rules.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_input_rules.js') ?>"></script>
<script src="../../resource/js/eg_stamp.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_stamp.js') ?>"></script>
<script src="../../resource/js/eg_stamp_tpl.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_stamp_tpl.js') ?>"></script>
<script src="../../resource/js/eg_asdoc_picker.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_asdoc_picker.js') ?>"></script>
<script src="../../resource/js/eg_print_log.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_print_log.js') ?>"></script>
<script>
$(document).ready(function(){
    var $am = $('#sidebar-menu .nav.side-menu > li.active');
    if ($am.length) { $am.removeClass('active').find('ul.child_menu').hide(); $am.find('li.current-page').removeClass('current-page'); }
    $('#sidebar-menu').css('visibility','visible');
});

var API = '../../src/store/Meeting_API.php';
var META = null, PERMS = null, DEPTS = [], ALL_PEOPLE = [];
var MEETINGS = [];
var STATUS_LABEL = {draft:'草稿', notifying:'回簽中', ready:'待送簽核', submitted:'待主席簽章', chair_done:'待總經理簽章', done:'已完成', rejected:'已退回'};
/* 會議通知單（2-GM-05-03）狀態。與上面那組**完全獨立**：通知單是開會前發的，會議記錄是開完會才填的，
   所以「通知單已確認、會議記錄還是草稿」是正常狀態不是資料錯誤。 */
var NOTICE_LABEL = {none:'未建立', draft:'草稿', submitted:'待主席確認', done:'已確認', rejected:'已退回'};
function esc(s){ return String(s==null?'':s).replace(/[&<>"']/g,function(c){
    return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
function fmtDate(d){ return d ? String(d).substr(0,10) : ''; }
/** 顯示用日期格式(ai-rules/20：西元年顯示一律YYYY.MM.DD)。fmtDate()本身維持Y-m-d不動，
 *  因為部分呼叫點把它的結果塞進<input type=date>(如#edDate)或prompt()預設值送回後端，改了會壞；
 *  純畫面顯示(列表/圖章)一律改呼叫這支。 */
function dispDate(d){ return fmtDate(d).replace(/-/g,'.'); }
function setErr($el, msgBoxId, msg){ $el.toggleClass('inv', !!msg); if (msgBoxId) $('#'+msgBoxId).text(msg||''); return !msg; }
function closeMask(id){ document.getElementById(id).style.display='none'; }
function openMask(id){ document.getElementById(id).style.display='block'; }
function deptById(id){ for (var i=0;i<DEPTS.length;i++) if (String(DEPTS[i].id)===String(id)) return DEPTS[i]; return null; }
function parseTime(v){
    var s = String(v==null?'':v).trim().replace(/[：]/g,':').replace(/\s+/g,'');
    if (s==='') return {ok:true, val:''};
    var hh, mm, m;
    if ((m = s.match(/^(\d{1,2}):(\d{1,2})$/))) { hh=+m[1]; mm=+m[2]; }
    else if ((m = s.match(/^(\d{1,2})$/)))      { hh=+m[1]; mm=0; }
    else if ((m = s.match(/^(\d)(\d{2})$/)))    { hh=+m[1]; mm=+m[2]; }
    else if ((m = s.match(/^(\d{2})(\d{2})$/))) { hh=+m[1]; mm=+m[2]; }
    else return {ok:false, msg:'時間格式應為 HH:MM'};
    if (hh>23) return {ok:false, msg:'小時 '+hh+' 不存在，須 0~23'};
    if (mm>59) return {ok:false, msg:'分鐘 '+mm+' 不存在，須 0~59'};
    return {ok:true, val:(hh<10?'0':'')+hh+':'+(mm<10?'0':'')+mm};
}
function edTimeValidate(){
    var ok = true, bs = parseTime($('#edStart').val()), be = parseTime($('#edEnd').val());
    ok = setErr($('#edStart'),'errEdStart', bs.ok?'':bs.msg) && ok;
    ok = setErr($('#edEnd'),'errEdEnd', be.ok?'':be.msg) && ok;
    if (ok && bs.val && be.val && be.val<=bs.val) {
        ok = setErr($('#edEnd'),'errEdEnd','結束時間不可早於或等於開始時間') && false;
    }
    return ok;
}
$('#edStart,#edEnd').on('change', function(){
    var p = parseTime($(this).val());
    if (p.ok) $(this).val(p.val);
    edTimeValidate();
});
/* 常用設定的時間欄也一樣離開欄位就正規化（原本只在按「新增」時才換算，
   欄位上仍停在使用者打的 900，看起來像沒吃到） */
$('#pstStart,#pstEnd').on('change', function(){
    var p = parseTime($(this).val());
    if (p.ok) $(this).val(p.val);
});

var PRESETS = [];
function loadMeta(cb){
    $.getJSON(API, {action:'meta'}, function(m){
        if (!m.ok){ alert(m.error||'載入失敗'); return; }
        META = m; PERMS = m.perms; DEPTS = m.departments||[]; PRESETS = m.presets||[];
        window.__ownCompany = m.company_name;
        var $y = $('#yearSel').empty();
        (m.years||[]).forEach(function(y){ $y.append('<option value="'+y+'">'+y+' 年</option>'); });
        $y.val(m.cur_year);
        var $ad = $('#attDept').empty().append('<option value="">選部門載入人員…</option>');
        DEPTS.forEach(function(d){ $ad.append('<option value="'+d.id+'">'+esc(d.name)+'</option>'); });
        if (m.perms.canEdit) $('#btnAdd,#btnAddNotice').show();
        if (m.perms.canAdmin) { $('#btnPresetMgr').show(); $('#btnTplMgr').show(); $('#btnMtSetting').show(); }
        loadTemplates();
        $('#mtHeaderDocNo').text(m.as_doc_record && m.as_doc_record.doc_no ? (m.as_doc_record.doc_no+' ') : '');
        // 通知單的編號也一律取自綁定（禁寫死，ai-rules/16）：改綁別份文件時標題會跟著變
        $('#mtHeaderNoticeDocNo').text(m.as_doc_notice && m.as_doc_notice.doc_no ? (m.as_doc_notice.doc_no+' ') : '');
        renderPresetUI();
        loadGroups();
        $.getJSON(API, {action:'people_all'}, function(r){ if (r.ok) ALL_PEOPLE = r.people||[]; });
        if (cb) cb();
    });
}
/* 常用設定：主題綁地點綁時間，套用後仍可自行修改；輸入框同時提供 datalist 建議（打字篩選＋手動輸入並存） */
/* ===== 共用地點選單（與訪談記錄共用 eg_place）===== */
var PLACE_SELS = '#edLoc,#tpLoc,#pstLoc';
function fillPlaces(){
    $(PLACE_SELS).each(function(){
        var cur = $(this).val() || '', h = '<option value="">（請選擇）</option>', has = false;
        (META.places||[]).forEach(function(p){ if (+p.is_active || p.name===cur) { h += '<option value="'+esc(p.name)+'">'+esc(p.name)+'</option>'; if (p.name===cur) has = true; } });
        if (cur && !has) h += '<option value="'+esc(cur)+'">'+esc(cur)+'</option>';
        h += '<option value="__new">＋新增地點…</option>';
        $(this).html(h).val(cur);
    });
    $('#btnPlaceMgr').toggle(!!(PERMS && PERMS.canAdmin));
}
function placeVal(sel, v){
    v = v || ''; var $s = $(sel);
    if (v && !$s.find('option').filter(function(){ return this.value===v; }).length) $s.find('option[value="__new"]').before('<option value="'+esc(v)+'">'+esc(v)+'</option>');
    $s.val(v);
}
$(document).on('change', PLACE_SELS, function(){
    var $s = $(this); if ($s.val() !== '__new') return;
    var n = $.trim(prompt('新地點名稱：') || '');
    if (!n) { $s.val(''); return; }
    $.post(API, {action:'place_add', name:n}, function(res){
        if (!res.ok) { alert(res.error||'新增失敗'); $s.val(''); return; }
        META.places = META.places || [];
        if (!META.places.some(function(p){ return p.name===res.name; })) META.places.push({name:res.name, is_active:1, used:0}); else META.places.forEach(function(p){ if (p.name===res.name) p.is_active=1; });
        fillPlaces(); placeVal($s, res.name);
    }, 'json');
});
var PLACES_EDIT = [];
function renderPlaceMgr(){
    var h = PLACES_EDIT.map(function(p,i){
        return '<div class="pm-row" data-i="'+i+'" style="display:grid;grid-template-columns:1fr 64px 44px;gap:6px;align-items:center;margin-bottom:5px;"><input type="text" class="pmName" maxlength="100" value="'+esc(p.name)+'"'+(+p.used?' readonly title="已有單據使用，不可修改名稱"':'')+'>'
            + '<label style="margin:0;"><input type="checkbox" class="pmAct" '+(+p.is_active?'checked':'')+'> 啟用</label>'
            + (+p.used ? '<span title="已有單據使用，不可刪除（可取消勾選＝停用）" style="font-size:12px;color:#8a6d45;">'+p.used+'筆</span>' : '<a href="javascript:void(0)" class="pmDel" style="color:#DD5138;">✕</a>') + '</div>';
    }).join('');
    $('#placeMgrBox').html(h || '<div style="font-size:12px;color:#8a6d45;">還沒有地點</div>');
}
function collectPlaceMgr(){
    var out = []; $('#placeMgrBox .pm-row').each(function(){ var i = +$(this).data('i'); out.push({place_id:(PLACES_EDIT[i]||{}).place_id||0, name:$.trim($(this).find('.pmName').val()), is_active:$(this).find('.pmAct').is(':checked')?1:0}); });
    return out;
}
function syncPlaceMgr(){ var c = collectPlaceMgr(); PLACES_EDIT = c.map(function(p,i){ return $.extend({}, PLACES_EDIT[i]||{}, p); }); }
$('#btnPlaceMgr').on('click', function(){ PLACES_EDIT = (META.places||[]).map(function(p){ return $.extend({}, p); }); renderPlaceMgr(); openMask('placeMask'); });
$('#btnPlaceAdd').on('click', function(){ syncPlaceMgr(); PLACES_EDIT.push({place_id:0,name:'',is_active:1,used:0}); renderPlaceMgr(); });
$(document).on('click', '.pmDel', function(){ var i = +$(this).closest('.pm-row').data('i'); syncPlaceMgr(); PLACES_EDIT.splice(i,1); renderPlaceMgr(); });
$('#btnPlaceOk').on('click', function(){
    $.post(API, {action:'place_save', places:JSON.stringify(collectPlaceMgr())}, function(res){
        if (!res.ok) { alert(res.error||'儲存失敗'); return; }
        META.places = res.places||[]; fillPlaces(); closeMask('placeMask');
    }, 'json');
});

function renderPresetUI(){
    var subj = {}, loc = {};
    PRESETS.forEach(function(p){ subj[p.subject]=1; if(p.location) loc[p.location]=1; });
    $('#edSubjectTags').html(Object.keys(subj).map(function(s){ return '<option value="'+esc(s)+'">'; }).join(''));
    fillPlaces();
    var h = '<option value="">套用常用設定…</option>';
    PRESETS.forEach(function(p){
        var tm = p.start_time ? (p.start_time+(p.end_time?'~'+p.end_time:'')) : '';
        h += '<option value="'+p.preset_id+'">'+esc(p.subject)+(p.location?'｜'+esc(p.location):'')+(tm?'｜'+esc(tm):'')+'</option>';
    });
    $('#edPreset').html(h);
}
$('#edPreset').on('change', function(){
    var p = PRESETS.find(function(x){ return String(x.preset_id)===$('#edPreset').val(); });
    if (!p) return;
    $('#edSubject').val(p.subject);
    if (p.location) placeVal('#edLoc', p.location);
    if (p.start_time) $('#edStart').val(p.start_time);
    if (p.end_time) $('#edEnd').val(p.end_time);
    edTimeValidate();
    $(this).val('');
});
$('#yearSel').on('change', function(){ loadList(); });
$('#btnAdd').on('click', function(){ openCreate(false); });
// 通知單優先的入口（使用者指定：實務上先發通知單、開完會才有會議記錄）
$('#btnAddNotice').on('click', function(){ openCreate(true); });
$('#btnPageHelp').on('click', function(){
    var rs = (META && META.my_roles) || [];
    $('#helpRoleList').html(rs.length ? rs.map(function(r){ return '<div>• '+esc(r)+'</div>'; }).join('') : '<div>（未指派本模組角色，僅能看自己建立或相關的會議記錄）</div>');
    var P = (PERMS||{});
    $('#helpRoleScope').text(P.canAdmin||P.canViewAll ? '全部（已送出）' : (P.canViewProd ? '全部產銷會議＋自己建立或相關的' : '自己建立或相關的'));
    openMask('helpUseMask');
});

function loadList(){
    NProgress.start();
    $.getJSON(API, {action:'list', year:$('#yearSel').val()}, function(res){
        NProgress.done();
        if (!res.ok){ alert(res.error||'載入失敗'); return; }
        MEETINGS = res.meetings||[];
        renderStatFilter(); renderList();
    });
}
/* 狀態篩選：按鈕點選可複選，每顆顯示目前年度符合筆數；未選任何顆＝顯示全部 */
var STAT_FILTER = new Set();
function renderStatFilter(){
    var counts = {};
    Object.keys(STATUS_LABEL).forEach(function(k){ counts[k] = 0; });
    MEETINGS.forEach(function(m){ counts[m.approval_status] = (counts[m.approval_status]||0) + 1; });
    var h = '';
    Object.keys(STATUS_LABEL).forEach(function(k){
        h += '<span class="sf-btn st-'+k+(STAT_FILTER.has(k)?' on':'')+'" data-v="'+k+'">'
           + STATUS_LABEL[k] + '<b>×' + counts[k] + '</b></span>';
    });
    $('#statFilter').html(h);
}
$(document).on('click', '#statFilter .sf-btn', function(){
    var v = $(this).data('v');
    if (STAT_FILTER.has(v)) STAT_FILTER.delete(v); else STAT_FILTER.add(v);
    MT_PAGE = 1; renderStatFilter(); renderList();
});
/* 分頁：預設每頁 10 筆，翻頁鈕在列表右上角 */
var MT_PAGE = 1, MT_PER = 10;
function renderPager(total){
    var pages = Math.max(1, Math.ceil(total / MT_PER));
    if (MT_PAGE > pages) MT_PAGE = pages;
    var h = '<span>共 '+total+' 筆</span><select id="mtPer" style="height:26px;border:1px solid #D8BE93;border-radius:4px;">'
          + [5,10,20,50].map(function(n){ return '<option value="'+n+'"'+(n===MT_PER?' selected':'')+'>每頁 '+n+' 筆</option>'; }).join('') + '</select>'
          + '<button type="button" class="b-att" data-pg="prev"'+(MT_PAGE<=1?' disabled':'')+'>‹ 上一頁</button>'
          + '<span>第 '+MT_PAGE+' / '+pages+' 頁</span>'
          + '<button type="button" class="b-att" data-pg="next"'+(MT_PAGE>=pages?' disabled':'')+'>下一頁 ›</button>';
    $('#mtPager').html(h);
}
$(document).on('click', '#mtPager [data-pg]', function(){
    MT_PAGE += ($(this).data('pg')==='next' ? 1 : -1); if (MT_PAGE < 1) MT_PAGE = 1; renderList();
});
$(document).on('change', '#mtPer', function(){ MT_PER = +$(this).val() || 10; MT_PAGE = 1; renderList(); });
$('#yearSel').on('change', function(){ MT_PAGE = 1; });
function renderList(){
    var h = '';
    var rows = MEETINGS.filter(function(m){ return !STAT_FILTER.size || STAT_FILTER.has(m.approval_status); });
    renderPager(rows.length);
    rows = rows.slice((MT_PAGE-1)*MT_PER, MT_PAGE*MT_PER);
    rows.forEach(function(m){
        h += '<tr><td>'+dispDate(m.meeting_date)+'</td><td class="t-left">'+esc(m.subject)+'</td>'
           + '<td>'+esc(m.chair_name||'—')+'</td><td>'+esc(m.recorder_name||'')+'</td>'
           + '<td><span class="st-pill st-'+m.approval_status+'">'+(STATUS_LABEL[m.approval_status]||m.approval_status)+'</span></td>'
           // 會議通知單（2-GM-05-03）：與會議記錄的狀態各自獨立（通知單簽完了、記錄本身還是草稿是正常的）。
           // 狀態籤與入口按鈕**排在同一行**（2026-09-29 使用者回報：上下兩行會把整列撐高不好閱讀）
           + '<td class="nt-cell"><span class="nt-pill nt-'+m.notice_state+'">'+(NOTICE_LABEL[m.notice_state]||m.notice_state)+'</span>'
           // 尚無通知單時，只有記錄人本人或管理員可建立（他人建立的會議紀錄不可由別人建通知單）
           + ((m.notice_state==='none' && !(m.is_mine || PERMS.canAdmin)) ? ''
               : '<span class="mt-op" onclick="openNotice('+m.meeting_id+')">'
                 + (m.notice_state==='none' ? '建立' : '開啟') + '</span>') + '</td>'
           + '<td><div class="mt-op-wrap">'
           + '<span class="mt-op" onclick="openView('+m.meeting_id+')"><i class="fa fa-search-plus"></i> 檢視</span>';
        var isDraftLike = m.approval_status==='draft' || m.approval_status==='rejected' || m.approval_status==='ready';
        var canEditRow = (m.is_mine || PERMS.canAdmin) && isDraftLike;
        if (canEditRow) h += '<span class="mt-op" onclick="openEdit('+m.meeting_id+')"><i class="fa fa-pencil"></i> 編輯</span>';
        if ((m.approval_status==='draft' || m.approval_status==='ready') && (m.is_mine || PERMS.canAdmin))
            h += '<span class="mt-op" style="color:#DD5138;" onclick="deleteMeeting('+m.meeting_id+')"><i class="fa fa-trash"></i> 刪除</span>';
        h += '</div></td></tr>';
    });
    $('#listBody').html(h || '<tr><td colspan="7" style="color:#8a6d45;padding:14px;">本年度尚無會議記錄</td></tr>');
}

/* ---------- 建立/編輯 ---------- */
var EDIT_ID = 0, ATT = [], ITEMS_D = [], ITEMS_G = [], ITEMS_A = [], KPI_SNAP = null, EDIT_ATTACHES = [], TEMP_ATTACH_IDS = [];
/* 「通知單優先」模式（2026-09-29 使用者指定：實務上一定是先發通知單、開完會才有會議記錄）。
   開的是**同一個編輯跳窗**，只是把「開會後才會有」的那幾段（宣布事項／上級指示要項／會議要項／
   出貨目標達成率／附件）先收起來——刻意不另刻一套表頭編輯器，那會變成同一批欄位有兩個寫入點
   （鐵律4），而且兩邊的驗證遲早走鐘。存好之後直接把通知單畫面接著打開。 */
var ED_NOTICE_MODE = false;
/* 由內部稽核通知單建立的會議：日期／開始結束時間／地點鎖定，一律以通知單為準（通知與實際才不會不符）；
   後端 save 也會以通知單的值蓋掉，這裡只是讓畫面誠實。 */
function edIaLock(on){
    $('#edDate,#edStart,#edEnd,#edLoc').prop('disabled', !!on).css(on ? {background:'#f1ece4'} : {background:''});
    $('#edIaLockHint').remove();
    if (on) $('#edDate').closest('div').before('<div id="edIaLockHint" style="grid-column:1/-1;font-size:12px;color:#8A5A2B;background:#FDF3E3;border:1px solid #E9C892;border-radius:4px;padding:4px 8px;margin-bottom:4px;">此會議由內部稽核通知單建立，日期、時間、地點以通知單為準，不可在此修改（要改請回內部稽核修改通知單）。</div>');
}
function edApplyNoticeMode(on){
    ED_NOTICE_MODE = !!on;
    $('#edSecAnnounce,#edSecDirective,#edSecGeneral,#edSecKpi,#edSecAttach').toggle(!on);
    $('#edNoticeHint').toggle(on);
    $('#edFootHint').toggle(!on);
    $('#btnEdSaveDraft').toggle(!on);
    $('#btnEdSubmit').html(on ? '<i class="fa fa-bullhorn"></i> 建立並填寫通知單' : '<i class="fa fa-paper-plane"></i> 存檔並送出');
}
function openCreate(noticeMode){
    DISC = []; renderDisc(); MR_SUM = {}; mrSumRender();
    EDIT_ID = 0; TPL_ID = 0; ATT = []; ITEMS_D = []; ITEMS_G = []; ITEMS_A = []; KPI_SNAP = null; EDIT_ATTACHES = []; TEMP_ATTACH_IDS = []; MR_WAIVE = {}; MR_CL = null;
    edIaLock(false);
    $('#edTitle').text(noticeMode ? '新增會議通知單 — 先填會議基本資料' : '新增會議紀錄');
    $('#edSubject').val(''); $('#edDate').val(META.today); $('#edStart').val(''); $('#edEnd').val('');
    $('#edLoc').val(''); $('#edRecorder').val(META.uname);
    renderAtt(); renderItems('directive'); renderItems('general'); renderItems('announce'); renderChairSel(); renderKpiBox(); renderEdAttach();
    $('#attDept').val(''); $('#attPeopleBox').html('<span class="empty">選部門載入人員</span>');
    loadCalendarMeetings();
    edApplyNoticeMode(noticeMode);
    openMask('edMask');
    ED_SAVED_AT = ''; edMarkClean();
}
/* 從行事曆挑選「今天」的會議類別事件，自動帶入日期/時間/主題/出席人員（使用者明確要求限當天；只在新增時提供，編輯既有記錄不覆蓋） */
var CAL_EVENTS = [], CAL_PICK_ID = 0;
function loadCalendarMeetings(){
    CAL_PICK_ID = 0;
    $.getJSON(API, {action:'calendar_meetings'}, function(res){
        if (!res.ok) return;
        CAL_EVENTS = res.events||[];
        var h = '<option value="">從行事曆選今天的會議…</option>';
        CAL_EVENTS.forEach(function(e){
            var d = String(e.start).substr(0,10), t = String(e.start).substr(11,5);
            h += '<option value="'+e.id+'">'+esc(d)+' '+esc(t)+'　'+esc(e.title)+'</option>';
        });
        $('#edCalPick').html(h);
    });
}
$('#edCalPick').on('change', function(){
    var ev = CAL_EVENTS.find(function(x){ return String(x.id)===$('#edCalPick').val(); });
    $(this).val('');
    if (!ev) return;
    CAL_PICK_ID = +ev.id;
    $('#edSubject').val(ev.title);
    $('#edDate').val(String(ev.start).substr(0,10));
    $('#edStart').val(String(ev.start).substr(11,5));
    $('#edEnd').val(String(ev.end).substr(11,5));
    edTimeValidate();
    // 2026-08-26：行事曆帶進來的人也要走同一套判定（當日在職＋行程衝突），不能繞過去，
    // 否則存檔當下才被後端擋下，使用者已經填完整張表了。
    var ids = (ev.actors||[]).map(function(a){ return a.user_id; }).filter(Boolean);
    if (!ids.length){ renderAtt(); renderChairSel(); return; }
    $.getJSON(API, {action:'resolve_people', user_ids:ids.join(','), meeting_date:$('#edDate').val(),
                    start_time:$('#edStart').val(), end_time:$('#edEnd').val(), meeting_id:(EDIT_ID||0)}, function(r){
        var blocked = [], warn = [];
        if (r && r.ok) (r.people||[]).forEach(function(p){
            if (+p.blocked === 1){ blocked.push(p.user_cname + '（' + (p.block_reason||'請假') + '）'); return; }
            if (+p.has_overlap === 1) warn.push(p.user_cname + '：' + p.sched_text);
            if (!ATT.some(function(x){ return x.user_id===p.id; }))
                ATT.push({user_id:p.id, user_name:p.user_cname, dept_name:p.dept_name, position_name:p.position_name, signed:0});
        });
        renderAtt(); renderChairSel();
        var msg = [];
        var gone = ids.length - ((r && r.people) ? r.people.length : 0);
        if (gone > 0) msg.push('其中 ' + gone + ' 位在會議當天不在職（尚未入職／已離職），未加入名單。');
        if (blocked.length) msg.push('下列人員在會議時段內請假，未加入名單：\n　' + blocked.join('\n　'));
        if (warn.length)    msg.push('下列人員當天另有行程與會議時段重疊，已加入但請確認：\n　' + warn.join('\n　'));
        if (msg.length) alert(msg.join('\n\n'));
    });
});
/* 開啟某一筆會議時，清單的年度篩選要跟著切到那一筆的年度（2026-09-17 使用者要求）。
   內部稽核「自動建立並開啟」帶過來的多半是**補舊年度**的會議（例 2025 年的事前會議），
   而年度預設停在今年——跳窗一關就在清單上找不到那筆紀錄，看起來像沒建成功。 */
function mtSyncYear(dateStr){
    var y = String(dateStr||'').substr(0,4);
    if (!/^\d{4}$/.test(y)) return;
    var $y = $('#yearSel');
    if (!$y.find('option[value="'+y+'"]').length) $y.append('<option value="'+y+'">'+y+' 年</option>');
    if (String($y.val()) !== y) { $y.val(y); loadList(); }
}
function openEdit(id, keepSaved){
    if (!keepSaved) ED_SAVED_AT = '';
    var edScroll = keepSaved ? $('#edMask .m-body').scrollTop() : 0;
    $.getJSON(API, {action:'get_detail', meeting_id:id}, function(res){
        if (!res.ok){ alert(res.error||'載入失敗'); return; }
        var m = res.meeting;
        if (!m.can_edit) {
            alert(m.notifying ? '此會議記錄「存檔並通知」後正在回簽中，內容已鎖定無法編輯；請先在檢視畫面按「撤回」解除鎖定。' : '此會議記錄目前無法編輯。');
            return;
        }
        EDIT_ID = m.meeting_id; TPL_ID = 0;
        edApplyNoticeMode(false);          // 編輯既有會議一律是完整的會議記錄畫面（通知單模式只用在新建）
        mtSyncYear(m.meeting_date);        // 補舊年度的會議：清單年度要跟著切，關掉跳窗才找得到
        $('#edTitle').text('編輯會議紀錄');
        $('#edSubject').val(m.subject); $('#edDate').val(fmtDate(m.meeting_date));
        $('#edStart').val(m.start_time||''); $('#edEnd').val(m.end_time||''); placeVal('#edLoc', m.location||'');
        $('#edRecorder').val(m.recorder_name||'');
        ATT = (res.attendees||[]).map(function(a){ return {user_id:+a.user_id, user_name:a.user_name, dept_name:a.dept_name, position_name:a.position_name||'', alt_posts:a.alt_posts||'', signed:+a.signed===1?1:0}; });
        ITEMS_D = []; ITEMS_G = []; ITEMS_A = [];
        (res.items||[]).forEach(function(it){
            var row = {item_id:it.item_id, content:it.content, due_date:fmtDate(it.due_date),
                owner_depts:(it.owner_depts?String(it.owner_depts).split(','):[]),
                owner_users:(it.owner_users?String(it.owner_users).split(','):[]), remark:it.remark||'',
                owner_mode: it.owner_users ? 'user' : 'dept', confirm_mode: it.confirm_mode||'onsite', due_na: +it.due_na===1,
                confirm_slots:it.confirm_slots||[], tpl:tplParse(it.tpl_json)};
            var target = it.kind==='directive' ? ITEMS_D : (it.kind==='announce' ? ITEMS_A : ITEMS_G);
            target.push(row);
        });
        DISC = discParse(m); renderDisc();
        try { MR_SUM = m.mr_summary_json ? (JSON.parse(m.mr_summary_json) || {}) : {}; } catch (e) { MR_SUM = {}; } mrSumRender();
        try { MR_WAIVE = m.mr_waive ? (JSON.parse(m.mr_waive) || {}) : {}; } catch (e) { MR_WAIVE = {}; } MR_CL = null;
        KPI_SNAP = m.kpi_snapshot_json ? JSON.parse(m.kpi_snapshot_json) : null;
        EDIT_ATTACHES = res.attaches||[]; TEMP_ATTACH_IDS = [];
        renderAtt(); renderItems('directive'); renderItems('general'); renderItems('announce'); renderChairSel(); renderKpiBox(); renderEdAttach();
        mrRefresh();
        $('#edChair').val(m.chair_user_id||'');
        // 依會議日期載入當時在職的人（含現已離職者），已選負責人標籤才認得出來，載完再重畫
        PEOPLE_ASOF = ''; loadPeopleAsof(function(){ renderItems('directive'); renderItems('general'); });
        $('#attDept').val(''); $('#attPeopleBox').html('<span class="empty">選部門載入人員</span>');
        edIaLock(+m.ia_locked === 1);
        openMask('edMask');
        if (edScroll) $('#edMask .m-body').scrollTop(edScroll);
        edMarkClean();
    });
}
/* 刪除二次確認(2026-09-01 使用者明確要求)：改成必須手動輸入大寫 Y 才真的刪除。
   會議記錄一刪就連出席簽到、項目確認簽名、附件一起沒了且無法復原，confirm 一個 Enter 就過去太容易誤觸；
   全站既有的高風險刪除都是這個做法(如 master_data_management/roster/training_record)，這裡照抄不自創另一套。 */
function deleteMeeting(id){
    var m = MEETINGS.filter(function(x){ return +x.meeting_id===+id; })[0];
    var nm = m ? ('「'+m.subject+'」（'+dispDate(m.meeting_date)+'）') : '此會議記錄';
    var ans = prompt('將永久刪除'+nm+'，連同出席簽到、項目確認簽名與附件一併刪除，且無法復原。\n\n確定要刪除請輸入大寫 Y：');
    if (ans === null) return;                 // 按取消＝不做事，不要再跳一次錯誤訊息
    if (ans !== 'Y'){ alert('輸入不正確，未刪除。（必須是大寫的 Y）'); return; }
    $.post(API, {action:'delete', meeting_id:id}, function(res){
        if (!res.ok){ alert(res.error||'刪除失敗'); return; }
        loadList();
    }, 'json');
}

/* 出席人員：部門挑選 → 勾選加入（同 training 模組模式）。
   2026-08-26 使用者明確要求（取代 2026-08-06「請假者一律不出現」的舊口徑）：
     ①名單一律抓「會議日期當日」的在職狀態——該日之後才入職、該日之前已離職者都不出現，
       該日還在職、之後才離職的則要出現（補舊會議紀錄時才選得到當時的人）；部門也是回推當時的部門。
     ②當天的請假／公出／外訓／其他會議顯示在人員名稱右方，並自動判定與會議時段有無重疊。
     ③只有「請假且與會議時段重疊（含全天假）」不可勾選，其餘只提示。
   判定全部在後端做（person_schedule_lib.php），前端只負責畫；日期/時間改變時重新載入。 */
function attSchedHtml(u){
    if (!u.sched || !u.sched.length) return '';
    var parts = u.sched.map(function(it){
        var cls = it.blocks ? 'blk' : (it.overlap ? 'ov' : '');
        return '<span class="att-sched '+cls+'">'+esc(it.text)+(it.overlap?'（時間重疊）':'')+'</span>';
    });
    return parts.join('<span class="att-sched">、</span>');
}
function attDeptReload(){
    var did = $('#attDept').val();
    if (!did){ $('#attPeopleBox').html('<span class="empty">選部門載入人員</span>'); return; }
    if (!$('#edDate').val()){ $('#attPeopleBox').html('<span class="empty">請先填會議日期，才能依當日在職狀態列出人員</span>'); return; }
    $('#attPeopleBox').html('<span class="empty">載入中…</span>');
    $.getJSON(API, {action:'people', dept_id:did, meeting_date:$('#edDate').val(), start_time:$('#edStart').val(),
                    end_time:$('#edEnd').val(), meeting_id:(EDIT_ID||0)}, function(res){
        if (!res.ok){ $('#attPeopleBox').html('<span class="empty">載入失敗</span>'); return; }
        var h = '', blocked = 0;
        res.people.forEach(function(u){
            var inList = ATT.some(function(a){ return a.user_id===+u.id; });
            var block  = +u.blocked === 1 && !inList;      // 已在名單上的人不因事後補請假單而被鎖掉
            if (block) blocked++;
            h += '<label class="'+(block?'blocked':'')+'"'+(block?' title="'+esc(u.block_reason||'')+'"':'')+'>'
               + '<input type="checkbox" class="att-ck" value="'+u.id+'" data-name="'+esc(u.user_cname)+'"'
               + ' data-dept="'+esc(u.dept_name||$('#attDept option:selected').text())+'" data-pos="'+esc(u.position_name||'')+'"'
               + ((inList||block)?' disabled':'')+(inList?' checked':'')+'>'
               + '<span>'+esc(u.user_cname)+(u.position_name?'<span class="att-pos">（'+esc(u.position_name)+'）</span>':'')
               + (inList?'<span class="att-pos">(已加)</span>':'')+'</span>'
               + (attSchedHtml(u) ? '<span>'+attSchedHtml(u)+'</span>' : '')
               + (block?'<span class="att-sched blk">← 不可選</span>':'')+'</label>';
        });
        if (h && blocked) h += '<span class="empty" style="margin-top:3px;">灰色者於會議時段內請假，不可列入出席人員。</span>';
        $('#attPeopleBox').html(h || '<span class="empty">此部門在會議當日無可選人員（可能當日皆未在職，或僅剩超級管理員）</span>');
        $('#attPickAll').prop('checked', false);
    });
}
$('#attDept').on('change', attDeptReload);
$('#edDate,#edStart,#edEnd').on('change', function(){ if ($('#attDept').val()) attDeptReload(); });
$('#attPickAll').on('change', function(){ $('#attPeopleBox .att-ck:not(:disabled)').prop('checked', this.checked); });
function attAddChecked(){
    $('#attPeopleBox .att-ck:checked:not(:disabled)').each(function(){
        var id = +$(this).val();
        if (!ATT.some(function(a){ return a.user_id===id; }))
            ATT.push({user_id:id, user_name:$(this).data('name'), dept_name:$(this).data('dept'), position_name:$(this).data('pos')||'', signed:0});
    });
    renderAtt(); renderChairSel(); $('#attDept').trigger('change');
}
function attDel(i){
    var was = ATT[i];
    ATT.splice(i,1);
    renderAtt(); renderChairSel();
    if (was) $('#attDept').trigger('change');
}
/* 出席人員的部門／職稱顯示(2026-09-17 使用者要求)：同一個人可能掛兩個職務(內部稽核的稽核小組是
   「一筆職務一列」，帶進會議時是一人一列)，多出來的職務存在 meeting_attendee.alt_posts(純顯示用)。
   使用者指定**要換行、不要連著顯示**，且部門與職稱兩欄逐行對齊，橫著讀就是「第一個部門 職稱」。
   **圖章一律只吃 dept_name/position_name**(章面 schema 是「{部門} {姓名}」，塞兩個會爆版)。 */
function attAltPosts(a){
    if (!a || !a.alt_posts) return [];
    var v = a.alt_posts;
    if (typeof v === 'string') { try { v = JSON.parse(v); } catch(e){ return []; } }
    return (v && v.length) ? v : [];
}
function attDeptCell(a){
    var lines = [esc(a.dept_name||'')];
    attAltPosts(a).forEach(function(x){ lines.push(esc(x.d||'')); });
    return lines.join('<br>');
}
function attPosCell(a, dash){
    var lines = [esc(a.position_name|| (dash||''))];
    attAltPosts(a).forEach(function(x){ lines.push(esc(x.p||'')); });
    return lines.join('<br>');
}
function renderAtt(){
    var h = '';
    ATT.forEach(function(a,i){
        h += '<tr><td>'+attDeptCell(a)+'</td><td>'+attPosCell(a,'—')+'</td><td class="t-left">'+esc(a.user_name||'')
           + (+a.signed===1 ? ' <span style="color:#7a5217;font-size:11px;">（已簽到）</span>' : '') + '</td>'
           + '<td><span class="att-del" onclick="attDel('+i+')"><i class="fa fa-times"></i></span></td></tr>';
    });
    $('#attBody').html(h || '<tr><td colspan="4" style="color:#8a6d45;padding:6px;">尚未加入出席人員</td></tr>');
    $('#attCount').text(ATT.length ? '（共 '+ATT.length+' 人）' : '');
    refreshEdSubmitBtn();
}
/* 送出按鈕動態標籤(2026-08-06新增；2026-08-10使用者明確要求修正流程)：出席人員全部簽到、且負責部門/指定人員
   也都確認完成 → 存檔並送出(真正送交主席簽核)；全部簽到但還有負責人未確認 → 存檔並通知(只發通知，不送主席，
   後端 submit 也會擋下)。這裡只用來決定按鈕該呼叫哪個 action(best-effort，資料來源是畫面上目前的 ATT/ITEMS，
   可能因為使用者剛編輯過而與後端存檔後的狀態略有落差)，真正能不能送主席一律由後端 submit 當下重新驗證。 */
function mtReadiness(){
    var allSigned = ATT.length>0 && ATT.every(function(a){ return +a.signed===1; });
    var pending = ITEMS_D.concat(ITEMS_G).filter(function(it){
        if (!itemHasOwner(it)) return false;
        var slots = it.confirm_slots||[];
        return !(slots.length>0 && slots.every(function(s){ return s.signed; }));
    }).length;
    // 編輯畫面的項目分成兩個陣列，補回 kind 才能用跟檢視畫面/後端同一套「第幾項」編號規則
    var all = ITEMS_D.map(function(it){ return $.extend({kind:'directive'}, it); })
             .concat(ITEMS_G.map(function(it){ return $.extend({kind:'general'}, it); }));
    return {allSigned:allSigned, pending:pending, noOwner:itemsMissingOwner(all)};
}
function refreshEdSubmitBtn(){
    var r = mtReadiness();
    $('#btnEdSubmit').html(r.allSigned && r.pending>0
        ? '<i class="fa fa-bullhorn"></i> 存檔並通知'
        : '<i class="fa fa-paper-plane"></i> 存檔並送出');
}
function renderChairSel(){
    var cur = $('#edChair').val();
    var h = '<option value="">請選擇主席</option>';
    ATT.forEach(function(a){ h += '<option value="'+a.user_id+'">'+esc(a.user_name)+'（'+esc(a.dept_name||'')+'）</option>'; });
    $('#edChair').html(h).val(cur);
}

/* ---------- 會議範本（2026-10-15）：套用＝帶入主題/時間/地點/項目/通知單內容；管理＝管理員維護 ---------- */
var TPLS = [], TPL_SRC = {}, TPL_ID = 0, TPL_ED = null, TPL_DOCS = [], TPL_DOCMAP = {}, TPL_KPIS = [];
function loadTemplates(cb){
    $.getJSON(API, {action:'tpl_list'}, function(r){
        if (!r.ok) return;
        TPLS = r.templates||[]; TPL_SRC = r.sources||{}; TPL_DOCS = r.docs||[]; TPL_DOCMAP = r.doc_map||{}; TPL_KPIS = r.kpi_options||[];
        var h = '<option value="">套用會議範本…</option>';
        TPLS.forEach(function(t){ h += '<option value="'+t.tpl_id+'">'+esc(t.name)+'</option>'; });
        $('#edTpl').html(h);
        if (cb) cb();
    });
}
$('#edTpl').on('change', function(){
    var id = $(this).val(); $(this).val('');
    if (!id) return;
    var hasContent = ITEMS_D.length || ITEMS_G.length || ITEMS_A.length;
    if (hasContent && !confirm('目前已填的會議項目會被範本內容取代，確定套用？')) return;
    $.getJSON(API, {action:'tpl_render', tpl_id:id, meeting_date:$('#edDate').val()}, function(r){
        if (!r.ok){ alert(r.error||'套用失敗'); return; }
        var t = r.template;
        $('#edSubject').val(t.subject);
        if (t.location) placeVal('#edLoc', t.location);
        if (t.start_time) $('#edStart').val(t.start_time);
        if (t.end_time) $('#edEnd').val(t.end_time);
        edTimeValidate();
        ITEMS_D = []; ITEMS_G = []; ITEMS_A = [];
        (t.items||[]).forEach(function(it){
            var row = {content:it.content, due_date:'', owner_depts:(it.owner_depts?String(it.owner_depts).split(','):[]),
                       owner_users:[], remark:it.remark||'', owner_mode:'dept', confirm_slots:[],
                       tpl:(it.kind!=='announce' && /【待填[：:][^】]*】/.test(it.content||'') ?{t:it.content, v:[]} : null)};   // 有【待填】的項目→每個待填一個輸入框
            (it.kind==='directive' ? ITEMS_D : (it.kind==='announce' ? ITEMS_A : ITEMS_G)).push(row);
        });
        if (!EDIT_ID) TPL_ID = +t.tpl_id;   // 只有新建的會議才會連通知單內容一起帶入
        renderItems('directive'); renderItems('general'); renderItems('announce');
        var per = r.period ? ('統計期間 '+dispDate(r.period.from)+' ～ '+dispDate(r.period.to)+'（1～2 月召開的會議，審查的是上一個完整年度）') : '';
        var warn = (t.sync && t.sync.dirty) ? ('\n\n⚠ 注意：這份範本的條文與 AS 文件「'+esc(t.name)+'」線上版（'+(t.sync.ver?t.sync.ver.version:'')+'）不一致，請管理員到「範本管理」依線上版更新。') : '';
        alert('已套用「'+t.name+'」。\n內容裡的【待填：…】要填完才能送出；系統資料是依會議日期 '+dispDate($('#edDate').val())+' 算的，改日期後請重新套用。\n'+per+warn);
    });
});

function openTplMgr(){ loadTemplates(function(){ tplBack(); openMask('tplMask'); }); }
function tplBack(){
    TPL_ED = null;
    $('#tplEditBox,#tplBackBtn,#tplSaveBtn').hide(); $('#tplListBox,#tplCloseBtn').show();
    $('#tplMgrTitle').text('會議範本管理');
    var h = '';
    TPLS.forEach(function(t){
        var sy = t.sync, badge = '';
        if (sy && sy.has_doc === false) badge = ' <span style="color:#C0703A;font-size:11px;">（對應的 AS 文件沒有線上版內容）</span>';
        else if (sy && sy.dirty) badge = ' <span style="background:#F0A24B;color:#4A3524;border-radius:8px;padding:0 7px;font-size:11px;">線上版已更新</span>'
            + ' <a href="javascript:;" style="font-size:11.5px;" onclick="tplSyncOpen('+t.tpl_id+')">查看差異／依線上版更新</a>';
        else if (sy) badge = ' <span style="color:#5C8A3C;font-size:11px;">與線上版 '+esc(sy.ver?sy.ver.version:'')+' 一致</span>';
        h += '<tr><td class="t-left">'+esc(t.name)+badge+'</td><td class="t-left">'+esc(t.subject)+'</td><td>'+(t.items||[]).length+'</td>'
           + '<td><a href="javascript:;" onclick="tplEdit('+t.tpl_id+')">編輯</a>　<a href="javascript:;" style="color:#DD5138;" onclick="tplDel('+t.tpl_id+')">刪除</a></td></tr>';
    });
    $('#tplListBody').html(h || '<tr><td colspan="4" style="color:#8a6d45;padding:6px;">尚未建立範本</td></tr>');
}
function tplDel(id){
    if (!confirm('刪除此範本？（已用它建立的會議記錄不受影響）')) return;
    $.post(API, {action:'tpl_delete', tpl_id:id}, function(r){
        if (!r.ok){ alert(r.error||'刪除失敗'); return; }
        loadTemplates(tplBack);
    }, 'json');
}
function tplEdit(id){
    var t = TPLS.find(function(x){ return +x.tpl_id===+id; });
    TPL_ED = t ? {tpl_id:+t.tpl_id, notice_depts:String(t.notice_depts||'').split(',').filter(Boolean).map(Number),
                  items:(t.items||[]).map(function(it){ return {kind:it.kind, content:it.content, remark:it.remark||'',
                       clause:it.clause||'', title_text:it.title_text||'',
                       as_docs:String(it.as_docs||'').split(',').filter(Boolean).map(Number),
                       srcs:(it.srcs||[]).map(function(x){ return {k:x.k, ids:(x.ids||[]).map(Number)}; }),
                       owner_depts:String(it.owner_depts||'').split(',').filter(Boolean).map(Number)}; }),
                  sync:t.sync||null}
             : {tpl_id:0, notice_depts:[], items:[], sync:null};
    $('#tpName').val(t?t.name:''); $('#tpSubject').val(t?t.subject:''); placeVal('#tpLoc', t&&t.location?t.location:'');
    $('#tpStart').val(t&&t.start_time?t.start_time:''); $('#tpEnd').val(t&&t.end_time?t.end_time:''); $('#tpNotice').val(t&&t.notice_items?t.notice_items:'');
    $('#tplListBox,#tplCloseBtn').hide(); $('#tplEditBox,#tplBackBtn,#tplSaveBtn').show();
    $('#tplMgrTitle').text(t ? '編輯會議範本' : '新增會議範本');
    tplRenderUnits(); tplRenderItems();
    var sy = TPL_ED.sync;
    $('#tpSyncBox').html(sy && sy.dirty ? ('<div class="note-warn">⚠ 這份範本的條文與 AS 文件線上版不一致（改 '+sy.changed.length+' 條、新增 '+sy.added.length+' 條、已刪除 '+sy.removed.length+' 條）。'
        + ' <a href="javascript:;" onclick="tplSyncOpen('+TPL_ED.tpl_id+')">查看差異／依線上版更新</a></div>') : '');
}
function tplRenderUnits(){
    $('#tpUnitBox').html((DEPTS||[]).map(function(d){
        return '<label style="margin:0;font-size:12px;display:flex;align-items:center;gap:3px;"><input type="checkbox" class="tp-u" value="'+d.id+'" data-eg-skip'
             + (TPL_ED.notice_depts.indexOf(+d.id)>=0?' checked':'')+'> '+esc(d.name)+'</label>';
    }).join(''));
    $('#tpUnitBox').off('change').on('change', '.tp-u', function(){
        TPL_ED.notice_depts = $('#tpUnitBox .tp-u:checked').map(function(){ return +this.value; }).get();
        $('#tpUnitCnt').text('（已勾選 '+TPL_ED.notice_depts.length+' 個）');
    }).trigger('change');
}
var TPL_KIND = {directive:'上級指示要項', general:'會議要項', announce:'宣布事項'};
function tplItemAdd(kind){ tplCollect(); TPL_ED.items.push({kind:kind, content:'', remark:'', clause:'', title_text:'', as_docs:[], srcs:[], owner_depts:[]}); tplRenderItems(); }
function tplItemDel(i){ tplCollect(); TPL_ED.items.splice(i,1); tplRenderItems(); }
function tplItemMove(i,d){ tplCollect(); var j=i+d; if (j<0||j>=TPL_ED.items.length) return; var x=TPL_ED.items.splice(i,1)[0]; TPL_ED.items.splice(j,0,x); tplRenderItems(); }
function tplOwnerAdd(i, sel){ var v=+sel.value; if (!v) return; tplCollect(); if (TPL_ED.items[i].owner_depts.indexOf(v)<0) TPL_ED.items[i].owner_depts.push(v); tplRenderItems(); }
function tplOwnerDel(i,v){ tplCollect(); TPL_ED.items[i].owner_depts = TPL_ED.items[i].owner_depts.filter(function(x){ return x!==v; }); tplRenderItems(); }
function tplCollect(){   // 重畫前先把畫面上改過的文字存回狀態
    $('#tpItemBox .tp-it').each(function(){
        var i = +$(this).data('i'), it = TPL_ED.items[i]; if (!it) return;
        it.content = $(this).find('.tp-c').val(); it.remark = $(this).find('.tp-r').val();
    });
}
function tplRenderItems(){
    var h = '';
    TPL_ED.items.forEach(function(it,i){
        var chips = it.owner_depts.map(function(v){
            var d = (DEPTS||[]).find(function(x){ return +x.id===v; });
            return '<span style="background:#F7E0BD;border-radius:3px;padding:1px 6px;margin-right:4px;font-size:12px;">'+esc(d?d.name:('#'+v))
                 + ' <a href="javascript:;" onclick="tplOwnerDel('+i+','+v+')" style="color:#DD5138;">×</a></span>';
        }).join('');
        var deptSel = '<select style="width:auto;" onchange="tplOwnerAdd('+i+',this)" data-eg-filter="輸入部門名稱篩選…"><option value="">＋加負責部門</option>'
            + (DEPTS||[]).filter(function(d){ return it.owner_depts.indexOf(+d.id)<0; }).map(function(d){ return '<option value="'+d.id+'">'+esc(d.name)+'</option>'; }).join('') + '</select>';
        h += '<div class="tp-it" data-i="'+i+'" style="border:1px solid #EADFC8;border-radius:4px;padding:6px;margin-bottom:6px;">'
           + '<div style="display:flex;gap:6px;align-items:center;margin-bottom:4px;"><b>'+(i+1)+'. '+TPL_KIND[it.kind]+'</b>'+(it.clause?' <span style="background:#EADFC8;border-radius:8px;padding:0 7px;font-size:11px;">線上版條文 '+esc(it.clause)+'</span>':'')
           + '<span style="margin-left:auto;"><a href="javascript:;" onclick="tplItemMove('+i+',-1)">↑</a> <a href="javascript:;" onclick="tplItemMove('+i+',1)">↓</a> '
           + '<a href="javascript:;" style="color:#DD5138;" onclick="tplItemDel('+i+')">刪除</a></span></div>'
           + '<textarea class="tp-c" rows="3" placeholder="制式內容；需要填入處寫【待填：提示文字】">'+esc(it.content)+'</textarea>'
           + (it.kind==='announce' ? '' : '<div style="margin-top:4px;">負責部門：'+(chips||'<span style="color:#8a6d45;">（未指定，套用後要自己指定）</span>')+' '+deptSel+'</div>')
           + tplAutoDataHtml(it, i)
           + '<div style="margin-top:4px;"><input type="text" class="tp-r" maxlength="200" placeholder="備註" value="'+esc(it.remark)+'"></div></div>';
    });
    $('#tpItemBox').html(h || '<div style="color:#8a6d45;">尚未建立項目，請按下方按鈕新增。</div>');
}
/* 每個項目的「對應 AS 表單（可多選）」與「系統資料」：有登記系統資料的表單（★）掛上去就自動帶統計，其他表單帶期間內填寫紀錄份數 */
function tplDocLabel(d){ return d.doc_no+' '+d.doc_name; }
function tplAutoDataHtml(it, i){
    var chipCss = 'background:#F7E0BD;border-radius:3px;padding:1px 6px;margin-right:4px;font-size:12px;display:inline-block;margin-bottom:2px;';
    var dchips = it.as_docs.map(function(id){
        var d = TPL_DOCS.find(function(x){ return +x.id===id; });
        var auto = d && TPL_DOCMAP[d.doc_no];
        return '<span style="'+chipCss+'">'+esc(d?tplDocLabel(d):('#'+id))+(auto?' <b title="自動帶出：'+esc(TPL_SRC[auto]||auto)+'" style="color:#B5762A;">★</b>':'')
             + ' <a href="javascript:;" onclick="tplDocDel('+i+','+id+')" style="color:#DD5138;">×</a></span>';
    }).join('');
    var docSel = '<select style="width:auto;max-width:330px;" onchange="tplDocAdd('+i+',this)" data-eg-filter="輸入表單編號或名稱篩選…"><option value="">＋加對應 AS 表單</option>'
        + TPL_DOCS.filter(function(d){ return it.as_docs.indexOf(+d.id)<0; }).map(function(d){
            return '<option value="'+d.id+'">'+esc(tplDocLabel(d))+(TPL_DOCMAP[d.doc_no]?' ★':'')+'</option>'; }).join('') + '</select>';
    var schips = it.srcs.map(function(sx){
        var extra = '';
        if (sx.k==='kpi'){
            extra = sx.ids.length ? '：'+sx.ids.map(function(id){ var kp = TPL_KPIS.find(function(x){ return +x.id===id; });
                return esc(kp?kp.name:('#'+id))+' <a href="javascript:;" onclick="tplKpiDel('+i+','+id+')" style="color:#DD5138;">×</a>'; }).join('、') : '：全部指標';
        }
        return '<span style="'+chipCss+'">'+esc(TPL_SRC[sx.k]||sx.k)+extra+' <a href="javascript:;" onclick="tplSrcDel('+i+',\''+sx.k+'\')" style="color:#DD5138;">×</a></span>';
    }).join('');
    var haveK = it.srcs.map(function(x){ return x.k; });
    var srcSel = '<select style="width:auto;" onchange="tplSrcAdd('+i+',this)"><option value="">＋加系統資料</option>'
        + Object.keys(TPL_SRC).filter(function(k){ return haveK.indexOf(k)<0; }).map(function(k){ return '<option value="'+k+'">'+esc(TPL_SRC[k])+'</option>'; }).join('') + '</select>';
    var kpiSel = '';
    var ks = it.srcs.find(function(x){ return x.k==='kpi'; });
    if (ks) kpiSel = ' <select style="width:auto;max-width:260px;" onchange="tplKpiAdd('+i+',this)" data-eg-filter="輸入指標名稱篩選…"><option value="">KPI：改成只帶指定指標…</option>'
        + TPL_KPIS.filter(function(x){ return ks.ids.indexOf(+x.id)<0; }).map(function(x){ return '<option value="'+x.id+'">'+esc(x.name)+'</option>'; }).join('') + '</select>';
    return '<div style="margin-top:4px;">對應 AS 表單：'+(dchips||'<span style="color:#8a6d45;">（無）</span>')+' '+docSel+'</div>'
         + '<div style="margin-top:4px;">系統資料：'+(schips||'<span style="color:#8a6d45;">（無；掛上有 ★ 的表單也會自動帶）</span>')+' '+srcSel+kpiSel+'</div>';
}
function tplDocAdd(i, sel){ var v=+sel.value; if (!v) return; tplCollect(); var it=TPL_ED.items[i]; if (it.as_docs.indexOf(v)<0) it.as_docs.push(v); tplRenderItems(); }
function tplDocDel(i,v){ tplCollect(); TPL_ED.items[i].as_docs = TPL_ED.items[i].as_docs.filter(function(x){ return x!==v; }); tplRenderItems(); }
function tplSrcAdd(i, sel){ var k=sel.value; if (!k) return; tplCollect(); var it=TPL_ED.items[i]; if (!it.srcs.some(function(x){ return x.k===k; })) it.srcs.push({k:k, ids:[]}); tplRenderItems(); }
function tplSrcDel(i,k){ tplCollect(); TPL_ED.items[i].srcs = TPL_ED.items[i].srcs.filter(function(x){ return x.k!==k; }); tplRenderItems(); }
function tplKpiAdd(i, sel){ var v=+sel.value; if (!v) return; tplCollect(); var ks=TPL_ED.items[i].srcs.find(function(x){ return x.k==='kpi'; }); if (ks && ks.ids.indexOf(v)<0) ks.ids.push(v); tplRenderItems(); }
function tplKpiDel(i,id){ tplCollect(); var ks=TPL_ED.items[i].srcs.find(function(x){ return x.k==='kpi'; }); if (ks) ks.ids = ks.ids.filter(function(x){ return x!==id; }); tplRenderItems(); }

/* 與 AS 文件線上版的差異 → 一鍵依線上版更新（只換條文文字、補新增條文；待填提示與系統資料設定不動） */
function tplSyncOpen(id){
    var t = TPLS.find(function(x){ return +x.tpl_id===+id; }); if (!t || !t.sync) return;
    var sy = t.sync, h = '依 AS 文件線上版（版次 '+esc(sy.ver?sy.ver.version:'')+'，'+dispDate(sy.ver?sy.ver.revised_date:'')+'）比對：\n\n';
    sy.changed.forEach(function(c){ h += '改　'+c.clause+'\n　　原：'+(c.old||'（無）')+'\n　　新：'+c.new+'\n'; });
    sy.added.forEach(function(c){ h += '新增　'+c.clause+' '+c.text+'\n'; });
    sy.removed.forEach(function(c){ h += '線上版已無　'+c+'（更新時不會自動刪除，請自行確認）\n'; });
    h += '\n按「確定」依線上版更新範本條文（會另外請你確認，更新後再檢查各項目的待填提示）。';
    if (!confirm(h)) return;
    $.post(API, {action:'tpl_sync', tpl_id:id}, function(r){
        if (!r.ok){ alert(r.error||'更新失敗'); return; }
        alert('已更新：改 '+r.changed+' 條、新增 '+r.added+' 條'+((r.removed||[]).length?('；線上版已無 '+r.removed.join('、')+'，請自行確認是否刪除'):'')+'。\n請再檢查各項目的【待填】提示與系統資料是否仍適用。');
        loadTemplates(function(){ if (TPL_ED) tplEdit(id); else tplBack(); });
    }, 'json').fail(function(x){ alert(x.responseJSON&&x.responseJSON.error || '更新失敗'); });
}
function tplSave(){
    tplCollect();
    var name = $.trim($('#tpName').val()), subj = $.trim($('#tpSubject').val());
    if (!name){ alert('請輸入範本名稱'); return; }
    if (!subj){ alert('請輸入帶入的會議主題'); return; }
    var bs = parseTime($('#tpStart').val()), be = parseTime($('#tpEnd').val());
    if (!bs.ok){ alert('開始時間：'+bs.msg); return; }
    if (!be.ok){ alert('結束時間：'+be.msg); return; }
    if (bs.val && be.val && be.val<=bs.val){ alert('結束時間不可早於或等於開始時間'); return; }
    var items = TPL_ED.items.filter(function(it){ return $.trim(it.content)!==''; });
    $.post(API, {action:'tpl_save', tpl:JSON.stringify({tpl_id:TPL_ED.tpl_id, name:name, subject:subj, location:$('#tpLoc').val(),
        start_time:bs.val, end_time:be.val, notice_items:$('#tpNotice').val(), notice_depts:TPL_ED.notice_depts, items:items})}, function(r){
        if (!r.ok){ alert(r.error||'儲存失敗'); return; }
        loadTemplates(tplBack);
    }, 'json').fail(function(x){ alert(x.responseJSON&&x.responseJSON.error || '儲存失敗'); });
}

/* ---------- 常用設定管理（主題綁地點綁時間，管理員維護） ---------- */
function openPresetMgr(){ renderPresetList(); openMask('presetMask'); }
function renderPresetList(){
    var h = '';
    PRESETS.forEach(function(p){
        var tm = p.start_time ? (p.start_time+(p.end_time?'~'+p.end_time:'')) : '';
        h += '<tr><td class="t-left">'+esc(p.subject)+'</td><td>'+esc(p.location||'')+'</td><td>'+esc(tm)+'</td>'
           + '<td><span class="att-del" onclick="presetDel('+p.preset_id+')"><i class="fa fa-times"></i></span></td></tr>';
    });
    $('#presetBody').html(h || '<tr><td colspan="4" style="color:#8a6d45;padding:6px;">尚未建立常用設定</td></tr>');
}
function presetAdd(){
    var subject = $.trim($('#pstSubject').val());
    if (!subject){ alert('請輸入主題'); return; }
    var bs = parseTime($('#pstStart').val()), be = parseTime($('#pstEnd').val());
    if (!bs.ok){ alert('開始時間：'+bs.msg); return; }
    if (!be.ok){ alert('結束時間：'+be.msg); return; }
    $.post(API, {action:'preset_save', subject:subject, location:$('#pstLoc').val(), start_time:bs.val, end_time:be.val}, function(res){
        if (!res.ok){ alert(res.error||'新增失敗'); return; }
        $('#pstSubject,#pstLoc,#pstStart,#pstEnd').val('');
        loadMeta(function(){ renderPresetList(); });
    }, 'json');
}
function presetDel(id){
    if (!confirm('刪除此常用設定？')) return;
    $.post(API, {action:'preset_delete', preset_id:id}, function(res){
        if (!res.ok){ alert(res.error||'刪除失敗'); return; }
        loadMeta(function(){ renderPresetList(); });
    }, 'json');
}

/* ---------- 出席人員群組（仿通知功能：公開/私人自訂群組，重用共用 co_editor_preset／_editorPreset.php） ---------- */
var GROUP_API = '../../src/store/_editorPreset.php';
function loadGroups(){
    $.getJSON(GROUP_API, {action:'list', module:'meeting_attendee_target'}, function(res){
        if (!res.ok) return;
        var h = '<option value="">套用已存的群組…</option>';
        (res.data||[]).forEach(function(g){
            h += '<option value="'+g.id+'">'+(g.is_public?'':'【私人】')+esc(g.name)+'</option>';
        });
        $('#attGroupSel').html(h);
    });
}
function groupApply(){
    var id = $('#attGroupSel').val();
    if (!id){ alert('請先選擇群組'); return; }
    if (!$('#edDate').val()){ alert('請先填會議日期，套用群組時才能依當日在職狀態判斷'); return; }
    $.getJSON(GROUP_API, {action:'get', id:id}, function(res){
        if (!res.ok){ alert(res.msg||'載入群組失敗'); return; }
        var ids = (res.editors||[]).map(function(e){ return String(e.code||'').replace(/^u/,''); }).filter(function(x){ return x && !isNaN(x); });
        if (!ids.length){ alert('此群組沒有可用的人員'); return; }
        $.getJSON(API, {action:'resolve_people', user_ids:ids.join(','), meeting_date:$('#edDate').val(),
                        start_time:$('#edStart').val(), end_time:$('#edEnd').val(), meeting_id:(EDIT_ID||0)}, function(r2){
            if (!r2.ok) return;
            // 2026-08-26：群組套用與部門挑選同一套規則——會議時段內請假者不加入（後端也會再擋一次），
            // 其餘有行程的人照樣加入，只在下面把行程列給使用者看
            var added = 0, blocked = [], warn = [];
            (r2.people||[]).forEach(function(p){
                if (+p.blocked === 1){ blocked.push(p.user_cname + '（' + (p.block_reason||'請假') + '）'); return; }
                if (+p.has_overlap === 1) warn.push(p.user_cname + '：' + p.sched_text);
                if (!ATT.some(function(a){ return a.user_id===p.id; })){
                    ATT.push({user_id:p.id, user_name:p.user_cname, dept_name:p.dept_name, position_name:p.position_name, signed:0});
                    added++;
                }
            });
            renderAtt(); renderChairSel();
            var msg = [];
            var gone = ids.length - (r2.people||[]).length;
            if (gone > 0) msg.push('其中 ' + gone + ' 位在會議當天不在職（尚未入職／已離職）或為超級管理員，未加入名單。');
            if (blocked.length) msg.push('下列人員在會議時段內請假，未加入名單：\n　' + blocked.join('\n　'));
            if (warn.length)    msg.push('下列人員當天另有行程與會議時段重疊，已加入但請確認：\n　' + warn.join('\n　'));
            if (msg.length) alert('已套用群組。\n\n' + msg.join('\n\n'));
        });
    });
}
function openGroupSave(){
    if (!ATT.length){ alert('請先加入出席人員再另存為群組'); return; }
    $('#grpName').val(''); $('#grpPublic').prop('checked', false);
    openMask('groupSaveMask');
}
function groupSaveConfirm(){
    var name = $.trim($('#grpName').val());
    if (!name){ alert('請輸入群組名稱'); return; }
    var editors = ATT.map(function(a){ return {code:'u'+a.user_id, name:a.user_name, mode:'read'}; });
    $.post(GROUP_API, {action:'save', module:'meeting_attendee_target', name:name,
        is_public:$('#grpPublic').prop('checked')?1:0, editors:JSON.stringify(editors)}, function(res){
        if (!res.ok){ alert(res.msg||'儲存失敗'); return; }
        closeMask('groupSaveMask'); loadGroups(); alert('已儲存群組。');
    }, 'json');
}

/* 會議要項三表格：宣布事項(kind=announce,無應完成日期/負責部門/簽名) / 上級指示要項(kind=directive) / 會議要項(kind=general) */
/* ---------- 管理審查會議：2-GM-05 條文檢查（條文取自 AS 文件線上版目前內容；有解說、系統對應資料、涵蓋判定，缺的可一鍵加入會議要項或標註「已檢視、本次不列入」） ---------- */
var MR_CL = null, MR_CL_DATE = '', MR_WAIVE = {}, MR_LOADING = false;
function mrIsMr(){ return /管理審查|管審/.test($.trim($('#edSubject').val() || '')); }
function mrCorpus(){
    var t = [];
    $.each([ITEMS_A, ITEMS_D, ITEMS_G], function(_, a){ $.each(a || [], function(_, it){ t.push(it.content || ''); }); });
    $.each(DISC || [], function(_, r){ t.push(r.content || ''); });
    return t.join('\n');
}
function mrCovered(c, text){
    if (text.indexOf(c.no) >= 0) return true;                       // 條文號碼（加入要項時帶「【6.1.4.9 …】」）
    var hit = false; $.each(c.akw || [], function(_, k){ if (k && text.indexOf(k) >= 0) hit = true; });
    return hit;
}
function mrRefresh(){
    var on = mrIsMr(); $('#edSecMr').toggle(on); $('#edSecSum').toggle(on && !ED_NOTICE_MODE); $('#btnMrAttach').toggle(on && !ED_NOTICE_MODE); if (!on) return;
    var d = $('#edDate').val() || META.today;
    if (MR_CL && MR_CL_DATE === d){ mrRender(); return; }
    if (MR_LOADING) return; MR_LOADING = true;
    $.get(API, {action:'mr_clauses', date:d}, function(res){
        MR_LOADING = false;
        if (!res.ok){ $('#mrList').html('<span class="hint">條文載入失敗：' + esc(res.error || '') + '</span>'); return; }
        MR_CL = res; MR_CL_DATE = d; mrRender();
        if ($('#edDate').val() !== d) mrRefresh();
    }, 'json').fail(function(){ MR_LOADING = false; $('#mrList').html('<span class="hint">條文載入失敗</span>'); });
}
function mrRender(){
    if (!mrIsMr() || !MR_CL) return;
    var text = mrCorpus(), p = MR_CL.proc || {}, miss = 0, cov = 0, total = 0, h = '';
    $('#mrProc').html(esc(p.doc_no || '') + ' ' + esc(p.name || '') + (p.version ? '　線上版 ' + esc(p.version) : '') + '（條文取自 AS 文件線上版，程序書改版這裡自動跟著變）；'
        + '審查資料年度：<b>' + MR_CL.data_year + '</b> 年' + '　<span style="color:#8a7a5a;">1～3 月的管理審查看的是前一年度資料。涵蓋判定：會議要項／討論紀錄裡出現該條的號碼或關鍵字就算涵蓋。</span>');
    $.each(['in', 'out'], function(_, tp){
        var rows = $.grep(MR_CL.clauses, function(c){ return c.type === tp; });
        if (!rows.length) return;
        h += '<div style="font-weight:bold;margin:6px 0 2px;color:#8A5A2B;">' + (tp === 'in' ? '管理審查輸入（6.1.4）：會議要報告與審查的資料' : '管理審查輸出（6.1.5）：會議要做成的決議') + '</div>';
        $.each(rows, function(_, c){
            var ok = mrCovered(c, text), wv = MR_WAIVE[c.key] || '';
            total++; if (ok || wv) cov++; else miss++;
            h += '<div class="mr-row"><span class="mr-no">' + esc(c.no) + '</span> ' + esc(c.text)
              + (ok ? '<span class="mr-st mr-ok">已列入會議內容</span>' : (wv ? '<span class="mr-st mr-wv">已檢視不列入：' + esc(wv) + '</span>' : '<span class="mr-st mr-miss">尚未列入</span>'))
              + '<div class="mr-ex">' + esc(c.explain) + (c.duty ? ' <span class="mr-duty">（權責：' + esc(String(c.duty).replace(/^3\.\d+\s*/, '')) + '）</span>' : '') + '</div>'
              + (c.fact ? '<div class="mr-fact"><b>系統查到的資料：</b>' + esc(c.fact) + '</div>' : '<div class="mr-duty">系統裡沒有這一條的對應資料，請依實際狀況填寫。</div>');
            if (!ok) h += '<button type="button" class="b-att wt" data-mradd="' + esc(c.key) + '"><i class="fa fa-plus"></i> 加入會議要項（帶入系統資料）</button>'
                       + (wv ? '<button type="button" class="b-att" data-mrundo="' + esc(c.key) + '">取消「不列入」</button>' : '<button type="button" class="b-att" data-mrwaive="' + esc(c.key) + '">已檢視，本次不需列入</button>');
            h += '</div>';
        });
    });
    $('#mrList').html(h || '<span class="hint">程序書目前找不到 6.1.4／6.1.5 的條文。</span>');
    $('#mrSum').html(miss ? '<b class="bad">尚有 ' + miss + ' 條沒有列入</b>　<span class="hint">已列入／已檢視 ' + cov + ' ／ 共 ' + total + '</span>' : '<b class="ok">全部條文都已涵蓋或已檢視</b>');
    MR_MISSING = miss;
}
var MR_MISSING = 0;
function mrClauseOf(key){ var r = null; $.each((MR_CL && MR_CL.clauses) || [], function(_, c){ if (c.key === key) r = c; }); return r; }
$(document).on('click', '[data-mradd]', function(){
    var c = mrClauseOf($(this).data('mradd')); if (!c) return;
    ITEMS_G.push({item_id:0, content:c.draft, due_date:'', owner_depts:[], owner_users:[], owner_mode:'dept', confirm_mode:'onsite', remark:''});
    renderItems('general'); mrRender();
    var el = document.getElementById('edSecGeneral'); if (el && el.scrollIntoView) el.scrollIntoView({block:'center'});
});
$(document).on('click', '[data-mrwaive]', function(){
    var k = $(this).data('mrwaive'), why = prompt('請簡述為什麼這次管理審查不需要列入這一條（會一起存檔，稽核時可說明）。\n例如：本年度沒有客戶滿意度調查結果；沒有環境審查表。', '');
    if (why === null) return; why = $.trim(why);
    if (!why){ alert('請寫一句原因，才能標示「已檢視、本次不列入」。'); return; }
    MR_WAIVE[k] = why; mrRender();
});
$(document).on('click', '[data-mrundo]', function(){ delete MR_WAIVE[$(this).data('mrundo')]; mrRender(); });
$(document).on('input change', '#edSubject, #edDate', function(){ clearTimeout(window.__mrT); window.__mrT = setTimeout(mrRefresh, 350); });
function itemsArr(kind){ return kind==='directive' ? ITEMS_D : (kind==='announce' ? ITEMS_A : ITEMS_G); }
function itemBodySel(kind){ return '#itmBody'+(kind==='directive'?'D':(kind==='announce'?'A':'G')); }
/* AI 草稿（僅全站管理員；本機 Ollama；只限「內部稽核」「管理審查」會議）：把草稿一行一項加到表格後面，負責部門仍要人指定 */
EGAiDraft.init('../../src/store/AiDraft_API.php');
EGAiDraft.reg('meeting_items', {
    collect:function($b){
        var subj = $.trim($('#edSubject').val() || ''), mk = /管理審查|管審/.test(subj) ? 'mr' : (/內部稽核|內稽|稽核/.test(subj) ? 'ia' : '');
        if (!mk){ alert('AI 草稿只提供「內部稽核」與「管理審查」會議：請先把主題填成含這些字樣（例：管理審查會議、內部稽核事前會議）。'); return null; }
        return {meeting_kind:mk, subject:subj, year:+String($('#edDate').val() || '').slice(0, 4) || new Date().getFullYear(), item_kind:$b.data('itemkind')};
    },
    apply:function($b, t){
        var kind = $b.data('itemkind'), arr = itemsArr(kind), n = 0;
        $.each(String(t).split(/\n+/), function(_, l){
            l = $.trim(l.replace(/^[\s・•\-*\d]+[.、)）]?\s*/, ''));
            if (!l) return;
            arr.push({item_id:0, content:l, due_date:'', owner_depts:[], owner_users:[], owner_mode:'dept', confirm_mode:'onsite', remark:''}); n++;
        });
        renderItems(kind);
    }
});
function itemAdd(kind){ itemsArr(kind).push({item_id:0, content:'', due_date:'', owner_depts:[], owner_users:[], owner_mode:'dept', confirm_mode:'onsite', remark:''}); renderItems(kind); }
function itemDelLast(kind){ var a=itemsArr(kind); if (a.length) a.pop(); renderItems(kind); }
function itemDel(kind,i){ itemsArr(kind).splice(i,1); renderItems(kind); }
function itemEdit(kind,i,key,val){ var a=itemsArr(kind); if (a[i]) a[i][key]=val; if (key === 'content' && typeof mrRender === 'function') mrRender(); }
/* 應完成日期：不是每一項都有，勾「NA」＝沒有應完成日期（存成空值，檢視與列印印 NA） */
function dueCellHtml(kind,i,it){
    var na = !!it.due_na;
    return '<input type="date" max="9999-12-31" value="'+esc(na?'':(it.due_date||''))+'"'+(na?' disabled':'')
         + ' onchange="itemEdit(\''+kind+'\','+i+',\'due_date\',this.value)">'
         + '<label style="display:block;font-weight:normal;font-size:12px;margin:2px 0 0;"><input type="checkbox"'+(na?' checked':'')
         + ' onchange="dueNaToggle(\''+kind+'\','+i+',this.checked)"> NA（無應完成日期，僅宣布：不需負責人與回簽）</label>';
}
function dueNaToggle(kind,i,on){
    var a = itemsArr(kind)[i]; if (!a) return;
    a.due_na = on; if (on) a.due_date = '';
    renderItems(kind);
}
function itemAddDirective(){ itemAdd('directive'); }
function itemDelLastDirective(){ itemDelLast('directive'); }
function itemAddGeneral(){ itemAdd('general'); }
function itemDelLastGeneral(){ itemDelLast('general'); }
function itemAddAnnounce(){ itemAdd('announce'); }
function itemDelLastAnnounce(){ itemDelLast('announce'); }
/* ---------- 範本項目的輸入框（2026-10-20 管理審查範本）----------
   範本內容裡每個【待填：提示】在畫面上變成一個輸入框，固定文字（條文、系統資料）只讀顯示；
   存檔時 content 仍是組好的完整文字（列印／檢視／通知都只讀 content，輸出與其他會議相同），
   輸入框結構另存 tpl_json 供下次編輯還原；沒填的輸入框保留【待填】標記，送出前一樣會被擋下。 */
function tplParse(s){
    if (!s) return null;
    try { var o = typeof s === 'string' ? JSON.parse(s) : s; return (o && o.t) ? {t:String(o.t), v:(o.v||[]).map(String)} : null; } catch (e) { return null; }
}
function tplFillJs(t, v){
    var n = -1;
    return t.replace(/【待填[：:][^】]*】/g, function(m){ n++; var x = $.trim(v[n]||''); return x === '' ? m : x; });
}
function tplCellHtml(kind, i, it){
    var t = it.tpl.t, re = /【待填[：:]([^】]*)】/g, m, last = 0, n = 0, h = '';
    var fixed = function(s){ s = s.replace(/^\s+|\s+$/g, ''); return s ? '<div style="white-space:pre-wrap;background:#FAF3E3;border-radius:4px;padding:4px 7px;margin-bottom:3px;font-size:13px;color:#5b3a1e;">'+esc(s)+'</div>' : ''; };
    while ((m = re.exec(t))) {
        h += fixed(t.slice(last, m.index));
        var val = it.tpl.v[n] || '', empty = $.trim(val) === '';
        h += '<label style="display:block;font-size:12px;font-weight:bold;color:#b5762a;margin:2px 0 1px;">'+esc(m[1])+'</label>'
           + '<textarea rows="3" style="width:100%;margin-bottom:4px;'+(empty?'border-left:3px solid #F0A24B;':'')+'" placeholder="請在此輸入：'+esc(m[1])+'"'
           + ' oninput="itemTplEdit(\''+kind+'\','+i+','+n+',this.value)" data-eg-skip>'+esc(val)+'</textarea>';
        last = m.index + m[0].length; n++;
    }
    h += fixed(t.slice(last));
    return h + '<a href="javascript:void(0)" style="font-size:11px;color:#8a6d45;" onclick="itemTplFree(\''+kind+'\','+i+')" title="把這一項整段當作一般文字自由編輯（輸入框會消失，已填的內容保留）">改為整段文字自由編輯</a>';
}
function itemTplEdit(kind, i, n, val){
    var it = itemsArr(kind)[i]; if (!it || !it.tpl) return;
    it.tpl.v[n] = val; it.content = tplFillJs(it.tpl.t, it.tpl.v);
    clearTimeout(window.__mrT); window.__mrT = setTimeout(function(){ if (typeof mrRender === 'function') mrRender(); }, 350);
}
function itemTplFree(kind, i){
    var it = itemsArr(kind)[i]; if (!it || !it.tpl) return;
    it.content = tplFillJs(it.tpl.t, it.tpl.v); it.tpl = null; renderItems(kind);
}
function renderItems(kind){
    var a = itemsArr(kind), h = '';
    if (kind === 'announce') {
        a.forEach(function(it,i){
            h += '<tr><td style="text-align:center;">'+(i+1)+'</td>'
               + '<td><textarea onchange="itemEdit(\'announce\','+i+',\'content\',this.value)">'+esc(it.content||'')+'</textarea></td>'
               + '<td><input type="text" maxlength="200" value="'+esc(it.remark||'')+'" onchange="itemEdit(\'announce\','+i+',\'remark\',this.value)"></td>'
               + '<td><span class="att-del" onclick="itemDel(\'announce\','+i+')"><i class="fa fa-times"></i></span></td></tr>';
        });
        $(itemBodySel(kind)).html(h || '<tr><td colspan="4" style="color:#8a6d45;padding:6px;text-align:center;">尚未建立項目</td></tr>');
        refreshEdSubmitBtn();
        return;
    }
    a.forEach(function(it,i){
        var slots = it.confirm_slots||[], doneN = slots.filter(function(s){ return s.signed; }).length;
        var hasOwner = itemHasOwner(it) || !itemNeedsOwner(it);
        var confirmTxt = slots.length ? ('<span class="'+(doneN===slots.length?'confirm-yes':'confirm-no')+'">已簽 '+doneN+'/'+slots.length+'</span>')
                        : (hasOwner ? '<span class="confirm-no">負責人本次未出席</span>' : '<span class="confirm-no">未指派負責人</span>');
        // 未指定負責人的列標紅底：送出時會被擋下(前端+後端)，要讓人在填的當下就看見，而不是按了送出才知道
        h += '<tr'+(hasOwner?'':' style="background:#FBE3DC;"')+'><td style="text-align:center;">'+(i+1)+'</td>'
           + '<td>'+(it.tpl ? tplCellHtml(kind,i,it) : '<textarea onchange="itemEdit(\''+kind+'\','+i+',\'content\',this.value)">'+esc(it.content||'')+'</textarea>')+'</td>'
           + '<td>'+dueCellHtml(kind,i,it)+'</td>'
           + '<td>'+ownerPickHtml(kind,i,it)+'</td>'
           + '<td><input type="text" maxlength="200" value="'+esc(it.remark||'')+'" onchange="itemEdit(\''+kind+'\','+i+',\'remark\',this.value)" placeholder="'+confirmTxt.replace(/<[^>]+>/g,'')+'"></td>'
           + '<td><span class="att-del" onclick="itemDel(\''+kind+'\','+i+')"><i class="fa fa-times"></i></span></td></tr>';
    });
    $(itemBodySel(kind)).html(h || '<tr><td colspan="6" style="color:#8a6d45;padding:6px;text-align:center;">尚未建立項目</td></tr>');
    refreshEdSubmitBtn();
    if (typeof renderDisc==='function' && $('#discBody').length) renderDisc();
    if (typeof mrRender === 'function') mrRender();
}
/* 負責人二擇一(2026-08-05使用者明確要求)：部門模式(自動判定主要角色主管優先→兼任主管→職稱排序最高者)，
   或指定人員模式(直接指名，本次只要有出席就是必簽者，完全取代部門判定)；用切換連結決定畫哪一種挑選器。 */
/* owner_mode 是畫面切換用的明確狀態(2026-08-06修正)：舊版沒有這個欄位，純粹用「owner_users是否有值」反推目前該顯示
   哪種挑選器，導致切換成指定人員模式後(此時owner_users還是空陣列)，mode又被反推回dept、畫面沒有真的換成人員挑選器，
   使用者只看到部門被清空、以為按鈕沒反應。owner_mode 只是前端顯示用的暫存狀態，不會送給後端(後端仍以陣列內容判斷)。 */
function ownerPickHtml(kind,i,it){
    var mode = it.owner_mode || ((it.owner_users&&it.owner_users.length) ? 'user' : 'dept');
    var toggle = '<a href="javascript:void(0)" style="font-size:11px;display:block;" onclick="toggleOwnerMode(\''+kind+'\','+i+')">切換：'+(mode==='dept'?'改指定人員':'改選部門')+'</a>';
    // 空著就講明原因（鐵律8 的「錯誤即時顯示原因」）：送出時一定會被擋，不要等按了送出才說
    var warn = (itemHasOwner(it) || !itemNeedsOwner(it)) ? ''
             : '<div class="errmsg" style="margin-top:2px;">必填：請指定負責部門或人員<br>（只是宣布事項請改建在「宣布事項」）</div>';
    // 確認方式(每個項目一個設定)：當場簽／會後通知確認／僅通知簽收
    var cm = it.confirm_mode || 'onsite';
    var cmSel = '<select style="font-size:12px;margin-top:3px;max-width:100%;" onchange="itemEdit(\'' + kind + '\',' + i + ',\'confirm_mode\',this.value)" data-eg-skip'
        + ' title="當場簽＝出席者當場輸入密碼簽章、未出席者收通知回簽；會後確認＝全部改收通知，確認後回簽並可回覆；僅通知簽收＝出席者當場簽，未出席者只按簽收、不用回覆">'
        + '<option value="onsite"'+(cm==='onsite'?' selected':'')+'>確認方式：當場簽章</option>'
        + '<option value="later"'+(cm==='later'?' selected':'')+'>確認方式：會後通知確認（可回覆）</option>'
        + '<option value="ack"'+(cm==='ack'?' selected':'')+'>確認方式：未出席者僅簽收</option></select>';
    return toggle + cmSel + (mode==='user' ? userPickHtml(kind,i,it.owner_users||[]) : deptPickHtml(kind,i,it.owner_depts||[])) + warn;
}
function toggleOwnerMode(kind,i){
    var a = itemsArr(kind)[i]; if (!a) return;
    var curMode = a.owner_mode || ((a.owner_users&&a.owner_users.length) ? 'user' : 'dept');
    // 切換模式時清空另一種資料重新挑選，避免存檔時殘留(後端也會以owner_users有值時完全取代owner_depts，這裡雙保險)
    if (curMode === 'user') { a.owner_mode = 'dept'; a.owner_users = []; a.owner_depts = a.owner_depts || []; }
    else {
        // 部門改指定人員：把「已選負責部門」底下、本次有出席的人直接帶入（可再到挑選視窗增減）
        var sub = [];
        (a.owner_depts||[]).forEach(function(d){ sub = sub.concat(deptSubtreeIds(d)); });
        var pre = [];
        if (sub.length) ATT.forEach(function(x){ var p = personById(x.user_id); if (p && personPostIn(p, sub)) pre.push(String(x.user_id)); });
        a.owner_mode = 'user'; a.owner_depts = []; a.owner_users = pre.length ? pre : (a.owner_users || []);
    }
    renderItems(kind);
}
/* ---------- 負責部門／指定人員挑選（2026-09-02 使用者回報「負責人員的選單很糟糕」全面改寫） ----------
   舊版把候選清單塞在表格儲存格裡（.dp-list 靠 position:absolute 撐開），寬度只能等於那一欄約 130px，
   「康信銘（總經理室 廠長）」整串擠成一團看不清楚，而且清單還會被外層會捲動的 .m-body 裁掉。
   改成獨立跳窗：①**先選部門再選人**（使用者指定）②一列一人、部門／職稱／姓名分欄對齊（鐵則5 的欄位順序）
   ③不確定在哪個部門時可直接打姓名跨部門搜尋。部門與人員共用同一個跳窗，只差要不要顯示部門下拉。
   儲存格內只留「已選標籤＋一顆按鈕」，不再有任何下拉。 */
function personById(id){ for (var i=0;i<ALL_PEOPLE.length;i++) if (String(ALL_PEOPLE[i].id)===String(id)) return ALL_PEOPLE[i];
    // 名單沒有（例如現已離職）時，用出席人員名單上存的姓名與職稱頂著，不要只剩員編
    for (var j=0;j<ATT.length;j++) if (String(ATT[j].user_id)===String(id))
        return {id:ATT[j].user_id, user_cname:ATT[j].user_name, dept_name:ATT[j].dept_name||'', position_name:ATT[j].position_name||'', posts:[], posts_text:$.trim((ATT[j].dept_name||'')+' '+(ATT[j].position_name||''))};
    return null; }
/* 人員的職務顯示(2026-09-01 使用者回報)：一個人可能同時掛主職與兼任(例：技術部 工程師＋生管組 組長)，
   後端 people_all 已把**所有**職務都帶回來(posts_text，主職在前、兼任加註「（兼任）」)。 */
function personPostsText(p){
    if (!p) return '';
    if (p.posts_text) return p.posts_text;
    return $.trim((p.dept_name||'') + ' ' + (p.position_name||''));   // 舊快取或沒掛職務的人退回單一職務
}
/* 只要主要職務(原職位)——標籤放在會議要項表格的儲存格裡，兼三個職務的人整串印出來會撐爆欄位 */
function personMainPostText(p){
    if (!p) return '';
    if (p.posts && p.posts.length) return p.posts[0].label;   // posts 已由後端排成主職在前
    return $.trim((p.dept_name||'') + ' ' + (p.position_name||''));
}
/* 「負責人/部門」欄顯示文字：指定人員模式列人名，部門模式列部門名(二擇一，owner_users有值時優先)。 */
function ownerDisplayText(it){
    var ownerUsers = it.owner_users ? String(it.owner_users).split(',') : [];
    if (ownerUsers.length) {
        // 指定的人剛好就是本次全部與會者：只寫「與會者」，姓名下方簽章欄本來就會逐一顯示，不必在這欄重複列出
        var atts = (typeof VIEW!=='undefined' && VIEW && VIEW.attendees) ? VIEW.attendees : (typeof ATT!=='undefined' ? ATT : []);
        if (atts.length > 1 && atts.length === ownerUsers.length) {
            var ownerSet = {}; ownerUsers.forEach(function(id){ ownerSet[String(id)] = 1; });
            if (atts.every(function(a){ return ownerSet[String(a.user_id)]; })) return '與會者';
        }
        return ownerUsers.map(function(id){ var p=personById(id); return p?p.user_cname:''; }).filter(Boolean).join('、');
    }
    return (it.owner_depts?String(it.owner_depts).split(','):[]).map(function(id){ var d=deptById(id); return d?d.name:''; }).filter(Boolean).join('、');
}
var PICK = null;   // {mode:'user'|'dept', ids:[], locked:[], apply:function(ids){}}

/* 某部門的所有子孫部門（含自己）：組織是樹狀的，選「資材部」要看得到生管組/採購組/倉管組的人，
   與全站 eg_org_dept_ids() 的「含子部門認列」同一個口徑，不要只比單一 id。 */
function deptSubtreeIds(rootId){
    var out = [String(rootId)], added = true;
    while (added){
        added = false;
        DEPTS.forEach(function(d){
            if (d.parent_id === null || d.parent_id === undefined) return;
            if (out.indexOf(String(d.id))>=0) return;
            if (out.indexOf(String(d.parent_id))>=0){ out.push(String(d.id)); added = true; }
        });
    }
    return out;
}
/* 部門下拉依層級縮排，一眼看得出上下關係 */
function deptOptionHtml(sel){
    var h = '<option value="">全部部門</option>';
    DEPTS.forEach(function(d){
        var pad = new Array(Math.max(0,(+d.level||1)-1)+1).join('　');
        h += '<option value="'+d.id+'"'+(String(sel)===String(d.id)?' selected':'')+'>'+pad+esc(d.name)+'</option>';
    });
    return h;
}
/* 這個人在指定部門底下的職務（用來在依部門篩選時顯示「該部門的職稱」而不是主職） */
function personPostIn(p, deptIds){
    var ps = p.posts||[];
    for (var i=0;i<ps.length;i++) if (deptIds.indexOf(String(ps[i].dept_id))>=0) return ps[i];
    return null;
}
/* 挑人名單依會議日期回推（補離職前的會議才列得到已離職的人）；同一日期只抓一次 */
var PEOPLE_ASOF = '';
function loadPeopleAsof(done){
    var d = $('#edDate').val() || '';
    if (!d || d === PEOPLE_ASOF){ done(); return; }
    $.getJSON(API, {action:'people_all', meeting_date:d}, function(r){
        if (r.ok){ ALL_PEOPLE = r.people||[]; PEOPLE_ASOF = d; }
        done();
    }).fail(done);
}
function openPick(opts){
    if (opts.mode==='user' && !opts._loaded){ opts._loaded = true; loadPeopleAsof(function(){ openPick(opts); }); return; }
    PICK = {mode:opts.mode, ids:(opts.ids||[]).map(String), locked:(opts.locked||[]).map(String), apply:opts.apply};
    $('#pickTitle').text(opts.title || (opts.mode==='user'?'選擇指定人員':'選擇負責部門'));
    $('#pickAttRow').toggle(opts.mode==='user');
    $('#pickDeptRow').toggle(opts.mode==='user');       // 選部門時不需要再多一層部門下拉
    $('#pickDept').html(deptOptionHtml('')).val('');
    $('#pickKw').val('').attr('placeholder', opts.mode==='user'?'不確定在哪個部門時直接打姓名…':'輸入部門名稱…');
    renderPick();
    openMask('pickMask');
}
function renderPickSel(){
    var h = '';
    PICK.ids.forEach(function(id){
        var lock = PICK.locked.indexOf(String(id))>=0, nm;
        if (PICK.mode==='user'){ var p=personById(id); nm = p ? p.user_cname+'（'+personMainPostText(p)+'）' : ('#'+id); }
        else { var d=deptById(id); nm = d ? d.name : ('#'+id); }
        h += '<span class="tg"'+(lock?' style="background:#E7D2AE;" title="已回簽，不可移除"':'')+'>'
           + (lock?'✔ ':'')+esc(nm)
           + (lock?'':'<i class="fa fa-times" onclick="pickToggle(\''+id+'\')"></i>')+'</span>';
    });
    $('#pickSel').html(h || '<span class="empty">尚未選擇</span>');
}
function renderPick(){
    if (!PICK) return;
    renderPickSel();
    var kw = $.trim($('#pickKw').val()).toLowerCase(), h = '', n = 0;
    if (PICK.mode==='dept'){
        DEPTS.forEach(function(d){
            if (kw && d.name.toLowerCase().indexOf(kw)<0) return;
            var on = PICK.ids.indexOf(String(d.id))>=0, lock = PICK.locked.indexOf(String(d.id))>=0;
            var pad = new Array(Math.max(0,(+d.level||1)-1)+1).join('　');
            h += '<label class="pick-row'+(on?' on':'')+(lock?' lock':'')+'" data-id="'+d.id+'">'
               + '<input type="checkbox"'+(on?' checked':'')+(lock?' disabled':'')+'>'
               + '<span class="p-name">'+pad+esc(d.name)+'</span>'
               + (lock?'<span class="p-more">已回簽，不可移除</span>':'')+'</label>';
            n++;
        });
    } else {
        var deptId = $('#pickDept').val();
        var sub = deptId ? deptSubtreeIds(deptId) : null;
        // 有篩部門時依「該部門那筆職務」重新排序（鐵則5：部門/職稱 sort_order，不是姓名筆畫）。
        // 不重排的話會沿用當事人主職的排序，兼任組長的人就被排在組員後面，看起來像清單壞掉。
        var people = ALL_PEOPLE;
        if (sub){
            people = ALL_PEOPLE.filter(function(p){ return !!personPostIn(p, sub); }).slice();
            people.sort(function(a,b){
                var pa=personPostIn(a,sub), pb=personPostIn(b,sub);
                return (pa.dept_sort-pb.dept_sort) || (pa.position_sort-pb.position_sort)
                    || String(a.user_cname).localeCompare(String(b.user_cname));
            });
        }
        people.forEach(function(p){
            var post = sub ? personPostIn(p, sub) : null;
            var full = personPostsText(p);
            if (kw && p.user_cname.toLowerCase().indexOf(kw)<0 && full.toLowerCase().indexOf(kw)<0) return;
            var on = PICK.ids.indexOf(String(p.id))>=0, lock = PICK.locked.indexOf(String(p.id))>=0;
            // 依部門篩選時顯示「該部門的職稱」；沒篩部門就顯示主要職務，其餘兼任收在後面的灰字與 tooltip
            var show = post || ((p.posts&&p.posts.length) ? p.posts[0] : null);
            var others = (p.posts||[]).length - 1;
            h += '<label class="pick-row'+(on?' on':'')+(lock?' lock':'')+'" data-id="'+p.id+'" title="'+esc(full)+'">'
               + '<input type="checkbox"'+(on?' checked':'')+(lock?' disabled':'')+'>'
               + '<span class="p-dept">'+esc(show?show.dept_name:'')+'</span>'
               + '<span class="p-pos">'+esc(show?show.position_name:'')+'</span>'
               + '<span class="p-name">'+esc(p.user_cname)+'</span>'
               + (show&&!show.is_main?'<span class="p-more">（兼任）</span>':'')
               + (others>0?'<span class="p-more">＋另有 '+others+' 個職務</span>':'')
               + (lock?'<span class="p-more">已回簽，不可移除</span>':'')+'</label>';
            n++;
        });
    }
    $('#pickList').html(h || '<div class="pick-empty">查無符合的'+(PICK.mode==='user'?'人員':'部門')+'</div>');
    $('#pickCount').text('共 '+n+' 筆，已選 '+PICK.ids.length+' 筆');
}
/* 一次帶入本次與會人員（ATT）；onlyDept＝只帶屬於上方「先選部門」的人。已回簽鎖定的人不動。 */
function pickAddAttendees(onlyDept){
    if (!PICK || PICK.mode!=='user') return;
    if (!ATT.length){ alert('尚未加入出席人員，請先在上方「出席人員」加入。'); return; }
    var deptId = $('#pickDept').val();
    if (onlyDept && !deptId){ alert('請先在「先選部門」選一個部門。'); return; }
    var sub = onlyDept ? deptSubtreeIds(deptId) : null, add = 0;
    ATT.forEach(function(a){
        var id = String(a.user_id);
        if (sub){ var p = personById(id); if (!p || !personPostIn(p, sub)) return; }
        if (PICK.ids.indexOf(id)<0){ PICK.ids.push(id); add++; }
    });
    renderPick();
    if (!add) alert('沒有可新增的人員（可能都已選取）。');
}
function pickClearAll(){
    if (!PICK) return;
    PICK.ids = PICK.ids.filter(function(id){ return PICK.locked.indexOf(String(id))>=0; });
    renderPick();
}
function pickToggle(id){
    if (!PICK) return;
    id = String(id);
    var i = PICK.ids.indexOf(id);
    if (i>=0){
        if (PICK.locked.indexOf(id)>=0){ alert('此對象已經回簽完成，不可移除。'); return; }
        PICK.ids.splice(i,1);
    } else PICK.ids.push(id);
    renderPick();
}
$(document).on('change', '#pickDept', renderPick);
$(document).on('input', '#pickKw', renderPick);
$(document).on('click', '#pickList .pick-row', function(e){
    e.preventDefault();                                  // label 內的 checkbox 由 renderPick 重畫決定勾選狀態
    if (!$(this).hasClass('lock')) pickToggle($(this).data('id'));
});
function pickConfirm(){
    if (!PICK) return;
    var apply = PICK.apply, ids = PICK.ids.slice();
    closeMask('pickMask');
    if (apply) apply(ids);
}

/* 儲存格內的顯示：已選標籤（可直接按 × 移除）＋一顆開啟挑選跳窗的按鈕 */
function ownerCellHtml(kind,i,mode,ids){
    var tags = '';
    ids.forEach(function(id){
        if (mode==='user'){
            var p=personById(id); if(!p) return;
            tags += '<span class="tg" title="'+esc(personPostsText(p))+'">'+esc(p.user_cname)
                  + '<i class="fa fa-times" onclick="ownerCellDel(\''+kind+'\','+i+',\''+mode+'\',\''+id+'\')"></i></span>';
        } else {
            var d=deptById(id); if(!d) return;
            tags += '<span class="tg">'+esc(d.name)
                  + '<i class="fa fa-times" onclick="ownerCellDel(\''+kind+'\','+i+',\''+mode+'\',\''+id+'\')"></i></span>';
        }
    });
    return '<div class="own-cell">' + (tags || '<span style="font-size:11px;color:#b0a390;">尚未指定</span>')
         + '<button type="button" class="own-btn" style="margin-top:3px;" onclick="openOwnerPick(\''+kind+'\','+i+',\''+mode+'\')">'
         + '<i class="fa fa-plus"></i> ' + (mode==='user'?'選擇人員':'選擇部門') + '</button></div>';
}
function ownerCellDel(kind,i,mode,id){
    var a = itemsArr(kind)[i]; if (!a) return;
    var key = mode==='user' ? 'owner_users' : 'owner_depts';
    a[key] = (a[key]||[]).filter(function(x){ return String(x)!==String(id); });
    renderItems(kind);
}
function openOwnerPick(kind,i,mode){
    var a = itemsArr(kind)[i]; if (!a) return;
    var key = mode==='user' ? 'owner_users' : 'owner_depts';
    openPick({mode:mode, ids:(a[key]||[]).map(String), apply:function(ids){
        var b = itemsArr(kind)[i]; if (!b) return;
        b[key] = ids;
        renderItems(kind);
    }});
}
function userPickHtml(kind,i,ids){ return ownerCellHtml(kind,i,'user',ids); }
function deptPickHtml(kind,i,ids){ return ownerCellHtml(kind,i,'dept',ids); }

/* 出貨目標達成率快照：內容與 Shipping_Analysis_new.php 的「月份出貨KPI週報」完全相同(4週明細+合計+大額前三名)，
   共用同一份 kpi_lib.php 算出的資料結構，畫面/檢視/列印三處都呼叫這支 kpiReportHtml() 產生內容，避免各刻一份對不起來。 */
function kpiReportHtml(k){
    var rows = (k.weeks||[]).map(function(w){
        var chg = (w.change_rate===null || w.change_rate===undefined) ? '—' : ((w.change_rate>=0?'▲':'▼')+Math.abs(w.change_rate)+'%');
        return '<tr><td>W'+w.no+'　'+dispDate(w.start)+'~'+dispDate(w.end)+'</td>'
             + '<td>'+w.week_target.toLocaleString()+'</td>'
             + '<td>'+w.order_amount.toLocaleString()+'</td><td>'+w.order_rate+'%</td>'
             + '<td>'+w.ship_amount.toLocaleString()+'</td><td>'+w.return_amount.toLocaleString()+'</td>'
             + '<td>'+w.revenue.toLocaleString()+'</td><td>'+w.cum_revenue.toLocaleString()+'</td>'
             + '<td><b>'+w.revenue_rate+'%</b></td><td>'+chg+'</td></tr>';
    }).join('');
    var t = k.totals || {};
    var totalRow = '<tr class="kpi-total-row"><td>合計</td><td>'+(t.cum_target||0).toLocaleString()+'</td>'
        + '<td>'+(t.order_amount||0).toLocaleString()+'</td><td>'+(t.order_rate||0)+'%</td>'
        + '<td>'+(t.ship_amount||0).toLocaleString()+'</td><td>'+(t.return_amount||0).toLocaleString()+'</td>'
        + '<td>'+(t.revenue||0).toLocaleString()+'</td><td>—</td><td>'+(t.revenue_rate||0)+'%</td><td>—</td></tr>';
    function top3(list, label, color){
        if (!list || !list.length) return '';
        var r = list.map(function(x,i){
            var d = x.Order_date || x.date || '';
            return '<tr><td>'+(i+1)+'</td><td>'+dispDate(d)+'</td><td>'+esc(x.Client_name||'')+'</td><td>'+esc(x.Product_id||'')+'</td><td style="text-align:right;">'+Number(x.amount).toLocaleString()+'</td></tr>';
        }).join('');
        return '<div class="kpi-top3" style="border-left:3px solid '+color+';">'
             + '<div class="kpi-top3-tt" style="color:'+color+';">'+label+'</div>'
             + '<table class="kpi-top3-tbl"><tr><th>NO</th><th>日期</th><th>客戶</th><th>料號</th><th>金額</th></tr>'+r+'</table></div>';
    }
    return '<div class="kpi-meta"><b>帳款月：</b>'+esc(k.billing_start)+' ~ '+esc(k.billing_end)
        + '　<b>資料基準日：</b>'+esc(META.today||'')
        + (k.ship_latest ? ('　<b>出貨單最新日期：</b>'+esc(k.ship_latest)) : '')
        + (k.return_latest ? ('　<b>退貨單最新日期：</b>'+esc(k.return_latest)) : '') + '</div>'
        + '<table class="kpi-week-tbl"><tr><th>週別／期間</th><th>期目標</th><th title="依【訂單交期】計算（不是訂單日期）：\n統計訂單追蹤中交期落在該週期內的訂單，金額＝數量×單價。\n未填單價（單價為0）的訂單不計入，狀態為「已結案」的訂單也不計入。" style="cursor:help;">接單金額</th><th>接單達成率</th>'
        + '<th>出貨金額</th><th>退貨金額</th><th>當期營收</th><th>累計營收</th><th>目標達成率</th><th>與上月同週</th></tr>'
        + rows + totalRow + '</table>'
        + '<div class="kpi-top3-wrap">'
        + top3(k.top_ship, '出貨大額前三名', '#3498db') + top3(k.top_order, '訂單大額前三名', '#27ae60') + top3(k.top_return, '退貨大額前三名', '#e74c3c')
        + '</div>';
}
function kpiCss(){
    return '.kpi-meta{font-size:12px;margin-bottom:4px;}'
        + '.kpi-week-tbl{width:100%;border-collapse:collapse;font-size:11.5px;}'
        + '.kpi-week-tbl th,.kpi-week-tbl td{border:1px solid #999;padding:4px 6px;text-align:center;}'
        + '.kpi-total-row{font-weight:bold;background:#FFF3DE;}'
        + '.kpi-top3-wrap{display:flex;gap:10px;margin-top:8px;flex-wrap:wrap;}'
        + '.kpi-top3{flex:1 1 220px;padding-left:6px;}'
        + '.kpi-top3-tt{font-weight:bold;font-size:12px;margin-bottom:3px;}'
        + '.kpi-top3-tbl{width:100%;border-collapse:collapse;font-size:11px;}'
        + '.kpi-top3-tbl th,.kpi-top3-tbl td{border:1px solid #999;padding:3px 5px;text-align:center;}';
}
function renderKpiBox(){
    var h = '';
    if (KPI_SNAP) {
        h += '<div class="kpi-box">' + kpiReportHtml(KPI_SNAP)
           + '<div style="margin-top:6px;"><button type="button" class="b-att wt" onclick="kpiRemove()"><i class="fa fa-times"></i> 移除</button></div></div>';
    } else {
        h += '<button type="button" class="b-att" onclick="kpiInsert()"><i class="fa fa-line-chart"></i> 插入本月出貨目標達成率</button>'
           + '<span style="font-size:11.5px;color:#8a6d45;margin-left:8px;">會先確認出貨資料已更新至前一個工作天，未達標會提示，不會插入不完整的數字。</span>';
    }
    $('#kpiBox').html(h);
}
function kpiInsert(){
    if (!EDIT_ID){ alert('請先「存草稿」建立會議記錄後再插入'); return; }
    $.post(API, {action:'kpi_insert', meeting_id:EDIT_ID}, function(res){
        if (!res.ok){ alert(res.error||'插入失敗'); return; }
        KPI_SNAP = res.snapshot; renderKpiBox();
    }, 'json').fail(function(x){ alert(x.responseJSON&&x.responseJSON.error || '插入失敗'); });
}
function kpiRemove(){
    if (!EDIT_ID) { KPI_SNAP = null; renderKpiBox(); return; }
    $.post(API, {action:'kpi_remove', meeting_id:EDIT_ID}, function(res){
        if (!res.ok){ alert(res.error||'移除失敗'); return; }
        KPI_SNAP = null; renderKpiBox();
    }, 'json');
}
/* 已完成核准(done)後插入/更新出貨目標達成率(檢視畫面用，非編輯表單)：一般人會清空簽核改回草稿，超級管理員維持已核准。 */
function mrAttachImportAfterDone(mid){
    if (!confirm(META.is_superadmin
        ? '要匯入管審附件資料嗎？系統會依會議日期把相關資料各產生一份 PDF 附件（約十幾秒）。\n超級管理員身分：將維持已核准狀態，不需重新送審。'
        : '要匯入管審附件資料嗎？系統會依會議日期把相關資料各產生一份 PDF 附件（約十幾秒）。\n此會議記錄已完成核准，匯入後會清空目前簽核紀錄、改回草稿狀態，需要重新送出取得主席／總經理簽章。')) return;
    var $b = $('button[onclick^="mrAttachImportAfterDone"]').prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> 產生中，請稍候…');
    $.post(API, {action:'mr_attach_import', meeting_id:mid}, function(res){
        if (!res.ok){ $b.prop('disabled', false); alert(res.error||'匯入失敗'); return; }
        alert('已匯入 ' + (res.files||[]).length + ' 份附件' + ((res.failed||[]).length ? '（轉檔失敗：' + res.failed.join('、') + '）' : '') + ((res.skipped||[]).length ? '（沒有資料未產生：' + res.skipped.join('、') + '）' : '') + (res.removed ? '，已取代上一次系統產生的 ' + res.removed + ' 份' : '') + '。' + (res.reset_note ? '\n\n' + res.reset_note : ''));
        openView(mid); loadList();
    }, 'json').fail(function(x){ $b.prop('disabled', false); alert('匯入失敗：' + (x.responseJSON && x.responseJSON.error || x.status)); });
}
function kpiInsertAfterDone(mid){
    if (!confirm(META.is_superadmin
        ? '確定要插入/更新出貨目標達成率？（超級管理員身分：將維持已核准狀態，不需重新送審）'
        : '確定要插入/更新出貨目標達成率？此會議記錄已完成核准，插入後會清空目前簽核紀錄、改回草稿狀態，需要重新送出取得主席／總經理簽章。')) return;
    $.post(API, {action:'kpi_insert', meeting_id:mid}, function(res){
        if (!res.ok){ alert(res.error||'插入失敗'); return; }
        if (res.reset_note) alert(res.reset_note);
        openView(mid); loadList();
    }, 'json').fail(function(x){ alert(x.responseJSON&&x.responseJSON.error || '插入失敗'); });
}

/* 未存檔偵測／存檔時間提示(2026-10-19)：以「目前表單內容的簽名」與上次存檔(或開啟)時比對 */
var ED_BASE = '', ED_SAVED_AT = '', ED_DIRTY = false;
function edSig(){
    var p = gatherPayload(); delete p.meeting_id; delete p.action; delete p.tpl_id;
    return JSON.stringify(p);
}
function edNow(){
    var d = new Date(), z = function(n){ return (n<10?'0':'')+n; };
    return d.getFullYear()+'.'+z(d.getMonth()+1)+'.'+z(d.getDate())+' '+z(d.getHours())+':'+z(d.getMinutes())+':'+z(d.getSeconds());
}
function edRenderState(){
    var h;
    if (ED_DIRTY) h = '<b style="color:#DD5138;font-size:15px;">● 尚有未存檔的變更</b>' + (ED_SAVED_AT ? '　<span style="color:#DD5138;font-size:13px;">上次存檔：'+ED_SAVED_AT+'</span>' : '');
    else if (ED_SAVED_AT) h = '<b style="color:#2E8B3D;font-size:15px;">✔ 已於 '+ED_SAVED_AT+' 存檔</b>';
    else h = '<span>尚未修改</span>';
    if (ED_AUTO_ERR) h += '　<b style="color:#DD5138;font-size:12px;">'+esc(ED_AUTO_ERR)+'</b>';
    else if (ED_DIRTY && !ED_NOTICE_MODE) h += '　<span style="font-size:12px;">（停止輸入後會自動存成草稿）</span>';
    $('#edSaveState').html(h);
}
function edMarkClean(){ ED_BASE = edSig(); ED_DIRTY = false; edRenderState(); }
function edCheckDirty(){
    if ($('#edMask').css('display') === 'none') return;
    var d = edSig() !== ED_BASE;
    if (d !== ED_DIRTY){ ED_DIRTY = d; edRenderState(); }
    if (d) edAutoSchedule();
}
/* 自動存草稿（2026-12-14 使用者要求：新增/編輯會議紀錄有修改就自動存檔）。
   停止修改 1.5 秒後靜默存成草稿，不關窗、不重畫畫面（不會打斷輸入）；通知單模式（基本資料不齊）不自動存。
   存檔後只把後端重發的 item_id 對回畫面項目（item_id 每次存檔都會重編，不對回去下次存檔會當成新項目）。 */
var ED_AUTO_TIMER = null, ED_AUTO_BUSY = false, ED_AUTO_ERR = '';
function edAutoSchedule(){
    if (ED_AUTO_TIMER || ED_NOTICE_MODE) return;
    ED_AUTO_TIMER = setTimeout(function(){ ED_AUTO_TIMER = null; edAutoSave(); }, 1500);
}
function edAutoSave(cb){
    cb = cb || function(){};
    if ($('#edMask').css('display') === 'none' || ED_NOTICE_MODE || !ED_DIRTY){ cb(!ED_DIRTY); return; }
    if (ED_AUTO_BUSY){ setTimeout(function(){ edAutoSave(cb); }, 600); return; }
    if (!$.trim($('#edSubject').val()) || !$('#edDate').val() || !edTimeValidate()){ cb(false); return; }
    ED_AUTO_BUSY = true;
    var payload = gatherPayload(), sent = edSig(), wasNew = !EDIT_ID && TPL_ID > 0 && mrIsMr();
    $.post(API, payload, function(res){
        if (!res.ok){ ED_AUTO_BUSY = false; ED_AUTO_ERR = res.error || '自動存檔失敗'; edRenderState(); cb(false); return; }
        EDIT_ID = res.meeting_id; TEMP_ATTACH_IDS = []; ED_AUTO_ERR = '';
        $.getJSON(API, {action:'get_detail', meeting_id:EDIT_ID}, function(d){
            if (d && d.ok) {
                var by = {announce:[], directive:[], general:[]};
                (d.items||[]).forEach(function(it){ if (by[it.kind]) by[it.kind].push(+it.item_id); });
                [['announce',ITEMS_A],['directive',ITEMS_D],['general',ITEMS_G]].forEach(function(p){
                    p[1].forEach(function(row, i){ if (by[p[0]][i]) row.item_id = by[p[0]][i]; });
                });
            }
        }).always(function(){
            ED_SAVED_AT = edNow();
            if (edSig().replace(/"item_id":\d+,?/g,'') === sent.replace(/"item_id":\d+,?/g,'')) edMarkClean();
            else edRenderState();
            ED_AUTO_BUSY = false; loadList();
            if (wasNew) mrAttachImportAuto(EDIT_ID);
            cb(true);
        });
    }, 'json').fail(function(x){
        ED_AUTO_BUSY = false; ED_AUTO_ERR = '自動存檔失敗：' + ((x.responseJSON&&x.responseJSON.error)||('HTTP '+x.status)); edRenderState(); cb(false);
    });
}
/* 出席人員旁的「簽章」鈕：快速跳窗看出席人員／簽到（先把尚未存的修改自動存好再開） */
function edOpenSign(){
    if (!EDIT_ID && (!$.trim($('#edSubject').val()) || !$('#edDate').val())){ alert('請先填會議主題與日期，系統會自動存成草稿後再顯示簽到畫面。'); return; }
    edAutoSave(function(ok){
        if (!EDIT_ID){ alert('尚未能存檔，請先修正欄位錯誤。'); return; }
        openView(EDIT_ID);
    });
}
function edClose(){
    edCheckDirty();
    if (ED_DIRTY && !confirm('有尚未存檔的變更，確定要關閉嗎？\n（關閉後這些變更會遺失；可按「取消」回去先存草稿）')) return;
    closeMask('edMask');
}
$(document).on('input change keyup click', '#edMask', function(){ setTimeout(edCheckDirty, 50); });
setInterval(edCheckDirty, 1000);
window.addEventListener('beforeunload', function(e){
    if ($('#edMask').css('display') !== 'none' && ED_DIRTY){ e.preventDefault(); e.returnValue = ''; }
});
/* 存草稿／送出 */
function gatherPayload(){
    return {
        action:'save', meeting_id: EDIT_ID, subject: $('#edSubject').val(), meeting_date: $('#edDate').val(),
        start_time: $('#edStart').val(), end_time: $('#edEnd').val(), location: $('#edLoc').val(),
        chair_user_id: $('#edChair').val(), recorder_name: $('#edRecorder').val(),
        cal_event_id: EDIT_ID ? 0 : (CAL_PICK_ID||0),   // 從行事曆帶入的來源事件（存檔後後端會回寫行事曆時間／出席人員）
        tpl_id: EDIT_ID ? 0 : TPL_ID, mr_waive: JSON.stringify(MR_WAIVE),
        attendees: JSON.stringify(ATT),
        discussion_json: JSON.stringify(DISC.filter(function(r){ return $.trim(r.content||'')!==''; })),
        mr_summary: mrIsMr() ? JSON.stringify(MR_SUM) : undefined,   // 沒送＝後端不動；非管理審查會議不送
        items: JSON.stringify(ITEMS_A.map(function(it){ return $.extend({kind:'announce'}, it); })
                    .concat(ITEMS_D.map(function(it){ return $.extend({kind:'directive'}, it); }))
                    .concat(ITEMS_G.map(function(it){ return $.extend({kind:'general'}, it); }))),
        temp_attach_ids: TEMP_ATTACH_IDS.join(',')
    };
}
/* ---------- 附件（手動輸入類型/說明，草稿階段先暫存 meeting_id=0，存檔時轉正） ---------- */
function renderEdAttach(){
    var h='';
    (EDIT_ATTACHES||[]).forEach(function(a){
        h+='<div style="display:flex;gap:8px;align-items:center;border-bottom:1px dashed #EADFC8;padding:3px 0;">';
        h+=a.exists?'<a href="'+API+'?action=download_attach&attach_id='+a.attach_id+'" target="_blank" style="color:#b5762a;flex:1;">📄 '+esc(a.original_name||'')+'</a>'
                   :'<span style="color:#c9bda9;text-decoration:line-through;flex:1;">📄 '+esc(a.original_name||'')+'(檔案不存在)</span>';
        h+='<span style="color:#8a6d45;font-size:11px;">'+esc(a.attach_type||'')+'　'+esc(a.created_by_name||'')+'</span>';
        h+='<span class="att-del" style="cursor:pointer;" onclick="edDelAttach('+a.attach_id+')"><i class="fa fa-trash"></i></span></div>';
    });
    $('#edAttachList').html(h||'<span style="color:#8a6d45;">尚無附件</span>');
}
function edUploadAttach(){
    var f=document.getElementById('edAttachFile');
    if(!f.files.length){ alert('請選擇檔案'); return; }
    var fd=new FormData();
    fd.append('action','attach_upload'); fd.append('meeting_id', EDIT_ID||0);
    fd.append('attach_type', $('#edAttachType').val()); fd.append('file', f.files[0]);
    $.ajax({url:API,method:'POST',data:fd,processData:false,contentType:false,dataType:'json'})
     .done(function(res){
        if(!res.ok){ alert(res.error||'上傳失敗'); return; }
        if (!EDIT_ID) TEMP_ATTACH_IDS.push(res.attach_id);
        EDIT_ATTACHES.push({attach_id:res.attach_id, original_name:f.files[0].name, attach_type:$('#edAttachType').val(), exists:true, created_by_name:META.uname});
        f.value=''; $('#edAttachType').val(''); renderEdAttach();
     })
     .fail(function(x){ alert('上傳失敗：'+(x.responseJSON&&x.responseJSON.error||x.status)); });
}
function edDelAttach(aid){
    if(!confirm('刪除此附件？')) return;
    $.post(API,{action:'attach_delete',attach_id:aid},function(res){
        if(!res.ok){ alert(res.error||'刪除失敗'); return; }
        EDIT_ATTACHES = EDIT_ATTACHES.filter(function(a){ return a.attach_id!==aid; });
        TEMP_ATTACH_IDS = TEMP_ATTACH_IDS.filter(function(x){ return x!==aid; });
        renderEdAttach();
    },'json');
}
/* 送簽核：一律用 .fail() 接住後端擋下的驗證錯誤(如尚未全部簽到/負責人尚未確認)，避免點下去沒有任何反應。
   2026-08-10改版(使用者明確要求恢復)：負責部門/指定人員全部確認回簽前，後端會擋下不給真的送交主席簽核，
   請改呼叫 notifyPendingItems() 通知對方回覆，全部確認完成後才能送出。 */
function submitMeeting(id, cb){
    $.post(API, {action:'submit', meeting_id:id}, function(r2){
        if (!r2.ok){ cb(false, r2.error||'送出失敗'); return; }
        cb(true, '已送出，已通知主席確認簽章。');
    }, 'json').fail(function(x){ cb(false, (x.responseJSON&&x.responseJSON.error)||('連線失敗(HTTP '+x.status+')')); });
}
/* 存檔並通知：只發通知請負責部門/指定人員回覆確認，不送交主席簽核(2026-08-10使用者明確要求：負責單位/人員
   還沒確認與回覆前不應送主席簽核)。已全部確認完成或已經有通知還在等回覆的項目後端會自動略過，不會重複灌通知。 */
function notifyPendingItems(id, cb){
    $.post(API, {action:'notify_pending_items', meeting_id:id}, function(r2){
        if (!r2.ok){ cb(false, r2.error||'通知失敗'); return; }
        cb(true, r2.notified_items
            ? ('已通知 '+r2.notified_items+' 項負責部門／指定人員回覆確認，待對方回覆確認後即可送出主席簽核。')
            : '已儲存（目前沒有需要通知的項目，或先前的通知都還在等待回覆中）。');
    }, 'json').fail(function(x){ cb(false, (x.responseJSON&&x.responseJSON.error)||('連線失敗(HTTP '+x.status+')')); });
}
function saveDraft(thenSubmit){
    if (!$.trim($('#edSubject').val())){ setErr($('#edSubject'),'errEdSubject','請輸入會議主題'); return; }
    setErr($('#edSubject'),'errEdSubject','');
    if (!$('#edDate').val()){ setErr($('#edDate'),'errEdDate','請選擇會議日期'); return; }
    setErr($('#edDate'),'errEdDate','');
    if (!edTimeValidate()){ alert('時間欄位有誤，請先修正'); return; }
    if (thenSubmit && !ED_NOTICE_MODE && mrIsMr() && MR_CL && MR_MISSING > 0 &&
        !confirm('2-GM-05 管理審查條文還有 ' + MR_MISSING + ' 條沒有列入會議內容（見上方「管理審查條文檢查」）。\n\n管理審查要審查完整的輸入、做成完整的輸出決議；仍要送出嗎？（也可先存草稿，補齊再送）')) return;
    if (thenSubmit && !$('#edChair').val()){ alert(ED_NOTICE_MODE ? '通知單一定要有主席（主席確認那一格的章），請先在出席人員內指定' : '送出前請先指定主席'); return; }
    if (thenSubmit && !ATT.length){ alert(ED_NOTICE_MODE ? '請先加入出席人員（通知單要印出席人員，也要靠這份名單發通知）' : '送出前請先加入出席人員'); return; }
    /* 通知單模式：存好會議基本資料就好，**不要**走「送出主席簽核」那條路（那是會議記錄的簽核，
       開會前根本還沒有記錄內容可簽）；存完直接把通知單畫面接著打開讓使用者填通知日期與要項。 */
    if (ED_NOTICE_MODE) {
        var nMiss = [];
        if (!$('#edStart').val()) nMiss.push('開始時間');
        if (!$('#edEnd').val()) nMiss.push('結束時間');
        if (!$.trim($('#edLoc').val())) nMiss.push('會議地點');
        if (nMiss.length){ alert('通知單上要印出這幾欄，請先補齊：' + nMiss.join('、')); return; }
        $.post(API, gatherPayload(), function(res){
            if (!res.ok){ alert(res.error||'儲存失敗'); return; }
            closeMask('edMask'); loadList();
            openNotice(res.meeting_id);          // 接著開通知單畫面（通知日期會自動帶建議值）
        }, 'json').fail(function(x){ alert('儲存失敗：'+(x.responseJSON&&x.responseJSON.error||x.status)); });
        return;
    }
    // 沒指定負責人／負責部門的項目不可送出(2026-09-16 使用者回報)：那種項目不會通知任何人、也不會有人
    // 簽名，卻能一路送到主席簽核，紙本上就是一格空白。後端 meeting_items_missing_owner() 會再擋一次。
    // 日期／開始時間／結束時間／地點是送出前的必填欄位（2026-09-16 使用者明確要求）：
    // 草稿階段可以先空著慢慢補，但送出＝這份紀錄要進 AS9100 品質紀錄，表頭不可以有空格。
    // 逐欄標紅並寫出原因（不是丟一句「資料有誤」），後端 meeting_head_missing() 會再擋一次。
    if (thenSubmit) {
        var headMiss = false;
        headMiss = !setErr($('#edDate'),'errEdDate', $('#edDate').val() ? '' : '送出前必填：請選擇會議日期') || headMiss;
        headMiss = !setErr($('#edStart'),'errEdStart', $.trim($('#edStart').val()) ? '' : '送出前必填：請輸入開始時間') || headMiss;
        headMiss = !setErr($('#edEnd'),'errEdEnd', $.trim($('#edEnd').val()) ? '' : '送出前必填：請輸入結束時間') || headMiss;
        headMiss = !setErr($('#edLoc'),'errEdLoc', $.trim($('#edLoc').val()) ? '' : '送出前必填：請輸入會議地點') || headMiss;
        if (headMiss) { alert('送出前，會議日期、開始時間、結束時間、地點都必須填寫（已在欄位下方標示）。'); return; }
        var blankItems = [].concat(ITEMS_D, ITEMS_G, ITEMS_A).filter(function(it){ return /【待填[：:][^】]*】/.test(it.content||''); });
        if (blankItems.length) {
            alert('下列項目還有【待填：…】的內容沒有填寫，請先填入再送出：\n\n' + blankItems.map(function(it){ return '・'+String(it.content).replace(/\s+/g,' ').substr(0,30)+'…'; }).join('\n'));
            return;
        }
        if (mrIsMr()) {
            var sumMiss = mrSumMissing();
            if (sumMiss.length) {
                mrSumRender(true);
                alert('管理審查會議送出前，「管理審查結果摘要」5 個問題都要回答，尚未填寫：\n\n' + sumMiss.map(function(q){ return '・' + q; }).join('\n'));
                $('#edSecSum')[0].scrollIntoView({block:'center'});
                return;
            }
        }
        var miss = mtReadiness().noOwner;
        if (miss.length) {
            alert('下列項目尚未指定負責人／負責部門，請先指定後再送出：\n\n' + miss.join('\n')
                  + '\n\n（宣布事項不需要負責人；若這幾項本來就只是宣布，請改建在「宣布事項」表格）');
            renderItems('directive'); renderItems('general');   // 重畫讓紅框標示出來
            return;
        }
    }
    var savePayload = gatherPayload();
    if (thenSubmit) savePayload.allow_auto_submit = 1;   // 按「存草稿」絕不可被自動送簽核，只有「存檔並送出」才允許
    $.post(API, savePayload, function(res){
        if (!res.ok){ alert(res.error||'儲存失敗'); return; }
        var wasNewFromTpl = !EDIT_ID && TPL_ID > 0 && mrIsMr();   // 套管審範本新建的會議，第一次存檔後自動匯入管審附件
        EDIT_ID = res.meeting_id;
        // 這次存檔剛好把最後一個條件補齊(通常是指定主席)，後端已自動送出主席簽核——
        // 就不要再走 submitMeeting，否則會被擋「此會議記錄已送出過」
        if (res.auto_submitted){ alert('已儲存。出席簽到與負責部門回簽都已完成，系統已自動送出主席簽核。'); closeMask('edMask'); loadList(); return; }
        if (!thenSubmit){
            // 存草稿不關閉(2026-10-19 使用者要求)：重新載入伺服器上的內容(新項目才拿得到 item_id)，並顯示存檔時間
            ED_SAVED_AT = edNow(); loadList(); TEMP_ATTACH_IDS = [];
            openEdit(EDIT_ID, true);
            if (wasNewFromTpl) mrAttachImportAuto(EDIT_ID);
            return;
        }
        var rdy = mtReadiness();
        var doIt = (rdy.allSigned && rdy.pending>0) ? notifyPendingItems : submitMeeting;
        doIt(EDIT_ID, function(ok, msg){
            if (!ok){ alert('草稿已存，但處理失敗：'+msg); closeMask('edMask'); loadList(); return; }
            alert(msg); closeMask('edMask'); loadList();
        });
    }, 'json').fail(function(x){ alert('儲存失敗：'+(x.responseJSON&&x.responseJSON.error||x.status)); });
}

/* ---------- 檢視／簽到／簽核／確認 ---------- */
var VIEW = null;
function openView(id){
    $.getJSON(API, {action:'get_detail', meeting_id:id}, function(res){
        if (!res.ok){ alert(res.error||'載入失敗'); return; }
        VIEW = res;
        mtSyncYear(res.meeting.meeting_date);   // 同上：檢視舊年度的會議時清單年度要跟著切
        $('#viewTitle').text(res.meeting.subject);
        $('#viewBody').html(viewHtml(res));
        var canPrint = !!res.meeting.can_print;
        $('#btnPrintBlank,#btnPrintRecord').toggle(canPrint);
        $('#btnPrintKpi').toggle(canPrint && !!res.meeting.kpi_snapshot_json);
        var allSigned = (res.attendees||[]).length>0 && (res.attendees||[]).every(function(a){ return +a.signed===1; });
        $('#btnPrintSignedSheet').toggle(canPrint && allSigned);
        openMask('viewMask');
    });
}
function viewHtml(res){
    var m = res.meeting, ext = false;
    var h = '<div class="kv"><b>主題：</b>'+esc(m.subject)+'　<b>日期：</b>'+dispDate(m.meeting_date)
        + (m.start_time?('　<b>時間：</b>'+esc(m.start_time)+(m.end_time?'~'+esc(m.end_time):'')):'')
        + '　<b>地點：</b>'+esc(m.location||'—')+'</div>'
        + '<div class="kv"><b>主席：</b>'+esc(m.chair_name||'—')+'　<b>記錄：</b>'+esc(m.recorder_name||'')
        // 超級管理員更換記錄人員（2026-09-18 使用者明確要求，補舊資料用）：
        // **已完成核准的也要可以改**，所以這裡不看狀態，只看是不是超級管理員（後端另驗密碼）。
        + (META.is_superadmin ? ' <a href="javascript:void(0)" onclick="openRecorderPick()" style="font-size:11px;">[更換記錄人]</a>' : '')
        + '　<b>狀態：</b><span class="st-pill st-'+m.approval_status+'">'+(STATUS_LABEL[m.approval_status]||m.approval_status)+'</span></div>';

    h += '<h5>出席人員／簽到</h5><table><tr><th>部門</th><th>職稱</th><th>姓名</th><th>簽到</th></tr>';
    (res.attendees||[]).forEach(function(a){
        var signed = +a.signed === 1;
        h += '<tr data-uid="'+a.user_id+'"><td>'+attDeptCell(a)+'</td><td>'+attPosCell(a)+'</td>'
           + '<td>'+esc(a.user_name||'')+'</td>'
           + '<td>'+(signed ? '<span class="sign-ok">'+((window.EGStamp&&EGStamp.stamp)?EGStamp.stamp(a.user_name,dispDate(m.meeting_date),false,mStampSchema(),a.dept_name,a.position_name):'<i class="fa fa-check"></i>')
                + ' <span style="font-size:11px;" title="實際簽到時間(僅供稽核，蓋章日期一律採會議日期)">'+esc(String(a.signed_at||'').substr(0,16))+'</span>'
                + (META.is_superadmin?' <a href="javascript:void(0)" onclick="adminBackfillRow(\'attendee\','+a.att_id+')" style="font-size:11px;">[改日期/補簽]</a>':'')+'</span>'
                : '<span class="sign-row"><input type="text" autocomplete="off" name="sg_'+a.user_id+'_x" style="-webkit-text-security:disc;" placeholder="本人密碼，按Enter簽到" id="pw-'+a.user_id+'" data-eg-skip'
                  + ' onkeydown="if(event.key===\'Enter\'){event.preventDefault();signAttendee('+m.meeting_id+','+a.user_id+');}">'
                  + (META.is_superadmin?' <a href="javascript:void(0)" onclick="adminBackfillRow(\'attendee\','+a.att_id+')" style="font-size:11px;">[超管補簽]</a>':'')
                  + '</span>')+'</td></tr>';
    });
    h += '</table>';

    function itemsTable(kind, title) {
        var rows = (res.items||[]).filter(function(it){ return it.kind===kind; });
        if (!rows.length) return '';
        var t = '<h5>'+title+'</h5><table><tr><th>序</th><th>報告要點及決議事項</th><th>應完成日期</th><th>負責人/部門</th><th>確認簽名／回簽狀態</th><th>備註</th>'
              + (m.approval_status==='chair_done'||m.approval_status==='done' ? '<th>總經理意見</th>' : '') + '</tr>';
        // 回簽中可調整負責人(2026-09-01 使用者明確要求)：整張記錄雖然鎖定不可編輯，但這一項的負責部門／
        // 指定人員還是能增減——常有「這項其實不歸他管」或「還要再找一個部門一起確認」的情況，
        // 不必為了改一個人就整張撤回、讓已經回覆好的其他人重來一次。已回簽的一律不可移除(後端也擋)。
        var canAdjOwner = (m.approval_status==='notifying') && (+m.recorder_user_id===META.uid || PERMS.canAdmin);
        rows.forEach(function(it, idx){
            var deptNames = ownerDisplayText(it);
            // 沒指定負責人的項目一定要一眼看得出來（2026-09-16 使用者回報：沒選負責人也送得出去，
            // 紙本上那一格就是空白，事後沒人知道該找誰）；送出前端與後端都會擋，這裡負責講清楚是哪一項。
            var isNaOnly = !itemNeedsOwner(it) && !itemHasOwner(it);
            var noOwner = !itemHasOwner(it) && !isNaOnly;
            t += '<tr'+(noOwner?' style="background:#FBE3DC;"':'')+'><td>'+(idx+1)+'</td><td>'+esc(it.content).replace(/\n/g,'<br>')+'</td><td>'+(it.due_date?dispDate(it.due_date):'NA')+'</td>'
               + '<td>'+(noOwner ? '<span style="color:#DD5138;font-weight:bold;">⚠ 尚未指定負責人／負責部門</span>' : esc(deptNames||(isNaOnly?'—（僅宣布）':'—')))
               + (canAdjOwner ? '<br><a href="javascript:void(0)" style="font-size:11px;" onclick="openOwnerAdjust('+it.item_id+')">'
                                + '<i class="fa fa-pencil"></i> 調整負責人</a>' : '')
               + '</td>'
               + '<td>'+itemConfirmCellHtml(it)+'</td>'
               + '<td>'+esc(it.remark||'')+'</td>'
               + (m.approval_status==='chair_done'||m.approval_status==='done' ? '<td>'+esc(it.gm_comment||'')+'</td>' : '') + '</tr>';
        });
        return t + '</table>';
    }
    // 宣布事項(2026-09-16 使用者回報「狀態＝回簽中為什麼沒有顯示出宣布事項」)：這一區之前**從來沒有**被畫出來
    // ——不是因為狀態，而是檢視畫面只畫了 directive/general 兩種。宣布事項本來就沒有應完成日期／負責人／確認
    // 簽名欄(欄位與列印版 announceItemRows() 完全一致)，所以獨立一張表在最前面，跟紙本的排法相同。
    function announceTable(){
        var rows = (res.items||[]).filter(function(it){ return it.kind==='announce'; });
        if (!rows.length) return '';
        var t = '<h5>宣布事項</h5><table><tr><th style="width:40px;">序</th><th>宣布事項</th><th style="width:140px;">備註</th></tr>';
        rows.forEach(function(it, idx){
            t += '<tr><td>'+(idx+1)+'</td><td>'+esc(it.content).replace(/\n/g,'<br>')+'</td>'
               + '<td>'+esc(it.remark||'')+'</td></tr>';
        });
        return t + '</table>';
    }
    h += announceTable() + itemsTable('directive','上級指示要項') + itemsTable('general','會議要項');

    if (discParse(m).length) h += '<h5>討論過程紀錄</h5>' + discussionTableHtml(m, res.items);
    if (mrSumParse(m)) h += '<h5>管理審查結果摘要</h5>' + mrSumTableHtml(m);
    if ((res.attaches||[]).length) {   // 附件清單（原本檢視畫面看不到附件，只有編輯畫面才列）
        h += '<h5>附件</h5><div style="font-size:13px;line-height:1.9;">' + res.attaches.map(function(x){
            return x.exists ? '<div><a href="'+API+'?action=download_attach&attach_id='+x.attach_id+'" target="_blank" style="color:#b5762a;">📄 '+esc(x.original_name||'')+'</a>'
                              + (x.attach_type ? '<span style="color:#8a6d45;font-size:11px;margin-left:6px;">'+esc(x.attach_type)+'</span>' : '') + '</div>'
                            : '<div style="color:#c9bda9;text-decoration:line-through;">📄 '+esc(x.original_name||'')+'（檔案不存在）</div>';
        }).join('') + '</div>';
    }
    if (m.kpi_snapshot_json) {
        h += '<h5>出貨目標達成率</h5>' + kpiReportHtml(JSON.parse(m.kpi_snapshot_json));
    }
    // 已完成核准(done)後仍可插入/更新出貨目標達成率(2026-08-06使用者明確要求)：一般人插入後會清掉舊簽核改回草稿需重新送審；
    // 超級管理員插入後維持已核准狀態，不必重跑簽核。草稿/退回階段的插入按鈕在編輯畫面(renderKpiBox)，這裡只處理done之後的情況。
    if (m.approval_status==='done' && PERMS.canKpiInsert && (+m.recorder_user_id===META.uid || PERMS.canAdmin)) {
        h += '<div style="margin-top:8px;"><button type="button" class="b-att" onclick="kpiInsertAfterDone('+m.meeting_id+')"><i class="fa fa-line-chart"></i> '
           + (m.kpi_snapshot_json?'更新':'插入') + '出貨目標達成率</button>'
           + '<span style="font-size:11px;color:#8a6d45;margin-left:6px;">'
           + (META.is_superadmin ? '超級管理員身分：插入後維持已核准狀態，不需重新送審' : '插入後會清空目前簽核紀錄改回草稿，需重新送出取得簽章')
           + '</span></div>';
    }

    // 管理審查會議：已完成核准後也可匯入管審附件資料（比照上面的出貨目標達成率：超級管理員維持已核准，其他人重置為草稿）
    if (m.approval_status==='done' && /管理審查|管審/.test(m.subject||'') && PERMS.canEdit && (+m.recorder_user_id===META.uid || PERMS.canAdmin)) {
        h += '<div style="margin-top:8px;"><button type="button" class="b-att" onclick="mrAttachImportAfterDone('+m.meeting_id+')"><i class="fa fa-file-pdf-o"></i> 匯入管審附件資料（自動轉 PDF）</button>'
           + '<span style="font-size:11px;color:#8a6d45;margin-left:6px;">'
           + (META.is_superadmin ? '超級管理員身分：匯入後維持已核准狀態，不需重新送審' : '匯入後會清空目前簽核紀錄改回草稿，需重新送出取得簽章')
           + '；重複匯入會取代上一次系統產生的附件</span></div>';
    }

    // 回簽中鎖定提示(2026-08-10使用者明確要求)：存檔並通知後，內容鎖定不可編輯，直到負責人全部回覆確認
    // (自動解鎖，可以送簽核)或記錄人按撤回(解除鎖定改回可編輯草稿)。
    if (m.approval_status==='notifying') {
        h += '<div class="mt-hint">此會議記錄「存檔並通知」後正在回簽中，內容已鎖定無法編輯；待負責部門/指定人員全部回覆確認後即可送簽核，或按下方「撤回」解除鎖定修改內容。</div>';
    }
    // 送簽核／存檔並通知(2026-08-06使用者明確要求新增按鈕；2026-08-10使用者明確要求修正流程)：
    // 避免現場簽到/項目確認都在檢視畫面完成後，還要跳回編輯畫面才能送出。
    // 全部出席人員簽到才能操作；負責部門/指定人員若還沒全部確認回簽，只能「存檔並通知」（只發通知，
    // 不送交主席簽核）；全部確認完成後才會顯示「送簽核」真正送交主席簽核。
    if (m.can_edit) {
        var rdy = mtReadinessFromView(res);
        if (rdy.headMiss.length) {
            h += '<div class="mt-hint" style="color:#DD5138;border-color:#DD5138;">尚未填寫：<b>'
               + rdy.headMiss.map(esc).join('、') + '</b>。這幾欄是送出前的必填欄位，請按上方「編輯」補上後再送出。</div>';
        } else if (rdy.noOwner.length) {
            h += '<div class="mt-hint" style="color:#DD5138;border-color:#DD5138;">下列項目尚未指定負責人／負責部門，指定後才能送出（沒有負責人就不會有人收到通知、也不會有人簽名）：<br>'
               + rdy.noOwner.map(esc).join('<br>') + '<br>請按上方「編輯」補上。</div>';
        } else if (!rdy.allSigned) {
            h += '<div class="mt-hint">尚有出席人員未完成現場簽到，全部簽到後才能送出。</div>';
        } else {
            h += '<div style="margin-top:10px;">'
               + '<button type="button" class="b-att" onclick="viewSubmit('+m.meeting_id+','+(rdy.pending>0?1:0)+')">'
               + (rdy.pending>0 ? '<i class="fa fa-bullhorn"></i> 存檔並通知' : '<i class="fa fa-paper-plane"></i> 送簽核') + '</button>'
               + (rdy.pending>0 ? '<span style="font-size:11px;color:#8a6d45;margin-left:8px;">尚有 '+rdy.pending+' 項負責部門／指定人員未確認回簽，需全部確認後才能送交主席簽核。</span>' : '')
               + '</div>';
        }
    }

    // 主席／總經理簽核區
    if (m.approval_status==='submitted' && (+m.chair_signer_id===META.uid || PERMS.canAdmin)) {
        h += decideBoxHtml(m.meeting_id, 'chair', '主席確認簽章', false);
    } else if (m.approval_status==='chair_done' && (+m.gm_signer_id===META.uid || PERMS.canAdmin)) {
        h += decideBoxHtml(m.meeting_id, 'gm', '總經理確認簽章', true);
    }
    // 撤回：①「待主席簽章且尚未任何人簽核」②「回簽中」(存檔並通知後負責人尚未全部回覆)，記錄人本人或管理員可撤回。
    // 2026-08-10使用者明確要求：回簽中鎖定編輯，只有撤回才能解鎖修改內容(避免對方回覆的是已經被改掉的舊內容)。
    if ((m.approval_status==='submitted' || m.approval_status==='notifying') && (+m.recorder_user_id===META.uid || PERMS.canAdmin)) {
        h += '<div style="margin-top:10px;"><button type="button" class="b-att wt" style="color:#DD5138;border-color:#DD5138;" onclick="withdrawMeeting('+m.meeting_id+')"><i class="fa fa-reply"></i> '
           + (m.approval_status==='notifying' ? '撤回（解除鎖定，改回可編輯草稿）' : '撤回（送錯了/送早了，改回草稿）') + '</button></div>';
    }
    // 超級管理員：補齊/修改主席/總經理簽核日期＋一鍵補齊整場(2026-08-05使用者明確要求)
    if (META.is_superadmin) {
        h += '<div style="margin-top:12px;padding:8px;border:1px dashed #c9a06a;font-size:12px;">'
           + '<b>超級管理員工具</b>　'
           + '主席：'+(m.chair_approval?esc(m.chair_approval.approver_name||'')+'（'+esc(dispDate(m.chair_approval.decided_at)||'待簽')+'）':'（尚未送出）')
                + ' <a href="javascript:void(0)" onclick="adminBackfillRow(\'chair\',0)">[改日期/補簽]</a>'
           + '　總經理：'+(m.gm_approval?esc(m.gm_approval.approver_name||'')+'（'+esc(dispDate(m.gm_approval.decided_at)||'待簽')+'）':'（尚未送出）')
                + ' <a href="javascript:void(0)" onclick="adminBackfillRow(\'gm\',0)">[改日期/補簽]</a>'
           + '　<button type="button" class="b-att" onclick="adminBackfillAll()" style="margin-left:8px;"><i class="fa fa-magic"></i> 一鍵補齊全部簽章日期</button>'
           + '</div>';
    }
    return h;
}
/* 這一項有沒有指定負責人／負責部門（編輯畫面是陣列、檢視畫面是後端來的逗號字串，兩種資料型態都要認得）。
   **宣布事項不需要負責人**，呼叫端自己先排除。判定只有這一份，畫面標紅、擋送出、計算待回簽都用它。 */
/* 應完成日期=NA 的項目＝僅宣布，不需要負責人與回簽（編輯物件是 boolean、後端來的是 '1'/1） */
function itemNeedsOwner(it){ return !(it.due_na===true || +it.due_na===1); }
function itemHasOwner(it){
    function has(v){ return Array.isArray(v) ? v.length>0 : !!(v && String(v).trim()!==''); }
    return has(it.owner_depts) || has(it.owner_users);
}
/* 這張記錄裡「還沒指定負責人」的項目標籤（與後端 meeting_items_missing_owner() 同一套規則與措辭）。 */
function itemsMissingOwner(items){
    var seq = {}, out = [];
    (items||[]).forEach(function(it){
        if (it.kind==='announce') return;
        seq[it.kind] = (seq[it.kind]||0) + 1;
        if (itemHasOwner(it) || !itemNeedsOwner(it)) return;
        out.push((it.kind==='directive'?'上級指示要項':'會議要項') + '第 ' + seq[it.kind] + ' 項「'
                 + String(it.content||'').substr(0,20) + '」');
    });
    return out;
}
/* 表頭必填欄位（2026-09-16 使用者明確要求）：日期／開始時間／結束時間／地點，送出前一個都不能少。
   與後端 meeting_head_missing() 同一組欄位與措辭；草稿階段不檢查（可以先存著慢慢補）。 */
function meetingHeadMissing(m){
    var out = [];
    if (!m.meeting_date) out.push('會議日期');
    if (!String(m.start_time||'').trim()) out.push('開始時間');
    if (!String(m.end_time||'').trim()) out.push('結束時間');
    if (!String(m.location||'').trim()) out.push('地點');
    return out;
}
/* 檢視畫面用的送出就緒判斷：資料來自 get_detail 回傳的伺服器現況(比編輯畫面的 mtReadiness 準確，不會有前端暫存過期問題)。 */
function mtReadinessFromView(res){
    var atts = res.attendees||[];
    var allSigned = atts.length>0 && atts.every(function(a){ return +a.signed===1; });
    var pending = (res.items||[]).filter(function(it){ return it.kind!=='announce'; }).filter(function(it){
        if (!itemHasOwner(it)) return false;
        var slots = it.confirm_slots||[];
        return !(slots.length>0 && slots.every(function(s){ return s.signed; }));
    }).length;
    return {allSigned:allSigned, pending:pending, noOwner:itemsMissingOwner(res.items),
            headMiss:meetingHeadMissing(res.meeting||{})};
}
/* 檢視畫面直接送出(2026-08-06使用者明確要求)：內容已存檔，不需再gather表單，直接呼叫對應動作即可。
   hasPending=1 時只能存檔並通知(後端 submit 會擋下，不允許負責人未全部確認就送主席簽核)。 */
function viewSubmit(mid, hasPending){
    if (hasPending) {
        if (!confirm('目前仍有負責部門／指定人員尚未確認回簽，確定要（重新）通知相關人員嗎？\n（全部確認完成後才能送交主席簽核）')) return;
        notifyPendingItems(mid, function(ok, msg){
            if (!ok){ alert('通知失敗：'+msg); return; }
            alert(msg); refreshAfterChange(mid);
        });
        return;
    }
    if (!confirm('確定送出？送出後將鎖定內容，並通知主席確認簽章。')) return;
    submitMeeting(mid, function(ok, msg){
        if (!ok){ alert('送出失敗：'+msg); return; }
        alert(msg); closeMask('viewMask'); loadList();
    });
}
function withdrawMeeting(mid){
    if (!confirm('確定撤回？將取消目前尚未完成的簽核/回覆通知，退回可編輯草稿狀態；已經完成的簽到/確認簽名不會被清除。')) return;
    $.post(API, {action:'withdraw', meeting_id:mid}, function(res){
        if (!res.ok){ alert(res.error||'撤回失敗'); return; }
        alert('已撤回，改為可編輯草稿狀態。'); closeMask('viewMask'); loadList();
    }, 'json').fail(function(x){ alert(x.responseJSON&&x.responseJSON.error || '撤回失敗'); });
}
function decideBoxHtml(mid, level, title, withItemComments){
    var h = '<div class="decide-box"><b>'+title+'</b>';
    if (withItemComments) {
        h += '<div style="font-size:11.5px;color:#8a6d45;margin-top:4px;">可於上方各項目表格填寫個別意見，或在下方填整體意見後一併簽章。</div>';
    }
    h += '<textarea id="decideNote" placeholder="意見／退回原因（退回必填）"></textarea>'
       + '<div style="margin-top:6px;"><button type="button" class="b-att" onclick="decide('+mid+',\''+level+'\',\'approved\')"><i class="fa fa-check"></i> 確認簽章</button>'
       + ' <button type="button" class="b-att wt" style="color:#DD5138;border-color:#DD5138;" onclick="decide('+mid+',\''+level+'\',\'rejected\')"><i class="fa fa-undo"></i> 退回</button></div></div>';
    return h;
}
function signAttendee(mid, uidv){
    var pw = $('#pw-'+uidv).val();
    if (!pw){ alert('請輸入密碼'); return; }
    $.post(API, {action:'sign', meeting_id:mid, user_id:uidv, password:pw}, function(res){
        if (!res.ok){ alert(res.error||'簽到失敗'); $('#pw-'+uidv).val('').select(); return; }
        // 局部更新：不整個重繪(openView)避免打斷聚焦體驗，直接換掉該列＋自動蓋章＋跳到下一位未簽到欄位
        var att = (VIEW.attendees||[]).filter(function(a){ return String(a.user_id)===String(uidv); })[0];
        var nowStr = new Date().toISOString().slice(0,16).replace('T',' ');
        if (att) { att.signed = 1; att.signed_at = nowStr; }
        var stampHtml = (window.EGStamp && EGStamp.stamp) ? EGStamp.stamp(att?att.user_name:'', dispDate(VIEW.meeting.meeting_date), false, mStampSchema(), att?att.dept_name:'', att?att.position_name:'') : '<i class="fa fa-check"></i>';
        $('tr[data-uid="'+uidv+'"] td:last-child').html('<span class="sign-ok">'+stampHtml+' <span style="font-size:11px;">'+esc(nowStr)+'</span></span>');
        var next = (VIEW.attendees||[]).filter(function(a){ return !(+a.signed); })[0];
        if (next) setTimeout(function(){ $('#pw-'+next.user_id).focus(); }, 30);
        else if (res.auto_submitted){ alert('全員已簽到，負責部門回簽也都完成，系統已自動送出主席簽核。'); closeMask('viewMask'); loadList(); }
        else alert('全員已簽到');
    }, 'json').fail(function(x){ alert(x.responseJSON&&x.responseJSON.error || '簽到失敗'); $('#pw-'+uidv).val('').select(); });
}
/* 部門指派項目「確認簽名」(2026-08-05改版，使用者明確要求)：每個負責部門各一格簽名槽，該部門本次有出席的主管優先、
   沒主管出席才由代表簽(後端 meeting_item_required_signers 算出，前端不用自己挑人)；限被算出的那位本人現場輸入密碼確認
   (比照簽到表密碼驗證，避免共用裝置分不清是誰簽的)。負責部門本次完全沒人出席時無簽名槽，改走送出會議記錄時自動發出的
   通知系統回簽，狀態一併顯示在同一格內。 */
function slotTag(s){ return !s.is_manager ? '(代)' : ''; }
/* ---------- 回簽中調整負責人（2026-09-01 使用者明確要求） ----------
   只送出「這一項的負責人清單」，其餘欄位完全不碰，所以不必解除整張記錄的回簽中鎖定。
   已回簽的對象前端就不給移除鈕（後端 owner_adjust 用同一套判定再擋一次＝鐵律8，防止直打 API 繞過）。 */
var OADJ = null;
function openOwnerAdjust(itemId){
    if (!VIEW) return;
    var it = (VIEW.items||[]).filter(function(x){ return +x.item_id===+itemId; })[0];
    if (!it){ alert('找不到此項目，請重新整理後再試。'); return; }
    var users = it.owner_users ? String(it.owner_users).split(',').filter(Boolean) : [];
    var depts = users.length ? [] : (it.owner_depts ? String(it.owner_depts).split(',').filter(Boolean) : []);
    // 沒有任何負責人的項目：預設用部門模式讓使用者開始指派（後端在無負責人時兩種模式都收）
    var mode = users.length ? 'user' : 'dept';
    // 已回簽＝不可移除。指定人員模式比 user_id、部門模式比 dept_id，與後端同一套判定鍵。
    var locked = (it.confirm_slots||[]).filter(function(s){ return s.signed; })
                   .map(function(s){ return String(mode==='user' ? s.user_id : s.dept_id); });
    OADJ = {meeting_id:VIEW.meeting.meeting_id, item_id:+itemId, mode:mode,
            ids:(mode==='user'?users:depts).map(String), locked:locked};
    $('#oadjItem').html('<b>項目：</b>'+esc(String(it.content||'').substr(0,80))
        + '<br><b>模式：</b>'+(mode==='user'?'指定人員':'負責部門'));
    renderOwnerAdjust();
    openMask('ownerAdjMask');
}
function renderOwnerAdjust(){
    if (!OADJ) return;
    var isUser = OADJ.mode==='user', tags = '';
    OADJ.ids.forEach(function(id){
        var lock = OADJ.locked.indexOf(String(id))>=0, nm;
        if (isUser){ var p=personById(id); nm = p ? p.user_cname+(personMainPostText(p)?'（'+personMainPostText(p)+'）':'') : ('#'+id); }
        else { var d=deptById(id); nm = d ? d.name : ('#'+id); }
        tags += '<span class="tg"'+(lock?' style="background:#E7D2AE;" title="已回簽，不可移除"':'')+'>'
              + (lock?'✔ ':'')+esc(nm)
              + (lock?'':'<i class="fa fa-times" onclick="oadjDel(\''+id+'\')"></i>')+'</span>';
    });
    // 挑選一律走共用的 openPick() 跳窗（先選部門再選人），不要在這裡再刻一套下拉＝兩邊操作方式會不一樣
    $('#oadjBody').html('<label style="font-size:12px;">'+(isUser?'指定人員':'負責部門')+'</label>'
        + '<div class="pick-sel">' + (tags || '<span class="empty">尚未指定</span>') + '</div>'
        + '<button type="button" class="b-att wt" style="margin-top:6px;" onclick="oadjPick()">'
        + '<i class="fa fa-plus"></i> ' + (isUser?'選擇人員':'選擇部門') + '</button>');
}
function oadjPick(){
    if (!OADJ) return;
    openPick({mode:OADJ.mode, ids:OADJ.ids, locked:OADJ.locked, apply:function(ids){
        if (!OADJ) return;
        OADJ.ids = ids;
        renderOwnerAdjust();
    }});
}
function oadjDel(id){
    if (!OADJ) return;
    if (OADJ.locked.indexOf(String(id))>=0){ alert('此對象已經回簽完成，不可移除。\n\n若確實要改，請先按「撤回」解除鎖定後修改。'); return; }
    OADJ.ids = OADJ.ids.filter(function(x){ return String(x)!==String(id); });
    renderOwnerAdjust();
}
function ownerAdjustSave(){
    if (!OADJ) return;
    // 前端先擋一次（後端同規則再擋一次）：被移除的已回簽對象、以及「一個都沒留」的情況要問清楚
    var lost = OADJ.locked.filter(function(x){ return !OADJ.ids.some(function(y){ return String(y)===String(x); }); });
    if (lost.length){ alert('已回簽的對象不可移除，請重新加回後再儲存。'); return; }
    if (!OADJ.ids.length && !confirm('這一項將變成「沒有指定負責人」，不再需要任何人回簽。確定嗎？')) return;
    $.post(API, {action:'owner_adjust', meeting_id:OADJ.meeting_id, item_id:OADJ.item_id,
                 mode:OADJ.mode, ids:OADJ.ids.join(',')}, function(res){
        if (!res.ok){ alert(res.error||'調整失敗'); return; }
        closeMask('ownerAdjMask');
        var msg = '已更新負責人。';
        if (res.notified) msg += '\n已通知 '+res.notified+' 位新加入的負責人回簽。';
        if (res.auto_submitted) msg += '\n所有回簽與簽到都已完成，已自動送交主席確認簽章。';
        alert(msg);
        openView(OADJ.meeting_id); loadList();
    }, 'json');
}

/* 項目確認簽名要蓋的部門／職稱（2026-09-02 使用者回報「章跟上方簽到表不同」）：
   後端 stamp_dept/stamp_position 已優先取「這個人在本次出席名單上的部門/職稱」＝簽到表蓋章用的同兩個欄位，
   所以同一個人在兩處蓋出來的章會完全一樣。舊資料或後端沒帶時退回原本的欄位，不會變成空白。
   畫面與列印都呼叫這兩支，不要各自判斷（兩邊走鐘就會又出現一邊有部門一邊沒有的情況）。 */
function slotStampDept(s){ return (s.stamp_dept !== undefined && s.stamp_dept !== null && s.stamp_dept !== '') ? s.stamp_dept : (s.dept_name||''); }
function slotStampPos(s){ return (s.stamp_position !== undefined && s.stamp_position !== null && s.stamp_position !== '') ? s.stamp_position : (s.position_name||''); }
/* 畫面上的確認簽名欄：已回簽的人一多（產銷會議的指定人員實測有 11 位）整格會拉得很長，
   2026-09-02 使用者要求改成可收合——預設只顯示前 MR_CONFIRM_SHOW 顆章，其餘收起來按「展開」才出現。
   **只收合已回簽的**：尚未回簽的槽位還要輸入密碼簽名，收起來會變成找不到地方簽。
   收合是純 DOM 切換不重畫整個檢視畫面，展開狀態不會因為別處重新整理而跳掉。 */
var MR_CONFIRM_SHOW = 3;
function toggleConfirmMore(itemId, btn){
    var box = document.getElementById('cfMore' + itemId);
    if (!box) return;
    var open = box.style.display !== 'none';
    box.style.display = open ? 'none' : '';
    btn.innerHTML = open ? ('▸ 還有 ' + box.getAttribute('data-n') + ' 位，展開') : '▾ 收合';
}
function itemConfirmCellHtml(it){
    var slots = it.confirm_slots || [];
    var signedSeen = 0, inline = '', more = '', moreN = 0;
    // 指定人員模式（每位各一格）先講清楚規則與進度（2026-09-16 使用者回報「為什麼未回覆中只有康信銘有回簽欄」
    // ——因為只有他本次有出席、才能當場輸入密碼簽名，其餘的人一律走通知回簽，但畫面上完全看不出這個道理）。
    var isUserMode = slots.length>0 && slots.every(function(s){ return !s.dept_id; });
    if (isUserMode && slots.length > 1) {
        var doneN = slots.filter(function(s){ return s.signed; }).length;
        inline += '<div style="font-size:11px;color:#8a6d45;margin-bottom:3px;">指名 '+slots.length+' 位負責人，'
                + '<b>每一位都要各自回簽</b>（已完成 '+doneN+'／'+slots.length+'）</div>';
    }
    slots.forEach(function(s){
        var html;
        if (s.signed) {
            // 2026-08-06改版：實際簽名者不一定是系統原本挑出的那位代表(部門任一出席人員/主管透過通知回覆都算數)，
            // s.user_name 已是後端依 dept_id 比對出的實際簽名人；有 reply_content 代表是透過通知回覆完成，顯示在下方。
            // 2026-09-02修正：蓋章的部門/職稱一律走 slotStampDept/Pos()，不可直接用 s.dept_name
            // ——指定人員模式那個欄位是空的，章會變成只有姓名，跟上方簽到表的章長得不一樣（使用者回報）。
            html = '<div class="confirm-yes">'+((window.EGStamp&&EGStamp.stamp)?EGStamp.stamp(s.user_name, dispDate(s.confirmed_at), false, mStampSchema(), slotStampDept(s), slotStampPos(s)):esc(s.user_name))
                 + ' <span style="font-size:11px;">'+esc(s.dept_name||'')+slotTag(s)+'</span>'
                 + (META.is_superadmin?' <a href="javascript:void(0)" onclick="adminBackfillRow(\'item\','+it.item_id+','+(+s.user_id||0)+')" style="font-size:11px;">[改日期]</a>':'')+'</div>'
                 + (s.reply_content ? '<div style="font-size:11px;color:#5b3a1e;margin-top:2px;">💬 '+esc(s.reply_content)+'</div>' : '');
            signedSeen++;
            if (signedSeen > MR_CONFIRM_SHOW) { more += html; moreN++; return; }
            inline += html;
            return;
        }
        // can_sign_in_person=false：這個部門/指定人員本次沒有可現場輸入密碼的人(2026-08-10修正)，
        // 不畫密碼框(反正沒人能簽)，改顯示等待通知回覆的提示，實際狀態看下方 notify_targets/notify_preview。
        // 2026-09-16：**要寫明為什麼沒有簽名框**——現場密碼簽名只開放給「本次有出席」的人（沒出席的人
        // 不在現場，不可能當場輸入密碼），其餘一律走通知回簽；不講清楚就會像使用者問的「為什麼只有某某有回簽欄」。
        if (!s.can_sign_in_person) {
            inline += '<div style="font-size:11px;color:#8a6d45;">'
                    + esc(s.dept_name || s.user_name || '') + '：尚未回簽　'
                    + (it.confirm_mode==='later' ? '<span style="color:#a08050;">（本項目採會後確認，已發通知請於系統內回簽，可回覆意見）</span>'
                      : s.dept_id ? '<span style="color:#a08050;">（該部門本次無人出席，已通知部門主管在系統內回簽）</span>'
                                 : '<span style="color:#a08050;">（本次未出席，無法現場簽名，已發通知請本人在系統內回簽）</span>')
                    + '</div>';
            return;
        }
        inline += '<div class="item-confirm-box"><span style="font-size:11px;" title="本次有出席，可當場輸入本人密碼回簽">'
             + esc(s.dept_name ? (s.dept_name+'：') : '')+esc(s.user_name)+slotTag(s)+'（本次出席，可當場簽）</span>'
             + '<input type="text" autocomplete="off" id="pwConfirm'+it.item_id+'_'+s.user_id+'" placeholder="密碼" style="width:70px;-webkit-text-security:disc;" data-eg-skip'
             + ' onkeydown="if(event.key===\'Enter\'){event.preventDefault();confirmItemWithPassword('+it.item_id+','+s.user_id+');}">'
             + '<button type="button" onclick="confirmItemWithPassword('+it.item_id+','+s.user_id+')">確認</button></div>';
    });
    var h = inline;
    if (moreN) {
        h += '<div id="cfMore'+it.item_id+'" data-n="'+moreN+'" style="display:none;">'+more+'</div>'
           + '<a href="javascript:void(0)" class="cf-more-btn" onclick="toggleConfirmMore('+it.item_id+',this)">▸ 還有 '+moreN+' 位，展開</a>';
    }
    var signedUserIds = slots.filter(function(s){ return s.signed; }).map(function(s){ return String(s.user_id); });
    var nt = (it.notify_targets || []).filter(function(t){ return signedUserIds.indexOf(String(t.user_id)) === -1; });
    // 2026-08-26修正：一部門/一指定人員只要任一人回覆或現場簽名就算完成，此時其餘被通知的人已不需要回覆
    // （後端也已關閉那則通知）；再顯示「未讀」會讓人以為還在等他，故改標示為已完成免回覆。
    var allSlotsDone = slots.length > 0 && slots.every(function(s){ return s.signed; });
    if (nt.length) {
        h += '<div class="item-notify-status">' + nt.map(function(t){
            var st = t.replied_at ? ('已回覆 '+dispDate(t.replied_at))
                   : (allSlotsDone ? '已由他人完成（免回覆）' : (t.read_at ? '已閱未回覆' : '未讀'));
            var filesHtml = (t.files||[]).map(function(f){
                return '<a href="../../src/store/_eventFile.php?t=r&id='+f.id+'" target="_blank" style="margin-left:4px;">📎'+esc(f.file_name)+'</a>';
            }).join('');
            return esc(t.user_name)+'：'+st + filesHtml + (t.reply_content ? ('<div style="margin-top:2px;">💬 '+esc(t.reply_content)+'</div>') : '');
        }).join('　') + '</div>';
    } else if (it.notify_preview) {
        // 2026-08-07修正：還沒送出過(沒有真正的通知紀錄)時，讓使用者能預覽「現在送出會通知誰」，
        // 否則像董事長室這種本次未出席的部門，畫面上完全看不出設定有沒有生效，容易誤以為沒設定成功。
        h += it.notify_preview.length
            ? '<div class="item-notify-status">送出後將通知：' + it.notify_preview.map(esc).join('、') + '</div>'
            : '<div class="item-notify-status" style="color:#DD5138;">⚠ 此部門查無可通知人員，請確認部門是否有指派人員</div>';
    }
    if (META.is_superadmin) h += '<div><a href="javascript:void(0)" onclick="adminBackfillRow(\'item\','+it.item_id+')" style="font-size:11px;">[超管補齊此項目]</a></div>';
    if (!h) h = '<span class="confirm-no">—</span>';
    return h;
}
/* 任何會改變內容/狀態的動作結束後一律走這支（2026-09-18 使用者回報：「變動都要可以 AJAX 更新」）。
   原本只呼叫 openView()，與視窗裡面確實會重抳最新內容，**但背後的清單與狀態篩選筆數是舊的**——
   超級管理員「一次補齊全部簽章」之後會議已經是「已完成」，清單上卻還寫著「進行中」，
   要手動重新整理整頁才會變（看起來就像補簽沒成功）。 */
function refreshAfterChange(id){
    loadList();
    if (id) openView(id);
}
/* 超級管理員：更換記錄人員（2026-09-18 使用者明確要求，用途＝補舊資料）。
   不限狀態（已完成核准的也可以改），候選名單依【會議日期當時】的在職狀態與職稱解析（ai-rules/22）。 */
var RECOPT = [];
function openRecorderPick(){
    if (!VIEW) return;
    var m = VIEW.meeting;
    $('#recPw').val('');
    $('#recHint').html('「'+esc(m.subject)+'」（'+dispDate(m.meeting_date)+'）目前的記錄人員：<b>'+esc(m.recorder_name||'—')+'</b>');
    $('#recPick').html('<option value="">載入中…</option>');
    openMask('recMask');
    $.getJSON(API, {action:'recorder_candidates', meeting_id:m.meeting_id}, function(res){
        if (!res.ok){ alert(res.error||'載入失敗'); closeMask('recMask'); return; }
        RECOPT = res.people||[];
        var h = '<option value="">請選擇…</option>';
        RECOPT.forEach(function(x){
            h += '<option value="'+x.post_key+'" data-uid="'+x.id+'"'
               + (String(x.id)===String(res.current_id)?' selected':'')+'>'+esc(x.display)+'</option>';
        });
        $('#recPick').html(h).trigger('change');
    });
}
function saveRecorder(){
    if (!VIEW) return;
    var m = VIEW.meeting;
    var key = $('#recPick').val();
    if (!key){ alert('請選擇記錄人員'); $('#recPick').focus(); return; }
    // value 是 post_key（uid:部門id）——同一人有兼任時會有兩列，用 id 當 value 會撞號（鐵則⑥），
    // 送後端的仍然是 user_id。
    var uid = String(key).split(':')[0];
    var pick = RECOPT.filter(function(x){ return String(x.post_key)===String(key); })[0];
    if (String(uid) === String(m.recorder_user_id)){ alert('選的就是目前的記錄人員，不需要更換。'); return; }
    var pw = $('#recPw').val();
    if (!pw){ alert('請輸入超級管理員密碼'); $('#recPw').focus(); return; }
    if (!confirm('確定把記錄人員由「'+(m.recorder_name||'—')+'」改成「'+(pick?pick.user_cname:'')+'」？\n（會留下稽核紀錄；列印版的「製表」圖章會跟著改）')) return;
    $.post(API, {action:'set_recorder', meeting_id:m.meeting_id, user_id:uid, password:pw}, function(res){
        if (!res.ok){ alert(res.error||'更換失敗'); return; }
        closeMask('recMask');
        refreshAfterChange(m.meeting_id);   // 清單上的「記錄」欄也要跟著換，所以連清單一起重抓
    }, 'json').fail(function(x){ alert(x.responseJSON&&x.responseJSON.error || '更換失敗'); });
}
/* 超級管理員：補齊/修改單一列(出席簽到或項目確認)的簽章日期，未簽者一併視同補簽(2026-08-05使用者明確要求)。
   密碼沿用同一次檢視期間內輸入過的值(ADMIN_PW)，避免每列都要重打一次；日期預設帶會議日期，可自行修改。 */
var ADMIN_PW = '';
/* 密碼（遮蔽成 *）＋日期 一個小跳窗取代 prompt()（prompt 會把密碼明碼顯示）。cb(pw,date) */
function adminAskPwDate(title, defDate, cb){
    $('#adminPwMask').remove();
    var needPw = !ADMIN_PW;
    var h = '<div id="adminPwMask" style="position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:20000;display:flex;align-items:center;justify-content:center;">'
        + '<div style="background:#fff;border-radius:6px;padding:16px 18px;width:340px;max-width:92vw;">'
        + '<div style="font-weight:bold;margin-bottom:10px;color:#5b3a1e;">'+esc(title)+'</div>'
        + (needPw ? '<div style="margin-bottom:8px;"><label style="font-size:12px;">超級管理員密碼（本次檢視期間共用）</label>'
            + '<input type="password" id="adminPwIn" autocomplete="new-password" data-eg-skip style="width:100%;"></div>' : '')
        + '<div style="margin-bottom:12px;"><label style="font-size:12px;">日期</label>'
        + '<input type="date" id="adminDateIn" value="'+esc(defDate||'')+'" data-eg-skip style="width:100%;"></div>'
        + '<div style="text-align:right;"><button type="button" id="adminPwCancel">取消</button> '
        + '<button type="button" id="adminPwOk" style="background:#F0A24B;border:0;padding:4px 14px;border-radius:3px;">確定</button></div>'
        + '</div></div>';
    $('body').append(h);
    function ok(){
        var pw = needPw ? $('#adminPwIn').val() : ADMIN_PW, d = $('#adminDateIn').val();
        if (!pw){ alert('請輸入密碼'); return; }
        if (!/^\d{4}-\d{2}-\d{2}$/.test(d)){ alert('請選擇日期'); return; }
        $('#adminPwMask').remove(); ADMIN_PW = pw; cb(pw, d);
    }
    $('#adminPwOk').on('click', ok);
    $('#adminPwCancel').on('click', function(){ $('#adminPwMask').remove(); });
    $('#adminPwIn,#adminDateIn').on('keydown', function(e){ if (e.key==='Enter'){ e.preventDefault(); ok(); } });
    setTimeout(function(){ $(needPw ? '#adminPwIn' : '#adminDateIn').focus(); }, 30);
}
function adminBackfillRow(scope, targetId, targetUserId){
    var m = VIEW.meeting;
    adminAskPwDate('補簽／改日期', m.meeting_date ? fmtDate(m.meeting_date) : '', function(pw, date){
    $.post(API, {action:'admin_backfill', meeting_id:m.meeting_id, password:pw, date:date, scope:scope, target_id:targetId, target_user_id:targetUserId||0}, function(res){
        if (!res.ok){ alert(res.error||'補登失敗'); ADMIN_PW=''; return; }
        refreshAfterChange(m.meeting_id);
    }, 'json').fail(function(x){ alert(x.responseJSON&&x.responseJSON.error || '補登失敗'); ADMIN_PW=''; });
    });
}
/* 超級管理員：一次補齊整場會議的簽章日期(出席簽到＋項目確認＋主席＋總經理)，同樣視同未簽者一併補簽。 */
function adminBackfillAll(){
    var m = VIEW.meeting;
    if (!confirm('確定要補齊「'+m.subject+'」整場會議的簽到／項目確認／主席／總經理簽章日期？尚未簽核的部分將視同已完成一併補簽（主席／總經理若還沒送出過也會自動送審＋自動核准），此操作會留下稽核紀錄。')) return;
    adminAskPwDate('套用到整場會議的日期', m.meeting_date ? fmtDate(m.meeting_date) : '', function(pw, date){
    $.post(API, {action:'admin_backfill', meeting_id:m.meeting_id, password:pw, date:date, scope:'all'}, function(res){
        if (!res.ok){ alert(res.error||'補登失敗'); ADMIN_PW=''; return; }
        alert('已補齊。');
        refreshAfterChange(m.meeting_id);   // 補齊後狀態常常就變成「已完成」，清單與狀態篩選筆數要一起重抓
    }, 'json').fail(function(x){ alert(x.responseJSON&&x.responseJSON.error || '補登失敗'); ADMIN_PW=''; });
    });
}
function confirmItemWithPassword(itemId, uidv){
    var pw = $('#pwConfirm'+itemId+'_'+uidv).val();
    if (!pw){ alert('請輸入密碼'); return; }
    $.post(API, {action:'item_confirm', item_id:itemId, user_id:uidv, password:pw}, function(res){
        if (!res.ok){ alert(res.error||'確認失敗'); return; }
        if (res.auto_submitted){ alert('全部負責部門都已回簽、出席也全部簽到，系統已自動送出主席簽核。'); closeMask('viewMask'); loadList(); return; }
        refreshAfterChange(VIEW.meeting.meeting_id);
    }, 'json').fail(function(x){ alert(x.responseJSON&&x.responseJSON.error || '確認失敗'); $('#pwConfirm'+itemId+'_'+uidv).val('').select(); });
}
function decide(mid, level, decision){
    var note = $('#decideNote').val();
    if (decision==='rejected' && !$.trim(note)){ alert('退回必須填寫原因'); return; }
    if (decision==='approved' && !confirm('確定簽章？')) return;
    if (decision==='rejected' && !confirm('確定退回給記錄人修改？')) return;
    $.post(API, {action:'decide', meeting_id:mid, level:level, decision:decision, note:note}, function(res){
        if (!res.ok){ alert(res.error||'處理失敗'); return; }
        alert('已處理。'); closeMask('viewMask'); loadList();
    }, 'json').fail(function(x){ alert(x.responseJSON&&x.responseJSON.error || '處理失敗'); });
}

/* ---------- 列印（不含電子簽章，供現場紙本簽名／掃描） ----------
   showPageCounter(2026-08-06使用者明確要求寫進規則，比照ai-rules/16第二節「多頁才顯示」)：只有一頁的表單不印「第X頁/共Y頁」，
   用 onload 後量測 document.body.scrollHeight 是否超過單頁可用高度，超過才動態插入 @bottom-left 頁碼CSS；
   不傳(undefined)＝預設開啟此判斷；若未來又出現合併多份獨立文件的列印情境，該情境需明確傳 false 整個關掉(彼此不算同一份報表頁數)。 */
function egPrintWindow(title, bodyHtml, extraCss, docNo, landscape, pageCount, showPageCounter){
    if (showPageCounter === undefined) showPageCounter = true;
    var asCss = String(docNo||'').replace(/['\\]/g,'');
    // 頁邊(2026-09-16 使用者回報「列印太過滿版」、2026-09-18 再次回報仍然滿版)：
    // 第一次只把 @page 的 margin 由 8mm 放寬到 15mm，但 **@page 的 margin 只在 Chrome 列印跳窗的
    // 「邊界」選「預設」時才生效**——使用者那台只要曾經選過一次「無」(這個設定是黏著的，會沿用到之後
    // 每一次列印)，@page margin 就整個被忽略、版面又貼回紙邊，而且畫面上完全看不出是設定造成的。
    // 故改成「兩段式」：@page 只留很小的邊(留給頁碼/AS編號那兩個 margin box 用)，真正的留白改用
    // body 的 padding——padding 是文件自己的版面，不受列印跳窗的邊界設定影響，怎麼選都留得住。
    //   · 邊界＝預設：4+11=15mm(左右/上)、10+5=15mm(下)  ← 與 2026-09-16 調整後完全相同
    //   · 邊界＝無  ：11mm(左右/上)、5mm(下)             ← 至少不再貼著紙邊
    var css = '@page{size:A4 '+(landscape?'landscape':'portrait')+';'
            + (pageCount
                ? 'margin:4mm 4mm 10mm;' + (asCss ? " @bottom-right{ content:'"+asCss+"'; font-size:9pt; color:#333; }" : '')
                : 'margin:0;')
            + '}'
            + 'html,body{margin:0;padding:0;}'
            + 'body{font-family:"Microsoft JhengHei","微軟正黑體",sans-serif;color:#000;'
            + (pageCount ? 'padding:11mm 11mm 5mm;' : 'padding:10mm 8mm 12mm;') + '-webkit-print-color-adjust:exact;print-color-adjust:exact;}'
            + '.pt-head{text-align:center;margin-bottom:6px;}'
            + '.pt-head .co{font-size:22px;font-weight:bold;letter-spacing:2px;}'
            + '.pt-head .tt{font-size:16px;font-weight:bold;margin-top:3px;letter-spacing:1px;}'
            + (extraCss||'');
    /* MR_SELF_PRINT：深連結「空白簽到表列印」模式（?blank_signsheet=1，由 AS 文件管理的「檢視」開進來）。
       **這一頁是別頁的連結開出來的新分頁，沒有使用者手勢，window.open() 會被彈出視窗封鎖直接擋掉
       而且靜默失敗**（使用者只看到「按了沒反應」），所以那種模式一律就地寫進本分頁。 */
    var w = MR_SELF_PRINT ? window : window.open('', '_blank');
    if (!w){ alert('請允許彈出視窗'); return; }
    var onloadJs = (pageCount && showPageCounter)
        ? ('var onePageA4=('+(landscape?'210':'297')+'-30)*96/25.4;'   // 30＝上下頁邊 14+16mm，跟上面的 @page 一組
          +'if(document.body.scrollHeight>onePageA4*0.92){'
          +'var st=document.createElement(\'style\');'
          +'st.textContent="@page{ @bottom-left{ content:\'第 \' counter(page) \' 頁／共 \' counter(pages) \' 頁\'; font-size:9pt; color:#333; } }";'
          +'document.head.appendChild(st);}')
        : '';
    // 列印觸發：寫進新視窗時那份文件才剛開始載入，等它的 window.onload；寫進本分頁時 load 早就跑完了，
    // **不可以再靠 onload**（等不到就靜默不列印），改用 setTimeout 自己叫。
    var trigJs = onloadJs + 'setTimeout(function(){window.print();},200);';
    w.document.open();
    w.document.write('<html><head><meta charset="utf-8"><title>'+esc(title)+'</title><style>'+css+'</style></head><body>'
        + bodyHtml
        + '<scr'+'ipt>'
        + (MR_SELF_PRINT ? 'setTimeout(function(){'+trigJs+'},250);' : 'window.onload=function(){'+trigJs+'};')
        + '</scr'+'ipt></body></html>');
    w.document.close();
}
/* 會議記錄/簽到表 列印共用版面：完全比照公司實體表單附件(2-GM-05-01)，橫式列印。
   主題/日期/主席＋地點/時間/記錄＋出席人員 2列表頭；宣布事項獨立表格(無應完成日期/負責人/確認簽名欄)、與下方
   上級指示要項/會議要項合併表(左側直書跨列標籤)中間留間隔列；底部總經理/主席/製表 三欄簽章，用 flex+margin-top:auto
   固定貼在版面最下方（.mr-page 撐滿版心高度，簽章列自動被推到底，不因項目/KPI內容多寡而移動位置）。 */
function mrCss(){
    // 2026-10-16：不可用 display:flex——Chrome 列印時 flex 容器內的大表格不會跨頁切開，
    // 會整個被推到下一頁而在前面留下一大片空白（會議紀錄項目多時前兩頁幾乎全空）。改回一般區塊流，表格才能自然分頁。
    return '.mr-page{display:block;min-height:172mm;}'
        + 'table.mr-items tr,table.mr-announce tr{break-inside:avoid;page-break-inside:avoid;}'
        + 'table.mr-items thead,table.mr-announce thead{display:table-header-group;}'
        + '.pt-head{text-align:center;margin-bottom:8px;}.pt-head .co{font-size:22px;font-weight:bold;letter-spacing:2px;}.pt-head .tt{font-size:16px;font-weight:bold;margin-top:3px;letter-spacing:1px;}'
        + '.mr-title{text-align:center;font-size:20px;font-weight:bold;letter-spacing:2px;margin-bottom:8px;}'
        + 'table.mr-head{width:100%;border-collapse:collapse;font-size:13px;table-layout:fixed;}'
        + 'table.mr-head th{background:#fff;font-weight:bold;border:1px solid #333;padding:5px 6px;width:56px;text-align:center;}'
        + 'table.mr-head td.val{border:1px solid #333;padding:5px 8px;text-align:left;}'
        + 'table.mr-head th.att-lbl{width:64px;}'
        + 'table.mr-head td.att-val{border:1px solid #333;padding:5px 8px;text-align:left;vertical-align:top;width:220px;}'
        + 'table.mr-announce{width:100%;border-collapse:collapse;font-size:12px;margin-top:8px;}'
        + 'table.mr-announce th,table.mr-announce td{border:1px solid #333;padding:5px;text-align:center;}'
        + 'table.mr-announce td.t-left{text-align:left;}'
        + '.mr-gap{height:12px;}'
        + 'table.mr-items{width:100%;border-collapse:collapse;font-size:12px;margin-top:8px;}'
        + 'table.mr-items th,table.mr-items td{border:1px solid #333;padding:5px;text-align:center;}'
        + 'table.mr-items td.t-left{text-align:left;}'
        + 'table.mr-items tr.mr-grp-row th{background:#F7E0BD;font-weight:bold;text-align:left;letter-spacing:2px;-webkit-print-color-adjust:exact;print-color-adjust:exact;break-after:avoid;page-break-after:avoid;}'
        + 'table.mr-items td.mr-grp{width:32px;writing-mode:vertical-rl;text-orientation:upright;font-weight:bold;letter-spacing:4px;}'
        + 'table.mr-foot{width:100%;font-size:13px;margin-top:16px;break-inside:avoid;page-break-inside:avoid;}'
        + 'table.mr-foot td{padding:10px 6px;width:33.33%;}'
        + 'table.mr-foot td.mr-foot-prep{text-align:right;}'
        + '.mr-bottom-note{margin-top:4px;font-size:11px;color:#666;display:flex;justify-content:space-between;}'
        // AS文件編號固定貼在頁面實際右下角(2026-08-06使用者明確要求：不論表格內容長短都要在右下角，不是緊接在表格後面)。
        // Chrome列印對 @page{@bottom-right{content:...}} 支援不穩定(本頁曾實測跑位)，改用 position:fixed 釘住視窗座標；
        // 前提是整次列印工作從頭到尾只對應同一份文件(position:fixed在Chrome列印中的範圍是整個列印工作，不是單一頁面，
        // 混排不同文件會疊字，2026-08-06實測確認)——本頁已把每個列印按鈕都拆成剛好一份文件，不再有混排情境，
        // 故本頁全部用fixed；.mr-bottom-note(內文寫法)仍保留給函式的'inline'模式，供日後若真的需要合併列印時使用。
        // position:fixed 是以「頁面框」(＝@page margin 以內)為基準，不受 body padding 影響；
        // 2026-09-18 把 @page 的邊改小、留白移到 body padding 之後，這裡要一起補回同樣的距離，
        // 編號才會停在原本的位置(距紙緣約 23mm / 22mm)，不會突然貼到紙邊去。
        + '.as-doc-fixed{position:fixed;right:19mm;bottom:12mm;font-size:9pt;color:#333;}'
        + 'table.ss-head{width:100%;border-collapse:collapse;font-size:13px;margin-bottom:6px;}'
        + 'table.ss-head td{border:1px solid #333;padding:6px 8px;text-align:left;width:50%;}'
        // 字級/列高只有這一份定義，空白簽到表與已簽署簽到表共用同一支 signSheetPageHtml()+這份CSS，兩者格式(含欄位高度)一律相同，
        // 不可分開各自調整(AS文件格式規定表格不可因狀態不同而改變版面)——要調大只在這裡改一次。
        + 'table.sf{width:100%;border-collapse:collapse;font-size:15px;}table.sf th,table.sf td{border:1px solid #333;padding:6px;text-align:center;height:52px;overflow:hidden;}'
        + 'h5{font-size:13px;margin:10px 0 3px;}'
        // 圖章尺寸(ai-rules/18)：有充足空間的簽核欄(主席/總經理/製表)一律91px；密集逐列表格(簽到表/項目確認多人簽章)改用填滿列高比例，不可套固定px
        + '.mr-foot .stamp-wrap svg,.mr-foot svg.car-stamp{width:91px !important;height:91px !important;-webkit-print-color-adjust:exact;print-color-adjust:exact;}'
        + 'table.sf .stamp-wrap,table.mr-items .mr-confirm-cell .stamp-wrap{height:90%;display:inline-flex;align-items:center;margin:0 4px 0 0;}'
        + 'table.sf .stamp-wrap svg,table.sf svg.car-stamp,table.mr-items .mr-confirm-cell .stamp-wrap svg,table.mr-items .mr-confirm-cell svg.car-stamp{height:100%;width:auto;-webkit-print-color-adjust:exact;print-color-adjust:exact;}'
        + 'table.mr-items .mr-confirm-cell{height:44px;overflow:hidden;white-space:nowrap;}'
        + '.mr-confirm-ref{font-size:11px;color:#333;white-space:normal;line-height:1.4;}'
        // 確認簽名附表：一項一區塊，章自動換行（這裡不設 overflow:hidden，簽名章一個都不可以被裁掉）
        + '.mr-page + .mr-page{page-break-before:always;}'
        + 'table.ca-tbl{width:100%;border-collapse:collapse;margin-bottom:8px;}'
        + 'table.ca-tbl th,table.ca-tbl td{border:1px solid #333;padding:6px;vertical-align:top;}'
        + '.ca-no{width:92px;font-size:12px;text-align:center;background:#f2f2f2;}'
        + '.ca-content{font-size:12px;text-align:left;margin-bottom:5px;color:#333;}'
        + '.ca-stamps{display:flex;flex-wrap:wrap;gap:4px;}'
        + '.ca-one{display:inline-flex;align-items:center;}'
        + '.ca-one svg{height:40px;width:auto;-webkit-print-color-adjust:exact;print-color-adjust:exact;}'
        + kpiCss();
}
/* 列印的「確認簽名」欄放得下幾顆章（2026-09-02 使用者拍板）：實測欄寬 239px、一顆長方章 160px，
   放第二顆就已經超出（scrollWidth 338 > 239）而且 .mr-confirm-cell 是 overflow:hidden
   ——**超出的簽名章會被安靜裁掉、紙上完全看不出少了人**，這在 AS9100 管制文件上不可接受。
   故超過 1 位時本欄改印「已確認 N 位（詳見附表）」，簽名章全部移到最後面的附表逐項列出。
   只有 1 位時維持原樣直接蓋在表內（絕大多數項目屬於這種，不必為了一顆章多印一頁）。 */
var MR_CONFIRM_PRINT_INLINE = 1;
/* 這一項的已回簽清單（畫面/列印/附表共用同一份取法，不要各自 filter 以免規則走鐘） */
function itemSignedSlots(it){ return (it.confirm_slots||[]).filter(function(s){ return s.signed; }); }
function confirmStampHtml(s){
    var tag = slotTag(s);
    return ((window.EGStamp&&EGStamp.stamp)?EGStamp.stamp(s.user_name, dispDate(s.confirmed_at), false, mStampSchema(), slotStampDept(s), slotStampPos(s)):esc(s.user_name))
         + (tag?'<span style="font-size:10px;">'+tag+'</span>':'');
}
/* 需要移到附表的項目（依列印順序：上級指示要項 → 會議要項），附表與主表用同一份判定與同一組項次編號 */
function confirmAppendixItems(items){
    var out = [];
    ['directive','general'].forEach(function(kind){
        var label = kind==='directive' ? '上級指示要項' : '會議要項';
        (items||[]).filter(function(it){ return it.kind===kind; }).forEach(function(it,i){
            if (itemSignedSlots(it).length > MR_CONFIRM_PRINT_INLINE) out.push({it:it, label:label, no:i+1});
        });
    });
    return out;
}
function meetingItemGroupRows(items, kind, groupLabel){
    var rows = (items||[]).filter(function(it){ return it.kind===kind; });
    if (!rows.length) return '';
    var body = rows.map(function(it,i){
        var deptNames = ownerDisplayText(it);
        var signed = itemSignedSlots(it);
        var confirmHtml = (signed.length > MR_CONFIRM_PRINT_INLINE)
            ? '<span class="mr-confirm-ref">已確認 '+signed.length+' 位<br>（詳見附表）</span>'
            : signed.map(confirmStampHtml).join('');
        // 2026-10-16：不用跨列的直書標籤格(rowspan)——Chrome 無法把跨整張表的 rowspan 儲存格切到下一頁，會整張表被推走留下空白；改成群組標題列
        return '<tr>'
             + '<td>'+(i+1)+'</td><td class="t-left">'+esc(it.content).replace(/\n/g,'<br>')+'</td>'
             + '<td>'+(it.due_date?dispDate(it.due_date):'NA')+'</td><td>'+esc(deptNames)+'</td><td class="mr-confirm-cell">'+confirmHtml+'</td><td>'+esc(it.remark||'')+'</td></tr>';
    }).join('');
    // 群組標題放在欄位表頭「上方」(同一個 thead，跨頁時一起重複)
    return '<table class="mr-items"><thead><tr class="mr-grp-row"><th colspan="6">'+groupLabel+'</th></tr>'
         + '<tr><th>序</th><th>報告要點及決議事項</th><th>應完成日期</th><th>負責人/部門</th><th>確認簽名</th><th>備註</th></tr></thead><tbody>'+body+'</tbody></table>';
}
/* 確認簽名附表（另起一頁）：只列出被移過來的項目，一項一區塊、章自動換行不會被裁掉。
   沒有任何項目超量時回傳空字串＝完全不會多印這一頁。 */
function confirmAppendixPageHtml(m, res, docNoMode){
    var list = confirmAppendixItems(res.items);
    if (!list.length) return '';
    var blocks = list.map(function(x){
        var stamps = itemSignedSlots(x.it).map(function(s){
            return '<div class="ca-one">'+confirmStampHtml(s)+'</div>';
        }).join('');
        var txt = String(x.it.content||'').replace(/\s+/g,' ');
        var brief = txt.length > 60 ? (txt.substr(0,60) + '…') : txt;   // 截斷要看得出來是截斷的
        return '<table class="ca-tbl"><tr><th class="ca-no">'+esc(x.label)+'<br>第 '+x.no+' 項</th>'
             + '<td class="ca-body"><div class="ca-content">'+esc(brief)+'</div>'
             + '<div class="ca-stamps">'+stamps+'</div></td></tr></table>';
    }).join('');
    var recordTitle = (META.as_doc_record && META.as_doc_record.doc_name) ? META.as_doc_record.doc_name : '會議記錄';
    return '<div class="mr-page">'
        + '<div class="mr-title">'+esc(META.company_name||'')+'-'+esc(recordTitle)+'（確認簽名附表）</div>'
        + '<table class="mr-head">'
        + '<tr><th>主題</th><td class="val">'+esc(m.subject)+'</td><th>日期</th><td class="val">'+dispDate(m.meeting_date)+'</td>'
        +   '<th>主席</th><td class="val">'+esc(m.chair_name||'')+'</td></tr></table>'
        + blocks
        + (docNoMode==='inline' && m.as_doc_record_no ? '<div class="mr-bottom-note"><span></span><span>'+esc(m.as_doc_record_no)+'</span></div>' : '')
        // 'fixed' 模式**刻意不再輸出一次** .as-doc-fixed：那個是 position:fixed，列印時本來就會出現在
        // 每一頁的右下角，附表這頁也印一個等於同一個位置疊兩層（文字重疊變糊）。附表的 AS 編號由
        // 會議記錄那一頁的同一個元素負責。
        + '</div>';
}
/* 宣布事項獨立表格用：只有序/內容/備註三欄，不含應完成日期/負責人/確認簽名(該三欄對宣布事項無意義)。 */
function announceItemRows(items){
    return (items||[]).filter(function(it){ return it.kind==='announce'; }).map(function(it,i){
        return '<tr><td>'+(i+1)+'</td><td class="t-left">'+esc(it.content).replace(/\n/g,'<br>')+'</td><td>'+esc(it.remark||'')+'</td></tr>';
    }).join('');
}
/* docNoMode(2026-08-06改版，使用者明確要求)：'fixed'＝單獨列印時AS編號用 position:fixed 釘在頁面實際右下角(不因表格
   內容長短跟著移動，Chrome對@page bottom-right支援不穩定不採用)；'inline'＝合併列印用，因單一列印工作混多份不同編號的
   文件，頁面座標的fixed定位跨頁不穩定，改在版面內文手動印(緊接該份文件內容之後，見.mr-bottom-note)；空字串/未傳＝不印編號。
   簽章列(總經理/主席/製表)用 flex+margin-top:auto 固定貼在版面最下方，不因項目/KPI內容多寡而移動位置(見 .mr-page/.mr-foot 樣式)。 */
function meetingRecordPageHtml(m, res, docNoMode){
    var announceBody = announceItemRows(res.items);
    var itemBody = meetingItemGroupRows(res.items, 'directive', '上級指示要項') + meetingItemGroupRows(res.items, 'general', '會議要項');
    var chairApp = m.chair_approval, gmApp = m.gm_approval;
    var chairStamp = (chairApp && chairApp.approver_name)
        ? ((window.EGStamp&&EGStamp.stamp)?EGStamp.stamp(chairApp.approver_name, dispDate(chairApp.decided_at), String(chairApp.approver_id)!==String(m.chair_user_id), mApprovalStampSchema()):'')
        : '';
    var gmStamp = (gmApp && gmApp.approver_name)
        ? ((window.EGStamp&&EGStamp.stamp)?EGStamp.stamp(gmApp.approver_name, dispDate(gmApp.decided_at), META.gm_id!=null && String(gmApp.approver_id)!==String(META.gm_id), mApprovalStampSchema()):'')
        : '';
    var madeStamp = (window.EGStamp&&EGStamp.stamp && m.recorder_name) ? EGStamp.stamp(m.recorder_name, dispDate(m.meeting_date), false, mApprovalStampSchema()) : '';
    var recordTitle = (META.as_doc_record && META.as_doc_record.doc_name) ? META.as_doc_record.doc_name : '會議記錄';
    var attendeeNames = (res.attendees||[]).map(function(a){ return esc(a.user_name); }).join('、') || '—';
    return '<div class="mr-page">'
        + '<div class="mr-title">'+esc(META.company_name||'')+'-'+esc(recordTitle)+'</div>'
        + '<table class="mr-head">'
        + '<tr><th>主題</th><td class="val">'+esc(m.subject)+'</td><th>日期</th><td class="val">'+dispDate(m.meeting_date)+'</td>'
        +   '<th>主席</th><td class="val">'+esc(m.chair_name||'')+'</td>'
        +   '<th class="att-lbl" rowspan="2">出席人員</th><td class="att-val" rowspan="2">'+attendeeNames+'</td></tr>'
        + '<tr><th>地點</th><td class="val">'+esc(m.location||'—')+'</td>'
        +   '<th>時間</th><td class="val">'+(m.start_time?(esc(m.start_time)+(m.end_time?'~'+esc(m.end_time):'')):'')+'</td>'
        +   '<th>記錄</th><td class="val">'+esc(m.recorder_name||'')+'</td></tr>'
        + '</table>'
        + (announceBody ? '<table class="mr-announce"><thead><tr><th style="width:32px;">序</th><th>宣布事項</th><th style="width:120px;">備註</th></tr></thead><tbody>'+announceBody+'</tbody></table>' : '')
        + (announceBody && itemBody ? '<div class="mr-gap"></div>' : '')
        + itemBody
        + '<table class="mr-foot"><tr><td>總經理：'+gmStamp+'</td><td>主席：'+chairStamp+'</td><td class="mr-foot-prep">製表：'+madeStamp+'</td></tr></table>'
        + (docNoMode==='inline' && m.as_doc_record_no ? '<div class="mr-bottom-note"><span></span><span>'+esc(m.as_doc_record_no)+'</span></div>' : '')
        + (docNoMode==='fixed' && m.as_doc_record_no ? '<div class="as-doc-fixed">'+esc(m.as_doc_record_no)+'</div>' : '')
        + '</div>';
}
/* 出貨目標達成率獨立一頁(有自己的簽章，只有「製表」一欄)，跟會議記錄各自一張A4，不再併頁(使用者明確要求)。 */
function discListFromItems(items){ return (items||[]).filter(function(it){ return it.kind==='directive' || it.kind==='general'; }); }
/* 討論列對應要項的文字：ref＝'general:2'（第2項），items 為 {kind,content} 陣列（編輯畫面與檢視共用） */
function discRefLabel(ref, items){
    if (!ref) return '（未選擇要項）';
    var p = ref.split(':'), kind = p[0], no = +p[1], n = 0, hit = null;
    (items||[]).forEach(function(it){ if (it.kind===kind){ n++; if (n===no) hit = it; } });
    var nm = kind==='directive' ? '上級指示要項' : '會議要項';
    return hit ? (nm+' 第'+no+'項：'+String(hit.content||'').replace(/\s+/g,' ').substr(0,24)) : (nm+' 第'+no+'項（項目已變動）');
}
/* ---------- 管理審查結果摘要（2026-10-20）：5 個問題，存 meeting_record.mr_summary_json {a..e} ---------- */
var MR_SUM = {};
var MR_SUM_Q = {a:'品質管理系統目前整體狀況如何？（適切性、充分性、有效性及與組織策略方向的一致性）',
                b:'本次管理審查發現哪些重要問題？（品質目標、交期、客訴、稽核、風險與機會等重要結果）',
                c:'管理階層決定了什麼？（改善事項、品質管理系統變更及風險處理決議）',
                d:'是否需要調整資源？（資源需求及管理階層的處理決定）',
                e:'後續有哪些事項需要追蹤？（決議內容、負責人或單位、預定完成日期及追蹤安排）'};
function mrSumRender(showErr){
    var h = '';
    $.each(MR_SUM_Q, function(k, q){
        var v = MR_SUM[k] || '', bad = showErr && $.trim(v) === '';
        h += '<div style="margin-bottom:6px;"><label style="display:block;font-weight:bold;font-size:13px;color:#5b3a1e;margin-bottom:2px;">'+(k.charCodeAt(0)-96)+'. '+esc(q)+'</label>'
           + '<textarea rows="3" style="width:100%;'+(bad?'border:1px solid #DD5138;':'')+'" data-eg-skip oninput="MR_SUM[\''+k+'\']=this.value"'
           + ' placeholder="請依實際會議討論與決議填寫">'+esc(v)+'</textarea>'
           + (bad ? '<div class="errmsg">送出前必填：請回答這個問題（沒有特別事項請如實寫明）</div>' : '') + '</div>';
    });
    $('#mrSumBox').html(h);
}
function mrSumMissing(){
    var out = [];
    $.each(MR_SUM_Q, function(k, q){ if ($.trim(MR_SUM[k]||'') === '') out.push(q.split('？')[0] + '？'); });
    return out;
}
function mrSumOwnerText(it){
    if (it.owner_users && it.owner_users.length) return '指定人員';
    return (it.owner_depts||[]).map(function(id){
        var d = (typeof DEPTS !== 'undefined' ? DEPTS : []).filter(function(x){ return String(x.id) === String(id); })[0];
        return d ? d.name : '';
    }).filter(Boolean).join('、');
}
/* 草稿：只整理「本次已填好」的輸入與決議；沒有內容的欄位不編造；第 1 題（整體判斷）不代為產生 */
function mrSumDraft(){
    var cl = function(it){ var m = String(it.content||'').match(/^\s*(\d+(?:\.\d+)+)/); return m ? m[1] : ''; };
    var one = function(s){ return String(s).replace(/\s*\n\s*/g, ' '); };
    // 該項目使用者填的內容（輸入框值；填「無」的略過；沒有輸入框結構的項目不取，避免把整段制式文字當成結論）
    var filled = function(it){
        return (it.tpl && it.tpl.v ? it.tpl.v : []).map(function(x){ return $.trim(x); }).filter(function(x){ return x && x.replace(/\s/g, '') !== '無'; });
    };
    var line = function(it, txt){ return '・' + (cl(it) ? '[' + cl(it) + '] ' : '') + one(txt); };
    var d = {};
    d.b = ITEMS_G.filter(function(it){ return filled(it).length; }).map(function(it){ return line(it, filled(it).join('；')); }).join('\n');
    d.c = ITEMS_D.filter(function(it){ return cl(it) !== '6.1.5.3' && filled(it).length; }).map(function(it){ return line(it, filled(it).join('；')); }).join('\n');
    d.d = ITEMS_G.filter(function(it){ return cl(it) === '6.1.4.10' && filled(it).length; }).concat(ITEMS_D.filter(function(it){ return cl(it) === '6.1.5.3' && filled(it).length; }))
            .map(function(it){ return line(it, filled(it).join('；')); }).join('\n');
    d.e = ITEMS_D.filter(function(it){ return !it.due_na && (it.due_date || mrSumOwnerText(it)); }).map(function(it){
        var f = filled(it), t = f.length ? f.join('；') : String(it.content||'').split('\n')[0];
        return line(it, t + '（負責：' + (mrSumOwnerText(it) || '未指定') + '；應完成：' + (it.due_date ? dispDate(it.due_date) : '未訂') + '）');
    }).join('\n');
    var n = 0;
    $.each(d, function(k, v){ if (v && $.trim(MR_SUM[k]||'') === ''){ MR_SUM[k] = v; n++; } });
    mrSumRender();
    alert(n ? ('已把整理出的草稿帶入 ' + n + ' 個空白欄位，請逐項確認、修改成實際會議的結論。\n\n第 1 題（整體狀況）請由主席／管理代表依會議判斷填寫，系統不代為產生。')
            : '目前沒有可整理的內容（要項還沒填，或欄位都已有內容）。\n第 1 題（整體狀況）請由主席／管理代表依會議判斷填寫。');
}
/* 匯入管審附件資料：把相關系統資料轉成 PDF 附件（後端依「已存檔的會議日期」計算；項目內只留摘要，完整明細在附件） */
function mrAttachImport(){
    if (!EDIT_ID){ alert('請先按「存草稿」建立會議（套用範本後也請先存檔），再匯入管審附件資料。'); return; }
    if (!confirm('要匯入管審附件資料嗎？\n\n系統會依已存檔的會議日期，把 KPI 逐月達成、客訴退貨、供應商評核、製造過程能力、不符合與異常統計、風險與機會、前次決議各產生一份 PDF 附件。\n已有的「管審附件（系統產生）」會被取代，人工上傳的附件不受影響。\n（約需十幾秒）')) return;
    var $b = $('#btnMrAttach').prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> 產生中，請稍候…');
    $.post(API, {action:'mr_attach_import', meeting_id:EDIT_ID}, function(res){
        $b.prop('disabled', false).html('<i class="fa fa-file-pdf-o"></i> 匯入管審附件資料（自動轉 PDF）');
        if (!res.ok){ alert(res.error || '匯入失敗'); return; }
        $.getJSON(API, {action:'attach_list', meeting_id:EDIT_ID}, function(r){ EDIT_ATTACHES = r.attaches || []; renderEdAttach(); });
        alert('已匯入 ' + (res.files||[]).length + ' 份附件：\n' + (res.files||[]).map(function(f){ return '・' + f; }).join('\n')
              + ((res.failed||[]).length ? '\n\n以下轉檔失敗：' + res.failed.join('、') : '')
              + ((res.skipped||[]).length ? '\n\n沒有資料、未產生：' + res.skipped.join('、') : '') + (res.removed ? '\n\n（已取代上一次系統產生的 ' + res.removed + ' 份）' : ''));
    }, 'json').fail(function(x){
        $b.prop('disabled', false).html('<i class="fa fa-file-pdf-o"></i> 匯入管審附件資料（自動轉 PDF）');
        alert('匯入失敗：' + (x.responseJSON && x.responseJSON.error || x.status));
    });
}
/* 套管審範本新建會議後第一次存檔：背景自動匯入管審附件（附件清單依範本掛的資料來源／AS 表單自動決定，不必再按按鈕；之後要更新再手動按） */
function mrAttachImportAuto(mid){
    var $b = $('#btnMrAttach').prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> 自動匯入管審附件中…');
    $.post(API, {action:'mr_attach_import', meeting_id:mid}, function(res){
        $b.prop('disabled', false).html('<i class="fa fa-file-pdf-o"></i> 匯入管審附件資料（自動轉 PDF）');
        if (EDIT_ID !== mid) return;
        if (res.ok) $.getJSON(API, {action:'attach_list', meeting_id:mid}, function(r){ EDIT_ATTACHES = r.attaches || []; renderEdAttach(); });
        else alert('自動匯入管審附件失敗：' + (res.error || '') + '\n可稍後按「匯入管審附件資料」重試。');
    }, 'json').fail(function(){ $b.prop('disabled', false).html('<i class="fa fa-file-pdf-o"></i> 匯入管審附件資料（自動轉 PDF）'); });
}
function mrSumParse(m){ try { return m.mr_summary_json ? (JSON.parse(m.mr_summary_json) || null) : null; } catch (e) { return null; } }
function mrSumTableHtml(m){
    var v = mrSumParse(m); if (!v) return '';
    return '<table class="mr-items" style="width:100%;border-collapse:collapse;"><thead><tr><th style="width:32%;">問題</th><th>摘要</th></tr></thead><tbody>'
        + Object.keys(MR_SUM_Q).map(function(k){
            return '<tr><td style="vertical-align:top;text-align:left;">'+(k.charCodeAt(0)-96)+'. '+esc(MR_SUM_Q[k])+'</td><td style="vertical-align:top;white-space:pre-wrap;text-align:left;">'+esc(v[k]||'')+'</td></tr>';
        }).join('') + '</tbody></table>';
}
function mrSumPageHtml(m){
    var tbl = mrSumTableHtml(m); if (!tbl) return '';
    return '<div class="mr-page" style="break-before:page;">'
        + '<div class="mr-title">'+esc(META.company_name||'')+'-管理審查結果摘要</div>'
        + '<div style="margin:6px 0 10px;font-size:13px;"><b>主題：</b>'+esc(m.subject||'')+'　<b>日期：</b>'+dispDate(m.meeting_date)+'　<b>記錄：</b>'+esc(m.recorder_name||'')+'</div>'
        + tbl + '</div>';
}
function discParse(m){
    var rows = [];
    try { rows = m.discussion_json ? JSON.parse(m.discussion_json) : []; } catch(e){ rows = []; }
    if (!rows.length && m.discussion) rows = [{ref:'', content:m.discussion}];   // 舊版純文字
    return rows;
}
var DISC = [];
function discEditItems(){
    return ITEMS_D.map(function(it){ return {kind:'directive', content:it.content}; })
        .concat(ITEMS_G.map(function(it){ return {kind:'general', content:it.content}; }));
}
function discDeptText(){
    var seen = {}, out = [];
    ATT.forEach(function(a){ var d=a.dept_name||''; if (d && !seen[d]){ seen[d]=1; out.push(d+'：'); } });
    return out.join('\n');
}
function discAdd(){
    DISC.push({ref:'', content: $('#discAutoDept').prop('checked') ? discDeptText() : ''});
    renderDisc();
}
function discDel(i){ DISC.splice(i,1); renderDisc(); }
function discFillDept(i){
    var t = discDeptText(); if (!t){ alert('尚未加入出席人員。'); return; }
    var cur = $.trim(DISC[i].content||'');
    DISC[i].content = cur ? (cur+'\n'+t) : t;
    renderDisc();
}
function renderDisc(){
    var items = discEditItems(), h = '';
    DISC.forEach(function(r,i){
        var opts = '<option value="">請選擇要項…</option>', n = {directive:0, general:0};
        items.forEach(function(it){
            n[it.kind]++;
            var v = it.kind+':'+n[it.kind];
            opts += '<option value="'+v+'"'+(r.ref===v?' selected':'')+'>'+esc(discRefLabel(v, items))+'</option>';
        });
        if (r.ref && opts.indexOf('value="'+r.ref+'"')<0) opts += '<option value="'+esc(r.ref)+'" selected>'+esc(discRefLabel(r.ref, items))+'</option>';
        h += '<tr><td><select style="width:100%;font-size:12px;" data-eg-skip onchange="DISC['+i+'].ref=this.value">'+opts+'</select>'
           + '<a href="javascript:void(0)" style="font-size:11px;display:block;margin-top:3px;" onclick="discFillDept('+i+')">代入與會者部門</a></td>'
           + '<td><textarea rows="4" style="width:100%;" oninput="DISC['+i+'].content=this.value">'+esc(r.content||'')+'</textarea></td>'
           + '<td><span class="att-del" onclick="discDel('+i+')"><i class="fa fa-times"></i></span></td></tr>';
    });
    $('#discBody').html(h || '<tr><td colspan="3" style="color:#8a6d45;padding:6px;text-align:center;">尚未建立討論紀錄（沒有需要記錄討論過程的可略過）</td></tr>');
}
/* 討論過程紀錄表格：對應要項｜討論內容（檢視與列印共用） */
function discussionTableHtml(m, items){
    var rows = discParse(m); if (!rows.length) return '';
    var list = discListFromItems(items);
    return '<table class="mr-items" style="width:100%;border-collapse:collapse;"><thead><tr><th style="width:32%;">對應要項</th><th>討論內容</th></tr></thead><tbody>'
        + rows.map(function(r){
            return '<tr><td style="vertical-align:top;">'+esc(discRefLabel(r.ref, list))+'</td><td style="vertical-align:top;white-space:pre-wrap;text-align:left;">'+esc(r.content||'')+'</td></tr>';
        }).join('') + '</tbody></table>';
}
/* 討論過程紀錄：獨立一頁（內容長短不定，不塞進固定版面的會議記錄頁） */
function discussionPageHtml(m, res){
    var tbl = discussionTableHtml(m, res.items);
    if (!tbl) return '';
    return '<div class="mr-page" style="break-before:page;">'
        + '<div class="mr-title">'+esc(META.company_name||'')+'-會議討論過程紀錄</div>'
        + '<div style="margin:6px 0 10px;font-size:13px;"><b>主題：</b>'+esc(m.subject||'')+'　<b>日期：</b>'+dispDate(m.meeting_date)+'　<b>記錄：</b>'+esc(m.recorder_name||'')+'</div>'
        + tbl + '</div>';
}
function kpiPageHtml(m, preparerName){
    var k = JSON.parse(m.kpi_snapshot_json);
    var madeStamp = (window.EGStamp&&EGStamp.stamp && preparerName) ? EGStamp.stamp(preparerName, dispDate(m.meeting_date), false, mApprovalStampSchema()) : '';
    return '<div class="mr-page">'
        + '<div class="pt-head"><div class="co">'+esc(META.company_name||'')+'</div><div class="tt">出貨目標達成率</div></div>'
        + kpiReportHtml(k)
        + '<table class="mr-foot"><tr><td></td><td></td><td class="mr-foot-prep">製表：'+madeStamp+'</td></tr></table>'
        + '</div>';
}
function signSheetPageHtml(m, attendees, withSignatures, docNoMode){
    var rows = (attendees||[]).map(function(a,i){
        var sigHtml = '';
        if (withSignatures) {
            var signed = +a.signed===1;
            sigHtml = signed ? ((window.EGStamp&&EGStamp.stamp)?EGStamp.stamp(a.user_name, dispDate(m.meeting_date), false, mStampSchema(), a.dept_name, a.position_name):esc(a.user_name)) : '';
        }
        return '<tr><td>'+(i+1)+'</td><td>'+attDeptCell(a)+'</td><td>'+attPosCell(a)+'</td><td>'+esc(a.user_name||'')+'</td><td>'+sigHtml+'</td></tr>';
    }).join('');
    var signTitle = (META.as_doc_signsheet && META.as_doc_signsheet.doc_name) ? META.as_doc_signsheet.doc_name : '會議簽到表';
    return '<div class="pt-head"><div class="co">'+esc(META.company_name||'')+'</div><div class="tt">'+esc(signTitle)+'</div></div>'
        + '<table class="ss-head">'
        + '<tr><td colspan="2">主題：'+esc(m.subject)+'</td></tr>'
        + '<tr><td colspan="2">日期時間：'+dispDate(m.meeting_date)+(m.start_time?('　'+esc(m.start_time)+(m.end_time?'~'+esc(m.end_time):'')):'')+'</td></tr>'
        + '<tr><td>地點：'+esc(m.location||'—')+'</td><td>主席：'+esc(m.chair_name||'')+'</td></tr>'
        + '</table>'
        + '<table class="sf"><tr><th style="width:36px;">序</th><th>部門</th><th>職稱</th><th>姓名</th><th style="width:130px;">簽名</th></tr>'+rows+'</table>'
        + (docNoMode==='inline' ? '<div class="mr-bottom-note"><span></span><span>'+esc(m.as_doc_signsheet_no||'')+'</span></div>' : '')
        + (docNoMode==='fixed' ? '<div class="as-doc-fixed">'+esc(m.as_doc_signsheet_no||'')+'</div>' : '');
}
/* 有出貨目標達成率快照時，「製表」改用業務部門最基層主管(meeting_preparer_candidates 解析)；沒有KPI就不用問，直接印(製表退回記錄人)。 */
function resolvePreparerThenPrint(cb){
    var m = VIEW.meeting;
    if (!m.kpi_snapshot_json) { cb(''); return; }
    $.getJSON(API, {action:'preparer_candidates', meeting_id:m.meeting_id}, function(res){
        if (!res.ok) { cb(''); return; }
        var cands = res.candidates||[];
        if (cands.length <= 1) { cb(cands.length ? cands[0].name : ''); return; }
        var names = cands.map(function(c){ return c.name; }).join('、');
        var pick = prompt('本次會議業務製表人有多位，請輸入其中一位姓名：\n'+names, cands[0].name);
        cb(pick===null ? '' : ($.trim(pick) || cands[0].name));
    });
}
/* 列印策略(2026-08-06四次修正，徹底解法)：position:fixed 釘右下角的AS編號只能用在「整次列印工作從頭到尾只對應
   同一份文件、同一組編號」的情境；一旦同一次列印工作混了不同文件或含無編號的頁(如會議記錄+KPI合印)，position:fixed
   會疊到其他頁去(2026-08-06實測確認)，改用內文寫法又會離頁面角落有距離，兩種都不完美。與其在這兩個妥協方案來回，
   直接讓「每個列印按鈕＝剛好一份文件」——會議記錄、簽到表(空白/已簽署)、出貨目標達成率各自獨立成單一列印工作，
   不再有「一次列印多份文件」的按鈕，AS編號全部用 position:fixed 就能保證正確，不必再判斷內文/fixed兩種模式。
   使用者需要看多份文件時分別點對應按鈕列印即可(原「列印完整紀錄」按鈕已移除)。 */
/* 列印紀錄（ai-rules/23：會列印的頁面一律留下列印時間／列印人／登入電腦／文件名稱）。
   本頁原本完全沒有留紀錄（既有缺口），2026-09-29 做會議通知單時一併補上四種列印全部涵蓋。
   送出即忘、不等回應——紀錄寫不進去也不可以影響使用者列印。 */
function mtPrintLog(docName, meetingId){
    if (window.EGPrintLog) EGPrintLog.record({
        source:'meeting', doc_kind:'form', doc_name:docName,
        ref_table:'meeting_record', ref_id:meetingId
    });
}
function printMeetingRecord(){
    if (!VIEW) return;
    var m = VIEW.meeting, res = VIEW;
    mtPrintLog('會議記錄 '+(m.subject||'')+' '+dispDate(m.meeting_date), m.meeting_id);
    egPrintWindow('會議記錄', meetingRecordPageHtml(m, res, 'fixed') + discussionPageHtml(m, res) + mrSumPageHtml(m) + confirmAppendixPageHtml(m, res, 'fixed'), mrCss(), '', true, true);
}
function printBlankSignSheet(){
    if (!VIEW) return;
    mtPrintLog('會議簽到表(空白) '+(VIEW.meeting.subject||'')+' '+dispDate(VIEW.meeting.meeting_date), VIEW.meeting.meeting_id);
    egPrintWindow('會議簽到表', signSheetPageHtml(VIEW.meeting, VIEW.attendees, false, 'fixed'), mrCss(), '', false, true);
}
var MR_SELF_PRINT = false;   // 深連結「空白簽到表列印」模式，見 egPrintWindow 內說明
/* 不綁任何一場會議的空白簽到表（深連結 ?blank_signsheet=1 專用）。
   上面那支 printBlankSignSheet() 印的是「某一場會議的名單，簽名欄留白」，所以非得先選到會議；
   這一支是給 AS 文件管理的「檢視」看這份 AS 表單（2-MM-01-11 簽到表）**本身的空白樣式**用的，
   表頭留白、名單改成 MR_BLANK_ROWS 列空白列供現場手寫。
   版面產生器刻意沿用同一支 signSheetPageHtml()——另寫一份版面遲早跟實際印出來的簽到表走鐘（鐵律4）。
   AS 編號取 META.as_doc_signsheet_no（目前生效版次；空白表單是今天要印的，不必回推版次）。 */
var MR_BLANK_ROWS = 16;
function printBlankSignSheetStandalone(){
    var rows = [];
    for (var i = 0; i < MR_BLANK_ROWS; i++) rows.push({});
    var m = {as_doc_signsheet_no: META.as_doc_signsheet_no || ''};
    mtPrintLog('會議簽到表(空白表單) '+(META.as_doc_signsheet_no||''), null);
    MR_SELF_PRINT = true;
    egPrintWindow('會議簽到表', signSheetPageHtml(m, rows, false, 'fixed'), mrCss(), '', false, true);
}
/* 簽到表(已簽署版)：出席人員電子簽到全部完成才會顯示按鈕(openView時判斷)，含真圖章。 */
function printSignedSignSheet(){
    if (!VIEW) return;
    mtPrintLog('會議簽到表 '+(VIEW.meeting.subject||'')+' '+dispDate(VIEW.meeting.meeting_date), VIEW.meeting.meeting_id);
    egPrintWindow('會議簽到表', signSheetPageHtml(VIEW.meeting, VIEW.attendees, true, 'fixed'), mrCss(), '', false, true);
}
/* 出貨目標達成率獨立列印(openView時依 kpi_snapshot_json 是否存在決定按鈕顯示)：本身沒有綁定AS編號，不受上述問題影響。 */
function printKpiOnly(){
    if (!VIEW || !VIEW.meeting.kpi_snapshot_json) return;
    resolvePreparerThenPrint(function(preparerName){
        mtPrintLog('出貨目標達成率 '+dispDate(VIEW.meeting.meeting_date), VIEW.meeting.meeting_id);
        egPrintWindow('出貨目標達成率', kpiPageHtml(VIEW.meeting, preparerName), mrCss(), '', true, true);
    });
}

/* ============================================================
 * 會議通知單（2-GM-05-03，2026-09-29 使用者交辦）
 *
 * 與會議記錄是**同一筆資料**：表頭（主題／日期／時間／地點／主席／記錄／出席人員）共用，
 * 所以這裡一律唯讀顯示並指路回「編輯」去改；通知單自己只有「會議要項」與「應出席單位」兩塊
 * 可填，加上主席確認／製表兩格簽章。狀態機見 NOTICE_LABEL。
 * 流程（使用者拍板）：存草稿 → 送出（通知主席） → 主席確認簽章 → **這一刻**才把會議通知
 * 發給應出席人員。所以送出當下不會吵到全體，退回改完重送也不會發出兩次不同版本的通知。
 * ============================================================ */
var NOTICE = null;          // 目前開著的通知單（get_detail 整包，欄位與 VIEW 相同）
var NT_UNITS = [];          // 目前勾選的單位 department.id（數字陣列）

function openNotice(id){
    $.getJSON(API, {action:'get_detail', meeting_id:id}, function(res){
        if (!res.ok){ alert(res.error||'載入失敗'); return; }
        if (res.meeting.notice_state==='none' && !res.meeting.notice_can_edit){
            alert('此會議紀錄由他人建立，僅記錄人本人或管理員可建立會議通知單'); return;
        }
        NOTICE = res;
        mtSyncYear(res.meeting.meeting_date);
        var m = res.meeting;
        $('#ntTitle').text('會議通知單　'+esc(m.subject));
        NT_UNITS = String(m.notice_depts||'').split(',').filter(function(x){ return x!==''; }).map(Number);
        $('#ntItems').val(m.notice_items||'');
        // 通知日期：已填就用既有值；還沒填（新建／補開）就帶後端算好的建議日期，使用者仍可自行改
        $('#ntDate').val(fmtDate(m.notice_date) || fmtDate(m.notice_date_suggest));
        ntShowDateErrors(m.notice_date ? (m.notice_date_errors||[]) : []);
        renderNotice();
        openMask('noticeMask');
    });
}
/* 通知日期的即時檢查（與後端 meeting_notice_date_check() 同一支，不在前端另寫一套判定：
   工作日與「某人那天在不在」都要查資料庫，前端算不出來也不該猜） */
function ntShowDateErrors(errs){
    var bad = (errs||[]).length > 0;
    $('#ntDate').toggleClass('inv', bad);
    $('#errNtDate').html(bad ? errs.map(esc).join('<br>') : '');
    $('#ntDateOk').text(!bad && $('#ntDate').val() ? '✓ 這一天可用' : '');
}
function ntDateCheck(cb){
    var d = $('#ntDate').val();
    if (!d){ ntShowDateErrors(['請選擇通知日期']); if (cb) cb(false); return; }
    $.getJSON(API, {action:'notice_date_check', meeting_id:NOTICE.meeting.meeting_id, date:d}, function(res){
        if (!res.ok){ ntShowDateErrors([res.error||'檢查失敗']); if (cb) cb(false); return; }
        ntShowDateErrors(res.errors||[]);
        if (cb) cb(!!res.valid);
    });
}
function ntDateUseSuggest(){
    var s = fmtDate(NOTICE.meeting.notice_date_suggest);
    if (!s){ alert('找不到可用的通知日期：會議日期之前 90 天內，沒有任何一天同時滿足「工作日」且「主席與製表人都有上班」。\n請確認主席／記錄人是否正確，或改由管理員調整。'); return; }
    $('#ntDate').val(s); ntDateCheck();
}
/* 通知單畫面重繪：唯讀表頭、單位勾選、簽章區、底部按鈕顯示與否，全部由 notice_state 與後端給的
   notice_can_edit/notice_can_print 決定（前端只是照著畫，真正的守門在 API 那一層＝鐵律8）。 */
function renderNotice(){
    var m = NOTICE.meeting, st = m.notice_state, canEdit = !!m.notice_can_edit;

    // ── 唯讀表頭（要改請回會議紀錄編輯；同一筆資料不開第二個寫入點＝鐵律4）
    var atts = (NOTICE.attendees||[]);
    var names = atts.map(function(a){ return esc(a.user_name); }).join('、') || '<span style="color:#DD5138;">（尚未加入出席人員）</span>';
    $('#ntHeadBox').html(
        '<div><b>會議主題：</b>'+esc(m.subject)+'　<b>會議日期：</b>'+dispDate(m.meeting_date)
          + '　<b>會議時間：</b>'+(m.start_time?esc(m.start_time)+(m.end_time?'~'+esc(m.end_time):''):'<span style="color:#DD5138;">（未填）</span>')+'</div>'
      + '<div><b>會議地點：</b>'+(m.location?esc(m.location):'<span style="color:#DD5138;">（未填）</span>')
          + '　<b>主席：</b>'+(m.chair_name?esc(m.chair_name):'<span style="color:#DD5138;">（未指定）</span>')
          + '　<b>記錄（製表）：</b>'+esc(m.recorder_name||'')+'</div>'
      + '<div><b>出席人員：</b>'+names+'</div>'
      + '<div style="font-size:11.5px;color:#8a6d45;margin-top:4px;">以上欄位與會議記錄共用同一筆資料，要修改請回清單按「編輯」'
      + '（改完這裡會跟著變，通知單不必重做）。</div>'
    );

    // ── 應出席單位勾選（清單由「模組設定 → 會議通知單」決定，預設＝紙本上那幾個單位）
    var units = META.notice_units||[];
    var h = '';
    units.forEach(function(u){
        h += '<label><input type="checkbox" class="nt-u" value="'+u.id+'"'
           + (NT_UNITS.indexOf(+u.id)>=0?' checked':'') + (canEdit?'':' disabled')
           + ' data-eg-skip onchange="ntUnitsSync()"><span>'+esc(u.name)+'</span></label>';
    });
    $('#ntUnitBox').html(h || '<span style="font-size:12px;color:#DD5138;">尚未設定要列出哪些單位，請到「模組設定 → 會議通知單」設定。</span>');
    $('#ntItems').prop('readonly', !canEdit).toggleClass('ro-auto', !canEdit);
    $('#ntDate').prop('disabled', !canEdit).toggleClass('ro-auto', !canEdit);
    ntUnitsCount();

    // ── 簽章區：主席確認／製表兩格（紙本上就是這兩格），外加主席的核准/退回與超管自動簽章
    var app = m.notice_approval;
    var chairSigned = app && app.status==='approved' && app.approver_name;
    var sg = '<div class="mt-sec-title">簽章</div><div class="nt-sign">'
        + '<div class="nt-slot"><div class="nt-slot-t">主席確認</div>'
        + (chairSigned ? ntStamp(app.approver_name, ntStampDate(m), String(app.approver_id)!==String(m.chair_user_id))
            : '<span style="font-size:12px;color:#8a6d45;">'+(st==='submitted'?'待主席確認簽章':(st==='rejected'?'已退回，修改後重新送出':'尚未送出'))+'</span>')
        + '</div>'
        + '<div class="nt-slot"><div class="nt-slot-t">製表</div>'
        + (st!=='none' && ntStampDate(m) ? ntStamp(m.recorder_name, ntStampDate(m), false) : '<span style="font-size:12px;color:#8a6d45;">填好通知日期後產生</span>')
        + '</div></div>';
    if (app && app.status==='rejected' && app.note)
        sg += '<div class="mt-hint" style="color:#DD5138;border-color:#DD5138;"><b>主席退回原因：</b>'+esc(app.note)+'</div>';
    if (st==='done' && m.notice_sent_at)
        sg += '<div class="mt-hint">已於 <b>'+esc(String(m.notice_sent_at).substr(0,16))+'</b> 把會議通知發給出席人員（共 '+atts.length+' 位）。</div>';

    // 主席（或管理員）的確認/退回
    if (st==='submitted' && (+m.chair_signer_id===META.uid || PERMS.canAdmin)) {
        sg += '<div class="mt-sec" style="margin-top:10px;"><div class="mt-sec-title">主席確認簽章</div>'
            + '<div style="font-size:11.5px;color:#8a6d45;margin-bottom:4px;">按下「確認簽章」後，系統會立刻把會議通知發給上方 '+atts.length+' 位出席人員。</div>'
            + '<textarea id="ntNote" rows="2" placeholder="意見／退回原因（退回必填）"></textarea>'
            + '<div style="margin-top:6px;">'
            + '<button type="button" class="b-att" style="background:#F0A24B;color:#fff;border-color:#d98a33;" onclick="noticeDecide(\'approved\')"><i class="fa fa-check"></i> 確認簽章並發出通知</button> '
            + '<button type="button" class="b-att" style="color:#DD5138;border-color:#DD5138;" onclick="noticeDecide(\'rejected\')"><i class="fa fa-times"></i> 退回</button>'
            + '</div></div>';
    }
    // 撤回（送早了/送錯了）
    if (st==='submitted' && (+m.recorder_user_id===META.uid || PERMS.canAdmin)) {
        sg += '<div style="margin-top:10px;"><button type="button" class="b-att wt" style="color:#DD5138;border-color:#DD5138;" onclick="noticeWithdraw()">'
            + '<i class="fa fa-reply"></i> 撤回（改回草稿繼續修改）</button></div>';
    }
    // 重新發送（出席名單事後有增減，或有人說沒收到）
    if (st==='done' && (+m.recorder_user_id===META.uid || PERMS.canAdmin)) {
        sg += '<div style="margin-top:10px;"><button type="button" class="b-att" onclick="noticeResend()"><i class="fa fa-bullhorn"></i> 重新發送會議通知給出席人員</button>'
            + '<span style="font-size:11px;color:#8a6d45;margin-left:6px;">同一場會議只會保留最新一則通知，不會重複累積。</span></div>';
    }
    // 超級管理員自動簽章（使用者明確要求）：不必等主席實際操作，且可指定簽章日期（補歷史紙本用）
    if (META.is_superadmin && st!=='none' && st!=='done') {
        var futureMeeting = String(m.meeting_date) >= String(META.today);
        var asDefault = fmtDate(m.notice_date) || fmtDate(m.notice_date_suggest);
        sg += '<div style="margin-top:12px;padding:8px;border:1px dashed #c9a06a;font-size:12px;">'
            + '<b>超級管理員工具 — 自動簽章</b>'
            + '<div style="color:#8a6d45;margin:3px 0 6px;">直接把通知單簽成「已確認」，不必等主席實際操作。'
            + '蓋出來的仍是<b>主席（'+esc(m.chair_name||'—')+'）本人的章</b>——紙本上那一格本來就是主席的章。'
            + '下面填的<b>就是通知日期</b>（兩格章都印它），補以前的紙本請直接選當時那一天；'
            + '一樣要早於會議日期、是工作日、且主席與製表人當天都有上班。</div>'
            + '<div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">'
            + '<span>通知日期</span><input type="date" id="ntAsDate" style="width:150px;" value="'+esc(asDefault)+'" max="9999-12-31">'
            + '<label style="margin:0;display:flex;align-items:center;gap:4px;font-size:12px;"><input type="checkbox" id="ntAsNotify" data-eg-skip'
            + (futureMeeting?' checked':'')+' style="margin:0;"> 同時發出會議通知</label>'
            + '<span>超管密碼</span><input type="password" id="ntAsPw" autocomplete="new-password" style="width:140px;" data-eg-skip>'
            + '<button type="button" class="b-att" onclick="noticeAutoSign()"><i class="fa fa-magic"></i> 自動簽章</button>'
            + '</div>'
            + '<div style="color:#8a6d45;margin-top:4px;">'+(futureMeeting
                ? '這場會議還沒到，預設會一併發出會議通知。'
                : '這場會議日期已過（研判是補歷史紙本），預設<b>不</b>發通知，避免事後再吵人；需要時可自行勾選。')+'</div>'
            + '</div>';
    }
    $('#ntSignBox').html(sg);

    // ── 底部按鈕與提示
    $('#btnNtSave').toggle(canEdit);
    $('#btnNtSubmit').toggle(canEdit).html(st==='rejected'
        ? '<i class="fa fa-paper-plane"></i> 存檔並重新送出' : '<i class="fa fa-paper-plane"></i> 存檔並送出');
    $('#btnNtPrint').toggle(!!m.notice_can_print);
    /* 「建立會議紀錄」（使用者指定的另一半流程：通知單先、會議記錄後）。
       基本資料已經在這一筆上了，按下去直接開編輯畫面補要項即可，不必重打一次——就是
       「從行事曆建立會議」那種帶入感。已經寫過要項的就改標「編輯會議紀錄」，不誤導成還沒建立。 */
    $('#btnNtToRecord').toggle(!!m.can_edit)
        .html(m.has_record_items ? '<i class="fa fa-pencil"></i> 編輯會議紀錄'
                                 : '<i class="fa fa-file-text-o"></i> 建立會議紀錄');
    var miss = noticeMissing();
    $('#ntFootHint').html(canEdit
        ? (miss.length
            ? '<span style="color:#DD5138;">尚未填寫：<b>'+miss.map(esc).join('、')+'</b>，補齊後才能送出（存草稿不受限制）。</span>'
            : '<b style="color:#8A5A2B;">存檔並送出</b>＝通知主席確認簽章；主席確認後系統才會把會議通知發給應出席人員。')
        : (st==='submitted' ? '已送出，等待主席確認簽章。'
          : st==='done' ? '主席已確認簽章，本通知單已定案（要再修改請洽管理員）。' : ''));
    $('#errNtUnits').text('');
}
/* 通知單上的圖章：與會議記錄的簽核欄同一個模板（模組設定的「主席／總經理／製表 簽核欄圖章樣式」），
   兩份文件上同一個人的章才會長得一樣。 */
function ntStamp(name, dateStr, isDeputy){
    if (!name) return '';
    return (window.EGStamp&&EGStamp.stamp) ? EGStamp.stamp(name, dispDate(dateStr), !!isDeputy, mApprovalStampSchema()) : esc(name);
}
/* 兩格圖章的日期一律用**通知日期**（本單的業務日期，ai-rules/18）：紙本上這張單就只有那一天，
   主席確認與製表各印一個不同日期只會讓人對不起來；「實際按下確認的時刻」另外存在 decided_at
   供稽核（ai-rules/21 業務日期與精確時間戳分離）。舊資料沒有通知日期時退回送出日／會議日期。 */
function ntStampDate(m){
    return m.notice_stamp_date || (m.notice_date ? fmtDate(m.notice_date)
         : (m.notice_submitted_at ? String(m.notice_submitted_at).substr(0,10) : m.meeting_date));
}

function ntUnitsSync(){
    NT_UNITS = $('#ntUnitBox .nt-u:checked').map(function(){ return +this.value; }).get();
    ntUnitsCount();
}
function ntUnitsCount(){
    var tot = (META.notice_units||[]).length;
    $('#ntUnitCount').text('（已勾選 '+NT_UNITS.length+' / '+tot+' 個單位）');
}
function ntUnitsSet(on){
    if (!NOTICE.meeting.notice_can_edit) return;
    $('#ntUnitBox .nt-u').prop('checked', !!on); ntUnitsSync();
}
/* 依出席人員自動勾選：拿出席名單上每個人的所屬部門（含兼任）去比對可勾選的單位清單。
   刻意做成「按一下才套用」而不是自動連動——有些單位是「要求它派人來」但名單還沒指定到人，
   自動重算會把記錄人手動勾的那幾個洗掉。 */
function ntUnitsFromAttendees(){
    if (!NOTICE.meeting.notice_can_edit) return;
    var allow = {}; (META.notice_units||[]).forEach(function(u){ allow[+u.id] = true; });
    var hit = {};
    (NOTICE.attendees||[]).forEach(function(a){
        var ids = [];
        var p = personById(a.user_id);
        // 一個人可能同時掛主職與兼任（posts 是一筆職務一列），兩邊的部門都算「這個單位有人來」
        if (p && p.posts) p.posts.forEach(function(q){ if (q.dept_id) ids.push(+q.dept_id); });
        // 退路：ALL_PEOPLE 還沒載完、或名單是別的模組帶進來的，就用出席名單上存的部門名稱反查主檔
        if (!ids.length && a.dept_name) {
            (META.departments||[]).forEach(function(d){ if (d.name===a.dept_name) ids.push(+d.id); });
        }
        ids.forEach(function(x){ if (allow[+x]) hit[+x] = true; });
    });
    var got = Object.keys(hit).map(Number);
    if (!got.length){ alert('出席人員的所屬部門都不在「應出席單位」清單內，請手動勾選，或到「模組設定 → 會議通知單」把該單位加進清單。'); return; }
    NT_UNITS = got;
    $('#ntUnitBox .nt-u').each(function(){ this.checked = got.indexOf(+this.value)>=0; });
    ntUnitsCount();
}
/* 送出前必填檢查（與後端 meeting_notice_missing() 同一套規則與措辭，兩邊不會走鐘） */
function noticeMissing(){
    var m = NOTICE.meeting, miss = [];
    if (!$.trim(m.subject||'')) miss.push('會議主題');
    if (!$.trim(m.meeting_date||'')) miss.push('會議日期');
    if (!$.trim(m.start_time||'')) miss.push('會議時間');
    if (!$.trim(m.location||'')) miss.push('會議地點');
    if (!+m.chair_user_id) miss.push('主席');
    if (!(NOTICE.attendees||[]).length) miss.push('出席人員');
    if (!NT_UNITS.length) miss.push('應出席單位');
    if (!$('#ntDate').val()) miss.push('通知日期');
    return miss;
}
function noticeSave(thenSubmit){
    var m = NOTICE.meeting;
    if (thenSubmit){
        var miss = noticeMissing();
        if (miss.length){
            if (!NT_UNITS.length) $('#errNtUnits').text('請至少勾選一個應出席單位');
            if (!$('#ntDate').val()) ntShowDateErrors(['請選擇通知日期']);
            alert('尚未填寫：'+miss.join('、')+'。\n（主題／日期／時間／地點／主席／出席人員請回清單按「編輯」補上）');
            return;
        }
    }
    // 通知日期不合法時當場擋下並把原因寫在欄位旁（後端存檔會用同一支再擋一次＝鐵律8）
    ntDateCheck(function(dateOk){
        if (!dateOk && $('#ntDate').val()){ alert('通知日期不可用，請看欄位下方的紅字原因。'); return; }
        $.post(API, {action:'notice_save', meeting_id:m.meeting_id, notice_items:$('#ntItems').val(),
                     notice_depts:NT_UNITS.join(','), notice_date:$('#ntDate').val()||''}, function(res){
            if (!res.ok){ alert(res.error||'儲存失敗'); return; }
            if (!thenSubmit){ alert('已儲存通知單草稿。'); refreshNotice(); loadList(); return; }
            $.post(API, {action:'notice_submit', meeting_id:m.meeting_id}, function(r2){
                if (!r2.ok){ alert(r2.error||'送出失敗'); refreshNotice(); return; }
                alert('已送出，待主席（'+(r2.chair_name||'')+'）確認簽章。\n主席確認後系統才會把會議通知發給應出席人員。');
                closeMask('noticeMask'); loadList();
            }, 'json');
        }, 'json');
    });
}
function noticeDecide(decision){
    var m = NOTICE.meeting, note = $.trim($('#ntNote').val()||'');
    if (decision==='rejected' && !note){ alert('退回必須填寫原因'); $('#ntNote').focus(); return; }
    if (decision==='approved' && !confirm('確認簽章後會立刻把會議通知發給 '+(NOTICE.attendees||[]).length+' 位出席人員，確定嗎？')) return;
    $.post(API, {action:'notice_decide', meeting_id:m.meeting_id, decision:decision, note:note}, function(res){
        if (!res.ok){ alert(res.error||'處理失敗'); refreshNotice(); return; }
        alert(decision==='approved' ? ('已確認簽章，會議通知已發給 '+res.sent+' 位出席人員。') : '已退回，記錄人會收到通知。');
        closeMask('noticeMask'); loadList();
    }, 'json');
}
function noticeWithdraw(){
    if (!confirm('撤回後通知單改回草稿可繼續修改，主席那則待簽通知會一併關閉。確定撤回？')) return;
    $.post(API, {action:'notice_withdraw', meeting_id:NOTICE.meeting.meeting_id}, function(res){
        if (!res.ok){ alert(res.error||'撤回失敗'); refreshNotice(); return; }
        alert('已撤回，改回草稿狀態。'); refreshNotice(); loadList();
    }, 'json');
}
function noticeResend(){
    if (!confirm('重新把會議通知發給目前出席名單上的 '+(NOTICE.attendees||[]).length+' 位人員？')) return;
    $.post(API, {action:'notice_resend', meeting_id:NOTICE.meeting.meeting_id}, function(res){
        if (!res.ok){ alert(res.error||'發送失敗'); return; }
        alert('已重新發送給 '+res.sent+' 位人員。'); refreshNotice();
    }, 'json');
}
function noticeAutoSign(){
    var m = NOTICE.meeting, d = $('#ntAsDate').val(), pw = $('#ntAsPw').val()||'';
    if (!d){ alert('請選擇通知日期'); return; }
    if (!pw){ alert('請輸入超級管理員密碼'); $('#ntAsPw').focus(); return; }
    var notify = $('#ntAsNotify').prop('checked') ? '1' : '0';
    if (!confirm('要把「'+m.subject+'」的會議通知單直接簽成已確認（通知日期 '+dispDate(d)+'，蓋主席 '+(m.chair_name||'')+' 的章）'
        + (notify==='1' ? '，並發出會議通知給出席人員' : '，不發通知') + '嗎？')) return;
    $.post(API, {action:'notice_auto_sign', meeting_id:m.meeting_id, date:d, password:pw, notify:notify}, function(res){
        if (!res.ok){ alert(res.error||'自動簽章失敗'); return; }
        alert('已自動簽章完成。'+(res.sent>0?('會議通知已發給 '+res.sent+' 位人員。'):'（未發出通知）'));
        refreshNotice(); loadList();
    }, 'json');
}
/* 由通知單接著建立／編輯會議紀錄：同一筆資料，所以只要把編輯畫面打開就好，
   主題／日期／時間／地點／主席／出席人員全部已經帶好，使用者只要補開完會才有的內容。 */
function noticeToRecord(){
    var id = NOTICE.meeting.meeting_id;
    closeMask('noticeMask');
    openEdit(id);
}
/* 重新抓一次後端最新狀態再重畫（點開即刷新的同一個原則：不要拿畫面上的舊快取繼續操作） */
function refreshNotice(){
    var id = NOTICE.meeting.meeting_id;
    $.getJSON(API, {action:'get_detail', meeting_id:id}, function(res){
        if (!res.ok) return;
        NOTICE = res;
        NT_UNITS = String(res.meeting.notice_depts||'').split(',').filter(function(x){ return x!==''; }).map(Number);
        $('#ntItems').val(res.meeting.notice_items||'');
        renderNotice();
    });
}

/* ---------- 會議通知單列印（A4 橫式，版面照紙本 2-GM-05-03） ---------- */
function ntCss(){
    return 'table.nt-head{width:100%;border-collapse:collapse;font-size:13px;table-layout:fixed;}'
        + 'table.nt-head th{background:#fff;font-weight:bold;border:1px solid #333;padding:6px;width:74px;text-align:center;}'
        + 'table.nt-head td{border:1px solid #333;padding:6px 8px;text-align:left;}'
        + 'table.nt-body{width:100%;border-collapse:collapse;font-size:13px;margin-top:8px;table-layout:fixed;}'
        + 'table.nt-body th{background:#fff;font-weight:bold;border:1px solid #333;padding:6px;width:74px;text-align:center;vertical-align:middle;}'
        + 'table.nt-body td{border:1px solid #333;padding:8px;text-align:left;vertical-align:top;}'
        + 'table.nt-body td.nt-items{height:42mm;white-space:pre-wrap;line-height:1.9;}'
        + 'table.nt-units-p{width:100%;border-collapse:collapse;font-size:12.5px;margin-top:8px;table-layout:fixed;}'
        + 'table.nt-units-p th{border:1px solid #333;padding:6px 2px;text-align:center;background:#fff;font-weight:bold;}'
        + 'table.nt-units-p th.nt-ul{width:88px;text-align:left;padding-left:8px;}'
        + 'table.nt-units-p td{border:1px solid #333;padding:7px 2px;text-align:center;height:12mm;}'
        // 勾選框用 CSS 畫，不依賴 ☑/□ 這種字型不一定有的字元（列印時最容易變成豆腐方塊）
        + '.nt-cb{display:inline-block;width:13px;height:13px;border:1.2px solid #333;line-height:11px;font-size:12px;font-weight:bold;text-align:center;}'
        + 'table.nt-foot{width:100%;margin-top:18px;font-size:13px;margin-top:auto;}'
        + 'table.nt-foot td{padding:10px 6px;width:50%;}'
        + 'table.nt-foot td.nt-foot-prep{text-align:right;}'
        + '.nt-foot .stamp-wrap svg,.nt-foot svg.car-stamp{width:91px !important;height:91px !important;-webkit-print-color-adjust:exact;print-color-adjust:exact;}';
}
function noticePageHtml(m, res){
    var app = m.notice_approval;
    var chairStamp = (app && app.status==='approved' && app.approver_name)
        ? ntStamp(app.approver_name, ntStampDate(m), String(app.approver_id)!==String(m.chair_user_id)) : '';
    var madeStamp  = ntStamp(m.recorder_name, ntStampDate(m), false);
    var noticeTitle = (META.as_doc_notice && META.as_doc_notice.doc_name) ? META.as_doc_notice.doc_name : '會議通知單';
    var attendeeNames = (res.attendees||[]).map(function(a){ return esc(a.user_name); }).join('、') || '—';
    // 應出席單位：欄位名稱一律即時取自部門主檔（後端 notice_dept_names 也是同一份來源），
    // 列出的是「模組設定挑好的那幾個單位」，勾的是這一張通知單實際要求出席的單位。
    var units = META.notice_units||[];
    var picked = {}; String(m.notice_depts||'').split(',').forEach(function(x){ if (x!=='') picked[+x]=true; });
    var uHead = '<th class="nt-ul">應出席單位</th>', uBody = '<td></td>';
    units.forEach(function(u){
        uHead += '<th>'+esc(u.name)+'</th>';
        uBody += '<td><span class="nt-cb">'+(picked[+u.id]?'✔':'&nbsp;')+'</span></td>';
    });
    return '<div class="mr-page">'
        + '<div class="mr-title">'+esc(META.company_name||'')+'-'+esc(noticeTitle)+'</div>'
        + '<table class="nt-head">'
        + '<tr><th>會議主題</th><td>'+esc(m.subject)+'</td><th>會議日期</th><td>'+dispDate(m.meeting_date)+'</td>'
        +     '<th>主席</th><td>'+esc(m.chair_name||'')+'</td></tr>'
        + '<tr><th>會議地點</th><td>'+esc(m.location||'')+'</td>'
        +     '<th>會議時間</th><td>'+(m.start_time?(esc(m.start_time)+(m.end_time?'~'+esc(m.end_time):'')):'')+'</td>'
        +     '<th>記錄</th><td>'+esc(m.recorder_name||'')+'</td></tr>'
        + '</table>'
        + '<table class="nt-body">'
        + '<tr><th>出席人員</th><td>'+attendeeNames+'</td></tr>'
        + '<tr><th>會議要項</th><td class="nt-items">'+esc(m.notice_items||'')+'</td></tr>'
        + '</table>'
        + (units.length ? '<table class="nt-units-p"><tr>'+uHead+'</tr><tr>'+uBody+'</tr></table>' : '')
        + '<table class="nt-foot"><tr><td>主 席 確 認：'+chairStamp+'</td>'
        +     '<td class="nt-foot-prep">製 表：'+madeStamp+'</td></tr></table>'
        + (m.as_doc_notice_no ? '<div class="as-doc-fixed">'+esc(m.as_doc_notice_no)+'</div>' : '')
        + '</div>';
}
function printNotice(){
    if (!NOTICE) return;
    var m = NOTICE.meeting;
    mtPrintLog('會議通知單 '+(m.subject||'')+' '+dispDate(m.meeting_date), m.meeting_id);
    egPrintWindow('會議通知單', noticePageHtml(m, NOTICE), mrCss()+ntCss(), '', true, true);
}

/* ---------- 模組設定：角色設定(仿 training_record.php) + 附件路徑/簽到表AS綁定 ---------- */
$('#btnMtSetting').on('click', function(){ setTabSwitch('role'); loadRoles(); $('#setNasDir').val(META.attach_nas_dir||''); $('#setAutoSubmit').prop('checked', !!META.auto_submit); renderSignsheetLabel(); loadStampTplOptions(); loadKpiTargetUI(); renderSchedSrc(); renderNoticeSetting(); openMask('mtSetMask'); });
function setTabSwitch(tab){
    $('.set-tab').removeClass('active'); $('.set-tab[data-tab="'+tab+'"]').addClass('active');
    $('#setPaneRole').toggle(tab==='role'); $('#setPaneAttach').toggle(tab==='attach'); $('#setPaneNotice').toggle(tab==='notice');
}
/* ---------- 模組設定：會議通知單（AS 綁定＋通知單上要列出哪些應出席單位） ---------- */
function renderNoticeSetting(){
    $('#noticeDocLabel').text(EGAsDoc.label(META.as_doc_notice));
    var on = {}; (META.notice_unit_ids||[]).forEach(function(x){ on[+x]=true; });
    // 全部不勾＝列出主檔所有部門，所以沒有設定值時這裡一律預設全勾（畫面與實際行為一致）
    var none = !(META.notice_unit_ids||[]).length;
    var h = '';
    (META.departments||[]).forEach(function(d){
        h += '<label><input type="checkbox" class="set-nu" value="'+d.id+'"'+((none||on[+d.id])?' checked':'')
           + ' data-eg-skip><span>'+esc(d.name)+'</span></label>';
    });
    $('#setNoticeUnits').html(h);
    $('#setNoticeUnitsMsg').text('');
}
function submitNoticeUnits(){
    var ids = $('#setNoticeUnits .set-nu:checked').map(function(){ return this.value; }).get();
    if (!ids.length){ alert('請至少勾選一個單位（全部不勾會變成列出主檔所有部門）'); return; }
    $.post(API, {action:'notice_units_save', dept_ids:ids.join(',')}, function(res){
        if (!res.ok){ alert(res.error||'儲存失敗'); return; }
        META.notice_units = res.notice_units||[];
        META.notice_unit_ids = META.notice_units.map(function(u){ return +u.id; });
        $('#setNoticeUnitsMsg').text('已儲存（'+META.notice_units.length+' 個單位）');
    }, 'json');
}
function openNoticeDocPicker(){
    $.getJSON(API, {action:'asdoc_list'}, function(res){
        if (!res.ok){ alert(res.error||'載入失敗'); return; }
        EGAsDoc.open({
            docs: res.docs||[], current: META.as_doc_notice ? META.as_doc_notice.id : 0,
            title: '會議通知單 AS 文件綁定',
            onSave: function(id, doc){
                $.post(API, {action:'as_doc_notice_save', doc_id:id}, function(r){
                    if (!r.ok){ alert(r.error||'儲存失敗'); return; }
                    META.as_doc_notice = r.as_doc_notice; renderNoticeSetting();
                }, 'json');
            }
        });
    });
}
var RAPI = '../../src/store/Roles_API.php';
var ROLES = [], CURROLE = 0;
function loadRoles(then){
    $.getJSON(RAPI, {action:'get_roles', module:'meeting'}, function(res){
        ROLES = res.data || [];
        var h = '';
        ROLES.forEach(function(r){
            var sys = String(r.is_system)==='1';
            h += '<div class="role-item'+(sys?' sys':'')+'" data-id="'+r.role_id+'">'+esc(r.role_name)+(sys?'（系統．固定全權）':'')+'</div>';
        });
        $('#roleList').html(h || '<div style="padding:10px;color:#8a6d45;">尚無角色</div>');
        if (CURROLE) $('.role-item[data-id="'+CURROLE+'"]').addClass('on');
        if (typeof then==='function') then();
    });
}
function selRole(id){
    var r = ROLES.filter(function(x){ return String(x.role_id)===String(id); })[0];
    if (!r) return;
    if (String(r.is_system)==='1'){ alert('系統角色「'+r.role_name+'」固定擁有全部權限，不可修改'); return; }
    CURROLE = id;
    $('.role-item').removeClass('on'); $('.role-item[data-id="'+id+'"]').addClass('on');
    $('#roleEditHint').hide(); $('#roleEdit').show();
    $('#roleName').val(r.role_name);
    var vh='', oh='';
    (META.features||[]).forEach(function(f){
        var row = '<label class="role-feat" style="display:block;font-weight:normal;padding:2px 0;"><input type="checkbox" class="featcb" value="'+esc(f.code)+'"> '+esc(f.label)+'</label>';
        if (f.group==='view') vh += row; else oh += row;
    });
    $('#featView').html(vh); $('#featOp').html(oh);
    $.getJSON(RAPI, {action:'get_role_features', role_id:id}, function(res){
        var has = res.data || [];
        $('.featcb').each(function(){ $(this).prop('checked', has.indexOf(this.value)>-1 || has.indexOf('all')>-1); });
    });
}
$(document).on('click', '#roleList .role-item', function(){ selRole($(this).data('id')); });
$('#btnRoleAdd').on('click', function(){
    var n = prompt('新角色名稱：');
    if (!n || !$.trim(n)) return;
    $.post(RAPI, {action:'save_role', role_name:$.trim(n), module:'meeting'}, function(r){
        if (!r.success){ alert(r.message); return; }
        loadRoles(function(){ selRole(r.role_id); });
    }, 'json');
});
$('#btnRoleRename').on('click', function(){
    if (!CURROLE) return;
    var n = $.trim($('#roleName').val()||'');
    if (!n){ alert('請輸入角色名稱'); return; }
    $.post(RAPI, {action:'save_role', role_id:CURROLE, role_name:n}, function(r){
        if (!r.success){ alert(r.message); return; }
        loadRoles(); alert('已改名');
    }, 'json');
});
$('#btnRoleDel').on('click', function(){
    if (!CURROLE) return;
    if (!confirm('確定刪除此角色？擁有此角色的人會失去對應權限。')) return;
    $.post(RAPI, {action:'delete_role', role_id:CURROLE}, function(r){
        if (!r.success){ alert(r.message); return; }
        CURROLE = 0; $('#roleEdit').hide(); $('#roleEditHint').show();
        loadRoles();
    }, 'json');
});
$('#btnRoleFeatSave').on('click', function(){
    if (!CURROLE) return;
    var feats = $('.featcb:checked').map(function(){ return this.value; }).get();
    $.post(RAPI, {action:'save_role_features', role_id:CURROLE, features:JSON.stringify(feats)}, function(r){
        alert(r.success ? '已儲存。受影響的人重新整理頁面後生效。' : r.message);
    }, 'json');
});
/* 回簽全部完成時自動送出主席簽核（模組設定，2026-08-26使用者拍板：可開關、預設開啟） */
function submitAutoSubmit(){
    var on = $('#setAutoSubmit').is(':checked') ? 1 : 0;
    $.post(API, {action:'auto_submit_save', enabled:on}, function(res){
        if (!res.ok){ alert(res.error||'儲存失敗'); $('#setAutoSubmit').prop('checked', !!META.auto_submit); return; }
        META.auto_submit = res.auto_submit;
    }, 'json').fail(function(){ alert('儲存失敗'); $('#setAutoSubmit').prop('checked', !!META.auto_submit); });
}
/* 挑人時要提示哪些「當天行程」來源（2026-08-26 使用者明確要求：不可寫死，要能改設定）。
   來源清單由後端 eg_psched_sources() 給，這裡只負責畫；新增來源時本函式不必改（鐵律4）。 */
function renderSchedSrc(){
    var srcs = META.sched_sources || {}, on = META.sched_on || {}, h = '';
    Object.keys(srcs).forEach(function(k){
        var d = srcs[k];
        h += '<label class="sched-src"><input type="checkbox" class="sched-ck" value="'+esc(k)+'" data-eg-skip'
           + (+on[k]===1 ? ' checked' : '') + ' style="margin-right:5px;">'
           + esc(d.label) + ' <small>— ' + esc(d.desc) + (+d.blocks===1 ? '；<b>重疊時不可勾選</b>' : '') + '</small></label>';
    });
    $('#schedSrcBox').html(h || '<span class="text-muted" style="font-size:12px;">（無可設定的行程來源）</span>');
}
function submitSchedSrc(){
    var on = {};
    $('#schedSrcBox .sched-ck').each(function(){ on[this.value] = this.checked ? 1 : 0; });
    $.post(API, {action:'sched_setting_save', on:JSON.stringify(on)}, function(res){
        if (!res.ok){ alert(res.error||'儲存失敗'); return; }
        META.sched_on = res.on;
        if ($('#attDept').val()) attDeptReload();      // 設定改了，挑人清單立刻照新設定重畫
        alert('已儲存');
    }, 'json').fail(function(){ alert('儲存失敗'); });
}
function submitNasDir(){
    $.post(API, {action:'attach_setting_save', nas_dir:$('#setNasDir').val()}, function(res){
        if (!res.ok){ alert(res.error||'儲存失敗'); return; }
        META.attach_nas_dir = res.attach_nas_dir; alert('已儲存');
    }, 'json');
}
/* 出席簽到／項目確認簽名要不要套用自訂圖章模板：META.stamp_template 由模組設定頁指定(見 loadStampTplOptions/submitStampTpl) */
function mStampSchema(){ return META.stamp_template ? META.stamp_template.schema : null; }
/* 簽核欄（主席／總經理／製表）的圖章模板：與逐列表格那個分開設定（2026-09-02 使用者回報）。
   本模組原本這三格寫死用預設回墨印、完全不吃模板，字級跟同一張表上的確認簽名章、
   以及內部稽核（已設模板1）都對不起來。站上其他模組本來就是兩個設定成對出現，這裡補齊。 */
function mApprovalStampSchema(){ return META.approval_stamp_template ? META.approval_stamp_template.schema : null; }
function loadStampTplOptions(){
    $.getJSON(API, {action:'stamp_tpl_options'}, function(res){
        if (!res.ok) return;
        var cur = META.stamp_template ? META.stamp_template.id : 0;
        var h = '<option value="0">（預設印章樣式）</option>';
        (res.templates||[]).forEach(function(t){
            h += '<option value="'+t.id+'"'+(String(t.id)===String(cur)?' selected':'')+'>'+(t.type_name?esc(t.type_name)+'｜':'')+esc(t.tpl_name)+'</option>';
        });
        $('#setStampTpl').html(h);
        // 簽核欄用的是另一個設定（兩個模板各自獨立，比照站上其他模組的成對設定）
        var curAp = META.approval_stamp_template ? META.approval_stamp_template.id : 0;
        var h2 = '<option value="0">（預設印章樣式）</option>';
        (res.templates||[]).forEach(function(t){
            h2 += '<option value="'+t.id+'"'+(String(t.id)===String(curAp)?' selected':'')+'>'+(t.type_name?esc(t.type_name)+'｜':'')+esc(t.tpl_name)+'</option>';
        });
        $('#setApprovalStampTpl').html(h2);
    });
}
function submitStampTpl(){
    $.post(API, {action:'stamp_tpl_save', which:'row', template_id:$('#setStampTpl').val()}, function(res){
        if (!res.ok){ alert(res.error||'儲存失敗'); return; }
        loadMeta(function(){ alert('已儲存，重新整理頁面後對出席簽到/項目確認簽名生效'); });
    }, 'json');
}
function submitApprovalStampTpl(){
    $.post(API, {action:'stamp_tpl_save', which:'approval', template_id:$('#setApprovalStampTpl').val()}, function(res){
        if (!res.ok){ alert(res.error||'儲存失敗'); return; }
        loadMeta(function(){ alert('已儲存，重新整理頁面後對主席／總經理／製表的簽核章生效'); });
    }, 'json');
}
function loadKpiTargetUI(){
    var y0 = +String(META.today||'').substr(0,4) || new Date().getFullYear();
    var $y = $('#kpiTgtYear').empty(), $m = $('#kpiTgtMonth').empty();
    for (var y=y0-1; y<=y0+1; y++) $y.append('<option value="'+y+'"'+(y===y0?' selected':'')+'>'+y+' 年</option>');
    for (var mo=1; mo<=12; mo++) $m.append('<option value="'+mo+'">'+mo+' 月</option>');
    $m.val(+String(META.today||'').substr(5,2) || (new Date().getMonth()+1));
    loadKpiTargetValues();
}
function loadKpiTargetValues(){
    $.getJSON(API, {action:'kpi_target_get', year:$('#kpiTgtYear').val(), month:$('#kpiTgtMonth').val()}, function(res){
        if (!res.ok) return;
        $('#kpiTgtAmount').val(res.target_amount||0);
        $('#kpiTgtStartDay').val(res.start_day||1);
    });
}
$(document).on('change', '#kpiTgtYear,#kpiTgtMonth', loadKpiTargetValues);
function submitKpiTarget(){
    $.post(API, {action:'kpi_target_save', year:$('#kpiTgtYear').val(), month:$('#kpiTgtMonth').val(),
        target_amount:$('#kpiTgtAmount').val(), start_day:$('#kpiTgtStartDay').val()}, function(res){
        if (!res.ok){ alert(res.error||'儲存失敗'); return; }
        alert('已儲存');
    }, 'json');
}
function renderSignsheetLabel(){
    $('#signsheetDocLabel').text(EGAsDoc.label(META.as_doc_signsheet));
    $('#recordDocLabel').text(EGAsDoc.label(META.as_doc_record));
}
function openSignsheetPicker(){
    $.getJSON(API, {action:'asdoc_list'}, function(res){
        if (!res.ok){ alert(res.error||'載入失敗'); return; }
        EGAsDoc.open({
            docs: res.docs||[], current: META.as_doc_signsheet ? META.as_doc_signsheet.id : 0,
            title: '會議簽到表 AS 文件綁定',
            onSave: function(id, doc){
                $.post(API, {action:'as_doc_signsheet_save', doc_id:id}, function(r){
                    if (!r.ok){ alert(r.error||'儲存失敗'); return; }
                    META.as_doc_signsheet = r.as_doc_signsheet; renderSignsheetLabel();
                }, 'json');
            }
        });
    });
}
function openRecordDocPicker(){
    $.getJSON(API, {action:'asdoc_list'}, function(res){
        if (!res.ok){ alert(res.error||'載入失敗'); return; }
        EGAsDoc.open({
            docs: res.docs||[], current: META.as_doc_record ? META.as_doc_record.id : 0,
            title: '會議記錄 AS 文件綁定',
            onSave: function(id, doc){
                $.post(API, {action:'as_doc_record_save', doc_id:id}, function(r){
                    if (!r.ok){ alert(r.error||'儲存失敗'); return; }
                    META.as_doc_record = r.as_doc_record; renderSignsheetLabel();
                    $('#mtHeaderDocNo').text(META.as_doc_record && META.as_doc_record.doc_no ? META.as_doc_record.doc_no : '');
                }, 'json');
            }
        });
    });
}

/* 通知置頂欄「待簽章」點進來會帶 ?sign=meeting_id&event=xxx（見 sideAndTopBarMenu.html 的 MEETING_APPROVAL 路由）：
   載入完成後自動開啟該筆檢視並捲動到簽名區，不必再自己從清單裡找。event 參數只是給該通知系統識別用，這裡不需要。 */
var URL_SIGN_ID = (function(){
    var m = String(location.search||'').match(/[?&]sign=(\d+)/);
    return m ? parseInt(m[1], 10) : 0;
})();
/* ?id=meeting_id：由別的模組（目前是內部稽核的「建立事前／結束會議」）自動建好草稿後
   新分頁直接開到那一筆。找不到就照常顯示清單，不要卡在空白畫面。 */
var URL_OPEN_ID = (function(){
    var m = String(location.search||'').match(/[?&]id=(\d+)/);
    return m ? parseInt(m[1], 10) : 0;
})();
/* ?notice=meeting_id：會議通知單的兩種通知都導到這裡（見 sideAndTopBarMenu.html 的
   MEETING_NOTICE＝主席待確認簽章、MEETING_NOTICE_INFO＝發給應出席人員的會議通知），
   載入後直接開那一筆的通知單畫面。 */
var URL_NOTICE_ID = (function(){
    var m = String(location.search||'').match(/[?&]notice=(\d+)/);
    return m ? parseInt(m[1], 10) : 0;
})();
loadMeta(function(){
    /* 深連結「空白簽到表列印」(?blank_signsheet=1)：AS 文件管理的「檢視」鈕會開這個網址，
       目的就是直接看到這份 AS 表單（2-MM-01-11 簽到表）的空白列印畫面，不必先挑一場會議。
       整頁會被就地換成列印版面，所以**一定要在 loadList() 等其他載入動作之前處理並 return**
       ——後面那些 AJAX 回來要寫的 DOM 已經不存在了。 */
    if (/[?&]blank_signsheet=1/.test(location.search)) { printBlankSignSheetStandalone(); return; }
    loadList();
    if (URL_NOTICE_ID) { openNotice(URL_NOTICE_ID); return; }
    if (!URL_SIGN_ID && URL_OPEN_ID) { openEdit(URL_OPEN_ID); return; }
    if (URL_SIGN_ID) {
        openView(URL_SIGN_ID);
        setTimeout(function(){
            var $box = $('#viewBody .decide-box');
            if ($box.length) {
                $box[0].scrollIntoView({behavior:'smooth', block:'center'});
                $box.css({'box-shadow':'0 0 0 3px #F0A24B', 'transition':'box-shadow .3s'});
            }
        }, 400);
    }
});
</script>
</body>
</html>
