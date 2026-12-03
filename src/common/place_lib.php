<?php
/**
 * 共用「地點選單」（會議紀錄、訪談記錄共用同一份）。
 * 地點在各單據上存的是名稱文字，所以「已被使用」＝任何一張單據、範本或常用設定的地點欄等於該名稱；
 * 使用中的地點不可改名、不可刪除（只能停用＝不再出現在新單），否則舊單據上的地點會對不起來。
 * 新增使用處時，把它加進 eg_place_usage_sources()。
 */

/** 使用地點名稱的欄位清單：[表, 欄位, 附加條件] */
function eg_place_usage_sources(PDO $db): array
{
    $src = [['meeting_record', 'location', ''], ['meeting_preset', 'location', ''], ['iv_record', 'place', 'is_deleted=0'], ['ia_case', 'end_meet_place', '']];
    foreach (['meeting_template', 'meeting_tpl'] as $t) {
        try { $db->query("SELECT location FROM `$t` LIMIT 0"); $src[] = [$t, 'location', '']; } catch (Throwable $e) {}
    }
    return $src;
}

function eg_place_ensure(PDO $db): void
{
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS eg_place (
            place_id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL,
            sort_order INT NOT NULL DEFAULT 0, is_active TINYINT NOT NULL DEFAULT 1,
            UNIQUE KEY uk_name (name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='共用地點選單（會議紀錄／訪談記錄）'");
        // 第一次建立時，把既有的地點（訪談地點選單、會議常用設定、舊單據上用過的）併進來
        if (!(int)$db->query("SELECT COUNT(*) FROM eg_place")->fetchColumn()) {
            $names = [];
            try { foreach ($db->query("SELECT name FROM iv_place ORDER BY sort_order, place_id")->fetchAll(PDO::FETCH_COLUMN) as $n) $names[trim((string)$n)] = 1; } catch (Throwable $e) {}
            foreach (eg_place_usage_sources($db) as [$t, $c, $w]) {
                try {
                    foreach ($db->query("SELECT DISTINCT TRIM(`$c`) FROM `$t` WHERE `$c` IS NOT NULL AND TRIM(`$c`)<>''" . ($w ? " AND $w" : '') . " ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN) as $n) $names[trim((string)$n)] = 1;
                } catch (Throwable $e) {}
            }
            $k = 0; $ins = $db->prepare("INSERT IGNORE INTO eg_place (name, sort_order) VALUES (?,?)");
            foreach (array_keys($names) as $n) { if ($n !== '' && mb_strlen($n) <= 100) $ins->execute([$n, (++$k) * 10]); }
        }
    } catch (Throwable $e) {}
}

/** 名稱被幾筆資料使用 */
function eg_place_usage(PDO $db, string $name): int
{
    $n = 0;
    foreach (eg_place_usage_sources($db) as [$t, $c, $w]) {
        try {
            $st = $db->prepare("SELECT COUNT(*) FROM `$t` WHERE `$c`=?" . ($w ? " AND $w" : ''));
            $st->execute([$name]);
            $n += (int)$st->fetchColumn();
        } catch (Throwable $e) {}
    }
    return $n;
}

function eg_place_list(PDO $db): array
{
    $rows = $db->query("SELECT place_id, name, is_active FROM eg_place ORDER BY sort_order, place_id")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) { $r['place_id'] = (int)$r['place_id']; $r['is_active'] = (int)$r['is_active']; $r['used'] = eg_place_usage($db, $r['name']); }
    return $rows;
}

/** 填單時新增一個（已存在就重新啟用）；回傳名稱 */
function eg_place_add(PDO $db, string $name): string
{
    $n = mb_substr(trim($name), 0, 100);
    if ($n === '') throw new RuntimeException('請輸入地點名稱');
    $st = $db->prepare("SELECT place_id FROM eg_place WHERE name=?"); $st->execute([$n]);
    if ($pid = (int)$st->fetchColumn()) { $db->prepare("UPDATE eg_place SET is_active=1 WHERE place_id=?")->execute([$pid]); return $n; }
    $mx = (int)$db->query("SELECT COALESCE(MAX(sort_order),0) FROM eg_place")->fetchColumn();
    $db->prepare("INSERT INTO eg_place (name, sort_order) VALUES (?,?)")->execute([$n, $mx + 10]);
    return $n;
}

/** 管理員整批維護：使用中的不可改名、不可刪除（後端強制，不只是畫面） */
function eg_place_save(PDO $db, array $rows): void
{
    $seen = []; $keep = [];
    foreach ($rows as $r) {
        $n = mb_substr(trim((string)($r['name'] ?? '')), 0, 100);
        if ($n === '') throw new RuntimeException('地點名稱不可空白');
        if (isset($seen[$n])) throw new RuntimeException('地點「' . $n . '」重複了');
        $seen[$n] = 1;
    }
    $old = [];
    foreach ($db->query("SELECT place_id, name FROM eg_place")->fetchAll(PDO::FETCH_ASSOC) as $o) $old[(int)$o['place_id']] = (string)$o['name'];
    $db->beginTransaction();
    try {
        foreach ($rows as $k => $r) {
            $n = mb_substr(trim((string)$r['name']), 0, 100); $pid = (int)($r['place_id'] ?? 0);
            $ac = array_key_exists('is_active', $r) && !$r['is_active'] ? 0 : 1;
            if ($pid && isset($old[$pid])) {
                if ($old[$pid] !== $n && eg_place_usage($db, $old[$pid]) > 0)
                    throw new RuntimeException('地點「' . $old[$pid] . '」已有單據使用，不可修改名稱（可以取消勾選＝停用）');
                $db->prepare("UPDATE eg_place SET name=?, is_active=?, sort_order=? WHERE place_id=?")->execute([$n, $ac, ($k + 1) * 10, $pid]);
            } else {
                $db->prepare("INSERT INTO eg_place (name, is_active, sort_order) VALUES (?,?,?) ON DUPLICATE KEY UPDATE is_active=VALUES(is_active), sort_order=VALUES(sort_order)")->execute([$n, $ac, ($k + 1) * 10]);
                $pid = (int)$db->query("SELECT place_id FROM eg_place WHERE name=" . $db->quote($n))->fetchColumn();
            }
            $keep[] = $pid;
        }
        foreach ($old as $pid => $nm) {
            if (in_array($pid, $keep, true)) continue;
            if (eg_place_usage($db, $nm) > 0) throw new RuntimeException('地點「' . $nm . '」已有單據使用，不可刪除（可以取消勾選＝停用）');
            $db->prepare("DELETE FROM eg_place WHERE place_id=?")->execute([$pid]);
        }
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
}
