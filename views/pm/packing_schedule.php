<?php
// c:\MAMP\htdocs\EGsystem\views\pm\packing_schedule.php
// 包裝排程與檢驗回報頁（獨立於待加工排程 process_schedule_NOW.php）
include_once '../../src/common/_config.php';
include "../../src/common/DBConnection.php";
require_once __DIR__ . '/../../src/common/role_features_helper.php';
require_once __DIR__ . '/../../src/common/confirm_password_lib.php';
require_once __DIR__ . '/../../src/common/packing_notify.php';
require_once __DIR__ . '/../../src/common/people_lib.php';
require_once __DIR__ . '/../../src/common/org_role_lib.php';
require_once __DIR__ . '/../../src/common/qa_abnormal_lib.php'; // 報廐扣減唯一實作 qab_bom_scrap_qty()（2026-09-24）
require_once __DIR__ . '/../../src/common/packing_process_lib.php'; // 「是不是包裝製程」的唯一實作 pk_packing_process_nos()（2026-09-24）
require_once __DIR__ . '/../../src/common/asdoc_lib.php'; // 已結案檢驗表列印：AS 文件編號綁定（ai-rules/16 一之三，2026-09-24）
require_once __DIR__ . '/../../src/common/print_log_lib.php'; // 列印紀錄（ai-rules/23）
require_once __DIR__ . '/../../src/common/stock_inbound_lib.php'; // 待入庫清單（與庫存管理入庫單共用，2026-11-17）
require_once __DIR__ . '/../../src/common/position_history_lib.php'; // 圖章部門/職稱依業務日期回推（ai-rules/22）
require_once __DIR__ . '/../../src/common/nationality_lib.php'; // 介面語系：越南籍員工以越南文為主（2026-11-30）

ini_set('display_errors', 1);
error_reporting(E_ALL);

if (session_status() == PHP_SESSION_NONE) {
    session_start();
}

// 登入檢查（相容 AJAX）
if (!isset($_SESSION['user_id']) && !isset($_SESSION['id'])) {
    $is_ajax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest')
        || isset($_POST['action']);
    if ($is_ajax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => '連線逾時，請重新登入', 'timeout' => true]);
        exit;
    }
    echo "<script>alert('連線逾時，請重新登入'); window.location.href='../../index.php';</script>";
    exit;
}

$db = new DBConnection();
$pdo = $db->getPDO();
$user_id = trim($_SESSION['user_id'] ?? $_SESSION['id'] ?? '');

// 取得使用者中文名
$user_cname = trim($_SESSION['user_cname'] ?? $_SESSION['userName'] ?? '');
// 一律以資料庫 user.user_cname 為準：session 的 userName 其實是登入帳號（如「501」），直接當姓名會把帳號寫進包裝人員／檢驗人員
if ($user_id) {
    try {
        $stmt_u = $pdo->prepare("SELECT user_cname FROM user WHERE id = ? LIMIT 1");
        $stmt_u->execute([$user_id]);
        $r = $stmt_u->fetch(PDO::FETCH_ASSOC);
        if ($r && trim($r['user_cname']) !== '') $user_cname = trim($r['user_cname']);
    } catch (Exception $e) { /* ignore */ }
}
if ($user_cname === '') $user_cname = $user_id ?: '未知';

// =============================================================================
// 資料表初始化（不存在則建立）
// =============================================================================

// 包裝製程編號設定（可多選）
$pdo->exec("CREATE TABLE IF NOT EXISTS pm_packing_process_setting (
    id INT AUTO_INCREMENT PRIMARY KEY COMMENT '主鍵',
    process_no INT NOT NULL COMMENT '認定為包裝的製程編號，對應 process_no.ProcessNo',
    created_by VARCHAR(11) NULL COMMENT '建立人員',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP COMMENT '建立時間',
    UNIQUE KEY uk_process_no (process_no)
) COMMENT='包裝排程：認定為包裝的製程編號設定（可多選）'");

// 補登可指定包裝人員時，供挑選的部門範圍設定（可多選，各部門一律含底下子部門；空＝不限制，全公司皆可選）
$pdo->exec("CREATE TABLE IF NOT EXISTS pm_packing_packer_dept_setting (
    id INT AUTO_INCREMENT PRIMARY KEY COMMENT '主鍵',
    dept_id INT NOT NULL COMMENT '認定為包裝人員候選範圍的部門，對應 department.id（含子部門）',
    created_by VARCHAR(11) NULL COMMENT '建立人員',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP COMMENT '建立時間',
    UNIQUE KEY uk_dept_id (dept_id)
) COMMENT='包裝排程：補登可指定包裝人員的部門範圍設定（可多選，含子部門）'");

// 包裝排程手動緊急性與拖曳排序（獨立於待加工 bom_ing.processing_sequence / bom.priority_type）
$pdo->exec("CREATE TABLE IF NOT EXISTS pm_packing_priority (
    bom_ing_fid INT PRIMARY KEY COMMENT '對應 bom_ing.bom_ing_fid',
    priority_type VARCHAR(2) NULL COMMENT 'null=一般 U=急件 E=特急（手動覆寫，僅作用於包裝排程）',
    sort_seq INT NULL COMMENT '手動拖曳排序序號（越小越前面）',
    updated_by VARCHAR(11) NULL COMMENT '最後修改人員',
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '最後修改時間'
) COMMENT='包裝排程：手動緊急性與拖曳排序'");

// 補上 qc_packing_inspection.bom_ing_fid（與 inspection_result_entry.php 預期結構一致）
try {
    $colChk = $pdo->query("SHOW COLUMNS FROM qc_packing_inspection LIKE 'bom_ing_fid'");
    if ($colChk && $colChk->rowCount() == 0) {
        $pdo->exec("ALTER TABLE qc_packing_inspection ADD COLUMN bom_ing_fid INT NULL COMMENT '主要關聯BOM (對應 bom_ing.bom_ing_fid)' AFTER packing_inspection_id");
        $pdo->exec("ALTER TABLE qc_packing_inspection ADD INDEX idx_pki_bom_ing_fid (bom_ing_fid)");
    }
} catch (Exception $e) { /* 忽略：資料表不存在時由 inspection 頁建立 */ }

// 欄位不存在才新增（重複執行安全）。ADD COLUMN 沒有 IF NOT EXISTS，所有 ALTER 都走這支。
if (!function_exists('pk_ensure_column')) {
    function pk_ensure_column(PDO $pdo, string $table, string $col, string $addSql): void {
        try {
            $chk = $pdo->query("SHOW COLUMNS FROM `$table` LIKE " . $pdo->quote($col));
            if ($chk && $chk->rowCount() == 0) {
                $pdo->exec("ALTER TABLE `$table` ADD COLUMN $addSql");
            }
        } catch (Exception $e) { /* 資料表不存在時忽略 */ }
    }
}
if (!function_exists('pk_ensure_index')) {
    function pk_ensure_index(PDO $pdo, string $table, string $idxName, string $addSql): void {
        try {
            $chk = $pdo->query("SHOW INDEX FROM `$table` WHERE Key_name = " . $pdo->quote($idxName));
            if ($chk && $chk->rowCount() == 0) {
                $pdo->exec("ALTER TABLE `$table` ADD $addSql");
            }
        } catch (Exception $e) { /* 忽略 */ }
    }
}

// qc_packing_inspection 擴充：支援「暫存/結案」狀態機、分批出貨與入庫、管理員補登（2026-09-23）
pk_ensure_column($pdo, 'qc_packing_inspection', 'status',        "status VARCHAR(10) NOT NULL DEFAULT 'closed' COMMENT '包裝紀錄狀態:open=暫存中可續編 closed=已結案鎖定（既有舊資料一律視為已結案）' AFTER judgement");
pk_ensure_column($pdo, 'qc_packing_inspection', 'bom',           "bom VARCHAR(30) NULL COMMENT '快照:製令號碼(對應bom.bom)，供補登搜尋與結案清單篩選' AFTER bom_ing_fid");
pk_ensure_column($pdo, 'qc_packing_inspection', 'part_no',       "part_no VARCHAR(30) NULL COMMENT '快照:料號(對應d_setting.D_Setting_Id)，供結案清單篩選' AFTER customer_name");
pk_ensure_column($pdo, 'qc_packing_inspection', 'bom_total_qty', "bom_total_qty INT NULL COMMENT '快照:BOM總數(bom.sqty)，因BOM可能分批送到包裝，此欄與order_qty意義不同' AFTER order_qty");
pk_ensure_column($pdo, 'qc_packing_inspection', 'ship_now_qty',  "ship_now_qty INT NOT NULL DEFAULT 0 COMMENT '本次直接出貨數量（勾選直接出貨才會有值）' AFTER ok_qty");
pk_ensure_column($pdo, 'qc_packing_inspection', 'warehouse_qty', "warehouse_qty INT NULL COMMENT '本次實際入庫數量' AFTER ship_now_qty");
pk_ensure_column($pdo, 'qc_packing_inspection', 'is_full_shipment', "is_full_shipment TINYINT(1) NOT NULL DEFAULT 0 COMMENT '是否勾選直接出貨' AFTER warehouse_qty");
pk_ensure_column($pdo, 'qc_packing_inspection', 'storage_method', "storage_method VARCHAR(20) NULL COMMENT '成品入庫方式:direct/pallet，全部直接出貨(無剩餘入庫量)時可空白' AFTER is_full_shipment");
pk_ensure_column($pdo, 'qc_packing_inspection', 'pallet_qty',    "pallet_qty INT NULL COMMENT '棧板數（storage_method=pallet時）' AFTER storage_method");
pk_ensure_column($pdo, 'qc_packing_inspection', 'packer_id',     "packer_id INT NULL COMMENT '包裝人員 user.id（補登用；一般填寫仍以packer文字快照為準）' AFTER packer");
pk_ensure_column($pdo, 'qc_packing_inspection', 'inspector_id',  "inspector_id INT NULL COMMENT '檢驗人員 user.id（一般填寫與補登皆可指定；inspector文字為快照）' AFTER inspector");
pk_ensure_column($pdo, 'qc_packing_inspection', 'is_backfill',   "is_backfill TINYINT(1) NOT NULL DEFAULT 0 COMMENT '管理員補登舊資料=1' AFTER remark");
pk_ensure_column($pdo, 'qc_packing_inspection', 'backfill_by',   "backfill_by INT NULL COMMENT '補登操作人 user.id' AFTER is_backfill");
pk_ensure_column($pdo, 'qc_packing_inspection', 'backfill_at',   "backfill_at DATETIME NULL COMMENT '補登操作時間' AFTER backfill_by");
pk_ensure_column($pdo, 'qc_packing_inspection', 'closed_by',     "closed_by INT NULL COMMENT '完成包裝(結案)操作人 user.id' AFTER backfill_at");
pk_ensure_column($pdo, 'qc_packing_inspection', 'closed_at',     "closed_at DATETIME NULL COMMENT '完成包裝(結案)時間' AFTER closed_by");
pk_ensure_column($pdo, 'qc_packing_inspection', 'updated_by',    "updated_by INT NULL COMMENT '最後修改人 user.id' AFTER updated_at");
pk_ensure_column($pdo, 'qc_packing_inspection', 'edit_note',     "edit_note VARCHAR(255) NULL COMMENT '已結案紀錄由管理員解鎖修改時的原因（最後一次）' AFTER updated_by");
pk_ensure_index($pdo, 'qc_packing_inspection', 'idx_pki_status', "INDEX idx_pki_status (bom_ing_fid, status)");
pk_ensure_index($pdo, 'qc_packing_inspection', 'idx_pki_bom',    "INDEX idx_pki_bom (bom)");
pk_ensure_index($pdo, 'qc_packing_inspection', 'idx_pki_insdate', "INDEX idx_pki_insdate (inspection_date)");

// 既有資料（本次改版前寫入的）一律視為已結案：status 預設值已是 'closed'，這裡只需確保欄位不是 NULL（保險）
try { $pdo->exec("UPDATE qc_packing_inspection SET status='closed' WHERE status IS NULL OR status=''"); } catch (Exception $e) {}

// =============================================================================
// 包裝日期編號（2026-10-05 使用者交辦）：格式＝前綴＋包裝日期(YYYYMMDD)＋當天流水號，
// 例 PK20161005001。只在第一次結案(status 由非 closed 變成 closed)時配發並永久保留，
// 不因之後解鎖修改或編碼規則被管理員改掉而重新產生——「調整編碼原則不溯及既往」就是靠
// 「只在尚未配號時才配號」這一條規則天然達成，不必另外記一份「生效前/後」的時間點。
// =============================================================================
pk_ensure_column($pdo, 'qc_packing_inspection', 'pack_no', "pack_no VARCHAR(20) NULL COMMENT '包裝日期編號(結案當下依當時編碼規則產生，一經產生不受後續規則修改影響)' AFTER closed_at");
pk_ensure_index($pdo, 'qc_packing_inspection', 'idx_pki_packno', "UNIQUE INDEX idx_pki_packno (pack_no)");

// 包裝日期編號的每日流水號計數器（同一天不論用哪一種前綴規則，流水號一律連續不重置）
$pdo->exec("CREATE TABLE IF NOT EXISTS pm_packing_no_seq (
    seq_date DATE PRIMARY KEY COMMENT '包裝日期',
    last_no  INT NOT NULL DEFAULT 0 COMMENT '當天已配發的最後一個流水號'
) COMMENT='包裝日期編號流水號計數器'");

