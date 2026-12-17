<?php
/**
 * 歷史檔案匯入 API —— 2026-12-15
 *
 * 權限（逐類型各自判定，前端擋一次、這裡同規則再擋一次＝鐵律8）：
 *   announce 公告    → 公告管理員（rbac_notice_admin）
 *   meeting  會議記錄 → 會議紀錄管理員（meeting_perms canAdmin）
 *   asdoc    AS舊版   → AS 文件管理員（eg_asdoc_is_admin）
 * 一次請求匯入一筆（可含多個檔案＝同一份文件的多張圖片），前端逐筆依序呼叫。
 * as_hist_list／as_hist_file 供 AS 文件歷史版本跳窗讀取（有 AS 檢視權即可）。
 */
$document_root = $_SERVER['DOCUMENT_ROOT'];
session_start();
require_once __DIR__ . '/../common/api_guard.php';
include_once $document_root . '/EGsystem/src/common/_config.php';
include_once $document_root . '/EGsystem/src/common/DBConnection.php';
require_once $document_root . '/EGsystem/src/common/rbac.php';
require_once $document_root . '/EGsystem/src/common/asdoc_lib.php';
require_once $document_root . '/EGsystem/src/common/meeting_lib.php';
require_once $document_root . '/EGsystem/src/common/archive_import_lib.php';

function jout($a = []) { header('Content-Type: application/json; charset=utf-8'); echo json_encode(array_merge(['ok'=>true], $a), JSON_UNESCAPED_UNICODE); exit; }
function jerr($m, $code = 400, $x = []) { header('Content-Type: application/json; charset=utf-8'); http_response_code($code); echo json_encode(array_merge(['ok'=>false,'error'=>$m], $x), JSON_UNESCAPED_UNICODE); exit; }

$uid = (int)($_SESSION['id'] ?? 0);
if ($uid <= 0) jerr('未登入', 401);
try {
    $db = (new DBConnection())->getPDO();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    ai_ensure($db);
} catch (Throwable $e) { jerr('DB 錯誤：' . $e->getMessage(), 500); }
if (empty($_SESSION['ai_csrf'])) $_SESSION['ai_csrf'] = bin2hex(random_bytes(16));

/** 目前使用者各類型的匯入權限 */
function ai_perms(PDO $db, int $uid): array {
    $st = $db->prepare("SELECT id, user_cname, user_status FROM `user` WHERE id=?");
    $st->execute([$uid]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u) return ['announce'=>false,'contact'=>false,'meeting'=>false,'asdoc'=>false,'uname'=>''];
    $mp = meeting_perms($db, $u);
    return [
        'announce' => rbac_notice_admin(rbac_user_features($db, $uid)),
        'contact'  => rbac_notice_admin(rbac_user_features($db, $uid)),   // 聯絡單與公告同一個管理權限
        'meeting'  => !empty($mp['canAdmin']),
        'asdoc'    => eg_asdoc_is_admin($db, $uid),
        'uname'    => (string)$u['user_cname'],
    ];
}
$P = ai_perms($db, $uid);
$action = $_GET['action'] ?? $_POST['action'] ?? '';

