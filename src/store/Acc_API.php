<?php
/**
 * 會計模組 API — 第一階段：客戶發票資料維護（統編／發票全名／發票地址／發票 email）
 *
 * 權限：acc_lib.php acc_perms()（roles module='accounting'；admin ⊃ edit ⊃ view），fail-closed。
 * 寫：POST + CSRF + transaction（transaction 在 lib 內）。
 * 合計／匯出一律後端對「全部符合條件」的資料計算。
 */
$document_root = $_SERVER['DOCUMENT_ROOT'];
session_start();
require_once __DIR__ . '/../common/api_guard.php';   // 在職狀態守門（離職/留停者一律 403）
include_once $document_root . '/EGsystem/src/common/_config.php';
include_once $document_root . '/EGsystem/src/common/DBConnection.php';
include_once $document_root . '/EGsystem/src/common/acc_lib.php';
include_once $document_root . '/EGsystem/src/common/party_name_lib.php';

function acc_out(array $a) { header('Content-Type: application/json; charset=utf-8'); echo json_encode(array_merge(['ok' => true], $a), JSON_UNESCAPED_UNICODE); exit; }
function acc_err(string $m, int $c = 400) { header('Content-Type: application/json; charset=utf-8'); http_response_code($c); echo json_encode(['ok' => false, 'error' => $m], JSON_UNESCAPED_UNICODE); exit; }

function acc_csrf_token(): string {
    if (empty($_SESSION['acc_csrf'])) $_SESSION['acc_csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['acc_csrf'];
}
function acc_csrf_ok(?string $t): bool {
    return !empty($_SESSION['acc_csrf']) && is_string($t) && hash_equals($_SESSION['acc_csrf'], $t);
}

/* 未攔截的例外一律轉成 JSON 錯誤，不要回空白 500——
   前端只會看到「載入失敗」而查不出原因。實測觸發點：非 UTF-8 的中文參數
   打到 utf8mb3 欄位會噴 SQLSTATE 3854（見記憶 db_charset_constraints）。 */
set_exception_handler(function (Throwable $e) {
    error_log('Acc_API 未攔截例外: ' . $e->getMessage());
    acc_err('伺服器錯誤：' . $e->getMessage(), 500);
});

/** 對帳頁選到客戶時的聯絡提示（會計聯絡人／發票收件人／電子發票 Email／帳務備註）；應付側或查無資料回 null */
function acc_contact_hint_for(PDO $db, string $side, string $pid): ?array {
    if ($side !== 'ar') return null;
    $m = acc_customer_by_name($db);
    $cid = trim((string)($m[$pid]['customer_id'] ?? ''));
    return $cid !== '' ? eg_party_contact_hint($db, $cid) : null;
}

/** 把輸入正規化成 UTF-8（Big5/CP950 來源會讓 SQL 直接炸掉） */
function acc_u8(string $s): string {
    if ($s === '' || mb_check_encoding($s, 'UTF-8')) return $s;
    $c = @mb_convert_encoding($s, 'UTF-8', 'BIG-5,CP950,UTF-8');
    return ($c === false) ? '' : $c;
}

try {
    $db = (new DBConnection())->getPDO();
} catch (Throwable $e) { acc_err('DB連線失敗：' . $e->getMessage(), 500); }

$u = acc_current_user($db);
if (!$u) acc_err('未登入', 401);
$uid   = (int)$u['id'];
$perms = acc_perms($db, $u);
if (!$perms['canView']) acc_err('無會計模組檢閱權限', 403);

$action = $_GET['action'] ?? $_POST['action'] ?? '';

function acc_filter(): array {
    $s = $_POST ?: $_GET;
    return [
        'kw'       => acc_u8(trim((string)($s['kw'] ?? ''))),
        'status'   => trim((string)($s['status'] ?? 'all')),
        'months'   => (int)($s['months'] ?? 12),
        'sort'     => trim((string)($s['sort'] ?? 'ship_amt')),
        'dir'      => (($s['dir'] ?? 'desc') === 'asc') ? 'asc' : 'desc',
        'page'     => max(1, (int)($s['page'] ?? 1)),
        'per_page' => (int)($s['per_page'] ?? 20),
    ];
}

/* 應收對帳篩選參數（必須定義在 switch 之外：PHP 不會 hoist 控制結構內的函式宣告，
   放進 switch 會因為直接跳到 case 而永遠沒被宣告到） */
function acc_ar_filter(): array {
    $s = $_POST ?: $_GET;
    return [
        'bm_from'     => trim((string)($s['bm_from'] ?? '')),
        'bm_to'       => trim((string)($s['bm_to'] ?? '')),
        'kw'          => acc_u8(trim((string)($s['kw'] ?? ''))),
        'customer_id' => trim((string)($s['customer_id'] ?? '')),
        'only_gap'    => !empty($s['only_gap']),
        'sort'        => trim((string)($s['sort'] ?? 'net_amt')),
        'dir'         => (($s['dir'] ?? 'desc') === 'asc') ? 'asc' : 'desc',
        'page'        => max(1, (int)($s['page'] ?? 1)),
        'per_page'    => (int)($s['per_page'] ?? 20),
    ];
}

/** 對帳單總覽的篩選參數（sheet_list 與 sheet_list_export 共用；
    與 acc_ar_filter 同理，必須定義在 switch 之外才會被宣告到）。 */
function acc_sheet_list_filter(): array {
    $s = $_POST ?: $_GET;
    return [
        'side'     => trim((string)($s['side'] ?? 'all')),
        'status'   => trim((string)($s['status'] ?? 'all')),
        'bm_from'  => trim((string)($s['bm_from'] ?? '')),
        'bm_to'    => trim((string)($s['bm_to'] ?? '')),
        'made_from' => trim((string)($s['made_from'] ?? '')),
        'made_to'   => trim((string)($s['made_to'] ?? '')),
        'kw'       => acc_u8(trim((string)($s['kw'] ?? ''))),
        'only_diff'=> !empty($s['only_diff']) && $s['only_diff'] !== '0',
        'only_open'=> !empty($s['only_open']) && $s['only_open'] !== '0',
        'card'     => preg_replace('/[^a-z]/', '', (string)($s['card'] ?? '')),
        'sort'     => trim((string)($s['sort'] ?? 'billing_month')),
        'dir'      => (($s['dir'] ?? 'desc') === 'asc') ? 'asc' : 'desc',
        'page'     => max(1, (int)($s['page'] ?? 1)),
        'per_page' => (int)($s['per_page'] ?? 20),
    ];
}

/** 依單據類型判斷該用哪一側的對帳權限（業務只能碰應收、生管只能碰應付）。
    與 acc_ar_filter 同理，必須定義在 switch 之外才會被宣告到。 */
function acc_recon_guard(array $perms, string $srcType): void {
    if (in_array(strtoupper(trim($srcType)), ['TLOG', 'PURC'], true)) {
        if (empty($perms['canReconAp'])) acc_err('無應付對帳權限（需「應付對帳(生管)」或會計登錄角色）', 403);
    } else {
        if (empty($perms['canReconAr'])) acc_err('無應收對帳權限（需「應收對帳(業務)」或會計登錄角色）', 403);
    }
}

switch ($action) {

case 'meta':
    acc_out([
        'perms'  => $perms,
        'csrf'   => acc_csrf_token(),
        'user'   => ['id' => $uid, 'name' => (string)$u['user_cname']],
        'fields' => acc_invoice_fields(),
    ]);

/* ── 客戶發票資料清單 ─────────────────────────────────────────────────── */
case 'customers':
    acc_out(acc_customer_invoice_list($db, acc_filter()));

/* ── 單筆就地編輯 ─────────────────────────────────────────────────────── */
case 'update_customer': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計資料編輯權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');

    $cid = trim((string)($_POST['customer_id'] ?? ''));
    if ($cid === '') acc_err('缺少客戶編號');
    $data = json_decode($_POST['data'] ?? '{}', true);
    if (!is_array($data)) acc_err('資料格式錯誤');

    $r = acc_update_customer($db, $cid, $data, (string)$uid);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* ── CSV 匯入：試算（不寫入）──────────────────────────────────────────── */
case 'import_preview': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計資料編輯權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');

    if (empty($_FILES['file']['tmp_name']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
        acc_err('請選擇要匯入的 CSV 檔');
    }
    $raw = file_get_contents($_FILES['file']['tmp_name']);
    if ($raw === false || $raw === '') acc_err('檔案讀取失敗或內容為空');

    [$head, $data] = acc_parse_csv($raw);
    if (!$head) acc_err('CSV 沒有表頭列');

    // 欄位對應：前端送 map = {csv欄位index: 目標欄位名}
    $map = json_decode($_POST['map'] ?? '{}', true);
    if (!is_array($map) || !$map) acc_err('請先完成欄位對應');

    $rows = [];
    foreach ($data as $line) {
        $r = [];
        foreach ($map as $idx => $col) {
            if ($col === '' || $col === null) continue;
            $r[$col] = $line[(int)$idx] ?? '';
        }
        if (array_filter($r, fn($v) => trim((string)$v) !== '')) $rows[] = $r;
    }
    if (!$rows) acc_err('對應後沒有可用的資料列');

    $res = acc_import_preview($db, $rows);
    $res['head'] = $head;
    acc_out($res);
}

/* ── CSV 匯入：只讀表頭，供前端做欄位對應 ─────────────────────────────── */
case 'import_head': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計資料編輯權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    if (empty($_FILES['file']['tmp_name']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
        acc_err('請選擇要匯入的 CSV 檔');
    }
    $raw = file_get_contents($_FILES['file']['tmp_name']);
    [$head, $data] = acc_parse_csv($raw);
    if (!$head) acc_err('CSV 沒有表頭列');

    // 依表頭文字猜測對應欄位，減少人工設定
    $guess = [];
    foreach ($head as $i => $h) {
        $h2 = str_replace([' ', '　', '(', ')', '（', '）'], '', (string)$h);
        if (preg_match('/客戶編號|客編|代號|編號|customer_?id/i', $h2))          $guess[$i] = 'customer_id';
        elseif (preg_match('/統一?編號|統編|tax_?id|ban/i', $h2))                $guess[$i] = 'tax_id';
        elseif (preg_match('/全名|全稱|發票抬頭|抬頭|公司名稱|full/i', $h2))     $guess[$i] = 'customer_full';
        elseif (preg_match('/簡稱|客戶名稱|客戶$|customer$/i', $h2))             $guess[$i] = 'customer';
        elseif (preg_match('/e-?mail|信箱|電子郵件/i', $h2))                     $guess[$i] = 'invoice_email';
        elseif (preg_match('/地址|address/i', $h2))                              $guess[$i] = 'customer_address';
        elseif (preg_match('/聯絡人|帳務聯絡|contact/i', $h2))                   $guess[$i] = 'billing_contact';
    }

    acc_out(['head' => $head, 'guess' => $guess, 'row_count' => count($data),
             'sample' => array_slice($data, 0, 3)]);
}

/* ── CSV 匯入：套用 ───────────────────────────────────────────────────── */
case 'import_apply': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計資料編輯權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');

    $items = json_decode($_POST['items'] ?? '[]', true);
    if (!is_array($items) || !$items) acc_err('沒有要套用的資料');

    $r = acc_import_apply($db, $items, (string)$uid);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* ── 匯出（全部符合條件，供整理後再匯入，也可當缺漏清單）──────────────── */
case 'export': {
    $f = acc_filter();
    $f['per_page'] = 0;
    $rows = acc_customer_invoice_list($db, $f)['rows'];

    $lbl = ['ok' => '完整', 'no_tax' => '缺統編', 'bad_tax' => '統編檢查碼錯', 'no_full' => '缺發票全名'];
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="客戶發票資料_' . date('Ymd_Hi') . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['客戶編號', '客戶簡稱', '客戶全名(發票用)', '統一編號', '發票email',
                 '發票地址', '帳務聯絡人', '狀態', '近期出貨筆數', '近期出貨金額', '最後出貨日']);
    foreach ($rows as $r) {
        fputcsv($o, [
            $r['customer_id'], $r['customer'], $r['customer_full'],
            // 前面加 tab 讓 Excel 不要把統編當數字吃掉前導零
            ($r['tax_id'] !== null && $r['tax_id'] !== '') ? "\t" . $r['tax_id'] : '',
            $r['invoice_email'], $r['customer_address'], $r['billing_contact'],
            $lbl[$r['status']] ?? $r['status'],
            $r['ship_cnt'], round($r['ship_amt']), $r['last_date'],
        ]);
    }
    fclose($o);
    exit;
}

/* ══ 應收對帳 ═════════════════════════════════════════════════════════ */

case 'ar_summary':
    acc_out(acc_ar_summary($db, acc_ar_filter()));

case 'ar_detail': {
    $s  = $_POST ?: $_GET;
    $cn = acc_u8(trim((string)($s['customer'] ?? '')));
    $bm = trim((string)($s['billing_month'] ?? ''));
    if ($cn === '' || !preg_match('/^\d{4}-\d{2}$/', $bm)) acc_err('缺少客戶或帳款月份');
    acc_out(acc_ar_detail($db, $cn, $bm));
}

/* 應收彙總匯出（全部符合條件） */
case 'ar_export': {
    $f = acc_ar_filter();
    $f['per_page'] = 0;
    $r = acc_ar_summary($db, $f);

    $lbl = ['ok' => '可開發票', 'no_tax' => '缺統編', 'bad_tax' => '統編錯誤', 'no_full' => '缺發票全名'];
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="應收對帳彙總_' . $r['bm_from'] . '_' . $r['bm_to'] . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['帳款月份', '客戶編號', '客戶簡稱', '客戶全名(發票用)', '統一編號',
                 '出貨筆數', '出貨金額', '退貨筆數', '退貨金額',
                 '應收未稅', '稅額', '應收含稅', '發票資料狀態', '在客戶主檔']);
    foreach ($r['rows'] as $x) {
        fputcsv($o, [
            $x['billing_month'], $x['customer_id'], $x['customer'], $x['customer_full'],
            ($x['tax_id'] !== null && $x['tax_id'] !== '') ? "\t" . $x['tax_id'] : '',
            $x['ship_cnt'], round($x['ship_amt']), $x['ret_cnt'], round($x['ret_amt']),
            round($x['net_amt']), round($x['tax_amt']), round($x['total_amt']),
            $lbl[$x['inv_ready']] ?? $x['inv_ready'], $x['in_master'] ? '是' : '否（簡稱對不到）',
        ]);
    }
    $s = $r['summary'];
    fputcsv($o, []);
    fputcsv($o, ['合計', '', '', '', '', '', round($s['ship_amt']), '', round($s['ret_amt']),
                 round($s['net_amt']), round($s['tax_amt']), round($s['total_amt']), '', '']);
    fclose($o);
    exit;
}

/* 單一客戶對帳單明細匯出 */
case 'ar_detail_export': {
    $s  = $_GET ?: $_POST;
    $cn = acc_u8(trim((string)($s['customer'] ?? '')));
    $bm = trim((string)($s['billing_month'] ?? ''));
    if ($cn === '' || !preg_match('/^\d{4}-\d{2}$/', $bm)) acc_err('缺少客戶或帳款月份');
    $d = acc_ar_detail($db, $cn, $bm);

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="對帳單_' . $cn . '_' . $bm . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['對帳單', $cn, $bm . ' 帳款月份']);
    fputcsv($o, ['統一編號', $d['head']['tax_id'] ? "\t" . $d['head']['tax_id'] : '（未建）',
                 '發票抬頭', $d['head']['customer_full'] ?: '（未建）']);
    fputcsv($o, []);
    fputcsv($o, ['類型', '單號', '日期', '訂單號', '料號', '品名規格', '數量', '單價', '金額', '備註']);
    foreach ($d['items'] as $i) {
        fputcsv($o, [$i['kind'] === 'ship' ? '出貨' : '退貨', $i['no'], $i['date'], $i['order_oo'],
                     $i['product_id'], $i['spec'], $i['qty'], $i['unit_price'],
                     round($i['amount']), $i['note']]);
    }
    fputcsv($o, []);
    fputcsv($o, ['', '', '', '', '', '', '', '應收未稅', round($d['net_amt'])]);
    fputcsv($o, ['', '', '', '', '', '', '', '稅額(' . round($d['tax_rate'] * 100) . '%)', round($d['tax_amt'])]);
    fputcsv($o, ['', '', '', '', '', '', '', '應收含稅', round($d['total_amt'])]);
    fclose($o);
    exit;
}

/* ══ 發票開立／轉出／回填／折讓 ═══════════════════════════════════════ */

/* 待開立清單（某帳款月份尚未開發票的憑證，依客戶分組） */
case 'inv_candidates': {
    $s  = $_POST ?: $_GET;
    $bm = trim((string)($s['bm'] ?? ''));
    if ($bm === '' && trim((string)($s['doc_no'] ?? '')) === '') acc_out(acc_invoice_candidates_all($db));   // 不指定月份＝所有未開立
    if (!preg_match('/^\d{4}-\d{2}$/', $bm)) acc_err('請指定帳款月份');
    acc_out(acc_invoice_candidates($db, $bm, ['doc_no' => acc_u8(trim((string)($s['doc_no'] ?? '')))]));
}

/* 某客戶尚未扣完的預收餘額（開立發票時提醒、供勾選扣除） */
case 'inv_prepay_open': {
    $s = $_POST ?: $_GET;
    $cu = acc_u8(trim((string)($s['customer'] ?? '')));
    if ($cu === '') acc_err('請指定客戶');
    acc_out(['rows' => acc_prepay_open_list($db, $cu)]);
}

/* 建立發票（draft） */
case 'inv_create': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');

    $sel = json_decode($_POST['sel'] ?? '[]', true);
    if (!is_array($sel) || !$sel) acc_err('沒有選取要開立的客戶');
    foreach ($sel as &$x) { if (isset($x['customer'])) $x['customer'] = acc_u8((string)$x['customer']); if (isset($x['doc_no'])) $x['doc_no'] = acc_u8((string)$x['doc_no']); }
    unset($x);

    $r = acc_create_invoices($db, $sel, (string)$uid, !empty($_POST['split_by_src']), (string)($_POST['disc_mode'] ?? 'net'));
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* 草稿發票改折扣計算方式（net＝未稅×%／incl＝含稅總額維持原金額），並重算金額 */
case 'inv_disc_mode': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $iid = (int)($_POST['invoice_id'] ?? 0);
    $mode = (($_POST['disc_mode'] ?? '') === 'incl') ? 'incl' : 'net';
    $st = $db->prepare("SELECT status, invoice_no, discount_pct FROM acc_invoice WHERE invoice_id=?");
    $st->execute([$iid]);
    $iv = $st->fetch(PDO::FETCH_ASSOC);
    if (!$iv) acc_err('找不到這張發票');
    if ($iv['status'] !== 'draft') acc_err('只有草稿發票可以改折扣計算方式');
    if ((float)$iv['discount_pct'] <= 0) acc_err('這張發票沒有折扣％，不需要設定');
    try {
        $db->beginTransaction();
        $db->prepare("UPDATE acc_invoice SET discount_mode=? WHERE invoice_id=?")->execute([$mode, $iid]);
        $rc = acc_inv_recalc($db, $iid);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); acc_err('更新失敗：' . $e->getMessage()); }
    acc_out(['message' => '已改為' . ($mode === 'incl' ? '「含稅總額維持原金額」' : '「未稅×折扣%（原方式）」')
        . '，含稅 ' . number_format($rc['net'] + $rc['tax']), 'net' => $rc['net'], 'tax' => $rc['tax']]);
}

/* 發票清單 */
case 'inv_list': {
    $s = $_POST ?: $_GET;
    acc_out(acc_invoice_list($db, [
        'bm_from'  => trim((string)($s['bm_from'] ?? '')),
        'bm_to'    => trim((string)($s['bm_to'] ?? '')),
        'status'   => trim((string)($s['status'] ?? 'all')),
        'doc_type' => trim((string)($s['doc_type'] ?? 'all')),
        'kw'       => acc_u8(trim((string)($s['kw'] ?? ''))),
        'only_open' => !empty($s['only_open']),
        'amt_type' => trim((string)($s['amt_type'] ?? 'net')),
        'amt_min'  => trim((string)($s['amt_min'] ?? '')),
        'amt_max'  => trim((string)($s['amt_max'] ?? '')),
        'page'     => max(1, (int)($s['page'] ?? 1)),
        'per_page' => (int)($s['per_page'] ?? 20),
    ]));
}

/* ── 發票附件（一次多檔，依檔名上的發票號碼自動連到發票；下載走這裡做權限守門） ── */
case 'inv_attach_upload': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    if (empty($_FILES['files'])) acc_err('沒有選擇檔案');
    include_once $document_root . '/EGsystem/src/common/acc_invoice_attach_lib.php';
    acc_out(acc_inv_att_upload($db, $_FILES['files'], (string)($_SESSION['userName'] ?? '')));
}
case 'inv_attach_list': {
    $s = $_POST ?: $_GET;
    include_once $document_root . '/EGsystem/src/common/acc_invoice_attach_lib.php';
    acc_out(['rows' => acc_inv_att_list($db, (int)($s['invoice_id'] ?? 0))]);
}
case 'inv_attach_download': {
    include_once $document_root . '/EGsystem/src/common/acc_invoice_attach_lib.php';
    acc_inv_att_send($db, (int)($_GET['att_id'] ?? 0));
}
case 'inv_attach_delete': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    include_once $document_root . '/EGsystem/src/common/acc_invoice_attach_lib.php';
    if (!acc_inv_att_delete($db, (int)($_POST['att_id'] ?? 0))) acc_err('找不到附件');
    acc_out(['message' => '已刪除附件']);
}

/* 單張發票明細 */
case 'inv_items': {
    $s = $_POST ?: $_GET;
    $id = (int)($s['invoice_id'] ?? 0);
    if ($id <= 0) acc_err('缺少發票');
    $st = $db->prepare("SELECT * FROM acc_invoice WHERE invoice_id=? LIMIT 1");
    $st->execute([$id]);
    $inv = $st->fetch(PDO::FETCH_ASSOC);
    if (!$inv) acc_err('找不到發票');
    acc_out(['invoice' => $inv, 'items' => acc_invoice_items($db, $id), 'prepay' => acc_invoice_prepay_detail($db, $id)]);
}

