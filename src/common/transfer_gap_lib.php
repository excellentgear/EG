<?php
/**
 * 移轉憑單（J- 單號）斷號偵測與刪除（2026-12-08 使用者交辦）
 *
 * 規則：ERP 匯入檔裡同一天（單號日期相同）的 J- 單號，若前後兩張都存在、中間的號碼卻不在檔案內，
 * 認定中間那幾張已在 ERP 被刪除；系統裡若還有這幾張，經使用者確認後刪除，並把整列內容留存在
 * bom_ing_transfer_log_deleted（誰、何時、哪個匯入檔、原始整列 JSON）。
 * 單號格式：J-＋民國年月日 7 碼＋流水 3 碼（例 J-1150801005）。只比對同一天的號碼，不跨日。
 * 已進對帳底稿／傳票／發票的憑單一律不刪（列在「未刪除」）。
 */
if (!function_exists('transferGapEnsure')) {
    function transferGapEnsure(PDO $db) {
        $db->exec("CREATE TABLE IF NOT EXISTS bom_ing_transfer_log_deleted (
            del_id INT AUTO_INCREMENT PRIMARY KEY,
            transfer_id INT NULL, transfer_no VARCHAR(40) NOT NULL,
            row_json MEDIUMTEXT NOT NULL,
            reason VARCHAR(255) NULL, import_file VARCHAR(255) NULL,
            deleted_by VARCHAR(40) NULL, deleted_at DATETIME NOT NULL,
            KEY idx_no (transfer_no)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
}
if (!function_exists('transferGapFind')) {
    /** @return array ['del'=>[可刪的資料列...], 'skip'=>[[row,..,'why'=>原因]...]] */
    function transferGapFind(PDO $db, array $fileNos) {
        $byDay = [];
        foreach ($fileNos as $no) {
            if (preg_match('/^J-(\d{7})(\d{3})$/i', trim((string)$no), $m)) $byDay[$m[1]][(int)$m[2]] = true;
        }
        $missing = [];
        foreach ($byDay as $day => $seqs) {
            $s = array_keys($seqs); sort($s);
            for ($i = 1; $i < count($s); $i++) {
                for ($q = $s[$i - 1] + 1; $q < $s[$i]; $q++) $missing[] = 'J-' . $day . sprintf('%03d', $q);
            }
        }
        $out = ['del' => [], 'skip' => []];
        if (!$missing) return $out;
        $rows = [];
        foreach (array_chunk($missing, 500) as $ch) {
            $st = $db->prepare("SELECT * FROM bom_ing_transfer_log WHERE transfer_no IN (" . implode(',', array_fill(0, count($ch), '?')) . ") ORDER BY transfer_no, transfer_id");
            $st->execute($ch);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[] = $r;
        }
        if (!$rows) return $out;
        require_once __DIR__ . '/acc_import_guard_lib.php';
        $ids = array_map(function ($r) { return (int)$r['transfer_id']; }, $rows);
        $locked = acc_import_locked_ids($db, 'TLOG', $ids);
        $inSheet = [];
        try {
            $st = $db->query("SELECT DISTINCT src_id FROM acc_recon_line WHERE src_type='TLOG' AND src_id IN (" . implode(',', $ids) . ")");
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $i) $inSheet[(int)$i] = true;
        } catch (Throwable $e) {}
        foreach ($rows as $r) {
            $id = (int)$r['transfer_id'];
            if (isset($locked[$id])) { $r['why'] = $locked[$id]; $out['skip'][] = $r; }
            elseif (isset($inSheet[$id])) { $r['why'] = '已列入對帳底稿'; $out['skip'][] = $r; }
            else $out['del'][] = $r;
        }
        return $out;
    }
}
if (!function_exists('transferGapApply')) {
    /** 須在呼叫端的 transaction 內執行。回傳實際刪除筆數。 */
    function transferGapApply(PDO $db, array $delRows, $by, $importFile) {
        $ins = $db->prepare("INSERT INTO bom_ing_transfer_log_deleted (transfer_id, transfer_no, row_json, reason, import_file, deleted_by, deleted_at) VALUES (?,?,?,?,?,?,NOW())");
        $del = $db->prepare("DELETE FROM bom_ing_transfer_log WHERE transfer_id = ?");
        $n = 0;
        foreach ($delRows as $r) {
            unset($r['why']);
            $ins->execute([(int)$r['transfer_id'], $r['transfer_no'], json_encode($r, JSON_UNESCAPED_UNICODE),
                '匯入檔前後單號存在、中間單號不在檔案內，認定 ERP 已刪除（使用者確認）', (string)$importFile, (string)$by]);
            $del->execute([(int)$r['transfer_id']]);
            $n += $del->rowCount();
        }
        return $n;
    }
}
if (!function_exists('transferGapConfirmPage')) {
    /** 輸出斷號確認頁（呼叫端接著 exit） */
    function transferGapConfirmPage(array $gap, $tok, $importName) {
        $e = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
        echo '<!DOCTYPE html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>移轉單斷號確認</title>'
           . '<style>body{font-family:"Microsoft JhengHei",sans-serif;background:#faf3e6;color:#4a3320;margin:0;padding:20px}.box{max-width:960px;margin:0 auto;background:#fff;border:2px solid #f0a24b;border-radius:8px;padding:18px 22px}'
           . 'h2{margin:0 0 8px;color:#b85c10}table{border-collapse:collapse;width:100%;font-size:13px;margin:10px 0}th,td{border:1px solid #e3c9a3;padding:4px 8px;text-align:left}th{background:#f7e0bd}'
           . 'button{font-size:14px;padding:8px 16px;border-radius:5px;border:1px solid #c0782d;cursor:pointer;margin-right:8px}.go{background:#dd5138;color:#fff;border-color:#dd5138}.ok{background:#f7e0bd}</style></head><body><div class="box">'
           . '<h2>偵測到移轉單斷號，請確認</h2><p>匯入檔「' . $e($importName) . '」內，同一天的 J- 單號前後兩張都存在，但中間的單號不在檔案內，'
           . '代表這些單據可能已在 ERP 被刪除。系統裡仍存在以下 <b>' . count($gap['del']) . '</b> 張，確認後會<b>刪除</b>並保留刪除資訊（誰、何時、原始整列內容）。</p>';
        if ($gap['del']) {
            echo '<table><tr><th>單號</th><th>製令</th><th>製程序號</th><th>移出單位</th><th>移入單位</th><th>數量</th><th>日期</th><th>單價</th></tr>';
            foreach ($gap['del'] as $r) echo '<tr><td>' . $e($r['transfer_no']) . '</td><td>' . $e($r['bom']) . '</td><td>' . $e($r['bom_sn']) . '</td><td>' . $e($r['maker_from']) . '</td><td>' . $e($r['maker_to']) . '</td><td>' . $e($r['transfer_qty']) . '</td><td>' . $e(substr((string)$r['transfer_date'], 0, 10)) . '</td><td>' . $e($r['price']) . '</td></tr>';
            echo '</table>';
        }
        if ($gap['skip']) {
            echo '<p style="color:#b85c10"><b>以下 ' . count($gap['skip']) . ' 張已進入會計流程，無法刪除（不會動）：</b></p><table><tr><th>單號</th><th>製令</th><th>原因</th></tr>';
            foreach ($gap['skip'] as $r) echo '<tr><td>' . $e($r['transfer_no']) . '</td><td>' . $e($r['bom']) . '</td><td>' . $e($r['why']) . '</td></tr>';
            echo '</table>';
        }
        echo '<form method="post" action="_upload_For_List.php?but=transfer_log_raw"><input type="hidden" name="gap_token" value="' . $e($tok) . '">'
           . ($gap['del'] ? '<button class="go" name="gap_decision" value="delete">確認刪除上列單據並匯入</button>' : '')
           . '<button class="ok" name="gap_decision" value="skip">不刪除，只匯入</button>'
           . '<button type="button" class="ok" onclick="location.href=\'Upload_List.php\'">取消（不匯入）</button></form></div></body></html>';
    }
}
