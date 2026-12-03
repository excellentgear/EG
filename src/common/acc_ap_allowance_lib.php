<?php
/**
 * acc_ap_allowance_lib.php — 應付折讓（進項折讓）：廠商 J 移轉憑單、II 進貨單（採購單）的折讓
 * 建立：2026-12-01（使用者交辦：先用廠商發票號碼開折讓，再與其他款項一起開傳票）
 *
 * 與應收折讓（acc_allowance_lib.php，客戶出貨單／退貨單）是兩套獨立資料，互不影響。
 *  - 來源：TLOG＝移轉憑單（bom_ing_transfer_log，數量×單價）、PURC＝採購單（含其 ERP 進貨單 II，整張金額為 1 件）。
 *  - TLOG 以「數量」控管不可超折；PURC 以「金額」控管不可超折。
 *  - 金額＝數量×單價，進項稅額逐筆四捨五入後加總。
 *  - 開傳票：同廠商同帳款月份「尚未開傳票」的折讓單，會以負數明細（src_type=APA）出現在應付傳票的候選明細，
 *    可單筆勾選是否列入，也可單獨只勾折讓開一張傳票（借應付帳款、貸進貨與進項稅額）。
 * 權限沿用折讓單頁的 aca_perms()。
 */
require_once __DIR__ . '/acc_allowance_lib.php';

