<?php
/**
 * OrderFulfill_API.php — 訂單履約追蹤＋成本概估（views/Sales/Order_Fulfill.php）唯讀端點
 * 權限：追蹤＝訂單追蹤的 ot_analysis；成本與毛利（敏感）＝管理員或「訂單毛利分析」角色(order_profit)。
 * 全部即時推導、不寫入任何資料表，所以沒有 CSRF 寫入動作。
 */
$document_root = $_SERVER['DOCUMENT_ROOT'];
session_start();
require_once __DIR__ . '/../common/api_guard.php';
include_once $document_root . '/EGsystem/src/common/_config.php';
include_once $document_root . '/EGsystem/src/common/DBConnection.php';
include_once $document_root . '/EGsystem/src/common/role_features_helper.php';
include_once $document_root . '/EGsystem/src/common/order_fulfill_lib.php';

set_exception_handler(function ($e) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => '伺服器錯誤：' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
});
function ofOut(array $a = []) { header('Content-Type: application/json; charset=utf-8'); echo json_encode(array_merge(['ok' => true], $a), JSON_UNESCAPED_UNICODE); exit; }
function ofErr(string $m, int $c = 400) { header('Content-Type: application/json; charset=utf-8'); http_response_code($c); echo json_encode(['ok' => false, 'error' => $m], JSON_UNESCAPED_UNICODE); exit; }

$db = (new DBConnection())->getPDO();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$uid = (int)($_SESSION['id'] ?? 0);
if (!$uid) ofErr('未登入或連線已逾時，請重新登入', 401);

$feat    = rf_load_user_features_all($db, $uid);
$isAdmin = in_array('all', $feat, true);
$canView = $isAdmin || in_array('ot_analysis', $feat, true);
$canCost = $isAdmin || rf_has_module_role($db, $uid, 'order_profit');
if (!$canView) ofErr('您沒有檢視權限，請洽管理員於訂單追蹤的「角色設定」開通 ot_analysis', 403);

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$months = max(1, min(36, (int)($_GET['months'] ?? $_POST['months'] ?? 12)));
$opt = ['since' => date('Y-m-d', strtotime("-{$months} months"))];
// 輸出層篩選（不在載入時篩，否則會改變同料號的先來先扣結果）
$tagsRaw = (string)($_GET['tags'] ?? '');
$flt = [
    'client' => trim((string)($_GET['client'] ?? '')),
    'kw'     => trim((string)($_GET['kw'] ?? '')),
    'vendor' => trim((string)($_GET['vendor'] ?? '')),
    'tags'   => $tagsRaw === '' ? [] : array_slice(array_map('trim', explode(',', $tagsRaw)), 0, 40),
];

// 回前端的欄位（不外送內部暫存結構）
function ofSlim(array $g, bool $cost): array {
    $o = [
        'key' => $g['key'], 'oo' => $g['oo'], 'part' => $g['part'], 'part_id' => $g['part_id'], 'tags' => array_map(function ($k, $l) { return ['key' => $k, 'label' => $l]; }, array_keys($g['tags']), array_values($g['tags'])), 'client' => $g['client'], 'c_order' => $g['c_order'],
        'order_date' => $g['order_date'], 'dd' => $g['dd'], 'qty' => $g['qty'], 'process' => $g['process'],
        'status' => $g['status'], 'status_text' => $g['status_text'], 'shipped' => $g['shipped'], 'left' => $g['left'],
        'late_days' => $g['late_days'], 'soon' => $g['soon'], 'note' => $g['note'], 'split' => $g['split'],
        'lines' => array_map(function ($l) { return ['process' => $l['process'], 'qty' => $l['qty'], 'price' => $l['price'], 'rev' => $l['rev']]; }, $g['lines']),
    ];
    if ($cost) {
        $o += ['rev' => $g['rev'], 'no_price' => $g['no_price'], 'mat' => $g['mat'], 'out' => $g['out'], 'cost' => $g['cost'],
               'has_cost' => $g['has_cost'], 'profit' => $g['profit'], 'rate' => $g['rate'], 'final' => $g['final'], 'boms' => $g['boms'], 'steps' => $g['steps'], 'missing' => $g['missing'], 'steps_total' => $g['steps_total']];
    }
    return $o;
}

