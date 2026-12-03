<?php
// =============================================================================
// order_track 新增「BOM篩選標示」bom_filter_tag（非必填）
//  - 訂單上輸入，BOM 綁定該訂單後，BOM總覽即時帶入（唯讀；要改請改訂單），不另存一份在 bom。
//  - 冪等：可重複執行。MySQL 沒有 ADD COLUMN IF NOT EXISTS，先 SHOW COLUMNS 再 ALTER。
//  - 執行：& C:\MAMP\bin\php\php8.3.1\php.exe C:\MAMP\htdocs\EGsystem\views\Sales\migrations\2026-10-28_order_bom_filter_tag.php
// =============================================================================
include_once __DIR__ . '/../../../src/common/_config.php';
include_once __DIR__ . '/../../../src/common/DBConnection.php';

$pdo = (new DBConnection())->getPDO();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

if ($pdo->query("SHOW COLUMNS FROM order_track LIKE 'bom_filter_tag'")->fetch()) {
    echo "bom_filter_tag 已存在，略過\n";
} else {
    $pdo->exec("ALTER TABLE order_track ADD COLUMN bom_filter_tag VARCHAR(50) NULL DEFAULT NULL COMMENT 'BOM篩選標示(綁定訂單後BOM總覽即時帶入，唯讀)'");
    echo "已新增 order_track.bom_filter_tag\n";
}
