<?php
// OreadyReply_ForPm_BaseOfTime_ajax.php
// 由 OreadyReply_ForPm_BaseOfTime.php include，請勿直接開啟。
// session_start() 已由主檔案執行。

// ── 移轉相關動作的後端權限守門（鐵律8：前端按鈕擋不夠，後端要同規則再擋一次）──
// 只針對「移轉/取消移轉/快速同步移轉/直接標記已移轉」這四個高風險寫入動作補後端授權檢查；
// 其餘動作目前仍只靠前端按鈕可見性把關，屬既有缺口、不在本次異動範圍。
$_oready_transfer_guard_actions = ['transfer_process', 'quick_sync_transfer', 'cancel_transfer', 'mark_process_transferred'];
if (isset($_POST['action']) && in_array($_POST['action'], $_oready_transfer_guard_actions, true)) {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/role_features_helper.php';
    if (!isset($db)) {
        $_oready_guard_conn = new DBConnection();
        $db = $_oready_guard_conn->getPDO();
    }
    $_oready_guard_uid = intval($_SESSION['id'] ?? 0);
    if (!oready_resolve_can_transfer($db, $_oready_guard_uid, $_SERVER['PHP_SELF'])) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => '無移轉權限，請聯絡管理員設定角色功能']);
        exit;
    }
}

