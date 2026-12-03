<?php
// BomTrack_API.php — BOM 追蹤功能後端 API
// 群組/規則/通知範圍/訂閱者/分享 的 CRUD，以及依規則計算匹配BOM清單、進度時間軸查詢。
session_start();
require_once __DIR__ . '/../common/api_guard.php';   // 在職狀態守門（離職/留停者一律 403）
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../common/role_features_helper.php';
require_once __DIR__ . '/../common/bom_track_notify.php';
require_once __DIR__ . '/../common/bom_client_lib.php';
require_once __DIR__ . '/../common/org_role_lib.php';     // eg_dept_subtree_ids()：部門＋子部門展開（分享到上層單位時用）   // 製令客戶名稱的唯一判定（料號主檔優先，非 bom.Client_Name 文字快取）

if (!isset($_SESSION['id'])) {
    echo json_encode(['success' => false, 'message' => '尚未登入']);
    exit;
}
$user_id = (int)$_SESSION['id'];

$conn = new DBConnection();
$db = $conn->getPDO();

// 全站二元權限：module='bom_track'
if (!rf_has_module_role($db, $user_id, 'bom_track')) {
    echo json_encode(['success' => false, 'message' => '請先申請權限', 'no_access' => true]);
    exit;
}
$is_admin = rf_has_feature(rf_load_user_features($db, $user_id), 'all');
bt_ensure_schema($db);

$action = $_POST['action'] ?? $_GET['action'] ?? '';
$response = ['success' => false, 'message' => '未知的 action: ' . $action];

// ── 共用小工具 ──────────────────────────────────────────────────────────
function bt_paginate_params() {
    $page = max(1, (int)($_POST['page'] ?? $_GET['page'] ?? 1));
    $pageSize = (int)($_POST['pageSize'] ?? $_GET['pageSize'] ?? 10);
    if (!in_array($pageSize, [5, 10, 20, 50], true)) $pageSize = 10;
    return [$page, $pageSize];
}

// 單一規則 → [SQL片段, 參數陣列]；match_mode='pattern' 時 rule_value 視為 LIKE 樣式(呼叫端已補好 % )
function bt_rule_condition(array $r) {
    $pattern = $r['match_mode'] === 'pattern';
    switch ($r['rule_type']) {
        case 'part':
            if ($pattern) {
                return ["bom.d_setting_id IN (SELECT d_id FROM d_setting WHERE D_Setting_Id LIKE ? OR Drawing_No LIKE ?)", [$r['rule_value'], $r['rule_value']]];
            }
            return ["bom.d_setting_id = ?", [(int)$r['rule_value']]];
        case 'bom':
            return [$pattern ? "bom.bom LIKE ?" : "bom.bom = ?", [$r['rule_value']]];
        case 'customer':
            // 客戶判定的三個來源，任一符合就算（2026-09-17 修）：
            //   ①本製令綁定的料號主檔客戶（`bom.d_setting_id` → `d_setting.Customer_Id`）
            //     ＝清單「客戶」欄顯示的那一家（`bom_client_lib.php` 的唯一判定）
            //   ②③所屬訂單的客戶（`bom.o_order_id` 直接綁、或 `bom_order_process_map` 多對多）
            // 原本只比對②③，而畫面上顯示的是①，於是出現「排除了『展驊/豐億』卻照樣列出來」——
            // 實測 B-1150911004：料號主檔是 5C006 展驊/豐億、訂單卻掛在 ZU004 豐億 底下，
            // 比對永遠對不上畫面上看到的那一家，而且完全不報錯。
            // ①②③ 是**聯集**（不是改成只看①）：原本比對得到的仍然比對得到，不會讓既有群組的BOM憑空消失。
            if ($pattern) {
                return ["(EXISTS (
                    SELECT 1 FROM d_setting ds_c
                    JOIN customer_list cl_c ON cl_c.customer_id = ds_c.Customer_Id
                    WHERE ds_c.d_id = bom.d_setting_id AND cl_c.customer LIKE ?
                ) OR EXISTS (
                    SELECT 1 FROM bom_order_process_map bopm
                    JOIN order_track ot ON ot.Order_id = bopm.order_id
                    JOIN customer_list cl ON cl.customer_id = ot.Client_name_ID
                    WHERE bopm.bom = bom.bom AND cl.customer LIKE ?
                ) OR EXISTS (
                    SELECT 1 FROM order_track ot2
                    JOIN customer_list cl2 ON cl2.customer_id = ot2.Client_name_ID
                    WHERE ot2.Order_id = bom.o_order_id AND cl2.customer LIKE ?
                ) OR (
                    -- 沒有綁料號主檔時，清單顯示的是 bom.Client_Name 這個文字快取，模糊比對一併涵蓋
                    NOT EXISTS (SELECT 1 FROM d_setting ds_n WHERE ds_n.d_id = bom.d_setting_id)
                    AND bom.Client_Name LIKE ?
                ))", [$r['rule_value'], $r['rule_value'], $r['rule_value'], $r['rule_value']]];
            }
            return ["(EXISTS (
                SELECT 1 FROM d_setting ds_c WHERE ds_c.d_id = bom.d_setting_id AND ds_c.Customer_Id = ?
            ) OR EXISTS (
                SELECT 1 FROM bom_order_process_map bopm
                JOIN order_track ot ON ot.Order_id = bopm.order_id
                WHERE bopm.bom = bom.bom AND ot.Client_name_ID = ?
            ) OR EXISTS (
                SELECT 1 FROM order_track ot2
                WHERE ot2.Order_id = bom.o_order_id AND ot2.Client_name_ID = ?
            ))", [$r['rule_value'], $r['rule_value'], $r['rule_value']]];
        case 'sales':
            if ($pattern) {
                // user.user_cname 是舊 latin1 欄位，中文樣式比對需 CONVERT
                return ["(EXISTS (
                    SELECT 1 FROM bom_order_process_map bopm
                    JOIN order_track ot ON ot.Order_id = bopm.order_id
                    JOIN customer_sales cs ON cs.customer_id = ot.Client_name_ID AND cs.role='primary' AND cs.is_active=1
                    JOIN user u ON u.id = cs.user_id
                    WHERE bopm.bom = bom.bom AND CONVERT(u.user_cname USING utf8mb4) LIKE ?
                ) OR EXISTS (
                    SELECT 1 FROM order_track ot2
                    JOIN customer_sales cs2 ON cs2.customer_id = ot2.Client_name_ID AND cs2.role='primary' AND cs2.is_active=1
                    JOIN user u2 ON u2.id = cs2.user_id
                    WHERE ot2.Order_id = bom.o_order_id AND CONVERT(u2.user_cname USING utf8mb4) LIKE ?
                ))", [$r['rule_value'], $r['rule_value']]];
            }
            return ["(EXISTS (
                SELECT 1 FROM bom_order_process_map bopm
                JOIN order_track ot ON ot.Order_id = bopm.order_id
                JOIN customer_sales cs ON cs.customer_id = ot.Client_name_ID AND cs.role='primary' AND cs.is_active=1
                WHERE bopm.bom = bom.bom AND cs.user_id = ?
            ) OR EXISTS (
                SELECT 1 FROM order_track ot2
                JOIN customer_sales cs2 ON cs2.customer_id = ot2.Client_name_ID AND cs2.role='primary' AND cs2.is_active=1
                WHERE ot2.Order_id = bom.o_order_id AND cs2.user_id = ?
            ))", [(int)$r['rule_value'], (int)$r['rule_value']]];
        case 'note':
            // 只支援模糊比對；比對 bom_ing.single_bet_ps —— 即 OreadyReply_ForPm_BaseOfTime.php
            // 「BOM/製程備註(游標在此欄時表單不更新)」欄位手動輸入按Enter即存的那個欄位(_update_single_bet_ps.php)
            return ["EXISTS (SELECT 1 FROM bom_ing bi_note WHERE bi_note.bom = bom.bom AND bi_note.single_bet_ps LIKE ?)", [$r['rule_value']]];
        case 'due_range':
            if ($r['due_range_type'] === 'fixed' && $r['due_from'] && $r['due_to']) {
                return ["bom.Delivery_date BETWEEN ? AND ?", [$r['due_from'], $r['due_to']]];
            } elseif ($r['due_range_type'] === 'relative'
                && $r['due_relative_from_days'] !== null && $r['due_relative_to_days'] !== null) {
                return ["bom.Delivery_date BETWEEN DATE_ADD(CURDATE(), INTERVAL ? DAY) AND DATE_ADD(CURDATE(), INTERVAL ? DAY)", [(int)$r['due_relative_from_days'], (int)$r['due_relative_to_days']]];
            }
            return [null, []];
    }
    return [null, []];
}

