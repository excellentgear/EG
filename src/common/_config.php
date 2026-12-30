<?php
// === session 設定（放最前面，且避免重複啟動） ===

// 如果 session 尚未啟動，才進行設定與啟動
if (session_status() === PHP_SESSION_NONE) {

    // 伺服器端 session 保存時間（瀏覽器開著就保持登入）
    $lifetime = 12 * 60 * 60; // 12 小時，可自行調整

    // 伺服器端：session 過期時間
    ini_set('session.gc_maxlifetime', $lifetime);

    // 瀏覽器端 cookie：關閉瀏覽器即失效
    ini_set('session.cookie_lifetime', 0);

    // 重設 cookie 參數
    session_set_cookie_params([
        'lifetime' => 0,    // 0 = 關閉瀏覽器自動登出
        'httponly' => true,
        'secure' => false,  // 若你用 https 要改 true
        'samesite' => 'Lax'
    ]);

    session_start();
}

// === session 被垃圾回收誤刪的防護（2026-08-21）===
// 症狀：使用者表單填到一半按儲存，跳「連線憑證失效，請重新整理頁面後再試 (CSRF)」。
// 根因不是 CSRF 寫錯，是 session 檔已經被 PHP 的 GC 刪掉＝人其實已經被登出：
//   ① Apache 的 php.ini 是 session.gc_maxlifetime=1440（24 分）。本檔雖然 ini_set 成 12 小時，
//      但站上有二十幾支 API（Part_Attachment_API、Quotation_API、Roles_API…）是自己
//      session_start() 而沒有載入本檔的，那些請求跑的就是 24 分鐘。
//   ② PHP files handler 預設 lazy_write：session 內容沒變就不重寫檔案，檔案 mtime 會停在
//      「最後一次資料有變」的時間。所以一直在翻頁的人，session 檔的 mtime 也可能是 30 分鐘前。
// ①＋② 一起發生時，GC（1/1000 機率）會把「還在使用中」的 session 檔一併刪除。
// 解法：每次請求把 session 檔的 mtime 推到現在（只動時間、不重寫內容，620KB 的大 session 也不會有寫入成本）。
if (session_status() === PHP_SESSION_ACTIVE) {
    $__sp = (string)session_save_path();
    // save_path 可能是 "N;/path" 或 "N;MODE;/path" 的分層格式，取最後一段才是真正的目錄
    if ($__sp !== '' && ($__pos = strrpos($__sp, ';')) !== false) $__sp = substr($__sp, $__pos + 1);
    if ($__sp !== '') {
        $__sf = rtrim($__sp, "\/") . DIRECTORY_SEPARATOR . 'sess_' . session_id();
        if (is_file($__sf)) @touch($__sf);
    }
    unset($__sp, $__sf, $__pos);
}



// === MySQL 設定 ===
require_once __DIR__ . '/eg_env.php';
$db = new PDO("mysql:host=" . eg_env('db.host') . ";dbname=" . eg_env('db.name') . ";port=" . eg_env('db.port'), eg_env('db.user'), eg_env('db.pass'));
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
// utf8mb4：utf8(mb3) 的超集。utf8mb3 塞不下 4-byte 字元（📋🔔 等 emoji），
// 寫入會變 '?'、讀取正確資料也會顯示成 '?'（與 DBConnection.php 一致）
$db->exec("set names utf8mb4");

