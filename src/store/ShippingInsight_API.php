<?php
/**
 * ShippingInsight_API.php — 出貨分析（views/Sales/Shipping_Insight.php）唯一資料端點
 * 建立：2026-09-24（使用者交辦：比照訂單分析做一份新的出貨分析頁面）
 *
 * 權限沿用既有「shipping」模組角色（src/common/shipping_lib.php 的 sq_perms()）：
 *   canView  ＝ shipping_view／shipping_edit／shipping_admin／系統管理員 → 可檢視本頁
 *   canAdmin ＝ shipping_admin／系統管理員 → 可改設定（月份截止日／KPI提醒／移動平均監控／確認異常）
 * 刻意不另開新角色：這是既有「出貨」業務範圍內的分析畫面，另開一套角色只會讓管理員
 * 要在兩個地方各指派一次（比照 order_analysis 沿用 order_track 模組角色的作法）。
 * 出貨性質主檔的新增/修改/刪除沿用既有共用端點 src/store/manage_sale_types.php，不重刻一份。
 *
 * 一律即時算、不做快照：出貨隨時在改，存起來的數字只會停在存檔那天。
 */
$document_root = $_SERVER['DOCUMENT_ROOT'];
session_start();
include_once $document_root . '/EGsystem/src/common/_config.php';
include_once $document_root . '/EGsystem/src/common/DBConnection.php';
include_once $document_root . '/EGsystem/src/common/shipping_lib.php';
include_once $document_root . '/EGsystem/src/common/shipping_insight_lib.php';
include_once $document_root . '/EGsystem/src/common/client_quarter_lib.php';
include_once $document_root . '/EGsystem/src/common/acc_lib.php';   // 客戶別名綁定（acc_customer_alias_bind）：與會計對帳頁同一套

set_exception_handler(function ($e) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => '伺服器錯誤：' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
});

