<?php
/**
 * home_dash_lib.php — 整合首頁（views/admin/home_dashboard.php）的卡片登錄與資料查詢（唯一實作）
 *
 * 設計：
 *  - 每張卡片＝一個 key，登錄在 hd_registry()（標題／適用身分／排序／連結）。
 *  - 身分（group）由「使用者所屬部門」對照全站組織角色綁定（org_role_lib）推導，不寫死人名或部門 id：
 *      pm 生管／sales 業務／rd 技術／prod 生產／qc 品管／hr 管理課／gm 總經理（最高核准人員）；
 *      全站管理員視同 gm（看全部）。一個人可同時屬於多個身分，卡片取聯集。
 *  - 卡片資料由 hd_widget_{key}() 各自回傳，API 逐張獨立呼叫並各自 try/catch：一張壞了不影響其他張。
 *  - 全部唯讀，不寫任何業務資料（唯一寫入＝公告「已閱」，走 eg_notice_mark_read 唯一寫入點）。
 *
 * 回傳格式（前端通用渲染）：
 *   ['kpis'=>[['label','value','tone'(ok|warn|bad|'')]], 'cols'=>['欄名'..], 'rows'=>[[..]..], 'note'=>'', 'more'=>int]
 */
require_once __DIR__ . '/org_role_lib.php';