/* ── AS 歷史版本的掃描檔：有 AS 檢視權即可看 ── */
if ($action === 'as_hist_list' || $action === 'as_hist_file') {
    if (!eg_asdoc_user_can($db, $uid, 'view')) jerr('無 AS 文件檢視權限', 403);
    if ($action === 'as_hist_list') {
        $st = $db->prepare("SELECT h.id, h.version_label, h.purpose, h.file_date, h.title, h.group_key, h.sort_no, h.original_name, h.file_size
                            FROM as_doc_history_file h WHERE h.doc_id=? ORDER BY h.file_date DESC, h.id ASC");
        $st->execute([(int)($_GET['doc_id'] ?? 0)]);
        jout(['rows' => $st->fetchAll(PDO::FETCH_ASSOC), 'can_del' => $P['asdoc'], 'csrf' => $_SESSION['ai_csrf'], 'purposes' => ai_purposes()]);
    }
    $st = $db->prepare("SELECT file_name, original_name FROM as_doc_history_file WHERE id=?");
    $st->execute([(int)($_GET['id'] ?? 0)]);
    $f = $st->fetch(PDO::FETCH_ASSOC);
    if (!$f) { http_response_code(404); echo '找不到檔案'; exit; }
    $abs = rtrim(ai_dir($db), '\\/') . DIRECTORY_SEPARATOR . basename((string)$f['file_name']);
    if (!is_file($abs)) { http_response_code(404); echo '檔案不存在'; exit; }
    $ext = strtolower(pathinfo($f['file_name'], PATHINFO_EXTENSION));
    $dl = !empty($_GET['dl']);
    header('Content-Type: ' . eg_notice_mime($ext));
    header('Content-Length: ' . filesize($abs));
    header('Content-Disposition: ' . ($dl ? 'attachment' : 'inline') . '; filename="' . rawurlencode($f['original_name'] ?: $f['file_name']) . '"; filename*=UTF-8\'\'' . rawurlencode($f['original_name'] ?: $f['file_name']));
    header('X-Content-Type-Options: nosniff');
    readfile($abs);
    exit;
}

/* ── 內部稽核頁的「歷史掃描檔」：有內部稽核檢視權即可（唯讀）── */
if ($action === 'ia_hist_list') {
    require_once $document_root . '/EGsystem/src/common/internal_audit_lib.php';
    $iaP = ia_perms($db, ia_current_user($db));
    if (empty($iaP['canView'])) jerr('無內部稽核檢視權限', 403);
    [$total, $rows, $years] = ai_ia_hist_list($db, trim((string)($_GET['kw'] ?? '')), (int)($_GET['year'] ?? 0), (int)($_GET['page'] ?? 1), (int)($_GET['size'] ?? 10));
    jout(['total' => $total, 'rows' => $rows, 'years' => $years]);
}

/* ── 以下都是匯入作業：至少要有一種匯入權限 ── */
if (!$P['announce'] && !$P['contact'] && !$P['meeting'] && !$P['asdoc']) jerr('沒有歷史檔案匯入權限', 403);

if ($action === 'meta') {
    $depts = $db->query("SELECT id, name FROM department ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
    // 部門×職稱（綁定職稱用）：部門職稱設定（department_position）＋實際有人任職的組合，依職稱順序
    $posRows = $db->query("SELECT x.department_id AS d, x.position_id AS p, ps.name AS pname
                           FROM (SELECT department_id, position_id FROM department_position
                                 UNION SELECT department_id, position_id FROM user_department_position_map) x
                           JOIN `position` ps ON ps.id = x.position_id
                           ORDER BY ps.sort_order, ps.id")->fetchAll(PDO::FETCH_ASSOC);
    $positions = [];
    foreach ($posRows as $r) $positions[(int)$r['d']][] = ['id' => (int)$r['p'], 'name' => $r['pname']];
    jout(['perms' => $P, 'purposes' => ai_purposes(), 'depts' => $depts, 'positions' => $positions, 'as_docs' => $P['asdoc'] ? eg_asdoc_list($db) : [], 'csrf' => $_SESSION['ai_csrf']]);
}

/* 已匯入資料（頁內分頁）：只看得到自己有權限匯入的類型 */
function ai_types(array $P): array { return array_values(array_filter(['announce', 'contact', 'meeting', 'asdoc'], fn($k) => !empty($P[$k]))); }
if ($action === 'imp_counts') jout(['counts' => ai_imp_counts($db, ai_types($P))]);
if ($action === 'imp_list') {
    $type = $_GET['type'] ?? '';
    if (!in_array($type, ai_types($P), true)) jerr('沒有此類型的權限', 403);
    [$total, $rows] = ai_imp_list($db, $type, trim((string)($_GET['kw'] ?? '')), (int)($_GET['page'] ?? 1), (int)($_GET['size'] ?? 10));
    jout(['total' => $total, 'rows' => $rows]);
}

/* 範圍名單（會議可看的部門／職稱）：所有有會議匯入權限者共用；同名＝覆蓋。讀出時一律過濾已不存在的部門／職稱 */
if ($action === 'preset_list') {
    if (!$P['meeting']) jerr('沒有會議記錄匯入權限', 403);
    $rows = $db->query("SELECT id, name, tokens FROM archive_scope_preset ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) $r['tokens'] = ai_clean_targets($db, explode(',', (string)$r['tokens']));
    unset($r);
    jout(['presets' => $rows]);
}

if ($action === 'party_search') {
    if (!$P['contact']) jerr('沒有聯絡單匯入權限', 403);
    $t = ($_GET['type'] ?? '') === 'maker' ? 'maker' : 'customer';
    jout(['rows' => ai_party_search($db, $t, (string)($_GET['kw'] ?? ''))]);
}

$WRITE = ['import', 'imp_rename', 'imp_split', 'imp_file_role', 'as_hist_delete', 'preset_save', 'preset_delete', 'imp_delete', 'imp_append', 'imp_merge', 'imp_ia_flag'];
if (in_array($action, $WRITE, true)) {
    $tok = $_POST['csrf'] ?? '';
    if (!is_string($tok) || $tok === '' || !hash_equals((string)$_SESSION['ai_csrf'], $tok))
        jerr('連線憑證失效，請重新整理頁面後再試 (CSRF)', 400, ['code' => 'CSRF']);
}

/* 加入清單時先問：哪些檔名已匯入過（唯讀，不需要 CSRF） */
if ($action === 'dup_check') {
    $names = json_decode((string)($_POST['names'] ?? '[]'), true);
    jout(['dups' => ai_find_dups($db, is_array($names) ? $names : [])]);
}

if ($action === 'imp_append') {
    $type = $_POST['type'] ?? '';
    if (!in_array($type, ai_types($P), true)) jerr('沒有此類型的權限', 403);
    $idx = array_values(array_filter(explode(',', (string)($_POST['idx'] ?? '')), 'strlen'));
    try {
        $files = ai_pick_files($_FILES['files'] ?? [], $idx);
        $r = ai_imp_append($db, $type, (int)($_POST['id'] ?? 0), $uid, $P['uname'], $files, (string)($_POST['role'] ?? 'attach'), (int)($_POST['parent_id'] ?? 0));
    } catch (RuntimeException $e) { jerr($e->getMessage()); }
    catch (Throwable $e) { error_log('[archive_import] append ' . $e->getMessage()); jerr('追加失敗：' . $e->getMessage(), 500); }
    jout($r);
}

if ($action === 'imp_file_role') {
    $type = $_POST['type'] ?? '';
    if (!in_array($type, ai_types($P), true)) jerr('沒有此類型的權限', 403);
    try { ai_set_role($db, $type, (int)($_POST['file_id'] ?? 0), (string)($_POST['role'] ?? ''), (int)($_POST['parent_id'] ?? 0)); }
    catch (RuntimeException $e) { jerr($e->getMessage()); }
    jout(['role' => $_POST['role']]);
}

if ($action === 'imp_split') {
    $type = $_POST['type'] ?? '';
    if (!in_array($type, ai_types($P), true)) jerr('沒有此類型的權限', 403);
    try { $r = ai_imp_split($db, $type, (int)($_POST['file_id'] ?? 0), $uid, $P['uname']); }
    catch (RuntimeException $e) { jerr($e->getMessage()); }
    catch (Throwable $e) { error_log('[archive_import] split ' . $e->getMessage()); jerr('拆出失敗：' . $e->getMessage(), 500); }
    jout($r);
}

if ($action === 'imp_rename') {
    $type = $_POST['type'] ?? '';
    if (!in_array($type, ai_types($P), true)) jerr('沒有此類型的權限', 403);
    try { $r = ai_imp_rename($db, $type, ($_POST['scope'] ?? '') === 'file' ? 'file' : 'record', (int)($_POST['id'] ?? 0), (string)($_POST['name'] ?? ''), $uid, $P['uname']); }
    catch (RuntimeException $e) { jerr($e->getMessage()); }
    catch (Throwable $e) { error_log('[archive_import] rename ' . $e->getMessage()); jerr('修改失敗：' . $e->getMessage(), 500); }
    jout($r);
}

if ($action === 'imp_merge') {
    $type = $_POST['type'] ?? '';
    if (!in_array($type, ai_types($P), true)) jerr('沒有此類型的權限', 403);
    try { $r = ai_imp_merge($db, $type, (int)($_POST['from_id'] ?? 0), (int)($_POST['to_id'] ?? 0), $uid, $P['uname']); }
    catch (RuntimeException $e) { jerr($e->getMessage()); }
    catch (Throwable $e) { error_log('[archive_import] merge ' . $e->getMessage()); jerr('併入失敗：' . $e->getMessage(), 500); }
    jout($r);
}

if ($action === 'imp_ia_flag') {
    if (!$P['meeting']) jerr('沒有會議記錄匯入權限', 403);
    $id = (int)($_POST['id'] ?? 0); $v = !empty($_POST['on']) ? 1 : 0;
    $col = ($_POST['col'] ?? '') === 'non_meeting' ? 'non_meeting' : 'ia_flag';
    $st = $db->prepare("UPDATE meeting_record SET $col=? WHERE meeting_id=? AND is_archive=1");
    $st->execute([$v, $id]);
    $chk = $db->prepare("SELECT COUNT(*) FROM meeting_record WHERE meeting_id=? AND is_archive=1"); $chk->execute([$id]);
    if (!(int)$chk->fetchColumn()) jerr('找不到這筆已匯入的會議記錄', 404);
    try { $db->prepare("INSERT INTO audit_log (action_type,target_type,target_id,target_name,changes,user_id,operator) VALUES ('update','archive_ia_flag',?,?,?,?,?)")->execute([$id, '', $col . '=' . $v, $uid, $P['uname']]); }
    catch (Throwable $e) { error_log('[archive_import] ia_flag audit ' . $e->getMessage()); }
    jout(['ia_flag' => $v]);
}

if ($action === 'imp_delete') {
    $type = $_POST['type'] ?? '';
    if (!in_array($type, ai_types($P), true)) jerr('沒有此類型的刪除權限', 403);
    try { $nm = ai_imp_delete($db, $type, (int)($_POST['id'] ?? 0), $uid, $P['uname']); }
    catch (RuntimeException $e) { jerr($e->getMessage(), 404); }
    catch (Throwable $e) { error_log('[archive_import] delete ' . $e->getMessage()); jerr('刪除失敗：' . $e->getMessage(), 500); }
    jout(['deleted' => $nm]);
}

if ($action === 'preset_save') {
    if (!$P['meeting']) jerr('沒有會議記錄匯入權限', 403);
    $name = trim((string)($_POST['name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 60) jerr('請輸入名單名稱（60 字以內）');
    $toks = ai_clean_targets($db, array_filter(explode(',', (string)($_POST['tokens'] ?? '')), 'strlen'));
    if (!$toks) jerr('請至少選擇一個部門或職稱');
    $db->prepare("INSERT INTO archive_scope_preset (name, tokens, created_by, created_at) VALUES (?,?,?,NOW())
                  ON DUPLICATE KEY UPDATE tokens=VALUES(tokens), created_by=VALUES(created_by), created_at=NOW()")
       ->execute([$name, implode(',', $toks), $uid]);
    jout(['saved' => count($toks)]);
}
if ($action === 'preset_delete') {
    if (!$P['meeting']) jerr('沒有會議記錄匯入權限', 403);
    $db->prepare("DELETE FROM archive_scope_preset WHERE id=?")->execute([(int)($_POST['id'] ?? 0)]);
    jout();
}

if ($action === 'as_hist_delete') {
    if (!$P['asdoc']) jerr('需要 AS 文件管理員權限', 403);
    $id = (int)($_POST['id'] ?? 0);
    $st = $db->prepare("SELECT file_name FROM as_doc_history_file WHERE id=?");
    $st->execute([$id]);
    $fn = $st->fetchColumn();
    if (!$fn) jerr('找不到該檔案', 404);
    $db->prepare("DELETE FROM as_doc_history_file WHERE id=?")->execute([$id]);
    @unlink(rtrim(ai_dir($db), '\\/') . DIRECTORY_SEPARATOR . basename((string)$fn));
    jout();
}

if ($action === 'import') {
    $type = $_POST['type'] ?? '';
    if (!in_array($type, ['announce', 'contact', 'meeting', 'asdoc'], true)) jerr('類型不正確');
    if (empty($P[$type])) jerr('沒有此類型的匯入權限', 403);
    $idx = array_values(array_filter(explode(',', (string)($_POST['idx'] ?? '')), 'strlen'));
    try {
        $files = ai_pick_files($_FILES['files'] ?? [], $idx);
        ai_assert_no_dups($db, $files);   // 檔名完全相同（含日期相同）者擋下
        $title = (string)($_POST['title'] ?? '');
        $date  = (string)($_POST['date'] ?? '');
        $depts = array_filter(explode(',', (string)($_POST['depts'] ?? '')), 'strlen');
        if ($type === 'announce' || $type === 'contact')
            $r = ai_import_announce($db, $uid, $title, $date, ($_POST['target'] ?? '') === 'all', $depts, $files, (string)($_POST['end_date'] ?? ''), $type, (string)($_POST['contact_no'] ?? ''),
                                 ($type === 'contact' && isset($_POST['scope'])) ? (json_decode((string)$_POST['scope'], true) ?: []) : null);
        elseif ($type === 'meeting')
            $r = ai_import_meeting($db, $uid, $P['uname'], $title, $date, $depts, $files, !empty($_POST['in_ia']));
        else
            $r = ai_import_asdoc($db, $uid, (int)($_POST['doc_id'] ?? 0), (string)($_POST['version_label'] ?? ''), $date, $title, $files, (string)($_POST['purpose'] ?? ''));
    } catch (RuntimeException $e) { jerr($e->getMessage()); }
    catch (Throwable $e) { error_log('[archive_import] ' . $e->getMessage()); jerr('匯入失敗：' . $e->getMessage(), 500); }
    jout($r);
}

jerr('未知的動作');
