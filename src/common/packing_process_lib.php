<?php
// =============================================================================
// src/common/packing_process_lib.php
// -----------------------------------------------------------------------------
// 「包裝製程」的唯一實作：判斷某個 process_no 有沒有被設定為包裝排程
// （views/pm/packing_schedule.php「包裝製程設定」）認定的包裝製程。
//
// 為什麼要獨立成共用庫：包裝排程頁已經有自己一整套獨立的包裝檢驗流程
// （qc_packing_inspection／qc_packing_inspection_data），凡是被設成「包裝製程」
// 的 bom_ing 站別，一律不該再出現在線上檢驗（views/QC/inspection_entry_v2.php
// 與 QC 待驗清單）可以建立檢驗紀錄表的製程清單裡——但「全製程合併列印」仍要把
// 包裝檢驗的結果一併印出來。判斷「是不是包裝製程」這件事因此會被至少三個模組
// 共用（QC 待驗清單／線上檢驗製程切換／全製程合併列印），不能只留在
// packing_schedule.php 裡（那支檔案本身也只在有人真的開啟包裝排程頁時才會被
// 載入，其他頁面完全看不到它定義的 function）。
//
// pm_packing_process_setting 這張表原本就是 packing_schedule.php 建立的，
// 這裡只是把「讀」這件事收斂成唯一入口；packing_schedule.php 自己的
// get_packing_process_nos() 已改為呼叫這裡（見該檔），不再各自維護一份。
// =============================================================================

if (!function_exists('pk_packing_ensure_schema')) {
    function pk_packing_ensure_schema(PDO $pdo): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS pm_packing_process_setting (
                id INT AUTO_INCREMENT PRIMARY KEY COMMENT '主鍵',
                process_no INT NOT NULL COMMENT '認定為包裝的製程編號，對應 process_no.ProcessNo',
                created_by VARCHAR(11) NULL COMMENT '建立人員',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP COMMENT '建立時間',
                UNIQUE KEY uk_process_no (process_no)
            ) COMMENT='包裝排程：認定為包裝的製程編號設定（可多選）'");
        } catch (Exception $e) { /* 忽略：無建表權限時原樣沿用既有結構 */ }
    }
}

if (!function_exists('pk_packing_process_nos')) {
    // 目前被設定為「包裝製程」的 process_no 清單（唯一實作，全站共用；一個 request 內只查一次）
    function pk_packing_process_nos(PDO $pdo): array
    {
        static $cache = null;
        if ($cache !== null) return $cache;
        pk_packing_ensure_schema($pdo);
        try {
            $rows = $pdo->query("SELECT process_no FROM pm_packing_process_setting ORDER BY process_no")->fetchAll(PDO::FETCH_COLUMN);
        } catch (Exception $e) {
            $rows = [];
        }
        $cache = array_map('intval', $rows);
        return $cache;
    }
}

if (!function_exists('pk_is_packing_process_no')) {
    function pk_is_packing_process_no(PDO $pdo, $processNo): bool
    {
        return in_array((int)$processNo, pk_packing_process_nos($pdo), true);
    }
}

