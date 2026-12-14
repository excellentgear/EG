<?php
/**
 * 收款傳票／入帳傳票／付款傳票 在「傳票管理」的查詢與修改（唯一實作）。
 *
 * 這三種傳票存在 acc_rcpt_voucher（kind=RCPT 收款、DEPOSIT 入帳）與 acc_pay_voucher，分錄是開立當下的快照（lines_json）。
 * 合併傳票＝同一 batch_id 的多列（一張傳票、多張收／付款單），查詢與修改一律以「整張傳票」為單位。
 * 修改：傳票號碼、日期、分錄（科目／借貸／金額／摘要，可增刪列），整張借貸須平衡；已覆核者鎖定（acc_vr_lock）。
 */
require_once __DIR__ . '/acc_vch_review_lib.php';
require_once __DIR__ . '/acc_voucher_lib.php';
require_once __DIR__ . '/acc_receipt_multi_lib.php';
require_once __DIR__ . '/acc_payment_voucher_lib.php';

/** 取出所有（或指定一張）收款／付款傳票，依整張傳票分組 */
function acc_vx_groups(PDO $db, ?string $onlyKind = null, int $onlyId = 0): array
{
    acc_rm_ensure($db); acc_pv_ensure($db);
    $out = [];
    $srcs = [];
    if ($onlyKind === null || $onlyKind === 'rcpt')
        $srcs[] = ['rcpt', "SELECT v.*, v.rv_id AS rid, r.customer_name AS party, r.receipt_no AS doc_no FROM acc_rcpt_voucher v LEFT JOIN acc_receipt r ON r.receipt_id=v.receipt_id ORDER BY v.rv_id"];
    if ($onlyKind === null || $onlyKind === 'pay')
        $srcs[] = ['pay', "SELECT v.*, v.pv_id AS rid, p.vendor_name AS party, p.payment_no AS doc_no FROM acc_pay_voucher v LEFT JOIN acc_payment p ON p.payment_id=v.payment_id ORDER BY v.pv_id"];
    foreach ($srcs as [$kind, $sql]) {
        try { $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC); }
        catch (Throwable $e) { $rows = $db->query(str_replace(', p.payment_no AS doc_no', ", '' AS doc_no", $sql))->fetchAll(PDO::FETCH_ASSOC); }
        foreach ($rows as $r) {
            $bid = (int)($r['batch_id'] ?? 0);
            $key = $kind . ($bid > 0 ? 'b' . $bid : 'i' . $r['rid']);
            if (!isset($out[$key])) $out[$key] = ['key' => $key, 'kind' => $kind, 'id' => (int)$r['rid'], 'rows' => []];
            $out[$key]['rows'][] = $r;
        }
    }
    $res = [];
    foreach ($out as $g) {
        $ids = array_map(fn($r) => (int)$r['rid'], $g['rows']);
        if ($onlyId > 0 && !in_array($onlyId, $ids, true)) continue;
        $first = $g['rows'][0];
        $parties = []; $docs = []; $amt = 0.0;
        foreach ($g['rows'] as $r) {
            $p = trim((string)($r['party'] ?? ''));
            if ($p !== '') $parties[$p === '' ? '' : ($g['kind'] === 'rcpt' ? acc_rm_cust_disp($db, $p) : $p)] = 1;
            if (!empty($r['doc_no'])) $docs[$r['doc_no']] = 1;
            foreach (json_decode((string)$r['lines_json'], true) ?: [] as $l) if (($l['side'] ?? '') === 'D') $amt += (float)$l['amount'];
        }
        $res[] = ['key' => $g['key'], 'vx' => 1, 'vx_kind' => $g['kind'], 'voucher_id' => min($ids), 'ids' => $ids,
                  'kind' => $g['kind'] === 'pay' ? 'pay' : (($first['kind'] ?? 'RCPT') === 'DEPOSIT' ? 'deposit' : 'rcpt'),
                  'side' => $g['kind'] === 'pay' ? 'ap' : 'ar',
                  'voucher_no' => (string)$first['voucher_no'], 'voucher_date' => (string)$first['voucher_date'],
                  'party_name' => implode('、', array_keys($parties)), 'billing_month' => '',
                  'voucher_amount' => round($amt, 2), 'total_amount' => round($amt, 2),
                  'status' => ((string)$first['status'] === 'ok') ? 'open' : 'void',
                  'stale' => (int)array_sum(array_map(fn($r) => (int)($r['stale'] ?? 0), $g['rows'])) > 0 ? 1 : 0,
                  'note' => implode('、', array_keys($docs)), 'review' => acc_vr_info($db, $g['kind'], (int)min($ids)),
                  'created_by' => (string)$first['created_by'], '_rows' => $g['rows']];
    }
    return $res;
}

