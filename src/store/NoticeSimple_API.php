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
include_once $document_root . '/EGsystem/src/common/notice_contact_lib.php';   // 聯絡單：單號／列印權限／外部對象
include_once $document_root . '/EGsystem/src/common/archive_import_lib.php';   // ai_party_search／ai_clean_parties（廠商、客戶挑選唯一實作）

function nsOut(array $a = []) { header('Content-Type: application/json; charset=utf-8'); echo json_encode(array_merge(['ok' => true], $a), JSON_UNESCAPED_UNICODE); exit; }
function nsErr(string $m, int $c = 400, array $x = []) { http_response_code($c); header('Content-Type: application/json; charset=utf-8'); echo json_encode(array_merge(['ok' => false, 'error' => $m], $x), JSON_UNESCAPED_UNICODE); exit; }
set_exception_handler(function ($e) { error_log('[NoticeSimple_API] ' . $e->getMessage()); nsErr('系統錯誤，請稍後再試', 500); });

try { $db = (new DBConnection())->getPDO(); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); }
catch (Throwable $e) { nsErr('DB連線失敗', 500); }

$uid = (int)($_SESSION['id'] ?? 0);
if ($uid <= 0) nsErr('尚未登入', 401);
ndoc_ensure_schema($db);
nc_ensure_schema($db);
$NC = nc_perms($db, $uid);   // 聯絡單列印／檢視權限（與進階管理頁同一套）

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
            OR (t.target_type='dept'   AND t.target_id IN ($dIn))
            OR (t.target_type='user'   AND t.target_id = $uid)))
      OR EXISTS (SELECT 1 FROM live_event_editor ed WHERE ed.live_event_id = le.id AND (
            (ed.editor_type='user' AND ed.editor_id = $uid) OR (ed.editor_type='dept' AND ed.editor_id IN ($dIn)))))";
}

/** 全站超級管理員（id=1 或 state=99）：不納入已閱／未閱統計 */
function ns_super_ids(PDO $db): array
{
    return array_map('intval', $db->query("SELECT id FROM `user` WHERE id = 1 OR state = 99")->fetchAll(PDO::FETCH_COLUMN));
}

/** 人工發出＝沒有系統來源單據(ref_type)、不是訂單變更、有發布人（含聯絡單，歷史匯入的聯絡單也列入） */
const NS_SCAN_TAG = '回簽掃描檔';   // live_event_file.description：印出回簽後掃描存檔的聯絡單
const NS_MANUAL_SQL = "le.ref_type IS NULL AND (le.source IS NULL OR le.source <> '訂單變更') AND le.created_by IS NOT NULL AND le.kind IN ('announce','notice','contact')";

