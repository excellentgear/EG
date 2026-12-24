<?php
/**
 * order_fulfill_lib.php — 訂單履約追蹤＋成本概估（唯一實作）
 * 建立：2026-12-22（使用者交辦：現場不願意綁定／報工不確實，改用「已經有的資料」推導）
 *
 * 設計原則：不要求任何人多按一個鈕，全部唯讀推導，不寫入任何資料表。
 *
 * ① 訂單明細併成「訂單群組」＝同 ERP 訂單號(Order_oo)＋同料號(d_id)。
 *    成本與營收都在群組層級加總，所以同料號不同製程（不同單價、不同成本）永遠不會被混在一起算毛利；
 *    不同 Order_oo 的同料號各自獨立。
 *    拆計價（同單同料號數量相同、製程或單價不同，例：製程B×20、製程C×20 實際只有 20pcs、一張 BOM）：
 *    營收兩筆都算、件數只算一份（取最大量）。
 * ② 出貨追蹤：已綁定的出貨（shipment_order_map／is_order_map／is_list.Order_id）優先；
 *    其餘出貨以「同料號（d_setting_id，沒有才用料號文字＋客戶）先來先扣」自動配到訂單，只在記憶體算、絕不寫入。
 *    同料號同時有多張未出訂單且製程不同＝「待確認」（FIFO 可能配錯製程）。
 * ③ 成本：bom_ing_transfer_log.order_no（ERP 訂單號）直接對回 order_track.Order_oo，不需要綁製令。
 *    材料＝bom_ing.process_no 屬材料製程者的移轉憑單金額；外發加工＝其餘非廠內廠商的憑單金額；
 *    廠內加工目前不計（報工不確實），畫面明確標示「未含廠內加工」。
 */

@include_once __DIR__ . '/order_as_tag_lib.php';
@include_once __DIR__ . '/order_fulfill_inhouse_lib.php';

if (!function_exists('of_material_process_nos')) {

/** 視為「材料」的製程代號（process_no.ProcessNo：170 材料、203 廠商代料） */
function of_material_process_nos(): array { return [170, 203]; }
/** 不產生成本的製程（客供料） */
function of_no_cost_process_nos(): array { return [138]; }

function of_ph(array $a): string { return implode(',', array_fill(0, count($a), '?')); }

/**
 * 載入訂單群組
 * @param array $opt since(Y-m-d)／until／client(關鍵字)／kw(料號或訂單號關鍵字)
 */
function of_load_groups(PDO $db, array $opt = []): array
{
    $since = $opt['since'] ?? date('Y-m-d', strtotime('-12 months'));
    $until = $opt['until'] ?? '';
    $w = ["o.Order_date >= ?", "(o.Order_status IS NULL OR o.Order_status <> 6)"];
    $p = [$since];
    if ($until !== '') { $w[] = "o.Order_date <= ?"; $p[] = $until; }
    $sql = "SELECT o.Order_id, o.Order_oo, o.d_id, o.d_id_ID,
                   COALESCE(NULLIF(NULLIF(TRIM(o.Client_name),''),'NA'), c1.customer, c2.customer, '') AS Client_name, o.Qty, o.Order_date,
                   COALESCE(o.Delivery_date_3, o.Delivery_date_2, o.Delivery_date) AS dd,
                   o.Processing_items, o.unit_price, o.exchange_rate, o.Order_status, o.parent_order_id,
                   o.C_order, o.from_stock, o.as_tag_id, o.as_tag_scope,
                   COALESCE(NULLIF(o.Client_name_ID,''), ds.Customer_Id, '') AS client_id
            FROM order_track o
            LEFT JOIN customer_list c1 ON c1.customer_id = o.Client_name_ID
            LEFT JOIN d_setting ds ON ds.d_id = o.d_id_ID
            LEFT JOIN customer_list c2 ON c2.customer_id = ds.Customer_Id
            WHERE " . implode(' AND ', $w) . " ORDER BY o.Order_date, o.Order_id";
    $st = $db->prepare($sql); $st->execute($p);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];

    // 拆批：主單 Qty 含子批次，主單實際量＝Qty－子批次合計
    $childSum = []; $hasChild = [];
    foreach ($rows as $r) {
        if (!empty($r['parent_order_id'])) {
            $pid = (int)$r['parent_order_id'];
            $childSum[$pid] = ($childSum[$pid] ?? 0) + (int)$r['Qty'];
        }
    }
    $groups = [];
    foreach ($rows as $r) {
        $id = (int)$r['Order_id'];
        $q = (int)$r['Qty'];
        $isChild = !empty($r['parent_order_id']);
        $isParent = isset($childSum[$id]);
        if ($isParent) { $q = $q - $childSum[$id]; if ($q <= 0) continue; }
        $oo = trim((string)$r['Order_oo']);
        $part = trim((string)$r['d_id']);
        // 沒有 ERP 訂單號（NA／空白）的訂單不能互相合併，各自獨立成一組
        // 訂單號 NA／空白＝沒有 ERP 訂單，不列入（使用者 2026-12-22）
        if ($oo === '' || strtoupper($oo) === 'NA') continue;
        $key = $oo . '|' . $part;
        if (!isset($groups[$key])) {
            $groups[$key] = [
                'key' => $key, 'oo' => $oo, 'part' => $part, 'part_id' => (int)$r['d_id_ID'],
                'client' => $r['Client_name'], 'client_id' => (string)$r['client_id'], 'c_order' => $r['C_order'], 'tags' => [],
                'order_date' => $r['Order_date'], 'dd' => $r['dd'],
                'lines' => [], 'order_ids' => [], 'closed' => true, 'split' => false,
            ];
        }
        $g = &$groups[$key];
        $rate = (float)$r['exchange_rate'] > 0 ? (float)$r['exchange_rate'] : 1.0;
        $price = (float)$r['unit_price'] * $rate;
        $g['lines'][] = [
            'order_id' => $id, 'qty' => $q, 'process' => trim((string)$r['Processing_items']),
            'price' => round($price, 4), 'rev' => round($price * $q, 2),
            'dd' => $r['dd'], 'rel' => ($isChild || $isParent),
        ];
        $g['order_ids'][] = $id;
        if ((int)$r['as_tag_id'] > 0 && function_exists('ot_astag_label')) {
            $tk = (int)$r['as_tag_id'] . ':' . (string)$r['as_tag_scope'];
            if (!isset($g['tags'][$tk])) { $lb = ot_astag_label($db, $r['as_tag_id'], $r['as_tag_scope']); if ($lb !== '') $g['tags'][$tk] = $lb; }
        }
        if ((int)$r['Order_status'] !== 9) $g['closed'] = false;
        if ($r['dd'] && (!$g['dd'] || $r['dd'] > $g['dd'])) $g['dd'] = $r['dd'];
        unset($g);
    }
    // 群組件數：拆計價（同量、製程或單價不同、非拆批關係）→ 件數只算一份
    foreach ($groups as &$g) {
        $n = count($g['lines']);
        $qtys = array_column($g['lines'], 'qty');
        $rel = (bool)array_filter(array_column($g['lines'], 'rel'));
        $procs = array_unique(array_column($g['lines'], 'process'));
        $prices = array_unique(array_map('strval', array_column($g['lines'], 'price')));
        if ($n >= 2 && !$rel && count(array_unique($qtys)) === 1 && (count($procs) > 1 || count($prices) > 1)) {
            $g['qty'] = max($qtys); $g['split'] = true;
            // 拆計價內「製程＋單價＋數量完全相同」的明細是重複建立（件數只有一份），只留一筆，不重複計入訂單金額
            $seenL = []; $uniq = [];
            foreach ($g['lines'] as $ln) {
                $lk = $ln['process'] . '|' . $ln['price'] . '|' . $ln['qty'];
                if (isset($seenL[$lk])) { $g['dup_lines'] = ($g['dup_lines'] ?? 0) + 1; continue; }
                $seenL[$lk] = 1; $uniq[] = $ln;
            }
            $g['lines'] = $uniq;
        } else {
            $g['qty'] = array_sum($qtys);
        }
        $g['rev'] = round(array_sum(array_column($g['lines'], 'rev')), 2);
        $g['process'] = implode(' ＋ ', array_values(array_filter($procs)));
        $g['no_price'] = ($g['rev'] <= 0);
    }
    unset($g);
    return $groups;
}

