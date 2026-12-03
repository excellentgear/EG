<?php
// 首頁「員工特休」分頁：姓名／入職日期／今年與明年特休天數（僅唯讀，僅管理員）
// 天數一律呼叫 annual_leave_lib（與員工管理頁同一套規則，含復職年資設定）
session_start();
header('Content-Type: application/json; charset=utf-8');
include_once __DIR__ . '/../common/DBConnection.php';
include_once __DIR__ . '/../common/annual_leave_lib.php';
include_once __DIR__ . '/../common/dash_leave_lib.php';

$uid = (int)($_SESSION['id'] ?? 0);
if ($uid <= 0) { http_response_code(401); echo json_encode(['status'=>'error','message'=>'尚未登入']); exit; }

try {
    $db = (new DBConnection())->getPDO();
    if (!eg_dash_leave_can_view($db, $uid)) { http_response_code(403); echo json_encode(['status'=>'error','message'=>'無權限']); exit; }

    $rows = $db->query("SELECT u.id, u.user_cname, u.hire_date, d.name AS dept, p.name AS pos
        FROM user u
        LEFT JOIN user_department_position_map m ON m.user_id=u.id AND m.is_main=1
        LEFT JOIN department d ON d.id=m.department_id
        LEFT JOIN position p ON p.id=m.position_id
        WHERE (u.state IS NULL OR u.state NOT IN (0,90,99)) AND (u.user_status IS NULL OR u.user_status NOT IN (90,99))
        ORDER BY d.sort_order ASC, p.sort_order ASC, u.id ASC")->fetchAll(PDO::FETCH_ASSOC);

    $y = (int)date('Y');
    $out = [];
    foreach ($rows as $r) {
        $item = ['id'=>$r['id'], 'name'=>$r['user_cname'], 'dept'=>(string)$r['dept'], 'pos'=>(string)$r['pos'],
                 'hire_date'=>$r['hire_date'], 'this_year'=>null, 'next_year'=>null, 'note'=>''];
        if ($r['hire_date']) {
            foreach (['this_year'=>$y, 'next_year'=>$y+1] as $k=>$yy) {
                $eff = eg_annual_leave_explain($db, (int)$r['id'], $r['hire_date'], $yy);
                $item[$k] = eg_annual_leave_entitlement($eff['hire'], $yy);
                if ($k === 'this_year') $item['note'] = (string)$eff['note'];
            }
        }
        $out[] = $item;
    }
    echo json_encode(['status'=>'success','year'=>$y,'data'=>$out]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['status'=>'error','message'=>'查詢失敗']);
}
