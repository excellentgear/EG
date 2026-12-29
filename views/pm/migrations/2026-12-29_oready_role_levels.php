<?php
/**
 * BOM 總表：把「人員權限設定」目前給的基本層級（A／C+D+R／R+U／R）搬成角色指派。
 *
 * 背景：2026-12-29 起 BOM 總表只看角色指派（user_permissions.php），不再看 user_module_permissions。
 * 本腳本依每位「在職」使用者現在實際生效的舊權限（page 33 優先，沒有才看 group 'bom'）補角色，
 * 讓切換前後每個人能做的事相同。舊權限資料一列都不刪（其他頁面仍在用 group 'bom'）。
 *
 * 用法：php 2026-12-29_oready_role_levels.php        （預設試算，不寫入）
 *       php 2026-12-29_oready_role_levels.php --run  （寫入；可重複執行）
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__ . '/../../../src/common/DBConnection.php';
require __DIR__ . '/../../../src/common/role_features_helper.php';
$conn = new DBConnection();
$db   = $conn->getPDO();
$run  = in_array('--run', $argv, true);

$roles = [   // key => [role_code, role_name, feature_code, note]
    'admin' => ['oready_page_admin', '本頁管理員',                 'oready_admin',      'BOM 總表所有功能（原權限碼 A）'],
    'pm'    => ['oready_lv_pm',      '生管基本（新增/修改/刪除）', 'oready_base_pm',    'BOM 總表生管基本層級（原權限碼 C+D+R）'],
    'sales' => ['oready_lv_sales',   '業務基本（修改）',           'oready_base_sales', 'BOM 總表業務基本層級（原權限碼 R+U）'],
    'view'  => ['oready_lv_view',    '檢視',                       'oready_view',       'BOM 總表僅能開啟檢視（原權限碼 R）'],
];

$st = $db->prepare("SELECT permission FROM user_module_permissions WHERE user_id=? AND scope=? AND module_code=?");
$plan = [];
foreach ($db->query("SELECT id, user_cname FROM user ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $u) {
    $uid = (int)$u['id'];
    if (!eg_user_is_active($db, $uid)) continue;
    $st->execute([$uid, 'page', '33']);
    $p = array_filter($st->fetchAll(PDO::FETCH_COLUMN));
    if (!$p) { $st->execute([$uid, 'group', 'bom']); $p = array_filter($st->fetchAll(PDO::FETCH_COLUMN)); }
    if (!$p) continue;                                   // 舊表本來就沒給 → 不動
    $c = array_unique(str_split(implode('', $p))); sort($c);
    $code = in_array('A', $c, true) ? 'A' : implode('', $c);
    $f = rf_load_user_features($db, $uid);
    if ($code === 'A')        { if (in_array('all', $f, true)) continue; $key = 'admin'; }
    elseif ($code === 'CDR')  { $key = 'pm'; }
    elseif ($code === 'RU')   { $key = 'sales'; }
    elseif ($code === 'R') {
        // 已有任一 BOM 總表角色者本來就看得到，不必再指派
        if (array_filter($f, fn($x) => $x === 'all' || strpos($x, 'oready_') === 0)) continue;
        $key = 'view';
    } else {
        fwrite(STDERR, "無法對應的權限組合：{$uid} {$u['user_cname']} = {$code}，請先人工確認，未寫入任何資料\n");
        exit(1);
    }
    $plan[] = [$uid, $u['user_cname'], $code, $key];
}

foreach ($plan as [$uid, $name, $code, $key]) echo "{$uid}\t{$name}\t{$code}\t→ {$roles[$key][1]}\n";
echo '共 ', count($plan), " 人\n";
if (!$run) { echo "（試算，未寫入；加 --run 才寫入）\n"; exit; }

$db->beginTransaction();
$ids = [];
foreach ($roles as $key => [$rc, $rn, $fc, $note]) {
    $q = $db->prepare("SELECT role_id FROM roles WHERE role_code=?");
    $q->execute([$rc]);
    $rid = (int)$q->fetchColumn();
    if (!$rid) {
        $db->prepare("INSERT INTO roles (role_code, role_name, module, is_system, note) VALUES (?,?,'oready',0,?)")->execute([$rc, $rn, $note]);
        $rid = (int)$db->lastInsertId();
    }
    $db->prepare("INSERT IGNORE INTO role_features (role_id, feature_code) VALUES (?,?)")->execute([$rid, $fc]);
    $ids[$key] = $rid;
}
$ins = $db->prepare("INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (?,?)");
foreach ($plan as [$uid, , , $key]) $ins->execute([$uid, $ids[$key]]);
$db->commit();
echo "已寫入\n";