/** 已綁定出貨量：order_id => qty（shipment_order_map ＞ is_order_map ＞ is_list.Order_id，同一張出貨只算一次） */
function of_bound_shipped(PDO $db, array $orderIds): array
{
    $out = [];
    if (!$orderIds) return $out;
    foreach (array_chunk($orderIds, 800) as $part) {
        $ph = of_ph($part);
        $sql = "SELECT Order_id, SUM(q) q FROM (
                  SELECT s.Order_id, s.shipped_qty q FROM shipment_order_map s WHERE s.Order_id IN ($ph)
                  UNION ALL
                  SELECT m.Order_id, m.allocated_qty FROM is_order_map m
                   WHERE m.Order_id IN ($ph) AND NOT EXISTS (SELECT 1 FROM shipment_order_map s2 WHERE s2.IS_id=m.IS_id)
                  UNION ALL
                  SELECT il.Order_id, il.Qty FROM is_list il
                   WHERE il.Order_id IN ($ph)
                     AND NOT EXISTS (SELECT 1 FROM shipment_order_map s3 WHERE s3.IS_id=il.IS_id)
                     AND NOT EXISTS (SELECT 1 FROM is_order_map m3 WHERE m3.IS_id=il.IS_id)
                ) t GROUP BY Order_id";
        $st = $db->prepare($sql);
        $st->execute(array_merge($part, $part, $part));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['Order_id']] = (int)$r['q'];
    }
    return $out;
}

