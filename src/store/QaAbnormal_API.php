<?php
/**
 * QaAbnormal_API.php — 品質異常處理單（2-QA-01-01）新版表單／清單／設定的資料介面
 * 建立：2026-09-18
 *
 * 分工（刻意不與舊的 store_QA_Abnormal_API.php 混在一起）：
 *   本檔＝表單各段填寫、逐輪徵詢意見、決策、總經理裁示、扣款確認、結案、代碼表設定、清單。
 *   舊檔＝QC 檢驗跳窗開單、附件上傳與轉檔、共同編輯者、通知/追蹤名單。
 *   兩邊共用的規則（編號、代碼表、權限、最終處置、報廢單號、扣款帶入）一律放
 *   src/common/qa_abnormal_lib.php，不在這裡再寫一份。
 *
 * 鐵律8：前端擋過的每一條，這裡一律再擋一次（權限、結案後不可改、選項必須存在、金額必須是數字）。
 */
session_start();
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../common/_config.php';
require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../common/qa_abnormal_lib.php';
require_once __DIR__ . '/../common/qa_notify.php';
require_once __DIR__ . '/../common/people_lib.php';
require_once __DIR__ . '/../common/org_role_lib.php';
require_once __DIR__ . '/../common/qc_inspection_lib.php';   // 抽樣規則（檢驗數的建議值）唯一實作
require_once __DIR__ . '/../common/confirm_password_lib.php'; // 管理員代填品管確認（自動開立單、非真正補資料）要驗操作確認密碼

function jout($ok, $data = []) { echo json_encode(array_merge(['success' => $ok], is_array($data) ? $data : ['message' => $data]), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit; }
function jerr($msg, $code = '') { jout(false, ['message' => $msg, 'code' => $code]); }

$uid = (int)($_SESSION['id'] ?? 0);
if ($uid <= 0) { http_response_code(401); jerr('尚未登入或登入已逾時，請重新整理頁面後再試', 'LOGIN'); }

$db = (new DBConnection())->getPDO();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
qab_ensure_schema($db);
$perms = qab_perms($db, $uid);

$action = $_POST['action'] ?? $_GET['action'] ?? '';
/* 針對「某一張單」的動作，沒有模組檢視權時再看「跟這張單有沒有關係」——
   被徵詢意見的人通常沒有任何本模組角色，只擋 canView 會讓他們連通知都點不進來。
   各動作自己的寫入權限（決策／裁示／扣款／補登）仍在下面逐一再擋一次。 */
$ORDER_SCOPED = ['get', 'save_head', 'save_cause', 'round_add', 'round_reply', 'round_cancel',
                 'save_disposition', 'save_gm', 'deduct_preview', 'deduct_autofill', 'deduct_save',
                 'deduct_sign', 'deduct_approve', 'owner_sign', 'close', 'reopen', 'sign_set',
                 'bom_bind', 'bom_processes', 'bom_candidates', 'sign_candidates', 'remake_respond', 'remake_update', 'decision_withdraw',
                 'att_list', 'att_upload', 'att_delete', 'att_desc_save'];
if (!$perms['canView']) {
    $oidGuard = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
    $ok = in_array($action, $ORDER_SCOPED, true) && $oidGuard > 0 && qab_can_view_order($db, $perms, $oidGuard);
    if (!$ok) { http_response_code(403); jerr('沒有品質異常單的檢視權限'); }
}
$isWrite = isset($_POST['action']);
if ($isWrite) {
    $tok = $_POST['csrf'] ?? '';
    if (empty($_SESSION['qab_csrf']) || !hash_equals((string)$_SESSION['qab_csrf'], (string)$tok)) {
        jerr('連線憑證失效，請重新整理頁面後再試 (CSRF)', 'CSRF');
    }
}

$qaAttKinds = ['deduct', 'remake'];
$qaAttDescEnsure = function () use ($db) {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $c = $db->query("SHOW COLUMNS FROM qa_abnormal_attachments LIKE 'description'")->fetch();
        if (!$c) $db->exec("ALTER TABLE qa_abnormal_attachments ADD COLUMN `description` VARCHAR(255) NULL COMMENT '附件說明(非必填)'");
    } catch (Throwable $e) {}
};
/* 扣款／補做附件：只有「能填寫該區塊的人」可上傳（扣款＝生管填寫者；補做＝被通知回填的業務或可修改回覆者；管理員皆可） */
$qaAttCanUp = function (string $kind, array $o) use ($db, $perms, $uid) {
    if (!empty($perms['canAdmin'])) return true;
    if ($kind === 'deduct') return !empty($perms['canDeductFill']);
    if ($kind === 'remake') {
        $v = qab_remake_view($db, $o, $uid, false);
        return $v && (!empty($v['can_respond']) || !empty($v['can_edit']));
    }
    return true;
};
/* ── 小工具 ───────────────────────────────────────────── */
$intOrNull = function ($v) { $v = trim((string)$v); return $v === '' ? null : (int)$v; };
$numOrNull = function ($v) { $v = trim((string)$v); return ($v === '' || !is_numeric($v)) ? null : (float)$v; };
$strOrNull = function ($v, $max = 255) { $v = trim((string)$v); return $v === '' ? null : mb_substr($v, 0, $max); };

/** 取單並檢查存在；$needOpen=true 時結案單一律擋下（只有管理員能先取消結案再改） */
$mustOrder = function (int $id, bool $needOpen = true) use ($db, $perms) {
    $o = qab_order($db, $id);
    if (!$o) jerr('找不到這張異常單');
    if ($needOpen && (int)$o['is_closed'] === 1) jerr('這張單已結案，不可再修改；要修改請先由管理員取消結案', 'CLOSED');
    return $o;
};

/**
 * 扣款確認專用：報廢單通常「先結案、再填扣款」，所以已結案的單只要需要扣款（最終決策含報廢或裁示勾扣款）
 * 且會計尚未核准，就仍可填寫／確認／簽章／核准；已核准後才鎖定（取消核准 $allowApproved=true 例外）。
 */
$mustDeductOrder = function (int $id, bool $allowApproved = false) use ($db, $mustOrder) {
    $o = $mustOrder($id, false);
    if ((int)$o['is_closed'] === 1) {
        $need = !empty($o['gm_deduct']) || !empty($o['final']['is_scrap']);
        if (!$need || (!$allowApproved && !empty($o['deduct_appr_at'])))
            jerr('這張單已結案' . ($need ? '且扣款已核准' : '，且不需要扣款確認') . '，不可再修改；要修改請先由管理員取消結案', 'CLOSED');
    }
    return $o;
};

/** 寫一筆編輯記錄（沿用舊表，讓兩套介面的歷程看得到同一份） */
$log = function (int $orderId, string $field, $old, $new, string $reason = '') use ($db, $uid) {
    try {
        $db->prepare("INSERT INTO qa_abnormal_edit_log (abnormal_order_id, action, reason, before_json, after_json, changed_by, changed_at)
                      VALUES (?,?,?,?,?,?,NOW())")
           ->execute([$orderId, mb_substr($field, 0, 20), $reason, is_array($old) ? json_encode($old, JSON_UNESCAPED_UNICODE) : (string)$old,
                      is_array($new) ? json_encode($new, JSON_UNESCAPED_UNICODE) : (string)$new, $uid]);
    } catch (Throwable $e) { error_log('[qab] edit_log failed: ' . $e->getMessage()); }
};

try {
switch ($action) {

/* ═══════════ 清單 ═══════════ */
case 'list': {
    qab_att_purge_expired($db);   // 已刪除滿 7 天的單，附件此時才真正刪掉
    $rows = qab_list($db, [
        'year'   => $_GET['year'] ?? '',
        'month'  => $_GET['month'] ?? '',
        'closed' => $_GET['closed'] ?? '',
        'source' => $_GET['source'] ?? '',
        'as'     => !empty($_GET['as']) ? 1 : 0,
        'cat'    => (string)($_GET['cat'] ?? ''),
        'kw'     => trim((string)($_GET['kw'] ?? '')),
        'deleted'=> (!empty($_GET['deleted']) && $perms['canAdmin']) ? 1 : 0,
    ]);
    jout(true, ['rows' => $rows, 'perms' => $perms, 'years' => qab_years($db),
                'cats' => qab_cats($db, false), 'gm_label' => qab_gm_label($db)]);
}

/* 清單「顯示通知資訊」：唯讀，只回已發出通知的收件人與狀態（不影響 list） */
case 'notify_info': {
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))));
    if (count($ids) > 1000) $ids = array_slice($ids, 0, 1000);
    try { jout(true, ['info' => (object)qab_notify_info($db, $ids)]); }
    catch (Throwable $e) { error_log('qab_notify_info: ' . $e->getMessage()); jout(true, ['info' => (object)[]]); }
}

/* ═══════════ 開單 ═══════════ */
case 'create': {
    if (!$perms['canCreate']) jerr('沒有開立品質異常單的權限');
    // 寫入邏輯（客戶/料號來源綁定、配號、IR旗標同步）已抽到 qab_create_order()——
    // 報工NG自動開單／管理員批次補開共用同一支，這裡只負責把 $_POST 轉成參數與擋權限（鐵律4）。
    try {
        $r = qab_create_order($db, [
            'kind' => $_POST['kind'] ?? '',
            'cat_id' => $_POST['cat_id'] ?? '',
            'fill_date' => $_POST['fill_date'] ?? '',
            'ir_id' => $_POST['ir_id'] ?? '',
            'bom_no' => $_POST['bom_no'] ?? '',
            // 分類要求綁客戶時（例「客訴」）由畫面從客戶主檔挑，送編號過來；名稱一律由主檔回查
            'client_id' => $_POST['client_id'] ?? '',
            'client_name' => $_POST['client_name'] ?? '',
            'part_no' => $_POST['part_no'] ?? '',
            'batch_qty' => $_POST['batch_qty'] ?? '',
            'insp_qty' => $_POST['insp_qty'] ?? '',
            'ng_qty' => $_POST['ng_qty'] ?? '',
            'abnormal_phenomenon' => $_POST['abnormal_phenomenon'] ?? '',
            'created_by' => $uid,
        ]);
    } catch (Throwable $e) { jerr($e->getMessage()); }
    $log($r['id'], 'create', '', $r['no']);
    jout(true, ['id' => $r['id'], 'no' => $r['no']]);
}

/* ═══════════ 線上檢驗 NG 直接自動開立草稿（2026-10-06 使用者要求） ═══════════
   品管在 inspection_entry_v2.php 判定 NG 時，不再經過開單跳窗逐欄填寫，改成勾選要
   列入異常單「量測尺寸與實測值」的量測項目後直接呼叫這支建立草稿，隨即另開分頁進
   qa_abnormal_form.php 讓品管接著填寫其餘欄位——寫入邏輯一律走 qab_auto_open_from_qc_ng()
   （鐵律4）。量測項目是否要重新勾選，事後就在 qa_abnormal_form.php 用同一顆「由檢驗紀錄
   帶入」picker 重新挑過（純改前端 #mtb 表格內容，照常走既有的 save_head 存檔，不必另開
   一支 action——量測表本來就是可以逐列編修的既有欄位）。
   2026-10-07 使用者更正：類別**全自動判定**（出貨檢驗/廠內製程/外包廠商三種情境），不再
   讓前端傳 cat_id 來挑——判定邏輯收斂在 qab_auto_open_from_qc_ng() 一處，這裡不接收也不轉傳。 */
case 'auto_open_from_qc': {
    if (!$perms['canCreate']) jerr('沒有開立品質異常單的權限');
    $qcFormId = (int)($_POST['qc_form_id'] ?? 0);
    $measures = json_decode((string)($_POST['measures'] ?? '[]'), true);
    if (!is_array($measures)) $measures = [];
    $selected = json_decode((string)($_POST['selected'] ?? '[]'), true);
    if (!is_array($selected)) $selected = [];
    $qcNote = isset($_POST['qc_note']) ? (string)$_POST['qc_note'] : null;
    // 2026-11-02：線上檢驗 v2 自動開單時品管備註必填（只有 v2 會送 qc_note_req，其他呼叫端行為不變）
    if (!empty($_POST['qc_note_req'])) {
        $chk = trim(preg_replace('/^【首件[^】]*】/u', '', (string)$qcNote));
        if ($chk === '') jerr('請填寫品管備註');
    }
    try {
        $abnTotal = (isset($_POST['abn_total']) && $_POST['abn_total'] !== '') ? (int)$_POST['abn_total'] : null;
        if (!empty($_POST['qc_note_req']) && $abnTotal === null) jerr('請填寫異常總數');
        $r = qab_auto_open_from_qc_ng($db, $qcFormId, $uid, $measures, $selected, $qcNote, $abnTotal);
    } catch (Throwable $e) { jerr($e->getMessage()); }
    $log($r['id'], 'create', '', $r['no'] . '（線上檢驗NG自動開立）');
    jout(true, ['id' => $r['id'], 'no' => $r['no'], 'existed' => !empty($r['existed']),
                'vendor_pending' => (int)($r['vendor_pending'] ?? 0), 'quick' => (int)($r['quick'] ?? 0)]);
}

/* 線上檢驗「建議開立異常單」：NG 需要開單、卻沒有有效異常單連著的檢驗紀錄（例如異常單被刪除）。
   規則全在 qab_qc_suggest_lib.php；補開日期＝補開當天（不是檢驗日）。 */
case 'qc_suggest_list': {
    if (!$perms['canCreate']) jerr('沒有開立品質異常單的權限');
    require_once __DIR__ . '/../common/qab_qc_suggest_lib.php';
    $days = (int)($_POST['days'] ?? 90);
    $rows = qab_qc_suggest_list($db, $days > 0 ? $days : 90);
    jout(true, ['rows' => $rows, 'days' => $days > 0 ? $days : 90, 'today' => (string)$db->query("SELECT CURDATE()")->fetchColumn()]);
}
case 'qc_suggest_open': {
    if (!$perms['canCreate']) jerr('沒有開立品質異常單的權限');
    require_once __DIR__ . '/../common/qab_qc_suggest_lib.php';
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))));
    if (!$ids) jerr('請先勾選要開立的檢驗紀錄');
    if (count($ids) > 50) jerr('一次最多開立 50 筆');
    // 只接受「目前真的符合建議條件」的檢驗單（直打 API 不能替任意檢驗單開單，鐵律8）
    $allowed = [];
    foreach (qab_qc_suggest_list($db, 730, 500) as $r) $allowed[(int)$r['qc_form_id']] = true;
    $out = [];
    foreach ($ids as $qid) {
        if (empty($allowed[$qid])) { $out[] = ['qc_form_id' => $qid, 'ok' => false, 'message' => '這筆已不需要開立（已有連動的異常單或條件已改變）']; continue; }
        $r = qab_qc_suggest_open($db, $qid, $uid);
        $r['qc_form_id'] = $qid;
        if (!empty($r['ok'])) $log((int)$r['id'], 'create', '', $r['no'] . '（線上檢驗NG建議開立，補開）');
        $out[] = $r;
    }
    jout(true, ['results' => $out]);
}

/* 雙層快速決策：第一層／第二層裁決、轉呈決策、第二層把單轉回第一層（權限判定全在 qab_quick_view） */
case 'quick_decide': {
    $o = $mustOrder((int)($_POST['id'] ?? 0));
    $act = trim((string)($_POST['act'] ?? ''));
    if ($act === '') jerr('缺少裁決項目');
    try { $fresh = qab_quick_decide($db, (int)$o['id'], $uid, $act, (string)($_POST['note'] ?? '')); }
    catch (Throwable $e) { jerr($e->getMessage()); }
    $log((int)$o['id'], 'quick_decide', '', $act . '（雙層快速決策）');
    jout(true, ['order' => $fresh, 'quick' => qab_quick_view($db, $fresh, $uid)]);
}

/* 雙層快速決策：待裁決通知管理（看誰收到／誰已決策、移除、追加、收回）。
   可管理者＝異常單管理員、有決策權者、這張單的第一層／第二層（權限一律在後端判定，鐵律8） */
case 'quick_notice': {
    $o = qab_order($db, (int)($_POST['id'] ?? $_GET['id'] ?? 0));
    if (!$o || empty($o['quick_mode'])) jerr('這張單不是雙層快速決策的單');
    $qvN = qab_quick_view($db, $o, $uid);
    $cfgN = qab_quick_cfg($db);
    $canMng = !empty($perms['canAdmin']) || !empty($perms['canDecide']) || in_array($uid, $cfgN['l1_users'], true)
              || !empty($qvN['can']['decide']);
    if (!$canMng) jerr('沒有管理通知的權限');
    $sub = (string)($_POST['sub'] ?? $_GET['sub'] ?? 'get');
    if ($sub !== 'get') {
        if (!empty($o['is_closed'])) jerr('這張單已結案，不能再異動通知', 'CLOSED');
        $uidsN = array_map('intval', (array)($_POST['uids'] ?? []));
        if ($sub === 'remove') { if (!$uidsN) jerr('請先選擇要移除的人員'); $n = qab_quick_notice_recall($db, (int)$o['id'], $uidsN); $log((int)$o['id'], 'quick_notice', '', '移除通知 ' . $n . ' 人'); }
        elseif ($sub === 'recall') { $n = qab_quick_notice_recall($db, (int)$o['id'], []); $log((int)$o['id'], 'quick_notice', '', '收回全部待裁決通知（' . $n . ' 人）'); }
        elseif ($sub === 'add') { if (!$uidsN) jerr('請先選擇要追加通知的人員'); $n = qab_quick_notice_add($db, $o, $uidsN, $uid); $log((int)$o['id'], 'quick_notice', '', '追加通知 ' . $n . ' 人'); }
        else jerr('不支援的操作');
    }
    $people = [];
    if ($sub === 'get') foreach (eg_people_list($db, ['all_posts' => true]) as $p) $people[] = ['id' => (int)$p['id'], 'label' => trim(($p['dept_name'] ?? '') . ' ' . ($p['position_name'] ?? '') . ' ' . $p['user_cname']), 'post_key' => $p['post_key'] ?? ''];
    jout(true, ['notice' => qab_quick_notice_list($db, $o), 'people' => $people, 'done' => !empty($o['is_closed']) ? 1 : 0]);
}

/* 品管檢驗 2.0 判定 NG 儲存後，問「要不要走自動開單（跳品管備註視窗）」——只回開關狀態，不暴露設定內容 */
/* 圖面標註可選的「料號附件類別」設定與清單（2026-11-02） */
case 'mark_cfg_get': {
    $cats = $db->query("SELECT id, category_name FROM quotation_file_categories WHERE is_active=1 ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $sel = array_map('intval', (array)qab_setting_get($db, 'mark_attach_cats', []));
    jout(true, ['cats' => $cats, 'selected' => $sel, 'is_admin' => !empty($perms['canAdmin']) ? 1 : 0]);
}
case 'mark_cfg_save': {
    if (empty($perms['canAdmin'])) jerr('只有管理員可以設定');
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)json_decode((string)($_POST['cats'] ?? '[]'), true)))));
    qab_setting_set($db, 'mark_attach_cats', $ids);
    jout(true, ['selected' => $ids]);
}
case 'mark_attach_list': {
    $dId = (int)($_POST['d_id'] ?? 0);
    $partNo = trim((string)($_POST['part_no'] ?? ''));
    $sel = array_map('intval', (array)qab_setting_get($db, 'mark_attach_cats', []));
    if (($dId <= 0 && $partNo === '') || !$sel) jout(true, ['rows' => [], 'configured' => $sel ? 1 : 0]);
    // 與圖面查閱同一套歸戶（part_scope_lib）：d_id 不準或沒有時，用料號文字回找
    require_once __DIR__ . '/../common/part_scope_lib.php';
    $dids = [];
    try { $scope = eg_part_scope_resolve($db, $dId, $partNo); $dids = array_map('intval', (array)($scope['dids'] ?? [])); } catch (Throwable $e) {}
    if (!$dids && $dId > 0) $dids = [$dId];
    if (!$dids) jout(true, ['rows' => [], 'configured' => 1]);
    $ph = implode(',', array_fill(0, count($dids), '?'));
    $st = $db->prepare("SELECT id, d_id, filename, original_name, category_ids FROM part_attachments WHERE d_id IN ($ph) AND deleted_at IS NULL ORDER BY uploaded_at DESC");
    $st->execute($dids);
    require_once __DIR__ . '/../common/imgedit_visibility.php';
    $all = imgedit_strip_workfiles(imgedit_filter_attachment_rows($db, $st->fetchAll(PDO::FETCH_ASSOC), (int)$uid), $db);
    $rows = [];
    foreach ($all as $r) {
        $cids = array_map('intval', array_filter(explode(',', (string)$r['category_ids'])));
        if (!array_intersect($cids, $sel)) continue;
        $nm = (string)($r['original_name'] ?: $r['filename']);
        $ext = strtolower(pathinfo($nm, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'pdf'], true)) continue;
        $rows[] = ['id' => (int)$r['id'], 'name' => $nm, 'type' => $ext === 'pdf' ? 'pdf' : 'image',
                   'url' => '../../src/store/Part_Attachment_API.php?action=download&id=' . (int)$r['id']];
    }
    jout(true, ['rows' => $rows, 'configured' => 1]);
}

