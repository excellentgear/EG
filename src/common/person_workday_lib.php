<?php
/**
 * 個人上班日判定（給「連續休假只畫在上班日」用）＋行事曆重複事件展開。
 *
 * 為什麼需要：
 *  ① 國定假日(event_category.day_type='s')在資料庫常只存「第一年那一筆」，靠 recurrence_type=yearly 重複到之後的年份，
 *     行事曆頁 events.php 會展開重複規則，但首頁等自己查 evenement 的地方沒展開，假日就不見了。
 *  ② 連續請假（例如 10/1～12/31）不該把週六、週日、國定假日也畫成請假；每個人的上班日依「排班」而不同
 *     （roster_shift_assign，固定班別排班），沒有排班的人依公司行事曆（週一~五＋補班日，扣國定假日）。
 *
 * 只做「顯示判斷」，不寫入任何資料，也不改請假時數的算法（leave_lib.php 另有一套）。
 * 展開重複規則的算法與 src/store/events.php 完全相同（逐次累加 DateInterval、不看 recurrence_interval）。
 */
if (!function_exists('eg_pwd_instances')) {

    /**
     * 展開一列 evenement（含重複規則）落在 [$from,$to]（Y-m-d）內的每一個實例。
     * @return array[] 每個實例 ['s'=>起日 Y-m-d,'e'=>迄日 Y-m-d,'sdt'=>起 Y-m-d H:i:s,'edt'=>迄或 null,'n'=>第幾次(0=原事件)]
     */
    function eg_pwd_instances(array $r, string $from, string $to): array {
        $out = [];
        try {
            $s = new DateTime((string)$r['start']);
            $e = !empty($r['end']) ? new DateTime((string)$r['end']) : null;
        } catch (Throwable $x) { return []; }
        $push = function (DateTime $s, ?DateTime $e, int $n) use (&$out, $from, $to) {
            $a = $s->format('Y-m-d');
            $b = $e ? $e->format('Y-m-d') : $a;
            if ($b < $a) $b = $a;
            if ($a <= $to && $b >= $from) {
                $out[] = ['s' => $a, 'e' => $b, 'sdt' => $s->format('Y-m-d H:i:s'), 'edt' => $e ? $e->format('Y-m-d H:i:s') : null, 'n' => $n];
            }
        };
        $push($s, $e, 0);
        $type = $r['recurrence_type'] ?? null;
        $cnt = (int)($r['recurrence_count'] ?? 0);
        $map = ['daily' => 'P1D', 'weekly' => 'P1W', 'monthly' => 'P1M', 'yearly' => 'P1Y'];
        if ($type && $cnt > 0 && isset($map[$type])) {
            try {
                $iv = new DateInterval($map[$type]);
                $cs = clone $s; $ce = $e ? clone $e : null;
                for ($i = 1; $i <= $cnt && $i <= 400; $i++) {
                    $cs->add($iv); if ($ce) $ce->add($iv);
                    if ($cs->format('Y-m-d') > $to) break;         // 已超過查詢範圍，後面只會更晚
                    $push($cs, $ce, $i);
                }
            } catch (Throwable $x) {}
        }
        return $out;
    }

    /** 公司行事曆的休假日(s)／補班日(m)集合（含展開重複規則；起迄日都算在內，與 calendar.php 的上班日計算一致）。 */
    function eg_pwd_cal_sets(PDO $db, string $from, string $to): array {
        static $cache = [];
        $ck = $from . '|' . $to;
        if (isset($cache[$ck])) return $cache[$ck];
        $hol = []; $mk = [];
        try {
            $rows = $db->query("SELECT e.start, e.end, e.recurrence_type, e.recurrence_count, ec.day_type
                                FROM evenement e JOIN event_category ec ON ec.id = e.category_id
                                WHERE ec.day_type IN ('s','m')")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                foreach (eg_pwd_instances($r, $from, $to) as $in) {
                    $guard = 0;
                    for ($t = strtotime($in['s']); $t <= strtotime($in['e']) && $guard++ < 400; $t += 86400) {
                        $d = date('Y-m-d', $t);
                        if ($d < $from || $d > $to) continue;
                        if ($r['day_type'] === 's') $hol[$d] = true; else $mk[$d] = true;
                    }
                }
            }
        } catch (Throwable $x) { error_log('eg_pwd_cal_sets: ' . $x->getMessage()); }
        return $cache[$ck] = ['holidays' => $hol, 'makeups' => $mk];
    }

    /**
     * 這些人的排班（固定班別排班）。回傳 [user_id => ['min'=>最早排班日,'max'=>最晚排班日,'days'=>[日期=>true]（只含 $from~$to）]]。
     * min/max 取該人全部排班，用來判斷「這一天有沒有落在他的排班涵蓋範圍內」——
     * 排班只排到某個範圍，範圍外（例如排班表尚未建立的年度）要退回公司行事曆，不能一律當成沒上班。
     */
    function eg_pwd_rosters(PDO $db, array $uids, string $from, string $to): array {
        $uids = array_values(array_unique(array_filter(array_map('intval', $uids))));
        $out = [];
        if (!$uids) return $out;
        $in = implode(',', $uids);
        try {
            foreach ($db->query("SELECT user_id, MIN(work_date) mn, MAX(work_date) mx FROM roster_shift_assign WHERE user_id IN ($in) GROUP BY user_id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(int)$r['user_id']] = ['min' => (string)$r['mn'], 'max' => (string)$r['mx'], 'days' => []];
            }
            if ($out) {
                $st = $db->prepare("SELECT user_id, work_date FROM roster_shift_assign WHERE user_id IN ($in) AND work_date BETWEEN ? AND ?");
                $st->execute([$from, $to]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['user_id']]['days'][(string)$r['work_date']] = true;
            }
        } catch (Throwable $x) { error_log('eg_pwd_rosters: ' . $x->getMessage()); }
        return $out;
    }

    /**
     * 這個人在這一天是不是「不上班」。
     *  - 這天落在他的排班範圍內：有排班且不是國定假日＝上班，其餘（週六日沒排、國定假日）＝不上班
     *  - 沒有排班（或日期在排班範圍外）：公司行事曆——補班日上班；週六日不上班；休假日不上班
     */
    function eg_pwd_is_off(array $cal, ?array $roster, string $d): bool {
        $isHol = isset($cal['holidays'][$d]);
        if ($roster && $d >= $roster['min'] && $d <= $roster['max']) {
            return !(isset($roster['days'][$d]) && !$isHol);
        }
        if (isset($cal['makeups'][$d])) return false;
        $dow = (int)date('w', strtotime($d));
        if ($dow === 0 || $dow === 6) return true;
        return $isHol;
    }

    /**
     * 某人（或多位發生者）在 [$s,$e]（含頭尾，Y-m-d）內「不上班」的日期清單。
     * 多位發生者時，只有「每個人都不上班」的日子才算（只要有一個人上班，該日就留著畫）。
     * 整段全是不上班日時回空陣列（寧可照舊畫一整條，也不要讓這筆假從畫面上消失）。
     * @param array $rosters eg_pwd_rosters() 的結果；$cal 是 eg_pwd_cal_sets() 的結果
     */
    function eg_pwd_off_days(array $cal, array $rosters, array $uids, string $s, string $e): array {
        $uids = array_values(array_unique(array_filter(array_map('intval', $uids))));
        $off = []; $total = 0;
        $guard = 0;
        for ($t = strtotime($s); $t <= strtotime($e) && $guard++ < 800; $t += 86400) {
            $d = date('Y-m-d', $t); $total++;
            if (!$uids) { if (eg_pwd_is_off($cal, null, $d)) $off[] = $d; continue; }
            $allOff = true;
            foreach ($uids as $u) { if (!eg_pwd_is_off($cal, $rosters[$u] ?? null, $d)) { $allOff = false; break; } }
            if ($allOff) $off[] = $d;
        }
        return count($off) >= $total ? [] : $off;
    }
}
