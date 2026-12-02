<?php
/**
 * ERP 匯入的「鎖帳保護」（唯一實作）。
 *
 * 會計端一旦把某筆來源憑證鎖住，ERP 之後再匯入同一筆時，不可改動它的任何欄位：
 *   ① 對帳底稿已「確認鎖帳」（acc_recon_sheet.status='confirmed'）的明細
 *   ② 已開進傳票（acc_voucher_item，傳票未作廢）
 *   ③ 已開進發票（acc_invoice_item）
 * src_type：IS＝出貨(is_list.IS_id)、TLOG＝移轉憑單(bom_ing_transfer_log.transfer_id)。
 *
 * 用法：$locked = acc_import_locked_ids($db, 'TLOG', [id,…]); 回傳 [id => '原因文字']
 */
if (!function_exists('acc_import_locked_ids')) {
    function acc_import_locked_ids(PDO $db, string $srcType, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $out = [];
        if (!$ids) return $out;
        $srcType = strtoupper($srcType);
        $src = [
            ['sql' => "SELECT l.src_id AS id, CONCAT('對帳單已鎖帳(', s.billing_month, ')') AS why
                       FROM acc_recon_line l JOIN acc_recon_sheet s ON s.sheet_id = l.sheet_id
                       WHERE s.status = 'confirmed' AND l.src_type = ? AND l.src_id IN (%s)"],
            ['sql' => "SELECT i.src_id AS id, CONCAT('已開傳票 ', v.voucher_no) AS why
                       FROM acc_voucher_item i JOIN acc_voucher v ON v.voucher_id = i.voucher_id
                       WHERE v.status <> 'void' AND i.src_type = ? AND i.src_id IN (%s)"],
            ['sql' => "SELECT src_id AS id, '已開發票' AS why
                       FROM acc_invoice_item WHERE src_type = ? AND src_id IN (%s)"],
        ];
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', $chunk);
            foreach ($src as $q) {
                try {
                    $st = $db->prepare(sprintf($q['sql'], $in));
                    $st->execute([$srcType]);
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $k = (int)$r['id'];
                        if (!isset($out[$k])) $out[$k] = (string)$r['why'];
                    }
                } catch (Throwable $e) { /* 該表尚未建立＝沒有這種鎖 */ }
            }
        }
        return $out;
    }
}