case 'quick_state': {
    jout(true, ['auto' => (qab_quick_ready($db) && !empty($perms['canCreate'])) ? 1 : 0]);
}

/* ═══════════ 讀一張單（表單頁與列印共用） ═══════════ */
case 'get': {
    $id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
    try { if ($id > 0) qab_deduct_ensure_rows($db, $id, $uid); } catch (Throwable $e) { error_log('deduct ensure rows: ' . $e->getMessage()); }
    $o = qab_order($db, $id);
    if (!$o) jerr('找不到這張異常單');
    // 雙層快速決策：第二層（或第二層不在時的代理）這張單可以用原本的決策選項，所以把 canDecide 視為成立
    $quickV = qab_quick_view($db, $o, $uid);
    $asMapG = qab_as_process_nos($db);
    $o['is_as'] = (!empty($o['resp_process_no']) && isset($asMapG[(int)$o['resp_process_no']])) ? 1 : 0;
    $o['as_name'] = $o['is_as'] ? $asMapG[(int)$o['resp_process_no']] : '';
    $permsOut = $perms;
    if ($quickV['on'] && !$quickV['done'] && $quickV['layer'] === 'l2' && !empty($quickV['can']['decide'])) $permsOut['canDecide'] = true;
    // 2026-11-18：全站 canDecide 只代表「在某個決策者範圍內」，這一張輪不輪得到要看指定的決策者（代理人只有本人請假時才算）
    elseif (empty($o['is_closed'])) $permsOut['canDecide'] = qab_can_decide_order($db, $perms, $o);
    $canAskG = !empty($permsOut['canDecide']) || ((int)($o['decider_user_id'] ?? 0) <= 0 && (int)($o['decider_cfg_id'] ?? 0) <= 0 && qab_can_edit_form($db, $perms, $o));
    $canWithdrawG = empty($o['is_closed']) && empty($o['split_children']) && empty($o['gm_ids'])
                    && (!empty($o['disp_ids']) || !empty($o['escalate_gm']))
                    && qab_can_change_decision($db, $o, $uid, !empty($perms['canAdmin']));
    jout(true, [
        'order'     => $o,
        'remake'    => (function() use ($db, $o, $uid, $perms) { try { return qab_remake_view($db, $o, $uid, (bool)$perms['canAdmin']); } catch (Throwable $e) { return null; } })(),
        'perms'     => $permsOut,
        'can_ask'   => $canAskG ? 1 : 0,
        'can_withdraw' => $canWithdrawG ? 1 : 0,
        'can_edit'  => qab_can_edit_form($db, $perms, $o),
        'can_cause_extra' => qab_can_edit_cause_extra($db, $perms, $o) ? 1 : 0,
        'head_locked' => qab_head_locked($db, $o, (int)$uid, !empty($perms['canAdmin'])) ? 1 : 0,
        'can_change_decision' => qab_can_change_decision($db, $o, $uid, !empty($perms['canAdmin'])) ? 1 : 0,
        'causes'    => qab_cause_tree($db, true),
        'cats'      => qab_cats($db, false),        // 含停用：舊單指到停用分類時下拉要選得出來
        'gm_label'  => qab_gm_label($db),
        'disp_opts' => qab_options($db, 'disp'),
        'gm_opts'   => qab_options($db, 'gm'),
        'deciders'  => qab_decider_cfgs($db, 'decider'),
        'gm_person' => qab_gm_person($db),          // 最終決策者＝全站統一綁定（org_role_setting.php）
        'rate_default' => qab_default_rate($db),
        // 「這一輪是不是我可以回覆」前端要用：本人掛在哪些部門
        'my_dept_ids'  => qab_user_dept_ids($db, $uid),
        // 相關單位意見：各部門的預設回覆職稱（勾部門時自動帶入）＋部門清單
        'quick'        => $quickV,   // 雙層快速決策：這張單的狀態與我能做什麼
        'ask_cfg'      => qab_ask_cfg($db),
        'ask_slots'    => qab_ask_slots(),
        'depts'        => $db->query("SELECT id, name AS department_name FROM department ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC),
    ]);
}

/* ═══════════ 填寫區（表頭、現象、原因分類、量測值） ═══════════ */
case 'save_head': {
    $o = $mustOrder((int)($_POST['id'] ?? 0));
    /* 自動開立（報工NG累積）的單，幾個欄位一律鎖定——2026-09-24 使用者拍板：
       ①製令編號：任何人都不可改（連管理員也不行，那是開單當下就決定的來源）
       ②責任單位（製程／廠商／廠內部門人員）：只有異常單管理員可以改，其餘人不行
       ③批量／檢驗數／不良數：任何人都不可改（是報工累積直接算出來的，改了會跟原始報工對不起來）
       前端已依這些規則把欄位停用，這裡是最後一道防線（鐵律8）。 */
    $isAutoOpened = !empty($o['auto_opened']);
    $isAdmin = !empty($perms['canAdmin']);
    $respLocked = $isAutoOpened && !$isAdmin && empty($o['vendor_pending']);   // 廠商待補的單要讓品管能補填廠商
    // 品管通知名單成員（管理員設定「自動開立異常單要通知哪幾位品管部門人員」）：即使不在一般編輯權限
    // 範圍內，對「未結案的自動開立單」也可以進來補充異常現象說明（其餘鎖定欄位仍受上面 $respLocked 等規則保護）。
    $qcNoteEdit = $isAutoOpened && empty($o['is_closed']) && !empty($perms['canQcNotify']);
    if (!qab_can_edit_form($db, $perms, $o) && !$qcNoteEdit) jerr('沒有修改這張異常單的權限');
    if (qab_head_locked($db, $o, (int)$uid, $isAdmin)) jerr('這張單已經送出決策，基本資料已鎖定；只有異常單管理員、當初決策者或其單位主管可以修改');
    $id = (int)$o['id'];

    $fill = trim((string)($_POST['fill_date'] ?? ''));
    if ($fill !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fill)) jerr('填寫日期格式不正確');
    $occ = trim((string)($_POST['occurrence_date'] ?? ''));
    if ($occ !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $occ)) jerr('異常發生日期格式不正確');

    // 責任單位：製程＋廠商；廠商若為「廠內加工廠商」才可再選部門與人員（非必填）
    // 鎖定中（自動開立且非管理員）一律不採用這次送來的值，維持原狀，也不做下面的驗證與寫入
    $procNo = $respLocked ? null : $intOrNull($_POST['resp_process_no'] ?? '');
    if (!$respLocked && $procNo !== null) {
        $c = $db->prepare("SELECT 1 FROM process_no WHERE ProcessNo=?"); $c->execute([$procNo]);
        if (!$c->fetchColumn()) jerr('選擇的製程不存在');
    }
    $vendorId = $respLocked ? null : $strOrNull($_POST['responsible_vendor_id'] ?? '', 11);
    $isInternal = 0; $vendorName = '';
    if (!$respLocked && $vendorId !== null) {
        $c = $db->prepare("SELECT maker_id, internal FROM maker_list WHERE maker_id_no=?"); $c->execute([$vendorId]);
        $v = $c->fetch(PDO::FETCH_ASSOC);
        if (!$v) jerr('選擇的廠商不存在');
        $isInternal = (int)($v['internal'] ?? 0) === 1 ? 1 : 0;
        $vendorName = (string)$v['maker_id'];
    }
    // 報工自動開立的單：沒選廠商（製程站沒登記廠商＝廠內自製）仍視為廠內，保留部門／人員（與開單當下同一條規則）
    if (!$respLocked && $vendorId === null && $procNo !== null && (int)($o['pm_report_id'] ?? 0) > 0) $isInternal = 1;
    // 責任單位顯示字串：製程＋廠商（清單、不合格品記錄表都讀這一欄）
    $respUnit = $respLocked ? '' : trim(implode(' / ', array_filter([
        $procNo !== null ? (string)$db->query("SELECT ProcessName FROM process_no WHERE ProcessNo=" . (int)$procNo)->fetchColumn() : '',
        $vendorName,
    ])));

    /* 只更新「有送過來」的欄位（array_key_exists，本專案既有慣例）：
       沒送＝呼叫端不打算動它 → 保留原值；送空字串＝真的要清空。
       不這樣分的話，只想改責任單位的呼叫會把製令編號、客戶、現象一起清掉，而且完全不報錯。 */
    $set = []; $par = [];
    $put = function ($col, $val) use (&$set, &$par) { $set[] = "$col=?"; $par[] = $val; };
    // 雙層快速決策的單：類別、填寫日期、異常發生日期一律不可修改（系統開單時帶入；前端反灰，這裡同規則再擋一次）
    $qkFixed = !empty($o['quick_mode']);
    if ($fill !== '' && !$qkFixed) $put('fill_date', $fill);
    if ($occ !== '' && !$qkFixed)  $put('occurrence_date', $occ);

    /* 異常單分類（必填）——決定清單分組、單號後綴詞，以及**這一類一定要綁什麼**（製令／客退單／客戶）。
       沒送這個欄位＝呼叫端不打算動它（既有慣例），有送就一定要是存在而且啟用中的分類；
       **改分類時單號的後綴要跟著換**（本體不變，見 qab_order_no_sync_suffix()）。
       這一段刻意放在製令／客退單／客戶之前——底下的必填檢查要靠它算出來的綁定規則。 */
    $catChanged = false; $newCatId = $o['cat_id'] !== null ? (int)$o['cat_id'] : null;
    if (array_key_exists('cat_id', $_POST) && !$qkFixed) {
        $newCatId = $intOrNull($_POST['cat_id']);
        if (!$newCatId) jerr('請選擇異常單分類（必填）', 'CAT_REQUIRED');
        $catMapX = qab_cat_map($db);
        if (!isset($catMapX[$newCatId])) jerr('選到的異常單分類不存在，請重新整理頁面後再試');
        // 已停用的分類只准「維持原狀」，不可以改選成停用的
        if (!$catMapX[$newCatId]['is_active'] && $newCatId !== (int)($o['cat_id'] ?? 0)) jerr('這個異常單分類已停用，請改選其他分類');
        $catChanged = $newCatId !== ($o['cat_id'] !== null ? (int)$o['cat_id'] : null);
        $put('cat_id', $newCatId);
    }
    // 唯一判定 qab_cat_binds()；三個旗標都沒勾的分類（含分類還是 NULL 的舊單）不會多出任何必填
    $binds   = qab_cat_binds($db, $newCatId);
    $catName = $binds['name'] !== '' ? $binds['name'] : (string)($o['cat_name'] ?? '');
    /* 製令編號／客退單號只要有填，就一定要是「從清單選到的那一張」（使用者要求）。
       只打字不綁定的話，客戶、料號、扣款金額全部帶不出來，而且畫面上看不出哪裡不對。
       自動開立的製令編號一律鎖定，這裡直接用原值、不採信送來的值（連管理員都不行）。 */
    $bomAfter = $isAutoOpened ? ($o['bom_no'] ?: null)
        : (array_key_exists('bom_no', $_POST) ? $strOrNull($_POST['bom_no'], 30) : ($o['bom_no'] ?: null));
    if (!$isAutoOpened && array_key_exists('bom_no', $_POST) && $bomAfter !== null) {
        $c = $db->prepare("SELECT 1 FROM bom WHERE bom=?");
        $c->execute([$bomAfter]);
        if (!$c->fetchColumn()) jerr('製令編號「' . $bomAfter . '」不存在，請從清單中選擇既有的製令（或清空這一欄）', 'BOM_NOT_BOUND');
    }
    // 分類要求綁製令時不可以是空的（IQC／FQC／製程不良／退貨；旗標判定，前端已擋，這裡是最後一道）
    if ($binds['bom'] && $bomAfter === null) {
        jerr('分類「' . $catName . '」一定要綁製令編號，請從清單選一張（或改選其他分類）', 'BOM_REQUIRED');
    }
    $irAfter = (int)($o['ir_id'] ?? 0);
    if (array_key_exists('ir_id', $_POST)) {
        $irAfter = (int)$_POST['ir_id'];
        if ($irAfter > 0) {
            $c = $db->prepare("SELECT IR_no FROM ir_track WHERE IR_id=?");
            $c->execute([$irAfter]);
            $irNoDb = $c->fetchColumn();
            if ($irNoDb === false) jerr('找不到這張客退單，請重新從清單選擇', 'IR_NOT_BOUND');
            $put('ir_id', $irAfter);
            $put('ir_no', (string)$irNoDb);
        } else {
            $put('ir_id', null);
            $put('ir_no', null);
        }
    } elseif (array_key_exists('ir_no', $_POST) && $strOrNull($_POST['ir_no'], 30) !== null && $irAfter <= 0) {
        jerr('客退單號請從清單中選擇既有的客退單（或清空這一欄）', 'IR_NOT_BOUND');
    }
    // 分類要求綁客退單時不可以是空的（退貨）
    if ($binds['ir'] && $irAfter <= 0) {
        jerr('分類「' . $catName . '」一定要綁客退單（IR），請從清單選一張（或改選其他分類）', 'IR_REQUIRED');
    }

    // 客戶與料號：綁了來源一律由來源重算（畫面那兩格是唯讀的），都沒綁才收前端填的文字
    $srcInfo = qab_resolve_source($db, $bomAfter, $irAfter ?: null);
    $cli = $srcInfo['client'];
    if ($srcInfo['src'] !== '') {
        $put('client_id', $cli['id']);
        $put('client_name', $cli['name']);
        $put('part_no', $srcInfo['part_no']);
        $put('part_d_id', $srcInfo['part_d_id']);
    } elseif ($binds['client']) {
        /* 分類要求綁客戶、又沒有製令／客退單可以回推（＝「客訴」）：一律綁**客戶主檔的編號**，
           名稱由主檔回查、不採信前端送的文字。
           **「沒送這個欄位」與「送空字串」是兩回事**（本專案既有慣例）：
             ·沒送＝呼叫端不打算動它 → 沿用原本綁好的那一家（只改日期或現象的存檔不該被逼著重選客戶）
             ·送空字串＝使用者在畫面上把客戶清掉了 → 視同沒綁，這一類非綁不可所以擋下 */
        $cidUse = array_key_exists('client_id', $_POST)
            ? trim((string)$_POST['client_id'])
            : trim((string)($o['client_id'] ?? ''));
        $picked = qab_client_by_id($db, $cidUse);
        if (!$picked) {
            jerr('分類「' . $catName . '」一定要綁客戶，請從客戶主檔清單選一家（或改選其他分類）', 'CLIENT_REQUIRED');
        }
        $put('client_id', $picked['id']);
        $put('client_name', $picked['name']);
        // 料號這種單通常沒有來源可以帶，維持讓使用者自己填
        if (array_key_exists('part_no', $_POST)) {
            $put('part_no', $strOrNull($_POST['part_no'], 60));
            $put('part_d_id', null);
        }
    } else {
        if (array_key_exists('client_name', $_POST)) {
            $put('client_id', null);
            $put('client_name', $strOrNull($_POST['client_name'], 60));
        }
        if (array_key_exists('part_no', $_POST)) {
            $put('part_no', $strOrNull($_POST['part_no'], 60));
            $put('part_d_id', null);
        }
    }
    if (!$isAutoOpened && array_key_exists('bom_no', $_POST))      $put('bom_no', $strOrNull($_POST['bom_no'], 30));
    /* 來源代碼跟著「實際綁到什麼」走（清單那個小籤與分析頁的來源分布都讀它）：
       換了分類之後綁定會變，不同步的話會出現「綁了客退單、籤卻還寫客訴」。
       **QC 來源一律不動**——那是舊版 QC 檢驗跳窗開的單，改掉就看不出它是從檢驗單來的了。 */
    if ((string)($o['source_type'] ?? '') !== 'QC') {
        $put('source_type', $irAfter > 0 ? 'IR' : ($bomAfter !== null ? 'BOM' : 'CS'));
    }
    // 自動開立的批量／檢驗數／不良數是報工累積直接算出來的，一律鎖定不給改（連管理員都不行）
    if (!$isAutoOpened && array_key_exists('batch_qty', $_POST))   $put('batch_qty', $intOrNull($_POST['batch_qty']));
    if (!$isAutoOpened && array_key_exists('insp_qty', $_POST))    $put('insp_qty', $intOrNull($_POST['insp_qty']));
    if (!$isAutoOpened && array_key_exists('ng_qty', $_POST)) { $put('ng_qty', $intOrNull($_POST['ng_qty'])); $put('sqty', $intOrNull($_POST['ng_qty'])); }
    if (array_key_exists('abnormal_phenomenon', $_POST)) {
        $newPhe = $strOrNull($_POST['abnormal_phenomenon'], 2000);
        // 自動開立時寫入的異常現象底稿不可被移除，只能在後面補充——2026-09-24 使用者拍板
        qab_phenomenon_check_base((string)$newPhe, $o['auto_phenomenon_base'] ?? null);
        $put('abnormal_phenomenon', $newPhe);
    }
    /* 分類與它的綁定規則在上面（製令／客退單／客戶的必填檢查要用），這裡不再重複一次 */
    if (array_key_exists('defect_detail', $_POST))       $put('defect_detail', $strOrNull($_POST['defect_detail'], 2000));
    if (array_key_exists('qa_ps', $_POST))               $put('qa_ps', $strOrNull($_POST['qa_ps'], 2000));
    // 決策者是不是這次才被指定/換人——決定要不要通知新的決策者送出決策（下面存檔完之後才判斷）
    $oldDeciderCfg  = $o['decider_cfg_id']  !== null ? (int)$o['decider_cfg_id']  : null;
    $oldDeciderUser = $o['decider_user_id'] !== null ? (int)$o['decider_user_id'] : null;
    $newDeciderCfg  = array_key_exists('decider_cfg_id', $_POST)  ? $intOrNull($_POST['decider_cfg_id'])  : $oldDeciderCfg;
    $newDeciderUser = array_key_exists('decider_user_id', $_POST) ? $intOrNull($_POST['decider_user_id']) : $oldDeciderUser;
    $deciderChanged = ($newDeciderCfg !== $oldDeciderCfg) || ($newDeciderUser !== $oldDeciderUser);
    if (array_key_exists('decider_cfg_id', $_POST))      $put('decider_cfg_id', $newDeciderCfg);
    if (array_key_exists('decider_user_id', $_POST))     $put('decider_user_id', $newDeciderUser);
    // 責任單位是一組（製程＋廠商＋顯示字串＋廠內旗標），只要其中一個有送就整組一起寫；鎖定中視同沒有異動
    $respTouched = !$respLocked && (array_key_exists('resp_process_no', $_POST) || array_key_exists('responsible_vendor_id', $_POST));
    if ($respTouched) {
        $put('resp_process_no', $procNo);
        $put('responsible_vendor_id', $vendorId);
        $put('resp_is_internal', $isInternal);
        $put('responsible_unit', $respUnit !== '' ? $respUnit : null);
        /* 廠商本來是由「製令的那一站」自動帶出來的；人工改成別家時要留下標記，
           畫面與列印才看得出這一格不是系統帶的（使用者要求：需在旁註記是否為手動修改）。 */
        $autoVendor = null;
        if ($procNo !== null) {
            foreach (qab_bom_processes($db, $o['bom_list']) as $pr) {
                if ((int)$pr['process_no'] === (int)$procNo && $pr['vendor_id']) { $autoVendor = (string)$pr['vendor_id']; break; }
            }
        }
        $put('resp_vendor_manual', ($vendorId !== null && $autoVendor !== null && (string)$vendorId !== $autoVendor) ? 1 : 0);
        $inBom = false;
        foreach (qab_bom_processes($db, $o['bom_list']) as $pr) if ((int)$pr['process_no'] === (int)$procNo) { $inBom = true; break; }
        $put('resp_process_manual', ($procNo !== null && !$inBom) ? 1 : 0);
    }
    $put('updated_by', $uid);

    $db->beginTransaction();
    try {
        $par[] = $id;
        $db->prepare("UPDATE qa_abnormal_order SET " . implode(', ', $set) . ", updated_at=NOW() WHERE id=?")->execute($par);

        // 責任單位－廠內部門／人員（只有廠內加工廠商才留；換成外包廠商時一律清掉，免得留著對不上的人）
        if ($respTouched) $db->prepare("DELETE FROM qa_abnormal_resp WHERE order_id=?")->execute([$id]);
        if ($respTouched && $isInternal) {
            $people = json_decode((string)($_POST['resp_people'] ?? '[]'), true) ?: [];
            $ins = $db->prepare("INSERT IGNORE INTO qa_abnormal_resp (order_id,dept_id,user_id) VALUES (?,?,?)");
            foreach ($people as $p) {
                $d = (int)($p['dept_id'] ?? 0);
                $u = (int)($p['user_id'] ?? 0);
                if ($d <= 0) continue;
                $ins->execute([$id, $d, $u ?: null]);
            }
        }

        // 量測尺寸與實測值：原本紙本固定三列，畫面預設也還是先給 3 列可以手填；
        // 2026-10-06 使用者交辦「由檢驗紀錄帶入」不限筆數，這裡**不再把列數砍到 3**
        // （qa_abnormal_measure 本來就是一張單對多列，不是紙本那種寫死列數的限制），
        // 每列的實測值上限仍維持 12（比照紙本一列 12 格，QC 抽驗數通常不超過這個量）。
        if (isset($_POST['measures'])) {
            $ms = json_decode((string)$_POST['measures'], true) ?: [];
            $db->prepare("DELETE FROM qa_abnormal_measure WHERE order_id=?")->execute([$id]);
            $ins = $db->prepare("INSERT INTO qa_abnormal_measure (order_id,seq,dim_code,dim_name,vals,lim_lo,lim_hi,spec) VALUES (?,?,?,?,?,?,?,?)");
            $seq = 1;
            foreach ($ms as $m) {
                $dim = trim((string)($m['dim_name'] ?? ''));
                $dcode = mb_substr(trim((string)($m['dim_code'] ?? '')), 0, 12);
                $vals = array_slice(array_map(function ($v) { return mb_substr(trim((string)$v), 0, 20); }, (array)($m['vals'] ?? [])), 0, 12);
                if ($dim === '' && !array_filter($vals, function ($v) { return $v !== ''; })) continue;
                [$specJson, $limLo, $limHi] = qab_measure_spec((array)$m);
                $ins->execute([$id, $seq++, $dcode !== '' ? $dcode : null, mb_substr($dim, 0, 160), json_encode($vals, JSON_UNESCAPED_UNICODE), $limLo, $limHi, $specJson]);
            }
        }
        // 「由檢驗紀錄帶入」目前勾選狀態——純供下次重開 picker 時還原勾選，沒送就不動
        if (array_key_exists('selected_qc_items', $_POST)) {
            $db->prepare("UPDATE qa_abnormal_order SET src_qc_item_sel=? WHERE id=?")
               ->execute([mb_substr((string)$_POST['selected_qc_items'], 0, 2000), $id]);
        }
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    // 分類換了＝單號的後綴詞要跟著換（本體與流水號一律不動；已結案的單不改）
    if ($catChanged) {
        $newNo = qab_order_no_sync_suffix($db, $id, $newCatId);
        if ($newNo !== null) $log($id, 'order_no', (string)$o['abnormal_order_no'], $newNo, '分類變更，單號後綴同步');
    }
    // 線上檢驗NG自動開立時沒登記廠商的單：補了責任廠商後，依廠內/外包自動改類別（選項A）
    if ($respTouched && $vendorId !== null) {
        try {
            $vr = qab_vendor_pending_resolve($db, $id);
            if ($vr && $vr['no']) $log($id, 'order_no', (string)$o['abnormal_order_no'], $vr['no'], '補登廠商，依廠內/外包重新歸類');
        } catch (Throwable $e) {}
    }
    // 客退單綁定換人或被解除時，兩邊的「已開立異常單」旗標都要更新
    if ((int)($o['ir_id'] ?? 0) !== (int)$irAfter) qab_sync_ir_flag($db, (int)($o['ir_id'] ?? 0));
    qab_sync_ir_flag($db, (int)$irAfter);
    $log($id, 'head', '', '已更新填寫內容', trim((string)($_POST['reason'] ?? '')));
    $fresh = qab_order($db, $id);
    // 這次才指定/換了決策者，且這張單現在剛好就是「待決策」——通知新指定的決策者去送決策，
    // 不然只有自動開立單走 qc_review_complete 那條路會通知，人工開單指定決策者卻永遠不會通知到。
    if ($deciderChanged && (($newDeciderCfg ?? 0) > 0 || ($newDeciderUser ?? 0) > 0) && ($fresh['status']['code'] ?? '') === 'decide') {
        try { qab_notify_decider($db, $id, $fresh); } catch (Throwable $e) {}
    }
    jout(true, ['order' => $fresh]);
}

