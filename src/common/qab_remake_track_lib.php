<?php
/**
 * qab_remake_track_lib.php — 「報廢重製追蹤」（2026-12-02）
 * ═════════════════════════════════════════════════════════════════
 * 異常單判定報廢、業務回覆「補做」之後的後續追蹤：
 *
 *   業務回覆補做（原訂單已轉生管）
 *     → 不再通知設計、也不再另建新訂單；改成把「原訂單」標成需補件：
 *        · 訂單追蹤該列自動置頂、轉生管欄多一顆【補發圖】
 *        · 業務備註最上方長出標籤「異常報廢重補 N PCS」＋異常單號（系統顯示，不是備註內容、刪不掉）
 *     → 追蹤狀態＝「已通知設計」
 *   設計按【補發圖】 → 取消置頂、狀態＝「已出圖 MM/DD」
 *   生管開新 BOM 並綁到原訂單 → 狀態＝BOM 號碼（開完 BOM 算完成）
 *   BOM 完工(bom.processing_state=1) → 移到頁內「已完結」分頁
 *
 * 資料全放在既有的 qab_remake（加欄位），不另建主表，也不動 order_track：
 *   track=1            這筆走「標記原訂單」流程（舊的「建新訂單」流程 track=0，不進本頁）
 *   design_notified_at 通知設計（＝標記原訂單）的時間，逾期提醒由這天起算工作天
 *   drawn_at/drawn_by  設計按補發圖
 *   baseline_boms      標記當下原訂單已綁的 BOM（之後新綁的、不在名單內的才算「重新開的 BOM」）
 *   new_bom/new_bom_at 偵測到的重補 BOM
 *
 * ★偵測 BOM 用「baseline 之外新綁到原訂單的 BOM」而不是看 created_at：
 *   BOM總覽改綁訂單時是「整批刪掉再重插」，created_at 會被洗新，舊 BOM 會被誤當成新開的。
 */

