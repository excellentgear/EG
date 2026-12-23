<?php
if (!defined('RF_PR_JOIN_COND')) define('RF_PR_JOIN_COND', '((pr.position_id = m.position_id AND (pr.department_id = 0 OR pr.department_id = m.department_id)) OR (pr.position_id = 0 AND pr.department_id = m.department_id))');   // 部門＋職稱／部門全員(position_id=0) 的 JOIN 條件（唯一定義，見 role_features_helper.php）
/**
 * 申請採購 —— 共用函式庫
 *
 * 模型（2026-07-29 定案，使用者拍板）：
 *   採購品主檔三層：類別(stock_item_categories) → 品項(purchase_item) → 規格變體(purchase_spec)
 *     ‧ 規格變體才是真正的「採購料號」(spec_code)，庫存以它計數
 *     ‧ 同一個「鑽頭」只建一次品項，多個尺寸＝多個規格變體，不必重複建品項
 *     ‧ 規格屬性(purchase_attr)掛在「類別」上（如刀具＝直徑/長度/材質/刃數），
 *       新增規格時是填欄位而非自由打字 → 命名一致、可依屬性篩選
 *     ‧ 標籤(purchase_tag)跨類別自由標記，可篩選
 *   流程：申請(金額可留白) → 採購詢價填實際金額 → 依實際總額判定簽核層級 → 核准 → 下單
 *         → 到貨(每筆三選一：入庫待領/直接交付請購人/不列管) → 記帳(發票、付款) → 結案
 *   簽核門檻：system_settings purchase_appr_l1(預設5000) / purchase_appr_l2(預設30000)
 *         總額 ≤ L1 免簽；L1<x≤L2 部門主管一層；>L2 主管＋高階核准兩層
 *   簽核紀錄沿用共用 approval_record（module='purchase'，level='L1'/'L2'）
 *   代理人一律走 delegate_lib（禁自寫代理 SQL，見 ai-rules/11）
 *   庫存共用既有 stock_items / stock_transactions（不另建一套），
 *     以 stock_items.purchase_spec_id 區分採購品，d_setting_id 區分客戶產品
 *   附件只存檔名，路徑現場組（鐵律5 / ai-rules/07），temp/active 暫存狀態機
 */

