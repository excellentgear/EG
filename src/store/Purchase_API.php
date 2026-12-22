<?php
/**
 * 申請採購 API
 * 權限：purchase_lib.php purchase_perms()（roles module='purchase'），fail-closed
 * 流程：申請 → 採購詢價填實際金額 → 依總額判定簽核層級 → 核准 → 下單 → 到貨(入庫/直接交付/不列管) → 記帳 → 結案
 * 所有金額、統計、匯出一律後端對「全部符合條件的資料」算完才回傳（UI 規範：不可只算前端那一頁）
 * 寫入一律 transaction；附件只存檔名、路徑現場組（鐵律5）
 */
$document_root = $_SERVER['DOCUMENT_ROOT'];
session_start();
require_once __DIR__ . '/../common/api_guard.php';   // 在職狀態守門（離職/留停者一律 403）
header('Content-Type: application/json; charset=utf-8');
include_once $document_root . '/EGsystem/src/common/_config.php';
include_once $document_root . '/EGsystem/src/common/DBConnection.php';
include_once $document_root . '/EGsystem/src/common/purchase_lib.php';
include_once $document_root . '/EGsystem/src/common/asdoc_lib.php';   // 列印綁定 AS 文件編號（ai-rules/16）

function jout($a) { echo json_encode(array_merge(['ok' => true], $a), JSON_UNESCAPED_UNICODE); exit; }
function jerr($msg, $code = 400) { http_response_code($code); echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE); exit; }

try {
    $db = (new DBConnection())->getPDO();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    purchase_ensure_schema($db);
} catch (Throwable $e) { jerr('DB連線失敗：' . $e->getMessage(), 500); }

$u = purchase_current_user($db);
if (!$u) jerr('未登入', 401);
$uid   = (int)$u['id'];
$uname = (string)$u['user_cname'];
$perms = purchase_perms($db, $u);
if (!$perms['canEnter']) jerr('無申請採購權限，請洽管理者指派角色', 403);

$action = $_GET['action'] ?? $_POST['action'] ?? '';

/* ── 小工具 ───────────────────────────────────────── */
function pv($k, $d = '') { return isset($_POST[$k]) ? trim((string)$_POST[$k]) : $d; }
function pnum($k, $d = null) { $v = pv($k, ''); return $v === '' ? $d : (float)$v; }
function pint($k, $d = 0) { $v = pv($k, ''); return $v === '' ? $d : (int)$v; }
function pdate($k) { $v = pv($k, ''); return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null; }
function pjson($k) { $a = json_decode($_POST[$k] ?? '[]', true); return is_array($a) ? $a : []; }

