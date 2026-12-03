<?php
/**
 * acc_track_lib.php — 對帳進度追蹤（新模組，與既有「對帳作業」reconcile.php 完全分開的
 * 流程狀態看板）唯一實作。
 * ---------------------------------------------------------------------------
 * 2026-10-06 新增（使用者交辦）。
 *
 * ── 這個模組要解決什麼 ──────────────────────────────────────────────────────
 * reconcile.php／recon_overview.php 管的是「單據怎麼對、對出來的金額是多少」（acc_recon_sheet
 * 的 draft/confirmed/reopened）；本模組管的是「這個月這家客戶/廠商的對帳作業，流程走到哪一關、
 * 卡在誰手上」（處理中→已對帳→已送會計→會計已接收→會計已處理），**刻意不碰 acc_recon_sheet
 * 一個欄位**——那是已經在生產環境運作的對帳底稿，本模組只是疊加一層流程看板。
 *
 * ── 資料來源（刻意沿用既有頁面的口徑，不重新發明）────────────────────────────
 *  AR（客戶／應收）：直接呼叫 acc_lib.php 的 acc_ar_summary()，帳款月份口徑＝acc_bm_for()
 *                   （客戶結帳日 + customer_settlement_exceptions 臨時結帳調整），
 *                   與 Shipping_Quick.php／reconcile.php 的應收完全一致。
 *  AP（廠商／應付）：以 bom_ing_transfer_log.bill_ym 分組——**不是** acc_ap_summary() 的
 *                   invoice_ym 口徑（那是另一套、給發票/採購對帳用的），bill_ym 是
 *                   billing_month_lib.php／views/pm/Transfer_Log_Analysis.php 既有使用的
 *                   「廠商結帳日 + J- 憑單號回推」口徑，使用者指定要跟那一頁一致。
 *
 * ── 狀態機與權限（使用者拍板：角色與矩陣都是全新、可調整的）───────────────────
 *  5 個狀態：processing(處理中)/reconciled(已對帳)/sent_to_acc(已送會計)/
 *            acc_received(會計已接收)/acc_done(會計已處理)。
 *  5 個全新角色（module='acc_recon_track'，見 ACT_ROLES）：
 *    art_admin    本頁管理員（可修改）：任意設定/回復任何狀態、改結帳日、改權限矩陣
 *    art_view_all 本頁管理員（唯讀）：看得到全部 AR/AP 與統計，不能按任何按鈕、不能改設定
 *                 ——使用者原話「本頁管理員應該要分有更改權限跟無更改權限的」，兩者分開指派
 *    art_pm       生管
 *    art_sales    業務
 *    art_acc      會計
 *  「哪個角色可以把狀態設成哪個值」是**可設定的矩陣**（acc_recon_track_role_matrix），
 *  不是寫死「AR 只能業務推、AP 只能生管推」——使用者原話「也可以設定生管、業務都可點選」，
 *  矩陣允許同一顆按鈕同時勾給生管與業務。art_admin 永遠不受矩陣限制（act_can_set_status）。
 *
 * ── 結帳日（工作天數統計的錨點之一）───────────────────────────────────────────
 *  AR：act_cutoff_date_ar()＝acc_cutoff_for()＋acc_settle_ex_of()（跟 acc_bm_for 同一套輸入）。
 *  AP：act_cutoff_date_ap()＝billing_month_lib.php 的 eg_bm_settlement_for()（廠商自己的
 *      settlement_day/mode，沒設才退回全站 vendor_default_settlement_*）。
 * ---------------------------------------------------------------------------
 */

require_once __DIR__ . '/acc_lib.php';
require_once __DIR__ . '/billing_month_lib.php';
require_once __DIR__ . '/kpi_as_lib.php';
require_once __DIR__ . '/order_analysis_lib.php';   // oa_period_buckets()/oa_period_pick() 等：純日期計算，通用
require_once __DIR__ . '/people_lib.php';           // eg_people_list()：負責人候選名單挑人，ai-rules/08 第五節鐵則
require_once __DIR__ . '/acc_allowance_lib.php';   // 折讓單：有折讓的客戶要出現在該帳款月份的對帳清單

if (!defined('ACT_MODULE'))      define('ACT_MODULE', 'acc_recon_track');
if (!defined('ACT_PARAM_GROUP')) define('ACT_PARAM_GROUP', 'ACC_RECON_TRACK');

/* ══════════════════════════════════════════════════════════════════
 * 資料表（可重複執行）
 * ══════════════════════════════════════════════════════════════════ */
