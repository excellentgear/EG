<?php
// 新功能碼 qcl_inspect（檢驗按鈕）：既有「QC待驗」角色（有 qcl_view 者）一律補上，維持原本行為；管理員再自行取消勾選。可重複執行。
require_once __DIR__ . '/../../../src/common/DBConnection.php';
$pdo = (new DBConnection())->getPDO();
$n = $pdo->exec("INSERT IGNORE INTO role_features (role_id, feature_code)
                 SELECT DISTINCT role_id, 'qcl_inspect' FROM role_features WHERE feature_code='qcl_view'");
echo "補上 qcl_inspect 的角色數：" . (int)$n . "
";