if (!function_exists('pk_packing_rows_for_fid')) {
    // 某個包裝站別（bom_ing_fid）目前所有的包裝檢驗紀錄（可能有好幾批），依建立順序排列。
    // 只讀不寫，供「全製程合併列印」把包裝檢驗結果一併印出來用，不影響 packing_schedule.php
    // 既有的暫存/結案狀態機。
    function pk_packing_rows_for_fid(PDO $pdo, int $fid): array
    {
        try {
            $st = $pdo->prepare("
                SELECT packing_inspection_id, inspection_date, judgement, status,
                       order_qty, bom_total_qty, ok_qty, ng_qty, ship_now_qty, warehouse_qty,
                       packer, inspector, remark, created_at, closed_by, closed_at, pack_no
                FROM qc_packing_inspection
                WHERE bom_ing_fid = ?
                ORDER BY packing_inspection_id ASC
            ");
            $st->execute([$fid]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            return [];
        }
    }
}

if (!function_exists('pk_sync_return_from_packing')) {
    /**
     * 包裝報工（已結案的包裝檢驗紀錄）自動同步成 BOM總覽「已回廠」數量（2026-11-30 使用者交辦）。
     * 冪等：每次依「目前所有已結案紀錄」重算，新增／修改／解鎖改數量都呼叫一次即可。
     * 每筆結案紀錄在 bom_ing_outsource_return 記一列（note='PKG:紀錄id'，回廠日＝該筆檢驗日），
     * 批次累計回廠數量只加減「包裝自動帶入」的那一部分，不動人工按的回廠。
     * 全部回廠且已發完才鏡射 bom_ing.return_date（與 eg_bom_outsource_record_return 同一規則）。
     */
    function pk_sync_return_from_packing(PDO $pdo, int $bomIngFid): void {
        if ($bomIngFid <= 0) return;
        require_once __DIR__ . '/bom_outsource_lib.php';
        eg_bom_outsource_ensure_schema($pdo);
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            $bi = $pdo->prepare("SELECT sqty, maker_id_no, maker_id, outsource_date FROM bom_ing WHERE bom_ing_fid=? FOR UPDATE");
            $bi->execute([$bomIngFid]);
            $row = $bi->fetch(PDO::FETCH_ASSOC);
            if (!$row) { if ($own) $pdo->commit(); return; }

            $bt = $pdo->prepare("SELECT * FROM bom_ing_outsource_batch WHERE bom_ing_fid=? AND rework_order_id IS NULL ORDER BY batch_id LIMIT 1 FOR UPDATE");
            $bt->execute([$bomIngFid]);
            $batch = $bt->fetch(PDO::FETCH_ASSOC);

            $cl = $pdo->prepare("SELECT packing_inspection_id, inspection_date, ok_qty FROM qc_packing_inspection WHERE bom_ing_fid=? AND status='closed'");
            $cl->execute([$bomIngFid]);
            $closed = $cl->fetchAll(PDO::FETCH_ASSOC);
            if (!$batch && !$closed) { if ($own) $pdo->commit(); return; }   // 沒有任何資料可同步，也不憑空開批次

            if (!$batch) {
                $sd = !empty($row['outsource_date']) ? substr($row['outsource_date'], 0, 10) : null;
                $bid = eg_bom_outsource_open_batch($pdo, $bomIngFid, $row['maker_id_no'] ?? null, $row['maker_id'] ?? null,
                    (float)$row['sqty'], $sd, null, '（包裝報工自動建立）', null);
                $bt->execute([$bomIngFid]);
                $batch = $pdo->query("SELECT * FROM bom_ing_outsource_batch WHERE batch_id=" . (int)$bid)->fetch(PDO::FETCH_ASSOC);
            }
            $bid = (int)$batch['batch_id'];

            // 舊的「包裝自動帶入」回廠列總量
            $oldSt = $pdo->prepare("SELECT COALESCE(SUM(return_qty),0) FROM bom_ing_outsource_return WHERE batch_id=? AND note LIKE 'PKG:%'");
            $oldSt->execute([$bid]);
            $oldSum = (float)$oldSt->fetchColumn();
            $pdo->prepare("DELETE FROM bom_ing_outsource_return WHERE batch_id=? AND note LIKE 'PKG:%'")->execute([$bid]);

            $newSum = 0.0;
            $ins = $pdo->prepare("INSERT INTO bom_ing_outsource_return (batch_id, bom_ing_fid, return_qty, scrap_qty, return_date, note, created_at) VALUES (?,?,?,0,?,?,NOW())");
            $lastDate = null;
            foreach ($closed as $c) {
                $q = (float)$c['ok_qty'];
                if ($q <= 0) continue;
                $ins->execute([$bid, $bomIngFid, $q, $c['inspection_date'], 'PKG:' . (int)$c['packing_inspection_id']]);
                $newSum += $q;
                if ($lastDate === null || $c['inspection_date'] > $lastDate) $lastDate = $c['inspection_date'];
            }

            $send = (float)$batch['send_qty'];
            $other = (float)$batch['scrap_qty'] + (float)($batch['withdrawn_qty'] ?? 0);
            $ret = max(0, (float)$batch['return_qty'] - $oldSum) + $newSum;
            $isClosed = ($ret + $other) >= $send - 1e-9;
            $pdo->prepare("UPDATE bom_ing_outsource_batch SET return_qty=?, status=?, updated_at=NOW() WHERE batch_id=?")
                ->execute([$ret, $isClosed ? 'closed' : 'open', $bid]);

            if ($isClosed && $lastDate && eg_bom_outsource_all_closed($pdo, $bomIngFid) && eg_bom_outsource_fully_sent($pdo, $bomIngFid)) {
                $pdo->prepare("UPDATE bom_ing SET return_date=IFNULL(return_date, CONCAT(?, ' ', CURTIME())) WHERE bom_ing_fid=?")->execute([$lastDate, $bomIngFid]);
                // 全部包完＝這一關回廠完成：比照回廠結清，把「加工中(ing)」轉成 QC待驗(Q)／免驗製程直接 P（已是其他狀態不動）
                $stS = $pdo->prepare("SELECT bi.processing_state, bi.sqty, bi.maker_id_no, pn.is_exclude_qc FROM bom_ing bi LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no WHERE bi.bom_ing_fid=?");
                $stS->execute([$bomIngFid]);
                $sRow = $stS->fetch(PDO::FETCH_ASSOC);
                if ($sRow && $sRow['processing_state'] === 'ing') {
                    $newSt = !empty($sRow['is_exclude_qc']) ? 'P' : 'Q';
                    $pdo->prepare("UPDATE bom_ing SET processing_state=?, Modified_At=NOW() WHERE bom_ing_fid=? AND processing_state='ing'")->execute([$newSt, $bomIngFid]);
                    $pdo->prepare("INSERT INTO bom_ing_event (bom_ing_fid, related_bom_ing_fid, event_type, affected_qty, target_maker_id, event_note, Created_By) VALUES (?, NULL, 'return', ?, ?, ?, ?)")
                        ->execute([$bomIngFid, $sRow['sqty'], $sRow['maker_id_no'], '包裝全部完成，狀態 → ' . $newSt, 'system']);
                }
            }
            if ($own) $pdo->commit();
        } catch (Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            error_log('pk_sync_return_from_packing: ' . $e->getMessage());
        }
    }
}
