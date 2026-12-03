<?php
/** 2026-11-09 d_setting_gear 新增「對應製程」兩欄（齒型對應哪些製程大類／小類，皆選填，逗號分隔 id）。可重複執行。 */
require_once __DIR__ . '/../../../src/common/DBConnection.php';
$pdo = (new DBConnection())->getPDO();
foreach (['proc_type_ids' => "VARCHAR(100) NULL COMMENT '此齒型對應的製程大類 process_type_id，逗號分隔（選填）'",
          'proc_nos'      => "VARCHAR(200) NULL COMMENT '此齒型對應的製程小類 ProcessNo，逗號分隔（選填，比大類優先）'"] as $c => $def) {
    if ($pdo->query("SHOW COLUMNS FROM d_setting_gear LIKE '$c'")->fetch()) { echo "$c 已存在\n"; continue; }
    $pdo->exec("ALTER TABLE d_setting_gear ADD COLUMN $c $def");
    echo "已新增 $c\n";
}
