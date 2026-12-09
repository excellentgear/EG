<?php
// 更改 BOM 綁定的料號（bom.d_setting_id）的唯一實作。使用端：views/pm/OreadyReply_ForPm_BaseOfTime_ajax.php
// 規則：
//  - 要有角色功能碼 oready_rebind_part（或本頁管理員）；唯讀角色一律不可
//  - 要先按料號旁的鎖頭輸入「本人登入密碼」解鎖（逐張 BOM、逐人、10 分鐘）
//  - 換到「不同客戶」的料號時，後端要求 confirm_client=1（前端會先跳確認並寫明原客戶→新客戶）
//  - 每次修改寫 audit_log（原料號／新料號／原客戶／新客戶）
require_once __DIR__ . '/role_features_helper.php';
require_once __DIR__ . '/confirm_password_lib.php';

const BPR_UNLOCK_TTL = 600;

if (!function_exists('bpr_is_admin')) {
    function bpr_is_admin(PDO $db, int $uid): bool {
        return oready_resolve_is_admin($db, $uid, '/EGsystem/views/pm/OreadyReply_ForPm_BaseOfTime.php');
    }
}

if (!function_exists('bpr_can_edit')) {
    /** 管理員，或持有 oready_rebind_part 且不是唯讀角色。 */
    function bpr_can_edit(PDO $db, int $uid): bool {
        if ($uid <= 0) return false;
        $f = rf_load_user_features($db, $uid);
        if (in_array('oready_readonly', $f, true)) return false;
        if (bpr_is_admin($db, $uid)) return true;
        return rf_has_feature($f, 'oready_rebind_part');
    }
}

if (!function_exists('bpr_unlock_mark')) {
    function bpr_unlock_mark(int $uid, string $bom): void { $_SESSION['bom_part_unlock'][$uid . ':' . $bom] = time(); }
}
if (!function_exists('bpr_unlock_valid')) {
    function bpr_unlock_valid(int $uid, string $bom): bool {
        $k = $uid . ':' . $bom;
        $t = (int)($_SESSION['bom_part_unlock'][$k] ?? 0);
        if (!$t) return false;
        if (time() - $t > BPR_UNLOCK_TTL) { unset($_SESSION['bom_part_unlock'][$k]); return false; }
        return true;
    }
}
if (!function_exists('bpr_unlock_clear')) {
    function bpr_unlock_clear(int $uid, string $bom): void { unset($_SESSION['bom_part_unlock'][$uid . ':' . $bom]); }
}
