<?php
/**
 * src/common/acc_erp_batch_lib.php — ERP 對帳單「批次」匯入：多檔上傳 → 批次帶到對帳底稿 → 批次鎖帳 → 批次開發票 → 批次轉傳票
 *
 * 每一步都只是呼叫既有的唯一實作（acc_erp_stmt_*／acc_sheet_save／acc_sheet_confirm／acc_create_invoices／acc_voucher_create），
 * 這裡只負責串接，不另寫金額或鎖帳規則。
 *
 * 比對結果（entries）一份可能數百列，多檔同時上傳放 session 會把每個請求都拖慢，
 * 所以批次上傳的比對結果存成暫存檔（與登入者綁定），單檔匯入仍沿用 session。
 */
require_once __DIR__ . '/acc_erp_stmt_lib.php';
require_once __DIR__ . '/acc_voucher_lib.php';
require_once __DIR__ . '/acc_einvoice_lib.php';

function acc_erp_stash_dir(): string
{
    $d = rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'eg_acc_erp_stash';
    if (!is_dir($d)) @mkdir($d, 0777, true);
    return $d;
}

function acc_erp_stash_put(string $token, array $stash, int $uid): void
{
    $stash['_uid'] = $uid;
    @file_put_contents(acc_erp_stash_dir() . DIRECTORY_SEPARATOR . $token . '.json', json_encode($stash, JSON_UNESCAPED_UNICODE));
    // 順手清掉 2 天前的舊暫存
    foreach (glob(acc_erp_stash_dir() . DIRECTORY_SEPARATOR . '*.json') ?: [] as $f)
        if (@filemtime($f) < time() - 172800) @unlink($f);
}

/** 取比對結果：先看 session（單檔匯入），再看批次暫存檔（必須是同一位登入者） */
function acc_erp_stash_get(string $token, int $uid): ?array
{
    if (!preg_match('/^[0-9a-f]{20}$/', $token)) return null;
    if (isset($_SESSION['acc_erp_stmt'][$token])) return $_SESSION['acc_erp_stmt'][$token];
    $f = acc_erp_stash_dir() . DIRECTORY_SEPARATOR . $token . '.json';
    if (!is_file($f)) return null;
    $s = json_decode((string)file_get_contents($f), true);
    if (!is_array($s) || (int)($s['_uid'] ?? 0) !== $uid) return null;
    return $s;
}

/**
 * 這份 ERP 對帳單涵蓋的網頁單據 key（應收：IS-／IR-；應付：TLOG-／PURC-）。
 * 同客戶同月有多份對帳單時，用它決定「這一份」各自開發票／傳票，不看日期區間（各份的日期區間可能互相重疊）。
 */
function acc_erp_batch_file_keys(PDO $db, array $stash, string $side = 'ar'): array
{
    $pre = ($side === 'ap') ? ['TLOG-', 'PURC-'] : ['IS-', 'IR-'];
    $out = [];
    foreach (acc_erp_stmt_source_keys($db, $stash) as $k) {
        foreach ($pre as $p) if (strpos($k, $p) === 0) { $out[$k] = true; break; }
    }
    return array_keys($out);
}

/** key 清單 → [{src_type,src_id}] */
function acc_erp_batch_keys_to_sel(array $keys): array
{
    $sel = [];
    foreach ($keys as $k) {
        if (!preg_match('/^([A-Z]+)-(\d+)$/', (string)$k, $m)) continue;
        $sel[] = ['src_type' => $m[1], 'src_id' => (int)$m[2]];
    }
    return $sel;
}

