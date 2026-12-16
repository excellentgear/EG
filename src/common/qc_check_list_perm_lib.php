<?php
if (!defined('RF_PR_JOIN_COND')) define('RF_PR_JOIN_COND', '((pr.position_id = m.position_id AND (pr.department_id = 0 OR pr.department_id = m.department_id)) OR (pr.position_id = 0 AND pr.department_id = m.department_id))');   // 部門＋職稱／部門全員(position_id=0) 的 JOIN 條件（唯一定義，見 role_features_helper.php）
// qc_check_list_perm_lib.php — QC 待驗清單（QC_check_list_test.php）的角色功能碼（唯一實作）
//
// ── 設計原則（2026-12-09 使用者要求「嚴禁影響現有使用者」）──────────────────────────
//   · 沒被指派任何「QC待驗」模組角色的人：完全維持原本行為，一個字都不變。
//   · 只有被指派了本模組角色（個人指派或部門＋職稱指派）的人，才依下面的功能碼限制。
//   · 全站管理員（系統角色 'all'）一律不受限。
//   · 本頁管理員（qcl_page_admin）＝本頁全部功能。
//
// 功能碼前綴 qcl_；模組代碼 qc_check_list（roles.module）。
// 後端寫入端點（src/store/_updateQC_check_list_*.php、_update_qc_completion.php）與頁面共用 qcl_can()。

if (!defined('QCL_MODULE')) define('QCL_MODULE', 'qc_check_list');

if (!function_exists('qcl_features')) {
    /** 功能清單：[group, code, label] */
    function qcl_features(): array {
        return [
            ['group' => '頁面存取', 'code' => 'qcl_view',      'label' => '開啟本頁（沒有這項＝進不來）'],
            ['group' => '頁面存取', 'code' => 'qcl_stats',     'label' => '統計（開啟統計視窗）'],
            ['group' => '頁面存取', 'code' => 'qcl_done_view', 'label' => 'QC完工紀錄（查詢已完工）'],
            ['group' => '檢驗判定', 'code' => 'qcl_inspect',   'label' => '檢驗：看得到並可按列上的【檢驗】按鈕（開啟檢驗結果輸入）'],
            ['group' => '檢驗判定', 'code' => 'qcl_judge',     'label' => '判定：異常／允收／特採／驗退，及新增報工（未在列表上）'],
            ['group' => '檢驗判定', 'code' => 'qcl_revert',    'label' => '改回待驗（撤銷已做的判定）'],
            ['group' => '檢驗判定', 'code' => 'qcl_complete',  'label' => '按【完成】（QC完工、含一鍵完成）'],
        ];
    }
}

if (!function_exists('qcl_codes')) {
    function qcl_codes(): array { return array_column(qcl_features(), 'code'); }
}

if (!function_exists('qcl_default_roles')) {
    /** 預設角色（role_code => [名稱, 說明, 功能碼]） */
    function qcl_default_roles(): array {
        $qc = ['qcl_view', 'qcl_stats', 'qcl_done_view', 'qcl_inspect', 'qcl_judge', 'qcl_complete'];
        return [
            'qcl_page_admin' => ['QC待驗 本頁管理員', '本頁全部功能（全站管理員另由系統角色「管理員」涵蓋）', qcl_codes()],
            'qcl_qc'         => ['QC待驗 品管', '開啟、統計、完工紀錄、判定、按完成', $qc],
            'qcl_qc_mgr'     => ['QC待驗 品管主管', '品管全部功能，另可「改回待驗」撤銷判定', array_merge($qc, ['qcl_revert'])],
            'qcl_sales_pm'   => ['QC待驗 業務/生管', '只看：開啟、統計、完工紀錄（不可判定）', ['qcl_view', 'qcl_stats', 'qcl_done_view']],
            'qcl_readonly'   => ['QC待驗 唯讀', '只能開啟與查看完工紀錄', ['qcl_view', 'qcl_done_view']],
        ];
    }
}