// 後端篩選／彙總／分頁（使用者 2026-12-22：預設每頁 10 筆，前端先載第一頁、背景載前後頁）
function ofFilterTrack(array $rows, string $f): array {
    return array_values(array_filter($rows, function ($g) use ($f) {
        if ($f === 'open') return $g['status'] !== 'done';
        if ($f === 'late') return $g['late_days'] > 0;
        if ($f === 'confirm') return $g['status'] === 'confirm';
        if ($f === 'soon') return !empty($g['soon']);
        if ($f === 'done') return $g['status'] === 'done';
        return true;
    }));
}
function ofFilterCost(array $rows, string $c): array {
    return array_values(array_filter($rows, function ($g) use ($c) {
        if ($c === 'final') return $g['final'] && $g['has_cost'];
        if ($c === 'nocost') return !$g['has_cost'];
        return true;
    }));
}
function ofAggPart(array $rows): array {
    $m = [];
    foreach ($rows as $g) {
        if (!$g['has_cost'] || !$g['final'] || !($g['rev'] > 0)) continue;
        $k = $g['part'] . '||' . $g['process'];
        if (!isset($m[$k])) $m[$k] = ['agg' => true, 'part' => $g['part'], 'part_id' => $g['part_id'], 'process' => $g['process'], 'client' => $g['client'], 'n' => 0, 'qty' => 0, 'rev' => 0, 'mat' => 0, 'out' => 0, 'cost' => 0];
        $a = &$m[$k]; $a['n']++; $a['qty'] += $g['qty']; $a['rev'] += $g['rev']; $a['mat'] += $g['mat']; $a['out'] += $g['out']; $a['cost'] += $g['cost'];
        if ($a['client'] !== $g['client']) $a['client'] = '（多個客戶）';
        unset($a);
    }
    $out = array_values($m);
    foreach ($out as &$a) { $a['profit'] = $a['rev'] - $a['cost']; $a['rate'] = $a['rev'] > 0 ? round($a['profit'] / $a['rev'] * 100, 1) : null; }
    unset($a);
    usort($out, function ($x, $y) { return $y['rev'] <=> $x['rev']; });
    return $out;
}
$page = max(1, (int)($_GET['page'] ?? 1));
$per  = (int)($_GET['per'] ?? 10);            // 0＝全部（匯出用）
if ($per < 0 || $per > 500) $per = 10;
function ofSlice(array $rows, int $page, int $per): array {
    $total = count($rows);
    if ($per === 0) return ['rows' => $rows, 'total' => $total, 'page' => 1, 'pages' => 1];
    $pages = max(1, (int)ceil($total / $per)); if ($page > $pages) $page = $pages;
    return ['rows' => array_slice($rows, ($page - 1) * $per, $per), 'total' => $total, 'page' => $page, 'pages' => $pages];
}

switch ($action) {
    case 'track': {
        $r = of_track($db, $opt);
        $base = of_filter_rows($r['rows'], array_diff_key($flt, ['tags' => 1]));      // 標籤選項不受標籤篩選影響
        $tagOpts = of_tag_opts($base);
        $rows = of_filter_rows($base, ['tags' => $flt['tags']]);
        $rows = ofFilterTrack($rows, (string)($_GET['status'] ?? 'open'));
        $sum = of_track_sum($rows) + ['unmatched_ship' => $r['sum']['unmatched_ship']];
        $sl = ofSlice($rows, $page, $per);
        $pad = ['mat'=>0,'out'=>0,'cost'=>0,'has_cost'=>false,'profit'=>null,'rate'=>null,'final'=>false,'boms'=>[]];
        ofOut(['rows' => array_map(function ($g) use ($pad) { return ofSlim($g + $pad, false); }, $sl['rows']),
               'total' => $sl['total'], 'page' => $sl['page'], 'pages' => $sl['pages'], 'sum' => $sum, 'tag_opts' => $tagOpts]);
    }
    case 'cost': {
        if (!$canCost) ofErr('成本與毛利屬敏感資料，請洽管理員開通「訂單毛利分析」角色', 403);
        $r = of_cost($db, $opt);
        $base = of_filter_rows($r['rows'], array_diff_key($flt, ['tags' => 1]));
        $tagOpts = of_tag_opts($base);
        $rows = of_filter_rows($base, ['tags' => $flt['tags']]);
        $rows = ofFilterCost($rows, (string)($_GET['costst'] ?? 'final'));
        $sum = of_cost_sum($rows) + ['unattr' => $r['sum']['unattr'], 'unattr_amt' => $r['sum']['unattr_amt']];
        if (($_GET['view'] ?? 'group') === 'part') {
            $sl = ofSlice(ofAggPart($rows), $page, $per);
            ofOut(['rows' => $sl['rows'], 'total' => $sl['total'], 'page' => $sl['page'], 'pages' => $sl['pages'], 'sum' => $sum, 'tag_opts' => $tagOpts]);
        }
        $sl = ofSlice($rows, $page, $per);
        ofOut(['rows' => array_map(function ($g) { return ofSlim($g, true); }, $sl['rows']),
               'total' => $sl['total'], 'page' => $sl['page'], 'pages' => $sl['pages'], 'sum' => $sum, 'tag_opts' => $tagOpts]);
    }
    case 'ships': {
        $key = (string)($_GET['key'] ?? '');
        $r = of_track($db, $opt + ['detail_key' => $key]);
        ofOut(['detail' => $r['detail'] ?? ['matched' => [], 'others' => []]]);
    }
    default: ofErr('無效的操作');
}
