<?php
/**
 * archive_import_lib.php — 歷史檔案匯入（舊公告／舊會議記錄／舊版 AS 文件的掃描檔）
 * ═══════════════════════════════════════════════════════════════════════════
 * 使用者需求（2026-12-15）：紙本不保留，掃描的 PDF／圖片檔要放回網頁上查詢。
 *
 * 設計原則——「存放統一、查詢各回各的頁面」，不另開一個總歷史頁（那樣查公告時會查不到舊的）：
 *   公告      → 直接寫成真正的 live_event（kind=announce，source=歷史檔案）＋live_event_file，
 *               所以現有公告清單的搜尋／對象／附件預覽全部沿用；日期必須早於今天、enddate＝公告日，
 *               通知鈴鐺只看未過期的所以不會冒出來；對象一律 autoread，不會出現未閱。
 *   會議記錄  → 寫成一筆 status=done 的 meeting_record（is_archive=1）＋meeting_attach，
 *               可看的人＝管理員／canViewAll／archive_depts 指定部門的成員（meeting_can_view 已接）。
 *   AS 舊版   → as_doc_history_file（掛在某份 AS 文件底下，版次標籤手填），顯示在歷史版本跳窗。
 *               刻意不寫進 as_document_version：那張表的 revised_date 會被 eg_asdoc_version_asof()
 *               拿去回推列印版次，加進去會讓現行表單的版次印錯。
 *
 * 檔名（去掉副檔名）直接當名稱；檔名開頭若是日期（20240315／2024-03-15／113.03.15）會自動帶日期。
 * 多張圖片屬於同一份文件時，匯入畫面用「併入上一筆」把它們歸成一筆。
 * 呼叫端要保證：ai_ensure() 在 transaction 之外呼叫（含 DDL 會隱式 commit）。
 */
require_once __DIR__ . '/notice_files.php';
require_once __DIR__ . '/attach_lib.php';

if (!defined('AI_MAX_SIZE')) define('AI_MAX_SIZE', 50 * 1024 * 1024);

