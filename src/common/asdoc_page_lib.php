<?php
/**
 * AS 文件「已網頁化」對照 —— 全站共用（2026-08-24 建立）
 *
 * 解決的問題：哪一份 AS 文件已經做成系統頁面（可以線上填寫／查詢），過去只寫在
 * `views/ADM/as_flow_guide.php` 裡面一份；`views/ADM/as_document_management.php` 的
 * 結構總覽要用同一份資料，若各自再刻一份就一定會走鐘（鐵律4）。故抽成本庫，
 * **兩邊共用同一份判定，新模組綁定 AS 文件後兩頁同時自動出現，不必回頭登記。**
 *
 * 「已網頁化」四種來源（缺一不可，後者覆蓋前者）：
 *   form_tpl     — AS 線上表單設計器做出來的表單（as_form_template.form_doc_id）
 *   module       — 既有電子化模組（as_document.linked_module，如 car／qa_abnormal）
 *   legacy       — 尚未遷移到統一綁定庫的舊模組（各自存 system_settings／自己的 param_group，只能手動登記）
 *   bind         — 統一綁定庫 asdoc_lib.php（system_parameters param_group='AS_DOC_BIND'）＝**動態掃描永遠不漏**
 *                  其中 review_form_tpl_<id>／fsd_tpl_<id> 是「一個模板一組編號」的通用引擎，
 *                  來源另標成 review_form／form_signer，呼叫端可個別排除
 *                  （使用者拍板：form_signer 只是紙本簽好再補送的流程，**不算電子化**，結構總覽不列它）。
 *
 * 用法：
 *   require_once __DIR__.'/asdoc_page_lib.php';
 *   $map = eg_asdoc_page_map($db, ['skip_sources'=>['form_signer']]);   // [as_document.id => ['name','url','source','module']]
 *   $ok  = eg_asdoc_page_can_open($db, $userId, $map[$id]['url']);      // 該使用者有沒有權限開那一頁
 *
 * 鐵律5：url 一律是站內相對根路徑（/EGsystem/views/…），**不存 DB**、每次即時組。
 */
