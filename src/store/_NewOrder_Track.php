<?php
// _NewOrder_Track.php
session_start();
include '../../src/common/DBConnection.php';
include '../../src/common/_config.php';
require_once '../../src/common/part_alias_lib.php';
require_once '../../src/common/order_track_perm_lib.php';
require_once '../../src/common/order_auto_pmget_lib.php';  // 指定特定設計＝存檔自動轉生管（唯一實作）
require_once '../../src/common/order_attach_cat_lib.php';   // 訂單附件「需綁定料號」的類別判定（唯一實作）
require_once '../../src/common/order_as_tag_lib.php';       // 稽核製程標籤（AS 認定用，唯一實作）
require_once '../../src/common/order_report_lib.php';       // 是否檢附報告（唯一實作）
require_once '../../src/common/order_bom_filter_tag_lib.php'; // BOM篩選標示（訂單上輸入、BOM總覽即時帶入）
require_once '../../src/common/order_mill_pin_lib.php';
require_once '../../src/common/order_client_reminder_lib.php';  // 業務備註 ✔ 鎖定行（ocr_ps_lock_merge）   // 製程快捷鈕「銑3孔+打PIN」＋對手件訂單（唯一實作）

error_reporting(E_ALL);
ini_set('display_errors', 0);

$conn = new DBConnection();
$db = $conn->getPDO();
$_ot_uid = (int)($_SESSION['id'] ?? 0);
// 本檔原本完全沒有任何權限檢查（純靠前端隱藏按鈕把關），補上後端門檻：只檢查功能碼是否具備
// （對應頁面 $can_create/$can_update/$can_delete/$can_op_convert 等頁級門檻，不含特定訂單的
// 指定設計人員限制——那是審圖/轉生管專屬的新規則，已在 _update_inReview.php/simple_update_pmGet.php 處理）。
function ot_require_feature(PDO $pdo, int $uid, string $feature): void {
    if (!ot_has_feature($pdo, $uid, $feature)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => '您沒有此操作的權限。']);
        exit;
    }
}

