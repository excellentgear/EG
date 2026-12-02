<?php
// 一次性：加工限制標籤新增「台數欄位」(count_of_label_id)＝掛在群組標題列直接輸入「?台(總數)」。
// 車床／銑床／外研 各一個整數台數標籤；銑床沿用既有「銑床機台總數」。可重複執行。
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
$_SERVER['DOCUMENT_ROOT'] = $_SERVER['DOCUMENT_ROOT'] ?? 'C:/MAMP/htdocs';
require_once __DIR__ . '/../../../src/common/DBConnection.php';
$pdo = (new DBConnection())->getPDO();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$has = false;
foreach ($pdo->query("SHOW COLUMNS FROM dict_maker_proc_label")->fetchAll(PDO::FETCH_ASSOC) as $c) if ($c['Field'] === 'count_of_label_id') $has = true;
if (!$has) { $pdo->exec("ALTER TABLE dict_maker_proc_label ADD COLUMN count_of_label_id INT NULL DEFAULT NULL COMMENT '台數欄位：掛在哪個群組標籤的標題列'"); echo "已新增 count_of_label_id 欄位\n"; }
$gid = function ($name) use ($pdo) {
    $q = $pdo->prepare("SELECT proc_label_id FROM dict_maker_proc_label WHERE label_name=? AND is_active=1 LIMIT 1");
    $q->execute([$name]);
    return (int)$q->fetchColumn();
};
// [台數標籤名稱, 掛在哪個群組]
$defs = [['車床台數', '車床'], ['銑床機台總數', '銑床'], ['外研台數', '外研']];
foreach ($defs as [$cname, $gname]) {
    $parent = $gid($gname);
    if (!$parent) { echo "找不到群組「{$gname}」，略過\n"; continue; }
    $id = $gid($cname);
    if (!$id) {
        $max = (int)$pdo->query("SELECT COALESCE(MAX(sort_order),0)+1 FROM dict_maker_proc_label")->fetchColumn();
        $pdo->prepare("INSERT INTO dict_maker_proc_label (label_name,input_type,numeric_type,unit,sort_order,parent_label_id,is_repeatable,choice_values,count_of_label_id) VALUES (?,?,?,?,?,NULL,0,'#int',?)")
            ->execute([$cname, 'text', 'range', 'mm', $max, $parent]);
        echo "已建立：{$cname}\n";
    } else {
        $pdo->prepare("UPDATE dict_maker_proc_label SET count_of_label_id=? WHERE proc_label_id=?")->execute([$parent, $id]);
        echo "已設定：{$cname} → 掛在「{$gname}」\n";
    }
}
