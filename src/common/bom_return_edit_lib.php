<?php
// 修改／刪除「移送批次」與「回廠紀錄」的唯一實作（2026-11-06 使用者交辦）。
// 使用端：views/pm/OreadyReply_ForPm_BaseOfTime_ajax.php（ber_* 動作）。資料表同 bom_outsource_lib.php。
// 規則：
//  - 角色功能碼 oready_edit_return（或本頁管理員）；唯讀角色一律不可；後端每個動作都再驗一次
//  - 修改移送數量／回廠數量：這一站累計回廠良品數不可低於「已報工／QC 已通報」的數量，
//    也不可讓回廠＋報廢＋取回超過該批移送數量，移送總量不可超過製程發單數
//  - 刪除：只有「當天建立」的回廠紀錄／移送批次可刪（誤送、誤按回廠）
//  - 每次動作都寫 bom_ing_event 留紀錄（誰、改了什麼）
require_once __DIR__ . '/role_features_helper.php';
require_once __DIR__ . '/bom_outsource_lib.php';

if (!function_exists('ber_is_admin')) {
    function ber_is_admin(PDO $db, int $uid): bool {
        return oready_resolve_is_admin($db, $uid, '/EGsystem/views/pm/OreadyReply_ForPm_BaseOfTime.php');
    }
}

if (!function_exists('ber_can_admin_fix')) {
    /** 可否使用「管理員修正」（面板＋回廠修正模式）：管理員，或持有 oready_admin_fix 且不是唯讀角色。只開放這一項，不含其他管理員功能。 */
    function ber_can_admin_fix(PDO $db, int $uid): bool {
        if ($uid <= 0) return false;
        $f = rf_load_user_features($db, $uid);
        if (in_array('oready_readonly', $f, true)) return false;
        if (ber_is_admin($db, $uid)) return true;
        return in_array('oready_admin_fix', $f, true); // 不用 rf_has_feature：'all' 角色已由 ber_is_admin 涵蓋
    }
}

if (!function_exists('ber_can_edit')) {
    function ber_can_edit(PDO $db, int $uid): bool {
        if ($uid <= 0) return false;
        $f = rf_load_user_features($db, $uid);
        // 唯讀要角色明確勾選才算（不可用 rf_has_feature，它把 'all' 當成符合一切）
        if (in_array('oready_readonly', $f, true)) return false;
        if (ber_is_admin($db, $uid)) return true;
        if (in_array('oready_admin_fix', $f, true)) return true;
        return rf_has_feature($f, 'oready_edit_return');
    }
}

if (!function_exists('ber_reported')) {
    /** 這一站已經通報的數量：QC 檢驗（允收+特採+異常+驗退）與報工（良品+NG），取較大者當回廠數量下限。 */
    function ber_reported(PDO $db, int $fid): array {
        $q = $db->prepare("SELECT COALESCE(SUM(QC_ok_sqty),0)+COALESCE(SUM(QC_aod_sqty),0)+COALESCE(SUM(QC_QQ_sqty),0)+COALESCE(SUM(QC_ng_sqty),0) FROM QC_check WHERE bom_ing_fid_ref=?");
        $q->execute([(string)$fid]);
        $qc = (float)$q->fetchColumn();
        $p = $db->prepare("SELECT COALESCE(SUM(produced_qty),0) FROM pm_process_daily_report WHERE bom_ing_fid=?");
        $p->execute([$fid]);
        $pm = (float)$p->fetchColumn();
        $n = $db->prepare("SELECT COALESCE(SUM(ng.ng_qty),0) FROM pm_process_daily_ng ng JOIN pm_process_daily_report r ON r.report_id=ng.report_id WHERE r.bom_ing_fid=?");
        $n->execute([$fid]);
        $ng = (float)$n->fetchColumn();
        return ['qc' => $qc, 'pm' => $pm + $ng, 'need' => max($qc, $pm + $ng)];
    }
}