if (!function_exists('act_ensure_schema')) {
function act_ensure_schema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS acc_recon_track (
            id              INT AUTO_INCREMENT PRIMARY KEY,
            side            ENUM('ar','ap') NOT NULL COMMENT 'ar=應收(客戶) ap=應付(廠商)',
            party_key       VARCHAR(30) NOT NULL COMMENT 'ar: customer_id，查無主檔時 UNM:簡稱；ap: maker_id_no',
            party_name      VARCHAR(100) NULL COMMENT '顯示用名稱快取，每次列表時會跟著主檔更新',
            billing_month   CHAR(7) NOT NULL COMMENT '帳款月份 YYYY-MM',
            cutoff_date     DATE NULL COMMENT '該對象該月份的結帳日（工作天數統計錨點）',
            status          VARCHAR(20) NOT NULL DEFAULT '',
            owner_id        INT NULL COMMENT '負責人 user.id（目前僅應收使用）',
            owner_name      VARCHAR(50) NULL,
            created_at      DATETIME NULL,
            created_by      INT NULL,
            created_by_name VARCHAR(50) NULL,
            modified_at     DATETIME NULL,
            modified_by     INT NULL,
            modified_by_name VARCHAR(50) NULL,
            UNIQUE KEY uk_side_party_bm (side, party_key, billing_month),
            INDEX idx_bm (billing_month),
            INDEX idx_status (side, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
          COMMENT='對帳進度追蹤：每側(AR/AP)每個對象每個結帳月份一列，列表時自動補建（lazy create）'");

        $db->exec("CREATE TABLE IF NOT EXISTS acc_recon_fixed_party (
            id              INT AUTO_INCREMENT PRIMARY KEY,
            side            ENUM('ar','ap') NOT NULL DEFAULT 'ap',
            party_key       VARCHAR(30) NOT NULL COMMENT 'ap: maker_id_no',
            start_month     CHAR(7) NOT NULL COMMENT '開始出現的結帳月份 YYYY-MM',
            stop_month      CHAR(7) NULL COMMENT '停用月份：該月起不再出現；NULL=啟用中',
            created_at      DATETIME NULL,
            created_by      INT NULL,
            created_by_name VARCHAR(50) NULL,
            stopped_at      DATETIME NULL,
            stopped_by_name VARCHAR(50) NULL,
            KEY idx_fixed (side, party_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='對帳進度追蹤：固定對帳對象（即使當月沒有移轉單據也固定出現）'");

        $db->exec("CREATE TABLE IF NOT EXISTS acc_recon_track_manual (
            id              INT AUTO_INCREMENT PRIMARY KEY,
            side            ENUM('ar','ap') NOT NULL,
            party_key       VARCHAR(30) NOT NULL COMMENT 'ar: customer_id；ap: maker_id_no',
            billing_month   CHAR(7) NOT NULL,
            created_at      DATETIME NULL,
            created_by      INT NULL,
            created_by_name VARCHAR(50) NULL,
            UNIQUE KEY uk_manual (side, party_key, billing_month)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='對帳進度追蹤：人工新增的應收/應付對象（金額留空）'");

        $db->exec("CREATE TABLE IF NOT EXISTS acc_recon_track_status_log (
            id              INT AUTO_INCREMENT PRIMARY KEY,
            track_id        INT NOT NULL,
            from_status     VARCHAR(20) NULL,
            to_status       VARCHAR(20) NOT NULL,
            changed_by      INT NULL,
            changed_by_name VARCHAR(50) NULL,
            changed_at      DATETIME NOT NULL,
            note            VARCHAR(200) NULL,
            INDEX idx_track (track_id, to_status),
            INDEX idx_changed_at (changed_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
          COMMENT='狀態變更歷程：供工作天數統計取「第一次抵達某狀態的時間」'");

        $db->exec("CREATE TABLE IF NOT EXISTS acc_recon_track_flag (
            id        INT AUTO_INCREMENT PRIMARY KEY,
            track_id  INT NOT NULL,
            flag      VARCHAR(20) NOT NULL COMMENT 'given=給客戶對帳單 recv=客戶提供對帳單 paid=已收款',
            flagged_at DATETIME NOT NULL,
            by_id     INT NULL,
            by_name   VARCHAR(50) NULL,
            UNIQUE KEY uk_track_flag (track_id, flag)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='對帳進度追蹤（應收）：給客戶對帳單／客戶提供對帳單／已收款 的獨立標記（不影響狀態機與工作天數統計）'");
        $db->exec("CREATE TABLE IF NOT EXISTS acc_recon_track_change_log (
            id              INT AUTO_INCREMENT PRIMARY KEY,
            target_type     ENUM('customer','maker') NOT NULL,
            target_id       VARCHAR(30) NOT NULL,
            field           VARCHAR(40) NOT NULL,
            old_value       VARCHAR(100) NULL,
            new_value       VARCHAR(100) NULL,
            changed_by      INT NULL,
            changed_by_name VARCHAR(50) NULL,
            changed_at      DATETIME NOT NULL,
            reverted        TINYINT(1) NOT NULL DEFAULT 0,
            revert_of_id    INT NULL,
            INDEX idx_target (target_type, target_id),
            INDEX idx_revert_of (revert_of_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
          COMMENT='本頁快速修改客戶/廠商結帳日等欄位的異動紀錄，支援快速復原'");

        $db->exec("CREATE TABLE IF NOT EXISTS acc_recon_track_role_matrix (
            id         INT AUTO_INCREMENT PRIMARY KEY,
            side       ENUM('ar','ap') NOT NULL,
            status     VARCHAR(20) NOT NULL COMMENT '要設成這個狀態需要下列角色之一（本頁管理員不受此限）',
            role_code  VARCHAR(30) NOT NULL,
            UNIQUE KEY uk (side, status, role_code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
          COMMENT='狀態按鈕權限矩陣：管理員可調整哪些角色可以按哪個狀態'");

        $db->exec("CREATE TABLE IF NOT EXISTS acc_recon_track_owner_pool (
            id          INT AUTO_INCREMENT PRIMARY KEY,
            user_id     INT NOT NULL,
            user_name   VARCHAR(50) NULL,
            dept_id     INT NULL,
            dept_name   VARCHAR(50) NULL,
            added_by    INT NULL,
            added_by_name VARCHAR(50) NULL,
            added_at    DATETIME NULL,
            UNIQUE KEY uk_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
          COMMENT='應收負責人候選名單：管理員在設定頁挑部門、從部門人員裡選入'");

        $db->exec("CREATE TABLE IF NOT EXISTS acc_recon_track_owner_assign (
            id              INT AUTO_INCREMENT PRIMARY KEY,
            party_key       VARCHAR(30) NOT NULL COMMENT '同 acc_recon_track.party_key（目前僅應收使用）',
            owner_id        INT NULL COMMENT 'NULL=從這個月起清空負責人',
            owner_name      VARCHAR(50) NULL,
            effective_from  CHAR(7) NOT NULL COMMENT '從這個結帳月份(YYYY-MM)起生效，之前的月份不受影響',
            created_by      INT NULL,
            created_by_name VARCHAR(50) NULL,
            created_at      DATETIME NOT NULL,
            INDEX idx_party (party_key, effective_from)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
          COMMENT='應收負責人指派歷程：只新增不覆寫，使用者要求「由設定當下的結帳月份往後自動套用、不往前更改」——
                   每次指派都是新插入一列，某個月份的有效負責人＝該月之前（含）最新的一列，之前的月份維持原狀'");

        // 預設矩陣：只在整張表還是空的（第一次建立）時種入，管理員調整過後不會被蓋回來
        $cnt = (int)$db->query("SELECT COUNT(*) FROM acc_recon_track_role_matrix")->fetchColumn();
        if ($cnt === 0) {
            $ins = $db->prepare("INSERT IGNORE INTO acc_recon_track_role_matrix (side,status,role_code) VALUES (?,?,?)");
            foreach ([
                ['ar','processing','art_sales'],  ['ap','processing','art_pm'],
                ['ar','reconciled','art_sales'],  ['ar','sent_to_acc','art_sales'],
                ['ap','reconciled','art_pm'],     ['ap','sent_to_acc','art_pm'],
                ['ar','acc_received','art_acc'],  ['ar','acc_done','art_acc'],
                ['ap','acc_received','art_acc'],  ['ap','acc_done','art_acc'],
            ] as $r) $ins->execute($r);
        }
    } catch (Throwable $e) {}

    // 既有安裝（表已建立過，CREATE TABLE IF NOT EXISTS 不會補新欄位）：
    try { $db->exec("ALTER TABLE acc_recon_track ALTER COLUMN status SET DEFAULT ''"); } catch (Throwable $e) {}
    try { $db->exec("ALTER TABLE acc_recon_track ADD COLUMN owner_id INT NULL COMMENT '負責人 user.id（目前僅應收使用）'"); } catch (Throwable $e) {}
    try { $db->exec("ALTER TABLE acc_recon_track ADD COLUMN owner_name VARCHAR(50) NULL"); } catch (Throwable $e) {}
    // 既有矩陣表已非空（不會再跑上面的預設種入），這裡補上新增的 processing 兩列（可重複執行）
    try {
        $db->prepare("INSERT IGNORE INTO acc_recon_track_role_matrix (side,status,role_code) VALUES ('ar','processing','art_sales')")->execute();
        $db->prepare("INSERT IGNORE INTO acc_recon_track_role_matrix (side,status,role_code) VALUES ('ap','processing','art_pm')")->execute();
    } catch (Throwable $e) {}

    // 「略過」（此月份不須對這個客戶／廠商的帳）：不是狀態順序的一環，獨立旗標，記錄誰在何時略過
    foreach ([
        'skipped_at'      => "DATETIME NULL COMMENT '略過時間（NULL=未略過）'",
        'skipped_by'      => "INT NULL",
        'skipped_by_name' => "VARCHAR(50) NULL",
        'skipped_reason'  => "VARCHAR(200) NULL",
    ] as $col => $def) {
        try {
            $has = $db->query("SHOW COLUMNS FROM acc_recon_track LIKE '" . $col . "'")->fetch();
            if (!$has) $db->exec("ALTER TABLE acc_recon_track ADD COLUMN {$col} {$def}");
        } catch (Throwable $e) {}
    }
    // 「延到下月對帳」（客戶兩個月一起對帳）：獨立旗標，狀態仍留在空白／處理中，下個月的明細會連同本月一起顯示
    foreach ([
        'deferred_at'      => "DATETIME NULL COMMENT '延到下月對帳的時間（NULL=未延後）'",
        'deferred_by'      => "INT NULL",
        'deferred_by_name' => "VARCHAR(50) NULL",
        'deferred_reason'  => "VARCHAR(200) NULL",
    ] as $col => $def) {
        try {
            $has = $db->query("SHOW COLUMNS FROM acc_recon_track LIKE '" . $col . "'")->fetch();
            if (!$has) $db->exec("ALTER TABLE acc_recon_track ADD COLUMN {$col} {$def}");
        } catch (Throwable $e) {}
    }
    // 略過權限：預設勾給生管（使用者要求），只種一次，之後管理員在設定矩陣取消勾選不會被蓋回來
    try {
        if (!act_param_get($db, 'skip_seeded', false)) {
            $ins = $db->prepare("INSERT IGNORE INTO acc_recon_track_role_matrix (side,status,role_code) VALUES (?,?,?)");
            $ins->execute(['ar', 'skip', 'art_pm']);
            $ins->execute(['ap', 'skip', 'art_pm']);
            act_param_save($db, 'skip_seeded', true, 'system');
        }
    } catch (Throwable $e) {}

    // 應收歸戶需要的兩個欄位（是否需要對帳單／提供方式）已由 master_data_management.php 建立，
    // 這裡只是保險：萬一先跑到這支而那邊還沒跑過，一樣要能用。
    try { $db->exec("ALTER TABLE customer_list ADD COLUMN need_recon_stmt  TINYINT(1)  NULL DEFAULT 0   COMMENT '是否需要對帳單'"); } catch (Throwable $e) {}
    try { $db->exec("ALTER TABLE customer_list ADD COLUMN recon_provide_by VARCHAR(10) NULL DEFAULT NULL COMMENT '對帳單提供方式 customer/company'"); } catch (Throwable $e) {}

    act_ensure_roles($db);
}}

/* 本模組的角色（唯一定義處；role_code 全站唯一，不要跟別的模組撞名） */
if (!defined('ACT_ROLES')) {
    define('ACT_ROLES', [
        'art_admin'    => '對帳追蹤-本頁管理員（可修改）',
        'art_settle'   => '對帳追蹤-可更改結帳日（非管理員，可疊加其他角色）',
        'art_view_all' => '對帳追蹤-管理檢閱（唯讀，可看全部不可修改）',
        'art_pm'       => '對帳追蹤-生管',
        'art_sales'    => '對帳追蹤-業務',
        'art_acc'      => '對帳追蹤-會計',
        'art_fixed_party' => '對帳追蹤-可設定固定對帳廠商（應付，非管理員，可疊加其他角色）',
    ]);
}

if (!function_exists('act_ensure_roles')) {
/** 預設角色（module='acc_recon_track'），可重複執行；只在角色不存在時建立，管理員事後改名/改勾選都不會被還原 */
function act_ensure_roles(PDO $db): void
{
    try {
        foreach (ACT_ROLES as $code => $name) {
            $st = $db->prepare("SELECT role_id FROM roles WHERE role_code=? LIMIT 1");
            $st->execute([$code]);
            $rid = $st->fetchColumn();
            if (!$rid) {
                $db->prepare("INSERT INTO roles (role_code, role_name, module) VALUES (?,?,?)")
                   ->execute([$code, $name, ACT_MODULE]);
                $rid = (int)$db->lastInsertId();
                $db->prepare("INSERT IGNORE INTO role_features (role_id, feature_code) VALUES (?,?)")->execute([$rid, $code]);
            }
        }
    } catch (Throwable $e) {}
}}

/* ══════════════════════════════════════════════════════════════════
 * 權限
 * ══════════════════════════════════════════════════════════════════ */
if (!function_exists('act_perms')) {
function act_perms(PDO $db, int $uid): array
{
    $feat = function_exists('rf_load_user_features_all') ? rf_load_user_features_all($db, $uid) : [];
    $isAll     = in_array('all', $feat, true);
    $canAdmin  = $isAll || in_array('art_admin', $feat, true);
    $viewAll   = $canAdmin || in_array('art_view_all', $feat, true);
    $isPm      = in_array('art_pm', $feat, true);
    $isSales   = in_array('art_sales', $feat, true);
    $isAcc     = in_array('art_acc', $feat, true);
    $canSettle = $canAdmin || in_array('art_settle', $feat, true);   // 可更改結帳日（客戶/廠商主檔結帳日）
    $canFixed  = $canAdmin || in_array('art_fixed_party', $feat, true);   // 可設定應付固定對帳廠商
    $canView   = $viewAll || $isPm || $isSales || $isAcc || $canSettle;
    return [
        'uid' => $uid, 'isAll' => $isAll, 'canAdmin' => $canAdmin, 'canSettle' => $canSettle, 'canFixed' => $canFixed, 'viewAll' => $viewAll,
        'isPm' => $isPm, 'isSales' => $isSales, 'isAcc' => $isAcc, 'canView' => $canView,
    ];
}}

/* ══════════════════════════════════════════════════════════════════
 * 狀態機 / 錨點定義
 * ══════════════════════════════════════════════════════════════════ */
if (!function_exists('act_statuses')) {
function act_statuses(): array
{
    return [
        'processing'   => '處理中',
        'reconciled'   => '已對帳',
        'sent_to_acc'  => '已送會計',
        'acc_received' => '會計已接收',
        'acc_done'     => '會計已處理',
    ];
}}
if (!function_exists('act_anchors')) {
function act_anchors(): array
{
    return array_merge(['cutoff_date' => '結帳日'], act_statuses());
}}

if (!function_exists('act_role_matrix')) {
/** [side][status] => [role_code,...] */
function act_role_matrix(PDO $db): array
{
    $out = [];
    try {
        foreach ($db->query("SELECT side,status,role_code FROM acc_recon_track_role_matrix")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['side']][$r['status']][] = $r['role_code'];
        }
    } catch (Throwable $e) {}
    return $out;
}}

if (!function_exists('act_role_matrix_save')) {
/** 整批覆寫；$rows = [['side'=>'ar','status'=>'reconciled','roles'=>['art_sales','art_pm']], ...] */
function act_role_matrix_save(PDO $db, array $rows): void
{
    $validRoles = ['art_pm', 'art_sales', 'art_acc'];
    $validStatus = array_merge(array_keys(act_statuses()), ['skip', 'flag_given', 'flag_recv', 'flag_paid', 'defer', 'allow_confirm']);   // 'skip'＝略過按鈕；flag_*＝應收三個獨立標記按鈕；defer＝延到下月對帳；allow_confirm＝折讓明細已確認
    $db->beginTransaction();
    try {
        $db->exec("DELETE FROM acc_recon_track_role_matrix");
        $ins = $db->prepare("INSERT IGNORE INTO acc_recon_track_role_matrix (side,status,role_code) VALUES (?,?,?)");
        foreach ($rows as $r) {
            $side = ($r['side'] ?? '') === 'ap' ? 'ap' : 'ar';
            $status = (string)($r['status'] ?? '');
            if (!in_array($status, $validStatus, true)) continue;
            foreach ((array)($r['roles'] ?? []) as $rc) {
                if (in_array($rc, $validRoles, true)) $ins->execute([$side, $status, $rc]);
            }
        }
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
}}

if (!function_exists('act_can_set_status')) {
/** 這個人能不能把這一側的狀態設成 $toStatus（本頁管理員永遠可以） */
function act_can_set_status(PDO $db, array $perms, string $side, string $toStatus): bool
{
    if (!empty($perms['canAdmin'])) return true;
    $matrix = act_role_matrix($db);
    $allowed = $matrix[$side][$toStatus] ?? [];
    if (!empty($perms['isPm'])    && in_array('art_pm', $allowed, true))    return true;
    if (!empty($perms['isSales']) && in_array('art_sales', $allowed, true)) return true;
    if (!empty($perms['isAcc'])   && in_array('art_acc', $allowed, true))   return true;
    return false;
}}

/* ══════════════════════════════════════════════════════════════════
 * 結帳日（工作天數統計的「結帳日」錨點）
 * ══════════════════════════════════════════════════════════════════ */
if (!function_exists('act_month_cutoff_day')) {
/** 把「結帳日天數（0=月底）+ 帳款月份 YYYY-MM」換算成實際日期 */
function act_month_cutoff_day(string $billingMonth, int $cutoffDay): string
{
    $y = (int)substr($billingMonth, 0, 4);
    $m = (int)substr($billingMonth, 5, 2);
    $base = sprintf('%04d-%02d-01', $y, $m);
    if ($cutoffDay <= 0) return date('Y-m-t', strtotime($base));   // EOM
    $lastDay = (int)date('t', strtotime($base));
    return sprintf('%04d-%02d-%02d', $y, $m, min($cutoffDay, $lastDay));
}}

if (!function_exists('act_cutoff_date_ar')) {
function act_cutoff_date_ar(PDO $db, ?array $custRow, string $billingMonth): ?string
{
    $ex = acc_settle_ex_of($db, $custRow);
    if (isset($ex[$billingMonth])) return $ex[$billingMonth];
    $global = acc_global_cutoff($db);
    return act_month_cutoff_day($billingMonth, acc_cutoff_for($custRow, $global));
}}

if (!function_exists('act_cutoff_date_ap')) {
function act_cutoff_date_ap(PDO $db, string $makerIdNo, string $billingMonth): ?string
{
    if (!function_exists('eg_bm_settlement_for')) return null;
    $s = eg_bm_settlement_for($db, $makerIdNo ?: null);
    $mode = strtoupper(trim((string)($s['mode'] ?? 'FIXED')));
    if ($mode === 'EOM') return act_month_cutoff_day($billingMonth, 0);
    return act_month_cutoff_day($billingMonth, (int)($s['day'] ?? 20));
}}

/* ══════════════════════════════════════════════════════════════════
 * 追蹤列（lazy create）
 * ══════════════════════════════════════════════════════════════════ */
if (!function_exists('act_track_get_or_create')) {
function act_track_get_or_create(PDO $db, string $side, string $partyKey, string $partyName, string $billingMonth, ?string $cutoffDate): array
{
    act_ensure_schema($db);
    $st = $db->prepare("SELECT * FROM acc_recon_track WHERE side=? AND party_key=? AND billing_month=? LIMIT 1");
    $st->execute([$side, $partyKey, $billingMonth]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $changed = false;
        if ($partyName !== '' && $row['party_name'] !== $partyName) { $row['party_name'] = $partyName; $changed = true; }
        if ($cutoffDate && $row['cutoff_date'] !== $cutoffDate) { $row['cutoff_date'] = $cutoffDate; $changed = true; }
        if ($changed) {
            $db->prepare("UPDATE acc_recon_track SET party_name=?, cutoff_date=? WHERE id=?")
               ->execute([$row['party_name'], $row['cutoff_date'], $row['id']]);
        }
        return $row;
    }
    $now = date('Y-m-d H:i:s');
    // 狀態預設留空（使用者明確要求：不要自動顯示「處理中」），要有人真的按過才算數；
    // 正因如此這裡不寫狀態歷程——空字串不是 act_statuses() 的合法值，寫了也沒有錨點意義。
    $db->prepare("INSERT INTO acc_recon_track (side,party_key,party_name,billing_month,cutoff_date,status,created_at)
                  VALUES (?,?,?,?,?, '', ?)")
       ->execute([$side, $partyKey, $partyName, $billingMonth, $cutoffDate, $now]);
    $id = (int)$db->lastInsertId();
    $st2 = $db->prepare("SELECT * FROM acc_recon_track WHERE id=?");
    $st2->execute([$id]);
    return $st2->fetch(PDO::FETCH_ASSOC);
}}

if (!function_exists('act_allow_skip_map')) {
/**
 * 是否允許跳過順序，應收／應付各自獨立設定（使用者明確要求「要可以個別設定」）。
 * 相容舊資料：這個設定鍵曾經短暫存過單一布林值（兩側共用），讀到的話兩側都套用那個值。
 */
function act_allow_skip_map(PDO $db): array
{
    $v = act_param_get($db, 'allow_skip', ['ar' => true, 'ap' => true]);
    if (is_bool($v)) return ['ar' => $v, 'ap' => $v];
    return ['ar' => (bool)($v['ar'] ?? true), 'ap' => (bool)($v['ap'] ?? true)];
}}
if (!function_exists('act_allow_skip_for')) {
function act_allow_skip_for(PDO $db, string $side): bool
{
    $m = act_allow_skip_map($db);
    return $m[$side === 'ap' ? 'ap' : 'ar'];
}}
if (!function_exists('act_allow_skip_save')) {
function act_allow_skip_save(PDO $db, array $map, string $by = ''): void
{
    act_param_save($db, 'allow_skip', ['ar' => !empty($map['ar']), 'ap' => !empty($map['ap'])], $by);
}}
if (!function_exists('act_default_per_page')) {
/** 進度清單／修改紀錄預設每頁筆數（管理員可在設定調整） */
function act_default_per_page(PDO $db): int
{
    $v = (int)act_param_get($db, 'default_per_page', 6);
    return ($v >= 1 && $v <= 200) ? $v : 6;
}}
if (!function_exists('act_default_per_page_save')) {
function act_default_per_page_save(PDO $db, int $v, string $by = ''): void
{
    $v = ($v >= 1 && $v <= 200) ? $v : 6;
    act_param_save($db, 'default_per_page', $v, $by);
}}
if (!function_exists('act_show_amount')) {
/** 「本期金額(含稅)」欄位是否顯示（預設顯示；管理員可關閉） */
function act_show_amount(PDO $db): bool
{
    return (bool)act_param_get($db, 'show_amount', true);
}}
if (!function_exists('act_show_amount_save')) {
function act_show_amount_save(PDO $db, bool $v, string $by = ''): void
{
    act_param_save($db, 'show_amount', $v, $by);
}}

if (!function_exists('act_status_index')) {
/** 狀態在順序中的位置；空字串（尚未開始）回 -1 */
function act_status_index(string $status): int
{
    if ($status === '') return -1;
    $i = array_search($status, array_keys(act_statuses()), true);
    return $i === false ? -1 : $i;
}}

if (!function_exists('act_today')) {
/** 今天（取 DB 時間，不用 PHP date()——PHP 是 UTC、MySQL 是本地，混用會差時區） */
function act_today(PDO $db): string
{
    static $d = null;
    if ($d !== null) return $d;
    try { $d = (string)$db->query('SELECT CURDATE()')->fetchColumn(); } catch (Throwable $e) { $d = date('Y-m-d'); }
    return $d;
}}

if (!function_exists('act_early_days')) {
/** 結帳日前幾個工作天就可以開始對帳（預設 5；0＝結帳日當天才開始） */
function act_early_days(PDO $db): int
{
    static $v = null;
    if ($v !== null) return $v;
    $n = (int)act_param_get($db, 'early_days', 5);
    return $v = ($n >= 0 && $n <= 30) ? $n : 5;
}}
if (!function_exists('act_early_days_save')) {
function act_early_days_save(PDO $db, int $v, string $by = ''): void
{
    act_param_save($db, 'early_days', ($v >= 0 && $v <= 30) ? $v : 5, $by);
}}
if (!function_exists('act_ready_date')) {
/** 可開始對帳的日期＝結帳日往前推 N 個工作天（依行事曆假日與補班日）；沒有結帳日回 null */
function act_ready_date(PDO $db, ?string $cutoffDate): ?string
{
    if (!$cutoffDate) return null;
    static $cache = [];
    $n = act_early_days($db);
    $k = $cutoffDate . '|' . $n;
    if (isset($cache[$k])) return $cache[$k];
    if (!function_exists('eg_leave_is_workday')) require_once __DIR__ . '/leave_lib.php';
    $cur = strtotime(substr($cutoffDate, 0, 10));
    if ($cur === false) return $cache[$k] = $cutoffDate;
    $cnt = 0; $guard = 0;
    while ($cnt < $n && $guard++ < 400) {
        $cur = strtotime('-1 day', $cur);
        if (eg_leave_is_workday($db, date('Y-m-d', $cur))) $cnt++;
    }
    return $cache[$k] = date('Y-m-d', $cur);
}}

if (!function_exists('act_card_status')) {
/**
 * 顯示用的狀態鍵（使用者明確要求：結帳開始後才顯示為「需對帳」，這之前不給操作）。
 * 狀態欄位本身（status）的空字串語意不變（還沒有人真的按過），這支只是多算出
 * 「空白期間要顯示成『未到結帳日』還是『需對帳』」——結帳日已到＝可以開始對了。
 */
function act_card_status(PDO $db, string $status, ?string $cutoffDate): string
{
    if ($status !== '') return $status;
    $today = act_today($db);
    if ($cutoffDate && $cutoffDate <= $today) return 'need_recon';
    $ready = act_ready_date($db, $cutoffDate);
    return ($ready && $ready <= $today) ? 'early_recon' : 'not_due';
}}

if (!function_exists('act_is_actionable')) {
/** 結帳日還沒到、且狀態仍空白時，非本頁管理員不可操作任何狀態按鈕 */
function act_is_actionable(PDO $db, array $row, array $perms): bool
{
    if (!empty($perms['canAdmin'])) return true;
    if ((string)($row['status'] ?? '') !== '') return true;
    $today = act_today($db);
    $ready = act_ready_date($db, $row['cutoff_date'] ?? null);
    return $ready !== null && $ready <= $today;
}}

if (!function_exists('act_set_status')) {
/**
 * 設定狀態。使用者明確要求：①狀態按鈕要能跳過順序（如直接從空白按「已送會計」，中間的
 * 「處理中」「已對帳」自動補上與「已送會計」相同的時間，工作天數統計才算得出來）
 * ②跳過順序與否可由管理員在設定關閉 ③往回退（回到較早的狀態）一律僅本頁管理員可做。
 */
function act_set_status(PDO $db, int $trackId, string $toStatus, array $perms, ?string $note = null): array
{
    if (!array_key_exists($toStatus, act_statuses())) return ['success' => false, 'message' => '不合法的狀態'];
    $st = $db->prepare("SELECT * FROM acc_recon_track WHERE id=?");
    $st->execute([$trackId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return ['success' => false, 'message' => '查無此筆追蹤資料，請重新整理'];
    if (!act_is_actionable($db, $row, $perms)) {
        return ['success' => false, 'message' => '結帳日（' . ($row['cutoff_date'] ?: '未定') . '）尚未到，還不能操作狀態'];
    }

    $order  = array_keys(act_statuses());
    $curIdx = act_status_index((string)$row['status']);
    $toIdx  = array_search($toStatus, $order, true);
    if ($toIdx === $curIdx) return ['success' => true, 'message' => '狀態未變動'];

    if (!act_can_set_status($db, $perms, $row['side'], $toStatus)) return ['success' => false, 'message' => '沒有設定此狀態的權限'];

    if ($toIdx > $curIdx) {
        if (empty($perms['canAdmin']) && !act_allow_skip_for($db, $row['side']) && $toIdx > $curIdx + 1) {
            return ['success' => false, 'message' => '目前設定不允許跳過順序，請依序設定狀態'];
        }
    } else {
        if (empty($perms['canAdmin'])) return ['success' => false, 'message' => '沒有回復到較早狀態的權限（僅本頁管理員）'];
    }

    // 退貨折讓還沒按「已確認」不能送會計（該筆退貨已用折讓扣過款，要先確認才不會重複扣或漏扣）
    if ($row['side'] === 'ar' && $toIdx >= array_search('sent_to_acc', $order, true) && strpos((string)$row['party_key'], 'UNM:') !== 0) {
        $todo = aca_unconfirmed_returns($db, (string)$row['party_key'], (string)$row['billing_month']);
        if ($todo) {
            $nos = implode('、', array_map(fn($x) => $x['src_no'], $todo));
            return ['success' => false, 'blocked' => true,
                    'message' => '【' . ($row['party_name'] ?: $row['party_key']) . '】的退貨折讓尚未確認（' . $nos . '），不能「已送會計」。請先雙擊該列開啟明細，在退貨折讓那一列按「已確認」。'];
        }
    }

    $now = date('Y-m-d H:i:s');
    $db->beginTransaction();
    try {
        // 跳過的中間狀態：第一次抵達時間一律補成跟這次實際按下的狀態同一時間
        // （使用者原話：跳過「已對帳」直接按「已送會計」，已對帳日期自動＝已送會計日期）
        if ($toIdx > $curIdx) {
            for ($i = max($curIdx + 1, 0); $i < $toIdx; $i++) {
                $skipStatus = $order[$i];
                $chk = $db->prepare("SELECT COUNT(*) FROM acc_recon_track_status_log WHERE track_id=? AND to_status=?");
                $chk->execute([$trackId, $skipStatus]);
                if ((int)$chk->fetchColumn() === 0) {
                    $db->prepare("INSERT INTO acc_recon_track_status_log (track_id,from_status,to_status,changed_by,changed_by_name,changed_at,note)
                                  VALUES (?,?,?,?,?,?,?)")
                       ->execute([$trackId, $i === 0 ? null : $order[$i - 1], $skipStatus, $perms['uid'] ?? null, $perms['uname'] ?? '', $now, '（跳過，日期自動帶入）']);
                }
            }
        }
        $db->prepare("UPDATE acc_recon_track SET status=?, modified_at=?, modified_by=?, modified_by_name=? WHERE id=?")
           ->execute([$toStatus, $now, $perms['uid'] ?? null, $perms['uname'] ?? '', $trackId]);
        $db->prepare("INSERT INTO acc_recon_track_status_log (track_id,from_status,to_status,changed_by,changed_by_name,changed_at,note)
                      VALUES (?,?,?,?,?,?,?)")
           ->execute([$trackId, $row['status'] !== '' ? $row['status'] : null, $toStatus, $perms['uid'] ?? null, $perms['uname'] ?? '', $now, $note]);
        // 「延到下月對帳」的前面月份：這個月按到已對帳（含）以上時一併跟著（兩個月一起對的帳）
        if ($toIdx >= 1 && $row['side'] === 'ar') {
            $dq = $db->prepare("SELECT id, billing_month, status FROM acc_recon_track
                                WHERE side=? AND party_key=? AND billing_month < ? AND deferred_at IS NOT NULL AND skipped_at IS NULL
                                  AND status IN ('','processing')");
            $dq->execute([$row['side'], $row['party_key'], $row['billing_month']]);
            foreach ($dq->fetchAll(PDO::FETCH_ASSOC) as $d) {
                $db->prepare("UPDATE acc_recon_track SET status=?, modified_at=?, modified_by=?, modified_by_name=? WHERE id=?")
                   ->execute([$toStatus, $now, $perms['uid'] ?? null, $perms['uname'] ?? '', (int)$d['id']]);
                $db->prepare("INSERT INTO acc_recon_track_status_log (track_id,from_status,to_status,changed_by,changed_by_name,changed_at,note)
                              VALUES (?,?,?,?,?,?,?)")
                   ->execute([(int)$d['id'], $d['status'] !== '' ? $d['status'] : null, $toStatus, $perms['uid'] ?? null, $perms['uname'] ?? '', $now, '（延後對帳，隨 ' . $row['billing_month'] . ' 一併對帳）']);
            }
        }
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); return ['success' => false, 'message' => $e->getMessage()]; }
    return ['success' => true, 'message' => '已更新', 'from' => $row['status'], 'to' => $toStatus];
}}

if (!function_exists('act_set_skip')) {
/**
 * 略過／取消略過：此結帳月份不須對這個客戶／廠商的帳。權限＝矩陣的 'skip' 列（本頁管理員永遠可以）。
 * 留紀錄：誰、何時（acc_recon_track.skipped_*，並寫進狀態歷程 to_status=skipped/unskipped）。
 */
function act_set_skip(PDO $db, int $trackId, bool $skip, array $perms, string $reason = ''): array
{
    $st = $db->prepare("SELECT * FROM acc_recon_track WHERE id=?");
    $st->execute([$trackId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return ['success' => false, 'message' => '查無此筆追蹤資料，請重新整理'];
    if (!act_can_set_status($db, $perms, $row['side'], 'skip')) return ['success' => false, 'message' => '沒有略過的權限'];
    $isSkipped = !empty($row['skipped_at']);
    if ($skip && !$isSkipped && (string)$row['status'] !== '') return ['success' => false, 'message' => '已經點選過狀態的不能略過，請重新整理頁面'];
    if ($skip === $isSkipped) return ['success' => true, 'message' => $skip ? '已經是略過狀態' : '本來就沒有略過'];
    $now = date('Y-m-d H:i:s');
    $by = $perms['uid'] ?? null; $byName = $perms['uname'] ?? '';
    $db->beginTransaction();
    try {
        if ($skip) {
            $db->prepare("UPDATE acc_recon_track SET skipped_at=?, skipped_by=?, skipped_by_name=?, skipped_reason=? WHERE id=?")
               ->execute([$now, $by, $byName, $reason !== '' ? mb_substr($reason, 0, 200) : null, $trackId]);
        } else {
            $db->prepare("UPDATE acc_recon_track SET skipped_at=NULL, skipped_by=NULL, skipped_by_name=NULL, skipped_reason=NULL WHERE id=?")
               ->execute([$trackId]);
        }
        $db->prepare("INSERT INTO acc_recon_track_status_log (track_id,from_status,to_status,changed_by,changed_by_name,changed_at,note)
                      VALUES (?,?,?,?,?,?,?)")
           ->execute([$trackId, $row['status'] !== '' ? $row['status'] : null, $skip ? 'skipped' : 'unskipped', $by, $byName, $now, $reason !== '' ? $reason : null]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); return ['success' => false, 'message' => $e->getMessage()]; }
    return ['success' => true, 'message' => $skip ? '已略過' : '已取消略過'];
}}

if (!function_exists('act_allowed_next_statuses')) {
/** 這個人現在可以把這一列按成哪些狀態（前端渲染多顆按鈕用；後端 act_set_status 仍會再驗一次） */
function act_allowed_next_statuses(PDO $db, array $row, array $perms, bool $allowSkip): array
{
    $order  = array_keys(act_statuses());
    $curIdx = act_status_index((string)$row['status']);
    $candidates = $allowSkip ? array_slice($order, $curIdx + 1) : array_slice($order, $curIdx + 1, 1);
    if (!empty($perms['canAdmin'])) return $candidates;
    $matrix = act_role_matrix($db);
    $out = [];
    foreach ($candidates as $s) {
        $allowed = $matrix[$row['side']][$s] ?? [];
        if ((!empty($perms['isPm'])    && in_array('art_pm', $allowed, true)) ||
            (!empty($perms['isSales']) && in_array('art_sales', $allowed, true)) ||
            (!empty($perms['isAcc'])   && in_array('art_acc', $allowed, true))) $out[] = $s;
    }
    return $out;
}}

/* ══════════════════════════════════════════════════════════════════
 * AR / AP 清單（供列表頁用；每列已掛好追蹤狀態）
 * ══════════════════════════════════════════════════════════════════ */
if (!function_exists('act_ar_rows')) {
function act_ar_rows(PDO $db, string $billingMonth): array
{
    act_ensure_schema($db);
    $sum  = acc_ar_summary($db, ['bm_from' => $billingMonth, 'bm_to' => $billingMonth, 'per_page' => 0]);
    $cust = acc_customer_by_name($db);   // 簡稱(含別名) => 完整客戶主檔列（含 settlement_*/need_recon_stmt/recon_provide_by）
    $out = [];
    foreach ($sum['rows'] as $r) {
        $c         = $cust[$r['customer']] ?? null;
        $partyKey  = $r['customer_id'] ? (string)$r['customer_id'] : ('UNM:' . $r['customer']);
        $partyName = $r['customer'] ?: $r['customer_full'];   // 顯示簡稱（使用者指定），全名只在查無簡稱時退回
        $cutoff    = act_cutoff_date_ar($db, $c, $billingMonth);
        $track     = act_track_get_or_create($db, 'ar', $partyKey, $partyName, $billingMonth, $cutoff);
        $owner     = act_owner_for($db, $partyKey, $billingMonth);
        $out[] = [
            'track_id'        => (int)$track['id'],
            'side'            => 'ar',
            'party_key'       => $partyKey,
            'party_id'        => $r['customer_id'],
            'party_short'     => $r['customer'],
            'party_name'      => $partyName,
            'in_master'       => (bool)$r['in_master'],
            'billing_month'   => $billingMonth,
            'cutoff_date'     => $track['cutoff_date'],
            'status'          => $track['status'],
            'card_status'     => act_card_status($db, (string)$track['status'], $track['cutoff_date']),
            'owner_id'        => $owner['owner_id'],
            'owner_name'      => $owner['owner_name'],
            'ship_amt'        => (float)$r['ship_amt'],
            'ret_amt'         => (float)$r['ret_amt'],
            'net_amt'         => (float)$r['net_amt'],
            'tax_amt'         => (float)$r['tax_amt'],
            'total_amt'       => (float)$r['total_amt'],
            'need_recon_stmt' => $c['need_recon_stmt'] ?? null,
            'recon_provide_by'=> $c['recon_provide_by'] ?? null,
            'recon_channels'  => $c['recon_channels'] ?? null,
            'recon_line_contact' => $c['recon_line_contact'] ?? null,
            'billing_note'    => $c['billing_note'] ?? null,
            'settlement_mode' => $c['settlement_mode'] ?? null,
            'settlement_day'  => $c['settlement_day'] ?? null,
            'payment_method'  => $r['payment_method'] ?? null,
            'net_days'        => $r['net_days'] ?? null,
        ];
    }
    // 金額為 0 的出貨單（業務常以 $0 出貨）也算有效出貨：本月有出貨單、但應收彙總沒列出的客戶補列（金額 0）
    $have = array_column($out, 'party_key');
    $zeroIds = act_zero_ship_customer_ids($db, $billingMonth, $cust);
    // 人工新增的對象：系統查無資料而未出現者才補列（金額留空）
    $manualSet = array_flip(act_manual_keys($db, 'ar', $billingMonth));
    // 本帳款月份有折讓單的客戶（折讓視為這個月份要對的項目，即使當月沒有出貨也要出現）
    $allowMap = aca_recon_customer_map($db, $billingMonth);
    $extraKeys = array_values(array_unique(array_merge($zeroIds, array_keys($manualSet), array_map('strval', array_keys($allowMap)))));
    foreach ($extraKeys as $key) {
        $key = (string)$key;
        if (in_array($key, $have, true)) continue;
        $isManual = isset($manualSet[$key]);
        $c = null;
        foreach ($cust as $cc) { if ((string)($cc['customer_id'] ?? '') === $key) { $c = $cc; break; } }
        if (!$c) continue;
        $partyName = $c['customer'] ?: ($c['customer_full'] ?? $key);
        $cutoff    = act_cutoff_date_ar($db, $c, $billingMonth);
        $track     = act_track_get_or_create($db, 'ar', $key, $partyName, $billingMonth, $cutoff);
        $owner     = act_owner_for($db, $key, $billingMonth);
        $out[] = [
            'track_id' => (int)$track['id'], 'side' => 'ar', 'party_key' => $key, 'party_id' => $key,
            'party_short' => $c['customer'], 'party_name' => $partyName, 'in_master' => true, 'manual' => ($isManual && !in_array($key, $zeroIds, true)), 'zero_ship' => in_array($key, $zeroIds, true),
            'billing_month' => $billingMonth, 'cutoff_date' => $track['cutoff_date'], 'status' => $track['status'],
            'card_status' => act_card_status($db, (string)$track['status'], $track['cutoff_date']),
            'owner_id' => $owner['owner_id'], 'owner_name' => $owner['owner_name'],
            'ship_amt' => 0, 'ret_amt' => 0, 'net_amt' => 0, 'tax_amt' => 0, 'total_amt' => 0,
            'need_recon_stmt' => $c['need_recon_stmt'] ?? null, 'recon_provide_by' => $c['recon_provide_by'] ?? null,
            'recon_channels' => $c['recon_channels'] ?? null, 'recon_line_contact' => $c['recon_line_contact'] ?? null, 'billing_note' => $c['billing_note'] ?? null,
            'settlement_mode' => $c['settlement_mode'] ?? null, 'settlement_day' => $c['settlement_day'] ?? null,
            'payment_method' => $c['payment_method'] ?? null, 'net_days' => $c['net_days'] ?? null,
        ];
    }
    return $out;
}}

/* ══════════════════════════════════════════════════════════════════
 * 前月份未對帳提醒（2026-11-17）
 * 2026-09（含）以前已由批次設為已對帳，所以只往前看 2026-10 起、最多 6 個月；
 * 「未對帳」＝狀態空白或處理中，且沒有被略過。
 * ══════════════════════════════════════════════════════════════════ */
if (!defined('ACT_UNRECON_FROM')) define('ACT_UNRECON_FROM', '2026-10');

if (!function_exists('act_prior_months')) {
function act_prior_months(string $bm): array
{
    $out = [];
    for ($i = 1; $i <= 6; $i++) {
        $m = date('Y-m', strtotime($bm . '-01 -' . $i . ' month'));
        if ($m < ACT_UNRECON_FROM) break;
        $out[] = $m;
    }
    return array_reverse($out);
}}

if (!function_exists('act_prior_unrecon_map')) {
/** party_key => [未對帳的前月份…]。前月份從未被開過的話先補建追蹤列（與列表自己的 lazy create 同一支函式） */
function act_prior_unrecon_map(PDO $db, string $side, string $bm): array
{
    $months = act_prior_months($bm);
    if (!$months) return [];
    foreach ($months as $m) {
        $st = $db->prepare("SELECT COUNT(*) FROM acc_recon_track WHERE side=? AND billing_month=?");
        $st->execute([$side, $m]);
        if ((int)$st->fetchColumn() === 0) { try { $side === 'ar' ? act_ar_rows($db, $m) : act_ap_rows($db, $m, false); } catch (Throwable $e) {} }
    }
    $ph = implode(',', array_fill(0, count($months), '?'));
    $st = $db->prepare("SELECT party_key, billing_month FROM acc_recon_track
                        WHERE side=? AND billing_month IN ($ph) AND status IN ('','processing') AND skipped_at IS NULL
                        ORDER BY billing_month");
    $st->execute(array_merge([$side], $months));
    // 追蹤列可能是「當時有單、後來被改到別的帳款月份」而殘留的空列：該月份現在沒有任何資料的對象不算未對帳
    $live = [];
    foreach ($months as $m) {
        try {
            $rows = $side === 'ar' ? act_ar_rows($db, $m) : act_ap_rows($db, $m, false);
            foreach ($rows as $x) $live[$m][(string)$x['party_key']] = true;
        } catch (Throwable $e) { $live[$m] = null; }   // 查詢失敗時退回原判定，不漏提醒
    }
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $m = $r['billing_month'];
        if (array_key_exists($m, $live) && $live[$m] !== null && empty($live[$m][(string)$r['party_key']])) continue;
        $out[(string)$r['party_key']][] = $m;
    }
    return $out;
}}

if (!function_exists('act_prior_months_of')) {
/** 單一對象在 $bm 之前仍未對帳的月份 */
function act_prior_months_of(PDO $db, string $side, string $partyKey, string $bm): array
{
    $months = act_prior_months($bm);
    if (!$months) return [];
    $ph = implode(',', array_fill(0, count($months), '?'));
    $st = $db->prepare("SELECT billing_month FROM acc_recon_track WHERE side=? AND party_key=? AND billing_month IN ($ph)
                        AND status IN ('','processing') AND skipped_at IS NULL ORDER BY billing_month");
    $st->execute(array_merge([$side, $partyKey], $months));
    return $st->fetchAll(PDO::FETCH_COLUMN);
}}

/* ══════════════════════════════════════════════════════════════════
 * 應收獨立標記：給客戶對帳單／客戶提供對帳單／已收款
 * ══════════════════════════════════════════════════════════════════ */
if (!function_exists('act_flag_defs')) {
function act_flag_defs(): array { return ['given' => '給客戶對帳單', 'recv' => '客戶提供對帳單', 'paid' => '已收款']; }}

if (!function_exists('act_flags_map')) {
function act_flags_map(PDO $db, array $trackIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $trackIds))));
    if (!$ids) return [];
    $st = $db->query("SELECT track_id, flag, DATE_FORMAT(flagged_at,'%Y-%m-%d %H:%i') at, by_name FROM acc_recon_track_flag WHERE track_id IN (" . implode(',', $ids) . ")");
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['track_id']][$r['flag']] = ['at' => $r['at'], 'by' => $r['by_name']];
    return $out;
}}

if (!function_exists('act_flag_seed')) {
/** 三個標記按鈕的預設權限（業務、會計）只種一次；之後管理員在「角色權限矩陣」怎麼改都不會被還原 */
function act_flag_seed(PDO $db): void
{
    try {
        if (act_param_get($db, 'flag_matrix_seeded', 0)) return;
        $ins = $db->prepare("INSERT IGNORE INTO acc_recon_track_role_matrix (side,status,role_code) VALUES ('ar',?,?)");
        foreach (['flag_given', 'flag_recv', 'flag_paid'] as $k) foreach (['art_sales', 'art_acc'] as $rc) $ins->execute([$k, $rc]);
        act_param_save($db, 'flag_matrix_seeded', 1, '系統');
    } catch (Throwable $e) {}
}}

if (!function_exists('act_defer_seed')) {
/** 「延到下月對帳」「折讓已確認」的預設權限（業務；折讓確認另給會計）只種一次，管理員之後在角色權限矩陣怎麼改都不會被還原 */
function act_defer_seed(PDO $db): void
{
    try {
        if (act_param_get($db, 'defer_allow_seeded', 0)) return;
        $ins = $db->prepare("INSERT IGNORE INTO acc_recon_track_role_matrix (side,status,role_code) VALUES ('ar',?,?)");
        $ins->execute(['defer', 'art_sales']);
        $ins->execute(['allow_confirm', 'art_sales']);
        $ins->execute(['allow_confirm', 'art_acc']);
        act_param_save($db, 'defer_allow_seeded', 1, '系統');
    } catch (Throwable $e) {}
}}

if (!function_exists('act_set_defer')) {
/**
 * 延到下月對帳／取消延後（僅應收）。權限＝矩陣 'defer' 列（本頁管理員永遠可以）。
 * 只有「還沒開始對帳（空白／處理中）且沒被略過」的才能延後；狀態不動，下個月的明細會連同本月一起顯示（act_prior_months_of）。
 * 下個月把狀態按到已對帳以上時，延後的這個月會一併跟著（act_set_status 內連動）。
 */
function act_set_defer(PDO $db, int $trackId, bool $on, array $perms, string $reason = ''): array
{
    $st = $db->prepare("SELECT * FROM acc_recon_track WHERE id=?");
    $st->execute([$trackId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return ['success' => false, 'message' => '查無此筆追蹤資料，請重新整理'];
    if ($row['side'] !== 'ar') return ['success' => false, 'message' => '延到下月對帳只用於應收'];
    if (!act_can_set_status($db, $perms, 'ar', 'defer')) return ['success' => false, 'message' => '沒有「延到下月對帳」的權限（請洽本頁管理員在「設定 → 角色權限矩陣」勾選）'];
    $isDef = !empty($row['deferred_at']);
    if ($on === $isDef) return ['success' => false, 'message' => $on ? '已經是延後狀態，請重新整理' : '本來就沒有延後，請重新整理'];
    if ($on) {
        if (!in_array((string)$row['status'], ['', 'processing'], true) || !empty($row['skipped_at'])) {
            return ['success' => false, 'message' => '這個月份已經對帳或被略過，不能再延後，請重新整理頁面'];
        }
    }
    $now = date('Y-m-d H:i:s'); $by = $perms['uid'] ?? null; $byName = $perms['uname'] ?? '';
    $db->beginTransaction();
    try {
        if ($on) {
            $db->prepare("UPDATE acc_recon_track SET deferred_at=?, deferred_by=?, deferred_by_name=?, deferred_reason=? WHERE id=?")
               ->execute([$now, $by, $byName, $reason !== '' ? mb_substr($reason, 0, 200) : null, $trackId]);
        } else {
            $db->prepare("UPDATE acc_recon_track SET deferred_at=NULL, deferred_by=NULL, deferred_by_name=NULL, deferred_reason=NULL WHERE id=?")->execute([$trackId]);
        }
        $db->prepare("INSERT INTO acc_recon_track_status_log (track_id,from_status,to_status,changed_by,changed_by_name,changed_at,note)
                      VALUES (?,?,?,?,?,?,?)")
           ->execute([$trackId, $row['status'] !== '' ? $row['status'] : null, $on ? 'deferred' : 'undeferred', $by, $byName, $now, $reason !== '' ? $reason : null]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); return ['success' => false, 'message' => $e->getMessage()]; }
    return ['success' => true, 'message' => $on ? '已標記「延到下月對帳」，下個月的明細會連同本月一起顯示' : '已取消延後'];
}}

if (!function_exists('act_can_flag')) {
/** 這個人能不能按這個標記按鈕：本頁管理員永遠可以，其餘依角色權限矩陣（應收的 flag_* 列） */
function act_can_flag(PDO $db, array $perms, string $flag): bool
{
    return act_can_set_status($db, $perms, 'ar', 'flag_' . $flag);
}}

if (!function_exists('act_flag_set')) {
function act_flag_set(PDO $db, int $trackId, string $flag, bool $on, array $perms): array
{
    if (!isset(act_flag_defs()[$flag])) return ['success' => false, 'message' => '不合法的標記'];
    if (!act_can_flag($db, $perms, $flag)) return ['success' => false, 'message' => '沒有設定此標記的權限（請洽本頁管理員在「設定 → 角色權限矩陣」勾選）'];
    $st = $db->prepare("SELECT id, side, party_name, billing_month FROM acc_recon_track WHERE id=?");
    $st->execute([$trackId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return ['success' => false, 'message' => '查無此筆追蹤資料，請重新整理'];
    if ($row['side'] !== 'ar') return ['success' => false, 'message' => '此標記只用於應收'];
    $st = $db->prepare("SELECT id FROM acc_recon_track_flag WHERE track_id=? AND flag=?");
    $st->execute([$trackId, $flag]);
    $has = (bool)$st->fetchColumn();
    if ($on && $has) return ['success' => false, 'message' => '已經標記過了，請重新整理'];
    if (!$on && !$has) return ['success' => false, 'message' => '已經取消了，請重新整理'];
    if ($on) {
        $db->prepare("INSERT INTO acc_recon_track_flag (track_id,flag,flagged_at,by_id,by_name) VALUES (?,?,NOW(),?,?)")
           ->execute([$trackId, $flag, $perms['uid'] ?? null, $perms['uname'] ?? '']);
    } else {
        $db->prepare("DELETE FROM acc_recon_track_flag WHERE track_id=? AND flag=?")->execute([$trackId, $flag]);
    }
    try {
        $db->prepare("INSERT INTO audit_log (action_type, target_type, target_id, target_name, changes, user_id, operator, created_at) VALUES ('ACC_RECON_FLAG','acc_recon_track',?,?,?,?,?,NOW())")
           ->execute([(string)$trackId, $row['party_name'] . ' ' . $row['billing_month'],
                      json_encode(['changes' => [act_flag_defs()[$flag] => [$on ? '未標記' : '已標記', $on ? '已標記' : '已取消']]], JSON_UNESCAPED_UNICODE),
                      $perms['uid'] ?? null, $perms['uname'] ?? '']);
    } catch (Throwable $e) {}
    return ['success' => true, 'message' => $on ? '已標記「' . act_flag_defs()[$flag] . '」' : '已取消「' . act_flag_defs()[$flag] . '」'];
}}

if (!function_exists('act_zero_ship_customer_ids')) {
/** 該帳款月份內「有出貨單、但金額全為 0」的客戶主檔編號（歸戶與帳款月份判定與應收彙總完全相同） */
function act_zero_ship_customer_ids(PDO $db, string $bm, array $cust): array
{
    try {
        [$scanFrom, $scanTo] = acc_scan_range($bm, $bm);
        $global = acc_global_cutoff($db);
        $st = $db->prepare("SELECT Client_name, Order_date, billing_month_override FROM is_list
                            WHERE ((Order_date BETWEEN ? AND ?) OR (billing_month_override IS NOT NULL AND billing_month_override = ?))
                            AND ABS(Qty * Unit_price) < 0.0001");
        $st->execute([$scanFrom, $scanTo, $bm]);
        $ids = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $name = trim((string)$r['Client_name']);
            $c = $cust[$name] ?? null;
            if ($name === '' || !$c) continue;
            $o = trim((string)$r['billing_month_override']);
            $m = preg_match('/^\d{4}-\d{2}$/', $o) ? $o : acc_bm_for($db, $r['Order_date'], $c, $global);
            if ($m === $bm) $ids[(string)$c['customer_id']] = true;
        }
        return array_keys($ids);
    } catch (Throwable $e) { return []; }
}}

if (!function_exists('act_manual_keys')) {
function act_manual_keys(PDO $db, string $side, string $bm): array
{
    try {
        $st = $db->prepare("SELECT party_key FROM acc_recon_track_manual WHERE side=? AND billing_month=?");
        $st->execute([$side, $bm]);
        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) { return []; }
}}

if (!function_exists('act_party_search')) {
/** 人工新增用：依 ID 或名稱模糊搜尋客戶（ar）／廠商（ap） */
function act_party_search(PDO $db, string $side, string $kw): array
{
    $kw = trim($kw);
    if ($kw === '') return [];
    $like = '%' . $kw . '%';
    if ($side === 'ar') {
        $st = $db->prepare("SELECT customer_id AS id, customer AS short_name, customer_full AS full_name
                            FROM customer_list
                            WHERE COALESCE(is_inactive,0)=0 AND (customer_id LIKE ? OR customer LIKE ? OR customer_full LIKE ?)
                            ORDER BY customer LIMIT 30");
    } else {
        $st = $db->prepare("SELECT maker_id_no AS id, maker_id AS short_name, maker_id_all AS full_name
                            FROM maker_list
                            WHERE COALESCE(status,'')<>'X' AND (maker_id_no LIKE ? OR maker_id LIKE ? OR maker_id_all LIKE ?)
                            ORDER BY maker_id LIMIT 30");
    }
    $st->execute([$like, $like, $like]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}}

if (!function_exists('act_manual_add')) {
function act_manual_add(PDO $db, string $side, string $partyKey, string $bm, int $uid, string $uname): array
{
    if ($side === 'ar') {
        $st = $db->prepare("SELECT customer FROM customer_list WHERE customer_id=? LIMIT 1");
    } else {
        $st = $db->prepare("SELECT maker_id FROM maker_list WHERE maker_id_no=? LIMIT 1");
    }
    $st->execute([$partyKey]);
    if ($st->fetchColumn() === false) return ['success' => false, 'message' => '主檔查無此' . ($side === 'ar' ? '客戶' : '廠商')];
    $db->prepare("INSERT IGNORE INTO acc_recon_track_manual (side,party_key,billing_month,created_at,created_by,created_by_name)
                  VALUES (?,?,?,NOW(),?,?)")->execute([$side, $partyKey, $bm, $uid, $uname]);
    return ['success' => true, 'message' => '已新增'];
}}

if (!function_exists('act_maker_map')) {
function act_maker_map(PDO $db): array
{
    static $m = null;
    if ($m !== null) return $m;
    $m = [];
    try {
        foreach ($db->query("SELECT maker_id_no, maker_id, maker_id_all, settlement_mode, settlement_day, payment_method, net_days, status
                             FROM maker_list")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $m[trim((string)$r['maker_id_no'])] = $r;
        }
    } catch (Throwable $e) {}
    return $m;
}}

if (!function_exists('act_ap_rows')) {
function act_ap_rows(PDO $db, string $billingMonth, bool $includeZero = false): array
{
    act_ensure_schema($db);
    // 把這個廠商這個結帳月的 bill_ym 補齊（只補空值，已有人工覆寫或已算過的不動）
    try { eg_bm_fill($db, ['only_empty' => true]); } catch (Throwable $e) {}

    $ym6 = str_replace('-', '', $billingMonth);
    $st = $db->prepare("
        SELECT t.maker_from,
               COUNT(*)                            AS cnt,
               SUM(COALESCE(t.process_amount,0))    AS amt,
               SUM(COALESCE(t.tax_amount,0))        AS tax
        FROM bom_ing_transfer_log t
        WHERE t.bill_ym = ?" . ($includeZero ? '' : " AND COALESCE(t.process_amount,0) <> 0") . "
        GROUP BY t.maker_from");
    $st->execute([$ym6]);
    $mk = act_maker_map($db);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $id = trim((string)$r['maker_from']);
        $m  = $mk[$id] ?? null;
        $partyKey  = $id !== '' ? $id : 'UNM:unknown';
        $partyName = $m['maker_id'] ?? ($m['maker_id_all'] ?? ($id !== '' ? $id : '（未指定廠商）'));   // 顯示簡稱（使用者指定），全稱只在查無簡稱時退回
        $cutoff    = $id !== '' ? act_cutoff_date_ap($db, $id, $billingMonth) : null;
        $track     = act_track_get_or_create($db, 'ap', $partyKey, $partyName, $billingMonth, $cutoff);
        $amt = (float)$r['amt']; $tax = (float)$r['tax'];
        $out[] = [
            'track_id'       => (int)$track['id'],
            'side'           => 'ap',
            'party_key'      => $partyKey,
            'party_id'       => $id !== '' ? $id : null,
            'party_short'    => $m['maker_id'] ?? $id,
            'party_name'     => $partyName,
            'in_master'      => (bool)$m,
            'billing_month'  => $billingMonth,
            'cutoff_date'    => $track['cutoff_date'],
            'status'         => $track['status'],
            'card_status'    => act_card_status($db, (string)$track['status'], $track['cutoff_date']),
            'cnt'            => (int)$r['cnt'],
            'amount'         => $amt,
            'tax_amount'     => $tax,
            'total_amt'      => $amt + $tax,
            'settlement_mode'=> $m['settlement_mode'] ?? null,
            'settlement_day' => $m['settlement_day'] ?? null,
            'payment_method' => $m['payment_method'] ?? null,
            'net_days'       => $m['net_days'] ?? null,
        ];
    }
    $have = array_column($out, 'party_key');
    foreach (act_manual_keys($db, 'ap', $billingMonth) as $id) {
        if (in_array($id, $have, true) || empty($mk[$id])) continue;
        $m = $mk[$id];
        $partyName = $m['maker_id'] ?? ($m['maker_id_all'] ?? $id);
        $track = act_track_get_or_create($db, 'ap', $id, $partyName, $billingMonth, act_cutoff_date_ap($db, $id, $billingMonth));
        $out[] = [
            'track_id' => (int)$track['id'], 'side' => 'ap', 'party_key' => $id, 'party_id' => $id,
            'party_short' => $m['maker_id'] ?? $id, 'party_name' => $partyName, 'in_master' => true, 'manual' => true,
            'billing_month' => $billingMonth, 'cutoff_date' => $track['cutoff_date'], 'status' => $track['status'],
            'card_status' => act_card_status($db, (string)$track['status'], $track['cutoff_date']),
            'cnt' => 0, 'amount' => 0, 'tax_amount' => 0, 'total_amt' => 0,
            'settlement_mode' => $m['settlement_mode'] ?? null, 'settlement_day' => $m['settlement_day'] ?? null,
            'payment_method' => $m['payment_method'] ?? null, 'net_days' => $m['net_days'] ?? null,
        ];
    }
    // 固定對帳廠商：該結帳月份在有效期間內者，沒有移轉單據也固定列出（已出現的不重複）
    $have = array_column($out, 'party_key');
    foreach (act_fixed_keys($db, 'ap', $billingMonth) as $id) {
        if (in_array($id, $have, true) || empty($mk[$id])) continue;
        $m = $mk[$id];
        $partyName = $m['maker_id'] ?? ($m['maker_id_all'] ?? $id);
        $track = act_track_get_or_create($db, 'ap', $id, $partyName, $billingMonth, act_cutoff_date_ap($db, $id, $billingMonth));
        $out[] = [
            'track_id' => (int)$track['id'], 'side' => 'ap', 'party_key' => $id, 'party_id' => $id,
            'party_short' => $m['maker_id'] ?? $id, 'party_name' => $partyName, 'in_master' => true, 'fixed' => true,
            'billing_month' => $billingMonth, 'cutoff_date' => $track['cutoff_date'], 'status' => $track['status'],
            'card_status' => act_card_status($db, (string)$track['status'], $track['cutoff_date']),
            'cnt' => 0, 'amount' => 0, 'tax_amount' => 0, 'total_amt' => 0,
            'settlement_mode' => $m['settlement_mode'] ?? null, 'settlement_day' => $m['settlement_day'] ?? null,
            'payment_method' => $m['payment_method'] ?? null, 'net_days' => $m['net_days'] ?? null,
        ];
    }
    return $out;
}}

if (!function_exists('act_fixed_keys')) {
/** 某結帳月份有效的固定對帳對象：start_month <= 月份 且（未停用 或 月份 < 停用月份） */
function act_fixed_keys(PDO $db, string $side, string $bm): array
{
    try {
        $st = $db->prepare("SELECT DISTINCT party_key FROM acc_recon_fixed_party
                            WHERE side=? AND start_month<=? AND (stop_month IS NULL OR ?<stop_month)");
        $st->execute([$side, $bm, $bm]);
        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) { return []; }
}}

if (!function_exists('act_fixed_list')) {
function act_fixed_list(PDO $db, string $side): array
{
    $mk = act_maker_map($db);
    $st = $db->prepare("SELECT id, party_key, start_month, stop_month, created_by_name, stopped_by_name FROM acc_recon_fixed_party WHERE side=? ORDER BY (stop_month IS NOT NULL), id DESC");
    $st->execute([$side]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) { $m = $mk[$r['party_key']] ?? null; $r['party_name'] = $m['maker_id'] ?? ($m['maker_id_all'] ?? $r['party_key']); }
    return $rows;
}}

if (!function_exists('act_fixed_add')) {
function act_fixed_add(PDO $db, string $partyKey, string $startMonth, int $uid, string $uname): array
{
    if (!preg_match('/^\d{4}-\d{2}$/', $startMonth)) return ['success' => false, 'message' => '開始年月格式不正確'];
    $mk = act_maker_map($db);
    if (empty($mk[$partyKey])) return ['success' => false, 'message' => '主檔查無此廠商'];
    $st = $db->prepare("SELECT COUNT(*) FROM acc_recon_fixed_party WHERE side='ap' AND party_key=? AND stop_month IS NULL");
    $st->execute([$partyKey]);
    if ((int)$st->fetchColumn() > 0) return ['success' => false, 'message' => '此廠商已在固定對帳名單中（啟用中）'];
    $db->prepare("INSERT INTO acc_recon_fixed_party (side,party_key,start_month,created_at,created_by,created_by_name) VALUES ('ap',?,?,NOW(),?,?)")
       ->execute([$partyKey, $startMonth, $uid, $uname]);
    return ['success' => true, 'message' => '已加入固定對帳廠商'];
}}

if (!function_exists('act_fixed_stop')) {
/** 停用：從按下停用的當月起不再出現（之前的月份不受影響） */
function act_fixed_stop(PDO $db, int $id, string $uname): array
{
    $ym = substr(act_today($db), 0, 7);
    $st = $db->prepare("SELECT start_month FROM acc_recon_fixed_party WHERE id=? AND stop_month IS NULL");
    $st->execute([$id]);
    $sm = $st->fetchColumn();
    if ($sm === false) return ['success' => false, 'message' => '找不到啟用中的設定'];
    if ($ym < (string)$sm) $ym = (string)$sm;   // 尚未開始就停用＝等同不出現
    $db->prepare("UPDATE acc_recon_fixed_party SET stop_month=?, stopped_at=NOW(), stopped_by_name=? WHERE id=?")->execute([$ym, $uname, $id]);
    return ['success' => true, 'message' => '已停用，' . $ym . ' 起不再出現'];
}}

/* ══════════════════════════════════════════════════════════════════
 * 結帳日快速修改＋修改紀錄＋快速復原
 * ══════════════════════════════════════════════════════════════════ */
if (!function_exists('act_settle_quick_edit')) {
/**
 * 在本頁直接改客戶/廠商的結帳模式或固定結帳日，會連動寫回 customer_list/maker_list
 * （與主檔管理共用同一組欄位，不另存一份），並留下修改紀錄供「快速復原」。
 */
function act_settle_quick_edit(PDO $db, string $targetType, string $targetId, array $fields, array $perms): array
{
    if (!in_array($targetType, ['customer', 'maker'], true)) return ['success' => false, 'message' => '不合法的對象類型'];
    $table = $targetType === 'customer' ? 'customer_list' : 'maker_list';
    $idCol = $targetType === 'customer' ? 'customer_id' : 'maker_id_no';
    $allow = ['settlement_mode' => true, 'settlement_day' => true];

    $st = $db->prepare("SELECT settlement_mode, settlement_day FROM {$table} WHERE {$idCol}=?");
    $st->execute([$targetId]);
    $old = $st->fetch(PDO::FETCH_ASSOC);
    if (!$old) return ['success' => false, 'message' => '找不到此對象'];

    $sets = []; $vals = []; $logs = [];
    foreach ($fields as $f => $v) {
        if (!isset($allow[$f])) continue;
        $newVal = ($f === 'settlement_day') ? (($v === '' || $v === null) ? null : (int)$v) : trim((string)$v);
        $oldVal = $old[$f];
        if ((string)$oldVal === (string)$newVal) continue;
        $sets[] = "{$f}=?"; $vals[] = $newVal;
        $logs[] = ['field' => $f, 'old' => $oldVal, 'new' => $newVal];
    }
    if (!$sets) return ['success' => true, 'message' => '未變動'];

    $db->beginTransaction();
    try {
        $vals[] = $targetId;
        $db->prepare("UPDATE {$table} SET " . implode(',', $sets) . ", Modified_By=?, Modified_At=NOW() WHERE {$idCol}=?")
           ->execute(array_merge(array_slice($vals, 0, -1), [$perms['uid'] ?? null, $targetId]));
        $ins = $db->prepare("INSERT INTO acc_recon_track_change_log
                              (target_type,target_id,field,old_value,new_value,changed_by,changed_by_name,changed_at)
                              VALUES (?,?,?,?,?,?,?,NOW())");
        foreach ($logs as $l) {
            $ins->execute([$targetType, $targetId, $l['field'], $l['old'], $l['new'], $perms['uid'] ?? null, $perms['uname'] ?? '']);
        }
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); return ['success' => false, 'message' => $e->getMessage()]; }
    return ['success' => true, 'message' => '已更新', 'changed' => $logs];
}}

if (!function_exists('act_settle_last_edit_map')) {
/** 結帳日最後一次修改（含復原）：target_type|target_id => ['by'=>姓名,'at'=>'Y-m-d']；只看 settlement_mode/day 兩欄 */
function act_settle_last_edit_map(PDO $db, string $targetType): array
{
    $out = [];
    try {
        $st = $db->prepare("SELECT l.target_id, COALESCE(NULLIF(u.user_cname,''), l.changed_by_name) AS nm, DATE_FORMAT(l.changed_at,'%Y-%m-%d') AS d
                            FROM acc_recon_track_change_log l
                            JOIN (SELECT target_id, MAX(id) AS mid FROM acc_recon_track_change_log
                                  WHERE target_type=? AND field IN ('settlement_mode','settlement_day') GROUP BY target_id) x ON x.mid = l.id
                            LEFT JOIN user u ON u.id = l.changed_by");
        $st->execute([$targetType]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string)$r['target_id']] = ['by' => (string)$r['nm'], 'at' => (string)$r['d']];
    } catch (Throwable $e) {}
    return $out;
}}

if (!function_exists('act_settle_revert')) {
function act_settle_revert(PDO $db, int $logId, array $perms): array
{
    $st = $db->prepare("SELECT * FROM acc_recon_track_change_log WHERE id=?");
    $st->execute([$logId]);
    $log = $st->fetch(PDO::FETCH_ASSOC);
    if (!$log) return ['success' => false, 'message' => '查無此筆紀錄'];
    if ((int)$log['reverted'] === 1) return ['success' => false, 'message' => '這筆已經復原過了'];
    $table = $log['target_type'] === 'customer' ? 'customer_list' : 'maker_list';
    $idCol = $log['target_type'] === 'customer' ? 'customer_id' : 'maker_id_no';

    $db->beginTransaction();
    try {
        $db->prepare("UPDATE {$table} SET {$log['field']}=?, Modified_By=?, Modified_At=NOW() WHERE {$idCol}=?")
           ->execute([$log['old_value'], $perms['uid'] ?? null, $log['target_id']]);
        $db->prepare("UPDATE acc_recon_track_change_log SET reverted=1 WHERE id=?")->execute([$logId]);
        $db->prepare("INSERT INTO acc_recon_track_change_log
                      (target_type,target_id,field,old_value,new_value,changed_by,changed_by_name,changed_at,revert_of_id)
                      VALUES (?,?,?,?,?,?,?,NOW(),?)")
           ->execute([$log['target_type'], $log['target_id'], $log['field'], $log['new_value'], $log['old_value'],
                      $perms['uid'] ?? null, $perms['uname'] ?? '', $logId]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); return ['success' => false, 'message' => $e->getMessage()]; }
    return ['success' => true, 'message' => '已復原'];
}}

if (!function_exists('act_change_log_list')) {
function act_change_log_list(PDO $db, string $targetType, string $targetId, int $limit = 20): array
{
    $limit = ($limit > 0 && $limit <= 200) ? $limit : 20;
    $st = $db->prepare("SELECT l.*, u.user_cname AS changed_by_cname
                        FROM acc_recon_track_change_log l LEFT JOIN user u ON u.id=l.changed_by
                        WHERE l.target_type=? AND l.target_id=? ORDER BY l.changed_at DESC LIMIT {$limit}");
    $st->execute([$targetType, $targetId]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}}

/* ══════════════════════════════════════════════════════════════════
 * 工作天數統計設定（system_parameters，比照 order_analysis_lib 的做法，不建表）
 * ══════════════════════════════════════════════════════════════════ */
if (!function_exists('act_param_get')) {
function act_param_get(PDO $db, string $key, $default)
{
    try {
        $st = $db->prepare("SELECT param_value FROM system_parameters WHERE param_group=? AND param_key=? LIMIT 1");
        $st->execute([ACT_PARAM_GROUP, $key]);
        $v = $st->fetchColumn();
        if ($v === false || $v === null || $v === '') return $default;
        $d = json_decode((string)$v, true);
        return $d === null ? $default : $d;
    } catch (Throwable $e) { return $default; }
}}
if (!function_exists('act_param_save')) {
function act_param_save(PDO $db, string $key, $val, string $by = ''): void
{
    $json = json_encode($val, JSON_UNESCAPED_UNICODE);
    $st = $db->prepare("SELECT id FROM system_parameters WHERE param_group=? AND param_key=? LIMIT 1");
    $st->execute([ACT_PARAM_GROUP, $key]);
    $rid = $st->fetchColumn();
    if ($rid) {
        $db->prepare("UPDATE system_parameters SET param_value=?, updated_by=?, updated_at=NOW() WHERE id=?")->execute([$json, $by, $rid]);
    } else {
        $db->prepare("INSERT INTO system_parameters (param_group,param_key,param_value,description,updated_by,updated_at)
                      VALUES (?,?,?,?,?,NOW())")->execute([ACT_PARAM_GROUP, $key, $json, '對帳進度追蹤設定', $by]);
    }
}}

if (!function_exists('act_workday_groups')) {
function act_workday_groups(PDO $db): array
{
    $def = [
        ['label' => '結帳日→已送會計', 'from' => 'cutoff_date', 'to' => 'sent_to_acc'],
        ['label' => '已送會計→會計已處理', 'from' => 'sent_to_acc', 'to' => 'acc_done'],
    ];
    return act_param_get($db, 'workday_groups', $def);
}}
if (!function_exists('act_workday_groups_save')) {
function act_workday_groups_save(PDO $db, array $groups, string $by): array
{
    $anchors = array_keys(act_anchors());
    $clean = [];
    foreach ($groups as $g) {
        $label = trim((string)($g['label'] ?? ''));
        $from = (string)($g['from'] ?? ''); $to = (string)($g['to'] ?? '');
        if ($label === '' || !in_array($from, $anchors, true) || !in_array($to, $anchors, true)) continue;
        $clean[] = ['label' => $label, 'from' => $from, 'to' => $to];
    }
    act_param_save($db, 'workday_groups', $clean, $by);
    return $clean;
}}

/* ══════════════════════════════════════════════════════════════════
 * 工作天數統計計算
 * ══════════════════════════════════════════════════════════════════ */
if (!function_exists('act_anchor_date')) {
function act_anchor_date(array $row, array $statusFirstTime, string $anchor): ?string
{
    if ($anchor === 'cutoff_date') return $row['cutoff_date'] ?: null;
    $t = $statusFirstTime[$anchor] ?? null;
    return $t ? substr($t, 0, 10) : null;
}}

if (!function_exists('act_workday_stats')) {
/** $period = ['start'=>Y-m-d,'end'=>Y-m-d]（依 billing_month 落在這段期間內篩選） */
function act_workday_stats(PDO $db, string $side, array $period, array $groups): array
{
    $bmFrom = substr($period['start'], 0, 7);
    $bmTo   = substr($period['end'], 0, 7);
    $st = $db->prepare("SELECT * FROM acc_recon_track WHERE side=? AND billing_month BETWEEN ? AND ?");
    $st->execute([$side, $bmFrom, $bmTo]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return ['groups' => array_map(fn($g) => array_merge($g, ['count' => 0, 'avg' => null, 'min' => null, 'max' => null]), $groups), 'total_track' => 0];

    $ids = array_column($rows, 'id');
    $logMap = [];
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st2 = $db->prepare("SELECT track_id, to_status, MIN(changed_at) AS t
                             FROM acc_recon_track_status_log WHERE track_id IN ($in) GROUP BY track_id, to_status");
        $st2->execute($ids);
        foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $r) $logMap[$r['track_id']][$r['to_status']] = $r['t'];
    }

    $out = [];
    foreach ($groups as $g) {
        $vals = [];
        foreach ($rows as $row) {
            $fromD = act_anchor_date($row, $logMap[$row['id']] ?? [], $g['from']);
            $toD   = act_anchor_date($row, $logMap[$row['id']] ?? [], $g['to']);
            if (!$fromD || !$toD || $toD < $fromD) continue;
            $vals[] = kpi_as_workdays_inclusive($db, $fromD, $toD);
        }
        $out[] = array_merge($g, [
            'count' => count($vals),
            'avg'   => $vals ? round(array_sum($vals) / count($vals), 1) : null,
            'min'   => $vals ? min($vals) : null,
            'max'   => $vals ? max($vals) : null,
        ]);
    }
    return ['groups' => $out, 'total_track' => count($rows)];
}}

if (!function_exists('act_period_status_counts')) {
/**
 * 這段期間（依 billing_month）各「顯示用狀態」(card_status) 的筆數，給 KPI 卡/圓餅用。
 * 跟清單那邊 act_card_status() 同一套判定：空白狀態要再依結帳日拆成「未到結帳日」／「需對帳」。
 */
function act_period_status_counts(PDO $db, string $side, array $period): array
{
    $bmFrom = substr($period['start'], 0, 7);
    $bmTo   = substr($period['end'], 0, 7);
    $out = array_merge(['not_due' => 0, 'early_recon' => 0, 'need_recon' => 0], array_fill_keys(array_keys(act_statuses()), 0));
    try {
        $today = act_today($db);
        $st = $db->prepare("SELECT status, cutoff_date, skipped_at FROM acc_recon_track WHERE side=? AND billing_month BETWEEN ? AND ?");
        $st->execute([$side, $bmFrom, $bmTo]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!empty($r['skipped_at'])) { $out['skipped'] = ($out['skipped'] ?? 0) + 1; continue; }
            $key = ($r['status'] !== '') ? $r['status'] : act_card_status($db, '', $r['cutoff_date']);
            $out[$key] = ($out[$key] ?? 0) + 1;
        }
    } catch (Throwable $e) {}
    return $out;
}}

if (!function_exists('act_years')) {
/** 畫面年度下拉：出貨與加工移轉憑單實際涵蓋的年度，至少含今年 */
function act_years(PDO $db): array
{
    $years = [];
    try {
        foreach ($db->query("SELECT DISTINCT YEAR(Order_date) y FROM is_list WHERE Order_date IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $y) $years[(int)$y] = true;
        foreach ($db->query("SELECT DISTINCT YEAR(transfer_date) y FROM bom_ing_transfer_log WHERE transfer_date IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $y) $years[(int)$y] = true;
    } catch (Throwable $e) {}
    $years[(int)date('Y')] = true;
    $years[(int)date('Y') + 1] = true;
    $out = array_keys($years);
    rsort($out);
    return $out;
}}

if (!function_exists('act_insights')) {
/** 自動分析：本期 vs 上一期的工作天數變化、卡關提醒 */
function act_insights(PDO $db, string $side, array $period, array $prevPeriod, array $groups): array
{
    $out = [];
    $cur  = act_workday_stats($db, $side, $period, $groups);
    $prev = act_workday_stats($db, $side, $prevPeriod, $groups);
    foreach ($cur['groups'] as $i => $g) {
        $p = $prev['groups'][$i] ?? null;
        if ($g['avg'] === null) continue;
        if ($p && $p['avg'] !== null) {
            $diff = round($g['avg'] - $p['avg'], 1);
            if (abs($diff) >= 0.5) {
                $out[] = [
                    'level'  => ($diff > 0) ? 'warn' : 'good',
                    'title'  => $g['label'] . '：平均工作天數' . ($diff > 0 ? '上升' : '下降'),
                    'detail' => "本期平均 {$g['avg']} 天，上一期 {$p['avg']} 天，差 " . ($diff > 0 ? '+' : '') . $diff . ' 天（本期 ' . $g['count'] . ' 筆、上期 ' . $p['count'] . ' 筆）',
                ];
            }
        } elseif ($g['count'] > 0) {
            $out[] = ['level' => 'info', 'title' => $g['label'] . '：本期平均 ' . $g['avg'] . ' 天', 'detail' => '上一期沒有可比較的資料（' . $g['count'] . ' 筆）'];
        }
    }
    $counts = act_period_status_counts($db, $side, $period);
    $needRecon = $counts['need_recon'] ?? 0;
    if ($needRecon > 0) {
        $out[] = ['level' => 'warn', 'title' => '尚有 ' . $needRecon . ' 筆已到結帳日但還沒有人開始處理', 'detail' => '這段期間內已經可以對帳，但還沒有人按下任何狀態按鈕'];
    }
    return $out;
}}

/* ══════════════════════════════════════════════════════════════════
 * 修改紀錄（跨對象彙總，供獨立「修改紀錄」分頁用）
 * ══════════════════════════════════════════════════════════════════ */
if (!function_exists('act_change_log_list_all')) {
function act_change_log_list_all(PDO $db, array $f): array
{
    $where = []; $args = [];
    $type = (string)($f['target_type'] ?? '');
    if (in_array($type, ['customer', 'maker'], true)) { $where[] = 'l.target_type=?'; $args[] = $type; }
    $kw = trim((string)($f['kw'] ?? ''));
    if ($kw !== '') {
        $where[] = '(l.target_id LIKE ? OR cl.customer LIKE ? OR cl.customer_full LIKE ? OR mk.maker_id LIKE ? OR mk.maker_id_all LIKE ?)';
        $like = '%' . $kw . '%';
        array_push($args, $like, $like, $like, $like, $like);
    }
    $sql = "SELECT l.*, u.user_cname AS changed_by_cname,
                   COALESCE(cl.customer, cl.customer_full, mk.maker_id, mk.maker_id_all, l.target_id) AS target_name
            FROM acc_recon_track_change_log l
            LEFT JOIN user u ON u.id=l.changed_by
            LEFT JOIN customer_list cl ON l.target_type='customer' AND cl.customer_id=l.target_id
            LEFT JOIN maker_list mk ON l.target_type='maker' AND mk.maker_id_no=l.target_id"
          . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
          . ' ORDER BY l.changed_at DESC';
    $st = $db->prepare($sql);
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $total = count($rows);
    $perPage = (int)($f['per_page'] ?? 20);
    if ($perPage <= 0) return ['rows' => $rows, 'total' => $total, 'page' => 1, 'per_page' => 0];
    $page = max(1, (int)($f['page'] ?? 1));
    return ['rows' => array_slice($rows, ($page - 1) * $perPage, $perPage), 'total' => $total, 'page' => $page, 'per_page' => $perPage];
}}

/* ══════════════════════════════════════════════════════════════════
 * 應收負責人（候選名單由管理員在設定頁挑部門→選人建立；清單可批次指派）
 * ══════════════════════════════════════════════════════════════════ */
if (!function_exists('act_dept_list')) {
function act_dept_list(PDO $db): array
{
    try {
        return $db->query("SELECT id, name, parent_id FROM department ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { return []; }
}}
if (!function_exists('act_dept_people')) {
function act_dept_people(PDO $db, int $deptId): array
{
    if ($deptId <= 0 || !function_exists('eg_people_list')) return [];
    return eg_people_list($db, ['dept_ids' => [$deptId]]);
}}
if (!function_exists('act_owner_pool_list')) {
function act_owner_pool_list(PDO $db): array
{
    try {
        return $db->query("SELECT * FROM acc_recon_track_owner_pool ORDER BY dept_name, user_name")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { return []; }
}}
if (!function_exists('act_owner_pool_add')) {
function act_owner_pool_add(PDO $db, int $userId, string $userName, ?int $deptId, ?string $deptName, array $perms): array
{
    if ($userId <= 0) return ['success' => false, 'message' => '缺少人員'];
    $db->prepare("INSERT INTO acc_recon_track_owner_pool (user_id,user_name,dept_id,dept_name,added_by,added_by_name,added_at)
                  VALUES (?,?,?,?,?,?,NOW())
                  ON DUPLICATE KEY UPDATE user_name=VALUES(user_name), dept_id=VALUES(dept_id), dept_name=VALUES(dept_name)")
       ->execute([$userId, $userName, $deptId, $deptName, $perms['uid'] ?? null, $perms['uname'] ?? '']);
    return ['success' => true];
}}
if (!function_exists('act_owner_pool_remove')) {
function act_owner_pool_remove(PDO $db, int $id): array
{
    $db->prepare("DELETE FROM acc_recon_track_owner_pool WHERE id=?")->execute([$id]);
    return ['success' => true];
}}
if (!function_exists('act_owner_assign_map')) {
/**
 * 負責人指派歷程：party_key => 依 effective_from 新到舊排序的列表。
 * 靜態快取只活在單一請求內（act_ar_rows 一次列表會呼叫很多次 act_owner_for，
 * 這裡先批次撈一次，避免每個客戶各查一次 DB）。
 */
function act_owner_assign_map(PDO $db): array
{
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = [];
    try {
        $rows = $db->query("SELECT party_key, owner_id, owner_name, effective_from
                            FROM acc_recon_track_owner_assign ORDER BY effective_from DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) $cache[$r['party_key']][] = $r;
    } catch (Throwable $e) {}
    return $cache;
}}
if (!function_exists('act_owner_for')) {
/** 某客戶在某結帳月份的有效負責人＝該月（含）之前最新一筆指派；沒有任何指派過就是未指派 */
function act_owner_for(PDO $db, string $partyKey, string $billingMonth): array
{
    foreach (act_owner_assign_map($db)[$partyKey] ?? [] as $r) {
        if ($r['effective_from'] <= $billingMonth) {
            return ['owner_id' => $r['owner_id'] ? (int)$r['owner_id'] : null, 'owner_name' => $r['owner_name']];
        }
    }
    return ['owner_id' => null, 'owner_name' => null];
}}

if (!function_exists('act_owner_set_batch')) {
/**
 * 批次指派負責人（目前僅應收使用；AP 的 track_id 若誤送一併忽略不處理）。
 * 使用者明確要求：「負責人的設定由設定日期往後自動＝相同設定，不往前更改設定」——
 * 不是直接改掉某一列的負責人欄位，而是在「指派當下正在看的那個結帳月份」插入一筆新的
 * 指派歷程，該月（含）以後都沿用這筆，該月之前的月份維持原本已經生效的指派不受影響。
 */
function act_owner_set_batch(PDO $db, array $trackIds, ?int $ownerId, ?string $ownerName, array $perms): array
{
    $trackIds = array_values(array_filter(array_map('intval', $trackIds)));
    if (!$trackIds) return ['success' => false, 'message' => '沒有選取任何列'];
    $in = implode(',', array_fill(0, count($trackIds), '?'));
    $st = $db->prepare("SELECT id, party_key, billing_month FROM acc_recon_track WHERE id IN ($in) AND side='ar'");
    $st->execute($trackIds);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return ['success' => false, 'message' => '沒有選取任何應收列'];

    $now = date('Y-m-d H:i:s');
    $ins = $db->prepare("INSERT INTO acc_recon_track_owner_assign
                         (party_key, owner_id, owner_name, effective_from, created_by, created_by_name, created_at)
                         VALUES (?,?,?,?,?,?,?)");
    // 同一批可能選了同一個客戶在同一個月份（理論上清單一個客戶一個月只有一列，仍保險去重）
    $seen = [];
    foreach ($rows as $r) {
        $key = $r['party_key'] . '|' . $r['billing_month'];
        if (isset($seen[$key])) continue;
        $seen[$key] = true;
        $ins->execute([$r['party_key'], $ownerId ?: null, $ownerId ? $ownerName : null, $r['billing_month'],
                        $perms['uid'] ?? null, $perms['uname'] ?? '', $now]);
    }
    return ['success' => true, 'updated' => count($seen)];
}}