// AJAX BOM UPDATE HANDLER
if (isset($_POST['action']) && $_POST['action'] === 'update_bom_info') {

    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';

    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => ''];

    if (!isset($db)) {
        if (class_exists('DBConnection')) {
            try {
                $connInstance = new DBConnection();
                $db = $connInstance->getPDO();
            } catch (Exception $e) {
                $response['message'] = '資料庫連接實例化失敗: ' . $e->getMessage();
                echo json_encode($response);
                exit;
            }
        }
        if (!isset($db)) {
            $response['message'] = '資料庫連接失敗，無法處理請求。';
            echo json_encode($response);
            exit;
        }
    }

    // 修正：允許多筆訂單綁定，因此 order_id 非必填，改為檢查 order_pcs_json
    if (!isset($_POST['bom']) || !isset($_POST['client_name']) || !isset($_POST['order_pcs_json']) || !array_key_exists('bom_ps', $_POST)) {
        $response['message'] = '錯誤：缺少 BOM、客戶名稱、訂單 ID 或 BOM 備註參數。';
        echo json_encode($response);
        exit;
    }

    $bom_to_update        = trim($_POST['bom']);
    $client_name_to_update = trim($_POST['client_name']);
    $bom_ps_to_update     = $_POST['bom_ps'];
    $modified_by          = $_SESSION['id'] ?? 'system_ajax_update';
    session_write_close();

    if (empty($bom_to_update)) {
        $response['message'] = '錯誤：BOM 不可為空。';
        echo json_encode($response);
        exit;
    }
    
    // 處理多筆訂單綁定
    $order_pcs_json = $_POST['order_pcs_json'] ?? '[]';
    $orders = json_decode($order_pcs_json, true);
    
    // 決定 bom 主檔的 o_order_id (僅供參考或舊系統相容，取第一筆或 'B')
    $primary_order_id = 'B'; // 預設備庫
    if (!empty($orders) && is_array($orders) && count($orders) > 0) {
        $primary_order_id = $orders[0]['order_id'];
    }

    try {
        $db->beginTransaction();

        // 1. 更新 bom 主檔 (Client_Name, bom_ps, o_order_id 備用)
        $stmt = $db->prepare("UPDATE bom 
                SET Client_Name = :client_name, 
                    bom_ps = :bom_ps,
                    o_order_id = :o_order_id, 
                    Modified_At = NOW(),
                    Modified_By = :modified_by,
                    d_setting_id = :d_setting_id
                WHERE bom = :bom");
        $stmt->bindParam(':client_name', $client_name_to_update, PDO::PARAM_STR);
        $stmt->bindParam(':bom_ps', $bom_ps_to_update, PDO::PARAM_STR);
        $stmt->bindParam(':o_order_id', $primary_order_id, PDO::PARAM_STR);
        $stmt->bindParam(':modified_by', $modified_by, PDO::PARAM_STR);
        // 如果有傳 d_id (實際上是 d_setting_id)，也順便更新，確保關聯正確
        $d_setting_id = !empty($_POST['d_setting_id']) ? $_POST['d_setting_id'] : null;
        $stmt->bindParam(':d_setting_id', $d_setting_id, $d_setting_id ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $stmt->bindParam(':bom', $bom_to_update, PDO::PARAM_STR);
        $stmt->execute();

        // 2. 同步更新 bom_order_process_map
        // 先刪除此 BOM 的所有舊對應
        $db->prepare("DELETE FROM bom_order_process_map WHERE bom = ?")->execute([$bom_to_update]);
        
        if ($primary_order_id !== 'B' && !empty($orders)) {
            $ins = $db->prepare("INSERT INTO bom_order_process_map (bom, order_id, allocated_qty) VALUES (?, ?, ?)");
            foreach ($orders as $o) {
                $pcs = !empty($o['pcs']) ? $o['pcs'] : null;
                $ins->execute([$bom_to_update, $o['order_id'], $pcs]);
            }
        }

        $db->commit();

        // 確認 bom 是否存在
        $checkExist = $db->prepare("SELECT COUNT(*) FROM bom WHERE bom = ?");
        $checkExist->execute([$bom_to_update]);
        if ($checkExist->fetchColumn() == 0) {
            $response['message'] = '更新失敗：找不到指定的 BOM。';
        } else {
            $response['success'] = true;
            $response['message'] = 'BOM 資料更新成功。';
        }

    } catch (PDOException $e) {
        if ($db->inTransaction()) $db->rollBack();
        $response['message'] = '資料庫操作錯誤：' . $e->getMessage();
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        $response['message'] = '系統錯誤：' . $e->getMessage();
    }

    echo json_encode($response);
    exit;
}

// ── 更改 BOM 綁定的料號：本人密碼解鎖／改綁。規則與實作見 src/common/bom_part_rebind_lib.php ──
else if (isset($_POST['action']) && in_array($_POST['action'], ['bom_part_info', 'bom_part_unlock', 'bom_part_rebind'], true)) {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    require_once '../../src/common/bom_part_rebind_lib.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $uid = (int)($_SESSION['id'] ?? 0);
    $bomNo = trim((string)($_POST['bom'] ?? ''));
    if (!$uid) { echo json_encode(['success'=>false,'message'=>'未登入']); exit; }
    if ($bomNo === '') { echo json_encode(['success'=>false,'message'=>'缺少 BOM']); exit; }
    $pAct = $_POST['action'];
    try {
        if (!bpr_can_edit($db, $uid)) { echo json_encode(['success'=>false,'message'=>'沒有更改料號的權限，請聯絡管理員在角色功能設定勾選「更改 BOM 綁定的料號」']); exit; }

        if ($pAct === 'bom_part_info') {
            echo json_encode(['success'=>true,'unlocked'=>bpr_unlock_valid($uid, $bomNo)]); exit;
        }
        if ($pAct === 'bom_part_unlock') {
            $g = eg_own_password_gate($db, $uid, (string)($_POST['password'] ?? ''), 'bom_part_rebind');
            if (!$g['ok']) { echo json_encode(['success'=>false,'message'=>$g['msg']]); exit; }
            bpr_unlock_mark($uid, $bomNo);
            echo json_encode(['success'=>true]); exit;
        }

        // bom_part_rebind
        if (!bpr_unlock_valid($uid, $bomNo)) { echo json_encode(['success'=>false,'code'=>'LOCKED','message'=>'請先按鎖頭並輸入本人密碼解鎖（解鎖已逾時請重新解鎖）']); exit; }
        $newDid = trim((string)($_POST['d_setting_id'] ?? ''));
        if (!preg_match('/^[0-9]+$/', $newDid)) { echo json_encode(['success'=>false,'message'=>'請先從搜尋結果挑選要改綁的料號']); exit; }
        $st = $db->prepare("SELECT b.d_setting_id, b.d_id, b.Client_Name, COALESCE(ocl.customer,'') AS old_cust
                            FROM bom b LEFT JOIN d_setting ods ON ods.d_id=b.d_setting_id
                            LEFT JOIN customer_list ocl ON ocl.customer_id=ods.Customer_Id WHERE b.bom=?");
        $st->execute([$bomNo]);
        $old = $st->fetch(PDO::FETCH_ASSOC);
        if (!$old) { echo json_encode(['success'=>false,'message'=>'找不到這張 BOM']); exit; }
        $s = $db->prepare("SELECT ds.d_id, COALESCE(ds.D_Setting_Id, CAST(ds.d_id AS CHAR),'') AS display_id, COALESCE(ds.Customer_Id,'') AS customer_id, COALESCE(cl.customer,'') AS customer_name
                           FROM d_setting ds LEFT JOIN customer_list cl ON cl.customer_id=ds.Customer_Id WHERE ds.d_id=? LIMIT 1");
        $s->execute([$newDid]);
        $ds = $s->fetch(PDO::FETCH_ASSOC);
        if (!$ds) { echo json_encode(['success'=>false,'message'=>'找不到料號設定 d_setting_id='.$newDid]); exit; }
        if ((string)$old['d_setting_id'] === (string)$ds['d_id']) { echo json_encode(['success'=>false,'message'=>'新料號與目前綁定的相同，沒有變動']); exit; }
        $oldCust = trim((string)($old['old_cust'] !== '' ? $old['old_cust'] : $old['Client_Name']));
        $newCust = trim((string)$ds['customer_name']);
        if ($newCust !== '' && $oldCust !== '' && $newCust !== $oldCust && empty($_POST['confirm_client'])) {
            $oc = 0;
            try { $q = $db->prepare("SELECT COUNT(*) FROM bom_order_process_map WHERE bom=?"); $q->execute([$bomNo]); $oc = (int)$q->fetchColumn(); } catch (Throwable $e) {}
            $msg = "要把這張 BOM 改綁到「不同客戶」的料號：\n客戶：{$oldCust} → {$newCust}\n料號：{$old['d_id']} → {$ds['display_id']}";
            if ($oc > 0) $msg .= "\n\n這張 BOM 已綁定 {$oc} 筆訂單，改綁後訂單不會跟著改，請事後確認訂單是否也要重新綁定。";
            echo json_encode(['success'=>false,'code'=>'NEED_CONFIRM','message'=>$msg], JSON_UNESCAPED_UNICODE); exit;
        }
        $nm = (string)($_SESSION['user_cname'] ?? ($_SESSION['userName'] ?? $uid));
        $db->beginTransaction();
        if ($newCust !== '') {
            $db->prepare("UPDATE bom SET d_setting_id=?, d_id=?, Client_Name=?, Modified_By=?, Modified_At=NOW() WHERE bom=?")
               ->execute([$ds['d_id'], $ds['display_id'], $newCust, $uid, $bomNo]);
        } else {
            $db->prepare("UPDATE bom SET d_setting_id=?, d_id=?, Modified_By=?, Modified_At=NOW() WHERE bom=?")
               ->execute([$ds['d_id'], $ds['display_id'], $uid, $bomNo]);
        }
        $chg = json_encode([
            ['field'=>'d_setting_id','old'=>$old['d_setting_id'],'new'=>$ds['d_id']],
            ['field'=>'d_id','old'=>$old['d_id'],'new'=>$ds['display_id']],
            ['field'=>'Client_Name','old'=>$oldCust,'new'=>$newCust !== '' ? $newCust : $oldCust],
        ], JSON_UNESCAPED_UNICODE);
        $db->prepare("INSERT INTO audit_log (action_type, target_type, target_id, target_name, changes, user_id, operator, created_at)
                      VALUES ('update','bom_part_rebind',?,?,?,?,?,NOW())")->execute([$bomNo, $bomNo, $chg, $uid, $nm]);
        $db->commit();
        bpr_unlock_clear($uid, $bomNo);
        echo json_encode(['success'=>true,'d_setting_id'=>$ds['d_id'],'display_id'=>$ds['display_id'],'customer_id'=>$ds['customer_id'],'customer_name'=>$newCust !== '' ? $newCust : $oldCust], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        if (isset($db) && $db->inTransaction()) $db->rollBack();
        echo json_encode(['success'=>false,'message'=>'處理失敗：' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ── 修改發單數（bom.sqty）：資訊／本人密碼解鎖／儲存。規則與實作見 src/common/bom_qty_edit_lib.php ──
else if (isset($_POST['action']) && in_array($_POST['action'], ['bom_qty_info', 'bom_qty_unlock', 'bom_qty_save'], true)) {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    require_once '../../src/common/bom_qty_edit_lib.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $uid = (int)($_SESSION['id'] ?? 0);
    $bomNo = trim((string)($_POST['bom'] ?? ''));
    if (!$uid) { echo json_encode(['success'=>false,'message'=>'未登入']); exit; }
    if ($bomNo === '') { echo json_encode(['success'=>false,'message'=>'缺少 BOM']); exit; }
    $qAct = $_POST['action'];
    try {
        $canEdit = bqe_can_edit($db, $uid);
        $isAdm = $canEdit && bqe_is_admin($db, $uid);

        if ($qAct === 'bom_qty_info') {
            // 任何人都看得到修改紀錄；能不能改另外回報
            $st = $db->prepare("SELECT sqty FROM bom WHERE bom=?"); $st->execute([$bomNo]);
            $cur = $st->fetchColumn();
            if ($cur === false) { echo json_encode(['success'=>false,'message'=>'找不到這張 BOM']); exit; }
            $out = ['success'=>true, 'qty'=>(int)$cur, 'history'=>bqe_history($db, $bomNo), 'can_edit'=>$canEdit, 'is_admin'=>$isAdm];
            if ($canEdit) {
                $u = bqe_usage($db, $bomNo);
                $out['usage'] = $u; $out['usage_text'] = bqe_usage_text($u);
                $out['unlocked'] = bqe_unlock_valid($uid, $bomNo);
            }
            echo json_encode($out, JSON_UNESCAPED_UNICODE); exit;
        }

        if (!$canEdit) { echo json_encode(['success'=>false,'message'=>'沒有修改發單數的權限，請聯絡管理員在角色功能設定勾選「修改發單數」']); exit; }

        if ($qAct === 'bom_qty_unlock') {
            $g = eg_own_password_gate($db, $uid, (string)($_POST['password'] ?? ''), 'bom_qty_edit');
            if (!$g['ok']) { echo json_encode(['success'=>false,'message'=>$g['msg']]); exit; }
            bqe_unlock_mark($uid, $bomNo);
            echo json_encode(['success'=>true]); exit;
        }

        // bom_qty_save
        if (!bqe_unlock_valid($uid, $bomNo)) { echo json_encode(['success'=>false,'code'=>'LOCKED','message'=>'請先按鎖頭並輸入本人密碼解鎖（解鎖已逾時請重新解鎖）']); exit; }
        $newRaw = trim((string)($_POST['new_qty'] ?? ''));
        if (!preg_match('/^[0-9]+$/', $newRaw) || (int)$newRaw < 1 || (int)$newRaw > 99999999) {
            echo json_encode(['success'=>false,'message'=>'發單數必須是 1 以上的整數']); exit;
        }
        $newQty = (int)$newRaw;
        $st = $db->prepare("SELECT sqty FROM bom WHERE bom=?"); $st->execute([$bomNo]);
        $oldQ = $st->fetchColumn();
        if ($oldQ === false) { echo json_encode(['success'=>false,'message'=>'找不到這張 BOM']); exit; }
        $oldQty = (int)$oldQ;
        if ($newQty === $oldQty) { echo json_encode(['success'=>false,'message'=>'數量沒有變動']); exit; }
        $u = bqe_usage($db, $bomNo);
        $utext = bqe_usage_text($u);
        if ($newQty < $oldQty && $u['total'] > 0) {
            if (!$isAdm) {
                echo json_encode(['success'=>false,'code'=>'DECREASE_BLOCKED',
                    'message'=>"這張 BOM 已有 {$utext}，改少會影響既有資料，暫時不允許。\n要改少請由管理員操作（改多不受限制）。"], JSON_UNESCAPED_UNICODE); exit;
            }
            if (empty($_POST['confirm_decrease'])) {
                echo json_encode(['success'=>false,'code'=>'NEED_CONFIRM',
                    'message'=>"這張 BOM 已有 {$utext}。\n把發單數由 {$oldQty} 改少為 {$newQty} 會影響這些既有資料，確定要改嗎？"], JSON_UNESCAPED_UNICODE); exit;
            }
        }
        bqe_ensure_schema($db);   // DDL 一定在交易之前
        $nm = (string)($_SESSION['user_cname'] ?? ($_SESSION['userName'] ?? $uid));
        $db->beginTransaction();
        $db->prepare("UPDATE bom SET sqty=?, Modified_At=NOW(), Modified_By=? WHERE bom=?")->execute([$newQty, $uid, $bomNo]);
        // 各製程的投入量若原本等於整張 BOM 發單數（整批發單）就一起改；拆批／分批發單的製程數量不動
        $sy = $db->prepare("UPDATE bom_ing SET sqty=? WHERE bom=? AND sqty=?");
        $sy->execute([$newQty, $bomNo, $oldQty]);
        $synced = $sy->rowCount();
        $db->prepare("INSERT INTO bom_qty_change_log (bom,old_qty,new_qty,synced_ing_rows,usage_json,changed_by,changed_by_name,changed_at)
                      VALUES (?,?,?,?,?,?,?,NOW())")
           ->execute([$bomNo, $oldQty, $newQty, $synced, json_encode($u), $uid, $nm]);
        $chg = json_encode([['field'=>'sqty','old'=>$oldQty,'new'=>$newQty]], JSON_UNESCAPED_UNICODE);
        $db->prepare("INSERT INTO audit_log (action_type, target_type, target_id, target_name, changes, user_id, operator, created_at)
                      VALUES ('update','bom_sqty',?,?,?,?,?,NOW())")->execute([$bomNo, $bomNo, $chg, $uid, $nm]);
        $db->commit();
        bqe_unlock_clear($uid, $bomNo);
        echo json_encode(['success'=>true,'qty'=>$newQty,'synced'=>$synced,'history'=>bqe_history($db, $bomNo)], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        if (isset($db) && $db->inTransaction()) $db->rollBack();
        echo json_encode(['success'=>false,'message'=>'處理失敗：' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// AJAX COMPLETED BOM SEARCH HANDLER
else if (isset($_POST['action']) && $_POST['action'] === 'search_completed_bom') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';

    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => '', 'data' => []];

    if (!isset($db)) {
        if (class_exists('DBConnection')) {
            try {
                $connInstance = new DBConnection();
                $db = $connInstance->getPDO();
            } catch (Exception $e) {
                $response['message'] = '資料庫連接實例化失敗: ' . $e->getMessage();
                echo json_encode($response);
                exit;
            }
        }
        if (!isset($db)) {
            $response['message'] = '資料庫連接失敗，無法處理請求。';
            echo json_encode($response);
            exit;
        }
    }

    if (!isset($_POST['searchTerm']) || trim($_POST['searchTerm']) === '') {
        $response['message'] = '錯誤：缺少搜索條件。';
        echo json_encode($response);
        exit;
    }

    $searchTerm = trim($_POST['searchTerm']);

    // 本跳窗的顯示上限（只顯示最新的 N 筆）。前端顯示的「顯示上限」文字一律用回傳的這個值，
    // 不要在前端另外寫死一份數字，否則之後調整這裡前端會繼續顯示舊上限（鐵律4）。
    $completedSearchLimit = 50;

    try {
        $searchTermWildcard = '%' . $searchTerm . '%';

        // 排序用的「結案日期」：closed_at 是 2026-05-22 才上線的手動結案功能才會填，在那之前就已
        // processing_state='1' 的舊資料（約 89%）是 NULL；BOM 編號固定為 B-YYYMMDDNNN（民國年3碼+MMDD+流水3碼），
        // 故沒有 closed_at 時退回用 BOM 編號回推的日期。判定與 OreadyReply_completed_query.php 的
        // $OCQ_EFFDATE 完全相同，兩邊排序才會一致（同一筆資料在跳窗與完整查詢頁的先後順序不會互相矛盾）。
        $effDateExpr = "COALESCE(DATE(b.closed_at), STR_TO_DATE(CONCAT(
                CAST(SUBSTRING(SUBSTRING_INDEX(b.bom,'-',-1),1,3) AS UNSIGNED) + 1911, '-',
                SUBSTRING(SUBSTRING_INDEX(b.bom,'-',-1),4,2), '-',
                SUBSTRING(SUBSTRING_INDEX(b.bom,'-',-1),6,2)
            ), '%Y-%m-%d'))";
        $whereSql = "b.processing_state = '1'
                  AND (b.bom LIKE :searchTerm OR b.d_id LIKE :searchTerm OR b.Client_Name LIKE :searchTerm)";

        // 0. 先算「符合條件的總筆數」（不受顯示上限影響），讓前端能提示是否超過上限、要不要改用完整查詢
        $stmtCnt = $db->prepare("SELECT COUNT(*) FROM bom b WHERE $whereSql");
        $stmtCnt->bindParam(':searchTerm', $searchTermWildcard, PDO::PARAM_STR);
        $stmtCnt->execute();
        $totalCount = (int)$stmtCnt->fetchColumn();

        // 1. 撈符合條件的已完工 BOM（processing_state='1'），依結案日期由新到舊取最新的 N 筆
        // client_name_display：優先用 customer_list.customer（若有綁定 d_setting_id），否則用 bom.Client_Name
        $sql = "SELECT b.bom, b.d_id, b.Client_Name, b.sqty AS Qty, b.priority_type,
                       COALESCE(cl.customer, b.Client_Name) AS client_name_display,
                       b.d_setting_id, b.closed_by,
                       DATE_FORMAT(b.closed_at,'%Y-%m-%d %H:%i') AS closed_at,
                       u_close.user_cname AS closed_by_name
                FROM bom b
                LEFT JOIN d_setting ds ON ds.d_id = b.d_setting_id
                LEFT JOIN customer_list cl ON cl.customer_id = ds.Customer_Id
                LEFT JOIN user u_close ON u_close.id = b.closed_by
                WHERE $whereSql
                ORDER BY $effDateExpr DESC, b.bom DESC
                LIMIT $completedSearchLimit";
        $stmt = $db->prepare($sql);
        $stmt->bindParam(':searchTerm', $searchTermWildcard, PDO::PARAM_STR);
        $stmt->execute();
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $response['total'] = $totalCount;
        $response['limit'] = $completedSearchLimit;

        if (!empty($results)) {
            $bom_list = array_column($results, 'bom');
            $ph = implode(',', array_fill(0, count($bom_list), '?'));

            // 2. 批量撈 bom_ing（每個 bom+bom_sn 取最新一筆，避免重複）
            $sp = $db->prepare("
                SELECT bi.bom, bi.bom_sn, bi.process_no, pn.ProcessName,
                       DATE_FORMAT(bi.outsource_date,'%Y/%m/%d') AS outsource_date,
                       DATE_FORMAT(bi.return_date,'%Y/%m/%d') AS return_date,
                       ml.maker_id
                FROM bom_ing bi
                INNER JOIN (
                    SELECT bom, bom_sn, MAX(bom_ing_fid) AS max_fid
                    FROM bom_ing
                    WHERE bom IN ($ph)
                    GROUP BY bom, bom_sn
                ) latest ON bi.bom_ing_fid = latest.max_fid
                LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
                LEFT JOIN maker_list ml ON ml.maker_id_no = bi.maker_id_no
                ORDER BY bi.bom, CAST(bi.bom_sn AS UNSIGNED)
            ");
            $sp->execute($bom_list);
            $proc_map = []; $max_count = 0;
            foreach ($sp->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $proc_map[$p['bom']][] = $p;
            }
            foreach ($proc_map as $b => $ps) {
                if (count($ps) > $max_count) $max_count = count($ps);
            }
            foreach ($results as &$row) {
                $row['processes'] = $proc_map[$row['bom']] ?? [];
            }
            unset($row);

            // 3. 批量撈 bom_ing_transfer_log 最新單價（每 bom+bom_sn 取最新一筆）
            $price_map = []; // [bom][bom_sn] = {price, modified_unit_price}
            $sp2 = $db->prepare("
                SELECT tl.bom, tl.bom_sn, tl.price, tl.modified_unit_price
                FROM bom_ing_transfer_log tl
                INNER JOIN (
                    SELECT bom, bom_sn, MAX(transfer_id) AS max_id
                    FROM bom_ing_transfer_log
                    WHERE (price > 0 OR modified_unit_price > 0) AND bom IN ($ph)
                    GROUP BY bom, bom_sn
                ) latest ON tl.bom = latest.bom AND tl.bom_sn = latest.bom_sn AND tl.transfer_id = latest.max_id
                WHERE tl.bom IN ($ph)
            ");
            $sp2->execute(array_merge($bom_list, $bom_list));
            foreach ($sp2->fetchAll(PDO::FETCH_ASSOC) as $tl) {
                $price_map[$tl['bom']][$tl['bom_sn']] = [
                    'price'               => $tl['price'],
                    'modified_unit_price' => $tl['modified_unit_price'],
                ];
            }

            $response['success']           = true;
            $response['data']              = $results;
            $response['max_process_count'] = $max_count;
            $response['price_map']         = $price_map;
        } else {
            $response['success']           = true;
            $response['data']              = [];
            $response['max_process_count'] = 0;
            $response['price_map']         = [];
            $response['message']           = '查無已完工資料。';
        }
    } catch (PDOException $e) {
        $response['message'] = '資料庫操作錯誤：' . $e->getMessage();
    } catch (Exception $e) {
        $response['message'] = '系統錯誤：' . $e->getMessage();
    }

    echo json_encode($response);
    exit;
}

// AJAX VENDOR/MAKER SEARCH HANDLER (MODIFIED)
// 該製程站沒有廠商時，依主檔管理「廠內廠商對應的製程大類／小類」回傳要預帶的廠內廠商（唯讀）
else if (isset($_POST['action']) && $_POST['action'] === 'internal_maker_for_process') {
    include_once '../../src/common/DBConnection.php';
    header('Content-Type: application/json');
    try {
        if (!isset($db)) { $_imb_conn = new DBConnection(); $db = $_imb_conn->getPDO(); }
        require_once '../../src/common/internal_maker_bind_lib.php';
        $_imb = imb_resolve($db, (int)($_POST['process_no'] ?? 0));
        echo json_encode(['success' => true, 'maker' => $_imb], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'maker' => null]);
    }
    exit;
}
else if (isset($_POST['action']) && $_POST['action'] === 'search_maker') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';

    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => '', 'data' => []];

    if (!isset($db)) {
        if (class_exists('DBConnection')) {
            try {
                $connInstance = new DBConnection();
                $db = $connInstance->getPDO();
            } catch (Exception $e) {
                $response['message'] = '資料庫連接實例化失敗: ' . $e->getMessage();
                echo json_encode($response);
                exit;
            }
        }
        if (!isset($db)) {
            $response['message'] = '資料庫連接失敗，無法處理請求。';
            echo json_encode($response);
            exit;
        }
    }

    if (!isset($_POST['term']) || !isset($_POST['search_type'])) {
        $response['message'] = '錯誤：缺少搜索條件或類型。';
        echo json_encode($response);
        exit;
    }

    $term = trim($_POST['term']);
    $search_type = $_POST['search_type']; // 'no' or 'name'

    if ($term === '') {
        $response['success'] = true; // Return success with empty data array
        echo json_encode($response);
        exit;
    }

    try {
        // 同時搜尋廠商編號與廠商中文，編號優先排序
        $sql = "SELECT `maker_id_no`,`maker_id`,`m_category`,`m_process_items`,
                       `m_tel`,`m_tel2`,`m_fax`,`factory_address`,`contact_person`,`contact_title`
                FROM `maker_list`
                WHERE (maker_id_no LIKE :term OR maker_id LIKE :term2)
                  AND (status IS NULL OR status != 'X')
                ORDER BY
                    CASE WHEN maker_id_no LIKE :term3 THEN 0 ELSE 1 END,
                    maker_id_no ASC
                LIMIT 20";

        $stmt = $db->prepare($sql);
        $searchTermWildcard = '%' . $term . '%';
        $stmt->bindParam(':term',  $searchTermWildcard, PDO::PARAM_STR);
        $stmt->bindParam(':term2', $searchTermWildcard, PDO::PARAM_STR);
        $stmt->bindParam(':term3', $searchTermWildcard, PDO::PARAM_STR);
        $stmt->execute();
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Always return the list of results
        $response['success'] = true;
        $response['data'] = $results;
        if (empty($results)) {
            $response['message'] = '查無資料。';
        }
    } catch (PDOException $e) {
        $response['message'] = '資料庫操作錯誤：' . $e->getMessage();
    }

    echo json_encode($response);
    exit;
}

// AJAX TRANSFER PROCESS HANDLER
else if (isset($_POST['action']) && $_POST['action'] === 'transfer_process') {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';

    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => ''];

    if (!isset($db)) {
        if (class_exists('DBConnection')) {
            try {
                $connInstance = new DBConnection();
                $db = $connInstance->getPDO();
            } catch (Exception $e) {
                $response['message'] = '資料庫連接實例化失敗: ' . $e->getMessage();
                echo json_encode($response);
                exit;
            }
        }
        if (!isset($db)) {
            $response['message'] = '資料庫連接失敗，無法處理請求。';
            echo json_encode($response);
            exit;
        }
    }

    // Validate input
    if (empty($_POST['bom_ing_fid']) || empty($_POST['transfer_date']) || empty($_POST['maker_no']) || empty($_POST['maker_name'])) {
        $response['message'] = '錯誤：移轉日期與廠商資訊不可為空。';
        echo json_encode($response);
        exit;
    }

    $bom_ing_fid = $_POST['bom_ing_fid'];
    $transfer_datetime = $_POST['transfer_date'] . ' 00:00:00';
    $maker_no = trim($_POST['maker_no']);
    $maker_name = trim($_POST['maker_name']);
    $user_id = $_SESSION['id'] ?? 'system_transfer';
    session_write_close();

    // ── 發單前置檢查（2026-11-17）：上一關 QC 必須「已檢驗且按完工」才能發到這一關（管理員可確認後略過）；
    //    整站發單（沒填數量）時，本站數量不可大於上一關良品數。
    try {
        require_once '../../src/common/role_features_helper.php';
        require_once '../../src/common/bom_reorder_lib.php';
        $_qcBlk = bro_prev_qc_block($db, (int)$bom_ing_fid);
        if ($_qcBlk && !(!empty($_POST['qc_override']) && oready_resolve_is_admin($db, (int)$user_id, '/EGsystem/views/pm/OreadyReply_ForPm_BaseOfTime.php'))) {
            $response['message'] = $_qcBlk['message'];
            $response['code'] = 'QC_BLOCK';
            echo json_encode($response, JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (!isset($_POST['send_qty']) || trim((string)$_POST['send_qty']) === '') {
            require_once '../../src/common/bom_outsource_lib.php';
            $_sq = $db->prepare("SELECT bom, bom_sn, sqty, processing_state FROM bom_ing WHERE bom_ing_fid = ?");
            $_sq->execute([(int)$bom_ing_fid]);
            if ($_sr = $_sq->fetch(PDO::FETCH_ASSOC)) {
                $_pv = eg_bom_outsource_prev_station_qty($db, (string)$_sr['bom'], (int)$_sr['bom_sn']);
                // 畫面只有「待發單／加工中且還有未發量」才會出現「發單數量」欄位；欄位不出現時（例如這站已發完、已回廠待驗）
                // 這個檢查叫人去填一個看不到的欄位，等於卡死，故此時不擋（沒有新的發單量要核對）。
                $_sentSt = $db->prepare("SELECT COALESCE(SUM(send_qty),0) FROM bom_ing_outsource_batch WHERE bom_ing_fid = ? AND rework_order_id IS NULL");
                $_sentSt->execute([(int)$bom_ing_fid]);
                $_canQtyField = in_array((string)$_sr['processing_state'], ['N', 'ing'], true) && ((float)$_sr['sqty'] - (float)$_sentSt->fetchColumn()) > 1e-9;
                if ($_canQtyField && ($_pv['source'] ?? 'fallback') !== 'fallback' && (float)$_sr['sqty'] > (float)$_pv['qty'] + 1e-9 && empty($_POST['over_ok'])) {
                    $response['message'] = '發單數 ' . (float)$_sr['sqty'] . ' 超過上一關目前可領的良品數 ' . (float)$_pv['qty'] . '（' . $_pv['label'] . '）。請在「發單數量」填入不超過上一關的數量，分批發單。';
                    $response['code'] = 'QTY_OVER';
                    echo json_encode($response, JSON_UNESCAPED_UNICODE);
                    exit;
                }
            }
        }
    } catch (Throwable $_e) { error_log('[transfer_process precheck] ' . $_e->getMessage()); }

    // ── 分批發單（2026-10-30）：可選的「發單數量」。留空＝照舊（整站一起發，完全不動流水帳）；
    //    有填：不可超過「上一關可領量」與「本站尚未發出的量」，記成流水帳的一批（第二批起不重設製程列的廠商／日期）。
    $sendQtyRaw = isset($_POST['send_qty']) ? trim((string)$_POST['send_qty']) : '';
    if ($sendQtyRaw !== '') {
        try {
            require_once '../../src/common/bom_outsource_lib.php';
            $sendQty = (float)$sendQtyRaw;
            if ($sendQty <= 0) { $response['message'] = '發單數量必須大於 0（要整站一起發請留空）'; echo json_encode($response); exit; }
            eg_bom_outsource_ensure_schema($db);   // 建表（DDL）一定要在交易之前，交易中呼叫會隱式 commit 導致後面 commit 丟 no active transaction
            $db->beginTransaction();
            $tr = $db->prepare("SELECT bi.bom, bi.bom_sn, bi.sqty, bi.processing_state FROM bom_ing bi WHERE bi.bom_ing_fid = ? FOR UPDATE");
            $tr->execute([(int)$bom_ing_fid]);
            $trow = $tr->fetch(PDO::FETCH_ASSOC);
            if (!$trow) throw new Exception('找不到這個製程');
            if (!in_array($trow['processing_state'], ['N', 'ing'], true)) throw new Exception('這一站目前不是「待發單／加工中」（狀態 ' . $trow['processing_state'] . '），無法分批發單，請重新整理');
            $sentSt = $db->prepare("SELECT COALESCE(SUM(send_qty),0) FROM bom_ing_outsource_batch WHERE bom_ing_fid = ? AND rework_order_id IS NULL");
            $sentSt->execute([(int)$bom_ing_fid]);
            $sent = (float)$sentSt->fetchColumn();
            $stageQty = (float)$trow['sqty'];
            if ($sent + $sendQty > $stageQty + 1e-9) throw new Exception('本站總量 ' . $stageQty . '，已發 ' . $sent . '，這次最多只能再發 ' . max(0, $stageQty - $sent));
            $prev = eg_bom_outsource_prev_station_qty($db, (string)$trow['bom'], (int)$trow['bom_sn']);
            if (empty($_POST['over_ok']) && ($prev['source'] ?? 'fallback') !== 'fallback' && $sent + $sendQty > (float)$prev['qty'] + 1e-9) {
                throw new Exception('上一關目前只有 ' . $prev['qty'] . ' 件良品可領（' . $prev['label'] . '），本站已發 ' . $sent . '，這次最多只能再發 ' . max(0, (float)$prev['qty'] - $sent));
            }
            $appending = ($trow['processing_state'] === 'ing' && $sent > 0);
            if (!$appending) {
                // 分批發單已開出一批在外的貨，這站一定要進「加工中」才會列在發單日欄、才按得到回廠；
                // 這裡不可沿用整站移轉的「有舊 QC 紀錄就維持原狀態」（那會讓批次已建、狀態卻停在 N＝畫面看不到）。只有已按完工者維持不動。
                $db->prepare("UPDATE bom_ing SET processing_state = IF(qc_completed = 1, processing_state, 'ing'),
                                 outsource_date = ?, maker_id_no = ?, maker_id = ?, Modified_At = NOW(), Modified_By = ? WHERE bom_ing_fid = ?")
                   ->execute([$transfer_datetime, $maker_no, $maker_name, $user_id, (int)$bom_ing_fid]);
            }
            eg_bom_outsource_open_batch($db, (int)$bom_ing_fid, $maker_no, $maker_name, $sendQty, $_POST['transfer_date'], null,
                $appending ? '分批發單（追加批次）' : '分批發單（第一批）', is_numeric($user_id) ? (int)$user_id : null);
            $db->commit();
            $response['success'] = true;
            $response['message'] = $appending ? ('已追加一批：' . $sendQty . ' 件發給 ' . $maker_name) : ('製程已移轉，第一批 ' . $sendQty . ' 件發給 ' . $maker_name . '（尚有 ' . max(0, $stageQty - $sendQty) . ' 件未發）');
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $response['message'] = $e->getMessage();
        }
        echo json_encode($response);
        exit;
    }

    try {
        $sql = "UPDATE bom_ing
                SET processing_state = IF(
                        qc_completed = 1
                        OR EXISTS(SELECT 1 FROM qc_check WHERE bom_ing_fid_ref = bom_ing.bom_ing_fid LIMIT 1),
                        processing_state,
                        'ing'
                    ),
                    outsource_date = :transfer_date, maker_id_no = :maker_no, maker_id = :maker_name, Modified_At = NOW(), Modified_By = :user_id
                WHERE bom_ing_fid = :bom_ing_fid";
        $stmt = $db->prepare($sql);
        $stmt->execute([':transfer_date' => $transfer_datetime, ':maker_no' => $maker_no, ':maker_name' => $maker_name, ':user_id' => $user_id, ':bom_ing_fid' => $bom_ing_fid]);
        $response['success'] = true;
        $response['message'] = '製程已成功移轉。';
    } catch (PDOException $e) {
        $response['message'] = '資料庫操作錯誤：' . $e->getMessage();
    }
    echo json_encode($response);
    exit;
}

// AJAX QUICK SYNC TRANSFER HANDLER
// QC檢驗製程與目前製程不同步時的快速移轉：對「QC檢驗到的那一關」寫入移轉日+廠商，
// 並以今天作為回廠日；若QC已完工(qc_completed=1)或該關本來就是P或免驗(is_exclude_qc=1)直接跳待移轉(P)，否則回到QC待驗(Q)
else if (isset($_POST['action']) && $_POST['action'] === 'quick_sync_transfer') {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';

    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => ''];

    if (!isset($db)) {
        if (class_exists('DBConnection')) {
            try {
                $connInstance = new DBConnection();
                $db = $connInstance->getPDO();
            } catch (Exception $e) {
                $response['message'] = '資料庫連接實例化失敗: ' . $e->getMessage();
                echo json_encode($response);
                exit;
            }
        }
        if (!isset($db)) {
            $response['message'] = '資料庫連接失敗，無法處理請求。';
            echo json_encode($response);
            exit;
        }
    }

    if (empty($_POST['bom_ing_fid']) || empty($_POST['transfer_date']) || empty($_POST['maker_no']) || empty($_POST['maker_name'])) {
        $response['message'] = '錯誤：移轉日期與廠商資訊不可為空。';
        echo json_encode($response);
        exit;
    }

    $qs_fid = (int)$_POST['bom_ing_fid'];
    $qs_transfer_datetime = $_POST['transfer_date'] . ' 00:00:00';
    $qs_maker_no = trim($_POST['maker_no']);
    $qs_maker_name = trim($_POST['maker_name']);
    $qs_user_id = $_SESSION['id'] ?? 'system_qsync';
    session_write_close();

    try {
        $qs_chk = $db->prepare("SELECT bi.bom_ing_fid, bi.processing_state, bi.qc_completed, bi.sqty, pn.is_exclude_qc
                                FROM bom_ing bi
                                LEFT JOIN process_no pn ON bi.process_no = pn.ProcessNo
                                WHERE bi.bom_ing_fid = ? LIMIT 1");
        $qs_chk->execute([$qs_fid]);
        $qs_row = $qs_chk->fetch(PDO::FETCH_ASSOC);

        if (!$qs_row) {
            $response['message'] = '找不到對應的製程記錄。';
            echo json_encode($response);
            exit;
        }
        if (!in_array($qs_row['processing_state'], ['N', 'ing', 'Q', 'P'], true)) {
            $response['message'] = '此製程狀態(' . $qs_row['processing_state'] . ')已結單或已跳過，無法快速移轉，請重新整理畫面。';
            echo json_encode($response);
            exit;
        }

        // 最終狀態：QC已完工 / 本來就是P(QC已驗畢待移轉) / 免驗製程 → P；否則正常回廠 → Q
        $qs_final_state = (!empty($qs_row['qc_completed']) || $qs_row['processing_state'] === 'P' || !empty($qs_row['is_exclude_qc'])) ? 'P' : 'Q';

        $db->beginTransaction();

        $qs_upd = $db->prepare("UPDATE bom_ing
                SET outsource_date = :od, maker_id_no = :mno, maker_id = :mname,
                    return_date = NOW(), processing_state = :st, Modified_At = NOW(), Modified_By = :uid
                WHERE bom_ing_fid = :fid");
        $qs_upd->execute([
            ':od' => $qs_transfer_datetime,
            ':mno' => $qs_maker_no,
            ':mname' => $qs_maker_name,
            ':st' => $qs_final_state,
            ':uid' => $qs_user_id,
            ':fid' => $qs_fid,
        ]);

        // 稽核留痕：比照回廠(_update_bom_ing_status.php)寫入 bom_ing_event
        $qs_note = 'QC/生管製程不同步快速移轉：移轉日=' . $_POST['transfer_date'] . '，廠商=' . $qs_maker_name . '，回廠日=今天，狀態 → ' . $qs_final_state;
        $qs_ins = $db->prepare("INSERT INTO bom_ing_event
            (bom_ing_fid, event_type, affected_qty, target_maker_id, event_note, Created_By)
            VALUES (:fid, 'quick_sync_transfer', :qty, :maker, :note, :uid)");
        $qs_ins->execute([
            ':fid' => $qs_fid,
            ':qty' => $qs_row['sqty'],
            ':maker' => $qs_maker_no,
            ':note' => $qs_note,
            ':uid' => $qs_user_id,
        ]);

        $db->commit();
        $response['success'] = true;
        $response['message'] = '已快速移轉並回廠，狀態 → ' . $qs_final_state;
        $response['new_state'] = $qs_final_state;
    } catch (Exception $e) {
        if ($db instanceof PDO && $db->inTransaction()) $db->rollBack();
        $response['message'] = '資料庫操作錯誤：' . $e->getMessage();
    }
    echo json_encode($response);
    exit;
}

// AJAX UPDATE BOM DELIVERY DATE HANDLER (MANUAL SETTING)
else if (isset($_POST['action']) && $_POST['action'] === 'update_bom_delivery_date') {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';

    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => ''];

    if (!isset($db)) {
        if (class_exists('DBConnection')) {
            try {
                $connInstance = new DBConnection();
                $db = $connInstance->getPDO();
            } catch (Exception $e) {
                $response['message'] = 'DB Error: ' . $e->getMessage();
                echo json_encode($response);
                exit;
            }
        }
    }

    $bom = $_POST['bom'] ?? '';
    $delivery_date = $_POST['delivery_date'] ?? null; // YYYY-MM-DD or empty

    try {
        $sql = "UPDATE bom SET Delivery_date = :delivery_date, Modified_At = NOW(), Modified_By = :modified_by WHERE bom = :bom";
        $stmt = $db->prepare($sql);
        $modified_by = $_SESSION['id'] ?? 'system_ajax';
        session_write_close();
        $val = empty($delivery_date) ? null : $delivery_date;
        $stmt->execute([':delivery_date' => $val, ':modified_by' => $modified_by, ':bom' => $bom]);
        $response['success'] = true;
        $response['message'] = '交期更新成功';
    } catch (Exception $e) {
        $response['message'] = 'Error: ' . $e->getMessage();
    }
    echo json_encode($response);
    exit;
}

// AJAX UPDATE SYSTEM PARAMETERS HANDLER
else if (isset($_POST['action']) && $_POST['action'] === 'update_system_params') {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';

    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => ''];

    if (!isset($db)) {
        if (class_exists('DBConnection')) {
            try {
                $connInstance = new DBConnection();
                $db = $connInstance->getPDO();
            } catch (Exception $e) {
                $response['message'] = 'DB Error: ' . $e->getMessage();
                echo json_encode($response);
                exit;
            }
        }
    }

    $yellow = $_POST['yellow'] ?? '';
    $red = $_POST['red'] ?? '';
    $red_days_before = $_POST['red_days_before'] ?? '';
    $process = $_POST['process'] ?? '';
    $show_workday = $_POST['show_workday'] ?? 'false'; // 'true' or 'false' string
    $buffer_mode  = $_POST['buffer_mode']  ?? 'false';

    try {
        // Update light-control-sd
        $lightVal = json_encode(['yellow' => $yellow, 'red' => $red, 'red_days_before' => $red_days_before]);
        $sql1 = "INSERT INTO system_parameters (param_group, param_key, param_value, description) VALUES ('BOM_SETTING', 'light-control-sd', :val, '燈號設定') ON DUPLICATE KEY UPDATE param_value = :val2";
        $stmt1 = $db->prepare($sql1);
        $stmt1->execute([':val' => $lightVal, ':val2' => $lightVal]);

        // Update process_day
        $processVal = json_encode(['day' => $process]);
        $sql2 = "INSERT INTO system_parameters (param_group, param_key, param_value, description) VALUES ('BOM_SETTING', 'process_day', :val, '製程天數') ON DUPLICATE KEY UPDATE param_value = :val2";
        $stmt2 = $db->prepare($sql2);
        $stmt2->execute([':val' => $processVal, ':val2' => $processVal]);

        // Update show_workday
        $showWorkdayVal = json_encode(['show' => ($show_workday === 'true')]);
        $sql3 = "INSERT INTO system_parameters (param_group, param_key, param_value, description) VALUES ('BOM_SETTING', 'show_workday', :val, '顯示工作天數') ON DUPLICATE KEY UPDATE param_value = :val2";
        $stmt3 = $db->prepare($sql3);
        $stmt3->execute([':val' => $showWorkdayVal, ':val2' => $showWorkdayVal]);

        // Update buffer_mode (方案一)
        $bufferModeVal = json_encode(['enabled' => ($buffer_mode === 'true')]);
        $sql4 = "INSERT INTO system_parameters (param_group, param_key, param_value, description) VALUES ('BOM_SETTING', 'buffer_mode', :val, '緩衝比模式開關') ON DUPLICATE KEY UPDATE param_value = :val2";
        $stmt4 = $db->prepare($sql4);
        $stmt4->execute([':val' => $bufferModeVal, ':val2' => $bufferModeVal]);

        $response['success'] = true;
        $response['message'] = '設定已更新';
    } catch (Exception $e) {
        $response['message'] = 'Error: ' . $e->getMessage();
    }
    echo json_encode($response);
    exit;
}

// AJAX GET INVALID CUSTOMER DATA HANDLER
else if (isset($_POST['action']) && $_POST['action'] === 'get_invalid_customer_data') {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';

    header('Content-Type: application/json');
    $response = ['success' => false, 'data' => []];

    if (!isset($db)) {
        if (class_exists('DBConnection')) {
            $connInstance = new DBConnection();
            $db = $connInstance->getPDO();
        }
    }

    try {
        // Assuming 'is_inactive' column exists. 0=valid, 1=invalid.
        $customers = $db->query("SELECT customer_id, customer, is_inactive FROM customer_list ORDER BY customer ASC")->fetchAll(PDO::FETCH_ASSOC);
        $response['success'] = true;
        $response['data'] = $customers;
    } catch (Exception $e) {
        $response['message'] = '資料讀取失敗：' . $e->getMessage();
    }
    echo json_encode($response);
    exit;
}

// AJAX UPDATE INVALID CUSTOMER STATUS HANDLER
else if (isset($_POST['action']) && $_POST['action'] === 'update_invalid_customer_status') {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';

    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => ''];

    if (!isset($db)) {
        if (class_exists('DBConnection')) {
            $connInstance = new DBConnection();
            $db = $connInstance->getPDO();
        }
    }

    $invalid_ids = $_POST['invalid_ids'] ?? [];

    try {
        $db->beginTransaction();

        // Reset all customers to valid first
        $db->exec("UPDATE customer_list SET is_inactive = 0");

        // Then, set the specified ones to invalid
        if (!empty($invalid_ids)) {
            $placeholders = implode(',', array_fill(0, count($invalid_ids), '?'));
            $stmt = $db->prepare("UPDATE customer_list SET is_inactive = 1 WHERE customer_id IN ($placeholders)");
            $stmt->execute($invalid_ids);
        }

        $db->commit();
        $response['success'] = true;
        $response['message'] = '無效客戶設定已更新';
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        $response['message'] = '更新失敗: ' . $e->getMessage();
    }
    echo json_encode($response);
    exit;
}

// AJAX UPDATE SALES UNIT SETTING HANDLER
else if (isset($_POST['action']) && $_POST['action'] === 'update_sales_unit_setting') {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';

    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => ''];

    if (!isset($db)) {
        if (class_exists('DBConnection')) {
            $connInstance = new DBConnection();
            $db = $connInstance->getPDO();
        }
        if (!isset($db)) {
            $response['message'] = '資料庫連接失敗。';
            echo json_encode($response);
            exit;
        }
    }
    $sales_unit_id = $_POST['sales_unit_id'] ?? '';
    $val = json_encode(['id' => $sales_unit_id]);

    try {
        $stmt = $db->prepare("INSERT INTO system_parameters (param_group, param_key, param_value, description) VALUES ('SALES_SETTING', 'sales_unit_id', :val, '業務單位設定') ON DUPLICATE KEY UPDATE param_value = :val2");
        $stmt->execute([':val' => $val, ':val2' => $val]);
        $response['success'] = true;
        $response['message'] = '業務單位設定已更新';
    } catch (Exception $e) {
        $response['message'] = '更新失敗: ' . $e->getMessage();
    }
    echo json_encode($response);
    exit;
}

// AJAX UPDATE「負責業務」篩選欄位顯示開關（僅系統管理員；預設隱藏）
else if (isset($_POST['action']) && $_POST['action'] === 'update_sales_filter_visibility') {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    include_once '../../src/common/role_features_helper.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    if (!isset($_SESSION['id'])) { echo json_encode(['success' => false, 'message' => '未登入，請重新整理頁面後再試。']); exit; }
    // 前端只是不顯示開關，這裡才是真正的守門（鐵律8）
    if (!oready_resolve_is_admin($db, (int)$_SESSION['id'], $_SERVER['PHP_SELF'])) {
        echo json_encode(['success' => false, 'message' => '只有系統管理員可以變更此設定']); exit;
    }
    $show = !empty($_POST['show']) && $_POST['show'] !== '0' && $_POST['show'] !== 'false';
    $val = json_encode(['show' => $show]);
    try {
        $stmt = $db->prepare("INSERT INTO system_parameters (param_group, param_key, param_value, description) VALUES ('SALES_SETTING', 'show_sales_filter', :val, 'BOM總覽「負責業務」篩選欄位是否顯示') ON DUPLICATE KEY UPDATE param_value = :val2");
        $stmt->execute([':val' => $val, ':val2' => $val]);
        echo json_encode(['success' => true, 'show' => $show]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => '更新失敗: ' . $e->getMessage()]);
    }
    exit;
}

// AJAX GET SALES SETTINGS DATA HANDLER
else if (isset($_POST['action']) && $_POST['action'] === 'get_sales_settings_data') {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';

    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => '', 'data' => []];

    if (!isset($db)) {
        if (class_exists('DBConnection')) {
            $connInstance = new DBConnection();
            $db = $connInstance->getPDO();
        }
    }

    try {
        // Fetch Customers
        $customers = $db->query("SELECT customer_id, customer, customer_address FROM customer_list WHERE is_inactive = 0 ORDER BY customer ASC")->fetchAll(PDO::FETCH_ASSOC);
        
        // Fetch Departments
        $departments = $db->query("SELECT id, name, parent_id, level FROM department ORDER BY level ASC, sort_order ASC")->fetchAll(PDO::FETCH_ASSOC);

        // Fetch Users with Department and Position info
        // Assuming user_department_position_map links users to departments and positions
        $sqlUsers = "SELECT u.id, u.user_cname, m.department_id, p.name as position_name, m.is_main
                     FROM user u 
                     JOIN user_department_position_map m ON u.id = m.user_id 
                     JOIN position p ON m.position_id = p.id 
                     WHERE COALESCE(u.state,1) NOT IN (0,90)
                     ORDER BY u.user_cname ASC, m.is_main DESC";
        $users = $db->query($sqlUsers)->fetchAll(PDO::FETCH_ASSOC);
        
        // Fetch Current Mappings
        $mappings = $db->query("SELECT customer_id, user_id, role FROM customer_sales WHERE is_active = 1")->fetchAll(PDO::FETCH_ASSOC);
        
        // Fetch Current Sales Unit Setting
        $salesUnitSetting = null;
        $stmtSetting = $db->prepare("SELECT param_value FROM system_parameters WHERE param_group = 'SALES_SETTING' AND param_key = 'sales_unit_id'");
        $stmtSetting->execute();
        $settingRow = $stmtSetting->fetch(PDO::FETCH_ASSOC);
        if ($settingRow) {
            $salesUnitSetting = json_decode($settingRow['param_value'], true);
        }

        // 「負責業務」篩選欄位是否顯示（預設隱藏；只有系統管理員看得到開關，後端另有同規則把關）
        include_once '../../src/common/role_features_helper.php';
        $showSalesFilter = false;
        $stmtSf = $db->prepare("SELECT param_value FROM system_parameters WHERE param_group = 'SALES_SETTING' AND param_key = 'show_sales_filter'");
        $stmtSf->execute();
        $sfRow = $stmtSf->fetch(PDO::FETCH_ASSOC);
        if ($sfRow) { $sfv = json_decode($sfRow['param_value'], true); $showSalesFilter = !empty($sfv['show']); }
        $canManageSalesFilter = isset($_SESSION['id']) && oready_resolve_is_admin($db, (int)$_SESSION['id'], $_SERVER['PHP_SELF']);

        $response['success'] = true;
        $response['data'] = [
            'customers' => $customers,
            'departments' => $departments,
            'users' => $users,
            'mappings' => $mappings,
            'sales_unit_setting' => $salesUnitSetting,
            'show_sales_filter' => $showSalesFilter,
            'can_manage_sales_filter' => $canManageSalesFilter,
        ];
    } catch (Exception $e) {
        $response['message'] = '資料讀取失敗：' . $e->getMessage();
    }
    echo json_encode($response);
    exit;
}

// AJAX GET ORDERS FOR EDIT (Include allocation info)
else if (isset($_POST['action']) && $_POST['action'] === 'get_orders_for_edit') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json');

    if (!isset($db)) {
        $connInstance = new DBConnection();
        $db = $connInstance->getPDO();
    }

    $d_id        = trim($_POST['d_id']  ?? ''); // d_setting_id（數字）
    $current_bom = trim($_POST['bom']   ?? '');

    if (empty($d_id)) {
        echo json_encode(['success' => true, 'orders' => []]);
        exit;
    }

    try {
        // ── 與 get_orders_for_d_id 相同的四段 fallback 策略 ──
        $orders          = [];
        $strategy_used   = '';
        $strategy_errors = [];

        // 策略A: d_id_ID + JOIN d_setting（最嚴謹）
        $sql_A = "SELECT ot.Order_id, ot.Order_oo, ot.Qty, ot.Open_Qty,
                         CASE
                             WHEN ot.split_seq = 1 THEN
                                 ot.Qty - COALESCE((
                                     SELECT SUM(child.Qty)
                                     FROM order_track child
                                     WHERE child.parent_order_id = ot.Order_id AND child.split_seq > 1
                                 ), 0)
                             ELSE ot.Qty END AS Qty, ot.Open_Qty, DATE_FORMAT(ot.Delivery_date,'%Y-%m-%d') AS Delivery_date,
                         COALESCE(ot.Specification,'') AS Specification,
                         COALESCE(ot.order_ps,'') AS order_ps,
                         COALESCE(ot.Processing_items,'') AS Processing_items,
                         COALESCE(ot.Order_ps,'') AS Order_ps
                  FROM order_track ot
                  INNER JOIN d_setting ds ON ds.d_id = ot.d_id_ID
                  WHERE ot.d_id_ID = ?
                    AND (ot.Order_status IS NULL OR ot.Order_status <> 9)
                  ORDER BY CAST(RIGHT(ot.Order_oo, 10) AS UNSIGNED) DESC, ot.Order_oo DESC LIMIT 50
";
        try {
            $s = $db->prepare($sql_A);
            $s->execute([$d_id]);
            $orders = $s->fetchAll(PDO::FETCH_ASSOC);
            $strategy_used = 'A';
        } catch(PDOException $eA) { $strategy_errors[] = 'A:'.$eA->getMessage(); }

        // 策略B: d_id_ID 無 JOIN
        if (empty($orders)) {
            $sql_B = "SELECT ot.Order_id, ot.Order_oo, ot.Qty, ot.Open_Qty,
                             CASE
                                 WHEN ot.split_seq = 1 THEN
                                     ot.Qty - COALESCE((
                                         SELECT SUM(child.Qty)
                                         FROM order_track child
                                         WHERE child.parent_order_id = ot.Order_id AND child.split_seq > 1
                                     ), 0)
                                 ELSE ot.Qty END AS Qty, ot.Open_Qty, DATE_FORMAT(ot.Delivery_date,'%Y-%m-%d') AS Delivery_date,
                             COALESCE(ot.Specification,'') AS Specification,
                             COALESCE(ot.order_ps,'') AS order_ps,
                             COALESCE(ot.Processing_items,'') AS Processing_items,
                             COALESCE(ot.Order_ps,'') AS Order_ps
                      FROM order_track ot
                      WHERE ot.d_id_ID = ?
                        AND (ot.Order_status IS NULL OR ot.Order_status <> 9)
                      ORDER BY CAST(RIGHT(ot.Order_oo, 10) AS UNSIGNED) DESC, ot.Order_oo DESC LIMIT 50
";
            try {
                $s = $db->prepare($sql_B);
                $s->execute([$d_id]);
                $orders = $s->fetchAll(PDO::FETCH_ASSOC);
                $strategy_used = 'B';
            } catch(PDOException $eB) { $strategy_errors[] = 'B:'.$eB->getMessage(); }
        }

        // 策略C: fallback 到 order_track.d_id（舊欄位）
        if (empty($orders)) {
            $sql_C = "SELECT ot.Order_id, ot.Order_oo, ot.Qty, ot.Open_Qty,
                             CASE
                                 WHEN ot.split_seq = 1 THEN
                                     ot.Qty - COALESCE((
                                         SELECT SUM(child.Qty)
                                         FROM order_track child
                                         WHERE child.parent_order_id = ot.Order_id AND child.split_seq > 1
                                     ), 0)
                                 ELSE ot.Qty END AS Qty, ot.Open_Qty, DATE_FORMAT(ot.Delivery_date,'%Y-%m-%d') AS Delivery_date,
                             COALESCE(ot.Specification,'') AS Specification,
                             COALESCE(ot.order_ps,'') AS order_ps,
                             COALESCE(ot.Processing_items,'') AS Processing_items,
                             COALESCE(ot.Order_ps,'') AS Order_ps
                      FROM order_track ot
                      WHERE ot.d_id = ?
                        AND (ot.Order_status IS NULL OR ot.Order_status <> 9)
                      ORDER BY CAST(RIGHT(ot.Order_oo, 10) AS UNSIGNED) DESC, ot.Order_oo DESC LIMIT 50
";
            try {
                $s = $db->prepare($sql_C);
                $s->execute([$d_id]);
                $orders = $s->fetchAll(PDO::FETCH_ASSOC);
                $strategy_used = 'C';
            } catch(PDOException $eC) { $strategy_errors[] = 'C:'.$eC->getMessage(); }
        }

        // ── 取本 BOM 已綁定量 ──
        $my_allocs = [];
        if (!empty($current_bom)) {
            try {
                $stmt_my = $db->prepare("SELECT order_id, allocated_qty FROM bom_order_process_map WHERE bom = ?");
                $stmt_my->execute([$current_bom]);
                while ($r = $stmt_my->fetch(PDO::FETCH_ASSOC)) {
                    $my_allocs[$r['order_id']] = $r['allocated_qty'];
                }
            } catch(PDOException $eM) { $strategy_errors[] = 'my_allocs:'.$eM->getMessage(); }
        }

        // ── 取其他 BOM 對各訂單的佔用量 ──
        $other_allocs = [];
        if (!empty($current_bom)) {
            try {
                $stmt_other = $db->prepare("SELECT order_id, SUM(allocated_qty) AS used FROM bom_order_process_map WHERE bom != ? GROUP BY order_id");
                $stmt_other->execute([$current_bom]);
                while ($r = $stmt_other->fetch(PDO::FETCH_ASSOC)) {
                    $other_allocs[$r['order_id']] = $r['used'];
                }
            } catch(PDOException $eO) { $strategy_errors[] = 'other_allocs:'.$eO->getMessage(); }
        }

        // ── 附加綁定資訊到每筆訂單 ──
        foreach ($orders as &$o) {
            $oid = $o['Order_id'];
            $o['my_allocated']        = $my_allocs[$oid] ?? 0;
            $o['is_bound']            = array_key_exists($oid, $my_allocs);
            $used_by_others           = $other_allocs[$oid] ?? 0;
            // available = 訂單總數 - 其他BOM佔用（不含本BOM，本BOM的份額可自由調整）
            $o['available_qty_for_bind'] = max(0, (int)$o['Qty'] - (int)$used_by_others);
        }
        unset($o);
        require_once __DIR__ . '/../../src/common/qab_remake_track_lib.php';
        $orders = qrt_adjust_order_candidates($db, $orders, (string)($current_bom ?? ''));

        // ── 偵測料號 ID 不一致（相同料號文字但不同 d_id_ID 的訂單）──
        $mismatch_info = null;
        if (!empty($current_bom) && !empty($d_id)) {
            try {
                $stmt_bdt = $db->prepare("SELECT d_id FROM bom WHERE bom = ?");
                $stmt_bdt->execute([$current_bom]);
                $bom_d_id_text = $stmt_bdt->fetchColumn();

                if ($bom_d_id_text) {
                    $stmt_mm = $db->prepare(
                        "SELECT DISTINCT ot.d_id_ID, ds.D_Setting_Id
                         FROM order_track ot
                         LEFT JOIN d_setting ds ON ds.d_id = ot.d_id_ID
                         WHERE ot.d_id = ?
                           AND ot.d_id_ID IS NOT NULL
                           AND ot.d_id_ID != ?
                           AND (ot.Order_status IS NULL OR ot.Order_status <> 9)"
                    );
                    $stmt_mm->execute([$bom_d_id_text, (int)$d_id]);
                    $mismatched = $stmt_mm->fetchAll(PDO::FETCH_ASSOC);

                    if (!empty($mismatched)) {
                        $mismatch_info = [
                            'd_id_text'        => $bom_d_id_text,
                            'bom_d_setting_id' => (int)$d_id,
                            'mismatched'       => $mismatched,
                        ];
                    }
                }
            } catch (PDOException $eX) { /* 偵測失敗不影響主功能 */ }
        }

        echo json_encode([
            'success'         => true,
            'orders'          => $orders,
            'strategy_used'   => $strategy_used,
            'queried_value'   => $d_id,
            'strategy_errors' => $strategy_errors,
            'mismatch_info'   => $mismatch_info,
        ]);

    } catch(PDOException $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// AJAX UPDATE CUSTOMER SALES HANDLER
else if (isset($_POST['action']) && $_POST['action'] === 'update_customer_sales') {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';

    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => ''];

    if (!isset($db)) {
        if (class_exists('DBConnection')) {
            $connInstance = new DBConnection();
            $db = $connInstance->getPDO();
        }
    }

    $updates = $_POST['updates'] ?? [];
    if (is_string($updates)) {
        $updates = json_decode($updates, true);
    }
    $userId = $_SESSION['id'] ?? 0;

    try {
        $db->beginTransaction();
        
        // This is the UPSERT statement. It will INSERT if the (customer_id, role) pair is new.
        // If the pair already exists (violating the unique key uk_customer_role), it will UPDATE the existing row.
        $stmtUpsert = $db->prepare(
            "INSERT INTO customer_sales (customer_id, user_id, role, is_active, Created_By, Created_At) 
             VALUES (:cid, :uid_sales, :role, 1, :uid, NOW())
             ON DUPLICATE KEY UPDATE 
                user_id = VALUES(user_id), 
                is_active = 1,
                Created_By = VALUES(Created_By), 
                Created_At = NOW()" // Also update timestamp on update
        );

        // This statement is for when a salesperson is removed (set to '-- 請選擇 --').
        // It deactivates the assignment for that role.
        $stmtDeactivate = $db->prepare(
            "UPDATE customer_sales SET is_active = 0 WHERE customer_id = :cid AND role = :role"
        );
        
        foreach ($updates as $upd) {
            $cid = $upd['customer_id'];
            $p_uid = $upd['primary_user_id'];
            $d_uid = $upd['deputy_user_id'];
            
            // Handle Primary salesperson
            if (!empty($p_uid)) {
                // If a primary user is selected, perform an UPSERT.
                $stmtUpsert->execute([':cid' => $cid, ':uid_sales' => $p_uid, ':role' => 'primary', ':uid' => $userId]);
            } else {
                // If no primary user is selected, deactivate any existing primary assignment.
                $stmtDeactivate->execute([':cid' => $cid, ':role' => 'primary']);
            }
            
            // Handle Deputy salesperson
            if (!empty($d_uid)) {
                // If a deputy user is selected, perform an UPSERT.
                $stmtUpsert->execute([':cid' => $cid, ':uid_sales' => $d_uid, ':role' => 'deputy', ':uid' => $userId]);
            } else {
                // If no deputy user is selected, deactivate any existing deputy assignment.
                $stmtDeactivate->execute([':cid' => $cid, ':role' => 'deputy']);
            }
        }
        
        $db->commit();
        $response['success'] = true;
        $response['message'] = '業務設定已更新';
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        $response['message'] = '更新失敗: ' . $e->getMessage();
    }
    echo json_encode($response);
    exit;
}

// AJAX ADD NEW CUSTOMER HANDLER
else if (isset($_POST['action']) && $_POST['action'] === 'add_new_customer') {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';

    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => ''];

    if (!isset($db)) {
        if (class_exists('DBConnection')) {
            $connInstance = new DBConnection();
            $db = $connInstance->getPDO();
        }
    }

    $customer_id = $_POST['customer_id'] ?? '';
    $customer_name = $_POST['customer_name'] ?? '';
    $customer_address = $_POST['customer_address'] ?? '';

    try {
        // Check if ID exists
        $stmtCheck = $db->prepare("SELECT COUNT(*) FROM customer_list WHERE customer_id = :id");
        $stmtCheck->execute([':id' => $customer_id]);
        if ($stmtCheck->fetchColumn() > 0) {
            $response['message'] = '客戶代碼已存在';
            echo json_encode($response);
            exit;
        }

        $stmt = $db->prepare("INSERT INTO customer_list (customer_id, customer, customer_address, is_inactive) VALUES (:id, :name, :addr, 0)");
        $stmt->execute([':id' => $customer_id, ':name' => $customer_name, ':addr' => $customer_address]);
        $response['success'] = true;
        $response['message'] = '客戶已新增';
    } catch (Exception $e) {
        $response['message'] = '新增失敗: ' . $e->getMessage();
    }
    echo json_encode($response);
    exit;
}

// AJAX UPDATE CUSTOMER DATA HANDLER
else if (isset($_POST['action']) && $_POST['action'] === 'update_customer_data') {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';

    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => ''];

    if (!isset($db)) {
        if (class_exists('DBConnection')) {
            $connInstance = new DBConnection();
            $db = $connInstance->getPDO();
        }
    }

    $customer_id = $_POST['customer_id'] ?? '';
    $customer_name = $_POST['customer_name'] ?? '';
    $customer_address = $_POST['customer_address'] ?? '';

    try {
        $stmt = $db->prepare("UPDATE customer_list SET customer = :name, customer_address = :addr WHERE customer_id = :id");
        $stmt->execute([':name' => $customer_name, ':addr' => $customer_address, ':id' => $customer_id]);
        $response['success'] = true;
        $response['message'] = '客戶資料已更新';
    } catch (Exception $e) {
        $response['message'] = '更新失敗: ' . $e->getMessage();
    }
    echo json_encode($response);
    exit;
}

// AJAX SAVE FILE TAGS SETTING
else if (isset($_POST['action']) && $_POST['action'] === 'save_file_tags_setting') {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json');
    
    if (!isset($db)) {
        if (class_exists('DBConnection')) {
            $connInstance = new DBConnection();
            $db = $connInstance->getPDO();
        }
    }

    $tags_config = $_POST['tags_config'] ?? '[]';
    $user = $_SESSION['id'] ?? 'system';

    try {
        $sql = "INSERT INTO system_parameters (param_group, param_key, param_value, description, updated_by, updated_at) 
                VALUES ('BOM_FILE_TAGS', 'tags_config', :val, 'BOM檔案標籤設定', :user, NOW())
                ON DUPLICATE KEY UPDATE param_value = :val_upd, updated_by = :user_upd, updated_at = NOW()";
        $stmt = $db->prepare($sql);
        $stmt->execute([':val' => $tags_config, ':user' => $user, ':val_upd' => $tags_config, ':user_upd' => $user]);
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}
// AJAX GET FILE TAGS SETTING
else if (isset($_POST['action']) && $_POST['action'] === 'get_file_tags_setting') {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json');
    
    if (!isset($db)) {
        if (class_exists('DBConnection')) {
            $connInstance = new DBConnection();
            $db = $connInstance->getPDO();
        }
    }

    try {
        $stmt = $db->prepare("SELECT param_value FROM system_parameters WHERE param_group = 'BOM_FILE_TAGS' AND param_key = 'tags_config'");
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $config = $row ? json_decode($row['param_value'], true) : [];
        echo json_encode(['success' => true, 'config' => $config]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// AJAX GET BOM FILES HANDLER
else if (isset($_POST['action']) && $_POST['action'] === 'get_bom_files') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';

    header('Content-Type: application/json; charset=utf-8');
    $response = ['success' => false, 'files' => [], 'erp_files' => []];

    if (!isset($db)) {
        if (class_exists('DBConnection')) {
            try {
                $connInstance = new DBConnection();
                $db = $connInstance->getPDO();
            } catch (Exception $e) {
                // 忽略連線錯誤，僅影響料號查詢
            }
        }
    }
    
    $bom = $_POST['bom'] ?? '';
    if (empty($bom)) {
        $response['message'] = 'BOM is empty';
        echo json_encode($response);
        exit;
    }

    // 查詢料號 (d_id)
    $d_id = '';
    if (isset($db)) {
        $stmt = $db->prepare("SELECT d_id FROM bom WHERE bom = ?");
        $stmt->execute([$bom]);
        $d_id = $stmt->fetchColumn();
    }

    // Fetch tags config
    $tags_config = [];
    if (isset($db)) {
        $stmt = $db->prepare("SELECT param_value FROM system_parameters WHERE param_group = 'BOM_FILE_TAGS' AND param_key = 'tags_config'");
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $tags_config = json_decode($row['param_value'], true);
        }
    }

    require_once __DIR__ . '/../../src/common/bom_dir_lib.php';   // 資料夾位置走設定鍵 bom_scan_dir，不再寫死 Z: 磁碟機代號
    $scan_dir = eg_bom_scan_dir_auto(); // 實體路徑
    $url_dir = '/nas/';    // 網頁讀取路徑

    if (is_dir($scan_dir)) {
        $allFiles = scandir($scan_dir);
        foreach ($allFiles as $f) {
            if ($f === '.' || $f === '..') continue;
            // Check if file starts with BOM
            if (strpos($f, $bom) === 0) {
                $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
                if (in_array($ext, ['jpg', 'jpeg', 'png', 'pdf'])) {
                    $isPlus = (strpos($f, '++') !== false);
                    $fileList[] = [
                        'name' => $f,
                        'path' => $url_dir . $f,
                        'type' => $ext,
                        'is_plus' => $isPlus,
                        'mtime' => filemtime($scan_dir . $f)
                    ];
                }
            }
        }
        // Sort: Non-++ first, then by mtime desc
        usort($fileList, function($a, $b) {
            if ($a['is_plus'] !== $b['is_plus']) {
                return $a['is_plus'] ? 1 : -1; // false comes first
            }
            return $b['mtime'] - $a['mtime'];
        });
        $response['files'] = $fileList;
    }

    // --- Scan ERP Directory ---
    $erp_files = [];
    require_once __DIR__ . '/../../src/common/bom_dir_lib.php';   // 資料夾位置走設定鍵 bom_scan_dir，不再寫死 Z: 磁碟機代號
    // 路徑編碼與檔名轉回 UTF-8 一律交給 bom_dir_lib，呼叫端不可以自己再轉一次：
    // eg_bom_erp_scan_dir_auto() 回傳的已經是「檔案系統吃得到」的路徑，
    // 再 mb_convert_encoding 一次就轉壞了，is_dir() 直接 false＝整區安靜消失也不報錯。
    $erp_scan_path = eg_bom_erp_scan_dir_auto();

    if (is_dir($erp_scan_path)) {
        $files = scandir($erp_scan_path);
        foreach ($files as $f) {
            if ($f === '.' || $f === '..') continue;
            
            // 轉回 UTF-8 進行比對（本來就是合法 UTF-8 就原樣回傳，不會二次轉換弄壞檔名）
            $f_utf8 = eg_bom_name_utf8($f);
            
            // 篩選條件：開頭為 BOM 或 包含 [料號]
            $isMatchBOM = (strpos($f_utf8, $bom) === 0);
            $isMatchDid = ($d_id && strpos($f_utf8, "[$d_id]") !== false);
            
            if ($isMatchBOM || $isMatchDid) {
                $ext = strtolower(pathinfo($f_utf8, PATHINFO_EXTENSION));
                
                $file_tags = [];
                if (!empty($tags_config) && is_array($tags_config)) {
                    foreach ($tags_config as $config) {
                        $suffix = $config['suffix'] ?? '';
                        if ($suffix !== '') {
                            // 命中判定唯一實作在 bom_dir_lib（-H2＝-H 的第二份，見該函式說明）
                            // 1. BOM + 後綴（開頭）  2. [料號] + 後綴（檔名任一位置）
                            $seq = eg_bom_tag_seq($f_utf8, $bom . $suffix);
                            if ($seq === null && $d_id) {
                                $seq = eg_bom_tag_seq($f_utf8, "[$d_id]" . $suffix, true);
                            }
                            if ($seq !== null) {
                                $file_tags[] = [
                                    'label' => eg_bom_tag_label($config['label'] ?? '', $seq),
                                    'color' => $config['color'] ?? 'default'
                                ];
                            }
                        }
                    }
                } else {
                    // Legacy fallback if no config
                    $suffix = '-T';
                    $seq = eg_bom_tag_seq($f_utf8, $bom . $suffix);
                    if ($seq === null && $d_id) {
                        $seq = eg_bom_tag_seq($f_utf8, "[$d_id]" . $suffix, true);
                    }
                    if ($seq !== null) {
                        $file_tags[] = ['label' => eg_bom_tag_label('齒研報告', $seq), 'color' => 'success'];
                    }
                }
                
                $erp_files[] = [
                    'name' => $f_utf8,
                    'path' => '/nas/ERP/' . rawurlencode('資材(生管and業務)') . '/BOM/' . rawurlencode($f_utf8),
                    'type' => $ext,
                    'tags' => $file_tags,
                    'mtime' => filemtime($erp_scan_path . $f),
                    'match_type' => $isMatchBOM ? 'bom' : 'did'
                ];
            }
        }
        // 排序：依時間新到舊
        usort($erp_files, function($a, $b) {
            return $b['mtime'] - $a['mtime'];
        });
    }
    $response['erp_files'] = $erp_files;
    $response['success'] = true;

    echo json_encode($response, JSON_UNESCAPED_UNICODE);
    exit;
}

// AJAX GET REPORT DETAILS FOR POPOVER
else if (isset($_POST['action']) && $_POST['action'] === 'get_report_details_for_popover') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json');
    
    if (!isset($db)) {
        if (class_exists('DBConnection')) {
            $connInstance = new DBConnection();
            $db = $connInstance->getPDO();
        }
    }

    $fids = $_POST['bom_ing_fids'] ?? '';
    
    if (empty($fids)) {
        echo json_encode(['success' => false, 'message' => 'No FIDs provided']);
        exit;
    }

    // Sanitize FIDs
    $fidArray = explode(',', $fids);
    $fidArray = array_filter(array_map(function($val) {
        return is_numeric($val) ? intval($val) : null;
    }, $fidArray));
    
    if (empty($fidArray)) {
        echo json_encode(['success' => false, 'message' => 'Invalid FIDs']);
        exit;
    }

    $placeholders = implode(',', array_fill(0, count($fidArray), '?'));

    try {
        $sql = "
            SELECT 
                r.report_date,
                r.produced_qty,
                r.is_finished,
                (SELECT SUM(ng_qty) FROM pm_process_daily_ng WHERE report_id = r.report_id) as ng_qty,
                u.user_cname as operator,
                u2.user_cname as setup_operator,
                r.remark,
                r.setup_start_time,
                r.production_start_time,
                r.process_face,
                COALESCE(NULLIF(TRIM(m.field_no),''), m.machine) as machine_name
            FROM pm_process_daily_report r
            LEFT JOIN user u ON r.production_user_id = u.id
            LEFT JOIN user u2 ON r.setup_user_id = u2.id
            LEFT JOIN machine_list m ON r.machine_id = m.machine_id
            WHERE r.bom_ing_fid IN ($placeholders)
            ORDER BY r.report_date DESC, r.report_id DESC
            LIMIT 5
        ";
        $stmt = $db->prepare($sql);
        $stmt->execute(array_values($fidArray));
        $reports = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        echo json_encode(['success' => true, 'data' => $reports]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// AJAX GET ALL REPORTS FOR BOM (NEW)
else if (isset($_POST['action']) && $_POST['action'] === 'get_all_reports_for_bom') {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json');
    
    if (!isset($db)) {
        if (class_exists('DBConnection')) {
            $connInstance = new DBConnection();
            $db = $connInstance->getPDO();
        }
    }

    $bom = $_POST['bom'] ?? '';
    
    if (empty($bom)) {
        echo json_encode(['success' => false, 'message' => 'BOM is required']);
        exit;
    }

    try {
        $sql = "
            SELECT 
                pdr.*, 
                bi.bom_sn, 
                bi.process_no, 
                pn.ProcessName,
                u.user_cname as operator,
                u2.user_cname as setup_operator,
                COALESCE(NULLIF(TRIM(m.field_no),''), m.machine) as machine_name,
                (SELECT SUM(ng_qty) FROM pm_process_daily_ng WHERE report_id = pdr.report_id) as ng_qty
            FROM pm_process_daily_report pdr
            JOIN bom_ing bi ON pdr.bom_ing_fid = bi.bom_ing_fid
            LEFT JOIN machine_list m ON pdr.machine_id = m.machine_id
            LEFT JOIN process_no pn ON bi.process_no = pn.ProcessNo
            LEFT JOIN user u ON pdr.production_user_id = u.id
            LEFT JOIN user u2 ON pdr.setup_user_id = u2.id
            WHERE bi.bom = ?
            ORDER BY pdr.report_date DESC, pdr.report_id DESC
        ";
        $stmt = $db->prepare($sql);
        $stmt->execute([$bom]);
        $reports = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        echo json_encode(['success' => true, 'data' => $reports]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}


// ── 全域搜索：查詢已結案資料筆數 ───────────────────────────────────────────
else if (isset($_POST['action']) && $_POST['action'] === 'check_closed_bom') {
    header('Content-Type: application/json; charset=utf-8');
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $q = trim($_POST['q'] ?? '');
    if (empty($q)) { echo json_encode(['count' => 0]); exit; }
    try {
        $like = '%' . $q . '%';
        $stmt = $db->prepare("
            SELECT COUNT(*) FROM bom b
            WHERE (b.bom_ing_id = 1 OR b.processing_state = '1')
              AND (b.bom LIKE ? OR b.d_id LIKE ? OR b.Client_Name LIKE ? OR b.bom_ps LIKE ?)
        ");
        $stmt->execute([$like, $like, $like, $like]);
        echo json_encode(['count' => (int)$stmt->fetchColumn()]);
    } catch (PDOException $e) {
        echo json_encode(['count' => 0]);
    }
    exit;
}

// ── 取消移轉 ──────────────────────────────────────────────────────────────
else if (isset($_POST['action']) && $_POST['action'] === 'cancel_transfer') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $fid = trim($_POST['bom_ing_fid'] ?? '');
    $uid = $_SESSION['id'] ?? 'system';
    if (empty($fid)) { echo json_encode(['success'=>false,'message'=>'缺少fid']); exit; }
    try {
        // 先確認 bom_ing_fid 存在
        $chk = $db->prepare("SELECT bom_ing_fid, processing_state FROM bom_ing WHERE bom_ing_fid = ?");
        $chk->execute([$fid]);
        $row = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$row) { echo json_encode(['success'=>false,'message'=>'找不到對應製程記錄 (fid='.$fid.')']); exit; }
        $cur = $row['processing_state'];
        // 根據當前狀態決定行為
        if ($cur === 'N') {
            // 最初狀態，無反應
            echo json_encode(['success'=>false,'no_action'=>true,'message'=>'目前已是最初狀態(N)，無須回歸。','fid'=>$fid,'current_state'=>$cur]);
            exit;
        }
        if ($cur === 'P') {
            // P 狀態由 QC 回報，不做回歸
            echo json_encode(['success'=>false,'qc_state'=>true,'message'=>'本狀態由QC回報，不可手動回歸。','fid'=>$fid,'current_state'=>$cur]);
            exit;
        }
        // ing → N，Q → ing，E → P
        if ($cur === 'ing') {
            $new_state = 'N';
            $stmt = $db->prepare("UPDATE bom_ing SET processing_state='N', outsource_date=NULL, maker_id_no=NULL, maker_id=NULL, Modified_At=NOW(), Modified_By=:u WHERE bom_ing_fid=:f");
            $stmt->execute([':u'=>$uid, ':f'=>$fid]);
        } elseif ($cur === 'Q') {
            $new_state = 'ing';
            $stmt = $db->prepare("UPDATE bom_ing SET processing_state='ing', return_date=NULL, Modified_At=NOW(), Modified_By=:u WHERE bom_ing_fid=:f");
            $stmt->execute([':u'=>$uid, ':f'=>$fid]);
        } elseif ($cur === 'E') {
            $new_state = 'P';
            $stmt = $db->prepare("UPDATE bom_ing SET processing_state='P', Modified_At=NOW(), Modified_By=:u WHERE bom_ing_fid=:f");
            $stmt->execute([':u'=>$uid, ':f'=>$fid]);
        } elseif ($cur === 'skip') {
            // 取消跳過標記，回到最初狀態(N)
            $new_state = 'N';
            $stmt = $db->prepare("UPDATE bom_ing SET processing_state='N', Modified_At=NOW(), Modified_By=:u WHERE bom_ing_fid=:f");
            $stmt->execute([':u'=>$uid, ':f'=>$fid]);
            $db->prepare("INSERT INTO bom_ing_event (bom_ing_fid, event_type, event_note, Created_By) VALUES (?,?,?,?)")
                ->execute([$fid, 'unskip', '取消跳過標記，回到N', $uid]);
        } else {
            echo json_encode(['success'=>false,'message'=>'此狀態('.$cur.')不支援回歸。','fid'=>$fid,'current_state'=>$cur]);
            exit;
        }
        echo json_encode(['success'=>true,'message'=>'已回歸至前一狀態('.$new_state.')','rows_affected'=>$stmt->rowCount(),'fid'=>$fid,'prev_state'=>$cur,'new_state'=>$new_state]);
    } catch(PDOException $e){ echo json_encode(['success'=>false,'message'=>$e->getMessage(),'fid'=>$fid]); }
    exit;
}

// ── 清除「資料轉入時誤設」的外包發單日（僅系統管理員）──────────────────────
// 背景：ERP 舊資料轉入時，有些製程被自動填了根本不該存在的 outsource_date
//      （例：B-1140922003 的包裝關被寫成 2024-12-27，比這張 BOM 本身還早半年），
//       畫面上就會一直被算成「已過 N 日未回」，也會干擾「篩選發單未回」。
// 規則（使用者指定）：**已經有品管檢驗紀錄或回廠紀錄的製程一律不可清除發包日**，
//       因為那代表這一關真的出去加工過，日期只是寫錯也必須由 QC 那條線去更正。
// 只清 outsource_date 一欄，不動 processing_state / 廠商 / QC 任何欄位——要整關退回
// 待發包請用既有的「取消移轉」(cancel_transfer)，兩者刻意分開，不互相取代。
// check_only=1：只回報現況不寫入（配合 ai-rules/08 第六節「點開即刷新」，
//       避免拿畫面上可能已經過期的快取去判斷能不能清）。
else if (isset($_POST['action']) && $_POST['action'] === 'clear_outsource_date') {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    include_once '../../src/common/role_features_helper.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    if (!isset($_SESSION['id'])) { echo json_encode(['success'=>false,'message'=>'未登入，請重新整理頁面後再試。']); exit; }
    $_cod_uid = (int)$_SESSION['id'];
    // 前端只是把按鈕藏起來，這裡才是真正的守門（鐵律8）；判定與頁面開頭同一套 RBAC。
    if (!oready_resolve_is_admin($db, $_cod_uid, $_SERVER['PHP_SELF'])) {
        echo json_encode(['success'=>false,'message'=>'只有系統管理員可以清除發包日']); exit;
    }
    session_write_close();
    $_cod_fid   = trim($_POST['bom_ing_fid'] ?? '');
    $_cod_check = !empty($_POST['check_only']);
    if ($_cod_fid === '' || !ctype_digit($_cod_fid)) { echo json_encode(['success'=>false,'message'=>'缺少或不正確的 bom_ing_fid']); exit; }
    try {
        $_cod_st = $db->prepare("SELECT bi.bom_ing_fid, bi.bom, bi.bom_sn, bi.process_no, bi.batch_label,
                                        bi.processing_state, bi.maker_id, bi.qc_completed, bi.QC_check,
                                        DATE_FORMAT(bi.outsource_date, '%Y/%m/%d') AS od,
                                        DATE_FORMAT(bi.return_date,    '%Y/%m/%d') AS rd,
                                        DATE_FORMAT(bi.QC_check_date,  '%Y/%m/%d') AS qcd,
                                        pn.ProcessName
                                 FROM bom_ing bi
                                 LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
                                 WHERE bi.bom_ing_fid = ?");
        $_cod_st->execute([$_cod_fid]);
        $_cod_r = $_cod_st->fetch(PDO::FETCH_ASSOC);
        if (!$_cod_r) { echo json_encode(['success'=>false,'message'=>'找不到對應製程記錄 (fid='.$_cod_fid.')']); exit; }

        $_cod_info = [
            'fid'              => $_cod_r['bom_ing_fid'],
            'bom'              => $_cod_r['bom'],
            'bom_sn'           => $_cod_r['bom_sn'],
            'process_no'       => $_cod_r['process_no'],
            'ProcessName'      => $_cod_r['ProcessName'] ?? '',
            'batch_label'      => $_cod_r['batch_label'],
            'processing_state' => $_cod_r['processing_state'],
            'maker_id'         => $_cod_r['maker_id'],
            'outsource_date'   => $_cod_r['od'],
            'return_date'      => $_cod_r['rd'],
            'QC_check_date'    => $_cod_r['qcd'],
        ];

        // ── 「已有品管檢驗紀錄或回廠紀錄」的完整判定 ──
        //    bom_ing 自己的欄位 + 四張 QC 子表都要查，只看 bom_ing 會漏掉「線上檢驗單已開但
        //    還沒回寫 QC_check」這種情況。
        $_cod_block = [];
        if (!empty($_cod_r['rd'])) $_cod_block[] = '已有回廠紀錄（回廠日 ' . $_cod_r['rd'] . '）';
        if (!empty($_cod_r['QC_check']) || !empty($_cod_r['qcd']) || (int)$_cod_r['qc_completed'] === 1) {
            $_cod_block[] = '已有品管檢驗紀錄' . (!empty($_cod_r['qcd']) ? '（檢驗日 ' . $_cod_r['qcd'] . '）' : '');
        }
        $_cod_tabs = [
            'qc_check'              => ['bom_ing_fid_ref', 'QC 報工紀錄'],
            'qc_check_form'         => ['bom_ing_fid',     '線上檢驗單'],
            'qc_packing_inspection' => ['bom_ing_fid',     '包裝檢驗紀錄'],
            'qc_incoming_batch'     => ['bom_ing_fid',     '回廠進貨批次'],
        ];
        foreach ($_cod_tabs as $_cod_t => $_cod_c) {
            try {
                $_cod_q = $db->prepare("SELECT COUNT(*) FROM `{$_cod_t}` WHERE `{$_cod_c[0]}` = ?");
                $_cod_q->execute([$_cod_fid]);
                $_cod_n = (int)$_cod_q->fetchColumn();
                if ($_cod_n > 0) $_cod_block[] = $_cod_c[1] . ' ' . $_cod_n . ' 筆';
            } catch (PDOException $_cod_te) { /* 該表不存在時略過，不影響主判定 */ }
        }

        if (empty($_cod_r['od'])) {
            echo json_encode(['success'=>false,'no_action'=>true,'info'=>$_cod_info,
                              'message'=>'這一關目前沒有發包日，無須清除。']);
            exit;
        }
        if (!empty($_cod_block)) {
            echo json_encode(['success'=>false,'blocked'=>true,'blockers'=>$_cod_block,'info'=>$_cod_info,
                              'message'=>'這一關已經有品管檢驗紀錄或回廠紀錄，不可清除發包日。']);
            exit;
        }
        if ($_cod_check) {
            echo json_encode(['success'=>true,'check_only'=>true,'can_clear'=>true,'info'=>$_cod_info]);
            exit;
        }

        $db->beginTransaction();
        $_cod_up = $db->prepare("UPDATE bom_ing SET outsource_date = NULL, Modified_At = NOW(), Modified_By = :u
                                 WHERE bom_ing_fid = :f AND outsource_date IS NOT NULL");
        $_cod_up->execute([':u' => $_cod_uid, ':f' => $_cod_fid]);
        $_cod_rows = $_cod_up->rowCount();
        if ($_cod_rows < 1) {
            $db->rollBack();
            echo json_encode(['success'=>false,'no_action'=>true,'info'=>$_cod_info,
                              'message'=>'這一關的發包日剛剛已被其他人清除，請重新整理後再確認。']);
            exit;
        }
        $_cod_note = '清除誤設發包日 ' . $_cod_r['od']
                   . '（SN ' . $_cod_r['bom_sn'] . ' ' . $_cod_r['process_no'] . ' ' . ($_cod_r['ProcessName'] ?? '') . '）';
        $db->prepare("INSERT INTO bom_ing_event (bom_ing_fid, event_type, event_note, Created_By) VALUES (?,?,?,?)")
           ->execute([$_cod_fid, 'clear_outsource_date', mb_substr($_cod_note, 0, 200), $_cod_uid]);
        try {
            $db->prepare("INSERT INTO bom_operation_log (bom, bom_ing_fid, operation_type, operator_id, details_json) VALUES (?,?,?,?,?)")
               ->execute([$_cod_r['bom'], $_cod_fid, 'clear_outsource_date', $_cod_uid,
                          json_encode(['cleared_outsource_date'=>$_cod_r['od']] + $_cod_info, JSON_UNESCAPED_UNICODE)]);
        } catch (PDOException $_cod_le) { error_log('bom_operation_log insert error: ' . $_cod_le->getMessage()); }
        $db->commit();

        $_cod_info['outsource_date'] = null;
        echo json_encode(['success'=>true,'info'=>$_cod_info,'cleared_date'=>$_cod_r['od'],
                          'message'=>'已清除發包日 ' . $_cod_r['od']]);
    } catch (PDOException $e) {
        if ($db->inTransaction()) $db->rollBack();
        echo json_encode(['success'=>false,'message'=>$e->getMessage(),'fid'=>$_cod_fid]);
    }
    exit;
}

// ── 標記跳過（僅限N狀態，尚未發包的製程；例如趕件改製程/漏送，確定本站不加工）────
else if (isset($_POST['action']) && $_POST['action'] === 'mark_skip') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $fid = trim($_POST['bom_ing_fid'] ?? '');
    $reason = trim($_POST['reason'] ?? '');
    $uid = $_SESSION['id'] ?? 'system';
    if (empty($fid)) { echo json_encode(['success'=>false,'message'=>'缺少fid']); exit; }
    if ($reason === '') { echo json_encode(['success'=>false,'message'=>'請填寫跳過原因']); exit; }
    try {
        $chk = $db->prepare("SELECT bom_ing_fid, processing_state FROM bom_ing WHERE bom_ing_fid = ?");
        $chk->execute([$fid]);
        $row = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$row) { echo json_encode(['success'=>false,'message'=>'找不到對應製程記錄 (fid='.$fid.')']); exit; }
        if ($row['processing_state'] !== 'N') {
            echo json_encode(['success'=>false,'message'=>'只有尚未發包(N)的製程可以標記跳過，目前狀態為 '.$row['processing_state']]);
            exit;
        }
        $db->beginTransaction();
        $stmt = $db->prepare("UPDATE bom_ing SET processing_state='skip', Modified_At=NOW(), Modified_By=:u WHERE bom_ing_fid=:f");
        $stmt->execute([':u'=>$uid, ':f'=>$fid]);
        $db->prepare("INSERT INTO bom_ing_event (bom_ing_fid, event_type, event_note, Created_By) VALUES (?,?,?,?)")
            ->execute([$fid, 'skip', $reason, $uid]);
        $db->commit();
        echo json_encode(['success'=>true,'message'=>'已標記跳過','fid'=>$fid,'new_state'=>'skip']);
    } catch(PDOException $e){
        if ($db->inTransaction()) $db->rollBack();
        echo json_encode(['success'=>false,'message'=>$e->getMessage(),'fid'=>$fid]);
    }
    exit;
}

// ── 本關已移轉：直接把該關(bom_ing_fid 所屬的 bom_sn)設為 E(生管已移轉) ──────
// 由「快速移轉」跳窗內的「本關已移轉」按鈕呼叫，前端需先做輸入大寫 OK 的二次確認，
// 後端同樣要求 confirm=OK 才執行，避免誤觸或被其他程式誤呼叫。
else if (isset($_POST['action']) && $_POST['action'] === 'mark_process_transferred') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $fid     = trim($_POST['bom_ing_fid'] ?? '');
    $confirm = (string)($_POST['confirm'] ?? '');
    $uid     = $_SESSION['id'] ?? 'system';
    if ($confirm !== 'OK') { echo json_encode(['success'=>false,'message'=>'二次確認碼不正確（需輸入大寫 OK）']); exit; }
    if ($fid === '')       { echo json_encode(['success'=>false,'message'=>'缺少fid']); exit; }
    try {
        $chk = $db->prepare("SELECT bom_ing_fid, bom, bom_sn, process_no, batch_label, processing_state FROM bom_ing WHERE bom_ing_fid = ?");
        $chk->execute([$fid]);
        $row = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$row) { echo json_encode(['success'=>false,'message'=>'找不到對應製程記錄 (fid='.$fid.')']); exit; }
        $cur = (string)$row['processing_state'];
        if ($cur === 'E') {
            echo json_encode(['success'=>false,'no_action'=>true,'message'=>'本關已經是「生管已移轉(E)」，無須重複設定。','fid'=>$fid,'current_state'=>$cur]);
            exit;
        }
        $db->beginTransaction();
        $stmt = $db->prepare("UPDATE bom_ing SET processing_state='E', Modified_At=NOW(), Modified_By=:u WHERE bom_ing_fid=:f");
        $stmt->execute([':u'=>$uid, ':f'=>$fid]);
        $db->prepare("INSERT INTO bom_ing_event (bom_ing_fid, event_type, event_note, Created_By) VALUES (?,?,?,?)")
            ->execute([$fid, 'mark_transferred', '跳窗「本關已移轉」：'.$cur.' → E（第'.$row['bom_sn'].'關'.($row['batch_label'] ? ' 批次'.$row['batch_label'] : '').'）', $uid]);
        $db->commit();
        echo json_encode([
            'success'       => true,
            'message'       => '本關已設為生管已移轉(E)。',
            'fid'           => $fid,
            'bom'           => $row['bom'],
            'bom_sn'        => $row['bom_sn'],
            'prev_state'    => $cur,
            'new_state'     => 'E',
            'rows_affected' => $stmt->rowCount()
        ]);
    } catch(PDOException $e){
        if ($db->inTransaction()) $db->rollBack();
        echo json_encode(['success'=>false,'message'=>$e->getMessage(),'fid'=>$fid]);
    }
    exit;
}

// ── 取消結案 ──────────────────────────────────────────────────────────────
else if (isset($_POST['action']) && $_POST['action'] === 'cancel_bom_close') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $bom         = strtoupper(trim($_POST['bom'] ?? ''));
    $uid         = $_SESSION['id'] ?? 'system';
    $operator_id = isset($_SESSION['id']) && is_numeric($_SESSION['id']) ? (int)$_SESSION['id'] : null;
    if (empty($bom)) { echo json_encode(['success'=>false,'message'=>'缺少BOM編號']); exit; }
    try {
        $chk = $db->prepare("SELECT bom, processing_state FROM bom WHERE bom = ?");
        $chk->execute([$bom]);
        $row = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$row) { echo json_encode(['success'=>false,'message'=>'找不到對應BOM記錄 (bom='.$bom.')']); exit; }
        $stmt = $db->prepare("UPDATE bom SET processing_state=NULL, bom_ing_id=NULL, closed_by=NULL, closed_at=NULL, Modified_By=?, Modified_At=NOW() WHERE bom=?");
        $stmt->execute([$uid, $bom]);
        // 流水帳
        try {
            $db->prepare("INSERT INTO bom_operation_log (bom, operation_type, operator_id, details_json) VALUES (?, 'cancel_close', ?, ?)")
               ->execute([$bom, $operator_id, json_encode(['操作'=>'取消結案'])]);
        } catch(PDOException $le){ error_log('bom_operation_log insert error: '.$le->getMessage()); }
        echo json_encode(['success'=>true,'message'=>'已取消結案，BOM已回到進行中狀態','rows_affected'=>$stmt->rowCount(),'bom'=>$bom]);
    } catch(PDOException $e){ echo json_encode(['success'=>false,'message'=>$e->getMessage(),'bom'=>$bom]); }
    exit;
}

// ── 操作流水帳查詢 ────────────────────────────────────────────────────────────
else if (isset($_POST['action']) && $_POST['action'] === 'fetch_bom_operation_log') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }

    $mode   = trim($_POST['mode']   ?? 'day');   // day | month
    $date   = trim($_POST['date']   ?? date('Y-m-d'));
    $month  = trim($_POST['month']  ?? date('Y-m'));
    $search = trim($_POST['search'] ?? '');

    // 驗證格式
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date))   $date  = date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}$/', $month))         $month = date('Y-m');

    try {
        $binds = [];
        if ($mode === 'day') {
            $dateCond = "DATE(bol.operated_at) = ?";
            $binds[] = $date;
        } else {
            $dateCond = "DATE_FORMAT(bol.operated_at,'%Y-%m') = ?";
            $binds[] = $month;
        }
        $searchCond = '';
        if ($search !== '') {
            $like = '%' . $search . '%';
            $searchCond = " AND (bol.bom LIKE ? OR b.d_id LIKE ? OR COALESCE(cl.customer, b.Client_Name) LIKE ?)";
            $binds = array_merge($binds, [$like, $like, $like]);
        }

        $sql = "SELECT bol.id, bol.bom, bol.bom_ing_fid, bol.operation_type,
                       bol.operator_id, u.user_cname AS operator_name,
                       DATE_FORMAT(bol.operated_at,'%Y-%m-%d %H:%i:%s') AS operated_at,
                       bol.details_json,
                       b.d_id, COALESCE(cl.customer, b.Client_Name) AS client_name
                FROM bom_operation_log bol
                LEFT JOIN bom b ON b.bom = bol.bom
                LEFT JOIN d_setting ds ON ds.d_id = b.d_setting_id
                LEFT JOIN customer_list cl ON cl.customer_id = ds.Customer_Id
                LEFT JOIN user u ON u.id = bol.operator_id
                WHERE $dateCond $searchCond
                ORDER BY bol.operated_at DESC
                LIMIT 300";
        $stmt = $db->prepare($sql);
        $stmt->execute($binds);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // 簡易統計（依操作類型）
        $opLabels = ['manual_close'=>'人工結案','cancel_close'=>'取消結案','transfer'=>'移轉','create_bom'=>'新增BOM','clear_outsource_date'=>'清除發包日'];
        $stats = [];
        foreach ($rows as $r) {
            $t = $r['operation_type'];
            $stats[$t] = ($stats[$t] ?? 0) + 1;
        }

        echo json_encode(['success'=>true,'data'=>$rows,'stats'=>$stats,'op_labels'=>$opLabels,'mode'=>$mode,'date'=>$date,'month'=>$month]);
    } catch(PDOException $e) {
        echo json_encode(['success'=>false,'message'=>$e->getMessage()]);
    }
    exit;
}

// ── 新增 BOM ───────────────────────────────────────────────────────────────
else if (isset($_POST['action']) && $_POST['action'] === 'create_bom') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $bom          = strtoupper(trim($_POST['bom'] ?? ''));
    $d_setting_id = trim($_POST['d_setting_id'] ?? ''); // d_setting.d_id 內部ID
    $d_id         = trim($_POST['d_id'] ?? '');         // d_setting.D_Setting_Id 顯示文字
    $cname        = trim($_POST['client_name'] ?? '');
    // 綁了料號主檔就**以主檔的客戶為準**，不採信前端送過來的名字（同一個料號文字常常
    // 掛在好幾家客戶底下，前端挑錯或事後改綁，這裡不擋就會把別家的客戶寫進製令）。
    // 主檔沒綁客戶時才沿用前端帶來的值。唯一實作 src/common/bom_client_lib.php。
    include_once '../../src/common/bom_client_lib.php';
    if ($d_setting_id !== '') {
        $cnameFromMaster = eg_bom_client_of_dsetting($db, $d_setting_id);
        if ($cnameFromMaster !== null) $cname = $cnameFromMaster;
    }
    $sqty   = intval($_POST['sqty'] ?? 0);
    $bom_ps = trim($_POST['bom_ps'] ?? '');
    $procs  = json_decode($_POST['processes'] ?? '[]', true) ?: [];
    $uid    = $_SESSION['id'] ?? 'system';
    // 訂單綁定清單 [{ order_id, pcs }]
    $orders_json = json_decode($_POST['order_pcs_json'] ?? '[]', true) ?: [];

    if (empty($bom)||empty($d_id)||$sqty<1) { echo json_encode(['success'=>false,'message'=>'必填欄位不足']); exit; }

    // 製程代號一定要是「主檔管理→製程」分頁裡有的（process_no 表）。
    // 前端已即時擋過一次，這裡是真正的守門（鐵律8）：沒有這道，直接打 API
    // 就能塞進主檔沒有的代號，之後 BOM 那一格只會印一個光禿禿的數字。
    $txt_pnos = [];   // 擋下來的（不是數字、或主檔查無）
    $num_set  = [];   // 待查的代號，以代號當 key 去重
    foreach ($procs as $p) {
        $raw = trim((string)($p['process_no'] ?? ''));
        if ($raw === '') continue;
        if (!preg_match('/^\d+$/', $raw)) { $txt_pnos[] = $raw; continue; }
        $num_set[(int)$raw] = (int)$raw;
    }
    $num_pnos = array_values($num_set);
    if (!empty($num_pnos)) {
        $ph_p = implode(',', array_fill(0, count($num_pnos), '?'));
        $sp = $db->prepare("SELECT ProcessNo FROM process_no WHERE ProcessNo IN ($ph_p)");
        $sp->execute($num_pnos);
        $found = array_map('intval', $sp->fetchAll(PDO::FETCH_COLUMN));
        foreach ($num_pnos as $n) { if (!in_array($n, $found, true)) $txt_pnos[] = (string)$n; }
    }
    if (!empty($txt_pnos)) {
        echo json_encode(['success'=>false,'message'=>'主檔查無製程代號：'.implode('、', $txt_pnos).'。請從清單選取，或先到「主檔管理→製程」建立該製程。']);
        exit;
    }

    $chk = $db->prepare("SELECT COUNT(*) FROM bom WHERE bom=?"); $chk->execute([$bom]);
    if ($chk->fetchColumn()>0) { echo json_encode(['success'=>false,'bom_exists'=>true,'message'=>'BOM號碼「'.$bom.'」已存在。']); exit; }

    // 找第一筆勾選訂單的 order_id 存入 o_order_id
    $first_order_id = null;
    if (!empty($orders_json) && isset($orders_json[0]['order_id'])) {
        $first_order_id = $orders_json[0]['order_id'];
    }

    try {
        $db->beginTransaction();
        // 1. 新增 bom 主檔
        $db->prepare("INSERT INTO bom (bom,d_id,d_setting_id,sqty,Client_Name,o_order_id,bom_ps,Created_By,Modified_By) VALUES (?,?,?,?,?,?,?,?,?)")
           ->execute([$bom, $d_id, ($d_setting_id ?: null), $sqty, $cname, $first_order_id, $bom_ps, $uid, $uid]);
        // 2. 新增 bom_ing（每個製程），含廠商、備註
        $si = $db->prepare("INSERT INTO bom_ing (bom_ing_id,bom,process_no,bom_sn,processing_sequence,sqty,processing_state,maker_id_no,maker_id,ps,Created_By,Modified_By) VALUES (?,?,?,?,?,?,'P',?,?,?,?,?)");
        foreach ($procs as $idx=>$p) {
            $pno       = intval($p['process_no']);
            $bsn       = ($idx+1)*10;
            $iid       = substr($bom,-9).'-'.$pno.'-'.$bsn.'-'.$sqty;
            $maker_no  = $p['maker_id_no'] ?? null;
            $maker_id  = $p['maker_id'] ?? null;
            $ps        = $p['ps'] ?? null;
            $si->execute([$iid,$bom,$pno,$bsn,$idx+1,$sqty,$maker_no,$maker_id,$ps,$uid,$uid]);
        }
        // 3. 新增 bom_order_process_map（每筆勾選訂單）
        if (!empty($orders_json)) {
            $sm = $db->prepare("INSERT IGNORE INTO bom_order_process_map (bom, order_id, allocated_qty) VALUES (?,?,?)");
            foreach ($orders_json as $oj) {
                $oid_m = $oj['order_id'] ?? null;
                $pcs_m = intval($oj['pcs'] ?? 0) ?: null;
                if ($oid_m) $sm->execute([$bom, $oid_m, $pcs_m]);
            }
        }
        $db->commit();
        // 專案管理（2-GM-02）：這張 BOM 若屬於某個專案的訂單，開立後立刻把製程帶進該專案並提示專案管理人。
        // 掛勾內部已包 try/catch，任何失敗都不會影響 BOM 開立本身（專案端另有手動「同步 BOM」鈕可補）。
        try {
            include_once __DIR__ . '/../../src/common/project_lib.php';
            prj_on_bom_created($db, $bom, (string)($uid ?? 'system'));
        } catch (Throwable $e) { /* 不影響 BOM 開立 */ }        echo json_encode(['success'=>true,'bom'=>$bom]);
    } catch(PDOException $e){ $db->rollBack(); echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ── 搜尋料號 ───────────────────────────────────────────────────────────────
else if (isset($_POST['action']) && $_POST['action'] === 'search_d_id_and_orders') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $term = trim($_POST['term'] ?? '');
    if (strlen($term)<1) { echo json_encode(['success'=>true,'d_ids'=>[]]); exit; }
    try {
        // 先嘗試 d_setting 表，若無資料則 fallback 到 order_track.d_id（舊版可用）
        $d_ids = [];
        $rows = [];
        try {
            // 搜尋 D_Setting_Id（顯示料號）和 Spec_No，回傳 d_id（內部ID）和 display_id（顯示文字）
            $s = $db->prepare("
                SELECT ds.d_id AS d_setting_id,
                       COALESCE(ds.D_Setting_Id, CAST(ds.d_id AS CHAR), '') AS display_id,
                       COALESCE(ds.Drawing_No,'') AS drawing_no,
                       COALESCE(ds.Spec_No,'') AS spec_no,
                       COALESCE(cl.customer_id,'') AS customer_id,
                       COALESCE(cl.customer,'') AS customer_name
                FROM d_setting ds
                LEFT JOIN customer_list cl ON cl.customer_id = ds.Customer_Id
                WHERE ds.D_Setting_Id LIKE ? OR ds.Drawing_No LIKE ? OR ds.Spec_No LIKE ?
                ORDER BY ds.D_Setting_Id ASC LIMIT 30
            ");
            $s->execute(['%'.$term.'%', '%'.$term.'%', '%'.$term.'%']);
            $rows = $s->fetchAll(PDO::FETCH_ASSOC);
        } catch(PDOException $e2) { $rows = []; }

        if (!empty($rows)) {
            foreach($rows as $r){
                $d_ids[]=[
                    'd_id'         => $r['d_setting_id'],   // 數字內部ID，傳後端查訂單
                    'display_id'   => $r['display_id'],     // 前端顯示料號文字
                    'spec_no'      => $r['spec_no'],
                    'customer_id'  => $r['customer_id'],
                    'customer_name'=> $r['customer_name'],
                    'client'       => $r['customer_name'],  // 相容舊欄位
                ];
            }
        } else {
            // Fallback：使用 order_track.d_id（前端顯示文字，直接搜尋）
            $s2 = $db->prepare("SELECT DISTINCT d_id, Client_name FROM order_track WHERE d_id LIKE ? ORDER BY d_id ASC LIMIT 30");
            $s2->execute(['%'.$term.'%']);
            $rows2 = $s2->fetchAll(PDO::FETCH_ASSOC);
            $seen = [];
            foreach($rows2 as $r){
                if(!isset($seen[$r['d_id']])){
                    $seen[$r['d_id']]=1;
                    $d_ids[]=['d_id'=>null,'display_id'=>$r['d_id'],'spec_no'=>'','customer_id'=>'','customer_name'=>$r['Client_name'],'client'=>$r['Client_name']];
                }
            }
        }
        echo json_encode(['success'=>true,'d_ids'=>$d_ids]);
    } catch(PDOException $e){ echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ── 取得料號訂單清單 ──────────────────────────────────────────────────────
else if (isset($_POST['action']) && $_POST['action'] === 'get_orders_for_d_id') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $d_id = trim($_POST['d_id'] ?? '');
    if (empty($d_id)) { echo json_encode(['success'=>true,'orders'=>[],'client'=>'']); exit; }
    try {
        // 先嘗試 d_id_ID 欄位（料號正式欄位），失敗則 fallback 到 d_id（暫存欄位）
        $orders = [];
        $strategy_used = '';
        $strategy_errors = [];
        // 策略A: order_track.d_id_ID + JOIN d_setting + allocated_qty
        $sql_A = "SELECT ot.Order_id, ot.Order_oo, ot.Client_name, ot.Qty, ot.Open_Qty,
                   CASE
                       WHEN ot.split_seq = 1 THEN
                           ot.Qty - COALESCE((
                               SELECT SUM(child.Qty)
                               FROM order_track child
                               WHERE child.parent_order_id = ot.Order_id AND child.split_seq > 1
                           ), 0)
                       ELSE ot.Qty END AS Qty, ot.Open_Qty, DATE_FORMAT(ot.Delivery_date,'%Y-%m-%d') AS Delivery_date,
                   COALESCE(ot.Specification,'') AS Specification,
                   COALESCE(ot.order_ps,'') AS order_ps,
                   COALESCE(SUM(bopm.allocated_qty),0) AS already_allocated,
                   (ot.Qty - COALESCE(SUM(bopm.allocated_qty),0)) AS available_qty
            FROM order_track ot
            INNER JOIN d_setting ds ON ds.d_id = ot.d_id_ID
            LEFT JOIN bom_order_process_map bopm ON bopm.order_id = ot.Order_id
            WHERE ot.d_id_ID = ?
              AND (ot.Order_status IS NULL OR ot.Order_status <> 9)
            GROUP BY ot.Order_id, ot.Order_oo, ot.Client_name, ot.Qty, ot.Open_Qty,
                     ot.Delivery_date, ot.Specification, ot.order_ps
            ORDER BY CAST(RIGHT(ot.Order_oo, 10) AS UNSIGNED) DESC, ot.Order_oo DESC LIMIT 50";
        $sql_A = "SELECT ot.Order_id, ot.Order_oo, ot.Client_name,
                   (CASE WHEN ot.split_seq = 1 THEN ot.Qty - COALESCE((SELECT SUM(child.Qty) FROM order_track child WHERE child.parent_order_id = ot.Order_id AND child.split_seq > 1), 0) ELSE ot.Qty END) AS Qty,
                   ot.Open_Qty, DATE_FORMAT(ot.Delivery_date,'%Y-%m-%d') AS Delivery_date,
                   COALESCE(ot.Specification,'') AS Specification, COALESCE(ot.order_ps,'') AS order_ps,
                   COALESCE(SUM(bopm.allocated_qty),0) AS already_allocated,
                   ((CASE WHEN ot.split_seq = 1 THEN ot.Qty - COALESCE((SELECT SUM(child.Qty) FROM order_track child WHERE child.parent_order_id = ot.Order_id AND child.split_seq > 1), 0) ELSE ot.Qty END) - COALESCE(SUM(bopm.allocated_qty),0)) AS available_qty
            FROM order_track ot INNER JOIN d_setting ds ON ds.d_id = ot.d_id_ID LEFT JOIN bom_order_process_map bopm ON bopm.order_id = ot.Order_id WHERE ot.d_id_ID = ? AND (ot.Order_status IS NULL OR ot.Order_status <> 9) GROUP BY ot.Order_id, ot.Order_oo, ot.Client_name, ot.split_seq, ot.Qty, ot.Open_Qty, ot.Delivery_date, ot.Specification, ot.order_ps ORDER BY CAST(RIGHT(ot.Order_oo, 10) AS UNSIGNED) DESC, ot.Order_oo DESC LIMIT 50
";
        try {
            $s = $db->prepare($sql_A);
            $s->execute([$d_id]);
            $orders = $s->fetchAll(PDO::FETCH_ASSOC);
            $strategy_used = 'A';
        } catch(PDOException $eA) { $strategy_errors[] = 'A:'.$eA->getMessage(); }

        // 策略B: order_track.d_id_ID (無JOIN)
        if (empty($orders)) {
            $sql_B = "SELECT ot.Order_id, ot.Order_oo, ot.Client_name, ot.Qty, ot.Open_Qty,
                   CASE
                       WHEN ot.split_seq = 1 THEN
                           ot.Qty - COALESCE((
                               SELECT SUM(child.Qty)
                               FROM order_track child
                               WHERE child.parent_order_id = ot.Order_id AND child.split_seq > 1
                           ), 0)
                       ELSE ot.Qty END AS Qty, ot.Open_Qty, DATE_FORMAT(ot.Delivery_date,'%Y-%m-%d') AS Delivery_date,
                   COALESCE(ot.Specification,'') AS Specification,
                   COALESCE(ot.order_ps,'') AS order_ps,
                   COALESCE(SUM(bopm.allocated_qty),0) AS already_allocated,
                   (ot.Qty - COALESCE(SUM(bopm.allocated_qty),0)) AS available_qty
            FROM order_track ot
            LEFT JOIN bom_order_process_map bopm ON bopm.order_id = ot.Order_id
            WHERE ot.d_id_ID = ?
              AND (ot.Order_status IS NULL OR ot.Order_status <> 9)
            GROUP BY ot.Order_id, ot.Order_oo, ot.Client_name, ot.Qty, ot.Open_Qty,
                     ot.Delivery_date, ot.Specification, ot.order_ps
            ORDER BY CAST(RIGHT(ot.Order_oo, 10) AS UNSIGNED) DESC, ot.Order_oo DESC LIMIT 50";
        $sql_B = "SELECT ot.Order_id, ot.Order_oo, ot.Client_name,
                   (CASE WHEN ot.split_seq = 1 THEN ot.Qty - COALESCE((SELECT SUM(child.Qty) FROM order_track child WHERE child.parent_order_id = ot.Order_id AND child.split_seq > 1), 0) ELSE ot.Qty END) AS Qty,
                   ot.Open_Qty, DATE_FORMAT(ot.Delivery_date,'%Y-%m-%d') AS Delivery_date,
                   COALESCE(ot.Specification,'') AS Specification, COALESCE(ot.order_ps,'') AS order_ps,
                   COALESCE(SUM(bopm.allocated_qty),0) AS already_allocated,
                   ((CASE WHEN ot.split_seq = 1 THEN ot.Qty - COALESCE((SELECT SUM(child.Qty) FROM order_track child WHERE child.parent_order_id = ot.Order_id AND child.split_seq > 1), 0) ELSE ot.Qty END) - COALESCE(SUM(bopm.allocated_qty),0)) AS available_qty
            FROM order_track ot LEFT JOIN bom_order_process_map bopm ON bopm.order_id = ot.Order_id WHERE ot.d_id_ID = ? AND (ot.Order_status IS NULL OR ot.Order_status <> 9) GROUP BY ot.Order_id, ot.Order_oo, ot.Client_name, ot.split_seq, ot.Qty, ot.Open_Qty, ot.Delivery_date, ot.Specification, ot.order_ps ORDER BY CAST(RIGHT(ot.Order_oo, 10) AS UNSIGNED) DESC, ot.Order_oo DESC LIMIT 50
";
            try {
                $s = $db->prepare($sql_B);
                $s->execute([$d_id]);
                $orders = $s->fetchAll(PDO::FETCH_ASSOC);
                $strategy_used = 'B';
            } catch(PDOException $eB) { $strategy_errors[] = 'B:'.$eB->getMessage(); }
        }

        // 策略C: order_track.d_id_ID (無allocated_qty)
        if (empty($orders)) {
            $sql_C = "SELECT ot.Order_id, ot.Order_oo, ot.Client_name, ot.Qty, ot.Open_Qty,
                   CASE
                       WHEN ot.split_seq = 1 THEN
                           ot.Qty - COALESCE((
                               SELECT SUM(child.Qty)
                               FROM order_track child
                               WHERE child.parent_order_id = ot.Order_id AND child.split_seq > 1
                           ), 0)
                       ELSE ot.Qty END AS Qty, ot.Open_Qty, DATE_FORMAT(ot.Delivery_date,'%Y-%m-%d') AS Delivery_date,
                   COALESCE(ot.Specification,'') AS Specification,
                   COALESCE(ot.order_ps,'') AS order_ps,
                   0 AS already_allocated, ot.Open_Qty AS available_qty
            FROM order_track ot
            WHERE ot.d_id_ID = ?
              AND (ot.Order_status IS NULL OR ot.Order_status <> 9)
            ORDER BY CAST(RIGHT(ot.Order_oo, 10) AS UNSIGNED) DESC, ot.Order_oo DESC LIMIT 50
";
            try {
                $s = $db->prepare($sql_C);
                $s->execute([$d_id]);
                $orders = $s->fetchAll(PDO::FETCH_ASSOC);
                $strategy_used = 'C';
            } catch(PDOException $eC) { $strategy_errors[] = 'C:'.$eC->getMessage(); }
        }

        // 策略D: fallback order_track.d_id (舊欄位)
        if (empty($orders)) {
            $sql_D = "SELECT ot.Order_id, ot.Order_oo, ot.Client_name, ot.Qty, ot.Open_Qty,
                   CASE
                       WHEN ot.split_seq = 1 THEN
                           ot.Qty - COALESCE((
                               SELECT SUM(child.Qty)
                               FROM order_track child
                               WHERE child.parent_order_id = ot.Order_id AND child.split_seq > 1
                           ), 0)
                       ELSE ot.Qty END AS Qty, ot.Open_Qty, DATE_FORMAT(ot.Delivery_date,'%Y-%m-%d') AS Delivery_date,
                   COALESCE(ot.Specification,'') AS Specification,
                   COALESCE(ot.order_ps,'') AS order_ps,
                   0 AS already_allocated, ot.Open_Qty AS available_qty
            FROM order_track ot
            WHERE ot.d_id = ?
              AND (ot.Order_status IS NULL OR ot.Order_status <> 9)
            ORDER BY CAST(RIGHT(ot.Order_oo, 10) AS UNSIGNED) DESC, ot.Order_oo DESC LIMIT 50
";
            try {
                $s = $db->prepare($sql_D);
                $s->execute([$d_id]);
                $orders = $s->fetchAll(PDO::FETCH_ASSOC);
                $strategy_used = 'D';
            } catch(PDOException $eD) { $strategy_errors[] = 'D:'.$eD->getMessage(); }
        }

        require_once __DIR__ . '/../../src/common/qab_remake_track_lib.php';
        $orders = qrt_adjust_order_candidates($db, $orders);   // 異常報廢重補：加上重補數量並可綁定
        $client = !empty($orders) ? $orders[0]['Client_name'] : '';
        echo json_encode([
            'success'        => true,
            'orders'         => $orders,
            'client'         => $client,
            'strategy_used'  => $strategy_used,
            'queried_value'  => $d_id,
            'strategy_errors'=> $strategy_errors
        ]);
    } catch(PDOException $e){ echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ── 取得製程加工單價（bom_ing_transfer_log）────────────────────────────────
else if (isset($_POST['action']) && $_POST['action'] === 'get_process_price') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $bom = trim($_POST['bom'] ?? '');
    if (empty($bom)) { echo json_encode(['success'=>true,'prices'=>[]]); exit; }
    try {
        // 取每個 bom_sn 最新一筆的單價（price 或 modified_unit_price）
        $s = $db->prepare("
            SELECT t1.bom_sn,
                   t1.maker_from,
                   t1.price,
                   t1.modified_unit_price,
                   t1.transfer_date,
                   t1.transfer_no,
                   t1.note
            FROM bom_ing_transfer_log t1
            INNER JOIN (
                SELECT bom_sn, MAX(transfer_id) AS max_id
                FROM bom_ing_transfer_log
                WHERE (price > 0 OR modified_unit_price > 0) AND bom = ?
                GROUP BY bom_sn
            ) t2 ON t1.bom_sn = t2.bom_sn AND t1.transfer_id = t2.max_id
            WHERE t1.bom = ?
            ORDER BY t1.bom_sn ASC
        ");
        $s->execute([$bom, $bom]);
        $rows = $s->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success'=>true,'prices'=>$rows]);
    } catch(PDOException $e){ echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ── 搜尋客戶（用於新增料號視窗）────────────────────────────────────────────
else if (isset($_POST['action']) && $_POST['action'] === 'search_customer_for_part') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $term = trim($_POST['term'] ?? '');
    if (empty($term)) { echo json_encode(['success'=>true,'customers'=>[]]); exit; }
    try {
        $s = $db->prepare("SELECT customer_id, customer FROM customer_list WHERE (status IS NULL OR status <> 'X') AND (customer_id LIKE ? OR customer LIKE ?) ORDER BY customer ASC LIMIT 20");
        $s->execute(['%'.$term.'%', '%'.$term.'%']);
        echo json_encode(['success'=>true,'customers'=>$s->fetchAll(PDO::FETCH_ASSOC)]);
    } catch(PDOException $e){ echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ── 搜尋廠商（新增BOM用）───────────────────────────────────────────────────
else if (isset($_POST['action']) && $_POST['action'] === 'search_maker_for_bom') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $term = trim($_POST['term'] ?? '');
    if (empty($term)) { echo json_encode(['success'=>true,'makers'=>[]]); exit; }
    try {
        $s = $db->prepare("
            SELECT maker_id_no, maker_id, factory_address, m_category, m_process_items
            FROM maker_list
            WHERE (status IS NULL OR status <> 'X')
              AND (maker_id_no LIKE ? OR maker_id LIKE ?)
            ORDER BY maker_id_no ASC LIMIT 30
        ");
        $s->execute(['%'.$term.'%', '%'.$term.'%']);
        echo json_encode(['success'=>true,'makers'=>$s->fetchAll(PDO::FETCH_ASSOC)]);
    } catch(PDOException $e){ echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ── 複製BOM製程（新增BOM用）────────────────────────────────────────────────
else if (isset($_POST['action']) && $_POST['action'] === 'copy_bom_processes') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $term = trim($_POST['term'] ?? '');
    if (empty($term)) { echo json_encode(['success'=>true,'results'=>[]]); exit; }
    try {
        // 搜尋 bom 號碼、料號（bom.d_id）、或客戶名稱
        $s = $db->prepare("SELECT DISTINCT b.bom, b.d_id, b.Client_Name FROM bom b WHERE b.bom LIKE ? OR b.d_id LIKE ? OR b.Client_Name LIKE ? ORDER BY b.bom ASC LIMIT 20");
        $s->execute(['%'.$term.'%', '%'.$term.'%', '%'.$term.'%']);
        $boms = $s->fetchAll(PDO::FETCH_ASSOC);
        $results = [];
        foreach ($boms as $b) {
            $sp = $db->prepare("
                SELECT bi.bom_sn, bi.process_no, pn.ProcessName,
                       bi.maker_id_no, bi.maker_id, bi.ps
                FROM bom_ing bi
                LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
                WHERE bi.bom = ?
                GROUP BY bi.bom_sn
                ORDER BY CAST(bi.bom_sn AS UNSIGNED) ASC
            ");
            $sp->execute([$b['bom']]);
            $results[] = ['bom'=>$b['bom'],'d_id'=>$b['d_id'],'client'=>$b['Client_Name'],'processes'=>$sp->fetchAll(PDO::FETCH_ASSOC)];
        }
        echo json_encode(['success'=>true,'results'=>$results,'debug_count'=>count($boms),'debug_term'=>$term]);
    } catch(PDOException $e){ echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ── 搜尋製程 ───────────────────────────────────────────────────────────────
// ── 批次檢視「公司預設」（none/lane/flow/both）：只有系統管理員可以改 ─────────
else if (isset($_POST['action']) && $_POST['action'] === 'bv_save_default') {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    include_once '../../src/common/role_features_helper.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    // 前端只是把選項藏起來，這裡才是真正的守門（鐵律8）；
    // 判定與頁面開頭同一套 RBAC（page scope → group scope，權限字元含 'A'）。
    if (!isset($_SESSION['id'])) { echo json_encode(['success'=>false,'message'=>'未登入']); exit; }
    if (!oready_resolve_is_admin($db, (int)$_SESSION['id'], $_SERVER['PHP_SELF'])) {
        echo json_encode(['success'=>false,'message'=>'只有系統管理員可以變更公司預設']); exit;
    }
    $bv_val = trim($_POST['value'] ?? '');
    if (!in_array($bv_val, ['none','lane','flow','both'], true)) { echo json_encode(['success'=>false,'message'=>'設定值不正確']); exit; }
    try {
        // ⚠ system_parameters.param_value 是 JSON 欄位，直接塞 'both' 會回 3140 Invalid JSON。
        //   比照同群組既有的寫法（{"day":"3"}、{"show":true}）存成物件。
        $bv_json = json_encode(['mode' => $bv_val], JSON_UNESCAPED_UNICODE);
        $bvs = $db->prepare("INSERT INTO system_parameters (param_group, param_key, param_value, description)
                             VALUES ('BOM_SETTING', 'batch_view_default', :val, '批次檢視公司預設(none/lane/flow/both)')
                             ON DUPLICATE KEY UPDATE param_value = :val2");
        $bvs->execute([':val'=>$bv_json, ':val2'=>$bv_json]);
        echo json_encode(['success'=>true,'value'=>$bv_val]);
    } catch (PDOException $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ── 加工單流水帳：查詢目前這筆製程的送出/回廠/報廢累積數量（回廠按鈕開窗用）＋智慧預設值 ──────
// 2026-10-07 port 自 OreadyReply_ForPm_BaseOfTime2.php 並加強：多回傳 prev_qty/prev_label，
// 讓前端「本次回廠數量」自動帶入上一關依報工/QC檢驗結果算出的良品數（唯一實作
// eg_bom_outsource_prev_station_qty()，不在這裡另算一次）。
else if (isset($_POST['action']) && $_POST['action'] === 'get_outsource_batch') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    require_once '../../src/common/bom_outsource_lib.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    if (!isset($_SESSION['id'])) { echo json_encode(['success'=>false,'message'=>'未登入']); exit; }
    $fid = (int)($_POST['bom_ing_fid'] ?? 0);
    if (!$fid) { echo json_encode(['success'=>false,'message'=>'缺少fid']); exit; }
    try {
        $open = eg_bom_outsource_latest_open_batch($db, $fid);
        $biSt = $db->prepare("SELECT bom, bom_sn FROM bom_ing WHERE bom_ing_fid=?");
        $biSt->execute([$fid]);
        $biRow = $biSt->fetch(PDO::FETCH_ASSOC);
        $prev = ['qty' => 0, 'source' => 'fallback', 'label' => ''];
        if ($biRow) {
            $prev = eg_bom_outsource_prev_station_qty($db, (string)$biRow['bom'], (int)$biRow['bom_sn']);
        }
        $openList = [];
        foreach (eg_bom_outsource_open_batches($db, $fid) as $b) {
            $b['outside'] = max(0, (float)$b['send_qty'] - (float)$b['return_qty'] - (float)$b['scrap_qty'] - (float)($b['withdrawn_qty'] ?? 0));
            $openList[] = $b;
        }
        $sentTot = $db->prepare("SELECT COALESCE(SUM(send_qty),0) FROM bom_ing_outsource_batch WHERE bom_ing_fid=? AND rework_order_id IS NULL");
        $sentTot->execute([$fid]);
        $stQty = $db->prepare("SELECT sqty FROM bom_ing WHERE bom_ing_fid=?");
        $stQty->execute([$fid]);
        $stSt = $db->prepare("SELECT processing_state, DATE_FORMAT(return_date,'%Y/%m/%d') rd FROM bom_ing WHERE bom_ing_fid=?");
        $stSt->execute([$fid]);
        $stRow = $stSt->fetch(PDO::FETCH_ASSOC) ?: [];
        $isum = $db->prepare("SELECT COALESCE(SUM(short_qty),0) sh, COALESCE(SUM(badmat_qty),0) bm FROM bom_ing_outsource_batch WHERE bom_ing_fid=?");
        $isum->execute([$fid]);
        $isumRow = $isum->fetch(PDO::FETCH_ASSOC) ?: ['sh'=>0,'bm'=>0];
        echo json_encode(['success'=>true, 'short_total'=>(float)$isumRow['sh'], 'badmat_total'=>(float)$isumRow['bm'], 'proc_state'=>(string)($stRow['processing_state'] ?? ''), 'proc_return_date'=>(string)($stRow['rd'] ?? ''), 'open_batch'=>$open, 'open_batches'=>$openList,
                          'sent_total'=>(float)$sentTot->fetchColumn(), 'stage_qty'=>(float)$stQty->fetchColumn(),
                          'remaining_good_qty'=>eg_bom_outsource_remaining_good_qty($db, $fid),
                          'prev_qty'=>$prev['qty'], 'prev_source'=>$prev['source'], 'prev_label'=>$prev['label']]);
    } catch (Exception $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ── 加工單流水帳：回廠按鈕──記錄本次回廠數量／報廢數量（累加），或直接修正報廢總數 ────
// 2026-10-07 port 自 OreadyReply_ForPm_BaseOfTime2.php 並加強：①補上權限檢查（原版完全沒有，
// 鐵律8缺口）②兩個管理員開關（settable/adjustable，只套用在這支，見主頁面讀取處）③報廢數量
// >0 時自動呼叫 qab_auto_open_from_outsource_return() 開立品質異常單提醒品管，回傳 abnormal_order
// 供前端顯示連結——這個自動開單**刻意不套用到 OreadyReply_ForPm_BaseOfTime2.php**（那頁仍呼叫
// 它自己原本的 record_outsource_return，2026-10-07 使用者拍板不動那頁既有流程）。
else if (isset($_POST['action']) && $_POST['action'] === 'scrap_downstream_preview') {
    // 預覽：若這批報廢 N 件，此後哪些關卡的數量會被修正（只讀）
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    require_once '../../src/common/bom_outsource_lib.php';
    require_once '../../src/common/bom_scrap_downstream_lib.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    if (!(int)($_SESSION['id'] ?? 0)) { echo json_encode(['success'=>false,'message'=>'未登入']); exit; }
    try {
        $fid = (int)($_POST['bom_ing_fid'] ?? 0); $bid = (int)($_POST['batch_id'] ?? 0);
        if ($bid <= 0) { $lb = eg_bom_outsource_latest_open_batch($db, $fid); $bid = $lb ? (int)$lb['batch_id'] : 0; }
        if (!$fid || !$bid) { echo json_encode(['success'=>true,'show'=>false]); exit; }
        $pl = eg_scrap_ds_plan($db, $fid, $bid, max(0.0, (float)($_POST['scrap_qty'] ?? 0)));
        echo json_encode(['success'=>true] + $pl);
    } catch (Throwable $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

else if (isset($_POST['action']) && $_POST['action'] === 'record_outsource_return') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    include_once '../../src/common/role_features_helper.php';
    require_once '../../src/common/bom_outsource_lib.php';
    require_once '../../src/common/qa_abnormal_lib.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $uid = (int)($_SESSION['id'] ?? 0);
    if (!$uid) { echo json_encode(['success'=>false,'message'=>'未登入']); exit; }
    // 權限：與頁面上「移轉」按鈕同一組功能碼（回廠本來就是移轉製程後續的動作），
    // 不另外新增角色——沒有這兩個功能碼的人在畫面上本來就看不到回廠按鈕，這裡是後端再擋一次。
    try {
        $feats = rf_load_user_features($db, $uid);
        if (!rf_has_feature($feats, 'oready_mark_returned') && !rf_has_feature($feats, 'oready_transfer')) {
            echo json_encode(['success'=>false,'message'=>'沒有回廠／移轉的操作權限']); exit;
        }
    } catch (Exception $e) { echo json_encode(['success'=>false,'message'=>'權限檢查失敗']); exit; }

    $fid = (int)($_POST['bom_ing_fid'] ?? 0);
    if (!$fid) { echo json_encode(['success'=>false,'message'=>'缺少fid']); exit; }
    try {
        $mode = ($_POST['mode'] ?? 'add') === 'fix' ? 'fix' : 'add';
        if ($mode === 'fix') {
            // 管理員開關：是否開放「直接修正報廢總數」這個覆蓋式訂正功能
            if (!eg_oready_or_toggle($db, 'oready_return_qty_adjustable')) {
                echo json_encode(['success'=>false,'message'=>'管理員尚未開放「直接修正報廢總數」功能']); exit;
            }
            $scrapAbs = (float)($_POST['scrap_qty_abs'] ?? -1);
            if ($scrapAbs < 0) { echo json_encode(['success'=>false,'message'=>'請輸入報廢總數']); exit; }
            $r = eg_bom_outsource_set_scrap($db, $fid, $scrapAbs, $uid);
            if (!$r) { echo json_encode(['success'=>false,'message'=>'找不到這筆製程的加工單流水帳，無法修正']); exit; }
            $resp = ['success'=>true, 'message'=>'報廢總數已修正為 '.$scrapAbs, 'result'=>$r];
        } else {
            $returnQty = (float)($_POST['return_qty'] ?? 0);
            $scrapQty  = (float)($_POST['scrap_qty'] ?? 0);
            $withdrawQty = (float)($_POST['withdraw_qty'] ?? 0);   // 取回不加工
            $shortQty  = (float)($_POST['short_qty'] ?? 0);    // 發單短少（不開異常單，只記進異常統計）
            $badmatQty = (float)($_POST['badmat_qty'] ?? 0);   // 發料不良（與報廢一樣自動開異常單）
            if ($returnQty < 0 || $scrapQty < 0 || $withdrawQty < 0 || $shortQty < 0 || $badmatQty < 0) { echo json_encode(['success'=>false,'message'=>'數量不可為負數']); exit; }
            if ($returnQty <= 0 && $scrapQty <= 0 && $withdrawQty <= 0 && $shortQty <= 0 && $badmatQty <= 0) { echo json_encode(['success'=>false,'message'=>'回廠、報廢、取回不加工、發單短少、發料不良數量至少要填一個']); exit; }
            $retDate = trim((string)($_POST['return_date'] ?? ''));
            if ($retDate !== '') {
                $dt = DateTime::createFromFormat('Y-m-d', $retDate);
                if (!$dt || $dt->format('Y-m-d') !== $retDate) { echo json_encode(['success'=>false,'message'=>'回廠日格式不正確']); exit; }
                if ($retDate > date('Y-m-d')) { echo json_encode(['success'=>false,'message'=>'回廠日不可晚於今天']); exit; }
            } else { $retDate = null; }
            // 後端同規則再擋：本次回廠＋報廢不可超過這批尚未回廠的數量
            $batchIdIn = (int)($_POST['batch_id'] ?? 0);
            if ($batchIdIn > 0) {
                $stCb = $db->prepare("SELECT * FROM bom_ing_outsource_batch WHERE batch_id=? AND bom_ing_fid=? AND status='open'");
                $stCb->execute([$batchIdIn, $fid]);
                $chkB = $stCb->fetch(PDO::FETCH_ASSOC) ?: null;
                if (!$chkB) { echo json_encode(['success'=>false,'message'=>'找不到指定的未結清批次（可能已被他人結清，請重新整理）']); exit; }
            } else {
                $chkB = eg_bom_outsource_latest_open_batch($db, $fid);
            }
            if ($chkB) {
                $leftQ = (float)$chkB['send_qty'] - (float)$chkB['return_qty'] - (float)$chkB['scrap_qty'] - (float)($chkB['withdrawn_qty'] ?? 0);
                if ($returnQty + $scrapQty + $withdrawQty + $shortQty + $badmatQty > $leftQ + 1e-9) {
                    echo json_encode(['success'=>false,'message'=>'本次回廠＋報廢＋取回＋短少＋發料不良 '.($returnQty+$scrapQty+$withdrawQty+$shortQty+$badmatQty).' 超過這批尚未回廠的數量 '.$leftQ.'（送出 '.$chkB['send_qty'].'，已回廠 '.$chkB['return_qty'].'，已報廢 '.$chkB['scrap_qty'].'，已取回 '.($chkB['withdrawn_qty'] ?? 0).'）']); exit;
                }
            }
            if (!$chkB) {
                $nB = $db->prepare("SELECT COUNT(*) FROM bom_ing_outsource_batch WHERE bom_ing_fid=?");
                $nB->execute([$fid]);
                if ((int)$nB->fetchColumn() > 0 && !eg_bom_outsource_fully_sent($db, $fid)) {
                    echo json_encode(['success'=>false,'message'=>'這一站已發出的批次都已回廠結清，但還有量未發單：請先到下一次「移轉」追加批次，或按「發單完成（其餘不再發）」']); exit;
                }
            }
            $r = eg_bom_outsource_record_return($db, $fid, $returnQty, $scrapQty, $uid, $retDate, $batchIdIn > 0 ? $batchIdIn : null, $withdrawQty, (string)($_POST['note'] ?? ''), $shortQty, $badmatQty);
            $msg = '已記錄回廠 '.$returnQty.'、報廢 '.$scrapQty.($withdrawQty > 0 ? '、取回不加工 '.$withdrawQty : '').($shortQty > 0 ? '、發單短少 '.$shortQty : '').($badmatQty > 0 ? '、發料不良 '.$badmatQty : '').'（累積回廠 '.$r['return_qty'].'、累積報廢 '.$r['scrap_qty'].' / 送出 '.$r['send_qty'].'）';
            if ($r['closed']) $msg .= !empty($r['all_closed']) ? '，此批已結清。' : '，此批已結清（這一站還有其他批次在外）。';
            $resp = ['success'=>true, 'message'=>$msg, 'result'=>$r];
            // ── 取回不加工的狀態處理（使用者定案 2026-10-30）：取回的貨回到上一關「待移轉」；
            //    這一站如果已經沒有任何貨在外面、也沒有回廠量，退回「待發單(N)」，原發包日期保留（歷史在批次與逐次紀錄裡）。
            if ($withdrawQty > 0) {
                try {
                    $db->beginTransaction();
                    $cs = $db->prepare("SELECT bom, bom_sn, processing_state FROM bom_ing WHERE bom_ing_fid = ? FOR UPDATE");
                    $cs->execute([$fid]);
                    $cur = $cs->fetch(PDO::FETCH_ASSOC);
                    $agg = $db->prepare("SELECT COALESCE(SUM(send_qty - return_qty - scrap_qty - withdrawn_qty),0) o, COALESCE(SUM(return_qty),0) r FROM bom_ing_outsource_batch WHERE bom_ing_fid = ?");
                    $agg->execute([$fid]);
                    $ag = $agg->fetch(PDO::FETCH_ASSOC);
                    if ($cur && $cur['processing_state'] === 'ing' && (float)$ag['o'] <= 1e-9 && (float)$ag['r'] <= 1e-9) {
                        $db->prepare("UPDATE bom_ing SET processing_state='N', Modified_At=NOW(), Modified_By=? WHERE bom_ing_fid=? AND processing_state='ing'")->execute([$uid, $fid]);
                        $db->prepare("INSERT INTO bom_ing_event (bom_ing_fid, event_type, event_note, Created_By) VALUES (?,?,?,?)")->execute([$fid, 'withdraw', '取回不加工 ' . $withdrawQty . '，這一站已無貨在外，退回待發單（發包日保留）' . (trim((string)($_POST['note'] ?? '')) !== '' ? '；說明：' . mb_substr(trim((string)$_POST['note']), 0, 200) : ''), (string)$uid]);
                        $resp['new_status'] = 'N';
                    }
                    if ($cur) {
                        $pv = $db->prepare("SELECT bom_ing_fid FROM bom_ing WHERE bom = ? AND bom_sn < ? AND is_consumed = 0 AND processing_state = 'E' ORDER BY bom_sn DESC LIMIT 1 FOR UPDATE");
                        $pv->execute([$cur['bom'], $cur['bom_sn']]);
                        $prevFid = (int)$pv->fetchColumn();
                        if ($prevFid) {
                            $db->prepare("UPDATE bom_ing SET processing_state='P', Modified_At=NOW(), Modified_By=? WHERE bom_ing_fid=? AND processing_state='E'")->execute([$uid, $prevFid]);
                            $db->prepare("INSERT INTO bom_ing_event (bom_ing_fid, event_type, event_note, Created_By) VALUES (?,?,?,?)")->execute([$prevFid, 'withdraw_back', '下一關取回不加工 ' . $withdrawQty . '，退回待移轉', (string)$uid]);
                            $resp['prev_back_fid'] = $prevFid;
                        }
                    }
                    $db->commit();
                } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); $resp['withdraw_state_warn'] = $e->getMessage(); }
            }
            // 結清＝這一關回廠完成：比照「加工中」按鈕（_update_bom_ing_status.php）把狀態轉成 QC待驗(Q)／免驗製程直接 P。
            // 只動目前還在「加工中(ing)」的；已是 Q／P 的不重複改。回廠日已由 eg_bom_outsource_record_return 寫入。
            if (!empty($r['all_closed'])) {   // 所有批次都結清才算整站回廠完成
                try {
                    $stS = $db->prepare("SELECT bi.processing_state, bi.sqty, bi.maker_id_no, pn.is_exclude_qc
                                           FROM bom_ing bi LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
                                          WHERE bi.bom_ing_fid = ?");
                    $stS->execute([$fid]);
                    $sRow = $stS->fetch(PDO::FETCH_ASSOC);
                    if ($sRow && $sRow['processing_state'] === 'ing') {
                        $newSt = !empty($sRow['is_exclude_qc']) ? 'P' : 'Q';
                        $db->prepare("UPDATE bom_ing SET processing_state=?, Modified_At=NOW(), Modified_By=? WHERE bom_ing_fid=? AND processing_state='ing'")
                           ->execute([$newSt, $uid, $fid]);
                        $db->prepare("INSERT INTO bom_ing_event (bom_ing_fid, related_bom_ing_fid, event_type, affected_qty, target_maker_id, event_note, Created_By)
                                      VALUES (?, NULL, 'return', ?, ?, ?, ?)")
                           ->execute([$fid, $sRow['sqty'], $sRow['maker_id_no'], '回廠／報廢記錄結清，狀態 → ' . $newSt, (string)$uid]);
                        $resp['new_status'] = $newSt;
                    }
                } catch (Throwable $e) { /* 狀態轉換失敗不影響回廠記錄本身已成功 */ }
            }
        }
        // 2026-11-11 使用者交辦：廠商提報報廢時可選擇「同時自動修正此後製程的發單／回廠／QC檢驗數」（規則見 bom_scrap_downstream_lib.php）
        if ($mode === 'add' && !empty($_POST['auto_fix_downstream']) && ((float)($_POST['scrap_qty'] ?? 0) + (float)($_POST['badmat_qty'] ?? 0)) > 0 && isset($r) && is_array($r) && !empty($r['batch_id'])) {
            try {
                require_once '../../src/common/bom_scrap_downstream_lib.php';
                $ds = eg_scrap_ds_apply($db, $fid, (int)$r['batch_id'], $uid);
                $resp['downstream'] = $ds;
                if (!empty($ds['ok'])) $resp['message'] .= '；' . $ds['message'];
                else $resp['message'] .= '（此後數量未自動修正：' . $ds['message'] . '）';
            } catch (Throwable $e) { $resp['message'] .= '（此後數量未自動修正：' . $e->getMessage() . '）'; }
        }
        // 2026-10-07 使用者交辦：本次報廢數量認定為外包廠商回報的報廢，應自動建立異常單提醒品管。
        // 失敗不可擋住回廠本身的記錄（已經成功寫進流水帳），開單失敗只在回應裡安靜略過。
        try {
            $batch = (isset($r) && is_array($r) && !empty($r['batch_id'])) ? ['batch_id' => $r['batch_id']] : eg_bom_outsource_latest_open_batch($db, $fid);
            if (!$batch) {
                $st = $db->prepare("SELECT batch_id FROM bom_ing_outsource_batch WHERE bom_ing_fid=? ORDER BY batch_id DESC LIMIT 1");
                $st->execute([$fid]);
                $bidOnly = $st->fetchColumn();
                if ($bidOnly) $batch = ['batch_id' => $bidOnly];
            }
            if ($batch) {
                $ao = qab_outsource_batch_auto_open($db, (int)$batch['batch_id'], $uid);
                $nc = $ao['ab'];
                if ($nc) $resp['abnormal_order'] = ['id' => $nc['id'], 'no' => $nc['no'], 'existed' => !empty($nc['existed']),
                    'auto_closed' => (int)($nc['auto_closed'] ?? 0), 'vendor_pending' => (int)($nc['vendor_pending'] ?? 0), 'scrap_no' => (string)($nc['scrap_no'] ?? '')];
                if ($ao['err'] !== '') { $resp['abnormal_error'] = $ao['err']; $resp['message'] = (string)($resp['message'] ?? '') . $ao['msg']; }
                elseif (!$nc && $ao['msg'] !== '') { $resp['message'] = (string)($resp['message'] ?? '') . $ao['msg']; }   // 報廢歸零時自動作廢先前開立的異常單
            }
        } catch (Throwable $e) { $resp['abnormal_error'] = $e->getMessage(); $resp['message'] = (string)($resp['message'] ?? '') . '；⚠ 異常單未能自動開立：' . $e->getMessage(); }
        echo json_encode($resp);
    } catch (Exception $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ── BOM 管理員修正面板（2026-11-06）：列出／就地修改 發單、回廠、報廢、取回、QC檢驗、移轉憑單。
//    唯一實作 src/common/bom_admin_fix_lib.php（寫入走 bom_return_edit_lib.php 的 force 模式）；
//    僅本頁管理員，且須先輸入操作確認密碼（$_SESSION['oready_admin_fix']）；每個動作都寫 bom_ing_event 留紀錄 ──
else if (isset($_POST['action']) && in_array($_POST['action'], ['baf_check','baf_alias_set','baf_process_set','baf_flow_set','baf_flow_alloc','baf_bparent_set','baf_unlock','baf_lock','baf_list','baf_save','baf_delete','baf_add_send','baf_add_return','baf_bom_qty_set'], true)) {
    require __DIR__ . '/../../src/common/bom_admin_fix_api.php';
}

// ── 修改／刪除移送與回廠紀錄（2026-11-06）：唯一實作 src/common/bom_return_edit_lib.php；
//    權限＝角色功能碼 oready_edit_return 或管理員（唯讀角色不可）；數量下限依報工／QC 已通報數量 ──
else if (isset($_POST['action']) && in_array($_POST['action'], ['ber_list','ber_save_send','ber_save_return','ber_delete_return','ber_delete_batch','ber_add_batch','ber_add_return','ber_late_scrap','ber_admin_batch_meta','ber_qc_save'], true)) {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    require_once '../../src/common/bom_return_edit_lib.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $uid = (int)($_SESSION['id'] ?? 0);
    if (!$uid) { echo json_encode(['success'=>false,'message'=>'未登入']); exit; }
    try {
        if (!ber_can_edit($db, $uid)) { echo json_encode(['success'=>false,'message'=>'沒有修改回廠紀錄的權限']); exit; }
        $fid = (int)($_POST['bom_ing_fid'] ?? 0);
        if (!$fid) { echo json_encode(['success'=>false,'message'=>'缺少fid']); exit; }
        $act = $_POST['action'];
        // 管理員修正模式：略過「當天才可刪」「不可低於已通報」限制，並可直接修正QC檢驗量；只有管理員、且前端明確帶 force=1 才生效
        $isAdm = ber_can_admin_fix($db, $uid);
        $force = $isAdm && (string)($_POST['force'] ?? '') === '1';
        if (in_array($act, ['ber_admin_batch_meta','ber_qc_save'], true) && !$isAdm) { echo json_encode(['success'=>false,'message'=>'此功能僅管理員可用']); exit; }
        if ($act === 'ber_list') {
            echo json_encode(['success'=>true, 'is_admin'=>$isAdm, 'qc'=>$isAdm ? ber_qc_list($db, $fid) : []] + ber_list($db, $fid));
        } elseif ($act === 'ber_save_send') {
            $r = ber_save_send($db, $fid, (int)($_POST['batch_id'] ?? 0), (float)($_POST['send_qty'] ?? 0), $uid, $force);
            echo json_encode(['success'=>true,'message'=>'已將移送數量由 '.$r['old'].' 改為 '.$r['new']]);
        } elseif ($act === 'ber_save_return') {
            ber_save_return($db, $fid, (int)($_POST['return_id'] ?? 0), (float)($_POST['return_qty'] ?? 0), (float)($_POST['scrap_qty'] ?? 0),
                            (float)($_POST['withdraw_qty'] ?? 0), trim((string)($_POST['return_date'] ?? '')), $uid, $force, (float)($_POST['short_qty'] ?? 0), (float)($_POST['badmat_qty'] ?? 0));
            require_once '../../src/common/qa_abnormal_lib.php';
            $bmBid = (int)$db->query("SELECT batch_id FROM bom_ing_outsource_return WHERE return_id=" . (int)($_POST['return_id'] ?? 0))->fetchColumn();
            $bmAo = qab_outsource_batch_auto_open($db, $bmBid, $uid);
            echo json_encode(['success'=>true,'message'=>'回廠紀錄已修改' . $bmAo['msg']]);
        } elseif ($act === 'ber_delete_return') {
            $dBid = (int)$db->query("SELECT batch_id FROM bom_ing_outsource_return WHERE return_id=" . (int)($_POST['return_id'] ?? 0))->fetchColumn();
            ber_delete_return($db, $fid, (int)($_POST['return_id'] ?? 0), $uid, $force);
            require_once '../../src/common/qa_abnormal_lib.php';
            $dAo = $dBid > 0 ? qab_outsource_batch_auto_open($db, $dBid, $uid) : ['msg' => ''];   // 刪掉報廢那筆 → 自動作廢先前開立的異常單
            echo json_encode(['success'=>true,'message'=>'回廠紀錄已刪除' . $dAo['msg']]);
        } elseif ($act === 'ber_add_batch') {
            ber_add_batch($db, $fid, trim((string)($_POST['maker_no'] ?? '')), trim((string)($_POST['maker_name'] ?? '')), (float)($_POST['send_qty'] ?? 0), trim((string)($_POST['send_date'] ?? '')), $uid, $force);
            echo json_encode(['success'=>true,'message'=>'已補登移送批次']);
        } elseif ($act === 'ber_add_return') {
            ber_add_return($db, $fid, (int)($_POST['batch_id'] ?? 0), (float)($_POST['return_qty'] ?? 0), (float)($_POST['scrap_qty'] ?? 0), (float)($_POST['withdraw_qty'] ?? 0), trim((string)($_POST['return_date'] ?? '')), $uid, (float)($_POST['short_qty'] ?? 0), (float)($_POST['badmat_qty'] ?? 0));
            require_once '../../src/common/qa_abnormal_lib.php';
            $bmAo = qab_outsource_batch_auto_open($db, (int)($_POST['batch_id'] ?? 0), $uid);
            echo json_encode(['success'=>true,'message'=>'已補登回廠紀錄' . $bmAo['msg']]);
        } elseif ($act === 'ber_late_scrap') {
            require_once '../../src/common/bom_scrap_downstream_lib.php';
            require_once '../../src/common/qa_abnormal_lib.php';
            $lsBid = (int)($_POST['batch_id'] ?? 0);
            $ls = eg_late_scrap_apply($db, $fid, $lsBid, (float)($_POST['scrap_qty'] ?? 0), (float)($_POST['badmat_qty'] ?? 0), $uid);
            $lsAo = qab_outsource_batch_auto_open($db, $lsBid, $uid);
            echo json_encode(['success'=>true,'message'=>$ls['message'] . $lsAo['msg']]);
        } elseif ($act === 'ber_admin_batch_meta') {
            ber_save_batch_meta($db, $fid, (int)($_POST['batch_id'] ?? 0), trim((string)($_POST['maker_no'] ?? '')), trim((string)($_POST['maker_name'] ?? '')), trim((string)($_POST['send_date'] ?? '')), $uid);
            echo json_encode(['success'=>true,'message'=>'已修改廠商／送出日']);
        } elseif ($act === 'ber_qc_save') {
            ber_qc_save($db, $fid, (int)($_POST['qc_check_id'] ?? 0), (int)($_POST['ok'] ?? 0), (int)($_POST['aod'] ?? 0), (int)($_POST['qq'] ?? 0), (int)($_POST['ng'] ?? 0), $uid);
            echo json_encode(['success'=>true,'message'=>'QC檢驗數量已修正']);
        } else {
            ber_delete_batch($db, $fid, (int)($_POST['batch_id'] ?? 0), $uid, $force);
            echo json_encode(['success'=>true,'message'=>'移送批次已刪除']);
        }
    } catch (Throwable $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ── 顯示廠商／單價：驗證使用者「自己」的登入密碼（連錯會暫停一段時間），成功留稽核紀錄；前端再自行計時 5 分鐘後恢復隱藏 ──
else if (isset($_POST['action']) && $_POST['action'] === 'eg_vp_verify') {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    require_once '../../src/common/confirm_password_lib.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $uid = (int)($_SESSION['id'] ?? 0);
    if (!$uid) { echo json_encode(['success'=>false,'message'=>'未登入，請重新整理頁面後再試']); exit; }
    $g = eg_own_password_gate($db, $uid, (string)($_POST['password'] ?? ''), 'oready_vendor_price');
    if (!$g['ok']) { echo json_encode(['success'=>false,'message'=>$g['msg']]); exit; }
    try {
        $name = $_SESSION['user_cname'] ?? ($_SESSION['userName'] ?? (string)$uid);
        $db->prepare("INSERT INTO audit_log (action_type, target_type, target_id, target_name, changes, user_id, operator, created_at)
                      VALUES ('reveal','oready_vendor_price','0','BOM總覽 顯示廠商／單價（5分鐘）',NULL,?,?,NOW())")->execute([$uid, $name]);
    } catch (Throwable $e) { /* 稽核寫入失敗不擋顯示 */ }
    echo json_encode(['success'=>true, 'ttl_seconds'=>300]);
    exit;
}

// ── 轉發別間廠商面板用：本站總數、每個批次（廠商）的送／回／取回／報廢／還在外、已驗數、下一關已發量——純讀取 ──
else if (isset($_POST['action']) && $_POST['action'] === 'get_forward_info') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    require_once '../../src/common/bom_outsource_lib.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    if (!isset($_SESSION['id'])) { echo json_encode(['success'=>false,'message'=>'未登入']); exit; }
    $fid = (int)($_POST['bom_ing_fid'] ?? 0);
    try {
        eg_bom_outsource_ensure_schema($db);
        $st = $db->prepare("SELECT bom, bom_sn, sqty, processing_state, maker_id, maker_id_no FROM bom_ing WHERE bom_ing_fid=?");
        $st->execute([$fid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) { echo json_encode(['success'=>false,'message'=>'找不到製程']); exit; }
        $batches = [];
        foreach (eg_bom_outsource_list($db, $fid) as $b) {
            $wd = (float)($b['withdrawn_qty'] ?? 0);
            $batches[] = ['batch_id'=>(int)$b['batch_id'], 'maker_no'=>(string)$b['maker_id_no'], 'maker'=>(string)$b['maker_id'],
                'send'=>(float)$b['send_qty'], 'ret'=>(float)$b['return_qty'], 'scrap'=>(float)$b['scrap_qty'], 'wd'=>$wd,
                'outside'=>max(0, (float)$b['send_qty'] - (float)$b['return_qty'] - (float)$b['scrap_qty'] - $wd), 'status'=>$b['status'],
                'send_date'=>!empty($b['send_date']) ? date('Y/m/d', strtotime($b['send_date'])) : ''];
        }
        // 還沒有任何批次（舊資料）：整站視為一批在外，數字取製程列本身
        if (!$batches) {
            $batches[] = ['batch_id'=>0, 'maker_no'=>(string)$r['maker_id_no'], 'maker'=>(string)$r['maker_id'], 'send'=>(float)$r['sqty'], 'ret'=>0, 'scrap'=>0, 'wd'=>0,
                'outside'=>(float)$r['sqty'], 'status'=>'open', 'send_date'=>''];
        }
        $qc = $db->prepare("SELECT COALESCE(SUM(CASE WHEN QC_check='ok' THEN QC_ok_sqty END),0) ok, COALESCE(SUM(CASE WHEN QC_check='QQ' THEN QC_QQ_sqty END),0) qq,
                                    COALESCE(SUM(CASE WHEN QC_check='ng' THEN QC_ng_sqty END),0) ng, COALESCE(SUM(CASE WHEN QC_check='AOD' THEN QC_aod_sqty END),0) aod FROM qc_check WHERE bom_ing_fid_ref=?");
        $qc->execute([$fid]);
        $q = $qc->fetch(PDO::FETCH_ASSOC);
        $inspected = (float)$q['ok'] + (float)$q['qq'] + (float)$q['ng'] + (float)$q['aod'];
        // 下一關（bom_sn 較大的最近一關）已經發出多少：有批次用批次（扣取回），沒有就視為整站（已開工才算）
        $nx = $db->prepare("SELECT bi.bom_ing_fid, bi.sqty, bi.processing_state, bi.outsource_date, pn.ProcessName FROM bom_ing bi LEFT JOIN process_no pn ON pn.ProcessNo=bi.process_no
                             WHERE bi.bom=? AND bi.bom_sn>? AND bi.is_consumed=0 AND bi.processing_state<>'skip' ORDER BY bi.bom_sn ASC LIMIT 1");
        $nx->execute([$r['bom'], $r['bom_sn']]);
        $n = $nx->fetch(PDO::FETCH_ASSOC);
        $next = null;
        if ($n) {
            $ns = $db->prepare("SELECT COUNT(*) c, COALESCE(SUM(send_qty - withdrawn_qty),0) s FROM bom_ing_outsource_batch WHERE bom_ing_fid=? AND rework_order_id IS NULL");
            $ns->execute([$n['bom_ing_fid']]);
            $x = $ns->fetch(PDO::FETCH_ASSOC);
            $sent = ((int)$x['c'] > 0) ? (float)$x['s'] : ((in_array($n['processing_state'], ['ing','Q','E'], true) || ($n['processing_state']==='P' && !empty($n['outsource_date']) && strpos((string)$n['outsource_date'],'0000-00-00')!==0)) ? (float)$n['sqty'] : 0.0);
            $next = ['name'=>(string)($n['ProcessName'] ?? ''), 'state'=>$n['processing_state'], 'sent'=>$sent];
        }
        echo json_encode(['success'=>true, 'stage_qty'=>(float)$r['sqty'], 'state'=>$r['processing_state'], 'batches'=>$batches, 'inspected'=>$inspected, 'next'=>$next]);
    } catch (Throwable $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ── 發單視窗用：這一站可發多少（上一關可領量、本站已發量、本站總量）——純讀取 ──
else if (isset($_POST['action']) && $_POST['action'] === 'get_send_avail') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    require_once '../../src/common/bom_outsource_lib.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    if (!isset($_SESSION['id'])) { echo json_encode(['success'=>false,'message'=>'未登入']); exit; }
    $fid = (int)($_POST['bom_ing_fid'] ?? 0);
    try {
        $st = $db->prepare("SELECT bom, bom_sn, sqty, processing_state FROM bom_ing WHERE bom_ing_fid=?");
        $st->execute([$fid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) { echo json_encode(['success'=>false,'message'=>'找不到製程']); exit; }
        $sentSt = $db->prepare("SELECT COALESCE(SUM(send_qty),0) FROM bom_ing_outsource_batch WHERE bom_ing_fid=? AND rework_order_id IS NULL");
        $sentSt->execute([$fid]);
        $prev = eg_bom_outsource_prev_station_qty($db, (string)$r['bom'], (int)$r['bom_sn']);
        echo json_encode(['success'=>true, 'stage_qty'=>(float)$r['sqty'], 'sent'=>(float)$sentSt->fetchColumn(), 'state'=>$r['processing_state'],
                          'prev_qty'=>(float)$prev['qty'], 'prev_source'=>$prev['source'], 'prev_label'=>$prev['label']]);
    } catch (Throwable $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ── 分批發單「發單完成」：這一站全部批次都已回廠結清、但沒有把 sqty 全部發完（其餘不再發單）時，
//    由使用者明確按下，才視為整站回廠完成（轉 QC待驗／免驗直接待移轉）。不自動判斷，避免誤轉。──
else if (isset($_POST['action']) && $_POST['action'] === 'outsource_finish_stage') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    include_once '../../src/common/role_features_helper.php';
    require_once '../../src/common/bom_outsource_lib.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $uid = (int)($_SESSION['id'] ?? 0);
    if (!$uid) { echo json_encode(['success'=>false,'message'=>'未登入']); exit; }
    try {
        $feats = rf_load_user_features($db, $uid);
        if (!rf_has_feature($feats, 'oready_mark_returned') && !rf_has_feature($feats, 'oready_transfer')) { echo json_encode(['success'=>false,'message'=>'沒有操作權限']); exit; }
    } catch (Exception $e) { echo json_encode(['success'=>false,'message'=>'權限檢查失敗']); exit; }
    $fid = (int)($_POST['bom_ing_fid'] ?? 0);
    try {
        $db->beginTransaction();
        $st = $db->prepare("SELECT bi.processing_state, bi.sqty, bi.maker_id_no, pn.is_exclude_qc FROM bom_ing bi LEFT JOIN process_no pn ON pn.ProcessNo=bi.process_no WHERE bi.bom_ing_fid=? FOR UPDATE");
        $st->execute([$fid]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new Exception('找不到製程');
        if ($row['processing_state'] !== 'ing') throw new Exception('這一站目前不是加工中，無需操作（請重新整理）');
        if (!eg_bom_outsource_all_closed($db, $fid)) throw new Exception('還有批次尚未回廠結清，無法視為完成');
        $newSt = !empty($row['is_exclude_qc']) ? 'P' : 'Q';
        $db->prepare("UPDATE bom_ing SET processing_state=?, return_date=IFNULL(return_date,NOW()), Modified_At=NOW(), Modified_By=? WHERE bom_ing_fid=? AND processing_state='ing'")->execute([$newSt, $uid, $fid]);
        $db->prepare("INSERT INTO bom_ing_event (bom_ing_fid, related_bom_ing_fid, event_type, affected_qty, target_maker_id, event_note, Created_By) VALUES (?, NULL, 'return', ?, ?, ?, ?)")
           ->execute([$fid, $row['sqty'], $row['maker_id_no'], '分批發單：已發出的批次全部回廠結清，使用者確認其餘不再發單，狀態 → ' . $newSt, (string)$uid]);
        $db->commit();
        echo json_encode(['success'=>true, 'message'=>'已視為這一站回廠完成（狀態 ' . $newSt . '）', 'new_status'=>$newSt]);
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ── 分批發單（自動拆分，2026-10-30）：把某一批還在外面的數量分一部分給另一家廠商，製程列不拆 ──
// 與「回廠」同一組功能碼；資料守恆由 eg_bom_outsource_batch_split() 在交易內保證。
else if (isset($_POST['action']) && $_POST['action'] === 'outsource_batch_split') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    include_once '../../src/common/role_features_helper.php';
    require_once '../../src/common/bom_outsource_lib.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $uid = (int)($_SESSION['id'] ?? 0);
    if (!$uid) { echo json_encode(['success'=>false,'message'=>'未登入']); exit; }
    try {
        $feats = rf_load_user_features($db, $uid);
        if (!rf_has_feature($feats, 'oready_mark_returned') && !rf_has_feature($feats, 'oready_transfer')) {
            echo json_encode(['success'=>false,'message'=>'沒有分批發單的操作權限']); exit;
        }
    } catch (Exception $e) { echo json_encode(['success'=>false,'message'=>'權限檢查失敗']); exit; }
    $fid = (int)($_POST['bom_ing_fid'] ?? 0);
    if (!$fid) { echo json_encode(['success'=>false,'message'=>'缺少fid']); exit; }
    try {
        $chkSt = $db->prepare("SELECT processing_state FROM bom_ing WHERE bom_ing_fid=?");
        $chkSt->execute([$fid]);
        $stt = $chkSt->fetchColumn();
        if ($stt !== 'ing') { echo json_encode(['success'=>false,'message'=>'這一站目前不是「加工中」，無法分批發單（請重新整理）']); exit; }
        $sd = trim((string)($_POST['send_date'] ?? ''));
        if ($sd !== '' && $sd > date('Y-m-d')) { echo json_encode(['success'=>false,'message'=>'發單日不可晚於今天']); exit; }
        $res = eg_bom_outsource_batch_split($db, $fid, (int)($_POST['from_batch_id'] ?? 0) ?: null, (float)($_POST['qty'] ?? 0),
            trim((string)($_POST['maker_no'] ?? '')), trim((string)($_POST['maker_name'] ?? '')), $sd !== '' ? $sd : null, $uid);
        echo json_encode(['success'=>true, 'message'=>'已分出 '.$res['moved'].' 件給新批次', 'result'=>$res]);
    } catch (Throwable $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ── 回廠／報廢數量兩個全站開關：只有系統管理員可以改（2026-10-07）─────────
// 比照 bv_save_default 同一套 system_parameters 讀寫慣例；只套用在本頁的回廠跳窗，
// 刻意不影響 OreadyReply_ForPm_BaseOfTime2.php（那頁仍一律可用，不讀這兩個鍵）。
// ── 換製程順序（申請→設計核准）／發單前 QC 檢查：邏輯全在 src/common/bom_reorder_lib.php ──────────────
else if (isset($_POST['action']) && in_array($_POST['action'], ['transfer_precheck', 'reorder_info', 'reorder_request', 'reorder_records', 'reorder_marks', 'bom_reorder_setting_save'], true)) {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    include_once '../../src/common/role_features_helper.php';
    require_once '../../src/common/bom_reorder_lib.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $uid = (int)($_SESSION['id'] ?? 0);
    if ($uid <= 0) { echo json_encode(['success' => false, 'message' => '未登入']); exit; }
    $isAdm = oready_resolve_is_admin($db, $uid, '/EGsystem/views/pm/OreadyReply_ForPm_BaseOfTime.php');
    $act = $_POST['action'];
    try {
        if ($act === 'transfer_precheck') {
            $blk = bro_prev_qc_block($db, (int)($_POST['bom_ing_fid'] ?? 0));
            echo json_encode(['success' => true, 'blocked' => (bool)$blk, 'message' => $blk['message'] ?? '', 'is_admin' => $isAdm], JSON_UNESCAPED_UNICODE);
        } elseif ($act === 'reorder_info') {
            bro_ensure_schema($db);
            $bom = trim((string)($_POST['bom'] ?? ''));
            $p = $db->prepare("SELECT req_id FROM bom_reorder_req WHERE bom=? AND status='pending' LIMIT 1");
            $p->execute([$bom]);
            $ms = $db->prepare("SELECT bom_sn FROM bom_ing WHERE bom_ing_fid=? AND bom=?");
            $ms->execute([(int)($_POST['bom_ing_fid'] ?? 0), $bom]);
            $msn = $ms->fetchColumn();
            echo json_encode(['success' => true, 'groups' => bro_groups($db, $bom), 'allow_sn_edit' => bro_allow_sn_edit($db), 'pending' => (int)$p->fetchColumn(), 'moved_sn' => $msn === false ? null : (int)$msn], JSON_UNESCAPED_UNICODE);
        } elseif ($act === 'reorder_request') {
            if (!oready_resolve_can_transfer($db, $uid, '/EGsystem/views/pm/OreadyReply_ForPm_BaseOfTime.php')) { echo json_encode(['success' => false, 'message' => '無權限申請換製程順序']); exit; }
            $newSn = (isset($_POST['new_sn']) && $_POST['new_sn'] !== '') ? (int)$_POST['new_sn'] : null;
            echo json_encode(bro_submit($db, trim((string)$_POST['bom']), (int)$_POST['bom_ing_fid'], (int)$_POST['target_sn'], (string)$_POST['pos'], $newSn, trim((string)($_POST['reason'] ?? '')), $uid), JSON_UNESCAPED_UNICODE);
        } elseif ($act === 'reorder_records') {
            echo json_encode(['success' => true, 'records' => bro_records($db, trim((string)$_POST['bom']), (int)($_POST['bom_ing_fid'] ?? 0))], JSON_UNESCAPED_UNICODE);
        } elseif ($act === 'reorder_marks') {
            echo json_encode(['success' => true, 'marks' => (object)bro_marks($db)], JSON_UNESCAPED_UNICODE);
        } else { // bom_reorder_setting_save
            if (!$isAdm) { echo json_encode(['success' => false, 'message' => '只有系統管理員可以變更這個設定']); exit; }
            $j = json_encode(['enabled' => !empty($_POST['allow_sn_edit'])]);
            $db->prepare("INSERT INTO system_parameters (param_group, param_key, param_value, description) VALUES ('BOM_SETTING','reorder_allow_sn_edit',:v,'換製程順序時是否可自行輸入新 SN')
                          ON DUPLICATE KEY UPDATE param_value=:v2")->execute([':v' => $j, ':v2' => $j]);
            echo json_encode(['success' => true]);
        }
    } catch (Throwable $e) { echo json_encode(['success' => false, 'message' => $e->getMessage()]); }
    exit;
}

else if (isset($_POST['action']) && $_POST['action'] === 'oready_or_save_toggle') {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    include_once '../../src/common/role_features_helper.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    if (!isset($_SESSION['id'])) { echo json_encode(['success'=>false,'message'=>'未登入']); exit; }
    if (!oready_resolve_is_admin($db, (int)$_SESSION['id'], $_SERVER['PHP_SELF'])) {
        echo json_encode(['success'=>false,'message'=>'只有系統管理員可以變更這個設定']); exit;
    }
    $settable = !empty($_POST['settable']) ? 1 : 0;
    $adjustable = !empty($_POST['adjustable']) ? 1 : 0;
    try {
        $sJson = json_encode(['enabled' => (bool)$settable], JSON_UNESCAPED_UNICODE);
        $aJson = json_encode(['enabled' => (bool)$adjustable], JSON_UNESCAPED_UNICODE);
        $up = $db->prepare("INSERT INTO system_parameters (param_group, param_key, param_value, description)
                             VALUES ('BOM_SETTING', 'oready_return_qty_settable', :v, '回廠是否可設定數量（跳窗）')
                             ON DUPLICATE KEY UPDATE param_value = :v2");
        $up->execute([':v'=>$sJson, ':v2'=>$sJson]);
        $up2 = $db->prepare("INSERT INTO system_parameters (param_group, param_key, param_value, description)
                              VALUES ('BOM_SETTING', 'oready_return_qty_adjustable', :v, '是否開放直接修正報廢總數')
                              ON DUPLICATE KEY UPDATE param_value = :v2");
        $up2->execute([':v'=>$aJson, ':v2'=>$aJson]);
        echo json_encode(['success'=>true]);
    } catch (PDOException $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ── 管理員測試模式：進入（需操作確認密碼）/離開（不需要）/直接修改製程整體狀態 ─────
// 2026-10-07 使用者交辦：方便測試不必真的跑完整個移轉/報工/QC流程；進入與離開只是旗標放
// $_SESSION，不影響已經改過的資料（離開模式不會還原）；直接修改狀態一律留稽核紀錄
// （audit_log，target_type='oready_test_mode_state'）。僅限本頁判定的系統管理員(permission A)。
else if (isset($_POST['action']) && $_POST['action'] === 'oready_test_mode_enter') {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    include_once '../../src/common/role_features_helper.php';
    require_once '../../src/common/confirm_password_lib.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $uid = (int)($_SESSION['id'] ?? 0);
    if (!$uid) { echo json_encode(['success'=>false,'message'=>'未登入']); exit; }
    if (!oready_resolve_is_admin($db, $uid, $_SERVER['PHP_SELF'])) {
        echo json_encode(['success'=>false,'message'=>'只有系統管理員可以使用測試模式']); exit;
    }
    $pw = (string)($_POST['password'] ?? '');
    try {
        $r = eg_confirm_password_verify_scoped($db, $uid, $pw, 'oready_test_mode');
        if (!$r['ok']) { echo json_encode(['success'=>false,'message'=>$r['msg']]); exit; }
        $_SESSION['oready_test_mode'] = 1;
        $name = $_SESSION['user_cname'] ?? ($_SESSION['userName'] ?? (string)$uid);
        $db->prepare("INSERT INTO audit_log (action_type, target_type, target_id, target_name, changes, user_id, operator, created_at)
                      VALUES ('enable','oready_test_mode','0','OreadyReply_ForPm_BaseOfTime 測試模式',NULL,?,?,NOW())")
           ->execute([$uid, $name]);
        echo json_encode(['success'=>true]);
    } catch (Exception $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}
else if (isset($_POST['action']) && $_POST['action'] === 'oready_test_mode_exit') {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    include_once '../../src/common/role_features_helper.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $uid = (int)($_SESSION['id'] ?? 0);
    if (!$uid) { echo json_encode(['success'=>false,'message'=>'未登入']); exit; }
    if (!oready_resolve_is_admin($db, $uid, $_SERVER['PHP_SELF'])) {
        echo json_encode(['success'=>false,'message'=>'只有系統管理員可以使用測試模式']); exit;
    }
    unset($_SESSION['oready_test_mode']);
    try {
        $name = $_SESSION['user_cname'] ?? ($_SESSION['userName'] ?? (string)$uid);
        $db->prepare("INSERT INTO audit_log (action_type, target_type, target_id, target_name, changes, user_id, operator, created_at)
                      VALUES ('disable','oready_test_mode','0','OreadyReply_ForPm_BaseOfTime 測試模式',NULL,?,?,NOW())")
           ->execute([$uid, $name]);
    } catch (Exception $e) { /* 稽核寫入失敗不擋主要作業 */ }
    echo json_encode(['success'=>true]);
    exit;
}
else if (isset($_POST['action']) && $_POST['action'] === 'oready_test_mode_set_state') {
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    include_once '../../src/common/role_features_helper.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $uid = (int)($_SESSION['id'] ?? 0);
    if (!$uid) { echo json_encode(['success'=>false,'message'=>'未登入']); exit; }
    if (!oready_resolve_is_admin($db, $uid, $_SERVER['PHP_SELF'])) {
        echo json_encode(['success'=>false,'message'=>'只有系統管理員可以使用測試模式']); exit;
    }
    if (empty($_SESSION['oready_test_mode'])) {
        echo json_encode(['success'=>false,'message'=>'尚未進入測試模式']); exit;
    }
    $fid = (int)($_POST['bom_ing_fid'] ?? 0);
    $newState = trim((string)($_POST['new_state'] ?? ''));
    $allowedStates = ['N', 'Q', 'P', 'ing', 'E', '1', 'skip'];
    if (!$fid) { echo json_encode(['success'=>false,'message'=>'缺少 bom_ing_fid']); exit; }
    if (!in_array($newState, $allowedStates, true)) { echo json_encode(['success'=>false,'message'=>'不合法的狀態代碼']); exit; }
    try {
        $st = $db->prepare("SELECT bom, bom_sn, process_no, processing_state FROM bom_ing WHERE bom_ing_fid=?");
        $st->execute([$fid]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { echo json_encode(['success'=>false,'message'=>'找不到這筆製程']); exit; }
        $oldState = (string)$row['processing_state'];
        $db->prepare("UPDATE bom_ing SET processing_state=? WHERE bom_ing_fid=?")->execute([$newState, $fid]);
        $name = $_SESSION['user_cname'] ?? ($_SESSION['userName'] ?? (string)$uid);
        $chg = json_encode([['field'=>'processing_state','old'=>$oldState,'new'=>$newState]], JSON_UNESCAPED_UNICODE);
        $targetName = $row['bom'] . ' / SN' . $row['bom_sn'] . ' / ' . $row['process_no'];
        $db->prepare("INSERT INTO audit_log (action_type, target_type, target_id, target_name, changes, user_id, operator, created_at)
                      VALUES ('update','oready_test_mode_state',?,?,?,?,?,NOW())")
           ->execute([(string)$fid, $targetName, $chg, $uid, $name]);
        echo json_encode(['success'=>true, 'message'=>'已將「'.$targetName.'」狀態由 '.$oldState.' 改為 '.$newState]);
    } catch (Exception $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

else if (isset($_POST['action']) && $_POST['action'] === 'search_process') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $term = trim($_POST['term'] ?? '');
    try {
        if (is_numeric($term)) {
            $s=$db->prepare("SELECT ProcessNo,ProcessName FROM process_no WHERE ProcessNo LIKE ? OR ProcessName LIKE ? ORDER BY ProcessNo ASC LIMIT 20");
            $s->execute([$term.'%','%'.$term.'%']);
        } else {
            $s=$db->prepare("SELECT ProcessNo,ProcessName FROM process_no WHERE ProcessName LIKE ? ORDER BY ProcessNo ASC LIMIT 20");
            $s->execute(['%'.$term.'%']);
        }
        echo json_encode(['success'=>true,'processes'=>$s->fetchAll(PDO::FETCH_ASSOC)]);
    } catch(PDOException $e){ echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ── 按需撈取子資料 ────────────────────────────────────────────────────────
else if (isset($_POST['action']) && $_POST['action'] === 'get_row_details') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $bom  = trim($_POST['bom']  ?? '');
    $d_id = trim($_POST['d_id'] ?? '');
    if (empty($bom)) { echo json_encode(['success'=>false]); exit; }
    try {
        $result = ['success'=>true,'shipment_history'=>[],'qq_details'=>[],'ok_details'=>[]];
        if (!empty($d_id)) {
            // 出貨紀錄只列「同料號、同客戶」的（2026-11-11 使用者要求客戶也要相同；同一個料號文字常掛在好幾家客戶底下）：
            // 製令有料號主檔 id 就以主檔 id 比對（主檔本身綁定客戶），沒有才用料號文字＋客戶名稱
            require_once '../../src/common/bom_ship_match_lib.php';
            $bq = $db->prepare("SELECT d_setting_id, TRIM(Client_Name) AS cn FROM bom WHERE bom=? LIMIT 1");
            $bq->execute([$bom]);
            $br = $bq->fetch(PDO::FETCH_ASSOC) ?: ['d_setting_id' => null, 'cn' => ''];
            $cn = (string)($br['cn'] ?? '');
            $s=$db->prepare("SELECT Product_id,Qty,Specification,DATE_FORMAT(Order_date,'%Y-%m-%d') AS formatted_date,DATE_FORMAT(Order_date,'%Y-%m-%d') AS shipment_iso_date,d_setting_id,TRIM(Client_name) AS Client_name FROM is_list WHERE Product_id=? AND NOT EXISTS (SELECT 1 FROM is_bom_map ibm WHERE ibm.IS_id=is_list.IS_id) ORDER BY Order_date DESC LIMIT 200");
            $s->execute([$d_id]);
            $result['shipment_history'] = array_slice(eg_bom_ship_filter($db, $s->fetchAll(PDO::FETCH_ASSOC), $br['d_setting_id'], $d_id, $cn), 0, 20);
        }
        $s2=$db->prepare("SELECT bi.bom,qc.bom_ing_fid_ref,qc.QC_check,DATE_FORMAT(qc.QC_check_date,'%c/%e') AS qc_date_formatted,qc.QC_check_date,qc.QC_QQ_sqty,qc.QC_ps,bi.bom_sn,pn.ProcessName,bi.QC_ps AS bQC_ps,bi.QC_ps2 AS bQC_ps2 FROM QC_check qc LEFT JOIN bom_ing bi ON qc.bom_ing_fid_ref=bi.bom_ing_fid LEFT JOIN process_no pn ON bi.process_no=pn.ProcessNo WHERE bi.bom=? AND qc.QC_check='QQ' ORDER BY bi.bom_sn DESC,qc.QC_check_date DESC");
        $s2->execute([$bom]); $result['qq_details']=$s2->fetchAll(PDO::FETCH_ASSOC);
        $s3=$db->prepare("SELECT bi.bom,qc.bom_ing_fid_ref,qc.QC_check,qc.QC_check_date,DATE_FORMAT(qc.QC_check_date,'%c/%e') AS qc_date_formatted,qc.QC_ok_sqty,qc.QC_ps_ok,bi.bom_sn,pn.ProcessName,bi.QC_ps AS bQC_ps,bi.QC_ps2 AS bQC_ps2 FROM QC_check qc LEFT JOIN bom_ing bi ON qc.bom_ing_fid_ref=bi.bom_ing_fid LEFT JOIN process_no pn ON bi.process_no=pn.ProcessNo WHERE bi.bom=? AND qc.QC_check='ok' ORDER BY bi.bom_sn DESC,qc.QC_check_date DESC");
        $s3->execute([$bom]); $result['ok_details']=$s3->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode($result,JSON_UNESCAPED_UNICODE);
    } catch(Exception $e){ echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ── 搜尋料號設定 (d_setting) ─────────────────────────────────────────────────
else if (isset($_POST['action']) && $_POST['action'] === 'search_d_setting') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $term       = trim($_POST['term'] ?? '');
    $client     = trim($_POST['client'] ?? '');
    $d_setting_id = trim($_POST['d_setting_id'] ?? ''); // 前端傳入的 bom.d_setting_id（數字ID）
    if (empty($term) && empty($d_setting_id)) { echo json_encode(['success'=>true,'results'=>[]]); exit; }
    try {
        $rows = [];
        $LIMIT     = 30;    // 畫面顯示上限
        $truncated = false; // 命中數超過上限（前端要提示使用者縮小範圍）

        // ── 策略1：若有 d_setting_id（數字ID），直接精確查詢 ──
        if (!empty($d_setting_id) && is_numeric($d_setting_id)) {
            $s1 = $db->prepare("
                SELECT ds.d_id,
                       COALESCE(ds.D_Setting_Id, CAST(ds.d_id AS CHAR), '') AS display_id,
                       COALESCE(ds.Spec_No,'') AS spec_no,
                       COALESCE(ds.Customer_Id,'') AS customer_id,
                       COALESCE(cl.customer,'') AS customer_name
                FROM d_setting ds
                LEFT JOIN customer_list cl ON cl.customer_id = ds.Customer_Id
                WHERE ds.d_id = ?
                LIMIT 1
            ");
            $s1->execute([(int)$d_setting_id]);
            $rows = $s1->fetchAll(PDO::FETCH_ASSOC);
        }

        // ── 策略2：用 term 搜尋 D_Setting_Id 或 Spec_No ──
        if (empty($rows) && !empty($term)) {
            $s2 = $db->prepare("
                SELECT ds.d_id,
                       COALESCE(ds.D_Setting_Id, CAST(ds.d_id AS CHAR), '') AS display_id,
                       COALESCE(ds.Drawing_No,'') AS drawing_no,
                       COALESCE(ds.Spec_No,'') AS spec_no,
                       COALESCE(ds.Customer_Id,'') AS customer_id,
                       COALESCE(cl.customer,'') AS customer_name
                FROM d_setting ds
                LEFT JOIN customer_list cl ON cl.customer_id = ds.Customer_Id
                WHERE ds.D_Setting_Id LIKE ? OR ds.Drawing_No LIKE ? OR ds.Spec_No LIKE ?
                ORDER BY COALESCE(ds.D_Setting_Id = ?, 0) DESC,    /* 1.料號完全相同 */
                         COALESCE(ds.Drawing_No   = ?, 0) DESC,    /* 2.圖號完全相同 */
                         COALESCE(ds.Spec_No      = ?, 0) DESC,    /* 3.品名完全相同 */
                         COALESCE(ds.D_Setting_Id LIKE ?, 0) DESC, /* 4.料號開頭相符 */
                         ds.D_Setting_Id ASC, ds.d_id ASC
                LIMIT ".($LIMIT + 1)."
            ");
            // 完全相同的料號一律排最前面：模糊命中常有上百筆（例：'109' 命中 164 筆），
            // 原本只按 D_Setting_Id 字母排序取前 30 筆，真正的「109」永遠被擠在上限之外而看不到。
            // COALESCE 是必要的：Drawing_No/Spec_No 多半是 NULL，(NULL = ?) 回 NULL，
            // 在 DESC 下會被排到 0 的後面，等於把「沒有圖號的料號」整批往後推、打亂既有排序。
            $s2->execute([
                '%'.$term.'%', '%'.$term.'%', '%'.$term.'%',
                $term, $term, $term, $term.'%'
            ]);
            $rows = $s2->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) > $LIMIT) { $truncated = true; $rows = array_slice($rows, 0, $LIMIT); }
        }

        // ── 策略3：fallback 用 term 搜尋 CAST(d_id) ──
        if (empty($rows) && !empty($term)) {
            $s3 = $db->prepare("
                SELECT ds.d_id,
                       COALESCE(ds.D_Setting_Id, CAST(ds.d_id AS CHAR), '') AS display_id,
                       COALESCE(ds.Spec_No,'') AS spec_no,
                       COALESCE(ds.Customer_Id,'') AS customer_id,
                       COALESCE(cl.customer,'') AS customer_name
                FROM d_setting ds
                LEFT JOIN customer_list cl ON cl.customer_id = ds.Customer_Id
                WHERE CAST(ds.d_id AS CHAR) LIKE ?
                ORDER BY COALESCE(CAST(ds.d_id AS CHAR) = ?, 0) DESC, /* 料號ID完全相同優先 */
                         ds.d_id ASC
                LIMIT ".($LIMIT + 1)."
            ");
            $s3->execute(['%'.$term.'%', $term]);
            $rows = $s3->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) > $LIMIT) { $truncated = true; $rows = array_slice($rows, 0, $LIMIT); }
        }

        // 標記客戶是否相符，以及料號是否完全精確比對（非 LIKE）
        $exact_term = trim($_POST['term'] ?? '');
        foreach ($rows as &$r) {
            $r['client_match'] = (!empty($client) &&
                (!empty($r['customer_name']) && stripos($r['customer_name'], $client) !== false ||
                 !empty($r['customer_id'])   && stripos($r['customer_id'],   $client) !== false));
            // 只有 D_Setting_Id 完全等於搜尋詞才標記 exact_match（供前端顯示綠底＋「完全相同」標記）
            // 比對規則與上面 ORDER BY 的 SQL `=` 一致＝不分大小寫，否則 SQL 排在第一列、
            // 前端卻不標記，使用者看不出哪一筆才是完全相同的。
            $r['exact_match'] = (!empty($exact_term) && isset($r['display_id'])
                                 && strcasecmp(trim((string)$r['display_id']), $exact_term) === 0);
            // 料號不同、但圖號或品名完全相同（ORDER BY 第 2、3 順位）
            $r['exact_other'] = (!$r['exact_match'] && !empty($exact_term) && (
                (!empty($r['drawing_no']) && strcasecmp(trim((string)$r['drawing_no']), $exact_term) === 0) ||
                (!empty($r['spec_no'])    && strcasecmp(trim((string)$r['spec_no']),    $exact_term) === 0)
            ));
        }
        unset($r);
        echo json_encode(['success'=>true,'results'=>$rows,'truncated'=>$truncated,'limit'=>$LIMIT,'debug'=>[
            'term'=>$term, 'd_setting_id'=>$d_setting_id, 'rows_count'=>count($rows), 'truncated'=>$truncated
        ]]);
    } catch(PDOException $e){
        echo json_encode(['success'=>false,'message'=>$e->getMessage()]);
    }
    exit;
}

// ── 綁定料號設定到BOM（快速綁定套用）────────────────────────────────────────
else if (isset($_POST['action']) && $_POST['action'] === 'apply_dsetting_to_bom') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $bom          = trim($_POST['bom'] ?? '');
    $d_setting_id = trim($_POST['d_setting_id'] ?? '');
    $uid          = $_SESSION['id'] ?? 'system';
    if (empty($bom) || empty($d_setting_id)) {
        echo json_encode(['success'=>false,'message'=>'缺少必要參數']); exit;
    }
    try {
        // 取得 d_setting 資料
        $s = $db->prepare("SELECT ds.d_id, COALESCE(ds.D_Setting_Id, CAST(ds.d_id AS CHAR),'') AS display_id, COALESCE(ds.Customer_Id,'') AS customer_id, COALESCE(cl.customer,'') AS customer_name FROM d_setting ds LEFT JOIN customer_list cl ON cl.customer_id = ds.Customer_Id WHERE ds.d_id = ? LIMIT 1");
        $s->execute([$d_setting_id]);
        $ds = $s->fetch(PDO::FETCH_ASSOC);
        if (!$ds) { echo json_encode(['success'=>false,'message'=>'找不到料號設定 d_setting_id='.$d_setting_id]); exit; }
        // 更新 bom.d_setting_id 和 bom.d_id（顯示料號文字）及 bom.Client_Name (同步客戶)
        // 綁定當下就把 ERP 匯入帶進來的舊客戶名稱一起換掉，之後各頁讀哪一邊都一致；
        // **但主檔沒綁客戶時要保留原值**，不可以寫空字串把原本的名稱洗掉。
        if (trim((string)$ds['customer_name']) !== '') {
            $db->prepare("UPDATE bom SET d_setting_id=?, d_id=?, Client_Name=?, Modified_By=? WHERE bom=?")
               ->execute([$d_setting_id, $ds['display_id'], $ds['customer_name'], $uid, $bom]);
        } else {
            $db->prepare("UPDATE bom SET d_setting_id=?, d_id=?, Modified_By=? WHERE bom=?")
               ->execute([$d_setting_id, $ds['display_id'], $uid, $bom]);
        }
        echo json_encode(['success'=>true, 'display_id'=>$ds['display_id'], 'customer_id'=>$ds['customer_id'], 'customer_name'=>$ds['customer_name']]);
    } catch(PDOException $e) {
        echo json_encode(['success'=>false,'message'=>$e->getMessage()]);
    }
    exit;
}

// ── 新增/更新料號設定（modal_part_setting.php 攔截用）──
else if (isset($_POST['action']) && $_POST['action'] === 'save_part_info') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $d_id        = trim($_POST['d_id'] ?? '');
    $part_no     = trim($_POST['part_no'] ?? '');
    $type        = trim($_POST['type'] ?? 'N');
    $customer_id = trim($_POST['customer_id'] ?? '');
    $revision    = trim($_POST['revision'] ?? '');
    $issue_date  = trim($_POST['issue_date'] ?? '') ?: null;
    $remark      = trim($_POST['remark'] ?? '');
    $uid         = $_SESSION['id'] ?? 'system';
    if (empty($part_no)) { echo json_encode(['success'=>false,'message'=>'料號不可為空']); exit; }
    try {
        if (empty($d_id)) {
            $s = $db->prepare("INSERT INTO d_setting (D_Setting_Id,Type,Customer_Id,Revision,Issue_Date,Remark,Created_By,Modified_By) VALUES (?,?,?,?,?,?,?,?)");
            $s->execute([$part_no,$type,$customer_id?:null,$revision,$issue_date,$remark,$uid,$uid]);
            echo json_encode(['success'=>true,'message'=>'料號新增成功','new_d_id'=>$db->lastInsertId()]);
        } else {
            $s = $db->prepare("UPDATE d_setting SET D_Setting_Id=?,Type=?,Customer_Id=?,Revision=?,Issue_Date=?,Remark=?,Modified_By=? WHERE d_id=?");
            $s->execute([$part_no,$type,$customer_id?:null,$revision,$issue_date,$remark,$uid,$d_id]);
            echo json_encode(['success'=>true,'message'=>'料號更新成功']);
        }
    } catch(PDOException $e){ echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}
// ── 刪除料號設定（modal_part_setting.php 攔截用）──
else if (isset($_POST['action']) && $_POST['action'] === 'delete_part') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $d_id = trim($_POST['d_id'] ?? '');
    if (empty($d_id)) { echo json_encode(['success'=>false,'message'=>'缺少料號ID']); exit; }
    try {
        $db->prepare("DELETE FROM d_setting WHERE d_id=?")->execute([$d_id]);
        echo json_encode(['success'=>true,'message'=>'料號已刪除']);
    } catch(PDOException $e){ echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}
// ── 刪除 BOM ────────────────────────────────────────────────────────────────
// ── 取得所有製程分類 (process_type) ─────────────────────────────────────────
else if (isset($_POST['action']) && $_POST['action'] === 'get_process_types') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    try {
        $rows = $db->query("SELECT process_type_id, process_type FROM process_type ORDER BY process_type_id ASC")->fetchAll(PDO::FETCH_ASSOC);
        // 同時取出目前已儲存的設定
        $saved = $db->query("SELECT param_value FROM system_parameters WHERE param_group = 'OreadyReply_PM' AND param_key = 'pti_filter_buttons' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $savedVal = $saved ? json_decode($saved['param_value'], true) : null;
        echo json_encode(['success'=>true,'process_types'=>$rows,'saved'=>$savedVal]);
    } catch(PDOException $e) {
        echo json_encode(['success'=>false,'message'=>$e->getMessage()]);
    }
    exit;
}

// ── 儲存PTI篩選按鈕設定 ────────────────────────────────────────────────────
else if (isset($_POST['action']) && $_POST['action'] === 'save_pti_filter_setting') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $selected_json = trim($_POST['selected_json'] ?? '');
    if (empty($selected_json)) { echo json_encode(['success'=>false,'message'=>'缺少設定資料']); exit; }
    $decoded = json_decode($selected_json, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
        echo json_encode(['success'=>false,'message'=>'設定資料格式錯誤']); exit;
    }
    $uid = $_SESSION['id'] ?? 'system';
    try {
        $val = json_encode($decoded, JSON_UNESCAPED_UNICODE);
        $sql = "INSERT INTO system_parameters (param_group, param_key, param_value, description, updated_by, updated_at)
                VALUES ('OreadyReply_PM', 'pti_filter_buttons', :val, 'OreadyReply_ForPm_BaseOfTime.php 頁面 - PTI製程分類篩選按鈕顯示設定，儲存已選取的 process_type_id 清單', :uid, NOW())
                ON DUPLICATE KEY UPDATE param_value = :val2, updated_by = :uid2, updated_at = NOW()";
        $stmt = $db->prepare($sql);
        $stmt->execute([':val'=>$val,':val2'=>$val,':uid'=>$uid,':uid2'=>$uid]);
        echo json_encode(['success'=>true,'message'=>'PTI篩選設定已儲存']);
    } catch(PDOException $e) {
        echo json_encode(['success'=>false,'message'=>$e->getMessage()]);
    }
    exit;
}

// ── 取得製程類別對應製程設定 ─────────────────────────────────
else if (isset($_POST['action']) && $_POST['action'] === 'get_process_type_map') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    try {
        $types     = $db->query("SELECT process_type_id, process_type FROM process_type ORDER BY process_type_id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $processes = $db->query("SELECT ProcessNo AS process_no_id, ProcessName FROM process_no ORDER BY ProcessNo ASC")->fetchAll(PDO::FETCH_ASSOC);
        // 若對應表不存在則回傳空陣列
        try {
            $maps = $db->query("SELECT process_type_id, process_no_id FROM process_type_process_map ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
        } catch(PDOException $e2) {
            $maps = [];
        }
        echo json_encode(['success'=>true,'types'=>$types,'processes'=>$processes,'maps'=>$maps]);
    } catch(PDOException $e) {
        echo json_encode(['success'=>false,'message'=>$e->getMessage()]);
    }
    exit;
}

// ── 儲存製程類別對應製程設定 ─────────────────────────────────
else if (isset($_POST['action']) && $_POST['action'] === 'save_process_type_map') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $uid     = $_SESSION['id'] ?? null;
    $decoded = json_decode(trim($_POST['map_json'] ?? ''), true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
        echo json_encode(['success'=>false,'message'=>'格式錯誤']); exit;
    }
    try {
        $db->beginTransaction();
        $db->exec("DELETE FROM process_type_process_map");
        $ins = $db->prepare("INSERT INTO process_type_process_map (process_type_id, process_no_id, sort_order, updated_by) VALUES (?,?,?,?)");
        foreach ($decoded as $i => $row) {
            $ptId = (int)($row['process_type_id'] ?? 0);
            $pnId = (int)($row['process_no_id']   ?? 0);
            if ($ptId && $pnId) $ins->execute([$ptId, $pnId, $i, $uid]);
        }
        $db->commit();
        echo json_encode(['success'=>true]);
    } catch(PDOException $e) {
        if ($db->inTransaction()) $db->rollBack();
        echo json_encode(['success'=>false,'message'=>$e->getMessage()]);
    }
    exit;
}

else if (isset($_POST['action']) && in_array($_POST['action'], ['delete_bom','delete_bom_check'], true)) {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $bom = trim($_POST['bom'] ?? '');
    $uid = $_SESSION['id'] ?? 'system';
    if (empty($bom)) { echo json_encode(['success'=>false,'message'=>'缺少BOM']); exit; }
    // ── 刪除前盤點相關資料 ──
    // block：已有業務紀錄指向這張 BOM（出貨／異常單／矯正單／對帳／詢價／庫存／包裝檢驗／檢驗單／專案），
    //        直接刪會留下指向不存在 BOM 的孤兒資料 → 一律擋下，請先處理。
    // clean：只依附在這張 BOM 製程上的衍生資料（排程、包裝順序、事件、拆批…）→ 隨 BOM 一併清除。
    // keep ：移轉憑單、操作紀錄、修改發單數紀錄屬於歷史／會計憑證，保留不刪。
    $fidSub = "(SELECT bom_ing_fid FROM bom_ing WHERE bom = ?)";
    $blockDefs = [
        '出貨分配（出貨單綁定此 BOM）' => ["SELECT COUNT(*) FROM is_bom_map WHERE bom = ?", 'bom'],
        '品質異常處理單'               => ["SELECT COUNT(*) FROM qa_abnormal_bom WHERE bom_no = ?", 'bom'],
        '異常矯正處理單'               => ["SELECT COUNT(*) FROM car_order WHERE status<>'stopped' AND bom_no = ?", 'bom'],
        '對帳底稿'                     => ["SELECT COUNT(*) FROM acc_recon_line WHERE bom = ?", 'bom'],
        '詢價單／詢價群組項目'         => ["SELECT (SELECT COUNT(*) FROM inq_doc_item WHERE bom = ?) + (SELECT COUNT(*) FROM inq_group_item WHERE bom = ?)", 'bom2'],
        '庫存異動／庫存品參照'         => ["SELECT (SELECT COUNT(*) FROM stock_transactions WHERE bom_ref = ?) + (SELECT COUNT(*) FROM stock_items WHERE bom_ref = ?)", 'bom2'],
        '包裝檢驗紀錄'                 => ["SELECT COUNT(*) FROM qc_packing_inspection WHERE bom = ?", 'bom'],
        '線上檢驗單'                   => ["SELECT COUNT(*) FROM qc_check_form WHERE bom_ing_fid IN $fidSub", 'bom'],
        '進料檢驗批'                   => ["SELECT COUNT(*) FROM qc_incoming_batch WHERE bom_ing_fid IN $fidSub", 'bom'],
        '專案管理排程'                 => ["SELECT COUNT(*) FROM project_process WHERE bom = ?", 'bom'],
    ];
    $cleanDefs = [
        '生管排程'         => ["SELECT COUNT(*) FROM pm_process_schedule WHERE bom_ing_fid IN $fidSub", "DELETE FROM pm_process_schedule WHERE bom_ing_fid IN $fidSub"],
        '包裝優先順序'     => ["SELECT COUNT(*) FROM pm_packing_priority WHERE bom_ing_fid IN $fidSub", "DELETE FROM pm_packing_priority WHERE bom_ing_fid IN $fidSub"],
        '機台異常紀錄'     => ["SELECT COUNT(*) FROM pm_machine_abnormal WHERE bom_ing_fid IN $fidSub", "DELETE FROM pm_machine_abnormal WHERE bom_ing_fid IN $fidSub"],
        '製程事件'         => ["SELECT COUNT(*) FROM bom_ing_event WHERE bom_ing_fid IN $fidSub", "DELETE FROM bom_ing_event WHERE bom_ing_fid IN $fidSub"],
        '外包發單批次'     => ["SELECT COUNT(*) FROM bom_ing_outsource_batch WHERE bom_ing_fid IN $fidSub", "DELETE FROM bom_ing_outsource_batch WHERE bom_ing_fid IN $fidSub"],
        '外包回廠紀錄'     => ["SELECT COUNT(*) FROM bom_ing_outsource_return WHERE bom_ing_fid IN $fidSub", "DELETE FROM bom_ing_outsource_return WHERE bom_ing_fid IN $fidSub"],
        '製程拆批'         => ["SELECT COUNT(*) FROM bom_ing_split WHERE bom_ing_fid IN $fidSub", "DELETE FROM bom_ing_split WHERE bom_ing_fid IN $fidSub"],
        '製程狀態'         => ["SELECT COUNT(*) FROM bom_ing_state WHERE bom_ing_fid IN $fidSub", "DELETE FROM bom_ing_state WHERE bom_ing_fid IN $fidSub"],
        '成本快取'         => ["SELECT COUNT(*) FROM bom_cost_cache WHERE bom = ?", "DELETE FROM bom_cost_cache WHERE bom = ?"],
        '提醒狀態'         => ["SELECT COUNT(*) FROM qab_pm_suggest_state WHERE bom_ing_fid IN $fidSub", "DELETE FROM qab_pm_suggest_state WHERE bom_ing_fid IN $fidSub"],
    ];
    $argsOf = function($kind, $sql) use ($bom) {
        return array_fill(0, substr_count($sql, '?'), $bom);
    };
    $block = []; $clean = []; $cleanRun = [];
    foreach ($blockDefs as $label => $d) {
        try { $st = $db->prepare($d[0]); $st->execute($argsOf($d[1], $d[0])); $n = (int)$st->fetchColumn(); if ($n > 0) $block[$label] = $n; } catch (Throwable $e) { error_log('delete_bom block '.$label.': '.$e->getMessage()); }
    }
    foreach ($cleanDefs as $label => $d) {
        try { $st = $db->prepare($d[0]); $st->execute($argsOf('', $d[0])); $n = (int)$st->fetchColumn(); $cleanRun[] = $label; if ($n > 0) $clean[$label] = $n; } catch (Throwable $e) { error_log('delete_bom clean '.$label.': '.$e->getMessage()); }
    }
    if ($_POST['action'] === 'delete_bom_check') {
        echo json_encode(['success'=>true,'block'=>$block,'clean'=>$clean]);
        exit;
    }
    if ($block) {
        $parts = [];
        foreach ($block as $k => $n) $parts[] = $k . ' ' . $n . ' 筆';
        echo json_encode(['success'=>false,'block'=>$block,'message'=>'此 BOM 仍有相關資料，無法刪除：' . implode('、', $parts) . '。請先處理或解除後再刪除。']);
        exit;
    }
    try {
        $db->beginTransaction();
        // 0. 衍生資料（必須在 bom_ing 刪除之前，才查得到 bom_ing_fid）
        foreach ($cleanRun as $label) {
            $d = $cleanDefs[$label];
            $db->prepare($d[1])->execute($argsOf('', $d[1]));
        }
        // 1. 刪除 pm_process_daily_ng（若有）
        $db->prepare("DELETE pdn FROM pm_process_daily_ng pdn
            JOIN pm_process_daily_report pdr ON pdn.report_id = pdr.report_id
            JOIN bom_ing bi ON pdr.bom_ing_fid = bi.bom_ing_fid
            WHERE bi.bom = ?")->execute([$bom]);
        // 2. 刪除 pm_process_daily_report（若有）
        $db->prepare("DELETE pdr FROM pm_process_daily_report pdr
            JOIN bom_ing bi ON pdr.bom_ing_fid = bi.bom_ing_fid
            WHERE bi.bom = ?")->execute([$bom]);
        // 3. 刪除 QC_check 相關
        $db->prepare("DELETE qc FROM QC_check qc
            JOIN bom_ing bi ON qc.bom_ing_fid_ref = bi.bom_ing_fid
            WHERE bi.bom = ?")->execute([$bom]);
        // 4. 刪除 bom_ing
        $db->prepare("DELETE FROM bom_ing WHERE bom = ?")->execute([$bom]);
        // 4.5 刪除 bom_order_process_map
        $db->prepare("DELETE FROM bom_order_process_map WHERE bom = ?")->execute([$bom]);
        // 5. 刪除 bom 主檔
        $stmt = $db->prepare("DELETE FROM bom WHERE bom = ?");
        $stmt->execute([$bom]);
        if ($stmt->rowCount() === 0) {
            $db->rollBack();
            echo json_encode(['success'=>false,'message'=>'找不到此 BOM，刪除失敗']);
            exit;
        }
        $db->commit();
        echo json_encode(['success'=>true,'message'=>'BOM 及相關資料已刪除']);
    } catch(PDOException $e){
        if ($db->inTransaction()) $db->rollBack();
        echo json_encode(['success'=>false,'message'=>$e->getMessage()]);
    }
    exit;
}

else if (isset($_POST['action']) && $_POST['action'] === 'delete_bom_ing') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $bom_ing_fid = trim($_POST['bom_ing_fid'] ?? '');
    if (empty($bom_ing_fid)) { echo json_encode(['success'=>false,'message'=>'缺少 bom_ing_fid']); exit; }
    try {
        $info = $db->prepare("SELECT bom FROM bom_ing WHERE bom_ing_fid = ?");
        $info->execute([$bom_ing_fid]);
        $row_info = $info->fetch(PDO::FETCH_ASSOC);
        if (!$row_info) { echo json_encode(['success'=>false,'message'=>'找不到此製程項目']); exit; }
        $cnt = $db->prepare("SELECT COUNT(*) FROM bom_ing WHERE bom = ?");
        $cnt->execute([$row_info['bom']]);
        if ((int)$cnt->fetchColumn() <= 1) { echo json_encode(['success'=>false,'message'=>'無法刪除 BOM 的最後一個製程']); exit; }
        $db->beginTransaction();
        $del = $db->prepare("DELETE FROM bom_ing WHERE bom_ing_fid = ?");
        $del->execute([$bom_ing_fid]);
        if ($del->rowCount() === 0) { $db->rollBack(); echo json_encode(['success'=>false,'message'=>'刪除失敗，找不到該製程']); exit; }
        $db->commit();
        echo json_encode(['success'=>true,'message'=>'製程項目已刪除']);
    } catch(PDOException $e) {
        if ($db->inTransaction()) $db->rollBack();
        echo json_encode(['success'=>false,'message'=>$e->getMessage()]);
    }
    exit;
}

// ══════════════════════════════════════════════════════════════
// 批次拆分：取得 BOM 各製程批次狀態
// ══════════════════════════════════════════════════════════════
else if (isset($_POST['action']) && $_POST['action'] === 'get_batch_status') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $bom_val = trim($_POST['bom'] ?? '');
    if (empty($bom_val)) { echo json_encode(['success'=>false,'message'=>'缺少 bom']); exit; }
    try {
        // 所有 bom_ing 含批次欄位
        $stmt = $db->prepare("
            SELECT bi.bom_ing_fid, bi.bom_sn, bi.process_no, bi.batch_label,
                   bi.sqty, bi.maker_id_no, bi.maker_id, bi.processing_state,
                   bi.is_consumed, bi.outsource_date, bi.return_date, bi.qc_check, bi.ps,
                   pn.ProcessName
            FROM bom_ing bi
            LEFT JOIN process_no pn ON bi.process_no = pn.ProcessNo
            WHERE bi.bom = ?
            ORDER BY CAST(bi.bom_sn AS UNSIGNED) ASC,
                     COALESCE(bi.batch_label,'~') ASC,
                     bi.bom_ing_fid ASC
        ");
        $stmt->execute([$bom_val]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // lineage 事件
        $stmt_ev = $db->prepare("
            SELECT e.event_id, e.bom_ing_fid AS from_fid,
                   e.related_bom_ing_fid AS to_fid,
                   e.affected_qty AS transfer_qty, e.event_type
            FROM bom_ing_event e
            INNER JOIN bom_ing bi ON bi.bom_ing_fid = e.bom_ing_fid
            WHERE bi.bom = ?
            ORDER BY e.event_id ASC
        ");
        $stmt_ev->execute([$bom_val]);
        $events = $stmt_ev->fetchAll(PDO::FETCH_ASSOC);

        // BOM 總數
        $stmt_sq = $db->prepare("SELECT sqty FROM bom WHERE bom=?");
        $stmt_sq->execute([$bom_val]);
        $bom_sqty = (int)($stmt_sq->fetchColumn() ?: 0);

        // 按 bom_sn 分組
        $groups = [];
        foreach ($rows as $r) {
            $sn = (int)$r['bom_sn'];
            if (!isset($groups[$sn])) $groups[$sn] = [];
            $groups[$sn][] = $r;
        }
        ksort($groups);

        // 廠商清單（供前端搜尋）
        $makers = $db->query("SELECT maker_id_no, maker_id FROM maker_list WHERE maker_id_no IS NOT NULL ORDER BY maker_id ASC")->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'success'  => true,
            'bom_sqty' => $bom_sqty,
            'groups'   => $groups,
            'events'   => $events,
            'makers'   => $makers,
        ]);
    } catch (PDOException $e) {
        echo json_encode(['success'=>false,'message'=>$e->getMessage()]);
    }
    exit;
}

// ══════════════════════════════════════════════════════════════
// 批次拆分：執行批次操作（拆分 / 合併 / 繼續）
// ══════════════════════════════════════════════════════════════
else if (isset($_POST['action']) && $_POST['action'] === 'do_batch_operation') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }

    $bom_val = trim($_POST['bom']    ?? '');
    $bom_sn  = (int)($_POST['bom_sn'] ?? 0);
    $uid     = $_SESSION['id'] ?? 'system';
    // targets: [{qty, maker_id_no, maker_id, note, sources:[{from_fid, transfer_qty}]}]
    $targets = json_decode($_POST['targets'] ?? '[]', true) ?: [];

    if (empty($bom_val) || $bom_sn <= 0 || empty($targets)) {
        echo json_encode(['success'=>false,'message'=>'缺少必要參數']); exit;
    }
    try {
        $db->beginTransaction();

        // 取本 bom_sn 現有未消耗的模板（取 process_no / processing_sequence）
        $stmt_tpl = $db->prepare("
            SELECT * FROM bom_ing
            WHERE bom=? AND bom_sn=? AND is_consumed=0
            ORDER BY bom_ing_fid ASC
        ");
        $stmt_tpl->execute([$bom_val, $bom_sn]);
        $templates = $stmt_tpl->fetchAll(PDO::FETCH_ASSOC);
        if (empty($templates)) {
            $db->rollBack();
            echo json_encode(['success'=>false,'message'=>'找不到此製程序號的未消耗記錄']); exit;
        }
        // 限制：Q 狀態且 QC 尚未完成的批次不允許執行拆分/合併操作
        foreach ($templates as $tpl) {
            if (($tpl['processing_state'] ?? '') === 'Q' && empty($tpl['qc_completed'])) {
                $db->rollBack();
                $lbl = !empty($tpl['batch_label']) ? '批次 '.$tpl['batch_label'] : '此製程';
                echo json_encode(['success'=>false,'message'=>$lbl.' 正在 QC 待驗中（尚未完成 QC 檢驗），無法執行批次操作。請先完成 QC 驗收後再試。']); exit;
            }
        }
        $process_no     = $templates[0]['process_no'];
        $processing_seq = $templates[0]['processing_sequence'];

        // 驗證：各來源分配總量 = 來源批次實際數量
        $source_totals = [];
        foreach ($targets as $t) {
            foreach (($t['sources'] ?? []) as $s) {
                $fid = (int)$s['from_fid'];
                $source_totals[$fid] = ($source_totals[$fid] ?? 0) + (int)$s['transfer_qty'];
            }
        }
        if (!empty($source_totals)) {
            $fids = array_keys($source_totals);
            $ph   = implode(',', array_fill(0, count($fids), '?'));
            $stmt_src = $db->prepare("SELECT bom_ing_fid, sqty, processing_state, qc_completed, batch_label FROM bom_ing WHERE bom_ing_fid IN ($ph) AND is_consumed=0");
            $stmt_src->execute($fids);
            $src_rows_full = $stmt_src->fetchAll(PDO::FETCH_ASSOC);
            $src_rows = array_column($src_rows_full, 'sqty', 'bom_ing_fid');
            foreach ($src_rows_full as $src) {
                if (($src['processing_state'] ?? '') === 'Q' && empty($src['qc_completed'])) {
                    $db->rollBack();
                    $lbl = !empty($src['batch_label']) ? '來源批次 '.$src['batch_label'] : '來源批次';
                    echo json_encode(['success'=>false,'message'=>$lbl.' 正在 QC 待驗中（尚未完成 QC 檢驗），無法作為來源執行批次操作。']); exit;
                }
            }
            foreach ($source_totals as $fid => $alloc) {
                $actual = (int)($src_rows[$fid] ?? 0);
                if ($actual === 0) {
                    $db->rollBack();
                    echo json_encode(['success'=>false,'message'=>"來源批次 fid={$fid} 不存在或已消耗"]); exit;
                }
                if ($alloc !== $actual) {
                    $db->rollBack();
                    echo json_encode(['success'=>false,'message'=>"來源批次 fid={$fid}：已分配 {$alloc}，但批次數量為 {$actual}，請確認總量一致"]); exit;
                }
            }
        }

        // 標記所有模板為已消耗
        foreach ($templates as $tpl) {
            $db->prepare("UPDATE bom_ing SET is_consumed=1, Modified_By=?, Modified_At=NOW() WHERE bom_ing_fid=?")
               ->execute([$uid, $tpl['bom_ing_fid']]);
        }
        // 若有來源批次（跨 bom_sn），也標記為已消耗
        foreach (array_keys($source_totals) as $fid) {
            $db->prepare("UPDATE bom_ing SET is_consumed=1, Modified_By=?, Modified_At=NOW() WHERE bom_ing_fid=?")
               ->execute([$uid, $fid]);
        }

        // 建立新批次 bom_ing
        $labels  = array_merge(range('A','Z'), ['AA','AB','AC','AD','AE','AF']);
        $new_fids = [];
        $ins = $db->prepare("INSERT INTO bom_ing
            (bom_ing_id, bom, process_no, bom_sn, processing_sequence, sqty,
             processing_state, maker_id_no, maker_id, batch_label, is_consumed, ps, Created_By, Modified_By)
            VALUES (?, ?, ?, ?, ?, ?, 'N', ?, ?, ?, 0, ?, ?, ?)");

        foreach ($targets as $idx => $t) {
            $label  = $labels[$idx] ?? ('X'.$idx);
            $qty    = (int)$t['qty'];
            $mkr_no = $t['maker_id_no'] ?: null;
            $mkr_id = $t['maker_id']    ?: null;
            $note   = $t['note']        ?: null;
            $iid    = substr($bom_val,-9).'-'.$process_no.'-'.$bom_sn.'-'.$qty.'-'.$label;
            $ins->execute([$iid, $bom_val, $process_no, $bom_sn, $processing_seq,
                           $qty, $mkr_no, $mkr_id, $label, $note, $uid, $uid]);
            $new_fids[$idx] = (int)$db->lastInsertId();
        }

        // 寫入 bom_ing_event lineage
        $ins_ev = $db->prepare("INSERT INTO bom_ing_event
            (bom_ing_fid, related_bom_ing_fid, event_type, affected_qty, target_maker_id, event_note, Created_By)
            VALUES (?, ?, ?, ?, ?, ?, ?)");

        foreach ($targets as $idx => $t) {
            $to_fid   = $new_fids[$idx];
            $n_src    = count($t['sources'] ?? []);
            foreach (($t['sources'] ?? []) as $s) {
                $from_fid = (int)$s['from_fid'];
                $qty      = (int)$s['transfer_qty'];
                // 計算此來源派給幾個目標
                $n_targets_for_src = 0;
                foreach ($targets as $t2) {
                    foreach (($t2['sources'] ?? []) as $s2) {
                        if ((int)$s2['from_fid'] === $from_fid) $n_targets_for_src++;
                    }
                }
                if ($n_src > 1)             $type = 'merge';
                elseif ($n_targets_for_src > 1) $type = 'split';
                else                         $type = 'continue';

                $ins_ev->execute([$from_fid, $to_fid, $type, $qty, $t['maker_id'] ?: null, $t['note'] ?: null, $uid]);
            }
        }

        $db->commit();
        echo json_encode(['success'=>true, 'message'=>'批次設定完成', 'new_fids'=>array_values($new_fids)]);
    } catch (PDOException $e) {
        if ($db->inTransaction()) $db->rollBack();
        echo json_encode(['success'=>false,'message'=>$e->getMessage()]);
    }
    exit;
}

// ══════════════════════════════════════════════════════════════
// 方案一：取得 BOM 所有製程歷史工時加總（緩衝比計算用）
// ══════════════════════════════════════════════════════════════
else if (isset($_POST['action']) && $_POST['action'] === 'get_bom_buffer_worktime') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $bom_val = trim($_POST['bom'] ?? '');
    if (empty($bom_val)) { echo json_encode(['success'=>false,'message'=>'缺少 bom']); exit; }
    try {
        $stmt_procs = $db->prepare("
            SELECT bi.bom_sn, bi.process_no, bi.processing_state,
                   pn.process_type_id, pn.ProcessName,
                   b.d_setting_id, ml.maker_id, ml.internal
            FROM bom_ing bi
            JOIN bom b ON bi.bom = b.bom
            LEFT JOIN process_no pn ON bi.process_no = pn.ProcessNo
            LEFT JOIN maker_list ml ON bi.maker_id_no = ml.maker_id_no
            WHERE bi.bom = ? ORDER BY bi.bom_sn ASC
        ");
        $stmt_procs->execute([$bom_val]);
        $procs = $stmt_procs->fetchAll(PDO::FETCH_ASSOC);
        if (empty($procs)) { echo json_encode(['success'=>false,'message'=>'找不到製程資料']); exit; }
        $d_setting_id = $procs[0]['d_setting_id'] ?? null;
        $avg_cache = [];
        if ($d_setting_id) {
            $stmt_avg = $db->prepare("SELECT process_type_id, avg_min_per_pc, sample_count FROM kpi_avg_time_cache WHERE d_setting_id = ?");
            $stmt_avg->execute([$d_setting_id]);
            foreach ($stmt_avg->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $avg_cache[$row['process_type_id']] = $row;
            }
        }
        $std_cache = [];
        $stmt_std = $db->query("
            SELECT kstd.group_id, kstd.base_time_sec, pn.process_type_id
            FROM kpi_std_time_default kstd
            JOIN kpi_process_group_map kpgm ON kstd.group_id = kpgm.group_id
            JOIN process_no pn ON kpgm.process_no = pn.ProcessNo
        ");
        foreach ($stmt_std->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $pt = $row['process_type_id'];
            if (!isset($std_cache[$pt]) || $row['base_time_sec'] > $std_cache[$pt]) {
                $std_cache[$pt] = (float)$row['base_time_sec'];
            }
        }
        $setting_process_days = 3;
        $sp = $db->query("SELECT param_value FROM system_parameters WHERE param_group='BOM_SETTING' AND param_key='process_day' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($sp) {
            $spv = json_decode($sp['param_value'], true);
            $setting_process_days = floatval($spv['day'] ?? $spv['days'] ?? $spv['process'] ?? 3);
        }
        $MINUTES_PER_DAY = 480;
        $process_list = [];
        $total_opt = $total_norm = $total_pess = 0;
        $completed_states = ['E', '1'];
        $fallback_used = false;
        foreach ($procs as $p) {
            $pt_id = $p['process_type_id'];
            $is_done = in_array($p['processing_state'], $completed_states);
            $is_outsource = (isset($p['internal']) && $p['internal'] != 1);
            $days_norm = null; $source = '';
            if ($pt_id && isset($avg_cache[$pt_id]) && $avg_cache[$pt_id]['sample_count'] >= 3) {
                $days_norm = floatval($avg_cache[$pt_id]['avg_min_per_pc']) / $MINUTES_PER_DAY;
                $source = 'history';
            } elseif ($pt_id && isset($std_cache[$pt_id])) {
                $days_norm = ($std_cache[$pt_id] / 60) / $MINUTES_PER_DAY;
                $source = 'std_default'; $fallback_used = true;
            } else {
                $days_norm = $setting_process_days;
                $source = 'setting_days'; $fallback_used = true;
            }
            $days_opt  = round($days_norm * 0.8, 1);
            $days_pess = round($days_norm * 1.5, 1);
            $days_norm = round($days_norm, 1);
            $process_list[] = [
                'bom_sn'=>$p['bom_sn'], 'ProcessName'=>$p['ProcessName']??'(未知)',
                'is_outsource'=>$is_outsource, 'is_done'=>$is_done,
                'days_optimistic'=>$days_opt, 'days_normal'=>$days_norm,
                'days_pessimistic'=>$days_pess, 'source'=>$source,
                'sample_count'=>($source==='history')?$avg_cache[$pt_id]['sample_count']:0,
            ];
            if (!$is_done) { $total_opt += $days_opt; $total_norm += $days_norm; $total_pess += $days_pess; }
        }
        echo json_encode([
            'success'=>true, 'bom'=>$bom_val, 'process_list'=>$process_list,
            'total_remain_optimistic'=>round($total_opt,1),
            'total_remain_normal'=>round($total_norm,1),
            'total_remain_pessimistic'=>round($total_pess,1),
            'total_process_count'=>count($procs),
            'fallback_used'=>$fallback_used,
        ]);
    } catch (PDOException $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ══════════════════════════════════════════════════════════════
// 方案二：BOM 衝擊評分
// ══════════════════════════════════════════════════════════════
else if (isset($_POST['action']) && $_POST['action'] === 'get_bom_impact_score') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $bom_val    = trim($_POST['bom'] ?? '');
    $proc_count = intval($_POST['process_count'] ?? 0);
    if (empty($bom_val)) { echo json_encode(['success'=>false,'message'=>'缺少 bom']); exit; }
    try {
        // 1. 從 bom 取得 d_setting_id（不信任前端傳入）
        $b_row = $db->prepare("SELECT d_setting_id FROM bom WHERE bom = ? LIMIT 1");
        $b_row->execute([$bom_val]);
        $b_data = $b_row->fetch(PDO::FETCH_ASSOC);
        $d_setting_id = $b_data ? intval($b_data['d_setting_id']) : 0;

        // 2. 讀取例外內製製程設定
        $exception_pt_row = $db->query("SELECT param_value FROM system_parameters WHERE param_group='BOM_SETTING' AND param_key='internal_process_types' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $exception_pt_ids = [];
        if ($exception_pt_row && !empty($exception_pt_row['param_value'])) {
            $decoded_ep = json_decode($exception_pt_row['param_value'], true);
            if (is_array($decoded_ep)) $exception_pt_ids = array_map('intval', $decoded_ep);
        }

        // 3. 取所有製程
        $stmt_all = $db->prepare("
            SELECT bi.bom_ing_fid, bi.process_no, bi.maker_id_no,
                   ml.internal, pn.process_type_id
            FROM bom_ing bi
            LEFT JOIN maker_list ml ON bi.maker_id_no = ml.maker_id_no
            LEFT JOIN process_no pn ON bi.process_no = pn.ProcessNo
            WHERE bi.bom = ?
        ");
        $stmt_all->execute([$bom_val]);
        $all_procs = $stmt_all->fetchAll(PDO::FETCH_ASSOC);
        $total = count($all_procs);
        $outsource_count = 0; $pt_ids = [];
        foreach ($all_procs as $p) {
            $is_internal_maker   = isset($p['internal']) && $p['internal'] == 1;
            $is_exception_proc   = $p['process_type_id'] && in_array((int)$p['process_type_id'], $exception_pt_ids);
            $is_internal = $is_internal_maker || $is_exception_proc;
            if (!$is_internal) $outsource_count++;
            if ($p['process_type_id']) $pt_ids[] = $p['process_type_id'];
        }
        $outsource_pct = $total > 0 ? round($outsource_count / $total * 100) : 0;

        // 4. 產能排擠：機台有指派用機台，沒指派用製程類型
        //    排除已結案 BOM(bom.processing_state='1') 及當前 BOM 本身
        $queue_detail = [];
        $max_queue = 0;

        // 先取此 BOM 廠內製程的機台 ID 和 process_type_id
        $my_machines = [];
        $my_pt_ids_internal = [];
        foreach ($all_procs as $p) {
            $is_internal_m = isset($p['internal']) && $p['internal'] == 1;
            $is_exception_p = $p['process_type_id'] && in_array((int)$p['process_type_id'], $exception_pt_ids);
            if ($is_internal_m || $is_exception_p) {
                if (!empty($p['machine_id'])) $my_machines[] = (int)$p['machine_id'];
                if (!empty($p['process_type_id'])) $my_pt_ids_internal[] = (int)$p['process_type_id'];
            }
        }
        $my_machines    = array_unique($my_machines);
        $my_pt_ids_internal = array_unique($my_pt_ids_internal);

        // A. 機台有指派：按機台統計
        if (!empty($my_machines)) {
            $ph_m = implode(',', array_fill(0, count($my_machines), '?'));
            $stmt_qm = $db->prepare("
                SELECT bi2.machine_id, COUNT(DISTINCT bi2.bom) AS queue_count
                FROM bom_ing bi2
                JOIN bom b2 ON bi2.bom = b2.bom
                WHERE bi2.processing_state = 'ing'
                  AND bi2.return_date IS NULL
                  AND b2.processing_state IS NULL
                  AND bi2.bom <> ?
                  AND bi2.machine_id IN ($ph_m)
                GROUP BY bi2.machine_id
            ");
            $stmt_qm->execute(array_merge([$bom_val], $my_machines));
            foreach ($stmt_qm->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $queue_detail[] = [
                    'type' => 'machine',
                    'machine_id'  => (int)$r['machine_id'],
                    'queue_count' => (int)$r['queue_count'],
                ];
                $max_queue = max($max_queue, (int)$r['queue_count']);
            }
        }

        // B. 機台未指派：按製程類型統計（排除已用機台對應的製程）
        $pt_ids_no_machine = array_unique(array_filter($my_pt_ids_internal, function($pt) use ($all_procs, $my_machines) {
            foreach ($all_procs as $p) {
                if ((int)($p['process_type_id'] ?? 0) === $pt && !empty($p['machine_id'])) return false;
            }
            return true;
        }));
        if (!empty($pt_ids_no_machine)) {
            $ph_pt = implode(',', array_fill(0, count($pt_ids_no_machine), '?'));
            $stmt_qpt = $db->prepare("
                SELECT pn2.process_type_id, COUNT(DISTINCT bi2.bom) AS queue_count
                FROM bom_ing bi2
                JOIN bom b2 ON bi2.bom = b2.bom
                JOIN process_no pn2 ON bi2.process_no = pn2.ProcessNo
                WHERE bi2.processing_state = 'ing'
                  AND bi2.return_date IS NULL
                  AND b2.processing_state IS NULL
                  AND bi2.bom <> ?
                  AND bi2.machine_id IS NULL
                  AND pn2.process_type_id IN ($ph_pt)
                GROUP BY pn2.process_type_id
            ");
            $stmt_qpt->execute(array_merge([$bom_val], $pt_ids_no_machine));
            foreach ($stmt_qpt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $queue_detail[] = [
                    'type' => 'process_type',
                    'process_type_id' => (int)$r['process_type_id'],
                    'queue_count'     => (int)$r['queue_count'],
                ];
                $max_queue = max($max_queue, (int)$r['queue_count']);
            }
        }
        usort($queue_detail, fn($a,$b) => $b['queue_count'] - $a['queue_count']);

        // 5. 瓶頸製程佔比
        $bottleneck_count = 0;
        if ($d_setting_id && !empty($pt_ids)) {
            $unique_pt = array_unique($pt_ids);
            $ph = implode(',', array_fill(0, count($unique_pt), '?'));
            $stmt_p75 = $db->prepare("SELECT process_type_id, AVG(avg_min_per_pc) as avg_val, STDDEV(avg_min_per_pc) as std_val FROM kpi_avg_time_cache WHERE process_type_id IN ($ph) GROUP BY process_type_id");
            $stmt_p75->execute($unique_pt);
            $p75_map = [];
            foreach ($stmt_p75->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $p75_map[$r['process_type_id']] = floatval($r['avg_val']) + 0.675 * floatval($r['std_val']);
            }
            $stmt_this = $db->prepare("SELECT process_type_id, avg_min_per_pc FROM kpi_avg_time_cache WHERE d_setting_id = ? AND process_type_id IN ($ph)");
            $stmt_this->execute(array_merge([$d_setting_id], $unique_pt));
            $this_cache = [];
            foreach ($stmt_this->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $this_cache[$r['process_type_id']] = floatval($r['avg_min_per_pc']);
            }
            foreach ($all_procs as $p) {
                $pt = $p['process_type_id'];
                if ($pt && isset($this_cache[$pt]) && isset($p75_map[$pt]) && $this_cache[$pt] > $p75_map[$pt]) $bottleneck_count++;
            }
        }
        $bottleneck_pct = $total > 0 ? round($bottleneck_count / $total * 100) : 0;

        // 6. 歷史完工中位數
        $hist_days_median = null; $hist_sample = 0;
        if ($d_setting_id) {
            $proc_min = max(1, $proc_count - 2); $proc_max = $proc_count + 2;
            $stmt_hist = $db->prepare("
                SELECT b.bom, DATEDIFF(b.Modified_At, ot.Order_date) AS lead_days, COUNT(bi2.bom_ing_fid) AS proc_n
                FROM bom b
                JOIN bom_order_process_map bopm ON bopm.bom = b.bom
                JOIN order_track ot ON ot.Order_id = bopm.order_id
                JOIN bom_ing bi2 ON bi2.bom = b.bom
                WHERE b.d_setting_id = ? AND b.processing_state = '1' AND b.bom <> ?
                GROUP BY b.bom, ot.Order_date, b.Modified_At
                HAVING proc_n BETWEEN ? AND ?
                ORDER BY b.Modified_At DESC LIMIT 20
            ");
            $stmt_hist->execute([$d_setting_id, $bom_val, $proc_min, $proc_max]);
            $hist_rows = $stmt_hist->fetchAll(PDO::FETCH_ASSOC);
            $hist_sample = count($hist_rows);
            if ($hist_sample > 0) {
                $days_arr = array_map(fn($r) => max(0, (int)$r['lead_days']), $hist_rows);
                sort($days_arr);
                $mid = floor($hist_sample / 2);
                $hist_days_median = ($hist_sample % 2 === 0) ? round(($days_arr[$mid-1]+$days_arr[$mid])/2) : $days_arr[$mid];
            }
        }

        // 7. 風險評分
        $risk_score = 0;
        if ($outsource_pct >= 60) $risk_score += 3; elseif ($outsource_pct >= 40) $risk_score += 2; elseif ($outsource_pct >= 20) $risk_score += 1;
        if ($bottleneck_pct >= 30) $risk_score += 3; elseif ($bottleneck_pct >= 15) $risk_score += 2; elseif ($bottleneck_pct > 0) $risk_score += 1;
        if ($max_queue >= 5) $risk_score += 2; elseif ($max_queue >= 3) $risk_score += 1;
        $score_level = $risk_score >= 5 ? 'high' : ($risk_score >= 2 ? 'medium' : 'low');

        echo json_encode([
            'success'=>true, 'outsource_pct'=>$outsource_pct, 'bottleneck_pct'=>$bottleneck_pct,
            'hist_days_median'=>$hist_days_median, 'hist_sample'=>$hist_sample,
            'risk_score'=>$risk_score, 'score_level'=>$score_level,
            'max_queue'=>$max_queue, 'queue_detail'=>$queue_detail,
            'exception_pt_ids'=>$exception_pt_ids,
        ]);
    } catch (PDOException $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ══════════════════════════════════════════════════════════════
// 例外內製製程設定 (save + get)
// ══════════════════════════════════════════════════════════════
else if (isset($_POST['action']) && $_POST['action'] === 'save_internal_process_types') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $selected_json = trim($_POST['selected_json'] ?? '[]');
    $selected = json_decode($selected_json, true);
    if (!is_array($selected)) $selected = [];
    $selected = array_map('intval', $selected);
    try {
        $val = json_encode($selected);
        $stmt = $db->prepare("INSERT INTO system_parameters (param_group, param_key, param_value, description)
            VALUES ('BOM_SETTING', 'internal_process_types', :val, '例外內製製程設定')
            ON DUPLICATE KEY UPDATE param_value = :val2");
        $stmt->execute([':val'=>$val, ':val2'=>$val]);
        echo json_encode(['success'=>true,'saved'=>$selected]);
    } catch (PDOException $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}
else if (isset($_POST['action']) && $_POST['action'] === 'get_internal_process_types') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    try {
        $row = $db->query("SELECT param_value FROM system_parameters WHERE param_group='BOM_SETTING' AND param_key='internal_process_types' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $saved = [];
        if ($row && !empty($row['param_value'])) {
            $decoded = json_decode($row['param_value'], true);
            if (is_array($decoded)) $saved = array_map('intval', $decoded);
        }
        echo json_encode(['success'=>true,'saved'=>$saved]);
    } catch (PDOException $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ══════════════════════════════════════════════════════════════
// 方案四：外包回廠預測
// ══════════════════════════════════════════════════════════════
else if (isset($_POST['action']) && $_POST['action'] === 'get_outsource_predict') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $bom_val = trim($_POST['bom'] ?? '');
    if (empty($bom_val)) { echo json_encode(['success'=>false,'message'=>'缺少 bom']); exit; }
    try {
        $stmt_current = $db->prepare("
            SELECT bi.bom_ing_fid, bi.bom_sn, bi.maker_id_no, bi.process_no,
                   bi.outsource_date, bi.return_date, bi.processing_state,
                   ml.maker_id, ml.internal, pn.ProcessName, pn.process_type_id
            FROM bom_ing bi
            LEFT JOIN maker_list ml ON bi.maker_id_no = ml.maker_id_no
            LEFT JOIN process_no pn ON bi.process_no = pn.ProcessNo
            WHERE bi.bom = ? AND (ml.internal IS NULL OR ml.internal != 1)
            ORDER BY bi.bom_sn ASC
        ");
        $stmt_current->execute([$bom_val]);
        $current_procs = $stmt_current->fetchAll(PDO::FETCH_ASSOC);
        if (empty($current_procs)) { echo json_encode(['success'=>true,'data'=>[],'message'=>'無外包製程']); exit; }
        $results = [];
        foreach ($current_procs as $p) {
            $maker_id_no = $p['maker_id_no']; $pt_id = $p['process_type_id'];
            $hist_stat = ['avg_days'=>null,'min_days'=>null,'max_days'=>null,'p80_days'=>null,'sample_n'=>0];
            if ($maker_id_no && $pt_id) {
                $stmt_hist = $db->prepare("
                    SELECT DATEDIFF(bi2.return_date, bi2.outsource_date) AS turnaround_days
                    FROM bom_ing bi2 JOIN process_no pn2 ON bi2.process_no = pn2.ProcessNo
                    WHERE bi2.maker_id_no = ? AND pn2.process_type_id = ?
                      AND bi2.return_date IS NOT NULL AND bi2.outsource_date IS NOT NULL
                      AND DATEDIFF(bi2.return_date, bi2.outsource_date) > 0
                      AND DATEDIFF(bi2.return_date, bi2.outsource_date) < 180
                    ORDER BY bi2.return_date DESC LIMIT 50
                ");
                $stmt_hist->execute([$maker_id_no, $pt_id]);
                $hist_days = $stmt_hist->fetchAll(PDO::FETCH_COLUMN);
                $n = count($hist_days);
                if ($n >= 3) {
                    sort($hist_days);
                    $p80_idx = (int)ceil($n * 0.8) - 1;
                    $hist_stat = ['avg_days'=>round(array_sum($hist_days)/$n,1),'min_days'=>$hist_days[0],'max_days'=>$hist_days[$n-1],'p80_days'=>$hist_days[$p80_idx],'sample_n'=>$n];
                } elseif ($n > 0) {
                    sort($hist_days);
                    $hist_stat = ['avg_days'=>round(array_sum($hist_days)/$n,1),'min_days'=>$hist_days[0],'max_days'=>$hist_days[$n-1],'p80_days'=>$hist_days[$n-1],'sample_n'=>$n];
                }
            }
            $results[] = [
                'bom_sn'=>$p['bom_sn'], 'ProcessName'=>$p['ProcessName']??'(未知)',
                'maker_id'=>$p['maker_id']??$maker_id_no, 'maker_id_no'=>$maker_id_no,
                'outsource_date'=>$p['outsource_date']?date('Y/m/d',strtotime($p['outsource_date'])):null,
                'return_date'=>$p['return_date']?date('Y/m/d',strtotime($p['return_date'])):null,
                'is_returned'=>!empty($p['return_date']),
                'processing_state'=>$p['processing_state'], 'hist'=>$hist_stat,
            ];
        }
        echo json_encode(['success'=>true,'data'=>$results]);
    } catch (PDOException $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ══════════════════════════════════════════════════════════════
// 急單歷史等級查詢（生管 BOM 頁用）
// ══════════════════════════════════════════════════════════════
else if (isset($_POST['action']) && $_POST['action'] === 'get_order_urgent_level') {
    session_write_close();
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $bom_val = trim($_POST['bom'] ?? '');
    if (empty($bom_val)) { echo json_encode(['success'=>false,'message'=>'缺少 bom']); exit; }
    try {
        $stmt_bom = $db->prepare("
            SELECT b.d_setting_id, b.Delivery_date, ot.Order_date
            FROM bom b
            LEFT JOIN bom_order_process_map bopm ON bopm.bom = b.bom
            LEFT JOIN order_track ot ON ot.Order_id = bopm.order_id
            WHERE b.bom = ? LIMIT 1
        ");
        $stmt_bom->execute([$bom_val]);
        $bom_row = $stmt_bom->fetch(PDO::FETCH_ASSOC);
        if (!$bom_row || !$bom_row['d_setting_id']) {
            echo json_encode(['success'=>true,'level'=>'unknown','avg_days'=>null,'sample_n'=>0]); exit;
        }
        $d_setting_id = (int)$bom_row['d_setting_id'];
        $delivery_date = $bom_row['Delivery_date'];
        $stmt_pc = $db->prepare("SELECT COUNT(*) AS n FROM bom_ing WHERE bom = ?");
        $stmt_pc->execute([$bom_val]);
        $proc_count = (int)($stmt_pc->fetchColumn() ?: 0);
        $proc_min = max(1, $proc_count - 2); $proc_max = max($proc_count + 2, 5);
        $stmt_h = $db->prepare("
            SELECT ROUND(AVG(lead_days)) AS avg_days, COUNT(*) AS n
            FROM (
                SELECT DATEDIFF(b2.Modified_At, ot2.Order_date) AS lead_days
                FROM bom b2
                JOIN bom_order_process_map bopm2 ON bopm2.bom = b2.bom
                JOIN order_track ot2 ON ot2.Order_id = bopm2.order_id
                JOIN (SELECT bom, COUNT(*) AS cnt FROM bom_ing GROUP BY bom) pc ON pc.bom = b2.bom
                WHERE b2.d_setting_id = ? AND b2.processing_state = '1' AND b2.bom <> ?
                  AND ot2.Order_date IS NOT NULL
                  AND DATEDIFF(b2.Modified_At, ot2.Order_date) BETWEEN 1 AND 365
                  AND pc.cnt BETWEEN ? AND ?
                ORDER BY b2.Modified_At DESC LIMIT 10
            ) sub
        ");
        $stmt_h->execute([$d_setting_id, $bom_val, $proc_min, $proc_max]);
        $hist = $stmt_h->fetch(PDO::FETCH_ASSOC);
        if (!$hist || $hist['n'] < 2) {
            $stmt_o = $db->prepare("
                SELECT ROUND(AVG(lead_days)) AS avg_days, COUNT(*) AS n
                FROM (
                    SELECT DATEDIFF(b2.Modified_At, ot2.Order_date) AS lead_days
                    FROM bom b2
                    JOIN bom_order_process_map bopm2 ON bopm2.bom = b2.bom
                    JOIN order_track ot2 ON ot2.Order_id = bopm2.order_id
                    WHERE b2.d_setting_id = ? AND b2.processing_state = '1' AND b2.bom <> ?
                      AND ot2.Order_date IS NOT NULL
                      AND DATEDIFF(b2.Modified_At, ot2.Order_date) BETWEEN 1 AND 365
                    ORDER BY b2.Modified_At DESC LIMIT 15
                ) sub
            ");
            $stmt_o->execute([$d_setting_id, $bom_val]);
            $hist = $stmt_o->fetch(PDO::FETCH_ASSOC);
        }
        $avg_days = ($hist && $hist['n'] >= 1 && $hist['avg_days'] !== null) ? (int)round(floatval($hist['avg_days'])) : null;
        $sample_n = ($hist && $hist['n'] >= 1) ? (int)$hist['n'] : 0;
        $dtd = null;
        if ($delivery_date) {
            $now = new DateTime(); $del = new DateTime($delivery_date);
            $diff = (int)$now->diff($del)->days;
            $dtd = ($now > $del) ? -$diff : $diff;
        }
        $level = 'unknown';
        if ($dtd !== null && $dtd <= 0) $level = 'overdue';
        elseif ($avg_days !== null && $dtd !== null) {
            if ($dtd < $avg_days * 0.8) $level = 'urgent_high';
            elseif ($dtd < $avg_days * 1.2) $level = 'urgent_medium';
            else $level = 'normal';
        }
        echo json_encode(['success'=>true,'level'=>$level,'avg_days'=>$avg_days,'sample_n'=>$sample_n,'days_to_delivery'=>$dtd]);
    } catch (PDOException $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ── 外包產能甘特圖：篩選清單（廠商 / 製程，僅列出真的有外包紀錄者）───────────────
else if (isset($_POST['action']) && $_POST['action'] === 'get_gantt_filters') {
    include_once '../../src/common/DBConnection.php';
    if (!isset($db)) {
        if (class_exists('DBConnection')) { $connInstance = new DBConnection(); $db = $connInstance->getPDO(); }
        if (!isset($db)) { echo json_encode(['success'=>false,'message'=>'資料庫連接失敗']); exit; }
    }
    header('Content-Type: application/json');
    try {
        $makers = $db->query("
            SELECT ml.maker_id_no, ml.maker_id, COALESCE(ml.internal,0) AS internal
            FROM maker_list ml
            WHERE ml.maker_id_no IS NOT NULL
              AND EXISTS (SELECT 1 FROM bom_ing bi WHERE bi.maker_id_no = ml.maker_id_no AND bi.outsource_date IS NOT NULL)
            ORDER BY ml.internal ASC, ml.maker_id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
        $procs = $db->query("
            SELECT pn.ProcessNo AS process_no, pn.ProcessName,
                   pn.process_type_id, pt.process_type
            FROM process_no pn
            LEFT JOIN process_type pt ON pn.process_type_id = pt.process_type_id
            WHERE EXISTS (SELECT 1 FROM bom_ing bi WHERE bi.process_no = pn.ProcessNo AND bi.outsource_date IS NOT NULL AND bi.maker_id_no IS NOT NULL)
            ORDER BY pn.process_type_id ASC, pn.ProcessName ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
        // 製程大類（process_type）：只列出底下有外包紀錄者
        $types = $db->query("
            SELECT pt.process_type_id, pt.process_type
            FROM process_type pt
            WHERE pt.process_type IS NOT NULL
              AND EXISTS (
                    SELECT 1 FROM process_no pn2
                    JOIN bom_ing bi ON bi.process_no = pn2.ProcessNo
                    WHERE pn2.process_type_id = pt.process_type_id
                      AND bi.outsource_date IS NOT NULL AND bi.maker_id_no IS NOT NULL)
            ORDER BY pt.process_type_id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success'=>true, 'makers'=>$makers, 'processes'=>$procs, 'types'=>$types]);
    } catch (PDOException $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}

// ── 外包產能甘特圖：主查詢 ─────────────────────────────────────────────────────
// 每筆製程 = 一條長條（移轉日 → 有效回廠日）。有效回廠日判定順位：
//   1) return_date（實際回廠）        → ret_src='return' 顯示「回廠MM/DD」
//   2) QC_check_date（本關QC檢驗）     → ret_src='qc'     顯示「QC驗MM/DD」
//   3) 下關移轉日(同bom、bom_sn較大且移轉晚於本關) → ret_src='next' 顯示「下關MM/DD」
//   4) bom.closed_at（結案日）         → ret_src='closed' 顯示「結案MM/DD」
//   5) 皆無 → 在廠中(ongoing)，長條延到今天；移轉逾60天者標記 is_stale（可能忘記回廠）
else if (isset($_POST['action']) && $_POST['action'] === 'get_capacity_gantt') {
    include_once '../../src/common/DBConnection.php';
    if (!isset($db)) {
        if (class_exists('DBConnection')) { $connInstance = new DBConnection(); $db = $connInstance->getPDO(); }
        if (!isset($db)) { echo json_encode(['success'=>false,'message'=>'資料庫連接失敗']); exit; }
    }
    header('Content-Type: application/json');
    try {
        $start = trim($_POST['start'] ?? '');
        $end   = trim($_POST['end'] ?? '');
        $d1 = DateTime::createFromFormat('Y-m-d', $start);
        $d2 = DateTime::createFromFormat('Y-m-d', $end);
        if (!$d1 || !$d2) { echo json_encode(['success'=>false,'message'=>'日期格式錯誤（需 YYYY-MM-DD）']); exit; }
        if ($start > $end) { $t = $start; $start = $end; $end = $t; }
        $end_plus1 = (new DateTime($end))->modify('+1 day')->format('Y-m-d');
        $today     = date('Y-m-d');

        $params = [
            ':start'      => $start,
            ':endp1'      => $end_plus1,
            ':stalebefore'=> date('Y-m-d', strtotime($today . ' -60 days')),
        ];
        $where_extra = '';

        $maker_ids = array_values(array_filter(array_map('trim', explode(',', $_POST['maker_ids'] ?? '')), 'strlen'));
        if ($maker_ids) {
            $ph = [];
            foreach ($maker_ids as $i => $m) { $k = ":mk$i"; $ph[] = $k; $params[$k] = $m; }
            $where_extra .= " AND bi.maker_id_no IN (" . implode(',', $ph) . ")";
        }
        $proc_nos = array_values(array_filter(array_map('trim', explode(',', $_POST['process_nos'] ?? '')), 'strlen'));
        if ($proc_nos) {
            $ph = [];
            foreach ($proc_nos as $i => $p) { $k = ":pr$i"; $ph[] = $k; $params[$k] = (int)$p; }
            $where_extra .= " AND bi.process_no IN (" . implode(',', $ph) . ")";
        }
        // 製程大類（process_type）篩選
        $type_ids = array_values(array_filter(array_map('trim', explode(',', $_POST['process_type_ids'] ?? '')), 'strlen'));
        if ($type_ids) {
            $ph = [];
            foreach ($type_ids as $i => $t) { $k = ":pt$i"; $ph[] = $k; $params[$k] = (int)$t; }
            $where_extra .= " AND pn.process_type_id IN (" . implode(',', $ph) . ")";
        }

        $sql = "
            SELECT * FROM (
                SELECT y.*,
                    CASE
                        WHEN y.return_date   IS NOT NULL THEN 'return'
                        WHEN y.QC_check_date IS NOT NULL THEN 'qc'
                        WHEN y.next_out_date IS NOT NULL THEN 'next'
                        WHEN y.close_date    IS NOT NULL THEN 'closed'
                        ELSE 'ongoing'
                    END AS ret_src,
                    COALESCE(y.return_date, y.QC_check_date, y.next_out_date, y.close_date) AS eff_return
                FROM (
                    SELECT
                        bi.bom_ing_fid, bi.bom, bi.bom_sn, bi.process_no, pn.ProcessName,
                        pn.process_type_id, pt.process_type,
                        bi.maker_id_no, COALESCE(ml.maker_id, bi.maker_id, bi.maker_id_no) AS maker_name,
                        COALESCE(ml.internal,0) AS internal,
                        bi.sqty, bi.processing_state, b.priority_type,
                        b.Client_Name, b.d_id, b.Delivery_date,
                        bi.outsource_date, bi.return_date, bi.QC_check_date,
                        -- 結案日：優先 closed_at；若 BOM 已結案(processing_state='1')但無 closed_at，
                        -- 依序退回 bom.Modified_At→bom_ing.Modified_At→回廠→QC→移轉日(必為非空)，確保已結案者不會被當成在廠中延到今天
                        CASE WHEN b.closed_at IS NOT NULL THEN b.closed_at
                             WHEN b.processing_state = '1'
                                  THEN COALESCE(b.Modified_At, bi.Modified_At, bi.return_date, bi.QC_check_date, bi.outsource_date)
                             ELSE NULL END AS close_date,
                        (SELECT MIN(bi2.outsource_date) FROM bom_ing bi2
                           WHERE bi2.bom = bi.bom AND bi2.bom_sn > bi.bom_sn
                             AND bi2.outsource_date IS NOT NULL
                             AND bi2.outsource_date > bi.outsource_date) AS next_out_date
                    FROM bom_ing bi
                    JOIN bom b ON bi.bom = b.bom
                    LEFT JOIN process_no pn ON bi.process_no = pn.ProcessNo
                    LEFT JOIN process_type pt ON pn.process_type_id = pt.process_type_id
                    LEFT JOIN maker_list ml ON bi.maker_id_no = ml.maker_id_no
                    WHERE bi.outsource_date IS NOT NULL
                      AND bi.maker_id_no IS NOT NULL AND bi.maker_id_no <> ''
                      AND bi.outsource_date < :endp1
                      $where_extra
                ) y
            ) z
            WHERE (eff_return IS NULL OR eff_return >= :start)
            ORDER BY (CASE WHEN eff_return IS NULL AND outsource_date < :stalebefore THEN 1 ELSE 0 END) ASC,
                     maker_name ASC, outsource_date ASC
        ";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        $CAP = 4000;
        $label_map = ['return'=>'回廠','qc'=>'QC驗','next'=>'下關','closed'=>'結案','ongoing'=>'在廠中'];
        $rows = [];
        $capped = false;
        $ts60 = strtotime($today . ' -60 days');
        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (count($rows) >= $CAP) { $capped = true; break; }
            $out_d = substr($r['outsource_date'], 0, 10);
            $eff_d = $r['eff_return'] ? substr($r['eff_return'], 0, 10) : null;
            $src   = $r['ret_src'];
            $is_stale = ($src === 'ongoing' && strtotime($out_d) < $ts60) ? 1 : 0;
            // 急件燈號：E=特急件、U=急件、其餘=一般件（對應本頁 getPriorityColor 邏輯）
            $pt = $r['priority_type'] ?? null;
            $prio_code  = ($pt === 'E') ? 'e' : (($pt === 'U') ? 'u' : 'n');
            $prio_label = ($pt === 'E') ? '特急件' : (($pt === 'U') ? '急件' : '一般件');
            $rows[] = [
                'fid'        => (int)$r['bom_ing_fid'],
                'bom'        => $r['bom'],
                'process_no' => (int)$r['process_no'],
                'proc_name'  => $r['ProcessName'] ?? ('製程' . $r['process_no']),
                'ptype_id'   => $r['process_type_id'] ? (int)$r['process_type_id'] : 0,
                'ptype_name' => $r['process_type'] ?? '未分類',
                'maker_no'   => $r['maker_id_no'],
                'maker_name' => $r['maker_name'] ?? '(未設廠商)',
                'internal'   => (int)$r['internal'],
                'sqty'       => (int)$r['sqty'],
                'state'      => $r['processing_state'],
                'client'     => $r['Client_Name'] ?? '',
                'd_id'       => $r['d_id'] ?? '',
                'delivery'   => $r['Delivery_date'] ? substr($r['Delivery_date'], 0, 10) : null,
                'out_date'   => $out_d,
                'ret_date'   => $eff_d,          // null = 在廠中，前端延到今天
                'ret_src'    => $src,
                'ret_label'  => $label_map[$src] ?? $src,
                'is_stale'   => $is_stale,
                'prio'       => $prio_code,
                'prio_label' => $prio_label,
                'work_days'  => 0,   // 下方以 calendar_workday 回填「加工日」
            ];
        }

        // ── 工作日/加工日：完全依 calendar.php 邏輯（休假 day_type='s'、補班 day_type='m'）──
        //    工作日 = 補班日 OR (非週末 AND 非休假日)。資料源 evenement + event_category（非 calendar_workday 表，該表 6/19 等有誤）。
        $nonwork = [];        // [start,end] 內的非工作日（供甘特圖底色）
        $holidays_win = [];   // [start,end] 內的休假日 date=>title（供 tooltip）
        if ($rows) {
            $min_out = $today; $max_end = $today;
            foreach ($rows as $rr) {
                if ($rr['out_date'] < $min_out) $min_out = $rr['out_date'];
                $e = $rr['ret_date'] ?? $today;
                if ($e > $max_end) $max_end = $e;
            }
            // 涵蓋：顯示區間、加工日計算範圍、以及「預測回廠(P80)」所需的歷史範圍
            $span_start = min($min_out, $start);
            $span_end   = max($max_end, $end);
            $pred_floor = min($span_start, date('Y-m-d', strtotime($today . ' -800 days'))); // 歷史回廠日下限
            $cum_floor  = date('Y-m-d', strtotime($pred_floor . ' -180 days'));              // 再往前 180 天涵蓋歷史移轉日

            $hol = []; $mk = []; $holname = [];
            $est = $db->prepare("
                SELECT DATE(e.start) AS s, DATE(e.end) AS e, e.title, ec.day_type
                FROM evenement e JOIN event_category ec ON e.category_id = ec.id
                WHERE ec.day_type IN ('s','m') AND DATE(e.start) <= ? AND DATE(e.end) >= ?");
            $est->execute([$span_end, $cum_floor]);
            foreach ($est->fetchAll(PDO::FETCH_ASSOC) as $ev) {
                $cur = strtotime($ev['s']); $endts = strtotime($ev['e']);
                while ($cur <= $endts) {
                    $ds = date('Y-m-d', $cur);
                    if ($ev['day_type'] === 's') { $hol[$ds] = 1; if (!isset($holname[$ds])) $holname[$ds] = $ev['title']; }
                    else { $mk[$ds] = 1; }
                    $cur += 86400;
                }
            }
            $isWork = function ($ds, $w) use ($hol, $mk) {
                $isWeekend = ($w === 0 || $w === 6);
                return isset($mk[$ds]) || (!$isWeekend && !isset($hol[$ds]));
            };
            // 累計工作日（cum_floor ~ span_end）
            $cum = []; $run = 0; $cur = strtotime($cum_floor); $endts = strtotime($span_end);
            while ($cur <= $endts) {
                $ds = date('Y-m-d', $cur);
                if ($isWork($ds, (int)date('w', $cur))) $run++;
                $cum[$ds] = $run;
                $cur += 86400;
            }
            foreach ($rows as &$rr) {
                $endd = $rr['ret_date'] ?? $today;
                $ca = $cum[$rr['out_date']] ?? 0;
                $cb = $cum[$endd] ?? $ca;
                $rr['work_days'] = max(0, $cb - $ca);
            }
            unset($rr);
            // 顯示區間內的非工作日 + 休假名稱
            $cur = strtotime($start); $endts = strtotime($end);
            while ($cur <= $endts) {
                $ds = date('Y-m-d', $cur);
                if (!$isWork($ds, (int)date('w', $cur))) $nonwork[] = $ds;
                if (isset($holname[$ds])) $holidays_win[$ds] = $holname[$ds];
                $cur += 86400;
            }

            // ── 預測回廠加工日 (P80)：依「廠商 + 製程大類」歷史回廠週轉(以工作日計)，邏輯同 get_outsource_predict 但改用加工日 ──
            $pairs = [];
            foreach ($rows as $rr) { if ($rr['maker_no'] && $rr['ptype_id']) $pairs[$rr['maker_no'] . '|' . $rr['ptype_id']] = 1; }
            $predict = [];
            if ($pairs) {
                $makerSet = []; $typeSet = [];
                foreach (array_keys($pairs) as $key) { list($mkn, $tpn) = explode('|', $key); $makerSet[$mkn] = 1; $typeSet[(int)$tpn] = 1; }
                $mk_ph = implode(',', array_fill(0, count($makerSet), '?'));
                $tp_ph = implode(',', array_fill(0, count($typeSet), '?'));
                $hst = $db->prepare("
                    SELECT bi.maker_id_no AS mk, pn.process_type_id AS tp,
                           DATE(bi.outsource_date) AS o, DATE(bi.return_date) AS r
                    FROM bom_ing bi JOIN process_no pn ON bi.process_no = pn.ProcessNo
                    WHERE bi.return_date IS NOT NULL AND bi.outsource_date IS NOT NULL
                      AND DATEDIFF(bi.return_date, bi.outsource_date) BETWEEN 1 AND 179
                      AND bi.maker_id_no IN ($mk_ph) AND pn.process_type_id IN ($tp_ph)
                      AND DATE(bi.return_date) >= ?
                    ORDER BY bi.return_date DESC");
                $hst->execute(array_merge(array_keys($makerSet), array_map('intval', array_keys($typeSet)), [$pred_floor]));
                $byPair = [];
                foreach ($hst->fetchAll(PDO::FETCH_ASSOC) as $h) {
                    $key = $h['mk'] . '|' . $h['tp'];
                    if (!isset($pairs[$key])) continue;                 // 只取實際需要的 廠商×大類 組合
                    if (isset($byPair[$key]) && count($byPair[$key]) >= 50) continue; // 已按 return DESC，取最近 50 筆
                    $ca = $cum[$h['o']] ?? null; $cb = $cum[$h['r']] ?? null;
                    if ($ca === null || $cb === null) continue;         // 太舊超出 cum 範圍則略過
                    $wd = $cb - $ca;
                    if ($wd > 0) { if (!isset($byPair[$key])) $byPair[$key] = []; $byPair[$key][] = $wd; }
                }
                foreach ($byPair as $key => $list) {
                    $n = count($list); if (!$n) continue;
                    sort($list);
                    $p80 = ($n >= 3) ? $list[(int)ceil($n * 0.8) - 1] : $list[$n - 1];
                    $predict[$key] = ['p80' => $p80, 'n' => $n];
                }
            }
            foreach ($rows as &$rr) {
                $key = $rr['maker_no'] . '|' . $rr['ptype_id'];
                $rr['predict_days'] = isset($predict[$key]) ? (int)$predict[$key]['p80'] : null;
                $rr['predict_n']    = isset($predict[$key]) ? (int)$predict[$key]['n'] : 0;
            }
            unset($rr);
        }

        echo json_encode([
            'success'  => true,
            'start'    => $start,
            'end'      => $end,
            'today'    => $today,
            'capped'   => $capped,
            'cap'      => $CAP,
            'count'    => count($rows),
            'nonwork'  => $nonwork,
            'holidays' => $holidays_win,
            'rows'     => $rows,
        ], JSON_UNESCAPED_UNICODE);
    } catch (PDOException $e) { echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
}
