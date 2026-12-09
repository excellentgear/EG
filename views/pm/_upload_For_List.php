<?php
session_start();

include '../../src/common/DBConnection.php';
include '../../src/common/_config.php';
require_once '../../src/common/upload_list_perm_lib.php';
require_once '../../src/common/transfer_date_fix_lib.php'; // J-單號年份防呆

// 依 ?but= 對應到功能，沒權限一律擋下（2026-11-26：全站／本站管理員、生管／業務／品管可逐項設定；沒登錄的舊匯入＝只有管理員）
if (isset($_GET['but']) && isset($db)) {
    $__ulpUid = (int)($_SESSION['id'] ?? 0);
    $__ulpFeat = ulp_feature_of_but((string)$_GET['but']);
    $__ulpOk = $__ulpFeat !== null ? ulp_can($db, $__ulpUid, $__ulpFeat) : ulp_is_admin(rf_load_user_features($db, $__ulpUid));
    if (!$__ulpOk) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo '沒有使用這個匯入功能的權限，請洽管理員（上傳 List →「權限設定」）。';
        exit;
    }
}

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require '../../vendor/autoload.php'; // 確認引用正確路徑
require_once '../../src/common/qc_form_generator.php'; // QC 檢驗紀錄表 .xlsm 產生器（BOM ERP匯入用）
require_once '../../src/common/bom_outsource_lib.php'; // manual_seq_override_at 欄位／人工異動保護（Transfer_ERP_Commit 用）
require_once '../../src/common/bom_client_lib.php'; // 客戶名稱唯一判定（料號文字會對到多家客戶，不可亂猜）
use PhpOffice\PhpSpreadsheet\IOFactory; // 使用 PhpSpreadsheet 的 IOFactory 來載入 Excel 檔案
if (isset($db)) { eg_bom_outsource_ensure_schema($db); }

// 開啟輸出緩衝，避免 header() 前有輸出導致錯誤
ob_start();