/* 標記為已轉出 */
case 'inv_export_mark': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $ids = json_decode($_POST['ids'] ?? '[]', true);
    if (!is_array($ids) || !$ids) acc_err('沒有選取發票');
    $r = acc_invoice_mark_exported($db, $ids, (string)$uid);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* 回填發票號碼（手動逐張或 CSV 批次共用） */
/* 設定（草稿／已轉出）發票的開立日期：預覽電子發票匯入檔與列表都用這個日期；不填發票號碼也可以先存日期 */
case 'inv_set_date': {
    require_once $document_root . '/EGsystem/src/common/acc_einvoice_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $ids = array_values(array_filter(array_map('intval', explode(',', (string)($_POST['ids'] ?? '')))));
    $d = trim((string)($_POST['inv_date'] ?? ''));
    if (!$ids) acc_err('沒有選取發票');
    if ($e = acc_einv_date_check($db, $d)) acc_err($e);
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("UPDATE acc_invoice SET invoice_date=?, Modified_By=?, Modified_At=NOW() WHERE invoice_id IN ($ph) AND status IN ('draft','exported')");
    $st->execute(array_merge([$d, (string)$uid], $ids));
    acc_out(['updated' => $st->rowCount()]);
}

case 'inv_backfill': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $pairs = json_decode($_POST['pairs'] ?? '[]', true);
    if (!is_array($pairs) || !$pairs) acc_err('沒有要回填的資料');
    $r = acc_invoice_backfill($db, $pairs, (string)$uid);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

case 'inv_change_no': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $r = acc_invoice_change_no($db, (int)($_POST['invoice_id'] ?? 0), (string)($_POST['invoice_no'] ?? ''), (string)$uid, (string)($_POST['invoice_date'] ?? ''));
    if (!$r['success']) acc_err($r['message']);
    acc_audit($db, 'ACC_EDIT', 'invoice', (int)($_POST['invoice_id'] ?? 0), $r['new_no'],
              ['invoice_no' => [$r['old_no'], $r['new_no']], 'invoice_date' => [$r['old_date'], $r['new_date']]], '更正發票號碼／開立日期（未開傳票）', $u);
    acc_out($r);
}

/* 回填用 CSV：讀表頭並比對到系統中的發票 */
case 'inv_backfill_csv': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    if (empty($_FILES['file']['tmp_name']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
        acc_err('請選擇平台匯出的「已開立清單」CSV');
    }
    [$head, $data] = acc_parse_csv(file_get_contents($_FILES['file']['tmp_name']));
    if (!$head) acc_err('CSV 沒有表頭列');

    // 自動找出「發票號碼／發票日期／買方統編／金額」欄位位置
    $ix = ['no' => -1, 'date' => -1, 'tax' => -1, 'amt' => -1];
    foreach ($head as $i => $h) {
        $h2 = str_replace([' ', '　', '(', ')', '（', '）'], '', (string)$h);
        if ($ix['no']   < 0 && preg_match('/發票號碼|發票字號|invoice_?no|number/i', $h2)) $ix['no']   = $i;
        elseif ($ix['date'] < 0 && preg_match('/發票日期|開立日期|invoice_?date|date/i', $h2)) $ix['date'] = $i;
        elseif ($ix['tax']  < 0 && preg_match('/買方統一?編號|買方統編|統一?編號|統編|tax_?id|ban/i', $h2)) $ix['tax'] = $i;
        elseif ($ix['amt']  < 0 && preg_match('/總計|含稅|總金額|total/i', $h2)) $ix['amt'] = $i;
    }
    if ($ix['no'] < 0) acc_err('CSV 中找不到「發票號碼」欄位，請確認匯出檔含此欄');

    // 待回填的發票（draft / exported）
    $pend = $db->query("SELECT invoice_id, customer_name, customer_full, tax_id, billing_month,
                               total_amount, status
                        FROM acc_invoice
                        WHERE doc_type='INVOICE' AND status IN ('draft','exported')
                        ORDER BY invoice_id")->fetchAll(PDO::FETCH_ASSOC);

    $byTax = [];
    foreach ($pend as $p) {
        $t = preg_replace('/\D/', '', (string)$p['tax_id']);
        if ($t !== '') $byTax[$t][] = $p;
    }

    $matched = []; $unmatched = [];
    foreach ($data as $n => $line) {
        $no = strtoupper(trim((string)($line[$ix['no']] ?? '')));
        if ($no === '') continue;
        $dt  = $ix['date'] >= 0 ? trim((string)($line[$ix['date']] ?? '')) : '';
        $tax = $ix['tax']  >= 0 ? preg_replace('/\D/', '', (string)($line[$ix['tax']] ?? '')) : '';
        $amt = $ix['amt']  >= 0 ? (float)preg_replace('/[^\d.\-]/', '', (string)($line[$ix['amt']] ?? '')) : 0.0;

        // 日期正規化：2026/5/5、20260505、2026-05-05 都收
        $d2 = '';
        if (preg_match('/^(\d{4})\D?(\d{1,2})\D?(\d{1,2})$/', $dt, $m)) {
            $d2 = sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
        }

        $hit = null;
        if ($tax !== '' && !empty($byTax[$tax])) {
            // 同統編有多張時，優先取含稅金額最接近的
            $best = null; $bestDiff = null;
            foreach ($byTax[$tax] as $k => $p) {
                $diff = ($amt > 0) ? abs((float)$p['total_amount'] - $amt) : 0;
                if ($bestDiff === null || $diff < $bestDiff) { $bestDiff = $diff; $best = $k; }
            }
            if ($best !== null && ($amt <= 0 || $bestDiff < 1)) {
                $hit = $byTax[$tax][$best];
                unset($byTax[$tax][$best]);
                $byTax[$tax] = array_values($byTax[$tax]);
            }
        }
        if ($hit) {
            $matched[] = ['row' => $n + 2, 'invoice_id' => (int)$hit['invoice_id'],
                          'customer' => $hit['customer_name'], 'billing_month' => $hit['billing_month'],
                          'total_amount' => (float)$hit['total_amount'],
                          'invoice_no' => $no, 'invoice_date' => $d2, 'csv_amount' => $amt,
                          'no_ok' => (bool)preg_match('/^[A-Z]{2}\d{8}$/', $no),
                          'date_ok' => ($d2 !== '')];
        } else {
            $unmatched[] = ['row' => $n + 2, 'invoice_no' => $no, 'invoice_date' => $dt,
                            'tax_id' => $tax, 'amount' => $amt];
        }
    }

    acc_out(['head' => $head, 'col_index' => $ix, 'matched' => $matched, 'unmatched' => $unmatched,
             'pending' => count($pend),
             'summary' => ['csv_rows' => count($data), 'matched' => count($matched),
                           'unmatched' => count($unmatched)]]);
}

/* 作廢發票 */
/* 無單據發票：沒有出貨／退貨單據也能開票；開立發票號碼前必須先有傳票（見 acc_invoice_backfill） */
case 'inv_manual_create': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $items = json_decode(acc_u8((string)($_POST['items'] ?? '[]')), true);
    if (!is_array($items)) acc_err('資料格式錯誤');
    $r = acc_manual_invoice_create($db, acc_u8(trim((string)($_POST['customer'] ?? ''))), trim((string)($_POST['billing_month'] ?? '')),
                                   $items, acc_u8((string)($_POST['reason'] ?? '')), (string)$uid,
                                   !empty($_POST['is_prepay']), (array)json_decode((string)($_POST['orders'] ?? '[]'), true));
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

case 'inv_manual_voucher': {
    require_once $document_root . '/EGsystem/src/common/acc_voucher_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $r = acc_manual_invoice_voucher($db, (int)($_POST['invoice_id'] ?? 0), trim((string)($_POST['voucher_date'] ?? '')),
                                    acc_u8((string)($_POST['voucher_no'] ?? '')), acc_u8((string)($_POST['note'] ?? '')), (string)($_SESSION['userName'] ?? $uid));
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* 刪除「剛建立、尚未轉出的草稿」（不留作廢紀錄）：只限 draft、無發票號碼、無附件／預收沖抵／收款沖帳 */
case 'inv_draft_delete': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $iid = (int)($_POST['invoice_id'] ?? 0);
    $st = $db->prepare("SELECT status, invoice_no FROM acc_invoice WHERE invoice_id=?");
    $st->execute([$iid]);
    $iv = $st->fetch(PDO::FETCH_ASSOC);
    if (!$iv) acc_err('找不到這張發票');
    if ($iv['status'] !== 'draft' || trim((string)$iv['invoice_no']) !== '') acc_err('只有尚未轉出、無發票號碼的草稿可以刪除');
    foreach (['acc_invoice_attach', 'acc_prepay_deduct', 'acc_receipt_alloc'] as $t) {
        $c = $db->prepare("SELECT COUNT(*) FROM $t WHERE invoice_id=?"); $c->execute([$iid]);
        if ((int)$c->fetchColumn() > 0) acc_err('這張草稿已有附件／預收沖抵／收款資料，不可直接刪除');
    }
    try {
        $db->beginTransaction();
        $db->prepare("DELETE FROM acc_invoice_item WHERE invoice_id=?")->execute([$iid]);
        $db->prepare("DELETE FROM acc_invoice WHERE invoice_id=? AND status='draft'")->execute([$iid]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); acc_err('刪除失敗：' . $e->getMessage()); }
    acc_out(['message' => '已刪除草稿，明細回到待開立']);
}

case 'inv_void': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('需要會計登錄權限才能作廢發票', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $r = acc_invoice_void($db, (int)($_POST['invoice_id'] ?? 0),
                          acc_u8(trim((string)($_POST['reason'] ?? ''))), (string)$uid);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* 發票拆併重開：選的發票作廢，明細依組別重新開成新發票草稿 */
case 'inv_regroup': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('需要會計登錄權限才能拆併發票', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $ids = json_decode($_POST['ids'] ?? '[]', true);
    $grp = json_decode($_POST['groups'] ?? '[]', true);
    if (!is_array($ids) || !is_array($grp)) acc_err('參數格式錯誤');
    $r = acc_invoice_regroup($db, $ids, $grp, acc_u8(trim((string)($_POST['reason'] ?? ''))), (string)$uid, !empty($_POST['keep']));
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* 折讓單：可選的原發票與可折讓退貨 */
case 'allow_options': {
    $s  = $_POST ?: $_GET;
    $cn = acc_u8(trim((string)($s['customer'] ?? '')));
    if ($cn === '') acc_err('缺少客戶');
    acc_out(['invoices' => acc_allowance_targets($db, $cn),
             'returns'  => acc_uninvoiced_returns($db, $cn)]);
}

/* 折讓單：建立 */
case 'allow_create': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $ids = json_decode($_POST['ir_ids'] ?? '[]', true);
    $r = acc_create_allowance($db, (int)($_POST['ref_invoice_id'] ?? 0),
                              is_array($ids) ? $ids : [], (string)$uid);
    if (!$r['success']) acc_err($r['message'] . (empty($r['errors']) ? '' : '（' . implode('；', $r['errors']) . '）'));
    acc_out($r);
}

/* 發票轉出 CSV：通用格式，供拿去電子發票平台開立 */
/* 電子發票開立網站匯入檔：預覽（JSON）與下載（xlsx） */
case 'inv_einv_preview':
case 'inv_einv_xlsx': {
    require_once $document_root . '/EGsystem/src/common/acc_einvoice_lib.php';
    $s   = $_POST ?: $_GET;
    $ids = array_values(array_filter(array_map('intval', explode(',', (string)($s['ids'] ?? '')))));
    if (!$ids) acc_err('沒有選取發票');
    $d = trim((string)($s['inv_date'] ?? date('Y-m-d')));
    if ($e = acc_einv_date_check($db, $d)) acc_err($e);
    $tm = trim((string)($s['inv_time'] ?? ''));
    if ($tm !== '' && !acc_einv_time_ok($tm)) acc_err('發票時間格式須為 HH:MM（例 18:30）');
    $built = acc_einv_build($db, $ids, $d, $tm, !empty($s['pre_split']));
    if (!$built['rows']) acc_err('沒有可匯出的發票明細');
    if ($action === 'inv_einv_preview') {
        $pq = $db->prepare("SELECT it.item_id, it.invoice_id, it.spec, it.src_no note, it.qty, it.unit_price, it.amount, i.status inv_status
                            FROM acc_invoice_item it JOIN acc_invoice i ON i.invoice_id=it.invoice_id
                            WHERE it.src_type='PRE' AND it.invoice_id IN (" . implode(',', $ids) . ") ORDER BY it.item_id");
        $pq->execute();
        acc_out(['header' => $built['header'], 'rows' => $built['rows'], 'pre_items' => $pq->fetchAll(PDO::FETCH_ASSOC),
                 'invoices' => $built['invoices'], 'range' => acc_einv_date_range($db), 'settings' => acc_einv_settings($db)]);
    }
    acc_einv_send_xlsx($built, acc_einv_file_name($built));
}

case 'inv_pre_edit': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $f = [];
    foreach (['spec', 'note', 'qty'] as $k) if (array_key_exists($k, $_POST)) $f[$k] = $k === 'qty' ? $_POST[$k] : acc_u8((string)$_POST[$k]);
    $r = acc_pre_item_edit($db, (int)($_POST['item_id'] ?? 0), $f);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

case 'inv_einv_range': {
    require_once $document_root . '/EGsystem/src/common/acc_einvoice_lib.php';
    acc_out(acc_einv_date_range($db) + ['settings' => acc_einv_settings($db), 'can_admin' => (bool)$perms['canAdmin']]);
}

/* 電子發票設定（僅會計管理員可改） */
case 'inv_einv_settings_save': {
    require_once $document_root . '/EGsystem/src/common/acc_einvoice_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canAdmin']) acc_err('只有會計管理員可以修改設定', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $r = acc_einv_settings_save($db, $_POST['max_rows'] ?? '', $_POST['back_days'] ?? '', (string)$uid, (string)($_SESSION['userName'] ?? ''), $_POST['time'] ?? null, $_POST['backfill'] ?? null);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

case 'inv_export_csv': {
    $s   = $_GET ?: $_POST;
    $ids = array_values(array_filter(array_map('intval', explode(',', (string)($s['ids'] ?? '')))));
    if (!$ids) acc_err('沒有選取發票');
    $ph  = implode(',', array_fill(0, count($ids), '?'));

    $st = $db->prepare("SELECT * FROM acc_invoice WHERE invoice_id IN ($ph) ORDER BY customer_name, invoice_id");
    $st->execute($ids);
    $invs = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$invs) acc_err('找不到發票');

    $sti = $db->prepare("SELECT * FROM acc_invoice_item WHERE invoice_id IN ($ph) ORDER BY invoice_id, src_date, item_id");
    $sti->execute($ids);
    $itemsBy = [];
    foreach ($sti->fetchAll(PDO::FETCH_ASSOC) as $it) $itemsBy[(int)$it['invoice_id']][] = $it;

    $byItem = !empty($s['by_item']);   // 逐品項列出 or 單張彙總一列
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="發票開立清單_' . date('Ymd_Hi') . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");

    if ($byItem) {
        fputcsv($o, ['系統發票序號', '買方統一編號', '買方名稱', '帳款月份', '稅別',
                     '品名', '規格', '數量', '單價', '金額', '來源單號', '來源日期']);
        foreach ($invs as $v) {
            foreach ($itemsBy[(int)$v['invoice_id']] ?? [] as $it) {
                fputcsv($o, [
                    $v['invoice_id'], "\t" . $v['tax_id'], $v['customer_full'] ?: $v['customer_name'],
                    $v['billing_month'], '應稅',
                    $it['product_id'], $it['spec'], $it['qty'],
                    rtrim(rtrim(number_format((float)$it['unit_price'], 4, '.', ''), '0'), '.'),
                    round((float)$it['amount']), $it['src_no'], $it['src_date'],
                ]);
            }
        }
    } else {
        fputcsv($o, ['系統發票序號', '買方統一編號', '買方名稱', '帳款月份', '稅別',
                     '品名', '數量', '單價', '銷售額(未稅)', '稅額', '總計(含稅)', '明細筆數', '備註']);
        foreach ($invs as $v) {
            $cnt = count($itemsBy[(int)$v['invoice_id']] ?? []);
            fputcsv($o, [
                $v['invoice_id'], "\t" . $v['tax_id'], $v['customer_full'] ?: $v['customer_name'],
                $v['billing_month'], '應稅',
                $v['billing_month'] . ' 加工費', 1, round((float)$v['sales_amount']),
                round((float)$v['sales_amount']), round((float)$v['tax_amount']),
                round((float)$v['total_amount']), $cnt, $v['note'],
            ]);
        }
    }
    fclose($o);
    exit;
}

/* ══ ERP 客戶對帳單匯入（以 ERP 為準，更新網頁出貨明細的單價／數量） ══════ */
case 'erp_stmt_upload': {
    require_once $document_root . '/EGsystem/src/common/acc_erp_stmt_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $f = $_FILES['file'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) acc_err('請選擇要上傳的 ERP 對帳單檔案');
    $ext = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['xls', 'xlsx'], true)) acc_err('只接受 .xls 或 .xlsx 檔案');
    if ($f['size'] > 10 * 1024 * 1024) acc_err('檔案過大（上限 10MB）');
    try { $parsed = acc_erp_stmt_parse($f['tmp_name']); }
    catch (Throwable $e) { acc_err('無法讀取檔案：' . $e->getMessage()); }
    if (!$parsed['lines']) acc_err('檔案裡找不到對帳明細（需有「日期｜單號｜品名規格｜數量｜單位｜單價｜金額」表頭的 ERP 客戶對帳單）');
    $m = acc_erp_stmt_match($db, $parsed['lines']);
    $token = bin2hex(random_bytes(10));
    $fname = acc_u8((string)$f['name']);
    $_SESSION['acc_erp_stmt'] = array_slice(($_SESSION['acc_erp_stmt'] ?? []) + [$token => [
        'token' => $token, 'file_name' => $fname, 'entries' => $m['entries'], 'their_total' => null,
        'customer_id' => (string)$parsed['customer_id']]], -3, 3, true);
    $sumAmt = 0.0; foreach ($parsed['lines'] as $l) $sumAmt += $l['amount'];
    $_SESSION['acc_erp_stmt'][$token]['their_total'] = ($parsed['total_declared'] !== null) ? (float)$parsed['total_declared'] : $sumAmt;
    acc_out(['token' => $token, 'file_name' => $fname, 'customer_id' => $parsed['customer_id'],
             'customer_name' => $parsed['customer_name'], 'range' => $parsed['range'],
             'line_cnt' => count($parsed['lines']), 'lines_amount' => $sumAmt,
             'net' => $sumAmt, 'tax' => round($sumAmt * acc_tax_rate($db)), 'total' => $sumAmt + round($sumAmt * acc_tax_rate($db)),
             'declared_total' => $parsed['total_declared'],
             'entries' => $m['entries'], 'summary' => $m['summary'], 'is_numbers' => $m['is_numbers']]);
}

