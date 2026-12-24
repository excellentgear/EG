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
include_once $document_root . '/EGsystem/src/common/order_fulfill_inhouse_lib.php';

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
        'late_days' => $g['late_days'], 'soon' => $g['soon'], 'note' => $g['note'], 'split' => $g['split'], 'merged_set' => !empty($g['merged_set']), 'members' => $g['members'] ?? [],
        'lines' => array_map(function ($l) { return ['process' => $l['process'], 'qty' => $l['qty'], 'price' => $l['price'], 'rev' => $l['rev']]; }, $g['lines']),
    ];
    if ($cost) {
        $o += ['rev' => $g['rev'], 'no_price' => $g['no_price'], 'mat' => $g['mat'], 'out' => $g['out'], 'inh' => $g['inh'], 'inh_no' => $g['inh_no'], 'part_id' => $g['part_id'], 'cost' => $g['cost'],
               'has_cost' => $g['has_cost'], 'profit' => $g['profit'], 'rate' => $g['rate'], 'final' => $g['final'], 'boms' => $g['boms'], 'bom_info' => $g['bom_info'], 'steps' => $g['steps'], 'missing' => $g['missing'], 'steps_total' => $g['steps_total'],
               'n_inhouse' => count(array_filter($g['steps'], function ($x) { return $x['kind'] === 'inhouse' && empty($x['est']); }))];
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
/**
 * 整組／組合件合併（view=set）：同一張訂單(Order_oo)內，屬於同一個「整組」（主檔管理 d_setting_part_set）
 * 或同一個「組合件」（主件＋子件，d_setting_bom）的各料號合併成一列，金額與成本逐項加總。
 * 一個料號只歸入一組（成員多的優先）；湊不到 2 個以上的維持原列。
 * /pc 基準：組合件＝主件的數量（沒有主件就取成員最大量）；整組＝成員中最大的數量。
 */
function ofMergeSets(PDO $db, array $rows): array {
    $byOo = [];
    foreach ($rows as $i => $g) { if ($g['part_id'] > 0) $byOo[$g['oo']][$g['part_id']][] = $i; }
    $dids = []; foreach ($byOo as $m) foreach ($m as $d => $_) $dids[$d] = 1;
    if (!$dids) return $rows;
    $ids = array_keys($dids); $ph = implode(',', array_fill(0, count($ids), '?'));
    $setsOf = [];   // d_id => [set_id,...]
    $setName = [];
    try {
        $q = $db->prepare("SELECT i.set_id, i.d_id FROM d_setting_part_set_item i WHERE i.d_id IN ($ph) OR i.set_id IN (SELECT set_id FROM d_setting_part_set_item WHERE d_id IN ($ph))");
        $q->execute(array_merge($ids, $ids));
        $members = [];
        foreach ($q->fetchAll(PDO::FETCH_NUM) as $r) { $members[(int)$r[0]][(int)$r[1]] = 1; }
        foreach ($members as $sid => $m) foreach ($m as $d => $_) $setsOf[$d][] = $sid;
        $names = $db->query("SELECT set_id, set_name FROM d_setting_part_set")->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($members as $sid => $_) $setName[$sid] = ($names[$sid] ?? '') !== '' ? $names[$sid] : '整組#' . $sid;
    } catch (Throwable $e) { $members = []; }
    $kids = [];     // parent d_id => [child d_id,...]
    try {
        $q = $db->prepare("SELECT parent_d_id, child_d_id FROM d_setting_bom WHERE parent_d_id IN ($ph) OR child_d_id IN ($ph)");
        $q->execute(array_merge($ids, $ids));
        foreach ($q->fetchAll(PDO::FETCH_NUM) as $r) $kids[(int)$r[0]][(int)$r[1]] = 1;
    } catch (Throwable $e) {}
    $merged = []; $drop = [];
    foreach ($byOo as $oo => $parts) {
        $cand = [];
        foreach ($kids as $par => $ch) {
            $mem = array_values(array_filter(array_merge([$par], array_keys($ch)), function ($d) use ($parts) { return isset($parts[$d]); }));
            if (count($mem) >= 2) $cand[] = ['type' => '組合件', 'main' => isset($parts[$par]) ? $par : 0, 'mem' => $mem, 'label' => ''];
        }
        foreach ($members as $sid => $m) {
            $mem = array_values(array_filter(array_keys($m), function ($d) use ($parts) { return isset($parts[$d]); }));
            if (count($mem) >= 2) $cand[] = ['type' => '整組', 'main' => 0, 'mem' => $mem, 'label' => $setName[$sid]];
        }
        usort($cand, function ($a, $b) { return count($b['mem']) <=> count($a['mem']); });
        $used = [];
        foreach ($cand as $c) {
            $mem = array_values(array_filter($c['mem'], function ($d) use ($used) { return !isset($used[$d]); }));
            if (count($mem) < 2) continue;
            foreach ($mem as $d) $used[$d] = 1;
            $idx = []; foreach ($mem as $d) foreach ($parts[$d] as $i) $idx[] = $i;
            $first = $rows[$idx[0]];
            $m = $first;
            $m['set_type'] = $c['type'];
            $m['key'] = 'set|' . $oo . '|' . implode('-', $mem);
            $m['part'] = ($c['type'] === '組合件' ? '組合件 ' : '整組 ') . implode(' ＋ ', array_slice(array_map(function ($i) use ($rows) { return $rows[$i]['part']; }, $idx), 0, 3)) . (count($idx) > 3 ? ' …等 ' . count($idx) . ' 個' : '');
            $m['part_id'] = 0; $m['process'] = '';
            $m['mat'] = $m['out'] = $m['inh'] = $m['cost'] = $m['rev'] = 0; $m['missing'] = 0; $m['steps_total'] = 0; $m['inh_no'] = 0;
            $m['has_cost'] = true; $m['final'] = true; $m['no_price'] = false; $m['shipped'] = 0; $m['left'] = 0;
            $m['lines'] = []; $m['members'] = []; $m['steps'] = []; $m['boms'] = []; $m['bom_info'] = []; $m['tags'] = [];
            $qtyMain = null; $qtyMax = 0; $stRank = ['none' => 0, 'part' => 1, 'confirm' => 2, 'done' => 3]; $worst = null;
            foreach ($idx as $i) {
                $g = $rows[$i];
                foreach (['mat', 'out', 'inh', 'cost', 'rev', 'missing', 'steps_total', 'shipped', 'left'] as $f) $m[$f] += (float)($g[$f] ?? 0);
                $m['inh_no'] += (float)($g['inh_no'] ?? 0);
                if (!$g['has_cost']) $m['has_cost'] = false;
                if (!$g['final']) $m['final'] = false;
                if ($g['no_price']) $m['no_price'] = true;
                $m['tags'] += $g['tags'];
                $m['members'][] = ['key' => $g['key'], 'steps' => $g['steps'], 'boms' => $g['boms'], 'bom_info' => $g['bom_info'], 'part' => $g['part'], 'part_id' => $g['part_id'], 'process' => $g['process'], 'qty' => $g['qty'], 'rev' => $g['rev'], 'mat' => $g['mat'], 'out' => $g['out'], 'inh' => $g['inh'], 'inh_no' => $g['inh_no'], 'missing' => $g['missing'], 'steps_total' => $g['steps_total'], 'cost' => $g['cost'], 'has_cost' => $g['has_cost'], 'profit' => $g['profit'], 'rate' => $g['rate'], 'final' => $g['final'], 'no_price' => $g['no_price']];
                foreach (($g['steps'] ?? []) as $sx) { $sx['part'] = $g['part']; $sx['part_id'] = $g['part_id']; $sx['mqty'] = $g['qty']; $m['steps'][] = $sx; }
                foreach (($g['boms'] ?? []) as $bx) if (!in_array($bx, $m['boms'], true)) $m['boms'][] = $bx;
                foreach (($g['bom_info'] ?? []) as $bi) $m['bom_info'][] = $bi;
                $m['lines'][] = ['process' => $g['part'] . ($g['process'] !== '' ? '　' . $g['process'] : ''), 'qty' => $g['qty'], 'price' => $g['qty'] > 0 ? round($g['rev'] / $g['qty'], 2) : 0, 'rev' => $g['rev']];
                $qtyMax = max($qtyMax, $g['qty']);
                if ($c['main'] && $g['part_id'] === $c['main']) $qtyMain = $g['qty'];
                $r = $stRank[$g['status']] ?? 0;
                if ($worst === null || $r < $worst[0]) $worst = [$r, $g['status'], $g['status_text']];
                if (!empty($g['late_days']) && $g['late_days'] > ($m['late_days'] ?? 0)) $m['late_days'] = $g['late_days'];
            }
            $m['qty'] = $qtyMain ?? $qtyMax;
            if ($worst) { $m['status'] = $worst[1]; $m['status_text'] = $worst[2]; }
            $m['client'] = $first['client'];
            $m['note'] = $c['type'] . ($c['label'] !== '' ? '「' . $c['label'] . '」' : '') . '：' . count($idx) . ' 個料號合併計算，/pc 以 ' . ($qtyMain !== null ? '主件' : '成員最大') . '數量 ' . $m['qty'] . ' 為基準';
            $m['profit'] = $m['has_cost'] && $m['rev'] > 0 ? round($m['rev'] - $m['cost'], 2) : null;
            $m['rate'] = $m['profit'] !== null ? round($m['profit'] / $m['rev'] * 100, 1) : null;
            $m['split'] = true; $m['merged_set'] = true;
            $merged[$idx[0]] = $m; foreach ($idx as $i) $drop[$i] = 1;
        }
    }
    $out = [];
    foreach ($rows as $i => $g) {
        if (isset($merged[$i])) $out[] = $merged[$i];
        elseif (!isset($drop[$i])) $out[] = $g;
    }
    return $out;
}
function ofAggPart(array $rows): array {
    $m = [];
    foreach ($rows as $g) {
        if (!$g['has_cost'] || !$g['final'] || !($g['rev'] > 0)) continue;
        $k = $g['part'] . '||' . $g['process'];
        if (!isset($m[$k])) $m[$k] = ['agg' => true, 'part' => $g['part'], 'part_id' => $g['part_id'], 'process' => $g['process'], 'client' => $g['client'], 'n' => 0, 'qty' => 0, 'rev' => 0, 'mat' => 0, 'out' => 0, 'inh' => 0, 'cost' => 0];
        $a = &$m[$k]; $a['n']++; $a['qty'] += $g['qty']; $a['rev'] += $g['rev']; $a['mat'] += $g['mat']; $a['out'] += $g['out']; $a['inh'] += $g['inh']; $a['cost'] += $g['cost'];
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

// 計算結果快取（同一組期間共用 120 秒）：篩選、換頁、排序都只是在快取結果上再處理，不必每次重算全部訂單
function ofCache(string $name, string $since, callable $fn) {
    // 程式碼一改（計算邏輯變了）快取就自動失效
    $ver = (string)@filemtime(__DIR__ . '/../common/order_fulfill_lib.php') . '.' . (string)@filemtime(__DIR__ . '/../common/order_fulfill_inhouse_lib.php');
    // 訂單被新增／刪除／改狀態時也要即時反映：把訂單表的簡單指紋納入快取鍵
    $fp = '';
    try { $dbx = $GLOBALS['db'] ?? $GLOBALS['pdo'] ?? null; if ($dbx) $fp = implode(',', $dbx->query("SELECT COUNT(*), COALESCE(SUM(Order_id),0), COALESCE(SUM(COALESCE(Order_status,0)),0), COALESCE(SUM(Qty),0), COALESCE(SUM(unit_price),0), COALESCE(MAX(Modified_At),'') FROM order_track")->fetch(PDO::FETCH_NUM)); } catch (Throwable $e) {}
    $ver .= '|' . $fp;
    $f = sys_get_temp_dir() . '/of_cache_' . $name . '_' . md5($since . '|' . $ver) . '.ser';
    if (empty($_GET['nocache']) && is_file($f) && time() - filemtime($f) < 120) {
        $d = @unserialize((string)file_get_contents($f));
        if ($d !== false) return $d;
    }
    $d = $fn();
    @file_put_contents($f, serialize($d), LOCK_EX);
    return $d;
}
function ofRateFilter(array $rows, string $rf, float $lo, float $hi): array {
    if ($rf === '') return $rows;
    return array_values(array_filter($rows, function ($g) use ($rf, $lo, $hi) {
        $r = $g['rate'] ?? null; if ($r === null) return false;
        if ($rf === 'low') return $r < $lo;
        if ($rf === 'high') return $r > $hi;
        return $r < $lo || $r > $hi;
    }));
}
function ofSort(array $rows, string $sort): array {
    if ($sort === '' || $sort === 'oo') return $rows;
    usort($rows, function ($a, $b) use ($sort) {
        $ra = $a['rate'] ?? null; $rb = $b['rate'] ?? null; $pa = $a['profit'] ?? null; $pb = $b['profit'] ?? null;
        if ($sort === 'rate_asc' || $sort === 'rate_desc') {
            if ($ra === null && $rb === null) return 0; if ($ra === null) return 1; if ($rb === null) return -1;   // 無毛利率的永遠排最後
            return $sort === 'rate_asc' ? $ra <=> $rb : $rb <=> $ra;
        }
        if ($pa === null && $pb === null) return 0; if ($pa === null) return 1; if ($pb === null) return -1;
        return $sort === 'profit_asc' ? $pa <=> $pb : $pb <=> $pa;
    });
    return $rows;
}
/** 系統判定建議（規則式，非模型）：依「料號＋製程」彙總已出齊且有成本的訂單 */
function ofInsights(array $rows, float $lo, float $hi): array {
    $m = [];
    foreach ($rows as $g) {
        if (!$g['has_cost'] || !$g['final'] || !($g['rev'] > 0)) continue;
        $k = $g['part'] . '||' . $g['process'];
        if (!isset($m[$k])) $m[$k] = ['part' => $g['part'], 'process' => $g['process'], 'client' => $g['client'], 'n' => 0, 'rev' => 0, 'cost' => 0, 'steps' => 0, 'inh' => 0, 'miss' => 0, 'rates' => []];
        $a = &$m[$k]; $a['n']++; $a['rev'] += $g['rev']; $a['cost'] += $g['cost'];
        $a['steps'] += (int)$g['steps_total']; $a['miss'] += (int)$g['missing'];
        $a['inh'] += count(array_filter($g['steps'], function ($x) { return $x['kind'] === 'inhouse' && empty($x['est']); }));
        if ($g['rate'] !== null) $a['rates'][] = $g['rate'];
        unset($a);
    }
    $out = [];
    foreach ($m as $a) {
        $rate = $a['rev'] > 0 ? ($a['rev'] - $a['cost']) / $a['rev'] * 100 : null; if ($rate === null) continue;
        $rate = round($rate, 1);
        $share = $a['steps'] > 0 ? ($a['inh'] + $a['miss']) / $a['steps'] : 0;
        $base = ['part' => $a['part'], 'process' => $a['process'], 'client' => $a['client'], 'n' => $a['n'], 'rate' => $rate, 'rev' => round($a['rev'])];
        if ($rate < 0) {
            $out[] = $base + ['lv' => 3, 'title' => '虧損', 'text' => '外部成本已高於營收，毛利率 ' . $rate . '%。', 'advice' => '確認單價是否漏調、或外發價是否異常。'];
        } elseif ($rate < $lo) {
            $out[] = $base + ['lv' => 2, 'title' => '毛利率偏低', 'text' => '毛利率 ' . $rate . '% 低於下限 ' . $lo . '%（共 ' . $a['n'] . ' 張訂單）。' . ($share >= 0.4 ? '且仍有廠內／無金額製程未計入，實際可能更低。' : ''), 'advice' => '檢討報價或外發單價。'];
        } elseif ($share >= 0.4) {
            $out[] = $base + ['lv' => 2, 'title' => '隱形成本風險', 'text' => '毛利率 ' . $rate . '% 看起來不低，但製程中有 ' . ($a['inh'] + $a['miss']) . '/' . $a['steps'] . ' 道是廠內或無金額，這些成本沒有算進去。', 'advice' => '到「廠內製程計價」補上此料號廠內製程的單價，再看實際毛利。'];
        }
        if (count($a['rates']) >= 2 && (max($a['rates']) - min($a['rates'])) >= 25) {
            $out[] = $base + ['lv' => 1, 'title' => '毛利率不一致', 'text' => '同料號同製程不同訂單的毛利率差 ' . round(max($a['rates']) - min($a['rates'])) . ' 個百分點（' . min($a['rates']) . '% ～ ' . max($a['rates']) . '%）。', 'advice' => '檢查各張訂單的單價與外發價是否一致。'];
        }
    }
    usort($out, function ($x, $y) { return ($y['lv'] <=> $x['lv']) ?: ($y['rev'] <=> $x['rev']); });
    return array_slice($out, 0, 20);
}
$sortBy = (string)($_GET['sort'] ?? 'oo');
$rf = (string)($_GET['rf'] ?? '');
$rlo = (float)($_GET['rlo'] ?? 15); $rhi = (float)($_GET['rhi'] ?? 70);

switch ($action) {
    case 'track': {
        $r = ofCache('track', $opt['since'], function () use ($db, $opt) { return of_track($db, $opt); });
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
        $r = ofCache('cost', $opt['since'], function () use ($db, $opt) { return of_cost($db, $opt); });
        $base = of_filter_rows($r['rows'], array_diff_key($flt, ['tags' => 1]));
        $tagOpts = of_tag_opts($base);
        $rows = of_filter_rows($base, ['tags' => $flt['tags']]);
        $insights0 = null;
        if (($_GET['view'] ?? 'group') === 'set') { $insights0 = ofInsights(ofFilterCost($rows, (string)($_GET['costst'] ?? 'final')), $rlo, $rhi); $rows = ofMergeSets($db, $rows); }
        $rows = ofFilterCost($rows, (string)($_GET['costst'] ?? 'final'));
        $insights = $insights0 ?? ofInsights($rows, $rlo, $rhi);           // 建議不受毛利率篩選影響（才看得到偏低的）
        $rows = ofRateFilter($rows, $rf, $rlo, $rhi);
        $rows = ofSort($rows, $sortBy);
        $sum = of_cost_sum($rows) + ['unattr' => $r['sum']['unattr'], 'unattr_amt' => $r['sum']['unattr_amt']];
        if (($_GET['view'] ?? 'group') === 'part') {
            $agg = ofAggPart($rows);
            $agg = ofRateFilter($agg, $rf, $rlo, $rhi);
            $agg = ofSort($agg, $sortBy);
            $sl = ofSlice($agg, $page, $per);
            ofOut(['rows' => $sl['rows'], 'total' => $sl['total'], 'page' => $sl['page'], 'pages' => $sl['pages'], 'sum' => $sum, 'tag_opts' => $tagOpts, 'insights' => $insights]);
        }
        $sl = ofSlice($rows, $page, $per);
        ofOut(['rows' => array_map(function ($g) { return ofSlim($g, true); }, $sl['rows']),
               'total' => $sl['total'], 'page' => $sl['page'], 'pages' => $sl['pages'], 'sum' => $sum, 'tag_opts' => $tagOpts, 'insights' => $insights]);
    }
    case 'ships': {
        $key = (string)($_GET['key'] ?? '');
        $r = of_track($db, $opt + ['detail_key' => $key]);
        ofOut(['detail' => $r['detail'] ?? ['matched' => [], 'others' => []]]);
    }
    case 'inh_get': {      // 廠內製程計價設定畫面：現有設定、報工資料（去極值）、舊價候選、目前估價
        if (!$canCost) ofErr('沒有權限', 403);
        $partId = (int)($_GET['part_id'] ?? 0); $part = trim((string)($_GET['part'] ?? '')); $pno = (int)($_GET['pno'] ?? 0); $qty = (int)($_GET['qty'] ?? 0);
        if ($pno <= 0) ofErr('缺少製程');
        $rules = ofi_rules($db); $old = ofi_old_prices($db);
        $pn = $db->prepare("SELECT ProcessName FROM process_no WHERE ProcessNo = ?"); $pn->execute([$pno]); $pname = (string)$pn->fetchColumn();
        $rep = ofi_reports($db, $partId, $part, $pno);
        $cur = ofi_estimate($db, $rules, $old, $partId, $part, $pno, $qty);
        ofOut(['process' => $pname, 'part' => $part, 'rule_part' => $rules[$partId . '|' . $pno] ?? null, 'rule_default' => $rules['0|' . $pno] ?? null,
               'reports' => $rep['rows'], 'stat' => $rep['stat'], 'old' => array_slice($old[$part . '|' . $pno] ?? [], 0, 8),
               'gear' => ofi_gear_values($db, $partId), 'gear_fields' => ofi_gear_fields(), 'types' => ofi_process_types($db), 'tags' => array_map(function ($t) use ($db, $partId) { $v = ofi_tag_value($db, $partId, $t['key']); return $t + ['sum' => $v ? round($v['sum'], 4) : null, 'items' => $v ? $v['items'] : []]; }, ofi_tag_options($db)), 'current' => $cur]);
    }
    case 'inh_save': case 'inh_del': {
        if (!$canCost) ofErr('沒有權限', 403);
        if (empty($_SESSION['of_csrf']) || !hash_equals((string)$_SESSION['of_csrf'], (string)($_POST['csrf'] ?? ''))) ofErr('連線憑證失效，請重新整理頁面後再試 (CSRF)', 403);
        ofi_ensure($db);
        $scope = ($_POST['scope'] ?? 'part') === 'default' ? 'default' : 'part';
        $partId = $scope === 'default' ? 0 : (int)($_POST['part_id'] ?? 0);
        $pno = (int)($_POST['pno'] ?? 0);
        if ($pno <= 0) ofErr('缺少製程');
        if ($scope === 'part' && $partId <= 0) ofErr('此料號沒有綁定料號主檔，無法設定個別單價（可改設為此製程的預設）');
        if ($action === 'inh_del') {
            $db->prepare("DELETE FROM of_inhouse_price WHERE part_id = ? AND process_no = ?")->execute([$partId, $pno]);
        } else {
            $mode = (string)($_POST['mode'] ?? 'fixed');
            if (!in_array($mode, ['fixed', 'hourly', 'gear', 'mult', 'tag', 'tags'], true)) ofErr('設定方式不正確');
            $num = function ($k, $lo = 0, $hi = 10000000) { $v = trim((string)($_POST[$k] ?? '')); if ($v === '') return null; if (!is_numeric($v) || (float)$v < $lo || (float)$v > $hi) ofErr('欄位 ' . $k . ' 數值不正確'); return (float)$v; };
            $unit = $num('unit_price'); $hr = $num('hourly_rate'); $mpp = $num('minutes_per_pc'); $gb = $num('gear_base'); $gc = $num('gear_coef', -1000000, 1000000);
            $gf = (string)($_POST['gear_field'] ?? ''); if ($mode === 'gear' && !isset(ofi_gear_fields()[$gf])) ofErr('請選擇齒輪欄位');
            if ($mode === 'fixed' && $unit === null) ofErr('請輸入固定單價');
            if ($mode === 'hourly' && ($hr === null || $mpp === null)) ofErr('請輸入時薪與每顆加工分鐘');
            if ($mode === 'gear' && ($gb === null && $gc === null)) ofErr('請輸入基本價或係數');
            if ($mode === 'mult') {
                $tid = (int)($_POST['gear_field'] ?? 0);
                $chk = $db->prepare("SELECT COUNT(*) FROM process_type WHERE process_type_id = ?"); $chk->execute([$tid]);
                if ($tid <= 0 || !(int)$chk->fetchColumn()) ofErr('請選擇參照的製程大類');
                if ($gc === null || $gc <= 0 || $gc > 1000) ofErr('請輸入倍數（大於 0）');
                $gf = (string)$tid; $unit = null; $hr = null; $mpp = null; $gb = null;
            }
            if ($mode === 'tag') {
                $gf = (string)($_POST['gear_field'] ?? '');
                if (!in_array($gf, array_column(ofi_tag_options($db), 'key'), true)) ofErr('請選擇標籤');
                if ($gc === null || $gc <= 0 || $gc > 1000000) ofErr('請輸入倍數（大於 0）');
                $unit = null; $hr = null; $mpp = null; $gb = null;
            }
            $tagsJson = null;
            if ($mode === 'tags') {
                $okKeys = array_column(ofi_tag_options($db), 'key'); $lst = []; $seenK = [];
                foreach ((array)json_decode((string)($_POST['tags'] ?? '[]'), true) as $e) {
                    $k = (string)($e['key'] ?? ''); $c = (float)($e['k'] ?? 0);
                    if ($k === '') continue;
                    if (!in_array($k, $okKeys, true)) ofErr('標籤不正確');
                    if ($c <= 0 || $c > 1000000) ofErr('每個標籤都要輸入倍數（大於 0）');
                    if (isset($seenK[$k])) ofErr('同一個標籤不能重複');
                    $seenK[$k] = 1; $lst[] = ['key' => $k, 'k' => $c];
                }
                if (!$lst) ofErr('請至少設定一個標籤');
                $tagsJson = json_encode($lst, JSON_UNESCAPED_UNICODE); $unit = null; $hr = null; $mpp = null; $gf = ''; $gc = null;
            }
            $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 200);
            $db->prepare("INSERT INTO of_inhouse_price (part_id, process_no, mode, unit_price, hourly_rate, minutes_per_pc, gear_field, gear_base, gear_coef, note, updated_by, updated_at, tags_json)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW(),?)
                ON DUPLICATE KEY UPDATE mode=VALUES(mode), unit_price=VALUES(unit_price), hourly_rate=VALUES(hourly_rate), minutes_per_pc=VALUES(minutes_per_pc),
                    gear_field=VALUES(gear_field), gear_base=VALUES(gear_base), gear_coef=VALUES(gear_coef), note=VALUES(note), updated_by=VALUES(updated_by), updated_at=NOW(), tags_json=VALUES(tags_json)")
               ->execute([$partId, $pno, $mode, $unit, $hr, $mpp, in_array($mode, ['gear', 'mult', 'tag'], true) ? $gf : null, $gb, $gc, $note, $uid, $tagsJson]);
        }
        foreach (glob(sys_get_temp_dir() . '/of_cache_cost_*.ser') ?: [] as $f) @unlink($f);     // 設定改了，成本快取作廢
        ofOut(['saved' => true]);
    }
    case 'inh_maker_get': {     // 廠內製程自動帶入廠商：設定清單（?pno=製程編號 則只回該製程對應的廠商）
        if (!$canCost) ofErr('沒有權限', 403);
        $st = $db->prepare("SELECT param_value FROM system_parameters WHERE param_group='ORDER_FULFILL' AND param_key='inh_maker_map' LIMIT 1");
        $st->execute(); $v = json_decode((string)$st->fetchColumn(), true); if (!is_array($v)) $v = [];
        $nm = $db->query("SELECT maker_id_no, maker_id FROM maker_list")->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($v as &$e) $e['maker_name'] = $nm[$e['maker_id_no']] ?? '';
        unset($e);
        if (isset($_GET['pno'])) {
            $pn = (int)$_GET['pno']; $hit = null;
            foreach ($v as $e) if (in_array($pn, array_map('intval', $e['process_nos'] ?? []), true) && $e['maker_name'] !== '') { $hit = ['maker_id_no' => $e['maker_id_no'], 'maker_name' => $e['maker_name']]; break; }
            ofOut(['hit' => $hit]);
        }
        $pl = $db->query("SELECT ProcessNo, ProcessName FROM process_no ORDER BY ProcessNo")->fetchAll(PDO::FETCH_ASSOC);
        ofOut(['map' => $v, 'is_admin' => $isAdmin, 'processes' => $pl]);
    }
    case 'inh_maker_save': {
        if (!$isAdmin) ofErr('只有管理員可以設定', 403);
        if (empty($_SESSION['of_csrf']) || !hash_equals((string)$_SESSION['of_csrf'], (string)($_POST['csrf'] ?? ''))) ofErr('連線憑證失效，請重新整理頁面後再試 (CSRF)', 403);
        $in = json_decode((string)($_POST['map'] ?? '[]'), true); if (!is_array($in)) ofErr('資料格式錯誤');
        $out = []; $seen = [];
        foreach ($in as $e) {
            $mid = trim((string)($e['maker_id_no'] ?? '')); $ps = [];
            foreach ((array)($e['process_nos'] ?? []) as $p) { $p = (int)$p; if ($p > 0) $ps[$p] = $p; }
            if ($mid === '' && !$ps) continue;
            if ($mid === '' || !$ps) ofErr('每一列都要選廠商並填至少一個製程編號');
            $c = $db->prepare("SELECT COUNT(*) FROM maker_list WHERE maker_id_no = ?"); $c->execute([$mid]);
            if (!(int)$c->fetchColumn()) ofErr('廠商 ' . $mid . ' 不在廠商主檔內，請從清單挑選');
            foreach ($ps as $p) { if (isset($seen[$p])) ofErr('製程編號 ' . $p . ' 重複設定在不同廠商'); $seen[$p] = 1; }
            $out[] = ['maker_id_no' => $mid, 'process_nos' => array_values($ps)];
        }
        $json = json_encode($out, JSON_UNESCAPED_UNICODE);
        $ex = $db->prepare("SELECT id FROM system_parameters WHERE param_group='ORDER_FULFILL' AND param_key='inh_maker_map' LIMIT 1"); $ex->execute(); $id = $ex->fetchColumn();
        if ($id) $db->prepare("UPDATE system_parameters SET param_value=?, updated_by=? WHERE id=?")->execute([$json, (string)$uid, $id]);
        else $db->prepare("INSERT INTO system_parameters (param_group, param_key, param_value, description, updated_by) VALUES ('ORDER_FULFILL','inh_maker_map',?,'廠內製程自動帶入廠商',?)")->execute([$json, (string)$uid]);
        ofOut(['saved' => true]);
    }
    case 'set_maker': {     // 已結案 BOM 的製程廠商更正（供後續成本判定與計算）；只准改已結案(processing_state=1)的製令
        if (!$canCost) ofErr('沒有權限', 403);
        if (empty($_SESSION['of_csrf']) || !hash_equals((string)$_SESSION['of_csrf'], (string)($_POST['csrf'] ?? ''))) ofErr('連線憑證失效，請重新整理頁面後再試 (CSRF)', 403);
        $fid = (int)($_POST['fid'] ?? 0); $mid = trim((string)($_POST['maker_id_no'] ?? ''));
        if ($fid <= 0) ofErr('缺少製程');
        $st = $db->prepare("SELECT bi.bom, bi.bom_sn, bi.maker_id_no, bi.maker_id, b.processing_state FROM bom_ing bi JOIN bom b ON b.bom = bi.bom WHERE bi.bom_ing_fid = ?");
        $st->execute([$fid]); $cur = $st->fetch(PDO::FETCH_ASSOC);
        if (!$cur) ofErr('找不到這道製程');
        $okClosed = ((string)$cur['processing_state'] === '1');
        if (!$okClosed) {      // ERP 沒結案，但所屬訂單已出齊／結案者也可改（與畫面同一份判定）
            $r = ofCache('cost', $opt['since'], function () use ($db, $opt) { return of_cost($db, $opt); });
            foreach ($r['rows'] as $g) { foreach ($g['bom_info'] as $bi) { if ($bi['bom'] === $cur['bom'] && !empty($bi['closed'])) { $okClosed = true; break 2; } } }
        }
        if (!$okClosed) ofErr('這張製令尚未結案，請到 BOM 總表修改廠商');
        $newNo = null; $newName = null;
        if ($mid !== '') {
            $m = $db->prepare("SELECT maker_id_no, maker_id FROM maker_list WHERE maker_id_no = ?"); $m->execute([$mid]); $mk = $m->fetch(PDO::FETCH_ASSOC);
            if (!$mk) ofErr('廠商不在廠商主檔內，請從清單挑選');
            $newNo = $mk['maker_id_no']; $newName = $mk['maker_id'];
        }
        if ((string)$cur['maker_id_no'] === (string)$newNo) ofErr('廠商沒有變更');
        $db->prepare("UPDATE bom_ing SET maker_id_no = ?, maker_id = ?, Modified_At = NOW() WHERE bom_ing_fid = ?")->execute([$newNo, $newName, $fid]);
        try {
            $who = $db->prepare("SELECT user_cname FROM `user` WHERE id = ?"); $who->execute([$uid]);
            $db->prepare("INSERT INTO audit_log (action_type, target_type, target_id, target_name, changes, user_id, operator) VALUES (?,?,?,?,?,?,?)")
               ->execute(['update', 'bom_ing_maker', (string)$fid, $cur['bom'] . ' 第' . $cur['bom_sn'] . '站', '廠商 ' . ($cur['maker_id'] ?: '（未指定）') . ' → ' . ($newName ?: '（未指定）') . '（已結案BOM，履約與成本頁更正）', $uid, (string)$who->fetchColumn()]);
        } catch (Throwable $e) { error_log('OrderFulfill set_maker audit: ' . $e->getMessage()); }
        foreach (glob(sys_get_temp_dir() . '/of_cache_*.ser') ?: [] as $f) @unlink($f);
        ofOut(['saved' => true, 'maker' => $newName]);
    }
    default: ofErr('無效的操作');
}
