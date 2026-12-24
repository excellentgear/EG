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
            'notice'         => ['title' => '公告・通知・聯絡單',                 'icon' => 'fa-bullhorn',        'prio' => 10, 'tab' => 'home', 'groups' => [],                                         'link' => 'views/liveEvent/notice_simple.php'],
            'leave_status'   => ['title' => '各部門請假與行事曆（本週起 4 週）',           'icon' => 'fa-calendar-times-o','prio' => 20, 'tab' => 'home', 'groups' => ['pm','sales','rd','prod','qc','hr','gm'],  'link' => 'views/ADM/leave_request.php'],
            'bom_overdue'    => ['title' => '已過交期的 BOM',           'icon' => 'fa-exclamation-triangle','prio' => 30, 'tab' => 'prod', 'groups' => ['pm','sales','gm'],                    'link' => 'views/pm/OreadyReply_ForPm_BaseOfTime.php'],
            'bom_urgent'     => ['title' => 'BOM 急件狀態',             'icon' => 'fa-bolt',            'prio' => 31, 'tab' => 'prod', 'groups' => ['pm','gm'],                                'link' => 'views/pm/OreadyReply_ForPm_BaseOfTime.php'],
            'bom_due_soon'   => ['title' => '交期快到的 BOM（7 天內）', 'icon' => 'fa-clock-o',         'prio' => 32, 'tab' => 'prod', 'groups' => ['sales','pm','gm'],                        'link' => 'views/pm/OreadyReply_ForPm_BaseOfTime.php'],
            'bom_transfer'   => ['title' => '可移轉到下一關',           'icon' => 'fa-share-square-o',  'prio' => 40, 'tab' => 'prod', 'groups' => ['pm','gm'],                                'link' => 'views/pm/OreadyReply_ForPm_BaseOfTime.php'],
            'qc_status'      => ['title' => 'QC 檢驗狀態',              'icon' => 'fa-check-square-o',  'prio' => 41, 'tab' => 'qa', 'groups' => ['pm','qc','gm'],                           'link' => 'views/QC/QC_check_list.php'],
            'bom_stuck'      => ['title' => '停留過久的製程',           'icon' => 'fa-hourglass-half',  'prio' => 42, 'tab' => 'prod', 'groups' => ['pm','gm'],                                'link' => 'views/pm/OreadyReply_ForPm_BaseOfTime.php'],
            'ready_ship'     => ['title' => '已包裝完成、可以出貨',     'icon' => 'fa-truck',           'prio' => 43, 'tab' => 'prod', 'groups' => ['pm','gm'],                                'link' => 'views/Sales/Shipping_Quick.php'],
            'qa_abnormal'    => ['title' => '品質異常單狀態',           'icon' => 'fa-medkit',          'prio' => 44, 'tab' => 'qa', 'groups' => ['qc','gm'],                                'link' => 'views/QA/qa_abnormal_list.php'],
            'machine_report' => ['title' => '各機台報工狀態',           'icon' => 'fa-cogs',            'prio' => 45, 'tab' => 'prod', 'groups' => ['prod','gm'],                              'link' => 'views/pm/process_report_query.php'],
            'rd_orders'      => ['title' => '訂單追蹤（技術待處理）',   'icon' => 'fa-pencil-square-o', 'prio' => 46, 'tab' => 'order', 'groups' => ['rd'],                                     'link' => 'views/Sales/NewOrder_Track.php'],
            'new_orders'     => ['title' => '新進訂單',                 'icon' => 'fa-file-text-o',     'prio' => 50, 'tab' => 'order', 'groups' => ['sales','gm'],                             'link' => 'views/Sales/NewOrder_Track.php'],
            'quote_no_order' => ['title' => '報價未下訂',               'icon' => 'fa-hourglass-o',     'prio' => 51, 'tab' => 'order', 'groups' => ['sales','gm'],                             'link' => 'views/Sales/quotation_list_NEW.php'],
            'quote_status'   => ['title' => '報價狀況',                 'icon' => 'fa-tags',            'prio' => 52, 'tab' => 'order', 'groups' => ['gm'],                                     'link' => 'views/Sales/quotation_list_NEW.php'],
            'tool_inq'       => ['title' => '刀具詢價狀態',             'icon' => 'fa-wrench',          'prio' => 53, 'tab' => 'order', 'groups' => ['sales'],                                  'link' => ''],
            'purchase'       => ['title' => '請購品狀態',               'icon' => 'fa-shopping-cart',   'prio' => 60, 'tab' => 'buy', 'groups' => ['pm','sales','rd','prod','qc','gm'],       'link' => 'views/pages/purchase_request.php'],
            'annual_leave'   => ['title' => '員工特休（所屬部門）',     'icon' => 'fa-plane',           'prio' => 90, 'tab' => 'home', 'groups' => [],                                         'link' => ''],
        ];
    }

    /** 「前往」連結的權限：比照左側選單（沒有該頁權限就不輸出連結）；全站管理員一律可。 */
    function hd_link_ok(PDO $db, int $uid, bool $isAdmin, string $link): bool {
        if ($link === '') return false;
        if ($isAdmin) return true;
        $alt = ['views/Sales/NewOrder_Track.php' => ['/EGsystem/src/store/_cleanNewOrder_Track.php', '/EGsystem/src/store/_cleanOrder_Track_ate_only.php']];
        foreach ($alt[$link] ?? ['/EGsystem/' . $link] as $u) if (hd_menu_ok($db, $uid, $u)) return true;
        return false;
    }

    /** 頁中分頁（依序顯示；使用者沒有任何卡片的分頁不顯示） */
    function hd_tabs(): array {
        return ['home' => '公告與請假', 'prod' => '交期與生產', 'qa' => '品質', 'order' => '訂單與報價', 'buy' => '請購'];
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

    /** 管理員是否開啟「特休已休／送審中／剩餘」（預設關閉：目前仍是人工送假單，假別不一定正確）。 */
    function hd_leave_detail_on(PDO $db): bool {
        try {
            $st = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'home_leave_detail_on'");
            $st->execute();
            return (string)$st->fetchColumn() === '1';
        } catch (Throwable $e) { return false; }
    }

    /** 這個人本月／今年（以請假起日歸屬）已核准的病假、事假、特休天數。 */
    function hd_my_leave_days(PDO $db, int $uid): array {
        $out = ['m' => ['病假' => 0.0, '事假' => 0.0, '特休' => 0.0], 'y' => ['病假' => 0.0, '事假' => 0.0, '特休' => 0.0]];
        try {
            $st = $db->prepare("SELECT lt.leave_name n, DATE_FORMAT(lr.start_datetime, '%Y-%m') ym, YEAR(lr.start_datetime) y, COALESCE(SUM(lr.total_days),0) d
                FROM leave_request lr JOIN leave_type lt ON lt.id = lr.leave_type_id
                WHERE lr.employee_id = ? AND lr.status = 'approved' AND lt.leave_name IN ('病假','事假','特休') AND YEAR(lr.start_datetime) = ?
                GROUP BY lt.leave_name, ym, y");
            $st->execute([$uid, (int)date('Y')]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out['y'][$r['n']] += (float)$r['d'];
                if ($r['ym'] === date('Y-m')) $out['m'][$r['n']] += (float)$r['d'];
            }
        } catch (Throwable $e) { error_log('hd_my_leave_days: ' . $e->getMessage()); }
        return $out;
    }

    /** 病假／事假的全年度上限與「接近上限」比例（管理員可改，法規調整時不用改程式）。 */
    function hd_leave_limits(PDO $db): array {
        $d = ['sick' => 14.0, 'personal' => 30.0, 'warn' => 80.0];
        try {
            $st = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'home_leave_limits'");
            $st->execute();
            $j = json_decode((string)$st->fetchColumn(), true);
            if (is_array($j)) foreach ($d as $k => $v) if (isset($j[$k]) && is_numeric($j[$k]) && (float)$j[$k] > 0) $d[$k] = (float)$j[$k];
        } catch (Throwable $e) {}
        if ($d['warn'] > 100) $d['warn'] = 100.0;
        return $d;
    }

    function hd_kpi(string $label, $value, string $tone = '', string $key = ''): array {
        return ['label' => $label, 'value' => $value, 'tone' => $tone, 'key' => $key];
    }

    function hd_d($v): string {
        if (!$v) return '';
        $t = strtotime((string)$v);
        return $t ? date('Y.m.d', $t) : (string)$v;
    }

    /**
     * 「這個人在左側選單看不看得到這一頁」——與 views/partPage/sideAndTopBarMenu.html 完全相同的判定（唯一鏡像）：
     *   ① 該頁是「單頁模組」（system_modules.page_id）：模組群組權限，或持有該模組角色
     *   ② 單一頁面權限（user_module_permissions scope=page）
     *   ③ 所屬群組的群組權限（scope=group，module_code＝該群組對應的模組）
     *   ④ 角色機制：持有「該頁面檔名對應模組（role_modules_lib）」的任一角色
     * 注意：不可改用 asdoc_page_lib 的 eg_asdoc_page_can_open——它多承認「持有該群組任一角色」，
     * 比選單寬鬆，會讓選單看不到的頁面在首頁仍出現連結（2026-12-16 使用者回報行事曆設定頁）。
     */
    function hd_menu_ok(PDO $db, int $uid, string $url): bool {
        static $cache = [], $perms = [], $mods = null;
        if ($uid <= 0 || $url === '') return false;
        $path = strtok($url, '?');
        $ck = $uid . '|' . $path;
        if (isset($cache[$ck])) return $cache[$ck];
        if (!function_exists('rf_has_module_role')) require_once __DIR__ . '/role_features_helper.php';
        require_once __DIR__ . '/role_modules_lib.php';
        if (!isset($perms[$uid])) {
            $perms[$uid] = ['page' => [], 'group' => []];
            $st = $db->prepare("SELECT scope, module_code FROM user_module_permissions WHERE user_id = ?");
            $st->execute([$uid]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ($r['scope'] === 'page') $perms[$uid]['page'][$r['module_code']] = 1;
                elseif ($r['scope'] === 'group') $perms[$uid]['group'][$r['module_code']] = 1;
            }
        }
        if ($mods === null) {
            $mods = [];
            foreach (eg_role_modules() as $mk => $def) {
                if (($def['page'] ?? '') === '' || $mk === 'attach_dl') continue;
                $mods[$def['page']][] = $mk;
            }
        }
        $ok = false;
        try {
            $st = $db->prepare("SELECT page_id, group_id FROM system_module_pages WHERE (page_url IS NOT NULL AND page_url <> '' AND ? LIKE CONCAT('%', page_url)) LIMIT 1");
            $st->execute([$path]);
            $pg = $st->fetch(PDO::FETCH_ASSOC);
            if ($pg) {
                $pid = (int)$pg['page_id'];
                // ① 單頁模組
                $st = $db->prepare("SELECT module_code FROM system_modules WHERE page_id = ?");
                $st->execute([$pid]);
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $mc) {
                    if (isset($perms[$uid]['group'][$mc]) || rf_has_module_role($db, $uid, $mc)) $ok = true;
                }
                // ② 單頁權限
                if (!$ok && isset($perms[$uid]['page'][$pid])) $ok = true;
                // ③ 群組權限
                if (!$ok && !empty($pg['group_id'])) {
                    $st = $db->prepare("SELECT module_code FROM system_modules WHERE group_id = ?");
                    $st->execute([(int)$pg['group_id']]);
                    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $mc) if (isset($perms[$uid]['group'][$mc])) $ok = true;
                }
                // ④ 角色機制（頁面檔名 → 模組）
                if (!$ok) {
                    foreach ($mods[basename($path)] ?? [] as $m) if (rf_has_module_role($db, $uid, $m)) { $ok = true; break; }
                }
            }
        } catch (Throwable $e) { error_log('hd_menu_ok: ' . $e->getMessage()); }
        return $cache[$ck] = $ok;
    }

    /**
     * 可點選的儲存格：有權限開啟目標頁才回傳 ['t'=>文字,'h'=>網址]，沒權限就回傳純文字（連結根本不輸出）。
     * 權限比照左側選單（asdoc_page_lib 的 eg_asdoc_page_can_open）；全站管理員一律可開。
     * bom＝BOM總表頁、order＝訂單追蹤頁（「未交訂單」或「訂單進度追蹤」任一有權限即可）、part＝圖面查閱（本身開放，頁內各分頁自有權限）。
     */
    function hd_can(string $k, $db = null, int $uid = 0, bool $isAdmin = false): bool {
        static $c = []; static $D = null, $U = 0, $A = false;
        if ($db) { $D = $db; $U = $uid; $A = $isAdmin; $c = []; }
        if (isset($c[$k])) return $c[$k];
        if ($k === 'part') return $c[$k] = ($U > 0);
        if ($A) return $c[$k] = true;
        if (!$D) return false;
        $urls = $k === 'bom' ? ['/EGsystem/views/pm/OreadyReply_ForPm_BaseOfTime.php']
              : ($k === 'order' ? ['/EGsystem/src/store/_cleanNewOrder_Track.php', '/EGsystem/src/store/_cleanOrder_Track_ate_only.php'] : []);
        foreach ($urls as $u) if (hd_menu_ok($D, $U, $u)) return $c[$k] = true;
        return $c[$k] = false;
    }
    function hd_lnk_bom($bom) {
        $bom = (string)$bom;
        return ($bom !== '' && hd_can('bom')) ? ['t' => $bom, 'h' => 'views/pm/OreadyReply_ForPm_BaseOfTime.php?bom_only=' . rawurlencode($bom)] : $bom;
    }
    function hd_lnk_order($oo, $client = '') {
        $oo = (string)$oo;
        return ($oo !== '' && hd_can('order')) ? ['t' => $oo, 'h' => 'views/Sales/NewOrder_Track.php?kw=' . rawurlencode($oo) . ($client !== '' ? '&client=' . rawurlencode((string)$client) : '')] : $oo;
    }
    function hd_lnk_part(string $text, $pk = 0, $bom = '') {
        if ($text === '' || !hd_can('part')) return $text;
        if ((int)$pk > 0) return ['t' => $text, 'h' => 'views/pm/bom_viewer.php?pk=' . (int)$pk];
        if ((string)$bom !== '') return ['t' => $text, 'h' => 'views/pm/bom_viewer.php?bom=' . rawurlencode((string)$bom)];
        return $text;
    }

    function hd_trim(?string $s, int $n = 24): string {
        $s = trim(preg_replace('/\s+/u', ' ', (string)$s));
        return mb_strlen($s) > $n ? mb_substr($s, 0, $n) . '…' : $s;
    }

    /* ───────────── 各卡片 ───────────── */

    /**
     * 公告／通知／聯絡單：發給我的（全體／我的部門／本人／我發的）人工發出的單據，近 30 天、未過發布期限。
     * 三種各自成一區，沒有內容的區不輸出；三種都沒有時 empty=true（前端整張卡片不顯示）。未閱置頂。
     */
    function hd_widget_notice(PDO $db, int $uid, array $ctx): array {
        $depts = $ctx['depts'] ?: [-1];
        $dIn = implode(',', array_map('intval', $depts));
        $sr = $db->prepare("SELECT user_status, user_status2, user_status3 FROM `user` WHERE id = ?"); $sr->execute([$uid]);
        $stIds = [-1]; foreach (($sr->fetch(PDO::FETCH_NUM) ?: []) as $v) if ($v !== null && $v !== '') $stIds[] = (int)$v;
        $sIn = implode(',', array_unique($stIds));
        $sql = "SELECT le.id, le.title, le.content, le.eventdate, le.kind, le.created_by, u.user_cname AS creator,
                       (SELECT COUNT(*) FROM live_event_for_user f WHERE f.live_event_id = le.id AND f.user_id = :u1 AND f.oready_read = 1) AS rd,
                       (SELECT COUNT(*) FROM live_event_response r WHERE r.live_event_id = le.id AND r.user_id = :u2 AND r.read_at IS NOT NULL) AS rd2
                FROM live_event le LEFT JOIN `user` u ON u.id = le.created_by
                WHERE le.ref_type IS NULL AND (le.source IS NULL OR le.source <> '訂單變更') AND le.created_by IS NOT NULL
                  AND le.kind IN ('announce','notice','contact')
                  AND le.eventdate >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
                  AND (le.post_until IS NULL OR le.post_until >= CURDATE())
                  AND (le.enddate IS NULL OR le.enddate >= CURDATE())
                  AND (le.created_by = :u3 OR EXISTS (
                        SELECT 1 FROM live_event_target t WHERE t.live_event_id = le.id AND (
                            t.target_type = 'all'
                            OR (t.target_type = 'dept' AND t.target_id IN ($dIn))
                            OR (t.target_type = 'status' AND t.target_id IN ($sIn))
                            OR (t.target_type = 'user' AND t.target_id = :u4))))
                ORDER BY le.eventdate DESC, le.id DESC LIMIT 60";
        $st = $db->prepare($sql);
        $st->execute([':u1' => $uid, ':u2' => $uid, ':u3' => $uid, ':u4' => $uid]);
        $lab = ['announce' => '公告', 'notice' => '通知', 'contact' => '聯絡單'];
        $groups = []; $unread = 0;
        $rowsAll = $st->fetchAll(PDO::FETCH_ASSOC);
        $viMap = [];
        try {
            require_once __DIR__ . '/nationality_lib.php';
            if ($rowsAll && eg_ui_lang($db, $uid) === 'vi') {
                $ids = implode(',', array_map(fn($x) => (int)$x['id'], $rowsAll));
                foreach ($db->query("SELECT live_event_id, title, content FROM live_event_i18n WHERE lang = 'vi' AND title <> '' AND live_event_id IN ($ids)")->fetchAll(PDO::FETCH_ASSOC) as $t) $viMap[(int)$t['live_event_id']] = $t;
            }
        } catch (Throwable $e) {}
        foreach ($rowsAll as $r) {
            $isRead = ((int)$r['rd'] > 0 || (int)$r['rd2'] > 0);
            $mine = ((int)$r['created_by'] === $uid);
            if (!$isRead && !$mine) $unread++;
            $groups[$r['kind']][] = ['id' => (int)$r['id'], 'title' => (string)$r['title'], 'date' => hd_d($r['eventdate']),
                        'creator' => (string)$r['creator'], 'unread' => (!$isRead && !$mine),
                        'snippet' => hd_trim(strip_tags((string)$r['content']), 60),
                        'title_vi' => isset($viMap[(int)$r['id']]) ? (string)$viMap[(int)$r['id']]['title'] : '',
                        'snippet_vi' => isset($viMap[(int)$r['id']]) ? hd_trim(strip_tags((string)$viMap[(int)$r['id']]['content']), 60) : ''];
        }
        $out = [];
        foreach ($lab as $k => $name) {
            if (empty($groups[$k])) continue;
            $items = $groups[$k];
            usort($items, fn($a, $b) => ($b['unread'] <=> $a['unread']));
            $out[] = ['kind' => $name, 'items' => array_slice($items, 0, 6)];
        }
        return ['empty' => !$out, 'kpis' => $out ? [hd_kpi('未閱', $unread, $unread ? 'warn' : 'ok')] : [], 'groups' => $out];
    }

    /**
     * 各部門請假與行事曆事件：從「本週（週日起）」開始往後共 4 週（本週＋往後三週）的每一天。
     *  - 請假：已核准的假（兼任者在每個所屬部門都算一次，前端可依部門篩選）
     *  - 行事曆事件：這位使用者「看得到」的事件（判定與行事曆頁 events.php 同一套：特殊職位／state=90 看全部，
     *    其餘＝廣播給全體或收件快取裡有我）；休假類別(1)已由請假資料呈現，不重複列
     * 起始日由 $ctx['start']（YYYY-MM-DD）指定，一律對齊到該週週日，預設本週。
     */
    function hd_widget_leave_status(PDO $db, int $uid, array $ctx): array {
        $ts = (isset($ctx['start']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $ctx['start']) && strtotime($ctx['start'])) ? strtotime($ctx['start']) : time();
        $ts = strtotime('-' . (int)date('w', $ts) . ' days', strtotime(date('Y-m-d', $ts)));
        $first = date('Y-m-d', $ts);
        $last = date('Y-m-d', strtotime('+27 days', $ts));
        $today = date('Y-m-d');

        $st = $db->prepare("SELECT lr.employee_id, u.user_cname, lt.leave_name, lr.start_datetime, lr.end_datetime
            FROM leave_request lr
            JOIN `user` u ON u.id = lr.employee_id
            JOIN leave_type lt ON lt.id = lr.leave_type_id
            WHERE lr.status = 'approved' AND DATE(lr.start_datetime) <= ? AND DATE(lr.end_datetime) >= ?
              AND (u.state IS NULL OR u.state NOT IN (0,90,99))
            ORDER BY lr.start_datetime");
        $st->execute([$last, $first]);
        $deptOf = [];
        foreach ($db->query("SELECT m.user_id, m.department_id FROM user_department_position_map m")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $deptOf[(int)$r['user_id']][] = (int)$r['department_id'];
        }
        $days = []; $todayPeople = []; $weekPeople = []; $leaves = []; $evs = [];
        $leaveRows = $st->fetchAll(PDO::FETCH_ASSOC);
        // 連續請假只畫在這個人的上班日（依排班；沒排班依公司行事曆），週六日、國定假日不畫（見 person_workday_lib.php）
        $pwdCal = []; $pwdRoster = [];
        try {
            require_once __DIR__ . '/person_workday_lib.php';
            $pwdCal = eg_pwd_cal_sets($db, $first, $last);
            $pwdRoster = eg_pwd_rosters($db, array_column($leaveRows, 'employee_id'), $first, $last);
        } catch (Throwable $e) { error_log('hd leave pwd: ' . $e->getMessage()); $pwdCal = []; }
        foreach ($leaveRows as $l) {
            $s = substr($l['start_datetime'], 0, 10); $e = substr($l['end_datetime'], 0, 10);
            $partial = ($s === $e) && (substr($l['start_datetime'], 11, 5) !== '00:00' || substr($l['end_datetime'], 11, 5) !== '23:59')
                       && !(substr($l['start_datetime'], 11, 5) === '00:00' && substr($l['end_datetime'], 11, 5) === '00:00');
            $h = $partial ? substr($l['start_datetime'], 11, 5) . '-' . substr($l['end_datetime'], 11, 5) : '';
            $off = [];
            if ($pwdCal && $s !== $e) {
                try { $off = eg_pwd_off_days($pwdCal, $pwdRoster, [(int)$l['employee_id']], max($s, $first), min($e, $last)); } catch (Throwable $x) { $off = []; }
            }
            $offSet = array_flip($off);
            $lv = ['n' => $l['user_cname'], 't' => $l['leave_name'], 'h' => $h, 's' => $s, 'e' => $e, 'd' => $deptOf[(int)$l['employee_id']] ?? [0]];
            if ($off) $lv['x'] = $off;                       // 這段假裡不上班的日子（前端據此把長條切開）
            $leaves[] = $lv;
            for ($t = strtotime(max($s, $first)); $t <= strtotime(min($e, $last)); $t += 86400) {
                $d = date('Y-m-d', $t);
                if (isset($offSet[$d])) continue;            // 不上班的日子不算請假
                $days[$d][] = ['n' => $l['user_cname'], 't' => $l['leave_name'], 'h' => $h, 'd' => $deptOf[(int)$l['employee_id']] ?? [0]];
                if ($d === $today) $todayPeople[(int)$l['employee_id']] = 1;
                if ($d >= $first && $d <= date('Y-m-d', strtotime('+6 days', $ts))) $weekPeople[(int)$l['employee_id']] = 1;
            }
        }

        // 行事曆事件（可見範圍同 events.php）
        require_once __DIR__ . '/person_workday_lib.php';
        $special = false;
        $q = $db->prepare("SELECT 1 FROM user_department_position_map WHERE user_id = ? AND position_id = 99 LIMIT 1");
        $q->execute([$uid]);
        if ($q->fetchColumn()) $special = true;
        // 注意：行事曆頁 events.php 對 state=90 的共用帳號（報工公用等）是「看全部事件」；首頁刻意不沿用——
        // 使用者要求「沒參加的會議不該看到」，共用帳號改為只看「自己與所屬成員」被指定的事件。
        $viewUids = [$uid];
        try { require_once __DIR__ . '/shared_account_lib.php'; $viewUids = eg_shared_view_uids($db, $uid) ?: [$uid]; } catch (Throwable $e) {}
        $vIn = implode(',', array_map('intval', $viewUids));
        $sql = "SELECT e.id, e.title, e.start, e.end, e.allday, e.remark, e.recurrence_type, e.recurrence_count, ec.category_name, ec.color
                FROM evenement e LEFT JOIN event_category ec ON ec.id = e.category_id "
             . ($special ? "WHERE 1=1" : "LEFT JOIN evenement_recipient_cache erc ON erc.event_id = e.id AND erc.user_id IN ($vIn)
                                          LEFT JOIN evenement_target et ON et.event_id = e.id AND et.target_type = 'all'
                                          WHERE (erc.user_id IS NOT NULL OR et.event_id IS NOT NULL)")
             . " AND IFNULL(e.category_id, 0) <> 1 AND IFNULL(ec.day_type, '') NOT IN ('s','m') AND ((DATE(e.start) <= :b AND DATE(IFNULL(e.end, e.start)) >= :a)
                   OR (e.recurrence_type IS NOT NULL AND IFNULL(e.recurrence_count, 0) > 0 AND DATE(e.start) <= :b2)) GROUP BY e.id ORDER BY e.start";
        $q = $db->prepare($sql);
        $bind = [':a' => $first, ':b' => $last, ':b2' => $last];
        $q->execute($bind);
        $events = []; $evCnt = 0;
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $e0) {
            // 重複事件（每週的會議等）要展開成實際落在這 4 週裡的每一次，與行事曆頁 events.php 同一套規則
            $insts = [];
            try { require_once __DIR__ . '/person_workday_lib.php'; $insts = eg_pwd_instances($e0, $first, $last); } catch (Throwable $x) { $insts = []; }
            if (!$insts) $insts = [['s' => substr($e0['start'], 0, 10), 'e' => $e0['end'] ? substr($e0['end'], 0, 10) : substr($e0['start'], 0, 10), 'sdt' => $e0['start'], 'edt' => $e0['end']]];
            foreach ($insts as $in) {
                $e = $e0; $e['start'] = $in['sdt']; $e['end'] = $in['edt'];
                $s = $in['s'];
                $en = $e['end'] ? substr($e['end'], 0, 10) : $s;
                if ((int)$e['allday'] === 1 && $e['end'] && $en > $s) $en = date('Y-m-d', strtotime('-1 day', strtotime($en)));   // 全天事件的結束日不含當天
                if ($en < $first || $s > $last) continue;
                $time = ((int)$e['allday'] === 1 || substr($e['start'], 11, 5) === '00:00') ? '' : substr($e['start'], 11, 5);
                $evCnt++;
                $evs[] = ['t' => (string)$e['title'], 'c' => (string)$e['category_name'], 'h' => $time, 'k' => (string)$e['color'], 's' => $s, 'e' => $en, 'id' => (int)$e['id'], 'r' => (string)$e['remark']];
                for ($t = strtotime(max($s, $first)); $t <= strtotime(min($en, $last)); $t += 86400) {
                    $events[date('Y-m-d', $t)][] = ['t' => (string)$e['title'], 'c' => (string)$e['category_name'], 'h' => $time, 'k' => (string)$e['color']];
                }
            }
        }
        if ($evs) {
            $ids = implode(',', array_unique(array_map(fn($x) => (int)$x['id'], $evs)));
            $actors = []; $targets = [];
            foreach ($db->query("SELECT ea.event_id, u.user_cname, d.name AS dn FROM evenement_actor ea JOIN `user` u ON u.id = ea.user_id
                                 LEFT JOIN user_department_position_map m ON m.user_id = u.id AND m.is_main = 1 LEFT JOIN department d ON d.id = m.department_id
                                 WHERE ea.event_id IN ($ids) ORDER BY d.sort_order, u.id")->fetchAll(PDO::FETCH_ASSOC) as $a) {
                $actors[(int)$a['event_id']][] = trim(($a['dn'] ? $a['dn'] . ' ' : '') . $a['user_cname']);
            }
            foreach ($db->query("SELECT et.event_id, et.target_type, u.user_cname, d.name AS dn FROM evenement_target et
                                 LEFT JOIN `user` u ON et.target_type = 'user' AND u.id = et.target_id
                                 LEFT JOIN department d ON et.target_type = 'department' AND d.id = et.target_id
                                 WHERE et.event_id IN ($ids)")->fetchAll(PDO::FETCH_ASSOC) as $t) {
                $targets[(int)$t['event_id']][] = $t['target_type'] === 'all' ? '全體' : (string)($t['dn'] ?: $t['user_cname']);
            }
            foreach ($evs as &$x) { $x['p'] = $actors[$x['id']] ?? []; $x['g'] = array_values(array_filter($targets[$x['id']] ?? [])); }
            unset($x);
        }
        // 假日(s)／補班日(m)：與行事曆頁、請假系統判定工作日同一份資料（event_category.day_type），全公司共通
        $hol = [];
        $hq = $db->prepare("SELECT e.title, e.start, e.end, e.recurrence_type, e.recurrence_count, ec.day_type, ec.color
                            FROM evenement e JOIN event_category ec ON ec.id = e.category_id
                            WHERE ec.day_type IN ('s','m')");
        $hq->execute();
        foreach ($hq->fetchAll(PDO::FETCH_ASSOC) as $x) {
            // 國定假日常只存第一年那一筆、靠「每年重複」帶到之後的年份，所以一定要展開重複規則；起迄日都算（與行事曆頁上班日計算一致）
            foreach (eg_pwd_instances($x, $first, $last) as $in) {
                for ($t = strtotime(max($in['s'], $first)); $t <= strtotime(min($in['e'], $last)); $t += 86400) {
                    $hol[date('Y-m-d', $t)][] = ['t' => (string)$x['title'], 'k' => ($x['day_type'] === 'm' ? 'm' : 's'), 'c' => (string)$x['color']];
                }
            }
        }
        $lc = $db->query("SELECT color FROM event_category WHERE id = 1")->fetchColumn();   // 行事曆「休假」類別的顏色
        $depts = $db->query("SELECT id, name FROM department ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
        // 我自己的請假天數（本月／今年度）：預設 病假／事假+特休，管理員開啟特休明細後 事假、特休分開；全年度病假、事假超過上限標色
        $my = hd_my_leave_days($db, $uid); $split = hd_leave_detail_on($db); $lim = hd_leave_limits($db);
        $n = fn($v) => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') ?: '0';
        $st = function (float $v, float $limit) use ($lim) { return $v > $limit ? 'over' : ($v >= $limit * $lim['warn'] / 100 ? 'near' : ''); };
        $cells = function (array $a, bool $year) use ($split, $n, $st, $lim) {
            $c = [['l' => '病假', 'v' => $n($a['病假']), 's' => $year ? $st($a['病假'], $lim['sick']) : '', 'tip' => $year ? '全年度上限 ' . $n($lim['sick']) . ' 天' : '']];
            if ($split) {
                $c[] = ['l' => '事假', 'v' => $n($a['事假']), 's' => $year ? $st($a['事假'], $lim['personal']) : '', 'tip' => $year ? '全年度上限 ' . $n($lim['personal']) . ' 天' : ''];
                $c[] = ['l' => '特休', 'v' => $n($a['特休']), 's' => '', 'tip' => ''];
            } else {
                $c[] = ['l' => '事假+特休', 'v' => $n($a['事假'] + $a['特休']), 's' => $year ? $st($a['事假'], $lim['personal']) : '',
                        'tip' => $year ? '標色依「事假」天數（全年度上限 ' . $n($lim['personal']) . ' 天）；事假 ' . $n($a['事假']) . ' 天、特休 ' . $n($a['特休']) . ' 天' : ''];
            }
            return $c;
        };
        $mine = ['m' => ['t' => '本月', 'c' => $cells($my['m'], false)], 'y' => ['t' => '本年', 'c' => $cells($my['y'], true)],
                 'can_set' => !empty($ctx['is_admin']), 'lim' => ['sick' => $lim['sick'], 'personal' => $lim['personal'], 'warn' => $lim['warn']]];
        return ['kpis' => [hd_kpi('今天請假', count($todayPeople) . ' 人', $todayPeople ? 'warn' : 'ok'),
                           hd_kpi('本週有請假', count($weekPeople) . ' 人'), hd_kpi('4 週內行事曆事件', $evCnt . ' 筆')], 'mine' => $mine,
                'cal' => ['start' => $first, 'end' => $last, 'days' => (object)$days, 'events' => (object)$events, 'leaves' => $leaves, 'evs' => $evs, 'hol' => (object)$hol, 'leave_color' => (string)$lc, 'depts' => $depts, 'today' => $today]];
    }

    /** 「目前在哪一關」文字：沿用快速出貨同一支（sq_bom_progress_map），例「拋光 9/12 加工中」。 */
    function hd_prog_map(PDO $db, array $boms): array {
        require_once __DIR__ . '/shipping_lib.php';
        $out = [];
        try {
            foreach (sq_bom_progress_map($db, $boms) as $bom => $p) {
                $out[$bom] = empty($p['started']) ? sq_progress_label($p) : sq_progress_label($p) . ' ' . $p['state_txt'];
            }
        } catch (Throwable $e) { error_log('hd_prog_map: ' . $e->getMessage()); }
        return $out;
    }

    function hd_pri_tag($t): string { return $t === 'E' ? '特急' : ($t === 'U' ? '急件' : ''); }

    /** 統一的 BOM 列：客戶、BOM、料號、數量、狀態（在哪一關）＋呼叫端追加欄 */
    function hd_bom_line(array $r, array $prog, $qty, array $extra = []): array {
        return array_merge([hd_trim($r['Client_Name'] ?? '', 8), hd_lnk_bom($r['bom']),
            hd_lnk_part((string)($r['d_id'] ?? ''), $r['d_setting_id'] ?? 0, $r['bom']), (int)$qty, $prog[$r['bom']] ?? ''], $extra);
    }

    function hd_bom_rows(PDO $db, string $where, string $order, int $limit = 10): array {
        $cnt = (int)$db->query("SELECT COUNT(*) FROM bom b WHERE " . hd_bom_active_sql('b') . " AND $where")->fetchColumn();
        $st = $db->query("SELECT b.bom, b.d_id, b.d_setting_id, b.Client_Name, b.sqty, b.Delivery_date, b.priority_type,
                                 DATEDIFF(CURDATE(), b.Delivery_date) AS late
                          FROM bom b WHERE " . hd_bom_active_sql('b') . " AND $where ORDER BY $order LIMIT $limit");
        return [$cnt, $st->fetchAll(PDO::FETCH_ASSOC)];
    }

    function hd_bom_cols(): array { return ['客戶', 'BOM', '料號', '數量', '狀態', '交期', '急件']; }

    function hd_bom_table(PDO $db, array $rows): array {
        $prog = hd_prog_map($db, array_column($rows, 'bom'));
        $out = [];
        foreach ($rows as $r) {
            $late = (int)$r['late'];
            $dl = hd_d($r['Delivery_date']);
            if ($r['Delivery_date']) $dl .= $late > 0 ? "（逾 {$late} 天）" : ($late === 0 ? '（今天）' : '（剩 ' . (-$late) . ' 天）');
            $out[] = hd_bom_line($r, $prog, $r['sqty'], [$dl, hd_pri_tag($r['priority_type'])]);
        }
        return $out;
    }

    function hd_widget_bom_overdue(PDO $db, int $uid, array $ctx): array {
        [$n, $rows] = hd_bom_rows($db, "b.Delivery_date IS NOT NULL AND b.Delivery_date < CURDATE()", "b.Delivery_date ASC");
        return ['kpis' => [hd_kpi('已過交期', $n, $n ? 'bad' : 'ok')],
                'cols' => hd_bom_cols(), 'rows' => hd_bom_table($db, $rows), 'more' => max(0, $n - count($rows)),
                'note' => $n ? '依交期由舊到新，最舊的最前面' : '目前沒有已過交期的 BOM'];
    }

    function hd_widget_bom_urgent(PDO $db, int $uid, array $ctx): array {
        $kf = $ctx['kf'] ?? '';
        $w = $kf === 'E' ? "b.priority_type='E'" : ($kf === 'U' ? "b.priority_type='U'" : "b.priority_type IN ('E','U')");
        [$n, $rows] = hd_bom_rows($db, $w, "FIELD(b.priority_type,'E','U'), b.Delivery_date IS NULL, b.Delivery_date ASC", 12);
        $e = (int)$db->query("SELECT COUNT(*) FROM bom b WHERE " . hd_bom_active_sql('b') . " AND b.priority_type='E'")->fetchColumn();
        $u = (int)$db->query("SELECT COUNT(*) FROM bom b WHERE " . hd_bom_active_sql('b') . " AND b.priority_type='U'")->fetchColumn();
        return ['kpis' => [hd_kpi('特急件', $e, $e ? 'bad' : 'ok', 'E'), hd_kpi('急件', $u, $u ? 'warn' : 'ok', 'U')], 'kf' => $kf,
                'cols' => hd_bom_cols(), 'rows' => hd_bom_table($db, $rows), 'more' => max(0, $n - count($rows))];
    }

    function hd_widget_bom_due_soon(PDO $db, int $uid, array $ctx): array {
        [$n, $rows] = hd_bom_rows($db, "b.Delivery_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)", "b.Delivery_date ASC");
        return ['kpis' => [hd_kpi('7 天內到期', $n, $n ? 'warn' : 'ok')],
                'cols' => hd_bom_cols(), 'rows' => hd_bom_table($db, $rows), 'more' => max(0, $n - count($rows))];
    }

    /** 可移轉到下一關：生管待移轉(P)，或 QC 已按完成但狀態還在 Q。 */
    function hd_widget_bom_transfer(PDO $db, int $uid, array $ctx): array {
        $base = hd_cur_from_sql() . " WHERE bi.is_schedule_split = 0
                   AND (bi.processing_state = 'P' OR (bi.processing_state = 'Q' AND bi.qc_completed = 1))";
        $n = (int)$db->query("SELECT COUNT(*) $base")->fetchColumn();
        $st = $db->query("SELECT b.bom, b.d_id, b.d_setting_id, b.Client_Name, bi.sqty, COALESCE(bi.qc_completed_at, bi.QC_check_date) AS t, b.priority_type
                          $base ORDER BY FIELD(b.priority_type,'E','U'), t ASC LIMIT 12");
        $list = $st->fetchAll(PDO::FETCH_ASSOC);
        $prog = hd_prog_map($db, array_column($list, 'bom'));
        $rows = [];
        foreach ($list as $r) $rows[] = hd_bom_line($r, $prog, $r['sqty'], [hd_d($r['t']), hd_pri_tag($r['priority_type'])]);
        return ['kpis' => [hd_kpi('待生管移轉', $n, $n ? 'warn' : 'ok')],
                'cols' => ['客戶', 'BOM', '料號', '數量', '狀態', '檢驗完成', '急件'], 'rows' => $rows, 'more' => max(0, $n - count($rows)),
                'note' => '檢驗已完成、等生管移轉到下一關（急件優先、等最久的在前）'];
    }

    function hd_widget_qc_status(PDO $db, int $uid, array $ctx): array {
        $base = hd_cur_from_sql() . " WHERE bi.is_schedule_split = 0 AND bi.processing_state = 'Q' AND IFNULL(bi.qc_completed,0) = 0";
        $n = (int)$db->query("SELECT COUNT(*) $base")->fetchColumn();
        $today = (int)$db->query("SELECT COUNT(*) FROM qc_check WHERE DATE(QC_check_date) = CURDATE()")->fetchColumn();
        $done7 = (int)$db->query("SELECT COUNT(*) FROM qc_check WHERE QC_check_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)")->fetchColumn();
        $kf = $ctx['kf'] ?? '';
        $kpQ = [hd_kpi('待驗', $n, $n ? 'warn' : 'ok', 'wait'), hd_kpi('今天已驗', $today, '', 'today'), hd_kpi('近 7 天已驗', $done7, '', 'd7')];
        if ($kf === 'today' || $kf === 'd7') {        // 已驗清單：最近驗的在前
            $since = $kf === 'today' ? 'CURDATE()' : 'DATE_SUB(CURDATE(), INTERVAL 7 DAY)';
            $sq = $db->query("SELECT b.bom, b.d_id, b.d_setting_id, b.Client_Name, bi.sqty, qc.QC_check_date AS t, b.priority_type
                              FROM qc_check qc JOIN bom_ing bi ON bi.bom_ing_fid = qc.bom_ing_fid_ref JOIN bom b ON b.bom = bi.bom
                              WHERE qc.QC_check_date >= $since ORDER BY qc.QC_check_date DESC LIMIT 12");
            $l2 = $sq->fetchAll(PDO::FETCH_ASSOC);
            $pg = hd_prog_map($db, array_column($l2, 'bom'));
            $rw = [];
            foreach ($l2 as $r) $rw[] = hd_bom_line($r, $pg, $r['sqty'], [hd_d($r['t']), hd_pri_tag($r['priority_type'])]);
            $tot = $kf === 'today' ? $today : $done7;
            return ['kpis' => $kpQ, 'kf' => $kf, 'cols' => ['客戶', 'BOM', '料號', '數量', '狀態', '驗畢日', '急件'], 'rows' => $rw, 'more' => max(0, $tot - count($rw))];
        }
        $st = $db->query("SELECT b.bom, b.d_id, b.d_setting_id, b.Client_Name, bi.sqty, bi.return_date, b.priority_type $base
                          ORDER BY FIELD(b.priority_type,'E','U'), bi.return_date IS NULL, bi.return_date ASC LIMIT 10");
        $list = $st->fetchAll(PDO::FETCH_ASSOC);
        $prog = hd_prog_map($db, array_column($list, 'bom'));
        $rows = [];
        foreach ($list as $r) $rows[] = hd_bom_line($r, $prog, $r['sqty'], [hd_d($r['return_date']), hd_pri_tag($r['priority_type'])]);
        return ['kpis' => $kpQ, 'kf' => $kf,
                'cols' => ['客戶', 'BOM', '料號', '數量', '狀態', '回廠日', '急件'], 'rows' => $rows, 'more' => max(0, $n - count($rows))];
    }

    /** 停留過久：目前製程卡在待驗／待移轉超過 3 天，或加工中超過 14 天（外發加工本來就比較久，門檻放寬）。 */
    function hd_widget_bom_stuck(PDO $db, int $uid, array $ctx): array {
        $ref = "CASE bi.processing_state WHEN 'Q' THEN COALESCE(bi.return_date, bi.outsource_date)
                                          WHEN 'P' THEN COALESCE(bi.qc_completed_at, bi.QC_check_date, bi.return_date)
                                          ELSE bi.outsource_date END";
        $base = hd_cur_from_sql() . " WHERE bi.is_schedule_split = 0 AND bi.processing_state IN ('ing','Q','P') AND $ref IS NOT NULL
                   AND DATEDIFF(CURDATE(), $ref) > CASE bi.processing_state WHEN 'ing' THEN 14 ELSE 3 END";
        $n = (int)$db->query("SELECT COUNT(*) $base")->fetchColumn();
        $st = $db->query("SELECT b.bom, b.d_id, b.d_setting_id, b.Client_Name, bi.sqty, DATEDIFF(CURDATE(), $ref) AS d $base ORDER BY d DESC LIMIT 12");
        $list = $st->fetchAll(PDO::FETCH_ASSOC);
        $prog = hd_prog_map($db, array_column($list, 'bom'));
        $rows = [];
        foreach ($list as $r) $rows[] = hd_bom_line($r, $prog, $r['sqty'], [(int)$r['d'] . ' 天']);
        return ['kpis' => [hd_kpi('停留過久', $n, $n ? 'bad' : 'ok')],
                'cols' => ['客戶', 'BOM', '料號', '數量', '狀態', '已停留'], 'rows' => $rows, 'more' => max(0, $n - count($rows)),
                'note' => '目前製程：待驗／待移轉超過 3 天、加工中（外發）超過 14 天；停留最久的在前'];
    }

    /** 已包裝完成、可以出貨：沿用快速出貨同一套可出量（sq_bom_avail_map），只看未結案的製令。 */
    function hd_widget_ready_ship(PDO $db, int $uid, array $ctx): array {
        require_once __DIR__ . '/shipping_lib.php';
        $boms = $db->query("SELECT bom FROM bom b WHERE " . hd_bom_active_sql('b'))->fetchAll(PDO::FETCH_COLUMN);
        $map = sq_bom_avail_map($db, $boms);
        $avail = [];
        foreach ($map as $bom => $m) if ((int)$m['avail'] > 0) $avail[$bom] = (int)$m['avail'];
        $rows = []; $n = count($avail);
        if ($avail) {
            $in = implode(',', array_map(fn($b) => $db->quote((string)$b), array_keys($avail)));
            $list = $db->query("SELECT bom, d_id, d_setting_id, Client_Name, Delivery_date, priority_type FROM bom WHERE bom IN ($in)
                                ORDER BY FIELD(priority_type,'E','U'), Delivery_date IS NULL, Delivery_date ASC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);
            $prog = hd_prog_map($db, array_column($list, 'bom'));
            foreach ($list as $r) $rows[] = hd_bom_line($r, $prog, $avail[$r['bom']], [hd_d($r['Delivery_date']), hd_pri_tag($r['priority_type'])]);
        }
        return ['kpis' => [hd_kpi('可出貨製令', $n, $n ? 'ok' : ''), hd_kpi('可出貨總件數', array_sum($avail))],
                'cols' => ['客戶', 'BOM', '料號', '可出量', '狀態', '交期', '急件'], 'rows' => $rows, 'more' => max(0, $n - count($rows)),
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
                if (count($rows) < 10 && (($ctx['kf'] ?? '') === '' || $ctx['kf'] === '__all' || $ctx['kf'] === $label)) $rows[] = [$r['abnormal_order_no'], hd_trim($r['client_name'], 8), hd_trim($r['part_no'], 16), hd_d($r['fill_date'] ?: $r['occurrence_date']), $label];
            }
        }
        $kp = [hd_kpi('未結案', $n, $n ? 'warn' : 'ok', '__all')];
        arsort($by);
        foreach (array_slice($by, 0, 3, true) as $l => $c) $kp[] = hd_kpi($l, $c, '', $l);
        $kf = $ctx['kf'] ?? '';
        $shown = ($kf === '' || $kf === '__all') ? $n : ($by[$kf] ?? 0);
        return ['kpis' => $kp, 'kf' => $kf, 'cols' => ['單號', '客戶', '料號', '日期', '狀態'], 'rows' => $rows, 'more' => max(0, $shown - count($rows))];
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
            $kfm = $ctx['kf'] ?? '';
            if ($kfm === 'act' && !(int)$r['cnt']) continue;
            if ($kfm === 'idle' && (int)$r['cnt']) continue;
            $rows[] = [$r['nm'], (int)$r['cnt'] ? ((int)$r['cnt'] . ' 筆') : '今天尚未報工', (int)$r['qty'], hd_d($r['last_d'])];
        }
        return ['kpis' => [hd_kpi('今天有報工的機台', $act, $act ? 'ok' : 'warn', 'act'), hd_kpi('今天尚未報工', $idle, $idle ? 'warn' : 'ok', 'idle')], 'kf' => $ctx['kf'] ?? '',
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
        // 只看「登入者本人是設計者」的訂單（order_track.ate），別人的不列
        // 判定與訂單追蹤（NewOrder_Track.php）卡片一致：只算未結案（Order_status IS NULL，已結案9／暫停6都不算）、
        // 「處理中」＝尚未轉生管，或被標成需補件而待設計補發圖者（qrt_pin_sql）；批圖溝通中／設計待處理一律須尚未轉生管
        require_once __DIR__ . '/qab_remake_track_lib.php';
        // 另外追蹤頁一律排除拆批子單（parent_order_id 有值者，母單才是清單上的那一筆）
        $scope = "(ot.parent_order_id IS NULL OR ot.parent_order_id = 0) AND (ot.pmGet IS NULL OR " . qrt_pin_sql('ot') . ") AND ot.Order_status IS NULL AND ot.ate = " . (int)$uid;
        $base = "FROM order_track ot WHERE $scope";
        $np = "ot.pmGet IS NULL";
        $cnt = fn(string $extra) => (int)$db->query("SELECT COUNT(*) $base $extra")->fetchColumn();
        $nAll = $cnt(''); $nOpen = $cnt("AND $np AND $open"); $nPend = $cnt("AND $np AND $pend");
        $nUrg = $cnt("AND ot.is_urgent = 1 AND $np");
        $kf = $ctx['kf'] ?? '';
        $where = $kf === 'open' ? "AND $np AND $open" : ($kf === 'pend' ? "AND $np AND $pend" : ($kf === 'urg' ? "AND ot.is_urgent = 1 AND $np" : ($kf === 'all' ? '' : "AND $np AND ($pend OR $open)")));
        $total = $kf === 'open' ? $nOpen : ($kf === 'pend' ? $nPend : ($kf === 'urg' ? $nUrg : ($kf === 'all' ? $nAll : $cnt("AND $np AND ($pend OR $open)"))));
        $st = $db->query("SELECT ot.Order_oo, ot.d_id, ot.d_id_ID, ot.Client_name, ot.Specification, ot.Qty, ot.Delivery_date, ot.is_urgent, u.user_cname,
                     ($np AND $pend) AS pend, ($np AND $open) AS opn
                FROM order_track ot LEFT JOIN `user` u ON u.id = ot.ate
                WHERE $scope $where
                ORDER BY ot.is_urgent DESC, ot.Delivery_date IS NULL, ot.Delivery_date ASC LIMIT 12");
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $flag = ((int)$r['pend'] ? '設計待處理' : '') . ((int)$r['opn'] ? ((int)$r['pend'] ? '・' : '') . '批圖溝通中' : '');
            $rows[] = [hd_trim($r['Client_name'], 8), hd_lnk_order($r['Order_oo'], (string)$r['Client_name']), hd_lnk_part(hd_trim($r['d_id'] ?: $r['Specification'], 20), $r['d_id_ID']), (int)$r['Qty'], hd_d($r['Delivery_date']), ((int)$r['is_urgent'] ? '急件・' : '') . $flag];
        }
        return ['kpis' => [hd_kpi('我的處理中（未轉生管）', $nAll, '', 'all'), hd_kpi('批圖溝通中', $nOpen, 'warn', 'open'), hd_kpi('設計待處理', $nPend, 'bad', 'pend'), hd_kpi('急件', $nUrg, $nUrg ? 'bad' : '', 'urg')],
                'kf' => $kf, 'cols' => ['客戶', '訂單', '料號', '數量', '交期', '狀態'], 'rows' => $rows, 'more' => max(0, $total - count($rows)),
                'note' => '只列你自己是設計者的訂單；預設為「批圖溝通中」或「設計待處理」，急件優先、交期近的在前'];
    }

    function hd_widget_new_orders(PDO $db, int $uid, array $ctx): array {
        $ok = "(Order_status IS NULL OR Order_status <> 6)";
        $w7 = (int)$db->query("SELECT COUNT(*) FROM order_track WHERE $ok AND Order_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)")->fetchColumn();
        $mo = (int)$db->query("SELECT COUNT(*) FROM order_track WHERE $ok AND Order_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01')")->fetchColumn();
        $np = (int)$db->query("SELECT COUNT(*) FROM order_track WHERE $ok AND pmGet IS NULL AND Order_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)")->fetchColumn();
        $kf = $ctx['kf'] ?? '';
        $wh = $kf === 'mo' ? "Order_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01')"
            : ($kf === 'np' ? "pmGet IS NULL AND Order_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)" : "Order_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)");
        $st = $db->query("SELECT Order_oo, d_id, d_id_ID, Client_name, Specification, Qty, Delivery_date, Order_date, is_urgent FROM order_track
                          WHERE $ok AND $wh ORDER BY Order_date DESC, Order_id DESC LIMIT 10");
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [hd_trim($r['Client_name'], 8), hd_lnk_order($r['Order_oo'], (string)$r['Client_name']), hd_lnk_part(hd_trim($r['d_id'] ?: $r['Specification'], 20), $r['d_id_ID']), (int)$r['Qty'], hd_d($r['Order_date']), hd_d($r['Delivery_date']), (int)$r['is_urgent'] ? '急件' : ''];
        }
        $tot = $kf === 'mo' ? $mo : ($kf === 'np' ? $np : $w7);
        return ['kpis' => [hd_kpi('近 7 天新單', $w7, '', 'w7'), hd_kpi('本月新單', $mo, '', 'mo'), hd_kpi('近 30 天尚未轉生管', $np, $np ? 'warn' : 'ok', 'np')], 'kf' => $kf,
                'cols' => ['客戶', '訂單', '料號', '數量', '下單日', '交期', '急件'], 'rows' => $rows, 'more' => max(0, $tot - count($rows))];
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
        $st = $db->query("SELECT inq_no, inq_date, customer_text, part_no_text, tool_type, qty, DATEDIFF(CURDATE(), inq_date) AS d FROM tool_inq WHERE IFNULL(is_closed,0) = 0" . (($ctx['kf'] ?? '') === 'old' ? " AND inq_date < DATE_SUB(CURDATE(), INTERVAL 14 DAY)" : '') . " ORDER BY inq_date ASC LIMIT 10");
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [$r['inq_no'], hd_d($r['inq_date']), hd_trim($r['customer_text'], 8), hd_trim($r['part_no_text'], 16), (string)$r['tool_type'], (int)$r['qty'], (int)$r['d'] . ' 天'];
        }
        $old = (int)$db->query("SELECT COUNT(*) FROM tool_inq WHERE IFNULL(is_closed,0) = 0 AND inq_date < DATE_SUB(CURDATE(), INTERVAL 14 DAY)")->fetchColumn();
        $kfi = $ctx['kf'] ?? '';
        return ['kpis' => [hd_kpi('詢價中（未結案）', $n, $n ? 'warn' : 'ok', 'all'), hd_kpi('超過 14 天未結案', $old, $old ? 'bad' : 'ok', 'old')], 'kf' => $kfi,
                'cols' => ['詢價單', '日期', '客戶', '料號', '刀具', '數量', '已過'], 'rows' => $rows, 'more' => max(0, ($kfi === 'old' ? $old : $n) - count($rows))];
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
        $kp[0]['key'] = '__all';
        foreach (array_slice($by, 0, 3, true) as $s => $c) $kp[] = hd_kpi($lab[$s] ?? $s, $c, '', $s);
        $kfp = $ctx['kf'] ?? '';
        $wf = ($kfp !== '' && $kfp !== '__all' && isset($by[$kfp])) ? " AND status = " . $db->quote($kfp) : '';
        $st = $db->query("SELECT req_no, title, status, need_date, requester_name, is_urgent FROM purchase_request WHERE $w$wf
                          ORDER BY is_urgent DESC, need_date IS NULL, need_date ASC LIMIT 10");
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [$r['req_no'], hd_trim($r['title'], 16), $lab[$r['status']] ?? $r['status'], hd_d($r['need_date']), (string)$r['requester_name'], (int)$r['is_urgent'] ? '急' : ''];
        }
        return ['kpis' => $kp, 'kf' => $kfp, 'cols' => ['請購單', '品名', '狀態', '需求日', '申請人', '急'], 'rows' => $rows, 'more' => max(0, ($wf ? ($by[$kfp] ?? 0) : $n) - count($rows)),
                'note' => $all ? '' : '只列你自己申請且尚未到貨的請購'];
    }

    /** 員工特休：每個「我所屬的部門」各一張表（同時有三個部門職位就三張）。天數沿用員工管理同一套規則。 */
    function hd_widget_annual_leave(PDO $db, int $uid, array $ctx): array {
        require_once __DIR__ . '/annual_leave_lib.php';
        require_once __DIR__ . '/leave_lib.php';
        $y = (int)date('Y');
        $detail = hd_leave_detail_on($db);     // 已休／送審中／剩餘 預設隱藏，管理員可開啟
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
                $row = [(string)$r['pos'], $r['user_cname'], hd_d($s['hire']), $s['entitlement'] + 0];
                if ($detail) { $row[] = $s['used'] + 0; $row[] = $s['pending'] + 0; $row[] = $s['remaining'] + 0; }
                $rows[] = $row;
            }
            $out[] = ['dept' => $dname, 'cols' => $detail ? ['職稱', '姓名', '入職日', "{$y} 特休", '已休', '送審中', '剩餘'] : ['職稱', '姓名', '入職日', "{$y} 特休"], 'rows' => $rows];
        }
        return ['kpis' => [hd_kpi('我的部門數', count($out))], 'tables' => $out, 'detail_on' => $detail, 'can_set' => !empty($ctx['is_admin']), 'note' => $out ? '依「請假系統」同一套特休規則計算；實際天數以管理課公告為主' : '尚未設定所屬部門'];
    }
}