/** 傳票查詢用：回傳符合條件的收款／付款傳票（給 vch_list 併入清單） */
function acc_vx_list(PDO $db, array $f): array
{
    $side = trim((string)($f['side'] ?? ''));
    if (!in_array($side, ['', 'rcpt', 'pay'], true)) return [];
    if (preg_match('/^\d{4}-\d{2}$/', (string)($f['bm_from'] ?? '')) || preg_match('/^\d{4}-\d{2}$/', (string)($f['bm_to'] ?? '')) || ($f['no_number'] ?? '') === '1') return [];
    $kw = trim((string)($f['kw'] ?? '')); $st = trim((string)($f['status'] ?? ''));
    $res = [];
    foreach (acc_vx_groups($db, $side === '' ? null : $side) as $g) {
        if (($st === 'open' || $st === 'void') && $g['status'] !== $st) continue;
        $pnm = trim((string)($f['party_name'] ?? '')); if ($pnm !== '' && (string)$g['party_name'] !== $pnm) continue;
        if ($kw !== '' && mb_stripos($g['voucher_no'] . ' ' . $g['party_name'] . ' ' . $g['note'], $kw) === false) continue;
        unset($g['_rows']); $res[] = $g;
    }
    return $res;
}

/** 單張（整張）傳票：表頭＋合併分錄（每列帶所屬 rid 與列序，修改時照原位寫回） */
function acc_vx_get(PDO $db, string $kind, int $id): ?array
{
    if (!in_array($kind, ['rcpt', 'pay'], true)) return null;
    $gs = acc_vx_groups($db, $kind, $id);
    if (!$gs) return null;
    $g = $gs[0]; $lines = [];
    foreach ($g['_rows'] as $r)
        foreach (json_decode((string)$r['lines_json'], true) ?: [] as $i => $l)
            $lines[] = ['rid' => (int)$r['rid'], 'idx' => $i, 'code' => $l['code'], 'name' => $l['name'], 'side' => $l['side'], 'amount' => (float)$l['amount'], 'memo' => (string)($l['memo'] ?? '')];
    unset($g['_rows']);
    $g['lines'] = $lines;
    $g['review'] = acc_vr_info($db, $kind, (int)$g['voucher_id']);
    return $g;
}

