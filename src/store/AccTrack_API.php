<?php
/**
 * AccTrack_API.php — 對帳進度追蹤（views/ACC/recon_track.php）唯一資料端點
 * 建立：2026-10-06（使用者交辦）。計算一律呼叫 src/common/acc_track_lib.php，不在這裡重算。
 * 權限：roles module='acc_recon_track'（art_admin/art_view_all/art_pm/art_sales/art_acc），
 *       經 act_perms() 解析，前端擋一次、後端同規則再擋一次（鐵律8）。
 */
$document_root = $_SERVER['DOCUMENT_ROOT'];
session_start();
require_once __DIR__ . '/../common/api_guard.php';
include_once $document_root . '/EGsystem/src/common/_config.php';
include_once $document_root . '/EGsystem/src/common/DBConnection.php';
include_once $document_root . '/EGsystem/src/common/acc_track_lib.php';
include_once $document_root . '/EGsystem/src/common/role_features_helper.php';

set_exception_handler(function ($e) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => '伺服器錯誤：' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
});

function actOut(array $a = []) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array_merge(['ok' => true], $a), JSON_UNESCAPED_UNICODE);
    exit;
}
function actErr(string $msg, int $code = 400, array $extra = []) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code($code);
    echo json_encode(array_merge(['ok' => false, 'error' => $msg], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

$db = (new DBConnection())->getPDO();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
act_ensure_schema($db);
act_flag_seed($db);
act_defer_seed($db);

$uid = (int)($_SESSION['id'] ?? 0);
if (!$uid) actErr('未登入或連線已逾時，請重新登入', 401);

$uname = '';
try { $st = $db->prepare("SELECT user_cname FROM user WHERE id=? LIMIT 1"); $st->execute([$uid]); $uname = (string)($st->fetchColumn() ?: ''); } catch (Throwable $e) {}

$perms = act_perms($db, $uid);
$perms['uname'] = $uname;
if (!$perms['canView'] && !$perms['canAdmin']) actErr('您沒有對帳進度追蹤的使用權限，請洽管理員指派角色', 403);

if (empty($_SESSION['act_csrf'])) $_SESSION['act_csrf'] = bin2hex(random_bytes(16));
$action = $_GET['action'] ?? $_POST['action'] ?? '';

$WRITE = ['set_status', 'skip_set', 'defer_set', 'allow_confirm','settle_quick_edit', 'settle_revert', 'role_matrix_save', 'workday_groups_save',
          'settle_ex_save', 'settle_ex_delete', 'allow_skip_save', 'show_amount_save', 'default_per_page_save',
          'early_days_save', 'flag_set', 'owner_pool_add', 'owner_pool_remove', 'owner_set_batch', 'manual_add', 'manual_delete', 'fixed_add', 'fixed_stop'];
if (in_array($action, $WRITE, true)) {
    $tok = $_POST['csrf'] ?? '';
    if (!is_string($tok) || $tok === '' || !hash_equals((string)$_SESSION['act_csrf'], $tok)) {
        actErr('連線憑證失效，請重新整理頁面後再試 (CSRF)', 403, ['code' => 'CSRF']);
    }
}

function actSide($v) { return ($v === 'ap') ? 'ap' : 'ar'; }

switch ($action) {

    case 'bootstrap': {
        actOut([
            'csrf'    => $_SESSION['act_csrf'],
            'perms'   => $perms,
            'statuses'=> act_statuses(),
            'anchors' => act_anchors(),
            'years'   => act_years($db),
            'matrix'  => act_role_matrix($db),
            'groups'  => act_workday_groups($db),
            'allow_skip'       => act_allow_skip_map($db),
            'show_amount'      => act_show_amount($db),
            'default_per_page' => act_default_per_page($db),
            'early_days'       => act_early_days($db),
        ]);
    }

    /* ── 雙擊列表列：該結帳月份此客戶／廠商的明細（唯讀，直接呼叫對帳作業同一支 acc_ar_detail／acc_ap_detail）── */
    case 'detail': {
        $side = actSide($_GET['side'] ?? 'ar');
        $bm   = (string)($_GET['bm'] ?? '');
        $key  = trim((string)($_GET['party'] ?? ''));
        if ($key === '' || !preg_match('/^\d{4}-\d{2}$/', $bm)) actErr('缺少對象或結帳月份');
        $d = ($side === 'ar') ? acc_ar_detail($db, $key, $bm) : acc_ap_detail($db, $key, $bm);
        $allow = [];
        if ($side === 'ar') {
            $cid = aca_customer_id_of($db, $key);
            if ($cid !== null) $allow = aca_recon_rows($db, $cid, $bm);   // 折讓視為本月份待對帳項目，前端置頂顯示
        }
        // 前月份仍未對帳的明細（分月回傳，前端分月顯示）
        $prior = [];
        $pkey = trim((string)($_GET['pkey'] ?? ''));
        if ($pkey !== '') {
            foreach (act_prior_months_of($db, $side, $pkey, $bm) as $pm) {
                $pd = ($side === 'ar') ? acc_ar_detail($db, $key, $pm) : acc_ap_detail($db, $key, $pm);
                $pa = [];
                if ($side === 'ar') { $pcid = aca_customer_id_of($db, $key); if ($pcid !== null) $pa = aca_recon_rows($db, $pcid, $pm); }
                $prior[] = ['bm' => $pm, 'detail' => $pd, 'allowances' => $pa];
            }
        }
        actOut(['detail' => $d, 'allowances' => $allow, 'prior' => $prior]);
    }

    /* ── 應收獨立標記：給客戶對帳單／客戶提供對帳單／已收款 ── */
    case 'flag_set': {
        $r = act_flag_set($db, (int)($_POST['track_id'] ?? 0), (string)($_POST['flag'] ?? ''), !empty($_POST['on']) && $_POST['on'] !== '0', $perms);
        if (empty($r['success'])) actErr($r['message']);
        actOut($r);
    }

    /* ── 客戶名稱旁「有折讓」點開：此客戶此帳款月份的折讓單與綁定的單據 ── */
    case 'allow_info': {
        $bm  = (string)($_GET['bm'] ?? '');
        $cid = trim((string)($_GET['party'] ?? ''));
        if ($cid === '' || !preg_match('/^\d{4}-\d{2}$/', $bm)) actErr('缺少客戶或帳款月份');
        actOut(['allowances' => aca_recon_rows($db, $cid, $bm)]);
    }

    /* ── 進度清單（單一結帳月份）────────────────────────────────── */
    case 'list': {
        $side = actSide($_GET['side'] ?? 'ar');
        $bm   = (string)($_GET['bm'] ?? date('Y-m'));
        if (!preg_match('/^\d{4}-\d{2}$/', $bm)) actErr('不合法的結帳月份');
        $allRows = ($side === 'ar') ? act_ar_rows($db, $bm) : act_ap_rows($db, $bm, !empty($_GET['zero']) && ($perms['canAdmin'] || $perms['isPm'] || $perms['isSales'] || $perms['isAcc']));
        // 本帳款月份的折讓單（應收）：客戶名稱旁顯示「有折讓」，點開看綁定的出貨／退貨單
        if ($side === 'ar') {
            $allowMap = aca_recon_customer_map($db, $bm);
            foreach ($allRows as &$_ar) {
                $am = $allowMap[(string)($_ar['party_id'] ?? '')] ?? null;
                $_ar['allow_cnt']   = $am ? $am['cnt'] : 0;
                $_ar['allow_total'] = $am ? $am['total'] : 0;
                $_ar['allow_carry'] = $am ? $am['carry'] : 0;   // 其中「前期折讓」張數
                $_ar['allow_todo']  = $am ? $am['todo'] : 0;    // 尚未確認的明細筆數
                $_ar['allow_ret_todo'] = $am ? $am['ret_todo'] : 0;   // 尚未確認的退貨折讓（已送會計前要確認）
                $_ar['allow_delta'] = $am ? $am['delta'] : 0;   // 折讓對本月應收的影響（出貨折讓已確認＝扣、退貨折讓＝排除該筆退貨扣款）
                if ($am && abs($am['delta']) > 0.0001) $_ar['total_amt'] = (float)($_ar['total_amt'] ?? 0) + $am['delta'];
            }
            unset($_ar);
        }
        // 前月份仍未對帳（2026-10 起）：列表上以按鈕顯示「?月未對帳」
        $pmap = act_prior_unrecon_map($db, $side, $bm);
        foreach ($allRows as &$_pr) $_pr['prior_unrecon'] = $pmap[(string)($_pr['party_key'] ?? '')] ?? [];
        unset($_pr);
        if ($side === 'ar') {
            $fmap = act_flags_map($db, array_column($allRows, 'track_id'));
            foreach ($allRows as &$_fr) $_fr['flags'] = $fmap[(int)$_fr['track_id']] ?? new stdClass();
            unset($_fr);
        }
        // 結帳日最後修改人／日期（顯示在結帳日下方）
        $lastEdit = act_settle_last_edit_map($db, $side === 'ar' ? 'customer' : 'maker');
        // 轉到「目前狀態」的日期：該追蹤列最後一次轉入目前狀態的紀錄
        $stAt = [];
        try {
            $ids = array_values(array_unique(array_map('intval', array_column($allRows, 'track_id'))));
            if ($ids) {
                $q = $db->query("SELECT track_id, to_status, DATE_FORMAT(MAX(changed_at),'%Y-%m-%d') d
                                 FROM acc_recon_track_status_log WHERE track_id IN (" . implode(',', $ids) . ")
                                 GROUP BY track_id, to_status");
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $x) $stAt[$x['track_id'] . '|' . $x['to_status']] = $x['d'];
            }
        } catch (Throwable $e) {}
        // 略過（此月不須對帳）：獨立旗標，顯示狀態一律改成 skipped
        $skipMap = [];
        try {
            if (!empty($ids)) {
                $q = $db->query("SELECT id, skipped_at, skipped_by_name, skipped_reason FROM acc_recon_track
                                 WHERE skipped_at IS NOT NULL AND id IN (" . implode(',', $ids) . ")");
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $x) $skipMap[(int)$x['id']] = $x;
            }
        } catch (Throwable $e) {}
        // 延到下月對帳（應收）：獨立旗標
        $defMap = [];
        try {
            if (!empty($ids)) {
                $q = $db->query("SELECT id, deferred_at, deferred_by_name, deferred_reason FROM acc_recon_track
                                 WHERE deferred_at IS NOT NULL AND id IN (" . implode(',', $ids) . ")");
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $x) $defMap[(int)$x['id']] = $x;
            }
        } catch (Throwable $e) {}
        foreach ($allRows as &$_r) {
            $df = $defMap[(int)$_r['track_id']] ?? null;
            $_r['deferred'] = $df ? 1 : 0;
            $_r['deferred_at'] = $df ? $df['deferred_at'] : null;
            $_r['deferred_by'] = $df ? $df['deferred_by_name'] : null;
            $_r['deferred_reason'] = $df ? $df['deferred_reason'] : null;
            $sk = $skipMap[(int)$_r['track_id']] ?? null;
            $_r['skipped'] = $sk ? 1 : 0;
            $_r['skipped_at'] = $sk ? $sk['skipped_at'] : null;
            $_r['skipped_by'] = $sk ? $sk['skipped_by_name'] : null;
            $_r['skipped_reason'] = $sk ? $sk['skipped_reason'] : null;
            if ($sk) $_r['card_status'] = 'skipped';
            $le =$lastEdit[(string)($_r['party_id'] ?? '')] ?? null;
            $_r['settle_by'] = $le['by'] ?? null; $_r['settle_at'] = $le['at'] ?? null;
            // 結帳日修改紀錄只顯示在「修改日期落在的那個帳款月份」一次（該月結帳日的前一個結帳日之後～本月結帳日為止）
            if ($_r['settle_at']) {
                $cd = (string)($_r['cutoff_date'] ?? '');
                $inWin = $cd !== ''
                    ? ($_r['settle_at'] <= $cd && $_r['settle_at'] > date('Y-m-d', strtotime($cd . ' -1 month')))
                    : (substr($_r['settle_at'], 0, 7) === $bm);
                if (!$inWin) { $_r['settle_by'] = null; $_r['settle_at'] = null; }
            }
            $_r['status_at'] = ((string)$_r['status'] !== '') ? ($stAt[$_r['track_id'] . '|' . $_r['status']] ?? null) : null;
        }
        unset($_r);

        // 依結帳日由先到後排序（使用者要求）；沒有結帳日的排最後，同一天再依名稱排序求穩定
        usort($allRows, function ($a, $b) {
            $da = $a['cutoff_date'] ?: '9999-99-99';
            $dbv = $b['cutoff_date'] ?: '9999-99-99';
            return $da <=> $dbv ?: strnatcasecmp((string)$a['party_name'], (string)$b['party_name']);
        });

        // 卡片／篩選一律依「顯示用狀態」(card_status) 分類：結帳日未到(not_due)／需對帳(need_recon)
        // 才是空白狀態真正的兩種意思，不是籠統的一個「未開始」桶。
        $counts = array_merge(['not_due' => 0, 'early_recon' => 0, 'need_recon' => 0, 'skipped' => 0], array_fill_keys(array_keys(act_statuses()), 0));
        foreach ($allRows as $r) $counts[$r['card_status']]++;

        $rows = $allRows;
        $status = (string)($_GET['status'] ?? '');
        if ($status !== '' && array_key_exists($status, $counts)) {
            $rows = array_values(array_filter($rows, fn($r) => $r['card_status'] === $status));
        }
        $kw = trim((string)($_GET['kw'] ?? ''));
        if ($kw !== '') {
            $rows = array_values(array_filter($rows, fn($r) =>
                mb_stripos((string)$r['party_name'], $kw) !== false ||
                mb_stripos((string)($r['party_short'] ?? ''), $kw) !== false ||
                mb_stripos((string)($r['party_id'] ?? ''), $kw) !== false));
        }
        // 負責人篩選（僅應收）：owner_id=0 代表「未指派」，不傳則不篩
        if (isset($_GET['owner_id']) && $_GET['owner_id'] !== '') {
            $ownerFilter = (int)$_GET['owner_id'];
            $rows = array_values(array_filter($rows, fn($r) =>
                $ownerFilter === 0 ? empty($r['owner_id']) : (int)($r['owner_id'] ?? 0) === $ownerFilter));
        }

        // 本月份尚未確認的退貨折讓（清單上方紅色提示：哪個客戶的哪幾筆退貨折讓還沒確認）
        $retTodo = [];
        if ($side === 'ar') {
            foreach (aca_month_allowances($db, $bm) as $_a) foreach ($_a['items'] as $_it) {
                if ($_it['src_type'] === 'IR' && $_it['confirm_bm'] === null) $retTodo[(string)$_a['customer_name']][] = $_it['src_no'];
            }
        }
        $retTodoOut = [];
        foreach ($retTodo as $_n => $_nos) $retTodoOut[] = ['customer' => $_n, 'nos' => $_nos];
        actOut(['rows' => $rows, 'total' => count($rows), 'counts' => $counts, 'bm' => $bm, 'side' => $side, 'ret_allow_todo' => $retTodoOut]);
    }

    case 'set_status': {
        $trackId = (int)($_POST['track_id'] ?? 0);
        $to      = (string)($_POST['to_status'] ?? '');
        $note    = trim((string)($_POST['note'] ?? ''));
        if ($trackId <= 0) actErr('缺少追蹤資料');
        $r = act_set_status($db, $trackId, $to, $perms, $note !== '' ? $note : null);
        if (!$r['success']) actErr($r['message'], 400, !empty($r['blocked']) ? ['blocked' => true] : []);
        actOut(['message' => $r['message']]);
    }

    case 'skip_set': {
        $trackId = (int)($_POST['track_id'] ?? 0);
        $skip    = ((string)($_POST['skip'] ?? '1')) !== '0';
        $reason  = trim((string)($_POST['reason'] ?? ''));
        if ($trackId <= 0) actErr('缺少追蹤資料');
        $r = act_set_skip($db, $trackId, $skip, $perms, $reason);
        if (!$r['success']) actErr($r['message']);
        actOut(['message' => $r['message']]);
    }

    /* ── 延到下月對帳／取消（應收；權限＝矩陣 defer 列）── */
    case 'defer_set': {
        $trackId = (int)($_POST['track_id'] ?? 0);
        $on      = ((string)($_POST['on'] ?? '1')) !== '0';
        $reason  = trim((string)($_POST['reason'] ?? ''));
        if ($trackId <= 0) actErr('缺少追蹤資料');
        $r = act_set_defer($db, $trackId, $on, $perms, $reason);
        if (!$r['success']) actErr($r['message']);
        actOut(['message' => $r['message']]);
    }

    /* ── 折讓明細已確認／取消（權限＝矩陣 allow_confirm 列）── */
    case 'allow_confirm': {
        if (!act_can_set_status($db, $perms, 'ar', 'allow_confirm')) actErr('沒有「折讓已確認」的權限（請洽本頁管理員在「設定 → 角色權限矩陣」勾選）', 403);
        $r = aca_item_confirm($db, (int)($_POST['item_id'] ?? 0), (string)($_POST['bm'] ?? ''), ((string)($_POST['on'] ?? '1')) !== '0', $uid, $uname);
        if (!$r['success']) actErr($r['message']);
        actOut(['message' => $r['message']]);
    }

    /* ── 結帳日快速修改（連動 customer_list/maker_list）────────────── */
    case 'settle_quick_edit': {
        if (!$perms['canSettle']) actErr('沒有修改結帳日的權限（需本頁管理員或「可更改結帳日」角色）', 403);
        $type = (string)($_POST['target_type'] ?? '');
        $id   = trim((string)($_POST['target_id'] ?? ''));
        if ($id === '') actErr('缺少對象');
        $fields = [
            'settlement_mode' => (string)($_POST['settlement_mode'] ?? 'FIXED'),
            'settlement_day'  => (string)($_POST['settlement_day'] ?? ''),
        ];
        $r = act_settle_quick_edit($db, $type, $id, $fields, $perms);
        if (!$r['success']) actErr($r['message']);
        actOut(['message' => $r['message'], 'changed' => $r['changed'] ?? []]);
    }

    case 'settle_revert': {
        if (!$perms['canAdmin']) actErr('沒有復原的權限（僅本頁管理員）', 403);
        $logId = (int)($_POST['log_id'] ?? 0);
        if ($logId <= 0) actErr('缺少紀錄');
        $r = act_settle_revert($db, $logId, $perms);
        if (!$r['success']) actErr($r['message']);
        actOut(['message' => $r['message']]);
    }

    /* 單一對象（結帳日修改跳窗內嵌小清單用） */
    case 'change_log': {
        $type = (string)($_GET['target_type'] ?? '');
        $id   = trim((string)($_GET['target_id'] ?? ''));
        if ($id === '') actErr('缺少對象');
        actOut(['rows' => act_change_log_list($db, $type, $id, 30)]);
    }

    /* 「修改紀錄」獨立分頁：跨對象彙總＋頁內分頁 */
    case 'change_log_all': {
        $r = act_change_log_list_all($db, [
            'target_type' => (string)($_GET['target_type'] ?? ''),
            'kw'          => (string)($_GET['kw'] ?? ''),
            'page'        => (int)($_GET['page'] ?? 1),
            'per_page'    => (int)($_GET['per_page'] ?? 20),
        ]);
        actOut($r);
    }

    /* ── 角色矩陣設定 ───────────────────────────────────────────────── */
    case 'role_matrix_get': {
        actOut(['matrix' => act_role_matrix($db)]);
    }
    case 'role_matrix_save': {
        if (!$perms['canAdmin']) actErr('沒有設定權限（僅本頁管理員）', 403);
        $rows = json_decode((string)($_POST['rows'] ?? '[]'), true);
        if (!is_array($rows)) actErr('格式錯誤');
        act_role_matrix_save($db, $rows);
        actOut(['matrix' => act_role_matrix($db)]);
    }

    /* ── 工作天數統計分組設定 ──────────────────────────────────────── */
    case 'workday_groups_get': {
        actOut(['groups' => act_workday_groups($db)]);
    }
    case 'workday_groups_save': {
        if (!$perms['canAdmin']) actErr('沒有設定權限（僅本頁管理員）', 403);
        $groups = json_decode((string)($_POST['groups'] ?? '[]'), true);
        if (!is_array($groups)) actErr('格式錯誤');
        $clean = act_workday_groups_save($db, $groups, $perms['uname'] ?? '');
        actOut(['groups' => $clean]);
    }

    /* ── 統計分析（月/季/半年/年）＋自動分析 ────────────────────────── */
    case 'stats': {
        $side  = actSide($_GET['side'] ?? 'ar');
        $gran  = (string)($_GET['gran'] ?? 'month');
        if (!isset(oa_grans()[$gran])) actErr('不合法的期間粒度');
        $year  = (int)($_GET['year'] ?? date('Y'));
        $idx   = (int)($_GET['idx']  ?? 1);
        $period     = oa_period_pick($year, $gran, $idx);
        $prevPeriod = oa_compare_period($year, $gran, $idx, 'prev');
        $groups = act_workday_groups($db);

        $stat    = act_workday_stats($db, $side, $period, $groups);
        $counts  = act_period_status_counts($db, $side, $period);
        $insights= act_insights($db, $side, $period, $prevPeriod, $groups);

        // 趨勢：該年度每個子期間各算一次（給折線圖）
        $trend = [];
        foreach (oa_period_buckets($year, $gran) as $b) {
            $s = act_workday_stats($db, $side, $b, $groups);
            $trend[] = ['label' => $b['label'], 'groups' => $s['groups']];
        }

        actOut([
            'period' => $period, 'prev_period' => $prevPeriod,
            'stat' => $stat, 'counts' => $counts, 'insights' => $insights, 'trend' => $trend,
            'grans' => oa_grans(),
        ]);
    }

    /* ── 臨時結帳調整（AR 專用，直接沿用 acc_lib.php 既有的唯一實作）──── */
    case 'settle_ex_list': {
        $cid = trim((string)($_GET['customer_id'] ?? ''));
        if ($cid === '') actErr('缺少客戶');
        actOut(['rows' => acc_settle_ex_list($db, $cid, 24)]);
    }
    case 'settle_ex_save': {
        if (!($perms['canAdmin'] || $perms['isSales'])) actErr('沒有設定臨時結帳調整的權限', 403);
        $r = acc_settle_ex_save($db,
            trim((string)($_POST['customer_id'] ?? '')),
            trim((string)($_POST['ym'] ?? '')),
            trim((string)($_POST['adjusted'] ?? '')),
            trim((string)($_POST['reason'] ?? '')),
            ['id' => $uid, 'name' => $uname]);
        if (!$r['success']) actErr($r['message']);
        actOut(['message' => '已儲存']);
    }
    case 'settle_ex_delete': {
        if (!($perms['canAdmin'] || $perms['isSales'])) actErr('沒有設定臨時結帳調整的權限', 403);
        $id = (int)($_POST['exception_id'] ?? 0);
        if ($id <= 0) actErr('缺少資料');
        $r = acc_settle_ex_delete($db, $id, ['id' => $uid, 'name' => $uname]);
        if (!$r['success']) actErr($r['message']);
        actOut(['message' => '已刪除']);
    }

    /* ── 是否允許跳過順序（應收/應付各自獨立）／本期金額欄位是否顯示／預設每頁筆數 ─ */
    case 'allow_skip_save': {
        if (!$perms['canAdmin']) actErr('沒有設定權限（僅本頁管理員）', 403);
        act_allow_skip_save($db, [
            'ar' => !empty($_POST['ar']) && $_POST['ar'] !== '0',
            'ap' => !empty($_POST['ap']) && $_POST['ap'] !== '0',
        ], $uname);
        actOut(['allow_skip' => act_allow_skip_map($db)]);
    }
    case 'default_per_page_save': {
        if (!$perms['canAdmin']) actErr('沒有設定權限（僅本頁管理員）', 403);
        act_default_per_page_save($db, (int)($_POST['v'] ?? 6), $uname);
        actOut(['default_per_page' => act_default_per_page($db)]);
    }
    case 'early_days_save': {
        if (!$perms['canAdmin']) actErr('沒有設定權限（僅本頁管理員）', 403);
        $v = (int)($_POST['v'] ?? 5);
        if ($v < 0 || $v > 30) actErr('提前工作天數需在 0～30 之間');
        act_early_days_save($db, $v, $uname);
        actOut(['early_days' => $v]);
    }
    case 'show_amount_save': {
        if (!$perms['canAdmin']) actErr('沒有設定權限（僅本頁管理員）', 403);
        act_show_amount_save($db, !empty($_POST['v']) && $_POST['v'] !== '0', $uname);
        actOut(['show_amount' => act_show_amount($db)]);
    }

    /* ── 應收負責人候選名單＋批次指派 ─────────────────────────────── */
    case 'dept_list': {
        actOut(['rows' => act_dept_list($db)]);
    }
    case 'dept_people': {
        $deptId = (int)($_GET['dept_id'] ?? 0);
        actOut(['rows' => act_dept_people($db, $deptId)]);
    }
    case 'owner_pool_list': {
        actOut(['rows' => act_owner_pool_list($db)]);
    }
    case 'owner_pool_add': {
        if (!$perms['canAdmin']) actErr('沒有設定權限（僅本頁管理員）', 403);
        $r = act_owner_pool_add($db,
            (int)($_POST['user_id'] ?? 0), trim((string)($_POST['user_name'] ?? '')),
            (int)($_POST['dept_id'] ?? 0) ?: null, trim((string)($_POST['dept_name'] ?? '')) ?: null, $perms);
        if (!$r['success']) actErr($r['message']);
        actOut(['rows' => act_owner_pool_list($db)]);
    }
    case 'owner_pool_remove': {
        if (!$perms['canAdmin']) actErr('沒有設定權限（僅本頁管理員）', 403);
        act_owner_pool_remove($db, (int)($_POST['id'] ?? 0));
        actOut(['rows' => act_owner_pool_list($db)]);
    }
    case 'owner_set_batch': {
        if (!($perms['canAdmin'] || $perms['isSales'])) actErr('沒有批次指派負責人的權限', 403);
        $ids = json_decode((string)($_POST['track_ids'] ?? '[]'), true);
        if (!is_array($ids)) actErr('格式錯誤');
        $ownerId = (int)($_POST['owner_id'] ?? 0) ?: null;
        $ownerName = trim((string)($_POST['owner_name'] ?? ''));
        $r = act_owner_set_batch($db, $ids, $ownerId, $ownerName, $perms);
        if (!$r['success']) actErr($r['message']);
        actOut($r);
    }

    /* ── 人工新增應收／應付對象（金額留空）──────────────────────── */
    case 'party_search': {
        $side = actSide($_GET['side'] ?? 'ar');
        actOut(['rows' => act_party_search($db, $side, (string)($_GET['kw'] ?? ''))]);
    }

    case 'manual_add': {
        $side = actSide($_POST['side'] ?? 'ar');
        $ok = $perms['canAdmin'] || $perms['isAcc'] || $perms['isSales'] || $perms['isPm'];
        if (!$ok) actErr('沒有人工新增的權限', 403);
        $bm = (string)($_POST['bm'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}$/', $bm)) actErr('不合法的結帳月份');
        $key = trim((string)($_POST['party_key'] ?? ''));
        if ($key === '') actErr('請先搜尋並選擇' . ($side === 'ar' ? '客戶' : '廠商'));
        $r = act_manual_add($db, $side, $key, $bm, $uid, $uname);
        if (!$r['success']) actErr($r['message']);
        actOut(['message' => $r['message']]);
    }

    case 'manual_delete': {
        if (!$perms['canAdmin']) actErr('只有本頁管理員可以刪除人工新增的對象', 403);
        $side = actSide($_POST['side'] ?? 'ar');
        $bm = (string)($_POST['bm'] ?? '');
        $key = trim((string)($_POST['party_key'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}$/', $bm) || $key === '') actErr('缺少參數');
        // 已有進度（按過狀態鈕）的不可刪：進度與按鈕日期要保留，之後匯入資料出現同一對象時自動沿用
        $stc = $db->prepare("SELECT status FROM acc_recon_track WHERE side=? AND party_key=? AND billing_month=? LIMIT 1");
        $stc->execute([$side, $key, $bm]);
        if ((string)$stc->fetchColumn() !== '') actErr('此對象已有對帳進度紀錄，不可刪除（進度與日期須保留）');
        $db->prepare("DELETE FROM acc_recon_track_manual WHERE side=? AND party_key=? AND billing_month=?")->execute([$side, $key, $bm]);
        actOut(['message' => '已刪除']);
    }

    /* ── 應付固定對帳廠商（角色 art_fixed_party 或本頁管理員）── */
    case 'fixed_list': {
        if (!$perms['canFixed']) actErr('沒有設定固定對帳廠商的權限', 403);
        actOut(['rows' => act_fixed_list($db, 'ap')]);
    }
    case 'fixed_add': {
        if (!$perms['canFixed']) actErr('沒有設定固定對帳廠商的權限', 403);
        $r = act_fixed_add($db, trim((string)($_POST['party_key'] ?? '')), (string)($_POST['start_month'] ?? ''), $uid, $uname);
        if (!$r['success']) actErr($r['message']);
        actOut(['message' => $r['message']]);
    }
    case 'fixed_stop': {
        if (!$perms['canFixed']) actErr('沒有設定固定對帳廠商的權限', 403);
        $r = act_fixed_stop($db, (int)($_POST['id'] ?? 0), $uname);
        if (!$r['success']) actErr($r['message']);
        actOut(['message' => $r['message']]);
    }

    default:
        actErr('未知的操作');
}
