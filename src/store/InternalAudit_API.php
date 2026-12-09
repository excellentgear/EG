<?php
/**
 * 內部稽核（2-GM-06）API
 * 權限：internal_audit_lib.php ia_perms()（roles module='internal_audit'）
 *   ia_admin   內稽管理員（管理代表）：全部
 *   ia_auditor 稽核員：查檢表、開 IA 單、驗證
 *   ia_view    檢閱：唯讀
 *   其餘在職員工：只能回覆自己單位的 IA 單（逐單由 ia_nc_stage_perm() 判定）
 * 前端擋一次、後端同規則再擋一次（鐵律8），不留只擋 UI 的漏洞。
 */
$document_root = $_SERVER['DOCUMENT_ROOT'];
session_start();
require_once __DIR__ . '/../common/api_guard.php';
header('Content-Type: application/json; charset=utf-8');
include_once $document_root . '/EGsystem/src/common/_config.php';
include_once $document_root . '/EGsystem/src/common/DBConnection.php';
include_once $document_root . '/EGsystem/src/common/internal_audit_lib.php';
include_once $document_root . '/EGsystem/src/common/date_fmt_lib.php';
include_once $document_root . '/EGsystem/src/common/print_log_lib.php';
include_once $document_root . '/EGsystem/src/common/place_lib.php';
// 資料稽核 → IA 單的串接要用到檢核項目清單與「稽核對象」綁定（dqa_trace_items／dqa_scope_docs）
include_once $document_root . '/EGsystem/src/common/data_audit_lib.php';

function jout($a) { echo json_encode(array_merge(['ok' => true], $a), JSON_UNESCAPED_UNICODE); exit; }
function jerr($msg, $code = 400) { http_response_code($code); echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE); exit; }

try {
    $db = (new DBConnection())->getPDO();
    ia_ensure_schema($db);
} catch (Throwable $e) { jerr('DB連線失敗：' . $e->getMessage(), 500); }

$u = ia_current_user($db);
if (!$u) jerr('未登入', 401);
$uid   = (int)$u['id'];
$uname = (string)$u['user_cname'];
$perms = ia_perms($db, $u);
if (!$perms['uid']) jerr('無內部稽核使用權限（帳號非在職狀態）', 403);

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$today  = ia_today($db);

/** 到期提醒順路觸發：不另開排程，有人用這個模組就順便檢查一次（內部 static 擋重複、每單每天最多一則） */
ia_nc_remind_tick($db);
/* 同樣順路觸發：「已發出」但已經建了查檢表的通知單自動補成「執行中」
   （2026-09-22 使用者回報「尚未執行是什麼意思」；年度計畫表的 ◎ 也要靠這個旗標） */
ia_case_exec_sync($db);

/**
 * 資料稽核送來的訂單 id 清單（唯一實作，dqa_prefill／dqa_existing 共用）。
 * 一律先看 POST 再退回 GET：一次稽核的結果動輒一兩千張訂單，接成查詢字串會超過
 * Apache 的 LimitRequestLine（8190）而回 414，且錯誤發生在瀏覽器端、後端連 log 都沒有。
 */
function iaOrderIds(): array
{
    $raw = (string)($_POST['order_ids'] ?? $_GET['order_ids'] ?? '');
    return array_filter(array_map('intval', explode(',', $raw)));
}

function iaReqAdmin(array $perms) { if (!$perms['canAdmin']) jerr('需要內稽管理員權限', 403); }
function iaReqAudit(array $perms) { if (!$perms['canAudit']) jerr('需要稽核員權限', 403); }
function iaReqView(array $perms)  { if (!$perms['canView'])  jerr('無檢視權限', 403); }

/** 日期字串驗證（空字串一律回 null，不寫入 0000-00-00） */
function iaDate($v): ?string
{
    $v = trim((string)$v);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
}
function iaTime($v): ?string
{
    $v = trim((string)$v);
    if ($v === '') return null;
    if (preg_match('/^(\d{1,2}):(\d{2})$/', $v, $m)) {
        $h = (int)$m[1]; $i = (int)$m[2];
        if ($h >= 0 && $h <= 23 && $i >= 0 && $i <= 59) return sprintf('%02d:%02d', $h, $i);
    }
    if (preg_match('/^(\d{1,2})(\d{2})$/', $v, $m)) {
        $h = (int)$m[1]; $i = (int)$m[2];
        if ($h >= 0 && $h <= 23 && $i >= 0 && $i <= 59) return sprintf('%02d:%02d', $h, $i);
    }
    if (preg_match('/^\d{1,2}$/', $v)) { $h = (int)$v; if ($h >= 0 && $h <= 23) return sprintf('%02d:00', $h); }
    return null;
}
function iaInt($v): ?int { $v = trim((string)$v); return ($v === '' || !ctype_digit(ltrim($v, '-'))) ? null : (int)$v; }

/* 受稽核人／受審查單位主管／責任主管一律只能挑「受稽核單位的主管」（2026-09-21 使用者要求）。
   前端已經只畫得出這些人，後端同規則再擋一次（鐵律8）。
   **只在值真的被改動時才驗**——舊單上掛著的人可能早就調職或離職，
   全部都驗的話，光是改一行文字存檔就會被自己擋下來而且看不出原因。 */
function iaCandHas(array $list, int $uid): bool
{
    foreach ($list as $c) if ((int)($c['id'] ?? 0) === $uid) return true;
    return false;
}


