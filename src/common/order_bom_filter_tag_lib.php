<?php
// =============================================================================
// order_bom_filter_tag_lib.php — 「BOM篩選標示」唯一實作（2026-10-28）
//
//  - 標示輸入在訂單（order_track.bom_filter_tag，非必填，訂單追蹤新增/編輯訂單視窗）。
//  - BOM 綁定訂單後，BOM總覽「即時」取該訂單的標示顯示（唯讀）——不另存一份在 bom，
//    改標示只要改訂單，BOM總覽自動跟著變，不會有兩份對不起來（鐵律4）。
//  - 一張 BOM 綁多張訂單時，取「最早綁定、且有填標示」的那一張（與清單的 Order_id 同一排序）。
// =============================================================================

if (!function_exists('ot_bom_filter_tag_clean')) {
    /** 正規化：去頭尾空白、空白壓成單一空格、最多 50 字；空字串回 null。 */
    function ot_bom_filter_tag_clean($v): ?string {
        $s = trim(preg_replace('/\s+/u', ' ', (string)$v));
        if ($s === '') return null;
        return mb_substr($s, 0, 50, 'UTF-8');
    }
}

if (!function_exists('ot_bom_filter_tag_save')) {
    /** 存訂單的 BOM篩選標示。沒送這個欄位＝不動它（舊畫面／別的呼叫端不會把它洗掉）。 */
    function ot_bom_filter_tag_save(PDO $db, int $orderId): void {
        if ($orderId <= 0 || !array_key_exists('bom_filter_tag', $_POST)) return;
        try {
            $db->prepare("UPDATE order_track SET bom_filter_tag = ? WHERE Order_id = ?")
               ->execute([ot_bom_filter_tag_clean($_POST['bom_filter_tag']), $orderId]);
        } catch (Throwable $e) {
            error_log('ot_bom_filter_tag_save: ' . $e->getMessage());
        }
    }
}

if (!function_exists('ot_bom_filter_tag_sql')) {
    /** BOM總覽 SELECT 用的欄位運算式（$b＝bom 表的別名）。三支資料來源共用這一份。 */
    function ot_bom_filter_tag_sql(string $b = 'b'): string {
        return "COALESCE(
            (SELECT otf.bom_filter_tag FROM bom_order_process_map bopf
               JOIN order_track otf ON otf.Order_id = bopf.order_id
              WHERE bopf.bom = {$b}.bom AND otf.bom_filter_tag IS NOT NULL AND otf.bom_filter_tag <> ''
              ORDER BY bopf.id ASC LIMIT 1),
            (SELECT otf2.bom_filter_tag FROM order_track otf2
              WHERE otf2.Order_id = {$b}.o_order_id AND otf2.bom_filter_tag IS NOT NULL AND otf2.bom_filter_tag <> '')
        ) AS bom_filter_tag";
    }
}

if (!function_exists('ot_bom_order_urgent_sql')) {
    /**
     * BOM總覽 SELECT 用的欄位運算式（$b＝bom 表的別名）：bom_order_urgent = 1/0。
     * 綁定的訂單裡只要有一張在「訂單追蹤」設為急件（order_track.is_urgent=1，且未結案／未暫停取消），
     * BOM 就自動視為急件（紅燈＋置頂）。即時判定、不存進 bom，所以訂單追蹤取消急件 BOM 馬上跟著恢復。
     * （2026-10-28 使用者要求；Order_status 6＝暫停/取消、9＝已結案）
     */
    function ot_bom_order_urgent_sql(string $b = 'b'): string {
        return "(CASE WHEN
            EXISTS (SELECT 1 FROM bom_order_process_map bopu
                      JOIN order_track otu ON otu.Order_id = bopu.order_id
                     WHERE bopu.bom = {$b}.bom AND otu.is_urgent = 1
                       AND (otu.Order_status IS NULL OR otu.Order_status NOT IN ('6','9')))
            OR EXISTS (SELECT 1 FROM order_track otu2
                        WHERE otu2.Order_id = {$b}.o_order_id AND otu2.is_urgent = 1
                          AND (otu2.Order_status IS NULL OR otu2.Order_status NOT IN ('6','9')))
            THEN 1 ELSE 0 END) AS bom_order_urgent";
    }
}
