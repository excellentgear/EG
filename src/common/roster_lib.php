<?php
/**
 * roster_lib.php — 通用輪值排班引擎（掃地/值日/現場班別皆共用）
 *
 * 設計重點：
 *  - 「日期 × 職務欄(lane)」的格子模型：男廁/女廁是兩欄、早班/晚班是兩欄，單欄則退化成單純輪值。
 *  - 排班結果「物化」寫入 roster_assignment；過去(<今天)一律凍結，離職/改人只重算未來，不動過去。
 *  - 工作天判定比照 views/pages/calendar.php：evenement + event_category.day_type（s=休假、m=補班）。
 *  - 路徑/設定不寫死；純函式，$pdo 由呼叫端(API/頁面)帶入。
 *
 * 主要函式：
 *  roster_workday_context($pdo,$from,$to)   取區間內休假/補班集合
 *  roster_is_workday($d,$ctx)               某日是否上班日
 *  roster_generate_duty_dates($board,$from,$to,$ctx)  依週期算出所有勤務日
 *  roster_regenerate($pdo,$boardId,$fromDate=null)    重算並物化未來排班（凍結過去、保留調班/簽核）
 *  roster_visibility_user_ids($pdo,$boardId)          公開對象展開成 user.id 集合（'*'=全體）
 *  roster_can_view_board($pdo,$board,$uid,$features)   可見性判定
 */

if (!function_exists('roster_current_user')) {
    function roster_current_user(PDO $pdo): array {
        $uid = (int)($_SESSION['id'] ?? 0);
        $name = $_SESSION['user_cname'] ?? ($_SESSION['userName'] ?? '');
        if ($uid && $name === '') {
            try {
                $st = $pdo->prepare("SELECT user_cname FROM user WHERE id=?");
                $st->execute([$uid]);
                $name = (string)$st->fetchColumn();
            } catch (Exception $e) {}
        }
        return ['id' => $uid, 'name' => $name];
    }
}

/* ───────────────────────── 工作天判定 ───────────────────────── */

if (!function_exists('roster_workday_context')) {
    /**
     * 取 [from,to] 期間內的休假日(s)/補班日(m)集合。
     * 回傳 ['holidays'=>set(YYYY-MM-DD=>1), 'makeup'=>set]
     */
    function roster_workday_context(PDO $pdo, string $from, string $to): array {
        $holidays = [];
        $makeup   = [];
        try {
            $st = $pdo->prepare("
                SELECT e.start, e.end, ec.day_type
                FROM evenement e
                JOIN event_category ec ON e.category_id = ec.id
                WHERE ec.day_type IN ('s','m')
                  AND DATE(e.start) <= :to AND DATE(e.end) >= :from");
            $st->execute([':from' => $from, ':to' => $to]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $ev) {
                $cur = new DateTime(substr($ev['start'], 0, 10));
                $end = new DateTime(substr($ev['end'], 0, 10));
                // 逐日展開事件涵蓋的每一天
                while ($cur <= $end) {
                    $d = $cur->format('Y-m-d');
                    if ($ev['day_type'] === 's')      $holidays[$d] = 1;
                    elseif ($ev['day_type'] === 'm')  $makeup[$d]   = 1;
                    $cur->modify('+1 day');
                }
            }
        } catch (Exception $e) { /* 表缺失時退化成僅週末判定 */ }
        return ['holidays' => $holidays, 'makeup' => $makeup];
    }
}

if (!function_exists('roster_is_workday')) {
    function roster_is_workday(string $ymd, array $ctx): bool {
        $dow = (int)(new DateTime($ymd))->format('w'); // 0=日..6=六
        $isWeekend = ($dow === 0 || $dow === 6);
        $isHoliday = isset($ctx['holidays'][$ymd]);
        $isMakeup  = isset($ctx['makeup'][$ymd]);
        return $isMakeup || (!$isWeekend && !$isHoliday);
    }
}

if (!function_exists('roster_shift_workday')) {
    /** 從 $ymd 起，往 $dir(+1/-1) 找最近的上班日；找不到回 null。 */
    function roster_shift_workday(string $ymd, array $ctx, int $dir, int $maxStep = 21): ?string {
        $d = new DateTime($ymd);
        for ($i = 0; $i <= $maxStep; $i++) {
            $s = $d->format('Y-m-d');
            if (roster_is_workday($s, $ctx)) return $s;
            $d->modify(($dir >= 0 ? '+' : '-') . '1 day');
        }
        return null;
    }
}

/* ───────────────────── 勤務日期產生 ───────────────────── */

if (!function_exists('roster_generate_duty_dates')) {
    /**
     * 依 board 週期設定，算出 [from,to] 內所有勤務日（已排序去重）。
     * board: exec_cadence(daily|weekly|monthly), exec_count, exec_weekdays, exec_monthdays,
     *        holiday_policy(skip|postpone|advance), start_date
     */
    function roster_generate_duty_dates(array $board, string $from, string $to, array $ctx): array {
        $start = $board['start_date'];
        if ($from < $start) $from = $start;
        if ($from > $to) return [];

        $cadence = $board['exec_cadence'];
        $policy  = $board['holiday_policy'] ?: 'skip';
        $set = [];

        $applyPolicy = function (string $ymd) use ($ctx, $policy, $start, &$set) {
            if (roster_is_workday($ymd, $ctx)) { $set[$ymd] = 1; return; }
            if ($policy === 'postpone') {
                $n = roster_shift_workday($ymd, $ctx, +1);
                if ($n !== null) $set[$n] = 1;
            } elseif ($policy === 'advance') {
                $n = roster_shift_workday($ymd, $ctx, -1);
                if ($n !== null && $n >= $start) $set[$n] = 1;
            }
            // skip：直接不排
        };

        if ($cadence === 'daily') {
            $d = new DateTime($from); $e = new DateTime($to);
            while ($d <= $e) {
                $s = $d->format('Y-m-d');
                if (roster_is_workday($s, $ctx)) $set[$s] = 1;
                $d->modify('+1 day');
            }
        } elseif ($cadence === 'weekly') {
            $weekdays = array_filter(array_map('intval', explode(',', $board['exec_weekdays'] ?? '')));
            if (!empty($weekdays)) {
                // 指定星期幾（1=一..7=日）→ 遇假日套 holiday_policy
                $d = new DateTime($from); $e = new DateTime($to);
                while ($d <= $e) {
                    $iso = (int)$d->format('N'); // 1..7
                    if (in_array($iso, $weekdays, true)) $applyPolicy($d->format('Y-m-d'));
                    $d->modify('+1 day');
                }
            } else {
                // 未指定 → 每週自動平均分散 exec_count 次（次數隨當週工作天自動增減）
                $n = max(1, (int)$board['exec_count']);
                foreach (roster_week_ranges($from, $to) as $wk) {
                    $work = roster_workdays_in_range($wk[0], $wk[1], $ctx);
                    foreach (roster_even_pick($work, $n) as $s) $set[$s] = 1;
                }
            }
        } elseif ($cadence === 'monthly') {
            $monthdays = array_filter(array_map('intval', explode(',', $board['exec_monthdays'] ?? '')));
            foreach (roster_month_ranges($from, $to) as $mo) {
                if (!empty($monthdays)) {
                    $y = (int)substr($mo[0], 0, 4); $m = (int)substr($mo[0], 5, 2);
                    $dim = (int)date('t', mktime(0, 0, 0, $m, 1, $y));
                    foreach ($monthdays as $md) {
                        if ($md < 1 || $md > $dim) continue;
                        $ymd = sprintf('%04d-%02d-%02d', $y, $m, $md);
                        if ($ymd < $from || $ymd > $to) continue;
                        $applyPolicy($ymd);
                    }
                } else {
                    $n = max(1, (int)$board['exec_count']);
                    $work = roster_workdays_in_range($mo[0], $mo[1], $ctx);
                    foreach (roster_even_pick($work, $n) as $s) $set[$s] = 1;
                }
            }
        }

        $dates = array_keys($set);
        sort($dates);
        return $dates;
    }
}

if (!function_exists('roster_workdays_in_range')) {
    function roster_workdays_in_range(string $from, string $to, array $ctx): array {
        $out = [];
        $d = new DateTime($from); $e = new DateTime($to);
        while ($d <= $e) {
            $s = $d->format('Y-m-d');
            if (roster_is_workday($s, $ctx)) $out[] = $s;
            $d->modify('+1 day');
        }
        return $out;
    }
}

if (!function_exists('roster_even_pick')) {
    /** 從清單中平均挑 n 個（保序）。n>=len 全取。 */
    function roster_even_pick(array $items, int $n): array {
        $len = count($items);
        if ($len === 0 || $n <= 0) return [];
        if ($n >= $len) return $items;
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $idx = (int)floor(($i + 0.5) * $len / $n);
            if ($idx >= $len) $idx = $len - 1;
            $out[] = $items[$idx];
        }
        return array_values(array_unique($out));
    }
}

