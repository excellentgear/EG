<?php
/**
 * 短交期單製程：舊 5 步拆成 9 步（訂單／圖面審查、PFMEA／SOP／SIP、加工／檢驗各自分列）。
 * 只動未送簽（draft/rejected）的專案；原本那一列沿用（負責人、日期、附件都留著），新增的列只帶負責部門、不代填紀錄。
 * 預設試算，加 --run 才寫入；可重複執行。
 */
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../../../src/common/DBConnection.php';
require_once __DIR__ . '/../../../src/common/project_lib.php';
$run = in_array('--run', $argv, true);
$db  = isset($pdo) ? $pdo : (new DBConnection())->getPDO();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$tpl = [];
foreach (prj_seed_short_default()['短交期單製程'] as $t) $tpl[$t['name']] = $t;
// 舊步驟名稱 => 拆成哪幾步（第一個沿用原列）
$split = [
    '訂單與圖面審查'              => ['訂單審查', '圖面審查'],
    '文件確認（PFMEA／SOP／SIP）' => ['文件確認：PFMEA', '文件確認：SOP', '文件確認：SIP'],
    '量產與檢驗'                  => ['加工', '檢驗'],
];
$rows = $db->query("SELECT t.* FROM project_task t JOIN project p ON p.project_id=t.project_id
                    WHERE p.status IN ('draft','rejected') AND t.task_kind IN ('review','docs','massqc')
                    ORDER BY t.project_id, t.sort_order")->fetchAll(PDO::FETCH_ASSOC);
$db->beginTransaction();
$n = 0;
foreach ($rows as $r) {
    if (!isset($split[$r['task_name']])) continue;
    $names = $split[$r['task_name']];
    // 後面的步驟往後挪出位置（sort_order 即時讀，前面拆過的列會改到它）
    $q = $db->prepare("SELECT sort_order FROM project_task WHERE task_id=?");
    $q->execute([$r['task_id']]);
    $sort = (int)$q->fetchColumn();
    $db->prepare("UPDATE project_task SET sort_order=sort_order+? WHERE goal_id=? AND sort_order>?")
       ->execute([count($names) - 1, $r['goal_id'], $sort]);
    foreach ($names as $i => $name) {
        $t = $tpl[$name];
        [$dId] = prj_seed_dept($db, (int)eg_org_dept($db, $t['role']));
        if ($i === 0) {
            $db->prepare("UPDATE project_task SET task_name=?, task_kind=?, owner_dept_id=COALESCE(owner_dept_id,?) WHERE task_id=?")
               ->execute([$name, $t['kind'], $dId, $r['task_id']]);
        } else {
            $db->prepare("INSERT INTO project_task (project_id, goal_id, task_name, task_kind, status_code, owner_name,
                                owner_dept_id, progress, progress_auto, sort_order, dep_mode)
                          VALUES (?,?,?,?,'','',?,0,1,?,?)")
               ->execute([$r['project_id'], $r['goal_id'], $name, $t['kind'], $dId, $sort + $i, $r['dep_mode']]);
        }
    }
    echo "專案 {$r['project_id']}：{$r['task_name']} → " . implode('、', $names) . "\n";
    $n++;
}
if ($run) { $db->commit(); echo "已寫入 {$n} 列\n"; }
else { $db->rollBack(); echo "試算 {$n} 列（加 --run 才寫入）\n"; }
