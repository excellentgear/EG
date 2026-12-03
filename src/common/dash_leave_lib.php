<?php
// 首頁「員工特休」分頁的可見判定（唯一實作）：系統管理員(all) 或 角色「首頁特休檢視」(dash_leave_view)
if (!function_exists('eg_dash_leave_can_view')) {
    function eg_dash_leave_can_view(PDO $db, int $uid): bool {
        if ($uid <= 0) return false;
        try {
            $st = $db->prepare("SELECT 1 FROM user_roles ur
                JOIN roles r ON r.role_id = ur.role_id
                LEFT JOIN role_features rf ON rf.role_id = r.role_id
                WHERE ur.user_id = ? AND (rf.feature_code = 'all' OR r.role_code = 'dash_leave_view') LIMIT 1");
            $st->execute([$uid]);
            return (bool)$st->fetchColumn();
        } catch (Throwable $e) { return false; }
    }
}
