<?php
// party_doc_lib.php — 廠商／客戶「基本資料表」附件（主檔管理頁用，唯一實作）
// 檔案存放：eg_attach_dir()（預設 附件根\主檔基本資料表\廠商|客戶\），DB 只存檔名（鐵律5）。
require_once __DIR__ . '/attach_lib.php';

const PARTY_DOC_MAX = 20 * 1048576;
const PARTY_DOC_BAD_EXT = ['php','phtml','phar','exe','bat','cmd','com','js','vbs','ps1','sh','msi','dll','scr','htaccess'];

function party_doc_ensure(PDO $db): void {
    static $done = false;
    if ($done) return;
    $has = $db->query("SHOW TABLES LIKE 'party_basic_doc'")->fetchColumn();
    if (!$has && !$db->inTransaction()) {
        $db->exec("CREATE TABLE party_basic_doc (
            id INT AUTO_INCREMENT PRIMARY KEY,
            party_kind VARCHAR(10) NOT NULL,
            party_key VARCHAR(40) NOT NULL,
            stored_name VARCHAR(120) NOT NULL,
            orig_name VARCHAR(255) NOT NULL,
            file_size INT NOT NULL DEFAULT 0,
            note VARCHAR(200) NULL,
            uploaded_by VARCHAR(60) NULL,
            uploaded_at DATETIME NOT NULL,
            KEY idx_party (party_kind, party_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    $done = true;
}

function party_doc_kind_ok(string $k): bool { return $k === 'maker' || $k === 'customer'; }

function party_doc_dir(PDO $db, string $kind): string {
    return eg_attach_dir($db, 'party_doc_dir', '主檔基本資料表') . ($kind === 'maker' ? '廠商' : '客戶') . DIRECTORY_SEPARATOR;
}

/** 目前頁面這批代碼各有幾份基本資料表 → [key => count] */
function party_doc_counts(PDO $db, string $kind, array $keys): array {
    party_doc_ensure($db);
    $keys = array_values(array_unique(array_filter(array_map('strval', $keys), 'strlen')));
    if (!$keys) return [];
    $keys = array_slice($keys, 0, 300);
    $in = implode(',', array_fill(0, count($keys), '?'));
    $st = $db->prepare("SELECT party_key, COUNT(*) c FROM party_basic_doc WHERE party_kind=? AND party_key IN ($in) GROUP BY party_key");
    $st->execute(array_merge([$kind], $keys));
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['party_key']] = (int)$r['c'];
    return $out;
}

function party_doc_rows(PDO $db, string $kind, string $key): array {
    party_doc_ensure($db);
    $st = $db->prepare("SELECT id, orig_name, file_size, note, uploaded_by, uploaded_at FROM party_basic_doc WHERE party_kind=? AND party_key=? ORDER BY id DESC");
    $st->execute([$kind, $key]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** 回 [ok, message] */
function party_doc_upload(PDO $db, string $kind, string $key, array $file, string $note, string $by): array {
    if (!party_doc_kind_ok($kind) || $key === '') return [false, '參數錯誤'];
    if (!isset($file['tmp_name']) || ($file['error'] ?? 1) !== UPLOAD_ERR_OK) return [false, '檔案上傳失敗，請重新選擇'];
    if ($file['size'] > PARTY_DOC_MAX) return [false, '單檔不可超過 20MB'];
    $orig = basename((string)$file['name']);
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    if (in_array($ext, PARTY_DOC_BAD_EXT, true)) return [false, '不允許上傳此類型的檔案'];
    party_doc_ensure($db);
    $dir = party_doc_dir($db, $kind);
    if (!eg_attach_ensure_dir($dir)) return [false, '無法建立附件資料夾，請確認 NAS 連線'];
    $now = $db->query("SELECT DATE_FORMAT(NOW(),'%Y%m%d%H%i%s')")->fetchColumn();   // 時間取 DB 的（PHP 是 UTC）
    $stored = $now . '_' . bin2hex(random_bytes(4)) . ($ext !== '' ? '.' . $ext : '');
    if (!@move_uploaded_file($file['tmp_name'], $dir . $stored)) return [false, '檔案儲存失敗'];
    try {
        $st = $db->prepare("INSERT INTO party_basic_doc (party_kind,party_key,stored_name,orig_name,file_size,note,uploaded_by,uploaded_at) VALUES (?,?,?,?,?,?,?,NOW())");
        $st->execute([$kind, $key, $stored, mb_substr($orig, 0, 250), (int)$file['size'], mb_substr($note, 0, 200) ?: null, $by]);
    } catch (Throwable $e) {
        @unlink($dir . $stored);
        return [false, '寫入資料庫失敗'];
    }
    return [true, '已上傳'];
}

function party_doc_delete(PDO $db, string $kind, int $id): array {
    party_doc_ensure($db);
    $st = $db->prepare("SELECT * FROM party_basic_doc WHERE id=?");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r || $r['party_kind'] !== $kind) return [false, '找不到這份資料（可能已被刪除）'];
    $db->prepare("DELETE FROM party_basic_doc WHERE id=?")->execute([$id]);
    @unlink(party_doc_dir($db, $r['party_kind']) . $r['stored_name']);
    return [true, '已刪除'];
}

/** 串流下載／預覽；找不到回 false（呼叫端自己回錯誤） */
function party_doc_send(PDO $db, int $id, bool $download): bool {
    party_doc_ensure($db);
    $st = $db->prepare("SELECT * FROM party_basic_doc WHERE id=?");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return false;
    $path = party_doc_dir($db, $r['party_kind']) . $r['stored_name'];
    if (!is_file($path)) return false;
    $ext = strtolower(pathinfo($r['orig_name'], PATHINFO_EXTENSION));
    $mime = ['pdf'=>'application/pdf','png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','gif'=>'image/gif'][$ext] ?? 'application/octet-stream';
    if ($mime === 'application/octet-stream') $download = true;
    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . "; filename*=UTF-8''" . rawurlencode($r['orig_name']));
    header('Content-Length: ' . filesize($path));
    readfile($path);
    return true;
}