if (!defined('PURCHASE_LIB_LOADED')) {
define('PURCHASE_LIB_LOADED', 1);

require_once __DIR__ . '/approval_lib.php';
require_once __DIR__ . '/delegate_lib.php';
require_once __DIR__ . '/unit_supervisor_lib.php';
require_once __DIR__ . '/org_role_lib.php';

/** 稅別 */
define('PURCHASE_TAX_TYPES', ['taxable' => '應稅5%', 'free' => '免稅', 'zero' => '零稅率']);
/** 到貨處理方式 */
define('PURCHASE_RECEIVE_MODES', ['stock' => '入庫待領', 'direct' => '直接交付請購人', 'expense' => '不列管(費用)',
    // 買的是服務不是實物（定期保養、維修、校驗）：沒有東西要入庫或交付，只記「完成了」
    'service' => '服務完成（保養／維修）']);
/** 用途歸屬類別（申請人只需選這個，成本才歸得了戶）
 *  前三種要綁 ID：ORDER→order_track.Order_id、BOM→bom.bom、PART→d_setting.d_id
 *  後三種不綁單據：常備補貨／設備維修／其他，屬間接費用 */
define('PURCHASE_PURPOSE_TYPES', [
    'ORDER' => '客戶訂單',
    'BOM'   => '製令 BOM',
    'PART'  => '料號',
    'STOCK' => '常備品補貨',
    'EQUIP_MAINT' => '設備維修保養',
    'TOOLING' => '治工具',
    'VEHICLE' => '公司車輛',
    'OTHER' => '其他',
]);
/** 本模組的功能碼（角色可自訂名稱＋自己勾要哪些功能，存 role_features）
 *  group：view＝可視內容（看得到什麼）／op＝可操作（能做什麼）
 *  注意：權限仍「由上而下包含」（勾了採購作業就自動含到貨入庫、申請、檢閱），
 *  所以只勾最上層那一個就夠，不必逐個勾。 */
define('PURCHASE_FEATURES', [
    ['code' => 'purchase_view',        'group' => 'view', 'label' => '檢閱全部單據與統計（沒勾就只看得到自己的單）'],
    ['code' => 'purchase_view_amount', 'group' => 'view', 'label' => '看得到金額（單價、小計、總額、統計卡）'],
    ['code' => 'purchase_view_vendor', 'group' => 'view', 'label' => '看得到廠商與發票／付款資訊'],
    ['code' => 'purchase_apply',       'group' => 'op',   'label' => '提出／修改自己的申請單、上傳附件'],
    ['code' => 'purchase_proxy_apply', 'group' => 'op',   'label' => '替別的使用者補單（可更改申請人，單據上會註記是誰補單）'],
    ['code' => 'purchase_form_full',   'group' => 'op',   'label' => '使用採購版申請單（找採購品、標題、預估單價、到貨處理、附件分類）'],
    ['code' => 'purchase_receive',     'group' => 'op',   'label' => '登錄到貨（入庫待領／直接交付／不列管）'],
    ['code' => 'purchase_buy',         'group' => 'op',   'label' => '詢價填金額、下單、發票付款、結案、維護採購品主檔'],
    ['code' => 'purchase_approve_top', 'group' => 'op',   'label' => '高階核准（金額超過第二層門檻時的第二關簽核人）'],
    ['code' => 'purchase_maint_manage',   'group' => 'op', 'label' => '維護保養類別（新增、停用：定期保養、維修…）'],
    ['code' => 'purchase_vehicle_manage', 'group' => 'op', 'label' => '維護公司車輛清單（新增車牌、停用）'],
    ['code' => 'purchase_admin',       'group' => 'op',   'label' => '採購設定（標籤、規格屬性、簽核門檻、附件路徑）、刪除任何單據'],
]);

/** 預設角色一次建立時要附帶的功能碼（既有角色沿用原本行為，不改變任何人現有權限） */
define('PURCHASE_DEFAULT_ROLE_FEATURES', [
    'purchase_view'        => ['purchase_view', 'purchase_view_amount', 'purchase_view_vendor'],
    'purchase_apply'       => ['purchase_apply', 'purchase_view_amount'],
    'purchase_receive'     => ['purchase_receive', 'purchase_view_amount'],
    'purchase_buy'         => ['purchase_buy', 'purchase_view', 'purchase_view_amount', 'purchase_view_vendor'],
    'purchase_admin'       => ['purchase_admin', 'purchase_view', 'purchase_view_amount', 'purchase_view_vendor'],
    'purchase_approve_top' => ['purchase_approve_top', 'purchase_view_amount', 'purchase_view_vendor'],
    'purchase_form_full'   => ['purchase_form_full'],
]);

/** 單據狀態 */
define('PURCHASE_STATUS', [
    'pending_sup' => '待主管簽核',
    'pending_top' => '待最高主管簽核',
    'submitted' => '已簽核(待詢價)',
    'quoting'   => '詢價中',
    'quoted'    => '詢價待最高主管簽核',
    'approved'  => '已詢價(待下單)',
    'ordered'   => '待到貨',
    'partial'   => '部分到貨',
    'received'  => '已到貨',
    'closed'    => '已結案',
    'rejected'  => '已駁回',
    'canceled'  => '已取消',
]);

/* ============================================================
 * Schema
 * ============================================================ */
function purchase_ensure_schema(PDO $db): void
{
    // ── 採購品主檔：標籤 ──
    $db->exec("CREATE TABLE IF NOT EXISTS purchase_tag (
        tag_id INT AUTO_INCREMENT PRIMARY KEY,
        tag_name VARCHAR(40) NOT NULL,
        color VARCHAR(10) NULL COMMENT '暖色系色碼',
        sort_order INT NOT NULL DEFAULT 0,
        is_active TINYINT NOT NULL DEFAULT 1,
        UNIQUE KEY uq_tag (tag_name)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='採購品標籤(跨類別，可篩選)'");

    // ── 採購品主檔：規格屬性定義（掛在類別上）──
    $db->exec("CREATE TABLE IF NOT EXISTS purchase_attr (
        attr_id INT AUTO_INCREMENT PRIMARY KEY,
        category_id INT NOT NULL COMMENT '對應 stock_item_categories.category_id',
        attr_name VARCHAR(40) NOT NULL COMMENT '屬性名稱，如 直徑/長度/材質',
        attr_type VARCHAR(10) NOT NULL DEFAULT 'text' COMMENT 'text=文字 number=數值 select=下拉',
        attr_options VARCHAR(500) NULL COMMENT 'select 用，逗號分隔選項',
        attr_unit VARCHAR(20) NULL COMMENT '單位提示，如 mm',
        sort_order INT NOT NULL DEFAULT 0,
        is_active TINYINT NOT NULL DEFAULT 1,
        KEY idx_cat (category_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='採購品規格屬性定義(依類別)'");

    // ── 採購品主檔：品項 ──
    $db->exec("CREATE TABLE IF NOT EXISTS purchase_item (
        item_id INT AUTO_INCREMENT PRIMARY KEY,
        item_code VARCHAR(30) NOT NULL COMMENT '品項編碼(類別碼-流水)，自動產生',
        category_id INT NOT NULL COMMENT 'stock_item_categories.category_id',
        item_name VARCHAR(100) NOT NULL COMMENT '品項名稱，如 鑽頭',
        default_unit_id INT NULL COMMENT 'stock_units.unit_id',
        default_vendor_id VARCHAR(11) NULL COMMENT 'maker_list.maker_id_no',
        default_vendor_name VARCHAR(120) NULL,
        note VARCHAR(300) NULL,
        is_active TINYINT NOT NULL DEFAULT 1,
        Created_By INT NULL, Created_At TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        Modified_By INT NULL, Modified_At TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_code (item_code),
        KEY idx_cat (category_id),
        KEY idx_name (item_name)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='採購品品項(鑽頭、手套…)'");

    $db->exec("CREATE TABLE IF NOT EXISTS purchase_item_tag (
        item_id INT NOT NULL, tag_id INT NOT NULL,
        PRIMARY KEY (item_id, tag_id), KEY idx_tag (tag_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='採購品項↔標籤'");

    // ── 採購品主檔：規格變體（＝實際採購料號）──
    $db->exec("CREATE TABLE IF NOT EXISTS purchase_spec (
        spec_id INT AUTO_INCREMENT PRIMARY KEY,
        item_id INT NOT NULL,
        spec_code VARCHAR(40) NOT NULL COMMENT '採購料號(品項碼-兩位流水)',
        spec_text VARCHAR(150) NOT NULL DEFAULT '' COMMENT '規格顯示字串(由屬性值組出，可手改)',
        attr_json TEXT NULL COMMENT '屬性值 {attr_id:值}',
        unit_id INT NULL,
        location_id INT NULL COMMENT '預設儲位 stock_locations.location_id',
        safety_qty DECIMAL(15,4) NULL COMMENT '安全存量(低於此值提醒)',
        last_price DECIMAL(12,4) NULL COMMENT '最近採購單價',
        last_vendor_id VARCHAR(11) NULL, last_vendor_name VARCHAR(120) NULL,
        last_buy_date DATE NULL,
        is_active TINYINT NOT NULL DEFAULT 1,
        Created_By INT NULL, Created_At TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        Modified_By INT NULL, Modified_At TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_spec_code (spec_code),
        KEY idx_item (item_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='採購品規格變體(=採購料號，庫存以此計數)'");

    $db->exec("CREATE TABLE IF NOT EXISTS purchase_group (
        group_id INT AUTO_INCREMENT PRIMARY KEY,
        parent_id INT NOT NULL DEFAULT 0 COMMENT '0=大類；其餘=所屬大類的 group_id（小類）',
        group_name VARCHAR(40) NOT NULL,
        sort_order INT NOT NULL DEFAULT 0,
        is_active TINYINT NOT NULL DEFAULT 1,
        UNIQUE KEY uq_grp (parent_id, group_name)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='採購品大類／小類(可不設定，與庫存類別、標籤是三件事)'");

    purchase_ensure_brand_vendor_schema($db);

    // ── 申請單 ──
    $db->exec("CREATE TABLE IF NOT EXISTS purchase_request (
        req_id INT AUTO_INCREMENT PRIMARY KEY,
        req_no VARCHAR(30) NOT NULL COMMENT '單號 PR-YYYYMMDD-###(建立後不可改，附件子資料夾依此)',
        title VARCHAR(120) NULL,
        dept_id INT NULL, dept_name VARCHAR(60) NULL,
        requester_id INT NULL, requester_name VARCHAR(60) NULL,
        need_date DATE NULL COMMENT '希望到貨日',
        reason VARCHAR(500) NULL COMMENT '申請事由',
        status VARCHAR(20) NOT NULL DEFAULT 'submitted',
        vendor_id VARCHAR(11) NULL, vendor_name VARCHAR(120) NULL,
        tax_type VARCHAR(10) NOT NULL DEFAULT 'taxable',
        subtotal DECIMAL(14,2) NOT NULL DEFAULT 0 COMMENT '未稅小計',
        tax_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
        grand_total DECIMAL(14,2) NOT NULL DEFAULT 0 COMMENT '含稅總額(簽核判定依據)',
        need_levels TINYINT NOT NULL DEFAULT 0 COMMENT '需簽核層數 0/1/2',
        level_done TINYINT NOT NULL DEFAULT 0 COMMENT '已完成層數',
        buyer_id INT NULL, buyer_name VARCHAR(60) NULL, quoted_at DATETIME NULL,
        approved_at DATETIME NULL, ordered_at DATETIME NULL, expected_date DATE NULL,
        invoice_no VARCHAR(40) NULL, invoice_date DATE NULL,
        pay_status VARCHAR(10) NOT NULL DEFAULT 'unpaid' COMMENT 'unpaid/paid',
        pay_date DATE NULL, pay_method VARCHAR(40) NULL,
        reject_reason VARCHAR(300) NULL,
        closed_at DATETIME NULL,
        is_active TINYINT NOT NULL DEFAULT 1,
        deleted_by INT NULL, deleted_at DATETIME NULL, delete_reason VARCHAR(300) NULL,
        Created_By INT NULL, Created_At TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        Modified_By INT NULL, Modified_At TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_req_no (req_no),
        KEY idx_status (status), KEY idx_requester (requester_id), KEY idx_created (Created_At)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='採購申請單(單頭：帳與簽核)'");

    // 詢價紀錄：一張申請單可向多家廠商詢價（每家一筆），詢完才一次「詢價送簽」給最高主管，由主管挑採用哪一家下訂
    $db->exec("CREATE TABLE IF NOT EXISTS purchase_quote (
        quote_id INT AUTO_INCREMENT PRIMARY KEY,
        req_id INT NOT NULL,
        vendor_id VARCHAR(11) NULL, vendor_name VARCHAR(120) NULL,
        tax_type VARCHAR(10) NOT NULL DEFAULT 'taxable',
        pay_method VARCHAR(40) NULL, invoice_method VARCHAR(40) NULL,
        deposit_amount DECIMAL(14,2) NULL, quote_valid_until DATE NULL, expected_date DATE NULL,
        quote_note VARCHAR(500) NULL,
        subtotal DECIMAL(14,2) NOT NULL DEFAULT 0, tax_amount DECIMAL(14,2) NOT NULL DEFAULT 0, grand_total DECIMAL(14,2) NOT NULL DEFAULT 0,
        buyer_id INT NULL, buyer_name VARCHAR(60) NULL,
        Created_At TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        Modified_At TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_req (req_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='採購詢價紀錄（單頭：一家廠商一筆）'");
    $db->exec("CREATE TABLE IF NOT EXISTS purchase_quote_item (
        qi_id INT AUTO_INCREMENT PRIMARY KEY,
        quote_id INT NOT NULL, pr_item_id INT NOT NULL,
        unit_price DECIMAL(12,4) NOT NULL DEFAULT 0, buy_qty DECIMAL(15,4) NULL,
        buy_item_name VARCHAR(120) NULL, buy_spec_text VARCHAR(150) NULL, buy_remark VARCHAR(300) NULL,
        receive_mode VARCHAR(12) NULL, location_id INT NULL,
        amount DECIMAL(14,2) NOT NULL DEFAULT 0,
        adopted TINYINT NOT NULL DEFAULT 0 COMMENT '1=最高主管採用此家報價',
        KEY idx_quote (quote_id), KEY idx_item (pr_item_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='採購詢價紀錄（明細：某廠商對某品項的報價）'");
    if (!$db->query("SHOW COLUMNS FROM purchase_attachment LIKE 'quote_id'")->fetch()) {
        try { $db->exec("ALTER TABLE purchase_attachment ADD COLUMN quote_id INT NULL COMMENT '屬於哪一筆詢價（NULL＝單據附件）'"); }
        catch (Throwable $e) { error_log('purchase ALTER purchase_attachment.quote_id: ' . $e->getMessage()); }
    }

    // 簽核人針對單一品項寫的備註（整張單據的意見記在 approval_record.note）
    $db->exec("CREATE TABLE IF NOT EXISTS purchase_sign_note (
        note_id INT AUTO_INCREMENT PRIMARY KEY,
        req_id INT NOT NULL, pr_item_id INT NOT NULL,
        level_key VARCHAR(8) NULL COMMENT 'S1/S2/L1…簽核關卡',
        user_id INT NULL, user_name VARCHAR(60) NULL,
        note VARCHAR(500) NOT NULL,
        Created_At TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_req (req_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='採購單簽核人逐項備註'");

    // 使用部門（可複選）：pr_item_id 為 NULL＝整張單的使用部門，有值＝該品項自己的使用部門
    $db->exec("CREATE TABLE IF NOT EXISTS purchase_use_dept (
        id INT AUTO_INCREMENT PRIMARY KEY,
        req_id INT NOT NULL, pr_item_id INT NULL, dept_id INT NOT NULL,
        KEY idx_req (req_id), KEY idx_dept (dept_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='採購申請的使用部門'");

    $db->exec("CREATE TABLE IF NOT EXISTS purchase_request_item (
        pr_item_id INT AUTO_INCREMENT PRIMARY KEY,
        req_id INT NOT NULL,
        spec_id INT NULL COMMENT 'purchase_spec.spec_id；NULL=自由輸入未建檔',
        item_name VARCHAR(120) NOT NULL DEFAULT '' COMMENT '品名快照',
        spec_text VARCHAR(150) NULL COMMENT '規格快照',
        category_id INT NULL, unit_id INT NULL,
        qty_requested DECIMAL(15,4) NOT NULL DEFAULT 1,
        qty_received DECIMAL(15,4) NOT NULL DEFAULT 0,
        est_price DECIMAL(12,4) NULL COMMENT '申請人預估單價(選填，可留白)',
        unit_price DECIMAL(12,4) NULL COMMENT '採購詢價後實際單價',
        amount DECIMAL(14,2) NULL COMMENT '未稅小計 = 數量×單價',
        receive_mode VARCHAR(10) NOT NULL DEFAULT 'stock',
        location_id INT NULL COMMENT '入庫儲位',
        stock_item_id INT NULL COMMENT '實際入庫的 stock_items',
        remark VARCHAR(300) NULL,
        is_urgent TINYINT NOT NULL DEFAULT 0,
        sort_order INT NOT NULL DEFAULT 0,
        Created_At TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_req (req_id), KEY idx_spec (spec_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='採購申請單明細'");

    $db->exec("CREATE TABLE IF NOT EXISTS purchase_receipt (
        rcpt_id INT AUTO_INCREMENT PRIMARY KEY,
        req_id INT NOT NULL, pr_item_id INT NOT NULL,
        rcpt_date DATE NOT NULL,
        qty DECIMAL(15,4) NOT NULL DEFAULT 0,
        receive_mode VARCHAR(10) NOT NULL DEFAULT 'stock',
        location_id INT NULL, stock_item_id INT NULL,
        txn_in_id INT NULL COMMENT 'stock_transactions 入庫列',
        txn_out_id INT NULL COMMENT '直接交付時的出庫列',
        receiver_id INT NULL, receiver_name VARCHAR(60) NULL COMMENT '直接交付的領用人',
        remark VARCHAR(300) NULL,
        Created_By INT NULL, Created_At TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_req (req_id), KEY idx_item (pr_item_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='採購到貨紀錄(一筆明細可多次到貨)'");

    // ── 附件（只存檔名；temp/active 暫存狀態機）──
    $db->exec("CREATE TABLE IF NOT EXISTS purchase_attachment (
        att_id INT AUTO_INCREMENT PRIMARY KEY,
        req_id INT NOT NULL DEFAULT 0,
        user_id INT NULL COMMENT '上傳者(temp 列以此判定擁有者)',
        att_type VARCHAR(12) NOT NULL DEFAULT 'other' COMMENT 'quote=估價單 invoice=發票 receipt=收據 other',
        file_name VARCHAR(190) NOT NULL COMMENT '實際存檔檔名(不存路徑)',
        original_name VARCHAR(190) NULL,
        file_size INT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'active' COMMENT 'temp=未存檔暫存 active=正式',
        expire_at DATETIME NULL,
        Created_At TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_req (req_id), KEY idx_status (status)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='採購單附件(估價單/發票/收據)'");

    // ── 公司車輛主檔＋用途綁定欄位（用途選「公司車輛」時綁 vehicle_id）──
    $db->exec("CREATE TABLE IF NOT EXISTS purchase_vehicle (
        vehicle_id INT AUTO_INCREMENT PRIMARY KEY,
        plate_no VARCHAR(20) NOT NULL COMMENT '車牌',
        vehicle_name VARCHAR(60) NULL COMMENT '車型／稱呼',
        fuel_card_no VARCHAR(40) NULL COMMENT '車隊卡號(選填)',
        keeper_name VARCHAR(40) NULL COMMENT '保管人(選填)',
        is_active TINYINT NOT NULL DEFAULT 1,
        Created_At TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uk_plate (plate_no)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='採購用：公司車輛主檔'");
    $db->exec("CREATE TABLE IF NOT EXISTS purchase_maint_type (
        maint_id INT AUTO_INCREMENT PRIMARY KEY,
        maint_name VARCHAR(40) NOT NULL COMMENT '保養類別（定期保養／維修…）',
        scope VARCHAR(10) NOT NULL DEFAULT 'both' COMMENT 'both／equip(設備)／vehicle(車輛)',
        sort_order INT NOT NULL DEFAULT 0,
        is_active TINYINT NOT NULL DEFAULT 1,
        simple_form TINYINT NOT NULL DEFAULT 0 COMMENT '1=簡易申請：選了就不用填品項與希望到貨日（例：定期保養）',
        UNIQUE KEY uk_name (maint_name)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='採購用：設備／車輛保養類別（管理員可增減）'");
    if ((int)$db->query("SELECT COUNT(*) FROM purchase_maint_type")->fetchColumn() === 0) {
        $seed = $db->prepare("INSERT INTO purchase_maint_type (maint_name, scope, sort_order, simple_form) VALUES (?,?,?,IF(?='定期保養',1,0))");
        foreach ([['定期保養', 'both'], ['維修', 'both'], ['零件更換', 'both'], ['校驗／檢測', 'equip'], ['加油', 'vehicle']] as $i => $sd) {
            $seed->execute([$sd[0], $sd[1], $i + 1, $sd[0]]);
        }
    }
    if (!$db->query("SHOW COLUMNS FROM purchase_maint_type LIKE 'simple_form'")->fetch()) {
        try {
            $db->exec("ALTER TABLE purchase_maint_type ADD COLUMN simple_form TINYINT NOT NULL DEFAULT 0 COMMENT '1=簡易申請：選了就不用填品項與希望到貨日'");
            $db->exec("UPDATE purchase_maint_type SET simple_form=1 WHERE maint_name='定期保養'");
        } catch (Throwable $e) { error_log('purchase ALTER maint simple_form: ' . $e->getMessage()); }
    }
    // ── 用途類別主檔（管理員在採購品主檔「用途設定」維護；原本寫死在 PURCHASE_PURPOSE_TYPES）──
    $db->exec("CREATE TABLE IF NOT EXISTS purchase_purpose_type (
        code VARCHAR(20) NOT NULL PRIMARY KEY COMMENT '用途代碼（單據上存的是這個，建立後不可改）',
        name VARCHAR(40) NOT NULL COMMENT '顯示名稱',
        bind_kind VARCHAR(10) NOT NULL DEFAULT 'none' COMMENT '綁定資料：none／order／bom／part／vehicle／equip',
        note_mode TINYINT NOT NULL DEFAULT 0 COMMENT '說明欄：0=不顯示 1=選填 2=必填',
        sort_order INT NOT NULL DEFAULT 0,
        is_active TINYINT NOT NULL DEFAULT 1,
        is_builtin TINYINT NOT NULL DEFAULT 0 COMMENT '1=系統預設八種',
        Created_At TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uk_name (name)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='採購用：用途類別（管理員可增修停用；已被單據使用者不可刪除）'");
    if ((int)$db->query("SELECT COUNT(*) FROM purchase_purpose_type")->fetchColumn() === 0) {
        $seed = $db->prepare("INSERT INTO purchase_purpose_type (code, name, bind_kind, note_mode, sort_order, is_builtin) VALUES (?,?,?,?,?,1)");
        $bk = ['ORDER' => ['order', 0], 'BOM' => ['bom', 0], 'PART' => ['part', 0], 'STOCK' => ['none', 1],
               'EQUIP_MAINT' => ['equip', 0], 'TOOLING' => ['none', 1], 'VEHICLE' => ['vehicle', 0], 'OTHER' => ['none', 2]];
        $i = 0;
        foreach (PURCHASE_PURPOSE_TYPES as $code => $nm) { $i++; $seed->execute([$code, $nm, $bk[$code][0], $bk[$code][1], $i]); }
    }

    // 採購品項可改用「用途類別」歸類（與庫存類別二選一，只供採購這邊查詢用，不是建立料號）
    if (!$db->query("SHOW COLUMNS FROM purchase_item LIKE 'purpose_type'")->fetch()) {
        try { $db->exec("ALTER TABLE purchase_item ADD COLUMN purpose_type VARCHAR(20) NULL COMMENT '歸在哪個用途類別（與庫存類別二選一，僅採購查詢用）'"); }
        catch (Throwable $e) { error_log('purchase ALTER purchase_item.purpose_type: ' . $e->getMessage()); }
    }
    // 申請日期（可補填過去日期＝補單）。舊單一次性以建立日回填
    if (!$db->query("SHOW COLUMNS FROM purchase_request LIKE 'apply_date'")->fetch()) {
        try {
            $db->exec("ALTER TABLE purchase_request ADD COLUMN apply_date DATE NULL COMMENT '申請日期（早於建立日＝補單）'");
            $db->exec("UPDATE purchase_request SET apply_date=DATE(Created_At) WHERE apply_date IS NULL");
        } catch (Throwable $e) { error_log('purchase ALTER apply_date: ' . $e->getMessage()); }
    }
    foreach ([
        'purchase_request'      => ['purpose_vehicle_id INT NULL', 'purpose_equip_kind VARCHAR(10) NULL', 'purpose_equip_id INT NULL',
                                    'purpose_maint_id INT NULL', 'vehicle_mileage INT NULL', 'vehicle_mileage_date DATE NULL',
                                    'designated_vendor_id VARCHAR(11) NULL', 'designated_vendor_name VARCHAR(120) NULL',
                                    "skip_quote TINYINT NOT NULL DEFAULT 0 COMMENT '1=免詢價直接核價'",
                                    "total_adjust DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '含稅總額調整（廠商四捨五入／無條件捨去的差額）'",
                                    "order_date DATE NULL COMMENT '下訂日期'",
                                    "no_doc TINYINT NOT NULL DEFAULT 0 COMMENT '1=無申請單據的補登進貨單（ERP對帳單匯入）'",
                                    "proxy_by_id INT NULL COMMENT '補單人（代申請人填單者）'", 'proxy_by_name VARCHAR(60) NULL',
                                    "split_from_req_id INT NULL COMMENT '由哪張申請單拆出（詢價時只報部分品項，其餘拆成新單換廠商）'",
                                    "deposit_amount DECIMAL(14,2) NULL COMMENT '訂金（採購填）'",
                                    "invoice_method VARCHAR(40) NULL COMMENT '發票方式（隨貨附發票…，選項由管理員設定）'",
                                    "quote_note VARCHAR(500) NULL COMMENT '本張詢價單備註'",
                                    "quote_valid_until DATE NULL COMMENT '報價單有效期限（採購填，非必填）'",
                                    "pre_reject TINYINT NOT NULL DEFAULT 0 COMMENT '1=申請後的主管簽核被駁回（申請人可修改重送）'",
                                    "top_waived_by INT NULL COMMENT '設定免最高主管簽核者'", 'top_waived_name VARCHAR(60) NULL',
                                    'top_waived_at DATETIME NULL'],
        'stock_items'           => ["source VARCHAR(20) NULL COMMENT 'purchase=採購進貨'"],
        'stock_item_categories' => ["party_label VARCHAR(10) NOT NULL DEFAULT '客戶' COMMENT '列表「客戶」欄顯示名稱：客戶／廠商'"],
        'purchase_request_item' => ['purpose_vehicle_id INT NULL', 'purpose_equip_kind VARCHAR(10) NULL', 'purpose_equip_id INT NULL',
                                    'purpose_maint_id INT NULL', 'designated_vendor_id VARCHAR(11) NULL',
                                    'designated_vendor_name VARCHAR(120) NULL',
                                    "added_at_receive TINYINT NOT NULL DEFAULT 0 COMMENT '1=到貨時才新增的細項（保養／維修明細）'",
                                    "stock_category_id INT NULL COMMENT '到貨入庫時選的庫存品項種類（沒有採購料號時用）'"],
        'purchase_item'         => ["group_id INT NULL COMMENT '大類／小類(purchase_group.group_id)，可不設定'"],
        'purchase_receipt'      => ['vendor_id VARCHAR(11) NULL', 'vendor_name VARCHAR(120) NULL', 'erp_rcpt_no VARCHAR(20) NULL'],
    ] as $vt => $cols) {
        foreach ($cols as $def) {
            $cn = explode(' ', $def)[0];
            if ($db->query("SHOW COLUMNS FROM $vt LIKE '$cn'")->fetch()) continue;
            try { $db->exec("ALTER TABLE $vt ADD COLUMN $def"); }
            catch (Throwable $e) { error_log('purchase ALTER ' . $vt . '.' . $cn . ': ' . $e->getMessage()); }
        }
    }

    // 用途代碼變長了（EQUIP_MAINT 11 字），舊欄位是 VARCHAR(10) 放不下
    foreach (['purchase_request', 'purchase_request_item'] as $vt) {
        $ct = $db->query("SHOW COLUMNS FROM $vt LIKE 'purpose_type'")->fetch(PDO::FETCH_ASSOC);
        if ($ct && preg_match('/varchar\((\d+)\)/i', (string)$ct['Type'], $m) && (int)$m[1] < 20) {
            try { $db->exec("ALTER TABLE $vt MODIFY COLUMN purpose_type VARCHAR(20) NULL"); }
            catch (Throwable $e) { error_log('purchase ALTER ' . $vt . '.purpose_type: ' . $e->getMessage()); }
        }
    }

    // ── 庫存主表加欄位：區分採購品（與 d_setting_id 二擇一）──
    foreach ([
        "ALTER TABLE stock_items ADD COLUMN purchase_spec_id INT NULL COMMENT '採購品規格ID(purchase_spec.spec_id)；與 d_setting_id 二擇一'",
        "ALTER TABLE stock_items ADD INDEX idx_purchase_spec (purchase_spec_id)",
    ] as $sql) {
        try { $db->exec($sql); } catch (Throwable $e) { /* 已存在 */ }
    }

    // ── 角色 ──
    foreach ([
        ['purchase_apply',       '申請採購'],
        ['purchase_buy',         '採購作業'],
        ['purchase_receive',     '到貨入庫'],
        ['purchase_view',        '採購檢閱'],
        ['purchase_approve_top', '高階核准'],
        ['purchase_admin',       '採購管理員'],
        ['purchase_form_full',   '完整申請單'],   // 看得到採購版（進階）申請單，一般使用者用精簡版
    ] as $r) {
        $st = $db->prepare("SELECT role_id FROM roles WHERE role_code=? AND module='purchase' LIMIT 1");
        $st->execute([$r[0]]);
        $rid = (int)$st->fetchColumn();
        if (!$rid) {
            $db->prepare("INSERT INTO roles (role_code, role_name, module) VALUES (?,?,'purchase')")->execute([$r[0], $r[1]]);
            $rid = (int)$db->lastInsertId();
        }
        // 預設角色補上對應功能碼。只在該角色完全沒有功能碼時植入，
        // 否則管理員自己調過的勾選會被蓋掉（角色名稱與功能都可自訂，程式不該回頭覆寫）
        $st = $db->prepare("SELECT COUNT(*) FROM role_features WHERE role_id=?");
        $st->execute([$rid]);
        if ((int)$st->fetchColumn() === 0) {
            $ins = $db->prepare("INSERT IGNORE INTO role_features (role_id, feature_code) VALUES (?,?)");
            foreach (PURCHASE_DEFAULT_ROLE_FEATURES[$r[0]] ?? [$r[0]] as $fc) $ins->execute([$rid, $fc]);
        }
    }
}

/* ============================================================
 * 使用者 / 權限（roles module='purchase'）
 * ============================================================ */
function purchase_current_user(PDO $db): ?array
{
    $uname = $_SESSION['userName'] ?? '';
    if ($uname === '') return null;
    $st = $db->prepare("SELECT id, user_cname, user_status FROM user WHERE user_uname=?");
    $st->execute([$uname]);
    $u = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($u) {
        $d = $db->prepare("SELECT d.id, d.name FROM department d
                           JOIN user_department_position_map m ON m.department_id=d.id
                           WHERE m.user_id=? ORDER BY m.is_main DESC, d.id ASC LIMIT 1");
        $d->execute([(int)$u['id']]);
        $dep = $d->fetch(PDO::FETCH_ASSOC);
        $u['dept_id']   = $dep ? (int)$dep['id'] : null;
        $u['dept_name'] = $dep ? (string)$dep['name'] : '';
    }
    return $u;
}

function purchase_has_role(PDO $db, int $uid, array $codes): bool
{
    if (!$codes) return false;
    $in = implode(',', array_fill(0, count($codes), '?'));
    $st = $db->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.role_id=ur.role_id
                        WHERE ur.user_id=? AND r.module='purchase' AND r.role_code IN ($in) LIMIT 1");
    $st->execute(array_merge([$uid], $codes));
    if ($st->fetchColumn()) return true;
    $st = $db->prepare("SELECT 1 FROM user_department_position_map m
                        JOIN position_roles pr ON " . RF_PR_JOIN_COND . "
                        JOIN roles r ON r.role_id=pr.role_id
                        WHERE m.user_id=? AND r.module='purchase' AND r.role_code IN ($in) LIMIT 1");
    $st->execute(array_merge([$uid], $codes));
    return (bool)$st->fetchColumn();
}

/** 依角色代碼取得所有具該角色的 user id（含職務綁定） */
function purchase_role_users(PDO $db, string $code): array
{
    $out = [];
    try {
        $st = $db->prepare("SELECT ur.user_id FROM user_roles ur JOIN roles r ON r.role_id=ur.role_id
                            WHERE r.module='purchase' AND r.role_code=?");
        $st->execute([$code]);
        $out = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        $st = $db->prepare("SELECT DISTINCT m.user_id FROM user_department_position_map m
                            JOIN position_roles pr ON " . RF_PR_JOIN_COND . "
                            JOIN roles r ON r.role_id=pr.role_id
                            WHERE r.module='purchase' AND r.role_code=?");
        $st->execute([$code]);
        $out = array_merge($out, array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
    } catch (Throwable $e) {}
    return array_values(array_unique(array_filter($out)));
}

/**
 * 權限判定：以「角色勾選的功能碼」(role_features) 為主，
 * 並保留舊的 role_code 判斷當後援——這樣管理員把角色改名、或建了自己的角色，
 * 都不會影響判定；反之若某個角色還沒勾任何功能碼，也仍照舊有行為運作（不破壞既有功能）。
 * 權限一律「由上而下包含」：勾了採購作業就自動含到貨入庫→申請→檢閱。
 */
function purchase_perms(PDO $db, ?array $u): array
{
    $none = ['isAdmin'=>false,'canAdmin'=>false,'canBuy'=>false,'canReceive'=>false,
             'canView'=>false,'canApply'=>false,'canApproveTop'=>false,'canEnter'=>false,
             'canFormFull'=>false,'canViewAmount'=>false,'canViewVendor'=>false,
             'canMaint'=>false,'canVehicle'=>false,'canProxy'=>false];
    if (!$u) return $none;
    $uid = (int)$u['id'];
    $isAdmin = in_array((int)$u['user_status'], [9, 90], true);
    if (!$isAdmin) {
        $st = $db->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.role_id=ur.role_id
                            WHERE ur.user_id=? AND r.role_code='admin' AND r.is_system=1 LIMIT 1");
        $st->execute([$uid]);
        $isAdmin = (bool)$st->fetchColumn();
    }
    require_once __DIR__ . '/role_features_helper.php';
    $feat = rf_load_user_features_all($db, $uid);   // 個人指派 ∪ 職稱指派（功能碼）
    // 舊 role_code 後援也一次撈完，別在每個功能碼上各跑一次查詢（9 個碼會變 18 次來回）
    $codes = [];
    try {
        $st = $db->prepare("SELECT DISTINCT r.role_code FROM user_roles ur JOIN roles r ON r.role_id=ur.role_id
                            WHERE ur.user_id=? AND r.module='purchase'
                            UNION
                            SELECT DISTINCT r.role_code FROM user_department_position_map m
                            JOIN position_roles pr ON " . RF_PR_JOIN_COND . "
                            JOIN roles r ON r.role_id=pr.role_id
                            WHERE m.user_id=? AND r.module='purchase'");
        $st->execute([$uid, $uid]);
        $codes = $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
    } catch (Throwable $e) {}
    $has = function (string $code) use ($feat, $codes): bool {
        return rf_has_feature($feat, $code) || in_array($code, $codes, true);
    };

    $canAdmin    = $isAdmin    || $has('purchase_admin');
    $canBuy      = $canAdmin   || $has('purchase_buy');
    $canReceive  = $canBuy     || $has('purchase_receive');
    $canApply    = $canReceive || $has('purchase_apply');
    // canView＝「檢閱全部單據」，不可以由 canApply 推導出來——
    // 只有申請權的人本來就只該看得到自己的單（2026-07-30 修：原本兩者混用，一般申請人會看到全部單據）
    $canView     = $canBuy     || $has('purchase_view');
    $canApproveTop = $isAdmin  || $has('purchase_approve_top');
    // 全站組織角色綁定的「最高核准人員」本來就是最高主管簽核關的簽核人，不必另外指派採購角色就能進來簽
    if (!$canApproveTop) {
        try { $ta = eg_org_user($db, 'top_approver'); $canApproveTop = $ta && (int)$ta['id'] === $uid; } catch (Throwable $e) {}
    }
    // 能不能進這頁是另一件事：有任何一種採購角色就進得來
    $canEnter    = $canView || $canApply || $canApproveTop;
    // 申請單有兩種版型：一般使用者＝精簡版（只問買什麼、為了什麼）；採購版＝多了找採購品、
    // 標題、預估單價、到貨處理、附件分類。採購作業以上自動用採購版，其他人要另外勾這個功能。
    $canFormFull = $canBuy || $has('purchase_form_full');
    // 可視內容：沒勾就看不到金額／廠商（自己的單與輪到自己簽的單例外，見 API 的遮蔽邏輯）
    $canViewAmount = $canBuy || $has('purchase_view_amount');
    $canViewVendor = $canBuy || $has('purchase_view_vendor');
    return compact('isAdmin') + [
        'canAdmin'=>$canAdmin, 'canBuy'=>$canBuy, 'canReceive'=>$canReceive,
        'canView'=>$canView, 'canApply'=>$canApply, 'canApproveTop'=>$canApproveTop,
        'canEnter'=>$canEnter,
        'canFormFull'=>$canFormFull, 'canViewAmount'=>$canViewAmount, 'canViewVendor'=>$canViewVendor,
        // 保養類別／車輛清單的維護權：採購作業不再自動擁有，要在角色設定裡另外勾（管理員固定有）
        'canMaint'=>$canAdmin || $has('purchase_maint_manage'),
        'canVehicle'=>$canAdmin || $has('purchase_vehicle_manage'),
        // 替別人補單（可改申請人）：採購管理員固定有，其他人要在角色設定另外勾
        'canProxy'=>$canAdmin || $has('purchase_proxy_apply'),
    ];
}

/** 頁面標頭要顯示的角色名稱：直接列出使用者實際被指派的角色名（管理員可自訂名稱） */
function purchase_role_names(PDO $db, int $uid, array $p): string
{
    if ($p['isAdmin']) return '管理者';
    try {
        $st = $db->prepare("SELECT DISTINCT r.role_name FROM user_roles ur JOIN roles r ON r.role_id=ur.role_id
                            WHERE ur.user_id=? AND r.module='purchase'
                            UNION
                            SELECT DISTINCT r.role_name FROM user_department_position_map m
                            JOIN position_roles pr ON " . RF_PR_JOIN_COND . "
                            JOIN roles r ON r.role_id=pr.role_id
                            WHERE m.user_id=? AND r.module='purchase'");
        $st->execute([$uid, $uid]);
        $names = $st->fetchAll(PDO::FETCH_COLUMN);
        if ($names) return implode('、', $names);
    } catch (Throwable $e) {}
    return purchase_role_label($p);
}

function purchase_role_label(array $p): string
{
    if ($p['isAdmin'])     return '管理者';
    if ($p['canAdmin'])    return '採購管理員';
    if ($p['canBuy'])      return '採購作業';
    if ($p['canReceive'])  return '到貨入庫';
    if ($p['canApply'])    return '申請採購';
    if ($p['canView'])     return '採購檢閱';
    return '無權限';
}

/* ============================================================
 * 設定（system_settings）
 * ============================================================ */
function purchase_setting(PDO $db, string $key, string $default = ''): string
{
    try {
        $st = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key=? LIMIT 1");
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return ($v === false || $v === null || $v === '') ? $default : (string)$v;
    } catch (Throwable $e) { return $default; }
}

/** 這張採購單是否已進會計對帳並鎖帳（鎖帳後到貨與金額不可再改；要改請會計先解鎖該月對帳） */
function purchase_acc_locked(PDO $db, int $reqId): bool
{
    try {
        $st = $db->prepare("SELECT 1 FROM acc_recon_line l JOIN acc_recon_sheet s ON s.sheet_id=l.sheet_id
                            WHERE l.src_type='PURC' AND l.src_id=? AND s.status='confirmed' LIMIT 1");
        $st->execute([$reqId]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) { return false; }
}

/** 管理員開放給「到貨入庫」選的儲位 id（空陣列＝不限，所有儲位都可選） */
function purchase_recv_loc_ids(PDO $db): array
{
    $v = trim(purchase_setting($db, 'purchase_recv_loc_ids', ''));
    if ($v === '') return [];
    return array_values(array_unique(array_filter(array_map('intval', explode(',', $v)))));
}

function purchase_set_setting(PDO $db, string $key, string $val): void
{
    $st = $db->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?,?)
                        ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
    $st->execute([$key, $val]);
}

/** 指定廠商：只收主檔裡存在且沒停用的廠商，名稱一律由主檔重建（不採信前端送來的字串）。空字串回 null；查不到丟例外 */
function purchase_vendor_pick(PDO $db, string $id): ?array
{
    $id = trim($id);
    if ($id === '') return null;
    $st = $db->prepare("SELECT maker_id_no, maker_id FROM maker_list WHERE maker_id_no=? AND status <> 'X'");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) throw new RuntimeException('找不到指定的廠商（可能已停用），請重新搜尋並點選');
    return ['id' => (string)$r['maker_id_no'], 'name' => (string)$r['maker_id']];
}

/** 採購料號（規格）的庫存與儲位：回 [spec_id => ['qty'=>合計, 'locs'=>'A-01×3、B-02×2']]。沒有庫存紀錄的規格不在回傳裡 */
function purchase_spec_stock_map(PDO $db, array $specIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $specIds))));
    if (!$ids) return [];
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT si.purchase_spec_id sid, si.qty, COALESCE(NULLIF(l.location_code,''), NULLIF(si.storage_location,'')) loc
                        FROM stock_items si LEFT JOIN stock_locations l ON l.location_id = si.location_id
                        WHERE si.is_active=1 AND si.purchase_spec_id IN ($ph)");
    $st->execute($ids);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = (int)$r['sid'];
        $q = (float)$r['qty'];
        if (!isset($out[$k])) $out[$k] = ['qty' => 0.0, 'parts' => []];
        $out[$k]['qty'] += $q;
        if ($r['loc'] !== null && $r['loc'] !== '') {
            $out[$k]['parts'][$r['loc']] = ($out[$k]['parts'][$r['loc']] ?? 0) + $q;
        }
    }
    foreach ($out as $k => $v) {
        $t = [];
        foreach ($v['parts'] as $loc => $q) $t[] = $loc . '×' . rtrim(rtrim(number_format($q, 4, '.', ''), '0'), '.');
        $out[$k] = ['qty' => $v['qty'], 'locs' => implode('、', $t)];
    }
    return $out;
}

/** 設定為「自動簽核」的用途類別代碼（管理員在採購設定勾選）。只回傳目前仍有效的類別 */
function purchase_auto_approve_types(PDO $db): array
{
    $raw = purchase_setting($db, 'purchase_auto_approve_types', '');
    $out = [];
    foreach (explode(',', $raw) as $t) {
        $t = strtoupper(trim($t));
        if ($t !== '' && isset(purchase_purpose_rows($db)[$t])) $out[$t] = true;
    }
    return array_keys($out);
}

/* ── 用途類別主檔（purchase_purpose_type）── */
define('PURCHASE_BIND_KINDS', [
    'none'    => '不綁定任何資料',
    'order'   => '綁客戶訂單（挑訂單裡的料號列）',
    'bom'     => '綁製令 BOM',
    'part'    => '綁料號',
    'vehicle' => '綁公司車輛（並選保養類別）',
    'equip'   => '綁設備：機台／量具（並選保養類別）',
]);

/** 全部用途類別（含停用），key＝代碼。表不存在時退回內建八種，呼叫端不必特別處理 */
function purchase_purpose_rows(PDO $db, bool $fresh = false): array
{
    static $cache = null;
    if ($cache !== null && !$fresh) return $cache;
    $cache = [];
    try {
        foreach ($db->query("SELECT code, name, bind_kind, note_mode, sort_order, is_active, is_builtin
                             FROM purchase_purpose_type ORDER BY sort_order, code")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $cache[strtoupper($r['code'])] = $r;
        }
    } catch (Throwable $e) {
        $bk = ['ORDER' => 'order', 'BOM' => 'bom', 'PART' => 'part', 'EQUIP_MAINT' => 'equip', 'VEHICLE' => 'vehicle'];
        foreach (PURCHASE_PURPOSE_TYPES as $c => $n) {
            $cache[$c] = ['code' => $c, 'name' => $n, 'bind_kind' => $bk[$c] ?? 'none', 'note_mode' => $c === 'OTHER' ? 2 : 0,
                          'sort_order' => 0, 'is_active' => 1, 'is_builtin' => 1];
        }
    }
    return $cache;
}
/** 單頭／逐列挑選用：只含啟用中的，code => name */
function purchase_purpose_active_names(PDO $db): array
{
    $o = [];
    foreach (purchase_purpose_rows($db) as $c => $r) if ((int)$r['is_active'] === 1) $o[$c] = $r['name'];
    return $o;
}
/** 顯示名稱用：含停用（舊單據上的用途仍要看得到名稱） */
function purchase_purpose_all_names(PDO $db): array
{
    $o = [];
    foreach (purchase_purpose_rows($db) as $c => $r) $o[$c] = $r['name'];
    return $o;
}
/** 各用途被幾筆單據／品項使用，code => 筆數（任何一處有人用就不可刪除） */
function purchase_purpose_usage(PDO $db): array
{
    $o = [];
    foreach (['purchase_request', 'purchase_request_item', 'purchase_item'] as $t) {
        try {
            foreach ($db->query("SELECT purpose_type, COUNT(*) n FROM $t WHERE purpose_type IS NOT NULL AND purpose_type<>'' GROUP BY purpose_type")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $k = strtoupper((string)$r['purpose_type']);
                $o[$k] = ($o[$k] ?? 0) + (int)$r['n'];
            }
        } catch (Throwable $e) { /* 欄位尚未建立＝沒有人用 */ }
    }
    return $o;
}
/** 前端用的完整清單（設定畫面＋選擇器共用） */
function purchase_purpose_list_for_ui(PDO $db): array
{
    $use = purchase_purpose_usage($db);
    $out = [];
    foreach (purchase_purpose_rows($db, true) as $c => $r) {
        $out[] = ['code' => $c, 'name' => $r['name'], 'bind_kind' => $r['bind_kind'], 'note_mode' => (int)$r['note_mode'],
                  'is_active' => (int)$r['is_active'], 'is_builtin' => (int)$r['is_builtin'], 'use_cnt' => $use[$c] ?? 0];
    }
    return $out;
}

/** 這張單的用途（單頭＋各品項自己另設的）是否全部屬於自動簽核類別 */
function purchase_is_auto_purpose(PDO $db, array $req, int $reqId): bool
{
    $types = purchase_auto_approve_types($db);
    if (!$types) return false;
    $hdr = strtoupper((string)($req['purpose_type'] ?? ''));
    if ($hdr === '' || !in_array($hdr, $types, true)) return false;
    $st = $db->prepare("SELECT DISTINCT purpose_type FROM purchase_request_item
                        WHERE req_id=? AND purpose_type IS NOT NULL AND purpose_type<>''");
    $st->execute([$reqId]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $t) {
        if (!in_array(strtoupper((string)$t), $types, true)) return false;
    }
    return true;
}

/** 詢價單的下拉選項（付款方式／發票方式）：管理員在設定頁維護，一行一個；沒設定用預設值 */
function purchase_option_list(PDO $db, string $key, array $default, array $mustHave = []): array
{
    $raw = purchase_setting($db, $key, '');
    $out = [];
    foreach (preg_split('/\R/u', (string)$raw) as $l) { $l = trim($l); if ($l !== '' && !in_array($l, $out, true)) $out[] = $l; }
    if (!$out) $out = $default;
    foreach ($mustHave as $m) if (!in_array($m, $out, true)) $out[] = $m;
    return $out;
}
function purchase_pay_methods(PDO $db): array
{
    return purchase_option_list($db, 'purchase_pay_methods', ['匯款', '支票', '現金', '信用狀', '貨到付款'], ['現金']);
}
function purchase_invoice_methods(PDO $db): array
{
    return purchase_option_list($db, 'purchase_invoice_methods', ['隨貨附發票', '無發票'], ['無發票']);
}

/** 簽核金額門檻 [L1, L2] */
function purchase_thresholds(PDO $db): array
{
    $l1 = (float)purchase_setting($db, 'purchase_appr_l1', '5000');
    $l2 = (float)purchase_setting($db, 'purchase_appr_l2', '30000');
    if ($l2 < $l1) $l2 = $l1;
    return [$l1, $l2];
}

/** 依含稅總額算出需要幾層簽核（0=免簽） */
function purchase_need_levels(float $grandTotal, float $l1, float $l2): int
{
    if ($grandTotal <= $l1) return 0;
    if ($grandTotal <= $l2) return 1;
    return 2;
}

/* ============================================================
 * 品牌主檔 / 規格供應商（使用者 2026-07-30 定案）
 *   ‧ 品牌 ≠ 購買廠商：品牌是「誰做的」(Mitutoyo)，廠商是「跟誰買的」(maker_list)
 *   ‧ 品牌清單由**採購**維護，其他模組（例如量測儀器校驗的量具料號對應）只能選、不能建；
 *     但欄位允許手動輸入清單外的品牌（規格上存的是名稱字串，不綁 brand_id）
 *   ‧ 同一個採購料號的同規格可能跟多家買 → purchase_spec_vendor 一對多
 * 這段獨立成函式，讓不載入整包採購模組的頁面也能在動到這些資料前確保表存在。
 * ============================================================ */
function purchase_ensure_brand_vendor_schema(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS purchase_brand (
        brand_id INT AUTO_INCREMENT PRIMARY KEY,
        brand_name VARCHAR(60) NOT NULL COMMENT '品牌名稱(例 Mitutoyo)',
        note VARCHAR(200) NULL,
        is_active TINYINT NOT NULL DEFAULT 1,
        sort_order INT NOT NULL DEFAULT 0,
        Created_By INT NULL, Created_At TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_brand_name (brand_name)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='採購品牌主檔(清單由採購維護；品牌與購買廠商是兩件事)'");

    // vendor_name 存快照，不跟 utf8mb3 的 maker_list 做 join（避免定序衝突，見 ai-rules/00 陷阱表）
    $db->exec("CREATE TABLE IF NOT EXISTS purchase_spec_vendor (
        sv_id INT AUTO_INCREMENT PRIMARY KEY,
        spec_id INT NOT NULL COMMENT 'purchase_spec.spec_id',
        vendor_id VARCHAR(11) NOT NULL COMMENT 'maker_list.maker_id_no',
        vendor_name VARCHAR(120) NULL COMMENT '廠商顯示名稱(快照)',
        vendor_part_no VARCHAR(60) NULL COMMENT '廠商料號(對方品號，叫貨用)',
        ref_price DECIMAL(12,4) NULL COMMENT '參考單價',
        quote_date DATE NULL COMMENT '參考單價的報價日',
        is_primary TINYINT NOT NULL DEFAULT 0 COMMENT '主要供應商(同規格只留一家)',
        note VARCHAR(200) NULL,
        Created_By INT NULL, Created_At TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        Modified_By INT NULL, Modified_At TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_spec_vendor (spec_id, vendor_id),
        KEY idx_spec (spec_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='採購料號(規格)的供應商清單，同規格可多家'");

    // 規格加品牌欄（只加不改；既有資料 NULL＝未指定品牌，行為與加欄前相同）
    foreach ([
        "ALTER TABLE purchase_spec ADD COLUMN brand VARCHAR(60) NULL COMMENT '品牌(與購買廠商不同；清單見 purchase_brand)'",
        "ALTER TABLE purchase_spec ADD INDEX idx_brand (brand)",
    ] as $sql) {
        try { $db->exec($sql); } catch (Throwable $e) { /* 已存在 */ }
    }
}

/** 品牌清單（供下拉／datalist；表不存在時回空陣列，呼叫端不必特別處理） */
function purchase_brand_list(PDO $db, bool $activeOnly = true): array
{
    try {
        $sql = "SELECT brand_id, brand_name, note, is_active, sort_order FROM purchase_brand";
        if ($activeOnly) $sql .= " WHERE is_active=1";
        $sql .= " ORDER BY sort_order, brand_name";
        $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
    // 使用中規格數另外查，purchase_spec.brand 欄位還沒加的環境也不會整份清單掛掉
    $used = [];
    try {
        foreach ($db->query("SELECT brand, COUNT(*) c FROM purchase_spec
                             WHERE brand IS NOT NULL AND brand<>'' GROUP BY brand")->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $used[(string)$u['brand']] = (int)$u['c'];
        }
    } catch (Throwable $e) { /* 欄位尚未加 */ }
    foreach ($rows as &$r) {
        $r['brand_id'] = (int)$r['brand_id'];
        $r['is_active'] = (int)$r['is_active'];
        $r['sort_order'] = (int)$r['sort_order'];
        $r['use_cnt'] = $used[(string)$r['brand_name']] ?? 0;
    }
    return $rows;
}

/** 某規格的供應商清單（主要供應商排最前） */
function purchase_spec_vendors(PDO $db, int $specId): array
{
    if ($specId <= 0) return [];
    try {
        $st = $db->prepare("SELECT sv_id, spec_id, vendor_id, vendor_name, vendor_part_no,
                                   ref_price, quote_date, is_primary, note
                            FROM purchase_spec_vendor WHERE spec_id=?
                            ORDER BY is_primary DESC, vendor_name, sv_id");
        $st->execute([$specId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
    foreach ($rows as &$r) { $r['sv_id'] = (int)$r['sv_id']; $r['is_primary'] = (int)$r['is_primary']; }
    return $rows;
}

/** 一次取多個規格的供應商（列表用；回 [spec_id => [...]]） */
function purchase_spec_vendors_map(PDO $db, array $specIds): array
{
    $ids = array_values(array_filter(array_map('intval', $specIds)));
    if (!$ids) return [];
    $in = implode(',', $ids);
    try {
        $rows = $db->query("SELECT sv_id, spec_id, vendor_id, vendor_name, vendor_part_no,
                                   ref_price, quote_date, is_primary, note
                            FROM purchase_spec_vendor WHERE spec_id IN ($in)
                            ORDER BY is_primary DESC, vendor_name, sv_id")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
    $out = [];
    foreach ($rows as $r) {
        $r['sv_id'] = (int)$r['sv_id']; $r['is_primary'] = (int)$r['is_primary'];
        $out[(int)$r['spec_id']][] = $r;
    }
    return $out;
}

/**
 * 整批覆寫某規格的供應商清單（呼叫端負責權限與 transaction）
 * $vendors = [['vendor_id','vendor_name','vendor_part_no','ref_price','quote_date','is_primary','note'], ...]
 * 同一 vendor_id 只留一筆；is_primary 只會有一家（多勾時取第一家）。
 *
 * 注意：**本函式不建表**。purchase_ensure_brand_vendor_schema() 會跑 DDL，而 MySQL 的 DDL 會
 * 觸發隱含 commit——在交易中呼叫會把交易做掉，之後 commit() 直接噴「There is no active transaction」，
 * 而且前面的寫入已經無法 rollback。呼叫端請在 beginTransaction() **之前**自行確保 schema。
 */
function purchase_save_spec_vendors(PDO $db, int $specId, array $vendors, int $uid): int
{
    if ($specId <= 0) return 0;
    $db->prepare("DELETE FROM purchase_spec_vendor WHERE spec_id=?")->execute([$specId]);
    $ins = $db->prepare("INSERT INTO purchase_spec_vendor
        (spec_id, vendor_id, vendor_name, vendor_part_no, ref_price, quote_date, is_primary, note, Created_By, Modified_By)
        VALUES (?,?,?,?,?,?,?,?,?,?)");
    $seen = []; $primaryUsed = false; $n = 0;
    foreach ($vendors as $v) {
        $vid = trim((string)($v['vendor_id'] ?? ''));
        if ($vid === '' || isset($seen[$vid])) continue;
        $seen[$vid] = 1;
        $isPri = ((int)($v['is_primary'] ?? 0) === 1 && !$primaryUsed) ? 1 : 0;
        if ($isPri) $primaryUsed = true;
        $price = ($v['ref_price'] ?? '') === '' ? null : (float)$v['ref_price'];
        $qd    = trim((string)($v['quote_date'] ?? ''));
        $qd    = preg_match('/^\d{4}-\d{2}-\d{2}$/', $qd) ? $qd : null;
        $ins->execute([$specId, mb_substr($vid, 0, 11),
                       mb_substr(trim((string)($v['vendor_name'] ?? '')), 0, 120) ?: null,
                       mb_substr(trim((string)($v['vendor_part_no'] ?? '')), 0, 60) ?: null,
                       $price, $qd, $isPri,
                       mb_substr(trim((string)($v['note'] ?? '')), 0, 200) ?: null, $uid, $uid]);
        $n++;
    }
    return $n;
}

/* ============================================================
 * 編號
 * ============================================================ */
function purchase_next_req_no(PDO $db): string
{
    $today = date('Ymd');
    $st = $db->prepare("SELECT MAX(req_no) FROM purchase_request WHERE req_no LIKE ?");
    $st->execute(["PR-$today-%"]);
    $last = $st->fetchColumn();
    $seq  = $last ? ((int)substr((string)$last, -3) + 1) : 1;
    return sprintf('PR-%s-%03d', $today, $seq);
}

/**
 * 補登「無申請單據」的進貨單（ERP 對帳單的 II 單號、網頁查無時用）。
 * 做法：建一張 no_doc=1 的採購單（狀態直接＝已到貨），每個 ERP 明細一筆品項＋一筆到貨（service＝不入庫、不動庫存），
 * 到貨紀錄帶 ERP 進貨單號，所以之後仍走一般的應付／對帳（PURC）。列表上申請日顯示「無單據」按鈕。
 * $lines＝[{name,qty,price,unit}]；呼叫端不可在交易內呼叫（本函式自己開交易）。
 * @return int 新採購單 req_id
 */
function purchase_create_nodoc_receipt(PDO $db, string $vendorNo, string $erpNo, string $date, array $lines, int $uid, string $uname): int
{
    purchase_ensure_schema($db);   // DDL 一律在交易外
    $vn = $db->prepare("SELECT maker_id FROM maker_list WHERE maker_id_no=? AND status <> 'X'");
    $vn->execute([$vendorNo]);
    $vendName = $vn->fetchColumn();
    if ($vendName === false) throw new RuntimeException('廠商 ' . $vendorNo . ' 在主檔找不到');
    if (!$lines) throw new RuntimeException('沒有明細');
    // 申請人姓名：呼叫端傳來的常是登入帳號（如 012），要顯示成人名
    $cn = $db->prepare("SELECT user_cname FROM user WHERE id=? LIMIT 1");
    $cn->execute([$uid]);
    $cname = trim((string)$cn->fetchColumn());
    if ($cname !== '') $uname = $cname;
    // 部門：申請人的主要部門（與一般申請單同一個取法）
    $dp = $db->prepare("SELECT d.id, d.name FROM department d JOIN user_department_position_map m ON m.department_id=d.id
                        WHERE m.user_id=? ORDER BY m.is_main DESC, d.id ASC LIMIT 1");
    $dp->execute([$uid]);
    $dep = $dp->fetch(PDO::FETCH_ASSOC) ?: null;
    // 單號直接用 ERP 進貨單號（找不到重複時）；標題：一件寫品名、多件寫「品名 等N項」
    $dupNo = $db->prepare("SELECT 1 FROM purchase_request WHERE req_no=? LIMIT 1");
    $dupNo->execute([$erpNo]);
    $first = trim((string)($lines[0]['name'] ?? ''));
    $title = count($lines) > 1 ? mb_substr($first, 0, 60) . ' 等' . count($lines) . '項' : $first;
    if ($title === '') $title = 'ERP進貨單 ' . $erpNo;
    $db->beginTransaction();
    try {
        $reqNo = $dupNo->fetchColumn() ? purchase_next_req_no($db) : $erpNo;
        $db->prepare("INSERT INTO purchase_request (req_no,title,dept_id,dept_name,requester_id,requester_name,reason,status,vendor_id,vendor_name,tax_type,
                      approved_at,ordered_at,order_date,apply_date,pay_status,no_doc,Created_By)
                      VALUES (?,?,?,?,?,?,?,'received',?,?,'taxable',NOW(),?,?,?, 'unpaid',1,?)")
           ->execute([$reqNo, $title, $dep ? (int)$dep['id'] : null, $dep ? (string)$dep['name'] : null, $uid ?: null, $uname, '由 ERP 對帳單匯入補登（無申請單據）',
                      $vendorNo, $vendName, $date, $date, $date, $uid ?: null]);   // ordered_at 也用 ERP 進貨日：帳款月份才會落在進貨當月
        $reqId = (int)$db->lastInsertId();
        $insI = $db->prepare("INSERT INTO purchase_request_item (req_id,item_name,qty_requested,buy_qty,qty_received,unit_price,amount,receive_mode,sort_order)
                              VALUES (?,?,?,?,?,?,?,'expense',?)");
        $insR = $db->prepare("INSERT INTO purchase_receipt (req_id,pr_item_id,rcpt_date,qty,receive_mode,remark,Created_By,vendor_id,vendor_name,erp_rcpt_no)
                              VALUES (?,?,?,?, 'expense', ?, ?,?,?,?)");
        $i = 0;
        foreach ($lines as $l) {
            $q = (float)$l['qty']; $pr = (float)$l['price'];
            $insI->execute([$reqId, mb_substr((string)$l['name'], 0, 120), $q, $q, $q, $pr, round($q * $pr, 2), ++$i]);
            $insR->execute([$reqId, (int)$db->lastInsertId(), $date, $q, '匯入ERP對帳單補登', $uid ?: null, $vendorNo, $vendName, $erpNo]);
        }
        $tt = purchase_calc_totals($db, $reqId, 'taxable');
        $db->prepare("UPDATE purchase_request SET subtotal=?, tax_amount=?, grand_total=? WHERE req_id=?")
           ->execute([$tt['subtotal'], $tt['tax_amount'], $tt['grand_total'], $reqId]);
        $db->commit();
        return $reqId;
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
}

/** 品項編碼：類別碼(無則PU)-4位流水 */
function purchase_next_item_code(PDO $db, int $categoryId): string
{
    $st = $db->prepare("SELECT category_code FROM stock_item_categories WHERE category_id=?");
    $st->execute([$categoryId]);
    $code = strtoupper(trim((string)($st->fetchColumn() ?: '')));
    if ($code === '') $code = 'PU';
    $st = $db->prepare("SELECT item_code FROM purchase_item WHERE item_code LIKE ? ORDER BY item_code DESC LIMIT 1");
    $st->execute([$code . '-%']);
    $last = (string)($st->fetchColumn() ?: '');
    $seq  = $last !== '' ? ((int)substr($last, strlen($code) + 1) + 1) : 1;
    return sprintf('%s-%04d', $code, $seq);
}

/** 用途類別歸類的品項沒有庫存類別，但資料表與入庫流程都需要一個類別：一律掛在「其他」（沒有就取第一個啟用的類別） */
function purchase_fallback_category(PDO $db): int
{
    $id = $db->query("SELECT category_id FROM stock_item_categories WHERE is_active=1 AND category_name='其他' ORDER BY category_id LIMIT 1")->fetchColumn();
    if (!$id) $id = $db->query("SELECT category_id FROM stock_item_categories WHERE is_active=1 ORDER BY sort_order, category_id LIMIT 1")->fetchColumn();
    return (int)$id;
}

/** 規格編碼：品項碼-2位流水 */
function purchase_next_spec_code(PDO $db, int $itemId): string
{
    $st = $db->prepare("SELECT item_code FROM purchase_item WHERE item_id=?");
    $st->execute([$itemId]);
    $base = (string)($st->fetchColumn() ?: 'PU-0000');
    $st = $db->prepare("SELECT spec_code FROM purchase_spec WHERE item_id=? ORDER BY spec_code DESC LIMIT 1");
    $st->execute([$itemId]);
    $last = (string)($st->fetchColumn() ?: '');
    $seq  = $last !== '' ? ((int)substr($last, strlen($base) + 1) + 1) : 1;
    return sprintf('%s-%02d', $base, $seq);
}

/** 由屬性值組出規格顯示字串（如「直徑5mm 長度100mm 材質HSS」） */
function purchase_build_spec_text(PDO $db, int $categoryId, array $attrVals): string
{
    if (!$attrVals) return '';
    $st = $db->prepare("SELECT attr_id, attr_name, attr_unit FROM purchase_attr
                        WHERE category_id=? AND is_active=1 ORDER BY sort_order, attr_id");
    $st->execute([$categoryId]);
    $parts = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $v = trim((string)($attrVals[$a['attr_id']] ?? ''));
        if ($v === '') continue;
        $parts[] = $a['attr_name'] . $v . (string)$a['attr_unit'];
    }
    return implode(' ', $parts);
}

/* ============================================================
 * 可視內容遮蔽（金額／廠商）
 * ============================================================ */
/**
 * 依角色勾選的「可視內容」把不該看的欄位挖掉。一律在後端做——只靠前端隱藏，
 * 對方看 API 回應就全看到了。
 * 例外（永遠看得到金額）：自己提的單、以及輪到自己簽核的單（不看到金額沒辦法簽）。
 */
function purchase_mask_row(array $row, array $perms, int $uid, bool $canSign = false): array
{
    $isOwner = ((int)($row['requester_id'] ?? 0) === $uid);
    // 單純申請採購者一律看不到金額（連自己的單、或角色勾了「看得到金額」也一樣），輪到他簽核的單除外
    $seeAmount = $canSign || (!purchase_is_pure_applicant($perms) && ($perms['canViewAmount'] || $isOwner));
    $seeVendor = $perms['canViewVendor'] || $isOwner || $canSign;
    if (!$seeAmount) {
        foreach (['subtotal', 'tax_amount', 'grand_total'] as $k) if (array_key_exists($k, $row)) $row[$k] = null;
        if (isset($row['items']) && is_array($row['items'])) {
            foreach ($row['items'] as &$it) {
                foreach (['est_price', 'unit_price', 'amount'] as $k) if (array_key_exists($k, $it)) $it[$k] = null;
            }
            unset($it);
        }
        $row['masked_amount'] = 1;
    }
    if (!$seeVendor) {
        foreach (['vendor_id', 'vendor_name', 'invoice_no', 'invoice_date', 'pay_date', 'pay_method'] as $k) {
            if (array_key_exists($k, $row)) $row[$k] = null;
        }
        $row['masked_vendor'] = 1;
    }
    return $row;
}

/* ============================================================
 * 用途歸屬（成本要歸得了戶，一律綁 ID）
 * ============================================================ */
/**
 * 把前端送來的用途欄位正規化：驗證 ID 真的存在、並「由 DB 重建顯示名稱」。
 * 顯示名稱不採信前端傳來的字串——前端可竄改，且來源列日後可能改名。
 * 回傳 [type, order_id, bom, d_id, note, label]；type 為 null 代表沒選（品項列＝沿用單頭）。
 */
function purchase_purpose_normalize(PDO $db, array $src): array
{
    $type = strtoupper(trim((string)($src['purpose_type'] ?? '')));
    // 已停用的類別仍可通過（舊單修改時不能把用途洗掉）；是否能「新選」由前端清單只列啟用者控制
    $prow = $type === '' ? null : (purchase_purpose_rows($db)[$type] ?? null);
    if (!$prow) {
        return ['type' => null, 'order_id' => null, 'bom' => null, 'd_id' => null, 'note' => null, 'label' => null, 'vehicle_id' => null, 'equip_kind' => null, 'equip_id' => null, 'maint_id' => null];
    }
    $out = ['type' => $type, 'order_id' => null, 'bom' => null, 'd_id' => null,
            'note' => trim((string)($src['purpose_note'] ?? '')) ?: null, 'label' => null, 'vehicle_id' => null, 'equip_kind' => null, 'equip_id' => null, 'maint_id' => null];

    $kind = (string)$prow['bind_kind'];
    $pnm  = (string)$prow['name'];
    if ($kind === 'order') {
        $oid = (int)($src['purpose_order_id'] ?? 0);
        if ($oid <= 0) throw new RuntimeException('用途選「' . $pnm . '」時，請指定到訂單裡的料號列');
        $st = $db->prepare("SELECT Order_oo, d_id, Client_name, Qty FROM order_track WHERE Order_id=?");
        $st->execute([$oid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new RuntimeException('找不到該訂單列（可能已被刪除），請重新選擇');
        $out['order_id'] = $oid;
        $out['label'] = $r['Order_oo'] . ' / ' . $r['d_id']
                      . ($r['Client_name'] !== null && $r['Client_name'] !== '' ? '（' . $r['Client_name'] . '）' : '');
    } elseif ($kind === 'bom') {
        $bom = trim((string)($src['purpose_bom'] ?? ''));
        if ($bom === '') throw new RuntimeException('用途選「' . $pnm . '」時，請指定 BOM 單號');
        $st = $db->prepare("SELECT bom, d_id, Client_Name FROM bom WHERE bom=?");
        $st->execute([$bom]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new RuntimeException('找不到該 BOM 單號，請重新選擇');
        $out['bom'] = $r['bom'];
        $out['label'] = $r['bom'] . ' / ' . $r['d_id']
                      . ($r['Client_Name'] !== null && $r['Client_Name'] !== '' ? '（' . $r['Client_Name'] . '）' : '');
    } elseif ($kind === 'part') {
        $did = (int)($src['purpose_d_id'] ?? 0);
        if ($did <= 0) throw new RuntimeException('用途選「' . $pnm . '」時，請指定料號');
        $st = $db->prepare("SELECT d_id, D_Setting_Id FROM d_setting WHERE d_id=?");
        $st->execute([$did]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new RuntimeException('找不到該料號，請重新選擇');
        $out['d_id'] = $did;
        $out['label'] = (string)$r['D_Setting_Id'];
    } elseif ($kind === 'vehicle') {
        // 車輛一律綁 purchase_vehicle.vehicle_id；顯示名稱由主檔重建（車牌日後可能換）
        $vid = (int)($src['purpose_vehicle_id'] ?? 0);
        if ($vid <= 0) throw new RuntimeException('用途選「' . $pnm . '」時，請指定是哪一台車');
        $st = $db->prepare("SELECT plate_no, vehicle_name FROM purchase_vehicle WHERE vehicle_id=?");
        $st->execute([$vid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new RuntimeException('找不到該車輛，請重新選擇');
        $out['vehicle_id'] = $vid;
        $out['label'] = $r['plate_no'] . ($r['vehicle_name'] !== null && $r['vehicle_name'] !== '' ? '（' . $r['vehicle_name'] . '）' : '');
        purchase_maint_apply($db, $src, $out, 'vehicle');
    } elseif ($kind === 'equip') {
        // 綁設備：機台設備清單(machine_list)或量具設備清單(qc_tool)其中一筆
        $ekind = (string)($src['purpose_equip_kind'] ?? '');
        $eid   = (int)($src['purpose_equip_id'] ?? 0);
        if (!in_array($ekind, ['machine', 'qc_tool'], true) || $eid <= 0) {
            throw new RuntimeException('用途選「' . $pnm . '」時，請從機台或量具清單挑一台設備');
        }
        if ($ekind === 'machine') {
            $st = $db->prepare("SELECT machine, field_no FROM machine_list WHERE machine_id=?");
            $st->execute([$eid]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) throw new RuntimeException('找不到該機台，請重新選擇');
            $fn = trim((string)$r['field_no']); $mn = trim((string)$r['machine']);
            $out['label'] = $fn !== '' && $fn !== $mn ? trim($fn . ' ' . $mn) : ($mn !== '' ? $mn : $fn);
        } else {
            require_once __DIR__ . '/qc_tool_display_lib.php';
            $r = qc_tool_pick_one($db, $eid);
            if (!$r) throw new RuntimeException('找不到該量具，請重新選擇');
            $out['label'] = (string)($r['label'] ?: $r['tool_no']);
        }
        $out['equip_kind'] = $ekind;
        $out['equip_id']   = $eid;
        purchase_maint_apply($db, $src, $out, 'equip');
    } else {
        // 不綁單據：label 用類別名；說明欄設為「必填」的類別（例：其他）另接自由說明
        $needNote = (int)$prow['note_mode'] === 2;
        if ($needNote && $out['note'] === null) throw new RuntimeException('用途選「' . $pnm . '」時，請簡單寫一下用途');
        $out['label'] = $pnm . ($needNote && $out['note'] !== null ? '：' . mb_substr($out['note'], 0, 60) : '');
    }
    return $out;
}

/** 保養類別（定期保養／維修…，管理員可預先建立）：必選，並把類別名稱接在顯示名稱後面 */
function purchase_maint_apply(PDO $db, array $src, array &$out, string $scope): void
{
    $mid = (int)($src['purpose_maint_id'] ?? 0);
    if ($mid <= 0) throw new RuntimeException('請選擇保養類別（例：定期保養、維修）');
    $st = $db->prepare("SELECT maint_name FROM purchase_maint_type WHERE maint_id=? AND scope IN ('both', ?)");
    $st->execute([$mid, $scope]);
    $nm = $st->fetchColumn();
    if ($nm === false) throw new RuntimeException('找不到該保養類別，請重新選擇');
    $out['maint_id'] = $mid;
    $out['label'] .= '｜' . $nm;
}

/** 用途欄位在 purchase_request／purchase_request_item 的欄位清單與值（單頭、品項共用，免得兩邊欄位數對不上） */
function purchase_purpose_cols(): array
{
    return ['purpose_type', 'purpose_order_id', 'purpose_bom', 'purpose_d_id', 'purpose_vehicle_id',
            'purpose_equip_kind', 'purpose_equip_id', 'purpose_maint_id', 'purpose_note', 'purpose_label'];
}
function purchase_purpose_vals(?array $pp): array
{
    $pp = $pp ?: [];
    return [$pp['type'] ?? null, $pp['order_id'] ?? null, $pp['bom'] ?? null, $pp['d_id'] ?? null,
            $pp['vehicle_id'] ?? null, $pp['equip_kind'] ?? null, $pp['equip_id'] ?? null,
            $pp['maint_id'] ?? null, $pp['note'] ?? null, $pp['label'] ?? null];
}

/** 品項用途留白時沿用單頭，給顯示／成本歸戶用 */
function purchase_purpose_effective(array $item, array $req): array
{
    $useItem = ($item['purpose_type'] ?? null) !== null && $item['purpose_type'] !== '';
    $s = $useItem ? $item : $req;
    return [
        'type'  => $s['purpose_type'] ?? null,
        'order_id' => $s['purpose_order_id'] ?? null,
        'bom'   => $s['purpose_bom'] ?? null,
        'd_id'  => $s['purpose_d_id'] ?? null,
        'vehicle_id' => $s['purpose_vehicle_id'] ?? null,
        'equip_kind' => $s['purpose_equip_kind'] ?? null,
        'equip_id' => $s['purpose_equip_id'] ?? null,
        'maint_id' => $s['purpose_maint_id'] ?? null,
        'note'  => $s['purpose_note'] ?? null,
        'label' => $s['purpose_label'] ?? null,
        'from'  => $useItem ? 'item' : 'req',
    ];
}

/* ============================================================
 * 金額計算（一律後端算，前端只顯示）
 * ============================================================ */
function purchase_calc_totals(PDO $db, int $reqId, string $taxType): array
{
    // 金額一律用「採購實際數量」算；採購沒改就等於申請數量（buy_qty 為 NULL）
    $st = $db->prepare("SELECT COALESCE(SUM(ROUND(COALESCE(buy_qty, qty_requested) * COALESCE(unit_price,0), 2)),0)
                        FROM purchase_request_item WHERE req_id=?");
    $st->execute([$reqId]);
    $subtotal = round((float)$st->fetchColumn(), 2);
    $tax = ($taxType === 'taxable') ? round($subtotal * 0.05, 2) : 0.0;
    // 含稅總額可人工調整（廠商可能四捨五入或無條件捨去）；調整值存差額，單價變動後仍保留
    $adj = $db->prepare("SELECT COALESCE(total_adjust,0) FROM purchase_request WHERE req_id=?");
    $adj->execute([$reqId]);
    $adjust = round((float)$adj->fetchColumn(), 2);
    return ['subtotal' => $subtotal, 'tax_amount' => $tax, 'grand_total' => round($subtotal + $tax + $adjust, 2), 'adjust' => $adjust];
}

/* ============================================================
 * 詢價紀錄（多家廠商報價 → 一次送最高主管 → 主管逐項挑採用哪一家）
 * ============================================================ */
/** 每個品項最便宜的那一筆報價：[pr_item_id => quote_id] */
function purchase_quote_cheapest(PDO $db, int $reqId): array
{
    $st = $db->prepare("SELECT qi.pr_item_id, qi.quote_id, qi.amount, qi.unit_price
                        FROM purchase_quote_item qi JOIN purchase_quote q ON q.quote_id=qi.quote_id
                        JOIN purchase_request_item pi ON pi.pr_item_id=qi.pr_item_id
                        WHERE pi.req_id=? ORDER BY qi.pr_item_id, qi.unit_price ASC, qi.quote_id ASC");
    $st->execute([$reqId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (!isset($out[(int)$r['pr_item_id']])) $out[(int)$r['pr_item_id']] = (int)$r['quote_id'];
    return $out;
}

/**
 * 套用「採用哪一家」：依採用的報價（廠商）分組。第一組留在原單，其餘各自拆成新單（一張單一個廠商，
 * 到貨與應付對帳都以此為單位）。每一組把該家報價帶回品項（單價／實際品名規格／數量…）並進入「待下單」。
 * @param array $map [pr_item_id => quote_id]
 * @return array ['split' => [新單單號…]]
 */
function purchase_apply_adoption(PDO $db, int $reqId, array $map, int $uid): array
{
    $groups = [];
    foreach ($map as $iid => $qid) $groups[(int)$qid][] = (int)$iid;
    uasort($groups, fn($a, $b) => count($b) <=> count($a));
    $pc = implode(', ', purchase_purpose_cols());
    $first = true; $splitNos = [];
    foreach ($groups as $qid => $iids) {
        $q = $db->prepare("SELECT * FROM purchase_quote WHERE quote_id=?");
        $q->execute([$qid]);
        $quote = $q->fetch(PDO::FETCH_ASSOC);
        if (!$quote) throw new RuntimeException('找不到採用的詢價紀錄');
        $target = $reqId;
        if (!$first) {
            $no = purchase_next_req_no($db);
            $db->prepare("INSERT INTO purchase_request (req_no, title, dept_id, dept_name, requester_id, requester_name, need_date, reason, apply_date,
                          $pc, designated_vendor_id, designated_vendor_name, is_urgent, status, approved_at,
                          top_waived_by, top_waived_name, top_waived_at, proxy_by_id, proxy_by_name, Created_By, split_from_req_id, need_levels, level_done)
                          SELECT ?, title, dept_id, dept_name, requester_id, requester_name, need_date, reason, apply_date,
                          $pc, designated_vendor_id, designated_vendor_name, is_urgent, 'approved', NOW(),
                          top_waived_by, top_waived_name, top_waived_at, proxy_by_id, proxy_by_name, ?, req_id, need_levels, level_done
                          FROM purchase_request WHERE req_id=?")
               ->execute([$no, $uid, $reqId]);
            $target = (int)$db->lastInsertId();
            $splitNos[] = $no;
            $in = implode(',', array_fill(0, count($iids), '?'));
            $db->prepare("UPDATE purchase_request_item SET req_id=? WHERE req_id=? AND pr_item_id IN ($in)")->execute(array_merge([$target, $reqId], $iids));
            $db->prepare("UPDATE purchase_sign_note SET req_id=? WHERE req_id=? AND pr_item_id IN ($in)")->execute(array_merge([$target, $reqId], $iids));
            $db->prepare("INSERT INTO approval_record (module, entity_id, level, status, submitted_by, submitted_by_name, submitted_at,
                          approver_id, approver_name, note, decided_at)
                          SELECT module, ?, level, status, submitted_by, submitted_by_name, submitted_at, approver_id, approver_name, note, decided_at
                          FROM approval_record WHERE module='purchase' AND entity_id=?")
               ->execute([$target, $reqId]);
            purchase_retitle($db, $target); purchase_retitle($db, $reqId);
        }
        foreach ($iids as $iid) {
            $qi = $db->prepare("SELECT * FROM purchase_quote_item WHERE quote_id=? AND pr_item_id=?");
            $qi->execute([$qid, $iid]);
            $row = $qi->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new RuntimeException('採用的報價不包含該品項');
            $db->prepare("UPDATE purchase_request_item SET unit_price=?, buy_qty=?, buy_remark=?,
                          buy_item_name=COALESCE(NULLIF(buy_item_name,''), ?), buy_spec_text=COALESCE(NULLIF(buy_spec_text,''), ?),
                          amount=ROUND(COALESCE(?, qty_requested) * ?, 2),
                          receive_mode=COALESCE(?, receive_mode), location_id=COALESCE(?, location_id)
                          WHERE pr_item_id=?")
               ->execute([$row['unit_price'], $row['buy_qty'], $row['buy_remark'],
                          $row['buy_item_name'], $row['buy_spec_text'],
                          $row['buy_qty'], $row['unit_price'], $row['receive_mode'], $row['location_id'], $iid]);
            // 未綁定採購料號的品項：實際品名／規格取這家報價填的（已綁定者沿用主檔帶入的，不蓋掉）
            $db->prepare("UPDATE purchase_request_item SET buy_item_name=?, buy_spec_text=? WHERE pr_item_id=? AND buy_spec_id IS NULL")
               ->execute([$row['buy_item_name'], $row['buy_spec_text'], $iid]);
            $db->prepare("UPDATE purchase_quote_item SET adopted=1 WHERE qi_id=?")->execute([$row['qi_id']]);
        }
        $t = purchase_calc_totals($db, $target, (string)$quote['tax_type']);
        $db->prepare("UPDATE purchase_request SET vendor_id=?, vendor_name=?, tax_type=?, pay_method=?, invoice_method=?, deposit_amount=?,
                      quote_valid_until=?, expected_date=?, quote_note=?, buyer_id=?, buyer_name=?, quoted_at=NOW(), skip_quote=0,
                      subtotal=?, tax_amount=?, grand_total=?, status='approved', approved_at=NOW(), reject_reason=NULL, Modified_By=? WHERE req_id=?")
           ->execute([$quote['vendor_id'], $quote['vendor_name'], $quote['tax_type'], $quote['pay_method'], $quote['invoice_method'], $quote['deposit_amount'],
                      $quote['quote_valid_until'], $quote['expected_date'], $quote['quote_note'], $quote['buyer_id'], $quote['buyer_name'],
                      $t['subtotal'], $t['tax_amount'], $t['grand_total'], $uid, $target]);
        $db->prepare("UPDATE purchase_request r SET r.is_urgent = COALESCE((SELECT MAX(pi.is_urgent) FROM purchase_request_item pi WHERE pi.req_id=r.req_id),0) WHERE r.req_id=?")->execute([$target]);
        $first = false;
    }
    return ['split' => $splitNos];
}

/* ============================================================
 * 簽核人解析（一律經 delegate_lib，含代理與權責分離）
 * ============================================================ */
/**
 * 申請人「主管簽核」的候選人（任一位簽核即通過）。管理員在採購設定選範圍：
 *   any    ＝上方任一位主管（本單位職位高於申請人的主管＋往上各層單位的主管，追到課級為止）
 *   level  ＝同上，但限定職級在 purchase_sup_level_max 以內（1＝最高，數字越大越低）
 *   direct ＝只有正上方的直屬單位主管（eg_unit_supervisor 解析的那一位）
 * 一律只算在職者、依單據申請日回推當時職務（ai-rules/22）。回傳 user id 陣列（尚未過代理）。
 */
function purchase_sup_pool(PDO $db, array $req): array
{
    $requesterId = (int)($req['requester_id'] ?? 0);
    $deptId      = ($req['dept_id'] ?? null) !== null ? (int)$req['dept_id'] : 0;
    $today = (string)$db->query("SELECT CURDATE()")->fetchColumn();
    $asof  = (!empty($req['apply_date']) && $req['apply_date'] < $today) ? (string)$req['apply_date'] : '';
    $mode  = purchase_setting($db, 'purchase_sup_mode', 'any');
    $maxLv = max(1, (int)purchase_setting($db, 'purchase_sup_level_max', '3'));
    if ($requesterId <= 0) return [];

    if ($mode === 'direct') {
        $sup = eg_unit_supervisor($db, $requesterId, $deptId ?: null, $asof);
        return !empty($sup['id']) && (int)$sup['id'] !== $requesterId ? [(int)$sup['id']] : [];
    }

    $lvMap = eg_unit_position_levels($db);
    $depts = eg_unit_dept_map($db);
    $posts = eg_unit_posts($db, $asof);
    if (!$deptId) $deptId = eg_unit_user_dept($db, $requesterId, $asof);
    if (!$deptId || !isset($depts[$deptId])) return [];

    // 申請人在本單位的職位編號（愈小愈高）；他自己是主管時，本單位只算比他高的人
    $mySort = null; $myIsMgr = false;
    foreach ($posts as $p) {
        if ((int)$p['id'] !== $requesterId || (int)($p['dept_id'] ?? 0) !== $deptId) continue;
        $ps = (int)($p['position_sort'] ?? 999);
        if ($mySort === null || $ps < $mySort) $mySort = $ps;
        $l = $lvMap[(int)($p['position_id'] ?? 0)] ?? null;
        if ($l !== null && $l >= 1 && $l < 99) $myIsMgr = true;
    }

    $out = []; $cursor = $deptId;
    for ($hop = 0; $hop < 8 && $cursor; $hop++) {
        foreach ($posts as $p) {
            if ((int)($p['dept_id'] ?? 0) !== $cursor || (int)$p['id'] === $requesterId) continue;
            $lv = $lvMap[(int)($p['position_id'] ?? 0)] ?? null;
            if ($lv === null || $lv < 1 || $lv >= 99) continue;             // 沒有職級或非主管職
            if ($mode === 'level' && $lv > $maxLv) continue;
            if ($cursor === $deptId && $myIsMgr && $mySort !== null && (int)($p['position_sort'] ?? 999) >= $mySort) continue;
            $out[(int)$p['id']] = true;
        }
        $curLevel = $depts[$cursor]['level'] ?? 9;
        $parent   = $depts[$cursor]['parent_id'] ?? null;
        if ($curLevel <= EG_UNIT_SUP_TOP_LEVEL) break;                      // 課級為天花板（ai-rules/24）
        if (!$parent || !isset($depts[$parent]) || ($depts[$parent]['level'] ?? 9) < EG_UNIT_SUP_TOP_LEVEL) break;
        $cursor = (int)$parent;
    }
    return array_keys($out);
}

function purchase_level_signers(PDO $db, array $req, int $level): array
{
    $requesterId = (int)($req['requester_id'] ?? 0);
    $deptId      = $req['dept_id'] !== null ? (int)$req['dept_id'] : null;
    $signers     = [];

    if ($level === 1) {
        $pool = [];
        try { $pool = purchase_sup_pool($db, $req); } catch (Throwable $e) { error_log('[purchase] sup_pool: ' . $e->getMessage()); }
        foreach ($pool as $sup) {
            if ((int)$sup === $requesterId) continue;
            try {
                $r = eg_resolve_signer($db, (int)$sup, [
                    'applicant_id' => $requesterId,
                    'scope_department_id' => $deptId,
                    'flow_key' => 'purchase_L1',
                    'doc_id' => (int)($req['req_id'] ?? 0),
                ]);
                $signers[] = (int)$r['signer_id'];
            } catch (Throwable $e) { $signers[] = (int)$sup; }
        }
        // 主管解析不出來（或主管就是申請人）→ 退回高階核准者，再退回採購管理員
        if (!$signers) $signers = purchase_role_users($db, 'purchase_approve_top');
        if (!$signers) $signers = purchase_role_users($db, 'purchase_admin');
    } else {
        // 最高主管＝全站組織角色綁定的「最高核准人員」＋採購「高階核准」角色者
        $cands = purchase_role_users($db, 'purchase_approve_top');
        try { $ta = eg_org_user($db, 'top_approver'); if ($ta) array_unshift($cands, (int)$ta['id']); } catch (Throwable $e) {}
        foreach (array_values(array_unique($cands)) as $uid) {
            if ($uid === $requesterId) continue;
            try {
                $r = eg_resolve_signer($db, $uid, [
                    'applicant_id' => $requesterId,
                    'flow_key' => 'purchase_L2',
                    'doc_id' => (int)($req['req_id'] ?? 0),
                ]);
                $signers[] = (int)$r['signer_id'];
            } catch (Throwable $e) { $signers[] = $uid; }
        }
        if (!$signers) $signers = purchase_role_users($db, 'purchase_admin');
    }
    return array_values(array_unique(array_filter($signers)));
}

/** 某使用者對某單是否為當層簽核人（申請後的主管／最高主管簽核，以及舊流程的詢價後簽核） */
function purchase_can_sign(PDO $db, array $req, int $uid, array $perms): bool
{
    $st = (string)($req['status'] ?? '');
    if ($st === 'pending_sup')      $level = 1;
    elseif ($st === 'pending_top')  $level = 2;
    elseif ($st === 'quoted') {
        $level = (int)$req['level_done'] + 1;
        if ($level > (int)$req['need_levels']) return false;
    } else return false;
    if ($perms['isAdmin']) return true;
    // 詢價後的金額簽核一律只給最高主管（第2關的簽核人）
    return in_array($uid, purchase_level_signers($db, $req, $st === 'quoted' ? 2 : $level), true);
}

/** 是否為「單純申請採購者」：只有申請權，沒有採購／到貨／檢閱／管理／最高主管簽核任何一項 */
function purchase_is_pure_applicant(array $perms): bool
{
    return !$perms['canReceive'] && !$perms['canView'] && !$perms['canAdmin'] && !$perms['canApproveTop'];
}

/**
 * 「待我簽核」分頁要不要顯示：管理者／最高主管簽核者／擔任主管職者（職級 1~98）一定顯示；
 * 非主管職但目前正好輪到他簽（代理人等）也顯示，免得待簽的單看不到
 */
function purchase_sign_tab_visible(PDO $db, int $uid, array $perms): bool
{
    if ($perms['isAdmin'] || $perms['canAdmin'] || $perms['canApproveTop']) return true;
    try {
        $lvMap = eg_unit_position_levels($db);
        foreach (eg_unit_posts($db, '') as $p) {
            if ((int)$p['id'] !== $uid) continue;
            $lv = $lvMap[(int)($p['position_id'] ?? 0)] ?? null;
            if ($lv !== null && $lv >= 1 && $lv < 99) return true;
        }
    } catch (Throwable $e) { error_log('[purchase] sign_tab: ' . $e->getMessage()); }
    $q = $db->query("SELECT * FROM purchase_request WHERE is_active=1 AND status IN ('pending_sup','pending_top','quoted')")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($q as $r) if (purchase_can_sign($db, $r, $uid, $perms)) return true;
    return false;
}

/** 這位使用者擔任主管職（職級 1~98）的部門＋其底下子部門 id；非主管回空陣列 */
function purchase_managed_dept_ids(PDO $db, int $uid): array
{
    $out = [];
    try {
        $lvMap = eg_unit_position_levels($db);
        foreach (eg_unit_posts($db, '') as $p) {
            if ((int)$p['id'] !== $uid) continue;
            $lv = $lvMap[(int)($p['position_id'] ?? 0)] ?? null;
            if ($lv === null || $lv < 1 || $lv >= 99) continue;
            foreach (eg_dept_subtree_ids($db, (int)($p['dept_id'] ?? 0)) as $d) $out[$d] = true;
        }
    } catch (Throwable $e) { error_log('[purchase] managed_depts: ' . $e->getMessage()); }
    return array_keys($out);
}

/**
 * 部門主管可看到的「下屬申請單」範圍：自己擔任主管的部門＋其底下所有子部門裡的申請人（多層主管＝上層看得到下層）。
 * 自己直屬那個部門裡，職位不低於自己的人（同階、上司）不算下屬，所以排除
 * 回 ['depts'=>[部門 id…], 'exclude'=>[不算下屬的 user id…]]；非主管回 depts 空陣列
 */
function purchase_team_scope(PDO $db, int $uid): array
{
    $depts = purchase_managed_dept_ids($db, $uid);
    if (!$depts) return ['depts' => [], 'exclude' => []];
    $exclude = [];
    try {
        $lvMap = eg_unit_position_levels($db);
        $posts = eg_unit_posts($db, '');
        $mySort = []; // 我直屬部門 => 我在該部門最高（數字最小）的職位編號
        foreach ($posts as $p) {
            if ((int)$p['id'] !== $uid) continue;
            $lv = $lvMap[(int)($p['position_id'] ?? 0)] ?? null;
            if ($lv === null || $lv < 1 || $lv >= 99) continue;
            $d = (int)($p['dept_id'] ?? 0); $ps = (int)($p['position_sort'] ?? 999);
            if (!isset($mySort[$d]) || $ps < $mySort[$d]) $mySort[$d] = $ps;
        }
        foreach ($posts as $p) {
            $d = (int)($p['dept_id'] ?? 0);
            if (isset($mySort[$d]) && (int)($p['position_sort'] ?? 999) <= $mySort[$d]) $exclude[(int)$p['id']] = true;
        }
    } catch (Throwable $e) { error_log('[purchase] team_scope: ' . $e->getMessage()); }
    unset($exclude[$uid]);
    return ['depts' => $depts, 'exclude' => array_keys($exclude)];
}

/** 這張單的申請人是不是我（部門主管）的下屬 */
function purchase_is_my_subordinate_req(PDO $db, array $req, int $uid): bool
{
    $sc = purchase_team_scope($db, $uid);
    $rid = (int)($req['requester_id'] ?? 0);
    return $sc['depts'] && $rid !== $uid && $rid > 0
        && in_array((int)($req['dept_id'] ?? 0), $sc['depts'], true) && !in_array($rid, $sc['exclude'], true);
}

/** 存使用部門：header＝整張單的部門 id 陣列，itemMap＝[pr_item_id => 部門 id 陣列]；部門 id 一律驗證存在 */
function purchase_use_dept_save(PDO $db, int $reqId, array $header, array $itemMap): void
{
    $valid = array_map('intval', $db->query("SELECT id FROM department")->fetchAll(PDO::FETCH_COLUMN));
    $db->prepare("DELETE FROM purchase_use_dept WHERE req_id=?")->execute([$reqId]);
    $ins = $db->prepare("INSERT INTO purchase_use_dept (req_id, pr_item_id, dept_id) VALUES (?,?,?)");
    foreach (array_unique(array_map('intval', $header)) as $d) if (in_array($d, $valid, true)) $ins->execute([$reqId, null, $d]);
    foreach ($itemMap as $iid => $ds)
        foreach (array_unique(array_map('intval', (array)$ds)) as $d) if (in_array($d, $valid, true)) $ins->execute([$reqId, (int)$iid, $d]);
}

/** 讀使用部門：['header'=>[[id,name]…], 'items'=>[pr_item_id=>[[id,name]…]]] */
function purchase_use_dept_load(PDO $db, int $reqId): array
{
    $st = $db->prepare("SELECT u.pr_item_id, u.dept_id, d.name FROM purchase_use_dept u JOIN department d ON d.id=u.dept_id
                        WHERE u.req_id=? ORDER BY COALESCE(d.sort_order,999), d.id");
    $st->execute([$reqId]);
    $out = ['header' => [], 'items' => []];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $o = ['id' => (int)$r['dept_id'], 'name' => (string)$r['name']];
        if ($r['pr_item_id'] === null) $out['header'][] = $o; else $out['items'][(int)$r['pr_item_id']][] = $o;
    }
    return $out;
}

/**
 * 這位使用者（部門主管）能不能因「被設為使用部門」看到這張單：
 * 回 null＝不能；['all'=>true]＝整張單；['all'=>false,'items'=>[pr_item_id…]]＝只有那幾項
 */
function purchase_use_dept_visible(PDO $db, int $reqId, int $uid): ?array
{
    $mine = purchase_managed_dept_ids($db, $uid);
    if (!$mine) return null;
    $in = implode(',', array_fill(0, count($mine), '?'));
    $st = $db->prepare("SELECT pr_item_id FROM purchase_use_dept WHERE req_id=? AND dept_id IN ($in)");
    $st->execute(array_merge([$reqId], $mine));
    $rows = $st->fetchAll(PDO::FETCH_COLUMN);
    if (!$rows) return null;
    $items = [];
    foreach ($rows as $r) { if ($r === null) return ['all' => true]; $items[] = (int)$r; }
    return ['all' => false, 'items' => $items];
}

/** 設定「不須給最高主管簽核」：申請人的主管（第1關簽核人）或採購管理員，限簽核尚未完成時 */
function purchase_can_waive_top(PDO $db, array $req, int $uid, array $perms): bool
{
    if (!in_array((string)($req['status'] ?? ''), ['pending_sup', 'pending_top'], true)) return false;
    if (!empty($req['top_waived_by'])) return false;
    if ($perms['canAdmin']) return true;
    return in_array($uid, purchase_level_signers($db, $req, 1), true);
}

/**
 * 申請送出（或被駁回後重送）：進入簽核流程。申請人主管 → 最高主管；
 * 用途屬「自動簽核類別」、或找不到任何簽核人時直接視為已簽核。回傳新狀態。
 * 通知與簽核紀錄都在這裡建立；呼叫時交易必須已 commit。
 */
function purchase_pre_approval_start(PDO $db, int $reqId, int $actorId, string $actorName): string
{
    $st = $db->prepare("SELECT * FROM purchase_request WHERE req_id=?");
    $st->execute([$reqId]);
    $req = $st->fetch(PDO::FETCH_ASSOC);
    if (!$req) return '';
    $status = 'submitted';
    if (!purchase_is_auto_purpose($db, $req, $reqId)) {
        $s1 = purchase_level_signers($db, $req, 1);
        $s2 = purchase_level_signers($db, $req, 2);
        if ($s1 && array_diff($s1, $s2)) $status = 'pending_sup';   // 主管與最高主管是同一批人時略過主管關，免得同一人簽兩次
        elseif ($s2)                     $status = 'pending_top';
    }
    $db->prepare("UPDATE purchase_request SET status=?, level_done=0, need_levels=0, pre_reject=0, reject_reason=NULL,
                  top_waived_by=NULL, top_waived_name=NULL, top_waived_at=NULL, approved_at=NULL WHERE req_id=?")
       ->execute([$status, $reqId]);
    $req['status'] = $status;
    if ($status === 'submitted') { purchase_notify_approved($db, $req, $actorId); return $status; }
    $lv = $status === 'pending_sup' ? 1 : 2;
    eg_approval_submit($db, 'purchase', $reqId, 'S' . $lv, $actorId, $actorName);
    purchase_notify($db, purchase_level_signers($db, $req, $lv), 'PURCHASE_APPROVAL', $reqId,
        '採購申請待' . ($lv === 1 ? '主管' : '最高主管') . '簽核：' . $req['req_no'],
        $req['requester_name'] . ' 提出採購申請 ' . $req['req_no'] . '（' . ($req['title'] ?? '') . '），請簽核。', 'sign', $actorId);
    return $status;
}

/** 申請後的簽核全部完成：通知採購詢價，並告知申請人 */
function purchase_notify_approved(PDO $db, array $req, int $actorId): void
{
    $reqId = (int)$req['req_id'];
    $targets = purchase_role_users($db, 'purchase_buy');
    if (!$targets) $targets = purchase_role_users($db, 'purchase_admin');
    purchase_notify($db, $targets, 'PURCHASE_NEW', $reqId,
        (!empty($req['is_urgent']) ? '【急】' : '') . '新採購申請：' . $req['req_no'],
        $req['requester_name'] . ' 的採購申請 ' . $req['req_no'] . '（' . ($req['title'] ?? '') . '）已簽核完成，請詢價。', 'read', $actorId);
}

/* ============================================================
 * 通知（沿用 live_event；推播失敗不影響流程）
 * ============================================================ */
/**
 * 採購通知的越南文版標題（只翻標題固定前綴＋單號；內文附中文原文）。
 * 查不到前綴就回 null＝不做越南文版（維持只發中文，不會發錯字）。
 * @return array|null ['title'=>越南文標題, 'content'=>越南文提示＋中文原文]
 */
function purchase_vi_notice(string $title, string $content): ?array
{
    static $map = [
        '採購申請待主管簽核' => 'Đề nghị mua hàng chờ quản lý ký duyệt',
        '採購申請待最高主管簽核' => 'Đề nghị mua hàng chờ cấp cao nhất ký duyệt',
        '採購單待最高主管簽核' => 'Đơn mua hàng chờ cấp cao nhất ký duyệt',
        '採購詢價待最高主管簽核' => 'Hỏi giá mua hàng chờ cấp cao nhất ký duyệt',
        '採購單待簽核(第2關)' => 'Đơn mua hàng chờ ký duyệt (khâu 2)',
        '新採購申請' => 'Đề nghị mua hàng mới',
        '採購申請已刪除' => 'Đề nghị mua hàng đã bị xóa',
        '採購申請已詢價' => 'Đề nghị mua hàng đã hỏi giá',
        '採購單免簽核（通知）' => 'Đơn mua hàng miễn ký duyệt (thông báo)',
        '採購單退回重新詢價' => 'Đơn mua hàng bị trả về để hỏi giá lại',
        '採購單不採購' => 'Đơn mua hàng quyết định không mua',
        '採購申請已簽核完成' => 'Đề nghị mua hàng đã ký duyệt xong',
        '採購已下單' => 'Đơn mua hàng đã được đặt',
        '採購已全數到貨' => 'Đơn mua hàng đã nhận đủ hàng',
        '採購部分到貨' => 'Đơn mua hàng đã nhận một phần',
    ];
    $urgent = false;
    $t = $title;
    if (strpos($t, '【急】') === 0) { $urgent = true; $t = substr($t, strlen('【急】')); }
    $pos = strpos($t, '：');
    if ($pos === false) return null;
    $prefix = substr($t, 0, $pos);
    $rest = substr($t, $pos + strlen('：'));
    if (!isset($map[$prefix])) return null;
    $viTitle = ($urgent ? '[Gấp] ' : '') . $map[$prefix] . ': ' . $rest;
    $viBody = 'Số đơn: ' . $rest . "\n(Nội dung gốc tiếng Trung)\n" . $title . "\n" . $content;
    return ['title' => $viTitle, 'content' => $viBody];
}

function purchase_notify(PDO $db, array $userIds, string $refType, int $refId,
                         string $title, string $content, string $mode = 'read', ?int $createdBy = null): int
{
    $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
    // 不通知申請人自己（自己提出的申請、進貨、核准結果）；待簽核(sign)仍要通知，否則簽核人兼申請人會卡住
    if ($userIds && $refId > 0 && $mode !== 'sign') {
        try {
            $st = $db->prepare("SELECT requester_id FROM purchase_request WHERE req_id=?");
            $st->execute([$refId]);
            $rq = (int)$st->fetchColumn();
            if ($rq > 0) $userIds = array_values(array_filter($userIds, fn($u) => $u !== $rq));
        } catch (Throwable $e) {}
    }
    if (!$userIds) return 0;
    // 測試紀律：標題含 __ 的單據視為測試單，不建立公告也不推播。
    // 一定要回頭查「單據本身」的標題——只檢查訊息字串會漏掉（訊息不一定帶得到單據標題），
    // 2026-07-29 就是這樣讓 6 則測試通知外流到真實使用者。
    if (str_contains($title, '__') || str_contains($content, '__')) return 0;
    if ($refId > 0) {
        try {
            $st = $db->prepare("SELECT CONCAT(COALESCE(title,''),'|',COALESCE(reason,'')) FROM purchase_request WHERE req_id=?");
            $st->execute([$refId]);
            if (str_contains((string)$st->fetchColumn(), '__')) return 0;
        } catch (Throwable $e) {}
    }
    try {
        if ($mode === 'sign') {
            $db->prepare("UPDATE live_event SET enddate = DATE_SUB(CURDATE(), INTERVAL 1 DAY)
                          WHERE ref_type=? AND ref_id=? AND (enddate IS NULL OR enddate >= CURDATE())")
               ->execute([$refType, $refId]);
        }
        $db->prepare("INSERT INTO live_event (eventdate, enddate, title, content, status, created_by, source, show_status_to_others, ref_type, ref_id)
                      VALUES (CURDATE(), NULL, ?, ?, 0, ?, '申請採購', 1, ?, ?)")
           ->execute([$title, $content, $createdBy, $refType, $refId]);
        $eventId = (int)$db->lastInsertId();
        $ins = $db->prepare("INSERT INTO live_event_target (live_event_id, target_type, target_id, mode) VALUES (?, 'user', ?, ?)");
        foreach ($userIds as $uid) $ins->execute([$eventId, $uid, $mode]);
        try {
            require_once __DIR__ . '/../push/push_send.php';
            $recipients = eg_push_event_recipients($db, $eventId);
            // 越南籍收件人：存越南文版（鈴鐺／手機通知頁自動改顯示），推播也改發越南文；其他人與原本完全相同
            $viIds = [];
            try {
                require_once __DIR__ . '/nationality_lib.php';
                require_once __DIR__ . '/notice_i18n_lib.php';
                $viIds = eg_nat_vi_user_ids($db, $recipients);
                $vi = $viIds ? purchase_vi_notice($title, $content) : null;
                if ($vi) {
                    ni_ensure_schema($db);
                    $db->prepare("INSERT INTO live_event_i18n (live_event_id, lang, title, content, updated_by, updated_at)
                                  VALUES (?, 'vi', ?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE title=VALUES(title), content=VALUES(content), updated_at=NOW()")
                       ->execute([$eventId, $vi['title'], $vi['content'], $createdBy]);
                } else {
                    $viIds = [];
                }
            } catch (Throwable $e) { $viIds = []; error_log('[purchase] vi notice: ' . $e->getMessage()); }
            $restIds = $viIds ? array_values(array_diff($recipients, $viIds)) : $recipients;
            if ($restIds) eg_push_send_to_users($db, $restIds, ['title' => $title, 'body' => mb_substr($content, 0, 480)]);
            if ($viIds) eg_push_send_to_users($db, $viIds, ['title' => $vi['title'], 'body' => mb_substr($vi['content'], 0, 480)]);
        } catch (Throwable $e) { /* 推播失敗不影響流程 */ }
        return $eventId;
    } catch (Throwable $e) {
        error_log('[purchase] notify failed: ' . $e->getMessage());
        return 0;
    }
}

/** 結束某單的待簽核通知（比照報價單） */
function purchase_close_sign_notice(PDO $db, int $reqId, int $deciderUid): void
{
    try {
        $st = $db->prepare("SELECT id FROM live_event WHERE ref_type='PURCHASE_APPROVAL' AND ref_id=?
                            AND (enddate IS NULL OR enddate >= CURDATE())");
        $st->execute([$reqId]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $eid) {
            $eid = (int)$eid;
            $db->prepare("UPDATE live_event SET enddate = DATE_SUB(CURDATE(), INTERVAL 1 DAY) WHERE id=?")->execute([$eid]);
            $rs = $db->prepare("SELECT id FROM live_event_response WHERE live_event_id=? AND user_id=?");
            $rs->execute([$eid, $deciderUid]);
            if ($rid = $rs->fetchColumn()) {
                $db->prepare("UPDATE live_event_response SET read_at=COALESCE(read_at,NOW()), signed_at=COALESCE(signed_at,NOW()) WHERE id=?")->execute([$rid]);
            } else {
                $db->prepare("INSERT INTO live_event_response (live_event_id, user_id, read_at, signed_at) VALUES (?,?,NOW(),NOW())")->execute([$eid, $deciderUid]);
            }
        }
    } catch (Throwable $e) { error_log('[purchase] close_sign_notice failed: ' . $e->getMessage()); }
}

/* ============================================================
 * 入庫（共用既有 stock_items / stock_transactions）
 * ============================================================ */

/** 沒有採購料號的品項入庫：不建料號，直接用「品名＋所選品項種類＋儲位」建庫存列（同品名同種類同儲位併成一列） */
function purchase_find_or_create_stock_item_nospec(PDO $db, array $item, array $req, ?int $locationId, int $userId): int
{
    $catId = (int)($item['stock_category_id'] ?? 0);
    if ($catId <= 0) throw new Exception('沒有採購料號的品項入庫，請選擇「品項種類」（或改成不列管）');
    $locId = (int)$locationId;
    if ($locId <= 0) throw new Exception('請指定入庫儲位');
    $name = trim((string)($item['buy_item_name'] ?: $item['item_name']));
    $spec = trim((string)($item['buy_spec_text'] ?: ($item['spec_text'] ?? '')));
    $st = $db->prepare("SELECT stock_item_id FROM stock_items
                        WHERE purchase_spec_id IS NULL AND d_id=? AND item_type=? AND location_id=? AND is_active=1 AND source='purchase' LIMIT 1");
    $st->execute([$name, $catId, $locId]);
    $sid = $st->fetchColumn();
    if ($sid) return (int)$sid;
    $lq = $db->prepare("SELECT location_code FROM stock_locations WHERE location_id=?");
    $lq->execute([$locId]);
    $locName = (string)($lq->fetchColumn() ?: '');
    $cost = ($item['unit_price'] ?? null) !== null ? (float)$item['unit_price'] : null;
    $db->prepare("INSERT INTO stock_items
        (d_id, d_setting_id, purchase_spec_id, item_type, storage_location, location_id, qty, unit_id, unit_cost,
         vendor_id, vendor_name, remark1, stock_date, is_active, source, Created_By)
        VALUES (?, NULL, NULL, ?, ?, ?, 0, ?, ?, ?, ?, ?, CURDATE(), 1, 'purchase', ?)")
       ->execute([$name, $catId, $locName, $locId,
                  $item['unit_id'] !== null ? (int)$item['unit_id'] : null, $cost,
                  $req['vendor_id'] ?: null, $req['vendor_name'] ?: null, $spec ?: null, $userId]);
    return (int)$db->lastInsertId();
}

/** 找出或建立採購品對應的 stock_items 列（同規格＋同儲位＝同一列） */
function purchase_find_or_create_stock_item(PDO $db, array $item, array $req, ?int $locationId, int $userId): int
{
    // 入庫要用「採購實際綁的料號」；採購沒綁才退回申請人當初挑的
    $specId = (int)($item['buy_spec_id'] ?? 0) ?: (int)($item['spec_id'] ?? 0);
    if ($specId <= 0) return purchase_find_or_create_stock_item_nospec($db, $item, $req, $locationId, $userId);

    $st = $db->prepare("SELECT s.spec_id, s.spec_code, s.spec_text, s.unit_id, s.location_id, i.item_name, i.category_id
                        FROM purchase_spec s JOIN purchase_item i ON i.item_id=s.item_id WHERE s.spec_id=?");
    $st->execute([$specId]);
    $spec = $st->fetch(PDO::FETCH_ASSOC);
    if (!$spec) throw new Exception('找不到採購品規格');

    $locId = $locationId ?: ($spec['location_id'] !== null ? (int)$spec['location_id'] : 0);
    if ($locId <= 0) throw new Exception('請指定入庫儲位');

    $st = $db->prepare("SELECT stock_item_id FROM stock_items
                        WHERE purchase_spec_id=? AND location_id=? AND is_active=1 LIMIT 1");
    $st->execute([$specId, $locId]);
    $sid = $st->fetchColumn();
    if ($sid) return (int)$sid;

    $locName = '';
    try {
        $st = $db->prepare("SELECT location_code FROM stock_locations WHERE location_id=?");
        $st->execute([$locId]);
        $locName = (string)($st->fetchColumn() ?: '');
    } catch (Throwable $e) {}

    $db->prepare("INSERT INTO stock_items
        (d_id, d_setting_id, purchase_spec_id, item_type, storage_location, location_id, qty, unit_id, unit_cost,
         vendor_id, vendor_name, remark1, stock_date, is_active, source, Created_By)
        VALUES (?, NULL, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, CURDATE(), 1, 'purchase', ?)")
       ->execute([
           $spec['spec_code'], $specId, ((int)($item['stock_category_id'] ?? 0) ?: (int)$spec['category_id']), $locName, $locId,
           $item['unit_id'] !== null ? (int)$item['unit_id'] : ($spec['unit_id'] !== null ? (int)$spec['unit_id'] : null),
           ($item['unit_price'] ?? null) !== null ? (float)$item['unit_price'] : null,
           $req['vendor_id'] ?: null, $req['vendor_name'] ?: null,
           trim($spec['item_name'] . ' ' . (string)$spec['spec_text']), $userId,
       ]);
    return (int)$db->lastInsertId();
}

/** 寫一筆庫存異動並同步 stock_items.qty，回傳 txn_id */
function purchase_write_txn(PDO $db, int $stockItemId, string $type, float $qty,
                            ?int $locId, array $opt, int $userId): int
{
    $st = $db->prepare("SELECT d_id, qty FROM stock_items WHERE stock_item_id=? FOR UPDATE");
    $st->execute([$stockItemId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new Exception('找不到庫存品項');
    $before = (float)$row['qty'];
    $delta  = ($type === 'out') ? -abs($qty) : abs($qty);
    $after  = $before + $delta;

    $db->prepare("INSERT INTO stock_transactions
        (stock_item_id, d_id, txn_type, txn_qty, qty_before, qty_after, location_to, location_to_id,
         location_from_id, unit_cost_snap, txn_date, remark, out_dept_id, out_user_id, Created_By)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
       ->execute([
           $stockItemId, $row['d_id'], $type, $delta, $before, $after,
           $opt['location_name'] ?? null,
           ($type === 'in') ? $locId : null,
           ($type === 'out') ? $locId : null,
           $opt['unit_cost'] ?? null,
           $opt['txn_date'] ?? date('Y-m-d'),
           $opt['remark'] ?? null,
           $opt['out_dept_id'] ?? null,
           $opt['out_user_id'] ?? null,
           $userId,
       ]);
    $txnId = (int)$db->lastInsertId();
    $db->prepare("UPDATE stock_items SET qty=?, Modified_By=? WHERE stock_item_id=?")
       ->execute([$after, $userId, $stockItemId]);
    return $txnId;
}

/* ============================================================
 * 附件（只存檔名，路徑現場組；鐵律5 / ai-rules/07）
 * ============================================================ */
function purchase_attach_dirs(PDO $db): array
{
    require_once __DIR__ . '/eg_env.php';
    $nas = purchase_setting($db, 'purchase_attach_nas_dir', eg_env_attach_sub('採購'));
    // 結尾補分隔符時要跟著路徑本身的風格：UNC（\\server\share\...）補反斜線，
    // 否則會組出 \\excellentnas\x\採購/PR001 這種混用路徑
    if (!preg_match('#[/\\\\]$#', $nas)) $nas .= (strpos($nas, '\\') !== false ? '\\' : '/');
    // 第二個回傳值保留是為了不動既有呼叫端的解構寫法；附件連結已改走 PHP 端點，不再使用它
    return [$nas, ''];
}

/**
 * 單一路徑解析點：所有下載/預覽/刪除都呼叫這裡。
 * 子資料夾＝單號（req_no 建立後不可改），temp 附件放 _temp 子資料夾。
 */
function purchase_att_path(PDO $db, array $att, ?string $reqNo = null): string
{
    [$nas] = purchase_attach_dirs($db);
    if ($reqNo === null) {
        $reqNo = '';
        if ((int)($att['req_id'] ?? 0) > 0) {
            $st = $db->prepare("SELECT req_no FROM purchase_request WHERE req_id=?");
            $st->execute([(int)$att['req_id']]);
            $reqNo = (string)($st->fetchColumn() ?: '');
        }
    }
    $sub = (($att['status'] ?? 'active') === 'temp' || $reqNo === '') ? '_temp' : $reqNo;
    return $nas . $sub . DIRECTORY_SEPARATOR . $att['file_name'];
}

/**
 * 附件連結一律走 PHP 端點串流，不再給瀏覽器直連 NAS。三個理由：
 *  1. UNC 路徑（\\server\share\...）瀏覽器從 http 頁面開不起來，只有走 PHP readfile 才讀得到；
 *     這樣 NAS 路徑就不必被「必須能被 Apache Alias 出去」綁住。
 *  2. 直連 URL 完全繞過權限檢查——知道網址的人不用登入就下載得到附件。
 *  3. 少一個「網頁讀取路徑」設定要維護，也就少一個填錯就整批附件連不到的地方。
 */
function purchase_att_url(PDO $db, array $att, ?string $reqNo = null): string
{
    return '../../src/store/Purchase_API.php?action=att_download&att_id=' . (int)$att['att_id'];
}

/** 串流一個附件實體檔（PDF/圖片直接在瀏覽器開，其餘下載） */
function purchase_att_stream(string $fullpath, string $downloadName, bool $inline = true): void
{
    if (!is_file($fullpath)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo '檔案不存在或 NAS 未連線：' . $fullpath;
        exit;
    }
    $ext = strtolower(pathinfo($fullpath, PATHINFO_EXTENSION));
    $inlineTypes = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg',
                    'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp',
                    'txt' => 'text/plain; charset=utf-8'];
    header_remove('Content-Type');
    if ($inline && isset($inlineTypes[$ext])) {
        header('Content-Type: ' . $inlineTypes[$ext]);
        header('Content-Disposition: inline; filename="' . rawurlencode($downloadName) . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
    } else {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . rawurlencode($downloadName) . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
    }
    header('Content-Length: ' . filesize($fullpath));
    readfile($fullpath);
    exit;
}

/** 懶惰清除：刪掉過期的 temp 附件（實體檔＋DB 列）。列表 action 順路呼叫。 */
function purchase_purge_expired_temp(PDO $db): void
{
    try {
        $rows = $db->query("SELECT att_id, req_id, file_name, status FROM purchase_attachment
                            WHERE status='temp' AND expire_at IS NOT NULL AND expire_at < NOW()")->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return;
        foreach ($rows as $r) {
            $fp = purchase_att_path($db, $r, '');
            if (is_file($fp)) @unlink($fp);
        }
        $in = implode(',', array_map(fn($r) => (int)$r['att_id'], $rows));
        $db->exec("DELETE FROM purchase_attachment WHERE att_id IN ($in)");
    } catch (Throwable $e) {}
}

/** temp 轉正：搬檔到單號資料夾並改 status（在主單存檔的同一筆交易內呼叫） */
function purchase_commit_temp_atts(PDO $db, array $attIds, int $reqId, string $reqNo, int $userId): void
{
    $attIds = array_values(array_filter(array_map('intval', $attIds)));
    if (!$attIds) return;
    [$nas] = purchase_attach_dirs($db);
    $destDir = $nas . $reqNo;
    if (!is_dir($destDir) && !@mkdir($destDir, 0777, true)) throw new Exception('無法建立附件目錄：' . $destDir);
    $in = implode(',', array_fill(0, count($attIds), '?'));
    $st = $db->prepare("SELECT att_id, file_name FROM purchase_attachment
                        WHERE att_id IN ($in) AND user_id=? AND status='temp'");
    $st->execute(array_merge($attIds, [$userId]));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $src = $nas . '_temp' . DIRECTORY_SEPARATOR . $a['file_name'];
        $dst = $destDir . DIRECTORY_SEPARATOR . $a['file_name'];
        if (is_file($src)) @rename($src, $dst);
        $db->prepare("UPDATE purchase_attachment SET req_id=?, status='active', expire_at=NULL WHERE att_id=?")
           ->execute([$reqId, (int)$a['att_id']]);
    }
}

} // PURCHASE_LIB_LOADED

/**
 * 把指定品項拆成一張新單（沿用申請人／用途／申請後簽核紀錄）。詢價簽核時最高主管選「退回重新詢價」或「不採購」用。
 * @param string $status 新單狀態：submitted＝回到待詢價，canceled＝不採購
 * @return string 新單單號
 */
function purchase_split_items(PDO $db, int $reqId, array $iids, string $status, int $uid, string $reason = ''): string
{
    $no = purchase_next_req_no($db);
    $pc = implode(', ', purchase_purpose_cols());
    $db->prepare("INSERT INTO purchase_request (req_no, title, dept_id, dept_name, requester_id, requester_name, need_date, reason, apply_date,
                  $pc, designated_vendor_id, designated_vendor_name, is_urgent, status, approved_at, reject_reason,
                  top_waived_by, top_waived_name, top_waived_at, proxy_by_id, proxy_by_name, Created_By, split_from_req_id)
                  SELECT ?, title, dept_id, dept_name, requester_id, requester_name, need_date, reason, apply_date,
                  $pc, designated_vendor_id, designated_vendor_name, is_urgent, ?, approved_at, ?,
                  top_waived_by, top_waived_name, top_waived_at, proxy_by_id, proxy_by_name, ?, req_id
                  FROM purchase_request WHERE req_id=?")
       ->execute([$no, $status, $reason !== '' ? $reason : null, $uid, $reqId]);
    $newId = (int)$db->lastInsertId();
    $in = implode(',', array_fill(0, count($iids), '?'));
    $mv = array_merge([$newId, $reqId], $iids);
    $db->prepare("UPDATE purchase_request_item SET req_id=? WHERE req_id=? AND pr_item_id IN ($in)")->execute($mv);
    $db->prepare("UPDATE purchase_sign_note SET req_id=? WHERE req_id=? AND pr_item_id IN ($in)")->execute($mv);
    $db->prepare("DELETE FROM purchase_quote_item WHERE pr_item_id IN ($in)")->execute($iids);
    $db->prepare("INSERT INTO approval_record (module, entity_id, level, status, submitted_by, submitted_by_name, submitted_at,
                  approver_id, approver_name, note, decided_at)
                  SELECT module, ?, level, status, submitted_by, submitted_by_name, submitted_at, approver_id, approver_name, note, decided_at
                  FROM approval_record WHERE module='purchase' AND entity_id=? AND level IN ('S1','S2')")
       ->execute([$newId, $reqId]);
    purchase_retitle($db, $newId); purchase_retitle($db, $reqId);
    return $no;
}

/** 拆單／分組後重組標題：直接列出該單全部品項名稱（不加用途前綴） */
function purchase_retitle(PDO $db, int $reqId): void
{
    $n = $db->prepare("SELECT item_name FROM purchase_request_item WHERE req_id=? ORDER BY sort_order, pr_item_id");
    $n->execute([$reqId]);
    $names = array_values(array_filter(array_map('trim', $n->fetchAll(PDO::FETCH_COLUMN))));
    if (!$names) return;
    $db->prepare("UPDATE purchase_request SET title=? WHERE req_id=?")->execute([mb_substr(implode('、', $names), 0, 120), $reqId]);
}
