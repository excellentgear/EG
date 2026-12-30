<?php
/**
 * 加工排程「查詢已報工」的合併規則（只負責決定哪些紀錄要併成一列，不寫任何資料）。
 *
 * 有 BOM 的報工：同 BOM＋同製程＋同站序(bom_sn) 併成一列（拆機台／移轉複本會是不同 bom_ing_fid）。
 *   同一個製程在 BOM 裡排了兩次以上＝站序不同＝分開顯示，並標「第 N 次」。
 * 臨時加工（無 BOM）：同製程＋同一個物件併成一列。物件＝備註裡的 BOM 編號；
 *   備註沒寫 BOM 編號就比整段備註（忽略空白、大小寫與尾端的「A面/B面…」）。
 *   同一面已經完工（本站完工／換面）之後又報同一面＝下一次，另起一列。
 */

/** 備註去掉尾端的「A面」這類加工面字樣（顯示與帶入下一筆用） */
function pmg_base_remark($remark)
{
    $s = trim((string)$remark);
    $base = trim((string)preg_replace('/\s*[ABCD]\s*面\s*$/iu', '', $s));
    return $base !== '' ? $base : $s;
}

/** 臨時加工的物件識別字串；空字串＝無法識別（不合併） */
function pmg_temp_object_key($remark)
{
    $s = trim((string)$remark);
    if ($s === '') return '';
    if (preg_match('/B-\d{9,}/i', $s, $m)) return strtoupper($m[0]);
    return strtoupper((string)preg_replace('/\s+/u', '', pmg_base_remark($s)));
}

/**
 * 依「同一面完工後又報同一面＝下一次」把同一物件的紀錄切成多次。
 * @param array $rows 同一物件的紀錄，需含 process_face, is_finished；已依加工時間由舊到新排好
 * @return array 每一次的紀錄陣列
 */
function pmg_split_runs(array $rows)
{
    $runs = [];
    $run = [];
    $done = [];
    foreach ($rows as $r) {
        $face = (string)($r['process_face'] ?? '');
        if (isset($done[$face])) {
            $runs[] = $run;
            $run = [];
            $done = [];
        }
        $run[] = $r;
        if ((int)($r['is_finished'] ?? 0) >= 1) $done[$face] = true;
    }
    if ($run) $runs[] = $run;
    return $runs;
}

/**
 * 全部臨時加工紀錄分好組。回傳 [report_id => ['key','rows'(新到舊),'run_no','run_total']]
 */
function pmg_temp_groups(PDO $pdo)
{
    $sql = "SELECT r.*, u1.user_cname AS setup_user, u2.user_cname AS prod_user,
                   COALESCE(NULLIF(TRIM(m.field_no),''), m.machine) AS machine,
                   pn.ProcessName, pn.process_type_id AS pn_type_id
            FROM pm_process_daily_report r
            LEFT JOIN user u1 ON r.setup_user_id = u1.id
            LEFT JOIN user u2 ON r.production_user_id = u2.id
            LEFT JOIN machine_list m ON r.machine_id = m.machine_id
            LEFT JOIN process_no pn ON r.process_no = pn.ProcessNo
            WHERE r.report_source = 'TEMP'
            ORDER BY COALESCE(r.production_start_time, r.setup_start_time, r.report_date), r.report_id";
    $objects = [];
    foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $obj = pmg_temp_object_key($r['remark']);
        $k = $obj === '' ? 'rid:' . $r['report_id'] : $r['process_no'] . '|' . $obj;
        $objects[$k][] = $r;
    }
    $map = [];
    foreach ($objects as $k => $rows) {
        $runs = pmg_split_runs($rows);
        foreach ($runs as $i => $run) {
            $g = ['key' => 'T|' . $k . '|' . $i, 'rows' => array_reverse($run), 'run_no' => $i + 1, 'run_total' => count($runs)];
            foreach ($run as $r) $map[(int)$r['report_id']] = $g;
        }
    }
    return $map;
}

/**
 * 一個 bom_ing_fid 所屬的合併組。fids 依最後一次報工由新到舊（只含有報工紀錄者）。
 */
function pmg_bom_group(PDO $pdo, $fid)
{
    $fid = (int)$fid;
    $single = ['key' => 'F|' . $fid, 'fids' => [$fid], 'run_no' => 1, 'run_total' => 1];
    $st = $pdo->prepare("SELECT bom, process_no, bom_sn FROM bom_ing WHERE bom_ing_fid = ?");
    $st->execute([$fid]);
    $me = $st->fetch(PDO::FETCH_ASSOC);
    if (!$me || (int)$me['bom_sn'] <= 0 || (string)$me['process_no'] === '') return $single;

    $st = $pdo->prepare("SELECT r.bom_ing_fid FROM bom_ing bi
                         JOIN pm_process_daily_report r ON r.bom_ing_fid = bi.bom_ing_fid
                         WHERE bi.bom = ? AND bi.process_no = ? AND bi.bom_sn = ?
                         GROUP BY r.bom_ing_fid
                         ORDER BY MAX(r.report_date) DESC, MAX(r.report_id) DESC");
    $st->execute([$me['bom'], $me['process_no'], $me['bom_sn']]);
    $fids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    if (!$fids) return $single;

    $st = $pdo->prepare("SELECT DISTINCT bom_sn FROM bom_ing WHERE bom = ? AND process_no = ? AND bom_sn > 0 ORDER BY bom_sn");
    $st->execute([$me['bom'], $me['process_no']]);
    $sns = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    $no = array_search((int)$me['bom_sn'], $sns, true);

    return [
        'key' => 'B|' . $me['bom'] . '|' . $me['process_no'] . '|' . $me['bom_sn'],
        'fids' => $fids,
        'run_no' => $no === false ? 1 : $no + 1,
        'run_total' => max(1, count($sns)),
    ];
}

/**
 * 加工面統計。回傳 [顯示字串, 累計良品數]；沒有任何加工面時顯示字串為 '-'。
 * 「換面」(is_finished=2) 的那一面不重複計入累計，與原本單一工單的算法相同。
 */
function pmg_face_summary(array $rows)
{
    $faces = [];
    $total = 0;
    foreach ($rows as $r) {
        $face = trim((string)($r['process_face'] ?? ''));
        $qty = (float)($r['produced_qty'] ?? 0);
        $total += $qty;
        if ($face === '') continue;
        if (!isset($faces[$face])) $faces[$face] = ['qty' => 0, 'status' => 0];
        $faces[$face]['qty'] += $qty;
        $faces[$face]['status'] = max($faces[$face]['status'], (int)($r['is_finished'] ?? 0));
    }
    if (!$faces) return ['-', $total];
    ksort($faces, SORT_STRING);
    $total = 0;
    $parts = [];
    foreach ($faces as $face => $f) {
        if ($f['status'] != 2) $total += $f['qty'];
        $parts[] = htmlspecialchars($face, ENT_QUOTES, 'UTF-8') . 'x' . $f['qty']
            . ($f['status'] >= 1 ? ' <i class="fa fa-check text-success"></i>' : '');
    }
    return [implode(' ', $parts), $total];
}
