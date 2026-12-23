<?php
/**
 * bonus_calc_lib.php — 獎金制度試算（views/GM/bonus_calc.php）資料與設定唯一實作
 * 建立：2026-12-22（使用者交辦，規格書「獎金制度計算邏輯規格書」）
 *
 * 分工：
 *   本檔只負責「從系統撈事實」與「存取設定」——營業額（訂單金額或出貨金額、單一／全製分類）、
 *   外包金額（製程移轉單）、各製程報工率與品管未檢驗率、各單位建議人員與機台操作。
 *   獎金公式本身（提撥率、上限、積分、削弱）全部在前端即時重算（拉桿要立刻看到結果），
 *   公式與規格書逐條對應，寫在 bonus_calc.php 的 compute()。
 *
 * 口徑重點：
 *   ①營業額可選「訂單金額」或「出貨金額」。訂單金額再選日期基準＝接單日或出貨日；
 *     出貨日基準下一張訂單算在「最早一筆已綁定出貨」的日期（與訂單分析 oa_actual_ship_dates 同口徑），
 *     出貨尚未綁定訂單的筆數無法判斷屬於哪張訂單，只回報筆數與金額供使用者知道缺多少。
 *   ②排除暫停／取消（order_track.Order_status＝6，可在設定增加其他狀態）。
 *   ③單一／全製分類：管理員自訂的關鍵字規則優先（可指定到製程），沒命中再用訂單分析既有的
 *     全製／單製關鍵字規則（oa_proc_class，兩邊共用一份，不另訂一套），都不明就用預設類別。
 *   ④外包金額＝製程移轉單（bom_ing_transfer_log）中，移出方不是廠內加工廠商（maker_list.internal≠1）的 process_amount 合計，
 *     與製程移轉一覽表（Transfer_Log_Analysis.php）同一張表。
 *   ⑤報工率與缺漏判定與「機台與人員效率分析」（Machine_Person_Efficiency.php）同一套：
 *     有移轉單或有 QC 檢驗的廠內站別，若沒有任何報工＝缺報工；有移轉單卻沒有 QC 檢驗＝缺 QC。
 */
require_once __DIR__ . '/order_analysis_lib.php';
require_once __DIR__ . '/people_lib.php';
require_once __DIR__ . '/order_as_tag_lib.php';   // 稽核製程標籤（AS 認定）：全單一／全製分類的第一依據

const BC_GROUP = 'BONUS_CALC';

/* ───────────────────────── 設定存取 ───────────────────────── */
function bc_param_get(PDO $db, string $key, $default = null)
{
    try {
        $st = $db->prepare("SELECT param_value FROM system_parameters WHERE param_group=? AND param_key=? LIMIT 1");
        $st->execute([BC_GROUP, $key]);
        $v = $st->fetchColumn();
        if ($v === false || $v === null || $v === '') return $default;
        $d = json_decode((string)$v, true);
        return $d === null ? $default : $d;
    } catch (Throwable $e) { return $default; }
}
function bc_param_save(PDO $db, string $key, $val, string $by = ''): void
{
    $json = json_encode($val, JSON_UNESCAPED_UNICODE);
    $st = $db->prepare("SELECT id FROM system_parameters WHERE param_group=? AND param_key=? LIMIT 1");
    $st->execute([BC_GROUP, $key]);
    $rid = $st->fetchColumn();
    if ($rid) {
        $db->prepare("UPDATE system_parameters SET param_value=?, updated_by=?, updated_at=NOW() WHERE id=?")->execute([$json, $by, $rid]);
    } else {
        $db->prepare("INSERT INTO system_parameters (param_group,param_key,param_value,description,updated_by,updated_at) VALUES (?,?,?,?,?,NOW())")
           ->execute([BC_GROUP, $key, $json, '獎金制度試算：' . $key, $by]);
    }
}

/** 單位預設（11 個直接製程＋10 個間接部門）。ptypes＝製程大類 id、pnos＝個別製程代號、dept_ids＝間接部門 id。 */
function bc_default_units(): array
{
    $d = function ($id, $name, $pt, $kw, $pno = [], $mt = null) {
        return ['id' => $id, 'kind' => 'direct', 'name' => $name, 'ptypes' => $pt, 'pnos' => $pno,
                'mtypes' => $mt ?? $pt, 'kw' => $kw, 'share_s' => 9, 'share_f' => 9, 'cap' => 150,
                'proc_mult' => 1, 'rate' => null, 'weaken' => 1];
    };
    $i = function ($id, $name, $dept, $qc = 0) {
        return ['id' => $id, 'kind' => 'indirect', 'name' => $name, 'dept_ids' => $dept, 'share_s' => 10, 'share_f' => 10,
                'cap' => 150, 'qc' => $qc, 'rate' => null];
    };
    return [
        $d('d_gy', '齒研', [12], '齒研'),
        $d('d_cc', '插齒', [5], '插齒'),
        $d('d_gc', '滾齒', [4], '滾齒|滾切'),
        $d('d_lc', '車床', [1], '車'),
        $d('d_xc', '銑床', [2], '銑'),
        $d('d_xg', '線割', [8], '線割'),
        $d('d_ky', '孔研', [9], '孔研'),
        $d('d_py', '平研', [10], '平研'),
        $d('d_wy', '中心孔研+外研', [11], '外研|中心孔'),
        $d('d_fd', '放電', [], '放電', [13], [189]),
        array_merge($d('d_bz', '包裝', [16], '包裝'), ['weaken' => 0]),  // 包裝不走報工系統，預設不套用報工削弱
        $i('i_sg', '生管', [6]),
        $i('i_yw', '業務', [12]),
        $i('i_sj', '司機', []),
        $i('i_pg', '品管', [2, 3], 1),
        $i('i_js', '技術', [1]),
        $i('i_gl', '管理', [13]),
        $i('i_cg', '採購', [7]),
        $i('i_cb', '倉管', [8]),
        $i('i_wg', '文管', [14]),
        $i('i_zj', '總經理室', [15]),
    ];
}

function bc_default_config(): array
{
    $titles = [
        ['董事長', 250], ['總經理', 200], ['廠長', 160], ['負責人', 150], ['經理', 140], ['副理', 120], ['課長', 110],
        ['副課長', 100], ['組長', 90], ['副組長', 80], ['組員', 60], ['助理', 50], ['工程師', 50], ['助理工程師', 40], ['司機', 60], ['會計', 70],
    ];
    return [
        'rev_source'    => 'order',          // order 訂單金額／ship 出貨金額
        'date_basis'    => 'order_date',     // 訂單金額時：order_date 接單日／ship_date 出貨日
        'default_class' => 'single',         // 判斷不出來的訂單歸哪一類
        'use_oa_rules'  => 1,                // 是否沿用訂單分析的全製／單製關鍵字規則
        'excl_status'   => [6],              // 排除的訂單狀態（6＝暫停/取消）
        'astag_map'     => [],               // {tagid:scope → {cls(single|full|skip),unit}} 稽核製程標籤的歸類覆寫
        'tag_over'      => [],               // {加工項目全文: {cls,unit}} 逐項覆寫（優先於關鍵字規則）
        'class_rules'   => [],               // [{kw,cls(single|full),unit}]
        'rev_override'  => ['on' => 0, 'single' => 0, 'full' => 0],
        'out_override'  => ['on' => 0, 'amount' => 0],
        'rate_s' => 3.0, 'rate_f' => 1.0,    // 提撥率 %
        'direct_s' => 70, 'direct_f' => 30,  // 直接人員分配比 %
        'cap_s' => 5.0, 'cap_f' => 3.0, 'cap_total' => 3.5,
        'deduct_out' => 0, 'deduct_cost' => 0, 'cost' => 0, 'deduct_ret' => 0, 'deduct_allow' => 0,
        'boost' => ['over_pct' => 10, 'add_pool' => 2, 'plant_pct' => 50, 'add_rate' => 0.5],
        'qc_weaken' => 1,                    // 品管單位是否套用未檢驗削弱
        'weaken_direct' => 1,                // 直接製程是否套用報工率削弱
        'titles' => array_map(fn($t) => ['name' => $t[0], 'score' => $t[1], 'part' => 0.5], $titles),
        'skills' => ['solo' => 20, 'fault' => 5, 'minor' => 3, 'setup' => 5, 'load' => 2],
        'machine_mult' => new stdClass(),    // {machine_id: 倍數}
        'qa_ded' => ['on' => 0, 'base_n' => 100, 'max_pct' => 50, 'mode' => 'sum', 'default_pct' => 0, 'cause' => [], 'opt' => []],  // 異常扣積分設定
        'machine_skill' => new stdClass(),   // {machine_id: [可勾選的技能key]}（未設＝全部可勾）
        'machine_ov' => new stdClass(),      // {machine_id: {excl:0|1, unit:單位id}} 機台排除／改歸其他製程
        'abilities' => [['id' => 'a1', 'name' => '堆高機', 'score' => 5, 'units' => [], 'ratios' => ['guide' => 100, 'operate' => 70, 'cert' => 50, 'can' => 30]]],
        'units'  => bc_default_units(),
        'assigns' => [],                     // 人員配置（含自動建議後被使用者確認的）
        'removed' => [],                     // 使用者移除的自動建議 key
    ];
}

