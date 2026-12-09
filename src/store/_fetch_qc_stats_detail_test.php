<?php
// src/store/_fetch_qc_stats_detail_test.php
// QC 檢驗統計（測試頁）專用：區間各製程、單日檢驗明細。唯讀，不影響 _fetch_qc_stats.php。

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
$conn = new DBConnection();
$db   = $conn->getPDO();

require_once __DIR__ . '/../common/qc_check_list_perm_lib.php';
qcl_guard_json($db, 'qcl_view', '開啟QC待驗清單');

$isYmd = function ($s) { return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && strtotime($s) !== false; };
$mode  = $_GET['mode'] ?? '';

try {
    if ($mode === 'process') {
        $df = trim($_GET['date_from'] ?? ''); $dt = trim($_GET['date_to'] ?? '');
        if (!$isYmd($df) || !$isYmd($dt)) { echo json_encode(['success' => false, 'message' => '日期格式錯誤']); exit; }
        $st = $db->prepare("
            SELECT bi.process_no,
                   COALESCE(pn.ProcessName, bi.process_no, '未設定') AS ProcessName,
                   COUNT(*) AS total,
                   SUM(CASE WHEN qc.QC_check = 'ok' THEN 1 ELSE 0 END) AS ok_cnt,
                   SUM(CASE WHEN qc.QC_check IN ('QQ','ng','AOD') THEN 1 ELSE 0 END) AS ng_cnt
            FROM qc_check qc
            JOIN bom_ing bi ON bi.bom_ing_fid = qc.bom_ing_fid_ref
            LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
            WHERE qc.QC_check_date >= ? AND qc.QC_check_date < DATE_ADD(?, INTERVAL 1 DAY)
            GROUP BY bi.process_no, pn.ProcessName
            ORDER BY total DESC
            LIMIT 10
        ");
        $st->execute([$df, $dt]);
        echo json_encode(['success' => true, 'data' => $st->fetchAll(PDO::FETCH_ASSOC)]);
        exit;
    }

    if ($mode === 'person_trend') {
        $df = trim($_GET['date_from'] ?? ''); $dt = trim($_GET['date_to'] ?? '');
        if (!$isYmd($df) || !$isYmd($dt)) { echo json_encode(['success' => false, 'message' => '日期格式錯誤']); exit; }
        $st = $db->prepare("
            SELECT DATE_FORMAT(q.QC_check_date,'%Y-%m-%d') AS day,
                   COALESCE(u.user_cname, '未記錄') AS person,
                   COUNT(*) AS cnt
            FROM qc_check q
            LEFT JOIN user u ON u.id = q.created_by
            WHERE q.QC_check_date >= ? AND q.QC_check_date < DATE_ADD(?, INTERVAL 1 DAY)
            GROUP BY day, person
            ORDER BY day ASC
        ");
        $st->execute([$df, $dt]);
        echo json_encode(['success' => true, 'data' => $st->fetchAll(PDO::FETCH_ASSOC)]);
        exit;
    }

    if ($mode === 'detail') {
        $day = trim($_GET['day'] ?? '');
        $dFrom = $day !== '' ? $day : trim($_GET['date_from'] ?? '');
        $dTo   = $day !== '' ? $day : trim($_GET['date_to'] ?? '');
        if (!$isYmd($dFrom) || !$isYmd($dTo)) { echo json_encode(['success' => false, 'message' => '日期格式錯誤']); exit; }
        $st = $db->prepare("
            SELECT bi.bom_ing_fid, bi.bom, b.d_id, b.Client_Name,
                   pn.ProcessName, bi.maker_id, bi.sqty, bi.QC_ps AS biqc_ps,
                   IF(bi.qc_completed = 1, 1, 0) AS is_done,
                   DATE_FORMAT(bi.qc_completed_at,'%Y-%m-%d %H:%i') AS qc_completed_at,
                   DATE_FORMAT(qc.last_at,'%Y-%m-%d %H:%i') AS qc_check_at,
                   qc.inspectors,
                   qc.day_cnt,
                   qc.QC_QQ_sqty, qc.QC_ok_sqty, qc.QC_ng_sqty,
                   qao.abnormal_order_no, qao.id AS qa_abnormal_id,
                   qao.responsible_unit AS qa_responsible_unit, qao.is_closed AS qa_is_closed
            FROM (
                SELECT q.bom_ing_fid_ref,
                       COUNT(*) AS day_cnt,
                       MAX(q.QC_check_date) AS last_at,
                       MAX(q.qc_check_id) AS max_id,
                       GROUP_CONCAT(DISTINCT u.user_cname ORDER BY u.user_cname SEPARATOR ',') AS inspectors,
                       SUM(CASE WHEN q.QC_check='QQ' THEN q.QC_QQ_sqty ELSE 0 END) AS QC_QQ_sqty,
                       SUM(CASE WHEN q.QC_check='ok' THEN q.QC_ok_sqty ELSE 0 END) AS QC_ok_sqty,
                       SUM(CASE WHEN q.QC_check='ng' THEN q.QC_ng_sqty ELSE 0 END) AS QC_ng_sqty
                FROM qc_check q
                LEFT JOIN user u ON u.id = q.created_by
                WHERE q.QC_check_date >= ? AND q.QC_check_date < DATE_ADD(?, INTERVAL 1 DAY)
                GROUP BY q.bom_ing_fid_ref
            ) qc
            JOIN bom_ing bi ON bi.bom_ing_fid = qc.bom_ing_fid_ref
            JOIN bom b ON b.bom = bi.bom
            LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
            LEFT JOIN qa_abnormal_order qao ON qao.source_type='QC' AND qao.source_id = qc.max_id
            ORDER BY qc.last_at DESC
            LIMIT 500
        ");
        $st->execute([$dFrom, $dTo]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        try {
            require_once __DIR__ . '/../common/qa_abnormal_lib.php';
            $tags = qab_qc_row_tags($db, array_column($rows, 'bom_ing_fid'));
            foreach ($rows as &$r) { $r['qab_tags'] = $tags[(string)($r['bom_ing_fid'] ?? '')] ?? []; }
            unset($r);
        } catch (Throwable $e) {}
        echo json_encode(['success' => true, 'data' => $rows]);
        exit;
    }

    echo json_encode(['success' => false, 'message' => '無效的 mode']);
} catch (Throwable $e) {
    error_log('[_fetch_qc_stats_detail_test] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