if (!function_exists('hd_registry')) {

    /** 卡片登錄。prio 越小越上面（急迫、需要行動的在前，參考資料在後）。groups 為空＝所有人。 */
    function hd_registry(): array {
        return [
            'notice'         => ['title' => '最新公告',                 'icon' => 'fa-bullhorn',        'prio' => 10, 'groups' => [],                                         'link' => 'views/liveEvent/notice_simple.php'],
            'leave_status'   => ['title' => '各部門請假狀況',           'icon' => 'fa-calendar-times-o','prio' => 20, 'groups' => ['pm','sales','rd','prod','qc','hr','gm'],  'link' => 'views/ADM/leave_request.php'],
            'bom_overdue'    => ['title' => '已過交期的 BOM',           'icon' => 'fa-exclamation-triangle','prio' => 30, 'groups' => ['pm','sales','gm'],                    'link' => 'views/pm/OreadyReply_ForPm_BaseOfTime.php'],
            'bom_urgent'     => ['title' => 'BOM 急件狀態',             'icon' => 'fa-bolt',            'prio' => 31, 'groups' => ['pm','gm'],                                'link' => 'views/pm/OreadyReply_ForPm_BaseOfTime.php'],
            'bom_due_soon'   => ['title' => '交期快到的 BOM（7 天內）', 'icon' => 'fa-clock-o',         'prio' => 32, 'groups' => ['sales','pm','gm'],                        'link' => 'views/pm/OreadyReply_ForPm_BaseOfTime.php'],
            'bom_transfer'   => ['title' => '可移轉到下一關',           'icon' => 'fa-share-square-o',  'prio' => 40, 'groups' => ['pm','gm'],                                'link' => 'views/pm/OreadyReply_ForPm_BaseOfTime.php'],
            'qc_status'      => ['title' => 'QC 檢驗狀態',              'icon' => 'fa-check-square-o',  'prio' => 41, 'groups' => ['pm','qc','gm'],                           'link' => 'views/QC/QC_check_list.php'],
            'bom_stuck'      => ['title' => '停留過久的製程',           'icon' => 'fa-hourglass-half',  'prio' => 42, 'groups' => ['pm','gm'],                                'link' => 'views/pm/OreadyReply_ForPm_BaseOfTime.php'],
            'ready_ship'     => ['title' => '已包裝完成、可以出貨',     'icon' => 'fa-truck',           'prio' => 43, 'groups' => ['pm','gm'],                                'link' => 'views/Sales/Shipping_Quick.php'],
            'qa_abnormal'    => ['title' => '品質異常單狀態',           'icon' => 'fa-medkit',          'prio' => 44, 'groups' => ['qc','gm'],                                'link' => 'views/QA/qa_abnormal_list.php'],
            'machine_report' => ['title' => '各機台報工狀態',           'icon' => 'fa-cogs',            'prio' => 45, 'groups' => ['prod','gm'],                              'link' => 'views/pm/process_report_query.php'],
            'rd_orders'      => ['title' => '訂單追蹤（技術待處理）',   'icon' => 'fa-pencil-square-o', 'prio' => 46, 'groups' => ['rd'],                                     'link' => 'views/Sales/NewOrder_Track.php'],
            'new_orders'     => ['title' => '新進訂單',                 'icon' => 'fa-file-text-o',     'prio' => 50, 'groups' => ['sales','gm'],                             'link' => 'views/Sales/NewOrder_Track.php'],
            'quote_no_order' => ['title' => '報價未下訂',               'icon' => 'fa-hourglass-o',     'prio' => 51, 'groups' => ['sales','gm'],                             'link' => 'views/Sales/quotation_list_NEW.php'],
            'quote_status'   => ['title' => '報價狀況',                 'icon' => 'fa-tags',            'prio' => 52, 'groups' => ['gm'],                                     'link' => 'views/Sales/quotation_list_NEW.php'],
            'tool_inq'       => ['title' => '刀具詢價狀態',             'icon' => 'fa-wrench',          'prio' => 53, 'groups' => ['sales'],                                  'link' => ''],
            'purchase'       => ['title' => '請購品狀態',               'icon' => 'fa-shopping-cart',   'prio' => 60, 'groups' => ['pm','sales','rd','prod','qc','gm'],       'link' => 'views/pages/purchase_request.php'],
            'annual_leave'   => ['title' => '員工特休（所屬部門）',     'icon' => 'fa-plane',           'prio' => 90, 'groups' => [],                                         'link' => ''],
        ];
    }

    /** 這位使用者所屬的全部部門 id（含兼任），不含已離職帳號判斷（呼叫端已登入）。 */
    function hd_user_dept_ids(PDO $db, int $uid): array {
        $st = $db->prepare("SELECT DISTINCT department_id FROM user_department_position_map WHERE user_id = ? AND department_id IS NOT NULL");
        $st->execute([$uid]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** 判定身分。回傳 ['pm','qc',...]；全站管理員一律含 'gm'。 */
    function hd_user_groups(PDO $db, int $uid, bool $isAdmin = false): array {
        $out = [];
        $depts = hd_user_dept_ids($db, $uid);
        $map = ['pm' => 'pm_dept', 'sales' => 'sales_dept', 'rd' => 'rd_dept', 'prod' => 'prod_dept', 'qc' => 'qc_dept', 'hr' => 'hr_dept'];
        foreach ($map as $g => $key) {
            try {
                $ids = array_map('intval', eg_org_dept_ids($db, $key));
                if ($ids && array_intersect($ids, $depts)) $out[] = $g;
            } catch (Throwable $e) {}
        }
        try {
            $top = eg_org_user($db, 'top_approver');
            if ($top && (int)($top['id'] ?? $top['user_id'] ?? 0) === $uid) $out[] = 'gm';
        } catch (Throwable $e) {}
        if ($isAdmin && !in_array('gm', $out, true)) $out[] = 'gm';
        return array_values(array_unique($out));
    }

    /** 這位使用者要看到的卡片（依 prio 排序）。 */
    function hd_widgets_for(array $groups): array {
        $list = [];
        foreach (hd_registry() as $k => $w) {
            if (!$w['groups'] || array_intersect($w['groups'], $groups)) $list[$k] = $w;
        }
        uasort($list, fn($a, $b) => $a['prio'] <=> $b['prio']);
        return $list;
    }

    /* ───────────── 共用小工具 ───────────── */

    /** 進行中的 BOM 條件（processing_state 空＝未結案；'1'＝ERP 結案）。 */
    function hd_bom_active_sql(string $a = 'b'): string {
        return "($a.processing_state IS NULL OR $a.processing_state = '')";
    }

    /**
     * 「目前製程」＝BOM總覽同一口徑：該製令在「最近一次發單日」那天的製程列（只看未結案製令）。
     * 較早製程的狀態列常留在 Q／P／ing 沒被收掉，不限定目前製程會把待驗、待移轉數字灌水好幾倍。
     */
    function hd_cur_from_sql(): string {
        return "FROM bom_ing bi
                JOIN bom b ON b.bom = bi.bom AND " . hd_bom_active_sql('b') . "
                JOIN (SELECT x.bom, MAX(DATE(x.outsource_date)) AS mx FROM bom_ing x
                       JOIN bom bb ON bb.bom = x.bom AND (bb.processing_state IS NULL OR bb.processing_state = '')
                      WHERE x.processing_state IN ('Q','P','ing','E') AND x.outsource_date IS NOT NULL AND x.is_schedule_split = 0
                      GROUP BY x.bom) lt ON lt.bom = bi.bom AND DATE(bi.outsource_date) = lt.mx
                LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no";
    }

    function hd_kpi(string $label, $value, string $tone = ''): array {
        return ['label' => $label, 'value' => $value, 'tone' => $tone];
    }

    function hd_d($v): string {
        if (!$v) return '';
        $t = strtotime((string)$v);
        return $t ? date('Y.m.d', $t) : (string)$v;
    }

    function hd_trim(?string $s, int $n = 24): string {
        $s = trim(preg_replace('/\s+/u', ' ', (string)$s));
        return mb_strlen($s) > $n ? mb_substr($s, 0, $n) . '…' : $s;
    }

    /* ───────────── 各卡片 ───────────── */

    /** 公告：發給我的（全體／我的部門／本人）人工公告，近 30 天，未過發布期限；未閱置頂。 */
    function hd_widget_notice(PDO $db, int $uid, array $ctx): array {
        $depts = $ctx['depts'] ?: [-1];
        $dIn = implode(',', array_map('intval', $depts));
        $sql = "SELECT le.id, le.title, le.content, le.eventdate, le.kind, u.user_cname AS creator,
                       (SELECT COUNT(*) FROM live_event_for_user f WHERE f.live_event_id = le.id AND f.user_id = :u1 AND f.oready_read = 1) AS rd,
                       (SELECT COUNT(*) FROM live_event_response r WHERE r.live_event_id = le.id AND r.user_id = :u2 AND r.read_at IS NOT NULL) AS rd2
                FROM live_event le LEFT JOIN `user` u ON u.id = le.created_by
                WHERE le.ref_type IS NULL AND (le.source IS NULL OR le.source <> '訂單變更') AND le.created_by IS NOT NULL
                  AND le.kind IN ('announce','notice')
                  AND le.eventdate >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
                  AND (le.post_until IS NULL OR le.post_until >= CURDATE())
                  AND (le.enddate IS NULL OR le.enddate >= CURDATE())
                  AND (le.created_by = :u3 OR EXISTS (
                        SELECT 1 FROM live_event_target t WHERE t.live_event_id = le.id AND (
                            t.target_type = 'all'
                            OR (t.target_type = 'dept' AND t.target_id IN ($dIn))
                            OR (t.target_type = 'user' AND t.target_id = :u4))))
                ORDER BY le.eventdate DESC, le.id DESC LIMIT 30";
        $st = $db->prepare($sql);
        $st->execute([':u1' => $uid, ':u2' => $uid, ':u3' => $uid, ':u4' => $uid]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $items = []; $unread = 0;
        foreach ($rows as $r) {
            $isRead = ((int)$r['rd'] > 0 || (int)$r['rd2'] > 0);
            if (!$isRead && (int)$r['created_by'] !== $uid) $unread++;
            $items[] = ['id' => (int)$r['id'], 'title' => (string)$r['title'], 'date' => hd_d($r['eventdate']),
                        'creator' => (string)$r['creator'], 'unread' => !$isRead,
                        'snippet' => hd_trim(strip_tags((string)$r['content']), 60)];
        }
        usort($items, fn($a, $b) => ($b['unread'] <=> $a['unread']));
        return ['kpis' => [hd_kpi('未閱公告', $unread, $unread ? 'warn' : 'ok'), hd_kpi('近 30 天公告', count($items))],
                'notices' => array_slice($items, 0, 8), 'note' => $items ? '' : '近 30 天沒有發給你的公告'];
    }

    /** 各部門請假狀況：今天與未來 7 天已核准的假（依部門分組，兼任者在每個所屬部門各出現一次）。 */
    function hd_widget_leave_status(PDO $db, int $uid, array $ctx): array {
        $st = $db->query("SELECT lr.employee_id, u.user_cname, lt.leave_name, lr.start_datetime, lr.end_datetime
            FROM leave_request lr
            JOIN `user` u ON u.id = lr.employee_id
            JOIN leave_type lt ON lt.id = lr.leave_type_id
            WHERE lr.status = 'approved'
              AND lr.start_datetime < DATE_ADD(CURDATE(), INTERVAL 8 DAY)
              AND lr.end_datetime >= CURDATE()
              AND (u.state IS NULL OR u.state NOT IN (0,90,99))
            ORDER BY lr.start_datetime");
        $leaves = $st->fetchAll(PDO::FETCH_ASSOC);
        $deptOf = [];
        foreach ($db->query("SELECT m.user_id, d.id, d.name, d.sort_order FROM user_department_position_map m JOIN department d ON d.id = m.department_id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $deptOf[(int)$r['user_id']][] = $r;
        }
        $today = date('Y-m-d');
        $by = []; $todayCnt = 0; $seenToday = [];
        foreach ($leaves as $l) {
            $s = substr($l['start_datetime'], 0, 10); $e = substr($l['end_datetime'], 0, 10);
            $isToday = ($s <= $today && $e >= $today);
            $when = $isToday ? '今天' : hd_d($s);
            if ($s !== $e) $when .= '～' . hd_d($e);
            $hhmm = (substr($l['start_datetime'], 11, 5) !== '00:00' || substr($l['end_datetime'], 11, 5) !== '23:59') && $s === $e
                  ? ' ' . substr($l['start_datetime'], 11, 5) . '-' . substr($l['end_datetime'], 11, 5) : '';
            $txt = $l['user_cname'] . '（' . $l['leave_name'] . '・' . $when . $hhmm . '）';
            if ($isToday && empty($seenToday[$l['employee_id']])) { $todayCnt++; $seenToday[$l['employee_id']] = 1; }
            foreach ($deptOf[(int)$l['employee_id']] ?? [['id' => 0, 'name' => '（未分部門）', 'sort_order' => 999]] as $d) {
                $by[(int)$d['id']]['name'] = $d['name'];
                $by[(int)$d['id']]['sort'] = (int)$d['sort_order'];
                $by[(int)$d['id']][$isToday ? 'today' : 'soon'][] = $txt;
            }
        }
        uasort($by, fn($a, $b) => ($a['sort'] <=> $b['sort']));
        $rows = [];
        foreach ($by as $d) {
            $rows[] = [$d['name'], $d['today'] ?? [], $d['soon'] ?? []];
        }
        return ['kpis' => [hd_kpi('今天請假', $todayCnt . ' 人', $todayCnt ? 'warn' : 'ok'), hd_kpi('未來 7 天有假的部門', count($by))],
                'leave_depts' => array_map(fn($r) => ['dept' => $r[0], 'today' => $r[1], 'soon' => $r[2]], $rows),
                'note' => $rows ? '' : '今天起 7 天內沒有人請假'];
    }

    function hd_bom_rows(PDO $db, string $where, string $order, int $limit = 10, array $extraCols = []): array {
        $cnt = (int)$db->query("SELECT COUNT(*) FROM bom b WHERE " . hd_bom_active_sql('b') . " AND $where")->fetchColumn();
        $st = $db->query("SELECT b.bom, b.Client_Name, b.specification, b.sqty, b.Delivery_date, b.priority_type,
                                 DATEDIFF(CURDATE(), b.Delivery_date) AS late
                          FROM bom b WHERE " . hd_bom_active_sql('b') . " AND $where ORDER BY $order LIMIT $limit");
        return [$cnt, $st->fetchAll(PDO::FETCH_ASSOC)];
    }

    function hd_bom_table(array $rows): array {
        $out = [];
        foreach ($rows as $r) {
            $late = (int)$r['late'];
            $dl = hd_d($r['Delivery_date']);
            if ($r['Delivery_date']) $dl .= $late > 0 ? "（逾 {$late} 天）" : ($late === 0 ? '（今天）' : '（剩 ' . (-$late) . ' 天）');
            $pri = $r['priority_type'] === 'E' ? '特急' : ($r['priority_type'] === 'U' ? '急件' : '');
            $out[] = [$r['bom'], hd_trim($r['Client_Name'], 8), hd_trim($r['specification'], 16), (int)$r['sqty'], $dl, $pri];
        }
        return $out;
    }

    function hd_widget_bom_overdue(PDO $db, int $uid, array $ctx): array {
        [$n, $rows] = hd_bom_rows($db, "b.Delivery_date IS NOT NULL AND b.Delivery_date < CURDATE()", "b.Delivery_date ASC");
        return ['kpis' => [hd_kpi('已過交期', $n, $n ? 'bad' : 'ok')],
                'cols' => ['製令', '客戶', '品名規格', '數量', '交期', '急件'], 'rows' => hd_bom_table($rows), 'more' => max(0, $n - count($rows)),
                'note' => $n ? '依交期由舊到新，最舊的最前面' : '目前沒有已過交期的 BOM'];
    }

    function hd_widget_bom_urgent(PDO $db, int $uid, array $ctx): array {
        $w = "b.priority_type IN ('E','U')";
        [$n, $rows] = hd_bom_rows($db, $w, "FIELD(b.priority_type,'E','U'), b.Delivery_date IS NULL, b.Delivery_date ASC", 12);
        $e = (int)$db->query("SELECT COUNT(*) FROM bom b WHERE " . hd_bom_active_sql('b') . " AND b.priority_type='E'")->fetchColumn();
        return ['kpis' => [hd_kpi('特急件', $e, $e ? 'bad' : 'ok'), hd_kpi('急件', $n - $e, ($n - $e) ? 'warn' : 'ok')],
                'cols' => ['製令', '客戶', '品名規格', '數量', '交期', '急件'], 'rows' => hd_bom_table($rows), 'more' => max(0, $n - count($rows))];
    }

    function hd_widget_bom_due_soon(PDO $db, int $uid, array $ctx): array {
        [$n, $rows] = hd_bom_rows($db, "b.Delivery_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)", "b.Delivery_date ASC");
        return ['kpis' => [hd_kpi('7 天內到期', $n, $n ? 'warn' : 'ok')],
                'cols' => ['製令', '客戶', '品名規格', '數量', '交期', '急件'], 'rows' => hd_bom_table($rows), 'more' => max(0, $n - count($rows))];
    }

    /** 可移轉到下一關：生管待移轉(P)，或 QC 已按完成但狀態還在 Q。 */
    function hd_widget_bom_transfer(PDO $db, int $uid, array $ctx): array {
        $base = hd_cur_from_sql() . " WHERE bi.is_schedule_split = 0
                   AND (bi.processing_state = 'P' OR (bi.processing_state = 'Q' AND bi.qc_completed = 1))";
        $n = (int)$db->query("SELECT COUNT(*) $base")->fetchColumn();
        $st = $db->query("SELECT b.bom, b.Client_Name, pn.ProcessName, bi.sqty, COALESCE(bi.qc_completed_at, bi.QC_check_date) AS t, b.priority_type
                          $base ORDER BY FIELD(b.priority_type,'E','U'), t ASC LIMIT 12");
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [$r['bom'], hd_trim($r['Client_Name'], 8), (string)$r['ProcessName'], (int)$r['sqty'], hd_d($r['t']),
                       $r['priority_type'] === 'E' ? '特急' : ($r['priority_type'] === 'U' ? '急件' : '')];
        }
        return ['kpis' => [hd_kpi('待生管移轉', $n, $n ? 'warn' : 'ok')],
                'cols' => ['製令', '客戶', '目前製程', '數量', '檢驗完成', '急件'], 'rows' => $rows, 'more' => max(0, $n - count($rows)),
                'note' => '檢驗已完成、等生管移轉到下一關（急件優先、等最久的在前）'];
    }

    function hd_widget_qc_status(PDO $db, int $uid, array $ctx): array {
        $base = hd_cur_from_sql() . " WHERE bi.is_schedule_split = 0 AND bi.processing_state = 'Q' AND IFNULL(bi.qc_completed,0) = 0";
        $n = (int)$db->query("SELECT COUNT(*) $base")->fetchColumn();
        $today = (int)$db->query("SELECT COUNT(*) FROM qc_check WHERE DATE(QC_check_date) = CURDATE()")->fetchColumn();
        $done7 = (int)$db->query("SELECT COUNT(*) FROM qc_check WHERE QC_check_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)")->fetchColumn();
        $st = $db->query("SELECT b.bom, b.Client_Name, pn.ProcessName, bi.sqty, bi.return_date, b.priority_type $base
                          ORDER BY FIELD(b.priority_type,'E','U'), bi.return_date IS NULL, bi.return_date ASC LIMIT 10");
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [$r['bom'], hd_trim($r['Client_Name'], 8), (string)$r['ProcessName'], (int)$r['sqty'], hd_d($r['return_date']),
                       $r['priority_type'] === 'E' ? '特急' : ($r['priority_type'] === 'U' ? '急件' : '')];
        }
        return ['kpis' => [hd_kpi('待驗', $n, $n ? 'warn' : 'ok'), hd_kpi('今天已驗', $today), hd_kpi('近 7 天已驗', $done7)],
                'cols' => ['製令', '客戶', '製程', '數量', '回廠日', '急件'], 'rows' => $rows, 'more' => max(0, $n - count($rows))];
    }

    /** 停留過久：目前製程卡在待驗／待移轉超過 3 天，或加工中超過 14 天（外發加工本來就比較久，門檻放寬）。 */
    function hd_widget_bom_stuck(PDO $db, int $uid, array $ctx): array {
        $ref = "CASE bi.processing_state WHEN 'Q' THEN COALESCE(bi.return_date, bi.outsource_date)
                                          WHEN 'P' THEN COALESCE(bi.qc_completed_at, bi.QC_check_date, bi.return_date)
                                          ELSE bi.outsource_date END";
        $base = hd_cur_from_sql() . " WHERE bi.is_schedule_split = 0 AND bi.processing_state IN ('ing','Q','P') AND $ref IS NOT NULL
                   AND DATEDIFF(CURDATE(), $ref) > CASE bi.processing_state WHEN 'ing' THEN 14 ELSE 3 END";
        $n = (int)$db->query("SELECT COUNT(*) $base")->fetchColumn();
        $st = $db->query("SELECT b.bom, b.Client_Name, pn.ProcessName, bi.processing_state, DATEDIFF(CURDATE(), $ref) AS d $base ORDER BY d DESC LIMIT 12");
        $lab = ['ing' => '加工中', 'Q' => '待驗', 'P' => '待移轉'];
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [$r['bom'], hd_trim($r['Client_Name'], 8), (string)$r['ProcessName'], $lab[$r['processing_state']] ?? '', (int)$r['d'] . ' 天'];
        }
        return ['kpis' => [hd_kpi('停留過久', $n, $n ? 'bad' : 'ok')],
                'cols' => ['製令', '客戶', '目前製程', '狀態', '已停留'], 'rows' => $rows, 'more' => max(0, $n - count($rows)),
                'note' => '目前製程：待驗／待移轉超過 3 天、加工中（外發）超過 14 天；停留最久的在前'];
    }

    /** 已包裝完成、可以出貨：沿用快速出貨同一套可出量（sq_bom_avail_map），只看未結案的製令。 */
    function hd_widget_ready_ship(PDO $db, int $uid, array $ctx): array {
        require_once __DIR__ . '/shipping_lib.php';
        $boms = $db->query("SELECT bom FROM bom b WHERE " . hd_bom_active_sql('b'))->fetchAll(PDO::FETCH_COLUMN);
        $map = sq_bom_avail_map($db, $boms);
        $avail = [];
        foreach ($map as $bom => $m) if ((int)$m['avail'] > 0) $avail[$bom] = (int)$m['avail'];
        $rows = [];
        if ($avail) {
            $in = implode(',', array_map(fn($b) => $db->quote((string)$b), array_keys($avail)));
            foreach ($db->query("SELECT bom, Client_Name, specification, Delivery_date, priority_type FROM bom WHERE bom IN ($in)
                                  ORDER BY FIELD(priority_type,'E','U'), Delivery_date IS NULL, Delivery_date ASC")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $rows[] = [$r['bom'], hd_trim($r['Client_Name'], 8), hd_trim($r['specification'], 16), $avail[$r['bom']], hd_d($r['Delivery_date']),
                           $r['priority_type'] === 'E' ? '特急' : ($r['priority_type'] === 'U' ? '急件' : '')];
            }
        }
        $n = count($rows);
        return ['kpis' => [hd_kpi('可出貨製令', $n, $n ? 'ok' : ''), hd_kpi('可出貨總件數', array_sum($avail))],
                'cols' => ['製令', '客戶', '品名規格', '可出量', '交期', '急件'], 'rows' => array_slice($rows, 0, 12), 'more' => max(0, $n - 12),
                'note' => '可出量＝已完工量扣掉已出貨與報廢，與快速出貨同一口徑'];
    }

    function hd_widget_qa_abnormal(PDO $db, int $uid, array $ctx): array {
        require_once __DIR__ . '/qa_abnormal_lib.php';
        $ids = $db->query("SELECT id FROM qa_abnormal_order WHERE IFNULL(is_closed,0) = 0 ORDER BY id DESC LIMIT 200")->fetchAll(PDO::FETCH_COLUMN);
        $n = count($ids);
        $rows = []; $by = [];
        if ($ids) {
            $map = qab_status_map($db, array_map('intval', $ids));
            $info = $db->query("SELECT id, abnormal_order_no, client_name, part_no, fill_date, occurrence_date FROM qa_abnormal_order WHERE id IN (" . implode(',', array_map('intval', $ids)) . ") ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($info as $r) {
                $m = $map[(int)$r['id']] ?? [];
                $label = (string)($m['label'] ?? ($m['status']['label'] ?? '處理中'));
                $by[$label] = ($by[$label] ?? 0) + 1;
                if (count($rows) < 10) $rows[] = [$r['abnormal_order_no'], hd_trim($r['client_name'], 8), hd_trim($r['part_no'], 16), hd_d($r['fill_date'] ?: $r['occurrence_date']), $label];
            }
        }
        $kp = [hd_kpi('未結案', $n, $n ? 'warn' : 'ok')];
        arsort($by);
        foreach (array_slice($by, 0, 3, true) as $l => $c) $kp[] = hd_kpi($l, $c);
        return ['kpis' => $kp, 'cols' => ['單號', '客戶', '料號', '日期', '狀態'], 'rows' => $rows, 'more' => max(0, $n - count($rows))];
    }

    function hd_widget_machine_report(PDO $db, int $uid, array $ctx): array {
        $st = $db->query("SELECT COALESCE(NULLIF(m.field_no,''), m.machine) AS nm, m.machine_id,
                 (SELECT COUNT(*) FROM pm_process_daily_report r WHERE r.machine_id = m.machine_id AND r.report_date = CURDATE()) AS cnt,
                 (SELECT COALESCE(SUM(r.produced_qty),0) FROM pm_process_daily_report r WHERE r.machine_id = m.machine_id AND r.report_date = CURDATE()) AS qty,
                 (SELECT MAX(r.report_date) FROM pm_process_daily_report r WHERE r.machine_id = m.machine_id) AS last_d
            FROM machine_list m WHERE m.disabled_date IS NULL AND IFNULL(m.state,0) = 0
            ORDER BY cnt DESC, last_d DESC");
        $rows = []; $act = 0; $total = 0; $idle = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!$r['last_d'] && !(int)$r['cnt']) continue;     // 從沒報過工的機台不列
            $total++;
            if ((int)$r['cnt'] > 0) $act++; else $idle++;
            $rows[] = [$r['nm'], (int)$r['cnt'] ? ((int)$r['cnt'] . ' 筆') : '今天尚未報工', (int)$r['qty'], hd_d($r['last_d'])];
        }
        return ['kpis' => [hd_kpi('今天有報工的機台', $act, $act ? 'ok' : 'warn'), hd_kpi('今天尚未報工', $idle, $idle ? 'warn' : 'ok')],
                'cols' => ['機台', '今天報工', '今天產量', '最近報工日'], 'rows' => array_slice($rows, 0, 14), 'more' => max(0, count($rows) - 14),
                'note' => '只列有報工紀錄的機台；假日或機台閒置時「今天尚未報工」是正常的'];
    }

    function hd_widget_rd_orders(PDO $db, int $uid, array $ctx): array {
        require_once __DIR__ . '/eng_log_lib.php';
        require_once __DIR__ . '/design_alert_lib.php';
        $open = "(
" . el_order_open_exists_sql('ot') . "
)";
        $pend = "(
" . oda_pending_exists_sql('ot') . "
)";
        $base = "FROM order_track ot WHERE (ot.pmGet IS NULL) AND (ot.Order_status IS NULL OR ot.Order_status <> 6)";
        $one = fn(string $extra, bool $mine) => (int)$db->query("SELECT COUNT(*) $base $extra" . ($mine ? " AND ot.ate = " . (int)$uid : ''))->fetchColumn();
        $kp = [
            hd_kpi('處理中（未轉生管）', $one('', false), ''),
            hd_kpi('批圖溝通中', $one("AND $open", false), 'warn'),
            hd_kpi('設計待處理', $one("AND $pend", false), 'bad'),
            hd_kpi('我負責的處理中', $one('', true)),
        ];
        $st = $db->query("SELECT ot.Order_oo, ot.Client_name, ot.Specification, ot.Qty, ot.Delivery_date, ot.is_urgent, u.user_cname,
                     $pend AS pend, $open AS opn
                FROM order_track ot LEFT JOIN `user` u ON u.id = ot.ate
                WHERE (ot.pmGet IS NULL) AND (ot.Order_status IS NULL OR ot.Order_status <> 6) AND ($pend OR $open) ORDER BY ot.is_urgent DESC, ot.Delivery_date IS NULL, ot.Delivery_date ASC LIMIT 12");
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $flag = ((int)$r['pend'] ? '設計待處理' : '') . ((int)$r['opn'] ? ((int)$r['pend'] ? '・' : '') . '批圖溝通中' : '');
            $rows[] = [$r['Order_oo'], hd_trim($r['Client_name'], 8), hd_trim($r['Specification'], 16), (int)$r['Qty'], hd_d($r['Delivery_date']), (string)$r['user_cname'], ((int)$r['is_urgent'] ? '急件・' : '') . $flag];
        }
        return ['kpis' => $kp, 'cols' => ['訂單', '客戶', '品名規格', '數量', '交期', '設計者', '狀態'], 'rows' => $rows,
                'note' => '只列「批圖溝通中」或「設計待處理」的訂單，急件優先、交期近的在前'];
    }

    function hd_widget_new_orders(PDO $db, int $uid, array $ctx): array {
        $ok = "(Order_status IS NULL OR Order_status <> 6)";
        $w7 = (int)$db->query("SELECT COUNT(*) FROM order_track WHERE $ok AND Order_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)")->fetchColumn();
        $mo = (int)$db->query("SELECT COUNT(*) FROM order_track WHERE $ok AND Order_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01')")->fetchColumn();
        $np = (int)$db->query("SELECT COUNT(*) FROM order_track WHERE $ok AND pmGet IS NULL AND Order_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)")->fetchColumn();
        $st = $db->query("SELECT Order_oo, Client_name, Specification, Qty, Delivery_date, Order_date, is_urgent FROM order_track
                          WHERE $ok AND Order_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY) ORDER BY Order_date DESC, Order_id DESC LIMIT 10");
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [$r['Order_oo'], hd_d($r['Order_date']), hd_trim($r['Client_name'], 8), hd_trim($r['Specification'], 16), (int)$r['Qty'], hd_d($r['Delivery_date']), (int)$r['is_urgent'] ? '急件' : ''];
        }
        return ['kpis' => [hd_kpi('近 7 天新單', $w7), hd_kpi('本月新單', $mo), hd_kpi('近 30 天尚未轉生管', $np, $np ? 'warn' : 'ok')],
                'cols' => ['訂單', '下單日', '客戶', '品名規格', '數量', '交期', '急件'], 'rows' => $rows, 'more' => max(0, $w7 - count($rows))];
    }

    /** 報價未下訂：已核准、近 90 天、沒有任何訂單引用該報價單號，且還在有效期內。 */
    function hd_widget_quote_no_order(PDO $db, int $uid, array $ctx): array {
        $base = "FROM quotation_list q WHERE q.approval_status = 'approved' AND IFNULL(q.is_draft,0) = 0 AND IFNULL(q.is_temp_save,0) = 0
                   AND q.quote_date >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)
                   AND (q.valid_until IS NULL OR q.valid_until >= CURDATE())
                   AND NOT EXISTS (SELECT 1 FROM order_track ot WHERE ot.quote_no = q.quote_no)";
        $n = (int)$db->query("SELECT COUNT(*) $base")->fetchColumn();
        $st = $db->query("SELECT q.quote_no, q.quote_date, q.client_name, q.total_amount, q.valid_until, DATEDIFF(CURDATE(), q.quote_date) AS d $base ORDER BY q.quote_date ASC LIMIT 10");
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [$r['quote_no'], hd_d($r['quote_date']), hd_trim($r['client_name'], 10), $r['total_amount'] !== null ? number_format((float)$r['total_amount']) : '', hd_d($r['valid_until']), (int)$r['d'] . ' 天'];
        }
        return ['kpis' => [hd_kpi('報價未下訂', $n, $n ? 'warn' : 'ok')],
                'cols' => ['報價單', '報價日', '客戶', '金額', '有效至', '已過'], 'rows' => $rows, 'more' => max(0, $n - count($rows)),
                'note' => '近 90 天已核准、尚在有效期內、系統裡找不到對應訂單的報價；最久的在前，適合追蹤客戶'];
    }

    function hd_widget_quote_status(PDO $db, int $uid, array $ctx): array {
        $m = "q.quote_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01') AND IFNULL(q.is_draft,0) = 0 AND IFNULL(q.is_temp_save,0) = 0";
        $r = $db->query("SELECT COUNT(*) c, SUM(q.approval_status='approved') ap, SUM(q.approval_status='pending') pe, COALESCE(SUM(q.total_amount),0) amt FROM quotation_list q WHERE $m")->fetch(PDO::FETCH_ASSOC);
        $st = $db->query("SELECT q.quote_no, q.quote_date, q.client_name, q.total_amount FROM quotation_list q
                          WHERE q.approval_status = 'pending' AND IFNULL(q.is_draft,0) = 0 ORDER BY q.quote_date ASC LIMIT 8");
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) $rows[] = [$x['quote_no'], hd_d($x['quote_date']), hd_trim($x['client_name'], 10), $x['total_amount'] !== null ? number_format((float)$x['total_amount']) : ''];
        $pend = (int)$db->query("SELECT COUNT(*) FROM quotation_list WHERE approval_status='pending' AND IFNULL(is_draft,0)=0")->fetchColumn();
        return ['kpis' => [hd_kpi('本月報價', (int)$r['c']), hd_kpi('已核准', (int)$r['ap']), hd_kpi('待核准', $pend, $pend ? 'warn' : 'ok'), hd_kpi('本月報價總額', number_format((float)$r['amt']))],
                'cols' => ['待核准報價', '報價日', '客戶', '金額'], 'rows' => $rows, 'more' => max(0, $pend - count($rows))];
    }

    function hd_widget_tool_inq(PDO $db, int $uid, array $ctx): array {
        $n = (int)$db->query("SELECT COUNT(*) FROM tool_inq WHERE IFNULL(is_closed,0) = 0")->fetchColumn();
        $st = $db->query("SELECT inq_no, inq_date, customer_text, part_no_text, tool_type, qty, DATEDIFF(CURDATE(), inq_date) AS d FROM tool_inq WHERE IFNULL(is_closed,0) = 0 ORDER BY inq_date ASC LIMIT 10");
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [$r['inq_no'], hd_d($r['inq_date']), hd_trim($r['customer_text'], 8), hd_trim($r['part_no_text'], 16), (string)$r['tool_type'], (int)$r['qty'], (int)$r['d'] . ' 天'];
        }
        $old = (int)$db->query("SELECT COUNT(*) FROM tool_inq WHERE IFNULL(is_closed,0) = 0 AND inq_date < DATE_SUB(CURDATE(), INTERVAL 14 DAY)")->fetchColumn();
        return ['kpis' => [hd_kpi('詢價中（未結案）', $n, $n ? 'warn' : 'ok'), hd_kpi('超過 14 天未結案', $old, $old ? 'bad' : 'ok')],
                'cols' => ['詢價單', '日期', '客戶', '料號', '刀具', '數量', '已過'], 'rows' => $rows, 'more' => max(0, $n - count($rows))];
    }

    /** 請購品狀態：一般人看自己申請的未完成請購；總經理／管理員看全公司。 */
    function hd_widget_purchase(PDO $db, int $uid, array $ctx): array {
        require_once __DIR__ . '/purchase_lib.php';
        $all = in_array('gm', $ctx['groups'], true);
        $done = "('received','closed','rejected','canceled')";
        $w = "is_active = 1 AND status NOT IN $done" . ($all ? '' : " AND requester_id = " . (int)$uid);
        $n = (int)$db->query("SELECT COUNT(*) FROM purchase_request WHERE $w")->fetchColumn();
        $by = $db->query("SELECT status, COUNT(*) c FROM purchase_request WHERE $w GROUP BY status ORDER BY c DESC")->fetchAll(PDO::FETCH_KEY_PAIR);
        $lab = defined('PURCHASE_STATUS') ? PURCHASE_STATUS : [];
        $kp = [hd_kpi($all ? '全公司未完成請購' : '我的未完成請購', $n, $n ? 'warn' : 'ok')];
        foreach (array_slice($by, 0, 3, true) as $s => $c) $kp[] = hd_kpi($lab[$s] ?? $s, $c);
        $st = $db->query("SELECT req_no, title, status, need_date, requester_name, is_urgent FROM purchase_request WHERE $w
                          ORDER BY is_urgent DESC, need_date IS NULL, need_date ASC LIMIT 10");
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [$r['req_no'], hd_trim($r['title'], 16), $lab[$r['status']] ?? $r['status'], hd_d($r['need_date']), (string)$r['requester_name'], (int)$r['is_urgent'] ? '急' : ''];
        }
        return ['kpis' => $kp, 'cols' => ['請購單', '品名', '狀態', '需求日', '申請人', '急'], 'rows' => $rows, 'more' => max(0, $n - count($rows)),
                'note' => $all ? '' : '只列你自己申請且尚未到貨的請購'];
    }

    /** 員工特休：每個「我所屬的部門」各一張表（同時有三個部門職位就三張）。天數沿用員工管理同一套規則。 */
    function hd_widget_annual_leave(PDO $db, int $uid, array $ctx): array {
        require_once __DIR__ . '/annual_leave_lib.php';
        require_once __DIR__ . '/leave_lib.php';
        $y = (int)date('Y');
        $out = [];
        foreach ($ctx['depts'] as $did) {
            $dn = $db->prepare("SELECT name FROM department WHERE id = ?"); $dn->execute([$did]);
            $dname = (string)$dn->fetchColumn();
            $st = $db->prepare("SELECT DISTINCT u.id, u.user_cname, p.name AS pos, p.sort_order
                FROM user_department_position_map m JOIN `user` u ON u.id = m.user_id LEFT JOIN position p ON p.id = m.position_id
                WHERE m.department_id = ? AND (u.state IS NULL OR u.state NOT IN (0,90,99)) AND (u.user_status IS NULL OR u.user_status NOT IN (90,99))
                ORDER BY p.sort_order ASC, u.id ASC");
            $st->execute([$did]);
            $rows = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $s = eg_leave_annual_summary($db, (int)$r['id'], $y);
                $rows[] = [(string)$r['pos'], $r['user_cname'], hd_d($s['hire']), $s['entitlement'] + 0, $s['used'] + 0, $s['pending'] + 0, $s['remaining'] + 0];
            }
            $out[] = ['dept' => $dname, 'cols' => ['職稱', '姓名', '入職日', "{$y} 特休", '已休', '送審中', '剩餘'], 'rows' => $rows];
        }
        return ['kpis' => [hd_kpi('我的部門數', count($out))], 'tables' => $out, 'note' => $out ? '依「請假系統」同一套特休規則計算；實際天數以管理課公告為主' : '尚未設定所屬部門'];
    }
}
