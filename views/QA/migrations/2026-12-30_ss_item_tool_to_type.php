<?php
/**
 * SOP／SIP 檢驗項目與預設值：指定到量具編號者改成只指定該量具的大類（使用者 2026-12-30 要求）。
 * 原值先存進 ss_item_bak_20261230_tool（tbl、row_id、tool_id、tool_type_id、tool_no），要還原照它寫回。
 * 用法：php 本檔        ＝只列出會改哪些
 *       php 本檔 --run  ＝寫入（可重複執行，已改過的列 tool_id 為空不會再動）
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require __DIR__ . '/../../../src/common/DBConnection.php';
$db = (new DBConnection())->getPDO();
$run = in_array('--run', $argv, true);

if ($run) {
    $db->exec("CREATE TABLE IF NOT EXISTS ss_item_bak_20261230_tool (
        tbl VARCHAR(20) NOT NULL, row_id INT NOT NULL, tool_id INT NULL, tool_type_id INT NULL, tool_no VARCHAR(120) NULL,
        PRIMARY KEY (tbl, row_id)) DEFAULT CHARSET=utf8mb4");
    $db->beginTransaction();
}
foreach (['ss_item' => 'item_id', 'ss_item_tpl' => 'tpl_id'] as $tbl => $pk) {
    $rows = $db->query("SELECT i.$pk id, i.tool_id, i.tool_type_id, i.tool_no, i.ctrl_point,
                               l.QC_Tool_List_id type_id, l.QC_Tool type_name
                          FROM $tbl i
                          JOIN qc_tool t ON t.Tool_id = i.tool_id
                          JOIN qc_tool_list l ON l.QC_Tool_List_id = t.QC_Tool_List_id")->fetchAll(PDO::FETCH_ASSOC);
    echo "$tbl: ", count($rows), " 列\n";
    foreach ($rows as $r) {
        echo "  #{$r['id']} {$r['ctrl_point']}：{$r['tool_no']} -> {$r['type_name']}\n";
        if (!$run) continue;
        $db->prepare("INSERT IGNORE INTO ss_item_bak_20261230_tool VALUES (?,?,?,?,?)")
           ->execute([$tbl, $r['id'], $r['tool_id'], $r['tool_type_id'], $r['tool_no']]);
        $db->prepare("UPDATE $tbl SET tool_id=NULL, tool_type_id=?, tool_no=? WHERE $pk=?")
           ->execute([$r['type_id'], $r['type_name'], $r['id']]);
    }
}
if ($run) { $db->commit(); echo "已寫入。\n"; }
