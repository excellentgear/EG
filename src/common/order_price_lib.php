<?php
/**
 * 訂單「顯示單價」判定 —— 全站唯一實作（2026-09-15 建立）
 *
 * 背景：訂單清單與編輯跳窗原本各有一套「單價要顯示什麼」的規則，而跳窗那套
 * 會在 order_track.unit_price 為空時，用「料號字串 LIKE 比對任何一張報價單、
 * 取最新那張」去猜一個價格。因為那個值是直接塞進表單的 unit_price 欄位，
 * 使用者只要進跳窗改個交期再按「確認更新」，猜出來的價格就會被永久寫進
 * order_track（下游 acc_lib／ppr_lib／kpi_lib 全部跟著錯）。實測 7,448 筆
 * 無單價訂單中有 6,536 筆會被塞入猜測價，其中 50 筆來自別家客戶、243 筆
 * 來自別的料號、2,092 筆來自比接單日還晚的報價單。
 *
 * 因此判定收斂成這一支，規則只有一條：
 *   **只有訂單「真的綁定了報價單」時才推導單價，絕不用料號去猜。**
 *
 * 呼叫端：views/Sales/NewOrder_Track.php 的清單（批次）與 get_order_detail（單筆）。
 * 要改規則請只改這裡，不要在頁面裡再寫第二份。
 */

if (!function_exists('eg_order_price_pick_item')) {
    /**
     * 從「同一張報價單的項目清單」中挑出對應該料號的那一項。
     * @param array  $items 該報價單的項目，呼叫端須已依 item_id DESC 排序
     * @param string $dId   訂單上的料號文字
     */
    function eg_order_price_pick_item(array $items, string $dId): ?array
    {
        if ($dId === '') return null;
        foreach ($items as $qi) {
            if (floatval($qi['unit_price'] ?? 0) <= 0) continue;
            if (strpos((string)($qi['product_id'] ?? ''), $dId) !== false) return $qi;
        }
        return null;
    }
}

if (!function_exists('eg_order_price_fill')) {
    /**
     * 批次填入 $orders 每一列的 display_unit_price（沒有可推導的價格＝null）。
     * 整批只跑 1~2 支查詢，不做 correlated subquery。
     */
    function eg_order_price_fill(PDO $db, array &$orders): void
    {
        if (empty($orders)) return;

        // 先收集「需要回查」的綁定鍵：只有本身沒有價格的訂單才需要
        $needQuoteNos = [];
        $needItemIds  = [];
        foreach ($orders as $o) {
            if (floatval($o['unit_price'] ?? 0) > 0) continue;
            $iid = intval($o['quote_item_id'] ?? 0);
            if ($iid > 0)                       $needItemIds[]  = $iid;
            if (!empty($o['quote_no']))         $needQuoteNos[] = $o['quote_no'];
        }

        // 綁定到「報價項目」的精確查詢
        $itemMap = [];
        $needItemIds = array_values(array_unique($needItemIds));
        if (!empty($needItemIds)) {
            $ph = implode(',', array_fill(0, count($needItemIds), '?'));
            $st = $db->prepare("SELECT item_id, unit_price FROM quotation_item WHERE item_id IN ($ph)");
            $st->execute($needItemIds);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $itemMap[(int)$r['item_id']] = $r;
        }

        // 綁定到「報價單號」的查詢（同一張單可能多個項目，依 item_id DESC 供 pick 挑）
        $quoteMap = [];
        $needQuoteNos = array_values(array_unique($needQuoteNos));
        if (!empty($needQuoteNos)) {
            $ph = implode(',', array_fill(0, count($needQuoteNos), '?'));
            $st = $db->prepare("SELECT ql.quote_no, qi.product_id, qi.unit_price, qi.item_id
                                FROM quotation_list ql
                                JOIN quotation_item qi ON ql.quote_id = qi.quote_id
                                WHERE ql.quote_no IN ($ph) AND qi.unit_price > 0
                                ORDER BY qi.item_id DESC");
            $st->execute($needQuoteNos);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $qi) $quoteMap[$qi['quote_no']][] = $qi;
        }

        foreach ($orders as &$order) {
            $up = floatval($order['unit_price'] ?? 0);
            if ($up > 0) { $order['display_unit_price'] = $up; continue; }

            $order['display_unit_price'] = null;

            // 1) 綁定報價項目＝最精確，直接用
            $iid = intval($order['quote_item_id'] ?? 0);
            if ($iid > 0 && isset($itemMap[$iid]) && floatval($itemMap[$iid]['unit_price']) > 0) {
                $order['display_unit_price'] = floatval($itemMap[$iid]['unit_price']);
                continue;
            }

            // 2) 綁定報價單號＝在該張單內找這個料號
            $qno = (string)($order['quote_no'] ?? '');
            $did = (string)($order['d_id'] ?? '');
            if ($qno !== '' && isset($quoteMap[$qno])) {
                $hit = eg_order_price_pick_item($quoteMap[$qno], $did);
                if ($hit) $order['display_unit_price'] = floatval($hit['unit_price']);
            }
            // 3) 沒有綁定＝留 null。**不可以用料號去猜**（見檔頭說明）
        }
        unset($order);
    }
}

