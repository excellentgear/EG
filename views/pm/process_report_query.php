<?php
/**
 * 報工紀錄查詢列印（2026-08-10 新增，測試功能）
 * 逐筆列出 pm_process_daily_report 每一筆報工紀錄（含臨時加工），供查找/列印用；
 * 與 process_schedule.php 的「查詢已報工工單」跳窗不同——那支是依工單(bom_ing_fid)彙總、
 * 用來恢復任務/改綁BOM等操作，這支是純瀏覽/列印每一筆報工紀錄，兩者並存不互相取代。
 * 篩選：日期區間(預設近30天，清空=不限日期查全部)、製程、機台、工單(BOM)號碼、料號、人員(架機/生產人員合併比對)、備註。
 * 分頁走後端(不一次撈全部)；列印/CSV匯出走後端依目前篩選條件抓「全部」符合筆數(不受分頁限制)。
 * 製程/機台/工單/料號/人員五個篩選皆為「動態連動清單」（get_facets action）：只列目前其餘篩選條件下仍有資料的選項，
 * 選了製程會連動縮小機台/人員清單，反之亦然，比照 pivot table 的 facet filter 做法，避免選出兜不出資料的組合。
 * 數量欄拆成「良品／NG／加工總數」三欄：良品＝pdr.produced_qty，NG＝pm_process_daily_ng 該筆報工的 ng_qty 加總，
 * 加工總數＝良品+NG（現場填寫時「良品」與「NG」本來就是分開輸入的兩件事，不可只顯示良品數字冒充成生產數量）。
 */
include_once '../../src/common/_config.php';
include "../../src/common/DBConnection.php";

// 登入檢查（比照 process_schedule.php，AJAX-aware）
if (!isset($_SESSION['user_id']) && !isset($_SESSION['id'])) {
    $is_ajax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest')
        || isset($_POST['action']);
    if ($is_ajax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => '連線逾時，請重新登入', 'timeout' => true, 'redirect' => '../../index.php']);
        exit;
    } else {
        echo "<script>alert('連線逾時，請重新登入'); window.location.href='../../index.php';</script>";
        exit;
    }
}

$db = new DBConnection();
$pdo = $db->getPDO();
// AS 文件編號綁定：後端一律走共用庫，禁止各頁自寫綁定讀寫 SQL（ai-rules/16 第一之三節）
require_once '../../src/common/asdoc_lib.php';
// 機台顯示名稱（現場編號／機型／多欄位複合…）：唯一實作在共用庫，設定只存一份，禁止本頁自己拼欄位（鐵律4）
require_once '../../src/common/machine_label_lib.php';
// 報工NG補開品質異常單：唯一實作在共用庫（qab_auto_open_from_pm_ng／qab_perms），禁止本頁自己再刻一套建單邏輯
require_once '../../src/common/qa_abnormal_lib.php';
define('PRQ_ASDOC_MODULE', 'process_report_query');
// 料號建議清單上限：料號數以百計，全部塞進 datalist 只會拖慢且沒人捲得完；超過的仍可自行打字查（LIKE 模糊比對不受此限）
define('PRQ_PART_FACET_LIMIT', 500);

// --- 權限檢查（比照 process_schedule.php 既有 user_module_permissions 機制，唯讀工具只需「有任一權限」即可檢視） ---
$id = intval($_SESSION['id'] ?? 0);
$current_script_path = $_SERVER['PHP_SELF'];
$permission_code = null;
try {
    $sql_page_info = "
        SELECT smp.page_id, smp.page_url, smp.page_url_readonly, smp.group_id
        FROM system_module_pages smp
        WHERE (:script LIKE CONCAT('%', smp.page_url) AND smp.page_url IS NOT NULL AND smp.page_url != '')
           OR (:script LIKE CONCAT('%', smp.page_url_readonly) AND smp.page_url_readonly IS NOT NULL AND smp.page_url_readonly != '')
        LIMIT 1";
    $stmt_page_info = $pdo->prepare($sql_page_info);
    $stmt_page_info->execute([':script' => $current_script_path]);
    $page_info = $stmt_page_info->fetch(PDO::FETCH_ASSOC);

    if ($page_info) {
        $page_id = $page_info['page_id'];
        $group_id = $page_info['group_id'];
        $group_module_code = null;
        if (!empty($group_id)) {
            $stmt_gm = $pdo->prepare("SELECT module_code FROM system_modules WHERE group_id = :gid LIMIT 1");
            $stmt_gm->execute([':gid' => $group_id]);
            $group_module_code = $stmt_gm->fetchColumn();
        }
        $user_perms = [];
        $stmt_pp = $pdo->prepare("SELECT permission FROM user_module_permissions WHERE user_id=:uid AND scope='page' AND module_code=:pid");
        $stmt_pp->execute([':uid' => $id, ':pid' => $page_id]);
        $pf = array_filter($stmt_pp->fetchAll(PDO::FETCH_COLUMN));
        if ($pf) {
            $user_perms = $pf;
        } elseif (!empty($group_module_code)) {
            $stmt_gp = $pdo->prepare("SELECT permission FROM user_module_permissions WHERE user_id=:uid AND scope='group' AND module_code=:mc");
            $stmt_gp->execute([':uid' => $id, ':mc' => $group_module_code]);
            $gf = array_filter($stmt_gp->fetchAll(PDO::FETCH_COLUMN));
            if ($gf) $user_perms = $gf;
        }
        $all = [];
        foreach ($user_perms as $p) { $all = array_merge($all, str_split($p)); }
        $uniq = array_unique($all);
        $permission_code = $uniq ? implode('', $uniq) : null;
    }
} catch (Exception $e) {
    $permission_code = null;
}

$is_ajax_req = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') || isset($_POST['action']);
if (is_null($permission_code)) {
    if ($is_ajax_req) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => '無權限存取此功能']);
        exit;
    }
    echo "<script>alert('無權限存取此頁面'); window.location.href='../../index.php';</script>";
    exit;
}

// 誰可以改「列印要綁哪一份 AS 文件」：具修改(U)或全權(A)者；其餘人只看得到目前綁定內容
$prq_can_bind = (strpos($permission_code, 'A') !== false || strpos($permission_code, 'U') !== false);
// 誰可以「補開／批次補開」品質異常單：限品質異常單模組的管理員（不是這頁自己的權限），
// 因為代開牽涉到「現場主管解析出來就直接建單」，本頁只是提供入口，把關規則交給該模組（鐵律4）
$qab_perms_prq = qab_perms($pdo, $id);
$prq_can_qab_open = !empty($qab_perms_prq['canAdmin']);

// ================= 共用：組出篩選條件（list / get_print / export_csv / get_facets 共用，避免各自重寫一份） =================
// $exclude：計算某個篩選欄位自己的可選清單(facet)時，要排除該欄位自己的條件，只套用「其餘」條件
function prq_build_filter($p, $exclude = []) {
    $where = [];
    $params = [];
    if (!in_array('date', $exclude, true)) {
        if (!empty($p['date_from'])) { $where[] = 'pdr.report_date >= ?'; $params[] = $p['date_from']; }
        if (!empty($p['date_to']))   { $where[] = 'pdr.report_date <= ?'; $params[] = $p['date_to']; }
    }
    if (!in_array('process_type_id', $exclude, true) && !empty($p['process_type_id'])) { $where[] = 'pn.process_type_id = ?'; $params[] = intval($p['process_type_id']); }
    if (!in_array('machine_id', $exclude, true) && !empty($p['machine_id'])) { $where[] = 'pdr.machine_id = ?'; $params[] = intval($p['machine_id']); }
    // 料號＝工單所屬 BOM 的料號；臨時加工(無綁工單)沒有料號，故一旦指定料號就不會出現在結果中
    if (!in_array('d_id', $exclude, true) && !empty($p['d_id'])) { $where[] = 'b.d_id LIKE ?'; $params[] = '%' . $p['d_id'] . '%'; }
    // BOM(製令)單號；臨時加工沒有 bi.bom，同料號一旦指定就不會出現在結果中
    if (!in_array('bom', $exclude, true) && !empty($p['bom'])) { $where[] = 'bi.bom LIKE ?'; $params[] = '%' . $p['bom'] . '%'; }
    if (!in_array('person', $exclude, true) && !empty($p['person'])) {
        $where[] = '(CONVERT(u1.user_cname USING utf8mb4) LIKE ? OR CONVERT(u2.user_cname USING utf8mb4) LIKE ?)';
        $like = '%' . $p['person'] . '%';
        $params[] = $like; $params[] = $like;
    }
    if (!in_array('remark', $exclude, true) && !empty($p['remark'])) { $where[] = 'pdr.remark LIKE ?'; $params[] = '%' . $p['remark'] . '%'; }
    // 報工類型：補加工(PARTIAL)／臨時加工(TEMP)；白名單，其他值一律忽略（＝不篩選，維持原行為）
    if (!in_array('source', $exclude, true) && !empty($p['source']) && in_array($p['source'], ['PARTIAL', 'TEMP'], true)) { $where[] = 'pdr.report_source = ?'; $params[] = $p['source']; }
    return [$where ? ('WHERE ' . implode(' AND ', $where)) : '', $params];
}
function prq_append_where($whereSql, $extra) {
    return $whereSql ? ($whereSql . ' AND ' . $extra) : ('WHERE ' . $extra);
}
function prq_time_range($start, $end) {
    $s = $start ? substr($start, 11, 5) : '';
    $e = $end ? substr($end, 11, 5) : '';
    if (!$s && !$e) return '';
    return $s . '~' . $e;
}
/**
 * 補開品質異常單：把勾選的 report_id 陣列解析成 站別(bom_ing_fid) id 陣列＋合法性檢查。
 * 補開預覽（qab_backfill_preview）與正式補開（qab_backfill_open）都要先做這一步，抽出來共用
 * 才不會兩邊各驗一套上限/格式（鐵律4）。失敗時直接印錯誤 JSON 並 exit。
 */
function prq_qab_resolve_fids($pdo) {
    $ids = json_decode((string)($_POST['report_ids'] ?? '[]'), true);
    if (!is_array($ids)) $ids = [];
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($v) { return $v > 0; })));
    if (!$ids) { echo json_encode(['success' => false, 'message' => '請至少選擇一筆報工紀錄']); exit; }
    if (count($ids) > 200) { echo json_encode(['success' => false, 'message' => '一次最多補開 200 筆']); exit; }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $stFid = $pdo->prepare("SELECT DISTINCT bom_ing_fid FROM pm_process_daily_report WHERE report_id IN ($ph) AND bom_ing_fid IS NOT NULL");
    $stFid->execute($ids);
    return array_map('intval', $stFid->fetchAll(PDO::FETCH_COLUMN));
}
/**
 * 異常單欄要顯示狀態——2026-09-24 使用者交辦：只分「處理中」跟「已結案（結果）」兩種，不要把
 * qab_status_map() 回傳的等待回覆／待決策／待總經理裁示／扣款確認中這些中間狀態逐一列出來，
 * 那些細節本來就該去異常單那邊看，這裡只要讓人一眼看出「還在處理」還是「已經結案、結果是什麼」。
 * 「結果」＝ qab_final()（總經理裁示優先於主管處置方式）的選項名稱，扣款是另一個獨立欄位
 * （gm_deduct），不在 qa_option 選項清單裡，所以這裡自然不會印出「扣款」字樣。
 * 唯一實作，list 與 get_print 若都要顯示就都呼叫這支，不要各自組一次（鐵律4）。
 */
function prq_apply_qab_status($pdo, array $rows) {
    $ids = [];
    foreach ($rows as $r) { if (!empty($r['abnormal_order_id'])) $ids[] = (int)$r['abnormal_order_id']; }
    $ids = array_values(array_unique($ids));
    if (!$ids) return $rows;
    $map = qab_status_map($pdo, $ids);
    foreach ($rows as &$r) {
        $oid = (int)($r['abnormal_order_id'] ?? 0);
        if ($oid && isset($map[$oid])) {
            $r['abn_closed'] = (int)$map[$oid]['is_closed'];
            $r['abn_final_label'] = $map[$oid]['final_label'];
        }
    }
    unset($r);
    return $rows;
}

$PRQ_FROM = "FROM pm_process_daily_report pdr
    LEFT JOIN machine_list m ON pdr.machine_id = m.machine_id
    LEFT JOIN process_type mpt ON mpt.process_type_id = m.machine_type_id
    LEFT JOIN user u1 ON pdr.setup_user_id = u1.id
    LEFT JOIN user u2 ON pdr.production_user_id = u2.id
    LEFT JOIN process_no pn ON pdr.process_no = pn.ProcessNo
    LEFT JOIN bom_ing bi ON pdr.bom_ing_fid = bi.bom_ing_fid
    LEFT JOIN bom b ON bi.bom = b.bom
    LEFT JOIN qa_abnormal_order qao ON qao.id = pdr.abnormal_order_id AND qao.deleted_at IS NULL";

