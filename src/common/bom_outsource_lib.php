<?php
/**
 * 加工單流水帳共用庫（2026-08-03 建立，Phase 0）——「送出去/回廠/報廢」數量的唯一實作點
 *
 * 背景：`bom_ing`（每個製程一列）過去只有單一 sqty，沒有回廠數量、沒有報廢數量欄位，
 * 也沒有「同一製程送出去好幾次」的記錄能力（客戶案例：廠商整批報廢、生管重新叫料重跑，
 * 或分批補件回來）。這支庫把「每一次送出去」記成流水帳一列，`bom_ing` 現有欄位不動、
 * 仍是「目前這一關的最新快照」，供既有的甘特圖／KPI／vendor_audit 照舊讀取。
 *
 * 唯一性：要送出/回廠/報廢一律呼叫這支庫，不要各頁自己寫 bom_ing_outsource_batch 的 SQL。
 */

if (!function_exists('eg_bom_outsource_ensure_schema')) {
    function eg_bom_outsource_ensure_schema(PDO $db): void {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            $db->exec("CREATE TABLE IF NOT EXISTS bom_ing_outsource_batch (
                batch_id       INT AUTO_INCREMENT PRIMARY KEY,
                bom_ing_fid    INT NOT NULL COMMENT 'FK -> bom_ing.bom_ing_fid，這一趟外包屬於哪個製程列',
                maker_id_no    VARCHAR(11) NULL COMMENT '廠商代號',
                maker_id       VARCHAR(30) NULL COMMENT '廠商名稱快照',
                send_qty       DECIMAL(14,3) NOT NULL COMMENT '送出數量',
                send_date      DATE NULL COMMENT '送出日',
                est_unit_price DECIMAL(12,2) NULL COMMENT '預估單價（開單當下的參考價，非結算金額）',
                return_qty     DECIMAL(14,3) NOT NULL DEFAULT 0 COMMENT '累積回廠良品數量',
                scrap_qty      DECIMAL(14,3) NOT NULL DEFAULT 0 COMMENT '累積報廢數量',
                actual_amount  DECIMAL(12,2) NULL COMMENT '對帳後的實際結算金額（回填用，不等於單價×數量）',
                status         VARCHAR(10) NOT NULL DEFAULT 'open' COMMENT 'open=尚未結清 closed=已結清(回廠+報廢=送出)',
                batch_no       VARCHAR(30) NULL COMMENT '對外加工單單號，供合併列印/對帳追蹤',
                note           VARCHAR(200) NULL,
                issued_by      INT NULL COMMENT '開立人',
                issued_by_name VARCHAR(50) NULL COMMENT '開立人姓名快照（印在單據上，不須圖章）',
                created_at     DATETIME NULL,
                updated_at     DATETIME NULL,
                INDEX idx_bom_ing_fid (bom_ing_fid),
                INDEX idx_maker (maker_id_no),
                INDEX idx_status (status)
            ) COMMENT='加工單流水帳：每次送出去記一列，累積回廠/報廢數量，供對帳與供應商KPI彙總'");
        } catch (Exception $e) { /* 已存在或無權限，交由呼叫端自行處理 */ }
        try {
            // 逐次回廠紀錄（2026-10-30 分批回廠）：每按一次「確認記錄」記一列，才有每批的回廠日與回廠明細可顯示
            $db->exec("CREATE TABLE IF NOT EXISTS bom_ing_outsource_return (
                return_id   INT AUTO_INCREMENT PRIMARY KEY,
                batch_id    INT NOT NULL COMMENT 'FK -> bom_ing_outsource_batch.batch_id',
                bom_ing_fid INT NOT NULL,
                return_qty  DECIMAL(14,3) NOT NULL DEFAULT 0 COMMENT '本次回廠良品數量',
                scrap_qty   DECIMAL(14,3) NOT NULL DEFAULT 0 COMMENT '本次報廢數量',
                return_date DATE NULL COMMENT '回廠日（業務日期）',
                created_by  INT NULL,
                created_at  DATETIME NULL,
                INDEX idx_batch (batch_id),
                INDEX idx_fid (bom_ing_fid)
            ) COMMENT='加工單逐次回廠紀錄（分批回廠顯示用，彙總數量仍以流水帳為準）'");
        } catch (Exception $e) {}
        try {
            // 取回不加工（2026-10-30）：貨從廠商那邊拿回來、沒加工。批次累計 withdrawn_qty，逐次紀錄 withdraw_qty。
            // 先查欄位再 ALTER（本機 MySQL 9.4 沒有 ADD COLUMN IF NOT EXISTS）；建表／改表一律在交易之外呼叫。
            if (!$db->query("SHOW COLUMNS FROM bom_ing_outsource_batch LIKE 'withdrawn_qty'")->fetch()) {
                $db->exec("ALTER TABLE bom_ing_outsource_batch ADD COLUMN withdrawn_qty DECIMAL(14,3) NOT NULL DEFAULT 0 COMMENT '累計取回不加工數量' AFTER scrap_qty");
            }
            if (!$db->query("SHOW COLUMNS FROM bom_ing_outsource_return LIKE 'withdraw_qty'")->fetch()) {
                $db->exec("ALTER TABLE bom_ing_outsource_return ADD COLUMN withdraw_qty DECIMAL(14,3) NOT NULL DEFAULT 0 COMMENT '本次取回不加工數量' AFTER scrap_qty");
            }
            // 發單短少／發料不良（2026-11-11）：兩者都是「子集」標記——
            //   發單短少 ⊂ withdrawn_qty（貨根本沒到廠商手上，不用重發，不開異常單，只記進異常統計）
            //   發料不良 ⊂ scrap_qty（與報廢一樣自動開異常單）
            // 所以既有「送出−回廠−報廢−取回＝還在外」等算式一律不必改；批次欄位為累計、逐次紀錄欄位為本次。
            foreach (['bom_ing_outsource_batch', 'bom_ing_outsource_return'] as $_t) {
                foreach (['short_qty' => '發單短少數量（含在取回數內）', 'badmat_qty' => '發料不良數量（含在報廢數內）'] as $_c => $_cm) {
                    if (!$db->query("SHOW COLUMNS FROM $_t LIKE '$_c'")->fetch()) {
                        $db->exec("ALTER TABLE $_t ADD COLUMN $_c DECIMAL(14,3) NOT NULL DEFAULT 0 COMMENT '$_cm'");
                    }
                }
            }
            if (!$db->query("SHOW COLUMNS FROM bom_ing_outsource_return LIKE 'note'")->fetch()) {
                $db->exec("ALTER TABLE bom_ing_outsource_return ADD COLUMN note VARCHAR(200) NULL COMMENT '說明（例如取回不加工的原因，選填）' AFTER return_date");
            }
        } catch (Exception $e) {}
        try {
            // 重工批次（2026-11-17）：異常單決策重工後，生管只能依該單重工數量重新發單；重工批次是原批次的子集（那幾件本來就算在原發單量內），
            // 所以所有「已發量／良品量」的加總一律排除 rework_order_id 不為空的批次，避免數量重複計算。
            if (!$db->query("SHOW COLUMNS FROM bom_ing_outsource_batch LIKE 'rework_order_id'")->fetch()) {
                $db->exec("ALTER TABLE bom_ing_outsource_batch ADD COLUMN rework_order_id INT NULL COMMENT '重工批次：對應造成重工的異常單id，一般發單為NULL' , ADD INDEX idx_rework (rework_order_id)");
            }
        } catch (Exception $e) {}
        try {
            // 人工異動保護：手動改過順序/狀態的列，內網ERP重新匯入時不可覆蓋（見 Transfer_ERP_Commit 的 guard）
            $db->exec("ALTER TABLE bom_ing ADD COLUMN manual_seq_override_at DATETIME NULL COMMENT '人工異動戳記：ERP匯入比對用，比這個時間舊的匯入一律略過' AFTER transfer_changed_at");
        } catch (Exception $e) {}
        try {
            $db->exec("ALTER TABLE bom_ing ADD COLUMN manual_seq_override_by INT NULL COMMENT '人工異動操作人' AFTER manual_seq_override_at");
        } catch (Exception $e) {}
    }
}

if (!function_exists('eg_bom_outsource_stamp_manual')) {
    /**
     * 人工改變這一列的順序/狀態時呼叫（transfer_process／quick_sync_transfer／cancel_transfer 等）。
     * 蓋上「人工異動」戳記，內網ERP重新匯入若比這個時間舊，一律視為過期不覆蓋。
     */
    function eg_bom_outsource_stamp_manual(PDO $db, int $bom_ing_fid, $uid): void {
        try {
            $db->prepare("UPDATE bom_ing SET manual_seq_override_at=NOW(), manual_seq_override_by=? WHERE bom_ing_fid=?")
               ->execute([is_numeric($uid) ? (int)$uid : null, $bom_ing_fid]);
        } catch (Exception $e) { /* 欄位可能還沒建立（尚未呼叫 ensure_schema），忽略即可，下次會補上 */ }
    }
}

