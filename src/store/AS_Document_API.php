<?php
if (!defined('RF_PR_JOIN_COND')) define('RF_PR_JOIN_COND', '((pr.position_id = m.position_id AND (pr.department_id = 0 OR pr.department_id = m.department_id)) OR (pr.position_id = 0 AND pr.department_id = m.department_id))');   // 部門＋職稱／部門全員(position_id=0) 的 JOIN 條件（唯一定義，見 role_features_helper.php）
/**
 * AS9100 文件管理 API
 * 路徑合規（CLAUDE.md 鐵律5）：DB 只存 file_name，完整路徑一律於讀取時以
 *   system_settings.as_doc_nas_dir（根）＋ 子資料夾（docs/{doc_id}）現場組出。
 */
header('Content-Type: application/json; charset=utf-8');

$document_root = $_SERVER['DOCUMENT_ROOT'];
session_start();
require_once __DIR__ . '/../common/api_guard.php';   // 在職狀態守門（離職/留停者一律 403）
include_once $document_root . '/EGsystem/src/common/_config.php';
include_once $document_root . '/EGsystem/src/common/DBConnection.php';
include_once $document_root . '/EGsystem/src/common/asdoc_lib.php';
// 填寫紀錄彙整（紙本上傳＋表單簽核案件＋審核表單＋既有電子化模組）：唯一實作，禁止在本檔再寫一份
include_once $document_root . '/EGsystem/src/common/asdoc_record_lib.php';
// 表單簽核案件導入（同一份文件不用上傳兩次）：只用到查詢與路徑函式，不碰簽核流程
include_once $document_root . '/EGsystem/src/common/form_signer_lib.php';
include_once $document_root . '/EGsystem/src/common/attach_lib.php';
include_once $document_root . '/EGsystem/src/common/date_fmt_lib.php';
// 文件備註（富文字）：存檔前一律過共用清洗器，禁止各頁自刻白名單
include_once $document_root . '/EGsystem/src/common/richtext_lib.php';

$db_connection = new DBConnection();
$db = $db_connection->getPDO();

$currentUserName = $_SESSION['userName'] ?? '';
$currentUserId   = 0;
if ($currentUserName !== '') {
    $st = $db->prepare("SELECT id FROM user WHERE user_uname = ?");
    $st->execute([$currentUserName]);
    $currentUserId = (int)($st->fetchColumn() ?: 0);
}
$currentCname = '';
if ($currentUserId) {
    $st = $db->prepare("SELECT user_cname FROM user WHERE id = ?");
    $st->execute([$currentUserId]);
    $currentCname = (string)($st->fetchColumn() ?: $currentUserName);
}

// ── 權限（依 user_permissions.php 規則：頁面 ACRUD 矩陣 OR as_doc 模組角色，含職稱指派）──
include_once $document_root . '/EGsystem/src/common/role_features_helper.php';

// 職稱為主、個人優先：個人在 as_doc 有指派角色→以個人為準；否則套用職稱指派；管理員(all)恆有效
$asFeatures    = $currentUserId ? rf_load_user_features_override($db, $currentUserId, 'as_doc') : [];
$asIsRoleAdmin = in_array('all', $asFeatures, true);

/** 頁面 ACRUD 字串（user_permissions.php 權限矩陣：page scope 優先、group scope 備援）
 *  唯一實作已移到 asdoc_lib.php 的 eg_asdoc_page_perm()——別的模組（審核表單的填寫紀錄預覽）也要判斷
 *  「這個人有沒有 AS 文件檢閱權」，兩邊各抄一份遲早走鐘（鐵律4）。這裡保留同名函式只是不動既有呼叫端。 */
function asPagePerm(PDO $db, int $uid): string {
    return eg_asdoc_page_perm($db, $uid);
}
$asPagePerm = $currentUserId ? asPagePerm($db, $currentUserId) : '';

// 免附件補登（asdoc_no_attach）：僅認「明確勾選的功能碼」，管理員不自動豁免——
// 避免正式運作時「改版必附申請單」管控被默默弱化；補舊資料時把角色勾給自己，用完移除。
$asNoAttach = in_array('asdoc_no_attach', $asFeatures, true);
// 新增電子文件（asdoc_create_online，2026-09-24 新增）：AS9100文件管理頁的「新增電子文件」
// 按鈕，一次建立完全沒有紙本/檔案的一階或二階文件，直接進線上版編輯器。跟 asdoc_no_attach
// 不同的是：這是 AS_FEATURES 裡本來就會走 admin 自動豁免的一般能力（見 eg_asdoc_can_with），
// 不是「補舊資料才臨時勾給自己」那種例外，管理員預設就用得到，一般角色要另外授權。
$asCreateOnline = $asIsRoleAdmin || in_array('asdoc_create_online', $asFeatures, true);

/** 能力判斷：view/create/update/delete 走「頁面ACRUD OR 角色功能碼」；settings/edit_online 只認 A 或對應功能碼 */
function asCan(string $what): bool {
    global $asFeatures, $asIsRoleAdmin, $asPagePerm;
    return eg_asdoc_can_with($asFeatures, $asIsRoleAdmin, $asPagePerm, $what);
}

// ── 共用工具 ───────────────────────────────────────────────────────
function jout($arr){ echo json_encode($arr, JSON_UNESCAPED_UNICODE); exit; }

/** 全站管理員（uid 1 或持有 'all' 功能碼的角色；與 Roles_API 的 isAdmin 同一個判定） */
function asIsSiteAdmin(PDO $db, int $uid): bool {
    if ($uid <= 0) return false;
    if ($uid === 1) return true;
    $st = $db->prepare("SELECT 1 FROM user_roles ur JOIN role_features rf ON rf.role_id=ur.role_id WHERE ur.user_id=? AND rf.feature_code='all' LIMIT 1");
    $st->execute([$uid]);
    return (bool)$st->fetchColumn();
}
/** 全部在職的全站管理員 id（通知對象） */
function asSiteAdminIds(PDO $db): array {
    $ids = $db->query("SELECT DISTINCT ur.user_id FROM user_roles ur JOIN role_features rf ON rf.role_id=ur.role_id
                       JOIN `user` u ON u.id=ur.user_id WHERE rf.feature_code='all' AND (u.state IS NULL OR u.state<>0)")->fetchAll(PDO::FETCH_COLUMN);
    $ids = array_map('intval', $ids);
    $ids[] = 1;
    return array_values(array_unique($ids));
}
function asDelReqEnsure(PDO $db): void {
    static $done = false; if ($done) return; $done = true;
    $db->exec("CREATE TABLE IF NOT EXISTS as_doc_delete_req (
        id INT AUTO_INCREMENT PRIMARY KEY, doc_id INT NOT NULL, requested_by INT NOT NULL, requested_at DATETIME NOT NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'pending', decided_by INT NULL, decided_at DATETIME NULL,
        KEY idx_doc (doc_id, status)) DEFAULT CHARSET=utf8mb4");
}

/** 管理員（as_doc 管理者角色或頁面 A 權）——廢止文件的操作與檔案存取都以這個為界 */
/* 判定規則收斂進 asdoc_lib.php 的 eg_asdoc_is_admin_with()（唯一實作，2026-09-30）——
   AS 文件排程頁要判同一件事（誰能改更新頻率），兩邊各寫一次會出現
   「前端顯示按鈕、後端擋下」（違反鐵律8）。這裡仍用 request 內已算好的全域變數，不多查 DB。 */
function asIsAdmin(): bool {
    global $asIsRoleAdmin, $asPagePerm, $asFeatures;
    /* $asFeatures 一定要傳：asdoc_admin＝「本頁管理員」（ai-rules/26），
       使用者 2026-10-15 要求「AS負責人只能有一人，但可以有多個本頁管理員」。
       少傳這個參數，指派了本頁管理員的人還是打不開管理員功能。 */
    return eg_asdoc_is_admin_with((bool)$asIsRoleAdmin, (string)$asPagePerm, (array)$asFeatures);
}
/**
 * 版本檔案「雙版本」解析（使用者要求 2026-08-19）：
 *   file_name      ＝下載版（可修改的原檔，具下載權限者下載這個）
 *   view_file_name ＝檢視版（線上預覽用）
 * 只上傳其中一種時另一種自動退回同一個檔，所以呼叫端一律走這支，不要各自寫 ?: 判斷。
 * $want：'download'＝要可修改的原檔｜'view'＝要線上檢視的檔。回 [檔名, 顯示用原始名]；都沒有回 [null,null]。
 */
function asVerFile(array $v, string $want): array {
    $dl   = [$v['file_name']      ?? null, ($v['original_name']      ?? null) ?: ($v['file_name']      ?? null)];
    $view = [$v['view_file_name'] ?? null, ($v['view_original_name'] ?? null) ?: ($v['view_file_name'] ?? null)];
    $first  = ($want === 'view') ? $view : $dl;
    $second = ($want === 'view') ? $dl   : $view;
    if (!empty($first[0]))  return $first;
    if (!empty($second[0])) return $second;   // 只上傳一種＝兩邊都用它
    return [null, null];
}

/** 已廢止的文件：檔案一律只有管理員能開（線上預覽／下載／線上開檔都走這支擋） */
function asObsoleteBlocked(PDO $db, int $docId): bool {
    if (asIsAdmin()) return false;
    $st = $db->prepare("SELECT is_obsolete FROM as_document WHERE id=?");
    $st->execute([$docId]);
    return (int)$st->fetchColumn() === 1;
}

/** 版本號正規化：去空白＋英文一律轉大寫（a→A、a-1→A-1；數字與中文不受影響）。所有寫入版本號的入口統一套用。 */
function asNormVer($v): string { return mb_strtoupper(trim((string)$v), 'UTF-8'); }

function asGetSetting(PDO $db, string $key): string {
    try {
        $s = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $s->execute([$key]);
        $v = $s->fetchColumn();
        return ($v !== false && $v !== null) ? trim($v) : '';
    } catch (Exception $e) { return ''; }
}
/** 本公司全名（發票用）：唯一來源 customer_list.is_own_company=1，禁寫死（ai-rules/16 第一節） */
function asOwnCompanyName(PDO $db): string {
    try {
        $r = $db->query("SELECT customer_full, customer FROM customer_list WHERE is_own_company=1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($r) return trim($r['customer_full'] ?: $r['customer']);
    } catch (Exception $e) {}
    return '';
}
/** 結構總覽列印綁定的 AS 文件（未綁定回 null）；doc_no 已依 eg_asdoc_no() 規則附加版次（僅四階文件，見 ai-rules/16 第三節） */
function asTreeBoundDoc(PDO $db): ?array {
    $id = (int)asGetSetting($db, 'as_doc_tree_print_as_doc_id');
    if ($id <= 0) return null;
    $s = $db->prepare("SELECT id, doc_no, doc_name, current_version, doc_level FROM as_document WHERE id=? AND is_deleted=0");
    $s->execute([$id]);
    $r = $s->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    $r['doc_no'] = eg_asdoc_no($r);
    return $r;
}
/* ── 文件管制總覽表：列印排除項目 ──────────────────────────────────
 * 設定鍵 as_doc_tree_exclude_ids 只存「使用者實際勾選的那幾份」（CSV of doc id）；
 * 底下的子文件（表單）不逐一存，而是列印當下依 parent_doc_id 現場展開——
 * 這樣之後在被排除的程序書底下新增表單，也會自動跟著不印，不必回頭再勾一次。 */
function asTreeExcludeIds(PDO $db): array {
    $raw = asGetSetting($db, 'as_doc_tree_exclude_ids');
    return array_values(array_unique(array_filter(array_map('intval', explode(',', $raw)))));
}
/** 把勾選的排除項目展開成「含所有子孫」的 id 集合（回傳 id=>true） */
function asTreeExcludeExpand(PDO $db, array $ids): array {
    $out = [];
    foreach ($ids as $i) { $i = (int)$i; if ($i > 0) $out[$i] = true; }
    if (!$out) return $out;
    $kids = [];
    foreach ($db->query("SELECT id, parent_doc_id FROM as_document WHERE is_deleted=0")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $kids[(int)$r['parent_doc_id']][] = (int)$r['id'];
    }
    $stack = array_keys($out);
    while ($stack) {
        $cur = array_pop($stack);
        foreach ($kids[$cur] ?? [] as $c) { if (!isset($out[$c])) { $out[$c] = true; $stack[] = $c; } }
    }
    return $out;
}
/* ── 修改（製表）簽章人員任期 ──────────────────────────────────────
 * 文件管制總覽表各階的簽章日期＝該階最新修改日期，可能是好幾年前；
 * 那時的 AS 負責人不一定是現任（例：2026-07-13 交接），一律蓋現任＝簽章不實。
 * 故以任期表（誰、從哪天到哪天）依日期回推當時的負責人；任期內就算數（不再檢查在職／請假，
 * 使用者拍板：那天他本來就是負責人，事後離職不該讓舊表印不出章）。 */
/**
 * 文件備註欄（remark_html）ensure：舊環境還原資料庫後可能沒有這欄。
 * ⚠ 這是 DDL，在 transaction 裡執行會隱式 commit 導致外層 commit() 爆掉，
 *    所以呼叫端一律要在 beginTransaction() **之前** 呼叫（2026-08-21 已在別處踩過）。
 */
function asRemarkEnsure(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        if (!$db->query("SHOW COLUMNS FROM as_document LIKE 'remark_html'")->fetch()) {
            $db->exec("ALTER TABLE as_document ADD COLUMN remark_html TEXT NULL
                       COMMENT '文件備註（富文字HTML，管理員維護，僅畫面顯示不列印）' AFTER doc_name");
        }
    } catch (Exception $e) { /* 無權限改結構時不擋主流程，備註功能自然不出現 */ }
    // 英文名稱（+AS 可「名稱＋英文名稱」換行帶入）。MySQL 沒有 ADD COLUMN IF NOT EXISTS，先查再加
    try {
        if (!$db->query("SHOW COLUMNS FROM as_document LIKE 'doc_name_en'")->fetch()) {
            $db->exec("ALTER TABLE as_document ADD COLUMN doc_name_en VARCHAR(200) NULL
                       COMMENT '文件英文名稱' AFTER doc_name");
        }
    } catch (Exception $e) {}
}


/* AS 文件負責人任期：讀取的實作已收斂進共用庫 src/common/asdoc_editor_lib.php（鐵律4）——
   內部稽核要「AS 負責人自動具備稽核員資格、期間比照這裡的任期」，兩邊各查一次遲早走鐘。
   這裡只留薄包裝，既有呼叫端不必改；**寫入**仍只在本檔的 save_tree_editor_terms。 */
require_once __DIR__ . '/../common/asdoc_editor_lib.php';
function asEditorTermEnsure(PDO $db): void { eg_asdoc_editor_ensure($db); }
/** 任期清單（依起日排序；起日空者最前） */
function asEditorTerms(PDO $db): array { return eg_asdoc_editor_terms($db); }
/** 某日期當時的簽章人（沒有任期涵蓋該日＝回 null，由畫面手選遞補） */
function asEditorOfDate(array $terms, string $date): ?array {
    foreach (['owner','deputy'] as $role) foreach ($terms as $t) {   // 負責人優先，代理人遞補
        if (($t['role'] ?? 'owner') !== $role) continue;
        if ($t['start_date'] && $date < $t['start_date']) continue;
        if ($t['end_date']   && $date > $t['end_date'])   continue;
        if ($t['name'] === '') continue;
        return ['id'=>$t['user_id'], 'name'=>$t['name'], 'term_id'=>$t['id']];
    }
    return null;
}
/** 任期是唯一依據：今天涵蓋的負責人／代理人任期 → 同步到「儲存與負責人」的指定人員（今天沒有任期涵蓋者維持原設定） */
function asSyncOwnerFromTerms(PDO $db): void {
    $terms = asEditorTerms($db);
    $today = date('Y-m-d');
    $roleUids = [];
    foreach ([['owner','as_doc_owner_user_id'],['deputy','as_doc_deputy_user_id']] as [$role,$key]) {
        foreach ($terms as $t) {
            if (($t['role'] ?? 'owner') !== $role || $t['name'] === '') continue;
            if ($t['start_date'] && $today < $t['start_date']) continue;
            if ($t['end_date']   && $today > $t['end_date'])   continue;
            if ((string)asGetSetting($db,$key) !== (string)$t['user_id']) asSetSetting($db,$key,(string)$t['user_id']);
            $roleUids[] = (int)$t['user_id'];
            break;
        }
    }
    if ($roleUids) asSyncOwnerRole($db, $roleUids);   // 負責人＋代理人都持有「AS負責人」角色
}
/** 「AS負責人」角色（as_doc／asdoc_editor，只能一人）自動跟著今天有效的負責人任期：其他人移除、負責人補上，並留稽核紀錄 */
function asSyncOwnerRole(PDO $db, array $want): void {
    $want = array_values(array_unique(array_filter(array_map('intval', $want))));
    try {
        $s = $db->prepare("SELECT role_id, role_name FROM roles WHERE role_code='asdoc_editor' AND module='as_doc' LIMIT 1");
        $s->execute();
        $r = $s->fetch(PDO::FETCH_ASSOC);
        if (!$r || !$want) return;
        $rid = (int)$r['role_id'];
        $cur = array_map('intval', $db->query("SELECT user_id FROM user_roles WHERE role_id=$rid")->fetchAll(PDO::FETCH_COLUMN));
        $audit = $db->prepare("INSERT INTO audit_log (action_type,target_type,target_id,target_name,changes,user_id,operator) VALUES (?,?,?,?,?,?,?)");
        $nm = function($uid) use ($db) { $q=$db->prepare("SELECT user_cname FROM `user` WHERE id=?"); $q->execute([$uid]); return (string)$q->fetchColumn(); };
        foreach ($cur as $uid) {
            if (in_array($uid, $want, true)) continue;
            $db->prepare("DELETE FROM user_roles WHERE role_id=? AND user_id=?")->execute([$rid,$uid]);
            $audit->execute(['assign','rbac_user',(string)$uid,$nm($uid),json_encode([['field'=>'role','old'=>$r['role_name'],'new'=>null]],JSON_UNESCAPED_UNICODE),0,'AS負責人任期自動同步']);
        }
        foreach ($want as $ownerUid) if (!in_array($ownerUid, $cur, true)) {
            $db->prepare("INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (?,?)")->execute([$ownerUid,$rid]);
            $audit->execute(['assign','rbac_user',(string)$ownerUid,$nm($ownerUid),json_encode([['field'=>'role','old'=>null,'new'=>$r['role_name']]],JSON_UNESCAPED_UNICODE),0,'AS負責人任期自動同步']);
        }
    } catch (Throwable $e) { /* 角色同步失敗不擋任期儲存 */ }
}
/** 今天有效任期的顯示文字：部門 職稱 姓名（任期 起～迄）；沒有＝空字串 */
function asTermLabel(PDO $db, string $role): string {
    $today = date('Y-m-d');
    foreach (asEditorTerms($db) as $t) {
        if (($t['role'] ?? 'owner') !== $role || $t['name'] === '') continue;
        if ($t['start_date'] && $today < $t['start_date']) continue;
        if ($t['end_date']   && $today > $t['end_date'])   continue;
        require_once __DIR__ . '/../common/people_lib.php';
        $who = $t['name'];
        foreach (eg_people_list($db, ['all_posts'=>true]) as $p) {
            if ((int)$p['id'] === (int)$t['user_id'] && (!$t['dept_id'] || (int)($p['dept_id'] ?? 0) === (int)$t['dept_id'])) { $who = trim(($p['dept_name'] ?? '').' '.($p['position_name'] ?? '').' '.$p['user_cname']); break; }
        }
        $f = fn($d) => $d ? str_replace('-', '.', $d) : '';
        return $who.'　（任期 '.($f($t['start_date']) ?: '最早').' ～ '.($f($t['end_date']) ?: '至今').'）';
    }
    return '';
}
function asSetSetting(PDO $db, string $key, string $val): void {
    $db->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?,?)
                  ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
       ->execute([$key, $val]);
}
/** 品質記錄一覽表：移除已廢止的表單，回傳被移除的清單（doc_no/doc_name）。
 *  $ids＝只處理這幾份（廢止當下），null＝掃全部歷史殘留；$doDelete=false 只回傳不動資料。 */
function asQrPurgeObsolete(PDO $db, ?array $ids, bool $doDelete): array {
    if (!$doDelete) return [];
    $sql = "SELECT i.id AS item_id, d.doc_no, d.doc_name FROM as_quality_record_item i
            JOIN as_document d ON d.id=i.doc_id WHERE d.is_obsolete=1";
    $par = [];
    if ($ids !== null) {
        if (!$ids) return [];
        $sql .= ' AND i.doc_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        $par = array_values($ids);
    }
    $st = $db->prepare($sql . ' ORDER BY d.doc_no');
    $st->execute($par);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];
    $iids = array_map('intval', array_column($rows, 'item_id'));
    $db->exec('DELETE FROM as_quality_record_item WHERE id IN (' . implode(',', $iids) . ')');
    asQrPendingAdd($db, 'remove', $rows);
    return array_map(fn($r) => ['doc_no'=>$r['doc_no'], 'doc_name'=>$r['doc_name']], $rows);
}
/** 保存方式欄位（''＝套用預設年限／years＝指定年限／permanent＝永久保存／customer＝依客戶指定）；最短年限 3 年 */
const AS_QR_MIN_YEARS = 3;
function asQrEnsureCols(PDO $db): void {
    $has = $db->query("SHOW COLUMNS FROM as_quality_record_item LIKE 'retention_mode'")->fetch();
    if (!$has) $db->exec("ALTER TABLE as_quality_record_item ADD COLUMN retention_mode VARCHAR(10) NOT NULL DEFAULT '' AFTER retention_years");
}
/** 「一覽表內容變動、需重新列印」的待辦清單（存 system_settings，列印後由 qr_ack 清掉） */
function asQrPendingGet(PDO $db): array {
    $a = json_decode((string)asGetSetting($db, 'as_doc_qr_reprint'), true);
    return is_array($a) ? $a : [];
}
function asQrPendingAdd(PDO $db, string $type, array $rows): void {
    if (!$rows) return;
    $cur = asQrPendingGet($db);
    foreach ($rows as $r) $cur[] = ['t'=>$type, 'no'=>(string)$r['doc_no'], 'name'=>(string)$r['doc_name']];
    asSetSetting($db, 'as_doc_qr_reprint', json_encode($cur, JSON_UNESCAPED_UNICODE));
}
/** 一覽表要涵蓋所有（未刪除、未廢止的）表單：缺的自動補進去，並記入待重新列印。回傳新加入的清單。 */
function asQrSyncNew(PDO $db): array {
    $st = $db->query("SELECT d.id, d.doc_no, d.doc_name FROM as_document d
                      WHERE d.is_deleted=0 AND d.is_obsolete=0 AND (d.doc_type='表單' OR d.doc_level='四階')
                        AND d.id NOT IN (SELECT doc_id FROM as_quality_record_item) ORDER BY d.doc_no");
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];
    $mx = (int)$db->query("SELECT COALESCE(MAX(sort_order),-1) FROM as_quality_record_item")->fetchColumn();
    $ins = $db->prepare("INSERT INTO as_quality_record_item (doc_id, sort_order) VALUES (?,?)");
    foreach ($rows as $r) $ins->execute([(int)$r['id'], ++$mx]);
    asQrPendingAdd($db, 'add', $rows);
    return $rows;
}
/* 路徑規則已收斂進共用庫 src/common/asdoc_lib.php（鐵律4）——二階文件線上版要讀
   同一批 Word 原始檔做匯入，而本檔是 API（頂層有 session 與權限判定）不能被 include。
   這裡只留薄包裝，既有呼叫端不必改。 */
/** NAS 根路徑（去尾斜線）。此為唯一存 DB 的路徑資訊，其餘一律現場組。 */
function asDocRoot(PDO $db): string { return eg_asdoc_root($db); }
/** 某文件的實體資料夾＝根 / docs / {doc_id}（doc_id 為不可變主鍵，符合路徑規範） */
function asDocDir(PDO $db, int $docId): string { return eg_asdoc_doc_dir($db, $docId); }
/** 表單填寫紀錄的實體資料夾＝根 / records / {form_doc_id} */
function asRecordDir(PDO $db, int $docId): string {
    return asDocRoot($db) . DIRECTORY_SEPARATOR . 'records' . DIRECTORY_SEPARATOR . $docId;
}
function asTplDir(PDO $db): string {
    return asDocRoot($db) . DIRECTORY_SEPARATOR . '_template';
}
function asSafeExt(string $orig): ?string {
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    $blocked = ['php','php3','php4','php5','phtml','phar','exe','bat','sh','cmd','asp','aspx','jsp','py','rb','htaccess'];
    if ($ext === '' || in_array($ext, $blocked)) return null;
    return $ext;
}
function asMakeName(string $ext): string {
    return date('Ymd_His_') . bin2hex(random_bytes(4)) . '.' . $ext;
}

/**
 * 表單簽核案件導入：把已簽核完成案件的合成 PDF 複製一份到 AS 文件資料夾，回傳
 * ['file_name'=>存檔名, 'original_name'=>顯示名, 'case_id'=>來源案件id]，不合格直接 jout 中止。
 * 守門三條缺一不可：案件已完成、已產生 PDF、連結的正是這份 AS 文件——
 * 否則會把半成品或別份文件掛進 AS 文件版本裡。
 */
function asFsdImportFile(PDO $db, int $caseId, int $docId, string $destDir): array {
    $case = fsd_case_get($db, $caseId);
    if (!$case) jout(['status'=>'error','message'=>'找不到要導入的表單簽核案件']);
    if ((int)($case['link_as_doc_id'] ?? 0) !== $docId)
        jout(['status'=>'error','message'=>'該案件連結的不是這份 AS 文件，不可導入']);
    if (($case['status'] ?? '') !== 'approved')
        jout(['status'=>'error','message'=>'該案件尚未完成簽核，不可導入']);
    $src = trim((string)($case['export_pdf_name'] ?? ''));
    if ($src === '') jout(['status'=>'error','message'=>'該案件尚未產生合成 PDF，請先到表單簽核設計器開啟一次該案件']);
    $srcDir = eg_attach_dir($db, 'fsd_case_nas_dir', '表單簽核設計器-案件');
    $srcPath = rtrim($srcDir, '\\/') . DIRECTORY_SEPARATOR . $src;
    if (!is_file($srcPath)) jout(['status'=>'error','message'=>'找不到該案件的 PDF 實體檔，請先重新產生']);
    $name = asMakeName('pdf');
    if (!@copy($srcPath, rtrim($destDir, '\\/') . DIRECTORY_SEPARATOR . $name))
        jout(['status'=>'error','message'=>'導入寫入失敗（NAS 未連線？）']);
    // 顯示名比照案件下載檔名「案件名稱 業務日期.pdf」，版本清單看得出是哪一件（唯一實作在 form_signer_lib）
    return ['file_name'=>$name,
            'original_name'=>fsd_case_file_show_name($case),
            'case_id'=>$caseId,
            'src_pdf'=>$src];   // 來源合成 PDF 的檔名，供之後判斷這份複本是不是已經落後（自動同步用）
}
/** 串流下載/開啟一個實體檔案（$inline=true 時 PDF/圖片直接在瀏覽器開啟） */
function asStream(string $fullpath, string $downloadName, bool $inline = false): void {
    if (!is_file($fullpath)) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo '檔案不存在或 NAS 未連線'; exit; }
    $ext = strtolower(pathinfo($fullpath, PATHINFO_EXTENSION));
    $inlineTypes = ['pdf'=>'application/pdf','png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','gif'=>'image/gif','txt'=>'text/plain; charset=utf-8'];
    header_remove('Content-Type');
    if ($inline && isset($inlineTypes[$ext])) {
        header('Content-Type: ' . $inlineTypes[$ext]);
        header('Content-Disposition: inline; filename="' . rawurlencode($downloadName) . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
    } else {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . rawurlencode($downloadName) . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
    }
    header('Content-Length: ' . filesize($fullpath));
    readfile($fullpath);
    exit;
}

/**
 * Office 檔線上預覽：轉成 PDF 快取後回傳快取路徑（失敗回 null）。
 * 版本檔案不會變動（改版＝新檔），快取永久有效；共用 attachment_lib 的 LibreOffice 轉檔＋Chrome 備援。
 */
function asPreviewPdf(PDO $db, int $docId, string $fileName, ?string $dir = null): ?string {
    $dir = $dir ?? asDocDir($db, $docId);
    $src = $dir . DIRECTORY_SEPARATOR . $fileName;
    if (!is_file($src)) return null;
    $cache = $dir . DIRECTORY_SEPARATOR . 'preview_' . pathinfo($fileName, PATHINFO_FILENAME) . '.pdf';
    if (is_file($cache) && filesize($cache) > 0) return $cache;
    require_once __DIR__ . '/../common/attachment_lib.php';
    $tmpOut = rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'asdoc_prev_' . bin2hex(random_bytes(4));
    @mkdir($tmpOut, 0775, true);
    // NAS UNC 路徑 PhpSpreadsheet/soffice 會讀取失敗（2026-07-16 實測），一律先複製到本機暫存再轉檔
    $local = $tmpOut . DIRECTORY_SEPARATOR . $fileName;
    if (!@copy($src, $local)) { return null; }
    $pdf = eg_att_soffice_convert($local, $tmpOut);
    if (!$pdf) {
        $pdf = eg_att_fallback_convert($local, strtolower(pathinfo($fileName, PATHINFO_EXTENSION)), $tmpOut);
    }
    $ok = ($pdf && @copy($pdf, $cache));
    // 清本機暫存（盡力而為）
    @unlink($local); if ($pdf) @unlink($pdf); @rmdir($tmpOut);
    return $ok ? $cache : null;
}

/**
 * 版本號格式一致性檢查：新版本號需與此文件既有版本的「型式」一致。
 * 數字型（0.1 / 1.0 / 2.3.1）與英文字母型（A / B / C）不可混用；
 * 既有版本全為數字型 → 新版本必須是數字型，反之亦然（既有為空或混合型則不限制）。
 * $excludeVerId：修正現有版本號時排除自己。合法回 null，不合法回錯誤訊息。
 */
function asValidateVersionStyle(PDO $db, int $docId, string $newVersion, int $excludeVerId = 0): ?string {
    $st = $db->prepare("SELECT version FROM as_document_version WHERE doc_id=? AND id!=?");
    $st->execute([$docId, $excludeVerId]);
    // 表單首建可無版本號（空字串）——空版本不列入型式判斷
    $existing = array_values(array_filter($st->fetchAll(PDO::FETCH_COLUMN), fn($v) => trim((string)$v) !== ''));
    if (empty($existing)) return null;
    $isNum   = fn(string $v) => (bool)preg_match('/^\d+(\.\d+)*$/', trim($v));
    // 字母型兩種並行：A/B/C… 與 A-1/A-2…（字母加流水修訂號）
    $isAlpha = fn(string $v) => (bool)preg_match('/^[A-Za-z]+(-\d+)?$/', trim($v));
    $allNum   = count(array_filter($existing, $isNum))   === count($existing);
    $allAlpha = count(array_filter($existing, $isAlpha)) === count($existing);
    if ($allNum && !$isNum($newVersion))
        return "此文件版本號皆為數字型（如 " . implode('、', array_slice($existing, -3)) . "），新版本「{$newVersion}」格式不一致，請沿用數字型（如 " . end($existing) . " 之後的下一版）";
    if ($allAlpha && !$isAlpha($newVersion))
        return "此文件版本號皆為英文字母型（如 " . implode('、', array_slice($existing, -3)) . "），新版本「{$newVersion}」格式不一致，請沿用字母型";
    return null;
}

/**
 * 版本號大小比較：回 -1（$a 舊於 $b）／0（相同）／1（$a 新於 $b）；型式不同或無法比較回 null。
 * 數字型：各段依數值比較（1.10 > 1.2）；字母型：先比字母長度再字典序，同字母再比修訂號
 * （順序：A < A-1 < A-2 < B < B-1 < … < Z < AA）。改版檢查與「補舊版次」共用這支，避免兩套規則。
 *
 * 2026-10-01：實作搬進 asdoc_lib.php 的 eg_asdoc_ver_cmp()（唯一實作），本檔頂層有 session
 * 與權限判定不能被 include，規則留在這裡就只能在 doc_apply_lib.php 再抄一份（鐵律4）。
 * 內容一字未改，本函式保留為薄包裝供既有呼叫端沿用。
 */
function asVersionCmp(string $a, string $b): ?int { return eg_asdoc_ver_cmp($a, $b); }

/**
 * 版本號新舊比較：改版的新版本號必須「大於」此文件現行版本（B 版之後不可改成 A 版、1.2 之後不可改成 0.3）。
 * 型式不同或無法比較時回 null（交由型式一致性檢查把關）。合法回 null，不合法回錯誤訊息。
 * 註：要補「比目前版本舊」的歷史紀錄請走 add_old_versions_batch（補舊版次），不要放寬這支。
 */
function asValidateVersionOrder(string $current, string $newVersion): ?string {
    $current = trim($current); $newVersion = trim($newVersion);
    if ($current === '') return null;
    $c = asVersionCmp($newVersion, $current);
    if ($c === null || $c > 0) return null;
    if ($c === 0) return "新版本號 {$newVersion} 與目前版本 {$current} 相同"; // 理論上被重複檢查先擋，保險
    if (preg_match('/^\d+(\.\d+)*$/', $current))
        return "新版本號 {$newVersion} 比目前版本 {$current} 舊，改版版本號必須往後推進";
    return "新版本號 {$newVersion} 未比目前版本 {$current} 新，改版版本號必須往後推進（如 {$current} 之後可用下一字母或加修訂號，例：A→A-1→B）";
}

/**
 * 「$prefix-」底下還沒有人用的下一個 2 位序號（唯一實作，suggest_doc_no 與 renumber_suggest 共用）。
 * 只算**直屬**那一層（`$prefix-05` 算、`$prefix-05-01` 不算），否則母文件的下一號會被子表單的號碼帶走。
 * 刻意連**已刪除**的文件也一起算：軟刪除的文件還原回來時編號會撞在一起，那時已經來不及了。
 */
function asNextSeqUnder(PDO $db, string $prefix): string {
    $st = $db->prepare("SELECT doc_no FROM as_document WHERE doc_no LIKE ?");
    $st->execute([$prefix . '-%']);
    $max = 0;
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $no) {
        if (preg_match('/^' . preg_quote($prefix, '/') . '-(\d+)$/', (string)$no, $m)) $max = max($max, (int)$m[1]);
    }
    return str_pad((string)($max + 1), 2, '0', STR_PAD_LEFT);
}