case 'erp_stmt_recon_link': {
    require_once $document_root . '/EGsystem/src/common/acc_erp_stmt_lib.php';
    require_once $document_root . '/EGsystem/src/common/acc_erp_batch_lib.php';
    $stash = acc_erp_stash_get((string)($_POST['token'] ?? ''), $uid);
    if (!$stash) acc_err('比對結果已逾時，請重新上傳檔案');
    $keep = json_decode((string)($_POST['keep_adj'] ?? '[]'), true);
    $sd = (($_POST['side'] ?? 'ar') === 'ap') ? 'ap' : 'ar';
    $r = acc_erp_stmt_recon_target($db, $stash, is_array($keep) ? array_map('intval', $keep) : [], $sd);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

case 'erp_stmt_sync': {
    require_once $document_root . '/EGsystem/src/common/acc_erp_stmt_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    require_once $document_root . '/EGsystem/src/common/acc_erp_batch_lib.php';
    $stash = acc_erp_stash_get((string)($_POST['token'] ?? ''), $uid);
    if (!$stash) acc_err('比對結果已逾時，請重新上傳檔案');
    $r = acc_erp_stmt_sync($db, $stash, (string)($_SESSION['userName'] ?? $uid), ['user' => $u ?? null, 'uid' => (int)$uid]);
    if (empty($r['success'])) acc_err($r['message'] ?? '同步失敗');
    acc_out($r);
}

case 'erp_stmt_tl_cands': {   // 網頁查無的 J 單：回傳可綁定的 BOM 候選（自動綁定或請使用者挑）
    require_once $document_root . '/EGsystem/src/common/acc_erp_stmt_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    require_once $document_root . '/EGsystem/src/common/acc_erp_batch_lib.php';
    $stash = acc_erp_stash_get((string)($_POST['token'] ?? ''), $uid);
    if (!$stash) acc_err('比對結果已逾時，請重新上傳檔案');
    $ix = json_decode((string)($_POST['idx'] ?? '[]'), true);
    acc_out(['cands' => acc_erp_stmt_tl_candidates($db, $stash, is_array($ix) ? array_map('intval', $ix) : [])]);
}

case 'erp_stmt_keys': {
    require_once $document_root . '/EGsystem/src/common/acc_erp_stmt_lib.php';
    require_once $document_root . '/EGsystem/src/common/acc_erp_batch_lib.php';
    $stash = acc_erp_stash_get((string)($_POST['token'] ?? ''), $uid);
    if (!$stash) acc_err('ERP 對帳單比對結果已逾時（只保留最近 3 份），請回匯入頁重新上傳');
    acc_out(['keys' => acc_erp_stmt_drop_locked($db, acc_erp_stmt_checked_keys($db, $stash))]);
}

case 'erp_stmt_apply': {
    require_once $document_root . '/EGsystem/src/common/acc_erp_stmt_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $token = (string)($_POST['token'] ?? '');
    require_once $document_root . '/EGsystem/src/common/acc_erp_batch_lib.php';
    $stash = acc_erp_stash_get($token, $uid);
    if (!$stash) acc_err('比對結果已逾時，請重新上傳檔案');
    $ids = json_decode($_POST['is_ids'] ?? '[]', true);
    $irIds = json_decode($_POST['ir_ids'] ?? '[]', true);
    if (!is_array($ids)) $ids = [];
    if (!is_array($irIds)) $irIds = [];
    $newIdx = json_decode($_POST['new_idx'] ?? '[]', true);
    if (!is_array($newIdx)) $newIdx = [];
    $newIdx = array_map('intval', $newIdx);
    $tlIds = json_decode($_POST['tl_ids'] ?? '[]', true); if (!is_array($tlIds)) $tlIds = [];
    $puIds = json_decode($_POST['rcpt_ids'] ?? '[]', true); if (!is_array($puIds)) $puIds = [];
    $delIdx = json_decode($_POST['del_idx'] ?? '[]', true); if (!is_array($delIdx)) $delIdx = [];
    if (!$ids && !$irIds && !$newIdx && !$tlIds && !$puIds && !$delIdx) acc_err('沒有勾選要更新的明細');
    $uname = (string)($_SESSION['userName'] ?? $uid);
    $r = $ids ? acc_erp_stmt_apply($db, $stash, $ids, $uname) : ['success' => true, 'updated' => 0, 'skipped' => []];
    if (!$r['success']) acc_err($r['message']);
    $r['created'] = 0;
    if ($newIdx) {   // 網頁查無的明細：依勾選新增出貨明細
        $r3 = acc_erp_stmt_create_missing($db, $stash, $uname, $newIdx);
        $r['created'] = (int)$r3['created'];
        $r['skipped'] = array_merge($r['skipped'] ?? [], $r3['skipped']);
        $r['message'] = '已更新 ' . (int)$r['updated'] . ' 筆，新增 ' . $r['created'] . ' 筆' . ($r['skipped'] ? '，略過 ' . count($r['skipped']) . ' 筆' : '');
    }
    if ($tlIds || $puIds) {   // 應付：J 製程移轉憑單／II 採購進貨單的單價
        $r4 = acc_erp_stmt_apply_ap($db, $stash, $tlIds, $puIds, $uname, $u ?? null);
        $r['updated'] = (int)$r['updated'] + (int)$r4['updated'];
        $r['skipped'] = array_merge($r['skipped'] ?? [], $r4['skipped']);
    }
    if ($newIdx) {   // 網頁查無的 II 進貨單：補登成無申請單據的進貨單
        $r5 = acc_erp_stmt_create_missing_purc($db, $stash, (int)$uid, $uname, $newIdx);
        $r['created'] = (int)$r['created'] + (int)$r5['created'];
        $r['skipped'] = array_merge($r['skipped'] ?? [], $r5['skipped']);
    }
    $tlPick = json_decode((string)($_POST['tl_pick'] ?? '{}'), true); if (!is_array($tlPick)) $tlPick = [];
    if ($newIdx) {   // 網頁查無的 J 單：綁定 BOM 後新增製程移轉憑單
        $r6 = acc_erp_stmt_create_missing_tlog($db, $stash, $uname, $newIdx, $tlPick);
        $r['created'] = (int)$r['created'] + (int)$r6['created'];
        $r['skipped'] = array_merge($r['skipped'] ?? [], $r6['skipped']);
    }
    if ($newIdx) {   // 網頁查無的退貨（IR）：新增進退貨單
        $r7 = acc_erp_stmt_create_missing_returns($db, $stash, $uname, $newIdx);
        $r['created'] = (int)$r['created'] + (int)$r7['created'];
        $r['skipped'] = array_merge($r['skipped'] ?? [], $r7['skipped']);
    }
    if ($tlIds || $puIds || $newIdx) {
        $r['message'] = '已更新 ' . (int)$r['updated'] . ' 筆，新增 ' . (int)$r['created'] . ' 筆' . ($r['skipped'] ? '，略過 ' . count($r['skipped']) . ' 筆' : '');
    }
    if ($irIds) {
        $r2 = acc_erp_stmt_apply_returns($db, $stash, $irIds, $uname);
        if (!$r2['success']) acc_err($r2['message']);
        $r['updated'] = (int)$r['updated'] + (int)$r2['updated'];
        $r['skipped'] = array_merge($r['skipped'] ?? [], $r2['skipped']);
        $r['message'] = '已更新 ' . $r['updated'] . ' 筆' . ($r['skipped'] ? '，略過 ' . count($r['skipped']) . ' 筆' : '');
    }
    $r['deleted'] = 0;
    if ($delIdx) {   // ERP 沒有的網頁明細：依勾選刪除
        $r8 = acc_erp_stmt_delete_site_only($db, $stash, $uname, $delIdx);
        $r['deleted'] = (int)$r8['deleted'];
        $r['skipped'] = array_merge($r['skipped'] ?? [], $r8['skipped']);
        $r['message'] = '已更新 ' . (int)($r['updated'] ?? 0) . ' 筆' . ((int)($r['created'] ?? 0) ? '，新增 ' . (int)$r['created'] . ' 筆' : '')
            . '，刪除 ' . $r['deleted'] . ' 筆' . ($r['skipped'] ? '，略過 ' . count($r['skipped']) . ' 筆' : '');
    }
    acc_out($r);
}

/* ══ ERP 對帳單「批次」：多檔上傳 → 帶到對帳 → 鎖帳 → 開發票 → 轉傳票（只串接既有函式，見 acc_erp_batch_lib.php） ══ */
case 'erp_batch_upload': {
    require_once $document_root . '/EGsystem/src/common/acc_erp_batch_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $fs = $_FILES['files'] ?? null;
    if (!$fs || !is_array($fs['name'])) acc_err('請選擇要上傳的 ERP 對帳單檔案');
    if (count($fs['name']) > 20) acc_err('單次請求最多 20 個檔案（PHP max_file_uploads）');
    $rate = acc_tax_rate($db);
    $rows = []; $dcMap = [];
    foreach ($fs['name'] as $i => $nm) {
        $fname = acc_u8((string)$nm);
        $row = ['file_name' => $fname, 'ok' => false];
        try {
            if ($fs['error'][$i] !== UPLOAD_ERR_OK) throw new Exception('上傳失敗');
            if (!in_array(strtolower(pathinfo((string)$nm, PATHINFO_EXTENSION)), ['xls', 'xlsx'], true)) throw new Exception('只接受 .xls／.xlsx');
            if ($fs['size'][$i] > 10 * 1024 * 1024) throw new Exception('檔案過大（上限 10MB）');
            $parsed = acc_erp_stmt_parse($fs['tmp_name'][$i]);
            if (!$parsed['lines']) throw new Exception('找不到對帳明細');
            $m = acc_erp_stmt_match($db, $parsed['lines']);
            $sumAmt = 0.0; foreach ($parsed['lines'] as $l) $sumAmt += $l['amount'];
            $token = bin2hex(random_bytes(10));
            acc_erp_stash_put($token, ['token' => $token, 'file_name' => $fname, 'entries' => $m['entries'],
                'their_total' => ($parsed['total_declared'] !== null) ? (float)$parsed['total_declared'] : $sumAmt,
                'customer_id' => (string)$parsed['customer_id']], $uid);
            $tax = round($sumAmt * $rate);
            $row = ['file_name' => $fname, 'ok' => true, 'token' => $token, 'customer_id' => $parsed['customer_id'],
                    'customer_name' => $parsed['customer_name'], 'range' => $parsed['range'], 'line_cnt' => count($parsed['lines']),
                    'net' => $sumAmt, 'tax' => $tax, 'total' => $sumAmt + $tax, 'declared_total' => $parsed['total_declared'],
                    'summary' => $m['summary']];
            $dcMap[$token] = 0;
            foreach ($m['entries'] as $ee) if (in_array($ee['status'] ?? '', ['price', 'qty', 'erp_only'], true) && empty($ee['lock'])) $dcMap[$token]++;
            // 已經鎖帳＋發票＋傳票都辦完的客戶不必再列（只要還有一項沒辦就列出，可繼續批次處理）
            $stashX = ['entries' => $m['entries'], 'token' => $token,
                'their_total' => ($parsed['total_declared'] !== null) ? (float)$parsed['total_declared'] : $sumAmt];
            $tg = acc_erp_stmt_recon_target($db, $stashX);
            $tgAp = acc_erp_stmt_recon_target($db, $stashX, [], 'ap');
            $hasApEnt = false;
            foreach ($m['entries'] as $ee) if (in_array($ee['kind'] ?? '', ['tlog', 'purc'], true)) { $hasApEnt = true; break; }
            if (empty($tg['success']) && empty($tgAp['success']) && $hasApEnt) {
                // 應付明細網頁都還查無（要靠「帶到對帳作業」才補登 II／綁 BOM 新增 J）：先列出來，帶入後才有廠商與帳款月份
                $rows[] = ['file_name' => $fname, 'ok' => true, 'token' => $token, 'side' => 'ap', 'customer_id' => $parsed['customer_id'],
                           'customer_name' => $parsed['customer_name'], 'range' => $parsed['range'], 'line_cnt' => count($parsed['lines']),
                           'net' => $sumAmt, 'tax' => round($sumAmt * $rate), 'total' => $sumAmt + round($sumAmt * $rate),
                           'declared_total' => $parsed['total_declared'], 'summary' => $m['summary'],
                           'msg' => '應付：網頁尚無對應的移轉憑單／進貨單，請先按「批次帶到對帳作業」自動補登'];
                continue;
            }
            if (!empty($tgAp['success'])) {
                // 應付（J 移轉憑單／II 進貨單）：另成一列，side=ap。同一份檔也有應收時兩列各自處理、合計各取該側明細
                $netAp = !empty($tg['success']) ? (float)$tgAp['their_total'] : $sumAmt;
                $stAp = acc_erp_batch_status($db, $tgAp['party_id'], $tgAp['bm'], 'ap');
                $rowAp = ['file_name' => $fname, 'ok' => true, 'token' => $token, 'side' => 'ap', 'customer_id' => $parsed['customer_id'],
                          'customer_name' => $parsed['customer_name'], 'range' => $parsed['range'], 'line_cnt' => count($parsed['lines']),
                          'net' => $netAp, 'tax' => round($netAp * $rate), 'total' => $netAp + round($netAp * $rate),
                          'declared_total' => $parsed['total_declared'], 'summary' => $m['summary'],
                          'party_id' => $tgAp['party_id'], 'bm' => $tgAp['bm'], 'status' => $stAp, 'link' => acc_erp_batch_link($tgAp)];
                if ($stAp['sheet_status'] === 'confirmed' && $stAp['vouchers']) {
                    $rowAp = ['file_name' => $fname, 'ok' => true, 'done' => true, 'customer_name' => $tgAp['party_id'], 'bm' => $tgAp['bm']];
                }
                if (!empty($tg['success'])) { $rows[] = $rowAp; $row['net'] = (float)$tg['their_total']; $row['tax'] = round($row['net'] * $rate); $row['total'] = $row['net'] + $row['tax']; }
                else { $rows[] = $rowAp; continue; }   // 只有應付：只列應付那一列
            }
            if (!empty($tg['success'])) {
                $stx = acc_erp_batch_status($db, $tg['party_id'], $tg['bm']);
                // 「辦完了」以這份對帳單自己的明細判定（同客戶同月另一份辦完了，這份不能跟著被藏起來）
                $stf = acc_erp_batch_status($db, $tg['party_id'], $tg['bm'], 'ar', acc_erp_batch_file_keys($db, $stashX, 'ar'));
                if ($stx['sheet_status'] === 'confirmed' && $stf['invoices'] && $stf['vouchers']) {
                    if (empty($tgAp['success'])) @unlink(acc_erp_stash_dir() . DIRECTORY_SEPARATOR . $token . '.json');
                    $row = ['file_name' => $fname, 'ok' => true, 'done' => true, 'customer_name' => $tg['party_id'], 'bm' => $tg['bm']];
                } else {
                    $row += ['side' => 'ar', 'party_id' => $tg['party_id'], 'bm' => $tg['bm'], 'status' => $stf, 'link' => acc_erp_batch_link($tg)];
                }
                // 對應不到客戶主檔：出貨單的客戶簡稱與客戶主檔對不起來，發票／傳票的客戶資料（統編、結帳日…）都會套不上
                $cm = acc_customer_by_name($db);
                if (!isset($cm[$tg['party_id']])) {
                    $row['warn'] = '網頁出貨單的客戶「' . $tg['party_id'] . '」在客戶主檔找不到（可能是簡稱與主檔不同），無法取得統編／結帳日，開發票會失敗。'
                                 . '請到「對帳作業」按「對應到客戶主檔」建立別名後再處理。';
                }
            } else {
                $row['warn'] = '這份對帳單（' . $parsed['customer_name'] . '）無法對應到網頁的出貨明細／客戶：' . ($tg['message'] ?? '')
                             . '。常見原因：出貨單尚未匯入網頁、客戶簡稱與 ERP 不同、或檔案不是客戶對帳單。';
            }
        } catch (Throwable $e) { $row['error'] = $e->getMessage(); }
        $rows[] = $row;
    }
    foreach ($rows as &$rw) if (!empty($rw['token'])) $rw['diff_cnt'] = (int)($dcMap[$rw['token']] ?? 0);
    unset($rw);
    acc_out(['rows' => $rows, 'tax_rate' => $rate]);
}

case 'erp_batch_prepare': {
    require_once $document_root . '/EGsystem/src/common/acc_erp_batch_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    $bSide = (($_POST['side'] ?? 'ar') === 'ap') ? 'ap' : 'ar';
    if (!$perms['canEdit'] || empty($bSide === 'ap' ? $perms['canReconAp'] : $perms['canReconAr'])) acc_err($bSide === 'ap' ? '無會計登錄／應付對帳權限' : '無會計登錄／應收對帳權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $stash = acc_erp_stash_get((string)($_POST['token'] ?? ''), $uid);
    if (!$stash) acc_err('比對結果已逾時，請重新上傳檔案');
    $r = acc_erp_batch_prepare($db, $stash, $u, (string)($_SESSION['userName'] ?? $uid), $bSide, ($_POST['nosync'] ?? '') !== '1');
    if (empty($r['success'])) acc_err($r['message']);
    acc_out($r);
}

case 'erp_batch_diffs': {   // 批次：某一份對帳單與網頁的差異明細（供勾選後呼叫 erp_stmt_apply 以 ERP 為準更新）
    require_once $document_root . '/EGsystem/src/common/acc_erp_batch_lib.php';
    $stash = acc_erp_stash_get((string)($_POST['token'] ?? ''), $uid);
    if (!$stash) acc_err('比對結果已逾時，請重新上傳檔案');
    $ents = [];
    foreach ($stash['entries'] as $i => $e) { $e['_i'] = $i; $ents[] = $e; }
    acc_out(['entries' => $ents, 'file_name' => $stash['file_name'] ?? '']);
}

case 'erp_batch_status': {
    require_once $document_root . '/EGsystem/src/common/acc_erp_batch_lib.php';
    $pairs = json_decode((string)($_POST['pairs'] ?? '[]'), true);
    if (!is_array($pairs)) acc_err('資料格式錯誤');
    $out = [];
    foreach ($pairs as $p) {
        $party = acc_u8(trim((string)($p['party_id'] ?? ''))); $bm = trim((string)($p['bm'] ?? ''));
        if ($party === '' || !preg_match('/^\d{4}-\d{2}$/', $bm)) continue;
        $sd = (($p['side'] ?? 'ar') === 'ap') ? 'ap' : 'ar';
        $fk = null;   // 帶 token＝只看這份對帳單的發票／傳票（同客戶同月多份對帳單分開開時用）
        if (!empty($p['token']) && ($stx = acc_erp_stash_get((string)$p['token'], $uid))) $fk = acc_erp_batch_file_keys($db, $stx, $sd);
        $out[] = ['party_id' => $party, 'bm' => $bm, 'side' => $sd, 'token' => (string)($p['token'] ?? ''), 'status' => acc_erp_batch_status($db, $party, $bm, $sd, $fk)];
    }
    acc_out(['rows' => $out]);
}

case 'erp_batch_lock': case 'erp_batch_invoice': case 'erp_batch_voucher': {
    require_once $document_root . '/EGsystem/src/common/acc_erp_batch_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $party = acc_u8(trim((string)($_POST['party_id'] ?? ''))); $bm = trim((string)($_POST['bm'] ?? ''));
    if ($party === '' || !preg_match('/^\d{4}-\d{2}$/', $bm)) acc_err('缺少客戶或帳款月份');
    $bSide = (($_POST['side'] ?? 'ar') === 'ap') ? 'ap' : 'ar';
    $fKeys = null;   // 帶 token＝只處理這份對帳單的明細（同客戶同月多份對帳單各自開發票／傳票）
    if ($action !== 'erp_batch_lock' && !empty($_POST['token'])) {
        $stx = acc_erp_stash_get((string)$_POST['token'], $uid);
        if (!$stx) acc_err('比對結果已逾時，請重新上傳檔案');
        $fKeys = acc_erp_batch_file_keys($db, $stx, $bSide);
    }
    if ($action === 'erp_batch_lock') {
        acc_recon_guard($perms, $bSide === 'ap' ? 'TLOG' : 'IS');
        $r = acc_erp_batch_lock($db, $party, $bm, $u, $bSide);
    } else {
        if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
        if ($action === 'erp_batch_invoice') {
            if ($bSide === 'ap') { acc_recon_guard($perms, 'TLOG'); $r = acc_erp_batch_vendor_inv($db, $party, $bm, trim((string)($_POST['date'] ?? '')), (string)($_POST['invoice_no'] ?? '')); }
            else $r = acc_erp_batch_invoice($db, $party, $bm, trim((string)($_POST['date'] ?? '')), (string)$uid, (string)($_POST['invoice_no'] ?? ''), $fKeys);
        }
        else $r = acc_erp_batch_voucher($db, $party, $bm, trim((string)($_POST['date'] ?? '')), acc_u8((string)($_POST['voucher_no'] ?? '')), (string)($_SESSION['userName'] ?? $uid), $bSide, $fKeys);
    }
    if (empty($r['success'])) acc_err($r['message'] ?? '失敗');
    $r['status'] = acc_erp_batch_status($db, $party, $bm, $bSide, $fKeys);
    acc_out($r);
}

/* ══ 傳票（請款） ═════════════════════════════════════════════════════ */
/* 無單據開立「對象」自動完成：客戶簡稱＋編號、廠商名稱＋編號（只讀） */
case 'vch_party_names': {
    $out = [];
    foreach (acc_customer_options($db) as $c) {
        $out[] = ['name' => (string)$c['customer'], 'id' => (string)$c['customer_id']];
    }
    if (!empty(($_POST ?: $_GET)['only_customer'])) acc_out(['names' => $out]);
    try {
        foreach ($db->query("SELECT maker_id_no, maker_id FROM maker_list ORDER BY maker_id")->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $out[] = ['name' => (string)$m['maker_id'], 'id' => (string)$m['maker_id_no']];
        }
    } catch (Throwable $e) {}
    acc_out(['names' => $out]);
}

case 'vch_parties': {
    require_once $document_root . '/EGsystem/src/common/acc_voucher_lib.php';
    $s = $_POST ?: $_GET;
    $side = (($s['side'] ?? 'ar') === 'ap') ? 'ap' : 'ar';
    $bm = trim((string)($s['bm'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}$/', $bm)) acc_err('請指定帳款月份');
    $out = [];
    if ($side === 'ar') {
        $r = acc_ar_summary($db, ['bm_from' => $bm, 'bm_to' => $bm, 'per_page' => 0]);
        $cmap = acc_customer_by_name($db);
        foreach ($r['rows'] as $x) $out[] = ['id' => $x['customer'], 'name' => trim((string)($cmap[$x['customer']]['customer'] ?? '')) ?: $x['customer'], 'code' => $x['customer_id'],
                                             'full' => $x['customer_full'], 'cnt' => (int)$x['ship_cnt'] + (int)$x['ret_cnt'], 'amount' => (float)$x['net_amt']];
    } else {
        $r = acc_ap_summary($db, ['ym_from' => $bm, 'ym_to' => $bm, 'per_page' => 0]);
        foreach ($r['rows'] as $x) $out[] = ['id' => $x['maker_id_no'], 'name' => $x['maker_name'], 'code' => $x['maker_id_no'],
                                             'full' => $x['maker_full'], 'cnt' => (int)$x['cnt'], 'amount' => (float)$x['amount']];
    }
    // 已有「已確認鎖帳」對帳單的對象，筆數與金額改以鎖帳內容為準（與發票、傳票明細一致）
    try {
        $cq = $db->prepare("SELECT party_id FROM acc_recon_sheet WHERE side=? AND billing_month=? AND status='confirmed'");
        $cq->execute([$side, $bm]);
        $conf = array_flip($cq->fetchAll(PDO::FETCH_COLUMN));
        // 鎖帳對帳單帶入「出貨日在掃描區間外」的憑證時，來源彙總不含該對象，補進下拉
        $have = array_flip(array_column($out, 'id'));
        foreach (array_keys($conf) as $pid) {
            $pid = (string)$pid;
            if (isset($have[$pid])) continue;
            $cd = acc_voucher_candidates($db, $side, $pid, $bm);
            if (!$cd['items']) continue;
            [$nm, $ecode, $efull] = acc_party_name_code($db, $side, $pid);
            $out[] = ['id' => $pid, 'name' => $nm, 'code' => $ecode, 'full' => $efull, 'cnt' => 0, 'amount' => 0.0];
        }
        foreach ($out as &$po) {
            if (!isset($conf[$po['id']])) continue;
            $cd = acc_voucher_candidates($db, $side, (string)$po['id'], $bm);
            $po['cnt'] = count($cd['items']);
            $po['amount'] = array_sum(array_column($cd['items'], 'amount'));
        }
        unset($po);
    } catch (Throwable $e) {}
    acc_out(['parties' => $out]);
}

case 'vch_pending': {
    // 待開傳票清單：只列「已確認鎖帳」的對帳單（對象×帳款月份）裡還有未被傳票佔用明細者。
    // 帳款月份可不限（全部）／今年／單月，伺服端分頁（每頁 10 筆）
    require_once $document_root . '/EGsystem/src/common/acc_voucher_lib.php';
    $s = $_POST ?: $_GET;
    $side = (($s['side'] ?? 'ar') === 'ap') ? 'ap' : 'ar';
    $f = trim((string)($s['bm_from'] ?? '')); $t = trim((string)($s['bm_to'] ?? ''));
    foreach ([$f, $t] as $v) if ($v !== '' && !preg_match('/^\d{4}-\d{2}$/', $v)) acc_err('帳款月份格式錯誤');
    $kw = acc_u8(trim((string)($s['kw'] ?? '')));
    $page = max(1, (int)($s['page'] ?? 1));
    $per = 10;
    $cq = $db->prepare("SELECT party_id, billing_month FROM acc_recon_sheet WHERE side=? AND status='confirmed'"
        . ($f !== '' ? " AND billing_month>=?" : "") . ($t !== '' ? " AND billing_month<=?" : ""));
    $cq->execute(array_values(array_filter([$side, $f ?: null, $t ?: null], fn($x) => $x !== null)));
    $conf = []; $mn = ''; $mx = '';
    foreach ($cq->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $conf[$c['party_id'] . '|' . $c['billing_month']] = true;
        if ($mn === '' || $c['billing_month'] < $mn) $mn = $c['billing_month'];
        if ($c['billing_month'] > $mx) $mx = $c['billing_month'];
    }
    $rows = [];
    if ($conf) {
        if ($side === 'ar') {
            $r = acc_ar_summary($db, ['bm_from' => $mn, 'bm_to' => $mx, 'per_page' => 0, 'unvouch' => 1, 'kw' => $kw]);
            foreach ($r['rows'] as $x) $rows[] = ['id' => $x['customer'], 'name' => $x['customer'], 'code' => $x['customer_id'],
                'bm' => $x['billing_month'], 'cnt' => (int)$x['ship_cnt'] + (int)$x['ret_cnt'], 'amount' => (float)$x['net_amt']];
        } else {
            $r = acc_ap_summary($db, ['ym_from' => $mn, 'ym_to' => $mx, 'per_page' => 0, 'unvouch' => 1, 'kw' => $kw]);
            foreach ($r['rows'] as $x) $rows[] = ['id' => $x['maker_id_no'], 'name' => $x['maker_name'], 'code' => $x['maker_id_no'],
                'bm' => $x['invoice_ym'], 'cnt' => (int)$x['cnt'], 'amount' => (float)$x['amount']];
        }
        $rows = array_values(array_filter($rows, fn($x) => isset($conf[$x['id'] . '|' . $x['bm']])));
        // 鎖帳對帳單可能帶入「出貨日在掃描區間外」的憑證（跨月找單／結帳日屬別月），來源彙總撈不到；
        // 已確認卻沒出現在彙總的對帳單，補一列，由下方逐組驗證實際可開明細（沒有可開的會被濾掉）
        $seen = [];
        foreach ($rows as $x) $seen[$x['id'] . '|' . $x['bm']] = true;
        $vm = acc_voucher_src_map($db);
        $lq = $db->prepare("SELECT s.party_id, s.billing_month, l.src_type, l.src_id
                            FROM acc_recon_sheet s JOIN acc_recon_line l ON l.sheet_id=s.sheet_id
                            WHERE s.side=? AND s.status='confirmed' AND l.src_id>0 AND l.split_parent IS NULL"
            . ($f !== '' ? " AND s.billing_month>=?" : "") . ($t !== '' ? " AND s.billing_month<=?" : ""));
        $lq->execute(array_values(array_filter([$side, $f ?: null, $t ?: null], fn($x) => $x !== null)));
        $extra = [];
        foreach ($lq->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $ck = $l['party_id'] . '|' . $l['billing_month'];
            if (isset($seen[$ck]) || isset($extra[$ck])) continue;
            if (isset($vm[strtoupper($l['src_type']) . '-' . (int)$l['src_id']])) continue;   // 已被傳票佔用
            if ($kw !== '' && mb_stripos($l['party_id'], $kw) === false) continue;
            [$enm, $ecode] = acc_party_name_code($db, $side, (string)$l['party_id']);
            $extra[$ck] = ['id' => $l['party_id'], 'name' => $enm, 'code' => $ecode,
                           'bm' => $l['billing_month'], 'cnt' => 0, 'amount' => 0.0];
        }
        foreach ($extra as $e) $rows[] = $e;
    }
    // 折扣%：客戶主檔設定且接受扣%者（應付沒有）；開立傳票時會自動以此計「銷貨折讓」
    foreach ($rows as &$dx) {
        $dx['disc_pct'] = 0.0;
        if ($side === 'ar') {
            try {
                $cu = acc_customer_of_name($db, (string)$dx['id']);
                $dx['disc_pct'] = (float)acc_disc_pct_of($cu);
                // 顯示名稱用客戶主檔的簡稱（ERP 出貨單上的客戶名稱可能是全名或舊寫法）
                if ($cu && trim((string)($cu['customer'] ?? '')) !== '') $dx['name'] = (string)$cu['customer'];
            } catch (Throwable $e) {}
            // 未開金額改為扣除折扣後的金額（發票實際開立的金額）
            $dx['amount_gross'] = $dx['amount'];
            $dx['amount'] = (float)$dx['amount'] - acc_disc_amount((float)$dx['amount'], (float)$dx['disc_pct']);
        }
    }
    unset($dx);
    usort($rows, fn($a, $b) => strcmp($b['bm'], $a['bm']) ?: strnatcasecmp($a['name'], $b['name']));
    $total = count($rows);
    // 批次開立用：全部符合條件的組別（只帶鍵與顯示用欄位，供「全選全部」跨頁勾選）
    $allKeys = array_map(fn($x) => ['id' => $x['id'], 'bm' => $x['bm'], 'name' => $x['name'], 'code' => $x['code'], 'cnt' => $x['cnt'], 'amount' => $x['amount'], 'disc_pct' => $x['disc_pct']], $rows);
    // 點開後實際可開的明細範圍（鎖帳對帳單上的憑證）才是真相：只驗證「目前這一頁」，
    // 全部逐組重算要數秒（200 多組），會讓清單一直停在載入中
    // 依序驗證到湊滿「目前這頁」為止；已開完的組直接略過，後面沒驗證的照原數量算進總數
    $pageRows = []; $need = $page * $per; $ok = []; $rest = 0;
    $GLOBALS['acc_map_cache_on'] = true;
    foreach ($rows as $x) {
        if (count($ok) >= $need) { $rest++; continue; }
        try {
            $c = acc_voucher_candidates($db, $side, (string)$x['id'], (string)$x['bm']);
            $cnt = 0; $amt = 0.0;
            foreach ($c['items'] as $it) if (empty($it['locked'])) { $cnt++; $amt += (float)$it['amount']; }
            if ($cnt === 0) continue;
            if ($cnt !== (int)$x['cnt']) {
                $x['cnt'] = $cnt; $x['amount_gross'] = $amt;
                $x['amount'] = $amt - ($side === 'ar' ? acc_disc_amount($amt, (float)$x['disc_pct']) : 0);
            }
        } catch (Throwable $e) { error_log('vch_pending verify: ' . $e->getMessage()); }
        $ok[] = $x;
    }
    $pageRows = array_slice($ok, ($page - 1) * $per, $per);
    $total = count($ok) + $rest;
    acc_out(['rows' => $pageRows, 'total' => $total, 'page' => $page, 'per_page' => $per, 'all' => $allKeys]);
}

case 'vch_batch_one': {
    require_once $document_root . '/EGsystem/src/common/acc_voucher_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    acc_out(acc_voucher_batch_one($db, (string)($_POST['side'] ?? 'ar'), acc_u8(trim((string)($_POST['party_id'] ?? ''))),
        trim((string)($_POST['bm'] ?? '')), trim((string)($_POST['voucher_date'] ?? '')), (int)($_POST['serial_from'] ?? 1),
        (string)($_SESSION['userName'] ?? $uid), trim((string)($_POST['fixed_no'] ?? '')), !empty($_POST['confirmed'])));
}

case 'vch_candidates': {
    require_once $document_root . '/EGsystem/src/common/acc_voucher_lib.php';
    $s = $_POST ?: $_GET;
    $side = (($s['side'] ?? 'ar') === 'ap') ? 'ap' : 'ar';
    $pid = acc_u8(trim((string)($s['party_id'] ?? '')));
    $bm = trim((string)($s['bm'] ?? ''));
    if ($pid === '' || !preg_match('/^\d{4}-\d{2}$/', $bm)) acc_err('缺少對象或帳款月份');
    acc_out(acc_voucher_candidates($db, $side, $pid, $bm, acc_u8(trim((string)($s['doc_no'] ?? '')))));
}

case 'vch_other_invoices': {
    require_once $document_root . '/EGsystem/src/common/acc_voucher_lib.php';
    $s = $_POST ?: $_GET;
    $pid = acc_u8(trim((string)($s['party_id'] ?? '')));
    $bm = trim((string)($s['bm'] ?? ''));
    if ($pid === '' || !preg_match('/^\d{4}-\d{2}$/', $bm)) acc_err('缺少對象或帳款月份');
    acc_out(['items' => acc_voucher_other_month_items($db, $pid, $bm)]);
}

case 'vch_find_doc': {
    // 依出貨單號／退貨單號找出所屬客戶與帳款月份（傳票開立頁直接輸入單號用）
    require_once $document_root . '/EGsystem/src/common/acc_lib.php';
    $no = strtoupper(trim((string)($_POST['no'] ?? $_GET['no'] ?? '')));
    if ($no === '') acc_err('請輸入單號');
    $global = acc_global_cutoff($db);
    $custMap = acc_customer_by_name($db);
    $hits = [];
    $st = $db->prepare("SELECT IS_id AS id, IS_number AS no, Client_name, DATE_FORMAT(Order_date,'%Y-%m-%d') AS d, billing_month_override AS bo FROM is_list WHERE IS_number = ? LIMIT 5");
    $st->execute([$no]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $hits[] = $r;
    if (!$hits) {
        $st = $db->prepare("SELECT IR_id AS id, IR_no AS no, Client_name, DATE_FORMAT(IR_date,'%Y-%m-%d') AS d, billing_month_override AS bo FROM ir_track WHERE IR_no = ? LIMIT 5");
        $st->execute([$no]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $hits[] = $r;
    }
    if (!$hits) acc_err('查無單號 ' . $no);
    $r = $hits[0];
    $name = trim((string)$r['Client_name']);
    $bm = trim((string)$r['bo']);
    if (!preg_match('/^\d{4}-\d{2}$/', $bm)) $bm = acc_bm_for($db, (string)$r['d'], $custMap[$name] ?? null, $global);
    acc_out(['party_id' => $name, 'bm' => $bm, 'no' => $r['no']]);
}

case 'vch_prepay_avail': {
    require_once $document_root . '/EGsystem/src/common/acc_voucher_lib.php';
    $sel = json_decode((string)($_POST['sel'] ?? '[]'), true);
    if (!is_array($sel)) $sel = [];
    acc_out(acc_vch_prepay_avail($db, $sel));
}

case 'vch_create': {
    require_once $document_root . '/EGsystem/src/common/acc_voucher_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $sel = json_decode($_POST['sel'] ?? '[]', true);
    if (!is_array($sel)) acc_err('資料格式錯誤');
    $extra = json_decode((string)($_POST['extra'] ?? '[]'), true);
    if (!is_array($extra)) $extra = [];
    foreach ($extra as &$ex) { if (isset($ex['name'])) $ex['name'] = acc_u8((string)$ex['name']); if (isset($ex['memo'])) $ex['memo'] = acc_u8((string)$ex['memo']); }
    unset($ex);
    $r = acc_voucher_create($db, (string)($_POST['side'] ?? 'ar'), acc_u8(trim((string)($_POST['party_id'] ?? ''))),
        trim((string)($_POST['bm'] ?? '')), trim((string)($_POST['voucher_date'] ?? '')),
        acc_u8((string)($_POST['voucher_no'] ?? '')), acc_u8((string)($_POST['note'] ?? '')), $sel,
        (string)($_SESSION['userName'] ?? $uid), $extra, (string)($_POST['rounding'] ?? 'none'),
        (array)json_decode((string)($_POST['exp_choice'] ?? '[]'), true),
        (array)json_decode((string)($_POST['auto_ovr'] ?? '[]'), true), acc_u8(trim((string)($_POST['doc_no'] ?? ''))),
        (array)json_decode((string)($_POST['tax_free'] ?? '[]'), true), (string)($_POST['ap_mode'] ?? 'auto'), (string)($_POST['apa_mode'] ?? 'merge'), (string)($_POST['ret_mode'] ?? 'merge'));
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

case 'vch_order_search': {
    require_once $document_root . '/EGsystem/src/common/acc_voucher_lib.php';
    $s = $_POST ?: $_GET;
    $r = acc_voucher_order_search($db, acc_u8(trim((string)($s['kw'] ?? ''))), acc_u8(trim((string)($s['cust'] ?? ''))));
    foreach ($r['rows'] as &$x) $x['overpaid'] = acc_customer_overpaid($db, (string)($x['customer_id'] ?: $x['Client_name_ID']));
    unset($x);
    acc_out($r);
}

case 'vch_prepay_invoice': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $r = acc_prepay_invoice_create($db, (int)($_POST['voucher_id'] ?? 0), (string)$uid);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

case 'vch_create_manual': {
    require_once $document_root . '/EGsystem/src/common/acc_voucher_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $lines = json_decode(acc_u8((string)($_POST['lines'] ?? '[]')), true);
    if (!is_array($lines)) acc_err('資料格式錯誤');
    $oas = json_decode(acc_u8((string)($_POST['orders'] ?? '[]')), true);
    if (!is_array($oas)) $oas = [];
    $r = acc_voucher_create_manual($db, (string)($_POST['kind'] ?? 'free'), $oas, acc_u8(trim((string)($_POST['party_name'] ?? ''))),
        trim((string)($_POST['voucher_date'] ?? '')), acc_u8((string)($_POST['voucher_no'] ?? '')), acc_u8((string)($_POST['note'] ?? '')), $lines,
        (string)($_SESSION['userName'] ?? $uid));
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

case 'vch_list': {
    require_once $document_root . '/EGsystem/src/common/acc_voucher_lib.php';
    $s = $_POST ?: $_GET;
    $s['kw'] = acc_u8(trim((string)($s['kw'] ?? '')));
    $s['party_name'] = acc_u8(trim((string)($s['party_name'] ?? '')));
    require_once $document_root . '/EGsystem/src/common/acc_vch_x_lib.php';
    $side = trim((string)($s['side'] ?? ''));
    if ($side === '' || $side === 'rcpt' || $side === 'pay') {   // 全部傳票＝請款／預收／無單據＋收款／入帳／付款傳票，一起排序分頁
        $per = (int)($s['per_page'] ?? 20); if (!in_array($per, [5, 10, 20, 50], true)) $per = 20;
        $page = max(1, (int)($s['page'] ?? 1));
        $rows = acc_vx_list($db, $s);
        if ($side === '') { $s['_all'] = 1; $rows = array_merge(acc_voucher_list($db, $s)['rows'], $rows); }
        usort($rows, function ($a, $b) {
            $ea = trim((string)($a['voucher_no'] ?? '')) === ''; $eb = trim((string)($b['voucher_no'] ?? '')) === '';
            if ($ea !== $eb) return $ea ? 1 : -1;
            $c = strcmp((string)$b['voucher_no'], (string)$a['voucher_no']);
            return $c ?: ((int)($b['voucher_id'] ?? 0) <=> (int)($a['voucher_id'] ?? 0));
        });
        acc_out(['rows' => array_slice($rows, ($page - 1) * $per, $per), 'total' => count($rows), 'page' => $page, 'per_page' => $per]);
    }
    acc_out(acc_voucher_list($db, $s));
}

case 'vch_x_get': {
    require_once $document_root . '/EGsystem/src/common/acc_vch_x_lib.php';
    $s = $_POST ?: $_GET;
    $v = acc_vx_get($db, (string)($s['kind'] ?? ''), (int)($s['id'] ?? 0));
    if (!$v) acc_err('找不到傳票', 404);
    acc_out(['voucher' => $v]);
}

case 'vch_x_redo': {   // 重作傳票：依目前的收款／付款資料重新產生分錄，沿用原傳票號碼與日期
    require_once $document_root . '/EGsystem/src/common/acc_vch_x_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $r = acc_vx_redo($db, (string)($_POST['kind'] ?? ''), (int)($_POST['id'] ?? 0));
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

case 'vch_x_update': {
    require_once $document_root . '/EGsystem/src/common/acc_vch_x_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $r = acc_vx_update($db, (string)($_POST['kind'] ?? ''), (int)($_POST['id'] ?? 0), acc_u8((string)($_POST['voucher_no'] ?? '')),
        trim((string)($_POST['voucher_date'] ?? '')), json_decode(acc_u8((string)($_POST['lines'] ?? '[]')), true) ?: [], (string)($_SESSION['userName'] ?? $uid));
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

case 'vch_get': {
    require_once $document_root . '/EGsystem/src/common/acc_voucher_lib.php';
    $s = $_POST ?: $_GET;
    $v = acc_voucher_get($db, (int)($s['voucher_id'] ?? 0));
    if (!$v) acc_err('找不到傳票', 404);
    acc_out($v);
}

case 'vch_update': {
    require_once $document_root . '/EGsystem/src/common/acc_voucher_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $r = acc_voucher_update($db, (int)($_POST['voucher_id'] ?? 0), acc_u8((string)($_POST['voucher_no'] ?? '')),
        trim((string)($_POST['voucher_date'] ?? '')), acc_u8((string)($_POST['note'] ?? '')), (string)($_SESSION['userName'] ?? $uid),
        isset($_POST['lines']) ? (json_decode(acc_u8((string)$_POST['lines']), true) ?: []) : null);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

case 'vch_accounts': {
    require_once $document_root . '/EGsystem/src/common/acc_voucher_lib.php';
    acc_voucher_ensure($db);
    acc_out(['accounts' => acc_vch_accounts($db), 'all_accounts' => acc_vch_accounts($db, true), 'categories' => acc_vch_categories($db), 'cfg' => acc_vch_acct_cfg($db), 'prefix_rules' => acc_vch_prefix_rules($db), 'proc_bind' => acc_vch_proc_bind($db), 'proc_lists' => acc_vch_proc_lists($db), 'labels' => acc_vch_acct_labels(),
             'slots' => acc_vch_sign_slots(), 'tax_rate' => acc_tax_rate($db), 'me' => (string)($u['user_cname'] ?? ($_SESSION['userName'] ?? '')),
             'company' => (string)$db->query("SELECT COALESCE(NULLIF(customer_full,''),customer) FROM customer_list WHERE is_own_company=1 ORDER BY customer_id LIMIT 1")->fetchColumn()]);
}

case 'vch_accounts_save': {
    require_once $document_root . '/EGsystem/src/common/acc_voucher_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canAdmin']) acc_err('只有會計管理員可以修改科目設定', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $rows = json_decode((string)($_POST['rows'] ?? '[]'), true);
    if (!is_array($rows)) acc_err('沒有要儲存的科目');
    foreach ($rows as &$rw) foreach (['name', 'summary', 'note'] as $f) if (isset($rw[$f])) $rw[$f] = acc_u8((string)$rw[$f]);
    unset($rw);
    $del = json_decode((string)($_POST['del'] ?? '[]'), true);
    if (!is_array($del)) acc_err('資料格式錯誤');
    $r = acc_vch_accounts_save($db, $rows, $del);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

case 'vch_categories_save': {
    require_once $document_root . '/EGsystem/src/common/acc_voucher_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canAdmin']) acc_err('只有會計管理員可以修改科目設定', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $rows = json_decode((string)($_POST['rows'] ?? '[]'), true);
    $del  = json_decode((string)($_POST['del'] ?? '[]'), true);
    if (!is_array($rows) || !is_array($del)) acc_err('資料格式錯誤');
    foreach ($rows as &$rw) foreach (['name', 'note'] as $f) if (isset($rw[$f])) $rw[$f] = acc_u8((string)$rw[$f]);
    unset($rw);
    $r = acc_vch_categories_save($db, $rows, $del);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

case 'vch_prefix_rules_save': {
    require_once $document_root . '/EGsystem/src/common/acc_voucher_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canAdmin']) acc_err('只有會計管理員可以修改科目設定', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $in = json_decode((string)($_POST['rules'] ?? '[]'), true);
    if (!is_array($in)) acc_err('資料格式錯誤');
    foreach ($in as &$x) { if (isset($x['prefix'])) $x['prefix'] = acc_u8((string)$x['prefix']); foreach ((array)($x['accounts'] ?? []) as $i => $ac) if (isset($ac['name'])) $x['accounts'][$i]['name'] = acc_u8((string)$ac['name']); }
    unset($x);
    $r = acc_vch_prefix_rules_save($db, $in, (string)$uid, (string)($_SESSION['userName'] ?? ''));
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

case 'vch_proc_bind_save': {
    require_once $document_root . '/EGsystem/src/common/acc_voucher_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canAdmin']) acc_err('只有會計管理員可以修改科目設定', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $in = json_decode((string)($_POST['rows'] ?? '[]'), true);
    if (!is_array($in)) acc_err('資料格式錯誤');
    $r = acc_vch_proc_bind_save($db, $in, (string)$uid, (string)($_SESSION['userName'] ?? ''));
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

case 'vch_acct_cfg_save': {
    require_once $document_root . '/EGsystem/src/common/acc_voucher_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canAdmin']) acc_err('只有會計管理員可以修改科目設定', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $in = json_decode((string)($_POST['cfg'] ?? '{}'), true);
    if (!is_array($in)) acc_err('資料格式錯誤');
    foreach ($in as &$x) if (isset($x['name'])) $x['name'] = acc_u8((string)$x['name']);
    unset($x);
    $r = acc_vch_acct_cfg_save($db, $in, (string)$uid, (string)($_SESSION['userName'] ?? ''));
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

case 'vch_sign': {
    require_once $document_root . '/EGsystem/src/common/acc_voucher_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $mode = ($_POST['mode'] ?? 'sign') === 'clear' ? 'clear' : 'sign';
    if ($mode === 'clear' && !$perms['canAdmin']) acc_err('只有會計管理員可以取消簽章', 403);
    $r = acc_voucher_sign($db, (int)($_POST['voucher_id'] ?? 0), (string)($_POST['slot'] ?? ''), $mode, (string)($_SESSION['userName'] ?? $uid));
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* 傳票覆核／取消覆核（請款傳票 voucher、收款·入帳傳票 rcpt、付款傳票 pay）：只有覆核人員 */
case 'vch_review': {
    require_once $document_root . '/EGsystem/src/common/acc_vch_review_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (empty($perms['canReview'])) acc_err('只有覆核人員可以覆核傳票', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $kind = (string)($_POST['kind'] ?? 'voucher');
    if ($kind === 'voucher') require_once $document_root . '/EGsystem/src/common/acc_voucher_lib.php';
    elseif ($kind === 'rcpt') { require_once $document_root . '/EGsystem/src/common/acc_receipt_multi_lib.php'; acc_rm_ensure($db); }
    elseif ($kind === 'pay')  { require_once $document_root . '/EGsystem/src/common/acc_payment_voucher_lib.php'; acc_pv_ensure($db); }
    $r = acc_vr_set($db, $kind, (int)($_POST['id'] ?? 0), ($_POST['mode'] ?? 'on') !== 'off', (string)($_SESSION['userName'] ?? $uid));
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

case 'vch_delete': {
    require_once $document_root . '/EGsystem/src/common/acc_voucher_lib.php';
    require_once $document_root . '/EGsystem/src/common/acc_vch_review_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('沒有刪除傳票的權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $r = acc_voucher_delete($db, (int)($_POST['voucher_id'] ?? 0));
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* ══ 收款與沖帳 ═══════════════════════════════════════════════════════ */

case 'rcpt_list': {
    require_once $document_root . '/EGsystem/src/common/acc_receipt_ext_lib.php';
    acc_rcpt_ext_ensure($db);
    $s = $_POST ?: $_GET;
    $rl = (acc_receipt_list($db, [
        'date_from'     => trim((string)($s['date_from'] ?? '')),
        'date_to'       => trim((string)($s['date_to'] ?? '')),
        'kw'            => acc_u8(trim((string)($s['kw'] ?? ''))),
        'only_unalloc'  => !empty($s['only_unalloc']),
        'page'          => max(1, (int)($s['page'] ?? 1)),
        'per_page'      => (int)($s['per_page'] ?? 20),
    ]));
    require_once $document_root . '/EGsystem/src/common/acc_receipt_multi_lib.php';
    acc_rm_attach($db, $rl['rows']);
    acc_rcpt_disp_names($db, $rl['rows']);
    acc_out($rl);
}

case 'rcpt_due_list': {
    require_once $document_root . '/EGsystem/src/common/acc_receipt_ext_lib.php';
    $s = $_POST ?: $_GET;
    $rows = acc_rcpt_due_list($db, ['kw' => acc_u8(trim((string)($s['kw'] ?? ''))), 'only_overdue' => (string)($s['only_overdue'] ?? '')]);
    acc_rcpt_disp_names($db, $rows);
    $sum = ['count' => count($rows), 'open' => 0.0, 'overdue' => 0.0, 'overdue_cnt' => 0];
    foreach ($rows as $x) { $sum['open'] += $x['open']; if ($x['overdue_days'] > 0) { $sum['overdue'] += $x['open']; $sum['overdue_cnt']++; } }
    acc_out(['rows' => $rows, 'summary' => $sum]);
}

case 'rcpt_opts': {
    require_once $document_root . '/EGsystem/src/common/acc_receipt_ext_lib.php';
    $s = $_POST ?: $_GET;
    $out = ['methods' => acc_rcpt_methods($db)];
    $cn = acc_u8(trim((string)($s['customer'] ?? '')));
    if ($cn !== '') { $t = acc_rcpt_cust_terms($db, $cn); $t['terms_text'] = acc_rcpt_terms_text($t); $out['terms'] = $t; }
    acc_out($out);
}

case 'rcpt_save': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $d = json_decode($_POST['data'] ?? '{}', true);
    if (!is_array($d)) acc_err('資料格式錯誤');
    foreach (['customer_name', 'bank', 'note', 'method'] as $k)
        if (isset($d[$k])) $d[$k] = acc_u8((string)$d[$k]);
    // 混合收款（多筆收款明細）：走 acc_receipt_multi_lib
    if (isset($d['lines']) && is_array($d['lines'])) {
        require_once $document_root . '/EGsystem/src/common/acc_receipt_multi_lib.php';
        foreach ($d['lines'] as &$ln) foreach (['method', 'check_no', 'check_bank', 'check_acct'] as $k) if (isset($ln[$k])) $ln[$k] = acc_u8((string)$ln[$k]);
        unset($ln);
        $r = acc_rm_receipt_save($db, $d, (string)$uid);
        if (!$r['success']) acc_err($r['message']);
        require_once $document_root . '/EGsystem/src/common/acc_vch_review_lib.php';
        if ((int)($d['receipt_id'] ?? 0) > 0 && !acc_vr_edit_lock($db, 'rcpt', (int)$d['receipt_id'])) acc_vr_mark_stale($db, 'rcpt', (int)$d['receipt_id']);
        acc_out($r);
    }
    // 新版收款延伸欄位（入帳類型必填資料、扣%／匯費）：先檢核再存；DDL 在交易外先跑
    require_once $document_root . '/EGsystem/src/common/acc_receipt_ext_lib.php';
    acc_rcpt_ext_ensure($db);
    // 舊收款單（延伸欄位建立前）修改時維持舊規則，不要求補匯入帳號／票號，也不改變沖帳上限
    $legacy = false;
    if ((int)($d['receipt_id'] ?? 0) > 0) {
        $q = $db->prepare("SELECT settle_extra FROM acc_receipt WHERE receipt_id=?");
        $q->execute([(int)$d['receipt_id']]);
        $legacy = ((int)$q->fetchColumn() === 0);
    }
    $chk = $legacy ? ['ok' => true, 'ext' => null, 'warn' => []] : acc_rcpt_ext_check($db, $d);
    if (!$chk['ok']) acc_err($chk['message']);
    require_once $document_root . '/EGsystem/src/common/acc_vch_review_lib.php';
    if ((int)($d['receipt_id'] ?? 0) > 0 && ($lk = acc_vr_edit_lock($db, 'rcpt', (int)$d['receipt_id']))) acc_err($lk);
    $r = acc_receipt_save($db, $d, (string)$uid);
    if (!$r['success']) acc_err($r['message']);
    if ((int)($d['receipt_id'] ?? 0) > 0) acc_vr_mark_stale($db, 'rcpt', (int)$d['receipt_id']);
    if ($chk['ext']) acc_rcpt_ext_save($db, (int)$r['receipt_id'], $chk['ext']);
    if ($chk['warn']) $r['message'] .= '（' . implode('；', $chk['warn']) . '）';
    acc_out($r);
}

case 'rcpt_delete': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canAdmin']) acc_err('僅會計管理員可刪除收款單', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    require_once $document_root . '/EGsystem/src/common/acc_receipt_multi_lib.php';
    if ($lk = acc_rm_voucher_lock($db, (int)($_POST['receipt_id'] ?? 0))) acc_err($lk);
    $r = acc_receipt_delete($db, (int)($_POST['receipt_id'] ?? 0), (string)$uid);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* 某收款單的沖帳明細 + 該客戶目前可沖的發票 */
case 'rcpt_alloc_options': {
    require_once $document_root . '/EGsystem/src/common/acc_receipt_ext_lib.php';
    $s   = $_POST ?: $_GET;
    $rid = (int)($s['receipt_id'] ?? 0);
    if ($rid <= 0) {   // 新收款（尚未存檔）：只回該客戶可沖發票，供選擇對應發票
        $cn = acc_u8(trim((string)($s['customer'] ?? '')));
        if ($cn === '') acc_err('缺少收款單');
        acc_out(['receipt' => null, 'allocs' => [], 'picks' => [], 'invoices' => acc_open_invoices($db, $cn, 0)]);
    }
    $st = $db->prepare("SELECT * FROM acc_receipt WHERE receipt_id=? LIMIT 1");
    $st->execute([$rid]);
    $rc = $st->fetch(PDO::FETCH_ASSOC);
    if (!$rc) acc_err('找不到收款單');
    $rcw = [$rc]; acc_rcpt_disp_names($db, $rcw); $rc = $rcw[0];
    acc_out(['receipt'  => $rc,
             'allocs'   => acc_receipt_allocs($db, $rid),
             'picks'    => acc_rcpt_pick_get($db, $rid),
             'invoices' => acc_open_invoices($db, (string)($rc['customer_raw'] ?? $rc['customer_name']), $rid)]);
}

/* 登錄收款時勾選的發票，綁定到收款單 */
case 'rcpt_pick_save': {
    require_once $document_root . '/EGsystem/src/common/acc_receipt_ext_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $ids = json_decode($_POST['ids'] ?? '[]', true);
    $rid = (int)($_POST['receipt_id'] ?? 0);
    $q = $db->prepare("SELECT customer_name FROM acc_receipt WHERE receipt_id=?"); $q->execute([$rid]);
    $cn = $q->fetchColumn(); if ($cn === false) acc_err('找不到收款單');
    require_once $document_root . '/EGsystem/src/common/acc_receipt_multi_lib.php';
    if ($lk = acc_vr_edit_lock($db, 'rcpt', $rid)) acc_err($lk);
    $ok = [];
    foreach (acc_open_invoices($db, (string)$cn, $rid) as $v) $ok[(int)$v['invoice_id']] = 1;
    $ids = array_values(array_filter(is_array($ids) ? $ids : [], fn($i) => isset($ok[(int)$i])));
    acc_rcpt_pick_set($db, $rid, $ids);
    acc_out(['saved' => true]);
}

case 'rcpt_alloc_save': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $allocs = json_decode($_POST['allocs'] ?? '[]', true);
    require_once $document_root . '/EGsystem/src/common/acc_receipt_multi_lib.php';
    require_once $document_root . '/EGsystem/src/common/acc_vch_review_lib.php';
    if ($lk = acc_vr_edit_lock($db, 'rcpt', (int)($_POST['receipt_id'] ?? 0))) acc_err($lk);
    $r = acc_alloc_save($db, (int)($_POST['receipt_id'] ?? 0), is_array($allocs) ? $allocs : [], (string)$uid);
    if (!$r['success']) acc_err($r['message']);
    acc_vr_mark_stale($db, 'rcpt', (int)($_POST['receipt_id'] ?? 0));
    acc_out($r);
}

/* 本公司入帳帳戶（讀：所有人；改：會計管理員） */
case 'rcpt_accts': {
    require_once $document_root . '/EGsystem/src/common/acc_receipt_multi_lib.php';
    acc_out(['accts' => acc_rm_accts($db, !empty($_GET['all']) || !empty($_POST['all'])), 'can_admin' => (bool)$perms['canAdmin']]);
}
case 'rcpt_acct_save': {
    require_once $document_root . '/EGsystem/src/common/acc_receipt_multi_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canAdmin']) acc_err('只有會計管理員可以設定入帳帳戶', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $d = json_decode($_POST['data'] ?? '{}', true); if (!is_array($d)) acc_err('資料格式錯誤');
    foreach (['code', 'name', 'bank', 'account_no', 'note', 'gl_code'] as $k) if (isset($d[$k])) $d[$k] = acc_u8((string)$d[$k]);
    $r = acc_rm_acct_save($db, $d); if (!$r['success']) acc_err($r['message']);
    acc_out($r + ['accts' => acc_rm_accts($db, true)]);
}
case 'rcpt_acct_del': {
    require_once $document_root . '/EGsystem/src/common/acc_receipt_multi_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canAdmin']) acc_err('只有會計管理員可以設定入帳帳戶', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $r = acc_rm_acct_delete($db, (int)($_POST['acct_id'] ?? 0)); if (!$r['success']) acc_err($r['message']);
    acc_out($r + ['accts' => acc_rm_accts($db, true)]);
}
/* 某收款單的明細＋傳票 */
case 'rcpt_detail': {
    require_once $document_root . '/EGsystem/src/common/acc_receipt_multi_lib.php';
    $s = $_POST ?: $_GET; $rid = (int)($s['receipt_id'] ?? 0);
    acc_out(['lines' => acc_rm_lines_of($db, $rid), 'vouchers' => acc_rm_vouchers($db, $rid), 'accts' => acc_rm_accts($db)]);
}
/* 支票兌現入帳確認／取消（會計登錄） */
case 'rcpt_deposit': {
    require_once $document_root . '/EGsystem/src/common/acc_receipt_multi_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $cancel = !empty($_POST['cancel']);
    $r = acc_rm_deposit_set($db, (int)($_POST['line_id'] ?? 0), $cancel ? null : trim((string)($_POST['date'] ?? '')), (int)($_POST['acct_id'] ?? 0), (string)$uid);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}
/* 收款傳票／支票入帳傳票：預覽、建立、作廢 */
case 'rcpt_vch_preview': {
    require_once $document_root . '/EGsystem/src/common/acc_receipt_multi_lib.php';
    $s = $_POST ?: $_GET;
    $r = (($s['kind'] ?? '') === 'DEPOSIT') ? acc_rm_deposit_build($db, (int)($s['line_id'] ?? 0)) : acc_rm_voucher_build($db, (int)($s['receipt_id'] ?? 0));
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}
case 'rcpt_vch_save': {
    require_once $document_root . '/EGsystem/src/common/acc_receipt_multi_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $r = acc_rm_voucher_save($db, (string)($_POST['kind'] ?? ''), (int)($_POST['receipt_id'] ?? 0), (int)($_POST['line_id'] ?? 0),
        acc_u8((string)($_POST['voucher_no'] ?? '')), trim((string)($_POST['voucher_date'] ?? '')), (string)($_SESSION['userName'] ?? $uid));
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}
case 'rcpt_vch_void': {
    require_once $document_root . '/EGsystem/src/common/acc_receipt_multi_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    acc_out(acc_rm_voucher_void($db, (int)($_POST['rv_id'] ?? 0)));
}
/* 多張收款單（可不同客戶）合併成一張傳票：預覽／建立 */
case 'rcpt_vch_batch_preview': {
    require_once $document_root . '/EGsystem/src/common/acc_receipt_multi_lib.php';
    $ids = json_decode((string)($_POST['ids'] ?? '[]'), true);
    $r = acc_rm_batch_build($db, is_array($ids) ? $ids : []);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}
case 'rcpt_vch_batch_save': {
    require_once $document_root . '/EGsystem/src/common/acc_receipt_multi_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $ids = json_decode((string)($_POST['ids'] ?? '[]'), true);
    $r = acc_rm_batch_save($db, is_array($ids) ? $ids : [], acc_u8((string)($_POST['voucher_no'] ?? '')), trim((string)($_POST['voucher_date'] ?? '')),
        (string)($_SESSION['userName'] ?? $uid));
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}
/* 付款傳票（應付側）：預覽、合併建立、作廢、某付款單的傳票 */
case 'pay_vch_batch_preview': {
    require_once $document_root . '/EGsystem/src/common/acc_payment_voucher_lib.php';
    $ids = json_decode((string)($_POST['ids'] ?? '[]'), true);
    $r = acc_pv_batch_build($db, is_array($ids) ? $ids : []);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}
case 'pay_vch_batch_save': {
    require_once $document_root . '/EGsystem/src/common/acc_payment_voucher_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $ids = json_decode((string)($_POST['ids'] ?? '[]'), true);
    $r = acc_pv_batch_save($db, is_array($ids) ? $ids : [], acc_u8((string)($_POST['voucher_no'] ?? '')), trim((string)($_POST['voucher_date'] ?? '')),
        (string)($_SESSION['userName'] ?? $uid));
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}
case 'pay_vch_void': {
    require_once $document_root . '/EGsystem/src/common/acc_payment_voucher_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    acc_out(acc_pv_void($db, (int)($_POST['pv_id'] ?? 0)));
}
case 'pay_vch_of': {
    require_once $document_root . '/EGsystem/src/common/acc_payment_voucher_lib.php';
    $s = $_POST ?: $_GET;
    acc_out(['vouchers' => acc_pv_of($db, (int)($s['payment_id'] ?? 0))]);
}

/* 銀行代號（7 碼文字）：查詢名稱（所有人，供收款支票開票銀行即時顯示）、清單、維護與匯入（會計管理員） */
case 'bank_lookup': {
    require_once $document_root . '/EGsystem/src/common/acc_bank_lib.php';
    $s = $_POST ?: $_GET;
    $c = trim((string)($s['code'] ?? ''));
    if (!preg_match('/^\d{7}$/', $c)) acc_out(['found' => false, 'valid' => false]);
    $b = acc_bank_lookup($db, $c);
    acc_out(['found' => (bool)$b, 'valid' => true, 'bank' => $b]);
}
case 'bank_list': {
    require_once $document_root . '/EGsystem/src/common/acc_bank_lib.php';
    $s = $_POST ?: $_GET; $s['kw'] = acc_u8(trim((string)($s['kw'] ?? ''))); $s['category'] = acc_u8(trim((string)($s['category'] ?? '')));
    acc_out(acc_bank_list($db, $s) + ['can_admin' => (bool)$perms['canAdmin']]);
}
case 'bank_save': {
    require_once $document_root . '/EGsystem/src/common/acc_bank_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canAdmin']) acc_err('只有會計管理員可以維護銀行代號', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $d = json_decode($_POST['data'] ?? '{}', true); if (!is_array($d)) acc_err('資料格式錯誤');
    foreach (['code', 'category', 'name', 'phone', 'address', 'note'] as $k) if (isset($d[$k])) $d[$k] = acc_u8((string)$d[$k]);
    $r = acc_bank_save($db, $d); if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}
case 'bank_del': {
    require_once $document_root . '/EGsystem/src/common/acc_bank_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canAdmin']) acc_err('只有會計管理員可以維護銀行代號', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    acc_out(acc_bank_delete($db, (string)($_POST['code'] ?? '')));
}
case 'bank_import': {
    require_once $document_root . '/EGsystem/src/common/acc_bank_lib.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canAdmin']) acc_err('只有會計管理員可以匯入銀行代號', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $f = $_FILES['file'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) acc_err('請選擇 xlsx 檔案');
    if (strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION)) !== 'xlsx') acc_err('只接受 .xlsx 檔');
    $r = acc_bank_import($db, $f['tmp_name']); if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* 客戶下拉（有已開立發票或有收款紀錄的） */
case 'rcpt_customers': {
    $rows = $db->query("SELECT customer_name, MAX(customer_id) AS customer_id, COUNT(*) AS cnt
                        FROM (
                          SELECT customer_name, customer_id FROM acc_invoice WHERE status='issued'
                          UNION ALL
                          SELECT customer_name, customer_id FROM acc_receipt
                        ) t
                        GROUP BY customer_name ORDER BY customer_name")->fetchAll(PDO::FETCH_ASSOC);
    acc_out(['customers' => $rows]);
}

/* 收款單匯出 */
case 'rcpt_export': {
    $s = $_GET ?: $_POST;
    $r = acc_receipt_list($db, [
        'date_from' => trim((string)($s['date_from'] ?? '')),
        'date_to'   => trim((string)($s['date_to'] ?? '')),
        'kw'        => acc_u8(trim((string)($s['kw'] ?? ''))),
        'only_unalloc' => !empty($s['only_unalloc']),
        'per_page'  => 0,
    ]);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="收款明細_' . date('Ymd_Hi') . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['收款單號', '入帳日', '客戶', '方式', '收款金額', '手續費', '已沖帳',
                 '未分配', '沖帳張數', '銀行', '支票號碼', '票期', '備註']);
    foreach ($r['rows'] as $x) {
        fputcsv($o, [$x['receipt_no'], $x['receipt_date'], $x['customer_name'], $x['method'],
                     round($x['amount']), round($x['fee']), round($x['allocated']),
                     round($x['unallocated']), $x['alloc_cnt'], $x['bank'],
                     $x['check_no'], $x['check_due'], $x['note']]);
    }
    $s2 = $r['summary'];
    fputcsv($o, []);
    fputcsv($o, ['合計', '', '', '', round($s2['amount']), round($s2['fee']),
                 round($s2['allocated']), round($s2['unallocated']), '', '', '', '', '']);
    fclose($o);
    exit;
}

