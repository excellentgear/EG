<?php
// 臨時檢驗單：製程代號／廠商欄位（可重複執行；與 inspection_entry_v2.php 的 save_adhoc 執行期補欄位同一份定義）
$db = new PDO("mysql:host=127.0.0.1;dbname=EGsystem;port=3306;charset=utf8mb4", "EG-TS2024", "excell30367593",
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
foreach (['adhoc_proc_nos' => "VARCHAR(255) NULL COMMENT '臨時檢驗：製程代號(逗號分隔)'",
          'adhoc_maker_id' => "VARCHAR(11) NULL COMMENT '臨時檢驗：廠商 maker_id_no'"] as $col => $def) {
    if (!$db->query("SHOW COLUMNS FROM qc_check_form LIKE '$col'")->fetch()) {
        $db->exec("ALTER TABLE qc_check_form ADD COLUMN $col $def");
        echo "added $col\n";
    } else echo "exists $col\n";
}