// 依群組已存規則，組出 bom 表的篩選條件：
// 條件組內：同一種規則類型是 OR 聯集(例如一次勾選多個料號 = 符合任一個即可)，
//           不同規則類型之間是 AND 交集(例如「料號」+「客戶」= 兩者都要符合才算)；
// 條件組之間：OR 聯集(讓 AND/OR 可以混用，例如 (料號=A AND 客戶=X) OR (料號=B))；
// 排除規則不分條件組、一律全域套用：最後再 AND NOT(排除規則1) AND NOT(排除規則2)... 扣除。
// cond_group_id 為 NULL 的納入規則歸在同一個虛擬條件組(尚未材質化前的預設條件組1)。
function bt_build_rule_where(PDO $db, int $groupId) {
    $st = $db->prepare("SELECT * FROM bom_watch_rule WHERE group_id = ? ORDER BY rule_id ASC");
    $st->execute([$groupId]);
    $rules = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rules) return [null, []]; // 沒有規則 → 不匹配任何BOM

    $includeByCondGroup = []; // cond_group_id(0=尚未材質化的預設組) => rule_type => ['sql'=>[], 'params'=>[]]
    $excludeParts = []; $excludeParams = [];
    foreach ($rules as $r) {
        [$sql, $params] = bt_rule_condition($r);
        if ($sql === null) continue;
        if (!empty($r['is_exclude'])) {
            $excludeParts[] = "NOT ($sql)";
            $excludeParams = array_merge($excludeParams, $params);
        } else {
            $cg = (int)($r['cond_group_id'] ?? 0);
            $t = $r['rule_type'];
            if (!isset($includeByCondGroup[$cg])) $includeByCondGroup[$cg] = [];
            if (!isset($includeByCondGroup[$cg][$t])) $includeByCondGroup[$cg][$t] = ['sql' => [], 'params' => []];
            $includeByCondGroup[$cg][$t]['sql'][] = $sql;
            $includeByCondGroup[$cg][$t]['params'] = array_merge($includeByCondGroup[$cg][$t]['params'], $params);
        }
    }
    if (!$includeByCondGroup) return [null, []]; // 排除規則沒有納入規則可扣，等同無規則

    $orParts = []; $params = [];
    foreach ($includeByCondGroup as $byType) {
        $andParts = [];
        foreach ($byType as $grp) {
            $andParts[] = '(' . implode(' OR ', $grp['sql']) . ')';
            $params = array_merge($params, $grp['params']);
        }
        $orParts[] = '(' . implode(' AND ', $andParts) . ')';
    }
    $where = count($orParts) > 1 ? ('(' . implode(' OR ', $orParts) . ')') : $orParts[0];
    if ($excludeParts) {
        $where .= ' AND ' . implode(' AND ', $excludeParts);
        $params = array_merge($params, $excludeParams);
    }
    return [$where, $params];
}

// 「排除已結案」快照：把目前已符合規則且已結案(processing_state=1)的BOM寫入永久黑名單(INSERT IGNORE不重複)，
// 回傳新增筆數。呼叫端負責決定何時觸發(開啟開關當下 / 使用者按「重新整理快照」)。
function bt_snapshot_closed_boms(PDO $db, int $groupId) {
    [$whereRule, $params] = bt_build_rule_where($db, $groupId);
    if ($whereRule === null) return 0;
    $st = $db->prepare("SELECT bom.bom FROM bom WHERE $whereRule AND bom.processing_state = 1");
    $st->execute($params);
    $boms = $st->fetchAll(PDO::FETCH_COLUMN);
    if (!$boms) return 0;
    $ins = $db->prepare("INSERT IGNORE INTO bom_watch_closed_snapshot (group_id, bom) VALUES (?, ?)");
    $n = 0;
    foreach ($boms as $b) { $ins->execute([$groupId, $b]); $n += $ins->rowCount(); }
    return $n;
}

// 開關是開著的話就補一次快照，回傳 ['added'=>本次新增, 'count'=>目前排除總數]。
// 為什麼「每次新增規則」都要補：使用者的實際操作順序是「先勾排除已結案 → 再一條一條加規則」，
// 而勾選當下群組往往一條規則都還沒有（bt_build_rule_where 回 null＝直接回 0 筆），
// 於是快照永遠是空的、已結案的BOM照樣整片列出來，而且畫面上不會有任何錯誤訊息。
// 語意維持不變：排除的是「該規則納入當下就已經結案」的BOM，納入之後才結案的仍會顯示。
function bt_snapshot_if_enabled(PDO $db, int $groupId) {
    $st = $db->prepare("SELECT exclude_closed_snapshot FROM bom_watch_group WHERE group_id=?");
    $st->execute([$groupId]);
    if ((int)$st->fetchColumn() !== 1) return ['added' => 0, 'count' => 0, 'enabled' => 0];
    $added = bt_snapshot_closed_boms($db, $groupId);
    $cnt = $db->prepare("SELECT COUNT(*) FROM bom_watch_closed_snapshot WHERE group_id=?");
    $cnt->execute([$groupId]);
    return ['added' => $added, 'count' => (int)$cnt->fetchColumn(), 'enabled' => 1];
}