if (!function_exists('qrt_schema')) {

function qrt_schema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    if (function_exists('qab_remake_schema')) qab_remake_schema($db);
    // MySQL 9.4 沒有 ADD COLUMN IF NOT EXISTS → 先查再逐欄 ALTER（DDL 會隱式 commit，絕不可在交易內呼叫本函式）
    $have = [];
    foreach ($db->query("SHOW COLUMNS FROM qab_remake")->fetchAll(PDO::FETCH_ASSOC) as $c) $have[$c['Field']] = 1;
    $add = [
        'track'              => "TINYINT NOT NULL DEFAULT 0 COMMENT '1=標記原訂單需補件(報廢重製追蹤)'",
        'design_notified_at' => "DATETIME NULL COMMENT '通知設計(標記原訂單)的時間'",
        'drawn_at'           => "DATETIME NULL COMMENT '設計按補發圖'",
        'drawn_by'           => "INT NULL",
        'baseline_boms'      => "TEXT NULL COMMENT '標記當下原訂單已綁的BOM(JSON)'",
        'new_bom'            => "VARCHAR(64) NULL COMMENT '偵測到的重補BOM'",
        'new_bom_at'         => "DATETIME NULL",
        'remind_at'          => "DATETIME NULL COMMENT '逾期未開BOM提醒已發送時間'",
        'track_order_id'     => "INT NULL COMMENT '被追蹤的訂單：track=1 是原訂單、track=2 是補做時建立的新訂單'",
        'cancel_bom'         => "VARCHAR(64) NULL COMMENT '補做改成不補時，已開出的重補BOM（BOM總覽紅字提示應取消）'",
    ];
    foreach ($add as $col => $def) {
        if (!isset($have[$col])) $db->exec("ALTER TABLE qab_remake ADD COLUMN `$col` $def");
    }
    // 舊資料補進來：已回覆補做、當時已建立補做訂單的（track=0）→ track=2，由通知設計當時（回覆時間）起算
    $db->exec("UPDATE qab_remake SET track=2, track_order_id=new_order_id, design_notified_at=COALESCE(answered_at, created_at)
               WHERE status='remake' AND track=0 AND new_order_id IS NOT NULL AND new_order_id>0");
    $db->exec("CREATE TABLE IF NOT EXISTS qrt_setting (
        k VARCHAR(40) NOT NULL PRIMARY KEY, v TEXT NULL,
        updated_by INT NULL, updated_at DATETIME NULL
    ) DEFAULT CHARSET=utf8mb4 COMMENT='報廢重製追蹤設定'");
    $db->exec("CREATE TABLE IF NOT EXISTS qrt_setting_log (
        id INT AUTO_INCREMENT PRIMARY KEY, k VARCHAR(40) NOT NULL,
        old_v TEXT NULL, new_v TEXT NULL, changed_by INT NOT NULL, changed_at DATETIME NOT NULL,
        KEY idx_k (k, id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='報廢重製追蹤設定異動紀錄'");
}

/* ───────────── 權限：管理員／一般使用者／唯讀 ───────────── */

function qrt_has_role(PDO $db, int $uid, array $codes): bool
{
    if ($uid <= 0 || !$codes) return false;
    $in = implode(',', array_fill(0, count($codes), '?'));
    $st = $db->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.role_id=ur.role_id WHERE ur.user_id=? AND r.role_code IN ($in) LIMIT 1");
    $st->execute(array_merge([$uid], $codes));
    return (bool)$st->fetchColumn();
}

function qrt_perms(PDO $db, int $uid): array
{
    $none = ['canView' => false, 'canEditDays' => false, 'canEditPeople' => false, 'role' => '', 'uid' => $uid];
    if ($uid <= 0) return $none;
    $st = $db->prepare("SELECT state, user_status FROM `user` WHERE id=?");
    $st->execute([$uid]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u || (int)$u['state'] === 0 || (int)$u['user_status'] === 90) return $none;
    $isAdm = $uid === 1 || qrt_has_role($db, $uid, ['admin', 'superadmin', 'qrt_admin']);
    if ($isAdm) return ['canView' => true, 'canEditDays' => true, 'canEditPeople' => true, 'role' => '管理員', 'uid' => $uid];
    if (qrt_has_role($db, $uid, ['qrt_user']))
        return ['canView' => true, 'canEditDays' => true, 'canEditPeople' => false, 'role' => '一般使用者', 'uid' => $uid];
    if (qrt_has_role($db, $uid, ['qrt_view']))
        return ['canView' => true, 'canEditDays' => false, 'canEditPeople' => false, 'role' => '唯讀', 'uid' => $uid];
    return $none;
}

/* ───────────── 設定（逾期工作天數／通知人員）＋異動紀錄 ───────────── */

function qrt_settings(PDO $db): array
{
    qrt_schema($db);
    $out = ['days' => 3, 'notify_uids' => []];
    foreach ($db->query("SELECT k, v FROM qrt_setting")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($r['k'] === 'days') $out['days'] = max(1, min(60, (int)$r['v']));
        if ($r['k'] === 'notify_uids') { $a = json_decode((string)$r['v'], true); $out['notify_uids'] = is_array($a) ? array_values(array_unique(array_map('intval', $a))) : []; }
    }
    return $out;
}

/** 寫入一個設定值並留異動紀錄（誰、什麼時候、舊→新）。值沒變就不寫。 */
function qrt_setting_set(PDO $db, string $k, string $newV, int $uid): bool
{
    qrt_schema($db);
    $st = $db->prepare("SELECT v FROM qrt_setting WHERE k=?");
    $st->execute([$k]);
    $old = $st->fetchColumn();
    if ($old !== false && (string)$old === $newV) return false;
    $db->beginTransaction();
    try {
        $db->prepare("INSERT INTO qrt_setting (k,v,updated_by,updated_at) VALUES (?,?,?,NOW())
                      ON DUPLICATE KEY UPDATE v=VALUES(v), updated_by=VALUES(updated_by), updated_at=NOW()")->execute([$k, $newV, $uid]);
        $db->prepare("INSERT INTO qrt_setting_log (k,old_v,new_v,changed_by,changed_at) VALUES (?,?,?,?,NOW())")
           ->execute([$k, $old === false ? null : (string)$old, $newV, $uid]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    return true;
}

function qrt_setting_log(PDO $db, int $limit = 30): array
{
    qrt_schema($db);
    $rows = $db->query("SELECT l.*, u.user_cname FROM qrt_setting_log l LEFT JOIN `user` u ON u.id=l.changed_by ORDER BY l.id DESC LIMIT " . (int)$limit)->fetchAll(PDO::FETCH_ASSOC);
    $names = function (string $v): string {
        $a = json_decode($v, true);
        return is_array($a) ? implode('、', array_map(function ($i) { return '#' . $i; }, $a)) : $v;
    };
    $out = [];
    foreach ($rows as $r) {
        $what = $r['k'] === 'days' ? '逾期工作天數' : '通知人員';
        $out[] = ['when' => (string)$r['changed_at'], 'who' => (string)$r['user_cname'], 'what' => $what,
                  'old' => $r['k'] === 'days' ? (string)$r['old_v'] : (string)$r['old_v'], 'new' => (string)$r['new_v'], 'k' => $r['k']];
    }
    return $out;
}

/* ───────────── 標記原訂單（業務回覆補做時呼叫） ───────────── */

/** 這張訂單目前綁了哪些 BOM */
function qrt_order_boms(PDO $db, int $orderId): array
{
    $st = $db->prepare("SELECT DISTINCT bom FROM bom_order_process_map WHERE order_id=?");
    $st->execute([$orderId]);
    return array_values(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)));
}

/** 原訂單已轉生管（才走標記流程；還在設計手上的訂單走原本流程） */
function qrt_src_order_if_trackable(PDO $db, array $row): ?array
{
    $sid = (int)($row['src_order_id'] ?? 0);
    if ($sid <= 0) return null;
    $st = $db->prepare("SELECT Order_id, Order_oo, pmGet, Order_status FROM order_track WHERE Order_id=?");
    $st->execute([$sid]);
    $t = $st->fetch(PDO::FETCH_ASSOC);
    if (!$t || empty($t['pmGet'])) return null;
    return $t;
}

/** 原製令綁的訂單上被指派的設計（判定不出原訂單時，補做訂單用它自動帶入設計）；找不到回 0 */
function qrt_design_from_bom(PDO $db, string $bom): int
{
    $bom = trim($bom);
    if ($bom === '') return 0;
    $st = $db->prepare("SELECT t.ate FROM bom_order_process_map m JOIN order_track t ON t.Order_id=m.order_id
                        JOIN `user` u ON u.id=t.ate AND u.state=1 WHERE m.bom=? AND t.ate IS NOT NULL ORDER BY m.id LIMIT 1");
    $st->execute([$bom]);
    return (int)$st->fetchColumn();
}

/** 這些訂單是不是「異常單補做時自動建立的訂單」（業務備註由系統寫入，不可修改）：回傳 [Order_id => 1] */
function qrt_auto_order_ids(PDO $db, array $orderIds): array
{
    $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
    if (!$orderIds) return [];
    qrt_schema($db);
    $out = [];
    foreach ($db->query("SELECT DISTINCT new_order_id FROM qab_remake WHERE status='remake' AND new_order_id IN (" . implode(',', $orderIds) . ")")->fetchAll(PDO::FETCH_COLUMN) as $i) $out[(int)$i] = 1;
    return $out;
}

/* ───────────── 訂單追蹤用：置頂／補發圖鈕／備註標籤 ───────────── */

/** 置頂／批圖中條件：設計還沒補發圖（或還沒把補做訂單轉生管）的報廢重補訂單 */
function qrt_pin_sql(string $orderAlias = 'ot'): string
{
    // track=1：原訂單被標成需補件、設計還沒按補發圖；track=2：補做時另建的新訂單，設計還沒把它轉生管
    // 效能（2026-12-04）：原本是逐列相關的 EXISTS ＋ COALESCE(...) = Order_id，
    // 索引用不上，每一列訂單都要重算一次（全部年份統計實測 1.5 秒）。改成「先取出符合條件的訂單 id 集合
    // 再比對」，結果與舊寫法逐列完全相同（30,021 列比對 0 差異），實測 17ms。
    // COALESCE(...) IS NOT NULL 一定要留：集合裡有 NULL 時 NOT (x IN (...)) 會變 NULL 而非 TRUE。
    return "(({$orderAlias}.Order_id IN (SELECT COALESCE(_qr.track_order_id, _qr.src_order_id) FROM qab_remake _qr
                  WHERE _qr.status = 'remake' AND _qr.track = 1 AND _qr.drawn_at IS NULL
                  AND COALESCE(_qr.track_order_id, _qr.src_order_id) IS NOT NULL))
              OR ({$orderAlias}.pmGet IS NULL AND {$orderAlias}.Order_id IN (SELECT COALESCE(_qr.track_order_id, _qr.src_order_id) FROM qab_remake _qr
                  WHERE _qr.status = 'remake' AND _qr.track = 2 AND COALESCE(_qr.track_order_id, _qr.src_order_id) IS NOT NULL)))";
}

/** ORDER BY 前綴（含結尾逗號）；失敗時回空字串＝不置頂也不影響清單 */
function qrt_pin_prefix(PDO $db): string
{
    try { qrt_schema($db); return qrt_pin_sql('ot') . ' DESC, '; } catch (Throwable $e) { return ''; }
}

/** [Order_id => [ ['order_id','no','qty','drawn'(bool),'drawn_md','bom'] …]]（track=1 且業務回覆補做的） */
function qrt_marks_for_orders(PDO $db, array $orderIds): array
{
    $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
    if (!$orderIds) return [];
    qrt_schema($db);
    $in = implode(',', $orderIds);
    $rows = $db->query("SELECT r.order_id, r.track, COALESCE(r.track_order_id, r.src_order_id) AS oid, r.remake_qty, r.drawn_at, r.new_bom, o.abnormal_order_no,
                               (SELECT t.pmGet FROM order_track t WHERE t.Order_id = COALESCE(r.track_order_id, r.src_order_id)) AS pm
                        FROM qab_remake r JOIN qa_abnormal_order o ON o.id=r.order_id AND o.deleted_at IS NULL
                        WHERE r.track IN (1,2) AND r.status='remake' AND COALESCE(r.track_order_id, r.src_order_id) IN ($in) ORDER BY r.id")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $out[(int)$r['oid']][] = [
            'order_id' => (int)$r['order_id'], 'no' => (string)$r['abnormal_order_no'], 'qty' => (int)$r['remake_qty'], 'track' => (int)$r['track'],
            // track=2：新訂單轉生管就算已出圖（sync 之前先用 pmGet 判斷，免得多一輪才更新）
            'drawn' => !empty($r['drawn_at']) || ((int)$r['track'] === 2 && !empty($r['pm'])), 'drawn_md' => !empty($r['drawn_at']) ? date('n/j', strtotime($r['drawn_at'])) : '',
            'bom' => (string)$r['new_bom'],
        ];
    }
    return $out;
}

/** 設計按【補發圖】：這張原訂單上所有還沒出圖的補件一起標成已出圖。回傳筆數。 */
function qrt_draw(PDO $db, int $orderId, int $uid): int
{
    qrt_schema($db);
    $st = $db->prepare("UPDATE qab_remake SET drawn_at=NOW(), drawn_by=?, updated_at=NOW()
                        WHERE src_order_id=? AND track=1 AND status='remake' AND drawn_at IS NULL");
    $st->execute([$uid, $orderId]);
    return $st->rowCount();
}

/**
 * 業務把「補做」改成「不補」（track=1，原訂單標記流程）：紀錄取消；已經開出重補 BOM 的，記下 BOM 號碼
 * （BOM總覽會用紅字註記「報廢已改不補，此BOM應取消」）並通知生管部門。
 * @return string 被取消的重補 BOM 號碼（沒有則空字串）
 */
function qrt_cancel(PDO $db, array $row, array $o, int $uid): string
{
    qrt_sync_bom($db);
    $st = $db->prepare("SELECT new_bom FROM qab_remake WHERE id=?");
    $st->execute([$row['id']]);
    $bom = trim((string)$st->fetchColumn());
    if ($bom === '') return '';
    $db->prepare("UPDATE qab_remake SET cancel_bom=? WHERE id=?")->execute([$bom, $row['id']]);
    try {
        require_once __DIR__ . '/org_role_lib.php';
        require_once __DIR__ . '/people_lib.php';
        $dept = array_map('intval', eg_org_dept_ids($db, 'pm_dept'));
        $uids = [];
        if ($dept) foreach (eg_people_list($db, ['dept_ids' => $dept]) as $p) $uids[(int)$p['id']] = (int)$p['id'];
        foreach (qrt_settings($db)['notify_uids'] as $i) $uids[(int)$i] = (int)$i;
        if ($uids) {
            $no = (string)($o['abnormal_order_no'] ?? '');
            qrt_send($db, array_values($uids), '報廢已改不補，請取消重補BOM：' . $bom,
                '異常單 ' . $no . ' 原判定報廢補做，業務已改成「不補」，請取消為此補做開立的 BOM ' . $bom . '（BOM總覽已用紅字註記）。', (int)$row['id']);
        }
    } catch (Throwable $e) { error_log('qrt_cancel notify: ' . $e->getMessage()); }
    return $bom;
}

/* ───────────── 偵測生管開的重補 BOM／BOM 完工 ───────────── */

/**
 * 出過圖、還沒偵測到 BOM 的補件：看原訂單有沒有「baseline 之外」新綁的 BOM，有就記下來（同一張 BOM 只認領一次）。
 * 頁面載入與提醒檢查時順路呼叫，成本是一支小查詢。
 */
function qrt_sync_bom(PDO $db): int
{
    qrt_schema($db);
    $n = 0;
    $rows = $db->query("SELECT r.id, r.track, r.drawn_at, r.baseline_boms, COALESCE(r.track_order_id, r.src_order_id) AS oid, ot.pmGet
                        FROM qab_remake r LEFT JOIN order_track ot ON ot.Order_id = COALESCE(r.track_order_id, r.src_order_id)
                        WHERE r.track IN (1,2) AND r.status='remake' AND r.new_bom IS NULL ORDER BY r.id")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $drawn = $r['drawn_at'];
        if (empty($drawn) && (int)$r['track'] === 2 && !empty($r['pmGet'])) {
            // 補做時另建的新訂單：設計把它轉生管＝已出圖（日期取轉生管日）
            $db->prepare("UPDATE qab_remake SET drawn_at=? WHERE id=? AND drawn_at IS NULL")->execute([$r['pmGet'], $r['id']]);
            $drawn = $r['pmGet'];
        }
        if (empty($drawn) || (int)$r['oid'] <= 0) continue;
        $base = json_decode((string)$r['baseline_boms'], true);
        $base = is_array($base) ? array_map('strval', $base) : [];
        $st = $db->prepare("SELECT bom FROM bom_order_process_map WHERE order_id=? ORDER BY id");
        $st->execute([(int)$r['oid']]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $b) {
            $b = (string)$b;
            if (in_array($b, $base, true)) continue;
            $c = $db->prepare("SELECT 1 FROM qab_remake WHERE new_bom=? AND id<>?");
            $c->execute([$b, $r['id']]);
            if ($c->fetchColumn()) continue;
            $db->prepare("UPDATE qab_remake SET new_bom=?, new_bom_at=NOW(), updated_at=NOW() WHERE id=? AND new_bom IS NULL")->execute([$b, $r['id']]);
            $n++;
            break;
        }
    }
    return $n;
}

/* ───────────── BOM 綁定訂單候選：加上「異常報廢重補 N PCS」 ───────────── */

/**
 * 在 get_orders_for_d_id 的訂單清單上補欄位：該訂單有出過圖、還沒開 BOM 的重補時，
 *   remake_qty / remake_no ＝ 重補數量與異常單號，
 *   available_qty ＝ 重補數量（綁這個 BOM 的數量要是補的數量，不看原訂單剩多少）。
 */
function qrt_adjust_order_candidates(PDO $db, array $orders, string $curBom = ''): array
{
    try {
        qrt_schema($db);
        $ids = array_values(array_filter(array_map(function ($o) { return (int)($o['Order_id'] ?? 0); }, $orders)));
        if (!$ids) return $orders;
        $in = implode(',', $ids);
        $rows = $db->query("SELECT r.src_order_id, r.remake_qty, o.abnormal_order_no FROM qab_remake r
                            JOIN qa_abnormal_order o ON o.id=r.order_id AND o.deleted_at IS NULL
                            WHERE r.track=1 AND r.status='remake' AND r.drawn_at IS NOT NULL AND (r.new_bom IS NULL OR r.new_bom = " . $db->quote($curBom) . ")
                              AND r.src_order_id IN ($in)")->fetchAll(PDO::FETCH_ASSOC);
        $by = [];
        foreach ($rows as $r) {
            $k = (int)$r['src_order_id'];
            $by[$k]['qty'] = ($by[$k]['qty'] ?? 0) + (int)$r['remake_qty'];
            $by[$k]['no'][] = (string)$r['abnormal_order_no'];
        }
        foreach ($orders as &$o) {
            $k = (int)($o['Order_id'] ?? 0);
            if (!isset($by[$k])) continue;
            $o['remake_qty'] = $by[$k]['qty'];
            $o['remake_no'] = implode('、', $by[$k]['no']);
            $o['remake_label'] = '異常報廢重補 ' . $by[$k]['qty'] . ' PCS';
            // 重補的 BOM 綁定數量就是「補的數量」：不論原訂單還剩多少，可綁量都以重補數量為準
            if (isset($o['available_qty'])) $o['available_qty'] = $by[$k]['qty'];
            if (isset($o['available_qty_for_bind'])) $o['available_qty_for_bind'] = $by[$k]['qty'];
        }
        unset($o);
    } catch (Throwable $e) { error_log('qrt_adjust_order_candidates: ' . $e->getMessage()); }
    return $orders;
}

/* ───────────── 列表（本頁） ───────────── */

function qrt_status_of(array $r): array
{
    if (!empty($r['new_bom'])) return ['kind' => 'bom', 'text' => (string)$r['new_bom']];
    if (!empty($r['drawn_at'])) return ['kind' => 'drawn', 'text' => '已出圖 ' . date('m/d', strtotime($r['drawn_at']))];
    $dn = trim((string)($r['design_name'] ?? ''));
    return ['kind' => 'notified', 'text' => '已通知設計' . ($dn !== '' ? '-' . $dn : '')];
}

/**
 * @param array $f  part, cust_id, cust_name, bom, abn（皆模糊）
 * @param string $tab 'open' 追蹤中｜'done' 已完結（重補 BOM 已完工）
 */
function qrt_list(PDO $db, array $f, string $tab, int $page, int $per): array
{
    qrt_schema($db);
    qrt_sync_bom($db);
    $per = in_array($per, [10, 20, 50, 100], true) ? $per : 10;
    $page = max(1, $page);
    $where = ["r.track IN (1,2)", "r.status='remake'"];
    $args = [];
    $like = function (string $col, string $v) use (&$where, &$args) {
        $v = trim($v);
        if ($v === '') return;
        $where[] = "$col LIKE ?"; $args[] = '%' . $v . '%';
    };
    $like("CONCAT_WS(' ', ot.d_id, ds.D_Setting_Id, ds.Drawing_No)", (string)($f['part'] ?? ''));
    $like("ot.Client_name_ID", (string)($f['cust_id'] ?? ''));
    $like("COALESCE(NULLIF(cl.customer,''), ot.Client_name)", (string)($f['cust_name'] ?? ''));
    $like("r.bom_no", (string)($f['bom'] ?? ''));
    $like("o.abnormal_order_no", (string)($f['abn'] ?? ''));
    $doneCond = "(r.new_bom IS NOT NULL AND EXISTS (SELECT 1 FROM bom bb WHERE bb.bom=r.new_bom AND bb.processing_state=1))";
    $where[] = $tab === 'done' ? $doneCond : "NOT $doneCond";
    $from = "FROM qab_remake r
             JOIN qa_abnormal_order o ON o.id=r.order_id AND o.deleted_at IS NULL
             LEFT JOIN order_track ot ON ot.Order_id=COALESCE(r.track_order_id, r.src_order_id)
             LEFT JOIN d_setting ds ON ds.d_id=ot.d_id_ID
             LEFT JOIN customer_list cl ON cl.customer_id=ot.Client_name_ID
             WHERE " . implode(' AND ', $where);
    $st = $db->prepare("SELECT COUNT(*) $from");
    $st->execute($args);
    $total = (int)$st->fetchColumn();
    // 未開完 BOM 的置頂（追蹤中分頁），其餘依通知設計時間新到舊
    $sql = "SELECT r.id, r.order_id, r.bom_no, r.scrap_qty, r.remake_qty, r.note, r.design_notified_at, r.drawn_at, r.new_bom, r.src_order_id,
                   o.abnormal_order_no, ot.Order_oo, ot.d_id AS part_text, ot.d_id_ID, ds.D_Setting_Id,
                   ot.Client_name_ID, COALESCE(NULLIF(cl.customer,''), ot.Client_name) AS cust_name,
                   COALESCE((SELECT du.user_cname FROM `user` du WHERE du.id = ot.ate),
                            (SELECT du2.user_cname FROM bom_order_process_map bm JOIN order_track t2 ON t2.Order_id = bm.order_id JOIN `user` du2 ON du2.id = t2.ate
                              WHERE bm.bom = r.bom_no AND t2.ate IS NOT NULL ORDER BY bm.id LIMIT 1)) AS design_name   -- 補做訂單沒指派設計時，取原製令那張訂單的設計
            $from
            ORDER BY (r.new_bom IS NULL) DESC, r.design_notified_at DESC, r.id DESC
            LIMIT " . $per . " OFFSET " . (($page - 1) * $per);
    $st = $db->prepare($sql);
    $st->execute($args);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $s = qrt_status_of($r);
        $rows[] = [
            'id' => (int)$r['id'], 'abn_id' => (int)$r['order_id'], 'abn_no' => (string)$r['abnormal_order_no'],
            'cust_id' => (string)$r['Client_name_ID'], 'cust_name' => (string)$r['cust_name'],
            'status_kind' => $s['kind'], 'status' => $s['text'],
            'part' => trim((string)($r['D_Setting_Id'] ?: $r['part_text'])), 'part_pk' => (int)$r['d_id_ID'],
            'scrap_qty' => (int)$r['scrap_qty'], 'remake_qty' => (int)$r['remake_qty'], 'note' => (string)$r['note'],
            'orig_bom' => (string)$r['bom_no'], 'pinned' => empty($r['new_bom']),
            'notified' => (string)$r['design_notified_at'],
        ];
    }
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'per' => $per];
}

/* ───────────── 逾期未開 BOM 提醒（站內＋Web Push＋Telegram） ───────────── */

/** @return int 發出的提醒筆數（每筆補件只提醒一次） */
function qrt_remind_due(PDO $db): int
{
    qrt_schema($db);
    $set = qrt_settings($db);
    if (!$set['notify_uids']) return 0;
    qrt_sync_bom($db);
    require_once __DIR__ . '/kpi_as_lib.php';
    $today = (string)$db->query("SELECT CURDATE()")->fetchColumn();
    $rows = $db->query("SELECT r.id, r.order_id, r.scrap_qty, r.remake_qty, r.design_notified_at, r.drawn_at, o.abnormal_order_no,
                               ot.Order_oo, ot.d_id AS part_text, COALESCE(NULLIF(cl.customer,''), ot.Client_name) AS cust
                        FROM qab_remake r JOIN qa_abnormal_order o ON o.id=r.order_id AND o.deleted_at IS NULL
                        LEFT JOIN order_track ot ON ot.Order_id=COALESCE(r.track_order_id, r.src_order_id)
                        LEFT JOIN customer_list cl ON cl.customer_id=ot.Client_name_ID
                        WHERE r.track IN (1,2) AND r.status='remake' AND r.new_bom IS NULL AND r.remind_at IS NULL
                          AND r.design_notified_at IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
    $sent = 0;
    foreach ($rows as $r) {
        $due = kpi_as_add_workdays($db, substr((string)$r['design_notified_at'], 0, 10), (int)$set['days']);
        if ($today < $due) continue;   // 滿 N 個工作天的當天就提示
        // 搶佔：同一筆只提醒一次（多個程序同時跑也不會重複發）
        $claim = $db->prepare("UPDATE qab_remake SET remind_at=NOW() WHERE id=? AND remind_at IS NULL");
        $claim->execute([$r['id']]);
        if ($claim->rowCount() < 1) continue;
        $st = qrt_status_of($r);
        $title = '報廢重製逾期未開BOM：' . $r['abnormal_order_no'];
        $body = '異常單 ' . $r['abnormal_order_no'] . '（客戶 ' . $r['cust'] . '、料號 ' . $r['part_text'] . '）報廢 ' . (int)$r['scrap_qty'] . ' PCS，重補 '
              . (int)$r['remake_qty'] . ' PCS。自 ' . str_replace('-', '.', substr((string)$r['design_notified_at'], 0, 10)) . ' 通知設計起已超過 '
              . (int)$set['days'] . ' 個工作天（' . $st['text'] . '），仍未開立重補 BOM，請生管儘速處理。';
        qrt_send($db, $set['notify_uids'], $title, $body, (int)$r['id']);
        $sent++;
    }
    return $sent;
}

function qrt_send(PDO $db, array $uids, string $title, string $body, int $refId): void
{
    if (defined('QRT_SILENT')) return;   // 測試用：不發任何通知
    $eid = 0;
    try {
        $db->prepare("INSERT INTO live_event (eventdate, enddate, title, content, status, created_by, source, show_status_to_others, ref_type, ref_id)
                      VALUES (CURDATE(), NULL, ?, ?, 0, 0, '報廢重製追蹤', 1, 'QAB_REMAKE_TRACK', ?)")->execute([$title, $body, $refId]);
        $eid = (int)$db->lastInsertId();
        $ins = $db->prepare("INSERT INTO live_event_target (live_event_id, target_type, target_id, mode) VALUES (?, 'user', ?, 'read')");
        foreach ($uids as $u) $ins->execute([$eid, (int)$u]);
    } catch (Throwable $e) { error_log('[qrt] live_event failed: ' . $e->getMessage()); }
    try {
        require_once __DIR__ . '/../push/push_send.php';
        $to = $eid && function_exists('eg_push_event_recipients') ? eg_push_event_recipients($db, $eid) : $uids;
        eg_push_send_to_users($db, $to, ['title' => $title, 'body' => mb_substr($body, 0, 480),
            'url' => '/EGsystem/views/QA/remake_track.php', 'tag' => 'qrt-' . $refId]);
    } catch (Throwable $e) { error_log('[qrt] push failed: ' . $e->getMessage()); }
    try {
        require_once __DIR__ . '/../../telegram/send_message.php';
        if (function_exists('tg_is_configured') && tg_is_configured()) {
            $in = implode(',', array_map('intval', $uids));
            foreach ($db->query("SELECT chat_id FROM telegram_users WHERE is_active=1 AND user_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN) as $chat)
                tg_send_text($chat, $title . "\n" . $body, $db);
        }
    } catch (Throwable $e) { error_log('[qrt] telegram failed: ' . $e->getMessage()); }
}

/** 順路觸發：每 30 分鐘最多檢查一次（只有一支小查詢，直接在本程序內跑，不另開背景程序） */
function eg_qrt_tick(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $f = __DIR__ . '/qab_remake_track_last_check.txt';
        $last = @filemtime($f);
        if ($last && (time() - $last) < 1800) return;
        @touch($f);
        require_once __DIR__ . '/DBConnection.php';
        $c = new DBConnection();
        qrt_remind_due($c->getPDO());
    } catch (Throwable $e) { error_log('[qrt] tick failed: ' . $e->getMessage()); }
}

}