function ai_allowed_ext(): array { return ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp']; }

function ai_ensure(PDO $db): void {
    static $done = false;
    if ($done) return;
    $db->exec("CREATE TABLE IF NOT EXISTS as_doc_history_file (
        id INT AUTO_INCREMENT PRIMARY KEY,
        doc_id INT NOT NULL COMMENT 'as_document.id',
        version_label VARCHAR(30) NULL COMMENT '舊版版次標籤（手填，例 A、第2版）',
        file_date DATE NULL COMMENT '該舊版的發行/修訂日期（業務日期）',
        title VARCHAR(200) NULL COMMENT '名稱（預設取檔名）',
        group_key VARCHAR(40) NULL COMMENT '同一份文件的多張圖片共用',
        sort_no INT NOT NULL DEFAULT 0,
        file_name VARCHAR(160) NOT NULL COMMENT '實體檔名（只存檔名，路徑即時組＝鐵律5）',
        original_name VARCHAR(255) NULL,
        file_size INT NULL,
        created_by INT NULL,
        created_at DATETIME NULL,
        KEY idx_doc (doc_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='舊版 AS 文件掃描檔（歷史檔案匯入）'");
    $db->exec("CREATE TABLE IF NOT EXISTS archive_scope_preset (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(60) NOT NULL,
        tokens TEXT NOT NULL COMMENT '部門id 或 部門id:職稱id，逗號分隔',
        created_by INT NULL,
        created_at DATETIME NULL,
        UNIQUE KEY uk_name (name)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='歷史會議可看範圍的命名名單（部門／職稱），匯入時快速套用'");
    // 加欄位前先查（本機 MySQL 9.4 沒有 ADD COLUMN IF NOT EXISTS）
    $have = $db->query("SHOW COLUMNS FROM meeting_record")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('is_archive', $have, true))
        $db->exec("ALTER TABLE meeting_record ADD COLUMN is_archive TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=歷史掃描檔匯入'");
    if (!in_array('archive_depts', $have, true))
        $db->exec("ALTER TABLE meeting_record ADD COLUMN archive_depts TEXT NULL COMMENT '歷史會議可看範圍：部門id 或 部門id:職稱id，逗號分隔'");
    else {
        $ty = (string)$db->query("SHOW COLUMNS FROM meeting_record LIKE 'archive_depts'")->fetch(PDO::FETCH_ASSOC)['Type'];
        if (stripos($ty, 'varchar') === 0) $db->exec("ALTER TABLE meeting_record MODIFY archive_depts TEXT NULL COMMENT '歷史會議可看範圍：部門id 或 部門id:職稱id，逗號分隔'");
    }
    $done = true;
}

function ai_dir(PDO $db): string {
    return eg_attach_dir($db, 'archive_import_nas_dir', '歷史檔案');
}

/**
 * 檔名 → [名稱, 日期|null]。日期可以在檔名「後方」（常見：品質會議 20240315、品質會議_2024-03-15、品質會議(113.03.15)）
 * 或「前方」，找到就帶入並從名稱裡拿掉。支援：西元 20240315／2024-03-15／2024.03.15、民國 113.03.15／1130315，
 * 可包在 ()［］（）【】 裡。前後不能緊接其他數字（避免把料號、流水號當日期）。
 */
function ai_date_forms(): array {
    $ok = fn($y, $m, $d) => $y >= 1990 && $y <= 2100 && checkdate($m, $d, $y);
    return [
        ['(?<!\d)(\d{4})[-.\/]?(\d{2})[-.\/]?(\d{2})(?!\d)', fn($m) => $ok((int)$m[1], (int)$m[2], (int)$m[3]) ? [(int)$m[1], (int)$m[2], (int)$m[3]] : null],
        ['(?<!\d)(\d{3})[-.\/](\d{1,2})[-.\/](\d{1,2})(?!\d)', fn($m) => $ok((int)$m[1] + 1911, (int)$m[2], (int)$m[3]) ? [(int)$m[1] + 1911, (int)$m[2], (int)$m[3]] : null],
        ['(?<!\d)(\d{3})(\d{2})(\d{2})(?!\d)', fn($m) => $ok((int)$m[1] + 1911, (int)$m[2], (int)$m[3]) ? [(int)$m[1] + 1911, (int)$m[2], (int)$m[3]] : null],
    ];
}
function ai_parse_filename(string $fn): array {
    $base = trim(pathinfo($fn, PATHINFO_FILENAME));
    foreach (['tail', 'head'] as $pos) {
        foreach (ai_date_forms() as [$re, $conv]) {
            $rx = $pos === 'tail'
                ? '~^(.*?)[\s_\-　(\[（【]*' . $re . '[)\]）】]*$~u'      // 1=標題 2,3,4=日期
                : '~^[(\[（【]*' . $re . '[)\]）】]*[\s_\-　]*(.*)$~u';   // 1,2,3=日期 4=標題
            if (!preg_match($rx, $base, $m)) continue;
            $parts = $pos === 'tail' ? [0, $m[2], $m[3], $m[4]] : [0, $m[1], $m[2], $m[3]];
            $title = $pos === 'tail' ? $m[1] : $m[4];
            $d = $conv($parts);
            if (!$d) continue;
            $title = trim($title, " \t_-　([（【)]）】");
            return [mb_substr($title !== '' ? $title : $base, 0, 100), sprintf('%04d-%02d-%02d', $d[0], $d[1], $d[2])];
        }
    }
    return [mb_substr($base, 0, 100), null];
}

/**
 * 找出「已經用本功能匯入過」的同名檔案（檔名完全相同；日期通常就在檔名裡，所以日期相同也一併擋）。
 * 比對三處：歷史公告（live_event_file）、歷史會議（meeting_attach）、AS 舊版（as_doc_history_file）。
 * @return array 檔名 => 說明（例：公告「xxx」）
 */
function ai_find_dups(PDO $db, array $names): array {
    $names = array_values(array_unique(array_filter(array_map('strval', $names), 'strlen')));
    if (!$names) return [];
    $in = implode(',', array_fill(0, count($names), '?'));
    $out = [];
    $st = $db->prepare("SELECT f.original_filename AS fn, le.title, le.eventdate FROM live_event_file f
                        JOIN live_event le ON le.id = f.live_event_id
                        WHERE le.source = '歷史檔案' AND f.original_filename IN ($in)");
    $st->execute($names);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['fn']] = '公告「' . $r['title'] . '」';
    $st = $db->prepare("SELECT a.original_name AS fn, m.subject FROM meeting_attach a
                        JOIN meeting_record m ON m.meeting_id = a.meeting_id
                        WHERE m.is_archive = 1 AND a.original_name IN ($in)");
    $st->execute($names);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['fn']] = '會議記錄「' . $r['subject'] . '」';
    $st = $db->prepare("SELECT h.original_name AS fn, d.doc_no FROM as_doc_history_file h
                        LEFT JOIN as_document d ON d.id = h.doc_id WHERE h.original_name IN ($in)");
    $st->execute($names);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['fn']] = 'AS 文件舊版（' . ($r['doc_no'] ?: '') . '）';
    return $out;
}

/** 從 $_FILES['files']（多檔）取出第 $idxList 個檔，回傳 [['tmp','name','size','ext'],...]；不合法的丟例外 */
function ai_pick_files(array $F, array $idxList): array {
    $out = []; $allow = ai_allowed_ext();
    foreach ($idxList as $i) {
        $i = (int)$i;
        if (!isset($F['name'][$i])) throw new RuntimeException('找不到上傳檔案');
        $name = (string)$F['name'][$i];
        if (($F['error'][$i] ?? 1) !== UPLOAD_ERR_OK) throw new RuntimeException("「{$name}」上傳失敗");
        $size = (int)$F['size'][$i];
        if ($size <= 0 || $size > AI_MAX_SIZE) throw new RuntimeException("「{$name}」檔案大小不合（上限 50MB）");
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, $allow, true)) throw new RuntimeException("「{$name}」格式不支援（僅 PDF 與 jpg/png/gif/webp/bmp 圖片）");
        $out[] = ['tmp' => $F['tmp_name'][$i], 'name' => $name, 'size' => $size, 'ext' => $ext];
    }
    if (!$out) throw new RuntimeException('沒有檔案');
    return $out;
}

/** 匯入前再擋一次重複檔名（含本次同一筆內的重複），訊息講明是哪個檔、已在哪裡 */
function ai_assert_no_dups(PDO $db, array $files): void {
    $names = array_column($files, 'name');
    $seen = [];
    foreach ($names as $n) {
        if (isset($seen[$n])) throw new RuntimeException("檔名重複：「{$n}」在這一筆裡出現不只一次");
        $seen[$n] = true;
    }
    $d = ai_find_dups($db, $names);
    if ($d) {
        $k = array_key_first($d);
        throw new RuntimeException("檔名「{$k}」已經匯入過（{$d[$k]}），為避免重複已擋下。若要重新匯入，請先刪除舊的那筆。");
    }
}

function ai_move(array $f, string $dir, string $prefix): string {
    eg_attach_ensure_dir($dir);
    $safe = uniqid($prefix, true) . '.' . $f['ext'];
    if (!@move_uploaded_file($f['tmp'], rtrim($dir, '\\/') . DIRECTORY_SEPARATOR . $safe))
        throw new RuntimeException("「{$f['name']}」存檔失敗（NAS 無法寫入？）");
    return $safe;
}

function ai_valid_past_date(?string $d, string $label = '日期'): string {
    $d = trim((string)$d);
    $t = DateTime::createFromFormat('Y-m-d', $d);
    if (!$t || $t->format('Y-m-d') !== $d) throw new RuntimeException("{$label}格式不正確");
    if ($d >= date('Y-m-d')) throw new RuntimeException("{$label}必須早於今天（這裡是匯入歷史檔案，不是發新公告）");
    return $d;
}

/** 部門 id 陣列 → 只留存在的 */
function ai_clean_depts(PDO $db, $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)$ids))));
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT id FROM department WHERE id IN ($in)");
    $st->execute($ids);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * 會議可看範圍的目標清單：每個元素是「部門id」（整個部門）或「部門id:職稱id」（該部門的某個職稱＝綁定職稱）。
 * 只留存在的部門／職稱；回傳去重後的字串陣列。
 */
