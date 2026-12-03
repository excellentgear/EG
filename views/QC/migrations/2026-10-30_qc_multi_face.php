<?php
// =============================================================================
// views/QC/migrations/2026-10-30_qc_multi_face.php
// 多面分段檢驗（首件）：同一顆工件分 A/B/C/D 面多次加工、多次送驗。
//  - process_type.multi_face_inspect：哪些製程大類啟用
//  - qc_check_form.face_code / piece_no：這張檢驗單檢的是哪一面、同製令的第幾顆
//  - qc_form_item_ng：每個 NG 項目檢驗員選的處置（REWORK 重工／ABNORMAL 開異常單）
// 球標編號沿用 qc_inspection_item.item_code（多面檢驗單的項目一律各自新建，item_code＝球標）。
// 冪等：可重複執行。MySQL 沒有 ADD COLUMN IF NOT EXISTS，一律先查欄位再 ALTER。
// =============================================================================
include_once __DIR__ . '/../../../src/common/_config.php';
include_once __DIR__ . '/../../../src/common/DBConnection.php';
$pdo = (new DBConnection())->getPDO();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$hasCol = function ($t, $c) use ($pdo) {
    $s = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");
    $s->execute([$t, $c]); return (int)$s->fetchColumn() > 0;
};
if (!$hasCol('process_type', 'multi_face_inspect')) {
    $pdo->exec("ALTER TABLE process_type ADD COLUMN multi_face_inspect TINYINT NOT NULL DEFAULT 0 COMMENT '首件可多面分段檢驗(A/B/C/D面)'");
    echo "process_type.multi_face_inspect 已新增\n";
}
if (!$hasCol('qc_check_form', 'face_code')) {
    $pdo->exec("ALTER TABLE qc_check_form ADD COLUMN face_code CHAR(1) NULL COMMENT '多面分段檢驗：本次檢驗的面(A~D)'");
    echo "qc_check_form.face_code 已新增\n";
}
if (!$hasCol('qc_check_form', 'piece_no')) {
    $pdo->exec("ALTER TABLE qc_check_form ADD COLUMN piece_no INT NULL COMMENT '多面分段檢驗：同一製程(bom_ing_fid)的第幾顆'");
    echo "qc_check_form.piece_no 已新增\n";
}
$pdo->exec("CREATE TABLE IF NOT EXISTS qc_form_item_ng (
    qc_form_id INT NOT NULL,
    item_id INT NOT NULL,
    ng_action ENUM('REWORK','ABNORMAL') NOT NULL,
    created_at DATETIME NULL,
    PRIMARY KEY (qc_form_id, item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='多面分段檢驗：NG項目的處置（重工／開異常單）'");
echo "完成\n";
