<?php
// party_note_attach_lib.php — 客戶「帳務備註」「出貨要求」附件（主檔管理頁用，唯一實作）
// 檔案存放：eg_attach_dir()（預設 附件根\主檔備註附件\），DB 只存檔名（鐵律5）。
// 新增客戶（尚未存檔）也可先上傳：status='temp'，客戶存檔時轉 active；逾期未轉正者懶惰清除。
require_once __DIR__ . '/attach_lib.php';

const PNA_MAX = 20 * 1048576;
const PNA_BAD_EXT = ['php','phtml','phar','exe','bat','cmd','com','js','vbs','ps1','sh','msi','dll','scr','htaccess'];
const PNA_IMG_EXT = ['png','jpg','jpeg','gif','webp','bmp'];

function pna_kind_ok(string $k): bool { return $k === 'billing' || $k === 'shipping'; }

function pna_ensure(PDO $db): void {
    static $done = false;
    if ($done) return;
    $has = $db->query("SHOW TABLES LIKE 'party_note_attach'")->fetchColumn();
    if (!$has && !$db->inTransaction()) {
        $db->exec("CREATE TABLE party_note_attach (
            id INT AUTO_INCREMENT PRIMARY KEY,
            customer_id VARCHAR(40) NOT NULL,
            field_kind VARCHAR(10) NOT NULL COMMENT 'billing=帳務備註 shipping=出貨要求',
            title VARCHAR(100) NULL COMMENT '附件名稱（使用者輸入）',
            stored_name VARCHAR(120) NOT NULL,
            orig_name VARCHAR(255) NOT NULL,
            file_size INT NOT NULL DEFAULT 0,
            status VARCHAR(10) NOT NULL DEFAULT 'active' COMMENT 'temp/active',
            uploaded_by VARCHAR(60) NULL,
            uploaded_at DATETIME NOT NULL,
            KEY idx_cust (customer_id, field_kind)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='客戶帳務備註／出貨要求附件'");
    }
    $done = true;
}

function pna_dir(PDO $db): string { return eg_attach_dir($db, 'party_note_attach_dir', '主檔備註附件'); }

function pna_rows(PDO $db, string $cid, string $kind): array {
    pna_ensure($db);
    try { $db->exec("DELETE FROM party_note_attach WHERE status='temp' AND uploaded_at < DATE_SUB(NOW(), INTERVAL 2 DAY)"); } catch (Throwable $e) {}
    $st = $db->prepare("SELECT id, title, orig_name, file_size, status, uploaded_by, uploaded_at FROM party_note_attach WHERE customer_id=? AND field_kind=? ORDER BY id");
    $st->execute([$cid, $kind]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) $r['is_img'] = in_array(strtolower(pathinfo($r['orig_name'], PATHINFO_EXTENSION)), PNA_IMG_EXT, true) ? 1 : 0;
    return $rows;
}

/** 客戶存檔成功後把暫存附件轉正 */
function pna_activate(PDO $db, string $cid): void {
    pna_ensure($db);
    $db->prepare("UPDATE party_note_attach SET status='active' WHERE customer_id=? AND status='temp'")->execute([$cid]);
}

/** 回 [ok, message] */
function pna_upload(PDO $db, string $cid, string $kind, array $file, string $title, bool $isNew, string $by): array {
    if ($cid === '' || !pna_kind_ok($kind)) return [false, '參數錯誤（請先填客戶代碼）'];
    if (!isset($file['tmp_name']) || ($file['error'] ?? 1) !== UPLOAD_ERR_OK) return [false, '檔案上傳失敗，請重新選擇'];
    if ($file['size'] > PNA_MAX) return [false, '單檔不可超過 20MB'];
    $orig = basename((string)$file['name']);
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    if (in_array($ext, PNA_BAD_EXT, true)) return [false, '不允許上傳此類型的檔案'];
    pna_ensure($db);
    $dir = pna_dir($db);
    if (!eg_attach_ensure_dir($dir)) return [false, '無法建立附件資料夾，請確認 NAS 連線'];
    $now = $db->query("SELECT DATE_FORMAT(NOW(),'%Y%m%d%H%i%s')")->fetchColumn();   // 時間取 DB 的（PHP 是 UTC）
    $stored = $now . '_' . bin2hex(random_bytes(4)) . ($ext !== '' ? '.' . $ext : '');
    if (!@move_uploaded_file($file['tmp_name'], $dir . $stored)) return [false, '檔案儲存失敗'];
    $title = mb_substr(trim($title), 0, 100);
    if ($title === '') $title = mb_substr(pathinfo($orig, PATHINFO_FILENAME), 0, 100);
    try {
        $db->prepare("INSERT INTO party_note_attach (customer_id,field_kind,title,stored_name,orig_name,file_size,status,uploaded_by,uploaded_at) VALUES (?,?,?,?,?,?,?,?,NOW())")
           ->execute([$cid, $kind, $title, $stored, mb_substr($orig, 0, 250), (int)$file['size'], $isNew ? 'temp' : 'active', $by]);
    } catch (Throwable $e) {
        @unlink($dir . $stored);
        return [false, '寫入資料庫失敗'];
    }
    return [true, '已上傳'];
}

function pna_rename(PDO $db, int $id, string $title): array {
    pna_ensure($db);
    $title = mb_substr(trim($title), 0, 100);
    if ($title === '') return [false, '附件名稱不可空白'];
    $st = $db->prepare("UPDATE party_note_attach SET title=? WHERE id=?");
    $st->execute([$title, $id]);
    return [true, '已更新'];
}

function pna_delete(PDO $db, int $id): array {
    pna_ensure($db);
    $st = $db->prepare("SELECT * FROM party_note_attach WHERE id=?");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return [false, '找不到這份附件（可能已被刪除）'];
    $db->prepare("DELETE FROM party_note_attach WHERE id=?")->execute([$id]);
    @unlink(pna_dir($db) . $r['stored_name']);
    return [true, '已刪除'];
}

/** 串流下載／預覽；找不到回 false */
function pna_send(PDO $db, int $id, bool $download): bool {
    pna_ensure($db);
    $st = $db->prepare("SELECT * FROM party_note_attach WHERE id=?");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return false;
    $path = pna_dir($db) . $r['stored_name'];
    if (!is_file($path)) return false;
    $ext = strtolower(pathinfo($r['orig_name'], PATHINFO_EXTENSION));
    $mime = ['pdf'=>'application/pdf','png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','gif'=>'image/gif','webp'=>'image/webp','bmp'=>'image/bmp'][$ext] ?? 'application/octet-stream';
    if ($mime === 'application/octet-stream') $download = true;
    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . "; filename*=UTF-8''" . rawurlencode($r['orig_name']));
    header('Content-Length: ' . filesize($path));
    readfile($path);
    return true;
}
