<?php
/**
 * 舊發票補回「已鎖帳對帳單上金額為 0 的明細」（只補明細列，金額 0、不動發票金額／狀態）。
 * 用法：php 2026-12-03_invoice_zero_lines_backfill.php        （試算）
 *       php 2026-12-03_invoice_zero_lines_backfill.php --run   （寫入）
 * 可重複執行：已在有效發票上的憑證不會重複補。
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
$run = in_array('--run', $argv, true);

$db = new PDO("mysql:host=127.0.0.1;dbname=EGsystem;port=3306;charset=utf8mb4", "EG-TS2024", "excell30367593", [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec("SET NAMES utf8mb4");

$lines = $db->query("
    SELECT l.line_id, l.sheet_id, l.batch_id, l.src_type, l.src_id, l.doc_no, l.doc_date, l.product_id, l.spec,
           l.orig_qty, l.orig_price, s.party_id, s.billing_month
    FROM acc_recon_line l JOIN acc_recon_sheet s ON s.sheet_id=l.sheet_id
    WHERE s.side='ar' AND s.status='confirmed' AND l.src_id>0 AND l.split_parent IS NULL
      AND ABS(COALESCE(l.orig_amount,0))<0.0001 AND l.adj_amount IS NULL AND l.adj_qty IS NULL AND l.adj_price IS NULL
      AND NOT EXISTS (SELECT 1 FROM acc_invoice_item ii JOIN acc_invoice i ON i.invoice_id=ii.invoice_id AND i.status<>'void'
                      WHERE ii.src_type=l.src_type AND ii.src_id=l.src_id)
    ORDER BY l.sheet_id, l.line_id")->fetchAll(PDO::FETCH_ASSOC);

// 同一張對帳單、同一次鎖帳（batch）的其他明細所在的有效發票
$invOf = $db->prepare("
    SELECT DISTINCT ii.invoice_id FROM acc_recon_line l2
    JOIN acc_invoice_item ii ON ii.src_type=l2.src_type AND ii.src_id=l2.src_id
    JOIN acc_invoice i ON i.invoice_id=ii.invoice_id AND i.status<>'void'
    WHERE l2.sheet_id=? AND (l2.batch_id <=> ?) AND l2.src_id>0");
$invOfSheet = $db->prepare("
    SELECT DISTINCT ii.invoice_id FROM acc_recon_line l2
    JOIN acc_invoice_item ii ON ii.src_type=l2.src_type AND ii.src_id=l2.src_id
    JOIN acc_invoice i ON i.invoice_id=ii.invoice_id AND i.status<>'void'
    WHERE l2.sheet_id=? AND l2.src_id>0");
$ins = $db->prepare("INSERT INTO acc_invoice_item (invoice_id,src_type,src_id,src_no,src_date,product_id,spec,qty,unit_price,amount)
                     VALUES (?,?,?,?,?,?,?,?,0,0)");

$ok = 0; $skip = []; $byInv = [];
if ($run) $db->beginTransaction();
foreach ($lines as $l) {
    $invOf->execute([$l['sheet_id'], $l['batch_id']]);
    $ids = $invOf->fetchAll(PDO::FETCH_COLUMN);
    if (count($ids) !== 1) {                 // 批次對不到單一張，退回整份對帳單只有一張發票時才補
        $invOfSheet->execute([$l['sheet_id']]);
        $ids = $invOfSheet->fetchAll(PDO::FETCH_COLUMN);
    }
    if (count($ids) !== 1) { $skip[] = $l['doc_no'] . ' (sheet ' . $l['sheet_id'] . '：對應 ' . count($ids) . ' 張發票)'; continue; }
    $qty = (int)round((float)$l['orig_qty']);
    if ($l['src_type'] === 'IR') $qty = -abs($qty);
    if ($run) $ins->execute([(int)$ids[0], $l['src_type'], (int)$l['src_id'], $l['doc_no'], $l['doc_date'], $l['product_id'], $l['spec'], $qty]);
    $byInv[$ids[0]] = ($byInv[$ids[0]] ?? 0) + 1;
    $ok++;
}
if ($run) $db->commit();
echo ($run ? '已補入 ' : '可補入 ') . $ok . ' 筆，涵蓋 ' . count($byInv) . " 張發票\n";
if ($skip) { echo "略過 " . count($skip) . " 筆：\n  " . implode("\n  ", $skip) . "\n"; }