if ($action === 'boot') {
    $depts = $db->query("SELECT id, name FROM department ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
    $people = [];
    foreach (eg_people_list($db) as $p) {
        $people[] = ['id' => (int)$p['id'], 'key' => $p['post_key'] ?? ($p['id'] . ':0'),
                     'label' => trim(($p['dept_name'] ?? '') . '　' . ($p['position_name'] ?? $p['position'] ?? '') . '　' . ($p['user_cname'] ?? $p['name'] ?? ''))];
    }
    $apprMode = [];
    foreach (['announce', 'notice', 'contact'] as $k) $apprMode[$k] = ndoc_appr_mode($db, $k);
    nsOut(['csrf' => $_SESSION['ndoc_csrf'], 'can_post' => $canPost, 'is_admin' => $isAdmin,
           'depts' => $depts, 'people' => $people, 'appr' => $apprMode, 'can_print_contact' => $NC['canPrint'],
           'today' => $db->query("SELECT CURDATE()")->fetchColumn()]);
}

if ($action === 'list') {
    $kind = in_array($_GET['kind'] ?? '', ['notice', 'contact'], true) ? $_GET['kind'] : 'announce';
    $page = max(1, (int)($_GET['page'] ?? 1));
    $per  = 10;
    $kw   = trim((string)($_GET['kw'] ?? ''));
    // 聯絡單是受控表單：有「公告/通知檢視」權限者（含管理員）可看全部，含歷史匯入、只發給廠商／客戶的；其餘人照一般可見規則
    $where = NS_MANUAL_SQL . " AND le.kind = :kind AND " . ($kind === 'contact' && $NC['canPrint'] ? '1=1' : ns_visible_sql($db, $uid, $isAdmin));
    $bind = [':kind' => $kind];
    $i = 0;
    foreach (preg_split('/\s+/u', $kw, -1, PREG_SPLIT_NO_EMPTY) as $w) {
        $k = ':kw' . ($i++);
        $where .= " AND (le.title LIKE $k OR le.content LIKE $k OR u.user_cname LIKE $k"
                . ($kind === 'contact' ? " OR le.contact_no LIKE $k OR le.event_no LIKE $k OR EXISTS (SELECT 1 FROM live_event_party pp WHERE pp.live_event_id = le.id AND pp.party_name LIKE $k)" : '') . ")";
        $bind[$k] = '%' . $w . '%';
    }
    $from = "FROM live_event le LEFT JOIN `user` u ON u.id = le.created_by WHERE $where";
    $st = $db->prepare("SELECT COUNT(*) $from"); $st->execute($bind);
    $total = (int)$st->fetchColumn();
    $st = $db->prepare("SELECT le.id, le.eventdate, le.enddate, le.title, le.content, le.content_html, le.post_until, le.created_by, le.kind, le.created_at, le.contact_no, le.event_no, le.source,
                               u.user_cname AS creator $from ORDER BY le.eventdate DESC, le.id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
    $st->execute($bind);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $ids = array_map('intval', array_column($rows, 'id'));

    $tg = []; $files = []; $reads = []; $parties = [];
    if ($ids) {
        $in = implode(',', $ids);
        $dn = []; foreach ($db->query("SELECT id,name FROM department")->fetchAll(PDO::FETCH_ASSOC) as $r) $dn[$r['id']] = $r['name'];
        $sn = []; foreach ($db->query("SELECT id,title FROM user_status")->fetchAll(PDO::FETCH_ASSOC) as $r) $sn[$r['id']] = $r['title'];
        $un = []; foreach ($db->query("SELECT id,user_cname FROM `user`")->fetchAll(PDO::FETCH_ASSOC) as $r) $un[$r['id']] = $r['user_cname'];
        foreach ($db->query("SELECT live_event_id, target_type, target_id FROM live_event_target WHERE live_event_id IN ($in) ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $t) {
            // 標明是部門、身分還是人員：「身分」（如生管組）的成員可分散在不同部門，不標會被誤認成部門
            // 對象一律是部門／人員／全體（user_status 身分已停用，殘留的身分列直接忽略）
            $e = $t['live_event_id'];
            if ($t['target_type'] === 'all') $tg[$e]['all'] = true;
            elseif ($t['target_type'] === 'dept' && isset($dn[$t['target_id']])) $tg[$e]['dept'][] = $dn[$t['target_id']];
            elseif ($t['target_type'] === 'user' && isset($un[$t['target_id']])) $tg[$e]['user'][] = $un[$t['target_id']];
        }
        foreach ($db->query("SELECT id, live_event_id, file_name, description FROM live_event_file WHERE live_event_id IN ($in) ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $files[$f['live_event_id']][] = ['id' => (int)$f['id'], 'name' => $f['file_name'], 'scan' => ($f['description'] === NS_SCAN_TAG)];
        }
        foreach ($db->query("SELECT live_event_id, party_type, party_id, party_name FROM live_event_party WHERE live_event_id IN ($in) ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $pp) {
            $parties[$pp['live_event_id']][] = $pp['party_id'] === '*' ? ($pp['party_type'] === 'maker' ? '全體廠商' : '全體客戶')
                : (($pp['party_type'] === 'maker' ? '廠商：' : '客戶：') . $pp['party_name']);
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
            'id' => $id, 'date' => $r['eventdate'], 'created_at' => $r['created_at'], 'title' => $r['title'], 'creator' => $r['creator'],
            'targets' => $tg[$id] ?? (object)[], 'files' => $files[$id] ?? [],
            'until' => $r['post_until'], 'expired' => ($r['post_until'] && $r['post_until'] < $today),
            'html' => $r['content_html'] ? ndoc_hydrate((string)$r['content_html']) : null,
            'text' => $r['content'], 'mine' => $mine,
            'can_delete' => ($isAdmin || $mine) && ($isSuper || !ndoc_is_locked($db, $id)) && !($r['kind'] === 'contact' && $r['source'] === '歷史檔案'),
            'contact_no' => $r['contact_no'], 'event_no' => $r['event_no'], 'parties' => $parties[$id] ?? [],
            'archive' => ($r['source'] === '歷史檔案'),
            'can_print' => ($r['kind'] === 'contact' && $NC['canPrint']),
            'can_scan' => ($r['kind'] === 'contact' && ($isAdmin || $mine || nc_can_print_event($db, $uid, (int)$r['created_by']))),
        ];
        if ($mine || $isAdmin) {   // 已閱人數只給發布人與管理員看
            $item['read'] = $reads[$id] ?? 0;
            try { require_once __DIR__ . '/../push/push_send.php'; $item['should'] = count(array_diff(array_map('intval', eg_push_event_recipients($db, $id)), ns_super_ids($db))); }
            catch (Throwable $e) { $item['should'] = null; }
        }
        $out[] = $item;
    }
    nsOut(['rows' => $out, 'total' => $total, 'page' => $page, 'per' => $per]);
}

/* 聯絡單挑廠商／客戶：依 ID 或名稱模糊查（與歷史檔案匯入同一支 ai_party_search） */
if ($action === 'party_search') {
    if (!$canPost) nsErr('沒有發布權限', 403);
    $t = ($_GET['type'] ?? '') === 'maker' ? 'maker' : 'customer';
    nsOut(['rows' => ai_party_search($db, $t, (string)($_GET['kw'] ?? ''))]);
}

/* 已閱／未閱名單（只有發布人與管理員）：已閱含時間；回簽／回覆另列 */
if ($action === 'readers') {
    $id = (int)($_GET['id'] ?? 0);
    $st = $db->prepare("SELECT created_by, created_at, eventdate, title FROM live_event le WHERE id = ? AND " . NS_MANUAL_SQL);
    $st->execute([$id]);
    $ev = $st->fetch(PDO::FETCH_ASSOC);
    if (!$ev) nsErr('找不到這則', 404);
    if (!$isAdmin && (int)$ev['created_by'] !== $uid) nsErr('只有發布人可以查看已閱名單', 403);
    $by = [];
    $q = $db->prepare("SELECT f.user_id, f.read_at FROM live_event_for_user f WHERE f.live_event_id = ? AND f.oready_read = 1");
    $q->execute([$id]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $by[(int)$r['user_id']] = ['read_at' => $r['read_at'], 'signed_at' => null, 'replied_at' => null];
    $q = $db->prepare("SELECT user_id, read_at, signed_at, replied_at FROM live_event_response WHERE live_event_id = ?");
    $q->execute([$id]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $u = (int)$r['user_id'];
        $by[$u] = ['read_at' => $r['read_at'] ?: ($by[$u]['read_at'] ?? null), 'signed_at' => $r['signed_at'], 'replied_at' => $r['replied_at']];
    }
    try { require_once __DIR__ . '/../push/push_send.php'; $should = array_map('intval', array_keys(array_flip(array_map(function ($x) { return is_array($x) ? ($x['id'] ?? 0) : $x; }, eg_push_event_recipients($db, $id))))); }
    catch (Throwable $e) { $should = []; }
    // 全站超級管理員（id=1／state=99）不是一般收件人，不列入已閱／未閱
    $all = array_values(array_diff(array_unique(array_merge($should, array_keys($by))), ns_super_ids($db)));
    $info = [];
    if ($all) {
        foreach ($db->query("SELECT u.id, u.user_cname, d.name AS dept FROM `user` u
                LEFT JOIN user_department_position_map m ON m.user_id = u.id AND m.is_main = 1
                LEFT JOIN department d ON d.id = m.department_id WHERE u.id IN (" . implode(',', array_map('intval', $all)) . ")")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $info[(int)$r['id']] = ['name' => $r['user_cname'], 'dept' => $r['dept'] ?: ''];
        }
    }
    // 收到原因：該人符合哪一個對象（全體／部門／身分／指定人員）
    $why = [];
    $tq = $db->prepare("SELECT target_type, target_id FROM live_event_target WHERE live_event_id = ?"); $tq->execute([$id]);
    $dn2 = []; foreach ($db->query("SELECT id,name FROM department")->fetchAll(PDO::FETCH_ASSOC) as $r) $dn2[(int)$r['id']] = $r['name'];
    $sn2 = []; foreach ($db->query("SELECT id,title FROM user_status")->fetchAll(PDO::FETCH_ASSOC) as $r) $sn2[(int)$r['id']] = $r['title'];
    foreach ($tq->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $tid = (int)$t['target_id'];
        if ($t['target_type'] === 'all') { foreach ($all as $u) $why[$u][] = '全體'; }
        elseif ($t['target_type'] === 'user') { $why[$tid][] = '指定人員'; }
        elseif ($t['target_type'] === 'dept') {
            $q = $db->prepare("SELECT DISTINCT user_id FROM user_department_position_map WHERE department_id = ?"); $q->execute([$tid]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $u) $why[(int)$u][] = '部門：' . ($dn2[$tid] ?? $tid);
        }   // 'status'（user_status 身分）已停用：不再展開收件人
    }
    $read = []; $unread = [];
    foreach ($all as $u) {
        $row = ['name' => $info[$u]['name'] ?? '（未知）', 'dept' => $info[$u]['dept'] ?? '', 'why' => implode('、', array_unique($why[$u] ?? []))];
        if (isset($by[$u]) && ($by[$u]['read_at'] || $by[$u]['signed_at'] || $by[$u]['replied_at'])) $read[] = $row + $by[$u];
        else $unread[] = $row;
    }
    usort($read, function ($a, $b) { return strcmp((string)($b['read_at'] ?? ''), (string)($a['read_at'] ?? '')); });
    nsOut(['title' => $ev['title'], 'published_at' => $ev['created_at'] ?: $ev['eventdate'], 'read' => $read, 'unread' => $unread]);
}

/* 以下為寫入：驗 CSRF */
$tok = $_POST['csrf'] ?? '';
if (!is_string($tok) || $tok === '' || !hash_equals((string)$_SESSION['ndoc_csrf'], $tok)) {
    nsErr('連線憑證失效，請重新整理頁面後再試 (CSRF)', 400, ['code' => 'CSRF']);
}

if ($action === 'post') {
    if (!$canPost) nsErr('您沒有發布公告／通知的權限，請洽管理員', 403);
    $kind  = in_array($_POST['kind'] ?? '', ['notice', 'contact'], true) ? $_POST['kind'] : 'announce';
    $title = trim((string)($_POST['title'] ?? ''));
    $rawHtml = (string)($_POST['content_html'] ?? '');
    if ($title === '') nsErr('請輸入標題');
    if (mb_strlen($title, 'UTF-8') > 100) nsErr('標題最多 100 字');

    // 對象：全體（預設）／指定部門／指定人員
    $targets = [];
    foreach ((array)($_POST['targets'] ?? []) as $t) {
        if (is_string($t) && preg_match('/^(dept|user)-\d+$/', $t)) $targets[] = $t;
    }
    if (in_array('all', (array)($_POST['targets'] ?? []), true)) $targets = ['all'];
    // 聯絡單：對象必須明確選（全體同仁／部門／人員／廠商／客戶）；可只發給外部廠商、客戶（不通知任何同仁）
    $parties = []; $partyOnly = false; $mode = 'read';
    if ($kind === 'contact') {
        $parties = ai_clean_parties($db, [
            'all_maker' => !empty($_POST['all_maker']), 'all_cust' => !empty($_POST['all_cust']),
            'makers' => (array)($_POST['makers'] ?? []), 'custs' => (array)($_POST['custs'] ?? []),
        ]);
        if (!$targets && !$parties) nsErr('請選擇對象（全體同仁／部門／人員／廠商／客戶，至少一項）');
        if (!$targets) $partyOnly = true;
        $mode = eg_notice_mode_valid((string)($_POST['mode'] ?? 'read'));
        if ($mode === 'autoread') $mode = 'read';
    }
    if (!$targets && !$partyOnly) $targets = ['all'];

    // 內文：圖文 HTML 走共用清洗，純文字欄由清洗結果重算（推播／鈴鐺讀純文字）
    [$cleanHtml, $cleanText] = ndoc_clean_content($rawHtml);
    $cleanText = trim($cleanText);
    if ($cleanText === '' && stripos($cleanHtml, '<img') === false) nsErr('請輸入內容');
    if ($cleanText === '') $cleanText = '（圖文內容）';
    if (mb_strlen($cleanText, 'UTF-8') > 2000) nsErr('內容最多 2000 字（目前 ' . mb_strlen($cleanText, 'UTF-8') . ' 字）');

    $today = $db->query("SELECT CURDATE()")->fetchColumn();
    $until = (string)($_POST['until'] ?? '');
    if ($kind !== 'announce' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)) $until = '';
    if ($until !== '' && $until < $today) nsErr('「公告至」不可早於今天');

    $post = [
        'kind' => $kind, 'eventdate' => $today, 'title' => $title,
        'content' => $cleanText, 'content_html' => $cleanHtml,
        'targets' => $targets, 'target_modes' => json_encode((object)array_fill_keys($targets, $mode)),   // 公告／通知＝已閱；聯絡單可選已閱／回簽／回覆+回簽
        'parties' => $parties, 'party_only' => $partyOnly ? 1 : 0,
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
    $no = '';
    if ($kind === 'contact') { try { $no = (string)$db->query("SELECT contact_no FROM live_event WHERE kind='contact' AND created_by=" . (int)$uid . " ORDER BY id DESC LIMIT 1")->fetchColumn(); } catch (Throwable $e) {} }
    nsOut(['msg' => ($kind === 'announce' ? '公告' : ($kind === 'contact' ? '聯絡單' . ($no ? '（' . $no . '）' : '') : '通知')) . '已發布']);
}

/* 儲存印出回簽之聯絡單：把紙本回簽（廠商／客戶／同仁簽回）的掃描檔掛回這張聯絡單 */
if ($action === 'scan_upload') {
    $id = (int)($_POST['id'] ?? 0);
    $st = $db->prepare("SELECT id, created_by, event_no FROM live_event le WHERE le.id = ? AND le.kind = 'contact'");
    $st->execute([$id]);
    $ev = $st->fetch(PDO::FETCH_ASSOC);
    if (!$ev) nsErr('找不到這張聯絡單', 404);
    if (!($isAdmin || (int)$ev['created_by'] === $uid || nc_can_print_event($db, $uid, (int)$ev['created_by']))) nsErr('只有發布人或管理公告的人員可以儲存回簽掃描檔', 403);
    if (empty($_FILES['scan_files']) || empty($_FILES['scan_files']['name'][0])) nsErr('請選擇回簽掃描檔');
    require_once __DIR__ . '/../common/notice_files.php';
    $dir = eg_notice_event_dir($db, (string)$ev['event_no']);
    $saved = eg_notice_save_files($_FILES['scan_files'], $dir);
    if (!$saved) nsErr('沒有檔案存成功（格式不支援、超過大小或 NAS 無法寫入）');
    $ins = $db->prepare("INSERT INTO live_event_file (live_event_id, file_name, file_path, description, original_filename, uploaded_by, uploaded_at) VALUES (?,?,?,?,?,?,NOW())");
    foreach ($saved as $f) $ins->execute([$id, $f['name'], $f['path'], NS_SCAN_TAG, $f['name'], $uid]);
    nsOut(['msg' => '已儲存 ' . count($saved) . ' 個回簽掃描檔']);
}

if ($action === 'scan_delete') {
    $fid = (int)($_POST['file_id'] ?? 0);
    $st = $db->prepare("SELECT f.id, f.file_path, le.created_by FROM live_event_file f JOIN live_event le ON le.id = f.live_event_id WHERE f.id = ? AND f.description = ? AND le.kind = 'contact'");
    $st->execute([$fid, NS_SCAN_TAG]);
    $f = $st->fetch(PDO::FETCH_ASSOC);
    if (!$f) nsErr('找不到這個掃描檔', 404);
    if (!($isAdmin || (int)$f['created_by'] === $uid || nc_can_print_event($db, $uid, (int)$f['created_by']))) nsErr('沒有權限刪除', 403);
    require_once __DIR__ . '/../common/notice_files.php';
    $abs = eg_notice_abs_path($f['file_path']); if ($abs && is_file($abs)) @unlink($abs);
    $db->prepare("DELETE FROM live_event_file WHERE id = ?")->execute([$fid]);
    nsOut();
}

if ($action === 'delete') {
    $id = (int)($_POST['id'] ?? 0);
    $st = $db->prepare("SELECT created_by, source FROM live_event le WHERE id = ? AND " . NS_MANUAL_SQL);
    $st->execute([$id]);
    $ev = $st->fetch(PDO::FETCH_ASSOC);
    if (!$ev) nsErr('找不到這則', 404);
    if (!$isAdmin && (int)$ev['created_by'] !== $uid) nsErr('只能刪除自己發布的', 403);
    $kq = $db->prepare("SELECT kind FROM live_event WHERE id = ?"); $kq->execute([$id]);
    if ($kq->fetchColumn() === 'contact' && ($ev['source'] ?? '') === '歷史檔案') nsErr('歷史匯入的聯絡單請到「歷史檔案匯入」頁刪除', 403);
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
    foreach (['live_event_response', 'live_event_file', 'live_event_target', 'live_event_editor', 'live_event_party', 'live_event_contact', 'live_event_contact_sign'] as $t) {
        try { $db->prepare("DELETE FROM $t WHERE live_event_id = ?")->execute([$id]); } catch (Throwable $e) {}
    }
    $db->prepare("DELETE FROM live_event WHERE id = ?")->execute([$id]);
    nsOut();
}

nsErr('無效的操作');
