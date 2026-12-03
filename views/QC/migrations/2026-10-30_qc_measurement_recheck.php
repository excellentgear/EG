<?php
// =============================================================================
// views/QC/migrations/2026-10-30_qc_measurement_recheck.php
// 線上檢驗「NG加驗」：判定NG的項目可加驗多列（每列固定10格、可只填其中幾格）。
// 刻意另開一張表、不寫進 qc_measurement——其他模組（製程報告、專案、量具使用紀錄…）
// 都是直接讀 qc_measurement 的 sample_no／result 做統計，加驗資料混進去會影響既有數字。
// 冪等：可重複執行。
// 執行：& C:\MAMP\bin\php\php8.3.1\php.exe C:\MAMP\htdocs\EGsystem\views\QC\migrations\2026-10-30_qc_measurement_recheck.php
// =============================================================================
include_once __DIR__ . '/../../../src/common/_config.php';
include_once __DIR__ . '/../../../src/common/DBConnection.php';

$pdo = (new DBConnection())->getPDO();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$existed = (bool)$pdo->query("SHOW TABLES LIKE 'qc_measurement_recheck'")->fetchColumn();
$pdo->exec("CREATE TABLE IF NOT EXISTS qc_measurement_recheck (
    recheck_id INT NOT NULL AUTO_INCREMENT,
    qc_form_id INT NOT NULL COMMENT '檢驗單 qc_check_form.qc_form_id',
    item_id INT NOT NULL COMMENT '檢驗項目 qc_inspection_item.item_id',
    recheck_seq TINYINT NOT NULL DEFAULT 1 COMMENT '第幾列加驗',
    cell_no TINYINT NOT NULL COMMENT '第幾格(1~10)',
    measured_value VARCHAR(50) NOT NULL,
    result ENUM('OK','NG') NOT NULL DEFAULT 'OK',
    created_by CHAR(11) NULL,
    created_at DATETIME NULL,
    PRIMARY KEY (recheck_id),
    KEY idx_form (qc_form_id, item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='NG加驗讀值（不參與任何判定/統計）'");
echo $existed ? "qc_measurement_recheck 已存在\n" : "已建立 qc_measurement_recheck\n";