if (!function_exists('roster_week_ranges')) {
    /** 把 [from,to] 切成一週(週一~週日)一段，回傳 [[wkFrom,wkTo],...]（已裁到 from/to 邊界）。 */
    function roster_week_ranges(string $from, string $to): array {
        $out = [];
        $d = new DateTime($from);
        // 回退到本週週一
        $iso = (int)$d->format('N');
        if ($iso > 1) $d->modify('-' . ($iso - 1) . ' day');
        $e = new DateTime($to);
        while ($d <= $e) {
            $wkStart = $d->format('Y-m-d');
            $wkEndObj = (clone $d)->modify('+6 day');
            $wkEnd = $wkEndObj->format('Y-m-d');
            $lo = max($wkStart, $from);
            $hi = min($wkEnd, $to);
            if ($lo <= $hi) $out[] = [$lo, $hi];
            $d->modify('+7 day');
        }
        return $out;
    }
}

if (!function_exists('roster_month_ranges')) {
    /** 把 [from,to] 切成每月一段，回傳 [[moFrom,moTo],...]（已裁到邊界）。 */
    function roster_month_ranges(string $from, string $to): array {
        $out = [];
        $y = (int)substr($from, 0, 4); $m = (int)substr($from, 5, 2);
        $endY = (int)substr($to, 0, 4); $endM = (int)substr($to, 5, 2);
        while ($y < $endY || ($y === $endY && $m <= $endM)) {
            $first = sprintf('%04d-%02d-01', $y, $m);
            $last  = sprintf('%04d-%02d-%02d', $y, $m, (int)date('t', mktime(0, 0, 0, $m, 1, $y)));
            $lo = max($first, $from);
            $hi = min($last, $to);
            if ($lo <= $hi) $out[] = [$lo, $hi];
            $m++; if ($m > 12) { $m = 1; $y++; }
        }
        return $out;
    }
}

/* ───────────────────── 輪值分配 ＋ 物化 ───────────────────── */

/* ───────────────────── 「某週起」名單異動（member plan） ───────────────────── */

