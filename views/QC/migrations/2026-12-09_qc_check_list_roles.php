<?php
// 一次性：建立 QC待驗清單 預設角色（可重複執行，已存在者不動）
require_once __DIR__ . '/../../../src/common/DBConnection.php';
require_once __DIR__ . '/../../../src/common/qc_check_list_perm_lib.php';
$pdo = (new DBConnection())->getPDO();
echo '新建角色數：' . qcl_seed_roles($pdo) . "\n";
