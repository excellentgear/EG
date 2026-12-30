<?php
// 手機頁用：回傳「與我相關（我是通知對象）」的公告清單與我的處理狀態。
// 判定對象方式與側邊欄鈴鐺一致（all / status / dept / user）。
ini_set('display_errors', '0');
error_reporting(E_ALL);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate'); // 避免手機 PWA 快取造成狀態不更新
require_once __DIR__ . '/../common/_config.php'; // session_start + $db

if (!isset($_SESSION['id'])) { echo json_encode(['ok' => false, 'msg' => '尚未登入']); exit(); }
$uid = (int)$_SESSION['id'];
// 全站超級管理員（id=1）不收任何通知／待辦（見 sideAndTopBarMenu.html）
if ($uid === 1) { echo json_encode(['ok' => true, 'sources' => [], 'total' => 0, 'page' => 1, 'size' => 20, 'pages' => 1, 'rows' => []]); exit(); }

$page = max(1, (int)($_GET['page'] ?? 1));
$size = (int)($_GET['size'] ?? 20);
if ($size < 1 || $size > 100) $size = 20;
$off = ($page - 1) * $size;
// 篩選（我的待辦頁用）：state=''/done/todo，source=來源名稱。沒帶＝與舊版（手機頁）完全相同。
$state  = in_array(($_GET['state'] ?? ''), ['done', 'todo'], true) ? $_GET['state'] : '';
$source = trim((string)($_GET['source'] ?? ''));