if (!function_exists('roster_plan_ensure')) {
    /** 建立異動表（DDL 會隱式 commit，呼叫端一律要在 beginTransaction 之前）。lane_id=0 代表共用池 */
    function roster_plan_ensure(PDO $pdo): void {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            if ($pdo->query("SHOW TABLES LIKE 'roster_member_plan'")->fetchColumn()) return;
            $pdo->exec("CREATE TABLE roster_member_plan (
                id INT AUTO_INCREMENT PRIMARY KEY,
                board_id INT NOT NULL,
                lane_id INT NOT NULL DEFAULT 0,
                effective_from DATE NOT NULL,
                members_json TEXT NOT NULL,
                start_uid INT NOT NULL DEFAULT 0,
                note VARCHAR(255) NOT NULL DEFAULT '',
                created_by INT NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_plan (board_id, lane_id, effective_from)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (Throwable $e) { error_log('[roster] plan ensure: ' . $e->getMessage()); }
    }
}

if (!function_exists('roster_resolver')) {
    /**
     * 輪值解析器：由「基本名單 ＋ 某週起的異動」算出任一天任一欄由誰值。
     * 異動(roster_member_plan)＝從 effective_from 起改用新的有序名單，並指定該週由 start_uid 先值；
     * 之後依原週期往下輪。沒有異動時結果與舊版完全相同。
     * 回傳 null＝沒有任何勤務日。
     */
    function roster_resolver(PDO $pdo, array $board, array $lanes, string $horizon): ?array {
        roster_plan_ensure($pdo);
        $boardId = (int)$board['id'];
        $laneCount = max(1, count($lanes));
        $shared = ($board['member_mode'] === 'shared_pool');

        $poolShared = null;
        $baseMembers = function ($laneId) use ($pdo, $boardId, $shared, &$poolShared) {
            if ($shared) {
                if ($poolShared === null) {
                    $q = $pdo->prepare("SELECT user_id FROM roster_member WHERE board_id=? AND lane_id IS NULL AND active=1 ORDER BY sort_order, id");
                    $q->execute([$boardId]);
                    $poolShared = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
                }
                return $poolShared;
            }
            $q = $pdo->prepare("SELECT user_id FROM roster_member WHERE board_id=? AND lane_id=? AND active=1 ORDER BY sort_order, id");
            $q->execute([$boardId, $laneId]);
            return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        };

        // 勤務日：需從 start_date 全序列以維持輪值連續性（bucket 由日期決定，與過去用誰無關）
        $ctxFull = roster_workday_context($pdo, $board['start_date'], $horizon);
        $allDates = roster_generate_duty_dates($board, $board['start_date'], $horizon, $ctxFull);
        if (empty($allDates)) return null;

        $occ = array_flip($allDates);
        $weekBucket = []; $weekSeen = []; $wc = 0;
        $monBucket  = []; $monSeen  = []; $mc = 0;
        foreach ($allDates as $d) {
            $wk = (new DateTime($d))->format('o-W');
            if (!isset($weekSeen[$wk])) { $weekSeen[$wk] = $wc++; }
            $weekBucket[$d] = $weekSeen[$wk];
            $mo = substr($d, 0, 7);
            if (!isset($monSeen[$mo])) { $monSeen[$mo] = $mc++; }
            $monBucket[$d] = $monSeen[$mo];
        }
        $rotate = $board['rotate_unit'] ?: 'each';
        $rn = max(1, (int)($board['rotate_n'] ?? 1));
        $rawBucket = function ($d) use ($rotate, $rn, $occ, $weekBucket, $monBucket) {
            if ($rotate === 'week' || $rotate === 'weekly')       return intdiv($weekBucket[$d], $rn);
            if ($rotate === 'month' || $rotate === 'monthly')     return intdiv($monBucket[$d], $rn);
            if ($rotate === 'day')                                return intdiv($occ[$d], $rn);
            return $occ[$d];
        };
        $bucketOf = function ($d, $li) use ($rawBucket, $shared, $laneCount) {
            $b = $rawBucket($d);
            return $shared ? $b * $laneCount + $li : $b;   // 共用池：跨欄再加位移
        };
        $firstDuty = function (string $d) use ($allDates): ?string {
            foreach ($allDates as $x) if ($x >= $d) return $x;
            return null;
        };

        // 異動：lane_id(0=共用) => [ ['from','members','start_uid'] … ]（依日期）
        $segs = []; $alive = null;
        $rows = $pdo->prepare("SELECT lane_id, effective_from, members_json, start_uid FROM roster_member_plan WHERE board_id=? ORDER BY effective_from");
        $rows->execute([$boardId]);
        $planRows = $rows->fetchAll(PDO::FETCH_ASSOC);
        if ($planRows) {
            $alive = array_flip(array_map('intval', $pdo->query("SELECT id FROM user WHERE state IN (1,99)")->fetchAll(PDO::FETCH_COLUMN)));
            foreach ($planRows as $r) {
                $list = json_decode($r['members_json'], true);
                if (!is_array($list)) continue;
                $list = array_values(array_filter(array_map('intval', $list), fn($u) => isset($alive[$u])));  // 離職者自動略過
                $segs[(int)$r['lane_id']][] = ['from' => $r['effective_from'], 'members' => $list, 'start_uid' => (int)$r['start_uid']];
            }
        }
        $segAt = function ($laneId, string $d) use (&$segs, $shared) {
            $k = $shared ? 0 : (int)$laneId;
            $hit = null;
            foreach ($segs[$k] ?? [] as $s) { if ($s['from'] <= $d) $hit = $s; else break; }
            return $hit;
        };
        $listAt = function ($laneId, int $li, string $d) use ($segAt, $baseMembers, $bucketOf, $firstDuty, $shared): array {
            $seg = $segAt($laneId, $d);
            if (!$seg) {
                $list = $baseMembers($laneId);
                $n = count($list);
                if ($n === 0) return [[], 0];
                return [$list, (int)$list[$bucketOf($d, $li) % $n]];
            }
            $list = $seg['members']; $n = count($list);
            if ($n === 0) return [[], 0];
            $fd = $firstDuty($seg['from']);
            if ($fd === null) return [[], 0];
            $si = array_search($seg['start_uid'], $list, true);
            if ($si === false) $si = 0;
            $idx = $si + ($shared ? $li : 0) + ($bucketOf($d, $li) - $bucketOf($fd, $li));
            return [$list, (int)$list[(($idx % $n) + $n) % $n]];
        };
        $uidAt = function ($laneId, int $li, string $d) use ($listAt): int { return $listAt($laneId, $li, $d)[1]; };
        // 把任一日期對齊到「所在輪值週期的第一個勤務日」（週輪＝該週第一個勤務日…）
        $snap = function (string $d) use ($firstDuty, $rawBucket, $allDates): ?string {
            $fd = $firstDuty($d);
            if ($fd === null) return null;
            $rb = $rawBucket($fd);
            foreach ($allDates as $x) if ($rawBucket($x) === $rb) return $x;
            return $fd;
        };

        return ['dates' => $allDates, 'base_members' => $baseMembers, 'uid_at' => $uidAt, 'list_at' => $listAt,
                'raw_bucket' => $rawBucket, 'first_duty' => $firstDuty, 'snap' => $snap];
    }
}

if (!function_exists('roster_regenerate')) {
    /**
     * 重算並物化 board 的未來排班。
     *  - 過去(< regenFrom，預設今天)一律不動（凍結）。
     *  - is_adjusted=1 的格子(手動調班)一律保留，不覆寫。
     *  - 未來非調班格子：依現行在職人員與週期重新指派；不再需要的未來格子刪除。
     * 回傳 ['generated'=>寫入格數, 'from'=>, 'to'=>]
     */
    function roster_regenerate(PDO $pdo, int $boardId, ?string $fromDate = null, ?string $throughDate = null): array {
        $st = $pdo->prepare("SELECT * FROM roster_board WHERE id=?");
        $st->execute([$boardId]);
        $board = $st->fetch(PDO::FETCH_ASSOC);
        if (!$board) return ['generated' => 0];

        $today = (new DateTime('today'))->format('Y-m-d');
        $regenFrom = $fromDate ?: $today;
        if ($regenFrom < $board['start_date']) $regenFrom = $board['start_date'];

        // 排班無終止日：預設先物化到「今日所在月 +2 個月」月底（兩月月曆夠用）；
        // 若指定 throughDate（使用者翻到更後面的月份）則補算到那個月底。上限今日 +24 個月防暴衝。
        $horizon = (new DateTime('first day of this month'))->modify('+2 month')
                    ->modify('last day of this month')->format('Y-m-d');
        if ($throughDate && $throughDate > $horizon) {
            $cap = (new DateTime('first day of this month'))->modify('+24 month')->modify('last day of this month')->format('Y-m-d');
            $horizon = min($throughDate, $cap);
        }
        // 有終止日則不排到終止日之後
        if (!empty($board['end_date']) && $horizon > $board['end_date']) $horizon = $board['end_date'];
        if ($horizon < $regenFrom) return ['generated' => 0, 'from' => $regenFrom, 'to' => $horizon];

        // lanes（依排序）
        $lanes = $pdo->prepare("SELECT * FROM roster_lane WHERE board_id=? ORDER BY sort_order, id");
        $lanes->execute([$boardId]);
        $lanes = $lanes->fetchAll(PDO::FETCH_ASSOC);
        if (empty($lanes)) return ['generated' => 0];
        $laneCount = count($lanes);

        // 人員名單、勤務日、bucket、「某週起」異動 → 共用解析器（roster_resolver）
        $rs = roster_resolver($pdo, $board, $lanes, $horizon);
        if (!$rs) return ['generated' => 0];
        $allDates = $rs['dates'];
        $loadMembers = $rs['base_members'];

        // 只處理 regenFrom 之後的日期
        $futureDates = array_values(array_filter($allDates, fn($d) => $d >= $regenFrom));

        // 既有未來格子（保留調班/簽核狀態）
        $ex = $pdo->prepare("SELECT id, lane_id, duty_date, is_adjusted, sign_status FROM roster_assignment WHERE board_id=? AND duty_date>=?");
        $ex->execute([$boardId, $regenFrom]);
        $existing = [];
        foreach ($ex->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $existing[$r['lane_id'] . '|' . $r['duty_date']] = $r;
        }

        $pdo->beginTransaction();
        try {
            $ins = $pdo->prepare("INSERT INTO roster_assignment (board_id, lane_id, duty_date, user_id, orig_user_id) VALUES (?,?,?,?,?)");
            $upd = $pdo->prepare("UPDATE roster_assignment SET user_id=?, orig_user_id=?, sign_status=IF(user_id=?,sign_status,0), signed_at=IF(user_id=?,signed_at,NULL), signed_by=IF(user_id=?,signed_by,NULL) WHERE id=?");
            $del = $pdo->prepare("DELETE FROM roster_assignment WHERE id=?");
            $written = 0;
            $wanted = []; // lane|date => true

            foreach ($lanes as $li => $lane) {
                foreach ($futureDates as $d) {
                    $key = $lane['id'] . '|' . $d;
                    $wanted[$key] = true;
                    $prev = $existing[$key] ?? null;
                    if ($prev && ((int)$prev['is_adjusted'] === 1 || (int)$prev['sign_status'] === 1)) continue; // 手動調班、已簽到的一律保留
                    $uid = (int)$rs['uid_at']($lane['id'], $li, $d);
                    if ($uid === 0) { // 無人可排 → 移除既有自動格
                        if ($prev) $del->execute([$prev['id']]);
                        continue;
                    }
                    if ($prev) {
                        $upd->execute([$uid, $uid, $uid, $uid, $uid, $prev['id']]);
                    } else {
                        $ins->execute([$boardId, $lane['id'], $d, $uid, $uid]);
                    }
                    $written++;
                }
            }
            // 刪除不再需要的未來自動格（週期改變等）；調班格保留
            foreach ($existing as $key => $r) {
                if (!isset($wanted[$key]) && (int)$r['is_adjusted'] === 0 && (int)$r['sign_status'] === 0) {
                    $del->execute([$r['id']]);
                }
            }
            // 終止日縮短時，清掉終止日之後的未來排班
            if (!empty($board['end_date'])) {
                $pdo->prepare("DELETE FROM roster_assignment WHERE board_id=? AND duty_date>? AND duty_date>=?")
                    ->execute([$boardId, $board['end_date'], $regenFrom]);
            }
            $pdo->commit();
            return ['generated' => $written, 'from' => $regenFrom, 'to' => $horizon];
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}

/* ───────────────────── 離職自動移出 ───────────────────── */

if (!function_exists('roster_sync_member_status')) {
    /**
     * 順路同步：依 user.state 自動移出/復入排班成員，並重算受影響 board 的未來排班（過去凍結）。
     *  - 在職＝state IN (1,99)；其餘（0離職/2留停/3育嬰/90公用…）＝非在職。
     *  - 非在職且目前 active=1 → 自動移出(active=0, reason='auto')，未來由剩下的人遞補。
     *  - 已在職且被「自動移出」(reason='auto') → 自動復入(active=1)，回到原順序重新排入。
     *  - 只復「自動移出」的；管理員手動移除(reason='manual')者不會被自動加回。
     * 回傳受影響 board 數。
     */
    function roster_sync_member_status(PDO $pdo): int {
        $rows = $pdo->query("
            SELECT DISTINCT m.board_id
            FROM roster_member m
            JOIN user u ON u.id = m.user_id
            JOIN roster_board b ON b.id = m.board_id
            WHERE b.status='active' AND (
                (m.active=1 AND u.state NOT IN (1,99)) OR
                (m.active=0 AND m.removed_reason='auto' AND u.state IN (1,99))
            )")->fetchAll(PDO::FETCH_COLUMN);
        if (empty($rows)) return 0;
        // 非在職 → 移出
        $pdo->exec("
            UPDATE roster_member m JOIN user u ON u.id = m.user_id
            SET m.active=0, m.removed_at=NOW(), m.removed_reason='auto'
            WHERE m.active=1 AND u.state NOT IN (1,99)");
        // 回到在職且原為自動移出 → 復入（保留原 sort_order）
        $pdo->exec("
            UPDATE roster_member m JOIN user u ON u.id = m.user_id
            SET m.active=1, m.removed_at=NULL, m.removed_reason=''
            WHERE m.active=0 AND m.removed_reason='auto' AND u.state IN (1,99)");
        foreach ($rows as $bid) {
            try { roster_regenerate($pdo, (int)$bid); } catch (Exception $e) {}
        }
        return count($rows);
    }
}

/* ───────────────────── 公開對象 / 可見性 ───────────────────── */

if (!function_exists('roster_visibility_user_ids')) {
    /**
     * 展開 board 公開對象為 user.id 集合。回傳 ['*'] 代表全體。
     * dept=department.id、status=user_status.id(比對 user_status/2/3)、user=user.id。
     */
    function roster_visibility_user_ids(PDO $pdo, int $boardId): array {
        $st = $pdo->prepare("SELECT target_type, target_id FROM roster_visibility WHERE board_id=?");
        $st->execute([$boardId]);
        $ids = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $tid = (int)$t['target_id'];
            switch ($t['target_type']) {
                case 'all': return ['*'];
                case 'user': $ids[$tid] = 1; break;
                case 'dept':
                    $q = $pdo->prepare("SELECT DISTINCT user_id FROM user_department_position_map WHERE department_id=?");
                    $q->execute([$tid]);
                    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $u) $ids[(int)$u] = 1;
                    break;
                case 'status':
                    $q = $pdo->prepare("SELECT id FROM user WHERE user_status=:s OR user_status2=:s OR user_status3=:s");
                    $q->execute([':s' => $tid]);
                    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $u) $ids[(int)$u] = 1;
                    break;
            }
        }
        return array_keys($ids);
    }
}

if (!function_exists('roster_can_view_board')) {
    function roster_can_view_board(PDO $pdo, array $board, int $uid, array $features = []): bool {
        if ((int)$board['owner_id'] === $uid) return true;
        if (in_array('all', $features, true) || in_array('roster_admin', $features, true)) return true;
        $vis = roster_visibility_user_ids($pdo, (int)$board['id']);
        if (in_array('*', $vis, true)) return true;
        return in_array($uid, array_map('intval', $vis), true);
    }
}

/* ───────────────────── 選單資料 ───────────────────── */

if (!function_exists('roster_load_pickers')) {
    /**
     * 載入公開對象選單所需的 部門/身分別/人員 三清單。
     * 人員一律走共用庫 eg_people_list()（人員列表鐵則：離職/特殊帳號不列；
     * 留停/育嬰留停仍列出但帶 on_leave 與請假期間），不自行拼 SQL。
     */
    function roster_load_pickers(PDO $pdo): array {
        $departments = $pdo->query("SELECT id, name, parent_id, level FROM department ORDER BY level ASC, sort_order ASC, name ASC")->fetchAll(PDO::FETCH_ASSOC);
        $statuses    = $pdo->query("SELECT id, title FROM `user_status` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $users = [];
        $peopleLib = __DIR__ . '/people_lib.php';
        if (is_file($peopleLib)) {
            require_once $peopleLib;
            foreach (eg_people_list($pdo) as $p) {
                $users[] = ['id' => $p['id'], 'user_cname' => $p['user_cname'],
                            'department_name' => $p['dept_name'], 'position_name' => $p['position_name'],
                            'state' => $p['state'], 'state_label' => $p['state_label'],
                            'on_leave' => (int)$p['on_leave'], 'leave_label' => $p['leave_label'],
                            'leave_start' => $p['leave_start'], 'leave_end' => $p['leave_end'],
                            'leave_note' => $p['leave_note']];
            }
        }
        if (!$users) {   // 備援：共用庫不存在時仍能運作
            $users = $pdo->query("
                SELECT u.id, u.user_cname, d.name AS department_name, p.name AS position_name,
                       u.state, 0 AS on_leave, '' AS leave_label, NULL AS leave_start, NULL AS leave_end, '' AS leave_note
                FROM user u
                LEFT JOIN user_department_position_map udpm ON u.id = udpm.user_id AND udpm.is_main = 1
                LEFT JOIN department d ON udpm.department_id = d.id
                LEFT JOIN position p ON udpm.position_id = p.id
                WHERE u.state NOT IN (0, 90)
                ORDER BY u.user_cname ASC")->fetchAll(PDO::FETCH_ASSOC);
        }
        $shiftTypes  = [];
        try {
            $shiftTypes = $pdo->query("SELECT shift_type_id, shift_name, shift_code, start_time, end_time, color FROM shift_type WHERE is_active=1 ORDER BY sort_order, shift_type_id")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {}
        return ['departments' => $departments, 'statuses' => $statuses, 'users' => $users, 'shift_types' => $shiftTypes];
    }
}

if (!function_exists('roster_vi_name')) {
    /** 排班表／班別／區域名稱 → 越南文（供越南籍通知用）。先整串比對，再依關鍵字逐段替換；對不到的字維持原文。 */
    function roster_vi_name(string $s): string {
        static $exact = [
            '打掃排班表-廁所' => 'Bảng phân công dọn vệ sinh - Nhà vệ sinh',
            '一廠女廁' => 'Nhà vệ sinh nữ xưởng 1',
            '一廠男廁' => 'Nhà vệ sinh nam xưởng 1',
            '二廠' => 'Xưởng 2',
            '三廠' => 'Xưởng 3',
        ];
        if (isset($exact[$s])) return $exact[$s];
        static $parts = [
            '打掃排班表' => 'Bảng phân công dọn vệ sinh', '打掃' => 'Dọn vệ sinh', '廁所' => 'Nhà vệ sinh',
            '女廁' => 'Nhà vệ sinh nữ', '男廁' => 'Nhà vệ sinh nam',
            '一廠' => 'Xưởng 1', '二廠' => 'Xưởng 2', '三廠' => 'Xưởng 3',
            '夜班' => 'Ca đêm', '日班' => 'Ca ngày', '輪值' => 'Trực', '排班表' => 'Bảng phân công',
        ];
        return strtr($s, $parts);
    }
}

if (!function_exists('roster_notify')) {
    /**
     * 輪值排班通知：建立 live_event(ref_type='ROSTER') + live_event_target(user/read)，
     * 並嘗試 Web Push / Telegram。比照 bom_track_notify.php；失敗一律靜默不阻斷主流程。
     * 測試用表（名稱含 __）不發通知，遵守 testing_discipline。
     * @param int[] $userIds 收件人（去重、剔除 0 與 actor 本人）
     */
    function roster_notify(PDO $pdo, string $title, string $content, array $userIds, int $actorId = 0, ?array $vi = null): ?int {
        if (strpos($title, '__') !== false || strpos($content, '__') !== false) return null; // 測試資料不發
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds),
            fn($u) => $u > 0 && $u !== $actorId)));
        if (!$userIds) return null;
        try {
            $pdo->prepare("INSERT INTO live_event (eventdate, title, content, status, created_by, source, ref_type, show_status_to_others)
                           VALUES (CURDATE(), ?, ?, 0, ?, '輪值排班', 'ROSTER', 1)")
                ->execute([$title, $content, ($actorId ?: null)]);
            $eventId = (int)$pdo->lastInsertId();
            $tg = $pdo->prepare("INSERT INTO live_event_target (live_event_id, target_type, target_id, mode) VALUES (?, 'user', ?, 'read')");
            foreach ($userIds as $u) $tg->execute([$eventId, $u]);
        } catch (Throwable $e) { return null; }
        // 越南籍收件人：存越南文版（Web Push／Telegram／鈴鐺會自動對越南籍改發此版），下方附中文原文
        if ($vi && !empty($vi['title'])) {
            try {
                require_once __DIR__ . '/nationality_lib.php';
                require_once __DIR__ . '/notice_i18n_lib.php';
                if (eg_nat_vi_user_ids($pdo, $userIds)) {
                    $h = nl2br(htmlspecialchars((string)$vi['content'], ENT_QUOTES, 'UTF-8'))
                       . '<br><br>————————<br>' . nl2br(htmlspecialchars($title . "\n" . $content, ENT_QUOTES, 'UTF-8'));
                    ni_save($pdo, $eventId, 'vi', (string)$vi['title'], $h, (int)$actorId);
                }
            } catch (Throwable $e) { error_log('[roster] vi notice: ' . $e->getMessage()); }
        }
        try {
            $lib = __DIR__ . '/../push/push_send.php';
            if (is_file($lib)) { require_once $lib; if (function_exists('eg_push_event_notify')) eg_push_event_notify($pdo, $eventId, $userIds); }
        } catch (Throwable $e) {}
        try {
            $lib = __DIR__ . '/../../telegram/notify_event.php';
            if (is_file($lib)) { require_once $lib; if (function_exists('eg_telegram_for_event')) eg_telegram_for_event($pdo, $eventId); }
        } catch (Throwable $e) {}
        return $eventId;
    }
}

if (!function_exists('roster_notify_shift_blocks')) {
    /**
     * 固定班別「整段只通知一次」：
     *  - 把每人每班別的連續排班日切成「區段」(block)，只在區段第一天通知，內容涵蓋整段起訖。
     *  - 發送時機＝區段第一天的前一天；若該提醒日非工作日，則再往前提到最近的工作日（提前提醒，不會漏）。
     *  - 班別可設 notify_enabled=0 不通知；notify_group=1 則改發「集體通知」：
     *    一則列出該班別該區段的所有人員＋日期＋時間，送給該區段全部人員。
     * @param callable|null $mark fn(kind,key):bool 去重標記器（null 則自建）
     * @return int 發出則數
     */
    function roster_notify_shift_blocks(PDO $pdo, ?callable $mark = null): int {
        $sent = 0;
        if ($mark === null) {
            $mark = function (string $kind, string $key) use ($pdo): bool {
                try {
                    $st = $pdo->prepare("INSERT IGNORE INTO roster_notify_log (kind, ref_key) VALUES (?,?)");
                    $st->execute([$kind, $key]);
                    return $st->rowCount() > 0;
                } catch (Throwable $e) { return false; }
            };
        }
        $today = (new DateTime('today'))->format('Y-m-d');
        // 只看未來 60 天內的排班，足以涵蓋「提前提醒」
        $until = (new DateTime('today'))->modify('+60 day')->format('Y-m-d');
        try {
            $q = $pdo->prepare("SELECT sa.shift_type_id, sa.user_id, sa.work_date,
                                       st.name AS shift_name, st.notify_enabled, st.notify_group,
                                       LEFT(st.start_time,5) AS st_s, LEFT(st.end_time,5) AS st_e, st.is_overnight
                                FROM roster_shift_assign sa
                                JOIN roster_shift_type st ON st.id = sa.shift_type_id
                                WHERE sa.work_date BETWEEN ? AND ? AND st.notify_enabled = 1
                                ORDER BY sa.shift_type_id, sa.user_id, sa.work_date");
            $q->execute([$today, $until]);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { return 0; }
        if (!$rows) return 0;

        $ctx = roster_workday_context($pdo, (new DateTime('today'))->modify('-14 day')->format('Y-m-d'), $until);

        // 切連續區段：同班別同人，日期連續（以自然日相鄰為準）
        $blocks = []; $cur = null;
        foreach ($rows as $r) {
            $key = $r['shift_type_id'] . '|' . $r['user_id'];
            if ($cur && $cur['key'] === $key) {
                $next = (new DateTime($cur['to']))->modify('+1 day')->format('Y-m-d');
                if ($r['work_date'] === $next) { $cur['to'] = $r['work_date']; $cur['days']++; continue; }
            }
            if ($cur) $blocks[] = $cur;
            $cur = ['key' => $key, 'shift_type_id' => (int)$r['shift_type_id'], 'user_id' => (int)$r['user_id'],
                    'from' => $r['work_date'], 'to' => $r['work_date'], 'days' => 1,
                    'shift_name' => $r['shift_name'], 'group' => (int)$r['notify_group'],
                    'time' => $r['st_s'] . '~' . $r['st_e'] . ((int)$r['is_overnight'] ? '(跨夜)' : '')];
        }
        if ($cur) $blocks[] = $cur;

        // 計算提醒日：區段第一天的前一天；非工作日再往前找工作日
        $names = roster_user_name_map($pdo, array_map(fn($b) => $b['user_id'], $blocks));
        $groupBuckets = [];
        foreach ($blocks as $b) {
            $remind = (new DateTime($b['from']))->modify('-1 day')->format('Y-m-d');
            if (!roster_is_workday($remind, $ctx)) {
                $p = roster_shift_workday($remind, $ctx, -1);
                if ($p !== null) $remind = $p;
            }
            if ($remind !== $today) continue;   // 今天才發

            if ($b['group']) {   // 集體通知：先分桶（同班別同區段）
                $gk = $b['shift_type_id'] . '|' . $b['from'] . '|' . $b['to'];
                if (!isset($groupBuckets[$gk])) $groupBuckets[$gk] = ['b' => $b, 'uids' => []];
                $groupBuckets[$gk]['uids'][] = $b['user_id'];
                continue;
            }
            // 個別通知
            if (!$mark('shiftblock', $b['shift_type_id'] . '|' . $b['user_id'] . '|' . $b['from'])) continue;
            $period = ($b['from'] === $b['to']) ? $b['from'] : ($b['from'] . ' ~ ' . $b['to'] . '（共 ' . $b['days'] . ' 天）');
            $periodVi = ($b['from'] === $b['to']) ? $b['from'] : ($b['from'] . ' ~ ' . $b['to'] . ' (tổng ' . $b['days'] . ' ngày)');
            $sent += roster_notify($pdo,
                '【班別通知】' . $b['shift_name'] . '　' . $period,
                '你的班別安排：' . "\n"
                . '・班別：' . $b['shift_name'] . "\n"
                . '・時間：' . $b['time'] . "\n"
                . '・期間：' . $period . "\n\n"
                . '（此為整段一次性通知，期間內不再重複提醒）',
                [$b['user_id']], 0, [
                    'title' => '【Thông báo ca làm việc】' . roster_vi_name($b['shift_name']) . '　' . $periodVi,
                    'content' => "Lịch ca của bạn:\n・Ca: " . $b['shift_name'] . "\n・Thời gian: " . $b['time'] . "\n・Giai đoạn: " . $periodVi . "\n\n(Đây là thông báo một lần cho cả giai đoạn, sẽ không nhắc lại.)"]) ? 1 : 0;
        }

        // 集體通知：一則列出所有人員
        foreach ($groupBuckets as $gk => $g) {
            if (!$mark('shiftgroup', $gk)) continue;
            $b = $g['b'];
            $uids = array_values(array_unique($g['uids']));
            $period = ($b['from'] === $b['to']) ? $b['from'] : ($b['from'] . ' ~ ' . $b['to'] . '（共 ' . $b['days'] . ' 天）');
            $periodVi = ($b['from'] === $b['to']) ? $b['from'] : ($b['from'] . ' ~ ' . $b['to'] . ' (tổng ' . $b['days'] . ' ngày)');
            $list = [];
            foreach ($uids as $u) $list[] = '・' . ($names[$u]['name'] ?? ('#' . $u));
            $sent += roster_notify($pdo,
                '【班別通知】' . $b['shift_name'] . '　' . $period . '　共 ' . count($uids) . ' 人',
                '本班別人員安排如下：' . "\n"
                . '・班別：' . $b['shift_name'] . "\n"
                . '・時間：' . $b['time'] . "\n"
                . '・期間：' . $period . "\n\n"
                . "【人員名單】\n" . implode("\n", $list) . "\n\n"
                . '（此為整段一次性通知，期間內不再重複提醒）',
                $uids, 0, [
                    'title' => '【Thông báo ca làm việc】' . roster_vi_name($b['shift_name']) . '　' . $periodVi . '　' . count($uids) . ' người',
                    'content' => "Danh sách nhân sự của ca này:\n・Ca: " . $b['shift_name'] . "\n・Thời gian: " . $b['time'] . "\n・Giai đoạn: " . $periodVi . "\n\n【Danh sách】\n" . implode("\n", $list) . "\n\n(Đây là thông báo một lần cho cả giai đoạn, sẽ không nhắc lại.)"]) ? 1 : 0;
        }
        return $sent;
    }
}

if (!function_exists('roster_daily_reminders')) {
    /**
     * 順路觸發的每日提醒（開頁時呼叫，一天只跑一次；用 roster_notify_log 防重複）：
     *  A) 值勤提醒：明天有班的人（輪值 roster_assignment ＋ 固定班別 roster_shift_assign）
     *  B) 請假未補位提醒：明天有班者整天請假且未調班/未代理 → 通知表建立者
     * 回傳 ['duty'=>發出則數, 'leave'=>則數]
     */
    function roster_daily_reminders(PDO $pdo): array {
        $out = ['duty' => 0, 'leave' => 0];
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS roster_notify_log (
                id INT AUTO_INCREMENT PRIMARY KEY,
                kind VARCHAR(20) NOT NULL,
                ref_key VARCHAR(64) NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_kind_ref (kind, ref_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (Throwable $e) { return $out; }

        $tom = (new DateTime('tomorrow'))->format('Y-m-d');
        $mark = function (string $kind, string $key) use ($pdo): bool {
            try {
                $st = $pdo->prepare("INSERT IGNORE INTO roster_notify_log (kind, ref_key) VALUES (?,?)");
                $st->execute([$kind, $key]);
                return $st->rowCount() > 0; // true=這次才插入（尚未通知過）
            } catch (Throwable $e) { return false; }
        };

        // A) 輪值值勤提醒（每人每天一則，彙整其明日所有輪值班）
        try {
            $rows = [];
            $q = $pdo->prepare("SELECT a.user_id, b.name AS board_name, l.lane_name AS item_name
                                FROM roster_assignment a
                                JOIN roster_board b ON b.id=a.board_id AND b.status='active'
                                LEFT JOIN roster_lane l ON l.id=a.lane_id
                                WHERE a.duty_date=?");
            $q->execute([$tom]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[(int)$r['user_id']][] = $r;
            foreach ($rows as $uid => $items) {
                if (!$mark('duty', $tom . '|' . $uid)) continue;
                $lines = [];
                foreach ($items as $it) $lines[] = '・' . $it['board_name'] . ($it['item_name'] ? '（' . $it['item_name'] . '）' : '');
                $linesVi = [];
                foreach ($items as $it) $linesVi[] = '・' . roster_vi_name($it['board_name']) . ($it['item_name'] ? ' (' . roster_vi_name($it['item_name']) . ')' : '');
                $out['duty'] += roster_notify($pdo,
                    '【值勤提醒】明天(' . $tom . ')輪到你',
                    "明天你有以下值勤：\n" . implode("\n", $lines) . "\n\n完成後請到「輪值排班表」點選簽核。",
                    [$uid], 0, [
                        'title' => '【Nhắc trực】Ngày mai (' . $tom . ') đến lượt bạn',
                        'content' => "Ngày mai bạn có ca trực sau:\n" . implode("\n", $linesVi) . "\n\nSau khi hoàn thành, vui lòng vào「Bảng phân công trực」(輪值排班表) để xác nhận."]) ? 1 : 0;
            }
        } catch (Throwable $e) {}

        // A2) 固定班別：整段只通知一次（見 roster_notify_shift_blocks）
        try { $out['duty'] += roster_notify_shift_blocks($pdo, $mark); } catch (Throwable $e) {}

        // B) 請假未補位提醒（通知表建立者；固定班別通知管理者=建立該班別者）
        try {
            $q = $pdo->prepare("SELECT a.id, a.user_id, a.duty_date, a.is_adjusted, b.owner_id, b.name AS board_name, l.lane_name
                                FROM roster_assignment a
                                JOIN roster_board b ON b.id=a.board_id AND b.status='active'
                                LEFT JOIN roster_lane l ON l.id=a.lane_id
                                WHERE a.duty_date=?");
            $q->execute([$tom]);
            $ass = $q->fetchAll(PDO::FETCH_ASSOC);
            if ($ass) {
                $uids = array_map(fn($r) => (int)$r['user_id'], $ass);
                $lv = roster_leave_map($pdo, $uids, $tom, $tom);
                $nm = roster_user_name_map($pdo, $uids);
                foreach ($ass as $r) {
                    $key = (int)$r['user_id'] . '|' . $tom;
                    if (empty($lv[$key]) || empty($lv[$key]['full'])) continue;   // 只提醒整天請假
                    if (!$mark('leavegap', 'A' . $r['id'])) continue;
                    $who = $nm[(int)$r['user_id']]['name'] ?? ('#' . $r['user_id']);
                    $out['leave'] += roster_notify($pdo,
                        '【排班缺人】' . $tom . ' ' . $r['board_name'] . ' 有人請假未調班',
                        $who . ' 於 ' . $tom . ' 整天請假（' . $lv[$key]['label'] . '），'
                        . '但仍排在「' . $r['board_name'] . ($r['lane_name'] ? '／' . $r['lane_name'] : '') . '」。'
                        . "\n請至「輪值排班表」調班或指派他人。",
                        [(int)$r['owner_id']]) ? 1 : 0;
                }
            }
            // 固定班別：整天請假且未標代理
            $q2 = $pdo->prepare("SELECT sa.id, sa.user_id, sa.work_date, sa.is_agent, sa.created_by, st.name AS shift_name
                                 FROM roster_shift_assign sa JOIN roster_shift_type st ON st.id=sa.shift_type_id
                                 WHERE sa.work_date=? AND sa.is_agent=0");
            $q2->execute([$tom]);
            $sass = $q2->fetchAll(PDO::FETCH_ASSOC);
            if ($sass) {
                $uids = array_map(fn($r) => (int)$r['user_id'], $sass);
                $lv = roster_leave_map($pdo, $uids, $tom, $tom);
                $nm = roster_user_name_map($pdo, $uids);
                foreach ($sass as $r) {
                    $key = (int)$r['user_id'] . '|' . $tom;
                    if (empty($lv[$key]) || empty($lv[$key]['full'])) continue;
                    if (!$mark('leavegap', 'S' . $r['id'])) continue;
                    $who = $nm[(int)$r['user_id']]['name'] ?? ('#' . $r['user_id']);
                    $to = (int)$r['created_by'];
                    if ($to <= 0) continue;
                    $out['leave'] += roster_notify($pdo,
                        '【班別缺人】' . $tom . ' ' . $r['shift_name'] . ' 有人請假未補',
                        $who . ' 於 ' . $tom . ' 整天請假（' . $lv[$key]['label'] . '），仍排在「' . $r['shift_name'] . '」。'
                        . "\n請至「輪值排班表→固定班別排班」調班或用「代理補班」。",
                        [$to]) ? 1 : 0;
                }
            }
        } catch (Throwable $e) {}

        return $out;
    }
}

if (!function_exists('roster_leave_map')) {
    /**
     * 查一批 user 在 [from,to] 內「已核准」的請假，展開成 "uid|YYYY-MM-DD" => 假別名稱。
     * 權威來源＝leave_request（employee_id=user.id，status approved，start/end datetime 區間重疊）。
     */
    function roster_leave_map(PDO $pdo, array $userIds, string $from, string $to): array {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if (empty($userIds)) return [];
        $map = [];
        $in = implode(',', array_fill(0, count($userIds), '?'));
        // 每筆假逐日展開，判定該日是「整天(full)」還是「部分工時(half)」
        //  full = allday 旗標，或該日被涵蓋時數 >= 6 小時（跨日假的中間日必為整天）
        $expand = function ($uid, $s, $e, $label, $allday) use ($from, $to, &$map) {
            $sD = substr($s, 0, 10); $eD = substr($e, 0, 10);
            $lo = max($from, $sD); $hi = min($to, $eD);
            if ($lo > $hi) return;
            $sT = new DateTime($s); $eT = new DateTime($e);
            $d = new DateTime($lo); $ed = new DateTime($hi);
            while ($d <= $ed) {
                $day = $d->format('Y-m-d');
                $dayS = new DateTime($day . ' 00:00:00'); $dayE = new DateTime($day . ' 23:59:59');
                $segS = $sT > $dayS ? $sT : $dayS; $segE = $eT < $dayE ? $eT : $dayE;
                $hours = ($segE->getTimestamp() - $segS->getTimestamp()) / 3600;
                $full = $allday || $hours >= 6;
                $prev = $map[$uid . '|' . $day] ?? null;
                $map[$uid . '|' . $day] = ['label' => $label, 'full' => ($full || ($prev && $prev['full']))];
                $d->modify('+1 day');
            }
        };
        // A) 行事曆請假（暫用：請假系統未建，用 evenement_actor 綁人＋有 leave_type_id 或分類含「休假」）
        try {
            $st = $pdo->prepare("
                SELECT a.user_id, e.start, e.end, e.allday, ec.category_name, lt.leave_name
                FROM evenement e
                JOIN evenement_actor a ON a.event_id = e.id
                LEFT JOIN event_category ec ON ec.id = e.category_id
                LEFT JOIN leave_type lt ON lt.id = e.leave_type_id
                WHERE a.user_id IN ($in)
                  AND (e.leave_type_id IS NOT NULL OR ec.category_name LIKE '%休假%')
                  AND DATE(e.start) < DATE_ADD(?, INTERVAL 1 DAY) AND DATE(e.end) >= ?");
            $st->execute(array_merge($userIds, [$to, $from]));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $expand((int)$r['user_id'], $r['start'], $r['end'], $r['leave_name'] ?: ($r['category_name'] ?: '請假'), !empty($r['allday']));
            }
        } catch (Exception $e) { /* 行事曆查詢失敗不擋 */ }
        // B) 正式請假單（leave_request；目前尚未有資料，未來上線自動生效）
        try {
            $st = $pdo->prepare("
                SELECT lr.employee_id, lr.start_datetime, lr.end_datetime, lt.leave_name
                FROM leave_request lr LEFT JOIN leave_type lt ON lt.id = lr.leave_type_id
                WHERE lr.employee_id IN ($in) AND lr.status IN ('approved','核准')
                  AND lr.start_datetime < DATE_ADD(?, INTERVAL 1 DAY) AND lr.end_datetime >= ?");
            $st->execute(array_merge($userIds, [$to, $from]));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $expand((int)$r['employee_id'], $r['start_datetime'], $r['end_datetime'], $r['leave_name'] ?: '請假', false);
            }
        } catch (Exception $e) { /* leave_request 不存在等 */ }
        return $map;
    }
}

if (!function_exists('roster_absent_map')) {
    /**
     * 長期不到班者（留職停薪 2／育嬰留停 3／離職 0）與其期間。
     * 期間優先取「已核准的長期請假單」（people_lib 的 eg_people_long_leave_map，需 total_days>=門檻）；
     * 無假單時：離職＝leave_date 起，留停/育嬰＝無期間（視為目前起長期）。
     * @return array user_id => ['name'=>,'label'=>,'start'=>?Y-m-d,'end'=>?Y-m-d,'state'=>int]
     */
    function roster_absent_map(PDO $pdo, array $userIds): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if (!$ids) return [];
        $out = [];
        $peopleLib = __DIR__ . '/people_lib.php';
        $leave = [];
        if (is_file($peopleLib)) { require_once $peopleLib; $leave = eg_people_long_leave_map($pdo, $ids); }
        try {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $st = $pdo->prepare("SELECT id, user_cname, state, leave_date FROM user WHERE id IN ($in) AND state IN (0,2,3)");
            $st->execute($ids);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $uid = (int)$r['id']; $state = (int)$r['state'];
                $label = function_exists('eg_people_state_label') ? eg_people_state_label($state)
                       : ([0 => '離職', 2 => '留職停薪', 3 => '育嬰留停'][$state] ?? '不到班');
                $lv = $leave[$uid] ?? null;
                $out[$uid] = [
                    'name'  => $r['user_cname'],
                    'label' => $lv ? $lv['label'] : $label,
                    'state' => $state,
                    'start' => $lv ? $lv['start'] : (($state === 0 && $r['leave_date']) ? substr((string)$r['leave_date'], 0, 10) : null),
                    'end'   => $lv ? $lv['end'] : null,
                ];
            }
        } catch (Exception $e) {}
        return $out;
    }
}

if (!function_exists('roster_absent_on')) {
    /** 某人在某日是否「長期不到班」（期間內；無期間＝一律不到班）。 */
    function roster_absent_on(array $absent, int $uid, string $ymd): bool {
        if (!isset($absent[$uid])) return false;
        $a = $absent[$uid];
        if ($a['start'] && $ymd < $a['start']) return false;   // 尚未開始（如離職日之前）
        if ($a['end'] && $ymd > $a['end']) return false;       // 已結束（復職後）
        return true;
    }
}

if (!function_exists('roster_user_name_map')) {
    /** id => 中文姓名（含已離職，供顯示過去排班）。 */
    function roster_user_name_map(PDO $pdo, array $ids): array {
        $ids = array_values(array_unique(array_map('intval', array_filter($ids))));
        if (empty($ids)) return [];
        $in = implode(',', array_fill(0, count($ids), '?'));
        try { require_once __DIR__ . '/nationality_lib.php'; eg_nat_ensure($pdo); } catch (Throwable $e) {}
        $st = $pdo->prepare("SELECT id, user_cname, state, foreign_name FROM user WHERE id IN ($in)");
        $st->execute($ids);
        $map = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $map[(int)$r['id']] = ['name' => $r['user_cname'], 'fname' => trim((string)($r['foreign_name'] ?? '')), 'left' => ((int)$r['state'] === 0)];
        }
        return $map;
    }
}

/* ───────── 固定班別：依部門／個人自動套用 ─────────
 * 規則：部門預設班別（roster_shift_default scope=dept）＋個人例外（scope=user）。
 * 個人例外優先；否則取「主要部門」的預設班別。主要與兼任部門都有設定且班別不同＝衝突，
 * 不自動排，列在設定視窗請人工指定（設個人例外即可）。
 * 自動產生的排班以 roster_shift_assign.auto_src=1 標記，規則改了只重算這些，
 * 不動人工排的、代理補班、調班與已簽收者。
 * 班別 allow_holiday_work=0 者：自動排班只排上班日，月曆上假日也不顯示該班（含請假標記）。 */
if (!function_exists('roster_shift_auto_ensure')) {
    function roster_shift_auto_ensure(PDO $pdo): void {
        static $done = false; if ($done) return; $done = true;
        $pdo->exec("CREATE TABLE IF NOT EXISTS roster_shift_default (
            id INT AUTO_INCREMENT PRIMARY KEY,
            scope VARCHAR(8) NOT NULL,
            ref_id INT NOT NULL,
            shift_type_id INT NOT NULL,
            updated_by INT NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uk_scope_ref (scope, ref_id)
        ) DEFAULT CHARSET=utf8mb4");
        if (!$pdo->query("SHOW COLUMNS FROM roster_shift_assign LIKE 'auto_src'")->fetch())
            $pdo->exec("ALTER TABLE roster_shift_assign ADD COLUMN auto_src TINYINT NOT NULL DEFAULT 0");
        if (!$pdo->query("SHOW COLUMNS FROM roster_shift_type LIKE 'allow_holiday_work'")->fetch())
            $pdo->exec("ALTER TABLE roster_shift_type ADD COLUMN allow_holiday_work TINYINT NOT NULL DEFAULT 1");
        // 日期重疊時是否取代：1＝這個班別排入時，會把同人同日的其他班別改成它（預設取代）
        if (!$pdo->query("SHOW COLUMNS FROM roster_shift_type LIKE 'replace_overlap'")->fetch())
            $pdo->exec("ALTER TABLE roster_shift_type ADD COLUMN replace_overlap TINYINT NOT NULL DEFAULT 1");
        // 班別生效起日：此日之前不可排這個班別（NULL＝不限）
        if (!$pdo->query("SHOW COLUMNS FROM roster_shift_type LIKE 'effective_from'")->fetch())
            $pdo->exec("ALTER TABLE roster_shift_type ADD COLUMN effective_from DATE NULL");
    }
}

/* ───────── 固定班別：日期重疊取代 ─────────
 * 規則：新排入的班別若 replace_overlap=1，同一人同一天已有的「其他班別」一律被取代（後排的為準）。
 * 受保護、不取代：代理補班(is_agent)、已簽到、換班申請中。
 * 預覽與實際套用共用同一份計畫（roster_shift_overlap_plan），畫面看到的就是實際會做的。 */
if (!function_exists('roster_shift_eff_from')) {
    /** 班別生效起日（Y-m-d 或 null＝不限）。 */
    function roster_shift_eff_from(PDO $pdo, int $sid): ?string {
        roster_shift_auto_ensure($pdo);
        $v = $pdo->query("SELECT effective_from FROM roster_shift_type WHERE id=" . (int)$sid)->fetchColumn();
        return $v ? (string)$v : null;
    }
}
if (!function_exists('roster_shift_date_list')) {
    /** 區間內符合「星期／略過假日」條件的日期清單（$minDate：早於此日的不排）。 */
    function roster_shift_date_list(PDO $pdo, string $df, string $dt, array $weekdays, bool $skipHoliday, ?string $minDate = null): array {
        $ctx = $skipHoliday ? roster_workday_context($pdo, $df, $dt) : null;
        $out = [];
        for ($d = new DateTime($df), $e = new DateTime($dt); $d <= $e; $d->modify('+1 day')) {
            $ds = $d->format('Y-m-d');
            if ($minDate !== null && $ds < $minDate) continue;
            if ($weekdays && !in_array((int)$d->format('N'), $weekdays, true)) continue;
            if ($skipHoliday && !roster_is_workday($ds, $ctx)) continue;
            $out[] = $ds;
        }
        return $out;
    }
}
if (!function_exists('roster_shift_overlap_plan')) {
    /** 會被取代的既有排班列（同人同日、班別不同、非受保護）。$excludeIds＝整張單編輯時即將刪除的舊列，不算重疊。 */
    function roster_shift_overlap_plan(PDO $pdo, int $sid, array $users, array $dates, array $excludeIds = []): array {
        if (!$users || !$dates) return [];
        $rows = [];
        foreach (array_chunk($dates, 200) as $chunk) {
            $sql = "SELECT id,user_id,work_date,shift_type_id FROM roster_shift_assign
                    WHERE shift_type_id<>? AND user_id IN (" . implode(',', array_fill(0, count($users), '?')) . ")
                      AND work_date IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")
                      AND is_agent=0 AND sign_status=0 AND pending_swap_id IS NULL";
            $q = $pdo->prepare($sql); $q->execute(array_merge([$sid], $users, $chunk));
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[] = $r;
        }
        if ($excludeIds) { $ex = array_flip(array_map('intval', $excludeIds)); $rows = array_values(array_filter($rows, fn($r) => !isset($ex[(int)$r['id']]))); }
        return $rows;
    }
}
if (!function_exists('roster_shift_replace_summary')) {
    /** 把被取代的列整理成「誰、哪段期間、原班別→新班別」（同人同原班別、日期連續（含週末空檔）合併成一段）。 */
    function roster_shift_replace_summary(PDO $pdo, array $rows, array $toByRow): array {
        // $toByRow：id => 新班別 id
        $sn = []; foreach ($pdo->query("SELECT id,name FROM roster_shift_type")->fetchAll(PDO::FETCH_ASSOC) as $s) $sn[(int)$s['id']] = $s['name'];
        $nm = roster_user_name_map($pdo, array_map(fn($r) => (int)$r['user_id'], $rows));
        $g = [];
        foreach ($rows as $r) {
            $to = (int)($toByRow[(int)$r['id']] ?? 0);
            $g[$r['user_id'] . '|' . $r['shift_type_id'] . '|' . $to][] = $r['work_date'];
        }
        $out = [];
        foreach ($g as $k => $dates) {
            [$u, $f, $t] = array_map('intval', explode('|', $k));
            sort($dates);
            $s = $dates[0]; $p = $dates[0]; $n = 1;
            $flush = function () use (&$out, &$s, &$p, &$n, $u, $f, $t, $sn, $nm) {
                $out[] = ['user_id' => $u, 'name' => $nm[$u]['name'] ?? ('#' . $u), 'from_id' => $f, 'from_name' => $sn[$f] ?? ('#' . $f),
                          'to_id' => $t, 'to_name' => $sn[$t] ?? ('#' . $t), 'date_from' => $s, 'date_to' => $p, 'days' => $n];
            };
            for ($i = 1; $i < count($dates); $i++) {
                $gap = (int)((strtotime($dates[$i]) - strtotime($p)) / 86400);
                if ($gap > 4) { $flush(); $s = $dates[$i]; $n = 0; }   // 超過連假長度的空檔＝另一段
                $p = $dates[$i]; $n++;
            }
            $flush();
        }
        usort($out, fn($a, $b) => strcmp($a['name'], $b['name']) ?: strcmp($a['date_from'], $b['date_from']));
        return $out;
    }
}
if (!function_exists('roster_shift_fix_overlap_plan')) {
    /** 舊資料整理：同人同日有多個班別時，以「最後排入」的為準（replace_overlap=1 才取代），回傳要刪的列與保留的班別。 */
    function roster_shift_fix_overlap_plan(PDO $pdo): array {
        roster_shift_auto_ensure($pdo);
        $rep = []; foreach ($pdo->query("SELECT id,replace_overlap FROM roster_shift_type")->fetchAll(PDO::FETCH_ASSOC) as $s) $rep[(int)$s['id']] = (int)$s['replace_overlap'];
        $rows = $pdo->query("SELECT a.id,a.user_id,a.work_date,a.shift_type_id,a.is_agent,a.sign_status,a.pending_swap_id
                FROM roster_shift_assign a
                JOIN (SELECT user_id,work_date FROM roster_shift_assign GROUP BY user_id,work_date HAVING COUNT(*)>1) o
                  ON o.user_id=a.user_id AND o.work_date=a.work_date
                ORDER BY a.user_id,a.work_date,a.created_at,a.id")->fetchAll(PDO::FETCH_ASSOC);
        $grp = [];
        foreach ($rows as $r) $grp[$r['user_id'] . '|' . $r['work_date']][] = $r;
        $del = []; $toBy = [];
        foreach ($grp as $list) {
            $win = end($list);
            if (empty($rep[(int)$win['shift_type_id']])) continue;     // 最後排入的班別設為「不取代」→ 維持並存
            if ((int)$win['is_agent'] === 1) continue;                 // 代理補班不當作取代者
            foreach ($list as $r) {
                if ((int)$r['id'] === (int)$win['id'] || (int)$r['shift_type_id'] === (int)$win['shift_type_id']) continue;
                if ((int)$r['is_agent'] === 1 || (int)$r['sign_status'] === 1 || $r['pending_swap_id']) continue;
                $del[] = $r; $toBy[(int)$r['id']] = (int)$win['shift_type_id'];
            }
        }
        return ['rows' => $del, 'to' => $toBy];
    }
}

if (!function_exists('roster_shift_auto_plan')) {
    function roster_shift_auto_plan(PDO $pdo): array {
        roster_shift_auto_ensure($pdo);
        require_once __DIR__ . '/people_lib.php';
        $dept = []; $user = [];
        foreach ($pdo->query("SELECT scope,ref_id,shift_type_id FROM roster_shift_default")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['scope'] === 'dept') $dept[(int)$r['ref_id']] = (int)$r['shift_type_id'];
            else $user[(int)$r['ref_id']] = (int)$r['shift_type_id'];
        }
        $active = [];
        foreach ($pdo->query("SELECT id FROM roster_shift_type WHERE is_active=1")->fetchAll(PDO::FETCH_COLUMN) as $i) $active[(int)$i] = 1;
        $byUser = [];
        foreach (eg_people_list($pdo, ['all_posts' => true]) as $p) $byUser[(int)$p['id']][] = $p;
        $plan = []; $conf = [];
        foreach ($byUser as $uid => $list) {
            if (isset($user[$uid])) { if (isset($active[$user[$uid]])) $plan[$uid] = $user[$uid]; continue; }
            $set = [];
            foreach ($list as $p) {
                $sid = $dept[(int)($p['dept_id'] ?? 0)] ?? null;
                if ($sid !== null && isset($active[$sid])) $set[$sid] = 1;
            }
            if (count($set) > 1) $conf[] = ['user_id' => $uid, 'name' => $list[0]['user_cname'], 'shift_ids' => array_keys($set)];
            elseif (count($set) === 1) $plan[$uid] = array_key_first($set);
        }
        return ['plan' => $plan, 'conflicts' => $conf, 'dept' => $dept, 'user' => $user];
    }
}

if (!function_exists('roster_shift_auto_sync')) {
    /** 重算今天起 $months 個月的自動排班（只動 auto_src=1 且未調班/未簽收者）。 */
    function roster_shift_auto_sync(PDO $pdo, int $actor = 0, int $months = 12): array {
        $P = roster_shift_auto_plan($pdo);
        $plan = $P['plan'];
        $today = date('Y-m-d');
        $to = (new DateTime($today))->modify("+{$months} month")->format('Y-m-d');
        $ctx = roster_workday_context($pdo, $today, $to);
        $del = 0; $ins = 0;
        $pdo->beginTransaction();
        try {
            $rows = $pdo->prepare("SELECT id,user_id,shift_type_id FROM roster_shift_assign
                WHERE auto_src=1 AND work_date>=? AND is_agent=0 AND orig_user_id IS NULL AND sign_status=0 AND pending_swap_id IS NULL");
            $rows->execute([$today]);
            $dst = $pdo->prepare("DELETE FROM roster_shift_assign WHERE id=?");
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (($plan[(int)$r['user_id']] ?? 0) !== (int)$r['shift_type_id']) { $dst->execute([$r['id']]); $del++; }
            }
            $have = [];
            $q = $pdo->prepare("SELECT user_id,work_date FROM roster_shift_assign WHERE work_date BETWEEN ? AND ?");
            $q->execute([$today, $to]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $have[$r['user_id'] . '|' . $r['work_date']] = 1;
            $days = [];
            for ($d = new DateTime($today), $e = new DateTime($to); $d <= $e; $d->modify('+1 day')) {
                $ds = $d->format('Y-m-d'); if (roster_is_workday($ds, $ctx)) $days[] = $ds;
            }
            $st = $pdo->prepare("INSERT INTO roster_shift_assign (shift_type_id,user_id,work_date,created_by,auto_src) VALUES (?,?,?,?,1)");
            $effMap = [];
            foreach ($pdo->query("SELECT id,effective_from FROM roster_shift_type WHERE effective_from IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $er) $effMap[(int)$er['id']] = $er['effective_from'];
            foreach ($plan as $uid => $sid) foreach ($days as $ds) {
                if (isset($have[$uid . '|' . $ds])) continue;
                if (isset($effMap[(int)$sid]) && $ds < $effMap[(int)$sid]) continue;   // 班別尚未生效
                $st->execute([$sid, $uid, $ds, $actor]); $ins++;
            }
            $pdo->commit();
        } catch (Exception $e) { $pdo->rollBack(); throw $e; }
        return ['inserted' => $ins, 'deleted' => $del];
    }
}

if (!function_exists('eg_shift_minutes')) {
    /** 某人某日的排定上班分鐘數（班別起訖跨夜算、扣休息）。沒有排班回 null。資料源＝輪值排班表的固定班別。 */
    function eg_shift_minutes(PDO $pdo, int $uid, string $date): ?int {
        static $st = null;
        if ($st === null) $st = $pdo->prepare("SELECT t.start_time,t.end_time,t.is_overnight,t.break_minutes
            FROM roster_shift_assign a JOIN roster_shift_type t ON t.id=a.shift_type_id WHERE a.user_id=? AND a.work_date=?");
        $st->execute([$uid, $date]);
        $tot = null;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $s = (int)substr($r['start_time'], 0, 2) * 60 + (int)substr($r['start_time'], 3, 2);
            $e = (int)substr($r['end_time'], 0, 2) * 60 + (int)substr($r['end_time'], 3, 2);
            if ((int)$r['is_overnight'] || $e <= $s) $e += 1440;
            $tot = ($tot ?? 0) + max(0, $e - $s - (int)$r['break_minutes']);
        }
        return $tot;
    }
}
