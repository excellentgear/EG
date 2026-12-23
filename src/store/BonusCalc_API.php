<?php
/**
 * BonusCalc_API.php — 獎金制度試算（views/GM/bonus_calc.php）資料端點
 * 權限：roles module='bonus_calc'  bonus_view 檢視／bonus_admin 修改設定（系統管理員全權）。
 * 獎金含個人金額，無權限者後端直接 403（不只是前端隱藏）。
 */
$document_root = $_SERVER['DOCUMENT_ROOT'];
session_start();
require_once __DIR__ . '/../common/api_guard.php';
include_once $document_root . '/EGsystem/src/common/_config.php';
include_once $document_root . '/EGsystem/src/common/DBConnection.php';
include_once $document_root . '/EGsystem/src/common/bonus_calc_lib.php';
include_once $document_root . '/EGsystem/src/common/role_features_helper.php';

set_exception_handler(function ($e) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => '伺服器錯誤：' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
});
function bcOut(array $a = []) { header('Content-Type: application/json; charset=utf-8'); echo json_encode(array_merge(['ok' => true], $a), JSON_UNESCAPED_UNICODE); exit; }
function bcErr(string $m, int $c = 400, array $x = []) { header('Content-Type: application/json; charset=utf-8'); http_response_code($c); echo json_encode(array_merge(['ok' => false, 'error' => $m], $x), JSON_UNESCAPED_UNICODE); exit; }

$db = (new DBConnection())->getPDO();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$uid = (int)($_SESSION['id'] ?? 0);
if (!$uid) bcErr('未登入或連線已逾時，請重新登入', 401);
$feat = rf_load_user_features_all($db, $uid);
$isAdmin = in_array('all', $feat, true);
$canAdmin = $isAdmin || in_array('bonus_admin', $feat, true);
$canView = $canAdmin || in_array('bonus_view', $feat, true);
if (!$canView) bcErr('您沒有獎金制度試算的檢視權限，請洽管理員指派「獎金試算」角色', 403);

if (empty($_SESSION['bc_csrf'])) $_SESSION['bc_csrf'] = bin2hex(random_bytes(16));
$action = $_GET['action'] ?? $_POST['action'] ?? '';
if ($action === 'save') {
    $tok = $_POST['csrf'] ?? '';
    if (!is_string($tok) || $tok === '' || !hash_equals((string)$_SESSION['bc_csrf'], $tok)) bcErr('連線憑證失效，請重新整理頁面後再試 (CSRF)', 403, ['code' => 'CSRF']);
    if (!$canAdmin) bcErr('您沒有修改獎金試算設定的權限', 403);
}
$ymd = function ($v, $d) { return (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) ? $v : $d; };

switch ($action) {
    case 'load': {
        $from = $ymd($_REQUEST['from'] ?? '', date('Y-m-01', strtotime('first day of last month')));
        $to   = $ymd($_REQUEST['to'] ?? '', date('Y-m-t', strtotime('first day of last month')));
        if ($to < $from) { $t = $from; $from = $to; $to = $t; }
        if ((strtotime($to) - strtotime($from)) / 86400 > 400) bcErr('日期區間過長（上限約一年）');
        $cfg = bc_config($db);
        // 試算用的暫時口徑（畫面改了來源／日期基準但還沒存檔時，先用畫面的值取數）
        foreach (['rev_source', 'date_basis', 'default_class'] as $k) {
            if (isset($_REQUEST[$k]) && is_string($_REQUEST[$k])) $cfg[$k] = $_REQUEST[$k];
        }
        if (!empty($_REQUEST['cfg'])) {
            $in = json_decode((string)$_REQUEST['cfg'], true);
            if (is_array($in)) $cfg = bc_config_sanitize($in);
        }
        $cfg = bc_sync_units($db, bc_sync_titles($db, $cfg));
        $data = bc_load($db, $cfg, $from, $to);
        bcOut(['cfg' => $cfg, 'data' => $data, 'canAdmin' => $canAdmin ? 1 : 0, 'csrf' => $_SESSION['bc_csrf']]);
    }
    case 'save': {
        $in = json_decode((string)($_POST['cfg'] ?? ''), true);
        if (!is_array($in)) bcErr('設定內容格式錯誤');
        if (strlen((string)$_POST['cfg']) > 600000) bcErr('設定內容過大');
        $cfg = bc_sync_units($db, bc_sync_titles($db, bc_config_sanitize($in)));
        bc_param_save($db, 'config', $cfg, (string)($_SESSION['userName'] ?? ''));
        bcOut(['cfg' => $cfg]);
    }
    default: bcErr('無效的操作');
}