if (!function_exists('eg_bom_outsource_open_batch')) {
    /**
     * 送出一批（開一筆流水帳）。多半在 transfer_process／quick_sync_transfer 當下自動呼叫，
     * 之後「快速開立加工單」頁面（Phase 2）也會呼叫這支，數量可能小於 bom_ing.sqty（分批送）。
     */
    function eg_bom_outsource_open_batch(PDO $db, int $bom_ing_fid, ?string $maker_id_no, ?string $maker_id,
                                          float $send_qty, ?string $send_date, ?float $est_unit_price,
                                          ?string $note, $uid, ?string $uid_name = null): int {
        eg_bom_outsource_ensure_schema($db);
        $ins = $db->prepare("INSERT INTO bom_ing_outsource_batch
            (bom_ing_fid, maker_id_no, maker_id, send_qty, send_date, est_unit_price, note, issued_by, issued_by_name, created_at, updated_at)
            VALUES (?,?,?,?,?,?,?,?,?,NOW(),NOW())");
        $ins->execute([$bom_ing_fid, $maker_id_no, $maker_id, $send_qty, $send_date, $est_unit_price, $note,
                       is_numeric($uid) ? (int)$uid : null, $uid_name]);
        return (int)$db->lastInsertId();
    }
}

if (!function_exists('eg_bom_outsource_latest_open_batch')) {
    function eg_bom_outsource_latest_open_batch(PDO $db, int $bom_ing_fid): ?array {
        eg_bom_outsource_ensure_schema($db);
        $st = $db->prepare("SELECT * FROM bom_ing_outsource_batch WHERE bom_ing_fid=? AND status='open' ORDER BY (rework_order_id IS NOT NULL), batch_id DESC LIMIT 1");   // 一般回廠優先對一般批次，重工批次要明確指定 batch_id
        $st->execute([$bom_ing_fid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }
}

if (!function_exists('eg_bom_outsource_record_return')) {
    /**
     * 回廠按鈕呼叫：對「目前這筆製程最新一筆未結清的流水帳」累加回廠數量／報廢數量
     * （案例A：廠商分批補件，按多次累加，直到回廠+報廢=送出才自動結清）。
     * 找不到未結清流水帳時（例如舊資料在這支庫上線前就已經在跑），自動用 bom_ing.sqty 現場補開一筆，
     * 不會因為「補資料」擋住使用者操作。
     */
    function eg_bom_outsource_record_return(PDO $db, int $bom_ing_fid, float $return_qty_delta, float $scrap_qty_delta, $uid, ?string $return_date = null, ?int $batch_id = null, float $withdraw_qty_delta = 0, ?string $note = null, float $short_delta = 0, float $badmat_delta = 0): array {
        eg_bom_outsource_ensure_schema($db);
        // 發單短少併入「取回」、發料不良併入「報廢」，其餘算式不變（子集標記另存 short_qty／badmat_qty）
        $scrap_qty_delta += $badmat_delta;
        $withdraw_qty_delta += $short_delta;
        $batch = null;
        if ($batch_id) {
            // 分批回廠：明確指定是哪一批（同時有好幾批在外時，不能用「最新一批」猜）
            $stB = $db->prepare("SELECT * FROM bom_ing_outsource_batch WHERE batch_id=? AND bom_ing_fid=? AND status='open'");
            $stB->execute([$batch_id, $bom_ing_fid]);
            $batch = $stB->fetch(PDO::FETCH_ASSOC) ?: null;
            if (!$batch) throw new Exception('找不到指定的未結清批次（可能已被他人結清，請重新整理）');
        } else {
            $batch = eg_bom_outsource_latest_open_batch($db, $bom_ing_fid);
        }
        if (!$batch) {
            // 已經有批次、只是全部都結清了（例如管理員剛修正過）→ 不可再憑空補開一批，否則會多出重複的發單與回廠
            $hasAny = $db->prepare("SELECT COUNT(*) FROM bom_ing_outsource_batch WHERE bom_ing_fid=?");
            $hasAny->execute([$bom_ing_fid]);
            if ((int)$hasAny->fetchColumn() > 0) throw new Exception('這一站的發單已全數回廠結清，沒有待回廠的批次（可能已被修正或他人處理），請重新整理頁面');
            $bi = $db->prepare("SELECT sqty, maker_id_no, maker_id, outsource_date FROM bom_ing WHERE bom_ing_fid=?");
            $bi->execute([$bom_ing_fid]);
            $row = $bi->fetch(PDO::FETCH_ASSOC) ?: [];
            $sendDate = !empty($row['outsource_date']) ? substr($row['outsource_date'], 0, 10) : date('Y-m-d');
            $newId = eg_bom_outsource_open_batch($db, $bom_ing_fid, $row['maker_id_no'] ?? null, $row['maker_id'] ?? null,
                                                  (float)($row['sqty'] ?? 0), $sendDate, null, '（既有資料現場補開）', $uid);
            $batch = eg_bom_outsource_latest_open_batch($db, $bom_ing_fid);
        }
        $newReturn = (float)$batch['return_qty'] + $return_qty_delta;
        $newScrap  = (float)$batch['scrap_qty']  + $scrap_qty_delta;
        $newWd     = (float)($batch['withdrawn_qty'] ?? 0) + $withdraw_qty_delta;
        $closed = ($newReturn + $newScrap + $newWd) >= (float)$batch['send_qty'];
        $upd = $db->prepare("UPDATE bom_ing_outsource_batch SET return_qty=?, scrap_qty=?, withdrawn_qty=?, short_qty=short_qty+?, badmat_qty=badmat_qty+?, status=?, updated_at=NOW() WHERE batch_id=?");
        $upd->execute([$newReturn, $newScrap, $newWd, $short_delta, $badmat_delta, $closed ? 'closed' : 'open', $batch['batch_id']]);
        try {
            $rd = ($return_date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $return_date)) ? $return_date : date('Y-m-d');
            $db->prepare("INSERT INTO bom_ing_outsource_return (batch_id, bom_ing_fid, return_qty, scrap_qty, withdraw_qty, short_qty, badmat_qty, return_date, note, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,NOW())")
               ->execute([$batch['batch_id'], $bom_ing_fid, $return_qty_delta, $scrap_qty_delta, $withdraw_qty_delta, $short_delta, $badmat_delta, $rd,
                          ($note !== null && trim($note) !== '') ? mb_substr(trim($note), 0, 200) : null, is_numeric($uid) ? (int)$uid : null]);
        } catch (Exception $e) {}
        // 這一站所有批次都結清才算整站回廠完成（只有一批時等同原本行為）
        $allBatchesClosed = $closed && eg_bom_outsource_all_closed($db, $bom_ing_fid);
        $isReworkBatch = ((int)($batch['rework_order_id'] ?? 0) > 0);   // 重工批次回廠不代表「整站回廠完成」，不可觸發站別狀態變化
        if ($isReworkBatch) $allBatchesClosed = false;
        $fullySent = eg_bom_outsource_fully_sent($db, $bom_ing_fid);
        // 整站回廠完成 = 全部批次結清 且 已全部發出；分批發單還有量沒發出去時不自動轉狀態（要使用者按「發單完成」）
        $allClosed = $allBatchesClosed && $fullySent;
        if ($allClosed) {
            // 結清時鏡射回 bom_ing.return_date，既有甘特圖/KPI 讀 bom_ing 照舊能用
            // 使用者可自選回廠日（業務日期）；沒給就用現在。時分秒取當下，只供同日排序。
            try {
                if ($return_date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $return_date)) {
                    $db->prepare("UPDATE bom_ing SET return_date=IFNULL(return_date,CONCAT(?, ' ', CURTIME())) WHERE bom_ing_fid=?")->execute([$return_date, $bom_ing_fid]);
                } else {
                    $db->prepare("UPDATE bom_ing SET return_date=IFNULL(return_date,NOW()) WHERE bom_ing_fid=?")->execute([$bom_ing_fid]);
                }
            } catch (Exception $e) {}
        }
        return ['batch_id'=>$batch['batch_id'], 'return_qty'=>$newReturn, 'scrap_qty'=>$newScrap, 'withdrawn_qty'=>$newWd,
                'send_qty'=>(float)$batch['send_qty'], 'closed'=>$closed, 'all_closed'=>$allClosed, 'batches_closed'=>$allBatchesClosed, 'fully_sent'=>$fullySent,
                'remaining_good_qty'=>max(0, (float)$batch['send_qty'] - $newScrap - $newReturn - $newWd)];
    }
}

if (!function_exists('eg_bom_outsource_all_closed')) {
    /** 這一站是否所有批次都已結清（至少要有一批）。 */
    function eg_bom_outsource_all_closed(PDO $db, int $bom_ing_fid): bool {
        $st = $db->prepare("SELECT COUNT(*) total, SUM(status='open') opened FROM bom_ing_outsource_batch WHERE bom_ing_fid=? AND rework_order_id IS NULL");
        $st->execute([$bom_ing_fid]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: ['total'=>0,'opened'=>0];
        return (int)$r['total'] > 0 && (int)$r['opened'] === 0;
    }
}

if (!function_exists('eg_bom_outsource_fully_sent')) {
    /** 這一站是否已把 sqty 全部發出去（分批發單時，還有沒發的量就不能算整站回廠完成）。沒有批次視為已全發（舊資料）。 */
    function eg_bom_outsource_fully_sent(PDO $db, int $bom_ing_fid): bool {
        eg_bom_outsource_ensure_schema($db);
        $st = $db->prepare("SELECT (SELECT COALESCE(SUM(send_qty - withdrawn_qty + short_qty),0) FROM bom_ing_outsource_batch WHERE bom_ing_fid=:f AND rework_order_id IS NULL) s, (SELECT sqty FROM bom_ing WHERE bom_ing_fid=:f2) q, (SELECT COUNT(*) FROM bom_ing_outsource_batch WHERE bom_ing_fid=:f3) n");
        $st->execute([':f' => $bom_ing_fid, ':f2' => $bom_ing_fid, ':f3' => $bom_ing_fid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r || (int)$r['n'] === 0) return true;
        return (float)$r['s'] >= (float)$r['q'] - 1e-9;
    }
}

if (!function_exists('eg_bom_outsource_open_batches')) {
    /** 這一站目前所有未結清批次（分批回廠：回廠時要挑是哪一批）。 */
    function eg_bom_outsource_open_batches(PDO $db, int $bom_ing_fid): array {
        eg_bom_outsource_ensure_schema($db);
        $st = $db->prepare("SELECT * FROM bom_ing_outsource_batch WHERE bom_ing_fid=? AND status='open' ORDER BY batch_id");
        $st->execute([$bom_ing_fid]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}

if (!function_exists('eg_bom_outsource_batch_split')) {
    /**
     * 自動拆分：把某一批「還在外面」的數量分一部分給另一家廠商（或同廠商另開一批），
     * 製程列本身不拆（bom_ing 一列不動），之後可以各自回廠、也可以一起送到下一站。
     * 還在外面 = send_qty - return_qty - scrap_qty；來源批次的 send_qty 同步扣掉分出去的量，
     * 兩批合計送出量不變（資料守恆）。沒有任何批次時（舊資料）先用 bom_ing.sqty 補開第一批。
     */
    function eg_bom_outsource_batch_split(PDO $db, int $bom_ing_fid, ?int $from_batch_id, float $qty, ?string $maker_no, ?string $maker_name, ?string $send_date, $uid): array {
        eg_bom_outsource_ensure_schema($db);
        if ($qty <= 0) throw new Exception('分批數量必須大於 0');
        $maker_no = trim((string)$maker_no); $maker_name = trim((string)$maker_name);
        if ($maker_no === '' || $maker_name === '') throw new Exception('請選擇要發給的廠商');
        if ($send_date !== null && $send_date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $send_date)) throw new Exception('發單日格式不正確');
        $db->beginTransaction();
        try {
            $cnt = $db->prepare("SELECT COUNT(*) FROM bom_ing_outsource_batch WHERE bom_ing_fid=? FOR UPDATE");
            $cnt->execute([$bom_ing_fid]);
            if ((int)$cnt->fetchColumn() === 0) {
                $bi = $db->prepare("SELECT sqty, maker_id_no, maker_id, outsource_date FROM bom_ing WHERE bom_ing_fid=? FOR UPDATE");
                $bi->execute([$bom_ing_fid]);
                $row = $bi->fetch(PDO::FETCH_ASSOC);
                if (!$row) throw new Exception('找不到這個製程');
                $sd = !empty($row['outsource_date']) ? substr($row['outsource_date'], 0, 10) : date('Y-m-d');
                eg_bom_outsource_open_batch($db, $bom_ing_fid, $row['maker_id_no'] ?? null, $row['maker_id'] ?? null, (float)$row['sqty'], $sd, null, '（既有資料現場補開）', $uid);
            }
            $q = $db->prepare("SELECT * FROM bom_ing_outsource_batch WHERE bom_ing_fid=? AND status='open' " . ($from_batch_id ? "AND batch_id=?" : "") . " ORDER BY batch_id DESC LIMIT 1 FOR UPDATE");
            $q->execute($from_batch_id ? [$bom_ing_fid, $from_batch_id] : [$bom_ing_fid]);
            $src = $q->fetch(PDO::FETCH_ASSOC);
            if (!$src) throw new Exception('找不到可分批的未結清批次（可能已被他人結清，請重新整理）');
            $outside = (float)$src['send_qty'] - (float)$src['return_qty'] - (float)$src['scrap_qty'] - (float)($src['withdrawn_qty'] ?? 0);
            if ($qty > $outside + 1e-9) throw new Exception('分批數量 ' . $qty . ' 超過這一批還在外面的數量 ' . $outside);
            $newSend = (float)$src['send_qty'] - $qty;
            if ($newSend <= 1e-9 && (float)$src['return_qty'] + (float)$src['scrap_qty'] <= 1e-9) {
                // 整批都分出去、原批次沒有任何回廠紀錄：原批次不留空殼
                $db->prepare("DELETE FROM bom_ing_outsource_batch WHERE batch_id=?")->execute([$src['batch_id']]);
            } else {
                $srcClosed = ((float)$src['return_qty'] + (float)$src['scrap_qty'] + (float)($src['withdrawn_qty'] ?? 0)) >= $newSend - 1e-9;
                $db->prepare("UPDATE bom_ing_outsource_batch SET send_qty=?, status=?, updated_at=NOW() WHERE batch_id=?")
                   ->execute([$newSend, $srcClosed ? 'closed' : 'open', $src['batch_id']]);
            }
            $sd2 = ($send_date !== null && $send_date !== '') ? $send_date : date('Y-m-d');
            $newId = eg_bom_outsource_open_batch($db, $bom_ing_fid, $maker_no, $maker_name, $qty, $sd2, null,
                '分批自批次#' . $src['batch_id'] . '（' . ($src['maker_id'] ?? '') . '）', $uid);
            // 製程列上顯示的廠商要跟實際還在外面的批次一致：取「還在外面數量最多」那一批的廠商（同量取最新一批）
            $ob = $db->prepare("SELECT maker_id_no, maker_id, (send_qty-return_qty-scrap_qty-COALESCE(withdrawn_qty,0)) AS outside FROM bom_ing_outsource_batch WHERE bom_ing_fid=? AND status='open' ORDER BY outside DESC, batch_id DESC LIMIT 1");
            $ob->execute([$bom_ing_fid]);
            if ($top = $ob->fetch(PDO::FETCH_ASSOC)) {
                $db->prepare("UPDATE bom_ing SET maker_id_no=?, maker_id=? WHERE bom_ing_fid=?")->execute([$top['maker_id_no'], $top['maker_id'], $bom_ing_fid]);
            }
            $db->commit();
            return ['new_batch_id'=>$newId, 'from_batch_id'=>(int)$src['batch_id'], 'moved'=>$qty, 'from_remaining_send'=>max(0, $newSend)];
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
}

if (!function_exists('eg_bom_xfer_from_map')) {
    /**
     * 沒有登記廠商（待發包）的關卡，若這一關已有移轉憑單（東西其實已加工完回廠），回傳憑單的「移出廠商」與最早的憑單日期，
     * 讓 BOM總覽直接顯示該廠商、並以憑單日期認定回廠日。回傳 [bom_ing_fid => ['batches'=>[], 'xfer_from'=>廠商名, 'xfer_date'=>Y/m/d]]
     */
    function eg_bom_xfer_from_map(PDO $db, array $fids): array {
        $out = [];
        try {
            $fids = array_values(array_unique(array_filter(array_map('intval', $fids))));
            if (!$fids) return [];
            $in = implode(',', $fids);
            $me = $db->query("SELECT bom_ing_fid, bom, bom_sn FROM bom_ing WHERE bom IN (SELECT bom FROM bom_ing WHERE bom_ing_fid IN ($in)) AND is_consumed=0 AND ((maker_id_no IS NULL OR maker_id_no='') AND (maker_id IS NULL OR maker_id='') OR (processing_state='E' AND NOT EXISTS (SELECT 1 FROM bom_ing_outsource_batch bb WHERE bb.bom_ing_fid=bom_ing.bom_ing_fid)))")->fetchAll(PDO::FETCH_ASSOC);
            if (!$me) return [];
            $boms = array_values(array_unique(array_column($me, 'bom')));
            $qb = implode(',', array_map(fn($b) => $db->quote($b), $boms));
            $alias = [];
            foreach ($db->query("SELECT bom, alias_sn, target_sn FROM bom_sn_alias WHERE bom IN ($qb)")->fetchAll(PDO::FETCH_ASSOC) as $a) $alias[$a['bom']][(int)$a['alias_sn']] = (int)$a['target_sn'];
            $tf = [];
            foreach ($db->query("SELECT t.bom, t.bom_sn, t.maker_from, t.transfer_date, COALESCE(NULLIF(t.transfer_qty,0), t.sqty) AS q, COALESCE(ml.maker_id, t.maker_from) AS nm FROM bom_ing_transfer_log t LEFT JOIN maker_list ml ON ml.maker_id_no=t.maker_from WHERE t.bom IN ($qb) ORDER BY t.transfer_date, t.transfer_id")->fetchAll(PDO::FETCH_ASSOC) as $t) {
                $sn = (int)$t['bom_sn']; $sn = $alias[$t['bom']][$sn] ?? $sn;
                $tf[$t['bom']][$sn][] = $t;
            }
            foreach ($me as $x) {
                $list = $tf[$x['bom']][(int)$x['bom_sn']] ?? [];
                if (!$list) continue;
                $names = [];
                foreach ($list as $t) { $n = trim((string)$t['nm']); if ($n !== '' && !in_array($n, $names, true)) $names[] = $n; }
                if (!$names) continue;
                $qsum = 0.0; foreach ($list as $t) $qsum += (float)$t['q'];
                $d = !empty($list[0]['transfer_date']) ? date('Y/m/d', strtotime($list[0]['transfer_date'])) : '';
                $out[(int)$x['bom_ing_fid']] = ['batches' => [], 'xfer_from' => implode('、', $names), 'xfer_date' => $d, 'xfer_qty' => $qsum];
            }
        } catch (Throwable $e) { return []; }
        return $out;
    }
}

if (!function_exists('eg_bom_outsource_batch_map')) {
    /**
     * BOM總覽分批顯示用：只回傳「需要顯示批次」的製程（多於一批，或單批但已部分回廠／有報廢未結清）；
     * 單批整批送、整批回的製程不回傳，畫面維持跟過去完全一樣（不增加雜訊）。
     * 回傳 [bom_ing_fid => ['send','ret','scrap','outside','batches'=>[…每批含 returns 逐次紀錄…]]]
     */
    function eg_bom_outsource_batch_map(PDO $db, array $fids): array {
        $fids = array_values(array_unique(array_filter(array_map('intval', $fids))));
        if (!$fids) return [];
        // 同一個 BOM 內「製程狀態還是待發包、但已補登了發單批次」的列（例如管理員補登）也要有批次資料，拆批欄才能顯示實際發單量
        try {
            $_in0 = implode(',', $fids);
            $_ex = $db->query("SELECT DISTINCT b.bom_ing_fid FROM bom_ing_outsource_batch b JOIN bom_ing bi ON bi.bom_ing_fid=b.bom_ing_fid WHERE bi.bom IN (SELECT bom FROM bom_ing WHERE bom_ing_fid IN ($_in0))")->fetchAll(PDO::FETCH_COLUMN);
            $fids = array_values(array_unique(array_merge($fids, array_map('intval', $_ex))));
        } catch (Throwable $e) { /* 維持原範圍 */ }
        eg_bom_outsource_ensure_schema($db);
        $in = implode(',', $fids);
        $rows = $db->query("SELECT * FROM bom_ing_outsource_batch WHERE bom_ing_fid IN ($in) ORDER BY bom_ing_fid, batch_id")->fetchAll(PDO::FETCH_ASSOC);
        $by = [];
        foreach ($rows as $r) $by[(int)$r['bom_ing_fid']][] = $r;
        $need = [];
        foreach ($by as $fid => $list) {
            $partial = false;
            foreach ($list as $b) if ((float)($b['withdrawn_qty'] ?? 0) > 0 || (float)($b['short_qty'] ?? 0) > 0 || (float)($b['badmat_qty'] ?? 0) > 0 || ($b['status'] === 'open' && ((float)$b['return_qty'] > 0 || (float)$b['scrap_qty'] > 0))) $partial = true;
            if (count($list) > 1 || $partial) $need[] = $fid;
        }
        $sq = [];
        foreach ($db->query("SELECT bom_ing_fid, sqty FROM bom_ing WHERE bom_ing_fid IN ($in)")->fetchAll(PDO::FETCH_ASSOC) as $x) $sq[(int)$x['bom_ing_fid']] = (float)$x['sqty'];
        // 單批、整批在外、但這批只發了一部分（分批發單的第一批）也要顯示「已發 N／共 M」
        foreach ($by as $fid => $list) {
            if (in_array($fid, $need, true)) continue;
            $sumSend = 0.0; foreach ($list as $b) $sumSend += (float)$b['send_qty'] - (float)($b['withdrawn_qty'] ?? 0) + (float)($b['short_qty'] ?? 0);
            if (isset($sq[$fid]) && $sumSend < $sq[$fid] - 1e-9) $need[] = $fid;
        }
        if (!$need) return eg_bom_xfer_from_map($db, $fids);
        $bids = [];
        foreach ($need as $fid) foreach ($by[$fid] as $b) $bids[] = (int)$b['batch_id'];
        $logs = [];
        $lr = $db->query("SELECT batch_id, return_qty, scrap_qty, withdraw_qty, note, DATE_FORMAT(return_date,'%Y/%m/%d') d FROM bom_ing_outsource_return WHERE batch_id IN (" . implode(',', $bids) . ") ORDER BY return_id");
        foreach ($lr->fetchAll(PDO::FETCH_ASSOC) as $l) $logs[(int)$l['batch_id']][] = ['qty'=>(float)$l['return_qty'], 'scrap'=>(float)$l['scrap_qty'], 'wd'=>(float)$l['withdraw_qty'], 'note'=>(string)($l['note'] ?? ''), 'date'=>$l['d']];
        // 發料不良「尚未判定」的量：這一批的異常單還沒結案＝還沒判定。已結案的不論判報廢（製令剩餘數已由報廢單號扣過，不能重複扣）
        // 或判重工／特採（貨回到流程繼續做，不是損失），都不再當成待判定扣掉。
        $coveredB = [];
        try {
            foreach ($db->query("SELECT DISTINCT src_outsource_batch_id FROM qa_abnormal_order WHERE src_outsource_batch_id IN (" . implode(',', $bids) . ") AND deleted_at IS NULL AND is_closed=1")->fetchAll(PDO::FETCH_COLUMN) as $cb) $coveredB[(int)$cb] = true;
        } catch (Throwable $e) {}
        $rwNo = [];
        try {
            $rids = [];
            foreach ($by as $lst) foreach ($lst as $bb) if ((int)($bb['rework_order_id'] ?? 0) > 0) $rids[(int)$bb['rework_order_id']] = 1;
            if ($rids) foreach ($db->query("SELECT id, abnormal_order_no FROM qa_abnormal_order WHERE id IN (" . implode(',', array_keys($rids)) . ")")->fetchAll(PDO::FETCH_ASSOC) as $q) $rwNo[(int)$q['id']] = (string)$q['abnormal_order_no'];
        } catch (Throwable $e) {}
        $out = [];
        foreach ($need as $fid) {
            $send = $ret = $scrap = $wdTot = $shortTot = $badTot = $badOpen = 0.0; $bl = []; $rwl = [];
            foreach ($by[$fid] as $b) {
                $s = (float)$b['send_qty']; $rq = (float)$b['return_qty']; $sc = (float)$b['scrap_qty']; $wd = (float)($b['withdrawn_qty'] ?? 0);
                $isRw = ((int)($b['rework_order_id'] ?? 0) > 0);   // 重工批次只列在 batches，不計入本站發單／回廠總量（避免數量重複）
                if (!$isRw) {
                $send += $s; $ret += $rq; $scrap += $sc; $wdTot += $wd; $shortTot += (float)($b['short_qty'] ?? 0); $badTot += (float)($b['badmat_qty'] ?? 0); if (empty($coveredB[(int)$b['batch_id']])) $badOpen += (float)($b['badmat_qty'] ?? 0);
                }
                if ($isRw) { $rwl[] = ['id'=>(int)$b['batch_id'], 'order_id'=>(int)$b['rework_order_id'], 'order_no'=>(string)($rwNo[(int)$b['rework_order_id']] ?? ''), 'maker'=>(string)($b['maker_id'] ?? ''), 'send'=>$s, 'ret'=>$rq, 'scrap'=>$sc, 'wd'=>$wd, 'outside'=>max(0, $s - $rq - $sc - $wd), 'status'=>$b['status'], 'send_date'=>!empty($b['send_date']) ? date('Y/m/d', strtotime($b['send_date'])) : '', 'returns'=>$logs[(int)$b['batch_id']] ?? []]; continue; }   // 重工批次另列，不混進 batches（畫面上一堆發單／回廠算式都吃 batches）
                $bl[] = ['id'=>(int)$b['batch_id'], 'no'=>(string)($b['maker_id_no'] ?? ''), 'maker'=>(string)($b['maker_id'] ?? ''),
                         'send'=>$s, 'ret'=>$rq, 'scrap'=>$sc, 'wd'=>$wd, 'outside'=>max(0, $s - $rq - $sc - $wd), 'status'=>$b['status'],
                         'send_date'=>!empty($b['send_date']) ? date('Y/m/d', strtotime($b['send_date'])) : '',
                         'returns'=>$logs[(int)$b['batch_id']] ?? []];
            }
            $total = $sq[$fid] ?? $send;
            $out[$fid] = ['send'=>$send, 'ret'=>$ret, 'scrap'=>$scrap, 'wd'=>$wdTot, 'short'=>$shortTot, 'badmat'=>$badTot, 'badmat_open'=>$badOpen, 'outside'=>max(0, $send - $ret - $scrap - $wdTot), 'total'=>$total, 'unsent'=>max(0, $total - ($send - $wdTot + $shortTot)), 'batches'=>$bl, 'rework_batches'=>$rwl];
        }
        // 與「管理員修正」分支檢視對齊：①同一關(SN，含管理員設定的併入)的多列 bom_ing 是同一關的不同發單列，
        // 關卡總量取該關最大的 sqty，不是各列相加；②批次的「回」若沒登錄回廠，改用分支檢視推出的「從這批移轉出去的憑單數量」。
        // 查不到就維持原算法，不影響其他畫面。
        try {
            if ($out) {
                require_once __DIR__ . '/bom_admin_fix_lib.php';
                $in2 = implode(',', array_map('intval', array_keys($out)));
                $me = [];
                foreach ($db->query("SELECT bom_ing_fid, bom, bom_sn, sqty FROM bom_ing WHERE bom_ing_fid IN ($in2)")->fetchAll(PDO::FETCH_ASSOC) as $x) $me[(int)$x['bom_ing_fid']] = $x;
                $boms = array_values(array_unique(array_map(fn($x) => $x['bom'], $me)));
                // ② 分支檢視的來源推測 → 各批次已移轉數量
                foreach ($boms as $bm) {
                    $hasT = $db->prepare("SELECT COUNT(*) FROM bom_ing_transfer_log WHERE bom=?"); $hasT->execute([$bm]);
                    if (!(int)$hasT->fetchColumn()) continue;
                    // 效能：這個 BOM 的批次全都「已有回廠數且已回完」時，憑單推算（baf_list，每個 BOM 要算很久）不會改變任何數字，
                    // 只需補上 xfer_all=false，直接略過（載入 BOM 總覽原本光這一段就要 0.8 秒以上）
                    $_needInfer = false;
                    foreach ($me as $fid => $x) {
                        if ($x['bom'] !== $bm || !isset($out[$fid])) continue;
                        foreach ($out[$fid]['batches'] as $_b0) { if ($_b0['ret'] <= 1e-9 || $_b0['outside'] > 1e-9) { $_needInfer = true; break 2; } }
                    }
                    if (!$_needInfer) {
                        foreach ($me as $fid => $x) { if ($x['bom'] === $bm && isset($out[$fid])) $out[$fid]['xfer_all'] = false; }
                        continue;
                    }
                    $L = baf_list($db, $bm);
                    $byB = []; $byA = [];
                    foreach (($L['rows'] ?? []) as $r) {
                        if ($r['kind'] !== 'transfer') continue;
                        $fl = $L['flow'][$r['id']] ?? null;
                        if (!$fl) continue;
                        if (!empty($fl['src'])) {
                            $byB[(int)$fl['src']] = ($byB[(int)$fl['src']] ?? 0.0) + (float)$r['qty'];
                            if (!empty($fl['alloc'])) $byA[(int)$fl['src']] = ($byA[(int)$fl['src']] ?? 0.0) + (float)$r['qty']; // 拆給多批的憑單：超過來源批次數量的部分算同一關其他批次的回廠
                        }
                    }
                    foreach ($me as $fid => $x) {
                        if ($x['bom'] !== $bm || !isset($out[$fid])) continue;
                        $o = &$out[$fid]; $sumRet = 0.0; $anyX = false;
                        foreach ($o['batches'] as &$b) {
                            if ($b['ret'] <= 1e-9 && !empty($byB[$b['id']])) {
                                $cap = max(0, $b['send'] - $b['scrap'] - $b['wd']);
                                $b['ret'] = min($cap, $byB[$b['id']]);
                                $b['outside'] = max(0, $b['send'] - $b['ret'] - $b['scrap'] - $b['wd']);
                                if ($b['outside'] <= 1e-9) $b['status'] = 'closed';
                                $b['xfer'] = true; $anyX = true;
                            } elseif ($b['ret'] > 1e-9 && $b['outside'] > 1e-9 && !empty($byB[$b['id']])
                                      && $byB[$b['id']] + $b['ret'] <= max(0, $b['send'] - $b['scrap'] - $b['wd']) + 1e-9) {
                                // 已登錄一部分回廠、剩下的量有移轉憑單證明已從這批移走：憑單數量認定為回廠。
                                // 只在「登錄回廠＋憑單」合計不超過發單數時才加（超過代表憑單與登錄的是同一批貨，不重複算）。
                                $add = min($b['outside'], $byB[$b['id']]);
                                $b['ret'] += $add;
                                $b['outside'] = max(0, $b['send'] - $b['ret'] - $b['scrap'] - $b['wd']);
                                if ($b['outside'] <= 1e-9) $b['status'] = 'closed';
                                $b['xfer'] = true; $anyX = true;
                            }
                            $sumRet += $b['ret'];
                        }
                        unset($b);
                        // 拆分憑單的數量超過來源批次的發單數：多出來的部分是同一關其他還在外面的批次回廠
                        $ov = 0.0;
                        foreach ($o['batches'] as $b0) if (!empty($byA[$b0['id']])) $ov += max(0.0, (float)$byA[$b0['id']] - max(0, $b0['send'] - $b0['scrap'] - $b0['wd']));
                        if ($ov > 1e-9) {
                            foreach ($o['batches'] as &$b1) {
                                if ($ov <= 1e-9) break;
                                if ($b1['outside'] <= 1e-9) continue;
                                $take = min($b1['outside'], $ov);
                                $b1['ret'] += $take; $b1['outside'] -= $take; $ov -= $take; $b1['xfer'] = true; $anyX = true; $sumRet += $take;
                                if ($b1['outside'] <= 1e-9) $b1['status'] = 'closed';
                            }
                            unset($b1);
                        }
                        $o['ret'] = $sumRet; $o['outside'] = max(0, $o['send'] - $sumRet - $o['scrap'] - $o['wd']);
                        // 這一列的貨全部都有移轉憑單證明已移走（回廠數是由憑單推出來的）：前端不再標「加工中」
                        $o['xfer_all'] = !empty($anyX) && $o['send'] > 0 && $o['outside'] <= 1e-9;
                        unset($o);
                    }
                }
                // ① 關卡層級的「未發」：只算上一關已回廠(或已移轉出來)、卻還沒發到本關的數量
                $qb = implode(',', array_map(fn($b) => $db->quote($b), $boms));
                $alias = []; foreach ($boms as $bm) $alias[$bm] = baf_alias_map($db, $bm);
                $eff = fn($bm, $sn) => (isset($alias[$bm][$sn]) && $alias[$bm][$sn] !== $sn) ? $alias[$bm][$sn] : $sn;
                foreach ($me as $_fid => $_x) if (isset($out[$_fid])) { $out[$_fid]['bom'] = $_x['bom']; $out[$_fid]['grp'] = (int)$eff($_x['bom'], (int)$_x['bom_sn']); } // 前端用來找「同一關、同廠商」的發單批次
                $grp = []; // [bom][effSn] => ['fids'=>[], 'total'=>max sqty, 'main'=>fid of max]
                foreach ($db->query("SELECT bom_ing_fid, bom, bom_sn, sqty FROM bom_ing WHERE bom IN ($qb) AND is_consumed=0 AND (processing_state IS NULL OR processing_state<>'skip')")->fetchAll(PDO::FETCH_ASSOC) as $x) {
                    $s = $eff($x['bom'], (int)$x['bom_sn']); $g = &$grp[$x['bom']][$s];
                    $g['fids'][] = (int)$x['bom_ing_fid'];
                    if (!isset($g['total']) || (float)$x['sqty'] > $g['total']) { $g['total'] = (float)$x['sqty']; $g['main'] = (int)$x['bom_ing_fid']; }
                    unset($g);
                }
                $allF = []; foreach ($grp as $bg) foreach ($bg as $g) foreach ($g['fids'] as $f) $allF[] = $f;
                $sent = $ret = [];
                if ($allF) foreach ($db->query("SELECT bom_ing_fid, SUM(send_qty-COALESCE(withdrawn_qty,0)) s, SUM(return_qty) r FROM bom_ing_outsource_batch WHERE bom_ing_fid IN (" . implode(',', $allF) . ") GROUP BY bom_ing_fid")->fetchAll(PDO::FETCH_ASSOC) as $x) { $sent[(int)$x['bom_ing_fid']] = (float)$x['s']; $ret[(int)$x['bom_ing_fid']] = (float)$x['r']; }
                $xf = []; // 該關往外移轉的憑單合計
                foreach ($db->query("SELECT bom, bom_sn, SUM(COALESCE(NULLIF(transfer_qty,0),sqty)) q FROM bom_ing_transfer_log WHERE bom IN ($qb) GROUP BY bom, bom_sn")->fetchAll(PDO::FETCH_ASSOC) as $x) { $s = $eff($x['bom'], (int)$x['bom_sn']); $xf[$x['bom']][$s] = ($xf[$x['bom']][$s] ?? 0.0) + (float)$x['q']; }
                foreach ($me as $fid => $x) {
                    if (!isset($out[$fid])) continue;
                    $bm = $x['bom']; $s = $eff($bm, (int)$x['bom_sn']); $g = $grp[$bm][$s] ?? null;
                    if (!$g) continue;
                    if ($g['main'] !== $fid) { $out[$fid]['unsent'] = 0; $out[$fid]['wd_idle'] = 0; continue; } // 同一關只在主列顯示一次，不重複
                    $gSent = 0.0; foreach ($g['fids'] as $f) $gSent += $sent[$f] ?? 0.0;
                    $prevSn = null;
                    foreach (array_keys($grp[$bm]) as $k) if ($k < $s && ($prevSn === null || $k > $prevSn)) $prevSn = $k;
                    $avail = $g['total'];
                    if ($prevSn !== null) {
                        $pr = 0.0; $has = false;
                        foreach ($grp[$bm][$prevSn]['fids'] as $f) if (isset($ret[$f])) { $has = true; $pr += $ret[$f]; }
                        $pr = max($pr, $xf[$bm][$prevSn] ?? 0.0);
                        if ($has || $pr > 0) $avail = min($avail, $pr);
                    }
                    $out[$fid]['unsent'] = max(0, $avail - $gSent);
                    // 取回的貨視為「取回未加工」，不是「未發」：缺口中屬於取回的那部分（已重新發出的取回量不會再算缺口）
                    $gWd = 0.0; foreach ($g['fids'] as $f) $gWd += (float)($out[$f]['wd'] ?? 0);
                    $out[$fid]['wd_idle'] = min($out[$fid]['unsent'], $gWd);
                    $out[$fid]['total'] = $g['total'];
                }
            }
        } catch (Throwable $e) { /* 查不到就維持原算法 */ }
        foreach (eg_bom_xfer_from_map($db, $fids) as $_k => $_v) if (!isset($out[$_k])) $out[$_k] = $_v;
        return $out;

    }
}

if (!function_exists('eg_bom_outsource_set_scrap')) {
    /**
     * 「更新」按鈕的報廢數量欄位呼叫：直接覆蓋（非累加）目前這筆流水帳的報廢數量，供手動修正用。
     * 用於數量填錯時的訂正，不是回廠流程的正常路徑。
     */
    function eg_bom_outsource_set_scrap(PDO $db, int $bom_ing_fid, float $scrap_qty_abs, $uid): ?array {
        eg_bom_outsource_ensure_schema($db);
        $batch = eg_bom_outsource_latest_open_batch($db, $bom_ing_fid);
        if (!$batch) {
            $st = $db->prepare("SELECT * FROM bom_ing_outsource_batch WHERE bom_ing_fid=? ORDER BY batch_id DESC LIMIT 1");
            $st->execute([$bom_ing_fid]);
            $batch = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if (!$batch) return null;
        $closed = ((float)$batch['return_qty'] + $scrap_qty_abs + (float)($batch['withdrawn_qty'] ?? 0)) >= (float)$batch['send_qty'];
        $db->prepare("UPDATE bom_ing_outsource_batch SET scrap_qty=?, status=?, updated_at=NOW() WHERE batch_id=?")
           ->execute([$scrap_qty_abs, $closed ? 'closed' : 'open', $batch['batch_id']]);
        return ['batch_id'=>$batch['batch_id'], 'scrap_qty'=>$scrap_qty_abs];
    }
}

if (!function_exists('eg_bom_outsource_remaining_good_qty')) {
    /** 這個製程目前累積下來，扣掉報廢後剩餘的良品數量（開單/回廠當下自動算給使用者看）。 */
    function eg_bom_outsource_remaining_good_qty(PDO $db, int $bom_ing_fid): float {
        eg_bom_outsource_ensure_schema($db);
        $st = $db->prepare("SELECT COALESCE(SUM(CASE WHEN rework_order_id IS NULL THEN send_qty ELSE 0 END),0) s, COALESCE(SUM(scrap_qty),0) c FROM bom_ing_outsource_batch WHERE bom_ing_fid=?");
        $st->execute([$bom_ing_fid]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: ['s'=>0,'c'=>0];
        return max(0, (float)$r['s'] - (float)$r['c']);
    }
}

if (!function_exists('eg_oready_or_toggle')) {
    /** 讀一個 BOM_SETTING 群組的開/關型 system_parameters（{"enabled":bool}，預設開啟）。
     *  唯一讀取點——OreadyReply_ForPm_BaseOfTime.php 主頁面與 _ajax.php 後端都呼叫這支，
     *  兩邊各自寫一次解析遲早對不起來（鐵律4）。目前只給 oready_return_qty_settable／
     *  oready_return_qty_adjustable 兩個鍵用，查不到或壞掉一律視為開啟（不影響任何人）。 */
    function eg_oready_or_toggle(PDO $db, string $key): bool {
        try {
            $st = $db->prepare("SELECT param_value FROM system_parameters WHERE param_group='BOM_SETTING' AND param_key=? LIMIT 1");
            $st->execute([$key]);
            $raw = $st->fetchColumn();
            if ($raw === false || $raw === null || $raw === '') return true;
            $j = json_decode((string)$raw, true);
            return is_array($j) ? !empty($j['enabled']) : true;
        } catch (Throwable $e) { return true; }
    }
}

if (!function_exists('eg_bom_outsource_list')) {
    /** 這個製程列的完整流水帳（畫面顯示用：送了幾次、每次多少、回廠/報廢各多少）。 */
    function eg_bom_outsource_list(PDO $db, int $bom_ing_fid): array {
        eg_bom_outsource_ensure_schema($db);
        $st = $db->prepare("SELECT * FROM bom_ing_outsource_batch WHERE bom_ing_fid=? ORDER BY batch_id");
        $st->execute([$bom_ing_fid]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}

/* ─────────────────────────────────────────────────────────────
   2026-10-07 使用者交辦：外包廠商回廠回報的報廢數量要影響 QC 待驗清單的「良品上限/待驗數」
   （與既有 qab_bom_scrap_qty()「確認報廐」是不同層級——那是異常單結案配發報廐單號才算數，
   這裡是回廠當下、尚未經品管判定就先影響顯示，供 QC 提早知道「這批少了幾件不用等了」，
   並標出是哪家廠商回報的，方便品管需要時直接去問原因）。
   比照 qab_bom_scrap_rows()／qab_bom_scrap_qty() 的站別（$uptoBomSn）篩選寫法，唯一實作點。
   ───────────────────────────────────────────────────────────── */
if (!function_exists('eg_bom_outsource_scrap_rows')) {
    /** 多張 BOM 一次查：每一筆外包流水帳（跨所有狀態，open/closed 都算，報廢已經發生不等結清）
     *  的報廐數量＋站別＋廠商，供 eg_bom_outsource_scrap_qty()／_vendors_text() 共用底層資料。 */
    function eg_bom_outsource_scrap_rows(PDO $db, array $bomNos): array {
        eg_bom_outsource_ensure_schema($db);
        $bomNos = array_values(array_unique(array_filter(array_map('trim', $bomNos), function ($v) { return $v !== ''; })));
        if (!$bomNos) return [];
        $in = implode(',', array_fill(0, count($bomNos), '?'));
        $st = $db->prepare("SELECT bi.bom AS bom_no, bi.bom_sn, b.scrap_qty, b.maker_id, b.maker_id_no
                             FROM bom_ing_outsource_batch b
                             JOIN bom_ing bi ON bi.bom_ing_fid = b.bom_ing_fid
                             WHERE bi.bom IN ($in) AND b.scrap_qty > 0
                               AND NOT EXISTS (SELECT 1 FROM qa_abnormal_order qo
                                                WHERE qo.src_outsource_batch_id = b.batch_id AND qo.is_closed = 1
                                                  AND qo.scrap_no IS NOT NULL AND qo.deleted_at IS NULL)");
        $st->execute($bomNos);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string)$r['bom_no']][] = [
                'qty' => (float)$r['scrap_qty'], 'origin_sn' => $r['bom_sn'] !== null ? (int)$r['bom_sn'] : null,
                'maker_id' => (string)($r['maker_id'] ?? ''), 'maker_id_no' => (string)($r['maker_id_no'] ?? ''),
            ];
        }
        return $out;
    }
}

if (!function_exists('eg_bom_outsource_scrap_qty')) {
    /** 單一 BOM（可指定 $uptoBomSn 只算這一站(含)之前）的外包回廠報廢總量；查不到回 0。
     *  站別篩選語意與 qab_bom_scrap_qty() 一致：$uptoBomSn=null 整張BOM、給值只算該站以前。 */
    function eg_bom_outsource_scrap_qty(PDO $db, string $bom, ?int $uptoBomSn = null): float {
        $bom = trim($bom);
        if ($bom === '') return 0.0;
        $rows = eg_bom_outsource_scrap_rows($db, [$bom])[$bom] ?? [];
        $sum = 0.0;
        foreach ($rows as $r) {
            if ($uptoBomSn !== null && $r['origin_sn'] !== null && $r['origin_sn'] > $uptoBomSn) continue;
            $sum += $r['qty'];
        }
        return $sum;
    }
}

if (!function_exists('eg_bom_outsource_withdrawn_qty')) {
    /** 外包「取回不加工」數量（含發單短少＝貨根本沒到廠商手上）：這些量不會回廠，不可列入可檢驗／可允收數量。
     *  站別語意同 eg_bom_outsource_scrap_qty()：$uptoBomSn=null 整張BOM、給值只算該站(含)之前。 */
    function eg_bom_outsource_withdrawn_qty(PDO $db, string $bom, ?int $uptoBomSn = null): float {
        $bom = trim($bom);
        if ($bom === '') return 0.0;
        eg_bom_outsource_ensure_schema($db);
        $sql = "SELECT COALESCE(SUM(b.withdrawn_qty),0) FROM bom_ing_outsource_batch b
                  JOIN bom_ing bi ON bi.bom_ing_fid = b.bom_ing_fid WHERE bi.bom = ?";
        $args = [$bom];
        if ($uptoBomSn !== null) { $sql .= " AND (bi.bom_sn IS NULL OR bi.bom_sn <= ?)"; $args[] = $uptoBomSn; }
        $st = $db->prepare($sql);
        $st->execute($args);
        return (float)$st->fetchColumn();
    }
}

if (!function_exists('eg_bom_outsource_reports')) {
    /** 這一站（bom_ing_fid）廠商回廠回報的所有狀況（逐次回廠紀錄；舊資料沒有逐次紀錄時退回批次合計），
     *  供品管檢驗前一眼看到「廠商說了什麼」：回廠／報廢／發料不良／取回／發單短少與備註。 */
    function eg_bom_outsource_reports(PDO $db, int $fid): array {
        eg_bom_outsource_ensure_schema($db);
        $out = [];
        $st = $db->prepare("SELECT b.batch_id, b.maker_id, b.send_qty, b.send_date, b.note AS batch_note,
                                   r.return_qty, r.scrap_qty, r.withdraw_qty, r.short_qty, r.badmat_qty, r.return_date, r.note
                              FROM bom_ing_outsource_batch b
                              LEFT JOIN bom_ing_outsource_return r ON r.batch_id = b.batch_id
                             WHERE b.bom_ing_fid = ? ORDER BY b.batch_id, r.return_id");
        $st->execute([$fid]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $row = ['maker' => (string)($r['maker_id'] ?? ''), 'send_qty' => (float)$r['send_qty'],
                    'date' => (string)($r['return_date'] ?? $r['send_date'] ?? ''),
                    'return_qty' => (float)($r['return_qty'] ?? 0), 'scrap_qty' => (float)($r['scrap_qty'] ?? 0),
                    'withdraw_qty' => (float)($r['withdraw_qty'] ?? 0), 'short_qty' => (float)($r['short_qty'] ?? 0),
                    'badmat_qty' => (float)($r['badmat_qty'] ?? 0), 'note' => trim((string)($r['note'] ?? ''))];
            if ($row['note'] === '' && $r['return_qty'] === null) $row['note'] = trim((string)($r['batch_note'] ?? ''));
            $out[] = $row;
        }
        return $out;
    }
}

if (!function_exists('eg_bom_outsource_scrap_vendors_text')) {
    /** 人看得懂的一句話，列出是哪幾家廠商回報了多少報廐（QC待驗畫面提示用，方便找人問原因）。
     *  例：「天文 4件、GG廠 2件」；沒有外包報廐時回傳空字串。 */
    function eg_bom_outsource_scrap_vendors_text(PDO $db, string $bom, ?int $uptoBomSn = null): string {
        $bom = trim($bom);
        if ($bom === '') return '';
        $rows = eg_bom_outsource_scrap_rows($db, [$bom])[$bom] ?? [];
        $byVendor = [];
        foreach ($rows as $r) {
            if ($uptoBomSn !== null && $r['origin_sn'] !== null && $r['origin_sn'] > $uptoBomSn) continue;
            $name = $r['maker_id'] !== '' ? $r['maker_id'] : '（未登記廠商）';
            $byVendor[$name] = ($byVendor[$name] ?? 0) + $r['qty'];
        }
        if (!$byVendor) return '';
        $parts = [];
        foreach ($byVendor as $name => $qty) {
            $qtyTxt = (floor($qty) == $qty) ? (string)(int)$qty : (string)$qty;
            $parts[] = $name . ' ' . $qtyTxt . '件';
        }
        return implode('、', $parts);
    }
}

if (!function_exists('eg_bom_outsource_prev_station_qty')) {
    /**
     * 回廠跳窗「本次回廠數量」的智慧預設值（2026-10-07 使用者交辦）：
     *  ①上一關有報工紀錄 → 報工後良品數（SUM(produced_qty) 扣掉 pm_process_daily_ng 的 SUM(ng_qty)）；
     *  ②上一關是QC線上檢驗 → 依報廢/NG數量扣除後的數量（QC_ok_sqty+QC_aod_sqty，允收與特採皆算
     *    「繼續往下走」，QQ異常與ng驗退才扣掉；優先於①，因為線上檢驗通常晚於報工、是較終局的數字）；
     *  ③都沒有 → 退回上一關（或自己，若是第一關）登記的 sqty 當保守預設。
     * 「上一關」依 bom_sn 排序找最接近的前一筆（可能同 bom_sn 有好幾筆分批/分廠商，全部加總）——
     * 寫法與 kpi_scheme_lib.php 既有的「前一站」查詢同一個 idiom（MAX-子查詢，非 bom_sn-1）。
     * 回傳 ['qty'=>float, 'source'=>'qc'|'pm'|'fallback', 'label'=>供畫面顯示的來源說明文字]。
     */
    function eg_bom_outsource_prev_station_qty(PDO $db, string $bom, int $currentBomSn): array {
        $bom = trim($bom);
        if ($bom === '') return ['qty' => 0.0, 'source' => 'fallback', 'label' => '查無資料'];

        $prevSnSt = $db->prepare("SELECT MAX(bom_sn) FROM bom_ing WHERE bom=? AND bom_sn<?");
        $prevSnSt->execute([$bom, $currentBomSn]);
        $prevSn = $prevSnSt->fetchColumn();

        $targetSn = ($prevSn !== null && $prevSn !== false) ? (int)$prevSn : $currentBomSn; // 第一關沒有上一關，退回自己這站

        // ① QC 線上/傳統檢驗（優先）：允收+特採視為繼續往下走，異常+驗退扣掉
        $qcSt = $db->prepare("SELECT COALESCE(SUM(QC_ok_sqty),0)+COALESCE(SUM(QC_aod_sqty),0)
                                      - COALESCE(SUM(QC_QQ_sqty),0) - COALESCE(SUM(QC_ng_sqty),0) AS net,
                                     COUNT(*) AS cnt
                               FROM QC_check qc JOIN bom_ing bi ON bi.bom_ing_fid=qc.bom_ing_fid_ref
                               WHERE bi.bom=? AND bi.bom_sn=?");
        $qcSt->execute([$bom, $targetSn]);
        $qcRow = $qcSt->fetch(PDO::FETCH_ASSOC);
        if ($qcRow && (int)$qcRow['cnt'] > 0) {
            return ['qty' => max(0.0, (float)$qcRow['net']), 'source' => 'qc', 'label' => '依上一關QC檢驗結果帶入（允收+特採−異常−驗退）'];
        }

        // ② 報工紀錄：良品數＝SUM(produced_qty) 扣掉同站 pm_process_daily_ng 的 SUM(ng_qty)
        $pmSt = $db->prepare("SELECT COALESCE(SUM(pdr.produced_qty),0) AS good,
                                      COALESCE((SELECT SUM(ng.ng_qty) FROM pm_process_daily_ng ng
                                                WHERE ng.report_id IN (SELECT report_id FROM pm_process_daily_report WHERE bom_ing_fid IN (
                                                    SELECT bom_ing_fid FROM bom_ing WHERE bom=? AND bom_sn=?))), 0) AS ng,
                                      COUNT(*) AS cnt
                               FROM pm_process_daily_report pdr
                               JOIN bom_ing bi ON bi.bom_ing_fid=pdr.bom_ing_fid
                               WHERE bi.bom=? AND bi.bom_sn=?");
        $pmSt->execute([$bom, $targetSn, $bom, $targetSn]);
        $pmRow = $pmSt->fetch(PDO::FETCH_ASSOC);
        if ($pmRow && (int)$pmRow['cnt'] > 0) {
            $qty = max(0.0, (float)$pmRow['good'] - (float)$pmRow['ng']);
            return ['qty' => $qty, 'source' => 'pm', 'label' => '依上一關報工後良品數帶入'];
        }

        // ③ 都沒有：退回該站登記的 sqty（第一關或上一關還沒有任何紀錄時的保守預設）
        $sqSt = $db->prepare("SELECT COALESCE(SUM(sqty),0) FROM bom_ing WHERE bom=? AND bom_sn=?");
        $sqSt->execute([$bom, $targetSn]);
        $sqty = (float)$sqSt->fetchColumn();
        return ['qty' => $sqty, 'source' => 'fallback', 'label' => ($prevSn !== null && $prevSn !== false) ? '上一關尚無報工/檢驗紀錄，帶入發包量' : '第一關，帶入發包量'];
    }
}

if (!function_exists('eg_bom_outsource_short_stats')) {
    /**
     * 異常統計用：期間內「發單短少」「發料不良」的逐次紀錄彙總（依回廠日）。
     * 發單短少不開異常單，只能由這裡（流水帳逐次紀錄）查回來；發料不良另會開異常單。
     * 回傳 ['short'=>總數, 'badmat'=>總數, 'rows'=>[[bom,process_no,maker,return_date,short_qty,badmat_qty],…]]
     */
    function eg_bom_outsource_short_stats(PDO $db, string $from, string $to): array {
        eg_bom_outsource_ensure_schema($db);
        $st = $db->prepare("SELECT bi.bom, bi.process_no, b.maker_id, DATE_FORMAT(r.return_date,'%Y-%m-%d') AS d, r.short_qty, r.badmat_qty
                              FROM bom_ing_outsource_return r
                              JOIN bom_ing_outsource_batch b ON b.batch_id=r.batch_id
                              LEFT JOIN bom_ing bi ON bi.bom_ing_fid=r.bom_ing_fid
                             WHERE (r.short_qty>0 OR r.badmat_qty>0) AND r.return_date BETWEEN ? AND ?
                             ORDER BY r.return_date, r.return_id");
        $st->execute([$from, $to]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $s = $m = 0.0;
        foreach ($rows as $r) { $s += (float)$r['short_qty']; $m += (float)$r['badmat_qty']; }
        return ['short' => $s, 'badmat' => $m, 'rows' => $rows];
    }
}

/**
 * 每張製令「各道有報工的製程」摘要：[bom => [[sn, process, date, machines, good, ng, finished], ...]]（依 bom_sn 排序）。
 * BOM總覽「報工狀況」欄只顯示最近一筆報工的那道製程；其餘有報工的製程（例如銑床）靠這份補列。
 */
if (!function_exists('eg_bom_report_proc_list')) {
    function eg_bom_report_proc_list(PDO $db, array $boms): array {
        $boms = array_values(array_unique(array_filter(array_map('strval', $boms))));
        if (!$boms) return [];
        $out = [];
        try {
            foreach (array_chunk($boms, 300) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '?'));
                $st = $db->prepare("
                    SELECT bi.bom, bi.bom_ing_fid, bi.bom_sn, pn.ProcessName,
                           MAX(r.report_date) AS last_date,
                           SUM(COALESCE(r.produced_qty,0)) AS good,
                           MAX(r.is_finished = 1) AS finished,
                           GROUP_CONCAT(DISTINCT COALESCE(NULLIF(TRIM(m.field_no),''), m.machine) ORDER BY m.machine_id SEPARATOR '、') AS machines
                    FROM pm_process_daily_report r
                    JOIN bom_ing bi ON bi.bom_ing_fid = r.bom_ing_fid
                    LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
                    LEFT JOIN machine_list m ON m.machine_id = r.machine_id
                    WHERE bi.bom IN ($ph)
                    GROUP BY bi.bom, bi.bom_ing_fid, bi.bom_sn, pn.ProcessName
                    ORDER BY bi.bom, CAST(bi.bom_sn AS UNSIGNED)
                ");
                $st->execute($chunk);
                $fidIdx = [];
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $out[$r['bom']][] = [
                        'sn' => (int)$r['bom_sn'], 'process' => (string)($r['ProcessName'] ?? ''),
                        'date' => (string)$r['last_date'], 'machines' => (string)($r['machines'] ?? ''),
                        'good' => (float)$r['good'], 'ng' => 0.0, 'finished' => !empty($r['finished']),
                        'fid' => (int)$r['bom_ing_fid'],
                    ];
                }
            }
            // NG 數另外加總（避免與 NG 明細 JOIN 讓良品重複計算）
            $fids = [];
            foreach ($out as $lst) foreach ($lst as $x) $fids[] = $x['fid'];
            $ngMap = [];
            foreach (array_chunk($fids, 500) as $c) {
                $in = implode(',', array_map('intval', $c));
                foreach ($db->query("SELECT r.bom_ing_fid, SUM(n.ng_qty) q FROM pm_process_daily_ng n JOIN pm_process_daily_report r ON r.report_id=n.report_id WHERE r.bom_ing_fid IN ($in) GROUP BY r.bom_ing_fid")->fetchAll(PDO::FETCH_ASSOC) as $n) $ngMap[(int)$n['bom_ing_fid']] = (float)$n['q'];
            }
            foreach ($out as &$lst) foreach ($lst as &$x) { $x['ng'] = $ngMap[$x['fid']] ?? 0.0; unset($x['fid']); }
            unset($lst, $x);
        } catch (Throwable $e) { error_log('eg_bom_report_proc_list: ' . $e->getMessage()); return []; }
        return $out;
    }
}

/**
 * 「非廠內廠商的製程卻有廠內報工資料」對照表：[bom_ing_fid => 1]。
 * 製程登記的廠商不是廠內加工廠商（maker_list.internal<>1），但 pm_process_daily_report 有這道製程的報工
 * （例如補加工在廠內機台做）。BOM總覽的製程欄位下方據此提示「有廠內報工資料!!」。
 * 獨立於 ing_active_map 之外（那份 map 三處各建一次容易漏欄位），初載與 AJAX 兩邊都要帶。
 */
if (!function_exists('eg_bom_inhouse_report_map')) {
    function eg_bom_inhouse_report_map(PDO $db, array $fids): array {
        $fids = array_values(array_unique(array_filter(array_map('intval', $fids))));
        if (!$fids) return [];
        $out = [];
        try {
            foreach (array_chunk($fids, 500) as $chunk) {
                $in = implode(',', $chunk);
                $rows = $db->query("
                    SELECT bi.bom_ing_fid
                    FROM bom_ing bi
                    JOIN maker_list ml ON ml.maker_id_no = bi.maker_id_no
                    WHERE bi.bom_ing_fid IN ($in)
                      AND bi.maker_id_no IS NOT NULL AND bi.maker_id_no <> ''
                      AND (ml.internal IS NULL OR ml.internal <> 1)
                      AND EXISTS (SELECT 1 FROM pm_process_daily_report r WHERE r.bom_ing_fid = bi.bom_ing_fid)
                ")->fetchAll(PDO::FETCH_COLUMN);
                foreach ($rows as $f) $out[(int)$f] = 1;
            }
        } catch (Throwable $e) { error_log('eg_bom_inhouse_report_map: ' . $e->getMessage()); }
        return $out;
    }
}

if (!function_exists('eg_bom_pack_closed_map')) {
    /**
     * 包裝已結案數量：[bom_ing_fid => 已結案的包裝數量合計]（來源 qc_packing_inspection，status=closed）。
     * BOM總覽用：包裝製程已有包裝紀錄時，顯示快速移轉，移轉後這些數量認定為已回廠。
     */
    function eg_bom_pack_closed_map(PDO $db, array $fids): array {
        $fids = array_values(array_unique(array_filter(array_map('intval', $fids))));
        if (!$fids) return [];
        $out = [];
        try {
            $in = implode(',', $fids);
            foreach ($db->query("SELECT bom_ing_fid, SUM(order_qty) q FROM qc_packing_inspection WHERE bom_ing_fid IN ($in) AND status='closed' GROUP BY bom_ing_fid")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ((float)$r['q'] > 0) $out[(int)$r['bom_ing_fid']] = (float)$r['q'];
            }
        } catch (Throwable $e) { return []; }
        return $out;
    }
}
