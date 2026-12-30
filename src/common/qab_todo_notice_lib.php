<?php
/**
 * 品質異常單「要填資料的待辦通知」判定（唯一實作）——鈴鐺(sideAndTopBarMenu.html)與手機清單(_myNotices.php)共用。
 *
 * 規則（2026-12-30 使用者定案）：
 *   ‧要填資料的通知，資料真的填完才消失；點開看過不算。
 *   ‧資料填完了（不論是誰填的），通知就不再顯示。
 * 完成與否一律即時由異常單資料推導，不另存旗標，所以任何一條填寫路徑都涵蓋得到、不會卡住。
 *
 * 「點開不消失」只套用在上線之後才發的通知（system_parameters QA_ABN/todo_persist_after_event_id），
 * 之前已經點開看過的舊通知不會重新冒出來。
 */

/** 回傳 SQL 運算式：NULL＝不是待辦類通知；1＝還沒做完；0＝已做完。$le 是 live_event 的別名。 */
function qab_todo_state_sql(string $le = 'le'): string
{
    $scrap = "EXISTS (SELECT 1 FROM qa_abnormal_opt qp JOIN qa_option qo ON qo.opt_id=qp.opt_id
                       WHERE qp.order_id=qx.id AND qo.is_scrap=1
                         AND (qp.kind='gm' OR (qp.kind='disp' AND NOT EXISTS
                              (SELECT 1 FROM qa_abnormal_opt qg WHERE qg.order_id=qx.id AND qg.kind='gm'))))";
    $of = "FROM qa_abnormal_order qx WHERE qx.id={$le}.ref_id";
    return "(CASE
        WHEN {$le}.ref_type IS NULL OR {$le}.ref_type NOT IN ('QAB_L1','QAB_VENDOR','QA_QC_REVIEW') THEN NULL
        WHEN {$le}.ref_type='QA_QC_REVIEW' THEN
            (SELECT IF(qx.qc_review_by IS NULL AND qx.is_closed=0 AND qx.disp_decided_at IS NULL AND qx.gm_decided_at IS NULL,1,0) $of)
        WHEN {$le}.title LIKE '%填寫扣款確認%' THEN
            (SELECT IF(qx.deduct_pm_at IS NULL AND qx.deduct_appr_at IS NULL AND (qx.gm_deduct=1 OR $scrap),1,0) $of)
        WHEN {$le}.title LIKE '請核准扣款金額%' THEN
            (SELECT IF(qx.deduct_pm_at IS NOT NULL AND qx.deduct_appr_at IS NULL,1,0) $of)
        WHEN {$le}.title LIKE '報廢補做待回覆%' THEN
            (SELECT IF(EXISTS(SELECT 1 FROM qab_remake qm WHERE qm.order_id=qx.id AND qm.status='pending'),1,0) $of)
        WHEN {$le}.title LIKE '請補登加工廠商%' OR {$le}.title LIKE '廠商提報報廢（廠商未登記%' THEN
            (SELECT IF(qx.vendor_pending=1 AND qx.is_closed=0,1,0) $of)
        WHEN {$le}.title REGEXP '待裁決|待決策|轉呈決策|轉回第一層' THEN
            (SELECT IF(qx.disp_decided_at IS NULL AND qx.gm_decided_at IS NULL AND qx.is_closed=0,1,0) $of)
        ELSE NULL END)";
}

/**
 * @return array ['expr'=>SQL 運算式, 'after'=>int] ；資料表不齊或查詢失敗時 expr='NULL'（行為回到原本，鈴鐺不可因此壞掉）
 */
function qab_todo_context(PDO $db): array
{
    static $ctx = null;
    if ($ctx !== null) return $ctx;
    try {
        $expr = qab_todo_state_sql('le');
        if ($db->query("SELECT $expr FROM live_event le LIMIT 1") === false) throw new RuntimeException('probe failed');
        $v = $db->query("SELECT param_value FROM system_parameters WHERE param_group='QA_ABN' AND param_key='todo_persist_after_event_id' LIMIT 1")->fetchColumn();
        $after = ($v === false || !is_numeric($v)) ? PHP_INT_MAX : (int)$v;
        return $ctx = ['expr' => $expr, 'after' => $after];
    } catch (Throwable $e) {
        error_log('[qab_todo] ' . $e->getMessage());
        return $ctx = ['expr' => 'NULL', 'after' => PHP_INT_MAX];
    }
}
