<?php
/** 2026-11-11 d_setting_gear 新增 spline_quality（精度等級）／spline_fit（配合代號），花鍵專用、選填。可重複執行。 */
require_once __DIR__ . '/../../../src/common/DBConnection.php';
$pdo = (new DBConnection())->getPDO();
$cols = [
    'spline_quality' => "VARCHAR(10) NULL COMMENT '花鍵精度等級 如7（DIN5480 7H 的 7）'",
    'spline_fit'     => "VARCHAR(10) NULL COMMENT '花鍵配合代號 如H/h/JS/K'",
];
foreach ($cols as $c => $def) {
    if ($pdo->query("SHOW COLUMNS FROM d_setting_gear LIKE '{$c}'")->fetch()) { echo "{$c} 已存在\n"; continue; }
    $pdo->exec("ALTER TABLE d_setting_gear ADD COLUMN {$c} {$def}");
    echo "已新增 {$c}\n";
}