// 編碼原則（管理員可改，僅影響「之後才結案」的新紀錄）：前綴文字＋流水號位數，皆有合理預設值
function pk_packno_rule(PDO $pdo): array {
    $def = ['prefix' => 'PK', 'digits' => 3];
    try {
        $st = $pdo->prepare("SELECT param_value FROM system_parameters WHERE param_group='PACKING_SCHEDULE' AND param_key='pack_no_rule' LIMIT 1");
        $st->execute();
        $v = $st->fetchColumn();
        if ($v === false) return $def;
        $r = json_decode($v, true);
        if (!is_array($r)) return $def;
        $prefix = isset($r['prefix']) ? trim((string)$r['prefix']) : $def['prefix'];
        $digits = isset($r['digits']) ? (int)$r['digits'] : $def['digits'];
        if ($prefix === '') $prefix = $def['prefix'];
        if ($digits < 1 || $digits > 6) $digits = $def['digits'];
        return ['prefix' => $prefix, 'digits' => $digits];
    } catch (Throwable $e) { return $def; }
}
function pk_packno_rule_save(PDO $pdo, string $prefix, int $digits, string $by): void {
    $prefix = trim($prefix);
    if ($prefix === '') throw new Exception('編號前綴不可空白');
    if (!preg_match('/^[A-Za-z0-9]{1,10}$/', $prefix)) throw new Exception('編號前綴只能是英數字，最多10字');
    if ($digits < 1 || $digits > 6) throw new Exception('流水號位數需在 1~6 之間');
    $upd = $pdo->prepare("INSERT INTO system_parameters (param_group, param_key, param_value, description, updated_by)
                           VALUES ('PACKING_SCHEDULE', 'pack_no_rule', ?, '包裝日期編號：前綴與流水號位數（不溯及既往，僅影響之後才結案的紀錄）', ?)
                           ON DUPLICATE KEY UPDATE param_value = VALUES(param_value), updated_by = VALUES(updated_by)");
    $upd->execute([json_encode(['prefix' => $prefix, 'digits' => $digits]), $by]);
}

// 配發一個包裝日期編號；$ymd 指定要用哪一天（即該筆紀錄的檢驗日期，補登歷史資料時可能是過去日期），
// 預設今天。與 qab_scrap_alloc() 同一套做法：INSERT IGNORE 建當日列 + SELECT…FOR UPDATE 鎖住配號，
// 杜絕並發撞號；呼叫端必須已在交易內（本頁唯一呼叫點 save_result 本身就有 beginTransaction）。
function pk_packno_alloc(PDO $pdo, ?string $ymd = null): string {
    $dateSql = $ymd ?: date('Y-m-d');
    $pdo->prepare("INSERT IGNORE INTO pm_packing_no_seq (seq_date, last_no) VALUES (?, 0)")->execute([$dateSql]);
    $sel = $pdo->prepare("SELECT last_no FROM pm_packing_no_seq WHERE seq_date = ? FOR UPDATE");
    $sel->execute([$dateSql]);
    $next = (int)$sel->fetchColumn() + 1;
    $pdo->prepare("UPDATE pm_packing_no_seq SET last_no = ? WHERE seq_date = ?")->execute([$next, $dateSql]);
    $rule = pk_packno_rule($pdo);
    $ymdCompact = str_replace('-', '', $dateSql);
    return $rule['prefix'] . $ymdCompact . str_pad((string)$next, $rule['digits'], '0', STR_PAD_LEFT);
}

// 包裝外觀檢驗「預設模板」（全系統一份）
$pdo->exec("CREATE TABLE IF NOT EXISTS pm_packing_appearance_template (
    id INT AUTO_INCREMENT PRIMARY KEY COMMENT '主鍵',
    item_name VARCHAR(255) NOT NULL COMMENT '檢驗項目',
    standard_text VARCHAR(255) NULL COMMENT '方式/工具/標準',
    sort_order INT DEFAULT 0 COMMENT '排序',
    updated_by VARCHAR(11) NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) COMMENT='包裝外觀檢驗預設模板（全系統共用）'");

// 包裝外觀檢驗「料號專用」項目（以 d_setting.d_id 為單位，有專用即覆蓋預設）
$pdo->exec("CREATE TABLE IF NOT EXISTS pm_packing_appearance_item (
    id INT AUTO_INCREMENT PRIMARY KEY COMMENT '主鍵',
    d_id INT NOT NULL COMMENT '料號版本 (d_setting.d_id)',
    item_name VARCHAR(255) NOT NULL COMMENT '檢驗項目',
    standard_text VARCHAR(255) NULL COMMENT '方式/工具/標準',
    sort_order INT DEFAULT 0 COMMENT '排序',
    created_by VARCHAR(11) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ppai_d_id (d_id)
) COMMENT='包裝外觀檢驗料號專用項目'");

// 首次建立時，若預設模板為空則放入常用項目（可自行編輯/刪除）
try {
    $cnt = (int)$pdo->query("SELECT COUNT(*) FROM pm_packing_appearance_template")->fetchColumn();
    if ($cnt === 0) {
        $seed = [
            ['外觀(刮傷/碰傷)', '目視'],
            ['毛邊/銳角', '目視/手觸'],
            ['防銹處理', '目視'],
            ['標示(料號/數量)', '目視核對'],
            ['數量', '計數'],
        ];
        $ins = $pdo->prepare("INSERT INTO pm_packing_appearance_template (item_name, standard_text, sort_order, updated_by) VALUES (?, ?, ?, 'System')");
        foreach ($seed as $i => $s) {
            $ins->execute([$s[0], $s[1], $i]);
        }
    }
} catch (Exception $e) { /* ignore */ }

// 取得目前設定的包裝製程編號——唯一實作在 packing_process_lib.php 的 pk_packing_process_nos()，
// 這裡保留同名薄包裝，本頁其餘程式碼不必逐一改呼叫點。
function get_packing_process_nos(PDO $pdo): array
{
    return pk_packing_process_nos($pdo);
}

// 目前設定的「可選包裝人員／檢驗人員」部門（未展開子部門，設定畫面用）
// 同一份範圍同時管兩個角色：包裝人員(packer_id) 與 檢驗人員(inspector_id)，
// 不另開第二份設定（鐵律4：兩份範圍遲早對不起來）
function get_packing_packer_dept_ids(PDO $pdo): array
{
    $rows = $pdo->query("SELECT dept_id FROM pm_packing_packer_dept_setting ORDER BY dept_id")->fetchAll(PDO::FETCH_COLUMN);
    return array_map('intval', $rows);
}

// 展開含子部門後、實際可選為包裝人員／檢驗人員的部門 id（空陣列＝未設定限制，全公司皆可選）
function get_packing_packer_allowed_dept_ids(PDO $pdo): array
{
    $depts = get_packing_packer_dept_ids($pdo);
    if (!$depts) return [];
    $out = [];
    foreach ($depts as $d) $out = array_merge($out, eg_dept_subtree_ids($pdo, $d));
    return array_values(array_unique(array_map('intval', $out)));
}

// 管理員設定的「預設檢驗人員」（user.id），未設定回 null。
// 一般填寫與補登都會優先帶入這個人（使用者可在表單上改選其他人）；補登時嚴禁自動把正在
// 操作補登的人記成檢驗人員，故補登新建紀錄若未明確指定又沒有這個設定值，直接擋下要求補齊
// ——見 save_result 的 $isBackfill 分支；一般填寫沒有設定值時才退回預設本人。
function pk_default_inspector_id(PDO $pdo): ?int
{
    $st = $pdo->prepare("SELECT param_value FROM system_parameters WHERE param_group='PACKING_SCHEDULE' AND param_key='default_inspector_id' LIMIT 1");
    $st->execute();
    $v = $st->fetchColumn();
    if ($v === false) return null;
    $id = (int)json_decode($v, true);
    return $id > 0 ? $id : null;
}

// 「預設檢驗人員」設定值的完整資料（id＋姓名），查不到人回 null——與 pk_default_inspector_id()
// 分開是因為多處要用到姓名（存檔快照、settings 讀取），只放一處查詢避免規則走鐘
function pk_default_inspector_info(PDO $pdo): ?array
{
    $defId = pk_default_inspector_id($pdo);
    if (!$defId) return null;
    $du = $pdo->prepare("SELECT id, user_cname FROM `user` WHERE id = ? LIMIT 1");
    $du->execute([$defId]);
    $dr = $du->fetch(PDO::FETCH_ASSOC);
    return $dr ? ['id' => (int)$dr['id'], 'name' => $dr['user_cname']] : null;
}

// =============================================================================
// 已結案檢驗表列印（2026-09-24 使用者交辦）：AS 文件編號綁定走全站共用 asdoc_lib（ai-rules/16 一之三），
// 一次列印工作只對應一張檢驗表，可安全用 @page @bottom-right（ai-rules/16 三之三）；批次列印依目前篩選
// 結果逐筆各自開視窗排隊（三之五）；版次依該筆紀錄自己的「檢驗日期」回推（三之四）。
// =============================================================================
define('PACKING_INSP_ASDOC_MODULE', 'packing_insp');
define('PACKING_LABEL_ASDOC_MODULE', 'packing_label'); // 包裝標籤（70x50mm）頁尾右下 AS 編號綁定

/** 首次啟用時預設綁定 3-SM-01-01（使用者指定），僅在「這個模組代碼完全還沒有任何設定值」時才寫入一次；
 *  管理員之後在「檢驗表列印設定」改過（含改成 0＝解除綁定），system_parameters 就已經有列，不會再被蓋回來。
 *  用 doc_no 查找而非寫死 id：AS 文件的 id 不保證每套環境相同，doc_no 才是使用者實際認得的編號。 */
function pk_asdoc_ensure_default(PDO $pdo): void {
    try {
        $st = $pdo->prepare("SELECT id FROM system_parameters WHERE param_group='AS_DOC_BIND' AND param_key=? LIMIT 1");
        $st->execute([PACKING_INSP_ASDOC_MODULE]);
        if ($st->fetchColumn()) return; // 已有設定值（含使用者主動清空為未綁定），不覆蓋
        $d = $pdo->prepare("SELECT id FROM as_document WHERE doc_no=? AND is_deleted=0 ORDER BY id DESC LIMIT 1");
        $d->execute(['3-SM-01-01']);
        $defId = (int)($d->fetchColumn() ?: 0);
        if ($defId) eg_asdoc_save($pdo, PACKING_INSP_ASDOC_MODULE, $defId, 'system');
    } catch (Throwable $e) { /* 綁定失敗不擋頁面，僅列印時抬頭/編號留白 */ }
}
pk_asdoc_ensure_default($pdo);

/** 列印大標題＝本公司公司全名（發票用），唯一來源 customer_list.is_own_company=1，禁寫死（ai-rules/16 第一節） */
function pk_company_name(PDO $pdo): string {
    try {
        $r = $pdo->query("SELECT customer_full, customer FROM customer_list WHERE is_own_company=1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($r) return trim((string)($r['customer_full'] ?: $r['customer']));
    } catch (Throwable $e) {}
    return '';
}

/** 圖章上的部門／職稱：依「業務日期」回推當時職務（ai-rules/22；沒補登過異動的人＝現況），查無回空字串。 */
function pk_person_asof(PDO $pdo, int $userId, ?string $date): array {
    $out = ['dept' => '', 'position' => ''];
    if (!$userId) return $out;
    try {
        $snap = eg_position_snapshot_at($pdo, $userId, $date ?: date('Y-m-d'));
        if (!$snap) return $out;
        $row = null;
        foreach ($snap as $r) { if (!empty($r['is_main'])) { $row = $r; break; } }
        if (!$row) $row = $snap[0];
        $out['dept'] = (string)($row['department_name'] ?? '');
        $out['position'] = (string)($row['position_name'] ?? '');
        return $out;
    } catch (Throwable $e) { return $out; }
}

// =============================================================================
// 權限（module='packing_schedule'）：一般包裝填寫維持既有開放（不因本次新增角色而鎖死既有使用者）
// 僅新增的管理性功能（補登舊資料／解鎖修改已結案紀錄／角色與功能設定）才需要下列功能碼；
// 角色的建立與功能碼勾選在本頁「角色與功能設定」跳窗操作（呼叫共用 Roles_API.php），
// 角色與使用者的對應仍統一在 user_permissions.php 指派（鐵律4：不另開第二套指派介面）
// =============================================================================
$pk_uid = (int)$user_id;
$pk_features = rf_load_user_features($pdo, $pk_uid);
$PK_CAN_BACKFILL = rf_has_feature($pk_features, 'pk_backfill');
$PK_CAN_BACKFILL_PACKER = rf_has_feature($pk_features, 'pk_backfill_change_packer');
$PK_CAN_ADMIN = rf_has_feature($pk_features, 'pk_admin');
// 按鈕級功能碼（pk_admin 視同全部具備，既有管理員不受影響）
$PK_CAN_SETTING = $PK_CAN_ADMIN || rf_has_feature($pk_features, 'pk_setting');           // 包裝製程設定
$PK_CAN_TEMPLATE = $PK_CAN_ADMIN || rf_has_feature($pk_features, 'pk_template');         // 外觀檢驗模板
$PK_CAN_PRINTSET = $PK_CAN_ADMIN || rf_has_feature($pk_features, 'pk_print_setting');    // 標籤／檢驗表列印設定
$PK_CAN_UNLOCK = $PK_CAN_ADMIN || rf_has_feature($pk_features, 'pk_unlock');             // 解鎖修改已結案紀錄
$PK_CAN_ROLE = $PK_CAN_ADMIN || rf_has_feature($pk_features, 'pk_role');                 // 角色與功能設定
// 頁首顯示目前登入者在本頁（module=packing_schedule）被指派的角色
$PK_ROLE_LABEL = '一般使用者';
try {
    $rq = $pdo->prepare("SELECT r.role_name FROM user_roles ur JOIN roles r ON r.role_id = ur.role_id WHERE ur.user_id = ? AND r.module = 'packing_schedule' ORDER BY r.role_id");
    $rq->execute([$pk_uid]);
    $rn = $rq->fetchAll(PDO::FETCH_COLUMN);
    if ($rn) $PK_ROLE_LABEL = implode('、', $rn);
    elseif ($PK_CAN_ADMIN) $PK_ROLE_LABEL = '管理者';
} catch (Throwable $e) {}
// 新增的三個功能碼（2026-11-19）：調整待包裝順序／印標籤＝有權限才可（管理員、或完全沒被指派本頁角色者維持原本全開；
// 既有角色已一次補上這兩個功能碼，所以現有使用者行為不變，管理員之後可在「角色與功能設定」取消勾選）
// 唯讀＝限制型功能碼：勾了就不能暫存／完成包裝／調整順序與緊急性（管理員不受限）
$pkHasRole = !empty($rn);
$PK_READONLY = !$PK_CAN_ADMIN && rf_has_feature($pk_features, 'pk_readonly');
$PK_CAN_REORDER = !$PK_READONLY && ($PK_CAN_ADMIN || !$pkHasRole || rf_has_feature($pk_features, 'pk_reorder'));
$PK_CAN_LABEL = $PK_CAN_ADMIN || !$pkHasRole || rf_has_feature($pk_features, 'pk_label');

// =============================================================================
// 後端 API
// =============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    try {
        $action = $_POST['action'];
        // 唯讀角色／無權限的後端擋下（鐵律8：不能只靠前端藏按鈕）
        if ($PK_READONLY && in_array($action, ['save_result', 'set_priority', 'save_sort', 'save_template', 'save_custom_items', 'copy_template_to_custom', 'delete_custom'], true)) {
            echo json_encode(['success' => false, 'message' => '你的角色為唯讀，無法執行此操作']); exit;
        }
        if ($action === 'save_sort' && !$PK_CAN_REORDER) { echo json_encode(['success' => false, 'message' => '沒有調整待包裝順序的權限']); exit; }
        if ($action === 'get_label_data' && !$PK_CAN_LABEL) { echo json_encode(['success' => false, 'message' => '沒有列印標籤的權限']); exit; }

        // 1. 取得所有製程編號（供多選設定）
        if ($action === 'list_processes') {
            $rows = $pdo->query("SELECT ProcessNo, ProcessName FROM process_no ORDER BY ProcessNo")->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(['success' => true, 'data' => $rows]);
            exit;
        }

        // 2. 取得目前包裝製程設定
        if ($action === 'get_packing_setting') {
            echo json_encode(['success' => true, 'process_nos' => get_packing_process_nos($pdo)]);
            exit;
        }

        // 3. 儲存包裝製程設定（多選）
        if ($action === 'save_packing_setting') {
            if (!$PK_CAN_SETTING) throw new Exception('無權限，僅管理員可設定');
            $nos = $_POST['process_nos'] ?? [];
            if (!is_array($nos)) $nos = [];
            $nos = array_values(array_unique(array_map('intval', $nos)));
            $pdo->beginTransaction();
            $pdo->exec("DELETE FROM pm_packing_process_setting");
            if (!empty($nos)) {
                $ins = $pdo->prepare("INSERT INTO pm_packing_process_setting (process_no, created_by) VALUES (?, ?)");
                foreach ($nos as $n) {
                    $ins->execute([$n, $user_id]);
                }
            }
            $pdo->commit();
            echo json_encode(['success' => true]);
            exit;
        }

        // 3a. 取得全部部門（供「可選包裝人員部門」設定的多選清單）
        if ($action === 'list_departments') {
            $rows = $pdo->query("SELECT id, name, level FROM department ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(['success' => true, 'data' => $rows]);
            exit;
        }

        // 3b. 取得目前「補登可指定包裝人員」的部門設定
        if ($action === 'get_packer_dept_setting') {
            echo json_encode(['success' => true, 'dept_ids' => get_packing_packer_dept_ids($pdo)]);
            exit;
        }

        // 3c. 儲存「補登可指定包裝人員」的部門設定（可多選，含子部門；空＝不限制，僅管理員可設）
        if ($action === 'save_packer_dept_setting') {
            if (!$PK_CAN_SETTING) throw new Exception('無權限，僅管理員可設定');
            $ids = $_POST['dept_ids'] ?? [];
            if (!is_array($ids)) $ids = [];
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
            $pdo->beginTransaction();
            $pdo->exec("DELETE FROM pm_packing_packer_dept_setting");
            if (!empty($ids)) {
                $ins = $pdo->prepare("INSERT INTO pm_packing_packer_dept_setting (dept_id, created_by) VALUES (?, ?)");
                foreach ($ids as $d) {
                    $ins->execute([$d, $user_id]);
                }
            }
            $pdo->commit();
            echo json_encode(['success' => true]);
            exit;
        }

        // 3d. 取得「補登預設檢驗人員」設定（讀取不卡管理員：補登表單要即時帶出這個人是誰，
        //    卡了一般補登人員就永遠看不到預設值＝ai-rules/18 鐵則9 同一種道理）
        if ($action === 'get_default_inspector_setting') {
            $defId = pk_default_inspector_id($pdo);
            $defName = null;
            if ($defId) {
                $du = $pdo->prepare("SELECT user_cname FROM `user` WHERE id = ? LIMIT 1");
                $du->execute([$defId]);
                $defName = $du->fetchColumn() ?: null;
            }
            echo json_encode(['success' => true, 'id' => $defId, 'name' => $defName]);
            exit;
        }

        // 3e. 儲存「補登預設檢驗人員」設定（僅管理員可設；補登時嚴禁自動變成正在操作補登的人，
        //    這個設定值就是取代方案——見 save_result 的 $isBackfill 分支）
        if ($action === 'save_default_inspector_setting') {
            if (!$PK_CAN_SETTING) throw new Exception('無權限，僅管理員可設定');
            $defId = intval($_POST['inspector_id'] ?? 0);
            if ($defId) {
                $du = $pdo->prepare("SELECT id FROM `user` WHERE id = ? LIMIT 1");
                $du->execute([$defId]);
                if (!$du->fetchColumn()) throw new Exception('指定的人員不存在');
            }
            $upd = $pdo->prepare("INSERT INTO system_parameters (param_group, param_key, param_value, description, updated_by)
                                   VALUES ('PACKING_SCHEDULE', 'default_inspector_id', ?, '包裝檢驗：補登預設檢驗人員', ?)
                                   ON DUPLICATE KEY UPDATE param_value = VALUES(param_value), updated_by = VALUES(updated_by)");
            $upd->execute([json_encode($defId), $user_id]);
            echo json_encode(['success' => true]);
            exit;
        }

        // 4. 取得包裝排程清單
        //    2026-09-24 使用者回報：補登暫存的紀錄（is_backfill=1, status=open）沒有列在待包裝清單上——
        //    根因是 `b.processing_state<>1`（ERP結案）這條排除掉了「ERP已結案但包裝站別仍在ing」的
        //    BOM（此類 BOM 只能靠「補登包裝紀錄」搜尋找到、無法從一般清單開啟；暫存後卻又被同一條排除）。
        //    修法：只要這個 bom_ing_fid 已有暫存中(open)的包裝紀錄，一律強制列入，不受 ERP結案狀態影響。
        //    另補上 ship_date：若此 BOM 已有實際出貨紀錄(is_bom_map→is_list)，交期欄改顯示出貨單日期，
        //    不受判斷方式或站別影響（is_list.Order_date 全站都是拿來當出貨日用，見 shipping_lib.php）。
        if ($action === 'list_boms') {
            $procNos = get_packing_process_nos($pdo);
            if (empty($procNos)) {
                echo json_encode(['success' => true, 'data' => [], 'need_setting' => true]);
                exit;
            }
            $inQuery = implode(',', array_fill(0, count($procNos), '?'));

            $sql = "SELECT
                        bi.bom_ing_fid,
                        bi.bom,
                        bi.process_no,
                        bi.bom_sn,
                        bi.sqty,
                        pn.ProcessName,
                        b.d_id,
                        b.sqty                 AS bom_total_qty,
                        b.Client_Name,
                        b.priority_type        AS bom_priority,
                        COALESCE(bopm_agg.min_delivery, b.Delivery_date, ol.Delivery_date) AS delivery_date,
                        bopm_agg.min_delivery  AS order_bound_delivery,
                        bopm_agg.order_cnt,
                        COALESCE(d.D_Setting_Id, b.d_id) AS part_no,
                        d.Revision,
                        pp.priority_type       AS pack_priority,
                        pp.sort_seq,
                        qpi_open.packing_inspection_id AS draft_id,
                        (SELECT COUNT(*) FROM qc_packing_inspection qc1 WHERE qc1.bom_ing_fid = bi.bom_ing_fid AND qc1.status = 'closed') AS closed_cnt,
                        (SELECT COALESCE(SUM(qc2.order_qty),0) FROM qc_packing_inspection qc2 WHERE qc2.bom_ing_fid = bi.bom_ing_fid AND qc2.status = 'closed') AS closed_sum,
                        ship_agg.last_ship_date AS ship_date
                    FROM bom_ing bi
                    JOIN bom b               ON bi.bom = b.bom
                    LEFT JOIN order_list ol  ON b.o_order_id = ol.Order_id
                    LEFT JOIN process_no pn  ON bi.process_no = pn.ProcessNo
                    LEFT JOIN d_setting d    ON b.d_setting_id = d.d_id
                    LEFT JOIN pm_packing_priority pp ON bi.bom_ing_fid = pp.bom_ing_fid
                    LEFT JOIN (
                        SELECT bopm.bom, MIN(ot.Delivery_date) AS min_delivery, COUNT(*) AS order_cnt
                        FROM bom_order_process_map bopm
                        JOIN order_track ot ON ot.Order_id = bopm.order_id
                        GROUP BY bopm.bom
                    ) bopm_agg ON bopm_agg.bom = bi.bom
                    LEFT JOIN qc_packing_inspection qpi_open
                           ON qpi_open.bom_ing_fid = bi.bom_ing_fid AND qpi_open.status = 'open'
                    LEFT JOIN (
                        SELECT ibm.bom, MAX(il.Order_date) AS last_ship_date
                        FROM is_bom_map ibm
                        JOIN is_list il ON il.IS_id = ibm.IS_id
                        GROUP BY ibm.bom
                    ) ship_agg ON ship_agg.bom = bi.bom
                    WHERE bi.process_no IN ($inQuery)
                      AND (
                            (bi.processing_state = 'ing' AND (b.processing_state <> 1 OR b.processing_state IS NULL))
                            OR qpi_open.packing_inspection_id IS NOT NULL
                          )";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($procNos);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $today = strtotime(date('Y-m-d'));
            $priMap = ['E' => 1, 'U' => 2];

            foreach ($rows as &$r) {
                // 有效緊急性：手動覆寫優先，否則沿用訂單(bom)的急件設定
                $r['eff_priority'] = ($r['pack_priority'] !== null && $r['pack_priority'] !== '')
                    ? $r['pack_priority'] : $r['bom_priority'];
                $r['is_overdue'] = (!empty($r['delivery_date']) && strtotime($r['delivery_date']) < $today) ? 1 : 0;
                $r['has_draft'] = !empty($r['draft_id']) ? 1 : 0;
                // 良品數＝BOM總數扣掉「這一站（含）之前已結案配發報廐單號」的確認報廐量（2026-09-24 使用者交辦），
                // 唯一計算 qab_bom_scrap_qty()；沒有報廐時等於原本的 bom_total_qty
                $totalQty = $r['bom_total_qty'] !== null ? (int)$r['bom_total_qty'] : (int)$r['sqty'];
                $r['good_qty'] = $totalQty;
                try {
                    $r['good_qty'] = max(0, $totalQty - qab_bom_scrap_qty($pdo, (string)$r['bom'], (int)$r['bom_sn']));
                } catch (Throwable $e) { /* 算不出來就先當作沒有報廐，不擋畫面 */ }
            }
            unset($r);

            // 已有結案紀錄的：累計已包裝數量達到良品數才算包完、不再列；只包了一部分（分批包裝）仍留在待包裝，
            // 並帶出「已包裝／尚餘」供畫面顯示（2026-11-30 使用者回報：包了6個、BOM還有10個卻從待包裝消失）
            $rows = array_values(array_filter($rows, function ($r) {
                if ((int)$r['closed_cnt'] === 0) return true;
                if (!empty($r['draft_id'])) return true;
                return (int)$r['closed_sum'] < (int)$r['good_qty'];
            }));
            foreach ($rows as &$r) { $r['packed_qty'] = (int)$r['closed_sum']; }
            unset($r);

            // 排序：1.手動序號 2.急件等級 3.交期(近→遠，過期在前) 4.BOM
            usort($rows, function ($a, $b) use ($priMap) {
                $sa = (int)($a['sort_seq'] ?? 0);
                $sb = (int)($b['sort_seq'] ?? 0);
                if ($sa > 0 && $sb > 0) { if ($sa != $sb) return $sa <=> $sb; }
                elseif ($sa > 0) return -1;
                elseif ($sb > 0) return 1;

                $pa = $priMap[$a['eff_priority']] ?? 3;
                $pb = $priMap[$b['eff_priority']] ?? 3;
                if ($pa != $pb) return $pa <=> $pb;

                $da = !empty($a['delivery_date']) ? strtotime($a['delivery_date']) : false;
                $db = !empty($b['delivery_date']) ? strtotime($b['delivery_date']) : false;
                if ($da && $db) { if ($da != $db) return $da <=> $db; }
                elseif ($da) return -1;
                elseif ($db) return 1;

                return strnatcmp($a['bom'], $b['bom']);
            });

            echo json_encode(['success' => true, 'data' => $rows]);
            exit;
        }

        // 5. 取得單筆包裝檢驗表單資料（外觀檢驗項目：先料號專用、無則預設模板；
        //    另帶回 BOM 總數／訂單綁定交期／若已有暫存中紀錄一併回傳供續編）
        if ($action === 'get_form') {
            $bom = $_POST['bom'];
            $bomIngFid = (int)($_POST['bom_ing_fid'] ?? 0);

            // 取得料號版本 d_id：優先用 b.d_setting_id（精確版次），沒有則以料號字串對應最新版本
            $stmt = $pdo->prepare("SELECT COALESCE(NULLIF(b.d_setting_id, 0),
                                          (SELECT MAX(d.d_id) FROM d_setting d WHERE d.D_Setting_Id = b.d_id)) AS d_id,
                                          b.sqty AS bom_total_qty
                                   FROM bom b WHERE b.bom = ? LIMIT 1");
            $stmt->execute([$bom]);
            $bomRow = $stmt->fetch(PDO::FETCH_ASSOC);
            $dId = $bomRow ? ($bomRow['d_id'] ? (int)$bomRow['d_id'] : null) : null;
            $bomTotalQty = $bomRow ? (int)$bomRow['bom_total_qty'] : null;

            // 良品數＝BOM總數扣掉「這一站（含）之前已結案配發報廐單號」的確認報廐量（2026-09-24 使用者交辦），
            // 唯一計算 qab_bom_scrap_qty()；沒有報廐時等於 bomTotalQty
            $goodQty = $bomTotalQty;
            if ($bomTotalQty !== null && $bomIngFid) {
                $stSn = $pdo->prepare("SELECT bom_sn FROM bom_ing WHERE bom_ing_fid=?");
                $stSn->execute([$bomIngFid]);
                $bomSn = (int)$stSn->fetchColumn();
                try {
                    $goodQty = max(0, $bomTotalQty - qab_bom_scrap_qty($pdo, (string)$bom, $bomSn));
                } catch (Throwable $e) { /* 算不出來就先當作沒有報廐，不擋畫面 */ }
            }

            $items = [];
            $source = 'none'; // custom=料號專用 / template=預設模板 / none=皆無
            if ($dId) {
                $st = $pdo->prepare("SELECT id AS item_id, item_name, standard_text FROM pm_packing_appearance_item WHERE d_id = ? ORDER BY sort_order ASC, id ASC");
                $st->execute([$dId]);
                $items = $st->fetchAll(PDO::FETCH_ASSOC);
                if ($items) $source = 'custom';
            }
            if (!$items) {
                $st = $pdo->query("SELECT id AS item_id, item_name, standard_text FROM pm_packing_appearance_template ORDER BY sort_order ASC, id ASC");
                $items = $st->fetchAll(PDO::FETCH_ASSOC);
                if ($items) $source = 'template';
            }

            // 訂單綁定交期（bom_order_process_map → order_track，支援多對多）
            $orderBind = [];
            $ob = $pdo->prepare("SELECT ot.Order_id, ot.Order_oo, ot.C_order, ot.Client_name, ot.Delivery_date, ot.Qty AS order_qty, bopm.allocated_qty
                                  FROM bom_order_process_map bopm
                                  JOIN order_track ot ON ot.Order_id = bopm.order_id
                                  WHERE bopm.bom = ? ORDER BY ot.Delivery_date ASC");
            $ob->execute([$bom]);
            $orderBind = $ob->fetchAll(PDO::FETCH_ASSOC);

            // 暫存中的既有紀錄（同一 bom_ing_fid 續編用）
            $draft = null;
            if ($bomIngFid) {
                $dr = $pdo->prepare("SELECT * FROM qc_packing_inspection WHERE bom_ing_fid = ? AND status = 'open' ORDER BY packing_inspection_id DESC LIMIT 1");
                $dr->execute([$bomIngFid]);
                $draft = $dr->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($draft) {
                    $dj = $pdo->prepare("SELECT data_json FROM qc_packing_inspection_data WHERE packing_inspection_id = ? ORDER BY data_id DESC LIMIT 1");
                    $dj->execute([$draft['packing_inspection_id']]);
                    $draft['packaging_data'] = $dj->fetchColumn() ?: null;
                }
            }

            // 這張BOM其他批次的包裝檢驗（分批包裝）：排除正在編輯的這一筆（暫存續編的那筆／解鎖修改的那筆）
            $excludeId = intval($_POST['exclude_id'] ?? 0);
            if (!$excludeId && $draft) $excludeId = (int)$draft['packing_inspection_id'];
            $pb = $pdo->prepare("SELECT packing_inspection_id, inspection_date, order_qty, status
                                 FROM qc_packing_inspection
                                 WHERE bom = ? AND packing_inspection_id <> ?
                                 ORDER BY inspection_date ASC, packing_inspection_id ASC");
            $pb->execute([$bom, $excludeId]);
            $prevBatches = $pb->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode(['success' => true, 'items' => $items, 'source' => $source, 'd_id' => $dId,
                'bom_total_qty' => $bomTotalQty, 'good_qty' => $goodQty, 'order_bind' => $orderBind, 'draft' => $draft,
                'prev_batches' => $prevBatches]);
            exit;
        }

        // 5a. 取得預設模板項目
        if ($action === 'get_template') {
            $rows = $pdo->query("SELECT id, item_name, standard_text, sort_order FROM pm_packing_appearance_template ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(['success' => true, 'items' => $rows]);
            exit;
        }

        // 5b. 儲存預設模板項目（整批覆寫）
        if ($action === 'save_template') {
            if (!$PK_CAN_TEMPLATE) throw new Exception('無權限，僅管理員可設定');
            $items = $_POST['items'] ?? [];
            if (!is_array($items)) $items = [];
            $pdo->beginTransaction();
            $pdo->exec("DELETE FROM pm_packing_appearance_template");
            $ins = $pdo->prepare("INSERT INTO pm_packing_appearance_template (item_name, standard_text, sort_order, updated_by) VALUES (?, ?, ?, ?)");
            foreach ($items as $i => $it) {
                $name = trim($it['name'] ?? '');
                if ($name === '') continue;
                $ins->execute([$name, trim($it['standard'] ?? ''), $i, $user_id]);
            }
            $pdo->commit();
            echo json_encode(['success' => true]);
            exit;
        }

        // 5c. 取得料號專用項目
        if ($action === 'get_custom_items') {
            $dId = (int)$_POST['d_id'];
            $rows = $pdo->prepare("SELECT id, item_name, standard_text, sort_order FROM pm_packing_appearance_item WHERE d_id = ? ORDER BY sort_order ASC, id ASC");
            $rows->execute([$dId]);
            echo json_encode(['success' => true, 'items' => $rows->fetchAll(PDO::FETCH_ASSOC)]);
            exit;
        }

        // 5d. 由預設模板複製成料號專用
        if ($action === 'copy_template_to_custom') {
            $dId = (int)$_POST['d_id'];
            if (!$dId) { echo json_encode(['success' => false, 'message' => '無法取得料號']); exit; }
            $tpl = $pdo->query("SELECT item_name, standard_text, sort_order FROM pm_packing_appearance_template ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
            if (!$tpl) { echo json_encode(['success' => false, 'message' => '預設模板尚無項目']); exit; }
            $pdo->beginTransaction();
            $pdo->prepare("DELETE FROM pm_packing_appearance_item WHERE d_id = ?")->execute([$dId]);
            $ins = $pdo->prepare("INSERT INTO pm_packing_appearance_item (d_id, item_name, standard_text, sort_order, created_by) VALUES (?, ?, ?, ?, ?)");
            foreach ($tpl as $i => $t) {
                $ins->execute([$dId, $t['item_name'], $t['standard_text'], $i, $user_id]);
            }
            $pdo->commit();
            echo json_encode(['success' => true]);
            exit;
        }

        // 5e. 儲存料號專用項目（整批覆寫）
        if ($action === 'save_custom_items') {
            $dId = (int)$_POST['d_id'];
            $items = $_POST['items'] ?? [];
            if (!is_array($items)) $items = [];
            if (!$dId) { echo json_encode(['success' => false, 'message' => '無法取得料號']); exit; }
            $pdo->beginTransaction();
            $pdo->prepare("DELETE FROM pm_packing_appearance_item WHERE d_id = ?")->execute([$dId]);
            $ins = $pdo->prepare("INSERT INTO pm_packing_appearance_item (d_id, item_name, standard_text, sort_order, created_by) VALUES (?, ?, ?, ?, ?)");
            foreach ($items as $i => $it) {
                $name = trim($it['name'] ?? '');
                if ($name === '') continue;
                $ins->execute([$dId, $name, trim($it['standard'] ?? ''), $i, $user_id]);
            }
            $pdo->commit();
            echo json_encode(['success' => true]);
            exit;
        }

        // 5f. 刪除料號專用（還原為使用預設模板）
        if ($action === 'delete_custom') {
            $dId = (int)$_POST['d_id'];
            $pdo->prepare("DELETE FROM pm_packing_appearance_item WHERE d_id = ?")->execute([$dId]);
            echo json_encode(['success' => true]);
            exit;
        }

        // 6. 儲存包裝檢驗結果（寫入 qc_packing_inspection + qc_packing_inspection_data）
        //    支援：暫存(status=open，續編同一列不新增)／完成包裝(status=closed，鎖定+通知生管)／
        //    管理員補登舊資料(is_backfill，可指定日期與包裝人員)／已結案紀錄由管理員以操作密碼解鎖修改
        if ($action === 'save_result') {
            $bomIngFid = (int)($_POST['bom_ing_fid'] ?? 0);
            if (!$bomIngFid) throw new Exception('缺少製程資料(bom_ing_fid)');
            $orderQty = intval($_POST['order_qty'] ?? 0);
            $ngQty = intval($_POST['ng_qty'] ?? 0);
            $shipNowQty = intval($_POST['ship_now_qty'] ?? 0);
            $isFullShip = !empty($_POST['is_full_shipment']) ? 1 : 0;
            $storageMethod = trim($_POST['storage_method'] ?? '');
            $palletQty = (($_POST['pallet_qty'] ?? '') !== '') ? intval($_POST['pallet_qty']) : null;
            $packagingData = $_POST['packaging_data'] ?? null;
            $remark = $_POST['remark'] ?? '';
            $complete = !empty($_POST['complete']) ? 1 : 0;
            $isBackfill = !empty($_POST['is_backfill']) ? 1 : 0;
            $judgementIn = trim($_POST['judgement'] ?? '');
            if ($judgementIn !== '' && !in_array($judgementIn, ['PASS', 'FAIL', 'PENDING'], true)) {
                throw new Exception('判定結果不合法');
            }

            $okQty = $orderQty - $ngQty;
            if ($okQty < 0) throw new Exception('NG數量不可大於數量');

            // 有填「?號」的容器來源不可為客供（前端已擋一次，這裡同規則再處理一次＝鐵律8）；入庫容器一律不可客供
            if (is_array($packagingData)) {
                foreach (['rows' => false, 'stock_rows' => true] as $pk => $isStock) {
                    if (!is_array($packagingData[$pk] ?? null)) continue;
                    foreach ($packagingData[$pk] as $i => $pr) {
                        if (!is_array($pr)) continue;
                        if (($pr['owner'] ?? '') === 'customer' && ($isStock || trim((string)($pr['no'] ?? '')) !== '')) {
                            $packagingData[$pk][$i]['owner'] = 'internal';
                        }
                    }
                }
            }
            // 紙箱且來源不是「回收紙箱」→ ? 號必填（僅結案當下擋；前端已擋一次）
            if ($complete && is_array($packagingData)) {
                foreach (['rows', 'stock_rows'] as $pk) {
                    if (!is_array($packagingData[$pk] ?? null)) continue;
                    foreach ($packagingData[$pk] as $pr) {
                        if (is_array($pr) && ($pr['type'] ?? '') === '紙箱' && ($pr['owner'] ?? '') !== 'recycle' && trim((string)($pr['no'] ?? '')) === '') {
                            throw new Exception('容器為紙箱且來源不是「回收紙箱」時，? 號為必填');
                        }
                    }
                }
            }
            // 容器數量必填（僅結案當下擋，暫存不受限制；前端 checkContainerQty() 已擋一次，
            // 這裡同規則再擋一次＝鐵律8，避免繞過前端直打 API 存進沒有數量的容器就結案）
            if ($complete) {
                $pkgRows = (is_array($packagingData) && is_array($packagingData['rows'] ?? null)) ? $packagingData['rows'] : [];
                if (!$pkgRows) throw new Exception('請至少新增一筆容器並填寫數量才能完成包裝');
                foreach ($pkgRows as $pr) {
                    $prQty = is_array($pr) ? ($pr['qty'] ?? '') : '';
                    if ($prQty === '' || $prQty === null || !is_numeric($prQty) || (float)$prQty <= 0) {
                        throw new Exception('容器的數量為必填，請填寫每一筆容器的數量');
                    }
                }
            }

            // 直接出貨／成品入庫方式檢核（前端已擋一次，這裡同規則再擋一次＝鐵律8）
            if ($isFullShip) {
                if ($shipNowQty <= 0) throw new Exception('請輸入本次出貨數量');
                if ($shipNowQty > $okQty) throw new Exception('本次出貨數量不可大於可出/入庫數量(' . $okQty . ')');
                $warehouseQty = $okQty - $shipNowQty;
                if ($warehouseQty > 0 && $storageMethod === '') throw new Exception('尚有 ' . $warehouseQty . ' 個需要入庫，請選擇成品入庫方式');
                if ($warehouseQty === 0) { $storageMethod = ''; $palletQty = null; }
            } else {
                $shipNowQty = 0;
                $warehouseQty = (($_POST['warehouse_qty'] ?? '') !== '') ? intval($_POST['warehouse_qty']) : $okQty;
            }

            // BOM／料號／客戶快照（結案清單篩選、通知內文用；一律以資料庫現況為準，不採信前端送來的名稱）
            $biStmt = $pdo->prepare("SELECT bi.bom, bi.process_no, b.sqty AS bom_total_qty, b.Client_Name,
                                            COALESCE(d.D_Setting_Id, b.d_id) AS part_no
                                     FROM bom_ing bi JOIN bom b ON bi.bom = b.bom
                                     LEFT JOIN d_setting d ON b.d_setting_id = d.d_id
                                     WHERE bi.bom_ing_fid = ? LIMIT 1");
            $biStmt->execute([$bomIngFid]);
            $bi = $biStmt->fetch(PDO::FETCH_ASSOC);
            if (!$bi) throw new Exception('查無此製程資料');
            $bomTotalQty = $bi['bom_total_qty'] !== null ? (int)$bi['bom_total_qty'] : null;

            // 來料不良退回數＋加工不良數 不得大於 NG總數（前端已擋一次，這裡同規則再擋一次＝鐵律8）。
            // NG總數＝原始BOM總數(bomTotalQty)與良品數(orderQty，已扣除先前確認報廐量)之間的差額
            // （這一批本來就已知的NG／報廐），再加上這次外觀檢驗新發現的異常數量($ngQty)——
            // 使用者拍板：兩者合計才是這一批真正的NG總數，不是只看外觀檢驗這一段。
            $ngReturnMaterial = intval((is_array($packagingData) ? ($packagingData['ng_return_material'] ?? 0) : 0));
            $ngProcessDefect = intval((is_array($packagingData) ? ($packagingData['ng_process_defect'] ?? 0) : 0));
            // 本次檢驗數(orderQty)可小於整張BOM良品數（分批包裝），已知NG一律用「BOM總數－BOM良品總數(扣報廢)」算
            $goodTotal = $bomTotalQty;
            if ($bomTotalQty !== null) {
                try {
                    $gsn = (int)$pdo->query("SELECT bom_sn FROM bom_ing WHERE bom_ing_fid=" . (int)$bomIngFid)->fetchColumn();
                    $goodTotal = max(0, $bomTotalQty - qab_bom_scrap_qty($pdo, (string)$bi['bom'], $gsn));
                } catch (Throwable $e) { $goodTotal = $bomTotalQty; }
            }
            $preKnownNg = ($bomTotalQty !== null) ? max(0, $bomTotalQty - $goodTotal) : 0;
            $realNgTotal = $preKnownNg + $ngQty;

            // 整張BOM所有包裝檢驗數加總不可大於BOM良品總數（前端已擋一次，這裡同規則再擋＝鐵律8）
            if ($goodTotal !== null) {
                $selfId = intval($_POST['packing_inspection_id'] ?? 0);
                $sq = $pdo->prepare("SELECT COALESCE(SUM(order_qty),0) FROM qc_packing_inspection
                                     WHERE bom = ? AND packing_inspection_id <> ?
                                       AND NOT (bom_ing_fid = ? AND status = 'open')");
                $sq->execute([$bi['bom'], $selfId, $bomIngFid]);
                $prevSum = (int)$sq->fetchColumn();
                if ($prevSum + $orderQty > $goodTotal) {
                    throw new Exception('本次檢驗數 ' . $orderQty . ' ＋ 本BOM已包裝檢驗 ' . $prevSum . ' 超過BOM總良品數 ' . $goodTotal . '，本次最多只能填 ' . max(0, $goodTotal - $prevSum));
                }
            }
            if ($ngReturnMaterial + $ngProcessDefect > $realNgTotal) {
                throw new Exception('來料不良退回數 + 加工不良數 不可大於 NG總數(' . $realNgTotal . ')');
            }

            // 判定結果（合格/不合格/待判定，擇一）：未手動勾選時，僅在「良品數＝BOM總數」（全數完成且零NG）
            // 才自動認定合格，其餘情況（有NG、尚未收齊整張BOM數量、查無BOM總數可比對）一律留待判定，
            // 不再像舊版那樣只要有NG就自動判不合格——不合格是需要人明確確認的判斷，不由系統代勞。
            if ($judgementIn !== '') {
                $judgement = $judgementIn;
            } else {
                $judgement = ($bomTotalQty !== null && ($prevSum + $okQty) === $bomTotalQty) ? 'PASS' : 'PENDING';
            }

            // 找出這個 bom_ing_fid 目前是否已有紀錄可以續編（explicit id 優先，否則找暫存中的那一列）
            $editId = intval($_POST['packing_inspection_id'] ?? 0);
            $cur = null;
            if ($editId) {
                $cs = $pdo->prepare("SELECT * FROM qc_packing_inspection WHERE packing_inspection_id = ?");
                $cs->execute([$editId]);
                $cur = $cs->fetch(PDO::FETCH_ASSOC);
                if (!$cur) throw new Exception('查無此包裝紀錄，可能已被刪除，請重新整理');
                if ((int)$cur['bom_ing_fid'] !== $bomIngFid) throw new Exception('資料不一致，請重新整理後再試');
            } else {
                $os = $pdo->prepare("SELECT * FROM qc_packing_inspection WHERE bom_ing_fid = ? AND status = 'open' ORDER BY packing_inspection_id DESC LIMIT 1");
                $os->execute([$bomIngFid]);
                $cur = $os->fetch(PDO::FETCH_ASSOC) ?: null;
            }

            // 管理員補登：需要補登權限；只用來「新建缺漏的舊紀錄」，已存在任何紀錄(暫存或結案)一律
            // 改請到已包裝清單解鎖修改，不重複補一筆——避免同一個製程冒出兩筆包裝紀錄講不同的事實
            $recordDate = null; // null=沿用既有值或今天
            $packerName = $user_cname;
            $packerId = null;
            // 這筆既有紀錄本來就是補登建立的(is_backfill=1)，但這次存檔沒有重送補登資訊
            // （例如沒有補登權限的人接續填寫其他欄位）——補登人員／日期要維持原樣，不能被
            // 這次動作的人蓋掉，否則看起來就像是現在填的人做的（鐵律8：沒送的欄位不要動）
            if ($cur && (int)($cur['is_backfill'] ?? 0) === 1 && !$isBackfill) {
                $packerName = $cur['packer'];
                $packerId = $cur['packer_id'] !== null ? (int)$cur['packer_id'] : null;
            }
            if ($isBackfill) {
                if (!$PK_CAN_BACKFILL) throw new Exception('無補登權限，請洽管理員於「角色與功能設定」授權');
                if (!$cur) {
                    // 已有紀錄時：只有「全部都已結案、且累計包裝數量還沒到 BOM 總數」才可再補登下一批（分批包裝）
                    $chkAny = $pdo->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(order_qty),0) AS packed, SUM(status = 'open') AS opens FROM qc_packing_inspection WHERE bom_ing_fid = ?");
                    $chkAny->execute([$bomIngFid]);
                    $ca = $chkAny->fetch(PDO::FETCH_ASSOC);
                    if ((int)$ca['n'] > 0) {
                        $bt = $pdo->prepare("SELECT sqty FROM bom WHERE bom = ? LIMIT 1");
                        $bt->execute([$bi['bom']]);
                        $bomTotalChk = (int)$bt->fetchColumn();
                        if ((int)$ca['opens'] > 0 || (int)$ca['packed'] >= $bomTotalChk) {
                            throw new Exception('此製程已有包裝紀錄且已包裝完（或尚有暫存中的紀錄），請至已包裝清單解鎖後修改，不要重複補登');
                        }
                    }
                }
                $procNos = get_packing_process_nos($pdo);
                if (!in_array((int)$bi['process_no'], $procNos, true)) throw new Exception('此製程不是目前設定的包裝製程，無法補登');
                $rd = trim($_POST['record_date'] ?? '');
                if ($rd === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $rd)) throw new Exception('請選擇補登日期');
                if (strtotime($rd) > strtotime(date('Y-m-d'))) throw new Exception('補登日期不可為未來');
                $recordDate = $rd;
                if ($PK_CAN_BACKFILL_PACKER) {
                    $pid = intval($_POST['packer_id'] ?? 0);
                    if ($pid) {
                        $pu = $pdo->prepare("SELECT id, user_cname FROM `user` WHERE id = ? LIMIT 1");
                        $pu->execute([$pid]);
                        $pr = $pu->fetch(PDO::FETCH_ASSOC);
                        if (!$pr) throw new Exception('指定的包裝人員不存在');
                        $packerId = (int)$pr['id'];
                        $packerName = trim((string)$pr['user_cname']) !== '' ? $pr['user_cname'] : $packerName;
                    }
                }
            }

            // 檢驗人員：一般填寫與補登皆可指定（使用者要求），不像包裝人員只能在補登流程且需額外
            // 權限才能指定——填表當下就是要記下「實際是誰檢驗的」，全體登入者皆可挑選。
            // 候選名單只能從「包裝製程設定」內設定的部門範圍選（與包裝人員共用同一份範圍），
            // 自己則不受此限制、一律可選自己；後端依同一份候選名單再驗一次（鐵律8）。
            $inspectorName = $user_cname;
            $inspectorId = null;
            $inspIdRaw = trim((string)($_POST['inspector_id'] ?? ''));
            if ($inspIdRaw !== '') {
                $inspId = intval($inspIdRaw);
                if ($inspId === $pk_uid) {
                    $inspectorId = $pk_uid;
                    $inspectorName = $user_cname;
                } else {
                    $allowDeptIds = get_packing_packer_allowed_dept_ids($pdo);
                    $candRows = eg_people_list($pdo, $allowDeptIds ? ['dept_ids' => $allowDeptIds] : []);
                    $candName = null;
                    foreach ($candRows as $cr) {
                        if ((int)$cr['id'] === $inspId) { $candName = $cr['user_cname']; break; }
                    }
                    if ($candName === null) throw new Exception('指定的檢驗人員不在可選範圍內，請重新選擇');
                    $inspectorId = $inspId;
                    $inspectorName = $candName;
                }
            } elseif ($cur && $cur['inspector'] !== null && trim((string)$cur['inspector']) !== '') {
                // 沒有明確指定（例如續編舊紀錄、前端仍顯示「本人」但實際保存的是既有快照）：
                // 延續既有紀錄的檢驗人員，不因這次存檔的人不同而被默默改掉
                $inspectorName = $cur['inspector'];
                $inspectorId = $cur['inspector_id'] !== null ? (int)$cur['inspector_id'] : null;
            } elseif ($isBackfill) {
                // 補登新建且沒有明確指定檢驗人員：嚴禁自動變成正在操作補登的人（補登多半是管理員代填，
                // 不代表他就是當時實際檢驗的人）——改用管理員設定的「預設檢驗人員」，沒設定就直接擋下
                // 要求補齊，不可以安靜地把正在操作的人記成檢驗人員（使用者明確要求）。
                $defInfo = pk_default_inspector_info($pdo);
                if ($defInfo) { $inspectorId = $defInfo['id']; $inspectorName = $defInfo['name']; }
                if ($inspectorId === null) {
                    throw new Exception('補登請選擇檢驗人員（尚未設定預設檢驗人員，可於「包裝製程設定」設定，或直接在表單上選擇）');
                }
            } else {
                // 一般填寫且沒有明確送出（正常情況下前端一律會送，這裡只是防呆）：
                // 優先套用管理員設定的預設檢驗人員，沒設定才退回本人
                $defInfo = pk_default_inspector_info($pdo);
                if ($defInfo) { $inspectorId = $defInfo['id']; $inspectorName = $defInfo['name']; }
                else { $inspectorId = $pk_uid; }
            }

            // 已結案紀錄要改：僅管理員可操作，且要輸入操作確認密碼才算解鎖（鐵律8：不可只靠前端擋）
            $needPasswordNote = false;
            if ($cur && $cur['status'] === 'closed') {
                $pkIsOwner = ((int)($cur['closed_by'] ?? 0) === $pk_uid || (int)($cur['backfill_by'] ?? 0) === $pk_uid);
                $pw = (string)($_POST['confirm_password'] ?? '');
                if ($PK_CAN_UNLOCK) {
                    if ($pw === '') throw new Exception('此紀錄已包裝完成鎖定，請輸入操作確認密碼才能修改');
                    $vr = eg_confirm_password_verify_scoped($pdo, $pk_uid, $pw, 'pk_edit_closed');
                    if (empty($vr['ok'])) throw new Exception($vr['msg']);
                    $pkUnlockWho = '管理員解鎖修改：';
                } elseif ($pkIsOwner && !$PK_READONLY) {
                    // 建立者本人：輸入自己的登入密碼即可修改自己建立的單據
                    if ($pw === '') throw new Exception('此紀錄已包裝完成鎖定，請輸入你的登入密碼才能修改');
                    $vr = eg_verify_own_password($pdo, $pk_uid, $pw);
                    if (empty($vr['ok'])) throw new Exception($vr['msg']);
                    $pkUnlockWho = '建立者本人解鎖修改：';
                } else {
                    throw new Exception('此紀錄已包裝完成鎖定，只有建立者本人或管理員可以修改');
                }
                $needPasswordNote = true;
            }

            // 已有入庫紀錄：實際入庫數量不可變更（本次檢驗數、直接出貨數量仍可改，但改完入庫數量必須維持原值）
            if ($cur && $cur['status'] === 'closed') {
                try {
                    si_ensure_schema($pdo);
                    $rcv = $pdo->prepare("SELECT COALESCE(SUM(qty),0) FROM stock_inbound_receipt WHERE packing_inspection_id = ?");
                    $rcv->execute([(int)$cur['packing_inspection_id']]);
                    if ((int)$rcv->fetchColumn() > 0 && (int)$warehouseQty !== (int)$cur['warehouse_qty']) {
                        throw new Exception('此紀錄已做過成品入庫，實際入庫數量不可變更（目前 ' . (int)$cur['warehouse_qty'] . '）。請調整本次檢驗數／直接出貨數量，使入庫數量維持不變');
                    }
                } catch (PDOException $e) { /* 查不到入庫資料表就當作沒有入庫 */ }
            }

            $insDate = $recordDate !== null ? $recordDate : ($cur ? $cur['inspection_date'] : date('Y-m-d'));
            $newStatus = $complete ? 'closed' : 'open';
            $now = date('Y-m-d H:i:s');

            $pdo->beginTransaction();

            // 包裝日期編號：只在「第一次結案」配發，且一經配發永久保留（不溯及既往，見上方
            // pk_packno_alloc() 註解）——既有紀錄已經有編號就不重配，避免解鎖修改後再按完成又多配一個。
            $packNo = null;
            if ($complete && (!$cur || empty($cur['pack_no']))) {
                $packNo = pk_packno_alloc($pdo, $insDate);
            }

            if ($cur) {
                $pkgId = (int)$cur['packing_inspection_id'];
                $sql = "UPDATE qc_packing_inspection SET
                            inspection_date = ?, bom = ?, part_no = ?, customer_name = ?,
                            order_qty = ?, bom_total_qty = ?, inspected_qty = ?, ok_qty = ?, ng_qty = ?,
                            ship_now_qty = ?, warehouse_qty = ?, is_full_shipment = ?, storage_method = ?, pallet_qty = ?,
                            judgement = ?, inspector = ?, inspector_id = ?, packer = ?, packer_id = ?, remark = ?, status = ?,
                            is_backfill = GREATEST(is_backfill, ?), backfill_by = COALESCE(backfill_by, ?), backfill_at = COALESCE(backfill_at, ?),
                            closed_by = " . ($complete ? "COALESCE(closed_by, ?)" : "closed_by") . ",
                            closed_at = " . ($complete ? "COALESCE(closed_at, ?)" : "closed_at") . ",
                            pack_no = COALESCE(pack_no, ?),
                            updated_by = ?" . ($needPasswordNote ? ", edit_note = ?" : "") . "
                        WHERE packing_inspection_id = ?";
                $params = [
                    $insDate, $bi['bom'], $bi['part_no'], $bi['Client_Name'],
                    $orderQty, $bomTotalQty, $orderQty, $okQty, $ngQty,
                    $shipNowQty, $warehouseQty, $isFullShip, ($storageMethod ?: null), $palletQty,
                    $judgement, $inspectorName, $inspectorId, $packerName, $packerId, $remark, $newStatus,
                    $isBackfill, ($isBackfill ? $pk_uid : null), ($isBackfill ? $now : null),
                ];
                if ($complete) $params[] = $pk_uid;
                if ($complete) $params[] = $now;
                $params[] = $packNo;
                $params[] = $pk_uid;
                if ($needPasswordNote) $params[] = (($pkUnlockWho ?? '解鎖修改：') . $user_cname . ' ' . date('Y-m-d H:i'));
                $params[] = $pkgId;
                $pdo->prepare($sql)->execute($params);
            } else {
                $sql = "INSERT INTO qc_packing_inspection
                        (bom_ing_fid, bom, part_no, inspection_date, customer_name, order_qty, bom_total_qty,
                         inspected_qty, ok_qty, ng_qty, ship_now_qty, warehouse_qty, is_full_shipment, storage_method, pallet_qty,
                         judgement, inspector, inspector_id, packer, packer_id, remark, status,
                         is_backfill, backfill_by, backfill_at, closed_by, closed_at, pack_no, updated_by)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                $pdo->prepare($sql)->execute([
                    $bomIngFid, $bi['bom'], $bi['part_no'], $insDate, $bi['Client_Name'], $orderQty, $bomTotalQty,
                    $orderQty, $okQty, $ngQty, $shipNowQty, $warehouseQty, $isFullShip, ($storageMethod ?: null), $palletQty,
                    $judgement, $inspectorName, $inspectorId, $packerName, $packerId, $remark, $newStatus,
                    $isBackfill, ($isBackfill ? $pk_uid : null), ($isBackfill ? $now : null),
                    ($complete ? $pk_uid : null), ($complete ? $now : null), $packNo, $pk_uid,
                ]);
                $pkgId = (int)$pdo->lastInsertId();
            }

            $pdo->prepare("DELETE FROM qc_packing_inspection_data WHERE packing_inspection_id = ?")->execute([$pkgId]);
            $pdo->prepare("INSERT INTO qc_packing_inspection_data (packing_inspection_id, data_json) VALUES (?, ?)")
                ->execute([$pkgId, json_encode($packagingData)]);
            $pdo->commit();

            // 已包裝數量同步到 BOM總覽「已回廠」（新增／修改／解鎖改數量都重算一次；暫存不影響已結案數量）
            try { pk_sync_return_from_packing($pdo, $bomIngFid); } catch (Throwable $e) {}

            if ($complete && !$isBackfill) {
                // 通知生管可安排出貨（補登舊資料是補歷史紀錄，不重新觸發即時通知）
                try { pk_packing_notify_closed($pdo, (string)$bi['bom'], (string)$bi['part_no'], $orderQty, $pk_uid); } catch (Throwable $e) {}
            }

            echo json_encode(['success' => true, 'message' => $complete ? '包裝已完成並結案' : '已暫存，可稍後繼續填寫',
                'pkg_id' => $pkgId, 'status' => $newStatus, 'pack_no' => ($packNo ?: ($cur['pack_no'] ?? null))]);
            exit;
        }

        // 7. 設定手動緊急性
        if ($action === 'set_priority') {
            if (!$PK_CAN_REORDER) { echo json_encode(['success' => false, 'message' => '沒有調整緊急性／順序的權限']); exit; }
            $fid = (int)$_POST['bom_ing_fid'];
            $pri = $_POST['priority_type'] ?? '';
            // 'E'特急 / 'U'急件 / 'N'明確設為一般（'N' 用來壓過訂單繼承的急件等級）
            $pri = in_array($pri, ['E', 'U'], true) ? $pri : 'N';
            $sql = "INSERT INTO pm_packing_priority (bom_ing_fid, priority_type, updated_by)
                    VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE priority_type = VALUES(priority_type), updated_by = VALUES(updated_by)";
            $pdo->prepare($sql)->execute([$fid, $pri, $user_id]);
            echo json_encode(['success' => true]);
            exit;
        }

        // 8. 儲存拖曳排序
        if ($action === 'save_sort') {
            $order = $_POST['order'] ?? []; // bom_ing_fid 陣列，依顯示順序
            if (!is_array($order)) $order = [];
            $pdo->beginTransaction();
            $sql = "INSERT INTO pm_packing_priority (bom_ing_fid, sort_seq, updated_by)
                    VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE sort_seq = VALUES(sort_seq), updated_by = VALUES(updated_by)";
            $stmt = $pdo->prepare($sql);
            $seq = 1;
            foreach ($order as $fid) {
                $stmt->execute([(int)$fid, $seq++, $user_id]);
            }
            $pdo->commit();
            echo json_encode(['success' => true]);
            exit;
        }

        // 8a. 挑選包裝人員／檢驗人員時的候選在職人員清單（人員列表鐵則：走共用 eg_people_list，不自寫SQL）。
        //    檢驗人員在一般填寫時全體登入者皆可挑選，故此處不設補登權限門檻，僅需登入（頁首已檢查）；
        //    包裝人員仍只在補登流程且具 pk_backfill_change_packer 權限時才會呼叫本動作。
        if ($action === 'people_list') {
            $allowDeptIds = get_packing_packer_allowed_dept_ids($pdo);
            $rows = eg_people_list($pdo, $allowDeptIds ? ['dept_ids' => $allowDeptIds] : []);
            $out = array_map(function ($r) {
                return ['id' => $r['id'], 'name' => $r['user_cname'], 'dept_name' => $r['dept_name'], 'position_name' => $r['position_name']];
            }, $rows);
            echo json_encode(['success' => true, 'data' => $out]);
            exit;
        }

        // 9. 管理員補登：搜尋「尚未有任何包裝紀錄」的 BOM 製程（不限 processing_state，含已完工/已結案的舊資料）
        if ($action === 'backfill_search') {
            if (!$PK_CAN_BACKFILL) { echo json_encode(['success' => false, 'message' => '無補登權限']); exit; }
            $procNos = get_packing_process_nos($pdo);
            if (empty($procNos)) { echo json_encode(['success' => true, 'data' => [], 'need_setting' => true]); exit; }
            $kw = trim($_POST['kw'] ?? '');
            $inQuery = implode(',', array_fill(0, count($procNos), '?'));
            $sql = "SELECT
                        bi.bom_ing_fid, bi.bom, bi.process_no, bi.sqty,
                        pn.ProcessName, b.d_id, b.sqty AS bom_total_qty, b.Client_Name,
                        COALESCE(d.D_Setting_Id, b.d_id) AS part_no, d.Revision,
                        COALESCE(b.Delivery_date, ol.Delivery_date) AS delivery_date,
                        (SELECT COALESCE(SUM(q2.order_qty),0) FROM qc_packing_inspection q2 WHERE q2.bom_ing_fid = bi.bom_ing_fid) AS packed_qty
                    FROM bom_ing bi
                    JOIN bom b               ON bi.bom = b.bom
                    LEFT JOIN order_list ol  ON b.o_order_id = ol.Order_id
                    LEFT JOIN process_no pn  ON bi.process_no = pn.ProcessNo
                    LEFT JOIN d_setting d    ON b.d_setting_id = d.d_id
                    WHERE bi.process_no IN ($inQuery)
                      AND (
                            NOT EXISTS (SELECT 1 FROM qc_packing_inspection qpi WHERE qpi.bom_ing_fid = bi.bom_ing_fid)
                            OR (
                                -- 分批包裝：已有結案批次但總數還沒包完（沒有暫存中的那筆）→ 可繼續補登下一批
                                NOT EXISTS (SELECT 1 FROM qc_packing_inspection qo WHERE qo.bom_ing_fid = bi.bom_ing_fid AND qo.status = 'open')
                                AND (SELECT COALESCE(SUM(q3.order_qty),0) FROM qc_packing_inspection q3 WHERE q3.bom_ing_fid = bi.bom_ing_fid) < b.sqty
                            )
                          )";
            $params = $procNos;
            if ($kw !== '') {
                $sql .= " AND (bi.bom LIKE ? OR b.d_id LIKE ? OR b.Client_Name LIKE ? OR d.D_Setting_Id LIKE ?)";
                $like = '%' . $kw . '%';
                array_push($params, $like, $like, $like, $like);
            }
            $sql .= " ORDER BY bi.bom DESC LIMIT 50";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // 搜尋結果為空時，順便查一下關鍵字是不是命中「已經有包裝紀錄」的舊資料——
            // 使用者常常是拿已補登過的 BOM／料號再查一次，直接告知並附上可跳轉的紀錄，不要只回「查無符合」讓人誤以為系統沒資料
            $existing = [];
            if (!$rows && $kw !== '') {
                $exSql = "SELECT packing_inspection_id, bom, part_no, customer_name, inspection_date, judgement, status
                          FROM qc_packing_inspection
                          WHERE bom LIKE ? OR part_no LIKE ? OR customer_name LIKE ?
                          ORDER BY inspection_date DESC LIMIT 20";
                $exStmt = $pdo->prepare($exSql);
                $exStmt->execute([$like, $like, $like]);
                $existing = $exStmt->fetchAll(PDO::FETCH_ASSOC);
            }
            echo json_encode(['success' => true, 'data' => $rows, 'existing' => $existing]);
            exit;
        }

        // 9z. 待入庫清單（資料與庫存管理「入庫單」同一份；本頁只看狀態，由新到舊）
        if ($action === 'list_inbound') {
            try {
                $per = in_array(intval($_POST['per'] ?? 20), [10, 20, 50, 100], true) ? intval($_POST['per']) : 20;
                $r = si_list($pdo, trim($_POST['status'] ?? ''), trim($_POST['kw'] ?? ''), max(1, intval($_POST['page'] ?? 1)), $per, true);
                echo json_encode(['success' => true] + $r);
            } catch (Exception $e) { echo json_encode(['success' => false, 'message' => $e->getMessage()]); }
            exit;
        }

        // 10. 已包裝清單（分頁＋篩選：BOM／料號合併成單一關鍵字欄位，日期區間預設本月，不限定年份）
        if ($action === 'list_closed') {
            $kwFilter = trim($_POST['kw'] ?? '');
            $dateFrom = trim($_POST['date_from'] ?? '');
            $dateTo = trim($_POST['date_to'] ?? '');
            $judgeFilter = trim($_POST['judgement'] ?? '');
            $page = max(1, intval($_POST['page'] ?? 1));
            $per = intval($_POST['per'] ?? 20);
            if (!in_array($per, [10, 20, 50, 100], true)) $per = 20;

            $where = ["qpi.status = 'closed'"];
            $params = [];
            if ($kwFilter !== '') {
                $where[] = '(qpi.bom LIKE ? OR qpi.part_no LIKE ?)';
                $likeKw = '%' . $kwFilter . '%';
                array_push($params, $likeKw, $likeKw);
            }
            if ($dateFrom !== '') { $where[] = 'qpi.inspection_date >= ?'; $params[] = $dateFrom; }
            if ($dateTo !== '') { $where[] = 'qpi.inspection_date <= ?'; $params[] = $dateTo; }
            $whereSqlNoJudge = implode(' AND ', $where);   // 給判定結果卡片計數用：不含判定篩選本身，才能同時看到各判定的筆數

            // 判定結果卡片計數（依目前 BOM／料號／日期篩選，逐判定各算一次，供快速篩選卡片顯示；
            // 鐵律「總計要看過全部符合條件的資料才能算」，故用 SQL 對全部命中列彙總，不是只算這一頁）
            $cntSql = "SELECT qpi.judgement, COUNT(*) AS n FROM qc_packing_inspection qpi WHERE $whereSqlNoJudge GROUP BY qpi.judgement";
            $cntStmt = $pdo->prepare($cntSql);
            $cntStmt->execute($params);
            $counts = ['ALL' => 0, 'PASS' => 0, 'FAIL' => 0, 'PENDING' => 0];
            foreach ($cntStmt->fetchAll(PDO::FETCH_ASSOC) as $cr) {
                $counts['ALL'] += (int)$cr['n'];
                if (isset($counts[$cr['judgement']])) $counts[$cr['judgement']] = (int)$cr['n'];
            }

            if ($judgeFilter !== '' && in_array($judgeFilter, ['PASS', 'FAIL', 'PENDING'], true)) {
                $where[] = 'qpi.judgement = ?';
                $params[] = $judgeFilter;
            }
            $whereSql = implode(' AND ', $where);

            $cnt = $pdo->prepare("SELECT COUNT(*) FROM qc_packing_inspection qpi WHERE $whereSql");
            $cnt->execute($params);
            $total = (int)$cnt->fetchColumn();

            $sql = "SELECT qpi.packing_inspection_id, qpi.bom_ing_fid, qpi.bom, qpi.part_no, qpi.customer_name,
                           qpi.inspection_date, qpi.order_qty, qpi.bom_total_qty, qpi.ok_qty, qpi.ng_qty, qpi.judgement,
                           qpi.ship_now_qty, qpi.warehouse_qty, qpi.is_full_shipment, qpi.storage_method,
                           qpi.packer, qpi.inspector, qpi.is_backfill, qpi.closed_by, qpi.closed_at, qpi.remark,
                           uc.user_cname AS closed_by_name,
                           (SELECT COUNT(*) FROM print_log pl WHERE (pl.ref_table = 'qc_packing_inspection' AND pl.ref_id = CAST(qpi.packing_inspection_id AS CHAR) COLLATE utf8mb4_general_ci)
                                OR (pl.source = 'packing_label' AND pl.doc_name LIKE CONCAT('包裝標籤 ', CONVERT(qpi.bom USING utf8mb4) COLLATE utf8mb4_general_ci, '（%'))) AS print_cnt,
                           (qpi.closed_by = {$pk_uid} OR qpi.backfill_by = {$pk_uid}) AS is_mine
                    FROM qc_packing_inspection qpi
                    LEFT JOIN `user` uc ON uc.id = qpi.closed_by
                    WHERE $whereSql
                    ORDER BY qpi.inspection_date DESC, qpi.packing_inspection_id DESC
                    LIMIT $per OFFSET " . (($page - 1) * $per);
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            echo json_encode(['success' => true, 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total, 'page' => $page, 'per' => $per, 'counts' => $counts]);
            exit;
        }

        // 10a. 已包裝清單：不分頁，全部符合條件的資料（列印用，鐵律「要看過全部資料才能算出結果」）
        if ($action === 'list_closed_all') {
            $kwFilter = trim($_POST['kw'] ?? '');
            $dateFrom = trim($_POST['date_from'] ?? '');
            $dateTo = trim($_POST['date_to'] ?? '');
            $judgeFilter = trim($_POST['judgement'] ?? '');
            $where = ["qpi.status = 'closed'"];
            $params = [];
            if ($kwFilter !== '') {
                $where[] = '(qpi.bom LIKE ? OR qpi.part_no LIKE ?)';
                $likeKw = '%' . $kwFilter . '%';
                array_push($params, $likeKw, $likeKw);
            }
            if ($dateFrom !== '') { $where[] = 'qpi.inspection_date >= ?'; $params[] = $dateFrom; }
            if ($dateTo !== '') { $where[] = 'qpi.inspection_date <= ?'; $params[] = $dateTo; }
            if ($judgeFilter !== '' && in_array($judgeFilter, ['PASS', 'FAIL', 'PENDING'], true)) {
                $where[] = 'qpi.judgement = ?';
                $params[] = $judgeFilter;
            }
            $whereSql = implode(' AND ', $where);
            $sql = "SELECT qpi.packing_inspection_id, qpi.bom, qpi.part_no, qpi.customer_name, qpi.inspection_date, qpi.order_qty, qpi.bom_total_qty,
                           qpi.ok_qty, qpi.ng_qty, qpi.judgement, qpi.ship_now_qty, qpi.warehouse_qty, qpi.packer, qpi.remark
                    FROM qc_packing_inspection qpi
                    WHERE $whereSql
                    ORDER BY qpi.inspection_date ASC, qpi.packing_inspection_id ASC";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            echo json_encode(['success' => true, 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
            exit;
        }

        // 11. 已結案紀錄明細（開啟編輯／檢視用；含外觀檢驗項目、訂單綁定交期）
        if ($action === 'get_closed_detail') {
            $id = (int)($_POST['id'] ?? 0);
            $st = $pdo->prepare("SELECT * FROM qc_packing_inspection WHERE packing_inspection_id = ?");
            $st->execute([$id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) { echo json_encode(['success' => false, 'message' => '查無此紀錄']); exit; }
            $dj = $pdo->prepare("SELECT data_json FROM qc_packing_inspection_data WHERE packing_inspection_id = ? ORDER BY data_id DESC LIMIT 1");
            $dj->execute([$id]);
            $row['packaging_data'] = $dj->fetchColumn() ?: null;

            // 補上目前的製程/客戶/料號基本資料（給編輯視窗表頭顯示用，bom_ing 可能已不在待包裝清單裡）
            $hdr = $pdo->prepare("SELECT bi.process_no, pn.ProcessName, b.d_id, COALESCE(d.D_Setting_Id, b.d_id) AS part_no, d.Revision
                                  FROM bom_ing bi
                                  LEFT JOIN process_no pn ON bi.process_no = pn.ProcessNo
                                  LEFT JOIN bom b ON bi.bom = b.bom
                                  LEFT JOIN d_setting d ON b.d_setting_id = d.d_id
                                  WHERE bi.bom_ing_fid = ? LIMIT 1");
            $hdr->execute([(int)$row['bom_ing_fid']]);
            $row['header'] = $hdr->fetch(PDO::FETCH_ASSOC) ?: null;

            $rcvQty = 0;
            try {
                si_ensure_schema($pdo);
                $rq2 = $pdo->prepare("SELECT COALESCE(SUM(qty),0) FROM stock_inbound_receipt WHERE packing_inspection_id = ?");
                $rq2->execute([(int)$row['packing_inspection_id']]);
                $rcvQty = (int)$rq2->fetchColumn();
            } catch (Throwable $e) {}
            $row['received_qty'] = $rcvQty;
            $mine = ((int)($row['closed_by'] ?? 0) === $pk_uid || (int)($row['backfill_by'] ?? 0) === $pk_uid);
            echo json_encode(['success' => true, 'row' => $row, 'can_edit' => (bool)($PK_CAN_UNLOCK || ($mine && !$PK_READONLY))]);
            exit;
        }

        // 12. 已結案檢驗表列印設定：讀取（不卡管理員，ai-rules/18 鐵則9：卡了一般人列印永遠拿不到綁定資訊）
        if ($action === 'print_setting_get') {
            echo json_encode(['success' => true,
                'as_docs'      => eg_asdoc_list($pdo),
                'as_doc_id'    => eg_asdoc_id($pdo, PACKING_INSP_ASDOC_MODULE),
                'as_doc'       => eg_asdoc_get($pdo, PACKING_INSP_ASDOC_MODULE),
                'pack_no_rule' => pk_packno_rule($pdo),
                'label_as_doc_id' => eg_asdoc_id($pdo, PACKING_LABEL_ASDOC_MODULE),
                'label_as_doc'    => eg_asdoc_get($pdo, PACKING_LABEL_ASDOC_MODULE),
            ]);
            exit;
        }

        // 12b. 包裝標籤列印資料（70x50mm）：料號／製令／客戶一律以資料庫現況為準，不採信前端
        if ($action === 'get_label_data') {
            $fid = (int)($_POST['bom_ing_fid'] ?? 0);
            $q = $pdo->prepare("SELECT bi.bom, b.Client_Name, COALESCE(d.D_Setting_Id, b.d_id) AS part_no
                                FROM bom_ing bi JOIN bom b ON bi.bom = b.bom
                                LEFT JOIN d_setting d ON b.d_setting_id = d.d_id
                                WHERE bi.bom_ing_fid = ? LIMIT 1");
            $q->execute([$fid]);
            $r = $q->fetch(PDO::FETCH_ASSOC);
            if (!$r) throw new Exception('查無此製程資料');
            $lid = eg_asdoc_id($pdo, PACKING_LABEL_ASDOC_MODULE);
            $today = date('Y-m-d');
            echo json_encode(['success' => true,
                'bom' => (string)$r['bom'], 'part_no' => (string)$r['part_no'], 'customer' => (string)$r['Client_Name'],
                'company' => pk_company_name($pdo), 'date' => $today,
                'doc_no_print' => $lid ? eg_asdoc_no_asof_id($pdo, $lid, $today) : '',
            ]);
            exit;
        }

        // 12a. 已結案檢驗表列印設定：儲存（僅管理員；鐵律8 後端再驗一次文件存在性）
        //      包裝日期編號的編碼原則（前綴／流水號位數）一併在此存檔——改了只影響「之後才結案」
        //      的新紀錄，已經配過號的既有紀錄一律不受影響（pk_packno_rule_save 本身不碰任何既有資料）。
        if ($action === 'print_setting_save') {
            if (!$PK_CAN_PRINTSET) throw new Exception('無權限，僅管理員可設定');
            $docId = (int)($_POST['as_doc_id'] ?? 0);
            if ($docId) {
                $chk = $pdo->prepare("SELECT id FROM as_document WHERE id=? AND is_deleted=0");
                $chk->execute([$docId]);
                if (!$chk->fetchColumn()) throw new Exception('選擇的 AS 文件不存在或已刪除');
            }
            eg_asdoc_save($pdo, PACKING_INSP_ASDOC_MODULE, $docId, $user_cname);
            if (isset($_POST['label_as_doc_id'])) {
                $lblId = (int)$_POST['label_as_doc_id'];
                if ($lblId) {
                    $chk2 = $pdo->prepare("SELECT id FROM as_document WHERE id=? AND is_deleted=0");
                    $chk2->execute([$lblId]);
                    if (!$chk2->fetchColumn()) throw new Exception('選擇的標籤 AS 文件不存在或已刪除');
                }
                eg_asdoc_save($pdo, PACKING_LABEL_ASDOC_MODULE, $lblId, $user_cname);
            }
            if (isset($_POST['pack_no_prefix']) || isset($_POST['pack_no_digits'])) {
                $cur = pk_packno_rule($pdo);
                $prefix = trim((string)($_POST['pack_no_prefix'] ?? $cur['prefix']));
                $digits = (int)($_POST['pack_no_digits'] ?? $cur['digits']);
                pk_packno_rule_save($pdo, $prefix, $digits, $user_cname);
            }
            echo json_encode(['success' => true]);
            exit;
        }

        // 13. 已結案檢驗表：正式列印用中繼資料（一份文件的完整內容＋公司全名／AS 編號版次／檢驗人員圖章職稱）
        //     ai-rules/16：大標題＝公司全名、表頭＝綁定 AS 文件的 doc_name、頁尾右下＝doc_no（依這張紀錄自己的
        //     「檢驗日期」回推當時版次，三之四）；簽章依 ai-rules/18，日期一律用檢驗日期不是列印當下。
        if ($action === 'get_print_data') {
            $id = (int)($_POST['id'] ?? 0);
            $st = $pdo->prepare("SELECT * FROM qc_packing_inspection WHERE packing_inspection_id = ?");
            $st->execute([$id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) { echo json_encode(['success' => false, 'message' => '查無此紀錄']); exit; }
            $dj = $pdo->prepare("SELECT data_json FROM qc_packing_inspection_data WHERE packing_inspection_id = ? ORDER BY data_id DESC LIMIT 1");
            $dj->execute([$id]);
            $row['packaging_data'] = $dj->fetchColumn() ?: null;

            $hdr = $pdo->prepare("SELECT bi.process_no, pn.ProcessName, b.d_id, COALESCE(d.D_Setting_Id, b.d_id) AS part_no, d.Revision
                                  FROM bom_ing bi
                                  LEFT JOIN process_no pn ON bi.process_no = pn.ProcessNo
                                  LEFT JOIN bom b ON bi.bom = b.bom
                                  LEFT JOIN d_setting d ON b.d_setting_id = d.d_id
                                  WHERE bi.bom_ing_fid = ? LIMIT 1");
            $hdr->execute([(int)$row['bom_ing_fid']]);
            $row['header'] = $hdr->fetch(PDO::FETCH_ASSOC) ?: null;

            // 料號版本 d_id 不可直接沿用上面 header 查詢的 b.d_id——那欄存的是料號「文字」不是
            // d_setting 的主鍵（既有既知混淆，見記憶 bom_d_setting_id_mostly_null），拿它去比對
            // pm_packing_appearance_item.d_id（主鍵）永遠比不中，會讓有專用項目的料號印出錯誤的
            // 項目名稱與異常數量對不起來。一律比照 get_form 同一套解析（唯一正確來源）。
            $dIdSt = $pdo->prepare("SELECT COALESCE(NULLIF(b.d_setting_id, 0),
                                          (SELECT MAX(d.d_id) FROM d_setting d WHERE d.D_Setting_Id = b.d_id)) AS d_id
                                    FROM bom b WHERE b.bom = ? LIMIT 1");
            $dIdSt->execute([$row['bom']]);
            $dId = (int)($dIdSt->fetchColumn() ?: 0) ?: null;

            // 外觀檢驗項目：與填寫時同一套來源判定（料號專用優先、否則預設模板），項目名稱一律用「現在」
            // 設定的名稱——與填寫視窗看到的邏輯一致（本頁的既有作法，非本次新增行為）
            $items = [];
            if ($dId) {
                $it = $pdo->prepare("SELECT id AS item_id, item_name, standard_text FROM pm_packing_appearance_item WHERE d_id = ? ORDER BY sort_order ASC, id ASC");
                $it->execute([$dId]);
                $items = $it->fetchAll(PDO::FETCH_ASSOC);
            }
            if (!$items) {
                $items = $pdo->query("SELECT id AS item_id, item_name, standard_text FROM pm_packing_appearance_template ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
            }

            $bizDate = substr((string)$row['inspection_date'], 0, 10);
            $docId   = eg_asdoc_id($pdo, PACKING_INSP_ASDOC_MODULE);
            $doc     = eg_asdoc_get($pdo, PACKING_INSP_ASDOC_MODULE);

            // 品檢／包裝人員圖章：姓名一律以 *_id 回查 user.user_cname 為準（inspector/packer 文字欄位是快照，
            // 舊資料可能只有文字沒有 id，這種情況圖章退回純文字不畫章——沒有 user_id 就回推不出部門職稱，
            // 印一顆查無此人的章反而失真，比照 ai-rules/18 鐵則5「查無簽核人一律留白給紙本手簽」的精神）
            $inspectorName = (string)($row['inspector'] ?? '');
            $inspectorAsof = ['dept' => '', 'position' => ''];
            if (!empty($row['inspector_id'])) {
                $iu = $pdo->prepare("SELECT user_cname FROM `user` WHERE id=?");
                $iu->execute([(int)$row['inspector_id']]);
                $nm = $iu->fetchColumn();
                if ($nm) $inspectorName = (string)$nm;
                $inspectorAsof = pk_person_asof($pdo, (int)$row['inspector_id'], $bizDate);
            }
            $packerName = (string)($row['packer'] ?? '');
            $packerAsof = ['dept' => '', 'position' => ''];
            if (!empty($row['packer_id'])) {
                $pu = $pdo->prepare("SELECT user_cname FROM `user` WHERE id=?");
                $pu->execute([(int)$row['packer_id']]);
                $nm = $pu->fetchColumn();
                if ($nm) $packerName = (string)$nm;
                $packerAsof = pk_person_asof($pdo, (int)$row['packer_id'], $bizDate);
            }

            echo json_encode(['success' => true,
                'row'        => $row,
                'items'      => $items,
                'company'    => pk_company_name($pdo),
                'doc'        => $doc ? ['id' => (int)$doc['id'], 'doc_no' => $doc['doc_no'], 'doc_name' => $doc['doc_name']] : null,
                'doc_no_print' => eg_asdoc_no_asof_id($pdo, $docId, $bizDate),
                'inspector_name' => $inspectorName, 'inspector_asof' => $inspectorAsof,
                'packer_name'    => $packerName,    'packer_asof'    => $packerAsof,
            ]);
            exit;
        }

        echo json_encode(['success' => false, 'message' => '未知的動作']);
        exit;
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="zh-Hant">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>包裝排程</title>
    <link href="../../resource/css/bootstrap.css" rel="stylesheet">
    <link href="../../resource/css/font-awesome.css" rel="stylesheet">
    <link href="../../resource/css/custom.css" rel="stylesheet">
    <link href="../../resource/css/select2.min.css" rel="stylesheet">
    <style>
        /* 隱藏數字輸入框上下箭頭 */
        input[type=number]::-webkit-inner-spin-button,
        input[type=number]::-webkit-outer-spin-button { -webkit-appearance: none; margin: 0; }
        input[type=number] { -moz-appearance: textfield; appearance: textfield; }

        /* ===== 緊湊清單表格（仿 QC_check_list_test.php）===== */
        .pk-table { width: 100%; border-collapse: collapse; font-size: 13px; margin: 0; }
        .pk-table thead th {
            background: #F3F6FA; color: #5A6A7E; font-weight: 700; font-size: 12px;
            letter-spacing: .3px; padding: 9px 8px; border-bottom: 2px solid #E4E9F0;
            white-space: nowrap; vertical-align: middle;
        }
        .pk-table tbody td {
            padding: 6px 8px; border-bottom: 1px solid #F0F4F8;
            vertical-align: middle; color: #3D4B5C; white-space: nowrap;
        }
        .pk-row { cursor: pointer; }
        .pk-row:hover td { background-color: #F7FBFF; }
        .pk-row.pk-draft > td { background-color: #FFF0CC; }
        .pk-row.pk-draft:hover > td { background-color: #FFE7B0; }
        .pk-draft-tag { background: #E08A1E; color: #fff; }
        .pk-drag-handle { cursor: grab; color: #c0c0c0; font-size: 14px; }
        .pk-drag-handle:hover { color: #337ab7; }
        .pk-drag-handle:active { cursor: grabbing; }
        .pk-ro .pkg-remove, .pk-ro .pkg-bl-remove { pointer-events: none; opacity: .3; }
        .pk-noreorder .pk-drag-handle { visibility: hidden; }
        .pk-readonly #btn-save-draft, .pk-readonly #btn-save-pkg { display: none !important; }
        .pk-readonly .pk-pri-select { pointer-events: none; opacity: .6; }

        /* 左側緊急色條（細） */
        .pk-row.row-pri-E td:first-child { box-shadow: inset 4px 0 0 #E74C3C; }
        .pk-row.row-pri-U td:first-child { box-shadow: inset 4px 0 0 #F5A623; }
        .pk-row.row-pri-normal td:first-child { box-shadow: inset 4px 0 0 transparent; }

        /* 交期欄（單行） */
        .due-date { font-weight: 700; color: #34495e; }
        .due-tag { display: inline-block; margin-left: 6px; padding: 0 7px; border-radius: 10px; font-size: 11px; font-weight: 600; }
        .due-overdue { background: #fdecea; color: #d9534f; }
        .due-soon    { background: #fff4e5; color: #e8920c; }
        .due-ok      { background: #eafaf1; color: #27ae60; }
        .due-none    { color: #aaa; font-style: italic; }
        .due-shipped { background: #eef3fb; color: #3a6ea5; }

        .bom-code { font-weight: 700; color: #2c3e50; }
        .rev-badge { display:inline-block; background:#eef1f4; color:#667; border-radius:4px; padding:0 5px; font-size:11px; margin-left:4px; }
        .pk-pri-select { font-weight: 600; height: 28px; padding: 2px 6px; }

        .sortable-ghost { opacity: 0.35; }
        .sortable-ghost td { background: #d9edf7 !important; }
        .sortable-chosen td { background: #fffbe6 !important; }

        .pk-count-badge { font-size: 13px; color:#888; font-weight: normal; }
        .pk-part-link { color:#337ab7; cursor:pointer; text-decoration:underline dotted; }
        .pk-part-link:hover { color:#23527c; text-decoration:underline; }
        .pk-part-link:empty { cursor:default; text-decoration:none; }

        /* 可移動視窗 */
        .pk-float-window {
            position: fixed;
            top: 80px; left: 50%;
            transform: translateX(-50%);
            width: 900px; max-width: 95vw;
            max-height: 88vh;
            background: #fff;
            border: 1px solid #ccc;
            border-radius: 6px;
            box-shadow: 0 5px 25px rgba(0,0,0,0.3);
            z-index: 10060;
            display: none;
            flex-direction: column;
        }
        .pk-float-header {
            padding: 10px 15px;
            background: #337ab7;
            color: #fff;
            border-radius: 6px 6px 0 0;
            cursor: move;
            user-select: none;
            flex: 0 0 auto;
        }
        .pk-float-header .close { color: #fff; opacity: 0.9; }
        .pk-float-body {
            padding: 15px;
            overflow-y: auto;
            flex: 1 1 auto;
        }
        .pk-float-footer {
            padding: 10px 15px;
            border-top: 1px solid #eee;
            text-align: right;
            flex: 0 0 auto;
        }
        .pk-section-title { background: #eee; padding: 5px 10px; font-weight: bold; margin-top: 15px; margin-bottom: 10px; border-left: 3px solid #337ab7; }
        .pkg-table td { vertical-align: middle !important; }
        .pkg-checkbox-group label { margin-right: 10px; cursor: pointer; }
        .pkg-other-input { display: inline-block; width: auto; margin-left: 5px; }
        .pkg-row { margin-bottom: 5px; }
        .pkg-blister-in { display: inline-block !important; width: 64px !important; height: 30px; border: 1px solid #8c8c8c !important; background: #fff !important; vertical-align: middle; }
        .pkg-blister-row { margin-bottom: 4px; }
        .pkg-no { display: inline-block; width: 70px !important; }
        .pkg-remove { color: #d9534f; cursor: pointer; margin-left: 5px; }
        .ng-value { background-color: #f2dede !important; color: #a94442; font-weight: bold; }
        .has-error-border { border-color: #a94442 !important; box-shadow: inset 0 1px 1px rgba(0,0,0,.075), 0 0 4px rgba(169,68,66,.6); }
        #pk-window-overlay {
            position: fixed; top:0; left:0; right:0; bottom:0;
            background: rgba(0,0,0,0.25); z-index: 10055; display:none;
        }
        /* 項目編輯 Modal 需高於浮動視窗(10060) */
        #itemEditModal { z-index: 10070; }
        #pk-src-badge .label { font-size: 12px; vertical-align: middle; }

        /* 使用說明按鈕（ai-rules/08 鐵律7 全站統一樣式） */
        .page-help-btn { height:30px; font-size:13px; padding:0 12px; border:1px solid #d98a33; border-radius:15px;
            background:#F7E0BD; color:#8A5A2B; }
        .page-help-btn:hover { background:#d98a33; color:#fff; }
        @media print { .page-help-btn { display:none !important; } }
        .help-doc { font-size:13px; color:#3D4B5C; line-height:1.75; }
        .help-doc p { margin:6px 0; }

        /* 分頁（待包裝／已結案） */
        #pk-main-tabs li { cursor:pointer; }
        #pk-main-tabs .badge { background:#F0A24B; }
        /* 已包裝清單：尚未列印過檢驗表的列用淺暖綠底（2026-11-19） */
        #cl-list tr.cl-unprinted > td { background:#EAF3DC; }

        /* 已包裝清單狀態小籤 */
        .pk-status-badge { display:inline-block; padding:2px 8px; border-radius:10px; font-size:11px; font-weight:600; margin-right:6px; }
        .pk-badge-open   { background:#eaf4fd; color:#2980b9; }
        .pk-badge-closed { background:#eafaf1; color:#27ae60; }
        .pk-badge-backfill { background:#fff4e5; color:#e8920c; }

        /* 判定結果（合格/不合格/待判定）：全站暖色系固定三色，見 ai-rules/10 */
        .pk-judge-pass    { color:#8a5a0a; font-weight:600; }
        .pk-judge-fail    { color:#DD5138; font-weight:600; }
        .pk-judge-pending { color:#8a6a45; font-weight:600; }
        .pk-judge-tag { display:inline-block; padding:2px 8px; border-radius:10px; font-size:11px; font-weight:600; }
        .pk-judge-tag-pass    { background:#F7E0BD; color:#4A3524; }
        .pk-judge-tag-fail    { background:#DD5138; color:#fff; }
        .pk-judge-tag-pending { background:#EDE3D3; color:#8a6a45; }

        /* 判定結果快速篩選卡片 */
        .pk-judge-cards { display:flex; gap:8px; margin-bottom:10px; flex-wrap:wrap; }
        .pk-judge-card {
            flex:1 1 120px; min-width:110px; cursor:pointer; border:2px solid #E4D3BC; border-radius:6px;
            padding:8px 10px; background:#fff; text-align:center; user-select:none;
        }
        .pk-judge-card .n { display:block; font-size:1.4em; font-weight:bold; }
        .pk-judge-card .t { font-size:12px; color:#8a6a45; }
        .pk-judge-card.active { border-color:#C77C1A; background:#FCF7F0; }
        .pk-judge-card.jc-all.active    { border-color:#C77C1A; }
        .pk-judge-card.jc-pass.active   { border-color:#C77C1A; background:#F7E0BD; }
        .pk-judge-card.jc-fail.active   { border-color:#DD5138; background:#fbe3df; }
        .pk-judge-card.jc-pending.active{ border-color:#8a6a45; background:#EDE3D3; }
    </style>
</head>

<body class="nav-sm">
    <div class="container body">
        <div class="main_container">
            <?php include '../partPage/sideAndTopBarMenu.html' ?>

            <div class="right_col" role="main">
                <div class="">
                    <div class="page-title">
                        <div class="title_left">
                            <h3>包裝排程 <small>Packing Schedule</small></h3>
                        </div>
                        <div class="title_right">
                            <span class="pull-right" id="pk-role-badge" style="margin:6px 12px 0 4px;font-size:13px;color:#5b3a1e;background:#F7E0BD;border-radius:12px;padding:4px 12px;">目前角色：<b><?= htmlspecialchars($PK_ROLE_LABEL) ?></b></span>
                            <button class="page-help-btn pull-right" id="btn-page-help" title="使用說明" style="margin-right:8px;"><i class="fa fa-question-circle"></i> 使用說明</button>
                            <?php if ($PK_CAN_ROLE): ?>
                            <button class="btn btn-default pull-right" id="btn-role-setting" style="margin-right:8px;"><i class="fa fa-key"></i> 角色與功能設定</button>
                            <?php endif; ?>
                            <?php if ($PK_CAN_BACKFILL): ?>
                            <button class="btn btn-warning pull-right" id="btn-backfill" style="margin-right:8px;"><i class="fa fa-history"></i> 補登包裝紀錄</button>
                            <?php endif; ?>
                            <?php if ($PK_CAN_SETTING): ?><button class="btn btn-default pull-right" id="btn-setting" style="margin-right:8px;"><i class="fa fa-cog"></i> 包裝製程設定</button><?php endif; ?>
                            <?php if ($PK_CAN_PRINTSET): ?><button class="btn btn-default pull-right" id="btn-print-setting-top" style="margin-right:8px;"><i class="fa fa-print"></i> 標籤／檢驗表列印設定</button><?php endif; ?>
                            <?php if ($PK_CAN_TEMPLATE): ?><button class="btn btn-default pull-right" id="btn-template" style="margin-right:8px;"><i class="fa fa-list-alt"></i> 外觀檢驗模板</button><?php endif; ?>
                            <button class="btn btn-default pull-right" id="btn-refresh" style="margin-right:8px;"><i class="fa fa-refresh"></i> 重新整理</button>
                        </div>
                    </div>
                    <div class="clearfix"></div>

                    <ul class="nav nav-tabs" id="pk-main-tabs" style="margin-bottom:0;">
                        <li class="active" data-tab="pending"><a href="#">待包裝 <span class="badge" id="tab-pending-count"></span></a></li>
                        <li data-tab="closed"><a href="#">已包裝清單</a></li>
                        <li data-tab="inbound"><a href="#">待入庫 <span class="badge" id="tab-inb-count" style="background:#F0A24B;"></span></a></li>
                    </ul>

                    <div class="row">
                        <div class="col-md-12">
                            <div class="x_panel" id="pk-tab-pending" style="border-top:0;">
                                <div class="x_content">
                                    <p class="text-muted" style="margin-bottom:14px;">
                                        <i class="fa fa-info-circle"></i>
                                        依訂單交期由近到遠排序（<span class="text-danger">逾期排最上面</span>）；可調整急件等級或拖曳
                                        <i class="fa fa-bars"></i> 手把調整順序。點擊任一列開啟包裝檢驗填寫視窗；
                                        <span class="label pk-draft-tag">暫存中</span>（整列淡橘底）表示先前已暫存過、尚未完成包裝。
                                        <span class="pk-count-badge pull-right" id="list-count"></span>
                                    </p>
                                    <div id="list-msg"></div>
                                    <table class="table pk-table">
                                        <thead>
                                            <tr>
                                                <th width="36"></th>
                                                <th width="160">交期</th>
                                                <th width="120">緊急性</th>
                                                <th>製程</th>
                                                <th>客戶</th>
                                                <th>BOM</th>
                                                <th>料號 / 版次</th>
                                                <th width="90" class="text-right">BOM總數</th>
                                            </tr>
                                        </thead>
                                        <tbody id="bom-list">
                                            <tr><td colspan="8" class="text-center text-muted">載入中...</td></tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <div class="x_panel" id="pk-tab-inbound" style="border-top:0;display:none;">
                                <div class="x_content">
                                    <div class="row" style="margin-bottom:10px;">
                                        <div class="col-md-3"><input type="text" id="inb-f-kw" class="form-control input-sm" placeholder="BOM／料號／客戶（輸入即自動查詢）"></div>
                                        <div class="col-md-3">
                                            <select id="inb-f-st" class="form-control input-sm" data-eg-filter="輸入狀態篩選…">
                                                <option value="">全部狀態</option><option value="pending">待入庫</option><option value="partial">部分入庫</option><option value="done">已完成</option>
                                            </select>
                                        </div>
                                        <div class="col-md-6 text-right"><span class="pk-count-badge" id="inb-count"></span></div>
                                    </div>
                                    <p class="text-muted"><i class="fa fa-info-circle"></i> 資料來自包裝自主檢查表「成品入庫方式」的入庫數量，由新到舊；實際入庫位置由倉庫在「庫存管理 → 入庫單」設定，兩邊即時同步。</p>
                                    <table class="table pk-table">
                                        <thead><tr><th width="110">入庫日期</th><th>BOM</th><th>客戶</th><th>料號</th><th width="90" class="text-right">數量</th><th>備註</th><th width="90">狀態</th><th>實際入庫日期／儲位</th></tr></thead>
                                        <tbody id="inb-list"><tr><td colspan="8" class="text-center text-muted">請點「待入庫」分頁載入</td></tr></tbody>
                                    </table>
                                    <div class="text-right" id="inb-pager" style="margin-top:8px;"></div>
                                </div>
                            </div>

                            <div class="x_panel" id="pk-tab-closed" style="border-top:0;display:none;">
                                <div class="x_content">
                                    <div class="pk-judge-cards" id="cl-judge-cards">
                                        <div class="pk-judge-card jc-all active" data-judge=""><span class="n" id="jc-n-all">0</span><span class="t">全部</span></div>
                                        <div class="pk-judge-card jc-pass" data-judge="PASS"><span class="n" id="jc-n-pass">0</span><span class="t">合格</span></div>
                                        <div class="pk-judge-card jc-fail" data-judge="FAIL"><span class="n" id="jc-n-fail">0</span><span class="t">不合格</span></div>
                                        <div class="pk-judge-card jc-pending" data-judge="PENDING"><span class="n" id="jc-n-pending">0</span><span class="t">待判定</span></div>
                                    </div>
                                    <div class="row" style="margin-bottom:10px;">
                                        <div class="col-md-3">
                                            <input type="text" id="cl-f-kw" class="form-control input-sm" placeholder="BOM／料號關鍵字（輸入即自動查詢）">
                                        </div>
                                        <div class="col-md-2">
                                            <input type="date" id="cl-f-from" class="form-control input-sm">
                                        </div>
                                        <div class="col-md-2">
                                            <input type="date" id="cl-f-to" class="form-control input-sm">
                                        </div>
                                        <div class="col-md-5 text-right">
                                            <button class="btn btn-default btn-sm" id="btn-cl-reset">清除篩選(本月)</button>
                                            <button class="btn btn-default btn-sm" id="btn-cl-print"><i class="fa fa-print"></i> 列印已包裝明細</button>
                                            <button class="btn btn-default btn-sm" id="btn-cl-print-batch"><i class="fa fa-files-o"></i> 批次列印檢驗表</button>
                                            <?php if ($PK_CAN_PRINTSET): ?><button class="btn btn-default btn-sm" id="btn-print-setting"><i class="fa fa-cog"></i> 檢驗表列印設定</button><?php endif; ?>
                                        </div>
                                    </div>
                                    <p class="text-muted" style="margin-bottom:10px;">
                                        <i class="fa fa-info-circle"></i> 預設顯示本月資料；篩選 BOM／料號（同一欄，符合任一即列出）不限定年月份。
                                        已包裝完成的紀錄鎖定不可修改，<?= $PK_CAN_UNLOCK ? '管理員可點列表右側「解鎖修改」以操作確認密碼開鎖；' : '' ?>建立者本人可點自己那筆右側的「解鎖修改」，輸入自己的登入密碼後修改。已做過成品入庫的，實際入庫數量不可改，但可改本次檢驗數與直接出貨數量。
                                        「列印已包裝明細」是清單彙總表；每一列右側 <i class="fa fa-print"></i> 或「批次列印檢驗表」印的是正式的包裝自主檢查表（依目前篩選結果逐筆各自列印）。
                                        <span class="pk-count-badge pull-right" id="cl-count"></span>
                                    </p>
                                    <table class="table pk-table">
                                        <thead>
                                            <tr>
                                                <th width="110">結案日期</th>
                                                <th>BOM</th>
                                                <th>料號</th>
                                                <th>客戶</th>
                                                <th width="90" class="text-right">數量</th>
                                                <th width="70" class="text-right">NG</th>
                                                <th width="90">判定</th>
                                                <th width="90">出貨/入庫</th>
                                                <th>包裝人員</th>
                                                <th width="70">補登</th>
                                                <th width="90"></th>
                                            </tr>
                                        </thead>
                                        <tbody id="cl-list">
                                            <tr><td colspan="11" class="text-center text-muted">請點「已包裝清單」分頁載入</td></tr>
                                        </tbody>
                                    </table>
                                    <div class="text-right" id="cl-pager" style="margin-top:8px;"></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- 包裝製程設定 Modal -->
    <div class="modal fade" id="settingModal" tabindex="-1" role="dialog">
        <div class="modal-dialog" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <button type="button" class="close" data-dismiss="modal">&times;</button>
                    <h4 class="modal-title"><i class="fa fa-cog"></i> 包裝製程設定（可多選）</h4>
                </div>
                <div class="modal-body">
                    <p class="text-muted">選擇要視為「包裝製程」的製程編號，可多選。設定後此頁僅顯示這些製程的 BOM。</p>
                    <select id="setting-process" class="form-control" multiple style="width:100%;"></select>
                    <?php if ($PK_CAN_SETTING): ?>
                    <hr>
                    <p class="text-muted">可指定的「包裝人員／檢驗人員」範圍（僅管理員可設定，兩者共用同一份範圍）：選擇部門，可多選，<strong>各部門一律含底下所有子部門</strong>；不選任何部門＝不限制，全公司在職人員皆可挑選。填寫檢驗表單時挑選檢驗人員、補登舊資料時挑選包裝人員，都只能從這裡設定的部門範圍中選擇（本人不受此限制，一律可選自己）。</p>
                    <select id="setting-packer-dept" class="form-control" multiple style="width:100%;"></select>
                    <hr>
                    <p class="text-muted">預設檢驗人員（僅管理員可設定）：<strong>不論一般填寫或補登舊資料</strong>，檢驗人員一律優先預設帶入這個人；使用者仍可在表單上改選其他人。未設定時，一般填寫預設為本人，補登則<strong>不會自動變成正在操作補登的人</strong>，會要求先在表單上手動選一次才能存檔。</p>
                    <select id="setting-default-inspector" class="form-control" data-eg-filter="輸入姓名篩選..." style="width:100%;"></select>
                    <?php endif; ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-default" data-dismiss="modal">取消</button>
                    <button type="button" class="btn btn-primary" id="btn-save-setting">儲存設定</button>
                </div>
            </div>
        </div>
    </div>

    <!-- 外觀檢驗項目編輯 Modal（模板 / 料號專用 共用） -->
    <div class="modal fade" id="itemEditModal" tabindex="-1" role="dialog">
        <div class="modal-dialog modal-lg" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <button type="button" class="close" data-dismiss="modal">&times;</button>
                    <h4 class="modal-title"><i class="fa fa-list-alt"></i> <span id="item-edit-title">外觀檢驗項目</span></h4>
                </div>
                <div class="modal-body">
                    <p class="text-muted" id="item-edit-hint"></p>
                    <table class="table table-bordered" style="margin-bottom:8px;">
                        <thead>
                            <tr style="background:#f5f5f5;">
                                <th width="40">#</th>
                                <th>檢驗項目</th>
                                <th width="220">方式 / 工具</th>
                                <th width="50"></th>
                            </tr>
                        </thead>
                        <tbody id="item-edit-tbody"></tbody>
                    </table>
                    <button type="button" class="btn btn-default btn-sm" id="btn-item-add-row"><i class="fa fa-plus"></i> 新增項目</button>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-default" data-dismiss="modal">取消</button>
                    <button type="button" class="btn btn-primary" id="btn-item-save">儲存</button>
                </div>
            </div>
        </div>
    </div>

    <!-- 可移動的包裝檢驗填寫視窗 -->
    <div id="pk-window-overlay"></div>
    <div class="pk-float-window" id="pkWindow">
        <div class="pk-float-header" id="pkWindowHeader">
            <button type="button" class="close" id="pkWindowClose">&times;</button>
            <h4 style="margin:0;"><i class="fa fa-cube"></i> 包裝自主檢查表 <small id="pk-win-sub" style="color:#cde6ff;"></small></h4>
        </div>
        <div class="pk-float-body">
            <!-- 表頭資訊 -->
            <div class="well well-sm" style="background:#f9f9f9;">
                <div id="f-status-badges" style="margin-bottom:6px;"></div>
                <div class="row">
                    <div class="col-md-3"><strong>BOM：</strong><span id="f-bom"></span></div>
                    <div class="col-md-3"><strong>料號：</strong><span id="f-part" class="pk-part-link" title="點擊查看圖面"></span></div>
                    <div class="col-md-3"><strong>版次：</strong><span id="f-rev"></span></div>
                    <div class="col-md-3"><strong>客戶：</strong><span id="f-client"></span></div>
                </div>
                <div class="row" style="margin-top:6px;">
                    <div class="col-md-3"><strong>製程：</strong><span id="f-proc"></span></div>
                    <div class="col-md-3">
                        <strong>本次檢驗數：</strong>
                        <input type="number" id="f-order-qty" class="form-control input-sm" min="0"
                            style="display:inline-block;width:100px;"
                            title="自動帶入＝BOM總良品數扣掉本BOM已包裝檢驗的數量，可自行修改（分批包裝時填本次這一批）">
                        <div class="text-muted small" style="margin-top:4px;">系統帶入參考：<span id="f-order-qty-suggest">-</span>（BOM總良品數 <span id="f-order-qty-good">-</span>，已包裝 <span id="f-order-qty-prev">0</span>；原總數 <span id="f-order-qty-total">-</span>）</div>
                        <div class="small text-danger" id="f-order-qty-warn" style="display:none;"></div>
                    </div>
                    <div class="col-md-3"><strong>系統交期：</strong><span id="f-delivery"></span></div>
                    <div class="col-md-3">
                        <strong>檢驗人員：</strong>
                        <select id="f-inspector-select" class="form-control input-sm" data-eg-filter="輸入姓名篩選..." title="填寫或補登皆可指定實際檢驗的人員，候選名單依「包裝製程設定」的部門範圍"></select>
                    </div>
                </div>
                <div class="row" id="f-order-bind-wrap" style="margin-top:8px;">
                    <div class="col-md-12">
                        <strong>訂單綁定交期與數量：</strong>
                        <table class="table table-condensed table-bordered" id="f-order-bind-table" style="background:#fff;margin:6px 0 0;font-size:12px;">
                            <thead><tr><th>訂單編號</th><th>客戶單號</th><th>客戶</th><th>交期</th><th class="text-right">訂單數量</th><th class="text-right">分配數量</th></tr></thead>
                            <tbody></tbody>
                        </table>
                        <div id="f-batch-wrap" style="display:none;margin-top:8px;">
                            <strong>本BOM包裝日期與數量：</strong>
                            <table class="table table-condensed table-bordered" id="f-batch-table" style="background:#fff;margin:6px 0 0;font-size:12px;">
                                <thead><tr><th>包裝日期</th><th class="text-right">檢驗數量</th><th>狀態</th></tr></thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="row" id="f-backfill-fields" style="margin-top:8px;display:none;">
                    <div class="col-md-4">
                        <label>補登日期：<span class="text-danger">*</span></label>
                        <input type="date" id="f-record-date" class="form-control input-sm">
                    </div>
                    <div class="col-md-4" id="f-packer-wrap">
                        <label>包裝人員：</label>
                        <select id="f-packer-select" class="form-control input-sm" data-eg-filter="輸入姓名篩選..."></select>
                    </div>
                </div>
                <div class="row" id="f-unlock-fields" style="margin-top:8px;display:none;">
                    <div class="col-md-6">
                        <label class="text-danger">此紀錄已結案鎖定，輸入操作確認密碼才能存檔修改：</label>
                        <input type="password" id="f-confirm-password" class="form-control input-sm" placeholder="操作確認密碼" autocomplete="new-password">
                    </div>
                </div>
            </div>

            <!-- 1. 外觀檢驗 -->
            <div class="pk-section-title" style="display:flex; align-items:center; justify-content:space-between;">
                <span>1. 外觀檢驗 <span id="pk-src-badge"></span></span>
                <span id="pk-appearance-actions" style="font-weight:normal;"></span>
            </div>
            <table class="table table-bordered pkg-table">
                <thead>
                    <tr>
                        <th width="20%">項目</th>
                        <th width="15%">方式/工具</th>
                        <th width="15%">異常數量</th>
                        <th>處置狀況 / 備註</th>
                    </tr>
                </thead>
                <tbody id="pkg-appearance-tbody"></tbody>
                <tfoot id="pkg-appearance-tfoot" style="background:#f9f9f9; font-weight:bold;"></tfoot>
            </table>

            <!-- 判定結果（合格/不合格/待判定，擇一） -->
            <div class="pk-section-title">判定結果</div>
            <div class="well well-sm" style="background:#f9f9f9;margin-bottom:15px;">
                <label class="radio-inline"><input type="radio" name="pkg-judgement" value="" checked> 依系統自動判定</label>
                <label class="radio-inline"><input type="radio" name="pkg-judgement" value="PASS"> <span class="pk-judge-pass">合格</span></label>
                <label class="radio-inline"><input type="radio" name="pkg-judgement" value="FAIL"> <span class="pk-judge-fail">不合格</span></label>
                <label class="radio-inline"><input type="radio" name="pkg-judgement" value="PENDING"> <span class="pk-judge-pending">待判定</span></label>
                <div class="text-muted small" id="pkg-judge-hint" style="margin-top:6px;"></div>
            </div>

            <!-- 2. 防護與備註 -->
            <div class="pk-section-title">2. 防護與備註</div>
            <div class="row">
                <div class="col-md-6">
                    <label>加強防銹：</label>
                    <div class="pkg-checkbox-group">
                        <label><input type="checkbox" class="pkg-rust" value="防銹袋"> 防銹袋</label>
                        <label><input type="checkbox" class="pkg-rust" value="防銹油"> 防銹油</label>
                        <span style="display:inline-block;">
                            <label><input type="checkbox" class="pkg-rust" value="其他"> 其他</label>
                            <input type="text" class="form-control input-sm pkg-other-input pkg-rust-other" placeholder="說明" style="display:none;">
                        </span>
                    </div>
                </div>
                <div class="col-md-6">
                    <label>確認防撞：</label>
                    <div class="pkg-checkbox-group">
                        <div style="margin-bottom:5px;">
                            <label><input type="checkbox" class="pkg-collision" value="泡殼"> 泡殼</label>
                            <button type="button" class="btn btn-default btn-xs" id="btn-add-blister"><i class="fa fa-plus"></i> 新增泡殼規格</button>
                        </div>
                        <div id="pkg-blister-rows" style="margin-bottom:5px;"></div>
                        <label><input type="checkbox" class="pkg-collision" value="隔板"> 隔板</label>
                        <label><input type="checkbox" class="pkg-collision" value="氣泡紙"> 氣泡紙</label>
                        <label><input type="checkbox" class="pkg-collision" value="報紙"> 報紙</label>
                        <span style="display:inline-block;">
                            <label><input type="checkbox" class="pkg-collision" value="其他"> 其他</label>
                            <input type="text" class="form-control input-sm pkg-other-input pkg-collision-other" placeholder="說明" style="display:none;">
                        </span>
                    </div>
                </div>
            </div>
            <div class="row" style="margin-top:10px; background:#f9f9f9; padding:10px; border-radius:4px;">
                <div class="col-md-4">
                    <div class="input-group input-group-sm">
                        <span class="input-group-addon">治具/模具/量具 歸還</span>
                        <input type="number" id="pkg-return-jig" class="form-control" placeholder="數量">
                        <span class="input-group-addon">個</span>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="input-group input-group-sm">
                        <span class="input-group-addon">樣品 歸還</span>
                        <input type="number" id="pkg-return-sample" class="form-control" placeholder="數量">
                        <span class="input-group-addon">個</span>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="input-group input-group-sm">
                        <span class="input-group-addon">架機件 歸還</span>
                        <input type="number" id="pkg-return-fixture" class="form-control" placeholder="數量">
                        <span class="input-group-addon">個</span>
                    </div>
                </div>
            </div>

            <!-- 3. 容器與出貨 -->
            <div class="pk-section-title">3. 容器與出貨</div>
            <div id="pkg-rows-container"></div>
            <button class="btn btn-default btn-sm" id="btn-add-pkg-row"><i class="fa fa-plus"></i> 新增容器</button>
            <div id="pkg-container-hint" class="text-danger small" style="margin-top:4px;"></div>
            <div class="row" style="margin-top:10px;">
                <div class="col-md-6">
                    <label>包裝說明：</label>
                    <input type="text" id="pkg-shipment-desc" class="form-control input-sm" placeholder="例如: 100 x 5 桶 + 20 = 520">
                    <div style="margin-top:8px;">
                        <label><input type="checkbox" id="pkg-direct-ship"> <strong>直接出貨</strong>（本批有數量不入庫、直接出給客戶）</label>
                        <div class="form-inline" id="pkg-ship-now-wrap" style="display:none;margin-top:4px;">
                            <label>本次出貨數量：</label>
                            <input type="number" id="pkg-ship-now-qty" class="form-control input-sm" style="width:100px;" min="1">
                        </div>
                        <div class="form-inline" style="margin-top:6px;">
                            <label>來料不良退回數：</label>
                            <input type="number" id="pkg-ng-return-material" class="form-control input-sm" style="width:80px;" min="0" placeholder="0">
                            <label style="margin-left:12px;">加工不良數：</label>
                            <input type="number" id="pkg-ng-process-defect" class="form-control input-sm" style="width:80px;" min="0" placeholder="0">
                        </div>
                        <div class="text-muted small" id="pkg-ng-breakdown-hint" style="margin-top:4px;"></div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div id="f-storage-wrap">
                        <label>成品入庫方式：<span id="f-storage-required" class="text-danger" style="display:none;">*</span></label>
                        <div class="form-inline">
                            <label class="radio-inline"><input type="radio" name="pkg-storage-method" value="direct" checked> 直接入庫</label>
                            <label class="radio-inline"><input type="radio" name="pkg-storage-method" value="pallet"> 棧板+膠膜</label>
                            <input type="number" id="pkg-pallet-qty" class="form-control input-sm" style="width:80px;display:inline-block;" placeholder="棧板數">
                        </div>
                        <div class="form-inline" style="margin-top:5px;">
                            <label>實際入庫數：</label>
                            <input type="number" id="pkg-actual-qty" class="form-control input-sm" style="width:100px;" placeholder="實際數量">
                            <span class="text-muted small">(預設: BOM總數 - NG數)</span>
                        </div>
                        <div style="margin-top:8px;">
                            <label>入庫容器與數量：</label>
                            <div id="pkg-stock-rows"></div>
                            <button type="button" class="btn btn-default btn-xs" id="btn-add-stock-row"><i class="fa fa-plus"></i> 新增入庫容器</button>
                            <div id="pkg-stock-hint" class="text-danger small" style="margin-top:4px;"></div>
                        </div>
                    </div>
                    <div class="well well-sm" style="margin-top:8px;margin-bottom:0;padding:8px;">
                        本次數量（出貨＋入庫）：<strong id="pkg-total-now" style="font-size:1.1em;">0</strong>
                        <span class="text-muted small" id="pkg-total-now-hint"></span>
                    </div>
                </div>
            </div>

            <!-- 備註 -->
            <div class="pk-section-title">4. 備註</div>
            <textarea id="pkg-remark" class="form-control" rows="2" placeholder="輸入此包裝檢驗的相關備註..."></textarea>
        </div>
        <div class="pk-float-footer">
            <button type="button" class="btn btn-default" id="pkWindowCancel">取消</button>
            <button type="button" class="btn btn-default" id="btn-print-label" style="float:left;"><i class="fa fa-tag"></i> 列印標籤</button>
            <button type="button" class="btn btn-default" id="btn-save-draft"><i class="fa fa-clock-o"></i> 暫存</button>
            <button type="button" class="btn btn-success" id="btn-save-pkg"><i class="fa fa-check"></i> 完成包裝</button>
        </div>
    </div>

    <!-- 包裝標籤列印（70x50mm）：每箱數量自動算張數與餘數 -->
    <div id="labelModal" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;z-index:10100;background:rgba(0,0,0,.4);overflow-y:auto;"><div class="modal-dialog"><div class="modal-content">
        <div class="modal-header"><button type="button" class="close lb-close">&times;</button>
            <h4 class="modal-title"><i class="fa fa-tag"></i> 列印包裝標籤（70 x 50 mm）</h4></div>
        <div class="modal-body">
            <div class="row">
                <div class="col-sm-6"><label>總數量（可修改）</label>
                    <input type="number" id="lb-total" class="form-control" min="1" data-eg-skip></div>
            </div>
            <table class="table table-condensed" style="margin:10px 0 0;">
                <thead><tr><th style="width:50%;">包裝數量</th><th>每箱數量（?入）<small class="text-muted">不填＝此列只有一箱</small></th></tr></thead>
                <tbody id="lb-rows"></tbody>
            </table>
            <div id="lb-calc" class="well well-sm" style="margin-top:10px;margin-bottom:0;">請輸入包裝數量</div>
            <div id="lb-err" class="text-danger small" style="margin-top:6px;"></div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-default lb-close">取消</button>
            <button type="button" class="btn btn-primary" id="lb-print"><i class="fa fa-print"></i> 列印</button></div>
    </div></div></div>

    <?php if ($PK_CAN_BACKFILL): ?>
    <!-- 補登包裝紀錄：搜尋尚未有任何包裝紀錄的 BOM 製程 -->
    <div class="modal fade" id="backfillModal" tabindex="-1" role="dialog">
        <div class="modal-dialog modal-lg" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <button type="button" class="close" data-dismiss="modal">&times;</button>
                    <h4 class="modal-title"><i class="fa fa-history"></i> 補登包裝紀錄（僅限補舊資料用）</h4>
                </div>
                <div class="modal-body">
                    <p class="text-muted">搜尋<strong>尚未有包裝紀錄</strong>、或<strong>已包裝一部分但還沒包完（分批包裝）</strong>的 BOM 製程（不限狀態，含已完工／已結案的舊資料）。已包裝完的請至「已包裝清單」解鎖修改，不要重複補登。</p>
                    <div class="input-group input-group-sm" style="margin-bottom:10px;">
                        <span class="input-group-addon"><i class="fa fa-search"></i></span>
                        <input type="text" id="bf-kw" class="form-control" placeholder="輸入 BOM / 料號 / 客戶關鍵字...">
                        <span class="input-group-btn"><button class="btn btn-primary" id="bf-search-btn">搜尋</button></span>
                    </div>
                    <table class="table table-hover pk-table" style="font-size:13px;">
                        <thead><tr><th>BOM</th><th>製程</th><th>料號/版次</th><th>客戶</th><th class="text-right">BOM總數</th><th width="70"></th></tr></thead>
                        <tbody id="bf-result"><tr><td colspan="6" class="text-center text-muted">請輸入關鍵字搜尋</td></tr></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($PK_CAN_ROLE): ?>
    <!-- 角色與功能設定（module=packing_schedule）；使用者與角色的對應請至 user_permissions.php 指派 -->
    <div class="modal fade" id="roleModal" tabindex="-1" role="dialog"><div class="modal-dialog modal-lg"><div class="modal-content">
        <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button>
            <h4 class="modal-title"><i class="fa fa-key"></i> 包裝排程 — 角色與功能設定</h4></div>
        <div class="modal-body">
            <p class="text-muted" style="font-size:12px;">在此建立/命名角色並勾選其功能；使用者與角色的對應請至 <b>人員權限設定（user_permissions）</b>。系統管理員角色固定擁有全部權限，不可修改。一般包裝填寫（暫存/完成包裝）本頁維持全體登入者皆可使用，此處僅管理「補登舊資料」相關的進階權限。</p>
            <div class="row">
                <div class="col-md-5">
                    <div class="input-group input-group-sm" style="margin-bottom:6px;">
                        <input type="text" id="new-role-name" class="form-control" placeholder="新角色名稱…">
                        <span class="input-group-btn"><button class="btn btn-success" id="btn-add-role">新增</button></span>
                    </div>
                    <div class="list-group" id="role-list" style="max-height:320px;overflow:auto;"></div>
                </div>
                <div class="col-md-7">
                    <div id="role-feat-area" style="display:none;">
                        <h5>角色「<span id="rf-role-name"></span>」的功能</h5>
                        <div id="rf-checks"></div>
                        <div style="margin-top:10px;">
                            <button class="btn btn-primary btn-sm" id="btn-save-feats"><i class="fa fa-check"></i> 儲存功能</button>
                            <button class="btn btn-default btn-sm" id="btn-rename-role">改名</button>
                            <button class="btn btn-danger btn-sm pull-right" id="btn-del-role"><i class="fa fa-trash"></i> 刪除角色</button>
                            <span class="text-muted" id="rf-msg" style="margin-left:8px;"></span>
                        </div>
                    </div>
                    <div id="role-feat-empty" class="text-muted">← 請於左側選擇一個角色</div>
                </div>
            </div>
        </div>
    </div></div></div>
    <?php endif; ?>

    <?php if ($PK_CAN_PRINTSET): ?>
    <!-- 已結案檢驗表列印設定：AS 文件編號綁定（ai-rules/16 一之三，僅管理員可改） -->
    <div class="modal fade" id="printSetModal" tabindex="-1" role="dialog"><div class="modal-dialog"><div class="modal-content">
        <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button>
            <h4 class="modal-title"><i class="fa fa-print"></i> 已結案檢驗表 — 列印設定</h4></div>
        <div class="modal-body">
            <p class="text-muted" style="font-size:12px;">綁定的 AS 文件決定正式列印版的表頭名稱與頁尾右下角編號（版次依每筆紀錄自己的檢驗日期回推）。預設已綁定 <strong>3-SM-01-01 包裝自主檢查表</strong>，可依實際使用的表單改綁其他文件。</p>
            <label>目前綁定：</label>
            <div style="margin:6px 0 10px;"><span id="pki-asdoc-label" style="font-weight:600;"></span></div>
            <button type="button" class="btn btn-default btn-sm" id="pki-asdoc-pick"><i class="fa fa-search"></i> 選擇 AS 文件</button>
            <button type="button" class="btn btn-link btn-sm" id="pki-asdoc-clear">解除綁定</button>

            <hr>
            <p class="text-muted" style="font-size:12px;"><strong>包裝標籤（70x50mm）</strong>右下角印的 AS 文件編號：</p>
            <div style="margin:6px 0 10px;"><span id="pki-label-asdoc-label" style="font-weight:600;"></span></div>
            <button type="button" class="btn btn-default btn-sm" id="pki-label-asdoc-pick"><i class="fa fa-search"></i> 選擇標籤 AS 文件</button>
            <button type="button" class="btn btn-link btn-sm" id="pki-label-asdoc-clear">解除綁定</button>

            <hr>
            <p class="text-muted" style="font-size:12px;">印在表單右上角的<strong>單號</strong>（例：PK20161005001＝前綴＋包裝日期＋當天流水號3碼），於每筆紀錄<strong>第一次完成包裝結案時</strong>依下列編碼原則自動產生並永久保留；<strong>修改編碼原則不會改掉已經產生過的編號，只影響修改之後才結案的新紀錄</strong>。</p>
            <div class="row">
                <div class="col-sm-6">
                    <label>編號前綴</label>
                    <input type="text" id="pki-packno-prefix" class="form-control" maxlength="10" placeholder="PK">
                </div>
                <div class="col-sm-6">
                    <label>流水號位數</label>
                    <input type="number" id="pki-packno-digits" class="form-control" min="1" max="6" value="3">
                </div>
            </div>
            <p class="text-muted" style="font-size:12px;margin-top:6px;">範例：<span id="pki-packno-sample" style="font-weight:600;"></span></p>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-default" data-dismiss="modal">取消</button>
            <button type="button" class="btn btn-primary" id="btn-save-print-setting">儲存</button>
        </div>
    </div></div></div>
    <?php endif; ?>

    <!-- 使用說明 -->
    <div class="modal fade" id="helpUseMask" tabindex="-1" role="dialog">
        <div class="modal-dialog" role="document"><div class="modal-content">
            <div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button><h4 class="modal-title">包裝排程 — 使用說明</h4></div>
            <div class="modal-body help-doc">
                <p><strong>功能說明：</strong>依訂單交期排序待包裝的製程，可填寫外觀檢驗、防護、容器與出貨資訊，完成後自動通知生管安排出貨。</p>
                <p><strong>操作步驟：</strong></p>
                <ol>
                    <li>點擊清單中任一列開啟填寫視窗。</li>
                    <li>填寫外觀檢驗項目、防護與容器資訊。<strong>容器的數量為必填</strong>，未填寫時暫存不受影響，但按「完成包裝」結案會被擋下並提醒。</li>
                    <li>若本批數量有一部分要<strong>直接出貨</strong>，勾選「直接出貨」並填入本次出貨數量；若還有剩餘數量，需再選擇成品入庫方式。可一併填入「來料不良退回數」「加工不良數」細分NG組成，兩者相加不可大於NG總數（＝原總數與良品數的差額，加上外觀檢驗這次新發現的異常數量）。</li>
                    <li>若「判定結果」不手動勾選，存檔時系統會自動判定：良品數＝BOM總數（全數完成且零NG）才自動判為<strong>合格</strong>，其餘一律列為<strong>待判定</strong>，需人工確認後手動改成合格或不合格。</li>
                    <li>尚未填完可按「<strong>暫存</strong>」，資料會保留、BOM 仍留在待包裝清單（標示「暫存中」），可稍後回來繼續填寫。</li>
                    <li>填完按「<strong>完成包裝</strong>」即結案：紀錄鎖定不可再修改、BOM 從待包裝清單移除並列入「已包裝清單」、同時通知生管可安排出貨。</li>
                </ol>
                <p><strong>重要行為 / 常見疑問：</strong></p>
                <ul>
                    <li>「BOM總數」是整張 BOM 的總數量，因為同一張 BOM 可能分批送到包裝，這裡顯示的不是本次的數量。</li>
                    <li>「訂單綁定交期與數量」列出這張 BOM 目前綁定的訂單資料；若查無綁定，會退回顯示系統交期。</li>
                    <li>「判定結果」分合格／不合格／待判定三種，擇一：不合格一律要人工手動勾選，系統不會自動判不合格；「已包裝清單」上方的卡片可依判定結果快速篩選（全部／合格／不合格／待判定），數字是該篩選條件下符合的筆數。</li>
                    <li>已結案的紀錄無法直接修改，需由管理員在「已包裝清單」點「解鎖修改」並輸入操作確認密碼。</li>
                    <?php if ($PK_CAN_BACKFILL): ?><li>「補登包裝紀錄」僅能用於<strong>完全沒有包裝紀錄</strong>的舊 BOM，已有紀錄的請改用「已包裝清單」解鎖修改。<?= $PK_CAN_BACKFILL_PACKER ? '你目前有權限可指定其他人為包裝人員；管理員可在「包裝製程設定」限制可挑選的部門範圍（含子部門），未設定則全公司在職人員皆可選。' : '你目前只能以自己的身分補登，如需指定他人請洽管理員授權。' ?>由補登建立的紀錄若先按「暫存」，之後不論用點列或已包裝清單解鎖再打開，補登日期與包裝人員欄位一樣看得到、改得動，不會消失。</li><?php endif; ?>
                    <li>「已包裝清單」每一列右側 <i class="fa fa-print"></i> 可列印這一筆的正式<strong>包裝自主檢查表</strong>（依該筆紀錄的檢驗日期回推版次，品檢／包裝人員蓋帶日期的圖章，右上角印<strong>單號</strong>）；「批次列印檢驗表」依目前的篩選結果（關鍵字／日期區間／判定卡片）一次逐筆各自開視窗列印，不會合併成一份文件，筆數較多時會先提醒可能出現瀏覽器快顯封鎖。</li>
                    <li><strong>單號</strong>在第一次「完成包裝」結案時自動產生並永久保留，格式為「前綴＋包裝日期（檢驗日期）YYYYMMDD＋同一天的流水號3碼」（預設前綴 PK，例：PK20261005001）；<?= $PK_CAN_ADMIN ? '前綴與流水號位數可在「檢驗表列印設定」調整，' : '' ?><strong>調整編碼原則不會改掉已經產生過的編號，只影響調整之後才結案的新紀錄</strong>。</li>
                </ul>
                <p><strong>設定入口：</strong>包裝製程設定／外觀檢驗模板（頁首按鈕）；補登可指定包裝人員的部門範圍在「包裝製程設定」跳窗內（僅管理員看得到）；已包裝清單的「檢驗表列印設定」（僅管理員看得到）可改綁列印用的 AS 文件編號（預設綁定 3-SM-01-01）與<strong>單號的前綴／流水號位數</strong>。</p>
                <p><strong>權限角色：</strong>一般包裝填寫（暫存/完成包裝、勾選判定結果）與檢驗表列印全體登入者皆可使用；「補登舊資料」與「指定補登包裝人員」「解鎖修改已結案紀錄／角色與功能設定」「設定包裝人員部門範圍」「檢驗表列印設定」由管理員於本頁「角色與功能設定」指派角色，再到人員權限設定指派給人員。</p>
            </div>
        </div></div>
    </div>

    <script src="../../resource/js/jquery.min.js"></script>
    <script src="../../resource/js/bootstrap.min.js"></script>
    <script src="../../resource/js/custom.min.js"></script>
    <!-- 站內網路連不到外部 CDN（已知限制，見 CLAUDE.md）：可移動視窗改走站上既有的原生拖曳寫法，
         不再引用 jQuery UI；拖曳排序與多選下拉改走本機既有的 Sortable.min.js／select2.min.js -->
    <script src="../../resource/js/Sortable.min.js"></script>
    <script src="../../resource/js/select2.min.js"></script>
    <script src="../../resource/js/eg_date_fmt.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_date_fmt.js') ?>"></script>
    <script src="../../resource/js/eg_input_rules.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_input_rules.js') ?>"></script>
    <!-- 已結案檢驗表正式列印（2026-09-24）：ai-rules/16（AS文件綁定＋版次回推）／18（圖章）／23（列印紀錄） -->
    <script src="../../resource/js/eg_stamp_tpl.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_stamp_tpl.js') ?>"></script>
    <script src="../../resource/js/eg_stamp.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_stamp.js') ?>"></script>
    <script src="../../resource/js/eg_asdoc_picker.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_asdoc_picker.js') ?>"></script>
    <script src="../../resource/js/eg_print_log.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_print_log.js') ?>"></script>
    <script>
    $(function () {
        var API = 'packing_schedule.php';
        var currentRow = null;       // 目前開啟視窗的列資料
        var currentItems = [];       // 目前檢驗項目
        var currentDId = null;       // 目前料號 d_id
        var currentSource = 'none';  // custom / template / none
        var sortableInstance = null;
        var itemEditMode = 'template'; // template / custom
        var currentMode = 'normal';  // normal / backfill / editClosed / view
        var currentPkgId = null;     // 續編/補登/解鎖修改中的 qc_packing_inspection.packing_inspection_id
        var currentBomTotalQty = null; // 這張 BOM 真正的總數量（來自 bom.sqty，非可手改的 f-order-qty），判定結果自動認定合格要比對這個
        var currentIsClosed = false; // 目前這筆是否為已結案（解鎖修改中）
        // 目前這筆既有紀錄本身是不是「補登建立」的（is_backfill=1）——不等於 currentMode==='backfill'
        // （currentMode==='backfill' 是「正在用補登流程新建一筆」；這個旗標是「續編/解鎖修改一筆本來就是
        // 補登建立的既有紀錄」，讓管理員可以繼續調整補登日期／包裝人員，不因為用一般點列開啟就看不到）
        var currentIsBackfillRecord = false;

        function pkEsc(s) {
            return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }

        // 數字格式：小數點後皆為0則省略
        function fmtNum(v) {
            if (v === null || v === undefined || v === '') return '';
            var n = parseFloat(v);
            if (isNaN(n)) return v;
            return (n % 1 === 0) ? n.toString() : n.toString();
        }

        function rowPriClass(p) {
            if (p === 'E') return 'row-pri-E';
            if (p === 'U') return 'row-pri-U';
            return 'row-pri-normal';
        }
        // 交期欄位 HTML（含逾期/倒數天數）；若此 BOM 已有實際出貨紀錄，改顯示出貨單日期（不再顯示交期倒數，
        // 已經出貨的批次再提醒逾期沒有意義，也避免使用者誤以為還沒出貨）
        function dueCell(dateStr, shipDate) {
            if (shipDate) return '<span class="due-date">' + shipDate + '</span><span class="due-tag due-shipped">已出貨</span>';
            if (!dateStr) return '<span class="due-none">無交期</span>';
            var d = new Date(dateStr + 'T00:00:00');
            var today = new Date(); today.setHours(0, 0, 0, 0);
            var diff = Math.round((d - today) / 86400000);
            var tag, cls;
            if (diff < 0)      { cls = 'due-overdue'; tag = '逾期 ' + (-diff) + ' 天'; }
            else if (diff === 0) { cls = 'due-overdue'; tag = '今天到期'; }
            else if (diff <= 7) { cls = 'due-soon'; tag = '剩 ' + diff + ' 天'; }
            else               { cls = 'due-ok'; tag = '剩 ' + diff + ' 天'; }
            return '<span class="due-date">' + dateStr + '</span><span class="due-tag ' + cls + '">' + tag + '</span>';
        }

        // ---------- 載入清單 ----------
        function loadList() {
            $('#bom-list').html('<tr><td colspan="9" class="text-center text-muted">載入中...</td></tr>');
            $.post(API, { action: 'list_boms' }, function (res) {
                if (!res.success) { alert('載入失敗: ' + res.message); return; }
                if (res.need_setting) {
                    $('#list-msg').html('<div class="alert alert-warning"><i class="fa fa-exclamation-triangle"></i> 尚未設定包裝製程編號，請點右上角「包裝製程設定」。</div>');
                    $('#bom-list').html('<tr><td colspan="8" class="text-center text-muted">—</td></tr>');
                    $('#list-count').text('');
                    return;
                }
                $('#list-msg').html('');
                if (!res.data.length) {
                    $('#bom-list').html('<tr><td colspan="8" class="text-center text-muted" style="padding:30px;"><i class="fa fa-check-circle text-success" style="font-size:22px;"></i><br>目前沒有待包裝檢驗的 BOM</td></tr>');
                    $('#list-count').text('');
                    return;
                }
                $('#list-count').html('共 <strong>' + res.data.length + '</strong> 筆待包裝');
                $('#tab-pending-count').text(res.data.length);
                var html = '';
                res.data.forEach(function (r) {
                    var rev = r.Revision ? ('<span class="rev-badge">版 ' + r.Revision + '</span>') : '';
                    var draftTag = r.has_draft ? ' <span class="label pk-draft-tag">暫存中</span>' : '';
                    html += '<tr class="pk-row ' + rowPriClass(r.eff_priority) + (r.has_draft ? ' pk-draft' : '') + '" data-fid="' + r.bom_ing_fid + '">' +
                        '<td class="text-center"><i class="fa fa-bars pk-drag-handle" title="拖曳調整順序"></i></td>' +
                        '<td>' + dueCell(r.delivery_date, r.ship_date) + (r.order_cnt ? ' <span class="text-muted small">(綁定' + r.order_cnt + '張訂單)</span>' : '') + '</td>' +
                        '<td>' +
                          '<select class="form-control input-sm pk-pri-select" onclick="event.stopPropagation();"' + (PK_CAN_REORDER ? '' : ' disabled title="需要「調整順序」權限才能更改緊急性"') + '>' +
                            '<option value="" ' + (r.eff_priority !== 'E' && r.eff_priority !== 'U' ? 'selected' : '') + '>一般</option>' +
                            '<option value="U" ' + (r.eff_priority === 'U' ? 'selected' : '') + '>急件</option>' +
                            '<option value="E" ' + (r.eff_priority === 'E' ? 'selected' : '') + '>特急</option>' +
                          '</select>' +
                        '</td>' +
                        '<td><span class="label label-info" style="font-size:12px;">' + (r.ProcessName || ('製程' + r.process_no)) + '</span>' + draftTag + '</td>' +
                        '<td>' + (r.Client_Name || '') + '</td>' +
                        '<td><span class="bom-code">' + r.bom + '</span></td>' +
                        '<td>' + (r.part_no || '') + ' ' + rev + '</td>' +
                        '<td class="text-right"><strong>' + (function(){
                            var total = r.bom_total_qty != null ? r.bom_total_qty : r.sqty;
                            var good = r.good_qty != null ? r.good_qty : total;
                            // 沒有報廐（良品數＝總數）時只印一個數字，免得每一列都多印一次一樣的東西；
                            // 有報廐才印「良品 / 原總數」讓現場一眼看出這批已經少了幾件
                            var s = good == total ? fmtNum(total) : (fmtNum(good) + ' <span class="text-muted small">/ ' + fmtNum(total) + '</span>');
                            if (r.packed_qty > 0) s += '<div class="text-muted small" style="font-weight:normal">已包 ' + fmtNum(r.packed_qty) + '，尚餘 ' + fmtNum(Math.max(0, good - r.packed_qty)) + '</div>';
                            return s;
                        })() + '</strong></td>' +
                        '</tr>';
                });
                $('#bom-list').html(html);
                // 把列資料存到 DOM
                $('#bom-list tr').each(function (i) {
                    $(this).data('row', res.data[i]);
                });
                initSortable();
            }, 'json').fail(function () { alert('連線失敗'); });
        }

        // ---------- 拖曳排序 ----------
        function initSortable() {
            var el = document.getElementById('bom-list');
            if (sortableInstance) { sortableInstance.destroy(); sortableInstance = null; }
            if (!PK_CAN_REORDER) return;
            sortableInstance = new Sortable(el, {
                handle: '.pk-drag-handle',
                animation: 150,
                ghostClass: 'sortable-ghost',
                onEnd: function () {
                    var order = [];
                    $('#bom-list tr').each(function () {
                        var fid = $(this).data('fid');
                        if (fid) order.push(fid);
                    });
                    $.post(API, { action: 'save_sort', order: order }, function (res) {
                        if (!res.success) { alert('排序儲存失敗: ' + res.message); }
                    }, 'json');
                }
            });
        }

        // ---------- 緊急性下拉 ----------
        $(document).on('change', '.pk-pri-select', function (e) {
            e.stopPropagation();
            var $tr = $(this).closest('tr');
            var fid = $tr.data('fid');
            var pri = $(this).val();
            $.post(API, { action: 'set_priority', bom_ing_fid: fid, priority_type: pri }, function (res) {
                if (res.success) { loadList(); } // 重新排序
                else alert('設定失敗: ' + res.message);
            }, 'json');
        });

        // ---------- 點列開啟視窗 ----------
        $(document).on('click', '.pk-row', function () {
            var r = $(this).data('row');
            if (!r) return;
            openWindow(r, 'normal');
        });

        var PK_CAN_BACKFILL = <?= $PK_CAN_BACKFILL ? 'true' : 'false' ?>;
        var PK_CAN_BACKFILL_PACKER = <?= $PK_CAN_BACKFILL_PACKER ? 'true' : 'false' ?>;
        var PK_CAN_ADMIN = <?= $PK_CAN_ADMIN ? 'true' : 'false' ?>;
        var PK_READONLY = <?= $PK_READONLY ? 'true' : 'false' ?>;
        var PK_LOCK_ACTUAL = null;   // 已做過成品入庫時，實際入庫數量鎖定為此值（null＝不鎖）
        var PK_CAN_REORDER = <?= $PK_CAN_REORDER ? 'true' : 'false' ?>;
        var PK_CAN_LABEL = <?= $PK_CAN_LABEL ? 'true' : 'false' ?>;
        if (PK_READONLY) document.body.classList.add('pk-readonly');
        if (!PK_CAN_REORDER) document.body.classList.add('pk-noreorder');
        var PK_CAN_SETTING = <?= $PK_CAN_SETTING ? 'true' : 'false' ?>;
        var PK_CAN_UNLOCK = <?= $PK_CAN_UNLOCK ? 'true' : 'false' ?>;
        var PK_CUR_UID = <?= (int)$user_id ?>;
        var PK_CUR_UNAME = <?= json_encode($user_cname, JSON_UNESCAPED_UNICODE) ?>;

        function todayStr() {
            var d = new Date();
            return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
        }

        // mode: 'normal'=一般填寫／續編暫存 'backfill'=管理員補登 'editClosed'=已結案解鎖修改 'view'=唯讀檢視
        function openWindow(r, mode) {
            mode = mode || 'normal';
            currentMode = mode;
            currentRow = r;
            currentPkgId = null;
            currentIsClosed = false;
            $('#f-bom').text(r.bom);
            $('#f-part').text(r.part_no || '');
            $('#f-rev').text(r.Revision || '');
            $('#f-client').text(r.Client_Name || '');
            $('#f-proc').text(r.ProcessName || ('製程' + r.process_no));
            $('#f-delivery').text(r.delivery_date || '無');
            var rTotalQty0 = (r.bom_total_qty != null ? r.bom_total_qty : r.sqty) || 0;
            currentGoodTotal = r.good_qty != null ? parseFloat(r.good_qty) : rTotalQty0;
            currentPrevSum = 0;
            $('#f-order-qty').val(currentGoodTotal);
            $('#f-order-qty-total').text(fmtNum(rTotalQty0));
            $('#f-batch-wrap').hide(); $('#f-batch-table tbody').empty();
            $('#pk-win-sub').text('- ' + r.bom);
            currentBomTotalQty = (r.bom_total_qty != null) ? parseFloat(r.bom_total_qty) : (r.sqty != null ? parseFloat(r.sqty) : null);

            // 重置表單
            $('#pkg-appearance-tbody').empty();
            $('#pkg-appearance-tfoot').empty();
            $('input[name="pkg-judgement"][value=""]').prop('checked', true);
            $('#pkg-judge-hint').text('');
            $('.pkg-rust, .pkg-collision').prop('checked', false).closest('label').removeClass('active');
            $('.pkg-rust-other, .pkg-collision-other').val('').hide();
            $('#pkg-blister-rows').empty();
            $('#pkg-return-jig, #pkg-return-sample, #pkg-return-fixture, #pkg-shipment-desc, #pkg-pallet-qty, #pkg-actual-qty, #pkg-remark').val('');
            $('#pkg-ng-return-material, #pkg-ng-process-defect').val('');
            $('#pkg-ng-breakdown-hint').text('').removeClass('text-danger');
            $('input[name="pkg-storage-method"][value="direct"]').prop('checked', true);
            $('#pkg-direct-ship').prop('checked', false);
            $('#pkg-ship-now-wrap').hide();
            $('#pkg-ship-now-qty').val('');
            $('#f-storage-wrap').show();
            $('#pkg-rows-container').empty();
            $('#pkg-stock-rows').empty(); $('#pkg-stock-hint').text('');
            $('#f-confirm-password').val('');
            PK_LOCK_ACTUAL = null; $('#pkg-actual-qty').prop('readonly', false);
            $('#f-unlock-fields').hide();
            currentIsBackfillRecord = false;
            $('#f-backfill-fields').toggle(mode === 'backfill');
            setFormReadOnly(mode === 'view');
            // 列印標籤：完成包裝（結案）儲存後才顯示，開啟已結案紀錄（檢視／解鎖修改）時才出現
            $('#btn-print-label').toggle(PK_CAN_LABEL && (mode === 'view' || mode === 'editClosed'));
            // 檢驗人員：先套用預設值（一般填寫＝本人／補登＝管理員設定的預設檢驗人員，嚴禁自動變成
            // 正在操作補登的人），若這筆製程已有既有紀錄（暫存續編／已結案解鎖修改）稍後由
            // fillFromRecord() 依既有紀錄覆蓋
            loadInspectorOptions(function () { applyInspectorDefault(mode === 'backfill'); });

            if (mode === 'backfill') {
                $('#f-record-date').val(todayStr()).attr('max', todayStr());
                loadPackerOptions();
            }

            // 載入外觀檢驗項目（先料號專用、無則預設模板）＋訂單綁定交期＋既有暫存紀錄
            $.post(API, { action: 'get_form', bom: r.bom, bom_ing_fid: r.bom_ing_fid, exclude_id: r.edit_id || 0 }, function (res) {
                if (!res.success) { alert('載入失敗: ' + res.message); return; }
                currentItems = res.items || [];
                currentDId = res.d_id || null;
                currentSource = res.source || 'none';
                renderSourceBadge();
                renderAppearance();
                renderOrderBind(res.order_bind || []);
                if (res.bom_total_qty != null && res.bom_total_qty !== '') {
                    currentGoodTotal = parseFloat(res.good_qty != null ? res.good_qty : res.bom_total_qty);
                    $('#f-order-qty-total').text(fmtNum(res.bom_total_qty));
                    currentBomTotalQty = parseFloat(res.bom_total_qty);
                }
                renderBatches(res.prev_batches || []);
                $('#f-order-qty').val(currentPrevRemain());
                checkQtyLimit();
                addPkgRow();
                if (mode === 'normal' && res.draft) {
                    fillFromRecord(res.draft, false);
                } else {
                    calcActualQty();
                    checkContainerQty();
                }
                renderStatusBadges();
                showWindow();
            }, 'json');
        }

        // 開啟已結案紀錄（檢視／解鎖修改）
        function openClosedRecord(id, unlock) {
            $.post(API, { action: 'get_closed_detail', id: id }, function (res) {
                if (!res.success) { alert('載入失敗: ' + (res.message || '')); return; }
                var row = res.row, hdr = row.header || {};
                var r = {
                    bom_ing_fid: row.bom_ing_fid, bom: row.bom, part_no: row.part_no || (hdr.part_no || ''),
                    Revision: hdr.Revision || '', Client_Name: row.customer_name,
                    process_no: hdr.process_no, ProcessName: hdr.ProcessName,
                    delivery_date: null, bom_total_qty: row.bom_total_qty, sqty: row.order_qty,
                    edit_id: row.packing_inspection_id
                };
                openWindow(r, unlock ? 'editClosed' : 'view');
                // openWindow 是非同步載入題庫，等它做完再覆蓋成這筆紀錄的內容
                var waitFill = setInterval(function () {
                    if (!$('#pkWindow').is(':visible')) return;
                    clearInterval(waitFill);
                    fillFromRecord(row, unlock);
                    if (!unlock) setFormReadOnly(true);
                    if (unlock) {
                        $('#f-unlock-fields label').text(PK_CAN_UNLOCK ? '此紀錄已包裝完成鎖定，輸入操作確認密碼才能存檔修改：' : '此紀錄已包裝完成鎖定，輸入你自己的登入密碼才能存檔修改（僅限本人建立的單據）：');
                        $('#f-confirm-password').attr('placeholder', PK_CAN_UNLOCK ? '操作確認密碼' : '你的登入密碼');
                        if ((row.received_qty * 1) > 0) {
                            PK_LOCK_ACTUAL = parseFloat(row.warehouse_qty) || 0;
                            $('#pkg-actual-qty').val(PK_LOCK_ACTUAL).prop('readonly', true);
                            $('#pkg-total-now-hint').text('（已入庫 ' + row.received_qty + '，實際入庫數量鎖定；可改本次檢驗數與直接出貨數量）');
                            calcActualQty();
                        }
                    }
                }, 120);
            }, 'json');
        }

        function setFormReadOnly(ro) {
            var $scope = $('#pkWindow');
            $scope.find('input, select, textarea, button.pkg-remove, .pk-drag-handle').not('#f-confirm-password, #pkWindowClose, #pkWindowCancel').prop('disabled', ro);
            $('#btn-save-draft, #btn-save-pkg, #btn-add-pkg-row, #btn-add-stock-row, #btn-add-blister').toggle(!ro);
            // 已完成（唯讀檢視）時不可新增／刪除任何容器、泡殼列：移除圖示一律失效
            $scope.toggleClass('pk-ro', !!ro);
        }

        var currentGoodTotal = 0;   // 整張BOM良品總數（扣報廢後）
        var currentPrevSum = 0;     // 本BOM其他批次已包裝檢驗的數量加總
        function currentPrevRemain() { return Math.max(0, currentGoodTotal - currentPrevSum); }

        function renderBatches(list) {
            var $tb = $('#f-batch-table tbody').empty();
            currentPrevSum = 0;
            list.forEach(function (b) {
                currentPrevSum += parseFloat(b.order_qty) || 0;
                $tb.append('<tr><td>' + egFmtDate(b.inspection_date) + '</td><td class="text-right">' + fmtNum(b.order_qty) +
                    '</td><td>' + (b.status === 'closed' ? '已完成' : '暫存中') + '</td></tr>');
            });
            $('#f-batch-wrap').toggle(list.length > 0);
            if (list.length > 0) $('#f-order-bind-wrap').show();
            $('#f-order-qty-good').text(fmtNum(currentGoodTotal));
            $('#f-order-qty-prev').text(fmtNum(currentPrevSum));
            $('#f-order-qty-suggest').text(fmtNum(currentPrevRemain()));
        }

        // 本次檢驗數＋本BOM已包裝 不可大於BOM總良品數
        function checkQtyLimit() {
            var v = parseFloat($('#f-order-qty').val()) || 0;
            var over = currentGoodTotal > 0 && (currentPrevSum + v) > currentGoodTotal;
            $('#f-order-qty').css('border-color', over ? '#DD5138' : '');
            $('#f-order-qty-warn').toggle(over).text(over ? ('超過BOM總良品數：本次 ' + v + ' ＋ 已包裝 ' + currentPrevSum + ' ＞ ' + currentGoodTotal + '，本次最多只能填 ' + currentPrevRemain()) : '');
            return !over;
        }
        $(document).on('input change', '#f-order-qty', checkQtyLimit);

        function renderOrderBind(rows) {
            var $tb = $('#f-order-bind-table tbody').empty();
            if (!rows.length) {
                $('#f-order-bind-wrap').hide();
                return;
            }
            $('#f-order-bind-wrap').show();
            rows.forEach(function (o) {
                $tb.append('<tr><td>' + (o.Order_oo || o.Order_id) + '</td><td>' + (o.C_order || '') + '</td><td>' +
                    (o.Client_name || '') + '</td><td>' + (o.Delivery_date || '') + '</td><td class="text-right">' +
                    fmtNum(o.order_qty) + '</td><td class="text-right">' + fmtNum(o.allocated_qty) + '</td></tr>');
            });
        }

        function renderStatusBadges() {
            var html = '';
            if (currentIsClosed) html += '<span class="pk-status-badge pk-badge-closed"><i class="fa fa-lock"></i> 已結案鎖定';
            else if (currentPkgId) html += '<span class="pk-status-badge pk-badge-open"><i class="fa fa-clock-o"></i> 暫存中，尚未完成';
            if (html) html += '</span>';
            if (currentMode === 'backfill') html += '<span class="pk-status-badge pk-badge-backfill"><i class="fa fa-history"></i> 補登模式</span>';
            $('#f-status-badges').html(html);
        }

        function loadPackerOptions() {
            var $sel = $('#f-packer-select');
            if (!PK_CAN_BACKFILL_PACKER) {
                $('#f-packer-wrap').hide();
                return;
            }
            $('#f-packer-wrap').show();
            if ($sel.data('loaded')) return;
            $.post(API, { action: 'people_list' }, function (res) {
                var rows = (res && res.success) ? res.data : [];
                var h = '<option value="">（本人）</option>';
                rows.forEach(function (u) {
                    h += '<option value="' + u.id + '">' + (u.dept_name ? (u.dept_name + ' ') : '') +
                        (u.position_name ? (u.position_name + ' ') : '') + u.name + '</option>';
                });
                $sel.html(h).data('loaded', 1);
            }, 'json');
        }

        // 檢驗人員：一般填寫與補登皆可挑選，候選名單依「包裝製程設定」內設定的部門範圍
        // （與包裝人員共用同一份範圍，本人不受此限制），全體登入者皆可用，不像包裝人員限補登權限
        function loadInspectorOptions(cb) {
            var $sel = $('#f-inspector-select');
            if ($sel.data('loaded')) { if (cb) cb(); return; }
            $.post(API, { action: 'people_list' }, function (res) {
                var rows = (res && res.success) ? res.data : [];
                var h = '<option value="' + PK_CUR_UID + '">（本人）' + (PK_CUR_UNAME ? ' ' + pkEsc(PK_CUR_UNAME) : '') + '</option>';
                rows.forEach(function (u) {
                    if (parseInt(u.id, 10) === PK_CUR_UID) return; // 本人已是預設選項，不重複列出
                    h += '<option value="' + u.id + '">' + (u.dept_name ? (pkEsc(u.dept_name) + ' ') : '') +
                        (u.position_name ? (pkEsc(u.position_name) + ' ') : '') + pkEsc(u.name) + '</option>';
                });
                $sel.html(h).data('loaded', 1);
                if (cb) cb();
            }, 'json');
        }

        // 補登預設檢驗人員（管理員設定），null=尚未查詢過，false=已查過但未設定，物件=已設定
        var PK_DEFAULT_INSPECTOR = null;
        function loadDefaultInspectorSetting(cb) {
            if (PK_DEFAULT_INSPECTOR !== null) { cb(PK_DEFAULT_INSPECTOR); return; }
            $.post(API, { action: 'get_default_inspector_setting' }, function (res) {
                PK_DEFAULT_INSPECTOR = (res && res.success && res.id) ? { id: res.id, name: res.name || '' } : false;
                cb(PK_DEFAULT_INSPECTOR);
            }, 'json');
        }

        // 檢驗人員下拉的預設值：一般填寫與補登都優先帶入管理員設定的「預設檢驗人員」（使用者可在
        // 表單上改選其他人）；沒有設定值時，一般填寫退回本人，補登**嚴禁自動變成正在操作補登的人**
        // （使用者明確要求，補登多半是管理員代填、不代表他就是當時實際檢驗的人），改留空白
        // （doSave 存檔前會擋下要求先選一次）
        function applyInspectorDefault(isBackfillMode) {
            var $sel = $('#f-inspector-select');
            loadDefaultInspectorSetting(function (def) {
                if (def && def.id) {
                    var val = String(def.id);
                    if (!$sel.find('option[value="' + val + '"]').length) {
                        $sel.prepend('<option value="' + val + '">' + pkEsc(def.name || ('#' + val)) + '</option>');
                    }
                    $sel.val(val);
                    return;
                }
                if (!isBackfillMode) { $sel.val(String(PK_CUR_UID)); return; }
                if (!$sel.find('option[value=""]').length) {
                    $sel.prepend('<option value="">－請選擇檢驗人員－</option>');
                }
                $sel.val('');
            });
        }

        // 把檢驗人員下拉設定成「這筆既有紀錄目前存的是誰」，查不到候選清單內時另外插入一個
        // 對應既有快照姓名的選項（畫面上仍看得到目前實際存的是誰，不會被誤導成已經改選了本人）
        function setInspectorSelectFor(rec, isBackfillMode) {
            loadInspectorOptions(function () {
                var $sel = $('#f-inspector-select');
                var hasId = rec && rec.inspector_id != null && rec.inspector_id !== '';
                if (hasId) {
                    var val = String(rec.inspector_id);
                    if (!$sel.find('option[value="' + val + '"]').length) {
                        $sel.prepend('<option value="' + val + '">' + pkEsc(rec.inspector || ('#' + val)) + '</option>');
                    }
                    $sel.val(val);
                    return;
                }
                // 舊資料沒有記錄 id、只有檢驗人員的文字快照：加一個「沿用既有」選項並選中它，
                // 不強制改成目前登入者（鐵律8：沒有明確指定就不要動既有紀錄）
                if (rec && rec.inspector) {
                    if (!$sel.find('option[value=""]').length) {
                        $sel.prepend('<option value="">（沿用既有紀錄：' + pkEsc(rec.inspector) + '）</option>');
                    } else {
                        $sel.find('option[value=""]').text('（沿用既有紀錄：' + rec.inspector + '）');
                    }
                    $sel.val('');
                    return;
                }
                // 完全沒有既有快照（少見）：套用與開新視窗相同的預設規則
                applyInspectorDefault(isBackfillMode);
            });
        }

        // 把既有紀錄（暫存續編／補登草稿續編／已結案解鎖修改／檢視）填回表單
        function fillFromRecord(rec, isClosedEdit) {
            currentPkgId = rec.packing_inspection_id;
            currentIsClosed = (rec.status === 'closed');

            // 檢驗人員：不論這筆是不是補登建立，一律依既有紀錄回填目前選的是誰；完全沒有既有快照時
            // 才會用到的保底預設，要看這筆紀錄本來是不是補登建立的（is_backfill），不是看目前開啟模式
            setInspectorSelectFor(rec, !!(rec.is_backfill * 1));

            // 這筆既有紀錄本來就是補登建立的（is_backfill=1）：不論這次是用「點列」（mode=normal）
            // 或「已結案解鎖修改」開啟，只要目前使用者有補登權限，一律把補登欄位（補登日期／包裝人員）
            // 秀出來並帶入既有值，讓管理員可以繼續調整——否則暫存後再打開會完全看不到這兩個欄位，
            // 而且下面存檔若沒有補上 is_backfill=1，後端會把 packer 覆寫成目前操作者、把補登人員資訊洗掉。
            currentIsBackfillRecord = !!(rec.is_backfill * 1) && PK_CAN_BACKFILL;
            if (currentIsBackfillRecord) {
                $('#f-backfill-fields').show();
                $('#f-record-date').val(rec.inspection_date || todayStr()).attr('max', todayStr());
                if (PK_CAN_BACKFILL_PACKER) {
                    loadPackerOptions();
                    var packerId = rec.packer_id;
                    var waitPacker = setInterval(function () {
                        var $sel = $('#f-packer-select');
                        if (!$sel.data('loaded')) return;
                        clearInterval(waitPacker);
                        $sel.val(packerId || '');
                    }, 80);
                }
            }

            if (rec.order_qty != null) $('#f-order-qty').val(rec.order_qty);
            if (rec.bom_total_qty != null) currentBomTotalQty = parseFloat(rec.bom_total_qty);
            // 既有紀錄的判定結果就照當時存的值勾選（不管當初是自動還是手動判定的），
            // 讓填表人看得到目前狀態、要改再改；不預先猜是自動還手動
            $('input[name="pkg-judgement"][value="' + (rec.judgement || '') + '"]').prop('checked', true);
            var pd = {};
            try { pd = rec.packaging_data ? JSON.parse(rec.packaging_data) : {}; } catch (e) { pd = {}; }

            $('#pkg-appearance-tbody tr[data-pkg-id]').each(function () {
                var $tr = $(this);
                var id = $tr.data('pkg-id');
                var a = pd.appearance ? pd.appearance[id] : null;
                if (!a) return;
                $tr.find('.pkg-ng-qty').val(a.ng_qty || '');
                (a.disposition || []).forEach(function (v) {
                    $tr.find('input[type=checkbox][value="' + v + '"]').prop('checked', true).closest('label').addClass('active');
                });
                if (a.other_text) $tr.find('.pkg-other-input').val(a.other_text).show();
            });
            (pd.rust || []).forEach(function (v) { $('.pkg-rust[value="' + v + '"]').prop('checked', true); });
            if (pd.rust_other) $('.pkg-rust-other').val(pd.rust_other).show();
            (pd.collision || []).forEach(function (v) { $('.pkg-collision[value="' + v + '"]').prop('checked', true); });
            if (pd.collision_other) $('.pkg-collision-other').val(pd.collision_other).show();
            $('#pkg-blister-rows').empty();
            if (pd.blister && pd.blister.length) pd.blister.forEach(function (x) { addBlisterRow(x.a, x.b); });
            else if (pd.collision_detail_1 || pd.collision_detail_2) addBlisterRow(pd.collision_detail_1, pd.collision_detail_2);
            $('#pkg-return-jig').val(pd.return_jig || '');
            $('#pkg-return-sample').val(pd.return_sample || '');
            $('#pkg-return-fixture').val(pd.return_fixture || '');
            $('#pkg-ng-return-material').val(pd.ng_return_material || '');
            $('#pkg-ng-process-defect').val(pd.ng_process_defect || '');
            $('#pkg-shipment-desc').val(pd.shipment_desc || '');

            $('#pkg-rows-container').empty();
            if (pd.rows && pd.rows.length) pd.rows.forEach(function (row) { addPkgRow(row); });
            else addPkgRow();
            $('#pkg-stock-rows').empty();
            if (pd.stock_rows && pd.stock_rows.length) pd.stock_rows.forEach(function (row) { addPkgRow(row, { stock: true }); });
            checkStockQty();

            var shipNow = parseFloat(rec.ship_now_qty) || 0;
            $('#pkg-direct-ship').prop('checked', !!(rec.is_full_shipment * 1)).trigger('change');
            $('#pkg-ship-now-qty').val(shipNow || '');
            if (rec.storage_method) $('input[name="pkg-storage-method"][value="' + rec.storage_method + '"]').prop('checked', true);
            $('#pkg-pallet-qty').val(rec.pallet_qty || '');
            $('#pkg-actual-qty').val(rec.warehouse_qty != null ? rec.warehouse_qty : '');
            $('#pkg-remark').val(rec.remark || '');

            if (isClosedEdit) {
                $('#f-unlock-fields').show();
            }
            calcActualQty();
            checkContainerQty();
            renderStatusBadges();
        }

        function renderSourceBadge() {
            var badge = '', actions = '';
            if (currentSource === 'custom') {
                badge = '<span class="label label-success">本料號專用</span>';
                actions = '<button type="button" class="btn btn-xs btn-default" id="btn-edit-custom"><i class="fa fa-pencil"></i> 編輯專用項目</button> ' +
                          '<button type="button" class="btn btn-xs btn-link text-danger" id="btn-revert-custom">還原為預設</button>';
            } else if (currentSource === 'template') {
                badge = '<span class="label label-default">預設模板</span>';
                actions = '<button type="button" class="btn btn-xs btn-warning" id="btn-copy-custom"><i class="fa fa-copy"></i> 複製成此料號專用</button>';
            } else {
                badge = '<span class="label label-warning">尚無項目</span>';
                actions = '<button type="button" class="btn btn-xs btn-primary" id="btn-open-template2"><i class="fa fa-list-alt"></i> 去設定預設模板</button>';
            }
            if (!currentDId && currentSource === 'template') {
                actions = '<span class="text-muted small">此 BOM 無對應料號，無法建立專用</span>';
            }
            $('#pk-src-badge').html(badge);
            $('#pk-appearance-actions').html(actions);
        }

        function renderAppearance() {
            var $tbody = $('#pkg-appearance-tbody').empty();
            if (currentItems.length === 0) {
                $tbody.html('<tr><td colspan="4" class="text-center text-muted">無檢驗項目</td></tr>');
                return;
            }
            currentItems.forEach(function (item) {
                var disp = ['無', '已處理', '其他'];
                var dispHtml = '<div class="btn-group" data-toggle="buttons">';
                disp.forEach(function (d) {
                    dispHtml += '<label class="btn btn-default btn-xs"><input type="checkbox" value="' + d + '"> ' + d + '</label>';
                });
                dispHtml += '</div><input type="text" class="form-control input-sm pkg-other-input" placeholder="說明" style="display:none;margin-top:5px;">';
                $tbody.append(
                    '<tr data-pkg-id="' + item.item_id + '">' +
                    '<td>' + item.item_name + '</td>' +
                    '<td>' + (item.standard_text || '目視') + '</td>' +
                    '<td><input type="number" class="form-control input-sm pkg-ng-qty" style="width:80px;" placeholder="0" min="0"></td>' +
                    '<td>' + dispHtml + '</td>' +
                    '</tr>'
                );
            });
        }

        function calcActualQty() {
            var orderQty = parseFloat($('#f-order-qty').val()) || 0;
            var totalNg = 0;
            $('.pkg-ng-qty').each(function () { totalNg += (parseFloat($(this).val()) || 0); });
            var okQty = orderQty - totalNg;
            var isFull = $('#pkg-direct-ship').is(':checked');
            var shipNow = isFull ? (parseFloat($('#pkg-ship-now-qty').val()) || 0) : 0;
            var warehouseQty;
            if (isFull) {
                warehouseQty = Math.max(0, okQty - shipNow);
                $('#pkg-actual-qty').val(warehouseQty);
                var needStorage = warehouseQty > 0;
                $('#f-storage-wrap').toggle(needStorage);
                $('#f-storage-required').toggle(needStorage);
            } else {
                warehouseQty = parseFloat($('#pkg-actual-qty').val());
                if (isNaN(warehouseQty)) { warehouseQty = okQty; $('#pkg-actual-qty').val(warehouseQty); }
                $('#f-storage-wrap').show();
                $('#f-storage-required').hide();
            }
            if (PK_LOCK_ACTUAL !== null) {
                warehouseQty = PK_LOCK_ACTUAL;
                $('#pkg-actual-qty').val(PK_LOCK_ACTUAL).prop('readonly', true);
            }
            var totalNow = shipNow + (parseFloat(warehouseQty) || 0);
            $('#pkg-total-now').text(totalNow);
            var hint = '';
            if (totalNow !== okQty) hint = '（與 BOM總數-NG=' + okQty + ' 不同，請確認是否為分批中的一部分）';
            $('#pkg-total-now-hint').text(hint);
            $('#pkg-appearance-tfoot').html(
                '<tr><td colspan="4" class="text-right" style="font-size:1.05em;">' +
                'BOM總數: <span class="text-primary">' + orderQty + '</span> - ' +
                'NG總數: <span class="text-danger">' + totalNg + '</span> = ' +
                '<span class="text-success">小計(OK): ' + okQty + '</span></td></tr>'
            );
            updateJudgeHint(okQty);
            checkNgBreakdown(totalNg);
        }

        // 來料不良退回數＋加工不良數 不得大於 NG總數（即時檢查，存檔前再擋一次＝鐵律8）。
        // NG總數＝原始BOM總數與良品數（已扣除先前確認報廐量）之間的差額（這批本來就已知的NG／報廐），
        // 加上這次外觀檢驗新發現的異常數量——與後端 save_result 同一套公式（使用者拍板）。
        function ngBreakdownSum() {
            return (parseFloat($('#pkg-ng-return-material').val()) || 0) + (parseFloat($('#pkg-ng-process-defect').val()) || 0);
        }
        function realNgTotal(appearanceNg) {
            if (appearanceNg == null) {
                appearanceNg = 0;
                $('.pkg-ng-qty').each(function () { appearanceNg += (parseFloat($(this).val()) || 0); });
            }
            var bomTotal = currentBomTotalQty;
            var orderQty = parseFloat($('#f-order-qty').val()) || 0;
            var preKnownNg = (bomTotal != null) ? Math.max(0, bomTotal - currentGoodTotal) : 0;
            return { total: preKnownNg + appearanceNg, preKnownNg: preKnownNg, appearanceNg: appearanceNg, bomTotal: bomTotal, orderQty: orderQty };
        }
        function checkNgBreakdown(appearanceNg) {
            var ng = realNgTotal(appearanceNg);
            var sum = ngBreakdownSum();
            var $hint = $('#pkg-ng-breakdown-hint');
            var $m = $('#pkg-ng-return-material'), $p = $('#pkg-ng-process-defect');
            // preKnownNg>0 才附上組成明細（原總數 vs 良品數的差額不是使用者當下看得到的數字，容易誤解成 0）；
            // preKnownNg=0 時 NG總數就等於外觀檢驗表已經印出來的異常數量，不必重複解釋
            var detail = ng.preKnownNg > 0
                ? '（原總數' + ng.bomTotal + ' - 良品數' + ng.orderQty + ' = ' + ng.preKnownNg + '　+　外觀檢驗異常' + ng.appearanceNg + '）'
                : '';
            if (sum > ng.total) {
                $hint.text('來料不良退回數 + 加工不良數 = ' + sum + '，不可大於 NG總數(' + ng.total + ')' + detail).addClass('text-danger');
                $m.add($p).addClass('has-error-border');
                return false;
            }
            $hint.text(sum > 0 ? ('NG總數：' + ng.total + detail) : detail).removeClass('text-danger');
            $m.add($p).removeClass('has-error-border');
            return true;
        }
        $(document).on('input', '#pkg-ng-return-material, #pkg-ng-process-defect', function () { checkNgBreakdown(); });

        // 判定結果自動判定的即時提示：跟著「良品數」「BOM總數」變動更新，讓填表人知道沒手動勾選時會存成什麼
        function updateJudgeHint(okQty) {
            var manual = $('input[name="pkg-judgement"]:checked').val();
            if (manual) { $('#pkg-judge-hint').text(''); return; }
            var bomTotal = currentBomTotalQty;
            if (bomTotal !== null && okQty === bomTotal) {
                $('#pkg-judge-hint').html('目前未勾選，良品數 ' + okQty + ' ＝ BOM總數 ' + bomTotal + '，存檔時將自動判定為<span class="pk-judge-pass">合格</span>。');
            } else {
                $('#pkg-judge-hint').html('目前未勾選，良品數 ' + okQty + (bomTotal !== null ? '　BOM總數 ' + bomTotal : '') + '，存檔時將自動列為<span class="pk-judge-pending">待判定</span>，請確認後手動選擇判定結果。');
            }
        }
        $(document).on('change', 'input[name="pkg-judgement"]', function () {
            updateJudgeHint((parseFloat($('#f-order-qty').val()) || 0) - (function () {
                var n = 0; $('.pkg-ng-qty').each(function () { n += (parseFloat($(this).val()) || 0); }); return n;
            })());
        });

        $(document).on('input', '.pkg-ng-qty', function () {
            if ((parseFloat($(this).val()) || 0) > 0) $(this).addClass('ng-value'); else $(this).removeClass('ng-value');
            calcActualQty();
        });
        $('#f-order-qty').on('input', calcActualQty);
        $('#pkg-actual-qty').on('input', calcActualQty);
        $('#pkg-direct-ship').on('change', function () {
            $('#pkg-ship-now-wrap').toggle($(this).is(':checked'));
            if (!$(this).is(':checked')) $('#pkg-ship-now-qty').val('');
            calcActualQty();
        });
        $('#pkg-ship-now-qty').on('input', calcActualQty);

        // "其他" 輸入框顯示 + 無/已處理 互斥
        $(document).on('change', '.pkg-rust, .pkg-collision, #pkg-appearance-tbody input[type="checkbox"]', function () {
            var val = $(this).val();
            var checked = $(this).prop('checked');
            if ($(this).closest('#pkg-appearance-tbody').length > 0 && checked) {
                var $g = $(this).closest('.btn-group');
                if (val === '無') $g.find('input[value="已處理"]').prop('checked', false).parent().removeClass('active');
                else if (val === '已處理') $g.find('input[value="無"]').prop('checked', false).parent().removeClass('active');
            }
            if (val === '其他') {
                var $td = $(this).closest('td');
                var $input = $td.length ? $td.find('.pkg-other-input') : $(this).closest('span').find('.pkg-other-input');
                if (checked) $input.show(); else $input.hide();
            }
        });

        // 泡殼「( ?入 x ?個 )」可增列；有填任何一格就自動勾選泡殼
        function addBlisterRow(a, b) {
            $('#pkg-blister-rows').append('<div class="pkg-blister-row">( <input type="number" min="0" class="form-control input-sm pkg-blister-in pkg-bl-a" value="' + (a == null ? '' : a) + '" data-eg-skip> 入 x ' +
                '<input type="number" min="0" class="form-control input-sm pkg-blister-in pkg-bl-b" value="' + (b == null ? '' : b) + '" data-eg-skip> 個 ) <i class="fa fa-times pkg-remove-bl pkg-remove"></i></div>');
        }
        $('#btn-add-blister').click(function () { addBlisterRow(); $('#pkg-blister-rows .pkg-bl-a').last().focus(); $('.pkg-collision[value="泡殼"]').prop('checked', true); });
        $(document).on('click', '.pkg-remove-bl', function () { $(this).closest('.pkg-blister-row').remove(); });
        $(document).on('input', '.pkg-blister-in', function () {
            if ($(this).val() !== '') $('.pkg-collision[value="泡殼"]').prop('checked', true);
        });
        function collectBlisters() {
            var out = [];
            $('#pkg-blister-rows .pkg-blister-row').each(function () {
                var a = $.trim($(this).find('.pkg-bl-a').val()), b = $.trim($(this).find('.pkg-bl-b').val());
                if (a !== '' || b !== '') out.push({ a: a, b: b });
            });
            return out;
        }

        // 容器列
        // opts.stock＝入庫容器列（寫入 #pkg-stock-rows，來源沒有「客供」）
        function addPkgRow(data, opts) {
            data = data || {};
            opts = opts || {};
            var type = data.type || '';
            var owner = data.owner || (opts.stock ? 'internal' : 'customer');
            // 有填「?號」的容器不可能是客供，舊資料或預設帶出時一律改成超正
            if (owner === 'customer' && String(data.no == null ? '' : data.no).trim() !== '') owner = 'internal';
            if (opts.stock && owner === 'customer') owner = 'internal';
            var qty = data.qty || '';
            var cno = String(data.no == null ? '' : data.no).replace(/"/g, '&quot;');
            var known = ['鐵桶', '塑膠桶', '紙箱', '蝴蝶籠', '鐵架', '木箱'];
            var isOther = (type !== '' && known.indexOf(type) === -1);
            var name = 'owner_' + Math.floor(performance.now() * 1000);
            var html = '<div class="pkg-row form-inline">' +
                '<label>容器:</label> ' +
                '<select class="form-control input-sm pkg-type">' +
                known.map(function (k) { return '<option value="' + k + '" ' + (type === k ? 'selected' : '') + '>' + k + '</option>'; }).join('') +
                '<option value="其他" ' + (isOther ? 'selected' : '') + '>其他</option>' +
                '</select> ' +
                (isOther ? '<input type="text" class="form-control input-sm pkg-type-other" value="' + type + '" placeholder="輸入容器名稱"> ' : '') +
                '<label style="margin-left:10px;">來源:</label> ' +
                (opts.stock ? '' : '<label class="radio-inline"><input type="radio" name="' + name + '" value="customer" ' + (owner === 'customer' ? 'checked' : '') + '> 客供</label> ') +
                '<label class="radio-inline"><input type="radio" name="' + name + '" value="internal" ' + (owner === 'internal' ? 'checked' : '') + '> 超正</label> ' +
                '<label class="radio-inline"><input type="radio" name="' + name + '" value="noprint" ' + (owner === 'noprint' ? 'checked' : '') + '> 無印刷</label> ' +
                '<label class="radio-inline"><input type="radio" name="' + name + '" value="recycle" ' + (owner === 'recycle' ? 'checked' : '') + '> 回收紙箱</label> ' +
                '<input type="text" class="form-control input-sm pkg-no" value="' + cno + '" maxlength="10" placeholder="?"> 號 ' +
                '<label style="margin-left:10px;">數量:<span class="text-danger">*</span></label> ' +
                '<input type="number" class="form-control input-sm pkg-qty" value="' + qty + '" style="width:80px;"> ' +
                '<i class="fa fa-times pkg-remove"></i>' +
                '</div>';
            var $tgt = $(opts.stock ? '#pkg-stock-rows' : '#pkg-rows-container');
            $tgt.append(html);
            pkgSyncOwner($tgt.children('.pkg-row').last());
        }
        // 容器是「紙箱」且來源不是「回收紙箱」→ ? 號必填
        function pkgNoMissing($row) {
            if ($row.find('.pkg-type').val() !== '紙箱') return false;
            if ($row.find('input[type=radio]:checked').val() === 'recycle') return false;
            return $.trim($row.find('.pkg-no').val() || '') === '';
        }
        var PKG_NO_MSG = '紙箱的 ? 號為必填（客供不可填 ? 號，請改選超正／無印刷，或選「回收紙箱」）';
        function pkgMarkNo($row) {
            if (currentMode !== 'view') $row.find('.pkg-no').toggleClass('has-error-border', pkgNoMissing($row));
        }
        $(document).on('change', '.pkg-row .pkg-type, .pkg-row input[type=radio]', function () { var $r = $(this).closest('.pkg-row'); pkgMarkNo($r); checkContainerQty(); checkStockQty(); });
        // 「?號」有填 → 來源不可為客供（停用客供選項；原本選客供則自動改成超正）
        function pkgSyncOwner($row) {
            var has = $.trim($row.find('.pkg-no').val() || '') !== '';
            var $cus = $row.find('input[type=radio][value="customer"]');
            if (!$cus.length) return;
            if (has && $cus.is(':checked')) $row.find('input[type=radio][value="internal"]').prop('checked', true);
            $cus.prop('disabled', has).closest('label').css('opacity', has ? 0.45 : 1).attr('title', has ? '有填 ? 號的容器來源不可為客供' : '');
        }
        $(document).on('input', '.pkg-no', function () { var $r = $(this).closest('.pkg-row'); pkgSyncOwner($r); pkgMarkNo($r); checkContainerQty(); checkStockQty(); });
        $('#btn-add-stock-row').click(function () { addPkgRow({}, { stock: true }); checkStockQty(); });
        // 入庫容器：列若存在，數量必填（即時標紅；結案當下才擋）
        function checkStockQty() {
            var ok = true, noBad = false;
            $('#pkg-stock-rows .pkg-row').each(function () {
                var $q = $(this).find('.pkg-qty');
                var valid = ($q.val() !== '' && parseFloat($q.val()) > 0);
                if (currentMode !== 'view') $q.toggleClass('has-error-border', !valid);
                if (!valid) ok = false;
                if (pkgNoMissing($(this))) noBad = true;
                pkgMarkNo($(this));
            });
            $('#pkg-stock-hint').text(currentMode === 'view' ? '' : (!ok ? '入庫容器的數量為必填，請填寫或移除該列' : (noBad ? PKG_NO_MSG : '')));
            return ok && !noBad;
        }
        $('#btn-add-pkg-row').click(function () { addPkgRow(); checkContainerQty(); });
        $(document).on('click', '.pkg-remove', function () { if (currentMode === 'view') return; $(this).closest('.pkg-row').remove(); checkContainerQty(); checkStockQty(); });
        $(document).on('input', '.pkg-qty', function () { calcActualQty(); checkContainerQty(); checkStockQty(); });
        $(document).on('change', '.pkg-type', function () {
            if ($(this).val() === '其他') {
                if ($(this).next('.pkg-type-other').length === 0)
                    $('<input type="text" class="form-control input-sm pkg-type-other" placeholder="輸入容器名稱">').insertAfter($(this));
            } else {
                $(this).next('.pkg-type-other').remove();
            }
        });

        // 容器數量為必填（結案前一定要填，使用者回報「數量沒填不可結案」）：即時偵測並標紅，
        // 與 checkNgBreakdown() 同一套模式（ai-rules/08 第零節：錯誤即時偵測並顯示原因）。
        // 暫存不受此限制，只有完成包裝（結案）當下才擋（見 doSave 的 complete 分支）。
        function checkContainerQty() {
            var $rows = $('#pkg-rows-container .pkg-row');
            var ok = true, noBad = false;
            $rows.each(function () {
                var $qty = $(this).find('.pkg-qty');
                var valid = ($qty.val() !== '' && $qty.val() !== null && parseFloat($qty.val()) > 0);
                // 純檢視模式（唯讀，已結案的舊紀錄可能是這條規則上線前存的）不標紅，只當作提示邏輯的
                // 判斷依據仍照算，但不干擾檢視畫面觀感
                if (currentMode !== 'view') $qty.toggleClass('has-error-border', !valid);
                if (!valid) ok = false;
                if (pkgNoMissing($(this))) noBad = true;
                pkgMarkNo($(this));
            });
            var $hint = $('#pkg-container-hint');
            if (currentMode === 'view') { $hint.text(''); return ok && !noBad; }
            if (!$rows.length) { $hint.text('請至少新增一筆容器並填寫數量'); return false; }
            if (!ok) { $hint.text('容器的數量為必填，請填寫每一筆容器的數量'); return false; }
            if (noBad) { $hint.text(PKG_NO_MSG); return false; }
            $hint.text('');
            return true;
        }

        // ---------- 視窗顯示/移動 ----------
        function showWindow() {
            $('#pk-window-overlay').show();
            $('#pkWindow').css('display', 'flex');
        }
        function hideWindow() {
            $('#pkWindow').hide();
            $('#pk-window-overlay').hide();
        }
        $('#pkWindowClose, #pkWindowCancel').click(hideWindow);
        $('#pk-window-overlay').click(hideWindow);
        // 使視窗可拖曳移動：站內網路連不到 jQuery UI 的 CDN，改走站上既有的原生拖曳寫法
        // （與 views/Sales/_gear_tool_ui.php 的 initDrag() 同一套做法）
        (function () {
            var win = document.getElementById('pkWindow');
            var hdr = document.getElementById('pkWindowHeader');
            if (!win || !hdr) return;
            var startX, startY, startL, startT;
            hdr.addEventListener('mousedown', function (e) {
                if (e.target.closest && e.target.closest('.close')) return;
                startX = e.clientX; startY = e.clientY;
                startL = parseInt(win.style.left) || win.getBoundingClientRect().left;
                startT = parseInt(win.style.top) || win.getBoundingClientRect().top;
                win.style.transform = 'none';
                win.style.left = startL + 'px';
                win.style.top = startT + 'px';
                document.addEventListener('mousemove', onDrag);
                document.addEventListener('mouseup', onDrop);
                e.preventDefault();
            });
            function onDrag(e) {
                win.style.left = (startL + e.clientX - startX) + 'px';
                win.style.top = (startT + e.clientY - startY) + 'px';
            }
            function onDrop() {
                document.removeEventListener('mousemove', onDrag);
                document.removeEventListener('mouseup', onDrop);
            }
        })();

        // ---------- 點選料號開圖面查閱（可移動與縮小的獨立瀏覽器視窗，方便比對圖面與產品）----------
        // 走既有頁面（part_viewer.php）同一套開法（與 views/QC/inspection_entry_v2.php 一致），本身就是
        // 原生瀏覽器視窗，天生可移動可縮放，不必另刻一份可拖曳的內嵌跳窗。
        // only_drawing=1：包裝頁面只需要比對圖面，使用者要求只看得到「BOM 圖檔」，
        // ERP/資材報告與料號附件（含報價等其他資訊）一律不顯示（part_viewer.php 端同時前後端一併把關）。
        $('#f-part').on('click', function () {
            if (!currentRow) return;
            var partText = (currentRow.part_no || '').trim();
            if (!partText && !currentDId) return;
            var url = '../pm/part_viewer.php?only_drawing=1';
            url += currentDId ? ('&pk=' + encodeURIComponent(currentDId)) : ('&d_id=' + encodeURIComponent(partText));
            if (currentRow.bom) url += '&bom=' + encodeURIComponent(currentRow.bom);
            var w = screen.availWidth, h = screen.availHeight;
            var pw = Math.min(1400, Math.round(w * 0.85)), ph = Math.min(900, Math.round(h * 0.88));
            window.open(url, 'pk_drawing_' + (currentDId || partText),
                'width=' + pw + ',height=' + ph + ',left=' + Math.round((w - pw) / 2) + ',top=' + Math.round((h - ph) / 2) + ',resizable=yes,scrollbars=yes');
        });

        // ---------- 儲存 ----------
        function doSave(complete) {
            if (PK_READONLY) { alert('你的角色為唯讀，無法儲存'); return; }
            if (!currentRow) return;

            // 外觀資料
            var appearance = {};
            var totalNg = 0;
            $('#pkg-appearance-tbody tr[data-pkg-id]').each(function () {
                var id = $(this).data('pkg-id');
                var ngQty = $(this).find('.pkg-ng-qty').val();
                totalNg += (parseFloat(ngQty) || 0);
                var disp = [];
                $(this).find('input[type="checkbox"]:checked').each(function () { disp.push($(this).val()); });
                appearance[id] = {
                    ng_qty: ngQty,
                    disposition: disp,
                    other_text: $(this).find('.pkg-other-input').val(),
                    tool: $(this).find('td:eq(1)').text()
                };
            });

            var rows = [];
            $('#pkg-rows-container .pkg-row').each(function () {
                var type = $(this).find('.pkg-type').val();
                if (type === '其他') type = $(this).find('.pkg-type-other').val();
                var owner = $(this).find('input[type=radio]:checked').val();
                var qty = $(this).find('.pkg-qty').val();
                var no = $.trim($(this).find('.pkg-no').val() || '');
                if (type && qty) rows.push({ type: type, owner: owner, qty: qty, no: no });
            });

            var stockRows = [];
            $('#pkg-stock-rows .pkg-row').each(function () {
                var type = $(this).find('.pkg-type').val();
                if (type === '其他') type = $(this).find('.pkg-type-other').val();
                var qty = $(this).find('.pkg-qty').val();
                if (type && qty) stockRows.push({ type: type, owner: $(this).find('input[type=radio]:checked').val() || 'internal', qty: qty, no: $.trim($(this).find('.pkg-no').val() || '') });
            });

            var rust = []; $('.pkg-rust:checked').each(function () { rust.push($(this).val()); });
            var collision = []; $('.pkg-collision:checked').each(function () { collision.push($(this).val()); });

            var isFullShip = $('#pkg-direct-ship').is(':checked');
            var shipNowQty = isFullShip ? (parseInt($('#pkg-ship-now-qty').val(), 10) || 0) : 0;
            var okQty = (parseFloat($('#f-order-qty').val()) || 0) - totalNg;
            var storageMethod = $('input[name="pkg-storage-method"]:checked').val();
            var warehouseQty = parseFloat($('#pkg-actual-qty').val());
            if (isNaN(warehouseQty)) warehouseQty = 0;

            // 前端先擋一次（後端 save_result 同規則再擋一次＝鐵律8）
            // 容器數量必填只在「完成包裝」（結案）當下擋，暫存不受限制
            if (complete && !checkStockQty()) {
                alert($('#pkg-stock-hint').text() || '入庫容器資料不完整');
                var $bq = $('#pkg-stock-rows .pkg-qty.has-error-border').first(); if ($bq.length) $bq.focus();
                return;
            }
            if (complete && !checkContainerQty()) {
                alert($('#pkg-container-hint').text() || '容器的數量為必填，請填寫後再完成包裝');
                var $badQty = $('#pkg-rows-container .pkg-qty.has-error-border').first();
                if ($badQty.length) $badQty.focus(); else $('#btn-add-pkg-row').focus();
                return;
            }
            if (isFullShip) {
                if (!shipNowQty || shipNowQty <= 0) { alert('請輸入本次出貨數量'); $('#pkg-ship-now-qty').focus(); return; }
                if (shipNowQty > okQty) { alert('本次出貨數量不可大於可出/入庫數量(' + okQty + ')'); $('#pkg-ship-now-qty').focus(); return; }
                if (warehouseQty > 0 && !storageMethod) { alert('尚有 ' + warehouseQty + ' 個需要入庫，請選擇成品入庫方式'); return; }
            }
            if (!checkNgBreakdown(totalNg)) { alert('來料不良退回數 + 加工不良數 不可大於 NG總數(' + realNgTotal(totalNg).total + ')'); $('#pkg-ng-return-material').focus(); return; }
            // 正在用補登流程新建，或續編/解鎖修改一筆本來就是補登建立的既有紀錄，兩種情況都要照補登規則存檔
            var isBackfillFlow = (currentMode === 'backfill' || currentIsBackfillRecord);
            if (isBackfillFlow) {
                if (!$('#f-record-date').val()) { alert('請選擇補登日期'); $('#f-record-date').focus(); return; }
                if (!$('#f-inspector-select').val()) { alert('請選擇檢驗人員'); $('#f-inspector-select').focus(); return; }
            }
            if (PK_LOCK_ACTUAL !== null && isFullShip && Math.round(okQty - shipNowQty) !== Math.round(PK_LOCK_ACTUAL)) {
                alert('此紀錄已做過成品入庫，實際入庫數量鎖定為 ' + PK_LOCK_ACTUAL + '。調整本次檢驗數或直接出貨數量後，「檢驗數 − NG − 出貨數」必須仍等於 ' + PK_LOCK_ACTUAL);
                $('#pkg-ship-now-qty').focus();
                return;
            }
            if (currentIsClosed && !$('#f-confirm-password').val()) {
                alert('此紀錄已包裝完成鎖定，請輸入' + (PK_CAN_UNLOCK ? '操作確認' : '你的登入') + '密碼才能存檔');
                $('#f-confirm-password').focus();
                return;
            }

            if (!checkQtyLimit()) {
                alert('本次檢驗數 ＋ 本BOM已包裝檢驗數量 不可大於BOM總良品數（' + currentGoodTotal + '），本次最多只能填 ' + currentPrevRemain());
                $('#f-order-qty').focus();
                return;
            }

            var packagingData = {
                appearance: appearance,
                rows: rows,
                stock_rows: stockRows,
                rust: rust,
                rust_other: $('.pkg-rust-other').val(),
                collision: collision,
                blister: collectBlisters(),
                collision_detail_1: (collectBlisters()[0] || {}).a || '',
                collision_detail_2: (collectBlisters()[0] || {}).b || '',
                collision_other: $('.pkg-collision-other').val(),
                return_jig: $('#pkg-return-jig').val(),
                return_sample: $('#pkg-return-sample').val(),
                return_fixture: $('#pkg-return-fixture').val(),
                ng_return_material: $('#pkg-ng-return-material').val(),
                ng_process_defect: $('#pkg-ng-process-defect').val(),
                shipment_desc: $('#pkg-shipment-desc').val(),
                storage_method: storageMethod,
                pallet_qty: $('#pkg-pallet-qty').val(),
                actual_qty: $('#pkg-actual-qty').val(),
                ship_now_qty: shipNowQty
            };

            var payload = {
                action: 'save_result',
                bom_ing_fid: currentRow.bom_ing_fid,
                packing_inspection_id: currentPkgId || '',
                order_qty: $('#f-order-qty').val(),
                ng_qty: totalNg,
                ship_now_qty: shipNowQty,
                warehouse_qty: warehouseQty,
                is_full_shipment: isFullShip ? 1 : 0,
                storage_method: storageMethod || '',
                pallet_qty: $('#pkg-pallet-qty').val(),
                packaging_data: packagingData,
                remark: $('#pkg-remark').val(),
                complete: complete ? 1 : 0,
                judgement: $('input[name="pkg-judgement"]:checked').val() || '',
                inspector_id: $('#f-inspector-select').val() || ''
            };
            if (isBackfillFlow) {
                payload.is_backfill = 1;
                payload.record_date = $('#f-record-date').val();
                if (PK_CAN_BACKFILL_PACKER) payload.packer_id = $('#f-packer-select').val() || '';
            }
            if (currentIsClosed) payload.confirm_password = $('#f-confirm-password').val();

            var $btns = $('#btn-save-draft, #btn-save-pkg').prop('disabled', true);
            $.post(API, payload, function (res) {
                $btns.prop('disabled', false);
                if (res.success) {
                    hideWindow();
                    if (currentMode === 'editClosed') { loadClosedList(); }
                    else if (complete) {
                        // 完成包裝（結案）後自動跳到已包裝清單
                        loadList();
                        $('#pk-main-tabs li[data-tab="closed"]').trigger('click');
                    }
                    else { loadList(); }
                } else {
                    alert('儲存失敗: ' + res.message);
                }
            }, 'json').fail(function (xhr) {
                $btns.prop('disabled', false);
                alert('連線失敗');
                console.error(xhr.responseText);
            });
        }
        $('#btn-save-pkg').click(function () { doSave(true); });
        $('#btn-save-draft').click(function () { doSave(false); });

        // ---------- 設定 ----------
        $('#btn-setting').click(function () {
            $.post(API, { action: 'list_processes' }, function (res) {
                var $sel = $('#setting-process').empty();
                if ($sel.hasClass('select2-hidden-accessible')) $sel.select2('destroy');
                res.data.forEach(function (p) {
                    $sel.append('<option value="' + p.ProcessNo + '">' + p.ProcessNo + ' - ' + (p.ProcessName || '') + '</option>');
                });
                $.post(API, { action: 'get_packing_setting' }, function (r2) {
                    $sel.val((r2.process_nos || []).map(String));
                    $sel.select2({ dropdownParent: $('#settingModal'), placeholder: '選擇包裝製程...', width: '100%' });
                    if (PK_CAN_SETTING && $('#setting-packer-dept').length) {
                        $.post(API, { action: 'list_departments' }, function (dres) {
                            var $dsel = $('#setting-packer-dept').empty();
                            if ($dsel.hasClass('select2-hidden-accessible')) $dsel.select2('destroy');
                            (dres.data || []).forEach(function (d) {
                                $dsel.append('<option value="' + d.id + '">' + d.name + '</option>');
                            });
                            $.post(API, { action: 'get_packer_dept_setting' }, function (dr2) {
                                $dsel.val((dr2.dept_ids || []).map(String));
                                $dsel.select2({ dropdownParent: $('#settingModal'), placeholder: '不限制（全公司皆可選）', width: '100%' });
                                loadDefaultInspectorPicker(function () {
                                    $('#settingModal').modal('show');
                                });
                            }, 'json');
                        }, 'json');
                    } else {
                        $('#settingModal').modal('show');
                    }
                }, 'json');
            }, 'json');
        });
        $('#btn-save-setting').click(function () {
            var vals = $('#setting-process').val() || [];
            $.post(API, { action: 'save_packing_setting', process_nos: vals }, function (res) {
                if (!res.success) { alert('儲存失敗: ' + res.message); return; }
                if (PK_CAN_SETTING && $('#setting-packer-dept').length) {
                    var deptVals = $('#setting-packer-dept').val() || [];
                    $.post(API, { action: 'save_packer_dept_setting', dept_ids: deptVals }, function (dres) {
                        if (!dres.success) { alert('包裝人員部門設定儲存失敗: ' + dres.message); return; }
                        var defVal = $('#setting-default-inspector').val() || '';
                        $.post(API, { action: 'save_default_inspector_setting', inspector_id: defVal }, function (ires) {
                            if (!ires.success) { alert('補登預設檢驗人員儲存失敗: ' + ires.message); return; }
                            PK_DEFAULT_INSPECTOR = null; // 設定可能已改變，下次補登開視窗時重新查
                            $('#settingModal').modal('hide'); loadList();
                        }, 'json');
                    }, 'json');
                } else {
                    $('#settingModal').modal('hide'); loadList();
                }
            }, 'json');
        });

        // 設定跳窗內「補登預設檢驗人員」下拉：候選名單與 loadInspectorOptions() 共用同一份（部門範圍），
        // 額外補一個「未設定」選項並帶入目前設定值
        function loadDefaultInspectorPicker(cb) {
            var $sel = $('#setting-default-inspector');
            if (!$sel.length) { if (cb) cb(); return; }
            $.post(API, { action: 'people_list' }, function (res) {
                var rows = (res && res.success) ? res.data : [];
                var h = '<option value="">（未設定）</option>';
                rows.forEach(function (u) {
                    h += '<option value="' + u.id + '">' + (u.dept_name ? (pkEsc(u.dept_name) + ' ') : '') +
                        (u.position_name ? (pkEsc(u.position_name) + ' ') : '') + pkEsc(u.name) + '</option>';
                });
                $sel.html(h);
                $.post(API, { action: 'get_default_inspector_setting' }, function (dres) {
                    $sel.val(dres && dres.id ? String(dres.id) : '');
                    if (cb) cb();
                }, 'json');
            }, 'json');
        }

        // ---------- 外觀檢驗項目編輯（模板 / 專用）----------
        function openItemEditor(mode) {
            itemEditMode = mode;
            if (mode === 'template') {
                $('#item-edit-title').text('外觀檢驗預設模板（全系統共用）');
                $('#item-edit-hint').text('此模板會套用到所有未建立專用項目的料號。');
                $.post(API, { action: 'get_template' }, function (res) {
                    renderItemEditorRows(res.items || []);
                    $('#itemEditModal').modal('show');
                }, 'json');
            } else {
                if (!currentDId) { alert('此 BOM 無對應料號，無法建立專用'); return; }
                $('#item-edit-title').text('本料號專用外觀檢驗項目');
                $('#item-edit-hint').text('儲存後此料號將使用專用項目（覆蓋預設模板）。');
                $.post(API, { action: 'get_custom_items', d_id: currentDId }, function (res) {
                    renderItemEditorRows(res.items || []);
                    $('#itemEditModal').modal('show');
                }, 'json');
            }
        }
        function renderItemEditorRows(items) {
            $('#item-edit-tbody').empty();
            if (!items.length) { addItemRow('', ''); return; }
            items.forEach(function (it) { addItemRow(it.item_name || '', it.standard_text || ''); });
        }
        function addItemRow(name, std) {
            var tr = '<tr>' +
                '<td class="text-center item-seq"></td>' +
                '<td><input type="text" class="form-control input-sm it-name" value="' + (name || '').replace(/"/g, '&quot;') + '" placeholder="例如: 外觀/毛邊/標示"></td>' +
                '<td><input type="text" class="form-control input-sm it-std" value="' + (std || '').replace(/"/g, '&quot;') + '" placeholder="例如: 目視"></td>' +
                '<td class="text-center"><i class="fa fa-times text-danger it-del" style="cursor:pointer;"></i></td>' +
                '</tr>';
            $('#item-edit-tbody').append(tr);
            renumberItemRows();
        }
        function renumberItemRows() {
            $('#item-edit-tbody tr').each(function (i) { $(this).find('.item-seq').text(i + 1); });
        }
        $('#btn-item-add-row').click(function () { addItemRow('', ''); });
        $(document).on('click', '.it-del', function () { $(this).closest('tr').remove(); renumberItemRows(); });
        $('#btn-item-save').click(function () {
            var items = [];
            $('#item-edit-tbody tr').each(function () {
                var name = $(this).find('.it-name').val().trim();
                var std = $(this).find('.it-std').val().trim();
                if (name) items.push({ name: name, standard: std });
            });
            var act = (itemEditMode === 'template') ? 'save_template' : 'save_custom_items';
            var data = { action: act, items: items };
            if (itemEditMode === 'custom') data.d_id = currentDId;
            $.post(API, data, function (res) {
                if (res.success) {
                    $('#itemEditModal').modal('hide');
                    if (currentRow) reloadFormItems(); // 視窗開著就刷新外觀項目
                } else { alert('儲存失敗: ' + res.message); }
            }, 'json');
        });

        // 重新載入目前視窗的外觀檢驗項目
        function reloadFormItems() {
            if (!currentRow) return;
            $.post(API, { action: 'get_form', bom: currentRow.bom }, function (res) {
                if (!res.success) return;
                currentItems = res.items || [];
                currentDId = res.d_id || null;
                currentSource = res.source || 'none';
                renderSourceBadge();
                renderAppearance();
                calcActualQty();
            }, 'json');
        }

        // 頁首：管理預設模板
        $('#btn-template').click(function () { openItemEditor('template'); });

        // 視窗內動作按鈕（委派）
        $(document).on('click', '#btn-edit-custom', function () { openItemEditor('custom'); });
        $(document).on('click', '#btn-open-template2', function () { openItemEditor('template'); });
        $(document).on('click', '#btn-copy-custom', function () {
            if (!currentDId) { alert('此 BOM 無對應料號'); return; }
            $.post(API, { action: 'copy_template_to_custom', d_id: currentDId }, function (res) {
                if (res.success) {
                    currentSource = 'custom';
                    openItemEditor('custom'); // 複製後直接開啟編輯
                } else { alert('複製失敗: ' + res.message); }
            }, 'json');
        });
        $(document).on('click', '#btn-revert-custom', function () {
            if (!confirm('確定刪除此料號的專用項目，還原為使用預設模板？')) return;
            $.post(API, { action: 'delete_custom', d_id: currentDId }, function (res) {
                if (res.success) reloadFormItems();
                else alert('還原失敗: ' + res.message);
            }, 'json');
        });

        // ---------- 全頁輸入體驗：Enter 跳下一欄、聚焦自動全選 ----------
        function pkFocusable($scope) {
            return $scope.find('input[type=text], input[type=number], textarea, select')
                .filter(':visible:enabled')
                .filter(function () {
                    return !$(this).attr('readonly') && !$(this).hasClass('select2-search__field');
                });
        }
        // Enter：移到下一個輸入欄位（textarea 不攔截，保留換行）
        $(document).on('keydown', 'input[type=text], input[type=number]', function (e) {
            if (e.key !== 'Enter' && e.keyCode !== 13) return;
            if ($(this).hasClass('select2-search__field')) return;
            e.preventDefault();
            var $scope = $(this).closest('.pk-float-window, .modal-content, form');
            if (!$scope.length) $scope = $(document.body);
            var $f = pkFocusable($scope);
            var idx = $f.index(this);
            if (idx > -1 && idx < $f.length - 1) $f.eq(idx + 1).focus();
            else $(this).blur();
        });
        // 聚焦時若有值自動全選（方便直接取代）
        $(document).on('focus', 'input[type=text], input[type=number]', function () {
            if ($(this).hasClass('select2-search__field')) return;
            var el = this;
            if (el.value !== '') setTimeout(function () { try { el.select(); } catch (err) {} }, 0);
        });

        $('#btn-refresh').click(function () {
            if ($('#pk-main-tabs li[data-tab="closed"]').hasClass('active')) loadClosedList(); else loadList();
        });
        $('#btn-page-help').click(function () { $('#helpUseMask').modal('show'); });

        // ---------- 分頁（待包裝／已結案） ----------
        $('#pk-main-tabs').on('click', 'li', function () {
            var tab = $(this).data('tab');
            $('#pk-main-tabs li').removeClass('active');
            $(this).addClass('active');
            $('#pk-tab-pending').toggle(tab === 'pending');
            $('#pk-tab-closed').toggle(tab === 'closed');
            $('#pk-tab-inbound').toggle(tab === 'inbound');
            if (tab === 'closed') loadClosedList();
            if (tab === 'inbound') loadInbound(1);
        });

        // ---------- 待入庫（唯讀，狀態由庫存管理入庫單連動） ----------
        var INB_TAG = {
            pending: '<span class="label label-warning">待入庫</span>',
            partial: '<span class="label label-info">部分入庫</span>',
            done: '<span class="label label-success">已完成</span>'
        };
        function loadInbound(page) {
            page = page || 1;
            $.post(API, { action: 'list_inbound', page: page, per: 20, kw: $('#inb-f-kw').val(), status: $('#inb-f-st').val() }, function (res) {
                if (!res.success) { $('#inb-list').html('<tr><td colspan="8" class="text-danger">' + pkEsc(res.message || '載入失敗') + '</td></tr>'); return; }
                var c = res.counts || {};
                var pend = (c.pending || 0) + (c.partial || 0);
                $('#tab-inb-count').text(pend || '');
                $('#inb-count').html('共 <strong>' + res.total + '</strong> 筆');
                if (!res.rows.length) { $('#inb-list').html('<tr><td colspan="8" class="text-center text-muted" style="padding:20px;">查無資料</td></tr>'); $('#inb-pager').html(''); return; }
                var h = '';
                res.rows.forEach(function (r) {
                    var rc = (r.receipts || []).map(function (a) { return pkEsc(egFmtDate(a.received_date)) + '　' + pkEsc(a.location_code || '') + ' × ' + a.qty; }).join('<br>');
                    h += '<tr><td>' + egFmtDate(r.inspection_date) + '</td><td><span class="bom-code">' + pkEsc(r.bom) + '</span></td><td>' + pkEsc(r.customer_name || '') + '</td><td>' + pkEsc(r.part_no || '') + '</td>' +
                        '<td class="text-right">' + fmtNum(r.warehouse_qty) + (r.received_qty > 0 && r.remain_qty > 0 ? '<br><small class="text-muted">尚餘 ' + r.remain_qty + '</small>' : '') + '</td>' +
                        '<td>' + pkEsc(r.note || '') + (r.stock_rows && r.stock_rows.length ? '<div style="font-size:12px;color:#7a4a12;">容器：' + r.stock_rows.map(function (x) { return pkEsc((x.type || '') + ' ' + ({ internal: '超正', noprint: '無印刷', recycle: '回收紙箱' }[x.owner] || '') + (x.no ? ' ' + x.no + '號' : '') + ' × ' + x.qty); }).join('；') + '</div>' : '') + '</td><td>' + (INB_TAG[r.st] || '') + '</td><td style="font-size:12px;">' + (rc || '—') + '</td></tr>';
                });
                $('#inb-list').html(h);
                var pages = Math.ceil(res.total / 20), p = '';
                for (var i = 1; pages > 1 && i <= pages; i++) p += '<button class="btn btn-xs ' + (i === page ? 'btn-primary' : 'btn-default') + ' inb-pg" data-p="' + i + '">' + i + '</button> ';
                $('#inb-pager').html(p);
            }, 'json');
        }
        $(document).on('click', '.inb-pg', function () { loadInbound($(this).data('p')); });
        var inbT = null;
        $('#inb-f-kw').on('input', function () { clearTimeout(inbT); inbT = setTimeout(function () { loadInbound(1); }, 350); });
        $('#inb-f-st').on('change', function () { loadInbound(1); });
        setTimeout(function () { $.post(API, { action: 'list_inbound', page: 1, per: 10, status: '' }, function (r) { if (r && r.success) { var c = r.counts || {}; $('#tab-inb-count').text(((c.pending || 0) + (c.partial || 0)) || ''); } }, 'json'); }, 800);

        // ---------- 已包裝清單 ----------
        var clPage = 1;
        var clJudgeFilter = '';   // ''=全部 PASS/FAIL/PENDING＝判定結果快速篩選卡片
        var JUDGE_TAG = {
            PASS: '<span class="pk-judge-tag pk-judge-tag-pass">合格</span>',
            FAIL: '<span class="pk-judge-tag pk-judge-tag-fail">不合格</span>',
            PENDING: '<span class="pk-judge-tag pk-judge-tag-pending">待判定</span>'
        };
        function clDefaultRange() {
            var now = new Date();
            var first = now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0') + '-01';
            $('#cl-f-from').val(first);
            $('#cl-f-to').val(todayStr());
        }
        function loadClosedList(page) {
            clPage = page || 1;
            var params = {
                action: 'list_closed', page: clPage, per: 20,
                kw: $('#cl-f-kw').val(),
                date_from: $('#cl-f-from').val(), date_to: $('#cl-f-to').val(),
                judgement: clJudgeFilter
            };
            $('#cl-list').html('<tr><td colspan="11" class="text-center text-muted">載入中...</td></tr>');
            $.post(API, params, function (res) {
                if (!res.success) { $('#cl-list').html('<tr><td colspan="11" class="text-danger">' + (res.message || '載入失敗') + '</td></tr>'); return; }
                $('#cl-count').html('共 <strong>' + res.total + '</strong> 筆已結案');
                var c = res.counts || {};
                $('#jc-n-all').text(c.ALL || 0);
                $('#jc-n-pass').text(c.PASS || 0);
                $('#jc-n-fail').text(c.FAIL || 0);
                $('#jc-n-pending').text(c.PENDING || 0);
                if (!res.data.length) {
                    $('#cl-list').html('<tr><td colspan="11" class="text-center text-muted" style="padding:20px;">查無資料</td></tr>');
                    $('#cl-pager').html('');
                    return;
                }
                var html = '';
                res.data.forEach(function (r) {
                    var shipTxt = '';
                    if (r.is_full_shipment * 1 === 1) shipTxt = '出' + fmtNum(r.ship_now_qty) + (r.warehouse_qty > 0 ? ' / 入' + fmtNum(r.warehouse_qty) : '（全出貨）');
                    else shipTxt = '入' + fmtNum(r.warehouse_qty);
                    html += '<tr' + ((r.print_cnt * 1) === 0 ? ' class="cl-unprinted" title="尚未列印檢驗表"' : '') + '>' +
                        '<td>' + egFmtDate(r.inspection_date) + '</td>' +
                        '<td><span class="bom-code">' + r.bom + '</span></td>' +
                        '<td>' + (r.part_no || '') + '</td>' +
                        '<td>' + (r.customer_name || '') + '</td>' +
                        '<td class="text-right">' + fmtNum(r.order_qty) + '</td>' +
                        '<td class="text-right">' + (r.ng_qty > 0 ? ('<span class="text-danger">' + fmtNum(r.ng_qty) + '</span>') : '0') + '</td>' +
                        '<td>' + (JUDGE_TAG[r.judgement] || '') + '</td>' +
                        '<td>' + shipTxt + '</td>' +
                        '<td>' + (r.packer || '') + '</td>' +
                        '<td>' + (r.is_backfill * 1 === 1 ? '<span class="label label-warning">補登</span>' : '') + '</td>' +
                        '<td class="text-right">' +
                            '<button class="btn btn-xs btn-default cl-view" data-id="' + r.packing_inspection_id + '" title="檢視"><i class="fa fa-eye"></i></button> ' +
                            '<button class="btn btn-xs btn-default cl-print" data-id="' + r.packing_inspection_id + '" title="列印檢驗表"><i class="fa fa-print"></i></button> ' +
                            ((PK_CAN_UNLOCK || (r.is_mine * 1 === 1 && !PK_READONLY)) ? '<button class="btn btn-xs btn-warning cl-unlock" data-id="' + r.packing_inspection_id + '" title="解鎖修改"><i class="fa fa-unlock"></i></button>' : '') +
                        '</td>' +
                        '</tr>';
                });
                $('#cl-list').html(html);
                var totalPages = Math.ceil(res.total / res.per) || 1;
                var pg = '';
                if (totalPages > 1) {
                    for (var p = 1; p <= totalPages; p++) {
                        pg += '<button class="btn btn-xs ' + (p === clPage ? 'btn-primary' : 'btn-default') + ' cl-page" data-p="' + p + '" style="margin-left:2px;">' + p + '</button>';
                    }
                }
                $('#cl-pager').html(pg);
            }, 'json');
        }
        $(document).on('click', '.cl-page', function () { loadClosedList($(this).data('p')); });
        // 關鍵字改即時查詢（350ms 防抖），不再需要按「查詢」鈕；日期區間一改也直接重新查
        var clKwTimer = null;
        $('#cl-f-kw').on('input', function () {
            clearTimeout(clKwTimer);
            clKwTimer = setTimeout(function () { loadClosedList(1); }, 350);
        });
        $('#cl-f-from, #cl-f-to').on('change', function () { loadClosedList(1); });
        $('#btn-cl-reset').click(function () { $('#cl-f-kw').val(''); clDefaultRange(); loadClosedList(1); });
        $(document).on('click', '.cl-view', function () { openClosedRecord($(this).data('id'), false); });
        $(document).on('click', '.cl-unlock', function () { openClosedRecord($(this).data('id'), true); });
        $(document).on('click', '.pk-judge-card', function () {
            $('.pk-judge-card').removeClass('active');
            $(this).addClass('active');
            clJudgeFilter = $(this).data('judge') || '';
            loadClosedList(1);
        });

        $('#btn-cl-print').click(function () {
            var params = { action: 'list_closed_all', kw: $('#cl-f-kw').val(), date_from: $('#cl-f-from').val(), date_to: $('#cl-f-to').val(), judgement: clJudgeFilter };
            $.post(API, params, function (res) {
                if (!res.success) { alert('取得資料失敗'); return; }
                printClosedList(res.data, params);
            }, 'json');
        });
        function printClosedList(rows, params) {
            var win = window.open('', '_blank');
            var rangeTxt = (params.date_from || '（不限）') + ' ~ ' + (params.date_to || '（不限）');
            var filterTxt = [];
            if (params.kw) filterTxt.push('BOM／料號: ' + params.kw);
            var judgeName = { PASS: '合格', FAIL: '不合格', PENDING: '待判定' };
            if (params.judgement) filterTxt.push('判定: ' + (judgeName[params.judgement] || params.judgement));
            var body = '<h3>已包裝明細</h3><div>期間：' + rangeTxt + (filterTxt.length ? '　篩選：' + filterTxt.join('、') : '') + '　共 ' + rows.length + ' 筆</div>' +
                '<table border="1" cellspacing="0" cellpadding="4" style="border-collapse:collapse;width:100%;font-size:12px;margin-top:8px;">' +
                '<thead><tr style="background:#eee;"><th>結案日期</th><th>BOM</th><th>料號</th><th>客戶</th><th>數量</th><th>NG</th><th>判定</th><th>出貨數</th><th>入庫數</th><th>包裝人員</th><th>備註</th></tr></thead><tbody>';
            rows.forEach(function (r) {
                body += '<tr><td>' + egFmtDate(r.inspection_date) + '</td><td>' + r.bom + '</td><td>' + (r.part_no || '') + '</td><td>' +
                    (r.customer_name || '') + '</td><td>' + fmtNum(r.order_qty) + '</td><td>' + fmtNum(r.ng_qty) + '</td><td>' +
                    (judgeName[r.judgement] || r.judgement || '') + '</td><td>' +
                    fmtNum(r.ship_now_qty) + '</td><td>' + fmtNum(r.warehouse_qty) + '</td><td>' + (r.packer || '') + '</td><td>' + (r.remark || '') + '</td></tr>';
            });
            body += '</tbody></table>';
            win.document.write('<html><head><meta charset="UTF-8"><title>已包裝明細</title></head><body>' + body +
                '<script>window.onload=function(){window.print();};<' + '/script></body></html>');
            win.document.close();
        }

        // ══════════════════════════════════════════════════════════════════
        // ── 已結案檢驗表「正式列印」（2026-09-24 使用者交辦）─────────────────
        //    版面依 ai-rules/16：大標題＝公司全名、表頭＝綁定 AS 文件的 doc_name、
        //    頁碼左下（多頁才印）、AS 編號右下（依這筆紀錄的檢驗日期回推版次）；
        //    簽章依 ai-rules/18：品檢／包裝人員走 eg_stamp.js，日期一律用檢驗日期。
        //    一次列印工作只對應一份文件，可安全用 @page @bottom-right（三之三）。
        // ══════════════════════════════════════════════════════════════════
        var PKI_JUDGE_LABEL = { PASS: '合格', FAIL: '不合格', PENDING: '待判定' };

        function pkiDispDate(v) {
            var d = String(v || '').substr(0, 10);
            if (!/^\d{4}-\d{2}-\d{2}$/.test(d)) return '';
            return (window.egFmtDate ? egFmtDate(d) : d);
        }

        // 品檢／包裝圖章：沒有 user_id（只有舊快照文字）就不畫章，直接印文字，避免印出對不上部門職稱的假章
        function pkiStampHtml(name, dateStr, asof) {
            if (!name) return '';
            if (!asof || (!asof.dept && !asof.position)) return pkEsc(name);
            return EGStamp.stamp(name, dateStr, false, null, asof.dept || '', asof.position || '');
        }

        function pkiCheckMark(checked) { return checked ? '☑' : '☐'; }

        // id 省略＝無作用（本頁列印一律針對已結案的單一筆紀錄呼叫）；onDone＝批次列印排隊用（ai-rules/16 三之五）
        function printPackingInsp(id, onDone) {
            $.post(API, { action: 'get_print_data', id: id }, function (res) {
                if (!res.success) { alert(res.message || '載入列印資料失敗'); if (onDone) onDone(); return; }
                if (window.EGStamp && EGStamp.whenReady) EGStamp.whenReady(function () { pkiBuildPrintWindow(res, onDone); });
                else pkiBuildPrintWindow(res, onDone);
            }, 'json').fail(function () { alert('連線失敗'); if (onDone) onDone(); });
        }

        function blisterTxt(pd) {
            var bl = (pd.blister && pd.blister.length) ? pd.blister : ((pd.collision_detail_1 || pd.collision_detail_2) ? [{ a: pd.collision_detail_1, b: pd.collision_detail_2 }] : []);
            if (!bl.length) return '';
            return '（泡殼 ' + bl.map(function (x) { return (x.a || '?') + ' 入 x ' + (x.b || '?') + ' 個'; }).join('、') + '）';
        }
        function pkiBuildPrintWindow(data, onDone) {
            var row = data.row || {}, hdr = row.header || {};
            var company = data.company || '';
            window.__ownCompany = company; // eg_stamp.js 畫預設回墨印時要用（ai-rules/18 鐵則2）
            var title = (data.doc && data.doc.doc_name) ? data.doc.doc_name : '包裝自主檢查表';
            var asTxt = String(data.doc_no_print || '').replace(/['\\]/g, '');
            var bizDate = pkiDispDate(row.inspection_date);

            var pd = {};
            try { pd = row.packaging_data ? JSON.parse(row.packaging_data) : {}; } catch (e) { pd = {}; }

            // 使用者拍板拿掉版次／訂單號碼兩欄（2026-09-24 實際列印後回報不需要），
            // 「訂單數量」正名為「待包裝數量」——這欄存的是這一批實際待包裝的良品數，不是客戶訂單量。
            var metaTbl = '<table class="p-meta"><colgroup><col style="width:16%"><col style="width:18%"><col style="width:16%"><col style="width:18%"><col style="width:14%"><col style="width:18%"></colgroup>' +
                '<tr><th>料號</th><td>' + pkEsc(row.part_no || hdr.part_no || '') + '</td>' +
                '<th>客戶名稱</th><td>' + pkEsc(row.customer_name || '') + '</td>' +
                '<th>檢驗日期</th><td>' + bizDate + '</td></tr>' +
                '<tr><th>製令號碼</th><td>' + pkEsc(row.bom || '') + '</td>' +
                '<th>檢驗製程</th><td>' + pkEsc(hdr.ProcessName || '') + '</td>' +
                '<th>判定結果</th><td>' + pkiCheckMark(row.judgement === 'PASS') + '合格　' + pkiCheckMark(row.judgement === 'FAIL') + '不合格　' + pkiCheckMark(row.judgement === 'PENDING') + '待判</td></tr>' +
                '<tr><th>待包裝數量</th><td>' + fmtNum(row.order_qty) + '</td>' +
                '<th>合格數量</th><td>' + fmtNum(row.ok_qty) + '</td>' +
                '<th>NG數量</th><td class="' + (parseFloat(row.ng_qty) > 0 ? 'p-ng' : '') + '">' + fmtNum(row.ng_qty) + '</td></tr>' +
                '</table>';

            var apTbody = '';
            (data.items || []).forEach(function (it) {
                var a = (pd.appearance && pd.appearance[it.item_id]) ? pd.appearance[it.item_id] : {};
                var disp = (a.disposition || []).join('、') + (a.other_text ? ('　' + a.other_text) : '');
                apTbody += '<tr><td class="tl">' + pkEsc(it.item_name) + '</td><td>' + pkEsc(it.standard_text || '目視') + '</td>' +
                    '<td>' + (a.ng_qty ? fmtNum(a.ng_qty) : '0') + '</td><td class="tl">' + pkEsc(disp) + '</td></tr>';
            });
            if (!apTbody) apTbody = '<tr><td colspan="4" style="padding:8px;color:#888;">無檢驗項目</td></tr>';
            var apTbl = '<table class="p-tb"><colgroup><col style="width:24%"><col style="width:20%"><col style="width:14%"><col style="width:42%"></colgroup>' +
                '<thead><tr><th>外觀檢驗項目</th><th>方式/工具</th><th>異常數量</th><th>處置狀況／備註</th></tr></thead><tbody>' + apTbody + '</tbody></table>';

            var rustTxt = (pd.rust || []).join('、') + (pd.rust_other ? ('　其他：' + pd.rust_other) : '');
            var collisionTxt = (pd.collision || []).join('、') + blisterTxt(pd) + (pd.collision_other ? ('　其他：' + pd.collision_other) : '');
            var protTbl = '<table class="p-meta"><colgroup><col style="width:16%"><col style="width:84%"></colgroup>' +
                '<tr><th>加強防銹</th><td class="tl">' + (rustTxt ? pkEsc(rustTxt) : '（無）') + '</td></tr>' +
                '<tr><th>確認防撞</th><td class="tl">' + (collisionTxt ? pkEsc(collisionTxt) : '（無）') + '</td></tr>' +
                '<tr><th>治具/模具/量具歸還</th><td class="tl">' + (pd.return_jig ? fmtNum(pd.return_jig) + ' 個' : '（無）') +
                    '　　樣品歸還：' + (pd.return_sample ? fmtNum(pd.return_sample) + ' 個' : '（無）') +
                    '　　架機件歸還：' + (pd.return_fixture ? fmtNum(pd.return_fixture) + ' 個' : '（無）') + '</td></tr>' +
                '</table>';

            var ctTbody = '';
            (pd.rows || []).forEach(function (r) {
                var ownerName = { customer: '客供', internal: '超正', noprint: '無印刷', recycle: '回收紙箱' }[r.owner] || (r.owner || '');
                ctTbody += '<tr><td>' + pkEsc(r.type || '') + (r.no ? ' ' + pkEsc(r.no) + '號' : '') + '</td><td>' + pkEsc(ownerName) + '</td><td>' + fmtNum(r.qty) + '</td></tr>';
            });
            if (!ctTbody) ctTbody = '<tr><td colspan="3" style="padding:6px;color:#888;">無容器明細</td></tr>';
            var ctTbl = '<table class="p-tb"><colgroup><col style="width:34%"><col style="width:33%"><col style="width:33%"></colgroup>' +
                '<thead><tr><th>容器</th><th>來源</th><th>數量</th></tr></thead><tbody>' + ctTbody + '</tbody></table>';

            var shipTxt = (row.is_full_shipment * 1 === 1)
                ? ('直接出貨 ' + fmtNum(row.ship_now_qty) + (parseFloat(row.warehouse_qty) > 0 ? '，另入庫 ' + fmtNum(row.warehouse_qty) : '（全數出貨）'))
                : ('入庫 ' + fmtNum(row.warehouse_qty) + (row.storage_method === 'pallet' ? '（棧板+膠膜 ' + fmtNum(row.pallet_qty || 0) + ' 板）' : ''));
            var ngBreak = [];
            if (pd.ng_return_material) ngBreak.push('來料不良退回 ' + fmtNum(pd.ng_return_material));
            if (pd.ng_process_defect) ngBreak.push('加工不良 ' + fmtNum(pd.ng_process_defect));
            var shipTbl = '<table class="p-meta"><colgroup><col style="width:16%"><col style="width:84%"></colgroup>' +
                '<tr><th>出貨/入庫</th><td class="tl">' + pkEsc(shipTxt) + (pd.shipment_desc ? '　包裝說明：' + pkEsc(pd.shipment_desc) : '') + '</td></tr>' +
                (ngBreak.length ? ('<tr><th>NG組成</th><td class="tl">' + pkEsc(ngBreak.join('、')) + '</td></tr>') : '') +
                (row.remark ? ('<tr><th>備註</th><td class="tl">' + pkEsc(row.remark) + '</td></tr>') : '') +
                '</table>';

            var signTbl = '<table class="p-sign-tb"><tr>' +
                '<td class="p-sign-box"><div class="cap">品檢人員</div>' + pkiStampHtml(data.inspector_name, bizDate, data.inspector_asof) + '</td>' +
                '<td class="p-sign-box"><div class="cap">包裝人員</div>' + pkiStampHtml(data.packer_name, bizDate, data.packer_asof) + '</td>' +
                '</tr></table>';

            var packNoTxt = String(row.pack_no || '').replace(/['\\]/g, '');
            var body = '<div class="p-hdr">' +
                (packNoTxt ? ('<div class="p-packno">單號：' + pkEsc(packNoTxt) + '</div>') : '') +
                '<div class="p-comp">' + pkEsc(company) + '</div>' +
                '<div class="p-title">' + pkEsc(title) + '</div>' +
                '</div>' +
                metaTbl + apTbl + protTbl + ctTbl + shipTbl + signTbl;

            var css = 'body{font-family:"Microsoft JhengHei","微軟正黑體",sans-serif;margin:0;padding:0 4mm;color:#222;' +
                '-webkit-print-color-adjust:exact;print-color-adjust:exact;}' +
                '*{box-sizing:border-box;}' +
                '.p-hdr{position:relative;}' +
                '.p-packno{position:absolute;top:0;right:0;font-size:10px;color:#333;}' +
                '.p-comp{font-size:22px;font-weight:bold;text-align:center;margin-bottom:2px;}' +
                '.p-title{font-size:16px;font-weight:bold;text-align:center;letter-spacing:5px;margin-bottom:8px;}' +
                'table{width:100%;max-width:100%;table-layout:fixed;border-collapse:collapse;margin-bottom:6px;}' +
                'table.p-meta{font-size:11px;}' +
                'table.p-meta th,table.p-meta td{border:1px solid #666;padding:3px 6px;text-align:left;overflow-wrap:break-word;word-break:break-word;}' +
                'table.p-meta th{background:#f3ead6;white-space:nowrap;}' +
                'table.p-meta td.tl{text-align:left;}' +
                'table.p-meta td.p-ng{color:#DD5138;font-weight:700;}' +
                'table.p-tb{font-size:11px;}' +
                'table.p-tb thead{display:table-header-group;}' +
                'table.p-tb th,table.p-tb td{border:1px solid #666;padding:3px 6px;text-align:center;overflow-wrap:break-word;word-break:break-word;}' +
                'table.p-tb thead th{background:#f3ead6;}' +
                'table.p-tb td.tl{text-align:left;}' +
                'table.p-sign-tb{margin-top:10px;}' +
                'table.p-sign-tb td.p-sign-box{border:1px solid #666;width:50%;height:110px;text-align:center;vertical-align:middle;padding:4px;}' +
                'table.p-sign-tb .cap{font-size:11px;color:#555;margin-bottom:4px;}' +
                '.stamp-wrap{display:inline-block;text-align:center;margin:2px 0;}' +
                '.stamp-wrap .stamp-title{display:block;font-size:11px;color:#999;}' +
                '.stamp-wrap svg{-webkit-print-color-adjust:exact;print-color-adjust:exact;}' +
                '.stamp-wrap svg.car-stamp{width:91px;height:91px;}' +
                '.stamp-wrap.stamp-fill{height:auto !important;display:inline-block;}' +
                '@page{size:A4 portrait;margin:12mm 8mm 16mm;' +
                (asTxt ? " @bottom-right{ content:'" + asTxt + "'; font-size:9pt; color:#333; vertical-align:top; padding-top:1mm; }" : '') +
                '}';

            var w = window.open('', '_blank');
            if (!w) { alert('請允許彈出視窗以列印'); if (onDone) onDone(); return; }
            var pageTitle = pkEsc(title) + ' ' + pkEsc(row.bom || '');
            w.document.write('<!DOCTYPE html><html><head><meta charset="utf-8"><title>' + pageTitle + '</title>' +
                '<style>' + css + '</style></head><body>' + body +
                '<scr' + 'ipt>window.onload=function(){' +
                'var onePage=(297-28)*96/25.4;' +
                'if(document.body.scrollHeight>onePage*0.92){' +
                'var st=document.createElement(\'style\');' +
                'st.textContent="@page{ @bottom-left{ content:\'第 \' counter(page) \' 頁／共 \' counter(pages) \' 頁\'; font-size:9pt; color:#333; vertical-align:top; padding-top:1mm; } }";' +
                'document.head.appendChild(st);}' +
                'setTimeout(function(){window.print();},250);};</scr' + 'ipt></body></html>');
            w.document.close(); w.focus();
            if (window.EGPrintLog) EGPrintLog.record({ source: 'packing_insp', doc_name: title + ' ' + (row.bom || ''), doc_kind: 'form', ref_table: 'qc_packing_inspection', ref_id: row.packing_inspection_id, part_no: row.part_no || hdr.part_no || '' });
            if (onDone) setTimeout(onDone, 500);
        }

        $(document).on('click', '.cl-print', function () { printPackingInsp($(this).data('id')); });

        // ── 批次列印：依目前篩選結果逐筆各自開視窗排隊（ai-rules/16 三之五，不做內容合併）─────
        var PKI_PRINT_BATCH_THRESHOLD = 15;
        $('#btn-cl-print-batch').click(function () {
            var params = { action: 'list_closed_all', kw: $('#cl-f-kw').val(), date_from: $('#cl-f-from').val(), date_to: $('#cl-f-to').val(), judgement: clJudgeFilter };
            $.post(API, params, function (res) {
                if (!res.success) { alert(res.message || '取得資料失敗，無法列印'); return; }
                var ids = (res.data || []).map(function (r) { return r.packing_inspection_id; });
                if (!ids.length) { alert('目前篩選條件下沒有已結案紀錄'); return; }
                if (ids.length > PKI_PRINT_BATCH_THRESHOLD &&
                    !confirm('共 ' + ids.length + ' 筆已結案紀錄，會逐筆各自開一個列印視窗，瀏覽器可能跳出快顯封鎖提示。確定要繼續嗎？')) return;
                var i = 0;
                (function next() {
                    if (i >= ids.length) return;
                    printPackingInsp(ids[i++], next);
                })();
            }, 'json');
        });

        // ── 包裝標籤列印（70x50mm，無框線；頁尾左＝本公司全名、右＝綁定的 AS 編號）──────────
        // 多列：每列「包裝數量＋每箱數量」；每箱數量空白＝此列只有一箱（每箱數量＝此列包裝數量）；
        // 所有列的包裝數量加總不可超過總數，並顯示剩餘未包裝數量。
        function lbRowHtml() {
            return '<tr class="lb-row"><td><input type="number" class="form-control input-sm lb-q" min="1" data-eg-skip></td>' +
                '<td><input type="number" class="form-control input-sm lb-p" min="1" data-eg-skip></td></tr>';
        }
        // 維持「最後一列恆為空白列」：最後一列填了數量就補一列；後面多出的空白列移除（只留一列）
        function lbEnsureTrailing() {
            var $rows = $('#lb-rows .lb-row');
            var lastFilled = -1;
            $rows.each(function (i) { if (($(this).find('.lb-q').val() || '') !== '' || ($(this).find('.lb-p').val() || '') !== '') lastFilled = i; });
            $rows.each(function (i) { if (i > lastFilled + 1) $(this).remove(); });
            if (lastFilled + 1 >= $('#lb-rows .lb-row').length) $('#lb-rows').append(lbRowHtml());
        }
        function lbCalc() {
            var total = parseInt($('#lb-total').val(), 10) || 0;
            var $c = $('#lb-calc'), $e = $('#lb-err'); $e.text('');
            var groups = [], sum = 0, labels = 0, bad = '';
            $('#lb-rows .lb-row').each(function (i) {
                var q = parseInt($(this).find('.lb-q').val(), 10) || 0;
                var pRaw = $(this).find('.lb-p').val();
                var per = pRaw === '' ? q : (parseInt(pRaw, 10) || 0);
                if (q <= 0) { if (pRaw !== '' && !bad) bad = '第 ' + (i + 1) + ' 列請先輸入包裝數量'; return; }
                if (per <= 0) { if (!bad) bad = '第 ' + (i + 1) + ' 列每箱數量需大於 0'; return; }
                if (per > q) { if (!bad) bad = '第 ' + (i + 1) + ' 列每箱數量不可大於該列包裝數量'; return; }
                var full = Math.floor(q / per), rem = q % per;
                groups.push({ qty: q, per: per, full: full, rem: rem });
                sum += q; labels += full + (rem ? 1 : 0);
            });
            if (total <= 0) { $c.text('請輸入總數量'); return null; }
            if (!groups.length && !bad) { $c.text('請輸入包裝數量'); return null; }
            var left = total - sum;
            var txt = '已包裝 ' + sum + ' ／ 總數 ' + total + '，' + (left >= 0 ? ('剩餘未包裝 ' + left) : ('超過總數 ' + (-left))) + '；共 ' + labels + ' 張標籤';
            $c.text(txt);
            if (bad) { $e.text(bad); return null; }
            if (left < 0) { $e.text('包裝數量加總超過總數 ' + (-left) + '，請修正'); return null; }
            if (labels > 200) { $e.text('標籤超過 200 張，請確認每箱數量是否填對'); return null; }
            return { groups: groups, labels: labels };
        }
        $('#btn-print-label').click(function () {
            if (!currentRow) return;
            var t = parseFloat($('#pkg-total-now').text()) || 0;
            $('#lb-total').val(t > 0 ? t : ($('#f-order-qty').val() || ''));
            $('#lb-rows').html(lbRowHtml());
            lbCalc();
            // 自製輕量視窗（不走 Bootstrap modal 狀態機：列印開新分頁後再開會卡住、輸入框點不到）
            lbOpen();
        });
        // 開啟後游標落在第一列包裝數量（用 shown 事件：固定延遲會被 Bootstrap 的 focus 管理搶走，一秒後游標就消失）
        var LB_DATA = null;   // 預載的標籤資料 {fid,res}
        function lbOpen() {
            $('#labelModal').css('display', 'block');
            setTimeout(function () { $('#lb-rows .lb-q').first().focus(); }, 30);
            var fid = currentRow.bom_ing_fid;
            LB_DATA = null;
            $.post(API, { action: 'get_label_data', bom_ing_fid: fid }, function (res) { if (res && res.success) LB_DATA = { fid: fid, res: res }; }, 'json');
        }
        // 從預覽分頁回到本頁時，若視窗還開著但沒有輸入框取得焦點，補回游標
        $(window).on('focus', function () {
            if (!$('#labelModal').is(':visible')) return;
            if (!$(document.activeElement).closest('#labelModal').length) $('#lb-rows .lb-q').first().focus();
        });
        function lbClose() { $('#labelModal').css('display', 'none'); }
        $(document).on('click', '#labelModal .lb-close', lbClose);
        $('#labelModal').on('mousedown', function (e) { if (e.target === this) lbClose(); });
        $(document).on('keydown', function (e) { if (e.which === 27 && $('#labelModal').is(':visible')) lbClose(); });
        $('#lb-rows').on('mousedown', 'input', function () { $(this).focus(); });
        $('#lb-total').on('input', lbCalc);
        $('#lb-rows').on('input', '.lb-q, .lb-p', function () { lbEnsureTrailing(); lbCalc(); });
        $('#lb-rows').on('keydown', '.lb-q, .lb-p', function (e) {
            if (e.which !== 13) return;
            e.preventDefault();
            var $in = $(this);
            if ($in.hasClass('lb-q')) { $in.closest('tr').find('.lb-p').focus(); return; }
            var $next = $in.closest('tr').next('.lb-row');
            if ($next.length) $next.find('.lb-q').focus(); else $('#lb-print').click();
        });
        $('#lb-print').click(function () {
            var c = lbCalc();
            if (!c) { if (!$('#lb-err').text()) $('#lb-err').text('請填寫包裝數量'); return; }
            // 標籤資料在開啟視窗時已預先載入；有資料就「同步」開預覽分頁（不會被彈出視窗封鎖）。
            // 預覽分頁用 noopener 開成獨立的瀏覽內容（內容以 Blob 網址載入）：
            // 否則預覽分頁的列印對話框會卡住本頁同一個程序，使用者沒按列印就關掉預覽回來時，本頁輸入框會沒有游標、點不到。
            var go = function (res) {
                var d = String(res.date || '').replace(/-/g, '.');
                var one = function (qty) {
                    return '<div class="lb"><div class="ln">料號：' + pkEsc(res.part_no) + '</div><div class="ln">製令：' + pkEsc(res.bom) + '</div>' +
                        '<div class="ln">客戶：' + pkEsc(res.customer) + '</div><div class="ln">本箱數量：' + qty + '</div>' +
                        '<div class="ln">日期：' + d + '</div>' +
                        '<div class="ft"><span class="co">' + pkEsc(res.company) + '</span><span class="no">' + pkEsc(res.doc_no_print || '') + '</span></div></div>';
                };
                var pages = '';
                c.groups.forEach(function (g) {
                    for (var i = 0; i < g.full; i++) pages += one(g.per);
                    if (g.rem) pages += one(g.rem);
                });
                var css = '@page{size:70mm 50mm;margin:0}*{box-sizing:border-box}html,body{margin:0;padding:0;font-family:"Microsoft JhengHei","PingFang TC",sans-serif;color:#000}' +
                    '.lb{width:70mm;height:50mm;padding:1.5mm 3mm 0;page-break-after:always;overflow:hidden;position:relative}.lb:last-child{page-break-after:auto}' +
                    '.ln{font-size:13pt;line-height:6.6mm;height:6.6mm;white-space:nowrap;overflow:hidden}' +
                    '.ft{position:absolute;left:3mm;right:3mm;bottom:1.5mm;border-top:0.8mm solid #000;padding-top:1mm;display:flex;justify-content:space-between;align-items:baseline;gap:2mm}' +
                    '.co{font-size:8.5pt;font-weight:bold;letter-spacing:.5mm;white-space:nowrap;overflow:hidden}.no{font-size:8pt;white-space:nowrap}';
                var html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>包裝標籤 ' + pkEsc(res.bom) + '</title><style>' + css + '</style></head><body>' + pages +
                    '<scr' + 'ipt>window.onload=function(){' +
                    'var l=document.querySelectorAll(".ln");for(var i=0;i<l.length;i++){var e=l[i],s=13;while(e.scrollWidth>e.clientWidth&&s>6){s-=0.5;e.style.fontSize=s+"pt";}}' +
                    'setTimeout(function(){window.print();},250);};</scr' + 'ipt></body></html>';
                var url = URL.createObjectURL(new Blob([html], { type: 'text/html;charset=utf-8' }));
                window.open(url, '_blank', 'noopener');
                setTimeout(function () { URL.revokeObjectURL(url); }, 120000);
                if (window.EGPrintLog) EGPrintLog.record({ source: 'packing_label', doc_name: '包裝標籤 ' + res.bom + '（' + c.labels + '張）', doc_kind: 'form', part_no: res.part_no });
                lbClose();
            };
            if (LB_DATA && LB_DATA.fid === currentRow.bom_ing_fid) { go(LB_DATA.res); return; }
            // 沒有預載資料（極少見）：先取資料再開，瀏覽器若擋彈出視窗請允許
            $.post(API, { action: 'get_label_data', bom_ing_fid: currentRow.bom_ing_fid }, function (res) {
                if (!res.success) { alert(res.message || '載入標籤資料失敗'); return; }
                go(res);
            }, 'json').fail(function () { alert('連線失敗'); });
        });

        // ── 檢驗表列印設定（AS 文件編號綁定＋包裝日期編號規則）：限管理員 ─────────────────────
        <?php if ($PK_CAN_PRINTSET): ?>
        var PKI_PRINT_SET = { docs: [], docId: 0, doc: null, lblId: 0, lblDoc: null };
        $('#btn-print-setting, #btn-print-setting-top').click(function () {
            $.post(API, { action: 'print_setting_get' }, function (r) {
                if (!r.success) { alert(r.message || '載入設定失敗'); return; }
                PKI_PRINT_SET.docs = r.as_docs || [];
                PKI_PRINT_SET.docId = parseInt(r.as_doc_id || 0) || 0;
                PKI_PRINT_SET.doc = r.as_doc || null;
                PKI_PRINT_SET.lblId = parseInt(r.label_as_doc_id || 0) || 0;
                PKI_PRINT_SET.lblDoc = r.label_as_doc || null;
                pkiRenderAsDocLabel();
                var rule = r.pack_no_rule || { prefix: 'PK', digits: 3 };
                $('#pki-packno-prefix').val(rule.prefix);
                $('#pki-packno-digits').val(rule.digits);
                pkiRenderPacknoSample();
                $('#printSetModal').modal('show');
            }, 'json');
        });
        function pkiRenderAsDocLabel() {
            var txt = (window.EGAsDoc && EGAsDoc.label) ? EGAsDoc.label(PKI_PRINT_SET.doc) : (PKI_PRINT_SET.doc ? PKI_PRINT_SET.doc.doc_no : '尚未綁定');
            $('#pki-asdoc-label').text(txt);
            var t2 = (window.EGAsDoc && EGAsDoc.label) ? EGAsDoc.label(PKI_PRINT_SET.lblDoc) : (PKI_PRINT_SET.lblDoc ? PKI_PRINT_SET.lblDoc.doc_no : '尚未綁定');
            $('#pki-label-asdoc-label').text(t2);
        }
        $('#pki-label-asdoc-pick').click(function () {
            EGAsDoc.open({
                docs: PKI_PRINT_SET.docs, current: PKI_PRINT_SET.lblId, title: '包裝標籤－AS 文件編號綁定',
                onSave: function (id, doc) { PKI_PRINT_SET.lblId = parseInt(id) || 0; PKI_PRINT_SET.lblDoc = doc || null; pkiRenderAsDocLabel(); }
            });
        });
        $('#pki-label-asdoc-clear').click(function () { PKI_PRINT_SET.lblId = 0; PKI_PRINT_SET.lblDoc = null; pkiRenderAsDocLabel(); });
        function pkiRenderPacknoSample() {
            var prefix = ($('#pki-packno-prefix').val() || 'PK').trim();
            var digits = parseInt($('#pki-packno-digits').val(), 10) || 3;
            var today = new Date(), ymd = today.getFullYear() + String(today.getMonth() + 1).padStart(2, '0') + String(today.getDate()).padStart(2, '0');
            $('#pki-packno-sample').text(prefix + ymd + '1'.padStart(digits, '0'));
        }
        $('#pki-packno-prefix, #pki-packno-digits').on('input', pkiRenderPacknoSample);
        $('#pki-asdoc-pick').click(function () {
            EGAsDoc.open({
                docs: PKI_PRINT_SET.docs, current: PKI_PRINT_SET.docId, title: '已結案檢驗表－AS 文件編號綁定',
                onSave: function (id, doc) { PKI_PRINT_SET.docId = parseInt(id) || 0; PKI_PRINT_SET.doc = doc || null; pkiRenderAsDocLabel(); }
            });
        });
        $('#pki-asdoc-clear').click(function () { PKI_PRINT_SET.docId = 0; PKI_PRINT_SET.doc = null; pkiRenderAsDocLabel(); });
        $('#btn-save-print-setting').click(function () {
            var prefix = ($('#pki-packno-prefix').val() || '').trim();
            var digits = parseInt($('#pki-packno-digits').val(), 10) || 3;
            if (!/^[A-Za-z0-9]{1,10}$/.test(prefix)) { alert('編號前綴只能是英數字，最多10字'); return; }
            if (digits < 1 || digits > 6) { alert('流水號位數需在 1~6 之間'); return; }
            $.post(API, { action: 'print_setting_save', as_doc_id: PKI_PRINT_SET.docId, label_as_doc_id: PKI_PRINT_SET.lblId, pack_no_prefix: prefix, pack_no_digits: digits }, function (r) {
                if (!r.success) { alert(r.message || '儲存失敗'); return; }
                $('#printSetModal').modal('hide');
            }, 'json');
        });
        <?php endif; ?>

        // ---------- 補登包裝紀錄 ----------
        <?php if ($PK_CAN_BACKFILL): ?>
        $('#btn-backfill').click(function () {
            $('#bf-kw').val('');
            $('#bf-result').html('<tr><td colspan="6" class="text-center text-muted">請輸入關鍵字搜尋</td></tr>');
            $('#backfillModal').modal('show');
        });
        // 開啟後游標自動落在搜尋框（用 shown 事件，避免被 Bootstrap 的 focus 搶走）
        $('#backfillModal').on('shown.bs.modal', function () { $('#bf-kw').focus(); });
        function bfSearch() {
            var kw = $('#bf-kw').val();
            $.post(API, { action: 'backfill_search', kw: kw }, function (res) {
                if (!res.success) { $('#bf-result').html('<tr><td colspan="6" class="text-danger">' + (res.message || '搜尋失敗') + '</td></tr>'); return; }
                if (!res.data.length) {
                    var ex = res.existing || [];
                    if (ex.length) {
                        // 查無「尚未有包裝紀錄」的候選，但關鍵字命中了已補登/已結案的舊紀錄——直接帶去已包裝清單篩選出來，不要只回一句查無資料
                        var judgeName = { PASS: '合格', FAIL: '不合格', PENDING: '待判定' };
                        alert('「' + kw + '」已經有包裝紀錄了（共 ' + ex.length + ' 筆，' + ex.map(function (r) {
                            return r.bom + '/' + (r.part_no || '') + '(' + (judgeName[r.judgement] || r.judgement) + ')';
                        }).join('、') + '），已為您切換到「已包裝清單」並篩選出來。');
                        $('#backfillModal').modal('hide');
                        $('#cl-f-kw').val(kw);
                        clJudgeFilter = '';
                        $('.pk-judge-card').removeClass('active');
                        $('.pk-judge-card[data-judge=""]').addClass('active');
                        $('#pk-main-tabs li').removeClass('active');
                        $('#pk-main-tabs li[data-tab="closed"]').addClass('active');
                        $('#pk-tab-pending').hide();
                        $('#pk-tab-closed').show();
                        loadClosedList(1);
                    } else {
                        $('#bf-result').html('<tr><td colspan="6" class="text-center text-muted">查無符合的 BOM</td></tr>');
                    }
                    return;
                }
                var html = '';
                res.data.forEach(function (r, i) {
                    html += '<tr><td>' + r.bom + '</td><td>' + (r.ProcessName || ('製程' + r.process_no)) + '</td><td>' +
                        (r.part_no || '') + (r.Revision ? (' <span class="rev-badge">版' + r.Revision + '</span>') : '') + '</td><td>' +
                        (r.Client_Name || '') + '</td><td class="text-right">' + fmtNum(r.bom_total_qty != null ? r.bom_total_qty : r.sqty) +
                        ((r.packed_qty * 1) > 0 ? '<br><small class="text-muted">已包裝 ' + fmtNum(r.packed_qty) + '／尚餘 ' + fmtNum(Math.max(0, (r.bom_total_qty != null ? r.bom_total_qty : r.sqty) - r.packed_qty)) + '</small>' : '') + '</td>' +
                        '<td><button class="btn btn-xs btn-primary bf-pick" data-i="' + i + '">選擇</button></td></tr>';
                });
                $('#bf-result').html(html);
                $('#bf-result').data('rows', res.data);
            }, 'json');
        }
        $('#bf-search-btn').click(bfSearch);
        $('#bf-kw').on('keydown', function (e) { if (e.key === 'Enter' || e.keyCode === 13) { e.preventDefault(); bfSearch(); } });
        $(document).on('click', '.bf-pick', function () {
            var rows = $('#bf-result').data('rows') || [];
            var r = rows[$(this).data('i')];
            if (!r) return;
            $('#backfillModal').modal('hide');
            openWindow(r, 'backfill');
        });
        <?php endif; ?>

        // ---------- 角色與功能設定 ----------
        <?php if ($PK_CAN_ROLE): ?>
        var ROLES_API = '../../src/store/Roles_API.php';
        var PK_FEATURES = [
            ['pk_backfill', '補登舊資料（開啟「補登包裝紀錄」搜尋與填寫）'],
            ['pk_backfill_change_packer', '補登時可指定其他人為包裝人員（否則只能填寫自己）'],
            ['pk_setting', '按鈕：包裝製程設定（含包裝人員部門範圍、預設檢驗人員）'],
            ['pk_template', '按鈕：外觀檢驗模板（全系統共用的預設檢驗項目）'],
            ['pk_print_setting', '按鈕：標籤／檢驗表列印設定（AS 文件編號綁定、包裝單號編碼）'],
            ['pk_reorder', '可拖曳調整待包裝順序'],
            ['pk_label', '可列印包裝標籤'],
            ['pk_readonly', '唯讀（不能暫存／完成包裝，也不能調整順序與緊急性；管理員不受限）'],
            ['pk_unlock', '按鈕：解鎖修改已結案紀錄（需操作確認密碼）'],
            ['pk_role', '按鈕：角色與功能設定'],
            ['pk_admin', '管理員（以上全部功能）']
        ];
        var curRole = null;
        function pkEsc(s) { return $('<div>').text(s == null ? '' : s).html(); }
        function loadRoles() {
            $.get(ROLES_API, { action: 'get_roles', module: 'packing_schedule' }, function (r) {
                if (!r || !r.success) { $('#role-list').html('<div class="text-danger">' + pkEsc(r && r.message || '載入失敗') + '</div>'); return; }
                var h = '';
                r.data.forEach(function (ro) {
                    var sys = parseInt(ro.is_system, 10) === 1;
                    h += '<a href="#" class="list-group-item role-item" data-id="' + ro.role_id + '" data-name="' + pkEsc(ro.role_name) + '" data-sys="' + (sys ? 1 : 0) + '">'
                       + pkEsc(ro.role_name) + (sys ? ' <span class="label label-info pull-right">系統(全權)</span>' : '') + '</a>';
                });
                $('#role-list').html(h || '<div class="text-muted">尚無角色</div>');
                $('.role-item').on('click', function (e) {
                    e.preventDefault();
                    $('.role-item').removeClass('active'); $(this).addClass('active');
                    selectRole($(this).data('id'), $(this).data('name'), $(this).data('sys') == 1);
                });
            }, 'json');
        }
        function selectRole(rid, rname, isSys) {
            curRole = { id: rid, name: rname, sys: isSys };
            $('#role-feat-empty').hide(); $('#role-feat-area').show(); $('#rf-role-name').text(rname); $('#rf-msg').text('');
            $.get(ROLES_API, { action: 'get_role_features', role_id: rid }, function (r) {
                var have = (r && r.success) ? r.data : [];
                if (isSys) have = PK_FEATURES.map(function (f) { return f[0]; });
                var h = '';
                PK_FEATURES.forEach(function (f) {
                    h += '<div class="checkbox"><label><input type="checkbox" class="rf-chk" value="' + f[0] + '" '
                       + (have.indexOf(f[0]) >= 0 ? 'checked' : '') + (isSys ? ' disabled' : '') + '> ' + pkEsc(f[1]) + ' <code>' + f[0] + '</code></label></div>';
                });
                $('#rf-checks').html(h);
                $('#btn-save-feats,#btn-del-role,#btn-rename-role').prop('disabled', isSys);
            }, 'json');
        }
        $('#btn-role-setting').on('click', function (e) { e.preventDefault(); $('#role-feat-area').hide(); $('#role-feat-empty').show(); loadRoles(); $('#roleModal').modal('show'); });
        $('#btn-add-role').on('click', function () {
            var n = $('#new-role-name').val().trim();
            if (!n) { alert('請輸入角色名稱'); return; }
            $.post(ROLES_API, { action: 'save_role', role_name: n, module: 'packing_schedule' }, function (r) {
                if (r && r.success) { $('#new-role-name').val(''); loadRoles(); } else alert(r && r.message || '新增失敗');
            }, 'json');
        });
        $('#btn-rename-role').on('click', function () {
            if (!curRole || curRole.sys) return;
            var n = prompt('新角色名稱', curRole.name);
            if (!n) return;
            $.post(ROLES_API, { action: 'save_role', role_id: curRole.id, role_name: n.trim(), module: 'packing_schedule' }, function (r) {
                if (r && r.success) loadRoles(); else alert(r && r.message || '改名失敗');
            }, 'json');
        });
        $('#btn-del-role').on('click', function () {
            if (!curRole || curRole.sys) return;
            if (!confirm('確定刪除角色「' + curRole.name + '」？此角色的功能與使用者指派都會移除。')) return;
            $.post(ROLES_API, { action: 'delete_role', role_id: curRole.id }, function (r) {
                if (r && r.success) { $('#role-feat-area').hide(); $('#role-feat-empty').show(); loadRoles(); } else alert(r && r.message || '刪除失敗');
            }, 'json');
        });
        $('#btn-save-feats').on('click', function () {
            if (!curRole || curRole.sys) return;
            var feats = [];
            $('.rf-chk:checked').each(function () { feats.push($(this).val()); });
            $.post(ROLES_API, { action: 'save_role_features', role_id: curRole.id, features: JSON.stringify(feats) }, function (r) {
                $('#rf-msg').text(r && r.success ? '已儲存' : (r && r.message || '儲存失敗'));
            }, 'json');
        });
        <?php endif; ?>

        // 初始
        clDefaultRange();
        loadList();
    });
    </script>
<?php
// 介面語系：依員工國籍（越南籍→vi）；?lang=vi|zh 僅供預覽、不寫入任何資料
$__uiLang = eg_ui_lang($pdo, $user_id);
if (isset($_GET['lang']) && in_array($_GET['lang'], ['vi', 'zh'], true)) $__uiLang = $_GET['lang'];
?>
<script>window.EG_UI_LANG = <?php echo json_encode($__uiLang); ?>;</script>
<?php if ($__uiLang === 'vi'): ?>
<script src="../../resource/js/eg_i18n.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_i18n.js') ?>"></script>
<script src="../../resource/js/eg_i18n_packing.js?v=<?= @filemtime(__DIR__.'/../../resource/js/eg_i18n_packing.js') ?>"></script>
<?php endif; ?>
</body>
</html>
