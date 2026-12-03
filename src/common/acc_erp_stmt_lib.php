<?php
/**
 * ERP 客戶對帳單匯入 — 唯一實作。
 *
 * 目的：網頁上的出貨單可能跟 ERP 實際轉出的有誤差，以 ERP 為準，
 *       用「出貨單號 + 料號 + 數量」對應後更新網頁出貨明細的單價（數量不同時另列、預設不勾）。
 *
 * ERP 對帳單格式（兩種版型相同、只差品名規格欄是否含規格）：
 *   第 1~9 列為表頭（第 9 列：日期｜單號｜品名規格｜數量｜單位｜單價｜金額…），
 *   單號只出現在每張出貨單的第一列，後面各列要沿用上一個單號；日期為民國 yyy/mm/dd。
 *   「品名規格」開頭即為料號（有規格版＝料號+規格連在一起，因此一律用「開頭比對」）。
 */
require_once __DIR__ . '/acc_lib.php';
require_once __DIR__ . '/acc_voucher_lib.php';

function acc_erp_num($v): float
{
    if (is_numeric($v)) return (float)$v;
    return (float)str_replace([',', ' '], '', (string)$v);
}

/** 民國 yyy/mm/dd → Y-m-d；失敗回 '' */
function acc_erp_date($v): string
{
    $s = trim((string)$v);
    if (!preg_match('~^(\d{2,3})/(\d{1,2})/(\d{1,2})$~', $s, $m)) return '';
    $y = (int)$m[1] + 1911;
    return checkdate((int)$m[2], (int)$m[3], $y) ? sprintf('%04d-%02d-%02d', $y, $m[2], $m[3]) : '';
}

/**
 * 解析 ERP 對帳單檔（xls/xlsx）。
 * @return array ['customer_id','customer_name','range','lines'=>[{row,date,no,spec,qty,unit,price,amount}],'total_declared','sheet']
 */
function acc_erp_stmt_parse(string $path): array
{
    require_once __DIR__ . '/../../vendor/autoload.php';
    $ss = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
    $res = ['customer_id' => '', 'customer_name' => '', 'range' => '', 'lines' => [], 'total_declared' => null, 'sheet' => ''];

    foreach ($ss->getWorksheetIterator() as $ws) {
        $rows = $ws->toArray(null, true, false, false);
        $hdr = -1;
        foreach ($rows as $i => $r) {
            if (trim((string)($r[0] ?? '')) === '日期' && trim((string)($r[1] ?? '')) === '單號'
                && mb_strpos((string)($r[2] ?? ''), '品名') !== false) { $hdr = $i; break; }
        }
        if ($hdr < 0) continue;
        $res['sheet'] = $ws->getTitle();
        for ($i = 0; $i < $hdr; $i++) {
            $r = $rows[$i];
            // 應收版檔頭是「客戶編號：」，應付（廠商）版是「廠商編號：」
            if (in_array(trim((string)($r[0] ?? '')), ['客戶編號：', '廠商編號：'], true)) {
                $res['customer_id'] = trim((string)($r[1] ?? ''));
                $res['customer_name'] = trim((string)($r[2] ?? ''));
            }
            if (mb_strpos((string)($r[0] ?? ''), '日期區間') === 0) $res['range'] = trim((string)$r[0]);
        }
        $cur = ''; $curDate = '';
        for ($i = $hdr + 1; $i < count($rows); $i++) {
            $r = $rows[$i];
            $c0 = trim((string)($r[0] ?? ''));
            // 結尾列：應收版「累計預收／本期應收合計」，應付版「累計預付／本期應付合計」
            $tailRe = '/本期應(收|付)合計/u';
            if (mb_strpos($c0, '累計預收') === 0 || mb_strpos($c0, '累計預付') === 0 || preg_match($tailRe, (string)($r[4] ?? ''))
                || preg_match($tailRe, (string)($r[3] ?? '')) || preg_match($tailRe, (string)($r[2] ?? ''))) {
                foreach ([6, 4] as $k) if (isset($r[$k]) && is_numeric(str_replace(',', '', (string)$r[$k]))) { $res['total_declared'] = acc_erp_num($r[$k]); break; }
                break;
            }
            $date = acc_erp_date($c0);
            $spec = trim((string)($r[2] ?? ''));
            // 日期與單號都只出現在每張出貨單的第一列，後續明細列兩欄都是空白 → 沿用上一列
            if ($date !== '') $curDate = $date; else $date = $curDate;
            if ($date === '' || $spec === '') continue;
            $no = trim((string)($r[1] ?? ''));
            if ($no !== '') $cur = $no;
            if ($cur === '') continue;
            $res['lines'][] = [
                'row' => $i + 1, 'date' => $date, 'no' => $cur, 'spec' => $spec,
                'qty' => acc_erp_num($r[3] ?? 0), 'unit' => trim((string)($r[4] ?? '')),
                'price' => acc_erp_num($r[5] ?? 0), 'amount' => acc_erp_num($r[6] ?? 0),
            ];
        }
        break;   // 只取第一個符合版型的工作表（「工作表1 (2)」是另一種重排，不重複算）
    }
    return $res;
}