function siOut(array $a = []) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array_merge(['ok' => true], $a), JSON_UNESCAPED_UNICODE);
    exit;
}
function siErr(string $msg, int $code = 400, array $extra = []) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code($code);
    echo json_encode(array_merge(['ok' => false, 'error' => $msg], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

$db = (new DBConnection())->getPDO();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$sqUser = sq_current_user($db);
if (!$sqUser) siErr('未登入或連線已逾時，請重新登入', 401);
$perms = sq_perms($db, $sqUser);
if (!$perms['canView']) siErr('您沒有出貨分析的檢視權限，請洽管理員指派 shipping_view 以上角色', 403);
$canAdmin = (bool)$perms['canAdmin'];

if (empty($_SESSION['si_csrf'])) $_SESSION['si_csrf'] = bin2hex(random_bytes(16));
$action = $_GET['action'] ?? $_POST['action'] ?? '';

$WRITE = ['settings_save', 'cutoff_save', 'anomaly_confirm', 'urgent_settings_save', 'unbound_bind'];
if (in_array($action, $WRITE, true)) {
    $tok = $_POST['csrf'] ?? '';
    if (!is_string($tok) || $tok === '' || !hash_equals((string)$_SESSION['si_csrf'], $tok)) {
        siErr('連線憑證失效，請重新整理頁面後再試 (CSRF)', 403, ['code' => 'CSRF']);
    }
    if (!$canAdmin) siErr('您沒有出貨分析設定的權限（需 shipping_admin）', 403);
}

/** 一次解析共用篩選參數（年度／期間／出貨性質／客戶），各 action 共用一份規則 */
function siParseCommon(array $q): array {
    $gran = (string)($q['gran'] ?? 'quarter');
    if (!isset(oa_grans()[$gran])) siErr('不合法的期間粒度');
    $cmp = (string)($q['cmp'] ?? 'yoy');
    if (!isset(oa_compares()[$cmp])) siErr('不合法的比較基準');
    $clients = $q['clients'] ?? '';
    if (is_string($clients)) {
        $d = json_decode($clients, true);
        $clients = is_array($d) ? $d : array_filter(array_map('trim', explode(',', $clients)));
    }
    $saleTypes = $q['sale_types'] ?? [];
    if (is_string($saleTypes)) {
        $d = json_decode($saleTypes, true);
        $saleTypes = is_array($d) ? $d : [];
    }
    return [
        'year' => (int)($q['year'] ?? date('Y')), 'gran' => $gran, 'idx' => (int)($q['idx'] ?? 1),
        'cmp' => $cmp, 'align' => array_key_exists('align', $q) ? (int)$q['align'] : 1,
        'clients' => array_values((array)$clients), 'sale_types' => array_values((array)$saleTypes),
    ];
}

switch ($action) {

    /* ── 分析主體 ─────────────────────────────────────────────── */
    case 'analyze': {
        $p = siParseCommon($_REQUEST);
        $res = si_report($db, array_merge($p, ['top' => 50]));
        $kpiAlert = si_kpi_alert($db);
        $ma = si_moving_avg($db, []);
        $res['insights']  = si_insights($db, $res, $kpiAlert, $ma);
        $res['kpi_alert'] = $kpiAlert;
        $res['ma']        = $ma;
        try { $res['recommend'] = si_recommend($res['insights']); } catch (Throwable $e) { $res['recommend'] = []; }
        $res['perm'] = ['canAdmin' => $canAdmin ? 1 : 0, 'isAdmin' => $perms['isAdmin'] ? 1 : 0];
        siOut($res);
    }

    /* ── 交期與急件分析（2026-10-07 使用者交辦：整套比照訂單分析複製）──────
       計算唯一實作在 order_analysis_lib.php（訂單分析頁同一支函式，資料來源是
       order_track 本來就跟出貨無關的「下單日/交期」，兩頁問的是同一件事）。 */
    case 'leadtime_analyze': {
        $clients = $_POST['clients'] ?? $_GET['clients'] ?? '';
        if (is_string($clients)) {
            $d = json_decode($clients, true);
            $clients = is_array($d) ? $d : array_filter(array_map('trim', explode(',', $clients)));
        }
        $gran = (string)($_REQUEST['gran'] ?? 'quarter');
        $cmp  = (string)($_REQUEST['cmp']  ?? 'yoy');
        if (!isset(oa_grans()[$gran])) siErr('不合法的期間粒度');
        if (!isset(oa_compares()[$cmp])) siErr('不合法的比較基準');

        $urgentPct = null;
        $upRaw = $_POST['urgent_pct'] ?? $_GET['urgent_pct'] ?? '';
        if ($upRaw !== '') {
            $d = is_string($upRaw) ? json_decode($upRaw, true) : $upRaw;
            if (is_array($d)) {
                $urgentPct = [];
                foreach (['full', 'multi', 'single'] as $k) {
                    if (isset($d[$k]) && is_numeric($d[$k])) $urgentPct[$k] = max(1, min(100, (int)$d[$k]));
                }
            }
        }

        $rep = oa_leadtime_report($db, [
            'year'           => (int)($_REQUEST['year'] ?? date('Y')),
            'gran'           => $gran,
            'idx'            => (int)($_REQUEST['idx'] ?? 1),
            'cmp'            => $cmp,
            'align'          => array_key_exists('align', $_REQUEST) ? (int)$_REQUEST['align'] : 1,
            'clients'        => array_values((array)$clients),
            'urgent_pct'     => $urgentPct,
        ]);
        $rep['insights'] = oa_urgent_insights($rep);
        siOut($rep);
    }

    /* 急件判定設定：與訂單分析頁共用同一份管理員設定（oa_urgent_settings，system_parameters
       群組 ORDER_ANALYSIS），刻意不存第二份——同一張 order_track 表，兩頁問的是同一件事。
       讀取不卡管理員（本頁所有檢視者都看得到目前門檻是多少），儲存才卡 canAdmin（見上方 $WRITE）。 */
    case 'urgent_settings_get': {
        siOut(['settings' => oa_urgent_settings($db), 'defaults' => oa_urgent_settings_default(), 'csrf' => $_SESSION['si_csrf']]);
    }
    case 'urgent_settings_save': {
        $in = json_decode((string)($_POST['urgent'] ?? 'null'), true);
        if (!is_array($in)) siErr('設定格式不正確');
        $uname = (string)($_SESSION['userName'] ?? $sqUser['id'] ?? '');
        $sv = oa_urgent_settings_save($db, $in, $uname);
        if (empty($sv['ok'])) siErr(implode("\n", $sv['errors']), 400, ['errors' => $sv['errors']]);
        siOut(['settings' => $sv['settings']]);
    }

    /* ── 客戶清單（多選比較用；只列這個年度真的有出貨/訂單/退貨的客戶）─ */
    case 'clients': {
        $year = max(2000, min(2100, (int)($_REQUEST['year'] ?? date('Y'))));
        $resolve = cqa_client_resolver($db);
        $from = $year . '-01-01'; $to = $year . '-12-31';
        $ship = si_fetch_ship($db, $from, $to, ['resolver' => $resolve]);
        $ord  = oa_fetch_orders($db, $from, $to, ['basis' => 'order', 'include_paused' => false]);
        $m = [];
        foreach ($ship as $r) {
            $k = $r['ckey'];
            if (!isset($m[$k])) $m[$k] = ['key' => $k, 'name' => $r['cname'], 'cid' => $r['cid'], 'bad' => $r['cbad'], 'ship_rows' => 0, 'ord_rows' => 0];
            $m[$k]['ship_rows']++;
        }
        foreach ($ord as $r) {
            $k = $r['ckey'];
            if (!isset($m[$k])) $m[$k] = ['key' => $k, 'name' => $r['cname'], 'cid' => $r['cid'], 'bad' => $r['cbad'], 'ship_rows' => 0, 'ord_rows' => 0];
            $m[$k]['ord_rows']++;
        }
        $list = array_values($m);
        usort($list, function ($a, $b) { return ($b['ship_rows'] + $b['ord_rows']) <=> ($a['ship_rows'] + $a['ord_rows']); });
        siOut(['clients' => $list, 'year' => $year]);
    }

    /* ── 出貨性質（給篩選下拉；CRUD 一律走 manage_sale_types.php）───── */
    case 'sale_types': {
        siOut(['sale_types' => si_sale_types($db)]);
    }

    /* ── 明細清單：出貨／退貨／訂單（只列「目前這個期間」，後端分頁）── */
    case 'list_ship':
    case 'list_return':
    case 'list_order': {
        $p = siParseCommon($_REQUEST);
        $cur = oa_period_pick($p['year'], $p['gran'], $p['idx']);
        $kw  = trim((string)($_REQUEST['kw'] ?? ''));
        $page = max(1, (int)($_REQUEST['page'] ?? 1));
        $per  = max(10, min(200, (int)($_REQUEST['per'] ?? 50)));
        $resolve = cqa_client_resolver($db);

        /* BOM總覽「客戶」欄出貨紀錄的深連結（2026-11-11）：指定日期區間＋同料號、同客戶，
           不套期間切法、客戶篩選與出貨性質篩選（BOM總覽列的是全部性質）。比對規則唯一實作 bom_ship_match_lib.php */
        $deep = null;
        if ($action === 'list_ship' && (trim((string)($_REQUEST['ship_pno'] ?? '')) !== '' || trim((string)($_REQUEST['ship_no'] ?? '')) !== '')) {
            $dFrom = (string)($_REQUEST['ship_from'] ?? ''); $dTo = (string)($_REQUEST['ship_to'] ?? '');
            $okD = function ($d) { return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false; };
            if (!$okD($dFrom) || !$okD($dTo) || $dFrom > $dTo) siErr('出貨日期區間不正確');
            require_once __DIR__ . '/../common/bom_ship_match_lib.php';
            $dPno = trim((string)$_REQUEST['ship_pno']); $dCli = trim((string)($_REQUEST['ship_client'] ?? ''));
            $deep = ['from' => $dFrom, 'to' => $dTo, 'pno' => $dPno, 'client' => $dCli,
                     'sid' => eg_bom_ship_sid($db, (int)($_REQUEST['ship_pid'] ?? 0), $dPno, $dCli)];
            $allSt = ['NULL'];
            foreach ($db->query("SELECT sale_type_id FROM is_sale_type") as $x) $allSt[] = (string)$x['sale_type_id'];
            $rows = si_fetch_ship($db, $dFrom, $dTo, ['sale_types' => $allSt, 'resolver' => $resolve]);
            // ship_no：BOM總覽客戶欄「✔ 已綁定出貨單」點進來＝只列這張出貨單裡「這一筆料號」那一列
            // （一張出貨單常有好幾個料號；有帶 ship_isid＝出貨明細 IS_id 時以它精確比對，否則用單號＋料號）
            $deep['no']   = trim((string)($_REQUEST['ship_no'] ?? ''));
            $deep['isid'] = (int)($_REQUEST['ship_isid'] ?? 0);
            $rows = array_values(array_filter($rows, function ($r) use ($deep) {
                if ($deep['isid'] > 0) return (int)$r['id'] === $deep['isid'];
                if ($deep['no'] !== '') return $r['no'] === $deep['no'] && ($deep['pno'] === '' || $r['pno'] === $deep['pno']);
                return $r['pno'] === $deep['pno'] && eg_bom_ship_row_match(['d_setting_id' => $r['pid'], 'Client_name' => $r['craw']], $deep['sid'], $deep['client']);
            }));
            $p['clients'] = [];
        } elseif ($action === 'list_ship') {
            $rows = si_fetch_ship($db, $cur['start'], $cur['end'], ['sale_types' => si_sale_types_whitelist($db, $p['sale_types']), 'resolver' => $resolve]);
        } elseif ($action === 'list_return') {
            $rows = si_fetch_return($db, $cur['start'], $cur['end'], ['resolver' => $resolve]);
        } else {
            $rows = oa_fetch_orders($db, $cur['start'], $cur['end'], ['basis' => 'order', 'include_paused' => false]);
        }
        if ($p['clients']) {
            $selMap = array_flip($p['clients']);
            $rows = array_values(array_filter($rows, function ($r) use ($selMap) { return isset($selMap[$r['ckey']]); }));
        }
        if ($kw !== '') {
            $kwL = mb_strtolower($kw, 'UTF-8');
            $rows = array_values(array_filter($rows, function ($r) use ($kwL) {
                $hay = mb_strtolower(($r['cname'] ?? '') . ' ' . ($r['pno'] ?? '') . ' ' . ($r['no'] ?? ''), 'UTF-8');
                return mb_strpos($hay, $kwL, 0, 'UTF-8') !== false;
            }));
        }
        // 依日期新到舊排序，較方便查看最近的異動
        usort($rows, function ($a, $b) { return strcmp($b['dt'], $a['dt']); });
        $total = count($rows);
        $rows = array_slice($rows, ($page - 1) * $per, $per);
        if ($action === 'list_ship' && $rows) {
            // 這一頁的出貨單綁定了哪些訂單／製令（訂單口徑 ship_order_bind_lib、製令口徑 bom_bound_ship_lib，皆唯一實作）
            require_once __DIR__ . '/../common/ship_order_bind_lib.php';
            require_once __DIR__ . '/../common/bom_bound_ship_lib.php';
            $ids  = array_map(fn($r) => (int)$r['id'], $rows);
            $ordB = sob_ship_bindings($db, $ids);
            $bomB = eg_ship_bound_boms($db, $ids);
            // 製令是否已結案：連結要分開（BOM總覽只列未完工；已完工的改連已完工查詢頁）
            $bAll = []; foreach ($bomB as $lst) foreach ($lst as $x) $bAll[$x['bom']] = 1;
            $bClosed = [];
            if ($bAll) {
                $phB = implode(',', array_fill(0, count($bAll), '?'));
                $stB = $db->prepare("SELECT bom FROM bom WHERE bom IN ($phB) AND processing_state = '1'");
                $stB->execute(array_keys($bAll));
                foreach ($stB->fetchAll(PDO::FETCH_COLUMN) as $cb) $bClosed[$cb] = 1;
            }
            foreach ($bomB as &$lst) foreach ($lst as &$x) $x['closed'] = isset($bClosed[$x['bom']]);
            unset($lst, $x);
            // 報廢品歸還（快速出貨登記，不綁訂單）：記在 is_bom_scrap_map
            $scrapB = [];
            try {
                $phS = implode(',', array_fill(0, count($ids), '?'));
                $stS = $db->prepare("SELECT IS_id, bom, qty FROM is_bom_scrap_map WHERE IS_id IN ($phS)");
                $stS->execute($ids);
                foreach ($stS->fetchAll(PDO::FETCH_ASSOC) as $sr) $scrapB[(int)$sr['IS_id']][] = ['bom' => (string)$sr['bom'], 'qty' => (float)$sr['qty']];
            } catch (Throwable $e) { /* 表尚未建立＝沒有報廢歸還登記 */ }
            foreach ($rows as &$r) {
                $r['bind_scrap']  = $scrapB[(int)$r['id']] ?? [];
                $r['bind_orders'] =array_map(fn($o) => ['oo' => (string)($o['order_oo'] ?? ''), 'short' => eg_bbs_short_no((string)($o['order_oo'] ?? '')), 'qty' => (int)($o['qty'] ?? 0)], $ordB[(int)$r['id']] ?? []);
                $r['bind_boms']   = $bomB[(int)$r['id']] ?? [];
            }
            unset($r);
        }
        siOut(['rows' => $rows, 'total' => $total, 'page' => $page, 'per' => $per, 'period' => $deep ? ['start' => $deep['from'], 'end' => $deep['to'], 'label' => '指定區間'] : $cur, 'deep' => $deep]);
    }

    /* ── 客戶統計（該期間逐客戶彙總，供「客戶統計」分頁）──────────── */
    case 'list_customer': {
        $p = siParseCommon($_REQUEST);
        $res = si_report($db, array_merge($p, ['top' => 500]));
        $rows = $res['clients'];
        $kw = trim((string)($_REQUEST['kw'] ?? ''));
        if ($kw !== '') {
            $kwL = mb_strtolower($kw, 'UTF-8');
            $rows = array_values(array_filter($rows, function ($r) use ($kwL) {
                return mb_strpos(mb_strtolower($r['name'], 'UTF-8'), $kwL, 0, 'UTF-8') !== false;
            }));
        }
        usort($rows, function ($a, $b) { return $b['cur']['net_amount'] <=> $a['cur']['net_amount']; });
        siOut(['rows' => $rows, 'meta' => $res['meta']]);
    }

    /* ── 帳款月份截止日 ───────────────────────────────────────── */
    case 'cutoff_get': {
        siOut(['cutoff_day' => si_cutoff_get($db), 'csrf' => $_SESSION['si_csrf']]);
    }
    case 'cutoff_save': {
        $day = (int)($_POST['cutoff_day'] ?? -1);
        if ($day < 0 || $day > 31) siErr('截止日必須介於 0~31');
        si_cutoff_save($db, $day, (string)($_SESSION['userName'] ?? ''));
        siOut(['cutoff_day' => si_cutoff_get($db), 'message' => $day > 0 ? "已設為每月 {$day} 日截止" : '已取消截止日設定']);
    }

    /* ── 未綁定客戶主檔的出貨對象：清單（依客戶名稱彙總）與快速綁定 ──────────
       出貨單上的客戶簡稱對不到客戶主檔（含別名）就會自成一組。同一個客戶名稱只要綁一次，
       往後同名稱的所有出貨／退貨一起歸到那家客戶，並回填 is_list.Client_id（只補空白，不動金額）。 */
    case 'unbound_list': {
        $months = (int)($_REQUEST['months'] ?? 12);
        $r = acc_ar_unbound($db, ['months' => $months]);
        siOut($r + ['customers' => acc_customer_options($db), 'can_bind' => $canAdmin]);
    }

    case 'unbound_bind': {   // 已在上方過 CSRF 與 shipping_admin 權限
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') siErr('必須用 POST', 405);
        $items = json_decode((string)($_POST['items'] ?? ''), true);
        if (!is_array($items) || !$items) siErr('沒有要綁定的項目');
        if (count($items) > 100) siErr('一次最多綁定 100 個客戶名稱');
        $done = 0; $filled = 0; $errs = [];
        foreach ($items as $it) {
            $alias = trim((string)($it['alias'] ?? ''));
            $cid   = strtoupper(trim((string)($it['customer_id'] ?? '')));
            if ($alias === '' || $cid === '') continue;
            $r = acc_customer_alias_bind($db, $alias, $cid, $sqUser);
            if ($r['success']) { $done++; $filled += (int)$r['filled']; }
            else $errs[] = $alias . '：' . $r['message'];
        }
        if (!$done && !$errs) siErr('沒有選到要綁定的客戶');
        siOut(['bound' => $done, 'filled' => $filled, 'errors' => $errs,
               'message' => "已綁定 {$done} 個客戶名稱" . ($filled ? "，回填 {$filled} 列出貨的客戶編號" : '')
                            . ($errs ? '；' . count($errs) . ' 筆未完成' : '')]);
    }

    /* ── 異常偵測：清單（分頁）與確認 ─────────────────────────── */
    case 'anomaly_list': {
        $p = siParseCommon($_REQUEST);
        $cur = oa_period_pick($p['year'], $p['gran'], $p['idx']);
        $onlyUnconfirmed = !isset($_REQUEST['all']) || !$_REQUEST['all'];
        $resolve = cqa_client_resolver($db);
        $rows = si_fetch_ship($db, $cur['start'], $cur['end'], ['sale_types' => si_sale_types_whitelist($db, $p['sale_types']), 'resolver' => $resolve]);
        $rows = array_values(array_filter($rows, function ($r) use ($onlyUnconfirmed) {
            return $r['anomaly'] && (!$onlyUnconfirmed || !$r['anomaly_confirmed']);
        }));
        usort($rows, function ($a, $b) { return strcmp($b['dt'], $a['dt']); });
        $page = max(1, (int)($_REQUEST['page'] ?? 1));
        $per  = max(10, min(200, (int)($_REQUEST['per'] ?? 50)));
        $total = count($rows);
        // 依出貨性質分組彙總（畫面上的分組報告，比逐筆看更快抓到「哪一種性質最常出問題」）
        $byType = [];
        foreach ($rows as $r) {
            $k = $r['st_name'];
            if (!isset($byType[$k])) $byType[$k] = ['name' => $k, 'count' => 0, 'amount' => 0.0];
            $byType[$k]['count']++; $byType[$k]['amount'] += $r['amount'];
        }
        siOut(['rows' => array_slice($rows, ($page - 1) * $per, $per), 'total' => $total,
               'page' => $page, 'per' => $per, 'by_type' => array_values($byType), 'period' => $cur,
               'csrf' => $_SESSION['si_csrf']]);
    }
    case 'anomaly_confirm': {
        $ids = json_decode((string)($_POST['ids'] ?? '[]'), true);
        if (!is_array($ids) || !$ids) siErr('請至少選擇一筆');
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $confirm = !empty($_POST['confirm']) ? 1 : 0;
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $db->prepare("UPDATE is_list SET anomaly_confirmed=? WHERE IS_id IN ($in)");
        $st->execute(array_merge([$confirm], $ids));
        siOut(['updated' => $st->rowCount(), 'confirm' => $confirm]);
    }

    /* ── 設定（KPI 提醒／移動平均監控）───────────────────────── */
    case 'settings_get': {
        siOut(['settings' => si_settings($db), 'defaults' => si_settings_default(), 'canAdmin' => $canAdmin ? 1 : 0, 'csrf' => $_SESSION['si_csrf']]);
    }
    case 'settings_save': {
        $in = json_decode((string)($_POST['settings'] ?? '{}'), true);
        if (!is_array($in)) siErr('設定格式不正確');
        $sv = si_settings_save($db, $in, (string)($_SESSION['userName'] ?? ''));
        if (empty($sv['ok'])) siErr(implode("\n", $sv['errors']), 400, ['errors' => $sv['errors']]);
        siOut(['settings' => $sv['settings']]);
    }
    case 'ma_preview': {
        $opt = [];
        foreach (['months', 'consecutive'] as $k) if (isset($_REQUEST[$k]) && $_REQUEST[$k] !== '') $opt[$k] = (int)$_REQUEST[$k];
        $opt['show'] = 18;
        siOut(['ma' => si_moving_avg($db, $opt)]);
    }

    /* 收通知的人員候選：一律走全站共用 people_lib */
    case 'users': {
        require_once $document_root . '/EGsystem/src/common/people_lib.php';
        $list = [];
        foreach (eg_people_list($db, ['multi_dept' => true]) as $p2) {
            $list[] = ['id' => (int)$p2['id'], 'name' => (string)($p2['user_cname'] ?: $p2['user_uname']),
                       'dept' => (string)($p2['dept_name'] ?? ''), 'post' => (string)($p2['position_name'] ?? '')];
        }
        siOut(['users' => $list]);
    }

    /* ── 客戶季度分析（唯一實作 client_quarter_lib.php，本頁只是薄包裝）─
       契約與 Shipping_Analysis_new.php 的 cq_quarters/cq_growth 完全相同，
       方便日後兩頁互相參照；計算一律呼叫同一支共用庫，不在這裡另算一次。 */
    case 'cq_quarters':
    case 'cq_growth': {
        $ob = $_REQUEST['order_basis'] ?? 'delivery';
        $qb = $_REQUEST['q_basis'] ?? 'billing';
        $nowY = (int)date('Y');
        $saleTypes = si_sale_types_whitelist($db, $_REQUEST['sale_types'] ?? []);

        if ($action === 'cq_quarters') {
            $yTo = max(2000, min(2100, (int)($_REQUEST['year'] ?? $nowY)));
            $back = max(0, min(4, (int)($_REQUEST['years_back'] ?? 1)));
            $yFrom = $yTo - $back;
            $d = cqa_quarter_rows($db, ['year_from' => $yFrom, 'year_to' => $yTo, 'order_basis' => $ob, 'q_basis' => $qb, 'sale_types' => $saleTypes]);
            $clients = [];
            foreach ($d['clients'] as $k => $c) {
                $q = [];
                foreach ($c['q'] as $qk => $v) {
                    $q[$qk] = ['ship' => round($v['ship']), 'ret' => round($v['ret']), 'ord' => round($v['ord']),
                               'net' => round($v['net']), 'ship_qty' => round($v['ship_qty'], 2), 'ret_qty' => round($v['ret_qty'], 2),
                               'ship_cnt' => $v['ship_cnt'], 'ret_cnt' => $v['ret_cnt'], 'ord_cnt' => $v['ord_cnt']];
                }
                $clients[] = ['key' => $k, 'name' => $c['name'], 'cid' => $c['cid'], 'unmatched' => $c['unmatched'] ? 1 : 0,
                              'total' => ['ship' => round($c['total']['ship']), 'ret' => round($c['total']['ret']),
                                          'ord' => round($c['total']['ord']), 'net' => round($c['total']['net'])], 'q' => $q];
            }
            $prog = [];
            foreach ($d['quarters'] as $qk) {
                [$py, $pq] = cqa_qparse($qk);
                $pr = cqa_quarter_progress($db, $py, $pq, $qb, $d['meta']['cutoff']);
                $prog[$qk] = ['start' => $pr['start'], 'end' => $pr['end'], 'days_total' => $pr['days_total'],
                              'days_done' => $pr['days_done'], 'is_partial' => $pr['is_partial'] ? 1 : 0, 'is_future' => $pr['is_future'] ? 1 : 0];
            }
            siOut(['clients' => $clients, 'quarters' => $d['quarters'], 'progress' => $prog, 'order_quality' => $d['order_quality'], 'meta' => $d['meta']]);
        }
        $g = cqa_growth($db, ['year' => (int)($_REQUEST['year'] ?? $nowY), 'q' => (int)($_REQUEST['q'] ?? 1),
                              'compare' => $_REQUEST['compare'] ?? 'yoy', 'metric' => $_REQUEST['metric'] ?? 'net',
                              'min_amt' => (float)($_REQUEST['min_amt'] ?? 50000),
                              'align' => !isset($_REQUEST['align']) || $_REQUEST['align'] === '1',
                              'order_basis' => $ob, 'q_basis' => $qb, 'sale_types' => $saleTypes]);
        foreach ($g['rows'] as &$gr) $gr['unmatched'] = $gr['unmatched'] ? 1 : 0;
        unset($gr);
        siOut($g);
    }

    default:
        siErr('無效的操作');
}
