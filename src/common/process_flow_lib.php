<?php
/**
 * 製程流程設定（PFD）唯一實作 —— PFMEA 與 CP 的共同上游
 *
 * 依「製程大類」（process_type）設定展開後有哪些站點、每個站點的細部作業步驟與屬性；
 * 「製程小類」（process_no）可另外設定，沒設定就沿用大類。
 * BOM 只寫大站點（客供料→齒研→包裝），展開在這一層做，不動 ERP／BOM／報工。
 *
 * OP 編號不存資料庫：一律依「整條製程鏈」展開時由 10 起、每列 +5 即時編，
 * 存下來的話不同料號的鏈一接起來就會撞號。
 */
if (!defined('PFD_LIB_LOADED')) {
define('PFD_LIB_LOADED', 1);

require_once __DIR__ . '/control_plan_lib.php';   // cp_perms()、cp_bom_processes()
require_once __DIR__ . '/pfmea_lib.php';          // pfmea_perms()

/** 站點屬性（可複選），順序即顯示順序 */
define('PFD_ATTRS', ['搬運', '檢驗', '加工', '儲存']);

function pfd_ensure_schema(PDO $db): void
{
    static $done = false;
    if ($done || $db->inTransaction()) return;   // DDL 會隱式 commit，不可在交易中執行
    $done = true;
    if (!$db->query("SHOW TABLES LIKE 'pfd_fixed'")->fetch()) {
        // 固定製程：BOM 不會出現、但每次展開都要排在包裝後的工序。其站點存在 pfd_step（type_id=0、process_no=-fixed_id）
        $db->exec("CREATE TABLE IF NOT EXISTS pfd_fixed (
            fixed_id INT AUTO_INCREMENT PRIMARY KEY,
            fixed_name VARCHAR(60) NOT NULL,
            UNIQUE KEY uk_name (fixed_name)
        ) DEFAULT CHARSET=utf8mb4 COMMENT='製程流程-固定製程(包裝後)'");
        $db->exec("INSERT IGNORE INTO pfd_fixed (fixed_name) VALUES ('出貨')");
    }
    if ($db->query("SHOW TABLES LIKE 'pfd_step'")->fetch()) {
        // MySQL 沒有 ADD COLUMN IF NOT EXISTS，先查再補
        if (!$db->query("SHOW COLUMNS FROM pfd_step LIKE 'attr_note'")->fetch()) {
            $db->exec("ALTER TABLE pfd_step ADD COLUMN attr_note VARCHAR(60) NOT NULL DEFAULT '' COMMENT '屬性備註(例:加工準備)' AFTER attrs");
        }
        $col = $db->query("SHOW COLUMNS FROM pfd_step LIKE 'step_desc'")->fetch(PDO::FETCH_ASSOC);
        if ($col && stripos($col['Type'], 'text') === false) {
            $db->exec("ALTER TABLE pfd_step MODIFY step_desc TEXT NULL COMMENT '細部作業步驟(一行一個)'");
        }
        return;
    }
    $db->exec("CREATE TABLE IF NOT EXISTS pfd_step (
        step_id INT AUTO_INCREMENT PRIMARY KEY,
        type_id INT NOT NULL COMMENT 'process_type.process_type_id',
        process_no INT NOT NULL DEFAULT 0 COMMENT '0=大類設定；>0=該小類自己的設定',
        seq INT NOT NULL DEFAULT 0,
        station_name VARCHAR(60) NOT NULL DEFAULT '' COMMENT '站點',
        step_desc TEXT NULL COMMENT '細部作業步驟(一行一個)',
        attrs VARCHAR(60) NOT NULL DEFAULT '' COMMENT '屬性(逗號分隔)',
        attr_note VARCHAR(60) NOT NULL DEFAULT '' COMMENT '屬性備註(例:加工準備)',
        modified_at DATETIME NULL, modified_by INT NULL, modified_by_name VARCHAR(50) NULL,
        KEY idx_node (type_id, process_no),
        KEY idx_proc (process_no)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='製程流程(PFD)-大類/小類展開的站點'");
}

/** 權限沿用 PFMEA 與管制計畫兩邊的角色（任一邊有就算），不另立一套角色 */
function pfd_perms(PDO $db): array
{
    $cp = cp_perms($db);
    $pf = pfmea_perms($db, pfmea_current_user($db));
    return [
        'view' => !empty($cp['view']) || !empty($pf['canView']),
        'edit' => !empty($cp['edit']) || !empty($pf['canEdit']),
    ];
}

/** 大類→小類樹，附各節點已設定的站點數 */
function pfd_tree(PDO $db): array
{
    $cnt = [];
    foreach ($db->query("SELECT type_id, process_no, COUNT(*) n FROM pfd_step GROUP BY type_id, process_no") as $r) {
        $cnt[(int)$r['process_no'] !== 0 ? 'p' . (int)$r['process_no'] : 't' . (int)$r['type_id']] = (int)$r['n'];
    }
    $subs = [];
    foreach ($db->query("SELECT ProcessNo, ProcessName, process_type_id FROM process_no ORDER BY ProcessNo") as $r) {
        $no = (int)$r['ProcessNo'];
        $subs[(int)$r['process_type_id']][] = ['process_no' => $no, 'name' => (string)$r['ProcessName'], 'n' => $cnt['p' . $no] ?? 0];
    }
    $out = [];
    $st = $db->query("SELECT process_type_id, process_type, is_active FROM process_type ORDER BY sort_order, process_type_id");
    foreach ($st as $r) {
        $id = (int)$r['process_type_id'];
        $list = $subs[$id] ?? [];
        $n = $cnt['t' . $id] ?? 0;
        // 停用的大類只在「已經有設定」時才列，避免設定過的內容看不到也刪不掉
        if (!(int)$r['is_active'] && !$n && !array_sum(array_column($list, 'n'))) continue;
        $out[] = ['type_id' => $id, 'name' => (string)$r['process_type'], 'n' => $n, 'subs' => $list];
    }
    return $out;
}

function pfd_process_info(PDO $db, int $processNo): ?array
{
    $st = $db->prepare("SELECT ProcessNo, ProcessName, process_type_id FROM process_no WHERE ProcessNo=?");
    $st->execute([$processNo]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** 細部作業步驟：一行一個；使用者自己打的項次（1. 2、3)）拿掉，編號一律由畫面與輸出端產生 */
function pfd_sub_steps(string $text): array
{
    $out = [];
    foreach (preg_split('/\R/u', $text) ?: [] as $line) {
        // 後面緊接數字的不當項次（例「3.5mm 倒角」）
        $line = trim(preg_replace('/^\s*\d{1,2}\s*[\.、．\)](?!\d)\s*/u', '', $line));
        if ($line !== '') $out[] = $line;
    }
    return $out;
}

/** 某節點「自己」設定的站點（不含沿用） */
function pfd_own_steps(PDO $db, int $typeId, int $processNo): array
{
    if ($processNo !== 0) {                       // 負數＝固定製程
        $st = $db->prepare("SELECT station_name, step_desc, attrs, attr_note FROM pfd_step WHERE process_no=? ORDER BY seq, step_id");
        $st->execute([$processNo]);
    } else {
        $st = $db->prepare("SELECT station_name, step_desc, attrs, attr_note FROM pfd_step WHERE type_id=? AND process_no=0 ORDER BY seq, step_id");
        $st->execute([$typeId]);
    }
    return array_map(function ($r) {
        $subs = pfd_sub_steps((string)$r['step_desc']);
        return ['station' => $r['station_name'], 'step' => implode("\n", $subs), 'subs' => $subs,
                'attrs' => $r['attrs'] === '' ? [] : explode(',', $r['attrs']), 'note' => $r['attr_note']];
    }, $st->fetchAll(PDO::FETCH_ASSOC));
}

/** 某製程小類實際會用到的站點：小類自己的 → 大類的 → 無 */
function pfd_steps_for_process(PDO $db, int $processNo): array
{
    $info = pfd_process_info($db, $processNo);
    if (!$info) return ['source' => 'none', 'steps' => [], 'name' => ''];
    $name = (string)$info['ProcessName'];
    $own = pfd_own_steps($db, (int)$info['process_type_id'], $processNo);
    if ($own) return ['source' => 'sub', 'steps' => $own, 'name' => $name];
    $type = pfd_own_steps($db, (int)$info['process_type_id'], 0);
    return ['source' => $type ? 'type' : 'none', 'steps' => $type, 'name' => $name];
}

/**
 * 依製程順序展開整條鏈並編 OP 號。
 * 沒設定過的製程保留一列（站點＝製程名稱），讓 OP 編號在 PFMEA 與 CP 之間維持一致。
 */
function pfd_expand(PDO $db, array $processNos): array
{
    $blank = function (string $name) { return [['station' => $name, 'step' => '', 'subs' => [], 'attrs' => [], 'note' => '']]; };
    $chain = [];
    foreach ($processNos as $no) {
        $no = (int)$no;
        if ($no <= 0) continue;
        $r = pfd_steps_for_process($db, $no);
        $steps = $r['steps'] ?: $blank($r['name'] !== '' ? $r['name'] : ('製程 ' . $no));
        $chain[] = ['process_no' => $no, 'process_name' => $r['name'], 'source' => $r['source'], 'steps' => $steps];
    }
    if (!$chain) return [];

    // 固定製程插在最後一道包裝之後；這條鏈沒有包裝就排在最後
    $pack = pk_packing_process_nos($db);
    $at = count($chain);
    foreach ($chain as $i => $c) if (in_array($c['process_no'], $pack, true)) $at = $i + 1;
    $fixed = [];
    foreach (pfd_fixed_list($db) as $f) {
        $steps = pfd_own_steps($db, 0, -$f['fixed_id']);
        $fixed[] = ['process_no' => -$f['fixed_id'], 'process_name' => $f['name'], 'source' => 'fixed',
                    'steps' => $steps ?: $blank($f['name'])];
    }
    array_splice($chain, $at, 0, $fixed);

    $op = 10;
    foreach ($chain as &$c) {
        foreach ($c['steps'] as &$s) { $s['op'] = 'OP' . $op; $op += 5; }
        unset($s);
    }
    unset($c);
    return $chain;
}

function pfd_fixed_list(PDO $db): array
{
    $cnt = $db->query("SELECT -process_no, COUNT(*) FROM pfd_step WHERE process_no<0 GROUP BY process_no")->fetchAll(PDO::FETCH_KEY_PAIR);
    $out = [];
    foreach ($db->query("SELECT fixed_id, fixed_name FROM pfd_fixed ORDER BY fixed_id") as $r) {
        $id = (int)$r['fixed_id'];
        $out[] = ['fixed_id' => $id, 'name' => (string)$r['fixed_name'], 'n' => (int)($cnt[$id] ?? 0)];
    }
    return $out;
}

/** 新增($id=0)、改名、或刪除($name='' 時刪除，連同站點)固定製程 */
function pfd_fixed_save(PDO $db, int $id, string $name): array
{
    $name = trim($name);
    if ($name === '') {
        if ($id <= 0) return ['ok' => false, 'msg' => '請輸入固定製程名稱'];
        $db->beginTransaction();
        $db->prepare("DELETE FROM pfd_step WHERE process_no=?")->execute([-$id]);
        $db->prepare("DELETE FROM pfd_fixed WHERE fixed_id=?")->execute([$id]);
        $db->commit();
        return ['ok' => true, 'fixed_id' => 0];
    }
    if (mb_strlen($name) > 60) return ['ok' => false, 'msg' => '名稱最多 60 字'];
    $st = $db->prepare("SELECT 1 FROM pfd_fixed WHERE fixed_name=? AND fixed_id<>?");
    $st->execute([$name, $id]);
    if ($st->fetchColumn()) return ['ok' => false, 'msg' => '已經有同名的固定製程'];
    if ($id > 0) $db->prepare("UPDATE pfd_fixed SET fixed_name=? WHERE fixed_id=?")->execute([$name, $id]);
    else { $db->prepare("INSERT INTO pfd_fixed (fixed_name) VALUES (?)")->execute([$name]); $id = (int)$db->lastInsertId(); }
    return ['ok' => true, 'fixed_id' => $id];
}

/**
 * 料號最近一張製令的製程鏈。
 * bom.d_id 是料號「文字」、bom.d_setting_id 才是主檔主鍵（多數為 NULL），
 * 所以先比主鍵，比不到才用料號文字＋客戶名稱。
 */
function pfd_part_chain(PDO $db, int $partDId, string $partNo = '', string $customer = ''): array
{
    $partNo = trim($partNo);
    $customer = trim($customer);
    $find = function (string $where, array $args) use ($db) {
        // 製令編號本身帶開立日（B-民國年MMDD流水），字串倒序即最新
        $st = $db->prepare("SELECT b.bom FROM bom b WHERE $where AND EXISTS(SELECT 1 FROM bom_ing i WHERE i.bom=b.bom AND i.process_no IS NOT NULL) ORDER BY b.bom DESC LIMIT 1");
        $st->execute($args);
        return (string)($st->fetchColumn() ?: '');
    };
    $bom = '';
    $by = '';
    if ($partDId > 0 && ($bom = $find('b.d_setting_id=?', [$partDId])) !== '') $by = '料號主鍵';
    if ($bom === '' && $partNo !== '' && $customer !== '' && ($bom = $find('b.d_id=? AND b.Client_Name LIKE ?', [$partNo, "%$customer%"])) !== '') $by = '料號文字＋客戶';
    if ($bom === '' && $partNo !== '' && $customer === '' && ($bom = $find('b.d_id=?', [$partNo])) !== '') $by = '料號文字';
    if ($bom === '') return ['bom' => '', 'match_by' => '', 'process_nos' => []];
    $nos = [];
    foreach (cp_bom_processes($db, $bom) as $p) if ($p['process_no']) $nos[] = (int)$p['process_no'];
    return ['bom' => $bom, 'match_by' => $by, 'process_nos' => $nos];
}

/** 整個節點覆蓋存檔；$rows 為空＝清掉這個節點的設定（小類回到沿用大類） */
function pfd_save_node(PDO $db, int $typeId, int $processNo, array $rows, int $uid, string $uname): array
{
    if ($processNo < 0) {
        $st = $db->prepare("SELECT 1 FROM pfd_fixed WHERE fixed_id=?");
        $st->execute([-$processNo]);
        if (!$st->fetchColumn()) return ['ok' => false, 'msg' => '找不到這個固定製程'];
        $typeId = 0;
    } elseif ($processNo > 0) {
        $info = pfd_process_info($db, $processNo);
        if (!$info) return ['ok' => false, 'msg' => '找不到這個製程小類'];
        $typeId = (int)$info['process_type_id'];
    } else {
        $st = $db->prepare("SELECT 1 FROM process_type WHERE process_type_id=?");
        $st->execute([$typeId]);
        if (!$st->fetchColumn()) return ['ok' => false, 'msg' => '找不到這個製程大類'];
    }
    $clean = [];
    foreach (array_values($rows) as $i => $r) {
        $station = trim((string)($r['station'] ?? ''));
        $subs = pfd_sub_steps((string)($r['step'] ?? ''));
        $step = implode("\n", $subs);
        foreach ($subs as $s) {
            if (mb_strlen($s) > 100) return ['ok' => false, 'msg' => '第 ' . ($i + 1) . ' 列：每個細部作業步驟最多 100 字'];
        }
        $attrs = array_values(array_intersect(PFD_ATTRS, (array)($r['attrs'] ?? [])));
        $note = trim((string)($r['note'] ?? ''));
        if ($station === '' && $step === '' && !$attrs && $note === '') continue;          // 整列空白不存
        $line = '第 ' . ($i + 1) . ' 列：';
        if ($station === '') return ['ok' => false, 'msg' => $line . '請填站點名稱'];
        if (!$attrs) return ['ok' => false, 'msg' => $line . '請至少勾一個屬性'];
        if (mb_strlen($station) > 60 || mb_strlen($note) > 60) return ['ok' => false, 'msg' => $line . '文字過長（站點名稱 60 字、屬性備註 60 字）'];
        $clean[] = [$station, $step, implode(',', $attrs), $note];
    }
    $db->beginTransaction();
    try {
        if ($processNo !== 0) $db->prepare("DELETE FROM pfd_step WHERE process_no=?")->execute([$processNo]);
        else $db->prepare("DELETE FROM pfd_step WHERE type_id=? AND process_no=0")->execute([$typeId]);
        $ins = $db->prepare("INSERT INTO pfd_step (type_id, process_no, seq, station_name, step_desc, attrs, attr_note, modified_at, modified_by, modified_by_name) VALUES (?,?,?,?,?,?,?,NOW(),?,?)");
        foreach ($clean as $i => $c) $ins->execute([$typeId, $processNo, $i + 1, $c[0], $c[1], $c[2], $c[3], $uid, $uname]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        return ['ok' => false, 'msg' => '儲存失敗：' . $e->getMessage()];
    }
    return ['ok' => true, 'count' => count($clean)];
}

/**
 * 依某製程小類實際適用的站點，建一份「製造製程說明書」草稿（通用 SOP）。
 * 建檔一律走 sopsip_lib（權限、重複判定、版次、項次編號都是那邊的規則）。
 */
function pfd_create_sop(PDO $db, int $processNo, int $uid): array
{
    require_once __DIR__ . '/sopsip_lib.php';
    ss_ensure_schema($db);                       // DDL 要在交易外
    $P = ss_perms($db, $uid);
    if (!ss_perm_for_kind($P, 'process', 'edit')) return ['ok' => false, 'msg' => '您沒有建立 SOP 的權限'];
    // 負數＝固定製程（出貨等）：製程主檔沒有它，建一份不綁製程、以固定製程名稱命名的通用 SOP
    $fixedName = '';
    if ($processNo < 0) {
        $st = $db->prepare("SELECT fixed_name FROM pfd_fixed WHERE fixed_id=?");
        $st->execute([-$processNo]);
        $fixedName = (string)$st->fetchColumn();
        if ($fixedName === '') return ['ok' => false, 'msg' => '找不到這個固定製程'];
        $r = ['steps' => pfd_own_steps($db, 0, $processNo)];
        $st = $db->prepare("SELECT 1 FROM ss_doc WHERE is_deleted=0 AND kind='process' AND scope='general'
                              AND process_no IS NULL AND title=? LIMIT 1");
        $st->execute([$fixedName]);
        if ($st->fetchColumn()) return ['ok' => false, 'msg' => '已經有「' . $fixedName . '」的通用 SOP 了，請到 SOP／SIP 更新那一份'];
    } else {
        $r = pfd_steps_for_process($db, $processNo);
    }
    if (!$r['steps']) return ['ok' => false, 'msg' => '這個製程還沒有設定站點，請先設定並儲存'];

    $rows = array_map(function ($s) {
        $lines = [];
        foreach ($s['subs'] as $i => $t) $lines[] = ($i + 1) . '. ' . $t;
        return ['step_name' => $s['station'], 'step_text' => implode("\n", $lines),
                'note' => implode('／', $s['attrs']) . ($s['note'] !== '' ? '（' . $s['note'] . '）' : '')];
    }, $r['steps']);

    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        $in = ['kind' => 'process', 'scope' => 'general'];
        // 固定製程沒有製程編號，重複判定分不出彼此（上面已用名稱擋過），故略過
        $in += $fixedName !== '' ? ['title' => $fixedName, '_dup_ok' => true] : ['process_no' => $processNo];
        $docId = ss_doc_save($db, $in, $uid, (string)$P['name']);
        if ($fixedName !== '') $db->prepare("UPDATE ss_doc SET proc_name=? WHERE doc_id=?")->execute([$fixedName, $docId]);
        $today = (string)$db->query("SELECT CURDATE()")->fetchColumn();
        $verId = ss_ver_create($db, $docId, ['form_date' => $today], $uid);
        ss_steps_replace($db, $verId, $rows);
        $doc = ss_doc_get($db, $docId);
        if ($own) $db->commit();
    } catch (Throwable $e) {
        if ($own) $db->rollBack();
        return ['ok' => false, 'msg' => $e->getMessage()];
    }
    return ['ok' => true, 'doc_id' => $docId, 'ver_id' => $verId, 'title' => (string)$doc['title']];
}
}