if (!function_exists('ber_list')) {
    function ber_list(PDO $db, int $fid): array {
        eg_bom_outsource_ensure_schema($db);
        $bi = $db->prepare("SELECT bom, bom_sn, process_no, sqty, processing_state FROM bom_ing WHERE bom_ing_fid=?");
        $bi->execute([$fid]);
        $proc = $bi->fetch(PDO::FETCH_ASSOC);
        if (!$proc) throw new Exception('找不到這個製程');
        $bs = $db->prepare("SELECT *, (DATE(created_at)=CURDATE()) AS is_today FROM bom_ing_outsource_batch WHERE bom_ing_fid=? ORDER BY batch_id");
        $bs->execute([$fid]);
        $batches = $bs->fetchAll(PDO::FETCH_ASSOC);
        $rs = $db->prepare("SELECT r.*, (DATE(r.created_at)=CURDATE()) AS is_today, DATE_FORMAT(r.return_date,'%Y-%m-%d') AS rd, u.user_cname AS by_name
                              FROM bom_ing_outsource_return r LEFT JOIN user u ON u.id=r.created_by
                             WHERE r.bom_ing_fid=? ORDER BY r.return_id");
        $rs->execute([$fid]);
        $by = [];
        foreach ($rs->fetchAll(PDO::FETCH_ASSOC) as $r) $by[(int)$r['batch_id']][] = $r;
        $out = [];
        $retTotal = 0.0;
        foreach ($batches as $b) {
            $retTotal += (float)$b['return_qty'];
            $out[] = ['batch_id' => (int)$b['batch_id'], 'maker' => (string)($b['maker_id'] ?? ''), 'send_qty' => (float)$b['send_qty'],
                'send_date' => !empty($b['send_date']) ? substr($b['send_date'], 0, 10) : '', 'return_qty' => (float)$b['return_qty'],
                'scrap_qty' => (float)$b['scrap_qty'], 'withdrawn_qty' => (float)($b['withdrawn_qty'] ?? 0), 'short_qty' => (float)($b['short_qty'] ?? 0), 'badmat_qty' => (float)($b['badmat_qty'] ?? 0), 'status' => $b['status'],
                'is_today' => (int)$b['is_today'] === 1, 'by_name' => (string)($b['issued_by_name'] ?? ''),
                'returns' => array_map(function ($r) {
                    return ['return_id' => (int)$r['return_id'], 'return_qty' => (float)$r['return_qty'], 'scrap_qty' => (float)$r['scrap_qty'],
                        'withdraw_qty' => (float)($r['withdraw_qty'] ?? 0), 'short_qty' => (float)($r['short_qty'] ?? 0), 'badmat_qty' => (float)($r['badmat_qty'] ?? 0), 'return_date' => (string)$r['rd'],
                        'is_today' => (int)$r['is_today'] === 1, 'by_name' => (string)($r['by_name'] ?? ''), 'note' => (string)($r['note'] ?? '')];
                }, $by[(int)$b['batch_id']] ?? [])];
        }
        $rep = ber_reported($db, $fid);
        return ['proc' => ['bom' => $proc['bom'], 'bom_sn' => (int)$proc['bom_sn'], 'sqty' => (float)$proc['sqty'], 'state' => $proc['processing_state']],
                'batches' => $out, 'return_total' => $retTotal, 'reported' => $rep];
    }
}

if (!function_exists('ber_log')) {
    function ber_log(PDO $db, int $fid, string $type, string $note, int $uid): void {
        try {
            $db->prepare("INSERT INTO bom_ing_event (bom_ing_fid, event_type, event_note, Created_By) VALUES (?,?,?,?)")
               ->execute([$fid, $type, mb_substr($note, 0, 500), (string)$uid]);
        } catch (Throwable $e) { /* 稽核紀錄寫入失敗不擋已成功的修改 */ }
    }
}

if (!function_exists('ber_after_change')) {
    /** 重算批次狀態（回廠+報廢+取回 >= 移送 才算結清）；若整站因此從「已回廠」變成還有貨在外且尚無報工／檢驗，狀態退回加工中、清回廠日。 */
    function ber_after_change(PDO $db, int $fid, int $batchId): void {
        // 發單列數量為 0（管理員重建／補登）時，以發單批次送出量為準回填，QC 與其他畫面才不會讀到 0
        $db->prepare("UPDATE bom_ing SET sqty=(SELECT COALESCE(SUM(send_qty),0) FROM bom_ing_outsource_batch WHERE bom_ing_fid=? AND rework_order_id IS NULL) WHERE bom_ing_fid=? AND COALESCE(sqty,0)<=0")->execute([$fid, $fid]);
        $db->prepare("UPDATE bom_ing_outsource_batch SET status=IF(return_qty+scrap_qty+COALESCE(withdrawn_qty,0) >= send_qty - 0.0000001,'closed','open'), updated_at=NOW() WHERE batch_id=?")->execute([$batchId]);
        $allDone = eg_bom_outsource_all_closed($db, $fid) && eg_bom_outsource_fully_sent($db, $fid);
        if ($allDone) return;
        $rep = ber_reported($db, $fid);
        if ($rep['need'] > 0) return; // 已有報工／檢驗，不去動製程狀態
        $db->prepare("UPDATE bom_ing SET processing_state='ing', return_date=NULL, Modified_At=NOW() WHERE bom_ing_fid=? AND processing_state IN ('Q','P') AND return_date IS NOT NULL")->execute([$fid]);
    }
}

if (!function_exists('ber_check_return_floor')) {
    function ber_check_return_floor(PDO $db, int $fid, float $newTotal): void {
        $rep = ber_reported($db, $fid);
        if ($newTotal + 1e-9 < $rep['need']) {
            throw new Exception('修改後這一站回廠數量合計 ' . $newTotal . ' 少於已通報的數量 ' . $rep['need']
                . '（QC檢驗 ' . $rep['qc'] . '、報工 ' . $rep['pm'] . '），請先處理報工／QC紀錄，避免資料不一致');
        }
    }
}

if (!function_exists('ber_save_send')) {
    /** 修改某一批的移送數量。 */
    function ber_save_send(PDO $db, int $fid, int $batchId, float $newSend, int $uid, bool $force = false): array {
        eg_bom_outsource_ensure_schema($db);
        if ($newSend <= 0) throw new Exception('移送數量必須大於 0');
        $db->beginTransaction();
        try {
            $st = $db->prepare("SELECT * FROM bom_ing_outsource_batch WHERE batch_id=? AND bom_ing_fid=? FOR UPDATE");
            $st->execute([$batchId, $fid]);
            $b = $st->fetch(PDO::FETCH_ASSOC);
            if (!$b) throw new Exception('找不到這一批（可能已被刪除，請重新整理）');
            $used = (float)$b['return_qty'] + (float)$b['scrap_qty'] + (float)($b['withdrawn_qty'] ?? 0);
            if ($newSend + 1e-9 < $used) throw new Exception('移送數量不可少於這批已回廠＋報廢＋取回的 ' . $used);
            $sq = $db->prepare("SELECT sqty FROM bom_ing WHERE bom_ing_fid=?");
            $sq->execute([$fid]);
            $stage = (float)$sq->fetchColumn();
            $sum = $db->prepare("SELECT COALESCE(SUM(send_qty - COALESCE(withdrawn_qty,0) + COALESCE(short_qty,0)),0) FROM bom_ing_outsource_batch WHERE bom_ing_fid=? AND batch_id<>? AND rework_order_id IS NULL");
            $sum->execute([$fid, $batchId]);
            $others = (float)$sum->fetchColumn();
            if (!$force && $stage > 0 && (int)($b['rework_order_id'] ?? 0) === 0 && $others + $newSend - (float)($b['withdrawn_qty'] ?? 0) + (float)($b['short_qty'] ?? 0) > $stage + 1e-9) {
                throw new Exception('各批移送數量合計不可超過這一站的發單數 ' . $stage);
            }
            $db->prepare("UPDATE bom_ing_outsource_batch SET send_qty=?, updated_at=NOW() WHERE batch_id=?")->execute([$newSend, $batchId]);
            ber_after_change($db, $fid, $batchId);
            ber_log($db, $fid, 'send_edit', '修改移送數量 批次#' . $batchId . '：' . (float)$b['send_qty'] . ' → ' . $newSend, $uid);
            $db->commit();
            return ['old' => (float)$b['send_qty'], 'new' => $newSend];
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    }
}

if (!function_exists('ber_save_return')) {
    /** 修改某一次回廠紀錄的回廠／報廢／取回數量與回廠日。 */
    function ber_save_return(PDO $db, int $fid, int $returnId, float $ret, float $scrap, float $wd, ?string $date, int $uid, bool $force = false, float $short = 0, float $badmat = 0): array {
        eg_bom_outsource_ensure_schema($db);
        if ($ret < 0 || $scrap < 0 || $wd < 0 || $short < 0 || $badmat < 0) throw new Exception('數量不可為負數');
        // 發單短少併入取回、發料不良併入報廢（子集標記另存），其餘算式不變
        $scrap += $badmat; $wd += $short;
        if ($ret + $scrap + $wd <= 0) throw new Exception('回廠、報廢、取回至少要填一個（要整筆作廢請用刪除）');
        if ($date !== null && $date !== '') {
            $dt = DateTime::createFromFormat('Y-m-d', $date);
            if (!$dt || $dt->format('Y-m-d') !== $date) throw new Exception('回廠日格式不正確');
            if ($date > date('Y-m-d')) throw new Exception('回廠日不可晚於今天');
        } else { $date = null; }
        $db->beginTransaction();
        try {
            $st = $db->prepare("SELECT * FROM bom_ing_outsource_return WHERE return_id=? AND bom_ing_fid=? FOR UPDATE");
            $st->execute([$returnId, $fid]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) throw new Exception('找不到這筆回廠紀錄（可能已被刪除，請重新整理）');
            $bs = $db->prepare("SELECT * FROM bom_ing_outsource_batch WHERE batch_id=? FOR UPDATE");
            $bs->execute([$r['batch_id']]);
            $b = $bs->fetch(PDO::FETCH_ASSOC);
            if (!$b) throw new Exception('找不到所屬批次');
            $nr = (float)$b['return_qty'] - (float)$r['return_qty'] + $ret;
            $ns = (float)$b['scrap_qty']  - (float)$r['scrap_qty']  + $scrap;
            $nw = (float)($b['withdrawn_qty'] ?? 0) - (float)($r['withdraw_qty'] ?? 0) + $wd;
            $nsh = max(0, (float)($b['short_qty'] ?? 0) - (float)($r['short_qty'] ?? 0) + $short);
            $nbm = max(0, (float)($b['badmat_qty'] ?? 0) - (float)($r['badmat_qty'] ?? 0) + $badmat);
            if ($nr + $ns + $nw > (float)$b['send_qty'] + 1e-9) {
                throw new Exception('回廠＋報廢＋取回合計 ' . ($nr + $ns + $nw) . ' 超過這批移送數量 ' . $b['send_qty']);
            }
            $tot = $db->prepare("SELECT COALESCE(SUM(return_qty),0) FROM bom_ing_outsource_batch WHERE bom_ing_fid=? AND batch_id<>?");
            $tot->execute([$fid, $b['batch_id']]);
            if (!$force) ber_check_return_floor($db, $fid, (float)$tot->fetchColumn() + $nr);
            $db->prepare("UPDATE bom_ing_outsource_batch SET return_qty=?, scrap_qty=?, withdrawn_qty=?, short_qty=?, badmat_qty=?, updated_at=NOW() WHERE batch_id=?")->execute([$nr, $ns, $nw, $nsh, $nbm, $b['batch_id']]);
            $db->prepare("UPDATE bom_ing_outsource_return SET return_qty=?, scrap_qty=?, withdraw_qty=?, short_qty=?, badmat_qty=?, return_date=COALESCE(?,return_date) WHERE return_id=?")->execute([$ret, $scrap, $wd, $short, $badmat, $date, $returnId]);
            ber_after_change($db, $fid, (int)$b['batch_id']);
            ber_log($db, $fid, 'return_edit', '修改回廠紀錄#' . $returnId . '：回廠 ' . (float)$r['return_qty'] . '→' . $ret . '、報廢 ' . (float)$r['scrap_qty'] . '→' . $scrap . '、取回 ' . (float)($r['withdraw_qty'] ?? 0) . '→' . $wd . '（含發單短少 ' . (float)($r['short_qty'] ?? 0) . '→' . $short . '、發料不良 ' . (float)($r['badmat_qty'] ?? 0) . '→' . $badmat . '）', $uid);
            $db->commit();
            return ['batch_id' => (int)$b['batch_id']];
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    }
}

if (!function_exists('ber_delete_return')) {
    /** 刪除當天建立的回廠紀錄（誤按回廠）。 */
    function ber_delete_return(PDO $db, int $fid, int $returnId, int $uid, bool $force = false): void {
        eg_bom_outsource_ensure_schema($db);
        $db->beginTransaction();
        try {
            $st = $db->prepare("SELECT *, (DATE(created_at)=CURDATE()) AS is_today FROM bom_ing_outsource_return WHERE return_id=? AND bom_ing_fid=? FOR UPDATE");
            $st->execute([$returnId, $fid]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) throw new Exception('找不到這筆回廠紀錄（可能已被刪除，請重新整理）');
            if (!$force && (int)$r['is_today'] !== 1) throw new Exception('只有當天建立的回廠紀錄可以刪除');
            $bs = $db->prepare("SELECT * FROM bom_ing_outsource_batch WHERE batch_id=? FOR UPDATE");
            $bs->execute([$r['batch_id']]);
            $b = $bs->fetch(PDO::FETCH_ASSOC);
            if (!$b) throw new Exception('找不到所屬批次');
            $nr = (float)$b['return_qty'] - (float)$r['return_qty'];
            $tot = $db->prepare("SELECT COALESCE(SUM(return_qty),0) FROM bom_ing_outsource_batch WHERE bom_ing_fid=? AND batch_id<>?");
            $tot->execute([$fid, $b['batch_id']]);
            if (!$force) ber_check_return_floor($db, $fid, (float)$tot->fetchColumn() + $nr);
            $db->prepare("UPDATE bom_ing_outsource_batch SET return_qty=GREATEST(0,return_qty-?), scrap_qty=GREATEST(0,scrap_qty-?), withdrawn_qty=GREATEST(0,COALESCE(withdrawn_qty,0)-?), short_qty=GREATEST(0,short_qty-?), badmat_qty=GREATEST(0,badmat_qty-?), updated_at=NOW() WHERE batch_id=?")
               ->execute([(float)$r['return_qty'], (float)$r['scrap_qty'], (float)($r['withdraw_qty'] ?? 0), (float)($r['short_qty'] ?? 0), (float)($r['badmat_qty'] ?? 0), $b['batch_id']]);
            $db->prepare("DELETE FROM bom_ing_outsource_return WHERE return_id=?")->execute([$returnId]);
            ber_after_change($db, $fid, (int)$b['batch_id']);
            ber_log($db, $fid, 'return_delete', '刪除當天回廠紀錄#' . $returnId . '（回廠 ' . (float)$r['return_qty'] . '、報廢 ' . (float)$r['scrap_qty'] . '、取回 ' . (float)($r['withdraw_qty'] ?? 0) . '）', $uid);
            $db->commit();
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    }
}

if (!function_exists('ber_delete_batch')) {
    /** 刪除當天建立、尚無任何回廠紀錄的移送批次（誤送）。 */
    function ber_delete_batch(PDO $db, int $fid, int $batchId, int $uid, bool $force = false): void {
        eg_bom_outsource_ensure_schema($db);
        $db->beginTransaction();
        try {
            $st = $db->prepare("SELECT *, (DATE(created_at)=CURDATE()) AS is_today FROM bom_ing_outsource_batch WHERE batch_id=? AND bom_ing_fid=? FOR UPDATE");
            $st->execute([$batchId, $fid]);
            $b = $st->fetch(PDO::FETCH_ASSOC);
            if (!$b) throw new Exception('找不到這一批（可能已被刪除，請重新整理）');
            if (!$force && (int)$b['is_today'] !== 1) throw new Exception('只有當天建立的移送批次可以刪除');
            $n = $db->prepare("SELECT COUNT(*) FROM bom_ing_outsource_return WHERE batch_id=?");
            $n->execute([$batchId]);
            if ($force) {
                $db->prepare("DELETE FROM bom_ing_outsource_return WHERE batch_id=?")->execute([$batchId]);
            } elseif ((int)$n->fetchColumn() > 0 || (float)$b['return_qty'] > 0 || (float)$b['scrap_qty'] > 0 || (float)($b['withdrawn_qty'] ?? 0) > 0) {
                throw new Exception('這批已有回廠／報廢／取回紀錄，請先刪除那些紀錄');
            }
            $c = $db->prepare("SELECT COUNT(*) FROM bom_ing_outsource_batch WHERE bom_ing_fid=?");
            $c->execute([$fid]);
            $isLastBatch = ((int)$c->fetchColumn() <= 1);
            // 一般操作：唯一一批不可刪（要整站退回請用「取消移轉」）；管理員修正模式（$force）可刪，用來清掉多出來的錯誤發單
            if ($isLastBatch && !$force) throw new Exception('這是這一站唯一的移送批次，要整站退回請使用「取消移轉」');
            $db->prepare("DELETE FROM bom_ing_outsource_batch WHERE batch_id=?")->execute([$batchId]);
            if (!$isLastBatch) { ber_sync_row_maker($db, $fid); if ($force) ber_reset_unreturned_state($db, $fid); }   // 刪掉的若是列表正顯示的那一批，廠商改跟剩下的批次
            if ($isLastBatch && $force) {
                ber_reset_unreturned_state($db, $fid);
                // 與補發單（N→ing 並補發包日）對稱：最後一批刪掉後，仍停在加工中的站退回未發包，免得留下沒有發單的「加工中」
                $db->prepare("UPDATE bom_ing SET processing_state='N', outsource_date=NULL WHERE bom_ing_fid=? AND processing_state='ing'")->execute([$fid]);
            }
            ber_log($db, $fid, 'send_delete', '刪除當天誤送批次#' . $batchId . '（移送 ' . (float)$b['send_qty'] . '，' . ($b['maker_id'] ?? '') . '）', $uid);
            $db->commit();
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    }
}

if (!function_exists('ber_check_past_date')) {
    function ber_check_past_date(?string $date, string $label): ?string {
        if ($date === null || $date === '') return null;
        $dt = DateTime::createFromFormat('Y-m-d', $date);
        if (!$dt || $dt->format('Y-m-d') !== $date) throw new Exception($label . '格式不正確');
        if ($date > date('Y-m-d')) throw new Exception($label . '不可晚於今天');
        return $date;
    }
}

if (!function_exists('ber_add_batch')) {
    /** 補登一個過去的移送批次（可拆給不同廠商）。不動製程狀態／回廠日，回廠量之後用 ber_add_return 補。 */
    function ber_add_batch(PDO $db, int $fid, string $makerNo, string $makerName, float $send, ?string $date, int $uid, bool $force = false): int {
        eg_bom_outsource_ensure_schema($db);
        if ($send <= 0) throw new Exception('移送數量必須大於 0');
        if ($makerNo === '' && $makerName === '') throw new Exception('請選擇廠商');
        $date = ber_check_past_date($date, '送出日');
        $db->beginTransaction();
        try {
            $sq = $db->prepare("SELECT sqty FROM bom_ing WHERE bom_ing_fid=? FOR UPDATE");
            $sq->execute([$fid]);
            $stage = $sq->fetchColumn();
            if ($stage === false) throw new Exception('找不到這個製程');
            $sum = $db->prepare("SELECT COALESCE(SUM(send_qty - COALESCE(withdrawn_qty,0) + COALESCE(short_qty,0)),0) FROM bom_ing_outsource_batch WHERE bom_ing_fid=? AND rework_order_id IS NULL");
            $sum->execute([$fid]);
            $have = (float)$sum->fetchColumn();
            if (!$force && (float)$stage > 0 && $have + $send > (float)$stage + 1e-9) throw new Exception('各批移送數量合計不可超過這一站的發單數 ' . (float)$stage . '（目前已移送 ' . $have . '）');
            $id = eg_bom_outsource_open_batch($db, $fid, $makerNo !== '' ? $makerNo : null, $makerName !== '' ? $makerName : null, $send, $date, null, '（補登）', $uid);
            $db->prepare("UPDATE bom_ing SET sqty=(SELECT COALESCE(SUM(send_qty),0) FROM bom_ing_outsource_batch WHERE bom_ing_fid=? AND rework_order_id IS NULL) WHERE bom_ing_fid=? AND COALESCE(sqty,0)<=0")->execute([$fid, $fid]);
            if ($force) ber_reset_unreturned_state($db, $fid);
            ber_log($db, $fid, 'send_backfill', '補登移送批次#' . $id . '：' . $makerName . ' ' . $send . '（送出日 ' . ($date ?? '-') . '）', $uid);
            $db->commit();
            return $id;
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    }
}

if (!function_exists('ber_add_return')) {
    /** 補登一筆過去的回廠／報廢／取回。回廠量會自然計入 QC 待驗可驗量；不動製程狀態。 */
    function ber_add_return(PDO $db, int $fid, int $batchId, float $ret, float $scrap, float $wd, ?string $date, int $uid, float $short = 0, float $badmat = 0): int {
        eg_bom_outsource_ensure_schema($db);
        if ($ret < 0 || $scrap < 0 || $wd < 0 || $short < 0 || $badmat < 0) throw new Exception('數量不可為負數');
        $scrap += $badmat; $wd += $short;
        if ($ret + $scrap + $wd <= 0) throw new Exception('回廠、報廢、取回至少要填一個');
        $date = ber_check_past_date($date, '回廠日');
        $db->beginTransaction();
        try {
            $bs = $db->prepare("SELECT * FROM bom_ing_outsource_batch WHERE batch_id=? AND bom_ing_fid=? FOR UPDATE");
            $bs->execute([$batchId, $fid]);
            $b = $bs->fetch(PDO::FETCH_ASSOC);
            if (!$b) throw new Exception('找不到這一批（請重新整理）');
            $nr = (float)$b['return_qty'] + $ret; $ns = (float)$b['scrap_qty'] + $scrap; $nw = (float)($b['withdrawn_qty'] ?? 0) + $wd;
            if ($nr + $ns + $nw > (float)$b['send_qty'] + 1e-9) throw new Exception('回廠＋報廢＋取回合計 ' . ($nr + $ns + $nw) . ' 超過這批移送數量 ' . $b['send_qty']);
            $db->prepare("INSERT INTO bom_ing_outsource_return (batch_id, bom_ing_fid, return_qty, scrap_qty, withdraw_qty, short_qty, badmat_qty, return_date, note, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,NOW())")
               ->execute([$batchId, $fid, $ret, $scrap, $wd, $short, $badmat, $date, '補登', $uid ?: null]);
            $rid = (int)$db->lastInsertId();
            $closed = ($nr + $ns + $nw) >= (float)$b['send_qty'] - 0.0000001;
            $db->prepare("UPDATE bom_ing_outsource_batch SET return_qty=?, scrap_qty=?, withdrawn_qty=?, short_qty=short_qty+?, badmat_qty=badmat_qty+?, status=?, updated_at=NOW() WHERE batch_id=?")
               ->execute([$nr, $ns, $nw, $short, $badmat, $closed ? 'closed' : 'open', $batchId]);
            ber_log($db, $fid, 'return_backfill', '補登回廠紀錄#' . $rid . ' 批次#' . $batchId . '：回廠 ' . $ret . '、報廢 ' . $scrap . '、取回 ' . $wd . '（回廠日 ' . ($date ?? '-') . '）', $uid);
            $db->commit();
            return $rid;
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    }
}

if (!function_exists('ber_reset_unreturned_state')) {
    /** 管理員刪／補批次之後的狀態對齊：這一站已經沒有任何回廠紀錄、也沒有報工／QC 通報，狀態卻還停在「已回廠(Q/P)＋回廠日」
     *  （原本回廠結清時寫下的），列表就會一直顯示 QC待驗。有貨在外面→退回加工中(ing)並清回廠日；整站已無批次→退回未發包(N)。 */
    function ber_reset_unreturned_state(PDO $db, int $fid): void {
        if (ber_reported($db, $fid)['need'] > 0) return;
        $r = $db->prepare("SELECT COUNT(*) FROM bom_ing_outsource_return WHERE bom_ing_fid=?");
        $r->execute([$fid]);
        if ((int)$r->fetchColumn() > 0) return;
        $b = $db->prepare("SELECT COUNT(*), COALESCE(SUM(send_qty-return_qty-scrap_qty-COALESCE(withdrawn_qty,0)>0.0000001),0) FROM bom_ing_outsource_batch WHERE bom_ing_fid=? AND rework_order_id IS NULL");
        $b->execute([$fid]);
        [$cnt, $open] = array_map('intval', $b->fetch(PDO::FETCH_NUM));
        if ($cnt === 0) {
            $db->prepare("UPDATE bom_ing SET processing_state='N', outsource_date=NULL, return_date=NULL, Modified_At=NOW() WHERE bom_ing_fid=? AND processing_state IN ('ing','Q','P')")->execute([$fid]);
        } elseif ($open > 0) {
            $db->prepare("UPDATE bom_ing SET processing_state='ing', return_date=NULL, Modified_At=NOW() WHERE bom_ing_fid=? AND processing_state IN ('Q','P')")->execute([$fid]);
        }
    }
}

if (!function_exists('ber_sync_row_maker')) {
    /** 製程列（BOM總覽顯示的廠商）跟批次保持一致：唯一實作。規則同分批——取「還在外面數量最多」的未結清批次，全部結清則取最新一批。
     *  凡是會改動批次廠商／刪除批次的入口都要呼叫，否則列表會停在舊廠商。沒有任何批次時不動。 */
    function ber_sync_row_maker(PDO $db, int $fid): void {
        $ob = $db->prepare("SELECT maker_id_no, maker_id FROM bom_ing_outsource_batch WHERE bom_ing_fid=? AND rework_order_id IS NULL
                            ORDER BY (status='open') DESC, (send_qty-return_qty-scrap_qty-COALESCE(withdrawn_qty,0)) DESC, batch_id DESC LIMIT 1");
        $ob->execute([$fid]);
        if ($top = $ob->fetch(PDO::FETCH_ASSOC)) {
            $db->prepare("UPDATE bom_ing SET maker_id_no=?, maker_id=?, Modified_At=NOW() WHERE bom_ing_fid=?")->execute([$top['maker_id_no'], $top['maker_id'], $fid]);
        }
    }
}

if (!function_exists('ber_save_batch_meta')) {
    /** 管理員：修改批次的廠商與送出日。 */
    function ber_save_batch_meta(PDO $db, int $fid, int $batchId, string $makerNo, string $makerName, ?string $date, int $uid): void {
        eg_bom_outsource_ensure_schema($db);
        $date = ber_check_past_date($date, '送出日');
        if ($makerNo === '' && $makerName === '') throw new Exception('請選擇廠商');
        $st = $db->prepare("SELECT maker_id_no, maker_id, send_date FROM bom_ing_outsource_batch WHERE batch_id=? AND bom_ing_fid=?");
        $st->execute([$batchId, $fid]);
        $o = $st->fetch(PDO::FETCH_ASSOC);
        if (!$o) throw new Exception('找不到這一批（請重新整理）');
        $db->prepare("UPDATE bom_ing_outsource_batch SET maker_id_no=?, maker_id=?, send_date=COALESCE(?,send_date), updated_at=NOW() WHERE batch_id=?")
           ->execute([$makerNo !== '' ? $makerNo : null, $makerName !== '' ? $makerName : null, $date, $batchId]);
        ber_sync_row_maker($db, $fid);
        ber_log($db, $fid, 'batch_meta_edit', '管理員修改批次#' . $batchId . '：廠商 ' . ($o['maker_id'] ?? '') . '→' . $makerName . '、送出日 ' . substr((string)$o['send_date'], 0, 10) . '→' . ($date ?? '不變'), $uid);
    }
}

if (!function_exists('ber_qc_list')) {
    function ber_qc_list(PDO $db, int $fid): array {
        $st = $db->prepare("SELECT qc_check_id, DATE_FORMAT(QC_check_date,'%Y-%m-%d') d, COALESCE(QC_ok_sqty,0) ok, COALESCE(QC_aod_sqty,0) aod, COALESCE(QC_QQ_sqty,0) qq, COALESCE(QC_ng_sqty,0) ng FROM QC_check WHERE bom_ing_fid_ref=? ORDER BY qc_check_id");
        $st->execute([(string)$fid]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('ber_qc_save')) {
    /** 管理員：修正一筆 QC 檢驗紀錄的各項數量（允收／特採／異常／驗退）。 */
    function ber_qc_save(PDO $db, int $fid, int $qcId, int $ok, int $aod, int $qq, int $ng, int $uid): void {
        if ($ok < 0 || $aod < 0 || $qq < 0 || $ng < 0) throw new Exception('數量不可為負數');
        $db->beginTransaction();
        try {
            $st = $db->prepare("SELECT COALESCE(QC_ok_sqty,0) ok, COALESCE(QC_aod_sqty,0) aod, COALESCE(QC_QQ_sqty,0) qq, COALESCE(QC_ng_sqty,0) ng FROM QC_check WHERE qc_check_id=? AND bom_ing_fid_ref=? FOR UPDATE");
            $st->execute([$qcId, (string)$fid]);
            $o = $st->fetch(PDO::FETCH_ASSOC);
            if (!$o) throw new Exception('找不到這筆 QC 檢驗紀錄');
            $db->prepare("UPDATE QC_check SET QC_ok_sqty=?, QC_aod_sqty=?, QC_QQ_sqty=?, QC_ng_sqty=?, updated_by=?, updated_at=NOW() WHERE qc_check_id=?")->execute([$ok, $aod, $qq, $ng, $uid, $qcId]);
            ber_log($db, $fid, 'qc_edit', '管理員修正QC檢驗#' . $qcId . '：允收 ' . $o['ok'] . '→' . $ok . '、特採 ' . $o['aod'] . '→' . $aod . '、異常 ' . $o['qq'] . '→' . $qq . '、驗退 ' . $o['ng'] . '→' . $ng, $uid);
            $db->commit();
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    }
}
