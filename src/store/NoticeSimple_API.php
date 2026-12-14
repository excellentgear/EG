<?php
/**
 * 公告／通知「簡易版」API（給一般使用者：發一則、看自己相關的、刪自己發的）
 * 發布一律呼叫 ndoc_publish_new()（唯一實作），核准流程與管理頁完全相同；
 * 列表只列「人工發出」的公告／通知，不含系統自動發送者（ref_type 有值、訂單變更）。
 * action：boot / list / post / delete
 */
$document_root = $_SERVER['DOCUMENT_ROOT'];
session_start();
require_once __DIR__ . '/../common/api_guard.php';
include_once $document_root . '/EGsystem/src/common/_config.php';
include_once $document_root . '/EGsystem/src/common/DBConnection.php';
include_once $document_root . '/EGsystem/src/common/notice_doc_lib.php';
include_once $document_root . '/EGsystem/src/common/notice_event_lib.php';
include_once $document_root . '/EGsystem/src/common/rbac.php';
include_once $document_root . '/EGsystem/src/common/people_lib.php';

function nsOut(array $a = []) { header('Content-Type: application/json; charset=utf-8'); echo json_encode(array_merge(['ok' => true], $a), JSON_UNESCAPED_UNICODE); exit; }
function nsErr(string $m, int $c = 400, array $x = []) { http_response_code($c); header('Content-Type: application/json; charset=utf-8'); echo json_encode(array_merge(['ok' => false, 'error' => $m], $x), JSON_UNESCAPED_UNICODE); exit; }
set_exception_handler(function ($e) { error_log('[NoticeSimple_API] ' . $e->getMessage()); nsErr('系統錯誤，請稍後再試', 500); });

try { $db = (new DBConnection())->getPDO(); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); }
catch (Throwable $e) { nsErr('DB連線失敗', 500); }

$uid = (int)($_SESSION['id'] ?? 0);
if ($uid <= 0) nsErr('尚未登入', 401);
ndoc_ensure_schema($db);

$fx       = rbac_user_features($db, $uid);
$isSuper  = rbac_has($fx, 'all');
$isAdmin  = rbac_notice_admin($fx);
// 簡易版不另設角色：能在管理頁新增的人（notice_create／notice_edit）就能發
$canPost  = $isSuper || rbac_has($fx, 'notice_create') || rbac_has($fx, 'notice_edit');
if (empty($_SESSION['ndoc_csrf'])) $_SESSION['ndoc_csrf'] = bin2hex(random_bytes(16));

$action = $_GET['action'] ?? $_POST['action'] ?? '';

/** 這個人看得到的條件（與管理頁列表同一套：全體／自己身分／自己部門／本人／自己發的／共同編輯者） */
function ns_visible_sql(PDO $db, int $uid, bool $isAdmin): string
{
    if ($isAdmin) return '1=1';
    $st = [-1];
    $r = $db->query("SELECT user_status, user_status2, user_status3 FROM `user` WHERE id = $uid")->fetch(PDO::FETCH_ASSOC);
    if ($r) foreach ($r as $v) if ($v !== null && $v !== '') $st[] = (int)$v;
    $dp = [-1];
    foreach ($db->query("SELECT department_id FROM user_department_position_map WHERE user_id = $uid")->fetchAll(PDO::FETCH_COLUMN) as $d) if ($d !== null && $d !== '') $dp[] = (int)$d;
    $sIn = implode(',', array_unique($st));
    $dIn = implode(',', array_unique($dp));
    return "(le.created_by = $uid OR EXISTS (
        SELECT 1 FROM live_event_target t WHERE t.live_event_id = le.id AND (
            t.target_type='all'
            OR (t.target_type='status' AND t.target_id IN ($sIn))
            OR (t.target_type='dept'   AND t.target_id IN ($dIn))
            OR (t.target_type='user'   AND t.target_id = $uid)))
      OR EXISTS (SELECT 1 FROM live_event_editor ed WHERE ed.live_event_id = le.id AND (
            (ed.editor_type='user' AND ed.editor_id = $uid) OR (ed.editor_type='dept' AND ed.editor_id IN ($dIn)))))";
}