/* ══ 應付對帳（廠商加工費）═══════════════════════════════════════════ */

case 'ap_summary': {
    $s = $_POST ?: $_GET;
    acc_out(acc_ap_summary($db, [
        'ym_from'  => trim((string)($s['ym_from'] ?? '')),
        'ym_to'    => trim((string)($s['ym_to'] ?? '')),
        'src'      => trim((string)($s['src'] ?? 'all')),
        'kw'       => acc_u8(trim((string)($s['kw'] ?? ''))),
        'only_gap' => !empty($s['only_gap']),
        'sort'     => trim((string)($s['sort'] ?? 'total_amount')),
        'dir'      => (($s['dir'] ?? 'desc') === 'asc') ? 'asc' : 'desc',
        'page'     => max(1, (int)($s['page'] ?? 1)),
        'per_page' => (int)($s['per_page'] ?? 20),
    ]));
}

case 'ap_detail': {
    $s  = $_POST ?: $_GET;
    $mk = acc_u8(trim((string)($s['maker_id_no'] ?? '')));
    $ym = trim((string)($s['invoice_ym'] ?? ''));
    if ($mk === '' || !preg_match('/^\d{4}-\d{2}$/', $ym)) acc_err('缺少廠商或發票年月');
    acc_out(acc_ap_detail($db, $mk, $ym, trim((string)($s['src'] ?? 'all'))));
}