// 記錄上傳操作到 system_settings
if (!function_exists('recordUploadLog')) {
    function recordUploadLog($db, $key) {
        try {
            $uid   = (int)($_SESSION['id'] ?? 0);
            $uname = $_SESSION['user_cname'] ?? ($_SESSION['userName'] ?? '');
            $db->prepare("INSERT INTO system_settings (setting_key, setting_value, updated_by_id, updated_by, updated_at)
                          VALUES (?, '', ?, ?, NOW())
                          ON DUPLICATE KEY UPDATE updated_by_id=VALUES(updated_by_id), updated_by=VALUES(updated_by), updated_at=NOW()")
               ->execute([$key, $uid ?: null, $uname]);
        } catch (Exception $e) {}
    }
}

// 更新訂單列表 (ORDER_LIST)
/* 【已移除】but=Order（ERP 未交訂單匯入 → order_list）
 * 2026-09-18 依使用者指示移除，避免之後誤用。
 * 這支匯入最後一次執行是 2026-03-12，之後半年沒有再匯過；`order_list` 是「未交清單快照」
 * 不是全量訂單（每一列都是 Qty=Open_Qty），KPI 的準時出貨率曾經吃它而算出假的高分。
 * `order_list` 資料表本身保留（2026-01、02 的判定還讀得到），只是不再開放匯入。
 * 對應的上傳表單同步從 Upload_List.php 移除。
 */
// 更新報工_包含tg 2025.02.21 OK
if ($_GET['but'] == 'reply_tg') {
    function quoteValue($value)
    {
        if (is_null($value) || $value === '' || strtoupper($value) === 'NULL') {
            return null;
        } else {
            return $value;
        }
    }

    function convertDateFormat($date)
    {
        $dateTime = DateTime::createFromFormat('Y-m-d H:i:s', $date);
        if ($dateTime) {
            return $dateTime->format('Y-m-d H:i:s');
        } else {
            return null;
        }
    }

    if (isset($_FILES['file']['name'])) {
        $file = $_FILES['file']['tmp_name'];
        $spreadsheet = IOFactory::load($file);
        $sheet = $spreadsheet->getActiveSheet();
        $data = $sheet->toArray();

        // 跳過標頭列
        $data = array_slice($data, 1);

        // 插入資料
        $stmt = $db->prepare("INSERT INTO `reply_all`(`reply_id`, `BOM`, `bom_ing_id`, `ps`, `Client_Name`, `sqty`, `oready_sqty`, `ProcessNo`, `MakerId`, `ok_sqty`, `ng_sqty`, `ng_id`, `ng_sqty2`, `ng_id2`, `ng_sqty3`, `ng_id3`, `m`, `t`, `width`, `mc_id`, `mc_time`, `machine_id`, `change_tool`, `processing_time`, `completed`, `Created_By`, `Created_At`, `Modified_By`, `Modified_At`)
        VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

        $checkStmt = $db->prepare("SELECT COUNT(*) FROM reply_all WHERE bom_ing_id = ? AND oready_sqty = ? AND MakerId = ? AND ok_sqty = ?");

        $SUSS_MAG = "";
        $successCount = 0;

        foreach ($data as $row) {
            // 確保每列資料的長度不超過20格
            if (count($row) > 29) {
                $row = array_slice($row, 0, 28);
            } elseif (count($row) == 29) {
                $row = array_slice($row, 1);
            }

            // 轉換日期格式 (若有)
            if (isset($row[17])) {
                $row[17] = convertDateFormat($row[17]);
            }
            if (isset($row[19])) {
                $row[19] = convertDateFormat($row[19]);
            }

            // 將值轉換為適當的格式 (例如，將空字串轉為 null)
            $quotedRow = array_map('quoteValue', $row);

            if (count($quotedRow) == 28) {
                // 顯示檢查語句及其參數 (除錯用)
                echo "正在檢查的資料：bom_ing_id = {$quotedRow[1]}, oready_sqty = {$quotedRow[5]}, MakerId = {$quotedRow[7]}, ok_sqty = {$quotedRow[8]}<br>";
                $checkStmt->execute([$row[1], $row[5], $row[7], $row[8]]);

                if ($checkStmt->fetchColumn() > 0) {
                    $SUSS_MAG .= $row[0] . " 資料已存在未輸入\n";
                } else {
                    // 插入資料
                    $stmt->execute($quotedRow);
                    $successCount++;
                }
            } else {
                echo "跳過一列資料，由於欄數不符: ";
                print_r($row);
            }
        }

        $SUSS_MAG = "成功輸入 " . $successCount . " 筆資料\n" . $SUSS_MAG;
        echo nl2br($SUSS_MAG); // 輸出訊息並換行

        // URL 編碼訊息以利傳遞
        $encodedMessage = urlencode($SUSS_MAG);
        header("location:Upload_List.php?message=oth&msg=" . $encodedMessage);
    } else {
        echo "請上傳一個 Excel 檔案";
    }
};

// 移轉紀錄 (新增 bom_ing) 2025.02.21 OK

// 寫入mysql邏輯
// 新增：當 bom_ing_id 是新的。
// 覆蓋/更新：當 bom_ing_id 已存在時，大部分欄位會被 Excel 的值覆蓋。但 outsource_date 的更新是有條件的，取決於 processing_state 是否為 'ING'。
// 不更新（內容無變化）：當 bom_ing_id 已存在，但 Excel 提供的資料與資料庫現有資料相同時，記錄內容不會改變。特別注意，若 processing_state 非 'ING'，outsource_date 欄位會主動維持資料庫原值，不採用 Excel 的值。

if ($_GET['but'] == 'u5') {

    ini_set('memory_limit', '512M'); // 提高記憶體限制
    $consoleLogs = []; // 初始化日誌陣列於流程開始處
    $consoleLogs[] = "開始處理 u5 (移轉紀錄) 上傳流程...";
    $msg = ""; // 初始化訊息變數

    function quoteValue($value)
    {
        return (is_null($value) || trim($value) === '' || strtoupper(trim($value)) === 'NULL') ? null : trim($value);
    }

    // 更穩健的日期轉換函數
    function convertDateFormat($date)
    {
        if (empty($date)) {
            return null;
        }
        // 首先處理數字格式的 Excel 日期
        if (is_numeric($date)) {
            // Check if it's a valid Excel timestamp
            if ($date > 25569) { // 25569 is 1/1/1970 in Excel
                try {
                    return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($date)
                        ->format('Y-m-d H:i:s');
                } catch (Exception $e) {
                    // 若 PhpSpreadsheet 解析失敗，則繼續嘗試字串解析
                }
            }
        }

        // 嘗試解析常見的字串格式
        $formatsToTry = [
            'Y/n/j g:i:s A',  // Matches '2025/5/12 12:00:00 AM' or '2025/05/12 1:23:45 PM'
            'Y/n/j H:i',      // Matches '2025/5/12 00:00' (Year/MonthNoLead/DayNoLead Hour24:Minute)
            'Y/m/d H:i:s',    // Matches '2025/05/12 00:00:00'
            'Y-m-d H:i:s',    // Common database format
            'n/j/Y g:i:s A',
            'm/d/Y H:i:s',
            'Y-m-d',
            'Y/m/d',
            'n/j/Y',
            'm/d/Y'
        ];

        foreach ($formatsToTry as $format) {
            $dateTime = DateTime::createFromFormat($format, trim($date));
            if ($dateTime) {
                // 如果格式僅為日期，則將時間設為 00:00:00
                if (strpos($format, 'H') === false && strpos($format, 'g') === false && strpos($format, 'h') === false) {
                    $dateTime->setTime(0, 0, 0);
                }
                return $dateTime->format('Y-m-d H:i:s');
            }
        }
        return null; // 若無格式符合
    }

    try {
        if (isset($_FILES['file']['name']) && $_FILES['file']['error'] === UPLOAD_ERR_OK) {
            $file = $_FILES['file']['tmp_name'];
            $consoleLogs[] = "準備載入檔案: " . htmlspecialchars($_FILES['file']['name']);
            $spreadsheet = IOFactory::load($file);
            $sheet = $spreadsheet->getActiveSheet();
            $excel_data_array = $sheet->toArray();
            $consoleLogs[] = "Excel 檔案載入成功。總行數 (含標頭): " . count($excel_data_array);

            $data = array_slice($excel_data_array, 1); // 跳過標頭列
            $consoleLogs[] = "實際處理資料筆數 (不含標頭): " . count($data);

            if (count($data) == 0) {
                $consoleLogs[] = "警告: Excel 檔案中沒有資料可處理 (已排除標頭)。";
            }

            $insertStmt = $db->prepare("
                INSERT INTO bom_ing (
                    -- bom_ing_fid 會自動產生，不需在此列出
                    bom_ing_id, bom, machine_id, process_no,
                    maker_id_no, maker_id, sqty, bom_sn, processing_sequence,
                    processing_state, QC_check, QC_check_date, QC_ps, ps,
                    outsource_date, return_date, Delivery_date, PS2, 1_side,
                    Created_By, Created_At, Modified_By, Modified_At
                ) VALUES (
                    -- 對應下方23個問號
                    ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
                )
            ");

            $updateStmt = $db->prepare("
                UPDATE bom_ing SET
                    bom = ?, machine_id = ?, process_no = ?,
                    maker_id_no = ?, maker_id = ?, sqty = ?, bom_sn = ?, processing_sequence = ?,
                    processing_state = ?, QC_check = ?, QC_check_date = ?, /* QC_ps removed */ ps = ?,
                    outsource_date = ?, return_date = ?, Delivery_date = ?, PS2 = ?, 1_side = ?,
                    Created_By = ?, Created_At = ?, Modified_By = ?, Modified_At = ?
                WHERE bom_ing_id = ?
            "); // QC_ps is removed from SET clause, ps and PS2 remain.

            // ✅ 修改：準備新的檢查語句，以 (bom, bom_sn) 為唯一鍵
            $checkStmt = $db->prepare("SELECT bom_ing_id FROM bom_ing WHERE bom = ? AND bom_sn = ?");

            $inserted = 0;
            $updated  = 0;
            // $consoleLogs 已在 try 區塊外初始化
            $firstWriteLogged = false; // 修改旗標名稱，用於追蹤第一筆寫入操作 (INSERT 或 UPDATE)

            foreach ($data as $row_index => $row) { // 加入 $row_index 以便記錄
                if (count($row) > 23) {
                    $row = array_slice($row, 0, 23);
                }


                // Apply date conversion to all relevant date columns
                // Excel columns (0-indexed) and their corresponding $row index:
                // QC_check_date: $row[11]
                // outsource_date: $row[14]
                // return_date: $row[15]
                // Delivery_date: $row[16]
                // Created_At: $row[20]
                // Modified_At: $row[22]
                $date_columns_indices = [11, 14, 15, 16, 20, 22];
                foreach ($date_columns_indices as $idx) {
                    if (isset($row[$idx])) {
                        $originalDate = $row[$idx];
                        $convertedDate = convertDateFormat($originalDate); // Convert
                        $row[$idx] = $convertedDate; // Assign back
                    } else {
                        $row[$idx] = null;
                    }
                }

                $row = array_map('quoteValue', $row);
                if (count($row) != 23) {
                    continue;
                }

                // ✅ 修改：從 Excel 行中取得 bom 和 bom_sn
                $bom_from_excel = $row[1];
                $bom_sn_from_excel = $row[7];

                // ✅ 修改：執行新的檢查
                $checkStmt->execute([$bom_from_excel, $bom_sn_from_excel]);
                $existing_record = $checkStmt->fetch(PDO::FETCH_ASSOC);

                if ($existing_record) { // ✅ 修改：如果記錄存在
                    $bom_ing_id_for_update = $existing_record['bom_ing_id']; // ✅ 修改：使用從資料庫中找到的 bom_ing_id 來更新
                    $excel_processing_state_val = $row[9]; // 從 Excel 取得的 processing_state (經過 quoteValue 處理)

                    // 準備更新語句的參數
                    // 若資料列存在，這些值將從 Excel 更新
                    $updateDataFromExcel = array_slice($row, 1); // 對應 Excel 欄位 1-22，用於 SET 子句
                    // $updateDataFromExcel[8] 是 processing_state
                    // $updateDataFromExcel[13] 是 outsource_date (從 Excel 轉換而來)

                    if (strtoupper(trim((string)$excel_processing_state_val)) !== 'ING') {
                        // 如果 Excel 中的 processing_state 不是 'ING'，
                        // 則 outsource_date 不應從 Excel 更新。
                        // 我們需要使用資料庫中目前的 outsource_date 值。
                        $fetchOldDateStmt = $db->prepare("SELECT outsource_date FROM bom_ing WHERE bom_ing_id = ?"); // ✅ 修改：使用正確的 ID
                        $fetchOldDateStmt->execute([$bom_ing_id_for_update]);
                        $oldDbData = $fetchOldDateStmt->fetch(PDO::FETCH_ASSOC);

                        if ($oldDbData) {
                            // 將參數中的 Excel outsource_date 替換為資料庫中的值
                            $updateDataFromExcel[13] = $oldDbData['outsource_date'];
                        } else {
                            // 備用方案：若找不到 bom_ing_id (理論上 $exists 為 true 時不應發生)
                            // 或資料庫中的 outsource_date 為 NULL。
                            $updateDataFromExcel[13] = null;
                        }
                    }
                    // If processing_state IS 'ING', $updateDataFromExcel[13] (which is from Excel) is used.

                    // Construct the parameters for the execute call, skipping QC_ps ($updateDataFromExcel[11])
                    $paramsForSetClause = [];
                    // bom ($row[1]) to QC_check_date ($row[11]) -> indices 0 to 10 in $updateDataFromExcel
                    for ($i = 0; $i <= 10; $i++) {
                        $paramsForSetClause[] = $updateDataFromExcel[$i];
                    }
                    // ps ($row[13]) to Modified_At ($row[22]) -> indices 12 to 21 in $updateDataFromExcel
                    // This loop includes ps, outsource_date, return_date, Delivery_date, PS2, 1_side, Created_By, Created_At, Modified_By, Modified_At
                    for ($i = 12; $i <= 21; $i++) {
                        $paramsForSetClause[] = $updateDataFromExcel[$i];
                    }

                    $finalUpdateParams = $paramsForSetClause; // Should be 21 elements for SET clause
                    // (11 from first loop + 10 from second loop)
                    $finalUpdateParams[] = $bom_ing_id_for_update; // ✅ 修改：使用正確的 ID

                    if ($updateStmt->execute($finalUpdateParams)) {
                        // 記錄第一筆 UPDATE SQL 及其參數 (如果尚未記錄過任何寫入操作)
                        if (!$firstWriteLogged) {
                            $consoleLogs[] = "First UPDATE SQL: " . $updateStmt->queryString;
                            $consoleLogs[] = "First UPDATE Params: " . json_encode($finalUpdateParams);
                            $firstWriteLogged = true;
                        }
                        $affected_rows = $updateStmt->rowCount();
                        if ($affected_rows > 0) {
                            $updated++;
                        }
                    }
                } else {
                    // 記錄第一筆 INSERT SQL 及其參數
                    if (!$firstWriteLogged) {
                        $consoleLogs[] = "First INSERT SQL: " . $insertStmt->queryString;
                        $consoleLogs[] = "First INSERT Params: " . json_encode($row);
                        $firstWriteLogged = true;
                    }
                    if ($insertStmt->execute($row)) {
                        $inserted++;
                    }
                }
            }

            $msg = "成功新增 $inserted 筆、更新 $updated 筆資料";
            $consoleLogs[] = "處理完成。結果: " . $msg;
            $encodedMessage = urlencode($msg);
            recordUploadLog($db, 'upload_bom_ing_s');
            echo "<script>";
            // 直接跳轉，不再顯示日誌頁面
            echo "window.location.href = 'Upload_List.php?message=oth&msg=" . $encodedMessage . "';";
            echo "</script>";
            ob_end_flush(); // 送出輸出緩衝區內容
            exit;
        } else {
            $errorMsg = '請上傳一個 Excel 檔案。';
            if (isset($_FILES['file']['name']) && $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
                $errorMsg = '檔案上傳失敗，錯誤碼: ' . $_FILES['file']['error'];
            }
            $consoleLogs[] = "錯誤: " . $errorMsg;
            $msg = $errorMsg; // 設定 $msg 以便在HTML中顯示
            echo "<script>";
            echo "window.location.href = 'Upload_List.php?message=oth&msg=" . urlencode($msg) . "';";
            echo "</script>";
            ob_end_flush(); // 送出輸出緩衝區內容
            exit;
        }
    } catch (Exception $e) {
        $errorMsg = "處理檔案時發生嚴重錯誤：" . $e->getMessage(); // 處理檔案時發生嚴重錯誤
        echo "<script>";
        // echo "console.error(" . json_encode($errorMsg) . ");";
        // echo "console.error('Stack Trace:', " . json_encode($e->getTraceAsString()) . ");";
        echo "window.location.href = 'Upload_List.php?message=oth&msg=" . urlencode("處理檔案時發生嚴重錯誤，請檢查主機日誌。") . "';";
        echo "</script>";
        ob_end_flush(); // Send the output
        exit;
    }
}


// 新 BOM(製程 N-BOM_ING_ok) 2025.02.21 OK
if ($_GET['but'] == 'u5_NEW') {

    function quoteValue($value)
    {
        return (is_null($value) || $value === '' || strtoupper($value) === 'NULL') ? null : $value;
    }

    function convertDateFormat($date)
    {
        if (empty($date)) {
            return null;
        }
        // 首先處理數字格式的 Excel 日期
        if (is_numeric($date)) {
            // Check if it's a valid Excel timestamp (avoids treating simple numbers as dates)
            // Excel timestamps are typically large numbers (days since 1900 or 1904).
            // A loose check: greater than 25569 (for 1/1/1970)
            if ($date > 25569) {
                try {
                    return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($date) // 使用 PhpSpreadsheet 轉換 Excel 日期
                        ->format('Y-m-d H:i:s');
                } catch (Exception $e) {
                    // Fall through to string parsing if PhpSpreadsheet fails
                }
            }
        }

        // 嘗試解析常見的字串格式
        $formatsToTry = [
            'Y/n/j g:i:s A',  // Matches '2025/5/12 12:00:00 AM'
            'Y/m/d H:i:s',    // Matches '2025/05/12 00:00:00'
            'Y-m-d H:i:s',    // Common database format
            'n/j/Y g:i:s A',
            'm/d/Y H:i:s',
            'Y-m-d',
            'Y/m/d',
            'Y/n/j',          // Added to handle yyyy/m/d (e.g., 2024/5/7)
            'n/j/Y',
            'm/d/Y'
        ];

        foreach ($formatsToTry as $format) {
            $dateTime = DateTime::createFromFormat($format, $date);
            if ($dateTime) {
                // 如果格式僅為日期，則將時間設為 00:00:00
                if (strpos($format, 'H') === false && strpos($format, 'g') === false && strpos($format, 'h') === false) {
                    $dateTime->setTime(0, 0, 0);
                }
                return $dateTime->format('Y-m-d H:i:s');
            }
        }
        return null; // 若無格式符合
    }

    try {
        if (isset($_FILES['file']['name'])) {
            $file = $_FILES['file']['tmp_name'];
            $spreadsheet = IOFactory::load($file);
            $sheet = $spreadsheet->getActiveSheet();
            $data = $sheet->toArray();
            $data = array_slice($data, 1); // 移除標題列

            $stmt = $db->prepare("
                INSERT INTO bom_ing (
                    bom_ing_id, bom, machine_id, process_no, 
                    maker_id_no, maker_id, sqty, bom_sn, processing_sequence, 
                    processing_state, QC_check, QC_check_date, QC_ps, ps, 
                    outsource_date, return_date, Delivery_date, PS2, 1_side, 
                    Created_By, Created_At, Modified_By, Modified_At
                ) VALUES (
                    ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
                )
                ON DUPLICATE KEY UPDATE
                    bom = VALUES(bom),
                    machine_id = VALUES(machine_id),
                    process_no = VALUES(process_no),
                    maker_id_no = VALUES(maker_id_no),
                    maker_id = VALUES(maker_id),
                    sqty = VALUES(sqty),
                    bom_sn = VALUES(bom_sn),
                    processing_sequence = VALUES(processing_sequence),
                    processing_state = VALUES(processing_state),
                    QC_check = VALUES(QC_check),
                    QC_check_date = VALUES(QC_check_date),
                    QC_ps = VALUES(QC_ps),
                    ps = VALUES(ps),
                    outsource_date = CASE WHEN CAST(VALUES(process_no) AS UNSIGNED) <> 138 THEN NULL ELSE VALUES(outsource_date) END,
                    return_date = CASE WHEN CAST(VALUES(process_no) AS UNSIGNED) <> 138 THEN NULL ELSE VALUES(outsource_date) END,
                    Delivery_date = VALUES(Delivery_date),
                    PS2 = VALUES(PS2),
                    1_side = VALUES(1_side),
                    Created_By = VALUES(Created_By),
                    Created_At = VALUES(Created_At),
                    Modified_By = VALUES(Modified_By),
                    Modified_At = VALUES(Modified_At)
            ");

            // 修正：檢查邏輯應基於 (bom, bom_sn) 的組合，而不是 bom_ing_id
            $checkStmt = $db->prepare("SELECT bom_ing_id FROM bom_ing WHERE bom = ? AND bom_sn = ?");

            // 修正：準備一個獨立的 UPDATE 語句，當記錄存在時使用
            $updateStmt = $db->prepare("
                UPDATE bom_ing SET
                    bom_ing_id = ?, bom = ?, machine_id = ?, process_no = ?, 
                    maker_id_no = ?, maker_id = ?, sqty = ?, bom_sn = ?, processing_sequence = ?, 
                    processing_state = ?, QC_check = ?, QC_check_date = ?, QC_ps = ?, ps = ?, 
                    outsource_date = ?, return_date = ?, Delivery_date = ?, PS2 = ?, 1_side = ?, 
                    Created_By = ?, Created_At = ?, Modified_By = ?, Modified_At = ?
                WHERE bom_ing_id = ? 
            ");

            $insertCount = 0;
            $updateCount = 0;

foreach ($data as $row) {
    if (count($row) > 23) {
        $row = array_slice($row, 0, 23);
    }

    // 修正：處理所有日期欄位
    // 索引對應：11:QC_check_date, 14:outsource_date, 15:return_date, 16:Delivery_date, 20:Created_At, 22:Modified_At
    $date_columns_indices = [11, 14, 15, 16, 20, 22]; 
    foreach ($date_columns_indices as $idx) {
        if (isset($row[$idx]) && !empty($row[$idx])) {
            $row[$idx] = convertDateFormat($row[$idx]);
        } else {
            // 僅在 Created_At 和 Modified_At 為空時填入當前時間
            if ($idx === 20 || $idx === 22) {
                $row[$idx] = date('Y-m-d H:i:s');
            } else {
                $row[$idx] = null; // 其他日期欄位若為空，則設為 null
            }
        }
    }
    // 確保 Created_At 和 Modified_At 總是有值
    if (empty($row[20])) { $row[20] = date('Y-m-d H:i:s'); }
    if (empty($row[22])) { $row[22] = date('Y-m-d H:i:s'); }


    $row = array_map(function ($v) {
        return $v === '' ? null : $v;
    }, $row);

    $quotedRow = array_map('quoteValue', $row);

    if (count($quotedRow) === 23) {
        $bom_from_excel = $quotedRow[1];
        $bom_sn_from_excel = $quotedRow[7];

        $checkStmt->execute([$bom_from_excel, $bom_sn_from_excel]);
        $existing_record = $checkStmt->fetch(PDO::FETCH_ASSOC);

        if ($existing_record) {
            $bom_ing_id_for_update = $existing_record['bom_ing_id'];
            $updateParams = $quotedRow;
            $updateParams[] = $bom_ing_id_for_update;
            $updateStmt->execute($updateParams);
            $updateCount++;
        } else {
            $stmt->execute($quotedRow);
            $insertCount++;
        }
    }
}


            $msg = "共新增 {$insertCount} 筆，更新 {$updateCount} 筆";
            recordUploadLog($db, 'upload_bom_ing_new');
            header("location:Upload_List.php?message=oth&msg=" . urlencode($msg)); // 重新導向並帶上訊息
            exit;
        } else {
            header("location:Upload_List.php?message=oth&msg=" . urlencode("請上傳一個 Excel 檔案"));
            exit;
        }
    } catch (Exception $e) {
        header("location:Upload_List.php?message=oth&msg=" . urlencode("處理檔案時發生錯誤：" . $e->getMessage())); // 處理檔案時發生錯誤
        exit; // 確保在 header 後終止腳本
    }
}

// 新bom(新增bom)
if ($_GET['but'] == 'nb') {

    function quoteValue($value)
    {
        if (is_null($value) || $value === '' || strtoupper($value) === 'NULL') {
            return null;
        } else {
            return $value;
        }
    }

    function convertDateFormat($date)
    {
        echo "原始日期值：$date<br>";
        $dateTime = DateTime::createFromFormat('Y/m/d H:i', $date);
        if ($dateTime) {
            return $dateTime->format('Y/m/d H:i:s');
        } else {
            return null;
        }
    }

    if (isset($_FILES['file']['name'])) {
        $file = $_FILES['file']['tmp_name'];
        $spreadsheet = IOFactory::load($file);
        $sheet = $spreadsheet->getActiveSheet();
        $data = $sheet->toArray();

        $data = array_slice($data, 1); // 跳過標頭列

        $insertStmt = $db->prepare("INSERT INTO `bom`
            (`bom`, `bom_ing_id`, `d_id`, `specification`, `sqty`,
             `Client_Name`, `state`, `o_order_id`, `processing_state`, `Created_By`,
             `Created_At`, `Modified_By`, `Modified_At`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

        $updateStmt = $db->prepare("UPDATE `bom` SET
            `bom_ing_id` = ?, `d_id` = ?, `specification` = ?, `sqty` = ?,
            `Client_Name` = ?, `state` = ?, `o_order_id` = ?, `processing_state` = ?,
            `Created_By` = ?, `Created_At` = ?, `Modified_By` = ?, `Modified_At` = ?
            WHERE `bom` = ?");

        $checkStmt = $db->prepare("SELECT COUNT(*) FROM bom WHERE bom = ?");

        $SUSS_MAG = "";
        $successInsert = 0;
        $successUpdate = 0;

        foreach ($data as $row) {
            if (empty(array_filter($row))) continue; // 跳過空行

            if (count($row) > 13) $row = array_slice($row, 0, 13);

            // 日期轉換 (若有)
            $row[10] = (!empty($row[10])) ? convertDateFormat($row[10]) : null;
            $row[12] = (!empty($row[12])) ? convertDateFormat($row[12]) : null;
            // 除錯用：顯示轉換後的日期值
            echo "轉換後的日期值：Row[10] = " . $row[10] . ", Row[12] = " . $row[12] . "<br>";

            // 空字串轉 null
            $row = array_map(function ($value) {
                return $value === '' ? null : $value;
            }, $row);

            $quotedRow = array_map('quoteValue', $row);

            if (count($quotedRow) == 13) {
                echo "資料內容: ";
                print_r($quotedRow);
                echo "<br>";

                // 檢查是否存在（以主鍵 bom 為準）
                $checkStmt->execute([$row[0]]);
                if ($checkStmt->fetchColumn() > 0) {
                    // 資料存在，更新
                    $updateData = array_slice($quotedRow, 1); // 移除 bom 欄位 (因為它在 WHERE 子句中)
                    $updateData[] = $quotedRow[0]; // 最後加上 WHERE bom = ? 的值
                    if ($updateStmt->execute($updateData)) {
                        $successUpdate++;
                    } else {
                        echo "更新失敗: " . $updateStmt->errorInfo()[2] . "<br>"; // 顯示更新錯誤訊息
                    }
                } else {
                    // 資料不存在，新增
                    if ($insertStmt->execute($quotedRow)) {
                        $successInsert++;
                    } else {
                        echo "插入失敗: " . $insertStmt->errorInfo()[2] . "<br>"; // 顯示插入錯誤訊息
                    }
                }
            } else {
                echo "錯誤：資料列數不符，預期 13 欄，實際 " . count($quotedRow) . " 欄。<br>";
                echo "跳過一列資料，由於欄數不符: ";
                print_r($row);
            }
        }
        // 總結訊息
        $SUSS_MAG = "成功新增 $successInsert 筆，更新 $successUpdate 筆資料。";
        echo nl2br($SUSS_MAG);

        recordUploadLog($db, 'upload_bom_nb');
        $encodedMessage = urlencode($SUSS_MAG);
        header("Location: Upload_List.php?message=oth&msg=" . $encodedMessage);
    } else {
        echo "請上傳一個 Excel 檔案";
    }
}


// 更新 已結案 OK_TMP
if ($_GET['but'] == 'nb_ok') {

    $userId = $_SESSION['id'] ?? null;

    if (isset($_FILES['file']['name']) && $_FILES['file']['error'] === UPLOAD_ERR_OK) {
        $file = $_FILES['file']['tmp_name'];

        try {
            $spreadsheet = IOFactory::load($file);
            $sheet = $spreadsheet->getActiveSheet();
            $data = $sheet->toArray();

            // 確認 C1 (index [0][2]) 是否為 "製令單號"
            if (!isset($data[0][2]) || trim($data[0][2]) !== '製令單號') {
                $_SESSION['upload_message'] = "檔案格式錯誤：C1 必須為「製令單號」，實際值為「" . ($data[0][2] ?? '(空白)') . "」";
                header("Location: Upload_List.php?message=oth");
                exit;
            }

            // 移除標頭列，從第 2 列 (C2) 開始處理
            array_shift($data);

            $selectStmt = $db->prepare("SELECT processing_state FROM bom WHERE bom = ?");
            $updateStmt = $db->prepare("UPDATE bom SET processing_state = '1', Modified_At = NOW(), Modified_By = ? WHERE bom = ?");

            $successCount = 0;
            $noChangeCount = 0;
            $failCount    = 0;
            $skipCount    = 0;
            $noChangeBOMs = [];

            foreach ($data as $row) {
                if (empty(array_filter($row))) continue; // 跳過空行

                // S 欄 (index 18)：不分大小寫，必須為 "Y" 才處理，否則跳過
                $sValue = strtoupper(trim($row[18] ?? ''));
                if ($sValue !== 'Y') {
                    $skipCount++;
                    continue;
                }

                // C 欄 (index 2) = 製令單號 / BOM 號碼
                $bomValue = trim($row[2] ?? '');
                if ($bomValue === '') {
                    $failCount++;
                    continue;
                }

                $selectStmt->execute([$bomValue]);
                $result = $selectStmt->fetch(PDO::FETCH_ASSOC);

                if ($result) {
                    if ($result['processing_state'] == "1") {
                        $noChangeCount++;
                        $noChangeBOMs[] = $bomValue;
                    } else {
                        if ($updateStmt->execute([$userId, $bomValue])) {
                            $successCount++;
                        } else {
                            $failCount++;
                        }
                    }
                } else {
                    $failCount++;
                }
            }

            $summary = "成功更新 {$successCount} 筆，{$noChangeCount} 筆已結案未變更，跳過 {$skipCount} 筆（S欄非Y）";
            if ($failCount > 0) {
                $summary .= "\nBOM 不存在 {$failCount} 筆";
            }

            recordUploadLog($db, 'upload_bom_nb_ok');
            $_SESSION['upload_message'] = $summary;
            header("Location: Upload_List.php?message=oth");
            exit;

        } catch (Exception $e) {
            $_SESSION['upload_message'] = "處理檔案時發生錯誤：" . $e->getMessage();
            header("Location: Upload_List.php?message=oth");
            exit;
        }
    } else {
        $_SESSION['upload_message'] = '請上傳檔案！';
        header("Location: Upload_List.php?message=oth");
        exit;
    }
}
// Helper function to convert date formats to Y-m-d for DATE SQL type
function convertDateFormatToDate($date)
{
    if (empty($date) || strtoupper(trim($date)) === 'NULL') {
        return null;
    }
    if (is_numeric($date)) { // Excel numeric date
        // Check if it's a valid Excel timestamp (avoids treating simple numbers as dates)
        if ($date > 1) { // Excel dates are typically > 1 (e.g., 1 for 1/1/1900 or 1/1/1904)
            try {
                return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($date)
                    ->format('Y-m-d');
            } catch (Exception $e) {
                // Fall through if PhpSpreadsheet fails
            }
        }
    }
    // Attempt to parse common string formats
    $formatsToTry = [
        'Y/n/j',
        'Y/m/d',
        'Y-m-d',
        'n/j/Y',
        'm/d/Y',
        // With time, extract date part
        'Y/n/j g:i:s A',
        'Y/n/j G:i:s',
        'Y/n/j H:i:s',
        'Y/m/d H:i:s',
        'Y-m-d H:i:s',
        'n/j/Y g:i:s A',
        'n/j/Y G:i:s',
        'n/j/Y H:i:s',
        'm/d/Y H:i:s',
    ];

    foreach ($formatsToTry as $format) {
        $dateTime = DateTime::createFromFormat($format, trim($date));
        if ($dateTime) {
            return $dateTime->format('Y-m-d');
        }
    }
    // Fallback for simple date strings that might be parsable by strtotime
    if (strtotime(trim($date)) !== false) {
        return date('Y-m-d', strtotime(trim($date)));
    } else {
        return null; // 若無格式符合或日期無效，則回傳 null
    }
}


if (isset($_GET['but']) && $_GET['but'] === 'IS_List') {
    // --- 輔助函式，僅在本區塊定義 ---
    if (!function_exists('quoteValue')) {
        function quoteValue($value)
        {
            return ($value === '' || $value === null) ? null : $value;
        }
    }
    if (!function_exists('safeInt')) {
        function safeInt($value)
        {
            // 先去千分位逗號：ERP 匯出的數量欄若是文字格式（"4,000"），
            // is_numeric() 會直接回 false ⇒ 整個數量變成 null，而且不會報錯
            $value = erpNum_erp($value);
            if ($value === '' || $value === null || !is_numeric($value)) {
                return null;
            }
            $int = (int)$value;
            if ($int > 2147483647 || $int < -2147483648) {
                return null;
            }
            return $int;
        }
    }
    if (!function_exists('convertDateFormatToDate')) {
        function convertDateFormatToDate($value)
        {
            if ($value === '' || $value === null) {
                return null;
            }
            // 1) Excel 序列化日期（純數字）
            if (is_numeric($value)) {
                try {
                    $dt = \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($value);
                    return $dt->format('Y-m-d');
                } catch (Exception $e) {
                    // fall through to 下方嘗試字串解析
                }
            }
            // 2) 文字格式：月/日/年（例如 1/2/2025）
            if (preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/', $value)) {
                $dt = DateTime::createFromFormat('n/j/Y', $value);
                return $dt ? $dt->format('Y-m-d') : null;
            }
            // 3) 其它字串（最後再交給 strtotime）
            $ts = strtotime($value);
            return $ts ? date('Y-m-d', $ts) : null;
        }
    }


    $SUSS_MAG = "";
    $consoleLogs = [];
    $userId = $_SESSION['id'] ?? 'excel_import_user';

    if (isset($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK) {
        $file = $_FILES['file']['tmp_name'];
        try {
            $spreadsheet = IOFactory::load($file);
            $sheet = $spreadsheet->getActiveSheet();
            $excelData = $sheet->toArray();

            if (count($excelData) < 2) {
                throw new Exception("Excel 檔案為空或僅有標頭。");
            }

            $header = array_shift($excelData);
            $db->exec("CREATE TEMPORARY TABLE IF NOT EXISTS temp_is_list (
                Order_date DATE,
                IS_number VARCHAR(20),
                Client_id VARCHAR(20),
                Client_name VARCHAR(50),
                Product_id VARCHAR(30),
                Specification VARCHAR(255),
                Qty INT,
                Unit_price DECIMAL(10,2),
                Order_id INT,
                Warehouse VARCHAR(30),
                Note VARCHAR(100),
                temp_Created_By VARCHAR(11),
                temp_Created_At TIMESTAMP
            )");
            $db->exec("TRUNCATE TABLE temp_is_list");

            $db->beginTransaction();

            $tempInsertSql = "INSERT INTO temp_is_list (
                Order_date, IS_number, Client_id, Client_name, Product_id, Specification,
                Qty, Unit_price, Order_id, Warehouse, Note, temp_Created_By, temp_Created_At
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";
            $tempInsertStmt = $db->prepare($tempInsertSql);

            foreach ($excelData as $rowIndex => $row) {
                if (empty(array_filter($row))) continue;
                // 假設你已經做了： $paddedRow = array_pad($row, 9, null);
                $paddedRow = array_pad($row, 9, null);

                // 1) 日期：月/日/年 格式
                $order_date   = convertDateFormatToDate(quoteValue($paddedRow[0]));

                // 2) 必填欄位：IS_number、Client_name
                $is_number    = quoteValue($paddedRow[1]);
                $client_name  = quoteValue($paddedRow[2]);

                // 3) 其他欄位
                $warehouse    = quoteValue($paddedRow[3]);
                $product_id   = quoteValue($paddedRow[4]);
                $specification = quoteValue($paddedRow[5]);
                $qty          = safeInt(quoteValue($paddedRow[6]));
                $unit_price = is_numeric(erpNum_erp($paddedRow[7])) ? (int)erpNum_erp($paddedRow[7]) : null;
                $note         = quoteValue($paddedRow[8]);

                // 4) Excel 沒有這兩欄，我們直接設 NULL
                $client_id    = null;
                $order_id     = null;

                // 5) 如果這兩個「絕對要有」都不存在，就跳過
                if (empty($is_number) || empty($client_name)) {
                    $consoleLogs[] = "跳過第 " . ($rowIndex + 1) . " 列：IS_number 或 Client_name 為空";
                    continue;
                }

                // 6) 把這些值塞到暫存表
                $tempInsertStmt->execute([
                    $order_date,    // Order_date
                    $is_number,     // IS_number
                    $client_id,     // Client_id
                    $client_name,   // Client_name
                    $product_id,    // Product_id
                    $specification, // Specification
                    $qty,           // Qty
                    $unit_price,    // Unit_price
                    $order_id,      // Order_id
                    $warehouse,     // Warehouse
                    $note,          // Note
                    $userId         // temp_Created_By
                ]);
            }


// 1) 關閉唯一索引檢查
$db->exec("SET unique_checks = 0");

// 2) 一次批次把暫存表的所有列插入正式表
$insSql = "
  INSERT INTO is_list (
    Order_date, IS_number, Client_id, Client_name, Product_id, Specification,
    Qty, Unit_price, Order_id, Warehouse, Note, Created_By, Created_At
  )
  SELECT
    Order_date, IS_number, Client_id, Client_name, Product_id, Specification,
    Qty, Unit_price, Order_id, Warehouse, Note, temp_Created_By, NOW()
  FROM temp_is_list
";
$insertCount = $db->exec($insSql);

// 3) 重新啟用索引檢查
$db->exec("SET unique_checks = 1");

// 4) 提交事務並顯示結果
$db->commit();
$SUSS_MAG = "共匯入 {$insertCount} 筆資料（不論重複）。";
$_SESSION['upload_message'] = $SUSS_MAG;
header("Location: Upload_List.php?message=oth");
exit;

            // 把統計訊息放到日誌
            // --- 結束：正式表同步邏輯 ---



        } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $_SESSION['upload_message'] = "資料庫操作失敗: " . $e->getMessage();
        header("Location: Upload_List.php?message=oth");
        exit;
    }
}}

// ══════════════════════════════════════════════════════════════════════════════
// ERP 出貨單匯入 (is_list) — 共用函式 + 三個入口
// ══════════════════════════════════════════════════════════════════════════════

// 解析 ERP 日期：民國年(YYY/MM/DD) + 西元年(YYYY/MM/DD) + Excel 序列值
if (!function_exists('parseERPDate_erp')) {
    function parseERPDate_erp($value) {
        if ($value === null || trim((string)$value) === '') return null;
        $v = trim((string)$value);
        if (is_numeric($v) && (float)$v > 25569) {
            try {
                $dt = \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((float)$v);
                return $dt->format('Y-m-d');
            } catch (Exception $e) {}
        }
        if (preg_match('/^(\d+)\/(\d+)\/(\d+)$/', $v, $m)) {
            $y = (int)$m[1]; $mo = (int)$m[2]; $d = (int)$m[3];
            if ($y < 500) $y += 1911;
            return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) return $v;
        return null;
    }
}

/**
 * ERP 數值欄位正規化（唯一實作，數量／單價／金額一律先過這裡再判 is_numeric 或轉型）。
 * ERP 報表匯出時數值欄常是「文字格式」，值長成「4,000.0」；直接 is_numeric() 會回 false
 * （欄位就變成 null 或 0），直接 (int)/(float) 會在第一個逗號截斷（4,000→4）。兩種都不報錯。
 */
if (!function_exists('erpNum_erp')) {
    function erpNum_erp($value) {
        if ($value === null) return '';
        return str_replace([',', '，', ' ', "\xC2\xA0"], '', trim((string)$value));
    }
}

// 從數量字串取出數字（"95.0 PCS"、"3.0 批" → float）
if (!function_exists('parseERPQty_erp')) {
    function parseERPQty_erp($value) {
        if ($value === null) return null;
        $v = trim((string)$value);
        if ($v === '') return null;
        // **一定要先去掉千分位逗號**：ERP 匯出的數量欄是「文字格式」，值長成「4,000.0」，
        // 而下面那個字元類別 [\d.] 不含逗號，會在第一個逗號就停住＝「4,000.0」被讀成 4。
        // 實測後果：報價項目 44,079 筆與出貨 37,913 筆全庫沒有任何一筆數量 ≥1000
        //（最大 999），凡是原值四位數以上的一律被截斷，而且完全不報錯。
        // 順手把全形逗號與不斷行空格(NBSP)一起清掉——ERP 報表偶爾會夾帶。
        $v = str_replace([',', '，', ' ', "\xC2\xA0"], '', $v);
        if (preg_match('/^([\d.]+)/', $v, $m)) return (float)$m[1];
        return null;
    }
}

// 解析整張工作表 → 回傳有效列陣列（carry-forward 帶值）
if (!function_exists('parseERPRowsFromSheet')) {
    function parseERPRowsFromSheet($allRows) {
        $validRows = [];
        $lastDate = $lastISNum = $lastClient = $lastWarehouse = null;
        foreach ($allRows as $row) {
            $r    = array_pad(array_values($row), 12, null);
            $colE = trim((string)($r[4] ?? ''));
            if ($colE === '' || in_array($colE, ['產品編號', '產品編號號', '品名規格'])) continue;
            $qty  = parseERPQty_erp(trim((string)($r[6] ?? '')));
            if ($qty === null) continue;

            $colA = trim((string)($r[0] ?? ''));
            $colB = trim((string)($r[1] ?? ''));
            $colC = trim((string)($r[2] ?? ''));
            $colD = trim((string)($r[3] ?? ''));
            $colF = trim((string)($r[5] ?? ''));
            $colH = trim((string)($r[7] ?? ''));
            $colK = trim((string)($r[10] ?? ''));

            if ($colB !== '') {
                $lastISNum     = $colB;
                $lastClient    = $colC;
                $lastWarehouse = $colD;
                if ($colA !== '') $lastDate = parseERPDate_erp($colA);
            }
            if ($lastISNum === null) continue;

            $n = str_replace(',', '', $colH);

            // 品名規格拆分（同退貨單邏輯）：空格左側 → Specification，右側 → Content
            // 若無空格，全部寫入 Content，Specification 為 NULL
            $isSpecLeft = null;
            $isContent  = null;
            if ($colF !== '') {
                $isSp = mb_strpos($colF, ' ');
                if ($isSp !== false) {
                    $isSpecLeft = mb_substr($colF, 0, $isSp);
                    $isContent  = mb_substr($colF, $isSp + 1);
                } else {
                    $isContent = $colF;
                }
            }

            $validRows[] = [
                'order_date'    => $lastDate,
                'is_number'     => $lastISNum,
                'client_name'   => mb_substr((string)$lastClient,    0, 50),
                'warehouse'     => mb_substr((string)$lastWarehouse,  0, 30),
                'product_id'    => mb_substr($colE, 0, 30),
                'd_setting_id'  => null,  // 由 Preview 步驟批次綁定
                'specification' => $isSpecLeft !== null ? mb_substr($isSpecLeft, 0, 80) : null,
                'content'       => $isContent  !== null ? mb_substr($isContent,  0, 100) : null,
                'qty'           => (int)$qty,
                // 單價保留小數，**不要在這裡先 round 掉**：ERP 有 10.3 這種單價，先四捨五入成 10
                // 就再也找不回來了。欄位型別若還是 INT，MySQL 收到小數會自己四捨五入（實測不報錯），
                // 行為與改動前完全相同；欄位改成 DECIMAL 之後就會自動保留小數。
                'unit_price'    => is_numeric($n) ? (float)$n : 0,
                'note'          => $colK !== '' ? mb_substr($colK, 0, 100) : null,
            ];
        }
        return $validRows;
    }
}

// 執行 DELETE + INSERT，回傳 ['deleted'=>N, 'inserted'=>M]
// 清除範圍限定在檔案本身的日期區間（含 $latestDate 上限）——使用者實測回報：若不設上限，
// 補匯一份只到舊年度的檔案（如僅 2022 年資料）會把 earliestDate 之後、檔案根本沒有涵蓋到的
// 未來期間既有資料（如 2023~現在）也一併清空，是誤刪；只清「即將被這份檔案取代」的區間才正確。
if (!function_exists('commitERPRows')) {
    function commitERPRows($db, $validRows, $earliestDate, $latestDate, $userId) {
        // 已綁定確認的出貨單（is_list.bind_locked）不刪、不改、IS_id 不動；ERP 內容不同的寫進待決定清單
        // 由管理員在「更新資料」頁的「ERP 差異確認」分頁逐欄決定（2026-11-11，唯一實作 is_bind_lock_lib.php）
        require_once __DIR__ . '/../../src/common/is_bind_lock_lib.php';
        isbl_ensure_schema($db);   // DDL 一定要在交易外
        $plan = isbl_plan($db, $validRows, $earliestDate, $latestDate);
        $uidInt = (int)$userId;

        $db->beginTransaction();
        isbl_mark($db, $plan['locked_ids'], $uidInt);   // 有綁定卻還沒有記號的，這次一併補上

        // is_bom_map（出貨-BOM對應）無 FK 約束需手動清，避免留下指向已刪 is_list 的孤兒列；
        // shipment_order_map 由 FK CASCADE 自動連鎖刪除、return_order_map.IS_id 由 FK SET NULL 自動處理。
        $delMap = $db->prepare("DELETE FROM is_bom_map WHERE IS_id IN (SELECT IS_id FROM is_list WHERE Order_date BETWEEN ? AND ? AND bind_locked=0)");
        $delMap->execute([$earliestDate, $latestDate]);

        $del = $db->prepare("DELETE FROM is_list WHERE Order_date BETWEEN ? AND ? AND bind_locked=0");
        $del->execute([$earliestDate, $latestDate]);
        $deletedRows = $del->rowCount();
        $validRows = $plan['insert'];

        $ins = $db->prepare("INSERT INTO is_list
            (Order_date, IS_number, Client_id, Client_name, Product_id, d_setting_id, Specification, Content,
             Qty, Unit_price, Order_id, Warehouse, Note, Created_By, Created_At)
            VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, NOW())");
        $insertCount = 0;
        foreach ($validRows as $vr) {
            $ins->execute([
                $vr['order_date'], $vr['is_number'], $vr['client_name'],
                $vr['product_id'], $vr['d_setting_id'], $vr['specification'], $vr['content'], $vr['qty'],
                $vr['unit_price'], $vr['warehouse'], $vr['note'], $userId,
            ]);
            $insertCount++;
        }
        $diffCount = isbl_record_diffs($db, $plan, $uidInt);
        // 別名客戶（如「如陽科技」→「如陽」）：補客戶編號、料號主檔改指到該客戶的正式那筆
        try { require_once __DIR__ . '/../../src/common/acc_lib.php'; acc_alias_apply_to_is_list($db); } catch (Throwable $e) { error_log('alias apply: '.$e->getMessage()); }
        $db->commit();
        return ['deleted' => $deletedRows, 'inserted' => $insertCount, 'locked' => count($plan['locked_ids']),
                'same' => $plan['same'], 'changed' => count($plan['changed']), 'missing' => count($plan['missing']), 'diffs' => $diffCount];
    }
}

// ── 料號綁定共用函式 ─────────────────────────────────────────────────────────

// 批次查詢 client_name → customer_id（精確比對 customer_list.customer）
if (!function_exists('lookupCustomerIdsByName')) {
    function lookupCustomerIdsByName($db, array $clientNames) {
        $map = [];
        $stmt = $db->prepare("SELECT customer_id FROM customer_list WHERE customer = ? OR customer_full = ? LIMIT 1");
        foreach (array_unique($clientNames) as $name) {
            $name = trim($name);
            if ($name === '') continue;
            $stmt->execute([$name, $name]);
            $cid = $stmt->fetchColumn();
            if ($cid !== false) { $map[$name] = $cid; continue; }
            // 找不到主檔簡稱／全名時，再查別名對照（例：出貨寫「如陽科技」、主檔是「如陽」）
            try {
                $al = $db->prepare("SELECT customer_id FROM acc_customer_alias WHERE alias_name = ? LIMIT 1");
                $al->execute([$name]);
                $acid = $al->fetchColumn();
                if ($acid !== false && $acid !== '') $map[$name] = $acid;
            } catch (Throwable $e) {}
        }
        return $map;
    }
}

// 以 (D_Setting_Id + Customer_Id) 雙條件綁定 d_setting，更新 rows 的 d_setting_id / customer_id
// $productKey: row 中料號欄位名，$clientKey: 客戶名稱欄位名
if (!function_exists('bindDSettingIds')) {
    function bindDSettingIds($db, array &$rows, $productKey, $clientKey, array $customerMap) {
        $cache = [];
        $stmtWith    = $db->prepare("SELECT d_id FROM d_setting WHERE D_Setting_Id = ? AND Customer_Id = ? LIMIT 1");
        $stmtWithout = $db->prepare("SELECT d_id FROM d_setting WHERE D_Setting_Id = ? AND (Customer_Id IS NULL OR Customer_Id = '') LIMIT 1");
        foreach ($rows as &$row) {
            $pid = $row[$productKey] ?? '';
            $cid = $customerMap[trim($row[$clientKey] ?? '')] ?? null;
            $row['customer_id'] = $cid;
            $key = $pid . '|' . ($cid ?? '');
            if (!array_key_exists($key, $cache)) {
                if ($cid !== null) {
                    $stmtWith->execute([$pid, $cid]);
                    $dId = $stmtWith->fetchColumn();
                } else {
                    $stmtWithout->execute([$pid]);
                    $dId = $stmtWithout->fetchColumn();
                }
                $cache[$key] = $dId !== false ? (int)$dId : null;
            }
            $row['d_setting_id'] = $cache[$key];
        }
        unset($row);
    }
}

// 自動建立缺少 d_setting 的料號（在 Commit 時才執行，不在 Preview 執行）
// 回傳實際新增的 d_setting 筆數
if (!function_exists('autoCreateDSettings')) {
    function autoCreateDSettings($db, array &$rows, $productKey, $remark, $userId) {
        $created = [];
        $chkWith    = $db->prepare("SELECT d_id FROM d_setting WHERE D_Setting_Id = ? AND Customer_Id = ? LIMIT 1");
        $chkWithout = $db->prepare("SELECT d_id FROM d_setting WHERE D_Setting_Id = ? AND (Customer_Id IS NULL OR Customer_Id = '') LIMIT 1");
        $ins = $db->prepare("INSERT INTO d_setting (D_Setting_Id, Customer_Id, Remark, Created_By) VALUES (?, ?, ?, ?)");
        foreach ($rows as &$row) {
            if ($row['d_setting_id'] !== null) continue;
            $pid = $row[$productKey] ?? '';
            if ($pid === '') continue;
            $cid = $row['customer_id'] ?? null;
            $key = $pid . '|' . ($cid ?? '');
            if (isset($created[$key])) {
                $row['d_setting_id'] = $created[$key]; continue;
            }
            // 再次確認（避免 Preview→Commit 時間差）
            if ($cid !== null) { $chkWith->execute([$pid, $cid]); $exist = $chkWith->fetchColumn(); }
            else                { $chkWithout->execute([$pid]);    $exist = $chkWithout->fetchColumn(); }
            if ($exist !== false) {
                $row['d_setting_id'] = (int)$exist;
            } else {
                $ins->execute([$pid, $cid, $remark, $userId]);
                $row['d_setting_id'] = (int)$db->lastInsertId();
                $created[$key] = $row['d_setting_id'];
            }
        }
        unset($row);
        return count($created);
    }
}

// ── 入口①：直接匯入（備用，非 AJAX）────────────────────────────────────────
if (isset($_GET['but']) && $_GET['but'] === 'IS_List_ERP') {
    set_time_limit(300);
    ini_set('memory_limit', '512M');
    $userId = $_SESSION['id'] ?? 'excel_import';

    if (isset($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK) {
        try {
            $spreadsheet = IOFactory::load($_FILES['file']['tmp_name']);
            $validRows   = parseERPRowsFromSheet($spreadsheet->getActiveSheet()->toArray());
            if (empty($validRows)) throw new Exception("未找到有效資料列，請確認檔案格式。");
            $dates = array_filter(array_column($validRows, 'order_date'));
            sort($dates);
            $earliestDate = $dates[0] ?? null;
            $latestDate   = end($dates) ?: null;
            if (!$earliestDate) throw new Exception("無法解析日期，請確認格式（如 115/01/01）。");
            $result = commitERPRows($db, $validRows, $earliestDate, $latestDate, $userId);
            $_SESSION['upload_message'] =
                "ERP出貨單直接匯入完成。\n" .
                "最早出貨日期：{$earliestDate}\n" .
                "已清除 {$earliestDate} 起（含當日）的 {$result['deleted']} 筆舊資料\n" .
                "新匯入 {$result['inserted']} 筆資料" .
                (!empty($result['locked']) ? "\n已綁定的出貨單 {$result['locked']} 筆保留不動" . (!empty($result['diffs']) ? "，{$result['diffs']} 筆與 ERP 不同已列入「ERP 差異確認」待管理員決定" : '') : '');
            header("Location: Upload_List.php?message=oth"); exit;
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            $_SESSION['upload_message'] = "ERP匯入失敗：" . $e->getMessage();
            header("Location: Upload_List.php?message=oth"); exit;
        }
    } else {
        $_SESSION['upload_message'] = "請選擇要上傳的檔案。";
        header("Location: Upload_List.php?message=oth"); exit;
    }
}

// ── 入口②：AJAX 預覽 — 解析 + 驗證 + 暫存 Session（30分鐘）────────────────
if (isset($_GET['but']) && $_GET['but'] === 'IS_List_ERP_Preview') {
    header('Content-Type: application/json; charset=utf-8');
    set_time_limit(120);
    ini_set('memory_limit', '512M');

    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        echo json_encode(['success' => false, 'message' => '請選擇要上傳的檔案']); exit;
    }

    try {
        $spreadsheet = IOFactory::load($_FILES['file']['tmp_name']);
        $allRows     = $spreadsheet->getActiveSheet()->toArray();

        // 1. 必要字樣掃描（前30行）— 阻擋性驗證
        $scannedText = '';
        foreach ($allRows as $i => $row) {
            if ($i >= 30) break;
            foreach ($row as $cell) { $scannedText .= (string)($cell ?? '') . '|'; }
        }
        $blockErrors = [];
        if (mb_strpos($scannedText, '銷貨單日報表') === false)
            $blockErrors[] = '找不到「銷貨單日報表」字樣，請確認是否為正確的 ERP 銷貨單日報表';
        if (mb_strpos($scannedText, '單據型別：日期別 明細表') === false)
            $blockErrors[] = '找不到「單據型別：日期別 明細表」字樣，請確認報表型別設定是否正確';
        if (!empty($blockErrors)) {
            echo json_encode(['success' => false, 'message' => '檔案格式驗證失敗', 'errors' => $blockErrors]); exit;
        }

        // 2. 欄位標題檢查
        $headerFound = false;
        foreach ($allRows as $i => $row) {
            if ($i >= 30) break;
            $r = array_pad(array_values($row), 8, null);
            if (mb_strpos((string)($r[0] ?? ''), '單據日期') !== false &&
                mb_strpos((string)($r[1] ?? ''), '單據號碼') !== false) {
                $headerFound = true; break;
            }
        }

        // 3. 解析有效列
        $validRows = parseERPRowsFromSheet($allRows);
        if (empty($validRows)) {
            echo json_encode(['success' => false, 'message' => '未找到有效資料列，請確認是否為 ERP 銷貨單日報表']); exit;
        }

        // 4. 出貨單號必須以 IS 開頭 — 阻擋性驗證
        $allISNums = array_unique(array_column($validRows, 'is_number'));
        $nonISNums = array_values(array_filter($allISNums, fn($n) => !preg_match('/^IS/', $n)));
        if (count($allISNums) > 0 && count($nonISNums) / count($allISNums) > 0.2) {
            $eg = implode('、', array_slice($nonISNums, 0, 3));
            echo json_encode([
                'success' => false,
                'message' => '出貨單號驗證失敗',
                'errors'  => ["出貨單號不符合 IS 開頭格式（共 " . count($nonISNums) . " 個不符，範例：{$eg}），請確認資料來源"],
            ]); exit;
        }

        // 5. 日期分析
        $dates = array_filter(array_column($validRows, 'order_date'));
        sort($dates);
        $earliestDate = $dates[0];
        $latestDate   = end($dates);

        // 6. 查詢 DB 將被清除的筆數（限定在檔案本身的日期區間內，不影響區間外的既有資料）
        $countStmt = $db->prepare("SELECT COUNT(*) FROM is_list WHERE Order_date BETWEEN ? AND ?");
        $countStmt->execute([$earliestDate, $latestDate]);
        $existingDeleteCount = (int)$countStmt->fetchColumn();

        // 7. 單價為0的比例
        $zeroPriceCnt = count(array_filter($validRows, fn($r) => $r['unit_price'] == 0));
        $zeroPricePct = count($validRows) > 0 ? $zeroPriceCnt / count($validRows) : 0;

        // 8. 料號綁定（含客戶驗證）：先查 customer_id，再用 D_Setting_Id + Customer_Id 雙條件比對
        $customerMap = lookupCustomerIdsByName($db, array_column($validRows, 'client_name'));
        bindDSettingIds($db, $validRows, 'product_id', 'client_name', $customerMap);
        $boundCount      = count(array_filter(array_column($validRows, 'd_setting_id')));
        $autoCreateCount = count($validRows) - $boundCount; // Preview 估算：不符合的列將在 Commit 時自動建立料號

        // 9. 前10筆預覽（DEBUG 用）
        $previewRows = array_slice($validRows, 0, 5);

        // 10. 彙整警告（非阻擋性）
        $warnings    = [];
        $today       = date('Y-m-d');
        $halfYearAgo = date('Y-m-d', strtotime('-6 months'));

        if (!$headerFound)
            $warnings[] = "未找到標準欄位標題（單據日期、單據號碼），請確認欄位順序";
        if ($earliestDate > $today)
            $warnings[] = "最早日期 {$earliestDate} 為未來日期，請確認資料是否正確";
        if ($earliestDate < $halfYearAgo)
            $warnings[] = "最早日期 {$earliestDate} 超過6個月前，將大量清除歷史資料（{$existingDeleteCount} 筆）";
        if ($zeroPricePct > 0.5)
            $warnings[] = "超過50%的單價為0（共 {$zeroPriceCnt} 筆），請確認單價欄位是否正確";

        // 10b. 已綁定確認的出貨單：不清除、不覆蓋，內容不同的交管理員決定（is_bind_lock_lib.php）
        require_once __DIR__ . '/../../src/common/is_bind_lock_lib.php';
        $lockPlan = isbl_plan($db, $validRows, $earliestDate, $latestDate);
        $lockedInRange = 0;
        if ($lockPlan['locked_ids']) {
            $q = $db->prepare("SELECT COUNT(*) FROM is_list WHERE Order_date BETWEEN ? AND ? AND IS_id IN (" . implode(',', array_map('intval', $lockPlan['locked_ids'])) . ")");
            $q->execute([$earliestDate, $latestDate]);
            $lockedInRange = (int)$q->fetchColumn();
        }
        $existingDeleteCount = max(0, (int)$existingDeleteCount - $lockedInRange);
        if (count($lockPlan['changed']) + count($lockPlan['missing']) > 0)
            $warnings[] = '已綁定的出貨單中有 ' . count($lockPlan['changed']) . ' 筆與 ERP 內容不同、' . count($lockPlan['missing']) . ' 筆在檔案裡找不到：一律不覆蓋，匯入後請管理員到「ERP 差異確認」分頁逐筆決定';

        // 11. 暫存至 Session
        $_SESSION['erp_import_rows']     = $validRows;
        $_SESSION['erp_import_earliest'] = $earliestDate;
        $_SESSION['erp_import_latest']   = $latestDate;
        $_SESSION['erp_import_ts']       = time();

        echo json_encode([
            'success'               => true,
            'header_ok'             => $headerFound,
            'total_rows'            => count($validRows),
            'date_min'              => $earliestDate,
            'date_max'              => $latestDate,
            'existing_delete_count' => $existingDeleteCount,
            'locked_count'          => count($lockPlan['locked_ids']),
            'locked_same'           => $lockPlan['same'],
            'locked_changed'        => count($lockPlan['changed']),
            'locked_missing'        => count($lockPlan['missing']),
            'insert_count'          => count($lockPlan['insert']),
            'is_numbers_sample'     => array_values(array_slice($allISNums, 0, 5)),
            'bound_count'        => $boundCount,
            'auto_create_count'  => $autoCreateCount,
            'warnings'           => $warnings,
            'preview_rows'       => $previewRows,
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => '解析失敗：' . $e->getMessage()]);
    }
    exit;
}

// ── 入口③：AJAX 確認匯入 — 讀 Session → 自動建立料號 → DELETE + INSERT ────
if (isset($_GET['but']) && $_GET['but'] === 'IS_List_ERP_Commit') {
    header('Content-Type: application/json; charset=utf-8');

    if (!isset($_SESSION['erp_import_rows']) || time() - (int)($_SESSION['erp_import_ts'] ?? 0) > 1800) {
        echo json_encode(['success' => false, 'message' => '預覽資料已過期（超過30分鐘），請重新上傳檔案']); exit;
    }

    $validRows    = $_SESSION['erp_import_rows'];
    $earliestDate = $_SESSION['erp_import_earliest'];
    $latestDate   = $_SESSION['erp_import_latest'];
    $userId       = $_SESSION['id'] ?? 'excel_import';
    unset($_SESSION['erp_import_rows'], $_SESSION['erp_import_earliest'], $_SESSION['erp_import_latest'], $_SESSION['erp_import_ts']);

    try {
        // 自動建立在 Preview 時未找到對應的料號
        $newDCount = autoCreateDSettings($db, $validRows, 'product_id', '匯入出貨單自動建立', $userId);
        $result = commitERPRows($db, $validRows, $earliestDate, $latestDate, $userId);
        $msg = "匯入完成！清除 {$result['deleted']} 筆舊資料，新增 {$result['inserted']} 筆";
        if ($newDCount > 0) $msg .= "，自動建立 {$newDCount} 筆新料號";
        if (!empty($result['locked'])) $msg .= "。已綁定的出貨單 {$result['locked']} 筆保留不動（內容相同 {$result['same']} 筆）";
        if (!empty($result['diffs'])) $msg .= "，其中 {$result['changed']} 筆與 ERP 內容不同、{$result['missing']} 筆在檔案裡找不到，已列入「ERP 差異確認」待管理員決定";
        recordUploadLog($db, 'upload_is_erp');
        echo json_encode([
            'success'          => true,
            'deleted_rows'     => $result['deleted'],
            'inserted_rows'    => $result['inserted'],
            'new_d_count'      => $newDCount,
            'message'          => $msg,
        ]);
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        echo json_encode(['success' => false, 'message' => '匯入失敗：' . $e->getMessage()]);
    }
    exit;
}

// ══════════════════════════════════════════════════════════════════════════════
// ERP 退貨單匯入 (ir_track) — 共用函式 + AJAX 預覽/確認
// 前置作業：需先在 phpMyAdmin 執行 ALTER TABLE（見部署說明）
// ══════════════════════════════════════════════════════════════════════════════

// 解析退貨單列 — 兩段掃描
// ERP 格式特殊：公司簡稱/倉庫在單據號碼的【下一行】，需先建 IR_no→(date,client,warehouse) 映射
if (!function_exists('parseIRRowsFromSheet')) {
    function parseIRRowsFromSheet($allRows) {

        // ── 第一段：建立 IR_no → 日期/客戶/倉庫 映射表 ──────────────────────
        $orderMap = [];   // [ ir_no => ['date'=>..., 'client'=>..., 'warehouse'=>...] ]
        $lastIRNo = null;
        foreach ($allRows as $row) {
            $r    = array_pad(array_values($row), 12, null);
            $colA = trim((string)($r[0] ?? ''));
            $colB = trim((string)($r[1] ?? ''));
            $colC = trim((string)($r[2] ?? ''));
            $colD = trim((string)($r[3] ?? ''));

            if ($colB !== '' && preg_match('/^IR\d+$/', $colB)) {
                // 新的退貨單起始行（有 IR_no）
                $lastIRNo = $colB;
                if (!isset($orderMap[$lastIRNo])) {
                    $orderMap[$lastIRNo] = ['date' => parseERPDate_erp($colA), 'client' => '', 'warehouse' => ''];
                }
                // 若這行同時有客戶資訊（部分ERP格式）
                if ($colC !== '') {
                    $orderMap[$lastIRNo]['client']    = $colC;
                    $orderMap[$lastIRNo]['warehouse'] = $colD;
                }
            } elseif ($lastIRNo !== null && $colC !== '' && $colB === '') {
                // 客戶行：B欄空、C欄有值 → 屬於上一個 IR_no 的客戶資訊
                $orderMap[$lastIRNo]['client']    = $colC;
                $orderMap[$lastIRNo]['warehouse'] = $colD;
            }
        }

        // ── 第二段：解析商品行，使用映射表帶入客戶資訊 ──────────────────────
        $validRows = [];
        $lastIRNo  = null;
        foreach ($allRows as $row) {
            $r    = array_pad(array_values($row), 12, null);
            $colE = trim((string)($r[4] ?? ''));

            // 沒有產品編號 → 跳過（標題行、合計行、客戶行、空白行）
            if ($colE === '' || in_array($colE, ['產品編號', '產品編號號', '品名規格'])) continue;
            $qty = parseERPQty_erp(trim((string)($r[6] ?? '')));
            if ($qty === null) continue;

            $colB = trim((string)($r[1] ?? ''));
            if ($colB !== '' && preg_match('/^IR\d+$/', $colB)) $lastIRNo = $colB;
            if ($lastIRNo === null || !isset($orderMap[$lastIRNo])) continue;

            $order = $orderMap[$lastIRNo];
            $colF  = trim((string)($r[5] ?? ''));
            $colH  = trim((string)($r[7] ?? ''));
            $colK  = trim((string)($r[10] ?? ''));
            $n     = str_replace(',', '', $colH);

            // 品名規格拆分：空格左側 → Specification（品名），空格右側 → IR_ps（退貨原因）
            // 若無空格，全部寫入 IR_ps，Specification 為 NULL
            // 注意：必須用 mb_strpos，避免中文字元造成 byte/字元位置不一致
            $specLeft = null;
            $irPsVal  = null;
            if ($colF !== '') {
                $sp = mb_strpos($colF, ' ');
                if ($sp !== false) {
                    $specLeft = mb_substr($colF, 0, $sp);
                    $irPsVal  = mb_substr($colF, $sp + 1);
                } else {
                    $irPsVal = $colF;
                }
            }

            $validRows[] = [
                'ir_date'       => $order['date'],
                'ir_no'         => mb_substr($lastIRNo, 0, 20),
                'client_name'   => mb_substr($order['client'], 0, 50),
                'warehouse'     => mb_substr($order['warehouse'], 0, 30),
                'd_id'          => mb_substr($colE, 0, 30),
                'd_setting_id'  => null,  // 由 Preview 步驟綁定
                'customer_id'   => null,  // 由 bindDSettingIds 填入
                'specification' => $specLeft !== null ? mb_substr($specLeft, 0, 80) : null,
                'ir_ps'         => $irPsVal  !== null ? mb_substr($irPsVal,  0, 300) : null,
                'qty'           => (int)$qty,
                // 單價保留小數，**不要在這裡先 round 掉**：ERP 有 10.3 這種單價，先四捨五入成 10
                // 就再也找不回來了。欄位型別若還是 INT，MySQL 收到小數會自己四捨五入（實測不報錯），
                // 行為與改動前完全相同；欄位改成 DECIMAL 之後就會自動保留小數。
                'unit_price'    => is_numeric($n) ? (float)$n : 0,
                'erp_note'      => $colK !== '' ? mb_substr($colK, 0, 100) : null,
            ];
        }
        return $validRows;
    }
}

// 遞迴刪除：由最深層子孫資料表往上刪，解決任意深度的 FK 鏈
if (!function_exists('cascadeDeleteByIds')) {
    function cascadeDeleteByIds($db, $tableName, $pkColumn, $ids) {
        if (empty($ids)) return;
        $inList = implode(',', array_map('intval', $ids));

        // 查詢所有直接子資料表（FK 指向此 table.pkColumn）
        $fkStmt = $db->prepare("
            SELECT TABLE_NAME, COLUMN_NAME
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE REFERENCED_TABLE_NAME = ?
              AND REFERENCED_COLUMN_NAME = ?
              AND TABLE_SCHEMA = DATABASE()
        ");
        $fkStmt->execute([$tableName, $pkColumn]);

        foreach ($fkStmt->fetchAll(PDO::FETCH_ASSOC) as $ct) {
            $childTable = $ct['TABLE_NAME'];
            $childFKCol = $ct['COLUMN_NAME'];

            // 找出子資料表的 PK 欄位
            $pkStmt = $db->prepare("
                SELECT COLUMN_NAME FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
                  AND COLUMN_KEY = 'PRI' LIMIT 1
            ");
            $pkStmt->execute([$childTable]);
            $childPK = $pkStmt->fetchColumn();

            if ($childPK) {
                // 取得待刪子記錄的 PK 值，遞迴處理孫子層
                $childIdRows = $db->query(
                    "SELECT `{$childPK}` FROM `{$childTable}` WHERE `{$childFKCol}` IN ({$inList})"
                );
                $childIds = $childIdRows->fetchAll(PDO::FETCH_COLUMN);
                cascadeDeleteByIds($db, $childTable, $childPK, $childIds);
            }

            // 刪除子記錄
            $db->exec("DELETE FROM `{$childTable}` WHERE `{$childFKCol}` IN ({$inList})");
        }
    }
}

// 鎖帳保護：區間內（或檔案單號對得到）的退貨明細，只要有一筆已鎖帳（對帳單鎖帳／已開傳票／已開發票），
// 該退貨單號整張保留——不刪、不重建（重建會換 IR_id，鎖帳憑證就對不到了）。回傳 [IR_no => 原因]
if (!function_exists('irLockedNos')) {
    function irLockedNos($db, $validRows, $from, $to) {
        require_once __DIR__ . '/../../src/common/acc_import_guard_lib.php';
        $ids = [];
        $st = $db->prepare("SELECT IR_id, IR_no FROM ir_track WHERE IR_date BETWEEN ? AND ?");
        $st->execute([$from, $to]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $ids[(int)$r['IR_id']] = $r['IR_no'];
        $nos = array_values(array_unique(array_filter(array_column($validRows, 'ir_no'))));
        foreach (array_chunk($nos, 500) as $chunk) {
            $q = $db->prepare("SELECT IR_id, IR_no FROM ir_track WHERE IR_no IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")");
            $q->execute($chunk);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $ids[(int)$r['IR_id']] = $r['IR_no'];
        }
        $out = [];
        foreach (acc_import_locked_ids($db, 'IR', array_keys($ids)) as $id => $why) $out[$ids[$id]] = $why;
        return $out;
    }
}

// 執行退貨單 DELETE(cascade) + INSERT
// 清除範圍限定在檔案本身的日期區間（含 $latestDate 上限），理由同 commitERPRows()。
if (!function_exists('commitIRRows')) {
    function commitIRRows($db, $validRows, $earliestDate, $latestDate, $userId) {
        $lockedNos = irLockedNos($db, $validRows, $earliestDate, $latestDate);   // 鎖帳保護（IR_no => 原因）
        $db->beginTransaction();

        // 找出將被清除的 IR_id（鎖帳單號整張保留），遞迴刪除所有子孫資料表記錄後再刪主表
        $findIds = $db->prepare("SELECT IR_id, IR_no FROM ir_track WHERE IR_date BETWEEN ? AND ?");
        $findIds->execute([$earliestDate, $latestDate]);
        $idsToDelete = [];
        foreach ($findIds->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!isset($lockedNos[$r['IR_no']])) $idsToDelete[] = (int)$r['IR_id'];
        }

        if (!empty($idsToDelete)) {
            cascadeDeleteByIds($db, 'ir_track', 'IR_id', $idsToDelete);
            $deletedRows = 0;
            foreach (array_chunk($idsToDelete, 500) as $chunk) {
                $d = $db->exec("DELETE FROM ir_track WHERE IR_id IN (" . implode(',', $chunk) . ")");
                $deletedRows += (int)$d;
            }
        } else {
            $deletedRows = 0;
        }
        // 檔案裡屬於鎖帳單號的列不重建（保留原樣）
        $skippedLocked = 0;
        $validRows = array_values(array_filter($validRows, function ($vr) use ($lockedNos, &$skippedLocked) {
            if (isset($lockedNos[$vr['ir_no']])) { $skippedLocked++; return false; }
            return true;
        }));

        // INSERT（需先在 phpMyAdmin 執行 ALTER TABLE 新增欄位）
        $ins = $db->prepare("INSERT INTO ir_track
            (IR_date, IR_no, Client_name, Warehouse, d_id, d_setting_id, Specification,
             Qty, Unit_price, IR_ps, ERP_note, has_ncr, IR_status, Created_By, Created_At)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, NOW())");
        $insertCount = 0;
        foreach ($validRows as $vr) {
            $ins->execute([
                $vr['ir_date'],      $vr['ir_no'],        $vr['client_name'],
                $vr['warehouse'],    $vr['d_id'],          $vr['d_setting_id'],
                $vr['specification'],$vr['qty'],           $vr['unit_price'],
                $vr['ir_ps'],        $vr['erp_note'],      $userId,
            ]);
            $insertCount++;
        }
        $db->commit();
        return ['deleted' => $deletedRows, 'inserted' => $insertCount, 'locked_nos' => count($lockedNos), 'skipped_locked' => $skippedLocked];
    }
}

// ── 退貨單 AJAX 預覽 ─────────────────────────────────────────────────────────
if (isset($_GET['but']) && $_GET['but'] === 'IR_List_ERP_Preview') {
    header('Content-Type: application/json; charset=utf-8');
    set_time_limit(120);
    ini_set('memory_limit', '512M');

    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        echo json_encode(['success' => false, 'message' => '請選擇要上傳的檔案']); exit;
    }

    try {
        $spreadsheet = IOFactory::load($_FILES['file']['tmp_name']);
        $allRows     = $spreadsheet->getActiveSheet()->toArray();

        // 1. 必要字樣掃描 — 阻擋性驗證
        $scannedText = '';
        foreach ($allRows as $i => $row) {
            if ($i >= 30) break;
            foreach ($row as $cell) { $scannedText .= (string)($cell ?? '') . '|'; }
        }
        $blockErrors = [];
        if (mb_strpos($scannedText, '銷貨退回日報表') === false)
            $blockErrors[] = '找不到「銷貨退回日報表」字樣，請確認是否為正確的 ERP 銷貨退回日報表';
        if (mb_strpos($scannedText, '單據型別：日期別 明細表') === false)
            $blockErrors[] = '找不到「單據型別：日期別 明細表」字樣，請確認報表型別設定';
        if (!empty($blockErrors)) {
            echo json_encode(['success' => false, 'message' => '檔案格式驗證失敗', 'errors' => $blockErrors]); exit;
        }

        // 2. 欄位標題檢查
        $headerFound = false;
        foreach ($allRows as $i => $row) {
            if ($i >= 30) break;
            $r = array_pad(array_values($row), 8, null);
            if (mb_strpos((string)($r[0] ?? ''), '單據日期') !== false &&
                mb_strpos((string)($r[1] ?? ''), '單據號碼') !== false) {
                $headerFound = true; break;
            }
        }

        // 3. 解析有效列
        $validRows = parseIRRowsFromSheet($allRows);
        if (empty($validRows)) {
            echo json_encode(['success' => false, 'message' => '未找到有效資料列，請確認檔案格式']); exit;
        }

        // 4. 退貨單號必須以 IR 開頭 — 阻擋性驗證
        $allIRNums = array_unique(array_column($validRows, 'ir_no'));
        $nonIRNums = array_values(array_filter($allIRNums, fn($n) => !preg_match('/^IR/', $n)));
        if (count($allIRNums) > 0 && count($nonIRNums) / count($allIRNums) > 0.2) {
            $eg = implode('、', array_slice($nonIRNums, 0, 3));
            echo json_encode([
                'success' => false, 'message' => '退貨單號驗證失敗',
                'errors'  => ["退貨單號不符合 IR 開頭格式（共 " . count($nonIRNums) . " 個不符，範例：{$eg}），請確認資料來源"],
            ]); exit;
        }

        // 5. 日期分析
        $dates = array_filter(array_column($validRows, 'ir_date'));
        sort($dates);
        $earliestDate = $dates[0];
        $latestDate   = end($dates);

        // 6. 查詢 DB 將被清除的筆數（限定在檔案本身的日期區間內，不影響區間外的既有資料）
        $countStmt = $db->prepare("SELECT COUNT(*) FROM ir_track WHERE IR_date BETWEEN ? AND ?");
        $countStmt->execute([$earliestDate, $latestDate]);
        $existingDeleteCount = (int)$countStmt->fetchColumn();

        // 7. 彙整警告
        $warnings = [];
        $today       = date('Y-m-d');
        $halfYearAgo = date('Y-m-d', strtotime('-6 months'));
        if (!$headerFound)
            $warnings[] = "未找到標準欄位標題（單據日期、單據號碼），請確認欄位順序";
        if ($earliestDate > $today)
            $warnings[] = "最早日期 {$earliestDate} 為未來日期，請確認資料是否正確";
        if ($earliestDate < $halfYearAgo)
            $warnings[] = "最早日期 {$earliestDate} 超過6個月前，將大量清除歷史資料（{$existingDeleteCount} 筆）";
        $irLockedPrev = irLockedNos($db, $validRows, $earliestDate, $latestDate);
        if ($irLockedPrev) $warnings[] = "🔒 其中 " . count($irLockedPrev) . " 張退貨單已鎖帳（對帳單鎖帳／已開傳票／已開發票），匯入時整張保留不更動";

        // 8. 料號綁定（含客戶驗證）
        $irCustomerMap = lookupCustomerIdsByName($db, array_column($validRows, 'client_name'));
        bindDSettingIds($db, $validRows, 'd_id', 'client_name', $irCustomerMap);
        $boundCount      = count(array_filter(array_column($validRows, 'd_setting_id')));
        $autoCreateCount = count($validRows) - $boundCount;

        // 9. 前10筆預覽（DEBUG 用，前端可控制顯示/隱藏）
        $previewRows = array_slice($validRows, 0, 5);

        // 10. 暫存 Session
        $_SESSION['ir_import_rows']     = $validRows;
        $_SESSION['ir_import_earliest'] = $earliestDate;
        $_SESSION['ir_import_latest']   = $latestDate;
        $_SESSION['ir_import_ts']       = time();

        echo json_encode([
            'success'               => true,
            'header_ok'             => $headerFound,
            'total_rows'            => count($validRows),
            'date_min'              => $earliestDate,
            'date_max'              => $latestDate,
            'existing_delete_count' => $existingDeleteCount,
            'ir_numbers_sample'  => array_values(array_slice($allIRNums, 0, 5)),
            'bound_count'        => $boundCount,
            'auto_create_count'  => $autoCreateCount,
            'warnings'           => $warnings,
            'preview_rows'       => $previewRows,
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => '解析失敗：' . $e->getMessage()]);
    }
    exit;
}

// ── 退貨單 AJAX 確認匯入 ─────────────────────────────────────────────────────
if (isset($_GET['but']) && $_GET['but'] === 'IR_List_ERP_Commit') {
    header('Content-Type: application/json; charset=utf-8');

    if (!isset($_SESSION['ir_import_rows']) || time() - (int)($_SESSION['ir_import_ts'] ?? 0) > 1800) {
        echo json_encode(['success' => false, 'message' => '預覽資料已過期（超過30分鐘），請重新上傳檔案']); exit;
    }

    $validRows    = $_SESSION['ir_import_rows'];
    $earliestDate = $_SESSION['ir_import_earliest'];
    $latestDate   = $_SESSION['ir_import_latest'];
    $userId       = $_SESSION['id'] ?? 'excel_import';
    unset($_SESSION['ir_import_rows'], $_SESSION['ir_import_earliest'], $_SESSION['ir_import_latest'], $_SESSION['ir_import_ts']);

    try {
        $newDCount = autoCreateDSettings($db, $validRows, 'd_id', '匯入退貨單自動建立', $userId);
        $result = commitIRRows($db, $validRows, $earliestDate, $latestDate, $userId);
        $msg = "匯入完成！清除 {$result['deleted']} 筆舊資料，新增 {$result['inserted']} 筆";
        if ($newDCount > 0) $msg .= "，自動建立 {$newDCount} 筆新料號";
        if (!empty($result['locked_nos'])) $msg .= "。🔒 鎖帳保護：{$result['locked_nos']} 張退貨單已鎖帳（對帳單鎖帳／已開傳票／已開發票），整張保留未更動";
        recordUploadLog($db, 'upload_ir_erp');
        echo json_encode(['locked_nos' => (int)($result['locked_nos'] ?? 0),
            'success'       => true,
            'deleted_rows'  => $result['deleted'],
            'inserted_rows' => $result['inserted'],
            'new_d_count'   => $newDCount,
            'message'       => $msg,
        ]);
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        echo json_encode(['success' => false, 'message' => '匯入失敗：' . $e->getMessage()]);
    }
    exit;
}

// 加工單價匯入 (bom_ing_transfer_log)
if ($_GET['but'] == 'transfer_log') {

    set_time_limit(300);        // 最多執行 5 分鐘
    ini_set('memory_limit', '512M');

    if (!function_exists('quoteValue')) {
        function quoteValue($value) {
            return (is_null($value) || trim($value) === '' || strtoupper(trim($value)) === 'NULL') ? null : trim($value);
        }
    }

    if (!function_exists('convertDateFormat')) {
        function convertDateFormat($date) {
            if (empty($date)) return null;
            if (is_numeric($date)) {
                if ($date > 25569) {
                    try {
                        return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($date)->format('Y-m-d H:i:s');
                    } catch (Exception $e) {}
                }
            }
            $formatsToTry = ['Y/n/j g:i:s A', 'Y/m/d H:i:s', 'Y-m-d H:i:s', 'Y/m/d', 'Y-m-d'];
            foreach ($formatsToTry as $format) {
                $dateTime = DateTime::createFromFormat($format, trim($date));
                if ($dateTime) return $dateTime->format('Y-m-d H:i:s');
            }
            return null;
        }
    }

    if (isset($_FILES['file']['name'])) {
        $file = $_FILES['file']['tmp_name'];
        $originalName = $_FILES['file']['name'];
        $fileExt = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        // 準備共用語句（loss_manual 欄位要先確認存在，UPDATE 語法用到它）
        require_once __DIR__ . '/../../src/common/billing_month_lib.php';
        eg_bm_ensure_schema($db);
        // 重複判斷：transfer_no 單獨唯一
        $checkStmt = $db->prepare("SELECT COUNT(*) FROM `bom_ing_transfer_log` WHERE `transfer_no` = ?");

        // 新增語法
        $insertStmt = $db->prepare("INSERT INTO `bom_ing_transfer_log`
            (`bom`, `bom_sn`, `maker_from`, `maker_to`, `sqty`, `transfer_date`, `transfer_no`, `product_id`, `transfer_qty`, `loss_qty`, `price`, `process_amount`, `tax_amount`, `paid_qty`, `invoice_date`, `invoice_ym`, `note`, `note2`, `changed_by`, `created_at`, `modified_at`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

        // 更新語法（transfer_no 為條件，依需求更新指定欄位）
        $updateStmt = $db->prepare("UPDATE `bom_ing_transfer_log` SET
            `sqty` = ?, `transfer_date` = IF(`edit_manual` = 1, `transfer_date`, ?), `transfer_qty` = ?, `loss_qty` = IF(`loss_manual` = 1, `loss_qty`, ?), `price` = ?,
            `process_amount` = ?, `tax_amount` = ?, `paid_qty` = ?, `invoice_date` = ?,
            `invoice_ym` = ?, `note` = IF(`edit_manual` = 1, `note`, ?), `note2` = IF(`edit_manual` = 1, `note2`, ?), `changed_by` = ?, `modified_at` = ?
            WHERE `transfer_no` = ?");

        // 準備一個語句來根據 user_cname 查找 user.id
        $userStmt = $db->prepare("SELECT id FROM user WHERE user_cname = ?");

        $insertCount = 0;
        $updateCount = 0;
        $skipped_transfers = [];

        try {
            if ($fileExt === 'sql') {
                // ===== SQL 檔案處理 =====
                $sqlContent = file_get_contents($file);

                // 逐字元解析所有 INSERT INTO tmp_transfer_import 的 VALUES 區塊
                // SQL 欄位對應順序（依 INSERT INTO tmp_transfer_import 的欄位定義）：
                // bom(0), bom_sn(1), maker_from(2), maker_to(3), sqty(4), t_date(5), t_no(6),
                // p_id(7), t_qty(8), l_qty(9), price(10), p_amt(11), tax_amt(12), paid_qty(13),
                // inv_date(14), inv_ym(15), note(16), note2(17), cb(18), c_at(19), m_at(20)
                $allRowStrings = [];
                $len = strlen($sqlContent);
                $searchFrom = 0;

                // 循環找所有 INSERT INTO tmp_transfer_import 段落
                while (($insertPos = stripos($sqlContent, 'INSERT INTO tmp_transfer_import', $searchFrom)) !== false) {
                    $valuesStart = stripos($sqlContent, 'VALUES', $insertPos);
                    if ($valuesStart === false) break;
                    $i = $valuesStart + strlen('VALUES');

                    while ($i < $len) {
                        // 跳過空白
                        while ($i < $len && in_array($sqlContent[$i], [' ', "\t", "\n", "\r"])) $i++;
                        if ($i >= $len) break;
                        // 遇到非 '(' 表示此段 VALUES 結束
                        if ($sqlContent[$i] !== '(') break;
                        // 逐字元收集這一列，追蹤引號與括號深度
                        $i++; // 跳過開頭 '('
                        $rowContent = '';
                        $inQuote = false;
                        $quoteChar = '';
                        $depth = 1;
                        while ($i < $len && $depth > 0) {
                            $ch = $sqlContent[$i];
                            if ($inQuote) {
                                if ($ch === '\\') {
                                    $rowContent .= $ch;
                                    $i++;
                                    if ($i < $len) { $rowContent .= $sqlContent[$i]; $i++; }
                                    continue;
                                }
                                if ($ch === $quoteChar) $inQuote = false;
                                $rowContent .= $ch;
                            } else {
                                if ($ch === "'" || $ch === '"') { $inQuote = true; $quoteChar = $ch; $rowContent .= $ch; }
                                elseif ($ch === '(') { $depth++; $rowContent .= $ch; }
                                elseif ($ch === ')') { $depth--; if ($depth > 0) $rowContent .= $ch; }
                                else { $rowContent .= $ch; }
                            }
                            $i++;
                        }
                        $allRowStrings[] = $rowContent;
                        // 跳過列間的逗號與空白
                        while ($i < $len && in_array($sqlContent[$i], [' ', "\t", "\n", "\r", ','])) $i++;
                    }
                    $searchFrom = $i; // 從目前位置繼續找下一段
                }

                if (empty($allRowStrings)) {
                    throw new Exception("無法在 SQL 檔案中找到任何資料列");
                }

                $parsedCount = count($allRowStrings); // 記錄解析到的總列數，用於除錯
                $skippedCount = 0;

                foreach ($allRowStrings as $rowStr) {
                    // 逐字元解析逗號分隔的欄位值，正確處理字串內的逗號與括號
                    $values = [];
                    $current = '';
                    $inQuote = false;
                    $quoteChar = '';
                    $depth = 0;
                    for ($j = 0; $j < strlen($rowStr); $j++) {
                        $ch = $rowStr[$j];
                        if ($inQuote) {
                            if ($ch === '\\') {
                                $current .= $ch;
                                $j++;
                                if ($j < strlen($rowStr)) { $current .= $rowStr[$j]; }
                                continue;
                            }
                            if ($ch === $quoteChar) $inQuote = false;
                            $current .= $ch;
                        } else {
                            if ($ch === "'" || $ch === '"') { $inQuote = true; $quoteChar = $ch; $current .= $ch; }
                            elseif ($ch === '(') { $depth++; $current .= $ch; }
                            elseif ($ch === ')') { $depth--; $current .= $ch; }
                            elseif ($ch === ',' && $depth === 0) {
                                $values[] = trim($current);
                                $current = '';
                                continue;
                            } else { $current .= $ch; }
                        }
                    }
                    $values[] = trim($current);

                    // 清理每個值：移除引號，NULL 轉為 null
                    $cleanVals = [];
                    foreach ($values as $v) {
                        $v = trim($v);
                        if (strtoupper($v) === 'NULL' || $v === '') {
                            $cleanVals[] = null;
                        } else {
                            // 移除首尾單引號
                            $cleanVals[] = trim($v, "'");
                        }
                    }

                    // 補齊欄位
                    $cleanVals = array_pad($cleanVals, 21, null);

                    $transfer_no = $cleanVals[6]; // t_no
                    $bom_sn      = $cleanVals[1]; // bom_sn

                    if (empty($transfer_no)) { $skippedCount++; continue; }
                    if ($bom_sn === null) {
                        $skipped_transfers[] = $transfer_no;
                        $skippedCount++;
                        continue;
                    }

                    // cb 欄位查 user.id
                    $cb_name = $cleanVals[18];
                    $changed_by_id = 99991;
                    if (!empty($cb_name)) {
                        $userStmt->execute([$cb_name]);
                        $user_record = $userStmt->fetch(PDO::FETCH_ASSOC);
                        if ($user_record && isset($user_record['id'])) {
                            $changed_by_id = $user_record['id'];
                        }
                    }

                    $transfer_date_val = eg_transfer_fix_date($transfer_no, convertDateFormat($cleanVals[5]));
                    $inv_date_val      = convertDateFormat($cleanVals[14]);
                    $c_at_val          = convertDateFormat($cleanVals[19]);
                    $m_at_val          = convertDateFormat($cleanVals[20]);

                    $checkStmt->execute([$transfer_no]);
                    if ($checkStmt->fetchColumn() > 0) {
                        // 更新：依需求欄位
                        $updateStmt->execute([
                            $cleanVals[4],   // sqty
                            $transfer_date_val, // transfer_date
                            $cleanVals[8],   // transfer_qty
                            $cleanVals[9],   // loss_qty
                            $cleanVals[10],  // price
                            $cleanVals[11],  // process_amount
                            $cleanVals[12],  // tax_amount
                            $cleanVals[13],  // paid_qty
                            $inv_date_val,   // invoice_date
                            $cleanVals[15],  // invoice_ym
                            $cleanVals[16],  // note
                            $cleanVals[17],  // note2
                            $changed_by_id,  // changed_by
                            $m_at_val ?: date('Y-m-d H:i:s'), // modified_at
                            $transfer_no     // WHERE transfer_no
                        ]);
                        $updateCount++;
                    } else {
                        $insertStmt->execute([
                            $cleanVals[0],   // bom
                            $bom_sn,         // bom_sn
                            $cleanVals[2],   // maker_from
                            $cleanVals[3],   // maker_to
                            $cleanVals[4],   // sqty
                            $transfer_date_val, // transfer_date
                            $transfer_no,    // transfer_no
                            $cleanVals[7],   // product_id
                            $cleanVals[8],   // transfer_qty
                            $cleanVals[9],   // loss_qty
                            $cleanVals[10],  // price
                            $cleanVals[11],  // process_amount
                            $cleanVals[12],  // tax_amount
                            $cleanVals[13],  // paid_qty
                            $inv_date_val,   // invoice_date
                            $cleanVals[15],  // invoice_ym
                            $cleanVals[16],  // note
                            $cleanVals[17],  // note2
                            $changed_by_id,  // changed_by
                            $c_at_val ?: date('Y-m-d H:i:s'), // created_at
                            $m_at_val ?: date('Y-m-d H:i:s')  // modified_at
                        ]);
                        $insertCount++;
                    }
                }

            } else {
                // ===== Excel 檔案處理 =====
                $spreadsheet = IOFactory::load($file);
                $sheet = $spreadsheet->getActiveSheet();
                $data = $sheet->toArray();
                $data = array_slice($data, 1); // 跳過標頭列

                foreach ($data as $row) {
                    // 確保欄位足夠 (A-V 共 22 欄)
                    if (count($row) < 22) {
                        $row = array_pad($row, 22, null);
                    }

                    // 對應 Excel 欄位 (0-indexed)
                    // 0: transfer_id (忽略), 1: bom, 2: bom_sn, 3: maker_from, 4: maker_to, 5: sqty, 6: transfer_date
                    // 7: transfer_no, 8: product_id, 9: transfer_qty, 10: loss_qty, 11: price, 12: process_amount
                    // 13: tax_amount, 14: paid_qty, 15: invoice_date, 16: invoice_ym, 17: note, 18: note2
                    // 19: changed_by, 20: created_at, 21: modified_at

                    $transfer_no = quoteValue($row[7]);
                    if (empty($transfer_no)) continue;

                    $bom_sn_check = quoteValue($row[2]);
                    if ($bom_sn_check === null) {
                        $skipped_transfers[] = $transfer_no;
                        continue;
                    }

                    // 根據 Excel T欄(第20欄, index 19) 的 user_cname 查找 user.id
                    $changed_by_name = quoteValue($row[19]);
                    $changed_by_id = 99991;
                    if (!empty($changed_by_name)) {
                        $userStmt->execute([$changed_by_name]);
                        $user_record = $userStmt->fetch(PDO::FETCH_ASSOC);
                        if ($user_record && isset($user_record['id'])) {
                            $changed_by_id = $user_record['id'];
                        }
                    }

                    $transfer_date_val = eg_transfer_fix_date($transfer_no, convertDateFormat(quoteValue($row[6])));

                    $checkStmt->execute([$transfer_no]);
                    if ($checkStmt->fetchColumn() > 0) {
                        // 更新：依需求欄位
                        $updateStmt->execute([
                            quoteValue($row[5]),  // sqty
                            $transfer_date_val,   // transfer_date
                            quoteValue($row[9]),  // transfer_qty
                            quoteValue($row[10]), // loss_qty
                            quoteValue($row[11]), // price
                            quoteValue($row[12]), // process_amount
                            quoteValue($row[13]), // tax_amount
                            quoteValue($row[14]), // paid_qty
                            convertDateFormat(quoteValue($row[15])), // invoice_date
                            quoteValue($row[16]), // invoice_ym
                            quoteValue($row[17]), // note
                            quoteValue($row[18]), // note2
                            $changed_by_id,       // changed_by
                            convertDateFormat(quoteValue($row[21])) ?: date('Y-m-d H:i:s'), // modified_at
                            $transfer_no          // WHERE transfer_no
                        ]);
                        $updateCount++;
                    } else {
                        $insertParams = [
                            quoteValue($row[1]), // bom
                            $bom_sn_check,       // bom_sn
                            quoteValue($row[3]), // maker_from
                            quoteValue($row[4]), // maker_to
                            quoteValue($row[5]), // sqty
                            $transfer_date_val,  // transfer_date
                            $transfer_no,        // transfer_no
                            quoteValue($row[8]), // product_id
                            quoteValue($row[9]), // transfer_qty
                            quoteValue($row[10]),// loss_qty
                            quoteValue($row[11]),// price
                            quoteValue($row[12]),// process_amount
                            quoteValue($row[13]),// tax_amount
                            quoteValue($row[14]),// paid_qty
                            convertDateFormat(quoteValue($row[15])), // invoice_date
                            quoteValue($row[16]),// invoice_ym
                            quoteValue($row[17]),// note
                            quoteValue($row[18]),// note2
                            $changed_by_id,      // changed_by
                            convertDateFormat(quoteValue($row[20])) ?: date('Y-m-d H:i:s'), // created_at
                            convertDateFormat(quoteValue($row[21])) ?: date('Y-m-d H:i:s')  // modified_at
                        ];
                        $insertStmt->execute($insertParams);
                        $insertCount++;
                    }
                }
            }

            // 執行額外的資料清理與欄位更新
            $cleanupSql = "UPDATE bom_ing_transfer_log
                SET
                    /* 是否來自訂單 */
                    from_order = CASE
                        WHEN note LIKE 'O-%' THEN 1
                        ELSE NULL
                    END,

                    /* 對應訂單號 */
                    order_no = CASE
                        WHEN note LIKE 'O-%' THEN 
                            SUBSTRING_INDEX(
                                SUBSTRING_INDEX(
                                    SUBSTRING(note, 3),  -- 去掉 O-
                                ' ', 1),                -- 取第一段
                            '-', 1)                     -- 去掉 -001
                        ELSE NULL
                    END,

                    /* 更新 note */
                    note = CASE
                        /* O- 開頭 */
                        WHEN note LIKE 'O-%' THEN
                            NULLIF(
                                TRIM(
                                    SUBSTRING(note,
                                        LENGTH(SUBSTRING_INDEX(note, ' ', 1)) + 1
                                    )
                                ),
                            '')
                        /* T--000 開頭 */
                        WHEN note LIKE 'T--000%' THEN
                            NULLIF(TRIM(SUBSTRING(note, 8)), '')
                        ELSE note
                    END";
            $db->exec($cleanupSql);

            $msg = "加工單價匯入完成：新增 {$insertCount} 筆，更新 {$updateCount} 筆。";
            if ($fileExt === 'sql') {
                $msg .= "（SQL 解析列數：{$parsedCount}，跳過：{$skippedCount} 筆）";
            }
            if (!empty($skipped_transfers)) {
                $msg .= " ⚠️ 注意：單號 [" . implode(', ', $skipped_transfers) . "] 因缺少生產序號(bom_sn)未匯入。";
            }
            recordUploadLog($db, 'upload_transfer_log');
            header("Location: Upload_List.php?message=oth&msg=" . urlencode($msg));
            exit;

        } catch (Exception $e) {
            $msg = "匯入失敗：" . $e->getMessage();
            header("Location: Upload_List.php?message=oth&msg=" . urlencode($msg));
            exit;
        }
    } else {
        header("Location: Upload_List.php?message=oth&msg=" . urlencode("請上傳檔案"));
        exit;
    }
}

// 加工單價匯入-ERP 原始檔直接匯入 (bom_ing_transfer_log)
// 免先用 VBA 轉成 22 欄格式：直接吃 ERP「移轉紀錄」原始報表（64 欄，A1 起含標頭）。
// 欄位對應一律「認標頭名稱」而非固定欄位位置（ERP 版面加減欄不會錯位），民國年日期自動 +1911 轉西元。
// 對應關係（已用既有 DB 資料反查驗證）：
//   bom=移出製令, bom_sn=移轉類別(第1個), maker_from=移出單位, maker_to=移入單位,
//   sqty/transfer_qty=移轉數量, transfer_date=日期, transfer_no=單號, product_id=PRODUCTID,
//   loss_qty=損耗量, price=Price, process_amount=加工金額, tax_amount=稅金, paid_qty=付款數量,
//   invoice_date=發票日期, invoice_ym=發票年月, note=備註, note2=備註二, changed_by=異動人員(查user.id),
//   created_at=建檔日期時間, modified_at=異動日期時間
if ($_GET['but'] == 'transfer_log_raw') {

    set_time_limit(600);
    ini_set('memory_limit', '1024M');

    // 民國(或西元)日期/日期時間字串 → 'Y-m-d H:i:s'；解析失敗回 null
    // 支援：115/03/19、115/3/9、2026/03/19、115/03/19 上午 08:31:35、115/03/19 下午 01:02:03、Excel 日期序號
    if (!function_exists('rocDateTimeConvert')) {
        function rocDateTimeConvert($v) {
            if ($v === null) return null;
            $v = trim((string)$v);
            if ($v === '') return null;
            if (is_numeric($v) && $v > 25569) { // Excel 日期序號
                try {
                    return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($v)->format('Y-m-d H:i:s');
                } catch (Exception $e) {}
            }
            if (preg_match('/^(\d{2,4})\/(\d{1,2})\/(\d{1,2})(?:\s*(上午|下午)\s*(\d{1,2}):(\d{1,2})(?::(\d{1,2}))?)?$/u', $v, $m)) {
                $y = (int)$m[1];
                if ($y < 1000) $y += 1911; // 民國年轉西元
                $mo = (int)$m[2]; $d = (int)$m[3];
                $h = isset($m[5]) && $m[5] !== '' ? (int)$m[5] : 0;
                $i = isset($m[6]) && $m[6] !== '' ? (int)$m[6] : 0;
                $s = isset($m[7]) && $m[7] !== '' ? (int)$m[7] : 0;
                if (isset($m[4]) && $m[4] === '下午' && $h < 12)  $h += 12;
                if (isset($m[4]) && $m[4] === '上午' && $h == 12) $h = 0;
                if (!checkdate($mo, $d, $y) || $h > 23 || $i > 59 || $s > 59) return null;
                return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $d, $h, $i, $s);
            }
            foreach (['Y-m-d H:i:s', 'Y-m-d', 'Y/m/d H:i:s'] as $fmt) {
                $dt = DateTime::createFromFormat($fmt, $v);
                if ($dt) return $dt->format('Y-m-d H:i:s');
            }
            return null;
        }
    }

    require_once '../../src/common/transfer_gap_lib.php';
    $gapToken = (string)($_POST['gap_token'] ?? '');
    $gapDecision = $_POST['gap_decision'] ?? '';
    if ($gapToken !== '') {
        // 斷號確認後的第二次送出：沿用第一次暫存的檔案
        $tk = $_SESSION['tlr_tokens'][$gapToken] ?? null;
        if (!preg_match('/^[a-f0-9]{32}$/', $gapToken) || !$tk || !is_file($tk['path'])) {
            header("Location: Upload_List.php?message=oth&msg=" . urlencode("確認逾時或檔案已不存在，請重新上傳"));
            exit;
        }
        $file = $tk['path']; $fileExt = $tk['ext']; $importName = $tk['name'];
    } else {
        if (!isset($_FILES['file']['name']) || $_FILES['file']['name'] === '') {
            header("Location: Upload_List.php?message=oth&msg=" . urlencode("請上傳檔案"));
            exit;
        }
        $file    = $_FILES['file']['tmp_name'];
        $importName = $_FILES['file']['name'];
        $fileExt = strtolower(pathinfo($_FILES['file']['name'], PATHINFO_EXTENSION));
        if (!in_array($fileExt, ['xls', 'xlsx'])) {
            header("Location: Upload_List.php?message=oth&msg=" . urlencode("原始檔匯入只接受 .xls / .xlsx 檔案"));
            exit;
        }
    }

    try {
        $reader = IOFactory::createReaderForFile($file);
        $reader->setReadDataOnly(true);
        $sheet = $reader->load($file)->getActiveSheet();
        $data  = $sheet->toArray(null, true, false, false);
        if (count($data) < 2) throw new Exception("檔案沒有資料列");

        // 依標頭名稱找欄位位置（取第一個出現的；「移轉類別」原始檔會出現兩次，第 1 個才是製程序號）
        $colIdx = [];
        foreach ($data[0] as $i => $h) {
            $h = trim((string)$h);
            if ($h !== '' && !isset($colIdx[$h])) $colIdx[$h] = $i;
        }
        $needCols = ['日期','單號','移轉類別','移出單位','移出製令','移入單位','備註','異動人員',
                     '加工金額','稅金','Price','移轉數量','損耗量','PRODUCTID','發票日期','發票年月',
                     '建檔日期時間','異動日期時間','付款數量','備註二'];
        $missing = array_diff($needCols, array_keys($colIdx));
        if (!empty($missing)) {
            throw new Exception("這不是 ERP 移轉紀錄原始檔：第 1 列找不到必要欄位標題【" . implode('、', $missing) . "】，請確認上傳的檔案是否正確");
        }

        // ── 第一階段：全檔驗證與整理（不動 DB，有錯直接擋下） ──
        $rows = [];              // 通過驗證待寫入的列
        $rowErrors = [];         // 格式錯誤（會擋下整個匯入）
        $skippedNoTransferNo = 0;
        $skippedNoBomSn = [];    // 缺製程序號被跳過的單號（與舊功能相同：跳過並警告）
        $skippedZeroPrice = 0;   // 單價 0/空白/負數的列（2026-11-10 起也匯入，只計數提示）
        $numFields = ['加工金額','稅金','Price','移轉數量','損耗量','付款數量'];
        $fileNos = [];           // 檔案內所有單號（含被跳過的列），供斷號偵測

        for ($r = 1; $r < count($data); $r++) {
            $row = $data[$r];
            $g = function ($name) use ($row, $colIdx) {
                $v = $row[$colIdx[$name]] ?? null;
                if ($v === null) return null;
                $v = trim((string)$v);
                return ($v === '' || strtoupper($v) === 'NULL') ? null : $v;
            };
            $rowNo = $r + 1; // Excel 實際列號

            $transfer_no = $g('單號');
            if ($transfer_no === null) { $skippedNoTransferNo++; continue; }
            $fileNos[] = $transfer_no;

            $bom_sn = $g('移轉類別');
            if ($bom_sn === null) { $skippedNoBomSn[] = $transfer_no; continue; }
            if (!is_numeric($bom_sn)) { $rowErrors[] = "第{$rowNo}列 {$transfer_no}：移轉類別(製程序號)不是數字 [{$bom_sn}]"; continue; }

            $bom = $g('移出製令');
            if ($bom === null) { $rowErrors[] = "第{$rowNo}列 {$transfer_no}：移出製令(BOM)空白"; continue; }

            foreach ($numFields as $nf) {
                $v = $g($nf);
                if ($v !== null && !is_numeric($v)) {
                    $rowErrors[] = "第{$rowNo}列 {$transfer_no}：{$nf} 不是數字 [{$v}]";
                    continue 2;
                }
            }

            $transfer_date = eg_transfer_fix_date($transfer_no, rocDateTimeConvert($g('日期')));
            if ($g('日期') !== null && $transfer_date === null) {
                $rowErrors[] = "第{$rowNo}列 {$transfer_no}：日期格式無法解析 [" . $g('日期') . "]";
                continue;
            }
            $invoice_date = rocDateTimeConvert($g('發票日期'));
            if ($g('發票日期') !== null && $invoice_date === null) {
                $rowErrors[] = "第{$rowNo}列 {$transfer_no}：發票日期格式無法解析 [" . $g('發票日期') . "]";
                continue;
            }

            $invoice_ym = $g('發票年月');
            if ($invoice_ym !== null && !preg_match('/^\d{6}$/', $invoice_ym)) {
                $rowErrors[] = "第{$rowNo}列 {$transfer_no}：發票年月不是 6 碼年月 [{$invoice_ym}]";
                continue;
            }

            // 單價 0/空白的列也要匯入（2026-11-10 使用者指示）：移轉單(J-)本身就是自動判定 BOM 回廠日期的依據，
            // 尚未計價不能因此不進系統。成本／單價相關程式一律只取單價>0 的列（見各處 price > 0 條件），0 價列不會影響成本。
            $priceVal = $g('Price');
            if ($priceVal === null || (float)$priceVal <= 0) { $skippedZeroPrice++; }  // 只計數，供匯入結果提示

            $rows[] = [
                'bom'            => $bom,
                'bom_sn'         => $bom_sn,
                'maker_from'     => $g('移出單位'),
                'maker_to'       => $g('移入單位'),
                'sqty'           => $g('移轉數量'),
                'transfer_date'  => $transfer_date,
                'transfer_no'    => $transfer_no,
                'product_id'     => $g('PRODUCTID'),
                'transfer_qty'   => $g('移轉數量'),
                'loss_qty'       => $g('損耗量'),
                'price'          => $g('Price') !== null ? $g('Price') : 0,
                'process_amount' => $g('加工金額'),
                'tax_amount'     => $g('稅金'),
                'paid_qty'       => $g('付款數量'),
                'invoice_date'   => $invoice_date,
                'invoice_ym'     => $invoice_ym,
                'note'           => $g('備註'),
                'note2'          => $g('備註二'),
                'changer_name'   => $g('異動人員'),
                'created_at'     => rocDateTimeConvert($g('建檔日期時間')) ?: date('Y-m-d H:i:s'),
                'modified_at'    => rocDateTimeConvert($g('異動日期時間')) ?: date('Y-m-d H:i:s'),
            ];
        }

        if (!empty($rowErrors)) {
            $show = array_slice($rowErrors, 0, 10);
            $more = count($rowErrors) > 10 ? "…等共 " . count($rowErrors) . " 個錯誤" : "";
            throw new Exception("資料驗證失敗，未匯入任何資料：\n" . implode("\n", $show) . $more);
        }
        if (empty($rows)) throw new Exception("沒有可匯入的資料列");

        // 斷號偵測：前後 J- 單號都在檔案內、中間卻沒有 → 認定 ERP 已刪除，需使用者確認才刪
        transferGapEnsure($db);
        $gap = transferGapFind($db, $fileNos);
        if ($gapDecision === '' && ($gap['del'] || $gap['skip'])) {
            $tok = bin2hex(random_bytes(16));
            $tmpPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'eg_tlr_' . $tok . '.' . $fileExt;
            if (!copy($file, $tmpPath)) throw new Exception('無法暫存上傳檔案，請重新上傳');
            $_SESSION['tlr_tokens'][$tok] = ['path' => $tmpPath, 'ext' => $fileExt, 'name' => $importName];
            transferGapConfirmPage($gap, $tok, $importName);
            exit;
        }

        // 帳款月份欄位先確認（ALTER TABLE 會隱式 commit，一定要在 beginTransaction 之前做）
        require_once '../../src/common/billing_month_lib.php';
        eg_bm_ensure_schema($db);

        // ── 第二階段：寫入 DB（單一 transaction，全部成功才生效） ──
        $db->beginTransaction();

        // 預先查出已存在的單號（避免逐列 SELECT）
        $existingNos = [];
        $allNos = array_column($rows, 'transfer_no');
        foreach (array_chunk(array_unique($allNos), 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st = $db->prepare("SELECT transfer_no FROM bom_ing_transfer_log WHERE transfer_no IN ($ph)");
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $n) $existingNos[$n] = true;
        }

        // 鎖帳保護：已確認鎖帳的對帳單／已開傳票／已開發票的移轉單，ERP 再匯入也不更動（單價、金額、日期、備註一律不碰）
        require_once '../../src/common/acc_import_guard_lib.php';
        $lockedNos = [];   // transfer_no => 原因
        foreach (array_chunk(array_keys($existingNos), 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st = $db->prepare("SELECT transfer_id, transfer_no FROM bom_ing_transfer_log WHERE transfer_no IN ($ph)");
            $st->execute($chunk);
            $idToNo = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $idToNo[(int)$r['transfer_id']] = $r['transfer_no'];
            foreach (acc_import_locked_ids($db, 'TLOG', array_keys($idToNo)) as $tid => $why) $lockedNos[$idToNo[$tid]] = $why;
        }
        $skippedLocked = 0;

        $insertStmt = $db->prepare("INSERT INTO `bom_ing_transfer_log`
            (`bom`, `bom_sn`, `maker_from`, `maker_to`, `sqty`, `transfer_date`, `transfer_no`, `product_id`, `transfer_qty`, `loss_qty`, `price`, `process_amount`, `tax_amount`, `paid_qty`, `invoice_date`, `invoice_ym`, `note`, `note2`, `changed_by`, `created_at`, `modified_at`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        // 本次單價 0（尚未計價）時，不覆蓋原本已有的單價／金額／稅金／付款數量（避免 ERP 暫時回 0 把已計價的資料洗掉）
        // 單號已存在＝以單號為唯一依據，除單號本身外全部更新（含製令、製程序號、移出／移入單位、料號 PRODUCTID；2026-12-08 使用者指示）
        $updateStmt = $db->prepare("UPDATE `bom_ing_transfer_log` SET
            `bom` = ?, `bom_sn` = ?, `maker_from` = ?, `maker_to` = ?, `product_id` = ?,
            `sqty` = ?, `transfer_date` = IF(`edit_manual` = 1, `transfer_date`, ?), `transfer_qty` = ?, `loss_qty` = IF(`loss_manual` = 1, `loss_qty`, ?),
            `price` = IF(? > 0, ?, `price`),
            `process_amount` = IF(? > 0, ?, `process_amount`), `tax_amount` = IF(? > 0, ?, `tax_amount`), `paid_qty` = IF(? > 0, ?, `paid_qty`), `invoice_date` = ?,
            `invoice_ym` = ?, `note` = IF(`edit_manual` = 1, `note`, ?), `note2` = IF(`edit_manual` = 1, `note2`, ?), `changed_by` = ?, `modified_at` = ?
            WHERE `transfer_no` = ?");
        $userStmt = $db->prepare("SELECT id FROM user WHERE user_cname = ?");

        $userCache = [];        // 異動人員姓名 → user.id（查不到 = 99991，同舊功能）
        $unknownChangers = [];
        $insertCount = 0;
        $updateCount = 0;

        foreach ($rows as $row) {
            $cname = $row['changer_name'];
            if ($cname === null) {
                $changed_by_id = 99991;
            } elseif (isset($userCache[$cname])) {
                $changed_by_id = $userCache[$cname];
            } else {
                $userStmt->execute([$cname]);
                $u = $userStmt->fetch(PDO::FETCH_ASSOC);
                $changed_by_id = ($u && isset($u['id'])) ? $u['id'] : 99991;
                if ($changed_by_id == 99991) $unknownChangers[$cname] = true;
                $userCache[$cname] = $changed_by_id;
            }

            if (isset($lockedNos[$row['transfer_no']])) {
                $skippedLocked++;
            } elseif (isset($existingNos[$row['transfer_no']])) {
                $updateStmt->execute([
                    $row['bom'], $row['bom_sn'], $row['maker_from'], $row['maker_to'], $row['product_id'],
                    $row['sqty'], $row['transfer_date'], $row['transfer_qty'], $row['loss_qty'],
                    $row['price'], $row['price'],
                    $row['price'], $row['process_amount'], $row['price'], $row['tax_amount'], $row['price'], $row['paid_qty'],
                    $row['invoice_date'],
                    $row['invoice_ym'], $row['note'], $row['note2'], $changed_by_id, $row['modified_at'],
                    $row['transfer_no'],
                ]);
                $updateCount++;
            } else {
                $insertStmt->execute([
                    $row['bom'], $row['bom_sn'], $row['maker_from'], $row['maker_to'], $row['sqty'],
                    $row['transfer_date'], $row['transfer_no'], $row['product_id'], $row['transfer_qty'],
                    $row['loss_qty'], $row['price'], $row['process_amount'], $row['tax_amount'], $row['paid_qty'],
                    $row['invoice_date'], $row['invoice_ym'], $row['note'], $row['note2'], $changed_by_id,
                    $row['created_at'], $row['modified_at'],
                ]);
                $insertCount++;
                $existingNos[$row['transfer_no']] = true; // 同檔重複單號時第二筆改走更新
            }
        }

        // 備註清理（與舊功能同邏輯，但只針對本次匯入的單號，不動其他資料）：
        // O- 開頭：拆出訂單號寫入 from_order/order_no，note 留下訂單號之後的文字
        // T--000 開頭：去掉 T--000 前綴留下說明文字
        $allNos = array_values(array_filter($allNos, function ($n) use ($lockedNos) { return !isset($lockedNos[$n]); }));   // 鎖帳單號不再動
        foreach (array_chunk(array_unique($allNos), 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $stO = $db->prepare("UPDATE bom_ing_transfer_log SET
                    from_order = 1,
                    order_no = SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING(note, 3), ' ', 1), '-', 1),
                    note = NULLIF(TRIM(SUBSTRING(note, LENGTH(SUBSTRING_INDEX(note, ' ', 1)) + 1)), '')
                WHERE note LIKE 'O-%' AND transfer_no IN ($ph)");
            $stO->execute($chunk);
            $stT = $db->prepare("UPDATE bom_ing_transfer_log SET
                    note = NULLIF(TRIM(SUBSTRING(note, 8)), '')
                WHERE note LIKE 'T--000%' AND transfer_no IN ($ph)");
            $stT->execute($chunk);
        }

        // 帳款月份：依「J- 單號日期 + 該廠商結帳日」自動計算（唯一實作 billing_month_lib.php）。
        // 只算本次匯入的單號；**人工指定過（bill_ym_manual=1）的列一律不動**。
        $bmStat = eg_bm_fill($db, ['transfer_nos' => array_unique($allNos)]);

        $gapDeleted = 0;
        if ($gapDecision === 'delete' && !empty($gap['del'])) {
            $gapDeleted = transferGapApply($db, $gap['del'], $_SESSION['userName'] ?? ($_SESSION['id'] ?? ''), $importName);
        }
        recordUploadLog($db, 'upload_transfer_log_raw');
        $db->commit();
        if ($gapToken !== '') { @unlink($file); unset($_SESSION['tlr_tokens'][$gapToken]); }

        $msg = "加工單價原始檔匯入完成：新增 {$insertCount} 筆，更新 {$updateCount} 筆。";
        if ($gapDeleted > 0) $msg .= "\n🗑 斷號刪除：依確認刪除 {$gapDeleted} 張 ERP 已不存在的移轉單（刪除資訊已留存）。";
        $msg .= "
帳款月份自動計算 {$bmStat['updated']} 筆"
              . ($bmStat['no_date'] > 0 ? "（{$bmStat['no_date']} 筆無法解析日期未計算）" : "") . "。";
        if ($skippedZeroPrice > 0) $msg .= "
其中 {$skippedZeroPrice} 列單價為 0（尚未計價）：已匯入供回廠日期判定，成本與單價顯示不採用。";
        if ($skippedLocked > 0) $msg .= "\n🔒 鎖帳保護：{$skippedLocked} 列對應的移轉單已鎖帳（對帳單鎖帳／已開傳票／已開發票），未更動。";
        if ($skippedNoTransferNo > 0) $msg .= "\n單號空白跳過 {$skippedNoTransferNo} 列。";
        if (!empty($skippedNoBomSn)) {
            $msg .= "\n⚠️ 注意：單號 [" . implode(', ', $skippedNoBomSn) . "] 因缺少製程序號(移轉類別)未匯入。";
        }
        if (!empty($unknownChangers)) {
            $msg .= "\n⚠️ 異動人員 [" . implode(', ', array_keys($unknownChangers)) . "] 在系統查無此人，已用預設人員(99991)記錄。";
        }
        $_SESSION['upload_message'] = $msg;
        header("Location: Upload_List.php?message=oth");
        exit;

    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        $_SESSION['upload_message'] = "匯入失敗（資料未寫入）：" . $e->getMessage();
        header("Location: Upload_List.php?message=oth");
        exit;
    }
}

// ══════════════════════════════════════════════════════════════════════════════
// BOM／BOM_ING ERP直接匯入 (N.xlsx，2026-07-20新增)
// 取代「建立更新_BOM」VBA巨集的建檔部分：直接讀 ERP 匯出的 N.xlsx，免先跑巨集轉檔。
// 欄位對照規則以真實資料核對定案（見 page_change_log）：
//   bom.bom=製令單號、bom.d_id=半成品編號、Client_Name 查 d_setting.Customer_Id→customer_list.customer（不查Excel客戶表）
//   bom_ing.process_no=製程代號 直接對應 process_no.ProcessNo（不查Excel交期試算）、bom_sn=生產序號(ERP已排序，免自算)
//   bom_ing_id = RIGHT(bom,9)-process_no-bom_sn-sqty-maker_id_no（比照原巨集公式）
// 兩階段流程比照 IS_List_ERP_Preview/Commit。
// ══════════════════════════════════════════════════════════════════════════════

// 備註欄清理：ERP「備註」開頭常帶「O-訂單號」前綴（如 O-OO1150716015-001 SCM415...）或「T--000」前綴，
// 真實資料只留前綴後面的文字（已用既有真實 bom_ing.ps 資料核對，規則同 transfer_log_raw/VBA 的備註清理）
if (!function_exists('bomErpCleanPs')) {
    function bomErpCleanPs($ps) {
        if ($ps === null) return null;
        if (strpos($ps, 'O-') === 0) {
            $sp = strpos($ps, ' ');
            $ps = $sp === false ? '' : trim(substr($ps, $sp + 1));
        } elseif (strpos($ps, 'T--000') === 0) {
            $ps = trim(substr($ps, 6));
        }
        return $ps === '' ? null : $ps;
    }
}

// 解析 N.xlsx → 依製令單號(bom)分組，每組＝一個 bom + 多筆 bom_ing
// 注意：N.xlsx 的「預移入日/預移出日」是ERP排程的「預計」日期，跟 bom_ing.outsource_date/return_date
// （實際委外日/實際回廠日）語意不同（已用既有真實資料核對：VBA建檔當下這兩欄一律留null，由另一支每日
// 移送流程回填實際日期），所以這裡不解析、也不寫入這兩欄，避免把「預計」誤植為「實際」。
if (!function_exists('parseBomErpRows')) {
    function parseBomErpRows($allRows) {
        if (count($allRows) < 2) throw new Exception('檔案沒有資料列');

        // 依標頭名稱找欄位位置（比照 transfer_log_raw，避免欄位順序跟舊 VBA 假設的固定位置不符）
        $colIdx = [];
        foreach ($allRows[0] as $i => $h) {
            $h = trim((string)$h);
            if ($h !== '' && !isset($colIdx[$h])) $colIdx[$h] = $i;
        }
        $needCols = ['製令單號', '製程代號', '生產單位', '生產數量', '預移入日', '預移出日', '備註', '生產序號', '半成品編號'];
        $missing = array_diff($needCols, array_keys($colIdx));
        if (!empty($missing)) {
            throw new Exception('這不是 ERP BOM 原始檔：第1列找不到必要欄位標題【' . implode('、', $missing) . '】，請確認上傳的檔案是否正確');
        }

        $groups = []; // bom => ['d_id'=>, 'sqty'=>, 'rows'=>[...]]
        for ($r = 1; $r < count($allRows); $r++) {
            $row = $allRows[$r];
            $g = function ($name) use ($row, $colIdx) {
                $v = $row[$colIdx[$name]] ?? null;
                if ($v === null) return null;
                $v = trim((string)$v);
                return ($v === '' || strtoupper($v) === 'NULL') ? null : $v;
            };

            $bom  = $g('製令單號');
            $d_id = $g('半成品編號');
            if ($bom === null || $d_id === null) continue; // 缺關鍵欄位（如小計/空白列）跳過

            $process_no = $g('製程代號');
            $bom_sn     = $g('生產序號');
            if (!is_numeric($process_no) || !is_numeric($bom_sn)) continue; // 非資料列跳過

            $sqty = $g('生產數量');

            if (!isset($groups[$bom])) {
                $groups[$bom] = ['d_id' => $d_id, 'sqty' => $sqty, 'rows' => []];
            }
            $groups[$bom]['rows'][] = [
                'process_no'     => (int)$process_no,
                'maker_id_no'    => $g('生產單位'),
                'sqty'           => is_numeric(erpNum_erp($sqty)) ? (int)erpNum_erp($sqty) : null,
                'bom_sn'         => (int)$bom_sn,
                'ps'             => $g('備註'),
            ];
        }
        return $groups;
    }
}

// ── 入口①：AJAX 預覽 — 解析 + 分組 + 對照查找 + 暫存 Session（30分鐘）────
if (isset($_GET['but']) && $_GET['but'] === 'BOM_ERP_Preview') {
    header('Content-Type: application/json; charset=utf-8');
    set_time_limit(120);
    ini_set('memory_limit', '512M');

    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        echo json_encode(['success' => false, 'message' => '請選擇要上傳的檔案']); exit;
    }

    try {
        $spreadsheet = IOFactory::load($_FILES['file']['tmp_name']);
        $allRows     = $spreadsheet->getActiveSheet()->toArray();
        $groups      = parseBomErpRows($allRows);

        if (empty($groups)) {
            echo json_encode(['success' => false, 'message' => '未找到有效資料列，請確認是否為 ERP BOM 原始檔']); exit;
        }

        // 既有 BOM 檢查
        $bomList = array_keys($groups);
        $existingBoms = [];
        foreach (array_chunk($bomList, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st = $db->prepare("SELECT bom FROM bom WHERE bom IN ($ph)");
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $b) $existingBoms[$b] = true;
        }

        // 客戶查詢：**不可以只用料號文字去查**——同一個料號文字在 d_setting 常常有好幾筆（不同客戶），
        // 例 OB321500060 → #765 旻成、#19804 松田，硬挑一筆就會把別家的客戶寫進這張製令而且不報錯。
        // 判定順序（唯一實作 src/common/bom_client_lib.php）：
        //   已存在的製令 → 它綁定的料號主檔／它的訂單；新製令 → 料號文字只對到唯一一家時才採用。
        $dIds = array_values(array_unique(array_column($groups, 'd_id')));
        $customerByDId  = eg_bom_client_by_part($db, $dIds);               // 只含「唯一一家」的料號
        $customerByBom  = eg_bom_client_resolve($db, array_keys($groups)); // 已存在的製令各自的客戶
        $ambiguousParts = eg_bom_client_ambiguous_parts($db, $dIds);      // 同料號文字掛好幾家客戶的

        // 製程主檔（顯示用）
        $processNames = [];
        foreach ($db->query("SELECT ProcessNo, ProcessName FROM process_no")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $processNames[(int)$row['ProcessNo']] = $row['ProcessName'];
        }

        // 廠商主檔
        $makerIdNoSet = [];
        foreach ($groups as $grp) foreach ($grp['rows'] as $row) if ($row['maker_id_no'] !== null) $makerIdNoSet[$row['maker_id_no']] = true;
        $makerNames = [];
        foreach (array_chunk(array_keys($makerIdNoSet), 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st = $db->prepare("SELECT maker_id_no, maker_id FROM maker_list WHERE maker_id_no IN ($ph)");
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) $makerNames[$row['maker_id_no']] = $row['maker_id'];
        }

        // 統計與警告
        $newBomCount = 0; $existingBomCount = 0; $totalIngRows = 0;
        $unknownProcess = []; $unknownMaker = []; $unknownCustomer = [];
        foreach ($groups as $bom => $grp) {
            if (isset($existingBoms[$bom])) $existingBomCount++; else $newBomCount++;
            if (empty($customerByBom[$bom]) && empty($customerByDId[$grp['d_id']])) $unknownCustomer[$grp['d_id']] = true;
            foreach ($grp['rows'] as $row) {
                $totalIngRows++;
                if (!isset($processNames[$row['process_no']])) $unknownProcess[$row['process_no']] = true;
                if ($row['maker_id_no'] !== null && !isset($makerNames[$row['maker_id_no']])) $unknownMaker[$row['maker_id_no']] = true;
            }
        }

        $warnings = [];
        if (!empty($unknownProcess)) $warnings[] = '製程代號查無 process_no 主檔對應（' . implode('、', array_keys($unknownProcess)) . '），該筆製程名稱將顯示空白，不影響匯入';
        if (!empty($unknownMaker)) $warnings[] = '生產單位查無 maker_list 廠商主檔（' . implode('、', array_keys($unknownMaker)) . '），maker_id 簡稱將留空';
        if (!empty($unknownCustomer)) {
            $sample = array_slice(array_keys($unknownCustomer), 0, 10);
            $warnings[] = '料號查無客戶綁定（' . implode('、', $sample) . (count($unknownCustomer) > 10 ? '…等共' . count($unknownCustomer) . '筆' : '') . '），Client_Name 將留空';
        }
        if (!empty($ambiguousParts)) {
            $sample = array_slice($ambiguousParts, 0, 10);
            $warnings[] = '下列料號在料號主檔對應到多家客戶（' . implode('、', $sample) . (count($ambiguousParts) > 10 ? '…等共' . count($ambiguousParts) . '筆' : '')
                        . '）：已建立的製令一律以「該製令綁定的料號主檔／訂單」為準，判不出來的維持原本的客戶不覆蓋；新製令則留空，請到生管 BOM 總表綁定料號主檔';
        }

        // 預覽樣本（前5個BOM）
        $previewRows = [];
        foreach (array_slice($groups, 0, 5, true) as $bom => $grp) {
            $previewRows[] = [
                'bom'           => $bom,
                'd_id'          => $grp['d_id'],
                'sqty'          => $grp['sqty'],
                'client_name'   => $customerByBom[$bom] ?? ($customerByDId[$grp['d_id']] ?? null),
                'is_new'        => !isset($existingBoms[$bom]),
                'process_count' => count($grp['rows']),
                'processes'     => implode('、', array_map(fn($row) => $processNames[$row['process_no']] ?? ('#' . $row['process_no']), $grp['rows'])),
            ];
        }

        $_SESSION['bom_erp_import_groups'] = $groups;
        $_SESSION['bom_erp_import_ts']     = time();

        echo json_encode([
            'success'             => true,
            'bom_count'           => count($groups),
            'new_bom_count'       => $newBomCount,
            'existing_bom_count'  => $existingBomCount,
            'total_ing_rows'      => $totalIngRows,
            'warnings'            => $warnings,
            'preview_rows'        => $previewRows,
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => '解析失敗：' . $e->getMessage()]);
    }
    exit;
}

// ── 入口②：AJAX 確認匯入 — 讀 Session → transaction 寫入 bom + bom_ing ────
if (isset($_GET['but']) && $_GET['but'] === 'BOM_ERP_Commit') {
    header('Content-Type: application/json; charset=utf-8');
    set_time_limit(300);
    ini_set('memory_limit', '512M');

    if (!isset($_SESSION['bom_erp_import_groups']) || time() - (int)($_SESSION['bom_erp_import_ts'] ?? 0) > 1800) {
        echo json_encode(['success' => false, 'message' => '預覽資料已過期（超過30分鐘），請重新上傳檔案']); exit;
    }

    $groups = $_SESSION['bom_erp_import_groups'];
    $userId = $_SESSION['id'] ?? 'excel_import';
    unset($_SESSION['bom_erp_import_groups'], $_SESSION['bom_erp_import_ts']);

    try {
        $db->beginTransaction();

        // 客戶查詢（同 Preview，重新查一次確保資料最新；判定規則見 bom_client_lib.php）
        $dIds = array_values(array_unique(array_column($groups, 'd_id')));
        $customerByDId = eg_bom_client_by_part($db, $dIds);               // 只含「唯一一家」的料號
        $customerByBom = eg_bom_client_resolve($db, array_keys($groups)); // 已存在的製令各自的客戶

        // 廠商主檔
        $makerIdNoSet = [];
        foreach ($groups as $grp) foreach ($grp['rows'] as $row) if ($row['maker_id_no'] !== null) $makerIdNoSet[$row['maker_id_no']] = true;
        $makerNames = [];
        foreach (array_chunk(array_keys($makerIdNoSet), 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st = $db->prepare("SELECT maker_id_no, maker_id FROM maker_list WHERE maker_id_no IN ($ph)");
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) $makerNames[$row['maker_id_no']] = $row['maker_id'];
        }

        // 製程主檔（QC 檢驗表分頁命名用）
        $processNames = [];
        foreach ($db->query("SELECT ProcessNo, ProcessName FROM process_no")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $processNames[(int)$row['ProcessNo']] = $row['ProcessName'];
        }

        // bom：只更新這次真正握有資料的欄位，不動 o_order_id/processing_state/Delivery_date 等其他流程維護的欄位
        $bomExistsStmt = $db->prepare("SELECT Client_Name FROM bom WHERE bom = ?");
        $bomInsertStmt = $db->prepare("INSERT INTO bom (bom, d_id, sqty, Client_Name, state, Created_By, Created_At, Modified_By, Modified_At)
                                        VALUES (?, ?, ?, ?, 'ing', ?, NOW(), ?, NOW())");
        $bomUpdateStmt = $db->prepare("UPDATE bom SET d_id = ?, sqty = ?, Client_Name = ?, Modified_By = ?, Modified_At = NOW() WHERE bom = ?");

        // bom_ing：以 (bom, bom_sn) 判斷是否已存在（比照 u5_NEW 既有邏輯，資料庫無 bom_ing_id 唯一鍵）
        // 2026-11-10：同 (bom,bom_sn) 可能有多批發包列（sqty＝各批數量），重匯 BOM 只更新還是「預設資料」的那一列，
        // 不可把某一批的數量改成整張 BOM 總數。有批次列但沒有預設列＝該關已發包過，整列跳過。
        $ingExistsStmt = $db->prepare("SELECT bom_ing_fid, (processing_state = 'N' AND transfer_no IS NULL AND outsource_date IS NULL) AS is_default
                                       FROM bom_ing WHERE bom = ? AND bom_sn = ? ORDER BY is_default DESC, bom_ing_fid LIMIT 1");
        $ingInsertStmt = $db->prepare("INSERT INTO bom_ing
                                        (bom_ing_id, bom, process_no, maker_id_no, maker_id, sqty, bom_sn,
                                         processing_state, ps, Created_By, Created_At, Modified_By, Modified_At)
                                        VALUES (?, ?, ?, ?, ?, ?, ?, 'N', ?, ?, NOW(), ?, NOW())");
        // Phase A：BOM 匯入不寫廠商（讓「maker 空＝未移轉」成立，實際廠商由當天移轉才填）。
        // UPDATE 既有列不碰 maker（保護已被移轉填過的列），也不動 processing_state。
        $ingUpdateStmt = $db->prepare("UPDATE bom_ing SET
                                        sqty = ?, ps = ?,
                                        Modified_By = ?, Modified_At = NOW()
                                        WHERE bom_ing_fid = ?");

        $newBomCount = 0; $updatedBomCount = 0; $newIngCount = 0; $updatedIngCount = 0;
        $newBoms = []; // 新建的 BOM，供 commit 後產生 QC 檢驗表

        foreach ($groups as $bom => $grp) {
            $clientName = $customerByBom[$bom] ?? ($customerByDId[$grp['d_id']] ?? null);
            $sqty       = is_numeric(erpNum_erp($grp['sqty'])) ? (int)erpNum_erp($grp['sqty']) : null;

            $bomExistsStmt->execute([$bom]);
            $bomExistsRow = $bomExistsStmt->fetch(PDO::FETCH_ASSOC);
            if ($bomExistsRow !== false) {
                // 判不出來（料號文字對到多家、又沒有綁定與訂單可查）就**維持原本的客戶不覆蓋**，
                // 絕對不要挑一筆寫進去——那正是 B-1150915004 被寫成松田（實際是旻成）的原因。
                $writeClient = ($clientName !== null && $clientName !== '') ? $clientName : $bomExistsRow['Client_Name'];
                $bomUpdateStmt->execute([$grp['d_id'], $sqty, $writeClient, $userId, $bom]);
                $updatedBomCount++;
            } else {
                $bomInsertStmt->execute([$bom, $grp['d_id'], $sqty, $clientName, $userId, $userId]);
                $newBomCount++;
                $newBoms[$bom] = ['d_id' => $grp['d_id'], 'sqty' => $sqty, 'client' => $clientName];
            }

            $right9 = substr($bom, -9); // 比照原巨集 RIGHT(bom,9)

            foreach ($grp['rows'] as $row) {
                $makerId  = $row['maker_id_no'] !== null ? ($makerNames[$row['maker_id_no']] ?? null) : null;
                // bom_ing_id 格式不變（仍用 N.xlsx 生產單位組字串，此鍵廣用於34+檔案不可改格式）
                $bomIngId = $right9 . '-' . $row['process_no'] . '-' . $row['bom_sn'] . '-' . $row['sqty'] . '-' . $row['maker_id_no'];
                $ps       = bomErpCleanPs($row['ps']);

                // Phase A：只有客供料(138)例外把廠商寫進 maker 欄位（其廠商=客戶、開BOM即知、不走委外移轉）；
                // 其餘製程 maker 欄位一律留 NULL，等當天移轉才填 → 「maker 空＝未移轉」成立。
                $isCustSupplied = ((int)$row['process_no'] === 138);
                $storeMakerNo   = $isCustSupplied ? $row['maker_id_no'] : null;
                $storeMakerId   = $isCustSupplied ? $makerId : null;

                $ingExistsStmt->execute([$bom, $row['bom_sn']]);
                $existingIng = $ingExistsStmt->fetch(PDO::FETCH_ASSOC);
                if ($existingIng) {
                    if ((int)$existingIng['is_default'] === 1) {
                        $ingUpdateStmt->execute([
                            $row['sqty'], $ps, $userId, $existingIng['bom_ing_fid'],
                        ]);
                        $updatedIngCount++;
                    }
                } else {
                    $ingInsertStmt->execute([
                        $bomIngId, $bom, $row['process_no'], $storeMakerNo, $storeMakerId, $row['sqty'], $row['bom_sn'],
                        $ps, $userId, $userId,
                    ]);
                    $newIngCount++;
                }
            }
        }

        recordUploadLog($db, 'upload_bom_erp');
        $db->commit();

        // ── commit 後：對新建的 BOM 產生 QC 檢驗紀錄表 .xlsm 到 NAS（同舊 VBA）──
        // 非阻斷：DB 已提交，此步失敗只回報警告不影響匯入結果；檔案已存在則跳過（同 VBA）。
        // NAS 路徑一律即時從 system_settings 組出（遵鐵律5，不寫死）。
        $qcGenerated = 0; $qcSkipped = 0; $qcErrors = [];
        if (!empty($newBoms)) {
            try {
                $stCfg = $db->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('qc_form_nas_dir','qc_form_template_name')");
                $stCfg->execute();
                $cfg = [];
                foreach ($stCfg->fetchAll(PDO::FETCH_ASSOC) as $c) $cfg[$c['setting_key']] = $c['setting_value'];
                $nasDir   = rtrim($cfg['qc_form_nas_dir'] ?? '', "\\/");
                $tmplName = $cfg['qc_form_template_name'] ?? '2-QA-01-06-檢驗記錄表 V04.xlsm';

                if ($nasDir === '') {
                    $qcErrors[] = '未設定 qc_form_nas_dir，略過 QC 檢驗表產生';
                } else {
                    $tmplPath = $nasDir . DIRECTORY_SEPARATOR . $tmplName;
                    foreach ($newBoms as $bom => $meta) {
                        $outPath = $nasDir . DIRECTORY_SEPARATOR . $bom . '.xlsm';
                        if (is_file($outPath)) { $qcSkipped++; continue; } // 已存在跳過（同 VBA）
                        // 組製程清單（排除材料/包裝/客供料，同 VBA），依 bom_sn 排序
                        $procs = [];
                        $rows = $groups[$bom]['rows'];
                        usort($rows, fn($a, $b) => $a['bom_sn'] <=> $b['bom_sn']);
                        foreach ($rows as $row) {
                            $pname = $processNames[$row['process_no']] ?? '';
                            if (qcFormExcludedProcess($pname)) continue;
                            $procs[] = ['name' => $pname, 'ps1' => bomErpCleanPs($row['ps']) ?? '', 'ps2' => ''];
                        }
                        try {
                            qcFormGenerate($tmplPath, $outPath, [
                                'bom' => $bom, 'd_id' => $meta['d_id'], 'sqty' => $meta['sqty'],
                                'client' => $meta['client'] ?? '', 'delivery' => '', 'pack_ps2' => '',
                                'processes' => $procs,
                            ]);
                            $qcGenerated++;
                        } catch (Exception $ge) {
                            $qcErrors[] = "{$bom}：" . $ge->getMessage();
                        }
                    }
                }
            } catch (Exception $ce) {
                $qcErrors[] = 'QC 檢驗表產生流程異常：' . $ce->getMessage();
            }
        }

        $msg = "匯入完成！新增 BOM {$newBomCount} 筆、更新 {$updatedBomCount} 筆；新增製程 {$newIngCount} 筆、更新 {$updatedIngCount} 筆";
        if ($qcGenerated > 0 || $qcSkipped > 0) $msg .= "；QC檢驗表 產生 {$qcGenerated} 份" . ($qcSkipped > 0 ? "、已存在跳過 {$qcSkipped} 份" : '');
        if (!empty($qcErrors)) $msg .= "。⚠ QC檢驗表 部分未產生：" . implode('；', array_slice($qcErrors, 0, 5));

        echo json_encode([
            'success'            => true,
            'new_bom_count'      => $newBomCount,
            'updated_bom_count'  => $updatedBomCount,
            'new_ing_count'      => $newIngCount,
            'updated_ing_count'  => $updatedIngCount,
            'qc_generated'       => $qcGenerated,
            'qc_skipped'         => $qcSkipped,
            'qc_errors'          => $qcErrors,
            'message'            => $msg,
        ]);
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        echo json_encode(['success' => false, 'message' => '匯入失敗：' . $e->getMessage()]);
    }
    exit;
}

// ══════════════════════════════════════════════════════════════════════════════
// BOM 歷史補匯（2026-11-20 新增，補「補資料」分頁、僅系統管理員）
// 與 BOM ERP直接匯入的差異：①已存在的製令整張跳過（製令＋製程都不動）②新增的製令直接結案
// （bom.processing_state='1'，與「BOM結案匯入」相同；製程 bom_ing 維持預設 'N'；closed_at 留空）
// ③不產生 QC 檢驗紀錄表 ④可限定製令號碼範圍 ⑤不綁料號／客戶／訂單（客戶與料號由「已完工BOM查詢列印」
// OreadyReply_completed_query.php 既有的自動綁定處理）。
// 欄位解析沿用 parseBomErpRows()（與現有 BOM ERP匯入同一份 N.xlsx 格式）。
// ══════════════════════════════════════════════════════════════════════════════
if (!function_exists('bomHistAdminOnly')) {
    function bomHistAdminOnly($db) {
        require_once __DIR__ . '/../../src/common/role_features_helper.php';
        $f = rf_load_user_features($db, (int)($_SESSION['id'] ?? 0));
        if (!rf_has_feature($f, 'all')) { echo json_encode(['success' => false, 'message' => '僅系統管理員可使用歷史補匯']); exit; }
    }
}

// 大檔分段讀取（2026-11-20）：整份 toArray() 在數萬列時會把記憶體吃光（5萬多列實測爆 512MB）。
// 作法：每次只讀 1 萬列（讀取過濾器），逐段交給 parseBomErpRows() 再合併同一張製令。
if (!class_exists('BomHistChunkFilter')) {
    class BomHistChunkFilter implements \PhpOffice\PhpSpreadsheet\Reader\IReadFilter {
        public $a = 1; public $b = 1;
        public function readCell($columnAddress, $row, $worksheetName = '') { return $row == 1 || ($row >= $this->a && $row <= $this->b); }
    }
}
// xlsx 串流解析（2026-11-20）：直接用 ZipArchive＋XMLReader 單次掃過 sheet XML，不經 PhpSpreadsheet 建立儲存格物件，
// 5萬多列只要數秒、記憶體很小。回傳 [標頭列, 資料列產生器]；不是 xlsx（如舊 .xls）時回 null，由呼叫端退回舊做法。
if (!function_exists('bomHistXlsxRows')) {
    function bomHistColIdx($ref) {
        $n = 0; $len = strlen($ref);
        for ($i = 0; $i < $len; $i++) { $c = ord($ref[$i]); if ($c < 65 || $c > 90) break; $n = $n * 26 + ($c - 64); }
        return $n - 1;
    }
    function bomHistXlsxRows($path) {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) return null;
        if ($zip->locateName('xl/workbook.xml') === false) { $zip->close(); return null; }
        // 第一張工作表的檔案位置
        $sheetPath = 'xl/worksheets/sheet1.xml';
        $wb = @simplexml_load_string($zip->getFromName('xl/workbook.xml'));
        $rels = @simplexml_load_string((string)$zip->getFromName('xl/_rels/workbook.xml.rels'));
        if ($wb && $rels) {
            $wb->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $sheets = $wb->xpath('//m:sheets/m:sheet');
            if ($sheets) {
                $rid = (string)$sheets[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                foreach ($rels->Relationship as $rel) if ((string)$rel['Id'] === $rid) {
                    $t = (string)$rel['Target'];
                    $sheetPath = ($t[0] === '/') ? ltrim($t, '/') : 'xl/' . $t;
                }
            }
        }
        // 共用字串
        $ss = [];
        if ($zip->locateName('xl/sharedStrings.xml') !== false) {
            $x = new XMLReader(); $x->XML($zip->getFromName('xl/sharedStrings.xml'), null, LIBXML_COMPACT | LIBXML_PARSEHUGE);
            while ($x->read()) {
                if ($x->nodeType === XMLReader::ELEMENT && $x->localName === 'si') {
                    $si = simplexml_import_dom($x->expand(new DOMDocument()))->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                    if (isset($si->t)) $txt = (string)$si->t;
                    else { $txt = ''; foreach ($si->r as $run) $txt .= (string)$run->t; }
                    $ss[] = $txt;
                }
            }
            $x->close();
        }
        $stream = $zip->getStream($sheetPath);
        if (!$stream) { $zip->close(); return null; }
        $tmp = tempnam(sys_get_temp_dir(), 'bhx');
        file_put_contents($tmp, $stream); fclose($stream); $zip->close();
        return ['file' => $tmp, 'ss' => $ss];
    }
    function bomHistXlsxEach($info, $cb) {
        $r = new XMLReader(); $r->open($info['file'], null, LIBXML_COMPACT | LIBXML_PARSEHUGE);
        $ss = $info['ss'];
        while ($r->read()) {
            if ($r->nodeType !== XMLReader::ELEMENT || $r->localName !== 'row') continue;
            $row = simplexml_import_dom($r->expand(new DOMDocument()))->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $out = []; $max = -1; $auto = 0;
            foreach ($row->c as $c0) {
                $at = $c0->attributes(); $ref = (string)$at['r']; $t = (string)$at['t']; $c = $c0->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $ci = $ref !== '' ? bomHistColIdx($ref) : $auto; $auto = $ci + 1;
                $v = null;
                if ($t === 'inlineStr') { $v = isset($c->is->t) ? (string)$c->is->t : ''; }
                elseif (isset($c->v)) {
                    $raw = (string)$c->v;
                    $v = ($t === 's') ? ($ss[(int)$raw] ?? '') : $raw;
                }
                if ($v === null || $v === '') continue;
                $out[$ci] = $v; if ($ci > $max) $max = $ci;
            }
            $arr = $max >= 0 ? array_fill(0, $max + 1, null) : [];
            foreach ($out as $ci => $v) $arr[$ci] = $v;
            if ($cb($arr) === false) break;
        }
        $r->close();
    }
}
if (!function_exists('bomHistLoadGroupsChunked')) {
    function bomHistLoadGroupsChunked($path) {
        $info = bomHistXlsxRows($path);
        if ($info !== null) {
            $header = null; $buf = []; $merged = [];
            $flush = function () use (&$buf, &$header, &$merged) {
                if (!$buf) return;
                $g = parseBomErpRows(array_merge([$header], $buf)); $buf = [];
                foreach ($g as $b => $grp) {
                    if (!isset($merged[$b])) $merged[$b] = $grp;
                    else $merged[$b]['rows'] = array_merge($merged[$b]['rows'], $grp['rows']);
                }
            };
            bomHistXlsxEach($info, function ($arr) use (&$buf, &$header, $flush) {
                if ($header === null) { $header = $arr; return true; }
                $buf[] = $arr;
                if (count($buf) >= 10000) $flush();
                return true;
            });
            $flush();
            @unlink($info['file']);
            return $merged;
        }
        $reader = IOFactory::createReaderForFile($path);
        $info = $reader->listWorksheetInfo($path);
        $totalRows = (int)($info[0]['totalRows'] ?? 0);
        $flt = new BomHistChunkFilter();
        $reader->setReadFilter($flt);
        $step = 10000; $header = null; $merged = [];
        for ($a = 2; $a <= max(2, $totalRows); $a += $step) {
            $flt->a = $a; $flt->b = $a + $step - 1;
            $ss = $reader->load($path);
            $arr = $ss->getActiveSheet()->toArray();
            $ss->disconnectWorksheets(); unset($ss);
            if ($header === null) $header = $arr[0] ?? [];
            $rows = array_merge([$header], array_slice($arr, $a - 1, $step));
            unset($arr);
            $g = parseBomErpRows($rows);
            unset($rows);
            foreach ($g as $b => $grp) {
                if (!isset($merged[$b])) $merged[$b] = $grp;
                else $merged[$b]['rows'] = array_merge($merged[$b]['rows'], $grp['rows']);
            }
            unset($g);
        }
        return $merged;
    }
}

if (isset($_GET['but']) && $_GET['but'] === 'BOM_HIST_Preview') {
    header('Content-Type: application/json; charset=utf-8');
    set_time_limit(600); ini_set('memory_limit', '1024M');
    bomHistAdminOnly($db);
    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        echo json_encode(['success' => false, 'message' => '請選擇要上傳的檔案']); exit;
    }
    try {
        $from = trim((string)($_POST['bom_from'] ?? '')); $to = trim((string)($_POST['bom_to'] ?? ''));
        foreach ([$from, $to] as $v) if ($v !== '' && !preg_match('/^B-\d{10}$/', $v)) { echo json_encode(['success' => false, 'message' => '製令號碼範圍格式要像 B-1120430999']); exit; }
        $groups = bomHistLoadGroupsChunked($_FILES['file']['tmp_name']);
        if (empty($groups)) { echo json_encode(['success' => false, 'message' => '未找到有效資料列，請確認是否為 ERP BOM 原始檔']); exit; }

        $outOfRange = 0;
        if ($from !== '' || $to !== '') {
            foreach ($groups as $b => $g) if (($from !== '' && strcmp($b, $from) < 0) || ($to !== '' && strcmp($b, $to) > 0)) { unset($groups[$b]); $outOfRange++; }
        }
        $existing = [];
        foreach (array_chunk(array_keys($groups), 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st = $db->prepare("SELECT bom FROM bom WHERE bom IN ($ph)"); $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $b) $existing[$b] = true;
        }
        $new = 0; $skip = 0; $ing = 0;
        $minB = null; $maxB = null; $skipSample = [];
        foreach ($groups as $b => $g) {
            if (isset($existing[$b])) { $skip++; if (count($skipSample) < 8) $skipSample[] = $b; continue; }
            $new++; $ing += count($g['rows']);
            if ($minB === null || strcmp($b, $minB) < 0) $minB = $b;
            if ($maxB === null || strcmp($b, $maxB) > 0) $maxB = $b;
        }
        $warnings = [];
        if ($outOfRange) $warnings[] = "有 {$outOfRange} 張製令在你限定的號碼範圍外，已排除不匯入";

        // 資料量大：不放進 session（每次請求都要讀寫），改存暫存檔，session 只記檔名
        $oldF = $_SESSION['bom_hist_file'] ?? '';
        if ($oldF !== '' && is_file($oldF)) @unlink($oldF);
        $tmpF = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bom_hist_' . (int)($_SESSION['id'] ?? 0) . '_' . bin2hex(random_bytes(4)) . '.ser';
        if (@file_put_contents($tmpF, serialize($groups)) === false) { echo json_encode(['success' => false, 'message' => '無法寫入暫存檔']); exit; }
        $_SESSION['bom_hist_file'] = $tmpF; $_SESSION['bom_hist_ts'] = time();
        echo json_encode([
            'success' => true, 'total' => count($groups), 'new_bom_count' => $new, 'skip_bom_count' => $skip,
            'skip_sample' => $skipSample, 'new_ing_rows' => $ing,            'bom_min' => $minB, 'bom_max' => $maxB, 'warnings' => $warnings,
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => '解析失敗：' . $e->getMessage()]);
    }
    exit;
}

if (isset($_GET['but']) && $_GET['but'] === 'BOM_HIST_Commit') {
    header('Content-Type: application/json; charset=utf-8');
    set_time_limit(300); ini_set('memory_limit', '512M');
    bomHistAdminOnly($db);
    // 分段作業：每次請求只處理 $limit 張製令（各自一個小交易），前端依 offset 連續呼叫並在段與段之間稍停，
    // 避免一次長交易鎖住資料表、拖慢其他使用者。
    $tmpF = $_SESSION['bom_hist_file'] ?? '';
    if ($tmpF === '' || !is_file($tmpF) || time() - (int)($_SESSION['bom_hist_ts'] ?? 0) > 3600) {
        echo json_encode(['success' => false, 'message' => '預覽資料已過期（超過60分鐘）或已匯入完成，請重新上傳檔案']); exit;
    }
    $offset = max(0, (int)($_POST['offset'] ?? 0));
    $limit  = min(100, max(5, (int)($_POST['limit'] ?? 30)));
    $allGroups = @unserialize((string)file_get_contents($tmpF));
    if (!is_array($allGroups)) { echo json_encode(['success' => false, 'message' => '暫存資料毀損，請重新上傳檔案']); exit; }
    $total = count($allGroups);
    $groups = array_slice($allGroups, $offset, $limit, true);
    unset($allGroups);
    $userId = $_SESSION['id'] ?? 'excel_import';
    $_SESSION['bom_hist_ts'] = time();
    session_write_close();   // 分段期間不要鎖住本人其他頁面的 session
    try {
        $mk = [];
        foreach ($groups as $grp) foreach ($grp['rows'] as $row) if ($row['maker_id_no'] !== null) $mk[$row['maker_id_no']] = true;
        $makerNames = [];
        foreach (array_chunk(array_keys($mk), 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st = $db->prepare("SELECT maker_id_no, maker_id FROM maker_list WHERE maker_id_no IN ($ph)"); $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $makerNames[$r['maker_id_no']] = $r['maker_id'];
        }
        $db->beginTransaction();
        $exists = $db->prepare("SELECT 1 FROM bom WHERE bom = ?");
        $insBom = $db->prepare("INSERT INTO bom (bom, d_id, sqty, state, processing_state, Created_By, Created_At, Modified_By, Modified_At)
                                VALUES (?, ?, ?, 'ing', '1', ?, NOW(), ?, NOW())");
        $insIng = $db->prepare("INSERT INTO bom_ing (bom_ing_id, bom, process_no, maker_id_no, maker_id, sqty, bom_sn, processing_state, ps, Created_By, Created_At, Modified_By, Modified_At)
                                VALUES (?, ?, ?, ?, ?, ?, ?, 'N', ?, ?, NOW(), ?, NOW())");
        $nb = 0; $ni = 0; $skip = 0;
        foreach ($groups as $bom => $grp) {
            $exists->execute([$bom]);
            if ($exists->fetchColumn()) { $skip++; continue; }   // 已存在整張跳過（預覽後才有人新增的也一樣擋）
            $sq = is_numeric(erpNum_erp($grp['sqty'])) ? (int)erpNum_erp($grp['sqty']) : null;
            $insBom->execute([$bom, $grp['d_id'], $sq, $userId, $userId]); $nb++;
            $right9 = substr($bom, -9);
            foreach ($grp['rows'] as $row) {
                $mid = $row['maker_id_no'] !== null ? ($makerNames[$row['maker_id_no']] ?? null) : null;
                $cust = ((int)$row['process_no'] === 138);   // 與現有匯入相同：只有客供料把廠商寫進去
                $insIng->execute([
                    $right9 . '-' . $row['process_no'] . '-' . $row['bom_sn'] . '-' . $row['sqty'] . '-' . $row['maker_id_no'],
                    $bom, $row['process_no'], $cust ? $row['maker_id_no'] : null, $cust ? $mid : null, $row['sqty'], $row['bom_sn'],
                    bomErpCleanPs($row['ps']), $userId, $userId,
                ]); $ni++;
            }
        }
        $nextOffset = $offset + count($groups);
        $done = $nextOffset >= $total;
        if ($done) recordUploadLog($db, 'upload_bom_hist');
        $db->commit();
        if ($done) @unlink($tmpF);
        echo json_encode(['success' => true, 'done' => $done, 'next_offset' => $nextOffset, 'total' => $total,
            'new_bom_count' => $nb, 'new_ing_count' => $ni, 'skip_bom_count' => $skip]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        echo json_encode(['success' => false, 'message' => '匯入失敗：' . $e->getMessage()]);
    }
    exit;
}

// ══════════════════════════════════════════════════════════════════════════════
// 移轉紀錄 ERP直接匯入 (SupQuery.xls.xlsx，2026-07-20新增)
// 取代「更新_當天移送」VBA巨集＋人工上傳 s-OK 檔（but=u5）的流程：直接讀 ERP 匯出的移轉原始檔。
// 對照規則由 BOM.xlsm VBA 原始碼（olevba抽出「更新_移送」）＋欄位剪貼模擬＋真實資料三重驗證定案：
//   有效列＝製程代號非空 且 生產單位非空 且 預移入日==預移出日（VBA註解：判定製程為空者、移入移出日期不同者刪除）
//   同(bom,bom_sn)多筆時，只取異動日期時間最新的一筆（VBA依異動時間排序後取最後一筆）
//   更新語意鏡像既有 u5：以(bom,bom_sn)找到既有 bom_ing 列→ processing_state='ing'、
//   outsource_date=Created_At=預移入日、Created_By=異動人員→user.id、maker/sqty/process_no/ps 帶入本列值、
//   其餘 QC_check/QC_check_date/return_date/Delivery_date/PS2/1_side/machine_id/processing_sequence/
//   Modified_By/Modified_At 一律清為 NULL（與 u5 既有行為一致，已用 DB 既有 ing 列驗證 Modified_At=NULL 等特徵）；
//   查無(bom,bom_sn)則 INSERT（bom_ing_id 公式同 BOM 建檔）。
// ══════════════════════════════════════════════════════════════════════════════

// 民國日期(115/07/17)或含上午/下午時間(115/04/22 下午 05:32:35)→'Y-m-d H:i:s'；解析失敗回 null
if (!function_exists('transferErpRocDate')) {
    function transferErpRocDate($v) {
        if ($v === null) return null;
        $v = trim((string)$v);
        if ($v === '') return null;
        if (is_numeric($v) && $v > 25569) {
            try {
                return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($v)->format('Y-m-d H:i:s');
            } catch (Exception $e) {}
        }
        if (preg_match('/^(\d{2,4})\/(\d{1,2})\/(\d{1,2})(?:\s*(上午|下午)\s*(\d{1,2}):(\d{1,2})(?::(\d{1,2}))?)?$/u', $v, $m)) {
            $y = (int)$m[1];
            if ($y < 1000) $y += 1911;
            $mo = (int)$m[2]; $d = (int)$m[3];
            $h = isset($m[5]) && $m[5] !== '' ? (int)$m[5] : 0;
            $i = isset($m[6]) && $m[6] !== '' ? (int)$m[6] : 0;
            $sec = isset($m[7]) && $m[7] !== '' ? (int)$m[7] : 0;
            if (isset($m[4]) && $m[4] === '下午' && $h < 12)  $h += 12;
            if (isset($m[4]) && $m[4] === '上午' && $h == 12) $h = 0;
            if (!checkdate($mo, $d, $y) || $h > 23 || $i > 59 || $sec > 59) return null;
            return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $d, $h, $i, $sec);
        }
        return null;
    }
}

// 移轉日期是否為合理的真實業務日期（排除無效資料）：
//  - 1911/1/1：ERP 空值佔位（民國0年），代表「尚未移入」，非真實移轉 → 無效
//  - 民國年異常（如 180/05/17 = 西元2091）→ 無效
// 合理範圍：西元 2000 ~ 明年（民國89以後、且不超過現在明年）
if (!function_exists('transferErpValidBizDate')) {
    function transferErpValidBizDate($ymd) {
        if ($ymd === null) return false;
        $y = (int)substr($ymd, 0, 4);
        return $y >= 2000 && $y <= ((int)date('Y') + 1);
    }
}

// 分批發包判定（2026-11-10 改版）：唯一實作在 src/common/transfer_erp_lib.php（transferErpPlan／transferErpBatchId）。
// 同 BOM+SN 可有多筆；重複只看 同BOM/SN/廠商/異動日期時間；只有「預設資料列」會被蓋掉，其餘一律新增。
require_once __DIR__ . '/../../src/common/transfer_erp_lib.php';
require_once __DIR__ . '/../../src/common/bom_outsource_lib.php';

// 解析移轉原始檔 → 過濾有效列＋同(bom,bom_sn)去重(留異動時間最新) → 回傳列陣列
if (!function_exists('parseTransferErpRows')) {
    function parseTransferErpRows($allRows, &$stats) {
        if (count($allRows) < 2) throw new Exception('檔案沒有資料列');

        $colIdx = [];
        foreach ($allRows[0] as $i => $h) {
            $h = trim((string)$h);
            if ($h !== '' && !isset($colIdx[$h])) $colIdx[$h] = $i;
        }
        $needCols = ['加工單號', '製令單號', '製程代號', '生產單位', '預移入日', '預移出日', '備註', '生產序號', '異動人員', '異動日期時間'];
        $missing = array_diff($needCols, array_keys($colIdx));
        // 數量欄：ModalNO（本次分批數量）優先，空白才用單位數量；沒有單位數量欄的舊檔退回生產數量
        if (!isset($colIdx['單位數量']) && !isset($colIdx['生產數量'])) $missing[] = '單位數量';
        if (!empty($missing)) {
            throw new Exception('這不是 ERP 移轉原始檔：第1列找不到必要欄位標題【' . implode('、', $missing) . '】，請確認上傳的檔案是否正確');
        }

        $stats = ['skip_no_process' => 0, 'skip_no_maker' => 0, 'skip_invalid_date' => 0, 'skip_date_diff' => 0, 'dedup_dropped' => 0, 'qty_from_modal' => 0];
        $byKey = []; // "bom|bom_sn|廠商|異動時間" => row（同分批發包只會有一列；完全相同的列只留一筆）
        for ($r = 1; $r < count($allRows); $r++) {
            $row = $allRows[$r];
            $g = function ($name) use ($row, $colIdx) {
                $idx = $colIdx[$name] ?? null;
                if ($idx === null) return null;      // 選填欄位(如加工單價)不存在時安全回 null
                $v = $row[$idx] ?? null;
                if ($v === null) return null;
                $v = trim((string)$v);
                return ($v === '' || strtoupper($v) === 'NULL') ? null : $v;
            };

            $bom    = $g('製令單號');
            $bom_sn = $g('生產序號');
            if ($bom === null || !is_numeric($bom_sn)) continue; // 空白/小計列

            $process_no = $g('製程代號');
            if ($process_no === null || !is_numeric($process_no)) { $stats['skip_no_process']++; continue; }
            $maker_id_no = $g('生產單位');
            if ($maker_id_no === null) { $stats['skip_no_maker']++; continue; }

            $inDate  = transferErpRocDate($g('預移入日'));
            $outDate = transferErpRocDate($g('預移出日'));
            // 無效資料排除：預移入/出日為 1911/1/1 空值佔位、或民國年異常（如 180）→ 直接擋掉
            if (!transferErpValidBizDate($inDate) || !transferErpValidBizDate($outDate)) { $stats['skip_invalid_date']++; continue; }
            // 非當天移送：移入≠移出（同 VBA「移入移出日期不同者刪除」）
            if ($inDate !== $outDate) { $stats['skip_date_diff']++; continue; }

            // 本次發包數量：ModalNO 有值（>0）用它，否則用單位數量（沒有該欄才用生產數量）
            $qModal = is_numeric(erpNum_erp($g('ModalNO'))) ? (int)erpNum_erp($g('ModalNO')) : 0;
            $qUnit  = $g('單位數量') !== null ? $g('單位數量') : $g('生產數量');
            $qUnitN = is_numeric(erpNum_erp($qUnit)) ? (int)erpNum_erp($qUnit) : null;
            if ($qModal > 0) { $sqtyRow = $qModal; $stats['qty_from_modal']++; } else { $sqtyRow = $qUnitN; }

            $item = [
                'bom'          => $bom,
                'bom_sn'       => (int)$bom_sn,
                'process_no'   => (int)$process_no,
                'maker_id_no'  => $maker_id_no,
                'sqty'         => $sqtyRow,
                'sqty_legacy'  => $qUnitN,               // 舊 BOM 沿用原做法：只看單位數量(生產數量)，不看 ModalNO
                'move_date'    => $inDate,               // 預移入日＝實際移入日（進 outsource_date/Created_At）
                'ps'           => bomErpCleanPs($g('備註')),
                'changer_name' => $g('異動人員'),
                'changed_ts'   => transferErpRocDate($g('異動日期時間')) ?? '0000-00-00 00:00:00',
                'transfer_no'  => $g('加工單號'),        // I-系列加工單號，判定重複匯入vs重工覆蓋用
                'unit_price'   => is_numeric(erpNum_erp($g('加工單價'))) ? (float)erpNum_erp($g('加工單價')) : 0, // Phase C 發包單價
            ];
            // 重複判定：同 BOM、同 SN、同廠商、同異動日期時間（加工單號分批時會相同，不能用）
            $key = $bom . '|' . $item['bom_sn'] . '|' . $maker_id_no . '|' . $item['changed_ts'];
            if ($item['changed_ts'] === '0000-00-00 00:00:00') $key .= '|' . $item['move_date'] . '|' . $item['sqty']; // 檔案沒有異動時間時，加上發包日與數量以免把不同批併掉
            if (isset($byKey[$key])) {
                $stats['dedup_dropped']++;
            } else {
                $byKey[$key] = $item;
            }
        }
        return array_values($byKey);
    }
}

// ── 入口①：AJAX 預覽 ──────────────────────────────────────────────────────
if (isset($_GET['but']) && $_GET['but'] === 'Transfer_ERP_Preview') {
    header('Content-Type: application/json; charset=utf-8');
    set_time_limit(120);
    ini_set('memory_limit', '512M');

    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        echo json_encode(['success' => false, 'message' => '請選擇要上傳的檔案']); exit;
    }

    try {
        $spreadsheet = IOFactory::load($_FILES['file']['tmp_name']);
        $allRows     = $spreadsheet->getActiveSheet()->toArray();
        $stats       = [];
        $rows        = parseTransferErpRows($allRows, $stats);

        if (empty($rows)) {
            echo json_encode(['success' => false, 'message' => '沒有符合條件的移轉列（需製程/生產單位非空、預移入日=預移出日），請確認是否為 ERP 移轉原始檔']); exit;
        }

        // 分批判定（與確認匯入共用同一份）＋ bom 主檔存在檢查
        $insertCount = 0; $writeCount = 0; $skipDupCount = 0; $histCount = 0;
        $missingBoms = [];
        $bomChk = $db->prepare("SELECT bom FROM bom WHERE bom = ?");
        $bomSeen = [];
        $planStats = [];
        $rows = transferErpPlan($db, $rows, $planStats);
        $skipStaleCount = 0; $skipManualCount = 0; $staleSamples = [];
        foreach ($rows as $row) {
            $action = $row['action'];
            if ($action === 'insert')       { $insertCount++; if ($row['state'] === 'E') $histCount++; }
            elseif ($action === 'write' || $action === 'update')    $writeCount++;
            elseif ($action === 'skip_dup') $skipDupCount++;
            elseif ($action === 'skip_stale')  { $skipStaleCount++;  if (count($staleSamples) < 5) $staleSamples[] = $row['bom'] . '-' . $row['bom_sn']; }
            elseif ($action === 'skip_manual') { $skipManualCount++; if (count($staleSamples) < 5) $staleSamples[] = $row['bom'] . '-' . $row['bom_sn'] . '（人工異動保護）'; }
            if (!isset($bomSeen[$row['bom']])) {
                $bomChk->execute([$row['bom']]);
                $bomSeen[$row['bom']] = (bool)$bomChk->fetchColumn();
                if (!$bomSeen[$row['bom']]) $missingBoms[] = $row['bom'];
            }
        }

        // 廠商/使用者對照（顯示用）
        $makerNames = [];
        foreach ($db->query("SELECT maker_id_no, maker_id FROM maker_list")->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $makerNames[$m['maker_id_no']] = $m['maker_id'];
        }
        $unknownMakers = [];
        foreach ($rows as $row) {
            if (!isset($makerNames[$row['maker_id_no']])) $unknownMakers[$row['maker_id_no']] = true;
        }

        $warnings = [];
        if ($stats['skip_no_process'] > 0)   $warnings[] = "製程代號空白跳過 {$stats['skip_no_process']} 列";
        if ($stats['skip_no_maker'] > 0)     $warnings[] = "生產單位空白跳過 {$stats['skip_no_maker']} 列";
        if ($stats['skip_invalid_date'] > 0) $warnings[] = "無效日期資料(1911/1/1空值或民國年異常)跳過 {$stats['skip_invalid_date']} 列";
        if ($stats['skip_date_diff'] > 0)    $warnings[] = "預移入/移出日不同(未完成移轉)跳過 {$stats['skip_date_diff']} 列";
        if ($stats['dedup_dropped'] > 0)   $warnings[] = "檔案內同製令+序號+廠商+異動日期時間完全相同 {$stats['dedup_dropped']} 列，只取一筆";
        if ($skipDupCount > 0)             $warnings[] = "同製令+序號+廠商+異動日期時間、已匯入過 {$skipDupCount} 列 → 跳過（不重複新增）";
        $fromNo = transferErpBatchFrom($db);
        $warnings[] = "分批規則只套用在 BOM 編號 B-{$fromNo} 以後的新製令（{$planStats['batch_rows']} 列）；較早的舊製令 {$planStats['legacy_rows']} 列維持原本做法（同序號只留最新一筆、後來的覆蓋前一筆）";
        if ($skipStaleCount > 0)           $warnings[] = "舊製令偵測到 {$skipStaleCount} 列疑似舊檔/較舊移轉 → 跳過保護" . (!empty($staleSamples) ? '（例：' . implode('、', $staleSamples) . '）' : '');
        if ($skipManualCount > 0)          $warnings[] = "舊製令 {$skipManualCount} 列系統內已被人工異動過 → 跳過保護，避免蓋掉生管剛做的排序異動";
        if ($histCount > 0)                $warnings[] = "其中 {$histCount} 筆發包日早於該製令序號現有最新一批，視為歷史批次補進來（狀態記為已移轉）";
        if ($stats['qty_from_modal'] > 0)  $warnings[] = "{$stats['qty_from_modal']} 列使用 ModalNO 欄作為本次發包數量，其餘使用單位數量";
        if (!empty($unknownMakers))        $warnings[] = '生產單位查無廠商主檔（' . implode('、', array_keys($unknownMakers)) . '），maker_id 簡稱將留空';
        if (!empty($missingBoms))          $warnings[] = 'BOM 主檔不存在（' . implode('、', $missingBoms) . '），製程列仍會建立，建議先執行 BOM ERP匯入';

        $previewRows = [];
        $actionLabel = ['insert' => '新增一批', 'write' => '寫入／覆蓋', 'update' => '移轉單號已存在→更新', 'skip_dup' => '重複跳過', 'skip_stale' => '舊檔跳過', 'skip_manual' => '人工異動保護跳過'];
        foreach (array_slice($rows, 0, 10) as $row) {
            $previewRows[] = [
                'bom'         => $row['bom'],
                'bom_sn'      => $row['bom_sn'],
                'process_no'  => $row['process_no'],
                'maker_id_no' => $row['maker_id_no'],
                'maker_name'  => $makerNames[$row['maker_id_no']] ?? null,
                'sqty'        => $row['sqty'],
                'move_date'   => substr($row['move_date'], 0, 10),
                'action'      => $actionLabel[$row['action']] ?? $row['action'],
            ];
        }

        $_SESSION['transfer_erp_rows'] = $rows;
        $_SESSION['transfer_erp_ts']   = time();

        echo json_encode([
            'success'        => true,
            'total_rows'     => count($rows),
            'insert_count'   => $insertCount,
            'write_count'    => $writeCount,
            'skip_dup_count' => $skipDupCount,
            'skip_stale_count' => $skipStaleCount,
            'skip_manual_count' => $skipManualCount,
            'warnings'       => $warnings,
            'preview_rows'   => $previewRows,
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => '解析失敗：' . $e->getMessage()]);
    }
    exit;
}

// ── 入口②：AJAX 確認匯入 — 鏡像 u5 更新語意，transaction 全有全無 ────────
if (isset($_GET['but']) && $_GET['but'] === 'Transfer_ERP_Commit') {
    header('Content-Type: application/json; charset=utf-8');
    set_time_limit(300);
    ini_set('memory_limit', '512M');

    if (!isset($_SESSION['transfer_erp_rows']) || time() - (int)($_SESSION['transfer_erp_ts'] ?? 0) > 1800) {
        echo json_encode(['success' => false, 'message' => '預覽資料已過期（超過30分鐘），請重新上傳檔案']); exit;
    }

    $rows = $_SESSION['transfer_erp_rows'];
    unset($_SESSION['transfer_erp_rows'], $_SESSION['transfer_erp_ts']);

    try {
        $db->beginTransaction();

        $makerNames = [];
        foreach ($db->query("SELECT maker_id_no, maker_id FROM maker_list")->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $makerNames[$m['maker_id_no']] = $m['maker_id'];
        }

        // 異動人員姓名 → user.id（查無→99991，同 transfer_log_raw；取代 VBA 寫死的三位人名替換）
        $userStmt  = $db->prepare("SELECT id FROM user WHERE user_cname = ?");
        $userCache = [];
        $unknownChangers = [];
        $lookupUser = function ($cname) use ($userStmt, &$userCache, &$unknownChangers) {
            if ($cname === null) return 99991;
            if (!isset($userCache[$cname])) {
                $userStmt->execute([$cname]);
                $uid = $userStmt->fetchColumn();
                $userCache[$cname] = $uid ?: 99991;
                if (!$uid) $unknownChangers[$cname] = true;
            }
            return $userCache[$cname];
        };

        // 預設資料列（開 BOM 時建的空列）被第一批蓋掉；其餘批次一律新增一列，不覆蓋既有紀錄
        $updStmt = $db->prepare("UPDATE bom_ing SET
                machine_id = NULL, process_no = ?, maker_id_no = ?, maker_id = ?, sqty = IF(COALESCE(?,0) > 0, ?, sqty),
                processing_sequence = NULL, processing_state = 'ing', QC_check = NULL, QC_check_date = NULL,
                ps = ?, outsource_date = ?, return_date = NULL, Delivery_date = NULL, PS2 = NULL, 1_side = NULL,
                transfer_no = ?, transfer_changed_at = ?,
                Created_By = ?, Created_At = ?, Modified_By = NULL, Modified_At = NULL
                WHERE bom_ing_fid = ? AND processing_state = 'N' AND transfer_no IS NULL AND outsource_date IS NULL");
        $updVchStmt = $db->prepare("UPDATE bom_ing SET process_no = ?, maker_id_no = ?, maker_id = ?, sqty = IF(COALESCE(?,0) > 0, ?, sqty),
                ps = ?, outsource_date = ?, transfer_changed_at = ?, Created_At = ? WHERE bom_ing_fid = ?");
        // 舊 BOM（不套分批規則）：維持原本的覆蓋做法
        $updLegacyStmt = $db->prepare("UPDATE bom_ing SET
                machine_id = NULL, process_no = ?, maker_id_no = ?, maker_id = ?, sqty = IF(COALESCE(?,0) > 0, ?, sqty),
                processing_sequence = NULL, processing_state = 'ing', QC_check = NULL, QC_check_date = NULL,
                ps = ?, outsource_date = ?, return_date = NULL, Delivery_date = NULL, PS2 = NULL, 1_side = NULL,
                transfer_no = ?, transfer_changed_at = ?,
                Created_By = ?, Created_At = ?, Modified_By = NULL, Modified_At = NULL
                WHERE bom_ing_fid = ?");
        $insStmt = $db->prepare("INSERT INTO bom_ing
                (bom_ing_id, bom, process_no, maker_id_no, maker_id, sqty, bom_sn,
                 processing_state, ps, outsource_date, transfer_no, transfer_changed_at, Created_By, Created_At)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

        // 註：Phase C（當天移轉順手寫發包單價進 bom_ing_transfer_log）已撤回。
        // 原因：當天移轉是「加工單號 I 系列」一單一列，月結是「單號 J 系列」一單可多列（一張加工單被拆多筆移轉），
        // 兩者顆粒度不同會在同一 (bom,bom_sn) 下並存；成本分析(Order_Profit_Analysis)對 (bom,bom_sn) 算加權平均，
        // 會把當天發包估價與月結最終價混在一起平均而失真。早填成本需另設計，勿在此重啟。
        $inserted = 0; $written = 0; $skippedDup = 0; $skippedStale = 0; $skippedManual = 0; $histN = 0;
        $staleSamples = []; $manualSamples = [];
        foreach (transferErpPlan($db, $rows) as $row) {
            $makerId = $makerNames[$row['maker_id_no']] ?? null;
            $userId  = $lookupUser($row['changer_name']);
            if ($row['action'] === 'insert') {
                $newId = !empty($row['legacy'])
                    ? substr($row['bom'], -9) . '-' . $row['process_no'] . '-' . $row['bom_sn'] . '-' . $row['sqty'] . '-' . $row['maker_id_no']
                    : transferErpBatchId($row['bom'], $row['bom_sn'], $row['move_date'], $row['changed_ts']);
                $insStmt->execute([
                    $newId,
                    $row['bom'], $row['process_no'], $row['maker_id_no'], $makerId,
                    $row['sqty'], $row['bom_sn'], $row['state'], $row['ps'], $row['move_date'],
                    $row['transfer_no'], $row['changed_ts'], $userId, $row['move_date'],
                ]);
                $inserted++; if ($row['state'] === 'E') $histN++;
                // 分批規則（新 BOM）：每一批同時建一筆「發單批次」，BOM總覽與管理員修正面板才看得到這一批（舊 BOM 維持原樣不建）
                if (empty($row['legacy'])) {
                    eg_bom_outsource_open_batch($db, (int)$db->lastInsertId(), $row['maker_id_no'], $makerId, (float)$row['sqty'], substr($row['move_date'], 0, 10), null, 'ERP移轉匯入', $userId);
                }
            } elseif ($row['action'] === 'write' && !empty($row['legacy'])) {
                $updLegacyStmt->execute([
                    $row['process_no'], $row['maker_id_no'], $makerId, $row['sqty'], $row['sqty'],
                    $row['ps'], $row['move_date'], $row['transfer_no'], $row['changed_ts'],
                    $userId, $row['move_date'], $row['target_fid'],
                ]);
                $written++;
            } elseif ($row['action'] === 'write') {
                $updStmt->execute([
                    $row['process_no'], $row['maker_id_no'], $makerId, $row['sqty'], $row['sqty'],
                    $row['ps'], $row['move_date'], $row['transfer_no'], $row['changed_ts'],
                    $userId, $row['move_date'], $row['target_fid'],
                ]);
                if ($updStmt->rowCount() < 1) throw new Exception("預設資料列 {$row['bom']}-{$row['bom_sn']} 已被其他操作更動，請重新上傳預覽");
                $written++;
                if (!empty($row['target_fid'])) {
                    $hasB = $db->prepare("SELECT COUNT(*) FROM bom_ing_outsource_batch WHERE bom_ing_fid = ?"); $hasB->execute([$row['target_fid']]);
                    if ((int)$hasB->fetchColumn() === 0) { $effQ = $db->prepare('SELECT sqty FROM bom_ing WHERE bom_ing_fid = ?'); $effQ->execute([$row['target_fid']]); eg_bom_outsource_open_batch($db, (int)$row['target_fid'], $row['maker_id_no'], $makerId, (float)$effQ->fetchColumn(), substr($row['move_date'], 0, 10), null, 'ERP移轉匯入', $userId); }
                }
            } elseif ($row['action'] === 'update') {
                // 移轉單號已存在：只更新發單資料為最新匯入值，不動狀態／回廠／QC 進度
                $updVchStmt->execute([
                    $row['process_no'], $row['maker_id_no'], $makerId, $row['sqty'], $row['sqty'],
                    $row['ps'], $row['move_date'], $row['changed_ts'], $row['move_date'], $row['target_fid'],
                ]);
                $bq = $db->prepare("UPDATE bom_ing_outsource_batch SET maker_id_no=?, maker_id=?, send_qty=IF(COALESCE(?,0)>0,?,send_qty), send_date=?, updated_at=NOW()
                                    WHERE bom_ing_fid=? AND status='open' AND return_qty=0 AND scrap_qty=0 AND withdrawn_qty=0
                                      AND (SELECT COUNT(*) FROM (SELECT batch_id FROM bom_ing_outsource_batch WHERE bom_ing_fid=?) t)=1");
                $bq->execute([$row['maker_id_no'], $makerId, $row['sqty'], $row['sqty'], substr($row['move_date'], 0, 10), $row['target_fid'], $row['target_fid']]);
                $written++;
            } elseif ($row['action'] === 'skip_stale') {
                $skippedStale++;
            } elseif ($row['action'] === 'skip_manual') {
                $skippedManual++;
            } else {
                $skippedDup++;
            }
        }

        recordUploadLog($db, 'upload_bom_ing_s_erp');
        $db->commit();

        $msg = "移轉匯入完成！新增一批 {$inserted} 筆、寫入預設列 {$written} 筆";
        if ($histN > 0)      $msg .= "（含歷史批次 {$histN} 筆）";
        if ($skippedDup > 0) $msg .= "、重複跳過 {$skippedDup} 筆";
        if ($skippedStale > 0)  $msg .= "、舊檔保護跳過 {$skippedStale} 筆";
        if ($skippedManual > 0) $msg .= "、人工異動保護跳過 {$skippedManual} 筆";
        if (!empty($unknownChangers)) {
            $msg .= "。⚠ 異動人員 [" . implode('、', array_keys($unknownChangers)) . "] 查無此人，以預設人員(99991)記錄";
        }
        echo json_encode([
            'success' => true,
            'inserted' => $inserted, 'written' => $written,
            'skipped_dup' => $skippedDup, 'skipped_stale' => $skippedStale,
            'message' => $msg,
        ]);
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        echo json_encode(['success' => false, 'message' => '匯入失敗（資料未寫入）：' . $e->getMessage()]);
    }
    exit;
}

// ══════════════════════════════════════════════════════════════════════════════
// ERP 報價單匯入 (quotation_list/quotation_item) — 只新增，補建舊資料用
// 已存在之 quote_no 一律跳過不動（鐵律：既有單號不可修改/刪除），與出貨單匯入
// 「清空重匯」不同，此處純 INSERT。來源：ERP「客戶報價單日報表」，報表型別
// 必須選「客戶別 明細表」才會逐列印出「客戶編號：」群組標頭（唯一的客戶來源）。
// ══════════════════════════════════════════════════════════════════════════════

// 解析整張工作表 → 依 quote_no 分組，每組含單頭資訊 + 明細列陣列
// $stats（傳址）回傳 skip_invalid_no：單號非 OP 開頭（ERP 常見用「.」代表尚未取號）而整列無法安全歸戶跳過的筆數/範例
if (!function_exists('parseQuotationErpRows')) {
    function parseQuotationErpRows($allRows, array &$stats = []) {
        $groups = [];
        $lastDate = $lastQuoteNo = null;
        $curClientId = null; $curClientName = null;
        $stats['skip_invalid_no'] = 0;
        $stats['skip_invalid_no_sample'] = [];

        foreach ($allRows as $row) {
            $r    = array_pad(array_values($row), 10, null);
            $colA = trim((string)($r[0] ?? ''));
            $colB = trim((string)($r[1] ?? ''));
            $colC = trim((string)($r[2] ?? ''));
            $colD = trim((string)($r[3] ?? ''));
            $colE = trim((string)($r[4] ?? ''));
            $colF = trim((string)($r[5] ?? ''));
            $colG = trim((string)($r[6] ?? ''));
            $colI = trim((string)($r[8] ?? ''));
            $colJ = trim((string)($r[9] ?? ''));

            // 客戶群組標頭列：A=客戶編號： B=客戶代碼 C=客戶全名（此列之後直到下一個客戶標頭前的資料列都屬於此客戶）
            if ($colA === '客戶編號：') {
                $curClientId   = $colB !== '' ? mb_substr($colB, 0, 11) : null;
                $curClientName = $colC !== '' ? mb_substr($colC, 0, 50) : null;
                continue;
            }

            // 有效資料列必須有產品編號；跳過頁首/頁尾/合計列/空白列/欄位標題列
            if ($colD === '' || $colD === '產品編號' || mb_strpos($colD, '合計') !== false) continue;

            $qty = parseERPQty_erp($colF);
            if ($qty === null) continue;

            if ($colB !== '') {
                if (!preg_match('/^OP/', $colB)) {
                    // 單號不是 OP 開頭（例如「.」代表 ERP 尚未取號）：這列資料無法安全歸戶到任何報價單，
                    // 也不可誤當作延續列併入前一張（前一張可能屬於不同客戶），故整列跳過並記錄供預覽提示。
                    $stats['skip_invalid_no']++;
                    if (count($stats['skip_invalid_no_sample']) < 5) {
                        $stats['skip_invalid_no_sample'][] = "{$colD}（{$curClientName}）";
                    }
                    $lastQuoteNo = null;
                    continue;
                }
                $lastQuoteNo = $colB;
                if ($colA !== '') $lastDate = parseERPDate_erp($colA);
            }
            if ($lastQuoteNo === null) continue;

            if (!isset($groups[$lastQuoteNo])) {
                $groups[$lastQuoteNo] = [
                    'quote_no'      => mb_substr($lastQuoteNo, 0, 30),
                    'quote_date'    => $lastDate,
                    'valid_until'   => parseERPDate_erp($colC),
                    'client_id'     => $curClientId,
                    'client_name'   => $curClientName,
                    'currency'      => ($colI === '' || $colI === '台幣') ? 'TWD' : mb_substr($colI, 0, 10),
                    'exchange_rate' => is_numeric(erpNum_erp($colJ)) ? (float)erpNum_erp($colJ) : 1.0,
                    'rows'          => [],
                ];
            }

            $priceRaw = str_replace(',', '', $colG);
            $groups[$lastQuoteNo]['rows'][] = [
                'product_id'    => mb_substr($colD, 0, 30),
                'specification' => $colE !== '' ? mb_substr($colE, 0, 100) : null,
                'quantity'      => (int)$qty,
                'unit_price'    => is_numeric($priceRaw) ? (float)$priceRaw : 0,
                // 數量的原始字串（"4,000.0"）。匯入本身用不到，是留給修復工具判斷
                // 「這筆舊資料是不是被千分位逗號截斷造成的」——那要拿當初那個字串去重現。
                'quantity_raw'  => $colF,
            ];
        }
        return $groups;
    }
}

// ── AJAX 預覽：解析 + 阻擋性驗證 + 既有單號檢查 + 暫存 Session（30分鐘）──────
if (isset($_GET['but']) && $_GET['but'] === 'Quotation_ERP_Preview') {
    header('Content-Type: application/json; charset=utf-8');
    set_time_limit(120);
    ini_set('memory_limit', '512M');

    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        echo json_encode(['success' => false, 'message' => '請選擇要上傳的檔案']); exit;
    }

    try {
        $spreadsheet = IOFactory::load($_FILES['file']['tmp_name']);
        $allRows     = $spreadsheet->getActiveSheet()->toArray();

        // 1. 必要字樣掃描（前30行）— 阻擋性驗證
        $scannedText = '';
        foreach ($allRows as $i => $row) {
            if ($i >= 30) break;
            foreach ($row as $cell) { $scannedText .= (string)($cell ?? '') . '|'; }
        }
        $blockErrors = [];
        if (mb_strpos($scannedText, '客戶報價單日報表') === false)
            $blockErrors[] = '找不到「客戶報價單日報表」字樣，請確認是否為正確的 ERP 報價單日報表';
        if (mb_strpos($scannedText, '客戶別') === false || mb_strpos($scannedText, '明細表') === false)
            $blockErrors[] = '找不到「單據型別: 客戶別 明細表」字樣，ERP匯出時報表型別請選「客戶別」（需逐列含客戶群組才能匯入客戶資料）';
        if (!empty($blockErrors)) {
            echo json_encode(['success' => false, 'message' => '檔案格式驗證失敗', 'errors' => $blockErrors]); exit;
        }

        // 2. 解析分組（單號非 OP 開頭的列在 parse 階段已安全跳過，統計見 $parseStats）
        $parseStats = [];
        $groups = parseQuotationErpRows($allRows, $parseStats);
        if (empty($groups)) {
            echo json_encode(['success' => false, 'message' => '未找到有效資料列，請確認是否為 ERP 客戶報價單日報表']); exit;
        }
        $allQuoteNos = array_keys($groups);

        // 3. 既有 quote_no 檢查（鐵律：已存在單號一律跳過，不可修改/刪除）
        $existing = [];
        foreach (array_chunk($allQuoteNos, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st = $db->prepare("SELECT quote_no FROM quotation_list WHERE quote_no IN ($ph)");
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $q) $existing[$q] = true;
        }

        // 5. 客戶代碼是否存在於 customer_list（僅檢查將新增的單）
        $clientIdsToCheck = array_values(array_unique(array_filter(array_map(fn($g) => $g['client_id'], $groups))));
        $validClientIds = [];
        foreach (array_chunk($clientIdsToCheck, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st = $db->prepare("SELECT customer_id FROM customer_list WHERE customer_id IN ($ph)");
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $c) $validClientIds[$c] = true;
        }

        $newCount = 0; $skipCount = 0; $skipSample = [];
        $totalItemRows = 0; $noClientCount = 0; $unmatchedClientIds = [];
        foreach ($groups as $qno => $grp) {
            if (isset($existing[$qno])) {
                $skipCount++;
                if (count($skipSample) < 10) $skipSample[] = $qno;
                continue;
            }
            $newCount++;
            $totalItemRows += count($grp['rows']);
            if (empty($grp['client_id'])) $noClientCount++;
            elseif (!isset($validClientIds[$grp['client_id']])) $unmatchedClientIds[$grp['client_id']] = true;
        }

        $dates = array_filter(array_column($groups, 'quote_date'));
        sort($dates);

        $warnings = [];
        if ($skipCount > 0) $warnings[] = "共 {$skipCount} 張單號已存在資料庫，將跳過不動（既有資料不可修改/刪除）" . (!empty($skipSample) ? '（例：' . implode('、', $skipSample) . ($skipCount > count($skipSample) ? '…' : '') . '）' : '');
        if ($noClientCount > 0) $warnings[] = "共 {$noClientCount} 張報價單找不到所屬客戶群組（不在任何「客戶編號：」標頭下），client_name/client_id 將留空";
        if (!empty($unmatchedClientIds)) $warnings[] = "客戶代碼查無 customer_list 對應（" . implode('、', array_slice(array_keys($unmatchedClientIds), 0, 10)) . "），該幾張報價單 client_id 將留空、僅保留 ERP 客戶名稱文字";
        if (!empty($parseStats['skip_invalid_no'])) $warnings[] = "共 {$parseStats['skip_invalid_no']} 筆資料列單號不是 OP 開頭（ERP 常見用「.」代表尚未取號），這幾筆料號無法安全歸戶已整列跳過不匯入" . (!empty($parseStats['skip_invalid_no_sample']) ? '（例：' . implode('、', $parseStats['skip_invalid_no_sample']) . '）' : '');

        $previewRows = [];
        foreach ($groups as $qno => $grp) {
            if (isset($existing[$qno])) continue;
            $previewRows[] = [
                'quote_no'    => $qno,
                'quote_date'  => $grp['quote_date'],
                'client_id'   => $grp['client_id'],
                'client_name' => $grp['client_name'],
                'item_count'  => count($grp['rows']),
                'first_item'  => $grp['rows'][0]['product_id'] ?? '',
            ];
            if (count($previewRows) >= 5) break;
        }

        $_SESSION['quotation_erp_import_groups'] = $groups;
        $_SESSION['quotation_erp_import_ts']     = time();

        echo json_encode([
            'success'           => true,
            'total_quote_count' => count($groups),
            'new_quote_count'   => $newCount,
            'skip_quote_count'  => $skipCount,
            'skip_sample'       => $skipSample,
            'total_item_rows'   => $totalItemRows,
            'date_min'          => $dates[0] ?? null,
            'date_max'          => $dates ? end($dates) : null,
            'warnings'          => $warnings,
            'preview_rows'      => $previewRows,
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => '解析失敗：' . $e->getMessage()]);
    }
    exit;
}

// ── AJAX 確認匯入：讀 Session → 只 INSERT 新單號 + 明細，已存在單號跳過 ──────
if (isset($_GET['but']) && $_GET['but'] === 'Quotation_ERP_Commit') {
    header('Content-Type: application/json; charset=utf-8');
    set_time_limit(300);
    ini_set('memory_limit', '512M');

    if (!isset($_SESSION['quotation_erp_import_groups']) || time() - (int)($_SESSION['quotation_erp_import_ts'] ?? 0) > 1800) {
        echo json_encode(['success' => false, 'message' => '預覽資料已過期（超過30分鐘），請重新上傳檔案']); exit;
    }

    $groups = $_SESSION['quotation_erp_import_groups'];
    $userId = $_SESSION['id'] ?? 'excel_import';
    unset($_SESSION['quotation_erp_import_groups'], $_SESSION['quotation_erp_import_ts']);

    try {
        $db->beginTransaction();

        // 既有 quote_no 重新查一次（避免 Preview→Commit 時間差造成重複建立）
        $allQuoteNos = array_keys($groups);
        $existing = [];
        foreach (array_chunk($allQuoteNos, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st = $db->prepare("SELECT quote_no FROM quotation_list WHERE quote_no IN ($ph)");
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $q) $existing[$q] = true;
        }

        // 客戶代碼重新確認（存在才綁 client_id，否則只留 ERP 抓到的名稱文字）
        $clientIds = array_values(array_unique(array_filter(array_map(fn($g) => $g['client_id'], $groups))));
        $validClients = [];
        foreach (array_chunk($clientIds, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st = $db->prepare("SELECT customer_id, customer FROM customer_list WHERE customer_id IN ($ph)");
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) $validClients[$row['customer_id']] = $row['customer'];
        }

        // pending_review=1：匯入的舊資料需經「報價單快速轉移頁」確認製程/料號ID/客戶後才轉為正式
        $insQuote = $db->prepare("INSERT INTO quotation_list
            (quote_no, quote_date, valid_until, client_name, client_id, currency, exchange_rate, total_amount, note, created_by, pending_review, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, NOW())");
        $insItem = $db->prepare("INSERT INTO quotation_item
            (quote_id, product_id, specification, quantity, unit, unit_price, amount, sort_order)
            VALUES (?, ?, ?, ?, 'PCS', ?, ?, ?)");

        $insertedQuoteCount = 0; $insertedItemCount = 0; $skippedList = [];

        foreach ($groups as $qno => $grp) {
            if (isset($existing[$qno])) { $skippedList[] = $qno; continue; }

            $clientId   = ($grp['client_id'] && isset($validClients[$grp['client_id']])) ? $grp['client_id'] : null;
            $clientName = $clientId ? $validClients[$clientId] : $grp['client_name'];

            $totalAmount = 0;
            foreach ($grp['rows'] as $r) $totalAmount += $r['quantity'] * $r['unit_price'];

            $insQuote->execute([
                $qno, $grp['quote_date'], $grp['valid_until'], $clientName, $clientId,
                $grp['currency'], $grp['exchange_rate'], round($totalAmount, 2),
                'ERP直接匯入補建歷史資料', $userId,
            ]);
            $quoteId = (int)$db->lastInsertId();
            $insertedQuoteCount++;

            $sortOrder = 0;
            foreach ($grp['rows'] as $r) {
                $sortOrder++;
                $amount = round($r['quantity'] * $r['unit_price'], 2);
                $insItem->execute([$quoteId, $r['product_id'], $r['specification'], $r['quantity'], $r['unit_price'], $amount, $sortOrder]);
                $insertedItemCount++;
            }
        }

        $db->commit();
        recordUploadLog($db, 'upload_quotation_erp');

        $msg = "匯入完成！新增 {$insertedQuoteCount} 張報價單，共 {$insertedItemCount} 筆明細";
        if (!empty($skippedList)) $msg .= "；跳過 " . count($skippedList) . " 張已存在的單號（既有資料未變動）";

        echo json_encode([
            'success'              => true,
            'inserted_quote_count' => $insertedQuoteCount,
            'inserted_item_count'  => $insertedItemCount,
            'skipped_count'        => count($skippedList),
            'skipped_list'         => $skippedList,
            'message'              => $msg,
        ]);
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        echo json_encode(['success' => false, 'message' => '匯入失敗（資料未寫入）：' . $e->getMessage()]);
    }
    exit;
}