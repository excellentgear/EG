<?php
// =============================================================================
// order_mill_pin_lib.php — 製程快捷鈕「銑3孔+打PIN」＋對手件訂單自動建立（2026-10-28）唯一實作
//
//  - 設定存 system_parameters(ORDER_MILL_PIN / config)＝{client_ids:[客戶編號…], price:對手件預設單價}
//    ＝管理員在新增/編輯訂單視窗「製程」旁的齒輪設定（綁定哪些客戶會出現這顆鈕、對手件單價）。
//    客戶一律存客戶編號（customer_list.customer_id，改名不會失聯）。
//  - 主訂單存檔時（or_new／or_update）若有按過此鈕且填了對手件料號，就同時建立一張對手件訂單：
//    內容與主訂單相同（客戶／數量／交期／備註…），料號換成對手件、製程只留「銑3孔+打PIN」、單價用設定值。
//  - 兩張訂單的結合關係存 order_mill_pin（main_order_id 為主鍵＝一張主訂單最多一組對手件，
//    重複存檔不會重複建單）。order_track 本身不加欄位。
// =============================================================================

if (!defined('OMP_LABEL')) define('OMP_LABEL', '銑3孔+打PIN');

if (!function_exists('omp_ensure_schema')) {
    /** 建表（可重複執行）。DDL 會隱式 commit，呼叫端一律在 beginTransaction 之前。 */
    function omp_ensure_schema(PDO $db): void {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            if ($db->query("SHOW TABLES LIKE 'order_mill_pin'")->fetchColumn()) return;
            $db->exec("CREATE TABLE order_mill_pin (
                main_order_id INT NOT NULL PRIMARY KEY COMMENT '主訂單 order_track.Order_id',
                mate_order_id INT NOT NULL COMMENT '對手件訂單 order_track.Order_id',
                mate_d_id     INT NOT NULL COMMENT '對手件料號主檔 d_setting.d_id',
                created_by    VARCHAR(50) NULL,
                created_at    DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_mate (mate_order_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='銑3孔+打PIN：主訂單與對手件訂單結合'");
        } catch (Throwable $e) { error_log('omp_ensure_schema: ' . $e->getMessage()); }
    }
}

if (!function_exists('omp_cfg')) {
    /** 設定（客戶編號清單＋單價），缺值補預設：單價 120。 */
    function omp_cfg(PDO $db): array {
        $cfg = ['client_ids' => [], 'price' => 120];
        try {
            $st = $db->prepare("SELECT param_value FROM system_parameters WHERE param_group='ORDER_MILL_PIN' AND param_key='config' LIMIT 1");
            $st->execute();
            $j = json_decode((string)$st->fetchColumn(), true);
            if (is_array($j)) {
                if (isset($j['client_ids']) && is_array($j['client_ids'])) {
                    $cfg['client_ids'] = array_values(array_unique(array_filter(array_map('strval', $j['client_ids']), 'strlen')));
                }
                if (isset($j['price']) && is_numeric($j['price']) && (float)$j['price'] >= 0) $cfg['price'] = (float)$j['price'];
            }
        } catch (Throwable $e) { /* 預設值 */ }
        return $cfg;
    }
}

if (!function_exists('omp_cfg_save')) {
    /** 存設定；客戶編號必須真的存在於客戶主檔，單價必須是 0 以上的數字。回傳 [ok, msg, cfg]。 */
    function omp_cfg_save(PDO $db, array $clientIds, $price, string $by): array {
        if (!is_numeric($price) || (float)$price < 0 || (float)$price > 99999999) return [false, '單價必須是 0 以上的數字', null];
        $ids = [];
        foreach ($clientIds as $c) {
            $c = trim((string)$c);
            if ($c === '') continue;
            $st = $db->prepare("SELECT 1 FROM customer_list WHERE customer_id = ?");
            $st->execute([$c]);
            if (!$st->fetchColumn()) return [false, '客戶編號不存在：' . $c, null];
            $ids[$c] = $c;
        }
        $cfg = ['client_ids' => array_values($ids), 'price' => round((float)$price, 2)];
        $db->prepare("INSERT INTO system_parameters (param_group, param_key, param_value, description, updated_by)
                      VALUES ('ORDER_MILL_PIN','config',?, '銑3孔+打PIN 快捷鈕：出現的客戶與對手件預設單價', ?)
                      ON DUPLICATE KEY UPDATE param_value=VALUES(param_value), updated_by=VALUES(updated_by)")
           ->execute([json_encode($cfg, JSON_UNESCAPED_UNICODE), $by]);
        return [true, '', $cfg];
    }
}

if (!function_exists('omp_pair_of')) {
    /** 這張訂單的結合資訊（不論它是主訂單或對手件訂單），沒有回 null。 */
    function omp_pair_of(PDO $db, int $orderId): ?array {
        omp_ensure_schema($db);
        $st = $db->prepare("SELECT m.main_order_id, m.mate_order_id, m.mate_d_id,
                                   om.Order_oo AS main_oo, ds.D_Setting_Id AS main_part,
                                   ot.Order_oo AS mate_oo, d.D_Setting_Id AS mate_part
                              FROM order_mill_pin m
                              LEFT JOIN order_track om ON om.Order_id = m.main_order_id
                              LEFT JOIN d_setting ds ON ds.d_id = om.d_id_ID
                              LEFT JOIN order_track ot ON ot.Order_id = m.mate_order_id
                              LEFT JOIN d_setting d ON d.d_id = m.mate_d_id
                             WHERE m.main_order_id = :o OR m.mate_order_id = :o LIMIT 1");
        $st->execute([':o' => $orderId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        $r['role'] = ((int)$r['main_order_id'] === $orderId) ? 'main' : 'mate';
        return $r;
    }
}

if (!function_exists('omp_requested')) {
    /** 這次存檔有沒有要求建立對手件（按過鈕、且製程文字真的含「銑3孔+打PIN」）。 */
    function omp_requested(): bool {
        return (string)($_POST['mill_pin_on'] ?? '0') === '1'
            && mb_strpos((string)($_POST['Process'] ?? ''), OMP_LABEL, 0, 'UTF-8') !== false;
    }
}

if (!function_exists('omp_validate')) {
    /**
     * 存主訂單「之前」先驗，不合格就整張都不要存（不會出現主訂單建了、對手件沒建）。
     * $mainOrderId＝0 表示新增。回傳錯誤訊息，通過回 null；不需要建立對手件也回 null。
     */
    function omp_validate(PDO $db, ?string $clientNameId, $mainDId, int $mainOrderId): ?string {
        if (!omp_requested()) return null;
        omp_ensure_schema($db);
        // 編輯時：這張已經有對手件了就不再建立，也不必驗
        if ($mainOrderId > 0 && omp_pair_of($db, $mainOrderId)) return null;
        $cfg = omp_cfg($db);
        if ($clientNameId === null || !in_array((string)$clientNameId, $cfg['client_ids'], true)) {
            return '此客戶未開放「' . OMP_LABEL . '」功能，請聯絡管理員設定。';
        }
        $mate = (int)($_POST['mill_pin_mate_d_id'] ?? 0);
        if ($mate <= 0) return '使用「' . OMP_LABEL . '」必須輸入對手件料號（請從建議清單選取）。';
        if ($mate === (int)$mainDId) return '對手件料號不可與本訂單料號相同。';
        $st = $db->prepare("SELECT Customer_Id FROM d_setting WHERE d_id = ?");
        $st->execute([$mate]);
        $cid = $st->fetchColumn();
        if ($cid === false) return '對手件料號不存在，請重新選取。';
        if ((string)$cid !== (string)$clientNameId) return '對手件料號必須與本訂單是同一個客戶。';
        return null;
    }
}

if (!function_exists('omp_apply')) {
    /**
     * 主訂單存好之後建立對手件訂單。回傳 ['created'=>bool,'order_id'=>?int,'part'=>?string]。
     * 一律先過 omp_validate；已結合過的主訂單不重複建立。
     */
    function omp_apply(PDO $db, int $mainOrderId, string $by): array {
        $none = ['created' => false, 'order_id' => null, 'part' => null];
        if (!omp_requested() || $mainOrderId <= 0) return $none;
        omp_ensure_schema($db);
        if (omp_pair_of($db, $mainOrderId)) return $none;
        $cfg  = omp_cfg($db);
        $mate = (int)($_POST['mill_pin_mate_d_id'] ?? 0);
        $mp = $db->prepare("SELECT D_Setting_Id FROM d_setting WHERE d_id = ?");
        $mp->execute([$mate]);
        $matePartNo = (string)$mp->fetchColumn();
        $m = $db->prepare("SELECT * FROM order_track WHERE Order_id = ?");
        $m->execute([$mainOrderId]);
        $r = $m->fetch(PDO::FETCH_ASSOC);
        if (!$r) return $none;
        try {
            $ins = $db->prepare("INSERT INTO order_track SET
                    Order_oo = :oo, d_id = :part, Specification = NULL, Order_ps = :ps,
                    Client_name = :cn, Qty = :qty, Order_date = :od, Delivery_date = :dd,
                    Delivery_date_2 = NULL, Delivery_date_3 = NULL, C_order = :co, Containers = :ct,
                    Sample = :sm, JIG = :jig, Processing_items = :proc, ate = :ate, ateGet = :ateget,
                    drop_zone = :dz, unit_price = :price, quote_no = NULL, quote_item_id = NULL,
                    Order_status = NULL, split_seq = 1, parent_order_id = NULL,
                    Created_At = NOW(), Created_By = :by, Client_name_ID = :cid,
                    is_urgent = :urg, need_design_draw = :ndd, need_sample_draw = :nsd,
                    d_id_ID = :did, bom_filter_tag = :tag");
            $ins->execute([
                ':oo' => $r['Order_oo'], ':part' => $matePartNo, ':ps' => $r['Order_ps'],
                ':cn' => $r['Client_name'], ':qty' => $r['Qty'], ':od' => $r['Order_date'], ':dd' => $r['Delivery_date'],
                ':co' => $r['C_order'], ':ct' => $r['Containers'], ':sm' => $r['Sample'], ':jig' => $r['JIG'],
                ':proc' => OMP_LABEL, ':ate' => $r['ate'], ':ateget' => $r['ateGet'], ':dz' => $r['drop_zone'],
                ':price' => $cfg['price'], ':by' => $by, ':cid' => $r['Client_name_ID'],
                ':urg' => (int)($r['is_urgent'] ?? 0), ':ndd' => (int)($r['need_design_draw'] ?? 0),
                ':nsd' => (int)($r['need_sample_draw'] ?? 0), ':did' => $mate, ':tag' => $r['bom_filter_tag'] ?? null,
            ]);
            $mateId = (int)$db->lastInsertId();
            $db->prepare("INSERT INTO order_mill_pin (main_order_id, mate_order_id, mate_d_id, created_by) VALUES (?,?,?,?)")
               ->execute([$mainOrderId, $mateId, $mate, $by]);
            // AS 稽核製程標籤：與主訂單相同（對手件也是同一張單的一部分，認定一致）
            if ((int)($r['as_tag_id'] ?? 0) > 0 && function_exists('ot_astag_apply_to_order')) {
                try { ot_astag_apply_to_order($db, $mateId, (int)$r['as_tag_id'], (string)($r['as_tag_scope'] ?? ''), (int)$by, 'form'); } catch (Throwable $e) {}
            }
            // 指定特定設計＝自動轉生管：與主訂單同一套規則，沿用既有唯一實作
            try { if (function_exists('ot_auto_pmget_apply')) ot_auto_pmget_apply($db, $mateId); } catch (Throwable $e) {}
            return ['created' => true, 'order_id' => $mateId, 'part' => $matePartNo];
        } catch (Throwable $e) {
            error_log('omp_apply: ' . $e->getMessage());
            return $none;
        }
    }
}

if (!function_exists('omp_pair_active')) {
    /**
     * 這張訂單目前「仍然結合」的對手件資訊：結合紀錄存在、且兩張訂單的製程都還含「銑3孔+打PIN」。
     * 其中一張的製程已經拿掉這個字樣＝視為已解除結合（回 null，並順手清掉結合紀錄）。
     */
    function omp_pair_active(PDO $db, int $orderId): ?array {
        $p = omp_pair_of($db, $orderId);
        if (!$p) return null;
        $st = $db->prepare("SELECT Order_id, Processing_items FROM order_track WHERE Order_id IN (?,?)");
        $st->execute([(int)$p['main_order_id'], (int)$p['mate_order_id']]);
        $has = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $has[(int)$r['Order_id']] = mb_strpos((string)$r['Processing_items'], OMP_LABEL, 0, 'UTF-8') !== false;
        if (count($has) === 2 && !in_array(false, $has, true)) {
            $p['other_order_id'] = ($p['role'] === 'main') ? (int)$p['mate_order_id'] : (int)$p['main_order_id'];
            $p['other_oo']       = ($p['role'] === 'main') ? $p['mate_oo'] : $p['main_oo'];
            $p['other_part']     = ($p['role'] === 'main') ? $p['mate_part'] : $p['main_part'];
            return $p;
        }
        omp_unlink($db, (int)$p['main_order_id']);
        return null;
    }
}
if (!function_exists('omp_pairs_for_orders')) {
    /**
     * 清單顯示用（純讀取、不改任何資料）：一次查多張訂單目前「仍結合」的對手件。
     * 回傳 [Order_id => ['role'=>'main|mate','other_oo'=>…,'other_part'=>…]]；沒有結合的訂單不在陣列內。
     */
    function omp_pairs_for_orders(PDO $db, array $orderIds): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
        if (!$ids) return [];
        try {
            if (!$db->query("SHOW TABLES LIKE 'order_mill_pin'")->fetchColumn()) return [];
            $in = implode(',', $ids);
            $rows = $db->query("SELECT m.main_order_id, m.mate_order_id,
                                       mo.Order_oo AS main_oo, mo.Processing_items AS main_proc, md.D_Setting_Id AS main_part,
                                       ma.Order_oo AS mate_oo, ma.Processing_items AS mate_proc, mt.D_Setting_Id AS mate_part
                                  FROM order_mill_pin m
                                  JOIN order_track mo ON mo.Order_id = m.main_order_id
                                  JOIN order_track ma ON ma.Order_id = m.mate_order_id
                                  LEFT JOIN d_setting md ON md.d_id = mo.d_id_ID
                                  LEFT JOIN d_setting mt ON mt.d_id = m.mate_d_id
                                 WHERE m.main_order_id IN ($in) OR m.mate_order_id IN ($in)")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { return []; }
        $out = [];
        foreach ($rows as $r) {
            if (mb_strpos((string)$r['main_proc'], OMP_LABEL, 0, 'UTF-8') === false
                || mb_strpos((string)$r['mate_proc'], OMP_LABEL, 0, 'UTF-8') === false) continue;
            $out[(int)$r['main_order_id']] = ['role' => 'main', 'other_oo' => $r['mate_oo'], 'other_part' => $r['mate_part']];
            $out[(int)$r['mate_order_id']] = ['role' => 'mate', 'other_oo' => $r['main_oo'], 'other_part' => $r['main_part']];
        }
        return $out;
    }
}
if (!function_exists('omp_unlink')) {
    function omp_unlink(PDO $db, int $mainOrderId): void {
        try { $db->prepare("DELETE FROM order_mill_pin WHERE main_order_id = ?")->execute([$mainOrderId]); } catch (Throwable $e) {}
    }
}