case 'ap_export': {
    $s = $_GET ?: $_POST;
    $r = acc_ap_summary($db, [
        'ym_from'  => trim((string)($s['ym_from'] ?? '')),
        'ym_to'    => trim((string)($s['ym_to'] ?? '')),
        'src'      => trim((string)($s['src'] ?? 'all')),
        'kw'       => acc_u8(trim((string)($s['kw'] ?? ''))),
        'only_gap' => !empty($s['only_gap']),
        'per_page' => 0,
    ]);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="應付對帳彙總_' . $r['ym_from'] . '_' . $r['ym_to'] . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    $srcLbl = ['TLOG' => '加工費', 'PURC' => '採購', 'MIX' => '加工費＋採購'];
    fputcsv($o, ['發票年月', '廠商編號', '廠商簡稱', '廠商全稱', '統一編號', '付款方式', '月結天數',
                 '來源', '筆數', '加工數量', '未稅金額', '其中加工費', '其中採購', '稅額', '應付含稅',
                 '缺發票日期筆數', '日期範圍']);
    foreach ($r['rows'] as $x) {
        fputcsv($o, [$x['invoice_ym'], $x['maker_id_no'], $x['maker_name'], $x['maker_full'],
                     ($x['tax_id'] ? "\t" . $x['tax_id'] : ''), $x['payment_method'], $x['net_days'],
                     $srcLbl[$x['src']] ?? $x['src'],
                     $x['cnt'], $x['qty'], round($x['amount']),
                     round($x['amt_tlog']), round($x['amt_purc']), round($x['tax_amount']),
                     round($x['total_amount']), $x['no_inv_date'], $x['date_range']]);
    }
    $s2 = $r['summary'];
    fputcsv($o, []);
    fputcsv($o, ['合計', '', '', '', '', '', '', '', $s2['cnt'], '', round($s2['amount']),
                 round($s2['amt_tlog']), round($s2['amt_purc']),
                 round($s2['tax_amount']), round($s2['total_amount']), $s2['no_inv_date'], '']);
    fclose($o);
    exit;
}