if (!function_exists('eg_asdoc_page_map')) {

/** 站內頁面根路徑 */
define('EG_ASDOC_PAGE_BASE', '/EGsystem/views/');

/**
 * 「電子化模組連結」登記表 —— **唯一實作**（2026-09-18 收斂，鐵律4）
 *
 * `as_document.linked_module` 的合法值就是這裡的鍵。過去同一份清單寫死在四個地方
 * （AS 文件管理的下拉選項、AS_Document_API 的白名單、本檔的 $MODULE_PAGES、
 * asdoc_record_lib 的紀錄來源），加一個模組要改四處、漏一處就會出現
 * 「存得進去卻讀不出來」或「下拉選得到、後端說不支援」這種完全看不出原因的落差。
 *
 * 要新增一個模組：**只在這裡加一列**。下拉選項、後端白名單、結構總覽的「網頁」欄
 * 三者會同時生效；若該模組另有「填寫紀錄」可列（像 CAR／品質異常那樣有自己的單據表），
 * 再到 asdoc_record_lib.php 的 ④ 區補上該模組的查詢即可（沒補也不會壞，只是沒有紀錄可列）。
 *
 * @return array module_code => ['name'=>用途, 'url'=>頁面（相對 views/）]
 */
function eg_asdoc_linked_modules(): array {
    return [
        'car'                  => ['name' => '異常矯正處理單(CAR)',   'url' => 'QA/correction_order.php'],
        'qa_abnormal'          => ['name' => '品質異常處理單',        'url' => 'QA/qa_abnormal_view.php'],
        'dwg_change'           => ['name' => '圖面變更紀錄',          'url' => 'QC/drawing_change_log.php'],
        // 2026-09-24：實際在用的電子化頁面是包裝製程排程（pm/packing_schedule.php，含正式檢驗表列印），
        // QC/packaging_inspection_entry.php 是更早的雛型頁、已無人使用，改指向真正在用的頁面
        'packaging_inspection' => ['name' => '包裝出貨檢驗表',        'url' => 'pm/packing_schedule.php'],
        'purchase_order'       => ['name' => '申請採購 · 廠商採購單', 'url' => 'pages/purchase_request.php'],
        'purchase_request'     => ['name' => '申請採購 · 請購單',     'url' => 'pages/purchase_request.php'],
        // 2026-10-08：詢價單改做成業務／生管／採購共用的獨立頁面，原本掛在 as_document.id=94
        // 的 'purchase_inquiry'（指向申請採購頁內的「採購詢價」步驟）已改存成 'inquiry'，
        // 兩者不並存——申請採購頁那個步驟仍在（補登最終成交價用），只是它不再是這份 AS 文件的網頁化頁面。
        'inquiry'              => ['name' => '詢價單',               'url' => 'pm/inquiry_sheet.php'],
    ];
}

/**
 * 反查：這個模組代碼綁到哪一份 AS 文件（回 eg_asdoc_get() 同樣格式，未綁定回 null）。
 * 供各模組頁面「動態顯示自己的 AS 編號」用——**頁面上不可以再寫死編號字串**（ai-rules/16）。
 */
function eg_asdoc_by_linked_module(PDO $db, string $module): ?array {
    if ($module === '') { return null; }
    static $c = [];
    if (array_key_exists($module, $c)) { return $c[$module]; }
    try {
        $st = $db->prepare("SELECT id, doc_no, doc_name, doc_level, current_version
                            FROM as_document WHERE is_deleted=0 AND linked_module=? ORDER BY id LIMIT 1");
        $st->execute([$module]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $c[$module] = ($r ?: null);
    } catch (Throwable $e) { return $c[$module] = null; }
}

/**
 * 已網頁化的 AS 文件對照表
 * @param array $opt  skip_sources：要排除的來源（form_signer／review_form／form_tpl／module／legacy／bind）
 * @return array      [as_document.id => ['name'=>用途, 'url'=>頁面, 'source'=>來源, 'module'=>模組代碼]]
 */
function eg_asdoc_page_map(PDO $db, array $opt = []): array {
    $skip = array_flip((array)($opt['skip_sources'] ?? []));
    $out  = [];
    // $permUrl＝「權限要照哪一頁算」，只有在連結目標本身沒登記進選單時才需要（見 order_change）
    $put  = function (int $docId, string $name, string $url, string $src, string $mod = '', string $permUrl = '') use (&$out, $skip) {
        if ($docId <= 0 || $url === '' || isset($skip[$src])) { return; }
        $out[$docId] = ['name' => $name, 'url' => $url, 'source' => $src, 'module' => $mod, 'perm_url' => $permUrl];
    };
    // 'ADM/xxx.php' => /EGsystem/views/ADM/xxx.php；'../src/store/xxx.php' => /EGsystem/src/store/xxx.php
    $U = function (string $rel) {
        return strpos($rel, '../') === 0
            ? '/EGsystem/' . substr($rel, 3)
            : EG_ASDOC_PAGE_BASE . $rel;
    };

    // ① AS 線上表單設計器（優先序最低，之後被實際模組頁面覆蓋）
    try {
        $sql = "SELECT t.id, t.form_doc_id FROM as_form_template t
                JOIN as_document d ON d.id = t.form_doc_id AND d.is_deleted = 0
                WHERE t.is_deleted = 0 AND t.form_doc_id > 0 ORDER BY t.id";
        foreach ($db->query($sql, PDO::FETCH_ASSOC) as $r) {
            $put((int)$r['form_doc_id'], 'AS 線上表單', $U('ADM/as_form_fill.php?template_id=' . (int)$r['id']), 'form_tpl');
        }
    } catch (Throwable $e) { error_log('asdoc_page_map form_tpl: ' . $e->getMessage()); }

    // ② 既有電子化模組（as_document.linked_module）——清單的唯一實作見 eg_asdoc_linked_modules()
    $MODULE_PAGES = eg_asdoc_linked_modules();
    try {
        $sql = "SELECT id, linked_module FROM as_document
                WHERE is_deleted=0 AND linked_module IS NOT NULL AND linked_module<>''";
        foreach ($db->query($sql, PDO::FETCH_ASSOC) as $r) {
            $m = (string)$r['linked_module'];
            if (isset($MODULE_PAGES[$m])) { $put((int)$r['id'], $MODULE_PAGES[$m]['name'], $U($MODULE_PAGES[$m]['url']), 'module', $m); }
        }
    } catch (Throwable $e) { error_log('asdoc_page_map module: ' . $e->getMessage()); }

    // ③ 舊式各自存放的綁定（沒有共同 group 可整批掃，只能手動登記；新增此類舊式綁定時才要回來補一列）
    //    [來源(ss=system_settings／sp=system_parameters), 鍵(sp 用「群組|鍵」), 用途, 頁面]
    $LEGACY = [
        ['ss', 'vendor_audit_as_doc_id',      '供應商稽核管理 · 稽核查檢表',         'pm/vendor_audit.php'],
        ['ss', 'vendor_record_as_doc_id',     '供應商稽核管理 · 品質系統評鑑記錄表', 'pm/vendor_audit.php'],
        ['ss', 'vendor_roster_as_doc_id',     '供應商稽核管理 · 合格供應商清冊',     'pm/vendor_audit.php'],
        ['ss', 'vendor_eval_as_doc_id',       '供應商稽核管理 · 定期評核表',         'pm/vendor_audit.php'],
        ['ss', 'vendor_plan_as_doc_id',       '供應商稽核管理 · 供應商稽核計劃',     'pm/vendor_audit.php'],
        // 文件管制總覽表＝AS 文件管理「結構總覽」跳窗印出來的，故連到本頁並自動開啟該跳窗。
        // （不可連 as_tree_approval_view.php——那是送審通知點進去的核准檢視頁，沒帶 approval_id 會顯示「找不到這筆送審內容」）
        ['ss', 'as_doc_tree_print_as_doc_id', 'AS 文件管理 · 結構總覽（文件管制總覽表）', 'ADM/as_document_management.php?tree=1'],
        ['ss', 'qc_inspection_as_doc_id',     '線上檢驗記錄表',                      'QC/inspection_entry_v2.php'],
        ['ss', 'training_as_doc_plan',        '教育訓練 · 訓練計劃表',               'ADM/training_record.php'],
        ['ss', 'training_as_doc_result',      '教育訓練 · 訓練成果表',               'ADM/training_record.php'],
        ['ss', 'training_as_doc_target',      '教育訓練 · 訓練目標表',               'ADM/training_record.php'],
        ['ss', 'training_as_doc_request',     '教育訓練 · 需求申請單',               'ADM/training_record.php'],
        ['ss', 'training_as_doc_signsheet',   '教育訓練 · 簽到表',                   'ADM/training_record.php'],
        ['sp', 'EXTERNAL_DOC|as_doc_id',      '外來文件清單',                        'Sales/external_doc_list.php'],
        ['sp', 'QUOTATION|as_doc_id',         '報價單',                              'Sales/quotation_list_NEW.php'],
    ];
    foreach ($LEGACY as $b) {
        try {
            if ($b[0] === 'ss') {
                $q = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key=? LIMIT 1");
                $q->execute([$b[1]]);
                $val = (string)$q->fetchColumn();
            } else {
                list($grp, $key) = explode('|', $b[1]);
                $q = $db->prepare("SELECT param_value FROM system_parameters WHERE param_group=? AND param_key=? LIMIT 1");
                $q->execute([$grp, $key]);
                $raw = (string)$q->fetchColumn();
                $val = (string)(json_decode($raw, true) ?? $raw);   // 有的存 JSON 有的存純數字
            }
            $put((int)$val, $b[2], $U($b[3]), 'legacy', $b[1]);
        } catch (Throwable $e) { error_log('asdoc_page_map legacy: ' . $e->getMessage()); }
    }

    // ④ 統一綁定庫 AS_DOC_BIND：整個 group 動態掃描，新模組綁定後自動出現。
    //    格式：模組代碼 => [用途, 頁面, (選填)權限參考頁]。
    //    這裡只維護「模組代碼 → 用途／頁面」的名稱對照；忘了補也不會漏判「已綁定」，
    //    只是查不到對應頁面時不給連結（寧可不連，也不要連到錯的頁面）。
    $LABELS = [
        'meeting_signsheet'     => ['會議管理 · 簽到表',             'ADM/meeting_record.php'],
        'meeting_record'        => ['會議管理 · 會議紀錄表',         'ADM/meeting_record.php'],
        'part_process_report'   => ['零件製程報告',                  'Sales/part_process_report.php'],
        'process_report_query'  => ['製程報告查詢',                  'pm/process_report_query.php'],
        // 訂單變更做在 views/Sales/NewOrder_Track.php（裸開得起來），但那支沒登記進選單，
        // 所以權限改照選單上的入口「未交訂單」算＝第三個元素（不然沒有依據，會變成人人看得到連結）。
        'order_change'          => ['訂單變更 · 變更單',   'Sales/NewOrder_Track.php', '../src/store/_cleanNewOrder_Track.php'],
        'order_change_history'  => ['訂單變更 · 歷史清單', 'Sales/NewOrder_Track.php', '../src/store/_cleanNewOrder_Track.php'],
        'hr_form_job_desc'      => ['職務說明書',                    'ADM/hr_position_forms.php'],
        'hr_form_skill_assess'  => ['專業技能鑑定考核表',            'ADM/hr_position_forms.php'],
        'hr_form_competency'    => ['職能鑑定表',                    'ADM/hr_position_forms.php'],
        'business_trip'         => ['公出單',                        'ADM/business_trip.php'],
        'memo_request'          => ['簽呈',                          'ADM/memo_request.php'],
        'doc_apply'             => ['文件制、修申請單',              'ADM/doc_apply.php'],
        'training_record_card'  => ['教育訓練 · 員工教育訓練紀錄卡', 'ADM/training_record.php'],
        'kpi_as'                => ['KPI 關鍵績效指標',              'news/KPI.php'],
        'project_card'          => ['專案管理 · 專案卡',             'GM/project_mgmt.php'],
        'project_plan'          => ['專案管理 · 專案計劃書',         'GM/project_mgmt.php'],
        'pfmea'                 => ['PFMEA',                         'TD/pfmea.php'],
        'td_dev_eval'           => ['產品開發評估表',                'TD/td_dev_eval.php'],
        'type_id_ctrl'          => ['型態識別文件管制表',            'TD/type_id_ctrl_doc.php'],
        'equip_machine_list'    => ['機台設備一覽表',                'pm/equipment_machine_list.php'],
        'tool_calib_plan'       => ['量測儀器校驗 · 校驗計劃表',     'QC/tool_calibration.php'],
        'tool_calib_dossier'    => ['量測儀器校驗 · 檢驗設備履歷表', 'QC/tool_calibration.php'],
        'tool_calib_equip_list' => ['檢驗設備一覽表',                'QC/tool_calibration.php'],
        'stock_req'             => ['領料需求單',                    'pages/stock.php'],
        'stock_list'            => ['庫存管理 · 倉庫庫存表',         'pages/stock.php'],
        'stock_in'              => ['庫存管理 · 入庫單',             'pages/stock.php'],
        'qa_ncr_log'            => ['不合格品管制記錄表',            'QA/ncr_control_log.php'],
        'cs_stat'               => ['客戶滿意度統計資料表',          'Sales/customer_satisfaction.php'],
        'cs_monitor'            => ['客戶滿意度監控表',              'Sales/customer_satisfaction.php'],
        'notice_contact'        => ['公告 / 通知 · 聯絡單',        'liveEvent/createEvent.php'],
        'as_doc_quality_record_list' => ['AS 文件管理 · 品質紀錄清單', 'ADM/as_document_management.php'],
        // ↓ 2026-09-18 補登：以下模組早就綁好了，但因為這裡沒有名稱對照，$put() 會因 url==='' 直接略過，
        //   結果是「AS 結構總覽的網頁欄一片空白、看起來像沒做」。漏登記不影響綁定本身，只影響連結。
        'ia_plan'               => ['內部稽核 · 年度稽核計劃表',     'ADM/internal_audit.php'],
        'ia_case'               => ['內部稽核 · 稽核通知單',         'ADM/internal_audit.php'],
        'ia_kpi'                => ['內部稽核 · 績效執行稽核查檢表', 'ADM/internal_audit.php'],
        'ia_as'                 => ['內部稽核 · AS稽核查檢表',       'ADM/internal_audit.php'],
        'ia_system'             => ['內部稽核 · 系統稽核紀錄表',     'ADM/internal_audit.php'],
        'ia_nc'                 => ['內部稽核 · 不符合通知單',       'ADM/internal_audit.php'],
        'ia_report'             => ['內部稽核 · 稽核報告表',         'ADM/internal_audit.php'],
        'cm_record'             => ['溝通管理 · 利害關係者溝通記錄表',     'GM/communication_mgmt.php'],
        'cm_track'              => ['溝通管理 · 回應利害關係者措施追蹤表', 'GM/communication_mgmt.php'],
        'cm_ctrl'               => ['溝通管理 · 溝通管制表',               'GM/communication_mgmt.php'],
        'rm_context'            => ['風險與機會管理 · 組織處境分析表',         'GM/risk_mgmt.php'],
        'rm_risk'               => ['風險與機會管理 · 風險與機會因應措施管制表', 'GM/risk_mgmt.php'],
        'eng_change'            => ['工程變更申請單',                'TD/eng_change.php'],
        'stamp_list'            => ['圖章管理 · 圖章管理記錄表',     'ADM/stamp_management.php'],
        // 出貨單做在快速出貨(新版)；該頁已登記進選單，權限照它自己算。
        'shipping_note'         => ['快速出貨 · 出貨單',             'Sales/Shipping_Quick.php'],
        'equip_machine_service_log' => ['機器設備履歷表',            'pm/equipment_machine_list.php'],
        'tool_calib_equip_service'  => ['檢驗設備維修履歷',          'QC/tool_calibration.php'],
    ];
    // 「一個模板一組編號」的通用引擎：模組代碼是動態組出來的，名稱現查模板表
    $tplNames = function (string $table) use ($db) {
        $o = [];
        try { foreach ($db->query("SELECT id, name FROM `$table`") as $r) { $o[(int)$r['id']] = (string)$r['name']; } }
        catch (Throwable $e) { /* 表不存在時忽略 */ }
        return $o;
    };
    $RVF = $tplNames('rf_template');
    $FSD = $tplNames('fsd_template');
    try {
        foreach ($db->query("SELECT param_key, param_value FROM system_parameters WHERE param_group='AS_DOC_BIND'") as $r) {
            $did = (int)(json_decode((string)$r['param_value'], true) ?? $r['param_value']);
            if ($did <= 0) { continue; }
            $key = (string)$r['param_key'];
            if (preg_match('/^review_form_tpl_(\d+)$/', $key, $m)) {
                $put($did, '審核表單 · ' . ($RVF[(int)$m[1]] ?? ('模板#' . $m[1])), $U('ADM/review_form.php'), 'review_form', $key);
                continue;
            }
            if (preg_match('/^fsd_tpl_(\d+)$/', $key, $m)) {
                $put($did, '表單簽核設計器 · ' . ($FSD[(int)$m[1]] ?? ('模板#' . $m[1])), $U('ADM/form_signer.php'), 'form_signer', $key);
                continue;
            }
            $lb = $LABELS[$key] ?? null;
            if ($lb) { $put($did, $lb[0], $U($lb[1]), 'bind', $key, isset($lb[2]) ? $U($lb[2]) : ''); }
            else     { $put($did, $key, '', 'bind', $key); }   // 沒登記名稱對照＝不知道是哪一頁，不給連結
        }
    } catch (Throwable $e) { error_log('asdoc_page_map bind: ' . $e->getMessage()); }

    return $out;
}

/**
 * 這份 AS 文件有沒有「已網頁化」（＝做成系統頁面）—— 供各頁快速判斷用。
 * 與 eg_asdoc_page_map() 同一份判定（含排除 form_signer：使用者拍板那只是紙本簽好再補送、不算電子化）。
 */
function eg_asdoc_is_webized(PDO $db, int $docId): bool {
    if ($docId <= 0) { return false; }
    static $map = null;
    if ($map === null) { $map = eg_asdoc_page_map($db, ['skip_sources' => ['form_signer']]); }
    return isset($map[$docId]);
}

/**
 * 「空白表單列印」登記表 —— **唯一實作**（2026-10-01 使用者交辦）
 *
 * 已網頁化的表單按「檢視」要看到的是**線上版自己印出來的空白表單**，而不是另外上傳的那份檔案。
 * 問題是：每個模組的列印版面都寫在它自己的頁面 JS 裡，**系統沒有通用的空白表單產生器**，
 * 所以只有「本來就做過『列印空白表單』功能」的模組登記得進來；其餘一律回不到網址，
 * 由呼叫端退回「開啟該模組頁面」（寧可不給，也不要連到一個印不出東西的網址）。
 *
 * 深連結的語意與本專案既有做法完全一致（見 part_viewer 的 ?tags_setting=1、?open=檔名）：
 * **「頁面照常載入之後多做一件事」**，不負責「不帶參數也要活著」，頁面本身的守門一律不動。
 *
 * ⚠ 這些深連結一律「在本分頁就地渲染並列印」，**目標頁面不可以用 window.open()**——
 *   目標頁是由別頁的連結開起來的新分頁，**沒有使用者手勢，彈出視窗封鎖會直接擋掉而且靜默失敗**
 *   （使用者只會看到「按了沒反應」）。要新增一份時請比照既有三支的 selfTab 寫法。
 *
 * 要再加一份：①該模組先有「不必選到任何資料就印得出空白表單」的函式 ②加一個深連結參數自動觸發它
 * ③在這裡登記一列。鍵＝eg_asdoc_page_map() 回傳的 module（AS_DOC_BIND 的 param_key／舊式設定鍵）。
 *
 * @param array|null $pageMap 已經取得的 eg_asdoc_page_map() 結果（避免重複掃描）
 * @return array [as_document.id => 空白表單列印的站內網址]
 */
function eg_asdoc_blank_print_map(PDO $db, ?array $pageMap = null): array {
    if ($pageMap === null) { $pageMap = eg_asdoc_page_map($db, ['skip_sources' => ['form_signer']]); }
    $U = function (string $rel) { return EG_ASDOC_PAGE_BASE . $rel; };
    // 固定對照：模組鍵 => 空白表單列印的深連結
    $FIXED = [
        'vendor_audit_as_doc_id'    => 'pm/vendor_audit.php?blank_form=1',          // 2-PH-01-02 供應商評鑑表
        'training_as_doc_signsheet' => 'ADM/training_record.php?blank_signsheet=1', // 2-MM-01-02 教育訓練簽到表
        'meeting_signsheet'         => 'ADM/meeting_record.php?blank_signsheet=1',  // 2-MM-01-11 會議簽到表
    ];
    $out = [];
    foreach ($pageMap as $docId => $m) {
        $key = (string)($m['module'] ?? '');
        if (isset($FIXED[$key])) { $out[(int)$docId] = $U($FIXED[$key]); continue; }
        // 審核表單是「一個模板一組編號」的通用引擎，本來就有試填預覽可直接列印（＝空白樣式）
        if (preg_match('/^review_form_tpl_(\d+)$/', $key, $mm)) {
            $out[(int)$docId] = $U('ADM/review_form.php?preview=1&tpl_id=' . (int)$mm[1]);
        }
    }
    return $out;
}

/**
 * 這個使用者有沒有權限開這一頁（判定與左側選單 sideAndTopBarMenu.html 同一套：
 * user_module_permissions 有 page scope 或所屬群組的 group scope 任一列即可，
 * 或走新版角色機制 roles/user_roles 取得該群組模組角色）。
 * 查不到該頁面（未登記進選單的子頁，如帶參數的線上表單填寫頁）一律回 false，
 * 由呼叫端自行決定要不要給管理員例外。
 */
/**
 * 這個網址有沒有登記進選單（system_module_pages）。
 * 沒登記的多半是「帶參數才進得去的子頁」（線上表單填寫頁、總覽表列印版），
 * 它們沒有自己的選單權限，權限由開啟它的模組決定——呼叫端要自己補判斷。
 */
function eg_asdoc_page_registered(PDO $db, string $url): bool {
    if ($url === '') { return false; }
    static $c = [];
    $path = strtok($url, '?');
    if (isset($c[$path])) { return $c[$path]; }
    try {
        $st = $db->prepare("SELECT 1 FROM system_module_pages
                            WHERE (page_url IS NOT NULL AND page_url<>'' AND ? LIKE CONCAT('%', page_url))
                               OR (page_url_readonly IS NOT NULL AND page_url_readonly<>'' AND ? LIKE CONCAT('%', page_url_readonly))
                            LIMIT 1");
        $st->execute([$path, $path]);
        return $c[$path] = (bool)$st->fetchColumn();
    } catch (Throwable $e) { return $c[$path] = false; }
}

function eg_asdoc_page_can_open(PDO $db, int $uid, string $url): bool {
    if ($uid <= 0 || $url === '') { return false; }
    static $cache = [];
    $path = strtok($url, '?');
    $ck   = $uid . '|' . $path;
    if (isset($cache[$ck])) { return $cache[$ck]; }

    require_once __DIR__ . '/role_features_helper.php';
    if (($ro = rf_role_only_page_module($path)) !== '') { return $cache[$ck] = (bool)rf_has_module_role($db, $uid, $ro); }

    $ok = false;
    try {
        $st = $db->prepare("SELECT page_id, group_id FROM system_module_pages
                            WHERE (page_url IS NOT NULL AND page_url<>'' AND ? LIKE CONCAT('%', page_url))
                               OR (page_url_readonly IS NOT NULL AND page_url_readonly<>'' AND ? LIKE CONCAT('%', page_url_readonly))
                            LIMIT 1");
        $st->execute([$path, $path]);
        $pg = $st->fetch(PDO::FETCH_ASSOC);
        if ($pg) {
            $st = $db->prepare("SELECT 1 FROM user_module_permissions WHERE user_id=? AND scope='page' AND module_code=? LIMIT 1");
            $st->execute([$uid, $pg['page_id']]);
            $ok = (bool)$st->fetchColumn();
            if (!$ok && !empty($pg['group_id'])) {
                $st = $db->prepare("SELECT module_code FROM system_modules WHERE group_id=? LIMIT 1");
                $st->execute([$pg['group_id']]);
                $gCode = (string)$st->fetchColumn();
                if ($gCode !== '') {
                    $st = $db->prepare("SELECT 1 FROM user_module_permissions WHERE user_id=? AND scope='group' AND module_code=? LIMIT 1");
                    $st->execute([$uid, $gCode]);
                    $ok = (bool)$st->fetchColumn();
                    if (!$ok && function_exists('rf_has_module_role')) { $ok = (bool)rf_has_module_role($db, $uid, $gCode); }
                }
            }
        }
    } catch (Throwable $e) { error_log('asdoc_page_can_open: ' . $e->getMessage()); }
    return $cache[$ck] = $ok;
}

}