// 使用者目前所屬的所有部門ID（含主要+兼職）
function bt_user_dept_ids(PDO $db, int $userId) {
    $st = $db->prepare("SELECT DISTINCT department_id FROM user_department_position_map WHERE user_id = ?");
    $st->execute([$userId]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

// 群組可見範圍欄位（2026-09-17 新增）：
//   private＝私人（只有擁有者＋「分享設定」裡指名的部門/人員）— 既有群組一律預設這個，行為與過去完全相同
//   dept   ＝擁有者所屬部門（含兼職所在部門）的同事都看得到
//   public ＝所有有「BOM追蹤」權限的人都看得到
// 可重複執行；欄位已存在就什麼都不做。
function bt_ensure_schema(PDO $db) {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $st = $db->query("SHOW COLUMNS FROM bom_watch_group LIKE 'visibility'");
        if (!$st->fetch(PDO::FETCH_ASSOC)) {
            $db->exec("ALTER TABLE bom_watch_group
                       ADD COLUMN visibility ENUM('private','dept','public') NOT NULL DEFAULT 'private'
                       COMMENT '可見範圍：private=私人(擁有者+分享對象) dept=擁有者所屬部門 public=所有有BOM追蹤權限者'");
        }
    } catch (Throwable $e) { /* 建不出來時不讓整個 API 壞掉，後續查詢會自行報錯 */ }
}

function bt_visibility_label(string $v) {
    return ['private' => '私人', 'dept' => '部門', 'public' => '公開'][$v] ?? '私人';
}

// 使用者所屬部門 ＋ 這些部門的所有上層部門（含自己）。
// 組織是樹狀的（`department.parent_id`：資材部→生管/採購/倉管組），
// 分享對象若選了「資材部」，底下生管組的人也必須看得到——
// 只比對 `udpm.department_id = 分享的部門id` 的話，分享到課級/部級單位會**一個人都看不到而且不報錯**。
function bt_user_dept_scope(PDO $db, int $userId) {
    $st = $db->prepare("WITH RECURSIVE t AS (
                            SELECT d.id, d.parent_id FROM department d
                            JOIN user_department_position_map m ON m.department_id = d.id
                            WHERE m.user_id = ?
                            UNION ALL
                            SELECT p.id, p.parent_id FROM department p JOIN t ON t.parent_id = p.id)
                        SELECT DISTINCT id FROM t");
    $st->execute([$userId]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

// 兩個人是否至少共處一個部門（含兼職）— 「部門群組」的可見判定
// 「部門群組」：擁有者所屬單位（或其上層單位）＝檢視者所屬單位時看得到。
// 例：業務課的人設成部門群組，業務課底下各組的人也看得到；反過來（組員設定、課長看）不成立，
// 那種情況請改用「公開」或在分享對象指名。
function bt_same_dept(PDO $db, int $ownerId, int $userId) {
    $owner = bt_user_dept_ids($db, $ownerId);
    $viewerScope = bt_user_dept_scope($db, $userId);   // 檢視者的部門＋其上層
    return (bool)array_intersect($owner, $viewerScope);
}

// 群組「可修改」檢查：只有擁有者或全域管理員。
// 與 bt_can_access_group()（可檢視）刻意分開：被分享者/部門/公開群組的檢視者只能看，
// 不可以改規則、改通知對象、改分享設定——否則別人會默默把你的群組規則改掉且完全看不出來。
function bt_can_edit_group(PDO $db, int $groupId, int $userId, bool $isAdmin) {
    if ($isAdmin) return true;
    $st = $db->prepare("SELECT owner_user_id FROM bom_watch_group WHERE group_id = ?");
    $st->execute([$groupId]);
    $owner = $st->fetchColumn();
    return $owner !== false && (int)$owner === $userId;
}

// 由通知範圍(scope_id)反查所屬群組，用於訂閱者相關 action 的守門
function bt_group_of_scope(PDO $db, int $scopeId) {
    $st = $db->prepare("SELECT group_id FROM bom_watch_notify_scope WHERE scope_id = ?");
    $st->execute([$scopeId]);
    $gid = $st->fetchColumn();
    return $gid === false ? 0 : (int)$gid;
}

// 群組存取檢查：擁有者、被分享者(個人或所屬部門)、或全域管理員，回傳 bool
function bt_can_access_group(PDO $db, int $groupId, int $userId, bool $isAdmin) {
    if ($isAdmin) return true;
    $st = $db->prepare("SELECT owner_user_id, visibility FROM bom_watch_group WHERE group_id = ?");
    $st->execute([$groupId]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if (!$g) return false;
    $owner = (int)$g['owner_user_id'];
    if ($owner === $userId) return true;
    $vis = $g['visibility'] ?? 'private';
    if ($vis === 'public') return true;
    if ($vis === 'dept' && bt_same_dept($db, $owner, $userId)) return true;
    $st2 = $db->prepare("SELECT 1 FROM bom_watch_share WHERE group_id = ? AND target_type='user' AND target_id = ? LIMIT 1");
    $st2->execute([$groupId, $userId]);
    if ($st2->fetchColumn()) return true;
    // 分享到部門：比對「我的部門＋所有上層部門」，所以分享給上層單位（部/課）時底下組的人也看得到
    $deptIds = bt_user_dept_scope($db, $userId);
    if ($deptIds) {
        $in = implode(',', array_fill(0, count($deptIds), '?'));
        $st3 = $db->prepare("SELECT 1 FROM bom_watch_share WHERE group_id = ? AND target_type='dept' AND target_id IN ($in) LIMIT 1");
        $st3->execute(array_merge([$groupId], $deptIds));
        if ($st3->fetchColumn()) return true;
    }
    return false;
}

// 展開一組 target 代碼(user-123 / dept-5)為使用者ID清單(部門會展開為目前成員)
function bt_expand_targets(PDO $db, array $codes) {
    $userIds = [];
    foreach ($codes as $code) {
        if (!preg_match('/^(user|dept)-(\d+)$/', $code, $m)) continue;
        if ($m[1] === 'user') {
            $userIds[] = (int)$m[2];
        } else {
            $st = $db->prepare("SELECT DISTINCT user_id FROM user_department_position_map WHERE department_id = ?");
            $st->execute([(int)$m[2]]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $uid) $userIds[] = (int)$uid;
        }
    }
    return array_values(array_unique(array_filter($userIds)));
}

// 顯示用：單一使用者的姓名+主要部門/職稱+兼職部門/職稱
function bt_user_display(PDO $db, int $userId) {
    $st = $db->prepare("
        SELECT u.user_cname,
               d.name AS dept_name, p.name AS pos_name
        FROM user u
        LEFT JOIN user_department_position_map udpm ON udpm.user_id = u.id AND udpm.is_main = 1
        LEFT JOIN department d ON d.id = udpm.department_id
        LEFT JOIN position p ON p.id = udpm.position_id
        WHERE u.id = ?
    ");
    $st->execute([$userId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $st2 = $db->prepare("
        SELECT d.name AS dept_name, p.name AS pos_name
        FROM user_department_position_map udpm
        LEFT JOIN department d ON d.id = udpm.department_id
        LEFT JOIN position p ON p.id = udpm.position_id
        WHERE udpm.user_id = ? AND udpm.is_main = 0
    ");
    $st2->execute([$userId]);
    $concurrent = $st2->fetchAll(PDO::FETCH_ASSOC);
    return [
        'user_cname' => $row['user_cname'],
        'dept_name' => $row['dept_name'],
        'pos_name' => $row['pos_name'],
        'concurrent' => array_map(function ($c) { return trim(($c['dept_name'] ?: '') . '/' . ($c['pos_name'] ?: '')); }, $concurrent),
    ];
}

switch ($action) {

    case 'get_access': {
        $response = ['success' => true, 'has_access' => true, 'is_admin' => $is_admin];
        break;
    }

    // ── 群組 ─────────────────────────────────────────────────────────
    case 'list_groups': {
        try {
            if ($is_admin) {
                // 管理員看得到全公司的群組（鐵律：管理者固定擁有全部權限）。
                // relation 一律標成 'owner' 會讓別人的群組在下拉裡看起來像自己建的
                // （實測畫面上出現兩個一模一樣的「豐億」，使用者以為「新增的群組都變成公開」），
                // 所以這裡分成 own（自己的）/ admin（別人的，管理員身分看到）兩種，前端會把擁有者印出來。
                $rows = $db->prepare("
                    SELECT g.group_id, g.group_name, g.owner_user_id, u.user_cname AS owner_name, g.visibility,
                           CASE WHEN g.owner_user_id = ? THEN 'owner' ELSE 'admin' END AS relation
                    FROM bom_watch_group g
                    JOIN user u ON u.id = g.owner_user_id
                    ORDER BY g.created_at DESC
                ");
                $rows->execute([$user_id]);
            } else {
                // 分享對象存在 bom_watch_share.target_type/target_id（user=個人、dept=整個部門），
                // 而非 shared_with_user_id（該欄不存在）。可見群組 = 自己擁有 OR 公開 OR 部門群組且與擁有者同部門
                // OR 被個人分享 OR 所屬部門被分享，與 bt_can_access_group() 判斷邏輯一致。
                // 「我的部門＋所有上層部門」：分享給上層單位（部/課）時，底下組的人也要看得到，
                // 判定與 bt_can_access_group() 共用同一支 bt_user_dept_scope()。
                $deptScope = bt_user_dept_scope($db, $user_id);
                $inDept = $deptScope ? implode(',', array_fill(0, count($deptScope), '?')) : 'NULL';
                $rows = $db->prepare("
                    SELECT g.group_id, g.group_name, g.owner_user_id, u.user_cname AS owner_name, g.visibility,
                           CASE WHEN g.owner_user_id = ? THEN 'owner' ELSE 'shared' END AS relation
                    FROM bom_watch_group g
                    JOIN user u ON u.id = g.owner_user_id
                    WHERE g.owner_user_id = ?
                       OR g.visibility = 'public'
                       OR (g.visibility = 'dept' AND EXISTS (
                             SELECT 1 FROM user_department_position_map m_own
                             WHERE m_own.user_id = g.owner_user_id AND m_own.department_id IN ($inDept)))
                       OR EXISTS (SELECT 1 FROM bom_watch_share s
                                  WHERE s.group_id = g.group_id AND s.target_type='user' AND s.target_id = ?)
                       OR EXISTS (SELECT 1 FROM bom_watch_share s2
                                  WHERE s2.group_id = g.group_id AND s2.target_type='dept' AND s2.target_id IN ($inDept))
                    ORDER BY g.created_at DESC
                ");
                $rows->execute(array_merge([$user_id, $user_id], $deptScope, [$user_id], $deptScope));
            }
            $data = $rows->fetchAll(PDO::FETCH_ASSOC);
            foreach ($data as &$g) {
                $g['visibility'] = $g['visibility'] ?: 'private';
                $g['visibility_label'] = bt_visibility_label($g['visibility']);
                $g['is_mine'] = ((int)$g['owner_user_id'] === $user_id) ? 1 : 0;
                $g['can_edit'] = ($g['is_mine'] || $is_admin) ? 1 : 0;
            }
            unset($g);
            $response = ['success' => true, 'data' => $data];
        } catch (Throwable $e) { $response = ['success' => false, 'message' => $e->getMessage()]; }
        break;
    }

    case 'save_group': {
        $groupId = (int)($_POST['group_id'] ?? 0);
        $name = trim($_POST['group_name'] ?? '');
        if ($name === '') { $response = ['success' => false, 'message' => '請輸入群組名稱']; break; }
        try {
            if ($groupId) {
                if (!bt_can_edit_group($db, $groupId, $user_id, $is_admin)) {
                    $response = ['success' => false, 'message' => '無權限修改此群組']; break;
                }
                $db->prepare("UPDATE bom_watch_group SET group_name=? WHERE group_id=?")->execute([$name, $groupId]);
                $response = ['success' => true, 'group_id' => $groupId];
            } else {
                $db->prepare("INSERT INTO bom_watch_group (group_name, owner_user_id) VALUES (?, ?)")
                    ->execute([$name, $user_id]);
                $response = ['success' => true, 'group_id' => (int)$db->lastInsertId()];
            }
        } catch (Throwable $e) { $response = ['success' => false, 'message' => $e->getMessage()]; }
        break;
    }

    case 'delete_group': {
        $groupId = (int)($_POST['group_id'] ?? 0);
        try {
            $st = $db->prepare("SELECT owner_user_id FROM bom_watch_group WHERE group_id=?");
            $st->execute([$groupId]);
            $owner = $st->fetchColumn();
            if ($owner === false) { $response = ['success' => false, 'message' => '找不到群組']; break; }
            if (!$is_admin && (int)$owner !== $user_id) { $response = ['success' => false, 'message' => '只有擁有者或管理員可以刪除']; break; }

            $db->beginTransaction();
            $scopeIds = $db->prepare("SELECT scope_id FROM bom_watch_notify_scope WHERE group_id=?");
            $scopeIds->execute([$groupId]);
            $ids = $scopeIds->fetchAll(PDO::FETCH_COLUMN);
            if ($ids) {
                $in = implode(',', array_fill(0, count($ids), '?'));
                $db->prepare("DELETE FROM bom_watch_subscriber WHERE scope_id IN ($in)")->execute($ids);
            }
            $db->prepare("DELETE FROM bom_watch_notify_scope WHERE group_id=?")->execute([$groupId]);
            $db->prepare("DELETE FROM bom_watch_rule WHERE group_id=?")->execute([$groupId]);
            $db->prepare("DELETE FROM bom_watch_cond_group WHERE group_id=?")->execute([$groupId]);
            $db->prepare("DELETE FROM bom_watch_closed_snapshot WHERE group_id=?")->execute([$groupId]);
            $db->prepare("DELETE FROM bom_watch_share WHERE group_id=?")->execute([$groupId]);
            $db->prepare("DELETE FROM bom_watch_group WHERE group_id=?")->execute([$groupId]);
            $db->commit();
            $response = ['success' => true];
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $response = ['success' => false, 'message' => $e->getMessage()];
        }
        break;
    }

    // ── 規則 ─────────────────────────────────────────────────────────
    case 'get_rules': {
        $groupId = (int)($_GET['group_id'] ?? 0);
        if (!bt_can_access_group($db, $groupId, $user_id, $is_admin)) { $response = ['success' => false, 'message' => '無權限']; break; }
        try {
            $st = $db->prepare("SELECT * FROM bom_watch_rule WHERE group_id=? ORDER BY rule_id ASC");
            $st->execute([$groupId]);
            $rules = $st->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rules as &$r) {
                $r['rule_value_label'] = null;
                if ($r['match_mode'] === 'pattern') {
                    // 模糊比對：規則值本身就是使用者輸入的樣式文字，不需再查名稱
                    $r['rule_value_label'] = $r['rule_value'] . '（模糊比對）';
                    continue;
                }
                switch ($r['rule_type']) {
                    case 'part':
                        $q = $db->prepare("SELECT D_Setting_Id FROM d_setting WHERE d_id=?");
                        $q->execute([(int)$r['rule_value']]);
                        $r['rule_value_label'] = $q->fetchColumn() ?: $r['rule_value'];
                        break;
                    case 'bom':
                        $r['rule_value_label'] = $r['rule_value'];
                        break;
                    case 'customer':
                        $q = $db->prepare("SELECT customer FROM customer_list WHERE customer_id=?");
                        $q->execute([$r['rule_value']]);
                        $r['rule_value_label'] = $q->fetchColumn() ?: $r['rule_value'];
                        break;
                    case 'sales':
                        $q = $db->prepare("SELECT user_cname FROM user WHERE id=?");
                        $q->execute([(int)$r['rule_value']]);
                        $r['rule_value_label'] = $q->fetchColumn() ?: $r['rule_value'];
                        break;
                }
            }
            unset($r);
            $response = ['success' => true, 'data' => $rules];
        } catch (Throwable $e) { $response = ['success' => false, 'message' => $e->getMessage()]; }
        break;
    }

    // 新增規則。exact模式支援一次多選：rule_values 傳 JSON 陣列（["12","34",...]），逐一各建一筆；
    // pattern模式一次一個樣式：rule_value 傳文字（前端已包好 % 萬用字元）。is_exclude=1 代表這是排除規則。
    // cond_group_id：這筆規則屬於哪個條件組(同組AND、組間OR)；排除規則不分組，一律存NULL(全域套用)。
    case 'save_rule': {
        $groupId = (int)($_POST['group_id'] ?? 0);
        if (!bt_can_edit_group($db, $groupId, $user_id, $is_admin)) { $response = ['success' => false, 'message' => '無權限']; break; }
        $ruleType = $_POST['rule_type'] ?? '';
        if (!in_array($ruleType, ['part', 'bom', 'customer', 'sales', 'due_range', 'note'], true)) {
            $response = ['success' => false, 'message' => '不支援的規則類型']; break;
        }
        $matchMode = ($ruleType === 'note' || ($_POST['match_mode'] ?? '') === 'pattern') ? 'pattern' : 'exact';
        $isExclude = !empty($_POST['is_exclude']) ? 1 : 0;
        $condGroupIdRaw = (int)($_POST['cond_group_id'] ?? 0);
        $condGroupId = ($isExclude || $condGroupIdRaw <= 0) ? null : $condGroupIdRaw;
        try {
            if ($ruleType === 'due_range') {
                $rangeType = ($_POST['due_range_type'] ?? '') === 'relative' ? 'relative' : 'fixed';
                $db->prepare("INSERT INTO bom_watch_rule
                    (group_id, cond_group_id, rule_type, is_exclude, due_range_type, due_from, due_to, due_relative_from_days, due_relative_to_days)
                    VALUES (?, ?, 'due_range', ?, ?, ?, ?, ?, ?)")
                    ->execute([
                        $groupId, $condGroupId, $isExclude, $rangeType,
                        $rangeType === 'fixed' ? ($_POST['due_from'] ?? null) : null,
                        $rangeType === 'fixed' ? ($_POST['due_to'] ?? null) : null,
                        $rangeType === 'relative' ? (int)($_POST['due_relative_from_days'] ?? 0) : null,
                        $rangeType === 'relative' ? (int)($_POST['due_relative_to_days'] ?? 0) : null,
                    ]);
                $response = ['success' => true, 'rule_id' => (int)$db->lastInsertId()];
            } elseif ($matchMode === 'pattern') {
                $val = trim($_POST['rule_value'] ?? '');
                if ($val === '') { $response = ['success' => false, 'message' => '請輸入模糊比對樣式']; break; }
                $db->prepare("INSERT INTO bom_watch_rule (group_id, cond_group_id, rule_type, rule_value, match_mode, is_exclude) VALUES (?, ?, ?, ?, 'pattern', ?)")
                    ->execute([$groupId, $condGroupId, $ruleType, '%' . $val . '%', $isExclude]);
                $response = ['success' => true, 'rule_id' => (int)$db->lastInsertId()];
            } else {
                $values = json_decode($_POST['rule_values'] ?? '[]', true);
                if (!is_array($values) || !$values) {
                    $single = trim($_POST['rule_value'] ?? '');
                    if ($single === '') { $response = ['success' => false, 'message' => '請選擇至少一筆']; break; }
                    $values = [$single];
                }
                $ins = $db->prepare("INSERT INTO bom_watch_rule (group_id, cond_group_id, rule_type, rule_value, match_mode, is_exclude) VALUES (?, ?, ?, ?, 'exact', ?)");
                $lastId = 0;
                foreach ($values as $v) {
                    $v = trim((string)$v);
                    if ($v === '') continue;
                    $ins->execute([$groupId, $condGroupId, $ruleType, $v, $isExclude]);
                    $lastId = (int)$db->lastInsertId();
                }
                $response = ['success' => true, 'rule_id' => $lastId, 'count' => count($values)];
            }
            // 新加的規則若比對到「現在已經結案」的BOM，在開關是開著的情況下一併納入永久排除清單
            $snap = bt_snapshot_if_enabled($db, $groupId);
            $response['exclude_closed_enabled'] = $snap['enabled'];
            $response['snapshot_added'] = $snap['added'];
            $response['snapshot_count'] = $snap['count'];
        } catch (Throwable $e) { $response = ['success' => false, 'message' => $e->getMessage()]; }
        break;
    }

    // ── 條件組（AND/OR混用：組內AND、組間OR）────────────────────────────
    case 'list_cond_groups': {
        $groupId = (int)($_GET['group_id'] ?? 0);
        if (!bt_can_access_group($db, $groupId, $user_id, $is_admin)) { $response = ['success' => false, 'message' => '無權限']; break; }
        try {
            $st = $db->prepare("SELECT cond_group_id, label, sort_order FROM bom_watch_cond_group WHERE group_id=? ORDER BY sort_order ASC, cond_group_id ASC");
            $st->execute([$groupId]);
            $groups = $st->fetchAll(PDO::FETCH_ASSOC);
            if (!$groups) {
                // 尚未材質化：顯示一個虛擬的「條件組1」代表目前唯一的(預設)條件組，供使用者加規則進去
                $groups = [['cond_group_id' => 0, 'label' => '條件組1', 'sort_order' => 1]];
            }
            $response = ['success' => true, 'data' => $groups];
        } catch (Throwable $e) { $response = ['success' => false, 'message' => $e->getMessage()]; }
        break;
    }

    // 新增條件組：若目前規則仍掛在「未材質化的預設條件組(cond_group_id=NULL)」下，先把它們材質化成正式的
    // 條件組1，使用者才看得到條件組1確實存在，再建立新的條件組。
    case 'add_cond_group': {
        $groupId = (int)($_POST['group_id'] ?? 0);
        if (!bt_can_edit_group($db, $groupId, $user_id, $is_admin)) { $response = ['success' => false, 'message' => '無權限']; break; }
        try {
            $db->beginTransaction();
            $chk = $db->prepare("SELECT COUNT(*) FROM bom_watch_rule WHERE group_id=? AND cond_group_id IS NULL AND is_exclude=0");
            $chk->execute([$groupId]);
            if ((int)$chk->fetchColumn() > 0) {
                $existingCg = $db->prepare("SELECT COUNT(*) FROM bom_watch_cond_group WHERE group_id=?");
                $existingCg->execute([$groupId]);
                if ((int)$existingCg->fetchColumn() === 0) {
                    $db->prepare("INSERT INTO bom_watch_cond_group (group_id, label, sort_order) VALUES (?, '條件組1', 1)")->execute([$groupId]);
                    $firstCgId = (int)$db->lastInsertId();
                    $db->prepare("UPDATE bom_watch_rule SET cond_group_id=? WHERE group_id=? AND cond_group_id IS NULL AND is_exclude=0")->execute([$firstCgId, $groupId]);
                }
            }
            $maxOrd = $db->prepare("SELECT COALESCE(MAX(sort_order),0) FROM bom_watch_cond_group WHERE group_id=?");
            $maxOrd->execute([$groupId]);
            $nextOrd = (int)$maxOrd->fetchColumn() + 1;
            $label = trim($_POST['label'] ?? '');
            if ($label === '') $label = '條件組' . $nextOrd;
            $db->prepare("INSERT INTO bom_watch_cond_group (group_id, label, sort_order) VALUES (?, ?, ?)")->execute([$groupId, $label, $nextOrd]);
            $newId = (int)$db->lastInsertId();
            $db->commit();
            $response = ['success' => true, 'cond_group_id' => $newId];
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $response = ['success' => false, 'message' => $e->getMessage()];
        }
        break;
    }

    case 'delete_cond_group': {
        $cgId = (int)($_POST['cond_group_id'] ?? 0);
        try {
            $st = $db->prepare("SELECT group_id FROM bom_watch_cond_group WHERE cond_group_id=?");
            $st->execute([$cgId]);
            $groupId = $st->fetchColumn();
            if ($groupId === false) { $response = ['success' => false, 'message' => '找不到條件組']; break; }
            if (!bt_can_edit_group($db, (int)$groupId, $user_id, $is_admin)) { $response = ['success' => false, 'message' => '無權限']; break; }
            $cntSt = $db->prepare("SELECT COUNT(*) FROM bom_watch_cond_group WHERE group_id=?");
            $cntSt->execute([$groupId]);
            if ((int)$cntSt->fetchColumn() <= 1) { $response = ['success' => false, 'message' => '至少要保留一個條件組']; break; }
            $db->beginTransaction();
            $db->prepare("DELETE FROM bom_watch_rule WHERE cond_group_id=?")->execute([$cgId]);
            $db->prepare("DELETE FROM bom_watch_cond_group WHERE cond_group_id=?")->execute([$cgId]);
            $db->commit();
            $response = ['success' => true];
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $response = ['success' => false, 'message' => $e->getMessage()];
        }
        break;
    }

    // ── 排除已結案（以開啟開關當下的快照為準，之後才結案的仍顯示）────────
    case 'get_group_settings': {
        $groupId = (int)($_GET['group_id'] ?? 0);
        if (!bt_can_access_group($db, $groupId, $user_id, $is_admin)) { $response = ['success' => false, 'message' => '無權限']; break; }
        try {
            $st = $db->prepare("SELECT exclude_closed_snapshot, visibility, owner_user_id FROM bom_watch_group WHERE group_id=?");
            $st->execute([$groupId]);
            $g = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            $enabled = (int)($g['exclude_closed_snapshot'] ?? 0);
            $cnt = $db->prepare("SELECT COUNT(*) FROM bom_watch_closed_snapshot WHERE group_id=?");
            $cnt->execute([$groupId]);
            $response = ['success' => true, 'exclude_closed_snapshot' => $enabled,
                         'snapshot_count' => (int)$cnt->fetchColumn(),
                         'visibility' => $g['visibility'] ?: 'private',
                         'can_edit' => bt_can_edit_group($db, $groupId, $user_id, $is_admin) ? 1 : 0];
        } catch (Throwable $e) { $response = ['success' => false, 'message' => $e->getMessage()]; }
        break;
    }

    case 'toggle_exclude_closed': {
        $groupId = (int)($_POST['group_id'] ?? 0);
        if (!bt_can_edit_group($db, $groupId, $user_id, $is_admin)) { $response = ['success' => false, 'message' => '無權限']; break; }
        $enable = !empty($_POST['enable']);
        try {
            $db->prepare("UPDATE bom_watch_group SET exclude_closed_snapshot=? WHERE group_id=?")->execute([$enable ? 1 : 0, $groupId]);
            if ($enable) {
                bt_snapshot_closed_boms($db, $groupId);
            } else {
                // 關閉時清空快照，下次重開會以「重開當下」的狀態重新快照，不沿用舊的排除清單
                $db->prepare("DELETE FROM bom_watch_closed_snapshot WHERE group_id=?")->execute([$groupId]);
            }
            $cnt = $db->prepare("SELECT COUNT(*) FROM bom_watch_closed_snapshot WHERE group_id=?");
            $cnt->execute([$groupId]);
            $response = ['success' => true, 'enabled' => $enable, 'snapshot_count' => (int)$cnt->fetchColumn()];
        } catch (Throwable $e) { $response = ['success' => false, 'message' => $e->getMessage()]; }
        break;
    }

    // 手動重新整理快照：把「現在」符合規則且已結案的BOM也一併加入永久排除清單(既有的不會被移除，即使已重開)
    case 'refresh_closed_snapshot': {
        $groupId = (int)($_POST['group_id'] ?? 0);
        if (!bt_can_edit_group($db, $groupId, $user_id, $is_admin)) { $response = ['success' => false, 'message' => '無權限']; break; }
        try {
            $added = bt_snapshot_closed_boms($db, $groupId);
            $cnt = $db->prepare("SELECT COUNT(*) FROM bom_watch_closed_snapshot WHERE group_id=?");
            $cnt->execute([$groupId]);
            $response = ['success' => true, 'added' => $added, 'snapshot_count' => (int)$cnt->fetchColumn()];
        } catch (Throwable $e) { $response = ['success' => false, 'message' => $e->getMessage()]; }
        break;
    }

    case 'delete_rule': {
        $ruleId = (int)($_POST['rule_id'] ?? 0);
        try {
            $st = $db->prepare("SELECT group_id FROM bom_watch_rule WHERE rule_id=?");
            $st->execute([$ruleId]);
            $groupId = $st->fetchColumn();
            if ($groupId === false) { $response = ['success' => false, 'message' => '找不到規則']; break; }
            if (!bt_can_edit_group($db, (int)$groupId, $user_id, $is_admin)) { $response = ['success' => false, 'message' => '無權限']; break; }
            $db->prepare("DELETE FROM bom_watch_rule WHERE rule_id=?")->execute([$ruleId]);
            $response = ['success' => true];
        } catch (Throwable $e) { $response = ['success' => false, 'message' => $e->getMessage()]; }
        break;
    }

    // ── 匹配清單 ─────────────────────────────────────────────────────
    case 'get_matched_boms': {
        $groupId = (int)($_GET['group_id'] ?? $_POST['group_id'] ?? 0);
        if (!bt_can_access_group($db, $groupId, $user_id, $is_admin)) { $response = ['success' => false, 'message' => '無權限']; break; }
        try {
            [$whereRule, $params] = bt_build_rule_where($db, $groupId);
            if ($whereRule === null) {
                $response = ['success' => true, 'data' => [], 'total' => 0, 'message' => '此群組尚未設定任何追蹤規則'];
                break;
            }

            $extraWhere = [];
            $kw = trim($_GET['bom_kw'] ?? $_POST['bom_kw'] ?? '');
            if ($kw !== '') { $extraWhere[] = "(bom.bom LIKE ? OR bom.d_id LIKE ?)"; $params[] = "%{$kw}%"; $params[] = "%{$kw}%"; }
            $status = trim($_GET['status'] ?? $_POST['status'] ?? '');
            if ($status === 'open') $extraWhere[] = "bom.processing_state IS NULL";
            elseif ($status === 'closed') $extraWhere[] = "bom.processing_state = 1";

            // 排除已結案：僅排除「啟用當下」已快照的BOM(永久黑名單)，之後才結案的仍會顯示
            $grpSt = $db->prepare("SELECT exclude_closed_snapshot FROM bom_watch_group WHERE group_id=?");
            $grpSt->execute([$groupId]);
            if ((int)$grpSt->fetchColumn() === 1) {
                $extraWhere[] = "bom.bom NOT IN (SELECT bom FROM bom_watch_closed_snapshot WHERE group_id = ?)";
                $params[] = $groupId;
            }

            $whereSql = "WHERE $whereRule" . ($extraWhere ? ' AND ' . implode(' AND ', $extraWhere) : '');

            // skip_count=1：規則編輯中即時預覽用，只抓第一頁列表、跳過COUNT(*)全量統計(規則多時EXISTS子查詢COUNT很慢)。
            // 真正的統計數字(卡片)與總頁數，留到使用者實際篩選/翻頁時才重新計算，避免每加一筆規則就整個變慢。
            $skipCount = !empty($_GET['skip_count']) || !empty($_POST['skip_count']);
            $total = null; $totalOpen = null; $totalClosed = null;
            if (!$skipCount) {
                $countStmt = $db->prepare("SELECT COUNT(*) FROM bom $whereSql");
                $countStmt->execute($params);
                $total = (int)$countStmt->fetchColumn();

                // 開/關狀態統計一律對全量資料計算，不能只算當頁
                $openWhere = "WHERE $whereRule AND bom.processing_state IS NULL" . ($extraWhere ? ' AND ' . implode(' AND ', $extraWhere) : '');
                $openStmt = $db->prepare("SELECT COUNT(*) FROM bom $openWhere");
                $openStmt->execute($params);
                $totalOpen = (int)$openStmt->fetchColumn();
                $totalClosed = $total - $totalOpen;
            }

            [$page, $pageSize] = bt_paginate_params();
            if ($skipCount) $page = 1;
            $offset = ($page - 1) * $pageSize;

            // 進度%即時從bom_ing算(不依賴bom_summary，該表已無人維護/準備淘汰)：
            // 公式比照原本 rebuild_bom_summary.php 的邏輯(目前所在關卡序位÷總關卡數)，
            // 差別是排除 processing_state='skip'（生管明確標記不加工的製程）不計入分子分母
            $sql = "
                SELECT bom.bom, bom.d_id, " . eg_bom_client_expr('bom') . " AS Client_Name, bom.processing_state,
                       -- 交期優先取 bom 自身，若空(常見)則回退到所屬訂單(order_track)的交期，與 order_no 取法一致。
                       COALESCE(
                         bom.Delivery_date,
                         ot_due.Delivery_date,
                         (SELECT ot_d.Delivery_date
                            FROM bom_order_process_map bopm_d JOIN order_track ot_d ON ot_d.Order_id = bopm_d.order_id
                            WHERE bopm_d.bom = bom.bom ORDER BY ot_d.Delivery_date ASC LIMIT 1)
                       ) AS Delivery_date,
                       (SELECT COUNT(DISTINCT bi.bom_sn) FROM bom_ing bi WHERE bi.bom = bom.bom AND bi.processing_state != 'skip') AS process_count,
                       -- 「目前製程/進度」只採計已有實際活動(發包或QC)的製程；全部都還沒開始時，
                       -- 內層子查詢會是NULL、COALESCE成0，代表目前完成0關，不能誤判成「排序最後一關」(GREATEST同為'0000-00-00'時bom_sn DESC的tie-break陷阱)
                       (SELECT COUNT(DISTINCT bi.bom_sn) FROM bom_ing bi WHERE bi.bom = bom.bom AND bi.processing_state != 'skip' AND bi.bom_sn <= COALESCE((
                           SELECT bi2.bom_sn FROM bom_ing bi2 WHERE bi2.bom = bom.bom AND bi2.processing_state != 'skip'
                             AND (bi2.outsource_date IS NOT NULL OR bi2.QC_check_date IS NOT NULL)
                           ORDER BY GREATEST(COALESCE(bi2.outsource_date,'0000-00-00'), COALESCE(bi2.QC_check_date,'0000-00-00')) DESC, bi2.bom_sn DESC LIMIT 1
                       ), 0)) AS current_step,
                       (SELECT pn.ProcessName FROM bom_ing bi3 LEFT JOIN process_no pn ON pn.ProcessNo = bi3.process_no
                          WHERE bi3.bom = bom.bom AND bi3.processing_state != 'skip'
                            AND (bi3.outsource_date IS NOT NULL OR bi3.QC_check_date IS NOT NULL)
                          ORDER BY GREATEST(COALESCE(bi3.outsource_date,'0000-00-00'), COALESCE(bi3.QC_check_date,'0000-00-00')) DESC, bi3.bom_sn DESC LIMIT 1) AS latest_process_name,
                       COALESCE(
                         (SELECT ot.Order_oo FROM bom_order_process_map bopm JOIN order_track ot ON ot.Order_id = bopm.order_id WHERE bopm.bom = bom.bom LIMIT 1),
                         (SELECT ot2.Order_oo FROM order_track ot2 WHERE ot2.Order_id = bom.o_order_id LIMIT 1)
                       ) AS order_no,
                       COALESCE(
                         (SELECT u.user_cname FROM bom_order_process_map bopm JOIN order_track ot ON ot.Order_id = bopm.order_id
                            JOIN customer_sales cs ON cs.customer_id = ot.Client_name_ID AND cs.role='primary' AND cs.is_active=1
                            JOIN user u ON u.id = cs.user_id WHERE bopm.bom = bom.bom LIMIT 1),
                         (SELECT u2.user_cname FROM order_track ot2
                            JOIN customer_sales cs2 ON cs2.customer_id = ot2.Client_name_ID AND cs2.role='primary' AND cs2.is_active=1
                            JOIN user u2 ON u2.id = cs2.user_id WHERE ot2.Order_id = bom.o_order_id LIMIT 1)
                       ) AS sales_name
                FROM bom
                LEFT JOIN order_track ot_due ON ot_due.Order_id = bom.o_order_id
                " . eg_bom_client_join('bom') . "
                $whereSql
                ORDER BY COALESCE(bom.Delivery_date, ot_due.Delivery_date) IS NULL,
                         COALESCE(bom.Delivery_date, ot_due.Delivery_date) ASC
                LIMIT $pageSize OFFSET $offset
            ";
            $st = $db->prepare($sql);
            $st->execute($params);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$row) {
                $pc = (int)($row['process_count'] ?? 0);
                $cs = $row['current_step'];
                $row['progress_pct'] = ($pc > 0 && $cs !== null) ? round(((int)$cs / $pc) * 100, 2) : null;
            }
            unset($row);
            $response = ['success' => true, 'data' => $rows, 'total' => $total, 'total_open' => $totalOpen, 'total_closed' => $totalClosed, 'page' => $page, 'pageSize' => $pageSize];
        } catch (Throwable $e) { $response = ['success' => false, 'message' => $e->getMessage()]; }
        break;
    }

    // ── 進度時間軸 ────────────────────────────────────────────────────
    case 'get_bom_timeline': {
        $bom = trim($_GET['bom'] ?? $_POST['bom'] ?? '');
        if ($bom === '') { $response = ['success' => false, 'message' => '缺少 bom']; break; }
        try {
            $events = [];

            $st1 = $db->prepare("
                SELECT bi.bom_ing_fid, bi.outsource_date, bi.return_date,
                       pn.ProcessName, m.maker_id AS maker_name
                FROM bom_ing bi
                LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
                LEFT JOIN maker_list m ON m.maker_id_no = bi.maker_id_no
                WHERE bi.bom = ?
            ");
            $st1->execute([$bom]);
            foreach ($st1->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $pname = $r['ProcessName'] ?: '（未知製程）';
                if ($r['outsource_date']) $events[] = ['time' => $r['outsource_date'], 'type' => '發包', 'category' => 'outsource', 'is_ng' => false, 'note' => $pname . ($r['maker_name'] ? '（' . $r['maker_name'] . '）' : '')];
                if ($r['return_date']) $events[] = ['time' => $r['return_date'], 'type' => '回廠', 'category' => 'outsource', 'is_ng' => false, 'note' => $pname];
            }

            $st2 = $db->prepare("
                SELECT e.event_type, e.event_note, e.Created_At
                FROM bom_ing_event e JOIN bom_ing bi ON bi.bom_ing_fid = e.bom_ing_fid
                WHERE bi.bom = ?
            ");
            $st2->execute([$bom]);
            foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $events[] = ['time' => $r['Created_At'], 'type' => '事件:' . $r['event_type'], 'category' => 'event', 'is_ng' => false, 'note' => (string)$r['event_note']];
            }

            $st3 = $db->prepare("
                SELECT pdr.production_start_time, pdr.production_end_time, pdr.produced_qty, pdr.is_finished, pdr.remark, pn.ProcessName
                FROM pm_process_daily_report pdr
                JOIN bom_ing bi ON bi.bom_ing_fid = pdr.bom_ing_fid
                LEFT JOIN process_no pn ON pn.ProcessNo = pdr.process_no
                WHERE bi.bom = ?
            ");
            $st3->execute([$bom]);
            foreach ($st3->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ($r['production_end_time']) {
                    $note = ($r['ProcessName'] ?: '（未知製程）') . ' 完成數' . $r['produced_qty'] . ($r['is_finished'] ? '（本站完工）' : '');
                    if (trim((string)$r['remark']) !== '') $note .= '｜備註：' . $r['remark'];
                    $events[] = ['time' => $r['production_end_time'], 'type' => '報工', 'category' => 'report', 'is_ng' => false, 'note' => $note];
                }
            }

            $st4 = $db->prepare("
                SELECT qc.QC_check, qc.QC_check_date, qc.QC_ps, qc.QC_ps2, qc.QC_ps_aod, qc.QC_ps_ok,
                       qc.QC_ng_sqty, qc.QC_QQ_sqty, qc.QC_aod_sqty, qc.QC_ok_sqty
                FROM qc_check qc JOIN bom_ing bi ON bi.bom_ing_fid = qc.bom_ing_fid_ref
                WHERE bi.bom = ?
            ");
            $st4->execute([$bom]);
            foreach ($st4->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (!$r['QC_check_date']) continue;
                $checkLabel = ['ng' => '驗退', 'QQ' => '異常', 'ok' => '允收', 'AOD' => '特採'][$r['QC_check']] ?? (string)$r['QC_check'];
                $parts = [];
                if ($r['QC_ok_sqty']) $parts[] = '允收' . $r['QC_ok_sqty'];
                if ($r['QC_ng_sqty']) $parts[] = '驗退' . $r['QC_ng_sqty'];
                if ($r['QC_QQ_sqty']) $parts[] = '異常' . $r['QC_QQ_sqty'];
                if ($r['QC_aod_sqty']) $parts[] = '特採' . $r['QC_aod_sqty'];
                $note = $checkLabel . ($parts ? '（' . implode('、', $parts) . '）' : '');
                $remarkTxt = trim((string)($r['QC_ps2'] ?: $r['QC_ps'] ?: $r['QC_ps_aod'] ?: $r['QC_ps_ok'] ?: ''));
                if ($remarkTxt !== '') $note .= '｜備註：' . $remarkTxt;
                // NG判定：驗退狀態、或驗退數量>0，即使目前狀態欄位不是ng也視為需要特別標示
                $isNg = ($r['QC_check'] === 'ng') || ((int)$r['QC_ng_sqty'] > 0);
                $events[] = ['time' => $r['QC_check_date'], 'type' => 'QC檢驗', 'category' => 'qc', 'is_ng' => $isNg, 'note' => $note];
            }

            usort($events, function ($a, $b) { return strcmp((string)$a['time'], (string)$b['time']); });
            $response = ['success' => true, 'data' => $events];
        } catch (Throwable $e) { $response = ['success' => false, 'message' => $e->getMessage()]; }
        break;
    }

    // 依 bom_sn 排序列出製程序列(排除processing_state='skip')：完工狀態一律以 qc_completed 判定(該欄位是唯一
    // 「完工」旗標，processing_state 還有N/ing/P/Q/E等工作流子狀態不適合拿來判斷單一製程是否已完成)。
    // is_current：只標記「唯一一關」，判定邏輯與主清單「目前製程」欄(get_matched_boms)完全一致(最新活動的那一關，
    // 平手時取bom_sn較大者)，不可用「有發包未完工」當現在製程──那可能同時有好幾關都符合，會跟主清單欄位對不上。
    case 'get_bom_process_chain': {
        $bom = trim($_GET['bom'] ?? $_POST['bom'] ?? '');
        if ($bom === '') { $response = ['success' => false, 'message' => '缺少 bom']; break; }
        try {
            $st = $db->prepare("
                SELECT bi.bom_sn, pn.ProcessName, bi.outsource_date, bi.qc_completed,
                       bi.processing_state, bi.return_date, bi.QC_check_date, bi.qc_completed_at,
                       (SELECT MAX(pdr.report_date) FROM pm_process_daily_report pdr
                         WHERE pdr.bom_ing_fid = bi.bom_ing_fid AND pdr.is_finished = 1) AS finish_report_date,
                       (bi.bom_sn = (
                           SELECT bi2.bom_sn FROM bom_ing bi2 WHERE bi2.bom = bi.bom AND bi2.processing_state != 'skip'
                             AND (bi2.outsource_date IS NOT NULL OR bi2.QC_check_date IS NOT NULL)
                           ORDER BY GREATEST(COALESCE(bi2.outsource_date,'0000-00-00'), COALESCE(bi2.QC_check_date,'0000-00-00')) DESC, bi2.bom_sn DESC LIMIT 1
                       )) AS is_current
                FROM bom_ing bi
                LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
                WHERE bi.bom = ? AND bi.processing_state != 'skip'
                ORDER BY bi.bom_sn ASC
            ");
            $st->execute([$bom]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$r) {
                if (!empty($r['qc_completed'])) $r['step_status'] = 'done';
                elseif (!empty($r['outsource_date'])) $r['step_status'] = 'active';
                else $r['step_status'] = 'pending';
                $r['is_current'] = !empty($r['is_current']);
                // 狀態文字與轉狀態日期：判定與BOM總覽一致(Q且qc_completed=1視為待移轉P)
                $ps = (string)$r['processing_state'];
                $eff = ($ps === 'Q' && !empty($r['qc_completed'])) ? 'P' : $ps;
                $stLabel = ['N' => '待發包', 'ing' => '加工中', 'Q' => 'QC待驗', 'P' => '待移轉', 'E' => '已移轉'][$eff] ?? '';
                $stDate = '';
                if ($eff === 'P') $stDate = $r['QC_check_date'] ?: $r['qc_completed_at'];
                // 外包＝回廠日；廠內製程報工勾「本站完工」即轉QC待驗(不寫return_date)，以該完工報工日為轉狀態日，最後才退回發包日
                elseif ($eff === 'Q' || $eff === 'E') $stDate = $r['return_date'] ?: ($r['finish_report_date'] ?: $r['outsource_date']);
                elseif ($eff === 'ing') $stDate = $r['outsource_date'];
                $r['state_label'] = $stLabel;
                $r['state_date'] = $stDate ? date('n/j', strtotime(str_replace('/', '-', (string)$stDate))) : '';
                $r['process_name'] = $r['ProcessName'] ?: '（未知製程）';
            }
            unset($r);
            $response = ['success' => true, 'data' => $rows];
        } catch (Throwable $e) { $response = ['success' => false, 'message' => $e->getMessage()]; }
        break;
    }

    // ── 多選搜尋（chip picker 用）──────────────────────────────────────
    case 'search_parts': {
        $kw = trim($_GET['kw'] ?? '');
        $st = $db->prepare("SELECT d_id, D_Setting_Id, Drawing_No FROM d_setting WHERE D_Setting_Id LIKE ? OR Drawing_No LIKE ? LIMIT 20");
        $st->execute(["%{$kw}%", "%{$kw}%"]);
        $response = ['success' => true, 'data' => $st->fetchAll(PDO::FETCH_ASSOC)];
        break;
    }

    case 'search_boms': {
        $kw = trim($_GET['kw'] ?? '');
        $st = $db->prepare("SELECT b.bom, b.d_id, " . eg_bom_client_expr('b') . " AS Client_Name
                            FROM bom b " . eg_bom_client_join('b') . "
                            WHERE b.bom LIKE ? ORDER BY b.bom DESC LIMIT 20");
        $st->execute(["%{$kw}%"]);
        $response = ['success' => true, 'data' => $st->fetchAll(PDO::FETCH_ASSOC)];
        break;
    }

    case 'search_customers': {
        $kw = trim($_GET['kw'] ?? '');
        $st = $db->prepare("SELECT customer_id, customer FROM customer_list WHERE (customer LIKE ? OR customer_id LIKE ?) AND is_inactive=0 LIMIT 20");
        $st->execute(["%{$kw}%", "%{$kw}%"]);
        $response = ['success' => true, 'data' => $st->fetchAll(PDO::FETCH_ASSOC)];
        break;
    }

    case 'search_sales_users':
    case 'search_users': {
        // user.user_cname/user_uname 是舊 latin1 欄位，中文關鍵字比對需先 CONVERT 否則報 3854 錯誤（專案已知限制）
        try {
            $kw = trim($_GET['kw'] ?? '');
            $st = $db->prepare("
                SELECT id, user_cname, user_uname FROM user
                WHERE state != 0 AND (CONVERT(user_cname USING utf8mb4) LIKE ? OR CONVERT(user_uname USING utf8mb4) LIKE ?)
                LIMIT 20
            ");
            $st->execute(["%{$kw}%", "%{$kw}%"]);
            $response = ['success' => true, 'data' => $st->fetchAll(PDO::FETCH_ASSOC)];
        } catch (Throwable $e) { $response = ['success' => false, 'message' => $e->getMessage()]; }
        break;
    }

    // ── 通知範圍 + 訂閱者 ────────────────────────────────────────────
    case 'get_notify_scopes': {
        $groupId = (int)($_GET['group_id'] ?? 0);
        if (!bt_can_access_group($db, $groupId, $user_id, $is_admin)) { $response = ['success' => false, 'message' => '無權限']; break; }
        $st = $db->prepare("SELECT * FROM bom_watch_notify_scope WHERE group_id=?");
        $st->execute([$groupId]);
        $response = ['success' => true, 'data' => $st->fetchAll(PDO::FETCH_ASSOC)];
        break;
    }

    // 開關「整個群組」或「單一BOM」的通知範圍，回傳 scope_id
    case 'toggle_notify_scope': {
        $groupId = (int)($_POST['group_id'] ?? 0);
        if (!bt_can_edit_group($db, $groupId, $user_id, $is_admin)) { $response = ['success' => false, 'message' => '無權限']; break; }
        $scopeType = ($_POST['scope_type'] ?? '') === 'bom' ? 'bom' : 'group';
        $scopeBom = $scopeType === 'bom' ? trim($_POST['scope_bom'] ?? '') : null;
        $enable = !empty($_POST['enable']);
        try {
            if ($scopeType === 'bom') {
                $chk = $db->prepare("SELECT scope_id FROM bom_watch_notify_scope WHERE group_id=? AND scope_type='bom' AND scope_bom=?");
                $chk->execute([$groupId, $scopeBom]);
            } else {
                $chk = $db->prepare("SELECT scope_id FROM bom_watch_notify_scope WHERE group_id=? AND scope_type='group'");
                $chk->execute([$groupId]);
            }
            $existing = $chk->fetchColumn();
            if ($enable) {
                if ($existing) { $response = ['success' => true, 'scope_id' => (int)$existing]; break; }
                $db->prepare("INSERT INTO bom_watch_notify_scope (group_id, scope_type, scope_bom) VALUES (?,?,?)")
                    ->execute([$groupId, $scopeType, $scopeBom]);
                $response = ['success' => true, 'scope_id' => (int)$db->lastInsertId()];
            } else {
                if ($existing) {
                    $db->prepare("DELETE FROM bom_watch_subscriber WHERE scope_id=?")->execute([$existing]);
                    $db->prepare("DELETE FROM bom_watch_notify_scope WHERE scope_id=?")->execute([$existing]);
                }
                $response = ['success' => true];
            }
        } catch (Throwable $e) { $response = ['success' => false, 'message' => $e->getMessage()]; }
        break;
    }

    case 'get_subscribers': {
        $scopeId = (int)($_GET['scope_id'] ?? 0);
        // 守門：scope_id 反查所屬群組再判可見（原本完全沒擋，換個 scope_id 就能讀到別人群組的通知對象）
        if (!bt_can_access_group($db, bt_group_of_scope($db, $scopeId), $user_id, $is_admin)) {
            $response = ['success' => false, 'message' => '無權限']; break;
        }
        $st = $db->prepare("SELECT id, target_type, user_id AS target_id FROM bom_watch_subscriber WHERE scope_id = ?");
        $st->execute([$scopeId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $data = [];
        foreach ($rows as $r) {
            if ($r['target_type'] === 'dept') {
                $q = $db->prepare("SELECT name FROM department WHERE id=?");
                $q->execute([(int)$r['target_id']]);
                $data[] = ['code' => 'dept-' . $r['target_id'], 'type' => 'dept', 'label' => ($q->fetchColumn() ?: '（部門已刪除）') . '（整個部門）'];
            } else {
                $info = bt_user_display($db, (int)$r['target_id']);
                $label = $info ? ($info['user_cname'] . '（' . ($info['dept_name'] ?: '未指定') . '/' . ($info['pos_name'] ?: '未指定') . ($info['concurrent'] ? '，兼：' . implode('、', $info['concurrent']) : '') . '）') : ('使用者#' . $r['target_id']);
                $data[] = ['code' => 'user-' . $r['target_id'], 'type' => 'user', 'label' => $label];
            }
        }
        $response = ['success' => true, 'data' => $data];
        break;
    }

    // 整批覆蓋某 scope 的訂閱者（select2 送出時整包覆蓋，簡化前端邏輯）；codes 為 ["user-12","dept-3",...]
    case 'save_subscribers': {
        $scopeId = (int)($_POST['scope_id'] ?? 0);
        $codes = json_decode($_POST['codes'] ?? '[]', true);
        // 守門：只有群組擁有者/管理員可以改通知對象（原本完全沒擋）
        if (!bt_can_edit_group($db, bt_group_of_scope($db, $scopeId), $user_id, $is_admin)) {
            $response = ['success' => false, 'message' => '無權限']; break;
        }
        if (!is_array($codes)) { $response = ['success' => false, 'message' => 'codes 格式錯誤']; break; }
        try {
            $db->beginTransaction();
            $db->prepare("DELETE FROM bom_watch_subscriber WHERE scope_id=?")->execute([$scopeId]);
            $ins = $db->prepare("INSERT IGNORE INTO bom_watch_subscriber (scope_id, target_type, user_id) VALUES (?,?,?)");
            foreach ($codes as $code) {
                if (!preg_match('/^(user|dept)-(\d+)$/', $code, $m)) continue;
                $ins->execute([$scopeId, $m[1], (int)$m[2]]);
            }
            $db->commit();
            $response = ['success' => true];
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $response = ['success' => false, 'message' => $e->getMessage()];
        }
        break;
    }

    // 群組可見範圍：private=私人（只有我＋分享對象）／dept=我所屬部門／public=所有有BOM追蹤權限的人。
    // 只有擁有者或管理員可以改；新建群組一律 private（欄位預設值），不會「一建立就全公司看得到」。
    case 'save_visibility': {
        $groupId = (int)($_POST['group_id'] ?? 0);
        $vis = $_POST['visibility'] ?? '';
        if (!in_array($vis, ['private', 'dept', 'public'], true)) { $response = ['success' => false, 'message' => '可見範圍值不正確']; break; }
        if (!bt_can_edit_group($db, $groupId, $user_id, $is_admin)) { $response = ['success' => false, 'message' => '只有群組擁有者或管理員可以修改可見範圍']; break; }
        try {
            $db->prepare("UPDATE bom_watch_group SET visibility=? WHERE group_id=?")->execute([$vis, $groupId]);
            $response = ['success' => true, 'visibility' => $vis, 'visibility_label' => bt_visibility_label($vis)];
        } catch (Throwable $e) { $response = ['success' => false, 'message' => $e->getMessage()]; }
        break;
    }

    // ── 分享 ─────────────────────────────────────────────────────────
    case 'get_shares': {
        $groupId = (int)($_GET['group_id'] ?? 0);
        if (!bt_can_access_group($db, $groupId, $user_id, $is_admin)) { $response = ['success' => false, 'message' => '無權限']; break; }
        $st = $db->prepare("SELECT share_id, target_type, target_id FROM bom_watch_share WHERE group_id=?");
        $st->execute([$groupId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $data = [];
        foreach ($rows as $r) {
            if ($r['target_type'] === 'dept') {
                $q = $db->prepare("SELECT name FROM department WHERE id=?");
                $q->execute([(int)$r['target_id']]);
                $deptName = $q->fetchColumn() ?: '（部門已刪除）';
                // 部門分享一律含子部門（分享「資材部」＝生管/採購/倉管組的人都看得到）。
                // 同時算出「實際有幾個人看得到」——分享到沒有人或大家都沒有BOM追蹤權限的單位時，
                // 畫面上要看得出來，不然使用者會以為設定沒有生效。
                $subIds = eg_dept_subtree_ids($db, (int)$r['target_id']);
                $members = [];
                if ($subIds) {
                    $in = implode(',', array_fill(0, count($subIds), '?'));
                    $memberChk = $db->prepare("SELECT DISTINCT user_id FROM user_department_position_map WHERE department_id IN ($in)");
                    $memberChk->execute($subIds);
                    $members = array_map('intval', $memberChk->fetchAll(PDO::FETCH_COLUMN));
                }
                $okCnt = 0;
                foreach ($members as $mid) { if (rf_has_module_role($db, $mid, 'bom_track')) $okCnt++; }
                $subNote = (count($subIds) > 1) ? '含子部門' : '整個部門';
                $data[] = ['share_id' => $r['share_id'], 'code' => 'dept-' . $r['target_id'], 'type' => 'dept',
                           'label' => $deptName . '（' . $subNote . '，' . $okCnt . ' 人看得到）',
                           'member_count' => count($members), 'access_count' => $okCnt,
                           'has_access' => $okCnt > 0];
            } else {
                $info = bt_user_display($db, (int)$r['target_id']);
                $label = $info ? ($info['user_cname'] . '（' . ($info['dept_name'] ?: '未指定') . '/' . ($info['pos_name'] ?: '未指定') . ($info['concurrent'] ? '，兼：' . implode('、', $info['concurrent']) : '') . '）') : ('使用者#' . $r['target_id']);
                $data[] = ['share_id' => $r['share_id'], 'code' => 'user-' . $r['target_id'], 'type' => 'user', 'label' => $label, 'has_access' => rf_has_module_role($db, (int)$r['target_id'], 'bom_track')];
            }
        }
        $response = ['success' => true, 'data' => $data];
        break;
    }

    // 整批覆蓋群組的分享對象（select2 送出時整包覆蓋，與 save_subscribers 邏輯一致）；codes 為 ["user-12","dept-3",...]
    case 'save_share': {
        $groupId = (int)($_POST['group_id'] ?? 0);
        $codes = json_decode($_POST['codes'] ?? '[]', true);
        if (!bt_can_edit_group($db, $groupId, $user_id, $is_admin)) { $response = ['success' => false, 'message' => '無權限']; break; }
        if (!is_array($codes)) { $response = ['success' => false, 'message' => 'codes 格式錯誤']; break; }
        try {
            $db->beginTransaction();
            $db->prepare("DELETE FROM bom_watch_share WHERE group_id=?")->execute([$groupId]);
            $ins = $db->prepare("INSERT IGNORE INTO bom_watch_share (group_id, target_type, target_id, shared_by) VALUES (?,?,?,?)");
            foreach ($codes as $code) {
                if (!preg_match('/^(user|dept)-(\d+)$/', $code, $m)) continue;
                $ins->execute([$groupId, $m[1], (int)$m[2], $user_id]);
            }
            $db->commit();
            $response = ['success' => true];
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $response = ['success' => false, 'message' => $e->getMessage()];
        }
        break;
    }

    case 'remove_share': {
        $shareId = (int)($_POST['share_id'] ?? 0);
        try {
            $st = $db->prepare("SELECT group_id FROM bom_watch_share WHERE share_id=?");
            $st->execute([$shareId]);
            $groupId = $st->fetchColumn();
            if ($groupId === false) { $response = ['success' => false, 'message' => '找不到分享紀錄']; break; }
            if (!bt_can_edit_group($db, (int)$groupId, $user_id, $is_admin)) { $response = ['success' => false, 'message' => '無權限']; break; }
            $db->prepare("DELETE FROM bom_watch_share WHERE share_id=?")->execute([$shareId]);
            $response = ['success' => true];
        } catch (Throwable $e) { $response = ['success' => false, 'message' => $e->getMessage()]; }
        break;
    }

    default:
        $response = ['success' => false, 'message' => "未知的 action: {$action}"];
}

echo json_encode($response, JSON_UNESCAPED_UNICODE);
