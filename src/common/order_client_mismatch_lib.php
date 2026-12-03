<?php
// =============================================================================
// order_client_mismatch_lib.php — 「訂單客戶與料號主檔客戶不一致」的篩選條件與診斷（2026-10-28）
//
//  新增訂單時系統一定會用料號的客戶蓋掉訂單客戶，所以畫面新建的訂單建立當下不會不一致；
//  不一致多半來自批次匯入舊單、或建立後料號主檔／客戶主檔被改。這個檔案只負責「找出來並說明」，
//  不改任何資料（訂單訂單訂的客戶要改哪一邊，由管理員逐張決定）。
//  只有管理員看得到入口（訂單追蹤工具列按鈕＋後端 ot_is_admin 同規則把關）。
// =============================================================================

if (!function_exists('ot_client_mismatch_sql')) {
    /** WHERE 片段（$ot＝order_track 別名）：訂單客戶 ≠ 它綁定的料號主檔客戶（兩邊都有值才算）。 */
    function ot_client_mismatch_sql(string $ot = 'ot'): string {
        return "EXISTS (SELECT 1 FROM d_setting dsm
                         WHERE dsm.d_id = {$ot}.d_id_ID
                           AND dsm.Customer_Id IS NOT NULL AND dsm.Customer_Id <> ''
                           AND {$ot}.Client_name_ID IS NOT NULL AND {$ot}.Client_name_ID <> ''
                           AND {$ot}.Client_name_ID <> dsm.Customer_Id)";
    }
}

if (!function_exists('ot_client_mismatch_count')) {
    function ot_client_mismatch_count(PDO $db): int {
        try { return (int)$db->query("SELECT COUNT(*) FROM order_track ot WHERE " . ot_client_mismatch_sql('ot')
                                    )->fetchColumn(); }
        catch (Throwable $e) { return 0; }
    }
}

if (!function_exists('ot_client_mismatch_diagnose')) {
    /**
     * 診斷一張訂單列（需含 Order_id、Client_name_ID、Client_name、d_id、d_id_ID）。
     * 回傳 ['type'=>'A'..'D','title'=>短標題,'why'=>原因,'advice'=>建議]；不是不一致回 null。
     */
    function ot_client_mismatch_diagnose(PDO $db, array $row): ?array {
        $ocId = trim((string)($row['Client_name_ID'] ?? ''));
        $pk   = (int)($row['d_id_ID'] ?? 0);
        if ($ocId === '' || !$pk) return null;
        $q = $db->prepare("SELECT ds.Customer_Id, cl.customer FROM d_setting ds LEFT JOIN customer_list cl ON cl.customer_id = ds.Customer_Id WHERE ds.d_id = ?");
        $q->execute([$pk]);
        $p = $q->fetch(PDO::FETCH_ASSOC);
        if (!$p || (string)$p['Customer_Id'] === '' || (string)$p['Customer_Id'] === $ocId) return null;
        $pcId = (string)$p['Customer_Id'];
        $pcName = (string)($p['customer'] ?? '');
        $oq = $db->prepare("SELECT customer FROM customer_list WHERE customer_id = ?");
        $oq->execute([$ocId]);
        $ocName = (string)($oq->fetchColumn() ?: ($row['Client_name'] ?? ''));

        // A：訂單客戶名下其實有「同料號文字」的另一筆主檔 → 多半是綁錯主檔
        $cq = $db->prepare("SELECT d_id FROM d_setting WHERE D_Setting_Id = ? AND Customer_Id = ? LIMIT 3");
        $cq->execute([(string)($row['d_id'] ?? ''), $ocId]);
        $cands = $cq->fetchAll(PDO::FETCH_COLUMN);
        $norm = function ($s) { return preg_replace('/[\s\(\)（）\/、,，]/u', '', (string)$s); };
        $a = $norm($ocName); $b = $norm($pcName);
        $similar  = $a !== '' && $b !== '' && (mb_strpos($b, $a) !== false || mb_strpos($a, $b) !== false);
        $sameBase = preg_replace('/[A-Z]$/', '', $ocId) === preg_replace('/[A-Z]$/', '', $pcId);

        if ($cands) {
            return ['type' => 'A', 'title' => '綁到他家同名料號',
                'why' => "訂單客戶「{$ocName}」名下其實有同名料號（料號主檔 d_id=" . implode('/', $cands) . "），但訂單綁的是「{$pcName}」名下的同名料號。同一個料號編號在多家客戶各有一筆主檔，批次匯入或文字比對時綁錯。",
                'advice' => '改綁料號：把訂單的料號改綁到訂單客戶名下那一筆（d_id=' . implode('/', $cands) . '），客戶不用改。'];
        }
        if ($similar || $sameBase) {
            return ['type' => 'B', 'title' => '客戶改名／合併／重複主檔',
                'why' => "兩邊客戶名稱互相包含或編號只差尾碼（{$ocId}「{$ocName}」vs {$pcId}「{$pcName}」），疑似客戶主檔改名、合併、重複建立或重編號後，訂單沒有跟著更新。",
                'advice' => "先確認是不是同一家：是→以料號為準更新訂單客戶為「{$pcName}」，並考慮合併重複的客戶主檔；不是→改綁訂單客戶名下的料號。"];
        }
        if (trim((string)($row['Client_name'] ?? '')) === '') {
            return ['type' => 'C', 'title' => '訂單客戶名稱漏填',
                'why' => "訂單的客戶名稱欄是空的，只剩客戶編號 {$ocId}，與料號客戶「{$pcName}」不同。",
                'advice' => "先確認 {$ocId} 是哪家客戶：料號客戶正確就改訂單客戶為「{$pcName}」，否則改綁料號。"];
        }
        return ['type' => 'D', 'title' => '客戶完全不同',
            'why' => "訂單客戶「{$ocName}」與料號主檔客戶「{$pcName}」不是同一家，且訂單客戶名下沒有同名料號。可能是①訂單綁錯料號（批次匯入以料號文字比對錯綁）②料號主檔的客戶設錯。",
            'advice' => "人工判斷：查圖面／報價單／客戶訂單確認真正客戶。訂單客戶正確→在「{$ocName}」名下建立或改綁此料號；料號客戶才對→改訂單客戶。"];
    }
}
