<?php
/** 製程流程設定的資料介面；判定一律在 src/common/process_flow_lib.php */
session_start();
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../common/_config.php';
require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../common/process_flow_lib.php';

function jout($ok, array $data = []) {
    echo json_encode(array_merge(['success' => $ok], $data), JSON_UNESCAPED_UNICODE);
    exit;
}
function jerr($msg, $code = '') { jout(false, ['message' => $msg, 'code' => $code]); }
set_exception_handler(function ($e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => '伺服器錯誤：' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
});

$uid = (int)($_SESSION['id'] ?? 0);
if ($uid <= 0) { http_response_code(401); jerr('尚未登入或登入已逾時，請重新整理頁面後再試', 'LOGIN'); }

$db = (new DBConnection())->getPDO();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
pfd_ensure_schema($db);
$P = pfd_perms($db);
if (!$P['view']) { http_response_code(403); jerr('沒有製程流程的檢視權限'); }

$action = $_POST['action'] ?? $_GET['action'] ?? '';

$needCsrf = function () {
    if (empty($_SESSION['pfd_csrf']) || !hash_equals((string)$_SESSION['pfd_csrf'], (string)($_POST['csrf'] ?? ''))) {
        jerr('連線憑證失效，請重新整理頁面後再試 (CSRF)', 'CSRF');
    }
};

switch ($action) {

case 'tree':
    jout(true, ['rows' => pfd_tree($db), 'fixed' => pfd_fixed_list($db)]);

case 'node': {
    $typeId = (int)($_GET['type_id'] ?? 0);
    $processNo = (int)($_GET['process_no'] ?? 0);
    $own = pfd_own_steps($db, $typeId, $processNo);
    $inherit = ($processNo > 0 && !$own) ? pfd_own_steps($db, $typeId, 0) : [];
    jout(true, ['rows' => $own, 'inherit' => $inherit]);
}

case 'save': {
    if (!$P['edit']) { http_response_code(403); jerr('沒有修改製程流程的權限'); }
    $needCsrf();
    $rows = json_decode((string)($_POST['rows'] ?? '[]'), true);
    $st = $db->prepare("SELECT user_cname FROM user WHERE id=?");
    $st->execute([$uid]);
    $r = pfd_save_node($db, (int)($_POST['type_id'] ?? 0), (int)($_POST['process_no'] ?? 0),
                       is_array($rows) ? $rows : [], $uid, (string)$st->fetchColumn());
    if (!$r['ok']) jerr($r['msg']);
    jout(true, $r);
}

case 'fixed_save': {
    if (!$P['edit']) { http_response_code(403); jerr('沒有修改製程流程的權限'); }
    $needCsrf();
    $r = pfd_fixed_save($db, (int)($_POST['fixed_id'] ?? 0), (string)($_POST['name'] ?? ''));
    if (!$r['ok']) jerr($r['msg']);
    jout(true, $r);
}

case 'make_sop': {
    $needCsrf();
    $r = pfd_create_sop($db, (int)($_POST['process_no'] ?? 0), $uid);   // SOP 權限在函式內判定
    if (!$r['ok']) jerr($r['msg']);
    jout(true, $r);
}

case 'search_part': {
    $kw = trim((string)($_GET['kw'] ?? ''));
    if ($kw === '') jout(true, ['rows' => []]);
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $kw) . '%';
    $st = $db->prepare("SELECT d.d_id, d.D_Setting_Id, d.Drawing_No, c.customer
                          FROM d_setting d LEFT JOIN customer_list c ON c.customer_id=d.Customer_Id
                         WHERE d.D_Setting_Id LIKE ? OR d.Drawing_No LIKE ?
                         ORDER BY (d.D_Setting_Id = ?) DESC, d.D_Setting_Id, d.d_id LIMIT 30");
    $st->execute([$like, $like, $kw]);
    jout(true, ['rows' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

/* 展開：給 process_nos（逗號分隔，依序）就展開那一串；否則用料號最近一張製令的製程鏈 */
case 'expand': {
    $raw = trim((string)($_GET['process_nos'] ?? ''));
    $src = ['bom' => '', 'match_by' => ''];
    if ($raw !== '') {
        $nos = array_map('intval', explode(',', $raw));
    } else {
        $src = pfd_part_chain($db, (int)($_GET['part_d_id'] ?? 0), (string)($_GET['part_no'] ?? ''), (string)($_GET['customer_name'] ?? ''));
        $nos = $src['process_nos'];
    }
    jout(true, ['bom' => $src['bom'], 'match_by' => $src['match_by'], 'chain' => pfd_expand($db, $nos)]);
}

default:
    jerr('未知的操作');
}
