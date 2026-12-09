<?php
// OrderAsTag_API.php — 訂單追蹤「稽核製程標籤」專用 API（2026-10-02 使用者交辦）
// 唯一實作在 src/common/order_as_tag_lib.php，本檔只負責權限守門與參數收發。
//
// 兩種門檻（鐵律8：畫面擋過一次，這裡用同一套規則再擋一次）：
//   ① 讀選項（options／order_log）＝看得到訂單追蹤頁的人就讀得到（ot_view）
//   ② 設定標籤定義／必選開關／批次補設定＝需要 ot_as_tag_setting（管理員 all 亦可）
// 註：訂單自己的標籤是跟著「新增/編輯訂單」存檔一起寫的（src/store/_NewOrder_Track.php），
//     不走這支 API——那樣才跟訂單內容同一個交易，不會出現「訂單存進去了、標籤沒跟上」。
session_start();
require_once __DIR__ . '/../common/api_guard.php';   // 在職狀態守門（離職/留停者一律 403）
if (!isset($_SESSION['userName'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => '未登入']);
    exit;
}
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../common/order_track_perm_lib.php';   // ot_has_feature()／ot_is_admin()
require_once __DIR__ . '/../common/order_as_tag_lib.php';

$pdo = (new DBConnection())->getPDO();
$uid = (int)($_SESSION['id'] ?? 0);
$uname = ot_astag_uname($pdo, $uid);
if ($uname === '') $uname = (string)($_SESSION['userName'] ?? '');

ot_astag_ensure_schema($pdo);

function oatReply(array $d) { echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }
function oatDeny(string $msg = '沒有權限執行這項操作') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}
/** 設定／批次補設定門檻：ot_as_tag_setting（或系統管理員）。
 *  刻意**不 fail-open**：ot_has_feature() 對「完全沒被指派角色」的人會回 true（過渡期相容），
 *  那對這種會一次改幾千張訂單的動作不適用——畫面上那些人根本看不到入口，
 *  後端放行等於直接打 API 就能整批覆寫。 */
function oatCanSetting(PDO $pdo, int $uid): bool {
    if ($uid <= 0) return false;
    try {
        require_once __DIR__ . '/../common/role_features_helper.php';
        $f = rf_load_user_features_all($pdo, $uid);
        if (empty($f)) return false;
        return rf_has_feature($f, 'all') || rf_has_feature($f, 'ot_as_tag_setting');
    } catch (Throwable $e) { return false; }
}
/** 讀取門檻：看得到訂單追蹤頁的人（ot_view），查詢失敗一律放行避免鎖死（與頁面 ot_hasF 同規則） */
function oatCanView(PDO $pdo, int $uid): bool {
    try { return ot_has_feature($pdo, $uid, 'ot_view'); } catch (Throwable $e) { return true; }
}

$action = $_POST['action'] ?? $_GET['action'] ?? '';