/**
 * 換編號連動：把 $parentId 底下所有子孫文件的編號前綴，由「$oldNo-」改成「$newNo-」（遞迴）。
 * 只換「以舊母文件編號＋連字號」為開頭的子文件（如母 2-MM-01 → 子 2-MM-01-01）。回傳實際更新筆數。
 * $newDept 非 null 時：連同把換到編號的子文件所屬部門也改成 $newDept（換負責部門情境）。
 * 需在呼叫端的 transaction 內執行；碰到編號衝突丟 Exception 讓整批回滾。
 */
function asCascadeRenumber(PDO $db, int $parentId, string $oldNo, string $newNo, ?int $newDept = null): int {
    $st = $db->prepare("SELECT id, doc_no FROM as_document WHERE parent_doc_id=? AND is_deleted=0");
    $st->execute([$parentId]);
    $children = $st->fetchAll(PDO::FETCH_ASSOC);
    $cnt = 0;
    $updNo     = $db->prepare("UPDATE as_document SET doc_no=?, updated_at=NOW() WHERE id=?");
    $updNoDept = $db->prepare("UPDATE as_document SET doc_no=?, department_id=?, updated_at=NOW() WHERE id=?");
    $dupChk = $db->prepare("SELECT COUNT(*) FROM as_document WHERE doc_no=? AND is_deleted=0 AND id!=?");
    foreach ($children as $c) {
        $childOld = (string)$c['doc_no'];
        $childNew = $childOld;
        // 子編號＝舊母編號＋「-…」→ 換成新母編號＋「-…」；不符前綴者不動（仍遞迴其子孫）
        if (strpos($childOld, $oldNo . '-') === 0) {
            $childNew = $newNo . substr($childOld, strlen($oldNo));
            $dupChk->execute([$childNew, (int)$c['id']]);
            if ($dupChk->fetchColumn() > 0) throw new Exception("連動換編號衝突：{$childNew} 已被其他文件使用");
            if ($newDept !== null) $updNoDept->execute([$childNew, $newDept, (int)$c['id']]);
            else                   $updNo->execute([$childNew, (int)$c['id']]);
            $cnt++;
        }
        // 遞迴處理孫層（以「該子文件」的舊→新編號為前綴）
        $cnt += asCascadeRenumber($db, (int)$c['id'], $childOld, $childNew, $newDept);
    }
    return $cnt;
}

/** 母文件驗證：表單/四階/已刪除的文件不可作為母文件。合法回 null，不合法回錯誤訊息。 */
function asValidateParent(PDO $db, ?int $parentId): ?string {
    if ($parentId === null || $parentId <= 0) return null;
    $st = $db->prepare("SELECT doc_no, doc_type, doc_level, is_deleted FROM as_document WHERE id=?");
    $st->execute([$parentId]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) return '母文件不存在';
    if ((int)$p['is_deleted'] === 1) return '母文件已被刪除，不可選用';
    if (($p['doc_type'] ?? '') === '表單' || ($p['doc_level'] ?? '') === '四階') {
        return "「{$p['doc_no']}」是表單/四階文件，不可作為母文件（母文件應為程序書/標準書等上階文件）";
    }
    return null;
}

$action = $_REQUEST['action'] ?? '';

// 各 action 所需能力
// download 不在此表：於 case 內依 inline 分流（inline 預覽=view；下載原檔=update，「有修改權限的人才可下載」）
$asGate = [
    'list_tags'=>'view', 'meta'=>'view', 'list_documents'=>'view', 'get_document'=>'view',
    'suggest_doc_no'=>'view', 'hashtag_list'=>'view',
    'download_template'=>'update',
    'create_document'=>'create', 'create_documents_batch'=>'create',
    'add_version'=>'update', 'update_document_meta'=>'update',
    'fsd_import_list'=>'update',   // 改版時查「有哪些表單簽核案件可導入」，與 add_version 同一組權限
    'open_online'=>'edit_online',
    'delete_document'=>'delete', 'restore_document'=>'delete', 'delete_document_permanent'=>'delete',
    'delete_version_permanent'=>'delete',
    'add_tag'=>'settings', 'update_tag'=>'settings', 'delete_tag'=>'settings',
    'get_perms'=>'settings', 'save_perms'=>'settings',
    'get_settings'=>'settings', 'save_settings'=>'settings', 'upload_template'=>'settings',
    'tree_print_meta'=>'view', 'save_tree_as_doc'=>'settings', 'tree_signers'=>'view',
    'ref_pending_docs'=>'view',   // 哪些線上版文件的內文引用了「已改編號／改名／廢止」的 AS 文件、還沒確認
    'tree_web_pages'=>'view',   // 結構總覽「網頁」欄：哪些文件已經做成頁面（權限逐筆判定，見 case 內說明）
    'save_tree_exclude'=>'settings',   // 列印排除項目＝文管設定權限才能改（會影響正式文件內容）
    'save_tree_auto'=>'settings', 'tree_submit_approval'=>'update',
    'tree_editor_terms'=>'view', 'save_tree_editor_terms'=>'settings',
    // tree_approval_decide 於 case 內檢查（核准人本人／管理員），核准人不一定有 AS 文件角色
    'save_dept_codes'=>'settings',
    'form_records_list'=>'view', 'form_records_upload'=>'upload_record', 'form_record_delete'=>'delete',
    'set_linked_module'=>'settings',
    'doc_task_list'=>'view',        // 作業項目：看得到文件的人就看得到（內部稽核挑條文時要用）
    // save_doc_tasks 於 case 內另行檢查（僅限管理員）
    'phrase_add'=>'update', 'phrase_delete'=>'update',
    'version_attach_file'=>'update', 'docs_add_tags'=>'update',
    // 改編號的兩支唯讀端點：先過 update（改版權限），case 內再擋一次「必須是管理員」
    'renumber_meta'=>'update', 'renumber_suggest'=>'update',
    // save_doc_remark 於 case 內另行檢查（僅限管理員）
    // add_versions_batch 於 case 內另行檢查（僅限管理員）
    // form_record_download 於 case 內依 inline 分流（預覽=view / 原檔=download）
    // form_record_fsd_pdf 於 case 內檢查（view ＋「這件真的屬於這份文件」的歸屬驗證）
    'audit_rec_list'=>'view',
    // audit_rec_save_batch／audit_rec_delete 於 case 內另行檢查（僅限管理員，新增/修改/刪除稽核建議內容）
    'audit_rec_toggle'=>'view',   // 已處理／已複核 點檢，與 flow_issue_toggle 同一套UX，任何檢閱者皆可操作
];
if (!$currentUserId) {
    if ($action === 'download' || $action === 'download_template') { http_response_code(403); exit('尚未登入'); }
    jout(['status'=>'error','message'=>'尚未登入']);
}
if (isset($asGate[$action]) && !asCan($asGate[$action])) {
    if ($action === 'download' || $action === 'download_template') { http_response_code(403); header('Content-Type: text/plain; charset=utf-8'); exit('無權限'); }
    jout(['status'=>'error','message'=>'無權限執行此操作（請至權限設定頁指派 AS 文件管理角色或頁面權限）']);
}