/** 建立匯入紀錄表（DDL 一律在交易外呼叫） */
function acc_erp_stmt_ensure(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $db->exec("CREATE TABLE IF NOT EXISTS acc_erp_stmt_log (
        log_id INT AUTO_INCREMENT PRIMARY KEY,
        batch_token VARCHAR(40) NOT NULL,
        file_name VARCHAR(200) NULL,
        is_id INT NOT NULL,
        is_number VARCHAR(30) NULL,
        part_no VARCHAR(80) NULL,
        old_qty DECIMAL(14,4) NULL, new_qty DECIMAL(14,4) NULL,
        old_price DECIMAL(14,4) NULL, new_price DECIMAL(14,4) NULL,
        applied_by VARCHAR(30) NULL,
        applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_is (is_id), KEY idx_batch (batch_token)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='ERP對帳單匯入更新紀錄'");
}

/**
 * 單價是否視為相同：ERP 對帳單的單價只顯示到小數 1 位（173.25 印成 173.3），金額才是 ERP 真正的計算結果。
 * 所以單價完全相同、或「網頁 數量×單價」與 ERP 金額在四捨五入的誤差內，都算相同——否則會把網頁上較精確的單價改成被四捨五入的值，
 * 反而讓合計與 ERP 對不起來（實例：VE001A 86 筆差 8 元）。
 */
function acc_erp_price_same(float $sitePrice, float $siteQty, array $e): bool
{
    if (abs($sitePrice - (float)$e['price']) <= 0.00005) return true;
    $amt = (float)($e['amount'] ?? 0);
    if (abs($amt) < 0.005) return false;
    return abs(abs($siteQty) * $sitePrice - abs($amt)) <= 0.5 + 1e-6;
}

/**
 * 對應網頁出貨單。
 * @return array ['entries'=>[...], 'summary'=>[...]]
 *   entry.status: same(一致) / price(單價不同) / qty(數量不同) / erp_only(網頁查無) / site_only(ERP 沒有) / locked(已鎖定，不可改)
 */
function acc_erp_stmt_match(PDO $db, array $lines): array
{
    // ERP 有些明細（如「退修重交」）單價欄仍印原價、但金額欄是 0＝實際不收費。以金額為準，視為單價 0，
    // 否則比對判成「一致」，網頁卻按原價計入，對帳作業會比 ERP 多出 數量×單價。
    foreach ($lines as &$ln) {
        if ((float)$ln['price'] > 0 && (float)$ln['qty'] != 0 && abs((float)$ln['amount']) < 0.005) $ln['price'] = 0.0;
    }
    unset($ln);
    $nos = array_values(array_unique(array_map(fn($l) => $l['no'], array_filter($lines, fn($l) => !preg_match('/^(J-?\d|II\d)/i', (string)$l['no'])))));
    $site = [];
    if ($nos) {
        for ($o = 0; $o < count($nos); $o += 500) {
            $part = array_slice($nos, $o, 500);
            $ph = implode(',', array_fill(0, count($part), '?'));
            $st = $db->prepare("SELECT IS_id, IS_number, Product_id, Specification, Qty, Unit_price, Client_name,
                                       DATE_FORMAT(Order_date,'%Y-%m-%d') AS d, bind_locked
                                FROM is_list WHERE IS_number IN ($ph) ORDER BY IS_id");
            $st->execute($part);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $site[$r['IS_number']][] = $r;
        }
    }
    // 退貨單：ERP 對帳單裡數量／金額為負、或單號是 IR 開頭的明細。網頁退貨單每天由 ERP 同步，
    // 所以只「比對」不更新（entry.kind='return'，沒有 is_id，更新動作碰不到）。
    // 每一「列」各自判定（不可整張單號一起判）：同一張出貨單可夾一列「3%折扣」這類人工加項（金額為負），
    // 它不是退貨，更不能把同單號的出貨明細一起拖成退貨。折扣／折讓列＝'adj'（ERP 對帳單人工加上，網頁沒有這種出貨明細）。
    $kindOf = function (array $l): string {
        if (preg_match('/折扣|折讓/u', (string)$l['spec']) && !preg_match('/^IR/i', (string)$l['no'])) return 'adj';
        // 單號開頭決定帳的種類：IS／IR＝應收，J（製程移轉憑單）／II（採購進貨單）＝應付
        if (preg_match('/^J-?\d/i', (string)$l['no'])) return 'tlog';
        if (preg_match('/^II\d/i', (string)$l['no'])) return 'purc';
        return ($l['qty'] < 0 || $l['amount'] < 0 || preg_match('/^IR/i', (string)$l['no'])) ? 'return' : 'ship';
    };
    $retNos = [];
    foreach ($lines as $l) if ($kindOf($l) === 'return') $retNos[$l['no']] = 1;
    $retNos = array_keys($retNos);
    $siteRet = [];
    for ($o = 0; $o < count($retNos); $o += 500) {
        $part = array_slice($retNos, $o, 500);
        $ph = implode(',', array_fill(0, count($part), '?'));
        $st = $db->prepare("SELECT it.IR_id, it.IR_no, it.d_id, it.Qty, it.Unit_price, it.Client_name,
                                   DATE_FORMAT(it.IR_date,'%Y-%m-%d') AS d
                            FROM ir_track it LEFT JOIN ir_return_type rt ON rt.type_id = it.return_type_id
                            WHERE it.IR_no IN ($ph) AND COALESCE(rt.is_note,0) = 0 ORDER BY it.IR_id");
        $st->execute($part);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $siteRet[$r['IR_no']][] = ['IS_id' => null, 'IR_id' => (int)$r['IR_id'], 'Product_id' => $r['d_id'],
                'Qty' => -(float)$r['Qty'], 'Unit_price' => $r['Unit_price'], 'Client_name' => $r['Client_name'],
                'd' => $r['d'], 'bind_locked' => 0, '_ret' => 1];
        }
    }
    // 應付：J＝製程移轉憑單（bom_ing_transfer_log）、II＝採購進貨單（purchase_receipt.erp_rcpt_no）。
    $tlNos = []; $puNos = [];
    foreach ($lines as $l) { $k0 = $kindOf($l); if ($k0 === 'tlog') $tlNos[$l['no']] = 1; elseif ($k0 === 'purc') $puNos[strtoupper($l['no'])] = 1; }
    $siteTl = []; $sitePu = [];
    foreach (array_chunk(array_keys($tlNos), 500) as $part) {
        $ph = implode(',', array_fill(0, count($part), '?'));
        $st = $db->prepare("SELECT transfer_id, transfer_no, product_id, transfer_qty, COALESCE(NULLIF(modified_unit_price,0), price) AS up, maker_from,
                                   DATE_FORMAT(transfer_date,'%Y-%m-%d') AS d
                            FROM bom_ing_transfer_log WHERE transfer_no IN ($ph) ORDER BY transfer_id");
        $st->execute($part);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
            $siteTl[$r['transfer_no']][] = ['IS_id' => null, 'TL_id' => (int)$r['transfer_id'], 'Product_id' => $r['product_id'],
                'Qty' => (float)$r['transfer_qty'], 'Unit_price' => $r['up'], 'Client_name' => $r['maker_from'], 'd' => $r['d'], 'bind_locked' => 0, '_tl' => 1];
    }
    foreach (array_chunk(array_keys($puNos), 500) as $part) {
        $ph = implode(',', array_fill(0, count($part), '?'));
        $st = $db->prepare("SELECT rc.rcpt_id, rc.req_id, rc.pr_item_id, rc.erp_rcpt_no, rc.qty, pi.item_name, pi.spec_text, pi.unit_price,
                                   r.vendor_name, DATE_FORMAT(rc.rcpt_date,'%Y-%m-%d') AS d
                            FROM purchase_receipt rc JOIN purchase_request_item pi ON pi.pr_item_id=rc.pr_item_id
                            JOIN purchase_request r ON r.req_id=rc.req_id AND r.is_active=1
                            WHERE UPPER(rc.erp_rcpt_no) IN ($ph) ORDER BY rc.rcpt_id");
        $st->execute($part);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
            $sitePu[strtoupper($r['erp_rcpt_no'])][] = ['IS_id' => null, 'PU_id' => (int)$r['rcpt_id'], 'PU_req' => (int)$r['req_id'], 'PU_item' => (int)$r['pr_item_id'],
                'Product_id' => $r['item_name'], 'Qty' => (float)$r['qty'], 'Unit_price' => $r['unit_price'],
                'Client_name' => $r['vendor_name'], 'd' => $r['d'], 'bind_locked' => 0, '_pu' => 1];
    }
    $invMap = acc_invoiced_src_map($db);
    $vMap = function_exists('acc_voucher_src_map') ? acc_voucher_src_map($db) : [];

    $group = [];
    $entries = []; $sum = ['same' => 0, 'price' => 0, 'qty' => 0, 'erp_only' => 0, 'site_only' => 0, 'locked' => 0, 'adj' => 0];
    $adjLines = [];
    foreach ($lines as $l) {
        $k = $kindOf($l);
        if ($k === 'adj') $adjLines[] = $l; else $group[$l['no'] . '|' . $k][] = $l;
    }
    foreach ($adjLines as $l) {
        $entries[] = ['no' => $l['no'], 'status' => 'adj', 'erp_row' => $l['row'], 'erp_date' => $l['date'], 'erp_spec' => $l['spec'],
            'erp_qty' => $l['qty'], 'erp_price' => $l['price'], 'erp_amount' => $l['amount'], 'kind' => 'adj', 'ir_id' => null,
            'is_id' => null, 'site_part' => '', 'site_client' => '', 'site_date' => '', 'site_qty' => null, 'site_price' => null, 'lock' => ''];
        $sum['adj']++;
    }

    $startsWith = function (string $spec, string $part): bool {
        return $part !== '' && stripos($spec, $part) === 0;
    };
    $lockOf = function (array $row) use ($invMap, $vMap, $db): string {
        if (!empty($row['_tl'])) {
            $vk = 'TLOG-' . (int)$row['TL_id'];
            if (isset($vMap[$vk])) return '已有傳票 ' . ($vMap[$vk]['voucher_no'] ?: '(未填號)');
            return acc_sheet_locked_src($db, 'TLOG', (int)$row['TL_id']) ? '所屬對帳單已確認鎖帳' : '';
        }
        if (!empty($row['_pu'])) {
            $vk = 'PURC-' . (int)$row['PU_req'];
            if (isset($vMap[$vk])) return '已有傳票 ' . ($vMap[$vk]['voucher_no'] ?: '(未填號)');
            require_once __DIR__ . '/purchase_lib.php';
            return purchase_acc_locked($db, (int)$row['PU_req']) ? '所屬對帳單已確認鎖帳' : '';
        }
        $k = 'IS-' . (int)$row['IS_id'];
        if (isset($vMap[$k])) return '已有傳票 ' . ($vMap[$k]['voucher_no'] ?: '(未填號)');
        // 只要掛在有效發票上（草稿也算）就鎖定價格／數量，避免與發票金額對不起來
        if (isset($invMap[$k]))
            return '已開發票' . (!empty($invMap[$k]['invoice_no']) ? ' ' . $invMap[$k]['invoice_no'] : '（草稿／已轉出）');
        if (!empty($row['bind_locked'])) return '已鎖定';
        return '';
    };

    foreach ($group as $gk => $erpLines) {
        [$no, $gKind] = explode('|', $gk, 2);
        $isRet = ($gKind === 'return');
        $srows = $isRet ? ($siteRet[$no] ?? [])
               : ($gKind === 'tlog' ? ($siteTl[$no] ?? [])
               : ($gKind === 'purc' ? ($sitePu[strtoupper($no)] ?? []) : ($site[$no] ?? [])));
        $usedS = []; $usedE = [];
        // 每一條 ERP 明細可對應的網頁列（依料號開頭）
        $cand = [];
        foreach ($erpLines as $ei => $e) {
            foreach ($srows as $si => $s)
                if ($startsWith($e['spec'], trim((string)$s['Product_id']))
                    // 採購進貨單的品名是自由文字，ERP 品名不一定以它開頭：數量相同也視為可對應
                    || ($gKind === 'purc' && abs((float)$s['Qty'] - abs($e['qty'])) < 0.0001)) $cand[$ei][] = $si;
        }
        $emit = function (string $status, int $ei, ?int $si, string $lock = '') use (&$entries, &$sum, $erpLines, $srows, $no, $isRet, $gKind) {
            $e = $ei >= 0 ? $erpLines[$ei] : null;
            $s = $si !== null ? $srows[$si] : null;
            $entries[] = [
                'no' => $no, 'status' => $status,
                'erp_row' => $e['row'] ?? null, 'erp_date' => $e['date'] ?? '', 'erp_spec' => $e['spec'] ?? '',
                'erp_qty' => $e['qty'] ?? null, 'erp_price' => $e['price'] ?? null, 'erp_amount' => $e['amount'] ?? null,
                'kind' => $gKind, 'ir_id' => ($s && $isRet) ? (int)$s['IR_id'] : null,
                'tl_id' => ($s && $gKind === 'tlog') ? (int)$s['TL_id'] : null,
                'rcpt_id' => ($s && $gKind === 'purc') ? (int)$s['PU_id'] : null, 'req_id' => ($s && $gKind === 'purc') ? (int)$s['PU_req'] : null,
                'pr_item_id' => ($s && $gKind === 'purc') ? (int)$s['PU_item'] : null,
                'is_id' => ($s && $gKind === 'ship') ? (int)$s['IS_id'] : null, 'site_part' => $s['Product_id'] ?? '',
                'site_client' => $s['Client_name'] ?? '', 'site_date' => $s['d'] ?? '',
                'site_qty' => $s ? (float)$s['Qty'] : null, 'site_price' => $s ? (float)$s['Unit_price'] : null,
                'lock' => $lock,
            ];
            $sum[$lock !== '' ? 'locked' : $status]++;
        };
        $pass = function (bool $needQty, bool $needPrice, string $label) use (&$usedS, &$usedE, $cand, $erpLines, $srows, $lockOf, $emit) {
            foreach ($erpLines as $ei => $e) {
                if (isset($usedE[$ei])) continue;
                foreach ($cand[$ei] ?? [] as $si) {
                    if (isset($usedS[$si])) continue;
                    $s = $srows[$si];
                    if ($needQty && abs(abs((float)$s['Qty']) - abs($e['qty'])) > 0.0001) continue;
                    if ($needPrice && !acc_erp_price_same((float)$s['Unit_price'], (float)$s['Qty'], $e)) continue;
                    $usedS[$si] = 1; $usedE[$ei] = 1;
                    $differ = (abs(abs((float)$s['Qty']) - abs($e['qty'])) > 0.0001) ? 'qty'
                            : ((!acc_erp_price_same((float)$s['Unit_price'], (float)$s['Qty'], $e)) ? 'price' : 'same');
                    $lock = ($differ === 'same' || !empty($s['_ret'])) ? '' : $lockOf($s);
                    $emit($differ, $ei, $si, $lock);
                    break;
                }
            }
        };
        $pass(true, true, 'exact');      // 料號＋數量＋單價都相同
        $pass(true, false, 'price');     // 料號＋數量相同、單價不同 → 更新單價
        $pass(false, false, 'qty');      // 只有料號對得上 → 數量（與單價）不同
        foreach ($erpLines as $ei => $e) if (!isset($usedE[$ei])) $emit('erp_only', $ei, null);
        foreach ($srows as $si => $s) if (!isset($usedS[$si])) $emit('site_only', -1, $si);
    }
    return ['entries' => $entries, 'summary' => $sum, 'is_numbers' => count($nos)];
}

/**
 * 套用更新。$items＝[{is_id, token_idx}]；新值一律取自伺服器暫存的比對結果，不信前端傳來的數字。
 * 舊值已被別人改過、已被鎖定一律略過並回報。
 */
function acc_erp_stmt_apply(PDO $db, array $stash, array $isIds, string $userName): array
{
    acc_erp_stmt_ensure($db);                       // DDL 在交易外
    $want = array_flip(array_map('intval', $isIds));
    $invMap = acc_invoiced_src_map($db);
    $vMap = function_exists('acc_voucher_src_map') ? acc_voucher_src_map($db) : [];
    $done = []; $skip = []; $sync = [];
    try {
        $db->beginTransaction();
        $sel = $db->prepare("SELECT IS_id, IS_number, Product_id, Qty, Unit_price, bind_locked FROM is_list WHERE IS_id=? FOR UPDATE");
        $upd = $db->prepare("UPDATE is_list SET Qty=?, Unit_price=? WHERE IS_id=?");
        $log = $db->prepare("INSERT INTO acc_erp_stmt_log (batch_token,file_name,is_id,is_number,part_no,old_qty,new_qty,old_price,new_price,applied_by)
                             VALUES (?,?,?,?,?,?,?,?,?,?)");
        $seen = [];
        foreach ($stash['entries'] as $e) {
            if (!in_array($e['status'], ['price', 'qty'], true) || empty($e['is_id'])) continue;
            $id = (int)$e['is_id'];
            if (!isset($want[$id]) || isset($seen[$id])) continue;
            $seen[$id] = 1;
            $label = $e['no'] . ' ' . $e['site_part'];
            if (isset($vMap['IS-' . $id]))   { $skip[] = $label . '：已有傳票，不可修改'; continue; }
            if (acc_sheet_locked_src($db, 'IS', $id)) { $skip[] = $label . '：所屬對帳單已確認鎖帳，不可修改'; continue; }
            $inv = $invMap['IS-' . $id] ?? null;
            if ($inv) { $skip[] = $label . '：已開在發票上（草稿也算），不可修改'; continue; }
            $sel->execute([$id]);
            $cur = $sel->fetch(PDO::FETCH_ASSOC);
            if (!$cur) { $skip[] = $label . '：出貨明細已不存在'; continue; }
            // bind_locked 是「綁定鎖」，只改單價不碰綁定，所以單價差異可更新；數量不同可能牽動分配，鎖定時仍略過
            if (!empty($cur['bind_locked']) && $e['status'] !== 'price') { $skip[] = $label . '：已鎖定'; continue; }
            if (abs((float)$cur['Qty'] - (float)$e['site_qty']) > 0.0001
                || abs((float)$cur['Unit_price'] - (float)$e['site_price']) > 0.00005) {
                $skip[] = $label . '：網頁資料在比對後已被修改，請重新匯入比對'; continue;
            }
            $newQty = (float)$e['erp_qty']; $newPrice = (float)$e['erp_price'];
            $upd->execute([$newQty, $newPrice, $id]);
            // 在出貨單備註註記自動更正了什麼（舊值->新值）
            $chg = [];
            if (abs((float)$cur['Qty'] - $newQty) > 0.0001) $chg[] = '數量' . (float)$cur['Qty'] . '->' . $newQty;
            if (abs((float)$cur['Unit_price'] - $newPrice) > 0.00005) $chg[] = '單價' . (float)$cur['Unit_price'] . '->' . $newPrice;
            if ($chg) acc_erp_stmt_note($db, $id, '匯入ERP自動更正 ' . implode('、', $chg));
            $log->execute([$stash['token'], $stash['file_name'], $id, $cur['IS_number'], $cur['Product_id'],
                           $cur['Qty'], $newQty, $cur['Unit_price'], $newPrice, $userName]);
            if ($inv) {   // 發票草稿：同步明細與發票金額
                $newAmt = round($newQty * $newPrice, 2);
                $db->prepare("UPDATE acc_invoice_item SET qty=?, unit_price=?, amount=? WHERE invoice_id=? AND src_type='IS' AND src_id=?")
                   ->execute([$newQty, $newPrice, $newAmt, $inv['invoice_id'], $id]);
                $sync[(int)$inv['invoice_id']] = 1;
            }
            $done[] = $label;
        }
        foreach (array_keys($sync) as $iid) {
            acc_inv_recalc($db, $iid);   // 含客戶折扣列重算
        }
        $db->commit();
    } catch (Throwable $ex) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '更新失敗：' . $ex->getMessage()];
    }
    return ['success' => true, 'updated' => count($done), 'skipped' => $skip,
            'message' => '已更新 ' . count($done) . ' 筆' . ($skip ? '，略過 ' . count($skip) . ' 筆' : '')];
}

/**
 * 套用退貨單更新（ir_track）。網頁退貨單 Qty／Unit_price 一律存正數（金額＝-數量×單價由各處自行取負），
 * ERP 對帳單的退貨列是「數量負、單價正」，相乘＝負金額，所以寫入時取絕對值。
 * 新值取自伺服器暫存；已有傳票／已開發票／所屬對帳單鎖帳／資料已被改過的一律略過。
 */
function acc_erp_stmt_apply_returns(PDO $db, array $stash, array $irIds, string $userName): array
{
    $want = array_flip(array_map('intval', $irIds));
    $invMap = acc_invoiced_src_map($db);
    $vMap = function_exists('acc_voucher_src_map') ? acc_voucher_src_map($db) : [];
    $done = []; $skip = [];
    try {
        $db->beginTransaction();
        $sel = $db->prepare("SELECT IR_id, IR_no, d_id, Qty, Unit_price FROM ir_track WHERE IR_id=? FOR UPDATE");
        $upd = $db->prepare("UPDATE ir_track SET Qty=?, Unit_price=?, Modified_By=?, Modified_At=NOW() WHERE IR_id=?");
        $seen = [];
        foreach ($stash['entries'] as $e) {
            if (($e['kind'] ?? '') !== 'return' || !in_array($e['status'], ['price', 'qty'], true) || empty($e['ir_id'])) continue;
            $id = (int)$e['ir_id'];
            if (!isset($want[$id]) || isset($seen[$id])) continue;
            $seen[$id] = 1;
            $label = $e['no'] . ' ' . $e['site_part'];
            if (isset($vMap['IR-' . $id])) { $skip[] = $label . '：已有傳票，不可修改'; continue; }
            if (acc_sheet_locked_src($db, 'IR', $id)) { $skip[] = $label . '：所屬對帳單已確認鎖帳，不可修改'; continue; }
            if (isset($invMap['IR-' . $id])) { $skip[] = $label . '：發票已轉出／開立，不可修改'; continue; }
            $sel->execute([$id]);
            $cur = $sel->fetch(PDO::FETCH_ASSOC);
            if (!$cur) { $skip[] = $label . '：退貨明細已不存在'; continue; }
            if (abs(abs((float)$cur['Qty']) - abs((float)$e['site_qty'])) > 0.0001
                || abs((float)$cur['Unit_price'] - (float)$e['site_price']) > 0.00005) {
                $skip[] = $label . '：網頁資料在比對後已被修改，請重新匯入比對'; continue;
            }
            $newQty = abs((float)$e['erp_qty']); $newPrice = abs((float)$e['erp_price']);
            $upd->execute([$newQty, $newPrice, $userName, $id]);
            $done[] = $label;
        }
        $db->commit();
    } catch (Throwable $ex) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '更新失敗：' . $ex->getMessage()];
    }
    return ['success' => true, 'updated' => count($done), 'skipped' => $skip,
            'message' => '已更新 ' . count($done) . ' 筆退貨' . ($skip ? '，略過 ' . count($skip) . ' 筆' : '')];
}

/**
 * 帶到對帳作業的「對方紙本合計」：ERP 檔的本期應收合計，扣掉「人工加項」（如 3%折扣）。
 * 這些列網頁沒有對應的出貨明細（折扣在開發票時才依客戶設定自動建立），不扣掉的話
 * 對帳作業永遠差這一筆而無法確認鎖帳。$keepAdj＝使用者取消排除、要保留在合計內的 ERP 列號。
 */
function acc_erp_stmt_their_total(array $stash, array $keepAdj = []): ?float
{
    if (($stash['their_total'] ?? null) === null) return null;
    $t = (float)$stash['their_total'];
    foreach ($stash['entries'] as $e)
        if (($e['kind'] ?? '') === 'adj' && !in_array((int)$e['erp_row'], $keepAdj, true)) $t -= (float)$e['erp_amount'];
    return round($t, 2);
}

/**
 * 把匯入的 ERP 對帳單帶到「對帳作業」：由對應到的出貨明細推出 客戶＋帳款月份（取筆數最多者，
 * 帳款月份走與對帳作業完全相同的 acc_bm_for／billing_month_override），對方紙本合計＝ERP 檔的本期應收合計。
 */
function acc_erp_stmt_recon_target(PDO $db, array $stash, array $keepAdj = [], string $side = 'ar'): array
{
    if ($side === 'ap') return acc_erp_stmt_recon_target_ap($db, $stash);
    $ids = [];
    foreach ($stash['entries'] as $e) if (($e['kind'] ?? 'ship') === 'ship') if (!empty($e['is_id'])) $ids[(int)$e['is_id']] = 1;
    if (!$ids) return ['success' => false, 'message' => '這份 ERP 對帳單沒有對應到任何網頁出貨明細，無法帶到對帳作業'];
    $ids = array_keys($ids);
    $global = acc_global_cutoff($db);
    $cust = acc_customer_by_name($db);
    $cnt = []; $names = [];
    for ($o = 0; $o < count($ids); $o += 500) {
        $part = array_slice($ids, $o, 500);
        $ph = implode(',', array_fill(0, count($part), '?'));
        $st = $db->prepare("SELECT Client_name, Order_date, billing_month_override FROM is_list WHERE IS_id IN ($ph)");
        $st->execute($part);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $n = trim((string)$r['Client_name']);
            if ($n === '') continue;
            $bm = trim((string)$r['billing_month_override']);
            if (!preg_match('/^\d{4}-\d{2}$/', $bm)) $bm = acc_bm_for($db, (string)$r['Order_date'], $cust[$n] ?? null, $global);
            $names[$n] = ($names[$n] ?? 0) + 1;
            $cnt[$bm] = ($cnt[$bm] ?? 0) + 1;
        }
    }
    if (!$names || !$cnt) return ['success' => false, 'message' => '查不到客戶或帳款月份'];
    arsort($names); arsort($cnt);
    // 對帳單涵蓋的日期範圍（含退貨列）：對帳作業要用這個範圍帶入，否則落在帳款月截止日之後的明細會少帶
    $dMin = ''; $dMax = '';
    foreach ($stash['entries'] as $e) {
        $d = (string)($e['erp_date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) continue;
        if ($dMin === '' || $d < $dMin) $dMin = $d;
        if ($dMax === '' || $d > $dMax) $dMax = $d;
    }
    $party = (string)array_key_first($names); $bm = (string)array_key_first($cnt);
    $their = acc_erp_stmt_their_total($stash, $keepAdj);
    // 同一份檔同時有應收與應付時，檔頭的合計是兩邊混在一起的，改以應收這側的明細自己加總
    if (acc_erp_stmt_ap_resolve($db, $stash)) {
        $sum = 0.0;
        foreach ($stash['entries'] as $e) if (in_array($e['kind'] ?? 'ship', ['ship', 'return'], true)) $sum += (float)($e['erp_amount'] ?? 0);
        $their = round($sum, 2);
    }
    return ['success' => true, 'token' => (string)($stash['token'] ?? ''), 'side' => 'ar', 'party_id' => $party, 'bm' => $bm,
            'their_total' => $their, 'date_from' => $dMin, 'date_to' => $dMax,
            'multi_month' => count($cnt) > 1, 'multi_party' => count($names) > 1];
}

/**
 * 應付明細（J 移轉憑單／II 進貨單）對回網頁資料。ERP 有、網頁當時查無但已由匯入自動補登的，
 * 依單號（＋數量、單價）回頭找。回傳 entries 索引 => ['kind','tl_id'|'req_id'+'rcpt_id','ok'＝網頁現值與 ERP 完全一致]。
 * 一律以資料庫「現在」的值對 ERP 值判定（不信前端、不信比對當時的狀態）。
 */
function acc_erp_stmt_ap_resolve(PDO $db, array $stash): array
{
    $out = [];
    $near = fn($a, $b) => abs((float)$a - (float)$b) < 0.0001;
    $tlById = $db->prepare("SELECT transfer_id, transfer_no, transfer_qty, COALESCE(NULLIF(modified_unit_price,0), price) AS up, maker_from,
                                   COALESCE(NULLIF(bill_ym,''), DATE_FORMAT(transfer_date,'%Y%m')) AS ym
                            FROM bom_ing_transfer_log WHERE transfer_id=?");
    $tlByNo = $db->prepare("SELECT transfer_id FROM bom_ing_transfer_log WHERE transfer_no=? LIMIT 1");
    $puById = $db->prepare("SELECT rc.rcpt_id, rc.req_id, rc.pr_item_id, rc.qty, pi.unit_price, r.vendor_id
                            FROM purchase_receipt rc JOIN purchase_request_item pi ON pi.pr_item_id=rc.pr_item_id
                            JOIN purchase_request r ON r.req_id=rc.req_id AND r.is_active=1 WHERE rc.rcpt_id=?");
    $puByNo = $db->prepare("SELECT rc.rcpt_id FROM purchase_receipt rc JOIN purchase_request_item pi ON pi.pr_item_id=rc.pr_item_id
                            WHERE UPPER(rc.erp_rcpt_no)=? AND ABS(rc.qty-?)<0.0001 AND ABS(COALESCE(pi.unit_price,0)-?)<0.00005 ORDER BY rc.rcpt_id");
    $usedP = [];
    foreach ($stash['entries'] as $i => $e) {
        $kind = $e['kind'] ?? '';
        if ($kind === 'tlog') {
            $id = (int)($e['tl_id'] ?? 0);
            if (!$id && ($e['status'] ?? '') === 'erp_only') {
                $tlByNo->execute([$e['no']]);
                $id = (int)$tlByNo->fetchColumn();
            }
            if (!$id) continue;
            $tlById->execute([$id]);
            $r = $tlById->fetch(PDO::FETCH_ASSOC);
            if (!$r) continue;
            $out[$i] = ['kind' => 'tlog', 'tl_id' => $id, 'vendor' => (string)$r['maker_from'], 'ym' => (string)$r['ym'],
                        'ok' => $near($r['transfer_qty'], $e['erp_qty'] ?? 0) && abs((float)$r['up'] - (float)($e['erp_price'] ?? 0)) < 0.00005];
        } elseif ($kind === 'purc') {
            $rc = (int)($e['rcpt_id'] ?? 0);
            if (!$rc && ($e['status'] ?? '') === 'erp_only') {
                $puByNo->execute([strtoupper((string)$e['no']), (float)($e['erp_qty'] ?? 0), (float)($e['erp_price'] ?? 0)]);
                foreach ($puByNo->fetchAll(PDO::FETCH_COLUMN) as $cand) if (!isset($usedP[(int)$cand])) { $rc = (int)$cand; break; }
            }
            if (!$rc) continue;
            $usedP[$rc] = 1;
            $puById->execute([$rc]);
            $r = $puById->fetch(PDO::FETCH_ASSOC);
            if (!$r) continue;
            $out[$i] = ['kind' => 'purc', 'req_id' => (int)$r['req_id'], 'rcpt_id' => $rc, 'vendor' => (string)$r['vendor_id'],
                        'ok' => $near($r['qty'], $e['erp_qty'] ?? 0) && abs((float)$r['unit_price'] - (float)($e['erp_price'] ?? 0)) < 0.00005];
        }
    }
    return $out;
}

/** ERP 對帳單涵蓋的全部網頁單據 key（IS-／IR-／TLOG-／PURC-），不論一致與否；對帳底稿用它確保一筆都不漏 */
function acc_erp_stmt_source_keys(PDO $db, array $stash, bool $dropLocked = false): array
{
    $k = [];
    foreach ($stash['entries'] as $e) {
        if (!empty($e['is_id'])) $k[] = 'IS-' . (int)$e['is_id'];
        if (!empty($e['ir_id'])) $k[] = 'IR-' . (int)$e['ir_id'];
    }
    foreach (acc_erp_stmt_ap_resolve($db, $stash) as $r) $k[] = $r['kind'] === 'tlog' ? 'TLOG-' . $r['tl_id'] : 'PURC-' . $r['req_id'];
    $all = array_values(array_unique(array_merge($k, acc_erp_stmt_checked_keys($db, $stash))));
    // $dropLocked：給「帶入新底稿」用，已在鎖帳對帳單的單據不再帶；算發票／傳票狀態時要保留完整清單
    return $dropLocked ? acc_erp_stmt_drop_locked($db, $all) : $all;
}

/**
 * 去掉「已在已確認鎖帳的對帳單裡」的單據 key（IS-／IR-／TLOG-／PURC-）。
 * 這些單據早已核對並鎖帳，ERP 匯入不可再帶進新底稿、也不可再被勾成「已對到」，否則看起來像沒被核對過。
 */
function acc_erp_stmt_drop_locked(PDO $db, array $keys): array
{
    if (!$keys) return $keys;
    $locked = [];
    try {
        $by = [];
        foreach ($keys as $k) {
            if (!preg_match('/^([A-Z]+)-(\d+)$/', (string)$k, $m)) continue;
            $by[$m[1]][] = (int)$m[2];
        }
        foreach ($by as $type => $ids) {
            foreach (array_chunk($ids, 500) as $part) {
                $ph = implode(',', array_fill(0, count($part), '?'));
                $st = $db->prepare("SELECT DISTINCT l.src_id FROM acc_recon_line l JOIN acc_recon_sheet s ON s.sheet_id = l.sheet_id
                                    WHERE s.status = 'confirmed' AND l.src_type = ? AND l.src_id IN ($ph)");
                $st->execute(array_merge([$type], $part));
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $locked[$type . '-' . (int)$id] = true;
            }
        }
    } catch (Throwable $e) { return $keys; }
    return array_values(array_filter($keys, fn($k) => !isset($locked[$k])));
}

/**
 * 應付版：把匯入的 ERP 對帳單帶到「對帳作業（應付）」。廠商＝明細所屬廠商（取筆數最多者，退回 ERP 檔頭的廠商編號），
 * 帳款月份＝加工費用 bill_ym、採購單用 acc_purc_month（與對帳底稿完全同一個口徑），取筆數最多者。
 */
function acc_erp_stmt_recon_target_ap(PDO $db, array $stash): array
{
    $res = acc_erp_stmt_ap_resolve($db, $stash);
    if (!$res) return ['success' => false, 'message' => '這份 ERP 對帳單沒有對應到任何網頁的移轉憑單或進貨單（J／II），無法帶到應付對帳'];
    $reqIds = [];
    foreach ($res as $r) if ($r['kind'] === 'purc') $reqIds[$r['req_id']] = 1;
    $pm = [];
    if ($reqIds) foreach (acc_purc_rows($db, ['req_ids' => array_keys($reqIds), 'include_cash' => true]) as $p) $pm[(int)$p['req_id']] = (string)$p['billing_month'];
    $vend = []; $cnt = []; $sumAmt = 0.0;
    foreach ($res as $i => $r) {
        $ym = $r['kind'] === 'tlog'
            ? ((strlen($r['ym']) === 6) ? substr($r['ym'], 0, 4) . '-' . substr($r['ym'], 4, 2) : '')
            : ($pm[$r['req_id']] ?? '');
        if ($ym !== '') $cnt[$ym] = ($cnt[$ym] ?? 0) + 1;
        $v = trim($r['vendor']);
        if ($v !== '') $vend[$v] = ($vend[$v] ?? 0) + 1;
        $sumAmt += (float)($stash['entries'][$i]['erp_amount'] ?? 0);
    }
    if (!$cnt) return ['success' => false, 'message' => '查不到帳款月份（採購單可能尚未下單或不屬於月結應付）'];
    $head = trim((string)($stash['customer_id'] ?? ''));
    if ($vend) { arsort($vend); $party = (string)array_key_first($vend); }
    elseif ($head !== '') $party = $head;
    else return ['success' => false, 'message' => '查不到廠商'];
    arsort($cnt);
    $dMin = ''; $dMax = '';
    foreach ($stash['entries'] as $e) {
        if (!in_array($e['kind'] ?? '', ['tlog', 'purc'], true)) continue;
        $d = (string)($e['erp_date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) continue;
        if ($dMin === '' || $d < $dMin) $dMin = $d;
        if ($dMax === '' || $d > $dMax) $dMax = $d;
    }
    $hasAr = false;
    foreach ($stash['entries'] as $e) if (in_array($e['kind'] ?? 'ship', ['ship', 'return'], true)) { $hasAr = true; break; }
    $their = $hasAr ? round($sumAmt, 2) : acc_erp_stmt_their_total($stash);   // 混合檔：檔頭合計是兩邊加總，改用應付這側自己加總
    return ['success' => true, 'token' => (string)($stash['token'] ?? ''), 'side' => 'ap', 'party_id' => $party, 'bm' => (string)array_key_first($cnt),
            'their_total' => $their, 'date_from' => $dMin, 'date_to' => $dMax,
            'multi_month' => count($cnt) > 1, 'multi_party' => count($vend) > 1];
}

/**
 * ERP 對帳單「已核對完」的明細：料號＋數量＋單價都與 ERP 相同（含剛依 ERP 同步完單價的）。
 * 一律以資料庫「現在」的值對 ERP 值判定（不信前端），退貨單只認已一致的。回傳 ['IS-123','IR-45',…]，
 * 對帳作業開啟時據此把對應列標成「已對到」。
 */
function acc_erp_stmt_checked_keys(PDO $db, array $stash): array
{
    $keys = [];
    $isIds = [];
    $irCur = $db->prepare("SELECT Qty, Unit_price FROM ir_track WHERE IR_id=?");
    $irFnd = $db->prepare("SELECT IR_id FROM ir_track WHERE IR_no=? AND Qty=? AND ABS(Unit_price-?)<0.00005
                           AND ERP_note LIKE '匯入ERP自動新增%' ORDER BY IR_id DESC LIMIT 1");
    foreach ($stash['entries'] as $e) {
        if (($e['kind'] ?? '') === 'return') {
            if (!empty($e['ir_id']) && in_array($e['status'] ?? '', ['same', 'price', 'qty'], true)) {
                // 一律以資料庫現值對 ERP 判定：剛依 ERP 更新過單價／數量的退貨單也算已對到
                $irCur->execute([(int)$e['ir_id']]);
                $cur = $irCur->fetch(PDO::FETCH_ASSOC);
                if ($cur && abs(abs((float)$cur['Qty']) - abs((float)$e['erp_qty'])) < 0.0001
                    && abs(abs((float)$cur['Unit_price']) - abs((float)$e['erp_price'])) < 0.00005) $keys[] = 'IR-' . (int)$e['ir_id'];
            } elseif (($e['status'] ?? '') === 'erp_only' && abs((float)($e['erp_qty'] ?? 0)) > 0) {
                // 「網頁查無」而由匯入自動新增的退貨單：ERP 與網頁必然一致，也算已對到
                $irFnd->execute([mb_substr((string)$e['no'], 0, 20), (int)round(abs((float)$e['erp_qty'])), abs((float)$e['erp_price'])]);
                $nid = $irFnd->fetchColumn();
                if ($nid) $keys[] = 'IR-' . (int)$nid;
            }
            continue;
        }
        if (($e['kind'] ?? 'ship') === 'ship' && !empty($e['is_id']) && in_array($e['status'], ['same', 'price'], true)) $isIds[(int)$e['is_id']] = $e;
    }
    // 「網頁查無」且已由匯入自動新增進 is_list 的明細：ERP 與網頁必然一致，也算已對到
    $fnd = $db->prepare("SELECT IS_id FROM is_list WHERE IS_number=? AND Qty=? AND ABS(Unit_price-?)<0.00005
                         AND Note LIKE '匯入ERP自動新增%' AND ? LIKE CONCAT(Product_id,'%') LIMIT 1");
    foreach ($stash['entries'] as $e) {
        if (($e['kind'] ?? '') !== 'ship' || ($e['status'] ?? '') !== 'erp_only' || (float)($e['erp_qty'] ?? 0) <= 0) continue;
        $fnd->execute([$e['no'], (int)round($e['erp_qty']), (float)$e['erp_price'], (string)$e['erp_spec']]);
        $nid = $fnd->fetchColumn();
        if ($nid) $keys[] = 'IS-' . (int)$nid;
    }
    // 應付：移轉憑單（TLOG-id）；進貨單 II 屬於哪張採購單（PURC-req_id），該張採購單在這份對帳單裡的 II 全部一致才算已對到
    $purOk = [];
    foreach (acc_erp_stmt_ap_resolve($db, $stash) as $r) {
        // 移轉憑單只要網頁有這張就帶入勾選（數量／單價與 ERP 不同也勾，差額會如實顯示在對帳作業，不會整筆漏掉）
        if ($r['kind'] === 'tlog') $keys[] = 'TLOG-' . $r['tl_id'];
        else $purOk[$r['req_id']] = ($purOk[$r['req_id']] ?? true) && $r['ok'];
    }
    foreach ($purOk as $rid => $ok) if ($ok) $keys[] = 'PURC-' . (int)$rid;
    foreach (array_chunk(array_keys($isIds), 500) as $part) {
        $ph = implode(',', array_fill(0, count($part), '?'));
        $st = $db->prepare("SELECT IS_id, Qty, Unit_price FROM is_list WHERE IS_id IN ($ph)");
        $st->execute($part);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $e = $isIds[(int)$r['IS_id']];
            if (abs(abs((float)$r['Qty']) - abs((float)$e['erp_qty'])) < 0.0001
                && abs((float)$r['Unit_price'] - (float)$e['erp_price']) < 0.00005) $keys[] = 'IS-' . (int)$r['IS_id'];
        }
    }
    return $keys;
}


/** 在出貨明細備註附加一段註記（備註欄只有 100 字：優先保留註記，舊備註從尾端截） */
function acc_erp_stmt_note(PDO $db, int $isId, string $annot): void
{
    $st = $db->prepare("SELECT Note FROM is_list WHERE IS_id=?");
    $st->execute([$isId]);
    $old = trim((string)$st->fetchColumn());
    $old = trim((string)preg_replace('/\s*匯入ERP自動.*$/us', '', $old));   // 重複匯入時不疊加舊的自動註記
    $annot = mb_substr($annot, 0, 90);
    $keep = mb_substr($old, 0, max(0, 99 - mb_strlen($annot)));
    $note = trim($keep . ($keep !== '' ? ' ' : '') . $annot);
    $db->prepare("UPDATE is_list SET Note=? WHERE IS_id=?")->execute([$note, $isId]);
}

/**
 * 帶到對帳作業前的自動同步：①單價差異依 ERP 更正（含綁定鎖定者，只改單價）②ERP 有、網頁查無的出貨明細自動新增。
 * 兩者都在備註註記「匯入ERP自動更正／自動新增」。數量不同的不自動改（可能牽動綁定分配）。
 */
function acc_erp_stmt_sync(PDO $db, array $stash, string $userName, ?array $ap = null): array
{
    $ids = [];
    foreach ($stash['entries'] as $e) {
        if (($e['kind'] ?? '') === 'return' || empty($e['is_id']) || ($e['status'] ?? '') !== 'price') continue;
        if (($e['lock'] ?? '') !== '' && $e['lock'] !== '已鎖定') continue;
        $ids[] = (int)$e['is_id'];
    }
    $r1 = $ids ? acc_erp_stmt_apply($db, $stash, $ids, $userName) : ['success' => true, 'updated' => 0, 'skipped' => []];
    if (empty($r1['success'])) return $r1;
    $r2 = acc_erp_stmt_create_missing($db, $stash, $userName);
    $upd = (int)($r1['updated'] ?? 0); $created = (int)$r2['created'];
    $skipped = array_merge($r1['skipped'] ?? [], $r2['skipped']);
    if ($ap !== null) {   // 應付（J／II）：單價依 ERP 更正、網頁查無的進貨單補登、移轉憑單只在 BOM 能唯一綁定時新增
        $tlIds = []; $puIds = []; $newP = []; $newT = [];
        foreach ($stash['entries'] as $i => $e) {
            $k = $e['kind'] ?? '';
            if ($k !== 'tlog' && $k !== 'purc') continue;
            if (($e['status'] ?? '') === 'erp_only' && (float)($e['erp_qty'] ?? 0) > 0) { if ($k === 'purc') $newP[] = $i; else $newT[] = $i; continue; }
            if (($e['status'] ?? '') === 'price' && ($e['lock'] ?? '') === '') {
                if ($k === 'tlog' && !empty($e['tl_id'])) $tlIds[] = (int)$e['tl_id'];
                elseif ($k === 'purc' && !empty($e['rcpt_id'])) $puIds[] = (int)$e['rcpt_id'];
            }
        }
        if ($tlIds || $puIds) {
            $r4 = acc_erp_stmt_apply_ap($db, $stash, $tlIds, $puIds, $userName, $ap['user'] ?? null);
            $upd += (int)$r4['updated']; $skipped = array_merge($skipped, $r4['skipped']);
        }
        if ($newP) { $r5 = acc_erp_stmt_create_missing_purc($db, $stash, (int)($ap['uid'] ?? 0), $userName, $newP); $created += (int)$r5['created']; $skipped = array_merge($skipped, $r5['skipped']); }
        if ($newT) { $r6 = acc_erp_stmt_create_missing_tlog($db, $stash, $userName, $newT, []); $created += (int)$r6['created']; $skipped = array_merge($skipped, $r6['skipped']); }
    }
    return ['success' => true, 'updated' => $upd, 'skipped' => $skipped, 'created' => $created];
}

/** ERP 有、網頁查無的出貨明細 → 新增進 is_list（註記匯入ERP自動新增）。料號對不到主檔的略過並回報。 */
function acc_erp_stmt_create_missing(PDO $db, array $stash, string $userName, ?array $onlyIdx = null): array
{
    // $onlyIdx：使用者手動勾選的明細（stash entries 索引）。手動勾選時料號對不到主檔（如「模具費」）也照建（d_setting_id 留空）。
    $created = 0; $skip = [];
    $cands = [];
    foreach ($stash['entries'] as $i => $e) {
        if ($onlyIdx !== null && !in_array($i, $onlyIdx, true)) continue;
        if (($e['kind'] ?? '') === 'ship' && ($e['status'] ?? '') === 'erp_only' && (float)$e['erp_qty'] > 0) $cands[] = $e;
    }
    if (!$cands) return ['created' => 0, 'skipped' => []];
    // 同一張出貨單的客戶：優先沿用網頁同單號其他明細的客戶，其次 ERP 檔頭的客戶編號
    $clientOf = [];
    foreach ($stash['entries'] as $e) if (!empty($e['site_client'])) $clientOf[$e['no']] = $e['site_client'];
    $hdrClient = '';
    $hdrCid = (string)($stash['customer_id'] ?? '');
    if ($hdrCid !== '') {
        $q = $db->prepare("SELECT customer FROM customer_list WHERE customer_id=? LIMIT 1");
        $q->execute([$hdrCid]);
        $hdrClient = (string)$q->fetchColumn();
    }
    $pick = $db->prepare("SELECT d_id, D_Setting_Id, Customer_Id FROM d_setting
                          WHERE ? LIKE CONCAT(D_Setting_Id, '%') AND D_Setting_Id <> '' AND (? = '' OR Customer_Id = ?)   -- 有客戶編號時料號必須屬於該客戶，避免短料號誤配
                          ORDER BY (Customer_Id = ?) DESC, CHAR_LENGTH(D_Setting_Id) DESC, d_id DESC LIMIT 1");
    $dup = $db->prepare("SELECT 1 FROM is_list WHERE IS_number=? AND Product_id=? AND Qty=? AND ABS(Unit_price-?)<0.00005 AND Note LIKE '匯入ERP自動新增%' LIMIT 1");
    $ins = $db->prepare("INSERT INTO is_list (Order_date, IS_number, Client_name, d_setting_id, Product_id, Specification, Qty, Unit_price, Warehouse, Note, Created_By)
                         VALUES (?,?,?,?,?,?,?,?,?,?,?)");
    $log = $db->prepare("INSERT INTO acc_erp_stmt_log (batch_token,file_name,is_id,is_number,part_no,old_qty,new_qty,old_price,new_price,applied_by) VALUES (?,?,?,?,?,NULL,?,NULL,?,?)");
    foreach ($cands as $e) {
        $label = $e['no'] . ' ' . $e['erp_spec'];
        $pick->execute([$e['erp_spec'], $hdrCid, $hdrCid, $hdrCid]);
        $d = $pick->fetch(PDO::FETCH_ASSOC);
        $client = $clientOf[$e['no']] ?? $hdrClient;
        if (!$d && $onlyIdx === null) { $skip[] = $label . '：料號對不到主檔，未新增'; continue; }
        if ($client === '') { $skip[] = $label . '：查不到客戶，未新增'; continue; }
        $pid = $d ? (string)$d['D_Setting_Id'] : mb_substr(trim((string)$e['erp_spec']), 0, 30);
        if ($pid === '') { $skip[] = $label . '：品名為空，未新增'; continue; }
        $dup->execute([$e['no'], $pid, (int)round($e['erp_qty']), (float)$e['erp_price']]);
        if ($dup->fetchColumn()) { $skip[] = $label . '：網頁已有相同明細（先前已自動新增），不重複新增，請重新匯入比對'; continue; }
        $rest = trim(mb_substr((string)$e['erp_spec'], mb_strlen($pid)));
        try {
            $ins->execute([$e['erp_date'], $e['no'], $client, $d ? (int)$d['d_id'] : null, $pid, mb_substr($rest, 0, 80),
                           (int)round($e['erp_qty']), (float)$e['erp_price'], '總倉庫', '匯入ERP自動新增', mb_substr($userName, 0, 11)]);
            $newId = (int)$db->lastInsertId();
            $log->execute([$stash['token'], $stash['file_name'], $newId, $e['no'], $pid, $e['erp_qty'], $e['erp_price'], $userName]);
            $created++;
        } catch (Throwable $ex) { $skip[] = $label . '：新增失敗（' . $ex->getMessage() . '）'; }
    }
    return ['created' => $created, 'skipped' => $skip];
}

/**
 * ERP 對帳單「ERP沒有」的網頁明細（出貨 IS／退貨 IR）→ 依勾選刪除。
 * 對應以伺服器暫存的比對結果為準（$onlyIdx＝entries 索引），只收 status=site_only 且已對到網頁列者。
 * 已有傳票／已開發票／在對帳底稿內／所屬對帳單已鎖帳的一律略過並回報原因，不強刪。
 * 出貨走 sq_delete_shipment（連同製令扣帳、追溯分配一併清並取消自動結案）。
 */
function acc_erp_stmt_delete_site_only(PDO $db, array $stash, string $userName, array $onlyIdx): array
{
    require_once __DIR__ . '/shipping_lib.php';
    $deleted = 0; $skip = [];
    $vMap = function_exists('acc_voucher_src_map') ? acc_voucher_src_map($db) : [];
    $invMap = acc_invoiced_src_map($db);
    $user = ['id' => $userName, 'name' => $userName];
    foreach (array_unique(array_map('intval', $onlyIdx)) as $i) {
        $e = $stash['entries'][$i] ?? null;
        if (!$e || ($e['status'] ?? '') !== 'site_only') continue;
        $label = $e['no'] . ' ' . $e['site_part'];
        $kind = $e['kind'] ?? 'ship';
        if ($kind === 'return' && !empty($e['ir_id'])) {
            $id = (int)$e['ir_id'];
            if (isset($vMap['IR-' . $id])) { $skip[] = $label . '：已有傳票，不可刪除'; continue; }
            if (acc_sheet_locked_src($db, 'IR', $id)) { $skip[] = $label . '：所屬對帳單已確認鎖帳，不可刪除'; continue; }
            if (isset($invMap['IR-' . $id])) { $skip[] = $label . '：發票已轉出／開立，不可刪除'; continue; }
            try {
                $n = $db->prepare("SELECT COUNT(*) FROM acc_recon_line WHERE src_type='IR' AND src_id=?");
                $n->execute([$id]);
                if ((int)$n->fetchColumn() > 0) { $skip[] = $label . '：已在對帳底稿內，請先到「對帳作業」移除該列'; continue; }
            } catch (Throwable $ex) { }
            try {
                $db->beginTransaction();
                $cur = $db->prepare("SELECT IR_no, Qty, Unit_price FROM ir_track WHERE IR_id=? FOR UPDATE");
                $cur->execute([$id]);
                $c = $cur->fetch(PDO::FETCH_ASSOC);
                if (!$c) { $db->rollBack(); $skip[] = $label . '：退貨明細已不存在'; continue; }
                foreach (['ir_bom_map', 'return_order_map', 'ir_reship_map'] as $t) {
                    try { $db->prepare("DELETE FROM $t WHERE IR_id=?")->execute([$id]); } catch (Throwable $ex) { }
                }
                $db->prepare("DELETE FROM ir_track WHERE IR_id=?")->execute([$id]);
                $db->commit();
                $deleted++;
            } catch (Throwable $ex) {
                if ($db->inTransaction()) $db->rollBack();
                $skip[] = $label . '：刪除失敗（' . $ex->getMessage() . '）';
            }
        } elseif ($kind === 'ship' && !empty($e['is_id'])) {
            $id = (int)$e['is_id'];
            if (isset($vMap['IS-' . $id])) { $skip[] = $label . '：已有傳票，不可刪除'; continue; }
            if (acc_sheet_locked_src($db, 'IS', $id)) { $skip[] = $label . '：所屬對帳單已確認鎖帳，不可刪除'; continue; }
            $r = sq_delete_shipment($db, (string)$e['no'], [$id], $user);
            if (!empty($r['success'])) $deleted += (int)$r['deleted'];
            else $skip[] = $label . '：' . $r['message'];
        } else {
            $skip[] = $label . '：此類明細（應付）不支援在這裡刪除';
        }
    }
    return ['deleted' => $deleted, 'skipped' => $skip];
}

/** ERP 有、網頁查無的退貨明細（IR）→ 新增進 ir_track（數量、單價存正數，註記匯入ERP自動新增）。 */
function acc_erp_stmt_create_missing_returns(PDO $db, array $stash, string $userName, array $onlyIdx): array
{
    $created = 0; $skip = [];
    $hdrClient = '';
    $hdrCid = (string)($stash['customer_id'] ?? '');
    if ($hdrCid !== '') {
        $q = $db->prepare("SELECT customer FROM customer_list WHERE customer_id=? LIMIT 1");
        $q->execute([$hdrCid]);
        $hdrClient = (string)$q->fetchColumn();
    }
    $clientOf = [];
    foreach ($stash['entries'] as $e) if (!empty($e['site_client'])) $clientOf[$e['no']] = $e['site_client'];
    $pick = $db->prepare("SELECT d_id, D_Setting_Id FROM d_setting
                          WHERE ? LIKE CONCAT(D_Setting_Id, '%') AND D_Setting_Id <> '' AND (? = '' OR Customer_Id = ?)
                          ORDER BY (Customer_Id = ?) DESC, CHAR_LENGTH(D_Setting_Id) DESC, d_id DESC LIMIT 1");
    $dup = $db->prepare("SELECT COUNT(*) FROM ir_track WHERE IR_no=? AND d_id=? AND Qty=? AND ABS(Unit_price-?)<0.00005 LIMIT 1");
    $ins = $db->prepare("INSERT INTO ir_track (IR_date, IR_no, Client_name, Warehouse, d_id, d_setting_id, Specification, Qty, Unit_price, ERP_note, has_ncr, IR_status, Created_By, Created_At)
                         VALUES (?,?,?,?,?,?,?,?,?,?,0,0,?,NOW())");
    $log = $db->prepare("INSERT INTO acc_erp_stmt_log (batch_token,file_name,is_id,is_number,part_no,old_qty,new_qty,old_price,new_price,applied_by) VALUES (?,?,?,?,?,NULL,?,NULL,?,?)");
    foreach ($stash['entries'] as $i => $e) {
        if (!in_array($i, $onlyIdx, true)) continue;
        if (($e['kind'] ?? '') !== 'return' || ($e['status'] ?? '') !== 'erp_only') continue;
        $label = $e['no'] . ' ' . $e['erp_spec'];
        $qty = abs((float)$e['erp_qty']); $price = abs((float)$e['erp_price']);
        if ($qty <= 0) { $skip[] = $label . '：沒有數量，不新增'; continue; }
        $client = $clientOf[$e['no']] ?? $hdrClient;
        if ($client === '') { $skip[] = $label . '：查不到客戶，未新增'; continue; }
        $pick->execute([$e['erp_spec'], $hdrCid, $hdrCid, $hdrCid]);
        $d = $pick->fetch(PDO::FETCH_ASSOC);
        $pid = $d ? (string)$d['D_Setting_Id'] : mb_substr(trim((string)$e['erp_spec']), 0, 30);
        if ($pid === '') { $skip[] = $label . '：品名為空，未新增'; continue; }
        // 同一張退貨單可以有多筆料號／數量／單價都相同的明細：網頁已有幾筆 vs ERP 這份檔有幾筆，不足才補
        $erpN = 0;
        foreach ($stash['entries'] as $x) {
            if (($x['kind'] ?? '') === 'return' && $x['no'] === $e['no'] && abs(abs((float)$x['erp_qty']) - $qty) < 0.0001
                && abs(abs((float)$x['erp_price']) - $price) < 0.00005 && strncmp((string)$x['erp_spec'], $pid, strlen($pid)) === 0) $erpN++;
        }
        $dup->execute([$e['no'], $pid, (int)round($qty), $price]);
        if ((int)$dup->fetchColumn() >= max(1, $erpN)) { $skip[] = $label . '：網頁已有相同退貨明細（先前已自動新增），不重複新增，請重新匯入比對'; continue; }
        $rest = trim(mb_substr((string)$e['erp_spec'], mb_strlen($pid)));
        try {
            $ins->execute([$e['erp_date'], mb_substr((string)$e['no'], 0, 20), $client, '總倉庫', $pid, $d ? (int)$d['d_id'] : null,
                           mb_substr($rest, 0, 80), (int)round($qty), $price, '匯入ERP自動新增', mb_substr($userName, 0, 11)]);
            $log->execute([$stash['token'], $stash['file_name'], (int)$db->lastInsertId(), $e['no'], $pid, $qty, $price, $userName]);
            $created++;
        } catch (Throwable $ex) { $skip[] = $label . '：新增失敗（' . $ex->getMessage() . '）'; }
    }
    return ['created' => $created, 'skipped' => $skip];
}

/**
 * 應付側更新：J＝製程移轉憑單（bom_ing_transfer_log）、II＝採購進貨單的單價（purchase_request_item）。
 * 新值一律取自伺服器暫存；網頁資料在比對後被改過、已有傳票、所屬對帳單已鎖帳的略過並回報。
 * J 單走 acc_edit_doc（自動重算加工費／稅額並寫稽核）；II 單只改單價（數量不同要回採購頁處理）。
 * @param array $tlIds   J 單 transfer_id 清單
 * @param array $rcptIds II 單 purchase_receipt.rcpt_id 清單
 */
function acc_erp_stmt_apply_ap(PDO $db, array $stash, array $tlIds, array $rcptIds, string $userName, ?array $user): array
{
    require_once __DIR__ . '/purchase_lib.php';
    $wantT = array_flip(array_map('intval', $tlIds));
    $wantP = array_flip(array_map('intval', $rcptIds));
    $vMap = function_exists('acc_voucher_src_map') ? acc_voucher_src_map($db) : [];
    $done = 0; $skip = [];
    $touchedReq = [];
    foreach ($stash['entries'] as $e) {
        $kind = $e['kind'] ?? '';
        if (!in_array($e['status'] ?? '', ['price', 'qty'], true)) continue;
        $label = $e['no'] . ' ' . $e['site_part'];
        if ($kind === 'tlog' && !empty($e['tl_id']) && isset($wantT[(int)$e['tl_id']])) {
            $id = (int)$e['tl_id'];
            if (isset($vMap['TLOG-' . $id])) { $skip[] = $label . '：已有傳票，不可修改'; continue; }
            $st = $db->prepare("SELECT transfer_qty, COALESCE(NULLIF(modified_unit_price,0), price) AS up FROM bom_ing_transfer_log WHERE transfer_id=?");
            $st->execute([$id]);
            $cur = $st->fetch(PDO::FETCH_ASSOC);
            if (!$cur) { $skip[] = $label . '：移轉憑單已不存在'; continue; }
            if (abs((float)$cur['transfer_qty'] - (float)$e['site_qty']) > 0.0001 || abs((float)$cur['up'] - (float)$e['site_price']) > 0.00005) {
                $skip[] = $label . '：網頁資料在比對後已被修改，請重新匯入比對'; continue;
            }
            $f = ['modified_unit_price' => (float)$e['erp_price']];
            if ($e['status'] === 'qty') {
                if (abs((float)$e['erp_qty'] - round((float)$e['erp_qty'])) > 0.0001) { $skip[] = $label . '：ERP 數量不是整數，不更新'; continue; }
                $f['transfer_qty'] = (int)round((float)$e['erp_qty']);
            }
            $r = acc_edit_doc($db, 'TLOG', $id, $f, '匯入ERP對帳單更正 ' . $e['no'], $user);
            if (!empty($r['success'])) $done++; else $skip[] = $label . '：' . ($r['message'] ?? '更新失敗');
        } elseif ($kind === 'purc' && !empty($e['rcpt_id']) && isset($wantP[(int)$e['rcpt_id']])) {
            if ($e['status'] !== 'price') { $skip[] = $label . '：數量與 ERP 不同，請到申請採購頁修改進貨'; continue; }
            $reqId = (int)$e['req_id']; $itemId = (int)$e['pr_item_id'];
            if (isset($vMap['PURC-' . $reqId])) { $skip[] = $label . '：已有傳票，不可修改'; continue; }
            if (purchase_acc_locked($db, $reqId)) { $skip[] = $label . '：所屬對帳單已確認鎖帳，不可修改'; continue; }
            $st = $db->prepare("SELECT unit_price FROM purchase_request_item WHERE pr_item_id=? AND req_id=?");
            $st->execute([$itemId, $reqId]);
            $old = $st->fetchColumn();
            if ($old === false) { $skip[] = $label . '：進貨明細已不存在'; continue; }
            if (abs((float)$old - (float)$e['site_price']) > 0.00005) { $skip[] = $label . '：網頁資料在比對後已被修改，請重新匯入比對'; continue; }
            try {
                $db->beginTransaction();
                $np = (float)$e['erp_price'];
                $db->prepare("UPDATE purchase_request_item SET unit_price=?, amount=ROUND(COALESCE(buy_qty, qty_requested) * ?, 2) WHERE pr_item_id=? AND req_id=?")
                   ->execute([$np, $np, $itemId, $reqId]);
                $rq = $db->prepare("SELECT tax_type, req_no FROM purchase_request WHERE req_id=?");
                $rq->execute([$reqId]);
                $rqr = $rq->fetch(PDO::FETCH_ASSOC);
                $tt = purchase_calc_totals($db, $reqId, (string)($rqr['tax_type'] ?: 'taxable'));
                $db->prepare("UPDATE purchase_request SET subtotal=?, tax_amount=?, grand_total=? WHERE req_id=?")
                   ->execute([$tt['subtotal'], $tt['tax_amount'], $tt['grand_total'], $reqId]);
                acc_audit($db, 'ACC_EDIT', 'purchase_request_item', $itemId, (string)$rqr['req_no'],
                          ['unit_price' => ['old' => $old, 'new' => $np]], '匯入ERP對帳單更正 ' . $e['no'], $user);
                $db->commit();
                $done++;
            } catch (Throwable $ex) {
                if ($db->inTransaction()) $db->rollBack();
                $skip[] = $label . '：更新失敗（' . $ex->getMessage() . '）';
            }
        }
    }
    return ['success' => true, 'updated' => $done, 'skipped' => $skip];
}

/**
 * ERP 有、網頁查無的採購進貨單（II）→ 補登成「無申請單據」的進貨單（同一個 II 單號一張，明細逐列）。
 * 廠商取自 ERP 檔頭的客戶編號（對帳單上方的「客戶編號」其實是該廠商編號，要在廠商主檔裡）。
 * $onlyIdx＝使用者勾選的明細（stash entries 索引）。
 */
function acc_erp_stmt_create_missing_purc(PDO $db, array $stash, int $uid, string $uname, array $onlyIdx): array
{
    require_once __DIR__ . '/purchase_lib.php';
    purchase_ensure_schema($db);   // no_doc 欄位要先存在（DDL 在交易外）
    $by = [];
    foreach ($stash['entries'] as $i => $e) {
        if (!in_array($i, $onlyIdx, true)) continue;
        if (($e['kind'] ?? '') !== 'purc' || ($e['status'] ?? '') !== 'erp_only' || (float)$e['erp_qty'] <= 0) continue;
        $by[strtoupper($e['no'])][] = $e;
    }
    if (!$by) return ['created' => 0, 'skipped' => []];
    $vendor = trim((string)($stash['customer_id'] ?? ''));
    $skip = []; $created = 0;
    $dup = $db->prepare("SELECT 1 FROM purchase_receipt rc JOIN purchase_request_item pi ON pi.pr_item_id=rc.pr_item_id
                         JOIN purchase_request r ON r.req_id=rc.req_id AND r.no_doc=1 AND r.is_active=1
                         WHERE UPPER(rc.erp_rcpt_no)=? AND rc.qty=? AND ABS(COALESCE(pi.unit_price,0)-?)<0.00005 AND pi.item_name=? LIMIT 1");
    foreach ($by as $no => $es) {
        $lines = [];
        foreach ($es as $e) {
            $nm = mb_substr(trim((string)$e['erp_spec']), 0, 120);
            $dup->execute([$no, $e['erp_qty'], (float)$e['erp_price'], $nm]);
            if ($dup->fetchColumn()) continue;   // 已補登過
            $lines[] = ['name' => $nm, 'qty' => (float)$e['erp_qty'], 'price' => (float)$e['erp_price']];
        }
        if (!$lines) continue;
        if ($vendor === '') { $skip[] = $no . '：ERP 檔頭沒有廠商編號，無法補登'; continue; }
        try {
            purchase_create_nodoc_receipt($db, $vendor, $no, (string)$es[0]['erp_date'], $lines, $uid, $uname);
            $created += count($lines);
        } catch (Throwable $ex) { $skip[] = $no . '：補登失敗（' . $ex->getMessage() . '）'; }
    }
    return ['created' => $created, 'skipped' => $skip];
}

/**
 * ERP 有、網頁查無的 J 單（製程移轉憑單）→ 可新增的前置：找出可綁定的 BOM 製程。
 * ERP 對帳單沒有 BOM 號碼，所以用「ERP 檔頭的廠商（＝發包給哪家）＋料號」去 bom_ing 找：
 *   bom_ing.maker_id_no＝該廠商、bom.d_id（料號）＝ERP 品名開頭。找到剛好一筆（或數量相同且尚未開過移轉單的剛好一筆）就自動綁定，
 *   否則（沒有或多筆）回傳候選清單，由使用者挑。
 * @return array idx => ['part','auto'=>['bom','sn']|null,'cands'=>[{bom,sn,part,sqty,process_no,process_name,od,logged,qty_match}]]
 */
function acc_erp_stmt_tl_candidates(PDO $db, array $stash, array $idxs): array
{
    $vendor = trim((string)($stash['customer_id'] ?? ''));
    $out = [];
    $q = $db->prepare("SELECT bi.bom, bi.bom_sn, bi.sqty, bi.process_no, pn.ProcessName, b.d_id AS part, b.Client_Name,
                              DATE_FORMAT(bi.outsource_date,'%Y-%m-%d') AS od,
                              (SELECT COUNT(*) FROM bom_ing_transfer_log t WHERE t.bom=bi.bom AND t.bom_sn=bi.bom_sn) AS logged
                       FROM bom_ing bi JOIN bom b ON b.bom=bi.bom
                       LEFT JOIN process_no pn ON pn.ProcessNo=bi.process_no
                       WHERE bi.maker_id_no=? AND b.d_id<>'' AND ? LIKE CONCAT(b.d_id,'%')
                       ORDER BY bi.outsource_date DESC, bi.bom DESC LIMIT 60");
    foreach ($idxs as $i) {
        $e = $stash['entries'][$i] ?? null;
        if (!$e || ($e['kind'] ?? '') !== 'tlog' || ($e['status'] ?? '') !== 'erp_only' || (float)$e['erp_qty'] <= 0) continue;
        $cands = [];
        if ($vendor !== '') {
            $q->execute([$vendor, trim((string)$e['erp_spec'])]);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            $maxLen = 0; foreach ($rows as $r) $maxLen = max($maxLen, mb_strlen((string)$r['part']));
            foreach ($rows as $r) {   // 料號取最長的前綴（A736 與 A7364142 同時符合時只留 A7364142）
                if (mb_strlen((string)$r['part']) !== $maxLen) continue;
                $cands[] = ['bom' => $r['bom'], 'sn' => (int)$r['bom_sn'], 'part' => $r['part'], 'sqty' => (int)$r['sqty'],
                            'process_no' => $r['process_no'], 'process_name' => (string)$r['ProcessName'], 'od' => (string)$r['od'],
                            'logged' => (int)$r['logged'], 'client' => (string)$r['Client_Name'],
                            'qty_match' => abs((float)$r['sqty'] - (float)$e['erp_qty']) < 0.0001];
            }
        }
        $auto = null;
        $fresh = array_values(array_filter($cands, fn($c) => $c['qty_match'] && !$c['logged']));
        if (count($fresh) === 1) $auto = $fresh[0];
        elseif (count($cands) === 1) $auto = $cands[0];
        $out[$i] = ['no' => $e['no'], 'spec' => $e['erp_spec'], 'qty' => $e['erp_qty'], 'price' => $e['erp_price'],
                    'auto' => $auto ? ['bom' => $auto['bom'], 'sn' => $auto['sn']] : null, 'cands' => $cands];
    }
    return $out;
}

/**
 * 新增網頁查無的 J 單（製程移轉憑單）。$picks＝使用者挑的 BOM：[idx => 'BOM號|製程序']；沒挑就用自動綁定，兩者都沒有則略過回報。
 * 挑的 BOM 一律回頭驗證必須在候選清單內（不信前端）。一個 J 單號只能一列（transfer_no 唯一）。
 */
function acc_erp_stmt_create_missing_tlog(PDO $db, array $stash, string $userName, array $onlyIdx, array $picks): array
{
    $cands = acc_erp_stmt_tl_candidates($db, $stash, $onlyIdx);
    if (!$cands) return ['created' => 0, 'skipped' => []];
    $vendor = trim((string)($stash['customer_id'] ?? ''));
    $rate = acc_tax_rate($db);
    $ex = $db->prepare("SELECT 1 FROM bom_ing_transfer_log WHERE transfer_no=?");
    $ins = $db->prepare("INSERT INTO bom_ing_transfer_log (bom,bom_sn,maker_from,sqty,transfer_date,transfer_no,product_id,transfer_qty,loss_qty,price,
                                                            process_amount,tax_amount,paid_qty,note,changed_by,created_at,modified_at)
                         VALUES (?,?,?,?,?,?,?,?,0,?,?,?,?,?,?,NOW(),NOW())");
    $log = $db->prepare("INSERT INTO acc_erp_stmt_log (batch_token,file_name,is_id,is_number,part_no,old_qty,new_qty,old_price,new_price,applied_by) VALUES (?,?,?,?,?,NULL,?,NULL,?,?)");
    $created = 0; $skip = [];
    foreach ($cands as $i => $c) {
        $e = $stash['entries'][$i];
        $label = $e['no'] . ' ' . $e['erp_spec'];
        $sel = null;
        $pk = (string)($picks[$i] ?? '');
        if ($pk === '-') { $skip[] = $label . '：已選擇略過，未新增'; continue; }
        if ($pk !== '') {
            foreach ($c['cands'] as $x) if ($x['bom'] . '|' . $x['sn'] === $pk) { $sel = $x; break; }
            if (!$sel) { $skip[] = $label . '：挑選的 BOM 不在候選清單內，未新增'; continue; }
        } elseif ($c['auto']) {
            foreach ($c['cands'] as $x) if ($x['bom'] === $c['auto']['bom'] && $x['sn'] === $c['auto']['sn']) { $sel = $x; break; }
        }
        if (!$sel) { $skip[] = $label . '：' . ($c['cands'] ? '有多筆 BOM 可對應，請挑選 BOM' : '找不到可對應的 BOM（廠商＋料號）') . '，未新增'; continue; }
        $ex->execute([$e['no']]);
        if ($ex->fetchColumn()) { $skip[] = $label . '：網頁已有這張移轉單號（一張 J 單只能一列），未新增'; continue; }
        $qty = (int)round((float)$e['erp_qty']); $pr = (float)$e['erp_price'];
        $amt = round($qty * $pr, 2);
        try {
            $ins->execute([$sel['bom'], $sel['sn'], $vendor, $sel['sqty'], $e['erp_date'], $e['no'], $sel['part'], $qty,
                           $pr, $amt, round($amt * $rate), $qty, '匯入ERP對帳單新增', mb_substr($userName, 0, 30)]);
            $log->execute([$stash['token'], $stash['file_name'], (int)$db->lastInsertId(), $e['no'], $sel['part'], $qty, $pr, $userName]);
            $created++;
        } catch (Throwable $ex) { $skip[] = $label . '：新增失敗（' . $ex->getMessage() . '）'; }
    }
    return ['created' => $created, 'skipped' => $skip];
}
