<?php
/** project_quota_run.php — 由 project_quota_tick.php 背景啟動：半年專案案數提醒 */
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/DBConnection.php';
require_once __DIR__ . '/project_quota_tick.php';
try {
    prj_quota_notify((new DBConnection())->getPDO());
} catch (Throwable $e) {
    error_log('[project_quota] ' . $e->getMessage());
}