try {
    header('Content-Type: application/json');

    // 訂單編號前綴強制大寫（雙重保險）
    if (isset($_POST['OrderNo'])) {
        // 存檔前檢查（2026-10-22 使用者要求）：新增／複製／修改訂單時，單號一定要是大寫（OO…）。
        // 正常使用畫面送出前前端已自動轉大寫，所以只會擋到繞過前端直打 API 的小寫單號；
        // 其他動作（拆批、快速綁定等）維持原本的「靜默轉大寫」不受影響。
        $__rawNo = trim((string)$_POST['OrderNo']);
        if ((isset($_POST['or_new']) || isset($_POST['or_new_copy']) || isset($_POST['or_update']))
            && $__rawNo !== strtoupper($__rawNo)) {
            echo json_encode(['success' => false, 'message' => '訂單編號必須為大寫（例：OO1150601001），您輸入的是「' . $__rawNo . '」。']);
            exit;
        }
        $_POST['OrderNo'] = strtoupper($__rawNo);
    }

    $clientNameId = !empty($_POST['Client_name_ID']) ? $_POST['Client_name_ID'] : null;
    $dIdId        = !empty($_POST['d_id_ID'])        ? intval($_POST['d_id_ID']) : null;

    // 綁定料號時客戶由料號決定（伺服器端強制，避免前端繞過造成客戶與料號不符）
    if ($dIdId) {
        $q = $db->prepare("SELECT ds.Customer_Id, c.customer FROM d_setting ds LEFT JOIN customer_list c ON c.customer_id = ds.Customer_Id WHERE ds.d_id = ?");
        $q->execute([$dIdId]);
        $pRow = $q->fetch(PDO::FETCH_ASSOC);
        if ($pRow && !empty($pRow['Customer_Id'])) {
            $clientNameId = $pRow['Customer_Id'];
            if (!empty($pRow['customer'])) $_POST['Client_Name'] = $pRow['customer'];
        }
    }
    $unitPrice    = (isset($_POST['unit_price']) && $_POST['unit_price'] !== '') ? floatval($_POST['unit_price']) : null;
    $quoteNo      = !empty($_POST['quote_no'])       ? trim($_POST['quote_no'])  : null;
    $quoteItemId  = !empty($_POST['bound_quote_item_id']) ? intval($_POST['bound_quote_item_id']) : null;

    // ── 政策A：刪除訂單時作廢其變更單，並連動刪除衍生通知（避免孤兒通知）────
    // 回傳作廢筆數；order_change_log 尚未建立（從未用過變更功能）則跳過
    function eg_void_order_changes(PDO $db, array $orderIds, string $reason): int {
        $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
        if (empty($orderIds)) return 0;
        if (!$db->query("SHOW TABLES LIKE 'order_change_log'")->fetch()) return 0;
        if (!$db->query("SHOW COLUMNS FROM order_change_log LIKE 'is_void'")->fetch()) return 0;
        $uid   = intval($_SESSION['id'] ?? 0);
        $uname = $_SESSION['user_cname'] ?? ($_SESSION['userName'] ?? 'system');
        $in = implode(',', $orderIds);
        $chgs = $db->query("SELECT id, change_no, live_event_id FROM order_change_log WHERE order_id IN ($in) AND is_void=0")->fetchAll(PDO::FETCH_ASSOC);
        if (empty($chgs)) return 0;
        require_once __DIR__ . '/../common/notice_files.php';
        $void = $db->prepare("UPDATE order_change_log SET is_void=1, void_reason=?, voided_by=?, voided_by_id=?, voided_at=NOW() WHERE id=?");
        foreach ($chgs as $c) {
            $void->execute([$reason, $uname, ($uid ?: null), $c['id']]);
            $leid = (int)($c['live_event_id'] ?? 0);
            if (!$leid) continue;
            // 通知附件實體檔
            $fq = $db->prepare("SELECT file_path FROM live_event_file WHERE live_event_id=?");
            $fq->execute([$leid]);
            $paths = $fq->fetchAll(PDO::FETCH_COLUMN);
            $rq = $db->prepare("SELECT rf.file_path FROM live_event_resp_file rf JOIN live_event_response r ON r.id = rf.response_id WHERE r.live_event_id=?");
            $rq->execute([$leid]);
            $paths = array_merge($paths, $rq->fetchAll(PDO::FETCH_COLUMN));
            foreach ($paths as $p) { $abs = eg_notice_abs_path($p); if ($abs && is_file($abs)) @unlink($abs); }
            $db->prepare("DELETE rf FROM live_event_resp_file rf JOIN live_event_response r ON r.id = rf.response_id WHERE r.live_event_id=?")->execute([$leid]);
            $db->prepare("DELETE FROM live_event_response WHERE live_event_id=?")->execute([$leid]);
            $db->prepare("DELETE FROM live_event_for_user WHERE live_event_id=?")->execute([$leid]);
            $db->prepare("DELETE FROM live_event_file WHERE live_event_id=?")->execute([$leid]);
            $db->prepare("DELETE FROM live_event_target WHERE live_event_id=?")->execute([$leid]);
            $db->prepare("INSERT INTO live_event_history (live_event_id, action, changed_by, changed_at, before_data) VALUES (?,?,?,NOW(),?)")
                ->execute([$leid, 'delete', ($uid ?: null), json_encode(['reason' => $reason, 'change_no' => $c['change_no'] ?? ''], JSON_UNESCAPED_UNICODE)]);
            $db->prepare("DELETE FROM live_event WHERE id=?")->execute([$leid]);
        }
        return count($chgs);
    }

    // 附件標籤鐵則（CLAUDE.md 鐵律8）：存檔/建單前確認符合條件的附件都已設定至少一個類別標籤，
    // 防止略過前端直接呼叫 API 繞過（前端 Order_Attachment_API.php 允許先上傳、之後才點開設標籤，
    // 但正式存檔這一關一定要補齊）。回傳 null＝通過；否則為列出未設標籤檔名的錯誤訊息。
    function eg_order_attach_check_tagged(PDO $db, string $whereSql, array $params): ?string {
        try {
            $st = $db->prepare("SELECT original_name, filename FROM order_attachments WHERE $whereSql AND (category_ids IS NULL OR category_ids='')");
            $st->execute($params);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) { return null; } // 表尚未建立＝該功能尚未使用過，視為通過
        if (!$rows) return null;
        $names = array_map(fn($r) => $r['original_name'] ?: $r['filename'], $rows);
        return '下列附件尚未設定類別標籤，請設定後再存檔：' . implode('、', $names);
    }

    // 新增訂單階段（還沒存檔）已設好的「頁面對應」記在暫存鍵 TMP#附件ID 底下；訂單建立後改掛正式訂單編號。
    // 對應的料號若已不在這個訂單編號底下（例如設定後又改了料號）就丟掉，不留下對不上的殘值。
    // 必須在暫存附件轉正(UPDATE status='active')之前呼叫，否則 oaPurgeExpired 的保險清除會誤判成孤兒。
    function eg_order_attach_promote_maps(PDO $db, string $batchKey, string $oo): void {
        if ($batchKey === '' || $oo === '') return;
        try {
            $q = $db->prepare("SELECT id FROM order_attachments WHERE batch_key=? AND status='temp'");
            $q->execute([$batchKey]);
            $ids = $q->fetchAll(PDO::FETCH_COLUMN);
            if (!$ids) return;
            $pq = $db->prepare("SELECT DISTINCT d_id FROM order_track WHERE Order_oo=?");
            $pq->execute([$oo]);
            $parts = $pq->fetchAll(PDO::FETCH_COLUMN);
            foreach (['order_attachment_pages', 'order_attachment_tag_pages'] as $t) {
                foreach ($ids as $id) {
                    $key = 'TMP#' . (int)$id;
                    if ($parts) {
                        $ph = implode(',', array_fill(0, count($parts), '?'));
                        $db->prepare("DELETE FROM $t WHERE order_oo=? AND part_no NOT IN ($ph)")->execute(array_merge([$key], $parts));
                    } else {
                        $db->prepare("DELETE FROM $t WHERE order_oo=?")->execute([$key]);
                    }
                    $db->prepare("UPDATE IGNORE $t SET order_oo=? WHERE order_oo=?")->execute([$oo, $key]);
                    $db->prepare("DELETE FROM $t WHERE order_oo=?")->execute([$key]);
                }
            }
        } catch (PDOException $e) { /* 對應表尚未建立（功能尚未使用過）：略過 */ }
    }

    // 「需綁定料號」的類別（訂單頁自己的設定，未設定過時沿用報價單那份；唯一實作 order_attach_cat_lib.php）：
    // OP轉訂單批次內若真的有多種料號，這些類別的附件不可設為「共用（全部）」，
    // 一定要挑對應料號，否則將來 bom_viewer 圖面查閱頁無法正確歸戶到單一料號。只在批次真的有多料號時才擋，
    // 單一料號訂單/批次沒有這個歧義問題，不受影響。回傳 null＝通過；否則為錯誤訊息。
    function eg_order_attach_check_required_part(PDO $db, string $batchKey): ?string {
        try {
            $reqIds = eg_oa_require_part_cat_ids($db);
            if (!$reqIds) return null;
            $st2 = $db->prepare("SELECT original_name, filename, category_ids FROM order_attachments
                                 WHERE batch_key=? AND status='temp' AND (linked_part_no IS NULL OR linked_part_no='' OR linked_part_no='[]')");
            $st2->execute([$batchKey]);
            $bad = [];
            foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (eg_oa_cats_need_part($r['category_ids'], $reqIds)) $bad[] = $r['original_name'] ?: $r['filename'];
            }
            if (!$bad) return null;
            return '下列附件的類別需要指定對應料號（批次內有多筆料號，不可設為共用）：' . implode('、', $bad);
        } catch (PDOException $e) { return null; }
    }

    // 單筆新增/編輯訂單（or_new/or_update，非OP轉訂單批次）：存檔後把「共用附件」同步給相同訂單編號
    // （Order_oo）底下的其他料號訂單（使用者明確要求，2026-08-12）。判定共用的方式：附件所勾的類別只要
    // 都不是「需綁定料號」的類別（order_attach_cat_lib.php）＝視為共用附件，該訂單編號底下每一張料號訂單
    // 都要看得到；只要勾到需綁定料號的類別、**或這份檔案已經自己指定了 linked_part_no**＝維持只掛在原本
    // 那張訂單，不做同步（後者是 2026-09-11 補的，見下方迴圈內註解）。
    // 雙向同步：既有訂單新掛上共用附件時要補給其他料號；新建的訂單也要補上該訂單編號既有的共用附件。
    // 同一實體檔案(filename)用多筆 order_attachments 列參照到不同 order_id，不複製實體檔（比照OP轉訂單既有作法）。
    function eg_order_attach_sync_shared_by_orderno(PDO $db, string $orderNo): void {
        $orderNo = trim($orderNo);
        if ($orderNo === '') return;
        try {
            $reqIds = eg_oa_require_part_cat_ids($db);

            $oq = $db->prepare("SELECT Order_id, d_id FROM order_track WHERE Order_oo = ?");
            $oq->execute([$orderNo]);
            $orderRows = $oq->fetchAll(PDO::FETCH_ASSOC);
            $orderIds  = array_map(fn($r) => (int)$r['Order_id'], $orderRows);
            $partOfOrder = [];
            foreach ($orderRows as $r) { $partOfOrder[(int)$r['Order_id']] = (string)$r['d_id']; }
            if (count($orderIds) < 2) return; // 這個訂單編號目前只有一張訂單，沒有其他料號可同步

            $ph = implode(',', array_fill(0, count($orderIds), '?'));
            $aq = $db->prepare("SELECT order_id, filename, original_name, category_ids, file_size, uploaded_by, linked_part_no
                                 FROM order_attachments WHERE order_id IN ($ph) AND status='active'");
            $aq->execute($orderIds);
            $rows = $aq->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) return;

            // 依實體檔名(filename)分組：同一份檔案目前已經掛在哪些 order_id 底下、是否判定為共用附件
            $byFile = [];
            foreach ($rows as $r) {
                $fn = $r['filename'];
                if (!isset($byFile[$fn])) {
                    $catIds = array_values(array_filter(array_map('intval', explode(',', (string)$r['category_ids']))));
                    $shared = $catIds && !eg_oa_cats_need_part($r['category_ids'], $reqIds);
                    $byFile[$fn] = ['orders' => [], 'info' => $r, 'shared' => $shared, 'parts' => []];
                }
                // 綁定的料號：同一份實體檔的任一列有綁，整組就以那份綁定為準（連動出來的複本可能沒帶到）
                $ps = eg_oa_parts_decode($r['linked_part_no'] ?? null);
                if ($ps) $byFile[$fn]['parts'] = array_values(array_unique(array_merge($byFile[$fn]['parts'], $ps)));
                $byFile[$fn]['orders'][(int)$r['order_id']] = true;
            }

            $ins = $db->prepare("INSERT INTO order_attachments (order_id, filename, original_name, category_ids, file_size, uploaded_by, status, linked_part_no)
                                  VALUES (?,?,?,?,?,?,'active',?)");
            foreach ($byFile as $fn => $g) {
                $info = $g['info'];
                // 使用者明確要求的規則（2026-09-11）：
                //   ⑴ 有綁定料號 → 只連動到「被綁定的那些料號」的訂單，其他料號一律不連動
                //      （多料號綁定：客戶把好幾個料號的資料放在同一份檔案裡時，一份檔案本來就屬於好幾個料號）
                //   ⑵ 沒綁料號、但標籤設定為「需綁定料號」→ 完全不連動（等人去指定料號，否則原圖會散到別的料號）
                //   ⑶ 其餘（共用附件，例如一張客戶訂單涵蓋整張單的所有料號）→ 維持原本行為，每張訂單都掛
                // 這裡只「補上缺的」，永遠不刪任何一列；要拿掉掛載一律走 Order_Attachment_API 的 apply_parts
                // （使用者在料號挑選跳窗按下確定），避免自動同步把人工整理過的結果又洗掉。
                if ($g['parts']) {
                    $targets = [];
                    foreach ($orderIds as $oid) {
                        if (in_array($partOfOrder[$oid] ?? '', $g['parts'], true)) $targets[] = $oid;
                    }
                } elseif ($g['shared']) {
                    $targets = $orderIds;
                } else {
                    continue;
                }
                foreach ($targets as $oid) {
                    if (isset($g['orders'][$oid])) continue; // 這張訂單已經有了，不重複掛
                    $ins->execute([$oid, $fn, $info['original_name'], $info['category_ids'], $info['file_size'], $info['uploaded_by'],
                                   eg_oa_parts_encode($g['parts'])]);
                }
            }
        } catch (PDOException $e) { /* order_attachments 尚未建表（該功能尚未使用過）：略過 */ }
    }

    // OP轉訂單用：把報價項目 process_notes（逗號分隔 sub_tag_id）轉成製程名稱字串（・連接）
    function eg_process_names_for(PDO $db, ?string $process_notes): string {
        if (empty($process_notes)) return '';
        $ids = [];
        foreach (explode(',', $process_notes) as $sid) {
            $sid = intval(trim($sid));
            if ($sid > 0) $ids[] = $sid;
        }
        if (empty($ids)) return '';
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $db->prepare("SELECT sub_tag_id, sub_tag_name FROM quotation_process_sub_tag WHERE sub_tag_id IN ($ph)");
        $st->execute($ids);
        $map = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $map[(int)$r['sub_tag_id']] = $r['sub_tag_name'];
        $names = [];
        foreach ($ids as $sid) { if (isset($map[$sid])) $names[] = $map[$sid]; }
        return implode('・', $names);
    }

    // ── 新增 ──────────────────────────────────────────────────────────
    // 相容舊表：is_urgent（急件旗標）自動補欄；頁面載入時也會補，這裡是存檔端點的保險，
    // 避免「欄位還沒建立就有人按存檔」時整張單存不進去。
    try { $db->query("SELECT is_urgent FROM order_track LIMIT 1"); }
    catch (Exception $_eUrg) {
        try { $db->exec("ALTER TABLE order_track ADD COLUMN is_urgent TINYINT(1) NOT NULL DEFAULT 0 COMMENT '急件=1；篩選批圖中時排最上方(多筆依接單日新到舊)，清單以淺暖粉紅底色標示'"); } catch (Exception $_eUrg2) {}
    }
    // 急件旗標（使用者明確要求，2026-09-03）：只收 0/1，權限沿用本區塊上方的 ot_edit 守門。
    $isUrgent = (!empty($_POST['is_urgent']) && $_POST['is_urgent'] !== '0') ? 1 : 0;

    // 相容舊表：from_stock（出庫存旗標，2026-11-25）自動補欄；出庫存的訂單不開 BOM，不列入「未開BOM」篩選。
    // 有送這個欄位才更新（沒送＝舊呼叫端，維持原值）；新增時沒送＝0。
    try { $db->query("SELECT from_stock FROM order_track LIMIT 1"); }
    catch (Exception $_eFs) {
        try { $db->exec("ALTER TABLE order_track ADD COLUMN from_stock TINYINT(1) NOT NULL DEFAULT 0 COMMENT '出庫存=1（從庫存出貨、不開BOM；不列入未開BOM篩選）'"); } catch (Exception $_eFs2) {}
    }
    $hasFromStock = array_key_exists('from_stock', $_POST);
    $fromStock    = (!empty($_POST['from_stock']) && $_POST['from_stock'] !== '0') ? 1 : 0;

    // 相容舊表：need_design_draw／need_sample_draw（需設計繪圖／由樣品繪圖旗標）自動補欄（2026-10-07）。
    try { $db->query("SELECT need_design_draw, need_sample_draw FROM order_track LIMIT 1"); }
    catch (Exception $_eNd) {
        try { $db->exec("ALTER TABLE order_track ADD COLUMN need_design_draw TINYINT(1) NOT NULL DEFAULT 0 COMMENT '需設計繪圖=1；清單製程欄下方顯示提示'"); } catch (Exception $_eNd2) {}
        try { $db->exec("ALTER TABLE order_track ADD COLUMN need_sample_draw TINYINT(1) NOT NULL DEFAULT 0 COMMENT '由樣品繪圖=1；清單製程欄下方顯示提示'"); } catch (Exception $_eNd3) {}
    }
    // 需設計繪圖／由樣品繪圖：與急件旗標同一種「純標記」性質，只收 0/1，不另驗權限
    // （按鈕本身有沒有出現才是權限控管重點，見 views/Sales/NewOrder_Track.php 的
    //  $can_need_design_draw／$can_sample_draw；未勾功能碼的人前端連按鈕都看不到）。
    $needDesignDraw = (!empty($_POST['need_design_draw']) && $_POST['need_design_draw'] !== '0') ? 1 : 0;
    $needSampleDraw = (!empty($_POST['need_sample_draw']) && $_POST['need_sample_draw'] !== '0') ? 1 : 0;
    // 兩者互斥（使用者要求「是則一點選，也可不點選」）：前端已做單向關閉，這裡同規則再擋一次
    // （鐵律8），萬一兩個都送 1（例如繞過前端直打 API），一律保留「需設計繪圖」優先。
    if ($needDesignDraw && $needSampleDraw) { $needSampleDraw = 0; }

    // ── 稽核製程標籤（2026-10-02 使用者交辦）──────────────────────────────
    // 前端在跳窗標題右側讓使用者點選，這裡用同一套規則再驗一次（鐵律8）。
    // 兩個刻意這樣做的地方：
    //  1)【沒送這個欄位＝不要動它】用 array_key_exists 判，而不是判空字串。送空字串才是
    //     「使用者刻意清掉標籤」；完全沒送多半是別的呼叫端（本專案踩過好幾次同一個坑）。
    //  2)【必選是管理員開關】ot_astag_require_save() 預設 false，所以沒開之前完全不影響任何人。
    //     驗證一定要在 INSERT/UPDATE **之前**做，不然會先建出訂單再回失敗。
    $asTagSent  = array_key_exists('as_tag_id', $_POST);
    $asTagId    = $asTagSent ? (int)($_POST['as_tag_id'] ?? 0) : 0;
    $asTagScope = $asTagSent ? trim((string)($_POST['as_tag_scope'] ?? '')) : '';
    $asTagCheck = ['ok' => true, 'msg' => '', 'tag_id' => 0, 'scope' => ''];
    if ($asTagSent) {
        $__asReq = false;
        try { $__asReq = ot_astag_require_save($db); } catch (Throwable $e) { $__asReq = false; }
        $asTagCheck = ot_astag_validate($db, $asTagId, $asTagScope, $clientNameId, !$__asReq,
                                        isset($_POST['or_update']) ? intval($_POST['Order_id'] ?? 0) : 0);
    }

    // 銑3孔+打PIN 設定／查詢（2026-10-28）：設定只有管理員能存；查詢只讀。
    if (($_POST['action'] ?? '') === 'millpin_cfg_save') {
        if (!ot_is_admin($db, $_ot_uid)) { http_response_code(403); echo json_encode(['success' => false, 'message' => '只有管理員可以設定。']); exit; }
        $ids = json_decode((string)($_POST['client_ids'] ?? '[]'), true);
        [$ok, $msg, $cfg] = omp_cfg_save($db, is_array($ids) ? $ids : [], $_POST['price'] ?? '', (string)$_ot_uid);
        echo json_encode($ok ? ['success' => true, 'cfg' => $cfg] : ['success' => false, 'message' => $msg]);
        exit;
    }
    if (($_POST['action'] ?? '') === 'millpin_info') {
        ot_require_feature($db, $_ot_uid, 'ot_edit');
        echo json_encode(['success' => true, 'pair' => omp_pair_of($db, intval($_POST['order_id'] ?? 0))]);
        exit;
    }

    // BOM篩選標示單獨存檔（2026-10-28）：編輯既有訂單時只想補標示，不必走整張訂單存檔——
    // 整張存檔會先過『客戶與料號是否一致』的檢查（全庫有近百張訂單的客戶與料號主檔客戶對不上），沒有改客戶權限者會被擋下。
    // 這裡只動標示這一個欄位，不碰客戶、料號與任何其他欄位，所以不需要那道檢查；權限仍要有 ot_edit。
    if (($_POST['action'] ?? '') === 'save_bom_filter_tag') {
        ot_require_feature($db, $_ot_uid, 'ot_edit');
        $__tagOid = intval($_POST['Order_id'] ?? 0);
        $__chk = $db->prepare('SELECT 1 FROM order_track WHERE Order_id = ?');
        $__chk->execute([$__tagOid]);
        if (!$__tagOid || !$__chk->fetchColumn()) { echo json_encode(['success' => false, 'message' => '找不到這張訂單']); exit; }
        ot_bom_filter_tag_save($db, $__tagOid);
        echo json_encode(['success' => true, 'tag' => (string)(ot_bom_filter_tag_clean($_POST['bom_filter_tag'] ?? '') ?? ''), 'message' => 'BOM篩選標示已儲存']);
        exit;
    }

    if (isset($_POST['or_new']) || isset($_POST['or_new_copy'])) {
        ot_require_feature($db, $_ot_uid, 'ot_edit');
        // 附件標籤鐵則：這批暫存附件全部設好標籤才能存檔，否則擋下（不建立訂單）
        $batchKey = trim($_POST['batch_key'] ?? '');
        if ($batchKey !== '') {
            $tagErr = eg_order_attach_check_tagged($db, "batch_key=? AND status='temp'", [$batchKey]);
            if ($tagErr !== null) { echo json_encode(['success' => false, 'message' => $tagErr]); exit; }
        }
        // 稽核製程標籤：不合法（或管理員已開必選卻沒選）就擋在建立訂單之前
        if (!$asTagCheck['ok']) { echo json_encode(['success' => false, 'message' => $asTagCheck['msg']]); exit; }
        // 是否檢附報告：新增一律必選「否」或至少一個報告項目（前端送 rpt_form=1 才驗，舊呼叫端不受影響）
        $__rptChk = orp_validate($db, true, 0);
        if (!$__rptChk['ok']) { echo json_encode(['success' => false, 'message' => $__rptChk['msg']]); exit; }
        // 銑3孔+打PIN：對手件料號不合格就擋在建立訂單之前（不會出現主訂單建了、對手件沒建）
        $__ompErr = omp_validate($db, $clientNameId, $dIdId, 0);
        if ($__ompErr !== null) { echo json_encode(['success' => false, 'message' => $__ompErr]); exit; }
        // 接單日不可為未來日期（以資料庫今天為準；PHP 時區是 UTC 會差一天）
        $__od = trim($_POST['orderindate'] ?? '');
        if ($__od !== '' && $__od > $db->query("SELECT CURDATE()")->fetchColumn()) {
            echo json_encode(['success' => false, 'message' => '接單日不可輸入未來日期']); exit;
        }
        $sql = "INSERT INTO order_track SET
                    Order_oo         = :OrderNo,
                    d_id             = :d_id,
                    Specification    = NULL,
                    Order_ps         = :Order_ps,
                    Client_name      = :Client_Name,
                    Qty              = :Qty,
                    Order_date       = :Order_date,
                    Delivery_date    = :Delivery_date,
                    Delivery_date_2  = NULL,
                    Delivery_date_3  = NULL,
                    C_order          = :Client_OrderNo,
                    Containers       = :Containers,
                    Sample           = :Sample,
                    JIG              = :JIG,
                    Processing_items = :Processing_items,
                    ate              = :ate,
                    ateGet           = :datepicker_ate,
                    drop_zone        = :drop_zone,
                    unit_price       = :unit_price,
                    quote_no         = :quote_no,
                    quote_item_id    = :quote_item_id,
                    Order_status     = NULL,
                    split_seq        = 1,
                    parent_order_id  = NULL,
                    Created_At       = NOW(),
                    Created_By       = :Created_By,
                    Client_name_ID   = :Client_name_ID,
                    is_urgent        = :is_urgent,
                    from_stock       = :from_stock,
                    need_design_draw = :need_design_draw,
                    need_sample_draw = :need_sample_draw,
                    d_id_ID          = :d_id_ID";
        $stmt = $db->prepare($sql);
        $stmt->bindParam(':OrderNo',          $_POST['OrderNo']);
        $stmt->bindParam(':d_id',             $_POST['d_id']);
        $stmt->bindParam(':Order_ps',         $_POST['Order_ps']);
        $stmt->bindParam(':Client_Name',      $_POST['Client_Name']);
        $stmt->bindParam(':Qty',              $_POST['Qty']);
        $stmt->bindParam(':Order_date',       $_POST['orderindate']);
        $stmt->bindParam(':Delivery_date',    $_POST['orderDdate']);
        $stmt->bindValue(':datepicker_ate',   !empty($_POST['datepicker_ate']) ? $_POST['datepicker_ate'] : null);
        $stmt->bindParam(':Client_OrderNo',   $_POST['Client_OrderNo']);
        $stmt->bindParam(':Containers',       $_POST['Containers']);
        $stmt->bindParam(':Sample',           $_POST['sample']);
        $stmt->bindParam(':JIG',              $_POST['jig']);
        $stmt->bindParam(':Processing_items', $_POST['Process']);
        $stmt->bindParam(':ate',              $_POST['ate']);
        $stmt->bindParam(':drop_zone',        $_POST['drop_zone']);
        $stmt->bindParam(':Created_By',       $_SESSION['id']);
        $stmt->bindParam(':Client_name_ID',   $clientNameId);
        $stmt->bindParam(':d_id_ID',          $dIdId);
        $stmt->bindValue(':unit_price',       $unitPrice);
        $stmt->bindValue(':quote_no',         $quoteNo);
        $stmt->bindValue(':quote_item_id',    $quoteItemId);
        $stmt->bindValue(':is_urgent',        $isUrgent, PDO::PARAM_INT);
        $stmt->bindValue(':from_stock',       $fromStock, PDO::PARAM_INT);
        $stmt->bindValue(':need_design_draw', $needDesignDraw, PDO::PARAM_INT);
        $stmt->bindValue(':need_sample_draw', $needSampleDraw, PDO::PARAM_INT);
        $stmt->execute();
        $newId = $db->lastInsertId();
        ot_bom_filter_tag_save($db, (int)$newId);
        orp_apply($db, (int)$newId, $__rptChk, $_ot_uid);
        // 稽核製程標籤：寫入一律走 ot_astag_apply_to_order()（唯一寫入點，順便留下設定人與時間）
        if ($asTagSent && (int)$asTagCheck['tag_id'] > 0) {
            ot_astag_apply_to_order($db, (int)$newId, $asTagCheck['tag_id'], $asTagCheck['scope'], $_ot_uid, 'form');
        }
        // 新增訂單附件暫存轉正：畫面開啟時前端產生 batch_key，存檔前上傳的附件先存 temp，這裡歸給剛建立的訂單
        if ($batchKey !== '') {
            eg_order_attach_promote_maps($db, $batchKey, (string)($_POST['OrderNo'] ?? ''));
            try {
                $db->prepare("UPDATE order_attachments SET order_id=?, status='active', expire_at=NULL, batch_key=NULL WHERE batch_key=? AND status='temp'")
                   ->execute([$newId, $batchKey]);
            } catch (PDOException $e) { /* order_attachments 尚未建表（該功能尚未使用過）：略過 */ }
        }
        // 共用附件同步：這張新訂單若跟既有訂單共用同一個訂單編號，雙向補齊共用附件（見上方函式說明）
        eg_order_attach_sync_shared_by_orderno($db, $_POST['OrderNo']);
        // 指定特定設計(技術)＝自動轉生管（設定在「指派設計」旁的齒輪；名單外不會有任何動作）
        $autoPm = ot_auto_pmget_apply($db, (int)$newId);
        $__mate = omp_apply($db, (int)$newId, (string)$_ot_uid);
        // 對手件與主訂單同訂單編號：共用附件（客戶訂單等不綁料號的類別）重新同步一次，對手件也看得到
        if ($__mate['created']) eg_order_attach_sync_shared_by_orderno($db, $_POST['OrderNo']);
        $__mateMsg = $__mate['created'] ? ('，並已同時建立對手件訂單（' . $__mate['part'] . '）') : '';
        if (omp_requested() && !$__mate['created']) $__mateMsg = '，但對手件訂單建立失敗，請手動新增';
        echo json_encode(['success' => true, 'new_order_id' => $newId, 'auto_pmget' => $autoPm, 'mate_order_id' => $__mate['order_id'], 'message' => (isset($_POST['or_new_copy']) ? '新增並複製成功' : '新增成功') . $__mateMsg]);
        exit;
    }

    // ── 更新 ──────────────────────────────────────────────────────────
    if (isset($_POST['or_update'])) {
        ot_require_feature($db, $_ot_uid, 'ot_edit');
        $editOrderId = intval($_POST['Order_id']);
        $editBatchKey = trim($_POST['batch_key'] ?? '');
        // 附件標籤鐵則：這張訂單既有的正式附件、以及這次編輯中新上傳尚未存檔的暫存附件，全部設好標籤才能存檔
        $tagErr = eg_order_attach_check_tagged($db, "order_id=? AND status='active'", [$editOrderId]);
        if ($tagErr === null && $editBatchKey !== '') {
            $tagErr = eg_order_attach_check_tagged($db, "batch_key=? AND status='temp'", [$editBatchKey]);
        }
        if ($tagErr !== null) { echo json_encode(['success' => false, 'message' => $tagErr]); exit; }

        $selStmt = $db->prepare("SELECT Delivery_date, Delivery_date_2, Order_oo, Client_name_ID, d_id_ID, Order_date FROM order_track WHERE Order_id = ?");
        $selStmt->execute([intval($_POST['Order_id'])]);
        $row = $selStmt->fetch(PDO::FETCH_ASSOC);
        // 接單日不可為未來日期；但沒改動的既有日期（舊資料可能已是未來）不擋，避免影響現有訂單編輯
        $__od = trim($_POST['orderindate'] ?? '');
        if ($__od !== '' && $__od !== substr((string)($row['Order_date'] ?? ''), 0, 10)
            && $__od > $db->query("SELECT CURDATE()")->fetchColumn()) {
            echo json_encode(['success' => false, 'message' => '接單日不可輸入未來日期']); exit;
        }
        $curDel  = $row['Delivery_date']  ?? '';
        $curDel2 = $row['Delivery_date_2'] ?? null;

        // ── 更改「已綁定料號訂單」的客戶：權限＋本人密碼解鎖守門（2026-09-03 使用者要求）──
        // 上方已把 $clientNameId 依料號的 d_setting.Customer_Id 覆寫過，所以「換客戶」實際上
        // 等同「把料號換成另一家客戶底下的料號」，這裡比對的就是覆寫後的最終值。
        // 只有「原本客戶與料號都已綁定、而這次換成不同客戶」才需要權限＋解鎖；補綁空客戶、
        // 未綁料號、客戶沒變等既有流程一律照舊（見 ot_client_change_guard 說明）。
        // 料號沒換時，客戶不可能是使用者換的（客戶由料號決定）：舊資料訂單客戶與料號主檔客戶不一致時，
        // 只是照舊被料號覆寫，不能被誤判成「更改客戶」而擋下（例：只改標籤存檔卻 403）。
        $__partUnchanged = !empty($row['d_id_ID']) && (int)$row['d_id_ID'] === (int)($dIdId ?? 0);
        $__ocGuard = $__partUnchanged
            ? ['ok' => true, 'msg' => '', 'changed' => false]
            : ot_client_change_guard($db, $_ot_uid, $editOrderId,
                                     $row['Client_name_ID'] ?? null, $row['d_id_ID'] ?? null, $clientNameId);
        if (!$__ocGuard['ok']) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => $__ocGuard['msg']]);
            exit;
        }

        // 稽核製程標籤：不合法（或管理員已開必選卻沒選）就擋在更新之前，一個欄位都不要動
        if (!$asTagCheck['ok']) { echo json_encode(['success' => false, 'message' => $asTagCheck['msg']]); exit; }

        // 是否檢附報告：舊訂單從未選過則不強迫補選；已選過就要維持有選
        $__rptChk = orp_validate($db, false, $editOrderId);
        if (!$__rptChk['ok']) { echo json_encode(['success' => false, 'message' => $__rptChk['msg']]); exit; }

        // 銑3孔+打PIN：對手件料號不合格就擋在更新之前
        $__ompErr = omp_validate($db, $clientNameId, $dIdId, $editOrderId);
        if ($__ompErr !== null) { echo json_encode(['success' => false, 'message' => $__ompErr]); exit; }

        $baseFields = "Order_oo=:OrderNo, d_id=:d_id, Specification=NULL,
                       Order_ps=:Order_ps, Client_name=:Client_Name, Qty=:Qty,
                       Order_date=:Order_date, C_order=:Client_OrderNo,
                       Containers=:Containers, Sample=:Sample, JIG=:JIG,
                       Processing_items=:Processing_items, ateGet=:datepicker_ate,
                       ate=:ate, drop_zone=:drop_zone,
                       unit_price=:unit_price, quote_no=:quote_no, quote_item_id=:quote_item_id,
                       Modified_By=:Modified_By, Modified_At=NOW(),
                       Client_name_ID=:Client_name_ID, d_id_ID=:d_id_ID,
                       is_urgent=:is_urgent,
                       need_design_draw=:need_design_draw, need_sample_draw=:need_sample_draw"
                       . ($hasFromStock ? ", from_stock=:from_stock" : "");

        if ($_POST['orderDdate'] !== $curDel) {
            $sql = "UPDATE order_track SET $baseFields,
                        Delivery_date=:newDel, Delivery_date_2=:newDel2, Delivery_date_3=:newDel3
                    WHERE Order_id=:Order_id";
            $newDel  = $_POST['orderDdate'];
            $newDel2 = $curDel;
            $newDel3 = !empty($curDel2) ? $curDel2 : null;
        } else {
            $sql = "UPDATE order_track SET $baseFields,
                        Delivery_date=:Delivery_date
                    WHERE Order_id=:Order_id";
        }

        $stmt = $db->prepare($sql);
        $stmt->bindParam(':OrderNo',          $_POST['OrderNo']);
        $stmt->bindParam(':d_id',             $_POST['d_id']);
        $__psMerged = ocr_ps_lock_merge($db, $editOrderId, $_POST['Order_ps'] ?? null);   // 已確認的料號提示（✔ 行）鎖定
        // 異常單補做自動建立的訂單：業務備註由系統寫入，一律維持資料庫原值（後端同規則再擋一次）
        try {
            require_once __DIR__ . '/../common/qab_remake_track_lib.php';
            if (!empty(qrt_auto_order_ids($db, [$editOrderId]))) {
                $__cur = $db->prepare("SELECT Order_ps FROM order_track WHERE Order_id=?");
                $__cur->execute([$editOrderId]);
                $__psMerged = $__cur->fetchColumn();
            }
        } catch (Throwable $e) {}
        $stmt->bindParam(':Order_ps',         $__psMerged);
        $stmt->bindParam(':Client_Name',      $_POST['Client_Name']);
        $stmt->bindParam(':Qty',              $_POST['Qty']);
        $stmt->bindParam(':Order_date',       $_POST['orderindate']);
        $stmt->bindParam(':Client_OrderNo',   $_POST['Client_OrderNo']);
        $stmt->bindParam(':Containers',       $_POST['Containers']);
        $stmt->bindParam(':Sample',           $_POST['sample']);
        $stmt->bindParam(':JIG',              $_POST['jig']);
        $stmt->bindParam(':Processing_items', $_POST['Process']);
        $stmt->bindParam(':ate',              $_POST['ate']);
        $stmt->bindValue(':datepicker_ate',   !empty($_POST['datepicker_ate']) ? $_POST['datepicker_ate'] : null);
        $stmt->bindParam(':drop_zone',        $_POST['drop_zone']);
        $stmt->bindParam(':Order_id',         $_POST['Order_id']);
        $stmt->bindParam(':Modified_By',      $_SESSION['id']);
        $stmt->bindParam(':Client_name_ID',   $clientNameId);
        $stmt->bindParam(':d_id_ID',          $dIdId);
        $stmt->bindValue(':unit_price',       $unitPrice);
        $stmt->bindValue(':quote_no',         $quoteNo);
        $stmt->bindValue(':quote_item_id',    $quoteItemId);
        $stmt->bindValue(':is_urgent',        $isUrgent, PDO::PARAM_INT);
        $stmt->bindValue(':need_design_draw', $needDesignDraw, PDO::PARAM_INT);
        $stmt->bindValue(':need_sample_draw', $needSampleDraw, PDO::PARAM_INT);
        if ($hasFromStock) $stmt->bindValue(':from_stock', $fromStock, PDO::PARAM_INT);

        if ($_POST['orderDdate'] !== $curDel) {
            $stmt->bindParam(':newDel',  $newDel);
            $stmt->bindParam(':newDel2', $newDel2);
            $stmt->bindParam(':newDel3', $newDel3);
        } else {
            $stmt->bindParam(':Delivery_date', $_POST['orderDdate']);
        }
        $stmt->execute();
        // BOM篩選標示：沒送這個欄位＝不要動它（舊畫面／別的呼叫端不會把它洗掉）
        ot_bom_filter_tag_save($db, $editOrderId);
        orp_apply($db, $editOrderId, $__rptChk, $_ot_uid);
        // 稽核製程標籤：沒送這個欄位＝不要動它（見上方 $asTagSent 的說明）
        if ($asTagSent) {
            ot_astag_apply_to_order($db, $editOrderId, (int)$asTagCheck['tag_id'], (string)$asTagCheck['scope'], $_ot_uid, 'form');
        }
        // 客戶真的被換掉時留稽核，並清掉這張訂單的解鎖狀態（下次要再改就得重新輸入本人密碼）
        if (!empty($__ocGuard['changed'])) {
            ot_client_change_audit($db, $_ot_uid, $editOrderId, (string)($row['Order_oo'] ?? ''),
                                   $row['Client_name_ID'] ?? '', $clientNameId, $row['d_id_ID'] ?? '', $dIdId);
            ot_client_unlock_clear($_ot_uid, $editOrderId);
        }
        // 編輯訂單附件暫存轉正：這次編輯中上傳的附件先存 temp，按下更新才歸給這張既有訂單；
        // 沒按更新就關閉視窗＝暫存到期(3天)自動清除，不會憑空掛到訂單上
        if ($editBatchKey !== '') {
            try {
                $db->prepare("UPDATE order_attachments SET order_id=?, status='active', expire_at=NULL, batch_key=NULL WHERE batch_key=? AND status='temp'")
                   ->execute([$editOrderId, $editBatchKey]);
            } catch (PDOException $e) { /* order_attachments 尚未建表（該功能尚未使用過）：略過 */ }
        }
        // 共用附件同步：這張訂單若跟其他料號訂單共用同一個訂單編號，雙向補齊共用附件（見上方函式說明）
        eg_order_attach_sync_shared_by_orderno($db, $_POST['OrderNo']);
        // 指定特定設計(技術)＝自動轉生管；改成名單外的設計人員時，系統自動蓋的轉生管日會自動退回
        $autoPm = ot_auto_pmget_apply($db, $editOrderId);
        // 這張訂單的製程已不含「銑3孔+打PIN」＝解除與對手件的結合（之後兩張都可以各自刪除）
        omp_pair_active($db, $editOrderId);
        $__mate = omp_apply($db, $editOrderId, (string)$_ot_uid);
        if ($__mate['created']) eg_order_attach_sync_shared_by_orderno($db, $_POST['OrderNo']);
        $__mateMsg = $__mate['created'] ? ('，並已同時建立對手件訂單（' . $__mate['part'] . '）') : '';
        if (omp_requested() && !$__mate['created'] && !omp_pair_of($db, $editOrderId)) $__mateMsg = '，但對手件訂單建立失敗，請手動新增';
        echo json_encode(['success' => true, 'auto_pmget' => $autoPm, 'mate_order_id' => $__mate['order_id'], 'message' => '更新成功' . $__mateMsg]);
        exit;
    }

    // ── 刪除主訂單 ────────────────────────────────────────────────────
    if (isset($_POST['del_order_track'])) {
        ot_require_feature($db, $_ot_uid, 'ot_delete');
        $delId = intval($_POST['Order_id']);
        // 銑3孔+打PIN 對手件：兩張訂單的製程都還含此字樣＝仍結合中，不能單獨刪除。
        // 要嘛先把其中一張的製程改掉（解除結合），要嘛兩張一起刪（delete_pair=1）。
        $__pair = omp_pair_active($db, $delId);
        $delTargets = [$delId];
        if ($__pair) {
            if ((string)($_POST['delete_pair'] ?? '') !== '1') {
                echo json_encode(['success' => false, 'code' => 'MILLPIN_PAIR',
                    'message' => '此訂單與訂單 ' . $__pair['other_oo'] . '（' . $__pair['other_part'] . '）以「' . OMP_LABEL . '」結合，不能單獨刪除。',
                    'other_order_id' => $__pair['other_order_id'], 'other_oo' => $__pair['other_oo'], 'other_part' => $__pair['other_part']]);
                exit;
            }
            $delTargets[] = (int)$__pair['other_order_id'];
        }
        // 異常單報廢後「補做」自動建立的訂單：刪除一定要填原因，刪除後該異常單改顯示「報廢不補」（2026-11-05）
        $__rmk = [];
        try {
            require_once __DIR__ . '/../common/qa_abnormal_lib.php';
            foreach ($delTargets as $__t) { $__r = qab_remake_by_new_order($db, (int)$__t); if ($__r) $__rmk[(int)$__t] = $__r; }
        } catch (Throwable $e) { $__rmk = []; }
        $__rmkReason = trim((string)($_POST['qab_reason'] ?? ''));
        if ($__rmk && $__rmkReason === '') {
            $__first = reset($__rmk);
            echo json_encode(['success' => false, 'code' => 'QAB_REMAKE_REASON',
                'message' => '這張訂單是異常單 ' . $__first['abnormal_order_no'] . ' 判定報廢後，由業務回填「補做」自動建立的訂單。刪除必須填寫原因，刪除後該異常單會改顯示「報廢不補」。']);
            exit;
        }
        $db->beginTransaction();
        foreach ($delTargets as $delId) {
            // 收集本單＋子批次ID，作廢其變更單並連動移除通知（政策A）
            $ids = [$delId];
            $cq = $db->prepare("SELECT Order_id FROM order_track WHERE parent_order_id = ?");
            $cq->execute([$delId]);
            foreach ($cq->fetchAll(PDO::FETCH_COLUMN) as $cid) $ids[] = (int)$cid;
            $onoq = $db->prepare("SELECT Order_oo FROM order_track WHERE Order_id = ?");
            $onoq->execute([$delId]);
            $orderNo = (string)$onoq->fetchColumn();
            $voided = eg_void_order_changes($db, $ids, '訂單刪除（單號 ' . ($orderNo !== '' ? $orderNo : $delId) . '）');
            // 先刪子批次，再刪主訂單
            $db->prepare("DELETE FROM order_track WHERE parent_order_id = ?")->execute([$delId]);
            $db->prepare("DELETE FROM order_track WHERE Order_id = ?")->execute([$delId]);
            $db->prepare("DELETE FROM order_mill_pin WHERE main_order_id = ? OR mate_order_id = ?")->execute([$delId, $delId]);
        }
        $db->commit();
        foreach ($__rmk as $__t => $__r) qab_remake_on_order_deleted($db, (int)$__t, $__rmkReason, (int)$_ot_uid);
        echo json_encode(['success' => true, 'message' => '刪除完成', 'voided_changes' => $voided, 'deleted_pair' => count($delTargets) > 1]);
        exit;
    }

    // ── 重設 ──────────────────────────────────────────────────────────
    if (isset($_POST['resetpSetting'])) {
        session_unset();
        header("Location: ../../views/Sales/NewOrder_Track.php");
        exit;
    }

    // =====================================================================
    // ── 拆批：查詢子批次清單 ─────────────────────────────────────────────
    // =====================================================================
    if (isset($_POST['action']) && $_POST['action'] === 'get_splits') {
        $parentId = intval($_POST['parent_order_id'] ?? 0);
        if (!$parentId) { echo json_encode(['success' => false, 'message' => '未指定主訂單ID']); exit; }

        $stmtP = $db->prepare("SELECT Order_id, Order_oo, d_id, Qty, DATE_FORMAT(Delivery_date,'%Y-%m-%d') AS Delivery_date FROM order_track WHERE Order_id = ? AND (parent_order_id IS NULL OR parent_order_id = 0)");
        $stmtP->execute([$parentId]);
        $parent = $stmtP->fetch(PDO::FETCH_ASSOC);
        if (!$parent) { echo json_encode(['success' => false, 'message' => '找不到主訂單']); exit; }

        $stmtS = $db->prepare("SELECT Order_id, split_seq, DATE_FORMAT(Delivery_date,'%Y-%m-%d') AS delivery_fmt, Qty, Order_ps
                                FROM order_track
                                WHERE parent_order_id = ?
                                ORDER BY Delivery_date ASC, split_seq ASC");
        $stmtS->execute([$parentId]);
        $splits = $stmtS->fetchAll(PDO::FETCH_ASSOC);

        $usedQty = array_sum(array_column($splits, 'Qty'));

        echo json_encode([
            'success'   => true,
            'parent'    => $parent,
            'splits'    => $splits,
            'used_qty'  => $usedQty,
            'remaining' => $parent['Qty'] - $usedQty,
        ]);
        exit;
    }

    // =====================================================================
    // ── 拆批：新增一筆子批次 ─────────────────────────────────────────────
    // =====================================================================
    if (isset($_POST['action']) && $_POST['action'] === 'add_split') {
        ot_require_feature($db, $_ot_uid, 'ot_edit');
        $parentId  = intval($_POST['parent_order_id'] ?? 0);
        $splitQty  = intval($_POST['split_qty'] ?? 0);
        $splitDate = trim($_POST['split_date'] ?? '');
        $splitPs   = trim($_POST['split_ps'] ?? '');
        $userId    = $_SESSION['id'] ?? 0;

        if (!$parentId) { echo json_encode(['success' => false, 'message' => '未指定主訂單ID']); exit; }
        if ($splitQty <= 0) { echo json_encode(['success' => false, 'message' => '數量必須大於0']); exit; }
        if (empty($splitDate)) { echo json_encode(['success' => false, 'message' => '請選擇交期']); exit; }

        $db->beginTransaction();

        $stmtP = $db->prepare("SELECT * FROM order_track WHERE Order_id = ? AND (parent_order_id IS NULL OR parent_order_id = 0) FOR UPDATE");
        $stmtP->execute([$parentId]);
        $parent = $stmtP->fetch(PDO::FETCH_ASSOC);
        if (!$parent) { $db->rollBack(); echo json_encode(['success' => false, 'message' => '找不到主訂單']); exit; }

        $stmtUsed = $db->prepare("SELECT COALESCE(SUM(Qty),0) FROM order_track WHERE parent_order_id = ?");
        $stmtUsed->execute([$parentId]);
        $usedQty = (int)$stmtUsed->fetchColumn();

        if ($usedQty + $splitQty > $parent['Qty']) {
            $db->rollBack();
            echo json_encode(['success' => false, 'message' => '子批次數量總和 ('.($usedQty+$splitQty).') 超過主訂單數量 ('.$parent['Qty'].')']);
            exit;
        }

        $stmtSeq = $db->prepare("SELECT COALESCE(MAX(split_seq),1)+1 FROM order_track WHERE parent_order_id = ?");
        $stmtSeq->execute([$parentId]);
        $nextSeq = (int)$stmtSeq->fetchColumn();

        $stmtIns = $db->prepare("INSERT INTO order_track SET
            Order_oo=:Order_oo, d_id=:d_id, Specification=NULL,
            Order_ps=:Order_ps, Client_name=:Client_name, Qty=:Qty,
            Order_date=:Order_date, Delivery_date=:Delivery_date,
            C_order=:C_order, Containers=:Containers,
            Processing_items=:Processing_items, ate=:ate, ateGet=:ateGet,
            drop_zone=:drop_zone, unit_price=:unit_price, quote_no=:quote_no,
            Order_status=NULL, split_seq=:split_seq, parent_order_id=:parent_order_id,
            Client_name_ID=:Client_name_ID, d_id_ID=:d_id_ID,
            Created_At=NOW(), Created_By=:Created_By");
        $stmtIns->execute([
            ':Order_oo'         => $parent['Order_oo'],
            ':d_id'             => $parent['d_id'],
            ':Order_ps'         => $splitPs !== '' ? $splitPs : null,
            ':Client_name'      => $parent['Client_name'],
            ':Qty'              => $splitQty,
            ':Order_date'       => $parent['Order_date'],
            ':Delivery_date'    => $splitDate,
            ':C_order'          => $parent['C_order'],
            ':Containers'       => $parent['Containers'],
            ':Processing_items' => $parent['Processing_items'],
            ':ate'              => $parent['ate'],
            ':ateGet'           => $parent['ateGet'],
            ':drop_zone'        => $parent['drop_zone'],
            ':unit_price'       => $parent['unit_price'],
            ':quote_no'         => $parent['quote_no'],
            ':split_seq'        => $nextSeq,
            ':parent_order_id'  => $parentId,
            ':Client_name_ID'   => $parent['Client_name_ID'],
            ':d_id_ID'          => $parent['d_id_ID'],
            ':Created_By'       => $userId,
        ]);
        $splitNewId = (int)$db->lastInsertId();
        $db->commit();
        // 稽核製程標籤：拆批只是把同一張單的交期拆開，AS 認定本來就跟母訂單一樣，直接沿用。
        // 刻意放在 commit() 之後——ot_astag_apply_to_order() 裡會呼叫 ot_astag_ensure_schema()，
        // 而 DDL 在交易中會造成隱式 commit（本專案已踩過兩次）。失敗也不可以害拆批跟著失敗。
        try { ot_astag_inherit($db, $parentId, $splitNewId, $userId); } catch (Throwable $eAsTag) {}
        echo json_encode(['success' => true, 'message' => '子批次新增成功']);
        exit;
    }

    // =====================================================================
    // ── 拆批：更新單筆子批次 ─────────────────────────────────────────────
    // =====================================================================
    if (isset($_POST['action']) && $_POST['action'] === 'update_split') {
        ot_require_feature($db, $_ot_uid, 'ot_edit');
        $splitId   = intval($_POST['split_order_id'] ?? 0);
        $splitQty  = intval($_POST['split_qty'] ?? 0);
        $splitDate = trim($_POST['split_date'] ?? '');
        $splitPs   = trim($_POST['split_ps'] ?? '');
        $userId    = $_SESSION['id'] ?? 0;

        if (!$splitId) { echo json_encode(['success' => false, 'message' => '未指定子批次ID']); exit; }
        if ($splitQty <= 0) { echo json_encode(['success' => false, 'message' => '數量必須大於0']); exit; }
        if (empty($splitDate)) { echo json_encode(['success' => false, 'message' => '請選擇交期']); exit; }

        $db->beginTransaction();

        $stmtSel = $db->prepare("SELECT * FROM order_track WHERE Order_id = ? AND parent_order_id IS NOT NULL FOR UPDATE");
        $stmtSel->execute([$splitId]);
        $split = $stmtSel->fetch(PDO::FETCH_ASSOC);
        if (!$split) { $db->rollBack(); echo json_encode(['success' => false, 'message' => '找不到子批次']); exit; }

        $parentId = $split['parent_order_id'];
        $stmtPQty = $db->prepare("SELECT Qty FROM order_track WHERE Order_id = ?");
        $stmtPQty->execute([$parentId]);
        $parentQty = (int)$stmtPQty->fetchColumn();

        $stmtOther = $db->prepare("SELECT COALESCE(SUM(Qty),0) FROM order_track WHERE parent_order_id = ? AND Order_id != ?");
        $stmtOther->execute([$parentId, $splitId]);
        $otherQty = (int)$stmtOther->fetchColumn();

        if ($otherQty + $splitQty > $parentQty) {
            $db->rollBack();
            echo json_encode(['success' => false, 'message' => '更新後子批次總和 ('.($otherQty+$splitQty).') 超過主訂單數量 ('.$parentQty.')']);
            exit;
        }

        $db->prepare("UPDATE order_track SET Qty=:Qty, Delivery_date=:Delivery_date, Order_ps=:Order_ps, Modified_By=:uid, Modified_At=NOW() WHERE Order_id=:oid AND parent_order_id IS NOT NULL")
           ->execute([':Qty'=>$splitQty,':Delivery_date'=>$splitDate,':Order_ps'=>$splitPs!==''?$splitPs:null,':uid'=>$userId,':oid'=>$splitId]);
        $db->commit();
        echo json_encode(['success' => true, 'message' => '子批次更新成功']);
        exit;
    }

    // =====================================================================
    // ── 拆批：刪除單筆子批次 ─────────────────────────────────────────────
    // =====================================================================
    if (isset($_POST['action']) && $_POST['action'] === 'delete_split') {
        ot_require_feature($db, $_ot_uid, 'ot_edit');
        $splitId = intval($_POST['split_order_id'] ?? 0);
        if (!$splitId) { echo json_encode(['success' => false, 'message' => '未指定子批次ID']); exit; }

        $stmtChk = $db->prepare("SELECT Order_id, Order_oo FROM order_track WHERE Order_id = ? AND parent_order_id IS NOT NULL");
        $stmtChk->execute([$splitId]);
        $splitRow = $stmtChk->fetch(PDO::FETCH_ASSOC);
        if (!$splitRow) { echo json_encode(['success' => false, 'message' => '找不到子批次']); exit; }

        $db->beginTransaction();
        eg_void_order_changes($db, [$splitId], '子批次刪除（單號 ' . (($splitRow['Order_oo'] ?? '') !== '' ? $splitRow['Order_oo'] : $splitId) . '）');
        $db->prepare("DELETE FROM order_track WHERE Order_id = ? AND parent_order_id IS NOT NULL")->execute([$splitId]);
        $db->commit();
        echo json_encode(['success' => true, 'message' => '子批次已刪除']);
        exit;
    }

    // =====================================================================
    // ── 拆批：刪除所有子批次（撤銷全部拆批）────────────────────────────────
    // =====================================================================
    if (isset($_POST['action']) && $_POST['action'] === 'delete_all_splits') {
        ot_require_feature($db, $_ot_uid, 'ot_edit');
        $parentId = intval($_POST['parent_order_id'] ?? 0);
        if (!$parentId) { echo json_encode(['success' => false, 'message' => '未指定主訂單ID']); exit; }

        $stmtChk = $db->prepare("SELECT Order_id FROM order_track WHERE Order_id = ? AND (parent_order_id IS NULL OR parent_order_id = 0)");
        $stmtChk->execute([$parentId]);
        if (!$stmtChk->fetch()) { echo json_encode(['success' => false, 'message' => '找不到主訂單']); exit; }

        $db->beginTransaction();
        $sq = $db->prepare("SELECT Order_id FROM order_track WHERE parent_order_id = ?");
        $sq->execute([$parentId]);
        $splitIds = array_map('intval', $sq->fetchAll(PDO::FETCH_COLUMN));
        eg_void_order_changes($db, $splitIds, '撤銷拆批刪除子批次（主訂單ID ' . $parentId . '）');
        $stmtDel = $db->prepare("DELETE FROM order_track WHERE parent_order_id = ?");
        $stmtDel->execute([$parentId]);
        $n = $stmtDel->rowCount();
        $db->commit();
        echo json_encode(['success' => true, 'message' => "已刪除 {$n} 筆子批次", 'deleted_count' => $n]);
        exit;
    }

    // =====================================================================
    // ── 組合件：自動展開子件訂單 ─────────────────────────────────────────
    //    依 d_setting_bom 為母訂單料號的每個子件各建一筆訂單：
    //    同單號/接單日/交期，數量＝母單數量×每組用量(無條件進位)，
    //    assembly_parent_order_id 標記來源母訂單（與拆批 parent_order_id 無關）
    // =====================================================================
    if (isset($_POST['action']) && $_POST['action'] === 'expand_assembly_children') {
        ot_require_feature($db, $_ot_uid, 'ot_edit');
        $parentId = intval($_POST['parent_order_id'] ?? 0);
        if (!$parentId) { echo json_encode(['success' => false, 'message' => '未指定母訂單ID']); exit; }
        $userId = $_SESSION['id'] ?? 0;

        $db->beginTransaction();

        $ps = $db->prepare("SELECT * FROM order_track WHERE Order_id = ? FOR UPDATE");
        $ps->execute([$parentId]);
        $parent = $ps->fetch(PDO::FETCH_ASSOC);
        if (!$parent) { $db->rollBack(); echo json_encode(['success' => false, 'message' => '找不到母訂單']); exit; }
        if (empty($parent['d_id_ID'])) { $db->rollBack(); echo json_encode(['success' => false, 'message' => '母訂單尚未綁定料號ID，無法展開']); exit; }

        $as = $db->prepare("SELECT Is_Assembly FROM d_setting WHERE d_id = ?");
        $as->execute([intval($parent['d_id_ID'])]);
        if (intval($as->fetchColumn()) !== 1) { $db->rollBack(); echo json_encode(['success' => false, 'message' => '母訂單料號不是組合件']); exit; }

        // 防重複展開：本單已建立過子件訂單則拒絕
        $ck = $db->prepare("SELECT COUNT(*) FROM order_track WHERE assembly_parent_order_id = ?");
        $ck->execute([$parentId]);
        if ((int)$ck->fetchColumn() > 0) { $db->rollBack(); echo json_encode(['success' => false, 'message' => '此訂單已展開過子件訂單，請勿重複展開']); exit; }

        $bs = $db->prepare("SELECT b.child_d_id, b.standard_qty, d.D_Setting_Id, d.Spec_No, d.Customer_Id, c.customer AS child_customer_name
                            FROM d_setting_bom b
                            JOIN d_setting d ON d.d_id = b.child_d_id
                            LEFT JOIN customer_list c ON c.customer_id = d.Customer_Id
                            WHERE b.parent_d_id = ? ORDER BY b.bom_id ASC");
        $bs->execute([intval($parent['d_id_ID'])]);
        $bomRows = $bs->fetchAll(PDO::FETCH_ASSOC);
        if (empty($bomRows)) { $db->rollBack(); echo json_encode(['success' => false, 'message' => '此組合件尚未建立 BOM 子件資料']); exit; }

        $ins = $db->prepare("INSERT INTO order_track SET
            Order_oo=:Order_oo, d_id=:d_id, Specification=NULL, Order_ps=:Order_ps,
            Client_name=:Client_name, Qty=:Qty,
            Order_date=:Order_date, Delivery_date=:Delivery_date,
            C_order=:C_order, Processing_items=:Processing_items,
            ate=:ate, ateGet=:ateGet, ateNote=:ateNote,
            Order_status=NULL, split_seq=1, parent_order_id=NULL,
            assembly_parent_order_id=:asm_parent,
            Client_name_ID=:Client_name_ID, d_id_ID=:d_id_ID,
            Created_At=NOW(), Created_By=:Created_By");

        $created = 0;
        $newIds  = [];
        foreach ($bomRows as $b) {
            $stdQty = floatval($b['standard_qty']);
            $qty = (int)ceil(floatval($parent['Qty']) * $stdQty);
            if ($qty <= 0) continue;
            // 客戶由子件料號決定；子件無綁定客戶則沿用母訂單客戶
            $cid   = !empty($b['Customer_Id']) ? $b['Customer_Id'] : $parent['Client_name_ID'];
            $cname = (!empty($b['Customer_Id']) && !empty($b['child_customer_name'])) ? $b['child_customer_name'] : $parent['Client_name'];
            $stdQtyDisp = rtrim(rtrim(number_format($stdQty, 2, '.', ''), '0'), '.');
            $ins->execute([
                ':Order_oo'         => $parent['Order_oo'],
                ':d_id'             => $b['D_Setting_Id'],
                ':Order_ps'         => '由組合件 ' . $parent['d_id'] . ' 訂單自動展開（每組用量 ' . $stdQtyDisp . '）',
                ':Client_name'      => $cname,
                ':Qty'              => $qty,
                ':Order_date'       => $parent['Order_date'],
                ':Delivery_date'    => $parent['Delivery_date'],
                ':C_order'          => $parent['C_order'],
                ':Processing_items' => '全製',
                ':ate'              => $parent['ate'],
                ':ateGet'           => $parent['ateGet'],
                ':ateNote'          => $parent['ateNote'],
                ':asm_parent'       => $parentId,
                ':Client_name_ID'   => $cid,
                ':d_id_ID'          => intval($b['child_d_id']),
                ':Created_By'       => $userId,
            ]);
            $newIds[] = (int)$db->lastInsertId();
            $created++;
        }
        $db->commit();
        // 子件訂單帶入母單的稽核製程標籤（母單沒設定就不動）。一定要放在 commit() 之後：
        // 寫入函式內會確認資料表結構（DDL 會隱式 commit 掉外層交易）。
        foreach ($newIds as $nid) {
            try { ot_astag_inherit($db, $parentId, $nid, (int)$userId); } catch (Throwable $eAsTag) {}
        }
        ocr_ack_inherit_to_children($db, $parentId);   // 母單已確認過的客戶提醒／料號提示，子件不再要求確認
        echo json_encode(['success' => true, 'created_count' => $created, 'message' => "已自動建立 {$created} 筆子件訂單"]);
        exit;
    }

    // =====================================================================
    // ── OP轉訂單：批次由報價單項目建立訂單 ──────────────────────────────────
    // =====================================================================
    if (isset($_POST['action']) && $_POST['action'] === 'create_orders_from_quotes') {
        ot_require_feature($db, $_ot_uid, 'ot_op_convert');
        $userId = $_SESSION['id'] ?? 0;
        $items = json_decode($_POST['items'] ?? '', true);
        if (!is_array($items) || empty($items)) {
            echo json_encode(['success' => false, 'message' => '未提供任何要轉單的料號項目']); exit;
        }

        // 附件標籤鐵則：這批暫存附件全部設好標籤才能建單，否則整批擋下（不建立任何一筆訂單）
        $opBatchKey = trim($_POST['batch_key'] ?? '');
        if ($opBatchKey !== '') {
            $tagErr = eg_order_attach_check_tagged($db, "batch_key=? AND status='temp'", [$opBatchKey]);
            if ($tagErr !== null) { echo json_encode(['success' => false, 'message' => $tagErr]); exit; }

            // 批次內若真的有多種料號，沿用報價單「必備類別，需連結單一料號」的設定，這些類別不可設為共用
            $quoteItemIds = array_values(array_filter(array_map(fn($r) => intval($r['quote_item_id'] ?? 0), $items)));
            if ($quoteItemIds) {
                $phQ = implode(',', array_fill(0, count($quoteItemIds), '?'));
                $dpStmt = $db->prepare("SELECT COUNT(DISTINCT d_setting_d_id) FROM quotation_item WHERE item_id IN ($phQ)");
                $dpStmt->execute($quoteItemIds);
                $distinctParts = (int)$dpStmt->fetchColumn();
                if ($distinctParts > 1) {
                    $reqErr = eg_order_attach_check_required_part($db, $opBatchKey);
                    if ($reqErr !== null) { echo json_encode(['success' => false, 'message' => $reqErr]); exit; }
                }
            }
        }

        // 相容舊表：order_track.qty_over_range（轉單數量超出報價階梯區間旗標）首次執行自動補欄
        try { $db->query("SELECT qty_over_range FROM order_track LIMIT 1"); }
        catch (PDOException $e) {
            try { $db->exec("ALTER TABLE order_track ADD COLUMN qty_over_range TINYINT(1) NOT NULL DEFAULT 0 COMMENT '轉單數量超出報價階梯區間(含容差後)=1,待補報價單'"); } catch (PDOException $e2) {}
        }
        // 相容舊表：order_track.is_repeat_conversion（同一報價項目已轉過訂單、這次是追加訂單的旗標）首次執行自動補欄
        // 僅供列表判讀用；KPI「報價單接單率」quote_to_order 是用 quote_no 判斷 EXISTS，不是算次數，追加訂單不會重複計入
        try { $db->query("SELECT is_repeat_conversion FROM order_track LIMIT 1"); }
        catch (PDOException $e) {
            try { $db->exec("ALTER TABLE order_track ADD COLUMN is_repeat_conversion TINYINT(1) NOT NULL DEFAULT 0 COMMENT '同一報價項目先前已轉過訂單、此為追加訂單=1(不影響KPI報價轉訂單比例統計)'"); } catch (PDOException $e2) {}
        }

        // 階梯區間工具（與前端 opTolRange/opMatchTier 同邏輯；伺服器端為準）
        $tolRange = function(array $t): array {
            $mn = (int)round((float)($t['qty_min'] ?? 0));
            $mx = ($t['qty_max'] === null || $t['qty_max'] === '') ? null : (int)round((float)$t['qty_max']);
            $tv = ($t['tolerance_value'] === null || $t['tolerance_value'] === '') ? 0.0 : (float)$t['tolerance_value'];
            $lo = $mn; $hi = $mx;
            if ($tv > 0) {
                if (($t['tolerance_unit'] ?? '') === '%') {
                    $lo = max(1, (int)floor($mn * (1 - $tv / 100)));
                    if ($hi !== null) $hi = (int)ceil($hi * (1 + $tv / 100));
                } elseif (($t['tolerance_unit'] ?? '') === 'PCS') {
                    $lo = max(1, $mn - (int)round($tv));
                    if ($hi !== null) $hi = $hi + (int)round($tv);
                }
            }
            return ['base_lo' => $mn, 'base_hi' => $mx, 'tol_lo' => $lo, 'tol_hi' => $hi];
        };
        $matchTier = function(array $tiers, int $qty, bool $useTol) use ($tolRange): ?array {
            if ($qty <= 0) return null;
            foreach ($tiers as $t) {
                $r = $tolRange($t);
                if ($qty >= $r['base_lo'] && ($r['base_hi'] === null || $qty <= $r['base_hi'])) return $t;
            }
            if (!$useTol) return null;
            $best = null; $bestDist = PHP_INT_MAX;
            foreach ($tiers as $t) {
                $r = $tolRange($t);
                if ($qty >= $r['tol_lo'] && ($r['tol_hi'] === null || $qty <= $r['tol_hi'])) {
                    $dist = $qty < $r['base_lo'] ? ($r['base_lo'] - $qty) : ($r['base_hi'] === null ? 0 : $qty - $r['base_hi']);
                    if ($dist < $bestDist) { $best = $t; $bestDist = $dist; }
                }
            }
            return $best;
        };

        // 稽核製程標籤（2026-10-06 使用者要求）：OP轉訂單跟「新增/編輯訂單」共用同一套必選規則，
        // 不然開了「存檔必選」卻能從 OP 這條路繞過去，等於這個開關沒有真的生效。
        // ensure_schema 一定要在交易開始之前先跑過一次——DDL 在交易中會隱式 commit（本專案已踩過兩次），
        // 若等到迴圈裡第一次呼叫 ot_astag_validate() 才觸發，那時人已經在交易裡，資料表沒建過的話
        // 整批驗證會被迫全部當成「標籤不存在」擋下。
        $__asReq = false;
        try { ot_astag_ensure_schema($db); $__asReq = ot_astag_require_save($db); } catch (Throwable $e) { $__asReq = false; }

        $db->beginTransaction();
        try {
            $created = [];
            foreach ($items as $row) {
                $quoteItemId  = intval($row['quote_item_id'] ?? 0);
                $orderNo      = strtoupper(trim($row['order_no'] ?? ''));
                $deliveryDate = trim($row['delivery_date'] ?? '');
                $orderPs      = trim($row['order_ps'] ?? '');
                $ateRaw       = trim((string)($row['ate'] ?? ''));
                $ate          = ($ateRaw !== '') ? intval($ateRaw) : 2; // 2 = 無(不經設計)，比照新增訂單表單預設值
                $ateGet       = trim($row['ateget'] ?? '');
                $clientOrderNo = mb_substr(trim((string)($row['client_order_no'] ?? '')), 0, 30, 'UTF-8'); // 客戶單號（選填）

                if (!$quoteItemId)          throw new Exception('缺少報價項目ID');
                if ($orderNo === '')        throw new Exception('缺少訂單編號');
                if ($deliveryDate === '')   throw new Exception('缺少交期');
                if ($ateGet === '')         throw new Exception('缺少設計接收日');
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ateGet)) throw new Exception('設計接收日格式錯誤（' . $ateGet . '）');

                // 此報價項目先前是否已轉過訂單：
                // - 前端沒送 repeat_confirm（使用者載入清單時這列還沒轉過、卻在送出前被別人轉走）→ 競態防護擋下要求重新整理
                // - 前端有送 repeat_confirm（使用者是在清單已顯示「已轉訂單」的狀態下主動勾選）→ 視為客戶重複下單同一組合，允許建立追加訂單
                $chk = $db->prepare("SELECT COUNT(*) FROM order_track WHERE quote_item_id = ?");
                $chk->execute([$quoteItemId]);
                $isRepeat = (int)$chk->fetchColumn() > 0;
                if ($isRepeat && empty($row['repeat_confirm'])) {
                    throw new Exception("報價項目（ID {$quoteItemId}）已被轉建立過訂單，請重新整理清單後再試");
                }

                $qi = $db->prepare("SELECT qi.item_id, qi.quote_id, qi.product_id, qi.d_setting_d_id, qi.specification,
                                            qi.quantity, qi.unit, qi.unit_price, qi.process_notes, qi.is_tiered,
                                            ql.quote_no, ql.client_name AS quote_client_name, ql.client_id AS quote_client_id,
                                            ds.D_Setting_Id, ds.Is_Assembly, ds.Customer_Id AS part_customer_id,
                                            c.customer AS part_customer_name
                                     FROM quotation_item qi
                                     JOIN quotation_list ql ON ql.quote_id = qi.quote_id
                                     LEFT JOIN d_setting ds ON ds.d_id = qi.d_setting_d_id
                                     LEFT JOIN customer_list c ON c.customer_id = ds.Customer_Id
                                     WHERE qi.item_id = ?");
                $qi->execute([$quoteItemId]);
                $src = $qi->fetch(PDO::FETCH_ASSOC);
                if (!$src) throw new Exception("找不到報價項目（ID {$quoteItemId}）");
                if (empty($src['d_setting_d_id'])) throw new Exception('料號 ' . $src['product_id'] . ' 尚未綁定料號ID，無法轉單');

                // 客戶代號／等同料號自動更正（伺服器端為準）：報價當年用的料號如果後來被登記成
                // 別的料號的別名（linked_d_id），一律改用現行正確料號建單，不可繼續拿舊料號建單
                $canon = eg_part_alias_canonical($db, (int)$src['d_setting_d_id']);
                if ($canon['corrected']) {
                    $cd = $db->prepare("SELECT ds.D_Setting_Id, ds.Is_Assembly, ds.Customer_Id AS part_customer_id, c.customer AS part_customer_name
                                        FROM d_setting ds LEFT JOIN customer_list c ON c.customer_id = ds.Customer_Id
                                        WHERE ds.d_id = ?");
                    $cd->execute([$canon['d_id']]);
                    if ($cr = $cd->fetch(PDO::FETCH_ASSOC)) {
                        $originalPartNo        = $src['D_Setting_Id'];
                        $src['d_setting_d_id']  = $canon['d_id'];
                        $src['D_Setting_Id']    = $cr['D_Setting_Id'];
                        $src['Is_Assembly']     = $cr['Is_Assembly'];
                        $src['part_customer_id']   = $cr['part_customer_id'];
                        $src['part_customer_name'] = $cr['part_customer_name'];
                        $orderPs = trim($orderPs . '（料號已依客戶代號／等同料號綁定，由「' . $originalPartNo . '」自動更正為「' . $src['D_Setting_Id'] . '」）');
                    }
                }
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $deliveryDate)) {
                    throw new Exception('料號 ' . $src['product_id'] . ' 交期格式錯誤（' . $deliveryDate . '），請重新選擇日期');
                }

                // ── 階梯報價：以使用者輸入數量對價（伺服器端重算為準，不採信前端價格）──
                $ordQty   = $src['quantity'];
                $ordPrice = $src['unit_price'];
                $qtyOver  = 0;
                if ((int)$src['is_tiered'] === 1) {
                    $qtyIn    = (int)($row['qty'] ?? 0);
                    $useTol   = (int)($row['tol_match'] ?? 0) === 1;
                    if ($qtyIn <= 0) throw new Exception('料號 ' . $src['product_id'] . ' 為階梯報價，請輸入訂購數量');
                    $stTier = $db->prepare("SELECT qty_min, qty_max, unit_price, tolerance_value, tolerance_unit
                                            FROM quotation_item_tier WHERE item_id = ? ORDER BY sort_order ASC, qty_min ASC");
                    $stTier->execute([$quoteItemId]);
                    $tiers = $stTier->fetchAll(PDO::FETCH_ASSOC);
                    if (!$tiers) throw new Exception('料號 ' . $src['product_id'] . ' 階梯報價缺少區間資料');
                    $ordQty = $qtyIn;
                    $m = $matchTier($tiers, $qtyIn, $useTol);
                    if ($m) {
                        $ordPrice = $m['unit_price'];
                    } else {
                        // 依報價區間（與使用者選的對價模式）都對不到：
                        // 完全超出（含容差後）→ 無單價建立並標記，供列表紅字與篩選、後續補報價單
                        $mTol = $matchTier($tiers, $qtyIn, true);
                        if ($mTol && !$useTol) throw new Exception('料號 ' . $src['product_id'] . ' 數量 ' . $qtyIn . ' 僅落在容差後區間，請改用容差區間對價或修改數量');
                        $ordPrice = null;
                        $qtyOver  = 1;
                    }
                }

                // ── 報價「1 批」：前端改輸入本次製作數量，單價＝批價÷製作數量，業務備註自動加「報價 1批」──
                // 只在非階梯、單位=批、報價數量=1 且前端有送 qty 時生效；其餘情況（含舊呼叫端沒送 qty）完全維持原行為
                if ((int)$src['is_tiered'] !== 1 && trim((string)($src['unit'] ?? '')) === '批'
                    && (float)$src['quantity'] == 1.0 && (int)($row['qty'] ?? 0) > 0) {
                    $batchQty = (int)$row['qty'];
                    $ordQty   = $batchQty;
                    if ($src['unit_price'] !== null && $src['unit_price'] !== '') {
                        $ordPrice = round((float)$src['unit_price'] / $batchQty, 4);
                    }
                    $orderPs = trim($orderPs . ($orderPs !== '' ? ' ' : '') . '報價 1批');
                }

                // 客戶：料號已綁定客戶則以料號客戶為準，否則沿用報價單客戶（比照新增訂單既有規則）
                $clientId   = !empty($src['part_customer_id']) ? $src['part_customer_id'] : $src['quote_client_id'];
                $clientName = !empty($src['part_customer_id']) ? $src['part_customer_name'] : $src['quote_client_name'];

                // 稽核製程標籤：前端在批次畫面逐列（或批次套用）選好才送，鐵律8 這裡用同一套規則再驗一次。
                // 沒送這個欄位＝沒選，allowEmpty 吃全站「存檔必選」開關，跟新增/編輯訂單一致。
                $asTagSent  = array_key_exists('as_tag_id', $row);
                $asTagId    = $asTagSent ? (int)($row['as_tag_id'] ?? 0) : 0;
                $asTagScope = $asTagSent ? trim((string)($row['as_tag_scope'] ?? '')) : '';
                $asTagCheck = ot_astag_validate($db, $asTagId, $asTagScope, $clientId, !$__asReq);
                if (!$asTagCheck['ok']) {
                    throw new Exception('料號 ' . $src['product_id'] . '：' . $asTagCheck['msg']);
                }

                $processes        = eg_process_names_for($db, $src['process_notes']);
                $processing_items = $processes !== '' ? $processes : ($src['specification'] ?? '');

                $ins = $db->prepare("INSERT INTO order_track SET
                    Order_oo=:Order_oo, d_id=:d_id, Specification=NULL, Order_ps=:Order_ps,
                    C_order=:C_order,
                    Client_name=:Client_name, Qty=:Qty,
                    Order_date=CURDATE(), Delivery_date=:Delivery_date,
                    Processing_items=:Processing_items, ate=:ate, ateGet=:ateGet,
                    unit_price=:unit_price, quote_no=:quote_no, quote_item_id=:quote_item_id,
                    Order_status=NULL, split_seq=1, parent_order_id=NULL,
                    Client_name_ID=:Client_name_ID, d_id_ID=:d_id_ID,
                    qty_over_range=:qty_over_range, is_repeat_conversion=:is_repeat_conversion,
                    Created_At=NOW(), Created_By=:Created_By");
                $ins->execute([
                    ':Order_oo'         => $orderNo,
                    ':d_id'             => $src['D_Setting_Id'],
                    ':Order_ps'         => $orderPs !== '' ? $orderPs : null,
                    ':C_order'          => $clientOrderNo !== '' ? $clientOrderNo : null,
                    ':Client_name'      => $clientName,
                    ':Qty'              => $ordQty,
                    ':Delivery_date'    => $deliveryDate,
                    ':Processing_items' => $processing_items,
                    ':ate'              => $ate,
                    ':ateGet'           => $ateGet,
                    ':unit_price'       => $ordPrice,
                    ':qty_over_range'   => $qtyOver,
                    ':is_repeat_conversion' => $isRepeat ? 1 : 0,
                    ':quote_no'         => $src['quote_no'],
                    ':quote_item_id'    => $quoteItemId,
                    ':Client_name_ID'   => $clientId,
                    ':d_id_ID'          => intval($src['d_setting_d_id']),
                    ':Created_By'       => $userId,
                ]);
                $created[] = [
                    'order_id'    => (int)$db->lastInsertId(),
                    'order_oo'    => $orderNo,
                    'd_id'        => $src['D_Setting_Id'],
                    'is_assembly' => intval($src['Is_Assembly']) === 1,
                    'as_tag_id'   => (int)$asTagCheck['tag_id'],
                    'as_tag_scope'=> (string)$asTagCheck['scope'],
                ];
            }

            // 附件歸屬：OP轉訂單畫面二上傳的附件先存在暫存批次(batch_key)，這裡依料號歸給剛建立的訂單。
            // linked_part_no 有值＝只歸給該料號對應的新訂單；NULL(共用/全部)＝這批新建的訂單都要有，
            // 一個實體檔可以被多筆 order_attachments 列共用參照（filename 相同），不必複製檔案。
            if ($opBatchKey !== '' && $created) {
                try {
                    $partToOrderIds = [];
                    foreach ($created as $c) { $partToOrderIds[$c['d_id']][] = $c['order_id']; }
                    $allOrderIds = array_column($created, 'order_id');
                    $st = $db->prepare("SELECT id, linked_part_no, filename, original_name, category_ids, file_size, uploaded_by
                                        FROM order_attachments WHERE batch_key=? AND status='temp'");
                    $st->execute([$opBatchKey]);
                    $upd = $db->prepare("UPDATE order_attachments SET order_id=?, status='active', expire_at=NULL, batch_key=NULL WHERE id=?");
                    $ins = $db->prepare("INSERT INTO order_attachments (order_id, linked_part_no, filename, original_name, category_ids, file_size, uploaded_by, status)
                                        VALUES (?,?,?,?,?,?,?,'active')");
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) {
                        $part = $t['linked_part_no'];
                        // 可能綁了多個料號（客戶把好幾個料號的資料放在同一份檔案裡），要把每個料號對應的訂單都收進來
                        $tParts = eg_oa_parts_decode($part);
                        if ($tParts) {
                            $targetIds = [];
                            foreach ($tParts as $tp) { foreach (($partToOrderIds[$tp] ?? []) as $tid) $targetIds[] = $tid; }
                            $targetIds = array_values(array_unique($targetIds));
                        } else {
                            $targetIds = $allOrderIds;
                        }
                        if (!$targetIds) continue; // 該料號這批沒有真的建成訂單：附件留在temp，逾期由懶惰清除機制回收
                        $firstId = array_shift($targetIds);
                        $upd->execute([$firstId, $t['id']]);
                        foreach ($targetIds as $extraOid) {
                            $ins->execute([$extraOid, $part, $t['filename'], $t['original_name'], $t['category_ids'], $t['file_size'], $t['uploaded_by']]);
                        }
                    }
                } catch (PDOException $e) { /* order_attachments 尚未建表（該功能尚未使用過）：略過 */ }
            }

            // 指定特定設計(技術)＝自動轉生管：每列各自帶的設計人員都要判定
            foreach ($created as $c) { ot_auto_pmget_apply($db, (int)$c['order_id']); }

            $db->commit();
            // 稽核製程標籤：寫入一律走 ot_astag_apply_to_order()（唯一寫入點）；刻意放在 commit() 之後，
            // 單筆標籤寫入失敗也不可以害整批訂單跟著建立失敗（比照拆批沿用母訂單標籤的既有寫法）。
            foreach ($created as $c) {
                if ((int)($c['as_tag_id'] ?? 0) > 0) {
                    try { ot_astag_apply_to_order($db, (int)$c['order_id'], (int)$c['as_tag_id'], (string)$c['as_tag_scope'], $userId, 'opconv'); }
                    catch (Throwable $eAsTag) {}
                }
            }
            echo json_encode(['success' => true, 'created' => $created, 'message' => '已建立 ' . count($created) . ' 筆訂單']);
        } catch (PDOException $e) {
            if ($db->inTransaction()) $db->rollBack();
            echo json_encode(['success' => false, 'message' => '資料庫寫入失敗，請確認交期、訂單編號等欄位格式是否正確']);
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

} catch (PDOException $e) {
    if ($db->inTransaction()) $db->rollBack();
    echo json_encode(['success' => false, 'message' => '資料庫錯誤：' . $e->getMessage()]);
    exit;
} catch (Exception $e) {
    if ($db->inTransaction()) $db->rollBack();
    echo json_encode(['success' => false, 'message' => '一般錯誤：' . $e->getMessage()]);
    exit;
}
?>