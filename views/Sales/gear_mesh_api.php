<?php
// c:\MAMP\htdocs\EGsystem\views\Sales\gear_mesh_api.php
// 兩齒輪互咬計算 API（唯一端點，2026-12-11）。實作全在 src/common/gear_mesh_lib.php。
// 訂單追蹤（NewOrder_Track.php）與批圖編輯器（image_editor.php）都打這支，其他頁面也可直接呼叫：
//   POST action=calc，欄位見 gm_calc() 註解（可用單一欄位 p＝JSON 字串，或直接送各欄位）
// 純計算，不讀寫任何資料表；權限同齒輪計算。
ini_set('session.gc_maxlifetime', 43200);
session_set_cookie_params(43200);
session_start();
header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['userName'])) { echo json_encode(['success' => false, 'message' => '尚未登入或連線逾時，請重新登入']); exit; }

include_once __DIR__ . '/../../src/common/DBConnection.php';
require_once __DIR__ . '/../../src/common/gear_tool_lib.php';
require_once __DIR__ . '/../../src/common/gear_mesh_lib.php';
$pdo = (new DBConnection())->getPDO();
if (!gear_tool_can_use($pdo, intval($_SESSION['id'] ?? 0))) { echo json_encode(['success' => false, 'message' => '無齒輪計算工具使用權限']); exit; }
session_write_close();

$action = $_POST['action'] ?? $_GET['action'] ?? '';
if ($action === 'calc') {
    $in = $_POST;
    if (isset($_POST['p'])) { $j = json_decode((string)$_POST['p'], true); $in = is_array($j) ? $j : []; }
    unset($in['action']);
    try {
        echo json_encode(gm_calc($in), JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'message' => '計算失敗：' . $e->getMessage()]);
    }
    exit;
}
echo json_encode(['success' => false, 'message' => '無效的操作']);