/** 職稱清單一律取自「部門與職稱設定」(position 表，排除 id 99)；已設定過的積分／兼任倍數依名稱保留，新職稱用預設分或 60 分 */
function bc_sync_titles(PDO $db, array $cfg): array
{
    try {
        $rows = $db->query("SELECT id, name, sort_order FROM position WHERE id <> 99 ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return $cfg; }
    if (!$rows) return $cfg;
    $old = [];
    foreach ((array)($cfg['titles'] ?? []) as $t) $old[$t['name']] = $t;
    $defs = [];
    foreach (bc_default_config()['titles'] as $t) $defs[$t['name']] = $t;
    $new = []; $seen = [];
    foreach ($rows as $r) {
        $n = trim((string)$r['name']);
        if ($n === '' || isset($seen[$n])) continue;
        $seen[$n] = 1;
        $b = $old[$n] ?? ($defs[$n] ?? ['score' => 60, 'part' => 0.5]);
        $fov = !empty($old[$n]['free_ov']) ? 1 : 0;
        $new[] = ['name' => $n, 'score' => (int)$b['score'], 'part' => (float)$b['part'], 'pos_id' => (int)$r['id'], 'free_ov' => $fov, 'free_base' => ((int)$r['sort_order'] >= 90 || (int)$r['id'] >= 90) ? 1 : 0, 'free' => ((int)$r['sort_order'] >= 90 || (int)$r['id'] >= 90 || $fov) ? 1 : 0];
    }
    // 防呆：職稱順序越上面，基本積分不可低於下面的（職稱序號／ID ≥ 90 不受此限）
    $prev = null;
    foreach ($new as &$t) {
        if ($t['free']) continue;
        if ($prev !== null && $t['score'] > $prev) $t['score'] = $prev;
        $prev = $t['score'];
    }
    unset($t);
    $cfg['titles'] = $new;
    return $cfg;
}

/** 單位固定帶入「製程大類（直接）」與「部門（間接）」；系統新帶入的預設為排除，管理員可改為使用 */
function bc_sync_units(PDO $db, array $cfg): array
{
    try {
        $pts = $db->query("SELECT process_type_id id, process_type name FROM process_type WHERE is_active=1 ORDER BY sort_order, process_type_id")->fetchAll(PDO::FETCH_ASSOC);
        $dps = $db->query("SELECT id, name FROM department ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return $cfg; }
    $cp = []; $cd = []; $have = [];
    foreach ($cfg['units'] as $u) {
        $have[$u['id']] = 1;
        foreach ((array)($u['ptypes'] ?? []) as $x) $cp[(int)$x] = 1;
        foreach ((array)($u['mtypes'] ?? []) as $x) $cp[(int)$x] = 1;
        foreach ((array)($u['dept_ids'] ?? []) as $x) $cd[(int)$x] = 1;
    }
    foreach ($pts as $p) {
        $id = 'p_' . (int)$p['id'];
        if (isset($cp[(int)$p['id']]) || isset($have[$id])) continue;
        $cfg['units'][] = ['id' => $id, 'kind' => 'direct', 'name' => (string)$p['name'], 'ptypes' => [(int)$p['id']], 'pnos' => [], 'mtypes' => [(int)$p['id']],
            'kw' => '', 'share_s' => 0, 'share_f' => 0, 'cap' => 150, 'proc_mult' => 1, 'rate' => null, 'weaken' => 1, 'excl' => 1, 'auto_s' => 1];
    }
    foreach ($dps as $d) {
        $id = 'dp_' . (int)$d['id'];
        if (isset($cd[(int)$d['id']]) || isset($have[$id])) continue;
        $cfg['units'][] = ['id' => $id, 'kind' => 'indirect', 'name' => (string)$d['name'], 'dept_ids' => [(int)$d['id']],
            'share_s' => 0, 'share_f' => 0, 'cap' => 150, 'qc' => 0, 'rate' => null, 'excl' => 1];
    }
    return $cfg;
}

function bc_config(PDO $db): array
{
    $def = bc_default_config();
    $saved = bc_param_get($db, 'config', null);
    if (!is_array($saved)) return bc_sync_units($db, bc_sync_titles($db, $def));
    foreach ($def as $k => $v) {
        if (!array_key_exists($k, $saved)) $saved[$k] = $v;
    }
    // 新版預設單位若使用者尚未擁有（日後新增單位）就補進去，不動既有的
    $have = [];
    foreach ($saved['units'] as $u) $have[$u['id']] = 1;
    foreach ($def['units'] as $u) if (!isset($have[$u['id']])) $saved['units'][] = $u;
    return bc_sync_units($db, bc_sync_titles($db, $saved));
}

/** 把前端送來的設定正規化（型別、範圍、長度），不信任前端。 */
function bc_config_sanitize(array $in): array
{
    $def = bc_default_config();
    $num = function ($v, $min, $max, $d) { return is_numeric($v) ? max($min, min($max, (float)$v)) : $d; };
    $str = fn($v, $n = 40) => mb_substr(trim((string)$v), 0, $n, 'UTF-8');
    $o = $def;
    $o['rev_source']    = in_array($in['rev_source'] ?? '', ['order', 'ship'], true) ? $in['rev_source'] : 'order';
    $o['date_basis']    = in_array($in['date_basis'] ?? '', ['order_date', 'ship_date'], true) ? $in['date_basis'] : 'order_date';
    $o['default_class'] = in_array($in['default_class'] ?? '', ['single', 'full'], true) ? $in['default_class'] : 'single';
    $o['use_oa_rules']  = !empty($in['use_oa_rules']) ? 1 : 0;
    $o['excl_status']   = array_values(array_unique(array_map('intval', (array)($in['excl_status'] ?? [6]))));
    $rules = [];
    foreach ((array)($in['class_rules'] ?? []) as $r) {
        $kw = $str($r['kw'] ?? '', 120);
        if ($kw === '') continue;
        $rules[] = ['kw' => $kw, 'ex' => $str($r['ex'] ?? '', 120), 'cls' => (($r['cls'] ?? '') === 'full') ? 'full' : 'single', 'unit' => $str($r['unit'] ?? '', 20)];
    }
    $o['class_rules'] = array_slice($rules, 0, 60);
    $am = [];
    foreach ((array)($in['astag_map'] ?? []) as $k => $v) {
        if (!preg_match('/^\d+:[a-z]+$/', (string)$k) || !is_array($v)) continue;
        $c = in_array($v['cls'] ?? '', ['single', 'full', 'skip'], true) ? $v['cls'] : '';
        if ($c === '') continue;
        $am[(string)$k] = ['cls' => $c, 'unit' => $str($v['unit'] ?? '', 20)];
    }
    $o['astag_map'] = $am ?: new stdClass();
    $to = []; $cnt = 0;
    foreach ((array)($in['tag_over'] ?? []) as $k => $v) {
        $k = trim((string)$k);
        if ($k === '' || !is_array($v) || ++$cnt > 400) continue;
        $to[mb_substr($k, 0, 200, 'UTF-8')] = ['cls' => (($v['cls'] ?? '') === 'full') ? 'full' : 'single', 'unit' => $str($v['unit'] ?? '', 20)];
    }
    $o['tag_over'] = $to ?: new stdClass();
    $o['rev_override'] = ['on' => !empty($in['rev_override']['on']) ? 1 : 0,
        'single' => $num($in['rev_override']['single'] ?? 0, 0, 1e10, 0), 'full' => $num($in['rev_override']['full'] ?? 0, 0, 1e10, 0)];
    $o['out_override'] = ['on' => !empty($in['out_override']['on']) ? 1 : 0, 'amount' => $num($in['out_override']['amount'] ?? 0, 0, 1e10, 0)];
    foreach (['rate_s' => [0, 10], 'rate_f' => [0, 10], 'cap_s' => [0, 10], 'cap_f' => [0, 10], 'cap_total' => [0, 10]] as $k => $r) {
        $o[$k] = $num($in[$k] ?? $def[$k], $r[0], $r[1], $def[$k]);
    }
    foreach (['direct_s', 'direct_f'] as $k) $o[$k] = $num($in[$k] ?? $def[$k], 0, 100, $def[$k]);
    foreach (['deduct_out', 'deduct_cost', 'deduct_ret', 'deduct_allow', 'qc_weaken', 'weaken_direct'] as $k) $o[$k] = !empty($in[$k]) ? 1 : 0;
    $o['cost'] = $num($in['cost'] ?? 0, 0, 1e10, 0);
    $b = (array)($in['boost'] ?? []);
    $o['boost'] = ['over_pct' => $num($b['over_pct'] ?? 10, 0.1, 1000, 10), 'add_pool' => $num($b['add_pool'] ?? 2, 0, 100, 2),
                   'plant_pct' => $num($b['plant_pct'] ?? 50, 0, 100, 50), 'add_rate' => $num($b['add_rate'] ?? 0.5, 0, 10, 0.5)];
    $titles = [];
    foreach ((array)($in['titles'] ?? []) as $t) {
        $n = $str($t['name'] ?? '', 20);
        if ($n === '') continue;
        $titles[] = ['name' => $n, 'score' => (int)$num($t['score'] ?? 0, 0, 100000, 0), 'part' => $num($t['part'] ?? 0.5, 0, 1, 0.5), 'free_ov' => !empty($t['free_ov']) ? 1 : 0];
    }
    $o['titles'] = $titles ?: $def['titles'];
    $sk = (array)($in['skills'] ?? []);
    foreach (['solo', 'fault', 'minor', 'setup', 'load'] as $k) $o['skills'][$k] = $num($sk[$k] ?? $def['skills'][$k], 0, 100000, $def['skills'][$k]);
    $mm = [];
    foreach ((array)($in['machine_mult'] ?? []) as $k => $v) { if (preg_match('/^\d+$/', (string)$k)) $mm[(string)$k] = $num($v, 0, 100, 1); }
    $o['machine_mult'] = $mm ?: new stdClass();
    $qd = (array)($in['qa_ded'] ?? []);
    $cm = []; foreach ((array)($qd['cause'] ?? []) as $k => $v) if (preg_match('/^\d+$/', (string)$k) && is_numeric($v) && (float)$v > 0) $cm[(string)$k] = $num($v, 0, 100, 0);
    $om = []; foreach ((array)($qd['opt'] ?? []) as $k => $v) if (preg_match('/^\d+$/', (string)$k) && is_numeric($v) && (float)$v > 0) $om[(string)$k] = $num($v, 0, 100, 0);
    $o['qa_ded'] = ['on' => !empty($qd['on']) ? 1 : 0, 'base_n' => $num($qd['base_n'] ?? 100, 1, 1000000, 100), 'max_pct' => $num($qd['max_pct'] ?? 50, 0, 100, 50),
                    'mode' => (($qd['mode'] ?? '') === 'max') ? 'max' : 'sum', 'default_pct' => $num($qd['default_pct'] ?? 0, 0, 100, 0), 'cause' => $cm ?: new stdClass(), 'opt' => $om ?: new stdClass()];
    $msk = [];
    foreach ((array)($in['machine_skill'] ?? []) as $k => $v) {
        if (!preg_match('/^\d+$/', (string)$k) || !is_array($v)) continue;
        $ks = array_values(array_intersect(['solo', 'fault', 'minor', 'setup', 'load'], array_map('strval', $v)));
        if (count($ks) < 5) $msk[(string)$k] = $ks;
    }
    $o['machine_skill'] = $msk ?: new stdClass();
    $mo = [];
    foreach ((array)($in['machine_ov'] ?? []) as $k => $v) {
        if (!preg_match('/^\d+$/', (string)$k) || !is_array($v)) continue;
        $e = !empty($v['excl']) ? 1 : 0; $un = $str($v['unit'] ?? '', 20);
        if ($e || $un !== '') $mo[(string)$k] = ['excl' => $e, 'unit' => $e ? '' : $un];
    }
    $o['machine_ov'] = $mo ?: new stdClass();
    $ab = []; $usedId = [];
    foreach ((array)($in['abilities'] ?? []) as $i => $a) {
        $n = $str($a['name'] ?? '', 30);
        if ($n === '') continue;
        // 能力等級 id 要保持穩定（人員配置用 id 指到它），刪掉其他列不可讓 id 重新編號
        $aid = (string)($a['id'] ?? '');
        if (!preg_match('/^a\d{1,6}$/', $aid) || isset($usedId[$aid])) $aid = 'a' . (1000 + $i);
        $usedId[$aid] = 1;
        $ab[] = ['id' => $aid, 'name' => $n, 'score' => $num($a['score'] ?? 0, 0, 100000, 0),
                 'units' => array_values(array_filter(array_map(fn($x) => $str($x, 20), (array)($a['units'] ?? [])))),
                 'ratios' => ['guide' => $num($a['ratios']['guide'] ?? 100, 0, 1000, 100), 'operate' => $num($a['ratios']['operate'] ?? 70, 0, 1000, 70),
                              'cert' => $num($a['ratios']['cert'] ?? 50, 0, 1000, 50), 'can' => $num($a['ratios']['can'] ?? 30, 0, 1000, 30)]];
    }
    $o['abilities'] = $ab;
    $units = [];
    foreach ((array)($in['units'] ?? []) as $u) {
        $id = preg_replace('/[^a-zA-Z0-9_]/', '', (string)($u['id'] ?? ''));
        $name = $str($u['name'] ?? '', 30);
        if ($id === '' || $name === '') continue;
        $kind = (($u['kind'] ?? '') === 'indirect') ? 'indirect' : 'direct';
        $ints = fn($a) => array_values(array_unique(array_filter(array_map('intval', (array)$a))));
        $x = ['id' => $id, 'kind' => $kind, 'name' => $name, 'share_s' => $num($u['share_s'] ?? 0, 0, 1000, 0),
              'share_f' => $num($u['share_f'] ?? 0, 0, 1000, 0), 'cap' => $num($u['cap'] ?? 150, 0, 100000, 150),
              'weaken' => array_key_exists('weaken', $u) ? (!empty($u['weaken']) ? 1 : 0) : 1,
              'custom' => !empty($u['custom']) ? 1 : 0, 'excl' => !empty($u['excl']) ? 1 : 0, 'auto_s' => (array_key_exists('auto_s', $u) && empty($u['auto_s'])) ? 0 : 1, 'auto_f' => !empty($u['auto_f']) ? 1 : 0, 'fix_s' => $num($u['fix_s'] ?? 0, 0, 100, 0),
              'rate' => (isset($u['rate']) && $u['rate'] !== '' && $u['rate'] !== null && is_numeric($u['rate'])) ? $num($u['rate'], 0, 100, 100) : null];
        if ($kind === 'direct') {
            $x += ['ptypes' => $ints($u['ptypes'] ?? []), 'pnos' => $ints($u['pnos'] ?? []), 'mtypes' => $ints($u['mtypes'] ?? []),
                   'kw' => $str($u['kw'] ?? '', 80), 'proc_mult' => $num($u['proc_mult'] ?? 1, 0, 100, 1)];
        } else {
            $x += ['dept_ids' => $ints($u['dept_ids'] ?? []), 'qc' => !empty($u['qc']) ? 1 : 0];
        }
        $units[] = $x;
    }
    $o['units'] = $units ?: $def['units'];
    $assign = [];
    foreach ((array)($in['assigns'] ?? []) as $a) {
        $uid = (int)($a['uid'] ?? 0);
        $unit = preg_replace('/[^a-zA-Z0-9_]/', '', (string)($a['unit'] ?? ''));
        if ($uid <= 0 || $unit === '') continue;
        $mach = [];
        foreach ((array)($a['machines'] ?? []) as $mid => $s) {
            if (!preg_match('/^\d+$/', (string)$mid)) continue;
            $mach[(string)$mid] = ['solo' => !empty($s['solo']) ? 1 : 0, 'fault' => !empty($s['fault']) ? 1 : 0, 'minor' => !empty($s['minor']) ? 1 : 0,
                                   'setup' => !empty($s['setup']) ? 1 : 0, 'load' => !empty($s['load']) ? 1 : 0];
        }
        $abil = [];
        foreach ((array)($a['abil'] ?? []) as $aid => $lv) {
            if (!preg_match('/^a\d{1,6}$/', (string)$aid)) continue;
            $lv = array_values(array_intersect(['guide', 'operate', 'cert', 'can'], array_map('strval', (array)$lv)));
            if ($lv) $abil[(string)$aid] = $lv;
        }
        $assign[$uid . '|' . $unit] = ['uid' => $uid, 'name' => $str($a['name'] ?? '', 30), 'unit' => $unit,
            'title' => $str($a['title'] ?? '組員', 20), 'ref' => $str($a['ref'] ?? '', 20), 'label' => $str($a['label'] ?? '', 20), 'part' => !empty($a['part']) ? 1 : 0, 'part_ov' => !empty($a['part_ov']) ? 1 : 0,
            'machines' => $mach ?: new stdClass(),
            'abil' => $abil ?: new stdClass(), 'manual' => !empty($a['manual']) ? 1 : 0,
            'abilities' => [],
            'adj' => $num($a['adj'] ?? 0, -100000, 100000, 0), 'off' => !empty($a['off']) ? 1 : 0];
    }
    $o['assigns'] = array_values($assign);
    $o['removed'] = array_values(array_unique(array_map(fn($x) => $str($x, 40), (array)($in['removed'] ?? []))));
    return $o;
}

/* ───────────────────────── 營業額 ───────────────────────── */
function bc_kw_match(string $text, string $kw): bool
{
    $t = trim($text);
    if ($t === '' || trim($kw) === '') return false;
    foreach (explode(',', $kw) as $grp) {
        $grp = trim($grp);
        if ($grp === '') continue;
        $hit = false;
        foreach (explode('|', $grp) as $one) {
            $one = trim($one);
            if ($one !== '' && mb_stripos($t, $one, 0, 'UTF-8') !== false) { $hit = true; break; }
        }
        if (!$hit) return false;
    }
    return true;
}

/** 自訂分類規則比對：關鍵字以「,」或「|」分隔皆為「任一即可」；「不含」欄任一命中則不列入此分類 */
function bc_rule_match(string $text, string $kw, string $ex): bool
{
    $t = trim($text);
    if ($t === '') return false;
    $any = function (string $list) use ($t): bool {
        foreach (preg_split('/[,，|]/u', $list) as $one) {
            $one = trim($one);
            if ($one !== '' && mb_stripos($t, $one, 0, 'UTF-8') !== false) return true;
        }
        return false;
    };
    if (!$any($kw)) return false;
    if (trim($ex) !== '' && $any($ex)) return false;
    return true;
}

/** 判一筆訂單屬單一或全製，並（單一時）判斷歸屬哪個直接製程單位。 */
function bc_classify(string $text, array $cfg, array $oaRules, string $oaFb): array
{
    $tov = (array)($cfg['tag_over'] ?? []);
    $tk = trim($text);
    if ($tk !== '' && isset($tov[$tk])) return ['cls' => $tov[$tk]['cls'], 'unit' => $tov[$tk]['unit'] ?: null, 'by' => 'rule', 'src' => '逐項指定'];
    foreach ($cfg['class_rules'] as $r) {
        if (bc_rule_match($text, $r['kw'], (string)($r['ex'] ?? ''))) return ['cls' => $r['cls'], 'unit' => $r['unit'] ?: null, 'by' => 'rule', 'src' => '自訂規則「' . $r['kw'] . '」'];
    }
    $cls = 'unknown'; $src = '';
    if ($cfg['use_oa_rules']) {
        $oc = oa_proc_class($text, $oaRules, $oaFb);
        $c = $oc['cls'];
        if ($c === 'full' || $c === 'single') { $cls = $c; $src = '訂單分析規則' . ($oc['rule'] !== '' ? '「' . $oc['rule'] . '」' : '（預設）'); }
    }
    $by = $cls === 'unknown' ? 'default' : 'oa';
    if ($cls === 'unknown') { $cls = $cfg['default_class']; $src = '預設類別'; }
    return ['cls' => $cls, 'unit' => null, 'by' => $by, 'src' => $src];
}

function bc_units_by_text(string $text, array $units): array
{
    $hit = [];
    foreach ($units as $u) {
        if ($u['kind'] === 'direct' && empty($u['excl']) && bc_kw_match($text, (string)($u['kw'] ?? ''))) $hit[] = $u['id'];
    }
    return $hit;
}

/** 稽核製程標籤 → 預設歸類（full/multi→全製、single→單一、none→不列入）與預設製程單位 */
function bc_astag_default(string $scope): string
{
    return $scope === 'single' ? 'single' : ($scope === 'none' ? 'skip' : 'full');
}
function bc_astag_unit_of(array $def, array $units): string
{
    foreach ($units as $u) {
        if ($u['kind'] !== 'direct') continue;
        if (!empty($def['process_type_id']) && bc_unit_match($u, $def['process_type_id'], null)) return $u['id'];
        foreach ((array)($def['sub_nos'] ?? []) as $n) if (bc_unit_match($u, null, $n)) return $u['id'];
    }
    return '';
}
/** 設定畫面用：目前所有（啟用中）稽核製程標籤選項與其預設歸類 */
function bc_astag_variants(PDO $db, array $units): array
{
    $out = [];
    try {
        foreach (ot_astag_defs($db, true) as $d) {
            foreach (ot_astag_variants($d) as $sc) {
                $out[] = ['key' => $d['tag_id'] . ':' . $sc, 'label' => ot_astag_make_label($d, $sc), 'kind' => $d['kind'], 'scope' => $sc,
                          'defcls' => bc_astag_default($sc), 'defunit' => $sc === 'single' ? bc_astag_unit_of($d, $units) : ''];
            }
        }
    } catch (Throwable $e) {}
    return $out;
}

function bc_revenue(PDO $db, array $cfg, string $from, string $to): array
{
    $oaRules = oa_proc_rules($db);
    $oaFb    = oa_proc_fallback($db);
    $excl    = array_values(array_filter(array_map('intval', $cfg['excl_status'])));
    $out = ['single' => 0.0, 'full' => 0.0, 'cnt' => 0, 'cnt_single' => 0, 'cnt_full' => 0, 'noprice' => 0, 'excluded' => 0,
            'by_unit' => [], 'unassigned' => 0.0, 'unassigned_list' => [], 'by_rule' => 0, 'by_oa' => 0, 'by_default' => 0,
            'tags' => [], 'unbound_cnt' => 0, 'unbound_amt' => 0.0, 'source' => $cfg['rev_source'], 'basis' => $cfg['date_basis']];
    $amap = []; try { $amap = ot_astag_label_map($db); } catch (Throwable $e) {}
    $acfg = (array)($cfg['astag_map'] ?? []);
    $out['full_orders'] = []; $out['astags'] = []; $out['skip_cnt'] = 0; $out['skip_amt'] = 0.0; $out['by_astag'] = 0;
    $add = function (string $text, float $amount, bool $noprice, $tg = null, int $oid = 0) use (&$out, $cfg, $oaRules, $oaFb, $amap, $acfg) {
        $tid = $tg ? (int)($tg['id'] ?? 0) : 0; $sc = $tg ? (string)($tg['scope'] ?? '') : '';
        $def = $tid > 0 ? ($amap['def:' . $tid] ?? null) : null;
        $tk = trim($text);
        if ($def) {
            $key = $tid . ':' . $sc; $ov = $acfg[$key] ?? null;
            $cls = $ov['cls'] ?? bc_astag_default($sc);
            $au = ($cls === 'single') ? (($ov['unit'] ?? '') ?: bc_astag_unit_of($def, $cfg['units'])) : '';
            $lab = (string)($amap[$key] ?? $key);
            if (!isset($out['astags'][$key])) $out['astags'][$key] = ['key' => $key, 'label' => $lab, 'cnt' => 0, 'amt' => 0.0, 'cls' => $cls, 'units' => []];
            $out['astags'][$key]['cnt']++; $out['astags'][$key]['amt'] += $amount;
            if ($cls === 'skip') { $out['skip_cnt']++; $out['skip_amt'] += $amount; return; }
            $c = ['cls' => $cls, 'unit' => $au ?: null, 'by' => 'astag', 'src' => 'AS標籤「' . $lab . '」'];
            // 單一但歸不到製程者，若自訂規則將其指定為全製，改列全製
            if ($cls === 'single' && !$au && !bc_units_by_text($text, $cfg['units'])) {
                $cc0 = bc_classify($text, $cfg, $oaRules, $oaFb);
                if ($cc0['by'] === 'rule' && $cc0['cls'] === 'full') $c['cls'] = 'full';
            }
        } else {
            $c = bc_classify($text, $cfg, $oaRules, $oaFb);
            if (!isset($out['tags'][$tk])) $out['tags'][$tk] = ['text' => $tk, 'cnt' => 0, 'amt' => 0.0, 'cls' => $c['cls'], 'src' => $c['src'], 'units' => []];
            $out['tags'][$tk]['cnt']++; $out['tags'][$tk]['amt'] += $amount;
        }
        $out[$c['cls']] += $amount;
        if ($c['cls'] === 'full' && $amount > 0 && $oid > 0) $out['full_orders'][$oid] = ($out['full_orders'][$oid] ?? 0) + $amount;
        $out['cnt']++; $out['cnt_' . $c['cls']]++;
        $out['by_' . $c['by']] = ($out['by_' . $c['by']] ?? 0) + 1;
        if ($noprice) $out['noprice']++;
        if ($c['cls'] === 'single' && $amount > 0) {
            $us = $c['unit'] ? [$c['unit']] : bc_units_by_text($text, $cfg['units']);
            if (!$us && $def) { $cc = bc_classify($text, $cfg, $oaRules, $oaFb); if ($cc['by'] === 'rule' && !empty($cc['unit'])) $us = [$cc['unit']]; }
            if (!$def) foreach ($us as $uid0) $out['tags'][$tk]['units'][$uid0] = 1;
            else foreach ($us as $uid0) $out['astags'][$tid . ':' . $sc]['units'][$uid0] = 1;
            if (!$us) { $out['unassigned'] += $amount; $ut = $tk === '' ? '（未填製程文字）' : $tk; if (!isset($out['unassigned_list'][$ut])) $out['unassigned_list'][$ut] = ['text' => $ut, 'cnt' => 0, 'amt' => 0.0]; $out['unassigned_list'][$ut]['cnt']++; $out['unassigned_list'][$ut]['amt'] += $amount; }
            else foreach ($us as $uid) $out['by_unit'][$uid] = ($out['by_unit'][$uid] ?? 0) + $amount / count($us);
        }
    };
    $exclSql = $excl ? ' AND (ot.Order_status IS NULL OR ot.Order_status NOT IN (' . implode(',', $excl) . '))' : '';

    if ($cfg['rev_source'] === 'ship') {
        // 出貨金額：出貨日期落在區間、出貨性質計入的出貨明細
        $st = $db->prepare("SELECT isl.IS_id, isl.Qty, isl.Unit_price, isl.Order_id, isl.d_setting_id
                              FROM is_list isl LEFT JOIN is_sale_type ist ON isl.sale_type = ist.sale_type_id
                             WHERE isl.Order_date BETWEEN ? AND ? AND (ist.is_count IS NULL OR ist.is_count = 1)");
        $st->execute([$from, $to]);
        $ships = $st->fetchAll(PDO::FETCH_ASSOC);
        $isIds = array_map(fn($r) => (int)$r['IS_id'], $ships);
        $mapOrder = [];
        foreach (array_chunk($isIds, 800) as $ch) {
            $ph = implode(',', array_fill(0, count($ch), '?'));
            $q = $db->prepare("SELECT IS_id, MAX(Order_id) oid FROM shipment_order_map WHERE IS_id IN ($ph) GROUP BY IS_id");
            $q->execute($ch);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $mapOrder[(int)$r['IS_id']] = (int)$r['oid'];
        }
        $oids = []; $pids = [];
        foreach ($ships as $r) {
            $oid = (int)($mapOrder[(int)$r['IS_id']] ?? 0) ?: (int)$r['Order_id'];
            if ($oid) $oids[$oid] = 1; elseif ((int)$r['d_setting_id']) $pids[(int)$r['d_setting_id']] = 1;
        }
        $orderText = [];
        foreach (array_chunk(array_keys($oids), 800) as $ch) {
            $ph = implode(',', array_fill(0, count($ch), '?'));
            $q = $db->prepare("SELECT Order_id, Processing_items, Order_status, as_tag_id, as_tag_scope FROM order_track WHERE Order_id IN ($ph)");
            $q->execute($ch);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $orderText[(int)$r['Order_id']] = $r;
        }
        $partText = [];
        foreach (array_chunk(array_keys($pids), 800) as $ch) {
            $ph = implode(',', array_fill(0, count($ch), '?'));
            $q = $db->prepare("SELECT d_id_ID, Processing_items FROM order_track WHERE d_id_ID IN ($ph) AND Processing_items IS NOT NULL AND Processing_items<>'' ORDER BY Order_date DESC");
            $q->execute($ch);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) if (!isset($partText[(int)$r['d_id_ID']])) $partText[(int)$r['d_id_ID']] = (string)$r['Processing_items'];
        }
        foreach ($ships as $r) {
            $amt = (float)$r['Qty'] * (float)$r['Unit_price'];
            $oid = (int)($mapOrder[(int)$r['IS_id']] ?? 0) ?: (int)$r['Order_id'];
            if ($oid && isset($orderText[$oid]) && $excl && in_array((int)$orderText[$oid]['Order_status'], $excl, true)) { $out['excluded']++; continue; }
            if ($oid && isset($orderText[$oid])) $text = (string)$orderText[$oid]['Processing_items'];
            else { $text = (string)($partText[(int)$r['d_setting_id']] ?? ''); $out['unbound_cnt']++; $out['unbound_amt'] += $amt; }
            $add($text, $amt, (float)$r['Unit_price'] <= 0, ($oid && isset($orderText[$oid])) ? ['id' => $orderText[$oid]['as_tag_id'], 'scope' => $orderText[$oid]['as_tag_scope']] : null, (int)$oid);
        }
        return bc_tags_finish(bc_full_attach($db, $cfg, $out));
    }

    // 訂單金額
    if ($cfg['date_basis'] === 'ship_date') {
        $st = $db->prepare("SELECT DISTINCT oid FROM (
                SELECT Order_id oid FROM is_list WHERE Order_date BETWEEN ? AND ? AND Order_id IS NOT NULL
                UNION
                SELECT som.Order_id FROM shipment_order_map som JOIN is_list il ON il.IS_id = som.IS_id WHERE il.Order_date BETWEEN ? AND ?) t");
        $st->execute([$from, $to, $from, $to]);
        $cand = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        $first = oa_actual_ship_dates($db, $cand);
        $ids = [];
        foreach ($cand as $oid) if (isset($first[$oid]) && $first[$oid] >= $from && $first[$oid] <= $to) $ids[] = $oid;
        $rows = [];
        foreach (array_chunk($ids, 800) as $ch) {
            $ph = implode(',', array_fill(0, count($ch), '?'));
            $q = $db->prepare("SELECT ot.Order_id, ot.Qty, ot.unit_price, ot.Processing_items, ot.Order_status, ot.as_tag_id, ot.as_tag_scope FROM order_track ot WHERE ot.Order_id IN ($ph)");
            $q->execute($ch);
            $rows = array_merge($rows, $q->fetchAll(PDO::FETCH_ASSOC));
        }
        // 區間內出貨但沒綁訂單的筆數（無法判斷屬於哪張訂單，提醒使用者）
        $q = $db->prepare("SELECT COUNT(*) c, COALESCE(SUM(il.Qty*il.Unit_price),0) a FROM is_list il LEFT JOIN is_sale_type ist ON il.sale_type=ist.sale_type_id
                            WHERE il.Order_date BETWEEN ? AND ? AND (ist.is_count IS NULL OR ist.is_count=1) AND il.Order_id IS NULL
                              AND NOT EXISTS (SELECT 1 FROM shipment_order_map m WHERE m.IS_id = il.IS_id)");
        $q->execute([$from, $to]);
        $u = $q->fetch(PDO::FETCH_ASSOC);
        $out['unbound_cnt'] = (int)$u['c']; $out['unbound_amt'] = (float)$u['a'];
    } else {
        $q = $db->prepare("SELECT ot.Order_id, ot.Qty, ot.unit_price, ot.Processing_items, ot.Order_status, ot.as_tag_id, ot.as_tag_scope FROM order_track ot WHERE ot.Order_date BETWEEN ? AND ?" . $exclSql);
        $q->execute([$from, $to]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    }
    foreach ($rows as $r) {
        if ($excl && in_array((int)$r['Order_status'], $excl, true)) { $out['excluded']++; continue; }
        $price = (float)($r['unit_price'] ?? 0);
        $add((string)$r['Processing_items'], $price > 0 ? (float)$r['Qty'] * $price : 0.0, $price <= 0, ['id' => $r['as_tag_id'], 'scope' => $r['as_tag_scope']], (int)$r['Order_id']);
    }
    return bc_tags_finish(bc_full_attach($db, $cfg, $out));
}

/** 全製程訂單：依訂單綁定的製令（BOM）中「廠內廠商」的製程，把訂單金額按站數分配到直接製程單位（供全製池占比自動計算） */
function bc_full_attach(PDO $db, array $cfg, array $out): array
{
    $fo = (array)($out['full_orders'] ?? []);
    unset($out['full_orders']);
    $out['full_by_unit'] = []; $out['full_total'] = 0.0; $out['full_unalloc'] = 0.0;
    if (!$fo) return $out;
    try {
        $o2b = [];
        foreach (array_chunk(array_keys($fo), 800) as $ch) {
            $ph = implode(',', array_fill(0, count($ch), '?'));
            $q = $db->prepare("SELECT o_order_id oid, bom FROM bom WHERE o_order_id IN ($ph) UNION SELECT order_id, bom FROM bom_order_process_map WHERE order_id IN ($ph)");
            $q->execute(array_merge($ch, $ch));
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $o2b[(int)$r['oid']][(string)$r['bom']] = 1;
        }
        $boms = [];
        foreach ($o2b as $bs) foreach ($bs as $b => $_) $boms[$b] = 1;
        $steps = [];
        foreach (array_chunk(array_keys($boms), 800) as $ch) {
            $ph = implode(',', array_fill(0, count($ch), '?'));
            $q = $db->prepare("SELECT bi.bom, bi.process_no pno, pn.process_type_id pt
                                 FROM bom_ing bi
                                 JOIN maker_list ml ON ml.maker_id_no = bi.maker_id_no AND ml.internal = 1
                                 LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
                                WHERE bi.bom IN ($ph)");
            $q->execute($ch);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                foreach ($cfg['units'] as $u) {
                    if (bc_unit_match($u, $r['pt'], $r['pno'])) { $steps[(string)$r['bom']][$u['id']] = ($steps[(string)$r['bom']][$u['id']] ?? 0) + 1; break; }
                }
            }
        }
        foreach ($fo as $oid => $amt) {
            $cnt = [];
            foreach (array_keys($o2b[$oid] ?? []) as $b) foreach (($steps[$b] ?? []) as $uid => $n) $cnt[$uid] = ($cnt[$uid] ?? 0) + $n;
            $t = array_sum($cnt);
            if ($t <= 0) { $out['full_unalloc'] += $amt; continue; }
            foreach ($cnt as $uid => $n) $out['full_by_unit'][$uid] = ($out['full_by_unit'][$uid] ?? 0) + $amt * $n / $t;
            $out['full_total'] += $amt;
        }
    } catch (Throwable $e) { error_log('bc_full_attach: ' . $e->getMessage()); }
    return $out;
}

/** 加工項目一覽：依金額排序、僅留前 300 項，製程集合轉成陣列 */
function bc_tags_finish(array $out): array
{
    $t = array_values($out['tags']);
    usort($t, fn($a, $b) => $b['amt'] <=> $a['amt'] ?: $b['cnt'] <=> $a['cnt']);
    foreach ($t as &$x) $x['units'] = array_keys($x['units']);
    unset($x);
    $at = array_values($out['astags'] ?? []);
    usort($at, fn($a, $b) => $b['amt'] <=> $a['amt']);
    foreach ($at as &$y) $y['units'] = array_keys($y['units']);
    unset($y);
    $out['astags'] = $at;
    $ul = array_values($out['unassigned_list']); usort($ul, fn($a, $b) => $b['amt'] <=> $a['amt']); $out['unassigned_list'] = $ul;
    $out['tags_total'] = count($t);
    $out['tags'] = array_slice($t, 0, 300);
    return $out;
}

/* ───────────────────────── 外包金額 ───────────────────────── */
function bc_outsource(PDO $db, string $from, string $to): array
{
    $st = $db->prepare("SELECT COALESCE(SUM(t.process_amount),0) amt, COUNT(*) c
                          FROM bom_ing_transfer_log t LEFT JOIN maker_list m ON m.maker_id_no = t.maker_from
                         WHERE t.transfer_date BETWEEN ? AND ? AND (m.internal IS NULL OR m.internal <> 1)");
    $st->execute([$from, $to]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    $st2 = $db->prepare("SELECT COALESCE(SUM(t.process_amount),0) FROM bom_ing_transfer_log t LEFT JOIN maker_list m ON m.maker_id_no = t.maker_from
                          WHERE t.transfer_date BETWEEN ? AND ? AND m.internal = 1");
    $st2->execute([$from, $to]);
    return ['amount' => (float)$r['amt'], 'cnt' => (int)$r['c'], 'internal_amount' => (float)$st2->fetchColumn()];
}

/* ───────────────────────── 報工率／未檢驗率 ───────────────────────── */
function bc_unit_match(array $u, $pt, $pno): bool
{
    if ($u['kind'] !== 'direct' || !empty($u['excl'])) return false;
    if ($pt !== null && $pt !== '' && in_array((int)$pt, array_map('intval', $u['ptypes'] ?? []), true)) return true;
    return $pno !== null && $pno !== '' && in_array((int)$pno, array_map('intval', $u['pnos'] ?? []), true);
}

function bc_report_rates(PDO $db, array $cfg, string $from, string $to): array
{
    $exclMk = [];
    try {
        $v = $db->query("SELECT param_value FROM system_parameters WHERE param_group='MACHINE_EFF' AND param_key='miss_excl_makers' LIMIT 1")->fetchColumn();
        $d = json_decode((string)$v, true);
        if (is_array($d)) $exclMk = array_map('strval', $d);
    } catch (Throwable $e) {}
    $stations = [];
    // A：區間內有移轉單的站別（任何廠商）
    $st = $db->prepare("SELECT bi.bom_ing_fid, MIN(bi.process_no) pno, MIN(pn.process_type_id) pt, MAX(m.internal) internal, MIN(t.maker_from) mk,
            EXISTS(SELECT 1 FROM qc_check q WHERE q.bom_ing_fid_ref = CAST(bi.bom_ing_fid AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci) hasqc,
            EXISTS(SELECT 1 FROM pm_process_daily_report r WHERE r.bom_ing_fid = bi.bom_ing_fid) hasrep
          FROM bom_ing_transfer_log t
          JOIN bom_ing bi ON bi.bom = t.bom AND bi.bom_sn = t.bom_sn
          LEFT JOIN maker_list m ON m.maker_id_no = t.maker_from
          LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
         WHERE t.transfer_date BETWEEN ? AND ?
         GROUP BY bi.bom_ing_fid");
    $st->execute([$from, $to]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $stations[(int)$r['bom_ing_fid']] = ['pno' => $r['pno'], 'pt' => $r['pt'], 'internal' => (int)$r['internal'] === 1, 'mk' => (string)$r['mk'],
            'hasqc' => (int)$r['hasqc'], 'hasrep' => (int)$r['hasrep'], 'tr' => 1];
    }
    $trTotal = count($stations);
    // B：區間內有 QC 檢驗的廠內加工站別（有檢驗卻沒報工）
    $st = $db->prepare("SELECT bi.bom_ing_fid, MIN(bi.process_no) pno, MIN(pn.process_type_id) pt, MIN(bi.maker_id_no) mk,
            EXISTS(SELECT 1 FROM pm_process_daily_report r WHERE r.bom_ing_fid = bi.bom_ing_fid) hasrep
          FROM qc_check q
          JOIN bom_ing bi ON bi.bom_ing_fid = CAST(q.bom_ing_fid_ref AS UNSIGNED)
          JOIN maker_list ml ON ml.maker_id_no = bi.maker_id_no AND ml.internal = 1
          LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
         WHERE q.QC_check_date >= ? AND q.QC_check_date < DATE_ADD(?, INTERVAL 1 DAY)
         GROUP BY bi.bom_ing_fid");
    $st->execute([$from, $to]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $id = (int)$r['bom_ing_fid'];
        if (isset($stations[$id])) { $stations[$id]['internal'] = true; $stations[$id]['qcin'] = 1; continue; }
        $stations[$id] = ['pno' => $r['pno'], 'pt' => $r['pt'], 'internal' => true, 'mk' => (string)$r['mk'], 'hasqc' => 1, 'hasrep' => (int)$r['hasrep'], 'tr' => 0, 'qcin' => 1];
    }
    $units = [];
    foreach ($cfg['units'] as $u) if ($u['kind'] === 'direct') $units[$u['id']] = ['need' => 0, 'missing' => 0];
    $qc = ['need' => 0, 'missing' => 0];
    foreach ($stations as $s) {
        if (!empty($s['tr'])) { $qc['need']++; if (!$s['hasqc']) $qc['missing']++; }
        if (!$s['internal'] || in_array($s['mk'], $exclMk, true)) continue;
        foreach ($cfg['units'] as $u) {
            if (!bc_unit_match($u, $s['pt'], $s['pno'])) continue;
            $units[$u['id']]['need']++;
            if (!$s['hasrep']) $units[$u['id']]['missing']++;
            break;
        }
    }
    foreach ($units as $k => &$v) $v['rate'] = $v['need'] > 0 ? round(100 * (1 - $v['missing'] / $v['need']), 1) : 100.0;
    unset($v);
    $qc['rate'] = $qc['need'] > 0 ? round(100 * (1 - $qc['missing'] / $qc['need']), 1) : 100.0;
    return ['units' => $units, 'qc' => $qc, 'stations' => $trTotal];
}

/* ───────────────────────── 人員建議與機台 ───────────────────────── */
function bc_title_guess(string $pos, array $titles): string
{
    foreach ($titles as $t) if ($t['name'] === $pos) return $t['name'];
    $best = '';
    foreach ($titles as $t) if ($pos !== '' && mb_strpos($pos, $t['name']) !== false && mb_strlen($t['name']) > mb_strlen($best)) $best = $t['name'];
    return $best !== '' ? $best : '組員';
}

function bc_people(PDO $db, array $cfg, string $from, string $to): array
{
    $titles = $cfg['titles'];
    $all = [];     // uid => [name, dept, pos]
    $posts = eg_people_posts($db, []);
    $byDept = [];
    foreach ($posts as $p) {
        $uid = (int)$p['id'];
        if (!isset($all[$uid]) || !empty($p['is_main'])) $all[$uid] = ['id' => $uid, 'name' => (string)$p['user_cname'], 'dept' => (string)$p['dept_name'], 'pos' => (string)$p['position_name']];
        $byDept[(int)$p['dept_id']][] = $p;
    }
    $sugg = [];
    // 間接部門：部門成員（主職→主職、兼任→兼任）
    foreach ($cfg['units'] as $u) {
        if ($u['kind'] !== 'indirect' || !empty($u['excl'])) continue;
        foreach ($u['dept_ids'] ?? [] as $did) {
            foreach ($byDept[(int)$did] ?? [] as $p) {
                $key = (int)$p['id'] . '|' . $u['id'];
                if (isset($sugg[$key])) continue;
                $sugg[$key] = ['uid' => (int)$p['id'], 'name' => (string)$p['user_cname'], 'unit' => $u['id'], 'title' => bc_title_guess((string)$p['position_name'], $titles),
                               'part' => empty($p['is_main']) ? 1 : 0, 'machines' => new stdClass(), 'abilities' => [], 'adj' => 0, 'off' => 0, 'auto' => 1, 'cnt' => 0];
            }
        }
    }
    // 直接製程：區間內有報工的人（架機人員→架機、生產人員→上下料）
    $st = $db->prepare("SELECT r.production_user_id pu, r.setup_user_id su, r.machine_id, r.process_no pno, pn.process_type_id pt, COUNT(*) c
                          FROM pm_process_daily_report r LEFT JOIN process_no pn ON pn.ProcessNo = r.process_no
                         WHERE r.report_date BETWEEN ? AND ? GROUP BY r.production_user_id, r.setup_user_id, r.machine_id, r.process_no, pn.process_type_id");
    $st->execute([$from, $to]);
    $cnt = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $unit = null;
        foreach ($cfg['units'] as $u) if (bc_unit_match($u, $r['pt'], $r['pno'])) { $unit = $u['id']; break; }
        if (!$unit) continue;
        foreach ([['pu', 'load'], ['su', 'setup']] as [$col, $skill]) {
            $uid = (int)$r[$col];
            if ($uid <= 0) continue;
            $key = $uid . '|' . $unit;
            if (!isset($sugg[$key])) {
                $nm = $all[$uid]['name'] ?? '';
                if ($nm === '') continue;   // 已離職者不建議
                $sugg[$key] = ['uid' => $uid, 'name' => $nm, 'unit' => $unit, 'title' => bc_title_guess($all[$uid]['pos'] ?? '', $titles), 'part' => 0,
                               'machines' => [], 'abilities' => [], 'adj' => 0, 'off' => 0, 'auto' => 1, 'cnt' => 0];
            }
            if (!is_array($sugg[$key]['machines'])) $sugg[$key]['machines'] = [];
            $sugg[$key]['cnt'] += (int)$r['c'];
            $cnt[$uid][$unit] = ($cnt[$uid][$unit] ?? 0) + (int)$r['c'];
            if ((int)$r['machine_id'] > 0) {
                $m = (string)(int)$r['machine_id'];
                $sugg[$key]['machines'][$m] = $sugg[$key]['machines'][$m] ?? ['solo' => 0, 'fault' => 0, 'minor' => 0, 'setup' => 0, 'load' => 0];
                $sugg[$key]['machines'][$m][$skill] = 1;
            }
        }
    }
    // 同一人在多個直接製程出現時，報工最多的那個是主職，其餘視為兼任
    foreach ($cnt as $uid => $per) {
        arsort($per);
        $first = true;
        foreach ($per as $unit => $c) { $sugg[$uid . '|' . $unit]['part'] = $first ? 0 : 1; $first = false; }
    }
    // 主職在某個間接部門的人，到直接製程幫忙＝兼任
    $mainInd = [];
    foreach ($sugg as $sg) { $uu = null; foreach ($cfg['units'] as $cu) if ($cu['id'] === $sg['unit']) { $uu = $cu; break; } if ($uu && $uu['kind'] === 'indirect' && empty($sg['part'])) $mainInd[$sg['uid']] = 1; }
    foreach ($sugg as $k => $sg) { $uu = null; foreach ($cfg['units'] as $cu) if ($cu['id'] === $sg['unit']) { $uu = $cu; break; } if ($uu && $uu['kind'] === 'direct' && isset($mainInd[$sg['uid']])) $sugg[$k]['part'] = 1; }
    foreach ($sugg as &$s) if (is_array($s['machines']) && !$s['machines']) $s['machines'] = new stdClass();
    unset($s);
    // 機台清單（依單位）
    $machines = [];
    $ms = $db->query("SELECT machine_id, COALESCE(NULLIF(field_no,''),machine) nm, COALESCE(NULLIF(machine_model,''),NULLIF(machine,''),NULLIF(field_no,'')) model, machine_type_id, machine cname, field_no, asset_no FROM machine_list WHERE (state IS NULL OR state <> '1') ORDER BY nm")->fetchAll(PDO::FETCH_ASSOC);
    $ov = (array)($cfg['machine_ov'] ?? []);
    $valid = []; foreach ($cfg['units'] as $u) if ($u['kind'] === 'direct' && empty($u['excl'])) $valid[$u['id']] = 1;
    foreach ($cfg['units'] as $u) {
        if ($u['kind'] !== 'direct' || !empty($u['excl'])) continue;
        $mt = array_map('intval', $u['mtypes'] ?? []);
        foreach ($ms as $m) if (in_array((int)$m['machine_type_id'], $mt, true)) {
            $mid = (string)$m['machine_id']; $o = $ov[$mid] ?? null;
            $row = ['id' => $mid, 'name' => (string)$m['nm'], 'model' => (string)($m['model'] ?? $m['nm']), 'cname' => (string)($m['cname'] ?? ''), 'field_no' => (string)($m['field_no'] ?? ''), 'asset_no' => (string)($m['asset_no'] ?? ''), 'orig' => $u['id']];
            if ($o && !empty($o['excl'])) { $row['excl'] = 1; $machines[$u['id']][] = $row; }
            elseif ($o && !empty($o['unit']) && isset($valid[$o['unit']]) && $o['unit'] !== $u['id']) { $row['moved_from'] = $u['id']; $machines[$o['unit']][] = $row; }
            else $machines[$u['id']][] = $row;
        }
    }
    return ['suggest' => array_values($sugg), 'people' => array_values($all), 'machines' => $machines];
}

/** 全部資料（一次回給前端） */
/** 自動建立的品質異常單：由報工紀錄追到實際時段的加工人員（供異常扣積分；比例由前端依設定即時算） */
function bc_qa_abnormal(PDO $db, array $cfg, string $from, string $to): array
{
    $out = ['orders' => [], 'unit_reports' => new stdClass(), 'cats' => [], 'opts' => []];
    try {
        require_once __DIR__ . '/qa_abnormal_lib.php';
        $cmap = qab_cause_map($db);
        foreach ($cmap as $c) if ($c['is_active']) $out['cats'][] = ['id' => $c['cat_id'], 'parent' => $c['parent_id'], 'lv' => $c['lv'], 'path' => $c['path']];
        usort($out['cats'], fn($a, $b) => strcmp($a['path'], $b['path']));
        $omap = qab_option_map($db);
        foreach ($omap as $o) if ($o['is_active']) $out['opts'][] = ['id' => $o['opt_id'], 'name' => $o['name'], 'kind' => $o['kind']];
        $st = $db->prepare("SELECT o.id, o.abnormal_order_no no, COALESCE(o.fill_date, o.occurrence_date, DATE(o.created_at)) d, o.bom_no
                              FROM qa_abnormal_order o
                             WHERE o.deleted_at IS NULL AND o.auto_opened = 1
                               AND COALESCE(o.fill_date, o.occurrence_date, DATE(o.created_at)) BETWEEN ? AND ?
                               AND NOT EXISTS (SELECT 1 FROM qa_abnormal_order c WHERE c.parent_order_id = o.id)
                             ORDER BY d, o.id");
        $st->execute([$from, $to]);
        $orders = $st->fetchAll(PDO::FETCH_ASSOC);
        $unitOfPno = function ($pno) use ($db, $cfg) {
            static $pt = []; $k = (string)$pno;
            if (!array_key_exists($k, $pt)) { $q = $db->prepare("SELECT process_type_id FROM process_no WHERE ProcessNo = ?"); $q->execute([$pno]); $pt[$k] = $q->fetchColumn(); }
            foreach ($cfg['units'] as $u) if (bc_unit_match($u, $pt[$k], $pno)) return $u['id'];
            return '';
        };
        foreach ($orders as $o) {
            $id = (int)$o['id'];
            $q = $db->prepare("SELECT cat_id FROM qa_abnormal_cause WHERE order_id = ?"); $q->execute([$id]);
            $cats = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
            $q = $db->prepare("SELECT kind, opt_id FROM qa_abnormal_opt WHERE order_id = ?"); $q->execute([$id]);
            $gm = []; $dp = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { if ($r['kind'] === 'gm') $gm[] = (int)$r['opt_id']; else $dp[] = (int)$r['opt_id']; }
            $opts = $gm ?: $dp;   // 最終處置：總經理裁示優先
            $q = $db->prepare("SELECT bom_ing_fid, MIN(report_date) d1, MAX(report_date) d2 FROM pm_process_daily_report WHERE abnormal_order_id = ? GROUP BY bom_ing_fid"); $q->execute([$id]);
            $w = []; $qty = []; $pnoOf = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $win) {
                $q2 = $db->prepare("SELECT process_no, production_user_id pu, setup_user_id su, produced_qty qty FROM pm_process_daily_report WHERE bom_ing_fid = ? AND report_date BETWEEN ? AND ?");
                $q2->execute([$win['bom_ing_fid'], $win['d1'], $win['d2']]);
                foreach ($q2->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $uid = (int)($r['pu'] ?: $r['su']); if ($uid <= 0) continue;
                    $un = $unitOfPno($r['process_no']); if ($un === '') continue;
                    $k = $uid . '|' . $un;
                    $qty[$k] = ($qty[$k] ?? 0) + max(0.0, (float)$r['qty']); $w[$k] = ($w[$k] ?? 0) + 1;
                }
            }
            if (!$w) continue;
            $tq = array_sum($qty); $tw = array_sum($w); $persons = [];
            foreach ($w as $k => $cnt) { [$uid, $un] = explode('|', $k, 2); $persons[] = ['uid' => (int)$uid, 'unit' => $un, 'share' => $tq > 0 ? $qty[$k] / $tq : $cnt / $tw, 'qty' => $qty[$k]]; }
            $out['orders'][] = ['id' => $id, 'no' => $o['no'], 'date' => $o['d'], 'bom' => $o['bom_no'], 'cats' => $cats, 'opts' => $opts, 'persons' => $persons];
        }
        // 各單位期間內報工筆數（部門報工資料越多，單張異常被稀釋越多）
        $q = $db->prepare("SELECT r.process_no, COUNT(*) c FROM pm_process_daily_report r WHERE r.report_date BETWEEN ? AND ? GROUP BY r.process_no");
        $q->execute([$from, $to]);
        $ur = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $un = $unitOfPno($r['process_no']); if ($un !== '') $ur[$un] = ($ur[$un] ?? 0) + (int)$r['c']; }
        $out['unit_reports'] = $ur ?: new stdClass();
    } catch (Throwable $e) { error_log('bc_qa_abnormal: ' . $e->getMessage()); $out['error'] = $e->getMessage(); }
    return $out;
}

/**
 * 退貨單（ir_track）金額與折讓單（acc_allowance 有效單，未稅）：區間內總額，並盡量判斷屬單一／全製。
 * 判得出（稽核製程標籤、自訂規則、訂單分析規則）→ 歸該類；判不出 → unk（前端依單一／全製營業額比例分攤）。
 * 已被「稽核製程標籤＝不列入」的訂單不計。折讓若來源是本期已計入的退貨單，不重複計算（避免同一筆錢扣兩次）。
 */
function bc_returns_allow(PDO $db, array $cfg, string $from, string $to): array
{
    $mk = fn() => ['total' => 0.0, 'single' => 0.0, 'full' => 0.0, 'unk' => 0.0, 'cnt' => 0, 'skip' => 0.0];
    $out = ['ret' => $mk(), 'allow' => $mk(), 'allow_dup' => 0.0];
    try {
        $oaRules = oa_proc_rules($db); $oaFb = oa_proc_fallback($db);
        $amap = []; try { $amap = ot_astag_label_map($db); } catch (Throwable $e) {}
        $acfg = (array)($cfg['astag_map'] ?? []);
        $classify = function (string $text, $tid, $sc) use ($cfg, $oaRules, $oaFb, $amap, $acfg) {
            $tid = (int)$tid; $def = $tid > 0 ? ($amap['def:' . $tid] ?? null) : null;
            if ($def) { $ov = $acfg[$tid . ':' . $sc] ?? null; $cls = $ov['cls'] ?? bc_astag_default((string)$sc); return $cls; }   // single|full|skip
            $c = bc_classify($text, $cfg, $oaRules, $oaFb);
            return $c['by'] === 'default' ? 'unk' : $c['cls'];
        };
        $orderInfo = function (int $oid) use ($db) {
            static $m = [];
            if (!isset($m[$oid])) { $q = $db->prepare("SELECT Processing_items, as_tag_id, as_tag_scope FROM order_track WHERE Order_id = ?"); $q->execute([$oid]); $m[$oid] = $q->fetch(PDO::FETCH_ASSOC) ?: null; }
            return $m[$oid];
        };
        // 退貨單沒綁訂單時：用料號（d_setting_id）找該料號在退貨日前最近的一張訂單來判斷
        $orderByPart = function (int $did, string $date) use ($db) {
            static $m = []; $k = $did . '|' . $date;
            if (!isset($m[$k])) {
                $q = $db->prepare("SELECT Processing_items, as_tag_id, as_tag_scope FROM order_track WHERE d_id_ID = ? ORDER BY (Order_date <= ?) DESC, ABS(DATEDIFF(Order_date, ?)) LIMIT 1");
                $q->execute([$did, $date, $date]); $m[$k] = $q->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            return $m[$k];
        };
        $add = function (string $k, float $amt, string $cls) use (&$out) {
            $b = &$out[$k]; $b['cnt']++;
            if ($cls === 'skip') { $b['skip'] += $amt; return; }
            $b['total'] += $amt;
            if ($cls === 'single') $b['single'] += $amt; elseif ($cls === 'full') $b['full'] += $amt; else $b['unk'] += $amt;
        };
        // 退貨單
        $st = $db->prepare("SELECT t.IR_id, t.Qty, t.Unit_price, t.Processing_items, t.d_setting_id, t.IR_date, (SELECT MIN(m.Order_id) FROM return_order_map m WHERE m.IR_id = t.IR_id) oid
                              FROM ir_track t WHERE t.IR_date BETWEEN ? AND ?");
        $st->execute([$from, $to]);
        $irIn = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $amt = (float)$r['Qty'] * (float)$r['Unit_price']; if ($amt == 0) continue;
            $irIn[(int)$r['IR_id']] = 1;
            $oi = $r['oid'] ? $orderInfo((int)$r['oid']) : null;
            if (!$oi && (int)$r['d_setting_id'] > 0) $oi = $orderByPart((int)$r['d_setting_id'], (string)$r['IR_date']);
            $text = (string)($oi['Processing_items'] ?? $r['Processing_items'] ?? '');
            $add('ret', $amt, $classify($text, $oi['as_tag_id'] ?? 0, $oi['as_tag_scope'] ?? ''));
        }
        // 折讓單明細
        $st = $db->prepare("SELECT i.src_type, i.src_id, i.amount FROM acc_allowance_item i JOIN acc_allowance a ON a.allow_id = i.allow_id AND a.status = 'active' WHERE a.allow_date BETWEEN ? AND ?");
        $st->execute([$from, $to]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $amt = (float)$r['amount']; if ($amt == 0) continue;
            $oid = 0; $text = ''; $x = [];
            if ($r['src_type'] === 'IR') {
                if (isset($irIn[(int)$r['src_id']])) { $out['allow_dup'] += $amt; continue; }
                $q = $db->prepare("SELECT t.Processing_items, t.d_setting_id, t.IR_date, (SELECT MIN(m.Order_id) FROM return_order_map m WHERE m.IR_id = t.IR_id) oid FROM ir_track t WHERE t.IR_id = ?");
                $q->execute([(int)$r['src_id']]); $x = $q->fetch(PDO::FETCH_ASSOC) ?: []; $oid = (int)($x['oid'] ?? 0); $text = (string)($x['Processing_items'] ?? '');
            } else {
                $q = $db->prepare("SELECT COALESCE(NULLIF(l.Order_id,0), (SELECT MAX(m.Order_id) FROM shipment_order_map m WHERE m.IS_id = l.IS_id)) oid FROM is_list l WHERE l.IS_id = ?");
                $q->execute([(int)$r['src_id']]); $oid = (int)$q->fetchColumn();
            }
            $oi = $oid ? $orderInfo($oid) : null;
            if (!$oi && !empty($x['d_setting_id'])) $oi = $orderByPart((int)$x['d_setting_id'], (string)$x['IR_date']);
            if ($oi) $text = (string)$oi['Processing_items'];
            $add('allow', $amt, $classify($text, $oi['as_tag_id'] ?? 0, $oi['as_tag_scope'] ?? ''));
        }
    } catch (Throwable $e) { error_log('bc_returns_allow: ' . $e->getMessage()); $out['error'] = $e->getMessage(); }
    return $out;
}

function bc_load(PDO $db, array $cfg, string $from, string $to): array
{
    $rev = bc_revenue($db, $cfg, $from, $to);
    $out = bc_outsource($db, $from, $to);
    $rates = bc_report_rates($db, $cfg, $from, $to);
    $ppl = bc_people($db, $cfg, $from, $to);
    $depts = $db->query("SELECT id, name FROM department ORDER BY sort_order")->fetchAll(PDO::FETCH_ASSOC);
    $ptypes = $db->query("SELECT process_type_id id, process_type name FROM process_type WHERE is_active=1 ORDER BY sort_order, process_type_id")->fetchAll(PDO::FETCH_ASSOC);
    $pnolist = [];
    try { $pnolist = $db->query("SELECT ProcessNo id, ProcessName name FROM process_no ORDER BY ProcessNo")->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) {}
    return ['from' => $from, 'to' => $to, 'astag_defs' => bc_astag_variants($db, $cfg['units']), 'rev' => $rev, 'out' => $out, 'rates' => $rates, 'ppl' => $ppl, 'depts' => $depts, 'ptypes' => $ptypes, 'pnolist' => $pnolist, 'qa' => bc_qa_abnormal($db, $cfg, $from, $to), 'ra' => bc_returns_allow($db, $cfg, $from, $to)];
}
