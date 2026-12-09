<?php
/**
 * 內部稽核（2-GM-06）共用庫
 * ------------------------------------------------------------------
 * 一頁控管整個內稽流程，涵蓋六份 AS 表單：
 *   2-GM-06-01 內部稽核計劃表      年度 月份×部門 ○計畫／◎實際
 *   2-GM-06-02 稽核通知單          每次稽核一張（稽核件號、稽核員、受稽單位、陪檢員、結束會議）
 *   2-GM-06-03 績效執行稽核查檢表  半年一張，題目自動帶 KPI 指標（kpi_as_indicator）
 *   2-GM-06-04 AS稽核查檢表        題目自動帶 AS9100 條文題庫（ia_as_clause）
 *   2-GM-06-06 系統稽核紀錄表      題目自動帶 AS 文件表單清單（as_document）
 *   2-GM-06-07 內稽不符合通知單    IA 編號，三方分段填寫
 *   2-GM-06-08 稽核報告表          年度彙總，缺點數與缺點記錄自動由 IA 單算出
 * 會議紀錄（事前／結束會議）不重複建立，一律走既有 views/ADM/meeting_record.php。
 *
 * 使用者決策（2026-08-25 以 AskUserQuestion 拍板）：
 *   ①不符合通知單自建 IA 單（不併入 CAR），CAR 仍可互相連結
 *   ②三張查檢表題目全部自動帶＋可勾選要查哪幾項
 *   ③會議＝自動建 meeting_record 草稿再新分頁開啟（meeting_record.php?id=）
 *   ④IA 開立即發通知，並在要求完成期限前 N 天與逾期時自動提醒
 *   ⑤IA 分段鎖定（稽核員段／受稽單位段／驗證段），但稽核員可「代填」且留紀錄
 *   ⑥稽核報告表全自動彙總，預定完成改善時間與補充文字可人工調整
 *   ⑦年度計畫表「○計畫」手動排定，「◎實際」由該月是否真的執行稽核自動判定
 *   ⑧單位主管簽核時要能填「核示」
 */

require_once __DIR__ . '/org_role_lib.php';
require_once __DIR__ . '/approval_lib.php';
require_once __DIR__ . '/delegate_lib.php';
require_once __DIR__ . '/asdoc_lib.php';
require_once __DIR__ . '/people_lib.php';
require_once __DIR__ . '/position_history_lib.php';
require_once __DIR__ . '/date_fmt_lib.php';

/** AS 文件綁定模組代碼（asdoc_lib）——一份表單一個代碼，設定值只存 as_document.id */
const IA_ASDOC_MODULES = [
    'plan'   => ['module' => 'ia_plan',   'label' => '內部稽核計劃表',     'fallback' => '2-GM-06-01'],
    'case'   => ['module' => 'ia_case',   'label' => '稽核通知單',         'fallback' => '2-GM-06-02'],
    'kpi'    => ['module' => 'ia_kpi',    'label' => '績效執行稽核查檢表', 'fallback' => '2-GM-06-03'],
    'as'     => ['module' => 'ia_as',     'label' => 'AS稽核查檢表',       'fallback' => '2-GM-06-04'],
    'system' => ['module' => 'ia_system', 'label' => '系統稽核紀錄表',     'fallback' => '2-GM-06-06'],
    'nc'     => ['module' => 'ia_nc',     'label' => '內稽不符合通知單',   'fallback' => '2-GM-06-07'],
    'report' => ['module' => 'ia_report', 'label' => '稽核報告表',         'fallback' => '2-GM-06-08'],
    // 產品型態稽核表是文管中心 2-DC 的表單，但程序書 2-DC-03 明訂由品保「於年度內稽時實施」，
    // 所以它的線上版做在內稽裡（2026-09-22 使用者拍板：入口只放內稽）。
    'type'   => ['module' => 'ia_type',   'label' => '產品型態稽核表',     'fallback' => '2-DC-03-02'],
];

/** 查檢表種類 → 顯示名稱／AS 綁定鍵。新增種類只要加在這裡（鐵律4：不在別處再寫一份對照） */
const IA_CHECK_KINDS = [
    'as'     => ['label' => 'AS稽核查檢表',       'asdoc' => 'as'],
    'system' => ['label' => '系統稽核紀錄表',     'asdoc' => 'system'],
    'kpi'    => ['label' => '績效執行稽核查檢表', 'asdoc' => 'kpi'],
    'type'   => ['label' => '產品型態稽核表',     'asdoc' => 'type'],
];

/* AS稽核查檢表＝**全自動、內容一律唯讀**（2026-09-22 使用者要求）。
   合格／不合格、所見證據或建議、備註全部由系統依「系統稽核紀錄表」自動帶入
   （ia_as_apply_system_result()），不提供人工填寫、不提供增刪項目，
   要開不符合通知單也一律回到系統稽核紀錄表那一張去開（那邊本來就有這個功能）。
   前端把欄位反灰，這裡用同一條規則再擋一次（鐵律8）；訊息只有一份，避免兩邊說法不一樣。 */
const IA_AS_READONLY_MSG = 'AS稽核查檢表的內容由系統自動判定帶入，不提供人工修改或增刪項目；'
    . '要更新判定請用「重新自動判定」重新選一次來源的系統稽核紀錄表。';

/** 不符合類型（紙本用語）。值存 DB，顯示一律查這裡 */
const IA_NC_TYPES = [
    'major'   => '主要缺失',
    'minor'   => '次要缺失',
    'observe' => '觀察事項',
];

/** IA 單階段：誰能填哪一段 */
const IA_NC_STAGES = [
    'issued'   => '待受稽單位回覆',
    'replied'  => '待稽核組長驗證',
    'verified' => '待管理代表意見',
    'closed'   => '已結案',
];

const IA_SETTING_GROUP = 'INTERNAL_AUDIT';
const IA_SETTING_KEYS  = [
    'ia_remind_days',
    'ia_stamp_tpl_id',
    'ia_sign_approve',
    'ia_sign_review',
    'ia_meeting_pre_subject',
    'ia_meeting_end_subject',
    // 新增通知單時自動帶入的會議地點（2026-09-21 使用者回報「第2次的會議地點沒有顯示」：
    // 不是列印漏印，是那張單的 end_meet_place 本來就空的——每開一張都要重打，忘了就印不出來）
    'ia_meeting_place',
    'ia_case_remark_tpl',
    'ia_unit_escorts',    // 各受稽單位的預設陪檢員 JSON {受稽單位代表部門id:[職務鍵 uid:deptId:posId]}（新增通知單時自動帶入）
    'ia_auto_sign',
    'ia_report_notify',   // 稽核報告表送出後要通知誰：[{dept_id, position_id}] JSON（管理員設定）
    'ia_extra_years',     // 管理員登記「要補資料的舊年度」JSON 陣列（選單只列有資料的年度＋今年明年＋這裡登記的）
    'ia_auto_sign_case',  // 稽核通知單按下「完成」時要不要直接簽完（與年度計畫表的 ia_auto_sign 分開設定）
    'ia_dqa_item_doc',    // 資料稽核的檢核項目 → AS 文件 id 對照（JSON 物件；決定開 IA 單時帶哪個受稽單位與違反條文）
    // 產品型態稽核表的抽樣設定（2026-09-22）：預設抽幾筆／排除哪些客戶／排除哪些料號。
    // 排除清單**只存 id**（客戶是 char(11) 文字、料號是 d_setting.d_id），名稱一律即時查主檔。
    'ia_type_sample_n',
    'ia_type_excl_cust',
    'ia_type_excl_part',
];

/**
 * 稽核通知單「備註」的內建預設文字（＝紙本 2-GM-06-02 上印好的附註）。
 * 只在**這個設定從來沒被存過**時才拿來當預設值（見 ia_settings）；
 * 管理員一旦存過（含刻意存成空白），就一律以設定值為準，不可以再偷偷蓋回這段文字——
 * 否則會出現「清空存檔後又自己跑回來」這種存了卻像沒存的症狀。
 */
const IA_CASE_REMARK_DEFAULT =
      "1.稽核員以過程導向由稽核起始主過程開始循序完成所有相關過程；稽核項目除主過程外，應包含其相關管理及支援過程，但跳過自己的直接職務。\n"
    . "2.主過程:客戶需求檢討→開發→訂單/合約審查→生產→倉儲出貨→客戶回饋\n"
    . "　管理過程:包含但不限文件/記錄管理、人力資源訓練、不符合管理、資料分析、內部稽核、矯正/預防措施管理、持續改善、管理責任…等。\n"
    . "　支援過程:包含但不限採購、供應商管理、IQC/FAI/IPQC/FQC、儀器/量具、機器/治具、生管、型態(鑑別追溯)、特殊特性…等。";

/** 簽章格來源選項（核准／審查）。不寫死人名，一律由組織角色綁定即時解析 */
const IA_SIGN_SOURCES = [
    ''        => '（留白，紙本手蓋）',
    'top'     => '最高核准人員（組織角色綁定）',
    'mgr_rep' => '管理代表（組織角色綁定）',
    'leader'  => '本次稽核組長',
    'maker'   => '製表人（建立者）',
];

/* ============================ 建表 ============================ */

function ia_ensure_schema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        /* ---- 2-GM-06-01 年度稽核計劃表 ---- */
        $db->exec("CREATE TABLE IF NOT EXISTS ia_plan (
            plan_id       INT AUTO_INCREMENT PRIMARY KEY,
            year          SMALLINT NOT NULL COMMENT '西元年度',
            title         VARCHAR(150) NULL COMMENT '表頭標題（留空＝自動組）',
            remark        VARCHAR(500) NULL,
            status        VARCHAR(20) NOT NULL DEFAULT 'draft' COMMENT 'draft/submitted/approved',
            maker_id      INT NULL, maker_name VARCHAR(60) NULL, maker_date DATE NULL,
            reviewer_id   INT NULL, reviewer_name VARCHAR(60) NULL, reviewer_date DATE NULL,
            approver_id   INT NULL, approver_name VARCHAR(60) NULL, approver_date DATE NULL,
            submit_date   DATE NULL, submitted_at DATETIME NULL,
            approved_date DATE NULL, approved_at DATETIME NULL,
            decide_note   VARCHAR(500) NULL,
            created_by    INT NULL, created_by_name VARCHAR(60) NULL,
            created_at    DATETIME NULL, updated_at DATETIME NULL,
            is_deleted    TINYINT NOT NULL DEFAULT 0,
            UNIQUE KEY uk_year (year)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='內部稽核計劃表 2-GM-06-01'");

        $db->exec("CREATE TABLE IF NOT EXISTS ia_plan_dept (
            pd_id      INT AUTO_INCREMENT PRIMARY KEY,
            plan_id    INT NOT NULL,
            dept_id    INT NOT NULL,
            dept_name  VARCHAR(100) NULL COMMENT '快照，部門改名後舊表仍印當時名稱',
            sort_order INT NOT NULL DEFAULT 0,
            UNIQUE KEY uk_pd (plan_id, dept_id),
            KEY idx_plan (plan_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='年度計劃表的受稽單位欄'");

        $db->exec("CREATE TABLE IF NOT EXISTS ia_plan_cell (
            cell_id  INT AUTO_INCREMENT PRIMARY KEY,
            plan_id  INT NOT NULL,
            dept_id  INT NOT NULL,
            month    TINYINT NOT NULL COMMENT '1~12',
            planned  TINYINT NOT NULL DEFAULT 1 COMMENT '1=○計畫實施（人工排定）',
            note     VARCHAR(200) NULL,
            UNIQUE KEY uk_cell (plan_id, dept_id, month),
            KEY idx_plan (plan_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='年度計劃表格子；◎實際實施由稽核案件即時推導不存這裡'");

        /* ---- 2-GM-06-02 稽核通知單（＝一次稽核案件） ---- */
        $db->exec("CREATE TABLE IF NOT EXISTS ia_case (
            case_id        INT AUTO_INCREMENT PRIMARY KEY,
            year           SMALLINT NOT NULL COMMENT '西元年度',
            seq_no         INT NOT NULL DEFAULT 1 COMMENT '該年度第幾次',
            case_no        VARCHAR(30) NULL COMMENT '稽核件號（西元年後兩碼+MMDD+3位流水）',
            notify_date    DATE NULL COMMENT '通知日期＝本單業務日期',
            audit_from     DATE NULL,
            audit_to       DATE NULL,
            leader_id      INT NULL, leader_name VARCHAR(60) NULL COMMENT '稽核組長',
            end_meet_date  DATE NULL,
            end_meet_start VARCHAR(5) NULL, end_meet_end VARCHAR(5) NULL,
            end_meet_place VARCHAR(150) NULL,
            pre_meeting_id INT NULL COMMENT 'meeting_record.meeting_id（事前會議）',
            end_meeting_id INT NULL COMMENT 'meeting_record.meeting_id（結束會議）',
            remark         TEXT NULL COMMENT '備註（紙本附註，可改）',
            status         VARCHAR(20) NOT NULL DEFAULT 'draft' COMMENT 'draft/issued/executing/closed',
            executed       TINYINT NOT NULL DEFAULT 0 COMMENT '1=實際已執行（年度計劃表◎的依據）',
            executed_date  DATE NULL,
            maker_id       INT NULL, maker_name VARCHAR(60) NULL, maker_date DATE NULL,
            reviewer_id    INT NULL, reviewer_name VARCHAR(60) NULL, reviewer_date DATE NULL,
            approver_id    INT NULL, approver_name VARCHAR(60) NULL, approver_date DATE NULL,
            created_by     INT NULL, created_by_name VARCHAR(60) NULL,
            created_at     DATETIME NULL, updated_at DATETIME NULL,
            is_deleted     TINYINT NOT NULL DEFAULT 0,
            UNIQUE KEY uk_no (case_no),
            KEY idx_year (year, seq_no)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='稽核通知單／稽核案件 2-GM-06-02'");

        $db->exec("CREATE TABLE IF NOT EXISTS ia_case_dept (
            cd_id         INT AUTO_INCREMENT PRIMARY KEY,
            case_id       INT NOT NULL,
            sort_order    INT NOT NULL DEFAULT 0,
            start_process VARCHAR(150) NULL COMMENT '稽核起始主過程',
            dept_id       INT NULL, dept_name VARCHAR(100) NULL COMMENT '受稽單位',
            auditor_id    INT NULL, auditor_name VARCHAR(60) NULL COMMENT '稽核員',
            escort_id     INT NULL, escort_name VARCHAR(60) NULL COMMENT '陪檢員',
            audited_date  DATE NULL, audited_time VARCHAR(5) NULL COMMENT '實際受稽時間',
            improve_due   DATE NULL COMMENT '預定完成改善時間（稽核報告表用，可人工調整）',
            KEY idx_case (case_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='稽核通知單的受稽單位列'");

        /* 2026-08-27 使用者要求：一個受稽單位的稽核員／陪檢員都可能不只一位。
           人員一律存在這張子表（唯一來源）；ia_case_dept 上的
           auditor_id/auditor_name/escort_id/escort_name 降級為「顯示用快取」
           （name＝全部姓名以、串接、id/dept/position＝第一位），
           只由 ia_cd_people_set() 一處寫入，不可在別處各自更新。 */
        $db->exec("CREATE TABLE IF NOT EXISTS ia_case_dept_person (
            cdp_id      INT AUTO_INCREMENT PRIMARY KEY,
            cd_id       INT NOT NULL COMMENT 'ia_case_dept.cd_id',
            case_id     INT NOT NULL COMMENT '冗餘，權限判定要直接依案件查',
            kind        VARCHAR(10) NOT NULL COMMENT 'auditor 稽核員／escort 陪檢員',
            sort_order  INT NOT NULL DEFAULT 0,
            user_id     INT NULL COMMENT '解析不到人的舊紙本資料留 NULL，只保姓名',
            user_name   VARCHAR(60) NULL,
            dept_id     INT NULL COMMENT '以哪個部門的職務執行（圖章／資格用）',
            position_id INT NULL,
            KEY idx_cd (cd_id, kind, sort_order),
            KEY idx_case (case_id, kind),
            KEY idx_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='受稽單位的稽核員／陪檢員（可多位）'");

        /* ---- 查檢表（三種共用一組表） ---- */
        $db->exec("CREATE TABLE IF NOT EXISTS ia_check (
            check_id    INT AUTO_INCREMENT PRIMARY KEY,
            case_id     INT NULL COMMENT '所屬稽核案件（績效查檢表可不綁案件）',
            year        SMALLINT NOT NULL,
            kind        VARCHAR(10) NOT NULL COMMENT 'as/system/kpi',
            half        VARCHAR(2) NULL COMMENT 'H1/H2（績效查檢表用）',
            title       VARCHAR(150) NULL,
            auditor_id  INT NULL, auditor_name VARCHAR(60) NULL,
            check_date  DATE NULL COMMENT '業務日期（版次回推、圖章日期都用它）',
            status      VARCHAR(20) NOT NULL DEFAULT 'draft' COMMENT 'draft/done',
            created_by  INT NULL, created_by_name VARCHAR(60) NULL,
            created_at  DATETIME NULL, updated_at DATETIME NULL,
            is_deleted  TINYINT NOT NULL DEFAULT 0,
            KEY idx_case (case_id), KEY idx_year (year, kind)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='稽核查檢表（AS條文／系統表單／績效KPI 三種共用）'");

        $db->exec("CREATE TABLE IF NOT EXISTS ia_check_item (
            item_id     INT AUTO_INCREMENT PRIMARY KEY,
            check_id    INT NOT NULL,
            sort_order  INT NOT NULL DEFAULT 0,
            is_header   TINYINT NOT NULL DEFAULT 0 COMMENT '1=章節標題列，只列不判定',
            col_a       VARCHAR(255) NULL COMMENT 'as:條文／system:表單編號／kpi:部門',
            col_b       TEXT NULL         COMMENT 'as:建立的文件表單／system:表單名稱／kpi:指標內容',
            col_c       VARCHAR(255) NULL COMMENT 'system:受稽人／kpi:目標',
            col_d       VARCHAR(255) NULL COMMENT 'kpi:受稽人',
            ref_kind    VARCHAR(20) NULL COMMENT '題目來源 as_clause/as_document/kpi_indicator',
            ref_id      INT NULL,
            result      VARCHAR(10) NULL COMMENT 'ok=合格/達成、ng=不合格/沒達成、空=未判定',
            evidence    TEXT NULL COMMENT '所見證據或建議',
            remark      VARCHAR(255) NULL COMMENT '備註（IA/CAR 編號會自動寫這裡）',
            nc_id       INT NULL COMMENT '對應的不符合通知單',
            car_id      INT NULL COMMENT '對應的異常矯正處理單（績效查檢表用）',
            KEY idx_check (check_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='查檢表明細列'");

        /* ---- AS9100 條文題庫 ---- */
        $db->exec("CREATE TABLE IF NOT EXISTS ia_as_clause (
            clause_id   INT AUTO_INCREMENT PRIMARY KEY,
            sort_order  INT NOT NULL DEFAULT 0,
            is_header   TINYINT NOT NULL DEFAULT 0,
            clause_text TEXT NOT NULL COMMENT '品質管理系統要求',
            doc_ref     TEXT NULL COMMENT '建立的文件、表單',
            is_active   TINYINT NOT NULL DEFAULT 1,
            updated_at  DATETIME NULL, updated_by VARCHAR(60) NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AS稽核查檢表條文題庫（可增修，建一次每年沿用）'");

        /* ---- 條文 ↔ AS 文件的「作業項目」（2026-09-11 使用者交辦）----
           條文是 AS9100 原文（「8.4 外部提供的過程、產品和服務的控制」），看不出實務上在查什麼；
           作業項目（品管檢測／外包加工…）掛在 AS 文件底下（as_doc_task，唯一實作在 asdoc_lib.php），
           這裡記的是「這一條對應到該文件底下的哪幾個項目」——同一份文件常常不只做一件事，
           所以不能只連到文件，要連到項目。 */
        $db->exec("CREATE TABLE IF NOT EXISTS ia_as_clause_task (
            clause_id INT NOT NULL,
            task_id   INT NOT NULL,
            PRIMARY KEY (clause_id, task_id),
            KEY idx_iact_task (task_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AS條文對應的作業項目（as_doc_task）'");

        /* ---- 2-GM-06-07 內稽不符合通知單 ---- */
        $db->exec("CREATE TABLE IF NOT EXISTS ia_nc (
            nc_id        INT AUTO_INCREMENT PRIMARY KEY,
            nc_no        VARCHAR(30) NULL COMMENT 'IA+西元後兩碼+MMDD+2位流水，如 IA24121601',
            case_id      INT NULL, year SMALLINT NOT NULL,
            dept_id      INT NULL, dept_name VARCHAR(100) NULL COMMENT '受稽核單位',
            auditee_id   INT NULL, auditee_name VARCHAR(60) NULL COMMENT '受審核人',
            audit_date   DATE NULL COMMENT '稽核日期＝本單業務日期',
            src_kind     VARCHAR(20) NULL COMMENT '來自哪張查檢表 as/system/kpi',
            src_item_id  INT NULL,
            ref_form_no  VARCHAR(60) NULL COMMENT '相關表單編號',
            fact         TEXT NULL COMMENT '不合格事實描述',
            nc_type      VARCHAR(10) NULL COMMENT 'major/minor/observe',
            clause_ref   VARCHAR(300) NULL COMMENT '違反條文',
            due_date     DATE NULL COMMENT '要求完成期限',
            auditor_id   INT NULL, auditor_name VARCHAR(60) NULL, auditor_date DATE NULL,
            head_id      INT NULL, head_name VARCHAR(60) NULL, head_date DATE NULL COMMENT '受審查單位主管',
            head_note    TEXT NULL COMMENT '單位主管核示（列印版一併印出）',
            cause        TEXT NULL COMMENT '原因分析',
            corrective   TEXT NULL COMMENT '糾正措施及完成時間',
            preventive   TEXT NULL COMMENT '預防措施及完成時間',
            resp_id      INT NULL, resp_name VARCHAR(60) NULL, resp_date DATE NULL COMMENT '責任主管',
            verify_desc  TEXT NULL COMMENT '糾正和預防措施執行狀況驗證描述',
            verify_result VARCHAR(10) NULL COMMENT 'pass/fail',
            close_note   VARCHAR(300) NULL COMMENT '結束',
            leader_id    INT NULL, leader_name VARCHAR(60) NULL, leader_date DATE NULL COMMENT '稽核組長',
            mgr_note     TEXT NULL COMMENT '管理代表意見',
            mgr_id       INT NULL, mgr_name VARCHAR(60) NULL, mgr_date DATE NULL,
            stage        VARCHAR(20) NOT NULL DEFAULT 'issued' COMMENT 'issued/replied/verified/closed',
            car_id       INT NULL COMMENT '若另開了異常矯正處理單，記在這裡互相連結',
            remind_sent  VARCHAR(20) NULL COMMENT '最後一次提醒日期（避免同一天重複發）',
            created_by   INT NULL, created_by_name VARCHAR(60) NULL,
            created_at   DATETIME NULL, updated_at DATETIME NULL,
            is_deleted   TINYINT NOT NULL DEFAULT 0,
            UNIQUE KEY uk_no (nc_no),
            KEY idx_case (case_id), KEY idx_year (year), KEY idx_stage (stage), KEY idx_due (due_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='內稽不符合通知單 2-GM-06-07'");

        $db->exec("CREATE TABLE IF NOT EXISTS ia_nc_log (
            log_id     INT AUTO_INCREMENT PRIMARY KEY,
            nc_id      INT NOT NULL,
            stage      VARCHAR(20) NULL,
            action     VARCHAR(30) NOT NULL COMMENT 'create/reply/verify/close/edit/proxy',
            is_proxy   TINYINT NOT NULL DEFAULT 0 COMMENT '1=稽核員代填',
            on_behalf_name VARCHAR(60) NULL COMMENT '代誰填',
            note       VARCHAR(500) NULL,
            by_id      INT NULL, by_name VARCHAR(60) NULL, created_at DATETIME NULL,
            KEY idx_nc (nc_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='IA 單填寫歷程（含代填紀錄）'");

        /* ---- 2-GM-06-08 稽核報告表（年度一張，內容自動彙總） ---- */
        $db->exec("CREATE TABLE IF NOT EXISTS ia_report (
            report_id   INT AUTO_INCREMENT PRIMARY KEY,
            year        SMALLINT NOT NULL,
            extra_note  TEXT NULL COMMENT '缺點記錄的人工補充文字',
            status      VARCHAR(20) NOT NULL DEFAULT 'draft',
            maker_id    INT NULL, maker_name VARCHAR(60) NULL, maker_date DATE NULL,
            approver_id INT NULL, approver_name VARCHAR(60) NULL, approver_date DATE NULL,
            created_by  INT NULL, created_at DATETIME NULL, updated_at DATETIME NULL,
            is_deleted  TINYINT NOT NULL DEFAULT 0,
            UNIQUE KEY uk_year (year)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='稽核報告表 2-GM-06-08'");

        /* ---- 附件（路徑一律即時組，DB 只存檔名＝鐵律5） ---- */
        $db->exec("CREATE TABLE IF NOT EXISTS ia_attach (
            att_id      INT AUTO_INCREMENT PRIMARY KEY,
            ref_type    VARCHAR(20) NOT NULL COMMENT 'case/check/nc/plan/report',
            ref_id      INT NOT NULL,
            file_name   VARCHAR(255) NOT NULL COMMENT '只存檔名，不存絕對路徑',
            orig_name   VARCHAR(255) NULL,
            file_size   INT NULL,
            note        VARCHAR(255) NULL,
            uploaded_by INT NULL, uploaded_by_name VARCHAR(60) NULL, uploaded_at DATETIME NULL,
            is_deleted  TINYINT NOT NULL DEFAULT 0,
            KEY idx_ref (ref_type, ref_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='內稽附件'");

        /* ---- 受稽單位群組（使用者要求：生產部＋生產1/2/3廠 要當成同一個受稽單位）----
           組織樹上是四個部門，但稽核時是一個單位、計畫表上是一欄、報告表上是一列。
           不改動 dept_id 當主鍵的既有結構：群組挑一個「代表部門」(main_dept_id)，
           ia_plan_dept / ia_case_dept / ia_nc 一律存代表部門的 id，顯示名稱走群組名稱；
           成員部門只影響 ①挑選清單合併成一列 ②◎實際實施歸戶 ③誰算「受稽單位的人」。 */
        $db->exec("CREATE TABLE IF NOT EXISTS ia_audit_unit (
            unit_id      INT AUTO_INCREMENT PRIMARY KEY,
            unit_name    VARCHAR(100) NOT NULL COMMENT '受稽單位名稱（計畫表欄位、報告表列名都用它）',
            main_dept_id INT NOT NULL COMMENT '代表部門，資料一律以它為鍵',
            sort_order   INT NOT NULL DEFAULT 0,
            is_active    TINYINT NOT NULL DEFAULT 1,
            updated_at   DATETIME NULL, updated_by VARCHAR(60) NULL,
            UNIQUE KEY uk_main (main_dept_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='受稽單位群組（多個部門併成一個受稽單位）'");
        $db->exec("CREATE TABLE IF NOT EXISTS ia_audit_unit_dept (
            ud_id   INT AUTO_INCREMENT PRIMARY KEY,
            unit_id INT NOT NULL,
            dept_id INT NOT NULL,
            UNIQUE KEY uk_ud (unit_id, dept_id),
            KEY idx_dept (dept_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='受稽單位群組的成員部門'");

        /* ---- 稽核員／陪檢員資格名單（使用者要求：管理員指定哪些部門的哪些人有資格）----
           名單是空的時候一律回退成「全體在職員工」，否則剛裝好會一個人都選不到。 */
        /* 資格認到「人員＋部門＋職稱」＝一個職務一筆（使用者要求）。
           理由：兼任的人，主職可能沒有稽核員資格、兼任職才有（或反過來），
           所以不能只認到「人」。挑選稽核員時也是挑「職務」，才知道他是以哪個身分執行稽核。 */
        $db->exec("CREATE TABLE IF NOT EXISTS ia_qualified_person (
            qp_id       INT AUTO_INCREMENT PRIMARY KEY,
            kind        VARCHAR(10) NOT NULL COMMENT 'auditor=稽核員 / escort=陪檢員',
            user_id     INT NOT NULL,
            dept_id     INT NOT NULL DEFAULT 0 COMMENT '該職務的部門（判定的一部分）',
            position_id INT NOT NULL DEFAULT 0 COMMENT '該職務的職稱（判定的一部分）',
            sort_order  INT NOT NULL DEFAULT 0,
            updated_at  DATETIME NULL, updated_by VARCHAR(60) NULL,
            UNIQUE KEY uk_kind_post (kind, user_id, dept_id, position_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='稽核員／陪檢員資格名單（認到人員＋部門＋職稱）'");
        // 舊版是 UNIQUE(kind,user_id)、沒有 position_id；就地升級（可重複執行）
        try {
            $cols = $db->query("SHOW COLUMNS FROM ia_qualified_person LIKE 'position_id'")->fetchAll();
            if (!$cols) {
                $db->exec("ALTER TABLE ia_qualified_person
                             ADD COLUMN position_id INT NOT NULL DEFAULT 0 COMMENT '該職務的職稱' AFTER dept_id");
                $db->exec("ALTER TABLE ia_qualified_person MODIFY dept_id INT NOT NULL DEFAULT 0");
                try { $db->exec("ALTER TABLE ia_qualified_person DROP INDEX uk_kind_user"); } catch (Throwable $e) {}
                try { $db->exec("ALTER TABLE ia_qualified_person
                                 ADD UNIQUE KEY uk_kind_post (kind, user_id, dept_id, position_id)"); } catch (Throwable $e) {}
            }
            // 舊制是「認到人」，升級後那些列的 position_id 會是 0，比對不到任何職務＝誰都選不到。
            // 語意上「以前這個人有資格」＝他的每一個職務都有資格，所以就地展開成該員的所有職務。
            // 可重複執行：只處理 position_id=0 的殘留列。
            $old = $db->query("SELECT qp_id, kind, user_id FROM ia_qualified_person WHERE position_id=0")
                      ->fetchAll(PDO::FETCH_ASSOC);
            if ($old) {
                $posts = [];
                foreach (eg_people_posts($db, []) as $p) $posts[(int)$p['id']][] = $p;
                $ins = $db->prepare("INSERT IGNORE INTO ia_qualified_person
                                        (kind, user_id, dept_id, position_id, sort_order, updated_at, updated_by)
                                     VALUES (?,?,?,?,0,NOW(),'schema-upgrade')");
                $del = $db->prepare("DELETE FROM ia_qualified_person WHERE qp_id=?");
                foreach ($old as $o) {
                    foreach ($posts[(int)$o['user_id']] ?? [] as $p) {
                        $ins->execute([$o['kind'], (int)$o['user_id'], (int)$p['dept_id'], (int)$p['position_id']]);
                    }
                    $del->execute([(int)$o['qp_id']]);
                }
            }
            /* 2026-09-09 使用者要求：名單只記「部門＋職稱」，不記人名——人員會異動，
               但「這個職稱可以當稽核員」不會變；人名在建通知單的當下即時抓該部門該職稱的在職人員。
               既有的「人員＋部門＋職稱」列已於當時就地換成該職務（user_id=0＝整個職務）。
               ★ 2026-09-16 起這段一次性轉換**必須移除**：新制的「職位＋指定人員」規則正是 user_id<>0
                 的列（代理人臨時具備資格、AS 負責人…），留著這段等於每次開頁面就把使用者剛設的
                 指定人員默默洗成「整個職務都有資格」——同職稱的其他人也會一起變成有資格，
                 而且完全不報錯。要再轉一次請寫一次性 migration，不要放在會反覆執行的建表流程裡。 */

            /* 2026-09-16 使用者要求：資格可以設成「職位」或「職位＋指定人員」，
               指定人員還要能給任期（本人請假由代理人暫代那段期間才有資格）。
               rule_kind: job=部門＋職稱（user_id=0） / user=部門＋職稱＋指定人員（user_id>0）
               start_date/end_date：空＝不限（與 as_doc_editor_term 的任期語意完全一致）。 */
            foreach ([
                ['rule_kind',  "VARCHAR(10) NOT NULL DEFAULT 'job' COMMENT 'job=部門＋職稱 / user=指定人員' AFTER kind"],
                ['start_date', "DATE NULL COMMENT '任期起（空=不限）' AFTER position_id"],
                ['end_date',   "DATE NULL COMMENT '任期迄（空=至今）' AFTER start_date"],
                ['note',       "VARCHAR(100) NULL COMMENT '備註（例：代理葉卿雅）' AFTER end_date"],
            ] as $c) {
                $has = $db->query("SHOW COLUMNS FROM ia_qualified_person LIKE '{$c[0]}'")->fetchAll();
                if (!$has) $db->exec("ALTER TABLE ia_qualified_person ADD COLUMN `{$c[0]}` {$c[1]}");
            }
            // 舊列一律是「部門＋職稱」規則
            $db->exec("UPDATE ia_qualified_person SET rule_kind='job' WHERE user_id=0 AND rule_kind<>'job'");
            // 同一人同一職務可以有多段任期，所以舊的 UNIQUE(kind,user_id,dept_id,position_id) 要放寬
            try { $db->exec("ALTER TABLE ia_qualified_person DROP INDEX uk_kind_post"); } catch (Throwable $e) {}
            try { $db->exec("ALTER TABLE ia_qualified_person ADD KEY idx_kind (kind, rule_kind)"); } catch (Throwable $e) {}
        } catch (Throwable $e) {}

        /* 稽核員／陪檢員／稽核組長是「以哪個職務」執行稽核——存到職務層級，
           圖章的部門職稱才印得對，也才能對得上資格名單。舊資料只有 user_id，這些欄位留空不影響。 */
        foreach ([
            ['ia_case_dept', 'auditor_dept_id',     "INT NULL COMMENT '稽核員的部門'"],
            ['ia_case_dept', 'auditor_position_id', "INT NULL COMMENT '稽核員的職稱'"],
            ['ia_case_dept', 'escort_dept_id',      "INT NULL COMMENT '陪檢員的部門'"],
            ['ia_case_dept', 'escort_position_id',  "INT NULL COMMENT '陪檢員的職稱'"],
            ['ia_case',      'leader_dept_id',      "INT NULL COMMENT '稽核組長的部門'"],
            ['ia_case',      'leader_position_id',  "INT NULL COMMENT '稽核組長的職稱'"],
            /* 產品型態稽核表（2026-09-22）：這張表是「對某一張型態識別文件管制表做稽核」，
               所以一定要記住是哪一張；客戶與產品編號刻意不存快照，一律由 src_doc_id 即時查
               （管制表改了料號或客戶，稽核表打開也要跟著對＝鐵律4）。
               訂單號碼是紙本表頭上的欄位，系統裡沒有來源可推，只能讓稽核員自己填。 */
            ['ia_check',     'src_doc_id',          "INT NULL COMMENT '產品型態稽核表：來源的型態識別文件管制表 type_id_ctrl_doc.id'"],
            ['ia_check',     'order_no',            "VARCHAR(60) NULL COMMENT '產品型態稽核表：紙本表頭的訂單號碼（手填）'"],
            ['ia_check',     'auditor_dept_id',     "INT NULL COMMENT '稽核人的部門'"],
            ['ia_check',     'auditor_position_id', "INT NULL COMMENT '稽核人的職稱'"],
            // 第二位稽核員（2026-11-23 老師建議：每張查檢表至少兩位稽核員，2026 年起）
            ['ia_check',     'auditor2_id',          "INT NULL COMMENT '第二位稽核員 user.id'"],
            ['ia_check',     'auditor2_name',        "VARCHAR(60) NULL"],
            ['ia_check',     'auditor2_dept_id',     "INT NULL"],
            ['ia_check',     'auditor2_position_id', "INT NULL"],
            // 稽核通知單「完成」（2026-09-18 使用者要求：完成後不可修改、取消要管理員＋操作確認密碼）
            ['ia_case',      'completed_at',        "DATETIME NULL COMMENT '按下完成的時間'"],
            ['ia_case',      'completed_by',        "INT NULL COMMENT '按下完成的人 user.id'"],
            ['ia_case',      'completed_by_name',   "VARCHAR(60) NULL COMMENT '按下完成的人姓名（顯示用快取）'"],
            ['ia_case',      'reviewer_at',         "DATETIME NULL COMMENT '審查簽核的精確時間（業務日期在 reviewer_date）'"],
            /* 系統稽核紀錄表（2026-09-18 使用者要求）：
               受稽人要存「是誰」而不只是姓名（開 IA 單時要直接帶人，不可以用姓名去猜）；
               表單編號與名稱一律**存快照**，日後改編號／改名／廢止都不影響已建立的紀錄。 */
            ['ia_check_item', 'auditee_id',         "INT NULL COMMENT '受稽人 user.id（姓名仍存在 col_c，這裡是可靠的身分）'"],
            ['ia_check_item', 'auditee_dept_id',    "INT NULL COMMENT '受稽人當時的部門'"],
            ['ia_check_item', 'auditee_position_id',"INT NULL COMMENT '受稽人當時的職稱'"],
            ['ia_check_item', 'doc_no_snap',        "VARCHAR(60) NULL COMMENT 'AS 文件編號快照（建立當下）'"],
            ['ia_check_item', 'doc_marks',          "TEXT NULL COMMENT 'AS稽核查檢表：這一條對應的各份文件各自的判定 {文件編號:ok|ng}'"],
            ['ia_check_item', 'doc_name_snap',      "VARCHAR(150) NULL COMMENT 'AS 文件名稱快照（建立當下）'"],
            ['ia_nc',         'ref_form_name',      "VARCHAR(150) NULL COMMENT '相關表單名稱快照（編號存在 ref_form_no）'"],
            ['ia_case',      'approver_at',         "DATETIME NULL COMMENT '核准簽核的精確時間（業務日期在 approver_date）'"],
            // 每個受稽單位需要幾分鐘（表頭那個欄位，之前只活在畫面上、重開就變回預設 60）
            ['ia_case',      'cal_event_ids',       "TEXT NULL COMMENT '完成時自動建立的行事曆事件 evenement.id（JSON 陣列，取消完成時移除）'"],
            // 事前會議的日期／時間／地點（預設日期＝稽核起；建立會議紀錄時帶入且鎖定，通知與實際才不會不符）
            ['ia_case',      'pre_meet_date',       "DATE NULL COMMENT '事前會議日期'"],
            ['ia_case',      'pre_meet_start',      "VARCHAR(5) NULL"],
            ['ia_case',      'pre_meet_end',        "VARCHAR(5) NULL"],
            ['ia_case',      'pre_meet_place',      "VARCHAR(150) NULL"],
            ['ia_case',      'unit_minutes',        "INT NULL COMMENT '受稽時間：每個單位需要幾分鐘（結束時間與送出前檢查都用它）'"],
            // 稽核報告表改成「送出通知」流程（2026-09-17 使用者要求：不要核准、不要製表人）
            ['ia_report',    'submit_date',         "DATE NULL COMMENT '送出的業務日期'"],
            ['ia_report',    'submitted_at',        "DATETIME NULL COMMENT '按下送出的精確時間（與業務日期分開存，ai-rules/21）'"],
            ['ia_report',    'submitted_by',        "INT NULL COMMENT '送出者 user.id'"],
            ['ia_report',    'submitted_by_name',   "VARCHAR(60) NULL COMMENT '送出者姓名（顯示用快取）'"],
            /* 資料稽核（views/ADM/data_audit.php）開過來的 IA 單（2026-09-21 使用者交辦）：
               src_kind='dqa'、src_item_id＝order_track.Order_id，再加一個「是哪一個檢核項目」，
               三者合起來才是防重複開單的鍵——同一張訂單可能同時有「無報價單」與「出貨早於訂單」兩種缺失，
               那是兩張 IA 單，只用 src_item_id 會把第二張擋掉。 */
            ['ia_nc',        'src_code',            "VARCHAR(30) NULL COMMENT '資料稽核的檢核項目代碼（配合 src_kind=dqa）'"],
            /* 附件的段別（2026-09-21 使用者要求：改善與稽核組長驗證都要能附佐證）。
               空值＝舊資料或非 IA 單的附件，一律視為段一。 */
            /* 糾正／預防措施的完成日期（2026-09-21 使用者要求）：原本只有一個 textarea，
               日期跟文字混在同一段裡打，格式五花八門、也沒辦法拿來做到期提醒。
               文字欄位保留不動（措施內容還是要寫），日期另外存成 DATE。 */
            /* 稽核員的「是以哪個職務」（2026-09-21 使用者要求：稽核員可由管理員更換）。
               只存 auditor_id 的話，兼任的人每次重開下拉會選到不同的職務，圖章職稱也跟著跳。 */
            ['ia_nc',        'auditor_dept_id',     "INT NULL COMMENT '稽核員當時的部門（職務鍵）'"],
            ['ia_nc',        'auditor_position_id', "INT NULL COMMENT '稽核員當時的職稱（職務鍵）'"],
            ['ia_nc',        'corrective_due',      "DATE NULL COMMENT '糾正措施完成日期'"],
            ['ia_nc',        'preventive_due',      "DATE NULL COMMENT '預防措施預計完成日期'"],
            ['ia_attach',    'section',             "VARCHAR(10) NULL COMMENT 'IA 單的段別 sec1/sec2/sec3'"],
        ] as $c) {
            try {
                $has = $db->query("SHOW COLUMNS FROM `{$c[0]}` LIKE '{$c[1]}'")->fetchAll();
                if (!$has) $db->exec("ALTER TABLE `{$c[0]}` ADD COLUMN `{$c[1]}` {$c[2]}");
            } catch (Throwable $e) {}
        }
        /* ---- 稽核範本：稽核起始主過程 ＋ 受稽單位 ＋ 稽核員／陪檢員候選部門 ----
           管理員預先設定好，填稽核通知單時一列一列帶入。
           候選部門是「多選」，實際人員仍由填表人挑；候選範圍內只有一位有資格時自動帶入。 */
        $db->exec("CREATE TABLE IF NOT EXISTS ia_process_template (
            tpl_id       INT AUTO_INCREMENT PRIMARY KEY,
            process_name VARCHAR(150) NOT NULL COMMENT '稽核起始主過程',
            unit_dept_id INT NOT NULL COMMENT '受稽單位（受稽單位群組的代表部門）',
            note         VARCHAR(255) NULL,
            sort_order   INT NOT NULL DEFAULT 0,
            is_active    TINYINT NOT NULL DEFAULT 1,
            updated_at   DATETIME NULL, updated_by VARCHAR(60) NULL,
            KEY idx_active (is_active, sort_order)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='稽核範本（起始主過程＋受稽單位＋稽核員/陪檢員候選部門）'");
        $db->exec("CREATE TABLE IF NOT EXISTS ia_process_tpl_dept (
            td_id   INT AUTO_INCREMENT PRIMARY KEY,
            tpl_id  INT NOT NULL,
            kind    VARCHAR(10) NOT NULL COMMENT 'auditor=稽核員候選部門 / escort=陪檢員候選部門',
            dept_id INT NOT NULL,
            UNIQUE KEY uk_td (tpl_id, kind, dept_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='稽核範本的候選部門（多選）'");
        /* ---- 稽核範本「組合」（2026-09-14 使用者交辦）----
           常常一起稽核的那幾個範本存成一組，填通知單時選一次就整批帶入好幾列，
           不必一列一列挑。組合只是「範本的清單」，本身不存主過程／單位／人員，
           所以範本改了組合帶出來的內容自動跟著改（鐵律4：不複製第二份）。 */
        $db->exec("CREATE TABLE IF NOT EXISTS ia_process_tpl_set (
            set_id     INT AUTO_INCREMENT PRIMARY KEY,
            set_name   VARCHAR(100) NOT NULL COMMENT '組合名稱（例：上半年度全廠稽核）',
            note       VARCHAR(255) NULL,
            sort_order INT NOT NULL DEFAULT 0,
            is_active  TINYINT NOT NULL DEFAULT 1,
            updated_at DATETIME NULL, updated_by VARCHAR(60) NULL,
            KEY idx_set_active (is_active, sort_order)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='稽核範本組合（一次帶入多列受稽單位）'");
        $db->exec("CREATE TABLE IF NOT EXISTS ia_process_tpl_set_item (
            si_id      INT AUTO_INCREMENT PRIMARY KEY,
            set_id     INT NOT NULL,
            tpl_id     INT NOT NULL,
            sort_order INT NOT NULL DEFAULT 0,
            UNIQUE KEY uk_si (set_id, tpl_id),
            KEY idx_si_tpl (tpl_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='稽核範本組合的成員範本'");

        /* ---- 稽核小組（2026-09-16 使用者交辦）----
           「今年的內稽是誰在做」——建稽核通知單前先組好這一年的小組，
           自動建立會議紀錄時**與會人員＝小組成員、主席＝稽核組長**，不必每次重挑。
           小組是逐年的，可以從其他年度整批複製過來再增減。
           存到職務層級（dept_id/position_id），圖章與會議紀錄的部門職稱才印得對。 */
        /* 小組的「基準日」（2026-09-16 使用者要求）：候選人員與他們的部門職稱，一律以這一天為準
           （沒有日期就無從判斷當時是誰在那個職務上）。留空＝沿用系統推算值（過去年度取該年年底、
           當年度以後取今天），所以舊資料不設也不會壞。 */
        $db->exec("CREATE TABLE IF NOT EXISTS ia_team (
            year       INT PRIMARY KEY,
            base_date  DATE NULL COMMENT '判定在職與職務的基準日；空=系統推算',
            updated_at DATETIME NULL, updated_by VARCHAR(60) NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='年度稽核小組的設定（基準日）'");
        $db->exec("CREATE TABLE IF NOT EXISTS ia_team_member (
            tm_id       INT AUTO_INCREMENT PRIMARY KEY,
            year        INT NOT NULL,
            role        VARCHAR(10) NOT NULL COMMENT 'leader=稽核組長 / auditor=稽核員 / escort=陪檢員',
            user_id     INT NOT NULL,
            user_name   VARCHAR(60) NULL COMMENT '顯示用快取；姓名一律以 user 表為準',
            dept_id     INT NULL,
            position_id INT NULL,
            note        VARCHAR(100) NULL,
            sort_order  INT NOT NULL DEFAULT 0,
            updated_at  DATETIME NULL, updated_by VARCHAR(60) NULL,
            UNIQUE KEY uk_team (year, user_id, dept_id, position_id),
            KEY idx_year (year, sort_order)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='年度稽核小組成員'");
        // 同一個人（同職務）可同時是稽核員與陪檢員：唯一鍵要含角色（舊版不含，補上）
        try {
            $hasRole = (int)$db->query("SELECT COUNT(*) FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ia_team_member' AND INDEX_NAME='uk_team' AND COLUMN_NAME='role'")->fetchColumn();
            if (!$hasRole) $db->exec("ALTER TABLE ia_team_member DROP INDEX uk_team, ADD UNIQUE KEY uk_team (year, role, user_id, dept_id, position_id)");
        } catch (Throwable $e) {}

        /* ---- 角色（module='internal_audit'） ---- */
        foreach ([
            ['ia_admin',   '內稽管理員（管理代表）'],
            ['ia_audit_admin', '稽核管理員（權限同管理代表）'],
            ['ia_auditor', '稽核員'],
            ['ia_view',    '內稽檢閱'],
        ] as $r) {
            $st = $db->prepare("SELECT 1 FROM roles WHERE role_code=? AND module='internal_audit' LIMIT 1");
            $st->execute([$r[0]]);
            if (!$st->fetchColumn()) {
                $db->prepare("INSERT INTO roles (role_code, role_name, module) VALUES (?,?, 'internal_audit')")
                   ->execute([$r[0], $r[1]]);
            }
        }
    } catch (Throwable $e) {}
}

/* ============================ 使用者與權限 ============================ */

function ia_current_user(PDO $db): ?array
{
    $uname = $_SESSION['userName'] ?? '';
    if ($uname === '') return null;
    $st = $db->prepare("SELECT id, user_cname, user_status, state FROM `user` WHERE user_uname=?");
    $st->execute([$uname]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function ia_has_role(PDO $db, int $uid, array $codes): bool
{
    if (!$codes) return false;
    $in = implode(',', array_fill(0, count($codes), '?'));
    try {
        $st = $db->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.role_id=ur.role_id
                            WHERE ur.user_id=? AND r.module='internal_audit' AND r.role_code IN ($in) LIMIT 1");
        $st->execute(array_merge([$uid], $codes));
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) { return false; }
}

/**
 * 權限：
 *   isAdmin    系統管理者（固定全權）
 *   canAdmin   內稽管理員（管理代表）：計畫表、通知單、設定、刪除、代填、結案
 *   canAudit   稽核員：填查檢表、開 IA 單、驗證
 *   canView    檢閱（唯讀）
 *   canReply   受稽單位：能回覆「自己單位的」IA 單——全體在職員工都有，實際能不能填由
 *              ia_nc_can_reply() 逐單判定（是不是該單位的人／主管）
 */
function ia_perms(PDO $db, ?array $u): array
{
    $none = ['isAdmin'=>false,'canAdmin'=>false,'canAudit'=>false,'canView'=>false,'canReply'=>false,'uid'=>0];
    if (!$u) return $none;
    $uid   = (int)$u['id'];
    $state = (int)($u['state'] ?? 0);
    $ustat = (int)($u['user_status'] ?? 0);
    if ($state === 0 || $ustat === 90) return $none;   // 離職／特殊帳號一律擋（fail-closed）

    $isAdmin = false;
    try {
        $st = $db->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.role_id=ur.role_id
                            WHERE ur.user_id=? AND r.role_code IN ('admin','superadmin') LIMIT 1");
        $st->execute([$uid]);
        $isAdmin = (bool)$st->fetchColumn();
    } catch (Throwable $e) {}
    if (!$isAdmin && $uid === 1) $isAdmin = true;      // 超級管理員固定 id=1

    $canAdmin = $isAdmin || ia_has_role($db, $uid, ['ia_admin', 'ia_audit_admin']);   // 稽核管理員＝與管理代表同權限
    $canAudit = $canAdmin || ia_has_role($db, $uid, ['ia_auditor']);
    $canView  = $canAudit || ia_has_role($db, $uid, ['ia_view']);
    return ['isAdmin'=>$isAdmin, 'canAdmin'=>$canAdmin, 'canAudit'=>$canAudit,
            'canView'=>$canView, 'canReply'=>true, 'uid'=>$uid];
}

function ia_role_label(array $p): string
{
    if ($p['isAdmin'])  return '管理者';
    if ($p['canAdmin']) return '內稽管理員（管理代表）';
    if ($p['canAudit']) return '稽核員';
    if ($p['canView'])  return '內稽檢閱';
    return '一般員工（可回覆自己單位的不符合通知單）';
}

/* ============================ 模組設定 ============================ */

/**
 * 【重要，全站通用】`system_parameters.param_value` 是 **JSON NOT NULL** 欄位，不是文字欄位。
 * 直接塞 `top` 這種裸字串，MySQL 會回 3140 Invalid JSON text 把整筆寫入擋下來；
 * 而 `7`／`9` 剛好是合法的 JSON 數字所以存得進去——於是會出現「有些設定存得起來、有些按了說成功卻是空的」
 * 這種極難查的症狀（2026-08-25 使用者回報「核准格跟審查格存完又變回預設」就是這個）。
 * 所以：**寫入一律 json_encode，讀取一律用本函式解**（既有資料有裸值與 JSON 兩種，都要吃得下）。
 */
function ia_setting_decode($raw): string
{
    if ($raw === null) return '';
    $s = (string)$raw;
    $d = json_decode($s, true);
    if ($d === null && strtolower(trim($s)) !== 'null') return $s;   // 不是合法 JSON＝舊的裸值，原樣回
    if (is_bool($d)) return $d ? '1' : '';
    if (is_scalar($d)) return (string)$d;
    return $s;                                                        // 陣列/物件的呼叫端自己 decode
}

function ia_settings(PDO $db): array
{
    $out = array_fill_keys(IA_SETTING_KEYS, '');
    $has = [];
    try {
        $st = $db->prepare("SELECT param_key, param_value FROM system_parameters WHERE param_group=?");
        $st->execute([IA_SETTING_GROUP]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (array_key_exists($r['param_key'], $out)) {
                $out[$r['param_key']] = ia_setting_decode($r['param_value']);
                $has[$r['param_key']] = true;
            }
        }
    } catch (Throwable $e) {}
    if ($out['ia_remind_days'] === '') $out['ia_remind_days'] = '7';
    // 從來沒設定過＝沿用紙本印好的那段附註；設定過就一律以設定值為準（存成空白＝不自動帶入）
    if (empty($has['ia_case_remark_tpl'])) $out['ia_case_remark_tpl'] = IA_CASE_REMARK_DEFAULT;
    return $out;
}

/**
 * 存一筆設定。**寫入前一定要 json_encode**（param_value 是 JSON 欄位，見 ia_setting_decode 的說明）。
 * 這裡刻意**不吞例外**：存不進去卻回報成功，使用者只會一直重存卻永遠是空的（本模組已踩過一次）。
 */
function ia_setting_save(PDO $db, string $key, string $val, string $byName): void
{
    if (!in_array($key, IA_SETTING_KEYS, true)) {
        throw new RuntimeException('不支援的設定項目：' . $key);
    }
    $json = json_encode($val, JSON_UNESCAPED_UNICODE);
    $st = $db->prepare("SELECT id FROM system_parameters WHERE param_group=? AND param_key=? LIMIT 1");
    $st->execute([IA_SETTING_GROUP, $key]);
    $id = (int)($st->fetchColumn() ?: 0);
    if ($id) {
        $db->prepare("UPDATE system_parameters SET param_value=?, updated_by=?, updated_at=NOW() WHERE id=?")
           ->execute([$json, $byName, $id]);
    } else {
        $db->prepare("INSERT INTO system_parameters (param_group, param_key, param_value, description, updated_by, updated_at)
                      VALUES (?,?,?,?,?,NOW())")
           ->execute([IA_SETTING_GROUP, $key, $json, '內部稽核模組設定', $byName]);
    }
}

/**
 * 預定完成改善＝最後一天稽核日期往後一個月內的最後一個工作日（2026-11-23 使用者要求）。
 * 例：最後稽核日 10/13 → 11/13；11/13 不是工作日就往前找到最近的工作日。工作日走請假系統同一套（含補班）。
 */
function ia_improve_due(PDO $db, string $lastAuditDate): string
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $lastAuditDate)) return '';
    if (!function_exists('eg_leave_is_workday')) require_once __DIR__ . '/leave_lib.php';
    $d = new DateTime($lastAuditDate);
    $d->modify('+1 month');
    for ($i = 0; $i < 14; $i++) {
        if (eg_leave_is_workday($db, $d->format('Y-m-d'))) break;
        $d->modify('-1 day');
    }
    return $d->format('Y-m-d');
}

/** DB 當天（PHP date() 是 UTC、MySQL 是本地時間，混用會差一天） */
function ia_today(PDO $db): string
{
    try { return (string)$db->query("SELECT CURDATE()")->fetchColumn(); }
    catch (Throwable $e) { return date('Y-m-d'); }
}

/* ============================ 編號 ============================ */

/**
 * 稽核件號：西元年後兩碼 + MMDD + 3 位流水，例 241216001（2024.12.16 第 1 件）
 * 依「稽核日期（稽核起）」產生，不是建檔當天——補歷史單據時編號才跟紙本對得起來
 * （2024 兩張紙本 241115001／241216001 就是用稽核日期編的）。沒填稽核起時才退回通知日期。
 */
function ia_next_case_no(PDO $db, string $baseDate, int $exceptCaseId = 0): string
{
    $ts = strtotime($baseDate ?: 'now');
    if (!$ts) $ts = time();
    // 2026-08-27 使用者指定改用「西元年後兩碼＋MMDD＋3 位流水」（例 241216001），
    // 與 IA 單號（IA+西元後兩碼+MMDD+2位）同一套年份寫法，不再混用民國年。
    $prefix = date('ymd', $ts);
    try {
        // 重編時要把「自己」排除掉，否則同一天重算會一直往後跳號
        $sql = "SELECT case_no FROM ia_case WHERE case_no LIKE ?"
             . ($exceptCaseId ? " AND case_id<>?" : "") . " ORDER BY case_no DESC LIMIT 1";
        $st  = $db->prepare($sql);
        $st->execute($exceptCaseId ? [$prefix . '%', $exceptCaseId] : [$prefix . '%']);
        $last = (string)($st->fetchColumn() ?: '');
        $n = $last !== '' ? ((int)substr($last, -3)) + 1 : 1;
    } catch (Throwable $e) { $n = 1; }
    return $prefix . sprintf('%03d', $n);
}

/** 稽核件號的基準日：稽核起，沒填才退回通知日期 */
function ia_case_no_base(array $case): string
{
    $af = trim((string)($case['audit_from'] ?? ''));
    if ($af !== '' && $af !== '0000-00-00') return $af;
    return (string)($case['notify_date'] ?? '');
}

/**
 * 稽核日期被改過（或編號是舊規則留下來的）時把件號重編。
 * 產品開發評估表／PFMEA 的 *_sync_doc_no() 同一套想法：編號前八碼永遠＝表單上的日期。
 * **只重編還是草稿、且未執行的**——已發出／執行中／已結案的紙本上印著舊號，改了會對不起來。
 * 回傳 ['changed'=>bool, 'old'=>string, 'new'=>string]
 */
function ia_case_sync_no(PDO $db, int $caseId): array
{
    $out = ['changed' => false, 'old' => '', 'new' => ''];
    try {
        $st = $db->prepare("SELECT case_id, case_no, notify_date, audit_from, status, executed
                              FROM ia_case WHERE case_id=? AND COALESCE(is_deleted,0)=0");
        $st->execute([$caseId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) return $out;
        $out['old'] = $out['new'] = (string)$c['case_no'];
        if ((string)$c['status'] !== 'draft' || (int)$c['executed'] === 1) return $out;

        $base = ia_case_no_base($c);
        $ts   = strtotime($base ?: 'now');
        if (!$ts) return $out;
        $prefix = date('ymd', $ts);
        // 已經是這個日期開頭的就不動（流水號不重排，免得同一天的幾張互相換號）
        if (strncmp((string)$c['case_no'], $prefix, 6) === 0 && strlen((string)$c['case_no']) === 9) return $out;

        $no = ia_next_case_no($db, $base, $caseId);
        $db->prepare("UPDATE ia_case SET case_no=? WHERE case_id=?")->execute([$no, $caseId]);
        $out['new'] = $no;
        $out['changed'] = ($no !== $out['old']);
    } catch (Throwable $e) {}
    return $out;
}

/**
 * IA 單號：IA + 西元後兩碼 + MMDD + 2 位流水，例 IA24121601
 * 依「稽核日期」產生（同上理由）。
 */
function ia_next_nc_no(PDO $db, string $auditDate): string
{
    $ts = strtotime($auditDate ?: 'now');
    if (!$ts) $ts = time();
    $prefix = 'IA' . date('y', $ts) . date('md', $ts);
    try {
        $st = $db->prepare("SELECT nc_no FROM ia_nc WHERE nc_no LIKE ? ORDER BY nc_no DESC LIMIT 1");
        $st->execute([$prefix . '%']);
        $last = (string)($st->fetchColumn() ?: '');
        $n = $last !== '' ? ((int)substr($last, -2)) + 1 : 1;
    } catch (Throwable $e) { $n = 1; }
    return $prefix . sprintf('%02d', $n);
}

/* ============================ 年度計劃表 ============================ */

/** 該年度「實際實施」＝該部門在該月真的被稽核過（有已執行的案件且該部門在受稽單位列） */
function ia_plan_actual_map(PDO $db, int $year): array
{
    $out = [];
    try {
        $st = $db->prepare(
            "SELECT cd.dept_id,
                    MONTH(COALESCE(cd.audited_date, c.executed_date, c.audit_from, c.notify_date)) AS m
               FROM ia_case_dept cd
               JOIN ia_case c ON c.case_id = cd.case_id
              WHERE c.year=? AND COALESCE(c.is_deleted,0)=0 AND c.executed=1 AND cd.dept_id IS NOT NULL");
        $st->execute([$year]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $m = (int)$r['m'];
            if ($m < 1 || $m > 12) continue;
            // 受稽單位群組：稽核「生產2廠」也要算成「生產部」那一欄的 ◎（歸戶到代表部門）
            $out[ia_unit_key_of_dept($db, (int)$r['dept_id']) . '-' . $m] = 1;
        }
    } catch (Throwable $e) {}
    return $out;
}

/** 年度計劃表完整內容（部門欄、○格子、◎格子） */
function ia_plan_get(PDO $db, int $year): ?array
{
    $st = $db->prepare("SELECT * FROM ia_plan WHERE year=? AND COALESCE(is_deleted,0)=0 LIMIT 1");
    $st->execute([$year]);
    $plan = $st->fetch(PDO::FETCH_ASSOC);
    if (!$plan) return null;
    $pid = (int)$plan['plan_id'];

    $st = $db->prepare("SELECT pd.*, d.name AS cur_name FROM ia_plan_dept pd
                        LEFT JOIN department d ON d.id=pd.dept_id
                        WHERE pd.plan_id=? ORDER BY pd.sort_order, pd.pd_id");
    $st->execute([$pid]);
    $depts = $st->fetchAll(PDO::FETCH_ASSOC);

    $st = $db->prepare("SELECT dept_id, month, planned, note FROM ia_plan_cell WHERE plan_id=? AND planned=1");
    $st->execute([$pid]);
    $cells = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $cells[(int)$r['dept_id'] . '-' . (int)$r['month']] = $r['note'] ?: '1';

    $plan['depts']  = $depts;
    // 這裡一律維持 PHP 陣列（dashboard 會對它 count()／foreach）。
    // 送給前端之前才轉成物件——理由見 API 的 plan_get。
    $plan['cells']  = $cells;
    $plan['actual'] = ia_plan_actual_map($db, $year);
    return $plan;
}

/* ============================ 查檢表題庫 ============================ */

/** AS9100 條文題庫 */
function ia_as_clauses(PDO $db, bool $activeOnly = true): array
{
    try {
        $sql = "SELECT * FROM ia_as_clause" . ($activeOnly ? " WHERE is_active=1" : "")
             . " ORDER BY sort_order, clause_id";
        return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
}

/* ---- 條文的「作業項目」（2026-09-11）------------------------------------------
 * 條文的「建立的文件、表單」是自由文字（`名稱(編號)`，以空白或換行分隔），
 * 所以要先把裡面的**文件編號**撈出來，才知道這一條可以挑哪些作業項目。
 * 編號格式全站一致：`1-GM-01`／`2-GM-06-02`（階-部門碼-序號[-序號]）。
 */
function ia_clause_doc_nos(?string $docRef): array
{
    if (!$docRef) return [];
    preg_match_all('/\d-[A-Za-z]{2,3}-\d{2}(?:-\d{2})*[A-Za-z]?/u', (string)$docRef, $m);
    return array_values(array_unique($m[0] ?? []));
}

/**
 * 這一條可以挑的作業項目，依文件分組：[ ['doc_id','doc_no','doc_name','tasks'=>[['task_id','task_name'],…]], … ]
 * 文件編號打錯／該文件已刪除時那一份自然不會出現（不報錯，題庫本來就允許自由填寫）。
 */
function ia_clause_doc_tasks(PDO $db, ?string $docRef): array
{
    $nos = ia_clause_doc_nos($docRef);
    if (!$nos) return [];
    try {
        $in = implode(',', array_fill(0, count($nos), '?'));
        $st = $db->prepare("SELECT id, doc_no, doc_name, COALESCE(is_obsolete,0) AS is_obsolete FROM as_document
                             WHERE is_deleted=0 AND doc_no IN ($in) ORDER BY doc_no");
        $st->execute($nos);
        $docs = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
    if (!$docs) return [];
    $tasks = eg_asdoc_tasks($db, array_column($docs, 'id'));
    $byDoc = [];
    foreach ($tasks as $t) {
        $byDoc[(int)$t['doc_id']][] = ['task_id'=>(int)$t['task_id'], 'task_name'=>(string)$t['task_name']];
    }
    $out = [];
    foreach ($docs as $d) {
        $out[] = ['doc_id'=>(int)$d['id'], 'doc_no'=>(string)$d['doc_no'], 'doc_name'=>(string)$d['doc_name'],
                  'is_obsolete'=>(int)$d['is_obsolete'], 'tasks'=>$byDoc[(int)$d['id']] ?? []];
    }
    return $out;
}

/** 已挑選的作業項目：clause_id => [['task_id','task_name','doc_no','doc_name'],…]（$clauseIds 留空＝全部） */
function ia_clause_task_map(PDO $db, array $clauseIds = []): array
{
    $out = [];
    try {
        $sql = "SELECT ct.clause_id, t.task_id, t.task_name, d.doc_no, d.doc_name
                  FROM ia_as_clause_task ct
                  JOIN as_doc_task t ON t.task_id = ct.task_id
                  JOIN as_document d ON d.id = t.doc_id AND d.is_deleted = 0";
        $arg = [];
        $clauseIds = array_values(array_unique(array_filter(array_map('intval', $clauseIds))));
        if ($clauseIds) {
            $sql .= " WHERE ct.clause_id IN (" . implode(',', array_fill(0, count($clauseIds), '?')) . ")";
            $arg = $clauseIds;
        }
        $sql .= " ORDER BY d.doc_no, t.sort_order, t.task_id";
        $st = $db->prepare($sql);
        $st->execute($arg);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['clause_id']][] = ['task_id'=>(int)$r['task_id'], 'task_name'=>(string)$r['task_name'],
                                            'doc_no'=>(string)$r['doc_no'], 'doc_name'=>(string)$r['doc_name']];
        }
    } catch (Throwable $e) {}
    return $out;
}

/**
 * 存某一條文挑選的作業項目。
 * 鐵律8：只收「真的屬於這一條所列文件」的項目——否則直打 API 就能把任意文件的項目掛上來，
 * 畫面上會出現跟這條完全無關的用途標籤。回傳實際寫入的筆數。
 */
function ia_clause_tasks_save(PDO $db, int $clauseId, array $taskIds, ?string $docRef = null): int
{
    if ($docRef === null) {
        $st = $db->prepare("SELECT doc_ref FROM ia_as_clause WHERE clause_id=?");
        $st->execute([$clauseId]);
        $docRef = (string)($st->fetchColumn() ?: '');
    }
    $allow = [];
    foreach (ia_clause_doc_tasks($db, $docRef) as $d) {
        foreach ($d['tasks'] as $t) $allow[(int)$t['task_id']] = true;
    }
    $ids = [];
    foreach ($taskIds as $t) { $t = (int)$t; if ($t > 0 && isset($allow[$t])) $ids[$t] = true; }
    $ids = array_keys($ids);

    $db->prepare("DELETE FROM ia_as_clause_task WHERE clause_id=?")->execute([$clauseId]);
    if ($ids) {
        $ins = $db->prepare("INSERT IGNORE INTO ia_as_clause_task (clause_id, task_id) VALUES (?,?)");
        foreach ($ids as $t) $ins->execute([$clauseId, $t]);
    }
    return count($ids);
}

/**
 * 系統稽核紀錄表的題庫＝AS 文件裡的「表單」。
 * 直接查 as_document 現況，不另存一份（鐵律4：另存一份會在文件改名／作廢後繼續顯示舊內容）。
 */
function ia_system_forms(PDO $db): array
{
    try {
        $rows = $db->query(
            "SELECT d.id, d.doc_no, d.doc_name, d.doc_type
               FROM as_document d
              WHERE d.doc_type='表單' AND COALESCE(d.is_obsolete,0)=0
              ORDER BY d.doc_no")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        try {
            $rows = $db->query("SELECT d.id, d.doc_no, d.doc_name, d.doc_type FROM as_document d
                                 WHERE d.doc_type='表單' ORDER BY d.doc_no")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e2) { $rows = []; }
    }
    // 同一編號可能有多筆（改版另存一列），只留一筆
    $seen = []; $out = [];
    foreach ($rows as $r) {
        $k = (string)$r['doc_no'];
        if (isset($seen[$k])) continue;
        $seen[$k] = 1; $out[] = $r;
    }
    return $out;
}

/**
 * 績效執行稽核查檢表的題庫＝KPI 模組的指標（kpi_as_indicator）＋該年度目標值。
 * 目標值來源 kpi_as_indicator_year（有年度版本），抓不到就退回指標本身的敘述。
 */
function ia_kpi_indicators(PDO $db, int $year): array
{
    $rows = [];
    try {
        $rows = $db->query("SELECT indicator_id, item_no, name, clause, stat_desc, freq
                              FROM kpi_as_indicator WHERE is_active=1
                             ORDER BY sort_order, item_no")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
    $meta = [];
    try {
        $st = $db->prepare("SELECT * FROM kpi_as_indicator_year WHERE `year`=?");
        $st->execute([$year]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($r['indicator_id'])) $meta[(int)$r['indicator_id']] = $r;
        }
    } catch (Throwable $e) {}
    foreach ($rows as &$r) {
        $id = (int)$r['indicator_id'];
        $y  = $meta[$id] ?? [];
        $r['dept_name'] = (string)($y['dept_name'] ?? $y['owner_dept'] ?? '');
        $target = '';
        foreach (['target_text', 'target', 'goal', 'target_desc'] as $k) {
            if (isset($y[$k]) && trim((string)$y[$k]) !== '') { $target = trim((string)$y[$k]); break; }
        }
        if ($target === '') $target = trim((string)($r['stat_desc'] ?? ''));
        $r['target_text'] = $target;
    }
    unset($r);
    return $rows;
}

/* ---- 表單 → 品質管理系統要求（AS 條文）反查（2026-09-15 使用者交辦）-------------------
 * 系統稽核紀錄表查的是「某一份表單」，但開不符合通知單時「違反條文」要填的是 AS9100 條文。
 * 條文題庫的 doc_ref 本來就寫著「這一條建立了哪些文件、表單」，所以反過來查就得到
 * 「這份表單對應到哪幾條要求」——**不另外建一張對照表**（鐵律4：兩份對照表遲早走鐘，
 * 而且條文題庫本來就會改）。
 * 回傳 doc_no => [ ['clause_id'=>, 'clause_text'=>], … ]
 */
function ia_clause_map_by_doc_no(PDO $db): array
{
    static $cache = null;
    if ($cache !== null) return $cache;
    $out = [];
    foreach (ia_as_clauses($db) as $c) {
        if ((int)$c['is_header'] === 1) continue;                 // 章節標題列不是要求本身
        foreach (ia_clause_doc_nos($c['doc_ref'] ?? '') as $no) {
            $out[$no][] = ['clause_id' => (int)$c['clause_id'], 'clause_text' => (string)$c['clause_text']];
        }
    }
    return $cache = $out;
}

/** 條文清單 → 不符合通知單「違反條文」欄位文字（一條一行；欄位長度 300） */
function ia_clause_ref_text(array $clauses, int $max = 300): string
{
    $t = [];
    foreach ($clauses as $c) {
        $x = trim((string)($c['clause_text'] ?? ''));
        if ($x !== '' && !in_array($x, $t, true)) $t[] = $x;
    }
    return mb_substr(implode("\n", $t), 0, $max);
}

/** AS 文件編號的部門代碼（編號第二段），如 2-SM-01-02 → SM */
function ia_doc_dept_code(?string $docNo): string
{
    if (!$docNo) return '';
    return preg_match('/^\s*\d-([A-Za-z]{2,3})-/', (string)$docNo, $m) ? strtoupper($m[1]) : '';
}

/**
 * 系統稽核紀錄表的題庫（表單清單）＋「這份表單屬於哪個部門」＋「對應到哪幾條要求」。
 * 部門一律由編號的部門代碼推導（as_dept_code，不寫死），所以新增部門代碼不必回頭改這裡。
 */
function ia_system_forms_full(PDO $db): array
{
    $codes = ia_as_dept_code_names($db);
    $cmap  = ia_clause_map_by_doc_no($db);
    $out = [];
    foreach (ia_system_forms($db) as $f) {
        $code = ia_doc_dept_code($f['doc_no'] ?? '');
        $f['dept_code'] = $code;
        $f['dept_name'] = $codes[$code] ?? ($code !== '' ? $code : '未分類');
        $f['clauses']   = $cmap[(string)$f['doc_no']] ?? [];
        $out[] = $f;
    }
    return $out;
}

/* ---- 績效執行稽核查檢表（2-GM-06-03）：全部自動判定 ----------------------------------
 * 2026-09-15 使用者拍板三件事：
 *   ①這張表稽核的是**去年一整年**（2025 年建立＝稽核 2024 年度），所以不分上／下半年。
 *   ②受稽人＝KPI 頁面（views/news/KPI.php）設定的**擔當者**，且部門／職稱要正確——
 *     擔當者有兼任問題（何沐桐主職技術課工程師、兼生管組組長，KPI 上兩個部門各有指標），
 *     所以職稱一定要用「該指標登記的那個部門」去解析，不可以拿主職或職級最高的那筆。
 *   ③達成／沒達成自動判定：**該年度只要有任一次未達標就算沒達成**。
 * 判定一律走 KPI 模組自己的 kpi_as_display_value()／kpi_as_below_target()，不自己再寫一套。
 */
function ia_kpi_audit_year(?string $checkDate): int
{
    $y = (int)substr((string)($checkDate ?: date('Y-m-d')), 0, 4);
    return $y - 1;                       // 今年建立＝稽核去年整年度
}

/** 擔當者的部門：優先用 owner_dept_id，沒設就從 owner_display「姓名/部門」拆出來 */
function ia_kpi_owner_dept_name(array $iy): string
{
    $disp = (string)($iy['owner_display'] ?? '');
    if (strpos($disp, '/') !== false) {
        $p = explode('/', $disp);
        $d = trim((string)end($p));
        if ($d !== '') return $d;
    }
    return '';
}

/**
 * 該年度每一項 KPI 指標的稽核列（含自動判定結果）。
 * 回傳每列：indicator_id, dept_name, name, target_text, owner_id, owner_name,
 *           owner_dept_name, owner_position_name, result(ok/ng/''), detail, months
 */
function ia_kpi_audit_rows(PDO $db, int $year): array
{
    require_once __DIR__ . '/kpi_as_lib.php';
    $rows = [];
    try {
        $st = $db->prepare(
            "SELECT i.indicator_id, i.item_no, i.name, i.freq, i.value_type, i.stat_desc,
                    y.owner_user_id, y.owner_dept_id, y.owner_position_id, y.owner_display,
                    y.source_mode, y.target_direction, y.target_value, y.target_unit, y.target_text
               FROM kpi_as_indicator i
               JOIN kpi_as_indicator_year y ON y.indicator_id = i.indicator_id AND y.`year` = ?
              WHERE i.is_active = 1 AND COALESCE(y.is_active,1) = 1
              ORDER BY i.sort_order, i.item_no");
        $st->execute([$year]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
    if (!$rows) return [];

    // 該年度所有月值一次撈回來（逐列查會變成 21×12 次查詢）
    $vals = [];
    try {
        $st = $db->prepare("SELECT * FROM kpi_as_monthly_value WHERE `year`=?");
        $st->execute([$year]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $v) $vals[(int)$v['indicator_id']][(int)$v['month']] = $v;
    } catch (Throwable $e) {}

    // 擔當者的職稱：一定要用「該指標登記的那個部門」的職務（兼任）
    $posts = [];
    try { foreach (eg_people_posts($db, []) as $p) $posts[(int)$p['id']][] = $p; } catch (Throwable $e) {}
    $unitName = [];
    try {
        foreach ($db->query("SELECT id, name FROM department")->fetchAll(PDO::FETCH_ASSOC) as $d)
            $unitName[(int)$d['id']] = (string)$d['name'];
    } catch (Throwable $e) {}

    $out = [];
    foreach ($rows as $r) {
        $iid  = (int)$r['indicator_id'];
        $oid  = (int)($r['owner_user_id'] ?? 0);
        $dept = (int)($r['owner_dept_id'] ?? 0) ? ($unitName[(int)$r['owner_dept_id']] ?? '') : ia_kpi_owner_dept_name($r);
        $oname = ''; $opos = '';
        if ($oid) {
            $cands = $posts[$oid] ?? [];
            foreach ($cands as $p) {
                $oname = (string)$p['user_cname'];
                if (($dept !== '' && (string)$p['dept_name'] === $dept)
                 || ((int)($r['owner_dept_id'] ?? 0) && (int)$p['dept_id'] === (int)$r['owner_dept_id'])) {
                    $opos = (string)$p['position_name'];
                    if ($dept === '') $dept = (string)$p['dept_name'];
                    break;
                }
            }
            if ($oname === '') {
                $q = $db->prepare("SELECT user_cname FROM `user` WHERE id=?"); $q->execute([$oid]);
                $oname = (string)($q->fetchColumn() ?: '');
            }
            if ($opos === '' && $cands) {          // 該部門查不到職務（例如事後調動）→ 退回主職，但不改部門
                foreach ($cands as $p) { if ((int)$p['is_main'] === 1) { $opos = (string)$p['position_name']; break; } }
                if ($opos === '') $opos = (string)$cands[0]['position_name'];
            }
        }
        if ($oname === '') {                        // 連擔當者都沒設：退回 owner_display 的姓名段
            $disp = (string)($r['owner_display'] ?? '');
            $oname = trim(explode('/', $disp)[0] ?? '');
        }

        // 目標文字：優先用設定的 target_text，沒有才用 方向+值+單位 組出來
        $target = trim((string)($r['target_text'] ?? ''));
        if ($target === '' && $r['target_value'] !== null) {
            $dir = ['gte' => '以上', 'lte' => '以下', 'yes' => ''][$r['target_direction']] ?? '';
            $target = rtrim(rtrim(number_format((float)$r['target_value'], 2, '.', ''), '0'), '.')
                    . (string)$r['target_unit'] . $dir;
        }
        if ($target === '') $target = trim((string)($r['stat_desc'] ?? ''));

        // 判定：該年度**任一次**未達標就是沒達成（使用者拍板）
        $iy = ['target_value' => $r['target_value'], 'target_direction' => $r['target_direction'],
               'freq' => $r['freq'], 'source_mode' => $r['source_mode']];
        $months = kpi_as_valid_months($iy);
        $fail = []; $have = 0; $miss = [];
        foreach ($months as $m) {
            $mv = $vals[$iid][$m] ?? null;
            $v  = kpi_as_display_value($mv);
            if ($v === null) { $miss[] = $m; continue; }
            $have++;
            if (kpi_as_below_target($v, $iy)) {
                $fail[] = ['month' => $m, 'value' => $v];
            }
        }
        $result = $fail ? 'ng' : ($have ? 'ok' : '');
        $unit = (string)$r['target_unit'];
        $detail = '';
        if ($fail) {
            $detail = $year . ' 年 ' . implode('、', array_map(function ($f) use ($unit) {
                return $f['month'] . '月（' . rtrim(rtrim(number_format($f['value'], 2, '.', ''), '0'), '.') . $unit . '）';
            }, $fail)) . ' 未達標，目標 ' . $target;
        } elseif ($have) {
            $detail = $year . ' 年共 ' . $have . ' 筆實績全部達標，目標 ' . $target;
        } else {
            $detail = $year . ' 年沒有任何實績資料（KPI 尚未填報），無法自動判定';
        }
        if ($miss && $have) $detail .= '；未填報月份：' . implode('、', $miss);

        $out[] = [
            'indicator_id' => $iid,
            'item_no'      => (int)$r['item_no'],
            'name'         => (string)$r['name'],
            'freq'         => (string)$r['freq'],
            'freq_label'   => ['monthly'=>'每月','quarterly'=>'每季','halfyear'=>'每半年','yearly'=>'每年'][$r['freq']] ?? (string)$r['freq'],
            'dept_name'    => $dept,
            'target_text'  => $target,
            'owner_id'     => $oid ?: null,
            'owner_name'   => $oname,
            'owner_position_name' => $opos,
            'result'       => $result,
            'detail'       => $detail,
            'fail_months'  => array_column($fail, 'month'),
            'have'         => $have,
        ];
    }
    return $out;
}

/* ============================ 產品型態稽核表 2-DC-03-02 ============================
 * 2026-09-22 使用者交辦：併入內稽執行（只放內稽，不在型態識別文件管制表那一頁另開入口）。
 *
 * 為什麼是「查檢表的第四種種類」而不是新開一支模組：
 *   紙本 2-DC-03-02 的欄位與 2-DC-03-01 型態識別文件管制表**完全一樣**
 *   （項次／型態項目名稱／型態生效日期／型態類別／版別文件編號），只多一欄「審查結果」。
 *   而 2-DC-03-01 早就 E 化在 views/TD/type_id_ctrl_doc.php，所以這張表要的其實是
 *   「把某一張管制表的每一列抄過來、逐列判合格／不合格」——那正是 ia_check/ia_check_item
 *   這套查檢表引擎在做的事，再刻一份就是第二套一模一樣的東西（鐵律4）。
 *
 * 三個使用者拍板的口徑（2026-09-22）：
 *   ①入口只放內稽（程序書雖寫「年度內稽及有追溯必要時」，但實務上就是內稽時做）；
 *   ②管制表上被標「不列入」（is_excluded=1）的那幾列**不帶進稽核表**；
 *   ③判不合格一律開**內稽不符合通知單**（紙本註記寫「品質異常單／內稽不符合通知單」兩種，
 *     統一走 IA 單，才連得回這次稽核的案件與稽核員）。
 *
 * 項目列的顯示內容（生效日期、版別／文件編號）一律走共用庫 type_id_ctrl_item_view()
 * 即時解析，**不在這裡自己再解析一次**——管制表那一列連到的是外來文件／PFMEA／NAS 檔案，
 * 解析規則只有那一支才是對的。
 */

/** 可以拿來建產品型態稽核表的「型態識別文件管制表」清單（供挑選） */
function ia_type_ctrl_docs(PDO $db, string $kw = '', int $limit = 300): array
{
    $sql = "SELECT h.id, h.doc_no, h.review_status,
                   COALESCE(cl.customer,'') AS customer_name,
                   COALESCE(ds.D_Setting_Id,'') AS part_no,
                   (SELECT COUNT(*) FROM type_id_ctrl_item i
                     WHERE i.doc_id=h.id AND i.is_deleted=0 AND i.is_excluded=0) AS item_cnt
              FROM type_id_ctrl_doc h
              LEFT JOIN customer_list cl ON cl.customer_id = h.customer_id
              LEFT JOIN d_setting ds ON ds.d_id = h.part_d_id
             WHERE h.is_deleted=0";
    $args = [];
    $kw = trim($kw);
    if ($kw !== '') {
        $sql .= " AND (h.doc_no LIKE ? OR ds.D_Setting_Id LIKE ? OR cl.customer LIKE ?)";
        $like = '%' . $kw . '%';
        $args = [$like, $like, $like];
    }
    $sql .= " ORDER BY h.created_at DESC LIMIT " . max(1, min(1000, $limit));
    try {
        $st = $db->prepare($sql);
        $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
    foreach ($rows as &$r) { $r['item_cnt'] = (int)$r['item_cnt']; $r['id'] = (int)$r['id']; }
    unset($r);
    return $rows;
}

/** 這一張管制表的表頭（客戶／產品編號／管制表編號）——即時查，不隨查檢表存快照 */
function ia_type_ctrl_head(PDO $db, int $docId): array
{
    if ($docId <= 0) return [];
    /* **一定要在這裡也 require**：本函式會呼叫 type_id_ctrl_process_header_summary()，
       而整段包在 catch(Throwable) 裡——沒載入時丟的是 Error，會被一起吃掉、回傳空陣列，
       症狀是「挑得到管制表，按建立卻說『型態識別文件管制表不存在或已刪除』」（2026-09-22 實測踩到）。 */
    require_once __DIR__ . '/type_id_ctrl_lib.php';
    try {
        $st = $db->prepare("SELECT h.id, h.doc_no, h.part_d_id,
                                   COALESCE(cl.customer,'') AS customer_name,
                                   COALESCE(ds.D_Setting_Id,'') AS part_no
                              FROM type_id_ctrl_doc h
                              LEFT JOIN customer_list cl ON cl.customer_id = h.customer_id
                              LEFT JOIN d_setting ds ON ds.d_id = h.part_d_id
                             WHERE h.id=? AND h.is_deleted=0");
        $st->execute([$docId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return [];
        $r['id'] = (int)$r['id'];
        $r['process_summary'] = type_id_ctrl_process_header_summary($db, (int)$r['part_d_id']);
        return $r;
    } catch (Throwable $e) { return []; }
}

/**
 * 這一張管制表要帶進稽核表的項目列。
 * 使用者拍板：**被標「不列入」的不帶**（is_excluded=1）。
 * 顯示內容走共用庫 type_id_ctrl_item_view()（即時解析連結，不快照）。
 */
function ia_type_ctrl_items(PDO $db, int $docId): array
{
    if ($docId <= 0) return [];
    require_once __DIR__ . '/type_id_ctrl_lib.php';
    try {
        $st = $db->prepare("SELECT * FROM type_id_ctrl_item
                             WHERE doc_id=? AND is_deleted=0 AND is_excluded=0 ORDER BY seq, id");
        $st->execute([$docId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $it) $out[] = type_id_ctrl_item_view($db, $it);
        return $out;
    } catch (Throwable $e) { return []; }
}

/* ======================= 產品型態稽核表：抽樣自動建立 =======================
 * 2026-09-22 使用者交辦：「產品型態稽核表要有自動建立的功能，這應該是可以選定哪幾個月份
 * 出貨的資料中隨機選定料號（要可以設定排除的客戶／料號），預設抽 3 筆，但管理員可以更改。」
 *
 * 為什麼抽樣的母體是「出貨資料」而不是料號主檔：
 *   型態稽核問的是「**實際交出去的東西**，它的圖面／治夾具／報告版本對不對」，
 *   料號主檔有八千多筆、大部分是很久沒動的舊料號，從那裡抽等於抽到一堆不會出貨的東西。
 *
 * 三個一定要處理、不處理就會變成「抽出來卻建不了」的現實問題：
 *   ①**出貨的料號多半還沒有型態識別文件管制表**（實測 2026 年出貨 1,881 個料號只有 129 個有）。
 *     所以抽中沒有管制表的料號時，建立當下呼叫 type_id_ctrl_sync_part() 自動把管制表建起來
 *     （那正是型態識別文件管制表那一頁「掃描缺少的料號」在做的事，不另外刻一份）。
 *   ②**建出來可能是 0 項**（這個料號根本沒有任何外來文件／PFMEA／報告）——那種
 *     建了也是一張沒有題目的空表，所以抽樣預覽就先把項目數算出來、標成「沒有可稽核的文件」，
 *     預設不建立（可以按「換一筆」重抽）。
 *   ③**同一年不要重複抽到同一個料號**（預設排除今年已經建過產品型態稽核表的料號）。
 *
 * 抽樣本身刻意用 PHP 的 shuffle 不用 SQL 的 ORDER BY RAND()：母體要先扣掉排除清單與
 * 已稽核過的料號，那幾段在 PHP 端做比較清楚，母體也只有幾百到兩千筆。
 */

/** 預設抽樣筆數（管理員可在設定頁改；沒設定過＝使用者指定的 3 筆） */
function ia_type_sample_n(PDO $db): int
{
    $n = (int)(ia_settings($db)['ia_type_sample_n'] ?? 0);
    return ($n >= 1 && $n <= 50) ? $n : 3;
}

/**
 * 排除清單（客戶／料號）—— **只存 id，名稱一律即時查主檔**（鐵律4：存一份名稱下來，
 * 主檔改名之後排除規則會繼續顯示舊名稱而且不報錯）。
 * 客戶 id 是 char(11) 文字（C2005、T2001…）**不可以 intval**。
 *
 * @return array ['cust'=>[['id'=>'C2005','name'=>'和大'],…], 'part'=>[['d_id'=>1,'part_no'=>…,'customer_name'=>…],…]]
 */
function ia_type_excl_list(PDO $db): array
{
    $s = ia_settings($db);
    $dec = function ($raw) {
        $a = ((string)$raw === '') ? [] : json_decode((string)$raw, true);
        return is_array($a) ? $a : [];
    };
    $custIds = [];
    foreach ($dec($s['ia_type_excl_cust'] ?? '') as $v) {
        $v = trim((string)$v);
        if ($v !== '' && !in_array($v, $custIds, true)) $custIds[] = $v;
    }
    $partIds = [];
    foreach ($dec($s['ia_type_excl_part'] ?? '') as $v) {
        $v = (int)$v;
        if ($v > 0 && !in_array($v, $partIds, true)) $partIds[] = $v;
    }

    $cust = [];
    if ($custIds) {
        $in = implode(',', array_fill(0, count($custIds), '?'));
        try {
            $q = $db->prepare("SELECT customer_id, customer FROM customer_list WHERE customer_id IN ($in)");
            $q->execute($custIds);
            $map = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $map[(string)$r['customer_id']] = (string)$r['customer'];
            foreach ($custIds as $id) {
                // 主檔查不到的照樣列出來並講明白，不要安靜地從清單裡消失（看起來像設定自己不見了）
                $cust[] = ['id' => $id, 'name' => $map[$id] ?? '（客戶主檔查無此編號）'];
            }
        } catch (Throwable $e) {
            foreach ($custIds as $id) $cust[] = ['id' => $id, 'name' => ''];
        }
    }
    $part = [];
    if ($partIds) {
        $in = implode(',', array_fill(0, count($partIds), '?'));
        try {
            $q = $db->prepare("SELECT ds.d_id, ds.D_Setting_Id AS part_no, COALESCE(cl.customer,'') AS customer_name
                                 FROM d_setting ds LEFT JOIN customer_list cl ON cl.customer_id = ds.Customer_Id
                                WHERE ds.d_id IN ($in)");
            $q->execute($partIds);
            $map = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $map[(int)$r['d_id']] = $r;
            foreach ($partIds as $id) {
                $r = $map[$id] ?? null;
                $part[] = ['d_id' => $id, 'part_no' => $r ? (string)$r['part_no'] : '（料號主檔查無此筆）',
                           'customer_name' => $r ? (string)$r['customer_name'] : ''];
            }
        } catch (Throwable $e) {
            foreach ($partIds as $id) $part[] = ['d_id' => $id, 'part_no' => '', 'customer_name' => ''];
        }
    }
    return ['cust' => $cust, 'part' => $part];
}

/** 排除設定用的搜尋（客戶／料號一律從主檔挑，不給打字自由輸入＝打錯一個字規則永遠不會命中） */
function ia_type_excl_search(PDO $db, string $dim, string $kw, int $limit = 30): array
{
    $kw = trim($kw);
    if ($kw === '') return [];
    $like = '%' . $kw . '%';
    try {
        if ($dim === 'cust') {
            $q = $db->prepare("SELECT customer_id AS id, customer AS name, '' AS sub FROM customer_list
                                WHERE customer LIKE ? OR customer_id LIKE ?
                                ORDER BY customer LIMIT " . (int)$limit);
            $q->execute([$like, $like]);
            return $q->fetchAll(PDO::FETCH_ASSOC);
        }
        if ($dim === 'part') {
            $q = $db->prepare("SELECT ds.d_id AS id, ds.D_Setting_Id AS name, COALESCE(cl.customer,'') AS sub
                                 FROM d_setting ds LEFT JOIN customer_list cl ON cl.customer_id = ds.Customer_Id
                                WHERE ds.D_Setting_Id LIKE ?
                                ORDER BY ds.D_Setting_Id LIMIT " . (int)$limit);
            $q->execute([$like]);
            return $q->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $e) {}
    return [];
}

/** 有出貨資料的月份（抽樣跳窗的月份清單就是它，不要讓人挑到根本沒有出貨的月份） */
function ia_type_ship_months(PDO $db, int $limit = 36): array
{
    try {
        $q = $db->query("SELECT DATE_FORMAT(Order_date,'%Y-%m') ym, COUNT(*) c,
                                COUNT(DISTINCT d_setting_id) parts
                           FROM is_list WHERE Order_date IS NOT NULL AND d_setting_id > 0
                          GROUP BY ym ORDER BY ym DESC LIMIT " . max(1, $limit));
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) { $r['c'] = (int)$r['c']; $r['parts'] = (int)$r['parts']; }
        unset($r);
        return $rows;
    } catch (Throwable $e) { return []; }
}

/**
 * 「這個料號有沒有東西可以做型態稽核」的**快速**判定（d_id => 大約幾份文件）。
 *
 * 為什麼不直接用型態識別文件管制表那一頁的 type_id_ctrl_find_missing_parts()：
 *   那一支為了求完整，會用 JSON_CONTAINS 去 JOIN 報價附件，**實測單次要 14 分鐘**（847 秒），
 *   抽樣跳窗一開就卡死。這裡只取三個「有索引、查得動」的來源（實測 0.08 秒）：
 *   料號附件（外來文件／型態識別要列入的類別）、PFMEA、產品開發評估表。
 *
 * 所以它是**偏保守的下界**：報價附件與 ERP/資材報告這兩種來源沒有算進去，
 * 真正的項目數以 ia_type_sample_eval() 對抽中的那幾筆逐一精算為準（那一段才是寫進表裡的依據）。
 * 這裡的用途只有一個——把「連一份文件都沒有的料號」先排除在抽樣母體外，
 * 否則實測 829 個出貨料號裡抽三筆會有兩筆是空的，等於這個功能不能用。
 */
function ia_type_doc_hint_map(PDO $db): array
{
    static $cache = null;
    if ($cache !== null) return $cache;
    $out = [];
    $bump = function ($rows, $col) use (&$out) {
        foreach ($rows as $r) {
            $id = (int)$r[$col];
            if ($id > 0) $out[$id] = ($out[$id] ?? 0) + (int)$r['c'];
        }
    };
    try {
        require_once __DIR__ . '/imgedit_visibility.php';
        $cats = $db->query("SELECT id FROM quotation_file_categories
                             WHERE is_external_doc=1 OR type_id_ctrl_include=1")->fetchAll(PDO::FETCH_COLUMN);
        if ($cats) {
            $cond = [];
            foreach ($cats as $cid) $cond[] = "FIND_IN_SET(" . (int)$cid . ", REPLACE(COALESCE(pa.category_ids,''),' ',''))";
            $bump($db->query("SELECT pa.d_id, COUNT(*) c FROM part_attachments pa
                               WHERE pa.deleted_at IS NULL AND " . imgedit_sql_not_draft('pa') . "
                                 AND (" . implode(' OR ', $cond) . ") GROUP BY pa.d_id")->fetchAll(PDO::FETCH_ASSOC), 'd_id');
        }
    } catch (Throwable $e) {}
    foreach (['pfmea_doc', 'td_dev_eval'] as $t) {
        try {
            $bump($db->query("SELECT part_d_id, COUNT(*) c FROM `$t`
                               WHERE is_deleted=0 AND part_d_id IS NOT NULL GROUP BY part_d_id")->fetchAll(PDO::FETCH_ASSOC), 'part_d_id');
        } catch (Throwable $e) {}   // 模組沒安裝就少一個來源，不可以讓整個抽樣失敗
    }
    return $cache = $out;
}

/**
 * 抽樣母體：指定月份出貨過的料號（已扣掉排除清單）。
 * @param array $months ['2026-01','2026-02',…]
 * @param array $opt  skip_years=>[2026] 這幾年已經建過產品型態稽核表的料號不再抽
 *                    mode=>'auditable'（預設，只抽查得到文件的）／'has_doc'（只抽已有管制表的）／'all'（全部）
 */
function ia_type_sample_pool(PDO $db, array $months, array $opt = []): array
{
    $ym = [];
    foreach ($months as $m) {
        $m = trim((string)$m);
        if (preg_match('/^\d{4}-\d{2}$/', $m) && !in_array($m, $ym, true)) $ym[] = $m;
    }
    if (!$ym) return [];
    sort($ym);
    $from = $ym[0] . '-01';
    $to   = date('Y-m-t', strtotime(end($ym) . '-01'));

    $in = implode(',', array_fill(0, count($ym), '?'));
    $sql = "SELECT il.d_setting_id AS d_id,
                   COALESCE(ds.D_Setting_Id,'') AS part_no,
                   COALESCE(NULLIF(TRIM(ds.Customer_Id),''),'') AS cust_id,
                   COALESCE(cl.customer,'') AS customer_name,
                   COUNT(*) AS ship_cnt,
                   MAX(il.Order_date) AS last_ship,
                   SUBSTRING_INDEX(GROUP_CONCAT(ot.Order_oo ORDER BY il.Order_date DESC SEPARATOR '|'), '|', 1) AS order_no
              FROM is_list il
              JOIN d_setting ds ON ds.d_id = il.d_setting_id
         LEFT JOIN customer_list cl ON cl.customer_id = ds.Customer_Id
         LEFT JOIN order_track ot ON ot.Order_id = il.Order_id
             WHERE il.d_setting_id > 0
               AND il.Order_date BETWEEN ? AND ?
               AND DATE_FORMAT(il.Order_date,'%Y-%m') IN ($in)
             GROUP BY il.d_setting_id";
    try {
        $q = $db->prepare($sql);
        $q->execute(array_merge([$from, $to], $ym));
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
    if (!$rows) return [];

    $excl = ia_type_excl_list($db);
    $exCust = [];  foreach ($excl['cust'] as $c) $exCust[(string)$c['id']] = 1;
    $exPart = [];  foreach ($excl['part'] as $c) $exPart[(int)$c['d_id']] = 1;

    // 這幾個年度已經建過產品型態稽核表的料號（預設不再抽到）
    $audited = [];
    $skipYears = array_values(array_filter(array_map('intval', (array)($opt['skip_years'] ?? []))));
    if ($skipYears) {
        $yin = implode(',', array_fill(0, count($skipYears), '?'));
        try {
            $q = $db->prepare("SELECT DISTINCT h.part_d_id FROM ia_check k
                                 JOIN type_id_ctrl_doc h ON h.id = k.src_doc_id
                                WHERE k.kind='type' AND COALESCE(k.is_deleted,0)=0 AND k.year IN ($yin)");
            $q->execute($skipYears);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $v) $audited[(int)$v] = 1;
        } catch (Throwable $e) {}
    }

    // 已經有管制表的料號（順便帶回 doc_id 與項目數，預覽就看得到）
    $docMap = [];
    try {
        $q = $db->query("SELECT h.id, h.doc_no, h.part_d_id,
                                (SELECT COUNT(*) FROM type_id_ctrl_item i
                                  WHERE i.doc_id=h.id AND i.is_deleted=0 AND i.is_excluded=0) AS item_cnt
                           FROM type_id_ctrl_doc h WHERE h.is_deleted=0 AND h.part_d_id IS NOT NULL");
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $pid = (int)$r['part_d_id'];
            if (!isset($docMap[$pid])) {
                $docMap[$pid] = ['doc_id' => (int)$r['id'], 'doc_no' => (string)$r['doc_no'],
                                 'item_cnt' => (int)$r['item_cnt']];
            }
        }
    } catch (Throwable $e) {}

    $mode = (string)($opt['mode'] ?? 'auditable');
    $hint = ($mode === 'auditable') ? ia_type_doc_hint_map($db) : [];
    $out = [];
    foreach ($rows as $r) {
        $id = (int)$r['d_id'];
        if (isset($exPart[$id]))                       continue;
        if ($r['cust_id'] !== '' && isset($exCust[(string)$r['cust_id']])) continue;
        if (isset($audited[$id]))                      continue;
        $d = $docMap[$id] ?? null;
        if ($mode === 'has_doc' && !$d)                continue;
        /* 預設只抽「查得到文件」的：已經有管制表而且有項目，或至少有一份料號附件／PFMEA／開發評估表。
           連一份都查不到的抽出來也只會是一張沒有題目的空表（要連那些一起抽請選「全部出貨料號」）。 */
        if ($mode === 'auditable'
            && !($d && $d['item_cnt'] > 0)
            && empty($hint[$id]))                      continue;
        $out[] = ['d_id' => $id, 'part_no' => (string)$r['part_no'],
                  'cust_id' => (string)$r['cust_id'], 'customer_name' => (string)$r['customer_name'],
                  'ship_cnt' => (int)$r['ship_cnt'], 'last_ship' => (string)$r['last_ship'],
                  'order_no' => (string)($r['order_no'] ?? ''),
                  'doc_id' => $d ? $d['doc_id'] : 0, 'doc_no' => $d ? $d['doc_no'] : '',
                  'item_cnt' => $d ? $d['item_cnt'] : 0];
    }
    return $out;
}

/**
 * 抽 N 筆，並把每一筆「建得起來嗎、有幾項」算出來。
 * 沒有管制表的要即時試算「建立後會有幾項」——那一段會去掃附件與 PFMEA，所以**只對抽中的那幾筆做**。
 */
function ia_type_sample_draw(PDO $db, array $pool, int $n, array $skipIds = []): array
{
    $skip = [];
    foreach ($skipIds as $v) $skip[(int)$v] = 1;
    $cand = [];
    foreach ($pool as $p) { if (!isset($skip[(int)$p['d_id']])) $cand[] = $p; }
    if (!$cand) return [];
    shuffle($cand);
    $n = max(1, min(50, $n));
    $picks = array_slice($cand, 0, $n);
    foreach ($picks as &$p) $p = ia_type_sample_eval($db, $p);
    unset($p);
    return $picks;
}

/**
 * 單筆抽樣結果補上「建得起來嗎、有幾項」（抽一筆、換一筆共用同一份判定）。
 * state：ready＝已有管制表且有項目／will_create＝還沒有管制表，建立時自動產生／
 *        empty＝沒有任何可稽核的型態文件（不建議建立，請換一筆）
 */
function ia_type_sample_eval(PDO $db, array $p): array
{
    require_once __DIR__ . '/type_id_ctrl_lib.php';
    $p['est_item_cnt'] = (int)($p['item_cnt'] ?? 0);
    if ((int)($p['doc_id'] ?? 0) > 0 && $p['est_item_cnt'] > 0) {
        $p['state'] = 'ready';
        $p['state_text'] = '已有管制表 ' . $p['doc_no'] . '，' . $p['est_item_cnt'] . ' 項';
        return $p;
    }
    /* 管制表已經建了、卻一項都沒有（建立當時還沒有文件，之後才上傳）——
       這種不是「沒東西可稽核」，而是管制表沒同步過，建立時順手同步一次就有題目了。 */
    if ((int)($p['doc_id'] ?? 0) > 0) {
        $est = 0;
        try { $est = count(type_id_ctrl_fetch_ext_docs_for_part($db, (int)$p['d_id'])); }
        catch (Throwable $e) { $est = 0; }
        $p['est_item_cnt'] = $est;
        $p['state'] = $est > 0 ? 'will_sync' : 'empty';
        $p['state_text'] = $est > 0
            ? ('管制表 ' . $p['doc_no'] . ' 目前一項都沒有，建立時會自動同步（預估 ' . $est . ' 項）')
            : ('已有管制表 ' . $p['doc_no'] . '，但查不到任何型態文件（沒有東西可稽核）');
        return $p;
    }
    // 還沒有管制表：試算建立之後會帶進幾項（不寫入任何資料，真正建立在按下「建立」時才做）
    $est = 0;
    try { $est = count(type_id_ctrl_fetch_ext_docs_for_part($db, (int)$p['d_id'])); }
    catch (Throwable $e) { $est = 0; }
    $p['est_item_cnt'] = $est;
    $p['state'] = $est > 0 ? 'will_create' : 'empty';
    $p['state_text'] = $est > 0
        ? ('還沒有管制表，建立時會自動產生（預估 ' . $est . ' 項）')
        : '這個料號沒有任何型態文件（外來文件／PFMEA／報告都沒有），沒有東西可稽核';
    return $p;
}

/**
 * 依抽樣結果批次建立產品型態稽核表（一個料號一張）。
 *
 * ①沒有管制表的先呼叫 type_id_ctrl_sync_part() 建起來（與型態識別文件管制表那一頁同一支，不另刻）
 * ②建出來 0 項的**不建立**並回報原因——空的查檢表只會讓人以為系統壞了
 * ③**逐張各自 transaction**：其中一張建不了不該把其他張一起回滾
 *
 * @param array $picks [['d_id'=>1,'order_no'=>'OO…'],…]
 * @return array ['created'=>[…], 'skipped'=>[…]]
 */
function ia_type_sample_create(PDO $db, array $picks, array $head): array
{
    require_once __DIR__ . '/type_id_ctrl_lib.php';
    $created = []; $skipped = [];
    foreach ($picks as $pk) {
        $dsPk = (int)($pk['d_id'] ?? 0);
        if ($dsPk <= 0) continue;
        $partNo = '';
        try {
            $q = $db->prepare("SELECT D_Setting_Id FROM d_setting WHERE d_id=?");
            $q->execute([$dsPk]);
            $partNo = (string)($q->fetchColumn() ?: '');
        } catch (Throwable $e) {}
        if ($partNo === '') { $skipped[] = ['part_no' => '#' . $dsPk, 'reason' => '料號主檔查不到這一筆']; continue; }

        // 已有管制表就用它，沒有才建（建立同時把外來文件／PFMEA／報告帶進項目列）
        $docId = 0;
        try {
            $q = $db->prepare("SELECT id FROM type_id_ctrl_doc WHERE part_d_id=? AND is_deleted=0 ORDER BY id LIMIT 1");
            $q->execute([$dsPk]);
            $docId = (int)($q->fetchColumn() ?: 0);
        } catch (Throwable $e) {}
        $newDoc = false;
        if (!$docId) {
            /* **沒有文件的料號不可以先把管制表建起來再略過**——那會在型態識別文件管制表那一頁
               留下一堆 0 項的空管制表（而且是「系統自動同步」建的，沒人知道哪來的）。
               先確認真的有文件可帶，才建。 */
            $src = 0;
            try { $src = count(type_id_ctrl_fetch_ext_docs_for_part($db, $dsPk)); }
            catch (Throwable $e) { $src = 0; }
            if ($src <= 0) {
                $skipped[] = ['part_no' => $partNo,
                              'reason' => '這個料號查不到任何型態文件（外來文件／PFMEA／報告都沒有），'
                                        . '沒有東西可稽核，已略過（也沒有建立管制表）'];
                continue;
            }
            try {
                $r = type_id_ctrl_sync_part($db, $dsPk);
                $docId = (int)($r['doc_id'] ?? 0);
                $newDoc = !empty($r['is_new']);
            } catch (Throwable $e) {
                $skipped[] = ['part_no' => $partNo, 'reason' => '型態識別文件管制表建立失敗：' . $e->getMessage()];
                continue;
            }
        }
        if (!$docId) { $skipped[] = ['part_no' => $partNo, 'reason' => '建不出型態識別文件管制表']; continue; }

        $items = ia_check_build_items($db, 'type', (int)$head['year'], [], $docId);
        /* 管制表存在但一項都沒有：同步一次（多半是建立當時還沒有文件）。
           **有項目的管制表刻意不重新同步**——稽核要看的是「目前登記了什麼」，
           而同步會把已確認的管制表改成「需重新確認」，等於稽核動作反過來改到被稽核的文件。 */
        if (!$items && !$newDoc) {
            try {
                type_id_ctrl_sync_part($db, $dsPk);
                $items = ia_check_build_items($db, 'type', (int)$head['year'], [], $docId);
            } catch (Throwable $e) {}
        }
        if (!$items) {
            $skipped[] = ['part_no' => $partNo,
                          'reason' => '這個料號沒有任何可稽核的型態文件（管制表 0 項），已略過不建立'];
            continue;
        }

        $orderNo = mb_substr(trim((string)($pk['order_no'] ?? '')), 0, 60) ?: null;
        $db->beginTransaction();
        try {
            $db->prepare("INSERT INTO ia_check (case_id, year, kind, title, auditor_id, auditor_name,
                              auditor_dept_id, auditor_position_id, src_doc_id, order_no,
                              check_date, status, created_by, created_by_name, created_at, updated_at)
                          VALUES (?,?,'type',?,?,?,?,?,?,?,?, 'draft', ?,?, NOW(), NOW())")
               ->execute([($head['case_id'] ?: null), (int)$head['year'],
                          mb_substr(trim((string)($head['title'] ?? '')), 0, 150) ?: null,
                          (int)$head['auditor_id'], (string)$head['auditor_name'],
                          $head['auditor_dept'] ?: null, $head['auditor_pos'] ?: null,
                          $docId, $orderNo, (string)$head['check_date'],
                          (int)$head['uid'], (string)$head['uname']]);
            $kid = (int)$db->lastInsertId();
            $ins = $db->prepare("INSERT INTO ia_check_item (check_id, sort_order, is_header, col_a, col_b, col_c, col_d,
                                     ref_kind, ref_id) VALUES (?,?,?,?,?,?,?,?,?)");
            foreach ($items as $it) {
                $ins->execute([$kid, $it['sort_order'], $it['is_header'], $it['col_a'], $it['col_b'],
                               $it['col_c'], $it['col_d'], $it['ref_kind'], $it['ref_id']]);
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $skipped[] = ['part_no' => $partNo, 'reason' => '建立失敗：' . $e->getMessage()];
            continue;
        }
        $created[] = ['check_id' => $kid, 'd_id' => $dsPk, 'part_no' => $partNo,
                      'doc_id' => $docId, 'item_cnt' => count($items), 'new_doc' => $newDoc ? 1 : 0];
    }
    return ['created' => $created, 'skipped' => $skipped];
}

/** 依種類建出查檢表的初始題目列（勾選哪幾題由呼叫端決定，這裡只負責題庫轉成列） */
function ia_check_build_items(PDO $db, string $kind, int $year, array $pick = [], int $srcDocId = 0): array
{
    $items = [];
    if ($kind === 'as') {
        foreach (ia_as_clauses($db) as $c) {
            $id = (int)$c['clause_id'];
            if ($pick && !in_array($id, $pick, true)) continue;
            $items[] = ['is_header'=>(int)$c['is_header'], 'col_a'=>(string)$c['clause_text'],
                        'col_b'=>(string)($c['doc_ref'] ?? ''), 'col_c'=>null, 'col_d'=>null,
                        'ref_kind'=>'as_clause', 'ref_id'=>$id];
        }
    } elseif ($kind === 'system') {
        foreach (ia_system_forms($db) as $f) {
            $id = (int)$f['id'];
            if ($pick && !in_array($id, $pick, true)) continue;
            $items[] = ['is_header'=>0, 'col_a'=>(string)$f['doc_no'], 'col_b'=>(string)$f['doc_name'],
                        'col_c'=>null, 'col_d'=>null, 'ref_kind'=>'as_document', 'ref_id'=>$id];
        }
    } elseif ($kind === 'type') {
        /* 產品型態稽核表：題目＝某一張型態識別文件管制表的項目列（不列入的不帶，使用者拍板）。
           四個欄位對得剛剛好：col_a 型態項目名稱／col_b 型態生效日期／col_c 型態類別／
           col_d 版別·文件編號。判定（合格／不合格）由稽核員自己填，不自動帶。 */
        foreach (ia_type_ctrl_items($db, $srcDocId) as $t) {
            $id = (int)$t['id'];
            if ($pick && !in_array($id, $pick, true)) continue;
            $items[] = ['is_header' => 0,
                        'col_a' => (string)$t['item_name'],
                        'col_b' => (string)($t['effective_date'] ?? ''),
                        'col_c' => (string)($t['item_type_label'] ?? ''),
                        'col_d' => (string)($t['doc_no_text'] ?? ''),
                        'ref_kind' => 'type_item', 'ref_id' => $id];
        }
    } elseif ($kind === 'kpi') {
        // 2026-09-15 起：部門／目標／受稽人（擔當者）／達成與否全部自動帶，
        // 管理員只要填建立日期。判定結果一併寫進 result 與 evidence（所見證據）。
        foreach (ia_kpi_audit_rows($db, $year) as $k) {
            $id = (int)$k['indicator_id'];
            if ($pick && !in_array($id, $pick, true)) continue;
            $items[] = ['is_header'=>0, 'col_a'=>(string)$k['dept_name'], 'col_b'=>(string)$k['name'],
                        'col_c'=>(string)$k['target_text'], 'col_d'=>(string)$k['owner_name'],
                        'ref_kind'=>'kpi_indicator', 'ref_id'=>$id,
                        'result'=>(string)$k['result'], 'evidence'=>(string)$k['detail']];
        }
    }
    foreach ($items as &$it0) {
        if (!array_key_exists('result', $it0))   $it0['result'] = null;
        if (!array_key_exists('evidence', $it0)) $it0['evidence'] = null;
    }
    unset($it0);
    foreach ($items as $i => &$it) $it['sort_order'] = $i + 1;
    unset($it);
    return $items;
}

/* ---- 績效沒達成 → 自動開立異常矯正處理單（CAR）------------------------------------
 * 2026-09-15 使用者交辦：績效執行稽核查檢表「沒達成」的項目要自動開 CAR
 * （views/QA/correction_order.php），單上要寫清楚哪個年度、哪些月份沒達成、達成率／合格條件，
 * 並固定加上一句「請說明原因及確認是否需要調整KPI目標?」。
 * **不自己再寫一套 CAR 流程**：配號、簽章、紀錄、通知一律用 CAR 模組自己的函式，
 * 這裡只負責組出內容並寫入 car_order（CAR 的建立端點吃的是表單 POST，不能直接呼叫）。
 */
function ia_car_create_from_kpi(PDO $db, array $check, array $item, int $uid, string $uname): array
{
    require_once __DIR__ . '/car_lib.php';
    require_once __DIR__ . '/car_notify.php';

    /* 開單人／通知者＝**這張查檢表的稽核人**，不是按下按鈕的人（2026-09-21 使用者要求）。
       管理員代開時，矯正單上的填表人與通知寄件者原本會變成管理員自己，
       受稽單位收到通知會看不出是誰稽核出來的。查檢表沒指定稽核人才退回操作者。 */
    $auId   = (int)($check['auditor_id'] ?? 0);
    $auName = trim((string)($check['auditor_name'] ?? ''));
    if ($auId > 0) {
        if ($auName === '') {   // 姓名沒存下來時回查，不可以留著操作者的姓名配稽核人的 id
            $qn = $db->prepare("SELECT user_cname FROM user WHERE id=?");
            $qn->execute([$auId]);
            $auName = trim((string)($qn->fetchColumn() ?: ''));
        }
        $uid = $auId; $uname = ($auName !== '' ? $auName : $uname);
    }

    $year    = ia_kpi_audit_year((string)($check['check_date'] ?? ''));
    $bizDate = substr((string)($check['check_date'] ?? ''), 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $bizDate)) $bizDate = date('Y-m-d');
    $deptName = trim((string)($item['col_a'] ?? ''));
    $target   = trim((string)($item['col_c'] ?? ''));
    $owner    = trim((string)($item['col_d'] ?? ''));

    // 判定明細：優先用建立查檢表時算好的「所見證據」（那就是未達標月份與數值）
    $detail = trim((string)($item['evidence'] ?? ''));
    $rowNow = null;
    foreach (ia_kpi_audit_rows($db, $year) as $k) {
        if ((int)$k['indicator_id'] === (int)($item['ref_id'] ?? 0)) { $rowNow = $k; break; }
    }
    if ($detail === '' && $rowNow) $detail = (string)$rowNow['detail'];
    $freqLab = $rowNow['freq_label'] ?? '';

    $desc = '【' . $year . ' 年度 績效執行稽核查檢表（2-GM-06-03）】' . "\n"
          . '指標項目：' . trim((string)($item['col_b'] ?? '')) . ($deptName !== '' ? '（' . $deptName . '）' : '') . "\n"
          . '統計週期：' . ($freqLab !== '' ? $freqLab : '—') . "\n"
          . '合格條件（KPI 目標）：' . ($target !== '' ? $target : '—') . "\n"
          . '稽核結果：沒達成' . "\n"
          . '未達成情形：' . ($detail !== '' ? $detail : '—') . "\n"
          . '請說明原因及確認是否需要調整KPI目標?';

    // 責任單位：以指標登記的部門為準（名稱→id；查不到就不綁部門，單子照樣開得出來）
    $deptId = null;
    if ($deptName !== '') {
        $q = $db->prepare("SELECT id FROM department WHERE name=? ORDER BY id LIMIT 1");
        $q->execute([$deptName]);
        $deptId = (int)($q->fetchColumn() ?: 0) ?: null;
    }
    $ownerId = null;
    if ($owner !== '' && $rowNow && !empty($rowNow['owner_id'])) $ownerId = (int)$rowNow['owner_id'];

    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        $no = car_alloc_numbers($db, 1, date('Ymd', strtotime($bizDate)))[0];
        $db->prepare(
            "INSERT INTO car_order (car_no, group_no, source_type, source_no, source_desc,
                 fill_date, found_date, created_by, created_by_name,
                 resp_type, resp_dept_id, resp_person_id, resp_display,
                 abnormal_desc, status, stage_since, created_at, updated_at)
             VALUES (?,?, 'OTHER', ?,?, ?,?, ?,?, ?,?,?,?, ?, 'open', NOW(), NOW(), NOW())")
           ->execute([$no, $no,
                      mb_substr('2-GM-06-03 ' . $year . '年度績效執行稽核查檢表', 0, 50),
                      mb_substr(trim((string)($item['col_b'] ?? '')), 0, 255),
                      $bizDate, $bizDate, $uid, $uname,
                      $deptId ? 'dept' : null, $deptId, $ownerId,
                      mb_substr(trim($deptName . ($owner !== '' ? ' ' . $owner : '')), 0, 120) ?: null,
                      $desc]);
        $carId = (int)$db->lastInsertId();

        // 異常說明由填表人自動簽章（與 CAR 建立端點同一條規則）
        $db->prepare("INSERT INTO car_signature (car_id, section, signed_by, signed_name, signed_at, signed_date_label)
                      VALUES (?, 'desc', ?, ?, NOW(), ?)")
           ->execute([$carId, $uid, $uname, eg_fmt_date($bizDate)]);
        car_log($db, $carId, 'create', $uid, $uname, '由 ' . $year . ' 年度績效執行稽核查檢表自動開立');

        // 擔當者就是回覆人，免主管再指派一次
        if ($ownerId) {
            $db->prepare("UPDATE car_order SET status='assigned', assigned_to=?, assigned_to_name=?,
                             assigned_by=?, assigned_by_name=?, assigned_at=NOW(), stage_since=NOW() WHERE id=?")
               ->execute([$ownerId, $owner, $uid, $uname, $carId]);
            car_log($db, $carId, 'assign', $uid, $uname, 'KPI 擔當者「' . $owner . '」自動指定為回覆人');
        }
        $db->prepare("UPDATE ia_check_item SET car_id=?, remark=? WHERE item_id=?")
           ->execute([$carId, $no, (int)$item['item_id']]);
        if ($own) $db->commit();
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }

    try {   // 通知（走 CAR 模組自己的通知，推播失敗不影響開單）
        $ro = $db->prepare("SELECT * FROM car_order WHERE id=?"); $ro->execute([$carId]);
        $o = $ro->fetch(PDO::FETCH_ASSOC) ?: [];
        if ($o) {
            if (!empty($o['assigned_to'])) {
                car_notify($db, $carId, car_notify_title('🔧', $o, '指派您回覆'),
                    car_notify_body($db, $o, '本單由內部稽核（績效執行稽核查檢表）自動開立，請說明原因並確認是否需要調整 KPI 目標。'),
                    [(int)$o['assigned_to']], $uid, 'reply');
                car_notify($db, $carId, car_notify_title('📣', $o, '貴單位被開立矯正單'),
                    car_notify_body($db, $o, '由內部稽核自動開立。'),
                    array_diff(car_primary_recipients($db, $o), [(int)$o['assigned_to']]), $uid);
            } else {
                car_notify($db, $carId, car_notify_title('🔧', $o, '待指派回覆人'),
                    car_notify_body($db, $o, '由內部稽核（績效執行稽核查檢表）自動開立。'),
                    car_primary_recipients($db, $o), $uid);
            }
        }
    } catch (Throwable $e) {}

    return ['car_id' => $carId, 'car_no' => $no];
}

/**
 * AS稽核查檢表依「系統稽核紀錄表」自動判定合格／不合格（2026-09-15 使用者交辦）。
 * 規則：一條要求（條文）底下列了哪些文件表單是題庫本來就寫好的（doc_ref），
 *   ①那些表單只要有任何一份在來源的系統稽核紀錄表被判**不合格** → 這一條就是不合格，
 *     並在「所見證據或建議」列出是哪幾份（編號＋名稱＋IA 單號），方便跟系統稽核紀錄表比對；
 *   ②全部都合格（至少查過一份） → 合格；
 *   ③一份都沒查到 → **不判定**（留白給稽核員自己看），不要亂猜成合格。
 * 回傳 ['ng'=>n, 'ok'=>n, 'skip'=>n]
 */
/**
 * @param int|array $srcCheckId 一張或**多張**系統稽核紀錄表（2026-09-21 使用者要求可多選同一次稽核的幾張）
 */
function ia_as_apply_system_result(PDO $db, int $checkId, $srcCheckId): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)$srcCheckId))));
    if (!$ids) return ['ng' => 0, 'ok' => 0, 'skip' => 0];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT i.col_a, i.col_b, i.result, n.nc_no
                          FROM ia_check_item i LEFT JOIN ia_nc n ON n.nc_id = i.nc_id
                         WHERE i.check_id IN ($in) AND i.is_header=0 AND i.ref_kind='as_document'");
    $st->execute($ids);
    $forms = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $no = trim((string)$r['col_a']);
        if ($no === '') continue;
        /* 同一份表單在好幾張紀錄表裡都出現時：**不合格優先**。
           與單張時的規則一致（只要有一份不合格，這一條就是不合格），
           否則後讀到的那一張若是合格，會把前一張的不合格蓋掉。 */
        if (isset($forms[$no]) && $forms[$no]['result'] === 'ng') continue;
        $forms[$no] = ['name' => (string)$r['col_b'], 'result' => (string)$r['result'], 'nc_no' => (string)($r['nc_no'] ?? '')];
    }
    $out = ['ng' => 0, 'ok' => 0, 'skip' => 0];
    if (!$forms) return $out;

    $st = $db->prepare("SELECT item_id, ref_id, ref_kind, col_b FROM ia_check_item
                         WHERE check_id=? AND is_header=0 AND ref_kind IN ('as_clause','as_step')");
    $st->execute([$checkId]);
    $items = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$items) return $out;

    $refs = [];
    foreach ($db->query("SELECT clause_id, doc_ref FROM ia_as_clause")->fetchAll(PDO::FETCH_ASSOC) as $c)
        $refs[(int)$c['clause_id']] = (string)($c['doc_ref'] ?? '');

    $upd = $db->prepare("UPDATE ia_check_item SET result=?, evidence=? WHERE item_id=?");
    foreach ($items as $it) {
        $ngs = []; $oks = [];
        foreach (ia_clause_doc_nos($it['ref_kind'] === 'as_step' ? (string)$it['col_b'] : ($refs[(int)$it['ref_id']] ?? '')) as $no) {
            if (!isset($forms[$no])) continue;
            $f = $forms[$no];
            if ($f['result'] === 'ng') $ngs[] = $no . ' ' . $f['name'] . ($f['nc_no'] !== '' ? '（' . $f['nc_no'] . '）' : '');
            elseif ($f['result'] === 'ok') $oks[] = $no . ' ' . $f['name'];
        }
        if ($ngs) {
            $upd->execute(['ng', '系統稽核紀錄表不合格：' . implode('；', $ngs), (int)$it['item_id']]);
            $out['ng']++;
        } elseif ($oks) {
            $upd->execute(['ok', '系統稽核紀錄表已查核：' . implode('；', $oks), (int)$it['item_id']]);
            $out['ok']++;
        } else {
            $out['skip']++;
        }
    }
    return $out;
}

/* ============================ 依業務日期回推當時職務（ai-rules/22） ============================ */

/**
 * 某部門在「該業務日期當時」的主管（受審查單位主管、責任主管都用它）。
 * 規則（ai-rules/22 四坑）：
 *   ①一律以單據業務日期回推，不是 CURDATE()
 *   ②兼任常才是簽核身分 → 取職級最高（level 最小）那一筆，不只看主職
 *   ③業務日期在過去、回推不到人時**不可退回現況解析器**（會把現在才上任的人蓋到舊文件上），
 *     寧可回 null 少一個章；今日／未來的單據才允許退回 eg_org_dept_manager()
 *   ④過去日期要放行已離職者（那天他本來就在職）
 * 回傳 ['id','name','position_name','department_name'] 或 null
 */
function ia_dept_head_asof(PDO $db, ?int $deptId, ?string $bizDate): ?array
{
    if (!$deptId) return null;
    $today = ia_today($db);
    $date  = ($bizDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $bizDate)) ? $bizDate : $today;

    if ($date >= $today) {
        // 今日／未來：優先用現況解析（原鏈），回不到再往下用歷史快照
        $deptIds = ia_unit_dept_scope($db, $deptId);
        if (!$deptIds) $deptIds = eg_dept_subtree_ids($db, $deptId) ?: [$deptId];
        $m = eg_org_dept_manager($db, $deptIds);
        if ($m) {
            return ['id'=>(int)$m['id'], 'name'=>(string)$m['user_cname'],
                    'position_name'=>(string)($m['position_name'] ?? ''), 'department_name'=>''];
        }
    }
    $list = ia_dept_heads_asof($db, $deptId, $date, true);
    if (!$list) return null;                 // 過去日期查不到就回 null，絕不退回現況
    $best = $list[0];
    unset($best['level'], $best['is_manager'], $best['department_id'], $best['position_id']);
    return $best;
}

/**
 * 某部門（含受稽單位群組與子部門）在「該業務日期當時」的**全部**主管人選。
 * 2026-09-21 使用者要求：受稽核人／受審查單位主管／責任主管的下拉**只能列這個單位的主管**，
 * 不可以像原本那樣攤開全公司的人——那種清單在畫面上根本挑不到人，也很容易挑到別單位的人。
 * 判定與 ia_dept_head_asof() 同一套（ai-rules/22 四坑），差別只在這支回整份清單、那支回第一位。
 *
 * @param bool $onlyManagers true＝只列有職級（position_level）的主管；false＝該單位全部人員
 * @return array 職級高者在前
 */
function ia_dept_heads_asof(PDO $db, ?int $deptId, ?string $bizDate, bool $onlyManagers = true): array
{
    if (!$deptId) return [];
    $today  = ia_today($db);
    $date   = ($bizDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $bizDate)) ? $bizDate : $today;
    $isPast = ($date < $today);

    // 受稽單位若是群組，主管要在整個群組（含各成員部門的子部門）裡找
    $deptIds = ia_unit_dept_scope($db, $deptId);
    if (!$deptIds) $deptIds = eg_dept_subtree_ids($db, $deptId) ?: [$deptId];

    try { $snapAll = eg_position_snapshot_at_bulk($db, $date); } catch (Throwable $e) { $snapAll = []; }
    if (!$snapAll) return [];

    // position_id → level（職級），沒設 level 的職稱不算主管
    $lvl = [];
    try {
        foreach ($db->query("SELECT position_id, level FROM position_level WHERE level IS NOT NULL")
                    ->fetchAll(PDO::FETCH_ASSOC) as $r) $lvl[(int)$r['position_id']] = (int)$r['level'];
    } catch (Throwable $e) { $lvl = []; }
    if ($onlyManagers && !$lvl) return [];

    /* 在職判定一律用 `user.state`（不是 user_status），口徑與全站共用的 eg_people_list_asof() 相同：
       90（共用／特殊帳號）與 99（超級管理員）永遠不列——原本只擋 user_status=90，
       所以「超級管理員」會被當成管理課的主管人選列進下拉（原本只取第一名時看不出來，攤開成清單就現形了）。
       過去日期放行「那天還沒離職」的人（離職日沒登錄的就不放行，與共用庫同一條規則）。 */
    $stateMap = [];
    try {
        foreach ($db->query("SELECT id, user_cname, COALESCE(state,1) AS st, COALESCE(user_status,0) AS us,
                                    leave_date FROM `user`")
                    ->fetchAll(PDO::FETCH_ASSOC) as $r) $stateMap[(int)$r['id']] = $r;
    } catch (Throwable $e) {}

    $out = [];
    foreach ($snapAll as $uid => $snap) {
        $uid = (int)$uid;
        $ur  = $stateMap[$uid] ?? null;
        if (!$ur) continue;
        $st = (int)$ur['st'];
        if ((int)$ur['us'] === 90 || $st === 90 || $st === 99) continue;   // 共用帳號／超級管理員永不列入
        if ($st === 0) {                                                   // 已離職：只有「那天還在職」才放行
            if (!$isPast) continue;
            if (empty($ur['leave_date']) || (string)$ur['leave_date'] < $date) continue;
        }
        foreach ((array)$snap as $s) {
            $pid = (int)($s['position_id'] ?? 0);
            $did = (int)($s['department_id'] ?? 0);
            if (!$pid || !in_array($did, $deptIds, true)) continue;
            $isMgr = isset($lvl[$pid]);
            if ($onlyManagers && !$isMgr) continue;
            // 名稱一律用 id 回查現名（快照裡是當時凍結的舊名，部門改過名就會印出已經不用的名字）
            $cand = ['id'=>$uid, 'name'=>(string)$ur['user_cname'],
                     'position_name'   => ia_position_name_now($db, $pid, (string)($s['position_name'] ?? '')),
                     'department_name' => ia_dept_name_now($db, $did, (string)($s['department_name'] ?? '')),
                     'department_id'   => $did, 'position_id' => $pid,
                     'level'           => $isMgr ? $lvl[$pid] : 9999,
                     'is_manager'      => $isMgr ? 1 : 0];
            // 同一個人在範圍內可能有好幾個職務（兼任）：只留職級最高的那一個，免得下拉出現重複的人
            if (!isset($out[$uid]) || $cand['level'] < $out[$uid]['level']) $out[$uid] = $cand;
        }
    }
    $rows = array_values($out);
    usort($rows, function ($a, $b) {
        if ($a['level'] !== $b['level']) return $a['level'] <=> $b['level'];   // 職級高者在上
        return strcmp($a['department_name'] . $a['name'], $b['department_name'] . $b['name']);
    });
    return $rows;
}

/**
 * 某人在該業務日期當時「掛在哪一個部門」（責任主管的候選範圍就是由它推出來的）。
 * 一個人可能兼好幾個職務，所以要先在 $preferDeptIds（受稽核單位的範圍）裡找，
 * 找不到才退回他職級最高的那個職務——否則會拿他在別單位的兼任職去列候選人。
 */
function ia_person_dept_asof(PDO $db, int $uid, ?string $bizDate, array $preferDeptIds = []): int
{
    if ($uid <= 0) return 0;
    $date = ($bizDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $bizDate)) ? $bizDate : ia_today($db);
    try { $snap = eg_position_snapshot_at($db, $uid, $date); } catch (Throwable $e) { $snap = []; }
    if (!$snap) return 0;
    $lvl = [];
    try {
        foreach ($db->query("SELECT position_id, level FROM position_level WHERE level IS NOT NULL")
                    ->fetchAll(PDO::FETCH_ASSOC) as $r) $lvl[(int)$r['position_id']] = (int)$r['level'];
    } catch (Throwable $e) {}
    $pick = 0; $pickLvl = 99999; $pickIn = false;
    foreach ($snap as $s) {
        $did = (int)($s['department_id'] ?? 0);
        $pid = (int)($s['position_id'] ?? 0);
        if (!$did) continue;
        $in  = ($preferDeptIds && in_array($did, $preferDeptIds, true));
        $l   = $lvl[$pid] ?? 9999;
        // 優先序：在受稽核單位範圍內 > 職級高 > 先遇到的
        if (!$pick || ($in && !$pickIn) || ($in === $pickIn && $l < $pickLvl)) {
            $pick = $did; $pickLvl = $l; $pickIn = $in;
        }
    }
    return $pick;
}

/**
 * 不符合通知單三個人員欄位的候選清單（2026-09-21 使用者要求）。
 *   受稽核人／受審查單位主管 → 受稽核單位的主管
 *   責任主管               → 受審查單位主管**所在部門**的主管
 * 候選一律依這張單的稽核日期回推當時職務（ai-rules/22）。
 * 查不到任何主管時**退回該單位的全部人員**並標記 fallback——回一份空清單的話，
 * 那一格就再也填不了，而且畫面上完全看不出原因。
 */
function ia_nc_candidates(PDO $db, ?int $deptId, ?string $date, ?int $headId = 0): array
{
    $out = ['head'=>[], 'auditee'=>[], 'resp'=>[], 'resp_dept_id'=>0, 'resp_dept_name'=>'',
            'head_fallback'=>0, 'resp_fallback'=>0];
    if (!$deptId) return $out;

    $heads = ia_dept_heads_asof($db, $deptId, $date, true);
    if (!$heads) { $heads = ia_dept_heads_asof($db, $deptId, $date, false); $out['head_fallback'] = $heads ? 1 : 0; }
    $out['head']    = $heads;
    $out['auditee'] = $heads;

    /* 責任主管：2026-09-21 起「受審查單位主管」欄位已取消，候選就直接看**受稽核單位**。
       （原本是先看受審查單位主管掛在哪個部門，那個欄位沒了就沒有推導的起點了。）
       $headId 保留在簽名上只為了相容舊呼叫端，有送就仍以那個人的部門為準。 */
    $rDept = (int)$deptId;
    if ((int)$headId > 0) {
        $scope = ia_unit_dept_scope($db, (int)$deptId);
        if (!$scope) $scope = eg_dept_subtree_ids($db, (int)$deptId) ?: [(int)$deptId];
        $rDept = ia_person_dept_asof($db, (int)$headId, $date, $scope) ?: (int)$deptId;
    }
    $out['resp_dept_id']   = $rDept;
    $out['resp_dept_name'] = ia_dept_name_now($db, $rDept, '');
    $resp = ia_dept_heads_asof($db, $rDept, $date, true);
    if (!$resp) { $resp = ia_dept_heads_asof($db, $rDept, $date, false); $out['resp_fallback'] = $resp ? 1 : 0; }
    $out['resp'] = $resp;
    return $out;
}

/** 某人在某業務日期當時的部門／職稱（圖章用） */
function ia_identity_asof(PDO $db, int $uid, ?string $bizDate): array
{
    if ($uid <= 0) return ['dept'=>'', 'position'=>''];
    $date = ($bizDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $bizDate)) ? $bizDate : ia_today($db);
    try { $snap = eg_position_snapshot_at($db, $uid, $date); } catch (Throwable $e) { $snap = []; }
    if (!$snap) return ['dept'=>'', 'position'=>''];
    $lvl = [];
    try {
        foreach ($db->query("SELECT position_id, level FROM position_level WHERE level IS NOT NULL")
                    ->fetchAll(PDO::FETCH_ASSOC) as $r) $lvl[(int)$r['position_id']] = (int)$r['level'];
    } catch (Throwable $e) {}
    // 兼任常才是簽核身分：有職級的優先，其中取職級最高；都沒職級才取主職
    $pick = null;
    foreach ($snap as $s) {
        $pid = (int)($s['position_id'] ?? 0);
        if (!isset($lvl[$pid])) continue;
        if ($pick === null || $lvl[$pid] < $lvl[(int)$pick['position_id']]) $pick = $s;
    }
    if ($pick === null) {
        foreach ($snap as $s) { if (!empty($s['is_main'])) { $pick = $s; break; } }
        if ($pick === null) $pick = $snap[0];
    }
    /* 名稱一律用 department_id／position_id **回查目前的名稱**，查不到才退回快照裡凍結的舊名
       （2026-09-16 使用者回報：會議紀錄印出「技術部」，但 department 表裡根本沒有這個名字）。
       原因：`user_position_history` 的快照把「當時的名稱」也一起存進 JSON，部門後來由
       「技術部」改名成「技術課」，快照裡仍是舊名。**改名不是改組織**——同一個 department_id
       就是同一個單位，要印現在的名字；只有那個 id 真的被刪掉了才退回快照名（至少還看得懂）。
       共用的 eg_people_posts_asof() 本來就是這樣做，這裡沒跟上＝兩份規則走鐘（鐵律4）。 */
    return ['dept'     => ia_dept_name_now($db, (int)($pick['department_id'] ?? 0), (string)($pick['department_name'] ?? '')),
            'position' => ia_position_name_now($db, (int)($pick['position_id'] ?? 0), (string)($pick['position_name'] ?? ''))];
}

/** 部門現名（依 id）；id 不存在才回退快照裡的舊名。整份表只查一次 */
function ia_dept_name_now(PDO $db, int $id, string $fallback = ''): string
{
    static $map = null;
    if ($map === null) {
        $map = [];
        try {
            foreach ($db->query("SELECT id, name FROM department")->fetchAll(PDO::FETCH_ASSOC) as $r)
                $map[(int)$r['id']] = (string)$r['name'];
        } catch (Throwable $e) {}
    }
    return $map[$id] ?? $fallback;
}

/** 職稱現名（依 id）；id 不存在才回退快照裡的舊名 */
function ia_position_name_now(PDO $db, int $id, string $fallback = ''): string
{
    static $map = null;
    if ($map === null) {
        $map = [];
        try {
            foreach ($db->query("SELECT id, name FROM position")->fetchAll(PDO::FETCH_ASSOC) as $r)
                $map[(int)$r['id']] = (string)$r['name'];
        } catch (Throwable $e) {}
    }
    return $map[$id] ?? $fallback;
}

/* ============================ 列印簽章格解析 ============================ */

/**
 * 列印用的簽章人。來源由模組設定決定（IA_SIGN_SOURCES），不寫死人名。
 * $ctx: ['leader_id','leader_name','maker_id','maker_name','biz_date']
 * 回傳 ['id','name','dept','position'] 或 null（留白）
 */
function ia_sign_person(PDO $db, string $source, array $ctx): ?array
{
    $uid = 0; $name = '';
    switch ($source) {
        case 'top':
        case 'mgr_rep': {
            $key = ($source === 'top') ? 'top_approver' : 'mgmt_rep';
            $u = eg_org_user($db, $key);
            if (!$u) { $u = eg_org_user($db, 'top_approver'); }
            if ($u) { $uid = (int)($u['id'] ?? 0); $name = (string)($u['user_cname'] ?? ''); }
            break;
        }
        case 'leader':
            $uid = (int)($ctx['leader_id'] ?? 0); $name = (string)($ctx['leader_name'] ?? '');
            break;
        case 'maker':
            $uid = (int)($ctx['maker_id'] ?? 0);  $name = (string)($ctx['maker_name'] ?? '');
            break;
        default:
            return null;
    }
    if (!$uid && $name === '') return null;
    if ($name === '' && $uid) {
        try {
            $st = $db->prepare("SELECT user_cname FROM `user` WHERE id=?");
            $st->execute([$uid]); $name = (string)($st->fetchColumn() ?: '');
        } catch (Throwable $e) {}
    }
    $idt = ia_identity_asof($db, $uid, (string)($ctx['biz_date'] ?? ''));
    return ['id'=>$uid, 'name'=>$name, 'dept'=>$idt['dept'], 'position'=>$idt['position']];
}

/**
 * 「這一格該由誰簽」——畫面上的審查／核准欄位與列印圖章用**同一支**解析（2026-09-16 使用者回報：
 * 年度計畫上顯示的審查人跟「設定→列印簽章→審查格」設的人不同）。
 * 原本送審時把 reviewer 寫成「按下送審的那個人」，列印卻依設定解析成管理代表，兩邊自然對不起來。
 *
 * $which: 'review'（審查格）／'approve'（核准格）
 * 設定是「（留白，紙本手蓋）」或解析不到人時，退回 $fallback（通常＝操作者），
 * 才不會出現一張「已核准但看不出是誰核准」的單據。
 */
function ia_sign_slot_person(PDO $db, string $which, array $ctx, array $fallback): array
{
    $set    = ia_settings($db);
    $source = (string)($set[$which === 'review' ? 'ia_sign_review' : 'ia_sign_approve'] ?? '');
    $p = $source !== '' ? ia_sign_person($db, $source, $ctx) : null;
    if ($p && (int)($p['id'] ?? 0) > 0 && (string)($p['name'] ?? '') !== '') {
        return ['id' => (int)$p['id'], 'name' => (string)$p['name'], 'from_setting' => true];
    }
    return ['id' => (int)($fallback['id'] ?? 0), 'name' => (string)($fallback['name'] ?? ''), 'from_setting' => false];
}

/** 自動簽核是否開啟（管理員設定；預設關閉＝維持人工按核准） */
/**
 * 自動簽核開關。**每一種表單各自一個開關**（2026-09-18 使用者回報：原本只有一個，
 * 而且畫面上寫的是「年度計畫表按下送審時…」，稽核通知單卻跟著被那個開關控制）。
 *   $what = 'plan'（年度計畫表，設定鍵 ia_auto_sign，保留原鍵名不動舊資料）
 *         | 'case'（稽核通知單，設定鍵 ia_auto_sign_case）
 */
function ia_auto_sign_on(PDO $db, string $what = 'plan'): bool
{
    $key = ($what === 'case') ? 'ia_auto_sign_case' : 'ia_auto_sign';
    return (string)(ia_settings($db)[$key] ?? '') === '1';
}

/**
 * 自動簽核的時間戳（ai-rules/21 鐵則3）：以「上一關卡完成的時間」為基準往後隨機 5～180 分鐘，
 * **加完跨過午夜就鎖回當天 23:59**（日期不可因為隨機偏移跨天）。
 * $baseAt 給 'Y-m-d H:i:s'；$bizDate 是該單據的業務日期（鎖回午夜時用它）。
 */
function ia_auto_sign_at(string $baseAt, string $bizDate): string
{
    $ts = strtotime($baseAt) ?: time();
    $at = $ts + random_int(5 * 60, 180 * 60);
    $endOfDay = strtotime(substr($baseAt, 0, 10) . ' 23:59:00');
    if ($at > $endOfDay) $at = $endOfDay;
    return date('Y-m-d H:i:s', $at);
}

/* ============================ 稽核通知單：完成／取消完成（2026-09-18 使用者要求） ============================
 * 使用者回報「狀態一直是草稿」——原因是 `case_status` 這支 API 從頭到尾**沒有任何呼叫端**，
 * 畫面上根本沒有按鈕可以把狀態推進去。現在補上明確的一步：
 *   ①填完按「完成」→ 鎖定不可再修改
 *   ②要改回去只有**內稽管理員**、而且要輸入**操作確認密碼**
 *   ③**完成之後才會送審核**（開了自動簽核就在完成的當下直接簽完）
 */

/** 這張通知單是不是已完成（完成之後一律不可修改） */
function ia_case_is_done(array $c): bool
{
    return in_array((string)($c['status'] ?? ''), ['issued', 'executing', 'closed'], true);
}

/**
 * 完成稽核通知單。
 * 業務日期（簽章要印的那個日期）沿用列印版的認定：製表日期，沒有才用通知日期（ai-rules/22）。
 * 自動簽核開啟時，核准／審查兩格在這一刻依「設定→列印簽章」解析並寫進單據——
 * 不開就留空，之後照紙本手蓋或由人工補。
 *
 * @return array ['status','auto_signed','approver','reviewer']
 */
/**
 * 系統稽核紀錄表的列順序：**受稽人部門 → 表單編號**（2026-09-18 使用者要求）。
 * 存檔與結案都會呼叫（唯一實作，兩邊各寫一次規則必定走鐘）。
 *
 * 部門依 `department.sort_order`（同一個部門的表單才會排在一起，順序與組織圖一致），
 * 沒指定受稽人的列排到最後；同部門內依表單編號自然排序（2-DC-01-04 這種分段編號直接比字串即可）。
 * AS 條文查檢表與績效查檢表**不動**——那兩張的題序本來就是題庫的順序。
 *
 * @return int 有沒有真的換過順序（換了幾列）
 */
function ia_check_items_resort(PDO $db, int $checkId): int
{
    try {
        $q = $db->prepare("SELECT kind FROM ia_check WHERE check_id=?");
        $q->execute([$checkId]);
        if ((string)($q->fetchColumn() ?: '') !== 'system') return 0;

        $q = $db->prepare("SELECT item_id, sort_order, col_a, auditee_dept_id
                             FROM ia_check_item WHERE check_id=? ORDER BY sort_order, item_id");
        $q->execute([$checkId]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) < 2) return 0;

        $dept = [];
        foreach ($db->query("SELECT id, name, COALESCE(sort_order,999) s FROM department")->fetchAll(PDO::FETCH_ASSOC) as $d) {
            $dept[(int)$d['id']] = ['s' => (int)$d['s'], 'n' => (string)$d['name']];
        }
        $key = function ($r) use ($dept) {
            $did = (int)($r['auditee_dept_id'] ?? 0);
            $d = $did ? ($dept[$did] ?? null) : null;
            // 沒填受稽人的列一律排到最後（還沒決定是誰要回答，排在前面會擋住已經排好的）
            return [$d ? $d['s'] : 99999, $d ? $d['n'] : '', $did];
        };
        $sorted = $rows;
        usort($sorted, function ($a, $b) use ($key) {
            $ka = $key($a); $kb = $key($b);
            for ($i = 0; $i < 3; $i++) {
                $c = is_int($ka[$i]) ? ($ka[$i] <=> $kb[$i]) : strcmp((string)$ka[$i], (string)$kb[$i]);
                if ($c) return $c;
            }
            $c = strnatcasecmp((string)$a['col_a'], (string)$b['col_a']);
            return $c ?: ((int)$a['item_id'] <=> (int)$b['item_id']);
        });

        $changed = 0;
        $upd = $db->prepare("UPDATE ia_check_item SET sort_order=? WHERE item_id=? AND check_id=?");
        foreach ($sorted as $i => $r) {
            $want = ($i + 1) * 10;
            if ((int)$r['sort_order'] === $want && (int)$rows[$i]['item_id'] === (int)$r['item_id']) continue;
            $upd->execute([$want, (int)$r['item_id'], $checkId]);
            $changed++;
        }
        return $changed;
    } catch (Throwable $e) { return 0; }
}

/** 最後一個單位稽核完，要比結束會議開始早這麼多分鐘（前端 IA_MEET_GAP 是同一個數字） */
const IA_MEET_GAP_MIN = 30;

/* ============================ 通知單完成：人員衝突檢查／通知／行事曆 ============================ */

/**
 * 事前會議時間檢查（前端同規則；案件儲存與完成時後端再驗一次）。
 * 規則：①會議日期不可晚於第一列（最早的）受稽日期 ②與會議同一天的受稽時段不可重疊
 *       ③會議要在第一列受稽開始前結束。$rows 是受稽列（需有 audited_date／audited_time）。
 * 回傳錯誤說明，空字串＝通過。
 */
function ia_pre_meet_check($date, $start, $end, array $rows, int $dur): string
{
    $date = (string)$date;
    if ($date === '' || !preg_match('/^(\d{1,2}):(\d{2})/', (string)$start, $m1)) return '';
    $ps = (int)$m1[1] * 60 + (int)$m1[2];
    $pe = preg_match('/^(\d{1,2}):(\d{2})/', (string)$end, $m2) ? ((int)$m2[1] * 60 + (int)$m2[2]) : $ps;
    if ($pe < $ps) return '事前會議的結束時間不可早於開始時間';
    $fmt = function ($m) { return sprintf('%02d:%02d', intdiv($m, 60), $m % 60); };
    $first = null;                                   // [date, minutes]
    foreach ($rows as $r) {
        $d = (string)($r['audited_date'] ?? '');
        if ($d === '') continue;
        $t = preg_match('/^(\d{1,2}):(\d{2})/', (string)($r['audited_time'] ?? ''), $tm) ? ((int)$tm[1] * 60 + (int)$tm[2]) : 0;
        if ($first === null || $d < $first[0] || ($d === $first[0] && $t < $first[1])) $first = [$d, $t];
    }
    if ($first === null) return '';
    if ($date > $first[0]) return '事前會議日期不可晚於第一列受稽日期（' . $first[0] . '）';
    foreach ($rows as $r) {
        if ((string)($r['audited_date'] ?? '') !== $date) continue;
        if (!preg_match('/^(\d{1,2}):(\d{2})/', (string)($r['audited_time'] ?? ''), $tm)) continue;
        $rs = (int)$tm[1] * 60 + (int)$tm[2];
        $re = $rs + $dur;
        if ($ps < $re && $pe > $rs) {
            return '事前會議 ' . $fmt($ps) . '~' . $fmt($pe) . ' 與受稽時段 ' . $fmt($rs) . '~' . $fmt($re) . ' 重疊';
        }
    }
    if ($date === $first[0] && $pe > $first[1]) {
        return '事前會議要在第一列受稽時間 ' . $fmt($first[1]) . ' 之前結束（目前結束於 ' . $fmt($pe) . '）';
    }
    return '';
}

/**
 * 這個會議紀錄是不是由內稽通知單建立／連結的（回傳 ['kind'=>'pre|end','case'=>ia_case 列] 或 null）。
 * 是的話，會議的日期、時間、地點一律由通知單決定且不可在會議紀錄修改（通知與實際才不會不符）。
 */
function ia_meeting_link(PDO $db, int $meetingId): ?array
{
    if ($meetingId <= 0) return null;
    try {
        $st = $db->prepare("SELECT * FROM ia_case WHERE COALESCE(is_deleted,0)=0 AND (pre_meeting_id=? OR end_meeting_id=?) LIMIT 1");
        $st->execute([$meetingId, $meetingId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) return null;
        $kind = ((int)$c['pre_meeting_id'] === $meetingId ? 'pre' : 'end');
        if (!ia_case_meet_fields($c, $kind)[0]) return null;      // 通知單沒設會議日期（舊單）＝不鎖定
        return ['kind' => $kind, 'case' => $c];
    } catch (Throwable $e) { return null; }
}

/** 通知單的會議日期／時間／地點（kind=pre|end）→ [date,start,end,place]（空值為 null） */
function ia_case_meet_fields(array $c, string $kind): array
{
    $p = $kind === 'pre' ? 'pre_meet_' : 'end_meet_';
    $v = function ($k) use ($c, $p) { $x = trim((string)($c[$p . $k] ?? '')); return $x === '' ? null : $x; };
    return [$v('date'), $v('start'), $v('end'), $v('place')];
}

/** 通知單存檔後，把已建立且仍是草稿／退回的會議紀錄日期時間地點同步成通知單的值 */
function ia_case_meetings_sync(PDO $db, int $caseId): void
{
    $st = $db->prepare("SELECT * FROM ia_case WHERE case_id=?");
    $st->execute([$caseId]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) return;
    foreach (['pre' => 'pre_meeting_id', 'end' => 'end_meeting_id'] as $kind => $col) {
        $mid = (int)($c[$col] ?? 0);
        if (!$mid) continue;
        [$d, $s, $e, $pl] = ia_case_meet_fields($c, $kind);
        if (!$d) continue;
        $db->prepare("UPDATE meeting_record SET meeting_date=?, start_time=?, end_time=?, location=?, updated_at=NOW()
                       WHERE meeting_id=? AND status IN ('draft','rejected')")
           ->execute([$d, $s, $e, $pl, $mid]);
    }
}

/** 通知單的受稽列依「過程＋日期＋時間」合併成場次，並把稽核員／陪檢員整理好 */
function ia_case_slots(PDO $db, array $c): array
{
    $caseId = (int)$c['case_id'];
    $dur = (int)($c['unit_minutes'] ?? 0) ?: 60;
    $rows = [];
    try {
        $st = $db->prepare("SELECT * FROM ia_case_dept WHERE case_id=? ORDER BY sort_order, cd_id");
        $st->execute([$caseId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
    if (!$rows) return [];
    $pmap = ia_cd_people_map($db, array_map(function ($r) { return (int)$r['cd_id']; }, $rows), $rows);
    $slots = [];
    foreach ($rows as $r) {
        $date = (string)($r['audited_date'] ?? '');
        $time = substr((string)($r['audited_time'] ?? ''), 0, 5);
        if ($date === '') continue;
        $k = trim((string)$r['start_process']) . '|' . $date . '|' . $time;
        if (!isset($slots[$k])) $slots[$k] = ['sp' => trim((string)$r['start_process']), 'date' => $date, 'time' => $time,
                                              'dur' => $dur, 'units' => [], 'aud' => [], 'esc' => []];
        $un = trim((string)($r['dept_name'] ?? ''));
        if ($un !== '' && !in_array($un, $slots[$k]['units'], true)) $slots[$k]['units'][] = $un;
        foreach (['auditor' => 'aud', 'escort' => 'esc'] as $kind => $dst) {
            foreach (($pmap[(int)$r['cd_id']][$kind] ?? []) as $p) {
                if ((int)$p['user_id'] > 0) $slots[$k][$dst][(int)$p['user_id']] = (string)$p['user_name'];
            }
        }
    }
    foreach ($slots as &$s) {
        $s['end'] = '';
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $s['time'], $m)) {
            $t = (int)$m[1] * 60 + (int)$m[2] + $s['dur'];
            $s['end'] = sprintf('%02d:%02d', min(23, intdiv($t, 60)), $t % 60);
        }
    }
    unset($s);
    return array_values($slots);
}

/** 稽核員／陪檢員在受稽時段內有請假或公出者：回傳說明陣列（空＝沒有衝突） */
function ia_case_people_conflicts(PDO $db, array $slots): array
{
    require_once __DIR__ . '/person_schedule_lib.php';
    $out = [];
    foreach ($slots as $s) {
        $uids = array_keys($s['aud'] + $s['esc']);
        if (!$uids) continue;
        try { $sch = eg_psched_for_users($db, $uids, $s['date'], $s['time'], $s['end']); } catch (Throwable $e) { continue; }
        foreach ($uids as $u) {
            foreach (($sch[$u] ?? []) as $it) {
                if (!in_array($it['source'] ?? '', ['leave', 'trip'], true) || empty($it['overlap'])) continue;
                $role = isset($s['aud'][$u]) ? '稽核員' : '陪檢員';
                $nm = $s['aud'][$u] ?? $s['esc'][$u] ?? ('#' . $u);
                $out[] = $s['sp'] . '（' . eg_fmt_date($s['date']) . ' ' . $s['time'] . '）' . $role . ' ' . $nm
                       . '：' . ($it['label'] ?? '') . ' ' . ($it['text'] ?? '');
            }
        }
    }
    return $out;
}

/** 清掉這張通知單先前建立的行事曆事件（取消完成、重新完成時用） */
function ia_case_calendar_clear(PDO $db, int $caseId): void
{
    try {
        $q = $db->prepare("SELECT cal_event_ids FROM ia_case WHERE case_id=?");
        $q->execute([$caseId]);
        $ids = array_filter(array_map('intval', (array)json_decode((string)$q->fetchColumn(), true)));
        foreach ($ids as $eid) {
            $db->prepare("DELETE FROM evenement_actor WHERE event_id=?")->execute([$eid]);
            $db->prepare("DELETE FROM evenement WHERE id=? AND category_id=2")->execute([$eid]);
        }
        $db->prepare("UPDATE ia_case SET cal_event_ids=NULL WHERE case_id=?")->execute([$caseId]);
    } catch (Throwable $e) { error_log('ia_case_calendar_clear: ' . $e->getMessage()); }
}

/** 通知單完成後：行事曆建立「會議」類別事件（每個場次一筆＋結束會議一筆），參與者＝稽核員與陪檢員 */
function ia_case_calendar_sync(PDO $db, array $c, array $slots): int
{
    $made = [];
    try {
        ia_case_calendar_clear($db, (int)$c['case_id']);
        $no = (string)($c['case_no'] ?? '');
        $ins = $db->prepare("INSERT INTO evenement (title, category_id, start, `end`, allday, remark) VALUES (?,2,?,?,0,?)");
        $act = $db->prepare("INSERT INTO evenement_actor (event_id, user_id) VALUES (?,?)");
        $place = trim((string)($c['end_meet_place'] ?? ''));
        $mk = function (string $title, string $start, string $end, array $uids, string $remark) use ($db, $ins, $act, &$made) {
            $ins->execute([$title, $start, $end, $remark]);
            $eid = (int)$db->lastInsertId();
            $made[] = $eid;
            foreach (array_unique(array_map('intval', $uids)) as $u) {
                if ($u <= 0) continue;
                // 單一人員寫入失敗（例如帳號已被刪除）不可讓整批事件變成沒有記錄的孤兒
                try { $act->execute([$eid, $u]); } catch (Throwable $e) { error_log('ia_case_calendar_sync actor ' . $u . ': ' . $e->getMessage()); }
            }
        };
        foreach ($slots as $s) {
            $t = $s['time'] !== '' ? $s['time'] : '09:00';
            $e = $s['end'] !== '' ? $s['end'] : $t;
            $mk('內部稽核 ' . $s['sp'] . '（' . implode('、', $s['units']) . '）', $s['date'] . ' ' . $t . ':00', $s['date'] . ' ' . $e . ':00',
                array_keys($s['aud'] + $s['esc']), '由內部稽核通知單 ' . $no . ' 自動建立');
        }
        if (!empty($c['pre_meet_date'])) {
            $all = [];
            foreach ($slots as $s) foreach (array_keys($s['aud'] + $s['esc']) as $u) $all[] = $u;
            if (!empty($c['leader_id'])) $all[] = (int)$c['leader_id'];
            $ps = substr((string)($c['pre_meet_start'] ?: '09:00'), 0, 5);
            $pe = substr((string)($c['pre_meet_end'] ?: $ps), 0, 5);
            $pp = trim((string)($c['pre_meet_place'] ?? ''));
            $mk('內部稽核事前會議 ' . $no, $c['pre_meet_date'] . ' ' . $ps . ':00', $c['pre_meet_date'] . ' ' . $pe . ':00', $all,
                '由內部稽核通知單 ' . $no . ' 自動建立' . ($pp !== '' ? '（地點：' . $pp . '）' : ''));
        }
        if (!empty($c['end_meet_date'])) {
            $all = [];
            foreach ($slots as $s) foreach (array_keys($s['aud'] + $s['esc']) as $u) $all[] = $u;
            if (!empty($c['leader_id'])) $all[] = (int)$c['leader_id'];
            $ms = substr((string)($c['end_meet_start'] ?: '09:00'), 0, 5);
            $me = substr((string)($c['end_meet_end'] ?: $ms), 0, 5);
            $mk('內部稽核結束會議 ' . $no, $c['end_meet_date'] . ' ' . $ms . ':00', $c['end_meet_date'] . ' ' . $me . ':00', $all,
                '由內部稽核通知單 ' . $no . ' 自動建立' . ($place !== '' ? '（地點：' . $place . '）' : ''));
        }
        $db->prepare("UPDATE ia_case SET cal_event_ids=? WHERE case_id=?")->execute([json_encode($made), (int)$c['case_id']]);
    } catch (Throwable $e) { error_log('ia_case_calendar_sync: ' . $e->getMessage()); }
    return count($made);
}

/** 通知內容（每位收件人一份）：回傳 [uid => [lines...]], 表頭, 結尾 */
function ia_case_notice_build(array $c, array $slots): array
{
    $per = [];
    foreach ($slots as $s) {
        foreach (['aud' => '稽核員', 'esc' => '陪檢員'] as $k => $role) {
            foreach ($s[$k] as $u => $nm) {
                // 時段明細不放在通知文字裡（通知頁下方有稽核時程表，被通知者的列標色）
                if (!isset($per[$u])) $per[$u] = [];
            }
        }
    }
    if (!empty($c['leader_id'])) $per[(int)$c['leader_id']][] = '您是本次稽核的稽核組長';
    $hdr = '稽核期間：' . eg_fmt_date((string)$c['audit_from']) . ' ~ ' . eg_fmt_date((string)($c['audit_to'] ?: $c['audit_from']))
         . ((string)($c['leader_name'] ?? '') !== '' ? "\n稽核組長：" . $c['leader_name'] : '');
    $mt = function (string $label, string $d, $s, $e, $pl): string {
        if ($d === '') return '';
        $tm = substr((string)$s, 0, 5);
        $te = substr((string)$e, 0, 5);
        return "\n" . $label . '：' . eg_fmt_date($d) . ($tm !== '' ? ' ' . $tm . ($te !== '' ? '~' . $te : '') : '')
             . ((string)$pl !== '' ? '　地點：' . $pl : '');
    };
    $tail = $mt('事前會議', (string)($c['pre_meet_date'] ?? ''), $c['pre_meet_start'] ?? '', $c['pre_meet_end'] ?? '', $c['pre_meet_place'] ?? '')
          . $mt('結束會議', (string)($c['end_meet_date'] ?? ''), $c['end_meet_start'] ?? '', $c['end_meet_end'] ?? '', $c['end_meet_place'] ?? '');
    return [$per, $hdr, $tail];
}

/** 把已發出的舊通知內容改成新格式（只改內容，不重發、不動已讀狀態）；回傳更新則數 */
function ia_case_notice_refresh(PDO $db): int
{
    $n = 0;
    $cs = $db->query("SELECT DISTINCT ref_id FROM live_event WHERE ref_type='IA_CASE_NOTICE'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($cs as $cid) {
        $st = $db->prepare("SELECT * FROM ia_case WHERE case_id=? AND COALESCE(is_deleted,0)=0");
        $st->execute([(int)$cid]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) continue;
        if (empty($c['leader_name']) && !empty($c['leader_id'])) {
            $q = $db->prepare("SELECT user_cname FROM user WHERE id=?"); $q->execute([(int)$c['leader_id']]);
            $c['leader_name'] = (string)$q->fetchColumn();
        }
        [$per, $hdr, $tail] = ia_case_notice_build($c, ia_case_slots($db, $c));
        $ev = $db->prepare("SELECT e.id, t.target_id FROM live_event e JOIN live_event_target t ON t.live_event_id=e.id
                             WHERE e.ref_type='IA_CASE_NOTICE' AND e.ref_id=? AND t.target_type='user'");
        $ev->execute([(int)$cid]);
        foreach ($ev->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!isset($per[(int)$r['target_id']])) continue;
            $lines = $per[(int)$r['target_id']];
            $db->prepare("UPDATE live_event SET content=? WHERE id=?")
               ->execute([$hdr . "\n" . implode("\n", $lines) . $tail, (int)$r['id']]);
            $n++;
        }
    }
    return $n;
}

/** 通知單完成後：站內通知＋推播給每一位稽核員／陪檢員（內容只列他自己的場次） */
function ia_case_notify_people(PDO $db, array $c, array $slots, int $fromUid, string $titleSuffix = '已發出，請確認您的稽核時間'): int
{
    [$per, $hdr, $tail] = ia_case_notice_build($c, $slots);
    $n = 0;
    try {
        $no = (string)($c['case_no'] ?? '');
        $title = '稽核通知單 ' . $no . ' ' . $titleSuffix;
        $insE = $db->prepare("INSERT INTO live_event (eventdate, enddate, title, content, status, created_by, source, show_status_to_others, ref_type, ref_id)
                              VALUES (CURDATE(), DATE_ADD(CURDATE(), INTERVAL 30 DAY), ?, ?, 0, ?, '內部稽核通知單', 1, 'IA_CASE_NOTICE', ?)");
        $insT = $db->prepare("INSERT INTO live_event_target (live_event_id, target_type, target_id, mode) VALUES (?, 'user', ?, 'read')");
        foreach ($per as $u => $lines) {
            if ($u <= 0) continue;
            $insE->execute([$title, $hdr . "\n" . implode("\n", $lines) . $tail, $fromUid ?: null, (int)$c['case_id']]);
            $eid = (int)$db->lastInsertId();
            $insT->execute([$eid, $u]);
            $n++;
            try {
                require_once __DIR__ . '/../push/push_send.php';
                eg_push_send_to_users($db, eg_push_event_recipients($db, $eid), ['title' => $title, 'body' => mb_substr($hdr . ' ' . implode(' ', $lines), 0, 480)]);
            } catch (Throwable $e) {}
        }
    } catch (Throwable $e) { error_log('ia_case_notify_people: ' . $e->getMessage()); }
    return $n;
}


/**
 * 稽核通知單「送出（完成）」前的檢查（2026-09-18 使用者要求）。
 *
 * 每一個受稽單位列都要填齊：**稽核起始主過程／受稽單位／稽核員／陪檢員／受稽日期／時間／預定完成改善**。
 * 草稿存檔刻意不檢查（現場本來就是邊查邊填），只有按「完成」＝這張單要發出去了才擋。
 * 前端 `caseRequiredCheck()` 用同一組規則即時把缺的格子標紅，這裡是後端同規則再擋一次（鐵律8）。
 *
 * @return string[] 缺漏說明，空陣列＝可以送出
 */
function ia_case_required_missing(PDO $db, int $caseId): array
{
    $rows = [];
    try {
        $st = $db->prepare("SELECT * FROM ia_case_dept WHERE case_id=? ORDER BY sort_order, cd_id");
        $st->execute([$caseId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
    if (!$rows) return ['這張通知單還沒有任何受稽單位'];

    $pmap = ia_cd_people_map($db, array_map(function ($r) { return (int)$r['cd_id']; }, $rows), $rows);
    $out = [];
    foreach ($rows as $n => $r) {
        $miss = [];
        if (trim((string)($r['start_process'] ?? '')) === '')            $miss[] = '稽核起始主過程';
        if (!(int)($r['dept_id'] ?? 0) && trim((string)($r['dept_name'] ?? '')) === '') $miss[] = '受稽單位';
        if (!($pmap[(int)$r['cd_id']]['auditor'] ?? []))                  $miss[] = '稽核員';
        if (!($pmap[(int)$r['cd_id']]['escort'] ?? []))                   $miss[] = '陪檢員';
        if (empty($r['audited_date']))                                    $miss[] = '受稽日期';
        if (trim((string)($r['audited_time'] ?? '')) === '')               $miss[] = '時間';
        if ($miss) $out[] = '第 ' . ($n + 1) . ' 列（' . (trim((string)($r['dept_name'] ?? '')) ?: '未填單位') . '）：' . implode('、', $miss);
    }

    // 稽核員至少兩位，陪檢員不算（2026-11-23 老師建議，2026 年起）
    if (($sh = ia_case_auditor_shortage($db, $caseId)) !== '') $out[] = $sh;

    /* 最後一個單位要在結束會議開始前 30 分鐘做完（2026-09-18 使用者回報：
       他把最後一列手動改成 15:30、每單位 60 分＝做到 16:30，已經超過 15:30，畫面卻沒有擋）。
       **只管與結束會議同一天的那幾列**，會議排在別天就沒有這個限制。
       時長取這張單自己存的 unit_minutes（表頭那個欄位），沒存過就用預設 60。 */
    $c = [];
    try {
        $q = $db->prepare("SELECT end_meet_date, end_meet_start, unit_minutes, end_meet_place,
                                  pre_meet_date, pre_meet_start, pre_meet_end, pre_meet_place FROM ia_case WHERE case_id=?");
        $q->execute([$caseId]);
        $c = $q->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {}
    if (trim((string)($c['end_meet_place'] ?? '')) === '') $out[] = '結束會議地點還沒選';
    // 事前會議（日期預設＝稽核起）：日期、開始時間、地點都要有，且不可與受稽時段重疊、要在第一列受稽之前結束
    if (trim((string)($c['pre_meet_place'] ?? '')) === '') $out[] = '事前會議地點還沒選';
    if (trim((string)($c['pre_meet_date'] ?? '')) === '' || trim((string)($c['pre_meet_start'] ?? '')) === '') {
        $out[] = '事前會議的日期與開始時間還沒填';
    } else {
        $pe = ia_pre_meet_check($c['pre_meet_date'], $c['pre_meet_start'], $c['pre_meet_end'], $rows, (int)($c['unit_minutes'] ?? 0) ?: 60);
        if ($pe !== '') $out[] = $pe;
    }
    $mDate = (string)($c['end_meet_date'] ?? '');
    $mStart = (string)($c['end_meet_start'] ?? '');
    if ($mDate !== '' && preg_match('/^(\d{1,2}):(\d{2})/', $mStart, $mm)) {
        $dur   = (int)($c['unit_minutes'] ?? 0) ?: 60;
        $limit = ((int)$mm[1]) * 60 + ((int)$mm[2]) - IA_MEET_GAP_MIN;
        $lastT = null; $lastRow = 0;
        foreach ($rows as $n => $r) {
            if ((string)($r['audited_date'] ?? '') !== $mDate) continue;
            if (!preg_match('/^(\d{1,2}):(\d{2})/', (string)($r['audited_time'] ?? ''), $tm)) continue;
            $t = ((int)$tm[1]) * 60 + ((int)$tm[2]);
            if ($lastT === null || $t > $lastT) { $lastT = $t; $lastRow = $n + 1; }
        }
        if ($lastT !== null && ($lastT + $dur) > $limit) {
            $fmt = function ($m) { return sprintf('%02d:%02d', intdiv($m, 60), $m % 60); };
            $out[] = '最後一個受稽單位（第 ' . $lastRow . ' 列 ' . $fmt($lastT) . ' 起、每單位 ' . $dur . ' 分）'
                   . '會做到 ' . $fmt($lastT + $dur) . '，超過 ' . $fmt($limit)
                   . '——結束會議 ' . substr($mStart, 0, 5) . ' 前要留 ' . IA_MEET_GAP_MIN . ' 分鐘。'
                   . '請把受稽時間往前挪、縮短每單位分鐘，或把結束會議往後移。';
        }
    }
    return $out;
}

function ia_case_complete(PDO $db, int $caseId, int $uid, string $uname, string $signDate = ''): array
{
    $st = $db->prepare("SELECT * FROM ia_case WHERE case_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$caseId]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) throw new RuntimeException('找不到這張稽核通知單');
    if (ia_case_is_done($c)) throw new RuntimeException('這張通知單已經完成了，請重新整理畫面');

    // 完成的最低要求：至少有一個受稽單位（空單完成了也沒有意義，而且報告表會抓不到東西）
    $q = $db->prepare("SELECT COUNT(*) FROM ia_case_dept WHERE case_id=?");
    $q->execute([$caseId]);
    if ((int)$q->fetchColumn() === 0) throw new RuntimeException('這張通知單還沒有任何受稽單位，不能完成');

    /* 必填欄位要填齊才能送出（2026-09-18 使用者要求）：稽核起始主過程／受稽單位／稽核員／
       陪檢員／受稽日期／時間／預定完成改善。缺一格這張單發出去現場就不知道幾點要被稽核。 */
    $missing = ia_case_required_missing($db, $caseId);
    if ($missing) {
        throw new RuntimeException("受稽單位還有必填欄位沒填，不能完成：
" . implode("
", $missing));
    }

    /* 稽核員／陪檢員在受稽時段內有請假或公出的，不能完成——必須先換人（2026-11-24 使用者要求） */
    $slots = ia_case_slots($db, $c);
    $conf = ia_case_people_conflicts($db, $slots);
    if ($conf) {
        throw new RuntimeException("下列稽核員／陪檢員在受稽時間內有請假或公出，必須先更換人員才能完成：\n" . implode("\n", $conf));
    }

    /* 簽章日期（2026-09-18 使用者要求）：**一律是通知日期或更早**。
       通知單是「先簽好才發出去」的，簽章或製表日期比通知日期還晚，紙本上根本不成立
       （實際看到過通知日期 2025.11.03、章卻蓋 2025.12.08）。
       使用者可以在按「完成」時指定更早的日期（補歷史紙本用），但**不可以晚於通知日期**；
       沒指定就用通知日期。這個日期同時套用到自動簽章與**製表日期**。 */
    $notify = (string)($c['notify_date'] ?: ia_today($db));
    $bizDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $signDate) ? $signDate : $notify;
    if ($bizDate > $notify) {
        throw new RuntimeException('簽章／製表日期不可晚於通知日期（' . eg_fmt_date($notify) . '）');
    }
    $auto = ia_auto_sign_on($db, 'case');       // 通知單有自己的開關，不跟著年度計畫表走
    $ap = $rv = null;
    if ($auto) {
        $ctx = ['leader_id' => (int)($c['leader_id'] ?? 0), 'leader_name' => (string)($c['leader_name'] ?? ''),
                'maker_id' => (int)($c['maker_id'] ?? 0), 'maker_name' => (string)($c['maker_name'] ?? ''),
                'biz_date' => $bizDate];
        $ap = ia_sign_slot_person($db, 'approve', $ctx, ['id' => $uid, 'name' => $uname]);
        $rv = ia_sign_slot_person($db, 'review',  $ctx, ['id' => $uid, 'name' => $uname]);
    }

    $db->beginTransaction();
    try {
        // 「已發出」＝這張通知單完成、可以發給受稽單位了；executed 旗標維持原樣
        //（年度計畫表的 ◎ 是看 executing／closed，完成本身不代表已經去稽核了）
        /* 製表日期一併校正成這個日期——它跟簽章印在同一張紙上，兩個日期的規則必須一致。
           製表**人**不動（那是誰填的表，與完成無關）；從來沒設過製表人時順手記成按下完成的人。 */
        $db->prepare("UPDATE ia_case SET status='issued', completed_at=NOW(), completed_by=?, completed_by_name=?,
                          maker_date=?, maker_id=COALESCE(maker_id,?), maker_name=COALESCE(maker_name,?),
                          updated_at=NOW() WHERE case_id=?")
           ->execute([$uid ?: null, $uname, $bizDate, $uid ?: null, $uname, $caseId]);
        if ($auto) {
            // 自動簽核的時間戳依 ai-rules/21 錯開且不跨日；日期一律用單據的業務日期
            $base = $bizDate . ' 09:00:00';
            $atR  = ia_auto_sign_at($base, $bizDate);
            $atA  = ia_auto_sign_at($atR,  $bizDate);
            /* ia_case 存的是**業務日期**（reviewer_date／approver_date 是 DATE），
               精確時間戳存在 *_at 兩個新欄位（ai-rules/21：兩者分開存）。 */
            $db->prepare("UPDATE ia_case SET reviewer_id=?, reviewer_name=?, reviewer_date=?, reviewer_at=?,
                              approver_id=?, approver_name=?, approver_date=?, approver_at=? WHERE case_id=?")
               ->execute([($rv['id'] ?? 0) ?: null, $rv['name'] ?? null, $bizDate, $atR,
                          ($ap['id'] ?? 0) ?: null, $ap['name'] ?? null, $bizDate, $atA, $caseId]);
        }
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw new RuntimeException('完成失敗：' . $e->getMessage()); }

    // 完成後：行事曆建立會議事件＋通知稽核員／陪檢員（失敗只記 log，不影響已完成的通知單）
    $c2 = $db->prepare("SELECT * FROM ia_case WHERE case_id=?"); $c2->execute([$caseId]);
    $cc = $c2->fetch(PDO::FETCH_ASSOC) ?: $c;
    $calN = ia_case_calendar_sync($db, $cc, $slots);
    $notN = ia_case_notify_people($db, $cc, $slots, $uid);

    return ['status' => 'issued', 'cal_events' => $calN, 'notified' => $notN, 'auto_signed' => $auto ? 1 : 0,
            'approver' => $auto ? (string)($ap['name'] ?? '') : '',
            'reviewer' => $auto ? (string)($rv['name'] ?? '') : ''];
}

/**
 * 已完成（已發出／執行中）的通知單改稽核日期（2026-12-09 使用者要求）。
 * 不需取消完成：核准／審查章與件號都不動，只改日期，並**重發通知、重建行事曆**。
 *
 * @param bool $shift true＝各受稽單位的受稽日期、事前／結束會議日期隨稽核起日一起平移相同天數；
 *                    false＝只改稽核期間（原受稽日期必須仍落在新期間內）
 * @return array ['audit_from','audit_to','cal_events','notified','closed_old']
 */
function ia_case_redate(PDO $db, int $caseId, int $uid, string $newFrom, string $newTo, bool $shift): array
{
    $st = $db->prepare("SELECT * FROM ia_case WHERE case_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$caseId]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) throw new RuntimeException('找不到這張稽核通知單');
    if (!in_array((string)$c['status'], ['issued', 'executing'], true)) {
        throw new RuntimeException('只有已發出或執行中的通知單可以改期（草稿請直接修改、已結案不可改）');
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $newFrom)) throw new RuntimeException('請填新的稽核起日');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $newTo)) $newTo = $newFrom;
    if ($newTo < $newFrom) throw new RuntimeException('稽核結束日期不可早於開始日期');
    $oldFrom = (string)($c['audit_from'] ?: $c['notify_date']);
    if ($newFrom === $oldFrom && $newTo === (string)($c['audit_to'] ?: $oldFrom)) {
        throw new RuntimeException('日期沒有變更');
    }
    $delta = (int)round((strtotime($newFrom) - strtotime($oldFrom)) / 86400);
    $mv = function (?string $d) use ($shift, $delta): ?string {
        if (!$d || !$shift || $delta === 0) return $d ?: null;
        return date('Y-m-d', strtotime($d . ($delta >= 0 ? ' +' : ' ') . $delta . ' days'));
    };

    $rows = $db->prepare("SELECT cd_id, audited_date FROM ia_case_dept WHERE case_id=?");
    $rows->execute([$caseId]);
    $depts = $rows->fetchAll(PDO::FETCH_ASSOC);
    foreach ($depts as $r) {
        $nd = $mv((string)$r['audited_date']);
        if ($nd && ($nd < $newFrom || $nd > $newTo)) {
            throw new RuntimeException('受稽日期 ' . eg_fmt_date($nd) . ' 不在新的稽核期間內（'
                . eg_fmt_date($newFrom) . ' ～ ' . eg_fmt_date($newTo) . '），請勾選「受稽日期與會議一併平移」或調整期間');
        }
    }
    $pre = $mv((string)($c['pre_meet_date'] ?? ''));
    $end = $mv((string)($c['end_meet_date'] ?? ''));

    $db->beginTransaction();
    try {
        $db->prepare("UPDATE ia_case SET audit_from=?, audit_to=?, pre_meet_date=?, end_meet_date=?, updated_at=NOW() WHERE case_id=?")
           ->execute([$newFrom, $newTo, $pre, $end, $caseId]);
        if ($shift && $delta !== 0) {
            $u = $db->prepare("UPDATE ia_case_dept SET audited_date=? WHERE cd_id=?");
            foreach ($depts as $r) if ($r['audited_date']) $u->execute([$mv((string)$r['audited_date']), (int)$r['cd_id']]);
        }
        if ((string)$c['status'] === 'executing' && (string)($c['executed_date'] ?? '') === $oldFrom) {
            $db->prepare("UPDATE ia_case SET executed_date=? WHERE case_id=?")->execute([$newFrom, $caseId]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw new RuntimeException('改期失敗：' . $e->getMessage());
    }

    $c2 = $db->prepare("SELECT * FROM ia_case WHERE case_id=?"); $c2->execute([$caseId]);
    $cc = $c2->fetch(PDO::FETCH_ASSOC) ?: $c;
    $slots = ia_case_slots($db, $cc);
    $conf = ia_case_people_conflicts($db, $slots);

    try { ia_case_meetings_sync($db, $caseId); } catch (Throwable $e) { error_log('redate meetings: ' . $e->getMessage()); }
    $calN = ia_case_calendar_sync($db, $cc, $slots);      // 內部會先清掉舊事件再重建

    // 舊通知收掉（不留兩份日期不同的通知在鈴鐺裡），再發新的
    $closed = 0;
    try {
        $s = $db->prepare("UPDATE live_event SET enddate=DATE_SUB(CURDATE(), INTERVAL 1 DAY)
                            WHERE ref_type='IA_CASE_NOTICE' AND ref_id=? AND enddate>=CURDATE()");
        $s->execute([$caseId]);
        $closed = $s->rowCount();
    } catch (Throwable $e) {}
    $notN = ia_case_notify_people($db, $cc, $slots, $uid,
        '日期異動（' . eg_fmt_date($oldFrom) . ' → ' . eg_fmt_date($newFrom) . '），請重新確認您的稽核時間');

    return ['audit_from' => $newFrom, 'audit_to' => $newTo, 'cal_events' => $calN, 'notified' => $notN,
            'closed_old' => $closed, 'conflicts' => $conf];
}

/**
 * 已經完成、但核准／審查還空著的通知單，依目前設定補上簽章（2026-09-18 使用者要求）：
 * 「完成的時候還沒開自動簽核，事後才開」的那些單不必一張張重開重按。
 *
 * 只補「**兩格都空**」的單——已經有人簽過的一律不動（不可以覆蓋真人簽的章）。
 * 日期一律用該單自己的業務日期（製表日期，沒有才用通知日期），時間戳依 ai-rules/21 錯開且不跨日。
 *
 * @return array ['filled'=>補了幾張, 'cases'=>[單號…]]
 */
function ia_case_autosign_backfill(PDO $db, int $uid, string $uname): array
{
    if (!ia_auto_sign_on($db, 'case')) return ['filled' => 0, 'cases' => []];
    $rows = [];
    try {
        $rows = $db->query("SELECT * FROM ia_case
                             WHERE COALESCE(is_deleted,0)=0
                               AND status IN ('issued','executing','closed')
                               AND (approver_id IS NULL OR approver_id=0)
                               AND (reviewer_id IS NULL OR reviewer_id=0)
                             ORDER BY case_id")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return ['filled' => 0, 'cases' => []]; }
    if (!$rows) return ['filled' => 0, 'cases' => []];

    $done = [];
    $upd = $db->prepare("UPDATE ia_case SET reviewer_id=?, reviewer_name=?, reviewer_date=?, reviewer_at=?,
                             approver_id=?, approver_name=?, approver_date=?, approver_at=?, updated_at=NOW()
                          WHERE case_id=?");
    foreach ($rows as $c) {
        // 補章也守同一條規則：不可晚於通知日期（ia_case_complete 同規則）
        $notify = (string)($c['notify_date'] ?: ia_today($db));
        $biz = (string)($c['maker_date'] ?: $notify);
        if ($biz > $notify) $biz = $notify;
        $ctx = ['leader_id' => (int)($c['leader_id'] ?? 0), 'leader_name' => (string)($c['leader_name'] ?? ''),
                'maker_id' => (int)($c['maker_id'] ?? 0), 'maker_name' => (string)($c['maker_name'] ?? ''),
                'biz_date' => $biz];
        $ap = ia_sign_slot_person($db, 'approve', $ctx, ['id' => $uid, 'name' => $uname]);
        $rv = ia_sign_slot_person($db, 'review',  $ctx, ['id' => $uid, 'name' => $uname]);
        // 兩格都解析不到人就跳過這一張（設定留白＝紙本手蓋，不要硬塞操作者）
        if (empty($ap['id']) && empty($rv['id'])) continue;
        $atR = ia_auto_sign_at($biz . ' 09:00:00', $biz);
        $atA = ia_auto_sign_at($atR, $biz);
        $upd->execute([($rv['id'] ?? 0) ?: null, $rv['name'] ?? null, $biz, $atR,
                       ($ap['id'] ?? 0) ?: null, $ap['name'] ?? null, $biz, $atA, (int)$c['case_id']]);
        $done[] = (string)($c['case_no'] ?: ('#' . $c['case_id']));
    }
    return ['filled' => count($done), 'cases' => $done];
}

/**
 * 取消完成（改回草稿）。呼叫端必須先驗過管理員身分與操作確認密碼。
 * **自動簽核寫進去的核准／審查一併清掉**——單據要回去修改，那兩個章就不成立了；
 * 留著的話會變成「內容改過、章卻還是舊的」，比沒有章更危險。
 */
function ia_case_reopen(PDO $db, int $caseId, int $uid, string $uname): array
{
    $st = $db->prepare("SELECT * FROM ia_case WHERE case_id=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$caseId]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) throw new RuntimeException('找不到這張稽核通知單');
    if (!ia_case_is_done($c)) throw new RuntimeException('這張通知單目前不是完成狀態');
    if ((string)$c['status'] === 'closed') throw new RuntimeException('已結案的通知單不可取消完成，請先把狀態改回執行中');

    ia_case_calendar_clear($db, $caseId);       // 取消完成＝行事曆上自動建的稽核事件一併移除
    $db->prepare("UPDATE ia_case SET status='draft', completed_at=NULL, completed_by=NULL, completed_by_name=NULL,
                      reviewer_id=NULL, reviewer_name=NULL, reviewer_date=NULL, reviewer_at=NULL,
                      approver_id=NULL, approver_name=NULL, approver_date=NULL, approver_at=NULL,
                      updated_at=NOW() WHERE case_id=?")->execute([$caseId]);
    return ['status' => 'draft'];
}


/* ============================ 不符合通知單：自動解析簽核人與日期 ============================ */

/**
 * 這一年的稽核組長（2026-09-21 使用者要求）。
 * **不可以拿「按下驗證按鈕的人」當組長**——原本 nc_save_sec3 直接把 $uid 寫進 leader_id，
 * 管理員或稽核員代填時，紙本上的稽核組長就變成代填的那個人。
 * 取法：①該年度稽核小組（ia_team_member role=leader）②退回該張稽核通知單上登記的組長
 * 兩個都查不到才回 null，由呼叫端決定要不要退回操作者。
 */
function ia_year_leader(PDO $db, int $year, int $caseId = 0): ?array
{
    if ($year > 0) {
        try {
            foreach (ia_team_get($db, $year) as $m) {
                if ((string)($m['role'] ?? '') === 'leader' && (int)($m['user_id'] ?? 0) > 0) {
                    return ['id' => (int)$m['user_id'], 'name' => (string)($m['user_name'] ?? ''),
                            'src' => 'team'];
                }
            }
        } catch (Throwable $e) {}
    }
    if ($caseId > 0) {
        try {
            $st = $db->prepare("SELECT leader_id, leader_name FROM ia_case WHERE case_id=?");
            $st->execute([$caseId]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if ($r && (int)$r['leader_id'] > 0) {
                return ['id' => (int)$r['leader_id'], 'name' => (string)$r['leader_name'], 'src' => 'case'];
            }
        } catch (Throwable $e) {}
    }
    return null;
}

/**
 * 管理代表（2026-09-21 使用者要求：抓全站設定的那一位，不是按下按鈕的人）。
 * 唯一設定處＝組織角色綁定 org_role_setting.php 的 `mgmt_rep`，禁止在本模組另存一份。
 */
function ia_mgmt_rep(PDO $db): ?array
{
    try {
        $u = eg_org_user($db, 'mgmt_rep');
        if ($u && (int)($u['id'] ?? 0) > 0) {
            return ['id' => (int)$u['id'], 'name' => (string)($u['user_cname'] ?? '')];
        }
    } catch (Throwable $e) {}
    return null;
}

/**
 * 這張單是不是「補資料」（稽核日期已經是半年以前）。
 * 2026-09-21 使用者要求：補舊單時各欄簽章日期**不可以預設成今天**——
 * 今天的日期看起來像真的那天簽的，補一整批舊單很容易就這樣簽下去，紙本與系統從此對不起來。
 */
function ia_nc_is_backfill(array $nc, string $today): bool
{
    $ad = (string)($nc['audit_date'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ad)) return false;
    return $ad < date('Y-m-d', strtotime($today . ' -6 month'));
}

/**
 * 責任主管簽核日期的合法範圍（2026-09-21 使用者指定）：
 * **稽核日期起算一週內，算日曆日（含假日）**，也就是 [稽核日期, 稽核日期+7]。
 * 「預防措施預計完成時間」刻意**沒有**這個限制（改善本來就可能排到很久以後）。
 * 回 ['min'=>..., 'max'=>...]，稽核日期不合法時回空陣列＝不限制。
 */
function ia_nc_resp_date_range(array $nc): array
{
    $ad = (string)($nc['audit_date'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ad)) return [];
    return ['min' => $ad, 'max' => date('Y-m-d', strtotime($ad . ' +7 day'))];
}

/** 簽章日期的預設值：補資料的單一律用稽核日期，其餘用今天 */
function ia_nc_sign_default(array $nc, string $today): string
{
    return ia_nc_is_backfill($nc, $today) ? (string)$nc['audit_date'] : $today;
}

/**
 * 把「自動解析」的兩個簽章人補正到這張單上（2026-09-21 使用者回報）。
 * 症狀：稽核組長明明設定了年度稽核小組，畫面與列印版仍然印出舊的那個人。
 * 根因：`leader_id`／`mgr_id` 是**存下來的快取**，上一版只有在「重新存檔那一段」時才更新，
 * 所以已經填好（甚至已結案）的單永遠停在舊值——而使用者要的是「一律以設定為準」。
 * 修法：**讀取當下就解析並補正**，畫面、列印、通知拿到的都是同一份正確的值；
 * 順手把 DB 的快取一起同步（不動 updated_at——這不是有人編輯，只是快取對齊）。
 * 設定不存在（該年度沒建小組／沒綁管理代表）時完全不動，維持單上原本的人。
 */
function ia_nc_sync_auto_signers(PDO $db, array &$n): void
{
    $id = (int)($n['nc_id'] ?? 0);
    if (!$id) return;
    $set = []; $arg = [];

    $lead = ia_year_leader($db, (int)($n['year'] ?? 0), (int)($n['case_id'] ?? 0));
    if ($lead && (int)$lead['id'] > 0 && (int)$lead['id'] !== (int)($n['leader_id'] ?? 0)) {
        $n['leader_id'] = (int)$lead['id']; $n['leader_name'] = (string)$lead['name'];
        $set[] = 'leader_id=?'; $arg[] = $n['leader_id'];
        $set[] = 'leader_name=?'; $arg[] = $n['leader_name'];
    }
    $rep = ia_mgmt_rep($db);
    if ($rep && (int)$rep['id'] > 0 && (int)$rep['id'] !== (int)($n['mgr_id'] ?? 0)) {
        // 管理代表的章只有在「已經簽過」（有日期）時才印，所以沒日期的單只更正姓名不補日期
        $n['mgr_id'] = (int)$rep['id']; $n['mgr_name'] = (string)$rep['name'];
        $set[] = 'mgr_id=?'; $arg[] = $n['mgr_id'];
        $set[] = 'mgr_name=?'; $arg[] = $n['mgr_name'];
    }
    if (!$set) return;
    try {
        $arg[] = $id;
        $db->prepare("UPDATE ia_nc SET " . implode(',', $set) . " WHERE nc_id=?")->execute($arg);
    } catch (Throwable $e) {}
}

/* ============================ 不符合通知單：分段權限 ============================ */

/**
 * 這張 IA 單，目前這個人各段能不能填。
 * 段一 稽核員段（不合格事實／類型／違反條文／期限）
 * 段二 受稽單位段（單位主管核示／原因分析／糾正措施／預防措施／責任主管）
 * 段三 驗證段（稽核組長驗證描述／結束）
 * 段四 管理代表意見
 * 使用者拍板：分段鎖定，但內稽管理員／稽核員可「代填」（proxy），代填會寫進 ia_nc_log。
 */
function ia_nc_stage_perm(PDO $db, array $nc, array $perms, int $uid): array
{
    $stage  = (string)($nc['stage'] ?? 'issued');
    $closed = ($stage === 'closed');
    // 稽核員身分：有稽核員角色／本單開立者／**這張案件裡被指派的稽核員**（可多位，2026-08-27）
    $isAuditor = $perms['canAudit'] || (int)($nc['auditor_id'] ?? 0) === $uid
                 || (int)($nc['leader_id'] ?? 0) === $uid;
    if (!$isAuditor && $uid > 0 && (int)($nc['case_id'] ?? 0)) {
        $isAuditor = in_array($uid, ia_case_person_ids($db, (int)$nc['case_id'], 'auditor'), true);
    }
    $isAdmin   = $perms['canAdmin'];

    // 受稽單位：本人是受審核人／該單位主管／該單位的人
    $inDept = false;
    $deptId = (int)($nc['dept_id'] ?? 0);
    if ($deptId) {
        try {
            // 受稽單位若是群組（例：生產部＋生產1/2/3廠），四個部門的人都算受稽單位的人
            $ids = ia_unit_dept_scope($db, $deptId) ?: [$deptId];
            $in  = implode(',', array_fill(0, count($ids), '?'));
            $st  = $db->prepare("SELECT 1 FROM user_department_position_map
                                 WHERE user_id=? AND department_id IN ($in) LIMIT 1");
            $st->execute(array_merge([$uid], $ids));
            $inDept = (bool)$st->fetchColumn();
        } catch (Throwable $e) {}
    }
    $isAuditee = ($uid > 0 && ((int)($nc['auditee_id'] ?? 0) === $uid
                 || (int)($nc['head_id'] ?? 0) === $uid || (int)($nc['resp_id'] ?? 0) === $uid || $inDept));

    /* 段二在「送出回覆」之後一律鎖起來（2026-09-21 使用者要求：送出後沒被鎖定，會意外改到）。
       ——全頁改成自動暫存之後這件事更要緊：沒鎖的話，滑鼠不小心點進去打一個字就被存下去了。
       退回重提（驗證不通過）時 stage 會被改回 issued，那時自然又打得開。
       內稽管理員仍留一條路（sec2_admin）：紙本補錯字還是要有人改得了，
       但**畫面預設是鎖住的**，要按「解鎖修改」才動得了，不會誤觸。 */
    $sec2Open = in_array($stage, ['issued'], true);
    return [
        'sec1'  => !$closed && ($isAdmin || $isAuditor),
        'sec2'  => !$closed && ($isAdmin || $isAuditee || $isAuditor) && $sec2Open,   // 稽核員代填
        'sec2_admin' => !$closed && $isAdmin && !$sec2Open,   // 已送出，但管理員解鎖後仍可修正
        'sec2_locked_why' => $closed ? '本單已結案' : (!$sec2Open ? '已送出回覆，不可再更動' : ''),
        /* 段三送出驗證後一樣鎖定（2026-09-21 使用者要求，比照段二）：
           stage 走到 verified／closed 就不給改，內稽管理員可另外解鎖修正。 */
        'sec3'  => !$closed && ($isAdmin || $isAuditor) && $stage === 'replied',
        'sec3_admin' => !$closed && $isAdmin && $stage === 'verified',
        'sec3_locked_why' => $closed ? '本單已結案'
                           : ($stage === 'issued' ? '要等受稽單位送出回覆'
                           : ($stage === 'verified' ? '已送出驗證，不可再更動' : '')),
        'sec4'  => !$closed && $isAdmin,
        'proxy' => ($isAdmin || $isAuditor) && !$isAuditee,   // 這個人填段二算代填
        'close' => $isAdmin && $stage === 'verified',
        /* 取消結案（2026-09-21 使用者回報：結案之後發現稽核組長被寫錯，卻完全沒有路可以改）。
           只有內稽管理員做得到，退回 verified＝四段又可以修正，改完再按一次結案。 */
        'reopen' => $isAdmin && $stage === 'closed',
        'del'   => $isAdmin,
        'view'  => $perms['canView'] || $isAuditee || $isAuditor,
    ];
}

function ia_nc_log_add(PDO $db, int $ncId, string $stage, string $action, int $byId, string $byName,
                       string $note = '', int $isProxy = 0, string $onBehalf = ''): void
{
    try {
        $db->prepare("INSERT INTO ia_nc_log (nc_id, stage, action, is_proxy, on_behalf_name, note, by_id, by_name, created_at)
                      VALUES (?,?,?,?,?,?,?,?,NOW())")
           ->execute([$ncId, $stage, $action, $isProxy, $onBehalf ?: null, $note ?: null, $byId ?: null, $byName]);
    } catch (Throwable $e) {}
}

/* ============================ 不符合通知單：通知與提醒 ============================ */

/** 這張 IA 單該通知誰（受稽單位主管；查不到就通知受審核人） */
function ia_nc_notify_targets(PDO $db, array $nc): array
{
    $out = [];
    $head = (int)($nc['head_id'] ?? 0);
    if (!$head) {
        $h = ia_dept_head_asof($db, (int)($nc['dept_id'] ?? 0), (string)($nc['audit_date'] ?? ''));
        if ($h) $head = (int)$h['id'];
    }
    if ($head) $out[] = $head;
    $auditee = (int)($nc['auditee_id'] ?? 0);
    if ($auditee && !in_array($auditee, $out, true)) $out[] = $auditee;
    return $out;
}

function ia_nc_close_notice(PDO $db, int $ncId, string $refType): void
{
    try {
        $db->prepare("UPDATE live_event SET enddate=DATE_SUB(CURDATE(), INTERVAL 1 DAY)
                      WHERE ref_type=? AND ref_id=? AND (enddate IS NULL OR enddate>=CURDATE())")
           ->execute([$refType, $ncId]);
    } catch (Throwable $e) {}
}

function ia_nc_push(PDO $db, int $eventId, string $title, string $content): void
{
    try {
        require_once __DIR__ . '/../push/push_send.php';
        eg_push_send_to_users($db, eg_push_event_recipients($db, $eventId),
                              ['title'=>$title, 'body'=>mb_substr($content, 0, 480)]);
    } catch (Throwable $e) {}
}

/** IA 單開立 → 通知受稽單位主管填原因分析與措施 */
function ia_notify_nc_issued(PDO $db, array $nc, int $fromUid): int
{
    $targets = ia_nc_notify_targets($db, $nc);
    if (!$targets) return 0;
    $ncId  = (int)$nc['nc_id'];
    $title = '內稽不符合通知單待回覆：' . ($nc['nc_no'] ?: ('#' . $ncId)) . '　' . (string)($nc['dept_name'] ?? '');
    $content = '受稽核單位：' . (string)($nc['dept_name'] ?? '') . "\n"
             . '受審核人：' . (string)($nc['auditee_name'] ?? '') . "\n"
             . '稽核日期：' . eg_fmt_date($nc['audit_date'] ?? '') . "\n"
             . '不合格類型：' . (IA_NC_TYPES[(string)($nc['nc_type'] ?? '')] ?? '（未定）') . "\n"
             . '不合格事實：' . mb_substr((string)($nc['fact'] ?? ''), 0, 300) . "\n"
             . '違反條文：' . (string)($nc['clause_ref'] ?? '') . "\n"
             . '要求完成期限：' . (($nc['due_date'] ?? '') ? eg_fmt_date($nc['due_date']) : '（未定）') . "\n"
             . '請點此開啟，填寫「原因分析／糾正措施／預防措施」並由單位主管填核示後送出。';
    try {
        ia_nc_close_notice($db, $ncId, 'IA_NC_REPLY');
        $db->prepare("INSERT INTO live_event (eventdate, enddate, title, content, status, created_by, source,
                          show_status_to_others, ref_type, ref_id)
                      VALUES (CURDATE(), NULL, ?, ?, 0, ?, '內部稽核', 1, 'IA_NC_REPLY', ?)")
           ->execute([$title, $content, $fromUid ?: null, $ncId]);
        $eid = (int)$db->lastInsertId();
        $ins = $db->prepare("INSERT INTO live_event_target (live_event_id, target_type, target_id, mode)
                             VALUES (?, 'user', ?, 'sign')");
        foreach ($targets as $t) $ins->execute([$eid, $t]);
        ia_nc_push($db, $eid, $title, $content);
        return $eid;
    } catch (Throwable $e) { return 0; }
}

/** 受稽單位回覆完 → 通知稽核員／稽核組長驗證 */
function ia_notify_nc_replied(PDO $db, array $nc, int $fromUid, string $byName): int
{
    $to = (int)($nc['auditor_id'] ?? 0) ?: (int)($nc['leader_id'] ?? 0);
    if (!$to) return 0;
    $ncId  = (int)$nc['nc_id'];
    $title = '內稽不符合通知單已回覆，待驗證：' . ($nc['nc_no'] ?: ('#' . $ncId));
    $content = $byName . ' 已填妥原因分析與糾正／預防措施。' . "\n"
             . '受稽核單位：' . (string)($nc['dept_name'] ?? '') . "\n"
             . '原因分析：' . mb_substr((string)($nc['cause'] ?? ''), 0, 200) . "\n"
             . '糾正措施：' . mb_substr((string)($nc['corrective'] ?? ''), 0, 200) . "\n"
             . '請點此開啟，填寫「糾正和預防措施執行狀況驗證描述」。';
    try {
        $db->prepare("INSERT INTO live_event (eventdate, enddate, title, content, status, created_by, source,
                          show_status_to_others, ref_type, ref_id)
                      VALUES (CURDATE(), NULL, ?, ?, 0, ?, '內部稽核', 1, 'IA_NC_VERIFY', ?)")
           ->execute([$title, $content, $fromUid ?: null, $ncId]);
        $eid = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO live_event_target (live_event_id, target_type, target_id, mode) VALUES (?, 'user', ?, 'sign')")
           ->execute([$eid, $to]);
        ia_nc_push($db, $eid, $title, $content);
        return $eid;
    } catch (Throwable $e) { return 0; }
}

/** 結案 → 通知受稽單位 */
function ia_notify_nc_closed(PDO $db, array $nc, int $fromUid, string $byName): void
{
    $targets = ia_nc_notify_targets($db, $nc);
    if (!$targets) return;
    $ncId  = (int)$nc['nc_id'];
    $title = '內稽不符合通知單已結案：' . ($nc['nc_no'] ?: ('#' . $ncId));
    $content = $byName . ' 已驗證並結案。' . "\n"
             . '驗證描述：' . mb_substr((string)($nc['verify_desc'] ?? ''), 0, 300) . "\n"
             . ((string)($nc['mgr_note'] ?? '') !== '' ? ('管理代表意見：' . mb_substr((string)$nc['mgr_note'], 0, 200)) : '');
    try {
        ia_nc_close_notice($db, $ncId, 'IA_NC_REPLY');
        ia_nc_close_notice($db, $ncId, 'IA_NC_VERIFY');
        ia_nc_close_notice($db, $ncId, 'IA_NC_DUE');
        $db->prepare("INSERT INTO live_event (eventdate, enddate, title, content, status, created_by, source,
                          show_status_to_others, ref_type, ref_id)
                      VALUES (CURDATE(), NULL, ?, ?, 0, ?, '內部稽核', 1, 'IA_NC_RESULT', ?)")
           ->execute([$title, $content, $fromUid ?: null, $ncId]);
        $eid = (int)$db->lastInsertId();
        $ins = $db->prepare("INSERT INTO live_event_target (live_event_id, target_type, target_id, mode)
                             VALUES (?, 'user', ?, 'read')");
        foreach ($targets as $t) $ins->execute([$eid, $t]);
        ia_nc_push($db, $eid, $title, $content);
    } catch (Throwable $e) {}
}

/**
 * 到期提醒（順路觸發：有人開內稽頁或打 API 時跑一次，不另開排程）
 * 期限前 N 天內、以及已逾期而尚未結案的 IA 單，每天最多提醒一次（remind_sent 擋重複）。
 */
function ia_nc_remind_tick(PDO $db): int
{
    static $ran = false;
    if ($ran) return 0;
    $ran = true;
    $sent = 0;
    try {
        $today = ia_today($db);
        $days  = max(0, (int)(ia_settings($db)['ia_remind_days'] ?: 7));
        $st = $db->prepare(
            "SELECT * FROM ia_nc
              WHERE COALESCE(is_deleted,0)=0 AND stage <> 'closed' AND due_date IS NOT NULL
                AND due_date <= DATE_ADD(?, INTERVAL ? DAY)
                AND (remind_sent IS NULL OR remind_sent < ?)
              ORDER BY due_date LIMIT 30");
        $st->execute([$today, $days, $today]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $nc) {
            $targets = ia_nc_notify_targets($db, $nc);
            if (!$targets) continue;
            $ncId    = (int)$nc['nc_id'];
            $overdue = ((string)$nc['due_date'] < $today);
            $title   = $overdue
                ? ('內稽缺失已逾期未結案：' . ($nc['nc_no'] ?: ('#' . $ncId)))
                : ('內稽缺失即將到期：' . ($nc['nc_no'] ?: ('#' . $ncId)));
            $content = '受稽核單位：' . (string)($nc['dept_name'] ?? '') . "\n"
                     . '要求完成期限：' . eg_fmt_date($nc['due_date'])
                     . ($overdue ? '（已逾期）' : '') . "\n"
                     . '目前狀態：' . (IA_NC_STAGES[(string)$nc['stage']] ?? (string)$nc['stage']) . "\n"
                     . '不合格事實：' . mb_substr((string)($nc['fact'] ?? ''), 0, 200) . "\n"
                     . '請點此開啟處理。';
            $db->prepare("INSERT INTO live_event (eventdate, enddate, title, content, status, created_by, source,
                              show_status_to_others, ref_type, ref_id)
                          VALUES (CURDATE(), NULL, ?, ?, 0, NULL, '內部稽核', 1, 'IA_NC_DUE', ?)")
               ->execute([$title, $content, $ncId]);
            $eid = (int)$db->lastInsertId();
            $ins = $db->prepare("INSERT INTO live_event_target (live_event_id, target_type, target_id, mode)
                                 VALUES (?, 'user', ?, 'read')");
            foreach ($targets as $t) $ins->execute([$eid, $t]);
            ia_nc_push($db, $eid, $title, $content);
            $db->prepare("UPDATE ia_nc SET remind_sent=? WHERE nc_id=?")->execute([$today, $ncId]);
            $sent++;
        }
    } catch (Throwable $e) {}
    return $sent;
}

/* ============================ 稽核報告表：自動彙總 ============================ */

/**
 * 「已發出」但底下已經有查檢表的稽核通知單，自動補成「執行中」——順路觸發，唯一實作。
 *
 * 2026-09-22 使用者問「尚未執行是什麼意思？兩次都已經有系統稽核紀錄表且都結案了」——
 * 根因是 `ia_case.status` 只能由管理員在清單上**手動**改，而現場不會有人記得回去改它，
 * 於是永遠停在「已發出」；而年度計畫表的 ◎（實際實施）看的又正是 `executed` 旗標，
 * 結果「明明查完了、計畫表上卻沒有 ◎」。
 *
 * 判定就用**證據**：這張通知單底下只要建了任何一張查檢表，就是真的去稽核了。
 * 只動 `issued` 這一種：草稿還沒發出、已結案的更不可以回頭改。
 * 日期取 audit_from（沒有就 notify_date），與管理員手動改狀態那一條完全同一個口徑。
 *
 * @return int 這一次補了幾張
 */
function ia_case_exec_sync(PDO $db): int
{
    static $ran = false;
    if ($ran) return 0;          // 同一個 request 只跑一次
    $ran = true;
    try {
        $rows = $db->query("SELECT c.case_id, c.audit_from, c.notify_date FROM ia_case c
                             WHERE c.status='issued' AND COALESCE(c.is_deleted,0)=0
                               AND EXISTS (SELECT 1 FROM ia_check k
                                            WHERE k.case_id=c.case_id AND COALESCE(k.is_deleted,0)=0)")
                   ->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return 0;
        $up = $db->prepare("UPDATE ia_case SET status='executing', executed=1,
                                executed_date=COALESCE(executed_date, ?), updated_at=NOW()
                             WHERE case_id=? AND status='issued'");
        $n = 0;
        foreach ($rows as $r) {
            $d = trim((string)($r['audit_from'] ?: ($r['notify_date'] ?? '')));
            $up->execute([$d !== '' ? $d : null, (int)$r['case_id']]);
            $n += $up->rowCount();
        }
        return $n;
    } catch (Throwable $e) { return 0; }
}

/**
 * 年度內稽「單據點檢表」—— 唯一實作（2026-09-22 使用者交辦）
 *
 * 解決的問題：一次內部稽核從頭到尾會產出十種單據（計畫表→通知單→事前會議→三種查檢表
 * →不符合通知單→矯正單→結束會議→報告表），原本要一張一張切分頁去看「建了沒、結案沒」，
 * 少建一張根本不會有人發現——AS9100 稽核當天被問到「這一年的紀錄齊不齊」就只能現場翻。
 * 這支把該有的單據攤成一張點檢表，逐列標出「已建立幾份／已完成幾份／還缺什麼」。
 *
 * 三個刻意的設計：
 *   ①一列一種單據，全部即時由各自的來源算，不另存任何一張表（鐵律4）。
 *     存下來就會出現「單據刪掉了、點檢表還說有」這種對不起來的狀況。
 *   ②「應有幾份」能推就推、推不出來就不假裝：稽核通知單的份數用年度計畫表排定的
 *     「有排到的月份數」當提示（2024 紙本就是排 2 次做 2 次），推不出來時 need=0
 *     ＝只檢查「至少有一份」，不會憑空報缺。
 *   ③由內稽開出去的矯正單也要算進來（使用者明確要求）——它不在 ia_* 任何一張表裡，
 *     要從 ia_check_item.car_id 反查 car_order；不追的話「績效沒達成開了單卻沒人結案」
 *     在內稽這一頭完全看不到。
 *
 * state：todo＝還沒建　doing＝建了還沒完成　ok＝完成　warn＝有逾期要追　na＝系統判不了（紙本）
 */
function ia_year_checklist(PDO $db, int $year): array
{
    $today = ia_today($db);
    $rows  = [];

    /* AS 編號與名稱一律由綁定推導（ai-rules/16：禁寫死）。
       內稽自己的七份走 IA_ASDOC_MODULES；會議紀錄／矯正單／產品型態稽核表是別的模組的表單，
       用編號回查 as_document 取中文名（查不到就用這裡的預設字樣，點檢表照樣列得出來）。 */
    $docOf = function (string $key) use ($db): array {
        $m = IA_ASDOC_MODULES[$key] ?? null;
        if (!$m) return ['', ''];
        $d = eg_asdoc_get($db, $m['module']);
        return [$d ? eg_asdoc_no($d) : $m['fallback'], (string)($d['doc_name'] ?? $m['label'])];
    };
    $docByNo = function (string $no, string $fallbackName) use ($db): array {
        $n = ia_asdoc_name_by_no($db, $no);
        return [$no, $n !== '' ? $n : $fallbackName];
    };
    $add = function (array $r) use (&$rows) {
        $r += ['have' => 0, 'need' => 0, 'done' => 0, 'missing' => [], 'pane' => 'dash', 'note' => ''];
        // 狀態沒指定時的通則：一份都沒有＝todo、都完成＝ok、其餘＝doing
        if (!isset($r['state'])) {
            $r['state'] = $r['have'] <= 0 ? 'todo' : ($r['done'] >= $r['have'] ? 'ok' : 'doing');
        }
        $rows[] = $r;
    };

    /* ── ①年度稽核計劃表 ── */
    list($no, $nm) = $docOf('plan');
    $plan = ia_plan_get($db, $year);
    $planMonths = [];
    if ($plan) {
        foreach (array_keys($plan['cells']) as $k) {
            $p = explode('-', (string)$k);
            if (count($p) === 2) $planMonths[(int)$p[1]] = 1;
        }
    }
    if (!$plan) {
        $add(['key' => 'plan', 'stage' => '①事前', 'doc_no' => $no, 'doc_name' => $nm, 'pane' => 'plan',
              'state' => 'todo', 'label' => '尚未建立',
              'missing' => ['這一年還沒有年度稽核計劃表，請先到「年度計畫」分頁建立']]);
    } else {
        $st  = (string)($plan['status'] ?? 'draft');
        $lab = ['draft' => '草稿（未送審）', 'submitted' => '已送審，待核准', 'approved' => '已核准'][$st] ?? $st;
        $miss = [];
        if ($st === 'draft')     $miss[] = '已建立但還沒送審';
        if ($st === 'submitted') $miss[] = '已送審，還在等核准';
        if (!$planMonths)        $miss[] = '表上一格 ○ 都沒排，等於沒有排定稽核月份';
        $add(['key' => 'plan', 'stage' => '①事前', 'doc_no' => $no, 'doc_name' => $nm, 'pane' => 'plan',
              'have' => 1, 'need' => 1, 'done' => ($st === 'approved' ? 1 : 0),
              'state' => ($st === 'approved' ? ($planMonths ? 'ok' : 'doing') : 'doing'),
              'label' => $lab, 'missing' => $miss,
              'note' => $planMonths ? ('排定 ' . count($planMonths) . ' 個月份') : '']);
    }

    /* ── ②稽核通知單（每一次稽核一張） ── */
    $cases = [];
    try {
        $q = $db->prepare("SELECT * FROM ia_case WHERE year=? AND COALESCE(is_deleted,0)=0 ORDER BY seq_no, case_id");
        $q->execute([$year]);
        $cases = $q->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}

    $needCase = count($planMonths);   // 排了幾個月份就至少要有幾張通知單（推不出來＝0＝只要求至少一張）
    list($no, $nm) = $docOf('case');
    /* 這一年每一張通知單底下建了幾張查檢表（判「到底有沒有真的去稽核」用）。
       2026-09-22 使用者回報：兩次稽核都已經有系統稽核紀錄表且已結案，點檢表卻寫「尚未執行」——
       因為 ia_case.status 是**人工改的**，沒人回去改它就永遠停在「已發出」。
       改成**看證據**：這張通知單底下已經有查檢表，就是真的執行過了；
       資料上的狀態另由 ia_case_exec_sync() 順路補成 executing（年度計畫表的 ◎ 要看它）。 */
    $caseChk = [];
    try {
        $q = $db->prepare("SELECT case_id, COUNT(*) c FROM ia_check
                            WHERE case_id IS NOT NULL AND COALESCE(is_deleted,0)=0
                            GROUP BY case_id");
        $q->execute();
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $caseChk[(int)$r['case_id']] = (int)$r['c'];
    } catch (Throwable $e) {}
    $caseDone = 0; $missCase = [];
    foreach ($cases as $c) {
        $tag = '第 ' . (int)$c['seq_no'] . ' 次'
             . (trim((string)$c['case_no']) !== '' ? '（' . $c['case_no'] . '）' : '');
        if ((string)$c['status'] === 'closed') { $caseDone++; continue; }
        if ((string)$c['status'] === 'draft') {
            $m = ia_case_required_missing($db, (int)$c['case_id']);
            $missCase[] = $tag . '：還是草稿' . ($m ? '，缺 ' . implode('；', $m) : '，尚未按「完成」發出');
        } else {
            /* 「尚未執行」不可以只看狀態欄：底下有查檢表就是已經去稽核過了。 */
            $nChk = (int)($caseChk[(int)$c['case_id']] ?? 0);
            $missCase[] = $tag . '：' . ((string)$c['status'] === 'executing'
                ? ('執行中' . ($nChk ? '（已建立 ' . $nChk . ' 張查檢表）' : '') . '，尚未結案')
                : ((string)$c['status'] === 'issued'
                    ? ($nChk
                        ? ('已發出且已建立 ' . $nChk . ' 張查檢表（實際已執行），尚未結案')
                        : '已發出，還沒有建立任何查檢表（還沒開始稽核）')
                    : (string)$c['status']));
        }
    }
    if ($needCase > count($cases)) {
        $missCase[] = '年度計畫排了 ' . $needCase . ' 個月份，目前只建了 ' . count($cases) . ' 張通知單';
    }
    $add(['key' => 'case', 'stage' => '②通知', 'doc_no' => $no, 'doc_name' => $nm, 'pane' => 'case',
          'have' => count($cases), 'need' => max(1, $needCase), 'done' => $caseDone, 'missing' => $missCase,
          'label' => $cases ? ('已建 ' . count($cases) . ' 張，已結案 ' . $caseDone . ' 張') : '尚未建立']);

    /* ── ③事前會議／⑨結束會議（不在內稽自己的表裡，一律回查 meeting_record） ── */
    $meetNo = '2-GM-05-01'; $meetNm = '會議記錄';
    try {
        $d = eg_asdoc_get($db, 'meeting_record');
        if ($d) { $meetNo = eg_asdoc_no($d); $meetNm = (string)($d['doc_name'] ?? $meetNm); }
    } catch (Throwable $e) {}
    $meetStatus = function ($mid) use ($db): string {
        $mid = (int)$mid;
        if ($mid <= 0) return '';
        try {
            $q = $db->prepare("SELECT status FROM meeting_record WHERE meeting_id=?");
            $q->execute([$mid]);
            $s = $q->fetchColumn();
            return $s === false ? '' : (string)$s;   // 查不到＝紀錄被刪了，等同沒有
        } catch (Throwable $e) { return ''; }
    };
    foreach ([['pre', '③事前會議', 'pre_meeting_id', '事前會議紀錄'],
              ['end', '⑨結束會議', 'end_meeting_id', '結束會議紀錄']] as $mm) {
        /* 2026-09-22 使用者拍板：**同一個稽核期間只需要各一份**事前／結束會議紀錄，
           不是每一張稽核通知單各一份——同一次稽核分兩天查就會有兩張通知單，
           會議卻只開一次（舊版一張單算一份，第 2 張永遠被報成「還沒建立」）。
           同一份會議挂在好幾張通知單上也只算一份（以 meeting_id 去重）。 */
        $seen = []; $done = 0; $miss = []; $extra = [];
        foreach ($cases as $c) {
            $mid = (int)($c[$mm[2]] ?? 0);
            if ($mid <= 0 || isset($seen[$mid])) continue;
            $st = $meetStatus($mid);
            if ($st === '') continue;                 // 紀錄被刪了＝等同沒有
            $seen[$mid] = $st;
            $tag = '第 ' . (int)$c['seq_no'] . ' 次建立的';
            if ($st === 'done') $done++;
            else $extra[] = $tag . $mm[3] . '還是' . ($st === 'draft' ? '草稿' : '待簽核') . '，尚未完成';
        }
        $have = count($seen);
        /* 已經有一份完成的就算齊了，其餘未完成的降為說明（放在「還缺什麼」裡
           會變成「已完成」卻同時列着缺項，自相矛盾）。 */
        if ($cases && $have <= 0) {
            $miss[] = '這一次稽核還沒有' . $mm[3] . '（在任一張稽核通知單上建立一份即可）';
        } elseif ($done <= 0) {
            $miss = $extra;
        }
        $add(['key' => 'meet_' . $mm[0], 'stage' => $mm[1], 'doc_no' => $meetNo,
              'doc_name' => $meetNm . '（' . $mm[3] . '）', 'pane' => 'case',
              'have' => $have, 'need' => ($cases ? 1 : 0), 'done' => $done, 'missing' => $miss,
              'label' => $cases ? ($have ? ('已建立 ' . $have . ' 份，完成 ' . $done . ' 份') : '尚未建立')
                                : '沒有稽核通知單，無從建立',
              'note' => (!$cases ? '' : ('同一個稽核期間只需要一份'
                        . ($done > 0 && $extra ? '；另有尚未完成的：' . implode('、', $extra) : ''))),
              'state' => (!$cases ? 'todo' : ($done >= 1 ? 'ok' : ($have > 0 ? 'doing' : 'todo')))]);
    }

    /* ── ④⑤⑥三種查檢表 ── */
    $chkCnt = []; $chkDone = [];
    try {
        $q = $db->prepare("SELECT kind, COUNT(*) c, SUM(status='done') d FROM ia_check WHERE year=? AND COALESCE(is_deleted,0)=0 GROUP BY kind");
        $q->execute([$year]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $chkCnt[(string)$r['kind']] = (int)$r['c']; $chkDone[(string)$r['kind']] = (int)$r['d']; }
    } catch (Throwable $e) {}
    $stageOf = ['kpi' => '④查檢', 'system' => '⑤查檢', 'as' => '⑥查檢', 'type' => '⑥查檢'];
    foreach (array_keys(IA_CHECK_KINDS) as $k) {
        list($no, $nm) = $docOf($k);
        $n = (int)($chkCnt[$k] ?? 0);
        $dn = (int)($chkDone[$k] ?? 0);   // 草稿不算完成（2026-11-23：只有一份測試用草稿卻顯示「已完成」）
        $add(['key' => 'check_' . $k, 'stage' => ($stageOf[$k] ?? '④查檢'),
              'doc_no' => $no, 'doc_name' => $nm, 'pane' => 'check',
              'have' => $n, 'need' => 1, 'done' => $dn,
              'label' => $n ? ('已建立 ' . $n . ' 份' . ($dn < $n ? '，其中 ' . ($n - $dn) . ' 份尚未完成' : '')) : '尚未建立',
              'missing' => $n ? ($dn < $n ? [($n - $dn) . ' 份還是草稿'] : []) : ['這一年還沒有' . $nm]]);
    }

    /* ⑦⑧要等查檢表都做完才有「沒有缺失」可言——前面還沒到，不能顯示成已完成（2026-11-24 使用者回報）。
       完成的定義（使用者指定）：流程④~⑥都有資料且填寫完畢，而且
       ①沒有缺失，或 ②每一個缺失都開了一張不符合通知單（⑦）與對應的異常矯正處理單（⑧）。 */
    $chkTotal = array_sum($chkCnt); $chkDoneTotal = array_sum($chkDone);
    $checksFinished = ($chkTotal > 0 && $chkDoneTotal >= $chkTotal);
    $defN = 0; $defNc = 0; $defCar = 0;
    try {
        $q = $db->prepare("SELECT it.nc_id, it.car_id, n.nc_id AS nc_live, n.car_id AS nc_car
                             FROM ia_check_item it
                             JOIN ia_check ck ON ck.check_id = it.check_id
                             LEFT JOIN ia_nc n ON n.nc_id = it.nc_id AND COALESCE(n.is_deleted,0)=0
                            WHERE ck.year=? AND COALESCE(ck.is_deleted,0)=0 AND COALESCE(it.is_header,0)=0 AND it.result='ng'");
        $q->execute([$year]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $defN++;
            if ((int)$r['nc_live'] > 0) $defNc++;
            if ((int)$r['car_id'] > 0 || (int)$r['nc_car'] > 0) $defCar++;
        }
    } catch (Throwable $e) {}

    /* ── ⑦不符合通知單 ── */
    list($no, $nm) = $docOf('nc');
    $ncAll = 0; $ncClosed = 0; $ncOver = 0; $missNc = [];
    try {
        $q = $db->prepare("SELECT nc_no, stage, due_date FROM ia_nc WHERE year=? AND COALESCE(is_deleted,0)=0 ORDER BY nc_no");
        $q->execute([$year]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ncAll++;
            if ((string)$r['stage'] === 'closed') { $ncClosed++; continue; }
            $due  = (string)($r['due_date'] ?? '');
            $over = ($due !== '' && $due < $today);
            if ($over) $ncOver++;
            $missNc[] = $r['nc_no'] . '：' . (IA_NC_STAGES[(string)$r['stage']] ?? (string)$r['stage'])
                      . ($over ? '（已逾期 ' . eg_fmt_date($due) . '）'
                               : ($due !== '' ? '（期限 ' . eg_fmt_date($due) . '）' : ''));
        }
    } catch (Throwable $e) {}
    if ($checksFinished && $defNc < $defN) $missNc[] = '還有 ' . ($defN - $defNc) . ' 個缺失沒有開立不符合通知單';
    $add(['key' => 'nc', 'stage' => '⑦缺失', 'doc_no' => $no, 'doc_name' => $nm, 'pane' => 'nc',
          'have' => $ncAll, 'need' => 0, 'done' => $ncClosed, 'missing' => $missNc,
          'label' => $ncAll ? ('開立 ' . $ncAll . ' 張，已結案 ' . $ncClosed . ' 張' . ($ncOver ? '，逾期 ' . $ncOver . ' 張' : ''))
                            : ($checksFinished ? ($defN ? ('缺失 ' . $defN . ' 項，尚未開立不符合通知單') : '本年度沒有缺失、不需開立') : '尚未到這一步'),
          'state' => (!$checksFinished ? 'todo'
                       : ($ncOver ? 'warn'
                       : ($defNc < $defN ? 'doing'
                       : ($ncAll > 0 && $ncClosed < $ncAll ? 'doing' : 'ok')))),
          'note' => !$checksFinished ? '查檢表還沒全部完成，尚無從判斷有沒有缺失'
                    : ($defN ? ('缺失 ' . $defN . ' 項，已開立不符合通知單 ' . $defNc . ' 項；每個缺失都要開一張才算完成') : '沒有缺失不算漏單')]);

    /* ── ⑧由內稽開立的異常矯正處理單（CAR）──
       來源＝績效執行稽核查檢表「沒達成」自動開的那幾張，靠 ia_check_item.car_id 反查。 */
    list($no, $nm) = $docByNo('2-QA-01-04', '異常矯正處理單');
    $carAll = 0; $carClosed = 0; $missCar = [];
    try {
        $q = $db->prepare("SELECT o.car_no, o.status FROM ia_check_item it
                             JOIN ia_check ck ON ck.check_id = it.check_id
                             LEFT JOIN ia_nc n ON n.nc_id = it.nc_id AND COALESCE(n.is_deleted,0)=0
                             JOIN car_order o ON o.id = COALESCE(NULLIF(it.car_id,0), n.car_id)
                            WHERE ck.year=? AND COALESCE(ck.is_deleted,0)=0 AND o.status<>'stopped'
                            ORDER BY o.car_no");
        $q->execute([$year]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $carAll++;
            if ((string)$r['status'] === 'closed') $carClosed++;
            else $missCar[] = $r['car_no'] . '：尚未結案（目前 ' . (string)$r['status'] . '）';
        }
    } catch (Throwable $e) {}
    if ($checksFinished && $defCar < $defN) $missCar[] = '還有 ' . ($defN - $defCar) . ' 個缺失沒有對應的異常矯正處理單';
    $add(['key' => 'car', 'stage' => '⑧缺失', 'doc_no' => $no, 'doc_name' => $nm . '（由內稽開立）', 'pane' => 'check',
          'have' => $carAll, 'need' => 0, 'done' => $carClosed, 'missing' => $missCar,
          'label' => $carAll ? ('開立 ' . $carAll . ' 張，已結案 ' . $carClosed . ' 張') : ($checksFinished ? ($defN ? ('缺失 ' . $defN . ' 項，尚未開立矯正單') : '本年度沒有缺失、不需開立') : '尚未到這一步'),
          'state' => (!$checksFinished ? 'todo' : ($defCar < $defN ? 'doing' : ($carAll > 0 && $carClosed < $carAll ? 'doing' : 'ok'))),
          'note' => !$checksFinished ? '查檢表還沒全部完成，尚無從判斷'
                    : ($defN ? ('缺失 ' . $defN . ' 項，已開立矯正單 ' . $defCar . ' 項；每個缺失都要有對應的矯正單才算完成') : '沒有缺失不算漏單')]);

    /* ── ⑩稽核報告表 ── */
    list($no, $nm) = $docOf('report');
    $rep = null;
    try {
        $q = $db->prepare("SELECT * FROM ia_report WHERE year=? AND COALESCE(is_deleted,0)=0 LIMIT 1");
        $q->execute([$year]);
        $rep = $q->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {}
    if (!$rep) {
        $add(['key' => 'report', 'stage' => '⑩結案', 'doc_no' => $no, 'doc_name' => $nm, 'pane' => 'report',
              'state' => 'todo', 'label' => '尚未建立', 'missing' => ['這一年還沒有稽核報告表']]);
    } else {
        /* 2026-09-22 使用者拍板：**稽核報告表不需要核准，送出就是完成**
           （紙本 2-GM-06-08 本來就沒有核准格，畫面上也只有一顆「送出」）。
           舊資料還是 approved 的一律照算，不然以前核准過的年度會突然變回進行中
           （與 ia_year_status() 同一個口徑，兩邊不可以各自判一套）。 */
        $st  = (string)($rep['status'] ?? 'draft');
        $sent = in_array($st, ['submitted', 'approved'], true);
        $lab = ['draft' => '草稿（未送出）', 'submitted' => '已送出（完成）', 'approved' => '已送出（完成）'][$st] ?? $st;
        $miss = $sent ? [] : ['已建立但還沒送出'];
        $add(['key' => 'report', 'stage' => '⑩結案', 'doc_no' => $no, 'doc_name' => $nm, 'pane' => 'report',
              'have' => 1, 'need' => 1, 'done' => ($sent ? 1 : 0),
              'state' => ($sent ? 'ok' : 'doing'), 'label' => $lab, 'missing' => $miss,
              'note' => ($sent && !empty($rep['submit_date']) ? '送出日期 ' . eg_fmt_date((string)$rep['submit_date']) : '')]);
    }

    /* 依流程順序排列：stage 開頭的 ①~⑩ 是連續的 Unicode 字元（U+2460~U+2469），
       直接比碼位就是正確順序，不必再另外維護一份排序表（三種查檢表的來源是
       IA_CHECK_KINDS，它的登記順序不等於流程順序，靠插入順序排會變成 ⑥⑤④）。
       PHP 8 的 usort 是穩定排序，所以同一個階段的兩列仍維持加入的先後。 */
    // 流程順序鎖定（2026 年起）：還沒輪到的步驟標 blocked，畫面顯示「尚未開放」
    $gateOf = ['meet_pre' => 'meet_pre', 'check_kpi' => 'check', 'check_system' => 'check', 'check_as' => 'check',
               'check_type' => 'check', 'nc' => 'nc', 'car' => 'nc', 'meet_end' => 'meet_end', 'report' => 'report'];
    foreach ($rows as &$gr) {
        $gk = $gateOf[$gr['key'] ?? ''] ?? '';
        $gr['blocked'] = $gk !== '' ? ia_flow_gate($db, $year, $gk) : '';
        // 前面的步驟還沒完成、這一步就還沒開始：先前建的草稿不算進度，不能顯示「進行中」
        if ($gr['blocked'] !== '' && ($gr['state'] ?? '') === 'doing') $gr['state'] = 'todo';
    }
    unset($gr);
    usort($rows, function ($a, $b) {
        $k = function ($x) { $c = mb_substr((string)$x['stage'], 0, 1, 'UTF-8'); return mb_ord($c, 'UTF-8') ?: 0; };
        return $k($a) <=> $k($b);
    });

    $sum = ['ok' => 0, 'doing' => 0, 'todo' => 0, 'warn' => 0, 'na' => 0];
    foreach ($rows as $r) { $sum[$r['state']] = ($sum[$r['state']] ?? 0) + 1; }
    return ['year' => $year, 'rows' => $rows, 'summary' => $sum];
}

/**
 * 稽核報告表（2-GM-06-08）內容全部由該年度的 IA 單算出來：
 *   每個受稽單位一列：主／次／觀 缺點數、受稽時間、稽核員、預定完成改善時間
 *   缺點記錄＝「單位-IA編號 表單編號 表單名稱」逐條列出
 * 預定完成改善時間預設取該單位所有 IA 單的最晚期限，ia_case_dept.improve_due 有填就以它為準。
 */
function ia_report_data(PDO $db, int $year): array
{
    $rows = [];
    try {
        $st = $db->prepare("SELECT * FROM ia_nc WHERE year=? AND COALESCE(is_deleted,0)=0
                            ORDER BY dept_name, nc_no");
        $st->execute([$year]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}

    // 該年度各受稽單位的受稽時間／稽核員／人工指定的改善期限
    // 稽核員可多位，報告表要「一人一列、部門與姓名同一列」，所以連人員清單一起帶出來
    $caseDept = [];
    try {
        $st = $db->prepare("SELECT cd.* FROM ia_case_dept cd JOIN ia_case c ON c.case_id=cd.case_id
                            WHERE c.year=? AND COALESCE(c.is_deleted,0)=0
                            ORDER BY cd.audited_date, cd.cd_id");
        $st->execute([$year]);
        $cdRows = $st->fetchAll(PDO::FETCH_ASSOC);
        $pmap = ia_cd_people_map($db, array_map(function ($r) { return (int)$r['cd_id']; }, $cdRows), $cdRows);
        foreach ($cdRows as $r) {
            $k = (string)($r['dept_name'] ?? '');
            if ($k === '') continue;
            if (!isset($caseDept[$k])) {
                $r['auditors'] = $pmap[(int)$r['cd_id']]['auditor'] ?? [];
                $caseDept[$k] = $r;
            }
        }
    } catch (Throwable $e) {}

    $byDept = [];
    $records = [];
    foreach ($rows as $r) {
        $d = (string)($r['dept_name'] ?? '（未指定單位）');
        if (!isset($byDept[$d])) {
            $cd = $caseDept[$d] ?? [];
            $byDept[$d] = [
                'dept_name'    => $d,
                'major'        => 0, 'minor' => 0, 'observe' => 0,
                'audited_date' => (string)($cd['audited_date'] ?? ''),
                'audited_time' => (string)($cd['audited_time'] ?? ''),
                'auditor_name' => (string)($cd['auditor_name'] ?? ''),
                'auditors'     => $cd['auditors'] ?? [],
                'improve_due'  => (string)($cd['improve_due'] ?? ''),
                'auto_due'     => '',
                'closed'       => 0, 'total' => 0,
            ];
        }
        $t = (string)($r['nc_type'] ?? '');
        if     ($t === 'major')   $byDept[$d]['major']++;
        elseif ($t === 'minor')   $byDept[$d]['minor']++;
        elseif ($t === 'observe') $byDept[$d]['observe']++;
        $byDept[$d]['total']++;
        if ((string)$r['stage'] === 'closed') $byDept[$d]['closed']++;
        $due = (string)($r['due_date'] ?? '');
        if ($due !== '' && $due > $byDept[$d]['auto_due']) $byDept[$d]['auto_due'] = $due;
        // 受稽時間／稽核員：IA 單上有就以它為準（同一單位跨案件時較準）
        if ($byDept[$d]['audited_date'] === '' && (string)($r['audit_date'] ?? '') !== '') {
            $byDept[$d]['audited_date'] = (string)$r['audit_date'];
        }
        if ($byDept[$d]['auditor_name'] === '' && (string)($r['auditor_name'] ?? '') !== '') {
            $byDept[$d]['auditor_name'] = (string)$r['auditor_name'];
            // 只有 IA 單查得到稽核員時，至少讓報告表印得出姓名（部門就留白）
            if (!$byDept[$d]['auditors']) {
                $byDept[$d]['auditors'] = [['user_id' => (int)($r['auditor_id'] ?? 0),
                                            'user_name' => (string)$r['auditor_name'], 'dept_name' => '']];
            }
        }
        $records[] = [
            'dept_name' => $d,
            'nc_no'     => (string)($r['nc_no'] ?? ''),
            'form_no'   => (string)($r['ref_form_no'] ?? ''),
            // 缺點記錄要印**表單的中文名稱**（2026-09-18 使用者要求），編號本身看不出是哪一張表單。
            // 一律即時由 as_document 用編號回查（不存一份在 IA 單上，改名了才不會對不起來＝鐵律4）。
            'form_name' => ia_nc_form_name($db, $r),
            'fact'      => (string)($r['fact'] ?? ''),
            'nc_id'     => (int)$r['nc_id'],
            'stage'     => (string)$r['stage'],
        ];
    }
    /* 績效執行稽核查檢表「沒達成」自動開立的異常矯正處理單也是這次稽核的缺失
       （2026-11-23 使用者指出：矯正單中有 2 筆內稽異常轉開的，報告表卻只列 1 個缺失）。
       來源＝ia_check_item.car_id；矯正單已不存在（被刪）或已停用的不列。
       沒有嚴重度欄位，一律算「次」要缺點。 */
    try {
        $st = $db->prepare("SELECT it.col_a AS dept, it.col_b AS ind, it.col_c AS goal, o.id AS car_id, o.car_no, o.status,
                                   o.correction_due, ck.check_id
                              FROM ia_check_item it
                              JOIN ia_check ck ON ck.check_id = it.check_id
                              JOIN car_order o ON o.id = it.car_id
                             WHERE ck.year=? AND COALESCE(ck.is_deleted,0)=0 AND it.car_id IS NOT NULL
                               AND o.status<>'stopped'
                             ORDER BY it.col_a, o.car_no");
        $st->execute([$year]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = (string)($r['dept'] ?: '（未指定單位）');
            if (!isset($byDept[$d])) {
                $cd = $caseDept[$d] ?? [];
                $byDept[$d] = ['dept_name' => $d, 'major' => 0, 'minor' => 0, 'observe' => 0,
                    'audited_date' => (string)($cd['audited_date'] ?? ''), 'audited_time' => (string)($cd['audited_time'] ?? ''),
                    'auditor_name' => (string)($cd['auditor_name'] ?? ''), 'auditors' => $cd['auditors'] ?? [],
                    'improve_due' => (string)($cd['improve_due'] ?? ''), 'auto_due' => '', 'closed' => 0, 'total' => 0];
            }
            $byDept[$d]['minor']++; $byDept[$d]['total']++;
            $isClosed = ((string)$r['status'] === 'closed');
            if ($isClosed) $byDept[$d]['closed']++;
            $records[] = ['dept_name' => $d, 'nc_no' => (string)$r['car_no'], 'form_no' => '2-GM-06-03',
                'form_name' => '績效執行稽核查檢表', 'fact' => (string)$r['ind'] . '未達標（異常矯正處理單）',
                'nc_id' => 0, 'car_id' => (int)$r['car_id'], 'stage' => $isClosed ? 'closed' : 'issued'];
        }
    } catch (Throwable $e) {}
    foreach ($byDept as &$d) { if ($d['improve_due'] === '') $d['improve_due'] = $d['auto_due']; }
    unset($d);

    // 沒有任何缺點但確實受稽過的單位也要列出來（缺點數 0）
    foreach ($caseDept as $name => $cd) {
        if (isset($byDept[$name])) continue;
        $byDept[$name] = [
            'dept_name'=>$name, 'major'=>0, 'minor'=>0, 'observe'=>0,
            'audited_date'=>(string)($cd['audited_date'] ?? ''), 'audited_time'=>(string)($cd['audited_time'] ?? ''),
            'auditor_name'=>(string)($cd['auditor_name'] ?? ''), 'auditors'=>$cd['auditors'] ?? [],
            'improve_due'=>(string)($cd['improve_due'] ?? ''),
            'auto_due'=>'', 'closed'=>0, 'total'=>0,
        ];
    }

    return ['rows'=>array_values($byDept), 'records'=>$records];
}

/**
 * 這張 IA 單指的那份表單叫什麼（缺點記錄要印中文名稱）。
 * **兩條路，先編號再來源**：
 *   ①先用 `ref_form_no` 的編號回查 `as_document`
 *   ②查不到就走這張 IA 單的來源查檢表項目（`src_item_id` → `ia_check_item.ref_id`＝as_document.id）
 * 第二條路是為了**AS 文件日後改編號／改所屬單位**——編號一改，只靠編號回查就會查不到名稱，
 * 但查檢表項目上存的是文件 id，改號也還指得到同一份文件（2026-09-18 使用者問到這件事）。
 */
function ia_nc_form_name(PDO $db, array $nc): string
{
    // ①建立當下存的快照最可靠（日後改編號／改名／廢止都不影響這張已開的單）
    $snap = trim((string)($nc['ref_form_name'] ?? ''));
    if ($snap !== '') return $snap;
    $byNo = ia_asdoc_name_by_no($db, (string)($nc['ref_form_no'] ?? ''));
    if ($byNo !== '') return $byNo;
    $iid = (int)($nc['src_item_id'] ?? 0);
    if (!$iid) return '';
    try {
        $st = $db->prepare("SELECT d.doc_name FROM ia_check_item i
                              JOIN as_document d ON d.id = i.ref_id
                             WHERE i.item_id=? AND i.ref_kind='as_document'");
        $st->execute([$iid]);
        return (string)($st->fetchColumn() ?: '');
    } catch (Throwable $e) { return ''; }
}

/**
 * AS 文件編號 → 中文名稱（缺點記錄要印表單名稱，光看編號看不出是哪一張表）。
 * 一次把 as_document 讀進靜態快取；編號查不到就回空字串，呼叫端自行決定要不要留白。
 * 編號可能帶版次或前後空白，比對前先 trim，並允許「編號 名稱」這種已經合併過的舊資料。
 */
function ia_asdoc_name_by_no(PDO $db, string $docNo): string
{
    static $map = null;
    if ($map === null) {
        $map = [];
        try {
            foreach ($db->query("SELECT doc_no, doc_name FROM as_document")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $map[trim((string)$r['doc_no'])] = (string)$r['doc_name'];
            }
        } catch (Throwable $e) {}
    }
    $no = trim($docNo);
    if ($no === '') return '';
    if (isset($map[$no])) return $map[$no];
    // 舊資料可能寫成「2-SM-02-01 客戶訂單審查表」或「2-SM-02-01B」，取得出編號那一段再比一次
    if (preg_match('/^\s*([0-9]-[A-Za-z]{2}-[0-9]{2}(?:-[0-9]{2})?)/', $no, $m) && isset($map[$m[1]])) return $map[$m[1]];
    return '';
}

/* ============================ 附件 ============================ */

/** 內稽附件目錄（鐵律5：路徑即時組，DB 只存檔名） */
function ia_attach_dir(PDO $db): string
{
    require_once __DIR__ . '/attach_lib.php';
    return eg_attach_dir($db, 'ia_attach_dir', '內部稽核');
}

/** 列印用的圖章模板（含 schema，前端 eg_stamp.js 要吃它才畫得出模板章） */
function ia_stamp_template(PDO $db): ?array
{
    $id = (int)(ia_settings($db)['ia_stamp_tpl_id'] ?? 0);
    if (!$id) return null;
    try {
        $st = $db->prepare("SELECT id, tpl_name, schema_json FROM stamp_template WHERE id=? AND is_active=1");
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        return ['id' => (int)$r['id'], 'tpl_name' => $r['tpl_name'],
                'schema' => json_decode((string)$r['schema_json'], true)];
    } catch (Throwable $e) { return null; }
}

/* ============================ 受稽單位（含群組） ============================ */

/**
 * 全站的「受稽單位」清單＝已設定的群組 ＋ 沒被任何群組收編的單一部門。
 * 使用者要求：生產部、生產1廠、生產2廠、生產3廠 這種要能綁成同一個受稽單位。
 * 回傳每列：
 *   key       代表部門 id（ia_plan_dept / ia_case_dept / ia_nc 一律存這個）
 *   name      顯示名稱（群組用群組名稱，單一部門用部門名稱）
 *   unit_id   群組 id（單一部門為 0）
 *   dept_ids  這個受稽單位涵蓋的所有部門 id（單一部門就是自己一個）
 *   is_group  1=群組
 */
function ia_audit_units(PDO $db): array
{
    $depts = [];
    try {
        foreach ($db->query("SELECT id, name, parent_id, level, sort_order FROM department ORDER BY sort_order, id")
                    ->fetchAll(PDO::FETCH_ASSOC) as $d) $depts[(int)$d['id']] = $d;
    } catch (Throwable $e) { return []; }

    $units = []; $taken = [];
    try {
        $rows = $db->query("SELECT * FROM ia_audit_unit WHERE is_active=1 ORDER BY sort_order, unit_id")
                   ->fetchAll(PDO::FETCH_ASSOC);
        $mem = [];
        foreach ($db->query("SELECT unit_id, dept_id FROM ia_audit_unit_dept")->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $mem[(int)$m['unit_id']][] = (int)$m['dept_id'];
        }
        foreach ($rows as $u) {
            $uid  = (int)$u['unit_id'];
            $main = (int)$u['main_dept_id'];
            $ids  = $mem[$uid] ?? [];
            if (!in_array($main, $ids, true)) $ids[] = $main;          // 代表部門一定算成員
            $ids = array_values(array_filter($ids, function ($i) use ($depts) { return isset($depts[$i]); }));
            if (!$ids || !isset($depts[$main])) continue;              // 部門被刪掉的群組直接跳過
            foreach ($ids as $i) $taken[$i] = 1;
            $units[] = ['key' => $main, 'name' => (string)$u['unit_name'], 'unit_id' => $uid,
                        'dept_ids' => $ids, 'is_group' => 1,
                        'members' => array_map(function ($i) use ($depts) { return $depts[$i]['name']; }, $ids),
                        'sort_order' => (int)$u['sort_order']];
        }
    } catch (Throwable $e) {}

    foreach ($depts as $id => $d) {
        if (isset($taken[$id])) continue;
        $units[] = ['key' => $id, 'name' => (string)$d['name'], 'unit_id' => 0,
                    'dept_ids' => [$id], 'is_group' => 0, 'members' => [(string)$d['name']],
                    'sort_order' => (int)$d['sort_order']];
    }
    usort($units, function ($a, $b) {
        if ($a['sort_order'] !== $b['sort_order']) return $a['sort_order'] <=> $b['sort_order'];
        return $a['key'] <=> $b['key'];
    });
    return $units;
}

/** 部門 id → 它所屬受稽單位的代表部門 id（沒被群組收編就是自己） */
function ia_unit_key_of_dept(PDO $db, int $deptId): int
{
    static $map = null;
    if ($map === null) {
        $map = [];
        foreach (ia_audit_units($db) as $u) foreach ($u['dept_ids'] as $d) $map[$d] = $u['key'];
    }
    return $map[$deptId] ?? $deptId;
}

/** 某受稽單位涵蓋的所有部門 id（含各自子部門），用於判定「這個人是不是受稽單位的人」 */
function ia_unit_dept_scope(PDO $db, int $unitKey): array
{
    $out = [];
    foreach (ia_audit_units($db) as $u) {
        if ($u['key'] !== $unitKey) continue;
        foreach ($u['dept_ids'] as $d) {
            foreach (eg_dept_subtree_ids($db, $d) ?: [$d] as $x) $out[(int)$x] = 1;
        }
        break;
    }
    if (!$out) foreach (eg_dept_subtree_ids($db, $unitKey) ?: [$unitKey] as $x) $out[(int)$x] = 1;
    return array_keys($out);
}

/** 檢查群組設定是否合法（成員不可被別的群組佔走、代表部門必須是成員之一） */
function ia_unit_validate(PDO $db, int $unitId, string $name, int $mainDeptId, array $deptIds): string
{
    $name = trim($name);
    if ($name === '') return '請填受稽單位名稱';
    if (mb_strlen($name) > 50) return '受稽單位名稱過長（上限 50 字）';
    $deptIds = array_values(array_unique(array_filter(array_map('intval', $deptIds))));
    if (count($deptIds) < 2) return '群組至少要有兩個部門（只有一個部門不需要設群組）';
    if (!$mainDeptId || !in_array($mainDeptId, $deptIds, true)) return '代表部門必須是成員之一';
    try {
        $in = implode(',', array_fill(0, count($deptIds), '?'));
        $st = $db->prepare("SELECT COUNT(*) FROM department WHERE id IN ($in)");
        $st->execute($deptIds);
        if ((int)$st->fetchColumn() !== count($deptIds)) return '有部門不存在';
        $st = $db->prepare("SELECT u.unit_name FROM ia_audit_unit_dept ud
                            JOIN ia_audit_unit u ON u.unit_id=ud.unit_id AND u.is_active=1
                            WHERE ud.dept_id IN ($in) AND ud.unit_id<>? LIMIT 1");
        $st->execute(array_merge($deptIds, [$unitId]));
        $dup = $st->fetchColumn();
        if ($dup) return '有部門已經被「' . $dup . '」收編了，一個部門只能屬於一個受稽單位';
    } catch (Throwable $e) { return '檢查失敗：' . $e->getMessage(); }
    return '';
}

/* ============================ 稽核員／陪檢員資格名單 ============================ */

const IA_QUALIFY_KINDS = ['auditor' => '稽核員', 'escort' => '陪檢員'];

/**
 * 資格認到「人員＋部門＋職稱」＝一個職務一筆（使用者要求 2026-08-26）。
 * 兼任的人可能主職沒有稽核員資格、兼任職才有（或反過來），所以不能只認到「人」。
 * 職務鍵格式一律 'uid:deptId:positionId'，前後端共用同一個字串。
 */
function ia_post_key(int $uid, ?int $deptId, ?int $posId): string
{
    return $uid . ':' . (int)$deptId . ':' . (int)$posId;
}

/** 'uid:deptId:posId' → [uid, deptId, posId]；格式不對回 [0,0,0] */
function ia_post_parse(string $key): array
{
    $p = explode(':', trim($key));
    if (count($p) !== 3) return [0, 0, 0];
    return [(int)$p[0], (int)$p[1], (int)$p[2]];
}

/**
 * 資格名單本身認到的是「部門＋職稱」＝一個職稱一筆（使用者要求 2026-09-09）。
 * 人員會異動、離職、調部門，但「這個職稱可以當稽核員」不會跟著變；
 * 所以名單只記職務，**人名一律在建稽核通知單的當下即時抓**該部門該職稱目前的在職人員。
 * 職務鍵格式 'deptId:positionId'，前後端共用同一個字串（跟人員層級的 post_key3 是兩種東西）。
 */
function ia_job_key(?int $deptId, ?int $posId): string
{
    return (int)$deptId . ':' . (int)$posId;
}

/** 'deptId:posId' → [deptId, posId]；格式不對回 [0,0] */
function ia_job_parse(string $key): array
{
    $p = explode(':', trim($key));
    if (count($p) !== 2) return [0, 0];
    return [(int)$p[0], (int)$p[1]];
}

/**
 * 資格規則（原始列）。回 kind => [ ['rule_kind','user_id','dept_id','position_id','start_date','end_date','note'], ... ]
 * rule_kind: job=部門＋職稱（該職務上的人都有資格）／user=部門＋職稱＋指定人員（只有這個人有資格）
 */
function ia_qualify_rules(PDO $db): array
{
    $out = array_fill_keys(array_keys(IA_QUALIFY_KINDS), []);
    try {
        foreach ($db->query("SELECT kind, rule_kind, user_id, dept_id, position_id, start_date, end_date, note
                             FROM ia_qualified_person ORDER BY sort_order, qp_id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!isset($out[$r['kind']])) continue;
            $out[$r['kind']][] = [
                'rule_kind'   => ((string)($r['rule_kind'] ?? 'job') === 'user' && (int)$r['user_id'] > 0) ? 'user' : 'job',
                'user_id'     => (int)$r['user_id'],
                'dept_id'     => (int)$r['dept_id'],
                'position_id' => (int)$r['position_id'],
                'start_date'  => $r['start_date'],
                'end_date'    => $r['end_date'],
                'note'        => (string)($r['note'] ?? ''),
            ];
        }
    } catch (Throwable $e) {}
    return $out;
}

/** 任期是否涵蓋某個日期（空起日＝最早、空迄日＝至今；與 as_doc_editor_term 同一套語意） */
function ia_term_covers(?string $start, ?string $end, string $date): bool
{
    if ($date === '') return true;                       // 沒有業務日期就不用任期過濾
    if ($start && $date < $start) return false;
    if ($end   && $date > $end)   return false;
    return true;
}

/**
 * 「AS 文件負責人自動具備稽核員資格」（使用者要求 2026-09-16）。
 * 期間比照 as_document_management.php→系統設定→結構總覽列印 裡設的**任期**，
 * 所以文管中心負責人換人時這裡自動跟著換，不必回來改名單。
 * 回傳 [user_id => 說明文字]；$date 空＝用今天。
 */
function ia_as_owner_auto_users(PDO $db, string $date): array
{
    require_once __DIR__ . '/asdoc_editor_lib.php';
    $d = ($date !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) ? $date : ia_today($db);
    $e = eg_asdoc_editor_at($db, $d);
    if (!$e || !(int)$e['id']) return [];
    return [(int)$e['id'] => 'AS 文件負責人（任期自動帶入）'];
}

/**
 * 某身分「可以挑的人」＝資格名單涵蓋到的職務上、**該業務日期當時在職**的人
 * （一個職務一列，跨部門兼任的人會出現多列）。
 *
 * $asofDate（Y-m-d，空＝現況）是 2026-09-16 使用者交辦的重點：
 *   補歷史單據時要挑得到「當時在職、現在已離職」的人，職稱也要是**當時**的職稱
 *   （例：文管中心負責人葉卿雅在 2025-11-03／2025-12-04 都還在職，補那兩張單時必須挑得到）。
 *   走共用的 eg_people_posts_asof()，不在這裡自己寫一套（鐵律4、ai-rules/22）。
 *
 * 三種資格來源（任一命中即可）：
 *   ①job 規則：該「部門＋職稱」上的人都有資格
 *   ②user 規則：只有指定的那個人、在該職務上、且業務日期落在任期內才有資格
 *     （代理人臨時具備資格用——同部門同職稱的其他人不會跟著有資格）
 *   ③AS 文件負責人：自動具備**稽核員**資格，期間＝AS 任期
 *
 * **明確規則一條都沒設定時一律回全部**——否則模組剛上線一個人都挑不到，使用者會以為壞掉。
 * 每列在 eg_people_posts() 的欄位之外多帶 post_key3 與 qualify_note。
 */
function ia_qualified_posts(PDO $db, string $kind, string $asofDate = ''): array
{
    $all = [];
    try {
        $all = ($asofDate !== '') ? eg_people_posts_asof($db, [], $asofDate) : eg_people_posts($db, []);
    } catch (Throwable $e) { $all = []; }
    foreach ($all as &$p) {
        $p['post_key3']    = ia_post_key((int)$p['id'], $p['dept_id'], $p['position_id']);
        $p['qualify_note'] = '';
    }
    unset($p);
    if (!isset(IA_QUALIFY_KINDS[$kind])) return $all;

    $rules = ia_qualify_rules($db)[$kind] ?? [];
    if (!$rules) return $all;                     // 沒設定＝不限制

    $date = ($asofDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $asofDate)) ? $asofDate : '';
    $jobKeys = [];      // 'deptId:posId' => 1
    $userKeys = [];     // 'uid:deptId:posId' => note
    foreach ($rules as $r) {
        if (!ia_term_covers($r['start_date'], $r['end_date'], $date)) continue;
        if ($r['rule_kind'] === 'user') {
            $userKeys[ia_post_key($r['user_id'], $r['dept_id'], $r['position_id'])] =
                ($r['note'] !== '' ? $r['note'] : '指定人員');
        } else {
            $jobKeys[ia_job_key($r['dept_id'], $r['position_id'])] = 1;
        }
    }
    // AS 文件負責人自動具備稽核員資格（該人的每一個職務都算）
    $autoUsers = ($kind === 'auditor') ? ia_as_owner_auto_users($db, $date) : [];

    $out = [];
    foreach ($all as $p) {
        $note = '';
        if (isset($jobKeys[ia_job_key($p['dept_id'], $p['position_id'])])) {
            $note = '';
        } elseif (isset($userKeys[$p['post_key3']])) {
            $note = $userKeys[$p['post_key3']];
        } elseif (isset($autoUsers[(int)$p['id']])) {
            $note = $autoUsers[(int)$p['id']];
        } else {
            continue;
        }
        $p['qualify_note'] = $note;
        $out[] = $p;
    }
    return $out;
}

/**
 * 相容用：某身分的合格「人員」清單（去重）。
 * 有些地方只需要知道「這個人有沒有資格」（例如判斷既有單據上的人還算不算數）。
 */
function ia_qualified_people(PDO $db, string $kind, string $asofDate = ''): array
{
    $seen = []; $out = [];
    foreach (ia_qualified_posts($db, $kind, $asofDate) as $p) {
        $id = (int)$p['id'];
        if (isset($seen[$id])) continue;
        $seen[$id] = 1; $out[] = $p;
    }
    return $out;
}

/** 目前設定的名單（管理畫面用），回 kind => ['deptId:posId', ...]（只含 job 規則） */
function ia_qualify_map(PDO $db): array
{
    $out = array_fill_keys(array_keys(IA_QUALIFY_KINDS), []);
    $seen = [];
    foreach (ia_qualify_rules($db) as $kind => $rules) {
        foreach ($rules as $r) {
            if ($r['rule_kind'] !== 'job') continue;
            $k = ia_job_key($r['dept_id'], $r['position_id']);
            if (isset($seen[$kind . '|' . $k])) continue;
            $seen[$kind . '|' . $k] = 1;
            $out[$kind][] = $k;
        }
    }
    return $out;
}

/** 目前設定的「指定人員」列（管理畫面用），回 kind => [ {post_key3, user_id, user_name, dept/position 名稱, start_date, end_date, note}, ... ] */
function ia_qualify_users(PDO $db): array
{
    $out = array_fill_keys(array_keys(IA_QUALIFY_KINDS), []);
    $rules = ia_qualify_rules($db);
    $uids = [];
    foreach ($rules as $rs) foreach ($rs as $r) if ($r['rule_kind'] === 'user') $uids[$r['user_id']] = 1;
    if (!$uids) return $out;

    $names = $deptN = $posN = [];
    try {
        $in = implode(',', array_map('intval', array_keys($uids)));
        foreach ($db->query("SELECT id, user_cname, state FROM `user` WHERE id IN ($in)")->fetchAll(PDO::FETCH_ASSOC) as $u)
            $names[(int)$u['id']] = ['name' => (string)$u['user_cname'], 'resigned' => ((int)$u['state'] === 0)];
        foreach ($db->query("SELECT id, name FROM department")->fetchAll(PDO::FETCH_ASSOC) as $d) $deptN[(int)$d['id']] = (string)$d['name'];
        foreach ($db->query("SELECT id, name FROM position")->fetchAll(PDO::FETCH_ASSOC)   as $p) $posN[(int)$p['id']]  = (string)$p['name'];
    } catch (Throwable $e) {}

    foreach ($rules as $kind => $rs) {
        foreach ($rs as $r) {
            if ($r['rule_kind'] !== 'user') continue;
            $out[$kind][] = [
                'post_key3'     => ia_post_key($r['user_id'], $r['dept_id'], $r['position_id']),
                'user_id'       => $r['user_id'],
                'user_name'     => $names[$r['user_id']]['name'] ?? ('#' . $r['user_id']),
                'resigned'      => !empty($names[$r['user_id']]['resigned']),
                'dept_id'       => $r['dept_id'],
                'dept_name'     => $deptN[$r['dept_id']] ?? '',
                'position_id'   => $r['position_id'],
                'position_name' => $posN[$r['position_id']] ?? '',
                'start_date'    => $r['start_date'],
                'end_date'      => $r['end_date'],
                'note'          => $r['note'],
            ];
        }
    }
    return $out;
}

/**
 * 資格名單可以挑的「部門＋職稱」清單（管理畫面用）。
 * 來源＝目前**真的有人在任**的職務組合；另外把「已經在名單上、但現在剛好沒有人」的組合也補進來
 * （職缺是暫時的，不補進來使用者會看不到自己設過什麼、也沒得取消）。
 * 每列：job_key/dept_id/dept_name/position_id/position_name/people[]/people_count。
 */
function ia_job_options(PDO $db, array $alsoKeys = []): array
{
    $rows = [];
    $posts = [];
    try { $posts = eg_people_posts($db, []); } catch (Throwable $e) { $posts = []; }
    foreach ($posts as $p) {
        $k = ia_job_key($p['dept_id'], $p['position_id']);
        if (!isset($rows[$k])) {
            $rows[$k] = [
                'job_key'       => $k,
                'dept_id'       => (int)$p['dept_id'],   'dept_name'     => (string)$p['dept_name'],
                'position_id'   => (int)$p['position_id'],'position_name' => (string)$p['position_name'],
                'dept_sort'     => (int)($p['dept_sort'] ?? 999),
                'position_sort' => (int)($p['position_sort'] ?? 999),
                'people'        => [],
            ];
        }
        $rows[$k]['people'][] = (string)$p['user_cname']
            . ((int)$p['is_main'] === 0 ? '（兼任）' : '')
            . (!empty($p['leave_note']) ? '［' . $p['leave_note'] . '］' : '');
    }

    // 名單上但目前沒人在任的職務：查得到部門／職稱名稱就補一列出來（人數 0）
    $need = [];
    foreach ($alsoKeys as $k) {
        $k = trim((string)$k);
        if ($k === '' || isset($rows[$k])) continue;
        list($d, $ps) = ia_job_parse($k);
        if ($d && $ps) $need[$k] = [$d, $ps];
    }
    if ($need) {
        $dn = $pn = $dsort = $psort = [];
        try {
            foreach ($db->query("SELECT id, name, COALESCE(sort_order,999) s FROM department")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $dn[(int)$r['id']] = (string)$r['name']; $dsort[(int)$r['id']] = (int)$r['s'];
            }
            foreach ($db->query("SELECT id, name, COALESCE(sort_order,999) s FROM position")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $pn[(int)$r['id']] = (string)$r['name']; $psort[(int)$r['id']] = (int)$r['s'];
            }
        } catch (Throwable $e) {}
        foreach ($need as $k => $dp) {
            list($d, $ps) = $dp;
            if (!isset($dn[$d]) || !isset($pn[$ps])) continue;   // 部門或職稱已被刪掉＝這個組合不存在了
            $rows[$k] = ['job_key' => $k, 'dept_id' => $d, 'dept_name' => $dn[$d],
                         'position_id' => $ps, 'position_name' => $pn[$ps],
                         'dept_sort' => $dsort[$d] ?? 999, 'position_sort' => $psort[$ps] ?? 999, 'people' => []];
        }
    }

    $out = array_values($rows);
    // 欄位順序固定「部門/職稱」，排序依部門與職稱的 sort_order（ai-rules/08 第五節鐵則6）
    usort($out, function ($a, $b) {
        return [$a['dept_sort'], $a['dept_id'], $a['position_sort'], $a['position_id']]
           <=> [$b['dept_sort'], $b['dept_id'], $b['position_sort'], $b['position_id']];
    });
    foreach ($out as &$r) $r['people_count'] = count($r['people']);
    unset($r);
    return $out;
}

/**
 * 整批覆寫某身分的名單。傳入的是職務鍵 'deptId:posId'（部門＋職稱，不含人）。
 * 空陣列＝不限制（全體在職員工的所有職務都可指派）。
 * 只存「部門與職稱都真的存在」的組合——直接打 API 塞一個不存在的組合一樣進不了資料庫（鐵律8）；
 * **不存在的組合略過就好、不整批擋下**：名單是舊資料，部門或職稱遲早會被改，
 * 擋下來的話使用者連一個字都改不了（2026-09-09 使用者回報「一直顯示儲存失敗」的教訓）。
 * 目前沒有人在任的職務**照存**——職缺是暫時的，新人接任就自動有資格。
 * 回傳被略過的職務鍵，讓呼叫端可以回報「清掉了幾筆」。
 */
function ia_qualify_save(PDO $db, string $kind, array $jobKeys, string $byName, ?array $userRules = null): array
{
    if (!isset(IA_QUALIFY_KINDS[$kind])) throw new RuntimeException('身分別不正確');

    $depts = $poss = [];
    try {
        foreach ($db->query("SELECT id FROM department")->fetchAll(PDO::FETCH_COLUMN) as $id) $depts[(int)$id] = 1;
        foreach ($db->query("SELECT id FROM position")->fetchAll(PDO::FETCH_COLUMN)   as $id) $poss[(int)$id]  = 1;
    } catch (Throwable $e) {}
    // 部門或職稱一筆都查不到＝資料讀取失敗，這時候「全部略過」會把整份名單清光，寧可擋下來
    if (!$depts || !$poss) throw new RuntimeException('目前查不到部門或職稱資料，為避免誤刪名單已停止儲存');

    $keys = []; $dropped = [];
    foreach ($jobKeys as $k) {
        $k = trim((string)$k);
        if ($k === '' || isset($keys[$k])) continue;
        list($d, $p) = ia_job_parse($k);
        if (!$d || !$p || !isset($depts[$d]) || !isset($poss[$p])) { $dropped[$k] = 1; continue; }
        $keys[$k] = 1;
    }

    /* 指定人員規則（職位＋這個人；可帶任期）。$userRules 傳 null＝呼叫端這次沒有送這一段，
       維持原本的資料不動（與製表人 iaMakerFromPost() 同一套「有沒有送」的判別法：
       送空陣列＝真的要清光，沒送＝舊呼叫端不要動它）。 */
    $users = [];
    if (is_array($userRules)) {
        $seen = [];
        foreach ($userRules as $r) {
            if (!is_array($r)) continue;
            $uid = (int)($r['user_id'] ?? 0);
            $d   = (int)($r['dept_id'] ?? 0);
            $p   = (int)($r['position_id'] ?? 0);
            // 前端也是送職務鍵，兩種格式都收
            if (!$uid && isset($r['post_key3'])) list($uid, $d, $p) = ia_post_parse((string)$r['post_key3']);
            if (!$uid || !$d || !$p || !isset($depts[$d]) || !isset($poss[$p])) { $dropped['user:' . $uid] = 1; continue; }
            $s = trim((string)($r['start_date'] ?? '')); $e = trim((string)($r['end_date'] ?? ''));
            if ($s !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) throw new RuntimeException('指定人員的任期起日格式不正確');
            if ($e !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $e)) throw new RuntimeException('指定人員的任期迄日格式不正確');
            if ($s !== '' && $e !== '' && $s > $e) throw new RuntimeException('指定人員的任期起日不可晚於迄日');
            $sig = $uid . ':' . $d . ':' . $p . ':' . $s . ':' . $e;
            if (isset($seen[$sig])) continue;
            $seen[$sig] = 1;
            $users[] = ['user_id' => $uid, 'dept_id' => $d, 'position_id' => $p,
                        'start' => ($s ?: null), 'end' => ($e ?: null),
                        'note' => mb_substr(trim((string)($r['note'] ?? '')), 0, 100)];
        }
    } else {
        // 沒送＝沿用既有的指定人員列
        foreach ((ia_qualify_rules($db)[$kind] ?? []) as $r) {
            if ($r['rule_kind'] !== 'user') continue;
            $users[] = ['user_id' => $r['user_id'], 'dept_id' => $r['dept_id'], 'position_id' => $r['position_id'],
                        'start' => $r['start_date'], 'end' => $r['end_date'], 'note' => $r['note']];
        }
    }

    $db->prepare("DELETE FROM ia_qualified_person WHERE kind=?")->execute([$kind]);
    $ins = $db->prepare("INSERT INTO ia_qualified_person
                            (kind, rule_kind, user_id, dept_id, position_id, start_date, end_date, note,
                             sort_order, updated_at, updated_by)
                         VALUES (?,?,?,?,?,?,?,?,?,NOW(),?)");
    $i = 0;
    foreach (array_keys($keys) as $k) {
        list($dept, $pos) = ia_job_parse($k);
        $ins->execute([$kind, 'job', 0, $dept, $pos, null, null, null, ++$i * 10, $byName]);
    }
    foreach ($users as $u) {
        $ins->execute([$kind, 'user', $u['user_id'], $u['dept_id'], $u['position_id'],
                       $u['start'], $u['end'], ($u['note'] !== '' ? $u['note'] : null), ++$i * 10, $byName]);
    }
    return array_keys($dropped);
}

/**
 * 某個職務鍵解析成可存檔的欄位（存單據時用）。
 * 回 ['user_id','user_name','dept_id','dept_name','position_id','position_name'] 或 null。
 * $kind 有給就順便驗資格——前端擋一次、後端同規則再擋一次（鐵律8）。
 */
function ia_resolve_post(PDO $db, string $key, ?string $kind = null, string $asofDate = ''): ?array
{
    if (trim($key) === '') return null;
    $posts = ($kind !== null && isset(IA_QUALIFY_KINDS[$kind]))
           ? ia_qualified_posts($db, $kind, $asofDate)
           : (function () use ($db, $asofDate) {
                 $all = [];
                 try {
                     $all = ($asofDate !== '') ? eg_people_posts_asof($db, [], $asofDate) : eg_people_posts($db, []);
                 } catch (Throwable $e) {}
                 foreach ($all as &$p) $p['post_key3'] = ia_post_key((int)$p['id'], $p['dept_id'], $p['position_id']);
                 unset($p);
                 return $all;
             })();
    foreach ($posts as $p) {
        if ($p['post_key3'] !== trim($key)) continue;
        return ['user_id' => (int)$p['id'], 'user_name' => (string)$p['user_cname'],
                'dept_id' => $p['dept_id'], 'dept_name' => (string)$p['dept_name'],
                'position_id' => $p['position_id'], 'position_name' => (string)$p['position_name']];
    }
    return null;
}

/**
 * 確保某年度有稽核報告表（2026-09-18 使用者要求：開不符合通知單時順手把報告表建起來）。
 * 報告表的內容本來就是由該年度的 IA 單即時彙總的，所以這裡只要有一列殼就夠；
 * 已經有了就什麼都不做（不可以覆蓋使用者填的補充文字或送出紀錄）。
 * @return int report_id
 */
function ia_report_ensure(PDO $db, int $year, int $uid, string $uname): int
{
    if ($year < 2000 || $year > 2200) return 0;
    try {
        $st = $db->prepare("SELECT report_id FROM ia_report WHERE year=? AND COALESCE(is_deleted,0)=0");
        $st->execute([$year]);
        $rid = (int)($st->fetchColumn() ?: 0);
        if ($rid) return $rid;
        $db->prepare("INSERT INTO ia_report (year, status, created_by, created_at, updated_at)
                      VALUES (?, 'draft', ?, NOW(), NOW())")->execute([$year, $uid ?: null]);
        return (int)$db->lastInsertId();
    } catch (Throwable $e) { return 0; }
}

/* ============================ 稽核報告表：送出與通知（2026-09-17 使用者要求） ============================
 * 使用者拍板：稽核報告表**不要核准、也不要製表人**，改成一顆「送出」；
 * 送出後自動通知「管理員設定好的那些部門的那些職位」的人。
 */

/** 通知對象設定：[['dept_id'=>int,'position_id'=>int,'with_sub'=>0|1], ...] */
function ia_report_notify_rules(PDO $db): array
{
    $raw = (string)(ia_settings($db)['ia_report_notify'] ?? '');
    $arr = $raw === '' ? [] : json_decode($raw, true);
    if (!is_array($arr)) return [];
    $out = [];
    foreach ($arr as $r) {
        if (!is_array($r)) continue;
        $d = (int)($r['dept_id'] ?? 0); $p = (int)($r['position_id'] ?? 0);
        if (!$d && !$p) continue;                      // 兩個都空＝等於全公司，不允許（會變成全站廣播）
        $out[] = ['dept_id' => $d, 'position_id' => $p, 'with_sub' => !empty($r['with_sub']) ? 1 : 0];
    }
    return $out;
}

/** 存通知對象設定（唯一寫入點；兩個都空的列一律丟掉，避免誤設成全公司廣播） */
function ia_report_notify_save(PDO $db, array $rules, string $byName): int
{
    $clean = [];
    foreach ($rules as $r) {
        $d = (int)($r['dept_id'] ?? 0); $p = (int)($r['position_id'] ?? 0);
        if (!$d && !$p) continue;
        $key = $d . ':' . $p;
        $clean[$key] = ['dept_id' => $d, 'position_id' => $p, 'with_sub' => !empty($r['with_sub']) ? 1 : 0];
    }
    $clean = array_values($clean);
    ia_setting_save($db, 'ia_report_notify', json_encode($clean, JSON_UNESCAPED_UNICODE), $byName);
    return count($clean);
}

/**
 * 依設定解析出「這次要通知誰」。
 * 規則：每一條是「部門 × 職位」——
 *   ・部門與職位都有＝該部門裡掛這個職位的人
 *   ・只有部門＝該部門全部的人
 *   ・只有職位＝全公司掛這個職位的人
 *   ・with_sub=1 時部門連同**子部門**一起算（組織是樹狀的，只比單一 id 會漏掉底下的組）
 * 一律只通知**目前在職**的人（通知是「現在要請他看」，不是歷史簽章，所以不回推職務）。
 * @return array [user_id => ['name','dept_name','position_name']]
 */
function ia_report_notify_users(PDO $db, array $rules = null): array
{
    $rules = $rules === null ? ia_report_notify_rules($db) : $rules;
    if (!$rules) return [];
    // 子部門展開（含自己）
    $children = [];
    try {
        foreach ($db->query("SELECT id, parent_id FROM department")->fetchAll(PDO::FETCH_ASSOC) as $d) {
            $children[(int)$d['parent_id']][] = (int)$d['id'];
        }
    } catch (Throwable $e) {}
    $expand = function (int $id) use (&$expand, $children): array {
        $out = [$id];
        foreach ($children[$id] ?? [] as $c) $out = array_merge($out, $expand($c));
        return $out;
    };

    $out = [];
    foreach ($rules as $r) {
        $depts = $r['dept_id'] ? ($r['with_sub'] ? $expand((int)$r['dept_id']) : [(int)$r['dept_id']]) : [];
        $sql = "SELECT u.id, u.user_cname, d.name AS dept_name, p.name AS position_name
                  FROM user_department_position_map m
                  JOIN `user` u ON u.id = m.user_id
                  LEFT JOIN department d ON d.id = m.department_id
                  LEFT JOIN position p ON p.id = m.position_id
                 WHERE u.state = 1";
        $args = [];
        if ($depts) {
            $sql .= " AND m.department_id IN (" . implode(',', array_fill(0, count($depts), '?')) . ")";
            $args = array_merge($args, $depts);
        }
        if ($r['position_id']) { $sql .= " AND m.position_id = ?"; $args[] = (int)$r['position_id']; }
        try {
            $st = $db->prepare($sql); $st->execute($args);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
                $out[(int)$u['id']] = ['name' => (string)$u['user_cname'],
                                       'dept_name' => (string)($u['dept_name'] ?? ''),
                                       'position_name' => (string)($u['position_name'] ?? '')];
            }
        } catch (Throwable $e) {}
    }
    return $out;
}

/**
 * 送出稽核報告表：寫 status='submitted' 並發通知。
 * 業務日期與精確時間戳分開存（ai-rules/21）：`submit_date` 是表單上的日期，`submitted_at` 是按下去那一刻。
 * 沒有設定通知對象時**照樣送得出去**，只是回報 0 人——不要因為沒設定就擋住流程。
 */
function ia_report_submit(PDO $db, int $year, string $bizDate, int $uid, string $uname): array
{
    $st = $db->prepare("SELECT * FROM ia_report WHERE year=? AND COALESCE(is_deleted,0)=0");
    $st->execute([$year]);
    $rpt = $st->fetch(PDO::FETCH_ASSOC);
    if (!$rpt) throw new RuntimeException('請先按「儲存」建立這一年的稽核報告表');
    $d = preg_match('/^\d{4}-\d{2}-\d{2}$/', $bizDate) ? $bizDate : ia_today($db);

    $db->prepare("UPDATE ia_report SET status='submitted', submit_date=?, submitted_at=NOW(),
                      submitted_by=?, submitted_by_name=?, updated_at=NOW() WHERE report_id=?")
       ->execute([$d, $uid ?: null, $uname, (int)$rpt['report_id']]);

    $users = ia_report_notify_users($db);
    $sent  = [];
    if ($users) {
        $ncOpen = 0;
        try {
            $q = $db->prepare("SELECT COUNT(*) FROM ia_nc WHERE year=? AND COALESCE(is_deleted,0)=0 AND stage<>'closed'");
            $q->execute([$year]); $ncOpen = (int)$q->fetchColumn();
        } catch (Throwable $e) {}
        $title = $year . ' 年度內部稽核報告表已送出';
        $content = $year . " 年度的內部稽核報告表已由 " . $uname . " 送出（報告日期 " . eg_fmt_date($d) . "）。\n"
                 . ($ncOpen > 0 ? ('目前尚有 ' . $ncOpen . " 張不符合通知單未結案。\n") : "所有不符合通知單都已結案。\n")
                 . '請至「內部稽核 → 稽核報告表」查看本年度的缺點統計與缺點記錄。';
        try {
            $db->prepare("INSERT INTO live_event (eventdate, enddate, title, content, status, created_by, source,
                              show_status_to_others, ref_type, ref_id)
                          VALUES (CURDATE(), NULL, ?, ?, 0, ?, '內部稽核', 1, 'IA_REPORT', ?)")
               ->execute([$title, $content, $uid ?: null, (int)$rpt['report_id']]);
            $eid = (int)$db->lastInsertId();
            $ins = $db->prepare("INSERT INTO live_event_target (live_event_id, target_type, target_id, mode)
                                 VALUES (?, 'user', ?, 'read')");
            foreach (array_keys($users) as $to) { $ins->execute([$eid, $to]); $sent[] = $to; }
            if (function_exists('ia_nc_push')) ia_nc_push($db, $eid, $title, $content);
        } catch (Throwable $e) { /* 通知失敗不影響「已送出」這件事，畫面會顯示通知 0 人 */ }
    }
    return ['submit_date' => $d, 'notified' => count($sent),
            'users' => array_values(array_map(function ($u) { return $u['name']; }, $users))];
}

/**
 * 每個年度的內稽完成狀態（2026-09-17 使用者要求：年度選單要一眼看出哪一年做完了）。
 *
 * 三種狀態（使用者定調）：
 *   none  ＝這一年完全沒有任何內稽資料　→ 畫面不顯示任何圖示
 *   doing ＝有建立但還沒完成　　　　　　→ 進行中圖示
 *   done  ＝有內稽資料**而且完整產出報告**→ 打勾圖示
 *
 * 「完整產出報告」的判定（寫在這裡一處，畫面只負責顯示）：
 *   ①這一年有稽核報告表（ia_report）
 *   ②而且**每一張都已核准**（有一張還在草稿／送審中就還不算做完）
 *   ③而且**沒有未結案的不符合通知單**（IA 單開著就代表這一年的稽核還沒收尾）
 * 三個條件缺哪一個，`why` 會講明白，畫面直接把它當提示文字顯示——
 * 不然使用者只會看到一個沒打勾的圖示，卻不知道還差什麼。
 *
 * @return array [year => ['state','plan','cases','cases_done','checks','reports','reports_approved','nc_open','why']]
 */
function ia_year_status(PDO $db): array
{
    $out = [];
    $touch = function (int $y) use (&$out) {
        if (!isset($out[$y])) $out[$y] = ['state' => 'none', 'plan' => 0, 'cases' => 0, 'cases_done' => 0,
                                          'checks' => 0, 'reports' => 0, 'reports_approved' => 0, 'nc_open' => 0, 'why' => []];
        return $y;
    };
    $q = function (string $sql) use ($db) {
        try { return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { return []; }
    };

    // **一定要濾掉已刪除的**（2026-09-18 使用者回報：2026／2027 的計畫表早就刪了，
    // 年度旁卻還顯示「進行中」——其他四個查詢都有濾，只有這一句漏掉）
    foreach ($q("SELECT year, COUNT(*) n FROM ia_plan WHERE COALESCE(is_deleted,0)=0 GROUP BY year") as $r) {
        $out[$touch((int)$r['year'])]['plan'] = (int)$r['n'];
    }
    foreach ($q("SELECT year, COUNT(*) n, SUM(status IN ('executed','closed')) d
                   FROM ia_case WHERE COALESCE(is_deleted,0)=0 GROUP BY year") as $r) {
        $y = $touch((int)$r['year']);
        $out[$y]['cases'] = (int)$r['n']; $out[$y]['cases_done'] = (int)$r['d'];
    }
    foreach ($q("SELECT year, COUNT(*) n FROM ia_check WHERE COALESCE(is_deleted,0)=0 GROUP BY year") as $r) {
        $out[$touch((int)$r['year'])]['checks'] = (int)$r['n'];
    }
    foreach ($q("SELECT year, COUNT(*) n, SUM(status IN ('submitted','approved')) a
                   FROM ia_report WHERE COALESCE(is_deleted,0)=0 GROUP BY year") as $r) {
        $y = $touch((int)$r['year']);
        $out[$y]['reports'] = (int)$r['n']; $out[$y]['reports_approved'] = (int)$r['a'];
    }
    foreach ($q("SELECT year, COUNT(*) n FROM ia_nc
                  WHERE COALESCE(is_deleted,0)=0 AND stage <> 'closed' GROUP BY year") as $r) {
        $out[$touch((int)$r['year'])]['nc_open'] = (int)$r['n'];
    }

    foreach ($out as $y => &$s) {
        /* 一年的內稽是**從年度計畫表開始**的，所以「進行中」的前提是這一年有年度計畫表
           （2026-09-18 使用者定調：「有計畫表，但還沒有稽核報告表才顯示進行中」）。
           沒有計畫表就算有零星資料也不標成進行中——那多半是補舊資料補到一半，
           標成進行中會讓人以為這一年的稽核真的在跑。**但不可以安靜地什麼都不說**：
           `why` 會寫「還沒有年度計畫表」，年度旁的說明文字照樣顯示得出來。 */
        $hasAny = ($s['plan'] || $s['cases'] || $s['checks'] || $s['reports'] || $s['nc_open']);
        if (!$hasAny) { $s['state'] = 'none'; continue; }

        /* 2026 年起流程是「通知單→事前會議→查檢表→不符合通知單→結束會議→報告表」（見 ia_flow_gate）。
           還沒有任何稽核通知單＝這一年的稽核**還沒開始**：就算已經有年度計畫表、
           或零星的查檢表草稿（通知單之前建的不算進度），也不可標「進行中」、更不可只寫「還差 1 項」。 */
        if ($y >= IA_ROUND_START_YEAR && $s['cases'] === 0) {
            $s['state'] = 'none';
            $s['why']   = [$s['plan']
                ? '已有年度計畫表，但還沒開始執行稽核（還沒有稽核通知單；查檢表、不符合通知單、報告表都要等通知單與事前會議完成後才會開放）'
                : '還沒有年度計畫表'];
            continue;
        }
        $why = [];
        if ($y >= IA_ROUND_START_YEAR) {
            if ($s['cases_done'] < $s['cases'])           $why[] = '還有 ' . ($s['cases'] - $s['cases_done']) . ' 張稽核通知單尚未執行完成';
            if ($s['checks'] === 0)                       $why[] = '還沒有查檢表';
        }
        // 報告表 2026-09-17 起走「送出」不走核准（使用者拍板不要核准也不要製表人），
        // 舊資料若還是 approved 也一律算數，不然以前核准過的年度會突然變回進行中。
        if ($s['reports'] === 0)                          $why[] = '還沒有稽核報告表';
        elseif ($s['reports_approved'] < $s['reports'])   $why[] = '稽核報告表還沒送出（' . $s['reports_approved'] . '／' . $s['reports'] . ' 張已送出）';
        if ($s['nc_open'] > 0)                            $why[] = '還有 ' . $s['nc_open'] . ' 張不符合通知單未結案';

        if ($s['plan'] === 0) {
            // 沒有年度計畫表：不算進行中，也不會是已完成（這一年根本還沒正式排稽核）
            $s['state'] = 'none';
            $s['why']   = array_merge(['還沒有年度計畫表（有其他內稽資料，但年度計畫表才是這一年的起點）'], $why);
            continue;
        }
        $s['state'] = $why ? 'doing' : 'done';
        $s['why']   = $why;
    }
    unset($s);
    ksort($out);
    return $out;
}

/** 年度下拉的選項：已有資料的年度 ＋ 近十年到明年（管理員要補舊年度資料，選單裡就得選得到） */
function ia_year_options(PDO $db): array
{
    /* 2026-09-17 使用者要求：**舊年度不要列出沒有資料的**。
       原本一律往前補十年，選單裡永遠有一整排空年度，看起來像有做過其實什麼都沒有。
       現在＝「有資料的年度」＋「今年、明年」（明年是給排未來稽核計畫用的）
             ＋「管理員自己登記要補的舊年度」（設定鍵 ia_extra_years）。 */
    $years = [];
    try {
        $years = array_map('intval', $db->query(
            "SELECT DISTINCT year FROM (
                SELECT year FROM ia_plan  WHERE COALESCE(is_deleted,0)=0
                UNION SELECT year FROM ia_case WHERE COALESCE(is_deleted,0)=0
                UNION SELECT year FROM ia_nc   WHERE COALESCE(is_deleted,0)=0
                UNION SELECT year FROM ia_check WHERE COALESCE(is_deleted,0)=0
                UNION SELECT year FROM ia_report) x")->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {}
    $cy = (int)substr(ia_today($db), 0, 4);
    $years[] = $cy; $years[] = $cy + 1;
    foreach (ia_extra_years($db) as $y) $years[] = $y;
    $years = array_values(array_unique(array_filter($years)));
    rsort($years);
    return $years;
}

/** 管理員登記「要補資料的舊年度」（本身沒有資料，但要先在選單裡看得到才建得了） */
function ia_extra_years(PDO $db): array
{
    $raw = (string)(ia_settings($db)['ia_extra_years'] ?? '');
    $arr = $raw === '' ? [] : json_decode($raw, true);
    if (!is_array($arr)) return [];
    $out = [];
    foreach ($arr as $y) { $y = (int)$y; if ($y >= 2000 && $y <= 2200) $out[] = $y; }
    return array_values(array_unique($out));
}

/**
 * 新增一個要補的舊年度（管理員限定，呼叫端自行驗權限）。
 * 已經有資料的年度本來就在選單裡，不必也不會重複登記。
 */
function ia_extra_year_add(PDO $db, int $year, string $byName): array
{
    $cy = (int)substr(ia_today($db), 0, 4);
    if ($year < 2000 || $year > $cy + 1) throw new RuntimeException('年度不正確（只能補 2000 年到明年之間）');
    $cur = ia_extra_years($db);
    if (in_array($year, $cur, true)) return ['added' => false, 'years' => $cur];
    $cur[] = $year; sort($cur);
    ia_setting_save($db, 'ia_extra_years', json_encode(array_values($cur)), $byName);
    return ['added' => true, 'years' => $cur];
}

/** 移除登記的舊年度；**該年度已經有資料時不移除**（移掉會變成有資料卻選不到） */
function ia_extra_year_del(PDO $db, int $year, string $byName): array
{
    $cur = array_values(array_filter(ia_extra_years($db), function ($y) use ($year) { return (int)$y !== $year; }));
    ia_setting_save($db, 'ia_extra_years', json_encode($cur), $byName);
    return ['years' => $cur];
}

/**
 * 幫人員清單補上「這個人所有的職務」。
 * 一個人可能跨部門兼任（例：品管部課長 兼 品管組組長），只顯示主職會看不出來，
 * 使用者要求要全部列出來。走共用的 eg_people_posts()（一個職務一列），不自己拼 SQL。
 * 回傳每人多一個 posts 陣列與 posts_text（「品管部 課長／品管組 組長」）。
 */
function ia_annotate_posts(PDO $db, array $people, string $asofDate = ''): array
{
    if (!$people) return $people;
    $byUser = [];
    try {
        foreach (($asofDate !== '' ? eg_people_posts_asof($db, [], $asofDate) : eg_people_posts($db, [])) as $p) {
            $byUser[(int)$p['id']][] = [
                'dept_id'       => $p['dept_id'],
                'dept_name'     => $p['dept_name'],
                'dept_sort'     => (int)($p['dept_sort'] ?? 999),
                'position_id'   => $p['position_id'],
                'position_name' => $p['position_name'],
                'position_sort' => (int)($p['position_sort'] ?? 999),
                'is_main'       => (int)$p['is_main'],
            ];
        }
    } catch (Throwable $e) {}
    foreach ($people as &$u) {
        $ps = $byUser[(int)$u['id']] ?? [];
        $u['posts'] = $ps;
        $u['posts_text'] = implode('／', array_map(function ($x) {
            return trim($x['dept_name'] . ' ' . $x['position_name']) . ($x['is_main'] ? '' : '(兼)');
        }, $ps));
    }
    unset($u);
    return $people;
}

/* ================= 受稽單位的稽核員／陪檢員（可多位，2026-08-27） =================
 * 使用者要求：一個受稽單位的稽核員與陪檢員都可能不只一位（2024 紙本就有兩位稽核員）。
 * 人員的唯一來源是 ia_case_dept_person；ia_case_dept 上的
 * auditor_id/auditor_name/escort_id/escort_name 只是顯示用快取
 * （name＝全部姓名以「、」串接、id/dept/position＝第一位），只由 ia_cd_people_set() 寫。
 * 讀取一律走 ia_cd_people_map()，它對「還沒搬過的舊資料」會即時由快取欄位回推，
 * 所以就算 migration 還沒跑，畫面與列印也不會空白。
 */

/** 一列最多幾位（前端擋一次、後端同規則再擋一次＝鐵律8） */
const IA_CD_PERSON_MAX = 10;

/** 名單→顯示字串（列印、清單、搜尋快取都用這個，不要各處自己 implode） */
function ia_cd_names(array $people): string
{
    $ns = [];
    foreach ($people as $p) {
        $n = trim((string)($p['user_name'] ?? ''));
        if ($n !== '') $ns[] = $n;
    }
    return implode('、', $ns);
}

/**
 * 寫入某個受稽單位列的某一種人員名單（唯一寫入點）。
 * $people 每筆：['user_id','user_name','dept_id','position_id']
 */
function ia_cd_people_set(PDO $db, int $cdId, int $caseId, string $kind, array $people): void
{
    if (!in_array($kind, ['auditor', 'escort'], true)) return;
    $db->prepare("DELETE FROM ia_case_dept_person WHERE cd_id=? AND kind=?")->execute([$cdId, $kind]);
    $ins = $db->prepare("INSERT INTO ia_case_dept_person
                            (cd_id, case_id, kind, sort_order, user_id, user_name, dept_id, position_id)
                         VALUES (?,?,?,?,?,?,?,?)");
    $i = 0; $kept = [];
    foreach ($people as $p) {
        $uid  = (int)($p['user_id'] ?? 0) ?: null;
        $name = mb_substr(trim((string)($p['user_name'] ?? '')), 0, 60);
        if (!$uid && $name === '') continue;
        $ins->execute([$cdId, $caseId, $kind, ++$i * 10, $uid, $name ?: null,
                       ($p['dept_id'] ?? null) ?: null, ($p['position_id'] ?? null) ?: null]);
        $kept[] = ['user_id' => $uid, 'user_name' => $name,
                   'dept_id' => $p['dept_id'] ?? null, 'position_id' => $p['position_id'] ?? null];
    }
    // 顯示用快取（第一位的 id／部門／職稱＋全部姓名）
    $f = $kept[0] ?? [];
    $db->prepare("UPDATE ia_case_dept SET {$kind}_id=?, {$kind}_name=?, {$kind}_dept_id=?, {$kind}_position_id=?
                   WHERE cd_id=?")
       ->execute([($f['user_id'] ?? null) ?: null, ia_cd_names($kept) ?: null,
                  ($f['dept_id'] ?? null) ?: null, ($f['position_id'] ?? null) ?: null, $cdId]);
}

/**
 * 讀取受稽單位列的人員。回 cd_id => ['auditor'=>[...], 'escort'=>[...]]，
 * 每筆含 user_id/user_name/dept_id/position_id/post_key3。
 * $cdRows 給得出來時（case_get 已經撈過 ia_case_dept）就順便當舊資料的回退來源。
 */
function ia_cd_people_map(PDO $db, array $cdIds, array $cdRows = []): array
{
    $out = [];
    foreach ($cdIds as $id) $out[(int)$id] = ['auditor' => [], 'escort' => []];
    if (!$out) return $out;
    // 部門／職稱名稱一併帶出來——列印要印「部門 姓名」，不要讓每個呼叫端各查一次
    static $deptName = null, $posName = null;
    if ($deptName === null) {
        $deptName = []; $posName = [];
        try { foreach ($db->query("SELECT id, name FROM department")->fetchAll(PDO::FETCH_ASSOC) as $d)
                  $deptName[(int)$d['id']] = (string)$d['name']; } catch (Throwable $e) {}
        try { foreach ($db->query("SELECT id, name FROM position")->fetchAll(PDO::FETCH_ASSOC) as $d)
                  $posName[(int)$d['id']] = (string)$d['name']; } catch (Throwable $e) {}
    }
    $nm = function ($map, $id) { return $id ? ($map[(int)$id] ?? '') : ''; };
    $in = implode(',', array_fill(0, count($out), '?'));
    try {
        $st = $db->prepare("SELECT * FROM ia_case_dept_person WHERE cd_id IN ($in)
                            ORDER BY kind, sort_order, cdp_id");
        $st->execute(array_keys($out));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = (string)$r['kind'];
            if (!isset($out[(int)$r['cd_id']][$k])) continue;
            $out[(int)$r['cd_id']][$k][] = [
                'user_id'     => (int)$r['user_id'],
                'user_name'   => (string)($r['user_name'] ?? ''),
                'dept_id'     => $r['dept_id'] !== null ? (int)$r['dept_id'] : null,
                'position_id' => $r['position_id'] !== null ? (int)$r['position_id'] : null,
                'dept_name'     => $nm($deptName, $r['dept_id']),
                'position_name' => $nm($posName, $r['position_id']),
                'post_key3'   => ia_post_key((int)$r['user_id'], $r['dept_id'], $r['position_id']),
            ];
        }
    } catch (Throwable $e) {}

    // 還沒搬過的舊資料：由 ia_case_dept 的快取欄位即時回推一位，畫面不會空白
    $need = [];
    foreach ($out as $cd => $v) { if (!$v['auditor'] || !$v['escort']) $need[] = $cd; }
    if ($need) {
        $legacy = [];
        foreach ($cdRows as $r) { if (isset($r['cd_id'])) $legacy[(int)$r['cd_id']] = $r; }
        $miss = array_values(array_filter($need, function ($c) use ($legacy) { return !isset($legacy[$c]); }));
        if ($miss) {
            try {
                $in2 = implode(',', array_fill(0, count($miss), '?'));
                $st = $db->prepare("SELECT * FROM ia_case_dept WHERE cd_id IN ($in2)");
                $st->execute($miss);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $legacy[(int)$r['cd_id']] = $r;
            } catch (Throwable $e) {}
        }
        foreach ($need as $cd) {
            $r = $legacy[$cd] ?? null;
            if (!$r) continue;
            foreach (['auditor', 'escort'] as $k) {
                if ($out[$cd][$k]) continue;
                $uid = (int)($r[$k . '_id'] ?? 0);
                $nm  = trim((string)($r[$k . '_name'] ?? ''));
                if (!$uid && $nm === '') continue;
                $out[$cd][$k][] = [
                    'user_id'     => $uid,
                    'user_name'   => $nm,
                    'dept_id'     => ($r[$k . '_dept_id'] ?? null) !== null ? (int)$r[$k . '_dept_id'] : null,
                    'position_id' => ($r[$k . '_position_id'] ?? null) !== null ? (int)$r[$k . '_position_id'] : null,
                    'dept_name'     => $nm($deptName, $r[$k . '_dept_id'] ?? null),
                    'position_name' => $nm($posName, $r[$k . '_position_id'] ?? null),
                    'post_key3'   => ia_post_key($uid, $r[$k . '_dept_id'] ?? null, $r[$k . '_position_id'] ?? null),
                ];
            }
        }
    }
    return $out;
}

/**
 * 某個稽核案件的稽核員（或陪檢員）有哪些人——IA 單的權限判定要用。
 * $deptId 有給就只看該受稽單位那幾列（受稽單位群組會歸戶到代表部門）。
 * 舊資料只有 ia_case_dept 的單一欄位，這裡一併 UNION 進來。
 */
function ia_case_person_ids(PDO $db, int $caseId, string $kind = 'auditor', ?int $deptId = null): array
{
    if (!$caseId || !in_array($kind, ['auditor', 'escort'], true)) return [];
    $ids = [];
    $w = 'cd.case_id=?'; $p = [$caseId];
    if ($deptId) { $w .= ' AND cd.dept_id=?'; $p[] = $deptId; }
    try {
        $st = $db->prepare("SELECT DISTINCT pr.user_id FROM ia_case_dept_person pr
                            JOIN ia_case_dept cd ON cd.cd_id=pr.cd_id
                            WHERE pr.kind=? AND pr.user_id IS NOT NULL AND $w");
        $st->execute(array_merge([$kind], $p));
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $x) $ids[(int)$x] = 1;
    } catch (Throwable $e) {}
    try {
        $st = $db->prepare("SELECT DISTINCT cd.{$kind}_id FROM ia_case_dept cd
                            WHERE cd.{$kind}_id IS NOT NULL AND $w");
        $st->execute($p);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $x) $ids[(int)$x] = 1;
    } catch (Throwable $e) {}
    unset($ids[0]);
    return array_map('intval', array_keys($ids));
}

/* ============================ 稽核小組（年度） ============================
 * 使用者要求（2026-09-16）：建稽核通知單前先組好這一年的稽核小組，可從其他年度複製；
 * 自動建立會議紀錄時**與會人員＝小組成員、主席固定為稽核組長**。
 */

const IA_TEAM_ROLES = ['leader' => '稽核組長', 'auditor' => '稽核員', 'escort' => '陪檢員'];

/**
 * 該年度小組的**基準日**——候選人員、在職與否、部門職稱一律以這一天為準。
 * 使用者可以自己指定（ia_team.base_date）；沒指定時才用系統推算值：
 * 過去年度＝該年 12/31（那一年的組織狀態），當年度以後＝今天。
 * @param bool $explicitOnly true＝只回使用者設定值（沒設回空字串），給設定畫面判斷「是不是預設值」用
 */
function ia_team_base_date(PDO $db, int $year, bool $explicitOnly = false): string
{
    $set = '';
    try {
        $st = $db->prepare("SELECT base_date FROM ia_team WHERE year=?");
        $st->execute([$year]);
        $v = (string)($st->fetchColumn() ?: '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) $set = $v;
    } catch (Throwable $e) {}
    if ($explicitOnly) return $set;
    if ($set !== '') return $set;
    $today = ia_today($db);
    $cy = (int)substr($today, 0, 4);
    if ($year <= 0 || $year >= $cy) return $today;
    return $year . '-12-31';
}

/** 寫入該年度的基準日（空字串＝清掉，回到系統推算值） */
function ia_team_set_base_date(PDO $db, int $year, string $date, string $byName): void
{
    if ($year < 2000 || $year > 2200) throw new RuntimeException('年度不正確');
    $d = trim($date);
    if ($d !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) throw new RuntimeException('基準日格式不正確');
    $db->prepare("INSERT INTO ia_team (year, base_date, updated_at, updated_by) VALUES (?,?,NOW(),?)
                  ON DUPLICATE KEY UPDATE base_date=VALUES(base_date), updated_at=NOW(), updated_by=VALUES(updated_by)")
       ->execute([$year, ($d !== '' ? $d : null), $byName]);
}

/** 相容名稱：該年度小組的基準日（舊呼叫端沿用） */
function ia_team_asof(PDO $db, int $year): string
{
    return ia_team_base_date($db, $year);
}

/**
 * 某年度的稽核小組。每列：tm_id/role/role_label/user_id/user_name/dept_id/dept_name/
 *                        position_id/position_name/post_key3/note
 * 部門與職稱名稱一律**依該年度回推**（ai-rules/22），不是印現在的。
 */
function ia_team_get(PDO $db, int $year, string $asofOverride = ''): array
{
    $rows = [];
    try {
        $st = $db->prepare("SELECT * FROM ia_team_member WHERE year=? ORDER BY sort_order, tm_id");
        $st->execute([$year]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
    if (!$rows) return [];

    // 設定畫面改基準日時會帶 $asofOverride 進來「試算」，還沒存也看得到結果
    $asof = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $asofOverride)) ? $asofOverride : ia_team_base_date($db, $year);
    $postByKey = $nameById = [];
    try {
        foreach (eg_people_posts_asof($db, [], $asof) as $p) {
            $postByKey[ia_post_key((int)$p['id'], $p['dept_id'], $p['position_id'])] = $p;
            $nameById[(int)$p['id']] = (string)$p['user_cname'];
        }
    } catch (Throwable $e) {}
    $deptN = $posN = [];
    try {
        foreach ($db->query("SELECT id, name FROM department")->fetchAll(PDO::FETCH_ASSOC) as $d) $deptN[(int)$d['id']] = (string)$d['name'];
        foreach ($db->query("SELECT id, name FROM position")->fetchAll(PDO::FETCH_ASSOC)   as $p) $posN[(int)$p['id']]  = (string)$p['name'];
    } catch (Throwable $e) {}

    $out = [];
    foreach ($rows as $r) {
        $key = ia_post_key((int)$r['user_id'], (int)$r['dept_id'], (int)$r['position_id']);
        $hit = $postByKey[$key] ?? null;
        $out[] = [
            'tm_id'         => (int)$r['tm_id'],
            'role'          => (string)$r['role'],
            'role_label'    => IA_TEAM_ROLES[$r['role']] ?? (string)$r['role'],
            'user_id'       => (int)$r['user_id'],
            'user_name'     => $nameById[(int)$r['user_id']] ?? (string)($r['user_name'] ?? ''),
            'dept_id'       => (int)$r['dept_id'] ?: null,
            'dept_name'     => $hit ? (string)$hit['dept_name'] : ($deptN[(int)$r['dept_id']] ?? ''),
            'position_id'   => (int)$r['position_id'] ?: null,
            'position_name' => $hit ? (string)$hit['position_name'] : ($posN[(int)$r['position_id']] ?? ''),
            'post_key3'     => $key,
            // 主職／兼任要看得出來（名單上同一個人可能在兩個部門各一列）
            'is_main'       => $hit ? (int)($hit['is_main'] ?? 1) : 1,
            'note'          => (string)($r['note'] ?? ''),
            // 當年度已經不在職／職務已異動的成員要標出來，否則使用者看不出為什麼會議帶不到人
            'missing'       => $hit ? 0 : 1,
        ];
    }
    return $out;
}

/* ============================ 會議紀錄的出席人員（唯一實作） ============================
 * 建立會議與「依目前小組重新帶入」共用同一份規則（鐵律4：兩個寫入點規則必定走鐘）。
 */

/** 會議主席＝稽核組長：這張單指定的優先，其次該年度小組裡 role=leader，再沒有才退回操作者 */
function ia_meeting_chair(PDO $db, array $c, array $team, int $fallbackUid, string $fallbackName): array
{
    $teamLead = null;
    foreach ($team as $m) if (($m['role'] ?? '') === 'leader') { $teamLead = $m; break; }
    $chairId = (int)($c['leader_id'] ?? 0) ?: (int)($teamLead['user_id'] ?? 0) ?: $fallbackUid;
    $chairName = '';
    try {
        $q = $db->prepare("SELECT user_cname FROM `user` WHERE id=?");
        $q->execute([$chairId]);
        $chairName = (string)($q->fetchColumn() ?: '');
    } catch (Throwable $e) {}
    if ($chairName === '') $chairName = $fallbackName;
    // 主席「以哪個職務」出席：這張單存的職務優先（圖章與名單的部門職稱才對得起來）
    $chairPost = null;
    if ((int)($c['leader_id'] ?? 0) === $chairId && (int)($c['leader_dept_id'] ?? 0)) {
        $chairPost = ['dept_id' => (int)$c['leader_dept_id'], 'position_id' => (int)$c['leader_position_id']];
    } elseif ($teamLead && (int)$teamLead['user_id'] === $chairId) {
        $chairPost = ['dept_id' => (int)$teamLead['dept_id'], 'position_id' => (int)$teamLead['position_id']];
    }
    return ['id' => $chairId, 'name' => $chairName, 'post' => $chairPost];
}

/**
 * 整批寫入某筆會議紀錄的出席人員（建立會議／重新帶入小組成員共用）。
 *
 * 名單來源：①該年度稽核小組 ②小組還沒建立時退回這張單各受稽單位的稽核員與陪檢員
 *           （否則小組沒建就變成一場沒有人的會議，比帶錯人更難用）。
 *
 * **一人一列、多職務併列**（2026-09-17 使用者拍板）：小組是「一筆職務一列」，同一個人可能掛兩個職務，
 * 但會議出席名單一人只會有一列；第一個職務寫進 dept_name/position_name（**圖章只吃這一組**），
 * 其餘寫進 alt_posts（純顯示用 JSON），名單與簽到表逐行對齊列出。
 *
 * 職務一律依**會議日期**判定（ai-rules/22）：名單上登記的職務當天還不成立，就印他當時真正的身分，
 * 並把換掉的（shifted）與當天還沒兼任因此沒列出的（dropped）都回報給呼叫端，不可以安靜換掉。
 *
 * 已簽到的人保留 signed／signed_at（重新帶入時不可把人家的簽到洗掉）。
 *
 * @return array ['count','from_team','shifted','dropped','removed']
 */
function ia_meeting_attendees_apply(PDO $db, int $mid, int $cid, array $team, array $chair, string $mdate): array
{
    $seen = []; $att = [];
    // 同一個人第二次被 push ＝ 他的另一個職務，併進同一列而不是另開一列
    $push = function ($id, $name, $dept = 0, $pos = 0) use (&$seen, &$att) {
        $id = (int)$id; $dept = (int)$dept; $pos = (int)$pos;
        if (!$id) return;
        if (!isset($seen[$id])) {
            $seen[$id] = count($att);
            $att[] = ['id' => $id, 'name' => (string)$name, 'posts' => []];
        }
        if (!$dept && !$pos) return;                      // 沒指定職務的那一次不占一個職務位
        $i = $seen[$id];
        foreach ($att[$i]['posts'] as $p) if ($p['dept_id'] === $dept && $p['position_id'] === $pos) return;
        $att[$i]['posts'][] = ['dept_id' => $dept, 'position_id' => $pos];
    };

    $push((int)$chair['id'], (string)$chair['name'],
          (int)($chair['post']['dept_id'] ?? 0), (int)($chair['post']['position_id'] ?? 0));
    $fromTeam = false;
    if ($team) {
        $fromTeam = true;
        foreach ($team as $m) $push($m['user_id'], $m['user_name'], (int)$m['dept_id'], (int)$m['position_id']);
    } else {
        $q = $db->prepare("SELECT * FROM ia_case_dept WHERE case_id=? ORDER BY sort_order");
        $q->execute([$cid]);
        $cdRows = $q->fetchAll(PDO::FETCH_ASSOC);
        $pmap = ia_cd_people_map($db, array_map(function ($r) { return (int)$r['cd_id']; }, $cdRows), $cdRows);
        foreach ($cdRows as $r) {
            $pp = $pmap[(int)$r['cd_id']] ?? ['auditor' => [], 'escort' => []];
            foreach (array_merge($pp['auditor'], $pp['escort']) as $x) {
                $push($x['user_id'], $x['user_name'], (int)($x['dept_id'] ?? 0), (int)($x['position_id'] ?? 0));
            }
        }
    }

    // 會議日期當天真正成立的職務（名稱一律用 id 回查現名，不用異動快照裡凍結的舊名）
    $postByKey = $nameById = [];
    foreach (eg_people_posts_asof($db, [], $mdate) as $p) {
        $postByKey[ia_post_key((int)$p['id'], $p['dept_id'], $p['position_id'])] = $p;
        $nameById[(int)$p['id']] = (string)$p['user_cname'];
    }

    // 已簽到的狀態要保留（重新帶入時不可洗掉別人的簽到）
    $old = [];
    $oq = $db->prepare("SELECT user_id, signed, signed_at FROM meeting_attendee WHERE meeting_id=?");
    $oq->execute([$mid]);
    foreach ($oq->fetchAll(PDO::FETCH_ASSOC) as $o) $old[(int)$o['user_id']] = $o;

    $shifted = $dropped = []; $keepUids = [];
    $db->prepare("DELETE FROM meeting_attendee WHERE meeting_id=?")->execute([$mid]);
    $ins = $db->prepare("INSERT INTO meeting_attendee (meeting_id, user_id, user_name, dept_name, position_name,
                             alt_posts, is_chair, signed, signed_at) VALUES (?,?,?,?,?,?,?,?,?)");
    foreach ($att as $a) {
        $nm = $nameById[$a['id']] ?? $a['name'];
        $ok = [];                                          // 當天真的成立的職務（依名單順序）
        foreach ($a['posts'] as $p) {
            $key   = ia_post_key($a['id'], $p['dept_id'], $p['position_id']);
            $label = ['d' => ia_dept_name_now($db, $p['dept_id']), 'p' => ia_position_name_now($db, $p['position_id'])];
            if (isset($postByKey[$key])) $ok[] = $label;
            else $dropped[] = ['name' => $nm, 'post' => trim($label['d'] . ' ' . $label['p'])];
        }
        if ($ok) {
            $dept = $ok[0]['d']; $pos = $ok[0]['p'];
            $alt  = array_slice($ok, 1, 4);
        } else {
            // 名單上的職務當天都不成立 → 印他當時真正的身分，並主動回報（使用者要求）
            $idt  = ia_identity_asof($db, $a['id'], $mdate);
            $dept = $idt['dept']; $pos = $idt['position']; $alt = [];
            if ($a['posts']) {
                $first = $a['posts'][0];
                $want  = trim(ia_dept_name_now($db, $first['dept_id']) . ' ' . ia_position_name_now($db, $first['position_id']));
                $got   = trim($dept . ' ' . $pos);
                if ($want !== '' && $want !== $got) {
                    $shifted[] = ['name' => $nm, 'listed' => $want, 'actual' => ($got !== '' ? $got : '（當時查不到職務）')];
                    // 第一個職務已經用 shifted 講明了，不要在 dropped 再講一次同一件事
                    foreach ($dropped as $k => $d) if ($d['name'] === $nm && $d['post'] === $want) { unset($dropped[$k]); break; }
                }
            }
        }
        $o = $old[$a['id']] ?? null;
        $altJson = $alt ? json_encode($alt, JSON_UNESCAPED_UNICODE) : null;
        if ($altJson !== null && mb_strlen($altJson) > 250) $altJson = null;
        $ins->execute([$mid, $a['id'], $nm, $dept ?: null, $pos ?: null, $altJson,
                       $a['id'] === (int)$chair['id'] ? 1 : 0,
                       $o ? (int)$o['signed'] : 0, $o ? $o['signed_at'] : null]);
        $keepUids[$a['id']] = 1;
    }
    // 重新帶入時被移出名單、但**已經簽到過**的人要講出來（他的簽到紀錄會跟著不見）
    $removed = [];
    foreach ($old as $uidOld => $o) {
        if (!isset($keepUids[$uidOld]) && (int)$o['signed'] === 1) {
            $q = $db->prepare("SELECT user_cname FROM `user` WHERE id=?"); $q->execute([$uidOld]);
            $removed[] = (string)($q->fetchColumn() ?: ('#' . $uidOld));
        }
    }
    return ['count' => count($att), 'from_team' => $fromTeam,
            'shifted' => array_values($shifted), 'dropped' => array_values($dropped), 'removed' => $removed];
}

/** 已經建過小組的年度（複製來源下拉用） */
function ia_team_years(PDO $db): array
{
    try {
        return array_map('intval', $db->query("SELECT DISTINCT year FROM ia_team_member ORDER BY year DESC")
                                      ->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) { return []; }
}

/**
 * 整批覆寫某年度的小組成員（唯一寫入點）。
 * $members 每筆：['post_key3'|'user_id'+'dept_id'+'position_id', 'role', 'note']
 * 規則：①稽核組長最多一位（會議主席固定用他）②同一個人在同一年度只算一列
 *       ③職務不存在／人員不存在一律擋下（鐵律8）
 */
function ia_team_save(PDO $db, int $year, array $members, string $byName, string $asofOverride = ''): int
{
    if ($year < 2000 || $year > 2200) throw new RuntimeException('年度不正確');
    $asof = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $asofOverride)) ? $asofOverride : ia_team_base_date($db, $year);
    $valid = [];
    try {
        foreach (eg_people_posts_asof($db, [], $asof) as $p) {
            $valid[ia_post_key((int)$p['id'], $p['dept_id'], $p['position_id'])] = $p;
        }
        // 補上現況的職務：小組常常是「今年新接任的人」，用年底回推會漏掉剛異動的
        foreach (eg_people_posts($db, []) as $p) {
            $valid[ia_post_key((int)$p['id'], $p['dept_id'], $p['position_id'])] = $p;
        }
    } catch (Throwable $e) {}
    if (!$valid) throw new RuntimeException('目前查不到人員職務資料，為避免誤刪小組名單已停止儲存');

    $clean = []; $seenUser = []; $leaders = 0;
    foreach ($members as $m) {
        if (!is_array($m)) continue;
        $key = trim((string)($m['post_key3'] ?? ''));
        if ($key === '') {
            $key = ia_post_key((int)($m['user_id'] ?? 0), (int)($m['dept_id'] ?? 0), (int)($m['position_id'] ?? 0));
        }
        list($u, $d, $p) = ia_post_parse($key);
        if (!$u) continue;
        if (!isset($valid[$key])) throw new RuntimeException('小組成員的職務不存在（可能已異動），請重新挑選：' . $key);
        /* 去重的單位是「職務」不是「人」（2026-09-16 使用者回報修正）。
           同一個人**本來就會用不同職務各掛一筆**：何沐桐主職技術課工程師、兼生管組組長，
           資格名單把「技術課 工程師」單獨指定成陪檢員（他負責技術課的資料），
           那就是兩個不同的身分、兩筆。原本按 user_id 去重＝他只要先以組長身分進了小組，
           技術課工程師那一筆就再也加不進來，而且畫面上連選項都看不到。
           會議紀錄那邊本來就會依 user_id 再去重一次，所以不會變成同一個人出席兩次。 */
        $role = (string)($m['role'] ?? 'auditor');
        if (!isset(IA_TEAM_ROLES[$role])) $role = 'auditor';
        // 同一個職務可同時是稽核員與陪檢員（使用者 2026-11-24 要求），所以去重鍵含角色
        if (isset($seenUser[$key . '|' . $role])) continue;
        $seenUser[$key . '|' . $role] = 1;
        if ($role === 'leader') { $leaders++; if ($leaders > 1) throw new RuntimeException('稽核組長只能有一位'); }
        $clean[] = ['role' => $role, 'user_id' => $u, 'user_name' => (string)$valid[$key]['user_cname'],
                    'dept_id' => $d ?: null, 'position_id' => $p ?: null,
                    'note' => mb_substr(trim((string)($m['note'] ?? '')), 0, 100)];
    }

    $db->prepare("DELETE FROM ia_team_member WHERE year=?")->execute([$year]);
    if (!$clean) return 0;
    $ins = $db->prepare("INSERT INTO ia_team_member
                            (year, role, user_id, user_name, dept_id, position_id, note, sort_order, updated_at, updated_by)
                         VALUES (?,?,?,?,?,?,?,?,NOW(),?)");
    $i = 0;
    foreach ($clean as $c) {
        $ins->execute([$year, $c['role'], $c['user_id'], $c['user_name'], $c['dept_id'], $c['position_id'],
                       ($c['note'] !== '' ? $c['note'] : null), ++$i * 10, $byName]);
    }
    return count($clean);
}

/**
 * 從別的年度整批複製小組成員。
 * **職務已不存在的成員會被略過**（例：當年的組員今年已離職），回傳 [複製筆數, 略過的姓名]。
 */
function ia_team_copy(PDO $db, int $fromYear, int $toYear, string $byName): array
{
    $src = ia_team_get($db, $fromYear);
    if (!$src) throw new RuntimeException($fromYear . ' 年度沒有稽核小組可以複製');
    $valid = [];
    try {
        foreach (eg_people_posts_asof($db, [], ia_team_asof($db, $toYear)) as $p)
            $valid[ia_post_key((int)$p['id'], $p['dept_id'], $p['position_id'])] = 1;
        foreach (eg_people_posts($db, []) as $p)
            $valid[ia_post_key((int)$p['id'], $p['dept_id'], $p['position_id'])] = 1;
    } catch (Throwable $e) {}

    $keep = []; $skipped = [];
    foreach ($src as $m) {
        if (!isset($valid[$m['post_key3']])) { $skipped[] = $m['user_name'] . '（' . trim($m['dept_name'] . ' ' . $m['position_name']) . '）'; continue; }
        $keep[] = ['post_key3' => $m['post_key3'], 'role' => $m['role'], 'note' => $m['note']];
    }
    if (!$keep) throw new RuntimeException('來源年度的成員在 ' . $toYear . ' 年都已不在原職務上，沒有可以複製的人');
    $n = ia_team_save($db, $toYear, $keep, $byName);
    return [$n, $skipped];
}

/* ============================ 稽核範本 ============================ */

/**
 * 某些部門（含子部門）底下、具備某身分資格的職務。
 * 候選部門是多選，這裡把每個部門展開成子樹再取聯集。
 */
function ia_posts_in_depts(PDO $db, string $kind, array $deptIds, string $asofDate = ''): array
{
    $scope = [];
    foreach ($deptIds as $d) {
        $d = (int)$d; if (!$d) continue;
        foreach (eg_dept_subtree_ids($db, $d) ?: [$d] as $x) $scope[(int)$x] = 1;
    }
    if (!$scope) return [];
    return array_values(array_filter(ia_qualified_posts($db, $kind, $asofDate), function ($p) use ($scope) {
        return isset($scope[(int)$p['dept_id']]);
    }));
}

/**
 * 稽核範本清單，每筆都把候選人員一併算好給前端用。
 * 規則（使用者 2026-08-26 指定）：
 *   ①候選部門多選，實際人員仍由填表人挑
 *   ②候選範圍內只有一位有資格 → 自動帶入
 *   ③**先決定稽核員**，陪檢員候選再把稽核員那個人排除掉（同一人不可兼任兩邊）
 *   ④陪檢員可不填
 * 回傳每筆：tpl_id/process_name/unit_dept_id/unit_name/note/
 *           auditor_dept_ids[]/escort_dept_ids[]/auditor_cands[]/escort_cands[]/
 *           auditor_auto（只有一位時的職務鍵，否則空）
 */
function ia_process_templates(PDO $db, bool $activeOnly = true, string $asofDate = ''): array
{
    $rows = [];
    try {
        $sql = "SELECT * FROM ia_process_template" . ($activeOnly ? " WHERE is_active=1" : "")
             . " ORDER BY sort_order, tpl_id";
        $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
    if (!$rows) return [];

    $deptsOf = [];
    try {
        foreach ($db->query("SELECT tpl_id, kind, dept_id FROM ia_process_tpl_dept")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $deptsOf[(int)$r['tpl_id']][$r['kind']][] = (int)$r['dept_id'];
        }
    } catch (Throwable $e) {}

    $unitName = [];
    foreach (ia_audit_units($db) as $u) $unitName[(int)$u['key']] = $u['name'];
    $deptName = [];
    try {
        foreach ($db->query("SELECT id, name FROM department")->fetchAll(PDO::FETCH_ASSOC) as $d) {
            $deptName[(int)$d['id']] = (string)$d['name'];
        }
    } catch (Throwable $e) {}

    $out = [];
    foreach ($rows as $r) {
        $id = (int)$r['tpl_id'];
        $aDepts = $deptsOf[$id]['auditor'] ?? [];
        $eDepts = $deptsOf[$id]['escort']  ?? [];
        $aCands = ia_posts_in_depts($db, 'auditor', $aDepts, $asofDate);
        $eCands = ia_posts_in_depts($db, 'escort',  $eDepts, $asofDate);

        // ③先決定稽核員：只有一位候選就自動帶入，陪檢員候選再把那個人排掉
        $auto = (count($aCands) === 1) ? $aCands[0]['post_key3'] : '';
        $autoUid = (count($aCands) === 1) ? (int)$aCands[0]['id'] : 0;
        $eForAuto = $autoUid
            ? array_values(array_filter($eCands, function ($p) use ($autoUid) { return (int)$p['id'] !== $autoUid; }))
            : $eCands;
        $eAuto = (count($eForAuto) === 1) ? $eForAuto[0]['post_key3'] : '';

        $out[] = [
            'tpl_id'          => $id,
            'process_name'    => (string)$r['process_name'],
            'unit_dept_id'    => (int)$r['unit_dept_id'],
            'unit_name'       => $unitName[(int)$r['unit_dept_id']] ?? ($deptName[(int)$r['unit_dept_id']] ?? ''),
            'note'            => (string)($r['note'] ?? ''),
            'is_active'       => (int)$r['is_active'],
            'sort_order'      => (int)$r['sort_order'],
            'auditor_dept_ids'=> $aDepts,
            'escort_dept_ids' => $eDepts,
            'auditor_dept_names' => array_values(array_map(function ($d) use ($deptName) { return $deptName[$d] ?? ''; }, $aDepts)),
            'escort_dept_names'  => array_values(array_map(function ($d) use ($deptName) { return $deptName[$d] ?? ''; }, $eDepts)),
            'auditor_cands'   => $aCands,
            'escort_cands'    => $eCands,
            'auditor_auto'    => $auto,
            'escort_auto'     => $eAuto,
        ];
    }
    return $out;
}

/** 範本設定驗證（前端擋一次、後端同規則再擋一次＝鐵律8） */
function ia_tpl_validate(PDO $db, int $tplId, string $name, int $unitDeptId, array $aDepts, array $eDepts): string
{
    $name = trim($name);
    if ($name === '') return '請填稽核起始主過程';
    if (mb_strlen($name) > 150) return '稽核起始主過程過長（上限 150 字）';
    if (!$unitDeptId) return '請選擇受稽單位';

    $units = [];
    foreach (ia_audit_units($db) as $u) $units[(int)$u['key']] = 1;
    if (!isset($units[$unitDeptId])) return '受稽單位不存在（可能已被併入其他受稽單位群組）';

    $all = array_values(array_unique(array_merge(array_map('intval', $aDepts), array_map('intval', $eDepts))));
    $all = array_values(array_filter($all));
    if ($all) {
        $in = implode(',', array_fill(0, count($all), '?'));
        $st = $db->prepare("SELECT COUNT(*) FROM department WHERE id IN ($in)");
        $st->execute($all);
        if ((int)$st->fetchColumn() !== count($all)) return '有部門不存在';
    }
    if (!$aDepts) return '請至少選一個稽核員候選部門';

    // 同一個「起始主過程＋受稽單位」不要建兩個範本，否則帶入時會分不清該用哪一個
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM ia_process_template
                            WHERE process_name=? AND unit_dept_id=? AND tpl_id<>? AND is_active=1");
        $st->execute([$name, $unitDeptId, $tplId]);
        if ((int)$st->fetchColumn() > 0) return '已經有相同「起始主過程＋受稽單位」的範本了';
    } catch (Throwable $e) {}
    return '';
}

/* ============================ 稽核範本組合 ============================ */
/**
 * 範本組合清單（2026-09-14 使用者交辦）：常一起稽核的那幾個範本存成一組，
 * 填通知單時選一次就整批帶入好幾列。
 * 組合只存「有哪些範本」，主過程／受稽單位／候選人員一律即時由範本算出來（鐵律4），
 * 所以範本改了、或被停用刪除，組合帶出來的內容自動跟著對。
 * 回傳每筆：set_id/set_name/note/is_active/tpl_ids[]/tpl_names[]（含已失效範本的提示）
 */
function ia_tpl_sets(PDO $db, bool $activeOnly = true): array
{
    $rows = [];
    try {
        $sql = "SELECT * FROM ia_process_tpl_set" . ($activeOnly ? " WHERE is_active=1" : "")
             . " ORDER BY sort_order, set_id";
        $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
    if (!$rows) return [];

    // 範本本體（含停用的也撈，才看得出「這一組裡有一個範本已停用」）
    $tpl = [];
    foreach (ia_process_templates($db, false) as $t) $tpl[(int)$t['tpl_id']] = $t;

    $items = [];
    try {
        foreach ($db->query("SELECT set_id, tpl_id, sort_order FROM ia_process_tpl_set_item
                             ORDER BY sort_order, si_id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $items[(int)$r['set_id']][] = (int)$r['tpl_id'];
        }
    } catch (Throwable $e) {}

    $out = [];
    foreach ($rows as $r) {
        $sid   = (int)$r['set_id'];
        $ids   = $items[$sid] ?? [];
        $names = [];
        $usable = [];
        foreach ($ids as $tid) {
            $t = $tpl[$tid] ?? null;
            if (!$t) { $names[] = '（範本已刪除）'; continue; }
            $nm = $t['process_name'] . '　→　' . $t['unit_name'];
            if (!(int)$t['is_active']) { $names[] = $nm . '（已停用）'; continue; }
            $names[]  = $nm;
            $usable[] = $tid;
        }
        $out[] = [
            'set_id'    => $sid,
            'set_name'  => (string)$r['set_name'],
            'note'      => (string)($r['note'] ?? ''),
            'is_active' => (int)$r['is_active'],
            'sort_order'=> (int)$r['sort_order'],
            'tpl_ids'   => $usable,      // 帶入通知單時真正會用的（已停用／已刪除的不帶）
            'all_ids'   => $ids,         // 設定畫面用（勾選狀態要看得到原本挑了哪些）
            'tpl_names' => $names,
        ];
    }
    return $out;
}

/** 範本組合設定驗證（前端擋一次、後端同規則再擋一次＝鐵律8） */
function ia_tplset_validate(PDO $db, int $setId, string $name, array $tplIds): string
{
    $name = trim($name);
    if ($name === '') return '請填組合名稱';
    if (mb_strlen($name) > 100) return '組合名稱過長（上限 100 字）';
    if (!$tplIds) return '請至少勾選一個範本';
    if (count($tplIds) > 50) return '一個組合最多 50 個範本';

    $in = implode(',', array_fill(0, count($tplIds), '?'));
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM ia_process_template WHERE tpl_id IN ($in)");
        $st->execute($tplIds);
        if ((int)$st->fetchColumn() !== count($tplIds)) return '有範本不存在（可能剛被刪除，請重新整理）';
    } catch (Throwable $e) { return '範本讀取失敗'; }

    try {
        $st = $db->prepare("SELECT COUNT(*) FROM ia_process_tpl_set WHERE set_name=? AND set_id<>?");
        $st->execute([$name, $setId]);
        if ((int)$st->fetchColumn() > 0) return '已經有同名的範本組合了';
    } catch (Throwable $e) {}
    return '';
}

/* ============================ AS 文件的部門代碼 ============================ */
/**
 * AS 文件編號第二段的部門代碼 → 部門名稱（例 QA→品保部）。
 * 給「建立查檢表」把作業項目標籤分類用——162 個標籤平鋪在一起找不到東西，
 * 依代碼歸到部門底下才有辦法快速挑。代碼本身設在 AS 文件管理（as_dept_code），不寫死。
 */
function ia_as_dept_code_names(PDO $db): array
{
    $out = [];
    try {
        $rows = $db->query("SELECT c.code, c.label, d.name
                              FROM as_dept_code c
                         LEFT JOIN department d ON d.id = c.department_id
                          ORDER BY c.sort_order, c.id")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $code = strtoupper(trim((string)$r['code']));
            if ($code === '' || isset($out[$code])) continue;   // 同一代碼有多列（例 SM）時只取第一個
            $name = trim((string)($r['name'] ?? ''));
            if ($name === '') $name = trim((string)($r['label'] ?? ''));
            $out[$code] = $name !== '' ? $name : $code;
        }
    } catch (Throwable $e) {}
    // 同一個部門名稱被兩個代碼共用時（例 PD／PH 都是生管組）要標出代碼，
    // 否則分類清單上會出現兩個一模一樣的群組標題，看不出差別
    $cnt = array_count_values($out);
    foreach ($out as $code => $name) {
        if (($cnt[$name] ?? 0) > 1) $out[$code] = $name . '（' . $code . '）';
    }
    return $out;
}

/* ============================================================
 * 資料稽核（views/ADM/data_audit.php）→ 不符合通知單 的串接
 *   2026-09-21 使用者交辦：「稽核要查訂單資料有沒有缺失（無報價單、出貨後才開立訂單…），
 *   已經有 data_audit.php 在檢核，但還是很難查」＝查得出缺失卻沒辦法直接變成 IA 單，
 *   只能把整份結果用眼睛看完再到內稽這邊從頭手打，所以一直開不出不符合通知單。
 *
 * 【為什麼「檢核項目 → AS 文件」是對照表的正確形狀】
 *   IA 單一定要有「受稽核單位」，而資料稽核的一列是**一張訂單**不是一個部門。
 *   但每一種缺失本來就對應到一份 AS 表單（無報價單＝報價單那份、製令早於訂單＝製令那份），
 *   而 AS 文件編號第二段就是部門代碼（ia_doc_dept_code）。所以只要管理員把
 *   「檢核項目 → AS 文件」設定好，受稽單位／相關表單編號／違反條文**三個欄位一次全部推導得出來**，
 *   不必另外再設一張「檢核項目→部門」對照（鐵律4：同一份資訊不要有第二個來源）。
 *   沒有設定的項目就退回「稽核對象」裡綁的第一份文件，仍然開得出單、只是要自己選單位。
 * ============================================================ */

/** AS 文件編號的部門代碼 → 部門 id（ia_as_dept_code_names() 的 id 版） */
function ia_as_dept_code_ids(PDO $db): array
{
    static $cache = null;
    if ($cache !== null) return $cache;
    $out = [];
    try {
        $rows = $db->query("SELECT code, department_id FROM as_dept_code ORDER BY sort_order, id")
                   ->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $code = strtoupper(trim((string)$r['code']));
            $did  = (int)($r['department_id'] ?? 0);
            if ($code === '' || $did <= 0 || isset($out[$code])) continue;   // 同代碼多列時取第一個
            $out[$code] = $did;
        }
    } catch (Throwable $e) {}
    return $cache = $out;
}

/** 檢核項目代碼 → AS 文件 id（管理員設定，沒設定的項目不會有鍵） */
function ia_dqa_item_doc_map(PDO $db): array
{
    $raw = ia_settings($db)['ia_dqa_item_doc'] ?? '';
    $m = json_decode((string)$raw, true);
    $out = [];
    foreach (is_array($m) ? $m : [] as $k => $v) {
        $k = trim((string)$k); $v = (int)$v;
        if ($k !== '' && $v > 0) $out[$k] = $v;
    }
    return $out;
}

/**
 * 存對照表。**後端一律再驗一次文件真的存在**（鐵律8）——設到一個已刪除的文件，
 * 開單時三個欄位會安靜地全部帶不出來，而畫面上完全看不出設錯了。
 */
function ia_dqa_item_doc_save(PDO $db, array $map, string $byName): array
{
    $clean = [];
    foreach ($map as $k => $v) {
        $k = trim((string)$k); $v = (int)$v;
        if ($k === '' || $v <= 0) continue;                 // 清空＝不設定，不是錯誤
        $clean[$k] = $v;
    }
    if ($clean) {
        $ids = array_values(array_unique($clean));
        $in  = implode(',', array_fill(0, count($ids), '?'));
        $st  = $db->prepare("SELECT id FROM as_document WHERE id IN ($in) AND COALESCE(is_deleted,0)=0");
        $st->execute($ids);
        $okIds = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
        foreach ($clean as $k => $v) if (!isset($okIds[$v])) unset($clean[$k]);
    }
    ia_setting_save($db, 'ia_dqa_item_doc', json_encode($clean, JSON_UNESCAPED_UNICODE), $byName);
    return $clean;
}

/**
 * 一份 AS 文件 → 開 IA 單要用的那一組欄位。
 * 回傳 doc_no／doc_name／dept_id（已換成受稽單位的代表部門）／dept_name／clauses。
 */
function ia_dqa_doc_bundle(PDO $db, int $docId): array
{
    $out = ['doc_id' => $docId, 'doc_no' => '', 'doc_name' => '',
            'dept_id' => 0, 'dept_name' => '', 'clauses' => []];
    if ($docId <= 0) return $out;
    try {
        $st = $db->prepare("SELECT doc_no, doc_name FROM as_document WHERE id=? AND COALESCE(is_deleted,0)=0");
        $st->execute([$docId]);
        $d = $st->fetch(PDO::FETCH_ASSOC);
        if (!$d) return $out;
        $out['doc_no']   = (string)$d['doc_no'];
        $out['doc_name'] = (string)$d['doc_name'];
    } catch (Throwable $e) { return $out; }

    $code = ia_doc_dept_code($out['doc_no']);
    $did  = $code !== '' ? (int)(ia_as_dept_code_ids($db)[$code] ?? 0) : 0;
    if ($did > 0) {
        // 受稽單位可能是群組（生產部＋生產1/2/3廠），IA 單一律存代表部門
        $did = ia_unit_key_of_dept($db, $did);
        $out['dept_id'] = $did;
        try {
            $q = $db->prepare("SELECT name FROM department WHERE id=?");
            $q->execute([$did]);
            $out['dept_name'] = (string)($q->fetchColumn() ?: '');
        } catch (Throwable $e) {}
    }
    $out['clauses'] = ia_clause_map_by_doc_no($db)[$out['doc_no']] ?? [];
    return $out;
}

/**
 * 每一個檢核項目開單時要帶的東西。
 * 沒設定對照的項目退回「稽核對象」綁的第一份文件（dqa_scope_docs('trace')），
 * 連那個都沒綁就只回空的——單還是開得出來，只是受稽單位要自己選。
 */
function ia_dqa_item_bundles(PDO $db, array $codes): array
{
    $map  = ia_dqa_item_doc_map($db);
    $fall = 0;
    if (function_exists('dqa_scope_docs')) {
        $sc = dqa_scope_docs($db, 'trace');
        $fall = (int)($sc[0] ?? 0);
    }
    $out = [];
    foreach ($codes as $c) {
        $c = trim((string)$c);
        if ($c === '' || isset($out[$c])) continue;
        $docId = (int)($map[$c] ?? 0);
        $b = ia_dqa_doc_bundle($db, $docId ?: $fall);
        $b['mapped'] = ($docId > 0);          // 畫面要分得出是「設定好的」還是「退回稽核對象」
        $out[$c] = $b;
    }
    return $out;
}

/**
 * 這幾張訂單已經開過哪些資料稽核來源的 IA 單。
 * 回傳 order_id => [ 檢核項目代碼 => ['nc_id'=>, 'nc_no'=>, 'stage'=>] ]
 * 防重複開單用，也讓資料稽核那一列直接顯示「已開單 IA…」可以點開。
 */
function ia_dqa_existing(PDO $db, array $orderIds): array
{
    $ids = [];
    foreach ($orderIds as $x) { $i = (int)$x; if ($i > 0) $ids[$i] = 1; }
    if (!$ids) return [];
    $ids = array_keys($ids);
    $out = [];
    foreach (array_chunk($ids, 800) as $ck) {
        $in = implode(',', array_fill(0, count($ck), '?'));
        try {
            $st = $db->prepare("SELECT nc_id, nc_no, stage, src_item_id, src_code
                                  FROM ia_nc
                                 WHERE src_kind='dqa' AND COALESCE(is_deleted,0)=0
                                   AND src_item_id IN ($in)");
            $st->execute($ck);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(int)$r['src_item_id']][(string)$r['src_code']] =
                    ['nc_id' => (int)$r['nc_id'], 'nc_no' => (string)$r['nc_no'],
                     'stage' => (string)$r['stage'],
                     'stage_label' => IA_NC_STAGES[(string)$r['stage']] ?? (string)$r['stage']];
            }
        } catch (Throwable $e) {}
    }
    return $out;
}

/**
 * 訂單的身分資料一律**由後端自己查**，不採信前端送過來的（前端只負責送 order_id 與檢核項目）。
 * 不合格事實的敘述文字才吃前端的（那是稽核當下算出來的說明，而且開單畫面上還可以改）。
 */
function ia_dqa_order_head(PDO $db, int $orderId): ?array
{
    if ($orderId <= 0) return null;
    try {
        $st = $db->prepare("SELECT Order_id, Order_oo, Client_name, d_id,
                                   DATE_FORMAT(Order_date,'%Y-%m-%d') odate, Qty, unit_price
                              FROM order_track WHERE Order_id=?");
        $st->execute([$orderId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) { return null; }
}

/** 不合格事實的預設敘述（開單畫面上仍可自行修改） */
function ia_dqa_fact_text(array $ord, string $itemLabel, string $detail): string
{
    $head = '訂單 ' . trim((string)($ord['Order_oo'] ?? ''))
          . '（客戶 ' . trim((string)($ord['Client_name'] ?? ''))
          . '、料號 ' . trim((string)($ord['d_id'] ?? ''))
          . '、訂單日 ' . eg_fmt_date((string)($ord['odate'] ?? '')) . '）';
    $body = trim($detail) !== '' ? trim($detail) : $itemLabel;
    return $head . '：' . $body;
}

/* ============================================================
 * IA 單佐證附件（2026-09-21 使用者要求：改善與稽核組長驗證都要能上傳）
 *   ia_attach 這張表 2026-08-25 就建好了，但整個模組從來沒有做上傳 UI，
 *   所以四段到今天為止都只有文字欄位。
 *   段別存在 ia_attach.section（sec1 稽核員／sec2 受稽單位改善／sec3 稽核組長驗證），
 *   空值＝舊資料，一律當成段一。
 *   鐵律5：DB 只存檔名，完整路徑一律讀取當下用 ia_attach_dir() 現場組。
 * ============================================================ */

const IA_ATTACH_SECTIONS = [
    'sec1' => '稽核員佐證',
    'sec2' => '改善佐證',
    'sec3' => '驗證佐證',
];
const IA_ATTACH_MAX_BYTES = 20971520;          // 20MB／檔
/** 一律擋下可執行與腳本副檔名（附件目錄在 NAS 上，別人點下去就執行了） */
const IA_ATTACH_DENY_EXT = ['php','php3','php4','php5','phtml','phar','exe','com','bat','cmd','scr',
                            'msi','vbs','vbe','js','jse','wsf','wsh','ps1','jar','hta','dll','cpl','lnk'];

function ia_attach_section_ok(string $sec): bool { return isset(IA_ATTACH_SECTIONS[$sec]); }

/** 這張單的附件（依段別分組；沒有 section 的舊資料歸到 sec1） */
function ia_attach_rows(PDO $db, string $refType, int $refId): array
{
    $out = array_fill_keys(array_keys(IA_ATTACH_SECTIONS), []);
    if ($refId <= 0) return $out;
    try {
        $st = $db->prepare("SELECT att_id, section, file_name, orig_name, file_size, note,
                                   uploaded_by, uploaded_by_name,
                                   DATE_FORMAT(uploaded_at,'%Y-%m-%d %H:%i') uploaded_at
                              FROM ia_attach
                             WHERE ref_type=? AND ref_id=? AND COALESCE(is_deleted,0)=0
                             ORDER BY att_id");
        $st->execute([$refType, $refId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $sec = (string)($r['section'] ?? '');
            if (!ia_attach_section_ok($sec)) $sec = 'sec1';
            $r['section'] = $sec;
            $r['size_text'] = ia_attach_size_text((int)$r['file_size']);
            $out[$sec][] = $r;
        }
    } catch (Throwable $e) {}
    return $out;
}

function ia_attach_size_text(int $b): string
{
    if ($b <= 0) return '';
    if ($b < 1024) return $b . ' B';
    if ($b < 1048576) return round($b / 1024) . ' KB';
    return round($b / 1048576, 1) . ' MB';
}

/** 上傳一個檔（回傳 att_id）。檔名衝突一律改名，不覆蓋別人的檔。 */
function ia_attach_add(PDO $db, string $refType, int $refId, string $section, array $file,
                       int $uid, string $uname, string $note = ''): int
{
    if (!ia_attach_section_ok($section)) throw new RuntimeException('附件段別不正確');
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) throw new RuntimeException('檔案超過伺服器允許的大小');
    if ($err !== UPLOAD_ERR_OK) throw new RuntimeException('檔案上傳失敗（代碼 ' . $err . '）');
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0) throw new RuntimeException('檔案是空的');
    if ($size > IA_ATTACH_MAX_BYTES) throw new RuntimeException('單一檔案不可超過 20MB');

    $orig = trim((string)($file['name'] ?? ''));
    if ($orig === '') throw new RuntimeException('取不到檔名');
    $ext = strtolower((string)pathinfo($orig, PATHINFO_EXTENSION));
    if ($ext === '' || in_array($ext, IA_ATTACH_DENY_EXT, true)) throw new RuntimeException('不接受這種檔案類型：.' . $ext);

    $dir = ia_attach_dir($db);
    if (!eg_attach_ensure_dir($dir)) throw new RuntimeException('附件資料夾無法建立或無法存取：' . $dir);

    /* 存檔名一律自己生成（原始檔名可能有中文、空白、路徑字元），原始檔名另存 orig_name 供下載時還原。
       時間戳取 DB 的時間不是 PHP 的 date()——本站 PHP 是 UTC、MySQL 是本地時間，
       混用會讓「檔名上的時刻」跟「uploaded_at」差 8 小時，在 NAS 上對帳時完全對不起來。 */
    $stamp = date('Ymd_His');
    try { $stamp = (string)$db->query("SELECT DATE_FORMAT(NOW(),'%Y%m%d_%H%i%s')")->fetchColumn(); } catch (Throwable $e) {}
    $base = $refType . $refId . '_' . $section . '_' . $stamp . '_' . bin2hex(random_bytes(3));
    $name = $base . '.' . $ext;
    $i = 1;
    while (is_file($dir . $name)) { $name = $base . '_' . (++$i) . '.' . $ext; }

    $tmp = (string)($file['tmp_name'] ?? '');
    if (!is_uploaded_file($tmp)) throw new RuntimeException('來源檔案不正確');
    if (!@move_uploaded_file($tmp, $dir . $name)) throw new RuntimeException('寫入附件資料夾失敗：' . $dir);

    try {
        $db->prepare("INSERT INTO ia_attach (ref_type, ref_id, section, file_name, orig_name, file_size, note,
                                             uploaded_by, uploaded_by_name, uploaded_at)
                      VALUES (?,?,?,?,?,?,?,?,?,NOW())")
           ->execute([$refType, $refId, $section, $name, mb_substr($orig, 0, 255), $size,
                      mb_substr(trim($note), 0, 255) ?: null, $uid ?: null, $uname]);
        return (int)$db->lastInsertId();
    } catch (Throwable $e) {
        @unlink($dir . $name);                 // DB 寫不進去就不要在 NAS 上留一個沒人認得的孤兒檔
        throw $e;
    }
}

/** 取一筆附件（含實體路徑；查不到或檔案不在回 null） */
function ia_attach_one(PDO $db, int $attId): ?array
{
    if ($attId <= 0) return null;
    try {
        $st = $db->prepare("SELECT * FROM ia_attach WHERE att_id=? AND COALESCE(is_deleted,0)=0");
        $st->execute([$attId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        // 只准單純檔名：DB 若被塞進 ../ 之類的值，這裡是最後一道（鐵律5）
        $fn = basename((string)$r['file_name']);
        if ($fn === '' || $fn !== (string)$r['file_name']) return null;
        $r['fs_path'] = ia_attach_dir($db) . $fn;
        return $r;
    } catch (Throwable $e) { return null; }
}

/** 軟刪除（實體檔一併刪掉：附件本來就是佐證，留著孤兒檔只會讓 NAS 越積越多） */
function ia_attach_del(PDO $db, int $attId): bool
{
    $a = ia_attach_one($db, $attId);
    if (!$a) return false;
    $db->prepare("UPDATE ia_attach SET is_deleted=1 WHERE att_id=?")->execute([$attId]);
    if (is_file($a['fs_path'])) @unlink($a['fs_path']);
    return true;
}

/* ======================================================================
 * 2026-11-23 老師建議：同一次稽核的歸併、第N天、本次稽核最後一天
 * ----------------------------------------------------------------------
 * 「前後一個月內的稽核算同一次稽核」：同年度的通知單依稽核起日排序，
 * 與前一群的最後稽核日相隔不超過 31 天就併成同一次；同一次裡依稽核起日排「第一天、第二天…」。
 * 一律由日期即時推導，不存欄位（ia_case.seq_no 保留但不再當顯示依據，改了日期也不會對不起來）。
 * 不符合通知單的稽核日期＝該次稽核最後一天（2026 年起適用，2025 年以前的舊單維持原樣）。
 * ====================================================================== */
const IA_ROUND_START_YEAR = 2026;
const IA_ROUND_GAP_DAYS   = 31;
const IA_NOTICE_LEAD_MONTHS = 3;

function ia_round_cn(int $n): string
{
    $m = [1=>'一',2=>'二',3=>'三',4=>'四',5=>'五',6=>'六',7=>'七',8=>'八',9=>'九',10=>'十'];
    return $m[$n] ?? (string)$n;
}

/** @return array<int,array> case_id => [round_no, day_no, day_cnt, round_last, label] */
function ia_case_round_map(PDO $db, int $year): array
{
    $out = [];
    try {
        $st = $db->prepare("SELECT case_id, audit_from, audit_to, notify_date FROM ia_case
                             WHERE year=? AND COALESCE(is_deleted,0)=0");
        $st->execute([$year]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
    foreach ($rows as &$r) {
        $r['f'] = (string)($r['audit_from'] ?: $r['notify_date']);
        $r['t'] = (string)($r['audit_to'] ?: $r['f']);
    }
    unset($r);
    usort($rows, function ($a, $b) { return strcmp($a['f'], $b['f']) ?: ((int)$a['case_id'] <=> (int)$b['case_id']); });
    $groups = []; $gi = -1; $gEnd = '';
    foreach ($rows as $r) {
        if ($gi < 0 || strtotime($r['f']) - strtotime($gEnd) > IA_ROUND_GAP_DAYS * 86400) {
            $gi++; $groups[$gi] = []; $gEnd = $r['t'];
        }
        $groups[$gi][] = $r;
        if ($r['t'] > $gEnd) $gEnd = $r['t'];
    }
    foreach ($groups as $g => $list) {
        $last = '';
        foreach ($list as $r) if ($r['t'] > $last) $last = $r['t'];
        $cnt = count($list);
        foreach ($list as $d => $r) {
            $label = '第' . ($g + 1) . '次' . ($cnt > 1 ? '　第' . ia_round_cn($d + 1) . '天' : '');
            $out[(int)$r['case_id']] = ['round_no' => $g + 1, 'day_no' => $d + 1, 'day_cnt' => $cnt,
                                        'round_last' => $last, 'label' => $label];
        }
    }
    return $out;
}

/** 本次稽核最後一天；2026 年以前的舊單回傳 ''（不套用新規則） */
function ia_case_round_last(PDO $db, int $caseId): string
{
    try {
        $q = $db->prepare("SELECT year FROM ia_case WHERE case_id=?");
        $q->execute([$caseId]);
        $y = (int)$q->fetchColumn();
    } catch (Throwable $e) { return ''; }
    if ($y < IA_ROUND_START_YEAR) return '';
    $m = ia_case_round_map($db, $y);
    return (string)($m[$caseId]['round_last'] ?? '');
}

/** 稽核員至少兩位（陪檢員不算）。回傳說明，空字串＝合格；2026 年起適用。 */
function ia_case_auditor_shortage(PDO $db, int $caseId): string
{
    try {
        $q = $db->prepare("SELECT year, leader_id FROM ia_case WHERE case_id=?");
        $q->execute([$caseId]);
        $c = $q->fetch(PDO::FETCH_ASSOC);
        if (!$c || (int)$c['year'] < IA_ROUND_START_YEAR) return '';
        $q = $db->prepare("SELECT DISTINCT user_id FROM ia_case_dept_person
                            WHERE case_id=? AND kind='auditor' AND user_id IS NOT NULL");
        $q->execute([$caseId]);
        $ids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        if ((int)$c['leader_id']) $ids[] = (int)$c['leader_id'];
        $n = count(array_unique($ids));
    } catch (Throwable $e) { return ''; }
    return $n >= 2 ? '' : '稽核員至少要有兩位（陪檢員不算；稽核組長也是稽核員），目前只有 ' . $n . ' 位。';
}

/* ======================================================================
 * 2026-11-23 老師建議：流程順序鎖定（2026 年起）
 *   ②稽核通知單先開立（完成）→ ③事前會議完成 → ④⑤⑥查檢表一起進行 →
 *   查檢表全部完成後才開 ⑦不符合通知單、⑨結束會議 → ⑩稽核報告表要等⑨完成。
 * 唯一判定在這裡：總覽畫面標「尚未開放」、建立查檢表／開立 IA 單／建會議／送出報告表的 API 同規則再擋（鐵律8）。
 * 2025 年以前的舊資料一律不套用（補歷史紙本不能被順序卡住）。
 * @param string $step meet_pre|check|nc|meet_end|report
 * @return string 空字串＝可以進行；否則是擋下的原因
 * ====================================================================== */
function ia_flow_gate(PDO $db, int $year, string $step): string
{
    if ($year < IA_ROUND_START_YEAR) return '';
    $cases = []; $checks = [];
    try {
        $q = $db->prepare("SELECT * FROM ia_case WHERE year=? AND COALESCE(is_deleted,0)=0");
        $q->execute([$year]); $cases = $q->fetchAll(PDO::FETCH_ASSOC);
        $q = $db->prepare("SELECT status FROM ia_check WHERE year=? AND COALESCE(is_deleted,0)=0");
        $q->execute([$year]); $checks = $q->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) { return ''; }
    $meetDone = function (string $col) use ($db, $cases): bool {
        foreach ($cases as $c) {
            $mid = (int)($c[$col] ?? 0);
            if (!$mid) continue;
            try {
                $q = $db->prepare("SELECT status FROM meeting_record WHERE meeting_id=?");
                $q->execute([$mid]);
                if ((string)$q->fetchColumn() === 'done') return true;
            } catch (Throwable $e) {}
        }
        return false;
    };
    $caseOk = false;
    foreach ($cases as $c) if (ia_case_is_done($c)) { $caseOk = true; break; }
    $checksOk = $checks && !array_filter($checks, function ($s) { return (string)$s !== 'done'; });

    switch ($step) {
        case 'meet_pre':
            return $caseOk ? '' : '要先開立（完成）②稽核通知單，才能進行事前會議。';
        case 'check':
            if (!$caseOk) return '要先開立（完成）②稽核通知單。';
            return $meetDone('pre_meeting_id') ? '' : '③事前會議還沒完成，查檢表要等事前會議結束後才能開始。';
        case 'nc':
        case 'meet_end':
            if (!$checks) return '還沒有任何查檢表（④⑤⑥），要先完成查檢表。';
            return $checksOk ? '' : '查檢表（④⑤⑥）還有草稿尚未完成，全部檢查完才能進行下一步。';
        case 'report':
            return $meetDone('end_meeting_id') ? '' : '⑨結束會議還沒完成，稽核報告表要等結束會議之後才能送出。';
    }
    return '';
}

/* ======================================================================
 * 2026-11-23 老師建議：過程導向查檢表（COP1~4、MP01~02、SP01~02 共 8 組）
 * ----------------------------------------------------------------------
 * 依航太品質手冊「附件C 品質管理系統流程圖」，每個群組由若干「流程步驟」組成：
 *   步驟名稱（詢價、報價、產品需求審查…）／階段（數字；同一個數字＝可並行）／
 *   對應的 AS 程序書／對應的 AS 文件表單（可多份）／對應的一階手冊條文。
 * 群組可設「依順序」（依階段 1、2、3…排列）或「不分順序」（只列出，不分階段）。
 * 條文**不另存一份**：沒有手動指定時，由條文題庫 ia_as_clause.doc_ref 內寫的文件編號
 * （程序書編號或其底下的表單編號）自動反查；手動指定了就以指定的為準。
 * 預設內容依流程圖帶入一次，之後管理員可在「過程群組」設定跳窗自行增減。
 * ====================================================================== */
/** 預設流程步驟：群組 => [名稱, 依順序?, [[階段, 步驟名稱, 程序書編號, [表單編號…]], …]] */
const IA_PGROUP_DEFAULTS = [
    'COP1' => ['客戶需求與客戶滿意管理', 1, [
        [1, '詢價',           '2-SM-01', ['2-SM-01-01']],
        [1, '報價',           '2-SM-01', ['2-SM-01-02']],
        [2, '產品需求審查',   '2-SM-01', ['2-SM-01-06']],
        [3, '合約審查／變更', '2-SM-01', ['2-SM-01-05', '2-SM-01-03']],
        [4, '客戶滿意度管理', '2-SM-02', ['2-SM-02-01', '2-SM-02-02', '2-SM-02-03', '2-SM-02-04']],
    ]],
    'COP2' => ['新產品與製程工程管理', 1, [
        [1, '製程開發',       '2-TD-02', ['2-TD-02-01']],
        [1, '專案管理',       '2-GM-02', ['2-GM-02-01', '2-GM-02-02', '2-GM-02-03']],
        [2, '產品安全',       '2-TD-03', ['2-TD-03-01']],
        [2, '工程變更',       '2-TD-01', ['2-TD-01-01']],
        [3, '仿冒零件防治',   '2-TD-04', ['2-TD-04-01']],
        [3, '矯正與預防措施', '2-QA-05', ['2-QA-01-04']],
        [4, '風險管理',       '2-GM-03', ['2-GM-03-01']],
    ]],
    'COP3' => ['生產管理', 1, [
        [1, '生產管理',       '2-PD-01', ['2-PD-01-01', '2-PD-01-03', '2-PD-01-06']],
        [2, '委外加工',       '2-PH-03', ['2-PH-03-01', '2-PH-03-02', '2-PH-03-03']],
        [3, '首件檢驗',       '2-QA-02', ['2-QA-02-01']],
        [4, '檢驗與測試',     '2-QA-04', ['2-QA-01-06', '2-QA-01-09']],
        [5, '不合格品管理',   '2-QA-01', ['2-QA-01-01', '2-QA-01-03']],
    ]],
    'COP4' => ['原物料管理', 1, [
        [1, '採購管理',       '3-OB-01', ['3-OB-01-01', '3-OB-01-04', '3-OB-01-05']],
        [1, '供應商管理',     '2-PH-01', ['2-PH-01-01', '2-PH-01-02', '2-PH-01-04']],
        [2, '進料檢驗與測試', '2-QA-04', ['3-OB-01-02', '2-QA-01-06']],
        [3, '倉儲出貨',       '2-WH-01', ['2-WH-01-01', '2-WH-01-04', '2-WH-01-07']],
    ]],
    'MP01' => ['經營管理', 0, [
        [1, '管理責任與經營規劃', '2-GM-01', ['2-GM-01-01', '2-GM-01-02']],
        [1, '績效衡量與管控',     '2-GM-04', ['2-GM-04-01']],
        [1, '風險管理',           '2-GM-03', ['2-GM-03-01']],
        [1, '問題分析與解決',     '2-QA-03', ['2-QA-01-04']],
        [1, '內部稽核',           '2-GM-06', ['2-GM-06-01', '2-GM-06-02', '2-GM-06-03', '2-GM-06-04', '2-GM-06-06', '2-GM-06-07', '2-GM-06-08']],
        [1, '管理審查',           '2-GM-05', ['2-GM-05-01', '2-GM-05-02', '2-GM-05-03']],
    ]],
    'MP02' => ['持續改善管理', 1, [
        [1, '矯正與預防措施', '2-QA-05', ['2-QA-01-04']],
    ]],
    'SP01' => ['資源管理', 0, [
        [1, '人力資源',   '2-MM-01', ['2-MM-01-01', '2-MM-01-04', '2-MM-01-05', '2-MM-01-08', '2-MM-01-09', '2-MM-01-10']],
        [1, '基礎設施',   '2-MM-02', ['2-MM-02-01']],
        [1, '環境管理',   '2-MM-03', ['2-MM-03-01']],
        [1, '工安管理',   '2-MM-05', ['2-MM-05-01']],
    ]],
    'SP02' => ['品管輔助管理', 0, [
        [1, '文件管理',       '2-DC-01', ['2-DC-01-01', '2-DC-01-02', '2-DC-01-03', '2-DC-01-04']],
        [1, '記錄管理',       '2-DC-02', ['2-DC-02-01']],
        [1, '檢測儀器校驗',   '3-QA-01', ['3-QA-01-01', '3-QA-01-02', '3-QA-01-07']],
    ]],
];

function ia_pgroup_ensure(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS ia_process_group (
            group_code VARCHAR(10) NOT NULL PRIMARY KEY,
            group_name VARCHAR(60) NOT NULL,
            ordered    TINYINT NOT NULL DEFAULT 1 COMMENT '1=依順序（依階段排列）、0=不分順序',
            sort_order INT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='過程導向查檢表的過程群組（COP/MP/SP）'");
        $has = $db->query("SHOW COLUMNS FROM ia_process_group LIKE 'ordered'")->fetch();
        if (!$has) $db->exec("ALTER TABLE ia_process_group ADD COLUMN ordered TINYINT NOT NULL DEFAULT 1 AFTER group_name");
        // 流程步驟列的「條文」可能很長（一個步驟對到好幾條條文），col_a 原本是 VARCHAR(255) 會被截斷
        $ct = $db->query("SHOW COLUMNS FROM ia_check_item LIKE 'col_a'")->fetch(PDO::FETCH_ASSOC);
        if ($ct && stripos((string)$ct['Type'], 'varchar') !== false) $db->exec("ALTER TABLE ia_check_item MODIFY col_a TEXT NULL");
        $db->exec("CREATE TABLE IF NOT EXISTS ia_process_step (
            step_id    INT AUTO_INCREMENT PRIMARY KEY,
            group_code VARCHAR(10) NOT NULL,
            stage      INT NOT NULL DEFAULT 1 COMMENT '階段；同一個數字＝可並行（只在依順序的群組有意義）',
            sort_order INT NOT NULL DEFAULT 0,
            title      VARCHAR(100) NOT NULL COMMENT '流程步驟名稱（詢價、報價…）',
            proc_doc_id INT NULL COMMENT '對應的 AS 程序書（as_document.id）',
            form_doc_ids TEXT NULL COMMENT 'JSON：對應的 AS 文件表單 id 陣列',
            clause_ids TEXT NULL COMMENT 'JSON：手動指定的條文 id；空＝由文件編號自動反查',
            KEY idx_group (group_code, stage, sort_order)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='過程群組的流程步驟'");
        // 條文題庫：手冊附錄B 帶入的條文編號與作業程序編號；條文所屬的過程群組（可複選）
        foreach (['clause_no' => "VARCHAR(20) NULL COMMENT '手冊附錄B 條文編號'", 'proc_nos' => "VARCHAR(255) NULL COMMENT '手冊附錄B 作業程序編號（空白分隔）'"] as $col => $def) {
            if (!$db->query("SHOW COLUMNS FROM ia_as_clause LIKE '$col'")->fetch()) $db->exec("ALTER TABLE ia_as_clause ADD COLUMN $col $def");
        }
        $db->exec("CREATE TABLE IF NOT EXISTS ia_clause_group (
            clause_id  INT NOT NULL,
            group_code VARCHAR(10) NOT NULL,
            PRIMARY KEY (clause_id, group_code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='條文屬於哪幾個過程群組（COP/MP/SP）'");
        // 條文在某個群組下「歸這個群組的程序書」（2026-11-23：條文標了 COP2 與 MP01 時，各群組只算各自指定的程序書，
        // 不再整條文的程序書同時算進兩個群組）。沒有任何列＝這個條文×群組尚未指定。
        $db->exec("CREATE TABLE IF NOT EXISTS ia_clause_group_proc (
            clause_id  INT NOT NULL,
            group_code VARCHAR(10) NOT NULL,
            proc_no    VARCHAR(30) NOT NULL,
            PRIMARY KEY (clause_id, group_code, proc_no)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='條文×過程群組 對應的程序書'");
        if ((int)$db->query("SELECT COUNT(*) FROM ia_process_group")->fetchColumn() === 0) {
            $find = $db->prepare("SELECT id FROM as_document WHERE doc_no=? ORDER BY id LIMIT 1");
            $docId = function (string $no) use ($find): int { $find->execute([$no]); return (int)$find->fetchColumn(); };
            $insG = $db->prepare("INSERT INTO ia_process_group (group_code, group_name, ordered, sort_order) VALUES (?,?,?,?)");
            $insS = $db->prepare("INSERT INTO ia_process_step (group_code, stage, sort_order, title, proc_doc_id, form_doc_ids)
                                  VALUES (?,?,?,?,?,?)");
            $gi = 0;
            foreach (IA_PGROUP_DEFAULTS as $code => $def) {
                $insG->execute([$code, $def[0], $def[1], ++$gi * 10]);
                foreach ($def[2] as $n => $s) {
                    $forms = array_values(array_filter(array_map($docId, $s[3])));
                    $insS->execute([$code, $s[0], ($n + 1) * 10, $s[1], $docId($s[2]) ?: null, json_encode($forms)]);
                }
            }
        }
        // 條文所屬群組第一次由流程步驟推導（之後完全由管理員在條文題庫自行勾選）
        if ((int)$db->query("SELECT COUNT(*) FROM ia_clause_group")->fetchColumn() === 0
            && (int)$db->query("SELECT COUNT(*) FROM ia_process_step")->fetchColumn() > 0) {
            $clauses = ia_as_clauses($db);
            $insM = $db->prepare("INSERT IGNORE INTO ia_clause_group (clause_id, group_code) VALUES (?,?)");
            foreach (ia_pgroup_list($db) as $g) foreach ($g['steps'] as $s)
                foreach (ia_pgroup_step_clauses($s, $clauses, null) as $c) $insM->execute([(int)$c['clause_id'], $g['group_code']]);
        }
    } catch (Throwable $e) { error_log('ia_pgroup_ensure: ' . $e->getMessage()); }
}

/** clause_id => [group_code…] */
function ia_clause_groups_map(PDO $db): array
{
    ia_pgroup_ensure($db);
    $m = [];
    try {
        foreach ($db->query("SELECT clause_id, group_code FROM ia_clause_group ORDER BY group_code")->fetchAll(PDO::FETCH_ASSOC) as $r)
            $m[(int)$r['clause_id']][] = $r['group_code'];
    } catch (Throwable $e) {}
    return $m;
}

/** clause_id => group_code => [程序書編號…]（只含已指定的） */
function ia_clause_group_procs_map(PDO $db): array
{
    ia_pgroup_ensure($db);
    $m = [];
    try {
        foreach ($db->query("SELECT clause_id, group_code, proc_no FROM ia_clause_group_proc ORDER BY proc_no")->fetchAll(PDO::FETCH_ASSOC) as $r)
            $m[(int)$r['clause_id']][$r['group_code']][] = $r['proc_no'];
    } catch (Throwable $e) {}
    return $m;
}
/** 某條文三段編號（程序書）清單，唯一判定（附錄B 作業程序編號欄；1 開頭是手冊） */
function ia_clause_proc_list(array $clause): array
{
    // 附錄B 的作業程序編號＋這一條「建立的文件、表單」（doc_ref）；程序書（三段）與表單（四段）都可指定，
    // 1 開頭是手冊不算。受稽單位由編號第二段的部門代碼推導，表單與程序書同一套。
    $out = [];
    $src = trim((string)($clause['proc_nos'] ?? '') . ' ' . (string)($clause['doc_ref'] ?? ''));
    foreach (ia_clause_doc_nos($src) as $no)
        if (preg_match('/^[2-9]-[A-Za-z]{2,3}-\d{2}(-\d{2})?$/', $no)) $out[$no] = $no;
    return array_values($out);
}
/**
 * 各過程群組已勾選、但已經不在該條文程序書／表單清單裡的紀錄一律刪除
 * （附錄B 拿掉程序書、取消對應表單後，勾選紀錄會殘留，造成計數像「6/5」且受稽單位多帶）。回刪除筆數。
 */
function ia_clause_group_proc_prune(PDO $db): int
{
    ia_pgroup_ensure($db);
    $valid = [];
    foreach (ia_as_clauses($db, false) as $c) $valid[(int)$c['clause_id']] = ia_clause_proc_list($c);
    $del = $db->prepare("DELETE FROM ia_clause_group_proc WHERE clause_id=? AND group_code=? AND proc_no=?");
    $n = 0;
    foreach ($db->query("SELECT clause_id, group_code, proc_no FROM ia_clause_group_proc")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (in_array($r['proc_no'], $valid[(int)$r['clause_id']] ?? [], true)) continue;
        $del->execute([(int)$r['clause_id'], $r['group_code'], $r['proc_no']]);
        $n++;
    }
    return $n;
}

/* ---- 條文題庫「預設值」：把目前設定存成預設，被改亂了可一鍵還原 ----
 * 快照內容＝每一條條文的 啟用／文件表單(doc_ref)／附錄B程序書／順序／過程群組／各群組指定的程序書／作業項目。
 * 只存一份（最新一次「設為預設值」覆蓋舊的）。還原時以條文編號對應；還原後才新增的條文不動。 */
function ia_clause_default_ensure(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $db->exec("CREATE TABLE IF NOT EXISTS ia_clause_default (
        id TINYINT NOT NULL PRIMARY KEY,
        snapshot_json MEDIUMTEXT NOT NULL,
        clause_cnt INT NOT NULL DEFAULT 0,
        saved_by VARCHAR(60) NULL,
        saved_at DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AS稽核查檢表條文題庫的預設值快照'");
    $done = true;
}

function ia_clause_default_info(PDO $db): ?array
{
    ia_clause_default_ensure($db);
    $r = $db->query("SELECT clause_cnt, saved_by, saved_at FROM ia_clause_default WHERE id=1")->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

function ia_clause_default_save(PDO $db, string $by): array
{
    ia_clause_default_ensure($db);
    ia_pgroup_ensure($db);
    $groups = ia_clause_groups_map($db);
    $gprocs = ia_clause_group_procs_map($db);
    $tasks = [];
    foreach ($db->query("SELECT clause_id, task_id FROM ia_as_clause_task")->fetchAll(PDO::FETCH_ASSOC) as $t)
        $tasks[(int)$t['clause_id']][] = (int)$t['task_id'];
    $snap = [];
    foreach (ia_as_clauses($db, false) as $c) {
        $id = (int)$c['clause_id'];
        $snap[] = ['clause_id' => $id, 'clause_no' => (string)($c['clause_no'] ?? ''), 'sort_order' => (int)$c['sort_order'],
                   'is_header' => (int)$c['is_header'], 'clause_text' => (string)$c['clause_text'], 'doc_ref' => $c['doc_ref'],
                   'is_active' => (int)$c['is_active'], 'proc_nos' => $c['proc_nos'], 'updated_by' => $c['updated_by'] ?? null,
                   'groups' => $groups[$id] ?? [], 'group_procs' => $gprocs[$id] ?? new stdClass(), 'tasks' => $tasks[$id] ?? []];
    }
    $json = json_encode($snap, JSON_UNESCAPED_UNICODE);
    $db->prepare("REPLACE INTO ia_clause_default (id, snapshot_json, clause_cnt, saved_by, saved_at) VALUES (1,?,?,?,NOW())")
       ->execute([$json, count($snap), $by]);
    return ['count' => count($snap)];
}

/** 還原成預設值。回 ['restored'=>還原筆數,'recreated'=>被刪掉又補回的條文,'untouched'=>預設之後新增而未動的條文] */
function ia_clause_default_restore(PDO $db): array
{
    ia_clause_default_ensure($db);
    ia_pgroup_ensure($db);
    $js = $db->query("SELECT snapshot_json FROM ia_clause_default WHERE id=1")->fetchColumn();
    if (!$js) throw new RuntimeException('還沒有設定過預設值，請先按「設為預設值」');
    $snap = json_decode((string)$js, true);
    if (!is_array($snap)) throw new RuntimeException('預設值資料損毀，請重新設為預設值');
    // 現有條文：以 clause_id 優先、其次條文編號對應
    $byId = []; $byNo = [];
    foreach (ia_as_clauses($db, false) as $c) {
        $byId[(int)$c['clause_id']] = $c;
        $no = trim((string)($c['clause_no'] ?? ''));
        if ($no !== '' && !isset($byNo[$no])) $byNo[$no] = $c;
    }
    $validGroups = $db->query("SELECT group_code FROM ia_process_group")->fetchAll(PDO::FETCH_COLUMN);
    $validTasks  = array_map('intval', $db->query("SELECT task_id FROM as_doc_task")->fetchAll(PDO::FETCH_COLUMN));
    $restored = 0; $recreated = 0; $seen = [];
    $db->beginTransaction();
    try {
        $upd = $db->prepare("UPDATE ia_as_clause SET sort_order=?, is_header=?, clause_text=?, doc_ref=?, is_active=?, clause_no=?, proc_nos=?, updated_at=NOW(), updated_by=? WHERE clause_id=?");
        $ins = $db->prepare("INSERT INTO ia_as_clause (sort_order, is_header, clause_text, doc_ref, is_active, clause_no, proc_nos, updated_at, updated_by) VALUES (?,?,?,?,?,?,?,NOW(),?)");
        $dg = $db->prepare("DELETE FROM ia_clause_group WHERE clause_id=?");
        $dp = $db->prepare("DELETE FROM ia_clause_group_proc WHERE clause_id=?");
        $dt = $db->prepare("DELETE FROM ia_as_clause_task WHERE clause_id=?");
        $ig = $db->prepare("INSERT IGNORE INTO ia_clause_group (clause_id, group_code) VALUES (?,?)");
        $ip = $db->prepare("INSERT IGNORE INTO ia_clause_group_proc (clause_id, group_code, proc_no) VALUES (?,?,?)");
        $it = $db->prepare("INSERT IGNORE INTO ia_as_clause_task (clause_id, task_id) VALUES (?,?)");
        foreach ($snap as $r) {
            $no = trim((string)($r['clause_no'] ?? ''));
            $cur = $byId[(int)$r['clause_id']] ?? null;
            if ($cur && $no !== '' && trim((string)($cur['clause_no'] ?? '')) !== $no) $cur = null;   // id 被別條佔用就改用編號找
            if (!$cur && $no !== '') $cur = $byNo[$no] ?? null;
            $vals = [(int)$r['sort_order'], (int)$r['is_header'], (string)$r['clause_text'], $r['doc_ref'], (int)$r['is_active'],
                     $no !== '' ? $no : null, $r['proc_nos'], $r['updated_by'] ?? '還原預設值'];
            if ($cur) {
                $cid = (int)$cur['clause_id'];
                $upd->execute(array_merge($vals, [$cid]));
            } else {
                $ins->execute($vals); $cid = (int)$db->lastInsertId(); $recreated++;
            }
            $seen[$cid] = 1; $restored++;
            $dg->execute([$cid]); $dp->execute([$cid]); $dt->execute([$cid]);
            foreach (($r['groups'] ?? []) as $g) if (in_array($g, $validGroups, true)) $ig->execute([$cid, $g]);
            foreach ((array)($r['group_procs'] ?? []) as $g => $nos)
                if (in_array($g, $validGroups, true)) foreach ((array)$nos as $n) $ip->execute([$cid, $g, $n]);
            foreach (($r['tasks'] ?? []) as $t) if (in_array((int)$t, $validTasks, true)) $it->execute([$cid, (int)$t]);
        }
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    return ['restored' => $restored, 'recreated' => $recreated, 'untouched' => count(array_diff_key($byId, $seen))];
}

function ia_clause_group_procs_save(PDO $db, int $clauseId, string $code, array $procs): void
{
    ia_pgroup_ensure($db);
    $st = $db->prepare("SELECT proc_nos, doc_ref FROM ia_as_clause WHERE clause_id=?");
    $st->execute([$clauseId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new RuntimeException('找不到這一條條文');
    $ok = ia_clause_proc_list($row);
    $has = $db->prepare("SELECT 1 FROM ia_clause_group WHERE clause_id=? AND group_code=?");
    $has->execute([$clauseId, $code]);
    if (!$has->fetchColumn()) throw new RuntimeException('這一條條文沒有勾 ' . $code . ' 這個過程群組');
    $db->beginTransaction();
    try {
        $db->prepare("DELETE FROM ia_clause_group_proc WHERE clause_id=? AND group_code=?")->execute([$clauseId, $code]);
        $ins = $db->prepare("INSERT IGNORE INTO ia_clause_group_proc (clause_id, group_code, proc_no) VALUES (?,?,?)");
        foreach (array_unique($procs) as $no) if (in_array($no, $ok, true)) $ins->execute([$clauseId, $code, $no]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
}

function ia_clause_groups_save(PDO $db, int $clauseId, array $codes): void
{
    ia_pgroup_ensure($db);
    $valid = $db->query("SELECT group_code FROM ia_process_group")->fetchAll(PDO::FETCH_COLUMN);
    $db->beginTransaction();
    try {
        $db->prepare("DELETE FROM ia_clause_group WHERE clause_id=?")->execute([$clauseId]);
        $ins = $db->prepare("INSERT IGNORE INTO ia_clause_group (clause_id, group_code) VALUES (?,?)");
        foreach (array_unique($codes) as $c) if (in_array($c, $valid, true)) $ins->execute([$clauseId, $c]);
        // 群組被拿掉的，它指定的程序書一併清掉
        $keep = array_values(array_intersect(array_unique($codes), $valid));
        if ($keep) {
            $ph = implode(',', array_fill(0, count($keep), '?'));
            $db->prepare("DELETE FROM ia_clause_group_proc WHERE clause_id=? AND group_code NOT IN ($ph)")->execute(array_merge([$clauseId], $keep));
        } else {
            $db->prepare("DELETE FROM ia_clause_group_proc WHERE clause_id=?")->execute([$clauseId]);
        }
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
}

/**
 * 解析手冊（1-GM-01）「附錄B 公司文件系統與 AS9100 條款對照」表：每條回 [no, title, is_header, proc_nos[]]。
 * 表格有 rowspan（一份程序書管好幾條條文），要依 rowspan 把上面的欄位帶下來才取得到每條的作業程序編號。
 */
function ia_appendixb_parse(PDO $db): array
{
    $html = '';
    try {
        $html = (string)$db->query("SELECT c.content_html FROM as_doc_content c
                                      JOIN as_document_version v ON v.id=c.version_id
                                      JOIN as_document d ON d.id=v.doc_id
                                     WHERE d.doc_no='1-GM-01' AND v.is_draft=0
                                     ORDER BY c.is_primary DESC, v.id DESC LIMIT 1")->fetchColumn();
    } catch (Throwable $e) {}
    if ($html === '') return [];
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    $target = null;
    foreach ($dom->getElementsByTagName('table') as $t) {
        $txt = $t->textContent;
        if (strpos($txt, 'AS 9100') !== false && strpos($txt, 'Operational') !== false) { $target = $t; break; }
    }
    if (!$target) return [];
    $out = []; $carry = [];
    $rows = $target->getElementsByTagName('tr');
    foreach ($rows as $ri => $tr) {
        $cells = [];
        foreach ($tr->childNodes as $c) if (in_array(strtolower($c->nodeName), ['td', 'th'], true)) $cells[] = $c;
        $row = []; $k = 0;
        for ($col = 0; $col < 5; $col++) {
            if (!empty($carry[$col]) && $carry[$col]['n'] > 0) { $row[$col] = $carry[$col]['v']; $carry[$col]['n']--; continue; }
            if (!isset($cells[$k])) { $row[$col] = ''; continue; }
            $td = $cells[$k++];
            $v = trim(preg_replace('/\s+/u', ' ', $td->textContent));
            $rs = (int)$td->getAttribute('rowspan');
            if ($rs > 1) $carry[$col] = ['n' => $rs - 1, 'v' => $v];
            $row[$col] = $v;
        }
        if ($ri < 2) continue;                                   // 兩列表頭
        if (!preg_match('/^(\d+(?:\.\d+)*)\.?$/', (string)$row[1], $m)) continue;
        $title = (string)$row[2];
        if ($title === '') continue;
        $hdr = (substr((string)$row[1], -1) === '.' && strpos($m[1], '.') === false);
        preg_match_all('/\d-[A-Za-z]{2}-\d{2}/', (string)$row[3] . ' ' . (string)$row[4], $pm);   // 程序書編號可能在名稱欄裡（綁定 AS 文件的參照標記）
        $out[] = ['no' => $m[1], 'title' => $title, 'is_header' => $hdr ? 1 : 0, 'proc_nos' => array_values(array_unique($pm[0]))];
    }
    return $out;
}

/** 把附錄B 同步進條文題庫：編號對得上的更新名稱與作業程序編號、沒有的新增，順序依附錄B。回 [updated, inserted] */
function ia_appendixb_sync(PDO $db): array
{
    ia_pgroup_ensure($db);
    $rows = ia_appendixb_parse($db);
    if (!$rows) throw new RuntimeException('找不到手冊「附錄B」的對照表（1-GM-01 目前版本的內容）');
    /* 對應鍵＝附錄B 的「編號 Serial number」（條文編號），不是順序也不是名稱：
       附錄B 刪列、插列或改名都不會讓已設定的過程群組對錯條文（2026-11-23 使用者要求）。 */
    $exist = [];
    foreach (ia_as_clauses($db, false) as $c) {
        $no = trim((string)($c['clause_no'] ?? ''));
        if ($no === '' && preg_match('/^\s*(\d+(?:\.\d+)*)/u', (string)$c['clause_text'], $m)) $no = $m[1];
        if ($no !== '' && !isset($exist[$no])) $exist[$no] = $c;
    }
    $upd = 0; $ins = 0; $off = 0;
    $db->beginTransaction();
    try {
        $u = $db->prepare("UPDATE ia_as_clause SET clause_text=?, clause_no=?, proc_nos=?, is_header=?, sort_order=?, updated_at=NOW(), updated_by=IF(updated_by='附錄B停用','附錄B停用','附錄B同步') WHERE clause_id=?");
        $i = $db->prepare("INSERT INTO ia_as_clause (sort_order, is_header, clause_text, doc_ref, is_active, clause_no, proc_nos, updated_at, updated_by)
                           VALUES (?,?,?,?,1,?,?,NOW(),'附錄B同步')");
        $used = [];
        foreach ($rows as $n => $r) {
            $text = $r['no'] . ($r['is_header'] ? '.' : '') . ' ' . $r['title'];
            $procs = implode(' ', $r['proc_nos']);
            $sort = ($n + 1) * 10;
            if (isset($exist[$r['no']])) {
                $c = $exist[$r['no']]; $cid = (int)$c['clause_id'];
                $used[$cid] = 1;
                // 內容完全沒變就不寫（開題庫就會自動同步，不要每次都洗 updated_at）
                if ((string)$c['clause_text'] === $text && (string)($c['clause_no'] ?? '') === (string)$r['no']
                    && (string)($c['proc_nos'] ?? '') === $procs && (int)$c['is_header'] === (int)$r['is_header']
                    && (int)$c['sort_order'] === $sort) continue;
                $u->execute([$text, $r['no'], $procs ?: null, $r['is_header'], $sort, $cid]);
                $upd++;
            } else {
                $i->execute([$sort, $r['is_header'], $text, null, $r['no'], $procs ?: null]);
                $used[(int)$db->lastInsertId()] = 1; $ins++;
            }
        }
        // 附錄B 沒有對應程序書、也沒有設定任何對應表單的條文（不適用或排除）→ 自動取消啟用；之後有了會自動恢復。
        // 自動恢復只針對「附錄B停用」標記的；人工取消啟用的不會被自動勾回。
        $on = $db->prepare("UPDATE ia_as_clause SET is_active=1, updated_by='附錄B同步', updated_at=NOW() WHERE clause_id=?");
        $offSt = $db->prepare("UPDATE ia_as_clause SET is_active=0, updated_by='附錄B停用', updated_at=NOW() WHERE clause_id=?");
        foreach (ia_as_clauses($db, false) as $c) {
            if (!isset($used[(int)$c['clause_id']]) || (int)$c['is_header'] === 1) continue;
            $hasRef = (bool)ia_clause_proc_list(['proc_nos' => $c['proc_nos'] ?? '', 'doc_ref' => ia_clause_ref_strip_procs((string)($c['doc_ref'] ?? ''))]);   // 舊的程序書段不算
            $act = (int)($c['is_active'] ?? 1) === 1; $by = (string)($c['updated_by'] ?? '');
            if (!$hasRef && $act) { $offSt->execute([(int)$c['clause_id']]); $off++; }
            elseif ($hasRef && !$act && $by === '附錄B停用') { $on->execute([(int)$c['clause_id']]); $upd++; }
        }
        // doc_ref 裡匯入 xls 留下的舊「程序書：」段清掉（程序書以附錄B 為準，否則畫面會把已從附錄B 拿掉的程序書一直列著）
        $cl = $db->prepare("UPDATE ia_as_clause SET doc_ref=? WHERE clause_id=?");
        foreach (ia_as_clauses($db, false) as $c) {
            if (!isset($used[(int)$c['clause_id']])) continue;
            $old = (string)($c['doc_ref'] ?? '');
            $new = ia_clause_ref_strip_procs($old);
            if ($new !== $old) { $cl->execute([$new !== '' ? $new : null, (int)$c['clause_id']]); $upd++; }
        }
        // 附錄B 已經沒有的條文：停用（不刪，已設定的過程群組與舊查檢表的引用都保留；之後附錄B 又加回來會自動復原）
        $max = (count($rows) + 1) * 10;
        foreach (ia_as_clauses($db, false) as $c) {
            if (isset($used[(int)$c['clause_id']])) continue;
            $max += 10;
            $db->prepare("UPDATE ia_as_clause SET sort_order=?, is_active=0, updated_by=IF(is_active=1,'附錄B停用',updated_by) WHERE clause_id=?")
               ->execute([$max, (int)$c['clause_id']]);
            if ((int)($c['is_active'] ?? 1) === 1) $off++;
        }
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    $pruned = 0;
    try { $pruned = ia_clause_group_proc_prune($db); } catch (Throwable $e) { error_log('ia_clause_group_proc_prune: ' . $e->getMessage()); }
    // 作業項目：尚未挑過的條文，預設帶它列的文件底下全部作業項目（之後固定顯示、不再人工挑）
    try {
        $picked = ia_clause_task_map($db, []);
        foreach (ia_as_clauses($db, true) as $c) {
            if ((int)$c['is_header'] === 1 || !empty($picked[(int)$c['clause_id']])) continue;
            $ids = [];
            foreach (ia_clause_doc_tasks($db, trim((string)($c['doc_ref'] ?? '') . ' ' . (string)($c['proc_nos'] ?? ''))) as $d)
                foreach (($d['tasks'] ?? []) as $t) $ids[] = (int)$t['task_id'];
            if ($ids) ia_clause_tasks_save($db, (int)$c['clause_id'], $ids, trim((string)($c['doc_ref'] ?? '') . ' ' . (string)($c['proc_nos'] ?? '')));
        }
    } catch (Throwable $e) {}
    return ['updated' => $upd, 'inserted' => $ins, 'deactivated' => $off, 'pruned' => $pruned, 'total' => count($rows)];
}

/** 8 個群組＋各自的流程步驟（程序書／表單名稱即時查 as_document） */
/**
 * 過程群組的「流程步驟」完全依 AS稽核查檢表條文題庫自動產生（2026-11-24 使用者要求，不可人工修改）：
 *   條文題庫每一條「過程群組」欄勾了哪些群組、各群組指定哪幾份程序書／表單（ia_clause_group_proc）
 *   → 該群組的步驟＝每一份程序書一列（名稱取程序書名稱）；表單（四段編號）掛在它所屬的程序書（前三段）底下；
 *   → 順序依附錄B 條文順序（該程序書或其表單最早出現的條文）；依順序的群組每份程序書各自一個階段，不分順序的全為第 1 階段；
 *   → 對應條文＝該群組裡指定了這份程序書或其表單的條文。
 * 只有內容真的不同才改寫資料表；沒有任何群組指定紀錄時（還沒設定過）不動，避免把現有步驟清空。
 */
function ia_pgroup_sync(PDO $db): void
{
    static $busy = false, $done = false;
    if ($busy || $done) return;
    $busy = true;
    try {
        $gpm = ia_clause_group_procs_map($db);
        if (!$gpm) return;
        $docs = [];
        foreach ($db->query("SELECT id, doc_no, doc_name FROM as_document WHERE is_deleted=0 AND COALESCE(is_obsolete,0)=0")->fetchAll(PDO::FETCH_ASSOC) as $d)
            if (!isset($docs[$d['doc_no']])) $docs[$d['doc_no']] = $d;
        $clauses = [];
        foreach (ia_as_clauses($db, true) as $c) if (!(int)$c['is_header']) $clauses[(int)$c['clause_id']] = $c;
        $codes = $db->query("SELECT group_code FROM ia_process_group ORDER BY sort_order")->fetchAll(PDO::FETCH_COLUMN);
        $curSt = $db->prepare("SELECT stage, title, proc_doc_id, form_doc_ids, clause_ids FROM ia_process_step WHERE group_code=? ORDER BY stage, sort_order, step_id");
        $del = $db->prepare("DELETE FROM ia_process_step WHERE group_code=?");
        $ins = $db->prepare("INSERT INTO ia_process_step (group_code, stage, sort_order, title, proc_doc_id, form_doc_ids, clause_ids) VALUES (?,?,?,?,?,?,?)");
        $ordSt = $db->prepare("SELECT ordered FROM ia_process_group WHERE group_code=?");
        foreach ($codes as $code) {
            // 這個群組：程序書／表單編號 → 條文 id、最早順序
            $first = []; $cl = [];
            foreach ($clauses as $cid => $c) {
                foreach (($gpm[$cid][$code] ?? []) as $no) {
                    $cl[$no][$cid] = 1;
                    $so = (int)$c['sort_order'];
                    if (!isset($first[$no]) || $so < $first[$no]) $first[$no] = $so;
                }
            }
            $procs = [];
            foreach ($first as $no => $so) {
                $parent = preg_match('/^(\d-[A-Za-z]{2,3}-\d{2})-\d{2}/', $no, $m) ? $m[1] : $no;
                if (!isset($procs[$parent])) $procs[$parent] = ['so' => $so, 'forms' => [], 'cl' => []];
                $procs[$parent]['so'] = min($procs[$parent]['so'], $so);
                foreach (array_keys($cl[$no]) as $cid) $procs[$parent]['cl'][$cid] = 1;
                if ($parent !== $no) $procs[$parent]['forms'][] = $no;
            }
            uasort($procs, function ($a, $b) { return $a['so'] <=> $b['so']; });
            $ordSt->execute([$code]); $ordered = (int)$ordSt->fetchColumn() === 1;
            $want = []; $stage = 0;
            foreach ($procs as $pno => $p) {
                $stage++;
                $fids = [];
                sort($p['forms']);
                foreach ($p['forms'] as $fn) if (isset($docs[$fn])) $fids[] = (int)$docs[$fn]['id'];
                $cids = array_map('intval', array_keys($p['cl'])); sort($cids);
                $want[] = [$ordered ? $stage : 1, isset($docs[$pno]) ? (string)$docs[$pno]['doc_name'] : $pno,
                           isset($docs[$pno]) ? (int)$docs[$pno]['id'] : null, json_encode($fids), $cids ? json_encode($cids) : null];
            }
            $curSt->execute([$code]);
            $have = [];
            foreach ($curSt->fetchAll(PDO::FETCH_ASSOC) as $r)
                $have[] = [(int)$r['stage'], (string)$r['title'], $r['proc_doc_id'] === null ? null : (int)$r['proc_doc_id'], (string)$r['form_doc_ids'], $r['clause_ids']];
            if ($have === $want) continue;
            $db->beginTransaction();
            try {
                $del->execute([$code]);
                foreach ($want as $i => $w) $ins->execute([$code, $w[0], ($i + 1) * 10, mb_substr($w[1], 0, 100), $w[2], $w[3], $w[4]]);
                $db->commit();
            } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
        }
        $done = true;
    } catch (Throwable $e) { error_log('ia_pgroup_sync: ' . $e->getMessage()); }
    finally { $busy = false; }
}

function ia_pgroup_list(PDO $db): array
{
    ia_pgroup_ensure($db);
    ia_pgroup_sync($db);
    $docs = [];
    try {
        foreach ($db->query("SELECT id, doc_no, doc_name FROM as_document")->fetchAll(PDO::FETCH_ASSOC) as $d) $docs[(int)$d['id']] = $d;
    } catch (Throwable $e) {}
    $out = [];
    try {
        foreach ($db->query("SELECT * FROM ia_process_group ORDER BY sort_order")->fetchAll(PDO::FETCH_ASSOC) as $g) {
            $g['ordered'] = (int)$g['ordered']; $g['steps'] = [];
            $out[$g['group_code']] = $g;
        }
        foreach ($db->query("SELECT * FROM ia_process_step ORDER BY group_code, stage, sort_order, step_id")->fetchAll(PDO::FETCH_ASSOC) as $s) {
            if (!isset($out[$s['group_code']])) continue;
            $pid = (int)$s['proc_doc_id'];
            $s['proc'] = $pid && isset($docs[$pid]) ? $docs[$pid] : null;
            $fid = json_decode((string)$s['form_doc_ids'], true); $fid = is_array($fid) ? $fid : [];
            $s['forms'] = [];
            foreach ($fid as $i) if (isset($docs[(int)$i])) $s['forms'][] = $docs[(int)$i];
            $cid = json_decode((string)$s['clause_ids'], true); $s['clause_ids'] = is_array($cid) ? array_map('intval', $cid) : [];
            $out[$s['group_code']]['steps'][] = $s;
        }
    } catch (Throwable $e) {}
    return array_values($out);
}

/**
 * 稽核通知單「依過程群組分配日期」用：8 個群組（COP1~SP02）各自的稽核順序，以及該群組要稽核的受稽單位。
 * **受稽單位完全連動手冊附錄B，不寫死任何部門**：
 *   群組 →（條文題庫裡「過程群組」勾到這個群組的條文）→ 該條文在附錄B 的「作業程序編號」(proc_nos)
 *   → 程序書編號第二段的部門代碼 → 部門（as_dept_code）→ 收斂成受稽單位代表部門。
 * 附錄B 改了、條文題庫自動同步後，或過程群組的條文歸屬改了，這裡下一次開啟就是新結果。
 * 手冊本身（1 開頭）不算程序書，不列入。
 * 回傳每個群組：order（第幾順位）、units[{dept_id,dept_name}]、proc_nos（依據的程序書編號）。
 */
function ia_pgroup_units(PDO $db): array
{
    $codeIds = ia_as_dept_code_ids($db);
    $names = [];
    try { foreach ($db->query("SELECT id, name FROM department")->fetchAll(PDO::FETCH_ASSOC) as $d) $names[(int)$d['id']] = (string)$d['name']; }
    catch (Throwable $e) {}
    // 條文 → 附錄B 作業程序編號（只取啟用中的條文）
    $procs = []; $label = [];
    foreach (ia_as_clauses($db, true) as $c) {
        $nos = ia_clause_proc_list($c);   // 三段編號＝程序書；1 開頭是手冊
        if ($nos) $procs[(int)$c['clause_id']] = $nos;
        $label[(int)$c['clause_id']] = trim((string)($c['clause_no'] ?? '')) ?: mb_substr((string)($c['clause_text'] ?? ''), 0, 12);
    }
    $gmap = ia_clause_groups_map($db);          // clause_id => [group_code,…]
    $gp   = ia_clause_group_procs_map($db);     // clause_id => group_code => [程序書]
    $byGroup = []; $unspec = [];
    foreach ($gmap as $cid => $codes) {
        if (empty($procs[$cid])) continue;
        foreach ($codes as $code) {
            // 只算這個條文在這個群組「指定」的程序書；沒指定＝尚未指定（提醒補，不整條帶進來）
            $sel = array_values(array_intersect($procs[$cid], $gp[$cid][$code] ?? []));
            if ($sel) foreach ($sel as $no) $byGroup[$code][$no] = 1;
            else $unspec[$code][] = $label[$cid] ?? ('#' . $cid);
        }
    }
    $out = []; $n = 0;
    foreach (ia_pgroup_list($db) as $g) {
        $n++; $seen = []; $units = [];
        $nos = array_keys($byGroup[$g['group_code']] ?? []);
        sort($nos);
        foreach ($nos as $no) {
            $did = $codeIds[ia_doc_dept_code($no)] ?? 0;
            if (!$did) continue;
            $key = ia_unit_key_of_dept($db, (int)$did);
            if (isset($seen[$key])) continue;
            $seen[$key] = 1;
            $units[] = ['dept_id' => $key, 'dept_name' => $names[$key] ?? ('#' . $key)];
        }
        $out[] = ['group_code' => $g['group_code'], 'group_name' => $g['group_name'], 'order' => $n,
                  'units' => $units, 'proc_nos' => $nos, 'unspecified' => $unspec[$g['group_code']] ?? []];
    }
    return $out;
}

/** 可選的程序書（三段編號）與文件表單（四段編號）＋條文題庫，供設定畫面下拉 */
function ia_pgroup_candidates(PDO $db): array
{
    $r = ['procs' => [], 'forms' => [], 'clauses' => []];
    try {
        $all = $db->query("SELECT id, doc_no, doc_name FROM as_document WHERE is_deleted=0 ORDER BY doc_no, id")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($all as $d) {
            if (preg_match('/^[0-9]-[A-Za-z]{2}-[0-9]{2}$/', (string)$d['doc_no'])) $r['procs'][] = $d;
            elseif (preg_match('/^[0-9]-[A-Za-z]{2}-[0-9]{2}-[0-9]{2}/', (string)$d['doc_no'])) $r['forms'][] = $d;
        }
        foreach (ia_as_clauses($db) as $c) {
            if ((int)$c['is_header']) continue;
            $r['clauses'][] = ['clause_id' => (int)$c['clause_id'], 'clause_text' => (string)$c['clause_text']];
        }
    } catch (Throwable $e) {}
    return $r;
}

/** 儲存一個群組：名稱／依順序與否／全部步驟（整批覆蓋） */
function ia_pgroup_save(PDO $db, string $code, int $ordered, array $steps): void
{
    // 2026-11-24 使用者要求：步驟完全依條文題庫自動產生、不可人工修改（見 ia_pgroup_sync）
    throw new RuntimeException('過程群組的流程步驟已改為依「AS稽核查檢表條文題庫」自動產生，不可手動修改；請到條文題庫調整條文的過程群組與指定的程序書／表單');
    ia_pgroup_ensure($db);
    $q = $db->prepare("SELECT 1 FROM ia_process_group WHERE group_code=?"); $q->execute([$code]);
    if (!$q->fetchColumn()) throw new RuntimeException('過程群組不存在');
    foreach ($steps as $i => $s) {
        if (trim((string)($s['title'] ?? '')) === '') throw new RuntimeException('第 ' . ($i + 1) . ' 個步驟沒有填名稱');
    }
    $db->beginTransaction();
    try {
        $db->prepare("UPDATE ia_process_group SET ordered=? WHERE group_code=?")->execute([$ordered ? 1 : 0, $code]);
        $db->prepare("DELETE FROM ia_process_step WHERE group_code=?")->execute([$code]);
        $ins = $db->prepare("INSERT INTO ia_process_step (group_code, stage, sort_order, title, proc_doc_id, form_doc_ids, clause_ids)
                             VALUES (?,?,?,?,?,?,?)");
        foreach ($steps as $i => $s) {
            $forms = array_values(array_unique(array_filter(array_map('intval', (array)($s['form_doc_ids'] ?? [])))));
            $cls   = array_values(array_unique(array_filter(array_map('intval', (array)($s['clause_ids'] ?? [])))));
            $ins->execute([$code, max(1, (int)($s['stage'] ?? 1)), ($i + 1) * 10,
                           mb_substr(trim((string)$s['title']), 0, 100),
                           (int)($s['proc_doc_id'] ?? 0) ?: null, json_encode($forms), $cls ? json_encode($cls) : null]);
        }
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
}

/** 某一步驟對應的條文列（手動指定優先；否則由 doc_ref 的文件編號反查：表單編號優先、再用程序書編號） */
function ia_pgroup_step_clauses(array $step, array $clauses, ?array $member = null): array
{
    $want = [];
    foreach ((array)($step['clause_ids'] ?? []) as $id) $want[(int)$id] = 1;
    $nos = [];
    foreach ((array)($step['forms'] ?? []) as $f) $nos[trim((string)$f['doc_no'])] = 1;
    $proc = trim((string)($step['proc']['doc_no'] ?? ''));
    $byForm = []; $byProc = [];
    foreach ($clauses as $c) {
        if ((int)$c['is_header']) continue;
        $id = (int)$c['clause_id'];
        if ($want) { if (isset($want[$id])) $byForm[] = $c; continue; }
        if ($member !== null && !isset($member[$id])) continue;     // 條文題庫裡設定「不屬於這個群組」的不帶
        $nn = ia_clause_doc_nos((string)($c['doc_ref'] ?? '') . ' ' . (string)($c['proc_nos'] ?? ''));
        foreach ($nn as $no) if (isset($nos[$no])) { $byForm[] = $c; continue 2; }
        if ($proc !== '' && in_array($proc, $nn, true)) $byProc[] = $c;
    }
    // 表單編號對得上的條文優先；一條都沒有才退回只看程序書編號（避免同一份程序書的每個步驟都列出一長串一樣的條文）
    return $byForm ?: $byProc;
}

/**
 * 某群組要建進 AS稽核查檢表的列（ia_check_item 欄位）。
 *   col_a＝步驟名稱＋條文編號與名稱（一階手冊）
 *   col_b＝「程序書：編號 名稱／表單：編號 名稱…」（與舊版 doc_ref 同格式，自動判定與列印沿用）
 * 依順序的群組：每個階段前放一列標題「第 N 階段（可並行）」；不分順序的群組不分階段。
 */
function ia_pgroup_build_items(PDO $db, string $code): array
{
    $grp = null;
    foreach (ia_pgroup_list($db) as $g) if ($g['group_code'] === $code) { $grp = $g; break; }
    if (!$grp || !$grp['steps']) return [];
    $clauses = ia_as_clauses($db);
    $gm = [];
    foreach (ia_clause_groups_map($db) as $cid => $codes) if (in_array($code, $codes, true)) $gm[$cid] = 1;
    $member = $gm ?: null;
    $usedCl = [];
    $items = []; $sort = 0; $lastStage = null;
    $stageCnt = [];
    foreach ($grp['steps'] as $s) $stageCnt[(int)$s['stage']] = ($stageCnt[(int)$s['stage']] ?? 0) + 1;
    foreach ($grp['steps'] as $s) {
        if ($grp['ordered'] && $lastStage !== (int)$s['stage']) {
            $lastStage = (int)$s['stage'];
            $items[] = ['sort_order' => ++$sort * 10, 'is_header' => 1,
                        'col_a' => '第 ' . $lastStage . ' 階段' . ($stageCnt[$lastStage] > 1 ? '（可並行）' : ''),
                        'col_b' => '', 'col_c' => null, 'col_d' => null, 'ref_kind' => 'as_step_hdr', 'ref_id' => null];
        }
        $cl = ia_pgroup_step_clauses($s, $clauses, $member);
        foreach ($cl as $cc) $usedCl[(int)$cc['clause_id']] = 1;
        // 欄位：col_c＝標題（步驟名稱）、col_a＝條文編號與名稱、col_d＝對應 AS 程序書、col_b＝對應 AS 文件表單（逐行）
        $a = implode("\n", array_map(function ($c) { return $c['clause_text']; }, $cl));
        $b = !empty($s['forms']) ? implode("\n", array_map(function ($f) { return $f['doc_no'] . ' ' . $f['doc_name']; }, $s['forms'])) : '';
        $d = !empty($s['proc']) ? ($s['proc']['doc_no'] . ' ' . $s['proc']['doc_name']) : null;
        $items[] = ['sort_order' => ++$sort * 10, 'is_header' => 0, 'col_a' => $a, 'col_b' => $b,
                    'col_c' => mb_substr((string)$s['title'], 0, 250), 'col_d' => $d, 'ref_kind' => 'as_step', 'ref_id' => (int)$s['step_id']];
    }
    // 條文題庫裡勾了這個群組、卻沒被任何步驟用到的條文，集中放在最後一列「其他對應條文」
    $rest = [];
    foreach ($clauses as $c) {
        if ((int)$c['is_header']) continue;
        $id = (int)$c['clause_id'];
        if (isset($gm[$id]) && !isset($usedCl[$id])) $rest[] = $c['clause_text'];
    }
    if ($rest) {
        if ($grp['ordered']) $items[] = ['sort_order' => ++$sort * 10, 'is_header' => 1, 'col_a' => '其他對應條文', 'col_b' => '', 'col_c' => null, 'col_d' => null, 'ref_kind' => 'as_step_hdr', 'ref_id' => null];
        $items[] = ['sort_order' => ++$sort * 10, 'is_header' => 0, 'col_a' => implode("\n", $rest), 'col_b' => '',
                    'col_c' => '其他對應條文', 'col_d' => null, 'ref_kind' => 'as_step', 'ref_id' => 0];
    }
    return $items;
}

/** 群組涵蓋的條文 id（畫面預覽用） */
function ia_pgroup_clause_ids(PDO $db, string $code): array
{
    $clauses = ia_as_clauses($db); $ids = [];
    $gm = [];
    foreach (ia_clause_groups_map($db) as $cid => $codes) if (in_array($code, $codes, true)) $gm[$cid] = 1;
    foreach (ia_pgroup_list($db) as $g) {
        if ($g['group_code'] !== $code) continue;
        foreach ($g['steps'] as $s) foreach (ia_pgroup_step_clauses($s, $clauses, $gm ?: null) as $c) { $ids[(int)$c['clause_id']] = 1; }
    }
    foreach ($gm as $cid => $_) $ids[$cid] = 1;
    return ['ids' => array_keys($ids), 'clauses' => count($ids)];
}

/**
 * 條文題庫「對應表單」的唯一寫入點（2026-11-24 使用者要求：附錄B 只有程序書，表單改在查檢表這邊設定）。
 * doc_ref 的格式維持「手冊：…／程序書：…／表單：…」，這裡只重寫「表單：」那一段，前面的手冊／程序書行原樣保留；
 * $items 是已經組好的文字（「編號 名稱」）。傳空陣列＝移除表單段。
 */
function ia_clause_forms_rewrite(?string $docRef, array $items): string
{
    $docRef = (string)$docRef;
    $pos = mb_strpos($docRef, '表單：');
    $head = rtrim($pos === false ? $docRef : mb_substr($docRef, 0, $pos));
    $items = array_values(array_filter(array_map(function ($s) { return trim(preg_replace('/\s+/u', ' ', (string)$s)); }, $items), 'strlen'));
    if (!$items) return $head;
    return ($head !== '' ? $head . "\n" : '') . '表單：' . implode("；\n", $items);
}

/**
 * 去掉 doc_ref 裡的「手冊：／程序書：」段（那是當年匯入 xls 留下的舊資料；程序書一律以手冊附錄B 為準，存在 proc_nos）。
 * 保留這段之前的其他說明文字（例：「認證範圍為…」）與「表單：」段。
 */
function ia_clause_ref_strip_procs(?string $docRef): string
{
    $docRef = (string)$docRef;
    if (!preg_match('/(手冊|程序書)：/u', $docRef, $m, PREG_OFFSET_CAPTURE)) return $docRef;
    $start = mb_strlen(substr($docRef, 0, $m[0][1]));
    $fpos  = mb_strpos($docRef, '表單：');
    $head  = rtrim(mb_substr($docRef, 0, $start));
    $tail  = ($fpos !== false && $fpos > $start) ? mb_substr($docRef, $fpos) : ($fpos !== false && $fpos < $start ? mb_substr($docRef, $start) : '');
    // 表單段在程序書之前的格式不存在；保險起見只處理「程序書在前、表單在後」與「只有程序書」兩種
    if ($fpos !== false && $fpos < $start) return $docRef;
    return trim(($head !== '' ? $head . "\n" : '') . $tail);
}

/** 把 doc_ref 的「表單：」段拆成項目（以「；」分隔）。沒有表單段回 [] */
function ia_clause_forms_items(?string $docRef): array
{
    $docRef = (string)$docRef;
    $pos = mb_strpos($docRef, '表單：');
    if ($pos === false) return [];
    $seg = mb_substr($docRef, $pos + 3);
    return array_values(array_filter(array_map(function ($s) { return trim(preg_replace('/\s+/u', ' ', $s)); }, preg_split('/[；;\n]+/u', $seg)), 'strlen'));
}
