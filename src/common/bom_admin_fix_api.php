<?php
// BOM 管理員修正面板後端（唯一實作；BOM總覽與已完工BOM查詢共用）。由各頁以 require 載入，相對路徑以呼叫頁（views/pm）為準。
// 呼叫端須已確認 $_POST['action'] 是 baf_* 之一。處理完一律 exit。
    include_once '../../src/common/DBConnection.php';
    include_once '../../src/common/_config.php';
    require_once '../../src/common/confirm_password_lib.php';
    require_once '../../src/common/bom_admin_fix_lib.php';
    header('Content-Type: application/json; charset=utf-8');
    // 呼叫頁的 $db 可能是 DBConnection 物件（已完工BOM查詢），要的是 PDO
    if (isset($db) && !($db instanceof PDO)) { $db = ($db instanceof DBConnection) ? $db->getPDO() : null; }
    if (!isset($db) && class_exists('DBConnection')) { $c = new DBConnection(); $db = $c->getPDO(); }
    $uid = (int)($_SESSION['id'] ?? 0);
    if (!$uid) { echo json_encode(['success'=>false,'message'=>'未登入']); exit; }
    if (!ber_can_admin_fix($db, $uid)) { echo json_encode(['success'=>false,'message'=>'只有管理員可以使用管理員修正']); exit; }
    $act = $_POST['action'];
    try {
        if ($act === 'baf_check') { // 只讀：管理員在修改視窗的發單數下方看總數異常提示，不需解鎖
            $bm = trim((string)($_POST['bom'] ?? ''));
            echo json_encode(['success'=>true] + baf_check($db, $bm)); exit;
        }
        if ($act === 'baf_unlock') {
            // 有操作確認密碼資格者（超管／被授權者）維持原行為；沒有資格的角色持有者（oready_admin_fix）改輸入本人登入密碼
            if (eg_confirm_password_allowed($db, $uid)) {
                $r = eg_confirm_password_verify_scoped($db, $uid, (string)($_POST['password'] ?? ''), 'oready_admin_fix');
            } else {
                $g = eg_own_password_gate($db, $uid, (string)($_POST['password'] ?? ''), 'oready_admin_fix');
                $r = ['ok' => $g['ok'], 'msg' => $g['msg'] ?? ''];
            }
            if (!$r['ok']) { echo json_encode(['success'=>false,'message'=>$r['msg']]); exit; }
            $_SESSION['oready_admin_fix'] = 1;
            try { $nm = $_SESSION['user_cname'] ?? ($_SESSION['userName'] ?? (string)$uid);
                  $db->prepare("INSERT INTO audit_log (action_type, target_type, target_id, target_name, changes, user_id, operator, created_at) VALUES ('enable','oready_admin_fix','0','BOM管理員修正面板',NULL,?,?,NOW())")->execute([$uid, $nm]); } catch (Throwable $e) {}
            echo json_encode(['success'=>true]); exit;
        }
        if ($act === 'baf_lock') { unset($_SESSION['oready_admin_fix']); echo json_encode(['success'=>true]); exit; }
        if (empty($_SESSION['oready_admin_fix'])) { echo json_encode(['success'=>false,'need_unlock'=>true,'message'=>'請先輸入操作確認密碼']); exit; }
        $bom = trim((string)($_POST['bom'] ?? ''));
        if ($bom === '') { echo json_encode(['success'=>false,'message'=>'缺少 BOM']); exit; }
        if ($act === 'baf_list') { $__l = baf_list($db, $bom); $__q = $db->prepare("SELECT sqty FROM bom WHERE bom=?"); $__q->execute([$bom]); $__l['bom_qty'] = ($__v = $__q->fetchColumn()) === false ? null : (int)$__v; echo json_encode(['success'=>true] + $__l); exit; }
        if ($act === 'baf_bom_qty_set') { // 修改 BOM 總數（bom.sqty）：規則同 BOM總覽的「修改發單數」，管理員＋操作確認密碼已驗
            require_once __DIR__ . '/bom_qty_edit_lib.php';
            $newRaw = trim((string)($_POST['new_qty'] ?? ''));
            if (!preg_match('/^[0-9]+$/', $newRaw) || (int)$newRaw < 1 || (int)$newRaw > 99999999) { echo json_encode(['success'=>false,'message'=>'BOM總數必須是 1 以上的整數']); exit; }
            $newQty = (int)$newRaw;
            $st = $db->prepare("SELECT sqty FROM bom WHERE bom=?"); $st->execute([$bom]); $oldQ = $st->fetchColumn();
            if ($oldQ === false) { echo json_encode(['success'=>false,'message'=>'找不到這張 BOM']); exit; }
            $oldQty = (int)$oldQ;
            if ($newQty === $oldQty) { echo json_encode(['success'=>false,'message'=>'數量沒有變動']); exit; }
            $u = bqe_usage($db, $bom);
            if ($newQty < $oldQty && $u['total'] > 0 && empty($_POST['confirm_decrease'])) {
                echo json_encode(['success'=>false,'code'=>'NEED_CONFIRM','message'=>'這張 BOM 已有 ' . bqe_usage_text($u) . "。
把 BOM總數由 {$oldQty} 改少為 {$newQty} 會影響這些既有資料，確定要改嗎？"], JSON_UNESCAPED_UNICODE); exit;
            }
            bqe_ensure_schema($db); // DDL 一定在交易之前
            $nm = (string)($_SESSION['user_cname'] ?? ($_SESSION['userName'] ?? $uid));
            $db->beginTransaction();
            $db->prepare("UPDATE bom SET sqty=?, Modified_At=NOW(), Modified_By=? WHERE bom=?")->execute([$newQty, $uid, $bom]);
            $sy = $db->prepare("UPDATE bom_ing SET sqty=? WHERE bom=? AND sqty=?"); $sy->execute([$newQty, $bom, $oldQty]); $synced = $sy->rowCount();
            $db->prepare("INSERT INTO bom_qty_change_log (bom,old_qty,new_qty,synced_ing_rows,usage_json,changed_by,changed_by_name,changed_at) VALUES (?,?,?,?,?,?,?,NOW())")->execute([$bom, $oldQty, $newQty, $synced, json_encode($u), $uid, $nm]);
            $chg = json_encode([['field'=>'sqty','old'=>$oldQty,'new'=>$newQty]], JSON_UNESCAPED_UNICODE);
            $db->prepare("INSERT INTO audit_log (action_type, target_type, target_id, target_name, changes, user_id, operator, created_at) VALUES ('update','bom_sqty',?,?,?,?,?,NOW())")->execute([$bom, $bom, $chg, $uid, $nm]);
            $db->commit();
            echo json_encode(['success'=>true,'qty'=>$newQty,'synced'=>$synced,'message'=>"已將 BOM總數改為 {$newQty}"], JSON_UNESCAPED_UNICODE); exit;
        }
        if ($act === 'baf_flow_set') {
            baf_flow_set($db, $bom, (int)($_POST['transfer_id'] ?? 0), (string)($_POST['field'] ?? ''), (int)($_POST['batch_id'] ?? -1), $uid);
            echo json_encode(['success'=>true,'message'=>'已儲存']); exit;
        }
        if ($act === 'baf_bparent_set') {
            baf_bparent_set($db, $bom, (int)($_POST['batch_id'] ?? 0), (int)($_POST['parent_id'] ?? 0), $uid);
            echo json_encode(['success'=>true,'message'=>'已儲存']); exit;
        }
        if ($act === 'baf_flow_alloc') {
            $items = json_decode((string)($_POST['items'] ?? '[]'), true);
            baf_flow_alloc_set($db, $bom, (int)($_POST['transfer_id'] ?? 0), is_array($items) ? $items : [], $uid);
            echo json_encode(['success'=>true,'message'=>'已儲存拆分']); exit;
        }
        if ($act === 'baf_process_set') {
            $pr = baf_process_set($db, $bom, (int)($_POST['fid'] ?? 0), (int)($_POST['process_no'] ?? 0), $uid);
            echo json_encode(['success'=>true,'message'=>'已修正製程ID ' . $pr['old'] . ' → ' . $pr['new'] . ($pr['changed'] ? '（' . implode('、', $pr['changed']) . '）' : '')]); exit;
        }
        if ($act === 'baf_alias_set') {
            baf_alias_set($db, $bom, (int)($_POST['alias_sn'] ?? 0), (int)($_POST['target_sn'] ?? 0), $uid);
            echo json_encode(['success'=>true,'message'=>'已儲存SN對應']); exit;
        }
        if ($act === 'baf_delete' && (string)($_POST['kind'] ?? '') === 'abnormal') {
            $abNo = baf_abnormal_delete($db, $bom, (int)($_POST['id'] ?? 0), $uid);
            echo json_encode(['success'=>true,'message'=>'已刪除異常單 ' . $abNo]); exit;
        }
        $fid = (int)($_POST['fid'] ?? 0);
        $kind = (string)($_POST['kind'] ?? '');
        $id = (int)($_POST['id'] ?? 0);
        $d = trim((string)($_POST['date'] ?? ''));
        $fl = fn($k) => (float)($_POST[$k] ?? 0);
        if ($kind !== 'transfer' && !baf_fid_ok($db, $fid, $bom)) { echo json_encode(['success'=>false,'message'=>'這個製程不屬於這個 BOM']); exit; }
        if ($act === 'baf_save') {
            if ($kind === 'send') {
                ber_save_send($db, $fid, $id, $fl('send_qty'), $uid, true);   // 管理員修正：不受「各批合計不可超過發單數」限制（超過會在總數異常紅字提示）
                ber_save_batch_meta($db, $fid, $id, trim((string)($_POST['maker_no'] ?? '')), trim((string)($_POST['maker'] ?? '')), $d, $uid);
            } elseif ($kind === 'return') {
                ber_save_return($db, $fid, $id, $fl('return_qty'), $fl('scrap_qty'), $fl('withdraw_qty'), $d, $uid, true, $fl('short_qty'), $fl('badmat_qty'));
                require_once '../../src/common/qa_abnormal_lib.php';
                $bmBid = (int)$db->query("SELECT batch_id FROM bom_ing_outsource_return WHERE return_id=" . (int)$id)->fetchColumn();
                $bmAo = qab_outsource_batch_auto_open($db, $bmBid, $uid);
            } elseif ($kind === 'qc') {
                baf_qc_save($db, $fid, $id, (int)($_POST['ok'] ?? 0), (int)($_POST['aod'] ?? 0), (int)($_POST['qq'] ?? 0), (int)($_POST['ng'] ?? 0), $d, $uid);
            } elseif ($kind === 'transfer') {
                baf_transfer_save($db, $bom, $id, (int)($_POST['qty'] ?? 0), $d, $uid);
            } else { throw new Exception('這種紀錄不能在這裡修改'); }
            echo json_encode(['success'=>true,'message'=>'已儲存' . (isset($bmAo) ? $bmAo['msg'] : '')]);
        } elseif ($act === 'baf_delete') {
            if ($kind === 'send') ber_delete_batch($db, $fid, $id, $uid, true);
            elseif ($kind === 'return') {
                $dBid = (int)$db->query("SELECT batch_id FROM bom_ing_outsource_return WHERE return_id=" . (int)$id)->fetchColumn();
                ber_delete_return($db, $fid, $id, $uid, true);
                require_once '../../src/common/qa_abnormal_lib.php';
                $dAo = $dBid > 0 ? qab_outsource_batch_auto_open($db, $dBid, $uid) : ['msg' => ''];   // 刪掉報廢那筆 → 自動作廢先前開立的異常單
            }
            else throw new Exception('這種紀錄不能刪除');
            echo json_encode(['success'=>true,'message'=>'已刪除' . (isset($dAo) ? $dAo['msg'] : '')]);
        } elseif ($act === 'baf_add_send') {
            ber_add_batch($db, $fid, trim((string)($_POST['maker_no'] ?? '')), trim((string)($_POST['maker'] ?? '')), $fl('send_qty'), $d, $uid, true); // 管理員補發單不受發單數上限擋，超過會在「總數異常」紅字提示
            // 主畫面製程格讀的是 bom_ing.outsource_date／return_date；補登只寫批次表時格子不會顯示 → 只在欄位仍是空的時候補上（不覆蓋既有值、不改狀態）
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                $db->prepare("UPDATE bom_ing SET outsource_date=CONCAT(?, ' 00:00:00') WHERE bom_ing_fid=? AND outsource_date IS NULL")->execute([$d, $fid]);
            }
            // 製程格依狀態決定顯示什麼：尚未發包(N)的站補了發單就改成加工中，格子才會出現發單日與廠商
            $db->prepare("UPDATE bom_ing SET processing_state='ing' WHERE bom_ing_fid=? AND processing_state='N'")->execute([$fid]);
            echo json_encode(['success'=>true,'message'=>'已新增發單']);
        } else {
            ber_add_return($db, $fid, (int)($_POST['batch_id'] ?? 0), $fl('return_qty'), $fl('scrap_qty'), $fl('withdraw_qty'), $d, $uid, $fl('short_qty'), $fl('badmat_qty'));
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                $op = $db->prepare("SELECT COUNT(*) FROM bom_ing_outsource_batch WHERE bom_ing_fid=? AND status='open'");
                $op->execute([$fid]);
                if ((int)$op->fetchColumn() === 0) {
                    $db->prepare("UPDATE bom_ing SET return_date=CONCAT(?, ' 00:00:00') WHERE bom_ing_fid=? AND return_date IS NULL")->execute([$d, $fid]);
                    // 全部回廠結清、狀態還停在未發包／加工中 → 視為已移轉，格子才會顯示「M/D 回」
                    $db->prepare("UPDATE bom_ing SET processing_state='E' WHERE bom_ing_fid=? AND processing_state IN ('N','ing')")->execute([$fid]);
                }
            }
            require_once '../../src/common/qa_abnormal_lib.php';
            $bmAo = qab_outsource_batch_auto_open($db, (int)($_POST['batch_id'] ?? 0), $uid);
            echo json_encode(['success'=>true,'message'=>'已新增回廠／報廢／取回' . $bmAo['msg']]);
        }
    } catch (Throwable $e) { if (isset($db) && $db instanceof PDO && $db->inTransaction()) $db->rollBack(); echo json_encode(['success'=>false,'message'=>$e->getMessage()]); }
    exit;