// === MySQL SQL MODE 設定 ===
try {
    $db->exec("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
} catch (PDOException $e) {
    die("設定 SQL 模式失敗: " . $e->getMessage());
}

// === Telegram 順路輪詢（2026-07-07 恢復啟用；原 2026-07-06 暫停測試）===
// 頁面請求時若距上次收訊超過 60 秒，背景啟動輪詢腳本收取 Telegram 按鈕/文字回覆
// （免工作排程器；背景啟動立即返回，不阻塞頁面；失敗不影響頁面）
try {
    require_once __DIR__ . '/telegram_tick.php';
    eg_telegram_tick();
} catch (Throwable $e) {
    error_log('[telegram] tick hook failed: ' . $e->getMessage());
}

// === 個人工作紀錄提醒 順路觸發（2026-07-16 新增；做法同上，免工作排程器）===
// 距上次檢查超過 120 秒才背景啟動提醒腳本，掃描到期的期限/進度提醒並推播（Web Push + Telegram）
try {
    require_once __DIR__ . '/personal_task_tick.php';
    eg_personal_task_tick();
} catch (Throwable $e) {
    error_log('[ptask] tick hook failed: ' . $e->getMessage());
}

// === 溝通管制表到期提醒 順路觸發（2026-09-17 新增；做法同上，免工作排程器）===
// 距上次檢查超過 120 秒才背景啟動，掃描「下次應溝通日」快到的管制項目並通知指定對象。
// 與個人工作紀錄不同：本模組**會寫 live_event 站內通知**，沒綁手機/Telegram 的人也收得到（使用者要求）。
try {
    require_once __DIR__ . '/comm_ctrl_tick.php';
    eg_comm_ctrl_tick();
} catch (Throwable $e) {
    error_log('[comm_ctrl] tick hook failed: ' . $e->getMessage());
}

// === 半年專案案數提醒 順路觸發（2026-12-30 新增；一小時最多檢查一次，2027 年起算）===
try {
    require_once __DIR__ . '/project_quota_tick.php';
    eg_project_quota_tick();
} catch (Throwable $e) {
    error_log('[project_quota] tick hook failed: ' . $e->getMessage());
}

// === 刀具詢價交期提醒 順路觸發（2026-11-18 新增；5 分鐘最多檢查一次，做法同溝通管制表）===
try {
    require_once __DIR__ . '/tool_inq_tick.php';
    eg_tool_inq_tick();
} catch (Throwable $e) {
    error_log('[tool_inq] tick hook failed: ' . $e->getMessage());
}

// === 工程變更申請單「送出後 5 個工作天未完成」提醒申請人（2026-10-21 新增；一小時最多檢查一次）===
try {
    require_once __DIR__ . '/eng_change_remind_tick.php';
    eg_ec_remind_tick();
    eg_ec_autosign_tick();
} catch (Throwable $e) {
    error_log('[eng_change_remind] tick hook failed: ' . $e->getMessage());
}

// === 矯正單(CAR)逾期提醒 順路觸發（2026-07-20 新增；做法同上，免工作排程器）===
// 距上次檢查超過 900 秒才背景啟動掃描，卡關超過設定工作天數的單據依狀態通知相關人員
try {
    require_once __DIR__ . '/car_remind_tick.php';
    eg_car_remind_tick();
} catch (Throwable $e) {
    error_log('[car_remind] tick hook failed: ' . $e->getMessage());
}

// === 報價單暫存/垃圾附件自動清除 順路觸發（2026-07-22 新增；做法同上，免工作排程器）===
// 距上次清除超過 3600 秒才執行，永久刪除逾期未存檔(temp)與補件被否決(trash)的附件（實體檔＋DB列）
try {
    require_once __DIR__ . '/quotation_attach_tick.php';
    eg_quotation_attach_tick($db);
} catch (Throwable $e) {
    error_log('[quot_attach] tick hook failed: ' . $e->getMessage());
}

// === 資料庫自動備份 順路觸發（2026-07-22 新增；做法同上，免工作排程器）===
// 距上次檢查超過 600 秒才背景啟動備份工人；是否真的執行備份由工人依 interval_days 判斷
try {
    require_once __DIR__ . '/db_backup_tick.php';
    eg_db_backup_tick();
} catch (Throwable $e) {
    error_log('[db_backup] tick hook failed: ' . $e->getMessage());
}

// === 預定離職日到期自動轉離職 順路觸發（2026-07-30 新增；做法同上，免工作排程器）===
// 距上次檢查超過 3600 秒才掃描；封鎖本身在判斷時就生效，這支只負責把 state/歷程/稽核補寫進資料
try {
    require_once __DIR__ . '/user_leave_tick.php';
    eg_user_leave_tick($db);
} catch (Throwable $e) {
    error_log('[user_leave] tick hook failed: ' . $e->getMessage());
}

// === 訂單金額移動平均監控 順路觸發（2026-09-22 新增；做法同上，免工作排程器）===
// 距上次檢查超過 3600 秒才背景啟動；工人自己判斷「這一期評估過了沒」，一個月只評估一次。
// 連續 N 個月移動平均低於安全水平時，通知管理員設定好的人員（站內通知＋Web Push＋Telegram）。
try {
    require_once __DIR__ . '/order_analysis_tick.php';
    eg_order_analysis_tick();
} catch (Throwable $e) {
    error_log('[order_ma] tick hook failed: ' . $e->getMessage());
}

// === 輪值排班提醒 順路觸發（有人登入網站任一頁就偵測，不必開 roster.php；10 分鐘最多檢查一次）===
try {
    require_once __DIR__ . '/roster_tick.php';
    eg_roster_tick();
} catch (Throwable $e) {
    error_log('[roster] tick hook failed: ' . $e->getMessage());
}

// === AS 文件排程提醒 順路觸發（2026-09-30 新增；做法同上，免工作排程器）===
// 距上次檢查超過 3600 秒才背景啟動；掃描本年度到期/逾期的 AS 週期文件並通知負責課室
// （站內通知＋Web Push＋Telegram）。刻意不對「系統查不到完成紀錄」的文件發提醒——
// 系統不知道≠沒做，那會變成每月吵一件可能早就做完的事，見 asdoc_schedule_notify.php。
try {
    require_once __DIR__ . '/asdoc_schedule_tick.php';
    eg_asched_tick();
} catch (Throwable $e) {
    error_log('[asched] tick hook failed: ' . $e->getMessage());
}

// === 報廢重製追蹤：逾期未開BOM提醒 順路觸發（2026-12-02；每30分鐘最多一次，單一小查詢，直接在本程序內跑）===
try {
    require_once __DIR__ . '/qab_remake_track_lib.php';
    eg_qrt_tick();
} catch (Throwable $e) {
    error_log('[qrt] tick hook failed: ' . $e->getMessage());
}

// === AS 文件部門負責人缺口提醒 順路觸發（2026-10-15 新增；做法同上，免工作排程器）===
// 負責人離職或調離該負責課室時，AS 文件就沒有人能簽核了。離職/調職是在別的頁面發生的，
// 那些頁面不會知道 AS 文件這邊還掛著這個人，所以改成定期盤點「現在的設定對不對」。
// 同一組問題 7 天內只發一次（內容變了才再發），每天吵同一件事沒人會看。
try {
    require_once __DIR__ . '/as_doc_owner_tick.php';
    eg_as_doc_owner_tick($db);
} catch (Throwable $e) {
    error_log('[as_doc_owner] tick hook failed: ' . $e->getMessage());
}

// === 移機快速備份 順路觸發（2026-07-24 新增；做法同上，免工作排程器）===
// 距上次檢查超過 3600 秒才背景啟動；是否執行由工人依 migbk_interval_days 判斷(0=未啟用)
try {
    require_once __DIR__ . '/mig_backup_tick.php';
    eg_migbk_tick();
} catch (Throwable $e) {
    error_log('[mig_backup] tick hook failed: ' . $e->getMessage());
}