switch ($action) {

    // ── 某張訂單（或某個客戶）可以選哪些標籤 ────────────────────────────
    // 新增/編輯訂單跳窗、客戶換掉時都呼叫這支；客戶不是本公司時廠內治具不會出現在清單裡。
    case 'options': {
        if (!oatCanView($pdo, $uid)) oatDeny();
        $cid = trim((string)($_POST['client_id'] ?? $_GET['client_id'] ?? ''));
        $own = ot_astag_is_own_company($pdo, $cid);
        oatReply([
            'success'      => true,
            // 新增／編輯訂單用：設成「訂單不提供選擇」的不列，但這張訂單目前已設的（keep_key）仍保留
            'options'      => ot_astag_options($pdo, $own, true, trim((string)($_POST['keep_key'] ?? $_GET['keep_key'] ?? ''))),
            'is_own'       => $own ? 1 : 0,
            'own_company'  => ot_astag_own_company_id($pdo),
            'require_save' => ot_astag_require_save($pdo) ? 1 : 0,
            'can_setting'  => oatCanSetting($pdo, $uid) ? 1 : 0,
        ]);
    }

    // ── 一張訂單的標籤異動歷程（唯讀，看得到本頁的人都能看）──────────────
    case 'order_log': {
        if (!oatCanView($pdo, $uid)) oatDeny();
        $oid = (int)($_POST['order_id'] ?? $_GET['order_id'] ?? 0);
        if ($oid <= 0) oatReply(['success' => false, 'message' => '缺少訂單編號']);
        $cur = ot_astag_for_order($pdo, $oid);
        $rows = [];
        try {
            $st = $pdo->prepare("SELECT old_label, new_label, source, note, created_by_name, created_at
                                 FROM ot_as_tag_order_log WHERE order_id=? ORDER BY id DESC LIMIT 100");
            $st->execute([$oid]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {}
        oatReply(['success' => true, 'current' => $cur, 'rows' => $rows]);
    }

    // ── 設定頁：目前的標籤定義 ＋ 製程大類/小類樹 ＋ 使用筆數 ＋ 必選開關 ──
    case 'defs': {
        if (!oatCanSetting($pdo, $uid)) oatDeny();
        oatReply([
            'success'      => true,
            'defs'         => ot_astag_defs($pdo, false),   // 連停用的一起列，設定頁才改得回來
            // 篩選列的標籤下拉是頁面載入當下由 PHP 排好的，管理員剛改完設定它會是舊的；
            // 這裡把「目前全部可選標籤」一併回傳，前端就地重建這個下拉（不必重新整理頁面）
            'options_all'  => ot_astag_options($pdo, true),
            'tree'         => ot_astag_process_tree($pdo),
            'usage'        => ot_astag_usage($pdo),
            'require_save' => ot_astag_require_save($pdo) ? 1 : 0,
            'summary'      => ot_astag_backfill_summary($pdo),
            'own_company'  => ot_astag_own_company_id($pdo),
            // 「單價為0」卡片要排除哪些標籤（2026-10-06）：跟著設定頁一起載入，免得另開一支請求
            'zeroprice_excl_keys' => ot_astag_zeroprice_excl_keys($pdo),
        ]);
    }

    // ── 設定頁：儲存標籤定義（整份送上來，後端自己 diff）────────────────
    case 'defs_save': {
        if (!oatCanSetting($pdo, $uid)) oatDeny();
        $rows = json_decode((string)($_POST['rows'] ?? '[]'), true);
        if (!is_array($rows)) oatReply(['success' => false, 'message' => '資料格式有誤（rows 不是陣列）']);
        if (count($rows) > 100) oatReply(['success' => false, 'message' => '稽核製程標籤最多 100 筆']);
        $r = ot_astag_save_defs($pdo, $rows, $uid, $uname);
        if (!$r['ok']) oatReply(['success' => false, 'message' => implode("\n", $r['errors']), 'errors' => $r['errors']]);
        oatReply(['success' => true, 'message' => "已儲存（新增 {$r['added']}、修改 {$r['updated']}、刪除 {$r['deleted']}）",
                  'added' => $r['added'], 'updated' => $r['updated'], 'deleted' => $r['deleted']]);
    }

    // ── 設定頁：存檔必選開關 ──────────────────────────────────────────
    case 'require_save': {
        if (!oatCanSetting($pdo, $uid)) oatDeny();
        $on = (!empty($_POST['on']) && $_POST['on'] !== '0') ? 1 : 0;
        if (!ot_astag_param_set($pdo, 'require_on_save', $on)) {
            oatReply(['success' => false, 'message' => '設定儲存失敗']);
        }
        oatReply(['success' => true, 'on' => $on,
                  'message' => $on ? '已開啟：新增/編輯訂單存檔時必須先選製程標籤' : '已關閉：存檔時不強制選擇製程標籤']);
    }

    // ── 設定頁：「單價為0」卡片要排除哪些標籤（2026-10-06 使用者要求）────────
    //   有些標籤本來就不收費（例如廠內治具），不該被算進「單價為0」這個異常提示。
    case 'zeroprice_get': {
        if (!oatCanSetting($pdo, $uid)) oatDeny();
        oatReply(['success' => true, 'keys' => ot_astag_zeroprice_excl_keys($pdo), 'options_all' => ot_astag_options($pdo, true)]);
    }
    case 'zeroprice_save': {
        if (!oatCanSetting($pdo, $uid)) oatDeny();
        $keys = json_decode((string)($_POST['keys'] ?? '[]'), true);
        if (!is_array($keys)) oatReply(['success' => false, 'message' => '資料格式有誤']);
        $clean = ot_astag_zeroprice_excl_save($pdo, $keys);
        oatReply(['success' => true, 'keys' => $clean,
                   'message' => $clean ? ('已設定排除 ' . count($clean) . ' 個標籤') : '已清空，「單價為0」卡片不再排除任何標籤']);
    }

    // ── 補設定：總覽數字 ──────────────────────────────────────────────
    case 'backfill_summary': {
        if (!oatCanSetting($pdo, $uid)) oatDeny();
        oatReply(['success' => true, 'summary' => ot_astag_backfill_summary($pdo)]);
    }

    // ── 補設定：依製程文字分組（一組一組設，最省事）──────────────────────
    case 'backfill_groups': {
        if (!oatCanSetting($pdo, $uid)) oatDeny();
        $f = [
            'year'              => (string)($_POST['year'] ?? 'ALL'),
            'kw'                => (string)($_POST['kw'] ?? ''),
            'include_cancelled' => !empty($_POST['include_cancelled']) ? 1 : 0,
            // 2026-10-06 補上：原本漏了這兩個旗標，前端「顯示：全部（含已設定）」切過去
            // 分組模式完全沒反應，只有逐筆模式吃得到（真正的 gap 在這裡，不只是 UI 沒露出入口）
            'include_tagged'    => !empty($_POST['include_tagged']) ? 1 : 0,
            'only_tag'          => (string)($_POST['only_tag'] ?? ''),
        ];
        $limit = (int)($_POST['limit'] ?? 200);
        $g = ot_astag_backfill_groups($pdo, $f, $limit);
        oatReply(['success' => true, 'rows' => $g['rows'], 'total_groups' => $g['total_groups'],
                  'summary' => ot_astag_backfill_summary($pdo),
                  'options_all' => ot_astag_options($pdo, true)]);
    }

    // ── 補設定：逐筆清單（分頁；可限定某一組製程文字）────────────────────
    case 'backfill_orders': {
        if (!oatCanSetting($pdo, $uid)) oatDeny();
        $f = [
            'year'              => (string)($_POST['year'] ?? 'ALL'),
            'kw'                => (string)($_POST['kw'] ?? ''),
            'include_cancelled' => !empty($_POST['include_cancelled']) ? 1 : 0,
            // 要改已經綁定好的時才帶（2026-10-02）；只是「看得到」，要真的改還要再帶 overwrite
            'include_tagged'    => !empty($_POST['include_tagged']) ? 1 : 0,
            'only_tag'          => (string)($_POST['only_tag'] ?? ''),
            'blank_proc'        => !empty($_POST['blank_proc']) ? 1 : 0,
        ];
        if (isset($_POST['pi_exact'])) $f['pi_exact'] = (string)$_POST['pi_exact'];
        $r = ot_astag_backfill_orders($pdo, $f, (int)($_POST['page'] ?? 1), (int)($_POST['per'] ?? 20));
        oatReply(['success' => true] + $r + ['options_all' => ot_astag_options($pdo, true)]);
    }

    // ── 補設定：套用（只填空白、永不覆蓋已設定的）────────────────────────
    case 'backfill_apply': {
        if (!oatCanSetting($pdo, $uid)) oatDeny();
        $tagId = (int)($_POST['tag_id'] ?? 0);
        $scope = (string)($_POST['scope'] ?? '');
        $f = [
            'year'              => (string)($_POST['year'] ?? 'ALL'),
            'kw'                => (string)($_POST['kw'] ?? ''),
            'include_cancelled' => !empty($_POST['include_cancelled']) ? 1 : 0,
            'include_tagged'    => !empty($_POST['include_tagged']) ? 1 : 0,
            'only_tag'          => (string)($_POST['only_tag'] ?? ''),
            // overwrite＝真的改掉已經設定好的（不可逆，所以跟 include_tagged 分兩個旗標）
            'overwrite'         => !empty($_POST['overwrite']) ? 1 : 0,
        ];
        if (isset($_POST['pi_exact'])) $f['pi_exact'] = (string)$_POST['pi_exact'];
        $ids = [];
        if (!empty($_POST['order_ids'])) {
            $d = json_decode((string)$_POST['order_ids'], true);
            if (is_array($d)) $ids = $d;
            if (count($ids) > 2000) oatReply(['success' => false, 'message' => '一次最多補設定 2000 張訂單']);
        }
        $r = ot_astag_backfill_apply($pdo, $tagId, $scope, $f, $ids, $uid, $uname);
        oatReply(['success' => (bool)$r['ok'], 'applied' => $r['applied'], 'message' => $r['msg'],
                  'summary' => ot_astag_backfill_summary($pdo)]);
    }

    // ── 清除「被設成某個標籤」的全部訂單綁定（2026-10-02 使用者要求：設錯了要能重來）──
    // 標籤定義不動，只是把訂單退回「尚未設定」；每一張都會留逐筆歷程。
    case 'clear_tag': {
        if (!oatCanSetting($pdo, $uid)) oatDeny();
        $r = ot_astag_clear_tag($pdo, (int)($_POST['tag_id'] ?? 0), (string)($_POST['scope'] ?? ''), $uid, $uname);
        oatReply(['success' => (bool)$r['ok'], 'cleared' => $r['cleared'], 'message' => $r['msg'],
                  'usage' => ot_astag_usage($pdo), 'summary' => ot_astag_backfill_summary($pdo)]);
    }

    // ── 管理員修正已結案／暫停訂單的單價與數量（2026-12-09 使用者要求：舊資料與實際不符）──
    // 只改這兩個欄位，不碰 Modified_At／其他欄位；舊值寫進 audit_log。僅系統管理員（all）。
    case 'order_fix_price_qty': {
        if (!ot_is_admin($pdo, $uid)) oatDeny('只有管理員可以修正已結案訂單的單價與數量');
        $oid = (int)($_POST['order_id'] ?? 0);
        $qty = (string)($_POST['qty'] ?? '');
        $pr  = trim((string)($_POST['unit_price'] ?? ''));
        if ($oid <= 0) oatReply(['success' => false, 'message' => '缺少訂單編號']);
        if (!ctype_digit($qty) || (int)$qty < 1) oatReply(['success' => false, 'message' => '數量須為大於 0 的整數']);
        if ($pr !== '' && (!is_numeric($pr) || (float)$pr < 0)) oatReply(['success' => false, 'message' => '單價格式不正確']);
        $q = $pdo->prepare("SELECT Qty, unit_price FROM order_track WHERE Order_id = ?");
        $q->execute([$oid]);
        $old = $q->fetch(PDO::FETCH_ASSOC);
        if (!$old) oatReply(['success' => false, 'message' => '找不到這張訂單']);
        $newPr = $pr === '' ? null : (float)$pr;
        $pdo->prepare("UPDATE order_track SET Qty=?, unit_price=? WHERE Order_id=?")->execute([(int)$qty, $newPr, $oid]);
        try {
            $pdo->prepare("INSERT INTO audit_log (action_type, target_type, target_id, target_name, changes, user_id, operator, created_at)
                           VALUES ('update','order_fix_price_qty',?,?,?,?,?,NOW())")
                ->execute([(string)$oid, '管理員修正訂單單價／數量',
                           json_encode(['old' => $old, 'new' => ['Qty' => (int)$qty, 'unit_price' => $newPr]], JSON_UNESCAPED_UNICODE),
                           $uid ?: null, $uname]);
        } catch (Throwable $e) { /* 稽核寫不進去不擋主要作業 */ }
        oatReply(['success' => true, 'message' => '已更新單價與數量']);
    }

    // ── 單張訂單只改標籤（已結案／暫停取消的訂單表單鎖定，仍可修正標籤；2026-11-27 使用者要求）──
    // 寫入仍走 ot_astag_apply_to_order() 唯一寫入點（留設定人與歷程），驗證與編輯存檔同規則。
    case 'order_set': {
        if (!ot_has_feature($pdo, $uid, 'ot_edit')) oatDeny();
        $oid = (int)($_POST['order_id'] ?? 0);
        if ($oid <= 0) oatReply(['success' => false, 'message' => '缺少訂單編號']);
        $q = $pdo->prepare("SELECT Client_name_ID FROM order_track WHERE Order_id = ?");
        $q->execute([$oid]);
        $o = $q->fetch(PDO::FETCH_ASSOC);
        if (!$o) oatReply(['success' => false, 'message' => '找不到這張訂單']);
        $req = false;
        try { $req = ot_astag_require_save($pdo); } catch (Throwable $e) { $req = false; }
        $chk = ot_astag_validate($pdo, (int)($_POST['as_tag_id'] ?? 0), trim((string)($_POST['as_tag_scope'] ?? '')),
                                 $o['Client_name_ID'] ?? '', !$req, $oid);
        if (empty($chk['ok'])) oatReply(['success' => false, 'message' => $chk['msg'] ?? '標籤不合法']);
        ot_astag_apply_to_order($pdo, $oid, (int)$chk['tag_id'], (string)$chk['scope'], $uid, 'form', $uname);
        oatReply(['success' => true, 'message' => '標籤已儲存']);
    }

    // ── 勾選多張訂單，一次補「標籤」與／或「製程內容」（2026-12-04 使用者要求）────────
    // 兩者各自可選（可只補標籤或只補製程內容）；預設都只補空白，要覆蓋已有的必須各自明確帶旗標。
    // 製程內容（order_track.Processing_items）只動這一個欄位，不碰 Modified_At／其他欄位，
    // 已暫停／取消(6)與已結案(9)的訂單不改製程內容；每次異動把舊值寫進 audit_log 可追溯。
    // 標籤寫入仍走 ot_astag_backfill_apply()（唯一寫入點，留設定人與歷程）。
    case 'batch_set': {
        if (!oatCanSetting($pdo, $uid)) oatDeny();
        $ids = json_decode((string)($_POST['order_ids'] ?? '[]'), true);
        if (!is_array($ids)) $ids = [];
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) oatReply(['success' => false, 'message' => '請先勾選要設定的訂單']);
        if (count($ids) > 2000) oatReply(['success' => false, 'message' => '一次最多設定 2000 張訂單']);

        $tagKey  = trim((string)($_POST['tag_key'] ?? ''));
        $proc    = trim((string)($_POST['process'] ?? ''));
        $ovTag   = !empty($_POST['overwrite_tag']) && $_POST['overwrite_tag'] !== '0';
        $ovProc  = !empty($_POST['overwrite_process']) && $_POST['overwrite_process'] !== '0';
        $inclCan = !empty($_POST['include_cancelled']) && $_POST['include_cancelled'] !== '0';
        if ($tagKey === '' && $proc === '') oatReply(['success' => false, 'message' => '標籤與製程內容至少要填一項']);
        if (mb_strlen($proc, 'UTF-8') > 50) oatReply(['success' => false, 'message' => '製程內容最多 50 個字']);

        $msgs = []; $ok = true; $tagApplied = 0; $procApplied = 0; $procSkipped = 0;

        // ① 製程內容
        if ($proc !== '') {
            try {
                $in = implode(',', $ids);
                // 已結案(9)也可補（2026-12-09 使用者要求）；暫停／取消(6)仍須明確勾「含已暫停／取消」
                $cond = "Order_id IN ($in) AND (Order_status IS NULL OR Order_status " . ($inclCan ? "NOT IN (-1)" : "<> 6") . ")";
                if (!$ovProc) $cond .= " AND TRIM(COALESCE(Processing_items,''))=''";
                $q = $pdo->query("SELECT Order_id, Processing_items FROM order_track WHERE $cond");
                $old = $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
                $targets = [];
                foreach ($old as $r) {
                    if ((string)$r['Processing_items'] === $proc) continue;   // 沒變就不動
                    $targets[] = (int)$r['Order_id'];
                }
                if ($targets) {
                    $pdo->beginTransaction();
                    $up = $pdo->prepare("UPDATE order_track SET Processing_items=? WHERE Order_id=?");
                    foreach ($targets as $oid) $up->execute([$proc, $oid]);
                    $olds = [];
                    foreach ($old as $r) if (in_array((int)$r['Order_id'], $targets, true)) $olds[(int)$r['Order_id']] = (string)($r['Processing_items'] ?? '');
                    try {
                        $pdo->prepare("INSERT INTO audit_log (action_type, target_type, target_id, target_name, changes, user_id, operator, created_at)
                                       VALUES ('update','order_process_batch',?,?,?,?,?,NOW())")
                            ->execute([substr(implode(',', $targets), 0, 200), '訂單製程內容批次設定',
                                       json_encode(['new' => $proc, 'old' => $olds, 'overwrite' => $ovProc ? 1 : 0], JSON_UNESCAPED_UNICODE),
                                       $uid ?: null, $uname]);
                    } catch (Throwable $e) { /* 稽核寫不進去不擋主要作業 */ }
                    $pdo->commit();
                    $procApplied = count($targets);
                }
                $procSkipped = count($ids) - count($targets);
                $msgs[] = '製程內容：已設定 ' . $procApplied . ' 張' . ($procSkipped > 0 ? '，略過 ' . $procSkipped . ' 張（已有內容、已暫停／取消或內容相同）' : '');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $ok = false; $msgs[] = '製程內容寫入失敗：' . $e->getMessage();
            }
        }

        // ② 標籤
        if ($tagKey !== '') {
            if (!preg_match('/^(\d+):(single|full|none|multi)$/', $tagKey, $m)) {
                $ok = false; $msgs[] = '標籤格式有誤';
            } else {
                $f = ['include_cancelled' => $inclCan ? 1 : 0, 'overwrite' => $ovTag ? 1 : 0];
                if ($ovTag) $f['include_tagged'] = 1;
                $r = ot_astag_backfill_apply($pdo, (int)$m[1], $m[2], $f, $ids, $uid, $uname);
                if (!$r['ok']) $ok = false;
                $tagApplied = (int)$r['applied'];
                $msgs[] = '標籤：' . ($r['ok'] ? ('已設定 ' . $tagApplied . ' 張' . ($ovTag ? '' : '（只補尚未設定的）')) : ('失敗－' . $r['msg']));
            }
        }
        oatReply(['success' => $ok, 'message' => implode('；', $msgs), 'tag_applied' => $tagApplied,
                  'process_applied' => $procApplied, 'summary' => ot_astag_backfill_summary($pdo)]);
    }

    default:
        oatReply(['success' => false, 'message' => '無效的操作：' . $action]);
}
