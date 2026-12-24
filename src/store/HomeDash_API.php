<?php
/**
 * HomeDash_API.php — 整合首頁卡片 API（唯讀；唯一寫入＝公告「已閱」）
 *   action=boot            → 這位使用者的身分與要顯示的卡片清單（含排序）
 *   action=widget&key=xxx  → 單張卡片資料（各卡片獨立呼叫，一張失敗不影響其他張）
 *   action=notice_read     → POST id=公告編號；把自己標成已閱（只收「發給我」且通知方式不是簽收／回覆者）
 */
session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../common/rbac.php';
require_once __DIR__ . '/../common/home_dash_lib.php';

function hdOut(array $a, int $code = 200) { http_response_code($code); echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; }
set_exception_handler(function ($e) { error_log('[HomeDash_API] ' . $e->getMessage()); hdOut(['ok' => false, 'error' => '系統錯誤，請稍後再試'], 500); });

$uid = (int)($_SESSION['id'] ?? 0);
if ($uid <= 0) hdOut(['ok' => false, 'error' => '尚未登入'], 401);

$db = (new DBConnection())->getPDO();
$fx = rbac_user_features($db, $uid);
$isAdmin = rbac_has($fx, 'all');
$groups = hd_user_groups($db, $uid, $isAdmin);
$ctx = ['groups' => $groups, 'depts' => hd_user_dept_ids($db, $uid), 'is_admin' => $isAdmin];
hd_can('', $db, $uid, $isAdmin);          // 初始化連結權限判定（BOM總表／訂單追蹤／圖面）
$action = $_GET['action'] ?? $_POST['action'] ?? '';

if ($action === 'boot') {
    $list = [];
    foreach (hd_widgets_for($groups) as $k => $w) {
        $list[] = ['key' => $k, 'title' => $w['title'], 'icon' => $w['icon'], 'link' => hd_link_ok($db, $uid, $isAdmin, $w['link']) ? $w['link'] : '', 'tab' => $w['tab'] ?? 'home'];
    }
    $names = ['pm' => '生管', 'sales' => '業務', 'rd' => '技術', 'prod' => '生產', 'qc' => '品管', 'hr' => '管理課', 'gm' => $isAdmin ? '管理員' : '總經理'];
    hdOut(['ok' => true, 'groups' => array_map(fn($g) => $names[$g] ?? $g, $groups), 'tabs' => hd_tabs(), 'cal_ok' => hd_link_ok($db, $uid, $isAdmin, 'views/pages/calendar.php'), 'widgets' => $list]);
}

if ($action === 'widget') {
    $key = (string)($_GET['key'] ?? '');
    $reg = hd_widgets_for($groups);                       // 沒有這張卡片資格的人，連資料都不給（後端同規則擋）
    if (!isset($reg[$key])) hdOut(['ok' => false, 'error' => '沒有這張卡片的檢視資格'], 403);
    $fn = 'hd_widget_' . $key;
    if (!function_exists($fn)) hdOut(['ok' => false, 'error' => '卡片不存在'], 404);
    $ctx['start'] = (string)($_GET['start'] ?? '');
    // 卡片上方數字卡的篩選鍵（英數、底線、冒號、連字號、中文；其餘一律當沒給）
    $ctx['kf'] = preg_match('/^[\w:\-\x{4e00}-\x{9fff}]{1,40}$/u', (string)($_GET['kf'] ?? '')) ? (string)$_GET['kf'] : '';
    $t0 = microtime(true);
    try {
        $data = $fn($db, $uid, $ctx);
    } catch (Throwable $e) {
        error_log("[HomeDash] widget $key: " . $e->getMessage());
        hdOut(['ok' => false, 'error' => '這張卡片暫時讀不到資料']);
    }
    $data['ok'] = true;
    $data['ms'] = (int)round((microtime(true) - $t0) * 1000);
    hdOut($data);
}

if ($action === 'notice_read') {
    require_once __DIR__ . '/../common/notice_autoread_lib.php';
    $eid = (int)($_POST['id'] ?? 0);
    if ($eid <= 0) hdOut(['ok' => false, 'error' => '參數錯誤'], 400);
    // 只對「確實發給我」且通知方式是一般通知／自動已閱者開放；要簽收或回覆的一律回公告頁處理（那要本人表態）
    $modes = eg_notice_recipient_modes($db, $eid, [$uid]);
    $m = $modes[$uid] ?? '';
    if ($m !== 'read' && $m !== 'autoread') hdOut(['ok' => false, 'error' => $m === '' ? '這則公告不是發給你的' : '這則公告需要簽收或回覆，請到公告頁處理'], 403);
    eg_notice_mark_read($db, $eid, [$uid], null);
    hdOut(['ok' => true]);
}

// 管理員：開啟／關閉首頁「員工特休」的已休／送審中／剩餘（以及個人請假卡片改成分開顯示事假、特休）
if ($action === 'set_leave_detail') {
    if (!$isAdmin) hdOut(['ok' => false, 'error' => '只有全站管理員可以設定'], 403);
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') hdOut(['ok' => false, 'error' => '參數錯誤'], 400);
    $on = ((string)($_POST['on'] ?? '0') === '1') ? '1' : '0';
    $un = (string)$db->query("SELECT user_cname FROM `user` WHERE id = " . (int)$uid)->fetchColumn();
    $db->prepare("INSERT INTO system_settings (setting_key, setting_value, updated_by_id, updated_by, updated_at) VALUES ('home_leave_detail_on', ?, ?, ?, NOW())
                  ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by_id = VALUES(updated_by_id), updated_by = VALUES(updated_by), updated_at = NOW()")
       ->execute([$on, $uid, $un]);
    hdOut(['ok' => true, 'on' => $on === '1']);
}

// 管理員：病假／事假全年度上限與「接近上限」比例
if ($action === 'set_leave_limits') {
    if (!$isAdmin) hdOut(['ok' => false, 'error' => '只有全站管理員可以設定'], 403);
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') hdOut(['ok' => false, 'error' => '參數錯誤'], 400);
    $v = [];
    foreach (['sick' => [0.5, 366, '病假上限'], 'personal' => [0.5, 366, '事假上限'], 'warn' => [1, 100, '接近上限比例']] as $k => [$mn, $mx, $nm]) {
        $x = $_POST[$k] ?? '';
        if (!is_numeric($x) || (float)$x < $mn || (float)$x > $mx) hdOut(['ok' => false, 'error' => $nm . '請填 ' . $mn . '～' . $mx . ' 的數字'], 400);
        $v[$k] = round((float)$x, 2);
    }
    $un = (string)$db->query("SELECT user_cname FROM `user` WHERE id = " . (int)$uid)->fetchColumn();
    $db->prepare("INSERT INTO system_settings (setting_key, setting_value, updated_by_id, updated_by, updated_at) VALUES ('home_leave_limits', ?, ?, ?, NOW())
                  ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by_id = VALUES(updated_by_id), updated_by = VALUES(updated_by), updated_at = NOW()")
       ->execute([json_encode($v), $uid, $un]);
    hdOut(['ok' => true]);
}

hdOut(['ok' => false, 'error' => '無效的操作'], 400);
