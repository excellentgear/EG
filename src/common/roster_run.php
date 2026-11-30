<?php
/**
 * roster_run.php — 輪值排班提醒檢查腳本（CLI 專用，由 roster_tick.php 背景啟動）
 * 手動測試：& C:\MAMP\bin\php\php8.3.1\php.exe C:\MAMP\htdocs\EGsystem\src\common\roster_run.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('cli only');
}

require_once __DIR__ . '/DBConnection.php';
require_once __DIR__ . '/roster_lib.php';

try {
    $conn = new DBConnection();
    $db = $conn->getPDO();
    try { roster_sync_member_status($db); } catch (\Throwable $e) {}
    $r = roster_daily_reminders($db);
    echo 'roster reminders: duty=' . ($r['duty'] ?? 0) . ' leave=' . ($r['leave'] ?? 0) . "\n";
} catch (\Throwable $e) {
    error_log('[roster] run failed: ' . $e->getMessage());
    echo 'failed: ' . $e->getMessage() . "\n";
}
