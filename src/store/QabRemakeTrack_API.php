<?php
/**
 * 報廢重製追蹤 API —— 2026-12-02 建立（邏輯在 src/common/qab_remake_track_lib.php）
 *
 * 角色（roles.module='qab_remake_track'）：qrt_admin 管理員／qrt_user 一般使用者／qrt_view 唯讀
 *   · 檢視：三種都可；改「逾期工作天數」：管理員＋一般使用者（每次改動留紀錄）；改「通知人員」：僅管理員
 *   · 設計按【補發圖】(draw)：不走本模組角色——由訂單追蹤頁呼叫，規則同轉生管：被指派為該訂單設計者或管理員
 */
session_start();
require_once __DIR__ . '/../common/api_guard.php';
require_once __DIR__ . '/../common/_config.php';
require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../common/qab_remake_track_lib.php';
require_once __DIR__ . '/../common/people_lib.php';

header('Content-Type: application/json; charset=utf-8');
function qout(array $a = []) { echo json_encode(array_merge(['success' => true], $a), JSON_UNESCAPED_UNICODE); exit; }
function qerr(string $m, int $code = 400, array $x = []) { http_response_code($code); echo json_encode(array_merge(['success' => false, 'message' => $m], $x), JSON_UNESCAPED_UNICODE); exit; }

$uid = (int)($_SESSION['id'] ?? 0);
if ($uid <= 0) qerr('未登入', 401, ['code' => 'LOGIN']);
try {
    $db = (new DBConnection())->getPDO();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    qrt_schema($db);
} catch (Throwable $e) { qerr('DB連線失敗：' . $e->getMessage(), 500); }
if (empty($_SESSION['qrt_csrf'])) $_SESSION['qrt_csrf'] = bin2hex(random_bytes(16));
session_write_close();

$action = $_POST['action'] ?? $_GET['action'] ?? '';

try {
    /* ── 設計按補發圖：與轉生管同規則（自己被指派的設計或管理員） ── */
    if ($action === 'draw') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') qerr('請用 POST', 405);
        $oid = (int)($_POST['order_id'] ?? 0);
        $st = $db->prepare("SELECT ate, pmGet FROM order_track WHERE Order_id=?");
        $st->execute([$oid]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) qerr('找不到這張訂單');
        $isAdm = $uid === 1 || qrt_has_role($db, $uid, ['admin', 'superadmin']);
        if (!$isAdm && (int)$t['ate'] !== $uid) qerr('只有這張訂單被指派的設計或管理員可以按【補發圖】', 403);
        $n = qrt_draw($db, $oid, $uid);
        if ($n < 1) qerr('這張訂單目前沒有待補發圖的報廢重補（可能已被按過，請重新整理頁面）');
        qout(['count' => $n]);
    }

    $P = qrt_perms($db, $uid);
    if (!$P['canView']) qerr('無「報廢重製追蹤」使用權限', 403);

    $WRITE = ['settings_save'];
    if (in_array($action, $WRITE, true)) {
        $tok = $_POST['csrf'] ?? '';
        if (!is_string($tok) || $tok === '' || !hash_equals((string)$_SESSION['qrt_csrf'], $tok))
            qerr('連線憑證失效，請重新整理頁面後再試 (CSRF)', 400, ['code' => 'CSRF']);
    }

    switch ($action) {
        case 'list': {
            $f = ['part' => $_GET['part'] ?? '', 'cust_id' => $_GET['cust_id'] ?? '', 'cust_name' => $_GET['cust_name'] ?? '',
                  'bom' => $_GET['bom'] ?? '', 'abn' => $_GET['abn'] ?? ''];
            $tab = ($_GET['tab'] ?? 'open') === 'done' ? 'done' : 'open';
            $r = qrt_list($db, $f, $tab, (int)($_GET['page'] ?? 1), (int)($_GET['per'] ?? 10));
            // 兩個分頁的筆數（不受篩選以外的影響，顯示在分頁標籤上）
            $other = qrt_list($db, $f, $tab === 'done' ? 'open' : 'done', 1, 10);
            qout($r + ['other_total' => $other['total']]);
        }
        case 'settings_get': {
            $set = qrt_settings($db);
            $map = [];
            foreach (eg_people_list($db, []) as $p) $map[(int)$p['id']] = $p;
            $names = [];
            foreach ($set['notify_uids'] as $i) {
                $x = $map[$i] ?? null;
                $names[] = ['id' => $i, 'name' => $x ? (string)$x['user_cname'] : ('#' . $i . '（已離職）'), 'dept' => $x ? (string)$x['dept_name'] : ''];
            }
            $depts = $db->query("SELECT id, name FROM department ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
            qout(['days' => $set['days'], 'people' => $names, 'depts' => $depts, 'log' => qrt_setting_log($db, 30),
                  'can_days' => $P['canEditDays'], 'can_people' => $P['canEditPeople'], 'csrf' => $_SESSION['qrt_csrf']]);
        }
        case 'dept_people': {
            $did = (int)($_GET['dept_id'] ?? 0);
            if ($did <= 0) qout(['people' => []]);
            $out = [];
            foreach (eg_people_list($db, ['dept_ids' => [$did], 'all_posts' => true]) as $p)
                $out[] = ['id' => (int)$p['id'], 'name' => (string)$p['user_cname'], 'pos' => (string)$p['position_name']];
            qout(['people' => $out]);
        }
        case 'settings_save': {
            $changed = [];
            if (isset($_POST['days'])) {
                if (!$P['canEditDays']) qerr('沒有修改工作天數的權限', 403);
                $d = trim((string)$_POST['days']);
                if (!ctype_digit($d) || (int)$d < 1 || (int)$d > 60) qerr('工作天數請填 1～60 的整數');
                if (qrt_setting_set($db, 'days', (string)(int)$d, $uid)) $changed[] = 'days';
            }
            if (array_key_exists('notify_uids', $_POST)) {
                if (!$P['canEditPeople']) qerr('只有管理員可以設定通知人員', 403);
                $a = json_decode((string)$_POST['notify_uids'], true);
                if (!is_array($a)) qerr('通知人員格式不正確');
                $ids = [];
                foreach ($a as $i) {
                    $i = (int)$i;
                    if ($i <= 0) continue;
                    $c = $db->prepare("SELECT 1 FROM `user` WHERE id=? AND state=1");
                    $c->execute([$i]);
                    if (!$c->fetchColumn()) qerr('通知人員中有不存在或已離職的人，請重新選擇');
                    $ids[$i] = $i;
                }
                if (qrt_setting_set($db, 'notify_uids', json_encode(array_values($ids)), $uid)) $changed[] = 'notify_uids';
            }
            qout(['changed' => $changed]);
        }
        default: qerr('無效的操作');
    }
} catch (Throwable $e) {
    error_log('QabRemakeTrack_API: ' . $e->getMessage());
    qerr('系統錯誤：' . $e->getMessage(), 500);
}