function acc_vx_update(PDO $db, string $kind, int $id, string $no, string $date, array $lines, string $uname): array
{
    $g = acc_vx_get($db, $kind, $id);
    if (!$g) return ['success' => false, 'message' => '找不到傳票'];
    if ($g['status'] === 'void') return ['success' => false, 'message' => '已作廢的傳票不可修改'];
    if ($rl = acc_vr_lock($db, $kind, (int)$g['voucher_id'])) return ['success' => false, 'message' => $rl];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) return ['success' => false, 'message' => '傳票日期格式錯誤'];
    $no = acc_vch_no_normalize($no, $date);
    if ($no === '') return ['success' => false, 'message' => '請填傳票號碼'];
    [$er, $nd] = acc_vch_no_check($no);
    if ($er) return ['success' => false, 'message' => $er];
    if ($nd !== $date) return ['success' => false, 'message' => '傳票號碼裡的日期（' . $nd . '）與傳票日期（' . $date . '）不一致'];
    $tbl = $kind === 'rcpt' ? 'acc_rcpt_voucher' : 'acc_pay_voucher'; $pk = $kind === 'rcpt' ? 'rv_id' : 'pv_id';
    $own = $g['ids'];
    $ph = implode(',', array_fill(0, count($own), '?'));
    foreach (['acc_voucher' => 'voucher_id', 'acc_rcpt_voucher' => 'rv_id', 'acc_pay_voucher' => 'pv_id'] as $t => $p) {
        $stc = $t === 'acc_voucher' ? "status='open'" : "status='ok'";
        $q = $db->prepare("SELECT 1 FROM $t WHERE voucher_no=? AND $stc" . ($t === $tbl ? " AND $p NOT IN ($ph)" : '') . ' LIMIT 1');
        $q->execute($t === $tbl ? array_merge([$no], $own) : [$no]);
        if ($q->fetchColumn()) return ['success' => false, 'message' => '傳票號碼 ' . $no . ' 已被其他傳票使用'];
    }
    if ($lines) return ['success' => false, 'message' => '分錄不能在傳票上直接改：請先修改對應的收款／付款單，再按「重作傳票」'];
    try {
        $db->beginTransaction();
        $db->prepare("UPDATE $tbl SET voucher_no=?, voucher_date=? WHERE $pk IN ($ph)")->execute(array_merge([$no, $date], $own));
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); return ['success' => false, 'message' => '儲存失敗：' . $e->getMessage()]; }
    return ['success' => true, 'message' => '已儲存'];
}

/**
 * 重作傳票：收款／付款單修改後，依目前資料重新產生分錄，沿用原傳票號碼與日期（整張合併傳票一起重作）。
 * 已覆核的傳票要先取消覆核。
 */
function acc_vx_redo(PDO $db, string $kind, int $id): array
{
    $g = acc_vx_get($db, $kind, $id);
    if (!$g) return ['success' => false, 'message' => '找不到傳票'];
    if ($g['status'] === 'void') return ['success' => false, 'message' => '已作廢的傳票不可重作'];
    if ($rl = acc_vr_lock($db, $kind, (int)$g['voucher_id'])) return ['success' => false, 'message' => $rl];
    $gs = acc_vx_groups($db, $kind, $id);
    $built = [];
    foreach ($gs[0]['_rows'] as $r) {
        if ($kind === 'pay') $b = acc_pv_build($db, (int)$r['payment_id']);
        elseif (($r['kind'] ?? 'RCPT') === 'DEPOSIT') $b = acc_rm_deposit_build($db, (int)$r['line_id']);
        else $b = acc_rm_voucher_build($db, (int)$r['receipt_id']);
        if (empty($b['success'])) return ['success' => false, 'message' => $b['message'] ?? '無法重新產生分錄'];
        if (empty($b['balanced'])) return ['success' => false, 'message' => '借貸不平衡，請先檢查收款／付款資料與沖帳'];
        $built[(int)$r['rid']] = $b;
    }
    $tbl = $kind === 'rcpt' ? 'acc_rcpt_voucher' : 'acc_pay_voucher'; $pk = $kind === 'rcpt' ? 'rv_id' : 'pv_id';
    try {
        $db->beginTransaction();
        $up = $db->prepare("UPDATE $tbl SET total_amount=?, lines_json=?, stale=0 WHERE $pk=?");
        foreach ($built as $rid => $b) {
            foreach ($b['lines'] as $l) acc_vch_account_upsert($db, $l['code'], $l['name']);
            $up->execute([$b['debit'], json_encode($b['lines'], JSON_UNESCAPED_UNICODE), $rid]);
        }
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); return ['success' => false, 'message' => '重作失敗：' . $e->getMessage()]; }
    return ['success' => true, 'message' => '已依目前的' . ($kind === 'pay' ? '付款' : '收款') . '資料重作傳票 ' . $g['voucher_no'] . '（單號不變）'];
}