case 'ap_detail_export': {
    $s  = $_GET ?: $_POST;
    $mk = acc_u8(trim((string)($s['maker_id_no'] ?? '')));
    $ym = trim((string)($s['invoice_ym'] ?? ''));
    if ($mk === '' || !preg_match('/^\d{4}-\d{2}$/', $ym)) acc_err('缺少廠商或發票年月');
    $d = acc_ap_detail($db, $mk, $ym, trim((string)($s['src'] ?? 'all')));

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="應付對帳單_' . $d['head']['maker_name'] . '_' . $ym . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['應付對帳單', $d['head']['maker_full'] ?: $d['head']['maker_name'], $ym . ' 發票年月']);
    fputcsv($o, ['統一編號', $d['head']['tax_id'] ? "\t" . $d['head']['tax_id'] : '（未建）',
                 '付款方式', $d['head']['payment_method'], '月結天數', $d['head']['net_days']]);
    fputcsv($o, []);
    fputcsv($o, ['來源', '日期', '單號', '製令', '料號', '製程／品名', '數量', '損耗',
                 '單價', '未稅金額', '稅額', '發票日期', '訂單號', '備註']);
    foreach ($d['items'] as $i) {
        fputcsv($o, [($i['src'] ?? 'TLOG') === 'PURC' ? '採購' : '加工費',
                     $i['d'], $i['doc_no'] ?? $i['transfer_no'], $i['bom'], $i['product_id'], $i['process_name'],
                     $i['transfer_qty'], $i['loss_qty'],
                     rtrim(rtrim(number_format((float)$i['unit_price'], 4, '.', ''), '0'), '.'),
                     round($i['process_amount']), round($i['tax_amount']),
                     $i['inv_date'], $i['order_no'], $i['note']]);
    }
    fputcsv($o, []);
    fputcsv($o, ['', '', '', '', '', '', '', '加工費(未稅)', round($d['amount'])]);
    fputcsv($o, ['', '', '', '', '', '', '', '稅額', round($d['tax_amount'])]);
    fputcsv($o, ['', '', '', '', '', '', '', '應付含稅', round($d['total_amount'])]);
    fclose($o);
    exit;
}

/* ══ 應付：材料／其他採購（purchase_request）═══════════════════════════
   現金／零用金採購不經會計，預設不列入應付；判定規則與覆寫見 acc_lib 的
   acc_purc_settle_mode()。以下幾支都是「採購應付」與「付款沖帳」用的。 */

/* 採購應付清單（月結）；帶 mode=cash 時改列被排除的現金單，讓會計看得到並可改判 */
case 'purc_list': {
    $s    = $_POST ?: $_GET;
    $mode = strtolower(trim((string)($s['mode'] ?? 'credit')));
    $f = [
        'vendor_id' => acc_u8(trim((string)($s['vendor_id'] ?? ''))),
        'ym_from'   => trim((string)($s['ym_from'] ?? '')),
        'ym_to'     => trim((string)($s['ym_to'] ?? '')),
        'only_open' => !empty($s['only_open']),
    ];
    $rows = ($mode === 'cash') ? acc_purc_cash_rows($db, $f) : acc_purc_rows($db, $f);

    $kw = acc_u8(trim((string)($s['kw'] ?? '')));
    if ($kw !== '') {
        $rows = array_values(array_filter($rows, fn($r) =>
            mb_stripos((string)$r['req_no'], $kw) !== false
            || mb_stripos((string)$r['title'], $kw) !== false
            || mb_stripos((string)$r['vendor_name'], $kw) !== false
            || mb_stripos((string)$r['invoice_no'], $kw) !== false
            || mb_stripos((string)$r['requester_name'], $kw) !== false));
    }

    $sum = ['count' => count($rows), 'grand_total' => 0.0, 'subtotal' => 0.0,
            'tax_amount' => 0.0, 'paid' => 0.0, 'open' => 0.0];
    foreach ($rows as $r) {
        $sum['grand_total'] += $r['grand_total'];
        $sum['subtotal']    += $r['subtotal'];
        $sum['tax_amount']  += $r['tax_amount'];
        $sum['paid']        += $r['paid_amt'];
        $sum['open']        += max(0, $r['open_amt']);
    }

    $total   = count($rows);
    $perPage = (int)($s['per_page'] ?? 20);
    $page    = max(1, (int)($s['page'] ?? 1));
    if ($perPage > 0) {
        if (!in_array($perPage, [5, 10, 20, 50], true)) $perPage = 20;
        $rows = array_slice($rows, ($page - 1) * $perPage, $perPage);
    }
    acc_out(['rows' => $rows, 'total' => $total, 'page' => $page,
             'per_page' => $perPage, 'summary' => $sum, 'mode' => $mode]);
}

/* 會計改判某張採購單是月結還是現金（現金＝不進應付） */
case 'purc_set_mode': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $r = acc_purc_set_mode($db, (int)($_POST['req_id'] ?? 0),
                           (string)($_POST['settle_mode'] ?? ''),
                           acc_u8((string)($_POST['reason'] ?? '')), $u);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* ══ 付款與沖帳（應付側，與收款沖帳對稱）═════════════════════════════ */

case 'payment_list': {
    $s = $_POST ?: $_GET;
    require_once $document_root . '/EGsystem/src/common/acc_payment_voucher_lib.php';
    $pl = acc_payment_list($db, [
        'date_from'    => trim((string)($s['date_from'] ?? '')),
        'date_to'      => trim((string)($s['date_to'] ?? '')),
        'kw'           => acc_u8(trim((string)($s['kw'] ?? ''))),
        'only_unalloc' => !empty($s['only_unalloc']),
        'page'         => max(1, (int)($s['page'] ?? 1)),
        'per_page'     => (int)($s['per_page'] ?? 20),
    ]);
    acc_pv_attach($db, $pl['rows']);
    acc_out($pl);
}

/* 全部廠商未付款的應付（發票金額＋傳票金額），可勾選同廠商登錄付款 */
case 'ap_unpaid': {
    require_once $document_root . '/EGsystem/src/common/acc_payment_voucher_lib.php';
    $s = $_POST ?: $_GET;
    acc_out(['rows' => acc_ap_unpaid_overview($db, acc_u8(trim((string)($s['vendor_id'] ?? ''))), (string)($s['lock'] ?? ''))]);
}

/* 某廠商還沒付完的採購單（挑要沖哪幾張用） */
case 'open_purchases': {
    $s   = $_POST ?: $_GET;
    $vid = acc_u8(trim((string)($s['vendor_id'] ?? '')));
    if ($vid === '') acc_err('請指定廠商');
    acc_out(['rows' => acc_open_purchases($db, $vid, (int)($s['payment_id'] ?? 0) ?: null)]);
}

case 'payment_allocs': {
    $s = $_POST ?: $_GET;
    acc_out(['rows' => acc_payment_allocs($db, (int)($s['payment_id'] ?? 0))]);
}

/* 有未付月結採購單的廠商（開付款單時的下拉來源） */
case 'ap_vendors': {
    $g = [];
    foreach (acc_purc_rows($db, ['only_open' => true]) as $r) {
        $k = (string)$r['vendor_id'];
        if (!isset($g[$k])) $g[$k] = ['vendor_id' => $r['vendor_id'], 'vendor_name' => $r['vendor_name'],
                                      'cnt' => 0, 'open' => 0.0];
        $g[$k]['cnt']++;
        $g[$k]['open'] += $r['open_amt'];
    }
    usort($g, fn($a, $b) => $b['open'] <=> $a['open']);
    acc_out(['vendors' => array_values($g)]);
}

/* 沖帳畫面一次要的三包資料：付款單本身、該廠商未付完的採購單、本單目前的沖帳明細 */
case 'payment_alloc_options': {
    $s   = $_POST ?: $_GET;
    $pid = (int)($s['payment_id'] ?? 0);
    if ($pid <= 0) acc_err('缺少付款單');
    $st = $db->prepare("SELECT * FROM acc_payment WHERE payment_id=? LIMIT 1");
    $st->execute([$pid]);
    $pay = $st->fetch(PDO::FETCH_ASSOC);
    if (!$pay) acc_err('找不到付款單');
    $pay['amount'] = (float)$pay['amount'];
    $pay['fee']    = (float)$pay['fee'];

    $purc = array_map(function ($r) { $r['src'] = 'PURC'; return $r; },
                      acc_open_purchases($db, (string)$pay['vendor_id'], $pid));
    acc_out(['payment'   => $pay,
             'purchases' => array_merge(acc_open_tlog($db, trim((string)$pay['vendor_id']), $pid), $purc),
             'allocs'    => acc_payment_allocs($db, $pid)]);
}

case 'payment_save': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限（付款屬會計作業）', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    require_once $document_root . '/EGsystem/src/common/acc_payment_voucher_lib.php';
    require_once $document_root . '/EGsystem/src/common/acc_vch_review_lib.php';
    if ($lk = acc_vr_edit_lock($db, 'pay', (int)($_POST['payment_id'] ?? 0))) acc_err($lk);
    $d = [];
    foreach (['payment_id', 'vendor_id', 'vendor_name', 'pay_date', 'method', 'amount',
              'fee', 'bank', 'check_no', 'check_due', 'note'] as $k) {
        $d[$k] = acc_u8((string)($_POST[$k] ?? ''));
    }
    $r = acc_payment_save($db, $d, (string)$uid);
    if (!$r['success']) acc_err($r['message']);
    if ((int)($d['payment_id'] ?? 0) > 0) acc_vr_mark_stale($db, 'pay', (int)$d['payment_id']);
    acc_out($r);
}

case 'payment_alloc_save': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限（付款屬會計作業）', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $allocs = json_decode($_POST['allocs'] ?? '[]', true);
    if (!is_array($allocs)) acc_err('資料格式錯誤');
    require_once $document_root . '/EGsystem/src/common/acc_payment_voucher_lib.php';
    require_once $document_root . '/EGsystem/src/common/acc_vch_review_lib.php';
    if ($lk = acc_vr_edit_lock($db, 'pay', (int)($_POST['payment_id'] ?? 0))) acc_err($lk);
    $r = acc_payment_alloc_save($db, (int)($_POST['payment_id'] ?? 0), $allocs, (string)$uid);
    if (!$r['success']) acc_err($r['message']);
    acc_vr_mark_stale($db, 'pay', (int)($_POST['payment_id'] ?? 0));
    acc_out($r);
}

case 'payment_delete': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canAdmin']) acc_err('僅會計管理員可刪除付款單', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    require_once $document_root . '/EGsystem/src/common/acc_payment_voucher_lib.php';
    if ($lk = acc_pv_lock($db, (int)($_POST['payment_id'] ?? 0))) acc_err($lk);
    $r = acc_payment_delete($db, (int)($_POST['payment_id'] ?? 0), (string)$uid);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

case 'payment_export': {
    $s = $_GET ?: $_POST;
    $r = acc_payment_list($db, [
        'date_from'    => trim((string)($s['date_from'] ?? '')),
        'date_to'      => trim((string)($s['date_to'] ?? '')),
        'kw'           => acc_u8(trim((string)($s['kw'] ?? ''))),
        'only_unalloc' => !empty($s['only_unalloc']),
        'per_page'     => 0,
    ]);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="付款單_' . date('Ymd_Hi') . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['付款單號', '出帳日', '廠商編號', '廠商', '付款方式', '付款金額', '匯費',
                 '已沖帳', '未分配', '沖帳張數', '銀行', '支票號碼', '票期', '備註', '建立時間']);
    foreach ($r['rows'] as $x) {
        fputcsv($o, [$x['payment_no'], $x['pay_date'], $x['vendor_id'], $x['vendor_name'], $x['method'],
                     round($x['amount']), round($x['fee']), round($x['allocated']),
                     round($x['unallocated']), $x['alloc_cnt'], $x['bank'], $x['check_no'],
                     $x['check_due'], $x['note'], $x['Created_At']]);
    }
    $s2 = $r['summary'];
    fputcsv($o, []);
    fputcsv($o, ['合計', '', '', '', '', round($s2['amount']), round($s2['fee']),
                 round($s2['allocated']), round($s2['unallocated'])]);
    fclose($o);
    exit;
}

/* 採購應付匯出（含結帳方式判定與已付／未付） */
case 'purc_export': {
    $s    = $_GET ?: $_POST;
    $mode = strtolower(trim((string)($s['mode'] ?? 'credit')));
    $f = [
        'vendor_id' => acc_u8(trim((string)($s['vendor_id'] ?? ''))),
        'ym_from'   => trim((string)($s['ym_from'] ?? '')),
        'ym_to'     => trim((string)($s['ym_to'] ?? '')),
        'only_open' => !empty($s['only_open']),
    ];
    $rows = ($mode === 'cash') ? acc_purc_cash_rows($db, $f) : acc_purc_rows($db, $f);

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="採購應付_' . ($mode === 'cash' ? '現金零用金_' : '')
           . date('Ymd_Hi') . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['採購單號', '標題', '用途', '申請人', '部門', '廠商編號', '廠商', '狀態',
                 '帳款月份', '發票號碼', '發票日期', '未稅', '稅額', '含稅總額',
                 '結帳方式', '判定依據', '已付', '未付', '付款筆數']);
    foreach ($rows as $x) {
        fputcsv($o, [$x['req_no'], $x['title'], $x['purpose_label'], $x['requester_name'], $x['dept_name'],
                     $x['vendor_id'], $x['vendor_name'], $x['status'], $x['billing_month'],
                     $x['invoice_no'], $x['invoice_date'],
                     round($x['subtotal']), round($x['tax_amount']), round($x['grand_total']),
                     $x['settle_mode'] === 'CASH' ? '現金／零用金' : '月結',
                     $x['mode_reason'], round($x['paid_amt']), round($x['open_amt']), $x['pay_cnt']]);
    }
    fclose($o);
    exit;
}

/* ══ 單據快搜（對紙本用）═════════════════════════════════════════════ */
case 'doc_lookup': {
    $s  = $_POST ?: $_GET;
    $kw = acc_u8(trim((string)($s['kw'] ?? '')));
    if ($kw === '') acc_err('請輸入要查的單號、金額、料號或客戶／廠商');
    acc_out(acc_doc_lookup($db, $kw, ['limit' => min(200, max(20, (int)($s['limit'] ?? 60)))]));
}

/* ══ 帳款月份調整 ═════════════════════════════════════════════════════ */
case 'billing_search': {
    $s = $_POST ?: $_GET;
    acc_out(acc_billing_search($db, [
        'side'          => trim((string)($s['side'] ?? 'ar')),
        'kw'            => acc_u8(trim((string)($s['kw'] ?? ''))),
        'date_from'     => trim((string)($s['date_from'] ?? '')),
        'date_to'       => trim((string)($s['date_to'] ?? '')),
        'billing_month' => trim((string)($s['billing_month'] ?? '')),
        'only_override' => !empty($s['only_override']),
    ]));
}

case 'billing_set': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $r = acc_set_billing_month($db, (string)($_POST['src_type'] ?? ''),
                               (int)($_POST['id'] ?? 0),
                               trim((string)($_POST['ym'] ?? '')), (string)$uid);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

case 'billing_set_bulk': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canEdit']) acc_err('無會計登錄權限', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $items = json_decode($_POST['items'] ?? '[]', true);
    if (!is_array($items) || !$items) acc_err('沒有選取單據');
    $r = acc_set_billing_month_bulk($db, $items, trim((string)($_POST['ym'] ?? '')), (string)$uid);
    acc_out($r);
}

/* 單據快搜結果匯出（對帳時可印出來對照紙本）*/
case 'doc_lookup_export': {
    $s  = $_GET ?: $_POST;
    $kw = acc_u8(trim((string)($s['kw'] ?? '')));
    if ($kw === '') acc_err('缺少關鍵字');
    $r = acc_doc_lookup($db, $kw, ['limit' => 200]);

    $label = ['ship' => '出貨單', 'return' => '退貨單', 'invoice' => '發票',
              'allowance' => '折讓單', 'receipt' => '收款單', 'process' => '加工移轉單'];
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="單據查詢_' . preg_replace('/[^\w\-]/u', '', $kw) . '_' . date('Ymd_Hi') . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['查詢關鍵字', $kw, '共 ' . $r['summary']['total'] . ' 筆']);
    fputcsv($o, []);
    fputcsv($o, ['單據類型', '單號', '日期', '對象', '對象別', '料號', '數量', '金額',
                 '帳款月份', '是否人工指定', '已開發票', '備註']);
    foreach ($r['groups'] as $g) {
        foreach ($g as $x) {
            fputcsv($o, [$label[$x['kind']] ?? $x['kind'], $x['no'], $x['date'] ?? '',
                         $x['party'] ?? '', $x['party_kind'] ?? '', $x['product_id'] ?? '',
                         $x['qty'] ?? '', round((float)($x['amount'] ?? 0)),
                         $x['billing_month'] ?? '', !empty($x['overridden']) ? '是' : '',
                         $x['invoiced'] ?? '', $x['note'] ?? '']);
        }
    }
    fclose($o);
    exit;
}

/* ══ 對帳：線上修改單據 / 對帳狀態 / 稽核紀錄 ═════════════════════════ */

/* 線上修改單據欄位（數量／單價／金額／備註），必填修改原因，寫入稽核 */
case 'doc_edit': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $srcType = (string)($_POST['src_type'] ?? '');
    acc_recon_guard($perms, $srcType);

    $fields = json_decode($_POST['fields'] ?? '{}', true);
    if (!is_array($fields) || !$fields) acc_err('沒有要修改的欄位');
    foreach ($fields as $k => $v) if (is_string($v)) $fields[$k] = acc_u8($v);

    $r = acc_edit_doc($db, $srcType, (int)($_POST['id'] ?? 0), $fields,
                      acc_u8((string)($_POST['reason'] ?? '')), $u);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* 對帳狀態（未對／已對完／有異常）＋對帳註記 */
case 'recon_set': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $srcType = (string)($_POST['src_type'] ?? '');
    acc_recon_guard($perms, $srcType);

    $r = acc_recon_set($db, $srcType, (int)($_POST['id'] ?? 0),
                       trim((string)($_POST['status'] ?? '')),
                       acc_u8((string)($_POST['note'] ?? '')), $u);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* 批次標對帳狀態 */
case 'recon_set_bulk': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $items  = json_decode($_POST['items'] ?? '[]', true);
    $status = trim((string)($_POST['status'] ?? ''));
    $note   = acc_u8((string)($_POST['note'] ?? ''));
    if (!is_array($items) || !$items) acc_err('沒有選取單據');

    $ok = 0; $fail = 0; $errors = [];
    foreach ($items as $it) {
        $st = (string)($it['src_type'] ?? '');
        // 逐筆檢查權限，避免夾帶另一側的單據繞過
        $isAp = in_array(strtoupper(trim($st)), ['TLOG', 'PURC'], true);
        if (($isAp && empty($perms['canReconAp'])) || (!$isAp && empty($perms['canReconAr']))) {
            $fail++; if (count($errors) < 10) $errors[] = ($it['no'] ?? '?') . '：無此側對帳權限';
            continue;
        }
        $r = acc_recon_set($db, $st, (int)($it['id'] ?? 0), $status, $note, $u);
        if ($r['success']) $ok++;
        else { $fail++; if (count($errors) < 10) $errors[] = ($it['no'] ?? '?') . '：' . $r['message']; }
    }
    acc_out(['applied' => $ok, 'failed' => $fail, 'errors' => $errors,
             'message' => "已標記 {$ok} 筆" . ($fail ? "，{$fail} 筆失敗" : '')]);
}

/* 對帳明細（含目前對帳狀態與可改欄位定義），供明細跳窗就地編輯 */
case 'recon_detail': {
    $s  = $_POST ?: $_GET;
    $side = (($s['side'] ?? 'ar') === 'ap') ? 'ap' : 'ar';

    if ($side === 'ar') {
        $cn = acc_u8(trim((string)($s['customer'] ?? '')));
        $bm = trim((string)($s['billing_month'] ?? ''));
        if ($cn === '' || !preg_match('/^\d{4}-\d{2}$/', $bm)) acc_err('缺少客戶或帳款月份');
        $d = acc_ar_detail($db, $cn, $bm);
        // 明細本身沒帶 src_id，用單據快搜的邏輯補不上，改為直接查一次對帳狀態
        $isIds = []; $irIds = [];
        foreach ($d['items'] as $it) {
            if (($it['src_type'] ?? '') === 'IS') $isIds[] = (int)($it['src_id'] ?? 0);
            else                                  $irIds[] = (int)($it['src_id'] ?? 0);
        }
        $d['recon'] = array_merge(acc_recon_map($db, 'IS', $isIds), acc_recon_map($db, 'IR', $irIds));
        $d['editable'] = ['IS' => acc_editable_fields('IS'), 'IR' => acc_editable_fields('IR')];
        $d['can_edit'] = (bool)$perms['canReconAr'];
        acc_out($d);
    } else {
        $mk = acc_u8(trim((string)($s['maker_id_no'] ?? '')));
        $ym = trim((string)($s['invoice_ym'] ?? ''));
        if ($mk === '' || !preg_match('/^\d{4}-\d{2}$/', $ym)) acc_err('缺少廠商或發票年月');
        $d = acc_ap_detail($db, $mk, $ym, trim((string)($s['src'] ?? 'all')));
        $tlogIds = []; $purcIds = [];
        foreach ($d['items'] as $it) {
            if (($it['src'] ?? 'TLOG') === 'PURC') $purcIds[] = (int)$it['src_id'];
            else                                   $tlogIds[] = (int)$it['src_id'];
        }
        $d['recon']    = array_merge(acc_recon_map($db, 'TLOG', $tlogIds),
                                     acc_recon_map($db, 'PURC', $purcIds));
        // 採購單金額不可從會計端線上改（總額由採購明細算出來），所以回空的欄位定義
        $d['editable'] = ['TLOG' => acc_editable_fields('TLOG'), 'PURC' => acc_editable_fields('PURC')];
        $d['can_edit'] = (bool)$perms['canReconAp'];
        acc_out($d);
    }
}