if (!function_exists('qcl_seed_roles')) {
    /** 建立預設角色（已存在者不動，管理員改過的功能碼不會被蓋掉）。可重複執行。 */
    function qcl_seed_roles(PDO $pdo): int {
        $made = 0;
        $chk = $pdo->prepare("SELECT role_id FROM roles WHERE role_code=? LIMIT 1");
        foreach (qcl_default_roles() as $code => $d) {
            $chk->execute([$code]);
            if ($chk->fetchColumn()) continue;
            $pdo->prepare("INSERT INTO roles (role_code, role_name, module, note, is_system) VALUES (?,?,?,?,0)")
                ->execute([$code, $d[0], QCL_MODULE, $d[1]]);
            $rid = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare("INSERT IGNORE INTO role_features (role_id, feature_code) VALUES (?,?)");
            foreach ($d[2] as $f) $ins->execute([$rid, $f]);
            $made++;
        }
        return $made;
    }
}

if (!function_exists('qcl_role_features')) {
    /**
     * @return array|null null＝不受限（沒有本模組角色、或全站管理員）；陣列＝本模組功能碼
     */
    function qcl_role_features(PDO $pdo, int $uid): ?array {
        static $cache = [];
        if (array_key_exists($uid, $cache)) return $cache[$uid];
        $res = null;
        if ($uid > 0) {
            try {
                require_once __DIR__ . '/role_features_helper.php';
                $feat = rf_resolve_features($pdo, $uid, QCL_MODULE);
                if (!in_array('all', $feat, true)) {
                    $mine = array_values(array_filter($feat, function ($c) { return strpos((string)$c, 'qcl_') === 0; }));
                    $res = $mine ? $mine : null;
                    if ($res !== null && in_array('qcl_page_admin', $res, true)) $res = qcl_codes();
                }
            } catch (Throwable $e) { $res = null; }
        }
        return $cache[$uid] = $res;
    }
}

if (!function_exists('qcl_role_names')) {
    /** 登入者目前的 QC待驗 模組角色名稱（個人指派優先，沒有才看部門＋職稱；與 rf_resolve_features 同一規則）。 */
    function qcl_role_names(PDO $pdo, int $uid): array {
        if ($uid <= 0) return [];
        try {
            $q = function ($sql) use ($pdo, $uid) {
                $st = $pdo->prepare($sql); $st->execute([$uid, QCL_MODULE]);
                return array_column($st->fetchAll(PDO::FETCH_ASSOC), 'role_name');
            };
            $names = $q("SELECT DISTINCT r.role_name FROM user_roles ur JOIN roles r ON r.role_id=ur.role_id WHERE ur.user_id=? AND r.module=?");
            if (!$names) {
                require_once __DIR__ . '/role_features_helper.php';
                $names = $q("SELECT DISTINCT r.role_name FROM user_department_position_map m
                             JOIN position_roles pr ON " . RF_PR_JOIN_COND . "
                             JOIN roles r ON r.role_id=pr.role_id WHERE m.user_id=? AND r.module=?");
            }
            return array_values($names);
        } catch (Throwable $e) { return []; }
    }
}

if (!function_exists('qcl_can')) {
    /** 這個人能不能做某功能（沒有本模組角色＝不受限＝true） */
    function qcl_can(PDO $pdo, int $uid, string $code): bool {
        $f = qcl_role_features($pdo, $uid);
        return $f === null ? true : in_array($code, $f, true);
    }
}

if (!function_exists('qcl_is_global_admin')) {
    function qcl_is_global_admin(PDO $pdo, int $uid): bool {
        try {
            require_once __DIR__ . '/role_features_helper.php';
            return in_array('all', rf_resolve_features($pdo, $uid, QCL_MODULE), true);
        } catch (Throwable $e) { return false; }
    }
}

if (!function_exists('qcl_guard_json')) {
    /** 寫入端點用：沒有權限就回 403 JSON 並結束。 */
    function qcl_guard_json(PDO $pdo, string $code, string $what = ''): void {
        $uid = (int)($_SESSION['id'] ?? 0);
        if (qcl_can($pdo, $uid, $code)) return;
        if (!headers_sent()) { http_response_code(403); header('Content-Type: application/json; charset=utf-8'); }
        echo json_encode(['success' => false, 'message' => '您的角色沒有「' . ($what ?: $code) . '」的權限']);
        exit;
    }
}
