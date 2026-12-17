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

function ai_allowed_ext(): array { return ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'doc', 'docx', 'xls', 'xlsx']; }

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
    if (!in_array('non_meeting', $have, true))
        $db->exec("ALTER TABLE meeting_record ADD COLUMN non_meeting TINYINT(1) NOT NULL DEFAULT 0 COMMENT '歷史匯入：1=不是會議（附屬文件），不列在會議記錄頁'");
    if (!in_array('ia_flag', $have, true))
        $db->exec("ALTER TABLE meeting_record ADD COLUMN ia_flag TINYINT(1) NOT NULL DEFAULT 0 COMMENT '歷史匯入：同時列入內部稽核查詢'");
    $db->exec("CREATE TABLE IF NOT EXISTS live_event_party (
        id INT AUTO_INCREMENT PRIMARY KEY,
        live_event_id INT NOT NULL,
        party_type VARCHAR(10) NOT NULL COMMENT 'maker 廠商 / customer 客戶',
        party_id VARCHAR(20) NOT NULL COMMENT '廠商 maker_id_no / 客戶 customer_id；* ＝全體廠商／全體客戶',
        party_name VARCHAR(150) NULL COMMENT '建立當下的名稱（顯示用）',
        KEY idx_ev (live_event_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='聯絡單的外部對象（廠商／客戶），歷史檔案匯入使用'");
    $hh = $db->query("SHOW COLUMNS FROM as_doc_history_file")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('purpose', $hh, true))
        $db->exec("ALTER TABLE as_doc_history_file ADD COLUMN purpose VARCHAR(20) NULL COMMENT '用途：obsolete/record/old_proc'");
    $db->exec("CREATE TABLE IF NOT EXISTS archive_file_role (
        kind VARCHAR(4) NOT NULL COMMENT 'ev 公告聯絡單檔／mt 會議附件／as AS歷史檔',
        file_id INT NOT NULL,
        role VARCHAR(8) NOT NULL COMMENT 'main 主檔案／attach 附件',
        PRIMARY KEY (kind, file_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='歷史檔案匯入：每個檔案是主檔案還是附件（可多個主檔案）'");
    if (!in_array('parent_id', $db->query("SHOW COLUMNS FROM archive_file_role")->fetchAll(PDO::FETCH_COLUMN), true))
        $db->exec("ALTER TABLE archive_file_role ADD COLUMN parent_id INT NULL COMMENT '附件所屬的主檔案 file_id；NULL＝屬於整筆資料'");
    $done = true;
}

function ai_role_kind(string $type): string { return ($type === 'meeting') ? 'mt' : (($type === 'announce' || $type === 'contact') ? 'ev' : 'as'); }

/** 替一筆資料的檔案清單標上 role；沒明確標過的：第一個＝主檔案、其餘＝附件 */
function ai_files_with_role(PDO $db, string $type, array $files): array {
    if (!$files) return $files;
    $k = ai_role_kind($type);
    $in = implode(',', array_map('intval', array_column($files, 'id')));
    $m = [];
    foreach ($db->query("SELECT file_id, role, parent_id FROM archive_file_role WHERE kind='$k' AND file_id IN ($in)")->fetchAll(PDO::FETCH_ASSOC) as $r) $m[(int)$r['file_id']] = $r;
    foreach ($files as $i => &$f) {
        $f['role'] = $m[(int)$f['id']]['role'] ?? ($i === 0 ? 'main' : 'attach');
        $f['parent_id'] = $f['role'] === 'attach' ? (int)($m[(int)$f['id']]['parent_id'] ?? 0) : 0;
    }
    return $files;
}

function ai_set_role(PDO $db, string $type, int $fileId, string $role, int $parentId = 0): void {
    if (!in_array($role, ['main', 'attach'], true)) throw new RuntimeException('角色不正確');
    $k = ai_role_kind($type);
    $tb = ['ev' => ['live_event_file', 'id'], 'mt' => ['meeting_attach', 'attach_id'], 'as' => ['as_doc_history_file', 'id']][$k];
    $c = $db->prepare("SELECT COUNT(*) FROM {$tb[0]} WHERE {$tb[1]}=?"); $c->execute([$fileId]);
    if (!(int)$c->fetchColumn()) throw new RuntimeException('找不到這個檔案');
    if ($role !== 'attach' || $parentId === $fileId) $parentId = 0;
    if ($parentId) {
        $c = $db->prepare("SELECT COUNT(*) FROM {$tb[0]} WHERE {$tb[1]}=?"); $c->execute([$parentId]);
        if (!(int)$c->fetchColumn()) throw new RuntimeException('找不到所屬的主檔案');
    }
    $db->prepare("REPLACE INTO archive_file_role (kind, file_id, role, parent_id) VALUES (?,?,?,?)")->execute([$k, $fileId, $role, $parentId ?: null]);
}

/** AS 文件歷史掃描檔的用途（不一定是舊版；使用者定義的三種） */
function ai_purposes(): array {
    return ['obsolete' => '已作廢舊文件', 'record' => '文件紀錄', 'old_proc' => '舊程序書（含已作廢）'];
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
    $st = $db->prepare("SELECT f.original_filename AS fn, le.title, le.eventdate, le.kind FROM live_event_file f
                        JOIN live_event le ON le.id = f.live_event_id
                        WHERE le.source = '歷史檔案' AND f.original_filename IN ($in)");
    $st->execute($names);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['fn']] = ($r['kind'] === 'contact' ? '聯絡單「' : '公告「') . $r['title'] . '」';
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
        if (!in_array($ext, $allow, true)) throw new RuntimeException("「{$name}」格式不支援（僅 PDF、Word、Excel 與 jpg/png/gif/webp/bmp 圖片）");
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
/** 聯絡單單號：IO（或 OI）＋民國年3碼＋MMDD＋流水3碼，例 IO1130105001；日期是另一個欄位，與單號無關 */
function ai_contact_no_norm(?string $no): string {
    $no = strtoupper(trim((string)$no));
    if (!preg_match('/^(IO|OI)\d{10}$/', $no)) throw new RuntimeException('聯絡單單號格式不正確（應為 IO＋民國年3碼＋MMDD＋流水號3碼，例：IO1130105001）');
    return $no;
}
/** 聯絡單外部對象：全體廠商／全體客戶＋逐一挑的廠商（maker_id_no）、客戶（customer_id）。回傳 [[type,id,name],...] */
function ai_clean_parties(PDO $db, array $sc): array {
    $out = [];
    if (!empty($sc['all_maker'])) $out[] = ['maker', '*', '全體廠商'];
    if (!empty($sc['all_cust']))  $out[] = ['customer', '*', '全體客戶'];
    $one = function (string $type, $ids, string $sql) use ($db, &$out) {
        $ids = array_values(array_unique(array_filter(array_map('strval', (array)$ids), 'strlen')));
        if (!$ids) return;
        $q = $db->prepare($sql);
        foreach ($ids as $id) { $q->execute([$id]); $n = $q->fetchColumn(); if ($n !== false) $out[] = [$type, $id, (string)$n]; }
    };
    $one('maker', $sc['makers'] ?? [], "SELECT COALESCE(NULLIF(maker_id_all,''), maker_id) FROM maker_list WHERE maker_id_no=? LIMIT 1");
    $one('customer', $sc['custs'] ?? [], "SELECT COALESCE(NULLIF(customer_full,''), customer) FROM customer_list WHERE customer_id=? LIMIT 1");
    return $out;
}

/** 挑對象用：依 ID 或名稱模糊查廠商／客戶（最多 30 筆） */
function ai_party_search(PDO $db, string $type, string $kw): array {
    $kw = trim($kw); if ($kw === '') return [];
    $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $kw) . '%';
    if ($type === 'maker') {
        $st = $db->prepare("SELECT maker_id_no AS id, maker_id AS name, maker_id_all AS full FROM maker_list
                            WHERE (maker_id_no LIKE ? OR maker_id LIKE ? OR maker_id_all LIKE ?) AND COALESCE(status,'') <> 'X'
                            ORDER BY maker_id_no LIMIT 30");
    } else {
        $st = $db->prepare("SELECT customer_id AS id, customer AS name, customer_full AS full FROM customer_list
                            WHERE (customer_id LIKE ? OR customer LIKE ? OR customer_full LIKE ?) AND COALESCE(is_inactive,0)=0 AND COALESCE(is_own_company,0)=0
                            ORDER BY customer_id LIMIT 30");
    }
    $st->execute([$like, $like, $like]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function ai_ev_kind(string $type): string { return $type === 'contact' ? 'contact' : 'announce'; }

function ai_import_announce(PDO $db, int $uid, string $title, string $date, bool $toAll, array $deptIds, array $files, ?string $endDate = null, string $kind = 'announce', ?string $contactNo = null, ?array $scope = null): array {
    $title = trim($title);
    if ($kind === 'contact') {
        $contactNo = ai_contact_no_norm($contactNo);
        $q = $db->prepare("SELECT title FROM live_event WHERE contact_no=? LIMIT 1"); $q->execute([$contactNo]);
        if (($t = $q->fetchColumn()) !== false) throw new RuntimeException("聯絡單單號 {$contactNo} 已存在（「{$t}」），不可重複");
    } else $contactNo = null;
    if ($title === '' || mb_strlen($title) > 100) throw new RuntimeException('名稱必填且不可超過 100 字');
    $date = ai_valid_past_date($date, $kind === 'contact' ? '聯絡單日期' : '公告日期');
    // 到期日（結束日期）：留空＝長期；有填不可早於公告日。歷史公告已代標已閱，所以到期日留空/未到期也不會出現在鈴鐺。
    $endDate = trim((string)$endDate);
    if ($endDate === '') $endDate = null;
    else {
        $te = DateTime::createFromFormat('Y-m-d', $endDate);
        if (!$te || $te->format('Y-m-d') !== $endDate) throw new RuntimeException('到期日格式不正確');
        if ($endDate < $date) throw new RuntimeException('到期日不可早於公告日期');
    }
    $parties = [];
    if ($kind === 'contact' && is_array($scope)) {   // 聯絡單：對象可含 全體／部門／廠商／全體廠商／客戶／全體客戶
        $toAll = !empty($scope['all']);
        $deptIds = ai_clean_depts($db, $scope['depts'] ?? []);
        $parties = ai_clean_parties($db, $scope);
        if (!$toAll && !$deptIds && !$parties) throw new RuntimeException('請選擇對象（全體／部門／廠商／客戶，至少一項）');
    } else {
        $deptIds = ai_clean_depts($db, $deptIds);
        if (!$toAll && !$deptIds) throw new RuntimeException('請選擇全體或至少一個部門');
    }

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
        $db->prepare("INSERT INTO live_event (event_no, contact_no, eventdate, enddate, title, content, status, created_by, source, kind, show_attach_inline, created_at)
                      VALUES (?,?,?,?,?,?,?,?,?,?,1,NOW())")
           ->execute([$eventNo, $contactNo, $date, $endDate, $title, $kind === 'contact' ? '（歷史聯絡單掃描檔，內容詳見附件）' : '（歷史公告掃描檔，內容詳見附件）', $toAll ? 0 : 1, $uid, '歷史檔案', $kind]);
        $eid = (int)$db->lastInsertId();
        $tg = $db->prepare("INSERT INTO live_event_target (live_event_id, target_type, target_id, mode) VALUES (?,?,?,'autoread')");
        if ($toAll) $tg->execute([$eid, 'all', 0]);
        else foreach ($deptIds as $d) $tg->execute([$eid, 'dept', $d]);
        $pi = $db->prepare("INSERT INTO live_event_party (live_event_id, party_type, party_id, party_name) VALUES (?,?,?,?)");
        foreach ($parties as $p) $pi->execute([$eid, $p[0], $p[1], $p[2]]);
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
    return ['id' => $eid, 'no' => $contactNo ?: $eventNo];
}

/* ───────────── 會議記錄 ───────────── */
function ai_import_meeting(PDO $db, int $uid, string $uname, string $title, string $date, array $deptIds, array $files, bool $inIa = false): array {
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
        $db->prepare("INSERT INTO meeting_record (subject, meeting_date, recorder_user_id, recorder_name, status, created_by, created_by_name, updated_at, is_archive, archive_depts, ia_flag, non_meeting)
                      VALUES (?,?,?,?, 'done', ?,?, NOW(), 1, ?, ?, ?)")
           ->execute([$title, $date, $uid, '歷史檔案', $uid, '歷史檔案', $deptIds ? implode(',', $deptIds) : null, $inIa ? 1 : 0,
                      preg_match('/紀錄表|記錄表|計畫表|計劃表|審查表|查核表|查檢表/u', $title) ? 1 : 0]);   // 檔名像表單而非會議者預設標為「非會議」，可在已匯入分頁改   // 記錄人/建立人顯示「歷史檔案」（id 仍記匯入者，供管理員修改權限用）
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
function ai_import_asdoc(PDO $db, int $uid, int $docId, string $verLabel, ?string $date, string $title, array $files, string $purpose = ''): array {
    $st = $db->prepare("SELECT id FROM as_document WHERE id=? AND is_deleted=0");
    $st->execute([$docId]);
    if (!$st->fetchColumn()) throw new RuntimeException('請選擇要對應的 AS 文件編號（程序書／表單）');
    if (!isset(ai_purposes()[$purpose])) throw new RuntimeException('請選擇用途（已作廢舊文件／文件紀錄／舊程序書）');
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
        $ins = $db->prepare("INSERT INTO as_doc_history_file (doc_id, version_label, file_date, title, group_key, sort_no, file_name, original_name, file_size, created_by, purpose, created_at)
                             VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW())");
        foreach ($saved as $i => $s)
            $ins->execute([$docId, $verLabel ?: null, $date, $title ?: null, $gk, $i, $s['file'], $s['src']['name'], $s['src']['size'], $uid, $purpose]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        foreach ($saved as $s) @unlink(rtrim($dir, '\\/') . DIRECTORY_SEPARATOR . $s['file']);
        throw $e;
    }
    return ['count' => count($saved)];
}

/* ───────────── 已匯入資料：列表／計數／刪除（匯入頁的頁內分頁用） ───────────── */

/** 範圍 token（部門 或 部門:職稱）→ 文字 */
function ai_scope_text(PDO $db, string $csv): string {
    $toks = array_filter(array_map('trim', explode(',', $csv)), 'strlen');
    if (!$toks) return '';
    $dn = []; $pn = [];
    foreach ($db->query("SELECT id,name FROM department")->fetchAll(PDO::FETCH_ASSOC) as $r) $dn[(int)$r['id']] = $r['name'];
    foreach ($db->query("SELECT id,name FROM `position`")->fetchAll(PDO::FETCH_ASSOC) as $r) $pn[(int)$r['id']] = $r['name'];
    $out = [];
    foreach ($toks as $t) {
        $q = explode(':', $t);
        $d = $dn[(int)$q[0]] ?? ('#' . (int)$q[0]);
        $out[] = isset($q[1]) ? $d . ' ' . ($pn[(int)$q[1]] ?? ('#' . (int)$q[1])) : $d . '（全部職稱）';
    }
    return implode('、', $out);
}

function ai_imp_counts(PDO $db, array $types): array {
    $c = [];
    if (in_array('announce', $types, true)) $c['announce'] = (int)$db->query("SELECT COUNT(*) FROM live_event WHERE source='歷史檔案' AND kind='announce'")->fetchColumn();
    if (in_array('contact', $types, true))  $c['contact']  = (int)$db->query("SELECT COUNT(*) FROM live_event WHERE source='歷史檔案' AND kind='contact'")->fetchColumn();
    if (in_array('meeting', $types, true))  $c['meeting']  = (int)$db->query("SELECT COUNT(*) FROM meeting_record WHERE is_archive=1")->fetchColumn();
    if (in_array('asdoc', $types, true))    $c['asdoc']    = (int)$db->query("SELECT COUNT(*) FROM (SELECT 1 FROM as_doc_history_file GROUP BY doc_id, COALESCE(group_key, CONCAT('s', id))) x")->fetchColumn();
    return $c;
}

/** @return array [total, rows]；rows 的 files 為 [{id,name}] */
function ai_imp_list(PDO $db, string $type, string $kw, int $page, int $size): array {
    $page = max(1, $page); $size = in_array($size, [10, 20, 50], true) ? $size : 10;
    $off = ($page - 1) * $size; $like = '%' . $kw . '%'; $has = $kw !== '';
    if ($type === 'announce' || $type === 'contact') {
        $w = "le.source='歷史檔案' AND le.kind='" . ai_ev_kind($type) . "'" . ($has ? " AND (le.title LIKE :k OR le.event_no LIKE :k OR le.contact_no LIKE :k OR EXISTS (SELECT 1 FROM live_event_file f WHERE f.live_event_id=le.id AND f.original_filename LIKE :k))" : '');
        $st = $db->prepare("SELECT COUNT(*) FROM live_event le WHERE $w"); $has ? $st->execute([':k' => $like]) : $st->execute(); $total = (int)$st->fetchColumn();
        $st = $db->prepare("SELECT le.id, le.event_no, le.contact_no, le.eventdate, le.enddate, le.title, le.created_at FROM live_event le WHERE $w ORDER BY le.eventdate DESC, le.id DESC LIMIT $size OFFSET $off");
        $has ? $st->execute([':k' => $like]) : $st->execute(); $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $t = $db->prepare("SELECT t.target_type, t.target_id, d.name FROM live_event_target t LEFT JOIN department d ON t.target_type='dept' AND d.id=t.target_id WHERE t.live_event_id=?");
            $t->execute([$r['id']]);
            $names = [];
            foreach ($t->fetchAll(PDO::FETCH_ASSOC) as $x) $names[] = $x['target_type'] === 'all' ? '全體' : ($x['name'] ?: ('#' . $x['target_id']));
            if ($type === 'contact') {
                $pp = $db->prepare("SELECT party_type, party_name FROM live_event_party WHERE live_event_id=? ORDER BY id"); $pp->execute([$r['id']]);
                foreach ($pp->fetchAll(PDO::FETCH_ASSOC) as $x) $names[] = ($x['party_type'] === 'maker' ? '廠商：' : '客戶：') . $x['party_name'];
            }
            $r['scope'] = implode('、', $names);
            $f = $db->prepare("SELECT id, COALESCE(original_filename, file_name) AS name FROM live_event_file WHERE live_event_id=? ORDER BY id");
            $f->execute([$r['id']]); $r['files'] = ai_files_with_role($db, $type, $f->fetchAll(PDO::FETCH_ASSOC));
        }
        unset($r);
    } elseif ($type === 'meeting') {
        $w = "m.is_archive=1" . ($has ? " AND (m.subject LIKE :k OR EXISTS (SELECT 1 FROM meeting_attach a WHERE a.meeting_id=m.meeting_id AND a.original_name LIKE :k))" : '');
        $st = $db->prepare("SELECT COUNT(*) FROM meeting_record m WHERE $w"); $has ? $st->execute([':k' => $like]) : $st->execute(); $total = (int)$st->fetchColumn();
        $st = $db->prepare("SELECT m.meeting_id AS id, m.subject AS title, m.meeting_date, m.archive_depts, m.ia_flag, m.non_meeting, m.created_at FROM meeting_record m WHERE $w ORDER BY m.meeting_date DESC, m.meeting_id DESC LIMIT $size OFFSET $off");
        $has ? $st->execute([':k' => $like]) : $st->execute(); $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $presets = [];
        foreach ($db->query("SELECT name, tokens FROM archive_scope_preset ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $tk = array_filter(array_map('trim', explode(',', (string)$p['tokens'])), 'strlen'); sort($tk);
            $presets[implode(',', $tk)] = $p['name'];
        }
        foreach ($rows as &$r) {
            $r['scope'] = ai_scope_text($db, (string)$r['archive_depts']);
            $tk = array_filter(array_map('trim', explode(',', (string)$r['archive_depts'])), 'strlen'); sort($tk);
            $r['scope_name'] = $presets[implode(',', $tk)] ?? '';   // 與某個已存名單完全相同時，只顯示名單名稱
            $f = $db->prepare("SELECT attach_id AS id, COALESCE(original_name, file_name) AS name FROM meeting_attach WHERE meeting_id=? AND status='active' ORDER BY attach_id");
            $f->execute([$r['id']]); $r['files'] = ai_files_with_role($db, $type, $f->fetchAll(PDO::FETCH_ASSOC));
        }
        unset($r);
    } else {
        $gk = "COALESCE(h.group_key, CONCAT('s', h.id))";
        $w = $has ? "WHERE (h.title LIKE :k OR h.version_label LIKE :k OR d.doc_no LIKE :k OR d.doc_name LIKE :k OR h.original_name LIKE :k)" : '';
        $st = $db->prepare("SELECT COUNT(*) FROM (SELECT 1 FROM as_doc_history_file h LEFT JOIN as_document d ON d.id=h.doc_id $w GROUP BY h.doc_id, $gk) x");
        $has ? $st->execute([':k' => $like]) : $st->execute(); $total = (int)$st->fetchColumn();
        $st = $db->prepare("SELECT MIN(h.id) AS id, h.doc_id, d.doc_no, d.doc_name, MAX(h.version_label) AS version_label, MAX(h.file_date) AS file_date, MAX(h.title) AS title, MAX(h.purpose) AS purpose, MAX(h.created_at) AS created_at, $gk AS gk
                            FROM as_doc_history_file h LEFT JOIN as_document d ON d.id=h.doc_id $w
                            GROUP BY h.doc_id, d.doc_no, d.doc_name, $gk ORDER BY file_date DESC, id DESC LIMIT $size OFFSET $off");
        $has ? $st->execute([':k' => $like]) : $st->execute(); $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $f = $db->prepare("SELECT id, original_name AS name FROM as_doc_history_file WHERE doc_id=? AND COALESCE(group_key, CONCAT('s', id))=? ORDER BY sort_no, id");
            $f->execute([$r['doc_id'], $r['gk']]); $r['files'] = ai_files_with_role($db, $type, $f->fetchAll(PDO::FETCH_ASSOC));
        }
        unset($r);
    }
    return [$total, $rows];
}

/** 刪除一筆已匯入資料（含實體檔），並留稽核紀錄。只會刪「本功能匯入」的資料。回傳被刪的名稱。 */
function ai_imp_delete(PDO $db, string $type, int $id, int $uid, string $uname): string {
    $name = '';
    if ($type === 'announce' || $type === 'contact') {
        $st = $db->prepare("SELECT id, title, event_no, contact_no FROM live_event WHERE id=? AND source='歷史檔案' AND kind=?"); $st->execute([$id, ai_ev_kind($type)]);
        $e = $st->fetch(PDO::FETCH_ASSOC); if (!$e) throw new RuntimeException('找不到這筆歷史' . ($type === 'contact' ? '聯絡單' : '公告') . '（可能已被刪除）');
        $name = ($e['contact_no'] ?: $e['event_no']) . ' ' . $e['title'];
        $f = $db->prepare("SELECT file_path FROM live_event_file WHERE live_event_id=?"); $f->execute([$id]);
        $paths = $f->fetchAll(PDO::FETCH_COLUMN);
        $db->beginTransaction();
        try {
            foreach (['live_event_for_user', 'live_event_file', 'live_event_target', 'live_event_party'] as $t) $db->prepare("DELETE FROM $t WHERE live_event_id=?")->execute([$id]);
            $db->prepare("DELETE FROM live_event WHERE id=? AND source='歷史檔案'")->execute([$id]);
            $db->commit();
        } catch (Throwable $x) { $db->rollBack(); throw $x; }
        foreach ($paths as $p) { $a = eg_notice_abs_path($p); if ($a && is_file($a)) @unlink($a); @rmdir(dirname((string)$a)); }
    } elseif ($type === 'meeting') {
        require_once __DIR__ . '/meeting_lib.php';
        $st = $db->prepare("SELECT meeting_id, subject FROM meeting_record WHERE meeting_id=? AND is_archive=1"); $st->execute([$id]);
        $m = $st->fetch(PDO::FETCH_ASSOC); if (!$m) throw new RuntimeException('找不到這筆歷史會議記錄（可能已被刪除）');
        $name = $m['subject'];
        $f = $db->prepare("SELECT file_name FROM meeting_attach WHERE meeting_id=?"); $f->execute([$id]);
        $files = $f->fetchAll(PDO::FETCH_COLUMN);
        $db->beginTransaction();
        try {
            $db->prepare("DELETE FROM meeting_attach WHERE meeting_id=?")->execute([$id]);
            $db->prepare("DELETE FROM meeting_record WHERE meeting_id=? AND is_archive=1")->execute([$id]);
            $db->commit();
        } catch (Throwable $x) { $db->rollBack(); throw $x; }
        $dir = rtrim(meeting_attach_dir($db), '\\/');
        foreach ($files as $fn) @unlink($dir . DIRECTORY_SEPARATOR . basename((string)$fn));
    } else {
        $st = $db->prepare("SELECT doc_id, title, version_label, group_key FROM as_doc_history_file WHERE id=?"); $st->execute([$id]);
        $h = $st->fetch(PDO::FETCH_ASSOC); if (!$h) throw new RuntimeException('找不到這筆舊版掃描檔（可能已被刪除）');
        $name = trim(($h['title'] ?: '') . ' ' . ($h['version_label'] ?: ''));
        $f = $db->prepare($h['group_key'] ? "SELECT id, file_name FROM as_doc_history_file WHERE doc_id=? AND group_key=?" : "SELECT id, file_name FROM as_doc_history_file WHERE id=? AND ?");
        $f->execute($h['group_key'] ? [$h['doc_id'], $h['group_key']] : [$id, 1]);
        $rows = $f->fetchAll(PDO::FETCH_ASSOC);
        $db->beginTransaction();
        try {
            foreach ($rows as $r) $db->prepare("DELETE FROM as_doc_history_file WHERE id=?")->execute([$r['id']]);
            $db->commit();
        } catch (Throwable $x) { $db->rollBack(); throw $x; }
        $dir = rtrim(ai_dir($db), '\\/');
        foreach ($rows as $r) @unlink($dir . DIRECTORY_SEPARATOR . basename((string)$r['file_name']));
    }
    try {   // 稽核：誰刪了哪一筆（品質紀錄，刪除要查得到）
        $db->prepare("INSERT INTO audit_log (action_type,target_type,target_id,target_name,changes,user_id,operator) VALUES (?,?,?,?,?,?,?)")
           ->execute(['delete', 'archive_' . $type, $id, mb_substr($name, 0, 190), '刪除歷史檔案匯入資料（含實體檔）', $uid, $uname]);
    } catch (Throwable $e) { error_log('[archive_import] audit failed: ' . $e->getMessage()); }
    return $name;
}

/**
 * 把「已匯入的一筆」併入「另一筆已匯入的」當追加資料：來源的檔案原樣搬過去（保留原檔名＝資料名稱），
 * 來源那一筆（表頭）刪除，實體檔不動。兩筆都必須是「本功能匯入」的；AS 文件必須屬於同一份文件。
 * @return array ['count'=>搬了幾個檔案, 'from'=>來源名稱, 'to'=>目標名稱]
 */
/** 把一個檔案（連同歸屬它的附件）從目前這筆拆出去，自己變成一筆新的已匯入資料。名稱／日期取自檔名，其餘（可看範圍、內稽旗標、用途…）沿用原本那筆。 */
function ai_imp_split(PDO $db, string $type, int $fileId, int $uid, string $uname): array {
    if ($type !== 'meeting' && $type !== 'asdoc') throw new RuntimeException('公告與聯絡單目前不支援拆出，請刪除後重新匯入');
    $db->beginTransaction();
    try {
        if ($type === 'meeting') {
            $q = $db->prepare("SELECT a.attach_id, a.meeting_id, a.original_name, a.file_name FROM meeting_attach a JOIN meeting_record m ON m.meeting_id=a.meeting_id AND m.is_archive=1 WHERE a.attach_id=? AND a.status='active' FOR UPDATE");
            $q->execute([$fileId]); $f = $q->fetch(PDO::FETCH_ASSOC);
            if (!$f) throw new RuntimeException('找不到這個檔案');
            $c = $db->prepare("SELECT COUNT(*) FROM meeting_attach WHERE meeting_id=? AND status='active'"); $c->execute([$f['meeting_id']]);
            if ((int)$c->fetchColumn() < 2) throw new RuntimeException('這筆只剩這一個檔案，不用拆');
            [$title, $date] = ai_parse_filename((string)($f['original_name'] ?: $f['file_name']));
            $src = $db->prepare("SELECT * FROM meeting_record WHERE meeting_id=?"); $src->execute([$f['meeting_id']]); $m = $src->fetch(PDO::FETCH_ASSOC);
            $date = $date && $date < date('Y-m-d') ? $date : $m['meeting_date'];
            $db->prepare("INSERT INTO meeting_record (subject, meeting_date, recorder_user_id, recorder_name, status, created_by, created_by_name, updated_at, is_archive, archive_depts, ia_flag, non_meeting)
                          VALUES (?,?,?,?, 'done', ?,?, NOW(), 1, ?, ?, ?)")
               ->execute([$title, $date, $m['recorder_user_id'], $m['recorder_name'], $m['created_by'], $m['created_by_name'], $m['archive_depts'], $m['ia_flag'], $m['non_meeting']]);
            $newId = (int)$db->lastInsertId();
            $ids = [$fileId];
            $ch = $db->prepare("SELECT file_id FROM archive_file_role WHERE kind='mt' AND parent_id=?"); $ch->execute([$fileId]);
            foreach ($ch->fetchAll(PDO::FETCH_COLUMN) as $x) $ids[] = (int)$x;
            $in = implode(',', array_map('intval', $ids));
            $db->exec("UPDATE meeting_attach SET meeting_id=$newId WHERE attach_id IN ($in) AND meeting_id=" . (int)$f['meeting_id']);
            $db->prepare("REPLACE INTO archive_file_role (kind, file_id, role, parent_id) VALUES ('mt',?,'main',NULL)")->execute([$fileId]);
            $name = $title;
        } else {
            $q = $db->prepare("SELECT * FROM as_doc_history_file WHERE id=? FOR UPDATE"); $q->execute([$fileId]); $f = $q->fetch(PDO::FETCH_ASSOC);
            if (!$f) throw new RuntimeException('找不到這個檔案');
            if (!$f['group_key']) throw new RuntimeException('這筆只有這一個檔案，不用拆');
            [$title, $date] = ai_parse_filename((string)$f['original_name']);
            $ids = [$fileId];
            $ch = $db->prepare("SELECT file_id FROM archive_file_role WHERE kind='as' AND parent_id=?"); $ch->execute([$fileId]);
            foreach ($ch->fetchAll(PDO::FETCH_COLUMN) as $x) $ids[] = (int)$x;
            $in = implode(',', array_map('intval', $ids));
            $gk = substr(md5(uniqid('', true)), 0, 16);
            $db->prepare("UPDATE as_doc_history_file SET group_key=?, title=?, file_date=COALESCE(?, file_date) WHERE id IN ($in) AND doc_id=? AND group_key=?")
               ->execute([$gk, $title, ($date && $date < date('Y-m-d')) ? $date : null, $f['doc_id'], $f['group_key']]);
            $db->prepare("REPLACE INTO archive_file_role (kind, file_id, role, parent_id) VALUES ('as',?,'main',NULL)")->execute([$fileId]);
            $name = $title; $newId = $fileId;
        }
        $db->prepare("INSERT INTO audit_log (action_type,target_type,target_id,target_name,changes,user_id,operator) VALUES (?,?,?,?,?,?,?)")
           ->execute(['update', 'archive_' . $type, $newId, mb_substr($name, 0, 190), '拆成獨立一筆', $uid, $uname]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    return ['name' => $name];
}

/** 改名稱：scope='record' 改這一筆的名稱（公告／聯絡單標題、會議名稱、AS 歷史檔名稱）；scope='file' 改單一檔案的顯示檔名（副檔名固定不變） */
function ai_imp_rename(PDO $db, string $type, string $scope, int $id, string $new, int $uid, string $uname): array {
    $new = trim(preg_replace('/[\r\n\t]+/', ' ', $new));
    if ($new === '') throw new RuntimeException('名稱不可空白');
    $ev = ($type === 'announce' || $type === 'contact');
    if ($scope === 'record') {
        $new = mb_substr($new, 0, 100);
        if ($ev) {
            $st = $db->prepare("UPDATE live_event SET title=? WHERE id=? AND source='歷史檔案' AND kind=?"); $st->execute([$new, $id, ai_ev_kind($type)]);
            $c = $db->prepare("SELECT COUNT(*) FROM live_event WHERE id=? AND source='歷史檔案' AND kind=?"); $c->execute([$id, ai_ev_kind($type)]);
        } elseif ($type === 'meeting') {
            $st = $db->prepare("UPDATE meeting_record SET subject=? WHERE meeting_id=? AND is_archive=1"); $st->execute([$new, $id]);
            $c = $db->prepare("SELECT COUNT(*) FROM meeting_record WHERE meeting_id=? AND is_archive=1"); $c->execute([$id]);
        } else {
            $q = $db->prepare("SELECT doc_id, group_key FROM as_doc_history_file WHERE id=?"); $q->execute([$id]); $h = $q->fetch(PDO::FETCH_ASSOC);
            if (!$h) throw new RuntimeException('找不到這一筆');
            $st = $db->prepare($h['group_key'] ? "UPDATE as_doc_history_file SET title=? WHERE doc_id=? AND group_key=?" : "UPDATE as_doc_history_file SET title=? WHERE id=? AND ?=?");
            $h['group_key'] ? $st->execute([$new, $h['doc_id'], $h['group_key']]) : $st->execute([$new, $id, 1, 1]);
            $c = $db->query("SELECT 1");
        }
        if (!(int)$c->fetchColumn()) throw new RuntimeException('找不到這一筆（可能已被刪除）');
        $target = $new;
    } else {
        if ($ev) { $q = $db->prepare("SELECT f.original_filename AS nm FROM live_event_file f JOIN live_event le ON le.id=f.live_event_id AND le.source='歷史檔案' WHERE f.id=?"); }
        elseif ($type === 'meeting') { $q = $db->prepare("SELECT a.original_name AS nm FROM meeting_attach a JOIN meeting_record m ON m.meeting_id=a.meeting_id AND m.is_archive=1 WHERE a.attach_id=?"); }
        else { $q = $db->prepare("SELECT original_name AS nm FROM as_doc_history_file WHERE id=?"); }
        $q->execute([$id]); $old = $q->fetchColumn();
        if ($old === false) throw new RuntimeException('找不到這個檔案');
        $ext = strtolower(pathinfo((string)$old, PATHINFO_EXTENSION));
        $base = $ext !== '' && strtolower(substr($new, -(strlen($ext) + 1))) === '.' . $ext ? substr($new, 0, -(strlen($ext) + 1)) : $new;
        $base = trim(str_replace(['/', '\\', ':', '*', '?', '"', '<', '>', '|'], '', $base));
        if ($base === '') throw new RuntimeException('檔名不可空白');
        $new = mb_substr($base, 0, 150) . ($ext !== '' ? '.' . $ext : '');
        if ($new !== $old) {
            $d = ai_find_dups($db, [$new]);
            if ($d) throw new RuntimeException("檔名「{$new}」已經存在（" . reset($d) . '）');
        }
        if ($ev) $db->prepare("UPDATE live_event_file SET original_filename=?, file_name=? WHERE id=?")->execute([$new, $new, $id]);
        elseif ($type === 'meeting') $db->prepare("UPDATE meeting_attach SET original_name=? WHERE attach_id=?")->execute([$new, $id]);
        else $db->prepare("UPDATE as_doc_history_file SET original_name=? WHERE id=?")->execute([$new, $id]);
        $target = $new;
    }
    try {
        $db->prepare("INSERT INTO audit_log (action_type,target_type,target_id,target_name,changes,user_id,operator) VALUES (?,?,?,?,?,?,?)")
           ->execute(['update', 'archive_' . $type, $id, mb_substr($target, 0, 190), $scope === 'file' ? '改檔名' : '改名稱', $uid, $uname]);
    } catch (Throwable $e) { error_log('[archive_import] rename audit ' . $e->getMessage()); }
    return ['name' => $target];
}

function ai_imp_merge(PDO $db, string $type, int $fromId, int $toId, int $uid, string $uname): array {
    if ($fromId <= 0 || $toId <= 0 || $fromId === $toId) throw new RuntimeException('請選擇另一筆已匯入的資料');
    $db->beginTransaction();
    try {
        if ($type === 'announce' || $type === 'contact') {
            $q = $db->prepare("SELECT id, event_no, title FROM live_event WHERE id=? AND source='歷史檔案' AND kind='" . ai_ev_kind($type) . "' FOR UPDATE");
            $q->execute([$fromId]); $a = $q->fetch(PDO::FETCH_ASSOC);
            $q->execute([$toId]);   $b = $q->fetch(PDO::FETCH_ASSOC);
            if (!$a || !$b) throw new RuntimeException('找不到其中一筆歷史公告（可能已被刪除）');
            $nm = $db->prepare("SELECT COUNT(*) FROM live_event_file WHERE live_event_id=?"); $nm->execute([$fromId]); $cnt = (int)$nm->fetchColumn();
            $db->prepare("UPDATE live_event_file SET live_event_id=? WHERE live_event_id=?")->execute([$toId, $fromId]);
            foreach (['live_event_for_user', 'live_event_target', 'live_event_party'] as $t) $db->prepare("DELETE FROM $t WHERE live_event_id=?")->execute([$fromId]);
            $db->prepare("DELETE FROM live_event WHERE id=? AND source='歷史檔案'")->execute([$fromId]);
            $fromN = $a['event_no'] . ' ' . $a['title']; $toN = $b['event_no'] . ' ' . $b['title'];
        } elseif ($type === 'meeting') {
            $q = $db->prepare("SELECT meeting_id, subject FROM meeting_record WHERE meeting_id=? AND is_archive=1 FOR UPDATE");
            $q->execute([$fromId]); $a = $q->fetch(PDO::FETCH_ASSOC);
            $q->execute([$toId]);   $b = $q->fetch(PDO::FETCH_ASSOC);
            if (!$a || !$b) throw new RuntimeException('找不到其中一筆歷史會議記錄（可能已被刪除）');
            $nm = $db->prepare("SELECT COUNT(*) FROM meeting_attach WHERE meeting_id=?"); $nm->execute([$fromId]); $cnt = (int)$nm->fetchColumn();
            $db->prepare("UPDATE meeting_attach SET meeting_id=? WHERE meeting_id=?")->execute([$toId, $fromId]);
            $db->prepare("DELETE FROM meeting_record WHERE meeting_id=? AND is_archive=1")->execute([$fromId]);
            $fromN = $a['subject']; $toN = $b['subject'];
        } else {
            $q = $db->prepare("SELECT * FROM as_doc_history_file WHERE id=? FOR UPDATE");
            $q->execute([$fromId]); $a = $q->fetch(PDO::FETCH_ASSOC);
            $q->execute([$toId]);   $b = $q->fetch(PDO::FETCH_ASSOC);
            if (!$a || !$b) throw new RuntimeException('找不到其中一筆 AS 文件歷史掃描檔（可能已被刪除）');
            if ((int)$a['doc_id'] !== (int)$b['doc_id']) throw new RuntimeException('只能併入「同一份 AS 文件」底下的已匯入資料');
            $gkB = $b['group_key'] ?: substr(md5(uniqid('', true)), 0, 16);
            if (!$b['group_key']) $db->prepare("UPDATE as_doc_history_file SET group_key=? WHERE id=?")->execute([$gkB, $toId]);
            if ($a['group_key']) { $f = $db->prepare("SELECT id FROM as_doc_history_file WHERE doc_id=? AND group_key=? ORDER BY sort_no, id"); $f->execute([$a['doc_id'], $a['group_key']]); }
            else { $f = $db->prepare("SELECT id FROM as_doc_history_file WHERE id=?"); $f->execute([$fromId]); }
            $ids = $f->fetchAll(PDO::FETCH_COLUMN); $cnt = count($ids);
            $mx = $db->prepare("SELECT COALESCE(MAX(sort_no), 0) FROM as_doc_history_file WHERE doc_id=? AND group_key=?"); $mx->execute([$b['doc_id'], $gkB]);
            $no = (int)$mx->fetchColumn();
            $up = $db->prepare("UPDATE as_doc_history_file SET group_key=?, sort_no=?, version_label=?, file_date=?, title=?, purpose=? WHERE id=?");
            foreach ($ids as $id) $up->execute([$gkB, ++$no, $b['version_label'], $b['file_date'], $b['title'], $b['purpose'], $id]);
            $fromN = trim(($a['title'] ?: '') . ' ' . ($a['version_label'] ?: '')); $toN = trim(($b['title'] ?: '') . ' ' . ($b['version_label'] ?: ''));
        }
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    try {
        $db->prepare("INSERT INTO audit_log (action_type,target_type,target_id,target_name,changes,user_id,operator) VALUES (?,?,?,?,?,?,?)")
           ->execute(['update', 'archive_' . $type, $toId, mb_substr($toN, 0, 190), '併入已匯入資料「' . mb_substr($fromN, 0, 80) . "」（{$cnt} 個檔案，檔名保留）", $uid, $uname]);
    } catch (Throwable $e) { error_log('[archive_import] audit failed: ' . $e->getMessage()); }
    return ['count' => $cnt, 'from' => $fromN, 'to' => $toN];
}

/**
 * 內部稽核頁的「歷史掃描檔」：
 *  ① 歷史匯入且勾了「列入內部稽核查詢」的會議記錄（管理審查／內部稽核的舊掃描檔）
 *  ② 內部稽核案件（事前／結束會議）所連結的電子化會議上，已有的附件（例：稽核報告附在會議上）
 * 兩者合併成一份清單，可依年度、關鍵字（名稱／檔名）查。
 * @return array [total, rows, years]
 */
function ai_ia_hist_list(PDO $db, string $kw, int $year, int $page, int $size): array {
    $page = max(1, $page); $size = in_array($size, [10, 20, 50], true) ? $size : 10;
    $rows = []; $seen = [];
    $addFiles = function (int $mid) use ($db): array {
        $f = $db->prepare("SELECT attach_id AS id, COALESCE(original_name, file_name) AS name FROM meeting_attach WHERE meeting_id=? AND status='active' ORDER BY attach_id");
        $f->execute([$mid]); return $f->fetchAll(PDO::FETCH_ASSOC);
    };
    foreach ($db->query("SELECT meeting_id, subject, meeting_date FROM meeting_record WHERE is_archive=1 AND ia_flag=1")->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $seen[(int)$m['meeting_id']] = true;
        $rows[] = ['id' => (int)$m['meeting_id'], 'title' => $m['subject'], 'date' => $m['meeting_date'], 'year' => (int)substr($m['meeting_date'], 0, 4),
                   'source' => '歷史掃描檔', 'files' => $addFiles((int)$m['meeting_id'])];
    }
    $q = $db->query("SELECT c.year AS iy, m.meeting_id, m.subject, m.meeting_date,
                            CASE WHEN m.meeting_id = c.pre_meeting_id THEN '事前會議' ELSE '結束會議' END AS kind
                     FROM ia_case c JOIN meeting_record m ON m.meeting_id IN (c.pre_meeting_id, c.end_meeting_id)
                     WHERE m.is_archive = 0 AND EXISTS (SELECT 1 FROM meeting_attach a WHERE a.meeting_id = m.meeting_id AND a.status='active')");
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $m) {
        if (isset($seen[(int)$m['meeting_id']])) continue;
        $seen[(int)$m['meeting_id']] = true;
        $rows[] = ['id' => (int)$m['meeting_id'], 'title' => $m['subject'], 'date' => $m['meeting_date'], 'year' => (int)$m['iy'],
                   'source' => '內稽' . $m['kind'] . '附件', 'files' => $addFiles((int)$m['meeting_id'])];
    }
    $years = array_values(array_unique(array_column($rows, 'year'))); rsort($years);
    $rows = array_values(array_filter($rows, function ($r) use ($kw, $year) {
        if ($year && $r['year'] !== $year) return false;
        if ($kw === '') return true;
        if (mb_stripos($r['title'], $kw) !== false || mb_stripos($r['source'], $kw) !== false) return true;
        foreach ($r['files'] as $f) if (mb_stripos((string)$f['name'], $kw) !== false) return true;
        return false;
    }));
    usort($rows, fn($a, $b) => [$b['year'], $b['date'], $b['id']] <=> [$a['year'], $a['date'], $a['id']]);
    return [count($rows), array_slice($rows, ($page - 1) * $size, $size), $years];
}

/**
 * 把檔案「追加」到已匯入的一筆（同一份文件的附件不是同一次上傳時用）。
 * announce／meeting：$id＝公告／會議 id；asdoc：$id＝列表裡該筆的第一個檔案 id（同一份的多張圖共用 group_key）。
 * 只能加到「本功能匯入」的資料；檔名重複一律擋下；留稽核紀錄。
 * @return array ['count'=>追加幾個檔案, 'name'=>該筆名稱]
 */
function ai_imp_append(PDO $db, string $type, int $id, int $uid, string $uname, array $files, string $role = 'attach', int $parentId = 0): array {
    ai_assert_no_dups($db, $files);
    if (!in_array($role, ['main', 'attach'], true)) $role = 'attach';
    $saved = []; $newIds = []; $dir = ''; $name = '';
    try {
        if ($type === 'announce' || $type === 'contact') {
            $st = $db->prepare("SELECT id, event_no, title FROM live_event WHERE id=? AND source='歷史檔案' AND kind=?"); $st->execute([$id, ai_ev_kind($type)]);
            $e = $st->fetch(PDO::FETCH_ASSOC); if (!$e) throw new RuntimeException('找不到這筆歷史公告（可能已被刪除）');
            $name = $e['event_no'] . ' ' . $e['title'];
            $dir = eg_notice_event_dir($db, $e['event_no']); eg_attach_ensure_dir($dir);
            foreach ($files as $f) {
                $safe = uniqid('f', true) . '.' . $f['ext'];
                $dest = rtrim($dir, '\\/') . DIRECTORY_SEPARATOR . $safe;
                if (!@move_uploaded_file($f['tmp'], $dest)) throw new RuntimeException("「{$f['name']}」存檔失敗（NAS 無法寫入？）");
                $saved[] = ['path' => $dest, 'name' => $f['name'], 'size' => $f['size']];
            }
            $db->beginTransaction();
            $ins = $db->prepare("INSERT INTO live_event_file (live_event_id, file_name, file_path, original_filename, file_size, uploaded_by, uploaded_at) VALUES (?,?,?,?,?,?,NOW())");
            foreach ($saved as $x) { $ins->execute([$id, $x['name'], $x['path'], $x['name'], $x['size'], $uid]); $newIds[] = (int)$db->lastInsertId(); }
            $db->commit();
        } elseif ($type === 'meeting') {
            require_once __DIR__ . '/meeting_lib.php';
            $st = $db->prepare("SELECT meeting_id, subject FROM meeting_record WHERE meeting_id=? AND is_archive=1"); $st->execute([$id]);
            $m = $st->fetch(PDO::FETCH_ASSOC); if (!$m) throw new RuntimeException('找不到這筆歷史會議記錄（可能已被刪除）');
            $name = $m['subject']; $dir = meeting_attach_dir($db);
            foreach ($files as $f) $saved[] = ['path' => rtrim($dir, '\\/') . DIRECTORY_SEPARATOR . ai_move($f, $dir, 'm'), 'src' => $f];
            $db->beginTransaction();
            $ins = $db->prepare("INSERT INTO meeting_attach (meeting_id, file_name, original_name, attach_type, file_size, status, created_by, created_by_name) VALUES (?,?,?,?,?,'active',?,?)");
            foreach ($saved as $x) { $ins->execute([$id, basename($x['path']), $x['src']['name'], '歷史掃描檔', $x['src']['size'], $uid, '歷史檔案']); $newIds[] = (int)$db->lastInsertId(); }
            $db->commit();
        } else {
            $st = $db->prepare("SELECT * FROM as_doc_history_file WHERE id=?"); $st->execute([$id]);
            $h = $st->fetch(PDO::FETCH_ASSOC); if (!$h) throw new RuntimeException('找不到這筆 AS 文件歷史掃描檔（可能已被刪除）');
            $name = trim(($h['title'] ?: '') . ' ' . ($h['version_label'] ?: '')); $dir = ai_dir($db);
            foreach ($files as $f) $saved[] = ['path' => rtrim($dir, '\\/') . DIRECTORY_SEPARATOR . ai_move($f, $dir, 'h'), 'src' => $f];
            $gk = $h['group_key'] ?: substr(md5(uniqid('', true)), 0, 16);
            $db->beginTransaction();
            if (!$h['group_key']) $db->prepare("UPDATE as_doc_history_file SET group_key=? WHERE id=?")->execute([$gk, $id]);
            $mx = $db->prepare("SELECT COALESCE(MAX(sort_no), 0) FROM as_doc_history_file WHERE doc_id=? AND group_key=?"); $mx->execute([$h['doc_id'], $gk]);
            $no = (int)$mx->fetchColumn();
            $ins = $db->prepare("INSERT INTO as_doc_history_file (doc_id, version_label, file_date, title, group_key, sort_no, file_name, original_name, file_size, created_by, purpose, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW())");
            foreach ($saved as $x) { $ins->execute([$h['doc_id'], $h['version_label'], $h['file_date'], $h['title'], $gk, ++$no, basename($x['path']), $x['src']['name'], $x['src']['size'], $uid, $h['purpose']]); $newIds[] = (int)$db->lastInsertId(); }
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        foreach ($saved as $x) @unlink($x['path']);
        throw $e;
    }
    try { foreach ($newIds as $nid) ai_set_role($db, $type, $nid, $role, $parentId); } catch (Throwable $e) { error_log('[archive_import] role ' . $e->getMessage()); }
    try {
        $db->prepare("INSERT INTO audit_log (action_type,target_type,target_id,target_name,changes,user_id,operator) VALUES (?,?,?,?,?,?,?)")
           ->execute(['update', 'archive_' . $type, $id, mb_substr($name, 0, 190), '追加歷史檔案（' . ($role === 'main' ? '主檔案' : '附件') . '）' . count($files) . ' 個', $uid, $uname]);
    } catch (Throwable $e) { error_log('[archive_import] audit failed: ' . $e->getMessage()); }
    return ['count' => count($files), 'name' => $name];
}
