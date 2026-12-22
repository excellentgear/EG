<?php
// src/store/_fetch_qc_data_test.php

if (ob_get_level()) ob_end_clean();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

session_start();
if (!isset($_SESSION['userName'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => '未登入']);
    exit;
}

include_once '../common/DBConnection.php';
include_once '../common/_config.php';
require_once '../common/packing_process_lib.php';   // 包裝製程不列入線上檢驗待驗清單（2026-09-24，改由包裝排程頁自己的檢驗流程管）

$conn = new DBConnection();
$db   = $conn->getPDO();

// 角色限制（只有被指派 QC待驗 模組角色者才受限；其他人不變）
require_once __DIR__ . '/../common/qc_check_list_perm_lib.php';
qcl_guard_json($db, 'qcl_view', '開啟QC待驗清單');

// 被設定為「包裝製程」的 process_no（包裝排程頁「包裝製程設定」），這裡查一次全部查詢共用；
// 沒有設定任何包裝製程時回傳空陣列，下面的 NOT IN 條件對空陣列一律成立（不影響既有清單）。
$packingNos = pk_packing_process_nos($db);
$packingExclSql = $packingNos ? (' AND bi.process_no NOT IN (' . implode(',', array_map('intval', $packingNos)) . ')') : '';

// ── QC完工紀錄查詢模式 ───────────────────────────────────────
if (($_GET['mode'] ?? '') === 'completed') {
    $page    = max(1, (int)($_GET['page']    ?? 1));
    $perPage = max(1, min(100, (int)($_GET['perPage'] ?? 10)));
    $offset  = ($page - 1) * $perPage;
    $search  = trim($_GET['search'] ?? '');

    try {
        // 2026-10-29：除了「已按QC完工」的，也列入「QC補報檢驗」＝用「新增報工（未在列表上）」補報的檢驗紀錄：
        // 這道製程有 qc_check 紀錄、還沒按完工，而且現在不在待驗清單上（狀態不是 Q／P／E，即未發包／加工中）。
        // 這兩種來源在 qc_check 裡長得一樣（沒有來源欄位），所以只能用「製程狀態」判定；
        // 狀態是 Q／P 的是待驗清單上的「簡易檢驗」（允收／異常），不在這裡。
        // 2026-11-09：「未按完工」＝有檢驗紀錄、但還沒按QC完工（不論製程狀態，含待驗Q／待移轉P／已移轉E）。
        //   以前只列狀態 N/ing 的補報，待移轉那種「檢驗允收了卻沒按完成」的完全查不到，
        //   使用者看 BOM總覽有檢驗日、這裡卻沒有而困惑。畫面上以「未按完工」標示並可篩選。
        $ccStatus = $_GET['status'] ?? 'all';
        $undoneCond = "((bi.qc_completed = 0 OR bi.qc_completed IS NULL)
                         AND bi.is_schedule_split = 0 AND bi.is_consumed = 0
                         AND EXISTS (SELECT 1 FROM qc_check qx WHERE qx.bom_ing_fid_ref = CAST(bi.bom_ing_fid AS CHAR) COLLATE utf8mb4_unicode_ci))";   // bom_ing_fid_ref 是 VARCHAR，不轉字串會用不到索引
        if ($ccStatus === 'undone')     $whereStr = "WHERE $undoneCond";
        elseif ($ccStatus === 'done')   $whereStr = "WHERE bi.qc_completed = 1";
        else                            $whereStr = "WHERE (bi.qc_completed = 1 OR $undoneCond)";
        $binds    = [];
        if ($search !== '') {
            $like = '%' . $search . '%';
            $whereStr .= " AND (bi.bom LIKE ? OR b.d_id LIKE ? OR b.Client_Name LIKE ? OR bi.maker_id LIKE ?)";
            $binds = [$like, $like, $like, $like];
        }

        $cntStmt = $db->prepare("SELECT COUNT(*) FROM bom_ing bi JOIN bom b ON bi.bom=b.bom $whereStr");   // 篩選只用 bi/b 欄位＋EXISTS，不需 JOIN qc
        $cntStmt->execute($binds);
        $totalRecords = (int)$cntStmt->fetchColumn();

        // LIMIT/OFFSET 直接用 intval 插入 SQL，避免混用命名與位置參數
        $lim = (int)$perPage;
        $off = (int)$offset;

        $dataStmt = $db->prepare("
            SELECT
                bi.bom_ing_fid, bi.bom, b.d_id, b.Client_Name,
                pn.ProcessName, bi.maker_id, bi.sqty,
                DATE_FORMAT(COALESCE(bi.qc_completed_at, bi.QC_check_date),'%Y-%m-%d %H:%i') AS qc_completed_at,
                DATE_FORMAT(COALESCE(qc.max_qc_date, bi.QC_check_date),'%Y-%m-%d %H:%i') AS qc_check_at,
                IF(bi.qc_completed = 1, 1, 0) AS is_done,
                COALESCE(u.user_cname, (SELECT u3.user_cname FROM qc_check qy JOIN user u3 ON u3.id = qy.created_by WHERE qy.qc_check_id = qc.max_qc_check_id)) AS qc_completed_by_name,
                CASE WHEN bi.qc_completed = 1 THEN '' ELSE 'report' END AS rec_kind,
                bi.QC_ps AS biqc_ps,
                -- QC 檢驗結果彙總
                COALESCE(qc.QC_QQ_sqty,0) AS QC_QQ_sqty,
                COALESCE(qc.QC_ok_sqty,0) AS QC_ok_sqty,
                COALESCE(qc.QC_ng_sqty,0) AS QC_ng_sqty,
                -- 異常單
                qao.abnormal_order_no,
                qao.id AS qa_abnormal_id,
                qao.responsible_unit AS qa_responsible_unit,
                qao.is_closed AS qa_is_closed
            FROM bom_ing bi
            JOIN bom b ON bi.bom=b.bom
            LEFT JOIN process_no pn ON pn.ProcessNo=bi.process_no
            LEFT JOIN user u ON u.id=bi.qc_completed_by
            LEFT JOIN (
                SELECT bom_ing_fid_ref,
                    SUM(CASE WHEN QC_check='QQ' THEN QC_QQ_sqty ELSE 0 END) AS QC_QQ_sqty,
                    SUM(CASE WHEN QC_check='ok' THEN QC_ok_sqty  ELSE 0 END) AS QC_ok_sqty,
                    SUM(CASE WHEN QC_check='ng' THEN QC_ng_sqty  ELSE 0 END) AS QC_ng_sqty,
                    MAX(qc_check_id) AS max_qc_check_id,
                    MAX(QC_check_date) AS max_qc_date
                FROM qc_check
                GROUP BY bom_ing_fid_ref
            ) qc ON qc.bom_ing_fid_ref = bi.bom_ing_fid
            LEFT JOIN qa_abnormal_order qao
                ON qao.source_type='QC' AND qao.source_id=qc.max_qc_check_id
            $whereStr
            ORDER BY COALESCE(bi.qc_completed_at, qc.max_qc_date, bi.QC_check_date) DESC
            LIMIT $lim OFFSET $off
        ");
        $dataStmt->execute($binds);
        $rows = $dataStmt->fetchAll(PDO::FETCH_ASSOC);
        // 完工紀錄也要顯示決策／廠商提報報廢標籤（第6期）
        try {
            require_once __DIR__ . '/../common/qa_abnormal_lib.php';
            $qabTagsC = qab_qc_row_tags($db, array_column($rows, 'bom_ing_fid'));
            foreach ($rows as &$rowC) { $rowC['qab_tags'] = $qabTagsC[(string)($rowC['bom_ing_fid'] ?? '')] ?? []; }
            unset($rowC);
        } catch (Throwable $e) {}

        echo json_encode([
            'success'      => true,
            'data'         => $rows,
            'totalRecords' => $totalRecords,
            'totalPages'   => max(1, (int)ceil($totalRecords / $perPage)),
            'page'         => $page,
            'perPage'      => $perPage,
        ]);
    } catch (PDOException $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── 待驗清單查詢 ─────────────────────────────────────────────
$page    = max(1, (int)($_GET['page']    ?? 1));
$perPage = max(1, (int)($_GET['perPage'] ?? 30));
$offset  = ($page - 1) * $perPage;

$filterPTI    = trim($_GET['pti']    ?? '');
$filterQC     = trim($_GET['qc']     ?? '');
$filterSearch = trim($_GET['search'] ?? '');

$extraParts = [];
$extraBinds = [];

if ($filterPTI !== '') {
    // 與 master_data_management.php 相同的 UNION 邏輯：
    // 比對 process_type_process_map（額外對應）OR process_no.process_type_id（主類型）
    $extraParts[] = "(bi.process_no IN (SELECT process_no_id FROM process_type_process_map WHERE process_type_id = ?) OR pn.process_type_id = ?)";
    $extraBinds[] = $filterPTI;
    $extraBinds[] = $filterPTI;
}
if ($filterSearch !== '') {
    $like = '%' . $filterSearch . '%';
    $extraParts[] = "(bi.bom LIKE ? OR b.d_id LIKE ? OR b.Client_Name LIKE ? OR bi.maker_id LIKE ? OR pn.ProcessName LIKE ?)";
    $extraBinds   = array_merge($extraBinds, [$like, $like, $like, $like, $like]);
}
// 已檢驗數量＝允收＋異常＋驗退＋特採（與正式版 _fetch_qc_data.php 同一算法）；有效量扣外包回廠報廢
const QC_DONE_SUM = "(COALESCE(qc.QC_ok_sqty,0)+COALESCE(qc.QC_QQ_sqty,0)+COALESCE(qc.QC_ng_sqty,0)+COALESCE(qc.QC_aod_sqty,0))";
const QC_EFFECTIVE_SQTY = "((CASE WHEN bi.sqty>0 THEN bi.sqty ELSE COALESCE(ob.send_sum,0) END) - COALESCE(ob.scrap_qty,0) - COALESCE(ob.withdrawn_qty,0))";
// 2026-10-30 分批回廠：製程還在加工中(ing)，但已有一部分回廠且回廠量還沒驗完 → 可先驗（與正式版 _fetch_qc_data.php 同規則）
const QC_PARTIAL_SQL = "(bi.processing_state = 'ing' AND COALESCE(ob.ret_sum,0) > " . QC_DONE_SUM . ")";
// 後站已開工：同 BOM 更後面的站別已發單且進行中／已回廠
const QC_NEXT_STARTED_SQL = "EXISTS (
        SELECT 1 FROM bom_ing nb
        WHERE nb.bom = bi.bom
          AND nb.bom_sn > bi.bom_sn
          AND nb.is_consumed = 0
          AND nb.outsource_date IS NOT NULL
          AND nb.processing_state IN ('ing','Q','P','E')
    )";

if ($filterQC === 'gray') {
    $extraParts[] = "(bi.QC_check IS NULL OR bi.QC_check='') AND COALESCE(qc.QC_QQ_sqty,0)=0 AND COALESCE(qc.QC_ok_sqty,0)=0";
} elseif ($filterQC === 'qq') {
    $extraParts[] = "COALESCE(qc.QC_QQ_sqty,0) > 0";
} elseif ($filterQC === 'green') {
    $extraParts[] = "COALESCE(qc.QC_ok_sqty,0) > 0";
} elseif ($filterQC === 'full') {
    $extraParts[] = QC_EFFECTIVE_SQTY . " > 0 AND " . QC_DONE_SUM . " >= " . QC_EFFECTIVE_SQTY;
} elseif ($filterQC === 'part') {
    $extraParts[] = QC_DONE_SUM . " > 0 AND (" . QC_EFFECTIVE_SQTY . " <= 0 OR " . QC_DONE_SUM . " < " . QC_EFFECTIVE_SQTY . ")";
} elseif ($filterQC === 'nextstarted') {
    $extraParts[] = QC_NEXT_STARTED_SQL;
}

$extraWhere = empty($extraParts) ? '' : ' AND ' . implode(' AND ', $extraParts);

// 關鍵：用 YEAR() > 0 過濾無效 TIMESTAMP，不直接比較 '0000-00-00 00:00:00'
$sql = "
SELECT SQL_CALC_FOUND_ROWS
    bi.bom_ing_fid,
    bi.bom,
    b.d_id,
    b.Client_Name,
    b.processing_state          AS b_processing_state,
    bi.processing_state,
    DATE_FORMAT(bi.outsource_date,'%m/%d') AS outsource_date,
    COALESCE(DATE_FORMAT(bi.return_date,'%m/%d'), ob.last_ret) AS return_date,   -- 分批回廠：還沒整站回齊時顯示最近一次回廠日
    bi.QC_check,
    IF(YEAR(bi.QC_check_date) > 0, DATE_FORMAT(bi.QC_check_date,'%m/%d'), NULL) AS QC_check_date,
    bi.QC_ps    AS BIQC_ps,
    bi.QC_ps2   AS BIQC_ps2,
    bi.pm_ps    AS BIPM_ps,
    bi.pm_ps2   AS BIPM_ps2,
    bi.QC_ps2   AS QC_ps_ng,
    bi.QC_ps_aod AS QC_ps_aod_remark,
    bi.single_bet_ps,
    bi.ps,
    CAST((CASE WHEN bi.sqty>0 THEN bi.sqty ELSE COALESCE(ob.send_sum,0) END) AS SIGNED) AS sqty,   -- 發單列數量為0（管理員重建/補登）時，改取此製程發單批次送出量，不寫死為0
    COALESCE(ob.scrap_qty,0) AS outsource_scrap_qty,
    COALESCE(ob.withdrawn_qty,0) AS outsource_withdrawn_qty,   -- 取回不加工（含發單短少）：不會回廠，要從可驗量扣掉
    ob.scrap_vendors AS outsource_scrap_vendors,
    COALESCE(ob.ret_sum,0)  AS ob_ret_sum,
    ob.last_ret_qty         AS ob_last_ret_qty,   -- 最近一次回廠量
    ob.ret_list             AS ob_ret_list,   -- 逐次回廠明細（日期：數量），供待驗清單總數欄顯示
    COALESCE(ob.send_sum,0) AS ob_send_sum,
    COALESCE(ob.open_n,0)   AS ob_open_n,
    pn.ProcessNo,
    pn.ProcessName,
    pn.process_type_id,
    bi.maker_id,
    COALESCE(qc.QC_check_count, 0)  AS QC_check_count,
    qc.QC_ps_qq,
    qc.all_QC_ps_ok                 AS QC_ps_ok,
    COALESCE(qc.QC_QQ_sqty,  0)     AS QC_QQ_sqty,
    COALESCE(qc.QC_ng_sqty,  0)     AS QC_ng_sqty,
    COALESCE(qc.QC_aod_sqty, 0)     AS QC_aod_sqty,
    COALESCE(qc.QC_ok_sqty,  0)     AS QC_ok_sqty,
    qc.max_qc_check_id,
    qq_date.latest_QQ_date_formatted,
    ok_date.latest_ok_date_formatted,
    qao.abnormal_order_no,
    qao.id AS qa_abnormal_id,
    " . QC_NEXT_STARTED_SQL . " AS next_started,
    (SELECT CONCAT(COALESCE(pnn.ProcessName,''), '|', COALESCE(DATE_FORMAT(nb2.outsource_date,'%m/%d'),''))
       FROM bom_ing nb2
       LEFT JOIN process_no pnn ON pnn.ProcessNo = nb2.process_no
      WHERE nb2.bom = bi.bom
        AND nb2.bom_sn > bi.bom_sn
        AND nb2.is_consumed = 0
        AND nb2.outsource_date IS NOT NULL
        AND nb2.processing_state IN ('ing','Q','P','E')
      ORDER BY nb2.bom_sn ASC LIMIT 1) AS next_started_info
FROM bom_ing bi
JOIN (
    SELECT bom, COALESCE(bom_sn, -1) AS sn, COALESCE(batch_label, '') AS bl, MAX(outsource_date) AS max_date
    FROM bom_ing
    WHERE (processing_state IN ('Q','P')
           OR (processing_state = 'ing' AND bom_ing_fid IN (SELECT bom_ing_fid FROM bom_ing_outsource_batch WHERE return_qty > 0)))
      AND is_consumed = 0
    GROUP BY bom, COALESCE(bom_sn, -1), COALESCE(batch_label, '')
) latest ON bi.bom = latest.bom
        AND COALESCE(bi.bom_sn, -1) = latest.sn
        AND bi.outsource_date = latest.max_date
        AND COALESCE(bi.batch_label, '') = latest.bl
LEFT JOIN bom_ing newer ON
    newer.bom = bi.bom
    AND COALESCE(newer.bom_sn, -1) = COALESCE(bi.bom_sn, -1)
    AND newer.outsource_date > bi.outsource_date
    AND newer.processing_state IN ('ing','E','P')
    AND COALESCE(newer.batch_label, '') = COALESCE(bi.batch_label, '')
    AND newer.is_consumed = 0
JOIN bom b ON bi.bom = b.bom
LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
LEFT JOIN (
    SELECT bom_ing_fid, SUM(scrap_qty) AS scrap_qty, SUM(withdrawn_qty) AS withdrawn_qty,
           GROUP_CONCAT(DISTINCT CASE WHEN scrap_qty > 0 THEN NULLIF(maker_id,'') END SEPARATOR '、') AS scrap_vendors,
           (SELECT GROUP_CONCAT(CONCAT(DATE_FORMAT(r2.return_date,'%m/%d'),'：',CAST(r2.return_qty AS SIGNED)) ORDER BY r2.return_date, r2.return_id SEPARATOR '、')
              FROM bom_ing_outsource_return r2 WHERE r2.bom_ing_fid = bom_ing_outsource_batch.bom_ing_fid AND r2.return_qty > 0) AS ret_list,
           (SELECT CAST(r3.return_qty AS SIGNED) FROM bom_ing_outsource_return r3 WHERE r3.bom_ing_fid = bom_ing_outsource_batch.bom_ing_fid AND r3.return_qty > 0 ORDER BY r3.return_date DESC, r3.return_id DESC LIMIT 1) AS last_ret_qty,
           SUM(return_qty) AS ret_sum, SUM(send_qty) AS send_sum, SUM(status = 'open') AS open_n,
           COALESCE((SELECT DATE_FORMAT(MAX(r.return_date),'%m/%d') FROM bom_ing_outsource_return r WHERE r.bom_ing_fid = bom_ing_outsource_batch.bom_ing_fid),
                    CASE WHEN SUM(return_qty) > 0 THEN DATE_FORMAT(MAX(updated_at),'%m/%d') END) AS last_ret   -- 逐次回廠紀錄上線前記的回廠沒有日期，退回批次最後更新日
    FROM bom_ing_outsource_batch
    WHERE rework_order_id IS NULL
    GROUP BY bom_ing_fid
) ob ON ob.bom_ing_fid = bi.bom_ing_fid
LEFT JOIN (
    SELECT
        bom_ing_fid_ref,
        COUNT(*)                                                               AS QC_check_count,
        MAX(CASE WHEN QC_check='QQ' THEN QC_ps   ELSE NULL END)               AS QC_ps_qq,
        GROUP_CONCAT(DISTINCT CASE WHEN QC_check='ok' THEN QC_ps_ok END SEPARATOR '; ') AS all_QC_ps_ok,
        SUM(CASE WHEN QC_check='QQ'  THEN QC_QQ_sqty  ELSE 0 END)             AS QC_QQ_sqty,
        SUM(CASE WHEN QC_check='ng'  THEN QC_ng_sqty   ELSE 0 END)             AS QC_ng_sqty,
        SUM(CASE WHEN QC_check='AOD' THEN QC_aod_sqty  ELSE 0 END)             AS QC_aod_sqty,
        SUM(CASE WHEN QC_check='ok'  THEN QC_ok_sqty   ELSE 0 END)             AS QC_ok_sqty,
        MAX(qc_check_id)                                                        AS max_qc_check_id
    FROM qc_check
    GROUP BY bom_ing_fid_ref
) qc ON qc.bom_ing_fid_ref = bi.bom_ing_fid
LEFT JOIN (
    SELECT bom_ing_fid_ref,
           DATE_FORMAT(MAX(QC_check_date),'%m/%d') AS latest_QQ_date_formatted
    FROM qc_check
    WHERE QC_check='QQ' AND YEAR(QC_check_date) > 0
    GROUP BY bom_ing_fid_ref
) qq_date ON qq_date.bom_ing_fid_ref = bi.bom_ing_fid
LEFT JOIN (
    SELECT bom_ing_fid_ref,
           DATE_FORMAT(MAX(QC_check_date),'%m/%d') AS latest_ok_date_formatted
    FROM qc_check
    WHERE QC_check='ok' AND YEAR(QC_check_date) > 0
    GROUP BY bom_ing_fid_ref
) ok_date ON ok_date.bom_ing_fid_ref = bi.bom_ing_fid
LEFT JOIN qa_abnormal_order qao
    ON qao.source_type='QC' AND qao.source_id=qc.max_qc_check_id
WHERE
    b.processing_state IS NULL
    AND NOT b.processing_state <=> 1
    AND (bi.processing_state IN ('Q','P') OR " . QC_PARTIAL_SQL . ")
    AND bi.qc_completed = 0
    AND bi.is_consumed = 0
    AND newer.bom_ing_fid IS NULL
    AND (bi.ps IS NULL OR bi.ps NOT LIKE '%(拆分工單)%')
    -- 2026-09-24：被設定為「包裝製程」（包裝排程頁「包裝製程設定」）的站別不列入本清單，
    -- 包裝有自己獨立的一套檢驗流程（qc_packing_inspection），不透過線上檢驗建立紀錄。
    $packingExclSql
    -- ★ 2026-06-23 只取「目前製程」：每個 bom 取最新發外日(outsource_date)的工序，
    --   參照 views/pm/OreadyReply_ForPm_BaseOfTime2.php 的目前製程邏輯。
    --   目的：不再把已跳過的較舊工序全部當待驗列出。
    --   若要還原成「每個工序各列一筆」的舊行為，移除下面這段 AND 條件即可
    --   （或直接以 _fetch_qc_data_test.php.bak_20260623_before_currentprocess 覆蓋回去）。
    -- ★ 2026-07-14 改成比對 bom_sn 而非日期本身：拆批後同一 bom_sn 底下的各批次
    --   outsource_date 可能不同（分次發給不同廠商），舊寫法只認「日期剛好等於全 bom 最大值」
    --   那一批，導致同一 bom_sn 其他已回廠(Q)的批次被排除、QC待驗清單看不到。
    --   改為先找出「目前製程」是哪一個 bom_sn，該 bom_sn 底下所有符合狀態的批次都列入。
    AND (" . QC_PARTIAL_SQL . "   -- 部分回廠待驗：不受「目前製程」限制（下一站可能已先開工）
         OR COALESCE(bi.bom_sn, -1) = (
        SELECT COALESCE(cur.bom_sn, -1)
        FROM bom_ing cur
        WHERE cur.bom = bi.bom
          AND cur.processing_state IN ('Q','P','ing','E')
          AND cur.outsource_date IS NOT NULL
          AND cur.is_schedule_split = 0
          AND cur.is_consumed = 0
        ORDER BY cur.outsource_date DESC, COALESCE(cur.bom_sn, -1) DESC
        LIMIT 1
    ))
    $extraWhere
ORDER BY bi.outsource_date
LIMIT $perPage OFFSET $offset
";

try {
    $stmt = $db->prepare($sql);
    foreach ($extraBinds as $i => $v) {
        $stmt->bindValue($i + 1, $v, PDO::PARAM_STR);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $totalRecords = (int)$db->query("SELECT FOUND_ROWS()")->fetchColumn();

    $presentPTI = [];
    if ($page === 1 && $filterPTI === '' && ($filterQC === '' || $filterQC === 'all') && $filterSearch === '') {
        // 與 master_data_management.php 相同的 UNION 邏輯：包含主類型及額外對應的製程大類
        $ptiStmt = $db->query("
            SELECT DISTINCT pt_id FROM (
                SELECT pn.process_type_id AS pt_id
                FROM bom_ing bi
                JOIN bom b ON bi.bom = b.bom
                LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
                WHERE b.processing_state IS NULL
                  AND bi.processing_state IN ('Q','P')
                  AND bi.qc_completed = 0
                  AND bi.is_consumed = 0
                  AND (bi.ps IS NULL OR bi.ps NOT LIKE '%(拆分工單)%')
                  AND pn.process_type_id IS NOT NULL
                  $packingExclSql
                  AND COALESCE(bi.bom_sn, -1) = (   -- ★ 2026-07-14 改比對 bom_sn（見上方主查詢說明），同步「目前製程」過濾，使篩選按鈕與清單一致
                        SELECT COALESCE(cur.bom_sn, -1) FROM bom_ing cur
                        WHERE cur.bom = bi.bom AND cur.processing_state IN ('Q','P','ing','E')
                          AND cur.outsource_date IS NOT NULL AND cur.is_schedule_split = 0
                          AND cur.is_consumed = 0
                        ORDER BY cur.outsource_date DESC, COALESCE(cur.bom_sn, -1) DESC LIMIT 1)
                UNION
                SELECT pm.process_type_id AS pt_id
                FROM bom_ing bi
                JOIN bom b ON bi.bom = b.bom
                JOIN process_type_process_map pm ON pm.process_no_id = bi.process_no
                WHERE b.processing_state IS NULL
                  AND bi.processing_state IN ('Q','P')
                  AND bi.qc_completed = 0
                  AND bi.is_consumed = 0
                  AND (bi.ps IS NULL OR bi.ps NOT LIKE '%(拆分工單)%')
                  $packingExclSql
                  AND COALESCE(bi.bom_sn, -1) = (   -- ★ 2026-07-14 改比對 bom_sn（見上方主查詢說明），同步「目前製程」過濾，使篩選按鈕與清單一致
                        SELECT COALESCE(cur.bom_sn, -1) FROM bom_ing cur
                        WHERE cur.bom = bi.bom AND cur.processing_state IN ('Q','P','ing','E')
                          AND cur.outsource_date IS NOT NULL AND cur.is_schedule_split = 0
                          AND cur.is_consumed = 0
                        ORDER BY cur.outsource_date DESC, COALESCE(cur.bom_sn, -1) DESC LIMIT 1)
            ) t
            WHERE pt_id IS NOT NULL
        ");
        $presentPTI = $ptiStmt->fetchAll(PDO::FETCH_COLUMN);
    }

    $fids  = array_values(array_unique(array_filter(array_column($rows, 'bom_ing_fid'))));
    $qcMap = [];
    if (!empty($fids)) {
        $ph  = implode(',', array_fill(0, count($fids), '?'));
        $qcS = $db->prepare("
            SELECT qc_check_id, bom_ing_fid_ref, QC_check,
                   QC_QQ_sqty, QC_ok_sqty, QC_ps, QC_ps_ok,
                   IF(YEAR(QC_check_date) > 0, DATE_FORMAT(QC_check_date,'%m/%d'), NULL) AS QC_check_date_formatted
            FROM qc_check
            WHERE bom_ing_fid_ref IN ($ph) AND QC_check IN ('ok','QQ')
            ORDER BY bom_ing_fid_ref, QC_check_date DESC, qc_check_id DESC
        ");
        $qcS->execute($fids);
        foreach ($qcS->fetchAll(PDO::FETCH_ASSOC) as $e) {
            $qcMap[$e['bom_ing_fid_ref']][] = $e;
        }
    }

    // 決策／廠商提報報廢標籤（第6期）：[決策] M/D 製程 x數量（決策者）、報廢 M/D 製程 x數量（廠商提報）
    require_once __DIR__ . '/../common/qa_abnormal_lib.php';
    $qabTags = [];
    try { $qabTags = qab_qc_row_tags($db, array_column($rows, 'bom_ing_fid')); } catch (Throwable $e) { $qabTags = []; }
    foreach ($rows as &$row) {
        $row['individual_qc_entries'] = $qcMap[$row['bom_ing_fid']] ?? [];
        $row['qab_tags'] = $qabTags[(string)$row['bom_ing_fid']] ?? [];
    }
    unset($row);

    if (ob_get_level()) ob_end_clean();
    echo json_encode([
        'success'      => true,
        'data'         => $rows,
        'totalRecords' => $totalRecords,
        'page'         => $page,
        'perPage'      => $perPage,
        'totalPages'   => $totalRecords > 0 ? (int)ceil($totalRecords / $perPage) : 1,
        'presentPTI'   => $presentPTI,
    ]);

} catch (PDOException $e) {
    error_log('[_fetch_qc_data2] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}