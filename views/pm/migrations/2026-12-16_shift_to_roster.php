<?php
/** 班別排班設定(shift_*) → 輪值排班表(roster_*) 統一。預設試算，--run 才寫入；可重複執行。
 *  舊表保留不刪（備份）。個人規則→roster_shift_default(個人例外)，並補 2026-01-01 起到昨天的歷史排班（KPI 稼動率用）。 */
require_once __DIR__ . '/../../../src/common/DBConnection.php';
require_once __DIR__ . '/../../../src/common/roster_lib.php';
$run = in_array('--run', $argv ?? []);
$pdo = (new DBConnection())->getPDO();
roster_shift_auto_ensure($pdo);
$map = [1 => 2, 2 => 3, 3 => 4];   // 舊 shift_type_id → roster_shift_type.id（名稱/時間已逐一對照相同）
$rules = $pdo->query("SELECT user_id,shift_type_id,effective_from FROM shift_schedule WHERE effective_to IS NULL")->fetchAll(PDO::FETCH_ASSOC);
$from = '2026-01-01'; $to = date('Y-m-d', strtotime('-1 day'));
$ctx = roster_workday_context($pdo, $from, $to);
$def = $pdo->prepare("INSERT IGNORE INTO roster_shift_default (scope,ref_id,shift_type_id,updated_by) VALUES ('user',?,?,0)");
$have = $pdo->prepare("SELECT 1 FROM roster_shift_assign WHERE user_id=? AND work_date=?");
$ins = $pdo->prepare("INSERT INTO roster_shift_assign (shift_type_id,user_id,work_date,created_by,auto_src) VALUES (?,?,?,0,1)");
$nd = 0; $na = 0;
foreach ($rules as $r) {
    $sid = $map[(int)$r['shift_type_id']] ?? 0; if (!$sid) continue;
    $uid = (int)$r['user_id'];
    if ($run) { $def->execute([$uid, $sid]); $nd += $def->rowCount(); }
    for ($d = new DateTime(max($from, $r['effective_from'])), $e = new DateTime($to); $d <= $e; $d->modify('+1 day')) {
        $ds = $d->format('Y-m-d'); if (!roster_is_workday($ds, $ctx)) continue;
        $have->execute([$uid, $ds]); if ($have->fetchColumn()) continue;
        if ($run) $ins->execute([$sid, $uid, $ds]); $na++;
    }
}
echo ($run ? '已寫入' : '試算') . "：個人規則 " . count($rules) . " 筆、新增預設 {$nd}、歷史排班 {$na} 筆\n";