/** 追蹤：每個群組的已出量、狀態、比對依據 */
function of_track(PDO $db, array $opt = []): array
{
    $groups = of_load_groups($db, $opt);
    if (!$groups) return ['rows' => [], 'sum' => ['open' => 0, 'late' => 0, 'confirm' => 0, 'soon' => 0, 'unmatched_ship' => 0], 'detail' => null];

    $allIds = [];
    foreach ($groups as $g) foreach ($g['order_ids'] as $i) $allIds[] = $i;
    $bound = of_bound_shipped($db, $allIds);

    // 每個群組先扣已綁定量
    foreach ($groups as &$g) {
        $b = 0; foreach ($g['order_ids'] as $i) $b += ($bound[$i] ?? 0);
        $g['ship_bound'] = $b; $g['ship_auto'] = 0; $g['basis'] = ($b > 0 ? 'bound' : 'none'); $g['guess'] = false;
    }
    unset($g);

    // 未綁定出貨（自動比對池）
    $minDate = min(array_column($groups, 'order_date'));
    $st = $db->prepare("SELECT il.IS_id, il.IS_number, il.Order_date, il.Client_name, il.d_setting_id, il.Product_id, il.Qty, il.Specification, il.Note, il.Content
        FROM is_list il
        WHERE il.Order_date >= ? AND il.Order_id IS NULL
          AND NOT EXISTS (SELECT 1 FROM shipment_order_map s WHERE s.IS_id=il.IS_id)
          AND NOT EXISTS (SELECT 1 FROM is_order_map m WHERE m.IS_id=il.IS_id)
        ORDER BY il.Order_date, il.IS_id");
    $st->execute([$minDate]);
    $ships = $st->fetchAll(PDO::FETCH_ASSOC);

    $keyOfGroup = function ($g) { return $g['part_id'] > 0 ? 'p' . $g['part_id'] : 't' . $g['part'] . '|' . $g['client']; };
    $byKey = [];
    foreach ($groups as $k => $g) $byKey[$keyOfGroup($g)][] = $k;
    foreach ($byKey as &$ks) usort($ks, function ($a, $b) use ($groups) {
        return strcmp($groups[$a]['order_date'] . sprintf('%09d', min($groups[$a]['order_ids'])),
                      $groups[$b]['order_date'] . sprintf('%09d', min($groups[$b]['order_ids'])));
    });
    unset($ks);

    $unmatched = 0; $shipAlloc = []; $poolByKey = [];
    foreach ($ships as $s) {
        $key = ((int)$s['d_setting_id'] > 0) ? 'p' . (int)$s['d_setting_id'] : 't' . trim($s['Product_id']) . '|' . $s['Client_name'];
        $poolByKey[$key][] = $s;
        if (empty($byKey[$key])) { $unmatched++; continue; }
        $left = (int)$s['Qty'];
        if ($left <= 0) continue;
        $cands = $byKey[$key];
        // 第一輪：下單日不晚於出貨日且還沒出齊的，最舊的優先；第二輪放寬日期（ERP 訂單常晚於出貨才補建）
        foreach ([true, false] as $strict) {
            foreach ($cands as $k) {
                if ($left <= 0) break;
                $g = &$groups[$k];
                if (($strict && $g['order_date'] > $s['Order_date']) || $g['closed']) { unset($g); continue; }
                $remain = $g['qty'] - $g['ship_bound'] - $g['ship_auto'];
                if ($remain > 0) {
                    $take = min($remain, $left);
                    $g['ship_auto'] += $take; $left -= $take;
                    $shipAlloc[$s['IS_id']][] = [$k, $take];
                    if ($g['basis'] !== 'bound') $g['basis'] = 'auto';
                    // 歧義：同一批候選裡另有「還沒出齊且製程不同」的訂單，這筆出貨可能配錯製程
                    foreach ($cands as $k2) {
                        if ($k2 === $k) continue;
                        $o = $groups[$k2];
                        if (!$o['closed'] && $o['process'] !== $g['process'] && ($o['qty'] - $o['ship_bound'] - $o['ship_auto']) > 0) {
                            $groups[$k]['amb'] = true; $groups[$k2]['amb'] = true;
                        }
                    }
                }
                unset($g);
            }
            if ($left <= 0) break;
        }
        if ($left > 0) $unmatched++;
    }

    // 出貨明細（只在指定群組時才組，給「看出貨」展開用）
    $detail = null;
    if (!empty($opt['detail_key']) && isset($groups[$opt['detail_key']])) {
        $dk = $opt['detail_key']; $kk = $keyOfGroup($groups[$dk]);
        $gk = $byKey[$kk] ?? [$dk];
        $idToG = []; $ids = [];
        foreach ($gk as $k) foreach ($groups[$k]['order_ids'] as $i) { $idToG[$i] = $k; $ids[] = $i; }
        $matched = []; $others = [];
        // 已綁定的出貨（含同料號其他訂單）
        if ($ids) {
            $ph = of_ph($ids);
            $st2 = $db->prepare("SELECT t.Order_id, t.IS_id, t.q, il.IS_number, il.Order_date, il.Specification, il.Note, il.Content FROM (
                  SELECT s.Order_id, s.IS_id, s.shipped_qty q FROM shipment_order_map s WHERE s.Order_id IN ($ph)
                  UNION ALL SELECT m.Order_id, m.IS_id, m.allocated_qty FROM is_order_map m WHERE m.Order_id IN ($ph) AND NOT EXISTS (SELECT 1 FROM shipment_order_map s2 WHERE s2.IS_id=m.IS_id)
                  UNION ALL SELECT il2.Order_id, il2.IS_id, il2.Qty FROM is_list il2 WHERE il2.Order_id IN ($ph)
                     AND NOT EXISTS (SELECT 1 FROM shipment_order_map s3 WHERE s3.IS_id=il2.IS_id) AND NOT EXISTS (SELECT 1 FROM is_order_map m3 WHERE m3.IS_id=il2.IS_id)
                ) t JOIN is_list il ON il.IS_id = t.IS_id ORDER BY il.Order_date, il.IS_id");
            $st2->execute(array_merge($ids, $ids, $ids));
            foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $tg = $idToG[(int)$r['Order_id']] ?? null;
                $row = ['is' => $r['IS_number'], 'date' => $r['Order_date'], 'qty' => (int)$r['q'], 'basis' => '已綁定', 'spec' => (string)$r['Specification'], 'note' => implode(' ／ ', array_filter([trim((string)$r['Note']), trim((string)$r['Content'])]))];
                if ($tg === $dk) $matched[] = $row;
                else { $row['to'] = $groups[$tg]['oo'] ?? ''; $others[] = $row; }
            }
        }
        // 自動比對池
        foreach (($poolByKey[$kk] ?? []) as $sr) {
            $al = $shipAlloc[$sr['IS_id']] ?? [];
            $mine = 0; $tos = [];
            foreach ($al as $a) { if ($a[0] === $dk) $mine += $a[1]; else $tos[] = $groups[$a[0]]['oo'] . '（' . $a[1] . '）'; }
            $row = ['is' => $sr['IS_number'], 'date' => $sr['Order_date'], 'qty' => (int)$sr['Qty'], 'basis' => '自動比對', 'spec' => (string)$sr['Specification'], 'note' => implode(' ／ ', array_filter([trim((string)$sr['Note']), trim((string)$sr['Content'])]))];
            if ($mine > 0) { $row['alloc'] = $mine; $matched[] = $row; }
            if ($mine < (int)$sr['Qty']) {
                $o = $row; unset($o['alloc']); $o['qty'] = (int)$sr['Qty'] - $mine;
                $o['to'] = $tos ? implode('、', $tos) : '未配對'; $others[] = $o;
            }
        }
        usort($matched, function ($a, $b) { return strcmp($a['date'], $b['date']); });
        usort($others, function ($a, $b) { return strcmp($b['date'], $a['date']); });
        $detail = ['matched' => $matched, 'others' => array_slice($others, 0, 60)];
    }

    // 狀態與信心
    $today = date('Y-m-d');
    $rows = []; $sum = ['open' => 0, 'late' => 0, 'confirm' => 0, 'soon' => 0, 'unmatched_ship' => $unmatched];
    foreach ($byKey as $key => $ks) {
        $openCnt = 0; $procSet = [];
        foreach ($ks as $k) {
            $g = $groups[$k];
            if (!$g['closed'] && ($g['ship_bound'] + $g['ship_auto']) < $g['qty']) { $openCnt++; $procSet[$g['process']] = 1; }
        }
        foreach ($ks as $k) {
            $g = &$groups[$k];
            $shipped = $g['ship_bound'] + $g['ship_auto'];
            $g['shipped'] = $shipped;
            $g['left'] = max(0, $g['qty'] - $shipped);
            $done = $g['closed'] || $shipped >= $g['qty'];
            if ($done) { $g['status'] = 'done'; $g['status_text'] = $g['closed'] ? '已結案' : '已出齊'; }
            elseif ($shipped > 0) { $g['status'] = 'part'; $g['status_text'] = '部分已出'; }
            else { $g['status'] = 'none'; $g['status_text'] = '未出'; }
            $late = (!$done && $g['dd'] && $g['dd'] < $today);
            $g['late_days'] = $late ? (int)((strtotime($today) - strtotime($g['dd'])) / 86400) : 0;
            $g['soon'] = (!$done && $g['dd'] && $g['dd'] >= $today && $g['dd'] <= date('Y-m-d', strtotime('+7 days')));
            // 待確認：同料號同時有 2 張以上未出訂單、且製程不同，而且這張是靠自動比對配的
            $g['confirm'] = !empty($g['amb']) && !$done;
            if ($g['confirm']) { $g['status'] = 'confirm'; $g['status_text'] = '待確認'; }
            if (!$done) { $sum['open']++; if ($late) $sum['late']++; if ($g['soon']) $sum['soon']++; }
            if ($g['confirm']) $sum['confirm']++;
            $note = [];
            if ($g['ship_bound'] > 0) $note[] = '已綁定出貨 ' . $g['ship_bound'];
            if ($g['ship_auto'] > 0) $note[] = '自動比對 ' . $g['ship_auto'];
            if ($g['split']) $note[] = '同單同料號 ' . count($g['lines']) . ' 筆明細（製程分開計價）件數以 1 份計' . (!empty($g['dup_lines']) ? '；另有 ' . $g['dup_lines'] . ' 筆製程／單價／數量完全相同的重複明細不重複計入' : '');
            if ($g['confirm']) $note[] = '同料號另有製程不同的訂單，這批出貨靠自動比對配到此單，可能配錯製程，請確認';
            if (!$note) $note[] = ($done ? '' : '尚無對應出貨');
            $g['note'] = implode('；', array_filter($note));
            $rows[] = $g;
            unset($g);
        }
    }
    // 依 ERP 訂單號由新到舊（使用者 2026-12-22）
    usort($rows, function ($a, $b) { return strcmp((string)$b['oo'], (string)$a['oo']) ?: strcmp((string)$a['part'], (string)$b['part']); });
    return ['rows' => $rows, 'sum' => $sum, 'detail' => $detail];
}

