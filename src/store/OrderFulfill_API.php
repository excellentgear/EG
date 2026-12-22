<?php
/**
 * OrderFulfill_API.php — 訂單履約追蹤＋成本概估（views/Sales/Order_Fulfill.php）唯讀端點
 * 權限：追蹤＝訂單追蹤的 ot_analysis；成本與毛利（敏感）＝管理員或「訂單毛利分析」角色(order_profit)。
 * 全部即時推導、不寫入任何資料表，所以沒有 CSRF 寫入動作。
 */
$document_root = $_SERVER['DOCUMENT_ROOT'];
session_start();
require_once __DIR__ . '/../common/api_guard.php';
include_once $document_root . '/EGsystem/src/common/_config.php';
include_once $document_root . '/EGsystem/src/common/DBConnection.php';
include_once $document_root . '/EGsystem/src/common/role_features_helper.php';
include_once $document_root . '/EGsystem/src/common/order_fulfill_lib.php';

set_exception_handler(function ($e) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => '伺服器錯誤：' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
});
function ofOut(array $a = []) { header('Content-Type: application/json; charset=utf-8'); echo json_encode(array_merge(['ok' => true], $a), JSON_UNESCAPED_UNICODE); exit; }
function ofErr(string $m, int $c = 400) { header('Content-Type: application/json; charset=utf-8'); http_response_code($c); echo json_encode(['ok' => false, 'error' => $m], JSON_UNESCAPED_UNICODE); exit; }

$db = (new DBConnection())->getPDO();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$uid = (int)($_SESSION['id'] ?? 0);
if (!$uid) ofErr('未登入或連線已逾時，請重新登入', 401);

$feat    = rf_load_user_features_all($db, $uid);
$isAdmin = in_array('all', $feat, true);
$canView = $isAdmin || in_array('ot_analysis', $feat, true);
$canCost = $isAdmin || rf_has_module_role($db, $uid, 'order_profit');
if (!$canView) ofErr('您沒有檢視權限，請洽管理員於訂單追蹤的「角色設定」開通 ot_analysis', 403);

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$months = max(1, min(36, (int)($_GET['months'] ?? $_POST['months'] ?? 12)));
$opt = [
    'since'  => date('Y-m-d', strtotime("-{$months} months")),
    'client' => trim((string)($_GET['client'] ?? $_POST['client'] ?? '')),
    'kw'     => trim((string)($_GET['kw'] ?? $_POST['kw'] ?? '')),
];

// 回前端的欄位（不外送內部暫存結構）
function ofSlim(array $g, bool $cost): array {
    $o = [
        'key' => $g['key'], 'oo' => $g['oo'], 'part' => $g['part'], 'part_id' => $g['part_id'], 'client' => $g['client'], 'c_order' => $g['c_order'],
        'order_date' => $g['order_date'], 'dd' => $g['dd'], 'qty' => $g['qty'], 'process' => $g['process'],
        'status' => $g['status'], 'status_text' => $g['status_text'], 'shipped' => $g['shipped'], 'left' => $g['left'],
        'late_days' => $g['late_days'], 'soon' => $g['soon'], 'note' => $g['note'], 'split' => $g['split'],
        'lines' => array_map(function ($l) { return ['process' => $l['process'], 'qty' => $l['qty'], 'price' => $l['price'], 'rev' => $l['rev']]; }, $g['lines']),
    ];
    if ($cost) {
        $o += ['rev' => $g['rev'], 'no_price' => $g['no_price'], 'mat' => $g['mat'], 'out' => $g['out'], 'cost' => $g['cost'],
               'has_cost' => $g['has_cost'], 'profit' => $g['profit'], 'rate' => $g['rate'], 'final' => $g['final'], 'boms' => $g['boms']];
    }
    return $o;
}

switch ($action) {
    case 'track': {
        $r = of_track($db, $opt);
        ofOut(['rows' => array_map(function ($g) { return ofSlim($g + ['mat'=>0,'out'=>0,'cost'=>0,'has_cost'=>false,'profit'=>null,'rate'=>null,'final'=>false,'boms'=>[]], false); }, $r['rows']), 'sum' => $r['sum'], 'can_cost' => $canCost]);
    }
    case 'cost': {
        if (!$canCost) ofErr('成本與毛利屬敏感資料，請洽管理員開通「訂單毛利分析」角色', 403);
        $r = of_cost($db, $opt);
        ofOut(['rows' => array_map(function ($g) { return ofSlim($g, true); }, $r['rows']), 'sum' => $r['sum']]);
    }
    default: ofErr('無效的操作');
}