/** 人工發出＝沒有系統來源單據(ref_type)、不是訂單變更、有發布人；聯絡單另有專屬頁面不列 */
const NS_MANUAL_SQL = "le.ref_type IS NULL AND (le.source IS NULL OR le.source <> '訂單變更') AND le.created_by IS NOT NULL AND le.kind IN ('announce','notice')";

if ($action === 'boot') {
    $depts = $db->query("SELECT id, name FROM department ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
    $people = [];
    foreach (eg_people_list($db) as $p) {
        $people[] = ['id' => (int)$p['id'], 'key' => $p['post_key'] ?? ($p['id'] . ':0'),
                     'label' => trim(($p['dept_name'] ?? '') . '　' . ($p['position_name'] ?? $p['position'] ?? '') . '　' . ($p['user_cname'] ?? $p['name'] ?? ''))];
    }
    $apprMode = [];
    foreach (['announce', 'notice'] as $k) $apprMode[$k] = ndoc_appr_mode($db, $k);
    nsOut(['csrf' => $_SESSION['ndoc_csrf'], 'can_post' => $canPost, 'is_admin' => $isAdmin,
           'depts' => $depts, 'people' => $people, 'appr' => $apprMode,
           'today' => $db->query("SELECT CURDATE()")->fetchColumn()]);
}

if ($action === 'list') {
    $kind = ($_GET['kind'] ?? 'announce') === 'notice' ? 'notice' : 'announce';
    $page = max(1, (int)($_GET['page'] ?? 1));
    $per  = 10;
    $kw   = trim((string)($_GET['kw'] ?? ''));
    $where = NS_MANUAL_SQL . " AND le.kind = :kind AND " . ns_visible_sql($db, $uid, $isAdmin);
    $bind = [':kind' => $kind];
    $i = 0;
    foreach (preg_split('/\s+/u', $kw, -1, PREG_SPLIT_NO_EMPTY) as $w) {
        $k = ':kw' . ($i++);
        $where .= " AND (le.title LIKE $k OR le.content LIKE $k OR u.user_cname LIKE $k)";
        $bind[$k] = '%' . $w . '%';
    }
    $from = "FROM live_event le LEFT JOIN `user` u ON u.id = le.created_by WHERE $where";
    $st = $db->prepare("SELECT COUNT(*) $from"); $st->execute($bind);
    $total = (int)$st->fetchColumn();
    $st = $db->prepare("SELECT le.id, le.eventdate, le.enddate, le.title, le.content, le.content_html, le.post_until, le.created_by, le.kind,
                               u.user_cname AS creator $from ORDER BY le.eventdate DESC, le.id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
    $st->execute($bind);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $ids = array_map('intval', array_column($rows, 'id'));

    $tg = []; $files = []; $reads = [];
    if ($ids) {
        $in = implode(',', $ids);
        $dn = []; foreach ($db->query("SELECT id,name FROM department")->fetchAll(PDO::FETCH_ASSOC) as $r) $dn[$r['id']] = $r['name'];
        $sn = []; foreach ($db->query("SELECT id,title FROM user_status")->fetchAll(PDO::FETCH_ASSOC) as $r) $sn[$r['id']] = $r['title'];
        $un = []; foreach ($db->query("SELECT id,user_cname FROM `user`")->fetchAll(PDO::FETCH_ASSOC) as $r) $un[$r['id']] = $r['user_cname'];
        foreach ($db->query("SELECT live_event_id, target_type, target_id FROM live_event_target WHERE live_event_id IN ($in) ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $lab = $t['target_type'] === 'all' ? '全體' : ($t['target_type'] === 'dept' ? ($dn[$t['target_id']] ?? '') : ($t['target_type'] === 'status' ? ($sn[$t['target_id']] ?? '') : ($un[$t['target_id']] ?? '')));
            if ($lab !== '') $tg[$t['live_event_id']][] = $lab;
        }
        foreach ($db->query("SELECT id, live_event_id, file_name FROM live_event_file WHERE live_event_id IN ($in) ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $files[$f['live_event_id']][] = ['id' => (int)$f['id'], 'name' => $f['file_name']];
        }
        foreach ($db->query("SELECT live_event_id, COUNT(DISTINCT user_id) c FROM (
                SELECT live_event_id, user_id FROM live_event_for_user WHERE oready_read=1 AND live_event_id IN ($in)
                UNION SELECT live_event_id, user_id FROM live_event_response WHERE read_at IS NOT NULL AND live_event_id IN ($in)) t GROUP BY live_event_id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $reads[$r['live_event_id']] = (int)$r['c'];
        }
    }
    $today = $db->query("SELECT CURDATE()")->fetchColumn();
    $out = [];
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        $mine = ((int)$r['created_by'] === $uid);
        $item = [
            'id' => $id, 'date' => $r['eventdate'], 'title' => $r['title'], 'creator' => $r['creator'],
            'targets' => $tg[$id] ?? [], 'files' => $files[$id] ?? [],
            'until' => $r['post_until'], 'expired' => ($r['post_until'] && $r['post_until'] < $today),
            'html' => $r['content_html'] ? ndoc_hydrate((string)$r['content_html']) : null,
            'text' => $r['content'], 'mine' => $mine,
            'can_delete' => ($isAdmin || $mine) && ($isSuper || !ndoc_is_locked($db, $id)),
        ];
        if ($mine || $isAdmin) {   // 已閱人數只給發布人與管理員看
            $item['read'] = $reads[$id] ?? 0;
            try { require_once __DIR__ . '/../push/push_send.php'; $item['should'] = count(eg_push_event_recipients($db, $id)); }
            catch (Throwable $e) { $item['should'] = null; }
        }
        $out[] = $item;
    }
    nsOut(['rows' => $out, 'total' => $total, 'page' => $page, 'per' => $per]);
}

/* 以下為寫入：驗 CSRF */
$tok = $_POST['csrf'] ?? '';
if (!is_string($tok) || $tok === '' || !hash_equals((string)$_SESSION['ndoc_csrf'], $tok)) {
    nsErr('連線憑證失效，請重新整理頁面後再試 (CSRF)', 400, ['code' => 'CSRF']);
}

if ($action === 'post') {
    if (!$canPost) nsErr('您沒有發布公告／通知的權限，請洽管理員', 403);
    $kind  = ($_POST['kind'] ?? '') === 'notice' ? 'notice' : 'announce';
    $title = trim((string)($_POST['title'] ?? ''));
    $text  = trim((string)($_POST['body'] ?? ''));
    if ($title === '') nsErr('請輸入標題');
    if (mb_strlen($title, 'UTF-8') > 100) nsErr('標題最多 100 字');
    if ($text === '') nsErr('請輸入內容');
    if (mb_strlen($text, 'UTF-8') > 2000) nsErr('內容最多 2000 字');

    // 對象：全體（預設）／指定部門／指定人員
    $targets = [];
    foreach ((array)($_POST['targets'] ?? []) as $t) {
        if (is_string($t) && preg_match('/^(dept|user)-\d+$/', $t)) $targets[] = $t;
    }
    if (!$targets) $targets = ['all'];

    // 內文：純文字轉成段落 HTML，再走同一支清洗，純文字欄由清洗結果重算（推播／鈴鐺讀純文字）
    $html = '<p>' . implode('</p><p>', array_map(function ($l) { return htmlspecialchars($l, ENT_QUOTES, 'UTF-8'); }, preg_split('/\r\n|\r|\n/', $text))) . '</p>';
    [$cleanHtml, $cleanText] = ndoc_clean_content($html);

    $today = $db->query("SELECT CURDATE()")->fetchColumn();
    $until = (string)($_POST['until'] ?? '');
    if ($kind !== 'announce' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)) $until = '';
    if ($until !== '' && $until < $today) nsErr('「公告至」不可早於今天');

    $post = [
        'kind' => $kind, 'eventdate' => $today, 'title' => $title,
        'content' => $cleanText, 'content_html' => $cleanHtml,
        'targets' => $targets, 'target_modes' => '{}',   // 全部「已閱」
        'post_until' => $until, 'enddate' => $until, 'reply_deadline' => '',
    ];
    $mode = ndoc_appr_mode($db, $kind);
    $apprUid = ndoc_appr_approver($db);
    if ($mode === 'required' && $apprUid > 0 && $apprUid !== $uid) {
        $r = ndoc_submit_pending($db, $uid, 0, $post);
        if (isset($r['error'])) nsErr($r['error']);
        nsOut(['msg' => '已送出核准，核准人核准後才會正式發布。', 'pending' => true]);
    }
    $appr = $apprUid > 0 ? ['approver' => $apprUid, 'date' => $today, 'auto' => ($mode !== 'required'), 'by' => ($mode === 'required' ? $uid : null)] : null;
    $files = (!empty($_FILES['notice_files']) && !empty($_FILES['notice_files']['name'][0])) ? $_FILES['notice_files'] : null;
    ndoc_publish_new($db, $post, $uid, $files, $appr);
    nsOut(['msg' => ($kind === 'announce' ? '公告' : '通知') . '已發布']);
}

if ($action === 'delete') {
    $id = (int)($_POST['id'] ?? 0);
    $st = $db->prepare("SELECT created_by, source FROM live_event le WHERE id = ? AND " . NS_MANUAL_SQL);
    $st->execute([$id]);
    $ev = $st->fetch(PDO::FETCH_ASSOC);
    if (!$ev) nsErr('找不到這則', 404);
    if (!$isAdmin && (int)$ev['created_by'] !== $uid) nsErr('只能刪除自己發布的', 403);
    if (!$isSuper && ndoc_is_locked($db, $id)) nsErr(NDOC_LOCK_MSG, 403);

    require_once __DIR__ . '/../common/notice_files.php';
    $q = $db->prepare("SELECT file_path FROM live_event_file WHERE live_event_id = ?"); $q->execute([$id]);
    $paths = $q->fetchAll(PDO::FETCH_COLUMN);
    $q = $db->prepare("SELECT rf.file_path FROM live_event_resp_file rf JOIN live_event_response r ON r.id = rf.response_id WHERE r.live_event_id = ?"); $q->execute([$id]);
    $paths = array_merge($paths, $q->fetchAll(PDO::FETCH_COLUMN));
    foreach ($paths as $p) { $abs = eg_notice_abs_path($p); if ($abs && is_file($abs)) @unlink($abs); }
    try { require_once __DIR__ . '/../../telegram/notify_event.php'; eg_telegram_retract_event($db, $id, true); }
    catch (Throwable $e) { error_log('[telegram] retract on delete failed: ' . $e->getMessage()); }

    $db->prepare("DELETE rf FROM live_event_resp_file rf JOIN live_event_response r ON r.id = rf.response_id WHERE r.live_event_id = ?")->execute([$id]);
    foreach (['live_event_response', 'live_event_file', 'live_event_target', 'live_event_editor'] as $t) {
        try { $db->prepare("DELETE FROM $t WHERE live_event_id = ?")->execute([$id]); } catch (Throwable $e) {}
    }
    $db->prepare("DELETE FROM live_event WHERE id = ?")->execute([$id]);
    nsOut();
}

nsErr('無效的操作');