/* 稽核紀錄查詢 */
case 'audit_search': {
    $s = $_POST ?: $_GET;
    acc_out(acc_audit_search($db, [
        'action'    => trim((string)($s['action'] ?? 'all')),
        'kw'        => acc_u8(trim((string)($s['kw'] ?? ''))),
        'date_from' => trim((string)($s['date_from'] ?? '')),
        'date_to'   => trim((string)($s['date_to'] ?? '')),
        'page'      => max(1, (int)($s['page'] ?? 1)),
        'per_page'  => (int)($s['per_page'] ?? 20),
    ]));
}

/* 稽核紀錄匯出（帳款有爭議時要能整份交出去） */
case 'audit_export': {
    $s = $_GET ?: $_POST;
    $r = acc_audit_search($db, [
        'action'    => trim((string)($s['action'] ?? 'all')),
        'kw'        => acc_u8(trim((string)($s['kw'] ?? ''))),
        'date_from' => trim((string)($s['date_from'] ?? '')),
        'date_to'   => trim((string)($s['date_to'] ?? '')),
        'per_page'  => 0,
    ]);
    $al = ['ACC_EDIT' => '修改單據', 'ACC_MONTH' => '改帳款月份', 'ACC_RECON' => '對帳狀態'];
    $tl = ['is_list' => '出貨單', 'ir_track' => '退貨單', 'bom_ing_transfer_log' => '加工移轉單'];

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="會計稽核紀錄_' . date('Ymd_Hi') . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['紀錄編號', '時間', '操作人', '動作', '單據類型', '單據ID', '單號',
                 '變更欄位', '原值', '新值', '修改原因']);
    foreach ($r['rows'] as $x) {
        $ch = $x['parsed'] ?: [];
        if (!$ch) {
            fputcsv($o, [$x['id'], $x['created_at'], $x['operator'], $al[$x['action_type']] ?? $x['action_type'],
                         $tl[$x['target_type']] ?? $x['target_type'], $x['target_id'], $x['target_name'],
                         '', '', '', $x['reason']]);
            continue;
        }
        foreach ($ch as $col => $v) {
            fputcsv($o, [$x['id'], $x['created_at'], $x['operator'], $al[$x['action_type']] ?? $x['action_type'],
                         $tl[$x['target_type']] ?? $x['target_type'], $x['target_id'], $x['target_name'],
                         $col,
                         is_array($v) ? (string)($v['old'] ?? '') : '',
                         is_array($v) ? (string)($v['new'] ?? '') : (string)$v,
                         $x['reason']]);
        }
    }
    fclose($o);
    exit;
}

/* ══ 對帳工作底稿 ═════════════════════════════════════════════════════ */

/* 某帳款月份有帳的對象清單（供下拉選擇，取代萬用關鍵字搜尋） */
case 'recon_parties': {
    $s    = $_POST ?: $_GET;
    $side = (($s['side'] ?? 'ar') === 'ap') ? 'ap' : 'ar';
    $bm   = trim((string)($s['bm'] ?? ''));
    // 日期區間模式：跨帳款月份對帳用。帳款月份會因結帳日落在日期所屬月份或次月，故迄日再多放寬一個月
    $dF = trim((string)($s['date_from'] ?? '')); $dT = trim((string)($s['date_to'] ?? ''));
    $isRg = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dF) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dT);
    if ($isRg) {
        if ($dF > $dT) { $t0 = $dF; $dF = $dT; $dT = $t0; }
        $bmF = substr($dF, 0, 7);
        $bmT = date('Y-m', strtotime(substr($dT, 0, 7) . '-01 +1 month'));
        $bm  = substr($dT, 0, 7);
    } elseif (!preg_match('/^\d{4}-\d{2}$/', $bm)) {
        acc_err('請指定帳款月份或日期區間');
    } else { $bmF = $bmT = $bm; }

    $out = [];
    if ($side === 'ap') {
        foreach (acc_ap_summary($db, ['ym_from' => $bmF, 'ym_to' => $bmT, 'per_page' => 0])['rows'] as $r) {
            $out[] = ['party_id' => $r['maker_id_no'], 'party_name' => $r['maker_name'],
                      'party_full' => $r['maker_full'], 'tax_id' => $r['tax_id'],
                      'cnt' => $r['cnt'], 'amount' => $r['amount'], 'total' => $r['total_amount']];
        }
    } else {
        foreach (acc_ar_summary($db, ['bm_from' => $bmF, 'bm_to' => $bmT, 'per_page' => 0])['rows'] as $r) {
            // 應收以客戶簡稱歸戶（is_list.Client_id 近期多為空）
            $out[] = ['party_id' => $r['customer'], 'party_name' => $r['customer'],
                      'party_full' => $r['customer_full'], 'tax_id' => $r['tax_id'],
                      'cnt' => $r['ship_cnt'] + $r['ret_cnt'], 'amount' => $r['net_amt'],
                      'total' => $r['total_amt'], 'customer_id' => $r['customer_id']];
        }
    }
    // 日期區間跨多個帳款月份時，同一對象會有多列：合併成一列（客戶篩選就是篩客戶，不依帳款月份分開）
    if ($isRg) {
        $mg = [];
        foreach ($out as $o0) {
            $k0 = (string)$o0['party_id'];
            if (!isset($mg[$k0])) { $mg[$k0] = $o0; continue; }
            foreach (['cnt', 'amount', 'total'] as $f0) $mg[$k0][$f0] = ($mg[$k0][$f0] ?? 0) + ($o0[$f0] ?? 0);
        }
        $out = array_values($mg);
    }
    // 已有底稿的標出來，讓使用者知道哪些對過了
    $sh = acc_sheet_list($db, ['side' => $side, 'bm_from' => $bmF, 'bm_to' => $bmT]);
    $map = [];
    foreach ($sh['rows'] as $x) { if (($x['billing_month'] ?? $bm) !== $bm) continue; $map[$x['party_id']] = ['status' => $x['status'],
                                                        'checked_cnt' => $x['checked_cnt'],
                                                        'line_cnt' => $x['line_cnt'],
                                                        'sheet_id' => (int)$x['sheet_id']]; }
    // 「不提供對帳單」的對象要在清單上就看得出來（不會有對方紙本金額可比）
    $optMap = acc_recon_party_opt_map($db, $side);
    $noMaster = 0; $noMasterNames = [];
    // 別名／舊簡稱（主檔「別名與更名紀錄」）：讓對象搜尋打別名也找得到
    $aliasMap = [];
    try {
        require_once __DIR__ . '/../common/party_name_lib.php';
        eg_party_ensure_schema($db);
        $pt = ($side === 'ap') ? 'maker' : 'customer';
        $st = $db->prepare("SELECT party_id, alias_name, alias_full FROM party_name_alias WHERE party_type=?");
        $st->execute([$pt]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $k = (string)$a['party_id'];
            foreach (['alias_name', 'alias_full'] as $f) {
                $v = trim((string)($a[$f] ?? ''));
                if ($v !== '' && !in_array($v, $aliasMap[$k] ?? [], true)) $aliasMap[$k][] = $v;
            }
        }
    } catch (Throwable $e) { error_log('recon_parties alias: ' . $e->getMessage()); }
    foreach ($out as &$o) {
        $aid = ($side === 'ap') ? (string)$o['party_id'] : (string)($o['customer_id'] ?? '');
        $o['aliases'] = $aliasMap[$aid] ?? [];
        $o['sheet'] = $map[$o['party_id']] ?? null;
        $o['no_statement'] = (int)($optMap[$o['party_id']]['no_statement'] ?? 0);
        // 應收：出貨簡稱對不到客戶主檔（也對不到別名）的要標出來
        $o['in_master'] = ($side === 'ap') ? true : !empty($o['customer_id']);
        if (!$o['in_master']) { $noMaster++; $noMasterNames[] = (string)$o['party_name']; }
    }
    unset($o);

    acc_out(['side' => $side, 'billing_month' => $bm, 'parties' => $out,
             'summary' => ['count' => count($out), 'with_sheet' => count($map),
                           'no_master' => $noMaster, 'no_master_names' => $noMasterNames],
             'can_bind' => (bool)$perms['canAdmin']]);
}

/* 載入底稿：有暫存就回暫存，否則從來源憑證即時組出（尚未寫入） */
case 'sheet_load': {
    $s    = $_POST ?: $_GET;
    $side = (($s['side'] ?? 'ar') === 'ap') ? 'ap' : 'ar';
    $pid  = acc_u8(trim((string)($s['party_id'] ?? '')));
    $bm   = trim((string)($s['billing_month'] ?? ''));
    if ($pid === '' || !preg_match('/^\d{4}-\d{2}$/', $bm)) acc_err('缺少對象或帳款月份');

    $canEdit = ($side === 'ap') ? (bool)$perms['canReconAp'] : (bool)$perms['canReconAr'];
    $sheet = acc_sheet_get($db, $side, $pid, $bm);
    // 對帳區間：沒指定起訖日＝預設（本月份＋往前未對完的）；已鎖帳的底稿不再往前帶
    $rgOpt = ['date_from' => trim((string)($s['date_from'] ?? '')),
              'date_to'   => trim((string)($s['date_to']   ?? '')),
              'with_prior' => !($sheet && ($sheet['status'] ?? '') === 'confirmed')];
    // 由 ERP 對帳單匯入帶來：該份對帳單涵蓋的單據一筆都不能漏（即使帳款月份被算到前後月份）
    $erpTok = (string)($s['erp'] ?? '');
    if ($erpTok !== '' && !($sheet && ($sheet['status'] ?? '') === 'confirmed')) {
        try {
            require_once $document_root . '/EGsystem/src/common/acc_erp_stmt_lib.php';
            require_once $document_root . '/EGsystem/src/common/acc_erp_batch_lib.php';
            $stE = acc_erp_stash_get($erpTok, $uid);
            if ($stE) $rgOpt['want_keys'] = acc_erp_stmt_source_keys($db, $stE, true);
        } catch (Throwable $e) { error_log('sheet_load erp keys: ' . $e->getMessage()); }
    }

    if ($sheet) {
        /* 底稿存起來之後，來源憑證還會變動——最常見的就是「把別的月份的單改成這個月」
           （交接日期前後的帳），改完若不告訴使用者，底稿永遠少那幾筆而且完全沒有徵兆。
           所以每次載入都跟來源即時對一次：missing＝來源有、底稿沒有；stale＝底稿有、來源已不屬於本月。
           兩者都只回報不自動改，因為底稿上的加總／拆分是人對出來的，不可以被自動覆蓋。 */
        $missing = []; $stale = []; $excluded = []; $rangeOut = null;
        try {
            $src  = acc_sheet_build($db, $side, $pid, $bm, $rgOpt);
            $rangeOut = $src['range'] ?? null;
            $have = [];
            // 已暫存的底稿，說明（規格）欄跟來源即時同步（規格顯示規則改過後，舊底稿也要看得到完整內容）
            $specNow = []; $srcByKey = [];
            foreach ($src['lines'] as $l) { $specNow[$l['src_type'] . '-' . (int)$l['src_id']] = $l['spec']; $srcByKey[$l['src_type'] . '-' . (int)$l['src_id']] = $l; }
            foreach ($sheet['lines'] as &$sl) {
                $k0 = ($sl['src_type'] ?? '') . '-' . (int)($sl['src_id'] ?? 0);
                // 草稿底稿：來源憑證的數量／單價／金額若被更正過（例如匯入 ERP 對帳單），原始值跟著來源更新（調整值不動）
                if ($sheet['status'] !== 'confirmed' && !in_array($sl['src_type'] ?? '', ['SPLIT', 'MANUAL'], true) && isset($srcByKey[$k0])) {
                    foreach (['orig_qty', 'orig_price', 'orig_amount'] as $ok) $sl[$ok] = $srcByKey[$k0][$ok];
                }
                if (!in_array($sl['src_type'] ?? '', ['SPLIT', 'MANUAL'], true) && isset($specNow[$k0]) && $specNow[$k0] !== null && $specNow[$k0] !== '') $sl['spec'] = $specNow[$k0];
            }
            unset($sl);
            foreach ($sheet['lines'] as $l) {
                if (($l['src_type'] ?? '') !== 'SPLIT') $have[$l['src_type'] . '-' . (int)$l['src_id']] = true;
            }
            $srcKeys = [];
            // 使用者在這份底稿上選擇「不加入」的單據（前端預設會自動帶入其餘的，排除的留著不帶）
            $exclKeys = acc_sheet_excl_keys($db, (int)$sheet['sheet_id']);
            foreach ($src['lines'] as $l) {
                $k = $l['src_type'] . '-' . (int)$l['src_id'];
                $srcKeys[$k] = true;
                if (isset($have[$k])) continue;
                if (isset($exclKeys[$k])) $excluded[] = $l; else $missing[] = $l;
            }
            foreach ($sheet['lines'] as $l) {
                if (($l['src_type'] ?? '') === 'SPLIT' || (int)$l['src_id'] <= 0) continue;
                $k = $l['src_type'] . '-' . (int)$l['src_id'];
                if (!isset($srcKeys[$k])) {
                    $stale[] = ['line_id' => (int)$l['line_id'], 'doc_no' => $l['doc_no'],
                                'doc_date' => $l['doc_date'], 'product_id' => $l['product_id'],
                                'amount' => (float)$l['orig_amount']];
                }
            }
        } catch (Throwable $e) { $missing = []; $stale = []; }

        acc_out(['from' => 'draft', 'sheet' => $sheet, 'can_edit' => $canEdit,
                 'can_reopen' => (bool)$perms['canAdmin'], 'tax_rate' => acc_tax_rate($db),
                 'batches' => acc_sheet_batches($db, (int)$sheet['sheet_id']),
                 'opt' => acc_recon_party_opt($db, $side, $pid),
                 'settlement' => acc_default_billing_month($db, $side, $pid),
                 'disc_pct' => ($side === 'ar') ? acc_disc_pct_of(acc_customer_of_name($db, (string)$pid)) : 0,
                 'contact_hint' => acc_contact_hint_for($db, $side, $pid),
                 'missing' => $missing, 'excluded' => $excluded, 'stale' => $stale, 'range' => $rangeOut]);
    }
    $built = acc_sheet_build($db, $side, $pid, $bm, $rgOpt);
    $t = acc_sheet_totals($db, $built['lines']);
    acc_out(['from' => 'source',
             'sheet' => ['sheet_id' => null, 'side' => $side, 'party_id' => $pid,
                         'party_name' => $built['party_name'], 'billing_month' => $bm,
                         'status' => 'new', 'their_total' => null, 'memo' => null,
                         'our_total' => $t['our_total'], 'tax_amount' => $t['tax_amount'],
                         'total_amount' => $t['total_amount'], 'lines' => $built['lines']],
             'head' => $built['head'], 'can_edit' => $canEdit,
             'can_reopen' => (bool)$perms['canAdmin'], 'tax_rate' => acc_tax_rate($db),
             'opt' => acc_recon_party_opt($db, $side, $pid),
             'settlement' => acc_default_billing_month($db, $side, $pid),
             'disc_pct' => ($side === 'ar') ? acc_disc_pct_of(acc_customer_of_name($db, (string)$pid)) : 0,
             'contact_hint' => acc_contact_hint_for($db, $side, $pid),
             'missing' => [], 'stale' => [], 'range' => $built['range'] ?? null]);
}

/* 底稿「不加入」的單據：排除／取消排除（只影響這份底稿的自動帶入） */
case 'sheet_excl': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $sid = (int)($_POST['sheet_id'] ?? 0);
    $st = $db->prepare("SELECT side, status FROM acc_recon_sheet WHERE sheet_id=? LIMIT 1");
    $st->execute([$sid]);
    $sh = $st->fetch(PDO::FETCH_ASSOC);
    if (!$sh) acc_err('請先暫存底稿後再設定排除');
    if ($sh['status'] === 'confirmed') acc_err('已鎖帳的底稿不可調整');
    acc_recon_guard($perms, ($sh['side'] === 'ap') ? 'TLOG' : 'IS');
    $keys = json_decode((string)($_POST['keys'] ?? '[]'), true);
    if (!is_array($keys)) acc_err('資料格式錯誤');
    acc_sheet_excl_set($db, $sid, $keys, ($_POST['mode'] ?? 'add') === 'remove' ? 'remove' : 'add');
    acc_out(['ok' => true]);
}

/* 暫存底稿 */
case 'sheet_save': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $sheet = json_decode($_POST['sheet'] ?? '{}', true);
    $lines = json_decode($_POST['lines'] ?? '[]', true);
    if (!is_array($sheet) || !is_array($lines)) acc_err('資料格式錯誤');
    if (!$lines) acc_err('沒有明細可暫存');
    acc_recon_guard($perms, (($sheet['side'] ?? 'ar') === 'ap') ? 'TLOG' : 'IS');

    foreach (['party_name', 'memo'] as $k) if (isset($sheet[$k])) $sheet[$k] = acc_u8((string)$sheet[$k]);
    foreach ($lines as &$l) if (isset($l['memo'])) $l['memo'] = acc_u8((string)$l['memo']);
    unset($l);

    $r = acc_sheet_save($db, $sheet, $lines, $u);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* 取消暫存（只限尚未鎖帳的暫存底稿） */
case 'sheet_discard': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $sid = (int)($_POST['sheet_id'] ?? 0);
    if ($sid <= 0) acc_err('尚未暫存，沒有可取消的內容');
    $st = $db->prepare("SELECT side FROM acc_recon_sheet WHERE sheet_id=? LIMIT 1");
    $st->execute([$sid]);
    $side = (string)$st->fetchColumn();
    acc_recon_guard($perms, ($side === 'ap') ? 'TLOG' : 'IS');

    $r = acc_sheet_discard($db, $sid, $u);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* 確認正確 → 鎖帳 */
case 'sheet_confirm': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $sid = (int)($_POST['sheet_id'] ?? 0);
    if ($sid <= 0) acc_err('請先暫存後再確認');
    $st = $db->prepare("SELECT side FROM acc_recon_sheet WHERE sheet_id=? LIMIT 1");
    $st->execute([$sid]);
    $side = (string)$st->fetchColumn();
    acc_recon_guard($perms, ($side === 'ap') ? 'TLOG' : 'IS');

    $r = acc_sheet_confirm($db, $sid, $u);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* 已鎖帳的底稿追加新一批明細（每週／每兩週對帳，同月多次鎖帳）。明細一律由資料庫重建，只吃前端選的 key 與調整單價 */
case 'sheet_append': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $sid = (int)($_POST['sheet_id'] ?? 0);
    $st = $db->prepare("SELECT * FROM acc_recon_sheet WHERE sheet_id=? LIMIT 1");
    $st->execute([$sid]);
    $sh = $st->fetch(PDO::FETCH_ASSOC);
    if (!$sh) acc_err('找不到對帳單');
    acc_recon_guard($perms, ($sh['side'] === 'ap') ? 'TLOG' : 'IS');
    if ($sh['status'] !== 'confirmed') acc_err('底稿不是鎖帳狀態，請直接在底稿上加入並鎖帳');
    $items = json_decode((string)($_POST['items'] ?? '[]'), true);
    if (!is_array($items) || !$items) acc_err('請先勾選要追加的明細');
    $want = [];
    foreach ($items as $it) if (preg_match('/^(IS|IR|TLOG|PURC)-(\d+)$/', (string)($it['key'] ?? ''))) $want[$it['key']] = $it;
    $built = acc_sheet_build($db, $sh['side'], $sh['party_id'], $sh['billing_month'],
        ['date_from' => trim((string)($_POST['date_from'] ?? '')), 'date_to' => trim((string)($_POST['date_to'] ?? '')), 'with_prior' => false]);
    $nl = [];
    foreach ($built['lines'] as $l) {
        $k = $l['src_type'] . '-' . (int)$l['src_id'];
        if (!isset($want[$k])) continue;
        $l['checked'] = 1;
        $p = $want[$k]['price'] ?? null;
        if ($p !== null && $p !== '' && is_numeric($p) && abs((float)$p - (float)$l['orig_price']) >= 0.00005) {
            $q = ($l['adj_qty'] ?? null) !== null ? (float)$l['adj_qty'] : (float)$l['orig_qty'];
            $l['adj_price'] = (float)$p; $l['adj_amount'] = round($q * (float)$p, 2);
        }
        $nl[] = $l;
    }
    if (!$nl) acc_err('選到的明細已不在可追加的範圍（可能已被其他人加入或改了月份）');
    $thr = trim((string)($_POST['their_total'] ?? ''));
    $r = acc_sheet_append_confirmed($db, $sid, $nl, $u, ($thr !== '' && is_numeric($thr)) ? (float)$thr : null);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* 應付：鎖帳後登錄廠商發票號碼／日期 */
case 'sheet_vendor_inv': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    acc_recon_guard($perms, 'TLOG');
    $r = acc_sheet_vendor_inv_save($db, (int)($_POST['sheet_id'] ?? 0),
                                   (string)($_POST['inv_no'] ?? ''), (string)($_POST['inv_date'] ?? ''));
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* 應付：登錄多張廠商發票（每張含稅金額，傳票應付科目依發票拆列） */
case 'sheet_vendor_invs': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    acc_recon_guard($perms, 'TLOG');
    $rows = json_decode((string)($_POST['invs'] ?? ''), true);
    if (!is_array($rows)) acc_err('發票資料格式錯誤');
    $r = acc_sheet_vendor_invs_save($db, (int)($_POST['sheet_id'] ?? 0), $rows);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* 退回某一次對帳（僅會計管理員；只動那一次鎖的明細） */
case 'batch_reopen': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canAdmin']) acc_err('僅會計管理員可退回已鎖帳的對帳', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $r = acc_batch_reopen($db, (int)($_POST['batch_id'] ?? 0), acc_u8((string)($_POST['reason'] ?? '')), $u);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* 退回重對（僅會計管理員） */
case 'sheet_reopen': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canAdmin']) acc_err('僅會計管理員可退回已鎖帳的對帳單', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $r = acc_sheet_reopen($db, (int)($_POST['sheet_id'] ?? 0),
                          acc_u8((string)($_POST['reason'] ?? '')), $u);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* 底稿清單（會計／稽核看誰對完、誰還卡著、哪些有差額） */