/** 這個人是否收過任何一則「稽核通知單已發出」通知 */
function iaHasCaseNotice(PDO $db, int $uid): bool
{
    $st = $db->prepare("SELECT 1 FROM live_event e JOIN live_event_target t ON t.live_event_id=e.id
                         WHERE e.ref_type='IA_CASE_NOTICE' AND t.target_type='user' AND t.target_id=? LIMIT 1");
    $st->execute([$uid]);
    return (bool)$st->fetchColumn();
}
/** 這個人與這張稽核通知單有關（收過該單通知／稽核組長／稽核員／陪檢員） */
function iaCaseRelated(PDO $db, int $uid, int $cid): bool
{
    if ($uid <= 0 || $cid <= 0) return false;
    $q = [
        "SELECT 1 FROM live_event e JOIN live_event_target t ON t.live_event_id=e.id
          WHERE e.ref_type='IA_CASE_NOTICE' AND e.ref_id=? AND t.target_type='user' AND t.target_id=? LIMIT 1",
        "SELECT 1 FROM ia_case WHERE case_id=? AND leader_id=? LIMIT 1",
        "SELECT 1 FROM ia_case_dept_person WHERE case_id=? AND user_id=? LIMIT 1",
    ];
    foreach ($q as $sql) {
        try { $st = $db->prepare($sql); $st->execute([$cid, $uid]); if ($st->fetchColumn()) return true; }
        catch (Throwable $e) {}
    }
    return false;
}

/**
 * 受稽單位那一列的稽核員／陪檢員職務鍵清單（2026-08-27 起可多位）。
 * 新前端送 auditor_keys / escort_keys（陣列或 JSON 字串），
 * 舊呼叫端只送單一 auditor_key / escort_key 時也收得下。
 */
function iaRowPostKeys(array $d, string $kind): array
{
    $ks = $d[$kind . '_keys'] ?? null;
    if (is_string($ks)) { $j = json_decode($ks, true); $ks = is_array($j) ? $j : null; }
    if (!is_array($ks)) {
        $ks = [];
        $one = trim((string)($d[$kind . '_key'] ?? ''));
        if ($one !== '') $ks[] = $one;
    }
    $out = []; $seen = [];
    foreach ($ks as $k) {
        $k = trim((string)$k);
        if ($k === '' || isset($seen[$k])) continue;
        $seen[$k] = 1; $out[] = $k;
    }
    return $out;
}

/**
 * 表單上的「製表人」（2026-09-14 使用者交辦：年度計畫／稽核通知單／稽核報告表都要能事後改）。
 * 原本是建檔當下寫死、事後完全改不了，補歷史資料或換人接手時對不起來。
 * 前端沒有送 maker_id 這個欄位（舊呼叫端）時回 null＝這次不要動製表人。
 * 送了空字串＝清掉。姓名一律由 user 表現查，不採信前端送的名字。
 * 回 ['id'=>?int,'name'=>?string,'date'=>?string]
 */
function iaMakerFromPost(PDO $db, string $curDate = ''): ?array
{
    if (!array_key_exists('maker_id', $_POST)) return null;
    $raw = trim((string)$_POST['maker_id']);
    $date = iaDate($_POST['maker_date'] ?? '') ?: ($curDate ?: null);
    if ($raw === '') return ['id' => null, 'name' => null, 'date' => null];
    $uid = iaInt($raw);
    if ($uid === null) jerr('製表人不正確');
    $st = $db->prepare("SELECT user_cname FROM `user` WHERE id=?");
    $st->execute([$uid]);
    $nm = (string)($st->fetchColumn() ?: '');
    if ($nm === '') jerr('製表人不存在');
    return ['id' => $uid, 'name' => $nm, 'date' => $date];
}

switch ($action) {

/* ============================ meta ============================ */
case 'meta': {
    try { eg_place_ensure($db); } catch (Throwable $e) {}
    $placesList = []; try { $placesList = eg_place_list($db); } catch (Throwable $e) {}
    $set   = ia_settings($db);
    $depts = [];
    try { $depts = $db->query("SELECT id, name, parent_id, level FROM department ORDER BY sort_order, id")
                      ->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) {}
    $people = [];
    // posts＝這個人「所有」的職務（含主職與兼任）。eg_people_list() 一人只回一列、
    // 而且挑的是「職級最高」那一筆＝兼任常常蓋掉主職，製表人下拉就會看不到主職務
    // （2026-09-14 使用者回報）。補上 posts 之後由前端自己決定要印哪一個。
    try { $people = ia_annotate_posts($db, eg_people_list($db, [])); } catch (Throwable $e) {}

    // 七份表單各自的 AS 綁定（表頭名稱與頁尾編號都由綁定推導，不寫死）
    $asDocs = [];
    foreach (IA_ASDOC_MODULES as $k => $m) {
        $doc = eg_asdoc_get($db, $m['module']);
        $asDocs[$k] = [
            'label'    => $m['label'],
            'module'   => $m['module'],
            'doc_id'   => (int)($doc['id'] ?? 0),
            'doc_no'   => $doc ? eg_asdoc_no($doc) : $m['fallback'],
            'doc_name' => $doc['doc_name'] ?? $m['label'],
            'bound'    => (bool)$doc,
        ];
    }
    $stampTpls = [];
    if ($perms['canAdmin']) {
        try {
            $stampTpls = $db->query("SELECT p.id, p.tpl_name, t.type_name FROM stamp_template p
                                     LEFT JOIN stamp_type t ON t.id=p.type_id
                                     WHERE p.is_active=1 ORDER BY p.tpl_name")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {}
    }
    // 年度選單含近十年（管理員要補以前年度的資料，選單裡就得選得到）
    $years = ia_year_options($db);
    $cy    = (int)substr($today, 0, 4);

    jout([
        'me'        => ['id' => $uid, 'name' => $uname] + ia_identity_asof($db, $uid, $today),
        'perms'     => $perms,
        'role_label'=> ia_role_label($perms),
        'settings'  => $set,
        'case_remark_default' => IA_CASE_REMARK_DEFAULT,   // 設定跳窗的「還原內建預設文字」用
        'sign_sources' => IA_SIGN_SOURCES,
        'nc_types'  => IA_NC_TYPES,
        'nc_stages' => IA_NC_STAGES,
        'check_kinds' => IA_CHECK_KINDS,
        'as_docs'   => $asDocs,
        'as_doc_list' => $perms['canAdmin'] ? eg_asdoc_list($db) : [],
        'company'   => eg_company_full_name($db),
        'depts'     => $depts,
        'people'    => $people,
        // 受稽單位＝群組（如 生產部＋生產1/2/3廠）＋沒被群組收編的單一部門
        'units'     => ia_audit_units($db),
        // 稽核員／陪檢員只列有資格的人；名單沒設定時回全體在職員工。
        // 補上 posts 讓下拉標籤能顯示兼任的其他職務（一個人仍只有一個選項，值是 user_id）
        'auditors'  => ia_qualified_posts($db, 'auditor'),
        'escorts'   => ia_qualified_posts($db, 'escort'),
        'qualify_kinds' => IA_QUALIFY_KINDS,
        // 稽核小組：哪些年度已經建過（建通知單前先提醒，會議紀錄也靠它帶與會人員）
        'places'      => $placesList,
        'team_years'  => ia_team_years($db),
        // 各年度小組成員（新增通知單時自動帶入稽核員／陪檢員用，只取在職者）
        'team_members' => (function () use ($db) {
            $o = [];
            foreach (ia_team_years($db) as $y) {
                $o[(string)$y] = array_values(array_filter(ia_team_get($db, (int)$y), function ($m) { return empty($m['missing']); }));
            }
            return $o;
        })(),
        'team_roles'  => IA_TEAM_ROLES,
        // 稽核範本：填通知單時一列一列帶入（含已算好的候選人員）
        'templates' => ia_process_templates($db),
        // 範本組合：填通知單時選一次就整批帶入好幾列受稽單位
        'tpl_sets'  => ia_tpl_sets($db),
        'stamp_tpls'=> $stampTpls,
        'years'     => $years,
        // 每個年度做到哪了（畫面在年度選單上顯示 ✔／進行中，未建立的不顯示圖示）
        'year_status' => ia_year_status($db),
        'this_year' => $cy,
        'today'     => $today,
        /* 這個人有沒有「操作確認密碼」可用（取消完成要輸入它）。
           沒有的話畫面就不該讓他按下去——按了也只會白試密碼，連錯三次還會把功能鎖七天
           （2026-09-18 使用者回報：沒有這個權限的人照樣按得下取消完成）。 */
        'can_confirm_pw' => (function () use ($db, $uid) {
            try {
                require_once $GLOBALS['document_root'] . '/EGsystem/src/common/confirm_password_lib.php';
                return eg_confirm_password_allowed($db, $uid) ? 1 : 0;
            } catch (Throwable $e) { return 0; }
        })(),
        // 職位清單（稽核報告表的通知對象設定＝部門 × 職位）
        'positions' => (function () use ($db) {
            try { return $db->query("SELECT id, name FROM position ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC); }
            catch (Throwable $e) { return []; }
        })(),
    ]);
}

/* ============================ 設定 ============================ */
case 'improve_due': {
    iaReqView($perms);
    jout(['date' => ia_improve_due($db, (string)($_GET['last'] ?? ''))]);
}

case 'save_setting': {
    iaReqAdmin($perms);
    $k = (string)($_POST['key'] ?? '');
    if (!in_array($k, IA_SETTING_KEYS, true)) jerr('不支援的設定項目');
    $v = (string)($_POST['value'] ?? '');
    if ($k === 'ia_remind_days') {
        if ($v !== '' && (!ctype_digit($v) || (int)$v > 365)) jerr('提醒天數請填 0~365 的整數');
    }
    if ($k === 'ia_unit_escorts') {
        $j = json_decode($v, true);
        if (!is_array($j)) jerr('預設陪檢員格式不正確');
        foreach ($j as $dk => $keys) {
            if (!ctype_digit((string)$dk) || !is_array($keys)) jerr('預設陪檢員格式不正確');
            foreach ($keys as $kk) if (!preg_match('/^\d+:\d+:\d+$/', (string)$kk)) jerr('預設陪檢員的人員鍵不正確');
        }
    }
    if ($k === 'ia_case_remark_tpl') {
        $v = str_replace("\r\n", "\n", $v);
        if (mb_strlen($v) > 2000) jerr('備註預設文字最多 2000 字（目前 ' . mb_strlen($v) . ' 字）');
    }
    if (in_array($k, ['ia_sign_approve', 'ia_sign_review'], true) && !array_key_exists($v, IA_SIGN_SOURCES)) {
        jerr('不支援的簽章來源');
    }
    if (in_array($k, ['ia_auto_sign', 'ia_auto_sign_case'], true) && !in_array($v, ['', '0', '1'], true)) jerr('自動簽核設定值不正確');
    if ($k === 'ia_stamp_tpl_id' && $v !== '') {
        $st = $db->prepare("SELECT 1 FROM stamp_template WHERE id=? AND is_active=1");
        $st->execute([(int)$v]);
        if (!$st->fetchColumn()) jerr('圖章模板不存在或已停用');
    }
    // 存不進去一定要讓使用者看到；回報成功卻沒存＝使用者會一直重存卻永遠是空的
    try { ia_setting_save($db, $k, $v, $uname); }
    catch (Throwable $e) { jerr('設定儲存失敗：' . $e->getMessage(), 500); }
    // 立刻讀回來確認真的寫進去了（寫入成功但值被資料庫改寫的情況也擋得住）
    $back = ia_settings($db);
    if (($back[$k] ?? null) !== $v) jerr('設定寫入後讀回的值不一致，請回報系統管理者', 500);
    /* 開啟「稽核通知單自動簽核」時，把**已經完成但還沒有章**的單一次補簽（2026-09-18 使用者要求）：
       「完成的時候還沒開，事後才開」的那些單不必一張張重開重按。
       已經有人簽過的一律不動（不可以覆蓋真人簽的章）。 */
    $extra = [];
    if ($k === 'ia_auto_sign_case' && $v === '1') {
        try { $extra['backfill'] = ia_case_autosign_backfill($db, $uid, $uname); }
        catch (Throwable $e) { $extra['backfill'] = ['filled' => 0, 'cases' => [], 'error' => $e->getMessage()]; }
    }
    jout(array_merge(['saved' => true, 'value' => $back[$k]], $extra));
}

case 'save_asdoc': {
    iaReqAdmin($perms);
    $key = (string)($_POST['key'] ?? '');
    if (!isset(IA_ASDOC_MODULES[$key])) jerr('不支援的表單代碼');
    $docId = (int)($_POST['doc_id'] ?? 0);
    if ($docId) {
        $st = $db->prepare("SELECT 1 FROM as_document WHERE id=?");
        $st->execute([$docId]);
        if (!$st->fetchColumn()) jerr('AS 文件不存在');
    }
    eg_asdoc_save($db, IA_ASDOC_MODULES[$key]['module'], $docId, $uname);
    jout(['saved' => true]);
}

/* ============================ 年度計劃表 2-GM-06-01 ============================ */
case 'plan_get': {
    iaReqView($perms);
    $year = (int)($_GET['year'] ?? substr($today, 0, 4));
    $plan = ia_plan_get($db, $year);
    if (!$plan) jout(['plan' => null, 'year' => $year]);
    // ★ cells／actual 一定要轉成物件再送出去：PHP 的**空**關聯陣列 json_encode 出來是 `[]`（JS 的陣列）
    //   不是 `{}`；前端在陣列上加字串鍵（'6-11'）之後，用 $.each 之類的走訪拿不到那些鍵，
    //   結果就是「點了格子、按了儲存，送出的卻是空清單」——存進去是空的而且完全不報錯
    //   （2026-08-25 使用者回報「很多儲存按鈕按了沒真的存」的根因之一）。
    //   轉型只在輸出這一步做，內部（dashboard 會 count()／foreach）仍是陣列。
    $plan['cells']  = (object)$plan['cells'];
    $plan['actual'] = (object)$plan['actual'];
    jout(['plan' => $plan, 'year' => $year]);
}

case 'plan_create': {
    iaReqAdmin($perms);
    $year = (int)($_POST['year'] ?? 0);
    if ($year < 2000 || $year > 2200) jerr('年度不正確');
    $st = $db->prepare("SELECT plan_id FROM ia_plan WHERE year=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$year]);
    if ($st->fetchColumn()) jerr('該年度的稽核計劃表已存在');

    /* 同一年度**被軟刪除**的舊計畫表（2026-09-21 使用者回報「建立新計畫表失敗」的根因）：
       `ia_plan` 上有 UNIQUE(year)，但上面那句存在檢查只看沒刪除的，
       於是「刪掉 2026 再重建 2026」會直接撞唯一鍵、丟出 1062 原始 SQL 錯誤。
       刪除本來就是軟刪除，正確做法是**把那一列救回來重用**（同時清掉它底下的舊資料），
       而不是再 INSERT 一筆——不然這張表永遠只能建立一次。 */
    $st = $db->prepare("SELECT plan_id FROM ia_plan WHERE year=? AND COALESCE(is_deleted,0)=1 ORDER BY plan_id DESC LIMIT 1");
    $st->execute([$year]);
    $reuseId = (int)($st->fetchColumn() ?: 0);

    $deptIds = json_decode((string)($_POST['dept_ids'] ?? '[]'), true);
    if (!is_array($deptIds) || !$deptIds) jerr('請至少選一個受稽單位');

    $db->beginTransaction();
    try {
        if ($reuseId) {
            // 重用那一列：狀態、簽核、製表全部歸零，底下的受稽單位與排定格一併清掉
            $db->prepare("UPDATE ia_plan SET is_deleted=0, status='draft',
                              submit_date=NULL, submitted_at=NULL,
                              reviewer_id=NULL, reviewer_name=NULL, reviewer_date=NULL,
                              approver_id=NULL, approver_name=NULL, approver_date=NULL,
                              approved_date=NULL, approved_at=NULL, decide_note=NULL,
                              maker_id=?, maker_name=?, maker_date=?,
                              created_by=?, created_by_name=?, created_at=NOW(), updated_at=NOW()
                           WHERE plan_id=?")
               ->execute([$uid, $uname, $today, $uid, $uname, $reuseId]);
            $db->prepare("DELETE FROM ia_plan_dept WHERE plan_id=?")->execute([$reuseId]);
            $db->prepare("DELETE FROM ia_plan_cell WHERE plan_id=?")->execute([$reuseId]);
            $pid = $reuseId;
        } else {
            $db->prepare("INSERT INTO ia_plan (year, status, created_by, created_by_name, created_at, updated_at,
                              maker_id, maker_name, maker_date)
                          VALUES (?, 'draft', ?, ?, NOW(), NOW(), ?, ?, ?)")
               ->execute([$year, $uid, $uname, $uid, $uname, $today]);
            $pid = (int)$db->lastInsertId();
        }
        $ins = $db->prepare("INSERT INTO ia_plan_dept (plan_id, dept_id, dept_name, sort_order) VALUES (?,?,?,?)");
        $nameSt = $db->prepare("SELECT name FROM department WHERE id=?");
        $i = 0;
        foreach ($deptIds as $d) {
            $d = (int)$d; if (!$d) continue;
            $nameSt->execute([$d]);
            $ins->execute([$pid, $d, (string)($nameSt->fetchColumn() ?: ''), ++$i * 10]);
        }
        $db->commit();
        jout(['plan_id' => $pid]);
    } catch (Throwable $e) { $db->rollBack(); jerr('建立失敗：' . $e->getMessage(), 500); }
}

case 'plan_save_cells': {
    iaReqAdmin($perms);
    $pid = (int)($_POST['plan_id'] ?? 0);
    $st = $db->prepare("SELECT * FROM ia_plan WHERE plan_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$pid]);
    $plan = $st->fetch(PDO::FETCH_ASSOC);
    if (!$plan) jerr('找不到這張計劃表');
    if ($plan['status'] === 'approved' && !$perms['isAdmin']) jerr('已核准的計劃表不可修改，請洽系統管理者');

    $cells = json_decode((string)($_POST['cells'] ?? '[]'), true);
    if (!is_array($cells)) jerr('格式錯誤');
    $db->beginTransaction();
    try {
        $db->prepare("DELETE FROM ia_plan_cell WHERE plan_id=?")->execute([$pid]);
        $ins = $db->prepare("INSERT INTO ia_plan_cell (plan_id, dept_id, month, planned, note) VALUES (?,?,?,1,?)");
        foreach ($cells as $c) {
            $d = (int)($c['dept_id'] ?? 0); $m = (int)($c['month'] ?? 0);
            if (!$d || $m < 1 || $m > 12) continue;
            $ins->execute([$pid, $d, $m, isset($c['note']) && $c['note'] !== '' ? mb_substr((string)$c['note'], 0, 200) : null]);
        }
        $db->prepare("UPDATE ia_plan SET remark=?, updated_at=NOW() WHERE plan_id=?")
           ->execute([mb_substr(trim((string)($_POST['remark'] ?? '')), 0, 500) ?: null, $pid]);
        // 製表人可事後修改（2026-09-14）——原本只有建檔當下寫得進去
        if (($mk = iaMakerFromPost($db, (string)($plan['maker_date'] ?? ''))) !== null) {
            $db->prepare("UPDATE ia_plan SET maker_id=?, maker_name=?, maker_date=? WHERE plan_id=?")
               ->execute([$mk['id'], $mk['name'], $mk['date'], $pid]);
        }
        $db->commit();
        jout(['saved' => true]);
    } catch (Throwable $e) { $db->rollBack(); jerr('儲存失敗：' . $e->getMessage(), 500); }
}

case 'plan_set_depts': {
    iaReqAdmin($perms);
    $pid = (int)($_POST['plan_id'] ?? 0);
    $st = $db->prepare("SELECT plan_id, status FROM ia_plan WHERE plan_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$pid]);
    if (!$st->fetch(PDO::FETCH_ASSOC)) jerr('找不到這張計劃表');
    $deptIds = json_decode((string)($_POST['dept_ids'] ?? '[]'), true);
    if (!is_array($deptIds) || !$deptIds) jerr('請至少選一個受稽單位');
    $keep = array_values(array_filter(array_map('intval', $deptIds)));
    $db->beginTransaction();
    try {
        $in = implode(',', array_fill(0, count($keep), '?'));
        // 移除的單位連同它的格子一起清掉，才不會留下看不到卻仍在算的資料
        $db->prepare("DELETE FROM ia_plan_dept WHERE plan_id=? AND dept_id NOT IN ($in)")
           ->execute(array_merge([$pid], $keep));
        $db->prepare("DELETE FROM ia_plan_cell WHERE plan_id=? AND dept_id NOT IN ($in)")
           ->execute(array_merge([$pid], $keep));
        $ins = $db->prepare("INSERT IGNORE INTO ia_plan_dept (plan_id, dept_id, dept_name, sort_order) VALUES (?,?,?,?)");
        $upd = $db->prepare("UPDATE ia_plan_dept SET sort_order=? WHERE plan_id=? AND dept_id=?");
        $nameSt = $db->prepare("SELECT name FROM department WHERE id=?");
        $i = 0;
        foreach ($keep as $d) {
            $i += 10;
            $nameSt->execute([$d]);
            $ins->execute([$pid, $d, (string)($nameSt->fetchColumn() ?: ''), $i]);
            $upd->execute([$i, $pid, $d]);
        }
        $db->prepare("UPDATE ia_plan SET updated_at=NOW() WHERE plan_id=?")->execute([$pid]);
        $db->commit();
        jout(['saved' => true]);
    } catch (Throwable $e) { $db->rollBack(); jerr('儲存失敗：' . $e->getMessage(), 500); }
}

case 'plan_decide': {
    iaReqAdmin($perms);
    $pid = (int)($_POST['plan_id'] ?? 0);
    $st = $db->prepare("SELECT * FROM ia_plan WHERE plan_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$pid]);
    $plan = $st->fetch(PDO::FETCH_ASSOC);
    if (!$plan) jerr('找不到這張計劃表');
    $to = (string)($_POST['status'] ?? '');
    if (!in_array($to, ['draft', 'submitted', 'approved'], true)) jerr('狀態不正確');
    $d = iaDate($_POST['biz_date'] ?? '') ?: $today;
    /* 審查／核准欄寫進去的人＝「設定→列印簽章」設的那一格的人，不是按下按鈕的人
       （2026-09-16 使用者回報：畫面顯示的審查人跟設定好的不同——因為列印是依設定解析、
        畫面卻記操作者，兩邊本來就對不起來）。設定留白或解析不到人時才退回操作者。 */
    $ctx = ['leader_id' => 0, 'leader_name' => '',
            'maker_id' => (int)($plan['maker_id'] ?? 0), 'maker_name' => (string)($plan['maker_name'] ?? ''),
            'biz_date' => $d];
    $me  = ['id' => $uid, 'name' => $uname];
    if ($to === 'submitted') {
        $rv = ia_sign_slot_person($db, 'review', $ctx, $me);
        $db->prepare("UPDATE ia_plan SET status='submitted', submit_date=?, submitted_at=NOW(),
                          reviewer_id=?, reviewer_name=?, reviewer_date=?, updated_at=NOW() WHERE plan_id=?")
           ->execute([$d, $rv['id'] ?: null, $rv['name'] ?: null, $d, $pid]);
        /* 自動簽核（ai-rules/21）：管理員在設定裡開啟後，送審當下一併完成核准。
           業務日期＝送出日；精確時間戳以送出時間為基準往後隨機 5~180 分鐘、不跨日。 */
        if (ia_auto_sign_on($db)) {
            $q = $db->prepare("SELECT submitted_at FROM ia_plan WHERE plan_id=?"); $q->execute([$pid]);
            $subAt = (string)($q->fetchColumn() ?: date('Y-m-d H:i:s'));
            $ap = ia_sign_slot_person($db, 'approve', $ctx, $me);
            $db->prepare("UPDATE ia_plan SET status='approved', approved_date=?, approved_at=?,
                              approver_id=?, approver_name=?, approver_date=?, updated_at=NOW() WHERE plan_id=?")
               ->execute([$d, ia_auto_sign_at($subAt, $d), $ap['id'] ?: null, $ap['name'] ?: null, $d, $pid]);
            jout(['saved' => true, 'auto_signed' => true,
                  'reviewer' => $rv['name'], 'approver' => $ap['name']]);
        }
        jout(['saved' => true, 'reviewer' => $rv['name']]);
    } elseif ($to === 'approved') {
        $ap = ia_sign_slot_person($db, 'approve', $ctx, $me);
        $db->prepare("UPDATE ia_plan SET status='approved', approved_date=?, approved_at=NOW(),
                          approver_id=?, approver_name=?, approver_date=?, decide_note=?, updated_at=NOW() WHERE plan_id=?")
           ->execute([$d, $ap['id'] ?: null, $ap['name'] ?: null, $d,
                      mb_substr(trim((string)($_POST['note'] ?? '')), 0, 500) ?: null, $pid]);
        jout(['saved' => true, 'approver' => $ap['name']]);
    } else {
        $db->prepare("UPDATE ia_plan SET status='draft', updated_at=NOW() WHERE plan_id=?")->execute([$pid]);
    }
    jout(['saved' => true]);
}

case 'plan_unsubmit': {
    /* 取消送出（2026-09-21 使用者要求）：送出之後不給直接刪掉整張計畫表，
       改成退回草稿再修改。**已核准的不給退**——那是已經定案的年度計畫，
       要改請先由核准人取消核准（plan_decide 改回 submitted）。 */
    iaReqAdmin($perms);
    $pid = (int)($_POST['plan_id'] ?? 0);
    $st = $db->prepare("SELECT * FROM ia_plan WHERE plan_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$pid]); $plan = $st->fetch(PDO::FETCH_ASSOC);
    if (!$plan) jerr('找不到這張計劃表');
    if ((string)$plan['status'] === 'draft')    jerr('這張計劃表還沒送出，不需要取消送出');
    if ((string)$plan['status'] === 'approved') jerr('這張計劃表已經核准，不可以取消送出');
    $db->prepare("UPDATE ia_plan SET status='draft', submit_date=NULL, submitted_at=NULL,
                      reviewer_id=NULL, reviewer_name=NULL, reviewer_date=NULL, updated_at=NOW()
                   WHERE plan_id=?")->execute([$pid]);
    jout(['unsubmitted' => true]);
}

case 'plan_delete': {
    iaReqAdmin($perms);
    $pid = (int)($_POST['plan_id'] ?? 0);
    $db->prepare("UPDATE ia_plan SET is_deleted=1, updated_at=NOW() WHERE plan_id=?")->execute([$pid]);
    jout(['deleted' => true]);
}

/* ============================ 稽核通知單 2-GM-06-02 ============================ */
case 'case_list': {
    iaReqView($perms);
    $w = ['COALESCE(c.is_deleted,0)=0']; $p = [];
    $year = iaInt($_GET['year'] ?? '');
    if ($year) { $w[] = 'c.year=?'; $p[] = $year; }
    $status = (string)($_GET['status'] ?? '');
    if ($status !== '') { $w[] = 'c.status=?'; $p[] = $status; }
    $kw = trim((string)($_GET['kw'] ?? ''));
    if ($kw !== '') {
        foreach (preg_split('/\s+/', $kw) as $k) {
            if ($k === '') continue;
            $w[] = "(c.case_no LIKE ? OR c.leader_name LIKE ? OR c.remark LIKE ? OR c.end_meet_place LIKE ?
                     OR EXISTS (SELECT 1 FROM ia_case_dept x WHERE x.case_id=c.case_id
                        AND (x.dept_name LIKE ? OR x.auditor_name LIKE ? OR x.escort_name LIKE ? OR x.start_process LIKE ?))
                     OR EXISTS (SELECT 1 FROM ia_case_dept_person pr WHERE pr.case_id=c.case_id AND pr.user_name LIKE ?))";
            for ($i = 0; $i < 9; $i++) $p[] = '%' . $k . '%';
        }
    }
    $sql = "SELECT c.*,
                   (SELECT GROUP_CONCAT(x.dept_name ORDER BY x.sort_order SEPARATOR '、')
                      FROM ia_case_dept x WHERE x.case_id=c.case_id) AS dept_list,
                   (SELECT COUNT(*) FROM ia_nc n WHERE n.case_id=c.case_id AND COALESCE(n.is_deleted,0)=0) AS nc_cnt,
                   (SELECT COUNT(*) FROM ia_check k WHERE k.case_id=c.case_id AND COALESCE(k.is_deleted,0)=0) AS check_cnt
              FROM ia_case c WHERE " . implode(' AND ', $w) . " ORDER BY c.year DESC, c.seq_no DESC, c.case_id DESC";
    $st = $db->prepare($sql); $st->execute($p);
    $rowsOut = $st->fetchAll(PDO::FETCH_ASSOC);
    // 同一次稽核／第N天（2026-11-23 老師建議）：依日期即時推導，同年度算一次
    $rmaps = [];
    foreach ($rowsOut as &$ro) {
        $y = (int)$ro['year'];
        if (!isset($rmaps[$y])) $rmaps[$y] = ia_case_round_map($db, $y);
        $ri = $rmaps[$y][(int)$ro['case_id']] ?? null;
        $ro['seq_label'] = $ri['label'] ?? ('第' . $ro['seq_no'] . '次');
        $ro['round_last'] = $ri['round_last'] ?? '';
    }
    unset($ro);
    jout(['rows' => $rowsOut]);
}

case 'case_notice_table': {
    // 通知上顯示整張稽核時程表（被通知者的時段標色）：與案件有關的人即可看
    $cid = (int)($_GET['case_id'] ?? 0);
    if (!$perms['canView'] && !iaCaseRelated($db, $uid, $cid)) jerr('無檢視權限', 403);
    $st = $db->prepare("SELECT * FROM ia_case WHERE case_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$cid]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) jerr('找不到這張稽核通知單', 404);
    $out = [];
    foreach (ia_case_slots($db, $c) as $sl) {
        $out[] = ['date' => eg_fmt_date($sl['date']), 'time' => $sl['time'], 'end' => $sl['end'], 'sp' => $sl['sp'],
                  'units' => $sl['units'], 'aud' => array_values($sl['aud']), 'esc' => array_values($sl['esc']),
                  'mine' => isset($sl['aud'][$uid]) || isset($sl['esc'][$uid])];
    }
    usort($out, function ($a, $b) { return strcmp($a['date'] . $a['time'], $b['date'] . $b['time']); });
    jout(['slots' => $out, 'case_no' => (string)$c['case_no']]);
}

case 'case_get': {
    $cid = (int)($_GET['case_id'] ?? 0);
    // 沒有內稽檢視權的人：只要是這張通知單的稽核員／陪檢員／組長，或收到它的通知，就可以看（通知上直接開列印版用）
    if (!$perms['canView'] && !iaCaseRelated($db, $uid, $cid)) jerr('無檢視權限', 403);
    $st = $db->prepare("SELECT * FROM ia_case WHERE case_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$cid]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) jerr('找不到這張稽核通知單', 404);
    $st = $db->prepare("SELECT * FROM ia_case_dept WHERE case_id=? ORDER BY sort_order, cd_id");
    $st->execute([$cid]);
    $c['depts'] = $st->fetchAll(PDO::FETCH_ASSOC);
    $rm = ia_case_round_map($db, (int)$c['year'])[$cid] ?? null;
    $c['seq_label']  = $rm['label'] ?? ('第' . $c['seq_no'] . '次');
    $c['round_last'] = $rm['round_last'] ?? '';
    // 稽核員／陪檢員可多位，人員一律由 ia_case_dept_person 帶出（舊資料會自動回退）
    $pmap = ia_cd_people_map($db, array_map(function ($d) { return (int)$d['cd_id']; }, $c['depts']), $c['depts']);
    foreach ($c['depts'] as &$_d) {
        $pp = $pmap[(int)$_d['cd_id']] ?? ['auditor' => [], 'escort' => []];
        $_d['auditors']     = $pp['auditor'];
        $_d['escorts']      = $pp['escort'];
        $_d['auditor_name'] = ia_cd_names($pp['auditor']);
        $_d['escort_name']  = ia_cd_names($pp['escort']);
    }
    unset($_d);
    $st = $db->prepare("SELECT check_id, kind, half, title, auditor_name, check_date, status
                          FROM ia_check WHERE case_id=? AND COALESCE(is_deleted,0)=0 ORDER BY check_id");
    $st->execute([$cid]);
    $c['checks'] = $st->fetchAll(PDO::FETCH_ASSOC);
    $st = $db->prepare("SELECT nc_id, nc_no, dept_name, nc_type, stage, due_date, fact
                          FROM ia_nc WHERE case_id=? AND COALESCE(is_deleted,0)=0 ORDER BY nc_no");
    $st->execute([$cid]);
    $c['ncs'] = $st->fetchAll(PDO::FETCH_ASSOC);
    // 會議紀錄狀態（不重複建立，只顯示連結）
    foreach ([['pre_meeting_id', 'pre'], ['end_meeting_id', 'end']] as $mm) {
        $mid = (int)($c[$mm[0]] ?? 0);
        $c[$mm[1] . '_meeting'] = null;
        if ($mid) {
            try {
                $q = $db->prepare("SELECT meeting_id, subject, meeting_date, status FROM meeting_record WHERE meeting_id=?");
                $q->execute([$mid]);
                $c[$mm[1] . '_meeting'] = $q->fetch(PDO::FETCH_ASSOC) ?: null;
            } catch (Throwable $e) {}
        }
    }
    jout(['row' => $c]);
}

case 'case_save': {
    iaReqAdmin($perms);
    $cid  = (int)($_POST['case_id'] ?? 0);
    $nd   = iaDate($_POST['notify_date'] ?? '');
    if (!$nd) jerr('請填通知日期');
    $af = iaDate($_POST['audit_from'] ?? '');
    $at = iaDate($_POST['audit_to'] ?? '');
    if ($af && $at && $at < $af) jerr('稽核結束日期不可早於開始日期');
    $ems = iaTime($_POST['end_meet_start'] ?? '');
    $eme = iaTime($_POST['end_meet_end'] ?? '');
    if ($ems && $eme && $eme < $ems) jerr('結束會議的結束時間不可早於開始時間');
    // 事前會議（日期前端預設＝稽核起）；與受稽時段的重疊／先後檢查在下面受稽列解析完之後做
    $pmd = iaDate($_POST['pre_meet_date'] ?? '');
    $pms = iaTime($_POST['pre_meet_start'] ?? '');
    $pme = iaTime($_POST['pre_meet_end'] ?? '');
    $pmp = mb_substr(trim((string)($_POST['pre_meet_place'] ?? '')), 0, 150) ?: null;

    /* 已完成的通知單一律不可修改（2026-09-18 使用者要求）：前端會把欄位鎖起來，
       這裡同規則再擋一次（鐵律8）。要改請先由內稽管理員輸入操作確認密碼取消完成。 */
    if ($cid) {
        $q0 = $db->prepare("SELECT status FROM ia_case WHERE case_id=? AND COALESCE(is_deleted,0)=0");
        $q0->execute([$cid]);
        $st0 = (string)($q0->fetchColumn() ?: '');
        if (in_array($st0, ['issued', 'executing', 'closed'], true)) {
            jerr('這張通知單已經完成，不可修改。請先由內稽管理員按「取消完成」（需輸入操作確認密碼）。');
        }
    }

    /* 製表日期不可晚於通知日期（2026-09-18 使用者要求；簽章與製表印在同一張紙上，規則一致）。
       前端把欄位的 max 設成通知日期，這裡同規則再擋一次（鐵律8）。 */
    $mkd = iaDate($_POST['maker_date'] ?? '');
    if ($mkd && $mkd > $nd) jerr('製表日期不可晚於通知日期（' . $nd . '）');

    /* 每個受稽單位需要幾分鐘：存起來，重開這張單才不會變回預設值，
       送出前的「來不來得及開結束會議」也要靠它（後端自己算，不採信前端算好的結果）。 */
    $unitMin = (int)($_POST['unit_minutes'] ?? 0);
    $unitMin = ($unitMin > 0 && $unitMin <= 600) ? $unitMin : null;

    $year   = (int)substr($nd, 0, 4);
    /* 這張單的業務日期＝稽核起日（沒填就退回通知日期）。人員的在職狀態、部門職稱與資格任期
       一律以它為準（ai-rules/22）——否則補 2025 年的歷史單據時，當時在職現已離職的人一律
       解析不到，畫面上明明選得到、按存檔卻被擋下來。前端也是用同一個日期取清單（鐵律8 同規則）。 */
    $caseAsof = $af ?: $nd;
    // 稽核組長／稽核員／陪檢員都是挑「職務」（uid:deptId:posId），資格認到人員＋部門＋職稱。
    // 後端一定要再驗一次資格，不能只擋前端下拉（鐵律8）。
    $leader = null; $leaderName = null; $leaderDept = null; $leaderPos = null;
    $leaderKey = trim((string)($_POST['leader_key'] ?? ''));
    if ($leaderKey !== '') {
        $lp = ia_resolve_post($db, $leaderKey, 'auditor', $caseAsof);
        if (!$lp) jerr('稽核組長的職務不存在或沒有稽核員資格');
        $leader = $lp['user_id']; $leaderName = $lp['user_name'];
        $leaderDept = $lp['dept_id']; $leaderPos = $lp['position_id'];
    } elseif (($lid = iaInt($_POST['leader_id'] ?? '')) !== null) {
        // 舊版前端／既有資料只送 user_id 時仍收得下
        $q = $db->prepare("SELECT user_cname FROM `user` WHERE id=?"); $q->execute([$lid]);
        $leaderName = (string)($q->fetchColumn() ?: '');
        if ($leaderName === '') jerr('稽核組長不存在');
        $leader = $lid;
    }
    $depts = json_decode((string)($_POST['depts'] ?? '[]'), true);
    if (!is_array($depts)) $depts = [];

    // 使用者指定的規則，前端擋一次、後端同規則再擋一次（鐵律8）
    // 2026-08-27 起稽核員／陪檢員都可以多位，驗證改成對整份名單做。
    $seenProc = [];
    foreach ($depts as $ri => $d) {
        $proc = trim((string)($d['start_process'] ?? ''));
        $aks  = iaRowPostKeys($d, 'auditor');
        $eks  = iaRowPostKeys($d, 'escort');
        // 整列全空的（末列常常是按 ↓ 加出來還沒填的）不參與驗證
        $any = ($aks || $eks);
        if (!$any) foreach ((array)$d as $v) { if (!is_array($v) && trim((string)$v) !== '') { $any = true; break; } }
        if (!$any) continue;

        // ①同一張通知單裡，相同的稽核起始主過程不可重複
        if ($proc !== '') {
            $k = mb_strtolower($proc) . '|' . (int)iaInt($d['dept_id'] ?? '');   // 同群組可有多個受稽單位
            if (isset($seenProc[$k])) {
                jerr('「' . $proc . '」在同一次稽核裡重複了（第 ' . ($seenProc[$k] + 1) . ' 列與第 ' . ($ri + 1) . ' 列）');
            }
            $seenProc[$k] = $ri;
        }
        // ②每一種名單裡不可有重複的人（同一人的不同職務也算重複）
        foreach ([['auditor', $aks, '稽核員'], ['escort', $eks, '陪檢員']] as $kk) {
            if (count($kk[1]) > IA_CD_PERSON_MAX) {
                jerr('第 ' . ($ri + 1) . ' 列的' . $kk[2] . '最多 ' . IA_CD_PERSON_MAX . ' 位');
            }
            $seenU = [];
            foreach ($kk[1] as $key) {
                list($u) = ia_post_parse($key);
                if (!$u) continue;
                if (isset($seenU[$u])) jerr('第 ' . ($ri + 1) . ' 列的' . $kk[2] . '有同一個人被選了兩次');
                $seenU[$u] = 1;
            }
        }
        // ③陪檢員不可與稽核員是同一個人（不同職務也不行，因為是同一個人）
        $au = [];
        foreach ($aks as $key) { list($u) = ia_post_parse($key); if ($u) $au[$u] = 1; }
        foreach ($eks as $key) {
            list($u) = ia_post_parse($key);
            if ($u && isset($au[$u])) jerr('第 ' . ($ri + 1) . ' 列的陪檢員不可與稽核員是同一個人');
        }
        /* ④**受稽日期必須落在稽核期間內**（2026-09-18 使用者指正：這要在存檔當下就擋，
           不可以讓它存進去、事後才在別的畫面提醒）。
           實際發生過：某張單的稽核期間是 12/03，五個受稽單位卻都填 12/04，
           於是「建立查檢表」抓到的日期與通知單對不起來。 */
        $ad = iaDate($d['audited_date'] ?? '');
        if ($ad && $af) {
            $end = $at ?: $af;
            if ($ad < $af || $ad > $end) {
                jerr('第 ' . ($ri + 1) . ' 列的受稽日期 ' . $ad . ' 不在稽核期間內（'
                     . $af . ($end !== $af ? (' ～ ' . $end) : '') . '）。'
                     . '請改受稽日期，或把上方的稽核期間調整成涵蓋這一天。');
            }
        }
    }

/* ---- 人員一律在「交易之前」解析好（2026-09-18 修）----
   `ia_resolve_post()` 底下的資格判定會跑 `CREATE TABLE IF NOT EXISTS`（AS 文件負責人自動資格那一段），
   **DDL 在 MySQL 是隱式 commit**：在交易裡跑一次就把交易偷偷結掉，後面的 `$db->commit()` 直接丟
   「There is no active transaction」、`rollBack()` 又再丟一次，畫面只看到一片空白的 HTTP 500，
   而受稽單位其實已經被刪掉一半＝資料不完整。實測：這一列有稽核員時必現（陪檢員那條路不會碰到那段）。
   所以連同「原本就掛在這張單上的人」一起在交易外算完，交易裡只做純寫入。 */
$wasOn = [];
if ($cid) {
    try {
        $q = $db->prepare("SELECT kind, user_id FROM ia_case_dept_person WHERE case_id=? AND user_id IS NOT NULL");
        $q->execute([$cid]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $wasOn[$r['kind'] . '-' . (int)$r['user_id']] = 1;
        $q = $db->prepare("SELECT auditor_id, escort_id FROM ia_case_dept WHERE case_id=?");
        $q->execute([$cid]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ((int)$r['auditor_id']) $wasOn['auditor-' . (int)$r['auditor_id']] = 1;
            if ((int)$r['escort_id'])  $wasOn['escort-'  . (int)$r['escort_id']]  = 1;
        }
    } catch (Throwable $e) {}
}
$userSt0   = $db->prepare("SELECT user_cname FROM `user` WHERE id=?");
$rowPeople = [];      // $depts 的索引 → ['auditor'=>[...], 'escort'=>[...]]
$rowNo     = 0;       // 錯誤訊息用的列號（與底下寫入時的計數規則一致）
foreach ($depts as $di => $d) {
    $did0 = iaInt($d['dept_id'] ?? '');
    $dn0  = trim((string)($d['dept_name'] ?? ''));
    if (!$did0 && $dn0 === '' && trim((string)($d['start_process'] ?? '')) === '') continue;
    $rowNo++;
    $people = [];
    foreach ([['auditor', '稽核員'], ['escort', '陪檢員']] as $kk) {
        list($kind, $label) = $kk;
        $list = [];
        foreach (iaRowPostKeys($d, $kind) as $key) {
            $rp = ia_resolve_post($db, $key, $kind, $caseAsof);
            if (!$rp) {
                list($ku, $kd, $kp) = ia_post_parse($key);
                if (!$ku || !isset($wasOn[$kind . '-' . $ku])) {
                    jerr('第 ' . $rowNo . ' 列的' . $label . '沒有該職務的' . $label . '資格');
                }
                $userSt0->execute([$ku]);
                $kn = (string)($userSt0->fetchColumn() ?: '');
                if ($kn === '') jerr('第 ' . $rowNo . ' 列的' . $label . '不存在');
                $rp = ['user_id' => $ku, 'user_name' => $kn, 'dept_id' => $kd ?: null, 'position_id' => $kp ?: null];
            }
            $list[] = ['user_id' => $rp['user_id'], 'user_name' => $rp['user_name'],
                       'dept_id' => $rp['dept_id'], 'position_id' => $rp['position_id']];
        }
        if (!$list && ($legacy = iaInt($d[$kind . '_id'] ?? '')) !== null) {
            $userSt0->execute([$legacy]);
            $ln = (string)($userSt0->fetchColumn() ?: '');
            if ($ln !== '') $list[] = ['user_id' => $legacy, 'user_name' => $ln,
                                       'dept_id' => null, 'position_id' => null];
        }
        $people[$kind] = $list;
    }
    $rowPeople[$di] = $people;
}

    // 事前會議不可與受稽時段重疊、要在第一列受稽前結束（前端同規則即時檢查；這裡再擋一次＝鐵律8）
    if ($pmd && $pms) {
        $pcErr = ia_pre_meet_check($pmd, $pms, $pme, array_map(function ($d) {
            return ['audited_date' => iaDate($d['audited_date'] ?? ''), 'audited_time' => iaTime($d['audited_time'] ?? '')];
        }, $depts), $unitMin ?: 60);
        if ($pcErr !== '') jerr($pcErr);
    }

    $db->beginTransaction();
    try {
        if ($cid) {
            $q = $db->prepare("SELECT * FROM ia_case WHERE case_id=? AND COALESCE(is_deleted,0)=0");
            $q->execute([$cid]);
            $old = $q->fetch(PDO::FETCH_ASSOC);
            if (!$old) { $db->rollBack(); jerr('找不到這張稽核通知單', 404); }
            $db->prepare("UPDATE ia_case SET year=?, notify_date=?, audit_from=?, audit_to=?,
                              leader_id=?, leader_name=?, leader_dept_id=?, leader_position_id=?,
                              end_meet_date=?, end_meet_start=?, end_meet_end=?,
                              end_meet_place=?, remark=?, unit_minutes=?,
                              pre_meet_date=?, pre_meet_start=?, pre_meet_end=?, pre_meet_place=?, updated_at=NOW() WHERE case_id=?")
               ->execute([$year, $nd, $af, $at, $leader, $leaderName ?: null, $leaderDept, $leaderPos,
                          iaDate($_POST['end_meet_date'] ?? ''), $ems, $eme,
                          mb_substr(trim((string)($_POST['end_meet_place'] ?? '')), 0, 150) ?: null,
                          trim((string)($_POST['remark'] ?? '')) ?: null, $unitMin,
                          $pmd, $pms, $pme, $pmp, $cid]);
            // 製表人可事後修改（2026-09-14）
            if (($mk = iaMakerFromPost($db, (string)($old['maker_date'] ?? ''))) !== null) {
                $db->prepare("UPDATE ia_case SET maker_id=?, maker_name=?, maker_date=? WHERE case_id=?")
                   ->execute([$mk['id'], $mk['name'], $mk['date'], $cid]);
            }
        } else {
            $q = $db->prepare("SELECT COALESCE(MAX(seq_no),0)+1 FROM ia_case WHERE year=? AND COALESCE(is_deleted,0)=0");
            $q->execute([$year]);
            $seq = (int)$q->fetchColumn();
            // 件號依「稽核日期（稽核起）」產生，沒填才退回通知日期（2026-09-14 使用者拍板，
            // 與 2024 兩張紙本 241115001／241216001 的編法一致）
            $caseNo = ia_next_case_no($db, $af ?: $nd);
            // 製表人：前端有指定就用指定的，沒指定＝建檔者本人（原本的行為）
            $mkNew = iaMakerFromPost($db, $nd) ?: ['id' => $uid, 'name' => $uname, 'date' => $nd];
            if ($mkNew['id'] === null) $mkNew['date'] = null;
            $db->prepare("INSERT INTO ia_case (year, seq_no, case_no, notify_date, audit_from, audit_to,
                              leader_id, leader_name, leader_dept_id, leader_position_id,
                              end_meet_date, end_meet_start, end_meet_end, end_meet_place,
                              remark, status, maker_id, maker_name, maker_date, unit_minutes,
                              pre_meet_date, pre_meet_start, pre_meet_end, pre_meet_place,
                              created_by, created_by_name, created_at, updated_at)
                          VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?, 'draft', ?,?,?,?,?,?,?,?,?,?, NOW(), NOW())")
               ->execute([$year, $seq, $caseNo, $nd, $af, $at, $leader, $leaderName ?: null, $leaderDept, $leaderPos,
                          iaDate($_POST['end_meet_date'] ?? ''), $ems, $eme,
                          mb_substr(trim((string)($_POST['end_meet_place'] ?? '')), 0, 150) ?: null,
                          trim((string)($_POST['remark'] ?? '')) ?: null,
                          $mkNew['id'], $mkNew['name'], $mkNew['date'], $unitMin,
                          $pmd, $pms, $pme, $pmp, $uid, $uname]);
            $cid = (int)$db->lastInsertId();
        }

        $db->prepare("DELETE FROM ia_case_dept_person WHERE case_id=?")->execute([$cid]);
        $db->prepare("DELETE FROM ia_case_dept WHERE case_id=?")->execute([$cid]);
        $ins = $db->prepare("INSERT INTO ia_case_dept (case_id, sort_order, start_process, dept_id, dept_name,
                                 audited_date, audited_time, improve_due)
                             VALUES (?,?,?,?,?,?,?,?)");
        $nameSt = $db->prepare("SELECT name FROM department WHERE id=?");
        $i = 0;
        // 預定完成改善欄位已從畫面取消（2026-11-23）：沒填就由「最後一天稽核日期＋一個月內最後工作日」自動帶，
        // 稽核報告表與不符合通知單的要求完成期限仍讀得到這個值
        $lastAud = (string)($at ?: '');
        foreach ($depts as $d0) { $ad0 = iaDate($d0['audited_date'] ?? ''); if ($ad0 && $ad0 > $lastAud) $lastAud = $ad0; }
        $autoDue = $lastAud ? ia_improve_due($db, $lastAud) : '';
        foreach ($depts as $di => $d) {
            $did = iaInt($d['dept_id'] ?? '');
            $dn  = trim((string)($d['dept_name'] ?? ''));
            if ($did) { $nameSt->execute([$did]); $dn = (string)($nameSt->fetchColumn() ?: $dn); }
            if (!$did && $dn === '' && trim((string)($d['start_process'] ?? '')) === '') continue;
            $i++;
            // 人員已在交易之前解析並驗過資格（見上面那段註解，禁止在交易裡再解析一次）
            $people = $rowPeople[$di] ?? ['auditor' => [], 'escort' => []];
            $ins->execute([$cid, $i * 10, mb_substr(trim((string)($d['start_process'] ?? '')), 0, 150) ?: null,
                           $did, $dn ?: null,
                           iaDate($d['audited_date'] ?? ''), iaTime($d['audited_time'] ?? ''),
                           iaDate($d['improve_due'] ?? '') ?: ($autoDue ?: null)]);
            $cdId = (int)$db->lastInsertId();
            // 人員的唯一寫入點（順便同步 ia_case_dept 上的顯示快取）
            ia_cd_people_set($db, $cdId, $cid, 'auditor', $people['auditor']);
            ia_cd_people_set($db, $cdId, $cid, 'escort',  $people['escort']);
        }
        $db->commit();
    } catch (Throwable $e) {
        /* 交易中若有人跑過 DDL（CREATE/ALTER）就會隱式 commit，這時 rollBack() 自己會再丟一次例外，
           把真正的錯誤蓋掉變成一片空白的 HTTP 500（實際發生過）。先問還在不在交易裡再回滾。 */
        if ($db->inTransaction()) $db->rollBack();
        jerr('儲存失敗：' . $e->getMessage(), 500);
    }

    // 已建立的會議紀錄（草稿／退回中）一律跟著通知單的日期時間地點走，避免通知與實際不符
    try { ia_case_meetings_sync($db, $cid); } catch (Throwable $e) { error_log('ia_case_meetings_sync: ' . $e->getMessage()); }

    // 稽核日期被改過的話件號要跟著重編（只重編還是草稿且未執行的；已發出的紙本印著舊號不動）
    $sync = ia_case_sync_no($db, $cid);
    jout(['case_id' => $cid, 'case_no' => $sync['new'], 'no_changed' => $sync['changed'], 'no_old' => $sync['old']]);
}

/* 完成稽核通知單（2026-09-18 使用者要求）：填完按一次，之後不可修改；
   **完成之後才會送審核**——開了自動簽核就在這一刻把核准／審查兩格簽完。 */
/* 共用地點選單（與會議紀錄、訪談記錄同一份）：填單的人可新增一個 */
case 'place_add': {
    iaReqAdmin($perms);
    try { jout(['name'=>eg_place_add($db, (string)($_POST['name'] ?? ''))]); } catch (RuntimeException $e) { jerr($e->getMessage()); }
}
case 'case_complete': {
    iaReqAdmin($perms);
    $cid = (int)($_POST['case_id'] ?? 0);
    $sd  = iaDate($_POST['sign_date'] ?? '') ?: '';   // 簽章／製表日期，不可晚於通知日期（lib 內再驗一次）
    try { $r = ia_case_complete($db, $cid, $uid, $uname, $sd); }
    catch (Throwable $e) { jerr($e->getMessage()); }
    jout($r);
}

/* 已完成的通知單改稽核日期：不需取消完成，改完自動重發通知、重建行事曆 */
case 'case_redate': {
    iaReqAdmin($perms);
    $cid = (int)($_POST['case_id'] ?? 0);
    try {
        $r = ia_case_redate($db, $cid, $uid, iaDate($_POST['audit_from'] ?? '') ?: '', iaDate($_POST['audit_to'] ?? '') ?: '',
                            !empty($_POST['shift']));
    } catch (Throwable $e) { jerr($e->getMessage()); }
    jout($r);
}

/* 取消完成（改回草稿）：**只有內稽管理員、而且要輸入操作確認密碼**（使用者指定）。
   自動簽核寫進去的章會一併清掉——單據要回去改，那兩個章就不成立了。 */
case 'case_reopen': {
    iaReqAdmin($perms);
    require_once $document_root . '/EGsystem/src/common/confirm_password_lib.php';
    $chk = eg_confirm_password_verify_scoped($db, $uid, (string)($_POST['password'] ?? ''), 'ia_case_reopen');
    if (empty($chk['ok'])) jerr($chk['msg'] ?: '操作確認密碼不正確', 403);
    $cid = (int)($_POST['case_id'] ?? 0);
    try { $r = ia_case_reopen($db, $cid, $uid, $uname); }
    catch (Throwable $e) { jerr($e->getMessage()); }
    jout($r);
}

/* 結案前先告訴使用者「底下還有什麼沒收尾」（2026-09-22 使用者問「稽核通知單要怎麼結案」）。
   只回數字不做判斷，要不要照樣結案由管理員決定——硬擋住的話，改善期拖很久的 IA 單
   會讓整張通知單一年都結不了案。 */
case 'case_close_info': {
    iaReqView($perms);
    $cid = (int)($_GET['case_id'] ?? 0);
    $q = $db->prepare("SELECT case_id, case_no, seq_no, status FROM ia_case
                        WHERE case_id=? AND COALESCE(is_deleted,0)=0");
    $q->execute([$cid]);
    $c = $q->fetch(PDO::FETCH_ASSOC);
    if (!$c) jerr('找不到這張稽核通知單', 404);
    $one = function (string $sql) use ($db, $cid): int {
        try { $st = $db->prepare($sql); $st->execute([$cid]); return (int)$st->fetchColumn(); }
        catch (Throwable $e) { return 0; }
    };
    jout(['case' => $c,
          'check_all'  => $one("SELECT COUNT(*) FROM ia_check WHERE case_id=? AND COALESCE(is_deleted,0)=0"),
          'check_open' => $one("SELECT COUNT(*) FROM ia_check WHERE case_id=? AND COALESCE(is_deleted,0)=0 AND status<>'done'"),
          'nc_all'     => $one("SELECT COUNT(*) FROM ia_nc WHERE case_id=? AND COALESCE(is_deleted,0)=0"),
          'nc_open'    => $one("SELECT COUNT(*) FROM ia_nc WHERE case_id=? AND COALESCE(is_deleted,0)=0 AND stage<>'closed'")]);
}

case 'case_status': {
    iaReqAdmin($perms);
    $cid = (int)($_POST['case_id'] ?? 0);
    $to  = (string)($_POST['status'] ?? '');
    if (!in_array($to, ['draft', 'issued', 'executing', 'closed'], true)) jerr('狀態不正確');
    $q = $db->prepare("SELECT * FROM ia_case WHERE case_id=? AND COALESCE(is_deleted,0)=0");
    $q->execute([$cid]);
    $c = $q->fetch(PDO::FETCH_ASSOC);
    if (!$c) jerr('找不到這張稽核通知單', 404);
    /* 草稿不可以直接結案（2026-09-22）：那張單還沒按「完成」，核准／審查都還沒簽，
       結案等於跳過整個流程。前端不給按、這裡同規則再擋一次（鐵律8）。 */
    if ((string)$c['status'] === 'draft' && in_array($to, ['executing', 'closed'], true)) {
        jerr('這張通知單還是草稿，請先按「完成」把它發出，才能標記為執行中／結案');
    }
    // 結案要等結束會議完成（會議紀錄狀態 done）——前端不給按、這裡同規則再擋一次（鐵律8）
    if ($to === 'closed' && (string)$c['status'] !== 'closed') {
        $meetOk = false;
        if ((int)($c['end_meeting_id'] ?? 0)) {
            try {
                $mq = $db->prepare("SELECT status FROM meeting_record WHERE meeting_id=?");
                $mq->execute([(int)$c['end_meeting_id']]);
                $meetOk = ((string)$mq->fetchColumn() === 'done');
            } catch (Throwable $e) {}
        }
        if (!$meetOk) jerr('結束會議還沒完成（會議紀錄要送出完成），完成後才能結案');
    }
    // 「實際實施」＝執行中或已結案；年度計劃表的◎就是看這個旗標
    $executed = in_array($to, ['executing', 'closed'], true) ? 1 : 0;
    $edate = $executed ? (iaDate($_POST['executed_date'] ?? '') ?: ($c['audit_from'] ?: $c['notify_date'])) : null;
    $db->prepare("UPDATE ia_case SET status=?, executed=?, executed_date=?, updated_at=NOW() WHERE case_id=?")
       ->execute([$to, $executed, $edate, $cid]);
    jout(['saved' => true]);
}

case 'case_delete': {
    // 管理員可刪「已建立但尚未結案」的通知單（2026-09-11 使用者交辦）。
    // 前端擋一次、這裡同規則再擋一次（鐵律8）：已結案的一律不給刪，
    // 底下還有不符合通知單的也不給刪（刪了那些 IA 單會變孤兒、仍留在清單與稽核報告表裡）。
    iaReqAdmin($perms);
    $cid = (int)($_POST['case_id'] ?? 0);
    $q = $db->prepare("SELECT case_id, case_no, year, seq_no, status FROM ia_case
                        WHERE case_id=? AND COALESCE(is_deleted,0)=0");
    $q->execute([$cid]);
    $c = $q->fetch(PDO::FETCH_ASSOC);
    if (!$c) jerr('找不到這張稽核通知單（可能已被刪除，請重新整理清單）', 404);
    if ($c['status'] === 'closed') jerr('這張通知單已結案，不可刪除。要刪請先把狀態改回「執行中」。');

    $q = $db->prepare("SELECT COUNT(*) FROM ia_nc WHERE case_id=? AND COALESCE(is_deleted,0)=0");
    $q->execute([$cid]);
    $ncCnt = (int)$q->fetchColumn();
    if ($ncCnt > 0) jerr('這張通知單底下還有 ' . $ncCnt . ' 張不符合通知單，請先到「不符合通知單」分頁處理或刪除。');

    $q = $db->prepare("SELECT COUNT(*) FROM ia_check WHERE case_id=? AND COALESCE(is_deleted,0)=0");
    $q->execute([$cid]);
    $chkCnt = (int)$q->fetchColumn();

    try {
        $db->beginTransaction();
        $db->prepare("UPDATE ia_case SET is_deleted=1, updated_at=NOW() WHERE case_id=?")->execute([$cid]);
        $db->prepare("UPDATE ia_check SET is_deleted=1 WHERE case_id=?")->execute([$cid]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        jerr('刪除失敗：' . $e->getMessage(), 500);
    }

    // 刪除是不可逆的管理動作（雖然是軟刪除），留一筆稽核軌跡
    try {
        $db->prepare("INSERT INTO audit_log (action_type, target_type, target_id, target_name, changes, user_id, operator, created_at)
                      VALUES ('delete','ia_case',?,?,?,?,?,NOW())")
           ->execute([(string)$cid,
                      (string)($c['case_no'] ?: ($c['year'] . ' 第' . $c['seq_no'] . '次')),
                      json_encode(['status' => $c['status'], 'checks_deleted' => $chkCnt], JSON_UNESCAPED_UNICODE),
                      $uid, $uname]);
    } catch (Throwable $e) {}

    jout(['deleted' => true, 'check_cnt' => $chkCnt]);
}

/* ============================ 查檢表（AS／系統／績效） ============================ */
case 'check_bank': {
    // 建立查檢表前先看題庫，讓使用者勾要查哪幾項
    iaReqAudit($perms);
    $kind = (string)($_GET['kind'] ?? '');
    if (!isset(IA_CHECK_KINDS[$kind])) jerr('查檢表種類不正確');
    $year = (int)($_GET['year'] ?? substr($today, 0, 4));
    if ($kind === 'as') {
        // 條文原文看不出實務上在查什麼，故一併帶出作業項目（品管檢測／外包加工…）供挑選與快速勾選
        $rows = ia_as_clauses($db);
        $map  = ia_clause_task_map($db, array_column($rows, 'clause_id'));
        foreach ($rows as &$r) { $r['tasks'] = $map[(int)$r['clause_id']] ?? []; }
        unset($r);
        // 作業項目標籤要分類（2026-09-14）：依 AS 文件編號第二段的部門代碼歸到部門底下
        jout(['kind' => $kind, 'rows' => $rows, 'dept_codes' => ia_as_dept_code_names($db)]);
    }
    elseif ($kind === 'system') {
        // 2026-09-15 使用者要求：要能「從部門挑到我這次要稽核的表單」，
        // 所以每一份表單一併帶出它的部門（編號的部門代碼推導）與對應的品質管理系統要求。
        jout(['kind' => $kind, 'rows' => ia_system_forms_full($db), 'dept_codes' => ia_as_dept_code_names($db)]);
    }
    elseif ($kind === 'type') {
        /* 產品型態稽核表：題目＝某一張型態識別文件管制表的項目列。
           還沒挑管制表時只回清單（畫面要先選一張才有題目可勾），挑了才回它的項目列。
           被標「不列入」的不帶（使用者 2026-09-22 拍板），判定由稽核員自己填、不自動帶。 */
        $srcDoc = iaInt($_GET['src_doc_id'] ?? '');
        jout(['kind' => $kind,
              'rows'      => $srcDoc ? ia_type_ctrl_items($db, $srcDoc) : [],
              'type_docs' => ia_type_ctrl_docs($db, (string)($_GET['doc_kw'] ?? '')),
              'src_doc'   => $srcDoc ? ia_type_ctrl_head($db, $srcDoc) : null]);
    }
    else {
        // 績效執行稽核查檢表稽核的是「去年整年度」，且達成／沒達成與受稽人（擔當者）全自動帶
        $ay = ia_kpi_audit_year((string)($_GET['check_date'] ?? ''));
        jout(['kind' => $kind, 'rows' => ia_kpi_audit_rows($db, $ay), 'audit_year' => $ay]);
    }
}

case 'check_list': {
    iaReqView($perms);
    $w = ['COALESCE(k.is_deleted,0)=0']; $p = [];
    $year = iaInt($_GET['year'] ?? '');
    if ($year) { $w[] = 'k.year=?'; $p[] = $year; }
    $kind = (string)($_GET['kind'] ?? '');
    if ($kind !== '' && isset(IA_CHECK_KINDS[$kind])) { $w[] = 'k.kind=?'; $p[] = $kind; }
    $cid = iaInt($_GET['case_id'] ?? '');
    if ($cid) { $w[] = 'k.case_id=?'; $p[] = $cid; }
    $kw = trim((string)($_GET['kw'] ?? ''));
    if ($kw !== '') {
        foreach (preg_split('/\s+/', $kw) as $k) {
            if ($k === '') continue;
            $w[] = "(k.title LIKE ? OR k.auditor_name LIKE ?
                     OR EXISTS (SELECT 1 FROM ia_check_item x WHERE x.check_id=k.check_id
                        AND (x.col_a LIKE ? OR x.col_b LIKE ? OR x.col_c LIKE ? OR x.evidence LIKE ? OR x.remark LIKE ?)))";
            for ($i = 0; $i < 7; $i++) $p[] = '%' . $k . '%';
        }
    }
    $sql = "SELECT k.*, c.case_no,
                   (SELECT COUNT(*) FROM ia_check_item i WHERE i.check_id=k.check_id AND i.is_header=0) AS item_cnt,
                   (SELECT COUNT(*) FROM ia_check_item i WHERE i.check_id=k.check_id AND i.result='ng')    AS ng_cnt,
                   (SELECT COUNT(*) FROM ia_check_item i WHERE i.check_id=k.check_id AND i.is_header=0
                                                           AND (i.result IS NULL OR i.result='')) AS todo_cnt
              FROM ia_check k LEFT JOIN ia_case c ON c.case_id=k.case_id
             WHERE " . implode(' AND ', $w) . " ORDER BY k.year DESC, k.check_date DESC, k.check_id DESC";
    $st = $db->prepare($sql); $st->execute($p);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    /* 一張都沒有的時候，順便回報「別的年度各有幾張」（2026-09-22 使用者回報
       「儲存甚至結案的系統稽核紀錄表都會自動消失」）。
       真相是**一張都沒有被刪掉**——頁面預設停在「進行中」的年度，而那個年度剛好是空的，
       使用者的資料其實在前一個年度。空白清單不講這件事，看起來就跟資料被刪掉一樣。
       只在「真的是空的」時才多跑這一句，平常不增加任何成本。 */
    $others = [];
    if (!$rows && $year) {
        /* 去掉年度那一條。**用位置而不是用值去找**：年度是第一個被 push 的條件，
           所以它固定是 $w[1]（$w[0] 是未刪除）與 $p[0]；
           拿值去 array_search 會有「case_id 剛好等於年度數字」這種對不到或刪錯的風險。 */
        $w2 = $w; unset($w2[1]); $w2 = array_values($w2);
        $p2 = array_slice($p, 1);
        $q2 = $db->prepare("SELECT k.year, COUNT(*) n FROM ia_check k
                             WHERE " . implode(' AND ', $w2) . "
                             GROUP BY k.year ORDER BY k.year DESC");
        $q2->execute($p2);
        $others = $q2->fetchAll(PDO::FETCH_ASSOC);
    }
    jout(['rows' => $rows, 'other_years' => $others]);
}

/* ================= 產品型態稽核表：抽樣自動建立（2026-09-22 使用者交辦）=================
   「選定哪幾個月份出貨的資料 → 隨機選定料號 → 建成產品型態稽核表」，
   排除的客戶／料號與預設抽樣筆數在「設定」裡由管理員維護。
   判定與寫入一律在共用庫 ia_type_sample_*()，這裡只負責收參數與守門。 */
case 'type_sample_meta': {
    iaReqAudit($perms);
    jout(['months'    => ia_type_ship_months($db),
          'default_n' => ia_type_sample_n($db),
          'excl'      => ia_type_excl_list($db)]);
}

case 'type_sample_draw': {
    iaReqAudit($perms);
    $months = json_decode((string)($_POST['months'] ?? $_GET['months'] ?? '[]'), true);
    $months = is_array($months) ? $months : [];
    if (!$months) jerr('請至少選一個出貨月份');
    $n    = (int)($_POST['n'] ?? $_GET['n'] ?? 0);
    if ($n <= 0) $n = ia_type_sample_n($db);
    $mode = (string)($_POST['mode'] ?? $_GET['mode'] ?? 'auditable');
    if (!in_array($mode, ['auditable', 'has_doc', 'all'], true)) $mode = 'auditable';
    $opt  = ['mode' => $mode];
    // 「不要抽到今年已經稽核過的」預設開；年度取畫面上的稽核年度（不是今天）
    $year = (int)($_POST['year'] ?? $_GET['year'] ?? 0) ?: (int)substr($today, 0, 4);
    if (empty($_POST['allow_repeat'] ?? $_GET['allow_repeat'] ?? 0)) $opt['skip_years'] = [$year];
    $pool = ia_type_sample_pool($db, $months, $opt);
    $keep = json_decode((string)($_POST['keep'] ?? $_GET['keep'] ?? '[]'), true);
    $keep = is_array($keep) ? array_values(array_filter(array_map('intval', $keep))) : [];
    $picks = ia_type_sample_draw($db, $pool, $n, $keep);
    jout(['pool' => count($pool), 'picks' => $picks]);
}

case 'type_sample_create': {
    iaReqAudit($perms);
    $cd = iaDate($_POST['check_date'] ?? '');
    if (!$cd) jerr('請填建立（稽核）日期');
    $picks = json_decode((string)($_POST['picks'] ?? '[]'), true);
    $picks = is_array($picks) ? $picks : [];
    if (!$picks) jerr('請先抽樣，並至少保留一筆要建立的料號');
    if (count($picks) > 50) jerr('一次最多建立 50 張');
    if (($gt = ia_flow_gate($db, (int)substr($cd, 0, 4), 'check')) !== '') jerr($gt);
    $caseId = iaInt($_POST['case_id'] ?? '');
    if ($caseId) {
        $q = $db->prepare("SELECT 1 FROM ia_case WHERE case_id=? AND COALESCE(is_deleted,0)=0");
        $q->execute([$caseId]);
        if (!$q->fetchColumn()) jerr('稽核案件不存在');
    }
    // 稽核人與 check_create 同一條規則：挑的是職務，後端再驗一次稽核員資格（鐵律8）
    $auditorKey = trim((string)($_POST['auditor_key'] ?? ''));
    $auditorDept = null; $auditorPos = null;
    if ($auditorKey !== '') {
        $ap = ia_resolve_post($db, $auditorKey, 'auditor', $cd);
        if (!$ap) jerr('稽核人沒有該職務的稽核員資格');
        $auditorId = $ap['user_id']; $auditorName = $ap['user_name'];
        $auditorDept = $ap['dept_id']; $auditorPos = $ap['position_id'];
    } else {
        $auditorId = $uid; $auditorName = $uname;
    }
    $r = ia_type_sample_create($db, $picks, [
        'year' => (int)substr($cd, 0, 4), 'case_id' => $caseId, 'check_date' => $cd,
        'title' => (string)($_POST['title'] ?? ''),
        'auditor_id' => $auditorId, 'auditor_name' => $auditorName,
        'auditor_dept' => $auditorDept, 'auditor_pos' => $auditorPos,
        'uid' => $uid, 'uname' => $uname]);
    jout($r);
}

/* 排除設定的主檔搜尋（客戶／料號）：一律從主檔挑，不給自由打字——
   打錯一個字那條排除規則永遠不會命中，而且完全不報錯（資料稽核踩過同一個坑）。 */
case 'type_excl_search': {
    iaReqAudit($perms);
    $dim = (string)($_GET['dim'] ?? '');
    if (!in_array($dim, ['cust', 'part'], true)) jerr('搜尋對象不正確');
    jout(['rows' => ia_type_excl_search($db, $dim, (string)($_GET['kw'] ?? ''))]);
}

case 'check_create': {
    iaReqAudit($perms);
    $kind = (string)($_POST['kind'] ?? '');
    if (!isset(IA_CHECK_KINDS[$kind])) jerr('查檢表種類不正確');
    $cd = iaDate($_POST['check_date'] ?? '');
    if (!$cd) jerr('請填稽核日期');
    /* 績效執行稽核查檢表稽核的是**去年一整年**，所以它要歸在**被稽核的那個年度**
       （2026-09-21 使用者回報：2026-01-05 建立、稽核 2025 的 KPI，卻列在 2026 的清單裡找不到）。
       其餘兩種維持「建立年＝自己的年度」。 */
    $year = ((string)($_POST['kind'] ?? '') === 'kpi')
          ? ia_kpi_audit_year($cd) : (int)substr($cd, 0, 4);
    // 績效執行稽核查檢表稽核的是**去年整年度**（2026 年建立＝稽核 2025），所以不分上／下半年
    // （2026-09-15 使用者拍板，取代原本必選 H1/H2 的作法）。
    // 注意 ia_check.year 仍然是「這張表自己的年度＝建立年」——清單、年度篩選、稽核報告表都吃它；
    // 「要稽核哪一年的 KPI」只用在抓題庫，由 check_date 即時推導（存兩份遲早對不起來）。
    $half = '';
    $bankYear = ($kind === 'kpi') ? ia_kpi_audit_year($cd) : $year;
    $caseId = iaInt($_POST['case_id'] ?? '');
    if ($caseId) {
        $q = $db->prepare("SELECT 1 FROM ia_case WHERE case_id=? AND COALESCE(is_deleted,0)=0");
        $q->execute([$caseId]);
        if (!$q->fetchColumn()) jerr('稽核案件不存在');
    }
    /* AS稽核查檢表的稽核日期只能落在某張稽核通知單的「稽核期間」內（2026-11-23 使用者要求；
       前端只列期間內的日子，這裡同規則再擋一次＝鐵律8）。沒指定件號時自動歸到涵蓋該日的那一張。 */
    if ($kind === 'as') {
        $qs = $db->prepare("SELECT case_id FROM ia_case WHERE COALESCE(is_deleted,0)=0 AND audit_from IS NOT NULL
                               AND audit_from<=? AND COALESCE(audit_to,audit_from)>=?" . ($caseId ? " AND case_id=?" : "") . " ORDER BY case_id LIMIT 1");
        $qs->execute($caseId ? [$cd, $cd, $caseId] : [$cd, $cd]);
        $hit = (int)$qs->fetchColumn();
        if (!$hit) jerr('AS稽核查檢表的稽核日期必須落在稽核通知單的「稽核期間」內，' . $cd . ' 沒有對應的稽核通知單');
        if (!$caseId) $caseId = $hit;
    }
    // 流程順序（2026 年起）：事前會議完成後才能建立查檢表
    if (($gt = ia_flow_gate($db, $caseId ? (int)$db->query("SELECT year FROM ia_case WHERE case_id=" . (int)$caseId)->fetchColumn() : $year, 'check')) !== '') jerr($gt);
    // 注意：ia_check_build_items() 把「空的 pick」當成不篩選＝整份題庫全帶。
    // 所以空陣列一定要在這裡先擋掉，否則直打 API 送 pick=[] 會安靜地建出一張 71 題的全表（前端擋得住、後端也要擋＝鐵律8）。
    $pick = json_decode((string)($_POST['pick'] ?? '[]'), true);
    $pick = is_array($pick) ? array_values(array_filter(array_map('intval', $pick))) : [];
    /* AS稽核查檢表依「過程群組」（COP1~SP02）的流程步驟建立（2026-11-23 老師建議）；
       沒有指定群組時維持舊的依條文勾選（舊資料與舊呼叫端相容）。 */
    $groupCode = ($kind === 'as') ? trim((string)($_POST['group_code'] ?? '')) : '';
    // 產品型態稽核表一次建多個料號時，不逐項挑、整張管制表的項目全帶（空 pick＝不篩選）
    $allItems = ($kind === 'type' && !empty($_POST['all_items']));
    if ($allItems) $pick = [];
    if (!$groupCode && !$pick && !$allItems) jerr('請至少勾選一個要查核的項目');
    /* 產品型態稽核表一定要指定「對哪一張型態識別文件管制表稽核」——沒有它就沒有題目，
       也印不出表頭的客戶與產品編號。前端擋一次、這裡同規則再擋一次（鐵律8）。 */
    $srcDocId = iaInt($_POST['src_doc_id'] ?? '');
    if ($kind === 'type') {
        if (!$srcDocId) jerr('請先選擇要稽核的型態識別文件管制表');
        if (!ia_type_ctrl_head($db, $srcDocId)) jerr('型態識別文件管制表不存在或已刪除');
    } else {
        $srcDocId = 0;   // 別的種類用不到，不要讓前端亂送的值寫進去
    }
    $orderNo = ($kind === 'type') ? (mb_substr(trim((string)($_POST['order_no'] ?? '')), 0, 60) ?: null) : null;
    $items = $groupCode ? ia_pgroup_build_items($db, $groupCode)
                        : ia_check_build_items($db, $kind, $bankYear, $pick, $srcDocId);
    if ($groupCode && !$items) jerr('過程群組「' . $groupCode . '」還沒有設定流程步驟，請先到「過程群組」設定');
    // 只勾到章節標題列也算沒勾（會建出一張只有標題沒有題目的空表）
    $real = 0; foreach ($items as $it) { if (!$it['is_header']) $real++; }
    if ($real === 0) jerr('請至少勾選一個要查核的項目（目前只勾到章節標題列）');

    // 稽核人挑的是職務（uid:deptId:posId），後端再驗一次稽核員資格
    $auditorKey = trim((string)($_POST['auditor_key'] ?? ''));
    $auditorDept = null; $auditorPos = null;
    if ($auditorKey !== '') {
        $ap = ia_resolve_post($db, $auditorKey, 'auditor', $cd);
        if (!$ap) jerr('稽核人沒有該職務的稽核員資格');
        $auditorId = $ap['user_id']; $auditorName = $ap['user_name'];
        $auditorDept = $ap['dept_id']; $auditorPos = $ap['position_id'];
    } else {
        $auditorId = iaInt($_POST['auditor_id'] ?? '') ?: $uid;
        $q = $db->prepare("SELECT user_cname FROM `user` WHERE id=?"); $q->execute([$auditorId]);
        $auditorName = (string)($q->fetchColumn() ?: $uname);
    }

    /* 第二位稽核員：每張查檢表至少兩位稽核員（2026-11-23 老師建議，稽核日期 2026 年起）。
       前端擋一次、這裡同規則再擋一次（鐵律8）。 */
    $aud2 = null;
    $a2key = trim((string)($_POST['auditor2_key'] ?? ''));
    if ($a2key !== '') {
        $aud2 = ia_resolve_post($db, $a2key, 'auditor', $cd);
        if (!$aud2) jerr('第二位稽核員沒有該職務的稽核員資格');
        if ((int)$aud2['user_id'] === (int)$auditorId) jerr('兩位稽核員不可以是同一個人');
    }
    if ($cd >= '2026-01-01' && !$aud2) jerr('每張查檢表至少要有兩位稽核員，請選擇第二位稽核員');

    $db->beginTransaction();
    try {
        $db->prepare("INSERT INTO ia_check (case_id, year, kind, half, title, auditor_id, auditor_name,
                          auditor_dept_id, auditor_position_id, src_doc_id, order_no,
                          check_date, status, created_by, created_by_name, created_at, updated_at)
                      VALUES (?,?,?,?,?,?,?,?,?,?,?,?, 'draft', ?,?, NOW(), NOW())")
           ->execute([$caseId, $year, $kind, $kind === 'kpi' ? $half : null,
                      mb_substr(trim((string)($_POST['title'] ?? '')), 0, 150) ?: null,
                      $auditorId, $auditorName, $auditorDept, $auditorPos,
                      $srcDocId ?: null, $orderNo, $cd, $uid, $uname]);
        $kid = (int)$db->lastInsertId();
        if ($aud2) {
            $db->prepare("UPDATE ia_check SET auditor2_id=?, auditor2_name=?, auditor2_dept_id=?, auditor2_position_id=? WHERE check_id=?")
               ->execute([$aud2['user_id'], $aud2['user_name'], $aud2['dept_id'], $aud2['position_id'], $kid]);
        }
        // result／evidence：績效查檢表建立當下就由 KPI 資料自動判定好（2026-09-15），
        // 其他兩種維持空白由稽核員填。
        $ins = $db->prepare("INSERT INTO ia_check_item (check_id, sort_order, is_header, col_a, col_b, col_c, col_d,
                                 ref_kind, ref_id, result, evidence) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
        foreach ($items as $it) {
            $ins->execute([$kid, $it['sort_order'], $it['is_header'], $it['col_a'], $it['col_b'],
                           $it['col_c'], $it['col_d'], $it['ref_kind'], $it['ref_id'],
                           ($it['result'] ?? '') ?: null, ($it['evidence'] ?? '') ?: null]);
        }
        // AS稽核查檢表可以直接沿用「系統稽核紀錄表」的結果自動判定（使用者 2026-09-15 交辦）
        /* 自動判定來源可多選（2026-09-21 使用者要求）：舊呼叫端送單一 src_check_id 仍相容。
           每一張都要驗「真的是系統稽核紀錄表」**而且是同一個年度**——跨年度的判定混進來，
           這張 AS 查檢表就會拿別次稽核的結果當證據。 */
        $srcIds = json_decode((string)($_POST['src_check_ids'] ?? '[]'), true);
        $srcIds = is_array($srcIds) ? array_values(array_filter(array_map('intval', $srcIds))) : [];
        if (!$srcIds && ($one = iaInt($_POST['src_check_id'] ?? ''))) $srcIds = [$one];
        $applied = null;
        if ($kind === 'as' && $srcIds) {
            $in = implode(',', array_fill(0, count($srcIds), '?'));
            $q = $db->prepare("SELECT check_id, kind, year FROM ia_check
                                WHERE check_id IN ($in) AND COALESCE(is_deleted,0)=0");
            $q->execute($srcIds);
            $got = $q->fetchAll(PDO::FETCH_ASSOC);
            if (count($got) !== count($srcIds)) jerr('有來源查檢表不存在或已刪除');
            foreach ($got as $g) {
                if ((string)$g['kind'] !== 'system') jerr('來源必須是系統稽核紀錄表');
                if ((int)$g['year'] !== $year) jerr('來源查檢表必須與本表同一個年度（' . $year . ' 年度）');
            }
            $applied = ia_as_apply_system_result($db, $kid, $srcIds);
        }
        $db->commit();
        jout(['check_id' => $kid, 'items' => count($items), 'applied' => $applied]);
    } catch (Throwable $e) { $db->rollBack(); jerr('建立失敗：' . $e->getMessage(), 500); }
}

case 'check_item_del': {
    /* 刪除查檢表的某一列（2026-09-21 使用者要求：建好之後才發現多了一列，原本完全刪不掉）。
       三道限制：①只有稽核員／管理員 ②**已結案的不給刪**（那是已經完成的稽核紀錄）
       ③**已經開過不符合通知單／矯正單的那一列不給刪**——刪了那張 IA 單就變成孤兒，
       仍然留在清單與稽核報告表裡卻找不到來源。 */
    iaReqAudit($perms);
    $kid = (int)($_POST['check_id'] ?? 0);
    $iid = (int)($_POST['item_id'] ?? 0);
    $st = $db->prepare("SELECT * FROM ia_check WHERE check_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$kid]); $k = $st->fetch(PDO::FETCH_ASSOC);
    if (!$k) jerr('找不到這張查檢表', 404);
    if ((string)$k['status'] === 'done') jerr('這張查檢表已結案，要先取消結案才能增刪項目');
    if ((string)$k['kind'] === 'as') jerr(IA_AS_READONLY_MSG);
    $st = $db->prepare("SELECT * FROM ia_check_item WHERE item_id=? AND check_id=?");
    $st->execute([$iid, $kid]); $it = $st->fetch(PDO::FETCH_ASSOC);
    if (!$it) jerr('找不到這個項目', 404);
    if ((int)($it['nc_id'] ?? 0)) jerr('這一列已經開過不符合通知單，請先到「不符合通知單」分頁刪除那張單');
    if ((int)($it['car_id'] ?? 0)) jerr('這一列已經開過異常矯正處理單，不可刪除');
    $db->beginTransaction();
    try {
        $db->prepare("DELETE FROM ia_check_item WHERE item_id=? AND check_id=?")->execute([$iid, $kid]);
        ia_check_items_resort($db, $kid);
        $db->prepare("UPDATE ia_check SET updated_at=NOW() WHERE check_id=?")->execute([$kid]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); jerr('刪除失敗：' . $e->getMessage(), 500); }
    jout(['deleted' => true]);
}

case 'check_item_add': {
    /* 在已建立的查檢表補上漏掉的項目（2026-09-21 使用者要求）。
       題庫與建立當下用的是**同一支** ia_check_build_items()，不另外刻一份挑題邏輯；
       這張表已經有的（同 ref_kind+ref_id）自動略過，不會出現兩列一樣的。 */
    iaReqAudit($perms);
    $kid = (int)($_POST['check_id'] ?? 0);
    $st = $db->prepare("SELECT * FROM ia_check WHERE check_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$kid]); $k = $st->fetch(PDO::FETCH_ASSOC);
    if (!$k) jerr('找不到這張查檢表', 404);
    if ((string)$k['status'] === 'done') jerr('這張查檢表已結案，要先取消結案才能增刪項目');
    if ((string)$k['kind'] === 'as') jerr(IA_AS_READONLY_MSG);
    $pick = json_decode((string)($_POST['pick'] ?? '[]'), true);
    $pick = is_array($pick) ? array_values(array_filter(array_map('intval', $pick))) : [];
    if (!$pick) jerr('請至少勾選一個要加入的項目');

    $kind = (string)$k['kind'];
    $bankYear = ($kind === 'kpi') ? ia_kpi_audit_year((string)$k['check_date']) : (int)$k['year'];
    // 產品型態稽核表的題庫是「這張表自己綁的那一張管制表」，不是全站所有管制表
    $items = ia_check_build_items($db, $kind, $bankYear, $pick, (int)($k['src_doc_id'] ?? 0));

    // 這張表已經有的就不要再加一次
    $have = [];
    $q = $db->prepare("SELECT ref_kind, ref_id FROM ia_check_item WHERE check_id=?");
    $q->execute([$kid]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $have[$r['ref_kind'] . ':' . (int)$r['ref_id']] = 1;

    $added = 0; $skipped = 0;
    $db->beginTransaction();
    try {
        $ins = $db->prepare("INSERT INTO ia_check_item (check_id, sort_order, is_header, col_a, col_b, col_c, col_d,
                                 ref_kind, ref_id, result, evidence) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
        $base = (int)$db->query("SELECT COALESCE(MAX(sort_order),0) FROM ia_check_item
                                  WHERE check_id=" . (int)$kid)->fetchColumn();
        foreach ($items as $it) {
            if (!empty($it['is_header'])) continue;                   // 章節標題列不另外補
            $key = $it['ref_kind'] . ':' . (int)$it['ref_id'];
            if (isset($have[$key])) { $skipped++; continue; }
            $have[$key] = 1; $added++;
            $ins->execute([$kid, ++$base, 0, $it['col_a'], $it['col_b'], $it['col_c'], $it['col_d'],
                           $it['ref_kind'], $it['ref_id'],
                           ($it['result'] ?? '') ?: null, ($it['evidence'] ?? '') ?: null]);
        }
        ia_check_items_resort($db, $kid);
        $db->prepare("UPDATE ia_check SET updated_at=NOW() WHERE check_id=?")->execute([$kid]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); jerr('加入失敗：' . $e->getMessage(), 500); }
    jout(['added' => $added, 'skipped' => $skipped]);
}

case 'check_as_reapply': {
    /* AS稽核查檢表「重新自動判定」（2026-09-22）。
       內容改成全自動唯讀之後，這是唯一能更新判定的路：**先把整張表的判定與所見證據清空，
       再依這次勾選的來源重算**——不清空的話上一次的結果會留在這次沒查到的那幾條上，
       畫面上看起來像有判定、其實是別次稽核的結果（而且人工又改不掉）。
       來源與 check_create 用同一支 ia_as_apply_system_result()，判定規則不會有第二套。 */
    iaReqAudit($perms);
    $kid = (int)($_POST['check_id'] ?? 0);
    $st = $db->prepare("SELECT * FROM ia_check WHERE check_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$kid]); $k = $st->fetch(PDO::FETCH_ASSOC);
    if (!$k) jerr('找不到這張查檢表', 404);
    if ((string)$k['kind'] !== 'as') jerr('只有 AS稽核查檢表才需要自動判定');
    if ((string)$k['status'] === 'done' && empty($perms['canAdmin']))
        jerr('這張查檢表已結案，需內稽管理員才能重新判定');

    $srcIds = json_decode((string)($_POST['src_check_ids'] ?? '[]'), true);
    $srcIds = is_array($srcIds) ? array_values(array_unique(array_filter(array_map('intval', $srcIds)))) : [];
    if (!$srcIds) jerr('請至少勾選一張系統稽核紀錄表當判定來源');
    $in = implode(',', array_fill(0, count($srcIds), '?'));
    $q = $db->prepare("SELECT check_id, kind, year FROM ia_check
                        WHERE check_id IN ($in) AND COALESCE(is_deleted,0)=0");
    $q->execute($srcIds);
    $got = $q->fetchAll(PDO::FETCH_ASSOC);
    if (count($got) !== count($srcIds)) jerr('有來源查檢表不存在或已刪除');
    foreach ($got as $g) {
        if ((string)$g['kind'] !== 'system') jerr('來源必須是系統稽核紀錄表');
        if ((int)$g['year'] !== (int)$k['year'])
            jerr('來源查檢表必須與本表同一個年度（' . (int)$k['year'] . ' 年度）');
    }

    /* 已經開過不符合通知單的那幾列一律原樣保留（那張 IA 單是真的存在的稽核紀錄，
       把判定清成空白或改成合格，會讓那張單掛在一條「沒有不合格」的要求上）。
       **清空時排除它們還不夠**——ia_as_apply_system_result() 是共用實作，
       只要新來源剛好也對到這一條就會把它覆寫掉，所以先存一份、重算完再寫回去。
       （開 IA 單的路已經封掉，這只會發生在改版前留下的舊資料上。） */
    $q = $db->prepare("SELECT item_id, result, evidence FROM ia_check_item
                        WHERE check_id=? AND is_header=0 AND COALESCE(nc_id,0)>0");
    $q->execute([$kid]);
    $keep = $q->fetchAll(PDO::FETCH_ASSOC);

    $db->beginTransaction();
    try {
        $db->prepare("UPDATE ia_check_item SET result=NULL, evidence=NULL
                       WHERE check_id=? AND is_header=0 AND ref_kind='as_clause'
                         AND COALESCE(nc_id,0)=0")->execute([$kid]);
        $applied = ia_as_apply_system_result($db, $kid, $srcIds);
        if ($keep) {
            $rb = $db->prepare("UPDATE ia_check_item SET result=?, evidence=? WHERE item_id=? AND check_id=?");
            foreach ($keep as $r) $rb->execute([$r['result'], $r['evidence'], (int)$r['item_id'], $kid]);
        }
        $db->prepare("UPDATE ia_check SET updated_at=NOW() WHERE check_id=?")->execute([$kid]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        jerr('重新判定失敗：' . $e->getMessage(), 500);
    }
    jout(['applied' => $applied]);
}

case 'check_get': {
    iaReqView($perms);
    $kid = (int)($_GET['check_id'] ?? 0);
    $st = $db->prepare("SELECT k.*, c.case_no FROM ia_check k LEFT JOIN ia_case c ON c.case_id=k.case_id
                         WHERE k.check_id=? AND COALESCE(k.is_deleted,0)=0");
    $st->execute([$kid]);
    $k = $st->fetch(PDO::FETCH_ASSOC);
    if (!$k) jerr('找不到這張查檢表', 404);
    $st = $db->prepare("SELECT i.*, n.nc_no FROM ia_check_item i LEFT JOIN ia_nc n ON n.nc_id=i.nc_id
                         WHERE i.check_id=? ORDER BY i.sort_order, i.item_id");
    $st->execute([$kid]);
    $k['items'] = $st->fetchAll(PDO::FETCH_ASSOC);
    // AS 查檢表：每一列補上該條文目前的作業項目（即時查，不隨查檢表存一份快照＝鐵律4，
    // 文件的作業項目改了，舊表打開也會跟著是最新的說法）
    if ($k['kind'] === 'as') {
        $cids = [];
        foreach ($k['items'] as $it) if (($it['ref_kind'] ?? '') === 'as_clause') $cids[] = (int)$it['ref_id'];
        $map = $cids ? ia_clause_task_map($db, $cids) : [];
        // 每份文件各自開過的不符合通知單：{文件編號:{nc_id,nc_no}}
        $ncq = $db->prepare("SELECT src_item_id, src_code, nc_id, nc_no FROM ia_nc
                              WHERE src_kind='as' AND src_item_id IN (SELECT item_id FROM ia_check_item WHERE check_id=?)
                                AND COALESCE(is_deleted,0)=0");
        $ncq->execute([$kid]);
        $docNc = [];
        foreach ($ncq->fetchAll(PDO::FETCH_ASSOC) as $r)
            $docNc[(int)$r['src_item_id']][(string)$r['src_code']] = ['nc_id' => (int)$r['nc_id'], 'nc_no' => (string)$r['nc_no']];
        foreach ($k['items'] as &$it) {
            $it['tasks'] = (($it['ref_kind'] ?? '') === 'as_clause') ? ($map[(int)$it['ref_id']] ?? []) : [];
            $it['doc_ncs'] = $docNc[(int)$it['item_id']] ?? new stdClass();
        }
        unset($it);
    }
    /* 產品型態稽核表：表頭的客戶／產品編號一律由來源管制表即時查（不存快照＝鐵律4），
       所以這裡要把它帶回去給畫面與列印版用。管制表被刪掉時回 null，畫面會提示。 */
    if ($k['kind'] === 'type') $k['src_doc'] = ia_type_ctrl_head($db, (int)($k['src_doc_id'] ?? 0)) ?: null;
    // 系統稽核紀錄表：每一列補上「這份表單對應到哪幾條品質管理系統要求」（即時查條文題庫＝鐵律4）。
    // 開不符合通知單時的「違反條文」就是從這裡帶的（2026-09-15 使用者交辦）。
    if ($k['kind'] === 'system') {
        $cmap  = ia_clause_map_by_doc_no($db);
        $codes = ia_as_dept_code_names($db);
        foreach ($k['items'] as &$it) {
            $cl = $cmap[trim((string)$it['col_a'])] ?? [];
            $it['clauses'] = $cl;
            $it['clause_ref'] = ia_clause_ref_text($cl);
            $code = ia_doc_dept_code((string)$it['col_a']);
            $it['dept_name'] = $codes[$code] ?? '';   // 開不符合通知單時的受稽核單位預設值
        }
        unset($it);

        /* 受稽人（2026-09-18 使用者要求）：預設＝**這份文件所屬部門的陪檢員**，
           而且要能改成別的部門的陪檢員，清單上一律顯示「部門　職稱　姓名（兼任）」。
           候選一律取自這張通知單的受稽單位列（陪檢員本來就是那邊指定的），
           另外把每個受稽單位的「預定完成改善」帶出來，開 IA 單時直接當要求完成期限。 */
        $escorts = []; $dueByDept = []; $deptIdByName = [];
        if ((int)($k['case_id'] ?? 0)) {
            $q = $db->prepare("SELECT * FROM ia_case_dept WHERE case_id=? ORDER BY sort_order");
            $q->execute([(int)$k['case_id']]);
            $cdRows = $q->fetchAll(PDO::FETCH_ASSOC);
            $pmap = ia_cd_people_map($db, array_map(function ($r) { return (int)$r['cd_id']; }, $cdRows), $cdRows);
            foreach ($cdRows as $r) {
                $dn = (string)($r['dept_name'] ?? '');
                if ($dn !== '') {
                    $deptIdByName[$dn] = (int)($r['dept_id'] ?? 0);
                    if (!empty($r['improve_due'])) $dueByDept[$dn] = (string)$r['improve_due'];
                }
                foreach (($pmap[(int)$r['cd_id']]['escort'] ?? []) as $p) {
                    $escorts[] = [
                        'user_id'       => (int)$p['user_id'],
                        'user_name'     => (string)$p['user_name'],
                        'dept_id'       => (int)($p['dept_id'] ?? 0),
                        'dept_name'     => (string)($p['dept_name'] ?? ''),
                        'position_id'   => (int)($p['position_id'] ?? 0),
                        'position_name' => (string)($p['position_name'] ?? ''),
                        'is_main'       => (int)($p['is_main'] ?? 1),
                        'unit_name'     => $dn,          // 他是哪一個受稽單位的陪檢員
                    ];
                }
            }
        }
        /* 受稽人候選（2026-09-18 使用者要求，第二版）：**名單來自該年度的「稽核小組」**，
           不再各自去掃資格清單——小組是一筆職務一列，所以「同一個人在不同部門」會各自出現，
           部門職稱也已依小組基準日回推好（ai-rules/22），兼任會標出來。
           **只分兩組**（使用者指定）：稽核人員（含稽核組長）／陪檢員——不另外拆出「稽核組長」
           與「本單陪檢員」，同一個人才不會在選單裡出現好幾個地方；這張通知單上的陪檢員仍靠
           unit_name 認得出來（預設值只從他們裡面挑）。
           該年度還沒建小組時才退回用「具稽核員資格者」，否則下拉會只剩本單那幾位。 */
        $asofPosts = [];      // 職務鍵 → 稽核日期當天的職務（拿 is_main 與當時的部門職稱）
        try {
            foreach (eg_people_posts_asof($db, [], (string)$k['check_date']) as $p)
                $asofPosts[ia_post_key((int)$p['id'], $p['dept_id'], $p['position_id'])] = $p;
        } catch (Throwable $e2) {}

        $seen = []; $cands = [];
        foreach ($escorts as $e) {
            $key = ia_post_key($e['user_id'], $e['dept_id'], $e['position_id']);
            if (isset($seen[$key])) continue;
            $seen[$key] = 1;
            $hit = $asofPosts[$key] ?? null;
            if ($hit) {   // 部門職稱與兼任與否一律以稽核日期當天為準
                $e['dept_name']     = (string)$hit['dept_name'];
                $e['position_name'] = (string)$hit['position_name'];
                $e['is_main']       = (int)($hit['is_main'] ?? 1);
            }
            $e['group'] = '陪檢員';
            $cands[] = $e;
        }

        $tYear = (int)substr((string)($k['check_date'] ?: ''), 0, 4) ?: (int)date('Y');
        $team  = [];
        try { $team = ia_team_get($db, $tYear); } catch (Throwable $e2) {}
        foreach ($team as $m) {
            $key = (string)$m['post_key3'];
            if (isset($seen[$key])) continue;
            $seen[$key] = 1;
            $cands[] = ['user_id' => (int)$m['user_id'], 'user_name' => (string)$m['user_name'],
                        'dept_id' => (int)$m['dept_id'], 'dept_name' => (string)$m['dept_name'],
                        'position_id' => (int)$m['position_id'], 'position_name' => (string)$m['position_name'],
                        'is_main' => (int)($m['is_main'] ?? 1), 'unit_name' => '',
                        // 稽核組長併進「稽核人員」（使用者指定，不另立一組）
                        'group' => ((string)$m['role'] === 'escort') ? '陪檢員' : '稽核人員'];
        }
        if (!$team) {   // 沒建小組的年度：退回資格清單，至少選得到人
            try {
                foreach (ia_qualified_posts($db, 'auditor', (string)$k['check_date']) as $p) {
                    $key = ia_post_key((int)$p['id'], $p['dept_id'], $p['position_id']);
                    if (isset($seen[$key])) continue;
                    $seen[$key] = 1;
                    $cands[] = ['user_id' => (int)$p['id'], 'user_name' => (string)$p['user_cname'],
                                'dept_id' => (int)$p['dept_id'], 'dept_name' => (string)$p['dept_name'],
                                'position_id' => (int)$p['position_id'], 'position_name' => (string)$p['position_name'],
                                'is_main' => (int)($p['is_main'] ?? 1), 'unit_name' => '', 'group' => '稽核人員'];
                }
            } catch (Throwable $e2) {}
        }
        $k['escorts']      = $cands;      // 前端沿用同一個欄位名（含三組候選）
        $k['due_by_dept']  = $dueByDept;
        $k['dept_id_by_name'] = $deptIdByName;
    }
    // 績效查檢表：已經轉成異常矯正處理單的列要顯示單號（備註欄就是印這個）
    if ($k['kind'] === 'kpi') {
        $ids = [];
        foreach ($k['items'] as $it) if (!empty($it['car_id'])) $ids[] = (int)$it['car_id'];
        $map = [];
        if ($ids) {
            try {
                foreach ($db->query("SELECT id, car_no, status FROM car_order WHERE id IN (" . implode(',', $ids) . ")")
                            ->fetchAll(PDO::FETCH_ASSOC) as $c) $map[(int)$c['id']] = $c;
            } catch (Throwable $e) {}
        }
        foreach ($k['items'] as &$it) {
            $c = $map[(int)($it['car_id'] ?? 0)] ?? null;
            $it['car_no'] = $c['car_no'] ?? null;
        }
        unset($it);
        $k['audit_year'] = ia_kpi_audit_year((string)$k['check_date']);
    }
    // 標題自動化（2026-09-18 使用者要求：系統稽核紀錄表不另外取標題，用對應通知單的日期與次別）
    if ((int)($k['case_id'] ?? 0)) {
        try {
            $q = $db->prepare("SELECT seq_no, notify_date, audit_from FROM ia_case WHERE case_id=?");
            $q->execute([(int)$k['case_id']]);
            $cc = $q->fetch(PDO::FETCH_ASSOC) ?: [];
            $k['case_seq_no']     = (int)($cc['seq_no'] ?? 0);
            $k['case_notify_date']= (string)($cc['notify_date'] ?? '');
            $k['case_audit_from'] = (string)($cc['audit_from'] ?? '');
        } catch (Throwable $e) {}
    }
    $k['kind_label'] = IA_CHECK_KINDS[$k['kind']]['label'] ?? $k['kind'];
    $k['can_edit'] = ($perms['canAudit'] && $k['status'] !== 'done') || $perms['canAdmin'];
    jout(['row' => $k]);
}

case 'check_save_items': {
    iaReqAudit($perms);
    $kid = (int)($_POST['check_id'] ?? 0);
    $st = $db->prepare("SELECT * FROM ia_check WHERE check_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$kid]);
    $k = $st->fetch(PDO::FETCH_ASSOC);
    if (!$k) jerr('找不到這張查檢表', 404);
    if ($k['status'] === 'done' && !$perms['canAdmin']) jerr('這張查檢表已結案，需內稽管理員才能修改');

    $items = json_decode((string)($_POST['items'] ?? '[]'), true);
    if (!is_array($items)) jerr('格式錯誤');
    /* AS稽核查檢表的內容一律唯讀（2026-09-22 使用者要求，見 IA_AS_READONLY_MSG）：
       前端已經把欄位反灰、也不送 items，這裡**直接把送進來的 items 丟掉**再做一次防線——
       只擋前端＝直打 API 就能改掉系統自動判定的結果，而且完全看不出來。
       表頭（標題／稽核日期／稽核人）不在唯讀範圍內，那是這張表自己的資料、簽章與列印都要用。 */

    /* 稽核人事後可改（2026-09-17 使用者要求；製表人 2026-09-14 就開放了，稽核人一直只有建檔當下決定，
       補歷史紙本或換人接手時只能眼睜睜看著印錯人）。
       ①**沒送這個欄位＝舊呼叫端，一個字都不要動**；送了空字串才是「真的要清掉」（與製表人同語意）。
       ②資格一律用**這張表的稽核日期**回推（ia_resolve_post 的第四個參數＝ai-rules/22），
         用今天判定的話，補舊表時當時有資格、現在已離職或調職的人一律存不進去。
       ③跟原本一模一樣＝沒有更動，不重新驗資格（否則舊表連改個標題都存不回去）。
       ④前端擋一次、這裡用同一支 ia_resolve_post() 再擋一次（鐵律8）。
       **解析一定要在 beginTransaction 之前**：ia_resolve_post() 會一路走到「AS 文件負責人自動具備稽核員
       資格」那段，裡面有 CREATE TABLE IF NOT EXISTS＝DDL，在交易中執行會造成隱式 commit，
       接著那句 $db->commit() 就會拋「There is no active transaction」——
       症狀是**資料其實寫進去了、畫面卻收到 HTTP 500 空回應**（2026-09-17 實測踩到）。 */
    $ad = iaDate($_POST['check_date'] ?? '');
    $auditorSet = null;                       // null＝不動；['clear'=>1]＝清掉；否則＝要換成這一位
    if (array_key_exists('auditor_key', $_POST)) {
        $akey = trim((string)$_POST['auditor_key']);
        $asOf = $ad ?: (string)$k['check_date'];
        if ($akey === '') {
            $auditorSet = ['clear' => 1];
        } elseif ($akey !== ia_post_key((int)$k['auditor_id'], (int)$k['auditor_dept_id'], (int)$k['auditor_position_id'])) {
            $ap = ia_resolve_post($db, $akey, 'auditor', $asOf);
            if (!$ap) jerr('稽核人在稽核日期（' . $asOf . '）當時沒有該職務的稽核員資格');
            $auditorSet = $ap;
        }
    }

    // 第二位稽核員：沒送這個欄位＝不動；送空字串＝清除（與第一位同語意）
    $aud2Set = null;
    if (array_key_exists('auditor2_key', $_POST)) {
        $a2 = trim((string)$_POST['auditor2_key']);
        if ($a2 === '') $aud2Set = ['clear' => 1];
        elseif ($a2 !== ia_post_key((int)$k['auditor2_id'], (int)$k['auditor2_dept_id'], (int)$k['auditor2_position_id'])) {
            $asOf2 = $ad ?: (string)$k['check_date'];
            $ap2 = ia_resolve_post($db, $a2, 'auditor', $asOf2);
            if (!$ap2) jerr('第二位稽核員在稽核日期（' . $asOf2 . '）當時沒有該職務的稽核員資格');
            $aud2Set = $ap2;
        }
    }

    $db->beginTransaction();
    try {
        /* col_c／col_d 用 COALESCE：**沒送這個欄位就沿用原值**（傳 null＝保留），
           送了空字串才是真的清空——否則「只改判定」的呼叫端會把受稽人姓名安靜洗掉。 */
        $upd = $db->prepare("UPDATE ia_check_item SET result=?, evidence=?, remark=?,
                                 col_c=COALESCE(?, col_c), col_d=COALESCE(?, col_d)
                              WHERE item_id=? AND check_id=?");
        /* 受稽人存「是誰」而不只是姓名（2026-09-18 使用者要求）：開 IA 單時直接帶人，
           不必再用姓名去猜（同名同姓、離職重號都會猜錯）。 */
        $updWho = $db->prepare("UPDATE ia_check_item SET auditee_id=?, auditee_dept_id=?, auditee_position_id=?
                                 WHERE item_id=? AND check_id=?");
        /* 受稽人不可以就是稽核人（2026-09-21 使用者要求）：自己稽核自己等於沒有稽核。
           比對的是**人**不是職務——同一個人用不同職務出現也一樣不行。
           稽核人可能在這一次存檔同時被換掉，所以要用「存檔後的那一位」來比。 */
        $auditorUid = ($auditorSet === null)
                    ? (int)($k['auditor_id'] ?? 0)
                    : (empty($auditorSet['clear']) ? (int)$auditorSet['user_id'] : 0);
        foreach ($items as $it) {
            $iid = (int)($it['item_id'] ?? 0);
            if (!$iid) continue;
            if (array_key_exists('auditee_key', $it)) {
                $ak = trim((string)$it['auditee_key']);
                if ($ak === '') $updWho->execute([null, null, null, $iid, $kid]);
                else {
                    list($u, $d2, $p2) = ia_post_parse($ak);
                    if ($auditorUid && (int)$u === $auditorUid)
                        jerr('受稽人不可以是稽核人本人（' . ($k['auditor_name'] ?: '稽核人')
                             . '）——自己稽核自己等於沒有稽核，請改指派別人');
                    $updWho->execute([$u ?: null, $d2 ?: null, $p2 ?: null, $iid, $kid]);
                }
            }
            // AS稽核查檢表：一條對應多份文件，各份文件各自的合格／不合格（沒送這個欄位＝不動）
            if (array_key_exists('doc_marks', $it)) {
                $dm = is_array($it['doc_marks']) ? $it['doc_marks'] : (json_decode((string)$it['doc_marks'], true) ?: []);
                $clean = [];
                foreach ($dm as $no => $v) {
                    if (!preg_match('/^[\w\-\.]{1,40}$/', (string)$no)) continue;
                    if (is_array($v)) {      // 新格式：{r:判定, e:所見證據, m:備註}
                        $r = in_array($v['r'] ?? '', ['ok', 'ng'], true) ? $v['r'] : '';
                        $e = mb_substr(trim((string)($v['e'] ?? '')), 0, 300);
                        $m = mb_substr(trim((string)($v['m'] ?? '')), 0, 300);
                        if ($r !== '' || $e !== '' || $m !== '') $clean[(string)$no] = ['r' => $r, 'e' => $e, 'm' => $m];
                    } elseif (in_array($v, ['ok', 'ng'], true)) $clean[(string)$no] = $v;
                }
                $db->prepare("UPDATE ia_check_item SET doc_marks=? WHERE item_id=? AND check_id=?")
                   ->execute([$clean ? json_encode($clean, JSON_UNESCAPED_UNICODE) : null, $iid, $kid]);
            }
            $res = (string)($it['result'] ?? '');
            if (!in_array($res, ['', 'ok', 'ng'], true)) $res = '';
            /* col_c／col_d 沒送就沿用原值（舊呼叫端與只改判定的情況都不該把姓名洗掉）。
               COALESCE 在 SQL 端做，避免「沒送＝清空」這種安靜的資料流失。 */
            $upd->execute([$res ?: null,
                           trim((string)($it['evidence'] ?? '')) ?: null,
                           mb_substr(trim((string)($it['remark'] ?? '')), 0, 255) ?: null,
                           array_key_exists('col_c', $it) ? mb_substr(trim((string)$it['col_c']), 0, 255) : null,
                           array_key_exists('col_d', $it) ? mb_substr(trim((string)$it['col_d']), 0, 255) : null,
                           $iid, $kid]);
        }
        /* 反過來也要擋：把稽核人換成某個已經是受稽人的人。
           不擋的話，換完稽核人這張表就出現「自己稽核自己」而且完全看不出來。 */
        if ($auditorSet !== null && empty($auditorSet['clear'])) {
            $q = $db->prepare("SELECT COUNT(*) FROM ia_check_item
                                WHERE check_id=? AND auditee_id=? AND COALESCE(is_header,0)=0");
            $q->execute([$kid, (int)$auditorSet['user_id']]);
            if ((int)$q->fetchColumn() > 0)
                jerr('這張表裡已經有「' . $auditorSet['user_name'] . '」被指派為受稽人，'
                     . '不能再把他設成稽核人（自己稽核自己）');
        }
        $db->prepare("UPDATE ia_check SET title=?, check_date=COALESCE(?, check_date), updated_at=NOW() WHERE check_id=?")
           ->execute([mb_substr(trim((string)($_POST['title'] ?? '')), 0, 150) ?: null, $ad, $kid]);
        /* 訂單號碼（產品型態稽核表紙本表頭的欄位）。**沒送這個欄位＝不要動它**，
           送了空字串才是真的清空——與製表人／稽核人同一種語意，否則別的呼叫端存一次就把它洗掉。 */
        if ((string)$k['kind'] === 'type' && array_key_exists('order_no', $_POST)) {
            $db->prepare("UPDATE ia_check SET order_no=? WHERE check_id=?")
               ->execute([mb_substr(trim((string)$_POST['order_no']), 0, 60) ?: null, $kid]);
        }
        if ($auditorSet !== null) {
            if (!empty($auditorSet['clear'])) {
                $db->prepare("UPDATE ia_check SET auditor_id=NULL, auditor_name=NULL,
                                  auditor_dept_id=NULL, auditor_position_id=NULL WHERE check_id=?")->execute([$kid]);
            } else {
                $db->prepare("UPDATE ia_check SET auditor_id=?, auditor_name=?, auditor_dept_id=?, auditor_position_id=?
                               WHERE check_id=?")
                   ->execute([$auditorSet['user_id'], $auditorSet['user_name'],
                              $auditorSet['dept_id'], $auditorSet['position_id'], $kid]);
            }
        }
        if ($aud2Set !== null) {
            if (!empty($aud2Set['clear'])) {
                $db->prepare("UPDATE ia_check SET auditor2_id=NULL, auditor2_name=NULL, auditor2_dept_id=NULL, auditor2_position_id=NULL WHERE check_id=?")->execute([$kid]);
            } else {
                $first = ($auditorSet === null) ? (int)$k['auditor_id'] : (empty($auditorSet['clear']) ? (int)$auditorSet['user_id'] : 0);
                if ($first && $first === (int)$aud2Set['user_id']) throw new RuntimeException('兩位稽核員不可以是同一個人');
                $db->prepare("UPDATE ia_check SET auditor2_id=?, auditor2_name=?, auditor2_dept_id=?, auditor2_position_id=? WHERE check_id=?")
                   ->execute([$aud2Set['user_id'], $aud2Set['user_name'], $aud2Set['dept_id'], $aud2Set['position_id'], $kid]);
            }
        }
        // 存完自動依「受稽人部門 → 表單編號」重排（2026-09-18 使用者要求）
        $resorted = ia_check_items_resort($db, $kid);
        $db->commit();
        jout(['saved' => true, 'resorted' => $resorted]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        jerr('儲存失敗：' . $e->getMessage(), 500);
    }
}

case 'check_done': {
    iaReqAudit($perms);
    $kid = (int)($_POST['check_id'] ?? 0);
    $to  = (string)($_POST['status'] ?? 'done');
    if (!in_array($to, ['draft', 'done'], true)) jerr('狀態不正確');
    $st = $db->prepare("SELECT * FROM ia_check WHERE check_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$kid]);
    $k = $st->fetch(PDO::FETCH_ASSOC);
    if (!$k) jerr('找不到這張查檢表', 404);
    // 每張查檢表至少兩位稽核員（2026-11-23 老師建議，稽核日期 2026 年起）
    if ($to === 'done' && (string)($k['check_date'] ?? '') >= '2026-01-01'
        && (!(int)$k['auditor_id'] || !(int)($k['auditor2_id'] ?? 0)))
        jerr('每張查檢表至少要有兩位稽核員，請先在表頭指定第二位稽核員');
    /* 「每一項都要判定過才能結案」刻意**不套用在 AS稽核查檢表**（2026-09-22 使用者要求）：
       那張表的判定是系統從系統稽核紀錄表帶過來的，一條要求底下列到的表單這次沒有查到時
       本來就該留白（不可以亂猜成合格），而人工又不能填——套這條規則等於永遠結不了案。 */
    if ($to === 'done') {
        $q = $db->prepare("SELECT COUNT(*) FROM ia_check_item WHERE check_id=? AND is_header=0
                            AND (result IS NULL OR result='')");
        $q->execute([$kid]);
        $todo = (int)$q->fetchColumn();
        if ($todo > 0) jerr('還有 ' . $todo . ' 個項目沒有判定合格／不合格，不能結案');
    }
    if ($to === 'draft' && !$perms['canAdmin']) jerr('取消結案需內稽管理員權限', 403);
    // 結案前再排一次順序（存檔之後若有人改過受稽人，順序要跟著對）
    $resorted = ($to === 'done') ? ia_check_items_resort($db, $kid) : 0;
    $db->prepare("UPDATE ia_check SET status=?, updated_at=NOW() WHERE check_id=?")->execute([$to, $kid]);
    jout(['saved' => true, 'resorted' => $resorted]);
}

case 'car_from_item': {
    // 績效執行稽核查檢表「沒達成」→ 自動開立異常矯正處理單（views/QA/correction_order.php）
    // 並把單號寫回該列備註（紙本那一欄本來就叫「備註(異常矯正處理單編號)」）。
    iaReqAudit($perms);
    $iid = (int)($_POST['item_id'] ?? 0);
    // auditor_* 一定要一起撈：矯正單的開立人＝這張查檢表的稽核人，不是按下按鈕的人
    $st = $db->prepare("SELECT i.*, k.kind, k.check_date, k.year, k.status AS check_status,
                               k.auditor_id, k.auditor_name
                          FROM ia_check_item i JOIN ia_check k ON k.check_id=i.check_id
                         WHERE i.item_id=? AND COALESCE(k.is_deleted,0)=0");
    $st->execute([$iid]);
    $it = $st->fetch(PDO::FETCH_ASSOC);
    if (!$it) jerr('找不到這個項目', 404);
    if ($it['kind'] !== 'kpi') jerr('只有績效執行稽核查檢表才開異常矯正處理單');
    if ((string)$it['result'] !== 'ng') jerr('這個項目不是「沒達成」，不需要開矯正單');
    if (!empty($it['car_id'])) {
        $q = $db->prepare("SELECT car_no FROM car_order WHERE id=?"); $q->execute([(int)$it['car_id']]);
        jerr('這個項目已經開過矯正單 ' . (string)($q->fetchColumn() ?: ''));
    }
    $ck = ['check_date'   => $it['check_date'],
           'auditor_id'   => $it['auditor_id'],
           'auditor_name' => $it['auditor_name']];
    try {
        $res = ia_car_create_from_kpi($db, $ck, $it, $uid, $uname);
    } catch (Throwable $e) { jerr('開立矯正單失敗：' . $e->getMessage(), 500); }
    jout($res);
}

case 'check_delete': {
    iaReqAdmin($perms);
    $kid = (int)($_POST['check_id'] ?? 0);
    $q = $db->prepare("SELECT COUNT(*) FROM ia_check_item WHERE check_id=? AND nc_id IS NOT NULL");
    $q->execute([$kid]);
    if ((int)$q->fetchColumn() > 0) jerr('這張查檢表已經開過不符合通知單，不可刪除');
    $db->prepare("UPDATE ia_check SET is_deleted=1, updated_at=NOW() WHERE check_id=?")->execute([$kid]);
    jout(['deleted' => true]);
}

/* ---- AS 條文題庫維護 ---- */
case 'clause_list': {
    iaReqView($perms);
    // 條文題庫以手冊附錄B 為準：每次開題庫自動同步（內容沒變就不寫），不必再手按同步
    $autoSync = null;
    try { $autoSync = ia_appendixb_sync($db); } catch (Throwable $e) { error_log('ia_appendixb_sync: ' . $e->getMessage()); }
    $rows = ia_as_clauses($db, false);
    // 每一條帶上「可挑的作業項目（依它列的文件）」與「已挑的」——題庫畫面要一次畫得出來
    $picked = ia_clause_task_map($db, array_column($rows, 'clause_id'));
    $gmap = ia_clause_groups_map($db);
    $gpm  = ia_clause_group_procs_map($db);
    $docNm = [];
    foreach ($rows as &$r) {
        $r['groups'] = $gmap[(int)$r['clause_id']] ?? [];
        // 這一條的程序書（編號＋名稱）與各群組已指定的程序書（2026-11-23）
        $pl = ia_clause_proc_list($r);
        $r['procs'] = $pl ? array_map(function ($d) { return ['doc_no' => $d['doc_no'], 'doc_name' => $d['doc_name']]; },
                              ia_clause_doc_tasks($db, implode(' ', $pl))) : [];
        $r['group_procs'] = $gpm[(int)$r['clause_id']] ?? new stdClass();
        $r['doc_tasks'] = ia_clause_doc_tasks($db, $r['doc_ref'] ?? '');
        // 唯讀顯示用：doc_ref 與附錄B 作業程序編號合併後的文件（編號＋名稱）
        $r['docs_view'] = array_map(function($d){ return ['doc_no'=>$d['doc_no'],'doc_name'=>$d['doc_name'],'is_obsolete'=>$d['is_obsolete'] ?? 0]; },
                            ia_clause_doc_tasks($db, trim((string)($r['doc_ref'] ?? '') . ' ' . (string)($r['proc_nos'] ?? ''))));
        $r['form_nos']  = ia_clause_doc_nos(implode(' ', ia_clause_forms_items($r['doc_ref'] ?? '')));
        $r['tasks']     = $picked[(int)$r['clause_id']] ?? [];
    }
    unset($r);
    jout(['rows' => $rows, 'auto_sync' => $autoSync]);
}
/* 手冊附錄B 同步進條文題庫、條文所屬過程群組（2026-11-23 老師建議） */
case 'appendixb_sync': {
    iaReqAdmin($perms);
    try { $r = ia_appendixb_sync($db); } catch (Throwable $e) { jerr($e->getMessage()); }
    jout($r);
}
case 'clause_group_procs_save': {
    iaReqAdmin($perms);
    $ps = json_decode((string)($_POST['procs'] ?? '[]'), true);
    try { ia_clause_group_procs_save($db, (int)($_POST['clause_id'] ?? 0), (string)($_POST['group'] ?? ''), is_array($ps) ? $ps : []); }
    catch (Throwable $e) { jerr($e->getMessage()); }
    jout(['saved' => true]);
}
case 'clause_group_save': {
    iaReqAdmin($perms);
    $codes = json_decode((string)($_POST['groups'] ?? '[]'), true);
    try { ia_clause_groups_save($db, (int)($_POST['clause_id'] ?? 0), is_array($codes) ? $codes : []); }
    catch (Throwable $e) { jerr($e->getMessage()); }
    jout(['saved' => true]);
}
/* AS 文件挑選清單（2026-08-26 使用者要求：條文題庫的「建立的文件、表單」與 IA 單的「相關表單編號」
   都要能打編號或名稱模糊篩選後挑選，不要手打）。回全部未廢止的 AS 文件，前端自己過濾即可，
   資料量小（一百多筆）不必做伺服器端搜尋。 */
/* 圖章要印的「部門／職稱」（2026-08-27 使用者回報：列印版的章跟圖章模板設計的格式不同、部門不見了）。
   原因：圖章模板 schema 是「{部門} {姓名}／{日期}」兩列，但列印端多數呼叫只給了姓名，
   模板取不到部門就整段空著。這裡一次把要蓋章的人解析成「該單據業務日期當時」的部門與職稱
   （ai-rules/22：不是現況），前端拿到後再交給 eg_stamp.js。
   收在後端做的理由：職務回推規則只有一份（ia_identity_asof），前端不該自己再猜一次。 */
case 'identity_asof': {
    // 通知上開列印版的人沒有檢視權也要能解析圖章職稱；此處只回「人名→當時部門職稱」，且須至少收過一則稽核通知單通知
    if (!$perms['canView'] && !iaHasCaseNotice($db, $uid)) jerr('無檢視權限', 403);
    $req = json_decode((string)($_GET['people'] ?? $_POST['people'] ?? '[]'), true);
    if (!is_array($req)) $req = [];
    $out = [];
    foreach ($req as $r) {
        if (!is_array($r)) continue;
        $uid = (int)($r['id'] ?? 0);
        if ($uid <= 0) continue;
        $d = iaDate($r['date'] ?? '');
        $key = $uid . '@' . ($d ?: '');
        if (isset($out[$key])) continue;
        $out[$key] = ia_identity_asof($db, $uid, $d ?: null);
    }
    jout(['map' => $out]);
}

case 'asdoc_pick_list': {
    iaReqView($perms);
    $rows = [];
    try {
        // 已廢止的也回傳（標 is_obsolete），前端預設不列、但條文已掛著的要能看到並取消；已刪除的一律不回
        $rows = $db->query("SELECT id, doc_no, doc_name, doc_type, COALESCE(is_obsolete,0) AS is_obsolete FROM as_document
                             WHERE is_deleted=0 ORDER BY doc_no")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        try { $rows = $db->query("SELECT id, doc_no, doc_name, doc_type FROM as_document
                                   ORDER BY doc_no")->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e2) {}
    }
    jout(['rows' => $rows]);
}

/* 條文題庫拖曳排序（2026-08-26 使用者要求：拖移後自動更新順序，不要手動輸入）。
   一律重新編號成 10,20,30…（留間隔，日後單筆插入才不用整批重排）。 */
case 'clause_reorder': {
    iaReqAdmin($perms);
    $ids = json_decode((string)($_POST['ids'] ?? '[]'), true);
    if (!is_array($ids) || !$ids) jerr('沒有收到排序內容');
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) jerr('沒有收到排序內容');
    // 只接受真的存在的條文 id（鐵律8：不能只信前端送什麼就寫什麼）
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT COUNT(*) FROM ia_as_clause WHERE clause_id IN ($in)");
    $st->execute($ids);
    if ((int)$st->fetchColumn() !== count($ids)) jerr('有條文已被刪除，請重新整理題庫後再排序');
    $db->beginTransaction();
    try {
        $up = $db->prepare("UPDATE ia_as_clause SET sort_order=?, updated_at=NOW(), updated_by=? WHERE clause_id=?");
        $n = 0;
        foreach ($ids as $id) $up->execute([($n += 10), $uname, $id]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); jerr('排序儲存失敗：' . $e->getMessage(), 500); }
    jout(['count' => count($ids)]);
}

case 'clause_save': {
    iaReqAdmin($perms);
    $id   = iaInt($_POST['clause_id'] ?? '');
    $text = trim((string)($_POST['clause_text'] ?? ''));
    if ($text === '') jerr('請填品質管理系統要求');
    if (mb_strlen($text) > 1000) jerr('內容過長（上限 1000 字）');
    $ref  = trim((string)($_POST['doc_ref'] ?? ''));
    $hdr  = !empty($_POST['is_header']) ? 1 : 0;
    $act  = isset($_POST['is_active']) ? (!empty($_POST['is_active']) ? 1 : 0) : 1;
    $sort = iaInt($_POST['sort_order'] ?? '');
    if ($id) {
        $db->prepare("UPDATE ia_as_clause SET clause_text=?, doc_ref=?, is_header=?, is_active=?,
                          sort_order=COALESCE(?, sort_order), updated_at=NOW(), updated_by=? WHERE clause_id=?")
           ->execute([$text, $ref ?: null, $hdr, $act, $sort, $uname, $id]);
    } else {
        if ($sort === null) {
            $sort = (int)$db->query("SELECT COALESCE(MAX(sort_order),0)+10 FROM ia_as_clause")->fetchColumn();
        }
        $db->prepare("INSERT INTO ia_as_clause (sort_order, is_header, clause_text, doc_ref, is_active, updated_at, updated_by)
                      VALUES (?,?,?,?,?,NOW(),?)")->execute([$sort, $hdr, $text, $ref ?: null, $act, $uname]);
        $id = (int)$db->lastInsertId();
    }
    // 作業項目（有送才動；沒送＝這次不碰，避免別的呼叫端把已挑好的整組洗掉）
    if (array_key_exists('task_ids', $_POST)) {
        $tids = json_decode((string)$_POST['task_ids'], true);
        ia_clause_tasks_save($db, $id, is_array($tids) ? $tids : [], $ref);
    }
    $tasks = ia_clause_task_map($db, [$id])[$id] ?? [];
    jout(['clause_id' => $id, 'tasks' => $tasks, 'doc_tasks' => ia_clause_doc_tasks($db, $ref)]);
}
case 'clause_forms_save': {
    // 條文的「對應表單」：只重寫 doc_ref 的「表單：」段（手冊／程序書行不動），附錄B 同步不會洗掉
    iaReqAdmin($perms);
    $id = (int)($_POST['clause_id'] ?? 0);
    $st = $db->prepare("SELECT doc_ref, is_header FROM ia_as_clause WHERE clause_id=?"); $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) jerr('找不到這一條');
    if ((int)$row['is_header'] === 1) jerr('標題列不能設定表單');
    $nos = json_decode((string)($_POST['forms'] ?? '[]'), true);
    if (!is_array($nos)) jerr('資料格式錯誤');
    if (count($nos) > 60) jerr('一條最多 60 份表單');
    $items = [];
    $q = $db->prepare("SELECT doc_no, doc_name FROM as_document WHERE doc_no=? AND is_deleted=0 LIMIT 1");
    foreach ($nos as $no) {
        $no = trim((string)$no);
        if ($no === '') continue;
        $q->execute([$no]); $d = $q->fetch(PDO::FETCH_ASSOC);
        if (!$d) jerr('AS 文件管理裡找不到「' . $no . '」');
        $items[] = $d['doc_no'] . ' ' . $d['doc_name'];
    }
    // 非 AS 文件的佐證（例：外校報告、客戶提供的 FAI 表）原本寫在表單段裡的，沒有編號就原樣保留
    foreach (ia_clause_forms_items($row['doc_ref']) as $old) {
        if (!preg_match('/\d-[A-Za-z]{2,3}-\d{2}/u', $old)) $items[] = $old;
    }
    $ref = ia_clause_forms_rewrite($row['doc_ref'], $items);
    $db->prepare("UPDATE ia_as_clause SET doc_ref=?, updated_at=NOW(), updated_by=? WHERE clause_id=?")
       ->execute([$ref !== '' ? $ref : null, $uname, $id]);
    $docs = array_map(function ($d) { return ['doc_no' => $d['doc_no'], 'doc_name' => $d['doc_name'], 'is_obsolete' => $d['is_obsolete'] ?? 0]; },
        ia_clause_doc_tasks($db, trim($ref . ' ' . (string)($db->query("SELECT proc_nos FROM ia_as_clause WHERE clause_id=$id")->fetchColumn()))));
    // 過程群組勾選面板用的清單（程序書＋表單）也要一起回，否則新加的表單要重新整理才挑得到
    $rowNew = $db->prepare("SELECT proc_nos, doc_ref FROM ia_as_clause WHERE clause_id=?"); $rowNew->execute([$id]);
    $pl = ia_clause_proc_list($rowNew->fetch(PDO::FETCH_ASSOC) ?: []);
    $procsNew = $pl ? array_map(function ($d) { return ['doc_no' => $d['doc_no'], 'doc_name' => $d['doc_name']]; },
                          ia_clause_doc_tasks($db, implode(' ', $pl))) : [];
    // 取消掉的表單／程序書，各過程群組裡已勾選的紀錄也要一併清掉（否則計數與受稽單位會留著舊的）
    $validNos = array_column($procsNew, 'doc_no');
    $stOld = $db->prepare("SELECT group_code, proc_no FROM ia_clause_group_proc WHERE clause_id=?"); $stOld->execute([$id]);
    $delGp = $db->prepare("DELETE FROM ia_clause_group_proc WHERE clause_id=? AND group_code=? AND proc_no=?");
    foreach ($stOld->fetchAll(PDO::FETCH_ASSOC) as $o)
        if (!in_array($o['proc_no'], $validNos, true)) $delGp->execute([$id, $o['group_code'], $o['proc_no']]);
    jout(['doc_ref' => $ref, 'docs_view' => $docs, 'form_nos' => ia_clause_doc_nos(implode(' ', ia_clause_forms_items($ref))), 'procs' => $procsNew,
          'group_procs' => ia_clause_group_procs_map($db)[$id] ?? new stdClass()]);
}
case 'clause_active': {
    iaReqAdmin($perms);
    $db->prepare("UPDATE ia_as_clause SET is_active=?, updated_at=NOW(), updated_by=? WHERE clause_id=?")
       ->execute([!empty($_POST['is_active']) ? 1 : 0, $uname, (int)($_POST['clause_id'] ?? 0)]);
    jout(['saved' => true]);
}
case 'clause_delete': {
    iaReqAdmin($perms);
    $id = (int)($_POST['clause_id'] ?? 0);
    // 已經被查檢表引用的條文不刪除，改停用（刪掉會讓舊查檢表的來源對不上）
    $q = $db->prepare("SELECT COUNT(*) FROM ia_check_item WHERE ref_kind='as_clause' AND ref_id=?");
    $q->execute([$id]);
    if ((int)$q->fetchColumn() > 0) {
        $db->prepare("UPDATE ia_as_clause SET is_active=0, updated_at=NOW(), updated_by=? WHERE clause_id=?")
           ->execute([$uname, $id]);
        jout(['deactivated' => true, 'note' => '此條文已被既有查檢表引用，已改為停用（不再出現在新表）而非刪除']);
    }
    $db->prepare("DELETE FROM ia_as_clause WHERE clause_id=?")->execute([$id]);
    try { $db->prepare("DELETE FROM ia_as_clause_task WHERE clause_id=?")->execute([$id]); } catch (Throwable $e) {}
    jout(['deleted' => true]);
}

/* ============================ 不符合通知單 2-GM-06-07 ============================ */
case 'nc_list': {
    $w = ['COALESCE(n.is_deleted,0)=0']; $p = [];
    $year = iaInt($_GET['year'] ?? '');
    if ($year) { $w[] = 'n.year=?'; $p[] = $year; }
    $stage = (string)($_GET['stage'] ?? '');
    if ($stage !== '' && isset(IA_NC_STAGES[$stage])) { $w[] = 'n.stage=?'; $p[] = $stage; }
    $cid = iaInt($_GET['case_id'] ?? '');
    if ($cid) { $w[] = 'n.case_id=?'; $p[] = $cid; }
    if ((string)($_GET['overdue'] ?? '') === '1') { $w[] = "n.stage<>'closed' AND n.due_date IS NOT NULL AND n.due_date < ?"; $p[] = $today; }
    // 沒有檢閱權限的人只看得到跟自己有關的（後端強制綁定，不是只擋前端）
    if (!$perms['canView']) {
        $deptIds = [];
        try {
            $q = $db->prepare("SELECT DISTINCT department_id FROM user_department_position_map WHERE user_id=?");
            $q->execute([$uid]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $d) {
                foreach (eg_dept_subtree_ids($db, (int)$d) ?: [(int)$d] as $x) $deptIds[] = (int)$x;
            }
        } catch (Throwable $e) {}
        $deptIds = array_values(array_unique($deptIds));
        if ($deptIds) {
            $in = implode(',', array_fill(0, count($deptIds), '?'));
            $w[] = "(n.auditee_id=? OR n.head_id=? OR n.resp_id=? OR n.auditor_id=? OR n.leader_id=?
                      OR n.case_id IN (SELECT pr.case_id FROM ia_case_dept_person pr
                                        WHERE pr.user_id=? AND pr.kind='auditor') OR n.dept_id IN ($in))";
            array_push($p, $uid, $uid, $uid, $uid, $uid, $uid);
            foreach ($deptIds as $d) $p[] = $d;
        } else {
            $w[] = "(n.auditee_id=? OR n.head_id=? OR n.resp_id=? OR n.auditor_id=? OR n.leader_id=?
                      OR n.case_id IN (SELECT pr.case_id FROM ia_case_dept_person pr
                                        WHERE pr.user_id=? AND pr.kind='auditor'))";
            array_push($p, $uid, $uid, $uid, $uid, $uid, $uid);
        }
    }
    $kw = trim((string)($_GET['kw'] ?? ''));
    if ($kw !== '') {
        foreach (preg_split('/\s+/', $kw) as $k) {
            if ($k === '') continue;
            $w[] = "(n.nc_no LIKE ? OR n.dept_name LIKE ? OR n.auditee_name LIKE ? OR n.fact LIKE ?
                     OR n.clause_ref LIKE ? OR n.ref_form_no LIKE ? OR n.cause LIKE ? OR n.corrective LIKE ?
                     OR n.preventive LIKE ? OR n.auditor_name LIKE ? OR n.head_note LIKE ?)";
            for ($i = 0; $i < 11; $i++) $p[] = '%' . $k . '%';
        }
    }
    $sql = "SELECT n.*, c.case_no FROM ia_nc n LEFT JOIN ia_case c ON c.case_id=n.case_id
             WHERE " . implode(' AND ', $w) . " ORDER BY n.year DESC, n.nc_no DESC, n.nc_id DESC";
    $st = $db->prepare($sql); $st->execute($p);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['type_label']  = IA_NC_TYPES[(string)($r['nc_type'] ?? '')] ?? '';
        $r['stage_label'] = IA_NC_STAGES[(string)$r['stage']] ?? (string)$r['stage'];
        $r['overdue']     = ($r['stage'] !== 'closed' && $r['due_date'] && $r['due_date'] < $today) ? 1 : 0;
    }
    unset($r);
    jout(['rows' => $rows]);
}

case 'nc_get': {
    $id = (int)($_GET['nc_id'] ?? 0);
    $st = $db->prepare("SELECT n.*, c.case_no FROM ia_nc n LEFT JOIN ia_case c ON c.case_id=n.case_id
                         WHERE n.nc_id=? AND COALESCE(n.is_deleted,0)=0");
    $st->execute([$id]);
    $n = $st->fetch(PDO::FETCH_ASSOC);
    if (!$n) jerr('找不到這張不符合通知單', 404);
    $sp = ia_nc_stage_perm($db, $n, $perms, $uid);
    if (!$sp['view']) jerr('無權檢視這張不符合通知單', 403);
    // 稽核組長／管理代表一律以設定為準：讀取當下就補正，畫面與列印版才不會停在舊值
    ia_nc_sync_auto_signers($db, $n);
    $n['perm']        = $sp;
    $n['type_label']  = IA_NC_TYPES[(string)($n['nc_type'] ?? '')] ?? '';
    $n['stage_label'] = IA_NC_STAGES[(string)$n['stage']] ?? (string)$n['stage'];
    $n['overdue']     = ($n['stage'] !== 'closed' && $n['due_date'] && $n['due_date'] < $today) ? 1 : 0;
    // 建議的單位主管（依業務日期回推當時職務，ai-rules/22）
    $sug = ia_dept_head_asof($db, (int)($n['dept_id'] ?? 0), (string)($n['audit_date'] ?? ''));
    $n['suggest_head'] = $sug;
    /* 受稽核人／受審查單位主管／責任主管的候選清單（2026-09-21 使用者要求：只列受稽核單位的主管）。
       一起在這裡回傳，開單時就不必再多打一支 API；換了主管才用 nc_cands 重算責任主管那一份。 */
    $n['cands'] = ia_nc_candidates($db, (int)($n['dept_id'] ?? 0),
                                   (string)($n['audit_date'] ?? ''), (int)($n['head_id'] ?? 0));
    /* 補資料的單：簽章日期預設成稽核日期而不是今天（2026-09-21 使用者要求） */
    $n['resp_date_range'] = ia_nc_resp_date_range($n);   // 責任主管簽核日期限稽核日起一週內
    $n['is_backfill']  = ia_nc_is_backfill($n, $today) ? 1 : 0;
    $n['sign_default'] = ia_nc_sign_default($n, $today);
    $lead = ia_year_leader($db, (int)($n['year'] ?? 0), (int)($n['case_id'] ?? 0));
    $n['suggest_leader'] = $lead;                       // 該年度稽核小組的組長
    $n['suggest_mgr']    = ia_mgmt_rep($db);            // 全站設定的管理代表
    $st = $db->prepare("SELECT * FROM ia_nc_log WHERE nc_id=? ORDER BY log_id");
    $st->execute([$id]);
    $n['logs'] = $st->fetchAll(PDO::FETCH_ASSOC);
    $n['attach'] = ia_attach_rows($db, 'nc', $id);          // 三段的佐證附件
    jout(['row' => $n, 'attach_sections' => IA_ATTACH_SECTIONS]);
}

case 'nc_cands': {
    /* 候選清單即時重算（2026-09-21 使用者要求）：
       ①開立跳窗換「受稽核單位」→ 受稽核人清單要跟著換
       ②填寫跳窗換「受審查單位主管」→ 責任主管清單要換成他所在部門的主管
       純讀取，只要有本模組檢視權即可。 */
    iaReqView($perms);
    $d   = iaDate($_GET['date'] ?? $_POST['date'] ?? '') ?: $today;
    $dep = iaInt($_GET['dept_id'] ?? $_POST['dept_id'] ?? '');
    $hid = iaInt($_GET['head_id'] ?? $_POST['head_id'] ?? '');
    jout(ia_nc_candidates($db, $dep, $d, $hid));
}

case 'nc_create': {
    iaReqAudit($perms);
    $ad = iaDate($_POST['audit_date'] ?? '');
    if (!$ad) jerr('請填稽核日期');
    $fact = trim((string)($_POST['fact'] ?? ''));
    if ($fact === '') jerr('請填不合格事實描述');
    $type = (string)($_POST['nc_type'] ?? '');
    if (!isset(IA_NC_TYPES[$type])) jerr('請選擇不合格類型');
    $deptId = iaInt($_POST['dept_id'] ?? '');
    $deptName = trim((string)($_POST['dept_name'] ?? ''));
    if ($deptId) {
        $q = $db->prepare("SELECT name FROM department WHERE id=?"); $q->execute([$deptId]);
        $deptName = (string)($q->fetchColumn() ?: $deptName);
    }
    if ($deptName === '') jerr('請選擇受稽核單位');
    $due = iaDate($_POST['due_date'] ?? '');
    if ($due && $due < $ad) jerr('要求完成期限不可早於稽核日期');

    $auditeeId = iaInt($_POST['auditee_id'] ?? ''); $auditeeName = '';
    if ($auditeeId) {
        $q = $db->prepare("SELECT user_cname FROM `user` WHERE id=?"); $q->execute([$auditeeId]);
        $auditeeName = (string)($q->fetchColumn() ?: '');
        if ($auditeeName === '') jerr('受審核人不存在');
        // 受審核人只能是該受稽核單位的主管（2026-09-21 使用者要求；前端只畫得出這些人，這裡再擋一次）
        $cd = ia_nc_candidates($db, $deptId, $ad);
        if ($cd['auditee'] && !iaCandHas($cd['auditee'], $auditeeId))
            jerr('受審核人只能從「' . ($deptName ?: '受稽核單位') . '」的主管中選擇');
    }
    $caseId = iaInt($_POST['case_id'] ?? '');
    $c = [];                                   // 沒綁案件時仍要有值，否則下方取 leader_id 會噴 undefined
    if ($caseId) {
        $q = $db->prepare("SELECT leader_id, leader_name FROM ia_case WHERE case_id=? AND COALESCE(is_deleted,0)=0");
        $q->execute([$caseId]);
        $c = $q->fetch(PDO::FETCH_ASSOC);
        if (!$c) jerr('稽核案件不存在');
    }
    $srcItem = iaInt($_POST['src_item_id'] ?? '');
    $srcKind = (string)($_POST['src_kind'] ?? '');
    /* AS稽核查檢表不開不符合通知單（2026-09-22 使用者要求）：那張表的不合格是從
       **系統稽核紀錄表**帶過來的，單要在那邊開才連得回真正查到問題的那一份表單；
       在 AS 這邊再開一張，同一件事會變成兩張單、而且違反條文與相關表單都對不起來。 */
    $srcCode = mb_substr(trim((string)($_POST['src_code'] ?? '')), 0, 30);
    /* 2026-11-23 使用者又要求 AS稽核查檢表每一份不合格的文件各開一張單（鍵＝這一條＋文件編號，防重複）。 */
    if ($srcKind === 'as' && $srcItem && $srcCode !== '') {
        $q = $db->prepare("SELECT nc_no FROM ia_nc
                            WHERE src_kind='as' AND src_item_id=? AND src_code=? AND COALESCE(is_deleted,0)=0 LIMIT 1");
        $q->execute([$srcItem, $srcCode]);
        if ($dup = $q->fetchColumn()) jerr('這份文件已經開過 ' . $dup . '，不重複開立', 409);
    }
    /* 資料稽核開過來的單要防重複（鐵律8：前端擋一次、這裡同規則再擋一次）。
       鍵是「訂單＋檢核項目」三件一組——同一張訂單的「無報價單」與「出貨早於訂單」是兩張單，
       只比 src_item_id 會把第二張擋掉。 */
    if ($srcKind === 'dqa' && $srcItem && $srcCode !== '') {
        $q = $db->prepare("SELECT nc_no FROM ia_nc
                            WHERE src_kind='dqa' AND src_item_id=? AND src_code=? AND COALESCE(is_deleted,0)=0
                            LIMIT 1");
        $q->execute([$srcItem, $srcCode]);
        if ($dup = $q->fetchColumn()) jerr('這張訂單的這個檢核項目已經開過 ' . $dup . '，不重複開立', 409);
    }

    /* 稽核日期一律寫「本次稽核最後一天」（2026-11-23 老師建議，2026 年起；開立時自動帶入）。
       前端會先帶好，這裡是後端同規則再蓋一次（鐵律8），所以直打 API 也一樣。 */
    if ($caseId && ($rl = ia_case_round_last($db, $caseId)) !== '') $ad = $rl;
    // 流程順序（2026 年起）：查檢表全部完成後才能開立不符合通知單
    if (($gt = ia_flow_gate($db, (int)substr($ad, 0, 4), 'nc')) !== '') jerr($gt);

    $db->beginTransaction();
    try {
        // 受審查單位主管欄位已取消：不再寫 head_id，要通知誰由 ia_nc_notify_targets() 即時解析
        $ncNo = ia_next_nc_no($db, $ad);
        $db->prepare("INSERT INTO ia_nc (nc_no, case_id, year, dept_id, dept_name, auditee_id, auditee_name,
                          audit_date, src_kind, src_item_id, src_code, ref_form_no, fact, nc_type, clause_ref, due_date,
                          auditor_id, auditor_name, auditor_date, head_id, head_name,
                          leader_id, leader_name, stage, created_by, created_by_name, created_at, updated_at)
                      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?, 'issued', ?,?, NOW(), NOW())")
           ->execute([$ncNo, $caseId, (int)substr($ad, 0, 4), $deptId, $deptName, $auditeeId, $auditeeName ?: null,
                      $ad, $srcKind ?: null, $srcItem, $srcCode ?: null,
                      mb_substr(trim((string)($_POST['ref_form_no'] ?? '')), 0, 60) ?: null,
                      $fact, $type, mb_substr(trim((string)($_POST['clause_ref'] ?? '')), 0, 300) ?: null, $due,
                      $uid, $uname, $ad,
                      null, null,
                      $c['leader_id'] ?? null, $c['leader_name'] ?? null,
                      $uid, $uname]);
        $ncId = (int)$db->lastInsertId();
        /* 表單名稱快照（2026-09-18 使用者要求）：日後改編號／改名／廢止，這張已開的單仍印得出當時的名稱。
           前端沒送就即時由編號回查一次，補歷史單據也有名字。 */
        $fname = trim((string)($_POST['ref_form_name'] ?? ''));
        if ($fname === '') $fname = ia_asdoc_name_by_no($db, (string)($_POST['ref_form_no'] ?? ''));
        if ($fname !== '') {
            $db->prepare("UPDATE ia_nc SET ref_form_name=? WHERE nc_id=?")
               ->execute([mb_substr($fname, 0, 150), $ncId]);
        }
        if ($srcItem && $srcKind !== 'dqa') {
            $db->prepare("UPDATE ia_check_item SET nc_id=?, remark=COALESCE(NULLIF(remark,''), ?) WHERE item_id=?")
               ->execute([$ncId, $ncNo, $srcItem]);
        }
        ia_nc_log_add($db, $ncId, 'issued', 'create', $uid, $uname, '開立不符合通知單 ' . $ncNo);
        // 開了不符合通知單就順手把該年度的稽核報告表建起來（2026-09-18 使用者要求）
        ia_report_ensure($db, (int)substr($ad, 0, 4), $uid, $uname);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); jerr('建立失敗：' . $e->getMessage(), 500); }

    $q = $db->prepare("SELECT * FROM ia_nc WHERE nc_id=?"); $q->execute([$ncId]);
    $nc = $q->fetch(PDO::FETCH_ASSOC);
    ia_notify_nc_issued($db, $nc, $uid);
    jout(['nc_id' => $ncId, 'nc_no' => $ncNo]);
}

case 'nc_save_sec1': {
    // 稽核員段：不合格事實／類型／違反條文／期限／受審核人
    $id = (int)($_POST['nc_id'] ?? 0);
    $st = $db->prepare("SELECT * FROM ia_nc WHERE nc_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$id]); $n = $st->fetch(PDO::FETCH_ASSOC);
    if (!$n) jerr('找不到這張不符合通知單', 404);
    $sp = ia_nc_stage_perm($db, $n, $perms, $uid);
    if (!$sp['sec1']) jerr('您沒有修改稽核員填寫區的權限（或本單已結案）', 403);

    $fact = trim((string)($_POST['fact'] ?? ''));
    if ($fact === '') jerr('請填不合格事實描述');
    $type = (string)($_POST['nc_type'] ?? '');
    if (!isset(IA_NC_TYPES[$type])) jerr('請選擇不合格類型');
    $due = iaDate($_POST['due_date'] ?? '');
    if ($due && $n['audit_date'] && $due < $n['audit_date']) jerr('要求完成期限不可早於稽核日期');
    $auditeeId = iaInt($_POST['auditee_id'] ?? ''); $auditeeName = null;
    if ($auditeeId) {
        $q = $db->prepare("SELECT user_cname FROM `user` WHERE id=?"); $q->execute([$auditeeId]);
        $auditeeName = (string)($q->fetchColumn() ?: '');
        if ($auditeeName === '') jerr('受審核人不存在');
        if ($auditeeId !== (int)($n['auditee_id'] ?? 0)) {
            $cd = ia_nc_candidates($db, (int)($n['dept_id'] ?? 0), (string)($n['audit_date'] ?? ''));
            if ($cd['auditee'] && !iaCandHas($cd['auditee'], $auditeeId))
                jerr('受審核人只能從「' . ($n['dept_name'] ?: '受稽核單位') . '」的主管中選擇');
        }
    }
    /* 稽核員可由內稽管理員更換（2026-09-21 使用者要求）：管理員代別人開單時，稽核員原本會被
       自動填成按下按鈕的那個人＝管理員自己，但那張單實際上不是他去稽核的。
       ①只有 canAdmin 動得了（前端也只讓管理員的下拉可用，這裡再擋一次＝鐵律8）
       ②候選一律過 ia_resolve_post(...,'auditor')：必須是**該職務**真的有稽核員資格的人
       ③依這張單的稽核日期回推當時的資格與職稱（ai-rules/22）
       ④沒送這個參數（舊呼叫端）或送空字串＝不動原本的稽核員，不會被洗成空的 */
    $audSet = [];
    if (array_key_exists('auditor_key', $_POST)) {
        $ak = trim((string)$_POST['auditor_key']);
        $curKey = ia_post_key((int)($n['auditor_id'] ?? 0), $n['auditor_dept_id'] ?? 0, $n['auditor_position_id'] ?? 0);
        if ($ak !== '' && $ak !== $curKey) {
            if (!$perms['canAdmin']) jerr('只有內稽管理員可以更換稽核員', 403);
            $ap = ia_resolve_post($db, $ak, 'auditor', (string)($n['audit_date'] ?? ''));
            if (!$ap) jerr('稽核員只能從「設定為稽核員／稽核組長」的人員中選擇（且要有該職務的資格）');
            $audSet = [$ap['user_id'], $ap['user_name'], $ap['dept_id'], $ap['position_id']];
        }
    }
    if ($audSet) {
        $db->prepare("UPDATE ia_nc SET auditor_id=?, auditor_name=?, auditor_dept_id=?, auditor_position_id=?
                       WHERE nc_id=?")->execute([$audSet[0], $audSet[1], $audSet[2], $audSet[3], $id]);
        ia_nc_log_add($db, $id, (string)$n['stage'], 'edit', $uid, $uname,
                      '更換稽核員為 ' . $audSet[1] . '（原為 ' . ($n['auditor_name'] ?: '未指定') . '）');
    }
    $db->prepare("UPDATE ia_nc SET fact=?, nc_type=?, clause_ref=?, due_date=?, ref_form_no=?,
                      auditee_id=?, auditee_name=?, updated_at=NOW() WHERE nc_id=?")
       ->execute([$fact, $type, mb_substr(trim((string)($_POST['clause_ref'] ?? '')), 0, 300) ?: null, $due,
                  mb_substr(trim((string)($_POST['ref_form_no'] ?? '')), 0, 60) ?: null,
                  $auditeeId, $auditeeName, $id]);
    ia_nc_log_add($db, $id, (string)$n['stage'], 'edit', $uid, $uname, '修改稽核員填寫區');
    jout(['saved' => true]);
}

case 'nc_save_sec2': {
    // 受稽單位段：單位主管核示／原因分析／糾正措施／預防措施／責任主管
    $id = (int)($_POST['nc_id'] ?? 0);
    $st = $db->prepare("SELECT * FROM ia_nc WHERE nc_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$id]); $n = $st->fetch(PDO::FETCH_ASSOC);
    if (!$n) jerr('找不到這張不符合通知單', 404);
    $sp = ia_nc_stage_perm($db, $n, $perms, $uid);
    if (!$sp['sec2'] && !$sp['sec2_admin'])
        jerr($sp['sec2_locked_why'] ? ('受稽單位回覆區已鎖定：' . $sp['sec2_locked_why'] . '（如需修正請洽內稽管理員）')
                                    : '您沒有填寫受稽單位回覆區的權限', 403);

    $submit = !empty($_POST['submit']);
    $cause  = trim((string)($_POST['cause'] ?? ''));
    $corr   = trim((string)($_POST['corrective'] ?? ''));
    $prev   = trim((string)($_POST['preventive'] ?? ''));
    /* 完成日期改成獨立的日期欄（2026-09-21 使用者要求：原本跟文字混在同一個 textarea 裡打，
       每個人寫的格式都不一樣，也沒辦法拿來排程或提醒）。沒送這個參數＝舊的呼叫端，沿用原值不要洗掉。 */
    $corrDue = array_key_exists('corrective_due', $_POST)
             ? (iaDate($_POST['corrective_due']) ?: null) : ($n['corrective_due'] ?? null);
    $prevDue = array_key_exists('preventive_due', $_POST)
             ? (iaDate($_POST['preventive_due']) ?: null) : ($n['preventive_due'] ?? null);
    if ($submit) {
        // 送出才驗必填；只是暫存不擋（讓人分次填）
        if ($cause === '') jerr('請填原因分析');
        if ($corr === '')  jerr('請填糾正措施');
        if (!$corrDue)     jerr('請選擇糾正措施的完成日期');
        if ($prev === '')  jerr('請填預防措施');
        if (!$prevDue)     jerr('請選擇預防措施的預計完成日期');
    }
    /* 「受審查單位主管」與其簽核日期 2026-09-21 起已從畫面取消（使用者要求）。
       DB 欄位保留不刪（舊單還印得出來、`ia_nc_stage_perm` 也還在用它判「是不是受稽單位的人」），
       但**不再接受前端送值、也不再更新**——沒送就原封不動。
       開新單時也不再寫入：要通知誰由 `ia_nc_notify_targets()` 依受稽核單位即時解析，不靠這個欄位。 */
    $ncCd = ia_nc_candidates($db, (int)($n['dept_id'] ?? 0), (string)($n['audit_date'] ?? ''));
    $respId = iaInt($_POST['resp_id'] ?? ''); $respName = null;
    if ($respId) {
        $q = $db->prepare("SELECT user_cname FROM `user` WHERE id=?"); $q->execute([$respId]);
        $respName = (string)($q->fetchColumn() ?: '');
        if ($respName === '') jerr('責任主管不存在');
        if ($respId !== (int)($n['resp_id'] ?? 0) && $ncCd['resp'] && !iaCandHas($ncCd['resp'], $respId))
            jerr('責任主管只能從「' . ($n['dept_name'] ?: '受稽核單位') . '」的主管中選擇');
    }
    /* 補資料的單（稽核日期已是半年前）簽章日期一律預設成稽核日期，不可以是今天（使用者要求） */
    $signDef  = ia_nc_sign_default($n, $today);
    $respDate = iaDate($_POST['resp_date'] ?? '') ?: $signDef;
    /* 責任主管簽核日期限「稽核日期起一週內（日曆日，含假日）」。
       **只在日期真的被改動時才驗**——舊單上的日期可能本來就在範圍外，
       全部都驗的話，光是改一行文字存檔就會被自己擋下來而且看不出原因。 */
    if ($respId && $respDate !== (string)($n['resp_date'] ?? '')) {
        $rg = ia_nc_resp_date_range($n);
        if ($rg && ($respDate < $rg['min'] || $respDate > $rg['max']))
            jerr('責任主管簽核日期必須在稽核日期起一週內（' . $rg['min'] . ' ～ ' . $rg['max'] . '）');
    }

    $db->beginTransaction();
    try {
        $db->prepare("UPDATE ia_nc SET cause=?, corrective=?, corrective_due=?, preventive=?, preventive_due=?,
                          resp_id=?, resp_name=?, resp_date=?, updated_at=NOW()
                       WHERE nc_id=?")
           ->execute([$cause ?: null, $corr ?: null, $corrDue, $prev ?: null, $prevDue,
                      $respId, $respName, $respId ? $respDate : null, $id]);
        if ($submit && $n['stage'] === 'issued') {
            $db->prepare("UPDATE ia_nc SET stage='replied', updated_at=NOW() WHERE nc_id=?")->execute([$id]);
        }
        ia_nc_log_add($db, $id, $submit ? 'replied' : (string)$n['stage'],
                      $submit ? 'reply' : 'edit', $uid, $uname,
                      $submit ? '受稽單位送出回覆' : '暫存受稽單位回覆',
                      $sp['proxy'] ? 1 : 0, $sp['proxy'] ? (string)($n['dept_name'] ?: '受稽單位') : '');
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); jerr('儲存失敗：' . $e->getMessage(), 500); }

    if ($submit) {
        $q = $db->prepare("SELECT * FROM ia_nc WHERE nc_id=?"); $q->execute([$id]);
        $nc = $q->fetch(PDO::FETCH_ASSOC);
        ia_nc_close_notice($db, $id, 'IA_NC_REPLY');
        ia_notify_nc_replied($db, $nc, $uid, $uname);
    }
    jout(['saved' => true, 'submitted' => $submit, 'proxy' => (bool)$sp['proxy']]);
}

case 'nc_save_sec3': {
    // 驗證段：稽核組長驗證描述／結束
    $id = (int)($_POST['nc_id'] ?? 0);
    $st = $db->prepare("SELECT * FROM ia_nc WHERE nc_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$id]); $n = $st->fetch(PDO::FETCH_ASSOC);
    if (!$n) jerr('找不到這張不符合通知單', 404);
    $sp = ia_nc_stage_perm($db, $n, $perms, $uid);
    if (!$sp['sec3'] && !$sp['sec3_admin'])
        jerr($sp['sec3_locked_why'] ? ('稽核組長驗證區已鎖定：' . $sp['sec3_locked_why'] . '（如需修正請洽內稽管理員）')
                                    : '您沒有驗證權限', 403);

    $desc = trim((string)($_POST['verify_desc'] ?? ''));
    $res  = (string)($_POST['verify_result'] ?? '');
    if (!in_array($res, ['', 'pass', 'fail'], true)) jerr('驗證結果不正確');
    $submit = !empty($_POST['submit']);
    if ($submit) {
        if ($desc === '') jerr('請填糾正和預防措施執行狀況驗證描述');
        if ($res === '')  jerr('請選擇驗證結果（通過／不通過）');
    }
    $ld = iaDate($_POST['leader_date'] ?? '') ?: ia_nc_sign_default($n, $today);
    /* 稽核組長＝**該年度稽核小組設定的組長**，不是按下驗證按鈕的人（2026-09-21 使用者要求）。
       原本直接寫 $uid，管理員或稽核員代填時紙本上的組長就變成代填的人。
       小組沒設、通知單上也沒登記時才退回操作者（至少不會留空白）。 */
    $lead   = ia_year_leader($db, (int)($n['year'] ?? 0), (int)($n['case_id'] ?? 0));
    $ldId   = $lead ? (int)$lead['id']   : ((int)($n['leader_id'] ?? 0) ?: $uid);
    $ldName = $lead ? (string)$lead['name'] : ((string)($n['leader_name'] ?? '') ?: $uname);
    $db->beginTransaction();
    try {
        /* 「結束」欄 2026-09-21 起已從畫面移除（使用者：稽核組長驗證不需要這一欄），
           列印版也改印結案日期。欄位保留在 DB 不刪，**沒送這個參數就沿用原值**，
           不可以因為畫面不再送就把舊單上已經填過的內容洗成空的。 */
        $closeNote = array_key_exists('close_note', $_POST)
                   ? (mb_substr(trim((string)$_POST['close_note']), 0, 300) ?: null)
                   : ($n['close_note'] ?? null);
        $db->prepare("UPDATE ia_nc SET verify_desc=?, verify_result=?, close_note=?,
                          leader_id=?, leader_name=?, leader_date=?, updated_at=NOW() WHERE nc_id=?")
           ->execute([$desc ?: null, $res ?: null, $closeNote, $ldId, $ldName, $ld, $id]);
        if ($submit) {
            if ($res === 'fail') {
                // 驗證不通過＝退回受稽單位重填
                $db->prepare("UPDATE ia_nc SET stage='issued', updated_at=NOW() WHERE nc_id=?")->execute([$id]);
                ia_nc_log_add($db, $id, 'issued', 'verify', $uid, $uname, '驗證不通過，退回受稽單位重新提出措施');
            } else {
                $db->prepare("UPDATE ia_nc SET stage='verified', updated_at=NOW() WHERE nc_id=?")->execute([$id]);
                ia_nc_log_add($db, $id, 'verified', 'verify', $uid, $uname, '驗證通過，待管理代表意見');
            }
        } else {
            ia_nc_log_add($db, $id, (string)$n['stage'], 'edit', $uid, $uname, '暫存驗證內容');
        }
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); jerr('儲存失敗：' . $e->getMessage(), 500); }

    if ($submit && $res === 'fail') {
        $q = $db->prepare("SELECT * FROM ia_nc WHERE nc_id=?"); $q->execute([$id]);
        ia_notify_nc_issued($db, $q->fetch(PDO::FETCH_ASSOC), $uid);
    }
    jout(['saved' => true, 'submitted' => $submit]);
}

case 'nc_reopen': {
    /* 取消結案（2026-09-21 使用者要求）：結案之後才發現稽核組長／管理代表被寫錯時，
       原本完全沒有路可以改。退回 'verified'——四段重新可填，改完再按一次「結案」即可。
       **刻意不退回 issued**：那會把受稽單位回覆整段重新打開、還會重新發通知給對方，
       只是要修一個簽章名字沒必要驚動人。 */
    iaReqAdmin($perms);
    $id = (int)($_POST['nc_id'] ?? 0);
    $st = $db->prepare("SELECT * FROM ia_nc WHERE nc_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$id]); $n = $st->fetch(PDO::FETCH_ASSOC);
    if (!$n) jerr('找不到這張不符合通知單', 404);
    if ((string)$n['stage'] !== 'closed') jerr('這張單不是已結案狀態，不需要取消結案');
    $db->beginTransaction();
    try {
        $db->prepare("UPDATE ia_nc SET stage='verified', updated_at=NOW() WHERE nc_id=?")->execute([$id]);
        ia_nc_log_add($db, $id, 'verified', 'edit', $uid, $uname, '取消結案（退回驗證完成狀態，可再修改）');
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); jerr('取消結案失敗：' . $e->getMessage(), 500); }
    jout(['reopened' => true]);
}

case 'nc_save_sec4': {
    // 管理代表意見＋結案
    iaReqAdmin($perms);
    $id = (int)($_POST['nc_id'] ?? 0);
    $st = $db->prepare("SELECT * FROM ia_nc WHERE nc_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$id]); $n = $st->fetch(PDO::FETCH_ASSOC);
    if (!$n) jerr('找不到這張不符合通知單', 404);
    if ($n['stage'] === 'closed') jerr('本單已結案');
    $close = !empty($_POST['close']);
    if ($close && $n['stage'] !== 'verified') jerr('要先由稽核組長完成驗證才能結案');
    $note = trim((string)($_POST['mgr_note'] ?? ''));
    $md   = iaDate($_POST['mgr_date'] ?? '') ?: ia_nc_sign_default($n, $today);
    /* 管理代表＝**全站組織角色綁定的那一位**（org_role_setting.php 的 mgmt_rep），
       不是按下結案按鈕的人（2026-09-21 使用者要求）。沒綁定才退回操作者。 */
    $rep     = ia_mgmt_rep($db);
    $repId   = $rep ? (int)$rep['id']   : $uid;
    $repName = $rep ? (string)$rep['name'] : $uname;
    $db->beginTransaction();
    try {
        $db->prepare("UPDATE ia_nc SET mgr_note=?, mgr_id=?, mgr_name=?, mgr_date=?,
                          stage=IF(?=1,'closed',stage), updated_at=NOW() WHERE nc_id=?")
           ->execute([$note ?: null, $repId, $repName, $md, $close ? 1 : 0, $id]);
        ia_nc_log_add($db, $id, $close ? 'closed' : (string)$n['stage'],
                      $close ? 'close' : 'edit', $uid, $uname, $close ? '管理代表結案' : '填寫管理代表意見');
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); jerr('儲存失敗：' . $e->getMessage(), 500); }
    if ($close) {
        $q = $db->prepare("SELECT * FROM ia_nc WHERE nc_id=?"); $q->execute([$id]);
        ia_notify_nc_closed($db, $q->fetch(PDO::FETCH_ASSOC), $uid, $uname);
    }
    jout(['saved' => true, 'closed' => $close]);
}

case 'nc_delete': {
    iaReqAdmin($perms);
    $id = (int)($_POST['nc_id'] ?? 0);
    $db->beginTransaction();
    try {
        $db->prepare("UPDATE ia_nc SET is_deleted=1, updated_at=NOW() WHERE nc_id=?")->execute([$id]);
        $db->prepare("UPDATE ia_check_item SET nc_id=NULL WHERE nc_id=?")->execute([$id]);
        foreach (['IA_NC_REPLY', 'IA_NC_VERIFY', 'IA_NC_DUE'] as $t) ia_nc_close_notice($db, $id, $t);
        ia_nc_log_add($db, $id, 'deleted', 'delete', $uid, $uname, '刪除');
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); jerr('刪除失敗：' . $e->getMessage(), 500); }
    jout(['deleted' => true]);
}

case 'nc_resend': {
    iaReqAudit($perms);
    $id = (int)($_POST['nc_id'] ?? 0);
    $st = $db->prepare("SELECT * FROM ia_nc WHERE nc_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$id]); $n = $st->fetch(PDO::FETCH_ASSOC);
    if (!$n) jerr('找不到這張不符合通知單', 404);
    if ($n['stage'] === 'closed') jerr('已結案的單不需再通知');
    $eid = ia_notify_nc_issued($db, $n, $uid);
    jout(['sent' => (bool)$eid]);
}

/* ============================ IA 單佐證附件 ============================
   2026-09-21 使用者要求：改善（段二）與稽核組長驗證（段三）都要能上傳佐證，
   同批把段一（稽核員的不合格事實）也一起開放——最常要附照片的其實是那一段。
   能不能傳一律用該段的既有權限（ia_nc_stage_perm）判定，不另外發明一套：
   能填那一段的人才能在那一段附檔案，結案後三段都不能再動。
   ---------------------------------------------------------------------- */
case 'nc_attach_upload': {
    $id  = (int)($_POST['nc_id'] ?? 0);
    $sec = trim((string)($_POST['section'] ?? ''));
    if (!ia_attach_section_ok($sec)) jerr('附件段別不正確');
    $st = $db->prepare("SELECT * FROM ia_nc WHERE nc_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$id]); $n = $st->fetch(PDO::FETCH_ASSOC);
    if (!$n) jerr('找不到這張不符合通知單', 404);
    $sp = ia_nc_stage_perm($db, $n, $perms, $uid);
    if (empty($sp[$sec])) jerr('您沒有在「' . IA_ATTACH_SECTIONS[$sec] . '」上傳附件的權限（或本單已結案）', 403);
    if (empty($_FILES['file'])) jerr('沒有收到檔案');
    try {
        $attId = ia_attach_add($db, 'nc', $id, $sec, $_FILES['file'], $uid, $uname,
                               (string)($_POST['note'] ?? ''));
    } catch (Throwable $e) { jerr($e->getMessage()); }
    ia_nc_log_add($db, $id, (string)$n['stage'], 'attach', $uid, $uname,
                  IA_ATTACH_SECTIONS[$sec] . ' 上傳附件：' . mb_substr((string)$_FILES['file']['name'], 0, 120));
    jout(['att_id' => $attId, 'attach' => ia_attach_rows($db, 'nc', $id)]);
}

case 'nc_attach_del': {
    $attId = (int)($_POST['att_id'] ?? 0);
    $a = ia_attach_one($db, $attId);
    if (!$a || (string)$a['ref_type'] !== 'nc') jerr('找不到這個附件', 404);
    $id = (int)$a['ref_id'];
    $st = $db->prepare("SELECT * FROM ia_nc WHERE nc_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$id]); $n = $st->fetch(PDO::FETCH_ASSOC);
    if (!$n) jerr('找不到這張不符合通知單', 404);
    $sec = ia_attach_section_ok((string)$a['section']) ? (string)$a['section'] : 'sec1';
    $sp  = ia_nc_stage_perm($db, $n, $perms, $uid);
    if (empty($sp[$sec])) jerr('您沒有刪除這一段附件的權限（或本單已結案）', 403);
    ia_attach_del($db, $attId);
    ia_nc_log_add($db, $id, (string)$n['stage'], 'attach_del', $uid, $uname,
                  IA_ATTACH_SECTIONS[$sec] . ' 刪除附件：' . mb_substr((string)$a['orig_name'], 0, 120));
    jout(['attach' => ia_attach_rows($db, 'nc', $id)]);
}

/** 下載／預覽。看得到這張單的人就下載得到（附件是這張單的一部分） */
case 'nc_attach_get': {
    $a = ia_attach_one($db, (int)($_GET['att_id'] ?? 0));
    if (!$a || (string)$a['ref_type'] !== 'nc') { http_response_code(404); exit('not found'); }
    $st = $db->prepare("SELECT * FROM ia_nc WHERE nc_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([(int)$a['ref_id']]); $n = $st->fetch(PDO::FETCH_ASSOC);
    if (!$n) { http_response_code(404); exit('not found'); }
    $sp = ia_nc_stage_perm($db, $n, $perms, $uid);
    if (!$sp['view']) { http_response_code(403); exit('forbidden'); }
    if (!is_file($a['fs_path'])) { http_response_code(404); exit('檔案已不在附件資料夾'); }
    require_once $document_root . '/EGsystem/src/common/attach_lib.php';
    header_remove('Content-Type');
    $ext = strtolower((string)pathinfo($a['fs_path'], PATHINFO_EXTENSION));
    $mime = ['pdf'=>'application/pdf','png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg',
             'gif'=>'image/gif','bmp'=>'image/bmp','webp'=>'image/webp','txt'=>'text/plain; charset=utf-8'];
    header('Content-Type: ' . ($mime[$ext] ?? 'application/octet-stream'));
    header('Content-Length: ' . (string)filesize($a['fs_path']));
    eg_attach_send_disposition((string)($a['orig_name'] ?: $a['file_name']));
    readfile($a['fs_path']);
    exit;
}

/* ============================ 資料稽核 → 不符合通知單 ============================
   使用者交辦（2026-09-21）：資料稽核查得出「無報價單／出貨後才開立訂單」這類缺失，
   但那份結果沒辦法直接變成 IA 單，只能用眼睛看完再到內稽這邊從頭手打，所以一直開不出單。
   這幾支就是把那條路接起來：資料稽核那一列按下去 → 欄位全部自動帶好 → 開單。
   ------------------------------------------------------------------------------ */

/** 開單前要的東西：檢核項目清單、每個項目推導出的表單/單位/條文、已經開過的單 */
case 'dqa_prefill': {
    iaReqAudit($perms);
    $codes = array_keys(dqa_trace_items());
    // order_ids 一律優先吃 POST：一次稽核有一兩千張訂單，走 GET 查詢字串會被 Apache 以 414 擋下
    $oids  = iaOrderIds();
    jout([
        'items'    => dqa_trace_items(),
        'bundles'  => ia_dqa_item_bundles($db, $codes),
        'existing' => ia_dqa_existing($db, $oids),
        'units'    => ia_audit_units($db),
        'nc_types' => IA_NC_TYPES,
        'today'    => $today,
    ]);
}

/** 只問「這幾張訂單開過哪些單」（重畫清單時用，不必再算一次 bundles） */
case 'dqa_existing': {
    iaReqAudit($perms);
    jout(['existing' => ia_dqa_existing($db, iaOrderIds())]);
}

/** 檢核項目 → AS 文件 對照（管理員維護；決定開單時帶哪個受稽單位與違反條文） */
case 'dqa_map_get': {
    iaReqAdmin($perms);
    jout([
        'items'   => dqa_trace_items(),
        'map'     => ia_dqa_item_doc_map($db),
        'bundles' => ia_dqa_item_bundles($db, array_keys(dqa_trace_items())),
        'docs'    => eg_asdoc_list($db),
        'scope'   => dqa_scope_docs_info($db, 'trace'),
    ]);
}

case 'dqa_map_save': {
    iaReqAdmin($perms);
    $raw = json_decode((string)($_POST['map'] ?? '[]'), true);
    if (!is_array($raw)) jerr('對照內容格式不正確');
    $valid = dqa_trace_items();
    $in = [];
    foreach ($raw as $k => $v) {
        $k = trim((string)$k);
        if (!isset($valid[$k])) continue;          // 只收真的存在的檢核項目（鐵律8）
        $in[$k] = (int)$v;
    }
    $saved = ia_dqa_item_doc_save($db, $in, $uname);
    jout(['map' => $saved, 'bundles' => ia_dqa_item_bundles($db, array_keys($valid))]);
}

/** 由資料稽核的一筆缺失組出「不合格事實」的預設文字（訂單身分一律後端自己查） */
case 'dqa_fact': {
    iaReqAudit($perms);
    $ord = ia_dqa_order_head($db, (int)($_GET['order_id'] ?? 0));
    if (!$ord) jerr('找不到這張訂單', 404);
    $code  = trim((string)($_GET['code'] ?? ''));
    $items = dqa_trace_items();
    jout(['fact' => ia_dqa_fact_text($ord, (string)($items[$code][0] ?? $code),
                                     (string)($_GET['detail'] ?? '')),
          'order' => $ord]);
}

/* ============================ 稽核報告表 2-GM-06-08 ============================ */
case 'report_get': {
    iaReqView($perms);
    $year = (int)($_GET['year'] ?? substr($today, 0, 4));
    $st = $db->prepare("SELECT * FROM ia_report WHERE year=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$year]);
    $rep = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    $data = ia_report_data($db, $year);          // 缺點數與缺點記錄一律即時算，不存快照
    jout(['year' => $year, 'report' => $rep, 'rows' => $data['rows'], 'records' => $data['records']]);
}

case 'report_save': {
    iaReqAdmin($perms);
    $year = (int)($_POST['year'] ?? 0);
    if ($year < 2000 || $year > 2200) jerr('年度不正確');
    $note = trim((string)($_POST['extra_note'] ?? ''));
    $st = $db->prepare("SELECT report_id FROM ia_report WHERE year=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$year]);
    $rid = (int)($st->fetchColumn() ?: 0);
    if ($rid) {
        $db->prepare("UPDATE ia_report SET extra_note=?, updated_at=NOW() WHERE report_id=?")
           ->execute([$note ?: null, $rid]);
        // 製表人可事後修改（2026-09-14）
        $q = $db->prepare("SELECT maker_date FROM ia_report WHERE report_id=?"); $q->execute([$rid]);
        if (($mk = iaMakerFromPost($db, (string)($q->fetchColumn() ?: ''))) !== null) {
            $db->prepare("UPDATE ia_report SET maker_id=?, maker_name=?, maker_date=? WHERE report_id=?")
               ->execute([$mk['id'], $mk['name'], $mk['date'], $rid]);
        }
    } else {
        $mkNew = iaMakerFromPost($db, $today) ?: ['id' => $uid, 'name' => $uname, 'date' => $today];
        $db->prepare("INSERT INTO ia_report (year, extra_note, status, maker_id, maker_name, maker_date,
                          created_by, created_at, updated_at) VALUES (?,?, 'draft', ?,?,?,?, NOW(), NOW())")
           ->execute([$year, $note ?: null, $mkNew['id'], $mkNew['name'], $mkNew['date'], $uid]);
        $rid = (int)$db->lastInsertId();
    }
    // 預定完成改善時間是存在 ia_case_dept.improve_due（那才是「受稽單位」層級的欄位）
    $dues = json_decode((string)($_POST['dues'] ?? '[]'), true);
    if (is_array($dues) && $dues) {
        $upd = $db->prepare("UPDATE ia_case_dept cd JOIN ia_case c ON c.case_id=cd.case_id
                             SET cd.improve_due=? WHERE c.year=? AND cd.dept_name=?");
        foreach ($dues as $d) {
            $dn = trim((string)($d['dept_name'] ?? ''));
            if ($dn === '') continue;
            $upd->execute([iaDate($d['improve_due'] ?? ''), $year, $dn]);
        }
    }
    jout(['report_id' => $rid]);
}

case 'report_delete': {
    // 2026-09-14 使用者要求：稽核內建立完的單據，管理員一律要刪得掉。
    // 報告表上的缺點數是由不符合通知單即時算的，這裡刪掉的只有這張表本身（補充文字＋製表／核准）。
    iaReqAdmin($perms);
    $year = (int)($_POST['year'] ?? 0);
    if ($year < 2000 || $year > 2200) jerr('年度不正確');
    $st = $db->prepare("SELECT report_id FROM ia_report WHERE year=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$year]);
    $rid = (int)($st->fetchColumn() ?: 0);
    if (!$rid) jerr('這個年度還沒有稽核報告表', 404);
    $db->prepare("UPDATE ia_report SET is_deleted=1, updated_at=NOW() WHERE report_id=?")->execute([$rid]);
    jout(['deleted' => true]);
}

case 'report_approve': {
    iaReqAdmin($perms);
    $year = (int)($_POST['year'] ?? 0);
    $d = iaDate($_POST['biz_date'] ?? '') ?: $today;
    $st = $db->prepare("SELECT report_id FROM ia_report WHERE year=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$year]);
    $rid = (int)($st->fetchColumn() ?: 0);
    if (!$rid) jerr('請先儲存稽核報告表');
    // 核准欄的人同樣依「設定→列印簽章→核准格」解析，與列印版一致（2026-09-16）
    $st2 = $db->prepare("SELECT maker_id, maker_name FROM ia_report WHERE report_id=?");
    $st2->execute([$rid]); $rr = $st2->fetch(PDO::FETCH_ASSOC) ?: [];
    $ap = ia_sign_slot_person($db, 'approve',
            ['leader_id' => 0, 'leader_name' => '', 'maker_id' => (int)($rr['maker_id'] ?? 0),
             'maker_name' => (string)($rr['maker_name'] ?? ''), 'biz_date' => $d],
            ['id' => $uid, 'name' => $uname]);
    $db->prepare("UPDATE ia_report SET status='approved', approver_id=?, approver_name=?, approver_date=?, updated_at=NOW()
                   WHERE report_id=?")->execute([$ap['id'] ?: null, $ap['name'] ?: null, $d, $rid]);
    jout(['saved' => true, 'approver' => $ap['name']]);
}

/* 稽核報告表「送出」（2026-09-17 使用者要求取代核准）：
   送出後自動通知「管理員設定好的那些部門的那些職位」的人。
   沒設定通知對象也照樣送得出去，只是回報通知 0 人——不要因為沒設定就把流程擋住。 */
case 'report_submit': {
    iaReqAdmin($perms);
    $year = (int)($_POST['year'] ?? 0);
    $d = iaDate($_POST['biz_date'] ?? '') ?: $today;
    if (($gt = ia_flow_gate($db, $year, 'report')) !== '') jerr($gt);
    /* AS稽核查檢表還沒建立就不給送出（2026-09-21 使用者要求）：
       稽核報告表是整個年度稽核的結案文件，AS 查檢表都還沒做就送出，報告表是空的。 */
    $asCnt = 0;
    try {
        $q = $db->prepare("SELECT COUNT(*) FROM ia_check
                            WHERE year=? AND kind='as' AND COALESCE(is_deleted,0)=0");
        $q->execute([$year]);
        $asCnt = (int)$q->fetchColumn();
    } catch (Throwable $e) { $asCnt = 1; }   // 查不到就不擋，不要因為查詢失敗把流程卡死
    if ($asCnt === 0)
        jerr($year . ' 年度還沒有建立「AS稽核查檢表」，不可以送出稽核報告表——'
             . '請先到「查檢表」分頁建立 AS稽核查檢表並完成判定。');
    try {
        $r = ia_report_submit($db, $year, $d, $uid, $uname);
    } catch (Throwable $e) { jerr($e->getMessage()); }
    jout($r);
}

/* 通知對象設定：一條是「部門 × 職位」，兩個都空的列後端一律丟掉（否則等於全公司廣播） */
case 'report_notify_get': {
    iaReqView($perms);
    $rules = ia_report_notify_rules($db);
    jout(['rules' => $rules, 'preview' => array_values(ia_report_notify_users($db, $rules))]);
}
case 'report_notify_save': {
    iaReqAdmin($perms);
    $rules = json_decode((string)($_POST['rules'] ?? '[]'), true);
    if (!is_array($rules)) jerr('格式錯誤');
    $n = ia_report_notify_save($db, $rules, $uname);
    jout(['saved' => true, 'count' => $n, 'preview' => array_values(ia_report_notify_users($db))]);
}
/* 通知對象的即時試算（還沒存就看得到會通知到誰；設定跳窗每改一次就重算一次） */
case 'report_notify_preview': {
    iaReqView($perms);
    $rules = json_decode((string)($_GET['rules'] ?? $_POST['rules'] ?? '[]'), true);
    if (!is_array($rules)) $rules = [];
    jout(['preview' => array_values(ia_report_notify_users($db, $rules))]);
}

/* 管理員補舊年度：年度選單只列「有資料的年度＋今年明年」，要補更舊的資料得先把年度加進來 */
case 'year_add': {
    iaReqAdmin($perms);
    $y = (int)($_POST['year'] ?? 0);
    try { $r = ia_extra_year_add($db, $y, $uname); }
    catch (Throwable $e) { jerr($e->getMessage()); }
    jout(['years' => ia_year_options($db), 'added' => $r['added']]);
}
case 'year_del': {
    iaReqAdmin($perms);
    $y = (int)($_POST['year'] ?? 0);
    // 已經有資料的年度不給移除（移掉會變成有資料卻選不到）
    $st = $db->prepare("SELECT (SELECT COUNT(*) FROM ia_plan WHERE year=? AND COALESCE(is_deleted,0)=0)
                             + (SELECT COUNT(*) FROM ia_case WHERE year=? AND COALESCE(is_deleted,0)=0)
                             + (SELECT COUNT(*) FROM ia_check WHERE year=? AND COALESCE(is_deleted,0)=0)
                             + (SELECT COUNT(*) FROM ia_nc WHERE year=? AND COALESCE(is_deleted,0)=0)
                             + (SELECT COUNT(*) FROM ia_report WHERE year=? AND COALESCE(is_deleted,0)=0)");
    $st->execute([$y, $y, $y, $y, $y]);
    if ((int)$st->fetchColumn() > 0) jerr('這個年度已經有內稽資料，不可以從選單移除');
    ia_extra_year_del($db, $y, $uname);
    jout(['years' => ia_year_options($db)]);
}

/* ============================ 會議紀錄串接（不重複建立，走既有模組） ============================ */
case 'meeting_create': {
    iaReqAdmin($perms);
    /* meeting_attendee.alt_posts（兼任職務顯示欄）由會議模組的 ensure 建立＝唯一實作。
       **一定要在 beginTransaction 之前呼叫**：裡面是 DDL，在交易中執行會造成隱式 commit。 */
    require_once $document_root . '/EGsystem/src/common/meeting_lib.php';
    meeting_ensure_schema($db);
    $cid  = (int)($_POST['case_id'] ?? 0);
    $kind = (string)($_POST['kind'] ?? '');           // pre=事前會議 / end=結束會議
    if (!in_array($kind, ['pre', 'end'], true)) jerr('會議種類不正確');
    $st = $db->prepare("SELECT * FROM ia_case WHERE case_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$cid]); $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) jerr('找不到這張稽核通知單', 404);
    $col = $kind === 'pre' ? 'pre_meeting_id' : 'end_meeting_id';
    if (($gt = ia_flow_gate($db, (int)$c['year'], $kind === 'pre' ? 'meet_pre' : 'meet_end')) !== '') jerr($gt);
    if ((int)($c[$col] ?? 0)) {
        // 已建過就直接回傳既有的，不重複建立（點開即刷新鐵則：同一顆按鈕按兩次不該長出兩筆會議）
        $q = $db->prepare("SELECT meeting_id FROM meeting_record WHERE meeting_id=?");
        $q->execute([(int)$c[$col]]);
        if ($q->fetchColumn()) jout(['meeting_id' => (int)$c[$col], 'existed' => true]);
    }

    $set = ia_settings($db);
    $year = (int)$c['year'];
    $subject = $kind === 'pre'
        ? (trim((string)$set['ia_meeting_pre_subject']) ?: ($year . '年度 內稽事前會議'))
        : (trim((string)$set['ia_meeting_end_subject']) ?: ($year . '年度 內稽結束會議'));
    // 主題不附稽核件號（2026-09-17 使用者要求）：紙本會議紀錄的主題就只有主題，
    // 要對回是哪一場稽核，通知單上本來就有「開啟會議紀錄」的連結。

    /* 日期／時間／地點一律取通知單上設定的值（建立後在會議紀錄不可修改，通知與實際才不會不符）。
       通知單上沒設就不給建，請先回通知單補齊再建立。 */
    [$mdate, $stime, $etime, $place] = ia_case_meet_fields($c, $kind);
    if ($kind === 'pre' && !$mdate) {
        // 事前會議欄位上線前建立的舊通知單：沿用舊作法（日期＝通知日期、不帶時間地點；該會議不鎖定）
        $mdate = $c['notify_date'] ?: $c['audit_from'] ?: $today;
    } elseif (!$mdate || !$stime || !$place) {
        jerr(($kind === 'pre' ? '事前會議' : '結束會議') . '的日期、開始時間與地點還沒設定，請先在通知單補齊並儲存');
    }

    /* 主席固定＝稽核組長、出席人員一律走共用的 ia_meeting_attendees_apply()
       （建立會議與「依目前小組重新帶入」共用同一份規則＝鐵律4）。 */
    $team  = ia_team_get($db, $year);
    $chair = ia_meeting_chair($db, $c, $team, $uid, $uname);

    $db->beginTransaction();
    try {
        $db->prepare("INSERT INTO meeting_record (subject, meeting_date, start_time, end_time, location,
                          chair_user_id, chair_name, recorder_user_id, recorder_name, status,
                          created_at, created_by, created_by_name)
                      VALUES (?,?,?,?,?,?,?,?,?, 'draft', NOW(), ?, ?)")
           ->execute([$subject, $mdate, $stime, $etime, $place,
                      $chair['id'], $chair['name'], $uid, $uname, $uid, $uname]);
        $mid = (int)$db->lastInsertId();

        $r = ia_meeting_attendees_apply($db, $mid, $cid, $team, $chair, $mdate);

        $db->prepare("UPDATE ia_case SET `$col`=?, updated_at=NOW() WHERE case_id=?")->execute([$mid, $cid]);
        $db->commit();
        jout(['meeting_id' => $mid, 'existed' => false, 'attendees' => $r['count'],
              'from_team' => $r['from_team'], 'shifted' => $r['shifted'], 'dropped' => $r['dropped'],
              'meeting_date' => $mdate]);
    } catch (Throwable $e) { $db->rollBack(); jerr('建立會議紀錄失敗：' . $e->getMessage(), 500); }
}

/* 依目前的稽核小組「重新帶入與會人員」（2026-09-17 使用者要求）：
   會議建立之後才改小組時，原本只能「解除連結→再建一次」，會多出一筆用不到的會議紀錄。
   這裡只重寫 meeting_attendee，**不動會議本身**（主題／日期／地點／會議要項都保留），
   已經簽到的人保留簽到狀態；被移出名單而且簽到過的人會回報給前端講明。 */
case 'meeting_sync_att': {
    iaReqAdmin($perms);
    /* meeting_attendee.alt_posts（兼任職務顯示欄）由會議模組的 ensure 建立＝唯一實作。
       **一定要在 beginTransaction 之前呼叫**：裡面是 DDL，在交易中執行會造成隱式 commit。 */
    require_once $document_root . '/EGsystem/src/common/meeting_lib.php';
    meeting_ensure_schema($db);
    $cid  = (int)($_POST['case_id'] ?? 0);
    $kind = (string)($_POST['kind'] ?? '');
    if (!in_array($kind, ['pre', 'end'], true)) jerr('會議種類不正確');
    $st = $db->prepare("SELECT * FROM ia_case WHERE case_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$cid]); $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) jerr('找不到這張稽核通知單', 404);
    $col = $kind === 'pre' ? 'pre_meeting_id' : 'end_meeting_id';
    $mid = (int)($c[$col] ?? 0);
    if (!$mid) jerr('這張通知單還沒有連結會議紀錄');
    $mq = $db->prepare("SELECT meeting_id, meeting_date, status FROM meeting_record WHERE meeting_id=?");
    $mq->execute([$mid]); $m = $mq->fetch(PDO::FETCH_ASSOC);
    if (!$m) jerr('找不到該筆會議紀錄，請先解除連結');
    // 已送簽核／已完成的會議不給改名單（那是已經在跑簽核的正式文件）
    if (!in_array((string)$m['status'], ['draft', 'rejected'], true)) {
        jerr('這筆會議紀錄已經送出簽核（狀態：' . $m['status'] . '），出席名單已鎖定，無法重新帶入');
    }

    $year  = (int)$c['year'];
    $team  = ia_team_get($db, $year);
    $chair = ia_meeting_chair($db, $c, $team, $uid, $uname);
    $mdate = (string)$m['meeting_date'] ?: $today;

    $db->beginTransaction();
    try {
        $r = ia_meeting_attendees_apply($db, $mid, $cid, $team, $chair, $mdate);
        $db->prepare("UPDATE meeting_record SET chair_user_id=?, chair_name=?, updated_at=NOW() WHERE meeting_id=?")
           ->execute([$chair['id'], $chair['name'], $mid]);
        $db->commit();
        jout(['meeting_id' => $mid, 'attendees' => $r['count'], 'from_team' => $r['from_team'],
              'shifted' => $r['shifted'], 'dropped' => $r['dropped'], 'removed' => $r['removed'],
              'meeting_date' => $mdate]);
    } catch (Throwable $e) { $db->rollBack(); jerr('重新帶入與會人員失敗：' . $e->getMessage(), 500); }
}

case 'meeting_link': {
    // 改綁到既有的會議紀錄（使用者自己先建好的情況）
    iaReqAdmin($perms);
    $cid  = (int)($_POST['case_id'] ?? 0);
    $kind = (string)($_POST['kind'] ?? '');
    if (!in_array($kind, ['pre', 'end'], true)) jerr('會議種類不正確');
    $mid = iaInt($_POST['meeting_id'] ?? '');
    if ($mid) {
        $q = $db->prepare("SELECT 1 FROM meeting_record WHERE meeting_id=?"); $q->execute([$mid]);
        if (!$q->fetchColumn()) jerr('找不到這筆會議紀錄');
    }
    $col = $kind === 'pre' ? 'pre_meeting_id' : 'end_meeting_id';
    $db->prepare("UPDATE ia_case SET `$col`=?, updated_at=NOW() WHERE case_id=?")->execute([$mid, $cid]);
    jout(['saved' => true]);
}

case 'meeting_options': {
    iaReqView($perms);
    $year = (int)($_GET['year'] ?? substr($today, 0, 4));
    try {
        $st = $db->prepare("SELECT meeting_id, subject, meeting_date, status FROM meeting_record
                             WHERE YEAR(meeting_date)=? ORDER BY meeting_date DESC, meeting_id DESC LIMIT 200");
        $st->execute([$year]);
        jout(['rows' => $st->fetchAll(PDO::FETCH_ASSOC)]);
    } catch (Throwable $e) { jout(['rows' => []]); }
}

/* ============================ 列印中繼資料 ============================ */
case 'print_meta': {
    // 讀取不卡管理員（ai-rules/18 鐵則9：卡了一般人列印永遠拿不到圖章模板）
    $key = (string)($_GET['key'] ?? '');
    if (!isset(IA_ASDOC_MODULES[$key])) jerr('表單代碼不正確');
    $biz = iaDate($_GET['biz_date'] ?? '');
    $mod = IA_ASDOC_MODULES[$key];
    $doc = eg_asdoc_get($db, $mod['module']);
    $docId = (int)($doc['id'] ?? 0);
    // 版次依業務日期回推（ai-rules/16 第三之四節），不是一律印現在最新版
    $docNo = $docId ? eg_asdoc_no_asof_id($db, $docId, $biz) : $mod['fallback'];

    $set = ia_settings($db);
    $tpl = ia_stamp_template($db);          // 含 schema，前端 eg_stamp.js 要吃它才畫得出模板章
    $ctx = ['leader_id' => iaInt($_GET['leader_id'] ?? ''), 'leader_name' => (string)($_GET['leader_name'] ?? ''),
            'maker_id'  => iaInt($_GET['maker_id'] ?? ''),  'maker_name'  => (string)($_GET['maker_name'] ?? ''),
            'biz_date'  => $biz ?: $today];
    jout([
        'doc_no'    => $docNo,
        'doc_name'  => $doc['doc_name'] ?? $mod['label'],
        'company'   => eg_company_full_name($db),
        'stamp_tpl' => $tpl,
        'sign_approve' => ia_sign_person($db, (string)$set['ia_sign_approve'], $ctx),
        'sign_review'  => ia_sign_person($db, (string)$set['ia_sign_review'],  $ctx),
    ]);
}

/* 列印紀錄不在這裡自己寫一支：一律走共用的 EGPrintLog.record() → PrintSignLog_API，
   來源代碼 'internal_audit' 已登錄在 print_log_lib.php 的 eg_print_sources()（ai-rules/23）。
   兩條寫入路徑＝同一次列印可能記兩筆，故刻意不留。 */

/* ============================ 儀表板（首頁分頁用） ============================ */
case 'dashboard': {
    iaReqView($perms);
    $year = (int)($_GET['year'] ?? substr($today, 0, 4));
    $out  = ['year' => $year];
    try {
        $q = $db->prepare("SELECT COUNT(*) FROM ia_case WHERE year=? AND COALESCE(is_deleted,0)=0");
        $q->execute([$year]); $out['case_cnt'] = (int)$q->fetchColumn();
        $q = $db->prepare("SELECT COUNT(*) FROM ia_case WHERE year=? AND COALESCE(is_deleted,0)=0 AND executed=1");
        $q->execute([$year]); $out['case_done'] = (int)$q->fetchColumn();
        $q = $db->prepare("SELECT COUNT(*) FROM ia_check WHERE year=? AND COALESCE(is_deleted,0)=0");
        $q->execute([$year]); $out['check_cnt'] = (int)$q->fetchColumn();
        $q = $db->prepare("SELECT stage, COUNT(*) c FROM ia_nc WHERE year=? AND COALESCE(is_deleted,0)=0 GROUP BY stage");
        $q->execute([$year]);
        $byStage = array_fill_keys(array_keys(IA_NC_STAGES), 0);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $byStage[(string)$r['stage']] = (int)$r['c'];
        $out['nc_by_stage'] = $byStage;
        $q = $db->prepare("SELECT nc_type, COUNT(*) c FROM ia_nc WHERE year=? AND COALESCE(is_deleted,0)=0 GROUP BY nc_type");
        $q->execute([$year]);
        $byType = array_fill_keys(array_keys(IA_NC_TYPES), 0);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($byType[(string)$r['nc_type']])) $byType[(string)$r['nc_type']] = (int)$r['c'];
        }
        $out['nc_by_type'] = $byType;
        $q = $db->prepare("SELECT COUNT(*) FROM ia_nc WHERE year=? AND COALESCE(is_deleted,0)=0
                            AND stage<>'closed' AND due_date IS NOT NULL AND due_date < ?");
        $q->execute([$year, $today]); $out['nc_overdue'] = (int)$q->fetchColumn();
        $q = $db->prepare("SELECT nc_id, nc_no, dept_name, due_date, stage FROM ia_nc
                            WHERE year=? AND COALESCE(is_deleted,0)=0 AND stage<>'closed' AND due_date IS NOT NULL
                            ORDER BY due_date LIMIT 10");
        $q->execute([$year]); $out['nc_soon'] = $q->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
    $plan = ia_plan_get($db, $year);
    $out['has_plan'] = (bool)$plan;
    if ($plan) {
        $planned = count($plan['cells']); $actual = 0;
        foreach ($plan['cells'] as $k => $v) { if (isset($plan['actual'][$k])) $actual++; }
        $out['plan_planned'] = $planned;
        $out['plan_actual']  = $actual;
        $out['plan_extra']   = max(0, count($plan['actual']) - $actual);   // 沒排卻做了的
    }
    jout($out);
}


/* ============================ 年度單據點檢表 ============================ */
/* 「這一年該有的單據建齊了沒、結案了沒、還缺什麼」——判定全部在共用庫 ia_year_checklist()，
   這裡不再算第二份（鐵律4）。純讀取，檢閱權即可。 */
case 'year_checklist': {
    iaReqView($perms);
    $year = (int)($_GET['year'] ?? substr($today, 0, 4));
    try { jout(ia_year_checklist($db, $year)); }
    catch (Throwable $e) { jerr('點檢表計算失敗：' . $e->getMessage()); }
}

/* ============================ 受稽單位群組 ============================ */
case 'unit_list': {
    iaReqView($perms);
    jout(['units' => ia_audit_units($db), 'kinds' => IA_QUALIFY_KINDS]);
}

case 'unit_save': {
    iaReqAdmin($perms);
    $unitId  = (int)($_POST['unit_id'] ?? 0);
    $name    = trim((string)($_POST['unit_name'] ?? ''));
    $mainId  = (int)($_POST['main_dept_id'] ?? 0);
    $deptIds = json_decode((string)($_POST['dept_ids'] ?? '[]'), true);
    if (!is_array($deptIds)) $deptIds = [];
    $deptIds = array_values(array_unique(array_filter(array_map('intval', $deptIds))));
    if (!$mainId && $deptIds) $mainId = $deptIds[0];
    // 前端擋一次、後端同規則再擋一次（鐵律8）
    $err = ia_unit_validate($db, $unitId, $name, $mainId, $deptIds);
    if ($err !== '') jerr($err);

    $db->beginTransaction();
    try {
        if ($unitId) {
            $db->prepare("UPDATE ia_audit_unit SET unit_name=?, main_dept_id=?, is_active=1,
                              updated_at=NOW(), updated_by=? WHERE unit_id=?")
               ->execute([$name, $mainId, $uname, $unitId]);
        } else {
            $db->prepare("INSERT INTO ia_audit_unit (unit_name, main_dept_id, sort_order, is_active, updated_at, updated_by)
                          VALUES (?,?,(SELECT COALESCE(MAX(s.sort_order),0)+10 FROM (SELECT sort_order FROM ia_audit_unit) s),1,NOW(),?)")
               ->execute([$name, $mainId, $uname]);
            $unitId = (int)$db->lastInsertId();
        }
        $db->prepare("DELETE FROM ia_audit_unit_dept WHERE unit_id=?")->execute([$unitId]);
        $ins = $db->prepare("INSERT INTO ia_audit_unit_dept (unit_id, dept_id) VALUES (?,?)");
        foreach ($deptIds as $d) $ins->execute([$unitId, $d]);
        // 已建立的計畫表／通知單上，原本各自成欄的成員部門要併回代表部門，否則畫面會出現重複的欄
        $db->prepare("UPDATE ia_plan_dept SET dept_id=?, dept_name=? WHERE dept_id IN
                      (SELECT dept_id FROM ia_audit_unit_dept WHERE unit_id=?) AND dept_id<>?")
           ->execute([$mainId, $name, $unitId, $mainId]);
        $db->prepare("UPDATE ia_plan_dept SET dept_name=? WHERE dept_id=?")->execute([$name, $mainId]);
        $db->commit();
        jout(['unit_id' => $unitId]);
    } catch (Throwable $e) {
        $db->rollBack();
        // 同一個計畫表裡兩個成員部門都被列成欄時，併欄會撞 UNIQUE(plan_id,dept_id)
        if (strpos($e->getMessage(), '1062') !== false || stripos($e->getMessage(), 'Duplicate') !== false) {
            jerr('有年度計畫表同時列了這個群組裡的兩個以上部門當欄位，請先到該年度計畫表的「受稽單位」把多餘的欄取消勾選，再建立群組');
        }
        jerr('儲存失敗：' . $e->getMessage(), 500);
    }
}

case 'unit_delete': {
    iaReqAdmin($perms);
    $unitId = (int)($_POST['unit_id'] ?? 0);
    $db->beginTransaction();
    try {
        // 解散群組：成員部門各自變回獨立的受稽單位，既有資料仍掛在代表部門上不動
        $db->prepare("DELETE FROM ia_audit_unit_dept WHERE unit_id=?")->execute([$unitId]);
        $db->prepare("DELETE FROM ia_audit_unit WHERE unit_id=?")->execute([$unitId]);
        $db->commit();
        jout(['deleted' => true]);
    } catch (Throwable $e) { $db->rollBack(); jerr('刪除失敗：' . $e->getMessage(), 500); }
}

/* ============================ 稽核員／陪檢員資格名單 ============================ */
case 'qualify_get': {
    iaReqView($perms);
    // jobs＝可以挑的「部門＋職稱」一列一個（職位規則：該職務上的人都有資格）
    // users＝「職位＋指定人員」規則（可帶任期）；posts＝指定人員時可以挑的職務清單
    $map = ia_qualify_map($db);
    $sel = [];
    foreach ($map as $ks) foreach ($ks as $k) $sel[$k] = 1;
    $posts = [];
    try {
        // 指定人員通常是「代理某位請假／離職的人」，所以候選要含**當時在職、現已離職**的人；
        // 沒有單據日期可依，這裡用今天＋近三年當範圍，一律走共用的 asof 清單（ai-rules/22）
        $seen = [];
        foreach ([$today, substr($today, 0, 4) . '-01-01',
                  ((int)substr($today, 0, 4) - 1) . '-07-01',
                  ((int)substr($today, 0, 4) - 2) . '-07-01'] as $d) {
            foreach (eg_people_posts_asof($db, [], $d) as $p) {
                $k = ia_post_key((int)$p['id'], $p['dept_id'], $p['position_id']);
                if (isset($seen[$k])) continue;
                $seen[$k] = 1;
                $p['post_key3'] = $k;
                $posts[] = $p;
            }
        }
        usort($posts, fn($a, $b) => [$a['dept_sort'], (int)$a['dept_id'], $a['position_sort'], $a['user_cname']]
                                <=> [$b['dept_sort'], (int)$b['dept_id'], $b['position_sort'], $b['user_cname']]);
    } catch (Throwable $e) {}
    // AS 文件負責人自動具備稽核員資格（期間＝as_document_management 的任期設定）——唯讀顯示用
    $asTerms = [];
    try {
        require_once __DIR__ . '/../common/asdoc_editor_lib.php';
        $asTerms = eg_asdoc_editor_terms($db);
    } catch (Throwable $e) {}
    jout(['kinds' => IA_QUALIFY_KINDS, 'map' => $map, 'jobs' => ia_job_options($db, array_keys($sel)),
          'users' => ia_qualify_users($db), 'posts' => $posts, 'as_terms' => $asTerms]);
}

case 'qualify_save': {
    iaReqAdmin($perms);
    $kind = (string)($_POST['kind'] ?? '');
    if (!isset(IA_QUALIFY_KINDS[$kind])) jerr('身分別不正確');
    // job_keys＝'deptId:posId'（現制）；post_keys/user_ids 是舊參數名，留著相容
    $ids = json_decode((string)($_POST['job_keys'] ?? $_POST['post_keys'] ?? $_POST['user_ids'] ?? '[]'), true);
    if (!is_array($ids)) jerr('格式錯誤');
    // user_rules：沒送＝這次不動指定人員那一段（與製表人同一套「有沒有送」的判別法）
    $userRules = null;
    if (array_key_exists('user_rules', $_POST)) {
        $userRules = json_decode((string)$_POST['user_rules'], true);
        if (!is_array($userRules)) jerr('指定人員格式錯誤');
    }
    $db->beginTransaction();
    $dropped = [];
    try {
        $dropped = ia_qualify_save($db, $kind, $ids, $uname, $userRules);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); jerr('儲存失敗：' . $e->getMessage(), 500); }
    // 存完讀回來確認（存不進去卻回成功，使用者只會一直重存）
    $back  = ia_qualify_map($db);
    $backU = ia_qualify_users($db);
    jout(['saved' => true, 'count' => count($back[$kind] ?? []),
          'user_count' => count($backU[$kind] ?? []), 'dropped' => count($dropped)]);
}

/* ============================ 稽核小組（年度） ============================ */
case 'team_get': {
    iaReqView($perms);
    $y = (int)($_GET['year'] ?? $_POST['year'] ?? substr($today, 0, 4));
    /* 基準日：使用者在畫面上改日期時會帶 base_date 進來「試算」（還沒存也看得到結果）；
       沒帶就用已存的設定值，再沒有才用系統推算值。候選人員、在職判定與部門職稱全部依它。 */
    $preview  = iaDate($_GET['base_date'] ?? $_POST['base_date'] ?? '');
    $saved    = ia_team_base_date($db, $y, true);            // 使用者設過的值（沒設＝空）
    $asof     = $preview ?: ia_team_base_date($db, $y);      // 實際採用的基準日
    $default  = ia_team_base_date($db, $y, false);
    // 挑成員的候選＝該年度**有稽核員或陪檢員資格**的職務（資格名單留空時就是全體）
    $cands = []; $seen = [];
    foreach (['auditor', 'escort'] as $k) {
        foreach (ia_qualified_posts($db, $k, $asof) as $p) {
            if (isset($seen[$p['post_key3']])) continue;
            $seen[$p['post_key3']] = 1;
            $cands[] = $p;
        }
    }
    usort($cands, fn($a, $b) => [$a['dept_sort'], (int)$a['dept_id'], $a['position_sort'], $a['user_cname']]
                            <=> [$b['dept_sort'], (int)$b['dept_id'], $b['position_sort'], $b['user_cname']]);
    jout(['year' => $y, 'asof' => $asof, 'roles' => IA_TEAM_ROLES,
          'base_date' => $saved,                 // 使用者設過的基準日（空＝沿用系統推算）
          'base_default' => $default,            // 系統推算值（過去年度＝該年年底／當年以後＝今天）
          'members' => ia_team_get($db, $y, $asof), 'candidates' => $cands,
          'years' => ia_team_years($db)]);
}

case 'team_save': {
    iaReqAdmin($perms);
    $y = (int)($_POST['year'] ?? 0);
    $ms = json_decode((string)($_POST['members'] ?? '[]'), true);
    if (!is_array($ms)) jerr('格式錯誤');
    // 基準日跟名單一起存（畫面上是同一張表單，分兩次存會出現「名單存了、日期沒存」）。
    // 有送這個欄位才動它：沒送＝舊呼叫端，不要把既有設定清掉（與製表人同一套判別法）。
    $bd = null;
    if (array_key_exists('base_date', $_POST)) {
        $raw = trim((string)$_POST['base_date']);
        if ($raw !== '' && !iaDate($raw)) jerr('基準日格式不正確');
        $bd = $raw;
    }
    $db->beginTransaction();
    try {
        if ($bd !== null) ia_team_set_base_date($db, $y, $bd, $uname);
        $n = ia_team_save($db, $y, $ms, $uname, (string)($bd ?? ''));
        $db->commit();
        jout(['saved' => true, 'count' => $n, 'members' => ia_team_get($db, $y),
              'base_date' => ia_team_base_date($db, $y, true), 'asof' => ia_team_base_date($db, $y)]);
    } catch (Throwable $e) { $db->rollBack(); jerr($e->getMessage()); }
}

case 'team_copy': {
    iaReqAdmin($perms);
    $from = (int)($_POST['from_year'] ?? 0);
    $to   = (int)($_POST['to_year'] ?? 0);
    if ($from === $to) jerr('來源年度與目標年度相同');
    $db->beginTransaction();
    try {
        list($n, $skipped) = ia_team_copy($db, $from, $to, $uname);
        $db->commit();
        jout(['saved' => true, 'count' => $n, 'skipped' => $skipped, 'members' => ia_team_get($db, $to)]);
    } catch (Throwable $e) { $db->rollBack(); jerr($e->getMessage()); }
}

/* 依業務日期回推的人員清單（ai-rules/22）——補歷史單據時要挑得到「當時在職、現已離職」的人，
   職稱也要是當時的職稱。前端在開單／改日期時呼叫，把 META.people／auditors／escorts 換成該日期版本。 */
case 'people_asof': {
    iaReqView($perms);
    $d = iaDate($_GET['date'] ?? $_POST['date'] ?? '') ?: $today;
    jout([
        'date'      => $d,
        'people'    => ia_annotate_posts($db, eg_people_list_asof($db, [], $d), $d),
        'auditors'  => ia_qualified_posts($db, 'auditor', $d),
        'escorts'   => ia_qualified_posts($db, 'escort',  $d),
        'templates' => ia_process_templates($db, true, $d),
    ]);
}


/* ============================ 過程群組（COP／MP／SP）============================ */
case 'pgroup_get': {
    iaReqView($perms);
    jout(['groups' => ia_pgroup_list($db), 'candidates' => ia_pgroup_candidates($db)]);
}
case 'pgroup_units': {
    iaReqView($perms);
    jout(['groups' => ia_pgroup_units($db)]);
}
case 'pgroup_clauses': {
    iaReqAudit($perms);
    $r = ia_pgroup_clause_ids($db, (string)($_GET['code'] ?? $_POST['code'] ?? ''));
    jout($r);
}
case 'pgroup_save': {
    iaReqAdmin($perms);
    $steps = json_decode((string)($_POST['steps'] ?? '[]'), true);
    try { ia_pgroup_save($db, (string)($_POST['code'] ?? ''), (int)($_POST['ordered'] ?? 1), is_array($steps) ? $steps : []); }
    catch (Throwable $e) { jerr($e->getMessage()); }
    jout(['saved' => true]);
}

/* ============================ 稽核範本 ============================ */
case 'tpl_list': {
    iaReqView($perms);
    jout(['rows' => ia_process_templates($db, false), 'units' => ia_audit_units($db)]);
}

case 'tpl_save': {
    iaReqAdmin($perms);
    $tplId  = (int)($_POST['tpl_id'] ?? 0);
    $name   = trim((string)($_POST['process_name'] ?? ''));
    $unitId = (int)($_POST['unit_dept_id'] ?? 0);
    $aDepts = json_decode((string)($_POST['auditor_dept_ids'] ?? '[]'), true);
    $eDepts = json_decode((string)($_POST['escort_dept_ids'] ?? '[]'), true);
    $aDepts = is_array($aDepts) ? array_values(array_unique(array_filter(array_map('intval', $aDepts)))) : [];
    $eDepts = is_array($eDepts) ? array_values(array_unique(array_filter(array_map('intval', $eDepts)))) : [];

    $err = ia_tpl_validate($db, $tplId, $name, $unitId, $aDepts, $eDepts);
    if ($err !== '') jerr($err);

    $db->beginTransaction();
    try {
        if ($tplId) {
            $db->prepare("UPDATE ia_process_template SET process_name=?, unit_dept_id=?, note=?,
                              is_active=?, updated_at=NOW(), updated_by=? WHERE tpl_id=?")
               ->execute([$name, $unitId, mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255) ?: null,
                          empty($_POST['is_active']) ? 0 : 1, $uname, $tplId]);
        } else {
            $db->prepare("INSERT INTO ia_process_template (process_name, unit_dept_id, note, sort_order,
                              is_active, updated_at, updated_by)
                          VALUES (?,?,?,(SELECT COALESCE(MAX(s.sort_order),0)+10
                                         FROM (SELECT sort_order FROM ia_process_template) s),1,NOW(),?)")
               ->execute([$name, $unitId, mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255) ?: null, $uname]);
            $tplId = (int)$db->lastInsertId();
        }
        $db->prepare("DELETE FROM ia_process_tpl_dept WHERE tpl_id=?")->execute([$tplId]);
        $ins = $db->prepare("INSERT INTO ia_process_tpl_dept (tpl_id, kind, dept_id) VALUES (?,?,?)");
        foreach ($aDepts as $d) $ins->execute([$tplId, 'auditor', $d]);
        foreach ($eDepts as $d) $ins->execute([$tplId, 'escort',  $d]);
        $db->commit();
        jout(['tpl_id' => $tplId]);
    } catch (Throwable $e) { $db->rollBack(); jerr('儲存失敗：' . $e->getMessage(), 500); }
}

case 'tpl_delete': {
    iaReqAdmin($perms);
    $tplId = (int)($_POST['tpl_id'] ?? 0);
    $db->beginTransaction();
    try {
        // 範本只是「填表時的帶入來源」，已經填進通知單的內容是快照、不受影響，所以可以真的刪
        $db->prepare("DELETE FROM ia_process_tpl_dept WHERE tpl_id=?")->execute([$tplId]);
        // 被刪掉的範本要從所有組合裡一併移除，不然組合會留一列「（範本已刪除）」
        $db->prepare("DELETE FROM ia_process_tpl_set_item WHERE tpl_id=?")->execute([$tplId]);
        $db->prepare("DELETE FROM ia_process_template WHERE tpl_id=?")->execute([$tplId]);
        $db->commit();
        jout(['deleted' => true]);
    } catch (Throwable $e) { $db->rollBack(); jerr('刪除失敗：' . $e->getMessage(), 500); }
}

/* ============================ 稽核範本組合（一次帶入多列） ============================ */
case 'tplset_list': {
    iaReqView($perms);
    jout(['rows' => ia_tpl_sets($db, false), 'templates' => ia_process_templates($db, false)]);
}

case 'tplset_save': {
    iaReqAdmin($perms);
    $setId = (int)($_POST['set_id'] ?? 0);
    $name  = trim((string)($_POST['set_name'] ?? ''));
    $ids   = json_decode((string)($_POST['tpl_ids'] ?? '[]'), true);
    $ids   = is_array($ids) ? array_values(array_unique(array_filter(array_map('intval', $ids)))) : [];

    $err = ia_tplset_validate($db, $setId, $name, $ids);
    if ($err !== '') jerr($err);

    $db->beginTransaction();
    try {
        $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255) ?: null;
        if ($setId) {
            $db->prepare("UPDATE ia_process_tpl_set SET set_name=?, note=?, is_active=?,
                              updated_at=NOW(), updated_by=? WHERE set_id=?")
               ->execute([$name, $note, empty($_POST['is_active']) ? 0 : 1, $uname, $setId]);
        } else {
            $db->prepare("INSERT INTO ia_process_tpl_set (set_name, note, sort_order, is_active, updated_at, updated_by)
                          VALUES (?,?,(SELECT COALESCE(MAX(s.sort_order),0)+10
                                       FROM (SELECT sort_order FROM ia_process_tpl_set) s),1,NOW(),?)")
               ->execute([$name, $note, $uname]);
            $setId = (int)$db->lastInsertId();
        }
        $db->prepare("DELETE FROM ia_process_tpl_set_item WHERE set_id=?")->execute([$setId]);
        $ins = $db->prepare("INSERT INTO ia_process_tpl_set_item (set_id, tpl_id, sort_order) VALUES (?,?,?)");
        $i = 0;
        foreach ($ids as $t) $ins->execute([$setId, $t, $i += 10]);   // 勾選順序＝帶入通知單的列順序
        $db->commit();
        jout(['set_id' => $setId]);
    } catch (Throwable $e) { $db->rollBack(); jerr('儲存失敗：' . $e->getMessage(), 500); }
}

case 'tplset_delete': {
    iaReqAdmin($perms);
    $setId = (int)($_POST['set_id'] ?? 0);
    $db->beginTransaction();
    try {
        $db->prepare("DELETE FROM ia_process_tpl_set_item WHERE set_id=?")->execute([$setId]);
        $db->prepare("DELETE FROM ia_process_tpl_set WHERE set_id=?")->execute([$setId]);
        $db->commit();
        jout(['deleted' => true]);
    } catch (Throwable $e) { $db->rollBack(); jerr('刪除失敗：' . $e->getMessage(), 500); }
}

default:
    jerr('無效的操作：' . $action);
}