$PRQ_COLS = "pdr.report_id, pdr.bom_ing_fid, pdr.report_date, pdr.report_source, pdr.remark, pdr.produced_qty, pdr.is_finished,
    pdr.process_face, pdr.source_reason,
    pdr.setup_start_time, pdr.setup_end_time, pdr.production_start_time, pdr.production_end_time,
    " . eg_machine_label_sql('m', 'mpt') . ",
    u1.user_cname AS setup_user, u2.user_cname AS prod_user, pn.ProcessName,
    bi.bom, b.d_id, b.Client_Name,
    (SELECT COALESCE(SUM(ng_qty),0) FROM pm_process_daily_ng WHERE report_id = pdr.report_id) AS ng_qty,
    pdr.abnormal_order_id, qao.abnormal_order_no";

$PRQ_MLBL = eg_machine_label_cfg($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];

    // 生管排序紀錄＋現場是否依序加工（唯一實作 src/common/ps_plan_lib.php；資料由待加工排程「調整順序-未指派」存檔時留下）
    if ($action === 'plan_analysis') {
        header('Content-Type: application/json');
        try {
            require_once __DIR__ . '/../../src/common/ps_plan_lib.php';
            $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['from'] ?? '') ? $_POST['from'] : date('Y-m-d', strtotime('-30 days'));
            $to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['to'] ?? '') ? $_POST['to'] : date('Y-m-d');
            $tid  = (int)($_POST['type_id'] ?? 0);
            $an   = ps_plan_analyze($pdo, $from, $to, $tid);
            $logs = ps_plan_log_list($pdo, $from, $to, $tid);
            $pn = [];
            foreach ($pdo->query("SELECT ProcessNo, ProcessName FROM process_no")->fetchAll(PDO::FETCH_ASSOC) as $r) $pn[$r['ProcessNo']] = $r['ProcessName'];
            foreach ($an['rows'] as &$r) $r['process_name'] = $pn[$r['process_no']] ?? (string)$r['process_no'];
            unset($r);
            foreach ($logs as &$l) foreach ($l['items'] as &$it) $it[] = $pn[$it[2]] ?? (string)$it[2];
            unset($l, $it);
            $types = $pdo->query("SELECT l.process_type_id, MAX(pt.process_type) AS name, MIN(pt.sort_order) AS so FROM ps_plan_log l LEFT JOIN process_type pt ON pt.process_type_id = l.process_type_id GROUP BY l.process_type_id ORDER BY so, l.process_type_id")->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(['success' => true, 'from' => $from, 'to' => $to, 'summary' => $an['summary'], 'rows' => $an['rows'], 'logs' => $logs, 'types' => $types], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'export_csv') {
        try {
            list($whereSql, $params) = prq_build_filter($_POST);
            $sql = "SELECT $PRQ_COLS $PRQ_FROM $whereSql ORDER BY pdr.report_date DESC, pdr.report_id DESC";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="process_report_' . date('YmdHis') . '.csv"');
            echo "\xEF\xBB\xBF"; // Excel 判讀 UTF-8 BOM
            $out = fopen('php://output', 'w');
            fputcsv($out, ['日期', '製程', '機台', '製令', '料號', '客戶', '架機人員', '架機時間', '生產人員', '生產時間', '良品', 'NG', '加工總數', '完工', '加工面', '備註']);
            while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $isTemp = $r['report_source'] === 'TEMP';
                $ngQty = (int)($r['ng_qty'] ?? 0);
                fputcsv($out, [
                    $r['report_date'],
                    $r['ProcessName'],
                    eg_machine_label($r, $PRQ_MLBL),
                    $isTemp ? '臨時加工' : $r['bom'],
                    $isTemp ? '' : $r['d_id'],
                    $isTemp ? ($r['source_reason'] ?: '') : $r['Client_Name'],
                    $r['setup_user'],
                    prq_time_range($r['setup_start_time'], $r['setup_end_time']),
                    $r['prod_user'],
                    prq_time_range($r['production_start_time'], $r['production_end_time']),
                    $r['produced_qty'],
                    $ngQty,
                    (int)$r['produced_qty'] + $ngQty,
                    $r['is_finished'] ? '是' : '否',
                    $r['process_face'],
                    $r['remark'],
                ]);
            }
            fclose($out);
        } catch (Exception $e) {
            header('Content-Type: text/plain; charset=utf-8');
            echo '匯出失敗：' . $e->getMessage();
        }
        exit;
    }

    header('Content-Type: application/json');
    try {
        if ($action === 'list') {
            list($whereSql, $params) = prq_build_filter($_POST);
            $page = max(1, intval($_POST['page'] ?? 1));
            $page_size = intval($_POST['page_size'] ?? 20);
            if (!in_array($page_size, [5, 10, 20, 50], true)) $page_size = 20;
            $offset = ($page - 1) * $page_size;

            $stmtCnt = $pdo->prepare("SELECT COUNT(*) $PRQ_FROM $whereSql");
            $stmtCnt->execute($params);
            $total = (int)$stmtCnt->fetchColumn();

            $sql = "SELECT $PRQ_COLS $PRQ_FROM $whereSql ORDER BY pdr.report_date DESC, pdr.report_id DESC LIMIT $page_size OFFSET $offset";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = eg_machine_label_apply($stmt->fetchAll(PDO::FETCH_ASSOC), $PRQ_MLBL);
            $rows = prq_apply_qab_status($pdo, $rows);

            echo json_encode(['success' => true, 'total' => $total, 'page' => $page, 'page_size' => $page_size, 'rows' => $rows]);
        } elseif ($action === 'get_print') {
            list($whereSql, $params) = prq_build_filter($_POST);
            $sql = "SELECT $PRQ_COLS $PRQ_FROM $whereSql ORDER BY pdr.report_date DESC, pdr.report_id DESC";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = eg_machine_label_apply($stmt->fetchAll(PDO::FETCH_ASSOC), $PRQ_MLBL);

            $company = '';
            $cr = $pdo->query("SELECT customer_full FROM customer_list WHERE is_own_company=1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if ($cr) $company = $cr['customer_full'];

            // 綁定的 AS 文件：表頭印 doc_name、頁尾右下印 doc_no（四階自動附加版次，由 eg_asdoc_no() 判斷）。
            // 本頁列印屬「多筆彙總的清單型列印」，依 ai-rules/16 第三之四節**不做**業務日期回推版次，一律印現況最新版。
            $doc = eg_asdoc_get($pdo, PRQ_ASDOC_MODULE);
            echo json_encode(['success' => true, 'rows' => $rows, 'total' => count($rows), 'company_name' => $company,
                'as_doc_name' => $doc['doc_name'] ?? '', 'as_doc_no' => eg_asdoc_no($doc)]);
        } elseif ($action === 'get_facets') {
            // 每個維度各自排除「自己」的篩選條件，只套用其餘條件，才能算出「若改選這個，還會有資料」的清單（雙向連動）
            // 製程按鈕比照 process_schedule.php「查詢已報工工單」：以製程大類(process_type)為單位，不是逐一製程
            list($whereP, $paramsP) = prq_build_filter($_POST, ['process_type_id']);
            // 補加工統計：同一批條件（日期等）下，每個製程大類的「補加工筆數／總報工筆數」與良品數
            $stmtP = $pdo->prepare("SELECT pn.process_type_id, pt.process_type AS category_name, COUNT(*) cnt,
                SUM(pdr.report_source = 'PARTIAL') AS partial_cnt,
                COALESCE(SUM(pdr.produced_qty), 0) AS ok_qty,
                COALESCE(SUM(CASE WHEN pdr.report_source = 'PARTIAL' THEN pdr.produced_qty END), 0) AS partial_ok_qty
                $PRQ_FROM LEFT JOIN process_type pt ON pn.process_type_id = pt.process_type_id
                $whereP GROUP BY pn.process_type_id, pt.process_type ORDER BY pn.process_type_id");
            $stmtP->execute($paramsP);
            $processes = $stmtP->fetchAll(PDO::FETCH_ASSOC);

            list($whereM, $paramsM) = prq_build_filter($_POST, ['machine_id']);
            // 機台下拉的文字＝管理員設定的顯示格式（可能是現場編號或多欄位複合），
            // 所以要把所有可當顯示欄位的欄位一起 GROUP BY 帶出來，再由共用庫組字串
            $mlblCols = eg_machine_label_sql('m', 'mpt');
            $mlblGroup = eg_machine_label_group_sql('m', 'mpt');
            $stmtM = $pdo->prepare("SELECT pdr.machine_id, $mlblCols, COUNT(*) cnt $PRQ_FROM $whereM
                GROUP BY pdr.machine_id, $mlblGroup, m.position ORDER BY m.position");
            $stmtM->execute($paramsM);
            $machines = eg_machine_label_apply($stmtM->fetchAll(PDO::FETCH_ASSOC), $PRQ_MLBL);

            // 料號候選：只列目前其餘條件下真的有報工紀錄的料號（給前端 datalist 當建議清單用）
            list($whereD, $paramsD) = prq_build_filter($_POST, ['d_id']);
            $whereD = prq_append_where($whereD, "b.d_id IS NOT NULL AND b.d_id<>''");
            $stmtD = $pdo->prepare("SELECT DISTINCT b.d_id $PRQ_FROM $whereD ORDER BY b.d_id LIMIT " . PRQ_PART_FACET_LIMIT);
            $stmtD->execute($paramsD);
            $parts = $stmtD->fetchAll(PDO::FETCH_COLUMN);

            list($whereU, $paramsU) = prq_build_filter($_POST, ['person']);
            $whereU1 = prq_append_where($whereU, "u1.user_cname IS NOT NULL AND u1.user_cname<>''");
            $whereU2 = prq_append_where($whereU, "u2.user_cname IS NOT NULL AND u2.user_cname<>''");
            $stmtU = $pdo->prepare("(SELECT DISTINCT u1.user_cname AS nm $PRQ_FROM $whereU1) UNION (SELECT DISTINCT u2.user_cname AS nm $PRQ_FROM $whereU2) ORDER BY nm");
            $stmtU->execute(array_merge($paramsU, $paramsU));
            $people = $stmtU->fetchAll(PDO::FETCH_COLUMN);

            // BOM(製令)單號候選：只列目前其餘條件下真的有報工紀錄的單號
            list($whereB, $paramsB) = prq_build_filter($_POST, ['bom']);
            $whereB = prq_append_where($whereB, "bi.bom IS NOT NULL AND bi.bom<>''");
            $stmtB = $pdo->prepare("SELECT DISTINCT bi.bom $PRQ_FROM $whereB ORDER BY bi.bom LIMIT " . PRQ_PART_FACET_LIMIT);
            $stmtB->execute($paramsB);
            $boms = $stmtB->fetchAll(PDO::FETCH_COLUMN);

            echo json_encode(['success' => true, 'processes' => $processes, 'machines' => $machines,
                'parts' => $parts, 'people' => $people, 'boms' => $boms]);
        } elseif ($action === 'report_detail') {
            // 單筆報工詳細內容（唯讀，與排程頁「最近 10 筆生產報工紀錄」點開看到的內容一致）
            $rid = intval($_POST['report_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT $PRQ_COLS, pdr.setup_user_id, pdr.production_user_id, pdr.machine_id
                $PRQ_FROM WHERE pdr.report_id = ?");
            $stmt->execute([$rid]);
            $rows = eg_machine_label_apply($stmt->fetchAll(PDO::FETCH_ASSOC), $PRQ_MLBL);
            if (!$rows) { echo json_encode(['success' => false, 'message' => '找不到該筆報工資料']); exit; }
            $rows = prq_apply_qab_status($pdo, $rows);
            $stNg = $pdo->prepare("SELECT COALESCE(t.ng_txt, '') AS ng_txt, d.ng_qty, d.ng_remark
                FROM pm_process_daily_ng d LEFT JOIN ng_txt t ON t.ng_id = d.ng_id
                WHERE d.report_id = ? ORDER BY d.daily_ng_id");
            $stNg->execute([$rid]);
            echo json_encode(['success' => true, 'report' => $rows[0], 'ng_list' => $stNg->fetchAll(PDO::FETCH_ASSOC)]);
        } elseif ($action === 'machine_fmt_meta') {
            // 顯示格式設定：欄位白名單、目前設定、以及一筆「填得最完整」的機台當即時預覽樣本
            $fields = [];
            foreach (eg_machine_label_fields() as $k => $def) $fields[] = ['key' => $k, 'label' => $def[0]];
            $sampleSql = "SELECT " . eg_machine_label_sql('m', 'mpt') . "
                          FROM machine_list m LEFT JOIN process_type mpt ON mpt.process_type_id = m.machine_type_id
                          WHERE (m.state IS NULL OR m.state<>1)
                          ORDER BY (COALESCE(m.field_no,'')<>'') + (COALESCE(m.asset_no,'')<>'')
                                 + (COALESCE(m.machine_model,'')<>'') + (COALESCE(m.manufacturer,'')<>'')
                                 + (COALESCE(m.spec,'')<>'') DESC, m.position LIMIT 1";
            $sample = $pdo->query($sampleSql)->fetch(PDO::FETCH_ASSOC) ?: null;
            echo json_encode(['success' => true, 'fields' => $fields, 'cfg' => $PRQ_MLBL,
                'sample' => $sample, 'can_edit' => $prq_can_bind]);
        } elseif ($action === 'machine_fmt_save') {
            // 只擋前端＝等於沒擋：後端一律再驗一次權限與欄位白名單（鐵律8）
            if (!$prq_can_bind) {
                echo json_encode(['success' => false, 'message' => '需要修改(U)或全權(A)權限才能變更機台顯示設定']);
            } else {
                $flds = json_decode((string)($_POST['fields'] ?? '[]'), true);
                $cfg = eg_machine_label_cfg_save($pdo, ['fields' => is_array($flds) ? $flds : [], 'sep' => (string)($_POST['sep'] ?? '_')]);
                echo json_encode(['success' => true, 'cfg' => $cfg]);
            }
        } elseif ($action === 'asdoc_meta') {
            // 給 eg_asdoc_picker.js 用：可綁定文件清單＋目前綁定；can_bind 決定前端要不要顯示「變更綁定」鈕
            echo json_encode(['success' => true, 'docs' => eg_asdoc_list($pdo),
                'cur' => eg_asdoc_get($pdo, PRQ_ASDOC_MODULE), 'can_bind' => $prq_can_bind]);
        } elseif ($action === 'qab_backfill_preview') {
            // 補開前的預覽——單筆補開跳窗、批次補開跳窗共用同一支，讓管理員先看到累積期間/數量，
            // 再決定開立日期。回傳的 min_date 是跨站取較晚的 period_to（開立日期不可早於它）。
            if (!$prq_can_qab_open) { echo json_encode(['success' => false, 'message' => '需要品質異常單管理員權限才能補開']); exit; }
            $fids = prq_qab_resolve_fids($pdo);
            $preview = qab_backfill_preview_stations($pdo, $fids);
            if (!$preview['stations']) { echo json_encode(['success' => false, 'message' => '選取的報工目前都沒有尚未歸入異常單的NG（可能已被開過單）']); exit; }
            echo json_encode(['success' => true] + $preview);
        } elseif ($action === 'qab_backfill_open') {
            // 單筆／批次「補開品質異常單」——供現場漏開或舊資料回溯用，與 process_schedule.php 完工當下
            // 自動觸發共用同一支 qab_auto_open_from_bom_ing()（鐵律4：不要再刻一套建單邏輯）。
            // 2026-09-24 二次更正：改成「累積到站」不是「逐筆各開一張」——選到的 report_id 先反查各自
            // 屬於哪一站（bom_ing_fid），**同一站只呼叫一次**，該次會把那一站目前所有尚未歸入的NG
            // （不只選到的那幾筆）一次加總開單，所以呼叫端一定要把這件事講清楚，不然管理員會以為
            // 「開出來的量怎麼比我選的還多」。後端同規則再擋一次權限（鐵律8）。
            // 三次更正：新增 fill_date（開立日期），管理員可在「這批最後一次NG日期～今天」的工作日
            // 範圍內指定；不合法（早於NG日期/晚於今天/非工作日）由 qab_auto_open_from_bom_ing() 逐站
            // 丟例外，各站各自成功或失敗，不會因為某一站日期不合法就讓整批全部失敗。
            if (!$prq_can_qab_open) { echo json_encode(['success' => false, 'message' => '需要品質異常單管理員權限才能補開']); exit; }
            $fillDate = trim((string)($_POST['fill_date'] ?? ''));
            if ($fillDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fillDate)) { echo json_encode(['success' => false, 'message' => '開立日期格式不正確']); exit; }
            $fids = prq_qab_resolve_fids($pdo);

            $created = 0; $skipped = 0; $failed = []; $opened = [];
            foreach ($fids as $fid) {
                try {
                    $r = qab_auto_open_from_bom_ing($pdo, $fid, null, $fillDate !== '' ? $fillDate : null);
                    if ($r === null) { $skipped++; continue; }   // 這一站目前沒有尚未歸入的NG，跳過
                    $created++;
                    $opened[] = ['bom_ing_fid' => $fid, 'no' => $r['no'], 'qty' => $r['qty'],
                                  'period_from' => $r['period_from'], 'period_to' => $r['period_to']];
                } catch (Throwable $e) {
                    $failed[] = ['bom_ing_fid' => $fid, 'message' => $e->getMessage()];
                }
            }
            echo json_encode(['success' => true, 'created' => $created, 'skipped' => $skipped, 'failed' => $failed, 'opened' => $opened]);
        } elseif ($action === 'asdoc_save') {
            // 前端已依 can_bind 隱藏按鈕，後端仍再擋一次（鐵律8：不可只做前端擋）
            if (!$prq_can_bind) { echo json_encode(['success' => false, 'message' => '無權限修改 AS 文件綁定']); exit; }
            $uname = '';
            try {
                $stU = $pdo->prepare("SELECT user_cname FROM user WHERE id=?");
                $stU->execute([$id]);
                $uname = (string)$stU->fetchColumn();
            } catch (Exception $e) {}
            eg_asdoc_save($pdo, PRQ_ASDOC_MODULE, intval($_POST['doc_id'] ?? 0), $uname);
            echo json_encode(['success' => true, 'cur' => eg_asdoc_get($pdo, PRQ_ASDOC_MODULE)]);
        } else {
            echo json_encode(['success' => false, 'message' => '未知操作']);
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>報工紀錄查詢列印</title>
    <link href="../../resource/css/bootstrap.css" rel="stylesheet">
    <link href="../../resource/css/font-awesome.css" rel="stylesheet">
    <link href="../../resource/css/nprogress.css" rel="stylesheet">
    <link href="../../resource/css/custom.css" rel="stylesheet">
    <style>
        #sidebar-menu { visibility: hidden; }
        .right_col .page-title { margin: 8px 0 4px; overflow: hidden; clear: both; }
        .page-help-btn { height: 30px; font-size: 13px; padding: 0 12px; border: 1px solid #d98a33; border-radius: 15px;
            background: #F0A24B; color: #fff; cursor: pointer; }
        .page-help-btn:hover { background: #d98a33; }
        @media print { .page-help-btn { display: none !important; } }
        .help-doc { font-size: 13px; color: #5b3a1e; line-height: 1.75; }
        .help-doc h4 { color: #8A5A2B; border-bottom: 2px solid #F7E0BD; padding-bottom: 3px; margin: 14px 0 6px; font-size: 15px; }
        .help-doc h4:first-child { margin-top: 0; }
        .help-doc b { color: #8A5A2B; }
        .help-doc ul { margin: 4px 0 8px; padding-left: 20px; }
        .help-doc li { margin: 2px 0; }
        .help-doc .tip { background: #FFF7E8; border: 1px dashed #F0A24B; border-radius: 6px; padding: 6px 10px; margin: 6px 0; }
        .prq-tabs { display: flex; flex-wrap: wrap; gap: 5px; align-items: center; clear: both;
            border: 1.5px solid #E8D5B5; border-radius: 8px; padding: 8px 10px; margin-bottom: 8px; background: #FDF8EF; }
        .prq-tab { height: 28px; font-size: 12px; line-height: 1; padding: 0 12px; border: 1px solid #D8BE93; border-radius: 14px;
            background: #fff; color: #5b3a1e; cursor: pointer; }
        .prq-tab:hover { background: #F7E0BD; }
        .prq-tab.active { background: #F0A24B; color: #fff; border-color: #d98a33; font-weight: bold; }
        .prq-toolbar { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; clear: both;
            border: 1.5px solid #E8D5B5; border-radius: 8px; padding: 8px 10px; margin-bottom: 10px; background: #FDF8EF; }
        .prq-toolbar label { margin: 0 0 0 6px; font-size: 13px; color: #5b3a1e; }
        .prq-toolbar label:first-child { margin-left: 0; }
        .prq-toolbar select, .prq-toolbar input[type=text], .prq-toolbar input[type=date], .prq-toolbar button {
            height: 30px; font-size: 13px; line-height: 1; padding: 0 8px; border: 1px solid #D8BE93;
            border-radius: 4px; background: #fff; color: #5b3a1e; }
        .prq-toolbar button { cursor: pointer; }
        .prq-toolbar button:hover { background: #F7E0BD; }
        .prq-toolbar .btn-warm { background: #F0A24B; color: #fff; border-color: #d98a33; }
        .prq-toolbar .btn-warm:hover { background: #d98a33; }
        .prq-partial-stat { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 14px; margin: 0 0 8px; padding: 6px 10px; background: #F1F8E9; border: 1px solid #C5E1A5; border-radius: 6px; font-size: 13px; color: #33691E; line-height: 20px; }
        .prq-partial-stat b { font-size: 16px; }
        .prq-partial-stat .ps-main { font-weight: bold; }
        .prq-partial-stat .ps-sub { color: #5b7a3a; font-size: 12px; }
        .prq-partial-stat .ps-bar { flex: 0 0 120px; height: 8px; background: #DCEDC8; border-radius: 4px; overflow: hidden; }
        .prq-partial-stat .ps-bar i { display: block; height: 100%; background: #7CB342; }
        /* 補加工小標籤（淺草綠）；自己指定 line-height，否則會吃到 td span 的 28px 行高把列撐高 */
        .prq-partial-tag { display:inline-block; line-height:16px; padding:0 6px; font-size:11px; border-radius:3px; background:#DCEDC8; color:#33691E; border:1px solid #AED581; white-space:nowrap; }
        /* 臨時加工小標籤（淺橘，與補加工的淺草綠區分）；同樣自己指定 line-height */
        .prq-temp-tag { display:inline-block; line-height:16px; padding:0 6px; font-size:11px; border-radius:3px; background:#FDE3BF; color:#8A4B0F; border:1px solid #F0A24B; white-space:nowrap; }
        .prq-stat { display: flex; align-items: center; gap: 14px; margin-bottom: 8px; font-size: 13px; color: #5b3a1e; }
        .prq-stat b { color: #8A5A2B; font-size: 16px; }
        .prq-table-wrap { overflow-x: auto; border: 1px solid #E8D5B5; border-radius: 6px; background: #fff; }
        table.prq-table { width: 100%; border-collapse: collapse; font-size: 13px; }
        table.prq-table th, table.prq-table td { border: 1px solid #EADFC8; padding: 5px 8px; white-space: nowrap; text-align: center; }
        table.prq-table thead th { background: #F7E0BD; color: #5b3a1e; font-weight: bold; }
        table.prq-table tbody tr:nth-child(even) { background: #FBF6EC; }
        table.prq-table tbody tr:hover { background: #FBF0DD; }
        table.prq-table td.t-left { text-align: left; white-space: normal; }
        table.prq-table td.bom-cell[data-bom], table.prq-table td.part-cell[data-did] { cursor: pointer; }
        table.prq-table td.bom-cell[data-bom]:hover, table.prq-table td.part-cell[data-did]:hover { background: #F7E0BD; text-decoration: underline; }
        .prq-pager { display: flex; justify-content: flex-end; align-items: center; gap: 5px; margin: 10px 2px 4px; flex-wrap: wrap; }
        .prq-pager .pg-info { font-size: 12px; color: #8a6d45; margin-right: auto; }
        .prq-pager button { min-width: 30px; height: 28px; padding: 0 9px; border: 1px solid #D8BE93; background: #fff; color: #5b3a1e; border-radius: 4px; cursor: pointer; font-size: 12px; }
        .prq-pager button:hover:not(:disabled) { background: #F7E0BD; }
        .prq-pager button.cur { background: #F0A24B; color: #fff; border-color: #F0A24B; font-weight: bold; }
        .prq-pager button:disabled { opacity: .4; cursor: default; }
        a.prq-detail { display: inline-block; line-height: 18px; padding: 1px 9px; border: 1px solid #d98a33; border-radius: 12px;
            background: #FFF1DA; color: #8A5A2B; font-weight: bold; text-decoration: none; white-space: nowrap; }
        a.prq-detail:hover { background: #F0A24B; color: #fff; text-decoration: none; }
        a.prq-detail:before { content: "\f06e"; font-family: FontAwesome; font-weight: normal; margin-right: 4px; }
        .prq-empty { padding: 30px; text-align: center; color: #8a6d45; }
        .prq-mask { display: none; position: fixed; inset: 0; background: rgba(60,40,20,.45); z-index: 1050; }
        .prq-modal { background: #fff; border-radius: 8px; max-width: 560px; margin: 60px auto; box-shadow: 0 5px 25px rgba(0,0,0,.3);
            max-height: 82vh; display: flex; flex-direction: column; }
        .prq-modal .m-head { background: #F7E0BD; color: #5b3a1e; font-weight: bold; padding: 10px 15px; border-radius: 8px 8px 0 0;
            display: flex; justify-content: space-between; }
        .prq-modal .m-head .m-close { cursor: pointer; color: #b5762a; }
        .prq-modal .m-body { padding: 15px; overflow-y: auto; }
        .prq-modal .m-foot { padding: 10px 15px; border-top: 1px solid #EADFC8; text-align: right; }
        .prq-modal .m-foot button { height: 30px; padding: 0 16px; border-radius: 4px; font-size: 13px; border: 1px solid #d98a33; cursor: pointer; background: #F0A24B; color: #fff; }
    </style>
</head>
<body class="nav-sm">
<div class="container body">
<div class="main_container">
    <?php include '../partPage/sideAndTopBarMenu.html' ?>
    <div class="right_col" role="main">
        <div class="page-title" style="display:flex;align-items:center;flex-wrap:wrap;">
            <h2 style="margin:6px 0;">報工紀錄查詢列印
                <small style="color:#8a6d45;">逐筆列出每一筆報工紀錄，可篩選/分頁/列印/匯出CSV</small></h2>
            <button id="btnPageHelp" class="page-help-btn" style="margin-left:auto;"><i class="fa fa-question-circle"></i> 使用說明</button>
        </div>
        <div class="clearfix"></div>

        <div class="prq-viewbar" style="display:flex;gap:6px;margin:6px 0;">
            <button type="button" class="prq-tab active" id="vwRec">報工紀錄</button>
            <button type="button" class="prq-tab" id="vwPlan" title="生管每次調整「未指派順序」的紀錄，以及現場有沒有依序加工的判定">生管排序紀錄與依序分析</button>
        </div>

        <!-- 製程：比照 process_schedule.php 上方頁籤按鈕，只列目前其餘篩選條件下「有資料」的製程（雙向連動） -->
        <div class="prq-tabs" id="processTabs">
            <button class="prq-tab active" data-pn="">全部</button>
        </div>

        <!-- 補加工比例：依目前篩選條件（含日期區間）計算，選了製程大類就看該大類，沒選看全部 -->
        <div class="prq-partial-stat" id="partialStat" title="補加工比例＝補加工報工筆數 ÷ 總報工筆數（依目前的日期區間與其他篩選條件計算）"></div>

        <div class="prq-toolbar">
            <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;width:100%;">
                <label>日期</label>
                <input type="date" id="fDateFrom" max="9999-12-31" style="width:132px;">
                <span>～</span>
                <input type="date" id="fDateTo" max="9999-12-31" style="width:132px;">
                <label>機台</label>
                <select id="fMachine" data-eg-filter="輸入機台名稱篩選…" style="min-width:100px;width:100px;">
                    <option value="">（全部）</option>
                </select>
                <label>備註</label>
                <input type="text" id="fRemark" placeholder="關鍵字" style="width:90px;">
                <label>類型</label>
                <select id="fSource" style="width:100px;">
                    <option value="">（全部）</option>
                    <option value="PARTIAL">補加工</option>
                    <option value="TEMP">臨時加工</option>
                </select>
                <button id="btnClear"><i class="fa fa-eraser"></i> 清除篩選(查全部)</button>
                <?php if ($prq_can_qab_open): ?>
                <button id="btnQabBatch" class="btn-warm" style="margin-left:auto;" disabled><i class="fa fa-file-text-o"></i> 批次補開異常單(<span id="qabSelCount">0</span>)</button>
                <?php endif; ?>
                <button id="btnPrint"<?php if (!$prq_can_qab_open) echo ' style="margin-left:auto;"'; ?>><i class="fa fa-print"></i> 列印</button>
                <button id="btnExportCsv"><i class="fa fa-file-excel-o"></i> 匯出CSV</button>
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;width:100%;margin-top:6px;padding-top:6px;border-top:1px dashed #EADFC8;">
                <label style="margin-left:0;">工單(BOM)號碼</label>
                <input type="text" id="fBomNo" list="prqBomList" placeholder="工單號碼（可輸入部分字元）" style="width:150px;">
                <datalist id="prqBomList"></datalist>
                <label>料號</label>
                <input type="text" id="fPartNo" list="prqPartList" placeholder="料號關鍵字（可輸入部分字元）" style="width:180px;">
                <datalist id="prqPartList"></datalist>
                <label>人員</label>
                <input type="text" id="fPerson" list="prqPeopleList" placeholder="架機或生產人員姓名（目前篩選結果內才會出現在建議清單）" style="width:280px;">
                <datalist id="prqPeopleList"></datalist>
                <span style="margin-left:auto;display:flex;align-items:center;gap:6px;">
                    <label style="margin-left:0;">列印AS文件</label>
                    <!-- 表頭表單名稱與頁尾右下編號皆由綁定推導，一律唯讀反灰不給手填（ai-rules/16 第一之三節） -->
                    <input type="text" id="asDocLabel" readonly data-eg-skip="1" value="尚未綁定"
                        title="列印時：表頭顯示這份 AS 文件的表單名稱、頁尾右下角印文件編號（四階文件自動附加版次）。由綁定推導，不可手填。"
                        style="width:270px;background:#F3ECDF;color:#8a6d45;cursor:default;">
                    <button id="btnAsDocBind" style="display:none;"><i class="fa fa-link"></i> 變更綁定</button>
                    <button id="btnMachineFmt" title="設定「機台」欄要顯示機台主檔的哪些欄位（可多欄位複合，例：現場編號_機台名稱）"><i class="fa fa-sliders"></i> 機台顯示設定</button>
                </span>
            </div>
        </div>

        <div class="prq-stat">
            <span>共 <b id="statTotal">0</b> 筆</span>
    <span style="color:#b5762a;font-size:12px;"><i class="fa fa-hand-pointer-o"></i> 點選日期按鈕可查看該筆報工詳細內容</span>
            <label style="margin-left:auto;">每頁</label>
            <select id="pageSizeSel" style="height:28px;">
                <option value="5">5</option>
                <option value="10">10</option>
                <option value="20" selected>20</option>
                <option value="50">50</option>
            </select>
            <span>筆</span>
        </div>

        <div class="prq-table-wrap">
            <table class="prq-table" id="prqTable">
                <thead><tr>
                    <th class="prq-ck-col"<?php if (!$prq_can_qab_open) echo ' style="display:none"'; ?>><input type="checkbox" id="ckAll"></th>
                    <th>日期</th><th>製程</th><th class="t-left">機台</th><th class="t-left">製令</th><th class="t-left">料號</th><th>客戶</th>
                    <th>架機人員</th><th>架機時間</th><th>生產人員</th><th>生產時間</th><th>良品</th><th>NG</th><th>加工總數</th><th>完工</th><th>加工面</th><th class="t-left">備註</th>
                    <th>異常單</th>
                </tr></thead>
                <tbody id="prqTbody"><tr><td colspan="18" class="prq-empty">請設定篩選條件後查詢</td></tr></tbody>
            </table>
        </div>
        <div class="prq-pager" id="prqPager"></div>

        <!-- ══ 生管排序紀錄與依序分析 ══ -->
        <div id="planView" style="display:none;">
            <div class="prq-toolbar"><div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;width:100%;">
                <label>日期</label>
                <input type="date" id="pvFrom" max="9999-12-31" style="width:132px;"><span>～</span><input type="date" id="pvTo" max="9999-12-31" style="width:132px;">
                <label>製程大類</label><select id="pvType" style="min-width:110px;"><option value="0">全部</option></select>
                <button type="button" id="pvGo"><i class="fa fa-search"></i> 查詢</button>
                <span id="pvMsg" style="color:#8a6d45;font-size:12px;"></span>
            </div></div>
            <div id="pvSummary" style="display:flex;flex-wrap:wrap;gap:10px;margin:8px 0;"></div>
            <div style="font-size:12px;color:#8a6d45;margin-bottom:4px;">判定方式：每一道製程的「開工」（第一筆報工的架機開始時間）對照<b>開工當下生效的生管排序</b>。排在它前面的製程到它開工時還沒開工、也沒完工＝<b>跳過</b>，只要跳過 ≥1 筆就算未依序。生管排在前面的製程可能缺料或缺機台，所以「未依序」是請你去了解原因的提示，不等於現場違規。</div>
            <h4 style="margin:10px 0 4px;">現場是否依照順序加工</h4>
            <div class="prq-table-wrap"><table class="prq-table" id="pvTable">
                <thead><tr><th>開工時間</th><th>製程大類</th><th class="t-left">製令</th><th>製程</th><th>當時排定</th><th class="t-left">跳過了哪些（排在前面卻還沒開工）</th><th>判定</th></tr></thead>
                <tbody id="pvBody"><tr><td colspan="7" class="prq-empty">請按查詢</td></tr></tbody>
            </table></div>
            <h4 style="margin:14px 0 4px;">生管排序紀錄（每次實際有變動才記一筆）</h4>
            <div class="prq-table-wrap"><table class="prq-table" id="pvLogTable">
                <thead><tr><th>修改時間</th><th>修改人</th><th>製程大類</th><th>筆數</th><th class="t-left">順序（BOM／製程；急＝生管急件、預＝預排）</th></tr></thead>
                <tbody id="pvLogBody"><tr><td colspan="5" class="prq-empty">請按查詢</td></tr></tbody>
            </table></div>
        </div>
    </div>
</div>
</div>

<!-- ══ 單筆報工詳細內容 Modal（唯讀） ══ -->
<div class="prq-mask" id="rdMask"><div class="prq-modal" style="max-width:640px;">
    <div class="m-head"><span><i class="fa fa-file-text-o"></i> 報工紀錄詳細內容</span><span class="m-close" onclick="document.getElementById('rdMask').style.display='none'">✕</span></div>
    <div class="m-body" id="rdBody"></div>
</div></div>

<!-- ══ 機台顯示設定 Modal ══ -->
<div class="prq-mask" id="mfMask"><div class="prq-modal">
    <div class="m-head"><span><i class="fa fa-sliders"></i> 機台顯示設定</span><span class="m-close" onclick="document.getElementById('mfMask').style.display='none'">✕</span></div>
    <div class="m-body">
        <p style="font-size:13px;color:#5b3a1e;margin:0 0 10px;">
            設定本頁「機台」欄（含篩選下拉、列印版、匯出CSV）要顯示<b>機台設備一覽表</b>裡的哪些欄位。
            勾選多個欄位就會用下方的分隔字元串起來，例如勾「現場編號」＋「機台名稱」＝<code>EG-049_CNC內外徑複合磨床</code>。
            該機台若某個欄位是空的會自動略過，全部都空時退回顯示機台名稱。<b>設定是全站共用的一份</b>，不分使用者。
        </p>
        <div style="font-size:13px;color:#5b3a1e;margin-bottom:4px;">顯示欄位與順序（勾選＝顯示，用 ↑↓ 調整先後）</div>
        <div id="mfList" style="border:1px solid #E8D5B5;border-radius:6px;background:#FDF8EF;padding:4px 8px;"></div>
        <div style="display:flex;align-items:center;gap:8px;margin-top:10px;">
            <label style="font-size:13px;color:#5b3a1e;margin:0;">分隔字元</label>
            <input type="text" id="mfSep" maxlength="5" style="width:70px;height:28px;border:1px solid #D8BE93;border-radius:4px;padding:0 8px;text-align:center;">
            <span style="font-size:12px;color:#8a6d45;">最多 5 個字元（可用 _ 、-、空白…）</span>
        </div>
        <div style="margin-top:10px;padding:8px 10px;border:1px dashed #D8BE93;border-radius:6px;background:#fff;">
            <span style="font-size:12px;color:#8a6d45;">即時預覽（以現有機台資料為例）：</span>
            <b id="mfPreview" style="color:#8A5A2B;">—</b>
        </div>
        <div id="mfErr" style="color:#DD5138;font-size:12px;min-height:16px;margin-top:6px;"></div>
    </div>
    <div class="m-foot">
        <button id="mfSaveBtn" onclick="saveMachineFmt()"><i class="fa fa-save"></i> 儲存</button>
    </div>
</div></div>

<!-- ══ 補開品質異常單：選擇開立日期 Modal ══ -->
<?php if ($prq_can_qab_open): ?>
<div class="prq-mask" id="qabDateMask"><div class="prq-modal">
    <div class="m-head"><span><i class="fa fa-file-text-o"></i> 補開品質異常單</span><span class="m-close" onclick="document.getElementById('qabDateMask').style.display='none'">✕</span></div>
    <div class="m-body">
        <p style="font-size:13px;color:#5b3a1e;margin:0 0 10px;">
            系統會依這些報工所屬的站別分組，同一站只開一張單，把該站目前累積、尚未歸入任何異常單的NG全部加總（可能不只您勾選的這幾筆）；開單人會依報工人員所屬部門自動解析現場主管。
        </p>
        <div id="qabDateList" style="border:1px solid #E8D5B5;border-radius:6px;background:#FDF8EF;padding:6px 10px;font-size:12px;color:#5b3a1e;max-height:180px;overflow-y:auto;"></div>
        <div style="display:flex;align-items:center;gap:8px;margin-top:12px;">
            <label style="font-size:13px;color:#5b3a1e;margin:0;white-space:nowrap;">開立日期</label>
            <input type="date" id="qabDateInput" style="height:30px;border:1px solid #D8BE93;border-radius:4px;padding:0 8px;">
        </div>
        <div style="font-size:12px;color:#8a6d45;margin-top:4px;">可選範圍：這批NG最後一次報工日期（含當天）～今天，且僅能選工作日；若跨多個站別，以日期較晚的那個站別為下限。例如最早 8/1 NG、最晚 8/10 NG、今天是 9/1，開立日期可選 8/10～9/1 之間的工作日。</div>
        <div id="qabDateErr" style="color:#DD5138;font-size:12px;min-height:16px;margin-top:6px;"></div>
    </div>
    <div class="m-foot">
        <button id="qabDateConfirmBtn"><i class="fa fa-check"></i> 確定補開</button>
    </div>
</div></div>
<?php endif; ?>

<div class="prq-mask" id="helpUseMask"><div class="prq-modal">
    <div class="m-head"><span><i class="fa fa-question-circle"></i> 報工紀錄查詢列印 使用說明</span><span class="m-close" onclick="document.getElementById('helpUseMask').style.display='none'">✕</span></div>
    <div class="m-body help-doc">
        <h4>功能說明</h4>
        <p>逐筆列出「加工排程看板」每一筆報工紀錄（含臨時加工），供查找特定日期/人員/製程/機台的報工內容並列印或匯出，與看板上「查詢已報工工單」跳窗（依工單彙總、用於恢復任務/改綁BOM）用途不同、互不影響。</p>
        <h4>操作步驟</h4>
        <ul>
            <li>上方篩選可組合使用：製程大類（頁籤按鈕，比照排程看板「查詢已報工工單」的分類方式）、日期區間、機台、工單(BOM)號碼、料號、人員（同時比對架機/生產人員）、備註關鍵字；<b>文字類篩選框輸入內容即時篩選，不需要另外按查詢鈕</b>，日期/機台則選定當下立即查詢。</li>
            <li>製程大類、機台、工單、料號、人員的可選清單會依「目前其餘篩選條件」動態連動——只列真的有資料的選項，選了製程大類會連動縮小機台/工單/料號/人員清單，反之亦然。</li>
            <li><b>工單(BOM)號碼</b>可直接打字（部分字元即可），也可從建議清單挑選；<b>臨時加工（無綁定工單）沒有工單號碼，只要有指定工單篩選，臨時加工的紀錄就不會出現在結果中</b>。</li>
            <li><b>料號</b>可直接打字（部分字元即可，例如打 <code>RC016</code> 就找得到 <code>RC016011-02</code>），也可從輸入框的建議清單挑選；建議清單只列目前篩選條件下真的有報工紀錄的料號、最多 500 筆，超過的部分仍可自行打字查得到。</li>
            <li>日期區間預設近30天；按「清除篩選(查全部)」可清空所有條件、改查全部歷史資料。</li>
            <li>列表分頁顯示（避免一次載入全部拖慢速度），可調整每頁筆數。</li>
            <li>「列印」「匯出CSV」皆依目前篩選條件抓「全部」符合筆數（不受分頁限制）。</li>
            <li>列印前可先確認右側「列印AS文件」顯示的綁定文件；具修改權限者按「變更綁定」即可用文件編號或名稱關鍵字搜尋、改綁其他 AS 文件。</li>
            <li><b>機台顯示設定</b>（工具列右下）：可決定「機台」欄要顯示<b>機台設備一覽表</b>裡的哪些欄位——機台名稱／現場編號／財產編號／機型／機台種類／製造商／規格，
                可勾多個並用 ↑↓ 排先後、自訂分隔字元，跳窗內有即時預覽。例如勾「現場編號」＋「機台名稱」就會顯示成 <code>EG-049_CNC內外徑複合磨床</code>。</li>
            <li><b>補開異常單</b>（限品質異常單管理員）：NG大於0且尚未歸入任何異常單的報工列會出現「補開」鈕，也可勾選多筆按工具列「批次補開異常單」；系統會依這些報工所屬的站別分組，<b>同一站只開一張單，把該站目前累積、尚未歸入任何異常單的NG全部加總</b>（可能不只您選到的這幾筆）。按下後會先跳窗預覽各站累積的期間與數量，再選擇<b>開立日期</b>——可選範圍是「這批最後一次NG報工日期（含當天）～今天」的工作日，<b>不可早於NG日期</b>，跨站時取日期較晚的那一站當下限。</li>
            <li><b>異常單欄</b>：已開單者顯示單號＋狀態，只分「處理中」與「已結案（括號內是最終結果，如：報廢／重工／特採，總經理裁示優先於主管處置方式）」兩種，細節請點單號進去看；<b>異常單若被刪除，這一欄會自動退回「補開」，該站的NG會重新變成未歸入狀態，可以重新補開或等下次完工自動累積開單</b>。</li>
        </ul>
        <h4>重要行為/常見疑問</h4>
        <div class="tip">若篩選結果筆數較多（超過3000筆），列印/匯出前會先跳出確認提示，避免不小心產生過大的列印工作。</div>
        <ul>
            <li>臨時加工（無綁定工單）的「製令」欄會顯示「臨時加工」、「料號」欄留空，客戶欄改顯示加工原因；<b>因為沒有料號，只要有指定料號篩選，臨時加工的紀錄就不會出現在結果中</b>。</li>
            <li><b>雙擊「製令」或「料號」欄的內容</b>可直接把該筆的值帶入上方對應的篩選框並立即查詢，不必自己打字或從建議清單挑選；臨時加工的空白格不可雙擊帶入。</li>
            <li>「架機人員」＝原「設置人員」正名；架機/生產時間欄留空代表該筆報工未填該項時間。</li>
            <li><b>良品／NG／加工總數</b>：「良品」是該筆報工填寫的完成數量，「NG」取自該筆報工登記的 NG 明細加總（可能有多筆不同 NG 原因），「加工總數」＝良品＋NG，列表、列印、匯出CSV 三處口徑一致；NG 大於 0 時列表上會以紅字標示提醒。</li>
            <li><b>列印版的 AS 文件編號</b>：綁定後，列印時大標題下方那一行會自動改印該 AS 文件的<b>表單名稱</b>，頁尾<b>右下角每一頁</b>都會印出<b>文件編號</b>（四階文件會自動附加版次，例 2-PM-01-01A）。未綁定時表頭退回顯示「報工紀錄查詢列印」、右下角不印編號。</li>
            <li>本頁列印屬「多筆彙總的清單型列印」，印的是<b>當下現況</b>，所以文件版次一律取目前最新版，不會依報工日期回推舊版次。</li>
            <li>編號與表單名稱都直接取自 AS 文件管理主檔，日後該文件改名或改版，本頁列印會自動跟著變，不需回來改設定。</li>
            <li>機台顯示設定是<b>全站共用的一份</b>（不是每個人各自一份），改完所有人看到的都一樣；列表、機台篩選下拉、列印版、匯出CSV 四處會同時套用。
                若某台機器的設定欄位是空的會自動略過該欄，全部都空時退回顯示機台名稱，不會出現空白或一串分隔符號。</li>
            <li>機台的現場編號、財產編號等欄位本身在<b>「機台設備一覽表」</b>維護，本頁只負責顯示，不會也不能在這裡修改機台資料。</li>
        </ul>
        <h4>設定入口</h4>
        <p>報工資料無需另外設定，即時取自報工系統。列印用的 AS 文件編號綁定在本頁工具列右側「列印AS文件 → 變更綁定」；文件本身（名稱、編號、版次）於「AS 文件管理」維護。
           機台顯示格式在本頁工具列右側「機台顯示設定」；機台主檔欄位（現場編號、財產編號、機型、製造商…）於「機台設備一覽表」維護。</p>
        <h4>權限角色</h4>
        <p>凡對「加工排程看板」（測試功能）具有任一權限（檢視/新增/修改/刪除）者即可使用本頁查詢與列印。<b>變更 AS 文件綁定</b>與<b>機台顯示設定</b>則另需<b>修改(U)或全權(A)</b>權限，其餘人只看得到目前設定內容、不能更動（後端也會再擋一次，不是只擋畫面）。</p>
    </div>
    <div class="m-foot"><button onclick="document.getElementById('helpUseMask').style.display='none'">我知道了</button></div>
</div></div>

<script src="../../resource/js/jquery.min.js"></script>
<script src="../../resource/js/bootstrap.min.js"></script>
<script src="../../resource/js/nprogress.js"></script>
<script src="../../resource/js/custom.min.js"></script>
<script src="../../resource/js/eg_input_rules.js?v=<?= @filemtime(__DIR__ . '/../../resource/js/eg_input_rules.js') ?>"></script>
<script src="../../resource/js/eg_date_fmt.js?v=<?= @filemtime(__DIR__ . '/../../resource/js/eg_date_fmt.js') ?>"></script>
<script src="../../resource/js/eg_asdoc_picker.js?v=<?= @filemtime(__DIR__ . '/../../resource/js/eg_asdoc_picker.js') ?>"></script>
<script>
$(document).ready(function(){
    var $am = $('#sidebar-menu .nav.side-menu > li.active');
    if ($am.length) { $am.removeClass('active').find('ul.child_menu').hide(); $am.find('li.current-page').removeClass('current-page'); }
    $('#sidebar-menu').css('visibility','visible');
});

var COMPANY = '';
var lastTotal = 0;
var curPage = 1;
var curProcess = ''; // 製程改用「製程大類」頁籤按鈕，不再是逐一製程 <select>，用全域變數記目前選中的 process_type_id
var PRQ_CAN_QAB = <?= $prq_can_qab_open ? 'true' : 'false' ?>; // 是否看得到「補開異常單」勾選欄與批次鈕
var qabSelected = {}; // report_id => true，跨頁換頁仍保留（比照鐵律6 點開即刷新的精神：勾選的是資料不是DOM狀態）

function esc(s){ return $('<div>').text(s==null?'':String(s)).html(); }

function todayStr(){ var d=new Date(); return d.toISOString().substr(0,10); }
function addDaysStr(days){ var d=new Date(); d.setDate(d.getDate()+days); return d.toISOString().substr(0,10); }
function hm(dt){ // 只取 HH:MM
    if (!dt) return '';
    var m = String(dt).match(/(\d{2}):(\d{2})/);
    return m ? (m[1]+':'+m[2]) : '';
}
function timeRange(s, e){
    var a = hm(s), b = hm(e);
    if (!a && !b) return '-';
    return a + '~' + b;
}

// 預設近30天
$('#fDateFrom').val(addDaysStr(-29));
$('#fDateTo').val(todayStr());

function curFilters(){
    return {
        date_from: $('#fDateFrom').val(),
        date_to: $('#fDateTo').val(),
        process_type_id: curProcess,
        machine_id: $('#fMachine').val(),
        bom: $.trim($('#fBomNo').val()),
        d_id: $.trim($('#fPartNo').val()),
        person: $.trim($('#fPerson').val()),
        remark: $.trim($('#fRemark').val()),
        source: $('#fSource').val()
    };
}

function rowToTr(r){
    var isTemp = r.report_source === 'TEMP';
    var bomTxt = isTemp ? '臨時加工' : esc(r.bom);
    var didTxt = isTemp ? '' : esc(r.d_id);
    var custTxt = isTemp ? esc(r.source_reason || '') : esc(r.Client_Name);
    var okQty = parseInt(r.produced_qty, 10) || 0;
    var ngQty = parseInt(r.ng_qty, 10) || 0;
    var rid = parseInt(r.report_id, 10) || 0;

    // 勾選欄：只有 NG>0 且尚未開單的列才給勾（沒有 NG 的列勾了也沒意義；已開單的列不該重複補開）
    var ckHtml = '';
    if (ngQty > 0 && !r.abnormal_order_id) {
        var checked = qabSelected[rid] ? ' checked' : '';
        ckHtml = '<input type="checkbox" class="qab-ck" data-rid="' + rid + '"' + checked + '>';
    }

    // 異常單狀態：已開單顯示單號連結＋狀態（只分「處理中」／「已結案(結果)」兩種，2026-09-24 使用者交辦，
    // 細節狀態請到異常單本身看）；NG>0未開單顯示「補開」鈕；NG=0不顯示。異常單被刪除後 abnormal_order_id
    // 會被後端清空（見 QaAbnormal_API.php order_delete），這裡就會自動退回「補開」而不是繼續連著死連結。
    var abnHtml = '';
    if (r.abnormal_order_id) {
        var abnStatusTxt = r.abn_closed ? ('已結案' + (r.abn_final_label ? '(' + esc(r.abn_final_label) + ')' : '')) : '處理中';
        abnHtml = '<a href="../QA/qa_abnormal_form.php?id=' + r.abnormal_order_id + '" target="_blank">' + esc(r.abnormal_order_no || ('#' + r.abnormal_order_id)) + '</a>'
                + ' <span style="font-size:11px;color:' + (r.abn_closed ? '#8A5A2B' : '#b5762a') + ';">' + abnStatusTxt + '</span>';
    } else if (ngQty > 0 && PRQ_CAN_QAB) {
        abnHtml = '<button class="btn-warm qab-open-one" data-rid="' + rid + '" style="height:22px;padding:0 8px;font-size:12px;">補開</button>';
    } else if (ngQty > 0) {
        abnHtml = '<span class="text-muted" style="font-size:12px;">尚未開單</span>';
    }

    return '<tr>'
        + '<td class="prq-ck-col"' + (PRQ_CAN_QAB ? '' : ' style="display:none"') + '>' + ckHtml + '</td>'
        + '<td><a href="#" class="prq-detail" data-rid="' + rid + '" title="點開查看這筆報工的詳細內容">' + esc(egFmtDate(r.report_date)) + '</a></td>'
        + '<td>' + esc(r.ProcessName) + '</td>'
        + '<td class="t-left">' + esc(r.machine_label || r.machine) + '</td>'
        + '<td class="t-left bom-cell"' + (isTemp ? '' : ' data-bom="' + esc(r.bom || '') + '"') + '>' + (isTemp ? '<span class="prq-temp-tag"><i class="fa fa-bolt"></i> 臨時加工</span>' : bomTxt) + '</td>'
        + '<td class="t-left part-cell"' + (isTemp ? '' : ' data-did="' + esc(r.d_id || '') + '"') + '>' + didTxt + '</td>'
        + '<td>' + custTxt + '</td>'
        + '<td>' + esc(r.setup_user) + '</td>'
        + '<td>' + esc(timeRange(r.setup_start_time, r.setup_end_time)) + '</td>'
        + '<td>' + esc(r.prod_user) + '</td>'
        + '<td>' + esc(timeRange(r.production_start_time, r.production_end_time)) + '</td>'
        + '<td>' + okQty + '</td>'
        + '<td' + (ngQty > 0 ? ' style="color:#DD5138;font-weight:bold;"' : '') + '>' + ngQty + '</td>'
        + '<td>' + (okQty + ngQty) + '</td>'
        + '<td>' + (r.is_finished ? '是' : '否') + '</td>'
        + '<td>' + esc(r.process_face || '-') + '</td>'
        + '<td class="t-left">' + (r.report_source === 'PARTIAL' ? '<span class="prq-partial-tag"><i class="fa fa-wrench"></i> 補加工</span> ' : '') + esc(r.remark || '') + '</td>'
        + '<td>' + abnHtml + '</td>'
        + '</tr>';
}

function qabUpdateSelCount(){
    var n = 0;
    for (var k in qabSelected) if (qabSelected[k]) n++;
    $('#qabSelCount').text(n);
    $('#btnQabBatch').prop('disabled', n === 0);
}

function renderPager(total, page, pageSize){
    var pages = Math.max(1, Math.ceil(total / pageSize));
    var $p = $('#prqPager').empty();
    $p.append('<span class="pg-info">第 ' + page + ' / ' + pages + ' 頁</span>');
    var $prev = $('<button><i class="fa fa-chevron-left"></i></button>').prop('disabled', page<=1).on('click', function(){ loadList(page-1); });
    $p.append($prev);
    var from = Math.max(1, page-2), to = Math.min(pages, from+4);
    from = Math.max(1, Math.min(from, to-4));
    for (var i=from; i<=to; i++){
        var $b = $('<button>'+i+'</button>');
        if (i===page) $b.addClass('cur');
        $b.on('click', (function(pn){ return function(){ loadList(pn); }; })(i));
        $p.append($b);
    }
    var $next = $('<button><i class="fa fa-chevron-right"></i></button>').prop('disabled', page>=pages).on('click', function(){ loadList(page+1); });
    $p.append($next);
}

function loadList(page){
    page = page || 1;
    curPage = page;
    var f = curFilters();
    f.action = 'list';
    f.page = page;
    f.page_size = $('#pageSizeSel').val();
    $('#prqTbody').html('<tr><td colspan="18" class="prq-empty"><i class="fa fa-spinner fa-spin"></i> 載入中...</td></tr>');
    $.post('', f, function(res){
        if (!res.success){ $('#prqTbody').html('<tr><td colspan="18" class="prq-empty">' + esc(res.message||'查詢失敗') + '</td></tr>'); return; }
        lastTotal = res.total;
        $('#statTotal').text(res.total);
        if (!res.rows.length){
            $('#prqTbody').html('<tr><td colspan="18" class="prq-empty">查無符合條件的報工紀錄</td></tr>');
        } else {
            $('#prqTbody').html(res.rows.map(rowToTr).join(''));
        }
        $('#ckAll').prop('checked', false);
        qabUpdateSelCount();
        renderPager(res.total, res.page, res.page_size);
    }, 'json');
}

// ── 動態連動篩選（facet）：製程大類頁籤／機台下拉／人員建議清單，皆依「目前其餘篩選條件」重新計算 ──
// 製程按鈕比照 process_schedule.php「查詢已報工工單」以製程大類(process_type)為單位，不是逐一製程。
// 只列有資料的選項；若目前選中的大類/機台在新清單裡消失了(跟其他篩選兜不出資料)，自動改回「全部」。
function renderProcessTabs(list){
    var $t = $('#processTabs').empty();
    var total = 0;
    list.forEach(function(p){ total += p.cnt; });
    $('<button class="prq-tab' + (curProcess===''?' active':'') + '">全部（' + total + '）</button>')
        .on('click', function(){ curProcess=''; applyFilters(); }).appendTo($t);
    var stillValid = false;
    list.forEach(function(p){
        var tid = String(p.process_type_id);
        if (tid === curProcess) stillValid = true;
        $('<button class="prq-tab' + (tid===curProcess?' active':'') + '">' + esc(p.category_name || '（未分類）') + '（' + p.cnt + '）</button>')
            .on('click', function(){ curProcess=tid; applyFilters(); }).appendTo($t);
    });
    if (curProcess !== '' && !stillValid) curProcess = ''; // 跟其他篩選兜不出資料，自動改回全部
    renderPartialStat(list);
}
// 補加工比例：選了製程大類就看該大類，沒選看全部（依目前日期區間與其他篩選條件）
function renderPartialStat(list){
    var rows = curProcess === '' ? list : list.filter(function(p){ return String(p.process_type_id) === curProcess; });
    var total = 0, partial = 0, okQty = 0, pOk = 0;
    rows.forEach(function(p){
        total += parseInt(p.cnt, 10) || 0; partial += parseInt(p.partial_cnt, 10) || 0;
        okQty += parseFloat(p.ok_qty) || 0; pOk += parseFloat(p.partial_ok_qty) || 0;
    });
    var name = '全部製程大類';
    if (curProcess !== '' && rows.length) name = rows[0].category_name || '（未分類）';
    var pct = total ? (partial / total * 100) : 0;
    var h = '<span class="ps-main"><i class="fa fa-wrench"></i> 補加工比例（' + esc(name) + '）：<b>' + pct.toFixed(1) + '%</b></span>'
          + '<span class="ps-bar"><i style="width:' + Math.min(100, pct).toFixed(1) + '%"></i></span>'
          + '<span>補加工 <b>' + partial + '</b> 筆 ／ 總報工 <b>' + total + '</b> 筆</span>'
          + '<span class="ps-sub">補加工良品 ' + Math.round(pOk) + ' ／ 總良品 ' + Math.round(okQty)
          + (okQty > 0 ? '（' + (pOk / okQty * 100).toFixed(1) + '%）' : '') + '</span>';
    if (curProcess === '' && list.length > 1) {
        var parts = list.filter(function(p){ return (parseInt(p.partial_cnt, 10) || 0) > 0; }).map(function(p){
            var c = parseInt(p.cnt, 10) || 0, pc = parseInt(p.partial_cnt, 10) || 0;
            return esc(p.category_name || '（未分類）') + ' ' + pc + '/' + c + '（' + (c ? (pc / c * 100).toFixed(1) : '0.0') + '%）';
        });
        if (parts.length) h += '<span class="ps-sub">各大類：' + parts.join('　') + '</span>';
    }
    $('#partialStat').html(h);
}
function renderMachineOptions(list){
    var $sel = $('#fMachine');
    var cur = $sel.val();
    var html = '<option value="">（全部）</option>';
    var stillValid = false;
    list.forEach(function(m){
        var id = String(m.machine_id);
        if (id === cur) stillValid = true;
        html += '<option value="' + id + '">' + esc(m.machine_label || m.machine) + '（' + m.cnt + '）</option>';
    });
    $sel[0].innerHTML = html;
    $sel.val(stillValid ? cur : '');
    if ($sel[0].egFilterResnap) $sel[0].egFilterResnap();
}
function renderPartDatalist(list){
    $('#prqPartList').html(list.map(function(d){ return '<option value="' + esc(d) + '">'; }).join(''));
}
function renderBomDatalist(list){
    $('#prqBomList').html(list.map(function(d){ return '<option value="' + esc(d) + '">'; }).join(''));
}
function renderPeopleDatalist(list){
    $('#prqPeopleList').html(list.map(function(nm){ return '<option value="' + esc(nm) + '">'; }).join(''));
}

function refreshFacets(cb){
    var f = curFilters();
    f.action = 'get_facets';
    $.post('', f, function(res){
        if (res.success){
            renderProcessTabs(res.processes || []);
            renderMachineOptions(res.machines || []);
            renderPartDatalist(res.parts || []);
            renderPeopleDatalist(res.people || []);
            renderBomDatalist(res.boms || []);
        }
        if (cb) cb();
    }, 'json');
}

function applyFilters(){ refreshFacets(function(){ loadList(1); }); }

// 篩選框輸入內容即時篩選（不需要另外按查詢），文字輸入框加短暫防抖避免每敲一鍵就打一次 API
var applyFiltersTimer = null;
function applyFiltersDebounced(){
    clearTimeout(applyFiltersTimer);
    applyFiltersTimer = setTimeout(applyFilters, 350);
}
['#fDateFrom','#fDateTo','#fMachine','#fSource'].forEach(function(sel){
    $(sel).on('change', applyFilters);
});
['#fBomNo','#fPartNo','#fPerson','#fRemark'].forEach(function(sel){
    $(sel).on('input', applyFiltersDebounced);
    $(sel).on('keyup', function(e){ if (e.key==='Enter'){ clearTimeout(applyFiltersTimer); applyFilters(); } });
});
$('#pageSizeSel').on('change', function(){ loadList(1); });

// 雙擊「製令」或「料號」欄的內容：帶入上方對應篩選框並立即查詢（臨時加工沒有值不會有 data 屬性，雙擊無作用）
$('#prqTbody').on('dblclick', 'td.bom-cell', function(){
    var v = $(this).attr('data-bom');
    if (!v) return;
    clearTimeout(applyFiltersTimer);
    $('#fBomNo').val(v);
    applyFilters();
});
$('#prqTbody').on('dblclick', 'td.part-cell', function(){
    var v = $(this).attr('data-did');
    if (!v) return;
    clearTimeout(applyFiltersTimer);
    $('#fPartNo').val(v);
    applyFilters();
});

// 點跳窗外的空白處自動關閉詳情
$('#rdMask').on('mousedown', function(e){ if (e.target === this) $(this).hide(); });
// 點日期開啟單筆報工詳細內容（唯讀）
$('#prqTbody').on('click', 'a.prq-detail', function(e){
    e.preventDefault();
    var rid = $(this).attr('data-rid');
    $('#rdBody').html('<div class="prq-empty">載入中…</div>');
    $('#rdMask').show();
    $.post('', { action: 'report_detail', report_id: rid }, function(res){
        if (!res || !res.success) { $('#rdBody').html('<div class="prq-empty">' + esc((res && res.message) || '載入失敗') + '</div>'); return; }
        var r = res.report, isTemp = r.report_source === 'TEMP';
        var ok = parseInt(r.produced_qty, 10) || 0, ng = parseInt(r.ng_qty, 10) || 0;
        function row(k, v){ return '<tr><th style="width:110px;text-align:left;background:#FBF6EC;">' + k + '</th><td class="t-left">' + v + '</td></tr>'; }
        var h = '<table class="prq-table" style="white-space:normal;">'
            + row('報工日期', esc(egFmtDate(r.report_date)))
            + row('製程', esc(r.ProcessName || ''))
            + row('機台', esc(r.machine_label || r.machine || ''))
            + row('製令／料號', isTemp ? '臨時加工' : (esc(r.bom || '') + '　' + esc(r.d_id || '')))
            + row('客戶', isTemp ? esc(r.source_reason || '') : esc(r.Client_Name || ''))
            + row('架機', esc(r.setup_user || '-') + '　' + esc(timeRange(r.setup_start_time, r.setup_end_time)))
            + row('生產', esc(r.prod_user || '-') + '　' + esc(timeRange(r.production_start_time, r.production_end_time)))
            + row('良品／NG／總數', ok + ' ／ <span style="color:' + (ng > 0 ? '#DD5138' : 'inherit') + ';font-weight:bold;">' + ng + '</span> ／ ' + (ok + ng))
            + row('本站完工', r.is_finished ? '是' : '否')
            + row('加工面', esc(r.process_face || '-'))
            + row('備註', esc(r.remark || ''))
            + '</table>';
        if (res.ng_list && res.ng_list.length) {
            h += '<div style="margin:10px 0 4px;font-weight:bold;color:#8A5A2B;">NG 紀錄</div><table class="prq-table"><thead><tr><th>原因</th><th>數量</th><th class="t-left">備註</th></tr></thead><tbody>';
            res.ng_list.forEach(function(n){ h += '<tr><td>' + esc(n.ng_txt) + '</td><td>' + esc(n.ng_qty) + '</td><td class="t-left">' + esc(n.ng_remark || '') + '</td></tr>'; });
            h += '</tbody></table>';
        }
        if (r.abnormal_order_id) {
            h += '<div style="margin-top:10px;">異常單：<a href="../QA/qa_abnormal_form.php?id=' + r.abnormal_order_id + '" target="_blank">' + esc(r.abnormal_order_no || ('#' + r.abnormal_order_id)) + '</a>'
               + ' <span style="font-size:12px;color:#b5762a;">' + (r.abn_closed ? '已結案' + (r.abn_final_label ? '(' + esc(r.abn_final_label) + ')' : '') : '處理中') + '</span></div>';
        }
        $('#rdBody').html(h);
    }, 'json').fail(function(){ $('#rdBody').html('<div class="prq-empty">載入失敗</div>'); });
});

$('#btnClear').on('click', function(){
    $('#fDateFrom, #fDateTo, #fBomNo, #fPartNo, #fPerson, #fRemark, #fSource').val('');
    curProcess = '';
    var sel = document.getElementById('fMachine');
    var box = sel.previousElementSibling;
    if (box && box.className && box.className.indexOf('eg-filter-box') >= 0) box.value = '';
    sel.value = '';
    applyFilters();
});

function confirmLargeResult(actionLabel){
    if (lastTotal > 3000){
        return confirm('目前篩選結果共 ' + lastTotal + ' 筆，資料量較大，' + actionLabel + '可能需要一些時間，是否仍要繼續？');
    }
    return true;
}

// ── 列印：抓「全部」符合篩選條件的資料，開新視窗列印（不受分頁限制）──
$('#btnPrint').on('click', function(){
    if (!confirmLargeResult('列印')) return;
    var f = curFilters();
    f.action = 'get_print';
    $.post('', f, function(res){
        if (!res.success){ alert(res.message||'載入失敗'); return; }
        var dateTxt = (f.date_from||f.date_to) ? ((f.date_from||'不限')+' ～ '+(f.date_to||'不限')) : '不限日期(全部)';
        var sub = '共 ' + res.total + ' 筆｜日期：' + dateTxt + '｜列印日期：' + egFmtDate(todayStr());
        // 表頭＝綁定 AS 文件的表單名稱（禁寫死）；未綁定才退回本頁預設標題（ai-rules/16 第一之二節）
        var docTitle = res.as_doc_name || '報工紀錄查詢列印';
        // 頁尾右下角文件編號：塞進 CSS content 前先濾掉 ' 與 \，避免撐破 CSS（ai-rules/16 第三節）
        var docNo = String(res.as_doc_no || '').replace(/['\\]/g, '');
        var body = '<div class="p-comp">' + esc(res.company_name||'') + '</div>'
                 + '<div class="p-title">' + esc(docTitle) + '</div>'
                 + '<div class="p-sub">' + esc(sub) + '</div>';
        body += '<table class="p-tb"><thead><tr><th>日期</th><th>製程</th><th>機台</th><th>製令</th><th>料號</th><th>客戶</th>'
              + '<th>架機人員</th><th>架機時間</th><th>生產人員</th><th>生產時間</th><th>良品</th><th>NG</th><th>加工總數</th><th>完工</th><th>備註</th></tr></thead><tbody>';
        res.rows.forEach(function(r){
            var isTemp = r.report_source === 'TEMP';
            var bomTxt = isTemp ? '臨時加工' : esc(r.bom);
            var didTxt = isTemp ? '' : esc(r.d_id);
            var custTxt = isTemp ? esc(r.source_reason||'') : esc(r.Client_Name);
            var okQty = parseInt(r.produced_qty, 10) || 0;
            var ngQty = parseInt(r.ng_qty, 10) || 0;
            body += '<tr><td>'+esc(egFmtDate(r.report_date))+'</td><td>'+esc(r.ProcessName)+'</td><td class="tl">'+esc(r.machine_label||r.machine)+'</td>'
                  + '<td class="tl">'+bomTxt+'</td><td class="tl">'+didTxt+'</td><td>'+custTxt+'</td>'
                  + '<td>'+esc(r.setup_user)+'</td><td>'+esc(timeRange(r.setup_start_time, r.setup_end_time))+'</td>'
                  + '<td>'+esc(r.prod_user)+'</td><td>'+esc(timeRange(r.production_start_time, r.production_end_time))+'</td>'
                  + '<td>'+okQty+'</td><td>'+ngQty+'</td><td>'+(okQty+ngQty)+'</td><td>'+(r.is_finished?'是':'否')+'</td><td class="tl">'+esc(r.remark||'')+'</td></tr>';
        });
        body += '</tbody></table>';
        if (!res.rows.length) body = body.replace('<tbody>','<tbody>').replace('</tbody></table>','</tbody></table>') + '<div style="padding:20px;color:#666;">查無符合條件的報工紀錄</div>';

        var css = 'body{font-family:"Microsoft JhengHei",sans-serif;margin:0;padding:0 6mm;color:#222;-webkit-print-color-adjust:exact;print-color-adjust:exact;}'
            + '.p-comp{font-size:22px;font-weight:bold;text-align:center;margin-bottom:1px;}'
            + '.p-title{font-size:17px;font-weight:bold;text-align:center;letter-spacing:6px;margin-bottom:2px;}'
            + '.p-sub{font-size:11px;text-align:center;color:#555;margin-bottom:10px;}'
            + 'table.p-tb{width:100%;table-layout:fixed;border-collapse:collapse;font-size:11px;margin-bottom:6px;}'
            + 'table.p-tb thead{display:table-header-group;}'
            + 'table.p-tb th,table.p-tb td{border:1px solid #666;padding:2px 4px;text-align:center;overflow-wrap:anywhere;}'
            + 'table.p-tb thead th{background:#f3ead6;}'
            + 'table.p-tb td.tl{text-align:left;word-break:break-all;}'
            + 'table.p-tb tr{break-inside:avoid;}'
            + '@page{margin:12mm 10mm 18mm;'
            + (docNo ? " @bottom-right{ content:'"+docNo+"'; font-size:9pt; color:#333; vertical-align:top; padding-top:1mm; }" : '')
            + '}';
        var w = window.open('', '_blank');
        // 開頭一定要有 <!DOCTYPE html>：漏寫會落入 Quirks Mode，scrollHeight 恆等於視窗高度，
        // 單頁文件也會誤判成多頁而印出「第1頁／共1頁」（ai-rules/16 第三之二節踩坑）
        w.document.write('<!DOCTYPE html><html><head><meta charset="utf-8"><title>'+esc(docTitle)+'</title><style>'+css+'</style></head><body>'+body
            +'<scr'+'ipt>window.onload=function(){'
            +'var onePageA4=(297-30)*96/25.4;'
            +'if(document.body.scrollHeight>onePageA4*0.92){'
            +'var st=document.createElement(\'style\');'
            +'st.textContent="@page{ @bottom-left{ content:\'第 \' counter(page) \' 頁／共 \' counter(pages) \' 頁\'; font-size:9pt; color:#333; vertical-align:top; padding-top:1mm; } }";'
            +'document.head.appendChild(st);}'
            +'setTimeout(function(){window.print();},200);};</scr'+'ipt></body></html>');
        w.document.close();
    }, 'json');
});

// ── 匯出CSV：依目前篩選條件用表單送出觸發下載（非AJAX，才能觸發瀏覽器下載）──
$('#btnExportCsv').on('click', function(){
    if (!confirmLargeResult('匯出')) return;
    var f = curFilters();
    f.action = 'export_csv';
    var $form = $('<form method="POST" target="_blank"></form>').attr('action', '');
    $.each(f, function(k,v){ $form.append($('<input type="hidden">').attr('name', k).val(v)); });
    $('body').append($form);
    $form[0].submit();
    $form.remove();
});

// ── 報工NG補開品質異常單：勾選（跨頁保留，存的是 report_id 不是 DOM 狀態）＋單筆/批次補開 ──
if (PRQ_CAN_QAB) {
    $(document).on('change', '.qab-ck', function(){
        var rid = parseInt($(this).data('rid'), 10);
        qabSelected[rid] = $(this).is(':checked');
        qabUpdateSelCount();
    });
    $('#ckAll').on('change', function(){
        var on = $(this).is(':checked');
        $('.qab-ck').prop('checked', on).each(function(){
            qabSelected[parseInt($(this).data('rid'), 10)] = on;
        });
        qabUpdateSelCount();
    });

    // 補開前先跳窗預覽（單筆／批次共用）：向後端要每一站的累積期間/數量，
    // 再讓管理員在「這批最後一次NG日期～今天」的範圍內挑一個開立日期（2026-09-24 使用者交辦）。
    var qabPendingIds = [];
    function qabOpenDateModal(ids){
        if (!ids.length) return;
        qabPendingIds = ids;
        $('#qabDateErr').text('');
        $('#qabDateList').html('<span style="color:#8a6d45;"><i class="fa fa-spinner fa-spin"></i> 載入中...</span>');
        $('#qabDateMask').css('display', 'block');
        $.post('', {action: 'qab_backfill_preview', report_ids: JSON.stringify(ids)}, function(res){
            if (!res.success){
                $('#qabDateList').html('<span style="color:#DD5138;">' + esc(res.message || '查無可補開的累積NG') + '</span>');
                $('#qabDateConfirmBtn').prop('disabled', true);
                return;
            }
            $('#qabDateConfirmBtn').prop('disabled', false);
            $('#qabDateList').html(res.stations.map(function(s){
                var pTxt = s.period_from === s.period_to ? s.period_from : (s.period_from + '～' + s.period_to);
                return '<div style="padding:2px 0;">' + esc(s.bom_no) + '：累積 ' + pTxt + ' 共 ' + s.qty + ' 件NG</div>';
            }).join(''));
            var $d = $('#qabDateInput');
            $d.attr('min', res.min_date).attr('max', res.max_date);
            // 預設抓「不早於下限」的今天；下限本身一定落在今天以前或當天（最後一次NG不會晚於今天）
            $d.val(res.max_date < res.min_date ? res.min_date : res.max_date);
        }, 'json').fail(function(){
            $('#qabDateList').html('<span style="color:#DD5138;">連線失敗，請稍後再試</span>');
            $('#qabDateConfirmBtn').prop('disabled', true);
        });
    }

    $(document).on('click', '.qab-open-one', function(){
        var rid = parseInt($(this).data('rid'), 10);
        qabOpenDateModal([rid]);
    });

    $('#btnQabBatch').on('click', function(){
        var ids = [];
        for (var k in qabSelected) if (qabSelected[k]) ids.push(parseInt(k, 10));
        if (!ids.length) return;
        qabOpenDateModal(ids);
    });

    $('#qabDateConfirmBtn').on('click', function(){
        var d = $('#qabDateInput').val();
        if (!d) { $('#qabDateErr').text('請選擇開立日期'); return; }
        var $confirmBtn = $(this).prop('disabled', true);
        $('#qabDateErr').text('');
        $.post('', {action: 'qab_backfill_open', report_ids: JSON.stringify(qabPendingIds), fill_date: d}, function(res){
            $confirmBtn.prop('disabled', false);
            if (!res.success) { $('#qabDateErr').text(res.message || '補開失敗'); return; }
            if (res.created === 0 && res.failed && res.failed.length) {
                // 全部失敗（多半是開立日期不合法：早於NG日期/晚於今天/非工作日），留在跳窗讓管理員改日期重試
                $('#qabDateErr').text(res.failed.map(function(f){ return f.message; }).join('；'));
                return;
            }
            $('#qabDateMask').css('display', 'none');
            var msg = '已開立 ' + res.created + ' 張';
            if (res.opened && res.opened.length) {
                msg += '：\n' + res.opened.map(function(o){
                    var pTxt = o.period_from === o.period_to ? o.period_from : (o.period_from + '～' + o.period_to);
                    return o.no + '（累積 ' + pTxt + ' 共 ' + o.qty + ' 件NG）';
                }).join('\n');
            }
            if (res.skipped) msg += '\n' + res.skipped + ' 站略過（目前沒有尚未歸入的NG）';
            if (res.failed && res.failed.length) msg += '\n' + res.failed.length + ' 站失敗：' + res.failed.map(function(f){ return 'bom_ing_fid=' + f.bom_ing_fid + '(' + f.message + ')'; }).join('；');
            alert(msg);
            qabSelected = {};
            qabPendingIds = [];
            loadList(curPage); // 點開即刷新：補開後這一頁的異常單欄一定要重新反映最新狀態
        }, 'json').fail(function(){
            $confirmBtn.prop('disabled', false);
            $('#qabDateErr').text('連線失敗，請稍後再試');
        });
    });
}

// ── AS 文件編號綁定：UI 一律走共用 eg_asdoc_picker.js（打編號即時篩選＋清單），禁止自刻下拉（ai-rules/16 第一之三節）──
var AS_DOCS = [], AS_CUR = null;
function renderAsDocLabel(){
    $('#asDocLabel').val(AS_CUR ? EGAsDoc.label(AS_CUR) : '尚未綁定');
}
function loadAsDoc(){
    $.post('', {action:'asdoc_meta'}, function(res){
        if (!res.success) return;
        AS_DOCS = res.docs || [];
        AS_CUR = res.cur || null;
        if (res.can_bind) $('#btnAsDocBind').show();
        renderAsDocLabel();
    }, 'json');
}
$('#btnAsDocBind').on('click', function(){
    EGAsDoc.open({
        docs: AS_DOCS, current: AS_CUR ? AS_CUR.id : 0,
        title: '報工紀錄查詢列印 AS 文件編號綁定',
        onSave: function(id){
            $.post('', {action:'asdoc_save', doc_id:id}, function(res){
                if (!res.success){ alert(res.message || '儲存綁定失敗'); return; }
                AS_CUR = res.cur || null;
                renderAsDocLabel();
                alert(id ? '已儲存綁定' : '已解除綁定');
            }, 'json');
        }
    });
});

/* ── 機台顯示設定（管理員設定「機台」欄要顯示機台主檔的哪些欄位、可多欄位複合） ── */
var MF_ORDER = [], MF_ON = {}, MF_LABEL = {}, MF_SAMPLE = null, MF_CANEDIT = false;

$('#btnMachineFmt').on('click', function(){
    $.post('', {action: 'machine_fmt_meta'}, function(res){
        if (!res || !res.success) { alert((res && res.message) || '讀取設定失敗'); return; }
        MF_CANEDIT = !!res.can_edit;
        MF_SAMPLE = res.sample;
        MF_LABEL = {};
        var all = (res.fields || []).map(function(f){ MF_LABEL[f.key] = f.label; return f.key; });
        var on = (res.cfg && res.cfg.fields) || ['machine'];
        MF_ON = {};
        on.forEach(function(k){ MF_ON[k] = true; });
        // 已選的排前面（保持設定的先後），其餘依白名單原順序接在後面
        MF_ORDER = on.slice().concat(all.filter(function(k){ return on.indexOf(k) < 0; }));
        $('#mfSep').val((res.cfg && res.cfg.sep) || '_');
        $('#mfErr').text(MF_CANEDIT ? '' : '你沒有修改權限，以下設定僅供檢視。');
        $('#mfSaveBtn').prop('disabled', !MF_CANEDIT).css('opacity', MF_CANEDIT ? 1 : .5);
        $('#mfSep').prop('disabled', !MF_CANEDIT);
        renderMachineFmt();
        document.getElementById('mfMask').style.display = 'block';
    }, 'json');
});

function renderMachineFmt(){
    var h = '';
    MF_ORDER.forEach(function(k, i){
        h += '<div style="display:flex;align-items:center;gap:8px;padding:5px 2px;border-bottom:1px solid #F3E9D6;">'
           + '<label style="margin:0;display:flex;align-items:center;gap:6px;font-size:13px;color:#5b3a1e;flex:1;cursor:pointer;">'
           + '<input type="checkbox" class="mf-ck" data-k="' + k + '"' + (MF_ON[k] ? ' checked' : '')
           + (MF_CANEDIT ? '' : ' disabled') + '> ' + esc(MF_LABEL[k] || k) + '</label>'
           + '<button type="button" class="mf-up" data-i="' + i + '"' + ((i === 0 || !MF_CANEDIT) ? ' disabled' : '')
           + ' style="width:26px;height:24px;border:1px solid #D8BE93;background:#fff;border-radius:3px;cursor:pointer;">↑</button>'
           + '<button type="button" class="mf-dn" data-i="' + i + '"' + ((i === MF_ORDER.length - 1 || !MF_CANEDIT) ? ' disabled' : '')
           + ' style="width:26px;height:24px;border:1px solid #D8BE93;background:#fff;border-radius:3px;cursor:pointer;">↓</button>'
           + '</div>';
    });
    $('#mfList').html(h);
    updateMachineFmtPreview();
}
function mfSelected(){ return MF_ORDER.filter(function(k){ return MF_ON[k]; }); }
function updateMachineFmtPreview(){
    var sep = $('#mfSep').val() || '_';
    var parts = [];
    mfSelected().forEach(function(k){
        var v = MF_SAMPLE ? (MF_SAMPLE[k] || '') : '';
        if (String(v).trim() !== '') parts.push(String(v).trim());
    });
    var txt = parts.length ? parts.join(sep) : ((MF_SAMPLE && MF_SAMPLE.machine) || '（沒有機台資料可預覽）');
    $('#mfPreview').text(txt);
}
$(document).on('change', '.mf-ck', function(){
    MF_ON[$(this).data('k')] = this.checked;
    $('#mfErr').text(mfSelected().length ? '' : '至少要勾選一個欄位，否則機台欄會沒有東西可顯示。');
    updateMachineFmtPreview();
});
$(document).on('click', '.mf-up, .mf-dn', function(){
    var i = parseInt($(this).data('i'), 10);
    var j = $(this).hasClass('mf-up') ? i - 1 : i + 1;
    if (j < 0 || j >= MF_ORDER.length) return;
    var t = MF_ORDER[i]; MF_ORDER[i] = MF_ORDER[j]; MF_ORDER[j] = t;
    renderMachineFmt();
});
$(document).on('input', '#mfSep', updateMachineFmtPreview);

function saveMachineFmt(){
    var sel = mfSelected();
    if (!sel.length){ $('#mfErr').text('至少要勾選一個欄位，否則機台欄會沒有東西可顯示。'); return; }
    $.post('', {action: 'machine_fmt_save', fields: JSON.stringify(sel), sep: $('#mfSep').val() || '_'}, function(res){
        if (!res || !res.success){ $('#mfErr').text((res && res.message) || '儲存失敗'); return; }
        document.getElementById('mfMask').style.display = 'none';
        // 設定會影響清單、機台下拉、列印與CSV，故存完直接重查一次讓畫面立刻一致
        applyFilters();
    }, 'json');
}

$('#btnPageHelp').on('click', function(){ $('#helpUseMask').css('display','block'); });

loadAsDoc();
/* 由別的頁面帶參數進來時先把篩選填好，再做第一次查詢（專案管理的「報工紀錄」就是這樣開過來的）。
   一定要在 applyFilters() 之前填，否則第一次查的是沒有條件的全部資料、畫面閃一下才縮小。 */
(function(){
    var p = new URLSearchParams(location.search);
    var part = (p.get('part') || '').trim();
    var bom  = (p.get('bom')  || '').trim();
    if (part) $('#fPartNo').val(part);
    if (bom)  $('#fBomNo').val(bom);
})();
applyFilters();

// ===== 生管排序紀錄與依序分析 =====
(function(){
    var REC_SEL = '#processTabs,#partialStat,.prq-toolbar:not(#planView .prq-toolbar),.prq-stat,.prq-table-wrap:not(#planView .prq-table-wrap),#prqPager';
    function ft(t){ return t ? String(t).replace(/-/g,'.').slice(0,16) : ''; }
    function showView(v){
        var plan = (v === 'plan');
        $('#vwRec').toggleClass('active', !plan); $('#vwPlan').toggleClass('active', plan);
        $(REC_SEL).each(function(){ if ($(this).closest('#planView').length) return; $(this).toggle(!plan); });
        $('#planView').toggle(plan);
        if (plan && !$('#pvFrom').val()) {
            var d = new Date(), f = new Date(Date.now() - 30*86400000);
            var iso = function(x){ return x.getFullYear() + '-' + ('0'+(x.getMonth()+1)).slice(-2) + '-' + ('0'+x.getDate()).slice(-2); };
            $('#pvFrom').val(iso(f)); $('#pvTo').val(iso(d)); pvLoad();
        }
    }
    $('#vwRec').on('click', function(){ showView('rec'); });
    $('#vwPlan').on('click', function(){ showView('plan'); });
    var RES = { ok: ['依序', '#1f7a45', '#dff2e6'], skip: ['未依序（插單／跳單）', '#fff', '#DD5138'], unlisted: ['未納入排序', '#6b4f33', '#efe6da'], nolog: ['當時無排序紀錄', '#6b4f33', '#efe6da'] };
    function pvLoad(){
        $('#pvMsg').text('查詢中…');
        $.post('', { action: 'plan_analysis', from: $('#pvFrom').val(), to: $('#pvTo').val(), type_id: $('#pvType').val() }, function(res){
            if (!res || !res.success) { $('#pvMsg').text((res && res.message) || '查詢失敗'); return; }
            $('#pvMsg').text('');
            var cur = $('#pvType').val(), h = '<option value="0">全部</option>';
            (res.types || []).forEach(function(t){ h += '<option value="' + t.process_type_id + '"' + (String(t.process_type_id) === cur ? ' selected' : '') + '>' + esc(t.name || t.process_type_id) + '</option>'; });
            $('#pvType').html(h);
            var s = res.summary, judged = s.ordered + s.skipped;
            var card = function(t, v, c){ return '<div style="border:1px solid #E8D5B5;border-radius:6px;background:#FDF8EF;padding:8px 14px;min-width:120px;"><div style="font-size:12px;color:#8a6d45;">' + t + '</div><div style="font-size:22px;font-weight:bold;color:' + c + ';">' + v + '</div></div>'; };
            $('#pvSummary').html(card('開工製程數', s.total, '#5b3a1e') + card('依序', s.ordered, '#1f7a45') + card('未依序（插單／跳單）', s.skipped, '#DD5138') +
                card('未納入排序／無紀錄', s.unlisted, '#8a6d45') + card('依序率（已判定者）', judged ? Math.round(s.ordered / judged * 100) + '%' : '—', '#8A5A2B'));
            var b = '';
            (res.rows || []).slice().reverse().forEach(function(r){
                var x = RES[r.result] || RES.nolog;
                b += '<tr><td>' + ft(r.start) + '</td><td>' + esc(r.type_name) + '</td><td class="t-left">' + esc(r.bom) + '</td><td>' + esc(r.process_name) + '</td>' +
                    '<td>' + (r.rank ? '第 ' + r.rank + ' 位<div style="font-size:11px;color:#8a6d45;">' + esc(r.plan_by || '') + ' ' + ft(r.plan_at) + ' 設定</div>' : '—') + '</td>' +
                    '<td class="t-left">' + esc((r.skipped_list || []).join('、')) + '</td>' +
                    '<td><span style="padding:1px 8px;border-radius:10px;font-size:12px;color:' + x[1] + ';background:' + x[2] + ';">' + x[0] + (r.result === 'skip' ? '（' + r.skipped + ' 筆）' : '') + '</span></td></tr>';
            });
            $('#pvBody').html(b || '<tr><td colspan="7" class="prq-empty">這段期間沒有開工紀錄</td></tr>');
            var lb = '';
            (res.logs || []).forEach(function(l){
                var items = l.items.map(function(it, i){ return (i + 1) + '. ' + esc(it[1]) + '（' + esc(it[5] || it[2]) + '）' + (it[3] ? '<b style="color:#DD5138;">急</b>' : '') + (it[4] ? '<b style="color:#8a4f12;">預</b>' : ''); });
                lb += '<tr><td>' + ft(l.saved_at) + '</td><td>' + esc(l.saved_by_name) + '</td><td>' + esc(l.type_name) + '</td><td>' + l.n_items + '</td>' +
                    '<td class="t-left" style="white-space:normal;font-size:12px;line-height:1.6;">' + items.join('　') + '</td></tr>';
            });
            $('#pvLogBody').html(lb || '<tr><td colspan="5" class="prq-empty">這段期間沒有排序紀錄</td></tr>');
        }, 'json');
    }
    $('#pvGo').on('click', pvLoad);
    $('#pvType').on('change', pvLoad);
})();
</script>
</body>
</html>