function ai_clean_targets(PDO $db, $tokens): array {
    $out = []; $depts = []; $poss = [];
    foreach ($db->query("SELECT id FROM department")->fetchAll(PDO::FETCH_COLUMN) as $x) $depts[(int)$x] = true;
    foreach ($db->query("SELECT id FROM `position`")->fetchAll(PDO::FETCH_COLUMN) as $x) $poss[(int)$x] = true;
    foreach ((array)$tokens as $t) {
        $t = trim((string)$t);
        if (preg_match('/^(\d+):(\d+)$/', $t, $m)) {
            if (isset($depts[(int)$m[1]], $poss[(int)$m[2]])) $out[$m[1] . ':' . $m[2]] = true;
        } elseif (preg_match('/^\d+$/', $t) && isset($depts[(int)$t])) {
            $out[(string)(int)$t] = true;
        }
    }
    return array_keys($out);
}

/* ───────────── 公告 ───────────── */
function ai_import_announce(PDO $db, int $uid, string $title, string $date, bool $toAll, array $deptIds, array $files, ?string $endDate = null): array {
    $title = trim($title);
    if ($title === '' || mb_strlen($title) > 100) throw new RuntimeException('名稱必填且不可超過 100 字');
    $date = ai_valid_past_date($date, '公告日期');
    // 到期日（結束日期）：留空＝長期；有填不可早於公告日。歷史公告已代標已閱，所以到期日留空/未到期也不會出現在鈴鐺。
    $endDate = trim((string)$endDate);
    if ($endDate === '') $endDate = null;
    else {
        $te = DateTime::createFromFormat('Y-m-d', $endDate);
        if (!$te || $te->format('Y-m-d') !== $endDate) throw new RuntimeException('到期日格式不正確');
        if ($endDate < $date) throw new RuntimeException('到期日不可早於公告日期');
    }
    $deptIds = ai_clean_depts($db, $deptIds);
    if (!$toAll && !$deptIds) throw new RuntimeException('請選擇全體或至少一個部門');

    $eventNo = eg_gen_event_no($db, $date);
    $dir = eg_notice_event_dir($db, $eventNo);
    eg_attach_ensure_dir($dir);
    $saved = [];
    foreach ($files as $f) {
        $safe = uniqid('f', true) . '.' . $f['ext'];
        $dest = rtrim($dir, '\\/') . DIRECTORY_SEPARATOR . $safe;
        if (!@move_uploaded_file($f['tmp'], $dest)) {
            foreach ($saved as $s) @unlink($s['path']);
            throw new RuntimeException("「{$f['name']}」存檔失敗（NAS 無法寫入？）");
        }
        $saved[] = ['name' => $f['name'], 'path' => $dest, 'size' => $f['size']];
    }
    try {
        $db->beginTransaction();
        $db->prepare("INSERT INTO live_event (event_no, eventdate, enddate, title, content, status, created_by, source, kind, show_attach_inline, created_at)
                      VALUES (?,?,?,?,?,?,?,?,?,1,NOW())")
           ->execute([$eventNo, $date, $endDate, $title, '（歷史公告掃描檔，內容詳見附件）', $toAll ? 0 : 1, $uid, '歷史檔案', 'announce']);
        $eid = (int)$db->lastInsertId();
        $tg = $db->prepare("INSERT INTO live_event_target (live_event_id, target_type, target_id, mode) VALUES (?,?,?,'autoread')");
        if ($toAll) $tg->execute([$eid, 'all', 0]);
        else foreach ($deptIds as $d) $tg->execute([$eid, 'dept', $d]);
        $ins = $db->prepare("INSERT INTO live_event_file (live_event_id, file_name, file_path, original_filename, file_size, uploaded_by, uploaded_at)
                             VALUES (?,?,?,?,?,?,NOW())");
        foreach ($saved as $s) $ins->execute([$eid, $s['name'], $s['path'], $s['name'], $s['size'], $uid]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        foreach ($saved as $s) @unlink($s['path']);
        throw $e;
    }
    // 歷史公告不該讓任何人看到「未閱」：把目前在職的收件人一律代標已閱（離職者本來就不會看到清單，標了反而讓「已讀/應讀」變成 42/39）。
    // 'autoread' 只是通知方式、不會自己寫已閱紀錄，所以這裡要明確補寫（signed_via=0＝系統標記）。
    try {
        require_once __DIR__ . '/../push/push_send.php';
        require_once __DIR__ . '/notice_autoread_lib.php';
        eg_notice_mark_read($db, $eid, eg_push_event_recipients($db, $eid), EG_NOTICE_VIA_SYSTEM);
    } catch (Throwable $e) { error_log('[archive_import] mark read failed: ' . $e->getMessage()); }
    return ['id' => $eid, 'no' => $eventNo];
}

/* ───────────── 會議記錄 ───────────── */
function ai_import_meeting(PDO $db, int $uid, string $uname, string $title, string $date, array $deptIds, array $files): array {
    require_once __DIR__ . '/meeting_lib.php';
    $title = trim($title);
    if ($title === '' || mb_strlen($title) > 100) throw new RuntimeException('名稱必填且不可超過 100 字');
    $date = ai_valid_past_date($date, '會議日期');
    $deptIds = ai_clean_targets($db, $deptIds);   // 部門 或 部門:職稱
    $dir = meeting_attach_dir($db);
    $saved = [];
    try {
        foreach ($files as $f) $saved[] = ['file' => ai_move($f, $dir, 'm'), 'src' => $f];
        $db->beginTransaction();
        $db->prepare("INSERT INTO meeting_record (subject, meeting_date, recorder_user_id, recorder_name, status, created_by, created_by_name, updated_at, is_archive, archive_depts)
                      VALUES (?,?,?,?, 'done', ?,?, NOW(), 1, ?)")
           ->execute([$title, $date, $uid, '歷史檔案', $uid, '歷史檔案', $deptIds ? implode(',', $deptIds) : null]);   // 記錄人/建立人顯示「歷史檔案」（id 仍記匯入者，供管理員修改權限用）
        $mid = (int)$db->lastInsertId();
        $ins = $db->prepare("INSERT INTO meeting_attach (meeting_id, file_name, original_name, attach_type, file_size, status, created_by, created_by_name)
                             VALUES (?,?,?,?,?,'active',?,?)");
        foreach ($saved as $s) $ins->execute([$mid, $s['file'], $s['src']['name'], '歷史掃描檔', $s['src']['size'], $uid, '歷史檔案']);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        foreach ($saved as $s) @unlink(rtrim($dir, '\\/') . DIRECTORY_SEPARATOR . $s['file']);
        throw $e;
    }
    return ['id' => $mid];
}

/* ───────────── AS 舊版 ───────────── */
function ai_import_asdoc(PDO $db, int $uid, int $docId, string $verLabel, ?string $date, string $title, array $files): array {
    $st = $db->prepare("SELECT id FROM as_document WHERE id=? AND is_deleted=0");
    $st->execute([$docId]);
    if (!$st->fetchColumn()) throw new RuntimeException('請選擇要對應的 AS 文件');
    $verLabel = mb_substr(trim($verLabel), 0, 30);
    if ($date !== null && trim($date) !== '') {
        $date = ai_valid_past_date($date, '舊版日期');
    } else $date = null;
    $title = mb_substr(trim($title), 0, 200);
    $dir = ai_dir($db);
    $saved = [];
    try {
        foreach ($files as $f) $saved[] = ['file' => ai_move($f, $dir, 'h'), 'src' => $f];
        $gk = count($files) > 1 ? substr(md5(uniqid('', true)), 0, 16) : null;
        $db->beginTransaction();
        $ins = $db->prepare("INSERT INTO as_doc_history_file (doc_id, version_label, file_date, title, group_key, sort_no, file_name, original_name, file_size, created_by, created_at)
                             VALUES (?,?,?,?,?,?,?,?,?,?,NOW())");
        foreach ($saved as $i => $s)
            $ins->execute([$docId, $verLabel ?: null, $date, $title ?: null, $gk, $i, $s['file'], $s['src']['name'], $s['src']['size'], $uid]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        foreach ($saved as $s) @unlink(rtrim($dir, '\\/') . DIRECTORY_SEPARATOR . $s['file']);
        throw $e;
    }
    return ['count' => count($saved)];
}