try {
    // 我的身分（含兼任 status2/status3）
    $statusIds = [-1];
    foreach (['status', 'status2', 'status3'] as $k) {
        if (isset($_SESSION[$k]) && $_SESSION[$k] !== '' && $_SESSION[$k] !== null) $statusIds[] = (int)$_SESSION[$k];
    }
    $statusIn = implode(',', array_unique($statusIds));

    // 我的部門（含兼任）
    $deptIds = [-1];
    foreach ($db->query("SELECT department_id FROM user_department_position_map WHERE user_id = " . $uid)->fetchAll(PDO::FETCH_COLUMN) as $d) {
        if ($d !== null && $d !== '') $deptIds[] = (int)$d;
    }
    $deptIn = implode(',', array_unique($deptIds));

    // 共用帳號（ai-rules/13）：登入的若是共用帳號，其成員被「指名」的通知也要列出並標「給 ○○○」。
    // 一般帳號 = 只有自己，行為與改造前完全相同。
    require_once __DIR__ . '/../common/shared_account_lib.php';
    $viewUids = eg_shared_view_uids($db, $uid);
    $viewIn   = implode(',', array_map('intval', $viewUids));
    $memberNames = eg_shared_member_names($db, $uid);   // member_uid => 姓名（非共用帳號時為空陣列）

    // 來源層級的「免點開自動已閱」規則：查詢之前先補寫本人該被自動標的已閱紀錄（沒設定規則＝零成本）
    try {
        require_once __DIR__ . '/../common/notice_autoread_lib.php';
        eg_notice_autoread_sync($db, $uid);
    } catch (Throwable $e) { error_log('[autoread] myNotices sync: ' . $e->getMessage()); }

    // 對象符合我的條件
    $match = "( t.target_type='all'
             OR (t.target_type='dept'   AND t.target_id IN ($deptIn))
             OR (t.target_type='user'   AND t.target_id IN ($viewIn)) )";

    $srcSql = '';
    if ($source !== '') $srcSql = " AND le.source = " . $db->quote($source);

    // 我收到的通知涵蓋哪些來源（下拉用；不受 source／state 篩選影響）
    $sources = $db->query("SELECT DISTINCT le.source FROM live_event le
                           JOIN live_event_target t ON t.live_event_id = le.id
                           WHERE $match AND le.source IS NOT NULL AND le.source <> ''
                           ORDER BY le.source")->fetchAll(PDO::FETCH_COLUMN);

    // 總筆數（去重）
    $total = (int)$db->query("SELECT COUNT(*) FROM (SELECT le.id FROM live_event le
                              JOIN live_event_target t ON t.live_event_id = le.id
                              WHERE $match $srcSql GROUP BY le.id) x")->fetchColumn();

    // 來源參照欄位（品質異常單通知用；欄位由 qa_notify 模組建立，尚未建立時略過）
    $hasRef = false;
    try { $hasRef = (bool)$db->query("SHOW COLUMNS FROM live_event LIKE 'ref_type'")->rowCount(); } catch (Exception $e) {}
    $refCols = $hasRef ? ", le.ref_type, le.ref_id" : "";

    // 本頁事件
    $rows = $db->query("SELECT le.id, le.title, le.content, le.source, le.eventdate, le.enddate, le.reply_deadline,
                               u.user_cname AS creator $refCols
                        FROM live_event le
                        JOIN live_event_target t ON t.live_event_id = le.id
                        LEFT JOIN `user` u ON u.id = le.created_by
                        WHERE $match $srcSql
                        GROUP BY le.id
                        ORDER BY le.eventdate DESC, le.id DESC
                        " . ($state !== '' ? "LIMIT 1500" : "LIMIT $size OFFSET $off"))->fetchAll(PDO::FETCH_ASSOC);

    $ids = array_column($rows, 'id');
    require_once __DIR__ . '/../common/notice_mode_lib.php';
    $myModes = [];  // event_id => [符合的對象列的 mode…]（最後交給 eg_notice_mode_pick 決定）
    $myMode = [];   // event_id => 'autoread'|'read'|'sign'|'reply'
    $resp = [];     // event_id => [read_at, signed_at, replied_at]
    $readSet = [];  // event_id => true (live_event_for_user 已閱)
    $forOf = [];    // event_id => member_uid（共用帳號代收成員的通知時）
    $respAll = [];  // event_id => user_id => 回應列
    $readAll = [];  // event_id => user_id => true

    if (!empty($ids)) {
        $in = implode(',', array_map('intval', $ids));

        // 我在各事件的通知方式（取最高義務）
        $tr = $db->query("SELECT live_event_id, target_type, target_id, mode FROM live_event_target WHERE live_event_id IN ($in)")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($tr as $t) {
            $tid = (int)$t['target_id'];
            $matched = ($t['target_type'] === 'all')
                || ($t['target_type'] === 'status' && in_array($tid, $statusIds, true))
                || ($t['target_type'] === 'dept'   && in_array($tid, $deptIds, true))
                || ($t['target_type'] === 'user'   && in_array($tid, $viewUids, true));
            if (!$matched) continue;
            $eid = (int)$t['live_event_id'];
            $myModes[$eid][] = $t['mode'];
            // 這則是「代收成員的」→ 記下給誰的（顯示標籤、完成狀態要看該成員）
            if ($t['target_type'] === 'user' && $tid !== $uid && isset($memberNames[$tid])) $forOf[$eid] = $tid;
        }
        foreach ($myModes as $eid => $ms) $myMode[$eid] = eg_notice_mode_pick($ms);

        // 回應（回簽/回覆）：含代收成員的，取「該則負責人」的狀態
        $rs = $db->query("SELECT live_event_id, user_id, read_at, signed_at, replied_at FROM live_event_response
                          WHERE user_id IN ($viewIn) AND live_event_id IN ($in)")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rs as $r) $respAll[(int)$r['live_event_id']][(int)$r['user_id']] = $r;

        // 純已閱：同上
        $fr = $db->query("SELECT live_event_id, user_id FROM live_event_for_user
                          WHERE user_id IN ($viewIn) AND oready_read=1 AND live_event_id IN ($in)")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($fr as $r) $readAll[(int)$r['live_event_id']][(int)$r['user_id']] = true;

        foreach ($ids as $eid) {
            $owner = $forOf[(int)$eid] ?? $uid;    // 這則的負責人（代收＝成員本人）
            if (isset($respAll[(int)$eid][$owner])) $resp[(int)$eid] = $respAll[(int)$eid][$owner];
            if (isset($readAll[(int)$eid][$owner])) $readSet[(int)$eid] = true;
        }
    }

    $today = date('Y-m-d');
    $data = [];
    // 流程型通知：任何人（含其他收件人）已回簽／回覆／已閱的事件
    $anyDone = [];
    if (!empty($ids) && $hasRef) {
        $in2 = implode(',', array_map('intval', $ids));
        foreach ($db->query("SELECT DISTINCT live_event_id FROM live_event_response
                             WHERE live_event_id IN ($in2) AND (signed_at IS NOT NULL OR replied_at IS NOT NULL)")->fetchAll(PDO::FETCH_COLUMN) as $x) $anyDone[(int)$x] = true;
    }
    // 越南籍：有越南文版本的公告改用越南文標題／摘要（沒翻譯維持中文）
    $viTr = [];
    try {
        require_once __DIR__ . '/../common/nationality_lib.php';
        if (eg_ui_lang($db, $uid) === 'vi' && $rows) {
            $in = implode(',', array_map(function ($x) { return (int)$x['id']; }, $rows));
            foreach ($db->query("SELECT live_event_id, title, content FROM live_event_i18n WHERE lang='vi' AND live_event_id IN ($in) AND title<>''")->fetchAll(PDO::FETCH_ASSOC) as $t) $viTr[(int)$t['live_event_id']] = $t;
        }
    } catch (Throwable $e) { $viTr = []; }
    // 品質異常單要填資料的待辦通知：是否完成以異常單資料為準
    $qabState = [];
    if (!empty($ids) && $hasRef) {
        require_once __DIR__ . '/../common/qab_todo_notice_lib.php';
        $qabTodo = qab_todo_context($db);
        $in3 = implode(',', array_map('intval', $ids));
        foreach ($db->query("SELECT le.id, {$qabTodo['expr']} AS s FROM live_event le WHERE le.id IN ($in3)")->fetchAll(PDO::FETCH_ASSOC) as $x) {
            if ($x['s'] === null) continue;
            if (!(int)$x['s']) $qabState[(int)$x['id']] = true;                                   // 已填完
            elseif ((int)$x['id'] > $qabTodo['after']) $qabState[(int)$x['id']] = false;          // 還沒填：看過不算完成
        }
    }
    foreach ($rows as $r) {
        $eid = (int)$r['id'];
        if (isset($viTr[$eid])) { $r['title'] = $viTr[$eid]['title']; if (trim((string)$viTr[$eid]['content']) !== '') $r['content'] = $viTr[$eid]['content']; }
        $mode = $myMode[$eid] ?? 'read';
        $rp = $resp[$eid] ?? null;
        $hasRead = !empty($readSet[$eid]) || ($rp && !empty($rp['read_at']));
        // autoread（開啟自動已閱）的完成條件與 read 相同＝有已閱紀錄；差別只在前端會自動幫他標
        $done = (($mode === 'read' || $mode === 'autoread') && $hasRead)
             || ($mode === 'sign' && $rp && !empty($rp['signed_at']))
             || ($mode === 'reply' && $rp && !empty($rp['replied_at']));
        // 流程型通知（有 ref_type，如簽呈、異常單）是「一件事、任一人處理即可」：
        // ① 流程端已處理而把通知結束（enddate 已過）→ 已處理（簽呈批示後只關通知、不寫回簽時間）
        // ② 同一則通知的其他收件人已回簽／回覆／已閱 → 這件事已有人處理，我這邊也算已處理
        if (!$done && !empty($r['ref_type'])) {
            if (!empty($r['enddate']) && $r['enddate'] < $today) $done = true;
            elseif (isset($anyDone[$eid])) $done = true;
        }
        if (isset($qabState[$eid])) $done = $qabState[$eid] || (!empty($r['enddate']) && $r['enddate'] < $today);
        $expired = !empty($r['reply_deadline']) && $r['reply_deadline'] < $today;
        $data[] = [
            'id'        => $eid,
            'title'     => $r['title'],
            'snippet'   => mb_substr((string)$r['content'], 0, 60),
            'source'    => $r['source'] ?: '',
            'creator'   => $r['creator'] ?: '',
            'eventdate' => $r['eventdate'],
            'enddate'   => $r['enddate'],
            'reply_deadline' => $r['reply_deadline'],
            'mode'      => $mode,     // autoread / read / sign / reply
            'done'      => $done,     // 我是否已完成該義務
            'read'      => $hasRead,  // 是否已閱
            'expired'   => $expired,  // 回覆/回簽期限已過
            'ref_type'  => $r['ref_type'] ?? '',   // 'QA'=品質異常單通知 → 前端導向異常單頁
            'ref_id'    => isset($r['ref_id']) ? (int)$r['ref_id'] : 0,
            // 共用帳號代收：這則是給哪位成員的（0＝給自己）。前端顯示「給 ○○○」，回簽需輸本人密碼
            'for_uid'   => (int)($forOf[$eid] ?? 0),
            'for_name'  => isset($forOf[$eid]) ? ($memberNames[$forOf[$eid]] ?? '') : '',
        ];
    }

    // 已處理／未處理要看過每則的完成狀態才知道，所以先全撈（上限 1500 則）再在這裡篩選、分頁
    if ($state !== '') {
        $data = array_values(array_filter($data, function ($r) use ($state) { return $state === 'done' ? $r['done'] : !$r['done']; }));
        $total = count($data);
        $data = array_slice($data, $off, $size);
    }

    echo json_encode([
        'ok' => true, 'sources' => $sources, 'total' => $total, 'page' => $page, 'size' => $size,
        'pages' => max(1, (int)ceil($total / $size)), 'rows' => $data,
    ], JSON_UNESCAPED_UNICODE);
} catch (PDOException $e) {
    echo json_encode(['ok' => false, 'msg' => '資料庫錯誤']);
}
