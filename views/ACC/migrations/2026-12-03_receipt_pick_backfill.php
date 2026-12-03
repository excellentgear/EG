<?php
/* 舊收款單依「備註的發票號碼」＋既有沖帳紀錄，補綁定發票（預設試算，--run 才寫入；可重複執行，已有綁定者略過） */
if (PHP_SAPI !== 'cli') exit;
$run = in_array('--run', $argv, true);
$db = new PDO("mysql:host=127.0.0.1;dbname=EGsystem;port=3306;charset=utf8mb4", "EG-TS2024", "excell30367593", [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec("SET NAMES utf8mb4");
require_once __DIR__ . '/../../../src/common/acc_receipt_ext_lib.php';
acc_rcpt_pick_ensure($db);
$n = 0; $tot = 0;
foreach ($db->query("SELECT receipt_id, receipt_no, customer_name, note FROM acc_receipt ORDER BY receipt_id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $rid = (int)$r['receipt_id'];
    if (acc_rcpt_pick_get($db, $rid)) continue;
    $ids = [];
    $st = $db->prepare("SELECT invoice_id FROM acc_receipt_alloc WHERE receipt_id=?"); $st->execute([$rid]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $i) $ids[(int)$i] = 1;
    if (preg_match('/發票\s*(.+)$/u', (string)$r['note'], $m)) {
        foreach (preg_split('/[、,，\s]+/u', $m[1]) as $no) {
            $no = trim($no); if ($no === '') continue;
            $q = $db->prepare("SELECT invoice_id FROM acc_invoice WHERE invoice_no=?"); $q->execute([$no]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $i) $ids[(int)$i] = 1;
        }
    }
    $tot++;
    if (!$ids) continue;
    $n++;
    echo $r['receipt_no'], ' ', $r['customer_name'], ' => ', implode(',', array_keys($ids)), "\n";
    if ($run) acc_rcpt_pick_set($db, $rid, array_keys($ids));
}
echo ($run ? '已寫入 ' : '試算 '), "$n 張（未綁定者共 $tot 張）\n";