case 'sheet_list': {
    acc_out(acc_sheet_list($db, acc_sheet_list_filter()));
}

/* 對帳單總覽匯出（總覽層級：一列一份底稿，含差額與經手人） */
case 'sheet_list_export': {
    $f = acc_sheet_list_filter();
    $f['per_page'] = 0;                       // 匯出一律匯全部符合條件的資料，不受分頁影響
    $r = acc_sheet_list($db, $f);

    $sideLbl = ['ar' => '應收', 'ap' => '應付'];
    $stLbl   = ['draft' => '暫存中', 'confirmed' => '已確認鎖帳', 'reopened' => '已退回重對'];
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="對帳單總覽_' . date('Ymd_His') . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['對帳單總覽', '匯出時間', date('Y-m-d H:i:s'),
                 '月份區間', ($f['bm_from'] ?: '不限') . ' ~ ' . ($f['bm_to'] ?: '不限'),
                 '側別', $sideLbl[$f['side']] ?? '全部',
                 '狀態', $stLbl[$f['status']] ?? '全部',
                 '關鍵字', $f['kw'],
                 '附加篩選', trim(($f['only_diff'] ? '只看有差額 ' : '') . ($f['only_open'] ? '只看還沒對完' : '')) ?: '無']);
    $sm = $r['summary'];
    fputcsv($o, ['總份數', $sm['count'], '暫存中', $sm['draft'], '已確認', $sm['confirmed'],
                 '已退回', $sm['reopened'], '有差額', $sm['diff_cnt']]);
    fputcsv($o, []);
    fputcsv($o, ['側別', '對象', '對象編號', '帳款月份', '狀態', '總列數', '已勾選', '調整列數',
                 '我方未稅', '對方紙本', '差額', '稅額', '含稅合計',
                 '暫存人', '暫存時間', '確認人', '確認時間', '退回人', '退回時間', '退回原因', '備註']);
    foreach ($r['rows'] as $x) {
        fputcsv($o, [
            $sideLbl[$x['side']] ?? $x['side'], $x['party_name'], $x['party_id'], $x['billing_month'],
            $stLbl[$x['status']] ?? $x['status'],
            $x['line_cnt'], $x['checked_cnt'], $x['adj_cnt'],
            round((float)$x['our_total']),
            $x['their_total'] === null ? '' : round((float)$x['their_total']),
            $x['diff'] === null ? '' : round((float)$x['diff']),
            round((float)$x['tax_amount']), round((float)$x['total_amount']),
            $x['saved_by_name'], $x['saved_at'],
            $x['confirmed_by_name'], $x['confirmed_at'],
            $x['reopen_by_name'], $x['reopen_at'], $x['reopen_reason'], $x['memo'],
        ]);
    }
    fclose($o);
    exit;
}

/* 底稿匯出（含原始值與調整後對照，供會計／稽核核對） */
case 'sheet_export': {
    $s    = $_GET ?: $_POST;
    $side = (($s['side'] ?? 'ar') === 'ap') ? 'ap' : 'ar';
    $pid  = acc_u8(trim((string)($s['party_id'] ?? '')));
    $bm   = trim((string)($s['billing_month'] ?? ''));
    if ($pid === '' || !preg_match('/^\d{4}-\d{2}$/', $bm)) acc_err('缺少對象或帳款月份');
    $sheet = acc_sheet_get($db, $side, $pid, $bm);
    if (!$sheet) acc_err('此對象與月份尚無對帳底稿');

    if ($side === 'ar' && ($s['fmt'] ?? '') !== 'csv') {      // 應收：比照 ERP 客戶對帳單格式（xlsx）
        include_once $document_root . '/EGsystem/src/common/acc_recon_export_lib.php';
        acc_sheet_export_xlsx($db, $sheet, $bm);
    }
    $stLbl = ['draft' => '暫存中', 'confirmed' => '已確認鎖帳', 'reopened' => '已退回重對'];
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="對帳底稿_' . $sheet['party_name'] . '_' . $bm . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['對帳底稿', $sheet['party_name'], $bm, $side === 'ap' ? '應付' : '應收',
                 $stLbl[$sheet['status']] ?? $sheet['status']]);
    fputcsv($o, ['我方合計(未稅)', round((float)$sheet['our_total']),
                 '對方紙本合計', $sheet['their_total'] === null ? '' : round((float)$sheet['their_total']),
                 '差額', $sheet['their_total'] === null ? '' : round((float)$sheet['their_total'] - (float)$sheet['our_total'])]);
    fputcsv($o, ['稅額', round((float)$sheet['tax_amount']), '含稅合計', round((float)$sheet['total_amount'])]);
    if ($sheet['status'] === 'confirmed')
        fputcsv($o, ['確認人', $sheet['confirmed_by_name'], '確認時間', $sheet['confirmed_at']]);
    if (!empty($sheet['reopen_at']))
        fputcsv($o, ['退回人', $sheet['reopen_by_name'], '退回時間', $sheet['reopen_at'], '退回原因', $sheet['reopen_reason']]);
    fputcsv($o, ['備註', $sheet['memo']]);
    fputcsv($o, []);
    fputcsv($o, ['順序', '已對到', '單號', '日期', '製令', '料號', '說明',
                 '原始數量', '原始單價', '原始金額',
                 '調整數量', '調整單價', '調整金額', '指定月份',
                 '加總組', '拆分自', '拆分序', '計入合計', '備註']);
    foreach ($sheet['lines'] as $l) {
        fputcsv($o, [
            $l['sort_order'], $l['checked'] ? '✓' : '', $l['doc_no'], $l['doc_date'],
            $l['bom'], $l['product_id'], $l['spec'],
            $l['orig_qty'], $l['orig_price'], $l['orig_amount'],
            $l['adj_qty'], $l['adj_price'], $l['adj_amount'], $l['adj_month'],
            $l['group_no'], $l['split_parent'], $l['split_seq'],
            $l['counts_in_total'] ? '是' : '否(拆分父列)', $l['memo'],
        ]);
    }
    fclose($o);
    exit;
}

/* ══ 對帳作業的延伸功能（跨月找單／報價訂單對照／對象選項）═══════════ */

/* 對帳頁預設值＋某對象的選項（載入頁面與載入底稿時各取一次） */
case 'recon_pref': {
    $s    = $_POST ?: $_GET;
    $side = (($s['side'] ?? 'ar') === 'ap') ? 'ap' : 'ar';
    $pid  = acc_u8(trim((string)($s['party_id'] ?? '')));
    acc_out(['pref' => acc_recon_pref($db),
             'opt'  => $pid !== '' ? acc_recon_party_opt($db, $side, $pid) : null,
             'default_bm' => ['ar' => acc_default_billing_month($db, 'ar'),
                              'ap' => acc_default_billing_month($db, 'ap')],
             'can_set_default' => (bool)$perms['canAdmin']]);
}

/* 存全站預設值（僅會計管理員） */
case 'recon_pref_save': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canAdmin']) acc_err('僅會計管理員可修改對帳頁預設值', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $r = acc_recon_pref_save($db, [
        'autosort_default' => !empty($_POST['autosort_default']) && $_POST['autosort_default'] !== '0',
        'drag_default'     => !empty($_POST['drag_default'])     && $_POST['drag_default']     !== '0',
    ]);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* 設定某對象是否提供對帳單（會影響差額欄與確認時的提醒） */
case 'recon_party_opt_save': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $side = (($_POST['side'] ?? 'ar') === 'ap') ? 'ap' : 'ar';
    acc_recon_guard($perms, $side === 'ap' ? 'TLOG' : 'IS');
    $pid = acc_u8(trim((string)($_POST['party_id'] ?? '')));
    if ($pid === '') acc_err('缺少對象');
    $r = acc_recon_party_opt_save($db, $side, $pid, [
        'no_statement' => !empty($_POST['no_statement']) && $_POST['no_statement'] !== '0',
        'note'         => acc_u8((string)($_POST['note'] ?? '')),
    ], $u);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* ── 沒有客戶主檔的出貨對象（應收專用）──────────────────────────────
   出貨單上的簡稱對不到 customer_list.customer 就會被當成一家新客戶，
   統編／發票資料／結帳日／臨時結帳日全部套不上，所以要在對帳頁點出來。 */
case 'recon_unbound': {
    $s  = $_POST ?: $_GET;
    $bm = trim((string)($s['bm'] ?? ''));
    $r  = acc_ar_unbound($db, ['bm' => $bm, 'months' => (int)($s['months'] ?? 12)]);
    acc_out($r + ['customers'  => acc_customer_options($db),
                  'aliases'    => acc_customer_alias_list($db),
                  'can_bind'   => (bool)$perms['canAdmin']]);
}

/* 把出貨簡稱對應到某家客戶主檔（僅會計管理員；會一併回填 is_list.Client_id） */
case 'recon_alias_bind': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canAdmin']) acc_err('僅會計管理員可綁定客戶主檔', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $items = json_decode((string)($_POST['items'] ?? ''), true);
    if (!is_array($items) || !$items) {
        $items = [['alias' => (string)($_POST['alias'] ?? ''), 'customer_id' => (string)($_POST['customer_id'] ?? '')]];
    }
    if (count($items) > 100) acc_err('一次最多綁定 100 筆');
    $done = []; $errs = []; $filled = 0;
    foreach ($items as $it) {
        $alias = acc_u8(trim((string)($it['alias'] ?? '')));
        $cid   = strtoupper(trim((string)($it['customer_id'] ?? '')));
        if ($alias === '' || $cid === '') continue;          // 沒選對象的那幾列直接略過
        $r = acc_customer_alias_bind($db, $alias, $cid, $u);
        if ($r['success']) { $done[] = $r['message']; $filled += (int)$r['filled']; }
        else               { $errs[] = $alias . '：' . $r['message']; }
    }
    if (!$done && !$errs) acc_err('沒有選到要對應的客戶');
    acc_out(['bound' => count($done), 'filled' => $filled, 'errors' => $errs,
             'message' => '已對應 ' . count($done) . ' 家'
                          . ($filled ? "，回填 {$filled} 列出貨的客戶編號" : '')
                          . ($errs ? '；' . count($errs) . ' 筆未完成' : '')]);
}

/* 解除對應（連同回填的 Client_id 一起還原） */
case 'recon_alias_unbind': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canAdmin']) acc_err('僅會計管理員可解除對應', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $r = acc_customer_alias_unbind($db, acc_u8(trim((string)($_POST['alias'] ?? ''))), $u);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* ── 臨時變動結帳日（節慶／盤點；只有應收有這張表）───────────────── */
case 'settle_ex_list': {
    $s   = $_POST ?: $_GET;
    $cid = strtoupper(trim((string)($s['customer_id'] ?? '')));
    if ($cid === '') {
        // 對帳頁那邊手上只有出貨簡稱，這裡替它解析成客戶編號（含別名）
        $pc  = acc_customer_of_name($db, acc_u8(trim((string)($s['party_id'] ?? ''))));
        $cid = (string)($pc['customer_id'] ?? '');
    }
    if ($cid === '') acc_out(['customer_id' => null, 'rows' => [], 'can_edit' => (bool)$perms['canAdmin'],
                              'no_master' => true]);
    acc_out(['customer_id' => $cid, 'rows' => acc_settle_ex_list($db, $cid),
             'can_edit' => (bool)$perms['canAdmin'], 'no_master' => false]);
}

case 'settle_ex_save': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canAdmin']) acc_err('僅會計管理員可設定臨時結帳日', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $cid = strtoupper(trim((string)($_POST['customer_id'] ?? '')));
    if ($cid === '') {
        $pc  = acc_customer_of_name($db, acc_u8(trim((string)($_POST['party_id'] ?? ''))));
        $cid = (string)($pc['customer_id'] ?? '');
    }
    $r = acc_settle_ex_save($db, $cid,
                            trim((string)($_POST['target_year_month'] ?? '')),
                            trim((string)($_POST['adjusted_date'] ?? '')),
                            acc_u8((string)($_POST['reason'] ?? '')), $u);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r + ['rows' => acc_settle_ex_list($db, $cid)]);
}

case 'settle_ex_delete': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canAdmin']) acc_err('僅會計管理員可刪除臨時結帳日', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $r = acc_settle_ex_delete($db, (int)($_POST['exception_id'] ?? 0), $u);
    if (!$r['success']) acc_err($r['message']);
    $cid = strtoupper(trim((string)($_POST['customer_id'] ?? '')));
    acc_out($r + ['rows' => $cid !== '' ? acc_settle_ex_list($db, $cid) : []]);
}

/* 找這個對象「本月份以外」的單據（交接日期前後常被做到前後月份） */
case 'recon_outside': {
    $s    = $_POST ?: $_GET;
    $side = (($s['side'] ?? 'ar') === 'ap') ? 'ap' : 'ar';
    $pid  = acc_u8(trim((string)($s['party_id'] ?? '')));
    $bm   = trim((string)($s['billing_month'] ?? ''));
    if ($pid === '' || !preg_match('/^\d{4}-\d{2}$/', $bm)) acc_err('缺少對象或帳款月份');
    acc_out(acc_recon_outside($db, $side, $pid, $bm, [
        'kw'     => acc_u8(trim((string)($s['kw'] ?? ''))),
        'months' => (int)($s['months'] ?? 3),
    ]));
}

/* 把選到的單據改成指定帳款月份（走既有的 billing_month_override，已開票的會被擋下） */
case 'recon_move_month': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $ym = trim((string)($_POST['billing_month'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}$/', $ym)) acc_err('帳款月份格式須為 YYYY-MM');
    $items = json_decode($_POST['items'] ?? '[]', true);
    if (!is_array($items) || !$items) acc_err('請先勾選要調整的單據');
    if (count($items) > 300) acc_err('一次最多調整 300 筆');
    foreach ($items as $it) acc_recon_guard($perms, (string)($it['src_type'] ?? 'IS'));
    $r = acc_set_billing_month_bulk($db, $items, $ym, (string)$uid);
    foreach ($items as $it) {
        acc_audit($db, 'ACC_MONTH', (string)($it['src_type'] ?? ''), (int)($it['id'] ?? 0),
                  (string)($it['no'] ?? ''), ['billing_month' => $ym], '對帳頁跨月帶入', $u);
    }
    acc_out($r);
}

/* 某一列的報價／訂單對照（拖移關閉時點列會叫這支） */
case 'recon_line_ref': {
    $s   = $_POST ?: $_GET;
    $st  = strtoupper(trim((string)($s['src_type'] ?? '')));
    $sid = (int)($s['src_id'] ?? 0);
    if (!in_array($st, ['IS', 'IR', 'TLOG'], true) || $sid <= 0) acc_err('這一列沒有可對照的來源單據（例如拆分出來的子列）');
    acc_out(['ref' => acc_recon_line_ref($db, $st, $sid)]);
}

/* 出貨單綁定／解除綁定訂單 */
case 'recon_bind_order': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    acc_recon_guard($perms, 'IS');
    $r = acc_recon_bind_order($db, (int)($_POST['is_id'] ?? 0), (int)($_POST['order_id'] ?? 0), $u);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* 訂單綁定／解除綁定報價單項次 */
case 'recon_bind_quote': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    acc_recon_guard($perms, 'IS');
    /* 2026-09-21：報價→訂單的真相改成 order_quote_map（一張訂單可對到本體＋治具兩列），
       所以這裡不可以再直接寫 order_track，否則對帳頁綁的跟分配表會對不起來。
       一律走綁定引擎，它會寫分配表再同步 order_track 上的「主要報價」快取。
       對帳頁一次只綁一列，所以解除時要把這張訂單既有的都解掉才等於舊的「清空」語意。 */
    include_once $document_root . '/EGsystem/src/common/trace_chain_lib.php';
    $oid = (int)($_POST['order_id'] ?? 0);
    $iid = (int)($_POST['item_id'] ?? 0);
    if ($oid <= 0) acc_err('這張出貨單還沒有綁定訂單，請先綁訂單再綁報價');
    if ($iid > 0) {
        // 對帳頁維持原本的嚴格規則：料號不同一律擋下（那邊綁報價是為了比單價，
        // 綁到別支料號的報價價格就是錯的）。資料稽核頁才放行治具／刀具那種料號不同的綁定。
        $pm = acc_quote_part_match($db, $oid, $iid);
        if (!$pm['ok']) acc_err($pm['message']);
        $r = tc_link($db, 'quote_order', $iid, $oid, 0, $u);
    } else {
        foreach (tc_order_quote_map($db, [$oid])[$oid] ?? [] as $row)
            tc_unlink($db, 'quote_order', $row['item_id'], $oid, $u);
        $r = ['success' => true, 'message' => '已解除報價綁定'];
    }
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* 列印表頭需要的資料：公司全名（禁寫死）＋綁定的 AS 文件編號（依業務日期回推版次） */
case 'recon_print_meta': {
    $s    = $_POST ?: $_GET;
    $side = (($s['side'] ?? 'ar') === 'ap') ? 'ap' : 'ar';
    $pid  = acc_u8(trim((string)($s['party_id'] ?? '')));
    $bm   = trim((string)($s['billing_month'] ?? ''));
    $asOf = preg_match('/^\d{4}-\d{2}$/', $bm) ? date('Y-m-t', strtotime($bm . '-01')) : date('Y-m-d');

    include_once $document_root . '/EGsystem/src/common/org_role_lib.php';
    include_once $document_root . '/EGsystem/src/common/asdoc_lib.php';

    $doc = null; $docNo = ''; $docName = '';
    try {
        $doc = eg_asdoc_get($db, ACC_RECON_ASDOC_MODULE);
        if ($doc) {
            $docNo   = eg_asdoc_no_asof_id($db, (int)$doc['id'], $asOf);
            $docName = (string)($doc['doc_name'] ?? '');
        }
    } catch (Throwable $e) { $doc = null; }

    $party = null;
    if ($pid !== '') {
        if ($side === 'ap') {
            $sp = $db->prepare("SELECT maker_id AS name, maker_id_all AS full_name, tax_id,
                                       billing_address AS address, invoice_address
                                FROM maker_list WHERE maker_id_no = ? LIMIT 1");
        } else {
            $sp = $db->prepare("SELECT customer AS name, customer_full AS full_name, tax_id,
                                       customer_address AS address, billing_contact
                                FROM customer_list WHERE customer = ? LIMIT 1");
        }
        $sp->execute([$pid]);
        $party = $sp->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    acc_out([
        'company'   => eg_company_full_name($db),
        'as_doc_no' => $docNo,
        'as_doc_name' => $docName,
        'party'     => $party,
        'opt'       => $pid !== '' ? acc_recon_party_opt($db, $side, $pid) : null,
        'tax_rate'  => acc_tax_rate($db),
    ]);
}

/* AS 文件清單＋目前綁定（供 eg_asdoc_picker 使用；僅會計管理員需要） */
case 'recon_asdoc_meta': {
    if (!$perms['canAdmin']) acc_err('僅會計管理員可設定 AS 文件綁定', 403);
    include_once $document_root . '/EGsystem/src/common/asdoc_lib.php';
    $doc = eg_asdoc_get($db, ACC_RECON_ASDOC_MODULE);
    acc_out(['docs' => eg_asdoc_list($db), 'current' => $doc ? (int)$doc['id'] : 0,
             'label' => $doc ? (($doc['doc_no'] ?? '') . '（' . ($doc['doc_name'] ?? '') . '）') : '尚未綁定']);
}

/* ── 對帳時直接看料號附件（2026-09-01）────────────────────────────────
   對帳單上點料號就開跳窗；要看得到哪些標籤由會計管理員在模組設定勾選，
   一個都沒勾＝功能關閉（後端回 enabled=false 且不帶任何檔案）。 */
case 'recon_part_attach': {
    $s  = $_POST ?: $_GET;
    $pn = acc_u8(trim((string)($s['part_no'] ?? '')));
    $pk = (int)($s['pk'] ?? 0);
    if ($pn === '' && $pk <= 0) acc_err('缺少料號');
    acc_out(acc_recon_part_attach($db, $pn, $pk));
}

/* 設定畫面：全部啟用中的附件類別＋目前勾選（僅會計管理員） */
case 'recon_part_attach_cats': {
    if (!$perms['canAdmin']) acc_err('僅會計管理員可設定', 403);
    acc_out(['cats' => acc_recon_part_attach_cat_options($db)]);
}

case 'recon_part_attach_cats_save': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canAdmin']) acc_err('僅會計管理員可設定', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    $raw = (string)($_POST['cat_ids'] ?? '');
    $ids = $raw === '' ? [] : explode(',', $raw);
    $r   = acc_recon_part_attach_cats_save($db, $ids);
    if (!$r['success']) acc_err($r['message']);
    acc_out($r);
}

/* 對帳單綁定哪一份 AS 文件（僅會計管理員；走全站共用的 asdoc_lib） */
case 'recon_asdoc_save': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') acc_err('必須用 POST', 405);
    if (!$perms['canAdmin']) acc_err('僅會計管理員可設定 AS 文件綁定', 403);
    if (!acc_csrf_ok($_POST['csrf'] ?? '')) acc_err('CSRF 驗證失敗，請重新整理頁面');
    include_once $document_root . '/EGsystem/src/common/asdoc_lib.php';
    eg_asdoc_save($db, ACC_RECON_ASDOC_MODULE, (int)($_POST['as_doc_id'] ?? 0), (string)$u['user_cname']);
    acc_out(['message' => '已更新 AS 文件綁定']);
}

/* ── 匯入範本下載（告訴使用者 ERP 要匯出成什麼格式）─────────────────── */
case 'template': {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="客戶發票資料_匯入範本.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['客戶編號', '客戶簡稱', '客戶全名(發票用)', '統一編號', '發票email', '發票地址', '帳務聯絡人']);
    fputcsv($o, ['1RT001', '寶嘉誠', '寶嘉誠工業股份有限公司', "\t89215742",
                 'ap@example.com.tw', '台中市…', '陳小姐']);
    fputcsv($o, ['', '（客戶編號留空時，會用統編→簡稱→全名依序比對）', '', '', '', '', '']);
    fclose($o);
    exit;
}

default:
    acc_err('未知操作：' . $action, 404);
}