/** 成本：每個群組的材料／外發加工（移轉憑單）與毛利 */
function of_cost(PDO $db, array $opt = []): array
{
    $tr = of_track($db, $opt);
    $groups = [];
    foreach ($tr['rows'] as $g) $groups[$g['key']] = $g;
    if (!$groups) return ['rows' => [], 'sum' => []];

    $ooList = []; $ooParts = []; $idToKey = [];
    foreach ($groups as $k => $g) {
        $ooList[$g['oo']] = 1; $ooParts[$g['oo']][$g['part']] = $k;
        foreach ($g['order_ids'] as $i) $idToKey[$i] = $k;
    }
    $oos = array_keys($ooList);

    $internal = [];
    try { $internal = $db->query("SELECT maker_id_no FROM maker_list WHERE internal=1")->fetchAll(PDO::FETCH_COLUMN) ?: []; } catch (Throwable $e) {}
    $internalSet = array_flip($internal);

    // 憑單一次掃出（order_no 沒有索引，分批 IN 會全表掃很多次；一次範圍掃描只要幾十毫秒）
    $minOO = min($oos);
    $amtSql = "COALESCE(t.process_amount, IF(t.modified_unit_price>0,t.modified_unit_price,t.price) * COALESCE(NULLIF(t.paid_qty,0),NULLIF(t.transfer_qty,0),0))";
    $qSql = "COALESCE(NULLIF(t.paid_qty,0), NULLIF(t.transfer_qty,0), 0)";
    $ooSet = array_flip($oos);
    $trows = [];
    $st = $db->prepare("SELECT t.order_no, t.bom, t.bom_sn, t.product_id, t.maker_from, $amtSql AS amt, $qSql AS q
        FROM bom_ing_transfer_log t WHERE t.order_no >= ?");
    $st->execute([$minOO]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { if (isset($ooSet[$r['order_no']])) $trows[] = $r; }
    // 沒有 order_no 的憑單：退回用製令綁定的訂單（bom.o_order_id）
    $bomOrd = [];
    foreach ($db->query("SELECT bom, o_order_id FROM bom WHERE o_order_id IS NOT NULL AND o_order_id <> ''")->fetchAll(PDO::FETCH_NUM) as $r) {
        if (isset($idToKey[(int)$r[1]])) $bomOrd[$r[0]] = (int)$r[1];
    }
    if ($bomOrd) {
        $st = $db->prepare("SELECT t.bom, t.bom_sn, t.product_id, t.maker_from, $amtSql AS amt, $qSql AS q
            FROM bom_ing_transfer_log t WHERE (t.order_no IS NULL OR t.order_no = '') AND t.transfer_date >= ?");
        $st->execute([date('Y-m-d', strtotime($opt['since'] ?? '-12 months') - 180 * 86400)]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!isset($bomOrd[$r['bom']])) continue;
            $r['order_no'] = null; $r['oid'] = $bomOrd[$r['bom']]; $trows[] = $r;
        }
    }

    // 製程歸類（材料／客供）
    $boms = array_values(array_unique(array_column($trows, 'bom')));
    $pno = [];
    foreach (array_chunk($boms, 1000) as $part) {
        $st = $db->prepare("SELECT bom, bom_sn, process_no FROM bom_ing WHERE bom IN (" . of_ph($part) . ")");
        $st->execute($part);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $pno[$r['bom'] . '|' . $r['bom_sn']] = (int)$r['process_no'];
    }
    $matSet = array_flip(of_material_process_nos());
    $costBy = []; $unattr = 0; $unattrAmt = 0.0; $stepAmt = []; $stepQty = []; $gBoms = [];
    foreach ($trows as $r) {
        $amt = (float)$r['amt'];
        $k = null;
        if (!empty($r['order_no'])) {
            $oo = $r['order_no'];
            if (isset($ooParts[$oo][trim((string)$r['product_id'])])) $k = $ooParts[$oo][trim((string)$r['product_id'])];
            elseif (isset($ooParts[$oo]) && count($ooParts[$oo]) === 1) $k = reset($ooParts[$oo]);
        } elseif (!empty($r['oid'])) {
            $k = $idToKey[(int)$r['oid']] ?? null;
        }
        if ($k !== null) $gBoms[$k][$r['bom']] = 1;                       // 這張製令屬於這個訂單群組（含廠內製程的憑單）
        if (isset($internalSet[$r['maker_from']])) continue;              // 廠內不計金額
        $sk = $r['bom'] . '|' . $r['bom_sn'];
        $stepAmt[$sk] = ($stepAmt[$sk] ?? 0) + $amt;
        if ((float)$r['amt'] > 0) $stepQty[$sk] = ($stepQty[$sk] ?? 0) + (int)$r['q'];   // 單價＝正數金額合計 ÷ 數量（負數是折讓／調整，不進數量）
        if ($k === null) { $unattr++; $unattrAmt += $amt; continue; }
        $pn = $pno[$sk] ?? 0;
        if (in_array($pn, of_no_cost_process_nos(), true)) continue;
        $kind = isset($matSet[$pn]) ? 'mat' : 'out';
        $costBy[$k][$kind] = ($costBy[$k][$kind] ?? 0) + $amt;
        $costBy[$k]['n'] = ($costBy[$k]['n'] ?? 0) + 1;
    }
    // 其他綁定來源：bom.o_order_id、bom_order_process_map（只用來「找出這張訂單有哪些製令」，不影響金額來源）
    foreach ($bomOrd as $bm => $oid) { if (isset($idToKey[$oid])) $gBoms[$idToKey[$oid]][$bm] = 1; }
    $allIds = array_keys($idToKey);
    foreach (array_chunk($allIds, 800) as $part) {
        $st = $db->prepare("SELECT bom, Order_id FROM bom_order_process_map WHERE Order_id IN (" . of_ph($part) . ")");
        $st->execute($part);
        foreach ($st->fetchAll(PDO::FETCH_NUM) as $r) { if (isset($idToKey[(int)$r[1]])) $gBoms[$idToKey[(int)$r[1]]][$r[0]] = 1; }
    }
    // 每張製令的製程清單（缺金額偵測＋綁定製程檢視）
    $allBoms = [];
    foreach ($gBoms as $bs) foreach ($bs as $bm => $_) $allBoms[$bm] = 1;
    $allBoms = array_keys($allBoms);
    $stepRows = [];
    foreach (array_chunk($allBoms, 1000) as $part) {
        $st = $db->prepare("SELECT bi.bom, bi.bom_ing_fid, bi.bom_sn, bi.process_no, pn.ProcessName AS pname, pn.process_type_id AS ptype, bi.maker_id_no, ml.maker_id AS mname, ml.internal AS mint
            FROM bom_ing bi LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
            LEFT JOIN maker_list ml ON ml.maker_id_no = bi.maker_id_no
            WHERE bi.bom IN (" . of_ph($part) . ") ORDER BY bi.bom, bi.bom_sn");
        $st->execute($part);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $stepRows[$r['bom']][] = $r;
    }

    // BOM 數量（有時多批合併或多做庫存）：成本一律「單價 × 本單分配數量」，不是整張 BOM 的總金額
    $bomQty = []; $bomClosed = [];
    foreach (array_chunk($allBoms, 1000) as $part) {
        $st = $db->prepare("SELECT bom, sqty, processing_state FROM bom WHERE bom IN (" . of_ph($part) . ")");
        $st->execute($part);
        foreach ($st->fetchAll(PDO::FETCH_NUM) as $r) { $bomQty[$r[0]] = (int)$r[1]; $bomClosed[$r[0]] = ((string)$r[2] === '1'); }
    }
    $typeNames = []; foreach (ofi_process_types($db) as $pt) $typeNames[(int)$pt['id']] = $pt['name'];
    ofi_ensure($db);
    $iRules = ofi_rules($db);
    $iOld = ofi_old_prices($db);
    $rows = []; $S = ['rev' => 0, 'mat' => 0, 'out' => 0, 'inh' => 0, 'n_done' => 0];
    foreach ($groups as $k => $g) {
        $rev = (float)$g['rev'];
        $g['boms'] = isset($gBoms[$k]) ? array_keys($gBoms[$k]) : [];
        // 這張訂單分配到每張 BOM 的數量＝訂單數量 × 該 BOM 數量占本單全部 BOM 數量的比例
        $sumQ = 0; foreach ($g['boms'] as $bm) $sumQ += max(0, $bomQty[$bm] ?? 0);
        $alloc = []; $nb = count($g['boms']);
        foreach ($g['boms'] as $bm) {
            $alloc[$bm] = $sumQ > 0 ? (int)round((int)$g['qty'] * max(0, $bomQty[$bm] ?? 0) / $sumQ) : ($nb > 0 ? (int)round((int)$g['qty'] / $nb) : 0);
        }
        $g['bom_info'] = [];
        $gFinal = ($g['status'] === 'done');      // 訂單已出齊／結案：其製令視同已結案，可更正廠商
        foreach ($g['boms'] as $bm) $g['bom_info'][] = ['bom' => $bm, 'qty' => (int)($bomQty[$bm] ?? 0), 'alloc' => $alloc[$bm], 'closed' => ($gFinal || !empty($bomClosed[$bm]))];
        $steps = []; $missing = 0; $inh = 0.0; $inhNo = 0; $mat = 0.0; $out = 0.0;
        foreach ($g['boms'] as $bm) {
            $bomStart = count($steps);
            // 連續同廠商的製程分成一組：通常整組只有第一道或最後一道有金額（一個價格包含後面接續的製程）
            $runOk = []; $cur = []; $curMk = null;
            $flush = function () use (&$cur, &$runOk, &$stepAmt, $bm) {
                if (!$cur) return;
                $has = false;
                foreach ([reset($cur), end($cur)] as $x) { $a = $stepAmt[$bm . '|' . $x] ?? null; if ($a !== null && abs($a) > 0.0001) $has = true; }
                foreach ($cur as $x) $runOk[$x] = $has;
                $cur = [];
            };
            foreach (($stepRows[$bm] ?? []) as $sr0) {
                $mk = (string)$sr0['maker_id_no'];
                if ($mk === '' || $mk !== $curMk) { $flush(); $curMk = $mk === '' ? null : $mk; }
                if ($mk !== '') $cur[] = $sr0['bom_sn'];
            }
            $flush();
            foreach (($stepRows[$bm] ?? []) as $sr) {
                $pn = (int)$sr['process_no']; $sk = $bm . '|' . $sr['bom_sn'];
                $amtS = $stepAmt[$sk] ?? null;
                if (in_array($pn, of_no_cost_process_nos(), true)) { $kind = 'free'; }
                elseif ((string)$sr['maker_id_no'] === '') { $kind = 'nomaker'; }
                elseif ((int)$sr['mint'] === 1) { $kind = 'inhouse'; }
                elseif (isset($matSet[$pn])) { $kind = 'mat'; }
                else { $kind = 'out'; }
                $need = in_array($kind, ['out', 'mat', 'nomaker'], true);   // 未指定廠商也要有金額才算有資料（不能直接當 0 元）
                $ok = $need ? ($amtS !== null && abs($amtS) > 0.0001) : true;
                // 未指定廠商且沒有憑單金額：自動代入同料號同製程數量相近的外包舊價（標「自動(舊價)」，計入外發）
                $autoOld = null;
                if ($kind === 'nomaker' && !$ok && (int)$alloc[$bm] > 0 && !empty($iOld[$g['part'] . '|' . $pn])) {
                    foreach ($iOld[$g['part'] . '|' . $pn] as $o) {
                        if ($o['qty'] >= $alloc[$bm] * 0.5 && $o['qty'] <= $alloc[$bm] * 2) { $autoOld = $o; break; }
                    }
                }
                // 同廠商連續製程中，第一道或最後一道有金額＝整組一個價，其餘沒金額的標「忽略」不算缺金額
                $merged = ($kind === 'out' && !$ok && !empty($runOk[$sr['bom_sn']]));
                if ($merged) $ok = true;
                if (!$merged && $kind === 'out' && !$ok && (int)$alloc[$bm] > 0 && !empty($iOld[$g['part'] . '|' . $pn])) {
                    foreach ($iOld[$g['part'] . '|' . $pn] as $o) {     // 有指定廠商但沒金額：優先同廠商、數量相近的舊價
                        if ($o['qty'] >= $alloc[$bm] * 0.5 && $o['qty'] <= $alloc[$bm] * 2 && $o['maker'] === (string)$sr['mname']) { $autoOld = $o; break; }
                    }
                    if (!$autoOld) foreach ($iOld[$g['part'] . '|' . $pn] as $o) {
                        if ($o['qty'] >= $alloc[$bm] * 0.5 && $o['qty'] <= $alloc[$bm] * 2) { $autoOld = $o; break; }
                    }
                }
                if ($need && !$ok && !$autoOld) $missing++;
                $unitS = ($need && $amtS !== null && ($stepQty[$sk] ?? 0) > 0) ? round($amtS / $stepQty[$sk], 4) : null;
                // 本單金額：憑單數量與 BOM 數量相近(0.1～3 倍，含分批只轉出一部分)＝依「單價 × 分配數量」（BOM 比訂單多＝多做庫存或合併多批，只算本單那份）；
                // 數量對不上（例：材料整批記 1 個）＝依 BOM 比例分攤憑單實際總額，避免單價×數量算出離譜的金額
                $bq = (int)($bomQty[$bm] ?? 0); $sq = (int)($stepQty[$sk] ?? 0); $al = (int)$alloc[$bm];
                $mine = null; $uShow = $unitS;
                if ($need && $ok) {
                    if ($unitS !== null && ($bq <= 0 || ($sq >= max(3, 0.1 * $bq) && $sq <= 3 * $bq))) { $mine = $unitS * $al; }
                    else { $share = $bq > 0 ? min(1, $al / $bq) : 1; $mine = (float)$amtS * $share; $uShow = $al > 0 ? $mine / $al : null; }
                }
                $st = ['bom' => $bm, 'fid' => (int)$sr['bom_ing_fid'], 'sn' => (int)$sr['bom_sn'], 'process' => (string)$sr['pname'], 'pno' => $pn, 'maker' => (string)$sr['mname'], 'mid' => (string)$sr['maker_id_no'],
                       'ptype' => (int)$sr['ptype'], 'kind' => $kind, 'amt' => $mine !== null ? round($mine) : null, 'amt_actual' => ($need && $amtS !== null) ? round($amtS) : null, 'ok' => $ok,
                       'unit' => $uShow !== null ? round($uShow, 2) : null, 'alloc' => $al];
                if ($merged) { $st['merged'] = true; $st['amt'] = null; $st['unit'] = null; }
                if ($autoOld) {
                    $mine = $autoOld['unit'] * $al; $st['amt'] = round($mine); $st['unit'] = round($autoOld['unit'], 2);
                    $st['auto_old'] = true; $st['srcnote'] = '自動帶入舊價：' . $autoOld['bom'] . '　' . $autoOld['date'] . '　數量 ' . $autoOld['qty'] . '　' . $autoOld['maker'];
                }
                if ($mine !== null) { if ($kind === 'mat') $mat += $mine; else $out += $mine; }
                if ($kind === 'inhouse') {     // 廠內製程：估價（設定／舊價自動代入／預設），估不出來就標未計價，不當 0 元
                    $e = ofi_estimate($db, $iRules, $iOld, (int)$g['part_id'], (string)$g['part'], $pn, (int)$alloc[$bm]);
                    if ($e && isset($e['mult'])) { $st['est'] = false; $st['mult'] = $e['mult']; $st['src'] = 'mult'; $st['srcnote'] = $e['note']; }
                    elseif ($e) { $st['est'] = true; $st['unit'] = $e['unit']; $st['amt'] = round($e['unit'] * $alloc[$bm]); $st['src'] = $e['src']; $st['srcnote'] = $e['note']; $inh += $st['amt']; }
                    else { $st['est'] = false; $inhNo++; }
                }
                $steps[] = $st;
            }
            // 倍數設定的廠內製程：同一張 BOM 內「參照製程大類」的單價合計 × 倍數
            for ($i = $bomStart; $i < count($steps); $i++) {
                if (empty($steps[$i]['mult'])) continue;
                $mu = $steps[$i]['mult']; $ref = 0.0; $hit = false;
                for ($j = $bomStart; $j < count($steps); $j++) {
                    $x = $steps[$j];
                    if ($j === $i || $x['ptype'] !== $mu['type'] || !in_array($x['kind'], ['out', 'mat', 'nomaker'], true) || $x['unit'] === null) continue;
                    $ref += (float)$x['unit']; $hit = true;
                }
                if ($hit) {
                    $u = round($ref * $mu['k'], 2);
                    $steps[$i]['est'] = true; $steps[$i]['unit'] = $u; $steps[$i]['amt'] = round($u * $steps[$i]['alloc']);
                    $steps[$i]['srcnote'] = $steps[$i]['srcnote'] . '：同張 BOM「' . ($typeNames[$mu['type']] ?? $mu['type']) . '」大類單價合計 ' . round($ref, 2) . ' × ' . $mu['k'];
                    $inh += $steps[$i]['amt'];
                } else { $steps[$i]['srcnote'] .= '：同張 BOM 內找不到參照製程大類的單價'; $inhNo++; }
            }
        }
        $mat = round($mat); $out = round($out);
        $inh = round($inh);
        $cost = $mat + $out + $inh;
        $has = ($mat + $out + $inh) != 0;
        $g['mat'] = $mat; $g['out'] = $out; $g['inh'] = $inh; $g['inh_no'] = $inhNo; $g['cost'] = $cost; $g['has_cost'] = $has;
        $g['profit'] = ($has && $rev > 0) ? round($rev - $cost) : null;
        $g['rate'] = ($has && $rev > 0) ? round(($rev - $cost) / $rev * 100, 1) : null;
        $g['steps'] = $steps; $g['missing'] = $missing; $g['steps_total'] = count($steps);
        if ($missing > 0) $S['n_missing'] = ($S['n_missing'] ?? 0) + 1;
        $g['final'] = in_array($g['status'], ['done'], true);   // 已出齊／結案才算最終毛利，其餘為進行中暫估
        if ($has && $rev > 0 && $g['final']) { $S['rev'] += $rev; $S['mat'] += $mat; $S['out'] += $out; $S['inh'] += $inh; $S['n_done']++; }
        $rows[] = $g;
    }
    usort($rows, function ($a, $b) { return strcmp((string)$b['oo'], (string)$a['oo']) ?: strcmp((string)$a['part'], (string)$b['part']); });
    $S['profit'] = $S['rev'] - $S['mat'] - $S['out'] - $S['inh'];
    $S['rate'] = $S['rev'] > 0 ? round($S['profit'] / $S['rev'] * 100, 1) : null;
    $S['unattr'] = $unattr; $S['unattr_amt'] = round($unattrAmt);
    return ['rows' => $rows, 'sum' => $S];
}


/** 輸出層篩選：客戶(名稱或代號)、關鍵字(料號/訂單號/客戶單號)、標籤(複選 OR)、廠商(名稱或代號，需有 steps) */
function of_filter_rows(array $rows, array $f): array
{
    $cl = mb_strtolower(trim((string)($f['client'] ?? '')));
    $kw = mb_strtolower(trim((string)($f['kw'] ?? '')));
    $vd = mb_strtolower(trim((string)($f['vendor'] ?? '')));
    $tags = array_filter((array)($f['tags'] ?? []));
    if ($cl === '' && $kw === '' && $vd === '' && !$tags) return $rows;
    $out = [];
    foreach ($rows as $g) {
        if ($cl !== '' && mb_strpos(mb_strtolower($g['client'] . ' ' . $g['client_id']), $cl) === false) continue;
        if ($kw !== '' && mb_strpos(mb_strtolower($g['part'] . ' ' . $g['oo'] . ' ' . $g['c_order']), $kw) === false) continue;
        if ($tags && !array_intersect($tags, array_keys($g['tags']))) continue;
        if ($vd !== '') {
            $hit = false;
            foreach (($g['steps'] ?? []) as $st) { if (mb_strpos(mb_strtolower($st['maker'] . ' ' . $st['mid']), $vd) !== false) { $hit = true; break; } }
            if (!$hit) continue;
        }
        $out[] = $g;
    }
    return $out;
}

/** 標籤選項與數量（依目前的客戶／關鍵字／廠商篩選後、尚未套標籤篩選的資料） */
function of_tag_opts(array $rows): array
{
    $c = []; $lab = [];
    foreach ($rows as $g) foreach ($g['tags'] as $k => $l) { $c[$k] = ($c[$k] ?? 0) + 1; $lab[$k] = $l; }
    arsort($c);
    $o = [];
    foreach ($c as $k => $n) $o[] = ['key' => $k, 'label' => $lab[$k], 'n' => $n];
    return $o;
}

/** 追蹤頁卡片數字（以篩選後的資料計） */
function of_track_sum(array $rows): array
{
    $s = ['open' => 0, 'late' => 0, 'confirm' => 0, 'soon' => 0];
    foreach ($rows as $g) {
        if ($g['status'] !== 'done') { $s['open']++; if ($g['late_days'] > 0) $s['late']++; if (!empty($g['soon'])) $s['soon']++; }
        if ($g['status'] === 'confirm') $s['confirm']++;
    }
    return $s;
}

/** 成本頁卡片數字（以篩選後的資料計；只有已出齊且有成本的才算毛利） */
function of_cost_sum(array $rows): array
{
    $S = ['rev' => 0, 'mat' => 0, 'out' => 0, 'inh' => 0, 'n_done' => 0, 'n_missing' => 0];
    foreach ($rows as $g) {
        if (!empty($g['missing'])) $S['n_missing']++;
        if ($g['has_cost'] && $g['rev'] > 0 && $g['final']) { $S['rev'] += $g['rev']; $S['mat'] += $g['mat']; $S['out'] += $g['out']; $S['inh'] += $g['inh']; $S['n_done']++; }
    }
    $S['profit'] = $S['rev'] - $S['mat'] - $S['out'] - $S['inh'];
    $S['rate'] = $S['rev'] > 0 ? round($S['profit'] / $S['rev'] * 100, 1) : null;
    return $S;
}

}