/** 沖回一筆到貨（庫存反向沖回、已到量扣回；到貨時才新增的細項一併拿掉）。失敗丟 Exception，呼叫端負責交易 */
function purchase_receipt_reverse(PDO $db, array $rc, array $req, int $uid): void {
    $qty = (float)$rc['qty'];
    if ($rc['stock_item_id']) {
        $sid = (int)$rc['stock_item_id'];
        $locId = $rc['location_id'] !== null ? (int)$rc['location_id'] : null;
        if ($rc['txn_out_id']) {   // 直接交付：先把出庫補回，再沖入庫（淨庫存不變）
            purchase_write_txn($db, $sid, 'in', $qty, $locId, ['txn_date' => date('Y-m-d'), 'remark' => '撤銷到貨（沖回直接交付）' . $req['req_no']], $uid);
        }
        if ($rc['txn_in_id']) {
            $q = $db->prepare("SELECT qty FROM stock_items WHERE stock_item_id=? FOR UPDATE");
            $q->execute([$sid]);
            if ((float)$q->fetchColumn() + 0.0001 < $qty) throw new Exception('這批貨已被領用或移出，庫存不足以沖回（現有庫存少於 ' . rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.') . '），請先處理庫存');
            purchase_write_txn($db, $sid, 'out', $qty, $locId, ['txn_date' => date('Y-m-d'), 'remark' => '撤銷到貨 ' . $req['req_no']], $uid);
        }
    }
    $it = $db->prepare("SELECT added_at_receive FROM purchase_request_item WHERE pr_item_id=?");
    $it->execute([(int)$rc['pr_item_id']]);
    $added = (int)$it->fetchColumn();
    $db->prepare("DELETE FROM purchase_receipt WHERE rcpt_id=?")->execute([(int)$rc['rcpt_id']]);
    if ($added) {
        $db->prepare("DELETE FROM purchase_request_item WHERE pr_item_id=? AND req_id=?")->execute([(int)$rc['pr_item_id'], (int)$rc['req_id']]);
    } else {
        $db->prepare("UPDATE purchase_request_item SET qty_received=GREATEST(0, qty_received-?) WHERE pr_item_id=?")->execute([$qty, (int)$rc['pr_item_id']]);
    }
}

function purchase_load_req(PDO $db, int $reqId): array {
    $st = $db->prepare("SELECT * FROM purchase_request WHERE req_id=? AND is_active=1");
    $st->execute([$reqId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) throw new Exception('找不到採購單');
    return $r;
}

/** 依明細到貨狀況重算單據狀態 */
function purchase_refresh_status(PDO $db, int $reqId, int $userId): string {
    // 到貨完成與否比對「採購實際數量」（採購沒改就是申請數量）
    $st = $db->prepare("SELECT COUNT(*) total,
                        SUM(CASE WHEN qty_received >= COALESCE(buy_qty, qty_requested) THEN 1 ELSE 0 END) done,
                        COALESCE(SUM(qty_received),0) recv
                        FROM purchase_request_item WHERE req_id=?");
    $st->execute([$reqId]);
    $s = $st->fetch(PDO::FETCH_ASSOC);
    $status = ((int)$s['total'] > 0 && (int)$s['done'] >= (int)$s['total']) ? 'received'
            : ((float)$s['recv'] > 0 ? 'partial' : 'ordered');
    $db->prepare("UPDATE purchase_request SET status=?, Modified_By=? WHERE req_id=?")->execute([$status, $userId, $reqId]);
    return $status;
}

try {
switch ($action) {

/* ============================================================
 * 共用基礎資料
 * ============================================================ */
case 'meta': {
    purchase_purge_expired_temp($db);   // 懶惰清除過期暫存附件
    [$l1, $l2] = purchase_thresholds($db);
    $cats  = $db->query("SELECT category_id, category_name, category_code, color FROM stock_item_categories
                         WHERE is_active=1 ORDER BY sort_order, category_id")->fetchAll(PDO::FETCH_ASSOC);
    $units = $db->query("SELECT unit_id, unit_name, unit_symbol FROM stock_units WHERE is_active=1
                         ORDER BY unit_id")->fetchAll(PDO::FETCH_ASSOC);
    $locs  = $db->query("SELECT location_id, location_code FROM stock_locations ORDER BY location_code")->fetchAll(PDO::FETCH_ASSOC);
    $tags  = $db->query("SELECT tag_id, tag_name, color FROM purchase_tag WHERE is_active=1
                         ORDER BY sort_order, tag_id")->fetchAll(PDO::FETCH_ASSOC);
    $resp = [
        'departments' => array_values(array_map(fn($d) => ['id' => $d['id'], 'name' => $d['name']], eg_unit_dept_map($db))),
        'perms' => $perms, 'pure_applicant' => purchase_is_pure_applicant($perms),
        'sign_tab' => purchase_sign_tab_visible($db, $uid, $perms), 'role_label' => purchase_role_names($db, $uid, $perms),
        'features' => PURCHASE_FEATURES,
        'me' => ['id' => $uid, 'name' => $uname, 'dept_id' => $u['dept_id'], 'dept_name' => $u['dept_name']],
        'today' => (string)$db->query("SELECT CURDATE()")->fetchColumn(),   // 用資料庫時間：PHP 是 UTC，凌晨會差一天
        'categories' => $cats, 'units' => $units, 'locations' => $locs, 'tags' => $tags,
        'groups' => $db->query("SELECT group_id, parent_id, group_name FROM purchase_group WHERE is_active=1
                                ORDER BY sort_order, group_name")->fetchAll(PDO::FETCH_ASSOC),
        // 到貨入庫可選的儲位：管理員有限定就只給那些（空＝全部）
        'recv_locations' => (function () use ($db, $locs) {
            $ids = purchase_recv_loc_ids($db);
            return $ids ? array_values(array_filter($locs, fn($l) => in_array((int)$l['location_id'], $ids, true))) : $locs;
        })(),
        'thresholds' => ['l1' => $l1, 'l2' => $l2],
        'top_mode' => purchase_setting($db, 'purchase_top_mode', 'threshold'),
        'pay_methods' => purchase_pay_methods($db), 'invoice_methods' => purchase_invoice_methods($db),
        'sup_mode' => purchase_setting($db, 'purchase_sup_mode', 'any'),
        'sup_level_max' => (int)purchase_setting($db, 'purchase_sup_level_max', '3'),
        'tax_types' => PURCHASE_TAX_TYPES, 'receive_modes' => PURCHASE_RECEIVE_MODES,
        'statuses' => PURCHASE_STATUS, 'purpose_types' => purchase_purpose_active_names($db),
        'purpose_names' => purchase_purpose_all_names($db),
        'purpose_binds' => array_map(fn($r) => $r['bind_kind'], purchase_purpose_rows($db)),
        'purpose_notes' => array_map(fn($r) => (int)$r['note_mode'], purchase_purpose_rows($db)),
        'print_header' => purchase_setting($db, 'purchase_print_header', '超正齒輪科技有限公司　採購申請單'),
        'print_footer' => purchase_setting($db, 'purchase_print_footer', ''),
    ];
    if ($perms['canAdmin']) {
        [$nas] = purchase_attach_dirs($db);
        $resp['attach_nas_dir'] = $nas;
        // 設定頁要看得到「現在到底寫到哪、寫不寫得進去」，不然填錯了要到上傳失敗才發現
        $resp['attach_nas_raw']      = purchase_setting($db, 'purchase_attach_nas_dir', '');
        $resp['attach_nas_writable'] = is_dir($nas) ? (bool)is_writable($nas) : false;
        $resp['attach_nas_exists']   = is_dir($nas);
        $resp['auto_approve_types']  = purchase_auto_approve_types($db);
        $resp['recv_loc_ids']        = purchase_recv_loc_ids($db);
        $resp['as_docs']   = eg_asdoc_list($db);
        $resp['as_doc_id'] = eg_asdoc_id($db, 'purchase_req');
        $resp['as_doc']    = eg_asdoc_get($db, 'purchase_req');
    }
    jout($resp);
}

case 'save_settings': {
    if (!$perms['canAdmin']) jerr('無採購管理員權限', 403);
    $l1 = max(0, (float)pv('l1', '5000'));
    $l2 = max($l1, (float)pv('l2', '30000'));
    purchase_set_setting($db, 'purchase_appr_l1', (string)$l1);
    purchase_set_setting($db, 'purchase_appr_l2', (string)$l2);
    // 詢價單下拉選項（一行一個）：沒送＝不動；送空字串＝回預設
    foreach (['pay_methods' => 'purchase_pay_methods', 'invoice_methods' => 'purchase_invoice_methods'] as $pk => $sk) {
        if (!isset($_POST[$pk])) continue;
        $lines = [];
        foreach (preg_split('/\R/u', (string)$_POST[$pk]) as $l) {
            $l = trim($l);
            if ($l === '') continue;
            if (mb_strlen($l) > 20) jerr('選項「' . mb_substr($l, 0, 8) . '…」太長（最多 20 字）');
            if (!in_array($l, $lines, true)) $lines[] = $l;
        }
        if (count($lines) > 20) jerr('選項最多 20 個');
        purchase_set_setting($db, $sk, implode("\n", $lines));
    }
    // 最高主管簽核方式：沒送＝不動
    if (isset($_POST['top_mode'])) {
        $tm = pv('top_mode');
        if (!in_array($tm, ['threshold', 'all', 'notify'], true)) jerr('最高主管簽核方式不正確');
        purchase_set_setting($db, 'purchase_top_mode', $tm);
    }
    // 主管簽核範圍：沒送＝不動
    if (isset($_POST['sup_mode'])) {
        $sm = pv('sup_mode');
        if (!in_array($sm, ['any', 'level', 'direct'], true)) jerr('主管簽核範圍不正確');
        purchase_set_setting($db, 'purchase_sup_mode', $sm);
    }
    if (isset($_POST['sup_level_max'])) {
        $sl = (int)pv('sup_level_max');
        if ($sl < 1 || $sl > 10) jerr('職級上限請填 1～10');
        purchase_set_setting($db, 'purchase_sup_level_max', (string)$sl);
    }
    $nasIn = pv('nas_dir');
    if ($nasIn !== '') {
        // 擋掉把網址填進實體路徑欄的情況——存進去要等到有人上傳附件才會發現壞了
        if (preg_match('#^https?://#i', $nasIn)) jerr('「實體存放路徑」要填磁碟或網路資料夾路徑（例 \\excellentnas\AS9100維護\ERP AS9100文件(勿刪)\採購 或 \\\\server\\share\\採購），不是網址');
        purchase_set_setting($db, 'purchase_attach_nas_dir', $nasIn);
    }
    if (isset($_POST['as_doc_id'])) eg_asdoc_save($db, 'purchase_req', (int)$_POST['as_doc_id'], $uname);
    // 自動簽核的用途類別：沒送這個欄位＝不動；送空陣列＝全部取消。代碼一律對照 PURCHASE_PURPOSE_TYPES 過濾
    if (isset($_POST['auto_approve_types'])) {
        $arr = json_decode((string)$_POST['auto_approve_types'], true);
        if (!is_array($arr)) jerr('自動簽核類別格式不正確');
        $ok = [];
        foreach ($arr as $t) { $t = strtoupper(trim((string)$t)); if (isset(purchase_purpose_rows($db)[$t])) $ok[$t] = true; }
        purchase_set_setting($db, 'purchase_auto_approve_types', implode(',', array_keys($ok)));
    }
    // 到貨入庫可選儲位：沒送＝不動；送空陣列＝不限。id 一律對照儲位主檔過濾
    if (isset($_POST['recv_loc_ids'])) {
        $arr = json_decode((string)$_POST['recv_loc_ids'], true);
        if (!is_array($arr)) jerr('入庫儲位格式不正確');
        $ids = array_values(array_unique(array_filter(array_map('intval', $arr))));
        if ($ids) {
            $in = implode(',', $ids);
            $ids = array_map('intval', $db->query("SELECT location_id FROM stock_locations WHERE location_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN));
        }
        purchase_set_setting($db, 'purchase_recv_loc_ids', implode(',', $ids));
    }
    if (isset($_POST['print_header'])) purchase_set_setting($db, 'purchase_print_header', pv('print_header'));
    if (isset($_POST['print_footer'])) purchase_set_setting($db, 'purchase_print_footer', pv('print_footer'));
    jout([]);
}

case 'search_vendor': {
    $kw = trim($_GET['kw'] ?? '');
    $st = $db->prepare("SELECT maker_id_no, maker_id, settlement_mode, payment_method, net_days
                        FROM maker_list WHERE status <> 'X' AND (maker_id LIKE ? OR maker_id_no LIKE ?)
                        ORDER BY maker_id LIMIT 30");
    $lk = '%' . $kw . '%';
    $st->execute([$lk, $lk]);
    jout(['vendors' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

/** 交付對象挑選：全部在職者（兼任者一個職務一列），前端先選部門再選人，或輸入部分文字模糊篩選 */
case 'recv_people': {
    require_once __DIR__ . '/../common/people_lib.php';
    $rows = eg_people_list($db, ['all_posts' => true]);
    jout(['people' => array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['user_cname'], 'dept_id' => $r['dept_id'],
        'dept_name' => $r['dept_name'], 'pos' => $r['position_name']], $rows)]);
}

case 'search_user': {
    $kw = trim($_GET['kw'] ?? '');
    $st = $db->prepare("SELECT u.id, u.user_cname, COALESCE(d.name,'') dept_name
                        FROM user u
                        LEFT JOIN user_department_position_map m ON m.user_id=u.id AND m.is_main=1
                        LEFT JOIN department d ON d.id=m.department_id
                        WHERE u.state=1 AND u.user_cname LIKE ? ORDER BY u.user_cname LIMIT 30");
    $st->execute(['%' . $kw . '%']);
    jout(['users' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

/* ============================================================
 * 採購品主檔：品牌清單（使用者 2026-07-30 指示）
 *   品牌 ≠ 購買廠商——品牌是「誰做的」，廠商是「跟誰買的」。
 *   **清單由採購維護**，其他模組（例如量測儀器校驗的量具料號對應）只能選、不能建。
 * ============================================================ */
case 'brand_list': {
    jout(['brands' => purchase_brand_list($db, ((int)($_GET['all'] ?? 0) === 1) ? false : true)]);
}
case 'brand_save': {
    if (!$perms['canBuy']) jerr('無維護採購品主檔的權限', 403);
    purchase_ensure_brand_vendor_schema($db);
    $bid  = pint('brand_id');
    $name = pv('brand_name');
    if ($name === '') jerr('請輸入品牌名稱');
    if (mb_strlen($name) > 60) jerr('品牌名稱最長 60 個字');
    $chk = $db->prepare("SELECT brand_id FROM purchase_brand WHERE brand_name=? AND brand_id<>? LIMIT 1");
    $chk->execute([$name, $bid]);
    if ($chk->fetchColumn()) jerr('品牌已存在：' . $name);
    $db->beginTransaction();
    if ($bid > 0) {
        $db->prepare("UPDATE purchase_brand SET brand_name=?, note=?, is_active=?, sort_order=? WHERE brand_id=?")
           ->execute([$name, pv('note') ?: null, pint('is_active', 1), pint('sort_order'), $bid]);
    } else {
        $so = (int)$db->query("SELECT COALESCE(MAX(sort_order),0)+1 FROM purchase_brand")->fetchColumn();
        $db->prepare("INSERT INTO purchase_brand (brand_name, note, sort_order, Created_By) VALUES (?,?,?,?)")
           ->execute([$name, pv('note') ?: null, $so, $uid]);
        $bid = (int)$db->lastInsertId();
    }
    $db->commit();
    jout(['brand_id' => $bid, 'brands' => purchase_brand_list($db, false)]);
}
case 'brand_delete': {
    if (!$perms['canBuy']) jerr('無維護採購品主檔的權限', 403);
    $bid = pint('brand_id');
    $st = $db->prepare("SELECT brand_name FROM purchase_brand WHERE brand_id=?");
    $st->execute([$bid]);
    $name = $st->fetchColumn();
    if ($name === false) jerr('找不到品牌');
    // 已被規格用到就只停用，不真的刪掉（規格存的是名稱字串，刪了會查不到這個品牌是什麼）
    $st = $db->prepare("SELECT COUNT(*) FROM purchase_spec WHERE brand=?");
    $st->execute([$name]);
    $used = (int)$st->fetchColumn();
    if ($used > 0) {
        $db->prepare("UPDATE purchase_brand SET is_active=0 WHERE brand_id=?")->execute([$bid]);
        jout(['disabled' => 1, 'used' => $used, 'brands' => purchase_brand_list($db, false)]);
    }
    $db->prepare("DELETE FROM purchase_brand WHERE brand_id=?")->execute([$bid]);
    jout(['deleted' => 1, 'brands' => purchase_brand_list($db, false)]);
}

/* ============================================================
 * 用途設定（採購品主檔工具列）：用途類別的名稱／是否啟用／要綁哪種資料／說明欄
 *   ‧ 已被單據或採購品使用的用途不可刪除（只能停用），也不可改「綁定資料」——
 *     舊單上存的是訂單／車輛等 ID，改了綁定種類舊單就對不起來
 * ============================================================ */
case 'purpose_list': {
    if (!$perms['canAdmin']) jerr('無採購管理員權限', 403);
    jout(['rows' => purchase_purpose_list_for_ui($db), 'bind_kinds' => PURCHASE_BIND_KINDS]);
}
case 'purpose_save': {
    if (!$perms['canAdmin']) jerr('無採購管理員權限', 403);
    $code = strtoupper(pv('code'));
    $name = pv('name');
    $bind = pv('bind_kind', 'none');
    $note = pint('note_mode');
    $act  = pint('is_active', 1) ? 1 : 0;
    if ($name === '') jerr('請輸入用途名稱');
    if (mb_strlen($name) > 20) jerr('用途名稱最長 20 個字（按鈕上要放得下）');
    if (!isset(PURCHASE_BIND_KINDS[$bind])) jerr('綁定資料的種類不正確');
    if ($note < 0 || $note > 2) jerr('說明欄設定不正確');
    $rows = purchase_purpose_rows($db, true);
    foreach ($rows as $c => $r) if ($r['name'] === $name && $c !== $code) jerr('已有同名的用途：' . $name);
    if ($code !== '') {
        if (!isset($rows[$code])) jerr('找不到這個用途，請重新整理');
        $use = purchase_purpose_usage($db)[$code] ?? 0;
        if ($use > 0 && $rows[$code]['bind_kind'] !== $bind) {
            jerr('這個用途已有 ' . $use . ' 筆單據／採購品使用，不能改「綁定資料」（舊資料綁的是原本種類的 ID）。要換綁定方式請新增另一個用途，這個先停用');
        }
        if (!$act) {
            $others = 0; foreach ($rows as $c => $r) if ($c !== $code && (int)$r['is_active'] === 1) $others++;
            if ($others === 0) jerr('至少要保留一個啟用中的用途');
        }
        $db->prepare("UPDATE purchase_purpose_type SET name=?, bind_kind=?, note_mode=?, is_active=? WHERE code=?")
           ->execute([$name, $bind, $note, $act, $code]);
    } else {
        // 代碼自動配發（U01、U02…）：單據上存的是代碼，建立後不改，所以名稱日後可以隨意改
        $n = 1;
        do { $code = sprintf('U%02d', $n++); } while (isset($rows[$code]));
        $so = (int)$db->query("SELECT COALESCE(MAX(sort_order),0)+1 FROM purchase_purpose_type")->fetchColumn();
        $db->prepare("INSERT INTO purchase_purpose_type (code, name, bind_kind, note_mode, sort_order, is_active) VALUES (?,?,?,?,?,1)")
           ->execute([$code, $name, $bind, $note, $so]);
    }
    jout(['code' => $code, 'rows' => purchase_purpose_list_for_ui($db)]);
}
case 'purpose_sort': {
    if (!$perms['canAdmin']) jerr('無採購管理員權限', 403);
    $codes = array_map('strtoupper', array_map('strval', pjson('codes')));
    $rows = purchase_purpose_rows($db, true);
    $up = $db->prepare("UPDATE purchase_purpose_type SET sort_order=? WHERE code=?");
    $i = 0;
    $db->beginTransaction();
    foreach ($codes as $c) { if (isset($rows[$c])) $up->execute([++$i, $c]); }
    $db->commit();
    jout(['rows' => purchase_purpose_list_for_ui($db)]);
}
case 'purpose_delete': {
    if (!$perms['canAdmin']) jerr('無採購管理員權限', 403);
    $code = strtoupper(pv('code'));
    $rows = purchase_purpose_rows($db, true);
    if (!isset($rows[$code])) jerr('找不到這個用途');
    $use = purchase_purpose_usage($db)[$code] ?? 0;
    if ($use > 0) jerr('「' . $rows[$code]['name'] . '」已有 ' . $use . ' 筆單據／採購品使用，不可刪除（可改成停用，舊單照常顯示）');
    $others = 0; foreach ($rows as $c => $r) if ($c !== $code && (int)$r['is_active'] === 1) $others++;
    if ($others === 0) jerr('至少要保留一個啟用中的用途');
    $db->beginTransaction();
    $db->prepare("DELETE FROM purchase_purpose_type WHERE code=?")->execute([$code]);
    // 自動簽核名單裡若有它一併拿掉
    $keep = array_values(array_diff(purchase_auto_approve_types($db), [$code]));
    purchase_set_setting($db, 'purchase_auto_approve_types', implode(',', $keep));
    $db->commit();
    jout(['rows' => purchase_purpose_list_for_ui($db)]);
}

/* ---------- 規格的供應商清單（同規格可跟多家買） ---------- */
case 'spec_vendor_list': {
    jout(['vendors' => purchase_spec_vendors($db, (int)($_GET['spec_id'] ?? 0))]);
}
case 'spec_vendor_save': {
    if (!$perms['canBuy']) jerr('無維護採購品主檔的權限', 403);
    $specId = pint('spec_id');
    if ($specId <= 0) jerr('缺少規格');
    $chk = $db->prepare("SELECT COUNT(*) FROM purchase_spec WHERE spec_id=?");
    $chk->execute([$specId]);
    if (!(int)$chk->fetchColumn()) jerr('找不到規格');
    $vendors = pjson('vendors');
    if (!is_array($vendors)) jerr('資料格式錯誤');
    purchase_ensure_brand_vendor_schema($db);   // DDL 會隱含 commit → 一定要在交易外先做完
    $db->beginTransaction();
    $n = purchase_save_spec_vendors($db, $specId, $vendors, $uid);
    $db->commit();
    jout(['saved' => $n, 'vendors' => purchase_spec_vendors($db, $specId)]);
}

/* ============================================================
 * 採購品主檔：標籤 / 規格屬性
 * ============================================================ */
/** 大類／小類（可不設定）：採購作業以上可新增；parent_id=0 為大類 */
case 'group_save': {
    if (!$perms['canBuy']) jerr('無維護採購品主檔的權限', 403);
    $name = mb_substr(pv('group_name'), 0, 40);
    $parent = pint('parent_id');
    if ($name === '') jerr('請輸入名稱');
    if ($parent > 0) {
        $pq = $db->prepare("SELECT parent_id FROM purchase_group WHERE group_id=? AND is_active=1");
        $pq->execute([$parent]);
        $pp0 = $pq->fetchColumn();
        if ($pp0 === false) jerr('大類不存在');
        if ((int)$pp0 > 0) jerr('只有兩層：小類底下不能再建小類');
    }
    $ex = $db->prepare("SELECT group_id, is_active FROM purchase_group WHERE parent_id=? AND group_name=?");
    $ex->execute([$parent, $name]);
    if ($r0 = $ex->fetch(PDO::FETCH_ASSOC)) {
        if (!(int)$r0['is_active']) $db->prepare("UPDATE purchase_group SET is_active=1 WHERE group_id=?")->execute([$r0['group_id']]);
        jout(['group_id' => (int)$r0['group_id'], 'existed' => true]);
    }
    $db->prepare("INSERT INTO purchase_group (parent_id, group_name) VALUES (?,?)")->execute([$parent, $name]);
    jout(['group_id' => (int)$db->lastInsertId()]);
}
case 'group_delete': {
    if (!$perms['canAdmin']) jerr('無採購管理員權限', 403);
    $gid = pint('group_id');
    $c = $db->prepare("SELECT COUNT(*) FROM purchase_item WHERE is_active=1 AND (group_id=? OR group_id IN (SELECT group_id FROM purchase_group WHERE parent_id=?))");
    $c->execute([$gid, $gid]);
    if ((int)$c->fetchColumn() > 0) jerr('還有品項歸在這個分類（含小類），請先把品項改到別的分類');
    $db->prepare("UPDATE purchase_group SET is_active=0 WHERE group_id=? OR parent_id=?")->execute([$gid, $gid]);
    jout([]);
}
/** 品項編輯時直接輸入 #標籤名稱 就建立（已存在則直接回傳既有的）；不必先去標籤管理 */
case 'tag_quick': {
    if (!$perms['canBuy']) jerr('無維護採購品主檔的權限', 403);
    $name = mb_substr(ltrim(pv('tag_name'), "# "), 0, 40);
    if (mb_substr($name, 0, 1) === '＃') $name = mb_substr($name, 1);
    if ($name === '') jerr('請輸入標籤名稱');
    $ex = $db->prepare("SELECT tag_id, tag_name, color, is_active FROM purchase_tag WHERE tag_name=?");
    $ex->execute([$name]);
    if ($t = $ex->fetch(PDO::FETCH_ASSOC)) {
        if (!(int)$t['is_active']) $db->prepare("UPDATE purchase_tag SET is_active=1 WHERE tag_id=?")->execute([$t['tag_id']]);
        jout(['tag' => ['tag_id' => (int)$t['tag_id'], 'tag_name' => $t['tag_name'], 'color' => $t['color']]]);
    }
    $db->prepare("INSERT INTO purchase_tag (tag_name, color) VALUES (?, '#F7E0BD')")->execute([$name]);
    jout(['tag' => ['tag_id' => (int)$db->lastInsertId(), 'tag_name' => $name, 'color' => '#F7E0BD']]);
}

case 'tag_save': {
    if (!$perms['canAdmin']) jerr('無採購管理員權限', 403);
    $tagId = pint('tag_id');
    $name  = pv('tag_name');
    if ($name === '') jerr('請輸入標籤名稱');
    $color = pv('color', '#F7E0BD');
    if ($tagId > 0) {
        $db->prepare("UPDATE purchase_tag SET tag_name=?, color=?, sort_order=?, is_active=? WHERE tag_id=?")
           ->execute([$name, $color, pint('sort_order'), pint('is_active', 1), $tagId]);
    } else {
        $db->prepare("INSERT INTO purchase_tag (tag_name, color, sort_order) VALUES (?,?,?)")
           ->execute([$name, $color, pint('sort_order')]);
        $tagId = (int)$db->lastInsertId();
    }
    jout(['tag_id' => $tagId]);
}

case 'tag_delete': {
    if (!$perms['canAdmin']) jerr('無採購管理員權限', 403);
    $tagId = pint('tag_id');
    $db->beginTransaction();
    $db->prepare("DELETE FROM purchase_item_tag WHERE tag_id=?")->execute([$tagId]);
    $db->prepare("DELETE FROM purchase_tag WHERE tag_id=?")->execute([$tagId]);
    $db->commit();
    jout([]);
}

case 'attr_list': {
    $catId = (int)($_GET['category_id'] ?? 0);
    $st = $db->prepare("SELECT * FROM purchase_attr WHERE category_id=? AND is_active=1 ORDER BY sort_order, attr_id");
    $st->execute([$catId]);
    jout(['attrs' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

case 'attr_save': {
    if (!$perms['canAdmin']) jerr('無採購管理員權限', 403);
    $attrId = pint('attr_id');
    $name   = pv('attr_name');
    $catId  = pint('category_id');
    if ($name === '' || $catId <= 0) jerr('請選擇類別並輸入屬性名稱');
    $type = in_array(pv('attr_type', 'text'), ['text', 'number', 'select'], true) ? pv('attr_type', 'text') : 'text';
    if ($attrId > 0) {
        $db->prepare("UPDATE purchase_attr SET category_id=?, attr_name=?, attr_type=?, attr_options=?, attr_unit=?, sort_order=? WHERE attr_id=?")
           ->execute([$catId, $name, $type, pv('attr_options') ?: null, pv('attr_unit') ?: null, pint('sort_order'), $attrId]);
    } else {
        $db->prepare("INSERT INTO purchase_attr (category_id, attr_name, attr_type, attr_options, attr_unit, sort_order) VALUES (?,?,?,?,?,?)")
           ->execute([$catId, $name, $type, pv('attr_options') ?: null, pv('attr_unit') ?: null, pint('sort_order')]);
        $attrId = (int)$db->lastInsertId();
    }
    jout(['attr_id' => $attrId]);
}

case 'attr_delete': {
    if (!$perms['canAdmin']) jerr('無採購管理員權限', 403);
    $db->prepare("UPDATE purchase_attr SET is_active=0 WHERE attr_id=?")->execute([pint('attr_id')]);
    jout([]);
}

/* ============================================================
 * 採購品主檔：品項 / 規格變體
 * ============================================================ */
case 'item_list': {
    $kw    = trim($_GET['kw'] ?? '');
    $catId = (int)($_GET['category_id'] ?? 0);
    $tagId = (int)($_GET['tag_id'] ?? 0);
    $ptypeF = strtoupper(trim((string)($_GET['purpose_type'] ?? '')));
    $page  = max(1, (int)($_GET['page'] ?? 1));
    $ps    = in_array((int)($_GET['page_size'] ?? 20), [5, 10, 20, 50], true) ? (int)($_GET['page_size'] ?? 20) : 20;
    $where = ['i.is_active=1']; $bind = [];
    $grpId = (int)($_GET['group_id'] ?? 0);
    if ($kw !== '') {
        // 每個詞都要命中（可分散在不同欄位）：「#」開頭＝標籤名稱；其餘比對品名／編碼／規格／廠商料號／大小類
        foreach (preg_split('/\s+/', $kw) as $w) {
            if ($w === '') continue;
            if ($w[0] === '#' || mb_substr($w, 0, 1) === '＃') {
                $where[] = "EXISTS (SELECT 1 FROM purchase_item_tag it2 JOIN purchase_tag t2 ON t2.tag_id=it2.tag_id
                            WHERE it2.item_id=i.item_id AND t2.tag_name LIKE ?)";
                $bind[] = '%' . mb_substr($w, 1) . '%';
                continue;
            }
            $where[] = "(i.item_name LIKE ? OR i.item_code LIKE ? OR EXISTS
                         (SELECT 1 FROM purchase_spec s2 WHERE s2.item_id=i.item_id
                          AND (s2.spec_text LIKE ? OR s2.spec_code LIKE ?
                               OR EXISTS (SELECT 1 FROM purchase_spec_vendor sv2 WHERE sv2.spec_id=s2.spec_id AND sv2.vendor_part_no LIKE ?)))
                         OR EXISTS (SELECT 1 FROM purchase_group g2 WHERE g2.group_id=i.group_id AND g2.group_name LIKE ?))";
            $lk = '%' . $w . '%'; array_push($bind, $lk, $lk, $lk, $lk, $lk, $lk);
        }
    }
    if ($grpId > 0) { $where[] = '(i.group_id=? OR i.group_id IN (SELECT group_id FROM purchase_group WHERE parent_id=?))'; array_push($bind, $grpId, $grpId); }
    if ($catId > 0) { $where[] = 'i.category_id=? AND i.purpose_type IS NULL'; $bind[] = $catId; }
    if ($ptypeF !== '' && isset(purchase_purpose_rows($db)[$ptypeF])) { $where[] = 'i.purpose_type=?'; $bind[] = $ptypeF; }
    if ($tagId > 0) { $where[] = 'EXISTS (SELECT 1 FROM purchase_item_tag t WHERE t.item_id=i.item_id AND t.tag_id=?)'; $bind[] = $tagId; }
    $w = implode(' AND ', $where);

    $cst = $db->prepare("SELECT COUNT(*) FROM purchase_item i WHERE $w");
    $cst->execute($bind);
    $total = (int)$cst->fetchColumn();

    $off = ($page - 1) * $ps;
    $st = $db->prepare("SELECT i.*, COALESCE(c.category_name,'') category_name,
                        (SELECT CASE WHEN g.parent_id>0 THEN CONCAT(gp.group_name,' › ',g.group_name) ELSE g.group_name END
                           FROM purchase_group g LEFT JOIN purchase_group gp ON gp.group_id=g.parent_id
                           WHERE g.group_id=i.group_id) group_label,
                        (SELECT COUNT(*) FROM purchase_spec s WHERE s.item_id=i.item_id AND s.is_active=1) spec_cnt,
                        (SELECT COALESCE(SUM(si.qty),0) FROM stock_items si
                          JOIN purchase_spec s3 ON s3.spec_id=si.purchase_spec_id
                          WHERE s3.item_id=i.item_id AND si.is_active=1) stock_qty
                        FROM purchase_item i
                        LEFT JOIN stock_item_categories c ON c.category_id=i.category_id
                        WHERE $w ORDER BY i.category_id, i.item_name LIMIT $ps OFFSET $off");
    $st->execute($bind);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if ($rows) {
        $ids = implode(',', array_map(fn($r) => (int)$r['item_id'], $rows));
        $tg = $db->query("SELECT it.item_id, t.tag_id, t.tag_name, t.color FROM purchase_item_tag it
                          JOIN purchase_tag t ON t.tag_id=it.tag_id WHERE it.item_id IN ($ids)")->fetchAll(PDO::FETCH_ASSOC);
        $map = [];
        foreach ($tg as $t) $map[(int)$t['item_id']][] = $t;
        foreach ($rows as &$r) $r['tags'] = $map[(int)$r['item_id']] ?? [];
        unset($r);
    }
    jout(['rows' => $rows, 'total' => $total, 'pages' => (int)ceil($total / $ps), 'page' => $page]);
}

case 'item_detail': {
    $itemId = (int)($_GET['item_id'] ?? 0);
    $st = $db->prepare("SELECT i.*, COALESCE(c.category_name,'') category_name FROM purchase_item i
                        LEFT JOIN stock_item_categories c ON c.category_id=i.category_id WHERE i.item_id=?");
    $st->execute([$itemId]);
    $item = $st->fetch(PDO::FETCH_ASSOC);
    if (!$item) jerr('找不到品項');
    $st = $db->prepare("SELECT s.*, COALESCE(l.location_code,'') location_code,
                        (SELECT COALESCE(SUM(si.qty),0) FROM stock_items si
                          WHERE si.purchase_spec_id=s.spec_id AND si.is_active=1) stock_qty
                        FROM purchase_spec s LEFT JOIN stock_locations l ON l.location_id=s.location_id
                        WHERE s.item_id=? AND s.is_active=1 ORDER BY s.spec_code");
    $st->execute([$itemId]);
    $item['specs'] = $st->fetchAll(PDO::FETCH_ASSOC);
    // 每個規格帶上供應商清單（同規格可跟多家買）；品牌已在 s.* 裡（purchase_spec.brand）
    $vmap = purchase_spec_vendors_map($db, array_map(fn($s) => (int)$s['spec_id'], $item['specs']));
    foreach ($item['specs'] as &$sp) { $sp['vendors'] = $vmap[(int)$sp['spec_id']] ?? []; }
    unset($sp);
    $item['brands'] = purchase_brand_list($db);
    $st = $db->prepare("SELECT tag_id FROM purchase_item_tag WHERE item_id=?");
    $st->execute([$itemId]);
    $item['tag_ids'] = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    $st = $db->prepare("SELECT * FROM purchase_attr WHERE category_id=? AND is_active=1 ORDER BY sort_order, attr_id");
    $st->execute([(int)$item['category_id']]);
    $item['attrs'] = $st->fetchAll(PDO::FETCH_ASSOC);
    jout(['item' => $item]);
}

/** 打字即時防重複：找出相似品項 */
case 'item_check_dup': {
    $name  = trim($_GET['item_name'] ?? '');
    $catId = (int)($_GET['category_id'] ?? 0);
    if (mb_strlen($name) < 1) jout(['similar' => []]);
    $bind = ['%' . $name . '%'];
    $sql  = "SELECT i.item_id, i.item_code, i.item_name, COALESCE(c.category_name,'') category_name,
             (SELECT COUNT(*) FROM purchase_spec s WHERE s.item_id=i.item_id AND s.is_active=1) spec_cnt
             FROM purchase_item i LEFT JOIN stock_item_categories c ON c.category_id=i.category_id
             WHERE i.is_active=1 AND i.item_name LIKE ?";
    if ($catId > 0) { $sql .= " AND i.category_id=?"; $bind[] = $catId; }
    $sql .= " ORDER BY i.item_name LIMIT 8";
    $st = $db->prepare($sql);
    $st->execute($bind);
    jout(['similar' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

case 'item_save': {
    if (!$perms['canBuy']) jerr('無維護採購品主檔的權限', 403);
    $itemId = pint('item_id');
    $name   = pv('item_name');
    $catId  = pint('category_id');
    // 歸類二選一：「類別」（庫存類別）或「用途類別」（只供採購查詢，不是建立料號）
    $byPurpose = (pv('group_by') === 'purpose');
    $ptype = null;
    if ($byPurpose) {
        $ptype = strtoupper(pv('purpose_type'));
        if (!isset(purchase_purpose_rows($db)[$ptype])) jerr('請選擇用途類別');
        $catId = purchase_fallback_category($db);   // 資料表與入庫流程需要一個類別，統一掛「其他」
        if ($catId <= 0) jerr('找不到可用的庫存類別');
    }
    if ($name === '' || $catId <= 0) jerr($byPurpose ? '請輸入品項名稱' : '請選擇類別並輸入品項名稱');
    $tagIds = array_map('intval', pjson('tag_ids'));
    $groupId = pint('group_id') ?: null;   // 大類／小類，可不設定
    if ($groupId) {
        $gq = $db->prepare("SELECT 1 FROM purchase_group WHERE group_id=? AND is_active=1");
        $gq->execute([$groupId]);
        if (!$gq->fetchColumn()) jerr('所選的大類／小類不存在或已停用');
    }
    $db->beginTransaction();
    if ($itemId > 0) {
        $db->prepare("UPDATE purchase_item SET group_id=?, category_id=?, purpose_type=?, item_name=?, default_unit_id=?, default_vendor_id=?,
                      default_vendor_name=?, note=?, is_active=?, Modified_By=? WHERE item_id=?")
           ->execute([$groupId, $catId, $ptype, $name, pint('default_unit_id') ?: null, pv('default_vendor_id') ?: null,
                      pv('default_vendor_name') ?: null, pv('note') ?: null, pint('is_active', 1), $uid, $itemId]);
    } else {
        // 用途類別歸類的品項用「PU」開頭的採購用編號，與庫存類別的編號分開
        $code = purchase_next_item_code($db, $byPurpose ? 0 : $catId);
        $db->prepare("INSERT INTO purchase_item (item_code, group_id, category_id, purpose_type, item_name, default_unit_id,
                      default_vendor_id, default_vendor_name, note, Created_By) VALUES (?,?,?,?,?,?,?,?,?,?)")
           ->execute([$code, $groupId, $catId, $ptype, $name, pint('default_unit_id') ?: null, pv('default_vendor_id') ?: null,
                      pv('default_vendor_name') ?: null, pv('note') ?: null, $uid]);
        $itemId = (int)$db->lastInsertId();
    }
    $db->prepare("DELETE FROM purchase_item_tag WHERE item_id=?")->execute([$itemId]);
    if ($tagIds) {
        $ins = $db->prepare("INSERT IGNORE INTO purchase_item_tag (item_id, tag_id) VALUES (?,?)");
        foreach ($tagIds as $t) if ($t > 0) $ins->execute([$itemId, $t]);
    }
    $db->commit();
    $st = $db->prepare("SELECT item_code FROM purchase_item WHERE item_id=?");
    $st->execute([$itemId]);
    jout(['item_id' => $itemId, 'item_code' => $st->fetchColumn()]);
}

case 'item_delete': {
    if (!$perms['canAdmin']) jerr('無採購管理員權限', 403);
    $itemId = pint('item_id');
    $st = $db->prepare("SELECT COALESCE(SUM(si.qty),0) FROM stock_items si
                        JOIN purchase_spec s ON s.spec_id=si.purchase_spec_id
                        WHERE s.item_id=? AND si.is_active=1");
    $st->execute([$itemId]);
    if ((float)$st->fetchColumn() > 0) jerr('此品項尚有庫存，不可停用');
    $db->beginTransaction();
    $db->prepare("UPDATE purchase_item SET is_active=0, Modified_By=? WHERE item_id=?")->execute([$uid, $itemId]);
    $db->prepare("UPDATE purchase_spec SET is_active=0, Modified_By=? WHERE item_id=?")->execute([$uid, $itemId]);
    $db->commit();
    jout([]);
}

case 'spec_save': {
    if (!$perms['canBuy']) jerr('無維護採購品主檔的權限', 403);
    $specId = pint('spec_id');
    $itemId = pint('item_id');
    if ($itemId <= 0) jerr('缺少品項');
    $st = $db->prepare("SELECT category_id FROM purchase_item WHERE item_id=?");
    $st->execute([$itemId]);
    $catId = (int)$st->fetchColumn();
    $attrVals = pjson('attr_vals');
    $specText = pv('spec_text');
    if ($specText === '') $specText = purchase_build_spec_text($db, $catId, $attrVals);
    if ($specText === '') jerr('請至少填一項規格（或直接輸入規格說明）');
    $attrJson = $attrVals ? json_encode($attrVals, JSON_UNESCAPED_UNICODE) : null;
    // 採購料號可自訂（留白＝沿用/自動編號）；spec_code 有 UNIQUE，重複一律擋在前面說清楚是誰用掉了
    $code = pv('spec_code');
    if ($code !== '') {
        if (mb_strlen($code) > 40) jerr('採購料號最長 40 個字');
        $chk = $db->prepare("SELECT s.spec_id, s.spec_text, i.item_name FROM purchase_spec s
                             JOIN purchase_item i ON i.item_id=s.item_id WHERE s.spec_code=? LIMIT 1");
        $chk->execute([$code]);
        $dupC = $chk->fetch(PDO::FETCH_ASSOC);
        if ($dupC && (int)$dupC['spec_id'] !== $specId) {
            jerr('採購料號 ' . $code . ' 已經被「' . $dupC['item_name'] . '／' . $dupC['spec_text'] . '」用掉了，請換一個');
        }
    }
    // 品牌：與購買廠商是兩件事；清單由採購維護，但這裡允許直接打清單外的品牌
    $brand = mb_substr(pv('brand'), 0, 60);
    purchase_ensure_brand_vendor_schema($db);   // DDL 會隱含 commit → 一定要在交易外先做完
    $db->beginTransaction();
    if ($specId > 0) {
        $db->prepare("UPDATE purchase_spec SET spec_code=COALESCE(NULLIF(?,''), spec_code), spec_text=?, attr_json=?,
                      unit_id=?, location_id=?, safety_qty=?, brand=?, is_active=?, Modified_By=? WHERE spec_id=?")
           ->execute([$code, $specText, $attrJson, pint('unit_id') ?: null, pint('location_id') ?: null,
                      pnum('safety_qty'), $brand ?: null, pint('is_active', 1), $uid, $specId]);
    } else {
        // 同品項同規格擋重複（品牌不同就算不同料號，所以一起比）
        $chk = $db->prepare("SELECT spec_code FROM purchase_spec
                             WHERE item_id=? AND spec_text=? AND COALESCE(brand,'')=? AND is_active=1 LIMIT 1");
        $chk->execute([$itemId, $specText, $brand]);
        if ($dup = $chk->fetchColumn()) { $db->rollBack(); jerr('此規格已存在：' . $dup); }
        if ($code === '') $code = purchase_next_spec_code($db, $itemId);
        $db->prepare("INSERT INTO purchase_spec (item_id, spec_code, spec_text, attr_json, unit_id, location_id, safety_qty, brand, Created_By)
                      VALUES (?,?,?,?,?,?,?,?,?)")
           ->execute([$itemId, $code, $specText, $attrJson, pint('unit_id') ?: null,
                      pint('location_id') ?: null, pnum('safety_qty'), $brand ?: null, $uid]);
        $specId = (int)$db->lastInsertId();
    }
    // 供應商清單（有送才處理；沒送就不動既有資料）
    if (isset($_POST['vendors'])) {
        $vs = pjson('vendors');
        if (is_array($vs)) purchase_save_spec_vendors($db, $specId, $vs, $uid);
    }
    $db->commit();
    $st = $db->prepare("SELECT spec_code FROM purchase_spec WHERE spec_id=?");
    $st->execute([$specId]);
    jout(['spec_id' => $specId, 'spec_code' => $st->fetchColumn()]);
}

case 'spec_delete': {
    if (!$perms['canAdmin']) jerr('無採購管理員權限', 403);
    $specId = pint('spec_id');
    $st = $db->prepare("SELECT COALESCE(SUM(qty),0) FROM stock_items WHERE purchase_spec_id=? AND is_active=1");
    $st->execute([$specId]);
    if ((float)$st->fetchColumn() > 0) jerr('此規格尚有庫存，不可停用');
    $db->prepare("UPDATE purchase_spec SET is_active=0, Modified_By=? WHERE spec_id=?")->execute([$uid, $specId]);
    jout([]);
}

/** 申請單挑料號：以規格變體為單位回傳（含目前庫存、最近採購價） */
case 'spec_search': {
    $kw    = trim($_GET['kw'] ?? '');
    $catId = (int)($_GET['category_id'] ?? 0);
    $tagId = (int)($_GET['tag_id'] ?? 0);
    $where = ['s.is_active=1', 'i.is_active=1']; $bind = [];
    if ($kw !== '') {
        // 逐字拆開 AND 比對，讓「鑽頭 5」找得到 鑽頭 Ø5
        foreach (preg_split('/\s+/', $kw) as $w) {
            if ($w === '') continue;
            if ($w[0] === '#' || mb_substr($w, 0, 1) === '＃') {
                $where[] = "EXISTS (SELECT 1 FROM purchase_item_tag it2 JOIN purchase_tag t2 ON t2.tag_id=it2.tag_id
                            WHERE it2.item_id=i.item_id AND t2.tag_name LIKE ?)";
                $bind[] = '%' . mb_substr($w, 1) . '%';
                continue;
            }
            $where[] = "(i.item_name LIKE ? OR i.item_code LIKE ? OR s.spec_text LIKE ? OR s.spec_code LIKE ?
                         OR EXISTS (SELECT 1 FROM purchase_spec_vendor sv2 WHERE sv2.spec_id=s.spec_id AND sv2.vendor_part_no LIKE ?))";
            $lk = '%' . $w . '%'; array_push($bind, $lk, $lk, $lk, $lk, $lk);
        }
    }
    if ($catId > 0) { $where[] = 'i.category_id=?'; $bind[] = $catId; }
    if ($tagId > 0) { $where[] = 'EXISTS (SELECT 1 FROM purchase_item_tag t WHERE t.item_id=i.item_id AND t.tag_id=?)'; $bind[] = $tagId; }
    $st = $db->prepare("SELECT s.spec_id, s.spec_code, s.spec_text, s.unit_id, s.location_id, s.safety_qty,
                        s.last_price, s.last_vendor_id, s.last_vendor_name, s.last_buy_date,
                        i.item_id, i.item_name, i.category_id, i.default_unit_id,
                        i.default_vendor_id, i.default_vendor_name,
                        COALESCE(c.category_name,'') category_name,
                        COALESCE(un.unit_symbol, un.unit_name, '') unit_label,
                        (SELECT COALESCE(SUM(si.qty),0) FROM stock_items si
                          WHERE si.purchase_spec_id=s.spec_id AND si.is_active=1) stock_qty
                        FROM purchase_spec s
                        JOIN purchase_item i ON i.item_id=s.item_id
                        LEFT JOIN stock_item_categories c ON c.category_id=i.category_id
                        LEFT JOIN stock_units un ON un.unit_id=COALESCE(s.unit_id, i.default_unit_id)
                        WHERE " . implode(' AND ', $where) . "
                        ORDER BY i.item_name, s.spec_code LIMIT 200");
    $st->execute($bind);
    $specs = $st->fetchAll(PDO::FETCH_ASSOC);
    $sm = purchase_spec_stock_map($db, array_column($specs, 'spec_id'));
    foreach ($specs as &$sp) $sp['stock_locs'] = $sm[(int)$sp['spec_id']]['locs'] ?? '';
    unset($sp);
    jout(['specs' => $specs]);
}

/**
 * 依類別找既有品項（給「建立新採購料號」時選「掛在既有品項」用）
 * 一併帶回該品項現有的規格，讓採購看得出「要買的這支是不是已經有料號了」
 */
case 'item_search': {
    $catId = (int)($_GET['category_id'] ?? 0);
    $kw    = trim($_GET['kw'] ?? '');
    $where = ['i.is_active=1']; $bind = [];
    if ($catId > 0) { $where[] = 'i.category_id=?'; $bind[] = $catId; }
    if ($kw !== '') { $where[] = '(i.item_name LIKE ? OR i.item_code LIKE ?)'; $lk = '%' . $kw . '%'; array_push($bind, $lk, $lk); }
    $st = $db->prepare("SELECT i.item_id, i.item_code, i.item_name, i.category_id, i.default_unit_id,
                        COALESCE(c.category_name,'') category_name
                        FROM purchase_item i
                        LEFT JOIN stock_item_categories c ON c.category_id=i.category_id
                        WHERE " . implode(' AND ', $where) . "
                        ORDER BY i.item_name LIMIT 200");
    $st->execute($bind);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if ($rows) {
        $ids = implode(',', array_map(fn($r) => (int)$r['item_id'], $rows));
        $sp = $db->query("SELECT item_id, spec_id, spec_code, spec_text FROM purchase_spec
                          WHERE item_id IN ($ids) AND is_active=1 ORDER BY spec_code")->fetchAll(PDO::FETCH_ASSOC);
        $map = [];
        foreach ($sp as $s) $map[(int)$s['item_id']][] = $s;
        foreach ($rows as &$r) $r['specs'] = $map[(int)$r['item_id']] ?? [];
        unset($r);
    }
    jout(['items' => $rows]);
}

/**
 * 料號編碼建議值（新增前先讓採購看到會拿到什麼號碼，也可以自己改）
 * 只是建議：真正的唯一性在存檔時才判定（spec_code 有 UNIQUE）
 */
case 'code_preview': {
    $itemId = (int)($_GET['item_id'] ?? 0);
    $catId  = (int)($_GET['category_id'] ?? 0);
    if ($itemId > 0) {
        $st = $db->prepare("SELECT item_code FROM purchase_item WHERE item_id=?");
        $st->execute([$itemId]);
        $itemCode = (string)($st->fetchColumn() ?: '');
        jout(['item_code' => $itemCode, 'spec_code' => purchase_next_spec_code($db, $itemId), 'is_new_item' => 0]);
    }
    if ($catId <= 0) jerr('請選擇類別');
    $itemCode = purchase_next_item_code($db, $catId);
    jout(['item_code' => $itemCode, 'spec_code' => $itemCode . '-01', 'is_new_item' => 1]);
}

/** 目前實際的角色×功能對照（給「角色權限說明」用；角色可改名，寫死的說明會失真） */
case 'role_matrix': {
    $st = $db->query("SELECT r.role_id, r.role_name, r.is_system,
                      GROUP_CONCAT(rf.feature_code) codes
                      FROM roles r
                      LEFT JOIN role_features rf ON rf.role_id=r.role_id
                      WHERE r.module='purchase' OR r.is_system=1
                      GROUP BY r.role_id, r.role_name, r.is_system
                      ORDER BY r.is_system DESC, r.role_id");
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = [
            'role_id'   => (int)$r['role_id'],
            'role_name' => $r['role_name'],
            'is_system' => (int)$r['is_system'],
            'codes'     => $r['codes'] === null ? [] : array_values(array_unique(explode(',', $r['codes']))),
        ];
    }
    jout(['roles' => $out, 'features' => PURCHASE_FEATURES]);
}

/** 用途歸屬的選擇器：訂單／BOM／料號（一律回主鍵，前端只拿去顯示） */
case 'purpose_search': {
    $type = strtoupper(trim($_GET['type'] ?? ''));
    $kw   = trim($_GET['kw'] ?? '');
    // 用途代碼 → 綁定的資料種類（由用途設定決定）；後面的分支一律以種類判斷
    $kindMap = ['order' => 'ORDER', 'bom' => 'BOM', 'part' => 'PART', 'vehicle' => 'VEHICLE', 'equip' => 'EQUIP_MAINT'];
    $prow = purchase_purpose_rows($db)[$type] ?? null;
    $type = $prow ? ($kindMap[$prow['bind_kind']] ?? '') : '';
    if ($type === '') jout(['rows' => []]);
    if ($kw === '' && !in_array($type, ['VEHICLE', 'EQUIP_MAINT'], true)) jout(['rows' => []]);   // 車輛只有幾台，空白關鍵字＝列全部
    $rows = [];

    if ($type === 'ORDER') {
        // 一個訂單號最多對到 25 列料號，故一律列到「列」，讓使用者指定 Order_id
        $st = $db->prepare("SELECT o.Order_id, o.Order_oo, o.d_id, o.Client_name, o.Qty,
                            o.Order_date, o.Delivery_date
                            FROM order_track o
                            WHERE o.Order_oo LIKE ? OR o.d_id LIKE ? OR o.Client_name LIKE ?
                            ORDER BY o.Order_oo DESC, o.Order_id LIMIT 100");
        $lk = '%' . $kw . '%';
        $st->execute([$lk, $lk, $lk]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [
                'id'    => (int)$r['Order_id'],
                'main'  => $r['Order_oo'],
                'sub'   => $r['d_id'],
                'extra' => trim((string)$r['Client_name']) . '　數量 ' . rtrim(rtrim((string)$r['Qty'], '0'), '.')
                         . ($r['Delivery_date'] ? '　交期 ' . $r['Delivery_date'] : ''),
                'label' => $r['Order_oo'] . ' / ' . $r['d_id']
                         . ($r['Client_name'] !== null && $r['Client_name'] !== '' ? '（' . $r['Client_name'] . '）' : ''),
            ];
        }
    } elseif ($type === 'BOM') {
        $st = $db->prepare("SELECT b.bom, b.d_id, b.Client_Name, b.sqty
                            FROM bom b
                            WHERE b.bom LIKE ? OR b.d_id LIKE ? OR b.Client_Name LIKE ?
                            ORDER BY b.bom DESC LIMIT 100");
        $lk = '%' . $kw . '%';
        $st->execute([$lk, $lk, $lk]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [
                'id'    => $r['bom'],
                'main'  => $r['bom'],
                'sub'   => $r['d_id'],
                'extra' => trim((string)$r['Client_Name']) . ($r['sqty'] !== null ? '　數量 ' . $r['sqty'] : ''),
                'label' => $r['bom'] . ' / ' . $r['d_id']
                         . ($r['Client_Name'] !== null && $r['Client_Name'] !== '' ? '（' . $r['Client_Name'] . '）' : ''),
            ];
        }
    } elseif ($type === 'VEHICLE') {
        $lk = '%' . $kw . '%';
        $st = $db->prepare("SELECT vehicle_id, plate_no, vehicle_name, fuel_card_no, keeper_name
                            FROM purchase_vehicle WHERE is_active=1 AND (plate_no LIKE ? OR vehicle_name LIKE ?)
                            ORDER BY plate_no LIMIT 100");
        $st->execute([$lk, $lk]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [
                'id' => (int)$r['vehicle_id'], 'main' => $r['plate_no'], 'sub' => (string)$r['vehicle_name'],
                'extra' => trim(($r['keeper_name'] ? '保管：' . $r['keeper_name'] : '') . ($r['fuel_card_no'] ? '　車隊卡：' . $r['fuel_card_no'] : '')),
                'label' => $r['plate_no'] . ($r['vehicle_name'] !== null && $r['vehicle_name'] !== '' ? '（' . $r['vehicle_name'] . '）' : ''),
            ];
        }
    } elseif ($type === 'EQUIP_MAINT') {
        // 機台設備清單＋量具設備清單（停用的不列；機台 state='1' 才是停用）
        $lk = '%' . $kw . '%';
        $st = $db->prepare("SELECT machine_id, machine, field_no, machine_model FROM machine_list
                            WHERE (state IS NULL OR state <> '1')
                              AND (machine LIKE ? OR field_no LIKE ? OR machine_model LIKE ? OR asset_no LIKE ?)
                            ORDER BY field_no, machine LIMIT 100");
        $st->execute([$lk, $lk, $lk, $lk]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $fn = trim((string)$r['field_no']); $mn = trim((string)$r['machine']);
            $lb = $fn !== '' && $fn !== $mn ? trim($fn . ' ' . $mn) : ($mn !== '' ? $mn : $fn);
            $rows[] = ['id' => (int)$r['machine_id'], 'kind' => 'machine', 'main' => $lb,
                       'sub' => '機台', 'extra' => (string)$r['machine_model'], 'label' => $lb];
        }
        require_once __DIR__ . '/../common/qc_tool_display_lib.php';
        foreach (qc_tool_pick_rows($db, ['kw' => $kw, 'limit' => 100]) as $r) {
            $rows[] = ['id' => (int)$r['tool_id'], 'kind' => 'qc_tool', 'main' => $r['label'] ?: $r['tool_no'],
                       'sub' => '量具' . ($r['type_name'] !== '' ? '／' . $r['type_name'] : ''),
                       'extra' => (string)$r['spec_desc'], 'label' => $r['label'] ?: $r['tool_no']];
        }
    } elseif ($type === 'PART') {
        // 料號字串有重複，一律回 d_setting.d_id 主鍵
        $st = $db->prepare("SELECT d.d_id, d.D_Setting_Id, d.Drawing_No, d.Customer_Id
                            FROM d_setting d
                            WHERE d.D_Setting_Id LIKE ? OR d.Drawing_No LIKE ?
                            ORDER BY d.D_Setting_Id LIMIT 100");
        $lk = '%' . $kw . '%';
        $st->execute([$lk, $lk]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [
                'id'    => (int)$r['d_id'],
                'main'  => $r['D_Setting_Id'],
                'sub'   => (string)$r['Drawing_No'],
                'extra' => (string)$r['Customer_Id'],
                'label' => (string)$r['D_Setting_Id'],
            ];
        }
    } else {
        jerr('用途類別不需要選擇對象');
    }
    jout(['rows' => $rows]);
}

/* ============================================================
 * 申請單
 * ============================================================ */
case 'vehicle_save': {
    // 車輛主檔：採購與管理員可新增／改／停用（保管人只是開去開回，不維護主檔）
    if (!$perms['canVehicle']) jerr('無維護車輛清單的權限（請管理員在角色設定勾「維護公司車輛清單」）', 403);
    $vid   = pint('vehicle_id');
    $plate = strtoupper(preg_replace('/\s+/u', '', pv('plate_no')));
    if ($plate === '') jerr('請填車牌');
    $dup = $db->prepare("SELECT vehicle_id FROM purchase_vehicle WHERE plate_no=? AND vehicle_id<>?");
    $dup->execute([$plate, $vid]);
    if ($dup->fetchColumn()) jerr('這個車牌已經建過了');
    $vals = [$plate, pv('vehicle_name') ?: null, pv('fuel_card_no') ?: null, pv('keeper_name') ?: null];
    if ($vid > 0) {
        $act = isset($_POST['is_active']) ? (pint('is_active') ? 1 : 0) : null;
        $db->prepare("UPDATE purchase_vehicle SET plate_no=?, vehicle_name=?, fuel_card_no=?, keeper_name=?"
                     . ($act === null ? '' : ', is_active=' . $act) . " WHERE vehicle_id=?")
           ->execute(array_merge($vals, [$vid]));
    } else {
        $db->prepare("INSERT INTO purchase_vehicle (plate_no, vehicle_name, fuel_card_no, keeper_name) VALUES (?,?,?,?)")
           ->execute($vals);
        $vid = (int)$db->lastInsertId();
    }
    jout(['vehicle_id' => $vid]);
}
case 'maint_list': {
    $sc = (string)($_GET['scope'] ?? '');
    $rows = $db->prepare("SELECT maint_id, maint_name, scope, simple_form FROM purchase_maint_type
                          WHERE is_active=1 AND (? = 'all' OR scope IN ('both', ?)) ORDER BY sort_order, maint_id");
    $rows->execute([$sc, $sc]);
    jout(['rows' => $rows->fetchAll(PDO::FETCH_ASSOC)]);
}
case 'maint_save': {
    if (!$perms['canMaint']) jerr('無維護保養類別的權限（請管理員在角色設定勾「維護保養類別」）', 403);
    $mid = pint('maint_id');
    if ($mid > 0 && isset($_POST['is_active'])) {          // 停用／啟用（已用過的單據只存 id＋當時名稱，不受影響）
        $db->prepare("UPDATE purchase_maint_type SET is_active=? WHERE maint_id=?")->execute([pint('is_active') ? 1 : 0, $mid]);
        jout(['maint_id' => $mid]);
    }
    $nm = pv('maint_name');
    if ($nm === '') jerr('請填類別名稱');
    $sc = in_array(pv('scope'), ['both', 'equip', 'vehicle'], true) ? pv('scope') : 'both';
    $ex = $db->prepare("SELECT maint_id, is_active FROM purchase_maint_type WHERE maint_name=?");
    $ex->execute([$nm]);
    if ($r = $ex->fetch(PDO::FETCH_ASSOC)) {               // 同名＝順便把停用的啟用回來
        $db->prepare("UPDATE purchase_maint_type SET is_active=1, scope=IF(scope=?, scope, 'both') WHERE maint_id=?")->execute([$sc, $r['maint_id']]);
        jout(['maint_id' => (int)$r['maint_id']]);
    }
    $mx = (int)$db->query("SELECT COALESCE(MAX(sort_order),0) FROM purchase_maint_type")->fetchColumn();
    $db->prepare("INSERT INTO purchase_maint_type (maint_name, scope, sort_order, simple_form) VALUES (?,?,?,?)")
       ->execute([$nm, $sc, $mx + 1, pint('simple_form') ? 1 : 0]);
    jout(['maint_id' => (int)$db->lastInsertId()]);
}
case 'vehicle_list': {
    $rows = $db->query("SELECT vehicle_id, plate_no, vehicle_name, fuel_card_no, keeper_name, is_active
                        FROM purchase_vehicle ORDER BY is_active DESC, plate_no")->fetchAll(PDO::FETCH_ASSOC);
    jout(['rows' => $rows]);
}

case 'req_list':
case 'req_export': {
    purchase_purge_expired_temp($db);
    $isExport = ($action === 'req_export');
    $scope  = $_GET['scope'] ?? 'mine';
    $status = trim($_GET['status'] ?? '');
    $kw     = trim($_GET['kw'] ?? '');
    $df     = trim($_GET['date_from'] ?? '');
    $dt     = trim($_GET['date_to'] ?? '');
    $pay    = trim($_GET['pay_status'] ?? '');
    $page   = max(1, (int)($_GET['page'] ?? 1));
    $ps     = in_array((int)($_GET['page_size'] ?? 10), [5, 10, 20, 50], true) ? (int)$_GET['page_size'] : 10;

    $where = ['r.is_active=1']; $bind = [];
    if ($scope === 'mine')       {
        // 自己申請的單，加上「被設為使用部門、而我是該部門主管」的單
        $md = purchase_managed_dept_ids($db, $uid);
        $sc = purchase_team_scope($db, $uid);
        $teamSql = '';
        if ($sc['depts']) {
            $teamSql = ' OR (r.dept_id IN (' . implode(',', array_map('intval', $sc['depts'])) . ')' .
                       ($sc['exclude'] ? ' AND r.requester_id NOT IN (' . implode(',', array_map('intval', $sc['exclude'])) . ')' : '') . ')';
        }
        $udSql = $teamSql . ($md ? ' OR r.req_id IN (SELECT ud.req_id FROM purchase_use_dept ud WHERE ud.dept_id IN (' . implode(',', array_map('intval', $md)) . '))' : '');
        $where[] = '(r.requester_id=? OR r.proxy_by_id=?' . $udSql . ')'; array_push($bind, $uid, $uid);
    }
    elseif ($scope === 'buy')    { if (!$perms['canBuy']) jerr('無採購作業權限', 403);
                                   $where[] = "r.status IN ('pending_sup','pending_top','submitted','quoting','quoted','approved','ordered','partial')"; }
    elseif ($scope === 'sign')   { /* 條件在下方依 phase 組：待我簽(進行中)＋我簽過的(已完成) */ }
    elseif ($scope === 'unpaid') { if (!$perms['canBuy']) jerr('無採購作業權限', 403);
                                   $where[] = "r.pay_status='unpaid' AND r.status IN ('ordered','partial','received','closed')"; }
    elseif ($scope === 'all')    { if (!$perms['canView']) jerr('無「檢閱全部單據」權限', 403); }
    // 認不出來的 scope 一律退回只看自己的（fail-closed，不可變成看全部）
    else                         { $where[] = '(r.requester_id=? OR r.proxy_by_id=?)'; array_push($bind, $uid, $uid); }
    // 進行中／已完成：我的申請、待我簽核、全部單據預設只看進行中，勾「顯示已完成」才一起列出。
    // 已完成＝已結案／已駁回／已取消，或已到貨滿 7 天；待我簽核的「已完成」＝我簽過的單
    $phase = trim($_GET['phase'] ?? '');
    $hasPhase = in_array($scope, ['mine', 'sign', 'all'], true);
    if (!in_array($phase, ['active', 'done', 'all'], true)) $phase = ($status !== '') ? 'all' : 'active';
    $doneSql = "(r.status IN ('closed','rejected','canceled') OR (r.status='received' AND COALESCE((SELECT MAX(pc.rcpt_date) FROM purchase_receipt pc WHERE pc.req_id=r.req_id), DATE(r.Modified_At)) <= DATE_SUB(CURDATE(), INTERVAL 7 DAY)))";
    $signedSql = "r.req_id IN (SELECT ar.entity_id FROM approval_record ar WHERE ar.module='purchase' AND ar.approver_id=" . (int)$uid . ")";
    if ($scope === 'sign') $where[] = "(r.status IN ('pending_sup','pending_top','quoted') OR $signedSql)";
    if ($status !== '' && isset(PURCHASE_STATUS[$status])) { $where[] = 'r.status=?'; $bind[] = $status; }
    if ($pay !== '')  { $where[] = 'r.pay_status=?'; $bind[] = $pay; }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $df)) { $where[] = 'DATE(r.Created_At)>=?'; $bind[] = $df; }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dt)) { $where[] = 'DATE(r.Created_At)<=?'; $bind[] = $dt; }
    if ($kw !== '') {
        $where[] = "(r.req_no LIKE ? OR EXISTS (SELECT 1 FROM purchase_receipt rcx WHERE rcx.req_id=r.req_id AND rcx.erp_rcpt_no LIKE ?) OR r.title LIKE ? OR r.requester_name LIKE ? OR r.dept_name LIKE ?
                     OR r.vendor_name LIKE ? OR r.invoice_no LIKE ? OR r.purpose_label LIKE ?
                     OR EXISTS (SELECT 1 FROM purchase_request_item pi WHERE pi.req_id=r.req_id
                                AND (pi.item_name LIKE ? OR pi.spec_text LIKE ? OR pi.purpose_label LIKE ?)))";
        $lk = '%' . $kw . '%';
        array_push($bind, $lk, $lk, $lk, $lk, $lk, $lk, $lk, $lk, $lk, $lk, $lk);
    }
    $wNoPhase = implode(' AND ', $where);   // 卡片上的進行中／已完成筆數不受 phase 影響
    if ($hasPhase && $scope !== 'sign') {
        if ($phase === 'active') $where[] = "NOT $doneSql";
        elseif ($phase === 'done') $where[] = $doneSql;
    }
    $w = implode(' AND ', $where);

    // 全量統計（規範：總計一律後端對全部符合條件的資料算）
    $sst = $db->prepare("SELECT COUNT(*) cnt, COALESCE(SUM(r.grand_total),0) sum_total,
                         COALESCE(SUM(CASE WHEN r.pay_status='unpaid' THEN r.grand_total ELSE 0 END),0) sum_unpaid
                         FROM purchase_request r WHERE $w");
    $sst->execute($bind);
    $stats = $sst->fetch(PDO::FETCH_ASSOC);

    $sql = "SELECT r.*, (SELECT COUNT(*) FROM purchase_request_item pi WHERE pi.req_id=r.req_id) item_cnt,
            (SELECT SUM(pi.is_urgent) FROM purchase_request_item pi WHERE pi.req_id=r.req_id) urgent_cnt,
            (SELECT GROUP_CONCAT(DISTINCT pi.item_name ORDER BY pi.sort_order, pi.pr_item_id SEPARATOR '||') FROM purchase_request_item pi WHERE pi.req_id=r.req_id) item_names,
            (SELECT GROUP_CONCAT(DISTINCT rc.erp_rcpt_no ORDER BY rc.rcpt_id SEPARATOR '、') FROM purchase_receipt rc WHERE rc.req_id=r.req_id AND rc.erp_rcpt_no IS NOT NULL AND rc.erp_rcpt_no<>'') AS erp_nos
            FROM purchase_request r WHERE $w ORDER BY r.Created_At DESC";

    // 待簽核分頁：簽核關卡要逐單解析，無法寫進 SQL —— 先撈全部、過濾完再自行分頁，
    // 否則「先分頁再過濾」會讓每頁筆數忽多忽少、總計也算錯
    if ($scope === 'sign') {
        $st = $db->prepare($sql);
        $st->execute($bind);
        $mineNow = []; $signedDone = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (purchase_can_sign($db, $r, $uid, $perms)) $mineNow[] = $r; else $signedDone[] = $r;
        }
        $phaseCounts = ['active' => count($mineNow), 'done' => count($signedDone)];
        $all = $phase === 'active' ? $mineNow : ($phase === 'done' ? $signedDone : array_merge($mineNow, $signedDone));
        if ($phase === 'all') usort($all, fn($a, $b) => strcmp((string)$b['Created_At'], (string)$a['Created_At']));
        $total = count($all);
        $stats = ['cnt' => $total,
                  'sum_total' => array_sum(array_map(fn($r) => (float)$r['grand_total'], $all)),
                  'sum_unpaid' => 0];
        $rows = $isExport ? $all : array_slice($all, ($page - 1) * $ps, $ps);
    } elseif ($isExport) {
        $st = $db->prepare($sql);
        $st->execute($bind);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $total = count($rows);
    } else {
        $cst = $db->prepare("SELECT COUNT(*) FROM purchase_request r WHERE $w");
        $cst->execute($bind);
        $total = (int)$cst->fetchColumn();
        $off = ($page - 1) * $ps;
        $st = $db->prepare($sql . " LIMIT $ps OFFSET $off");
        $st->execute($bind);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    }
    if ($hasPhase && $scope !== 'sign') {
        $pc = $db->prepare("SELECT COALESCE(SUM($doneSql),0) d, COALESCE(SUM(NOT $doneSql),0) a FROM purchase_request r WHERE $wNoPhase");
        $pc->execute($bind);
        $pr = $pc->fetch(PDO::FETCH_ASSOC);
        $phaseCounts = ['active' => (int)$pr['a'], 'done' => (int)$pr['d']];
    }
    // 可視內容遮蔽：一律後端挖掉，前端隱藏擋不住直接看 API 回應的人
    // 部門主管在「我的申請」看到的下屬單／使用部門單：廠商要看得到、金額不給（與單據明細 use_dept_view 同一規則）
    $rows = array_map(function ($r) use ($db, $perms, $uid, $scope) {
        $p = $perms;
        if ($scope === 'mine' && !$perms['canView'] && (int)$r['requester_id'] !== $uid && (int)($r['proxy_by_id'] ?? 0) !== $uid) {
            $p['canViewAmount'] = false; $p['canViewVendor'] = true;
        }
        return purchase_mask_row($r, $p, $uid, purchase_can_sign($db, $r, $uid, $perms));
    }, $rows);
    if (!$perms['canViewAmount']) {
        // 統計卡的金額也要一起蓋掉，否則從總額還是推得出來
        $stats['sum_total'] = null; $stats['sum_unpaid'] = null; $stats['masked_amount'] = 1;
    }
    jout($isExport
        ? ['rows' => $rows, 'stats' => $stats]
        : ['rows' => $rows, 'stats' => $stats, 'total' => $total, 'phase' => $phase, 'phase_counts' => $phaseCounts ?? null,
           'pages' => (int)max(1, ceil($total / $ps)), 'page' => $page]);
}

/** 各分頁待辦數（badge） */
case 'req_badges': {
    $out = ['mine' => 0, 'buy' => 0, 'sign' => 0, 'unpaid' => 0];
    $st = $db->prepare("SELECT COUNT(*) FROM purchase_request WHERE is_active=1 AND requester_id=? AND status NOT IN ('closed','rejected','canceled')");
    $st->execute([$uid]);
    $out['mine'] = (int)$st->fetchColumn();
    if ($perms['canBuy']) {
        $out['buy'] = (int)$db->query("SELECT COUNT(*) FROM purchase_request WHERE is_active=1
                                       AND status IN ('pending_sup','pending_top','submitted','quoting','quoted','approved','ordered','partial')")->fetchColumn();
        $out['unpaid'] = (int)$db->query("SELECT COUNT(*) FROM purchase_request WHERE is_active=1
                                          AND pay_status='unpaid' AND status IN ('ordered','partial','received','closed')")->fetchColumn();
    }
    $q = $db->query("SELECT * FROM purchase_request WHERE is_active=1 AND status IN ('pending_sup','pending_top','quoted')")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($q as $r) if (purchase_can_sign($db, $r, $uid, $perms)) $out['sign']++;
    jout(['badges' => $out]);
}

case 'req_detail': {
    $reqId = (int)($_GET['req_id'] ?? 0);
    $req = purchase_load_req($db, $reqId);
    $st = $db->prepare("SELECT pi.*, COALESCE(un.unit_symbol, un.unit_name, '') unit_label,
                        COALESCE(bun.unit_symbol, bun.unit_name, '') buy_unit_label,
                        COALESCE(l.location_code,'') location_code,
                        s.spec_code, bs.spec_code buy_spec_code
                        FROM purchase_request_item pi
                        LEFT JOIN stock_units un ON un.unit_id=pi.unit_id
                        LEFT JOIN stock_units bun ON bun.unit_id=pi.buy_unit_id
                        LEFT JOIN stock_locations l ON l.location_id=pi.location_id
                        LEFT JOIN purchase_spec s ON s.spec_id=pi.spec_id
                        LEFT JOIN purchase_spec bs ON bs.spec_id=pi.buy_spec_id
                        WHERE pi.req_id=? ORDER BY pi.sort_order, pi.pr_item_id");
    $st->execute([$reqId]);
    $req['items'] = $st->fetchAll(PDO::FETCH_ASSOC);
    // 品項有綁採購料號的，帶出庫存量與儲位（申請單上看得到就不必另外去查庫存）
    $sm = purchase_spec_stock_map($db, array_map(fn($x) => (int)($x['buy_spec_id'] ?: $x['spec_id']), $req['items']));
    foreach ($req['items'] as &$xi) {
        $sk = (int)($xi['buy_spec_id'] ?: $xi['spec_id']);
        if ($sk > 0) { $xi['stock_qty'] = (float)($sm[$sk]['qty'] ?? 0); $xi['stock_locs'] = (string)($sm[$sk]['locs'] ?? ''); }
    }
    unset($xi);

    $st = $db->prepare("SELECT rc.*, COALESCE(l.location_code,'') location_code, u.user_cname created_name
                        FROM purchase_receipt rc
                        LEFT JOIN stock_locations l ON l.location_id=rc.location_id
                        LEFT JOIN user u ON u.id=rc.Created_By
                        WHERE rc.req_id=? ORDER BY rc.rcpt_id");
    $st->execute([$reqId]);
    $req['receipts'] = $st->fetchAll(PDO::FETCH_ASSOC);

    $st = $db->prepare("SELECT att_id, att_type, file_name, original_name, file_size, Created_At
                        FROM purchase_attachment WHERE req_id=? AND status='active' AND quote_id IS NULL ORDER BY att_id");
    $st->execute([$reqId]);
    $atts = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($atts as &$a) $a['url'] = purchase_att_url($db, $a + ['status' => 'active'], $req['req_no']);
    unset($a);
    $req['attachments'] = $atts;

    $st = $db->prepare("SELECT * FROM approval_record WHERE module='purchase' AND entity_id=? ORDER BY id");
    $st->execute([$reqId]);
    $req['approvals'] = $st->fetchAll(PDO::FETCH_ASSOC);
    // 詢價紀錄：這張單的品項被哪些廠商報過價（拆單後的新單只看得到自己品項的報價）
    $st = $db->prepare("SELECT DISTINCT q.* FROM purchase_quote q JOIN purchase_quote_item qi ON qi.quote_id=q.quote_id
                        JOIN purchase_request_item pi ON pi.pr_item_id=qi.pr_item_id WHERE pi.req_id=? ORDER BY q.quote_id");
    $st->execute([$reqId]);
    $quotes = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($quotes as &$qq) {
        $s2 = $db->prepare("SELECT qi.* FROM purchase_quote_item qi JOIN purchase_request_item pi ON pi.pr_item_id=qi.pr_item_id
                            WHERE qi.quote_id=? AND pi.req_id=? ORDER BY qi.qi_id");
        $s2->execute([(int)$qq['quote_id'], $reqId]);
        $qq['items'] = $s2->fetchAll(PDO::FETCH_ASSOC);
        $s3 = $db->prepare("SELECT att_id, original_name, file_name FROM purchase_attachment WHERE quote_id=? ORDER BY att_id");
        $s3->execute([(int)$qq['quote_id']]);
        $qq['atts'] = $s3->fetchAll(PDO::FETCH_ASSOC);
        foreach ($qq['atts'] as &$aa) $aa['url'] = purchase_att_url($db, ['att_id' => (int)$aa['att_id']]);
        unset($aa);
    }
    unset($qq);
    $req['quotes'] = $quotes;
    $st = $db->prepare("SELECT note_id, pr_item_id, level_key, user_name, note, Created_At FROM purchase_sign_note WHERE req_id=? ORDER BY note_id");
    $st->execute([$reqId]);
    $req['sign_notes'] = $st->fetchAll(PDO::FETCH_ASSOC);

    $isOwner = ((int)$req['requester_id'] === $uid || (int)($req['proxy_by_id'] ?? 0) === $uid);
    $req['can'] = [
        // 申請內容只有申請人本人能改（且限尚未進入採購流程）。採購人員一律不得修改申請單，
        // 他們買到什麼寫在 buy_* 那一層（詢價頁）。系統管理者保留更正權限。
        'edit'    => (($req['status'] === 'pending_sup' || ($req['status'] === 'rejected' && (int)$req['pre_reject'] === 1)) && $isOwner) || $perms['isAdmin'],
        'quote'   => $perms['canBuy'] && (in_array($req['status'], ['submitted', 'quoting'], true) || ($req['status'] === 'rejected' && !(int)$req['pre_reject'])),
        'quote_send' => $perms['canBuy'] && $req['status'] === 'quoting',
        'sign'    => purchase_can_sign($db, $req, $uid, $perms),
        'waive_top' => purchase_can_waive_top($db, $req, $uid, $perms),
        'order'   => $perms['canBuy'] && $req['status'] === 'approved',
        // 核准後可直接到貨：有些是直接去購買、並沒有向廠商訂貨，所以不強制先按「已下單」
        'receive' => $perms['canReceive'] && in_array($req['status'], ['approved', 'ordered', 'partial'], true),
        'receipt_edit' => ($perms['canReceive'] || $perms['canAdmin']) && in_array($req['status'], ['approved', 'ordered', 'partial', 'received'], true),
        'account' => $perms['canBuy'] && in_array($req['status'], ['approved', 'ordered', 'partial', 'received', 'closed'], true),
        'close'   => $perms['canBuy'] && in_array($req['status'], ['received', 'partial'], true),
        'delete'  => $perms['canAdmin'] || ($isOwner && (in_array($req['status'], ['pending_sup', 'submitted'], true) || ($req['status'] === 'rejected' && (int)$req['pre_reject'] === 1))),
    ];
    $req['acc_locked'] = purchase_acc_locked($db, $reqId) ? 1 : 0;
    // 結帳方式（現金／零用金不進應付，開不出應付傳票）：判定唯一實作在 acc_lib，前端只顯示
    try {
        if (!function_exists('acc_purc_settle_mode')) require_once __DIR__ . '/../common/acc_lib.php';
        $fm = $db->prepare("SELECT settle_mode FROM acc_purc_flag WHERE req_id=?"); $fm->execute([$reqId]);
        $req['settle_mode']   = acc_purc_settle_mode($req, $fm->fetchColumn() ?: null);
        $req['settle_reason'] = acc_purc_mode_reason($req, null);
    } catch (Throwable $e) { $req['settle_mode'] = 'CREDIT'; $req['settle_reason'] = ''; }
    // 進貨後可修改金額：到貨權或採購權，對帳鎖帳前
    $req['can']['amend'] = ($perms['canReceive'] || $perms['canBuy'] || $perms['canAdmin'])
        && in_array($req['status'], ['approved', 'ordered', 'partial', 'received'], true) && !$req['acc_locked'];
    // 只有申請權的人不該看得到別人的單——列表擋住了，這裡也要擋，
    // 否則換個 req_id 就把別人的單撈出來了
    $ud = purchase_use_dept_load($db, $reqId);
    $req['use_depts'] = $ud['header'];
    foreach ($req['items'] as &$uit) $uit['use_depts'] = $ud['items'][(int)$uit['pr_item_id']] ?? [];
    unset($uit);
    // 使用部門的主管：只看得到被設為使用部門的那張單／那幾項，且只看進度（比照單純申請人，不含金額與詢價）
    $udv = null;
    if (!$isOwner && !$perms['canView'] && !$req['can']['sign']) {
        $udv = purchase_use_dept_visible($db, $reqId, $uid);
        if (!$udv && purchase_is_my_subordinate_req($db, $req, $uid)) $udv = ['all' => true];   // 部門主管看下屬的單
        if (!$udv) jerr('無權檢視此單據', 403);
        if (!$udv['all']) $req['items'] = array_values(array_filter($req['items'], fn($x) => in_array((int)$x['pr_item_id'], $udv['items'], true)));
        $req['use_dept_view'] = 1;
        $perms['canViewAmount'] = false; $perms['canViewVendor'] = true;   // 廠商要看得到，金額不給
    }
    if (in_array($req['status'], ['pending_sup', 'pending_top', 'quoted'], true)) {
        $lv = $req['status'] === 'pending_sup' ? 1 : 2;   // 詢價後簽核（quoted）也只給最高主管
        $signers = purchase_level_signers($db, $req, $lv);
        if ($signers) {
            $in = implode(',', array_fill(0, count($signers), '?'));
            $st = $db->prepare("SELECT user_cname FROM user WHERE id IN ($in)");
            $st->execute($signers);
            $req['pending_signers'] = implode('、', $st->fetchAll(PDO::FETCH_COLUMN));
            $req['pending_level']   = $lv;
        }
    }
    // 可視內容遮蔽：沒勾「看得到金額／廠商」就挖掉（自己的單、輪到自己簽的單例外）
    $req = purchase_mask_row($req, $perms, $uid, (bool)$req['can']['sign']);
    // 單純申請採購者（非簽核人）只看進度：詢價紀錄、簽核人逐項備註、到貨明細、其他金額資料一律後端挖掉
    if ((purchase_is_pure_applicant($perms) || $udv) && !$req['can']['sign']) {
        $req['quotes'] = []; $req['sign_notes'] = []; $req['receipts'] = [];
        foreach (['quote_note', 'deposit_amount', 'total_adjust', 'quote_valid_until', 'pay_status', 'invoice_method'] as $k) if (array_key_exists($k, $req)) $req[$k] = null;
        $req['applicant_view'] = 1;
    }
    // 列印用：公司全名動態取（禁寫死）、表頭取綁定的 AS 文件名稱、編號版次依申請日期回推（ai-rules/16）
    $own = $db->query("SELECT customer_full FROM customer_list WHERE is_own_company=1 LIMIT 1")->fetchColumn();
    $asDoc = eg_asdoc_get($db, 'purchase_req');
    $biz = (string)($req['apply_date'] ?: substr((string)$req['Created_At'], 0, 10));
    $req['print_meta'] = [
        'company'  => (string)($own ?: ''),
        'doc_name' => $asDoc ? (string)$asDoc['doc_name'] : '',
        'doc_no'   => $asDoc ? eg_asdoc_no_asof_id($db, (int)$asDoc['id'], $biz) : '',
    ];
    jout(['req' => $req]);
}

/** 新增／修改申請單（申請人填，金額可留白） */
case 'req_save': {
    if (!$perms['canApply']) jerr('無申請採購權限', 403);
    $reqId = pint('req_id');
    $items = pjson('items');
    $tempAtts = array_map('intval', pjson('temp_att_ids'));
    $urgent   = pint('is_urgent') ? 1 : 0;

    // 用途歸屬：單頭必填；ID 與顯示名稱都在後端驗過／重建，不採信前端字串
    $pp = purchase_purpose_normalize($db, $_POST);
    if ($pp['type'] === null) jerr('請選擇這筆採購的用途（成本要靠它歸戶）');

    // 簡易申請類別（例：定期保養）：不用填品項與希望到貨日，後端自動補一個品項讓詢價、到貨、付款照常走
    if (!empty($pp['maint_id'])) {
        $sq = $db->prepare("SELECT maint_name FROM purchase_maint_type WHERE maint_id=? AND simple_form=1");
        $sq->execute([(int)$pp['maint_id']]);
        $simpleName = $sq->fetchColumn();
        if ($simpleName !== false) {
            $items = [['item_name' => $simpleName . '費用', 'spec_text' => mb_substr((string)$pp['label'], 0, 150),
                       'qty' => 1, 'receive_mode' => 'service']];
            $_POST['need_date'] = '';
        }
    }
    if (!$items) jerr('請至少填一筆品項');

    // 指定廠商（整張單）：由主檔驗證並重建名稱；各品項另有指定的在逐列處理
    try { $dvH = purchase_vendor_pick($db, pv('designated_vendor_id')); }
    catch (RuntimeException $e) { jerr($e->getMessage()); }
    // 品項的用途留白＝沿用單頭；有填才逐列驗
    $itemPurposes = [];
    foreach ($items as $i => $it) {
        $itemPurposes[$i] = (trim((string)($it['purpose_type'] ?? '')) === '')
            ? null : purchase_purpose_normalize($db, $it);
    }

    // 標題留白時自動組（申請人不必想標題）：〈用途〉- 第一項 等N項
    $title = pv('title');
    if ($title === '') {
        $first = '';
        foreach ($items as $it) {
            $n = trim((string)($it['item_name'] ?? ''));
            if ($n !== '') { $first = $n; break; }
        }
        $cnt   = count(array_filter($items, fn($it) => trim((string)($it['item_name'] ?? '')) !== ''));
        $title = mb_substr((string)$pp['label'], 0, 40) . ' - ' . mb_substr($first, 0, 30)
               . ($cnt > 1 ? ' 等 ' . $cnt . ' 項' : '');
        $title = mb_substr($title, 0, 120);
    }

    // 申請日期：可補填過去的日期（早於今天＝補單），不可晚於今天；舊畫面沒送就維持原值／今天
    $today = (string)$db->query("SELECT CURDATE()")->fetchColumn();
    $applyDate = pdate('apply_date') ?: ($reqId > 0 ? (string)(purchase_load_req($db, $reqId)['apply_date'] ?: $today) : $today);
    if ($applyDate > $today) jerr('申請日期不可晚於今天');

    // 替別人補單：只有「補單」權限者可改申請人；單據記錄申請人＝被補單者，補單人另存（proxy_by_*）
    $rq = ['id' => $uid, 'name' => $uname, 'dept_id' => $u['dept_id'], 'dept_name' => $u['dept_name']];
    $pxId = pint('requester_id');
    if ($pxId > 0 && $pxId !== $uid) {
        if (!$perms['canProxy']) jerr('沒有替別人補單的權限', 403);
        $pq = $db->prepare("SELECT u.id, u.user_cname, m.department_id, COALESCE(d.name,'') dn
                            FROM user u
                            LEFT JOIN user_department_position_map m ON m.user_id=u.id AND m.is_main=1
                            LEFT JOIN department d ON d.id=m.department_id
                            WHERE u.id=? AND u.state=1 LIMIT 1");
        $pq->execute([$pxId]);
        $pr = $pq->fetch(PDO::FETCH_ASSOC);
        if (!$pr) jerr('找不到該申請人（可能已離職）');
        $rq = ['id' => (int)$pr['id'], 'name' => (string)$pr['user_cname'], 'dept_id' => $pr['department_id'], 'dept_name' => $pr['dn']];
    }
    $db->beginTransaction();
    if ($reqId > 0) {
        $req = purchase_load_req($db, $reqId);
        $isOwner = ((int)$req['requester_id'] === $uid || (int)($req['proxy_by_id'] ?? 0) === $uid);
        // 採購人員不得改申請內容（連 canBuy 都不行）；他們的資料寫在 buy_* 那一層
        $wasPreRejected = ($req['status'] === 'rejected' && (int)$req['pre_reject'] === 1);
        if (!($perms['isAdmin'] || ($isOwner && ($req['status'] === 'pending_sup' || $wasPreRejected)))) {
            $db->rollBack();
            jerr($isOwner ? '此單已進入採購流程，不可再修改申請內容'
                          : '只有申請人本人可以修改申請內容；採購請在「詢價／填入實際金額」頁登錄實際採購內容', 403);
        }
        $db->prepare("UPDATE purchase_request SET title=?, need_date=?, reason=?, apply_date=?,
                      " . implode('=?, ', purchase_purpose_cols()) . "=?,
                      designated_vendor_id=?, designated_vendor_name=?,
                      is_urgent=?, Modified_By=? WHERE req_id=?")
           ->execute([$title, pdate('need_date'), pv('reason') ?: null, $applyDate,
                      ...purchase_purpose_vals($pp),
                      $dvH['id'] ?? null, $dvH['name'] ?? null,
                      $urgent, $uid, $reqId]);
        if ($pxId > 0 && $perms['canProxy'] && $rq['id'] !== (int)$req['requester_id']) {
            $db->prepare("UPDATE purchase_request SET requester_id=?, requester_name=?, dept_id=?, dept_name=?, proxy_by_id=?, proxy_by_name=? WHERE req_id=?")
               ->execute([$rq['id'], $rq['name'], $rq['dept_id'], $rq['dept_name'], $uid, $uname, $reqId]);
        }
        $db->prepare("DELETE FROM purchase_request_item WHERE req_id=? AND qty_received=0")->execute([$reqId]);
        $reqNo = $req['req_no'];
    } else {
        $reqNo = purchase_next_req_no($db);
        $db->prepare("INSERT INTO purchase_request (req_no, title, dept_id, dept_name, requester_id, requester_name,
                      need_date, reason, apply_date, " . implode(', ', purchase_purpose_cols()) . ",
                      designated_vendor_id, designated_vendor_name, is_urgent, status, Created_By, proxy_by_id, proxy_by_name)
                      VALUES (?,?,?,?,?,?,?,?,?," . str_repeat('?,', count(purchase_purpose_cols())) . "?,?,?, 'submitted', ?,?,?)")
           ->execute([$reqNo, $title, $rq['dept_id'], $rq['dept_name'], $rq['id'], $rq['name'],
                      pdate('need_date'), pv('reason') ?: null, $applyDate,
                      ...purchase_purpose_vals($pp),
                      $dvH['id'] ?? null, $dvH['name'] ?? null,
                      $urgent, $uid, $rq['id'] !== $uid ? $uid : null, $rq['id'] !== $uid ? $uname : null]);
        $reqId = (int)$db->lastInsertId();
    }

    $ins = $db->prepare("INSERT INTO purchase_request_item (req_id, spec_id, item_name, spec_text, category_id,
                         unit_id, qty_requested, est_price, receive_mode, location_id, remark, is_urgent, sort_order,
                         " . implode(', ', purchase_purpose_cols()) . ", designated_vendor_id, designated_vendor_name)
                         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?," . str_repeat('?,', count(purchase_purpose_cols())) . "?,?)");
    $sort = 0; $udItems = [];
    foreach ($items as $i => $it) {
        $specId = (int)($it['spec_id'] ?? 0) ?: null;
        $name   = trim((string)($it['item_name'] ?? ''));
        if ($name === '') continue;
        // 到貨處理／儲位是倉管語言，申請人不填，由採購在詢價頁補；此處沿用既有預設
        $mode = (string)($it['receive_mode'] ?? 'stock');
        if (!in_array($mode, array_keys(PURCHASE_RECEIVE_MODES), true)) $mode = 'stock';
        $ip = $itemPurposes[$i] ?? null;   // null = 沿用單頭用途
        try { $dvI = purchase_vendor_pick($db, (string)($it['designated_vendor_id'] ?? '')); }
        catch (RuntimeException $e) { $db->rollBack(); jerr($name . '：' . $e->getMessage()); }
        $ins->execute([
            $reqId, $specId, $name, trim((string)($it['spec_text'] ?? '')) ?: null,
            (int)($it['category_id'] ?? 0) ?: null, (int)($it['unit_id'] ?? 0) ?: null,
            max(0.0001, (float)($it['qty'] ?? 1)),
            ($it['est_price'] ?? '') === '' ? null : (float)$it['est_price'],
            $mode, (int)($it['location_id'] ?? 0) ?: null,
            trim((string)($it['remark'] ?? '')) ?: null,
            // 急件可以只勾其中幾項；沒送逐列值時（舊版前端）沿用單頭
            isset($it['is_urgent']) ? ((int)$it['is_urgent'] ? 1 : 0) : $urgent, $sort++,
            ...purchase_purpose_vals($ip),
            $dvI['id'] ?? null, $dvI['name'] ?? null,
        ]);
        if (!empty($it['use_depts']) && is_array($it['use_depts'])) $udItems[(int)$db->lastInsertId()] = $it['use_depts'];
    }
    purchase_use_dept_save($db, $reqId, pjson('use_depts'), $udItems);
    // 單頭急件旗標＝任一項急件（列表、通知都看這個），一律由品項回推才不會兩邊不一致
    $db->prepare("UPDATE purchase_request r SET r.is_urgent =
                  COALESCE((SELECT MAX(pi.is_urgent) FROM purchase_request_item pi WHERE pi.req_id=r.req_id),0)
                  WHERE r.req_id=?")->execute([$reqId]);
    $st = $db->prepare("SELECT is_urgent FROM purchase_request WHERE req_id=?");
    $st->execute([$reqId]);
    $urgent = (int)$st->fetchColumn();

    if ($tempAtts) purchase_commit_temp_atts($db, $tempAtts, $reqId, $reqNo, $uid);
    $db->commit();

    // 新單，或被主管駁回後修改重送：進入簽核流程（申請人主管 → 最高主管），簽完才通知採購詢價
    $newStatus = '';
    if (($_POST['is_new'] ?? '') === '1' || !empty($wasPreRejected)) {
        $newStatus = purchase_pre_approval_start($db, $reqId, $uid, $uname);
    }
    jout(['req_id' => $reqId, 'req_no' => $reqNo, 'status' => $newStatus]);
}

case 'req_delete': {
    $reqId  = pint('req_id');
    $reason = pv('delete_reason');
    if ($reason === '') jerr('請輸入刪除原因');
    $req = purchase_load_req($db, $reqId);
    $isOwner = ((int)$req['requester_id'] === $uid || (int)($req['proxy_by_id'] ?? 0) === $uid);
    $ownerDel = $isOwner && (in_array($req['status'], ['pending_sup', 'submitted'], true) || ($req['status'] === 'rejected' && (int)$req['pre_reject'] === 1));
    if (!($perms['canAdmin'] || $ownerDel)) jerr('無刪除權限或此單已進入採購流程', 403);
    $st = $db->prepare("SELECT COALESCE(SUM(qty_received),0) FROM purchase_request_item WHERE req_id=?");
    $st->execute([$reqId]);
    if ((float)$st->fetchColumn() > 0) jerr('此單已有到貨紀錄，不可刪除（請改用結案）');
    $db->beginTransaction();
    $db->prepare("UPDATE purchase_request SET is_active=0, deleted_by=?, deleted_at=NOW(), delete_reason=?, Modified_By=? WHERE req_id=?")
       ->execute([$uid, $reason, $uid, $reqId]);
    $db->commit();
    if (!$isOwner && $req['requester_id']) {
        purchase_notify($db, [(int)$req['requester_id']], 'PURCHASE_RESULT', $reqId,
            '採購申請已刪除：' . $req['req_no'], $uname . ' 刪除了 ' . $req['req_no'] . '，原因：' . $reason, 'read', $uid);
    }
    jout([]);
}

/** 採購詢價：填廠商／單價／稅別 → 後端算總額 → 判定簽核層級（免簽直接核准） */
case 'save_quote': {
    if (!$perms['canBuy']) jerr('無採購作業權限', 403);
    $reqId = pint('req_id');
    $req = purchase_load_req($db, $reqId);
    if (!in_array($req['status'], ['submitted', 'quoting', 'rejected'], true)) jerr('此單目前狀態不可填價（需先完成主管簽核）');
    if ($req['status'] === 'rejected' && (int)$req['pre_reject'] === 1) jerr('此單被駁回，需申請人修改後重新送簽才能詢價');
    $taxType = in_array(pv('tax_type', 'taxable'), array_keys(PURCHASE_TAX_TYPES), true) ? pv('tax_type', 'taxable') : 'taxable';
    // 採購側資料：[{pr_item_id, unit_price, receive_mode, location_id,
    //               buy_item_name, buy_spec_text, buy_qty, buy_remark}]
    // 一律只寫採購側欄位，不動申請人填的品名／規格／數量
    $prices  = pjson('prices');

    $db->beginTransaction();
    // 只報其中幾項：沒報的品項拆成一張新單（同申請人、同用途、已完成申請後的簽核），之後可另找廠商詢價。
    // 為什麼用拆單而不是單據內逐項廠商：廠商、到貨、對帳（應付）都是以「一張單一個廠商」為單位。
    $splitNo = null;
    $unq = array_values(array_unique(array_filter(array_map('intval', pjson('unquoted_ids')))));
    if ($unq) {
        $in = implode(',', array_fill(0, count($unq), '?'));
        $c = $db->prepare("SELECT COUNT(*) FROM purchase_request_item WHERE req_id=? AND pr_item_id IN ($in) AND qty_received=0");
        $c->execute(array_merge([$reqId], $unq));
        if ((int)$c->fetchColumn() !== count($unq)) { $db->rollBack(); jerr('要拆出的品項不屬於這張單，或已有到貨紀錄'); }
        $t0 = $db->prepare("SELECT COUNT(*) FROM purchase_request_item WHERE req_id=?");
        $t0->execute([$reqId]);
        if ((int)$t0->fetchColumn() <= count($unq)) { $db->rollBack(); jerr('至少要報價其中一項'); }
        foreach ($prices as $p) if (in_array((int)($p['pr_item_id'] ?? 0), $unq, true)) { $db->rollBack(); jerr('不報價的品項不可同時填價'); }
        $splitNo = purchase_next_req_no($db);
        $pc = implode(', ', purchase_purpose_cols());
        $db->prepare("INSERT INTO purchase_request (req_no, title, dept_id, dept_name, requester_id, requester_name, need_date, reason, apply_date,
                      $pc, designated_vendor_id, designated_vendor_name, is_urgent, status, approved_at,
                      top_waived_by, top_waived_name, top_waived_at, proxy_by_id, proxy_by_name, Created_By, split_from_req_id)
                      SELECT ?, title, dept_id, dept_name, requester_id, requester_name, need_date, reason, apply_date,
                      $pc, designated_vendor_id, designated_vendor_name, is_urgent, 'submitted', approved_at,
                      top_waived_by, top_waived_name, top_waived_at, proxy_by_id, proxy_by_name, ?, req_id
                      FROM purchase_request WHERE req_id=?")
           ->execute([$splitNo, $uid, $reqId]);
        $newId = (int)$db->lastInsertId();
        $mv = array_merge([$newId, $reqId], $unq);
        $db->prepare("UPDATE purchase_request_item SET req_id=? WHERE req_id=? AND pr_item_id IN ($in)")->execute($mv);
        $db->prepare("UPDATE purchase_sign_note SET req_id=? WHERE req_id=? AND pr_item_id IN ($in)")->execute($mv);
        // 申請後的簽核紀錄一併複製，新單詳情才看得到簽核已完成
        $db->prepare("INSERT INTO approval_record (module, entity_id, level, status, submitted_by, submitted_by_name, submitted_at,
                      approver_id, approver_name, note, decided_at)
                      SELECT module, ?, level, status, submitted_by, submitted_by_name, submitted_at, approver_id, approver_name, note, decided_at
                      FROM approval_record WHERE module='purchase' AND entity_id=? AND level IN ('S1','S2')")
           ->execute([$newId, $reqId]);
        purchase_retitle($db, $newId); purchase_retitle($db, $reqId);
        foreach ([$reqId, $newId] as $rid) {
            $db->prepare("UPDATE purchase_request r SET r.is_urgent = COALESCE((SELECT MAX(pi.is_urgent) FROM purchase_request_item pi WHERE pi.req_id=r.req_id),0) WHERE r.req_id=?")->execute([$rid]);
        }
    }
    $upd = $db->prepare("UPDATE purchase_request_item
                         SET unit_price=?, buy_qty=?, buy_item_name=?, buy_spec_text=?, buy_remark=?,
                             amount=ROUND(COALESCE(?, qty_requested) * ?, 2),
                             receive_mode=?, location_id=?
                         WHERE pr_item_id=? AND req_id=?");
    foreach ($prices as $p) {
        $price = ($p['unit_price'] ?? '') === '' ? 0 : (float)$p['unit_price'];
        $mode  = (string)($p['receive_mode'] ?? 'stock');
        if (!in_array($mode, array_keys(PURCHASE_RECEIVE_MODES), true)) $mode = 'stock';
        // 留白＝同申請，存 NULL 而不是 0／空字串，才分得出「沒改」與「改成空的」
        $bq   = ($p['buy_qty'] ?? '') === '' ? null : max(0.0001, (float)$p['buy_qty']);
        $bn   = trim((string)($p['buy_item_name'] ?? '')) ?: null;
        $bs   = trim((string)($p['buy_spec_text'] ?? '')) ?: null;
        $br   = trim((string)($p['buy_remark'] ?? '')) ?: null;
        $upd->execute([$price, $bq, $bn, $bs, $br, $bq, $price,
                       $mode, (int)($p['location_id'] ?? 0) ?: null,
                       (int)($p['pr_item_id'] ?? 0), $reqId]);
    }
    $t = purchase_calc_totals($db, $reqId, $taxType);
    [$l1, $l2] = purchase_thresholds($db);
    // 申請後已先走主管→最高主管簽核；詢價完金額超過門檻再給最高主管簽一次（只要這一關）
    $levels = purchase_need_levels($t['grand_total'], $l1, $l2) > 0 ? 1 : 0;
    // 用途屬於「自動簽核類別」：不論金額一律免簽核，而且不通知任何人（簽核者與送單人都不通知）
    $autoQuiet = purchase_is_auto_purpose($db, $req, $reqId);
    if ($autoQuiet) $levels = 0;
    $status = $levels === 0 ? 'approved' : 'quoted';
    $db->prepare("UPDATE purchase_request SET vendor_id=?, vendor_name=?, tax_type=?, subtotal=?, tax_amount=?,
                  grand_total=?, need_levels=?, level_done=0, status=?, buyer_id=?, buyer_name=?, quoted_at=NOW(),
                  expected_date=?, pay_method=?, quote_valid_until=?, deposit_amount=?, invoice_method=?, quote_note=?, approved_at=?, reject_reason=NULL, skip_quote=?, Modified_By=? WHERE req_id=?")
       ->execute([pv('vendor_id') ?: null, pv('vendor_name') ?: null, $taxType,
                  $t['subtotal'], $t['tax_amount'], $t['grand_total'], $levels, $status, $uid, $uname,
                  pdate('expected_date'), pv('pay_method') ?: null, pdate('quote_valid_until'),
                  ($_POST['deposit_amount'] ?? '') === '' ? null : max(0, round((float)$_POST['deposit_amount'], 2)),
                  pv('invoice_method') ?: null, mb_substr(pv('quote_note'), 0, 500) ?: null,
                  $levels === 0 ? date('Y-m-d H:i:s') : null, pv('skip_quote') === '1' ? 1 : 0, $uid, $reqId]);
    // 最近採購價回寫規格主檔（下次申請自動帶）
    $sp = $db->prepare("SELECT COALESCE(buy_spec_id, spec_id) spec_id, unit_price FROM purchase_request_item
                        WHERE req_id=? AND COALESCE(buy_spec_id, spec_id) IS NOT NULL");
    $sp->execute([$reqId]);
    $updSpec = $db->prepare("UPDATE purchase_spec SET last_price=?, last_vendor_id=?, last_vendor_name=?, last_buy_date=CURDATE() WHERE spec_id=?");
    foreach ($sp->fetchAll(PDO::FETCH_ASSOC) as $s) {
        if ($s['unit_price'] !== null) $updSpec->execute([$s['unit_price'], pv('vendor_id') ?: null, pv('vendor_name') ?: null, (int)$s['spec_id']]);
    }
    $db->commit();

    $req = purchase_load_req($db, $reqId);
    if ($levels > 0) {
        eg_approval_submit($db, 'purchase', $reqId, 'L1', $uid, $uname);
        $signers = purchase_level_signers($db, $req, 2);
        purchase_notify($db, $signers, 'PURCHASE_APPROVAL', $reqId, '採購單待最高主管簽核：' . $req['req_no'],
            $uname . ' 送出採購單 ' . $req['req_no'] . '，含稅總額 ' . number_format($t['grand_total'], 2) . ' 元，請簽核。',
            'sign', $uid);
    } elseif (!$autoQuiet) {
        purchase_notify($db, [(int)$req['requester_id']], 'PURCHASE_RESULT', $reqId,
            '採購申請已詢價：' . $req['req_no'],
            '含稅總額 ' . number_format($t['grand_total'], 2) . ' 元，採購可下單。', 'read', $uid);
    }
    jout(['status' => $status, 'need_levels' => $levels, 'split_req_no' => $splitNo] + $t);
}

/** 新增／修改一筆詢價（一家廠商）。不改單據狀態以外的任何東西，也不會送簽——詢完所有廠商再按「詢價送簽」 */
case 'quote_save': {
    if (!$perms['canBuy']) jerr('無採購作業權限', 403);
    $reqId = pint('req_id'); $quoteId = pint('quote_id');
    $req = purchase_load_req($db, $reqId);
    if (!in_array($req['status'], ['submitted', 'quoting', 'rejected'], true) || ($req['status'] === 'rejected' && (int)$req['pre_reject'])) jerr('此單目前狀態不可新增詢價');
    $lines = pjson('prices');
    if (!$lines) jerr('請至少勾選一個品項來報價');
    $taxType = in_array(pv('tax_type', 'taxable'), array_keys(PURCHASE_TAX_TYPES), true) ? pv('tax_type', 'taxable') : 'taxable';
    if (pv('vendor_name') === '') jerr('請填廠商');
    $db->beginTransaction();
    if ($quoteId > 0) {
        $c = $db->prepare("SELECT 1 FROM purchase_quote WHERE quote_id=? AND req_id=?"); $c->execute([$quoteId, $reqId]);
        if (!$c->fetchColumn()) { $db->rollBack(); jerr('找不到這筆詢價'); }
        $db->prepare("DELETE FROM purchase_quote_item WHERE quote_id=?")->execute([$quoteId]);
    } else {
        $db->prepare("INSERT INTO purchase_quote (req_id, buyer_id, buyer_name) VALUES (?,?,?)")->execute([$reqId, $uid, $uname]);
        $quoteId = (int)$db->lastInsertId();
    }
    $sub = 0.0;
    $ins = $db->prepare("INSERT INTO purchase_quote_item (quote_id, pr_item_id, unit_price, buy_qty, buy_item_name, buy_spec_text, buy_remark, receive_mode, location_id, amount)
                         VALUES (?,?,?,?,?,?,?,?,?,?)");
    $own = $db->prepare("SELECT qty_requested FROM purchase_request_item WHERE pr_item_id=? AND req_id=?");
    foreach ($lines as $p) {
        $iid = (int)($p['pr_item_id'] ?? 0);
        $own->execute([$iid, $reqId]);
        $qtyReq = $own->fetchColumn();
        if ($qtyReq === false) { $db->rollBack(); jerr('品項不屬於這張單'); }
        $price = ($p['unit_price'] ?? '') === '' ? 0 : max(0, (float)$p['unit_price']);
        $bq = ($p['buy_qty'] ?? '') === '' ? null : max(0.0001, (float)$p['buy_qty']);
        $mode = (string)($p['receive_mode'] ?? 'stock');
        if (!in_array($mode, array_keys(PURCHASE_RECEIVE_MODES), true)) $mode = 'stock';
        $amt = round(($bq ?? (float)$qtyReq) * $price, 2); $sub += $amt;
        $ins->execute([$quoteId, $iid, $price, $bq, trim((string)($p['buy_item_name'] ?? '')) ?: null, trim((string)($p['buy_spec_text'] ?? '')) ?: null,
                       trim((string)($p['buy_remark'] ?? '')) ?: null, $mode, (int)($p['location_id'] ?? 0) ?: null, $amt]);
    }
    $sub = round($sub, 2); $tax = $taxType === 'taxable' ? round($sub * 0.05, 2) : 0.0;
    $db->prepare("UPDATE purchase_quote SET vendor_id=?, vendor_name=?, tax_type=?, pay_method=?, invoice_method=?, deposit_amount=?,
                  quote_valid_until=?, expected_date=?, quote_note=?, subtotal=?, tax_amount=?, grand_total=? WHERE quote_id=?")
       ->execute([pv('vendor_id') ?: null, pv('vendor_name'), $taxType, pv('pay_method') ?: null, pv('invoice_method') ?: null,
                  ($_POST['deposit_amount'] ?? '') === '' ? null : max(0, round((float)$_POST['deposit_amount'], 2)),
                  pdate('quote_valid_until'), pdate('expected_date'), mb_substr(pv('quote_note'), 0, 500) ?: null,
                  $sub, $tax, round($sub + $tax, 2), $quoteId]);
    $db->prepare("UPDATE purchase_request SET status='quoting', reject_reason=NULL, pre_reject=0, Modified_By=? WHERE req_id=?")->execute([$uid, $reqId]);
    $db->commit();
    jout(['quote_id' => $quoteId]);
}

case 'quote_delete': {
    if (!$perms['canBuy']) jerr('無採購作業權限', 403);
    $quoteId = pint('quote_id');
    $q = $db->prepare("SELECT q.*, r.status, r.req_no FROM purchase_quote q JOIN purchase_request r ON r.req_id=q.req_id WHERE q.quote_id=?");
    $q->execute([$quoteId]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if (!$row) jerr('找不到這筆詢價');
    if (!in_array($row['status'], ['quoting', 'submitted', 'rejected'], true)) jerr('送簽後不可刪除詢價紀錄');
    foreach ($db->query("SELECT * FROM purchase_attachment WHERE quote_id=" . (int)$quoteId)->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $fp = purchase_att_path($db, $a, (string)$row['req_no']); if (is_file($fp)) @unlink($fp);
    }
    $db->beginTransaction();
    $db->prepare("DELETE FROM purchase_attachment WHERE quote_id=?")->execute([$quoteId]);
    $db->prepare("DELETE FROM purchase_quote_item WHERE quote_id=?")->execute([$quoteId]);
    $db->prepare("DELETE FROM purchase_quote WHERE quote_id=?")->execute([$quoteId]);
    $left = $db->prepare("SELECT COUNT(*) FROM purchase_quote WHERE req_id=?"); $left->execute([(int)$row['req_id']]);
    if ((int)$left->fetchColumn() === 0 && $row['status'] === 'quoting')
        $db->prepare("UPDATE purchase_request SET status='submitted' WHERE req_id=?")->execute([(int)$row['req_id']]);
    $db->commit();
    jout([]);
}

/** 詢價送簽：所有品項都至少有一筆報價才能送；金額超過門檻才需要最高主管簽核（由主管逐項挑採用哪一家），否則直接採用最便宜的 */
case 'quote_send': {
    if (!$perms['canBuy']) jerr('無採購作業權限', 403);
    $reqId = pint('req_id');
    $req = purchase_load_req($db, $reqId);
    if ($req['status'] !== 'quoting') jerr('此單目前不是詢價中，無法送簽');
    $items = $db->prepare("SELECT pr_item_id, item_name FROM purchase_request_item WHERE req_id=? ORDER BY sort_order, pr_item_id");
    $items->execute([$reqId]);
    $cheap = purchase_quote_cheapest($db, $reqId);
    $miss = [];
    foreach ($items->fetchAll(PDO::FETCH_ASSOC) as $it) if (!isset($cheap[(int)$it['pr_item_id']])) $miss[] = $it['item_name'];
    if ($miss) jerr('以下品項還沒有任何報價，請先詢價或把該項拆出：' . implode('、', $miss));
    // 以「每項取最便宜」估算含稅總額，判斷要不要送簽
    $est = 0.0;
    foreach ($cheap as $iid => $qid) {
        $r = $db->prepare("SELECT qi.amount, q.tax_type FROM purchase_quote_item qi JOIN purchase_quote q ON q.quote_id=qi.quote_id WHERE qi.quote_id=? AND qi.pr_item_id=?");
        $r->execute([$qid, $iid]); $x = $r->fetch(PDO::FETCH_ASSOC);
        $est += (float)$x['amount'] * ($x['tax_type'] === 'taxable' ? 1.05 : 1);
    }
    [$l1, $l2] = purchase_thresholds($db);
    $auto = purchase_is_auto_purpose($db, $req, $reqId);
    // 管理員設定：threshold＝只有超過門檻的單才給最高主管簽核（預設）／all＝每張都給最高主管簽核／
    // notify＝超過門檻的照簽，不需簽核的單據僅通知最高主管（不用他簽）
    $topMode = purchase_setting($db, 'purchase_top_mode', 'threshold');
    $needSign = !$auto && ($topMode === 'all' || purchase_need_levels($est, $l1, $l2) > 0);
    $db->beginTransaction();
    if (!$needSign) {
        $ap = purchase_apply_adoption($db, $reqId, $cheap, $uid);
        $db->commit();
        $note = $ap['split'] ? '（不同廠商已拆成：' . implode('、', $ap['split']) . '）' : '';
        if (!$auto) purchase_notify($db, [(int)$req['requester_id']], 'PURCHASE_RESULT', $reqId, '採購申請已詢價：' . $req['req_no'],
            '已完成詢價，金額未達簽核門檻，採購可直接下單。' . $note, 'read', $uid);
        if (!$auto && $topMode === 'notify') {
            purchase_notify($db, purchase_level_signers($db, $req, 2), 'PURCHASE_RESULT', $reqId, '採購單免簽核（通知）：' . $req['req_no'],
                $uname . ' 已完成 ' . $req['req_no'] . ' 的詢價，含稅約 ' . number_format($est, 2) . ' 元，未達簽核門檻，已直接採用最便宜的報價。' . $note, 'read', $uid);
        }
        jout(['status' => 'approved', 'split' => $ap['split'], 'need_sign' => 0]);
    }
    $db->prepare("UPDATE purchase_request SET status='quoted', need_levels=1, level_done=0, quoted_at=NOW(), Modified_By=? WHERE req_id=?")->execute([$uid, $reqId]);
    $db->commit();
    eg_approval_submit($db, 'purchase', $reqId, 'L1', $uid, $uname);
    $req = purchase_load_req($db, $reqId);
    purchase_notify($db, purchase_level_signers($db, $req, 2), 'PURCHASE_APPROVAL', $reqId, '採購詢價待最高主管簽核：' . $req['req_no'],
        $uname . ' 已完成 ' . $req['req_no'] . ' 的詢價（共 ' . $db->query("SELECT COUNT(*) FROM purchase_quote WHERE req_id=" . (int)$reqId)->fetchColumn() . ' 家），請挑選採用的廠商。', 'sign', $uid);
    jout(['status' => 'quoted', 'need_sign' => 1]);
}

/** 簽核 */
case 'sign': {
    $reqId    = pint('req_id');
    $decision = pv('decision');
    $note     = pv('note');
    $itemNotes = pjson('item_notes');
    $adoptIn   = pjson('adopt');   // 詢價簽核：{pr_item_id: quote_id} 最高主管逐項挑的採用報價   // [{pr_item_id, note}] 針對某一品項的備註
    $skipTop  = pint('skip_top') ? 1 : 0;   // 主管核准時順便設定「不須給最高主管簽核」
    if (!in_array($decision, ['approved', 'rejected'], true)) jerr('決策值不正確');
    $req = purchase_load_req($db, $reqId);
    if (!purchase_can_sign($db, $req, $uid, $perms)) jerr('目前不是您的簽核關卡', 403);
    if ($decision === 'rejected' && $note === '') jerr('駁回必須填寫原因');
    $pre   = in_array($req['status'], ['pending_sup', 'pending_top'], true);   // 申請後的簽核
    $level = $pre ? ($req['status'] === 'pending_sup' ? 1 : 2) : (int)$req['level_done'] + 1;
    $lvKey = ($pre ? 'S' : 'L') . $level;

    $db->beginTransaction();
    $ar = eg_approval_latest($db, 'purchase', $reqId, $lvKey);
    if ($ar && $ar['status'] === 'pending') {
        eg_approval_decide($db, (int)$ar['id'], $uid, $uname, $decision, $note ?: null);
    } else {
        $db->prepare("INSERT INTO approval_record (module, entity_id, level, status, submitted_by, submitted_by_name,
                      submitted_at, approver_id, approver_name, note, decided_at)
                      VALUES ('purchase',?,?,?,?,?,NOW(),?,?,?,NOW())")
           ->execute([$reqId, $lvKey, $decision, (int)$req['requester_id'], (string)$req['requester_name'],
                      $uid, $uname, $note ?: null]);
    }
    // 逐項備註：品項必須屬於這張單；同一人同一關再送一次就覆蓋他先前寫的
    foreach ($itemNotes as $in) {
        $iid = (int)($in['pr_item_id'] ?? 0); $txt = trim((string)($in['note'] ?? ''));
        $chk = $db->prepare("SELECT 1 FROM purchase_request_item WHERE pr_item_id=? AND req_id=?");
        $chk->execute([$iid, $reqId]);
        if (!$iid || !$chk->fetchColumn()) continue;
        $db->prepare("DELETE FROM purchase_sign_note WHERE req_id=? AND pr_item_id=? AND user_id=? AND level_key=?")
           ->execute([$reqId, $iid, $uid, $lvKey]);
        if ($txt !== '') $db->prepare("INSERT INTO purchase_sign_note (req_id, pr_item_id, level_key, user_id, user_name, note) VALUES (?,?,?,?,?,?)")
                           ->execute([$reqId, $iid, $lvKey, $uid, $uname, mb_substr($txt, 0, 500)]);
    }
    $waivedNow = false;
    if ($decision === 'rejected') {
        $db->prepare("UPDATE purchase_request SET status='rejected', pre_reject=?, reject_reason=?, Modified_By=? WHERE req_id=?")
           ->execute([$pre ? 1 : 0, $note, $uid, $reqId]);
        $newStatus = 'rejected';
    } elseif ($pre) {
        if ($level === 1 && $skipTop && empty($req['top_waived_by'])) {
            $db->prepare("UPDATE purchase_request SET top_waived_by=?, top_waived_name=?, top_waived_at=NOW() WHERE req_id=?")
               ->execute([$uid, $uname, $reqId]);
            $req['top_waived_by'] = $uid; $waivedNow = true;
        }
        if ($level === 2 || !empty($req['top_waived_by'])) {
            $db->prepare("UPDATE purchase_request SET status='submitted', level_done=?, approved_at=NOW(), Modified_By=? WHERE req_id=?")
               ->execute([$level, $uid, $reqId]);
            $newStatus = 'submitted';
        } else {
            $db->prepare("UPDATE purchase_request SET status='pending_top', level_done=1, Modified_By=? WHERE req_id=?")->execute([$uid, $reqId]);
            $newStatus = 'pending_top';
        }
    } elseif ($level >= (int)$req['need_levels']) {
        $db->prepare("UPDATE purchase_request SET status='approved', level_done=?, approved_at=NOW(), Modified_By=? WHERE req_id=?")
           ->execute([$level, $uid, $reqId]);
        $newStatus = 'approved';
        // 有詢價紀錄：依主管挑的採用報價帶回品項；沒挑的項目預設採最便宜的。不同廠商自動拆單
        $cnt = $db->prepare("SELECT COUNT(*) FROM purchase_quote WHERE req_id=?"); $cnt->execute([$reqId]);
        if ((int)$cnt->fetchColumn() > 0) {
            // 逐項特殊決定：-1＝退回重新詢價、-2＝不採購（僅該品項只有一家報價時可選）
            $special = [];
            foreach ($adoptIn as $iid => $pk) if ((int)$pk < 0) $special[(int)$iid] = (int)$pk;
            $cheapMap = purchase_quote_cheapest($db, $reqId);
            foreach ($special as $iid => $pk) {
                if (!isset($cheapMap[$iid])) { $db->rollBack(); jerr('品項不屬於這張單或沒有報價'); }
                if ($pk === -2) {
                    $oc = $db->prepare("SELECT COUNT(*) FROM purchase_quote_item WHERE pr_item_id=?"); $oc->execute([$iid]);
                    if ((int)$oc->fetchColumn() > 1) { $db->rollBack(); jerr('有多家報價的品項請挑一家，或選退回重新詢價'); }
                } elseif ($pk !== -1) { $db->rollBack(); jerr('決定值不正確'); }
            }
            $reqIt = array_keys(array_filter($special, fn($v) => $v === -1));
            $noIt  = array_keys(array_filter($special, fn($v) => $v === -2));
            $allCnt = $db->prepare("SELECT COUNT(*) FROM purchase_request_item WHERE req_id=?"); $allCnt->execute([$reqId]);
            $allCnt = (int)$allCnt->fetchColumn();
            $partMsg = [];
            if (count($special) >= $allCnt) {
                // 全部都沒有採用：本單直接回到待詢價，或整張不採購
                if ($noIt) { $partMsg[] = '不採購：' . purchase_split_items($db, $reqId, $noIt, 'canceled', $uid, '最高主管決定不採購'); }
                if ($reqIt) {
                    $db->prepare("DELETE FROM purchase_quote_item WHERE pr_item_id IN (" . implode(',', array_map('intval', $reqIt)) . ")")->execute();
                    $db->prepare("UPDATE purchase_request SET status='submitted', need_levels=0, level_done=0, reject_reason=NULL, Modified_By=? WHERE req_id=?")->execute([$uid, $reqId]);
                    $newStatus = 'submitted'; $requoteOnly = true;
                } else {
                    $db->prepare("UPDATE purchase_request SET status='canceled', reject_reason='最高主管決定不採購', Modified_By=? WHERE req_id=?")->execute([$uid, $reqId]);
                    $newStatus = 'canceled';
                }
                $special = null;
            } else {
                if ($reqIt) $partMsg[] = '退回重新詢價：' . purchase_split_items($db, $reqId, $reqIt, 'submitted', $uid);
                if ($noIt)  $partMsg[] = '不採購：' . purchase_split_items($db, $reqId, $noIt, 'canceled', $uid, '最高主管決定不採購');
                $cheapMap = purchase_quote_cheapest($db, $reqId);
            }
            if ($special === null) $cheapMap = [];
            $final = [];
            foreach ($cheapMap as $iid => $cq) {
                $pick = (int)($adoptIn[$iid] ?? $adoptIn[(string)$iid] ?? 0);
                if ($pick > 0) {
                    $ck = $db->prepare("SELECT 1 FROM purchase_quote_item WHERE quote_id=? AND pr_item_id=?"); $ck->execute([$pick, $iid]);
                    if (!$ck->fetchColumn()) { $db->rollBack(); jerr('所選的報價不包含該品項'); }
                    $final[$iid] = $pick;
                } else $final[$iid] = $cq;
            }
            if ($final) $adoptRes = purchase_apply_adoption($db, $reqId, $final, $uid);
            if ($partMsg) $adoptRes['split'] = array_merge($adoptRes['split'] ?? [], $partMsg);
        }
    } else {
        $db->prepare("UPDATE purchase_request SET level_done=?, Modified_By=? WHERE req_id=?")->execute([$level, $uid, $reqId]);
        $newStatus = 'quoted';
    }
    $db->commit();

    purchase_close_sign_notice($db, $reqId, $uid);
    $req2 = purchase_load_req($db, $reqId);
    if ($newStatus === 'pending_top') {
        eg_approval_submit($db, 'purchase', $reqId, 'S2', (int)$req['requester_id'], (string)$req['requester_name']);
        purchase_notify($db, purchase_level_signers($db, $req2, 2), 'PURCHASE_APPROVAL', $reqId,
            '採購申請待最高主管簽核：' . $req['req_no'],
            $uname . ' 已核准 ' . $req['req_no'] . '（' . ($req['title'] ?? '') . '），請最高主管簽核。', 'sign', $uid);
    } elseif ($newStatus === 'quoted') {
        $signers = purchase_level_signers($db, $req2, $level + 1);
        purchase_notify($db, $signers, 'PURCHASE_APPROVAL', $reqId, '採購單待簽核(第2關)：' . $req['req_no'],
            $uname . ' 已核准第1關，含稅總額 ' . number_format((float)$req['grand_total'], 2) . ' 元，請簽核。', 'sign', $uid);
    } else {
        $ok = in_array($newStatus, ['approved', 'submitted'], true);
        $title = $ok ? ($pre ? '採購申請已簽核完成：' : '採購單已核准：') . $req['req_no'] : '採購單被駁回：' . $req['req_no'];
        $body  = $ok ? $uname . ' 已核准 ' . $req['req_no'] . ($pre ? '，已通知採購詢價。' : '，採購可下單。')
                       . ($waivedNow ? '（已設定不須最高主管簽核）' : '') . ($note ? '（意見：' . $note . '）' : '')
                     : $uname . ' 駁回 ' . $req['req_no'] . '，原因：' . $note . ($pre ? '。請修改後重新送出。' : '');
        if (!$pre && !empty($requoteOnly)) { $title = '採購單退回重新詢價：' . $req['req_no']; $body = $uname . ' 要求 ' . $req['req_no'] . ' 重新詢價。' . ($note ? '（意見：' . $note . '）' : ''); }
        elseif (!$pre && $newStatus === 'canceled') { $title = '採購單不採購：' . $req['req_no']; $body = $uname . ' 決定 ' . $req['req_no'] . ' 不採購。' . ($note ? '（意見：' . $note . '）' : ''); }
        $targets = $pre ? [(int)$req['requester_id']] : array_merge([(int)$req['requester_id']], $req['buyer_id'] ? [(int)$req['buyer_id']] : []);
        purchase_notify($db, $targets, 'PURCHASE_RESULT', $reqId, $title, $body, 'read', $uid);
        if ($pre && $newStatus === 'submitted') purchase_notify_approved($db, $req2, $uid);
    }
    jout(['status' => $newStatus, 'split' => $adoptRes['split'] ?? []]);
}

/** 設定「不須給最高主管簽核」（申請人主管或採購管理員；留下是誰、什麼時候設定的） */
case 'waive_top': {
    $reqId = pint('req_id');
    $req = purchase_load_req($db, $reqId);
    if (!purchase_can_waive_top($db, $req, $uid, $perms)) jerr('目前無法設定免最高主管簽核（僅申請人主管或採購管理員，且簽核尚未完成）', 403);
    $db->beginTransaction();
    $db->prepare("UPDATE purchase_request SET top_waived_by=?, top_waived_name=?, top_waived_at=NOW(), Modified_By=? WHERE req_id=?")
       ->execute([$uid, $uname, $uid, $reqId]);
    $newStatus = $req['status'];
    if ($req['status'] === 'pending_top') {   // 已輪到最高主管：不用他簽了，直接視為簽核完成
        $db->prepare("UPDATE purchase_request SET status='submitted', approved_at=NOW() WHERE req_id=?")->execute([$reqId]);
        $newStatus = 'submitted';
    }
    if ($newStatus === 'submitted') {   // 輪到最高主管時留下的待簽紀錄一併結案，註明是免簽
        $db->prepare("UPDATE approval_record SET status='approved', approver_id=?, approver_name=?, decided_at=NOW(),
                      note=? WHERE module='purchase' AND entity_id=? AND level='S2' AND status='pending'")
           ->execute([$uid, $uname, '免最高主管簽核（由 ' . $uname . ' 設定）', $reqId]);
    }
    $db->commit();
    if ($newStatus === 'submitted') {
        purchase_close_sign_notice($db, $reqId, $uid);
        $req2 = purchase_load_req($db, $reqId);
        purchase_notify($db, [(int)$req['requester_id']], 'PURCHASE_RESULT', $reqId,
            '採購申請已簽核完成：' . $req['req_no'], $uname . ' 設定 ' . $req['req_no'] . ' 不須最高主管簽核，已通知採購詢價。', 'read', $uid);
        purchase_notify_approved($db, $req2, $uid);
    }
    jout(['status' => $newStatus]);
}

/** 下單 */
case 'mark_ordered': {
    if (!$perms['canBuy']) jerr('無採購作業權限', 403);
    $reqId = pint('req_id');
    $req = purchase_load_req($db, $reqId);
    if ($req['status'] !== 'approved') jerr('此單尚未核准或已下單');
    // 下訂日期（不填＝今天）；預計到貨可直接填日期，或填「幾天後到貨」由下訂日往後推（都可不填）
    $orderDate = pdate('order_date') ?: (string)$db->query("SELECT CURDATE()")->fetchColumn();
    $expected = pdate('expected_date');
    $lead = pv('lead_days');
    if (!$expected && $lead !== '') {
        if (!ctype_digit($lead) || (int)$lead > 3650) jerr('預計幾天後到貨請填 0～3650 的整數');
        $expected = (new DateTime($orderDate))->modify('+' . (int)$lead . ' day')->format('Y-m-d');
    }
    if ($expected && $expected < $orderDate) jerr('預計到貨日不可早於下訂日期');
    $db->beginTransaction();
    $db->prepare("UPDATE purchase_request SET status='ordered', ordered_at=NOW(), order_date=?, expected_date=COALESCE(?,expected_date),
                  Modified_By=? WHERE req_id=?")->execute([$orderDate, $expected, $uid, $reqId]);
    $db->commit();
    purchase_notify($db, [(int)$req['requester_id']], 'PURCHASE_RESULT', $reqId,
        '採購已下單：' . $req['req_no'], $uname . ' 已向 ' . ($req['vendor_name'] ?: '廠商') . ' 下單。', 'read', $uid);
    jout(['status' => 'ordered']);
}

/** 到貨：每筆明細三選一（入庫待領 / 直接交付請購人 / 不列管） */
case 'receive': {
    if (!$perms['canReceive']) jerr('無到貨入庫權限', 403);
    $reqId = pint('req_id');
    $req = purchase_load_req($db, $reqId);
    $replaceKey = pv('replace_key');   // 修改進貨：同一批（登錄時間＋登錄人）先沖回再重寫，整個在同一個交易裡
    if (!in_array($req['status'], $replaceKey !== '' ? ['approved', 'ordered', 'partial', 'received'] : ['approved', 'ordered', 'partial'], true)) jerr('此單尚未核准，不可收貨');
    if ($replaceKey !== '' && purchase_acc_locked($db, $reqId)) jerr('這張單已進入對帳並鎖帳，不可修改進貨；請會計先解鎖該月對帳');
    $lines = pjson('lines');   // [{pr_item_id, qty, receive_mode, location_id, receiver_id, remark}]
    // 保養／維修的細項（到貨時才知道實際做了什麼、換了什麼）：[{item_name, spec_text, qty, unit_price, remark}]
    $extras = [];
    foreach (pjson('extra_items') as $x) {
        $xn = trim((string)($x['item_name'] ?? ''));
        if ($xn === '') continue;
        $xq = (float)($x['qty'] ?? 0);
        if (!($xq > 0)) jerr('細項「' . $xn . '」的數量要大於 0');
        $xp = ($x['unit_price'] ?? '') === '' ? null : (float)$x['unit_price'];
        if ($xp !== null && $xp < 0) jerr('細項「' . $xn . '」的單價不可為負');
        $extras[] = ['name' => mb_substr($xn, 0, 120), 'spec' => mb_substr(trim((string)($x['spec_text'] ?? '')), 0, 150) ?: null,
                     'qty' => $xq, 'price' => $xp, 'remark' => mb_substr(trim((string)($x['remark'] ?? '')), 0, 300) ?: null];
    }
    if (!$lines && !$extras) jerr('請至少填一筆到貨數量');
    $rcptDate = pdate('rcpt_date') ?: date('Y-m-d');
    // ERP 進貨單號（II＋民國年三碼＋MMDD＋流水三碼，不帶連字號）非必填；只存大寫、去空白與連字號，格式提醒由畫面負責，這裡不阻擋
    $erpNo = strtoupper(preg_replace('/[\s-]+/', '', pv('erp_rcpt_no')));
    if (mb_strlen($erpNo) > 20) jerr('ERP 進貨單號太長（最多 20 字）');
    $erpNo = $erpNo !== '' ? $erpNo : null;
    $allowedLocs = purchase_recv_loc_ids($db);   // 管理員限定的入庫儲位（空＝不限）
    // 進貨一定要綁定廠商 ID（應付對帳、付款沖帳都靠它歸戶，只存名稱字串日後對不起來）
    $vendIn = pv('vendor_id');
    $vendName = null;
    if ($vendIn !== '') {
        $vq = $db->prepare("SELECT maker_id FROM maker_list WHERE maker_id_no=? AND status <> 'X'");
        $vq->execute([$vendIn]);
        $vendName = $vq->fetchColumn();
        if ($vendName === false) jerr('找不到該廠商（可能已停用），請重新搜尋並點選');
    } elseif (trim((string)$req['vendor_id']) === '') {
        jerr('請先綁定廠商：輸入廠商名稱或編號搜尋後，從清單點選');
    }
    // 車輛保養的里程數（非必填，方便日後查紀錄）；單頭或任一品項用途是車輛才記
    $mil = pv('vehicle_mileage');
    if ($mil !== '' && (!ctype_digit($mil) || (int)$mil > 9999999)) jerr('里程數請填 0～9999999 的整數（公里）');

    $db->beginTransaction();
    if ($replaceKey !== '') {
        $oldQ = $db->prepare("SELECT * FROM purchase_receipt WHERE req_id=? AND CONCAT(Created_At,'|',Created_By)=? ORDER BY rcpt_id DESC");
        $oldQ->execute([$reqId, $replaceKey]);
        $olds = $oldQ->fetchAll(PDO::FETCH_ASSOC);
        if (!$olds) { $db->rollBack(); jerr('找不到要修改的進貨（可能已被修改或撤銷），請重新整理'); }
        try { foreach ($olds as $o) purchase_receipt_reverse($db, $o, $req, $uid); }
        catch (Throwable $e) { $db->rollBack(); jerr($e->getMessage()); }
    }
    // 同一張單可分多張進貨單、各自不同廠商：這次進貨的廠商記在每筆到貨上；單頭廠商只在還沒有時才補（不覆蓋詢價時定的廠商）
    $reqV = $req;
    if ($vendName !== null) {   // 名稱一律由主檔重建，不採信前端送來的字串
        if (trim((string)$req['vendor_id']) === '') {
            $db->prepare("UPDATE purchase_request SET vendor_id=?, vendor_name=? WHERE req_id=?")->execute([$vendIn, $vendName, $reqId]);
        }
        $reqV['vendor_id'] = $vendIn; $reqV['vendor_name'] = $vendName;
    }
    $rcVendId = $reqV['vendor_id'] ?: null; $rcVendName = $reqV['vendor_name'] ?: null;
    $priceTouched = false;
    if ($mil !== '') {
        $isVeh = !empty($req['purpose_vehicle_id']);
        if (!$isVeh) {
            $vq = $db->prepare("SELECT 1 FROM purchase_request_item WHERE req_id=? AND purpose_vehicle_id IS NOT NULL LIMIT 1");
            $vq->execute([$reqId]);
            $isVeh = (bool)$vq->fetchColumn();
        }
        if ($isVeh) {
            $db->prepare("UPDATE purchase_request SET vehicle_mileage=?, vehicle_mileage_date=? WHERE req_id=?")
               ->execute([(int)$mil, $rcptDate, $reqId]);
        }
    }
    $got = $db->prepare("SELECT * FROM purchase_request_item WHERE pr_item_id=? AND req_id=?");
    $insR = $db->prepare("INSERT INTO purchase_receipt (req_id, pr_item_id, rcpt_date, qty, receive_mode, location_id,
                          stock_item_id, txn_in_id, txn_out_id, receiver_id, receiver_name, remark, Created_By,
                          vendor_id, vendor_name, erp_rcpt_no)
                          VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
    $done = 0;
    foreach ($lines as $ln) {
        $qty = (float)($ln['qty'] ?? 0);
        if ($qty <= 0) continue;
        $got->execute([(int)($ln['pr_item_id'] ?? 0), $reqId]);
        $item = $got->fetch(PDO::FETCH_ASSOC);
        if (!$item) continue;
        // 未到量以「採購實際數量」為基準（採購沒改就是申請數量）
        $target = ($item['buy_qty'] === null || $item['buy_qty'] === '')
                ? (float)$item['qty_requested'] : (float)$item['buy_qty'];
        $left = $target - (float)$item['qty_received'];
        if ($qty > $left + 0.0001) { $db->rollBack(); jerr($item['item_name'] . ' 到貨量超過未到量（剩 ' . rtrim(rtrim(number_format($left, 4, '.', ''), '0'), '.') . '）'); }

        $mode = (string)($ln['receive_mode'] ?? $item['receive_mode']);
        if (!in_array($mode, array_keys(PURCHASE_RECEIVE_MODES), true)) $mode = (string)$item['receive_mode'];
        $locId = (int)($ln['location_id'] ?? 0) ?: ($item['location_id'] !== null ? (int)$item['location_id'] : null);
        $stockItemId = null; $txnIn = null; $txnOut = null;
        $receiverId = (int)($ln['receiver_id'] ?? 0) ?: null;
        $receiverName = null;

        // 到貨時可一併補／改單價（未稅）；金額由後端重算
        if (($ln['unit_price'] ?? '') !== '' && is_numeric($ln['unit_price'])) {
            $np = (float)$ln['unit_price'];
            if ($np < 0) { $db->rollBack(); jerr($item['item_name'] . ' 的單價不可為負'); }
            if ($item['unit_price'] === null || abs((float)$item['unit_price'] - $np) > 0.00001) {
                $db->prepare("UPDATE purchase_request_item SET unit_price=?, amount=ROUND(COALESCE(buy_qty, qty_requested) * ?, 2) WHERE pr_item_id=?")
                   ->execute([$np, $np, (int)$item['pr_item_id']]);
                $item['unit_price'] = $np; $priceTouched = true;
            }
        }
        // 沒有採購料號的品項入庫：由到貨處理選「品項種類」（不建料號）
        $catIn = (int)($ln['stock_category_id'] ?? 0);
        if ($catIn > 0) {
            $item['stock_category_id'] = $catIn;
            $db->prepare("UPDATE purchase_request_item SET stock_category_id=? WHERE pr_item_id=?")->execute([$catIn, (int)$item['pr_item_id']]);
        }
        if ($mode === 'stock' && $allowedLocs && $locId && !in_array($locId, $allowedLocs, true)) {
            $db->rollBack(); jerr($item['item_name'] . '：這個儲位不在管理員開放的入庫儲位內，請重新選擇');
        }

        // 入庫待領一定要有儲位；直接交付沒選儲位就只記到貨與交付對象，不動庫存
        if ($mode === 'stock' || ($mode === 'direct' && $locId)) {
            try {
                $stockItemId = purchase_find_or_create_stock_item($db, $item, $reqV, $locId, $uid);
            } catch (Throwable $e) { $db->rollBack(); jerr($item['item_name'] . '：' . $e->getMessage()); }
            $locName = '';
            if ($locId) {
                $lq = $db->prepare("SELECT location_code FROM stock_locations WHERE location_id=?");
                $lq->execute([$locId]);
                $locName = (string)($lq->fetchColumn() ?: '');
            }
            $txnIn = purchase_write_txn($db, $stockItemId, 'in', $qty, $locId, [
                'location_name' => $locName, 'unit_cost' => $item['unit_price'], 'txn_date' => $rcptDate,
                'remark' => '採購入庫 ' . $req['req_no'] . ($rcVendName ? '／' . $rcVendName : '') . ($erpNo ? '／' . $erpNo : ''),
            ], $uid);
            if ($mode === 'direct') {
                if (!$receiverId) $receiverId = (int)$req['requester_id'];
                $nq = $db->prepare("SELECT user_cname FROM user WHERE id=?");
                $nq->execute([$receiverId]);
                $receiverName = (string)($nq->fetchColumn() ?: '');
                $txnOut = purchase_write_txn($db, $stockItemId, 'out', $qty, $locId, [
                    'location_name' => $locName, 'unit_cost' => $item['unit_price'], 'txn_date' => $rcptDate,
                    'remark' => '採購到貨直接交付 ' . $req['req_no'] . '／' . $receiverName,
                    'out_dept_id' => $req['dept_id'], 'out_user_id' => $receiverId,
                ], $uid);
            }
        }

        $insR->execute([$reqId, (int)$item['pr_item_id'], $rcptDate, $qty, $mode, $locId, $stockItemId,
                        $txnIn, $txnOut, $receiverId, $receiverName, trim((string)($ln['remark'] ?? '')) ?: null, $uid,
                        $rcVendId, $rcVendName, $erpNo]);
        $db->prepare("UPDATE purchase_request_item SET qty_received=qty_received+?, receive_mode=?,
                      location_id=COALESCE(?,location_id), stock_item_id=COALESCE(?,stock_item_id) WHERE pr_item_id=?")
           ->execute([$qty, $mode, $locId, $stockItemId, (int)$item['pr_item_id']]);
        $done++;
    }
    $extraDone = 0;
    if ($extras) {
        // 只有用途是公司車輛／設備維修保養的單，才能在到貨時加細項
        $maintCodes = [];   // 綁車輛／設備的用途代碼（由用途設定決定，不寫死）
        foreach (purchase_purpose_rows($db) as $pc => $pr) if (in_array($pr['bind_kind'], ['vehicle', 'equip'], true)) $maintCodes[] = $pc;
        $isMaint = in_array(strtoupper((string)$req['purpose_type']), $maintCodes, true);
        if (!$isMaint && $maintCodes) {
            $mq = $db->prepare("SELECT 1 FROM purchase_request_item WHERE req_id=? AND purpose_type IN (" . implode(',', array_fill(0, count($maintCodes), '?')) . ") LIMIT 1");
            $mq->execute(array_merge([$reqId], $maintCodes));
            $isMaint = (bool)$mq->fetchColumn();
        }
        if (!$isMaint) { $db->rollBack(); jerr('只有公司車輛或設備維修保養的單，才能在到貨時新增細項'); }
        $sortMax = (int)$db->query("SELECT COALESCE(MAX(sort_order),0) FROM purchase_request_item WHERE req_id=" . (int)$reqId)->fetchColumn();
        $insX = $db->prepare("INSERT INTO purchase_request_item (req_id, item_name, spec_text, qty_requested, qty_received, unit_price, amount,
                              receive_mode, remark, is_urgent, sort_order, added_at_receive)
                              VALUES (?,?,?,?,?,?,?, 'service', ?, 0, ?, 1)");
        foreach ($extras as $x) {
            $insX->execute([$reqId, $x['name'], $x['spec'], $x['qty'], $x['qty'], $x['price'],
                            $x['price'] === null ? null : round($x['qty'] * $x['price'], 2), $x['remark'], ++$sortMax]);
            $newId = (int)$db->lastInsertId();
            $insR->execute([$reqId, $newId, $rcptDate, $x['qty'], 'service', null, null, null, null, null, null, $x['remark'], $uid,
                            $rcVendId, $rcVendName, $erpNo]);
            $extraDone++;
        }
    }
    // 金額重算（細項、改單價、調整含稅總額任一發生）
    $finalIn = pv('grand_total_final');
    if ($replaceKey !== '' || $extras || $priceTouched || ($finalIn !== '' && is_numeric($finalIn))) {
        $taxT = (string)($req['tax_type'] ?: 'taxable');
        if ($finalIn !== '' && is_numeric($finalIn)) {
            // 含稅總額人工調整：存「與系統算出的差額」，之後單價再變動仍保留這個差額
            $db->prepare("UPDATE purchase_request SET total_adjust=0 WHERE req_id=?")->execute([$reqId]);
            $base = purchase_calc_totals($db, $reqId, $taxT);
            $adj = round((float)$finalIn - $base['grand_total'], 2);
            if (abs($adj) > 50) { $db->rollBack(); jerr('含稅總額與系統算出的金額差 ' . number_format($adj, 2) . ' 元，調整範圍上限 ±50 元（四捨五入／捨去用）'); }
            $db->prepare("UPDATE purchase_request SET total_adjust=? WHERE req_id=?")->execute([$adj, $reqId]);
        }
        $tt = purchase_calc_totals($db, $reqId, $taxT);
        // 已核准並下單／到貨後的金額更正，不再回頭檢查簽核層級（實際進貨金額以廠商為準）
        $db->prepare("UPDATE purchase_request SET tax_type=?, subtotal=?, tax_amount=?, grand_total=? WHERE req_id=?")
           ->execute([$taxT, $tt['subtotal'], $tt['tax_amount'], $tt['grand_total'], $reqId]);
    }
    if (!$done && !$extraDone) { $db->rollBack(); jerr('沒有有效的到貨數量'); }
    $status = purchase_refresh_status($db, $reqId, $uid);
    $db->commit();

    purchase_notify($db, [(int)$req['requester_id']], 'PURCHASE_RESULT', $reqId,
        ($status === 'received' ? '採購已全數到貨：' : '採購部分到貨：') . $req['req_no'],
        $uname . ' 登錄了 ' . $req['req_no'] . ' 的到貨。', 'read', $uid);
    jout(['status' => $status]);
}

/** 進貨後更正金額（各品項單價、含稅總額調整）——對帳鎖帳前都可改 */
case 'adjust_amounts': {
    if (!$perms['canReceive'] && !$perms['canBuy'] && !$perms['canAdmin']) jerr('無修改權限', 403);
    $reqId = pint('req_id');
    $req = purchase_load_req($db, $reqId);
    if (!in_array($req['status'], ['approved', 'ordered', 'partial', 'received'], true)) jerr('此單目前狀態不可修改金額');
    if (purchase_acc_locked($db, $reqId)) jerr('這張單已進入對帳並鎖帳，不可修改；請會計先解鎖該月對帳');
    $db->beginTransaction();
    $upd = $db->prepare("UPDATE purchase_request_item SET unit_price=?, amount=ROUND(COALESCE(buy_qty, qty_requested) * ?, 2)
                         WHERE pr_item_id=? AND req_id=?");
    foreach (pjson('prices') as $p) {
        if (($p['unit_price'] ?? '') === '' || !is_numeric($p['unit_price']) || (float)$p['unit_price'] < 0) continue;
        $np = (float)$p['unit_price'];
        $upd->execute([$np, $np, (int)($p['pr_item_id'] ?? 0), $reqId]);
    }
    $updErp = $db->prepare("UPDATE purchase_receipt SET erp_rcpt_no=? WHERE rcpt_id=? AND req_id=?");
    foreach (pjson('erp') as $e) {   // ERP 進貨單號可更正（對帳鎖帳前）；只存大寫、去空白
        $no = strtoupper(preg_replace('/[\s-]+/', '', (string)($e['erp_rcpt_no'] ?? '')));
        if (mb_strlen($no) > 20) { $db->rollBack(); jerr('ERP 進貨單號太長（最多 20 字）'); }
        $updErp->execute([$no !== '' ? $no : null, (int)($e['rcpt_id'] ?? 0), $reqId]);
    }
    $taxT = (string)($req['tax_type'] ?: 'taxable');
    $db->prepare("UPDATE purchase_request SET total_adjust=0 WHERE req_id=?")->execute([$reqId]);
    $finalIn = pv('grand_total_final');
    if ($finalIn !== '' && is_numeric($finalIn)) {
        $base = purchase_calc_totals($db, $reqId, $taxT);
        $adj = round((float)$finalIn - $base['grand_total'], 2);
        if (abs($adj) > 50) { $db->rollBack(); jerr('含稅總額與系統算出的金額差 ' . number_format($adj, 2) . ' 元，調整範圍上限 ±50 元（四捨五入／捨去用）'); }
        $db->prepare("UPDATE purchase_request SET total_adjust=? WHERE req_id=?")->execute([$adj, $reqId]);
    }
    $tt = purchase_calc_totals($db, $reqId, $taxT);
    $db->prepare("UPDATE purchase_request SET subtotal=?, tax_amount=?, grand_total=?, Modified_By=? WHERE req_id=?")
       ->execute([$tt['subtotal'], $tt['tax_amount'], $tt['grand_total'], $uid, $reqId]);
    $db->commit();
    jout($tt);
}

/** 撤銷一筆到貨（對帳鎖帳前）：庫存異動反向沖回、已到量扣回，之後可重新登錄 */
case 'receipt_cancel': {
    if (!$perms['canReceive'] && !$perms['canAdmin']) jerr('無到貨入庫權限', 403);
    $rcId = pint('rcpt_id');
    $st = $db->prepare("SELECT * FROM purchase_receipt WHERE rcpt_id=?");
    $st->execute([$rcId]);
    $rc = $st->fetch(PDO::FETCH_ASSOC);
    if (!$rc) jerr('找不到這筆到貨');
    $req = purchase_load_req($db, (int)$rc['req_id']);
    if (purchase_acc_locked($db, (int)$rc['req_id'])) jerr('這張單已進入對帳並鎖帳，不可撤銷到貨；請會計先解鎖該月對帳');
    $db->beginTransaction();
    try {
        purchase_receipt_reverse($db, $rc, $req, $uid);
        $tt = purchase_calc_totals($db, (int)$rc['req_id'], (string)($req['tax_type'] ?: 'taxable'));
        $db->prepare("UPDATE purchase_request SET subtotal=?, tax_amount=?, grand_total=? WHERE req_id=?")
           ->execute([$tt['subtotal'], $tt['tax_amount'], $tt['grand_total'], (int)$rc['req_id']]);
        $status = purchase_refresh_status($db, (int)$rc['req_id'], $uid);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); jerr($e->getMessage()); }
    jout(['status' => $status]);
}

/** 記帳：發票／付款 */
case 'save_account': {
    if (!$perms['canBuy']) jerr('無採購作業權限', 403);
    $reqId = pint('req_id');
    $req = purchase_load_req($db, $reqId);
    require_once __DIR__ . '/../common/acc_purc_invoice_lib.php';
    // 發票號碼：大寫、2 碼英文＋8 碼數字，存成 AB12345678（不帶連字號，與會計應付對帳的廠商發票同一格式）；空白＝還沒有發票
    $inv = acc_purc_invoice_norm(pv('invoice_no'));
    if ($inv === null) jerr('發票號碼格式不正確：要是 2 碼英文加 8 碼數字，例如 AB12345678');
    $invDate = pdate('invoice_date');
    if ($inv !== '' && !$invDate) jerr('有發票號碼時請一併填發票日期（帳款月份要依發票日期判定）');
    $db->beginTransaction();
    // 付款狀態、付款日不在這裡改：付款以會計的付款沖帳為唯一真相（acc_purc_sync_pay_status 回寫）
    // 付款方式可在此指定（現金單也可能用轉帳）；沒送這個欄位＝不動
    $db->prepare("UPDATE purchase_request SET invoice_no=?, invoice_date=?, Modified_By=? WHERE req_id=?")
       ->execute([$inv ?: null, $invDate, $uid, $reqId]);
    if (array_key_exists('pay_method', $_POST)) {
        $pmv = mb_substr(trim((string)$_POST['pay_method']), 0, 40);
        $db->prepare("UPDATE purchase_request SET pay_method=? WHERE req_id=?")->execute([$pmv !== '' ? $pmv : null, $reqId]);
    }
    $db->commit();
    // 有發票就自動接進會計的應付對帳（鎖帳＋登錄廠商發票）；失敗不影響發票已存
    $acc = null;
    if ($inv !== '') {
        try { $acc = acc_purc_invoice_post($db, $reqId, ['id' => $uid, 'user_cname' => $uname]); }
        catch (Throwable $e) {
            error_log('acc_purc_invoice_post ' . $reqId . ': ' . $e->getMessage());
            $acc = ['posted' => false, 'warn' => true, 'voucher_url' => null,
                    'message' => '發票已儲存，但自動建立應付對帳時發生錯誤，請通知會計手動處理：' . $e->getMessage()];
        }
    }
    jout(['acc' => $acc]);
}

case 'close_req': {
    if (!$perms['canBuy']) jerr('無採購作業權限', 403);
    $reqId = pint('req_id');
    $db->beginTransaction();
    $db->prepare("UPDATE purchase_request SET status='closed', closed_at=NOW(), Modified_By=? WHERE req_id=? AND is_active=1")
       ->execute([$uid, $reqId]);
    $db->commit();
    jout(['status' => 'closed']);
}

/* ============================================================
 * 附件（新增單據未存檔即可上傳：temp → 存檔時轉正）
 * ============================================================ */
case 'att_upload': {
    if (!$perms['canApply']) jerr('無上傳權限', 403);
    $reqId = pint('req_id');
    $quoteIdUp = pint('quote_id');   // 有帶＝這是某一筆詢價的附件（估價單），簽核的最高主管可以點閱
    if ($quoteIdUp > 0) {
        if (!$perms['canBuy']) jerr('只有採購可上傳詢價附件', 403);
        $qc = $db->prepare("SELECT req_id FROM purchase_quote WHERE quote_id=?"); $qc->execute([$quoteIdUp]);
        $qr = (int)$qc->fetchColumn();
        if ($qr <= 0 || ($reqId > 0 && $qr !== $reqId)) jerr('找不到這筆詢價');
        $reqId = $qr;
    }
    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) jerr('上傳失敗');
    $orig = basename($_FILES['file']['name']);
    $ext  = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'pdf', 'xlsx', 'xls', 'docx', 'doc'], true)) {
        jerr('僅支援圖片／PDF／Office 檔');
    }
    if ((int)$_FILES['file']['size'] > 20 * 1024 * 1024) jerr('檔案不可超過 20MB');
    $attType = in_array(pv('att_type', 'other'), ['quote', 'invoice', 'receipt', 'delivery', 'other'], true) ? pv('att_type', 'other') : 'other';

    [$nas] = purchase_attach_dirs($db);
    $reqNo = '';
    if ($reqId > 0) {
        $st = $db->prepare("SELECT req_no FROM purchase_request WHERE req_id=? AND is_active=1");
        $st->execute([$reqId]);
        $reqNo = (string)($st->fetchColumn() ?: '');
        if ($reqNo === '') jerr('找不到採購單');
    }
    $sub = $reqNo !== '' ? $reqNo : '_temp';
    $dir = $nas . $sub;
    if (!is_dir($dir) && !@mkdir($dir, 0777, true)) jerr('無法建立附件目錄，請確認路徑設定：' . $dir);
    $fname = date('Ymd_His_') . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!move_uploaded_file($_FILES['file']['tmp_name'], $dir . DIRECTORY_SEPARATOR . $fname)) jerr('檔案寫入失敗');

    if ($reqId > 0) {
        $db->prepare("INSERT INTO purchase_attachment (req_id, user_id, att_type, file_name, original_name, file_size, status, quote_id)
                      VALUES (?,?,?,?,?,?, 'active', ?)")
           ->execute([$reqId, $uid, $quoteIdUp > 0 ? 'quote' : $attType, $fname, $orig, (int)$_FILES['file']['size'], $quoteIdUp > 0 ? $quoteIdUp : null]);
    } else {
        $db->prepare("INSERT INTO purchase_attachment (req_id, user_id, att_type, file_name, original_name, file_size, status, expire_at)
                      VALUES (0,?,?,?,?,?, 'temp', DATE_ADD(NOW(), INTERVAL 2 DAY))")
           ->execute([$uid, $attType, $fname, $orig, (int)$_FILES['file']['size']]);
    }
    $attId = (int)$db->lastInsertId();
    jout(['att_id' => $attId, 'file_name' => $fname, 'original_name' => $orig,
          'url' => purchase_att_url($db, ['att_id' => $attId])]);
}

/** 附件下載／預覽：一律經此端點串流，才擋得住未登入直連，也才讀得到 UNC 路徑 */
case 'att_download': {
    $attId = (int)($_GET['att_id'] ?? 0);
    $st = $db->prepare("SELECT * FROM purchase_attachment WHERE att_id=?");
    $st->execute([$attId]);
    $att = $st->fetch(PDO::FETCH_ASSOC);
    if (!$att) jerr('找不到附件', 404);

    // 看得到這張單的人才下載得到：全域檢閱者、單據申請人、或這個 temp 附件的上傳者
    $ok = $perms['canView'];
    if (!$ok && (int)$att['req_id'] > 0) {
        $st = $db->prepare("SELECT * FROM purchase_request WHERE req_id=?");
        $st->execute([(int)$att['req_id']]);
        $rq = $st->fetch(PDO::FETCH_ASSOC);
        $ok = $rq && ((int)$rq['requester_id'] === $uid || purchase_can_sign($db, $rq, $uid, $perms));   // 輪到我簽的單，附件也要點得開
    }
    if (!$ok) $ok = ((int)$att['user_id'] === $uid);
    if (!$ok) jerr('無權下載此附件', 403);

    $path = purchase_att_path($db, $att);
    $name = (string)($att['original_name'] ?: $att['file_name']);
    purchase_att_stream($path, $name, ($_GET['dl'] ?? '') !== '1');
}

case 'att_delete': {
    $attId = pint('att_id');
    $st = $db->prepare("SELECT a.*, r.req_no, r.requester_id FROM purchase_attachment a
                        LEFT JOIN purchase_request r ON r.req_id=a.req_id WHERE a.att_id=?");
    $st->execute([$attId]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if (!$a) jerr('找不到附件');
    $mine = ((int)$a['user_id'] === $uid);
    $ok = $a['status'] === 'temp' ? $mine : ($perms['canBuy'] || $perms['canAdmin'] || (int)$a['requester_id'] === $uid);
    if (!$ok) jerr('無刪除權限', 403);
    $fp = purchase_att_path($db, $a, (string)($a['req_no'] ?? ''));
    $db->prepare("DELETE FROM purchase_attachment WHERE att_id=?")->execute([$attId]);
    if (is_file($fp)) @unlink($fp);
    jout([]);
}

/**
 * 明細綁定採購料號（採購自己那一層 buy_spec_id；申請人填的 item_name/spec_text/spec_id 一律不動）
 *   mode=existing → 綁既有料號（spec_id）
 *   mode=new      → 建立新料號：類別＋（既有品項 or 新品項）＋規格屬性/說明＋料號（可自訂，留白＝自動編號）
 *   mode=clear    → 解除綁定（綁錯了要能改回來）
 *
 * 刻意「不替採購自動決定」：舊版只問類別就自動建品項＋自動配號，主檔於是長出一堆同名品項、
 * 料號沒人看過也沒人記得，之後根本找不到正確的採購料號（2026-07-30 使用者退回）。
 * 現在同類別同品名／同品項同規格／料號重複一律擋下，回傳既有那筆讓採購改去綁它。
 */
case 'bind_spec': {
    if (!$perms['canBuy']) jerr('無維護採購品主檔的權限', 403);
    $prItemId = pint('pr_item_id');
    $st = $db->prepare("SELECT * FROM purchase_request_item WHERE pr_item_id=?");
    $st->execute([$prItemId]);
    $item = $st->fetch(PDO::FETCH_ASSOC);
    if (!$item) jerr('找不到明細');
    $specId = pint('spec_id');
    $mode   = pv('mode', $specId > 0 ? 'existing' : 'new');

    if ($mode === 'clear') {
        $db->prepare("UPDATE purchase_request_item SET buy_spec_id=NULL WHERE pr_item_id=?")->execute([$prItemId]);
        jout(['cleared' => 1]);
    }

    $created = 0;
    if ($mode === 'new') {
        $itemId = pint('item_id');
        $catId  = pint('category_id');
        $unitId = pint('unit_id') ?: ((int)$item['unit_id'] ?: 0);
        if ($itemId > 0) {
            $iq = $db->prepare("SELECT item_id, category_id, item_name FROM purchase_item WHERE item_id=? AND is_active=1");
            $iq->execute([$itemId]);
            $pit = $iq->fetch(PDO::FETCH_ASSOC);
            if (!$pit) jerr('找不到品項（可能已停用）');
            $catId = (int)$pit['category_id'];
        } else {
            if ($catId <= 0) jerr('請選擇類別');
            $name = pv('item_name');
            if ($name === '') jerr('請輸入品名');
            // 同類別同品名＝就是同一種東西，不可再建一個（尺寸差異請放在規格）
            $chk = $db->prepare("SELECT item_id, item_code FROM purchase_item
                                 WHERE category_id=? AND item_name=? AND is_active=1 LIMIT 1");
            $chk->execute([$catId, $name]);
            if ($dup = $chk->fetch(PDO::FETCH_ASSOC)) {
                jout(['conflict' => 'item', 'item_id' => (int)$dup['item_id'],
                      'msg' => '這個類別已經有品名「' . $name . '」（品項編碼 ' . $dup['item_code'] .
                               '）。請改用「掛在既有品項」把新規格加在它下面，不要再建一個同名品項。']);
            }
        }

        $attrVals = pjson('attr_vals');
        $specText = pv('spec_text');
        if ($specText === '') $specText = purchase_build_spec_text($db, $catId, $attrVals);
        if ($specText === '') jerr('請填規格（沒有屬性欄位就直接寫規格說明，例：Ø5 長100 HSS）');

        // 同品項同規格＝同一個採購料號，直接叫他去綁既有那筆
        if ($itemId > 0) {
            $chk = $db->prepare("SELECT spec_id, spec_code FROM purchase_spec
                                 WHERE item_id=? AND spec_text=? AND is_active=1 LIMIT 1");
            $chk->execute([$itemId, $specText]);
            if ($dup = $chk->fetch(PDO::FETCH_ASSOC)) {
                jout(['conflict' => 'spec', 'spec_id' => (int)$dup['spec_id'], 'spec_code' => $dup['spec_code'],
                      'msg' => '這個品項底下已經有一樣的規格，採購料號 ' . $dup['spec_code'] . '。請直接綁定它。']);
            }
        }

        $code = pv('spec_code');
        if ($code !== '') {
            if (mb_strlen($code) > 40) jerr('採購料號最長 40 個字');
            $chk = $db->prepare("SELECT s.spec_id, s.spec_code, s.spec_text, i.item_name FROM purchase_spec s
                                 JOIN purchase_item i ON i.item_id=s.item_id WHERE s.spec_code=? LIMIT 1");
            $chk->execute([$code]);
            if ($dup = $chk->fetch(PDO::FETCH_ASSOC)) {
                jout(['conflict' => 'code', 'spec_id' => (int)$dup['spec_id'], 'spec_code' => $dup['spec_code'],
                      'msg' => '採購料號 ' . $code . ' 已經被「' . $dup['item_name'] . '／' . $dup['spec_text'] .
                               '」用掉了。請換一個號碼，或直接綁定那一筆。']);
            }
        }

        $db->beginTransaction();
        if ($itemId <= 0) {
            $icode = purchase_next_item_code($db, $catId);
            $db->prepare("INSERT INTO purchase_item (item_code, category_id, item_name, default_unit_id, Created_By)
                          VALUES (?,?,?,?,?)")
               ->execute([$icode, $catId, pv('item_name'), $unitId ?: null, $uid]);
            $itemId = (int)$db->lastInsertId();
        }
        if ($code === '') $code = purchase_next_spec_code($db, $itemId);
        $db->prepare("INSERT INTO purchase_spec (item_id, spec_code, spec_text, attr_json, unit_id, location_id, safety_qty, Created_By)
                      VALUES (?,?,?,?,?,?,?,?)")
           ->execute([$itemId, $code, $specText, $attrVals ? json_encode($attrVals, JSON_UNESCAPED_UNICODE) : null,
                      $unitId ?: null, pint('location_id') ?: null, pnum('safety_qty'), $uid]);
        $specId  = (int)$db->lastInsertId();
        $created = 1;
        $db->commit();
    }

    if ($specId <= 0) jerr('請選擇要綁定的採購料號');
    $sq = $db->prepare("SELECT s.spec_id, s.spec_code, s.spec_text, s.unit_id, i.item_name, i.category_id
                        FROM purchase_spec s JOIN purchase_item i ON i.item_id=s.item_id
                        WHERE s.spec_id=? AND s.is_active=1");
    $sq->execute([$specId]);
    $spec = $sq->fetch(PDO::FETCH_ASSOC);
    if (!$spec) jerr('找不到這筆採購料號（可能已停用）');
    // 只寫採購側欄位。申請人填的 item_name / spec_text / spec_id 一律不動
    // ——原本這裡直接覆寫，申請人的原始寫法會被抹掉，之後無從對照買到的是不是他要的東西
    $db->prepare("UPDATE purchase_request_item
                  SET buy_spec_id=?, buy_item_name=?, buy_spec_text=?, buy_unit_id=COALESCE(buy_unit_id,?)
                  WHERE pr_item_id=?")
       ->execute([$specId, $spec['item_name'], $spec['spec_text'],
                  $spec['unit_id'] !== null ? (int)$spec['unit_id'] : null, $prItemId]);
    jout(['spec_id' => $specId, 'spec_code' => $spec['spec_code'], 'created' => $created]);
}

default:
    jerr('未知的 action：' . $action, 404);
}
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    jerr($e->getMessage(), 500);
}
