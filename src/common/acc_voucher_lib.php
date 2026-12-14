<?php
/**
 * 傳票（請款）— 唯一實作。
 *
 * 一張傳票 ＝ 選定的一批出貨單／退貨單明細（應付側＝加工移轉憑單明細）。
 * 傳票號碼是 ERP 傳票號碼（可建立時先空著、事後補填，補填後不可重複）。
 * 有傳票的明細視為「已做帳（請款）」：金額、數量、料號一律鎖定，
 * 其他功能（ERP 對帳單匯入、對帳底稿調整…）要改之前先用 acc_voucher_src_map() 檢查。
 * 作廢傳票會釋放其明細（可重新開立）。
 */
require_once __DIR__ . '/acc_lib.php';
require_once __DIR__ . '/acc_vch_review_lib.php';

function acc_voucher_ensure(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $db->exec("CREATE TABLE IF NOT EXISTS acc_voucher (
        voucher_id   INT AUTO_INCREMENT PRIMARY KEY,
        voucher_no   VARCHAR(40) NULL COMMENT 'ERP傳票號碼（可事後補填）',
        voucher_date DATE NOT NULL,
        side         VARCHAR(2) NOT NULL DEFAULT 'ar' COMMENT 'ar=應收(客戶) ap=應付(廠商)',
        party_id     VARCHAR(60) NULL,
        party_name   VARCHAR(100) NOT NULL,
        billing_month CHAR(7) NULL,
        total_amount DECIMAL(16,2) NOT NULL DEFAULT 0,
        item_cnt     INT NOT NULL DEFAULT 0,
        note         VARCHAR(300) NULL,
        status       VARCHAR(10) NOT NULL DEFAULT 'open' COMMENT 'open/void',
        void_reason  VARCHAR(200) NULL,
        created_by   VARCHAR(30) NULL,
        created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        modified_by  VARCHAR(30) NULL,
        modified_at  DATETIME NULL,
        UNIQUE KEY uk_vno (voucher_no),
        KEY idx_party (party_name), KEY idx_bm (billing_month), KEY idx_date (voucher_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='傳票（請款）'");
    $have = [];
    foreach ($db->query("SHOW COLUMNS FROM acc_voucher")->fetchAll(PDO::FETCH_ASSOC) as $c) $have[$c['Field']] = 1;
    if (!isset($have['sign_json']))
        $db->exec("ALTER TABLE acc_voucher ADD COLUMN sign_json TEXT NULL COMMENT '簽章欄位（核准／會計／覆核／出納／登帳）JSON'");
    if (!isset($have['void_items_json']))
        $db->exec("ALTER TABLE acc_voucher ADD COLUMN void_items_json MEDIUMTEXT NULL COMMENT '作廢當下的明細快照（作廢後明細釋放，保留紀錄）'");
    if (!isset($have['kind']))
        $db->exec("ALTER TABLE acc_voucher ADD COLUMN kind VARCHAR(8) NOT NULL DEFAULT 'doc' COMMENT 'doc=依出貨/退貨/採購單據 order=訂單預收 free=無單據'");
    $db->exec("CREATE TABLE IF NOT EXISTS acc_voucher_order (
        id INT AUTO_INCREMENT PRIMARY KEY,
        voucher_id INT NOT NULL,
        order_id INT NOT NULL,
        order_no VARCHAR(30) NULL,
        c_order VARCHAR(60) NULL,
        client_id VARCHAR(30) NULL,
        client_name VARCHAR(60) NULL,
        part_no VARCHAR(60) NULL,
        amount DECIMAL(16,2) NULL COMMENT '此訂單分得的預收金額（一張傳票可含多張訂單）',
        KEY idx_v (voucher_id), KEY idx_o (order_id),
        CONSTRAINT fk_vorder FOREIGN KEY (voucher_id) REFERENCES acc_voucher(voucher_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='訂單預收傳票對應的訂單'");
    $vo = []; foreach ($db->query("SHOW COLUMNS FROM acc_voucher_order")->fetchAll(PDO::FETCH_ASSOC) as $c) $vo[$c['Field']] = 1;
    if (!isset($vo['amount'])) $db->exec("ALTER TABLE acc_voucher_order ADD COLUMN amount DECIMAL(16,2) NULL COMMENT '此訂單分得的預收金額（一張傳票可含多張訂單）'");
    $ix = $db->query("SHOW INDEX FROM acc_voucher_order WHERE Key_name='uk_v'")->fetch();
    if ($ix) { try { $db->exec("ALTER TABLE acc_voucher_order ADD KEY idx_v (voucher_id)"); } catch (Throwable $e) {} $db->exec("ALTER TABLE acc_voucher_order DROP INDEX uk_v"); }
    $db->exec("CREATE TABLE IF NOT EXISTS acc_voucher_prepay_use (
        id INT AUTO_INCREMENT PRIMARY KEY,
        voucher_id INT NOT NULL,
        order_id INT NOT NULL,
        amount DECIMAL(16,2) NOT NULL DEFAULT 0,
        KEY idx_v (voucher_id), KEY idx_o (order_id),
        CONSTRAINT fk_vppuse FOREIGN KEY (voucher_id) REFERENCES acc_voucher(voucher_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='出貨傳票沖用訂單預收的金額'");
    $db->exec("CREATE TABLE IF NOT EXISTS acc_account (
        code   VARCHAR(12) NOT NULL PRIMARY KEY,
        name   VARCHAR(60) NOT NULL,
        active TINYINT NOT NULL DEFAULT 1
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='會計科目（借貸方向由代號首碼判定）'");
    $db->exec("CREATE TABLE IF NOT EXISTS acc_voucher_line (
        line_id    INT AUTO_INCREMENT PRIMARY KEY,
        voucher_id INT NOT NULL,
        seq        INT NOT NULL DEFAULT 0,
        code       VARCHAR(12) NOT NULL,
        name       VARCHAR(60) NOT NULL,
        side       CHAR(1) NOT NULL COMMENT 'D借方 C貸方',
        amount     DECIMAL(16,2) NOT NULL DEFAULT 0,
        is_auto    TINYINT NOT NULL DEFAULT 1,
        memo       VARCHAR(100) NULL,
        KEY idx_v (voucher_id),
        CONSTRAINT fk_voucher_line FOREIGN KEY (voucher_id) REFERENCES acc_voucher(voucher_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='傳票分錄（會計科目）'");
    // 科目分類（資產負債表／損益表用）：代號前兩碼；1~3 開頭＝資產負債表、4~9 開頭＝損益表
    $db->exec("CREATE TABLE IF NOT EXISTS acc_account_category (
        code VARCHAR(4) NOT NULL PRIMARY KEY,
        name VARCHAR(60) NOT NULL,
        note VARCHAR(200) NULL,
        sort_order INT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='會計科目分類（前兩碼）'");
    $acols = [];
    foreach ($db->query("SHOW COLUMNS FROM acc_account")->fetchAll(PDO::FETCH_ASSOC) as $c) $acols[$c['Field']] = 1;
    foreach (['category'    => "VARCHAR(4) NULL COMMENT '類別（acc_account_category.code）'",
              'summary'     => "VARCHAR(200) NULL COMMENT '彙總摘要'",
              'parent_code' => "VARCHAR(12) NULL COMMENT '所屬科目'",
              'note'        => "VARCHAR(200) NULL COMMENT '備註'"] as $col => $def)
        if (!isset($acols[$col])) $db->exec("ALTER TABLE acc_account ADD COLUMN $col $def");
    foreach (acc_vch_acct_defaults() as $d)
        $db->prepare("INSERT IGNORE INTO acc_account (code, name) VALUES (?,?)")->execute([$d[0], $d[1]]);
    $db->exec("CREATE TABLE IF NOT EXISTS acc_voucher_item (
        item_id    INT AUTO_INCREMENT PRIMARY KEY,
        voucher_id INT NOT NULL,
        src_type   VARCHAR(8) NOT NULL COMMENT 'IS/IR/TLOG…',
        src_id     INT NOT NULL,
        src_no     VARCHAR(40) NULL,
        src_date   DATE NULL,
        product_id VARCHAR(80) NULL,
        spec       VARCHAR(200) NULL,
        qty        DECIMAL(14,4) NOT NULL DEFAULT 0,
        unit_price DECIMAL(14,4) NOT NULL DEFAULT 0,
        amount     DECIMAL(16,2) NOT NULL DEFAULT 0,
        UNIQUE KEY uk_src (src_type, src_id),
        KEY idx_v (voucher_id), KEY idx_no (src_no),
        CONSTRAINT fk_voucher_item FOREIGN KEY (voucher_id) REFERENCES acc_voucher(voucher_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='傳票明細'");
}

/** 已被「未作廢傳票」佔用的來源：'IS-123' => [voucher_id, voucher_no, voucher_date] */
function acc_voucher_src_map(PDO $db): array
{
    // 唯讀批次情境（待開清單）可開 $GLOBALS['acc_map_cache_on']，同一請求只讀一次
    if (!empty($GLOBALS['acc_map_cache_on']) && isset($GLOBALS['acc_vsm_cache'])) return $GLOBALS['acc_vsm_cache'];
    acc_voucher_ensure($db);
    $m = [];
    $st = $db->query("SELECT i.src_type, i.src_id, v.voucher_id, v.voucher_no, v.voucher_date
                      FROM acc_voucher_item i JOIN acc_voucher v ON v.voucher_id=i.voucher_id
                      WHERE v.status<>'void'");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
        $m[strtoupper($r['src_type']) . '-' . (int)$r['src_id']] = [
            'voucher_id' => (int)$r['voucher_id'], 'voucher_no' => $r['voucher_no'], 'voucher_date' => $r['voucher_date']];
    if (!empty($GLOBALS['acc_map_cache_on'])) $GLOBALS['acc_vsm_cache'] = $m;
    return $m;
}

/** 某一筆來源有沒有被傳票鎖住；有就回傳票資訊 */
function acc_voucher_locked(PDO $db, string $srcType, int $srcId): ?array
{
    acc_voucher_ensure($db);
    $st = $db->prepare("SELECT v.voucher_id, v.voucher_no, v.voucher_date
                        FROM acc_voucher_item i JOIN acc_voucher v ON v.voucher_id=i.voucher_id
                        WHERE i.src_type=? AND i.src_id=? AND v.status<>'void' LIMIT 1");
    $st->execute([strtoupper($srcType), $srcId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** 某客戶／廠商某帳款月份可開傳票的明細（已被傳票佔用的標 locked，仍列出供查看） */
/** 廠商主檔的折讓%（廠商折給我們的）；只用於傳票上提示是否需開立折讓單，不強制。欄位尚未建立或查不到回 0 */
function acc_vch_vendor_allow_pct(PDO $db, string $partyId): float
{
    if ($partyId === '') return 0.0;
    try {
        $q = $db->prepare("SELECT allowance_pct FROM maker_list WHERE maker_id_no=? OR maker_id=? ORDER BY (maker_id_no=?) DESC LIMIT 1");
        $q->execute([$partyId, $partyId, $partyId]);
        return (float)($q->fetchColumn() ?: 0);
    } catch (Throwable $e) { return 0.0; }
}

function acc_voucher_candidates(PDO $db, string $side, string $partyId, string $bm, string $docNo = ''): array
{
    $side = ($side === 'ap') ? 'ap' : 'ar';
    $b = acc_sheet_build($db, $side, $partyId, $bm);
    /* 這個對象這個月若有「已確認鎖帳」的對帳單，只列對帳單裡有的憑證（出貨＋退貨），
       與發票開立所用的資料一致；沒有鎖帳的對帳單才用來源憑證。金額 0 的不開傳票。 */
    $cs = acc_sheet_get($db, $side, $partyId, $bm);
    if ($docNo === '' && $cs && ($cs['status'] ?? '') === 'confirmed') {   // 指定單號（單筆開立）時不受鎖帳對帳單範圍限制
        $in = [];
        foreach ($cs['lines'] as $sl) if ((int)$sl['src_id'] > 0) $in[strtoupper((string)$sl['src_type']) . '-' . (int)$sl['src_id']] = true;
        // 以鎖帳對帳單上的明細為準（對帳區間可能延到次月，帶入依結帳日屬於別月的單，重建的來源憑證不含這些）
        $keep = [];
        foreach ($b['lines'] as $l) $keep[strtoupper($l['src_type']) . '-' . (int)$l['src_id']] = $l;
        $nl = [];
        foreach ($cs['lines'] as $sl) {
            $k = strtoupper((string)$sl['src_type']) . '-' . (int)$sl['src_id'];
            if (!isset($in[$k])) continue;
            $nl[] = $keep[$k] ?? $sl;
            unset($in[$k]);     // 同一憑證在底稿出現多列時只取一次
        }
        // 鎖帳後才補開進本月發票的憑證（不在對帳單上）也要列出，否則同一張發票只能開出一部分傳票
        if ($side === 'ar') {
            $have = [];
            foreach ($nl as $x) $have[strtoupper((string)$x['src_type']) . '-' . (int)$x['src_id']] = true;
            $q = $db->prepare("SELECT ii.src_type, ii.src_id FROM acc_invoice_item ii JOIN acc_invoice i ON i.invoice_id=ii.invoice_id
                               WHERE i.status<>'void' AND i.billing_month=? AND i.customer_name=?");
            $q->execute([$bm, (string)$b['party_name']]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $k = strtoupper((string)$r['src_type']) . '-' . (int)$r['src_id'];
                if (!isset($have[$k]) && isset($keep[$k])) { $nl[] = $keep[$k]; $have[$k] = true; }
            }
        }
        $b['lines'] = $nl;
    }
    // 無單據發票（MAN）的明細不在對帳單／來源憑證裡，另外併入，才能跟其他發票一起開同一張傳票
    if ($side === 'ar' && $docNo === '') {
        $have = [];
        foreach ($b['lines'] as $l) $have[strtoupper((string)$l['src_type']) . '-' . (int)$l['src_id']] = true;
        $q = $db->prepare("SELECT ii.* FROM acc_invoice_item ii JOIN acc_invoice i ON i.invoice_id=ii.invoice_id
                           WHERE ii.src_type='MAN' AND i.status<>'void' AND i.billing_month=? AND i.customer_name=? ORDER BY ii.item_id");
        $q->execute([$bm, (string)$b['party_name']]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = 'MAN-' . (int)$r['src_id'];
            if (isset($have[$k])) continue;
            $b['lines'][] = ['src_type' => 'MAN', 'src_id' => (int)$r['src_id'], 'doc_no' => '無單據' . ($r['src_no'] !== '' && $r['src_no'] !== null ? ' ' . $r['src_no'] : ''),
                             'doc_date' => $r['src_date'], 'product_id' => '', 'spec' => $r['spec'],
                             'orig_qty' => (float)$r['qty'], 'orig_price' => (float)$r['unit_price'], 'orig_amount' => (float)$r['amount']];
        }
    }
    // 應付折讓單（進項折讓）：以負數明細併入，可單筆勾選是否列入，也可單獨只勾折讓開傳票
    if ($side === 'ap' && $docNo === '') {
        require_once __DIR__ . '/acc_ap_allowance_lib.php';
        $vin = [];
        if ($cs) foreach (($cs['vendor_invs'] ?? []) as $v) $vin[] = (string)$v['inv_no'];
        if ($cs && !empty($cs['vendor_inv_no'])) $vin[] = (string)$cs['vendor_inv_no'];
        foreach (apa_voucher_rows($db, $partyId, $bm, $vin) as $a) {
            $b['lines'][] = ['src_type' => 'APA', 'src_id' => (int)$a['allow_id'],
                             'apa_tax' => (float)$a['tax_amount'], 'apa_inv' => (string)$a['vendor_inv_no'],
                             'doc_no' => '折讓' . ($a['allow_no'] ? ' ' . $a['allow_no'] : ' #' . $a['allow_id']),
                             'doc_date' => $a['allow_date'], 'product_id' => '',
                             'spec' => '進項折讓 ' . $a['src_list'] . ($a['vendor_inv_no'] ? '（發票 ' . $a['vendor_inv_no'] . '）' : ''),
                             'orig_qty' => 1, 'orig_price' => -(float)$a['sales_amount'], 'orig_amount' => -(float)$a['sales_amount']];
        }
    }
    $b['lines'] = array_values(array_filter($b['lines'], fn($l) => abs((float)$l['orig_amount']) >= 0.0001));
    if ($docNo !== '') $b['lines'] = array_values(array_filter($b['lines'], fn($l) => strtoupper((string)$l['doc_no']) === strtoupper($docNo)));
    $vmap = acc_voucher_src_map($db);
    $imap = ($side === 'ar') ? acc_invoiced_src_map($db) : [];
    // 應付：廠商開來的發票號碼登錄在鎖帳對帳單上，整張對帳單的明細都帶這個號碼
    $vinv = ($side === 'ap' && $cs && !empty($cs['vendor_inv_no'])) ? (string)$cs['vendor_inv_no'] : null;
    $items = [];
    // 應付：採購單（PURC）稅別不是應稅者（代購、免稅）預設不計進項稅額；J 移轉憑單一律應稅。確認傳票時可逐筆改
    $taxFreeReq = [];
    if ($side === 'ap') {
        $rid = [];
        foreach ($b['lines'] as $l) if (strtoupper((string)$l['src_type']) === 'PURC') $rid[] = (int)$l['src_id'];
        if ($rid) {
            $q = $db->prepare("SELECT req_id, tax_type FROM purchase_request WHERE req_id IN (" . implode(',', array_fill(0, count($rid), '?')) . ")");
            $q->execute($rid);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $taxFreeReq[(int)$r['req_id']] = ((string)$r['tax_type'] !== 'taxable');
        }
    }
    // 應付：移轉單（J 單）的製程（process_no／製程大類），傳票自動依「加工費科目與製程對應」分類
    $procMap = [];
    if ($side === 'ap') {
        $tid = [];
        foreach ($b['lines'] as $l) if (strtoupper((string)$l['src_type']) === 'TLOG') $tid[] = (int)$l['src_id'];
        if ($tid) {
            $q = $db->prepare("SELECT t.transfer_id, MAX(bi.process_no) AS pno, MAX(pn.process_type_id) AS ptype, MAX(pn.ProcessName) AS pname
                FROM bom_ing_transfer_log t
                LEFT JOIN bom_ing bi ON bi.bom = t.bom AND bi.bom_sn = t.bom_sn
                LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
                WHERE t.transfer_id IN (" . implode(',', array_fill(0, count($tid), '?')) . ") GROUP BY t.transfer_id");
            $q->execute($tid);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $procMap[(int)$r['transfer_id']] = $r;
        }
    }
    foreach ($b['lines'] as $l) {
        $k = strtoupper($l['src_type']) . '-' . (int)$l['src_id'];
        $isApa = (strtoupper((string)$l['src_type']) === 'APA');
        $pm = (strtoupper((string)$l['src_type']) === 'TLOG') ? ($procMap[(int)$l['src_id']] ?? null) : null;
        $items[] = [
            'proc_no' => $pm ? (int)$pm['pno'] : 0, 'proc_type' => $pm ? (int)$pm['ptype'] : 0, 'proc_name' => $pm ? (string)$pm['pname'] : '',
            'apa_tax' => $isApa ? (float)($l['apa_tax'] ?? 0) : 0,
            'tax_free' => (strtoupper((string)$l['src_type']) === 'PURC' && !empty($taxFreeReq[(int)$l['src_id']])) ? 1 : 0,
            'src_type' => $l['src_type'], 'src_id' => (int)$l['src_id'], 'src_no' => $l['doc_no'], 'src_date' => $l['doc_date'],
            'product_id' => $l['product_id'], 'spec' => $l['spec'], 'qty' => (float)$l['orig_qty'],
            'unit_price' => (float)$l['orig_price'], 'amount' => (float)$l['orig_amount'],
            'voucher_no' => isset($vmap[$k]) ? (string)$vmap[$k]['voucher_no'] : null,
            'voucher_id' => $vmap[$k]['voucher_id'] ?? null,
            'locked' => isset($vmap[$k]),
            'invoice_no' => $isApa ? (trim((string)($l['apa_inv'] ?? '')) !== '' ? (string)$l['apa_inv'] : $vinv) : ($imap[$k]['invoice_no'] ?? $vinv),
            'invoiced' => isset($imap[$k]),
            'invoice_id' => isset($imap[$k]) && ($imap[$k]['doc_type'] ?? 'INVOICE') === 'INVOICE' ? (int)$imap[$k]['invoice_id'] : 0,
            'inv_total' => isset($imap[$k]) ? $imap[$k]['total'] : 0,
            'inv_tax' => isset($imap[$k]) ? $imap[$k]['tax'] : 0,
            'inv_disc' => isset($imap[$k]) ? ($imap[$k]['disc'] ?? 0) : 0,   // 發票實際折扣金額（依發票的折扣計算方式）
        ];
    }
    // 應付對帳單登錄多張發票（含稅金額）：依金額把每筆明細對應到各自的發票（單筆相符，或幾筆加總相符）
    if ($side === 'ap' && $cs && ($cs['status'] ?? '') === 'confirmed') {
        $vis = $cs['vendor_invs'] ?? [];
        if (count($vis) > 1 && !array_filter($vis, fn($v) => $v['amount'] === null)) {
            $map = acc_vch_assign_vinv($items, $vis, acc_tax_rate($db));
            foreach ($items as $i => &$it) {
                if (strtoupper((string)$it['src_type']) === 'APA') continue;
                $it['invoice_no'] = $map[$i] ?? null;
            }
            unset($it);
        }
    }
    $dp = ($side === 'ar') ? acc_disc_pct_of(acc_customer_of_name($db, $partyId)) : 0.0;
    return ['party_name' => $b['party_name'], 'items' => $items, 'disc_pct' => $dp,
            'allow_pct' => ($side === 'ap') ? acc_vch_vendor_allow_pct($db, $partyId) : 0.0,
            'vinv_gross' => ($side === 'ap') ? (object)acc_vch_vinv_gross($db, $partyId, $bm) : (object)[]];
}

/** 應收：同一客戶「其他帳款月份」已開發票、尚未開傳票的明細（依發票勾選時跨月合開一張傳票用） */
function acc_voucher_other_month_items(PDO $db, string $partyId, string $bm): array
{
    $b = acc_sheet_build($db, 'ar', $partyId, $bm);
    // 發票的帳款月份未必等於明細的帳款月份（例：5 月的出貨併進 6 月發票），所以除了發票上的月份，
    // 也往前一個月找；只查「這個月之前後」附近的月份，避免每次都掃全部月份
    $q = $db->prepare("SELECT DISTINCT billing_month FROM acc_invoice WHERE status<>'void' AND customer_name=? AND billing_month IS NOT NULL ORDER BY billing_month");
    $q->execute([(string)$b['party_name']]);
    $months = [];
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $m) {
        if (!preg_match('/^(\d{4})-(\d{2})$/', (string)$m, $mm)) continue;
        $months[(string)$m] = 1;
        $months[date('Y-m', mktime(0, 0, 0, (int)$mm[2] - 1, 1, (int)$mm[1]))] = 1;
    }
    unset($months[$bm]);
    ksort($months);
    $out = [];
    foreach (array_keys($months) as $m) {
        if (!preg_match('/^\d{4}-\d{2}$/', (string)$m)) continue;
        $c = acc_voucher_candidates($db, 'ar', $partyId, (string)$m);
        foreach ($c['items'] as $it) {
            if ($it['locked'] || !$it['invoiced']) continue;
            $it['bm'] = (string)$m;
            $out[] = $it;
        }
    }
    return $out;
}

/**
 * 把應付明細對應到對帳單登錄的各張廠商發票（發票金額為含稅）。
 * 依發票順序：先找「單筆未稅×(1+稅率) 等於發票含稅金額」的明細，找不到再找「幾筆未稅加總相符」的組合（明細 ≤16 筆）。
 * 回 [明細索引 => 發票號碼]；對不到的不設定。
 */
function acc_vch_assign_vinv(array $items, array $vis, float $rate): array
{
    $cand = [];
    foreach ($items as $i => $it) if (strtoupper((string)$it['src_type']) !== 'APA' && (float)$it['amount'] > 0) $cand[] = $i;
    $map = []; $tol = 1.01;
    $gross = fn(float $net) => $net * (1 + $rate);
    foreach ($vis as $v) {   // 單筆相符
        foreach ($cand as $i) {
            if (isset($map[$i])) continue;
            if (abs($gross((float)$items[$i]['amount']) - (float)$v['amount']) <= $tol || abs((float)$items[$i]['amount'] - (float)$v['amount']) <= 0.01) { $map[$i] = (string)$v['inv_no']; break; }
        }
    }
    $done = []; foreach ($map as $no) $done[$no] = true;
    foreach ($vis as $v) {   // 組合相符
        if (isset($done[(string)$v['inv_no']])) continue;
        $rest = array_values(array_filter($cand, fn($i) => !isset($map[$i])));
        $n = count($rest); if ($n < 2 || $n > 16) continue;
        for ($m = 1; $m < (1 << $n); $m++) {
            $s = 0.0; for ($b = 0; $b < $n; $b++) if ($m & (1 << $b)) $s += (float)$items[$rest[$b]]['amount'];
            if (abs($gross($s) - (float)$v['amount']) <= $tol) {
                for ($b = 0; $b < $n; $b++) if ($m & (1 << $b)) $map[$rest[$b]] = (string)$v['inv_no'];
                break;
            }
        }
    }
    // 其餘發票（單筆、組合都對不上）：依單據日期、發票日期由早到晚，累計含稅金額填滿一張再換下一張
    $done = []; foreach ($map as $no) $done[$no] = true;
    $left = array_values(array_filter($vis, fn($v) => !isset($done[(string)$v['inv_no']])));
    if ($left) {
        usort($left, fn($a, $b) => strcmp((string)$a['inv_date'], (string)$b['inv_date']));
        $rest = [];
        foreach ($items as $i => $it) if (strtoupper((string)$it['src_type']) !== 'APA' && !isset($map[$i])) $rest[] = $i;
        usort($rest, fn($a, $b) => strcmp((string)$items[$a]['src_date'], (string)$items[$b]['src_date']) ?: ((int)$items[$a]['src_id'] <=> (int)$items[$b]['src_id']));
        // 先試「未稅金額剛好湊出每張發票」的精確分配（同價格選單據日期較早的歸前面的發票）
        $part = acc_vch_net_partition($items, $rest, $left, $rate);
        if ($part !== null) { foreach ($part as $i => $no) $map[$i] = $no; return $map; }
        $vi = 0; $cum = 0.0; $last = count($left) - 1;
        foreach ($rest as $i) {
            $g = $gross((float)$items[$i]['amount']);
            if ($vi < $last && $cum > 0) {
                $tgt = (float)$left[$vi]['amount'];
                if ($cum >= $tgt - $tol || abs($cum - $tgt) < abs($cum + $g - $tgt)) { $vi++; $cum = 0.0; }
            }
            $map[$i] = (string)$left[$vi]['inv_no'];
            $cum += $g;
        }
    }
    return $map;
}

/** 已確認對帳單登錄的廠商發票（含稅金額都有填才算）：[發票號碼 => 含稅金額]；沒有或不完整回空陣列 */
function acc_vch_vinv_gross(PDO $db, string $partyId, string $bm): array
{
    $cs = acc_sheet_get($db, 'ap', $partyId, $bm);
    if (!$cs || ($cs['status'] ?? '') !== 'confirmed') return [];
    $out = [];
    foreach (($cs['vendor_invs'] ?? []) as $v) { if ($v['amount'] === null) return []; $out[strtoupper((string)$v['inv_no'])] = (float)$v['amount']; }
    return count($out) > 1 ? $out : [];
}

/**
 * 以未稅金額精確分配：把 $rest 這些明細分成幾組，每組未稅合計＝該張發票未稅金額（含稅金額÷(1+稅率) 四捨五入）。
 * 發票依日期先後、每張盡量取單據日期較早的明細；最後一張收剩下的，合計須吻合（±1）。找不到精確解回 null。
 */
function acc_vch_net_partition(array $items, array $rest, array $invs, float $rate): ?array
{
    if (!extension_loaded('gmp') || !$rest || !$invs || count($rest) > 400) return null;
    $amt = []; $lo = 0; $hi = 0;
    foreach ($rest as $k => $i) { $a = (int)round((float)$items[$i]['amount']); $amt[$k] = $a; if ($a < 0) $lo += $a; else $hi += $a; }
    if ($hi - $lo > 3000000) return null;
    $tgt = [];
    foreach ($invs as $v) { if ($v['amount'] === null) return null; $tgt[] = (int)round((float)$v['amount'] / (1 + $rate)); }
    if (abs(array_sum($tgt) - array_sum($amt)) > 1) return null;
    $out = []; $left = array_keys($rest);   // 以 $rest 的索引 k 運算
    $m = count($invs);
    for ($vi = 0; $vi < $m - 1; $vi++) {
        $n = count($left);
        $reach = array_fill(0, $n + 1, null);
        $reach[$n] = gmp_init(1) << (0 - $lo);
        for ($p = $n - 1; $p >= 0; $p--) {
            $a = $amt[$left[$p]]; $r = $reach[$p + 1];
            $reach[$p] = $a >= 0 ? ($r | ($r << $a)) : ($r | ($r >> (-$a)));
        }
        $t = null;
        foreach ([0, -1, 1] as $d) { $c = $tgt[$vi] + $d; if ($c - $lo >= 0 && gmp_testbit($reach[0], $c - $lo)) { $t = $c; break; } }
        if ($t === null) return null;
        $pick = [];
        for ($p = 0; $p < $n; $p++) {
            $a = $amt[$left[$p]]; $nt = $t - $a;
            if ($nt - $lo >= 0 && gmp_testbit($reach[$p + 1], $nt - $lo)) { $pick[$p] = true; $t = $nt; }
        }
        if ($t !== 0) return null;
        $nl = [];
        foreach ($left as $p => $k) { if (isset($pick[$p])) $out[$rest[$k]] = (string)$invs[$vi]['inv_no']; else $nl[] = $k; }
        $left = $nl;
    }
    $s = 0; foreach ($left as $k) $s += $amt[$k];
    if (abs($s - $tgt[$m - 1]) > 1) return null;
    foreach ($left as $k) $out[$rest[$k]] = (string)$invs[$m - 1]['inv_no'];
    return $out;
}

/** 建立傳票。$sel＝[{src_type,src_id}]；明細內容一律以當下資料庫重算，不信前端金額 */
function acc_voucher_create(PDO $db, string $side, string $partyId, string $bm, string $date, ?string $no,
                            string $note, array $sel, string $userName, array $extra = [], string $rounding = 'none', array $expChoice = [], array $autoOvr = [], string $docNo = '', array $taxFree = [], string $apMode = 'auto', string $apaMode = 'merge', string $retMode = 'merge'): array
{
    acc_voucher_ensure($db);   // DDL 在交易外
    if (!in_array($apMode, ['auto', 'merge', 'split'], true)) $apMode = 'auto';
    if (!in_array($rounding, ['none', 'round', 'floor'], true)) $rounding = 'none';
    $side = ($side === 'ap') ? 'ap' : 'ar';
    if (!preg_match('/^\d{4}-\d{2}$/', $bm)) return ['success' => false, 'message' => '帳款月份格式錯誤'];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) return ['success' => false, 'message' => '傳票日期格式錯誤'];
    $no = acc_vch_no_normalize((string)$no, $date);
    // 開立前一定要先有傳票號碼與日期，號碼格式與日期一致性都要符合
    if ($no === '') return ['success' => false, 'message' => '請先填 ERP 傳票號碼再開立傳票'];
    [$noErr, $noDate] = acc_vch_no_check($no);
    if ($noErr) return ['success' => false, 'message' => $noErr];
    if ($noDate !== $date) return ['success' => false, 'message' => '傳票號碼裡的日期（' . $noDate . '）與傳票日期（' . $date . '）不一致'];
    if (!$sel) return ['success' => false, 'message' => '沒有選取明細'];

    $cand = acc_voucher_candidates($db, $side, $partyId, $bm, $docNo);
    if ($side === 'ar' && $docNo === '') {   // 跨月合開：併入同客戶其他帳款月份已開發票的明細
        $have = [];
        foreach ($cand['items'] as $it) $have[strtoupper($it['src_type']) . '-' . $it['src_id']] = true;
        foreach (acc_voucher_other_month_items($db, $partyId, $bm) as $it) {
            $k = strtoupper($it['src_type']) . '-' . $it['src_id'];
            if (!isset($have[$k])) { $cand['items'][] = $it; $have[$k] = true; }
        }
    }
    $by = [];
    foreach ($cand['items'] as $it) $by[strtoupper($it['src_type']) . '-' . $it['src_id']] = $it;
    $pick = []; $skip = [];
    foreach ($sel as $s) {
        $k = strtoupper((string)($s['src_type'] ?? '')) . '-' . (int)($s['src_id'] ?? 0);
        if (!isset($by[$k])) { $skip[] = $k . '：不在此帳款月份'; continue; }
        if ($by[$k]['locked']) { $skip[] = ($by[$k]['src_no']) . '：已有傳票 ' . $by[$k]['voucher_no']; continue; }
        $pick[$k] = $by[$k];
    }
    if (!$pick) return ['success' => false, 'message' => '沒有可開傳票的明細' . ($skip ? '（' . implode('；', $skip) . '）' : '')];
    // 應收：傳票金額以整張發票計，所以勾到發票其中一筆時，同一張發票的其餘明細一併帶入，傳票明細才與發票一致
    if ($side === 'ar') {
        $invIds = [];
        foreach ($pick as $it) { $iid = (int)($it['invoice_id'] ?? 0); if ($iid > 0) $invIds[$iid] = true; }
        if ($invIds) {
            foreach ($by as $k => $it) {
                if (isset($pick[$k]) || $it['locked']) continue;
                if (isset($invIds[(int)($it['invoice_id'] ?? 0)])) $pick[$k] = $it;
            }
        }
    }
    if ($no !== '') {
        $q = $db->prepare("SELECT voucher_id FROM acc_voucher WHERE voucher_no=? LIMIT 1");
        $q->execute([$no]);
        if ($q->fetchColumn()) return ['success' => false, 'message' => '傳票號碼 ' . $no . ' 已存在'];
    }
    $total = 0.0;
    foreach ($pick as $it) $total += $it['amount'];
    // 出貨（正）與退貨（負）分開加總，分錄不互抵；小數處理（確認傳票時選）對兩邊各自做
    $shipT = 0.0; $retT = 0.0;
    foreach ($pick as $it) { if ($it['amount'] >= 0) $shipT += $it['amount']; else $retT += -$it['amount']; }
    $shipT = round($shipT, 2); $retT = round($retT, 2);
    $rf = function (float $v) use ($rounding): float {
        if ($rounding === 'round') return round($v, 0, PHP_ROUND_HALF_UP);
        if ($rounding === 'floor') return floor($v + 1e-9);
        return round($v, 0, PHP_ROUND_HALF_UP);   // 不處理也一律逐列四捨五入，傳票金額不留小數
    };
    $shipT = $rf($shipT); $retT = $rf($retT);
    $total = round($shipT - $retT, 2);
    // 應收：客戶接受扣%且主檔有折扣百分比時，折扣＝（出貨－退貨）未稅淨額 × ?%，借「銷貨折讓」，傳票金額為折扣後
    $discPct = 0.0; $discAmt = 0.0; $invGroups = null;
    if ($side === 'ar') {
        $discPct = acc_disc_pct_of(acc_customer_of_name($db, $partyId));
        $discAmt = acc_disc_amount($total, $discPct);
        if ($discAmt <= 0) $discPct = 0.0;
        // 明細涉及多張發票：每張發票各列一筆應收帳款（備註發票號碼），收入／退回／稅額仍合計
        $gs = [];
        foreach ($pick as $it) {
            $iid = (int)($it['invoice_id'] ?? 0);
            $gk = $iid > 0 ? 'I' . $iid : trim((string)($it['invoice_no'] ?? ''));
            if (!isset($gs[$gk])) $gs[$gk] = ['inv' => trim((string)($it['invoice_no'] ?? '')), 'ship' => 0.0, 'ret' => 0.0, 'man' => false,
                'inv_tot' => ($iid > 0 && (float)$it['inv_total'] > 0) ? (float)round((float)$it['inv_total']) : 0.0,
                'inv_tax' => ($iid > 0 && (float)$it['inv_total'] > 0) ? (float)round((float)$it['inv_tax']) : 0.0,
                'inv_disc' => ($iid > 0 && (float)$it['inv_total'] > 0) ? (float)round((float)($it['inv_disc'] ?? 0)) : 0.0];
            if ($it['amount'] >= 0) $gs[$gk]['ship'] += $it['amount']; else { $gs[$gk]['ret'] += -$it['amount']; $gs[$gk]['rets'][] = ['no' => (string)$it['src_no'], 'amt' => -$it['amount']]; }
            if (strtoupper((string)($it['src_type'] ?? '')) === 'MAN') $gs[$gk]['man'] = true;   // 無單據發票：分錄金額可改、可刪列
        }
        $realInv = array_filter(array_keys($gs), fn($k) => $k !== '');
        $hasInvTot = false; foreach ($gs as $g) if ($g['inv_tot'] > 0) $hasInvTot = true;
        if (count($realInv) > 1 || $hasInvTot) {
            $gl = []; $okSign = true; $sg = null; $sumDisc = 0.0; $sumNet = 0.0;
            foreach ($gs as $g) {
                $g['ship'] = $rf(round($g['ship'], 2)); $g['ret'] = $rf(round($g['ret'], 2));
                $g['rets'] = acc_vch_ret_fix($g['rets'] ?? [], $rf, (float)$g['ret']);
                $n =round($g['ship'] - $g['ret'], 2);
                $g['disc'] = $discPct > 0 ? acc_disc_amount($n, $discPct) : 0.0;
                if ($g['inv_tot'] > 0) $g['disc'] = (float)$g['inv_disc'];   // 已開發票：折扣以發票實際金額為準（發票可選「含稅維持原金額」）
                if ($g['inv_tot'] > 0) { $sumDisc += $g['disc']; $sumNet += $g['inv_tot'] - $g['inv_tax']; $gl[] = $g; continue; }
                $sumDisc += $g['disc']; $sumNet += $n - $g['disc'];
                $s = $n - $g['disc'] < 0;
                if ($sg !== null && $sg !== $s) $okSign = false;
                $sg = $s; $gl[] = $g;
            }
            if ($okSign) {          // 各張發票淨額正負不一時退回單一應收列（稅額單行無法同時平衡）
                $invGroups = $gl; $discAmt = round($sumDisc, 2); $total = round($sumNet, 2);
                if ($discAmt <= 0) $discPct = 0.0;
            }
        }
        if ($invGroups === null) $total = round($total - $discAmt, 2);
    }
    // 分錄：自動分錄（依選取明細金額重算）＋使用者追加的科目（匯費、手續費…），借貸必須平衡
    [$extraLines, $exErr] = acc_vch_clean_extra($db, $extra);
    if ($exErr) return ['success' => false, 'message' => $exErr];
    // 應付：依單號開頭分組決定「進貨」類借方科目（沒有規則的用預設進貨科目）
    $expGroups = null;
    if ($side === 'ap') {
        $rules = acc_vch_prefix_rules($db);
        $cfgA = acc_vch_acct_cfg($db);
        $grp = [];
        foreach ($pick as $it) {
            $rule = acc_vch_rule_for($rules, (string)$it['src_no']);
            $gk = $rule ? (string)$rule['prefix'] : '';
            if (!isset($grp[$gk])) $grp[$gk] = ['rule' => $rule, 'pos' => 0.0, 'neg' => 0.0];
            if ($it['amount'] >= 0) $grp[$gk]['pos'] += $it['amount']; else $grp[$gk]['neg'] += -$it['amount'];
        }
        $expGroups = []; $sumG = 0.0;
        foreach ($grp as $gk => $g) {
            $amt = $rf(round($g['pos'], 2)) - $rf(round($g['neg'], 2));
            if ($g['rule']) {
                $codes = array_column($g['rule']['accounts'], 'code');
                $want = (string)($expChoice[$gk] ?? '');
                $ix = array_search($want, $codes, true);
                $acc = $g['rule']['accounts'][$ix === false ? 0 : $ix];
            } else $acc = $cfgA['ap_exp'];
            $expGroups[] = ['code' => $acc['code'], 'name' => $acc['name'], 'amount' => $amt];
            $sumG += $amt;
        }
        $diff = round($total - $sumG, 2);      // 各組分別進位後與總額的零頭差，併入金額最大的一組
        if (abs($diff) > 0.001 && $expGroups) {
            $mi = 0; foreach ($expGroups as $i => $g) if (abs($g['amount']) > abs($expGroups[$mi]['amount'])) $mi = $i;
            $expGroups[$mi]['amount'] = round($expGroups[$mi]['amount'] + $diff, 2);
        }
    }
    // 應付：進項稅額只算「應稅」的明細（免稅＝代購等沒有開發票稅額者；預設依採購單稅別，確認傳票時可逐筆覆寫）
    $taxBase = null;
    if ($side === 'ap') {
        $taxBase = 0.0;
        foreach ($pick as $k => $it) {
            $free = array_key_exists($k, $taxFree) ? !empty($taxFree[$k]) : !empty($it['tax_free']);
            if (!$free) $taxBase += $it['amount'];
        }
        // 追加科目勾「計稅」者併入進項稅額基數（借方加、貸方減）；追加科目淨額（借－貸）由應付帳款吸收
        foreach ($extraLines as $xl) if (!empty($xl['tax'])) $taxBase += $xl['side'] === 'D' ? $xl['amount'] : -$xl['amount'];
        $taxBase = round($taxBase, 2);
    }
    $exNet = 0.0;
    if ($side === 'ap') foreach ($extraLines as $xl) $exNet += $xl['side'] === 'D' ? $xl['amount'] : -$xl['amount'];
    if ($side === 'ap') {
        $autoLines = acc_vch_ap_build($db, $pick, $rf, $taxFree, $extraLines, $expChoice, $apMode, acc_vch_vinv_gross($db, $partyId, $bm), $apaMode === 'split' ? 'split' : 'merge');
        acc_vch_account_upsert($db, '5204000', '進貨折讓');
    } else
    $retItems = [];
    foreach ($pick as $it) if ($it['amount'] < 0) $retItems[] = ['no' => (string)$it['src_no'], 'amt' => -$it['amount']];
    $retItems = acc_vch_ret_fix($retItems, $rf, (float)$retT);
    $autoLines = acc_vch_auto_lines($db, $side, $total, ['rets' => $retItems, 'ret_split' => $retMode === 'split', 'ship' => $shipT, 'ret' => $retT, 'disc' => $discAmt, 'disc_pct' => $discPct, 'groups' => $invGroups, 'tax_base' => $taxBase, 'extra_net' => round($exNet, 2)], $expGroups);
    // 自動沖預收：先記下應收帳款列的位置（使用者改科目後仍以原位置為準）
    $recvIdx = [];
    if ($side === 'ar') {
        $rc = acc_vch_acct_cfg($db)['ar_recv']['code'];
        foreach ($autoLines as $ai0 => $l0) if ($l0['code'] === $rc && $l0['side'] === 'D') $recvIdx[] = $ai0;
    }
    // 使用者手改自動分錄的科目：以該列順序為鍵，科目名稱一律取自科目表；借貸方向維持原分錄結構
    $amtLog = [];
    foreach ($autoOvr as $ai => $ocode) {
        $omemo = null; $oamt = null; $odel = false;
        $oside = is_array($ocode) && in_array($ocode['side'] ?? '', ['D', 'C'], true) ? $ocode['side'] : null;
        if (is_array($ocode)) { $omemo = $ocode['memo'] ?? null; $oamt = $ocode['amt'] ?? null; $odel = !empty($ocode['del']); $ocode = $ocode['code'] ?? ''; }
        // 無單據發票的分錄列：可改金額、可刪列（通常不是一般銷貨收入，要自己調整；借貸仍須平衡）
        // 任何自動帶入的列都可刪除（客戶折扣列除外；借貸須自行平衡）
        if ($odel && isset($autoLines[(int)$ai]) && !($autoLines[(int)$ai]['code'] === '4103000' && $discAmt > 0)) {
            $autoLines[(int)$ai]['_del'] = 1; continue;
        }
        if (isset($autoLines[(int)$ai]) && !empty($autoLines[(int)$ai]['man'])) {
            if ($odel) $autoLines[(int)$ai]['_del'] = 1;
            elseif ($oamt !== null && $oamt !== '') {
                $oa = round((float)$oamt, 2);
                if (!($oa > 0)) return ['success' => false, 'message' => '分錄第 ' . ((int)$ai + 1) . ' 列：金額須大於 0'];
                $autoLines[(int)$ai]['amount'] = $oa;
            }
        } elseif (isset($autoLines[(int)$ai]) && $oamt !== null && $oamt !== '') {
            // 其他自動帶出的列也可手改金額（尾差調整等）：借貸仍須平衡，並留下修改紀錄
            $oa = round((float)$oamt, 2);
            if (!($oa > 0)) return ['success' => false, 'message' => '分錄第 ' . ((int)$ai + 1) . ' 列：金額須大於 0'];
            if (abs($oa - (float)$autoLines[(int)$ai]['amount']) > 0.004) {
                $amtLog[] = '第' . ((int)$ai + 1) . '列 ' . $autoLines[(int)$ai]['code'] . ' ' . $autoLines[(int)$ai]['name'] . '：' . $autoLines[(int)$ai]['amount'] . ' → ' . $oa;
                $autoLines[(int)$ai]['amount'] = $oa;
            }
        }   // 前端送 {code,name,memo}，名稱一律以科目表為準
        $ocode = trim((string)$ocode);
        if (!isset($autoLines[(int)$ai])) continue;
        // 摘要：可手動補充；系統帶出的「?%折扣」不可刪除、折讓科目不可改
        $isDisc = ($autoLines[(int)$ai]['code'] === '4103000' && $discAmt > 0);
        if ($omemo !== null) {
            $sysM = (string)($autoLines[(int)$ai]['memo'] ?? '');
            $m = mb_substr(trim((string)$omemo), 0, 100);
            if ($isDisc && $sysM !== '' && mb_strpos($m, $sysM) !== 0) $m = mb_substr($sysM . ($m !== '' ? ' ' . $m : ''), 0, 100);
            $autoLines[(int)$ai]['memo'] = $m;
        }
        if ($isDisc) continue;
        if ($oside !== null && $oside !== $autoLines[(int)$ai]['side']) {
            $amtLog[] = '第' . ((int)$ai + 1) . '列 ' . $autoLines[(int)$ai]['code'] . ' ' . $autoLines[(int)$ai]['name'] . '：借貸方向 ' . ($autoLines[(int)$ai]['side'] === 'D' ? '借' : '貸') . ' → ' . ($oside === 'D' ? '借' : '貸');
            $autoLines[(int)$ai]['side'] = $oside;
        }
        if ($ocode === '') continue;
        if (!preg_match('/^\d{4,10}$/', $ocode)) return ['success' => false, 'message' => '分錄第 ' . ((int)$ai + 1) . ' 列：科目代號須為 4~10 位數字'];
        $q = $db->prepare("SELECT name FROM acc_account WHERE code=?"); $q->execute([$ocode]);
        $oname = (string)$q->fetchColumn();
        if ($oname === '') return ['success' => false, 'message' => '分錄第 ' . ((int)$ai + 1) . ' 列：科目 ' . $ocode . ' 不在科目表'];
        $autoLines[(int)$ai]['code'] = $ocode; $autoLines[(int)$ai]['name'] = $oname;
    }
    $recvIdx = array_values(array_filter($recvIdx, fn($ri) => empty($autoLines[$ri]['_del'])));
    // 訂單有預收訂金時，沖抵應收帳款：應收減少、借「預收貨款」2251000（與前端 autoLines 同一規則）
    $ppUse = []; $ppOff = 0.0;
    if ($side === 'ar' && $recvIdx) {
        $av = acc_vch_prepay_avail($db, array_values($pick));
        $recvTot = 0.0; foreach ($recvIdx as $ri) $recvTot += (float)$autoLines[$ri]['amount'];
        $ppOff = round(min($av['avail'], $recvTot), 2);
        if ($ppOff > 0.004) {
            $left = $ppOff;
            foreach ($recvIdx as $ri) { $t = min($left, (float)$autoLines[$ri]['amount']); $autoLines[$ri]['amount'] = round($autoLines[$ri]['amount'] - $t, 2); $left = round($left - $t, 2); }
            $autoLines = array_values(array_filter($autoLines, fn($l) => $l['amount'] > 0.004));
            $nos = []; $l2 = $ppOff;
            foreach ($av['orders'] as $oid => $o) { if ($l2 <= 0.004) break; $t = round(min($l2, $o['bal']), 2); $ppUse[$oid] = $t; $l2 = round($l2 - $t, 2); $nos[] = $o['no']; }
            $autoLines[] = ['code' => ACC_VCH_PREPAY[0], 'name' => ACC_VCH_PREPAY[1], 'side' => 'D', 'amount' => $ppOff, 'auto' => 1, 'memo' => '沖預收 ' . implode('、', $nos)];
        } else $ppOff = 0.0;
    }
    // 發票上已扣除的預收：應收維持發票金額，銷貨收入加回扣掉的預收，另借「預收貨款」（與前端 autoLines 同一規則）
    if ($side === 'ar' && $invGroups !== null) {
        $av2 = acc_vch_prepay_avail($db, array_values($pick));
        $dedAmt = round((float)($av2['ded'] ?? 0), 2);
        if ($dedAmt > 0.004) {
            $ri = null;
            foreach ($autoLines as $ai1 => $l1) if (empty($l1['_del']) && $l1['code'] === acc_vch_acct_cfg($db)['ar_rev']['code'] && $l1['side'] === 'C') { $ri = $ai1; break; }
            if ($ri !== null) {
                $autoLines[$ri]['amount'] = round($autoLines[$ri]['amount'] + $dedAmt, 2);
                $autoLines[] = ['code' => ACC_VCH_PREPAY[0], 'name' => ACC_VCH_PREPAY[1], 'side' => 'D', 'amount' => $dedAmt, 'auto' => 1, 'memo' => '沖預收 ' . implode('、', $av2['ded_nos'] ?? [])];
                foreach (($av2['ded_orders'] ?? []) as $oid => $amt) $ppUse[(int)$oid] = round(($ppUse[(int)$oid] ?? 0) + $amt, 2);
                $ppOff = round($ppOff + $dedAmt, 2);
            }
        }
    }
    $autoLines = array_values(array_filter($autoLines, fn($l) => empty($l['_del'])));
    // 應付：對帳單登錄了多張廠商發票（含金額）時，應付帳款依發票拆成多列，摘要寫發票號碼（科目覆寫已先套用，不影響列順序）
    $vinvNote = '';
    $payCnt = 0;
    if ($side === 'ap') { $pc0 = acc_vch_acct_cfg($db)['ap_pay']['code']; foreach ($autoLines as $l0) if ($l0['code'] === $pc0 && !empty($l0['auto'])) $payCnt++; }
    if ($side === 'ap' && $docNo === '' && $apMode === 'auto' && $payCnt === 1) {
        $csv = acc_sheet_get($db, 'ap', $partyId, $bm);
        $vis = ($csv && ($csv['status'] ?? '') === 'confirmed') ? ($csv['vendor_invs'] ?? []) : [];
        if (count($vis) > 1 && !array_filter($vis, fn($v) => $v['amount'] === null)) {
            $payCode = acc_vch_acct_cfg($db)['ap_pay']['code'];
            foreach ($autoLines as $pi => $pl) {
                if ($pl['code'] !== $payCode || empty($pl['auto'])) continue;
                $sum = 0.0; foreach ($vis as $v) $sum += (float)$v['amount'];
                $sum = round($sum, 2);
                if ($sum > $pl['amount'] + 0.009) { $vinvNote = '（發票金額合計 ' . number_format($sum) . ' 大於應付 ' . number_format($pl['amount']) . '，應付帳款未拆列，請確認發票金額）'; break; }
                $new = [];
                foreach ($vis as $v) $new[] = ['code' => $pl['code'], 'name' => $pl['name'], 'side' => $pl['side'], 'amount' => (float)$v['amount'], 'auto' => 1, 'memo' => '發票 ' . $v['inv_no']];
                $rest = round($pl['amount'] - $sum, 2);
                if ($rest > 0.004) $new[] = ['code' => $pl['code'], 'name' => $pl['name'], 'side' => $pl['side'], 'amount' => $rest, 'auto' => 1, 'memo' => '發票差額（未登錄發票部分）'];
                array_splice($autoLines, $pi, 1, $new);
                break;
            }
        }
    }
    $lines = array_merge($autoLines, $extraLines);
    [$dSum, $cSum] = acc_vch_lines_balance($lines);
    if (abs($dSum - $cSum) > 0.009) return ['success' => false, 'message' => '借貸不平衡：借方 ' . number_format($dSum, 2) . '、貸方 ' . number_format($cSum, 2) . '，請調整追加的科目'];
    if ($discAmt > 0) acc_vch_account_upsert($db, '4103000', '銷貨折讓');   // 科目表沒有時補上
    try {
        $db->beginTransaction();
        $db->prepare("INSERT INTO acc_voucher (voucher_no,voucher_date,side,party_id,party_name,billing_month,total_amount,item_cnt,note,created_by)
                      VALUES (?,?,?,?,?,?,?,?,?,?)")
           ->execute([$no === '' ? null : $no, $date, $side, $partyId, $cand['party_name'], $bm, $total, count($pick), $note, $userName]);
        $vid = (int)$db->lastInsertId();
        $insL = $db->prepare("INSERT INTO acc_voucher_line (voucher_id,seq,code,name,side,amount,is_auto,memo) VALUES (?,?,?,?,?,?,?,?)");
        foreach ($lines as $li => $l) {
            $insL->execute([$vid, $li + 1, $l['code'], $l['name'], $l['side'], $l['amount'], $l['auto'], $l['memo'] ?: null]);
            if (!$l['auto']) acc_vch_account_upsert($db, $l['code'], $l['name']);
        }
        foreach ($ppUse as $oid => $amt) $db->prepare("INSERT INTO acc_voucher_prepay_use (voucher_id,order_id,amount) VALUES (?,?,?)")->execute([$vid, $oid, $amt]);
        $ins = $db->prepare("INSERT INTO acc_voucher_item (voucher_id,src_type,src_id,src_no,src_date,product_id,spec,qty,unit_price,amount)
                             VALUES (?,?,?,?,?,?,?,?,?,?)");
        foreach ($pick as $it)
            $ins->execute([$vid, strtoupper($it['src_type']), $it['src_id'], $it['src_no'], $it['src_date'] ?: null,
                           $it['product_id'], mb_substr((string)$it['spec'], 0, 200), $it['qty'], $it['unit_price'], $it['amount']]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '建立傳票失敗：' . $e->getMessage()];
    }
    if ($amtLog) acc_audit($db, 'ACC_VOUCHER_AMT', 'voucher', $vid, $no, $amtLog, '開立傳票時手改自動分錄金額', ['id' => 0, 'user_cname' => $userName]);
    return ['success' => true, 'voucher_id' => $vid, 'items' => count($pick), 'total' => $total, 'skipped' => $skip,
            'prepay_offset' => $ppOff,
            'message' => '已建立傳票，' . count($pick) . ' 筆、合計 ' . number_format($total) . ($ppOff > 0 ? '（已沖預收 ' . number_format($ppOff) . '）' : '') . $vinvNote];
}

function acc_voucher_list(PDO $db, array $f): array
{
    acc_voucher_ensure($db);
    acc_ensure_schema($db);   // 新表 acc_recon_sheet_vinv 要在查詢前存在
    $w = []; $p = [];
    $pid = trim((string)($f['party_id'] ?? '')); $pnm = trim((string)($f['party_name'] ?? ''));
    if ($pid !== '' || $pnm !== '') { $w[] = '(v.party_id IN (?,?) OR v.party_name = ?)'; array_push($p, $pid, $pnm, $pnm); }
    $kw = trim((string)($f['kw'] ?? ''));
    if ($kw !== '') {
        $w[] = "(v.voucher_no LIKE ? OR v.party_name LIKE ? OR v.note LIKE ? OR v.party_id LIKE ?
                 OR EXISTS (SELECT 1 FROM acc_voucher_item i WHERE i.voucher_id=v.voucher_id AND (i.src_no LIKE ? OR i.product_id LIKE ?))
                 OR EXISTS (SELECT 1 FROM acc_voucher_order vo WHERE vo.voucher_id=v.voucher_id AND (vo.order_no LIKE ? OR vo.c_order LIKE ? OR vo.part_no LIKE ?))
                 OR EXISTS (SELECT 1 FROM acc_invoice_item ii JOIN acc_invoice inv ON inv.invoice_id=ii.invoice_id
                            JOIN acc_voucher_item i2 ON i2.src_type=ii.src_type AND i2.src_id=ii.src_id
                            WHERE i2.voucher_id=v.voucher_id AND inv.invoice_no LIKE ?)
                 OR EXISTS (SELECT 1 FROM acc_recon_sheet vs WHERE v.side='ap' AND vs.side='ap' AND vs.party_id=v.party_id
                            AND vs.billing_month=v.billing_month AND (vs.vendor_inv_no LIKE ?
                              OR EXISTS (SELECT 1 FROM acc_recon_sheet_vinv vv WHERE vv.sheet_id=vs.sheet_id AND vv.inv_no LIKE ?)))
                 OR (v.side='ar' AND EXISTS (SELECT 1 FROM customer_list c
                            WHERE (c.customer = v.party_id
                                   OR c.customer_id = v.party_id)
                              AND (c.customer_id LIKE ? OR c.customer LIKE ? OR c.customer_full LIKE ?)))
                 OR (v.side='ap' AND EXISTS (SELECT 1 FROM maker_list m
                            WHERE m.maker_id_no = v.party_id
                              AND (m.maker_id_no LIKE ? OR m.maker_id LIKE ? OR m.maker_id_all LIKE ?))))";
        for ($i = 0; $i < 18; $i++) $p[] = '%' . $kw . '%';
    }
    foreach (['bm_from' => 'v.billing_month >= ?', 'bm_to' => 'v.billing_month <= ?'] as $k => $c)
        if (preg_match('/^\d{4}-\d{2}$/', (string)($f[$k] ?? ''))) { $w[] = $c; $p[] = $f[$k]; }
    $st = trim((string)($f['status'] ?? ''));
    if ($st === 'open' || $st === 'void') { $w[] = 'v.status=?'; $p[] = $st; }
    if (($f['no_number'] ?? '') === '1') $w[] = "(v.voucher_no IS NULL OR v.voucher_no='')";
    $side = trim((string)($f['side'] ?? ''));
    if ($side === 'ar') { $w[] = "v.side='ar' AND v.kind<>'order'"; }
    elseif ($side === 'ap') { $w[] = 'v.side=?'; $p[] = $side; }
    elseif ($side === 'order') { $w[] = "v.kind='order'"; }
    elseif ($side === 'free') { $w[] = "v.kind='free'"; }
    $ws = $w ? 'WHERE ' . implode(' AND ', $w) : '';
    $per = (int)($f['per_page'] ?? 20);
    if (!in_array($per, [5, 10, 20, 50], true)) $per = 20;
    if (!empty($f['_all'])) $per = 100000;   // 與收款／付款傳票合併排序時先全取
    $page = max(1, (int)($f['page'] ?? 1));
    $c = $db->prepare("SELECT COUNT(*) FROM acc_voucher v $ws"); $c->execute($p);
    $total = (int)$c->fetchColumn();
    $q = $db->prepare("SELECT v.*,
                       COALESCE((SELECT SUM(l.amount) FROM acc_voucher_line l WHERE l.voucher_id=v.voucher_id AND l.side='D'), v.total_amount) AS voucher_amount,
                       (SELECT inv.invoice_id FROM acc_invoice_item pi JOIN acc_invoice inv ON inv.invoice_id=pi.invoice_id AND inv.status<>'void'
                         WHERE pi.src_type='PRE' AND pi.src_id=v.voucher_id LIMIT 1) AS pre_inv_id,
                       (SELECT inv.invoice_no FROM acc_invoice_item pi JOIN acc_invoice inv ON inv.invoice_id=pi.invoice_id AND inv.status<>'void'
                         WHERE pi.src_type='PRE' AND pi.src_id=v.voucher_id LIMIT 1) AS pre_inv_no,
                       COALESCE(NULLIF((SELECT GROUP_CONCAT(DISTINCT inv.invoice_no ORDER BY inv.invoice_no SEPARATOR '、')
                                       FROM acc_voucher_item vi
                                       JOIN acc_invoice_item ii ON ii.src_type=vi.src_type AND ii.src_id=vi.src_id
                                       JOIN acc_invoice inv ON inv.invoice_id=ii.invoice_id AND inv.status<>'void' AND inv.invoice_no IS NOT NULL AND inv.invoice_no<>''
                                       WHERE vi.voucher_id=v.voucher_id), ''),
                                       IF(v.side='ap', COALESCE(
                                           (SELECT GROUP_CONCAT(vv.inv_no ORDER BY vv.seq SEPARATOR '、') FROM acc_recon_sheet vs
                                              JOIN acc_recon_sheet_vinv vv ON vv.sheet_id=vs.sheet_id
                                             WHERE vs.side='ap' AND vs.party_id=v.party_id AND vs.billing_month=v.billing_month),
                                           (SELECT vs.vendor_inv_no FROM acc_recon_sheet vs WHERE vs.side='ap' AND vs.party_id=v.party_id
                                                         AND vs.billing_month=v.billing_month LIMIT 1)), NULL)) AS invoice_nos,
                       (SELECT GROUP_CONCAT(DISTINCT inv.invoice_id)
                          FROM acc_voucher_item vi
                          JOIN acc_invoice_item ii ON ii.src_type=vi.src_type AND ii.src_id=vi.src_id
                          JOIN acc_invoice inv ON inv.invoice_id=ii.invoice_id AND inv.status<>'void'
                          JOIN acc_invoice_attach at ON at.invoice_id=inv.invoice_id
                         WHERE vi.voucher_id=v.voucher_id) AS att_invs
                       FROM acc_voucher v $ws ORDER BY (v.voucher_no IS NULL OR v.voucher_no=''), v.voucher_no DESC, v.voucher_id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
    $q->execute($p);
    return ['rows' => $q->fetchAll(PDO::FETCH_ASSOC), 'total' => $total, 'page' => $page, 'per_page' => $per];
}

function acc_voucher_get(PDO $db, int $id): ?array
{
    acc_voucher_ensure($db);
    $q = $db->prepare("SELECT * FROM acc_voucher WHERE voucher_id=?");
    $q->execute([$id]);
    $v = $q->fetch(PDO::FETCH_ASSOC);
    if (!$v) return null;
    $lq = $db->prepare("SELECT code,name,side,amount,is_auto,memo FROM acc_voucher_line WHERE voucher_id=? ORDER BY seq, line_id");
    $lq->execute([$id]);
    $lines = $lq->fetchAll(PDO::FETCH_ASSOC);
    if (!$lines) {            // 舊傳票沒有存分錄：以傳票金額即時組出自動分錄（僅顯示）
        $lines = acc_vch_auto_lines($db, (string)$v['side'], (float)$v['total_amount']);
    }
    $signs = json_decode((string)($v['sign_json'] ?? ''), true); if (!is_array($signs)) $signs = [];
    $v['maker_name'] = acc_vch_cname($db, $v['created_by'] ?? '');
    $v['review'] = acc_vr_info($db, 'voucher', $id);
    $v['allow_pct'] = (($v['side'] ?? '') === 'ap') ? acc_vch_vendor_allow_pct($db, (string)($v['party_id'] ?? $v['party_name'] ?? '')) : 0;
    if (!$v['allow_pct'] && ($v['side'] ?? '') === 'ap') $v['allow_pct'] = acc_vch_vendor_allow_pct($db, (string)($v['party_name'] ?? ''));
    $stl = acc_voucher_settled($db, $id);
    $v['settled'] = $stl['settled'] ? 1 : 0; $v['settled_reason'] = $stl['reason'];
    foreach ($signs as &$sg) if (!empty($sg['name'])) $sg['name'] = acc_vch_cname($db, $sg['name']);
    unset($sg);
    if ($v['status'] === 'void' && !empty($v['void_items_json'])) {          // 作廢後明細已釋放，顯示當時的快照
        $snap = json_decode($v['void_items_json'], true);
        return ['voucher' => $v, 'items' => is_array($snap) ? $snap : [], 'lines' => $lines, 'signs' => $signs];
    }
    $oq = $db->prepare("SELECT * FROM acc_voucher_order WHERE voucher_id=? ORDER BY id"); $oq->execute([$id]);
    $v['orders'] = $oq->fetchAll(PDO::FETCH_ASSOC);
    $v['order'] = $v['orders'][0] ?? null;
    $q = $db->prepare("SELECT i.*, (SELECT GROUP_CONCAT(DISTINCT inv.invoice_no) FROM acc_invoice_item ii
                                    JOIN acc_invoice inv ON inv.invoice_id=ii.invoice_id AND inv.status<>'void'
                                    WHERE ii.src_type=i.src_type AND ii.src_id=i.src_id) AS invoice_no
                       FROM acc_voucher_item i WHERE i.voucher_id=? ORDER BY i.src_date, i.src_no, i.item_id");
    $q->execute([$id]);
    return ['voucher' => $v, 'items' => $q->fetchAll(PDO::FETCH_ASSOC), 'lines' => $lines, 'signs' => $signs];
}

/**
 * 這張傳票是否已沖帳（傳票本身不沖帳，沖的是它涵蓋的發票／採購單）：
 *  應收＝明細所屬發票有收款沖帳（acc_receipt_alloc）；應付＝明細對應的採購單有付款沖帳（acc_payment_alloc）。
 * 回 ['settled'=>bool, 'reason'=>string]
 */
function acc_voucher_settled(PDO $db, int $id): array
{
    $q = $db->prepare("SELECT DISTINCT inv.invoice_no
                       FROM acc_voucher_item vi
                       JOIN acc_invoice_item ii ON ii.src_type=vi.src_type AND ii.src_id=vi.src_id
                       JOIN acc_invoice inv ON inv.invoice_id=ii.invoice_id AND inv.status<>'void'
                       JOIN acc_receipt_alloc a ON a.invoice_id=inv.invoice_id AND a.amount<>0
                       WHERE vi.voucher_id=? LIMIT 5");
    $q->execute([$id]);
    $nos = $q->fetchAll(PDO::FETCH_COLUMN);
    if ($nos) return ['settled' => true, 'reason' => '發票 ' . implode('、', $nos) . ' 已有收款沖帳'];
    try {
        $q = $db->prepare("SELECT DISTINCT vi.src_no
                           FROM acc_voucher_item vi
                           JOIN acc_payment_alloc pa ON pa.src_type=vi.src_type AND pa.src_id=vi.src_id AND pa.amount<>0
                           WHERE vi.voucher_id=? LIMIT 5");
        $q->execute([$id]);
        $nos = $q->fetchAll(PDO::FETCH_COLUMN);
        if ($nos) return ['settled' => true, 'reason' => '單號 ' . implode('、', $nos) . ' 已有付款沖帳'];
    } catch (Throwable $e) { /* 付款沖帳表尚未建立＝尚無沖帳 */ }
    return ['settled' => false, 'reason' => ''];
}

/** 修改傳票號碼／日期／備註；$lines 有給時一併改分錄（僅未沖帳可改；明細本身不可改） */
function acc_voucher_update(PDO $db, int $id, ?string $no, string $date, string $note, string $userName, ?array $lines = null): array
{
    acc_voucher_ensure($db);
    $v = acc_voucher_get($db, $id);
    if (!$v) return ['success' => false, 'message' => '找不到傳票'];
    if ($v['voucher']['status'] === 'void') return ['success' => false, 'message' => '已作廢的傳票不可修改'];
    if ($rl = acc_vr_lock($db, 'voucher', $id)) return ['success' => false, 'message' => $rl];
    $st = acc_voucher_settled($db, $id);
    if ($st['settled']) return ['success' => false, 'message' => '此傳票已沖帳（' . $st['reason'] . '），不可修改；如需更正請先取消沖帳'];
    $newLines = null;
    if ($lines !== null) {
        $newLines = [];
        foreach ($lines as $i => $l) {
            $n = $i + 1;
            $code = trim((string)($l['code'] ?? ''));
            if (!preg_match('/^\d{4,10}$/', $code)) return ['success' => false, 'message' => "分錄第 {$n} 列：科目代號須為 4~10 位數字"];
            $q = $db->prepare("SELECT name FROM acc_account WHERE code=?"); $q->execute([$code]);
            $name = (string)$q->fetchColumn();
            if ($name === '') return ['success' => false, 'message' => "分錄第 {$n} 列：科目 {$code} 不在科目表"];
            $amt = round((float)($l['amount'] ?? 0), 2);
            if ($amt <= 0) return ['success' => false, 'message' => "分錄第 {$n} 列：金額須大於 0"];
            $side = ($l['side'] ?? '') === 'C' ? 'C' : 'D';
            $newLines[] = ['code' => $code, 'name' => $name, 'side' => $side, 'amount' => $amt,
                           'auto' => !empty($l['is_auto']) ? 1 : 0, 'memo' => mb_substr(trim((string)($l['memo'] ?? '')), 0, 100)];
        }
        if (!$newLines) return ['success' => false, 'message' => '分錄不可為空'];
        // 客戶折扣（銷貨折讓）自動列：科目、借貸、金額鎖定，「?%折扣」摘要不可刪；其他自動列照舊可改
        foreach ($v['lines'] as $i => $o) {
            if (empty($o['is_auto']) || $o['code'] !== '4103000') continue;
            // 其他自動列可刪除，列序會位移，故以內容找回這一列
            $n = $i + 1; $nl = null; $sysM = (string)($o['memo'] ?? '');
            foreach ($newLines as $cand) {
                if ($cand['code'] === '4103000' && $cand['side'] === $o['side'] && abs($cand['amount'] - (float)$o['amount']) <= 0.004 && ($sysM === '' || mb_strpos($cand['memo'], $sysM) === 0)) { $nl = $cand; break; }
            }
            if (!$nl) return ['success' => false, 'message' => "分錄第 {$n} 列為客戶折扣（銷貨折讓），科目、金額與「{$sysM}」摘要已鎖定，不可修改或刪除"];
        }
        [$dSum, $cSum] = acc_vch_lines_balance($newLines);
        if (abs($dSum - $cSum) > 0.009) return ['success' => false, 'message' => '借貸不平衡：借方 ' . number_format($dSum, 2) . '、貸方 ' . number_format($cSum, 2)];
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) return ['success' => false, 'message' => '傳票日期格式錯誤'];
    $no = acc_vch_no_normalize((string)$no, $date);
    if ($no !== '') {
        [$noErr, $noDate] = acc_vch_no_check($no);
        if ($noErr) return ['success' => false, 'message' => $noErr];
        if ($noDate !== $date) return ['success' => false, 'message' => '傳票號碼裡的日期（' . $noDate . '）與傳票日期（' . $date . '）不一致'];
        $q = $db->prepare("SELECT voucher_id FROM acc_voucher WHERE voucher_no=? AND voucher_id<>? LIMIT 1");
        $q->execute([$no, $id]);
        if ($q->fetchColumn()) return ['success' => false, 'message' => '傳票號碼 ' . $no . ' 已被其他傳票使用'];
    }
    try {
        $db->beginTransaction();
        $db->prepare("UPDATE acc_voucher SET voucher_no=?, voucher_date=?, note=?, modified_by=?, modified_at=NOW() WHERE voucher_id=?")
           ->execute([$no === '' ? null : $no, $date, $note, $userName, $id]);
        if ($newLines !== null) {
            $db->prepare("DELETE FROM acc_voucher_line WHERE voucher_id=?")->execute([$id]);
            $ins = $db->prepare("INSERT INTO acc_voucher_line (voucher_id,seq,code,name,side,amount,is_auto,memo) VALUES (?,?,?,?,?,?,?,?)");
            foreach ($newLines as $i => $l) {
                $ins->execute([$id, $i + 1, $l['code'], $l['name'], $l['side'], $l['amount'], $l['auto'], $l['memo'] ?: null]);
                if (!$l['auto']) acc_vch_account_upsert($db, $l['code'], $l['name']);
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '儲存失敗：' . $e->getMessage()];
    }
    return ['success' => true, 'message' => '已儲存'];
}

/**
 * 刪除傳票（取代作廢）：未覆核、未沖帳、預收傳票未被發票使用才可刪；
 * 明細釋放後可重新開立。已覆核須先由覆核人員取消覆核。
 */
function acc_voucher_delete(PDO $db, int $id): array
{
    acc_voucher_ensure($db);
    $v = acc_voucher_get($db, $id);
    if (!$v) return ['success' => false, 'message' => '找不到傳票'];
    if ($rl = acc_vr_lock($db, 'voucher', $id)) return ['success' => false, 'message' => str_replace('才能修改', '才能刪除', $rl)];
    $st = acc_voucher_settled($db, $id);
    if ($st['settled']) return ['success' => false, 'message' => '此傳票已沖帳（' . $st['reason'] . '），不可刪除；請先取消沖帳'];
    try {
        $q = $db->prepare("SELECT inv.invoice_no FROM acc_invoice_item pi JOIN acc_invoice inv ON inv.invoice_id=pi.invoice_id AND inv.status<>'void'
                           WHERE pi.src_type='PRE' AND pi.src_id=? LIMIT 1");
        $q->execute([$id]);
        if (($x = $q->fetch(PDO::FETCH_NUM)) !== false) return ['success' => false, 'message' => '此預收傳票已開立發票' . ($x[0] ? ' ' . $x[0] : '（草稿）') . '，請先刪除該發票'];
        $q = $db->prepare("SELECT 1 FROM acc_prepay_deduct WHERE voucher_id=? LIMIT 1");
        $q->execute([$id]);
        if ($q->fetchColumn()) return ['success' => false, 'message' => '此預收傳票已被發票沖用，不可刪除'];
    } catch (Throwable $e) { /* 預收相關表尚未建立＝無使用 */ }
    try {
        $db->beginTransaction();
        $db->prepare("DELETE FROM acc_voucher_item WHERE voucher_id=?")->execute([$id]);   // 釋放明細（唯一鍵 src_type,src_id）
        $db->prepare("DELETE FROM acc_voucher WHERE voucher_id=?")->execute([$id]);        // 分錄／訂單對應／預收沖用 ON DELETE CASCADE
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '刪除失敗：' . $e->getMessage()];
    }
    return ['success' => true, 'message' => '已刪除傳票，明細已釋放可重新開立'];
}

function acc_voucher_void(PDO $db, int $id, string $reason, string $userName): array
{
    acc_voucher_ensure($db);
    $reason = trim($reason);
    if ($reason === '') return ['success' => false, 'message' => '請填寫作廢原因'];
    $v = acc_voucher_get($db, $id);
    if (!$v) return ['success' => false, 'message' => '找不到傳票'];
    if ($v['voucher']['status'] === 'void') return ['success' => false, 'message' => '此傳票已作廢'];
    if ($rl = acc_vr_lock($db, 'voucher', $id)) return ['success' => false, 'message' => $rl];
    try {
        $db->beginTransaction();
        $db->prepare("UPDATE acc_voucher SET status='void', void_reason=?, void_items_json=?, modified_by=?, modified_at=NOW() WHERE voucher_id=?")
           ->execute([mb_substr($reason, 0, 200), json_encode($v['items'], JSON_UNESCAPED_UNICODE), $userName, $id]);
        // 釋放明細：唯一鍵是 (來源類型, 來源id)，不釋放就沒辦法重新開傳票
        $db->prepare("DELETE FROM acc_voucher_item WHERE voucher_id=?")->execute([$id]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '作廢失敗：' . $e->getMessage()];
    }
    return ['success' => true, 'message' => '已作廢，明細已釋放'];
}


/* ══ 會計科目／分錄 ═══════════════════════════════════════════════════ */

/** 預設科目（可在「科目設定」改）：key => [代號, 名稱, 預設借貸] */
function acc_vch_acct_defaults(): array
{
    return [
        'ar_recv' => ['1144000', '應收帳款', 'D'],
        'ar_tax'  => ['2281000', '銷項稅額', 'C'],
        'ar_rev'  => ['4101000', '銷貨收入', 'C'],
        'ar_ret'  => ['4102000', '銷貨退回', 'D'],
        'ap_pay'  => ['2144000', '應付帳款', 'C'],
        'ap_tax'  => ['1281000', '進項稅額', 'D'],
        'ap_exp'  => ['5201000', '進貨', 'D'],
    ];
}

function acc_vch_acct_labels(): array
{
    return ['ar_recv' => '應收：應收帳款（借方）', 'ar_tax' => '應收：銷項稅額（貸方）', 'ar_rev' => '應收：銷貨收入（貸方）', 'ar_ret' => '應收：銷貨退回（借方）',
            'ap_pay' => '應付：應付帳款（貸方）', 'ap_tax' => '應付：進項稅額（借方）', 'ap_exp' => '應付：進貨（借方）'];
}

/** 取得目前設定的科目：['ar_recv' => ['code'=>,'name'=>], …] */
function acc_vch_acct_cfg(PDO $db): array
{
    $out = [];
    foreach (acc_vch_acct_defaults() as $k => $d) $out[$k] = ['code' => $d[0], 'name' => $d[1]];
    try {
        $st = $db->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'acc_vch_acct_%'");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = substr($r['setting_key'], strlen('acc_vch_acct_'));
            if (!isset($out[$k])) continue;
            $p = explode('|', (string)$r['setting_value'], 2);
            if (count($p) === 2 && preg_match('/^\d{4,10}$/', trim($p[0])) && trim($p[1]) !== '') $out[$k] = ['code' => trim($p[0]), 'name' => trim($p[1])];
        }
    } catch (Throwable $e) {}
    return $out;
}

function acc_vch_acct_cfg_save(PDO $db, array $in, string $uid, string $uname): array
{
    acc_voucher_ensure($db);
    $st = $db->prepare("INSERT INTO system_settings (setting_key, setting_value, updated_by_id, updated_by) VALUES (?,?,?,?)
                        ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_by_id=VALUES(updated_by_id), updated_by=VALUES(updated_by)");
    foreach (acc_vch_acct_defaults() as $k => $d) {
        $code = trim((string)($in[$k]['code'] ?? '')); $name = trim((string)($in[$k]['name'] ?? ''));
        if (!preg_match('/^\d{4,10}$/', $code)) return ['success' => false, 'message' => (acc_vch_acct_labels()[$k]) . '：科目代號須為 4~10 位數字'];
        if ($name === '' || mb_strlen($name) > 40) return ['success' => false, 'message' => (acc_vch_acct_labels()[$k]) . '：請填科目名稱（40 字內）'];
        $st->execute(['acc_vch_acct_' . $k, $code . '|' . $name, (int)$uid, $uname]);
        acc_vch_account_upsert($db, $code, $name);
    }
    return ['success' => true, 'message' => '已儲存科目設定'];
}

/** 依科目代號首碼判定借貸：1資產／5成本／6費用＝借，2負債／3權益／4收入＝貸；7、8、9 無法判定（回 null 由使用者選） */
function acc_vch_side_of_code(string $code): ?string
{
    $c = substr(trim($code), 0, 1);
    if (in_array($c, ['1', '5', '6'], true)) return 'D';
    if (in_array($c, ['2', '3', '4'], true)) return 'C';
    return null;
}

function acc_vch_account_upsert(PDO $db, string $code, string $name): void
{
    $db->prepare("INSERT INTO acc_account (code, name) VALUES (?,?) ON DUPLICATE KEY UPDATE name=IF(name='' ,VALUES(name),name)")->execute([$code, $name]);
}

function acc_vch_accounts(PDO $db, bool $all = false): array
{
    acc_voucher_ensure($db);
    $rows = $db->query("SELECT code, name, active, category, summary, parent_code, note,
        EXISTS(SELECT 1 FROM acc_voucher_line l WHERE l.code=acc_account.code) AS used FROM acc_account " . ($all ? '' : 'WHERE active=1 ') . "ORDER BY code")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) $r['side'] = acc_vch_side_of_code($r['code']);
    return $rows;
}

/** 科目表維護：新增／改名／停用（科目代號不可改，要換就新增一個） */
function acc_vch_accounts_save(PDO $db, array $rows, array $delete = []): array
{
    acc_voucher_ensure($db);
    // 刪除：已被傳票分錄用過、或是預設科目（開傳票自動帶出）的不能刪，只能停用
    $cfgCodes = array_map(function ($c) { return $c['code']; }, acc_vch_acct_cfg($db));
    foreach ($delete as $code) {
        $code = trim((string)$code);
        if (in_array($code, $cfgCodes, true)) return ['success' => false, 'message' => "科目 {$code} 是預設會計科目，不能刪除"];
        $q = $db->prepare("SELECT COUNT(*) FROM acc_voucher_line WHERE code=?"); $q->execute([$code]);
        if ((int)$q->fetchColumn() > 0) return ['success' => false, 'message' => "科目 {$code} 已有傳票使用，不能刪除（可取消啟用）"];
    }
    $st = $db->prepare("INSERT INTO acc_account (code, name, active, category, summary, parent_code, note) VALUES (?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE name=VALUES(name), active=VALUES(active), category=VALUES(category), summary=VALUES(summary), parent_code=VALUES(parent_code), note=VALUES(note)");
    foreach ($rows as $i => $r) {
        $code = trim((string)($r['code'] ?? '')); $name = trim((string)($r['name'] ?? ''));
        $n = $i + 1;
        if (!preg_match('/^\d{4,10}$/', $code)) return ['success' => false, 'message' => "第 {$n} 列：科目代號須為 4~10 位數字"];
        if ($name === '' || mb_strlen($name) > 60) return ['success' => false, 'message' => "第 {$n} 列（{$code}）：請填科目名稱（60 字內）"];
        $sum = trim((string)($r['summary'] ?? '')); $note = trim((string)($r['note'] ?? ''));
        if (mb_strlen($sum) > 200 || mb_strlen($note) > 200) return ['success' => false, 'message' => "第 {$n} 列（{$code}）：摘要／備註請在 200 字內"];
        $cat = trim((string)($r['category'] ?? '')); if ($cat === '') $cat = substr($code, 0, 2);
        if (!preg_match('/^\d{2}$/', $cat)) return ['success' => false, 'message' => "第 {$n} 列（{$code}）：類別須為 2 位數字"];
        $par = trim((string)($r['parent_code'] ?? ''));
        if ($par !== '' && !preg_match('/^\d{4,10}$/', $par)) return ['success' => false, 'message' => "第 {$n} 列（{$code}）：所屬科目須為 4~10 位數字"];
        $st->execute([$code, $name, !empty($r['active']) ? 1 : 0, $cat, $sum ?: null, $par ?: null, $note ?: null]);
    }
    $dl = $db->prepare("DELETE FROM acc_account WHERE code=?");
    foreach ($delete as $code) $dl->execute([trim((string)$code)]);
    return ['success' => true, 'message' => '已儲存科目表'];
}

/** 科目分類（前兩碼）清單，附各分類底下的科目數與所屬報表 */
function acc_vch_categories(PDO $db): array
{
    acc_voucher_ensure($db);
    $rows = $db->query("SELECT c.code, c.name, c.note, (SELECT COUNT(*) FROM acc_account a WHERE a.category=c.code) AS n
                        FROM acc_account_category c ORDER BY c.code")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) { $r['n'] = (int)$r['n']; $r['stmt'] = in_array(substr($r['code'], 0, 1), ['1', '2', '3'], true) ? 'BS' : 'IS'; }
    return $rows;
}

/** 科目分類維護：新增／改名／改備註（代號不可改）；$delete 內的代號要刪除（底下還有科目就擋下） */
function acc_vch_categories_save(PDO $db, array $rows, array $delete = []): array
{
    acc_voucher_ensure($db);
    foreach ($delete as $code) {
        $code = trim((string)$code);
        $q = $db->prepare("SELECT COUNT(*) FROM acc_account WHERE category=?"); $q->execute([$code]);
        if ((int)$q->fetchColumn() > 0) return ['success' => false, 'message' => "分類 {$code} 底下還有科目，不能刪除（可改名）"];
    }
    $db->beginTransaction();
    try {
        $st = $db->prepare("INSERT INTO acc_account_category (code,name,note,sort_order) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE name=VALUES(name), note=VALUES(note)");
        foreach ($rows as $i => $r) {
            $code = trim((string)($r['code'] ?? '')); $name = trim((string)($r['name'] ?? '')); $note = trim((string)($r['note'] ?? ''));
            $n = $i + 1;
            if (!preg_match('/^\d{2}$/', $code)) throw new RuntimeException("第 {$n} 列：分類代號須為 2 位數字");
            if ($name === '' || mb_strlen($name) > 60) throw new RuntimeException("第 {$n} 列（{$code}）：請填分類名稱（60 字內）");
            if (mb_strlen($note) > 200) throw new RuntimeException("第 {$n} 列（{$code}）：備註請在 200 字內");
            $st->execute([$code, $name, $note ?: null, (int)$code]);
        }
        $dl = $db->prepare("DELETE FROM acc_account_category WHERE code=?");
        foreach ($delete as $code) $dl->execute([trim((string)$code)]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => $e->getMessage()];
    }
    return ['success' => true, 'message' => '已儲存科目分類'];
}

/** 登入帳號 → 人員姓名（顯示用）；查不到就原樣回傳 */
function acc_vch_cname(PDO $db, ?string $uname): string
{
    $uname = trim((string)$uname);
    if ($uname === '') return '';
    static $c = [];
    if (isset($c[$uname])) return $c[$uname];
    try { $q = $db->prepare("SELECT user_cname FROM user WHERE user_uname=? LIMIT 1"); $q->execute([$uname]); $n = trim((string)$q->fetchColumn()); } catch (Throwable $e) { $n = ''; }
    return $c[$uname] = ($n !== '' ? $n : $uname);
}

/** 簡寫補全：MMDD＋流水3碼（7 位數字）→ 補上傳票日期的民國年與 V-；民國年MMDD流水3碼（10 位數字）→ 補 V-；其餘原樣回傳 */
function acc_vch_no_normalize(string $no, string $date): string
{
    $no = strtoupper(trim($no));
    if (preg_match('/^\d{10}$/', $no)) return 'V-' . $no;
    // 只輸入 1~3 碼＝流水號：民國年與 MMDD 取自傳票日期
    if (preg_match('/^\d{1,3}$/', $no) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)) return 'V-' . sprintf('%03d', (int)$m[1] - 1911) . $m[2] . $m[3] . sprintf('%03d', (int)$no);
    if (preg_match('/^\d{7}$/', $no) && preg_match('/^(\d{4})-\d{2}-\d{2}$/', $date, $m)) return 'V-' . sprintf('%03d', (int)$m[1] - 1911) . $no;
    return $no;
}

/** 傳票號碼格式：V-民國年3碼＋MMDD＋流水3碼（例 V-1151126001）。回 [錯誤訊息|null, 號碼內含的西元日期|null] */
function acc_vch_no_check(string $no): array
{
    if (!preg_match('/^V-(\d{3})(\d{2})(\d{2})(\d{3})$/', $no, $m))
        return ['傳票號碼格式須為 V-民國年3碼＋MMDD＋流水號3碼（例 V-1151126001）', null];
    $y = (int)$m[1] + 1911;
    if (!checkdate((int)$m[2], (int)$m[3], $y)) return ['傳票號碼裡的日期 ' . $m[1] . $m[2] . $m[3] . ' 不是有效日期', null];
    return [null, sprintf('%04d-%02d-%02d', $y, $m[2], $m[3])];
}

/** 應付：單號開頭 → 進貨類會計科目（可多個，第一個為預設）。回 [['prefix'=>'J-','accounts'=>[['code'=>,'name'=>],…]],…] */
function acc_vch_prefix_rules(PDO $db): array
{
    $raw = null;
    try {
        $st = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key='acc_vch_prefix_rules' LIMIT 1");
        $st->execute();
        $raw = $st->fetchColumn();
    } catch (Throwable $e) {}
    if ($raw === false || $raw === null) return [['prefix' => 'J-', 'accounts' => [['code' => '5401006', 'name' => '其他委外加工']]]];
    $a = json_decode((string)$raw, true);
    return is_array($a) ? $a : [];
}

function acc_vch_prefix_rules_save(PDO $db, array $rules, string $uid, string $uname): array
{
    acc_voucher_ensure($db);
    $out = []; $seen = [];
    foreach ($rules as $r) {
        $pf = trim((string)($r['prefix'] ?? ''));
        if ($pf === '') continue;
        if (mb_strlen($pf) > 10) return ['success' => false, 'message' => '單號開頭「' . $pf . '」太長（10 字內）'];
        if (isset($seen[strtoupper($pf)])) return ['success' => false, 'message' => '單號開頭「' . $pf . '」重複設定'];
        $seen[strtoupper($pf)] = 1;
        $acc = []; $codes = [];
        foreach ((array)($r['accounts'] ?? []) as $x) {
            $c = trim((string)($x['code'] ?? '')); $n = trim((string)($x['name'] ?? ''));
            if ($c === '') continue;
            if (!preg_match('/^\d{4,10}$/', $c)) return ['success' => false, 'message' => '「' . $pf . '」的科目代號 ' . $c . ' 須為 4~10 位數字'];
            if (isset($codes[$c])) continue;
            $codes[$c] = 1;
            if ($n === '') { $q = $db->prepare("SELECT name FROM acc_account WHERE code=? LIMIT 1"); $q->execute([$c]); $n = (string)$q->fetchColumn(); }
            if ($n === '') return ['success' => false, 'message' => '科目 ' . $c . ' 不在科目表，請填科目名稱'];
            $acc[] = ['code' => $c, 'name' => mb_substr($n, 0, 40)];
        }
        if (!$acc) return ['success' => false, 'message' => '單號開頭「' . $pf . '」至少要設定一個會計科目'];
        $out[] = ['prefix' => $pf, 'accounts' => $acc];
    }
    $db->prepare("INSERT INTO system_settings (setting_key, setting_value, updated_by_id, updated_by) VALUES ('acc_vch_prefix_rules',?,?,?)
                  ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_by_id=VALUES(updated_by_id), updated_by=VALUES(updated_by)")
       ->execute([json_encode($out, JSON_UNESCAPED_UNICODE), (int)$uid, $uname]);
    foreach ($out as $r) foreach ($r['accounts'] as $x) acc_vch_account_upsert($db, $x['code'], $x['name']);
    return ['success' => true, 'message' => '已儲存單號開頭對應科目'];
}

/* ───────── 加工費科目（類別 54）依移轉單（J 單）製程自動分類 ─────────
 * 設定存 system_settings.acc_vch_proc_bind：[{code,name,types:[製程大類id],procs:[製程代號],rest:0|1}]
 * 判定順序：製程小類（代號）＞ 製程大類 ＞ 剩餘製程（rest，沒綁定的都算在內）；都沒有才退回單號開頭規則。
 * 唯一實作；前端 voucher.php 的 procAcct() 要維持同一規則。 */
function acc_vch_proc_bind(PDO $db): array
{
    $raw = null;
    try {
        $st = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key='acc_vch_proc_bind' LIMIT 1");
        $st->execute(); $raw = $st->fetchColumn();
    } catch (Throwable $e) {}
    $a = ($raw === false || $raw === null) ? [] : json_decode((string)$raw, true);
    return is_array($a) ? $a : [];
}

/** 製程大類／小類清單（設定畫面用） */
function acc_vch_proc_lists(PDO $db): array
{
    $types = $db->query("SELECT process_type_id AS id, process_type AS name FROM process_type WHERE is_active=1 ORDER BY sort_order, process_type_id")->fetchAll(PDO::FETCH_ASSOC);
    $procs = $db->query("SELECT ProcessNo AS no, ProcessName AS name, process_type_id AS type_id FROM process_no ORDER BY ProcessNo")->fetchAll(PDO::FETCH_ASSOC);
    return ['types' => $types, 'procs' => $procs];
}

function acc_vch_proc_bind_save(PDO $db, array $list, string $uid, string $uname): array
{
    acc_voucher_ensure($db);
    $lists = acc_vch_proc_lists($db);
    $okT = array_map('intval', array_column($lists['types'], 'id')); $okP = array_map('intval', array_column($lists['procs'], 'no'));
    $out = []; $seenCode = []; $usedT = []; $usedP = []; $rest = null;
    foreach ($list as $r) {
        $code = trim((string)($r['code'] ?? ''));
        if ($code === '') continue;
        if (isset($seenCode[$code])) return ['success' => false, 'message' => "科目 {$code} 重複設定"];
        $seenCode[$code] = 1;
        $q = $db->prepare("SELECT name FROM acc_account WHERE code=? LIMIT 1"); $q->execute([$code]);
        $nm = $q->fetchColumn();
        if ($nm === false) return ['success' => false, 'message' => "科目 {$code} 不在科目表"];
        $types = [];
        foreach ((array)($r['types'] ?? []) as $t) {
            $t = (int)$t; if (!in_array($t, $okT, true)) continue;
            $usedT[$t] = $code; $types[] = $t;
        }
        $procs = [];
        foreach ((array)($r['procs'] ?? []) as $p) {
            $p = (int)$p; if (!in_array($p, $okP, true)) continue;
            $usedP[$p] = $code; $procs[] = $p;
        }
        $isRest = !empty($r['rest']) ? 1 : 0;
        if ($isRest) {
            if ($rest !== null) return ['success' => false, 'message' => "「剩餘製程」只能設定給一個科目（{$rest} 與 {$code} 都勾了）"];
            $rest = $code;
        }
        if (!$types && !$procs && !$isRest) continue;   // 什麼都沒綁就不存
        $out[] = ['code' => $code, 'name' => (string)$nm, 'types' => $types, 'procs' => $procs, 'rest' => $isRest];
    }
    $db->prepare("INSERT INTO system_settings (setting_key, setting_value, updated_by_id, updated_by) VALUES ('acc_vch_proc_bind',?,?,?)
                  ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_by_id=VALUES(updated_by_id), updated_by=VALUES(updated_by)")
       ->execute([json_encode($out, JSON_UNESCAPED_UNICODE), (int)$uid, $uname]);
    return ['success' => true, 'message' => '已儲存加工費科目與製程對應'];
}

/** 依移轉單製程找科目：小類＞大類＞剩餘；找不到回 null（改用單號開頭規則） */
function acc_vch_proc_account(array $binds, $procNo, $typeId): ?array
{
    $procNo = (int)$procNo; $typeId = (int)$typeId; $rest = null; $byT = null;
    usort($binds, fn($a, $b) => strcmp((string)$a['code'], (string)$b['code']));   // 多個科目都符合時取科目編號最小者
    foreach ($binds as $b) {
        if ($procNo > 0 && in_array($procNo, array_map('intval', (array)$b['procs']), true)) return ['code' => $b['code'], 'name' => $b['name']];
        if (!$byT && $typeId > 0 && in_array($typeId, array_map('intval', (array)$b['types']), true)) $byT = ['code' => $b['code'], 'name' => $b['name']];
        if (!empty($b['rest'])) $rest = ['code' => $b['code'], 'name' => $b['name']];
    }
    return $byT ?: $rest;
}

/** 單號 → 命中的規則（前綴不分大小寫，取最長者）；沒有回 null */
function acc_vch_rule_for(array $rules, string $srcNo): ?array
{
    $best = null;
    foreach ($rules as $r) {
        $pf = (string)$r['prefix'];
        if ($pf !== '' && stripos($srcNo, $pf) === 0 && ($best === null || strlen($pf) > strlen($best['prefix']))) $best = $r;
    }
    return $best;
}

/**
 * 應付自動分錄。$mode：merge＝全部合併一組（一個進貨、一個進項稅額、一個應付帳款）；
 * split＝依廠商發票號碼各自一組（每張發票各自的進貨／進項稅額／應付帳款，摘要寫發票號碼）；auto＝同 merge（舊行為，之後可再依對帳單發票拆應付）。
 * 折讓單（APA）：借貸對調——貸「進貨折讓」5204000、貸「進項稅額」1281000（折讓單自己的稅額），並從應付帳款扣除。
 * 前端 voucher.php 的 apBuild() 要維持同一規則（列順序相同，手改科目才對得上）。
 */
function acc_vch_ap_build(PDO $db, array $pick, callable $rf, array $taxFree, array $extraLines, array $expChoice, string $mode, array $vinvGross = [], string $apaMode = 'merge'): array
{
    $cfg = acc_vch_acct_cfg($db);
    $rate = acc_tax_rate($db);
    $rules = acc_vch_prefix_rules($db);
    $procBinds = acc_vch_proc_bind($db);
    $groups = [];
    $apaItems = [];   // 折讓單不併進發票分組：依 $apaMode 合併成一組，或每張折讓單各自一組分錄
    foreach ($pick as $k => $it) {
        if (strtoupper((string)$it['src_type']) === 'APA') { $apaItems[$k] = $it; continue; }
        $inv = ($mode === 'split') ? strtoupper(trim((string)($it['invoice_no'] ?? ''))) : '';
        $groups[$inv][$k] = $it;
    }
    if (count($groups) > 1 && isset($groups[''])) { $e = $groups['']; unset($groups['']); $groups[''] = $e; }   // 沒有發票號碼的放最後
    // 對帳單登錄的發票金額：每張發票都在本次勾選內時，分錄直接依發票未稅金額／稅額，不依明細歸屬（歸屬猜錯也不影響分錄）
    $useVinv = false;
    if ($mode === 'split' && $vinvGross) {
        $useVinv = true;
        foreach ($vinvGross as $vn => $gv) if (!isset($groups[$vn])) { $useVinv = false; break; }
        foreach ($groups as $gk0 => $its0) { if ($gk0 === '' || !isset($vinvGross[$gk0])) { $useVinv = false; break; } foreach ($its0 as $i0) if (strtoupper((string)$i0['src_type']) === 'APA') $useVinv = false; }
    }
    $exNet = 0.0; $exTax = 0.0;
    foreach ($extraLines as $xl) { $v = $xl['side'] === 'D' ? $xl['amount'] : -$xl['amount']; $exNet += $v; if (!empty($xl['tax'])) $exTax += $v; }
    $L = []; $first = true; $payTot = 0.0;
    foreach ($groups as $inv => $its) {
        $memo = ($mode === 'split' && $inv !== '') ? '發票 ' . $inv : '';
        $grp = []; $posAll = 0.0; $negAll = 0.0; $tb = 0.0; $sumA = 0.0; $sumTA = 0.0; $nos = [];
        foreach ($its as $k => $it) {
            $v = (float)$it['amount'];
            if (strtoupper((string)$it['src_type']) === 'APA') {
                $sumA += abs($v);
                $apaFree = array_key_exists($k, $taxFree) ? !empty($taxFree[$k]) : !empty($it['tax_free']);   // 折讓單取消「計稅」＝不記折讓稅額
                if (!$apaFree) $sumTA += (float)($it['apa_tax'] ?? 0);
                $nos[] = (string)$it['src_no']; continue;
            }
            $rule = acc_vch_rule_for($rules, (string)$it['src_no']);
            $gk = $rule ? (string)$rule['prefix'] : '';
            $fx = (strtoupper((string)$it['src_type']) === 'TLOG') ? acc_vch_proc_account($procBinds, $it['proc_no'] ?? 0, $it['proc_type'] ?? 0) : null;
            if ($fx) { $rule = null; $gk = 'P:' . $fx['code']; }   // 依製程綁定的加工費科目，不同科目各自一組
            if (!isset($grp[$gk])) $grp[$gk] = ['rule' => $rule, 'fixed' => $fx, 'pos' => 0.0, 'neg' => 0.0];
            if ($v >= 0) { $grp[$gk]['pos'] += $v; $posAll += $v; } else { $grp[$gk]['neg'] += -$v; $negAll += -$v; }
            $free = array_key_exists($k, $taxFree) ? !empty($taxFree[$k]) : !empty($it['tax_free']);
            if (!$free) $tb += $v;
        }
        if ($first) $tb += $exTax;
        $net = $rf(round($posAll, 2)) - $rf(round($negAll, 2));
        $vTax = null;
        if ($useVinv) { $gv = (float)$vinvGross[$inv]; $net = (float)round($gv / (1 + $rate)); $vTax = round($gv - $net, 2); }
        $eg = []; $sumG = 0.0;
        foreach ($grp as $gk => $g) {
            $amt = $rf(round($g['pos'], 2)) - $rf(round($g['neg'], 2));
            if (!empty($g['fixed'])) $acc = $g['fixed'];
            elseif ($g['rule']) {
                $codes = array_column($g['rule']['accounts'], 'code');
                $ix = array_search((string)($expChoice[$gk] ?? ''), $codes, true);
                $acc = $g['rule']['accounts'][$ix === false ? 0 : $ix];
            } else $acc = $cfg['ap_exp'];
            $eg[] =['code' => $acc['code'], 'name' => $acc['name'], 'amount' => $amt];
            $sumG += $amt;
        }
        $diff = round($net - $sumG, 2);
        if (abs($diff) > 0.001 && $eg) {
            $mi = 0; foreach ($eg as $i => $g) if (abs($g['amount']) > abs($eg[$mi]['amount'])) $mi = $i;
            $eg[$mi]['amount'] = round($eg[$mi]['amount'] + $diff, 2);
        }
        $by = [];
        foreach ($eg as $g) { if (!isset($by[$g['code']])) $by[$g['code']] = ['name' => $g['name'], 'amt' => 0.0]; $by[$g['code']]['amt'] += (float)$g['amount']; }
        $neg = $net < 0; $abs = abs($net);
        $tax = $vTax !== null ? $vTax : round(max(0.0, $neg ? -$tb : $tb) * $rate);
        foreach ($by as $code => $g) $L[] = ['code' => $code, 'name' => $g['name'], 'side' => $g['amt'] < 0 ? 'C' : 'D', 'amount' => round(abs($g['amt']), 2), 'auto' => 1, 'memo' => $memo];
        $L[] = ['code' => '5204000', 'name' => '進貨折讓', 'side' => 'C', 'amount' => round($sumA, 2), 'auto' => 1, 'memo' => mb_substr(implode('、', $nos), 0, 100)];
        $L[] = ['code' => $cfg['ap_tax']['code'], 'name' => $cfg['ap_tax']['name'], 'side' => $neg ? 'C' : 'D', 'amount' => (float)$tax, 'auto' => 1, 'memo' => $memo];
        $L[] = ['code' => $cfg['ap_tax']['code'], 'name' => $cfg['ap_tax']['name'], 'side' => 'C', 'amount' => round($sumTA, 2), 'auto' => 1, 'memo' => $nos ? '折讓稅額 ' . mb_substr(implode('、', $nos), 0, 80) : ''];
        $payTot += ($neg ? -1 : 1) * ($abs + $tax) - $sumA - $sumTA + ($first ? $exNet : 0);   // 應付帳款全部合併成一行
        $first = false;
    }
    if ($apaItems) {
        $mk = function (array $its, string $label) use (&$L, &$payTot, $cfg, $taxFree) {
            $sA = 0.0; $sT = 0.0; $nos = [];
            foreach ($its as $k => $it) {
                $sA += abs((float)$it['amount']); $nos[] = (string)$it['src_no'];
                $free = array_key_exists($k, $taxFree) ? !empty($taxFree[$k]) : !empty($it['tax_free']);   // 取消「計稅」＝不記折讓稅額
                if (!$free) $sT += (float)($it['apa_tax'] ?? 0);
            }
            $L[] = ['code' => '5204000', 'name' => '進貨折讓', 'side' => 'C', 'amount' => round($sA, 2), 'auto' => 1, 'memo' => mb_substr($label, 0, 100)];
            $L[] = ['code' => $cfg['ap_tax']['code'], 'name' => $cfg['ap_tax']['name'], 'side' => 'C', 'amount' => round($sT, 2), 'auto' => 1, 'memo' => '折讓稅額 ' . mb_substr($label, 0, 80)];
            $payTot -= $sA + $sT;
        };
        if ($apaMode === 'split') { foreach ($apaItems as $k => $it) $mk([$k => $it], (string)$it['src_no']); }
        else $mk($apaItems, implode('、', array_map(fn($it) => (string)$it['src_no'], $apaItems)));
    }
    $L[] = ['code' => $cfg['ap_pay']['code'], 'name' => $cfg['ap_pay']['name'], 'side' => $payTot < 0 ? 'D' : 'C', 'amount' => round(abs($payTot), 2), 'auto' => 1, 'memo' => ''];
    return array_values(array_filter($L, fn($l) => $l['amount'] > 0.004));
}

/** 退貨明細逐筆進位（rf），零頭差併入金額最大的一筆，使合計等於 $retRf（銷貨退回「每筆分開」用） */
function acc_vch_ret_fix(array $rets, callable $rf, float $retRf): array
{
    if (!$rets) return [];
    $agg = [];   // 同一個 IR 單號的多筆明細合併成一列
    foreach ($rets as $r) { $k = (string)$r['no']; if (!isset($agg[$k])) $agg[$k] = ['no' => $k, 'amt' => 0.0]; $agg[$k]['amt'] += (float)$r['amt']; }
    $rets = array_values($agg);
    $sum = 0.0; $mi = 0;
    foreach ($rets as $i => $r) { $rets[$i]['amt'] = (float)$rf(round((float)$r['amt'], 2)); $sum += $rets[$i]['amt']; if ($rets[$i]['amt'] > $rets[$mi]['amt']) $mi = $i; }
    $diff = round($retRf - $sum, 2);
    if (abs($diff) > 0.001) $rets[$mi]['amt'] = round($rets[$mi]['amt'] + $diff, 2);
    return $rets;
}

/** 銷貨退回分錄：合併＝一列、摘要寫 IR 單號；分開＝每筆退貨明細各一列、摘要寫該筆 IR 單號 */
function acc_vch_ret_rows(array $cfg, float $ret, array $rets, bool $split, string $fallback, int $man = 0): array
{
    if ($ret <= 0.004) return [];
    $mk = fn(float $amt, string $memo) => ['code' => $cfg['ar_ret']['code'], 'name' => $cfg['ar_ret']['name'], 'side' => 'D', 'amount' => $amt, 'auto' => 1, 'man' => $man, 'memo' => $memo];
    if ($split && count($rets) > 1) {
        $o = [];
        foreach ($rets as $r) $o[] = $mk((float)$r['amt'], (string)$r['no'] !== '' ? (string)$r['no'] : $fallback);
        return $o;
    }
    $nos = [];
    foreach ($rets as $r) if ((string)$r['no'] !== '') $nos[(string)$r['no']] = true;
    return [$mk($ret, $nos ? mb_substr(implode('、', array_keys($nos)), 0, 100) : $fallback)];
}

/** 由傳票金額組出自動分錄（借貸一律正數；淨額為負＝退貨大於出貨，借貸對調） */
function acc_vch_auto_lines(PDO $db, string $side, float $net, ?array $parts = null, ?array $expGroups = null): array
{
    $cfg = acc_vch_acct_cfg($db);
    $rate = acc_tax_rate($db);
    if ($side === 'ar' && $parts !== null) {
        // 應收：收入與退回分開列示；銷項稅額只列一行，以（出貨－退貨）淨額計算；應收帳款以含稅淨額入帳
        $ship = (float)$parts['ship']; $ret = (float)$parts['ret'];
        $disc = (float)($parts['disc'] ?? 0);
        $netAmt = round($ship - $ret - $disc, 2); $neg = $netAmt < 0;
        $tax = (float)round(abs($netAmt) * $rate);
        $L = [];
        if (!empty($parts['groups'])) {
            // 多張發票：每張發票各自一組（應收帳款、退回、折讓、銷項稅額、銷貨收入）
            foreach ($parts['groups'] as $g) {
                $gman = !empty($g['man']) ? 1 : 0;
                if (($g['inv_tot'] ?? 0) > 0) {
                    // 已開發票：應收＝發票含稅總額、稅額＝發票稅額，銷貨收入由借貸平衡反推
                    $gm = $g['inv'] !== '' ? '發票 ' . $g['inv'] : '';
                    $it = (float)$g['inv_tot']; $ix = (float)$g['inv_tax'];
                    $L[] = ['code' => $cfg['ar_recv']['code'], 'name' => $cfg['ar_recv']['name'], 'side' => 'D', 'amount' => $it, 'auto' => 1, 'man' => $gman, 'memo' => $gm];
                    foreach (acc_vch_ret_rows($cfg, (float)$g['ret'], $g['rets'] ?? [], !empty($parts['ret_split']), $gm, $gman) as $rl) $L[] = $rl;
                    $L[] = ['code' => '4103000', 'name' => '銷貨折讓', 'side' => 'D', 'amount' => (float)$g['disc'], 'auto' => 1, 'man' => $gman,
                            'memo' => $g['disc'] > 0 ? acc_disc_pct_txt($parts['disc_pct'] ?? 0) . '%折扣' : ''];
                    $L[] = ['code' => $cfg['ar_tax']['code'], 'name' => $cfg['ar_tax']['name'], 'side' => 'C', 'amount' => $ix, 'auto' => 1, 'man' => $gman, 'memo' => $gm];
                    $L[] = ['code' => $cfg['ar_rev']['code'], 'name' => $cfg['ar_rev']['name'], 'side' => 'C',
                            'amount' => round($it + (float)$g['ret'] + (float)$g['disc'] - $ix, 2), 'auto' => 1, 'man' => $gman, 'memo' => $gm];
                    continue;
                }
                $gn = round($g['ship'] - $g['ret'] - $g['disc'], 2);
                $gt = (float)round(abs($gn) * $rate);
                $gm = $g['inv'] !== '' ? '發票 ' . $g['inv'] : '';
                $L[] = ['code' => $cfg['ar_recv']['code'], 'name' => $cfg['ar_recv']['name'], 'side' => $gn < 0 ? 'C' : 'D',
                        'amount' => round(abs($gn) + $gt, 2), 'auto' => 1, 'man' => $gman, 'memo' => $gm];
                foreach (acc_vch_ret_rows($cfg, (float)$g['ret'], $g['rets'] ?? [], !empty($parts['ret_split']), $gm, $gman) as $rl) $L[] = $rl;
                $L[] = ['code' => '4103000', 'name' => '銷貨折讓', 'side' => 'D', 'amount' => (float)$g['disc'], 'auto' => 1, 'man' => $gman,
                        'memo' => $g['disc'] > 0 ? acc_disc_pct_txt($parts['disc_pct'] ?? 0) . '%折扣' : ''];
                $L[] = ['code' => $cfg['ar_tax']['code'], 'name' => $cfg['ar_tax']['name'], 'side' => $gn < 0 ? 'D' : 'C', 'amount' => $gt, 'auto' => 1, 'man' => $gman, 'memo' => $gm];
                $L[] = ['code' => $cfg['ar_rev']['code'], 'name' => $cfg['ar_rev']['name'], 'side' => 'C', 'amount' => (float)$g['ship'], 'auto' => 1, 'man' => $gman, 'memo' => $gm];
            }
            return array_values(array_filter($L, fn($l) => $l['amount'] > 0.004));
        } else
        $L[] = ['code' => $cfg['ar_recv']['code'], 'name' => $cfg['ar_recv']['name'], 'side' => $neg ? 'C' : 'D', 'amount' => round(abs($netAmt) + $tax, 2), 'auto' => 1, 'memo' => ''];
        foreach (acc_vch_ret_rows($cfg, $ret, $parts['rets'] ?? [], !empty($parts['ret_split']), '') as $rl) $L[] = $rl;
        // 客戶折扣：借「銷貨折讓」4103000，備註 ?%折扣
        $L[] = ['code' => '4103000', 'name' => '銷貨折讓', 'side' => 'D', 'amount' => $disc, 'auto' => 1,
                'memo' => $disc > 0 ? acc_disc_pct_txt($parts['disc_pct'] ?? 0) . '%折扣' : ''];
        $L[] = ['code' => $cfg['ar_tax']['code'],  'name' => $cfg['ar_tax']['name'],  'side' => $neg ? 'D' : 'C', 'amount' => $tax, 'auto' => 1, 'memo' => ''];
        $L[] = ['code' => $cfg['ar_rev']['code'],  'name' => $cfg['ar_rev']['name'],  'side' => 'C', 'amount' => $ship, 'auto' => 1, 'memo' => ''];
        return array_values(array_filter($L, fn($l) => $l['amount'] > 0.004));
    }
    $tax = round(abs($net) * $rate);
    if ($side === 'ap' && $parts !== null && isset($parts['tax_base']) && $parts['tax_base'] !== null) {
        $tb = (float)$parts['tax_base'];
        $tax = round(max(0.0, $net < 0 ? -$tb : $tb) * $rate);   // 稅額只算應稅明細
    }
    $net = round($net, 2);
    $abs = abs($net);
    $neg = $net < 0;
    $L = [];
    if ($side === 'ar') {
        $L[] = ['code' => $cfg['ar_recv']['code'], 'name' => $cfg['ar_recv']['name'], 'side' => $neg ? 'C' : 'D', 'amount' => round($abs + $tax, 2), 'auto' => 1, 'memo' => ''];
        $L[] = ['code' => $cfg['ar_tax']['code'],  'name' => $cfg['ar_tax']['name'],  'side' => $neg ? 'D' : 'C', 'amount' => (float)$tax, 'auto' => 1, 'memo' => ''];
        $L[] = ['code' => $cfg['ar_rev']['code'],  'name' => $cfg['ar_rev']['name'],  'side' => $neg ? 'D' : 'C', 'amount' => $abs, 'auto' => 1, 'memo' => ''];
    } else {
        if ($expGroups) {
            // 依單號開頭分組的進貨類科目（同科目合併）；各組淨額為負者借貸對調
            $by = [];
            foreach ($expGroups as $g) {
                $k = $g['code'];
                if (!isset($by[$k])) $by[$k] = ['name' => $g['name'], 'amt' => 0.0];
                $by[$k]['amt'] += (float)$g['amount'];
            }
            foreach ($by as $code => $g) $L[] = ['code' => $code, 'name' => $g['name'], 'side' => $g['amt'] < 0 ? 'C' : 'D', 'amount' => round(abs($g['amt']), 2), 'auto' => 1, 'memo' => ''];
        } else
        $L[] = ['code' => $cfg['ap_exp']['code'], 'name' => $cfg['ap_exp']['name'], 'side' => $neg ? 'C' : 'D', 'amount' => $abs, 'auto' => 1, 'memo' => ''];
        $L[] = ['code' => $cfg['ap_tax']['code'], 'name' => $cfg['ap_tax']['name'], 'side' => $neg ? 'C' : 'D', 'amount' => (float)$tax, 'auto' => 1, 'memo' => ''];
        $payS = ($neg ? -1 : 1) * ($abs + $tax) + (float)($parts['extra_net'] ?? 0);   // 追加科目淨額併入應付帳款
        $L[] = ['code' => $cfg['ap_pay']['code'], 'name' => $cfg['ap_pay']['name'], 'side' => $payS < 0 ? 'D' : 'C', 'amount' => round(abs($payS), 2), 'auto' => 1, 'memo' => ''];
    }
    return array_values(array_filter($L, fn($l) => $l['amount'] > 0.004));
}

/** 檢查使用者另加的科目列；回 [lines, 錯誤訊息|null] */
function acc_vch_clean_extra(PDO $db, array $extra): array
{
    $out = [];
    foreach ($extra as $i => $e) {
        $code = trim((string)($e['code'] ?? '')); $name = trim((string)($e['name'] ?? ''));
        $amt = round((float)($e['amount'] ?? 0), 2);
        $n = $i + 1;
        if (!preg_match('/^\d{4,10}$/', $code)) return [[], "追加科目第 {$n} 列：科目代號須為 4~10 位數字"];
        // 科目名稱一律取自科目表，不接受自填
        $q = $db->prepare("SELECT name FROM acc_account WHERE code=?"); $q->execute([$code]);
        $name = (string)$q->fetchColumn();
        if ($name === '') return [[], "追加科目第 {$n} 列：科目 {$code} 不在科目表，請先到科目表新增"];
        if (mb_strlen($name) > 40) return [[], "追加科目第 {$n} 列：科目名稱過長"];
        if ($amt <= 0) return [[], "追加科目第 {$n} 列：金額須大於 0"];
        // 使用者在畫面選的借貸方向優先（例：進貨退出 5203000 要記貸方），沒選才依科目首碼判定
        $side = in_array($e['side'] ?? '', ['D', 'C'], true) ? $e['side'] : acc_vch_side_of_code($code);
        if ($side === null) return [[], "追加科目第 {$n} 列：科目 {$code} 無法由編號判定借貸，請選擇借方或貸方"];
        $out[] = ['code' => $code, 'name' => $name, 'side' => $side, 'amount' => $amt, 'auto' => 0, 'tax' => !empty($e['tax']) ? 1 : 0, 'memo' => mb_substr(trim((string)($e['memo'] ?? '')), 0, 100)];
    }
    return [$out, null];
}

function acc_vch_lines_balance(array $lines): array
{
    $d = 0.0; $c = 0.0;
    foreach ($lines as $l) { if ($l['side'] === 'D') $d += $l['amount']; else $c += $l['amount']; }
    return [round($d, 2), round($c, 2)];
}

/** 簽章欄位（製單＝建立者，不在此列） */
function acc_vch_sign_slots(): array
{
    return ['approve' => '核准', 'accountant' => '會計', 'review' => '覆核', 'cashier' => '出納', 'posting' => '登帳'];
}

function acc_voucher_sign(PDO $db, int $id, string $slot, string $mode, string $userName): array
{
    acc_voucher_ensure($db);
    if (!isset(acc_vch_sign_slots()[$slot])) return ['success' => false, 'message' => '簽章欄位不正確'];
    $q = $db->prepare("SELECT status, sign_json FROM acc_voucher WHERE voucher_id=?"); $q->execute([$id]);
    $v = $q->fetch(PDO::FETCH_ASSOC);
    if (!$v) return ['success' => false, 'message' => '找不到傳票'];
    if ($v['status'] === 'void') return ['success' => false, 'message' => '已作廢的傳票不可簽章'];
    if ($rl = acc_vr_lock($db, 'voucher', $id)) return ['success' => false, 'message' => $rl];
    $s = json_decode((string)$v['sign_json'], true); if (!is_array($s)) $s = [];
    if ($mode === 'clear') unset($s[$slot]);
    else {
        if (!empty($s[$slot])) return ['success' => false, 'message' => acc_vch_sign_slots()[$slot] . '欄已有人簽章，請先由管理員取消'];
        $s[$slot] = ['name' => $userName, 'date' => (string)$db->query('SELECT CURDATE()')->fetchColumn()];
    }
    $db->prepare("UPDATE acc_voucher SET sign_json=? WHERE voucher_id=?")->execute([json_encode($s, JSON_UNESCAPED_UNICODE), $id]);
    return ['success' => true, 'signs' => $s];
}

/* ══ 訂單預收／無單據傳票 ═════════════════════════════════════════════ */

const ACC_VCH_PREPAY = ['2251000', '預收貨款'];

/** 搜尋訂單（客戶ID／客戶名稱／訂單編號／料號／客戶單號 模糊），附已預收金額 */
function acc_voucher_order_search(PDO $db, string $kw, string $cust = ''): array
{
    acc_voucher_ensure($db);
    $w = ["(ot.Order_status IS NULL OR ot.Order_status <> 6)", "ot.Order_oo IS NOT NULL", "TRIM(ot.Order_oo)<>''"];
    $p = [];
    $n = 0;
    // 獨立的客戶篩選（客戶ID／名稱模糊，空白分隔多詞皆需命中）
    foreach (preg_split('/\s+/u', trim($cust), -1, PREG_SPLIT_NO_EMPTY) as $i => $t) {
        $n++;
        $w[] = "(ot.Client_name LIKE :c$i OR ot.Client_name_ID LIKE :c$i OR cl.customer LIKE :c$i OR cl.customer_id LIKE :c$i)";
        $p[":c$i"] = '%' . $t . '%';
    }
    foreach (preg_split('/\s+/u', trim($kw), -1, PREG_SPLIT_NO_EMPTY) as $i => $t) {
        $n++;
        $w[] = "(ot.Order_oo LIKE :k$i OR ot.d_id LIKE :k$i OR ot.C_order LIKE :k$i OR ot.Client_name LIKE :k$i
                 OR ot.Client_name_ID LIKE :k$i OR cl.customer LIKE :k$i OR cl.customer_id LIKE :k$i)";
        $p[":k$i"] = '%' . $t . '%';
    }
    if (!$n) return ['rows' => []];
    $q = $db->prepare("SELECT ot.Order_id, ot.Order_oo, ot.d_id, COALESCE(ot.C_order,'') c_order, ot.Client_name, ot.Client_name_ID, ot.Qty,
                              ROUND(COALESCE(ot.Qty,0)*COALESCE(ot.unit_price,0),2) order_amt, COALESCE(ot.unit_price,0) unit_price,
                              DATE_FORMAT(ot.Order_date,'%Y-%m-%d') order_date, COALESCE(cl.customer, ot.Client_name) client_display, cl.customer_id
                       FROM order_track ot LEFT JOIN customer_list cl ON cl.customer_id=ot.Client_name_ID
                       WHERE " . implode(' AND ', $w) . " ORDER BY ot.Order_id DESC LIMIT 60");
    $q->execute($p);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    $pre = acc_voucher_prepaid_map($db, array_column($rows, 'Order_id'));
    foreach ($rows as &$r) $r['prepaid'] = $pre[(int)$r['Order_id']]['amount'] ?? 0;
    return ['rows' => $rows];
}

/** 訂單已預收（有效的訂單預收傳票，貸方預收貨款合計）：[order_id => ['amount','cnt','nos']] */
function acc_voucher_prepaid_map(PDO $db, array $orderIds): array
{
    $ids = array_values(array_filter(array_map('intval', $orderIds)));
    if (!$ids) return [];
    acc_voucher_ensure($db);
    $q = $db->query("SELECT vo.order_id, SUM(COALESCE(vo.amount, (SELECT SUM(l.amount) FROM acc_voucher_line l WHERE l.voucher_id=v.voucher_id AND l.code='" . ACC_VCH_PREPAY[0] . "' AND l.side='C'))) amt,
                            COUNT(DISTINCT v.voucher_id) cnt, GROUP_CONCAT(DISTINCT v.voucher_no SEPARATOR '、') nos
                     FROM acc_voucher_order vo JOIN acc_voucher v ON v.voucher_id=vo.voucher_id AND v.status='open'
                     WHERE vo.order_id IN (" . implode(',', $ids) . ") GROUP BY vo.order_id");
    $m = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $m[(int)$r['order_id']] = ['amount' => (float)$r['amt'], 'cnt' => (int)$r['cnt'], 'nos' => (string)$r['nos']];
    return $m;
}

/** 客戶溢繳（收款單未沖帳餘額）合計 */
function acc_customer_overpaid(PDO $db, string $customerId): float
{
    if ($customerId === '') return 0.0;
    try {
        $q = $db->prepare("SELECT COALESCE(SUM(r.amount + IF(r.settle_extra=1, COALESCE(r.deduct_amt,0)+COALESCE(r.fee,0), 0)
                              - COALESCE((SELECT SUM(a.amount) FROM acc_receipt_alloc a WHERE a.receipt_id=r.receipt_id),0)),0)
                           FROM acc_receipt r WHERE r.customer_id=?");
        $q->execute([$customerId]);
        return max(0.0, round((float)$q->fetchColumn(), 2));
    } catch (Throwable $e) { return 0.0; }
}

/** 驗證手動分錄；回 [lines, 錯誤|null] */
function acc_vch_clean_lines(PDO $db, array $lines): array
{
    $out = [];
    foreach ($lines as $i => $l) {
        $n = $i + 1;
        $code = trim((string)($l['code'] ?? ''));
        if (!preg_match('/^\d{4,10}$/', $code)) return [[], "分錄第 {$n} 列：科目代號須為 4~10 位數字"];
        $q = $db->prepare("SELECT name FROM acc_account WHERE code=?"); $q->execute([$code]);
        $name = (string)$q->fetchColumn();
        if ($name === '') return [[], "分錄第 {$n} 列：科目 {$code} 不在科目表"];
        $amt = round((float)($l['amount'] ?? 0), 2);
        if ($amt <= 0) return [[], "分錄第 {$n} 列：金額須大於 0"];
        $out[] = ['code' => $code, 'name' => $name, 'side' => ($l['side'] ?? '') === 'C' ? 'C' : 'D', 'amount' => $amt,
                  'memo' => mb_substr(trim((string)($l['memo'] ?? '')), 0, 100)];
    }
    if (count($out) < 2) return [[], '分錄至少要有一借一貸'];
    return [$out, null];
}

/** 開立訂單預收（kind=order）或無單據（kind=free）傳票 */
function acc_voucher_create_manual(PDO $db, string $kind, array $orderAmts, string $partyName, string $date, ?string $no, string $note, array $lines, string $userName): array
{
    acc_voucher_ensure($db);
    acc_vch_account_upsert($db, ACC_VCH_PREPAY[0], ACC_VCH_PREPAY[1]);   // DDL／寫入放在交易外
    $kind = $kind === 'order' ? 'order' : 'free';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) return ['success' => false, 'message' => '傳票日期格式錯誤'];
    $no = acc_vch_no_normalize((string)$no, $date);
    if ($no === '') return ['success' => false, 'message' => '請先填 ERP 傳票號碼再開立傳票'];
    [$noErr, $noDate] = acc_vch_no_check($no);
    if ($noErr) return ['success' => false, 'message' => $noErr];
    if ($noDate !== $date) return ['success' => false, 'message' => '傳票號碼裡的日期（' . $noDate . '）與傳票日期（' . $date . '）不一致'];
    $q = $db->prepare("SELECT voucher_id FROM acc_voucher WHERE voucher_no=? LIMIT 1"); $q->execute([$no]);
    if ($q->fetchColumn()) return ['success' => false, 'message' => '傳票號碼 ' . $no . ' 已存在'];
    [$cl, $err] = acc_vch_clean_lines($db, $lines);
    if ($err) return ['success' => false, 'message' => $err];
    [$dSum, $cSum] = acc_vch_lines_balance($cl);
    if (abs($dSum - $cSum) > 0.009) return ['success' => false, 'message' => '借貸不平衡：借方 ' . number_format($dSum, 2) . '、貸方 ' . number_format($cSum, 2)];
    $ords = []; $partyId = null; $oAmt = [];
    if ($kind === 'order') {
        foreach ($orderAmts as $oa) { $oid = (int)($oa['order_id'] ?? 0); if ($oid > 0) $oAmt[$oid] = round((float)($oa['amount'] ?? 0), 2); }
        if (!$oAmt) return ['success' => false, 'message' => '請先選定訂單'];
        $q = $db->prepare("SELECT ot.Order_id, ot.Order_oo, ot.d_id, COALESCE(ot.C_order,'') c_order, ot.Client_name, ot.Client_name_ID,
                                  COALESCE(cl.customer, ot.Client_name) cname, cl.customer_id
                           FROM order_track ot LEFT JOIN customer_list cl ON cl.customer_id=ot.Client_name_ID WHERE ot.Order_id=?");
        $keys = [];
        foreach ($oAmt as $oid => $amt) {
            $q->execute([$oid]); $o = $q->fetch(PDO::FETCH_ASSOC);
            if (!$o) return ['success' => false, 'message' => '訂單不存在（id ' . $oid . '）'];
            if (!($amt > 0)) return ['success' => false, 'message' => '訂單 ' . $o['Order_oo'] . ' 的預收金額須大於 0'];
            $o['pid'] = $o['customer_id'] ?: ($o['Client_name_ID'] ?: null);
            $keys[(string)($o['pid'] ?: $o['cname'])] = 1;
            $ords[] = $o;
        }
        if (count($keys) > 1) return ['success' => false, 'message' => '一張傳票只能包含同一個客戶的訂單'];
        $partyName = (string)$ords[0]['cname']; $partyId = $ords[0]['pid'];
        $preSum = 0.0;
        foreach ($cl as $l) if ($l['code'] === ACC_VCH_PREPAY[0] && $l['side'] === 'C') $preSum += $l['amount'];
        if ($preSum <= 0) return ['success' => false, 'message' => '訂單預收傳票貸方須有 ' . ACC_VCH_PREPAY[0] . ' ' . ACC_VCH_PREPAY[1]];
        $taxSum = 0.0;   // 含稅預收：各訂單金額＝貸方預收貨款＋銷項稅額
        foreach ($cl as $l) if ($l['code'] === '2281000' && $l['side'] === 'C') $taxSum += $l['amount'];
        $oSum = array_sum($oAmt);
        if (abs($preSum - $oSum) > 0.009 && abs($preSum + $taxSum - $oSum) > 0.009) return ['success' => false, 'message' => '各訂單預收金額合計（' . number_format($oSum, 2) . '）須等於分錄貸方預收貨款（' . number_format($preSum, 2) . '）' . ($taxSum > 0 ? '加銷項稅額（' . number_format($taxSum, 2) . '）' : '')];
    }
    try {
        $db->beginTransaction();
        $db->prepare("INSERT INTO acc_voucher (voucher_no,voucher_date,side,kind,party_id,party_name,billing_month,total_amount,item_cnt,note,created_by)
                      VALUES (?,?,?,?,?,?,?,?,0,?,?)")
           ->execute([$no, $date, $kind === 'order' ? 'ar' : 'fr', $kind, $partyId, mb_substr($partyName, 0, 100), substr($date, 0, 7), $dSum, mb_substr($note, 0, 300), $userName]);
        $vid = (int)$db->lastInsertId();
        $ins = $db->prepare("INSERT INTO acc_voucher_line (voucher_id,seq,code,name,side,amount,is_auto,memo) VALUES (?,?,?,?,?,?,0,?)");
        foreach ($cl as $i => $l) $ins->execute([$vid, $i + 1, $l['code'], $l['name'], $l['side'], $l['amount'], $l['memo'] ?: null]);
        $oi = $db->prepare("INSERT INTO acc_voucher_order (voucher_id,order_id,order_no,c_order,client_id,client_name,part_no,amount) VALUES (?,?,?,?,?,?,?,?)");
        foreach ($ords as $o) $oi->execute([$vid, $o['Order_id'], $o['Order_oo'], $o['c_order'], $partyId, $partyName, $o['d_id'], $oAmt[(int)$o['Order_id']]]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '建立傳票失敗：' . $e->getMessage()];
    }
    return ['success' => true, 'voucher_id' => $vid, 'total' => $dSum, 'message' => '已建立傳票，合計 ' . number_format($dSum)];
}

/**
 * 無單據發票（MAN）→ 開立傳票。分錄＝借應收帳款（含稅）、貸銷項稅額、貸銷貨收入，金額一律取發票本身；
 * 傳票明細以 (MAN, -item_id) 連回發票（發票清單的「傳票」欄、acc_manual_invoice_voucher_ok 都靠這個連結）。
 */
function acc_manual_invoice_voucher(PDO $db, int $invoiceId, string $date, ?string $no, string $note, string $userName): array
{
    acc_voucher_ensure($db);   // DDL 在交易外
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) return ['success' => false, 'message' => '傳票日期格式錯誤'];
    $no = acc_vch_no_normalize((string)$no, $date);
    if ($no === '') return ['success' => false, 'message' => '請先填 ERP 傳票號碼再開立傳票'];
    [$noErr, $noDate] = acc_vch_no_check($no);
    if ($noErr) return ['success' => false, 'message' => $noErr];
    if ($noDate !== $date) return ['success' => false, 'message' => '傳票號碼裡的日期（' . $noDate . '）與傳票日期（' . $date . '）不一致'];
    $q = $db->prepare("SELECT voucher_id FROM acc_voucher WHERE voucher_no=? LIMIT 1"); $q->execute([$no]);
    if ($q->fetchColumn()) return ['success' => false, 'message' => '傳票號碼 ' . $no . ' 已存在'];
    $q = $db->prepare("SELECT * FROM acc_invoice WHERE invoice_id=? AND doc_type='INVOICE'"); $q->execute([$invoiceId]);
    $inv = $q->fetch(PDO::FETCH_ASSOC);
    if (!$inv || $inv['status'] === 'void') return ['success' => false, 'message' => '找不到有效的發票'];
    $q = $db->prepare("SELECT * FROM acc_invoice_item WHERE invoice_id=? AND src_type='MAN' ORDER BY item_id"); $q->execute([$invoiceId]);
    $items = $q->fetchAll(PDO::FETCH_ASSOC);
    if (!$items) return ['success' => false, 'message' => '這不是無單據發票，請由對帳作業開傳票'];
    $chk = $db->prepare("SELECT v.voucher_no FROM acc_voucher_item vi JOIN acc_voucher v ON v.voucher_id=vi.voucher_id AND v.status<>'void' WHERE vi.src_type='MAN' AND vi.src_id=? LIMIT 1");
    foreach ($items as $it) { $chk->execute([(int)$it['src_id']]); if ($x = $chk->fetchColumn()) return ['success' => false, 'message' => '這張發票已有傳票 ' . $x]; }
    $net = round((float)$inv['sales_amount']); $tax = round((float)$inv['tax_amount']); $tot = round($net + $tax, 2);
    if ($net <= 0) return ['success' => false, 'message' => '發票未稅金額須大於 0'];
    $cfg = acc_vch_acct_cfg($db);
    $isPre = !empty($inv['is_prepay']);
    $memo = ($isPre ? '預收貨款發票 #' : '無單據發票 #') . $invoiceId . ($inv['invoice_no'] ? ' ' . $inv['invoice_no'] : '');
    $revCode = $isPre ? ACC_VCH_PREPAY[0] : $cfg['ar_rev']['code'];   // 預收貨款：貸方科目改用 2251000 預收貨款
    $revName = $isPre ? ACC_VCH_PREPAY[1] : $cfg['ar_rev']['name'];
    if ($isPre) acc_vch_account_upsert($db, ACC_VCH_PREPAY[0], ACC_VCH_PREPAY[1]);   // 寫入放在交易外
    $ords = [];
    if ($isPre) {
        $q = $db->prepare("SELECT io.order_id, io.amount, ot.Order_oo, ot.d_id, COALESCE(ot.C_order,'') c_order
                           FROM acc_invoice_order io JOIN order_track ot ON ot.Order_id=io.order_id WHERE io.invoice_id=? ORDER BY io.id");
        $q->execute([$invoiceId]); $ords = $q->fetchAll(PDO::FETCH_ASSOC);
        if (!$ords) return ['success' => false, 'message' => '這張預收貨款發票沒有綁定訂單，無法開傳票'];
    }
    $lines = [
        ['code' => $cfg['ar_recv']['code'], 'name' => $cfg['ar_recv']['name'], 'side' => 'D', 'amount' => $tot],
        ['code' => $cfg['ar_tax']['code'],  'name' => $cfg['ar_tax']['name'],  'side' => 'C', 'amount' => $tax],
        ['code' => $revCode,                'name' => $revName,                 'side' => 'C', 'amount' => $net],
    ];
    $lines = array_values(array_filter($lines, fn($l) => $l['amount'] > 0.004));
    try {
        $db->beginTransaction();
        $db->prepare("INSERT INTO acc_voucher (voucher_no,voucher_date,side,kind,party_id,party_name,billing_month,total_amount,item_cnt,note,created_by)
                      VALUES (?,?,?,?,?,?,?,?,?,?,?)")
           ->execute([$no, $date, 'ar', $isPre ? 'order' : 'free', $inv['customer_id'] ?: null, mb_substr((string)$inv['customer_name'], 0, 100), $inv['billing_month'], $tot, count($items),
                      mb_substr(trim($note) !== '' ? $note : (string)$inv['note'], 0, 300), $userName]);
        $vid = (int)$db->lastInsertId();
        $insL = $db->prepare("INSERT INTO acc_voucher_line (voucher_id,seq,code,name,side,amount,is_auto,memo) VALUES (?,?,?,?,?,?,1,?)");
        foreach ($lines as $i => $l) $insL->execute([$vid, $i + 1, $l['code'], $l['name'], $l['side'], $l['amount'], $memo]);
        $insI = $db->prepare("INSERT INTO acc_voucher_item (voucher_id,src_type,src_id,src_no,src_date,product_id,spec,qty,unit_price,amount) VALUES (?,?,?,?,?,NULL,?,?,?,?)");
        foreach ($items as $it) $insI->execute([$vid, 'MAN', (int)$it['src_id'], $it['src_no'], $it['src_date'], mb_substr((string)$it['spec'], 0, 200), $it['qty'], $it['unit_price'], $it['amount']]);
        if ($ords) {   // 預收：訂單／料號綁定（同「開立傳票」的訂單預收，一張傳票可含多張訂單）
            $oi = $db->prepare("INSERT INTO acc_voucher_order (voucher_id,order_id,order_no,c_order,client_id,client_name,part_no,amount) VALUES (?,?,?,?,?,?,?,?)");
            foreach ($ords as $o) $oi->execute([$vid, $o['order_id'], $o['Order_oo'], $o['c_order'], $inv['customer_id'] ?: null, mb_substr((string)$inv['customer_name'], 0, 60), $o['d_id'], $o['amount']]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['success' => false, 'message' => '建立傳票失敗：' . $e->getMessage()];
    }
    return ['success' => true, 'voucher_id' => $vid, 'total' => $tot, 'message' => '已建立傳票 ' . $no . '，合計 ' . number_format($tot)];
}

/** 這批出貨明細所屬訂單的預收可沖餘額：['avail'=>合計, 'orders'=>[order_id=>['bal','no']]]（餘額＝預收傳票貸方 2251000 － 已沖用） */
function acc_vch_prepay_avail(PDO $db, array $pick): array
{
    acc_voucher_ensure($db);
    $isIds = [];
    foreach ($pick as $it) if (strtoupper((string)$it['src_type']) === 'IS') $isIds[] = (int)$it['src_id'];
    $isIds = array_values(array_unique(array_filter($isIds)));
    if (!$isIds) return ['avail' => 0.0, 'orders' => []];
    $in = implode(',', $isIds);
    $oids = [];
    foreach ($db->query("SELECT Order_id FROM is_list WHERE IS_id IN ($in) AND Order_id IS NOT NULL
                         UNION SELECT Order_id FROM is_order_map WHERE IS_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN) as $o) $oids[(int)$o] = true;
    $oids = array_keys($oids);
    sort($oids);
    // 發票上已記錄的「扣除預收」（acc_prepay_deduct）：以發票實際扣的為準（不論出貨單／預收傳票有沒有綁訂單）。
    // 這種預收不是減少應收，而是「應收＝發票金額不變、銷貨收入加回、另借預收貨款」，所以與訂單那一路（ded 之外的 avail）分開回傳
    $ded = 0.0; $dedOrders = []; $dedNos = [];
    try {
        $dRows = $db->query("SELECT d.id, d.order_id, d.net_amount, d.invoice_id FROM acc_prepay_deduct d
                          JOIN acc_invoice i ON i.invoice_id=d.invoice_id AND i.status<>'void'
                          WHERE d.invoice_id IN (SELECT invoice_id FROM acc_invoice_item WHERE src_type='IS' AND src_id IN ($in))")->fetchAll(PDO::FETCH_ASSOC);
        if ($dRows) {
            $invIds = array_values(array_unique(array_map(fn($r) => (int)$r['invoice_id'], $dRows)));
            $uq = $db->query("SELECT COALESCE(SUM(u.amount),0) FROM acc_voucher_prepay_use u
                              JOIN acc_voucher v ON v.voucher_id=u.voucher_id AND v.status='open'
                              WHERE u.voucher_id IN (SELECT vi.voucher_id FROM acc_voucher_item vi
                                  JOIN acc_invoice_item ii ON ii.src_type=vi.src_type AND ii.src_id=vi.src_id
                                  WHERE ii.invoice_id IN (" . implode(',', $invIds) . "))");
            $usedInv = (float)$uq->fetchColumn();
            foreach ($dRows as $r) { $oid = (int)$r['order_id']; $dedOrders[$oid] = ($dedOrders[$oid] ?? 0) + (float)$r['net_amount']; $ded += (float)$r['net_amount']; }
            $ded = round($ded - $usedInv, 2);
            $nq = $db->query("SELECT DISTINCT pi.invoice_no FROM acc_prepay_deduct d
                              JOIN acc_invoice pi ON pi.status<>'void' AND pi.invoice_id IN " . str_replace('vo.voucher_id', 'd.voucher_id', acc_prepay_inv_ids_sql()) . "
                              WHERE d.id IN (" . implode(',', array_map(fn($r) => (int)$r['id'], $dRows)) . ") AND pi.invoice_no<>''");
            $dedNos = $nq->fetchAll(PDO::FETCH_COLUMN);
            if ($ded <= 0.004) { $ded = 0.0; $dedOrders = []; $dedNos = []; }
            else $oids = array_values(array_diff($oids, array_keys($dedOrders)));   // 這些訂單已由發票扣預收處理，不再走訂單沖抵
        }
    } catch (Throwable $e) { $ded = 0.0; $dedOrders = []; $dedNos = []; }
    if (!$oids) return ['avail' => 0.0, 'orders' => [], 'ded' => $ded, 'ded_orders' => $dedOrders, 'ded_nos' => $dedNos];
    $pre = acc_voucher_prepaid_map($db, $oids);
    $use = [];
    $q = $db->query("SELECT u.order_id, SUM(u.amount) a FROM acc_voucher_prepay_use u JOIN acc_voucher v ON v.voucher_id=u.voucher_id AND v.status='open'
                     WHERE u.order_id IN (" . implode(',', $oids) . ") GROUP BY u.order_id");
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $use[(int)$r['order_id']] = (float)$r['a'];
    $no = [];
    $q = $db->query("SELECT Order_id, Order_oo FROM order_track WHERE Order_id IN (" . implode(',', $oids) . ")");
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $no[(int)$r['Order_id']] = (string)$r['Order_oo'];
    $orders = []; $tot = 0.0;
    foreach ($oids as $o) {
        $bal = round(($pre[$o]['amount'] ?? 0) - ($use[$o] ?? 0), 2);
        if ($bal > 0.004) { $orders[$o] = ['bal' => $bal, 'no' => $no[$o] ?? (string)$o]; $tot += $bal; }
    }
    return ['avail' => round($tot, 2), 'orders' => $orders, 'ded' => $ded, 'ded_orders' => $dedOrders, 'ded_nos' => $dedNos];
}

/**
 * 批次開立傳票：開立「一個對象＋一個帳款月份」的全部未開傳票明細（單筆，由前端依序逐個呼叫）。
 * 傳票號碼由 $serialFrom 起找第一個沒被用過的流水號（V-民國年MMDD＋3碼），回傳實際用掉的流水號供前端接續。
 * 需要人工調整分錄的情形一律不開，回 status=skip 與原因；其餘比照單筆開立的預設值（四捨五入、AP 合併）。
 * 回 ['status'=>'ok'|'skip'|'fail','message'=>…,'voucher_no'=>…,'serial'=>…]
 */
function acc_voucher_batch_one(PDO $db, string $side, string $partyId, string $bm, string $date, int $serialFrom, string $userName, string $fixedNo = '', bool $confirmed = false): array
{
    $side = ($side === 'ap') ? 'ap' : 'ar';
    if (!preg_match('/^\d{4}-\d{2}$/', $bm)) return ['status' => 'fail', 'message' => '帳款月份格式錯誤'];
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $dm) || !checkdate((int)$dm[2], (int)$dm[3], (int)$dm[1])) return ['status' => 'fail', 'message' => '傳票日期格式錯誤'];
    $cand = acc_voucher_candidates($db, $side, $partyId, $bm);
    $open = array_values(array_filter($cand['items'], fn($i) => empty($i['locked'])));
    if (!$open) return ['status' => 'skip', 'message' => '沒有可開立的明細（已全數開過傳票）'];
    $net = 0.0; $why = [];
    foreach ($open as $it) $net += (float)$it['amount'];
    if (round($net, 2) <= 0) $why[] = '未稅合計為 0 或負數，需人工確認';
    if (array_filter($open, fn($i) => strtoupper((string)$i['src_type']) === 'MAN')) $why[] = '含無單據發票，分錄需手動調整';
    if ($side === 'ap') {
        if (array_filter($open, fn($i) => strtoupper((string)$i['src_type']) === 'APA')) $why[] = '含進項折讓，需確認折讓處理方式';
        $rules = acc_vch_prefix_rules($db);
        foreach ($open as $it) {
            $r = acc_vch_rule_for($rules, (string)$it['src_no']);
            if ($r && count($r['accounts']) > 1) { $why[] = '單號 ' . $it['src_no'] . ' 對應多個進貨科目，需手動選擇'; break; }
        }
        $cs = acc_sheet_get($db, 'ap', $partyId, $bm);
        if ($cs && count($cs['vendor_invs'] ?? []) > 1) $why[] = '對帳單登錄多張廠商發票，需手動確認發票對應';
    }
    if ($why) return ['status' => 'skip', 'message' => implode('；', array_unique($why))];
    $roc = sprintf('%03d', (int)$dm[1] - 1911) . $dm[2] . $dm[3];
    $q = $db->prepare("SELECT 1 FROM acc_voucher WHERE voucher_no=? LIMIT 1");
    $no = null; $sn = max(1, $serialFrom);
    $fixedNo = strtoupper(trim($fixedNo));
    if ($fixedNo !== '') {
        // 手動指定：純數字視為當日流水號；否則視為完整傳票號碼。已被使用則失敗（不自動換號）
        if (preg_match('/^\d{1,3}$/', $fixedNo)) $fixedNo = 'V-' . $roc . sprintf('%03d', (int)$fixedNo);
        elseif (!preg_match('/^[A-Z0-9\-]{3,30}$/', $fixedNo)) return ['status' => 'fail', 'message' => '指定的傳票號碼格式不正確'];
        $q->execute([$fixedNo]);
        if ($q->fetchColumn()) return ['status' => 'fail', 'message' => '指定的傳票號碼 ' . $fixedNo . ' 已被使用'];
        $no = $fixedNo; $sn = $serialFrom - 1;   // 不消耗自動流水
    } else {
        for (; $sn <= 999; $sn++) {
            $try = 'V-' . $roc . sprintf('%03d', $sn);
            $q->execute([$try]);
            if (!$q->fetchColumn()) { $no = $try; break; }
        }
        if ($no === null) return ['status' => 'fail', 'message' => '當日傳票流水號已用完（999）'];
    }
    // 有退貨或客戶折扣時，開立前須由使用者確認（回 status=confirm 附明細，前端確認後帶 confirmed=1 再呼叫）
    if (!$confirmed) {
        $shipT = 0.0; $retT = 0.0;
        foreach ($open as $it) { $a = (float)$it['amount']; if ($a >= 0) $shipT += $a; else $retT += -$a; }
        $discPct = 0.0; $discAmt = 0.0;
        if ($side === 'ar') {
            $discPct = (float)acc_disc_pct_of(acc_customer_of_name($db, $partyId));
            $discAmt = (float)acc_disc_amount(round($shipT - $retT, 2), $discPct);
            if ($discAmt <= 0) $discPct = 0.0;
        }
        if ($retT > 0 || $discAmt > 0) {
            return ['status' => 'confirm', 'ship' => round($shipT, 2), 'ret' => round($retT, 2), 'disc_pct' => $discPct,
                    'disc' => round($discAmt, 2), 'net' => round($shipT - $retT - $discAmt, 2), 'message' => '含退貨或折扣，需確認', 'voucher_no' => $no, 'serial' => $sn];
        }
    }
    $sel = array_map(fn($i) => ['src_type' => $i['src_type'], 'src_id' => $i['src_id']], $open);
    $r = acc_voucher_create($db, $side, $partyId, $bm, $date, $no, '', $sel, $userName, [], 'round', [], [], '', [], $side === 'ap' ? 'merge' : 'auto', 'merge');
    if (empty($r['success'])) return ['status' => 'fail', 'message' => (string)$r['message']];
    return ['status' => 'ok', 'message' => (string)$r['message'], 'voucher_no' => $no, 'serial' => $sn, 'voucher_id' => $r['voucher_id']];
}