/** 某客戶＋帳款月份目前的作業狀態：底稿（含已勾選明細的未稅／稅金／含稅）、發票、傳票。給 $keys 時，發票與傳票只看這份對帳單的明細 */
function acc_erp_batch_status(PDO $db, string $party, string $bm, string $side = 'ar', ?array $keys = null): array
{
    $side = ($side === 'ap') ? 'ap' : 'ar';
    $out = ['sheet_id' => null, 'sheet_status' => 'none', 'net' => 0.0, 'tax' => 0.0, 'total' => 0.0,
            'their_total' => null, 'checked_cnt' => 0, 'unchecked_cnt' => 0, 'invoices' => [], 'vouchers' => []];
    $sh = acc_sheet_get($db, $side, $party, $bm);
    if ($sh) {
        $out['sheet_id'] = (int)$sh['sheet_id'];
        $out['sheet_status'] = (string)$sh['status'];
        $out['their_total'] = $sh['their_total'] === null ? null : (float)$sh['their_total'];
        $net = 0.0;
        foreach ($sh['lines'] as $l) {
            if (empty($l['counts_in_total'])) continue;
            if (!empty($l['checked'])) { $out['checked_cnt']++; $net += (float)$l['eff_amount']; } else $out['unchecked_cnt']++;
        }
        $out['net'] = $net; $out['tax'] = round($net * acc_tax_rate($db)); $out['total'] = $net + $out['tax'];
    }
    if ($side === 'ap') {   // 應付：「發票」＝廠商開來的發票（登錄在對帳底稿上），不是我方開立
        if ($sh && trim((string)($sh['vendor_inv_no'] ?? '')) !== '')
            $out['invoices'] = [['invoice_id' => 0, 'status' => 'vendor', 'invoice_no' => (string)$sh['vendor_inv_no'],
                                 'invoice_date' => (string)($sh['vendor_inv_date'] ?? ''), 'total_amount' => $out['total']]];
    } else try {
        $q = $db->prepare("SELECT invoice_id, status, invoice_no, DATE_FORMAT(invoice_date,'%Y-%m-%d') AS invoice_date, total_amount
                           FROM acc_invoice WHERE customer_name=? AND billing_month=? AND status<>'void' ORDER BY invoice_id");
        $q->execute([$party, $bm]);
        $out['invoices'] = $q->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
    try {
        $q = $db->prepare("SELECT voucher_id, voucher_no, DATE_FORMAT(voucher_date,'%Y-%m-%d') AS voucher_date, total_amount
                           FROM acc_voucher WHERE side=? AND party_id=? AND billing_month=? AND status<>'void' ORDER BY voucher_id");
        $q->execute([$side, $party, $bm]);
        $out['vouchers'] = $q->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
    if ($keys !== null) {   // 只看這份對帳單的明細：發票（應收）與傳票各自重算
        $keySet = array_flip($keys);
        if ($sh) {   // 已對到金額也只算這份對帳單自己的明細
            $net = 0.0; $chk = 0; $unc = 0;
            foreach ($sh['lines'] as $l) {
                if (empty($l['counts_in_total']) || !isset($keySet[$l['src_type'] . '-' . (int)$l['src_id']])) continue;
                if (!empty($l['checked'])) { $chk++; $net += (float)$l['eff_amount']; } else $unc++;
            }
            $out['net'] = $net; $out['tax'] = round($net * acc_tax_rate($db)); $out['total'] = $net + $out['tax'];
            $out['checked_cnt'] = $chk; $out['unchecked_cnt'] = $unc;
        }
        if ($side === 'ar') {
            $inv = []; $im = acc_invoiced_src_map($db);
            foreach ($keys as $k) if (isset($im[$k])) $inv[$im[$k]['invoice_id']] = $im[$k];
            $out['invoices'] = [];
            if ($inv) {
                $ph = implode(',', array_fill(0, count($inv), '?'));
                $q = $db->prepare("SELECT invoice_id, status, invoice_no, DATE_FORMAT(invoice_date,'%Y-%m-%d') AS invoice_date, total_amount
                                   FROM acc_invoice WHERE invoice_id IN ($ph) ORDER BY invoice_id");
                $q->execute(array_keys($inv));
                $out['invoices'] = $q->fetchAll(PDO::FETCH_ASSOC);
            }
        }
        $out['vouchers'] = [];
        try {
            $q = $db->prepare("SELECT av.voucher_id, av.voucher_no, DATE_FORMAT(av.voucher_date,'%Y-%m-%d') AS voucher_date, av.total_amount, vi.src_type, vi.src_id
                               FROM acc_voucher av JOIN acc_voucher_item vi ON vi.voucher_id=av.voucher_id
                               WHERE av.side=? AND av.party_id=? AND av.billing_month=? AND av.status<>'void'");
            $q->execute([$side, $party, $bm]);
            $seen = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (!isset($keySet[strtoupper($r['src_type']) . '-' . (int)$r['src_id']]) || isset($seen[$r['voucher_id']])) continue;
                $seen[$r['voucher_id']] = 1;
                unset($r['src_type'], $r['src_id']);
                $out['vouchers'][] = $r;
            }
        } catch (Throwable $e) {}
        $out['by_file'] = true;
    }
    return $out;
}

/** 開啟對帳作業核對的網址 */
function acc_erp_batch_link(array $t): string
{
    return 'reconcile.php?side=' . (($t['side'] ?? 'ar') === 'ap' ? 'ap' : 'ar') . '&party_id=' . rawurlencode((string)$t['party_id']) . '&bm=' . rawurlencode((string)$t['bm'])
         . ($t['their_total'] === null ? '' : '&their=' . rawurlencode((string)$t['their_total']))
         . '&erp=' . rawurlencode((string)$t['token'])
         . ($t['date_from'] && $t['date_to'] ? '&rg_from=' . rawurlencode($t['date_from']) . '&rg_to=' . rawurlencode($t['date_to']) : '');
}

/** 單一客戶：同步單價／補漏 → 推出客戶與帳款月份 → 建立（或更新）對帳底稿，已與 ERP 一致的明細標成「已對到」後暫存 */
function acc_erp_batch_prepare(PDO $db, array $stash, ?array $user, string $userName, string $side = 'ar', bool $doSync = true): array
{
    $side = ($side === 'ap') ? 'ap' : 'ar';
    // 應付：J 單價更正、II 進貨單補登一併處理（同一份檔兩種帳都有時，先處理的那一側會同步全部，另一側再跑只會是已一致）
    // $doSync=false：不自動依 ERP 改單價／補明細，改由使用者在「差異明細」勾選後才更新（沒更新的明細不會標成已對到）
    $sy = $doSync ? acc_erp_stmt_sync($db, $stash, $userName, $side === 'ap' ? ['user' => $user, 'uid' => (int)($user['id'] ?? 0)] : null)
                  : ['success' => true, 'updated' => 0, 'created' => 0, 'skipped' => []];
    if (empty($sy['success'])) return ['success' => false, 'message' => $sy['message'] ?? '同步失敗'];
    $t = acc_erp_stmt_recon_target($db, $stash, [], $side);
    if (empty($t['success'])) return ['success' => false, 'message' => $t['message']];
    $party = (string)$t['party_id']; $bm = (string)$t['bm'];

    $cur = acc_sheet_get($db, $side, $party, $bm);
    if ($cur && $cur['status'] === 'confirmed') {
        // 同客戶同月的另一份對帳單先鎖了帳：這份檔若有明細不在底稿裡，鎖帳後無法再補，要明確提醒
        $inSheet = [];
        foreach ($cur['lines'] as $l) $inSheet[$l['src_type'] . '-' . (int)$l['src_id']] = true;
        $miss = 0;
        foreach (acc_erp_batch_file_keys($db, $stash, $side) as $k) if (!isset($inSheet[$k])) $miss++;
        $appended = 0;
        if ($miss) {   // 每週／每兩週對帳：同月較晚的一份對帳單，把它「已對到」的明細追加進已鎖帳的底稿一起鎖（原本已鎖的列不動）
            $keys0 = array_flip(acc_erp_stmt_drop_locked($db, acc_erp_stmt_checked_keys($db, $stash)));
            $b0 = acc_sheet_build($db, $side, $party, $bm, ['date_from' => $t['date_from'], 'date_to' => $t['date_to'], 'with_prior' => true,
                                                            'want_keys' => acc_erp_stmt_source_keys($db, $stash, true)]);
            $fileKeys = array_flip(acc_erp_batch_file_keys($db, $stash, $side));
            $nl = [];
            foreach ($b0['lines'] as $l) {
                $k = $l['src_type'] . '-' . (int)$l['src_id'];
                if (!isset($fileKeys[$k])) continue;
                $l['checked'] = isset($keys0[$k]) ? 1 : 0;
                $nl[] = $l;
            }
            $ap = acc_sheet_append_confirmed($db, (int)$cur['sheet_id'], $nl, $user, $t['their_total'] === null ? null : (float)$t['their_total']);
            if (empty($ap['success'])) return ['success' => false, 'message' => $ap['message']];
            $appended = (int)$ap['added'];
            $left = $miss - $appended;   // 沒勾（ERP 與網頁還沒對一致）的不鎖，留給對帳作業處理
        }
    }
    if ($cur && $cur['status'] === 'confirmed')
        return ['success' => true, 'appended' => $appended ?? 0, 'unmatched' => $left ?? 0, 'party_id' => $party, 'bm' => $bm, 'already' => true, 'multi_party' => $t['multi_party'],
                'multi_month' => $t['multi_month'], 'synced' => (int)($sy['updated'] ?? 0), 'created' => (int)($sy['created'] ?? 0),
                'skipped' => $sy['skipped'] ?? [], 'status' => acc_erp_batch_status($db, $party, $bm, $side, acc_erp_batch_file_keys($db, $stash, $side)), 'side' => $side];

    $keys = array_flip(acc_erp_stmt_drop_locked($db, acc_erp_stmt_checked_keys($db, $stash)));   // 已鎖帳的單據不再自動勾選
    $built = acc_sheet_build($db, $side, $party, $bm, ['date_from' => $t['date_from'], 'date_to' => $t['date_to'], 'with_prior' => true,
                                                       'want_keys' => acc_erp_stmt_source_keys($db, $stash, true)]);
    $lines = [];
    if ($cur) {                                   // 既有草稿：原樣保留，只補來源新增的列
        $have = [];
        foreach ($cur['lines'] as $l) {
            $l['client_key'] = 'L' . $l['line_id'];
            $l['split_parent_key'] = $l['split_parent'] !== null ? 'L' . $l['split_parent'] : null;
            if ($l['src_type'] !== 'SPLIT') $have[$l['src_type'] . '-' . (int)$l['src_id']] = true;
            $lines[] = $l;
        }
        $excl = acc_sheet_excl_keys($db, (int)$cur['sheet_id']);
        foreach ($built['lines'] as $l) {
            $k = $l['src_type'] . '-' . (int)$l['src_id'];
            if (isset($have[$k]) || isset($excl[$k])) continue;
            $lines[] = $l;
        }
    } else $lines = $built['lines'];
    foreach ($lines as &$l) {
        if (in_array($l['src_type'], ['SPLIT', 'MANUAL'], true) || !empty($l['split_parent_key'])) continue;
        if (isset($keys[$l['src_type'] . '-' . (int)$l['src_id']])) $l['checked'] = 1;
    }
    unset($l);
    if (!$lines) return ['success' => false, 'message' => '查不到 ' . $party . ' ' . $bm . ' 的' . ($side === 'ap' ? '應付' : '出貨') . '明細'];

    $r = acc_sheet_save($db, ['side' => $side, 'party_id' => $party, 'party_name' => $built['party_name'], 'billing_month' => $bm,
                              'their_total' => $t['their_total'], 'memo' => $cur['memo'] ?? null], $lines, $user);
    if (empty($r['success'])) return ['success' => false, 'message' => $r['message']];
    return ['success' => true, 'party_id' => $party, 'bm' => $bm, 'already' => false, 'multi_party' => $t['multi_party'],
            'multi_month' => $t['multi_month'], 'synced' => (int)($sy['updated'] ?? 0), 'created' => (int)($sy['created'] ?? 0),
            'skipped' => $sy['skipped'] ?? [], 'status' => acc_erp_batch_status($db, $party, $bm, $side, acc_erp_batch_file_keys($db, $stash, $side)),
            'link' => acc_erp_batch_link($t), 'side' => $side];
}

/** 批次鎖帳：沿用 acc_sheet_confirm（只鎖已勾選的明細） */
function acc_erp_batch_lock(PDO $db, string $party, string $bm, ?array $user, string $side = 'ar'): array
{
    $sh = acc_sheet_get($db, ($side === 'ap') ? 'ap' : 'ar', $party, $bm);
    if (!$sh) return ['success' => false, 'message' => '找不到對帳底稿，請先「帶到對帳作業」'];
    if ($sh['status'] === 'confirmed') return ['success' => true, 'message' => '已是鎖帳狀態'];
    $chk = 0; foreach ($sh['lines'] as $l) if (!empty($l['checked'])) $chk++;
    if (!$chk) return ['success' => false, 'message' => '沒有任何已對到的明細，請先開啟核對'];
    return acc_sheet_confirm($db, (int)$sh['sheet_id'], $user);
}

/** 批次開發票：沿用 acc_create_invoices，建完設定開立日期（先驗日期才建，免得建了又失敗） */
function acc_erp_batch_invoice(PDO $db, string $party, string $bm, string $invDate, string $userId, string $invNo = '', ?array $keys = null): array
{
    $invNo = strtoupper(trim($invNo));
    if ($invNo !== '' && !preg_match('/^[A-Z]{2}[0-9]{8}$/', $invNo)) return ['success' => false, 'message' => '發票號碼格式不正確（2 個英文字母＋8 位數字）'];
    if ($e = acc_einv_date_check($db, $invDate)) return ['success' => false, 'message' => $e];
    $one = ['customer' => $party, 'billing_month' => $bm];
    if ($keys !== null) {   // 同客戶同月多份對帳單分開開：只開這一份對帳單的明細
        $one['src'] = acc_erp_batch_keys_to_sel($keys);
        if (!$one['src']) return ['success' => false, 'message' => '這份對帳單沒有對應到可開發票的出貨／退貨明細'];
    }
    $r = acc_create_invoices($db, [$one], $userId);
    if (empty($r['success']) || empty($r['invoices'])) {
        $m = $r['message'] ?? '';
        if (!empty($r['errors'])) $m = implode('；', $r['errors']);
        return ['success' => false, 'message' => $m ?: '沒有可開立的發票'];
    }
    $ids = array_column($r['invoices'], 'invoice_id');
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $db->prepare("UPDATE acc_invoice SET invoice_date=?, Modified_By=?, Modified_At=NOW() WHERE invoice_id IN ($ph) AND status IN ('draft','exported')")
       ->execute(array_merge([$invDate, $userId], $ids));
    $msg = $r['message'];
    if ($invNo !== '') {   // 有填發票號碼：直接回填為已開立（與發票頁手動回填同一支）
        if (count($ids) !== 1) return ['success' => true, 'message' => $msg . '；產生 ' . count($ids) . ' 張發票，發票號碼未回填，請到發票頁逐張填', 'invoice_ids' => $ids];
        $b = acc_invoice_backfill($db, [['invoice_id' => $ids[0], 'invoice_no' => $invNo, 'invoice_date' => $invDate]], $userId);
        $msg .= (!empty($b['errors']) ? '；' . implode('；', $b['errors']) : '；已填發票號碼 ' . $invNo);
    }
    return ['success' => true, 'message' => $msg, 'invoice_ids' => $ids];
}

/** 應付批次「發票」：登錄廠商開來的發票號碼與日期（需已鎖帳；號碼留空＝這家沒發票，略過不報錯） */
function acc_erp_batch_vendor_inv(PDO $db, string $party, string $bm, string $invDate, string $invNo): array
{
    $sh = acc_sheet_get($db, 'ap', $party, $bm);
    if (!$sh) return ['success' => false, 'message' => '找不到應付對帳底稿'];
    if (trim($invNo) === '') return ['success' => true, 'message' => '未填廠商發票號碼，略過（沒有發票可直接轉傳票）'];
    return acc_sheet_vendor_inv_save($db, (int)$sh['sheet_id'], $invNo, $invDate);
}

/** 批次轉傳票：該客戶／廠商該月份尚未有傳票的明細全部轉入（自動分錄，不加追加科目；應付的免稅依採購單稅別預設） */
function acc_erp_batch_voucher(PDO $db, string $party, string $bm, string $vDate, string $vNo, string $userName, string $side = 'ar', ?array $keys = null): array
{
    $side = ($side === 'ap') ? 'ap' : 'ar';
    $cand = acc_voucher_candidates($db, $side, $party, $bm);
    $only = $keys !== null ? array_flip($keys) : null;   // 給 $keys＝只轉這一份對帳單的明細（同客戶同月多份分開開）
    $sel = [];
    foreach ($cand['items'] as $it) {
        if (!empty($it['locked'])) continue;
        if ($only !== null && !isset($only[strtoupper($it['src_type']) . '-' . $it['src_id']])) continue;
        $sel[] = ['src_type' => $it['src_type'], 'src_id' => $it['src_id']];
    }
    if (!$sel) return ['success' => false, 'message' => '沒有可轉傳票的明細（可能已全部開過傳票）'];
    return acc_voucher_create($db, $side, $party, $bm, $vDate, $vNo, '', $sel, $userName);
}
