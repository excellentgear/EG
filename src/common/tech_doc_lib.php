<?php
/**
 * 技術文件（訂單追蹤工具列入口，2026-12-23）— 唯一實作
 * 設計上傳各式技術文件，#標籤（多組）＋大類分類，共用／私人兩種可見度。
 * 權限：全站管理員、設計部門（組織綁定 rd_dept，含子部門；未綁定則僅管理員）、或持角色功能碼 ot_tech_doc。
 * 可見度：public＝有權限者都看得到；private＝只有上傳者本人（管理員也不例外）。
 * 檔案放 NAS（attach_lib 根路徑\技術文件），DB 只存實體檔名。
 */
require_once __DIR__ . '/attach_lib.php';
require_once __DIR__ . '/org_role_lib.php';
require_once __DIR__ . '/role_features_helper.php';

function td_ensure(PDO $db): void {
    static $done = false; if ($done) return; $done = true;
    if (!$db->query("SHOW TABLES LIKE 'tech_doc'")->fetchColumn()) {
        $db->exec("CREATE TABLE IF NOT EXISTS tech_doc (
            id INT AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(200) NOT NULL,
            category VARCHAR(300) NOT NULL DEFAULT '' COMMENT '以 | 分隔的大類名稱（可多個）',
            tags VARCHAR(500) NOT NULL DEFAULT '' COMMENT '以 | 分隔的 #標籤（不含#）',
            visibility ENUM('public','private') NOT NULL DEFAULT 'public',
            orig_name VARCHAR(255) NOT NULL,
            stored_name VARCHAR(120) NOT NULL,
            file_size BIGINT NOT NULL DEFAULT 0,
            uploaded_by INT NOT NULL,
            uploaded_at DATETIME NOT NULL,
            modified_at DATETIME NULL,
            deleted_at DATETIME NULL,
            KEY k_cat (category(60)), KEY k_by (uploaded_by), KEY k_del (deleted_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } else {
        $len = (int)$db->query("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tech_doc' AND COLUMN_NAME='category'")->fetchColumn();
        if ($len > 0 && $len < 300) $db->exec("ALTER TABLE tech_doc MODIFY category VARCHAR(300) NOT NULL DEFAULT ''");
    }
    // 資料群組（資料夾）：群組本身是 is_group=1 的一列（沒有檔案），群組內的檔案以 parent_id 指向它
    if (!$db->query("SHOW COLUMNS FROM tech_doc LIKE 'parent_id'")->fetchColumn()) {
        $db->exec("ALTER TABLE tech_doc ADD COLUMN parent_id INT NULL DEFAULT NULL COMMENT '所屬資料群組（tech_doc.id）', ADD COLUMN is_group TINYINT NOT NULL DEFAULT 0 COMMENT '1＝資料群組（資料夾）', ADD KEY k_parent (parent_id)");
    }
    if (!$db->query("SHOW TABLES LIKE 'tech_doc_user'")->fetchColumn()) {
        // 個人自訂分類／標籤（疊加在別人上傳的共用文件上，只有本人看得到）
        $db->exec("CREATE TABLE IF NOT EXISTS tech_doc_user (
            doc_id INT NOT NULL, user_id INT NOT NULL,
            category VARCHAR(300) NOT NULL DEFAULT '', tags VARCHAR(500) NOT NULL DEFAULT '',
            PRIMARY KEY (doc_id, user_id), KEY k_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    if (!$db->query("SHOW TABLES LIKE 'tech_doc_pref'")->fetchColumn()) {
        $db->exec("CREATE TABLE IF NOT EXISTS tech_doc_pref (user_id INT NOT NULL PRIMARY KEY, open_mode VARCHAR(10) NOT NULL DEFAULT 'window') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    if (!$db->query("SHOW TABLES LIKE 'tech_doc_cat'")->fetchColumn()) {
        $db->exec("CREATE TABLE IF NOT EXISTS tech_doc_cat (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(60) NOT NULL,
            sort_order INT NOT NULL DEFAULT 0,
            owner_id INT NOT NULL DEFAULT 0 COMMENT '0＝共用；>0＝私人（建立者 user id，只有本人看得到）',
            UNIQUE KEY u_name_owner (name, owner_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // 既有文件用過的大類自動收進清單
        $db->exec("INSERT IGNORE INTO tech_doc_cat (name) SELECT DISTINCT category FROM tech_doc WHERE category<>'' AND category NOT LIKE '%|%' AND deleted_at IS NULL");
    } else if (!$db->query("SHOW COLUMNS FROM tech_doc_cat LIKE 'owner_id'")->fetchColumn()) {
        $db->exec("ALTER TABLE tech_doc_cat ADD COLUMN owner_id INT NOT NULL DEFAULT 0 COMMENT '0＝共用；>0＝私人（建立者 user id）'");
        $db->exec("ALTER TABLE tech_doc_cat DROP INDEX u_name, ADD UNIQUE KEY u_name_owner (name, owner_id)");
    }
}

/** 我自己加在別人文件上的標籤（供輸入提示） */
function td_my_tags(PDO $db, int $uid): array {
    $st = $db->prepare("SELECT tags FROM tech_doc_user WHERE user_id=? AND tags<>''");
    $st->execute([$uid]);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $s) foreach (explode('|', $s) as $t) $o[$t] = 1;
    return array_keys($o);
}
function td_pref_get(PDO $db, int $uid): string {
    try {
        $st = $db->prepare("SELECT open_mode FROM tech_doc_pref WHERE user_id=?");
        $st->execute([$uid]);
        $v = $st->fetchColumn();
        return $v === 'modal' ? 'modal' : 'window';
    } catch (Throwable $e) { return 'window'; }
}
function td_pref_set(PDO $db, int $uid, string $mode): void {
    $mode = $mode === 'modal' ? 'modal' : 'window';
    $db->prepare("INSERT INTO tech_doc_pref (user_id, open_mode) VALUES (?,?) ON DUPLICATE KEY UPDATE open_mode=VALUES(open_mode)")->execute([$uid, $mode]);
}

/** 大類字串（| 分隔）→ 只保留「共用或本人私人」大類清單內存在的名稱（去重），回傳 | 分隔字串 */
function td_cats_clean(PDO $db, $s, int $uid): string {
    $want = array_filter(array_map('trim', explode('|', str_replace(['，', ',', '、'], '|', (string)$s))), 'strlen');
    if (!$want) return '';
    $st = $db->prepare("SELECT name FROM tech_doc_cat WHERE owner_id IN (0,?)"); $st->execute([$uid]); $ok = $st->fetchAll(PDO::FETCH_COLUMN);
    $out = [];
    foreach ($want as $w) if (in_array($w, $ok, true) && !in_array($w, $out, true)) $out[] = $w;
    return implode('|', $out);
}

function td_is_admin(array $feat): bool { return in_array('all', $feat, true); }

function td_can_use(PDO $db, int $uid, ?array $feat = null): bool {
    if ($uid <= 0) return false;
    $feat = $feat ?? rf_load_user_features_all($db, $uid);
    if (td_is_admin($feat) || in_array('ot_tech_doc', $feat, true)) return true;
    try {
        $ids = eg_org_dept_ids($db, 'rd_dept');
        if (!$ids) return false;
        $st = $db->prepare("SELECT department_id FROM user_department_position_map WHERE user_id=?");
        $st->execute([$uid]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $d) if (in_array((int)$d, $ids, true)) return true;
    } catch (Throwable $e) {}
    return false;
}

/** 標籤字串 → 正規化陣列（去 #、去重、最多 20 組、每組 30 字） */
function td_tags_parse($s): array {
    $parts = preg_split('/[\s,，、|#]+/u', (string)$s, -1, PREG_SPLIT_NO_EMPTY);
    $out = [];
    foreach ($parts as $p) {
        $p = mb_substr(trim($p), 0, 30);
        if ($p !== '' && !in_array($p, $out, true)) $out[] = $p;
        if (count($out) >= 20) break;
    }
    return $out;
}

function td_dir(PDO $db): string {
    $d = eg_attach_dir($db, 'tech_doc_dir', '技術文件');
    eg_attach_ensure_dir($d);
    return $d;
}

/** 3D 檔：瀏覽器內建檢視器（o3dv）可直接讀的格式 */
function td_3d_native(): array { return ['stp','step','stl','obj','igs','iges']; }
/** 3D 檔：要先在伺服器轉成 STEP 才能檢視（沿用 inventor_preview_lib） */
function td_3d_convert(): array { return ['ipt','x_t']; }
/** 2D 工程圖：原檔保留，另轉 PDF 給預覽用（DWG＝AutoCAD、IDW＝Inventor） */
function td_2d_cad(): array { return ['dwg','idw']; }
function td_is_3d(string $ext): bool { $e = strtolower($ext); return in_array($e, td_3d_native(), true) || in_array($e, td_3d_convert(), true); }

/** 取一筆「這個人看得到」的文件（含資料群組）；看不到或不存在回 null */
function td_fetch_visible(PDO $db, int $uid, int $id): ?array {
    $st = $db->prepare("SELECT * FROM tech_doc WHERE id=? AND deleted_at IS NULL");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r || ($r['visibility'] === 'private' && (int)$r['uploaded_by'] !== $uid)) return null;
    return $r;
}

/** 不可上傳的可執行／腳本副檔名 */
function td_ext_blocked(string $ext): bool {
    return in_array(strtolower($ext), ['php','phtml','php3','php4','php5','phar','exe','bat','cmd','com','js','vbs','ps1','sh','msi','dll','htaccess','html','htm','svg'], true);
}
