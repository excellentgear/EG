<?php
/**
 * project_quota_tick.php — 「每半年各稽核製程至少一個專案」的提醒（順路觸發，免工作排程器）
 * 一小時最多檢查一次。2027 年起算；開始提醒日、重複間隔、收件人（可多位）都在模組設定由管理員設定，補齊即停。
 * 站內通知（live_event）＋ Web Push ＋ Telegram。
 */
if (!function_exists('eg_project_quota_tick')) {
    function eg_project_quota_tick(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            $stamp = sys_get_temp_dir() . '/eg_project_quota_last_check';
            $last = @filemtime($stamp);
            if ($last && (time() - $last) < 3600) return;
            $php = eg_env('path.php');
            $script = realpath(__DIR__ . '/project_quota_run.php');
            if (!is_file($php) || !$script) return;
            @touch($stamp);
            $h = @popen('start /B "" "' . $php . '" "' . $script . '" >NUL 2>&1', 'r');
            if ($h) @pclose($h);
        } catch (Throwable $e) { error_log('[project_quota] tick ' . $e->getMessage()); }
    }
}

if (!function_exists('prj_quota_notify')) {
    /** 回傳本次發出的製程名稱；$dryRun=true 只回傳「會發哪些」不寫入 */
    function prj_quota_notify(PDO $db, bool $dryRun = false): array
    {
        require_once __DIR__ . '/project_lib.php';
        prj_ensure_schema($db);
        $cfg = prj_quota_config($db);
        if (!$cfg['enabled']) return [];
        $today = prj_db_now($db)['date'];
        $q = prj_quota_status($db, $today);
        if (!$q['active'] || $today < $q['remind_on']) return [];
        $uids = prj_quota_recipients($db);
        if (!$uids) return [];

        $due = [];
        $st = $db->prepare("SELECT MAX(sent_date) FROM project_quota_notify_log WHERE period=? AND proc_name=?");
        foreach ($q['rows'] as $r) {
            if ($r['count'] > 0) continue;
            $st->execute([$q['period'], $r['name']]);
            $lastSent = (string)$st->fetchColumn();
            if ($lastSent !== '' && $lastSent > date('Y-m-d', strtotime($today . ' -' . $cfg['repeat_days'] . ' days'))) continue;
            $due[] = $r['name'];
        }
        if (!$due || $dryRun) return $due;

        /* 先搶佔再發：同一天同製程只會有一個請求寫得進去 */
        $ins = $db->prepare("INSERT IGNORE INTO project_quota_notify_log (period, proc_name, sent_date) VALUES (?,?,?)");
        $claimed = [];
        foreach ($due as $nm) { $ins->execute([$q['period'], $nm, $today]); if ($ins->rowCount()) $claimed[] = $nm; }
        if (!$claimed) return [];

        $title = '專案提醒：' . $q['label'] . '尚缺「' . implode('、', $claimed) . '」專案';
        $body  = '每半年每一種稽核製程至少要有一個專案。' . "\n"
               . '期間：' . str_replace('-', '.', $q['from']) . ' ~ ' . str_replace('-', '.', $q['to']) . '（以專案起日＝接單日歸屬）' . "\n"
               . '尚缺：' . implode('、', $claimed) . "\n"
               . '已核准或已結案的專案才算數。請到「專案管理」用「訂單轉專案」建立。';

        $db->prepare("UPDATE live_event SET enddate=DATE_SUB(CURDATE(), INTERVAL 1 DAY)
                       WHERE ref_type='PROJECT_QUOTA' AND (enddate IS NULL OR enddate>=CURDATE())")->execute();
        $db->prepare("INSERT INTO live_event (eventdate, enddate, title, content, status, created_by, source, show_status_to_others, ref_type, ref_id)
                      VALUES (CURDATE(), NULL, ?, ?, 0, 0, '專案管理', 1, 'PROJECT_QUOTA', 0)")->execute([$title, $body]);
        $eid = (int)$db->lastInsertId();
        $t = $db->prepare("INSERT INTO live_event_target (live_event_id, target_type, target_id, mode) VALUES (?, 'user', ?, 'read')");
        foreach ($uids as $u) $t->execute([$eid, $u]);

        try {
            require_once __DIR__ . '/../push/push_send.php';
            eg_push_send_to_users($db, eg_push_event_recipients($db, $eid),
                ['title' => $title, 'body' => mb_substr($body, 0, 480), 'url' => '/EGsystem/views/GM/project_mgmt.php']);
        } catch (Throwable $e) { error_log('[project_quota] push ' . $e->getMessage()); }
        try {
            require_once __DIR__ . '/../../telegram/send_message.php';
            if (function_exists('tg_is_configured') && tg_is_configured()) {
                $in = implode(',', array_map('intval', $uids));
                foreach ($db->query("SELECT chat_id FROM telegram_users WHERE is_active=1 AND user_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN) as $c) {
                    tg_send_text($c, $title . "\n" . $body, $db);
                }
            }
        } catch (Throwable $e) { error_log('[project_quota] telegram ' . $e->getMessage()); }
        return $claimed;
    }
}