function apa_ensure_schema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    aca_ensure_schema($db);
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS acc_ap_allowance (
            allow_id      INT AUTO_INCREMENT PRIMARY KEY,
            allow_no      VARCHAR(60) NULL COMMENT '折讓證明單號碼',
            allow_date    DATE NOT NULL COMMENT '折讓日期',
            billing_month CHAR(7) NOT NULL COMMENT '帳款月份（決定併入哪個月的應付傳票）',
            maker_id_no   VARCHAR(30) NOT NULL COMMENT 'maker_list.maker_id_no',
            maker_name    VARCHAR(100) NULL,
            vendor_inv_no VARCHAR(20) NULL COMMENT '被折讓的廠商發票號碼',
            vendor_inv_date DATE NULL,
            tax_rate      DECIMAL(6,4) NOT NULL DEFAULT 0.05,
            sales_amount  DECIMAL(16,2) NOT NULL DEFAULT 0,
            tax_amount    DECIMAL(16,2) NOT NULL DEFAULT 0,
            total_amount  DECIMAL(16,2) NOT NULL DEFAULT 0,
            status        ENUM('active','void') NOT NULL DEFAULT 'active',
            note          VARCHAR(500) NULL,
            void_reason   VARCHAR(200) NULL,
            voided_by_name VARCHAR(50) NULL,
            voided_at     DATETIME NULL,
            created_by    INT NULL,
            created_by_name VARCHAR(50) NULL,
            created_at    DATETIME NULL,
            modified_by_name VARCHAR(50) NULL,
            modified_at   DATETIME NULL,
            KEY idx_mk_bm (maker_id_no, billing_month),
            KEY idx_inv (vendor_inv_no)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='應付折讓單表頭（廠商）'");
        $db->exec("CREATE TABLE IF NOT EXISTS acc_ap_allowance_item (
            item_id    INT AUTO_INCREMENT PRIMARY KEY,
            allow_id   INT NOT NULL,
            src_type   VARCHAR(8) NOT NULL COMMENT 'TLOG=J移轉憑單 PURC=採購單/II進貨單',
            src_id     INT NOT NULL,
            src_no     VARCHAR(60) NULL,
            src_date   DATE NULL,
            part_no    VARCHAR(80) NULL,
            spec       VARCHAR(255) NULL,
            src_qty    DECIMAL(14,2) NOT NULL DEFAULT 0,
            src_price  DECIMAL(16,4) NOT NULL DEFAULT 0,
            qty        DECIMAL(14,2) NOT NULL DEFAULT 0,
            unit_price DECIMAL(16,4) NOT NULL DEFAULT 0,
            amount     DECIMAL(16,2) NOT NULL DEFAULT 0,
            tax_amount DECIMAL(16,2) NOT NULL DEFAULT 0,
            KEY idx_allow (allow_id),
            KEY idx_src (src_type, src_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='應付折讓單明細'");
    } catch (Throwable $e) { error_log('apa_ensure_schema: ' . $e->getMessage()); }
}

/** 廠商建議（編號／簡稱／全名） */
function apa_maker_suggest(PDO $db, string $kw): array
{
    $like = '%' . trim($kw) . '%';
    $st = $db->prepare("SELECT maker_id_no, maker_id, maker_id_all FROM maker_list
                        WHERE (?='' OR maker_id_no LIKE ? OR maker_id LIKE ? OR maker_id_all LIKE ?) ORDER BY maker_id LIMIT 20");
    $st->execute([trim($kw), $like, $like, $like]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** 該來源已折讓（有效）的數量與金額 */
function apa_used(PDO $db, string $type, int $id, int $exceptAllow = 0): array
{
    $st = $db->prepare("SELECT COALESCE(SUM(i.qty),0) q, COALESCE(SUM(i.amount),0) a FROM acc_ap_allowance_item i
                        JOIN acc_ap_allowance a ON a.allow_id=i.allow_id AND a.status='active'
                        WHERE i.src_type=? AND i.src_id=? AND i.allow_id<>?");
    $st->execute([$type, $id, $exceptAllow]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return [(float)$r['q'], (float)$r['a']];
}

/** 單一來源列（建立／驗證共用）；回 null＝不存在 */
function apa_source_row(PDO $db, string $type, int $id): ?array
{
    if ($type === 'TLOG') {
        $st = $db->prepare("SELECT t.transfer_id id, t.transfer_no no, DATE_FORMAT(t.transfer_date,'%Y-%m-%d') d, t.maker_from mk,
                                   t.product_id part, t.bom, t.transfer_qty qty, COALESCE(NULLIF(t.modified_unit_price,0), t.price) price, t.process_amount amt
                            FROM bom_ing_transfer_log t WHERE t.transfer_id=?");
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        $pn = $db->prepare("SELECT COALESCE(MAX(pn.ProcessName),'') FROM bom_ing_transfer_log t
                            JOIN bom_ing bi ON bi.bom=t.bom AND bi.bom_sn=t.bom_sn LEFT JOIN process_no pn ON pn.ProcessNo=bi.process_no WHERE t.transfer_id=?");
        $pn->execute([$id]);
        return ['type' => 'TLOG', 'id' => (int)$r['id'], 'no' => (string)$r['no'], 'date' => $r['d'], 'maker' => (string)$r['mk'],
                'part' => (string)$r['part'], 'spec' => trim((string)$pn->fetchColumn() . ' ' . (string)$r['bom']),
                'qty' => (float)$r['qty'], 'unit_price' => (float)$r['price'], 'amount' => (float)$r['amt']];
    }
    if ($type === 'PURC') {
        $st = $db->prepare("SELECT p.req_id, p.req_no, p.title, p.vendor_id, p.subtotal,
                                   DATE_FORMAT(COALESCE(p.invoice_date, p.ordered_at, p.Created_At),'%Y-%m-%d') d,
                                   (SELECT GROUP_CONCAT(DISTINCT rc.erp_rcpt_no ORDER BY rc.erp_rcpt_no SEPARATOR '、') FROM purchase_receipt rc
                                     WHERE rc.req_id=p.req_id AND rc.erp_rcpt_no IS NOT NULL AND rc.erp_rcpt_no<>'') rcpts
                            FROM purchase_request p WHERE p.req_id=?");
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        return ['type' => 'PURC', 'id' => (int)$r['req_id'], 'no' => (string)$r['req_no'], 'date' => $r['d'], 'maker' => (string)$r['vendor_id'],
                'part' => '', 'spec' => trim((string)$r['title'] . ($r['rcpts'] ? '（進貨單 ' . $r['rcpts'] . '）' : '')),
                'qty' => 1.0, 'unit_price' => (float)$r['subtotal'], 'amount' => (float)$r['subtotal']];
    }
    return null;
}

/** 搜尋可折讓的來源：maker_id_no(精準)、doc_no(J單號／採購單號／II進貨單號)、part(料號／製令／品名)、日期、src(all|TLOG|PURC) */
function apa_search(PDO $db, array $f): array
{
    apa_ensure_schema($db);
    $mk = trim((string)($f['maker_id_no'] ?? ''));
    $doc = trim((string)($f['doc_no'] ?? ''));
    $part = trim((string)($f['part'] ?? ''));
    $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($f['date_from'] ?? '')) ? $f['date_from'] : '';
    $to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($f['date_to'] ?? '')) ? $f['date_to'] : '';
    $src  = in_array(($f['src'] ?? 'all'), ['TLOG', 'PURC'], true) ? $f['src'] : 'all';
    $words = $part === '' ? [] : preg_split('/\s+/u', $part);
    $lim = 200; $out = [];
    $mkName = '';
    if ($mk !== '') { $q = $db->prepare("SELECT maker_id FROM maker_list WHERE maker_id_no=?"); $q->execute([$mk]); $mkName = (string)$q->fetchColumn(); }

    if ($src !== 'PURC') {
        $sql = "SELECT t.transfer_id FROM bom_ing_transfer_log t WHERE COALESCE(t.process_amount,0)<>0"; $p = [];
        if ($mk !== '') { $sql .= " AND t.maker_from=?"; $p[] = $mk; }
        if ($doc !== '') { $sql .= " AND t.transfer_no LIKE ?"; $p[] = "%$doc%"; }
        foreach ($words as $w) { $sql .= " AND (t.product_id LIKE ? OR t.bom LIKE ?)"; $p[] = "%$w%"; $p[] = "%$w%"; }
        if ($from) { $sql .= " AND t.transfer_date>=?"; $p[] = $from; }
        if ($to)   { $sql .= " AND t.transfer_date<=?"; $p[] = $to; }
        $sql .= " ORDER BY t.transfer_date DESC, t.transfer_id DESC LIMIT $lim";
        $st = $db->prepare($sql); $st->execute($p);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) { $r = apa_source_row($db, 'TLOG', (int)$id); if ($r) $out[] = $r; }
    }
    if ($src !== 'TLOG') {
        $sql = "SELECT p.req_id FROM purchase_request p WHERE p.is_active=1 AND COALESCE(p.subtotal,0)<>0"; $p = [];
        if ($mk !== '') { $sql .= " AND p.vendor_id=?"; $p[] = $mk; }
        if ($doc !== '') {
            $sql .= " AND (p.req_no LIKE ? OR EXISTS (SELECT 1 FROM purchase_receipt rc WHERE rc.req_id=p.req_id AND rc.erp_rcpt_no LIKE ?))";
            $p[] = "%$doc%"; $p[] = "%$doc%";
        }
        foreach ($words as $w) { $sql .= " AND (p.title LIKE ? OR p.req_no LIKE ?)"; $p[] = "%$w%"; $p[] = "%$w%"; }
        if ($from) { $sql .= " AND COALESCE(p.invoice_date,p.ordered_at,p.Created_At)>=?"; $p[] = $from; }
        if ($to)   { $sql .= " AND COALESCE(p.invoice_date,p.ordered_at,p.Created_At)<=?"; $p[] = $to . ' 23:59:59'; }
        $sql .= " ORDER BY p.req_id DESC LIMIT $lim";
        $st = $db->prepare($sql); $st->execute($p);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) { $r = apa_source_row($db, 'PURC', (int)$id); if ($r) $out[] = $r; }
    }
    $names = [];
    foreach ($out as &$r) {
        [$uq, $ua] = apa_used($db, $r['type'], $r['id']);
        $r['used_qty'] = $uq; $r['used_amt'] = $ua;
        $r['remain_qty'] = max(0, $r['qty'] - $uq);
        $r['remain_amt'] = max(0, $r['amount'] - $ua);
        $r['full'] = ($r['type'] === 'PURC') ? $r['remain_amt'] <= 0.004 : $r['remain_qty'] <= 0.0001;
        $k = $r['maker'];
        if (!isset($names[$k])) { $q = $db->prepare("SELECT maker_id FROM maker_list WHERE maker_id_no=?"); $q->execute([$k]); $names[$k] = (string)$q->fetchColumn(); }
        $r['maker_name'] = $names[$k] ?: $k;
    }
    unset($r);
    return ['rows' => $out, 'truncated' => count($out) >= $lim];
}

/**
 * 建立。$d: maker_id_no, allow_date, billing_month(選填), allow_no, vendor_inv_no, vendor_inv_date, tax_rate, note, items[]{type,src_id,qty,unit_price}
 */
function apa_create(PDO $db, array $d, ?array $user): array
{
    apa_ensure_schema($db);
    $mk = trim((string)($d['maker_id_no'] ?? ''));
    $date = (string)($d['allow_date'] ?? date('Y-m-d'));
    $note = mb_substr(trim((string)($d['note'] ?? '')), 0, 500);
    $no = trim((string)($d['allow_no'] ?? ''));
    $vno = str_replace('-', '', strtoupper(trim((string)($d['vendor_inv_no'] ?? ''))));
    $vdt = ''; $bm = '';   // 發票日期與帳款月份一律由所選發票自動認定，不採信前端
    if ($mk === '') return ['success' => false, 'message' => '請先選定廠商（從搜尋結果勾選單據）'];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) return ['success' => false, 'message' => '折讓日期格式不正確'];
    if ($date > date('Y-m-d')) return ['success' => false, 'message' => '折讓日期不可晚於今天'];
    if (mb_strlen($no) > 60) return ['success' => false, 'message' => '證明單號碼過長'];
    if ($vno !== '' && !preg_match('/^[A-Z]{2}\d{8}$/', $vno)) return ['success' => false, 'message' => '廠商發票號碼格式應為 2 碼英文＋8 碼數字（如 AB12345678）'];
    $items = $d['items'] ?? [];
    if (!is_array($items) || !$items) return ['success' => false, 'message' => '請至少選一筆移轉憑單或進貨單明細'];
    if (count($items) > 100) return ['success' => false, 'message' => '一張折讓單最多 100 筆明細'];
    $rate = (isset($d['tax_rate']) && $d['tax_rate'] !== '') ? (float)$d['tax_rate'] : acc_tax_rate($db);
    if ($rate < 0 || $rate > 1) return ['success' => false, 'message' => '稅率必須介於 0～1（例如 0.05）'];
    $q = $db->prepare("SELECT maker_id FROM maker_list WHERE maker_id_no=? LIMIT 1"); $q->execute([$mk]);
    $mname = (string)$q->fetchColumn();
    if ($mname === '') return ['success' => false, 'message' => '廠商主檔查無此廠商編號'];

    $seen = []; $lines = [];
    foreach ($items as $i => $it) {
        $n = $i + 1;
        $type = (string)($it['type'] ?? ''); $sid = (int)($it['src_id'] ?? 0);
        if (!in_array($type, ['TLOG', 'PURC'], true) || $sid <= 0) return ['success' => false, 'message' => "第 {$n} 筆來源單據不正確"];
        if (isset($seen["$type$sid"])) return ['success' => false, 'message' => "第 {$n} 筆與前面重複選了同一筆單據"];
        $seen["$type$sid"] = 1;
        $qty = (float)($it['qty'] ?? 0); $price = (float)($it['unit_price'] ?? 0);
        if ($qty <= 0) return ['success' => false, 'message' => "第 {$n} 筆折讓數量必須大於 0"];
        if ($price < 0) return ['success' => false, 'message' => "第 {$n} 筆折讓單價不可為負數"];
        $r = apa_source_row($db, $type, $sid);
        if (!$r) return ['success' => false, 'message' => "第 {$n} 筆來源單據已不存在"];
        if ($r['maker'] !== $mk) return ['success' => false, 'message' => "第 {$n} 筆（{$r['no']}）不屬於所選廠商；一張折讓單只能開給同一個廠商"];
        $lines[] = ['r' => $r, 'qty' => $qty, 'price' => $price];
    }

    // 發票與帳款月份自動認定：發票必須是該來源單據對帳單上登錄的（或該廠商其他已登錄發票），不可自由輸入
    $opts = apa_invoice_options($db, $mk, array_map(fn($l) => ['type' => $l['r']['type'], 'id' => $l['r']['id'], 'date' => $l['r']['date']], $lines));
    if ($vno !== '') {
        $hit = null;
        foreach ($opts['list'] as $o) if ($o['inv_no'] === $vno) { $hit = $o; break; }
        if (!$hit) return ['success' => false, 'message' => "發票 {$vno} 不是這位廠商已登錄的發票，請從清單選擇"];
        $vdt = (string)$hit['inv_date']; $bm = (string)$hit['bm'];
    }
    if ($bm === '') $bm = $opts['default_bm'];
    if (!preg_match('/^\d{4}-\d{2}$/', $bm)) return ['success' => false, 'message' => '無法判定帳款月份'];
    $net = 0.0; $taxSum = 0.0;
    try {
        $db->beginTransaction();
        foreach ($lines as &$ln) {
            $r = $ln['r'];
            $db->prepare("SELECT allow_id FROM acc_ap_allowance_item WHERE src_type=? AND src_id=? FOR UPDATE")->execute([$r['type'], $r['id']]);
            [$uq, $ua] = apa_used($db, $r['type'], $r['id']);
            $ln['amount'] = round($ln['qty'] * $ln['price'], 2);
            if ($r['type'] === 'PURC') {
                if ($ln['amount'] - ($r['amount'] - $ua) > 0.009) { $db->rollBack(); return ['success' => false, 'message' => "{$r['no']} 尚可折讓金額只剩 " . number_format($r['amount'] - $ua, 2) . '，無法再折讓 ' . number_format($ln['amount'], 2)]; }
            } else {
                if ($ln['qty'] - ($r['qty'] - $uq) > 0.0001) { $db->rollBack(); return ['success' => false, 'message' => "{$r['no']} 尚可折讓數量只剩 " . (float)($r['qty'] - $uq) . "（原數量 {$r['qty']}、已折讓 {$uq}）"]; }
            }
            $ln['tax'] = round($ln['amount'] * $rate, 0);
            $net += $ln['amount']; $taxSum += $ln['tax'];
        }
        unset($ln);
        if ($no !== '') {
            $st = $db->prepare("SELECT allow_id FROM acc_ap_allowance WHERE allow_no=? AND status='active' LIMIT 1"); $st->execute([$no]);
            if ($st->fetchColumn()) { $db->rollBack(); return ['success' => false, 'message' => "證明單號碼「{$no}」已被另一張應付折讓單使用"]; }
        }
        $db->prepare("INSERT INTO acc_ap_allowance (allow_no,allow_date,billing_month,maker_id_no,maker_name,vendor_inv_no,vendor_inv_date,tax_rate,sales_amount,tax_amount,total_amount,status,note,created_by,created_by_name,created_at)
                      VALUES (?,?,?,?,?,?,?,?,?,?,?, 'active',?,?,?,NOW())")
           ->execute([$no === '' ? null : $no, $date, $bm, $mk, $mname, $vno === '' ? null : $vno, $vdt === '' ? null : $vdt, $rate, $net, $taxSum, $net + $taxSum,
                      $note, $user ? (int)$user['id'] : null, $user ? $user['user_cname'] : null]);
        $aid = (int)$db->lastInsertId();
        $ins = $db->prepare("INSERT INTO acc_ap_allowance_item (allow_id,src_type,src_id,src_no,src_date,part_no,spec,src_qty,src_price,qty,unit_price,amount,tax_amount) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
        foreach ($lines as $ln) { $r = $ln['r'];
            $ins->execute([$aid, $r['type'], $r['id'], $r['no'], $r['date'], $r['part'], mb_substr($r['spec'], 0, 255), $r['qty'], $r['unit_price'], $ln['qty'], $ln['price'], $ln['amount'], $ln['tax']]); }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '建立折讓單失敗：' . $e->getMessage()];
    }
    acc_audit($db, 'ACC_AP_ALLOWANCE', 'acc_ap_allowance', $aid, $mname, ['action' => 'create', 'items' => count($lines), 'total' => $net + $taxSum, 'billing_month' => $bm], null, $user);
    return ['success' => true, 'allow_id' => $aid, 'billing_month' => $bm, 'total' => $net + $taxSum,
            'message' => '已開立應付折讓單，含稅 ' . number_format($net + $taxSum) . '；開 ' . $bm . ' 應付傳票時可勾選列入'];
}

/** 該折讓單是否已開傳票（有效傳票）；回 [voucher_id, voucher_no] 或 null */
function apa_voucher_of(PDO $db, int $allowId): ?array
{
    try {
        $st = $db->prepare("SELECT v.voucher_id, v.voucher_no FROM acc_voucher_item i JOIN acc_voucher v ON v.voucher_id=i.voucher_id AND v.status<>'void'
                            WHERE i.src_type='APA' AND i.src_id=? LIMIT 1");
        $st->execute([$allowId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    } catch (Throwable $e) { return null; }
}

function apa_list(PDO $db, array $f): array
{
    apa_ensure_schema($db);
    $w = ['1=1']; $p = [];
    $kw = trim((string)($f['kw'] ?? ''));
    if ($kw !== '') {
        $w[] = "(a.allow_no LIKE ? OR a.maker_name LIKE ? OR a.maker_id_no LIKE ? OR a.vendor_inv_no LIKE ? OR a.note LIKE ?
                 OR EXISTS (SELECT 1 FROM acc_ap_allowance_item i WHERE i.allow_id=a.allow_id AND (i.src_no LIKE ? OR i.part_no LIKE ? OR i.spec LIKE ?)))";
        for ($i = 0; $i < 8; $i++) $p[] = "%$kw%";
    }
    if (preg_match('/^\d{4}-\d{2}$/', (string)($f['bm'] ?? ''))) { $w[] = 'a.billing_month=?'; $p[] = $f['bm']; }
    $s = (string)($f['status'] ?? '');
    if ($s === 'void') $w[] = "a.status='void'";
    elseif ($s === 'active') $w[] = "a.status='active'";
    elseif ($s === 'novoucher') $w[] = "a.status='active' AND NOT EXISTS (SELECT 1 FROM acc_voucher_item vi JOIN acc_voucher v ON v.voucher_id=vi.voucher_id AND v.status<>'void' WHERE vi.src_type='APA' AND vi.src_id=a.allow_id)";
    $where = implode(' AND ', $w);
    $per = max(5, min(100, (int)($f['per_page'] ?? 20)));
    $page = max(1, (int)($f['page'] ?? 1));
    $st = $db->prepare("SELECT COUNT(*), COALESCE(SUM(CASE WHEN a.status='active' THEN a.total_amount END),0) FROM acc_ap_allowance a WHERE $where");
    $st->execute($p);
    [$total, $sum] = $st->fetch(PDO::FETCH_NUM);
    $st = $db->prepare("SELECT a.*, (SELECT COUNT(*) FROM acc_ap_allowance_item i WHERE i.allow_id=a.allow_id) item_cnt,
                          (SELECT GROUP_CONCAT(DISTINCT i.src_no ORDER BY i.item_id SEPARATOR '、') FROM acc_ap_allowance_item i WHERE i.allow_id=a.allow_id) src_list,
                          (SELECT v.voucher_no FROM acc_voucher_item vi JOIN acc_voucher v ON v.voucher_id=vi.voucher_id AND v.status<>'void' WHERE vi.src_type='APA' AND vi.src_id=a.allow_id LIMIT 1) voucher_no,
                          (SELECT v.voucher_id FROM acc_voucher_item vi JOIN acc_voucher v ON v.voucher_id=vi.voucher_id AND v.status<>'void' WHERE vi.src_type='APA' AND vi.src_id=a.allow_id LIMIT 1) voucher_id
                        FROM acc_ap_allowance a WHERE $where ORDER BY a.allow_date DESC, a.allow_id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
    $st->execute($p);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    // 折讓開立時還沒有廠商發票：之後對帳單登錄了發票，就依來源單據所在對帳單自動帶出（單一發票→寫回；多張→先顯示第一張供參考）
    foreach ($rows as &$r) {
        if ($r['status'] !== 'active' || trim((string)$r['vendor_inv_no']) !== '') continue;
        $iq = $db->prepare("SELECT src_type, src_id, src_date FROM acc_ap_allowance_item WHERE allow_id=?");
        $iq->execute([$r['allow_id']]);
        $its = [];
        foreach ($iq->fetchAll(PDO::FETCH_ASSOC) as $x) $its[] = ['type' => $x['src_type'], 'id' => (int)$x['src_id'], 'date' => $x['src_date']];
        if (!$its) continue;
        $bound = array_values(array_filter(apa_invoice_options($db, (string)$r['maker_id_no'], $its)['list'], fn($o) => !empty($o['bound'])));
        if (!$bound) continue;
        $r['vendor_inv_no'] = $bound[0]['inv_no'];
        if (count($bound) === 1) {
            $db->prepare("UPDATE acc_ap_allowance SET vendor_inv_no=?, vendor_inv_date=COALESCE(vendor_inv_date,?) WHERE allow_id=? AND (vendor_inv_no IS NULL OR vendor_inv_no='')")
               ->execute([$bound[0]['inv_no'], $bound[0]['inv_date'] ?: null, $r['allow_id']]);
        } else {
            $r['vendor_inv_auto'] = 1;
        }
    }
    unset($r);
    return ['rows' => $rows, 'total' => (int)$total, 'sum_total' => (float)$sum, 'page' => $page, 'per_page' => $per];
}

function apa_get(PDO $db, int $id): ?array
{
    apa_ensure_schema($db);
    $st = $db->prepare("SELECT * FROM acc_ap_allowance WHERE allow_id=?"); $st->execute([$id]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if (!$a) return null;
    $st = $db->prepare("SELECT * FROM acc_ap_allowance_item WHERE allow_id=? ORDER BY item_id"); $st->execute([$id]);
    $a['items'] = $st->fetchAll(PDO::FETCH_ASSOC);
    $a['voucher'] = apa_voucher_of($db, $id);
    return $a;
}

function apa_set_no(PDO $db, int $id, string $no, ?array $user): array
{
    $no = trim($no);
    if ($no === '' || mb_strlen($no) > 60) return ['success' => false, 'message' => '證明單號碼不可空白，且不可超過 60 字'];
    $st = $db->prepare("SELECT status, maker_name FROM acc_ap_allowance WHERE allow_id=?"); $st->execute([$id]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if (!$a) return ['success' => false, 'message' => '找不到折讓單'];
    if ($a['status'] === 'void') return ['success' => false, 'message' => '此折讓單已作廢'];
    $st = $db->prepare("SELECT allow_id FROM acc_ap_allowance WHERE allow_no=? AND status='active' AND allow_id<>? LIMIT 1"); $st->execute([$no, $id]);
    if ($st->fetchColumn()) return ['success' => false, 'message' => "證明單號碼「{$no}」已被另一張應付折讓單使用"];
    $db->prepare("UPDATE acc_ap_allowance SET allow_no=?, modified_by_name=?, modified_at=NOW() WHERE allow_id=?")->execute([$no, $user ? $user['user_cname'] : null, $id]);
    acc_audit($db, 'ACC_AP_ALLOWANCE', 'acc_ap_allowance', $id, $a['maker_name'], ['allow_no' => $no], null, $user);
    return ['success' => true, 'message' => '已儲存證明單號碼'];
}

function apa_void(PDO $db, int $id, string $reason, ?array $user): array
{
    $reason = trim($reason);
    if ($reason === '') return ['success' => false, 'message' => '請填寫作廢原因'];
    $st = $db->prepare("SELECT status, maker_name FROM acc_ap_allowance WHERE allow_id=?"); $st->execute([$id]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if (!$a) return ['success' => false, 'message' => '找不到折讓單'];
    if ($a['status'] === 'void') return ['success' => false, 'message' => '此折讓單已經作廢，請重新整理'];
    if ($v = apa_voucher_of($db, $id)) return ['success' => false, 'message' => '此折讓單已開傳票 ' . ($v['voucher_no'] ?: '#' . $v['voucher_id']) . '，請先作廢該傳票'];
    $db->prepare("UPDATE acc_ap_allowance SET status='void', void_reason=?, voided_by_name=?, voided_at=NOW() WHERE allow_id=?")
       ->execute([mb_substr($reason, 0, 200), $user ? $user['user_cname'] : null, $id]);
    acc_audit($db, 'ACC_AP_ALLOWANCE', 'acc_ap_allowance', $id, $a['maker_name'], ['action' => 'void'], $reason, $user);
    return ['success' => true, 'message' => '已作廢，來源單據的折讓量已釋出'];
}

/** 給應付傳票候選用：該廠商該帳款月份「有效且尚未開傳票」的折讓單 */
function apa_voucher_rows(PDO $db, string $makerIdNo, string $bm, array $invNos = []): array
{
    apa_ensure_schema($db);
    // 帳款月份相同，或折讓的廠商發票號碼就是這個月勾選清單裡的發票（折讓可能開在不同月份，但要跟原發票一起開傳票）
    $invNos = array_values(array_unique(array_filter(array_map(fn($x) => strtoupper(trim((string)$x)), $invNos), fn($x) => $x !== '')));
    $or = $invNos ? ' OR UPPER(a.vendor_inv_no) IN (' . implode(',', array_fill(0, count($invNos), '?')) . ')' : '';
    $st = $db->prepare("SELECT a.* FROM acc_ap_allowance a WHERE a.status='active' AND a.maker_id_no=? AND a.sales_amount<>0 AND (a.billing_month=?{$or}) ORDER BY a.allow_date, a.allow_id");
    $st->execute(array_merge([$makerIdNo, $bm], $invNos));
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $q = $db->prepare("SELECT GROUP_CONCAT(src_no ORDER BY item_id SEPARATOR '、') FROM acc_ap_allowance_item WHERE allow_id=?"); $q->execute([$a['allow_id']]);
        $a['src_list'] = (string)$q->fetchColumn();
        $out[] = $a;
    }
    return $out;
}

/**
 * 開折讓時可選的廠商發票：①來源單據所在對帳單登錄的發票（bound=1）②採購單上的發票 ③該廠商其他對帳單的發票。
 * 同時回傳每張發票對應的帳款月份（對帳單的帳款月份）與預設帳款月份。$items＝[{type,id,date}]
 */
function apa_invoice_options(PDO $db, string $mk, array $items): array
{
    apa_ensure_schema($db);
    $list = []; $seen = []; $defBm = '';
    $add = function (string $no, ?string $dt, $amt, string $bm, int $bound, string $via) use (&$list, &$seen) {
        $no = strtoupper(trim($no)); if ($no === '' || isset($seen[$no])) return;
        $seen[$no] = 1; $list[] = ['inv_no' => $no, 'inv_date' => $dt, 'amount' => $amt, 'bm' => $bm, 'bound' => $bound, 'via' => $via];
    };
    $sq = $db->prepare("SELECT DISTINCT s.* FROM acc_recon_line l JOIN acc_recon_sheet s ON s.sheet_id=l.sheet_id
                        WHERE s.side='ap' AND s.party_id=? AND l.src_type=? AND l.src_id=?");
    foreach ($items as $it) {
        $sq->execute([$mk, (string)$it['type'], (int)$it['id']]);
        foreach ($sq->fetchAll(PDO::FETCH_ASSOC) as $sh) {
            if ($defBm === '') $defBm = (string)$sh['billing_month'];
            foreach (acc_sheet_vendor_invs($db, (int)$sh['sheet_id'], $sh) as $v)
                $add((string)$v['inv_no'], $v['inv_date'], $v['amount'], (string)$sh['billing_month'], 1, '對帳單 ' . $sh['billing_month']);
        }
        if ($it['type'] === 'PURC') {
            $q = $db->prepare("SELECT invoice_no, DATE_FORMAT(invoice_date,'%Y-%m-%d') d FROM purchase_request WHERE req_id=?");
            $q->execute([(int)$it['id']]);
            if ($r = $q->fetch(PDO::FETCH_ASSOC)) if (trim((string)$r['invoice_no']) !== '') {
                $dt = $r['d'] ?: ($it['date'] ?? null);
                $add((string)$r['invoice_no'], $dt, null, substr((string)$dt, 0, 7) ?: '', 1, '採購單發票');
            }
        }
    }
    if ($defBm === '' && $items) $defBm = substr((string)($items[0]['date'] ?? ''), 0, 7);
    if ($defBm === '') $defBm = date('Y-m');
    $q = $db->prepare("SELECT * FROM acc_recon_sheet WHERE side='ap' AND party_id=? ORDER BY billing_month DESC LIMIT 12");
    $q->execute([$mk]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $sh)
        foreach (acc_sheet_vendor_invs($db, (int)$sh['sheet_id'], $sh) as $v)
            $add((string)$v['inv_no'], $v['inv_date'], $v['amount'], (string)$sh['billing_month'], 0, '對帳單 ' . $sh['billing_month'] . '（其他）');
    return ['list' => $list, 'default_bm' => $defBm];
}
