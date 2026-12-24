<?php
/**
 * order_fulfill_inhouse_lib.php — 廠內製程計價（訂單履約與成本頁的「廠內加工(估)」）
 * 建立：2026-12-22（使用者交辦）
 *
 * 廠內製程沒有移轉憑單金額，報工又不確實，所以成本用「估算」並明確標示來源：
 *   優先序 ① 此製程的預設設定（part_id=0；兩者都有時以此製程預設為準，2026-12-24 使用者指定）
 *          ② 此料號＋此製程的個別設定（rule）
 *          ③ 舊價自動代入：同料號、同製程、數量差不多(0.5～2 倍)的外包移轉憑單單價（最近一筆）→ 標「自動(舊價)」
 *   都沒有 → 不估（畫面標「廠內 未計價」，不當 0 元）。
 * 設定模式：fixed 固定單價／hourly 時薪×每顆分鐘／gear 基本價＋係數×齒輪欄位。
 * 資料表 of_inhouse_price 由本檔自動建立（CREATE TABLE IF NOT EXISTS，一律在交易之外呼叫）。
 */
if (!function_exists('ofi_ensure')) {

function ofi_ensure(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS of_inhouse_price (
            id INT AUTO_INCREMENT PRIMARY KEY,
            part_id INT NOT NULL DEFAULT 0 COMMENT '料號主檔 d_setting.d_id；0＝此製程所有料號的預設',
            process_no INT NOT NULL,
            mode VARCHAR(10) NOT NULL DEFAULT 'fixed' COMMENT 'fixed/hourly/gear',
            unit_price DECIMAL(12,4) NULL COMMENT '固定單價 元/顆',
            hourly_rate DECIMAL(12,2) NULL COMMENT '時薪 元/小時',
            minutes_per_pc DECIMAL(10,4) NULL COMMENT '每顆加工分鐘',
            gear_field VARCHAR(20) NULL COMMENT 'module/teeth/face_width/workpiece_length',
            gear_base DECIMAL(12,4) NULL, gear_coef DECIMAL(12,6) NULL,
            note VARCHAR(200) NULL,
            updated_by INT NULL, updated_at DATETIME NULL,
            UNIQUE KEY uk_part_proc (part_id, process_no)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $c = $db->query("SHOW COLUMNS FROM of_inhouse_price LIKE 'tags_json'")->fetch();
        if (!$c) $db->exec("ALTER TABLE of_inhouse_price ADD COLUMN tags_json TEXT NULL COMMENT 'mode=tags：[{key,k}] 多個標籤各自倍數，單價＝基本價＋Σ(倍數×標籤數量×尺寸合計)，此料號沒有的標籤略過'");
    } catch (Throwable $e) { error_log('ofi_ensure: ' . $e->getMessage()); }
}

/** 全部設定：'part_id|process_no' => row */
function ofi_rules(PDO $db): array
{
    ofi_ensure($db);
    $out = [];
    try {
        foreach ($db->query("SELECT * FROM of_inhouse_price")->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['part_id'] . '|' . (int)$r['process_no']] = $r;
    } catch (Throwable $e) {}
    return $out;
}

function ofi_gear_fields(): array
{
    return ['module' => '模數', 'teeth' => '齒數', 'face_width' => '齒寬', 'workpiece_length' => '工件長度'];
}

/** 料號的齒輪欄位值（取第一筆齒輪資料）；查不到回空陣列 */
function ofi_gear_values(PDO $db, int $partId): array
{
    static $cache = [];
    if ($partId <= 0) return [];
    if (isset($cache[$partId])) return $cache[$partId];
    $v = [];
    try {
        $st = $db->prepare("SELECT Module, Teeth, Face_Width, Workpiece_Length FROM d_setting_gear WHERE d_setting_id = ? ORDER BY gear_id LIMIT 1");
        $st->execute([$partId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if ($r) {
            $num = function ($x) { $x = preg_replace('/[^0-9.]/', '', (string)$x); return $x === '' ? null : (float)$x; };
            $v = ['module' => $num($r['Module']), 'teeth' => $num($r['Teeth']), 'face_width' => $num($r['Face_Width']), 'workpiece_length' => $num($r['Workpiece_Length'])];
        }
    } catch (Throwable $e) {}
    return $cache[$partId] = $v;
}

/** 依設定算單價（元/顆），算不出回 null */
function ofi_unit_from_rule(PDO $db, array $rule, int $partId): ?float
{
    $mode = $rule['mode'] ?? 'fixed';
    if ($mode === 'fixed') return ($rule['unit_price'] !== null && (float)$rule['unit_price'] >= 0) ? (float)$rule['unit_price'] : null;
    if ($mode === 'hourly') {
        if ($rule['hourly_rate'] === null || $rule['minutes_per_pc'] === null) return null;
        return round((float)$rule['hourly_rate'] * (float)$rule['minutes_per_pc'] / 60, 4);
    }
    if ($mode === 'tag') {
        $v = ofi_tag_value($db, $partId, (string)$rule['gear_field']);
        return ($v === null || $rule['gear_coef'] === null) ? null : round((float)$rule['gear_coef'] * $v['sum'], 4);
    }
    if ($mode === 'tags') {
        $list = json_decode((string)($rule['tags_json'] ?? ''), true); if (!is_array($list)) return null;
        $sum = 0.0; $found = false;
        foreach ($list as $e) { $v = ofi_tag_value($db, $partId, (string)($e['key'] ?? '')); if ($v === null) continue; $found = true; $sum += (float)($e['k'] ?? 0) * $v['sum']; }
        return $found ? round((float)($rule['gear_base'] ?? 0) + $sum, 4) : null;
    }
    if ($mode === 'mult') return null;      // 依同張 BOM 內某製程大類的單價算，要有 BOM 才算得出（見 order_fulfill_lib 的後處理）
    if ($mode === 'gear') {
        $g = ofi_gear_values($db, $partId);
        $val = $g[$rule['gear_field']] ?? null;
        if ($val === null) return null;
        return round((float)$rule['gear_base'] + (float)$rule['gear_coef'] * $val, 4);
    }
    return null;
}

/** 舊價：'product_id|process_no' => [ [date, unit, qty, bom, maker], … ]（外包、有金額、近 3 年，新→舊） */
function ofi_old_prices(PDO $db): array
{
    $out = []; $seen = [];
    try {
        $st = $db->query("SELECT t.product_id, bi.process_no, t.transfer_date, t.bom, ml.maker_id AS mname,
                COALESCE(t.process_amount, IF(t.modified_unit_price>0,t.modified_unit_price,t.price) * COALESCE(NULLIF(t.paid_qty,0),NULLIF(t.transfer_qty,0),0)) AS amt,
                COALESCE(NULLIF(t.paid_qty,0), NULLIF(t.transfer_qty,0), 0) AS q
            FROM bom_ing_transfer_log t
            JOIN bom_ing bi ON bi.bom = t.bom AND bi.bom_sn = t.bom_sn
            LEFT JOIN maker_list ml ON ml.maker_id_no = t.maker_from
            WHERE t.transfer_date >= DATE_SUB(CURDATE(), INTERVAL 3 YEAR)
              AND (ml.internal IS NULL OR ml.internal = 0)
            ORDER BY t.transfer_date DESC");
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $q = (int)$r['q']; $a = (float)$r['amt'];
            if ($q <= 0 || $a <= 0) continue;
            $k = trim((string)$r['product_id']) . '|' . (int)$r['process_no'];
            $dup = $r['bom'] . '|' . $r['transfer_date'] . '|' . $q . '|' . round($a / $q, 2);
            if (isset($seen[$k][$dup]) || count($out[$k] ?? []) >= 8) continue;
            $seen[$k][$dup] = 1;
            $out[$k][] = ['date' => $r['transfer_date'], 'unit' => round($a / $q, 2), 'qty' => $q, 'bom' => $r['bom'], 'maker' => (string)$r['mname']];
        }
    } catch (Throwable $e) { error_log('ofi_old_prices: ' . $e->getMessage()); }
    return $out;
}

/** 「不顯示於前端」的標籤候選：L<label_id>＝標籤本身（值即尺寸），S<sub_id>＝該標籤底下的子標籤（數量＋尺寸） */
function ofi_tag_options(PDO $db): array
{
    $out = [];
    try {
        foreach ($db->query("SELECT label_id, label_name, input_type FROM dict_label WHERE is_hidden_frontend = 1 AND is_active = 1 ORDER BY sort_order, label_id")->fetchAll(PDO::FETCH_ASSOC) as $l) {
            if ($l['input_type'] !== 'none') $out[] = ['key' => 'L' . $l['label_id'], 'name' => $l['label_name']];   // 沒有輸入值的標籤只當容器，只列它的子標籤
            $st = $db->prepare("SELECT sub_id, sub_name FROM dict_label_sub WHERE label_id = ? AND is_active = 1 ORDER BY sort_order, sub_id"); $st->execute([$l['label_id']]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) $out[] = ['key' => 'S' . $s['sub_id'], 'name' => $l['label_name'] . '／' . $s['sub_name']];
        }
    } catch (Throwable $e) {}
    return $out;
}

/**
 * 此料號某標籤的「數量 × 尺寸」合計。每一筆標籤資料＝(數量，預設 1) × (尺寸，預設 1)；尺寸取數字（M6→6、⌀8→8，分數 1/4 → 0.25）。
 * 例：標籤 2-M6、4-M8 → 2×6 + 4×8 = 44。沒有這個標籤回 null。
 * @return array|null ['sum'=>float,'items'=>[['qty','size']]]
 */
function ofi_tag_value(PDO $db, int $partId, string $key): ?array
{
    if ($partId <= 0 || !preg_match('/^([LS])(\d+)$/', $key, $m)) return null;
    $id = (int)$m[2];
    try {
        if ($m[1] === 'L') $st = $db->prepare("SELECT input_value AS iv, value_min AS vmin, qty FROM item_label_map WHERE d_id = ? AND label_id = ?");
        else $st = $db->prepare("SELECT sm.input_value AS iv, sm.value_min AS vmin, sm.qty FROM item_sub_label_map sm JOIN item_label_map m ON m.map_id = sm.parent_map_id WHERE m.d_id = ? AND sm.sub_id = ?");
        $st->execute([$partId, $id]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return null; }
    if (!$rows) return null;
    $sum = 0.0; $items = [];
    foreach ($rows as $r) {
        $qty = ($r['qty'] !== null && (float)$r['qty'] > 0) ? (float)$r['qty'] : 1.0;
        $size = null;
        if ($r['vmin'] !== null && (float)$r['vmin'] > 0) $size = (float)$r['vmin'];
        elseif ($r['iv'] !== null && $r['iv'] !== '') {
            $iv = (string)$r['iv'];
            if (preg_match('~(\d+)\s*/\s*(\d+)~', $iv, $f) && (float)$f[2] > 0) $size = (float)$f[1] / (float)$f[2];
            elseif (preg_match('~\d+(?:\.\d+)?~', $iv, $f)) $size = (float)$f[0];
        }
        $sz = ($size !== null && $size > 0) ? $size : 1.0;
        $sum += $qty * $sz; $items[] = ['qty' => $qty, 'size' => $size];
    }
    return ['sum' => $sum, 'items' => $items];
}

/** 倍數設定的暫定結果（unit 尚未知，由呼叫端依同張 BOM 的參照製程大類單價 × k 補上） */
function ofi_mult_result(array $rule, string $note): array
{
    return ['unit' => null, 'src' => 'mult', 'note' => $note, 'mult' => ['type' => (int)$rule['gear_field'], 'k' => (float)$rule['gear_coef']]];
}

/** 製程大類清單（設定畫面下拉用） */
function ofi_process_types(PDO $db): array
{
    try { return $db->query("SELECT process_type_id AS id, process_type AS name FROM process_type WHERE is_active = 1 OR is_active IS NULL ORDER BY sort_order, process_type_id")->fetchAll(PDO::FETCH_ASSOC); }
    catch (Throwable $e) { return []; }
}

/**
 * 單一廠內製程估價
 * @return array|null ['unit','src'(rule|old|default),'note']
 */
function ofi_estimate(PDO $db, array $rules, array $old, int $partId, string $part, int $pno, int $qty): ?array
{
    if (isset($rules['0|' . $pno]) && ($rules['0|' . $pno]['mode'] ?? '') === 'mult') return ofi_mult_result($rules['0|' . $pno], '此製程預設設定');
    if (isset($rules['0|' . $pno])) {
        $u = ofi_unit_from_rule($db, $rules['0|' . $pno], $partId);
        if ($u !== null) return ['unit' => round($u, 2), 'src' => 'default', 'note' => '此製程預設設定'];
    }
    if ($partId > 0 && isset($rules[$partId . '|' . $pno]) && ($rules[$partId . '|' . $pno]['mode'] ?? '') === 'mult') return ofi_mult_result($rules[$partId . '|' . $pno], '此料號設定');
    if ($partId > 0 && isset($rules[$partId . '|' . $pno])) {
        $u = ofi_unit_from_rule($db, $rules[$partId . '|' . $pno], $partId);
        if ($u !== null) return ['unit' => round($u, 2), 'src' => 'rule', 'note' => '此料號設定'];
    }
    if ($qty > 0 && !empty($old[$part . '|' . $pno])) {
        foreach ($old[$part . '|' . $pno] as $o) {
            if ($o['qty'] >= $qty * 0.5 && $o['qty'] <= $qty * 2) {
                return ['unit' => $o['unit'], 'src' => 'old', 'note' => '舊價：' . $o['bom'] . '　' . $o['date'] . '　數量 ' . $o['qty'] . '　' . $o['maker']];
            }
        }
    }
    return null;
}

/**
 * 此料號、此製程大類的報工資料＋去極值統計（給設定畫面判斷單價是否合理）
 * 件/小時＝報工數量 ÷ 加工時數；極值用 IQR(1.5 倍)剔除，剩下的資料才算合計件/小時。
 */
function ofi_reports(PDO $db, int $partId, string $part, int $pno): array
{
    $rows = [];
    try {
        $st = $db->prepare("SELECT r.report_id, r.report_date, r.produced_qty, r.production_start_time AS ps, r.production_end_time AS pe,
                r.setup_start_time AS ss, r.setup_end_time AS se, b.bom, pn.ProcessName AS pname
            FROM pm_process_daily_report r
            JOIN bom_ing bi ON bi.bom_ing_fid = r.bom_ing_fid
            JOIN bom b ON b.bom = bi.bom
            JOIN process_no pn ON pn.ProcessNo = bi.process_no
            WHERE (b.d_id = ? OR (? > 0 AND b.d_setting_id = ?))
              AND pn.process_type_id = (SELECT process_type_id FROM process_no WHERE ProcessNo = ?)
              AND r.produced_qty > 0 AND r.production_end_time > r.production_start_time
            ORDER BY r.report_date DESC, r.report_id DESC LIMIT 200");
        $st->execute([$part, $partId, $partId, $pno]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $hrs = (strtotime($r['pe']) - strtotime($r['ps'])) / 3600;
            if ($hrs <= 0) continue;
            $setup = ($r['ss'] && $r['se'] && $r['se'] > $r['ss']) ? round((strtotime($r['se']) - strtotime($r['ss'])) / 3600, 2) : 0;
            $rows[] = ['date' => $r['report_date'], 'bom' => $r['bom'], 'process' => $r['pname'], 'qty' => (int)$r['produced_qty'],
                       'hours' => round($hrs, 2), 'setup' => $setup, 'pph' => round($r['produced_qty'] / $hrs, 2), 'out' => false];
        }
    } catch (Throwable $e) { error_log('ofi_reports: ' . $e->getMessage()); }
    $vals = array_column($rows, 'pph'); sort($vals);
    $stat = ['n' => count($rows), 'used' => 0, 'pph' => null, 'lo' => null, 'hi' => null];
    if (count($vals) >= 4) {
        $q = function ($p) use ($vals) { $i = ($p) * (count($vals) - 1); $f = (int)floor($i); $c = (int)ceil($i); return $vals[$f] + ($vals[$c] - $vals[$f]) * ($i - $f); };
        $q1 = $q(0.25); $q3 = $q(0.75); $iqr = $q3 - $q1;
        $stat['lo'] = round($q1 - 1.5 * $iqr, 2); $stat['hi'] = round($q3 + 1.5 * $iqr, 2);
    }
    $tq = 0; $th = 0; $used = 0;
    foreach ($rows as &$r) {
        if ($stat['lo'] !== null && ($r['pph'] < $stat['lo'] || $r['pph'] > $stat['hi'])) { $r['out'] = true; continue; }
        $tq += $r['qty']; $th += $r['hours']; $used++;
    }
    unset($r);
    $stat['used'] = $used; $stat['pph'] = $th > 0 ? round($tq / $th, 2) : null;
    return ['rows' => $rows, 'stat' => $stat];
}

}
