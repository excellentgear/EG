<?php
/**
 * roster_tick.php — 輪值排班提醒的「順路觸發」（做法同 asdoc_schedule_tick.php，免工作排程器）
 * 有人登入網站、任一頁面請求時呼叫 eg_roster_tick()：距上次檢查超過 600 秒才背景啟動 roster_run.php，
 * 不再只有開啟 roster.php 才偵測。提醒本身一天只發一次（roster_notify_log 防重）。
 */
if (!function_exists('eg_roster_tick')) {
    function eg_roster_tick(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;

        try {
            $stateFile = __DIR__ . '/roster_last_check.txt';
            $last = @filemtime($stateFile);
            if ($last && (time() - $last) < 600) return;

            $php = 'C:\MAMP\bin\php\php8.3.1\php.exe';
            $script = realpath(__DIR__ . '/roster_run.php');
            if (!is_file($php) || !$script) return;

            @touch($stateFile);
            clearstatcache(true, $stateFile);

            $h = @popen('start /B "" "' . $php . '" "' . $script . '" >NUL 2>&1', 'r');
            if ($h) @pclose($h);
        } catch (\Throwable $e) {
            error_log('[roster] tick failed: ' . $e->getMessage());
        }
    }
}
