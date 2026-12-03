<?php
/**
 * 舊傳票補「銷貨退回」摘要＝IR 單號（只補摘要空白或只有「發票 xxx」者；手填過摘要的不動）。
 * 預設試算，加 --run 才寫入。可重複執行。
 * 銷貨退回科目若傳票內有多列（多張發票各一組），依該列摘要的發票號碼挑該發票底下的 IR 明細；其餘列帶全部 IR 單號。
 */
if (PHP_SAPI !== 'cli') { exit('CLI only'); }
$_SERVER['DOCUMENT_ROOT'] = $_SERVER['DOCUMENT_ROOT'] ?? 'C:/MAMP/htdocs';
require_once __DIR__ . '/../../../src/common/DBConnection.php';
require_once __DIR__ . '/../../../src/common/acc_lib.php';
require_once __DIR__ . '/../../../src/common/acc_voucher_lib.php';
$run = in_array('--run', $argv, true);
$db = (new DBConnection())->getPDO();
$cfg = acc_vch_acct_cfg($db);
$code = $cfg['ar_ret']['code'];

$st = $db->prepare("SELECT l.voucher_id, l.seq, l.memo FROM acc_voucher_line l JOIN acc_voucher v ON v.voucher_id=l.voucher_id
                    WHERE l.code=? AND v.side='ar' AND (l.memo IS NULL OR l.memo='' OR l.memo LIKE '發票 %') ORDER BY l.voucher_id, l.seq");
$st->execute([$code]);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);
$byV = [];
foreach ($rows as $r) $byV[(int)$r['voucher_id']][] = $r;
$upd = $db->prepare("UPDATE acc_voucher_line SET memo=? WHERE voucher_id=? AND seq=?");
$n = 0; $nv = 0;
foreach ($byV as $vid => $ls) {
    $q = $db->prepare("SELECT i.src_id, i.src_no, (SELECT inv.invoice_no FROM acc_invoice_item ii JOIN acc_invoice inv ON inv.invoice_id=ii.invoice_id
                         WHERE ii.src_type='IR' AND ii.src_id=i.src_id AND inv.status<>'void' ORDER BY inv.invoice_id DESC LIMIT 1) AS inv_no
                       FROM acc_voucher_item i WHERE i.voucher_id=? AND i.src_type='IR' ORDER BY i.item_id");
    $q->execute([$vid]);
    $irs = $q->fetchAll(PDO::FETCH_ASSOC);
    if (!$irs) continue;
    $did = false;
    foreach ($ls as $l) {
        $inv = (preg_match('/^發票\s+(\S+)/u', (string)$l['memo'], $m)) ? $m[1] : '';
        $use = $irs;
        if ($inv !== '' && count($ls) > 1) { $f = array_filter($irs, fn($x) => (string)$x['inv_no'] === $inv); if ($f) $use = $f; }
        $nos = []; foreach ($use as $x) if ((string)$x['src_no'] !== '') $nos[(string)$x['src_no']] = true;
        if (!$nos) continue;
        $memo = mb_substr(implode('、', array_keys($nos)), 0, 100);
        echo "V{$vid} #{$l['seq']}: [{$l['memo']}] → {$memo}\n";
        if ($run) $upd->execute([$memo, $vid, (int)$l['seq']]);
        $n++; $did = true;
    }
    if ($did) $nv++;
}
echo ($run ? '已更新 ' : '試算（加 --run 才寫入）：') . "{$n} 列、{$nv} 張傳票\n";