if (!function_exists('eg_order_price_resolve')) {
    /**
     * 單筆版本：回傳 ['price'=>string|'', 'source'=>'order_track'|'quotation'|'none']
     * 與批次版走同一套規則（內部即呼叫批次版，避免兩邊走鐘）。
     */
    function eg_order_price_resolve(PDO $db, array $order): array
    {
        $raw = $order['unit_price'] ?? '';
        if ($raw !== '' && $raw !== null && floatval($raw) > 0) {
            return ['price' => $raw, 'source' => 'order_track'];
        }
        $rows = [$order];
        eg_order_price_fill($db, $rows);
        $p = $rows[0]['display_unit_price'] ?? null;
        if ($p !== null && floatval($p) > 0) return ['price' => $p, 'source' => 'quotation'];
        return ['price' => '', 'source' => 'none'];
    }
}

if (!function_exists('eg_order_price_ship_fix')) {
    /**
     * 多製程分批出貨的單價修正（僅供清單「顯示」，不寫回 order_track；2026-11-26 使用者要求）。
     * 情境：一張訂單綁定 2 張以上「數量相同」的出貨單、單價不同（例：齒研 35＋雷刻 5，
     * 代表同一批貨走了兩個製程出貨），但訂單單價只記到其中一個製程（5）。
     * 規則：取出貨單品名內容(Content)含「訂單製程(Processing_items)」者的單價當正確單價；
     * 對不到就不動（寧可不改也不亂猜）。與訂單單價相同則不標示。
     * 結果寫入 $orders[i]['ship_fix_price']／['ship_fix_old']。
     */
    function eg_order_price_ship_fix(PDO $db, array &$orders): void
    {
        $ids = [];
        foreach ($orders as $o) {
            if (floatval($o['unit_price'] ?? 0) > 0 && (int)($o['Order_id'] ?? 0) > 0) $ids[] = (int)$o['Order_id'];
        }
        $ids = array_values(array_unique($ids));
        if (!$ids) return;
        $ph = implode(',', array_fill(0, count($ids), '?'));
        try {
            $st = $db->prepare("SELECT x.Order_id, il.IS_id, il.Qty, il.Unit_price, il.Content FROM (
                    SELECT Order_id, IS_id FROM is_list WHERE Order_id IN ($ph)
                    UNION
                    SELECT Order_id, IS_id FROM shipment_order_map WHERE Order_id IN ($ph)
                ) x JOIN is_list il ON il.IS_id = x.IS_id");
            $st->execute(array_merge($ids, $ids));
            $by = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $by[(int)$r['Order_id']][] = $r;
        } catch (Exception $e) { return; }

        foreach ($orders as &$o) {
            $oid = (int)($o['Order_id'] ?? 0);
            $rows = $by[$oid] ?? [];
            if (count($rows) < 2) continue;
            $proc = trim((string)($o['Processing_items'] ?? ''));
            if ($proc === '') continue;
            // 只處理「數量相同、單價不同」的多製程出貨
            $qtys = array_unique(array_map(function ($r) { return (int)$r['Qty']; }, $rows));
            $prices = array_unique(array_map(function ($r) { return round(floatval($r['Unit_price']), 4); }, $rows));
            if (count($qtys) !== 1 || count($prices) < 2) continue;
            $hit = [];
            foreach ($rows as $r) {
                if (floatval($r['Unit_price']) > 0 && mb_strpos((string)$r['Content'], $proc, 0, 'UTF-8') !== false) {
                    $hit[round(floatval($r['Unit_price']), 4)] = true;
                }
            }
            if (count($hit) !== 1) continue; // 對不到或對到多種價格＝不猜
            $new = array_key_first($hit);
            $old = round(floatval($o['unit_price']), 4);
            if (abs($new - $old) < 0.00005) continue;
            $o['ship_fix_price'] = $new;
            $o['ship_fix_old']   = $old;
        }
        unset($o);
    }
}