/* ═══════════ 異常原因分類（結案前可改；填表人或有權限者） ═══════════ */
case 'save_cause': {
    $o = $mustOrder((int)($_POST['id'] ?? 0));
    // 雙層快速決策：第一層／第二層（含代理）決策前要能填異常原因分類（報工開立的單由決策者填）
    $qvC = qab_quick_view($db, $o, $uid);
    $quickCause = ($qvC['on'] && !$qvC['done'] && !empty($qvC['can']['decide']));
    if (!qab_can_edit_form($db, $perms, $o) && !$perms['canDecide'] && !$quickCause && !qab_can_edit_cause_extra($db, $perms, $o)) jerr('沒有修改異常原因分類的權限');
    $id = (int)$o['id'];
    $ids = array_values(array_unique(array_map('intval', json_decode((string)($_POST['cause_ids'] ?? '[]'), true) ?: [])));
    $map = qab_cause_map($db);
    foreach ($ids as $c) if (!isset($map[$c])) jerr('選到的原因分類不存在（可能剛被管理員刪除），請重新整理頁面');
    $old = $o['cause_ids'];
    $db->beginTransaction();
    try {
        $db->prepare("DELETE FROM qa_abnormal_cause WHERE order_id=?")->execute([$id]);
        $ins = $db->prepare("INSERT IGNORE INTO qa_abnormal_cause (order_id,cat_id) VALUES (?,?)");
        foreach ($ids as $c) $ins->execute([$id, $c]);
        // 原因分類的簡易說明（備註）：沒送這個欄位＝不要動它，送空字串才是真的清空（既有慣例）
        if (array_key_exists('cause_note', $_POST)) {
            $db->prepare("UPDATE qa_abnormal_order SET cause_note=? WHERE id=?")
               ->execute([$strOrNull($_POST['cause_note'], 255), $id]);
        }
        $db->prepare("UPDATE qa_abnormal_order SET updated_by=?, updated_at=NOW() WHERE id=?")->execute([$uid, $id]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    $paths = [];
    foreach ($ids as $c) $paths[] = $map[$c]['path'];
    $log($id, 'cause', implode('；', array_map(function ($c) use ($map) { return $map[$c]['path'] ?? $c; }, $old)), implode('；', $paths));
    jout(true, ['order' => qab_order($db, $id)]);
}

/* ═══════════ 相關單位意見：逐輪徵詢 ═══════════ */
case 'round_add': {
    $o = $mustOrder((int)($_POST['id'] ?? 0));
    // 雙層快速決策：第二層（含第二層不在時的代理）可以勾選送相關單位意見
    $qvR = qab_quick_view($db, $o, $uid);
    $quickL2R = ($qvR['on'] && !$qvR['done'] && $qvR['layer'] === 'l2' && !empty($qvR['can']['decide']));
    if (!qab_can_ask_order($db, $perms, $o) && !$quickL2R) jerr('只有這張單指定的決策者（或本人請假時的代理人）可以送出徵詢');
    $id = (int)$o['id'];

    /* 使用者定調：可以一次勾好幾個部門同時送出（原本是一次一個、回覆後才能送下一個）。
       items = [{dept_id, position_ids:[], user_id}]；補登時每一列再帶 replied_by / replied_on / reply_content。 */
    $items = json_decode((string)($_POST['items'] ?? '[]'), true);
    if (!is_array($items) || !$items) {
        // 相容舊呼叫端（單筆）
        $items = [['dept_id' => (int)($_POST['dept_id'] ?? 0), 'user_id' => (int)($_POST['user_id'] ?? 0),
                   'position_ids' => array_filter([(int)($_POST['position_id'] ?? 0)]),
                   'replied_by' => (int)($_POST['replied_by'] ?? 0),
                   'replied_on' => trim((string)($_POST['replied_on'] ?? '')),
                   'reply_content' => trim((string)($_POST['reply_content'] ?? ''))]];
    }
    $deadline = trim((string)($_POST['deadline'] ?? '')) ?: null;
    if ($deadline !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $deadline)) $deadline = null;

    $canBackfill = !empty($o['is_backfill']) && $perms['canBackfill'];
    $pending = [];
    foreach ($o['rounds'] as $r) if (!in_array($r['status'] ?? '', ['Returned', 'Voided'], true)) $pending[(int)$r['dept_id']] = true;

    // 先全部驗完再寫，任何一列不合法就整批不寫（免得送出一半）
    $prep = [];
    foreach ($items as $i => $it) {
        $deptId = (int)($it['dept_id'] ?? 0);
        if ($deptId <= 0) continue;
        $c = $db->prepare("SELECT name FROM department WHERE id=?"); $c->execute([$deptId]);
        $deptName = (string)$c->fetchColumn();
        if ($deptName === '') jerr('第 ' . ($i + 1) . ' 列：選擇的部門不存在');

        $userId = (int)($it['user_id'] ?? 0);
        if ($userId > 0) {
            $c = $db->prepare("SELECT 1 FROM user_department_position_map WHERE user_id=? AND department_id=? LIMIT 1");
            $c->execute([$userId, $deptId]);
            if (!$c->fetchColumn()) jerr($deptName . '：指定的人員不屬於這個部門');
        }
        $posIds = array_values(array_unique(array_filter(array_map('intval', (array)($it['position_ids'] ?? [])))));
        $posNames = [];
        foreach ($posIds as $pid) {
            $c = $db->prepare("SELECT name FROM position WHERE id=?"); $c->execute([$pid]);
            $pn = (string)$c->fetchColumn();
            if ($pn === '') jerr($deptName . '：選擇的職稱不存在（可能剛被刪除），請重新整理');
            $posNames[] = $pn;
        }

        $bfReply = trim((string)($it['reply_content'] ?? ''));
        $isBf = $canBackfill && $bfReply !== '';
        $bfBy = (int)($it['replied_by'] ?? 0);
        $bfOn = trim((string)($it['replied_on'] ?? ''));
        if ($isBf) {
            if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $bfOn)) jerr($deptName . '：補登回覆請選擇回覆日期');
            if ($bfOn > date('Y-m-d')) jerr($deptName . '：回覆日期不可以是未來');
            if ($bfBy <= 0) jerr($deptName . '：補登回覆請選擇回覆人');
            if (!qab_user_asof_ok($db, $bfBy, $bfOn)) jerr($deptName . '：選擇的回覆人在該日期並不在職，請改選當時在職的人');
        } elseif (isset($pending[$deptId])) {
            jerr($deptName . ' 還有一則沒有回覆的徵詢，請先等對方回覆或取消那一則');
        }
        $prep[] = compact('deptId', 'deptName', 'userId', 'posIds', 'posNames', 'isBf', 'bfBy', 'bfOn', 'bfReply');
    }
    if (!$prep) jerr('請至少勾選一個要徵詢的部門');

    $round = 1;
    foreach ($o['rounds'] as $r) $round = max($round, (int)$r['round_no'] + 1);

    $db->beginTransaction();
    try {
        foreach ($prep as $k => $q) {
            $rn = $round + $k;
            if ($q['isBf']) {
                $db->prepare("INSERT INTO qa_abnormal_order_flow
                                (abnormal_order_id, dept_id, user_id, position_id, position_ids, include_mode, status, round_no,
                                 asked_by, asked_at, replied_by, reply_content, receive_date, return_date, sort_order)
                              VALUES (?,?,?,?,?,0,'Returned',?,?,?,?,?,?,?,?)")
                   ->execute([$id, $q['deptId'], $q['userId'] ?: $q['bfBy'], $q['posIds'][0] ?? null,
                              $q['posIds'] ? implode(',', $q['posIds']) : null, $rn, $uid,
                              $q['bfOn'] . ' 09:00:00', $q['bfBy'], mb_substr($q['bfReply'], 0, 2000),
                              $q['bfOn'] . ' 09:00:00', qab_backfill_time($db, $o, $q['bfOn']), $rn]);
                continue;
            }
            $db->prepare("INSERT INTO qa_abnormal_order_flow
                            (abnormal_order_id, dept_id, user_id, position_id, position_ids, include_mode, status, round_no, asked_by, asked_at, sort_order)
                          VALUES (?,?,?,?,?,0,'Pending',?,?,NOW(),?)")
               ->execute([$id, $q['deptId'], $q['userId'] ?: null, $q['posIds'][0] ?? null,
                          $q['posIds'] ? implode(',', $q['posIds']) : null, $rn, $uid, $rn]);
            $flowId = (int)$db->lastInsertId();

            /* 通知：指定人員就發給本人；指定職稱就發給該部門內這些職稱的人（多人只要一人回覆）；
               都沒指定才整個部門。 */
            $targets = [];
            if ($q['userId'] > 0) {
                $targets[] = ['type' => 'user', 'id' => $q['userId'], 'mode' => 'reply'];
            } elseif ($q['posIds']) {
                $inP = implode(',', array_fill(0, count($q['posIds']), '?'));
                $c = $db->prepare("SELECT DISTINCT m.user_id FROM user_department_position_map m
                                   JOIN `user` u ON u.id=m.user_id AND u.state=1
                                   WHERE m.department_id=? AND m.position_id IN ($inP)");
                $c->execute(array_merge([$q['deptId']], $q['posIds']));
                foreach ($c->fetchAll(PDO::FETCH_COLUMN) as $u2) $targets[] = ['type' => 'user', 'id' => (int)$u2, 'mode' => 'reply'];
            }
            if (!$targets) $targets[] = ['type' => 'dept', 'id' => $q['deptId'], 'mode' => 'reply'];

            $who = $q['userId'] > 0 ? '指定人員'
                 : ($q['posNames'] ? ($q['deptName'] . ' ' . implode('／', $q['posNames'])) : $q['deptName']);
            $title = '【品質異常單 ' . $o['abnormal_order_no'] . '】請回覆相關單位意見'
                   . (($o['bom_no'] || $o['part_no']) ? '（' . implode('｜', array_filter([$o['part_no'] ? '料號 ' . $o['part_no'] : '', $o['bom_no'] ? 'BOM ' . $o['bom_no'] : ''])) . '）' : '');
            $body  = "異常單號：{$o['abnormal_order_no']}\n"
                   . "客戶／料號：" . (($o['client_name'] ?: '—') . ' / ' . ($o['part_no'] ?: '—')) . "\n"
                   . "製令／客退單：" . (($o['bom_no'] ?: '—') . ' / ' . ($o['ir_no'] ?: '—')) . "\n"
                   . "異常現象：" . mb_substr((string)$o['abnormal_phenomenon'], 0, 300) . "\n"
                   . "徵詢對象：{$who}"
                   . (count($targets) > 1 ? '（其中一位回覆即可）' : '') . "\n";
            $eventId = eg_qa_insert_event($db, $id, $title, $body, $targets, $deadline, $uid,
                ['url' => '/EGsystem/views/QA/qa_abnormal_form.php?id=' . $id]);
            if ($eventId) $db->prepare("UPDATE qa_abnormal_order_flow SET event_id=? WHERE flow_id=?")->execute([$eventId, $flowId]);
        }
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    $log($id, 'round_add', '', implode('、', array_column($prep, 'deptName')));
    jout(true, ['order' => qab_order($db, $id), 'count' => count($prep)]);
}

case 'round_reply': {
    $o = $mustOrder((int)($_POST['id'] ?? 0));
    $flowId = (int)($_POST['flow_id'] ?? 0);
    $row = null;
    foreach ($o['rounds'] as $r) if ((int)$r['flow_id'] === $flowId) $row = $r;
    if (!$row) jerr('找不到這一輪徵詢');
    if (($row['status'] ?? '') === 'Returned') jerr('這一輪已經回覆過了，請重新整理頁面');
    if (($row['status'] ?? '') === 'Voided') jerr('本單已做出決策，這一輪徵詢已撤銷，不需要再回覆');
    // 可回覆者：被指定的本人／該部門的人／管理員
    $can = $perms['canAdmin'];
    if (!$can && (int)$row['user_id'] > 0) $can = ((int)$row['user_id'] === $uid);
    if (!$can && (int)$row['user_id'] === 0) $can = in_array((int)$row['dept_id'], qab_user_dept_ids($db, $uid), true);
    if (!$can) jerr('這一輪不是指定由您回覆');
    $content = trim((string)($_POST['reply_content'] ?? ''));
    if ($content === '') jerr('請填寫回覆內容');

    $db->prepare("UPDATE qa_abnormal_order_flow SET status='Returned', reply_content=?, replied_by=?, return_date=NOW(), receive_date=COALESCE(receive_date,NOW()) WHERE flow_id=?")
       ->execute([mb_substr($content, 0, 2000), $uid, $flowId]);
    try { eg_qa_retire_event($db, (int)($row['event_id'] ?? 0), $uid); } catch (Throwable $e) {}   // 已有人回覆，同部門其他人的待回覆通知收回
    try { eg_qa_notify_flow_return($db, (int)$o['id'], (string)($row['department_name'] ?? ''), $uid, $content, [(int)($row['asked_by'] ?? 0)]); } catch (Throwable $e) {}
    $log((int)$o['id'], 'round_reply', '', mb_substr($content, 0, 200));
    jout(true, ['order' => qab_order($db, (int)$o['id'])]);
}

case 'round_cancel': {
    $o = $mustOrder((int)($_POST['id'] ?? 0));
    if (!qab_can_ask_order($db, $perms, $o)) jerr('只有這張單指定的決策者（或本人請假時的代理人）可以取消徵詢');
    $flowId = (int)($_POST['flow_id'] ?? 0);
    $row = null;
    foreach ($o['rounds'] as $r) if ((int)$r['flow_id'] === $flowId) $row = $r;
    if (!$row) jerr('找不到這一輪徵詢');
    if (($row['status'] ?? '') === 'Returned') jerr('已經回覆的那一輪不可取消（那是紀錄）');
    if (($row['status'] ?? '') === 'Voided') jerr('這一輪已因決策撤銷（保留紀錄），不需要再取消');
    $db->prepare("DELETE FROM qa_abnormal_order_flow WHERE flow_id=?")->execute([$flowId]);
    try { eg_qa_retire_event($db, (int)($row['event_id'] ?? 0), 0); } catch (Throwable $e) {}   // 徵詢取消，通知一併收回
    $log((int)$o['id'], 'round_cancel', (string)($row['department_name'] ?? ''), '');
    jout(true, ['order' => qab_order($db, (int)$o['id'])]);
}

/* ═══════════ 決策：異常處置方式（業務／品管主管） ═══════════
   2026-09-24 使用者拍板：同一批NG可以依決策拆成好幾張子單（見 qab_save_decision()）；
   「轉總經理裁示」改成獨立開關 escalate_gm，不再混在處置方式選項清單裡，而且是整批同進退
   （不支援部分主管自決、部分轉呈）——勾了就整批不做處置判定，直接轉給總經理決定怎麼拆。 */
case 'save_disposition': {
    $o = $mustOrder((int)($_POST['id'] ?? 0));
    // 自動開立的單，品管部門要先確認說明完成才能送決策——2026-09-24 使用者拍板：不可自動送決策，
    // 一律要有人（品管通知名單成員或異常單管理員）按過「確認完成」（qc_review_by 才有值）才放行。
    if (!empty($o['auto_opened']) && empty($o['qc_review_by'])) {
        jerr('品管部門尚未完成確認說明，無法送出決策；請先在上方「品管確認說明」按下確認完成（或由異常單管理員代為完成）');
    }
    /* 補資料的單（填寫日期在今日往前 N 天以前）由「異常單管理員」在補登簽章區一次補完結果與簽章，
       不必再跑一次正常的決策流程——使用者要求「補登簽章內就可以直接補結果跟內容」。 */
    $bfMode = !empty($o['is_backfill']) && $perms['canBackfill'] && trim((string)($_POST['sign_date'] ?? '')) !== '';
    // 雙層快速決策的第二層（含第二層不在時的代理）用這個入口做決策，權限看 qab_quick_view（唯一判定）
    $qv = qab_quick_view($db, $o, $uid);
    $quickL2 = ($qv['on'] && !$qv['done'] && $qv['layer'] === 'l2' && !empty($qv['can']['decide']));
    if (!$bfMode && !$quickL2 && !qab_can_decide_order($db, $perms, $o)) jerr('這張單指定的決策者是其他人；只有指定的決策者（或本人請假時的代理人）可以決策');
    // 廠內報工開立的快速決策單：決策者要先填異常原因分類才能決策（補資料模式不受限）
    if (!$bfMode && !empty($o['quick_mode']) && (int)($o['pm_report_id'] ?? 0) > 0 && empty($o['cause_ids'])) {
        jerr('報工開立的單，請先在下方「異常原因分類」選擇分類，再做決策', 'CAUSE_REQUIRED');
    }
    $id = (int)$o['id'];
    if (!$bfMode && !qab_can_change_decision($db, $o, $uid, !empty($perms['canAdmin']))) {
        jerr('這張單已經有人做過決策，只有當初決策的人、指定決策者或他們的單位主管可以修改');
    }
    [$signBy, $signAt] = qab_backfill_sign_args($db, $o, $perms, $_POST, $uid);
    $dispNote = $strOrNull($_POST['disposition_note'] ?? '', 2000);
    $escalate = ($bfMode ? false : !empty($_POST['escalate_gm']));   // 補資料不支援轉呈（舊紙本早就決定完了）

    if ($escalate) {
        $db->prepare("DELETE FROM qa_abnormal_opt WHERE order_id=? AND kind='disp'")->execute([$id]);
        $recalled = qab_recall_scrap_notices($db, $id);
        $wasScrap = !empty($o['final']['is_scrap']);   // 先前報廢決策發出的通知已不成立，一併收回
        if ($recalled) $log($id, 'notice_recall', '', $recalled, '決策改為轉呈，收回先前（' . implode('、', $o['disp_names']) . '）決策的通知');
        $db->prepare("UPDATE qa_abnormal_order SET escalate_gm=1, disposition_note=?, disp_decided_by=?, disp_decided_at=?, updated_by=?, updated_at=NOW() WHERE id=?")
           ->execute([$dispNote, $signBy ?: $uid, $signAt ?: (string)$db->query('SELECT NOW()')->fetchColumn(), $uid, $id]);
        try {
            /* 收件人＝最終裁示者。管理員指定了裁示部門時**該部門範圍內的主管全部都要收到**
               （任何一位都可以裁示，只通知代表人的話其他人根本不知道有單在等）；沒指定部門時
               維持原本的「全站最高核准人員」。本人請假時 qab_gm_person() 會解析成代理人。 */
            $gm = qab_gm_person($db, ['log' => true]);
            $gmL = qab_gm_label($db);
            $tids = [];
            if ($gm['id'] > 0) $tids[] = (int)$gm['id'];
            if ($gm['is_delegated'] && $gm['base_id'] > 0) $tids[] = (int)$gm['base_id'];
            foreach ($gm['pool'] as $pp) $tids[] = (int)$pp['id'];
            $targets = [];
            foreach (array_values(array_unique(array_filter($tids))) as $tid) $targets[] = ['type' => 'user', 'id' => $tid, 'mode' => 'read'];
            if ($targets) {
                // 同一張單重複轉呈（取消再轉、連按）時，先收回上一則還沒處理的待裁示／待決策通知，收件人只會看到最新一則
                qab_retire_pending_notices($db, $id, 'gm', 0);
                eg_qa_insert_event($db, $id, '【品質異常單 ' . $o['abnormal_order_no'] . '】待' . $gmL . '裁示',
                    "異常單號：{$o['abnormal_order_no']}\n主管：整批轉呈{$gmL}裁示\n請進入異常單做最終裁示。",
                    $targets, null, $uid, ['url' => '/EGsystem/views/QA/qa_abnormal_form.php?id=' . $id]);
            }
        } catch (Throwable $e) {}
        if (!empty($o['quick_mode']) && !$bfMode) $db->prepare("UPDATE qa_abnormal_order SET disp_by_deputy=? WHERE id=?")->execute([qab_user_in_decider($db, $uid, 'decider') ? 0 : 1, $id]);
        qab_deduct_withdraw($db, $id);   // 撤回報廢時自動帶入、尚未確認的扣款資料
        if ($wasScrap) qab_remake_ensure($db, $id, $uid);   // 不再是報廢：還沒回覆的「補做／不補」作廢並收回通知
        $log($id, 'disposition', implode('、', $o['disp_names']), '（轉' . qab_gm_label($db) . '裁示）');
        jout(true, ['order' => qab_order($db, $id)]);
    }

    $itemsIn = json_decode((string)($_POST['items'] ?? '[]'), true);
    if (!is_array($itemsIn) || !$itemsIn) jerr('請至少勾選一項處置方式');
    $db->prepare("UPDATE qa_abnormal_order SET escalate_gm=0 WHERE id=?")->execute([$id]);
    try {
        $res = qab_save_decision($db, $id, 'disp', $itemsIn, (string)$dispNote, $signBy, $signAt, $uid);
    } catch (Throwable $e) { jerr($e->getMessage()); }
    if (!empty($o['quick_mode']) && !$bfMode) {
        $db->prepare("UPDATE qa_abnormal_order SET disp_by_deputy=? WHERE id=?")->execute([qab_user_in_decider($db, $uid, 'decider') ? 0 : 1, $id]);
        $res['order'] = qab_order($db, $id);
        try { qab_quick_notify_decision($db, $id, array_column($itemsIn, 'opt_id'), $uid, $quickL2 ? '第二層' : '決策者'); } catch (Throwable $e) {}
    } elseif (!$bfMode) {
        try { qab_quick_notify_decision($db, $id, array_column($itemsIn, 'opt_id'), $uid, '決策者'); } catch (Throwable $e) {}
    }
    if ($res['released_scrap_no']) $log($id, 'scrap_no_release', $res['released_scrap_no'], '（處置方式改為非報廢，收回暫時保留的報廢單號）');
    $optMap = qab_option_map($db);
    $itemNames = array_map(function ($it) use ($optMap) { return $optMap[(int)$it['opt_id']]['name'] ?? ''; }, $itemsIn);
    $log($id, 'disposition', implode('、', $o['disp_names']), implode('、', $itemNames) . ($res['children'] ? '（拆分為 ' . count($res['children']) . ' 張子單）' : ''));
    jout(true, ['order' => $res['order']]);
}

/* 撤回處置決策：回到待決策重新判定，並連動收回／補發通知（細節見 qab_withdraw_decision） */
case 'decision_withdraw': {
    $o = $mustOrder((int)($_POST['id'] ?? 0));
    if (!qab_can_change_decision($db, $o, $uid, !empty($perms['canAdmin']))) jerr('只有當初決策的人、指定決策者或他們的單位主管可以撤回決策');
    try { $res = qab_withdraw_decision($db, (int)$o['id'], $uid); }
    catch (Throwable $e) { jerr($e->getMessage()); }
    $log((int)$o['id'], 'disposition_withdraw', implode('、', $o['disp_names']) . (!empty($o['escalate_gm']) ? '（轉呈）' : ''), '撤回決策，收回 ' . $res['recalled'] . ' 則通知' . ($res['informed'] ? '、通知 ' . $res['informed'] . ' 人退回重新決策' : ''));
    jout(true, ['order' => $res['order'], 'recalled' => $res['recalled'], 'informed' => $res['informed']]);
}

/* ═══════════ 總經理裁示 ═══════════ */
case 'save_gm': {
    $o = $mustOrder((int)($_POST['id'] ?? 0));
    $bfMode = !empty($o['is_backfill']) && $perms['canBackfill'] && trim((string)($_POST['sign_date'] ?? '')) !== '';
    if (!$perms['canGm'] && !$bfMode) jerr('您不是最終裁示者（由管理員在「設定 → 其他設定」指定裁示部門與職級門檻；未指定時為組織角色綁定的最高核准人員）');
    $id = (int)$o['id'];
    [$signBy, $signAt] = qab_backfill_sign_args($db, $o, $perms, $_POST, $uid);
    $itemsIn = json_decode((string)($_POST['items'] ?? '[]'), true);
    if (!is_array($itemsIn) || !$itemsIn) jerr('請至少勾選一項裁示');
    // 代理人代簽時要留下來：列印的圖章右下角要加「代」字（ai-rules/18）
    $gmP = qab_gm_person($db);
    $byDeputy = ($gmP['base_id'] > 0 && $gmP['base_id'] !== $uid && $gmP['id'] === $uid) ? 1 : 0;
    if ($signBy) $byDeputy = 0;   // 補登的是「當時那個人自己簽的」，不是代簽
    try {
        $res = qab_save_decision($db, $id, 'gm', $itemsIn, (string)($_POST['gm_note'] ?? ''), $signBy, $signAt, $uid, [
            'gm_deduct' => array_key_exists('gm_deduct', $_POST) ? !empty($_POST['gm_deduct']) : !empty($o['gm_deduct']), 'capa_order_no' => (string)($_POST['capa_order_no'] ?? ''), 'gm_by_deputy' => $byDeputy,
        ]);
    } catch (Throwable $e) { jerr($e->getMessage()); }
    if (!empty($o['quick_mode']) && !$bfMode) {
        try { qab_quick_notify_decision($db, $id, array_column($itemsIn, 'opt_id'), $uid, qab_gm_label($db)); } catch (Throwable $e) {}
    } elseif (!$bfMode) {
        try { qab_quick_notify_decision($db, $id, array_column($itemsIn, 'opt_id'), $uid, qab_gm_label($db)); } catch (Throwable $e) {}
    }
    // 2026-11-02：裁示含「需矯正」且還沒有矯正單 → 自動開立並連結（本張與拆出的子單）
    try {
        $uName = (string)($db->query("SELECT user_cname FROM user WHERE id=" . (int)$uid)->fetchColumn() ?: '');
        $carNo = qab_car_auto_create($db, $id, $uid, $uName);
        if ($carNo !== '') { $log($id, 'capa_auto', '', '自動開立矯正單 ' . $carNo); $res['order'] = qab_order($db, $id); }
        foreach (($res['children'] ?? []) as $ch) { $cid = (int)(is_array($ch) ? ($ch['id'] ?? 0) : $ch); if ($cid) qab_car_auto_create($db, $cid, $uid, $uName); }
    } catch (Throwable $e) {}
    if ($res['released_scrap_no']) $log($id, 'scrap_no_release', $res['released_scrap_no'], '（最終裁示改為非報廢，收回暫時保留的報廢單號）');
    $optMap = qab_option_map($db);
    $itemNames = array_map(function ($it) use ($optMap) { return $optMap[(int)$it['opt_id']]['name'] ?? ''; }, $itemsIn);
    $log($id, 'gm', implode('、', $o['gm_names']), implode('、', $itemNames) . ($res['children'] ? '（拆分為 ' . count($res['children']) . ' 張子單）' : '') . '');
    jout(true, ['order' => $res['order']]);
}

/* ═══════════ 扣款確認 ═══════════ */
case 'deduct_preview': {   // 點開看到「會自動帶入哪些金額」，不寫入
    $oid = (int)($_GET['id'] ?? 0);
    $boms = [];
    if ($oid > 0) { $oo = qab_order($db, $oid); if ($oo) $boms = $oo['bom_list']; }
    if (!$boms) $boms = array_filter([trim((string)($_GET['bom_no'] ?? ''))]);
    jout(true, ['rows' => qab_deduct_autofill($db, $boms), 'boms' => array_values($boms)]);
}

case 'deduct_autofill': {  // 套用自動帶入（只重建 process 列，手動加的「其他」列不動）
    $o = $mustDeductOrder((int)($_POST['id'] ?? 0));
    if (!$perms['canDeductFill']) jerr('沒有填寫扣款金額的權限（紙本：扣款確認表金額由生管填寫）');
    $id = (int)$o['id'];
    $boms = $o['bom_list'];
    if (!$boms) jerr('這張單沒有綁定製令，無法自動帶入製程金額');
    $cnt = qab_deduct_autofill_apply($db, $id, $uid);
    $rows = array_fill(0, $cnt, 1);
    $log($id, 'deduct_autofill', '', '帶入 ' . count($rows) . ' 站製程金額');
    jout(true, ['order' => qab_order($db, $id), 'count' => count($rows)]);
}

case 'deduct_save': {
    $o = $mustDeductOrder((int)($_POST['id'] ?? 0));
    if (!$perms['canDeductFill']) jerr('沒有填寫扣款金額的權限（紙本：扣款確認表金額由生管填寫）');
    $id = (int)$o['id'];
    $rows = json_decode((string)($_POST['rows'] ?? '[]'), true) ?: [];
    // 通知扣款單號：J-＋民國年3碼＋MMDD＋流水3碼（2026-11-02 使用者指定），後面可空一格加註備註
    $dnoChk = trim((string)($_POST['deduct_notify_no'] ?? ''));
    if ($dnoChk !== '') {
        if (!preg_match('/^J-(\d{3})(\d{2})(\d{2})(\d{3})(?:\s.*)?$/su', $dnoChk, $dm) || (int)$dm[2] < 1 || (int)$dm[2] > 12 || (int)$dm[3] < 1 || (int)$dm[3] > 31)
            jerr('通知扣款單號格式要是 J-民國年3碼＋月日4碼＋流水3碼，例如 J-1151030044');
    }
    $rate = $numOrNull($_POST['surcharge_rate'] ?? '');
    if ($rate !== null && ($rate <= 0 || $rate > 10)) jerr('加成請填大於 0 的倍數（例 1.1 表示 ×110%）');

    $db->beginTransaction();
    try {
        // 既有列以 id 更新；沒有 id 的一律當「其他」新增（製程列只能由自動帶入產生，避免有人手打一列假製程）
        $keep = [];
        $upd = $db->prepare("UPDATE qa_abnormal_deduct SET amount=?, note=?, included=?, qty=?, process_name=?, sort_order=? WHERE id=? AND order_id=?");
        $ins = $db->prepare("INSERT INTO qa_abnormal_deduct (order_id,kind,process_name,qty,amount,amount_auto,note,included,sort_order,created_by)
                             VALUES (?,'other',?,?,?,NULL,?,?,?,?)");
        foreach ($rows as $i => $r) {
            $rid = (int)($r['id'] ?? 0);
            $amt = $numOrNull($r['amount'] ?? '');
            $qty = $numOrNull($r['qty'] ?? '');
            $note = $strOrNull($r['note'] ?? '', 255);
            $inc = !empty($r['included']) ? 1 : 0;
            $nm  = $strOrNull($r['process_name'] ?? '', 60);
            if ($rid > 0) {
                $upd->execute([$amt, $note, $inc, $qty, $nm, $i, $rid, $id]);
                $keep[] = $rid;
            } else {
                if ($amt === null && $note === null && $nm === null) continue;
                $ins->execute([$id, $nm, $qty, $amt, $note, $inc, $i, $uid]);
                $keep[] = (int)$db->lastInsertId();
            }
        }
        // 畫面上被刪掉的「其他」列要真的刪除（製程列不在此列，由自動帶入負責）
        $cur = $db->prepare("SELECT id FROM qa_abnormal_deduct WHERE order_id=? AND kind='other'");
        $cur->execute([$id]);
        foreach ($cur->fetchAll(PDO::FETCH_COLUMN) as $cid) {
            if (!in_array((int)$cid, $keep, true)) $db->prepare("DELETE FROM qa_abnormal_deduct WHERE id=?")->execute([(int)$cid]);
        }
        if (array_key_exists('unit_manual', $_POST)) $db->prepare("UPDATE qa_abnormal_order SET deduct_unit_manual=? WHERE id=?")->execute([!empty($_POST['unit_manual']) ? 1 : 0, $id]);
        $db->prepare("UPDATE qa_abnormal_order SET surcharge_rate=?, deduct_qty=?, deduct_unit_amt=?, deduct_exec=?, deduct_notify_no=?, updated_by=?, updated_at=NOW() WHERE id=?")
           ->execute([$rate ?? $o['surcharge_rate'], $numOrNull($_POST['deduct_qty'] ?? ''), $numOrNull($_POST['deduct_unit_amt'] ?? ''),
                      (array_key_exists('deduct_exec', $_POST) ? $strOrNull($_POST['deduct_exec'], 60) : ($o['deduct_exec'] ?? null)), $strOrNull($_POST['deduct_notify_no'] ?? '', 120), $uid, $id]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    $log($id, 'deduct', '', '更新扣款明細');
    // 生管簽章不再於存檔時自動觸發，改按「通知扣款」旁的「確認」鈕（deduct_confirm）
    jout(true, ['order' => qab_order($db, $id)]);
}

case 'deduct_confirm': {   // 生管按「確認」：檢查後自動簽章（生管），並通知核准人員（管理課 會計／主管）
    $o = $mustDeductOrder((int)($_POST['id'] ?? 0));
    if (!$perms['canDeductFill']) jerr('沒有生管確認扣款的權限');
    $id = (int)$o['id'];
    if (!empty($o['deduct_pm_at'])) jout(true, ['order' => qab_order($db, $id)]);   // 已確認過：不重複簽章、不重複通知
    $dn = trim((string)($o['deduct_notify_no'] ?? ''));
    if (!preg_match('/^J-\d{3}(0[1-9]|1[0-2])(0[1-9]|[12]\d|3[01])\d{3}(?:\s.*)?$/su', $dn)) jerr('通知扣款單號格式不正確（J-民國年3碼＋月日4碼＋流水3碼），不能確認');
    $cu = (float)($o['deduct_unit_amt'] ?? 0); $cq = (float)($o['deduct_qty'] ?? 0);
    if (!($cu > 0 && $cq > 0)) jerr('還沒有總扣款金額（扣款單價與數量都要有值），不能確認');
    $hasAmt = false;
    foreach (($o['deducts'] ?? []) as $dr) if (!empty($dr['included']) && $dr['amount'] !== null && (float)$dr['amount'] != 0.0) { $hasAmt = true; break; }
    if (!$hasAmt) jerr('扣款明細沒有計入的金額，不能確認');
    $claim = $db->prepare("UPDATE qa_abnormal_order SET deduct_pm_by=?, deduct_pm_at=NOW() WHERE id=? AND deduct_pm_at IS NULL");
    $claim->execute([$uid, $id]);
    if ($claim->rowCount() > 0) {
        $log($id, 'deduct_pm', '', '生管確認通知扣款 ' . $dn . '，自動簽章');
        try {
            $rate = (float)($o['surcharge_rate'] ?: 1);
            $total = round($cu * $cq * ($rate > 0 ? $rate : 1), 2);
            $targets = array_map(function ($u) { return ['type' => 'user', 'id' => (int)$u, 'mode' => 'sign']; }, qab_deduct_approver_ids($db));   // sign：點開看過不算處理，要等異常單按「核准扣款金額」才完成
            if ($targets) {
                require_once __DIR__ . '/../common/qa_notify.php';
                $no = (string)($o['abnormal_order_no'] ?? '');
                eg_qa_insert_event($db, $id, '請核准扣款金額：' . $no,
                    '異常單 ' . $no . ' 生管已確認扣款：總扣款金額 ' . number_format($total, 2) . ' 元（扣款單價 ' . rtrim(rtrim(number_format($cu, 2, '.', ''), '0'), '.')
                    . ' × 數量 ' . rtrim(rtrim(number_format($cq, 3, '.', ''), '0'), '.') . ' × 加成 ' . $rate . '），通知扣款單號 ' . $dn . '。請到異常單核准。',
                    $targets, null, $uid, ['ref_type' => 'QAB_L1', 'url' => '/EGsystem/views/QA/qa_abnormal_form.php?id=' . $id]);
            }
        } catch (Throwable $e) { error_log('deduct_confirm notify: ' . $e->getMessage()); }
    }
    jout(true, ['order' => qab_order($db, $id)]);
}

case 'deduct_sign': {      // 生管／品管簽章
    $o = $mustDeductOrder((int)($_POST['id'] ?? 0));
    $who = ($_POST['who'] ?? '') === 'qc' ? 'qc' : 'pm';
    if ($who === 'pm' && !$perms['canDeductFill']) jerr('沒有生管簽章的權限');
    if ($who === 'qc' && !$perms['canQcSign'])   jerr('沒有品管簽章的權限');
    $col = $who === 'qc' ? 'deduct_qc' : 'deduct_pm';
    $clear = !empty($_POST['clear']);
    if ($who === 'pm' && !$clear) {   // 生管簽章的條件與自動簽章相同：通知扣款單號格式正確、且已有總扣款金額（單價×數量）
        $dn = trim((string)($o['deduct_notify_no'] ?? ''));
        if (!preg_match('/^J-\d{3}(0[1-9]|1[0-2])(0[1-9]|[12]\d|3[01])\d{3}(?:\s.*)?$/su', $dn)) jerr('通知扣款單號格式不正確（J-民國年3碼＋月日4碼＋流水3碼），不能簽章');
        if (!((float)($o['deduct_unit_amt'] ?? 0) > 0 && (float)($o['deduct_qty'] ?? 0) > 0)) jerr('還沒有總扣款金額（扣款單價與數量都要有值），不能簽章');
    }
    $db->prepare("UPDATE qa_abnormal_order SET {$col}_by=?, {$col}_at=" . ($clear ? 'NULL' : 'NOW()') . " WHERE id=?")
       ->execute([$clear ? null : $uid, (int)$o['id']]);
    $log((int)$o['id'], $col, '', $clear ? '取消簽章' : '簽章');
    jout(true, ['order' => qab_order($db, (int)$o['id'])]);
}

case 'deduct_calc': {   // 總扣款金額＝核准單價 × 數量 × 加成（伺服器端算一次，前端以此為準；診斷資訊寫入 php_error.log 供查前端問題）
    $cu = $numOrNull($_POST['unit'] ?? ''); $cq = $numOrNull($_POST['qty'] ?? ''); $cr = $numOrNull($_POST['rate'] ?? '');
    if ($cr === null || $cr <= 0) $cr = 1.0;
    $ctot = ($cu !== null && $cu > 0 && $cq !== null && $cq > 0) ? round($cu * $cq * $cr, 2) : null;
    $shown = trim((string)($_POST['shown'] ?? ''));
    error_log('DEDUCT_CALC uid=' . $uid . ' order=' . (int)($_POST['id'] ?? 0) . ' ver=' . substr((string)($_POST['ver'] ?? ''), 0, 20)
        . ' unit=' . trim((string)($_POST['unit'] ?? '')) . ' qty=' . trim((string)($_POST['qty'] ?? '')) . ' rate=' . $cr
        . ' server_total=' . ($ctot === null ? 'null' : $ctot) . ' shown_before=' . $shown . ' ua=' . substr((string)($_POST['ua'] ?? ''), 0, 90));
    jout(true, ['total' => $ctot]);
}

case 'rate_default_save': {   // 生管（可填扣款者）設定「預設加成」：之後新開的單帶入這個值，已存的單不受影響
    if (!$perms['canDeductFill'] && !$perms['canAdmin']) jerr('沒有設定預設加成的權限（生管或管理員）');
    $rv = trim((string)($_POST['rate'] ?? ''));
    if ($rv === '' || !is_numeric($rv)) jerr('請填寫加成倍數（數字，例 1.1）');
    $rn = round((float)$rv, 4);
    if ($rn < 1 || $rn > 3) jerr('預設加成要在 1 ~ 3 倍之間（例 1.1 表示 ×110%）');
    qab_setting_set($db, 'surcharge_rate', $rn);
    jout(true, ['rate' => $rn]);
}

case 'deduct_approve': {   // 核准（管理課 會計／主管）
    $o = $mustDeductOrder((int)($_POST['id'] ?? 0), !empty($_POST['clear']));
    if (!$perms['canDeductApprove']) jerr('沒有核准扣款金額的權限（紙本：核准扣款金額由管理課 會計／主管填寫）');
    $clear = !empty($_POST['clear']);
    $db->prepare("UPDATE qa_abnormal_order SET deduct_appr_by=?, deduct_appr_at=" . ($clear ? 'NULL' : 'NOW()') . ", deduct_unit_amt=COALESCE(?,deduct_unit_amt), deduct_qty=COALESCE(?,deduct_qty) WHERE id=?")
       ->execute([$clear ? null : $uid, $numOrNull($_POST['deduct_unit_amt'] ?? ''), $numOrNull($_POST['deduct_qty'] ?? ''), (int)$o['id']]);
    $log((int)$o['id'], 'deduct_approve', '', $clear ? '取消核准' : '核准');
    if (!$clear) {   // 核准完成：把「請核准扣款金額」待辦通知收掉，並幫核准者補上已閱回簽
        try {
            $st = $db->prepare("SELECT id FROM live_event WHERE ref_type='QAB_L1' AND ref_id=? AND title LIKE '請核准扣款金額：%' AND (enddate IS NULL OR enddate >= CURDATE())");
            $st->execute([(int)$o['id']]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $eid) {
                $eid = (int)$eid;
                $db->prepare("UPDATE live_event SET enddate = DATE_SUB(CURDATE(), INTERVAL 1 DAY) WHERE id=?")->execute([$eid]);
                $rs = $db->prepare("SELECT id FROM live_event_response WHERE live_event_id=? AND user_id=?");
                $rs->execute([$eid, $uid]);
                if ($rid = $rs->fetchColumn()) $db->prepare("UPDATE live_event_response SET read_at=COALESCE(read_at,NOW()), signed_at=COALESCE(signed_at,NOW()) WHERE id=?")->execute([$rid]);
                else $db->prepare("INSERT INTO live_event_response (live_event_id, user_id, read_at, signed_at) VALUES (?,?,NOW(),NOW())")->execute([$eid, $uid]);
            }
        } catch (Throwable $e) { error_log('deduct_approve retire notice: ' . $e->getMessage()); }
    }
    jout(true, ['order' => qab_order($db, (int)$o['id'])]);
}

/* ═══════════ 承辦簽章 ═══════════ */
case 'owner_sign': {
    $o = $mustOrder((int)($_POST['id'] ?? 0));
    if (!qab_can_edit_form($db, $perms, $o)) jerr('沒有承辦簽章的權限');
    $clear = !empty($_POST['clear']);
    $db->prepare("UPDATE qa_abnormal_order SET owner_sign_by=?, owner_sign_at=" . ($clear ? 'NULL' : 'NOW()') . " WHERE id=?")
       ->execute([$clear ? null : $uid, (int)$o['id']]);
    jout(true, ['order' => qab_order($db, (int)$o['id'])]);
}

/* ═══════════ 結案／取消結案 ═══════════ */
case 'close': {
    $o = $mustOrder((int)($_POST['id'] ?? 0));
    if (!$perms['canDecide'] && !$perms['canAdmin'] && (int)$o['created_by'] !== $uid) jerr('沒有結案的權限');
    $id = (int)$o['id'];
    // 結案前一定要把該勾的勾好（使用者要求：結案前需要勾選好）
    if (!$o['cause_ids']) jerr('結案前請先勾選「異常原因分類」');
    if (!$o['disp_ids'] && !$o['gm_ids']) jerr('結案前請先完成「異常處置方式」或「' . qab_gm_label($db) . '裁示」');
    if (!empty($o['need_gm'])) jerr('已勾「整批轉呈' . qab_gm_label($db) . '裁示」，要等最終裁示完成才能結案');
    foreach ($o['rounds'] as $r) if (!in_array($r['status'] ?? '', ['Returned', 'Voided'], true)) jerr('還有單位尚未回覆，請等回覆或先取消該輪徵詢');

    $db->beginTransaction();
    try {
        $scrapNo = (string)($o['scrap_no'] ?? '');
        // 最終決策含報廢 → 結案當下配發報廢單號並寫入 DB（後續別的單據要靠它追蹤）
        if ($o['final']['is_scrap'] && $scrapNo === '') {
            $scrapNo = qab_scrap_alloc($db, (string)($o['fill_date'] ?: date('Y-m-d')));
            $db->prepare("UPDATE qa_abnormal_order SET scrap_no=?, scrap_no_at=NOW() WHERE id=?")->execute([$scrapNo, $id]);
        }
        $db->prepare("UPDATE qa_abnormal_order SET is_closed=1, closed_at=NOW(), closed_by=?, updated_by=?, updated_at=NOW() WHERE id=?")
           ->execute([$uid, $uid, $id]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    qab_close_notify_send($db, $id, $uid);   // 結案後通知（開單人／裁決通知對象／決策者加入的人）
    $n = qab_order($db, $id);
    $log($id, 'close', '', '結案' . ($n['scrap_no'] ? ('（報廢單號 ' . $n['scrap_no'] . '）') : ''));
    jout(true, ['order' => $n, 'scrap_no' => (string)$n['scrap_no']]);
}

/* 結案確認畫面：列出結案後會通知哪些人，決策者可加人再結案（2026-10-30） */
case 'close_preview': {
    $o = $mustOrder((int)($_POST['id'] ?? $_GET['id'] ?? 0));
    if (!$perms['canDecide'] && !$perms['canAdmin'] && (int)$o['created_by'] !== $uid) jerr('沒有結案的權限');
    require_once __DIR__ . '/../common/people_lib.php';
    $ppl = [];
    foreach (eg_people_list($db, ['all_posts' => true]) as $p) {
        $ppl[] = ['id' => (int)$p['id'], 'label' => trim(($p['dept_name'] ?? $p['department'] ?? '') . ' ' . ($p['position_name'] ?? $p['position'] ?? '') . ' ' . ($p['name'] ?? ''))];
    }
    jout(true, ['list' => qab_close_notify_list($db, $o, $uid), 'people' => $ppl]);
}

case 'close_notify_save': {
    $o = $mustOrder((int)($_POST['id'] ?? 0));
    if (!$perms['canDecide'] && !$perms['canAdmin'] && (int)$o['created_by'] !== $uid) jerr('沒有權限');
    $ids = json_decode((string)($_POST['uids'] ?? '[]'), true);
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)$ids), function ($v) { return $v > 0; })));
    if ($ids) {
        $in = implode(',', $ids);
        $ok = array_map('intval', $db->query("SELECT id FROM `user` WHERE state=1 AND id IN ($in)")->fetchAll(PDO::FETCH_COLUMN));
        $ids = array_values(array_intersect($ids, $ok));
    }
    $db->prepare("UPDATE qa_abnormal_order SET close_notify_extra=? WHERE id=?")->execute([$ids ? json_encode($ids) : null, (int)$o['id']]);
    $n = qab_order($db, (int)$o['id']);
    jout(true, ['list' => qab_close_notify_list($db, $n, $uid)]);
}

case 'reopen': {
    if (!$perms['canAdmin']) jerr('只有管理員可以取消結案');
    $id = (int)($_POST['id'] ?? 0);
    $o = qab_order($db, $id);
    if (!$o) jerr('找不到這張異常單');
    // 報廢單號刻意不收回：號碼已經配出去、別的單據可能引用了
    $db->prepare("UPDATE qa_abnormal_order SET is_closed=0, closed_at=NULL, closed_by=NULL, updated_by=?, updated_at=NOW() WHERE id=?")
       ->execute([$uid, $id]);
    $log($id, 'reopen', '', '取消結案（報廢單號保留）');
    jout(true, ['order' => qab_order($db, $id)]);
}

/* ═══════════ 報廢後業務回填：補做／不補（2026-11-05）═══════════ */
case 'remake_respond': {
    $o = $mustOrder((int)($_POST['id'] ?? 0), false);   // 結案後業務仍要能回覆
    $mode = (string)($_POST['mode'] ?? '');
    try {
        $res = qab_remake_respond($db, (int)$o['id'], $uid, $mode, [
            'qty' => $_POST['qty'] ?? '', 'note' => $_POST['note'] ?? '', 'part_d_id' => $_POST['part_d_id'] ?? 0,
            'process' => $_POST['process'] ?? '', 'delivery' => $_POST['delivery'] ?? '',
        ], (bool)$perms['canAdmin']);
    } catch (Throwable $e) { jerr($e->getMessage()); }
    $r = $res['row'];
    $log((int)$o['id'], 'remake', '', qab_remake_label($r) . ($res['new_order_id'] ? '（建立訂單 #' . $res['new_order_id'] . '）' : '') . (trim((string)$r['note']) !== '' ? '｜備註：' . $r['note'] : ''));
    $n = qab_order($db, (int)$o['id']);
    jout(true, ['order' => $n, 'new_order_id' => $res['new_order_id']]);
}

case 'remake_update': {
    $o = $mustOrder((int)($_POST['id'] ?? 0), false);
    try {
        $res = qab_remake_update($db, (int)$o['id'], $uid, (string)($_POST['mode'] ?? ''), [
            'qty' => $_POST['qty'] ?? '', 'note' => $_POST['note'] ?? '', 'part_d_id' => $_POST['part_d_id'] ?? 0,
            'process' => $_POST['process'] ?? '', 'delivery' => $_POST['delivery'] ?? '',
        ], (bool)$perms['canAdmin']);
    } catch (Throwable $e) { jerr($e->getMessage()); }
    $r = $res['row'];
    $log((int)$o['id'], 'remake', '', '修改回覆：' . qab_remake_label($r) . ($res['new_order_id'] ? '（訂單 #' . $res['new_order_id'] . '）' : '') . (trim((string)$r['note']) !== '' ? '｜備註：' . $r['note'] : ''));
    jout(true, ['order' => qab_order($db, (int)$o['id']), 'new_order_id' => $res['new_order_id']]);
}

/* 無法判定原訂單時，業務自己挑料號（含客戶，同名料號分屬不同客戶很常見，所以一定要把客戶列出來） */
case 'remake_part_search': {
    $kw = trim((string)($_GET['kw'] ?? ''));
    if ($kw === '') jout(true, ['rows' => []]);
    $st = $db->prepare("SELECT d.d_id, d.D_Setting_Id AS part_no, cl.customer AS client
                        FROM d_setting d LEFT JOIN customer_list cl ON cl.customer_id = d.Customer_Id
                        WHERE d.D_Setting_Id LIKE ? ORDER BY d.d_id DESC LIMIT 20");
    $st->execute(['%' . $kw . '%']);
    jout(true, ['rows' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

/* 右下角提醒：還沒決策／已處理卻忘了結案的單，以及等我回覆補做的單 */
case 'pending_summary': {
    $cnt = ['decide' => 0, 'reply' => 0, 'unclosed' => 0];
    $sample = ['decide' => [], 'unclosed' => []];
    foreach (qab_list($db, ['closed' => 0]) as $r) {
        if (!empty($r['parent_order_id']) && false) continue;
        $c = $r['status']['code'] ?? '';
        if (in_array($c, ['decide', 'gm', 'qcreview'], true)) { $cnt['decide']++; if (count($sample['decide']) < 5) $sample['decide'][] = $r['abnormal_order_no']; }
        elseif ($c === 'reply') $cnt['reply']++;
        elseif (in_array($c, ['deduct', 'ready'], true)) { $cnt['unclosed']++; if (count($sample['unclosed']) < 5) $sample['unclosed'][] = $r['abnormal_order_no']; }
    }
    jout(true, ['count' => $cnt, 'sample' => $sample, 'remake' => qab_remake_pending_for_user($db, $uid)]);
}

/* ═══════════ 搜尋工具 ═══════════ */
case 'search_process': {
    $kw = trim((string)($_GET['kw'] ?? ''));
    $st = $db->prepare("SELECT ProcessNo, ProcessName FROM process_no
                        WHERE (? = '' OR ProcessName LIKE ? OR CAST(ProcessNo AS CHAR) LIKE ?)
                        ORDER BY ProcessNo LIMIT 50");
    $st->execute([$kw, "%$kw%", "%$kw%"]);
    jout(true, ['rows' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

case 'search_vendor': {
    $kw = trim((string)($_GET['kw'] ?? ''));
    $st = $db->prepare("SELECT maker_id_no, maker_id, maker_id_all, internal FROM maker_list
                        WHERE (? = '' OR maker_id LIKE ? OR maker_id_no LIKE ? OR maker_id_all LIKE ?)
                        ORDER BY internal DESC, maker_id_no LIMIT 50");
    $st->execute([$kw, "%$kw%", "%$kw%", "%$kw%"]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) $r['internal'] = (int)($r['internal'] ?? 0);
    jout(true, ['rows' => $rows]);
}

case 'search_ir': {
    $kw = trim((string)($_GET['kw'] ?? ''));
    $st = $db->prepare("SELECT IR_id, IR_no, Client_name, d_id, Qty, IR_date FROM ir_track
                        WHERE (? = '' OR IR_no LIKE ? OR Client_name LIKE ? OR d_id LIKE ?)
                        ORDER BY IR_date DESC, IR_id DESC LIMIT 50");
    $st->execute([$kw, "%$kw%", "%$kw%", "%$kw%"]);
    jout(true, ['rows' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

case 'search_bom': {
    $kw = trim((string)($_GET['kw'] ?? ''));
    $st = $db->prepare("SELECT bom, d_id, Client_Name, sqty, specification FROM bom
                        WHERE (? = '' OR bom LIKE ? OR d_id LIKE ? OR Client_Name LIKE ?)
                        ORDER BY Created_At DESC LIMIT 50");
    $st->execute([$kw, "%$kw%", "%$kw%", "%$kw%"]);
    jout(true, ['rows' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

/* 客戶主檔模糊搜尋——分類「客訴」這種只綁客戶的單要用（編號與簡稱都搜得到）。
   停用的客戶排在後面但仍列出來：補歷史的客訴單時，那家客戶可能已經停用了。 */
case 'search_client': {
    $kw = trim((string)($_GET['kw'] ?? ''));
    $st = $db->prepare("SELECT customer_id, customer, customer_full, is_inactive FROM customer_list
                        WHERE (? = '' OR customer_id LIKE ? OR customer LIKE ? OR customer_full LIKE ?)
                        ORDER BY is_inactive, customer, customer_id LIMIT 50");
    $st->execute([$kw, "%$kw%", "%$kw%", "%$kw%"]);
    jout(true, ['rows' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

/* 分類清單（含「一定要綁什麼」的旗標）——給別的頁面開異常單時用（例 IR_Track 的「開異常單」），
   不要在那些頁面各自查一次 qa_abnormal_cat。 */
case 'cats': {
    jout(true, ['cats' => qab_cats($db, true)]);
}

case 'depts': {
    $rows = $db->query("SELECT id, name AS department_name, parent_id FROM department ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
    jout(true, ['rows' => $rows]);
}

case 'dept_people': {
    $deptId = (int)($_GET['dept_id'] ?? 0);
    if ($deptId <= 0) jout(true, ['rows' => []]);
    $rows = eg_people_list($db, ['dept_ids' => [$deptId], 'all_posts' => true]);
    $out = [];
    foreach ($rows as $r) {
        if ((int)$r['dept_id'] !== $deptId) continue;
        $out[] = ['id' => (int)$r['id'], 'name' => $r['user_cname'], 'position_id' => $r['position_id'],
                  'position_name' => $r['position_name'], 'dept_id' => (int)$r['dept_id'], 'dept_name' => $r['dept_name'],
                  'leave_note' => $r['leave_note']];
    }
    jout(true, ['rows' => $out]);
}

case 'dept_positions': {
    $deptId = (int)($_GET['dept_id'] ?? 0);
    $st = $db->prepare("SELECT DISTINCT p.id, p.name AS position_name, p.sort_order
                        FROM user_department_position_map m
                        JOIN position p ON p.id = m.position_id
                        JOIN `user` u ON u.id = m.user_id AND u.state=1
                        WHERE m.department_id=? ORDER BY p.sort_order, p.id");
    $st->execute([$deptId]);
    jout(true, ['rows' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

/* ═══════════ 管理員設定 ═══════════ */
case 'settings_get': {
    $gmCfg = qab_gm_cfg($db);
    jout(true, [
        'causes'    => qab_cause_tree($db, false),
        'cats'      => qab_cats($db, false),
        // 最終裁示：管理員指定「部門＋職級門檻」，該範圍內的主管任何一位都可以裁示與簽章
        'gm_dept_id'   => $gmCfg['dept_id'],
        'gm_pos_level' => $gmCfg['pos_level'],
        'gm_label'     => qab_gm_label($db),
        'gm_pool'      => qab_gm_people($db),
        'pos_levels'   => qab_pos_level_names($db),   // 職級階梯：哪些職稱算第幾階（設定畫面要列出來）
        'disp_opts' => qab_options($db, 'disp', false),
        'gm_opts'   => qab_options($db, 'gm', false),
        'deciders'  => qab_decider_cfgs($db, 'decider', false),
        'ask_cfg'   => qab_ask_cfg($db),
        'ask_slots' => qab_ask_slots(),
        'gm_person' => qab_gm_person($db),
        'rate'          => qab_default_rate($db),
        'backfill_days' => qab_backfill_days($db),
        'can_admin'     => $perms['canAdmin'],
        // 列印圖章模板（ai-rules/18：沒指定就用系統預設回墨印）
        'stamp_tpl_id'  => (int)qab_setting_get($db, 'stamp_tpl_id', 0),
        'stamp_tpl_ask_id' => (int)qab_setting_get($db, 'stamp_tpl_ask_id', 0),
        'stamp_tpls'    => $db->query("SELECT id, tpl_name FROM stamp_template WHERE is_active=1 ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),
        'list_print_title' => qab_list_print_title($db),
    ]);
}

/* ═══════════ 首頁列表批次月報列印：先問哪一年哪幾個月有資料 ═══════════ */
case 'year_months': {
    $year = (int)($_GET['year'] ?? $_POST['year'] ?? 0);
    if ($year < 2000 || $year > 2100) jerr('年份不正確');
    $st = $db->prepare("SELECT MONTH(COALESCE(fill_date,occurrence_date,DATE(created_at))) m, COUNT(*) c
                         FROM qa_abnormal_order
                         WHERE YEAR(COALESCE(fill_date,occurrence_date,DATE(created_at)))=? AND deleted_at IS NULL
                         GROUP BY m");
    $st->execute([$year]);
    $counts = array_fill(1, 12, 0);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $counts[(int)$r['m']] = (int)$r['c'];
    jout(true, ['year' => $year, 'counts' => $counts]);
}

/* ═══════════ 異常單分類（管理員維護：名稱／單號後綴詞／報工NG自動歸類／啟用／排序） ═══════════ */
/* 最終裁示者：改了部門或職級門檻，**還沒存檔就先看會是誰**（使用者回報：只寫「3 階主管以上」
   看不出是哪些職稱、也看不出實際上誰簽得了）。純讀取、不寫入任何設定。 */
case 'gm_preview': {
    if (!$perms['canAdmin']) jerr('只有管理員可以檢視最終裁示者設定');
    $d = (int)($_POST['gm_dept_id'] ?? $_GET['gm_dept_id'] ?? 0);
    $l = (int)($_POST['gm_pos_level'] ?? $_GET['gm_pos_level'] ?? 3);
    if ($l < 0 || $l > 3) $l = 3;
    jout(true, ['gm_dept_id' => $d, 'gm_pos_level' => $l,
                'gm_label' => qab_gm_label_for($db, $d),
                'gm_pool'  => qab_gm_people($db, $d, $l),
                'pos_levels' => qab_pos_level_names($db)]);
}

case 'cat_save': {
    if (!$perms['canAdmin']) jerr('只有管理員可以維護異常單分類');
    $e = qabSaveCat($db, $_POST);
    if ($e !== '') jerr($e);
    jout(true, ['cat_id' => $GLOBALS['qab_last_abcat_id'] ?? 0, 'cats' => qab_cats($db, false)]);
}

case 'cat_del': {
    if (!$perms['canAdmin']) jerr('只有管理員可以維護異常單分類');
    $catId = (int)($_POST['cat_id'] ?? 0);
    /* 已經有單在用就不給刪（比照處置方式選項的做法）——刪掉的話那些單的分類會變空白、
       清單上憑空多出一區「未指定分類」，而且完全看不出原本是哪一類。請改成「停用」。 */
    $st = $db->prepare("SELECT COUNT(*) FROM qa_abnormal_order WHERE cat_id=?");
    $st->execute([$catId]);
    $used = (int)$st->fetchColumn();
    if ($used > 0) jerr("已有 {$used} 張異常單屬於這個分類，不可刪除；請改成「停用」（既有的單仍看得到，新單不再出現這個選項）");
    $db->prepare("DELETE FROM qa_abnormal_cat WHERE cat_id=?")->execute([$catId]);
    jout(true, ['cats' => qab_cats($db, false)]);
}

case 'cause_save': {
    if (!$perms['canAdmin']) jerr('只有管理員可以維護異常原因分類');
    $e = qabSaveCause($db, $_POST);
    if ($e !== '') jerr($e);
    jout(true, ['cat_id' => $GLOBALS['qab_last_cat_id'] ?? 0, 'causes' => qab_cause_tree($db, false)]);
}

/* ═══════════ 一鍵存檔：四張設定表共用一支，逐列套用「存一列」的同一份規則 ═══════════ */
case 'cfg_save_all': {
    if (!$perms['canAdmin']) jerr('只有管理員可以維護設定');
    $what = (string)($_POST['what'] ?? '');
    if (!in_array($what, ['cause', 'cat', 'disp', 'gm', 'decider'], true)) jerr('不支援的設定種類');
    $rows = json_decode((string)($_POST['rows'] ?? '[]'), true);
    if (!is_array($rows)) jerr('資料格式不正確');

    $done = 0; $errs = [];
    $db->beginTransaction();
    try {
        foreach ($rows as $i => $row) {
            if (!is_array($row)) continue;
            if ($what === 'cause')       $e = qabSaveCause($db, $row);
            elseif ($what === 'cat')     $e = qabSaveCat($db, $row);
            elseif ($what === 'decider') $e = qabSaveDecider($db, $row);
            else                         $e = qabSaveOpt($db, $row, $what);
            if ($e !== '') $errs[] = '第 ' . ($i + 1) . ' 列：' . $e;
            else $done++;
        }
        /* 有任何一列不合法就整批不寫入：存一半會讓畫面與資料庫對不起來，
           而且使用者按一次「一鍵存檔」根本看不出是哪幾列沒存到。 */
        if ($errs) {
            $db->rollBack();
            jerr('整批未儲存（有 ' . count($errs) . ' 列不合法）：' . "\n" . implode("\n", array_slice($errs, 0, 8)));
        }
        $db->commit();
    } catch (Throwable $ex) { if ($db->inTransaction()) $db->rollBack(); throw $ex; }

    jout(true, ['saved' => $done,
                'causes'    => qab_cause_tree($db, false),
                'cats'      => qab_cats($db, false),
                'disp_opts' => qab_options($db, 'disp', false),
                'gm_opts'   => qab_options($db, 'gm', false),
                'deciders'  => qab_decider_cfgs($db, 'decider', false),
                'gm_person' => qab_gm_person($db)]);
}

/* 這個分類（含底下子孫）被哪幾張異常單／矯正單選用了——改名與刪除前都會先問一次。
   唯一實作在 qab_cause_usage()，畫面只負責顯示。 */
case 'cause_usage': {
    if (!$perms['canAdmin']) jerr('只有管理員可以維護異常原因分類');
    $catId = (int)($_POST['cat_id'] ?? $_GET['cat_id'] ?? 0);
    if ($catId <= 0) jerr('請指定分類');
    $map = qab_cause_map($db);
    if (!isset($map[$catId])) jerr('分類不存在，請重新整理後再試');
    $st = $db->prepare("SELECT COUNT(*) FROM qa_cause_cat WHERE parent_id=?"); $st->execute([$catId]);
    jout(true, [
        'cat_id'    => $catId,
        'path'      => $map[$catId]['path'],
        'kids'      => (int)$st->fetchColumn(),
        'usage'     => qab_cause_usage($db, $catId, true),      // 含子孫
        'usage_self' => qab_cause_usage($db, $catId, false),    // 只有自己
    ]);
}

/* 刪除分類：有單據選用時一定要指定「移轉到哪一個分類」，移轉與刪除包在同一個交易裡。
   使用者要求「詢問是否轉到別的選項，設定完直接自動全部移轉」——所以不再像舊版直接擋下。 */
case 'cause_del': {
    if (!$perms['canAdmin']) jerr('只有管理員可以維護異常原因分類');
    $catId = (int)($_POST['cat_id'] ?? 0);
    $toId  = (int)($_POST['to_cat_id'] ?? 0);
    $map   = qab_cause_map($db);
    if (!isset($map[$catId])) jerr('分類不存在，請重新整理後再試');

    $st = $db->prepare("SELECT COUNT(*) FROM qa_cause_cat WHERE parent_id=?"); $st->execute([$catId]);
    if ((int)$st->fetchColumn() > 0) jerr('這個分類底下還有下層分類，請先刪除或移走下層，再刪除它');

    $usage = qab_cause_usage($db, $catId, true);
    if ($usage['total'] > 0) {
        if ($toId <= 0) {
            // 前端正常情況下會先問過；直打 API 或畫面沒刷新時由這裡擋下並回報現況
            jout(false, ['need_transfer' => true, 'usage' => $usage,
                         'message' => '已有 ' . $usage['total'] . ' 張單據選用這個分類，請先指定要移轉到哪一個分類']);
        }
        if (!isset($map[$toId]))  jerr('要移轉到的分類不存在，請重新整理後再選');
        if ($toId === $catId)     jerr('不可以移轉到自己');
        // 移轉目標若在自己底下，刪完之後一樣會不見（這裡子孫已擋在前面，仍再防一次）
        if (in_array($toId, qab_cause_subtree_ids($db, $catId), true)) jerr('不可以移轉到自己底下的分類');
    }

    $moved = ['ab' => 0, 'car' => 0, 'car_cache' => 0];
    $db->beginTransaction();
    try {
        if ($usage['total'] > 0) $moved = qab_cause_transfer($db, [$catId], $toId);
        $db->prepare("DELETE FROM qa_cause_cat WHERE cat_id=?")->execute([$catId]);
        $db->commit();
    } catch (Throwable $ex) { if ($db->inTransaction()) $db->rollBack(); throw $ex; }

    jout(true, [
        'causes'   => qab_cause_tree($db, false),
        'moved'    => $moved,
        'moved_to' => $toId > 0 ? ($map[$toId]['path'] ?? '') : '',
        'deleted'  => $map[$catId]['path'],
    ]);
}

/* 同一層之內上下移（取代舊設定頁的拖曳排序；挑選畫面是大方塊，拖曳不好操作） */
case 'cause_move': {
    if (!$perms['canAdmin']) jerr('只有管理員可以維護異常原因分類');
    $catId = (int)($_POST['cat_id'] ?? 0);
    $dir   = ($_POST['dir'] ?? '') === 'down' ? 1 : -1;
    $map   = qab_cause_map($db);
    if (!isset($map[$catId])) jerr('分類不存在，請重新整理後再試');

    // 同一層的兄弟依目前順序排好，跟隔壁那一個互換位置後整層重新編號（10,20,30…）
    $pid = $map[$catId]['parent_id'];
    $sib = [];
    foreach ($map as $r) if ((string)$r['parent_id'] === (string)$pid) $sib[] = $r;
    usort($sib, function ($a, $b) {
        if ($a['sort_order'] === $b['sort_order']) return $a['cat_id'] <=> $b['cat_id'];
        return $a['sort_order'] <=> $b['sort_order'];
    });
    $idx = -1;
    foreach ($sib as $i => $r) if ((int)$r['cat_id'] === $catId) { $idx = $i; break; }
    $swap = $idx + $dir;
    if ($idx < 0 || $swap < 0 || $swap >= count($sib)) jout(true, ['causes' => qab_cause_tree($db, false), 'moved' => 0]);
    $tmp = $sib[$idx]; $sib[$idx] = $sib[$swap]; $sib[$swap] = $tmp;

    $db->beginTransaction();
    try {
        $up = $db->prepare("UPDATE qa_cause_cat SET sort_order=? WHERE cat_id=?");
        foreach ($sib as $i => $r) $up->execute([($i + 1) * 10, (int)$r['cat_id']]);
        $db->commit();
    } catch (Throwable $ex) { if ($db->inTransaction()) $db->rollBack(); throw $ex; }
    jout(true, ['causes' => qab_cause_tree($db, false), 'moved' => 1]);
}

case 'opt_save': {
    if (!$perms['canAdmin']) jerr('只有管理員可以維護處置方式與裁示選項');
    $kind = ($_POST['kind'] ?? '') === 'gm' ? 'gm' : 'disp';
    $e = qabSaveOpt($db, $_POST, $kind);
    if ($e !== '') jerr($e);
    jout(true, ['opt_id' => $GLOBALS['qab_last_opt_id'] ?? 0,
                'disp_opts' => qab_options($db, 'disp', false), 'gm_opts' => qab_options($db, 'gm', false)]);
}

case 'opt_del': {
    if (!$perms['canAdmin']) jerr('只有管理員可以維護處置方式與裁示選項');
    $optId = (int)($_POST['opt_id'] ?? 0);
    $st = $db->prepare("SELECT COUNT(*) FROM qa_abnormal_opt WHERE opt_id=?"); $st->execute([$optId]);
    $used = (int)$st->fetchColumn();
    if ($used > 0) jerr("已有 {$used} 張異常單勾選這個選項，不可刪除；請改成「停用」");
    $db->prepare("DELETE FROM qa_option WHERE opt_id=?")->execute([$optId]);
    jout(true, ['disp_opts' => qab_options($db, 'disp', false), 'gm_opts' => qab_options($db, 'gm', false)]);
}

case 'decider_save': {
    if (!$perms['canAdmin']) jerr('只有管理員可以設定決策者範圍');
    $e = qabSaveDecider($db, $_POST);
    if ($e !== '') jerr($e);
    jout(true, ['cfg_id' => $GLOBALS['qab_last_cfg_id'] ?? 0, 'deciders' => qab_decider_cfgs($db, 'decider', false)]);
}

case 'decider_del': {
    if (!$perms['canAdmin']) jerr('只有管理員可以設定決策者範圍');
    $db->prepare("DELETE FROM qa_decider_cfg WHERE cfg_id=?")->execute([(int)($_POST['cfg_id'] ?? 0)]);
    jout(true, ['deciders' => qab_decider_cfgs($db, 'decider', false)]);
}

case 'decider_people': {   // 設定畫面上即時顯示「這一列目前涵蓋誰」
    $cfgId = (int)($_GET['cfg_id'] ?? 0);
    $all = array_merge(qab_decider_cfgs($db, 'decider', false), qab_decider_cfgs($db, 'top', false));
    foreach ($all as $c) if ((int)$c['cfg_id'] === $cfgId) {
        $ppl = qab_decider_people($db, $c);
        $out = [];
        foreach ($ppl as $p) $out[] = ['id' => (int)$p['id'], 'name' => $p['user_cname'],
                                       'dept_name' => $p['dept_name'], 'position_name' => $p['position_name']];
        jout(true, ['rows' => $out]);
    }
    jout(true, ['rows' => []]);
}

/* ═══════════ 管理員設定：自動開立異常單要通知哪幾位品管部門人員 ═══════════ */
case 'qc_notify_meta': {   // 讀取用：候選人（品管部門在職成員）＋目前已選名單，設定頁與一般畫面皆可用
    jout(true, ['candidates' => array_map(function ($p) {
        return ['id' => (int)$p['id'], 'name' => $p['user_cname'], 'dept_name' => $p['dept_name'], 'position_name' => $p['position_name']];
    }, qab_auto_qc_notify_candidates($db)), 'selected' => qab_auto_qc_notify_list($db)]);
}
case 'deduct_notify_meta': {   // 扣款填寫通知對象：候選（生管＋業務部門在職人員）與目前已選；沒選＝整個生管部門
    jout(true, ['candidates' => array_map(function ($p) {
        return ['id' => (int)$p['id'], 'name' => $p['user_cname'], 'dept_name' => $p['dept_name'], 'position_name' => $p['position_name']];
    }, qab_deduct_notify_candidates($db)), 'selected' => array_values(array_map('intval', (array)qab_setting_get($db, 'deduct_notify_users', [])))]);
}
case 'deduct_notify_save': {
    if (!$perms['canAdmin']) jerr('只有管理員可以設定扣款填寫的通知對象');
    $valid = [];
    foreach (qab_deduct_notify_candidates($db) as $p) $valid[(int)$p['id']] = 1;
    $ids = array_values(array_unique(array_filter(array_map('intval', json_decode((string)($_POST['user_ids'] ?? '[]'), true) ?: []), function ($u) use ($valid) { return isset($valid[$u]); })));
    qab_setting_set($db, 'deduct_notify_users', $ids);
    jout(true, ['selected' => $ids]);
}
case 'cause_edit_meta': {   // 異常原因額外可填人員：候選＝全公司在職（一職務一列）與目前已選
    require_once __DIR__ . '/../common/people_lib.php';
    $sel = qab_cause_extra_users($db);
    $cands = eg_people_list($db, ['all_posts' => true]);
    jout(true, ['candidates' => array_map(function ($p) {
        return ['id' => (int)$p['id'], 'name' => $p['user_cname'], 'dept_name' => $p['dept_name'] ?? '', 'position_name' => $p['position_name'] ?? ''];
    }, $cands), 'selected' => $sel]);
}
case 'cause_edit_save': {
    if (!$perms['canAdmin']) jerr('只有管理員可以設定異常原因的額外可填人員');
    require_once __DIR__ . '/../common/people_lib.php';
    $valid = [];
    foreach (eg_people_list($db, ['all_posts' => true]) as $p) $valid[(int)$p['id']] = 1;
    $ids = array_values(array_unique(array_filter(array_map('intval', json_decode((string)($_POST['user_ids'] ?? '[]'), true) ?: []), function ($u) use ($valid) { return isset($valid[$u]); })));
    qab_setting_set($db, 'cause_edit_users', $ids);
    jout(true, ['selected' => $ids]);
}
case 'qc_notify_save': {
    if (!$perms['canAdmin']) jerr('只有管理員可以設定自動開立異常單的品管通知名單');
    $ids = array_values(array_unique(array_map('intval', json_decode((string)($_POST['user_ids'] ?? '[]'), true) ?: [])));
    $rows = qab_auto_qc_notify_save($db, $ids);
    jout(true, ['selected' => $rows]);
}

/* ═══════════ 異常單附件（貼圖／拖曳／選檔都走這裡；2026-10-29） ═══════════
   誰能傳：看得到這張單的人（含被徵詢單位、第一／二層）；結案後不可再傳。實體檔存統一附件根目錄，DB 只存相對路徑。 */
/* 扣款確認／報廢補做不補各有自己的附件區（field_type='deduct'／'remake'，2026-12-17）；
   沒帶 kind＝原本的異常單附件區，只是改成不含這兩種，其餘行為不變。 */
case 'att_list': {
    $oid = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
    if ($oid <= 0 || !qab_can_view_order($db, $perms, $oid)) jerr('沒有檢視附件的權限');
    $kind = (string)($_GET['kind'] ?? $_POST['kind'] ?? '');
    if ($kind !== '' && !in_array($kind, $qaAttKinds, true)) jerr('附件種類不正確');
    $qaAttDescEnsure();
    $kindSql = $kind !== '' ? "AND a.field_type=" . $db->quote($kind) : "AND a.field_type NOT IN ('deduct','remake')";
    $st = $db->prepare("SELECT a.id, a.file_name, a.original_filename, a.file_size, a.created_by, a.created_at, a.description, u.user_cname
                          FROM qa_abnormal_attachments a LEFT JOIN `user` u ON u.id=a.created_by
                         WHERE a.abnormal_order_id=? $kindSql ORDER BY a.id");
    $st->execute([$oid]);
    $canUp = true;
    if ($kind !== '') { $oo = qab_order($db, $oid); $canUp = $oo ? (bool)$qaAttCanUp($kind, $oo) : false; }
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $nm = (string)($r['original_filename'] ?: $r['file_name']);
        $ext = strtolower(pathinfo($nm, PATHINFO_EXTENSION));
        $rows[] = ['id' => (int)$r['id'], 'name' => $nm, 'ext' => $ext, 'is_image' => in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true) ? 1 : 0,
                   'size' => (int)$r['file_size'], 'desc' => (string)($r['description'] ?? ''), 'by' => (string)$r['user_cname'], 'at' => (string)$r['created_at'],
                   'can_del' => ((int)$r['created_by'] === $uid || $perms['canAdmin']) ? 1 : 0];
    }
    jout(true, ['rows' => $rows, 'can_up' => $canUp ? 1 : 0]);
}
case 'att_upload': {
    $kind = (string)($_POST['kind'] ?? '');
    if ($kind !== '' && !in_array($kind, $qaAttKinds, true)) jerr('附件種類不正確');
    $o = $mustOrder((int)($_POST['id'] ?? 0), $kind === '');   // 扣款／補做這兩區結案後還要填，所以不擋已結案
    if (!qab_can_view_order($db, $perms, (int)$o['id'])) jerr('沒有上傳附件的權限');
    if ($kind !== '' && !$qaAttCanUp($kind, $o)) jerr('只有可填寫這個區塊的人才能上傳附件');
    $qaAttDescEnsure();
    $desc = mb_substr(trim((string)($_POST['description'] ?? '')), 0, 255);
    require_once __DIR__ . '/../common/attachment_lib.php';
    $f = $_FILES['file'] ?? [];
    $v = eg_att_validate_upload($f);
    if (!$v['ok']) jerr($v['msg']);
    $orderNo = preg_replace('/[^\w\-]/u', '_', (string)$o['abnormal_order_no']);
    $dir = qab_att_root($db) . $orderNo;
    require_once __DIR__ . '/../common/attach_lib.php';
    if (!eg_attach_ensure_dir($dir)) jerr('無法建立附件資料夾，請聯絡管理員確認 NAS 路徑');
    $orig = mb_substr(basename((string)$f['name']), 0, 200);
    $base = mb_substr(preg_replace('/[^\w\x{4e00}-\x{9fff}]/u', '_', pathinfo($orig, PATHINFO_FILENAME)), 0, 60) ?: 'file';
    $newName = $base . '_' . date('His') . substr((string)mt_rand(100, 999), 0, 3) . '.' . $v['ext'];
    $dest = rtrim($dir, '\\/') . DIRECTORY_SEPARATOR . $newName;
    if (!move_uploaded_file($f['tmp_name'], $dest)) jerr('檔案儲存失敗');
    $rel = $orderNo . '/' . $newName;
    $db->prepare("INSERT INTO qa_abnormal_attachments (abnormal_order_id, field_type, file_name, file_path, original_filename, file_size, created_by, description)
                  VALUES (?,?,?,?,?,?,?,?)")->execute([(int)$o['id'], $kind !== '' ? $kind : 'phenomenon', $newName, $rel, $orig, (int)$f['size'], $uid, $desc !== '' ? $desc : null]);
    $aid = (int)$db->lastInsertId();
    $log((int)$o['id'], 'attach', '', '上傳附件：' . $orig);
    jout(true, ['id' => $aid]);
}
case 'att_delete': {
    $aid = (int)($_POST['att_id'] ?? 0);
    $st = $db->prepare("SELECT abnormal_order_id, file_path, created_by, original_filename, field_type FROM qa_abnormal_attachments WHERE id=?");
    $st->execute([$aid]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if (!$a) jerr('找不到這個附件');
    $o = $mustOrder((int)$a['abnormal_order_id'], !in_array((string)$a['field_type'], $qaAttKinds, true));
    if ((int)$a['created_by'] !== $uid && !$perms['canAdmin']) jerr('只有上傳者或管理員可以刪除附件');
    $abs = qab_att_abs($db, (string)$a['file_path']);
    $db->prepare("DELETE FROM qa_abnormal_attachments WHERE id=?")->execute([$aid]);
    if (is_file($abs)) @unlink($abs);
    $log((int)$o['id'], 'attach', '刪除附件：' . (string)$a['original_filename'], '');
    jout(true, []);
}
case 'att_desc_save': {
    $aid = (int)($_POST['att_id'] ?? 0);
    $st = $db->prepare("SELECT abnormal_order_id, created_by, field_type FROM qa_abnormal_attachments WHERE id=?");
    $st->execute([$aid]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if (!$a) jerr('找不到這個附件');
    $isK = in_array((string)$a['field_type'], $qaAttKinds, true);
    $o = $mustOrder((int)$a['abnormal_order_id'], !$isK);
    if (!qab_can_view_order($db, $perms, (int)$o['id'])) jerr('沒有修改附件說明的權限');
    if ((int)$a['created_by'] !== $uid && !$perms['canAdmin']) jerr('只有上傳者或管理員可以修改附件說明');
    $qaAttDescEnsure();
    $desc = mb_substr(trim((string)($_POST['description'] ?? '')), 0, 255);
    $db->prepare("UPDATE qa_abnormal_attachments SET description=? WHERE id=?")->execute([$desc !== '' ? $desc : null, $aid]);
    jout(true, []);
}

/* ═══════════ 雙層快速決策設定（管理員；2026-10-29） ═══════════ */
case 'quick_meta': {
    if (!$perms['canAdmin']) jerr('只有管理員可以檢視雙層快速決策設定');
    jout(true, qab_quick_meta($db));
}
case 'quick_save': {
    if (!$perms['canAdmin']) jerr('只有管理員可以設定雙層快速決策');
    $in = json_decode((string)($_POST['cfg'] ?? '[]'), true);
    if (!is_array($in)) jerr('設定內容格式錯誤');
    try { $cfg = qab_quick_cfg_save($db, $in); } catch (Throwable $e) { jerr($e->getMessage()); }
    $log(0, 'quick_cfg', '', '雙層快速決策設定已更新（自動開立：' . ($cfg['enabled'] ? '開' : '關') . '）');
    jout(true, ['cfg' => $cfg]);
}

/* ═══════════ 品管確認說明（自動開立單的關卡；名單成員或管理員皆可） ═══════════ */
case 'qc_review_complete': {
    $o = $mustOrder((int)($_POST['id'] ?? 0));
    if (empty($o['auto_opened'])) jerr('只有自動開立的單需要這一步');
    if (!empty($o['qc_review_by'])) jerr('這張單已經確認過了，請重新整理頁面');
    if (empty($perms['canQcNotify'])) jerr('您不在品管通知名單內（由管理員在設定加入），無法標記確認');
    $db->prepare("UPDATE qa_abnormal_order SET qc_review_by=?, qc_review_at=NOW(), updated_by=?, updated_at=NOW() WHERE id=?")
       ->execute([$uid, $uid, (int)$o['id']]);
    $log((int)$o['id'], 'qc_review', '', '品管確認說明完成');
    $fresh = qab_order($db, (int)$o['id']);
    // 品管確認完成後這張單多半立刻變成「待決策」——2026-09-24 使用者回報：原本這一步之後設定的
    // 決策主管完全收不到通知，只能靠自己回來翻清單才會發現；沒有輪次卡著、也還沒有處置/裁示時才通知。
    if (($fresh['status']['code'] ?? '') === 'decide') {
        try { qab_notify_decider($db, (int)$o['id'], $fresh); } catch (Throwable $e) {}
    }
    jout(true, ['order' => $fresh]);
}
case 'qc_review_clear': {   // 管理員：確認錯了要重來，或要重新指定簽章者
    $o = $mustOrder((int)($_POST['id'] ?? 0));
    if (!$perms['canAdmin']) jerr('只有異常單管理員可以清除品管確認');
    $db->prepare("UPDATE qa_abnormal_order SET qc_review_by=NULL, qc_review_at=NULL, updated_by=?, updated_at=NOW() WHERE id=?")
       ->execute([$uid, (int)$o['id']]);
    $log((int)$o['id'], 'qc_review', '（清除）', '');
    jout(true, ['order' => qab_order($db, (int)$o['id'])]);
}

/* ═══════════ 管理員「代填代簽」解鎖：驗一次操作確認密碼，接下來 30 分鐘可連續代填這張單 ═══════════ */
case 'qab_admin_unlock': {
    $o = $mustOrder((int)($_POST['id'] ?? 0));
    if (!$perms['canBackfill']) jerr('只有「異常單管理員」可以代填代簽');
    $pwChk = eg_confirm_password_verify_scoped($db, $uid, (string)($_POST['confirm_password'] ?? ''), 'qab_admin_auto_sign');
    if (empty($pwChk['ok'])) jerr($pwChk['msg'] ?? '操作確認密碼錯誤', 403);
    qab_admin_unlock_mark($uid, (int)$o['id']);
    jout(true, ['unlocked' => 1, 'ttl' => QAB_ADMIN_UNLOCK_TTL]);
}

/* ═══════════ 補資料：逐格指定簽章人員與印章日期（2026-09-24 起也開放自動開立的單） ═══════════ */
case 'sign_set': {
    $o = $mustOrder((int)($_POST['id'] ?? 0));
    if (!$perms['canBackfill']) jerr('只有「異常單管理員」可以補登簽章');
    $genuineBackfill = !empty($o['is_backfill']);
    if (!$genuineBackfill && empty($o['auto_opened'])) {
        jerr('這張單的日期在最近 ' . qab_backfill_days($db) . ' 天內、也不是自動開立，不算補資料；請由各關卡的人自己按簽章鈕');
    }
    /* 真正的補資料（舊紙本）沿用既有規則不必密碼；但「自動開立、非補資料」是管理員代替現行、當下的
       流程蓋章，使用者拍板要多一道操作確認密碼把關，避免順手就把系統自動走的簽核繞過去。
       密碼驗證改成「先解鎖」（qab_admin_unlock，30分鐘內有效），不必每存一格就再輸入一次密碼，
       才符合使用者說的「一次代為全部填寫與自動簽核」。 */
    if (!$genuineBackfill && !qab_admin_unlock_valid($uid, (int)$o['id'])) {
        jerr('請先輸入操作確認密碼解鎖後再代填代簽', 'NEED_UNLOCK');
    }
    $slots = qab_sign_slots();
    $slot  = (string)($_POST['slot'] ?? '');
    if (!isset($slots[$slot])) jerr('不支援的簽章格');
    $col = $slots[$slot];

    if (!empty($_POST['clear'])) {
        $db->prepare("UPDATE qa_abnormal_order SET {$col['by']}=NULL, {$col['at']}=NULL WHERE id=?")->execute([(int)$o['id']]);
        $log((int)$o['id'], 'sign_' . $slot, (string)($o['signs'][$slot]['name'] ?? ''), '（清除）');
        jout(true, ['order' => qab_order($db, (int)$o['id'])]);
    }

    $who  = (int)($_POST['user_id'] ?? 0);
    $date = trim((string)($_POST['date'] ?? ''));
    if ($who <= 0) jerr('請選擇補章人員');
    if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $date)) jerr('請選擇印章日期');
    if ($date > date('Y-m-d')) jerr('印章日期不可以是未來');
    // ai-rules/22：補歷史單據一律以「單據當時」判定在職，當時在職、現已離職的人也要選得到
    if (!qab_user_asof_ok($db, $who, $date)) jerr('選擇的人員在 ' . $date . ' 並不在職，請改選當時在職的人');

    // qcreview 格可以在同一次順便補上異常現象的補充說明（管理員代填內容＋簽核一次完成）
    $pheSet = false; $phenomenonNew = null;
    if ($slot === 'qcreview' && array_key_exists('phenomenon_note', $_POST)) {
        $note = trim((string)$_POST['phenomenon_note']);
        if ($note !== '') {
            $phenomenonNew = trim(((string)($o['abnormal_phenomenon'] ?? '')) . '；' . $note);
            qab_phenomenon_check_base($phenomenonNew, $o['auto_phenomenon_base'] ?? null);
            $pheSet = true;
        }
    }

    $ts = qab_backfill_time($db, $o, $date);
    $db->beginTransaction();
    try {
        if ($pheSet) {
            $db->prepare("UPDATE qa_abnormal_order SET {$col['by']}=?, {$col['at']}=?, abnormal_phenomenon=?, updated_by=?, updated_at=NOW() WHERE id=?")
               ->execute([$who, $ts, mb_substr($phenomenonNew, 0, 2000), $uid, (int)$o['id']]);
        } else {
            $db->prepare("UPDATE qa_abnormal_order SET {$col['by']}=?, {$col['at']}=?, updated_by=?, updated_at=NOW() WHERE id=?")
               ->execute([$who, $ts, $uid, (int)$o['id']]);
        }
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    $log((int)$o['id'], 'sign_' . $slot, '', $date . ' #' . $who . ($pheSet ? '（含補充異常現象說明）' : ''));
    jout(true, ['order' => qab_order($db, (int)$o['id'])]);
}

case 'people_asof': {   // 補登用的人員清單：以該日期回推當時在職者與當時的部門職稱（ai-rules/22 第5坑）
    $date = trim((string)($_GET['date'] ?? ''));
    if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $date)) $date = date('Y-m-d');
    $rows = eg_people_list_asof($db, ['all_posts' => true], $date);
    $out = [];
    foreach ($rows as $r) {
        $out[] = ['id' => (int)$r['id'], 'name' => $r['user_cname'],
                  'dept_name' => $r['dept_name'], 'position_name' => $r['position_name']];
    }
    jout(true, ['rows' => $out, 'date' => $date]);
}

case 'suggest_sample': {   // 依抽樣規則算「這個批量建議抽驗幾件」（與線上檢驗同一支函式）
    $q = (int)($_GET['qty'] ?? 0);
    jout(true, ['qty' => $q, 'sample' => $q > 0 ? qc_suggest_sample_qty($db, $q) : 0]);
}

case 'positions': {
    $rows = $db->query("SELECT id, name AS position_name FROM position ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
    jout(true, ['rows' => $rows]);
}

/* ═══════════ 刪除（軟刪除）與還原：只有異常單管理員 ═══════════ */
case 'order_delete': {
    if (!$perms['canAdmin']) jerr('只有異常單管理員可以刪除異常單');
    $id = (int)($_POST['id'] ?? 0);
    $o = qab_order($db, $id);
    if (!$o) jerr('找不到這張異常單');
    if ($o['deleted_at']) jerr('這張單已經是刪除狀態');
    $reason = trim((string)($_POST['reason'] ?? ''));
    if ($reason === '') jerr('請填寫刪除原因（刪除一定要留紀錄）');
    // 2026-10-07 使用者交辦：自動開立的單背後還連著別處的資料（報工紀錄／線上檢驗紀錄），
    // 一般管理員刪除容易造成前後不一致，只有「全站管理員」輸入操作確認密碼才能刪。
    if (!empty($o['auto_opened'])) {
        if (!$perms['isAdmin']) jerr('這張單是系統自動開立的，只有系統管理員可以刪除（避免報工紀錄或線上檢驗紀錄還連著它，造成資料前後不一致）', 'NEED_ADMIN');
        $pwChk = eg_confirm_password_verify_scoped($db, $uid, (string)($_POST['confirm_password'] ?? ''), 'qab_order_delete_auto');
        if (empty($pwChk['ok'])) jerr($pwChk['msg'] ?? '操作確認密碼錯誤', 'NEED_PASSWORD');
    }
    // 這張單累積歸入的報工（pm_process_daily_report.abnormal_order_id 指到它的那幾筆）刪除時一併
    // 解除連結，這批NG才會重新變成「尚未歸入」，回到補開/自動開立可以重新處理的狀態——2026-09-24
    // 使用者交辦：異常單被刪除，報工紀錄查詢頁的「異常單」欄也要跟著移除，不能繼續連著一張已刪除的單。
    // report_id 清單寫進 snapshot，還原時只把「目前仍未被其他單認領」的那幾筆接回來（鐵律8精神：
    // 不搶已經被新單累積走的資料）。
    $stRep = $db->prepare("SELECT report_id FROM pm_process_daily_report WHERE abnormal_order_id=?");
    $stRep->execute([$id]);
    $affectedReportIds = array_map('intval', $stRep->fetchAll(PDO::FETCH_COLUMN));
    // 2026-10-07 使用者回報：線上檢驗NG自動開立的單刪除後，inspection_entry_v2.php 還是會
    // 一直顯示已刪除的單號——根因是 qc_check_form.abnormal_order_id 從沒被清掉。同報工路徑
    // 一樣解除連結＋寫進 snapshot，這筆檢驗才會重新變回「待開立」。
    $affectedQcFormId = !empty($o['src_qc_form_id']) ? (int)$o['src_qc_form_id'] : 0;
    $snap = json_encode([
        'no' => $o['abnormal_order_no'], 'fill_date' => $o['fill_date'], 'client' => $o['client_name'],
        'part_no' => $o['part_no'], 'bom_no' => $o['bom_no'], 'ir_no' => $o['ir_no'],
        'phenomenon' => mb_substr((string)$o['abnormal_phenomenon'], 0, 500),
        'is_closed' => (int)$o['is_closed'], 'scrap_no' => $o['scrap_no'],
        'report_ids' => $affectedReportIds, 'qc_form_id' => $affectedQcFormId,
    ], JSON_UNESCAPED_UNICODE);
    $db->beginTransaction();
    try {
        $db->prepare("UPDATE qa_abnormal_order SET deleted_at=NOW(), deleted_by=?, updated_by=?, updated_at=NOW() WHERE id=?")
           ->execute([$uid, $uid, $id]);
        if ($affectedReportIds) {
            $ph = implode(',', array_fill(0, count($affectedReportIds), '?'));
            $db->prepare("UPDATE pm_process_daily_report SET abnormal_order_id=NULL WHERE report_id IN ($ph)")
               ->execute($affectedReportIds);
        }
        if ($affectedQcFormId) {
            $db->prepare("UPDATE qc_check_form SET abnormal_order_id=NULL, ncr_decision=NULL WHERE qc_form_id=?")
               ->execute([$affectedQcFormId]);
        }
        $db->prepare("INSERT INTO qa_abnormal_del_log (order_id,abnormal_order_no,act,reason,snapshot,acted_by,acted_name)
                      VALUES (?,?,'delete',?,?,?,?)")
           ->execute([$id, $o['abnormal_order_no'], mb_substr($reason, 0, 255), $snap, $uid, $perms['name']]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    qab_retire_all_notices($db, $id);   // 單已刪除：這張單所有仍有效的通知（鈴鐺／我的待辦）一併收回
    qab_sync_ir_flag($db, (int)($o['ir_id'] ?? 0));
    $log($id, 'delete', $o['abnormal_order_no'], '已刪除（附件保留 7 天，期滿自動刪除）', $reason);
    jout(true, ['deleted' => 1]);
}

case 'order_restore': {
    if (!$perms['canAdmin']) jerr('只有異常單管理員可以還原異常單');
    $id = (int)($_POST['id'] ?? 0);
    $o = qab_order($db, $id);
    if (!$o) jerr('找不到這張異常單');
    if (!$o['deleted_at']) jerr('這張單不是刪除狀態');
    $reason = trim((string)($_POST['reason'] ?? ''));
    // 把刪除當下記在 snapshot 裡的報工／來源檢驗紀錄接回來——只接「目前仍未被其他單認領」的，
    // 已經被別張單（刪除期間新累積開立的）拿走的不搶回來。
    $stSnap = $db->prepare("SELECT snapshot FROM qa_abnormal_del_log WHERE order_id=? AND act='delete' ORDER BY id DESC LIMIT 1");
    $stSnap->execute([$id]);
    $snapJson = $stSnap->fetchColumn();
    $reportIds = []; $qcFormId = 0;
    if ($snapJson) {
        $snapArr = json_decode((string)$snapJson, true) ?: [];
        $reportIds = array_map('intval', $snapArr['report_ids'] ?? []);
        $qcFormId = (int)($snapArr['qc_form_id'] ?? 0);
    }
    $db->beginTransaction();
    try {
        $db->prepare("UPDATE qa_abnormal_order SET deleted_at=NULL, deleted_by=NULL, updated_by=?, updated_at=NOW() WHERE id=?")
           ->execute([$uid, $id]);
        if ($reportIds) {
            $ph = implode(',', array_fill(0, count($reportIds), '?'));
            $db->prepare("UPDATE pm_process_daily_report SET abnormal_order_id=? WHERE report_id IN ($ph) AND abnormal_order_id IS NULL")
               ->execute(array_merge([$id], $reportIds));
        }
        if ($qcFormId) {
            $db->prepare("UPDATE qc_check_form SET abnormal_order_id=?, ncr_decision='OPEN' WHERE qc_form_id=? AND abnormal_order_id IS NULL")
               ->execute([$id, $qcFormId]);
        }
        $db->prepare("INSERT INTO qa_abnormal_del_log (order_id,abnormal_order_no,act,reason,acted_by,acted_name)
                      VALUES (?,?,'restore',?,?,?)")
           ->execute([$id, $o['abnormal_order_no'], mb_substr($reason, 0, 255), $uid, $perms['name']]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    qab_sync_ir_flag($db, (int)($o['ir_id'] ?? 0));
    $log($id, 'restore', '', '已還原', $reason);
    jout(true, ['restored' => 1]);
}

case 'del_log': {
    if (!$perms['canAdmin']) jerr('只有異常單管理員可以查看刪除紀錄');
    $st = $db->prepare("SELECT l.*, o.deleted_at FROM qa_abnormal_del_log l
                        LEFT JOIN qa_abnormal_order o ON o.id=l.order_id
                        ORDER BY l.id DESC LIMIT 200");
    $st->execute();
    jout(true, ['rows' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

/* ═══════════ 補登簽章的候選人：該格該簽的部門＋當天在職＋當天沒請整天假／整天外出 ═══════════ */
case 'sign_candidates': {
    $slot = trim((string)($_GET['slot'] ?? ''));
    $deptId = (int)($_GET['dept_id'] ?? 0);      // 相關單位意見補登：只列這個部門的人
    if ($deptId <= 0 && !array_key_exists($slot, qab_sign_slots())) jerr('簽章格不正確');
    $date = trim((string)($_GET['date'] ?? '')) ?: date('Y-m-d');
    $all  = !empty($_GET['all']);
    $rows = qab_sign_candidates($db, $slot, $date, $all, $deptId ?: null);
    $deptLabels = [];
    if ($deptId > 0) {
        $c = $db->prepare("SELECT name FROM department WHERE id=?"); $c->execute([$deptId]);
        $n = (string)$c->fetchColumn();
        if ($n !== '') $deptLabels[] = $n;
    } elseif (!$all) {
        require_once __DIR__ . '/../common/org_role_lib.php';
        foreach (qab_slot_dept_keys($slot) as $k) {
            $d = eg_org_dept($db, $k);
            if ($d) {
                $c = $db->prepare("SELECT name FROM department WHERE id=?"); $c->execute([(int)$d]);
                $n = (string)$c->fetchColumn();
                if ($n !== '') $deptLabels[] = $n;
            }
        }
    }
    jout(true, ['rows' => $rows, 'date' => $date, 'scope' => $deptLabels, 'all' => $all ? 1 : 0]);
}

/* ═══════════ 製令：可綁多張（退貨的是組合件時底下好幾張） ═══════════ */
case 'bom_candidates': {
    $oid = (int)($_GET['id'] ?? 0);
    $partDId = (int)($_GET['part_d_id'] ?? 0);
    $partNo  = trim((string)($_GET['part_no'] ?? ''));
    if ($oid > 0) {
        $oo = qab_order($db, $oid);
        if ($oo) { $partDId = (int)$oo['part_d_id']; $partNo = (string)$oo['part_no']; }
    }
    jout(true, ['rows' => qab_bom_candidates($db, $partDId ?: null, $partNo, trim((string)($_GET['kw'] ?? '')))]);
}

case 'bom_bind': {
    $o = $mustOrder((int)($_POST['id'] ?? 0));
    if (!qab_can_edit_form($db, $perms, $o)) jerr('沒有修改這張異常單的權限');
    $id = (int)$o['id'];
    $list = json_decode((string)($_POST['boms'] ?? '[]'), true) ?: [];
    $list = array_values(array_unique(array_filter(array_map('trim', array_map('strval', $list)))));
    if (count($list) > 30) jerr('一張異常單最多綁 30 張製令');
    foreach ($list as $b) {
        $c = $db->prepare("SELECT 1 FROM bom WHERE bom=?"); $c->execute([$b]);
        if (!$c->fetchColumn()) jerr('製令「' . $b . '」不存在，請從清單中選擇', 'BOM_NOT_BOUND');
    }
    $main = trim((string)$o['bom_no']);
    $db->beginTransaction();
    try {
        $db->prepare("DELETE FROM qa_abnormal_bom WHERE order_id=?")->execute([$id]);
        $ins = $db->prepare("INSERT IGNORE INTO qa_abnormal_bom (order_id,bom_no,is_main,part_no,sort_order) VALUES (?,?,?,?,?)");
        $i = 0;
        foreach ($list as $b) {
            $c = $db->prepare("SELECT d_id FROM bom WHERE bom=?"); $c->execute([$b]);
            $ins->execute([$id, $b, ($main !== '' && $b === $main) ? 1 : 0, (string)$c->fetchColumn(), $i++]);
        }
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    $log($id, 'bom_bind', implode('、', array_column($o['boms'], 'bom_no')), implode('、', $list));
    jout(true, ['order' => qab_order($db, $id)]);
}

case 'bom_processes': {
    $oid = (int)($_GET['id'] ?? 0);
    $boms = [];
    if ($oid > 0) { $oo = qab_order($db, $oid); if ($oo) $boms = $oo['bom_list']; }
    if (!$boms) $boms = array_filter(array_map('trim', explode(',', (string)($_GET['boms'] ?? ''))));
    jout(true, ['rows' => qab_bom_processes($db, $boms), 'boms' => array_values($boms)]);
}

/* ═══════════ 相關單位意見：各部門的預設回覆職稱（管理員設定） ═══════════ */
case 'ask_cfg_get': {
    jout(true, ['cfg' => qab_ask_cfg($db), 'slots' => qab_ask_slots()]);
}

case 'ask_cfg_save': {
    if (!$perms['canAdmin']) jerr('只有異常單管理員可以設定預設回覆職稱');
    $rows = json_decode((string)($_POST['rows'] ?? '[]'), true) ?: [];
    $db->beginTransaction();
    try {
        $db->exec("DELETE FROM qa_ask_dept_cfg");
        $ins = $db->prepare("INSERT IGNORE INTO qa_ask_dept_cfg (dept_id,position_id,paper_slot,sort_order) VALUES (?,?,?,?)");
        $slots = qab_ask_slots();
        foreach ($rows as $r) {
            $d = (int)($r['dept_id'] ?? 0);
            if ($d <= 0) continue;
            $ps = trim((string)($r['paper_slot'] ?? ''));
            if ($ps !== '' && !isset($slots[$ps])) jerr('紙本欄位不正確，請重新整理頁面');
            $pids = array_values(array_unique(array_map('intval', (array)($r['position_ids'] ?? []))));
            if (!$pids) $pids = [0];       // 只設紙本欄位、不指定職稱也要留得住（0＝通知整個部門）
            $i = 0;
            foreach ($pids as $pid) $ins->execute([$d, $pid, $ps !== '' ? $ps : null, $i++]);
        }
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    jout(true, ['cfg' => qab_ask_cfg($db)]);
}

case 'asdoc_list': {          // AS 文件綁定：清單與目前綁定（走共用 asdoc_lib，ai-rules/16 第一之三節）
    require_once __DIR__ . '/../common/asdoc_lib.php';
    $cur = eg_asdoc_get($db, QAB_ASDOC_MODULE);
    jout(true, ['docs' => eg_asdoc_list($db), 'current' => $cur ? (int)$cur['id'] : 0]);
}

case 'asdoc_save': {
    if (!$perms['canAdmin']) jerr('只有管理員可以修改 AS 文件綁定');
    require_once __DIR__ . '/../common/asdoc_lib.php';
    eg_asdoc_save($db, QAB_ASDOC_MODULE, (int)($_POST['doc_id'] ?? 0), $perms['name']);
    $cur = eg_asdoc_get($db, QAB_ASDOC_MODULE);
    jout(true, ['doc' => $cur, 'doc_no' => $cur ? eg_asdoc_no($cur) : '']);
}

case 'setting_save': {
    if (!$perms['canAdmin']) jerr('只有管理員可以修改設定');
    $rate = $numOrNull($_POST['surcharge_rate'] ?? '');
    if ($rate === null || $rate <= 0 || $rate > 10) jerr('加成預設值請填大於 0 的倍數（例 1.1 表示 ×110%）');
    qab_setting_set($db, 'surcharge_rate', $rate);
    if (array_key_exists('backfill_days', $_POST)) {
        $bd = (int)$_POST['backfill_days'];
        if ($bd < 0 || $bd > 3650) jerr('補資料天數請填 0~3650');
        qab_setting_set($db, 'backfill_days', $bd);
    }
    foreach (['stamp_tpl_id', 'stamp_tpl_ask_id'] as $k) {
        if (!array_key_exists($k, $_POST)) continue;
        $t = (int)$_POST[$k];
        if ($t > 0) {
            $c = $db->prepare("SELECT 1 FROM stamp_template WHERE id=? AND is_active=1");
            $c->execute([$t]);
            if (!$c->fetchColumn()) jerr('選擇的圖章模板不存在或已停用');
        }
        qab_setting_set($db, $k, $t);
    }
    if (array_key_exists('list_print_title', $_POST)) {
        qab_setting_set($db, 'list_print_title', $strOrNull($_POST['list_print_title'], 60) ?? '');
    }
    /* 最終裁示改成「指定部門＋職級門檻」（2026-09-29 使用者拍板）：
       該部門（含下轄）裡職級不低於門檻的主管**任何一位都可以裁示與簽章**，
       畫面與紙本的文字一律顯示成「○○主管」。留空（0）＝退回原本的全站最高核准人員（總經理）。 */
    if (array_key_exists('gm_dept_id', $_POST)) {
        $gd = (int)$_POST['gm_dept_id'];
        if ($gd > 0) {
            $c = $db->prepare("SELECT 1 FROM department WHERE id=?");
            $c->execute([$gd]);
            if (!$c->fetchColumn()) jerr('選擇的裁示部門不存在');
        }
        qab_setting_set($db, 'gm_dept_id', $gd);
    }
    if (array_key_exists('gm_pos_level', $_POST)) {
        $gl = (int)$_POST['gm_pos_level'];
        if ($gl < 0 || $gl > 3) jerr('職級門檻請選 0~3（0＝最高決策者、3＝三階主管以上）');
        qab_setting_set($db, 'gm_pos_level', $gl);
    }
    $gmCfg2 = qab_gm_cfg($db);
    jout(true, ['rate' => $rate, 'backfill_days' => qab_backfill_days($db),
                'stamp_tpl_id' => (int)qab_setting_get($db, 'stamp_tpl_id', 0),
                'stamp_tpl_ask_id' => (int)qab_setting_get($db, 'stamp_tpl_ask_id', 0),
                'list_print_title' => qab_list_print_title($db),
                'gm_dept_id' => $gmCfg2['dept_id'], 'gm_pos_level' => $gmCfg2['pos_level'],
                'gm_label' => qab_gm_label($db), 'gm_pool' => qab_gm_people($db)]);
}

default:
    jerr('無效的操作：' . htmlspecialchars((string)$action));
}
} catch (Throwable $e) {
    error_log('[QaAbnormal_API] ' . $e->getMessage());
    jerr('系統錯誤：' . $e->getMessage());
}

/* ─────────────────────────────────────────────────────────────
   設定的「存一列」——單列存檔鈕與一鍵存檔共用同一份規則（鐵律4：兩份必定走鐘）。
   回傳空字串＝成功；非空＝錯誤訊息（一鍵存檔要把訊息收集起來一次回報）。
   ───────────────────────────────────────────────────────────── */
function qabSaveCause(PDO $db, array $in): string
{
    $catId  = (int)($in['cat_id'] ?? 0);
    $name   = trim((string)($in['name'] ?? ''));
    $parent = (int)($in['parent_id'] ?? 0);
    $sort   = (int)($in['sort_order'] ?? 0);
    $active = array_key_exists('is_active', $in) ? (int)!empty($in['is_active']) : 1;
    if ($name === '') return '請填寫分類名稱';
    $lv = 1;
    if ($parent > 0) {
        $st = $db->prepare("SELECT lv FROM qa_cause_cat WHERE cat_id=?");
        $st->execute([$parent]);
        $plv = $st->fetchColumn();
        if ($plv === false) return '上層分類不存在';
        $lv = (int)$plv + 1;
        if ($lv > 3) return '最多三層（例：人 → 方法 → 程式）';
    }
    if ($catId > 0) {
        if ($parent === $catId) return '上層分類不可以是自己';
        $db->prepare("UPDATE qa_cause_cat SET parent_id=?, lv=?, name=?, sort_order=?, is_active=?, updated_at=NOW() WHERE cat_id=?")
           ->execute([$parent ?: null, $lv, mb_substr($name, 0, 60), $sort, $active, $catId]);
        // 子孫的層級要跟著調整，否則會出現 lv=4
        $fix = function ($pid, $plv) use (&$fix, $db) {
            $st = $db->prepare("SELECT cat_id FROM qa_cause_cat WHERE parent_id=?");
            $st->execute([$pid]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $cid) {
                $db->prepare("UPDATE qa_cause_cat SET lv=? WHERE cat_id=?")->execute([$plv + 1, (int)$cid]);
                $fix((int)$cid, $plv + 1);
            }
        };
        $fix($catId, $lv);
    } else {
        $db->prepare("INSERT INTO qa_cause_cat (parent_id,lv,name,sort_order,is_active) VALUES (?,?,?,?,?)")
           ->execute([$parent ?: null, $lv, mb_substr($name, 0, 60), $sort, $active]);
        $catId = (int)$db->lastInsertId();
    }
    $GLOBALS['qab_last_cat_id'] = $catId;
    return '';
}

/**
 * 異常單分類的「存一列」。後綴詞會被接在異常單號後面（例 Q1150929001-IR），所以
 * **只允許英數字與 - _ ．** ——中文、空白、斜線這些放進單號會讓檔名、網址與紙本對不起來。
 * is_pm_auto（報工NG自動開立歸這一類）**全站只能有一列**，設了就把別列清掉。
 */
function qabSaveCat(PDO $db, array $in): string
{
    $catId  = (int)($in['cat_id'] ?? 0);
    $name   = trim((string)($in['name'] ?? ''));
    if ($name === '') return '請填寫分類名稱';
    $suffix = trim((string)($in['suffix'] ?? ''));
    if ($suffix !== '' && !preg_match('/^[A-Za-z0-9._-]{1,10}$/', $suffix)) {
        return '單號後綴詞只能用英文、數字與 - _ .（最多 10 個字元），例：-IR';
    }
    $auto   = (int)!empty($in['is_pm_auto']);
    // 2026-10-07：線上檢驗NG自動開立改成三種情境各自一個旗標（出貨/廠內/外包），判定全自動、
    // 不再是單一「線上檢驗NG自動開立」開關——見 qab_qc_auto_scope_map()／qab_cat_auto_qc_resolve()。
    $qcShip = (int)!empty($in['qc_auto_ship']);
    $qcInt  = (int)!empty($in['qc_auto_internal']);
    $qcExt  = (int)!empty($in['qc_auto_external']);
    $sort   = (int)($in['sort_order'] ?? 0);
    $active = array_key_exists('is_active', $in) ? (int)!empty($in['is_active']) : 1;
    if ($auto && !$active) return '勾了「報工NG自動開立」的分類不可以停用（自動開單會整個開不出來）';
    if (($qcShip || $qcInt || $qcExt) && !$active) return '勾了「線上檢驗NG自動開立」任一情境的分類不可以停用（自動開單會整個開不出來）';
    /* 這一類一定要綁什麼（2026-10-02 使用者交辦）：製令／客退單／客戶，可以複選。
       報工NG自動開立的那一類**一定要綁製令**——自動開單本來就是從某一張製令的某一站累積NG來的，
       勾了自動開立卻不綁製令，開出來的單會沒有來源可以追（而且扣款金額也帶不出來）。
       線上檢驗NG自動開立同理也一定要綁製令（來源一樣是檢驗紀錄所屬的那張製令）。 */
    $nBom = (int)!empty($in['need_bom']);
    $nIr  = (int)!empty($in['need_ir']);
    $nCli = (int)!empty($in['need_client']);
    if ($auto && !$nBom) return '勾了「報工NG自動開立」的分類一定要勾「製令」（自動開單是從製令的某一站累積NG開出來的）';
    if (($qcShip || $qcInt || $qcExt) && !$nBom) return '勾了「線上檢驗NG自動開立」任一情境的分類一定要勾「製令」（自動開單是從檢驗紀錄所屬的製令開出來的）';
    $p = [mb_substr($name, 0, 40), ($suffix === '' ? null : $suffix), $auto, $qcShip, $qcInt, $qcExt, $nBom, $nIr, $nCli, $sort, $active];
    if ($catId > 0) {
        $db->prepare("UPDATE qa_abnormal_cat SET name=?, suffix=?, is_pm_auto=?,
                      qc_auto_ship=?, qc_auto_internal=?, qc_auto_external=?, need_bom=?, need_ir=?, need_client=?,
                      sort_order=?, is_active=?, updated_at=NOW() WHERE cat_id=?")
           ->execute(array_merge($p, [$catId]));
    } else {
        $db->prepare("INSERT INTO qa_abnormal_cat
                      (name,suffix,is_pm_auto,qc_auto_ship,qc_auto_internal,qc_auto_external,need_bom,need_ir,need_client,sort_order,is_active)
                      VALUES (?,?,?,?,?,?,?,?,?,?,?)")
           ->execute($p);
        $catId = (int)$db->lastInsertId();
    }
    // 每個情境旗標全站只能有一列是1（報工累積／線上檢驗自動判定都是系統觸發，沒有真人在場挑類別），
    // 設在這一列就要把其他列的同一個旗標清掉，否則 qab_cat_auto_pm()／qab_cat_auto_qc_resolve()
    // 只會拿到排序最前那一個。三種 qc 情境各自獨立互斥，不互相影響（同一類可以同時身兼多種情境）。
    if ($auto)   $db->prepare("UPDATE qa_abnormal_cat SET is_pm_auto=0 WHERE cat_id<>?")->execute([$catId]);
    if ($qcShip) $db->prepare("UPDATE qa_abnormal_cat SET qc_auto_ship=0 WHERE cat_id<>?")->execute([$catId]);
    if ($qcInt)  $db->prepare("UPDATE qa_abnormal_cat SET qc_auto_internal=0 WHERE cat_id<>?")->execute([$catId]);
    if ($qcExt)  $db->prepare("UPDATE qa_abnormal_cat SET qc_auto_external=0 WHERE cat_id<>?")->execute([$catId]);
    $GLOBALS['qab_last_abcat_id'] = $catId;
    return '';
}

function qabSaveOpt(PDO $db, array $in, string $kind): string
{
    $kind  = $kind === 'gm' ? 'gm' : 'disp';
    $optId = (int)($in['opt_id'] ?? 0);
    $name  = trim((string)($in['name'] ?? ''));
    if ($name === '') return '請填寫選項名稱';
    $p = [mb_substr($name, 0, 40), (int)!empty($in['is_scrap']), (int)!empty($in['is_escalate']),
          (int)!empty($in['need_capa']), (int)($in['sort_order'] ?? 0),
          array_key_exists('is_active', $in) ? (int)!empty($in['is_active']) : 1];
    if ($optId > 0) {
        $db->prepare("UPDATE qa_option SET name=?, is_scrap=?, is_escalate=?, need_capa=?, sort_order=?, is_active=? WHERE opt_id=? AND kind=?")
           ->execute(array_merge($p, [$optId, $kind]));
    } else {
        $db->prepare("INSERT INTO qa_option (name,is_scrap,is_escalate,need_capa,sort_order,is_active,kind) VALUES (?,?,?,?,?,?,?)")
           ->execute(array_merge($p, [$kind]));
        $optId = (int)$db->lastInsertId();
    }
    $GLOBALS['qab_last_opt_id'] = $optId;
    return '';
}

function qabSaveDecider(PDO $db, array $in): string
{
    // 最高決策者不在本模組設定：一律吃全站統一的組織角色綁定（org_role_setting.php 的「最高核准人員」）
    if (($in['kind'] ?? '') === 'top') return '最高決策者請到「組織角色綁定設定」改「最高核准人員」，本模組不另外設定';
    $cfgId  = (int)($in['cfg_id'] ?? 0);
    $deptId = (int)($in['dept_id'] ?? 0);
    if ($deptId <= 0) return '請選擇部門';
    $c = $db->prepare("SELECT 1 FROM department WHERE id=?");
    $c->execute([$deptId]);
    if (!$c->fetchColumn()) return '部門不存在';
    $posId = (int)($in['position_id'] ?? 0);
    if ($posId > 0) {
        $c = $db->prepare("SELECT 1 FROM position WHERE id=?");
        $c->execute([$posId]);
        if (!$c->fetchColumn()) return '職稱不存在';
    }
    /* label 一律存 NULL：顯示名稱由「部門＋職稱」即時組出（使用者 2026-09-21 要求）。
       存一份文字下來，部門或職稱改名之後就會繼續顯示舊名稱，而且完全不報錯。 */
    $p = ['decider', null, $deptId, $posId ?: null,
          (int)!empty($in['include_sub']), (int)($in['sort_order'] ?? 0),
          array_key_exists('is_active', $in) ? (int)!empty($in['is_active']) : 1];
    if ($cfgId > 0) {
        $db->prepare("UPDATE qa_decider_cfg SET kind=?, label=?, dept_id=?, position_id=?, include_sub=?, sort_order=?, is_active=? WHERE cfg_id=?")
           ->execute(array_merge($p, [$cfgId]));
    } else {
        $db->prepare("INSERT INTO qa_decider_cfg (kind,label,dept_id,position_id,include_sub,sort_order,is_active) VALUES (?,?,?,?,?,?,?)")
           ->execute($p);
        $cfgId = (int)$db->lastInsertId();
    }
    $GLOBALS['qab_last_cfg_id'] = $cfgId;
    return '';
}