try {
switch ($action) {

// ══════════════ 標籤 / 分類 ══════════════
case 'list_tags':
    $rows = $db->query("SELECT id,name,color,sort_order FROM as_doc_tag ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
    jout(['status'=>'success','data'=>$rows]);

case 'add_tag':
    $name = trim($_POST['name'] ?? '');
    $color = trim($_POST['color'] ?? '#1ABB9C');
    $sort = (int)($_POST['sort_order'] ?? 0);
    if ($name === '') jout(['status'=>'error','message'=>'標籤名稱不可為空']);
    $db->prepare("INSERT INTO as_doc_tag (name,color,sort_order) VALUES (?,?,?)")->execute([$name,$color,$sort]);
    jout(['status'=>'success','id'=>(int)$db->lastInsertId()]);

case 'update_tag':
    $id = (int)($_POST['id'] ?? 0);
    $name = trim($_POST['name'] ?? '');
    $color = trim($_POST['color'] ?? '#1ABB9C');
    $sort = (int)($_POST['sort_order'] ?? 0);
    if ($id<=0 || $name==='') jout(['status'=>'error','message'=>'資料不完整']);
    $db->prepare("UPDATE as_doc_tag SET name=?,color=?,sort_order=? WHERE id=?")->execute([$name,$color,$sort,$id]);
    jout(['status'=>'success']);

case 'delete_tag':
    $id = (int)($_POST['id'] ?? 0);
    if ($id<=0) jout(['status'=>'error','message'=>'無效 ID']);
    $db->prepare("DELETE FROM as_doc_tag_map WHERE tag_id=?")->execute([$id]);
    $db->prepare("DELETE FROM as_doc_tag WHERE id=?")->execute([$id]);
    jout(['status'=>'success']);

// ══════════════ 下拉選單資料 ══════════════
case 'meta':
    $depts = $db->query("SELECT id, name, level FROM department ORDER BY sort_order ASC, level, name")->fetchAll(PDO::FETCH_ASSOC);
    $deptCodes = $db->query("SELECT id, department_id, code, label FROM as_dept_code ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
    $poss  = $db->query("SELECT p.id,p.name,pl.level FROM position p LEFT JOIN position_level pl ON p.id=pl.position_id ORDER BY p.sort_order ASC, p.id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $tags  = $db->query("SELECT id,name,color FROM as_doc_tag ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $users = $db->query("SELECT id,user_cname FROM user WHERE state IN (1,90,99) OR state IS NULL ORDER BY user_cname")->fetchAll(PDO::FETCH_ASSOC);
    // 母文件候選：排除表單/四階（表單不可再當母文件）；帶 department_id 供前端自動帶入所屬部門
    $parents = $db->query("SELECT id, doc_no, doc_name, department_id FROM as_document
                           WHERE is_deleted=0 AND is_obsolete=0
                             AND COALESCE(doc_type,'') != '表單'
                             AND COALESCE(doc_level,'') != '四階'
                           ORDER BY doc_no")->fetchAll(PDO::FETCH_ASSOC);
    // 有文件的部門（供列表篩選下拉，只列出有資料者）
    $deptsWithDocs = $db->query("SELECT DISTINCT department_id FROM as_document WHERE is_deleted=0 AND department_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    // 制修訂頁次/摘要 常用文字
    $phrases = $db->query("SELECT id, field, phrase FROM as_doc_phrase ORDER BY field, sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
    // 有被指定為「負責課室」的部門（供清單篩選下拉，只列出真的有掛文件的）
    asFreqEnsure($db);
    $ownerDeptIds = $db->query("SELECT DISTINCT od.department_id FROM as_doc_owner_dept od
                                JOIN as_document d ON d.id=od.doc_id AND d.is_deleted=0")->fetchAll(PDO::FETCH_COLUMN);
    // 負責人／代理人「先選部門再選人員」用（一個職務一列，兼任者各部門都找得到）
    require_once __DIR__ . '/../common/people_lib.php';
    $people = [];
    foreach (eg_people_list($db, ['all_posts'=>true]) as $p) {
        $people[] = ['id'=>(int)$p['id'], 'user_cname'=>$p['user_cname'], 'dept_id'=>(int)($p['dept_id'] ?? 0),
                     'dept_name'=>$p['dept_name'] ?? '', 'position_name'=>$p['position_name'] ?? ''];
    }
    jout(['status'=>'success','people'=>$people,'departments'=>$depts,'dept_codes'=>$deptCodes,'depts_with_docs'=>array_map('intval',$deptsWithDocs),
          'owner_dept_ids'=>array_map('intval',$ownerDeptIds),
          'company_name'=>asOwnCompanyName($db),   // 列印大標題用（ai-rules/16，禁寫死）
          'positions'=>$poss,'tags'=>$tags,'users'=>$users,'parents'=>$parents,'phrases'=>$phrases]);

// ══════════════ 文件清單（搜尋 / 篩選） ══════════════
/**
 * 待確認的「內文引用變更」清單（as_doc_ref_change.status='pending'），依「要改的那份文件」分組。
 * 規則與偵測一律在 as_doc_ref_lib.php；這裡只把結果整理成管理頁橫幅要用的樣子。
 * 寫入點不在這裡（套用／略過都在線上版編輯器，會補制修訂紀錄）。
 */
case 'ref_pending_docs':
    require_once __DIR__ . '/../common/as_doc_ref_lib.php';
    adr_ensure_schema($db);
    $rows = [];
    try {
        $rows = $db->query("SELECT c.id, c.target_doc_id, c.target_version_id, c.src_doc_id, c.src_kind,
                                   c.src_old_no, c.src_new_no, c.src_old_name, c.src_new_name, c.src_note,
                                   c.hits, c.flows, c.src_date,
                                   t.doc_no AS t_no, t.doc_name AS t_name,
                                   s.doc_no AS s_no, s.doc_name AS s_name
                            FROM as_doc_ref_change c
                            JOIN as_document t ON t.id=c.target_doc_id AND t.is_deleted=0
                            LEFT JOIN as_document s ON s.id=c.src_doc_id
                            WHERE c.status='pending'
                            ORDER BY t.doc_no, c.id")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $rows = []; }
    $docs = [];
    foreach ($rows as $r) {
        $k = (int)$r['target_doc_id'];
        if (!isset($docs[$k])) {
            $docs[$k] = ['doc_id' => $k, 'doc_no' => (string)$r['t_no'], 'doc_name' => (string)$r['t_name'],
                         'version_id' => (int)$r['target_version_id'], 'items' => []];
        }
        $docs[$k]['items'][] = [
            'kind'     => (string)$r['src_kind'],            // renumber／rename／obsolete
            'old_no'   => (string)$r['src_old_no'],
            'new_no'   => (string)($r['src_new_no'] ?? ''),
            'old_name' => (string)($r['src_old_name'] ?? ''),
            'new_name' => (string)($r['src_new_name'] ?? ''),
            'src_no'   => (string)($r['s_no'] ?? ''),
            'src_name' => (string)($r['s_name'] ?? ''),
            'hits'     => (int)$r['hits'],
            'flows'    => (int)$r['flows'],
            'date'     => (string)($r['src_date'] ?? ''),
        ];
    }
    jout(['status' => 'success', 'docs' => array_values($docs), 'can_open' => asCan('edit_online') ? 1 : 0]);

case 'list_documents':
    asRemarkEnsure($db);              // remark_html 由下方 d.* 一併帶出
    asFreqEnsure($db);                // freq_* 同樣由 d.* 帶出；負責課室另外撈成陣列
    $kw    = trim($_GET['keyword'] ?? '');
    $level = trim($_GET['level'] ?? '');
    $dept  = trim($_GET['department_id'] ?? '');
    $tag   = (int)($_GET['tag_id'] ?? 0);
    $incDeleted = ($_GET['include_deleted'] ?? '0') === '1';
    // 廢止文件在主清單一律顯示（粉紅底標示）；結構總覽才會傳 0 把它排除掉
    $incObsolete = ($_GET['include_obsolete'] ?? '1') === '1';

    $where = [];
    $params = [];
    if (!$incDeleted)  $where[] = "d.is_deleted = 0";
    if (!$incObsolete) $where[] = "d.is_obsolete = 0";
    if ($kw !== '')   {
        // 搜尋範圍：文件編號/名稱＋底下紀錄(附件)的標題/備註（備註可打 #標籤 供搜尋）
        $where[] = "(d.doc_no LIKE ? OR d.doc_name LIKE ? OR d.doc_name_en LIKE ?
                     OR EXISTS (SELECT 1 FROM as_form_record fr2
                                WHERE fr2.form_doc_id = d.id AND fr2.is_deleted = 0
                                  AND (fr2.title LIKE ? OR fr2.note LIKE ?)))";
        $params[]="%$kw%"; $params[]="%$kw%"; $params[]="%$kw%"; $params[]="%$kw%"; $params[]="%$kw%";
    }
    if ($level!=='')  { $where[] = "d.doc_level = ?"; $params[]=$level; }
    if ($dept!=='')   { $where[] = "d.department_id = ?"; $params[]=(int)$dept; }
    if ($tag>0)       { $where[] = "d.id IN (SELECT doc_id FROM as_doc_tag_map WHERE tag_id = ?)"; $params[]=$tag; }
    $parentId = (int)($_GET['parent_id'] ?? 0);
    if ($parentId>0)  { $where[] = "d.parent_doc_id = ?"; $params[]=$parentId; }
    // 負責課室篩選：選了部門＝連同其底下的課室一起算（組織是樹狀的，選「資材部」要含生管/採購/倉管組）
    $ownerDept = (int)($_GET['owner_dept_id'] ?? 0);
    if ($ownerDept > 0) {
        $sub = asDeptSubtreeIds($db, $ownerDept);
        $sph = implode(',', array_fill(0, count($sub), '?'));
        $where[] = "EXISTS (SELECT 1 FROM as_doc_owner_dept od WHERE od.doc_id = d.id AND od.department_id IN ($sph))";
        foreach ($sub as $s) $params[] = $s;
    }
    $wsql = $where ? ('WHERE '.implode(' AND ',$where)) : '';

    // 排序：預設文件編號；freq_asc＝更新頻率密→疏、freq_desc＝疏→密。
    // 兩種頻率排序都把「有週期的」排最前面，接著不定時，最後才是沒設定的
    // （不然沒設定的會夾在中間，看起來像排序壞掉）。
    $sort  = (string)($_GET['sort'] ?? '');
    $fdays = asFreqDaysSql('d');
    $frank = "CASE WHEN d.freq_type IN ('day','week','month','quarter','year') THEN 0
                   WHEN d.freq_type = 'irregular' THEN 1 ELSE 2 END";
    if ($sort === 'freq_asc')      $orderSql = "ORDER BY $frank ASC, ($fdays) ASC, d.doc_no ASC";
    elseif ($sort === 'freq_desc') $orderSql = "ORDER BY $frank ASC, ($fdays) DESC, d.doc_no ASC";
    else                           $orderSql = "ORDER BY d.doc_no ASC";

    try { require_once __DIR__ . '/../common/as_doc_content_lib.php'; adc_ensure_schema($db); } catch (Throwable $e) {}
    $sql = "SELECT d.*, dep.name AS dept_name,
                   v.revised_date, v.change_status, v.file_name AS current_file_name,
                   pd.doc_no AS parent_doc_no, pd.doc_name AS parent_doc_name,
                   (SELECT COUNT(*) FROM as_doc_content oc WHERE oc.version_id = d.current_version_id
                        AND oc.is_primary = 1 AND oc.content_html IS NOT NULL AND oc.content_html <> '') AS online_primary,
                   (SELECT COUNT(*) FROM as_document c WHERE c.parent_doc_id = d.id AND c.is_deleted = 0) AS children_count,
                   (SELECT COUNT(*) FROM as_form_record fr WHERE fr.form_doc_id = d.id AND fr.is_deleted = 0) AS record_count,
                   rt.id AS rvf_tpl_id, rt.name AS rvf_tpl_name
            FROM as_document d
            LEFT JOIN department dep ON dep.id = d.department_id
            LEFT JOIN as_document_version v ON v.id = d.current_version_id
            LEFT JOIN as_document pd ON pd.id = d.parent_doc_id
            LEFT JOIN system_parameters rvfsp ON rvfsp.param_group='AS_DOC_BIND' AND rvfsp.param_key LIKE 'review_form_tpl\\_%' AND rvfsp.param_value = d.id
            LEFT JOIN rf_template rt ON rt.id = CAST(SUBSTRING(rvfsp.param_key, 17) AS UNSIGNED) AND rt.status='active'
            $wsql
            $orderSql";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $docs = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 線上版：每份是否可進入編輯＝與編輯器／寫入端點同一支 adc_perms（逐文件：角色／管理員／負責課室）
    foreach ($docs as &$_d) {
        $_d['online_primary'] = (int)($_d['online_primary'] ?? 0) > 0 ? 1 : 0;
        $_d['online_can_edit'] = 0;
        if ($_d['online_primary'] && $currentUserId) {
            try { $_d['online_can_edit'] = adc_perms($db, (int)$currentUserId, (int)$_d['id'])['edit'] ? 1 : 0; }
            catch (Throwable $e) {}
        }
    }
    unset($_d);

    // 關鍵字有命中「紀錄/附件」時，隨列回傳命中的附件明細（清單直接顯示，免點開跳窗）
    if ($docs && $kw !== '') {
        $ids = array_column($docs,'id');
        $ph = implode(',', array_fill(0,count($ids),'?'));
        $mr = $db->prepare("SELECT id, form_doc_id, title, record_date, note
                            FROM as_form_record
                            WHERE form_doc_id IN ($ph) AND is_deleted=0 AND (title LIKE ? OR note LIKE ?)
                            ORDER BY record_date DESC, id DESC");
        $mr->execute(array_merge($ids, ["%$kw%", "%$kw%"]));
        $byDocR = [];
        foreach ($mr->fetchAll(PDO::FETCH_ASSOC) as $r) { $byDocR[$r['form_doc_id']][] = $r; }
        foreach ($docs as &$d) { $d['matched_records'] = $byDocR[$d['id']] ?? []; }
        unset($d);
    }

    // 附上標籤
    if ($docs) {
        $ids = array_column($docs,'id');
        $ph = implode(',', array_fill(0,count($ids),'?'));
        $tm = $db->prepare("SELECT m.doc_id, t.id, t.name, t.color FROM as_doc_tag_map m JOIN as_doc_tag t ON t.id=m.tag_id WHERE m.doc_id IN ($ph) ORDER BY t.sort_order");
        $tm->execute($ids);
        $byDoc = [];
        foreach ($tm->fetchAll(PDO::FETCH_ASSOC) as $r) { $byDoc[$r['doc_id']][] = $r; }
        foreach ($docs as &$d) { $d['tags'] = $byDoc[$d['id']] ?? []; }
        unset($d);

        // 負責課室（可複選）：依部門的 sort_order 排，畫面與列印都照這個順序顯示
        $om = $db->prepare("SELECT od.doc_id, dp.id, dp.name
                            FROM as_doc_owner_dept od JOIN department dp ON dp.id = od.department_id
                            WHERE od.doc_id IN ($ph) ORDER BY dp.sort_order, dp.level, dp.id");
        $om->execute($ids);
        $byDocO = [];
        foreach ($om->fetchAll(PDO::FETCH_ASSOC) as $r) { $byDocO[$r['doc_id']][] = ['id'=>(int)$r['id'],'name'=>$r['name']]; }
        foreach ($docs as &$d) { $d['owner_depts'] = $byDocO[$d['id']] ?? []; }
        unset($d);

        // 作業項目（白話用途，內部稽核的條文題庫會挑用）——清單只要名字，⚙ 選單標「已設 N」用
        $byDocT = [];
        foreach (eg_asdoc_tasks($db, $ids) as $t) { $byDocT[(int)$t['doc_id']][] = $t['task_name']; }
        foreach ($docs as &$d) { $d['tasks'] = $byDocT[(int)$d['id']] ?? []; }
        unset($d);
    }
    jout(['status'=>'success','data'=>$docs]);

// ══════════════ 單一文件明細（含版本 / 標籤 / 權限） ══════════════
case 'get_document':
    asRemarkEnsure($db);
    asFreqEnsure($db);      // 要在 SELECT d.* 之前，否則首次執行時 freq_* 欄位還沒建出來
    $id = (int)($_GET['id'] ?? 0);
    if ($id<=0) jout(['status'=>'error','message'=>'無效 ID']);
    $st = $db->prepare("SELECT d.*, dep.name AS dept_name, pd.doc_no AS parent_doc_no, pd.doc_name AS parent_doc_name
                        FROM as_document d
                        LEFT JOIN department dep ON dep.id=d.department_id
                        LEFT JOIN as_document pd ON pd.id=d.parent_doc_id
                        WHERE d.id=?");
    $st->execute([$id]);
    $doc = $st->fetch(PDO::FETCH_ASSOC);
    if (!$doc) jout(['status'=>'error','message'=>'文件不存在']);

    $ch = $db->prepare("SELECT id, doc_no, doc_name, current_version FROM as_document WHERE parent_doc_id=? AND is_deleted=0 ORDER BY doc_no");
    $ch->execute([$id]);
    $doc['children'] = $ch->fetchAll(PDO::FETCH_ASSOC);

    $vs = $db->prepare("SELECT v.*, dep.name AS dept_name_snapshot FROM as_document_version v LEFT JOIN department dep ON dep.id=v.department_id_snapshot WHERE v.doc_id=? ORDER BY v.revised_date DESC, v.id DESC");
    $vs->execute([$id]);
    $doc['versions'] = $vs->fetchAll(PDO::FETCH_ASSOC);

    /* 線上版內容（程序書電子版）：每個版次各有自己的內容，所以逐版次標出「有沒有」與「是不是正本」。
       一次查完再對映，不要在迴圈裡逐版次查（版次多的文件會變成 N 次查詢）。 */
    try {
        require_once __DIR__ . '/../common/as_doc_content_lib.php';
        adc_ensure_schema($db);
        $oc = [];
        $ocSt = $db->prepare("SELECT version_id, is_primary,
                                     (content_html IS NOT NULL AND content_html<>'') AS has_html
                              FROM as_doc_content WHERE doc_id=?");
        $ocSt->execute([$id]);
        foreach ($ocSt->fetchAll(PDO::FETCH_ASSOC) as $r) $oc[(int)$r['version_id']] = $r;
        foreach ($doc['versions'] as &$_v) {
            $k = (int)$_v['id'];
            $_v['has_online']     = isset($oc[$k]) && (int)$oc[$k]['has_html'] === 1 ? 1 : 0;
            $_v['online_primary'] = isset($oc[$k]) && (int)$oc[$k]['is_primary'] === 1 && (int)$oc[$k]['has_html'] === 1 ? 1 : 0;
        }
        unset($_v);
        $doc['online_can_edit'] = ($currentUserId && adc_perms($db, (int)$currentUserId, (int)$id)['edit']) ? 1 : 0;
    } catch (Throwable $e) {
        $doc['online_can_edit'] = 0;
        foreach ($doc['versions'] as &$_v) { $_v['has_online'] = 0; $_v['online_primary'] = 0; }
        unset($_v);
    }

    // 線上「文件制、修申請單」(2-DC-01-01) 自動連結：每個版本掛上對應的線上申請單（沒有就是 null）
    // 由 doc_apply.as_version_id 連過來；掃描頁「建議建立」會把缺的補上。
    try {
        require_once __DIR__ . '/../common/doc_apply_lib.php';
        foreach ($doc['versions'] as &$_v) { $_v['online_apply'] = da_apply_for_version($db, (int)$_v['id']); }
        unset($_v);
    } catch (Throwable $e) {
        foreach ($doc['versions'] as &$_v) { $_v['online_apply'] = null; }
        unset($_v);
    }

    $tg = $db->prepare("SELECT t.id,t.name,t.color FROM as_doc_tag_map m JOIN as_doc_tag t ON t.id=m.tag_id WHERE m.doc_id=? ORDER BY t.sort_order");
    $tg->execute([$id]);
    $doc['tags'] = $tg->fetchAll(PDO::FETCH_ASSOC);

    // 負責課室（可複選）
    $od = $db->prepare("SELECT od.department_id AS id, dp.name
                        FROM as_doc_owner_dept od JOIN department dp ON dp.id=od.department_id
                        WHERE od.doc_id=? ORDER BY dp.sort_order, dp.level, dp.id");
    $od->execute([$id]);
    $doc['owner_depts'] = array_map(fn($r) => ['id'=>(int)$r['id'],'name'=>$r['name']], $od->fetchAll(PDO::FETCH_ASSOC));

    jout(['status'=>'success','data'=>$doc]);

// ══════════════ 新增文件（首版） ══════════════
case 'create_document':
    $doc_no  = trim($_POST['doc_no'] ?? '');
    $doc_name= trim($_POST['doc_name'] ?? '');
    $doc_name_en = mb_substr(trim($_POST['doc_name_en'] ?? ''), 0, 200) ?: null;
    $doc_type= trim($_POST['doc_type'] ?? '');
    $level   = trim($_POST['doc_level'] ?? '');
    $dept    = ($_POST['department_id'] ?? '')!=='' ? (int)$_POST['department_id'] : null;
    $parent  = ($_POST['parent_doc_id'] ?? '')!=='' ? (int)$_POST['parent_doc_id'] : null;
    $version = asNormVer($_POST['version'] ?? '');
    $rdate   = trim($_POST['revised_date'] ?? '') ?: null;
    $rpages  = trim($_POST['revised_pages'] ?? '') ?: null;
    $rsum    = trim($_POST['revised_summary'] ?? '') ?: null;
    $cstat   = trim($_POST['change_status'] ?? '制訂');
    $tagIds  = array_filter(array_map('intval', explode(',', $_POST['tag_ids'] ?? '')));
    // 更新頻率／負責課室刻意不在這裡收：那是管理員限定、且獨立於「編輯文件」的設定，
    // 唯一寫入點是 save_doc_freq（同 save_doc_remark 的理由——兩個寫入點規則遲早走鐘，
    // 而且一般使用者存文件資料時會把管理員設好的內容整組洗掉）。

    if ($doc_no==='' || $doc_name==='')
        jout(['status'=>'error','message'=>'文件編號、名稱為必填']);
    // 表單首建可無版本號（改版才給號 A / A-1…）；其他類別維持必填
    if ($version==='' && $doc_type!=='表單')
        jout(['status'=>'error','message'=>'版本號為必填（僅表單類別首次建立可不填）']);
    if (!$rdate) jout(['status'=>'error','message'=>'請填寫修訂日期']);
    $dup = $db->prepare("SELECT COUNT(*) FROM as_document WHERE doc_no=? AND is_deleted=0");
    $dup->execute([$doc_no]);
    if ($dup->fetchColumn() > 0) jout(['status'=>'error','message'=>"文件編號 {$doc_no} 已存在"]);
    if ($pErr = asValidateParent($db, $parent)) jout(['status'=>'error','message'=>$pErr]);
    $hasFile = isset($_FILES['file']) && $_FILES['file']['error']===UPLOAD_ERR_OK;
    // create_document 這個動作有兩種「本來就沒有檔案」的合法情境：補舊資料(asdoc_no_attach)、
    // 與全新建立的電子文件(asdoc_create_online，2026-09-24 新增，只在「首次建立」放寬，
    // 「改版」(add_version) 仍然只認 asdoc_no_attach，維持既有的「改版必附」管控不變）。
    if (!$hasFile && !$asNoAttach && !$asCreateOnline)
        jout(['status'=>'error','message'=>'請上傳文件檔（如需補登舊資料免附件，請先取得「補登免附件」角色；或使用「新增電子文件」）']);
    $ext = null;
    if ($hasFile) {
        $ext = asSafeExt($_FILES['file']['name']);
        if (!$ext) jout(['status'=>'error','message'=>'不允許此文件類型']);
    }
    if (asDocRoot($db)==='') jout(['status'=>'error','message'=>'尚未設定 NAS 儲存路徑（請至系統設定）']);

    // 申請單（首版可選）
    $hasApply = isset($_FILES['apply_form']) && $_FILES['apply_form']['error']===UPLOAD_ERR_OK;
    $applyExt = null;
    if ($hasApply) { $applyExt = asSafeExt($_FILES['apply_form']['name']); if(!$applyExt) jout(['status'=>'error','message'=>'申請單檔案類型不允許']); }

    asRemarkEnsure($db);              // DDL，必須在 beginTransaction 之前
    $db->beginTransaction();
    try {
        $db->prepare("INSERT INTO as_document (doc_no,doc_name,doc_name_en,doc_type,doc_level,department_id,parent_doc_id,current_version,created_by,created_at,updated_at)
                      VALUES (?,?,?,?,?,?,?,?,?,NOW(),NOW())")
           ->execute([$doc_no,$doc_name,$doc_name_en,$doc_type,$level,$dept,$parent,$version,$GLOBALS['currentCname']]);
        $docId = (int)$db->lastInsertId();

        $dir = asDocDir($db, $docId);
        if (($hasFile || $hasApply) && !is_dir($dir) && !mkdir($dir, 0777, true)) throw new Exception('無法建立資料夾（NAS 未連線？）');

        $fname = null; $orig = null;
        if ($hasFile) {
            $fname = asMakeName($ext);
            if (!move_uploaded_file($_FILES['file']['tmp_name'], $dir.DIRECTORY_SEPARATOR.$fname)) throw new Exception('文件寫入失敗');
            $orig = basename($_FILES['file']['name']);
        }

        $applyName = null; $applyOrig = null;
        if ($hasApply) {
            $applyName = asMakeName($applyExt);
            if (!move_uploaded_file($_FILES['apply_form']['tmp_name'], $dir.DIRECTORY_SEPARATOR.$applyName)) throw new Exception('申請單寫入失敗');
            $applyOrig = basename($_FILES['apply_form']['name']);
        }

        $db->prepare("INSERT INTO as_document_version
              (doc_id,version,change_status,revised_date,revised_pages,revised_summary,doc_level_snapshot,department_id_snapshot,file_name,original_name,apply_form_file_name,apply_form_original_name,uploaded_by,uploaded_at)
              VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())")
           ->execute([$docId,$version,$cstat,$rdate,$rpages,$rsum,$level,$dept,$fname,$orig,$applyName,$applyOrig,$GLOBALS['currentCname']]);
        $verId = (int)$db->lastInsertId();

        $db->prepare("UPDATE as_document SET current_version_id=? WHERE id=?")->execute([$verId,$docId]);

        if ($tagIds) {
            $ins = $db->prepare("INSERT IGNORE INTO as_doc_tag_map (doc_id,tag_id) VALUES (?,?)");
            foreach ($tagIds as $tid) $ins->execute([$docId,$tid]);
        }
        $db->commit();
        // version_id 一併回傳：「新增電子文件」要靠它直接開 as_doc_editor.php，
        // 純加一個欄位，既有呼叫端不受影響。
        jout(['status'=>'success','id'=>$docId,'version_id'=>$verId]);
    } catch (Exception $e) {
        $db->rollBack();
        jout(['status'=>'error','message'=>$e->getMessage()]);
    }

// ══════════════ 改版（新版本，舊版保留） ══════════════
/** 某份 AS 文件可導入的表單簽核案件清單（已完成＋已產生 PDF＋連結到本文件）。 */
case 'fsd_import_list':
    $docId = (int)($_REQUEST['doc_id'] ?? 0);
    if ($docId <= 0) jout(['status'=>'error','message'=>'缺少文件id']);
    jout(['status'=>'success','cases'=>fsd_asdoc_importable_cases($db, $docId)]);

case 'add_version':
    $docId  = (int)($_POST['doc_id'] ?? 0);
    $version= asNormVer($_POST['version'] ?? '');
    $rdate  = trim($_POST['revised_date'] ?? '') ?: null;
    $rpages = trim($_POST['revised_pages'] ?? '') ?: null;
    $rsum   = trim($_POST['revised_summary'] ?? '') ?: null;
    $cstat  = trim($_POST['change_status'] ?? '修正');
    if ($docId<=0 || $version==='') jout(['status'=>'error','message'=>'文件與版本號為必填']);
    if (!$rdate) jout(['status'=>'error','message'=>'請填寫修訂日期']);

    $st = $db->prepare("SELECT * FROM as_document WHERE id=?");
    $st->execute([$docId]);
    $doc = $st->fetch(PDO::FETCH_ASSOC);
    if (!$doc) jout(['status'=>'error','message'=>'文件不存在']);

    // 新版本號不可與此文件任何既有版本相同（含歷史版本，避免版本紀錄混淆）
    $vdup = $db->prepare("SELECT COUNT(*) FROM as_document_version WHERE doc_id=? AND version=?");
    $vdup->execute([$docId, $version]);
    if ($vdup->fetchColumn() > 0) jout(['status'=>'error','message'=>"版本號 {$version} 已存在於此文件的版本紀錄（含歷史版本），請使用新的版本號"]);
    // 版本號型式須與既有版本一致（數字型/字母型不可混用）
    if ($vErr = asValidateVersionStyle($db, $docId, $version)) jout(['status'=>'error','message'=>$vErr]);
    // 改版版本號必須比目前版本新（不可倒退）
    if ($vErr = asValidateVersionOrder((string)($doc['current_version'] ?? ''), $version)) jout(['status'=>'error','message'=>$vErr]);
    /* ── 版次跳號（2026-10-01 使用者交辦）──
       asValidateVersionOrder() 只擋倒退與重複，B→D 比 B 新就放行，所以中間少一版完全不會被發現。
       判定走 eg_asdoc_ver_gap()（與文件制修申請單同一支，鐵律4）；確定要跳＝輸入本人登入密碼強制。
       註：補歷史版次請走 add_old_versions_batch，那支本來就不比現行版次，不受這條影響。 */
    if ($vGap = eg_asdoc_ver_gap((string)($doc['current_version'] ?? ''), $version)) {
        require_once __DIR__ . '/../common/confirm_password_lib.php';
        if ((string)($_POST['force_version'] ?? '') !== '1')
            jout(['status'=>'error','code'=>'VER_GAP','gap'=>$vGap,'message'=>$vGap]);
        $vg = eg_own_password_gate($db, (int)$currentUserId, (string)($_POST['force_password'] ?? ''), 'asdoc_ver_gap');
        if (!$vg['ok']) jout(['status'=>'error','code'=>'VER_GAP_PWD','gap'=>$vGap,'message'=>$vg['msg']]);
    }

    /* ── 一併變更文件編號／名稱／所屬部門（2026-09-22 使用者交辦，僅管理員＋操作確認密碼）──
       鐵律8：前端擋過的每一條這裡一律再擋一次；密碼、權限、編號重複、母文件歸屬全部在進 transaction
       之前先驗完，錯了就不要動到任何檔案。

       2026-10-01 加入「文件名稱」（使用者回報：改名無法走改版，只能用「編輯資料」就地改——
       那條路不產生版本、不留任何歷程，於是現場只好刪掉文件重建，2-PH-01-02 就留下了
       id=78（已刪）與 id=184 兩筆同編號文件）。名稱與編號各自獨立可改，至少改一項即可：
       只改名稱時沿用現有部門與母文件，不強迫重選。 */
    $doRenum   = ((string)($_POST['renumber'] ?? '') === '1');
    $newNo     = strtoupper(trim($_POST['new_doc_no'] ?? ''));
    $newName   = trim($_POST['new_doc_name'] ?? '');
    $newDept   = (int)($_POST['new_department_id'] ?? 0);
    $newParent = (int)($_POST['new_parent_doc_id'] ?? 0);
    $doCascade = ((string)($_POST['cascade_children'] ?? '') === '1');
    $wantNo    = false;
    $wantName  = false;
    if ($doRenum) {
        if (!asIsAdmin()) jout(['status'=>'error','message'=>'只有 AS 文件管理員可以變更文件編號']);
        // 變更歷程表一定要在**進 transaction 之前**建好：CREATE TABLE 會造成 MySQL 隱式 commit，
        // 在交易裡建表 → 外層 commit() 會爆「There is no active transaction」，
        // 而且資料其實已經寫進去了、畫面卻顯示失敗（本專案踩過三次，見 eg_asdoc_nochange_ensure 註解）
        eg_asdoc_nochange_ensure($db);
        require_once __DIR__ . '/../common/confirm_password_lib.php';
        $pwChk = eg_confirm_password_verify_scoped($db, (int)$currentUserId,
                    (string)($_POST['confirm_password'] ?? ''), 'asdoc_renumber');
        if (empty($pwChk['ok'])) jout(['status'=>'error','message'=>$pwChk['msg'] ?? '操作確認密碼驗證失敗','code'=>'PWD']);

        $wantNo   = ($newNo   !== '' && $newNo   !== (string)$doc['doc_no']);
        $wantName = ($newName !== '' && $newName !== (string)$doc['doc_name']);
        if (!$wantNo && !$wantName)
            jout(['status'=>'error','message'=>'請至少變更「文件編號」或「文件名稱」其中一項；兩項都與目前相同時請取消勾選']);
        if ($wantName && mb_strlen($newName, 'UTF-8') > 100)
            jout(['status'=>'error','message'=>'文件名稱過長（上限 100 字）']);

        // 只改名稱時沿用現有部門與母文件，不要求重選，也不做子文件編號連動
        if (!$wantNo) {
            $newDept   = (int)$doc['department_id'];
            $newParent = (int)($doc['parent_doc_id'] ?? 0);
            $doCascade = false;
        } else {
            if (!preg_match('/^\d-[A-Z]{2,4}(?:-\d{2,3})+$/', $newNo))
                jout(['status'=>'error','message'=>"文件編號格式不正確（應為「數字-部門代碼-序號」，如 2-SM-01-06），目前填的是「{$newNo}」"]);
            $dup = $db->prepare("SELECT doc_name FROM as_document WHERE doc_no=? AND is_deleted=0 AND id<>?");
            $dup->execute([$newNo, $docId]);
            if ($dupName = $dup->fetchColumn()) jout(['status'=>'error','message'=>"編號 {$newNo} 已被「{$dupName}」使用"]);

            if ($newDept <= 0) jout(['status'=>'error','message'=>'請選擇新的所屬部門']);
            // 新編號的第二段必須真的是該部門登記的文件代碼——不擋的話會出現「部門選業務課、編號卻是 TD」
            $seg  = explode('-', $newNo);
            $code = $seg[1] ?? '';
            $ck = $db->prepare("SELECT COUNT(*) FROM as_dept_code WHERE department_id=? AND code=?");
            $ck->execute([$newDept, $code]);
            if (!$ck->fetchColumn())
                jout(['status'=>'error','message'=>"編號中的部門代碼「{$code}」不屬於所選部門，請用「重新建議編號」重取"]);

            // 文件階層一律沿用原有階層（使用者明確要求不可修改），所以這裡不收 doc_level 參數。
            // 四階／下階文件必須掛在母文件底下，且新編號要以母文件編號為前綴，
            // 否則會出現「編號寫 2-SM-01-06、實際卻掛在 2-TD-01 底下」這種只有印出來才會發現的錯。
            $isChild = !in_array((string)$doc['doc_level'], ['一階','二階'], true);
            if ($isChild) {
                if ($newParent <= 0) jout(['status'=>'error','message'=>'請選擇這份文件要掛在哪一份母文件底下']);
                $ps = $db->prepare("SELECT doc_no, doc_level, department_id FROM as_document WHERE id=? AND is_deleted=0");
                $ps->execute([$newParent]);
                $par = $ps->fetch(PDO::FETCH_ASSOC);
                if (!$par) jout(['status'=>'error','message'=>'母文件不存在']);
                if ($newParent === $docId) jout(['status'=>'error','message'=>'不可以把文件掛在自己底下']);
                if ((int)$par['department_id'] !== $newDept)
                    jout(['status'=>'error','message'=>"母文件「{$par['doc_no']}」不屬於所選部門，請重新選擇"]);
                if (strpos($newNo, (string)$par['doc_no'] . '-') !== 0)
                    jout(['status'=>'error','message'=>"新編號必須以母文件編號「{$par['doc_no']}-」開頭（目前填的是「{$newNo}」）"]);
            } else {
                $newParent = 0;   // 上階文件沒有母文件
            }
        }   // end if ($wantNo)
    }

    // 檢視版可改用「由表單簽核案件導入」取代上傳（同一份文件不用上傳兩次）；下載版一律自行上傳
    $fsdCaseId = (int)($_POST['fsd_case_id'] ?? 0);
    $hasFile  = isset($_FILES['file']) && $_FILES['file']['error']===UPLOAD_ERR_OK;
    $hasView  = isset($_FILES['view_file']) && $_FILES['view_file']['error']===UPLOAD_ERR_OK;   // 檢視版（選填）
    $hasApply = isset($_FILES['apply_form']) && $_FILES['apply_form']['error']===UPLOAD_ERR_OK;
    if ($fsdCaseId > 0 && $hasView)
        jout(['status'=>'error','message'=>'檢視版請擇一：上傳檔案，或由表單簽核案件導入']);
    /* 已網頁化的表單不要求上傳文件檔（2026-10-01 使用者交辦）：那份表單的正本就是系統頁面，
       硬要上傳一份空白表單檔只是多一份會跟程式對不起來的東西。判定走 eg_asdoc_is_webized()
       （與清單「網頁」欄同一份判定，鐵律4），前端擋一次、這裡同規則再擋一次（鐵律8）。
       ⚠「文件制修申請單」**仍然必附**（使用者明確要求）——那是改版的依據，與有沒有網頁化無關。 */
    $asWebized = false;
    try {
        require_once __DIR__ . '/../common/asdoc_page_lib.php';
        $asWebized = eg_asdoc_is_webized($db, $docId);
    } catch (Throwable $e) { error_log('add_version webized: '.$e->getMessage()); }
    if (!$hasFile && !$asNoAttach && !$asWebized)
        jout(['status'=>'error','message'=>'請上傳新版文件檔（下載版）']);
    // 改版一律需附「文件制修申請單(附件一)」；「補登免附件」角色豁免（補舊資料用）
    if (!$hasApply && !$asNoAttach)
        jout(['status'=>'error','message'=>'改版必須一併上傳「文件制修申請單」(附件一)']);
    $ext = null; $applyExt = null; $viewExt = null;
    if ($hasFile) {
        $ext = asSafeExt($_FILES['file']['name']);
        if (!$ext) jout(['status'=>'error','message'=>'不允許此文件類型']);
    }
    if ($hasView) {
        $viewExt = asSafeExt($_FILES['view_file']['name']);
        if (!$viewExt) jout(['status'=>'error','message'=>'檢視版檔案類型不允許']);
    }
    if ($hasApply) {
        $applyExt = asSafeExt($_FILES['apply_form']['name']);
        if (!$applyExt) jout(['status'=>'error','message'=>'申請單檔案類型不允許']);
    }

    $db->beginTransaction();
    try {
        $dir = asDocDir($db, $docId);
        if (($hasFile || $hasApply || $hasView || $fsdCaseId > 0) && !is_dir($dir) && !mkdir($dir, 0777, true)) throw new Exception('無法建立資料夾（NAS 未連線？）');

        $fname = null; $orig = null;
        if ($hasFile) {
            $fname = asMakeName($ext);
            if (!move_uploaded_file($_FILES['file']['tmp_name'], $dir.DIRECTORY_SEPARATOR.$fname)) throw new Exception('文件寫入失敗');
            $orig = basename($_FILES['file']['name']);
        }

        $applyName = null; $applyOrig = null;
        if ($hasApply) {
            $applyName = asMakeName($applyExt);
            if (!move_uploaded_file($_FILES['apply_form']['tmp_name'], $dir.DIRECTORY_SEPARATOR.$applyName)) throw new Exception('申請單寫入失敗');
            $applyOrig = basename($_FILES['apply_form']['name']);
        }

        // 檢視版（選填）：沒傳＝線上預覽退回用下載版，之後可在歷史版本「補檔」；
        // 也可改由「表單簽核案件」導入該案件已簽核完成的合成 PDF（線上預覽看到的就是簽好章那一份）
        $viewName = null; $viewOrig = null; $srcCaseId = null; $viewSrcPdf = null;
        if ($hasView) {
            $viewName = asMakeName($viewExt);
            if (!move_uploaded_file($_FILES['view_file']['tmp_name'], $dir.DIRECTORY_SEPARATOR.$viewName)) throw new Exception('檢視版寫入失敗');
            $viewOrig = basename($_FILES['view_file']['name']);
        } elseif ($fsdCaseId > 0) {
            $imp = asFsdImportFile($db, $fsdCaseId, $docId, $dir);
            $viewName = $imp['file_name']; $viewOrig = $imp['original_name']; $srcCaseId = $imp['case_id'];
            // 記下複製來源是案件的哪一份合成 PDF：案件事後被換附件、重新產生 PDF 時，
            // fsd_asdoc_sync_view_from_case() 靠這個欄位判斷這裡是不是已經是最新的（2026-09-08 自動同步）
            $viewSrcPdf = $imp['src_pdf'] ?? null;
        }

        // 版次快照存「這一版當下的」階級/部門——同批改部門時要存新部門，不是改版前那個
        $snapDept = $doRenum ? $newDept : $doc['department_id'];
        $db->prepare("INSERT INTO as_document_version
              (doc_id,version,change_status,revised_date,revised_pages,revised_summary,doc_level_snapshot,department_id_snapshot,file_name,original_name,view_file_name,view_original_name,apply_form_file_name,apply_form_original_name,src_fsd_case_id,view_src_pdf_name,view_synced_at,uploaded_by,uploaded_at)
              VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,".(!empty($viewSrcPdf)?"NOW()":"NULL").",?,NOW())")
           ->execute([$docId,$version,$cstat,$rdate,$rpages,$rsum,$doc['doc_level'],$snapDept,$fname,$orig,$viewName,$viewOrig,$applyName,$applyOrig,$srcCaseId,($viewSrcPdf ?? null),$GLOBALS['currentCname']]);
        $verId = (int)$db->lastInsertId();

        $db->prepare("UPDATE as_document SET current_version=?, current_version_id=?, updated_at=NOW() WHERE id=?")
           ->execute([$version,$verId,$docId]);

        /* 編號／部門變更：跟改版在同一個 transaction 裡，要嘛一起成立要嘛一起回滾——
           分兩次寫會出現「編號改好了、版次沒建起來」這種修不回去的中間狀態。 */
        $renumResult = null;
        if ($doRenum) {
            $oldNo   = (string)$doc['doc_no'];
            $oldName = (string)$doc['doc_name'];
            $setNo   = $wantNo   ? $newNo   : $oldNo;
            $setName = $wantName ? $newName : $oldName;
            $db->prepare("UPDATE as_document SET doc_no=?, doc_name=?, department_id=?, parent_doc_id=?, updated_at=NOW() WHERE id=?")
               ->execute([$setNo, $setName, $newDept, ($newParent ?: null), $docId]);

            // 子文件編號連動（2-SM-01 → 2-BB-02 時，底下 2-SM-01-01… 一起換前綴）；
            // 沒勾就維持原編號，之後由使用者自己逐份處理。只改名稱時沒有編號可連動。
            $cascadeCnt = 0;
            if ($wantNo && $doCascade) $cascadeCnt = asCascadeRenumber($db, $docId, $oldNo, $setNo, $newDept);

            eg_asdoc_nochange_add($db, [
                'doc_id' => $docId, 'version_id' => $verId,
                'old_doc_no' => $oldNo, 'new_doc_no' => $setNo,
                'old_doc_name' => $oldName, 'new_doc_name' => $setName,
                'old_department_id' => (int)$doc['department_id'], 'new_department_id' => $newDept,
                'old_parent_doc_id' => (int)($doc['parent_doc_id'] ?? 0), 'new_parent_doc_id' => $newParent,
                'cascade_count' => $cascadeCnt,
                'changed_by_id' => (int)$currentUserId, 'changed_by' => (string)$GLOBALS['currentCname'],
            ]);
            $renumResult = ['old_doc_no'=>$oldNo, 'new_doc_no'=>$setNo,
                            'old_doc_name'=>$oldName, 'new_doc_name'=>$setName,
                            'changed_no'=>$wantNo, 'changed_name'=>$wantName, 'cascade'=>$cascadeCnt];
        }

        $db->commit();

        /* 編號變更之後掃一次線上版內文：哪幾份一階／二階的線上版還寫著舊編號（2026-09-22）。
           掃描放 commit 之後、整段包 try——掃描失敗絕不可以把「已經改版成功」變成失敗。
           這裡只建立「待確認」列，不直接動別人的文件：要改到哪幾處、改完要不要重送，
           由那份文件的人在線上版編輯器裡逐處確認（使用者要求「重送之前明顯標示修改處」）。 */
        if ($renumResult && !empty($renumResult['changed_no'])) {
            try {
                require_once __DIR__ . '/../common/as_doc_ref_lib.php';
                $renumResult['ref_scan'] = adr_scan_on_change($db, [
                    'kind'   => 'renumber', 'doc_id' => $docId,
                    'old_no' => $renumResult['old_doc_no'], 'new_no' => $renumResult['new_doc_no'],
                    'old_name' => $renumResult['old_doc_name'], 'new_name' => $renumResult['new_doc_name'],
                    'date'   => $rdate,
                    'note'   => (string)$doc['doc_name'] . ' 編號由 ' . $renumResult['old_doc_no']
                                . ' 變更為 ' . $renumResult['new_doc_no'],
                ]);
            } catch (Throwable $e) { error_log('[as_doc] renumber ref scan: ' . $e->getMessage()); }
        }
        /* 名稱變更也要連動（2026-10-15 使用者交辦）。
           改名只透過「插入 AS 文件編號／名稱」留下的參照標記連動——
           名稱在別人的內文裡到處都是普通敘述文字，拿名稱做字串比對會改到一大堆不是引用的地方。 */
        if ($renumResult && !empty($renumResult['changed_name'])
            && empty($renumResult['changed_no'])) {
            try {
                require_once __DIR__ . '/../common/as_doc_ref_lib.php';
                $renumResult['ref_scan_name'] = adr_scan_on_change($db, [
                    'kind'   => 'rename', 'doc_id' => $docId,
                    'old_no' => $renumResult['new_doc_no'],
                    'old_name' => $renumResult['old_doc_name'], 'new_name' => $renumResult['new_doc_name'],
                    'date'   => $rdate,
                    'note'   => '文件名稱由「' . $renumResult['old_doc_name'] . '」變更為「'
                                . $renumResult['new_doc_name'] . '」',
                ]);
            } catch (Throwable $e) { error_log('[as_doc] rename ref scan: ' . $e->getMessage()); }
        }
        jout(['status'=>'success','version_id'=>$verId,'renumber'=>$renumResult]);
    } catch (Exception $e) {
        $db->rollBack();
        jout(['status'=>'error','message'=>$e->getMessage()]);
    }

// ══════════════ 編輯文件基本資料（不改版） ══════════════
case 'update_document_meta':
    $id = (int)($_POST['id'] ?? 0);
    $doc_no  = trim($_POST['doc_no'] ?? '');
    $doc_name= trim($_POST['doc_name'] ?? '');
    $doc_name_en = mb_substr(trim($_POST['doc_name_en'] ?? ''), 0, 200) ?: null;
    $doc_type= trim($_POST['doc_type'] ?? '');
    $level   = trim($_POST['doc_level'] ?? '');
    $dept    = ($_POST['department_id'] ?? '')!=='' ? (int)$_POST['department_id'] : null;
    $parent  = ($_POST['parent_doc_id'] ?? '')!=='' ? (int)$_POST['parent_doc_id'] : null;
    $tagIds  = array_filter(array_map('intval', explode(',', $_POST['tag_ids'] ?? '')));
    // 更新頻率／負責課室不在這裡收，見 save_doc_freq（管理員限定、獨立設定）
    if ($id<=0 || $doc_no==='' || $doc_name==='') jout(['status'=>'error','message'=>'資料不完整']);
    if ($parent === $id) $parent = null; // 不可自己當自己的母文件
    $dup = $db->prepare("SELECT COUNT(*) FROM as_document WHERE doc_no=? AND is_deleted=0 AND id!=?");
    $dup->execute([$doc_no, $id]);
    if ($dup->fetchColumn() > 0) jout(['status'=>'error','message'=>"文件編號 {$doc_no} 已被其他文件使用"]);
    if ($pErr = asValidateParent($db, $parent)) jout(['status'=>'error','message'=>$pErr]);

    // 目前版本資訊修正（誤植修正用，不產生新版本）
    $version = asNormVer($_POST['version'] ?? '');
    $cstat   = trim($_POST['change_status'] ?? '');
    $rdate   = trim($_POST['revised_date'] ?? '') ?: null;
    if ($version !== '' && !$rdate) jout(['status'=>'error','message'=>'請填寫修訂日期']);
    $rpages  = trim($_POST['revised_pages'] ?? '') ?: null;
    $rsum    = trim($_POST['revised_summary'] ?? '') ?: null;

    // 取更新前的編號與名稱（供子表單編號連動與「引用連動」用）
    asRemarkEnsure($db);
    $oldNoStmt = $db->prepare("SELECT doc_no, doc_name, doc_name_en FROM as_document WHERE id=?");
    $oldNoStmt->execute([$id]);
    $oldMeta = $oldNoStmt->fetch(PDO::FETCH_ASSOC) ?: ['doc_no' => '', 'doc_name' => '', 'doc_name_en' => ''];
    $oldNameEn = trim((string)($oldMeta['doc_name_en'] ?? ''));
    $oldNo = (string)$oldMeta['doc_no'];
    $oldName2 = (string)$oldMeta['doc_name'];
    $cascade = ($_POST['cascade_children'] ?? '') === '1';

    asRemarkEnsure($db);              // DDL，必須在 beginTransaction 之前
    $db->beginTransaction();
    try {
        $db->prepare("UPDATE as_document SET doc_no=?,doc_name=?,doc_name_en=?,doc_type=?,doc_level=?,department_id=?,parent_doc_id=?,updated_at=NOW() WHERE id=?")
           ->execute([$doc_no,$doc_name,$doc_name_en,$doc_type,$level,$dept,$parent,$id]);

        // 換編號時連動更新底下表單編號：舊前綴「oldNo-」換成「新編號-」（含遞迴子孫）；
        // cascade_dept=1 時子文件所屬部門一併改成本文件的新部門（換負責部門情境）
        $cascadeCnt = 0;
        if ($cascade && $oldNo !== '' && $oldNo !== $doc_no) {
            $cascadeDept = (($_POST['cascade_dept'] ?? '') === '1') ? $dept : null;
            $cascadeCnt = asCascadeRenumber($db, $id, $oldNo, $doc_no, $cascadeDept);
        }

        if ($version !== '') {
            $cvId = $db->prepare("SELECT current_version_id FROM as_document WHERE id=?");
            $cvId->execute([$id]);
            $cvId = (int)$cvId->fetchColumn();
            if ($cvId) {
                // 修正後的版本號不可與此文件其他（歷史）版本相同，且型式須一致
                $vdup = $db->prepare("SELECT COUNT(*) FROM as_document_version WHERE doc_id=? AND version=? AND id!=?");
                $vdup->execute([$id, $version, $cvId]);
                if ($vdup->fetchColumn() > 0) throw new Exception("版本號 {$version} 已存在於此文件的歷史版本，請使用其他版本號");
                if ($vErr = asValidateVersionStyle($db, $id, $version, $cvId)) throw new Exception($vErr);
                $db->prepare("UPDATE as_document_version SET version=?, change_status=?, revised_date=?, revised_pages=?, revised_summary=?, doc_level_snapshot=?, department_id_snapshot=? WHERE id=?")
                   ->execute([$version, ($cstat ?: null), $rdate, $rpages, $rsum, $level, $dept, $cvId]);
                $db->prepare("UPDATE as_document SET current_version=? WHERE id=?")->execute([$version, $id]);
            }
        }
        $db->prepare("DELETE FROM as_doc_tag_map WHERE doc_id=?")->execute([$id]);
        if ($tagIds) { $ins=$db->prepare("INSERT IGNORE INTO as_doc_tag_map (doc_id,tag_id) VALUES (?,?)"); foreach($tagIds as $t) $ins->execute([$id,$t]); }
        $db->commit();
        /* 編輯基本資料也會改到編號或名稱（誤植修正），一樣要掃一次線上版的引用。
           掃描放 commit 之後、整段包 try——掃描失敗絕不可以把「已經存好」變成失敗。 */
        $refScan2 = null;
        try {
            require_once __DIR__ . '/../common/as_doc_ref_lib.php';
            if ($oldNo !== '' && $oldNo !== $doc_no) {
                $refScan2 = adr_scan_on_change($db, [
                    'kind' => 'renumber', 'doc_id' => $id,
                    'old_no' => $oldNo, 'new_no' => $doc_no,
                    'old_name' => $oldName2, 'new_name' => $doc_name,
                    'date' => $rdate, 'note' => $doc_name . ' 編號由 ' . $oldNo . ' 更正為 ' . $doc_no,
                ]);
            } elseif ($oldName2 !== '' && ($oldName2 !== $doc_name || $oldNameEn !== trim((string)$doc_name_en))) {
                /* 英文名稱也算「改名」：內文裡「名稱＋英文名稱」格式的引用要跟著更新 */
                $refScan2 = adr_scan_on_change($db, [
                    'kind' => 'rename', 'doc_id' => $id, 'old_no' => $doc_no,
                    'old_name' => $oldName2 . ($oldNameEn !== '' ? '／' . $oldNameEn : ''),
                    'new_name' => $doc_name . (trim((string)$doc_name_en) !== '' ? '／' . trim((string)$doc_name_en) : ''),
                    'date' => $rdate,
                    'note' => '文件名稱由「' . $oldName2 . '」更正為「' . $doc_name . '」',
                ]);
            }
        } catch (Throwable $e) { error_log('[as_doc] meta ref scan: ' . $e->getMessage()); }
        jout(['status'=>'success','cascade_renumbered'=>$cascadeCnt,'ref_scan'=>$refScan2]);
    } catch (Exception $e) { $db->rollBack(); jout(['status'=>'error','message'=>$e->getMessage()]); }

// ══════════════ AS 文件部門負責人與代理人（2026-10-15 使用者交辦）══════════════
// 規則全部在 src/common/as_doc_owner_lib.php（唯一實作），這裡只守門與轉呼叫。
// 讀取刻意**不卡管理員**：一般使用者也要看得到「這份文件的負責人是誰」，
// 否則出了問題不知道要找誰（設定仍然只有管理員能改）。

case 'dept_owner_meta': {
    if (!asCan('view')) jout(['status'=>'error','message'=>'沒有檢視權限']);
    require_once __DIR__ . '/../common/as_doc_owner_lib.php';
    $depts = ado_depts($db);
    $allDepts = [];
    foreach ($db->query("SELECT id, name FROM department ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC) as $r)
        $allDepts[] = ['id' => (int)$r['id'], 'name' => (string)$r['name']];
    jout(['status'=>'success', 'depts'=>$depts, 'cands'=>ado_cands_map($db, $depts),
          'all_depts'=>$allDepts,
          'problems'=>ado_problems($db),
          'can_edit'=>(asIsAdmin() || in_array('asdoc_owner_manage', (array)$asFeatures, true))]);
}

case 'dept_owner_save': {
    /* 管理員（含本頁管理員）或持有 asdoc_owner_manage 的人都可以指派——
       使用者要求「角色功能要提供設定相關負責人的功能可以勾選」，
       也就是有些人只需要這一件事的權限，不必給他整個本頁管理員。 */
    $canOwn = asIsAdmin() || in_array('asdoc_owner_manage', (array)$asFeatures, true);
    if (!$canOwn) jout(['status'=>'error','message'=>'沒有指派 AS 文件部門負責人的權限（請由管理員在「角色設定」勾選）']);
    require_once __DIR__ . '/../common/as_doc_owner_lib.php';
    $deptId = (int)($_POST['department_id'] ?? 0);
    $owner  = (int)($_POST['owner_uid'] ?? 0);
    $deputy = (int)($_POST['deputy_uid'] ?? 0);
    $note   = (string)($_POST['note'] ?? '');
    // 沒送 cand_dept_ids＝不動原設定；送空字串＝清掉額外來源部門
    $extra = array_key_exists('cand_dept_ids', $_POST)
        ? array_values(array_filter(array_map('intval', explode(',', (string)$_POST['cand_dept_ids'])))) : null;
    [$ok, $msg] = ado_save($db, $deptId, $owner, $deputy, (int)$currentUserId, $note, $extra);
    if (!$ok) jout(['status'=>'error','message'=>$msg]);
    // 稽核：這是「誰可以簽核 AS 文件」的設定，一定要留痕跡
    try {
        $db->prepare("INSERT INTO audit_log (action_type, target_type, target_id, target_name, changes,
                        user_id, operator, created_at)
                      VALUES ('AS_DOC_OWNER','department',?,?,?,?,?,NOW())")
           ->execute([(string)$deptId, 'AS文件部門負責人',
                      json_encode(['owner_uid'=>$owner, 'deputy_uid'=>$deputy, 'note'=>$note, 'cand_dept_ids'=>$extra],
                                  JSON_UNESCAPED_UNICODE),
                      $currentUserId ?: null, (string)$GLOBALS['currentCname']]);
    } catch (Throwable $e) {}
    $dd = ado_depts($db);
    jout(['status'=>'success','message'=>$msg,
          'depts'=>$dd, 'cands'=>ado_cands_map($db, $dd), 'problems'=>ado_problems($db)]);
}

// ══════════════ 文件備註（富文字；管理員維護，清單顯示在文件名稱下方） ══════════════
// 備註的唯一寫入點——刻意不併進 update_document_meta，兩個寫入點規則遲早走鐘，
// 而且一般使用者存編輯資料時會把管理員寫的備註整段洗掉。
case 'save_doc_remark':
    if (!asIsAdmin()) jout(['status'=>'error','message'=>'僅管理員可維護文件備註']);
    $id = (int)($_POST['id'] ?? 0);
    if ($id<=0) jout(['status'=>'error','message'=>'無效 ID']);
    $exists = $db->prepare("SELECT COUNT(*) FROM as_document WHERE id=?");
    $exists->execute([$id]);
    if (!$exists->fetchColumn()) jout(['status'=>'error','message'=>'查無此文件']);
    asRemarkEnsure($db);
    // 鐵律8：前端已清洗過，這裡一定要再清一次——不然略過前端直打 API 就能塞 <script>，
    // 而備註是原樣輸出到清單上的，等於一個存起來的 XSS。
    $remark = eg_richtext_sanitize((string)($_POST['remark_html'] ?? ''), 20000);
    $db->prepare("UPDATE as_document SET remark_html=?, updated_at=NOW() WHERE id=?")
       ->execute([$remark === '' ? null : $remark, $id]);
    jout(['status'=>'success','remark_html'=>$remark]);

/* ══════════════ 作業項目（2026-09-11 使用者交辦） ══════════════
   一份 AS 文件用白話寫出「實務上在做哪幾件事」（品管檢測／外包加工…），一份可以有好幾個。
   用途：內部稽核的 AS 條文題庫可以逐條挑「這一條對應到哪幾個作業項目」，
   建查檢表與填寫查檢表時就看得懂這一條實際上在查什麼（見 asdoc_lib.php 的說明）。
   唯一寫入點在這裡，讀寫規則一律走 asdoc_lib（兩頁共用同一份＝鐵律4）。 */
case 'doc_task_list': {
    $id = (int)($_GET['doc_id'] ?? $_POST['doc_id'] ?? 0);
    if ($id<=0) jout(['status'=>'error','message'=>'無效 ID']);
    jout(['status'=>'success','data'=>eg_asdoc_tasks($db, [$id])]);
}
case 'save_doc_tasks': {
    if (!asIsAdmin()) jout(['status'=>'error','message'=>'僅管理員可維護作業項目']);
    $id = (int)($_POST['doc_id'] ?? 0);
    if ($id<=0) jout(['status'=>'error','message'=>'無效 ID']);
    $exists = $db->prepare("SELECT COUNT(*) FROM as_document WHERE id=? AND is_deleted=0");
    $exists->execute([$id]);
    if (!$exists->fetchColumn()) jout(['status'=>'error','message'=>'查無此文件']);
    $names = json_decode((string)($_POST['tasks'] ?? '[]'), true);
    if (!is_array($names)) jout(['status'=>'error','message'=>'作業項目格式錯誤']);
    try { $r = eg_asdoc_tasks_save($db, $id, $names, $GLOBALS['currentCname'] ?? ''); }
    catch (Throwable $e) { jout(['status'=>'error','message'=>$e->getMessage()]); }
    jout(['status'=>'success'] + $r + ['data'=>eg_asdoc_tasks($db, [$id])]);
}

/* ══════════════ 更新頻率 / 負責課室（管理員限定，與「編輯文件」完全分開） ══════════════
   使用者明確要求（2026-09-07）：只有管理員可以設定，且要跟編輯文件分開，避免誤改到其他資料。
   所以這裡是**唯一寫入點**，不併進 update_document_meta；反過來 update_document_meta 也
   一個字都不會動到這三個欄位與 as_doc_owner_dept。 */

/** 開啟設定跳窗時先跟後端要一次最新值（ai-rules/08 第六節「點開即刷新」，避免蓋掉別人剛改的） */
case 'doc_freq_get':
    asFreqEnsure($db);
    $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_GET['ids'] ?? ''))), fn($v)=>$v>0)));
    if (!$ids) jout(['status'=>'error','message'=>'請先選擇文件']);
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT id, doc_no, doc_name, freq_type, freq_n, freq_note, freq_months FROM as_document WHERE id IN ($ph)");
    $st->execute($ids);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $od = $db->prepare("SELECT od.doc_id, od.department_id, dp.name
                        FROM as_doc_owner_dept od JOIN department dp ON dp.id=od.department_id
                        WHERE od.doc_id IN ($ph) ORDER BY dp.sort_order, dp.level, dp.id");
    $od->execute($ids);
    $byDoc = [];
    foreach ($od->fetchAll(PDO::FETCH_ASSOC) as $r) $byDoc[$r['doc_id']][] = ['id'=>(int)$r['department_id'],'name'=>$r['name']];
    foreach ($rows as &$r) { $r['owner_depts'] = $byDoc[$r['id']] ?? []; }
    unset($r);
    jout(['status'=>'success','data'=>$rows]);

/** 存檔（單筆與批次同一支：批次＝一次帶多個 id，內容一律照畫面上填的那一份寫進去）
 *  使用者明確要求（2026-09-07）：不要「設定為／清除／不變」「取代／加入／移除」那些選項，
 *  就是直接填、直接點選。所以這裡只有一條路：
 *    freq_type 空 ＝ 改回未設定（三個欄位一起清掉）
 *    負責課室   ＝ 一律取代成畫面上選的那幾個（沒選＝清空） */
case 'save_doc_freq':
    if (!asIsAdmin()) jout(['status'=>'error','message'=>'僅管理員可設定更新頻率與負責課室']);
    asFreqEnsure($db);
    $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_POST['ids'] ?? ''))), fn($v)=>$v>0)));
    if (!$ids) jout(['status'=>'error','message'=>'請先選擇要設定的文件']);
    if (count($ids) > 500) jout(['status'=>'error','message'=>'一次最多設定 500 份文件']);

    $fqType = trim($_POST['freq_type'] ?? '');
    $fqN    = trim((string)($_POST['freq_n'] ?? ''));
    $fqNote = mb_substr(trim($_POST['freq_note'] ?? ''), 0, 500);
    // 「每 ? 天/週/月/季/年」沒填數量一律當成 1（使用者要求；填 1 是最常見的情況，
    //  為了少填一個字就把整張表擋下來很煩）
    if ($fqType !== '' && $fqType !== 'irregular' && $fqN === '') $fqN = '1';
    // 指定月份：畫面上只點得出 1~12，但直打 API 可能送別的值——不可以安靜地丟掉（會變成
    // 「送了月份卻存成不指定」也不報錯），所以每一個非空的值都要是 1~12 才收
    $fqMonthsRaw = trim((string)($_POST['freq_months'] ?? ''));
    $fqMonths = asFreqParseMonths($fqMonthsRaw);
    $fqMonthsTok = array_values(array_filter(array_map('trim', explode(',', $fqMonthsRaw)), fn($v)=>$v!==''));
    foreach ($fqMonthsTok as $tk) if (!ctype_digit($tk) || (int)$tk < 1 || (int)$tk > 12)
        jout(['status'=>'error','message'=>'指定月份只能填 1~12 的月份數字']);
    if ($fqErr = asFreqValidate($fqType, $fqN, $fqNote, $fqMonths)) jout(['status'=>'error','message'=>$fqErr]);

    /* 負責課室：**「沒送這個欄位」與「送了空字串」是兩回事**（本專案反覆踩過的坑）。
       送空字串＝使用者在畫面上刻意取消全部負責課室（AS 文件管理的 confirm 訊息寫著
       「不指定（清空）」），要照做；**沒送＝呼叫端只想改更新頻率，不可以把負責課室洗掉**。
       原本一律當成空陣列，AS 文件排程頁只改月份就會把負責課室整個清空而且不報錯。 */
    $ownerGiven = array_key_exists('owner_dept_ids', $_POST);
    $ownerDs = $ownerGiven
        ? array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$_POST['owner_dept_ids'])), fn($v)=>$v>0)))
        : [];

    // 只認真實存在的文件，避免直打 API 塞不存在的 id
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $chk = $db->prepare("SELECT id FROM as_document WHERE id IN ($ph)");
    $chk->execute($ids);
    $ids = array_map('intval', $chk->fetchAll(PDO::FETCH_COLUMN));
    if (!$ids) jout(['status'=>'error','message'=>'查無這些文件']);

    $db->beginTransaction();
    try {
        $t = $fqType !== '' ? $fqType : null;
        $n = ($t !== null && $t !== 'irregular') ? (int)$fqN : null;   // 不定時沒有數量
        $s = ($t !== null && $fqNote !== '')     ? $fqNote  : null;    // 沒設頻率就不留備註
        // 指定月份：沒設頻率／不定時／沒點月份都存 NULL（＝不指定月份）
        $mo = ($t !== null && $t !== 'irregular' && $fqMonths) ? implode(',', $fqMonths) : null;
        $up = $db->prepare("UPDATE as_document SET freq_type=?, freq_n=?, freq_note=?, freq_months=?, updated_at=NOW() WHERE id=?");
        foreach ($ids as $did) {
            $up->execute([$t, $n, $s, $mo, $did]);
            if ($ownerGiven) asSaveOwnerDepts($db, $did, $ownerDs);   // 沒送就不動（見上方說明）
        }
        $db->commit();
    } catch (Exception $e) { $db->rollBack(); jout(['status'=>'error','message'=>$e->getMessage()]); }

    // 回傳異動後的內容，前端直接就地更新那幾列（不必整份重載）
    $ph2 = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT id, freq_type, freq_n, freq_note, freq_months FROM as_document WHERE id IN ($ph2)");
    $st->execute($ids);
    $out = $st->fetchAll(PDO::FETCH_ASSOC);
    $od = $db->prepare("SELECT od.doc_id, od.department_id, dp.name
                        FROM as_doc_owner_dept od JOIN department dp ON dp.id=od.department_id
                        WHERE od.doc_id IN ($ph2) ORDER BY dp.sort_order, dp.level, dp.id");
    $od->execute($ids);
    $byDoc = [];
    foreach ($od->fetchAll(PDO::FETCH_ASSOC) as $r) $byDoc[$r['doc_id']][] = ['id'=>(int)$r['department_id'],'name'=>$r['name']];
    foreach ($out as &$r) { $r['owner_depts'] = $byDoc[$r['id']] ?? []; }
    unset($r);
    jout(['status'=>'success','updated'=>count($ids),'data'=>$out]);

// ══════════════ 刪除文件（主檔軟刪除；版本與檔案仍留存可查） ══════════════
/* 刪除需全站管理員同意（2026-11-24 使用者要求，避免接手人員誤刪）：
   一般人按刪除＝送出申請並通知全站管理員；全站管理員（'all' 功能碼或 uid 1）可直接刪或核准他人申請。 */
case 'delete_document':
    $id = (int)($_POST['id'] ?? 0);
    if ($id<=0) jout(['status'=>'error','message'=>'無效 ID']);
    asDelReqEnsure($db);
    $me = (int)$currentUserId;
    if (asIsSiteAdmin($db, $me)) {
        $db->prepare("UPDATE as_document SET is_deleted=1, updated_at=NOW() WHERE id=?")->execute([$id]);
        $db->prepare("UPDATE as_doc_delete_req SET status='approved', decided_by=?, decided_at=NOW() WHERE doc_id=? AND status='pending'")->execute([$me,$id]);
        jout(['status'=>'success','deleted'=>true]);
    }
    $s = $db->prepare("SELECT doc_no, doc_name, is_deleted FROM as_document WHERE id=?"); $s->execute([$id]);
    $doc = $s->fetch(PDO::FETCH_ASSOC);
    if (!$doc) jout(['status'=>'error','message'=>'找不到文件']);
    if ((int)$doc['is_deleted']===1) jout(['status'=>'error','message'=>'此文件已刪除']);
    $s = $db->prepare("SELECT COUNT(*) FROM as_doc_delete_req WHERE doc_id=? AND status='pending'"); $s->execute([$id]);
    if ($s->fetchColumn()) jout(['status'=>'error','message'=>'此文件已有待全站管理員同意的刪除申請']);
    $db->prepare("INSERT INTO as_doc_delete_req (doc_id, requested_by, requested_at, status) VALUES (?,?,NOW(),'pending')")->execute([$id,$me]);
    $reqId = (int)$db->lastInsertId();
    $title = 'AS 文件刪除申請待同意';
    $content = $currentCname.' 申請刪除文件「'.$doc['doc_no'].' '.$doc['doc_name'].'」，需全站管理員同意。請至 AS 文件管理頁按「刪除申請」核准或退回。';
    $db->prepare("INSERT INTO live_event (eventdate, enddate, title, content, status, created_by, source, show_status_to_others, ref_type, ref_id)
                  VALUES (CURDATE(), NULL, ?, ?, 0, ?, 'AS文件管理', 1, 'AS_DOC_DELETE_REQ', ?)")->execute([$title,$content,$me,$reqId]);
    $eid = (int)$db->lastInsertId();
    foreach (asSiteAdminIds($db) as $aid) {
        $db->prepare("INSERT INTO live_event_target (live_event_id, target_type, target_id, mode) VALUES (?, 'user', ?, 'read')")->execute([$eid,$aid]);
    }
    try {
        require_once __DIR__ . '/../push/push_send.php';
        eg_push_send_to_users($db, eg_push_event_recipients($db, $eid), ['title'=>$title, 'body'=>mb_substr($content,0,480)]);
    } catch (Throwable $e) {}
    jout(['status'=>'success','deleted'=>false,'message'=>'已送出刪除申請，待全站管理員同意後才會刪除']);

case 'delete_req_list':
    if (!asIsSiteAdmin($db, (int)$currentUserId)) jout(['status'=>'success','rows'=>[]]);
    asDelReqEnsure($db);
    $rows = $db->query("SELECT r.id, r.doc_id, r.requested_at, d.doc_no, d.doc_name, u.user_cname AS requester
                        FROM as_doc_delete_req r JOIN as_document d ON d.id=r.doc_id
                        LEFT JOIN `user` u ON u.id=r.requested_by
                        WHERE r.status='pending' AND d.is_deleted=0 ORDER BY r.id")->fetchAll(PDO::FETCH_ASSOC);
    jout(['status'=>'success','rows'=>$rows]);

case 'delete_req_decide':
    if (!asIsSiteAdmin($db, (int)$currentUserId)) jout(['status'=>'error','message'=>'只有全站管理員可以決定']);
    asDelReqEnsure($db);
    $rid = (int)($_POST['id'] ?? 0);
    $ok  = ($_POST['decision'] ?? '')==='approved';
    $s = $db->prepare("SELECT * FROM as_doc_delete_req WHERE id=? AND status='pending'"); $s->execute([$rid]);
    $rq = $s->fetch(PDO::FETCH_ASSOC);
    if (!$rq) jout(['status'=>'error','message'=>'申請不存在或已處理，請重新整理']);
    $db->prepare("UPDATE as_doc_delete_req SET status=?, decided_by=?, decided_at=NOW() WHERE id=?")->execute([$ok?'approved':'rejected',(int)$currentUserId,$rid]);
    if ($ok) $db->prepare("UPDATE as_document SET is_deleted=1, updated_at=NOW() WHERE id=?")->execute([(int)$rq['doc_id']]);
    $db->prepare("UPDATE live_event SET enddate = DATE_SUB(CURDATE(), INTERVAL 1 DAY) WHERE ref_type='AS_DOC_DELETE_REQ' AND ref_id=? AND (enddate IS NULL OR enddate >= CURDATE())")->execute([$rid]);
    jout(['status'=>'success','message'=>$ok?'已同意並刪除文件':'已退回刪除申請']);

case 'restore_document':
    $id = (int)($_POST['id'] ?? 0);
    if ($id<=0) jout(['status'=>'error','message'=>'無效 ID']);
    $db->prepare("UPDATE as_document SET is_deleted=0, updated_at=NOW() WHERE id=?")->execute([$id]);
    jout(['status'=>'success']);

// ══════════════ 品質記錄一覽表（2-DC-01-03）══════════════
/* 一覽表＝挑出哪些「表單」屬於品質記錄，逐筆記保存年限／保管單位／備註，供列印。
 * 綁哪份 AS 文件走全站唯一實作 asdoc_lib（ai-rules/16 第一之三節，模組代碼 as_doc_quality_record_list），
 * 列印的表頭＝該文件 doc_name、頁尾右下＝依製表日期回推版次的文件編號（第三之四節）。
 * 預設保存年限放 system_settings，逐筆可覆寫（NULL＝套用預設，改預設值時未覆寫者一起跟著變）。 */
case 'qr_get':
    if (!asCan('view')) jout(['status'=>'error','message'=>'無檢閱權限']);
    // 已廢止的表單不留在一覽表上（歷史殘留也一併清掉；有設定權限者才會動到資料）
    asQrEnsureCols($db);
    $qrRemoved = asQrPurgeObsolete($db, null, true);
    asQrSyncNew($db);
    $defYears = (int)(asGetSetting($db, 'as_doc_qr_default_years') ?: 3);
    $makeDate = asGetSetting($db, 'as_doc_qr_make_date');
    $bound    = eg_asdoc_get($db, 'as_doc_quality_record_list');
    if ($bound) $bound['doc_no_asof'] = eg_asdoc_no_asof_id($db, (int)$bound['id'], $makeDate ?: null);

    // 明細：以 as_document 現況即時帶出編號/名稱/部門（DB 不存快照，改名後一覽表自動跟著對）
    $items = $db->query("SELECT i.*, d.doc_no, d.doc_name, d.doc_type, d.doc_level, d.is_deleted, d.is_obsolete,
                                d.obsolete_date, d.department_id AS doc_dept_id,
                                dep0.name AS doc_dept_name, dep1.name AS keeper_dept_name
                         FROM as_quality_record_item i
                         JOIN as_document d ON d.id = i.doc_id
                         LEFT JOIN department dep0 ON dep0.id = d.department_id
                         LEFT JOIN department dep1 ON dep1.id = i.keeper_dept_id
                         ORDER BY i.sort_order, d.doc_no")->fetchAll(PDO::FETCH_ASSOC);
    // 負責課室只有一個時，保管單位留空就用它（多個時無法判定，退回所屬部門）
    $ownMap = [];
    foreach ($db->query("SELECT o.doc_id, o.department_id, dp.name FROM as_doc_owner_dept o JOIN department dp ON dp.id=o.department_id")->fetchAll(PDO::FETCH_ASSOC) as $o) $ownMap[(int)$o['doc_id']][] = $o;
    foreach ($items as &$itm) {
        $os = $ownMap[(int)$itm['doc_id']] ?? [];
        $itm['owner_dept_name'] = count($os) === 1 ? $os[0]['name'] : '';
    } unset($itm);

    // 可挑選的表單：四階/表單，未刪除；已廢止者仍可留在一覽表（歷史紀錄還在保存期內），但不主動列入候選
    $cand = $db->query("SELECT d.id, d.doc_no, d.doc_name, d.department_id, dep.name AS dept_name, d.is_obsolete
                        FROM as_document d LEFT JOIN department dep ON dep.id=d.department_id
                        WHERE d.is_deleted=0 AND (d.doc_type='表單' OR d.doc_level='四階')
                        ORDER BY d.doc_no")->fetchAll(PDO::FETCH_ASSOC);

    jout(['status'=>'success',
          'default_years'=>$defYears, 'make_date'=>$makeDate,
          'as_doc'=>$bound, 'as_docs'=>eg_asdoc_list($db),
          'company_name'=>asOwnCompanyName($db),
          'departments'=>$db->query("SELECT id, name FROM department ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC),
          'items'=>$items, 'candidates'=>$cand,
          'removed_obsolete'=>$qrRemoved, 'reprint'=>asQrPendingGet($db),
          'can_edit'=>asCan('settings')]);

case 'qr_status':   // 頁面載入／清單重整時呼叫：同步一覽表（補新表單、移除廢止）並回傳待重新列印項目
    if (!asCan('view')) jout(['status'=>'error','message'=>'無檢閱權限']);
    asQrPurgeObsolete($db, null, true);
    asQrSyncNew($db);
    jout(['status'=>'success','reprint'=>asQrPendingGet($db)]);

case 'qr_ack':      // 已重新列印 → 清掉待辦
    if (!asCan('view')) jout(['status'=>'error','message'=>'無檢閱權限']);
    asSetSetting($db, 'as_doc_qr_reprint', '[]');
    jout(['status'=>'success']);

case 'qr_save_settings':
    if (!asCan('settings')) jout(['status'=>'error','message'=>'無設定權限']);
    $years = (int)($_POST['default_years'] ?? 0);
    if ($years < AS_QR_MIN_YEARS || $years > 99) jout(['status'=>'error','message'=>'預設保存年限最短 '.AS_QR_MIN_YEARS.' 年，請填 '.AS_QR_MIN_YEARS.'~99']);
    $md = trim((string)($_POST['make_date'] ?? ''));
    if ($md !== '') {
        $chk = DateTime::createFromFormat('Y-m-d', $md);
        if (!$chk || $chk->format('Y-m-d') !== $md) jout(['status'=>'error','message'=>'製表日期格式不正確']);
    }
    asSetSetting($db, 'as_doc_qr_default_years', (string)$years);
    asSetSetting($db, 'as_doc_qr_make_date', $md);
    if (array_key_exists('as_doc_id', $_POST)) {
        eg_asdoc_save($db, 'as_doc_quality_record_list', (int)$_POST['as_doc_id'], $currentCname ?: $currentUserName);
    }
    $bound = eg_asdoc_get($db, 'as_doc_quality_record_list');
    jout(['status'=>'success','as_doc'=>$bound]);

case 'qr_save_items':
    if (!asCan('settings')) jout(['status'=>'error','message'=>'無設定權限']);
    $rows = json_decode((string)($_POST['rows'] ?? '[]'), true);
    if (!is_array($rows)) jout(['status'=>'error','message'=>'資料格式錯誤']);
    $seen = [];
    foreach ($rows as $i => $r) {
        $did = (int)($r['doc_id'] ?? 0);
        if ($did <= 0) jout(['status'=>'error','message'=>'第'.($i+1).'列：缺少文件']);
        if (isset($seen[$did])) jout(['status'=>'error','message'=>'第'.($i+1).'列：同一份表單重複列入']);
        $seen[$did] = true;
        $rm = (string)($r['retention_mode'] ?? '');
        if (!in_array($rm, ['', 'years', 'permanent', 'customer'], true)) jout(['status'=>'error','message'=>'第'.($i+1).'列：保存方式不正確']);
        $ry = trim((string)($r['retention_years'] ?? ''));
        if ($rm === 'years' && (!ctype_digit($ry) || (int)$ry < AS_QR_MIN_YEARS || (int)$ry > 99))
            jout(['status'=>'error','message'=>'第'.($i+1).'列：指定年限最短 '.AS_QR_MIN_YEARS.' 年（'.AS_QR_MIN_YEARS.'~99 的整數）']);
    }
    // 文件必須存在且未刪除（避免刪掉的文件還被列印出來）
    if ($seen) {
        $ph = implode(',', array_fill(0, count($seen), '?'));
        $st = $db->prepare("SELECT COUNT(*) FROM as_document WHERE id IN ($ph) AND is_deleted=0");
        $st->execute(array_keys($seen));
        if ((int)$st->fetchColumn() !== count($seen)) jout(['status'=>'error','message'=>'有文件不存在或已刪除，請重新整理後再存']);
    }
    asQrEnsureCols($db);   // DDL 一律在交易外（隱式 commit）
    try {
        $db->beginTransaction();
        $db->exec("DELETE FROM as_quality_record_item");
        $ins = $db->prepare("INSERT INTO as_quality_record_item (doc_id, retention_years, retention_mode, keeper_dept_id, note, sort_order)
                             VALUES (?,?,?,?,?,?)");
        foreach ($rows as $i => $r) {
            $rm = (string)($r['retention_mode'] ?? '');
            $ry = trim((string)($r['retention_years'] ?? ''));
            $kd = trim((string)($r['keeper_dept_id'] ?? ''));
            $ins->execute([(int)$r['doc_id'], $rm === 'years' ? (int)$ry : null, $rm,
                           $kd === '' ? null : (int)$kd,
                           (trim((string)($r['note'] ?? '')) ?: null), $i]);
        }
        $db->commit();
    } catch (Exception $e) { $db->rollBack(); jout(['status'=>'error','message'=>$e->getMessage()]); }
    jout(['status'=>'success','count'=>count($rows)]);

// ══════════════ 廢止／取消廢止（管理員；與軟刪除是兩種獨立狀態） ══════════════
/* 廢止＝這份文件正式停用，但仍是品質紀錄的一部分：主清單照樣列出（粉紅底），
 * 檔案只有管理員能開，結構總覽預設不列、勾「含已廢止」才列並在備註印廢止日期。
 * 不需要上傳任何檔案（使用者明確要求），只記業務日期與原因。
 * 時間戳一律取 DB（PHP date() 是 UTC、MySQL NOW() 是本地，混用會差 8 小時，見 CLAUDE.md）。 */
case 'doc_obsolete':
    if (!asIsAdmin()) jout(['status'=>'error','message'=>'廢止文件僅限管理員使用']);
    $id       = (int)($_POST['id'] ?? 0);
    $odate    = trim((string)($_POST['obsolete_date'] ?? ''));
    $reason   = trim((string)($_POST['reason'] ?? ''));
    $withKids = ($_POST['with_children'] ?? '0') === '1';
    if ($id<=0) jout(['status'=>'error','message'=>'無效 ID']);
    $now = $db->query("SELECT CURDATE() AS d, NOW() AS t")->fetch(PDO::FETCH_ASSOC);
    if ($odate === '') $odate = $now['d'];
    $chk = DateTime::createFromFormat('Y-m-d', $odate);
    if (!$chk || $chk->format('Y-m-d') !== $odate) jout(['status'=>'error','message'=>'廢止日期格式不正確']);
    if ($odate > $now['d']) jout(['status'=>'error','message'=>'廢止日期不可晚於今天']);

    $st = $db->prepare("SELECT id, doc_no, doc_name, is_deleted, is_obsolete FROM as_document WHERE id=?");
    $st->execute([$id]);
    $doc = $st->fetch(PDO::FETCH_ASSOC);
    if (!$doc) jout(['status'=>'error','message'=>'文件不存在']);
    if ((int)$doc['is_obsolete'] === 1) jout(['status'=>'error','message'=>'此文件已經是廢止狀態，請重新整理清單']);

    // 一併廢止的子文件（未刪除、未廢止者才處理）
    $kids = [];
    if ($withKids) {
        $st = $db->prepare("SELECT id, doc_no FROM as_document WHERE parent_doc_id=? AND is_deleted=0 AND is_obsolete=0 ORDER BY doc_no");
        $st->execute([$id]);
        $kids = $st->fetchAll(PDO::FETCH_ASSOC);
    }
    try {
        $db->beginTransaction();
        $upd = $db->prepare("UPDATE as_document SET is_obsolete=1, obsolete_date=?, obsolete_reason=?, obsolete_by=?, obsolete_at=?, updated_at=? WHERE id=?");
        $who = $currentCname ?: $currentUserName;
        $upd->execute([$odate, ($reason !== '' ? $reason : null), $who, $now['t'], $now['t'], $id]);
        foreach ($kids as $k) $upd->execute([$odate, ($reason !== '' ? $reason : null), $who, $now['t'], $now['t'], (int)$k['id']]);
        $db->prepare("INSERT INTO page_change_log (page_name, summary, detail, changed_at, created_by)
                      VALUES ('views/ADM/as_document_management.php', ?, ?, ?, ?)")
           ->execute(['廢止文件',
               "doc_no={$doc['doc_no']} doc_name={$doc['doc_name']} 廢止日期={$odate} 原因={$reason}"
               . ($kids ? ' 一併廢止子文件='.implode('、', array_column($kids,'doc_no')) : ''),
               $now['t'], $who]);
        $db->commit();
    } catch (Exception $e) { $db->rollBack(); jout(['status'=>'error','message'=>$e->getMessage()]); }

    // 品質記錄一覽表自動移除已廢止的表單（commit 之後、獨立處理：失敗不可讓廢止本身變失敗）
    $qrRemoved = [];
    try { $qrRemoved = asQrPurgeObsolete($db, array_merge([$id], array_map('intval', array_column($kids, 'id'))), true); }
    catch (Throwable $e) { error_log('[as_doc] qr purge: ' . $e->getMessage()); }

    /* 廢止之後掃一次線上版內文：有哪幾份一階／二階的線上版還引用著這個編號（2026-09-22）。
       廢止**沒有新編號可以換**，所以一律只標示不自動改（使用者拍板）——
       要改指到別份文件、還是整段刪掉，只有寫那份程序書的人知道。
       掃描放在 commit 之後、且整段包 try：掃描失敗絕不可以把「已經廢止成功」變成失敗。 */
    $refScan = null;
    try {
        require_once __DIR__ . '/../common/as_doc_ref_lib.php';
        $refScan = adr_scan_on_change($db, ['kind'=>'obsolete', 'doc_id'=>$id,
            'old_no'=>(string)$doc['doc_no'], 'date'=>$odate,
            'note'=>(string)$doc['doc_name'] . ' 已於 ' . $odate . ' 廢止']);
        foreach ($kids as $k) {
            $r2 = adr_scan_on_change($db, ['kind'=>'obsolete', 'doc_id'=>(int)$k['id'],
                'old_no'=>(string)$k['doc_no'], 'date'=>$odate, 'note'=>'隨母文件一併廢止']);
            $refScan['targets'] += $r2['targets']; $refScan['hits'] += $r2['hits'];
            $refScan['rows'] = array_merge($refScan['rows'], $r2['rows']);
        }
    } catch (Throwable $e) { error_log('[as_doc] obsolete ref scan: ' . $e->getMessage()); }

    jout(['status'=>'success','children'=>count($kids),'ref_scan'=>$refScan,'qr_removed'=>$qrRemoved]);

case 'doc_unobsolete':
    if (!asIsAdmin()) jout(['status'=>'error','message'=>'取消廢止僅限管理員使用']);
    $id = (int)($_POST['id'] ?? 0);
    if ($id<=0) jout(['status'=>'error','message'=>'無效 ID']);
    $st = $db->prepare("SELECT doc_no, doc_name, obsolete_date FROM as_document WHERE id=?");
    $st->execute([$id]);
    $doc = $st->fetch(PDO::FETCH_ASSOC);
    if (!$doc) jout(['status'=>'error','message'=>'文件不存在']);
    $now = $db->query("SELECT NOW() AS t")->fetchColumn();
    try {
        $db->beginTransaction();
        $db->prepare("UPDATE as_document SET is_obsolete=0, obsolete_date=NULL, obsolete_reason=NULL, obsolete_by=NULL, obsolete_at=NULL, updated_at=? WHERE id=?")
           ->execute([$now, $id]);
        $db->prepare("INSERT INTO page_change_log (page_name, summary, detail, changed_at, created_by)
                      VALUES ('views/ADM/as_document_management.php', ?, ?, ?, ?)")
           ->execute(['取消廢止文件', "doc_no={$doc['doc_no']} doc_name={$doc['doc_name']} 原廢止日期={$doc['obsolete_date']}",
                      $now, $currentCname ?: $currentUserName]);
        $db->commit();
    } catch (Exception $e) { $db->rollBack(); jout(['status'=>'error','message'=>$e->getMessage()]); }
    jout(['status'=>'success']);

// ══════════════ 永久刪除（含改版紀錄與檔案；僅超級管理員，用於傳錯文件） ══════════════
case 'delete_document_permanent':
    $isSuper = ($currentUserId === 1 && $asIsRoleAdmin);
    if (!$isSuper) jout(['status'=>'error','message'=>'僅超級管理員可永久刪除文件']);
    $id  = (int)($_POST['id'] ?? 0);
    $pwd = (string)($_POST['password'] ?? '');
    if ($id<=0) jout(['status'=>'error','message'=>'無效 ID']);
    if ($pwd==='') jout(['status'=>'error','message'=>'請輸入超級管理員密碼']);
    $realPwd = $db->prepare("SELECT user_password FROM `user` WHERE id=1");
    $realPwd->execute();
    $realPwd = $realPwd->fetchColumn();
    if ($realPwd===false || !hash_equals((string)$realPwd, $pwd)) jout(['status'=>'error','message'=>'密碼錯誤，未執行刪除']);

    $doc = $db->prepare("SELECT doc_no, doc_name FROM as_document WHERE id=?");
    $doc->execute([$id]);
    $doc = $doc->fetch(PDO::FETCH_ASSOC);
    if (!$doc) jout(['status'=>'error','message'=>'文件不存在']);

    $chk = function(string $sql, string $msg) use ($db,$id) {
        $s = $db->prepare($sql); $s->execute([$id]);
        if ($s->fetchColumn() > 0) jout(['status'=>'error','message'=>$msg]);
    };
    $chk("SELECT COUNT(*) FROM as_document WHERE parent_doc_id=? AND is_deleted=0", '此文件仍有子文件（表單），請先處理子文件');
    $chk("SELECT COUNT(*) FROM as_form_template WHERE form_doc_id=? AND is_deleted=0", '此文件已綁定線上表單設計，請先於表單設計器刪除該設計');
    $chk("SELECT COUNT(*) FROM as_form_record WHERE form_doc_id=? AND is_deleted=0", '此文件仍有填寫紀錄／附件，請先刪除');
    $chk("SELECT COUNT(*) FROM as_form_instance WHERE form_doc_id=? AND is_deleted=0", '此文件仍有線上表單填寫紀錄，請先處理');
    $bindChk = $db->prepare("SELECT param_key FROM system_parameters WHERE param_group='AS_DOC_BIND' AND param_value=? LIMIT 1");
    $bindChk->execute([(string)$id]);
    if ($bindKey = $bindChk->fetchColumn()) jout(['status'=>'error','message'=>"此文件已被其他模組（{$bindKey}）綁定為 AS 文件依據，請先解除綁定"]);

    try {
        $db->beginTransaction();
        $db->prepare("DELETE FROM as_doc_tag_map WHERE doc_id=?")->execute([$id]);
        $db->prepare("DELETE FROM as_doc_perm WHERE doc_id=?")->execute([$id]);
        $db->prepare("DELETE FROM as_document_version WHERE doc_id=?")->execute([$id]);
        $db->prepare("DELETE FROM as_document WHERE id=?")->execute([$id]);
        $db->prepare("INSERT INTO page_change_log (page_name, summary, detail, changed_at, created_by)
                      VALUES ('views/ADM/as_document_management.php', ?, ?, NOW(), ?)")
           ->execute(['永久刪除文件（傳錯文件）', "doc_no={$doc['doc_no']} doc_name={$doc['doc_name']}", $currentCname ?: $currentUserName]);
        $db->commit();
    } catch (Exception $e) { $db->rollBack(); jout(['status'=>'error','message'=>$e->getMessage()]); }

    require_once __DIR__ . '/../common/attachment_lib.php';
    eg_att_rrmdir(asDocDir($db, $id));
    jout(['status'=>'success']);

// ══════════════ 永久刪除單一改版紀錄（含附件；僅超級管理員，用於傳錯版本） ══════════════
case 'delete_version_permanent':
    $isSuper = ($currentUserId === 1 && $asIsRoleAdmin);
    if (!$isSuper) jout(['status'=>'error','message'=>'僅超級管理員可永久刪除改版紀錄']);
    $verId = (int)($_POST['version_id'] ?? 0);
    $pwd   = (string)($_POST['password'] ?? '');
    if ($verId<=0) jout(['status'=>'error','message'=>'無效版本 ID']);
    if ($pwd==='') jout(['status'=>'error','message'=>'請輸入超級管理員密碼']);
    $realPwd = $db->prepare("SELECT user_password FROM `user` WHERE id=1");
    $realPwd->execute();
    $realPwd = $realPwd->fetchColumn();
    if ($realPwd===false || !hash_equals((string)$realPwd, $pwd)) jout(['status'=>'error','message'=>'密碼錯誤，未執行刪除']);

    $ver = $db->prepare("SELECT * FROM as_document_version WHERE id=?");
    $ver->execute([$verId]);
    $ver = $ver->fetch(PDO::FETCH_ASSOC);
    if (!$ver) jout(['status'=>'error','message'=>'此改版紀錄不存在']);
    $docId = (int)$ver['doc_id'];

    $doc = $db->prepare("SELECT doc_no, doc_name, current_version_id FROM as_document WHERE id=?");
    $doc->execute([$docId]);
    $doc = $doc->fetch(PDO::FETCH_ASSOC);
    if (!$doc) jout(['status'=>'error','message'=>'文件不存在']);

    try {
        $db->beginTransaction();
        $db->prepare("DELETE FROM as_document_version WHERE id=?")->execute([$verId]);
        // 若刪的正好是目前版本，改指向剩餘版本中最新建立的一筆(沒有則清空目前版本)
        if ((int)$doc['current_version_id'] === $verId) {
            $next = $db->prepare("SELECT id, version FROM as_document_version WHERE doc_id=? ORDER BY id DESC LIMIT 1");
            $next->execute([$docId]);
            $next = $next->fetch(PDO::FETCH_ASSOC);
            $db->prepare("UPDATE as_document SET current_version=?, current_version_id=?, updated_at=NOW() WHERE id=?")
               ->execute([$next['version'] ?? null, $next['id'] ?? null, $docId]);
        }
        $db->prepare("INSERT INTO page_change_log (page_name, summary, detail, changed_at, created_by)
                      VALUES ('views/ADM/as_document_management.php', ?, ?, NOW(), ?)")
           ->execute(['永久刪除改版紀錄（傳錯版本）',
               "doc_no={$doc['doc_no']} doc_name={$doc['doc_name']} version={$ver['version']}",
               $currentCname ?: $currentUserName]);
        $db->commit();
    } catch (Exception $e) { $db->rollBack(); jout(['status'=>'error','message'=>$e->getMessage()]); }

    // 刪該版本自己的檔案(文件檔/申請單/預覽快取)，同資料夾內其他版本檔名不同不受影響
    $dir = asDocDir($db, $docId);
    foreach ([$ver['file_name'], $ver['view_file_name'], $ver['apply_form_file_name']] as $fn) {
        if (!$fn) continue;
        @unlink($dir . DIRECTORY_SEPARATOR . $fn);
        @unlink($dir . DIRECTORY_SEPARATOR . 'preview_' . pathinfo($fn, PATHINFO_FILENAME) . '.pdf');
    }
    jout(['status'=>'success']);

// ══════════════ 下載：某版本文件 / 申請單 / 目前版 ══════════════
case 'download':
    $verId = (int)($_GET['version_id'] ?? 0);
    $which = in_array($_GET['which'] ?? 'file', ['apply','view'], true) ? $_GET['which'] : 'file'; // file(下載版) | view(檢視版) | apply
    if ($verId<=0) { http_response_code(400); exit('bad request'); }
    $st = $db->prepare("SELECT v.*, d.doc_no, d.doc_name FROM as_document_version v JOIN as_document d ON d.id=v.doc_id WHERE v.id=?");
    $st->execute([$verId]);
    $v = $st->fetch(PDO::FETCH_ASSOC);
    if (!$v) { http_response_code(404); exit('版本不存在'); }
    $dir = asDocDir($db, (int)$v['doc_id']);
    $inline = (($_GET['inline'] ?? '') === '1');
    // 權限分流：inline 預覽=檢閱權；下載原檔=獨立「下載」權限（asdoc_download）
    if (!asCan($inline ? 'view' : 'download')) {
        http_response_code(403); header('Content-Type: text/plain; charset=utf-8');
        exit($inline ? '無檢閱權限' : '無下載權限（下載原檔需「下載」權限，檢閱者請用線上預覽）');
    }
    // 已廢止的文件：檔案只有管理員能開（避免作廢版本繼續在現場流通）
    if (asObsoleteBlocked($db, (int)$v['doc_id'])) {
        http_response_code(403); header('Content-Type: text/plain; charset=utf-8');
        exit('此文件已廢止，僅管理員可開啟或預覽檔案');
    }
    if ($which === 'apply') {
        $fname = $v['apply_form_file_name'];
        $oname = $v['apply_form_original_name'] ?: $v['apply_form_file_name'];
        if (!$fname) { http_response_code(404); exit('此版本無申請單'); }
    } else {
        // 雙版本：線上預覽(inline)一律優先用檢視版、下載原檔一律優先用下載版；
        // 只上傳一種時兩邊都退回用同一個檔（asVerFile 統一處理，呼叫端不要自己判斷）
        $want = ($which === 'view' || $inline) ? 'view' : 'download';
        [$fname, $oname] = asVerFile($v, $want);
    }
    if (!$fname) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit('此版本未上傳文件檔（補登資料，可用「改版」補上檔案）'); }
    // 下載檔名一律改為「文件編號 文件名稱-版次」，副檔名沿用原檔（僅套用於文件本檔，申請單維持原檔名）
    if ($which !== 'apply') {
        $ext = pathinfo($oname, PATHINFO_EXTENSION);
        $base = trim(($v['doc_no'] ?? '') . ' ' . ($v['doc_name'] ?? ''));
        $ver  = trim((string)($v['version'] ?? ''));
        if ($base !== '') {
            $oname = $base . ($ver !== '' ? ('-' . $ver) : '') . ($ext !== '' ? ('.' . $ext) : '');
            // 定界字元用「~」：用「/」時字元類別裡那個沒跳脫的「/」會被當成結束定界字元，
            // 在 Apache 這邊的 PHP 直接編譯失敗回 null＝下載檔名整個變空（2026-09-10 實測修正）
            $oname = preg_replace('~[\\\\/:*?"<>|]~', '_', $oname);
        }
    }
    // 線上預覽：Office 檔先轉 PDF 快取再 inline 串流
    if ($inline) {
        $fext = strtolower(pathinfo($fname, PATHINFO_EXTENSION));
        if (in_array($fext, ['doc','docx','xls','xlsx','ppt','pptx','odt','ods'], true)) {
            $cache = asPreviewPdf($db, (int)$v['doc_id'], $fname);
            if ($cache) {
                asStream($cache, preg_replace('/\.[^.]+$/', '', $oname) . '.pdf', true);
            }
            // 轉檔失敗：有下載權限者落回下載原檔；純檢閱者回錯誤（不可經預覽管道取得原檔）
            if (!asCan('download')) {
                http_response_code(500); header('Content-Type: text/plain; charset=utf-8');
                exit('預覽產生失敗（轉檔錯誤），請聯絡文管人員');
            }
        }
    }
    asStream($dir.DIRECTORY_SEPARATOR.$fname, $oname, $inline);
    break;

// ══════════════ 權限規則 ══════════════
case 'get_perms':
    $docId = (int)($_GET['doc_id'] ?? 0);
    if ($docId<=0) jout(['status'=>'error','message'=>'無效 ID']);
    $st = $db->prepare("SELECT p.*, dep.name AS dept_name, pos.name AS position_name
                        FROM as_doc_perm p
                        LEFT JOIN department dep ON dep.id=p.department_id
                        LEFT JOIN position pos ON pos.id=p.position_id
                        WHERE p.doc_id=? ORDER BY p.id");
    $st->execute([$docId]);
    jout(['status'=>'success','data'=>$st->fetchAll(PDO::FETCH_ASSOC)]);

case 'save_perms':
    $docId = (int)($_POST['doc_id'] ?? 0);
    $rows  = json_decode($_POST['rows'] ?? '[]', true);
    if ($docId<=0) jout(['status'=>'error','message'=>'無效 ID']);
    if (!is_array($rows)) $rows = [];
    $db->beginTransaction();
    try {
        $db->prepare("DELETE FROM as_doc_perm WHERE doc_id=?")->execute([$docId]);
        $ins = $db->prepare("INSERT INTO as_doc_perm (doc_id,perm_type,department_id,position_id,min_level,can_read,can_download,can_update,can_delete)
                             VALUES (?,?,?,?,?,?,?,?,?)");
        foreach ($rows as $r) {
            $ptype = ($r['perm_type'] ?? 'position')==='level' ? 'level' : 'position';
            $dep   = ($r['department_id'] ?? '')!=='' ? (int)$r['department_id'] : null;
            $pos   = ($ptype==='position' && ($r['position_id'] ?? '')!=='') ? (int)$r['position_id'] : null;
            $minl  = ($ptype==='level' && ($r['min_level'] ?? '')!=='') ? (int)$r['min_level'] : null;
            $ins->execute([$docId,$ptype,$dep,$pos,$minl,
                !empty($r['can_read'])?1:0, !empty($r['can_download'])?1:0,
                !empty($r['can_update'])?1:0, !empty($r['can_delete'])?1:0]);
        }
        $db->commit();
        jout(['status'=>'success']);
    } catch (Exception $e) { $db->rollBack(); jout(['status'=>'error','message'=>$e->getMessage()]); }

// ══════════════ 系統設定（NAS 路徑 / AS 負責人 / 代理人 / 申請單範本） ══════════════
// ══════════════ 結構總覽列印：公司全名＋綁定的 AS 文件編號 ══════════════
// 依 ai-rules/16：大標題＝本公司全名（customer_list.is_own_company=1，禁寫死）、
// 表頭＝已綁定 AS 文件的「表單名稱」、頁尾右下＝該文件編號
case 'tree_print_meta':
    $pendId = (int)asGetSetting($db,'as_doc_tree_pending_id');
    $pending = null;
    if ($pendId > 0) {
        require_once __DIR__ . '/../common/approval_lib.php';
        $rec = eg_approval_latest($db, 'as_doc_tree', 0, 'approve');
        if ($rec && $rec['status']==='pending') $pending = ['id'=>(int)$rec['id'],'submitted_at'=>substr((string)$rec['submitted_at'],0,16),'submitted_by_name'=>$rec['submitted_by_name']];
        else asSetSetting($db,'as_doc_tree_pending_id','0');
    }
    jout(['status'=>'success',
          'company_name'=>asOwnCompanyName($db),
          'as_doc'=>asTreeBoundDoc($db),
          'auto_approve'=>asGetSetting($db,'as_doc_tree_auto_approve')==='1',
          'exclude_ids'=>asTreeExcludeIds($db),
          'approved'=>json_decode(asGetSetting($db,'as_doc_tree_approved') ?: 'null', true),
          'pending'=>$pending,
          'as_docs'=>$db->query("SELECT id, doc_no, doc_name FROM as_document WHERE is_deleted=0 ORDER BY doc_no")->fetchAll(PDO::FETCH_ASSOC)]);

// ══════════════ 結構總覽「網頁」欄：哪一份文件已經網頁化，以及這個人有沒有權限開 ══════════════
// 判定一律走共用庫 asdoc_page_lib.php（與 as_flow_guide.php 同一份來源，鐵律4 不各自刻一份）。
// 使用者拍板：**表單簽核設計器（form_signer）只是紙本簽好再補送掃描檔的流程，不算電子化**，這裡排除。
// 權限：有登記進選單的頁面＝比照左側選單的判定（沒權限的人只看到灰字「無權限」，拿不到網址）；
//       沒登記的帶參數子頁（線上表單填寫頁、總覽表列印版）屬本模組自己的子頁，用本頁的檢視權限。
// 本欄只在畫面上看，**列印版（文件管制總覽表）不帶**——列印是另一套 treePrintBody() 自己組的表格。
case 'tree_web_pages':
    require_once __DIR__ . '/../common/asdoc_page_lib.php';
    require_once __DIR__ . '/../common/role_features_helper.php';
    $pmap = eg_asdoc_page_map($db, ['skip_sources' => ['form_signer']]);
    /* 空白表單列印的深連結（只有做過「列印空白表單」的模組才有，見 eg_asdoc_blank_print_map 註解）。
       清單的「檢視」鈕拿它當第一順位：有就開空白表單列印，沒有就退回開模組頁面。 */
    $bmap = eg_asdoc_blank_print_map($db, $pmap);
    $outp = [];
    foreach ($pmap as $did => $m) {
        // 權限看 perm_url（連結目標沒登記進選單時才會有），否則看連結本身
        $ptarget = ($m['perm_url'] ?? '') !== '' ? $m['perm_url'] : $m['url'];
        $can = eg_asdoc_page_registered($db, $ptarget)
             ? eg_asdoc_page_can_open($db, $currentUserId, $ptarget)
             : asCan('view');
        // 沒權限開那一頁的人連網址都不回（含空白列印的深連結——它進去的是同一頁）
        $outp[(string)$did] = ['name' => $m['name'], 'can' => $can ? 1 : 0]
                            + ($can ? ['url' => $m['url']] : [])
                            + ($can && isset($bmap[(int)$did]) ? ['blank_url' => $bmap[(int)$did]] : []);
    }
    jout(['status'=>'success','pages'=>$outp]);

case 'save_tree_auto':
    // 自動核准＝繞過簽核的設定，AS負責人（只有 settings 權）不可使用，限管理員（2026-11-16 交接頁）
    if (!asIsAdmin()) jout(['status'=>'error','message'=>'結構總覽自動核准設定僅限 AS 管理員']);
    asSetSetting($db, 'as_doc_tree_auto_approve', ($_POST['auto'] ?? '0')==='1' ? '1' : '0');
    jout(['status'=>'success']);

// 文件管制總覽表的「列印排除項目」：只存使用者勾選的那幾份，子文件列印當下才展開
case 'save_tree_exclude':
    $ids = array_values(array_unique(array_filter(array_map('intval',
             explode(',', (string)($_POST['ids'] ?? ''))))));
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $db->prepare("SELECT id FROM as_document WHERE id IN ($in) AND is_deleted=0");
        $st->execute($ids);
        $ok = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if (count($ok) !== count($ids)) jout(['status'=>'error','message'=>'排除清單中有不存在或已刪除的文件，請重新整理後再試']);
        $ids = $ok;
    }
    asSetSetting($db, 'as_doc_tree_exclude_ids', implode(',', $ids));
    jout(['status'=>'success','exclude_ids'=>$ids]);

// 送出審核（未開「自動核可」時）：留 approval_record＋發待簽核通知給最高核准人員（ai-rules/17）
case 'tree_submit_approval':
    require_once __DIR__ . '/../common/approval_lib.php';
    require_once __DIR__ . '/../common/org_role_lib.php';
    $pages = json_decode((string)($_POST['pages'] ?? '[]'), true);
    if (!is_array($pages) || !$pages) jout(['status'=>'error','message'=>'沒有可送審的內容']);
    // 各階的修改簽章人可能不同（依任期回推），逐頁解析後存進快照；任期沒涵蓋的日期用畫面手選的人遞補
    $terms  = asEditorTerms($db);
    $fbId   = (int)($_POST['editor_id'] ?? 0);
    $fbName = '';
    if ($fbId) { $st = $db->prepare("SELECT user_cname FROM `user` WHERE id=?"); $st->execute([$fbId]); $fbName = (string)($st->fetchColumn() ?: ''); }
    foreach ($pages as $i => $p) {
        $e = asEditorOfDate($terms, (string)($p['date'] ?? ''));
        $pages[$i]['editor_id']   = $e ? $e['id']   : $fbId;
        $pages[$i]['editor_name'] = $e ? $e['name'] : $fbName;
        if ($pages[$i]['editor_name'] === '')
            jout(['status'=>'error','message'=>($p['level'] ?? '').'（'.($p['date'] ?? '').'）沒有對應的修改簽章人員，請設定任期或於下拉選擇']);
    }
    $edId = (int)$pages[0]['editor_id']; $edName = (string)$pages[0]['editor_name'];   // 相容舊快照欄位
    $ap = eg_org_user($db, 'top_approver');
    if (!$ap) jout(['status'=>'error','message'=>'尚未綁定「最高核准人員」，請先至組織角色設定頁設定']);

    $old = eg_approval_latest($db, 'as_doc_tree', 0, 'approve');
    if ($old && $old['status']==='pending') jout(['status'=>'error','message'=>'已有一筆審核中的送審，請等待核准或退回']);

    $apId = eg_approval_submit($db, 'as_doc_tree', 0, 'approve', $currentUserId, $currentCname);
    asSetSetting($db, 'as_doc_tree_pending_id', (string)$apId);
    asSetSetting($db, 'as_doc_tree_pending', json_encode([
        'approval_id'=>$apId, 'pages'=>$pages, 'editor_id'=>$edId, 'editor_name'=>$edName,
        // 排除項目一起入快照：核准人在審核頁看到的內容＝核准後實際會印的內容
        'exclude_ids'=>asTreeExcludeIds($db),
        'approver_id'=>(int)$ap['id'], 'approver_name'=>$ap['user_cname'],
        'submitted_by'=>$currentUserId, 'submitted_by_name'=>$currentCname, 'submitted_at'=>date('Y-m-d H:i'),
    ], JSON_UNESCAPED_UNICODE));

    // 通知（點進去＝結構總覽審核頁，內容完整可看＋核准/退回鈕）
    $lvTxt = implode('、', array_map(fn($p)=>($p['level'].'（'.$p['count'].'份，最新修改 '.$p['date'].'，修改簽章 '.$p['editor_name'].'）'), $pages));
    $title = 'AS 文件結構總覽待核准';
    $content = $currentCname.' 送出「文件管制總覽表」變更請核准：'.$lvTxt.'。';
    $db->prepare("UPDATE live_event SET enddate = DATE_SUB(CURDATE(), INTERVAL 1 DAY)
                  WHERE ref_type='AS_TREE_APPROVAL' AND (enddate IS NULL OR enddate >= CURDATE())")->execute();
    $db->prepare("INSERT INTO live_event (eventdate, enddate, title, content, status, created_by, source, show_status_to_others, ref_type, ref_id)
                  VALUES (CURDATE(), NULL, ?, ?, 0, ?, 'AS文件結構總覽', 1, 'AS_TREE_APPROVAL', ?)")
       ->execute([$title, $content, $currentUserId, $apId]);
    $eventId = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO live_event_target (live_event_id, target_type, target_id, mode) VALUES (?, 'user', ?, 'sign')")
       ->execute([$eventId, (int)$ap['id']]);
    eg_approval_set_live_event($db, $apId, $eventId);
    try {
        require_once __DIR__ . '/../push/push_send.php';
        eg_push_send_to_users($db, eg_push_event_recipients($db, $eventId), ['title'=>$title, 'body'=>mb_substr($content,0,480)]);
    } catch (Throwable $e) {}
    jout(['status'=>'success','pending'=>['id'=>$apId,'submitted_at'=>date('Y-m-d H:i'),'submitted_by_name'=>$currentCname]]);

// 核准／退回（由審核檢視頁按鈕呼叫）：核准才把快照轉正，列印才會蓋章
case 'tree_approval_decide':
    require_once __DIR__ . '/../common/approval_lib.php';
    $apId = (int)($_POST['approval_id'] ?? 0);
    $dec  = ($_POST['decision'] ?? '')==='approved' ? 'approved' : 'rejected';
    $note = trim((string)($_POST['note'] ?? ''));
    if ($dec==='rejected' && $note==='') jout(['status'=>'error','message'=>'退回必須填寫原因']);
    $snap = json_decode(asGetSetting($db,'as_doc_tree_pending') ?: 'null', true);
    if (!$snap || (int)($snap['approval_id'] ?? 0) !== $apId) jout(['status'=>'error','message'=>'找不到對應的送審內容（可能已被處理）']);
    if ((int)$snap['approver_id'] !== $currentUserId && !$asIsRoleAdmin) jout(['status'=>'error','message'=>'只有指定的核准人員可以決行']);

    $res = eg_approval_decide($db, $apId, $currentUserId, $currentCname, $dec, $note ?: null);
    if (!$res['success']) jout(['status'=>'error','message'=>$res['message']]);
    if ($dec === 'approved') {
        $snap['approved_at'] = date('Y-m-d H:i');
        $snap['approver_name'] = $currentCname;
        asSetSetting($db, 'as_doc_tree_approved', json_encode($snap, JSON_UNESCAPED_UNICODE));
    }
    asSetSetting($db, 'as_doc_tree_pending', '');
    asSetSetting($db, 'as_doc_tree_pending_id', '0');
    // 舊通知結束＋回發結果通知給送審者（ai-rules/17 第五條）
    $db->prepare("UPDATE live_event SET enddate = DATE_SUB(CURDATE(), INTERVAL 1 DAY)
                  WHERE ref_type='AS_TREE_APPROVAL' AND ref_id=? AND (enddate IS NULL OR enddate >= CURDATE())")->execute([$apId]);
    $rTitle = $dec==='approved' ? 'AS 文件結構總覽已核准' : 'AS 文件結構總覽被退回';
    $rBody  = $dec==='approved' ? ($currentCname.' 已核准文件結構總覽，列印時會顯示簽章。'.($note?'（意見：'.$note.'）':''))
                                : ($currentCname.' 退回文件結構總覽，原因：'.$note.'，請修正後重新送出審核。');
    $db->prepare("INSERT INTO live_event (eventdate, enddate, title, content, status, created_by, source, show_status_to_others, ref_type, ref_id)
                  VALUES (CURDATE(), NULL, ?, ?, 0, NULL, 'AS文件結構總覽', 1, 'AS_TREE_RESULT', ?)")
       ->execute([$rTitle, $rBody, $apId]);
    $rEid = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO live_event_target (live_event_id, target_type, target_id, mode) VALUES (?, 'user', ?, 'read')")
       ->execute([$rEid, (int)$snap['submitted_by']]);
    try {
        require_once __DIR__ . '/../push/push_send.php';
        eg_push_send_to_users($db, eg_push_event_recipients($db, $rEid), ['title'=>$rTitle, 'body'=>mb_substr($rBody,0,480)]);
    } catch (Throwable $e) {}
    jout(['status'=>'success','message'=>$dec==='approved'?'已核准':'已退回']);

// 結構總覽列印的簽章人：核准＝組織綁定「最高核准人員」；修改＝user_permissions 指派為「AS負責人」者
// dates=YYYY-MM-DD,... （各階最新修改日期）；每人回傳各日期是否可簽（在職＋當天沒請假/留停）
case 'tree_signers':
    $dates = array_values(array_filter(array_map('trim', explode(',', (string)($_GET['dates'] ?? ''))),
                                       fn($d)=>preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)));
    require_once __DIR__ . '/../common/org_role_lib.php';
    require_once __DIR__ . '/../common/leave_lib.php';
    require_once __DIR__ . '/../common/user_active_lib.php';

    /** 某人在各日期能否簽章（不在職＝全部不可；當天有請假/留停＝該日不可） */
    $availOf = function(int $uid) use ($db, $dates): array {
        $out = [];
        if (!eg_user_is_active($db, $uid)) {
            foreach ($dates as $d) $out[$d] = ['ok'=>false, 'why'=>'非在職（離職／留職停薪）'];
            return $out;
        }
        foreach ($dates as $d) {
            $busy = eg_leave_user_busy_in_range($db, $uid, $d.' 00:00:00', $d.' 23:59:59');
            $out[$d] = $busy ? ['ok'=>false, 'why'=>($busy['leave_name'] ?: '請假').'（'.substr($busy['start_datetime'],0,10).'~'.substr($busy['end_datetime'],0,10).'）']
                             : ['ok'=>true, 'why'=>''];
        }
        return $out;
    };

    // 核准：組織綁定 top_approver（設定頁 views/admin/org_role_setting.php，禁寫死人名）
    $ap = eg_org_user($db, 'top_approver');
    $approver = $ap ? ['id'=>(int)$ap['id'], 'name'=>$ap['user_cname'], 'avail'=>$availOf((int)$ap['id'])] : null;

    // 修改：AS負責人（as_doc 模組角色 asdoc_editor）——個人指派(user_roles)優先，無個人指派才看職稱指派
    $personal = [];  // uid => [role_code,...]
    $st = $db->query("SELECT ur.user_id, r.role_code FROM user_roles ur
                      JOIN roles r ON r.role_id=ur.role_id AND r.is_system=0 AND r.module='as_doc'");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $personal[(int)$r['user_id']][] = $r['role_code'];
    $byPos = [];
    $st = $db->query("SELECT m.user_id, r.role_code FROM user_department_position_map m
                      JOIN position_roles pr ON " . RF_PR_JOIN_COND . "
                      JOIN roles r ON r.role_id=pr.role_id AND r.module='as_doc'");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $byPos[(int)$r['user_id']][] = $r['role_code'];

    $editorIds = [];
    foreach (array_unique(array_merge(array_keys($personal), array_keys($byPos))) as $uid) {
        $eff = !empty($personal[$uid]) ? $personal[$uid] : ($byPos[$uid] ?? []);
        if (in_array('asdoc_editor', $eff, true)) $editorIds[] = (int)$uid;
    }
    $editors = [];
    if ($editorIds) {
        $ph = implode(',', array_fill(0, count($editorIds), '?'));
        $st = $db->prepare("SELECT id, user_cname FROM user WHERE id IN ($ph) ORDER BY user_cname");
        $st->execute($editorIds);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $editors[] = ['id'=>(int)$u['id'], 'name'=>$u['user_cname'], 'avail'=>$availOf((int)$u['id'])];
        }
    }
    // 任期回推：各階簽章日期對應「當時」的修改簽章人（沒設任期涵蓋的日期才用畫面手選的人）
    $terms  = asEditorTerms($db);
    $byDate = [];
    foreach ($dates as $d) { $e = asEditorOfDate($terms, $d); if ($e) $byDate[$d] = $e; }
    jout(['status'=>'success', 'approver'=>$approver, 'editors'=>$editors, 'dates'=>$dates,
          'by_date'=>$byDate, 'has_terms'=>count($terms) > 0]);

// 任期設定：清單＋可選人員（含已離職者——歷史任期本來就可能是已離職的人）
case 'tree_editor_terms':
    require_once __DIR__ . '/../common/people_lib.php';
    $cand = [];
    foreach (eg_people_list($db, ['all_posts'=>true]) as $p) {   // 一個職務一列：主職與兼任都要能選
        $cand[] = ['id'=>(int)$p['id'], 'key'=>(int)$p['id'].':'.(int)($p['dept_id'] ?? 0), 'name'=>$p['user_cname'],
                   'label'=>trim(($p['dept_name'] ?? '').' '.($p['position_name'] ?? '').' '.$p['user_cname'])];
    }
    // 已離職者 people_lib 一律不列（鐵則），但任期是歷史紀錄，需另行補上並標示
    $st = $db->query("SELECT u.id, u.user_cname, d.name AS dept_name
                      FROM `user` u
                      LEFT JOIN user_department_position_map m ON m.id = (SELECT m2.id FROM user_department_position_map m2 WHERE m2.user_id=u.id ORDER BY m2.is_main DESC, m2.id ASC LIMIT 1)
                      LEFT JOIN department d ON d.id = m.department_id
                      WHERE u.state = 0 ORDER BY u.user_cname");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $cand[] = ['id'=>(int)$u['id'], 'key'=>(int)$u['id'].':0', 'name'=>$u['user_cname'],
                   'label'=>trim(($u['dept_name'] ?? '').' '.$u['user_cname'].'（已離職）')];
    }
    jout(['status'=>'success', 'terms'=>asEditorTerms($db), 'candidates'=>$cand]);

case 'save_tree_editor_terms':
    asEditorTermEnsure($db);          // DDL 先做完再開 transaction（DDL 會隱式 commit）
    $rows = json_decode((string)($_POST['terms'] ?? '[]'), true);
    if (!is_array($rows)) jout(['status'=>'error','message'=>'資料格式錯誤']);
    $clean = [];
    foreach ($rows as $i => $r) {
        $uid = (int)($r['user_id'] ?? 0);
        $sd  = trim((string)($r['start_date'] ?? ''));
        $ed  = trim((string)($r['end_date'] ?? ''));
        if (!$uid) continue;                                   // 沒選人的空列直接略過
        foreach ([[$sd,'起日'],[$ed,'迄日']] as [$v,$lb])
            if ($v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) jout(['status'=>'error','message'=>"第".($i+1)."列的{$lb}格式不正確"]);
        if ($sd !== '' && $ed !== '' && $sd > $ed) jout(['status'=>'error','message'=>"第".($i+1)."列：起日不可晚於迄日"]);
        $s = $db->prepare("SELECT user_cname FROM `user` WHERE id=?"); $s->execute([$uid]);
        $nm = $s->fetchColumn();
        if ($nm === false) jout(['status'=>'error','message'=>"第".($i+1)."列的人員不存在"]);
        $clean[] = ['role'=>(($r['role'] ?? '')==='deputy'?'deputy':'owner'), 'dept_id'=>(int)($r['dept_id'] ?? 0), 'user_id'=>$uid, 'name'=>$nm, 'start'=>$sd, 'end'=>$ed, 'note'=>mb_substr(trim((string)($r['note'] ?? '')),0,100)];
    }
    // 任期不可重疊：同一天有兩個負責人時無法判斷該蓋誰的章
    foreach ($clean as $a => $x) foreach ($clean as $b => $y) {
        if ($b <= $a || $x['role'] !== $y['role']) continue;      // 重疊只在同身分內檢查（代理人本來就可與負責人同期）
        $xs = $x['start'] ?: '0001-01-01'; $xe = $x['end'] ?: '9999-12-31';
        $ys = $y['start'] ?: '0001-01-01'; $ye = $y['end'] ?: '9999-12-31';
        if ($xs <= $ye && $ys <= $xe)
            jout(['status'=>'error','message'=>"任期重疊：{$x['name']} 與 {$y['name']} 的期間有交集，請調整起訖日"]);
    }
    try {
        $db->beginTransaction();
        $db->exec("DELETE FROM as_doc_editor_term");
        $ins = $db->prepare("INSERT INTO as_doc_editor_term (user_id, role, dept_id, start_date, end_date, note) VALUES (?,?,?,?,?,?)");
        foreach ($clean as $c) $ins->execute([$c['user_id'], $c['role'], $c['dept_id'] ?: null, $c['start'] ?: null, $c['end'] ?: null, $c['note']]);
        $db->commit();
    } catch (Exception $e) { if ($db->inTransaction()) $db->rollBack(); jout(['status'=>'error','message'=>$e->getMessage()]); }
    asSyncOwnerFromTerms($db);
    jout(['status'=>'success','message'=>'已儲存任期設定','terms'=>asEditorTerms($db)]);

case 'save_tree_as_doc':
    $docId = (int)($_POST['as_doc_id'] ?? 0);
    if ($docId > 0) {
        $s = $db->prepare("SELECT COUNT(*) FROM as_document WHERE id=? AND is_deleted=0");
        $s->execute([$docId]);
        if (!$s->fetchColumn()) jout(['status'=>'error','message'=>'找不到該 AS 文件']);
    }
    asSetSetting($db, 'as_doc_tree_print_as_doc_id', (string)$docId);
    jout(['status'=>'success','message'=>$docId ? '已綁定' : '已解除綁定','as_doc'=>asTreeBoundDoc($db)]);

case 'get_settings':
    asSyncOwnerFromTerms($db);
    $ownerId = asGetSetting($db,'as_doc_owner_user_id');
    $deputyId = asGetSetting($db,'as_doc_deputy_user_id');
    $names = [];
    foreach ([$ownerId,$deputyId] as $uid) {
        if ($uid!=='') {
            $s=$db->prepare("SELECT user_cname FROM user WHERE id=?"); $s->execute([(int)$uid]);
            $names[$uid]=$s->fetchColumn() ?: '';
        }
    }
    jout(['status'=>'success','data'=>[
        'nas_dir'=>asGetSetting($db,'as_doc_nas_dir'),
        'owner_user_id'=>$ownerId, 'owner_name'=>$ownerId!==''?($names[$ownerId]??''):'',
        'deputy_user_id'=>$deputyId, 'deputy_name'=>$deputyId!==''?($names[$deputyId]??''):'',
        'owner_label'=>asTermLabel($db,'owner'), 'deputy_label'=>asTermLabel($db,'deputy'),
        'apply_form_tpl'=>asGetSetting($db,'as_doc_apply_form_tpl'),
    ]]);

case 'save_settings':
    $nas    = trim($_POST['nas_dir'] ?? '');
    if ($nas!=='') asSetSetting($db,'as_doc_nas_dir',$nas);
    // AS 負責人／代理人不在這裡改：一律由「任期」決定（asSyncOwnerFromTerms）
    jout(['status'=>'success']);

case 'upload_template':
    if (asDocRoot($db)==='') jout(['status'=>'error','message'=>'尚未設定 NAS 路徑']);
    if (!isset($_FILES['file']) || $_FILES['file']['error']!==UPLOAD_ERR_OK) jout(['status'=>'error','message'=>'請選擇範本檔']);
    $ext = asSafeExt($_FILES['file']['name']);
    if (!$ext) jout(['status'=>'error','message'=>'不允許此檔案類型']);
    $dir = asTplDir($db);
    if (!is_dir($dir) && !mkdir($dir,0777,true)) jout(['status'=>'error','message'=>'無法建立範本資料夾']);
    $fname = 'apply_form_tpl_'.date('Ymd_His').'.'.$ext;
    if (!move_uploaded_file($_FILES['file']['tmp_name'], $dir.DIRECTORY_SEPARATOR.$fname)) jout(['status'=>'error','message'=>'寫入失敗']);
    asSetSetting($db,'as_doc_apply_form_tpl',$fname);
    jout(['status'=>'success','file'=>$fname]);

case 'download_template':
    $tpl = asGetSetting($db,'as_doc_apply_form_tpl');
    if ($tpl==='') { http_response_code(404); exit('尚未上傳申請單範本'); }
    asStream(asTplDir($db).DIRECTORY_SEPARATOR.$tpl, '文件制修申請單_範本.'.pathinfo($tpl,PATHINFO_EXTENSION));
    break;

// ══════════════ 部門文件代碼（編號用；一部門可多組，如 資材課=PD廠內/PH委外） ══════════════
case 'save_dept_codes':
    $rows = json_decode($_POST['rows'] ?? '[]', true);
    if (!is_array($rows)) jout(['status'=>'error','message'=>'格式錯誤']);
    $db->beginTransaction();
    try {
        $db->exec("DELETE FROM as_dept_code");
        // sort_order=列表順序。同代碼對應多部門時，排序最前者＝由編號反查部門的「預設」
        $ins = $db->prepare("INSERT IGNORE INTO as_dept_code (department_id, code, label, sort_order) VALUES (?,?,?,?)");
        $sort = 0;
        foreach ($rows as $r) {
            $dId  = (int)($r['department_id'] ?? 0);
            $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($r['code'] ?? '')));
            $label= trim((string)($r['label'] ?? '')) ?: null;
            if ($dId > 0 && $code !== '') $ins->execute([$dId, $code, $label, ($sort += 10)]);
        }
        $db->commit();
        jout(['status'=>'success']);
    } catch (Exception $e) { $db->rollBack(); jout(['status'=>'error','message'=>$e->getMessage()]); }

/* ══════════════ 改版時一併變更文件編號與所屬部門（2026-09-22 使用者交辦） ══════════════
 *
 * 為什麼綁在「改版」裡：改編號在文件管制上本來就是一次文件異動，要留改版紀錄、要開制修申請單；
 * 做成獨立按鈕的話就會出現「編號改了卻沒有任何版次紀錄」，紙本與系統對不起來。
 *
 * 編號的實際結構（**不是「開頭數字＝階層」**，這點一定要先知道，否則建議出來的號會是錯的）：
 *   2-SM-01      二階（程序書）　＝ 冊別數字 - 部門代碼 - 該部門底下第幾份
 *   2-SM-01-05   四階（表單）　　＝ 母文件編號 - 該程序書底下第幾份
 *   實測：二階 44 份裡有 10 份是 3 開頭、四階 120 份裡有 26 份是 3 開頭，
 *   而三階文件全庫 0 份——所以開頭那個數字是「冊別」不是階層，
 *   四階的新編號一律由**母文件**推導（跟著母文件走），不可以自己用階層拼一個數字出來。
 *
 * 使用者定的規則：
 *   ①只有管理員可用，且要輸入管理員操作確認密碼 ②改編號＝同時改所屬部門，部門用選的
 *   ③文件階層沿用原有階層、不可修改 ④選完自動建議「該範圍最後一號 +1」
 *   ⑤後面的序號仍可自己改（例 2-TD-01-02 改到業務課，中段 -01 指的是 2-SM-01 這份程序書）
 */

/** 改編號跳窗要的基本資料：目前狀態、可選部門（含文件代碼）、有幾份子文件會被連帶改到 */
case 'renumber_meta': {
    if (!asIsAdmin()) jout(['status'=>'error','message'=>'只有 AS 文件管理員可以變更文件編號']);
    $docId = (int)($_GET['doc_id'] ?? 0);
    $st = $db->prepare("SELECT d.*, dp.name AS dept_name, p.doc_no AS parent_doc_no, p.doc_name AS parent_doc_name
                        FROM as_document d
                        LEFT JOIN department dp ON dp.id = d.department_id
                        LEFT JOIN as_document p ON p.id = d.parent_doc_id
                        WHERE d.id=? AND d.is_deleted=0");
    $st->execute([$docId]);
    $doc = $st->fetch(PDO::FETCH_ASSOC);
    if (!$doc) jout(['status'=>'error','message'=>'文件不存在']);

    // 只列「已設定文件代碼」的部門——沒有代碼就組不出編號，列出來只會讓人選了之後卡住
    $depts = [];
    foreach ($db->query("SELECT c.department_id, c.code, c.label, dp.name AS dept_name
                         FROM as_dept_code c JOIN department dp ON dp.id=c.department_id
                         ORDER BY dp.sort_order, dp.id, c.sort_order, c.id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $did = (int)$r['department_id'];
        if (!isset($depts[$did])) $depts[$did] = ['id'=>$did, 'name'=>$r['dept_name'], 'codes'=>[]];
        $depts[$did]['codes'][] = ['code'=>$r['code'], 'label'=>(string)($r['label'] ?? '')];
    }

    $cSt = $db->prepare("SELECT COUNT(*) FROM as_document WHERE parent_doc_id=? AND is_deleted=0");
    $cSt->execute([$docId]);

    // 有沒有設定操作確認密碼、會不會一送出就被鎖定狀態擋下——先講清楚比按了才說好
    require_once __DIR__ . '/../common/confirm_password_lib.php';
    $lock = eg_confirm_password_lockout_status($db, (int)$currentUserId, 'asdoc_renumber');

    jout(['status'=>'success',
        'doc' => ['id'=>(int)$doc['id'], 'doc_no'=>$doc['doc_no'], 'doc_name'=>$doc['doc_name'],
                  'doc_level'=>$doc['doc_level'], 'department_id'=>(int)$doc['department_id'],
                  'dept_name'=>(string)($doc['dept_name'] ?? ''),
                  'parent_doc_id'=>(int)($doc['parent_doc_id'] ?? 0),
                  'parent_doc_no'=>(string)($doc['parent_doc_no'] ?? ''),
                  'parent_doc_name'=>(string)($doc['parent_doc_name'] ?? '')],
        'depts' => array_values($depts),
        'child_count' => (int)$cSt->fetchColumn(),
        'pw_allowed' => eg_confirm_password_allowed($db, (int)$currentUserId),
        'pw_locked'  => $lock['locked'] ? $lock['until'] : null,
    ]);
}

/**
 * 選好部門／代碼之後，回「這個範圍底下可以掛的母文件」與「建議的新編號」。
 * 四階：母文件＝該部門的上階文件，建議號＝母編號 + 下一個 2 位序號。
 * 其他階：建議號＝ {原編號的冊別數字}-{新代碼}-{該前綴下一個 2 位序號}
 *   ——冊別數字刻意沿用原編號而不是由階層推導，理由見上方區塊註解。
 */
case 'renumber_suggest': {
    if (!asIsAdmin()) jout(['status'=>'error','message'=>'只有 AS 文件管理員可以變更文件編號']);
    $docId    = (int)($_GET['doc_id'] ?? 0);
    $deptId   = (int)($_GET['department_id'] ?? 0);
    $code     = strtoupper(trim($_GET['code'] ?? ''));
    $parentId = (int)($_GET['parent_doc_id'] ?? 0);

    $st = $db->prepare("SELECT * FROM as_document WHERE id=? AND is_deleted=0");
    $st->execute([$docId]);
    $doc = $st->fetch(PDO::FETCH_ASSOC);
    if (!$doc) jout(['status'=>'error','message'=>'文件不存在']);
    if ($deptId <= 0 || $code === '') jout(['status'=>'error','message'=>'請先選擇部門與文件代碼']);

    $ck = $db->prepare("SELECT COUNT(*) FROM as_dept_code WHERE department_id=? AND code=?");
    $ck->execute([$deptId, $code]);
    if (!$ck->fetchColumn()) jout(['status'=>'error','message'=>'此部門沒有這個文件代碼']);

    $isChild = ((string)$doc['doc_level'] !== '二階' && (string)$doc['doc_level'] !== '一階');
    $lead    = (string)(explode('-', (string)$doc['doc_no'])[0] ?? '2');
    if (!preg_match('/^\d$/', $lead)) $lead = '2';

    // 這個部門＋代碼底下可以當母文件的（上階文件，自己不可以當自己的母文件）
    $parents = [];
    if ($isChild) {
        $ps = $db->prepare("SELECT id, doc_no, doc_name FROM as_document
                            WHERE is_deleted=0 AND department_id=? AND doc_level IN ('一階','二階','三階')
                              AND doc_no LIKE ? AND id<>? ORDER BY doc_no");
        $ps->execute([$deptId, '%-'.$code.'-%', $docId]);
        $parents = $ps->fetchAll(PDO::FETCH_ASSOC);
        // 沒指定母文件時預設第一個，才有辦法給出建議號
        if ($parentId <= 0 && $parents) $parentId = (int)$parents[0]['id'];
    }

    $suggest = '';
    if ($isChild && $parentId > 0) {
        $p = $db->prepare("SELECT doc_no FROM as_document WHERE id=? AND is_deleted=0");
        $p->execute([$parentId]);
        $pNo = (string)$p->fetchColumn();
        if ($pNo !== '') $suggest = $pNo . '-' . asNextSeqUnder($db, $pNo);
    } elseif (!$isChild) {
        $prefix  = $lead . '-' . $code;
        $suggest = $prefix . '-' . asNextSeqUnder($db, $prefix);
    }

    jout(['status'=>'success', 'parents'=>$parents, 'parent_doc_id'=>$parentId,
          'doc_no'=>$suggest, 'is_child'=>$isChild ? 1 : 0, 'doc_level'=>$doc['doc_level']]);
}

// ══════════════ 自動編號建議 ══════════════
// 有母文件：{母文件編號}-{下一個 2 位序號}；無母文件：{階數}-{部門代碼}-{下一個 2 位序號}
case 'suggest_doc_no':
    $levelMap = ['一階'=>'1','二階'=>'2','三階'=>'3','四階'=>'4'];
    $level    = trim($_GET['level'] ?? '');
    $deptId   = (int)($_GET['department_id'] ?? 0);
    $parentId = (int)($_GET['parent_doc_id'] ?? 0);

    if ($parentId > 0) {
        $st = $db->prepare("SELECT doc_no FROM as_document WHERE id=?");
        $st->execute([$parentId]);
        $pNo = $st->fetchColumn();
        if (!$pNo) jout(['status'=>'error','message'=>'母文件不存在']);
        $st = $db->prepare("SELECT doc_no FROM as_document WHERE parent_doc_id=?");
        $st->execute([$parentId]);
        $max = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $no) {
            if (preg_match('/^'.preg_quote($pNo,'/').'-(\d+)$/', $no, $m)) $max = max($max, (int)$m[1]);
        }
        jout(['status'=>'success','doc_no'=>$pNo.'-'.str_pad($max+1, 2, '0', STR_PAD_LEFT)]);
    }

    $digit = $levelMap[$level] ?? '';
    if ($digit==='') jout(['status'=>'error','message'=>'請先選擇文件階級']);
    if ($deptId<=0) jout(['status'=>'error','message'=>'請先選擇部門']);
    $st = $db->prepare("SELECT code, label FROM as_dept_code WHERE department_id=? ORDER BY sort_order, id");
    $st->execute([$deptId]);
    $codes = $st->fetchAll(PDO::FETCH_ASSOC);
    if (empty($codes)) jout(['status'=>'error','message'=>'此部門尚未設定文件代碼（請至 系統設定 → 部門文件代碼 設定，如 技術課=TD）']);

    // 可用 code 參數指定（一部門多代碼時）
    $codeParam = strtoupper(trim($_GET['code'] ?? ''));
    if ($codeParam !== '') $codes = array_values(array_filter($codes, fn($c)=>$c['code']===$codeParam)) ?: $codes;

    $nextFor = function(string $code) use ($db, $digit): string {
        $prefix = $digit.'-'.$code.'-';
        $st = $db->prepare("SELECT doc_no FROM as_document WHERE doc_no LIKE ?");
        $st->execute([$prefix.'%']);
        $max = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $no) {
            if (preg_match('/^'.preg_quote($prefix,'/').'(\d+)$/', $no, $m)) $max = max($max, (int)$m[1]); // 只算直屬序號（排除 -01-01 表單）
        }
        return $prefix.str_pad($max+1, 2, '0', STR_PAD_LEFT);
    };

    if (count($codes) > 1) {
        // 一部門多組代碼：回傳各代碼的下一號，由前端選擇
        $options = array_map(fn($c)=>['code'=>$c['code'],'label'=>$c['label'],'doc_no'=>$nextFor($c['code'])], $codes);
        jout(['status'=>'choose','options'=>$options]);
    }
    jout(['status'=>'success','doc_no'=>$nextFor($codes[0]['code'])]);

// ══════════════ 線上開檔（工作副本，供直接打字/列印；不動已發行版本檔） ══════════════
case 'open_online':
    // 線上開檔：仿 BOM 總表（OreadyReply_ForPm_BaseOfTime2.php）的做法——
    // ms-office 協定只吃 HTTP URL（ms-excel:ofe|u|http://...，UNC/file: 會被新版 Office 判受限區域封鎖）。
    // 工作副本複製到本機 web 目錄 uploads/as_workcopy（本機暫存，不受 NAS 路徑規範限制），以 HTTP URL 開啟。
    $verId = (int)($_REQUEST['version_id'] ?? 0);
    if ($verId<=0) jout(['status'=>'error','message'=>'缺少版本 ID']);
    $st = $db->prepare("SELECT v.*, d.doc_no FROM as_document_version v JOIN as_document d ON d.id=v.doc_id WHERE v.id=?");
    $st->execute([$verId]);
    $v = $st->fetch(PDO::FETCH_ASSOC);
    if (!$v) jout(['status'=>'error','message'=>'版本不存在']);
    if (!$v['file_name']) jout(['status'=>'error','message'=>'此版本未上傳文件檔（補登資料），無檔可開']);
    if (asObsoleteBlocked($db, (int)$v['doc_id'])) jout(['status'=>'error','message'=>'此文件已廢止，僅管理員可開啟檔案']);
    $src = asDocDir($db, (int)$v['doc_id']).DIRECTORY_SEPARATOR.$v['file_name'];
    if (!is_file($src)) jout(['status'=>'error','message'=>'檔案不存在或 NAS 未連線']);

    $ext = strtolower(pathinfo($v['file_name'], PATHINFO_EXTENSION));
    $schemes = ['xls'=>'ms-excel','xlsx'=>'ms-excel','xlsm'=>'ms-excel','doc'=>'ms-word','docx'=>'ms-word','ppt'=>'ms-powerpoint','pptx'=>'ms-powerpoint'];
    if (!isset($schemes[$ext])) jout(['status'=>'error','message'=>'此檔案格式不支援線上開啟（僅 Excel/Word/PPT）']);

    $workDir = rtrim($document_root, '/\\').'/EGsystem/uploads/as_workcopy';
    if (!is_dir($workDir) && !mkdir($workDir, 0777, true)) jout(['status'=>'error','message'=>'無法建立工作副本資料夾']);

    // 懶惰清理：刪除超過 7 天的工作副本
    foreach ((array)@scandir($workDir) as $f) {
        if ($f==='.'||$f==='..') continue;
        $fp = $workDir.'/'.$f;
        if (is_file($fp) && filemtime($fp) < time()-7*86400) @unlink($fp);
    }

    // 檔名純 ASCII（協定 URL 免編碼）＋亂數避免猜測
    $docNoAscii = preg_replace('/[^A-Za-z0-9._-]/', '_', $v['doc_no'] ?: ('doc'.$v['doc_id']));
    $verAscii   = preg_replace('/[^A-Za-z0-9._-]/', '_', $v['version'] ?: 'v');
    $copyName   = date('Ymd_His').'_'.bin2hex(random_bytes(3)).'_'.$docNoAscii.'_v'.$verAscii.'.'.$ext;
    if (!@copy($src, $workDir.'/'.$copyName)) jout(['status'=>'error','message'=>'建立工作副本失敗']);

    $url = 'http://'.($_SERVER['HTTP_HOST'] ?? 'localhost').'/EGsystem/uploads/as_workcopy/'.$copyName;
    jout(['status'=>'success','uri'=>$schemes[$ext].':ofe|u|'.$url,'url'=>$url,
          'note'=>'已建立工作副本並以 Office 開啟（同 BOM 總表模式）；打完資料請直接列印或另存，7 天後自動清除，不影響正式版本檔']);

// ══════════════ 批次上傳（同一母文件/共同預設值，多檔一次建立，附件逐檔對應） ══════════════
case 'create_documents_batch':
    $rows = json_decode($_POST['rows'] ?? '[]', true);
    if (!is_array($rows) || empty($rows)) jout(['status'=>'error','message'=>'無資料列']);
    if (asDocRoot($db)==='') jout(['status'=>'error','message'=>'尚未設定 NAS 儲存路徑']);

    $results = [];
    foreach ($rows as $i => $r) {
        $res = ['index'=>$i, 'doc_no'=>trim($r['doc_no'] ?? ''), 'success'=>false];
        try {
            $doc_no  = trim($r['doc_no'] ?? '');
            $doc_name= trim($r['doc_name'] ?? '');
            $version = asNormVer($r['version'] ?? '');
            if ($doc_no==='' || $doc_name==='') throw new Exception('編號/名稱必填');
            if ($version==='' && trim($r['doc_type'] ?? '')!=='表單') throw new Exception('版本號必填（僅表單首建可不填）');
            if (trim($r['revised_date'] ?? '') === '') throw new Exception('請填寫修訂日期');

            $dup = $db->prepare("SELECT COUNT(*) FROM as_document WHERE doc_no=? AND is_deleted=0");
            $dup->execute([$doc_no]);
            if ($dup->fetchColumn() > 0) throw new Exception("編號 {$doc_no} 已存在");

            $fkey = 'file_'.$i;
            if (!isset($_FILES[$fkey]) || $_FILES[$fkey]['error']!==UPLOAD_ERR_OK) throw new Exception('缺少文件檔');
            $ext = asSafeExt($_FILES[$fkey]['name']);
            if (!$ext) throw new Exception('不允許此檔案類型');

            $akey = 'apply_'.$i;   // 申請單逐檔對應（可無）
            $hasApply = isset($_FILES[$akey]) && $_FILES[$akey]['error']===UPLOAD_ERR_OK;
            $applyExt = $hasApply ? asSafeExt($_FILES[$akey]['name']) : null;
            if ($hasApply && !$applyExt) throw new Exception('申請單檔案類型不允許');

            $doc_type= trim($r['doc_type'] ?? '');
            $level   = trim($r['doc_level'] ?? '');
            $dept    = ($r['department_id'] ?? '')!=='' ? (int)$r['department_id'] : null;
            $parent  = ($r['parent_doc_id'] ?? '')!=='' ? (int)$r['parent_doc_id'] : null;
            if ($pErr = asValidateParent($db, $parent)) throw new Exception($pErr);
            $cstat   = trim($r['change_status'] ?? '制訂');
            $rdate   = trim($r['revised_date'] ?? '') ?: null;
            $rpages  = trim($r['revised_pages'] ?? '') ?: null;
            $rsum    = trim($r['revised_summary'] ?? '') ?: null;
            $tagIds  = array_filter(array_map('intval', (array)($r['tag_ids'] ?? [])));

            $db->beginTransaction();
            $db->prepare("INSERT INTO as_document (doc_no,doc_name,doc_type,doc_level,department_id,parent_doc_id,current_version,created_by,created_at,updated_at)
                          VALUES (?,?,?,?,?,?,?,?,NOW(),NOW())")
               ->execute([$doc_no,$doc_name,$doc_type,$level,$dept,$parent,$version,$GLOBALS['currentCname']]);
            $docId = (int)$db->lastInsertId();

            $dir = asDocDir($db, $docId);
            if (!is_dir($dir) && !mkdir($dir, 0777, true)) throw new Exception('無法建立資料夾');

            $fname = asMakeName($ext);
            if (!move_uploaded_file($_FILES[$fkey]['tmp_name'], $dir.DIRECTORY_SEPARATOR.$fname)) throw new Exception('文件寫入失敗');
            $orig = basename($_FILES[$fkey]['name']);

            $applyName = null; $applyOrig = null;
            if ($hasApply) {
                $applyName = asMakeName($applyExt);
                if (!move_uploaded_file($_FILES[$akey]['tmp_name'], $dir.DIRECTORY_SEPARATOR.$applyName)) throw new Exception('申請單寫入失敗');
                $applyOrig = basename($_FILES[$akey]['name']);
            }

            $db->prepare("INSERT INTO as_document_version
                  (doc_id,version,change_status,revised_date,revised_pages,revised_summary,doc_level_snapshot,department_id_snapshot,file_name,original_name,apply_form_file_name,apply_form_original_name,uploaded_by,uploaded_at)
                  VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())")
               ->execute([$docId,$version,$cstat,$rdate,$rpages,$rsum,$level,$dept,$fname,$orig,$applyName,$applyOrig,$GLOBALS['currentCname']]);
            $verId = (int)$db->lastInsertId();
            $db->prepare("UPDATE as_document SET current_version_id=? WHERE id=?")->execute([$verId,$docId]);

            if ($tagIds) {
                $ins = $db->prepare("INSERT IGNORE INTO as_doc_tag_map (doc_id,tag_id) VALUES (?,?)");
                foreach ($tagIds as $tid) $ins->execute([$docId,$tid]);
            }
            $db->commit();
            $res['success'] = true; $res['id'] = $docId;
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            $res['message'] = $e->getMessage();
        }
        $results[] = $res;
    }
    $okCnt = count(array_filter($results, fn($r)=>$r['success']));
    jout(['status'=>'success','ok'=>$okCnt,'total'=>count($rows),'results'=>$results]);

// ══════════════ 表單填寫紀錄（品質紀錄：紙本掃描/檔案上傳 + 電子化模組結果） ══════════════
case 'form_records_list':
    $docId = (int)($_GET['doc_id'] ?? 0);
    $page  = max(1, (int)($_GET['page'] ?? 1));
    $size  = min(50, max(5, (int)($_GET['page_size'] ?? 10)));
    if ($docId<=0) jout(['status'=>'error','message'=>'無效 ID']);
    $st = $db->prepare("SELECT doc_no, doc_name, doc_type, linked_module FROM as_document WHERE id=?");
    $st->execute([$docId]);
    $doc = $st->fetch(PDO::FETCH_ASSOC);
    if (!$doc) jout(['status'=>'error','message'=>'文件不存在']);

    /* 2026-09-10 起：紙本上傳、表單簽核設計器（一般案件＋補案件）、審核表單、既有 linked_module
       電子化模組**合併成同一份清單**，一律依日期新→舊，後端分頁（ai-rules/08：總筆數以全部
       符合條件的資料為準）。彙整規則的唯一實作在 asdoc_record_lib.php，不要在這裡再寫一份。 */
    $r = eg_asdoc_fill_records($db, $docId, $page, $size);
    // 模組名稱與頁面一律查唯一登記表（以前這裡也寫死 car／qa_abnormal 兩列，新增模組會抓不到名稱）
    require_once __DIR__ . '/../common/asdoc_page_lib.php';
    $moduleLink = null;
    $lmReg = eg_asdoc_linked_modules()[(string)$doc['linked_module']] ?? null;
    if ($lmReg) { $moduleLink = ['name'=>$lmReg['name'], 'url'=>'../'.$lmReg['url']]; }
    jout(['status'=>'success','doc'=>$doc,'records'=>$r['rows'],'total'=>$r['total'],
          'page'=>$r['page'],'page_size'=>$r['page_size'],'module_link'=>$moduleLink]);

/* 填寫紀錄的「預覽」：串流表單簽核案件已簽章完成的合成 PDF。
   權限依使用者拍板＝**AS 文件檢閱權限**（與紙本紀錄的預覽一致），但一定要再驗一次「這件真的屬於
   這份文件」——不驗的話，任何有 AS 檢閱權的人把 case_id 換個數字就能看到任何一件簽核案件（鐵律8）。 */
case 'form_record_fsd_pdf': {
    if (!asCan('view')) { http_response_code(403); header('Content-Type: text/plain; charset=utf-8'); exit('無檢閱權限'); }
    $docId  = (int)($_GET['doc_id'] ?? 0);
    $caseId = (int)($_GET['case_id'] ?? 0);
    if (!eg_asdoc_fill_owns_fsd_case($db, $docId, $caseId)) {
        http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit('這筆紀錄不屬於本文件');
    }
    $case = fsd_case_get($db, $caseId);
    $name = trim((string)($case['export_pdf_name'] ?? ''));
    if ($name === '') {
        http_response_code(404); header('Content-Type: text/plain; charset=utf-8');
        exit('此案件尚未產生簽章後的 PDF，請由「表單簽核設計器」開啟該案件一次（會自動補產）後再預覽。');
    }
    $fp = rtrim(eg_attach_dir($db, 'fsd_case_nas_dir', '表單簽核設計器-案件'), '\/') . DIRECTORY_SEPARATOR . $name;
    if (!is_file($fp)) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit('PDF 檔不存在或已被搬移'); }
    $show = fsd_case_file_show_name($case);   // 顯示檔名的唯一實作（見 form_signer_lib.php）
    // 開／下載這份已簽章的 PDF 一律留紀錄（ai-rules/23）：這跟在表單簽核設計器按開啟是同一份檔案，
    // 所以寫進同一張案件列印紀錄，不另開一張表。
    fsd_case_print_log_add($db, $caseId, !empty($_GET['dl']) ? 'pdf_download' : 'pdf_open',
                           $currentUserId, $currentCname ?: $currentUserName);
    header('Content-Type: application/pdf');
    header('Content-Length: ' . filesize($fp));
    header('Content-Disposition: ' . (!empty($_GET['dl']) ? 'attachment' : 'inline')
        . "; filename*=UTF-8''" . rawurlencode($show));
    readfile($fp);
    exit;
}

case 'form_records_upload':
    $docId = (int)($_POST['doc_id'] ?? 0);
    $rows  = json_decode($_POST['rows'] ?? '[]', true);
    if ($docId<=0 || !is_array($rows) || empty($rows)) jout(['status'=>'error','message'=>'無資料列']);
    if (asDocRoot($db)==='') jout(['status'=>'error','message'=>'尚未設定 NAS 儲存路徑']);
    $dir = asRecordDir($db, $docId);
    if (!is_dir($dir) && !mkdir($dir, 0777, true)) jout(['status'=>'error','message'=>'無法建立紀錄資料夾（NAS 未連線？）']);
    $results = [];
    foreach ($rows as $i => $r) {
        $res = ['index'=>$i, 'success'=>false];
        try {
            $title = trim($r['title'] ?? '');
            if ($title==='') throw new Exception('標題必填');
            $rdate = trim($r['record_date'] ?? '') ?: null;
            $note  = trim($r['note'] ?? '') ?: null;
            $fkey  = 'file_'.$i;
            if (!isset($_FILES[$fkey]) || $_FILES[$fkey]['error']!==UPLOAD_ERR_OK) throw new Exception('缺少檔案');
            $ext = asSafeExt($_FILES[$fkey]['name']);
            if (!$ext) throw new Exception('不允許此檔案類型');
            $fname = asMakeName($ext);
            if (!move_uploaded_file($_FILES[$fkey]['tmp_name'], $dir.DIRECTORY_SEPARATOR.$fname)) throw new Exception('寫入失敗');
            $db->prepare("INSERT INTO as_form_record (form_doc_id,title,record_date,file_name,original_name,note,uploaded_by)
                          VALUES (?,?,?,?,?,?,?)")
               ->execute([$docId,$title,$rdate,$fname,basename($_FILES[$fkey]['name']),$note,$currentUserName]);
            $res['success'] = true; $res['id'] = (int)$db->lastInsertId();
        } catch (Exception $e) { $res['message'] = $e->getMessage(); }
        $results[] = $res;
    }
    $okCnt = count(array_filter($results, fn($r)=>$r['success']));
    jout(['status'=>'success','ok'=>$okCnt,'total'=>count($rows),'results'=>$results]);

case 'form_record_delete':
    $rid = (int)($_POST['id'] ?? 0);
    if ($rid<=0) jout(['status'=>'error','message'=>'無效 ID']);
    $db->prepare("UPDATE as_form_record SET is_deleted=1 WHERE id=?")->execute([$rid]);
    jout(['status'=>'success']);

case 'form_record_download':
    $rid = (int)($_GET['id'] ?? 0);
    $inline = (($_GET['inline'] ?? '') === '1');
    if (!asCan($inline ? 'view' : 'download')) {
        http_response_code(403); header('Content-Type: text/plain; charset=utf-8');
        exit($inline ? '無檢閱權限' : '無下載權限');
    }
    $st = $db->prepare("SELECT * FROM as_form_record WHERE id=?");
    $st->execute([$rid]);
    $rec = $st->fetch(PDO::FETCH_ASSOC);
    if (!$rec) { http_response_code(404); exit('紀錄不存在'); }
    $dir = asRecordDir($db, (int)$rec['form_doc_id']);
    if ($inline) {
        $fext = strtolower(pathinfo($rec['file_name'], PATHINFO_EXTENSION));
        if (in_array($fext, ['doc','docx','xls','xlsx','ppt','pptx','odt','ods'], true)) {
            $cache = asPreviewPdf($db, (int)$rec['form_doc_id'], $rec['file_name'], $dir);
            if ($cache) asStream($cache, preg_replace('/\.[^.]+$/', '', $rec['original_name'] ?: 'record') . '.pdf', true);
            if (!asCan('download')) { http_response_code(500); header('Content-Type: text/plain; charset=utf-8'); exit('預覽產生失敗'); }
        }
    }
    asStream($dir.DIRECTORY_SEPARATOR.$rec['file_name'], $rec['original_name'] ?: $rec['file_name'], $inline);
    break;

// ══════════════ 附件 #標籤 總覽（掃描紀錄備註中的 #文字，供瀏覽點選篩選） ══════════════
case 'hashtag_list':
    $rows = $db->query("SELECT note FROM as_form_record WHERE is_deleted=0 AND note LIKE '%#%'")->fetchAll(PDO::FETCH_COLUMN);
    $tags = [];
    foreach ($rows as $note) {
        if (preg_match_all('/#([^\s#]+)/u', (string)$note, $m)) {
            foreach ($m[1] as $t) { $t = '#'.$t; $tags[$t] = ($tags[$t] ?? 0) + 1; }
        }
    }
    arsort($tags);
    $out = [];
    foreach ($tags as $t => $c) $out[] = ['tag'=>$t, 'cnt'=>$c];
    jout(['status'=>'success','data'=>$out]);

// ══════════════ 批次加標籤（勾選多份文件一次加上標籤；只加不移除） ══════════════
case 'docs_add_tags':
    $docIds = array_filter(array_map('intval', (array)json_decode($_POST['doc_ids'] ?? '[]', true)));
    $tagIds = array_filter(array_map('intval', (array)json_decode($_POST['tag_ids'] ?? '[]', true)));
    if (empty($docIds)) jout(['status'=>'error','message'=>'未勾選任何文件']);
    if (empty($tagIds)) jout(['status'=>'error','message'=>'未選擇任何標籤']);
    $ins = $db->prepare("INSERT IGNORE INTO as_doc_tag_map (doc_id, tag_id) VALUES (?,?)");
    foreach ($docIds as $dId) foreach ($tagIds as $tId) $ins->execute([$dId, $tId]);
    jout(['status'=>'success','docs'=>count($docIds),'tags'=>count($tagIds)]);

// ══════════════ 版本補檔（補登資料忘了附檔時；只允許補「空缺」，不可替換既有檔案） ══════════════
case 'version_attach_file':
    $verId = (int)($_POST['version_id'] ?? 0);
    $which = in_array($_POST['which'] ?? 'file', ['apply','view'], true) ? $_POST['which'] : 'file';
    if ($verId<=0) jout(['status'=>'error','message'=>'缺少版本 ID']);
    $st = $db->prepare("SELECT * FROM as_document_version WHERE id=?");
    $st->execute([$verId]);
    $v = $st->fetch(PDO::FETCH_ASSOC);
    if (!$v) jout(['status'=>'error','message'=>'版本不存在']);
    $COLS = ['file'=>['file_name','original_name'], 'view'=>['view_file_name','view_original_name'],
             'apply'=>['apply_form_file_name','apply_form_original_name']];
    [$col, $colO] = $COLS[$which];
    if (!empty($v[$col])) jout(['status'=>'error','message'=>'此版本已有檔案，不可替換（版本檔案為發行紀錄）；內容有誤請走「改版」']);
    if (!isset($_FILES['file']) || $_FILES['file']['error']!==UPLOAD_ERR_OK) jout(['status'=>'error','message'=>'請選擇檔案']);
    $ext = asSafeExt($_FILES['file']['name']);
    if (!$ext) jout(['status'=>'error','message'=>'不允許此檔案類型']);
    $dir = asDocDir($db, (int)$v['doc_id']);
    if (!is_dir($dir) && !mkdir($dir, 0777, true)) jout(['status'=>'error','message'=>'無法建立資料夾（NAS 未連線？）']);
    $fname = asMakeName($ext);
    if (!move_uploaded_file($_FILES['file']['tmp_name'], $dir.DIRECTORY_SEPARATOR.$fname)) jout(['status'=>'error','message'=>'檔案寫入失敗']);
    $db->prepare("UPDATE as_document_version SET $col=?, $colO=? WHERE id=?")
       ->execute([$fname, basename($_FILES['file']['name']), $verId]);
    // 人工補上去的檢視版不參與自動同步（同 version_replace_file 的理由）
    if ($which === 'view')
        $db->prepare("UPDATE as_document_version SET view_src_pdf_name='__manual__', view_synced_at=NULL WHERE id=?")
           ->execute([$verId]);
    jout(['status'=>'success']);

// ══════════════ 修改某一版的修訂日期（管理員；打錯日期就地更正） ══════════════
/* 只改 revised_date，版本號與檔案都不動。守門：版本越新、修訂日期必須越晚——
 * 依業務日期回推版次（eg_asdoc_version_asof，ai-rules/16 第三之四節）是拿 revised_date 排序的，
 * 日期與版本順序一旦顛倒，列印舊單據就會取到錯的版次。前後版本各以「版本號」認定（不是 id）。 */
case 'version_update_date':
    if (!($asIsRoleAdmin || strpos($asPagePerm,'A')!==false))
        jout(['status'=>'error','message'=>'修改修訂日期僅限管理員使用']);
    $verId   = (int)($_POST['version_id'] ?? 0);
    $newDate = trim((string)($_POST['revised_date'] ?? ''));
    if ($verId<=0) jout(['status'=>'error','message'=>'缺少版本 ID']);
    $d = DateTime::createFromFormat('Y-m-d', $newDate);
    if (!$d || $d->format('Y-m-d') !== $newDate) jout(['status'=>'error','message'=>'修訂日期格式不正確']);

    $st = $db->prepare("SELECT * FROM as_document_version WHERE id=?");
    $st->execute([$verId]);
    $v = $st->fetch(PDO::FETCH_ASSOC);
    if (!$v) jout(['status'=>'error','message'=>'版本不存在']);
    $docId = (int)$v['doc_id'];
    if ((string)$v['revised_date'] === $newDate) jout(['status'=>'success','unchanged'=>1]);

    $st = $db->prepare("SELECT doc_no, doc_name FROM as_document WHERE id=?");
    $st->execute([$docId]);
    $doc = $st->fetch(PDO::FETCH_ASSOC);
    if (!$doc) jout(['status'=>'error','message'=>'文件不存在']);

    // 前一版＝版本號比它舊的當中最新的一筆；下一版＝比它新的當中最舊的一筆（無日期者不納入比較）
    $st = $db->prepare("SELECT id, version, revised_date FROM as_document_version WHERE doc_id=? AND id<>?");
    $st->execute([$docId, $verId]);
    $prev = null; $next = null;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) {
        if (trim((string)$o['revised_date']) === '') continue;
        $c = asVersionCmp((string)$o['version'], (string)$v['version']);
        if ($c === null || $c === 0) continue; // 版本號無法比較（型式不一致）就不當作前後版
        if ($c < 0) { if ($prev === null || asVersionCmp((string)$o['version'], (string)$prev['version']) > 0) $prev = $o; }
        else        { if ($next === null || asVersionCmp((string)$o['version'], (string)$next['version']) < 0) $next = $o; }
    }
    if ($prev && $newDate <= $prev['revised_date'])
        jout(['status'=>'error','message'=>"修訂日期 {$newDate} 不晚於前一版 {$prev['version']}（{$prev['revised_date']}）；版本越新、修訂日期必須越晚，否則依業務日期回推版次會取錯版"]);
    if ($next && $newDate >= $next['revised_date'])
        jout(['status'=>'error','message'=>"修訂日期 {$newDate} 不早於下一版 {$next['version']}（{$next['revised_date']}）；版本越新、修訂日期必須越晚，否則依業務日期回推版次會取錯版"]);

    try {
        $db->beginTransaction();
        $db->prepare("UPDATE as_document_version SET revised_date=? WHERE id=?")->execute([$newDate, $verId]);
        $db->prepare("UPDATE as_document SET updated_at=NOW() WHERE id=?")->execute([$docId]);
        $db->prepare("INSERT INTO page_change_log (page_name, summary, detail, changed_at, created_by)
                      VALUES ('views/ADM/as_document_management.php', ?, ?, NOW(), ?)")
           ->execute(['修改版本的修訂日期',
               "doc_no={$doc['doc_no']} doc_name={$doc['doc_name']} version={$v['version']} {$v['revised_date']} → {$newDate}",
               $currentCname ?: $currentUserName]);
        $db->commit();
    } catch (Exception $e) { $db->rollBack(); jout(['status'=>'error','message'=>$e->getMessage()]); }
    jout(['status'=>'success']);

// ══════════════ 替換「目前版本」的檔案（傳錯檔補救；歷史版本不可替換） ══════════════
/* version_attach_file 只補「空缺」，這支處理「已有檔案要換掉」。
 * 刻意只開放文件的 current_version_id 那一筆：舊版是已發行的紀錄，內容有誤一律走「改版」，
 * 否則歷史版本會被事後改寫、與紙本發行紀錄對不上（AS9100 可追溯性）。 */
case 'version_replace_file':
    if (!asCan('update')) jout(['status'=>'error','message'=>'無替換檔案權限']);
    $verId = (int)($_POST['version_id'] ?? 0);
    $which = in_array($_POST['which'] ?? 'file', ['apply','view'], true) ? $_POST['which'] : 'file';
    if ($verId<=0) jout(['status'=>'error','message'=>'缺少版本 ID']);
    $st = $db->prepare("SELECT * FROM as_document_version WHERE id=?");
    $st->execute([$verId]);
    $v = $st->fetch(PDO::FETCH_ASSOC);
    if (!$v) jout(['status'=>'error','message'=>'版本不存在']);
    $docId = (int)$v['doc_id'];
    $st = $db->prepare("SELECT doc_no, doc_name, current_version, current_version_id FROM as_document WHERE id=?");
    $st->execute([$docId]);
    $doc = $st->fetch(PDO::FETCH_ASSOC);
    if (!$doc) jout(['status'=>'error','message'=>'文件不存在']);
    if ((int)$doc['current_version_id'] !== $verId)
        jout(['status'=>'error','message'=>"只能替換『目前版本』（{$doc['current_version']}）的檔案；版本 {$v['version']} 是歷史發行紀錄，內容有誤請走「改版」建立新版本"]);
    $COLS = ['file'=>['file_name','original_name'], 'view'=>['view_file_name','view_original_name'],
             'apply'=>['apply_form_file_name','apply_form_original_name']];
    [$col, $colO] = $COLS[$which];
    if (empty($v[$col])) jout(['status'=>'error','message'=>'此版本尚無檔案，請用「補檔」上傳']);
    if (!isset($_FILES['file']) || $_FILES['file']['error']!==UPLOAD_ERR_OK) jout(['status'=>'error','message'=>'請選擇檔案']);
    $ext = asSafeExt($_FILES['file']['name']);
    if (!$ext) jout(['status'=>'error','message'=>'不允許此檔案類型']);
    $dir = asDocDir($db, $docId);
    if (!is_dir($dir) && !mkdir($dir, 0777, true)) jout(['status'=>'error','message'=>'無法建立資料夾（NAS 未連線？）']);
    $fname = asMakeName($ext); // 新檔名，成功寫入後才刪舊檔，中途失敗不會兩邊都沒有
    if (!move_uploaded_file($_FILES['file']['tmp_name'], $dir.DIRECTORY_SEPARATOR.$fname)) jout(['status'=>'error','message'=>'檔案寫入失敗']);
    $oldName = (string)$v[$col];
    try {
        $db->beginTransaction();
        $db->prepare("UPDATE as_document_version SET $col=?, $colO=? WHERE id=?")
           ->execute([$fname, basename($_FILES['file']['name']), $verId]);
        // 檢視版被人工替換過就停掉自動同步——這一份是人特地換上去的，不可以被來源案件下一次
        // 重新產生 PDF 時安靜蓋掉（fsd_asdoc_sync_view_from_case 看到這個標記會跳過）
        if ($which === 'view')
            $db->prepare("UPDATE as_document_version SET view_src_pdf_name='__manual__', view_synced_at=NULL WHERE id=?")
               ->execute([$verId]);
        $db->prepare("INSERT INTO page_change_log (page_name, summary, detail, changed_at, created_by)
                      VALUES ('views/ADM/as_document_management.php', ?, ?, NOW(), ?)")
           ->execute(['替換目前版本檔案',
               "doc_no={$doc['doc_no']} doc_name={$doc['doc_name']} version={$v['version']} which={$which} old={$oldName} new=".basename($_FILES['file']['name']),
               $currentCname ?: $currentUserName]);
        $db->commit();
    } catch (Exception $e) {
        $db->rollBack(); @unlink($dir.DIRECTORY_SEPARATOR.$fname);
        jout(['status'=>'error','message'=>$e->getMessage()]);
    }
    // 舊檔與其預覽快取（同資料夾內各版本檔名不同，不會誤刪其他版本）
    @unlink($dir.DIRECTORY_SEPARATOR.$oldName);
    @unlink($dir.DIRECTORY_SEPARATOR.'preview_'.pathinfo($oldName, PATHINFO_FILENAME).'.pdf');
    jout(['status'=>'success']);

// ══════════════ 批次補建版本（管理員限定；前期補件用，免制修申請單，逐列可附檔） ══════════════
case 'add_versions_batch':
    if (!($asIsRoleAdmin || strpos($asPagePerm,'A')!==false))
        jout(['status'=>'error','message'=>'此功能僅限管理員使用']);
    $docId = (int)($_POST['doc_id'] ?? 0);
    $rows  = json_decode($_POST['rows'] ?? '[]', true);
    if ($docId<=0 || !is_array($rows) || empty($rows)) jout(['status'=>'error','message'=>'無資料列']);
    $st = $db->prepare("SELECT * FROM as_document WHERE id=?");
    $st->execute([$docId]);
    $doc = $st->fetch(PDO::FETCH_ASSOC);
    if (!$doc) jout(['status'=>'error','message'=>'文件不存在']);
    if (asDocRoot($db)==='') jout(['status'=>'error','message'=>'尚未設定 NAS 儲存路徑']);

    $dir = asDocDir($db, $docId);
    $movedFiles = [];
    $db->beginTransaction();
    try {
        $prevVersion = (string)($doc['current_version'] ?? '');
        $lastVerId = null; $lastVer = null;
        foreach ($rows as $i => $r) {
            $rowNo = $i + 1;
            $version = asNormVer($r['version'] ?? '');
            $rdate   = trim($r['revised_date'] ?? '') ?: null;
            if ($version==='') throw new Exception("第{$rowNo}列：版本號必填");
            if (!$rdate) throw new Exception("第{$rowNo}列：修訂日期必填");
            // 重複（含既有版本與本批前列）
            $dup = $db->prepare("SELECT COUNT(*) FROM as_document_version WHERE doc_id=? AND version=?");
            $dup->execute([$docId, $version]);
            if ($dup->fetchColumn() > 0) throw new Exception("第{$rowNo}列：版本號 {$version} 已存在");
            if ($vErr = asValidateVersionStyle($db, $docId, $version)) throw new Exception("第{$rowNo}列：".$vErr);
            if ($vErr = asValidateVersionOrder($prevVersion, $version)) throw new Exception("第{$rowNo}列：".$vErr);

            $fname = null; $orig = null;
            $fkey = 'file_'.$i;
            if (isset($_FILES[$fkey]) && $_FILES[$fkey]['error']===UPLOAD_ERR_OK) {
                $ext = asSafeExt($_FILES[$fkey]['name']);
                if (!$ext) throw new Exception("第{$rowNo}列：不允許此檔案類型");
                if (!is_dir($dir) && !mkdir($dir, 0777, true)) throw new Exception('無法建立資料夾（NAS 未連線？）');
                $fname = asMakeName($ext);
                if (!move_uploaded_file($_FILES[$fkey]['tmp_name'], $dir.DIRECTORY_SEPARATOR.$fname)) throw new Exception("第{$rowNo}列：檔案寫入失敗");
                $movedFiles[] = $dir.DIRECTORY_SEPARATOR.$fname;
                $orig = basename($_FILES[$fkey]['name']);
            }
            $db->prepare("INSERT INTO as_document_version
                  (doc_id,version,change_status,revised_date,revised_pages,revised_summary,doc_level_snapshot,department_id_snapshot,file_name,original_name,uploaded_by,uploaded_at)
                  VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW())")
               ->execute([$docId,$version,trim($r['change_status'] ?? '修正') ?: '修正',$rdate,
                          trim($r['revised_pages'] ?? '') ?: null, trim($r['revised_summary'] ?? '') ?: null,
                          $doc['doc_level'],$doc['department_id'],$fname,$orig,$GLOBALS['currentCname']]);
            $lastVerId = (int)$db->lastInsertId();
            $lastVer = $version;
            $prevVersion = $version;
        }
        if ($lastVerId) {
            $db->prepare("UPDATE as_document SET current_version=?, current_version_id=?, updated_at=NOW() WHERE id=?")
               ->execute([$lastVer, $lastVerId, $docId]);
        }
        $db->commit();
        jout(['status'=>'success','count'=>count($rows),'current_version'=>$lastVer]);
    } catch (Exception $e) {
        $db->rollBack();
        foreach ($movedFiles as $f) @unlink($f); // 交易失敗，清掉已搬入的檔案
        jout(['status'=>'error','message'=>$e->getMessage()]);
    }

// ══════════════ 補舊版次（僅超級管理員；補「比目前版本舊」的歷史紀錄，不動目前版本） ══════════════
/* 與 add_versions_batch 的差別：那支是「往後接新版」並把最後一列變成目前版本；
 * 這支是「往前補歷史」——目前版本、current_version_id 一律不動，只把漏掉的舊版紀錄補回版本歷史，
 * 讓 eg_asdoc_version_asof()（依業務日期回推當時版次，ai-rules/16 第三之四節）能查到正確的舊版次。 */
case 'add_old_versions_batch':
    if (!($currentUserId === 1 && $asIsRoleAdmin))
        jout(['status'=>'error','message'=>'補舊版次僅限超級管理員使用']);
    $docId = (int)($_POST['doc_id'] ?? 0);
    $rows  = json_decode($_POST['rows'] ?? '[]', true);
    if ($docId<=0 || !is_array($rows) || empty($rows)) jout(['status'=>'error','message'=>'無資料列']);
    $st = $db->prepare("SELECT * FROM as_document WHERE id=?");
    $st->execute([$docId]);
    $doc = $st->fetch(PDO::FETCH_ASSOC);
    if (!$doc) jout(['status'=>'error','message'=>'文件不存在']);
    $curVer = trim((string)($doc['current_version'] ?? ''));
    if ($curVer === '') jout(['status'=>'error','message'=>'此文件尚無目前版本，請改用「批次補建版本」由舊到新建立']);
    if (asDocRoot($db)==='') jout(['status'=>'error','message'=>'尚未設定 NAS 儲存路徑']);
    // 目前版本的修訂日期：補的舊版日期必須早於它，否則依日期回推版次時會被舊版蓋過（順序顛倒）
    $st = $db->prepare("SELECT revised_date FROM as_document_version WHERE doc_id=? AND version=? ORDER BY id DESC LIMIT 1");
    $st->execute([$docId, $curVer]);
    $curDate = (string)($st->fetchColumn() ?: '');

    // 補舊版次不要求使用者自己排順序（都在補歷史了，還卡填寫順序不合理）：
    // 後端一律先依版本號由舊到新自動排序（版本號無法比較時退回用修訂日期），
    // 但錯誤訊息與檔案欄位仍對回「畫面上的原始列號」，使用者才找得到是哪一列。
    $rows = array_values($rows);
    foreach ($rows as $k => $r) { $rows[$k]['_row'] = $k; }
    usort($rows, function ($a, $b) {
        $c = asVersionCmp(asNormVer($a['version'] ?? ''), asNormVer($b['version'] ?? ''));
        if ($c !== null && $c !== 0) return $c;
        $da = trim($a['revised_date'] ?? ''); $dbb = trim($b['revised_date'] ?? '');
        if ($da !== $dbb) return strcmp($da, $dbb);
        return $a['_row'] <=> $b['_row'];
    });

    $dir = asDocDir($db, $docId);
    $movedFiles = [];
    $db->beginTransaction();
    try {
        $prevVersion = ''; $prevDate = ''; $done = [];
        foreach ($rows as $r) {
            $srcIdx = (int)$r['_row'];
            $rowNo = $srcIdx + 1;
            $version = asNormVer($r['version'] ?? '');
            $rdate   = trim($r['revised_date'] ?? '') ?: null;
            if ($version==='') throw new Exception("第{$rowNo}列：版本號必填");
            if (!$rdate) throw new Exception("第{$rowNo}列：修訂日期必填");
            $dup = $db->prepare("SELECT COUNT(*) FROM as_document_version WHERE doc_id=? AND version=?");
            $dup->execute([$docId, $version]);
            if ($dup->fetchColumn() > 0) throw new Exception("第{$rowNo}列：版本號 {$version} 已存在於此文件的版本紀錄");
            if ($vErr = asValidateVersionStyle($db, $docId, $version)) throw new Exception("第{$rowNo}列：".$vErr);
            // 必須比目前版本「舊」
            $cmp = asVersionCmp($version, $curVer);
            if ($cmp === null) throw new Exception("第{$rowNo}列：版本號 {$version} 無法與目前版本 {$curVer} 比較新舊，請確認格式一致");
            if ($cmp >= 0) throw new Exception("第{$rowNo}列：版本號 {$version} 不比目前版本 {$curVer} 舊；補舊版次只能補歷史紀錄，要新增更新的版本請用「改版」或「批次補建版本」");
            // 已自動排序，這裡只會擋到「版本號彼此無法比較」（型式不一致的漏網之魚）
            if ($prevVersion !== '' && asVersionCmp($version, $prevVersion) === null)
                throw new Exception("第{$rowNo}列：版本號 {$version} 與 {$prevVersion} 無法比較新舊，請確認版本號格式一致");
            // 日期：早於目前版本（依業務日期回推版次靠 revised_date 排序，順序顛倒會取錯版）
            if ($curDate !== '' && $rdate >= $curDate)
                throw new Exception("第{$rowNo}列：修訂日期 {$rdate} 不早於目前版本 {$curVer} 的修訂日期 {$curDate}；舊版次的日期必須更早，否則依日期回推版次會取錯版");
            // 版本越新、日期應該越晚；排序後仍矛盾＝日期真的填錯了（不是順序問題）
            if ($prevDate !== '' && $rdate < $prevDate)
                throw new Exception("第{$rowNo}列：版本 {$version} 的修訂日期 {$rdate}，比更舊的版本 {$prevVersion}（{$prevDate}）還早，版本越新日期應該越晚，請確認日期是否填錯");

            $fname = null; $orig = null;
            $fkey = 'file_'.$srcIdx; // 排序後仍對回畫面該列選的檔案
            if (isset($_FILES[$fkey]) && $_FILES[$fkey]['error']===UPLOAD_ERR_OK) {
                $ext = asSafeExt($_FILES[$fkey]['name']);
                if (!$ext) throw new Exception("第{$rowNo}列：不允許此檔案類型");
                if (!is_dir($dir) && !mkdir($dir, 0777, true)) throw new Exception('無法建立資料夾（NAS 未連線？）');
                $fname = asMakeName($ext);
                if (!move_uploaded_file($_FILES[$fkey]['tmp_name'], $dir.DIRECTORY_SEPARATOR.$fname)) throw new Exception("第{$rowNo}列：檔案寫入失敗");
                $movedFiles[] = $dir.DIRECTORY_SEPARATOR.$fname;
                $orig = basename($_FILES[$fkey]['name']);
            }
            $db->prepare("INSERT INTO as_document_version
                  (doc_id,version,change_status,revised_date,revised_pages,revised_summary,doc_level_snapshot,department_id_snapshot,file_name,original_name,uploaded_by,uploaded_at)
                  VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW())")
               ->execute([$docId,$version,trim($r['change_status'] ?? '修正') ?: '修正',$rdate,
                          trim($r['revised_pages'] ?? '') ?: null, trim($r['revised_summary'] ?? '') ?: null,
                          $doc['doc_level'],$doc['department_id'],$fname,$orig,$GLOBALS['currentCname']]);
            $done[] = $version;
            $prevVersion = $version;
            $prevDate = $rdate;
        }
        // 目前版本刻意不動（這裡補的都是舊版）
        $db->prepare("INSERT INTO page_change_log (page_name, summary, detail, changed_at, created_by)
                      VALUES ('views/ADM/as_document_management.php', ?, ?, NOW(), ?)")
           ->execute(['補舊版次（歷史版本紀錄）',
               "doc_no={$doc['doc_no']} doc_name={$doc['doc_name']} 目前版本={$curVer} 補入=".implode('、', $done),
               $currentCname ?: $currentUserName]);
        $db->commit();
        jout(['status'=>'success','count'=>count($rows),'current_version'=>$curVer,'versions'=>$done]);
    } catch (Exception $e) {
        $db->rollBack();
        foreach ($movedFiles as $f) @unlink($f); // 交易失敗，清掉已搬入的檔案
        jout(['status'=>'error','message'=>$e->getMessage()]);
    }

// ══════════════ 程序書快速建檔（管理員限定；一次建立：文件＋全部版本＋底下表單各一版；免申請單） ══════════════
case 'create_document_full':
    if (!($asIsRoleAdmin || strpos($asPagePerm,'A')!==false))
        jout(['status'=>'error','message'=>'此功能僅限管理員使用']);
    $doc_no  = trim($_POST['doc_no'] ?? '');
    $doc_name= trim($_POST['doc_name'] ?? '');
    $doc_type= trim($_POST['doc_type'] ?? '程序');
    $level   = trim($_POST['doc_level'] ?? '二階');
    $dept    = ($_POST['department_id'] ?? '')!=='' ? (int)$_POST['department_id'] : null;
    $versions= json_decode($_POST['versions'] ?? '[]', true);
    $forms   = json_decode($_POST['forms'] ?? '[]', true);
    if ($doc_no==='' || $doc_name==='') jout(['status'=>'error','message'=>'文件編號、名稱為必填']);
    if (!is_array($versions) || empty($versions)) jout(['status'=>'error','message'=>'至少要有一個版本']);
    if (!is_array($forms)) $forms = [];
    $dup = $db->prepare("SELECT COUNT(*) FROM as_document WHERE doc_no=? AND is_deleted=0");
    $dup->execute([$doc_no]);
    if ($dup->fetchColumn() > 0) jout(['status'=>'error','message'=>"文件編號 {$doc_no} 已存在"]);
    if (asDocRoot($db)==='') jout(['status'=>'error','message'=>'尚未設定 NAS 儲存路徑']);

    $movedFiles = [];
    $db->beginTransaction();
    try {
        // 1. 建程序書主檔
        $db->prepare("INSERT INTO as_document (doc_no,doc_name,doc_type,doc_level,department_id,created_by,created_at,updated_at)
                      VALUES (?,?,?,?,?,?,NOW(),NOW())")
           ->execute([$doc_no,$doc_name,$doc_type,$level,$dept,$GLOBALS['currentCname']]);
        $docId = (int)$db->lastInsertId();
        $dir = asDocDir($db, $docId);

        // 2. 依序建立全部版本（重複/型式/順序檢查）
        $prevVersion = ''; $lastVerId = null; $lastVer = null;
        foreach ($versions as $i => $r) {
            $rowNo = $i + 1;
            $version = asNormVer($r['version'] ?? '');
            $rdate   = trim($r['revised_date'] ?? '') ?: null;
            if ($version==='') throw new Exception("版本第{$rowNo}列：版本號必填");
            if (!$rdate) throw new Exception("版本第{$rowNo}列：修訂日期必填");
            if ($vErr = asValidateVersionStyle($db, $docId, $version)) throw new Exception("版本第{$rowNo}列：".$vErr);
            if ($vErr = asValidateVersionOrder($prevVersion, $version)) throw new Exception("版本第{$rowNo}列：".$vErr);
            $fname = null; $orig = null;
            $fkey = 'vfile_'.$i;
            if (isset($_FILES[$fkey]) && $_FILES[$fkey]['error']===UPLOAD_ERR_OK) {
                $ext = asSafeExt($_FILES[$fkey]['name']);
                if (!$ext) throw new Exception("版本第{$rowNo}列：不允許此檔案類型");
                if (!is_dir($dir) && !mkdir($dir, 0777, true)) throw new Exception('無法建立資料夾（NAS 未連線？）');
                $fname = asMakeName($ext);
                if (!move_uploaded_file($_FILES[$fkey]['tmp_name'], $dir.DIRECTORY_SEPARATOR.$fname)) throw new Exception("版本第{$rowNo}列：檔案寫入失敗");
                $movedFiles[] = $dir.DIRECTORY_SEPARATOR.$fname;
                $orig = basename($_FILES[$fkey]['name']);
            }
            $db->prepare("INSERT INTO as_document_version
                  (doc_id,version,change_status,revised_date,revised_pages,revised_summary,doc_level_snapshot,department_id_snapshot,file_name,original_name,uploaded_by,uploaded_at)
                  VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW())")
               ->execute([$docId,$version,trim($r['change_status'] ?? ($i===0?'制訂':'修正')) ?: '修正',$rdate,
                          trim($r['revised_pages'] ?? '') ?: null, trim($r['revised_summary'] ?? '') ?: null,
                          $level,$dept,$fname,$orig,$GLOBALS['currentCname']]);
            $lastVerId = (int)$db->lastInsertId(); $lastVer = $version; $prevVersion = $version;
        }
        $db->prepare("UPDATE as_document SET current_version=?, current_version_id=? WHERE id=?")
           ->execute([$lastVer, $lastVerId, $docId]);

        // 程序書標籤
        $mainTags = array_filter(array_map('intval', explode(',', $_POST['tag_ids'] ?? '')));
        if ($mainTags) {
            $insTag = $db->prepare("INSERT IGNORE INTO as_doc_tag_map (doc_id,tag_id) VALUES (?,?)");
            foreach ($mainTags as $tid) $insTag->execute([$docId, $tid]);
        }

        // 3. 底下表單（各一版，parent=此程序書，四階/表單，部門承襲）
        $formCnt = 0;
        foreach ($forms as $i => $f) {
            $rowNo = $i + 1;
            $fNo   = trim($f['doc_no'] ?? '');
            $fName = trim($f['doc_name'] ?? '');
            $fVer  = asNormVer($f['version'] ?? '');
            $fDate = trim($f['revised_date'] ?? '') ?: null;
            if ($fNo==='' || $fName==='') throw new Exception("表單第{$rowNo}列：編號/名稱必填");
            if (!$fDate) throw new Exception("表單第{$rowNo}列：修訂日期必填");
            $dup2 = $db->prepare("SELECT COUNT(*) FROM as_document WHERE doc_no=? AND is_deleted=0");
            $dup2->execute([$fNo]);
            if ($dup2->fetchColumn() > 0) throw new Exception("表單第{$rowNo}列：編號 {$fNo} 已存在");

            $db->prepare("INSERT INTO as_document (doc_no,doc_name,doc_type,doc_level,department_id,parent_doc_id,current_version,created_by,created_at,updated_at)
                          VALUES (?,?,?,?,?,?,?,?,NOW(),NOW())")
               ->execute([$fNo,$fName,'表單','四階',$dept,$docId,$fVer,$GLOBALS['currentCname']]);
            $fDocId = (int)$db->lastInsertId();
            $fDir = asDocDir($db, $fDocId);

            $fname = null; $orig = null;
            $fkey = 'ffile_'.$i;
            if (isset($_FILES[$fkey]) && $_FILES[$fkey]['error']===UPLOAD_ERR_OK) {
                $ext = asSafeExt($_FILES[$fkey]['name']);
                if (!$ext) throw new Exception("表單第{$rowNo}列：不允許此檔案類型");
                if (!is_dir($fDir) && !mkdir($fDir, 0777, true)) throw new Exception('無法建立表單資料夾');
                $fname = asMakeName($ext);
                if (!move_uploaded_file($_FILES[$fkey]['tmp_name'], $fDir.DIRECTORY_SEPARATOR.$fname)) throw new Exception("表單第{$rowNo}列：檔案寫入失敗");
                $movedFiles[] = $fDir.DIRECTORY_SEPARATOR.$fname;
                $orig = basename($_FILES[$fkey]['name']);
            }
            $db->prepare("INSERT INTO as_document_version
                  (doc_id,version,change_status,revised_date,revised_pages,revised_summary,doc_level_snapshot,department_id_snapshot,file_name,original_name,uploaded_by,uploaded_at)
                  VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW())")
               ->execute([$fDocId,$fVer,'制訂',$fDate,null,trim($f['revised_summary'] ?? '') ?: null,'四階',$dept,$fname,$orig,$GLOBALS['currentCname']]);
            $fVerId = (int)$db->lastInsertId();
            $db->prepare("UPDATE as_document SET current_version_id=? WHERE id=?")->execute([$fVerId,$fDocId]);
            // 表單標籤
            $fTags = array_filter(array_map('intval', (array)($f['tag_ids'] ?? [])));
            if ($fTags) {
                $insTag2 = $db->prepare("INSERT IGNORE INTO as_doc_tag_map (doc_id,tag_id) VALUES (?,?)");
                foreach ($fTags as $tid) $insTag2->execute([$fDocId, $tid]);
            }
            $formCnt++;
        }
        $db->commit();
        jout(['status'=>'success','doc_id'=>$docId,'doc_no'=>$doc_no,'versions'=>count($versions),'forms'=>$formCnt]);
    } catch (Exception $e) {
        $db->rollBack();
        foreach ($movedFiles as $f) @unlink($f);
        jout(['status'=>'error','message'=>$e->getMessage()]);
    }

// ══════════════ 制修訂頁次/摘要 常用文字（存 DB，重啟不消失） ══════════════
case 'phrase_add':
    $field  = trim($_POST['field'] ?? '');
    $phrase = trim($_POST['phrase'] ?? '');
    if (!in_array($field, ['pages','summary'], true)) jout(['status'=>'error','message'=>'欄位類型錯誤']);
    if ($phrase==='') jout(['status'=>'error','message'=>'內容不可為空']);
    if (mb_strlen($phrase) > 500) jout(['status'=>'error','message'=>'內容過長（上限500字）']);
    try {
        $db->prepare("INSERT INTO as_doc_phrase (field, phrase, created_by) VALUES (?,?,?)")
           ->execute([$field, $phrase, $currentCname]);
        jout(['status'=>'success','id'=>(int)$db->lastInsertId()]);
    } catch (Exception $e) {
        if ($e->getCode()==23000) jout(['status'=>'error','message'=>'此常用文字已存在']);
        jout(['status'=>'error','message'=>$e->getMessage()]);
    }

case 'phrase_delete':
    $pid = (int)($_POST['id'] ?? 0);
    if ($pid<=0) jout(['status'=>'error','message'=>'無效 ID']);
    $db->prepare("DELETE FROM as_doc_phrase WHERE id=?")->execute([$pid]);
    jout(['status'=>'success']);

case 'set_linked_module':
    $docId  = (int)($_POST['doc_id'] ?? 0);
    $module = trim($_POST['module'] ?? '');
    if ($docId<=0) jout(['status'=>'error','message'=>'無效 ID']);
    // 合法值一律取自唯一登記表（鐵律4）；以前這裡寫死 ['','car','qa_abnormal']，
    // 新增模組時只要忘了同步，畫面上選得到、按儲存卻回「不支援的模組」。
    require_once __DIR__ . '/../common/asdoc_page_lib.php';
    if ($module !== '' && !isset(eg_asdoc_linked_modules()[$module])) jout(['status'=>'error','message'=>'不支援的模組']);
    $db->prepare("UPDATE as_document SET linked_module=?, updated_at=NOW() WHERE id=?")->execute([$module ?: null, $docId]);
    jout(['status'=>'success']);

case 'flow_guide_setting_save':   // AS流程總覽：各分頁是否顯示（僅管理者可設，views/ADM/as_flow_guide.php）
    if (!asIsAdmin()) jout(['status'=>'error','message'=>'僅管理者可設定']);
    // 合法 param_key 白名單一律取自這裡（跟頁面 $TAB_HIDE_CFG 同一組代碼），不吃前端送來的任意鍵——
    // 否則 tabs[任意字串] 就能在 system_parameters 裡亂寫一列（鐵律8）。加分頁時這裡與頁面兩處都要加。
    $TAB_KEY_MAP = [
        'iss' => ['key' => 'show_iss_tab', 'desc' => '待處理問題'],
        'onl' => ['key' => 'show_onl_tab', 'desc' => '線上表單對照'],
    ];
    $tabsIn = $_POST['tabs'] ?? null;
    if (!is_array($tabsIn)) {
        // 相容舊版單一參數（2026-10-05 初版只有「線上表單對照」一個分頁可設）
        $tabsIn = isset($_POST['show_onl_tab']) ? ['onl' => $_POST['show_onl_tab']] : [];
    }
    if (!$tabsIn) jout(['status'=>'error','message'=>'沒有要儲存的設定']);
    $result = [];
    $st = $db->prepare("SELECT id FROM system_parameters WHERE param_group='AS_FLOW_GUIDE' AND param_key=? LIMIT 1");
    foreach ($tabsIn as $tk => $v) {
        if (!isset($TAB_KEY_MAP[$tk])) continue;   // 不認得的分頁代碼安靜略過，不報錯也不寫入
        $show = (int)$v ? '1' : '0';
        $pkey = $TAB_KEY_MAP[$tk]['key'];
        $st->execute([$pkey]);
        if ($pid = $st->fetchColumn()) {
            $db->prepare("UPDATE system_parameters SET param_value=?, updated_by=? WHERE id=?")
               ->execute([$show, $currentCname, $pid]);
        } else {
            $db->prepare("INSERT INTO system_parameters (param_group, param_key, param_value, description, updated_by)
                          VALUES ('AS_FLOW_GUIDE', ?, ?, ?, ?)")
               ->execute([$pkey, $show, '是否顯示 AS 流程說明手冊的「'.$TAB_KEY_MAP[$tk]['desc'].'」分頁（0=僅管理者可見）', $currentCname]);
        }
        $result[$tk] = $show;
    }
    if (!$result) jout(['status'=>'error','message'=>'沒有合法的分頁代碼']);
    jout(['status'=>'success', 'value'=>$result]);

case 'flow_check_toggle':   // AS流程總覽·線上表單對照：表單正確／資料齊全 點檢（views/ADM/as_flow_guide.php）
    if (!asCan('view')) jout(['status'=>'error','message'=>'無權限']);
    $docId = (int)($_POST['doc_id'] ?? 0);
    $field = trim($_POST['field'] ?? '');
    $val   = (int)($_POST['value'] ?? 0) ? 1 : 0;
    if ($docId<=0) jout(['status'=>'error','message'=>'無效 ID']);
    if (!in_array($field, ['form_ok','data_ok'], true)) jout(['status'=>'error','message'=>'欄位錯誤']);
    $byCol = $field.'_by'; $atCol = $field.'_at';
    if ($val === 0 && !$asIsRoleAdmin) {   // 取消確認：只有原確認人本人或管理者可取消
        $chk = $db->prepare("SELECT $byCol FROM as_flow_form_check WHERE as_document_id=?");
        $chk->execute([$docId]);
        $curBy = (string)($chk->fetchColumn() ?: '');
        if ($curBy !== '' && $curBy !== $currentCname) {
            jout(['status'=>'error','message'=>'僅原確認人「'.$curBy.'」或管理者可取消']);
        }
    }
    $by = $val ? $currentCname : null;
    $st = $db->prepare("INSERT INTO as_flow_form_check (as_document_id, $field, $byCol, $atCol)
                        VALUES (?, ?, ?, ".($val ? "NOW()" : "NULL").")
                        ON DUPLICATE KEY UPDATE $field=VALUES($field), $byCol=VALUES($byCol),
                            $atCol=".($val ? "NOW()" : "NULL"));
    $st->execute([$docId, $val, $by]);
    jout(['status'=>'success', 'value'=>$val, 'by'=>$by, 'at'=>$val ? date('Y-m-d H:i') : null]);

case 'flow_issue_toggle':   // AS流程總覽·待處理問題：已修改／已檢查 點檢（views/ADM/as_flow_guide.php）
    if (!asCan('view')) jout(['status'=>'error','message'=>'無權限']);
    $issueKey = trim($_POST['issue_key'] ?? '');
    $field    = trim($_POST['field'] ?? '');
    $val      = (int)($_POST['value'] ?? 0) ? 1 : 0;
    if (!preg_match('/^[a-f0-9]{16}$/', $issueKey)) jout(['status'=>'error','message'=>'無效項目']);
    if (!in_array($field, ['fixed','checked'], true)) jout(['status'=>'error','message'=>'欄位錯誤']);
    $byCol = $field.'_by'; $atCol = $field.'_at';
    if ($val === 0 && !$asIsRoleAdmin) {   // 取消確認：只有原確認人本人或管理者可取消
        $chk = $db->prepare("SELECT $byCol FROM as_flow_issue_check WHERE issue_key=?");
        $chk->execute([$issueKey]);
        $curBy = (string)($chk->fetchColumn() ?: '');
        if ($curBy !== '' && $curBy !== $currentCname) {
            jout(['status'=>'error','message'=>'僅原確認人「'.$curBy.'」或管理者可取消']);
        }
    }
    $by = $val ? $currentCname : null;
    $st = $db->prepare("INSERT INTO as_flow_issue_check (issue_key, $field, $byCol, $atCol)
                        VALUES (?, ?, ?, ".($val ? "NOW()" : "NULL").")
                        ON DUPLICATE KEY UPDATE $field=VALUES($field), $byCol=VALUES($byCol),
                            $atCol=".($val ? "NOW()" : "NULL"));
    $st->execute([$issueKey, $val, $by]);
    jout(['status'=>'success', 'value'=>$val, 'by'=>$by, 'at'=>$val ? date('Y-m-d H:i') : null]);

// ══════════ 稽核建議修改（views/ADM/as_flow_guide.php「稽核建議修改」分頁）══════════
// 逐年度登記稽核老師／稽核單位反饋的意見與建議修改做法；資料表 as_audit_recommend 唯一來源，
// 不與「待處理問題」（程序書三方交叉比對，寫死在 as_flow_guide.php 的 $ISSUES）混用——
// 那份是比對程序書與現況的結構性缺失，這裡是「稽核當次口頭/書面反饋」，來源與性質不同，
// 日後若發現同一個意見跨兩邊重複，才考慮是否合併，不要在這裡先猜。
case 'audit_rec_list':   // 回全部年度（筆數不多，交前端依年度/優先度/課室/關鍵字篩選，與本頁其他兩個分頁同一套做法）
    // 一筆意見可能同時提到好幾份 AS 文件、好幾條內部條文（多對多，見 as_audit_recommend_doc/_clause）；
    // 顯示用的文件/條文名稱在這裡即時 JOIN 解析，不吃任何快取文字——文件改名或條文題庫改版後，
    // 舊紀錄顯示的名稱自動跟著更新，不會對不起來。
    $rows = $db->query("SELECT * FROM as_audit_recommend ORDER BY audit_year DESC, sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $recIds = array_column($rows, 'id');
    $docsByRec = []; $clausesByRec = [];
    if ($recIds) {
        $in = implode(',', array_map('intval', $recIds));
        $dq = $db->query("SELECT rd.rec_id, d.id, d.doc_no, d.doc_name
                           FROM as_audit_recommend_doc rd
                           JOIN as_document d ON d.id = rd.as_doc_id AND d.is_deleted = 0
                           WHERE rd.rec_id IN ($in) ORDER BY rd.id")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($dq as $d) { $docsByRec[$d['rec_id']][] = ['id'=>(int)$d['id'], 'no'=>$d['doc_no'], 'name'=>$d['doc_name']]; }
        $cq = $db->query("SELECT rc.rec_id, c.clause_id, c.clause_text
                           FROM as_audit_recommend_clause rc
                           JOIN ia_as_clause c ON c.clause_id = rc.clause_id
                           WHERE rc.rec_id IN ($in) ORDER BY rc.id")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($cq as $c) {
            preg_match('/^([0-9]+(?:\.[0-9]+){0,4})\s*(.*)$/u', trim((string)$c['clause_text']), $mm);
            $clausesByRec[$c['rec_id']][] = ['id'=>(int)$c['clause_id'], 'no'=>$mm[1] ?? '', 'title'=>trim($mm[2] ?? $c['clause_text'])];
        }
    }
    foreach ($rows as &$r) { $r['docs'] = $docsByRec[$r['id']] ?? []; $r['clauses'] = $clausesByRec[$r['id']] ?? []; }
    unset($r);
    jout(['status'=>'success', 'rows'=>$rows]);

case 'audit_rec_save_batch':   // 一次送一整批（年度/日期/來源共用一次，逐筆可各自是新增或修改既有筆）
    if (!asIsAdmin()) jout(['status'=>'error','message'=>'僅管理員可新增／修改稽核建議內容']);
    $year  = (int)($_POST['audit_year'] ?? 0);
    $date  = trim($_POST['audit_date'] ?? '');
    $src   = trim($_POST['source_note'] ?? '');
    if ($year < 2000 || $year > 2100) jout(['status'=>'error','message'=>'請填寫有效的稽核年度']);
    if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) jout(['status'=>'error','message'=>'稽核日期格式錯誤']);
    $items = json_decode((string)($_POST['items'] ?? ''), true);
    if (!is_array($items) || !count($items)) jout(['status'=>'error','message'=>'至少要有一筆稽核意見']);
    if (count($items) > 50) jout(['status'=>'error','message'=>'一次最多 50 筆，請分批儲存']);

    // 先逐筆驗證完畢才動手寫入，任何一筆不合法整批都不寫（不要存一半）
    // AS文件／內部條文一筆意見常混著提到好幾項（多對多），故 as_doc_ids／clause_ids 皆為陣列。
    $clean = [];
    foreach ($items as $i => $it) {
        $n       = $i + 1;
        $rowId   = (int)($it['id'] ?? 0);
        $sev     = trim((string)($it['severity'] ?? '中'));
        $dept    = trim((string)($it['dept'] ?? ''));
        $finding = trim((string)($it['finding'] ?? ''));
        $suggest = trim((string)($it['suggestion'] ?? ''));
        $locNote = trim((string)($it['location_note'] ?? ''));
        $docIds    = array_values(array_unique(array_filter(array_map('intval', (array)($it['as_doc_ids'] ?? [])))));
        $clauseIds = array_values(array_unique(array_filter(array_map('intval', (array)($it['clause_ids'] ?? [])))));
        if (!in_array($sev, ['高','中','低'], true)) jout(['status'=>'error','message'=>"第{$n}筆：優先度錯誤"]);
        if ($finding === '') jout(['status'=>'error','message'=>"第{$n}筆：請填寫稽核老師的意見內容"]);
        if (count($docIds) > 10) jout(['status'=>'error','message'=>"第{$n}筆：AS文件最多綁定 10 份"]);
        if (count($clauseIds) > 10) jout(['status'=>'error','message'=>"第{$n}筆：內部條文最多綁定 10 條"]);
        if ($docIds) {
            $ph = implode(',', array_fill(0, count($docIds), '?'));
            $chk = $db->prepare("SELECT COUNT(*) FROM as_document WHERE is_deleted=0 AND id IN ($ph)");
            $chk->execute($docIds);
            if ((int)$chk->fetchColumn() !== count($docIds)) jout(['status'=>'error','message'=>"第{$n}筆：綁定的 AS 文件有不存在的"]);
        }
        if ($clauseIds) {
            $ph = implode(',', array_fill(0, count($clauseIds), '?'));
            $chk = $db->prepare("SELECT COUNT(*) FROM ia_as_clause WHERE clause_id IN ($ph)");
            $chk->execute($clauseIds);
            if ((int)$chk->fetchColumn() !== count($clauseIds)) jout(['status'=>'error','message'=>"第{$n}筆：綁定的內部條文有不存在的"]);
        }
        $clean[] = ['id'=>$rowId, 'severity'=>$sev, 'dept'=>($dept !== '' ? $dept : null),
            'location_note'=>($locNote !== '' ? $locNote : null), 'doc_ids'=>$docIds, 'clause_ids'=>$clauseIds,
            'finding'=>$finding, 'suggestion'=>($suggest !== '' ? $suggest : null)];
    }

    $db->beginTransaction();
    try {
        $maxOrd = (int)$db->query("SELECT COALESCE(MAX(sort_order),0) FROM as_audit_recommend WHERE audit_year=".(int)$year)->fetchColumn();
        $ids = [];
        foreach ($clean as $it) {
            if ($it['id'] > 0) {
                $db->prepare("UPDATE as_audit_recommend SET audit_year=?, audit_date=?, source_note=?, severity=?, dept=?,
                                  location_note=?, finding=?, suggestion=?, updated_by=?, updated_at=NOW() WHERE id=?")
                   ->execute([$year, $date ?: null, $src ?: null, $it['severity'], $it['dept'], $it['location_note'],
                              $it['finding'], $it['suggestion'], $currentCname, $it['id']]);
                $recId = $it['id'];
            } else {
                $maxOrd++;
                $db->prepare("INSERT INTO as_audit_recommend
                                  (audit_year, audit_date, source_note, severity, dept, location_note,
                                   finding, suggestion, sort_order, created_by, created_at)
                              VALUES (?,?,?,?,?,?,?,?,?,?,NOW())")
                   ->execute([$year, $date ?: null, $src ?: null, $it['severity'], $it['dept'], $it['location_note'],
                              $it['finding'], $it['suggestion'], $maxOrd, $currentCname]);
                $recId = (int)$db->lastInsertId();
            }
            $ids[] = $recId;
            // 多對多整批覆寫（先刪再插，比對「新增了哪個/移除了哪個」更簡單也不容易出錯）
            $db->prepare("DELETE FROM as_audit_recommend_doc WHERE rec_id=?")->execute([$recId]);
            foreach ($it['doc_ids'] as $did) {
                $db->prepare("INSERT INTO as_audit_recommend_doc (rec_id, as_doc_id) VALUES (?,?)")->execute([$recId, $did]);
            }
            $db->prepare("DELETE FROM as_audit_recommend_clause WHERE rec_id=?")->execute([$recId]);
            foreach ($it['clause_ids'] as $cid) {
                $db->prepare("INSERT INTO as_audit_recommend_clause (rec_id, clause_id) VALUES (?,?)")->execute([$recId, $cid]);
            }
        }
        $db->commit();
    } catch (Exception $e) {
        $db->rollBack();
        jout(['status'=>'error','message'=>'儲存失敗：'.$e->getMessage()]);
    }
    jout(['status'=>'success', 'count'=>count($ids), 'ids'=>$ids]);

case 'audit_rec_delete':
    if (!asIsAdmin()) jout(['status'=>'error','message'=>'僅管理員可刪除稽核建議內容']);
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) jout(['status'=>'error','message'=>'無效 ID']);
    $db->prepare("DELETE FROM as_audit_recommend_doc WHERE rec_id=?")->execute([$id]);
    $db->prepare("DELETE FROM as_audit_recommend_clause WHERE rec_id=?")->execute([$id]);
    $db->prepare("DELETE FROM as_audit_recommend WHERE id=?")->execute([$id]);
    jout(['status'=>'success']);

case 'audit_rec_toggle':   // 已處理／已複核 點檢，與 flow_issue_toggle 同一套UX（按下記人名時間，僅本人/管理者可取消）
    $id    = (int)($_POST['id'] ?? 0);
    $field = trim($_POST['field'] ?? '');
    $val   = (int)($_POST['value'] ?? 0) ? 1 : 0;
    if ($id <= 0) jout(['status'=>'error','message'=>'無效 ID']);
    if (!in_array($field, ['fixed','checked'], true)) jout(['status'=>'error','message'=>'欄位錯誤']);
    $byCol = $field.'_by'; $atCol = $field.'_at';
    if ($val === 0 && !$asIsRoleAdmin) {
        $chk = $db->prepare("SELECT $byCol FROM as_audit_recommend WHERE id=?");
        $chk->execute([$id]);
        $curBy = (string)($chk->fetchColumn() ?: '');
        if ($curBy !== '' && $curBy !== $currentCname) {
            jout(['status'=>'error','message'=>'僅原確認人「'.$curBy.'」或管理者可取消']);
        }
    }
    $by = $val ? $currentCname : null;
    $db->prepare("UPDATE as_audit_recommend SET $field=?, $byCol=?, $atCol=".($val ? "NOW()" : "NULL")." WHERE id=?")
       ->execute([$val, $by, $id]);
    jout(['status'=>'success', 'value'=>$val, 'by'=>$by, 'at'=>$val ? date('Y-m-d H:i') : null]);

default:
    jout(['status'=>'error','message'=>'無效的操作']);
}
} catch (Exception $e) {
    jout(['status'=>'error','message'=>'系統錯誤：'.$e->getMessage()]);
}
