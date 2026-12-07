<?php
// c:\MAMP\htdocs\EGsystem\views\Sales\taper_tool_api.php
// 錐度計算工具 API：把「這個料號的錐度基本資料」記在料號上，下次開工具直接帶入（2026-12-07）。
// 畫面：views/Sales/_taper_tool_ui.php｜權限：同齒輪計算（設計專用）｜只存工具輸入欄位，不影響任何既有主檔。
ini_set('session.gc_maxlifetime', 43200);
session_set_cookie_params(43200);
session_start();
header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['userName'])) { echo json_encode(['success'=>false,'message'=>'尚未登入或連線逾時，請重新登入']); exit; }

include_once __DIR__ . '/../../src/common/DBConnection.php';
require_once __DIR__ . '/../../src/common/gear_tool_lib.php';
$pdo = (new DBConnection())->getPDO();
if (!gear_tool_can_use($pdo, intval($_SESSION['id'] ?? 0))) { echo json_encode(['success'=>false,'message'=>'無錐度計算工具使用權限']); exit; }

// 建表：先查再建（CREATE TABLE 會讓 MySQL 隱式 commit，絕不放進交易）
if (!$pdo->query("SHOW TABLES LIKE 'part_taper_spec'")->fetch()) {
    $pdo->exec("CREATE TABLE part_taper_spec (
        d_id INT NOT NULL PRIMARY KEY COMMENT '料號主檔 d_setting.d_id',
        data_json TEXT NOT NULL COMMENT '錐度工具輸入欄位(JSON)',
        updated_by VARCHAR(60) NULL, updated_at DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='料號的錐度計算基本資料(錐度計算工具)'");
}

$action = $_POST['action'] ?? $_GET['action'] ?? '';
$dId = intval($_POST['d_id'] ?? $_GET['d_id'] ?? 0);
if ($dId <= 0) { echo json_encode(['success'=>false,'message'=>'缺少料號']); exit; }
$st = $pdo->prepare("SELECT 1 FROM d_setting WHERE d_id=?"); $st->execute([$dId]);
if (!$st->fetch()) { echo json_encode(['success'=>false,'message'=>'料號主檔不存在']); exit; }

$FIELDS = ['tp-D','tp-Du','tp-Dl','tp-d','tp-du','tp-dl','tp-L','tp-K','tp-A','tp-s','tp-su','tp-sl','tp-LD','tp-LDu','tp-LDl','tp-Ld','tp-Ldu','tp-Ldl','tp-FA','tp-FAu','tp-FAl'];

if ($action === 'get') {
    $st = $pdo->prepare("SELECT data_json, updated_by, updated_at FROM part_taper_spec WHERE d_id=?"); $st->execute([$dId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    echo json_encode(['success'=>true, 'found'=>(bool)$r, 'data'=>$r ? json_decode($r['data_json'], true) : null,
        'updated_by'=>$r['updated_by'] ?? null, 'updated_at'=>$r['updated_at'] ?? null]);
    exit;
}
if ($action === 'save') {
    $in = json_decode($_POST['data'] ?? '', true);
    if (!is_array($in)) { echo json_encode(['success'=>false,'message'=>'資料格式錯誤']); exit; }
    $out = [];
    foreach ($FIELDS as $k) {                      // 只收白名單欄位、且必須是數字或空白
        $v = trim((string)($in[$k] ?? ''));
        if ($v !== '' && !is_numeric($v)) { echo json_encode(['success'=>false,'message'=>'欄位含非數字內容']); exit; }
        $out[$k] = $v;
    }
    $out['type'] = (($in['type'] ?? '') === 'outer') ? 'outer' : 'inner';
    $out['sdir'] = (($in['sdir'] ?? '') === 'neg') ? 'neg' : 'pos';
    $who = (string)($_SESSION['userName'] ?? '');
    $pdo->prepare("INSERT INTO part_taper_spec (d_id,data_json,updated_by,updated_at) VALUES (?,?,?,NOW())
        ON DUPLICATE KEY UPDATE data_json=VALUES(data_json), updated_by=VALUES(updated_by), updated_at=NOW()")
        ->execute([$dId, json_encode($out, JSON_UNESCAPED_UNICODE), $who]);
    echo json_encode(['success'=>true]);
    exit;
}
echo json_encode(['success'=>false,'message'=>'無效的操作']);
