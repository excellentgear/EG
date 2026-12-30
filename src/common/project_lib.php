<?php
if (!defined('RF_PR_JOIN_COND')) define('RF_PR_JOIN_COND', '((pr.position_id = m.position_id AND (pr.department_id = 0 OR pr.department_id = m.department_id)) OR (pr.position_id = 0 AND pr.department_id = m.department_id))');   // 部門＋職稱／部門全員(position_id=0) 的 JOIN 條件（唯一定義，見 role_features_helper.php）
/**
 * 專案管理（2-GM-02 專案管理程序）共用庫
 * ------------------------------------------------------------------
 * 涵蓋表單：
 *   2-GM-02-02 專案執行規劃表（目標／主要任務／預計・實際完成日／負責人＋周期甘特）
 *   2-GM-02-03 專案管理卡（項次／各項目標名稱／主辦單位／承辦人／目前應達成基準／現階段問題／後續辦理方法／備註）
 *   ※ 2-GM-02-01 專案計劃需求表：依使用者決定不建置（改由「訂單轉專案」立案，程序書另行改版廢止該表）
 *
 * 設計拍板（使用者以 AskUserQuestion 決定，2026-08-20）：
 *   - 單一主頁＋分頁；訂單為主軸（料號由訂單帶出，亦可在還沒訂單時先掛料號）
 *   - 專案代號 7 碼＝類型1碼(D/C/P/S)＋西元年後2碼＋月2碼＋流水2碼（例 C260801），流水依「同一年月」遞增
 *   - 立案走完整線上會簽＋核准（原掛在 2-GM-02-01 的會簽移到專案本身，對應程序書 §6.7「權責主管核可之後」）
 *   - 管理卡一專案多張（每次檢討一張）；目標/主辦單位/承辦人自動帶入，「目前應達成基準」由甘特日程自動判定
 *   - BOM 開立時自動帶入製程，另有手動「同步 BOM」鈕；BOM 製程有變更要主動提示專案管理人
 *   - 四個文件頁（產品開發評估表/型態識別文件管制表/PFMEA/外來文件清單）的既有偵測鈕增加「專案」來源
 *
 * 規則遵循：
 *   - 日期顯示 YYYY.MM.DD 走 eg_fmt_date()（ai-rules/20）
 *   - AS 文件綁定只走 asdoc_lib.php，版次依業務日期回推（ai-rules/16 第一之三、第三之四節）
 *   - 簽章走 eg_stamp.js，職稱依業務日期回推當時職務（ai-rules/18、22）
 *   - 核准人解析三段式＋強制 SoD 迴避（ai-rules/19）
 *   - 自動簽核業務日期與時間戳分離、錯開 5~30 分不跨日（ai-rules/21）
 *   - 時間戳一律取 DB 時間（PHP date() 是 UTC、MySQL NOW() 是本地，混用會差 8 小時）
 *   - 人員清單一律走 people_lib.php（ai-rules/08 第五節）
 */

require_once __DIR__ . '/org_role_lib.php';
require_once __DIR__ . '/delegate_lib.php';
require_once __DIR__ . '/asdoc_lib.php';
require_once __DIR__ . '/people_lib.php';
require_once __DIR__ . '/date_fmt_lib.php';
require_once __DIR__ . '/position_history_lib.php';
require_once __DIR__ . '/car_lib.php';   // 工作日行事曆唯一來源：car_holiday_sets()／car_working_days_between()
require_once __DIR__ . '/bom_dir_lib.php';   // ERP/資材報告檔名標籤與報告檔案掃描（eg_bom_report_files_for_part 等）
require_once __DIR__ . '/project_ext_lib.php';        // 客戶告知紀錄／出貨後彙整／事前審查／半年案數（2026-12-30）
require_once __DIR__ . '/unit_supervisor_lib.php';   // 單位主管解析（管理卡簽核欄，見 prj_tasks_attach_supervisor）

/** AS 文件綁定模組代碼（一表一碼，值只存 id，見 ai-rules/16 第一之三節） */
const PRJ_ASDOC_PLAN = 'project_plan';   // 2-GM-02-02 專案執行規劃表
const PRJ_ASDOC_CARD = 'project_card';   // 2-GM-02-03 專案管理卡

/**
 * 專案性質的**建表預設值**（2026-09-22 使用者要求改成管理員可自行新增／修改／刪除，
 * 並指定「取消開發」，所以這裡刻意不再列 D 開發）。
 * 建表時只用這一份當種子，之後一律以 `project_type_opt` 資料表為準——
 * 不可以再拿這個常數當顯示來源，否則管理員改了名稱、畫面還是印舊的（鐵律4）。
 * 代號是**專案代號的第一碼**（例 C260501），所以只能一個英文字母且不可重複。
 */
const PRJ_TYPES = ['P' => '生產', 'S' => '服務'];

/**
 * 目前的專案性質 code => name（唯一顯示來源，**不要再讀 PRJ_TYPES 常數**）。
 * $activeOnly=true 時只回啟用中的（給「新專案要選哪一種」用）；
 * 顯示既有專案的性質一律用 false，否則停用掉的那幾種會印成空白。
 */
function prj_types(PDO $db, bool $activeOnly = false): array
{
    static $cache = [];
    $k = $activeOnly ? 'a' : 'x';
    if (isset($cache[$k])) return $cache[$k];
    $out = [];
    try {
        $sql = "SELECT type_code, type_name FROM project_type_opt"
             . ($activeOnly ? " WHERE is_active=1" : '')
             . " ORDER BY sort_order, type_code";
        foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string)$r['type_code']] = (string)$r['type_name'];
        }
    } catch (Throwable $e) {}
    if (!$out) $out = PRJ_TYPES;          // 表還沒建起來時的退路，不要讓整頁空白
    return $cache[$k] = $out;
}

/**
 * 專案性質改掉之後，把專案代號一起重編（2026-09-22 使用者回報「改了性質但代號沒跟著改」）。
 *
 * 代號的第一碼**就是**性質（C260501 的 C＝客製），改了性質不重編就會對不起來。
 * 存檔時的自動重編**只動「還沒發出去」的**——草稿／已退回才重編；已送簽、已核准、已結案、
 * 已終止的一律維持原號，因為那個號碼已經印在執行規劃表、專案管理卡與會簽通知上了
 * （比照內部稽核件號 ia_case_sync_no()、產品開發評估表 *_sync_doc_no() 的同一條規則）。
 * 已發出去的要改，走 `$force=true`＝使用者在畫面上**明確按下「重編代號」**那一顆
 * （2026-09-23 使用者要求：已核准的專案改了性質，代號也要跟著改）。
 *
 * 年月沿用**原本發號時的基準**（專案起日，沒有才用建檔日），不是今天——
 * 用今天會把 5 月立案的專案重編成 9 月的號碼，看起來像是新立案的。
 *
 * @return array|null [old, new]；沒有重編時回 null（第三個元素是沒重編的原因）
 */
/** 專案是否已過草稿階段（送簽以上）——專案性質、料號綁定等「送出後不得再改」的欄位共用同一條界線，
 *  前端 JS 的 prjSubmitLocked() 是同一份規則的鏡像，改這裡務必連同前端一起改。 */
/** 由本專案綁定的料號推出客戶（使用者 2026-09-23 要求：有綁定料號時客戶要自動帶入且鎖住，
 *  不可再手打）。優先取訂單自動帶出的那筆，找不到才退回第一筆解析得到客戶主檔的；
 *  同一批料號分屬不同客戶的極端情況不強制，回 null 交由呼叫端維持原值可自由選。
 *  前端 renderBase() 是同一份規則的鏡像，這裡是後端最終防線（鐵律8：不可只在前端擋）。 */
function prj_customer_from_parts(PDO $db, int $projectId): ?array
{
    // Customer_Id 是 char(11) 文字代號（如 C2005），絕對不可 (int) 轉型——那會把每一個代號都轉成 0
    // 而且不報錯（本專案已在別的模組踩過很多次同一種坑）。
    $parts = prj_parts($db, $projectId);
    $pick = null;
    foreach ($parts as $x) { if ($x['source'] === 'order' && trim((string)($x['Customer_Id'] ?? '')) !== '') { $pick = $x; break; } }
    if (!$pick) { foreach ($parts as $x) { if (trim((string)($x['Customer_Id'] ?? '')) !== '') { $pick = $x; break; } } }
    if (!$pick) return null;
    return ['id' => trim((string)$pick['Customer_Id']), 'name' => (string)$pick['customer_name']];
}

function prj_submit_locked(array $p): bool
{
    return (int)($p['project_id'] ?? 0) > 0 && !in_array((string)($p['status'] ?? ''), ['draft', 'rejected'], true);
}

function prj_sync_no(PDO $db, int $projectId, string $newType, string $by, bool $force = false): ?array
{
    $st = $db->prepare("SELECT project_id, project_no, project_type, status, start_date, created_at
                        FROM project WHERE project_id=?");
    $st->execute([$projectId]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) return null;

    $newType = strtoupper(substr(trim($newType), 0, 1));
    $old     = (string)$p['project_no'];
    if ($newType === '' || $newType === substr($old, 0, 1)) return null;   // 第一碼沒變就不用動
    /* 自動重編只動「還沒發出去」的（草稿／已退回）。
       已送簽以上要重編必須由人**明確按下「重編代號」**（$force）——號碼已經印在
       執行規劃表、管理卡與會簽通知上，不可以在存檔時順手改掉。 */
    if (!$force && !in_array((string)$p['status'], ['draft', 'rejected'], true)) {
        return ['old' => $old, 'new' => '', 'skip' => 'issued'];
    }

    $base = (string)($p['start_date'] ?: substr((string)$p['created_at'], 0, 10));
    $new  = prj_next_no($db, $newType, $base ?: null, $projectId);
    if ($new === '' || $new === $old) return null;

    $db->prepare("UPDATE project SET project_no=?, modified_by=NULL, modified_at=modified_at WHERE project_id=?")
       ->execute([$new, $projectId]);
    /* 管理卡的卡號是「專案代號-01」，代號換了就要跟著換，否則卡號會留著舊的性質字母 */
    try {
        foreach ($db->query("SELECT card_id, card_no FROM project_card WHERE project_id=" . (int)$projectId)
                    ->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $tail = strstr((string)$c['card_no'], '-');
            if ($tail === false) continue;
            $db->prepare("UPDATE project_card SET card_no=? WHERE card_id=?")
               ->execute([$new . $tail, (int)$c['card_id']]);
        }
    } catch (Throwable $e) {}
    return ['old' => $old, 'new' => $new];
}

/** 這個性質目前有幾個專案在用（刪除前的守門；含已刪除的，否則還原出來會變孤兒） */
function prj_type_usage(PDO $db, string $code): int
{
    $st = $db->prepare("SELECT COUNT(*) FROM project WHERE project_type=?");
    $st->execute([$code]);
    return (int)$st->fetchColumn();
}

/** 專案生命週期（程序書 §6.6.1 作業流程） */
/**
 * 專案目前階段。**2026-09-22 起改成系統自動判斷，畫面不再讓人選**（使用者指定），
 * 並依指示**取消「籌備」**——專案一建立就已經在規劃了，籌備那一格永遠停在那裡沒人會去改。
 */
const PRJ_PHASES = [
    'planning'    => '規劃',
    'executing'   => '執行',
    'controlling' => '控制',
    'closing'     => '結案',
];

/**
 * 依專案目前的狀態與任務實績推導「目前階段」（唯一實作，畫面與存檔都走這裡）。
 *
 * 規則（刻意只看得到的事實，不另外開欄位讓人手動改）：
 *   結案／終止              → 結案
 *   還沒核准（草稿/退回/送簽）→ 規劃（還在排計畫，工作不可能已經在跑）
 *   已核准但一件實績都沒有   → 規劃
 *   已核准且有實績、還沒做完 → 執行
 *   所有任務都完成、還沒結案 → 控制（收尾驗證，等結案）
 */
function prj_phase_auto(PDO $db, array $prj): string
{
    $st = (string)($prj['status'] ?? '');
    if (in_array($st, ['closed', 'terminated'], true)) return 'closing';
    if (!in_array($st, ['approved'], true)) return 'planning';
    try {
        $q = $db->prepare("SELECT COUNT(*) total,
                                  SUM(CASE WHEN act_start IS NOT NULL OR act_end IS NOT NULL OR progress>0 THEN 1 ELSE 0 END) started,
                                  SUM(CASE WHEN act_end IS NOT NULL OR progress>=100 THEN 1 ELSE 0 END) done
                           FROM project_task WHERE project_id=?");
        $q->execute([(int)$prj['project_id']]);
        $r = $q->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { return 'planning'; }
    $total = (int)($r['total'] ?? 0);
    if ($total === 0)                        return 'planning';
    if ((int)($r['done'] ?? 0) >= $total)    return 'controlling';
    if ((int)($r['started'] ?? 0) > 0)       return 'executing';
    return 'planning';
}

/** 標籤種類（自訂標籤，可按標籤篩選；名稱/顏色全部由使用者維護，不在別處寫死對照表＝鐵律4） */
const PRJ_TAG_KINDS = ['project' => '專案分類', 'goal' => '目標分類', 'task' => '任務分類'];

/** 專案內容欄位（§6.7 專案之規劃；每個欄位各有一組可自訂的常用語句） */
const PRJ_PHRASE_FIELDS = ['purpose' => '專案目的', 'goal_desc' => '專案目標'];

/** 文件檢核項目（key => [顯示名稱, 頁面路徑]） */
const PRJ_DOC_CHECKS = [
    'dev_eval' => ['產品開發評估表',     '/EGsystem/views/TD/td_dev_eval.php'],
    'pfmea'    => ['PFMEA',              '/EGsystem/views/TD/pfmea.php'],
    // SOP／SIP 自 2026-09-21 起有專屬模組，連結直接帶 ?tab= 開在對應的分頁上（使用者交辦）
    'sop'      => ['SOP 作業標準書',     '/EGsystem/views/QA/sop_sip.php?tab=sop'],
    'sip'      => ['SIP 檢驗標準書',     '/EGsystem/views/QA/sop_sip.php?tab=sip'],
    'type_id'  => ['型態識別文件管制表', '/EGsystem/views/TD/type_id_ctrl_doc.php'],
    'ext_doc'  => ['外來文件清單',       '/EGsystem/views/Sales/external_doc_list.php'],
];

/**
 * 每份文件相對於「送首件檢驗」的時序（使用者與 AS 標準確認後定案，2026-08-27）：
 *   before ── 送首件之前就必須有。依據 AS9102／AS9145：首件檢驗(FAI)驗證的就是
 *             「這套製程＋這份文件」能不能做出合格品，PFMEA→控制計畫→SOP／SIP 屬於
 *             AS9145 Phase 3 製程開發，FAI 是 Phase 4；沒有 SIP，首件根本沒有判定依據。
 *   after  ── 首件通過後才建立。型態識別文件管制表記錄的是「這批文件的版本組合」
 *             （AS9100 8.1.2 型態識別），要等文件定下來才鎖得住。
 *   any    ── 不限時點。
 * 使用者決定：文件只做版次管控，不另外分「初版／定版」兩種狀態（單一製程幾乎初版即定案）。
 */
const PRJ_DOC_PHASE = [
    'dev_eval' => 'any',
    'pfmea'    => 'before',
    'sop'      => 'before',
    'sip'      => 'before',
    'type_id'  => 'after',
    'ext_doc'  => 'any',
];

/**
 * 任務狀態（使用者拍板：1~2 天完工的單一製程，不管理時分秒，改用狀態驅動）。
 * 空字串＝未開始，才不會因為新增欄位就把既有資料全部標成某個狀態。
 */
const PRJ_TASK_STATUS = [
    ''         => '未開始',
    'doing'    => '進行中',
    'wait_qc'  => '待檢驗',
    'abnormal' => '異常',
    'done'     => '已完成',
];

/** 首件檢驗結果（含特採＝有條件通過，仍視為通過） */
const PRJ_FAI_RESULTS = ['pass' => '通過', 'aod' => '特採通過', 'fail' => '未通過'];
function prj_fai_is_pass(?string $r): bool { return $r === 'pass' || $r === 'aod'; }

/* ── 上傳檔案的副檔名規則（唯一實作；兩種政策共用同一份清單＝鐵律4）──────────────
   ・可執行／腳本：一律擋（附件放在 NAS 上，點下去就執行了）
   ・壓縮檔：只有「客戶首件確認書」擋。理由是那是要給稽核看的品質紀錄，
     包成壓縮檔等於看不到裡面是什麼、也無法線上預覽；一般佐證附件維持原本行為不變
     （既有資料裡本來就可能有壓縮檔，改成一律擋會讓舊流程突然存不進去）。 */
const PRJ_EXT_EXEC    = ['php','phtml','php3','php4','php5','phps','exe','bat','cmd','com','scr',
                         'js','vbs','vbe','wsf','wsh','ps1','psm1','jar','msi','msp','hta','cpl','dll','sh'];
const PRJ_EXT_ARCHIVE = ['zip','rar','7z','tar','gz','tgz','bz2','tbz','tbz2','xz','txz','z','lzh','lha',
                         'cab','arj','ace','iso','img','dmg'];

/**
 * 檔案副檔名可不可以收。回傳空字串＝可以，否則回傳「為什麼不行」的說明文字。
 * $noArchive=true 時連壓縮檔一起擋（客戶首件確認書用）。
 */
function prj_upload_ext_reason(string $ext, bool $noArchive = false): string
{
    $ext = strtolower(ltrim(trim($ext), '.'));
    if ($ext !== '' && in_array($ext, PRJ_EXT_EXEC, true)) {
        return '不接受可執行檔或腳本檔（.' . $ext . '）';
    }
    if ($noArchive && $ext !== '' && in_array($ext, PRJ_EXT_ARCHIVE, true)) {
        return '不接受壓縮檔（.' . $ext . '）；請直接上傳 PDF 或圖片等看得到內容的檔案';
    }
    return '';
}

const PRJ_SETTING_GROUP = 'PROJECT_MGMT';

/* ══════════════════════════════ Schema ══════════════════════════════ */

function prj_ensure_schema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    $db->exec("CREATE TABLE IF NOT EXISTS project (
        project_id     INT AUTO_INCREMENT PRIMARY KEY,
        project_no     VARCHAR(20) NOT NULL COMMENT '專案代號 7碼：類型1+西元年後2+月2+流水2（例 C260801）',
        project_type   CHAR(1) NOT NULL DEFAULT 'P' COMMENT 'P生產/S服務',
        project_name   VARCHAR(200) NOT NULL,
        customer_id    VARCHAR(11) NULL COMMENT 'customer_list.customer_id',
        customer_name  VARCHAR(100) NULL COMMENT '建立當下快照（顯示一律即時查主檔）',
        owner_id       INT NULL COMMENT '專案負責人（＝程序書的專案主管）user.id',
        owner_name     VARCHAR(60) NULL,
        dept_id        INT NULL COMMENT '主辦部門',
        dept_name      VARCHAR(100) NULL,
        phase          VARCHAR(20) NOT NULL DEFAULT 'initiating' COMMENT 'initiating/planning/executing/controlling/closing',
        status         VARCHAR(20) NOT NULL DEFAULT 'draft' COMMENT 'draft/submitted/approved/rejected/closed/terminated',
        purpose        TEXT NULL COMMENT '專案目的',
        background     TEXT NULL COMMENT '專案時空背景',
        contribution   TEXT NULL COMMENT '對本公司貢獻',
        goal_desc      TEXT NULL COMMENT '專案目標（執行規劃表表頭）',
        plan_date      DATE NULL COMMENT '執行規劃表表頭日期（＝該表業務日期）',
        start_date     DATE NULL COMMENT '專案起日（甘特軸左界）',
        end_date       DATE NULL COMMENT '專案迄日（甘特軸右界）',
        budget         DECIMAL(14,2) NULL COMMENT '核定預算',
        tag_ids        VARCHAR(255) NULL COMMENT 'project_tag.tag_id 逗號串（kind=project）',
        note           TEXT NULL,
        submit_date    DATE NULL COMMENT '送簽業務日期（與 submitted_at 分離，ai-rules/21）',
        submitted_at   DATETIME NULL,
        approved_date  DATE NULL,
        approved_at    DATETIME NULL,
        approver_id    INT NULL, approver_name VARCHAR(60) NULL,
        decide_note    VARCHAR(500) NULL COMMENT '退回原因',
        is_auto        TINYINT NOT NULL DEFAULT 0 COMMENT '1=管理員批次自動簽核',
        close_date     DATE NULL,
        close_summary  TEXT NULL COMMENT '專案總結報告（程序書 §6.9.1 A）',
        source         VARCHAR(20) NOT NULL DEFAULT 'manual' COMMENT 'manual/order（訂單轉專案）',
        is_deleted     TINYINT NOT NULL DEFAULT 0,
        created_by     INT NULL, created_by_name VARCHAR(60) NULL, created_at DATETIME NULL,
        modified_by    INT NULL, modified_at DATETIME NULL,
        UNIQUE KEY uq_no (project_no),
        KEY idx_status (status), KEY idx_phase (phase), KEY idx_cust (customer_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='專案主檔（2-GM-02 專案管理程序）'");

    /* 專案性質（可由管理員維護）。代號是專案代號的第一碼，所以只能一個英文字母、不可重複。 */
    $db->exec("CREATE TABLE IF NOT EXISTS project_type_opt (
        type_code   CHAR(1) NOT NULL PRIMARY KEY COMMENT '專案代號的第一碼（A~Z）',
        type_name   VARCHAR(40) NOT NULL,
        sort_order  INT NOT NULL DEFAULT 0,
        is_active   TINYINT NOT NULL DEFAULT 1 COMMENT '0=停用（既有專案照常顯示，只是新專案不給選）',
        created_by  VARCHAR(60) NULL, created_at DATETIME NULL,
        modified_by VARCHAR(60) NULL, modified_at DATETIME NULL
    ) DEFAULT CHARSET=utf8mb4 COMMENT='專案性質（管理員可維護；代號是專案編號的第一碼）'");
    try {
        // 第一次建表才種預設值；之後完全以資料表為準，不會把管理員刪掉的種回去
        if (!(int)$db->query("SELECT COUNT(*) FROM project_type_opt")->fetchColumn()) {
            $i = 0;
            foreach (PRJ_TYPES as $c => $n) {
                $db->prepare("INSERT IGNORE INTO project_type_opt (type_code, type_name, sort_order, created_by, created_at)
                              VALUES (?,?,?, 'system', NOW())")->execute([$c, $n, ++$i * 10]);
            }
            /* 既有專案用到、但不在預設清單裡的代號（例如舊的 D 開發）一定要補進來並停用——
               不補的話那些專案的性質欄會變空白，而且完全看不出原因。 */
            foreach ($db->query("SELECT DISTINCT project_type FROM project WHERE project_type<>''")
                        ->fetchAll(PDO::FETCH_COLUMN) as $c) {
                $db->prepare("INSERT IGNORE INTO project_type_opt (type_code, type_name, sort_order, is_active, created_by, created_at)
                              VALUES (?,?,?,0,'system', NOW())")->execute([$c, '（舊資料 ' . $c . '）', 900]);
            }
        }
    } catch (Throwable $e) {}

    $db->exec("CREATE TABLE IF NOT EXISTS project_order (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        project_id  INT NOT NULL,
        order_id    INT NOT NULL COMMENT 'order_track.Order_id',
        added_by    VARCHAR(60) NULL, added_at DATETIME NULL,
        UNIQUE KEY uq_order (order_id) COMMENT '一張訂單只能屬於一個專案',
        KEY idx_prj (project_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='專案綁定的訂單（主軸）'");

    /* 專案綁定的出貨單（2026-09-22 使用者要求：「增加綁定出貨單，方便確認資料而已」）。
       刻意只是一條「這張出貨單屬於本專案」的參照：不動 is_list 一個欄位、不影響任何
       出貨/對帳/毛利的既有判定；出貨與訂單的正式分配關係仍然只在 trace_chain_lib 的
       is_order_map（鐵律4：同一件事不要有第二份資料來源）。 */
    $db->exec("CREATE TABLE IF NOT EXISTS project_shipment (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        project_id  INT NOT NULL,
        is_id       INT NOT NULL COMMENT 'is_list.IS_id（出貨明細列）',
        note        VARCHAR(200) NULL,
        added_by    VARCHAR(60) NULL, added_at DATETIME NULL,
        UNIQUE KEY uq_is (project_id, is_id),
        KEY idx_prj (project_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='專案綁定的出貨單（只作確認資料用，不改 is_list）'");

    /* 專案自己綁定的 SOP／SIP 文件（2026-09-23 使用者回報：
       「你沒有提供我 SOP/SIP 可以綁定通用 SOP/SIP 的功能」）。
       原本只有模組設定的「要不要認列通用文件」一個總開關——那是把全公司的通用文件
       一律算進來（每個專案都寫「通用 12 份」），既看不出這個專案到底用哪幾份，
       稽核時也講不出「上下料用的是哪一份 SOP」。使用者的原話是
       「各種都不限定綁定一項（可能上下料是一個 SOP、加工是另一個）」＝
       要逐份挑，所以改成**專案自己綁**：一個料號可以綁好幾份，通用的、綁別的料號的、
       製程的都挑得到。ds_pk=0 代表「整個專案的料號都適用」。
       刻意只存 doc_id 不存標題版次（鐵律4）：文件改名改版時這裡自動跟著變。 */
    $db->exec("CREATE TABLE IF NOT EXISTS project_ss_bind (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        project_id  INT NOT NULL,
        ds_pk       INT NOT NULL DEFAULT 0 COMMENT 'd_setting.d_id；0＝本專案所有料號都適用',
        doc_id      INT NOT NULL COMMENT 'ss_doc.doc_id',
        kind        VARCHAR(8) NOT NULL COMMENT 'sop / sip（由 ss_doc.kind 推導後存下來，只為了查詢方便）',
        note        VARCHAR(200) NULL,
        added_by    VARCHAR(60) NULL, added_at DATETIME NULL,
        UNIQUE KEY uq_bind (project_id, ds_pk, doc_id),
        KEY idx_prj (project_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='專案綁定的 SOP／SIP 文件（含通用文件）'");

    /* 步驟進度回報的佐證附件（2026-09-22 使用者要求：
       「所有需要自行填寫的都要可以上傳附件佐證」）。
       鐵律5：DB 只存檔名，完整路徑一律在讀取當下用目前設定值即時組出來。 */
    $db->exec("CREATE TABLE IF NOT EXISTS project_task_attach (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        project_id  INT NOT NULL,
        task_id     INT NOT NULL,
        filename    VARCHAR(255) NOT NULL COMMENT '落在 NAS 上的實體檔名（不存路徑）',
        orig_name   VARCHAR(255) NOT NULL COMMENT '使用者上傳當下的原始檔名',
        file_size   INT NULL,
        note        VARCHAR(200) NULL,
        uploaded_by INT NULL, uploaded_by_name VARCHAR(60) NULL, uploaded_at DATETIME NULL,
        deleted_at  DATETIME NULL, deleted_by VARCHAR(60) NULL,
        KEY idx_task (task_id), KEY idx_prj (project_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='專案步驟進度回報的佐證附件'");

    $db->exec("CREATE TABLE IF NOT EXISTS project_part (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        project_id  INT NOT NULL,
        ds_pk       INT NOT NULL COMMENT 'd_setting.d_id',
        part_no     VARCHAR(100) NULL COMMENT '建立當下快照',
        source      VARCHAR(10) NOT NULL DEFAULT 'order' COMMENT 'order=由訂單帶出 / manual=手動掛（尚無訂單的開發型專案）',
        note        VARCHAR(200) NULL,
        added_by    VARCHAR(60) NULL, added_at DATETIME NULL,
        UNIQUE KEY uq_item (project_id, ds_pk),
        KEY idx_ds (ds_pk)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='專案料號（訂單自動帶出＋手動補掛）'");

    $db->exec("CREATE TABLE IF NOT EXISTS project_goal (
        goal_id     INT AUTO_INCREMENT PRIMARY KEY,
        project_id  INT NOT NULL,
        goal_name   VARCHAR(300) NOT NULL COMMENT '執行規劃表的「目標」',
        dept_id     INT NULL COMMENT '主辦單位',
        dept_name   VARCHAR(100) NULL,
        tag_ids     VARCHAR(255) NULL,
        sort_order  INT NOT NULL DEFAULT 0,
        KEY idx_prj (project_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='專案目標（2-GM-02-02 表身分組）'");

    $db->exec("CREATE TABLE IF NOT EXISTS project_task (
        task_id      INT AUTO_INCREMENT PRIMARY KEY,
        project_id   INT NOT NULL,
        goal_id      INT NULL,
        task_name    VARCHAR(300) NOT NULL COMMENT '主要任務',
        plan_start   DATE NULL, plan_end DATE NULL COMMENT '預計（列印表的「預計」列）',
        act_start    DATE NULL, act_end  DATE NULL COMMENT '實際（列印表的「實際」列）',
        owner_id     INT NULL, owner_name VARCHAR(60) NULL COMMENT '負責人',
        owner_dept_id INT NULL COMMENT '負責人是以「哪個部門的身分」被指派（先選部門再選人；兼任者靠這欄決定顯示哪個職稱）',
        progress     TINYINT NOT NULL DEFAULT 0 COMMENT '完成百分比 0~100',
        progress_auto TINYINT NOT NULL DEFAULT 1 COMMENT '1=進度仍跟著實際完成日自動算，0=使用者手動改過就不再自動',
        task_kind    VARCHAR(20) NOT NULL DEFAULT '' COMMENT '空=一般任務；fai=送首件檢驗；rca=根本原因分析；delta_fai=差異首件檢驗',
        status_code  VARCHAR(20) NOT NULL DEFAULT '' COMMENT '狀態驅動：空=未開始/doing/wait_qc/abnormal/done',
        is_milestone TINYINT NOT NULL DEFAULT 0 COMMENT '1=里程碑（甘特上畫菱形）',
        tag_ids      VARCHAR(255) NULL,
        note         VARCHAR(300) NULL,
        sort_order   INT NOT NULL DEFAULT 0,
        KEY idx_prj (project_id), KEY idx_goal (goal_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='專案主要任務（2-GM-02-02 表身＋甘特來源）'");

    $db->exec("CREATE TABLE IF NOT EXISTS project_card (
        card_id      INT AUTO_INCREMENT PRIMARY KEY,
        project_id   INT NOT NULL,
        card_no      VARCHAR(30) NULL COMMENT '管理卡編號 專案代號-序號',
        review_date  DATE NOT NULL COMMENT '檢討日期＝該張卡的業務日期',
        status       VARCHAR(20) NOT NULL DEFAULT 'draft' COMMENT 'draft/submitted/approved',
        sign_approve_id INT NULL, sign_approve_name VARCHAR(60) NULL, sign_approve_date DATE NULL, sign_approve_dep TINYINT NOT NULL DEFAULT 0,
        sign_review_id  INT NULL, sign_review_name  VARCHAR(60) NULL, sign_review_date  DATE NULL, sign_review_dep  TINYINT NOT NULL DEFAULT 0,
        sign_maker_id   INT NULL, sign_maker_name   VARCHAR(60) NULL, sign_maker_date   DATE NULL, sign_maker_dep   TINYINT NOT NULL DEFAULT 0,
        is_auto      TINYINT NOT NULL DEFAULT 0,
        submit_date  DATE NULL, submitted_at DATETIME NULL,
        approved_date DATE NULL, approved_at DATETIME NULL,
        decide_note  VARCHAR(500) NULL,
        is_deleted   TINYINT NOT NULL DEFAULT 0,
        created_by   INT NULL, created_by_name VARCHAR(60) NULL, created_at DATETIME NULL,
        modified_by  INT NULL, modified_at DATETIME NULL,
        KEY idx_prj (project_id), KEY idx_date (review_date)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='專案管理卡（2-GM-02-03，一專案多張、每次檢討一張）'");

    $db->exec("CREATE TABLE IF NOT EXISTS project_card_item (
        item_id     INT AUTO_INCREMENT PRIMARY KEY,
        card_id     INT NOT NULL,
        goal_id     INT NULL COMMENT '來源目標（自動帶入用）',
        goal_name   VARCHAR(300) NULL COMMENT '各項目標名稱（帶入當下快照，可覆寫）',
        dept_name   VARCHAR(100) NULL COMMENT '主辦單位',
        owner_name  VARCHAR(60) NULL COMMENT '承辦人',
        baseline    VARCHAR(500) NULL COMMENT '目前應達成基準（由甘特日程自動判定，可覆寫）',
        baseline_auto TINYINT NOT NULL DEFAULT 1 COMMENT '1=仍跟著甘特自動更新，0=使用者已覆寫',
        issue_text  TEXT NULL COMMENT '現階段問題',
        follow_text TEXT NULL COMMENT '後續辦理方法',
        note        VARCHAR(300) NULL,
        on_track    TINYINT NOT NULL DEFAULT 0 COMMENT '1=依計畫進行（一鍵標記，免填問題/辦法）',
        car_id      INT NULL COMMENT '轉開的異常矯正處理單 id（有問題時）',
        sort_order  INT NOT NULL DEFAULT 0,
        KEY idx_card (card_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='專案管理卡項次'");

    $db->exec("CREATE TABLE IF NOT EXISTS project_cosign (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        project_id  INT NOT NULL,
        dept_id     INT NULL, dept_name VARCHAR(100) NULL,
        user_id     INT NULL, user_name VARCHAR(60) NULL COMMENT '實際會簽人（送出時解析，含代理）',
        item_text   VARCHAR(300) NULL COMMENT '審查項目',
        result      VARCHAR(10) NULL COMMENT 'agree/disagree（要先選才能填意見）',
        opinion     VARCHAR(1000) NULL COMMENT '審查意見',
        signed_date DATE NULL, signed_at DATETIME NULL,
        is_delegate TINYINT NOT NULL DEFAULT 0 COMMENT '1=代理人代簽（圖章右下角加「代」）',
        is_auto     TINYINT NOT NULL DEFAULT 0,
        sort_order  INT NOT NULL DEFAULT 0,
        KEY idx_prj (project_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='專案立案會簽（原 2-GM-02-01 的會簽單位表）'");

    $db->exec("CREATE TABLE IF NOT EXISTS project_process (
        id            INT AUTO_INCREMENT PRIMARY KEY,
        project_id    INT NOT NULL,
        ds_pk         INT NULL COMMENT '料號 d_setting.d_id',
        bom           VARCHAR(30) NOT NULL COMMENT 'bom.bom 製令單號',
        bom_ing_fid   INT NOT NULL DEFAULT 0 COMMENT 'bom_ing.bom_ing_fid（識別鍵）',
        bom_sn        INT NULL COMMENT '生產序號（10/20/30…＝加工順序）',
        process_no    INT NULL, process_name VARCHAR(60) NULL,
        maker_id_no   VARCHAR(11) NULL, maker_name VARCHAR(100) NULL,
        sqty          INT NULL,
        outsource_date DATE NULL, return_date DATE NULL,
        qc_check      VARCHAR(30) NULL,
        state         VARCHAR(10) NULL COMMENT 'bom_ing.processing_state',
        note          VARCHAR(300) NULL COMMENT '專案端自己的註記（同步不覆蓋）',
        is_milestone  TINYINT NOT NULL DEFAULT 0 COMMENT '專案端把這道製程設為里程碑',
        sig           VARCHAR(64) NULL COMMENT '同步比對指紋（欄位變動偵測用）',
        synced_at     DATETIME NULL,
        UNIQUE KEY uq_item (project_id, bom, bom_ing_fid),
        KEY idx_prj (project_id), KEY idx_bom (bom)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='專案製程（由已開立 BOM 帶入，只讀不改 BOM 資料）'");

    $db->exec("CREATE TABLE IF NOT EXISTS project_bom_change (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        project_id  INT NOT NULL,
        bom         VARCHAR(30) NULL,
        change_type VARCHAR(20) NOT NULL COMMENT 'bom_added/added/removed/changed',
        detail      VARCHAR(500) NULL,
        detected_at DATETIME NULL,
        acked_by    VARCHAR(60) NULL, acked_at DATETIME NULL,
        KEY idx_prj_ack (project_id, acked_at)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='BOM 製程變更提示（專案管理人需知悉）'");

    $db->exec("CREATE TABLE IF NOT EXISTS project_tag (
        tag_id     INT AUTO_INCREMENT PRIMARY KEY,
        tag_kind   VARCHAR(20) NOT NULL DEFAULT 'project' COMMENT 'project/goal/task',
        tag_name   VARCHAR(60) NOT NULL,
        color      VARCHAR(20) NULL COMMENT '暖色系色碼（ai-rules/10）',
        sort_order INT NOT NULL DEFAULT 0,
        is_active  TINYINT NOT NULL DEFAULT 1,
        UNIQUE KEY uq_kind_name (tag_kind, tag_name)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='專案自訂標籤'");

    // 常用語句（專案目的／專案目標）：使用者可自行新增、修改、刪除，填表時一鍵帶入。
    // 帶入的是「文字」不是 id，所以語句事後被改名或刪掉不影響任何既有專案（故可直接刪、不必比照標籤停用）。
    $phraseExisted = false;
    try { $phraseExisted = (bool)$db->query("SHOW TABLES LIKE 'project_phrase'")->fetchColumn(); } catch (Throwable $e) {}
    $db->exec("CREATE TABLE IF NOT EXISTS project_phrase (
        phrase_id   INT AUTO_INCREMENT PRIMARY KEY,
        field_key   VARCHAR(20) NOT NULL COMMENT 'purpose=專案目的 / goal_desc=專案目標',
        phrase_text VARCHAR(500) NOT NULL COMMENT '語句內容（帶入時直接複製文字）',
        sort_order  INT NOT NULL DEFAULT 0,
        created_by  VARCHAR(60) NULL, created_at DATETIME NULL,
        modified_by VARCHAR(60) NULL, modified_at DATETIME NULL,
        KEY idx_field (field_key, sort_order)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='專案內容常用語句（可自訂，填表時帶入）'");
    // 預設語句只在「這張表是這次才建出來」時寫入；使用者事後刪掉不可以自己長回來
    if (!$phraseExisted) {
        $ins = $db->prepare("INSERT INTO project_phrase (field_key, phrase_text, sort_order, created_by, created_at)
                             VALUES (?,?,?, '系統預設', NOW())");
        $ins->execute(['purpose',   '因應客戶新產品開發需求，針對特定齒輪進行製程之試作與可行性驗證。', 10]);
        $ins->execute(['goal_desc', '順利完成該開發件之齒面精度、尺寸公差驗證。', 10]);
    }

    $db->exec("CREATE TABLE IF NOT EXISTS project_doc_pending (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        target      VARCHAR(20) NOT NULL COMMENT 'dev_eval/type_id/pfmea/ext_doc',
        ds_pk       INT NOT NULL,
        project_id  INT NULL COMMENT '哪個專案偵測出來的',
        status      VARCHAR(10) NOT NULL DEFAULT 'pending' COMMENT 'pending/done/ignored',
        created_by  VARCHAR(60) NULL, created_at DATETIME NULL,
        UNIQUE KEY uq_item (target, ds_pk)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='「有專案但未建立」的待建項目（供四頁偵測合併使用）'");

    // 既有資料庫補欄位（可重複執行）
    prj_ensure_col($db, 'project_task', 'owner_dept_id', "INT NULL COMMENT '負責人所屬部門（先選部門再選人）' AFTER owner_name");
    prj_ensure_col($db, 'project_task', 'progress_auto', "TINYINT NOT NULL DEFAULT 1 COMMENT '1=進度跟著實際完成日自動算' AFTER progress");
    prj_ensure_col($db, 'project_task', 'task_kind', "VARCHAR(20) NOT NULL DEFAULT '' COMMENT 'fai/rca/delta_fai' AFTER is_milestone");
    prj_ensure_col($db, 'project_task', 'status_code', "VARCHAR(20) NOT NULL DEFAULT '' COMMENT '未開始/doing/wait_qc/abnormal/done' AFTER task_kind");
    // 進度回報（2026-09-22 使用者要求：各負責人自己回報各步驟的進度）
    prj_ensure_col($db, 'project_task', 'report_note', "VARCHAR(500) NULL COMMENT '回報說明（例：首件檢驗判定結果）' AFTER status_code");
    prj_ensure_col($db, 'project_task', 'reported_by', "INT NULL COMMENT '最後一次回報的人' AFTER report_note");
    prj_ensure_col($db, 'project_task', 'reported_by_name', "VARCHAR(60) NULL AFTER reported_by");
    prj_ensure_col($db, 'project_task', 'reported_at', "DATETIME NULL AFTER reported_by_name");
    // 回報時採用了哪幾筆自動佐證（使用者要求可多選）：存下來才看得出「這個日期是憑什麼填的」
    /* 流程相依（使用者 2026-09-23：「流程要可以一起或是順序執行」——
       PFMEA／SOP／SIP／開立製令 可以同時做，但「確認加工圖面 → PFMEA」一定要照順序）。
       seq＝接在前面那些步驟之後開始（預設，維持原本的日期串接行為）
       par＝與上一列**同時**開始（同一個平行群組，下一個 seq 步驟要等整組都做完才開始）。 */
    prj_ensure_col($db, 'project_task', 'dep_mode', "VARCHAR(4) NOT NULL DEFAULT 'seq' COMMENT 'seq=順序執行 / par=與上一列同時進行' AFTER sort_order");
    prj_ensure_col($db, 'project_task', 'evidence_json', "TEXT NULL COMMENT '採用的自動佐證清單 [{kind,date,label,ref}]' AFTER reported_at");
    // 使用者 2026-09-23 要求：多製程專案時，FAI／最終檢驗要能指定對應到哪一道製程；
    // FAI 是精確的一道製程（首件檢驗紀錄表按製程各建一張），最終檢驗則是比對「製程大類」
    // （process_type，一個大類底下可能好幾道製程都算），兩種語意不同所以分開存兩欄。
    prj_ensure_col($db, 'project_task', 'link_process_no', "INT NULL COMMENT 'FAI 對應到 process_no.ProcessNo 哪一道製程（多製程專案才需要指定）' AFTER task_kind");
    prj_ensure_col($db, 'project_task', 'link_process_type_id', "INT NULL COMMENT '最終檢驗認列的製程大類 process_type.process_type_id' AFTER link_process_no");
    // 還沒開 BOM 的新專案，負責人可以先手動建立預計製程順序（使用者 2026-09-23 要求）；
    // 手動列 bom='MANUAL'、bom_ing_fid 用遞減負數避免撞到 uq_item(project_id,bom,bom_ing_fid)。
    // BOM 一旦真的同步進來，manual 列不會自動被取代或刪除——那是負責人自己排的預計順序，
    // 交給人自己決定要不要留著對照或手動移除。
    prj_ensure_col($db, 'project_process', 'source', "VARCHAR(10) NOT NULL DEFAULT 'bom' COMMENT 'bom=BOM同步帶入 / manual=負責人手動建立（尚未開BOM）' AFTER note");
    // 專案涵蓋的製程（2026-09-22 使用者要求）：空＝整張 BOM 的所有製程，有值＝只算這幾道
    prj_ensure_col($db, 'project', 'scope_process_no', "VARCHAR(255) NULL COMMENT '專案涵蓋的製程 process_no.ProcessNo 逗號串；空＝整張BOM所有製程' AFTER dept_name");
    // 執行規劃表的檢視方式（甘特／清單）：列印要跟著走，所以存在專案上不是只存在瀏覽器
    prj_ensure_col($db, 'project', 'plan_view', "VARCHAR(10) NOT NULL DEFAULT 'gantt' COMMENT 'gantt=時間軸 / list=清單；列印版跟著它走' AFTER scope_process_no");
    // 甘特刻度也要記在專案上（2026-09-22 使用者回報「刻度都會一直跳掉，我儲存也沒有用」）
    prj_ensure_col($db, 'project', 'plan_scale', "VARCHAR(10) NOT NULL DEFAULT 'week' COMMENT '甘特刻度 day/week/month' AFTER plan_view");
    // 附件標籤要能勾「這個標籤算 SOP／SIP」——比照 is_external_doc／is_photo_album 的既有做法，
    // 不在程式裡寫死標籤名稱（鐵律4：使用者改名或新增標籤時不可失效）
    prj_ensure_col($db, 'quotation_file_categories', 'is_sop', "TINYINT NOT NULL DEFAULT 0 COMMENT '1=這個附件標籤算 SOP 作業標準書'");
    prj_ensure_col($db, 'quotation_file_categories', 'is_sip', "TINYINT NOT NULL DEFAULT 0 COMMENT '1=這個附件標籤算 SIP 檢驗標準書'");

    $db->exec("CREATE TABLE IF NOT EXISTS project_fai (
        fai_id      INT AUTO_INCREMENT PRIMARY KEY,
        project_id  INT NOT NULL,
        seq         INT NOT NULL DEFAULT 1 COMMENT '第幾次送件（未通過可重送，每次留一筆＝AS9102 可追溯）',
        send_date   DATE NULL COMMENT '送件日',
        result      VARCHAR(10) NOT NULL DEFAULT '' COMMENT 'pass 通過／aod 特採通過／fail 未通過／空=尚未判定',
        result_date DATE NULL COMMENT '判定日（通過日）',
        note        VARCHAR(500) NULL COMMENT '未通過原因／特採條件',
        created_by  VARCHAR(60) NULL, created_at DATETIME NULL,
        modified_by VARCHAR(60) NULL, modified_at DATETIME NULL,
        UNIQUE KEY uq_seq (project_id, seq),
        KEY idx_prj (project_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='專案首件檢驗（AS9102 FAI）送件與結果，未通過可重送'");

    /* 客戶首件確認書（2026-10-01 使用者要求）：首件判定通過／特採通過之後要收客戶的書面認可。
       **掛在 fai_id 不是 project_id**——未通過可重送，每一次送件各自有自己的客戶確認書，
       只掛專案的話第 2 次通過時會分不出那份確認書是哪一次的（AS9102 要求可追溯）。
       紙本沒有制式格式，客戶直接在首件報告上簽名認可也算，所以不限定檔案型式、只擋可執行檔與壓縮檔。 */
    $db->exec("CREATE TABLE IF NOT EXISTS project_fai_attach (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        project_id  INT NOT NULL,
        fai_id      INT NOT NULL COMMENT 'project_fai.fai_id＝這份確認書屬於第幾次送件',
        filename    VARCHAR(255) NOT NULL COMMENT '落在 NAS 上的實體檔名（不存路徑＝鐵律5）',
        orig_name   VARCHAR(255) NOT NULL COMMENT '使用者上傳當下的原始檔名',
        file_size   INT NULL,
        note        VARCHAR(200) NULL COMMENT '備註（例：客戶直接在首件報告上簽名認可）',
        uploaded_by INT NULL, uploaded_by_name VARCHAR(60) NULL, uploaded_at DATETIME NULL,
        deleted_at  DATETIME NULL, deleted_by VARCHAR(60) NULL,
        KEY idx_fai (fai_id), KEY idx_prj (project_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='客戶首件確認書（AS9102 首件通過後的客戶書面認可）'");

    // 角色（比照 pfmea_lib 慣例自動建立；名稱之後可在角色管理改，這裡只保證存在）
    foreach ([['project_view', '專案檢閱'], ['project_edit', '專案登錄'], ['project_admin', '專案管理員']] as $r) {
        $st = $db->prepare("SELECT 1 FROM roles WHERE role_code=? AND module='project' LIMIT 1");
        $st->execute([$r[0]]);
        if (!$st->fetchColumn()) {
            $db->prepare("INSERT INTO roles (role_code, role_name, module) VALUES (?,?, 'project')")
               ->execute([$r[0], $r[1]]);
        }
    }
    prjx_ensure_schema($db);
}

/* ══════════════════════════ 使用者與權限 ══════════════════════════ */

function prj_current_user(PDO $db): ?array
{
    $uname = $_SESSION['userName'] ?? '';
    if ($uname === '') return null;
    $st = $db->prepare("SELECT id, user_cname, user_status FROM user WHERE user_uname=?");
    $st->execute([$uname]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function prj_has_role(PDO $db, int $uid, array $codes): bool
{
    if (!$codes) return false;
    $in = implode(',', array_fill(0, count($codes), '?'));
    $st = $db->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.role_id=ur.role_id
                        WHERE ur.user_id=? AND r.module='project' AND r.role_code IN ($in) LIMIT 1");
    $st->execute(array_merge([$uid], $codes));
    if ($st->fetchColumn()) return true;
    $st = $db->prepare("SELECT 1 FROM user_department_position_map m
                        JOIN position_roles pr ON " . RF_PR_JOIN_COND . "
                        JOIN roles r ON r.role_id=pr.role_id
                        WHERE m.user_id=? AND r.module='project' AND r.role_code IN ($in) LIMIT 1");
    $st->execute(array_merge([$uid], $codes));
    return (bool)$st->fetchColumn();
}

/**
 * 權限四級：
 *   canView  專案檢閱   ＝看清單/明細/列印
 *   canEdit  專案登錄   ＝檢閱＋建立/編輯專案、規劃表、管理卡、訂單轉專案、同步 BOM
 *   canAdmin 專案管理員 ＝登錄＋刪除、標籤維護、AS 綁定、模組設定、批次自動簽核
 * 另外「專案負責人」是資料層身分（project.owner_id）：即使只有檢閱角色，也能編輯自己負責的專案。
 */
function prj_perms(PDO $db, ?array $u): array
{
    if (!$u) return ['isAdmin' => false, 'canAdmin' => false, 'canEdit' => false, 'canView' => false, 'uid' => 0, 'uname' => ''];
    $uid = (int)$u['id'];
    $isAdmin = in_array((int)$u['user_status'], [9, 90], true) || $uid === 1;
    if (!$isAdmin) {
        $st = $db->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.role_id=ur.role_id
                            WHERE ur.user_id=? AND r.role_code='admin' AND r.is_system=1 LIMIT 1");
        $st->execute([$uid]);
        $isAdmin = (bool)$st->fetchColumn();
    }
    $canAdmin = $isAdmin || prj_has_role($db, $uid, ['project_admin']);
    $canEdit  = $canAdmin || prj_has_role($db, $uid, ['project_edit']);
    $canView  = $canEdit  || prj_has_role($db, $uid, ['project_view']);
    return ['isAdmin' => $isAdmin, 'canAdmin' => $canAdmin, 'canEdit' => $canEdit, 'canView' => $canView,
            'uid' => $uid, 'uname' => (string)($u['user_cname'] ?? '')];
}

/** 這個人能不能編輯這一筆專案（角色 or 本人是專案負責人） */
function prj_can_edit_project(array $perms, array $prj): bool
{
    if (!empty($perms['canEdit'])) return true;
    return !empty($perms['canView']) && (int)$prj['owner_id'] === (int)$perms['uid'] && (int)$prj['owner_id'] > 0;
}

/* ══════════════════════════ 基本工具 ══════════════════════════ */

/** DB 現在時間（PHP date() 是 UTC，一律取 DB 的，見 CLAUDE.md 踩坑紀錄） */
function prj_db_now(PDO $db): array
{
    $r = $db->query("SELECT NOW() AS dt, CURDATE() AS d")->fetch(PDO::FETCH_ASSOC);
    return ['dt' => $r['dt'], 'date' => $r['d']];
}

/** 本公司全名（列印大標題唯一來源，禁寫死＝ai-rules/16） */
function prj_company_name(PDO $db): string
{
    try {
        $n = $db->query("SELECT customer_full FROM customer_list WHERE is_own_company=1 LIMIT 1")->fetchColumn();
        if ($n) return (string)$n;
    } catch (Throwable $e) {
    }
    return '';
}

/**
 * 專案代號：類型1碼＋西元年後2碼＋月2碼＋流水2碼（程序書 §6.11，例 S170945）
 * 流水碼依「同一類型＋同一年月」遞增 01~99；業務日期優先用傳入日期（補歷史專案時編號才對得起來）。
 */
function prj_next_no(PDO $db, string $type, ?string $bizDate = null, int $excludeId = 0): string
{
    $type = strtoupper(substr(trim($type), 0, 1));
    $types = prj_types($db, true);
    if (!isset($types[$type])) $type = (string)(array_key_first($types) ?: 'C');
    $d  = $bizDate ?: prj_db_now($db)['date'];
    $ts = strtotime((string)$d);
    if ($ts === false) $ts = strtotime(prj_db_now($db)['date']);
    $prefix = $type . date('ym', $ts);
    // 重編自己的號碼時要把自己排除掉，否則同一個月重算會一直往後跳號（內部稽核件號踩過同一個坑）
    $sql = "SELECT project_no FROM project WHERE project_no LIKE ?"
         . ($excludeId > 0 ? " AND project_id<>" . $excludeId : '')
         . " ORDER BY project_no DESC LIMIT 1";
    $st = $db->prepare($sql);
    $st->execute([$prefix . '%']);
    $last = (string)$st->fetchColumn();
    $seq  = $last !== '' ? ((int)substr($last, 5, 2) + 1) : 1;
    if ($seq > 99) $seq = 99;   // 程序書定義流水碼 01~99；滿號要人工處理，不自動改長度
    return $prefix . str_pad((string)$seq, 2, '0', STR_PAD_LEFT);
}

/**
 * 模組設定讀寫（走 system_parameters，比照全站慣例）
 *
 * 兩個一定要照做的地方（都是實測踩出來的，寫錯不會有明顯症狀）：
 *  1. 欄位名是 param_group/param_key/param_value，不是 parameter_*。寫錯的話 get 會被 try/catch 吃掉
 *     而永遠回預設值、save 則直接 500，畫面上看起來就是「按儲存沒反應、設定永遠存不進去」。
 *  2. param_value 的欄位型別是 JSON（不是 varchar/text），所以不能塞 '' 或 '3,5' 這種非 JSON 字串，
 *     否則 MySQL 直接丟 3140 Invalid JSON text。這裡一律寫入時 json_encode、讀出時 json_decode，
 *     讓呼叫端維持原本的「值就是字串」語意，不必每個 key 各自處理。
 */
function prj_setting_get(PDO $db, string $key, string $default = ''): string
{
    try {
        $st = $db->prepare("SELECT param_value FROM system_parameters WHERE param_group=? AND param_key=?");
        $st->execute([PRJ_SETTING_GROUP, $key]);
        $v = $st->fetchColumn();
        if ($v === false || $v === null) return $default;
        // 正常情況存進去的是 json_encode 後的字串；decode 不出字串（別處寫進來的原始 JSON）就用原文
        $d = json_decode((string)$v, true);
        return is_string($d) ? $d : (is_scalar($d) ? (string)$d : (string)$v);
    } catch (Throwable $e) {
        return $default;
    }
}

function prj_setting_save(PDO $db, string $key, string $value, string $desc, string $by): void
{
    $st = $db->prepare("INSERT INTO system_parameters (param_group, param_key, param_value, description, updated_by, updated_at)
                        VALUES (?,?,?,?,?,NOW())
                        ON DUPLICATE KEY UPDATE param_value=VALUES(param_value),
                                                description=VALUES(description),
                                                updated_by=VALUES(updated_by), updated_at=NOW()");
    $st->execute([PRJ_SETTING_GROUP, $key, json_encode($value, JSON_UNESCAPED_UNICODE), $desc, $by]);
}

/* ══════════════════════════ 專案負責人資格（部門×職稱） ══════════════════════════ */
/*
 * 管理員可指定「哪些部門的哪些職稱」才能被指派為專案負責人（模組設定 → 專案負責人資格）。
 * 設定值存 system_parameters(PROJECT_MGMT/owner_scope)，格式 JSON：[{"d":部門id,"p":職稱id}, …]，
 * p=0 代表該部門「全部職稱」。一列都沒設＝不限制（全體在職員工皆可），維持既有行為不動既有資料。
 * 一個人可能兼任多個部門/職稱（user_department_position_map 有多列），只要任一組合命中就算合格。
 */

/** 讀出設定，回傳 [['d'=>int,'p'=>int], …]（已去重、已濾掉不合法值） */
function prj_owner_scope(PDO $db): array
{
    $raw = prj_setting_get($db, 'owner_scope', '');
    return prj_owner_scope_parse($raw);
}

/** 把設定字串解析成乾淨的組合清單（存檔前也用同一支，前後端同規則＝鐵律8） */
function prj_owner_scope_parse(string $raw): array
{
    $arr = json_decode($raw, true);
    if (!is_array($arr)) return [];
    $out = [];
    foreach ($arr as $row) {
        if (!is_array($row)) continue;
        $d = (int)($row['d'] ?? 0);
        $pp = (int)($row['p'] ?? 0);
        if ($d <= 0) continue;                       // 一定要指定部門；職稱可以是 0（全部職稱）
        $out[$d . ':' . $pp] = ['d' => $d, 'p' => $pp];
    }
    // 同一部門若已設「全部職稱」，個別職稱那幾列就是多餘的，收斂掉避免清單越積越長
    foreach ($out as $k => $v) {
        if ($v['p'] !== 0 && isset($out[$v['d'] . ':0'])) unset($out[$k]);
    }
    return array_values($out);
}

/** 依設定算出合格的 user.id 清單；未設定時回 null＝不限制 */
function prj_owner_scope_user_ids(PDO $db): ?array
{
    $scope = prj_owner_scope($db);
    if (!$scope) return null;
    $cond = []; $p = [];
    foreach ($scope as $sc) {
        if ($sc['p'] === 0) { $cond[] = '(m.department_id=?)';                    $p[] = $sc['d']; }
        else                { $cond[] = '(m.department_id=? AND m.position_id=?)'; array_push($p, $sc['d'], $sc['p']); }
    }
    try {
        $st = $db->prepare("SELECT DISTINCT m.user_id FROM user_department_position_map m
                            WHERE " . implode(' OR ', $cond));
        $st->execute($p);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {
        return null;   // 查不出來時寧可不限制，也不要讓整個負責人下拉變空的
    }
}

/**
 * 某人所屬的部門（含兼任），並展開到各部門的子部門。
 * 組織是樹狀的，「資材部的人」在挑人時理應看得到生管／採購／倉管組——
 * 只比單一 id 會把子部門的人判成「不是同部門」（CLAUDE.md 組織綁定那條）。
 */
function prj_user_dept_ids_tree(PDO $db, int $userId): array
{
    if ($userId <= 0) return [];
    try {
        $st = $db->prepare("SELECT DISTINCT department_id FROM user_department_position_map WHERE user_id=?");
        $st->execute([$userId]);
        $own = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) { return []; }
    $out = [];
    foreach ($own as $d) {
        foreach (prj_dept_tree_ids($db, $d) as $x) $out[$x] = true;
    }
    return array_keys($out);
}

/**
 * 可被指派為專案負責人的人員清單（人員本身一律走 people_lib＝ai-rules/08 第五節）。
 *
 * 兩層限制疊起來：
 *  ① 管理員設定的「專案負責人資格」（部門×職稱），未設定＝不限制。
 *  ② 非專案管理員只能挑**自己所屬部門（含兼任，並含各該部門的子部門）內的人**
 *     （2026-08-21 使用者要求）；專案管理員／管理者不受此限，可指派任何人。
 *
 * @param array    $keepIds 即使不合資格也要保留的人（既有專案目前的負責人），
 *                          否則設定改嚴之後，既有專案一打開負責人就變空白、一存檔就被洗掉。
 * @param int|null $actorId 目前操作者；null＝不套用第②層（純粹問「資格」是誰）
 * @param bool     $isAdmin 目前操作者是不是專案管理員
 */
function prj_owner_people(PDO $db, array $keepIds = [], ?int $actorId = null, bool $isAdmin = false): array
{
    $ids  = prj_owner_scope_user_ids($db);                       // null＝資格不限制
    $keep = array_values(array_filter(array_map('intval', $keepIds)));

    if ($actorId !== null && !$isAdmin) {
        $depts = prj_user_dept_ids_tree($db, $actorId);
        if (!$depts) {
            // 沒掛任何部門的人（多半是組織資料未維護）：至少讓他把專案掛在自己名下，不要整個卡死。
            // 「資格」那一層仍然要過，否則這裡列得出來、後端 prj_owner_allowed() 卻擋下來。
            $mine = [$actorId];
            if ($ids !== null && !in_array($actorId, $ids, true)) $mine = [];
            $mine = array_values(array_unique(array_merge($mine, $keep)));
            return $mine ? prj_owner_order_apply($db, eg_people_list($db, ['user_ids' => $mine])) : [];
        }
        $rows = eg_people_list($db, ['dept_ids' => $depts]);
        if ($ids !== null) {
            $allow = array_flip(array_merge($ids, $keep));
            $rows = array_values(array_filter($rows, static fn($r) => isset($allow[(int)$r['id']])));
        }
        // 既有專案的負責人若不在自己部門，仍要保留在清單裡（不然一存檔就被洗掉）
        $have = array_flip(array_map(static fn($r) => (int)$r['id'], $rows));
        $add  = array_values(array_filter($keep, static fn($k) => !isset($have[$k])));
        if ($add) $rows = array_merge($rows, eg_people_list($db, ['user_ids' => $add]));
        return prj_owner_order_apply($db, $rows);
    }

    if ($ids === null) return prj_owner_order_apply($db, eg_people_list($db, []));
    $all = array_values(array_unique(array_merge($ids, $keep)));
    return $all ? prj_owner_order_apply($db, eg_people_list($db, ['user_ids' => $all])) : [];
}

/**
 * 管理員設定的「預設部門」與「該部門底下顯示為負責人的順序」（使用者 2026-09-23 要求）。
 * 預設部門本身只是「順序」設定的作用範圍——被排序的人一定要在這個部門底下才有意義，
 * 不是額外多一層資格限制（資格仍然只看 owner_scope），所以不影響 prj_owner_scope_user_ids()。
 */
function prj_owner_default_dept(PDO $db): int { return (int) prj_setting_get($db, 'owner_default_dept_id', '0'); }

/** 已存的順序（user_id 陣列，由前到後＝優先顯示） */
function prj_owner_order(PDO $db): array
{
    $raw = prj_setting_get($db, 'owner_order', '');
    $a = json_decode($raw, true);
    return is_array($a) ? array_values(array_unique(array_map('intval', $a))) : [];
}

/** 依已存順序把候選名單重排：順序清單裡的人排最前面（依清單順序），其餘維持原本排序 */
function prj_owner_order_apply(PDO $db, array $rows): array
{
    $order = prj_owner_order($db);
    if (!$order) return $rows;
    $rank = array_flip($order);
    $n = count($order);
    usort($rows, static function ($a, $b) use ($rank, $n) {
        $ra = $rank[(int)$a['id']] ?? ($n + (int)$a['id']);
        $rb = $rank[(int)$b['id']] ?? ($n + (int)$b['id']);
        return $ra <=> $rb;
    });
    return $rows;
}

function prj_owner_order_save(PDO $db, int $deptId, array $userIds, string $by): void
{
    prj_setting_save($db, 'owner_default_dept_id', (string)$deptId, '專案負責人預設部門', $by);
    $ids = array_values(array_unique(array_map('intval', $userIds)));
    prj_setting_save($db, 'owner_order', $ids ? json_encode($ids, JSON_UNESCAPED_UNICODE) : '', '專案負責人顯示順序（該部門底下）', $by);
}

/**
 * 這個人現在合不合資格當專案負責人（後端存檔時再驗一次＝鐵律8）。
 * $actorId/$isAdmin 傳進來時會一併檢查「非管理員只能挑自己部門的人」那一層。
 */
function prj_owner_allowed(PDO $db, int $userId, ?int $actorId = null, bool $isAdmin = false): bool
{
    if ($userId <= 0) return false;
    $ids = prj_owner_scope_user_ids($db);
    if ($ids !== null && !in_array($userId, $ids, true)) return false;
    if ($actorId === null || $isAdmin) return true;
    if ($userId === $actorId) return true;                       // 一定可以把專案掛在自己名下
    $depts = prj_user_dept_ids_tree($db, $actorId);
    if (!$depts) return false;
    try {
        $in = implode(',', array_fill(0, count($depts), '?'));
        $st = $db->prepare("SELECT 1 FROM user_department_position_map
                            WHERE user_id=? AND department_id IN ($in) LIMIT 1");
        $st->execute(array_merge([$userId], $depts));
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) { return false; }
}

/** 設定畫面用：把組合清單轉成看得懂的字（部門名／職稱名） */
function prj_owner_scope_labeled(PDO $db): array
{
    $scope = prj_owner_scope($db);
    if (!$scope) return [];
    $dept = []; $pos = [];
    try { foreach ($db->query("SELECT id, name FROM department")->fetchAll(PDO::FETCH_ASSOC) as $r) $dept[(int)$r['id']] = $r['name']; } catch (Throwable $e) {}
    try { foreach ($db->query("SELECT id, name FROM position")->fetchAll(PDO::FETCH_ASSOC) as $r) $pos[(int)$r['id']] = $r['name']; } catch (Throwable $e) {}
    $out = [];
    foreach ($scope as $sc) {
        $out[] = [
            'd'         => $sc['d'],
            'p'         => $sc['p'],
            'dept_name' => $dept[$sc['d']] ?? ('（已刪除的部門 #' . $sc['d'] . '）'),
            'pos_name'  => $sc['p'] === 0 ? '全部職稱' : ($pos[$sc['p']] ?? ('（已刪除的職稱 #' . $sc['p'] . '）')),
        ];
    }
    return $out;
}

/* ══════════════════════════ 標籤 ══════════════════════════ */

function prj_tags_all(PDO $db, ?string $kind = null, bool $activeOnly = true): array
{
    $w = [];
    $p = [];
    if ($kind)       { $w[] = 'tag_kind=?';  $p[] = $kind; }
    if ($activeOnly) { $w[] = 'is_active=1'; }
    $sql = "SELECT tag_id, tag_kind, tag_name, color, sort_order, is_active FROM project_tag";
    if ($w) $sql .= ' WHERE ' . implode(' AND ', $w);
    $sql .= ' ORDER BY tag_kind, sort_order, tag_name';
    $st = $db->prepare($sql);
    $st->execute($p);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** 逗號串 → id 陣列（唯一解析點，避免各處自己 explode 出錯） */
/** 補欄位（欄位已存在就跳過；DDL 會隱式 commit，故一律在 transaction 之外呼叫） */
function prj_ensure_col(PDO $db, string $table, string $col, string $ddl): void
{
    try {
        $st = $db->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
        $st->execute([$col]);
        if (!$st->fetchColumn()) $db->exec("ALTER TABLE `$table` ADD COLUMN `$col` $ddl");
    } catch (Throwable $e) { /* 表還不存在時交給 CREATE TABLE 處理 */ }
}

/**
 * 執行規劃表「負責人」可挑選的部門（模組設定，複選；空陣列＝不限制）。
 * 只存管理員實際勾選的那幾個 id，子部門在使用時才展開（部門樹會變動，展開結果不存檔）。
 */
function prj_task_owner_depts(PDO $db): array
{
    $raw = prj_setting_get($db, 'task_owner_depts', '');
    $out = [];
    foreach (explode(',', $raw) as $v) { $v = (int)trim($v); if ($v > 0) $out[] = $v; }
    return array_values(array_unique($out));
}

/** 部門 id 陣列 → 含所有子孫部門的 id 陣列（組織是樹狀的，只比單一 id 會漏掉底下的組） */
function prj_dept_subtree(PDO $db, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return [];
    static $childMap = null;
    if ($childMap === null) {
        $childMap = [];
        try {
            foreach ($db->query("SELECT id, parent_id FROM department")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $childMap[(int)$r['parent_id']][] = (int)$r['id'];
            }
        } catch (Throwable $e) { $childMap = []; }
    }
    $out = [];
    $queue = $ids;
    $guard = 0;
    while ($queue && $guard++ < 5000) {
        $cur = array_shift($queue);
        if (isset($out[$cur])) continue;
        $out[$cur] = true;
        foreach ($childMap[$cur] ?? [] as $c) $queue[] = $c;
    }
    return array_map('intval', array_keys($out));
}

/**
 * 每個人「所有」的部門×職稱（兼任者會有多列）。
 * eg_people_list() 一人只回一列（職級最高那筆），所以兼任的另一個職務在下拉裡看不到；
 * 「先選部門再選人」要靠這份才能把人列在正確的部門底下、並顯示該部門的職稱。
 * $userIds 一律傳 eg_people_list() 回來的 id（在職判定、離職排除都以那支為準，不在這裡另寫一套）。
 */
function prj_people_posts(PDO $db, array $userIds): array
{
    $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
    if (!$userIds) return [];
    $in = implode(',', $userIds);
    $sql = "SELECT m.user_id, m.department_id AS dept_id, d.name AS dept_name,
                   COALESCE(d.sort_order, 999) AS dept_sort,
                   m.position_id, p.name AS position_name, COALESCE(p.sort_order, 999) AS position_sort,
                   m.is_main
            FROM user_department_position_map m
            LEFT JOIN department d ON d.id = m.department_id
            LEFT JOIN position   p ON p.id = m.position_id
            WHERE m.user_id IN ($in)
            ORDER BY dept_sort, position_sort, m.user_id";
    $rows = [];
    try { $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { return []; }
    foreach ($rows as &$r) {
        $r['user_id']       = (int)$r['user_id'];
        $r['dept_id']       = (int)$r['dept_id'];
        $r['dept_sort']     = (int)$r['dept_sort'];
        $r['position_id']   = $r['position_id'] === null ? null : (int)$r['position_id'];
        $r['position_sort'] = (int)$r['position_sort'];
        $r['is_main']       = (int)$r['is_main'];
        $r['dept_name']     = $r['dept_name'] ?: '';
        $r['position_name'] = $r['position_name'] ?: '';
    }
    unset($r);
    return $rows;
}

/* ══════════════════════ 預計日程的「工作天數」 ══════════════════════
   定義（執行規劃表專用，兩個方向都以這裡為準）：
     預計開始當天算第 1 天，之後只算工作日；週六日與休假日(s)不算、補班日(m)算。
     所以「工作天數 1」＝當天來回，預計完成日就等於預計開始日。
   行事曆一律走 car_holiday_sets()（＝views/pages/calendar.php 的 evenement＋event_category.day_type），
   不可改用 calendar_workday（該表有誤）。前端有一份同規則的即時計算，判定資料由 meta 的 workday 帶下去，
   避免兩邊各自維護一份行事曆。 */

/** 預計開始 + 工作天數 → 預計完成日（days<=1 時回傳開始日本身） */
function prj_plan_end_by_days(PDO $db, string $start, int $days): string
{
    $cur = strtotime(substr($start, 0, 10));
    if ($cur === false) return substr($start, 0, 10);
    $left = $days - 1;                       // 開始日已經算第 1 天
    if ($left <= 0) return date('Y-m-d', $cur);
    $sets = car_holiday_sets($db);
    $guard = 0;
    while ($left > 0 && $guard++ < 4000) {
        $cur = strtotime('+1 day', $cur);
        $key = date('Y-m-d', $cur);
        $dow = (int)date('w', $cur);
        $isWeekend = ($dow === 0 || $dow === 6);
        if (isset($sets['makeups'][$key]) || (!$isWeekend && !isset($sets['holidays'][$key]))) $left--;
    }
    return date('Y-m-d', $cur);
}

/** 預計開始～預計完成 → 工作天數（同一天＝1；完成早於開始＝0，代表算不出來） */
function prj_plan_days(PDO $db, string $start, string $end): int
{
    $s = substr($start, 0, 10);
    $e = substr($end, 0, 10);
    if ($s === '' || $e === '' || $e < $s) return 0;
    return car_working_days_between($db, $s, $e) + 1;   // 開始日本身算 1 天
}

/**
 * 這一天之後的第一個工作日（＝「順序」步驟的下一步從哪天開始）。
 * 「順序」的語意是「前面那一步做完之後才開始」，而工作天數是**開始日當天算第 1 天**，
 * 所以前一步的完成日那一整天是被它佔住的，下一步只能從再下一個工作日起算
 * （前端 planNextWorkday() 是同一套規則的即時版）。
 */
function prj_plan_next_workday(PDO $db, string $date): string
{
    $cur = strtotime(substr($date, 0, 10));
    if ($cur === false) return substr($date, 0, 10);
    $sets = car_holiday_sets($db);
    $guard = 0;
    while ($guard++ < 400) {
        $cur = strtotime('+1 day', $cur);
        $key = date('Y-m-d', $cur);
        $dow = (int)date('w', $cur);
        $isWeekend = ($dow === 0 || $dow === 6);
        if (isset($sets['makeups'][$key]) || (!$isWeekend && !isset($sets['holidays'][$key]))) break;
    }
    return date('Y-m-d', $cur);
}

/** 給前端即時計算用的行事曆（休假日／補班日；資料量只有幾十筆，隨 meta 帶下去即可） */
function prj_workday_sets(PDO $db): array
{
    $sets = car_holiday_sets($db);
    return [
        'holidays' => array_keys($sets['holidays']),
        'makeups'  => array_keys($sets['makeups']),
    ];
}

/**
 * 狀態驅動的推導：狀態與「實際完成日」互相對齊，避免兩邊各說各話。
 *   選了「已完成」→ 實際完成日沒填就補今天；
 *   填了實際完成日 → 狀態自動變「已完成」；
 *   狀態退回非完成 → 清掉實際完成日（否則進度會卡在 100%）。
 * 回傳 [status_code, act_end]。
 */
function prj_task_status_sync(string $status, ?string $actEnd, string $today): array
{
    if (!isset(PRJ_TASK_STATUS[$status])) $status = '';
    $actEnd = trim((string)$actEnd) ?: null;
    if ($status === 'done') {
        if (!$actEnd) $actEnd = $today;
    } elseif ($actEnd) {
        $status = 'done';
    }
    return [$status, $actEnd];
}

/**
 * 任務進度自動判定（使用者拍板 2026-08-26）：
 *   還跟著自動（progress_auto=1）時 ── 填了實際完成日＝100%，否則 0%。
 *   使用者一旦自己動手改過進度，progress_auto 就變 0、之後一律以他填的為準（比照管理卡的「目前應達成基準」）。
 * 前端有一份同規則的即時計算，存檔時後端再算一次，不採信前端送來的數字（鐵律8）。
 */
function prj_task_progress_auto(array $t): int
{
    return trim((string)($t['act_end'] ?? '')) !== '' ? 100 : 0;
}

/**
 * 專案整體進度＝各任務進度依「預計工作天數」加權平均（使用者拍板）。
 * 用簡單平均的話，20 天的大任務跟 1 天的小任務權重一樣，做完大任務只前進 50% 不合現場認知。
 * 沒填預計起迄日的任務權重算 1 天（否則整條會被沒排日程的任務洗掉）。
 */
function prj_progress(PDO $db, int $projectId): int
{
    $st = $db->prepare("SELECT progress, plan_start, plan_end FROM project_task WHERE project_id=?");
    $st->execute([$projectId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return 0;
    $sum = 0.0; $w = 0.0;
    foreach ($rows as $r) {
        $d = prj_plan_days($db, (string)($r['plan_start'] ?? ''), (string)($r['plan_end'] ?? ''));
        if ($d <= 0) $d = 1;
        $sum += (float)$r['progress'] * $d;
        $w   += $d;
    }
    return $w > 0 ? (int)round($sum / $w) : 0;
}

/**
 * 「實際開始／實際完成」現在可不可以填＝專案立案核准之後才可以（使用者拍板 2026-08-25）。
 * 還在草稿／送簽中／被退回的專案只排預計日程，實際日期留到核准後執行時才填。
 */
function prj_act_dates_open(?array $prj): bool
{
    if (prj_is_retro($prj)) return true;      // 出貨後彙整：只填實際日期
    return in_array((string)($prj['status'] ?? ''), ['approved', 'closed'], true);
}

/**
 * 任務「狀態」欄什麼時候才開放（使用者拍板 2026-08-27）：
 * 送簽之前（草稿／已退回）專案還沒正式成案，工作不可能已經在跑，
 * 所以狀態一律是「未開始」且不可修改——前端整欄不顯示，這裡是後端的同一道規則（鐵律8）。
 */
function prj_task_status_open(?array $prj): bool
{
    if (prj_is_retro($prj)) return true;
    return in_array((string)($prj['status'] ?? ''), ['submitted', 'approved', 'closed', 'terminated'], true);
}

/**
 * 「編排」（目標與主要任務的名稱／預計日程／負責人／增刪列）鎖不鎖＝專案是否已送簽
 * （使用者拍板 2026-09-23，前端 planLocked() 同一套規則）。送出去的排程就是對外承諾的日程，
 * 簽完再改等於簽的跟現在看到的不是同一份，所以送簽之後只有管理員能按「解鎖編排」暫時打開。
 * 這支是後端同規則再擋一次（鐵律8）——前端只是把編輯器藏起來，plan_save 本身原本沒擋，
 * 任何有編輯權的人直打 API 一樣能改到已送簽的排程，等於「解鎖編排」的管理員限制形同虛設。
 */
function prj_plan_locked(?array $prj): bool
{
    $st = (string)($prj['status'] ?? '');
    return $st !== '' && $st !== 'draft' && $st !== 'rejected';
}

/* ══════════════════════ 首件檢驗（AS9102 FAI） ══════════════════════ */

/**
 * 這個專案的所有送件紀錄（第 1 次、第 2 次…；未通過可重送，全部留著）。
 * $withAttach=true 會多帶每一次的客戶首件確認書清單（**只多一次查詢**，不是逐列各查一次）。
 * 預設關閉是刻意的：prj_fai_pass_date() 這種只要日期的呼叫端不必為了附件多打一次 DB。
 */
function prj_fai_list(PDO $db, int $projectId, bool $withAttach = false): array
{
    try {
        $st = $db->prepare("SELECT * FROM project_fai WHERE project_id=? ORDER BY seq");
        $st->execute([$projectId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
    if ($withAttach && $rows) {
        $map = prj_fai_attach_map($db, $projectId);
        foreach ($rows as &$r) $r['attaches'] = $map[(int)$r['fai_id']] ?? [];
        unset($r);
    }
    return $rows;
}

/** 首件通過日（最後一次判定為通過／特採通過的日期）；還沒通過回 null＝文件閘門用 */
function prj_fai_pass_date(PDO $db, int $projectId): ?string
{
    foreach (array_reverse(prj_fai_list($db, $projectId)) as $r) {
        if (prj_fai_is_pass((string)$r['result'])) {
            return (string)($r['result_date'] ?: $r['send_date']) ?: null;
        }
    }
    return null;
}

/* ── 客戶首件確認書（首件通過後的客戶書面認可）────────────────────────────────
   使用者 2026-10-01 要求：首件檢驗判定「通過」或「特採通過」之後，要收客戶的首件確認書。
   沒有制式格式——客戶直接在我們的首件報告上簽名認可也算，所以不限定檔案型式。
   拍板的強制程度：**紅字提醒＋擋下專案結案**（不擋「判定為通過」，因為客戶的回覆
   通常是判定之後幾天才到，連判定都擋會讓通過日期登錄不了、連帶卡住型態識別文件管制表的閘門）。 */

/**
 * 客戶首件確認書的實體資料夾（鐵律5：DB 只存檔名，路徑讀取當下才組）。
 * 管理員沒有另外指定時＝與專案其他附件同一個資料夾，所以不設定也能正常運作。
 */
function prj_fai_attach_dir(PDO $db, bool $ensure = true): string
{
    require_once __DIR__ . '/attach_lib.php';
    $dir = '';
    try {
        $st = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key='project_fai_attach_dir'");
        $st->execute();
        $v = $st->fetchColumn();
        if ($v !== false && trim((string)$v) !== '') $dir = trim((string)$v);
    } catch (Throwable $e) {}
    if ($dir === '') return prj_attach_dir($db, $ensure);   // 沒指定＝沿用專案附件資料夾
    if (!preg_match('#[/\\]$#', $dir)) $dir .= (strpos($dir, '\\') !== false ? '\\' : '/');
    if ($ensure) eg_attach_ensure_dir($dir);
    return $dir;
}

/**
 * 模組設定畫面要顯示的附件資料夾狀態：目前「設定值」與「實際會存到哪」各一份。
 * 一定要兩個都給——留空是合法的（代表用預設），只顯示設定值的話畫面上就是兩個空白欄位，
 * 管理員完全不知道檔案到底落在哪裡。
 */
function prj_attach_dir_meta(PDO $db): array
{
    require_once __DIR__ . '/attach_lib.php';
    $raw = ['project_attach_dir' => '', 'project_fai_attach_dir' => ''];
    try {
        $st = $db->query("SELECT setting_key, setting_value FROM system_settings
                          WHERE setting_key IN ('project_attach_dir','project_fai_attach_dir')");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $raw[(string)$r['setting_key']] = trim((string)$r['setting_value']);
    } catch (Throwable $e) {}
    return [
        'task'          => $raw['project_attach_dir'],
        'fai'           => $raw['project_fai_attach_dir'],
        'task_effective'=> prj_attach_dir($db, false),
        'fai_effective' => prj_fai_attach_dir($db, false),
        'root'          => eg_attach_root($db),
    ];
}

/** 某一次送件的客戶首件確認書清單 */
function prj_fai_attaches(PDO $db, int $faiId): array
{
    try {
        $st = $db->prepare("SELECT id, fai_id, filename, orig_name, file_size, note,
                                   uploaded_by_name, uploaded_at
                            FROM project_fai_attach WHERE fai_id=? AND deleted_at IS NULL ORDER BY id");
        $st->execute([$faiId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
}

/** 整個專案的客戶首件確認書，依 fai_id 分組（一次查完，避免逐次送件各打一次 DB） */
function prj_fai_attach_map(PDO $db, int $projectId): array
{
    $out = [];
    try {
        $st = $db->prepare("SELECT id, fai_id, filename, orig_name, file_size, note,
                                   uploaded_by_name, uploaded_at
                            FROM project_fai_attach WHERE project_id=? AND deleted_at IS NULL ORDER BY id");
        $st->execute([$projectId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['fai_id']][] = $r;
    } catch (Throwable $e) {}
    return $out;
}

/**
 * 「首件通過了沒有？客戶確認書收到了沒有？」——畫面提示、結案閘門與列印都用這一支（唯一實作）。
 *
 * 回傳：
 *   passed    已經有判定為通過／特採通過的送件
 *   fai_id    那一次送件的 id（要把確認書掛上去的對象）
 *   seq       第幾次送件        result 通過或特採通過
 *   pass_date 通過日
 *   count     已上傳幾份確認書
 *   need      已通過但一份都還沒上傳＝要補件（結案閘門看的就是這一個）
 */
function prj_fai_confirm_status(PDO $db, int $projectId): array
{
    $out = ['passed' => false, 'fai_id' => 0, 'seq' => 0, 'result' => '',
            'pass_date' => null, 'count' => 0, 'need' => false];
    foreach (array_reverse(prj_fai_list($db, $projectId)) as $r) {
        if (!prj_fai_is_pass((string)$r['result'])) continue;
        $out['passed']    = true;
        $out['fai_id']    = (int)$r['fai_id'];
        $out['seq']       = (int)$r['seq'];
        $out['result']    = (string)$r['result'];
        $out['pass_date'] = (string)($r['result_date'] ?: $r['send_date']) ?: null;
        $out['count']     = count(prj_notices($db, $projectId));   // 2026-12-30：改看客戶告知紀錄
        $out['need']      = ($out['count'] === 0);
        break;
    }
    return $out;
}

/**
 * 確保這個專案有那一列固定的「送首件檢驗」任務（使用者拍板：做成規劃表裡的固定任務列）。
 * 掛在第一個目標底下；沒有任何目標時不建立（規劃表都還沒開始編排，硬塞會出現孤兒列）。
 */
function prj_fai_ensure_task(PDO $db, int $projectId): int
{
    try {
        $st = $db->prepare("SELECT task_id FROM project_task WHERE project_id=? AND task_kind='fai' LIMIT 1");
        $st->execute([$projectId]);
        $tid = (int)$st->fetchColumn();
        if ($tid) return $tid;

        $st = $db->prepare("SELECT goal_id FROM project_goal WHERE project_id=? ORDER BY sort_order, goal_id LIMIT 1");
        $st->execute([$projectId]);
        $gid = (int)$st->fetchColumn();
        if (!$gid) return 0;

        $st = $db->prepare("SELECT COALESCE(MAX(sort_order),0)+1 FROM project_task WHERE project_id=? AND goal_id=?");
        $st->execute([$projectId, $gid]);
        $sort = (int)$st->fetchColumn();

        $db->prepare("INSERT INTO project_task (project_id, goal_id, task_name, task_kind, progress, progress_auto, sort_order)
                      VALUES (?,?,'試作與首件檢驗（FAI）','fai',0,1,?)")->execute([$projectId, $gid, $sort]);
        return (int)$db->lastInsertId();
    } catch (Throwable $e) { return 0; }
}

/**
 * 首件未通過時，自動補上 AS9102 要求的兩個後續環節（使用者指定，不另做表單）：
 *   rca       根本原因分析與矯正措施（畫面上提供連到既有「異常矯正單」的超連結）
 *   delta_fai 差異首件檢驗（矯正後只驗有變動的特性）
 * 掛在首件那一列的後面；已經存在就不重複建立。首件改回通過時不刪除
 * ——那兩筆是實際發生過的事，AS9102 要求可追溯。
 */
function prj_fai_ensure_followup(PDO $db, int $projectId): int
{
    $n = 0;
    try {
        $st = $db->prepare("SELECT task_id, goal_id, sort_order FROM project_task
                            WHERE project_id=? AND task_kind='fai' LIMIT 1");
        $st->execute([$projectId]);
        $fai = $st->fetch(PDO::FETCH_ASSOC);
        if (!$fai) return 0;

        foreach ([['rca', '根本原因分析與矯正措施'], ['delta_fai', '差異首件檢驗（Delta FAI）']] as $i => $kv) {
            $st = $db->prepare("SELECT 1 FROM project_task WHERE project_id=? AND task_kind=? LIMIT 1");
            $st->execute([$projectId, $kv[0]]);
            if ($st->fetchColumn()) continue;
            $db->prepare("INSERT INTO project_task (project_id, goal_id, task_name, task_kind, status_code,
                                progress, progress_auto, sort_order)
                          VALUES (?,?,?,?,'',0,1,?)")
               ->execute([$projectId, $fai['goal_id'], $kv[1], $kv[0], (int)$fai['sort_order'] + $i + 1]);
            $n++;
        }
    } catch (Throwable $e) {}
    return $n;
}

/**
 * AS9100 標準流程範本（使用者提供：1~2 天完工的單一航太加工製程，100% 客供半成品，
 * 防偽冒重點在防混料；工程文件多為沿用舊版）。
 * 回傳 [目標名稱 => [任務…]]；任務給 kind 的會對應到系統固定環節。
 */
function prj_seed_template_default(): array
{
    return [
        '階段 1：前置審查與準備' => [
            ['name' => '確認是否有治具'],
            ['name' => '確認可加工精度符合要求'],
            ['name' => '製作加工圖面'],
            // PFMEA／SOP／SIP 分三列：負責部門不同（使用者指定）
            ['name' => '確認現行文件適用性：PFMEA'],
            ['name' => '確認現行文件適用性：SOP'],
            ['name' => '確認現行文件適用性：SIP'],
            ['name' => '開立製令'],
        ],
        '階段 2：備料與首件驗證' => [
            ['name' => '客供品點交與防混料確認：數量與料號核對'],
            ['name' => '客供品點交與防混料確認：批號／流程卡綁定'],
            ['name' => '架機與修砂'],
            ['name' => '試作與首件檢驗（FAI）', 'kind' => 'fai'],
        ],
        '階段 3：批量生產與結案' => [
            ['name' => '整批加工完成與最終檢驗結案'],
        ],
    ];
}

/**
 * 目前實際要帶入的標準流程（管理員可在「模組設定 → 執行規劃表標準流程範本」改）。
 * 沒設定過就用上面那份內建預設；管理員按「還原預設」就是把設定值清空、回到內建那份
 * （＝內建這份是預設值不是第二份對照表，改設定不會有兩邊走鐘的問題＝鐵律4）。
 *
 * 資料形狀（存成 JSON）：
 *   [ ['goal'=>階段名稱, 'dept_id'=>主辦單位, 'tasks'=>[ ['name'=>步驟, 'kind'=>'', 'dept_id'=>預設負責部門, 'owner_id'=>預設負責人, 'days'=>預設工作天數] … ] ] … ]
 * 內建預設也一律轉成同一種形狀，呼叫端只要認得這一種。
 */
/** 範本清單：'' ＝原標準流程、'short' ＝短交期單一製程 */
const PRJ_SEED_TEMPLATES = ['' => '標準流程', 'short' => '短交期單製程'];

/** 步驟名稱是範本固定的、但佐證種類不可靠名稱猜（「訂單與圖面審查」含「圖面」會被當成圖面附件），一律用 kind */
const PRJ_TASK_KINDS = ['fai' => '首件', 'rca' => 'RCA', 'delta_fai' => '差異首件',
                        'review' => '事前審查', 'docs' => '文件確認', 'massqc' => '量產與檢驗', 'notice_ship' => '告知與出貨',
                        'mass' => '加工', 'finalqc' => '檢驗'];

function prj_seed_short_default(): array
{
    return ['短交期單製程' => [
        // role＝負責部門的組織角色綁定鍵（org_role_lib），不寫死部門 id
        ['name' => '訂單審查', 'kind' => 'review', 'role' => 'sales_dept'],
        ['name' => '圖面審查', 'kind' => 'review', 'role' => 'rd_dept'],
        ['name' => '文件確認：PFMEA', 'kind' => 'docs', 'role' => 'rd_dept'],
        ['name' => '文件確認：SOP', 'kind' => 'docs', 'role' => 'prod_dept'],
        ['name' => '文件確認：SIP', 'kind' => 'docs', 'role' => 'qc_dept'],
        ['name' => '首件', 'kind' => 'fai', 'role' => 'prod_dept'],
        ['name' => '加工', 'kind' => 'mass', 'role' => 'prod_dept'],
        ['name' => '檢驗', 'kind' => 'finalqc', 'role' => 'qc_dept'],
        ['name' => '告知客戶並出貨', 'kind' => 'notice_ship', 'role' => 'sales_dept'],
    ]];
}

function prj_seed_template(?PDO $db = null, string $key = ''): array
{
    if ($db) {
        $rows = prj_seed_template_rows($db, $key);
        if ($rows) return $rows;
    }
    $out = [];
    foreach (($key === 'short' ? prj_seed_short_default() : prj_seed_template_default()) as $goal => $tasks) {
        $ts = [];
        foreach ($tasks as $t) {
            $ts[] = ['name' => $t['name'], 'kind' => (string)($t['kind'] ?? ''),
                     'dept_id' => ($db && !empty($t['role'])) ? (int)eg_org_dept($db, $t['role']) : 0, 'owner_id' => 0,
                     'days' => (int)($t['days'] ?? 0)];
        }
        $out[] = ['goal' => $goal, 'dept_id' => 0, 'tasks' => $ts];
    }
    return $out;
}

/** 設定裡存的範本（沒設定過回空陣列）；壞掉的 JSON 一律當成沒設定，不讓帶入功能整個掛掉 */
function prj_seed_template_rows(PDO $db, string $key = ''): array
{
    $raw = trim((string)prj_setting_get($db, $key === 'short' ? 'seed_template_short' : 'seed_template', ''));
    if ($raw === '') return [];
    $arr = json_decode($raw, true);
    return is_array($arr) ? prj_seed_template_normalize($arr) : [];
}

/**
 * 範本正規化（存檔與讀取共用同一份規則，兩邊不會走鐘）：
 * 階段名稱與步驟名稱都必填才留下來；kind 只認得 fai/rca/delta_fai，
 * 而且 fai（試作與首件檢驗）**最多只能有一列**——它是系統固定環節，兩列會變成兩張首件。
 */
function prj_seed_template_normalize(array $arr): array
{
    $out = []; $faiUsed = false;
    foreach ($arr as $g) {
        if (!is_array($g)) continue;
        $gname = trim((string)($g['goal'] ?? ''));
        if ($gname === '') continue;
        $tasks = [];
        foreach ((array)($g['tasks'] ?? []) as $t) {
            if (!is_array($t)) continue;
            $tname = trim((string)($t['name'] ?? ''));
            if ($tname === '') continue;
            $kind = (string)($t['kind'] ?? '');
            if (!isset(PRJ_TASK_KINDS[$kind])) $kind = '';
            if ($kind === 'fai') { if ($faiUsed) $kind = ''; else $faiUsed = true; }
            /* 預設工作天數（使用者 2026-09-30 拍板：每一步預設幾天由管理員在範本逐步設定）。
               0＝沒設定，帶入時一律視同 1 天；上限比照規劃表的天數欄（999）。 */
            $tasks[] = ['name' => mb_substr($tname, 0, 120), 'kind' => $kind,
                        'dept_id' => (int)($t['dept_id'] ?? 0), 'owner_id' => (int)($t['owner_id'] ?? 0),
                        'days' => max(0, min(999, (int)($t['days'] ?? 0)))];
        }
        if (!$tasks) continue;
        $out[] = ['goal' => mb_substr($gname, 0, 120), 'dept_id' => (int)($g['dept_id'] ?? 0), 'tasks' => $tasks];
    }
    return $out;
}

/**
 * 把標準流程建進這個專案。已經有目標時不覆蓋，只補上「還沒有的目標」
 * （使用者可能已經自己編排過，硬蓋會把人家排好的日程洗掉）。
 * 回傳新增的目標數與任務數。
 */
/** 部門 id → [id, 名稱]；查不到（已刪除）就當成沒設定 */
function prj_seed_dept(PDO $db, int $deptId): array
{
    if ($deptId <= 0) return [null, ''];
    $st = $db->prepare("SELECT name FROM department WHERE id=?");
    $st->execute([$deptId]);
    $n = $st->fetchColumn();
    return $n === false ? [null, ''] : [$deptId, (string)$n];
}

/** 範本上的預設負責部門／負責人 → 寫進任務用的四個值（人已離職或查不到就只留部門） */
function prj_seed_owner(PDO $db, int $deptId, int $userId): array
{
    [$dId, $dName] = prj_seed_dept($db, $deptId);
    $uId = null; $uName = '';
    if ($userId > 0) {
        $st = $db->prepare("SELECT user_cname FROM user WHERE id=? AND state<>0 AND state<>90");
        $st->execute([$userId]);
        $n = $st->fetchColumn();
        if ($n !== false) { $uId = $userId; $uName = (string)$n; }
    }
    if (!$uId) $dId = $dId ?: null;
    return [$dId, $dName, $uId, $uName];
}

function prj_seed_apply(PDO $db, int $projectId, string $tplKey = ''): array
{
    $addG = 0; $addT = 0;
    $st = $db->prepare("SELECT goal_name FROM project_goal WHERE project_id=?");
    $st->execute([$projectId]);
    $exists = array_map(static fn($v) => (string)$v, $st->fetchAll(PDO::FETCH_COLUMN));

    $st = $db->prepare("SELECT COALESCE(MAX(sort_order),-1)+1 FROM project_goal WHERE project_id=?");
    $st->execute([$projectId]);
    $gsort = (int)$st->fetchColumn();

    /* 帶入的同時就把預計日程排好（使用者 2026-09-30：第一次下訂的案子系統沒有任何紀錄可以帶，
       至少要能自動算出後續日期，而且**換階段也要接著算**）。
       起算點：這個專案原本已經排到的最後一天（沒有就用專案起日）；每一步的天數取範本設定，
       沒設就算 1 天；下一步從前一步完成日的**次一個工作日**開始（＝prj_plan_next_workday）。 */
    $prj0    = prj_get($db, $projectId);
    $projSt  = prj_is_retro($prj0) ? '' : trim((string)($prj0['start_date'] ?? ''));   // 彙整專案不排預計日
    $st = $db->prepare("SELECT MAX(plan_end) FROM project_task WHERE project_id=?");
    $st->execute([$projectId]);
    $cursor = prj_is_retro($prj0) ? '' : (string)($st->fetchColumn() ?: '');

    foreach (prj_seed_template($db, $tplKey) as $g) {
        $goalName = (string)$g['goal'];
        $tasks    = $g['tasks'];
        if (in_array($goalName, $exists, true)) continue;
        [$gDeptId, $gDeptName] = prj_seed_dept($db, (int)($g['dept_id'] ?? 0));
        $db->prepare("INSERT INTO project_goal (project_id, goal_name, dept_id, dept_name, sort_order) VALUES (?,?,?,?,?)")
           ->execute([$projectId, $goalName, $gDeptId, $gDeptName, $gsort++]);
        $gid = (int)$db->lastInsertId();
        $addG++;
        $tsort = 0;
        foreach ($tasks as $t) {
            $kind = (string)($t['kind'] ?? '');
            /* 這一步的預計起迄（範本天數；跨階段一路接下去，$cursor 不會因為換階段而歸零） */
            $days = max(1, (int)($t['days'] ?? 0));
            $pStart = ($cursor === '') ? $projSt : prj_plan_next_workday($db, $cursor);
            $pEnd   = ($pStart !== '') ? prj_plan_end_by_days($db, $pStart, $days) : '';
            if ($pEnd !== '' && $pEnd > (string)$cursor) $cursor = $pEnd;
            if ($kind === 'fai') {
                // 首件那一列是系統固定環節：已經存在就搬過來改名，不要變成兩列
                $q = $db->prepare("SELECT task_id FROM project_task WHERE project_id=? AND task_kind='fai' LIMIT 1");
                $q->execute([$projectId]);
                $tid = (int)$q->fetchColumn();
                if ($tid) {
                    // 順便補上範本指定的預設負責人與預計日程（只補空的，不覆蓋已經指派好的人與排好的日期）
                    [$fD, , $fU, $fN] = prj_seed_owner($db, (int)($t['dept_id'] ?? 0), (int)($t['owner_id'] ?? 0));
                    $db->prepare("UPDATE project_task SET goal_id=?, task_name=?, sort_order=?,
                                        owner_dept_id=COALESCE(owner_dept_id,?),
                                        owner_id=COALESCE(owner_id,?),
                                        owner_name=CASE WHEN owner_id IS NULL THEN ? ELSE owner_name END,
                                        plan_start=COALESCE(plan_start,?), plan_end=COALESCE(plan_end,?)
                                  WHERE task_id=?")
                       ->execute([$gid, $t['name'], $tsort++, $fD, $fU, $fN,
                                  $pStart !== '' ? $pStart : null, $pEnd !== '' ? $pEnd : null, $tid]);
                    continue;
                }
            }
            // 預設負責部門／負責人（管理員在模組設定的範本裡指定；沒指定就留空給填表人選）
            [$oDeptId, , $oUserId, $oUserName] = prj_seed_owner($db, (int)($t['dept_id'] ?? 0), (int)($t['owner_id'] ?? 0));
            $db->prepare("INSERT INTO project_task (project_id, goal_id, task_name, task_kind, status_code,
                                owner_id, owner_name, owner_dept_id, progress, progress_auto, sort_order,
                                plan_start, plan_end)
                          VALUES (?,?,?,?,'',?,?,?,0,1,?,?,?)")
               ->execute([$projectId, $gid, $t['name'], $kind, $oUserId, $oUserName, $oDeptId, $tsort++,
                          $pStart !== '' ? $pStart : null, $pEnd !== '' ? $pEnd : null]);
            $addT++;
        }
    }
    return ['goals' => $addG, 'tasks' => $addT];
}

/** 常用語句清單（field 為 null＝全部欄位一起回） */
function prj_phrases_all(PDO $db, ?string $field = null): array
{
    if ($field !== null && !isset(PRJ_PHRASE_FIELDS[$field])) return [];
    $sql = "SELECT phrase_id, field_key, phrase_text, sort_order FROM project_phrase";
    $arg = [];
    if ($field !== null) { $sql .= " WHERE field_key=?"; $arg[] = $field; }
    $sql .= " ORDER BY field_key, sort_order, phrase_id";
    $st = $db->prepare($sql);
    $st->execute($arg);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function prj_tag_ids(?string $csv): array
{
    if (!$csv) return [];
    return array_values(array_unique(array_filter(array_map('intval', explode(',', $csv)))));
}

function prj_tag_csv(array $ids): string
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    return $ids ? implode(',', $ids) : '';
}

/* ══════════════════════════ 專案主檔 ══════════════════════════ */

/** 清單查詢（篩選/搜尋/標籤全部在後端算，總計不可只用前端那一頁＝ai-rules/08） */
function prj_list(PDO $db, array $q): array
{
    $w = ['p.is_deleted=0'];
    $p = [];
    if (!empty($q['status'])) { $w[] = 'p.status=?';       $p[] = $q['status']; }
    if (!empty($q['phase']))  { $w[] = 'p.phase=?';        $p[] = $q['phase']; }
    if (!empty($q['type']))   { $w[] = 'p.project_type=?'; $p[] = $q['type']; }
    if (!empty($q['owner']))  { $w[] = 'p.owner_id=?';     $p[] = (int)$q['owner']; }
    if (!empty($q['from']))   { $w[] = '(p.end_date IS NULL OR p.end_date>=?)';     $p[] = $q['from']; }
    if (!empty($q['to']))     { $w[] = '(p.start_date IS NULL OR p.start_date<=?)'; $p[] = $q['to']; }
    if (!empty($q['kw'])) {
        // 全表搜尋一律 LIKE，禁用 ngram FULLTEXT（料號含「-」會比對不到，見 CLAUDE.md）
        foreach (preg_split('/\s+/', trim((string)$q['kw'])) as $t) {
            if ($t === '') continue;
            $w[] = "(p.project_no LIKE ? OR p.project_name LIKE ? OR p.customer_name LIKE ?
                     OR p.owner_name LIKE ? OR p.goal_desc LIKE ? OR p.purpose LIKE ?
                     OR EXISTS(SELECT 1 FROM project_part pp WHERE pp.project_id=p.project_id AND pp.part_no LIKE ?)
                     OR EXISTS(SELECT 1 FROM project_order po JOIN order_track o ON o.Order_id=po.order_id
                               WHERE po.project_id=p.project_id AND (o.Order_oo LIKE ? OR o.C_order LIKE ?)))";
            $like = '%' . $t . '%';
            array_push($p, $like, $like, $like, $like, $like, $like, $like, $like, $like);
        }
    }
    $tagIds = prj_tag_ids($q['tags'] ?? '');
    if ($tagIds) {
        // 標籤篩選＝命中任一個（OR）；標籤存逗號串故用 FIND_IN_SET
        $or = [];
        foreach ($tagIds as $t) { $or[] = 'FIND_IN_SET(?, p.tag_ids)'; $p[] = $t; }
        $w[] = '(' . implode(' OR ', $or) . ')';
    }
    $sql = "SELECT p.*,
                   (SELECT COUNT(*) FROM project_order po WHERE po.project_id=p.project_id) AS order_cnt,
                   (SELECT COUNT(*) FROM project_part  pp WHERE pp.project_id=p.project_id) AS part_cnt,
                   (SELECT COUNT(*) FROM project_task  pt WHERE pt.project_id=p.project_id) AS task_cnt,
                   (SELECT COUNT(*) FROM project_card  pc WHERE pc.project_id=p.project_id AND pc.is_deleted=0) AS card_cnt,
                   (SELECT COUNT(*) FROM project_bom_change pb WHERE pb.project_id=p.project_id AND pb.acked_at IS NULL) AS bom_alert_cnt
            FROM project p
            WHERE " . implode(' AND ', $w) . "
            ORDER BY p.project_no DESC";
    $st = $db->prepare($sql);
    $st->execute($p);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $tmap = prj_types($db);          // 顯示用一律不篩 is_active，否則停用掉的性質會印成空白
    foreach ($rows as &$r) {
        $r['type_label']  = $tmap[$r['project_type']] ?? '';
        // 階段一律即時推導，不讀 project.phase（那一欄只是快取，舊資料還可能是已取消的「籌備」）
        $r['phase']       = prj_phase_auto($db, $r);
        $r['phase_label'] = PRJ_PHASES[$r['phase']] ?? '';
        $r['progress']    = prj_progress($db, (int)$r['project_id']);
    }
    unset($r);
    return $rows;
}

/** 專案整體進度％＝各任務進度的簡單平均（沒有任務時回 0，不猜） */
function prj_get(PDO $db, int $projectId): ?array
{
    $st = $db->prepare("SELECT * FROM project WHERE project_id=? AND is_deleted=0");
    $st->execute([$projectId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    $r['type_label']  = prj_types($db)[$r['project_type']] ?? '';
    $r['phase']       = prj_phase_auto($db, $r);
    $r['phase_label'] = PRJ_PHASES[$r['phase']] ?? '';
    $r['progress']    = prj_progress($db, $projectId);
    return $r;
}

/** 必填檢查（前端即時擋＋後端同規則再擋一次＝鐵律8，不做半套） */
function prj_validate(array $d, array $tasks = [], ?PDO $db = null): array
{
    $err = [];
    if (trim((string)($d['project_name'] ?? '')) === '') $err['project_name'] = '請填專案名稱';
    // 專案性質改成管理員可維護之後，合法值要以資料表為準（$db 沒傳進來才退回種子常數）
    $types = $db ? prj_types($db, true) : PRJ_TYPES;
    if (!isset($types[(string)($d['project_type'] ?? '')])) $err['project_type'] = '請選擇專案性質';
    if ((int)($d['owner_id'] ?? 0) <= 0) $err['owner_id'] = '請選擇專案負責人';
    $s = trim((string)($d['start_date'] ?? ''));
    $e = trim((string)($d['end_date'] ?? ''));
    if ($s !== '' && $e !== '' && $s > $e) $err['end_date'] = '專案迄日不可早於起日';
    foreach ($tasks as $i => $t) {
        $n  = $i + 1;
        $ps = trim((string)($t['plan_start'] ?? ''));
        $pe = trim((string)($t['plan_end'] ?? ''));
        if ($ps !== '' && $pe !== '' && $ps > $pe) $err['task_' . $i] = '第 ' . $n . ' 項任務：預計完成日不可早於預計開始日';
        // 任務排在專案開始之前是不合理的日程（使用者要求，2026-08-26）
        if ($ps !== '' && $s !== '' && $ps < $s) {
            $err['task_' . $i] = '第 ' . $n . ' 項任務：預計開始日（' . eg_fmt_date($ps) . '）不可早於專案起日（' . eg_fmt_date($s) . '）';
        }
        $as = trim((string)($t['act_start'] ?? ''));
        $ae = trim((string)($t['act_end'] ?? ''));
        if ($as !== '' && $ae !== '' && $as > $ae) $err['task_' . $i] = '第 ' . $n . ' 項任務：實際完成日不可早於實際開始日';
    }
    return $err;
}

/* ══════════════════════════ 訂單／料號 ══════════════════════════ */

/** 專案的訂單（含目前狀態，供關聯資料分頁與檢核使用） */
function prj_orders(PDO $db, int $projectId): array
{
    $st = $db->prepare("SELECT po.id AS link_id, o.Order_id, o.Order_oo, o.C_order, o.d_id AS part_no,
                               o.d_id_ID AS ds_pk, o.Client_name, o.Client_name_ID, o.Qty,
                               o.Order_date, o.Delivery_date, o.Order_status, o.Processing_items,
                               o.quote_no, o.unit_price, ds.D_Setting_Id AS master_part_no
                        FROM project_order po
                        JOIN order_track o ON o.Order_id=po.order_id
                        LEFT JOIN d_setting ds ON ds.d_id=o.d_id_ID
                        WHERE po.project_id=?
                        ORDER BY o.Order_date DESC, o.Order_id DESC");
    $st->execute([$projectId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $s = (int)$r['Order_status'];
        $r['status_label'] = $s === 9 ? '已結束' : ($s === 6 ? '暫停' : '進行中');
    }
    unset($r);
    return $rows;
}

/** 專案料號（source: order＝由訂單帶出、manual＝手動補掛） */
function prj_parts(PDO $db, int $projectId): array
{
    $st = $db->prepare("SELECT pp.id AS link_id, pp.ds_pk, pp.source, pp.note,
                               COALESCE(ds.D_Setting_Id, pp.part_no) AS part_no,
                               ds.Drawing_No, ds.Spec_No, ds.Revision, ds.Is_Assembly,
                               ds.Customer_Id, COALESCE(c.customer, '') AS customer_name
                        FROM project_part pp
                        LEFT JOIN d_setting ds ON ds.d_id=pp.ds_pk
                        LEFT JOIN customer_list c ON c.customer_id=ds.Customer_Id
                        WHERE pp.project_id=?
                        ORDER BY part_no");
    $st->execute([$projectId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * 這個專案的出貨紀錄（2026-09-22 使用者要求：
 * 「顯示此料號在此訂單日期之後的所有出貨紀錄（預設顯示5筆，超過需點開才顯示）」）。
 *
 * 三個要點：
 *  ① 歸戶一律用 `is_list.d_setting_id`（料號主檔 id），**不可以比料號文字**——
 *     同一個料號文字在 d_setting 常分屬好幾家客戶，比文字會把別家的出貨也算進來
 *     （記憶 ship_stats_by_dsetting_id：159 個重複料號會灌水）。
 *  ② 「此訂單日期之後」＝**逐料號**取本專案訂單中該料號最早的接單日當起點，
 *     不是整個專案取一個日期——同一個專案可能有好幾個料號、接單日差很多。
 *  ③ 回傳全部（不在 SQL 截斷），前端預設只顯示 5 筆、點開才全列；
 *     截斷要放在顯示層，否則「共幾筆」會跟著被截掉而失真。
 */
function prj_shipments(PDO $db, int $projectId): array
{
    // 逐料號的起算日：本專案訂單中該料號最早的接單日（沒有訂單的手動料號＝不限日期）
    $st = $db->prepare("SELECT o.d_id_ID AS ds_pk, MIN(o.Order_date) AS from_date
                        FROM project_order po JOIN order_track o ON o.Order_id=po.order_id
                        WHERE po.project_id=? AND o.d_id_ID IS NOT NULL AND o.d_id_ID>0
                        GROUP BY o.d_id_ID");
    $st->execute([$projectId]);
    $fromOf = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $fromOf[(int)$r['ds_pk']] = $r['from_date'];

    // 料號範圍＝專案料號（含手動補掛的）
    $st = $db->prepare("SELECT ds_pk FROM project_part WHERE project_id=?");
    $st->execute([$projectId]);
    $pks = array_map('intval', array_column($st->fetchAll(PDO::FETCH_ASSOC), 'ds_pk'));
    $pks = array_values(array_filter(array_unique($pks)));
    if (!$pks) return [];

    // ERP 重匯後 IS_id 會換：用出貨單號＋料號＋數量對回來
    $st = $db->prepare("SELECT ps.id, s.IS_id FROM project_shipment ps
                          JOIN is_list s ON s.IS_number=ps.is_number AND s.d_setting_id<=>ps.ds_pk AND s.Qty=ps.qty
                     LEFT JOIN is_list cur ON cur.IS_id=ps.is_id
                         WHERE ps.project_id=? AND cur.IS_id IS NULL");
    $st->execute([$projectId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $db->prepare("UPDATE IGNORE project_shipment SET is_id=? WHERE id=?")->execute([(int)$r['IS_id'], (int)$r['id']]);
    }
    // 手動綁定的出貨單一定要列出來，即使它的料號或日期不在自動範圍內
    // （使用者就是為了「方便確認資料」才綁的，綁了卻看不到等於白綁）
    $st = $db->prepare("SELECT is_id FROM project_shipment WHERE project_id=?");
    $st->execute([$projectId]);
    $boundIds = array_map('intval', array_column($st->fetchAll(PDO::FETCH_ASSOC), 'is_id'));

    $in    = implode(',', $pks);
    $inB   = $boundIds ? implode(',', $boundIds) : '0';
    $sql = "SELECT s.IS_id, s.IS_number, s.Order_date AS ship_date, s.Qty, s.Unit_price,
                   s.d_setting_id AS ds_pk, s.Client_name, s.Order_id, s.Specification, s.Note,
                   COALESCE(ds.D_Setting_Id, s.Product_id) AS part_no,
                   o.Order_oo, po.project_id AS order_in_project,
                   ps.id AS bind_id
            FROM is_list s
            LEFT JOIN d_setting ds ON ds.d_id = s.d_setting_id
            LEFT JOIN order_track o ON o.Order_id = s.Order_id
            LEFT JOIN project_order po ON po.order_id = s.Order_id AND po.project_id = ?
            LEFT JOIN project_shipment ps ON ps.is_id = s.IS_id AND ps.project_id = ?
            WHERE s.d_setting_id IN ($in) OR s.IS_id IN ($inB)
            ORDER BY s.Order_date DESC, s.IS_id DESC";
    $st = $db->prepare($sql);
    $st->execute([$projectId, $projectId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $out = [];
    foreach ($rows as $r) {
        $pk    = (int)$r['ds_pk'];
        $from  = $fromOf[$pk] ?? null;
        $bound = $r['bind_id'] !== null;
        // 起算日之前的出貨是「上一批／別張訂單」的貨，不列（使用者指定：此訂單日期之後）；
        // 但手動綁定的一律保留，不然綁了會消失。
        if (!$bound && $from && $r['ship_date'] && $r['ship_date'] < $from) continue;
        $r['from_date']   = $from;
        $r['in_project']  = $r['order_in_project'] !== null ? 1 : 0;   // 出貨單掛的訂單就在本專案裡
        $r['is_bound']    = $r['bind_id'] !== null ? 1 : 0;            // 本頁手動綁定的
        $r['amount']      = round(((float)$r['Qty']) * ((float)$r['Unit_price']), 2);
        $out[] = $r;
    }
    return $out;
}

/* ══════════════════════════ 進度回報與自動佐證 ══════════════════════════
   使用者 2026-09-22 交辦：「建立完專案後該如何回報進度？正常來說應該是各負責人來回報各個進度」，
   並逐項指定了每個標準步驟的佐證從哪裡自動抓。

   設計上的三個決定：
   ① **自動偵測只「建議」不「代填」**。抓到的日期一律列出來讓負責人按「採用」，
      因為同一個專案常有好幾張製令／好幾份圖面附件，系統挑哪一筆是猜的；
      使用者原話也是「若有多筆請提供選擇」。
   ② **步驟種類由名稱推導、不另存欄位**（prj_auto_kind_of）。標準流程範本的步驟名稱是固定的，
      存一份 auto_kind 在 project_task 上，使用者把步驟改名之後那一份就對不上了而且不會報錯（鐵律4）。
      推不出來的步驟一樣可以回報，只是沒有自動佐證。
   ③ **沒電子化的（首件檢驗、最終檢驗）就老實留給人填**，但一律要能上傳附件佐證。 */

/**
 * 偵測不到資料、但站上**本來就有那一頁可以建立**的，給一個「去建立」的入口
 * （2026-09-22 使用者要求：「不存在但有現有網頁可以快速建立者，請提供某圖示表示，
 *  並可點選圖示快速進入建立頁面」）。
 * 沒有對應頁面的（進料檢驗、架機、首件、整批、最終檢驗）就不給——那幾項本來就是人工回報。
 * 網址一律帶料號，開過去就先篩好，不要讓人再找一次。
 */
const PRJ_AUTO_CREATE = [
    'bom_create'   => ['url' => '/EGsystem/src/store/_cleanNewBom.php',      'label' => '去建立製令'],
    'part_drawing' => ['url' => '/EGsystem/views/pm/bom_viewer.php',         'label' => '去上傳圖面附件'],
    'doc_pfmea'    => ['url' => '/EGsystem/views/TD/pfmea.php',              'label' => '去建立 PFMEA'],
    'doc_sop'      => ['url' => '/EGsystem/views/QA/sop_sip.php?tab=sop',    'label' => '去建立 SOP'],
    'doc_sip'      => ['url' => '/EGsystem/views/QA/sop_sip.php?tab=sip',    'label' => '去建立 SIP'],
];

const PRJ_AUTO_KINDS = [
    'bom_create'  => '開立製令',
    'part_drawing'=> '加工圖面',
    'doc_pfmea'   => 'PFMEA',
    'doc_sop'     => 'SOP 作業標準書',
    'doc_sip'     => 'SIP 檢驗標準書',
    'incoming_qc' => '客供料進料',
    'setup'       => '架機',
    'fai'         => '試作與首件檢驗',
    'mass_done'   => '整批加工完工',
    'final_qc'    => '最終檢驗結案',
    'cust_notice' => '客戶告知紀錄',
];

/**
 * 由步驟名稱推導它屬於哪幾種自動佐證（推不出來回空陣列＝純人工回報）。
 * 回**陣列**不是單一值：標準範本把「整批加工完成與最終檢驗結案」寫成同一列，
 * 那一列同時要看報工完工日，也要品管自己填最終檢驗結果，兩種佐證都得列出來。
 */
function prj_auto_kinds_of(string $taskName, string $taskKind = ''): array
{
    $n = $taskName; $out = [];
    if ($taskKind === 'review')      return [];
    if ($taskKind === 'docs') {
        // 分列的「文件確認：SOP」只看自己那一種；舊的合併列（三種都寫在名稱上）照舊三種都看
        foreach (['PFMEA' => 'doc_pfmea', 'SOP' => 'doc_sop', 'SIP' => 'doc_sip'] as $word => $k)
            if (mb_strpos($n, $word) !== false) $out[] = $k;
        return $out ?: ['doc_pfmea', 'doc_sop', 'doc_sip'];
    }
    if ($taskKind === 'mass')        return ['mass_done'];
    if ($taskKind === 'finalqc')     return ['final_qc'];
    if ($taskKind === 'massqc')      return ['mass_done', 'final_qc'];
    if ($taskKind === 'notice_ship') return ['cust_notice'];
    if ($taskKind === 'fai' || mb_strpos($n, '首件') !== false) $out[] = 'fai';
    if (mb_strpos($n, '製令') !== false)      $out[] = 'bom_create';
    if (mb_strpos($n, '圖面') !== false)      $out[] = 'part_drawing';
    if (mb_strpos($n, 'PFMEA') !== false)     $out[] = 'doc_pfmea';
    if (mb_strpos($n, 'SOP') !== false)       $out[] = 'doc_sop';
    if (mb_strpos($n, 'SIP') !== false)       $out[] = 'doc_sip';
    /* 只認「進料」，不認「客供」（使用者 2026-09-23 指正）——「客供品料號核對／流程卡綁定」
       這個步驟本身只是核對料號，不該被歸到客供料進料檢驗的佐證，且該步驟明確要求不顯示任何自動佐證。 */
    if (mb_strpos($n, '進料') !== false) $out[] = 'incoming_qc';
    if (mb_strpos($n, '架機') !== false || mb_strpos($n, '修砂') !== false) $out[] = 'setup';
    if (mb_strpos($n, '整批') !== false || mb_strpos($n, '完工') !== false) $out[] = 'mass_done';
    if (mb_strpos($n, '最終檢驗') !== false)  $out[] = 'final_qc';
    return array_values(array_unique($out));
}

/** 誰可以回報這一個步驟的進度：該步驟的負責人本人、專案負責人，或有專案登錄權的人。
 *  使用者要求「各負責人來回報各個進度」，所以**沒有專案角色的負責人本人也要能回報**——
 *  只擋在 canEdit 的話，現場的人永遠回報不了，這個功能等於沒做。 */
function prj_can_report_task(array $task, ?array $prj, array $perms, int $uid): bool
{
    if (!empty($perms['canAdmin']) || !empty($perms['canEdit'])) return true;
    if ($uid > 0 && (int)($task['owner_id'] ?? 0) === $uid) return true;
    if ($uid > 0 && (int)($prj['owner_id'] ?? 0) === $uid) return true;
    return false;
}

/** 製令開立日：一律用**製令編號**回推（`B-`＋民國年3碼＋MMDD），不可以用 bom.Created_At
 *  ——那是 ERP 匯入這套系統的時間，實測會差好幾天（CLAUDE.md 2026-09-18 記過） */
function prj_bom_open_date(string $bomNo): ?string
{
    if (!preg_match('~(\d{3})(\d{2})(\d{2})~', preg_replace('~^[A-Za-z]-~', '', trim($bomNo)), $m)) return null;
    $y = (int)$m[1] + 1911; $mo = (int)$m[2]; $d = (int)$m[3];
    if ($mo < 1 || $mo > 12 || $d < 1 || $d > 31) return null;
    return sprintf('%04d-%02d-%02d', $y, $mo, $d);
}

/**
 * 每一種自動佐證各自查出「可以採用的日期」清單。
 * 回傳 kind => ['options'=>[['date','label','ref']], 'note'=>'查不到時的說明']
 * options 依日期由舊到新，第一筆＝系統建議值（多半是最早那一筆＝真正完成的那一次）。
 */
function prj_task_evidence(PDO $db, int $projectId, ?array $prj = null): array
{
    $prj   = $prj ?: prj_get($db, $projectId);
    $scope = prj_scope_process_ids($prj);
    $out   = [];
    foreach (array_keys(PRJ_AUTO_KINDS) as $k) $out[$k] = ['options' => [], 'note' => ''];

    $procs = prj_processes($db, $projectId, $prj);
    $inScope = static function ($r) use ($scope) { return prj_in_scope($scope, $r['process_no']); };

    /* ① 開立製令＝BOM 建立日期（依製令編號回推） */
    $seen = [];
    foreach ($procs as $r) {
        $bom = (string)$r['bom'];
        if ($bom === '' || isset($seen[$bom])) continue;
        $seen[$bom] = 1;
        $d = prj_bom_open_date($bom);
        if ($d) $out['bom_create']['options'][] = ['date' => $d, 'label' => '製令 ' . $bom, 'ref' => $bom];
    }
    if (!$out['bom_create']['options']) $out['bom_create']['note'] = '這個專案的訂單還沒有開立製令（到「關聯資料」按「同步 BOM」看看）。';

    /* ② 製作加工圖面＝設計課上傳的料號附件，日期取**發行章日期**（ai-rules/15：判圖面一律用發行章日期）。
          哪些附件標籤算「加工圖面」由管理員設定，不寫死標籤名稱（鐵律4）。 */
    $st = $db->prepare("SELECT ds_pk FROM project_part WHERE project_id=?");
    $st->execute([$projectId]);
    $pks = array_values(array_filter(array_map('intval', array_column($st->fetchAll(PDO::FETCH_ASSOC), 'ds_pk'))));
    $catIds = [];
    foreach (explode(',', prj_setting_get($db, 'drawing_attach_cats', '')) as $v) { $v = (int)trim($v); if ($v > 0) $catIds[] = $v; }
    if ($pks) {
        $in  = implode(',', $pks);
        $sql = "SELECT a.id, a.original_name, a.filename, a.issue_stamp_date, a.uploaded_at, a.uploaded_by,
                       a.category_ids, COALESCE(ds.D_Setting_Id,'') AS part_no
                FROM part_attachments a
                LEFT JOIN d_setting ds ON ds.d_id = a.d_id
                WHERE a.d_id IN ($in) AND a.deleted_at IS NULL";
        if ($catIds) {
            $or = [];
            foreach ($catIds as $c) $or[] = "FIND_IN_SET($c, a.category_ids)";
            $sql .= ' AND (' . implode(' OR ', $or) . ')';
        }
        $sql .= " ORDER BY COALESCE(a.issue_stamp_date, DATE(a.uploaded_at)), a.id";
        // 附件標籤名稱：使用者要求「偵測到圖面就要顯示出設定的附件標籤」
        // ——光看檔名看不出那是哪一種圖（原圖／加工圖／BOSS圖），標籤才是判斷依據。
        $catName = [];
        try {
            foreach ($db->query("SELECT id, category_name FROM quotation_file_categories")->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $catName[(int)$c['id']] = (string)$c['category_name'];
            }
        } catch (Throwable $e) {}
        try {
            foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $d = $r['issue_stamp_date'] ?: (substr((string)$r['uploaded_at'], 0, 10) ?: null);
                if (!$d) continue;
                $tags = [];
                foreach (explode(',', (string)$r['category_ids']) as $cid) {
                    $cid = (int)trim($cid);
                    // 只列「被設定成加工圖面」的那幾個標籤；沒設定時整串都列（設定為空＝任何附件都算）
                    if ($cid > 0 && isset($catName[$cid]) && (!$catIds || in_array($cid, $catIds, true))) {
                        $tags[] = $catName[$cid];
                    }
                }
                $out['part_drawing']['options'][] = [
                    'date'  => $d,
                    'tags'  => $tags,
                    'file'  => (string)($r['original_name'] ?: $r['filename']),
                    'label' => ($r['part_no'] !== '' ? $r['part_no'] . '　' : '')
                             . ($tags ? '［' . implode('、', $tags) . '］　' : '')
                             . ($r['original_name'] ?: $r['filename'])
                             . ($r['issue_stamp_date'] ? '' : '（無發行章日期，取上傳日）'),
                    'ref'   => 'att:' . (int)$r['id'],
                ];
            }
        } catch (Throwable $e) {}
    }
    if (!$out['part_drawing']['options']) {
        $out['part_drawing']['note'] = $catIds
            ? '這些料號還沒有符合「加工圖面」標籤的附件。'
            : '還沒有設定哪些附件標籤算「加工圖面」（模組設定 → 進度佐證）。';
    }

    /* ③ PFMEA／SOP／SIP：直接讀各自的模組，日期取該表單自己的業務日期／版次日期 */
    if ($pks) {
        $in = implode(',', $pks);
        try {
            foreach ($db->query("SELECT doc_no, biz_date FROM pfmea_doc
                                 WHERE is_deleted=0 AND part_d_id IN ($in) AND biz_date IS NOT NULL
                                 ORDER BY biz_date, id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out['doc_pfmea']['options'][] = ['date' => $r['biz_date'], 'label' => 'PFMEA ' . $r['doc_no'], 'ref' => (string)$r['doc_no']];
            }
        } catch (Throwable $e) {}
        try {
            if ($db->query("SHOW TABLES LIKE 'ss_doc'")->fetchColumn()) {
                foreach ($db->query("SELECT d.kind, d.doc_no, d.proc_name, v.ver_no, v.form_date
                                     FROM ss_doc d LEFT JOIN ss_ver v ON v.ver_id = d.cur_ver_id
                                     WHERE d.is_deleted=0 AND d.part_d_id IN ($in) AND v.form_date IS NOT NULL
                                     ORDER BY v.form_date, d.doc_id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $k = ((string)$r['kind'] === 'sip') ? 'doc_sip' : 'doc_sop';
                    $out[$k]['options'][] = ['date' => $r['form_date'],
                        'label' => strtoupper((string)$r['kind']) . ' ' . (string)$r['doc_no']
                                 . ($r['proc_name'] ? '（' . $r['proc_name'] . '）' : '')
                                 . ($r['ver_no'] ? ' 版次 ' . $r['ver_no'] : ''),
                        'ref'   => (string)$r['doc_no']];
                }
            }
        } catch (Throwable $e) {}
    }
    /* **製程** SOP／SIP：製造製程說明書是跟著製程走、跨料號共用的，文件檢核本來就認它，
       這裡不認就會出現「文件檢核說齊全、回報進度卻說還沒建立」（使用者 2026-09-23 回報的正是這個）。
       只看**專案涵蓋的製程**（沒綁定就看這個專案用到的全部製程）。 */
    try {
        if ($db->query("SHOW TABLES LIKE 'ss_doc'")->fetchColumn()) {
            $need = [];
            foreach ($procs as $r) {
                $no = (int)($r['process_no'] ?? 0);
                if ($no > 0 && $inScope($r)) $need[$no] = trim((string)($r['process_name'] ?? ''));
            }
            if ($need) {
                $inP = implode(',', array_map('intval', array_keys($need)));
                require_once __DIR__ . '/sopsip_lib.php';
                foreach ($db->query("SELECT d.kind, d.title, d.proc_name, dp.process_no, v.ver_no, v.form_date
                                     FROM ss_doc d LEFT JOIN ss_ver v ON v.ver_id = d.cur_ver_id
                                     JOIN " . ss_proc_pairs_sql($db) . " dp ON dp.doc_id = d.doc_id
                                     WHERE d.is_deleted=0 AND d.kind IN ('process','sip')
                                       AND dp.process_no IN ($inP)")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $k = ((string)$r['kind'] === 'sip') ? 'doc_sip' : 'doc_sop';
                    $d = (string)($r['form_date'] ?? '');
                    if ($d === '') continue;
                    $out[$k]['options'][] = ['date' => $d,
                        'label' => '製程' . strtoupper($k === 'doc_sip' ? 'SIP' : 'SOP') . '：' . (string)$r['title']
                                 . '（' . ($need[(int)$r['process_no']] ?: ('製程' . (int)$r['process_no'])) . '）'
                                 . ((string)($r['ver_no'] ?? '') !== '' ? ' Ver.' . $r['ver_no'] : ''),
                        'ref'   => 'ssproc:' . (int)$r['process_no']];
                }
            }
        }
    } catch (Throwable $e) {}

    /* 專案**自己綁定**的 SOP／SIP（含通用文件）一樣算數——使用者 2026-09-23 回報
       「資料檢核顯示已綁定，但回報進度卻顯示沒有」。文件檢核認列的東西，這裡不認就是兩套答案。
       日期取該文件現行版次的表單日期，沒有就退回綁定當下的日期（至少那天它已經成立）。 */
    foreach (prj_ss_binds($db, $projectId) as $b) {
        $k = (prj_ss_kind((string)$b['kind']) === 'sip') ? 'doc_sip' : 'doc_sop';
        $d = (string)($b['form_date'] ?? '') ?: substr((string)($b['added_at'] ?? ''), 0, 10);
        if ($d === '') continue;
        $out[$k]['options'][] = ['date' => $d,
            'label' => '本專案綁定：' . (string)$b['title']
                     . ((string)($b['ver_no'] ?? '') !== '' ? ' Ver.' . $b['ver_no'] : '')
                     . ((string)($b['scope'] ?? '') === 'general' ? '（通用）' : ''),
            'ref'   => 'ssbind:' . (int)$b['doc_id']];
    }
    foreach (['doc_pfmea' => 'PFMEA', 'doc_sop' => 'SOP', 'doc_sip' => 'SIP'] as $k => $lbl) {
        usort($out[$k]['options'], static fn($a, $b) => strcmp($a['date'], $b['date']));
        if (!$out[$k]['options']) $out[$k]['note'] = '這些料號還沒有建立 ' . $lbl . '（或建了但沒有填日期）。';
    }

    /* ④ 客供料進料：BOM 上「客供料」那一道製程的回廠日／發包日，當查無線上檢驗紀錄時的退路
       （見下方 ⑤a，那裡查得到線上檢驗會優先採用、且會把這裡的舊選項一併保留在候選裡）。 */
    foreach ($procs as $r) {
        $nm = (string)($r['process_name'] ?? '');
        if (mb_strpos($nm, '客供') === false) continue;
        $d = $r['return_date'] ?: $r['outsource_date'];
        if (!$d) continue;
        $out['incoming_qc']['options'][] = ['date' => $d,
            'label' => $r['bom'] . '　' . $nm . '　' . ($r['return_date'] ? '回廠' : '發包') . '日',
            'ref'   => (string)$r['bom']];
    }

    /* ⑤a 首件檢驗／進料檢驗／最終檢驗：直接讀線上檢驗（inspection_entry_v2.php／qc_check_form），
       使用者 2026-09-23 明確要求三者都要「顯示檢驗日期、項目數與結果」，取代掉舊的粗略文字。
       同一張表分流到哪一種佐證：FIRST＝首件；NORMAL 且製程名稱含「客供」＝進料檢驗；
       NORMAL 其餘＝最終檢驗（一般製程檢驗）。項目數＝該張檢驗單量測過幾個相異項目（qc_measurement
       依 item_id 去重計數）。每筆候選都帶 process_no，供 report_get 依 task.link_process_no／
       link_process_type_id 篩到對應那一道（或那個大類）；pass=1 才是「合格」，NG 的一樣列出來讓人
       看見，但不建議直接採用。 */
    $procNoOfFid = [];
    foreach ($procs as $r) { $fid = (int)($r['bom_ing_fid'] ?? 0); if ($fid > 0) $procNoOfFid[$fid] = (int)($r['process_no'] ?? 0); }
    if ($procNoOfFid) {
        try {
            $inFid = implode(',', array_keys($procNoOfFid));
            $st = $db->prepare("SELECT f.qc_form_id, f.bom_ing_fid, f.insp_kind, f.check_result, f.status,
                                       COALESCE(f.check_date, DATE(f.created_at)) AS d, f.process_name,
                                       (SELECT COUNT(DISTINCT m.item_id) FROM qc_measurement m WHERE m.qc_form_id=f.qc_form_id) AS item_cnt
                                FROM qc_check_form f
                                WHERE f.bom_ing_fid IN ($inFid) AND f.insp_kind IN ('FIRST','NORMAL')
                                  AND f.status IN ('SUBMITTED','LOCKED')");
            $st->execute();
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $fid = (int)$r['bom_ing_fid']; $no = $procNoOfFid[$fid] ?? 0;
                if (!$no || !$inScope(['process_no' => $no])) continue;
                $pass = ((string)$r['check_result'] === 'OK');
                $nm = (string)($r['process_name'] ?: ('製程' . $no));
                if ((string)$r['insp_kind'] === 'FIRST') { $k = 'fai'; }
                elseif (mb_strpos($nm, '客供') !== false) { $k = 'incoming_qc'; }
                else { $k = 'final_qc'; }
                $out[$k]['options'][] = [
                    'date' => (string)$r['d'],
                    'label' => ($pass ? '✓ ' : '✗ NG　') . $nm . '　共 ' . (int)$r['item_cnt'] . ' 項'
                             . '　線上檢驗 #' . (int)$r['qc_form_id'] . ($pass ? '（合格）' : '（不合格，請確認是否可採用）'),
                    'ref' => 'qc:' . (int)$r['qc_form_id'],
                    'process_no' => $no, 'pass' => $pass ? 1 : 0,
                ];
            }
        } catch (Throwable $e) {}
    }

    /* ⑤⑥⑦ 架機／整批完工：都來自報工紀錄（廠內每日報工）。
       使用者 2026-09-23 兩點要求：①架機要顯示報工架機的**日期時間**（不是只有日期）
       ②整批完工要顯示報工的**整體時間區間**與**良品／NG品數**，不是一筆一筆各自的「報工回報完工」。
       首件（fai）不再從報工紀錄猜——那本來就是粗略代理值，⑤a 的線上檢驗才是真正的首件佐證，
       混在一起只會讓人選錯。 */
    $setupCnt = $setupNm = $prodQty = $prodNm = [];
    $wr = prj_work_reports($db, $projectId);
    $massAgg = [];   // bom_ing_fid => ['bom','pn','d0'(最早日期),'t0'(最早開始),'t1'(最晚結束),'qty','ng']
    foreach ($wr as $r) {
        if (($r['kind'] ?? '') !== 'in') continue;                 // 委外轉出入沒有架機/完工的語意
        if (!$inScope($r)) continue;                               // 專案有綁定製程時只認範圍內的
        $d  = (string)($r['rdate'] ?? '');
        if ($d === '') continue;
        $pn = (string)($r['process_name'] ?? '');
        if (!empty($r['su_t1']) || !empty($r['setup_user'])) {
            $tRange = trim(substr((string)($r['su_t1'] ?? ''), 11, 5) . '~' . substr((string)($r['su_t2'] ?? ''), 11, 5), '~');
            $out['setup']['options'][] = ['date' => $d,
                'label' => $r['bom'] . '　' . $pn . '　架機' . ($tRange !== '' ? '　' . $tRange : '')
                         . ($r['setup_user'] ? '（' . $r['setup_user'] . '）' : ''),
                'ref'   => 'wr:' . (int)$r['id'],
                'owner_id' => (int)($r['setup_user_id'] ?? 0), 'owner_name' => (string)($r['setup_user'] ?? '')];
            /* 首件檢驗的建議日期＝架機時間的**結束**日期（使用者 2026-09-24 要求）：
               架機結束才有東西可以送首件，比 rdate（報工回報當天，可能是隔天才補登）更準確；
               沒有結束時間才退回開始時間、再退回報工日期。這只是「建議」，真正的首件佐證仍是
               ⑤a 的線上檢驗（ref 開頭 qc:），下面的 note 判斷只認 qc: 開頭，不會被這裡混淆。 */
            $faiD = substr((string)($r['su_t2'] ?? ''), 0, 10) ?: (substr((string)($r['su_t1'] ?? ''), 0, 10) ?: $d);
            $out['fai']['options'][] = ['date' => $faiD,
                'label' => $r['bom'] . '　' . $pn . '　架機結束' . ($tRange !== '' ? '　' . $tRange : '')
                         . '　（依架機結束時間建議）' . ($r['setup_user'] ? '（' . $r['setup_user'] . '）' : ''),
                'ref'   => 'wrsetup:' . (int)$r['id'],
                'owner_id' => (int)($r['setup_user_id'] ?? 0), 'owner_name' => (string)($r['setup_user'] ?? '')];
            // 架機人數通常只有一兩位，用「架機次數」決定建議誰（使用者：架機與修砂／FAI 抓架機人員）
            if ((int)($r['setup_user_id'] ?? 0) > 0) {
                $setupCnt[(int)$r['setup_user_id']] = ($setupCnt[(int)$r['setup_user_id']] ?? 0) + 1;
                $setupNm[(int)$r['setup_user_id']]  = (string)($r['setup_user'] ?? '');
            }
        }
        // 整批完工：同一張製令同一道製程的所有報工彙總成一筆（不是每筆各自一列），
        // 時間區間取最早開始～最晚結束，數量加總；NG／良品數之後併入 qc_check_form 的驗收結果。
        $fid = (int)($r['bom_ing_fid'] ?? 0);
        if ($fid > 0) {
            if (!isset($massAgg[$fid])) $massAgg[$fid] = ['bom' => $r['bom'], 'pn' => $pn, 'd0' => $d, 'd1' => $d,
                't0' => (string)($r['t1'] ?? ''), 't1' => (string)($r['t2'] ?? ''), 'qty' => 0, 'finished' => false,
                'owner_id' => 0, 'owner_name' => '', 'ref' => 'wr:' . (int)$r['id']];
            $agg = &$massAgg[$fid];
            if ($d < $agg['d0']) $agg['d0'] = $d;
            if ($d > $agg['d1']) $agg['d1'] = $d;
            if (!empty($r['t1']) && ($agg['t0'] === '' || (string)$r['t1'] < $agg['t0'])) $agg['t0'] = (string)$r['t1'];
            if (!empty($r['t2']) && (string)$r['t2'] > $agg['t1']) $agg['t1'] = (string)$r['t2'];
            $agg['qty'] += (int)$r['qty'];
            if (!empty($r['is_finished'])) {
                $agg['finished'] = true;
                $agg['owner_id'] = (int)($r['production_user_id'] ?? 0);
                $agg['owner_name'] = (string)($r['prod_user'] ?? '');
            }
            unset($agg);
        }
        // 整批加工的建議負責人＝**加工數量最多**的那一位（使用者指定），不是報工筆數最多的
        if ((int)($r['production_user_id'] ?? 0) > 0) {
            $prodQty[(int)$r['production_user_id']] = ($prodQty[(int)$r['production_user_id']] ?? 0) + (int)$r['qty'];
            $prodNm[(int)$r['production_user_id']]  = (string)($r['prod_user'] ?? '');
        }
    }
    // 這個製令有沒有 NG（拿同一個 bom_ing_fid 的線上檢驗 ng_qty，查不到就不印 NG 那一段，不可以猜成 0）
    if ($massAgg) {
        try {
            $inFid2 = implode(',', array_map('intval', array_keys($massAgg)));
            $ngOf = [];
            foreach ($db->query("SELECT bom_ing_fid, SUM(ng_qty) ng FROM qc_check_form
                                 WHERE bom_ing_fid IN ($inFid2) GROUP BY bom_ing_fid")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ngOf[(int)$r['bom_ing_fid']] = (int)$r['ng'];
            }
        } catch (Throwable $e) { $ngOf = []; }
        foreach ($massAgg as $fid => $agg) {
            if (!$agg['finished']) continue;   // 只有整批報完工的才算「整批加工完成」佐證
            $tr = ($agg['t0'] !== '' || $agg['t1'] !== '')
                ? '　' . substr($agg['t0'], 11, 5) . '~' . substr($agg['t1'], 11, 5) : '';
            $range = ($agg['d0'] === $agg['d1']) ? $agg['d0'] : ($agg['d0'] . '~' . $agg['d1']);
            $ngTxt = isset($ngOf[$fid]) ? ('　良品 ' . max(0, $agg['qty'] - $ngOf[$fid]) . '／NG ' . $ngOf[$fid]) : '　共 ' . $agg['qty'] . ' 件';
            $out['mass_done']['options'][] = ['date' => $agg['d1'],
                'label' => $agg['bom'] . '　' . $agg['pn'] . '　整批完工　' . $range . $tr . $ngTxt,
                'ref' => $agg['ref'], 'owner_id' => $agg['owner_id'], 'owner_name' => $agg['owner_name']];
        }
    }
    /* 建議負責人（只建議；要不要真的指派由 prj_auto_fill_tasks 判斷「目前沒指定人」才套用） */
    if ($setupCnt) {
        arsort($setupCnt);
        $uid = (int)array_key_first($setupCnt);
        $out['setup']['owner'] = ['id' => $uid, 'name' => $setupNm[$uid] ?? '', 'why' => '報工紀錄的架機人員'];
        $out['fai']['owner']   = $out['setup']['owner'];   // 首件也是架機的人做（使用者指定）
    }
    if ($prodQty) {
        arsort($prodQty);
        $uid = (int)array_key_first($prodQty);
        $out['mass_done']['owner'] = ['id' => $uid, 'name' => $prodNm[$uid] ?? '',
                                      'why' => '報工紀錄中加工數量最多者（' . (int)$prodQty[$uid] . ' 件）'];
    }
    foreach (['setup' => '架機', 'mass_done' => '完工'] as $k => $lbl) {
        // 報工是由新到舊排的，佐證清單改成由舊到新（第一筆＝建議值）
        usort($out[$k]['options'], static fn($a, $b) => strcmp($a['date'], $b['date']));
        if (!$out[$k]['options']) $out[$k]['note'] = '這些製令還沒有' . $lbl . '的報工紀錄。';
    }
    usort($out['fai']['options'], static fn($a, $b) => strcmp($a['date'], $b['date']));
    /* ⑤b 資材報告（檢驗機或外部廠商出的報告，跟系統裡的 QC 線上檢驗紀錄不同——使用者 2026-09-23
       特別強調兩者不是同一種東西）：part_viewer.php「設定標籤」勾選 is_report 的檔名標籤，
       只給最終檢驗用（依製程大類篩選才有意義，FAI 是比對單一精確製程，報告沒有製程編號可比對）。 */
    if ($pks) {
        foreach ($pks as $pk) {
            foreach (eg_bom_report_files_for_part($db, $pk) as $f) {
                $out['final_qc']['options'][] = [
                    'date' => $f['date'], 'label' => '報告：' . $f['label'] . '　' . $f['file_name'],
                    'ref' => 'rptfile:' . $pk . ':' . $f['file_name'],
                    'process_type_id' => $f['process_type_id'],   // null＝標籤沒設定大類，不限
                ];
            }
        }
    }

    // 使用者 2026-09-23：首件／最終檢驗已改認線上檢驗（qc_check_form），這裡只在真的查不到時才提示，
    // 且列印/勾選一律要看真正的 qc:xxx 紀錄，報工紀錄的「報工 N 件」只是輔助猜測、不是判定依據。
    if (!array_filter($out['fai']['options'], static fn($o) => strpos((string)($o['ref'] ?? ''), 'qc:') === 0)) {
        $out['fai']['note'] = '這些製程還沒有線上首件檢驗紀錄（inspection_entry_v2.php 的「首件」），'
            . '請到線上檢驗建立，或直接填日期並上傳附件佐證。';
    }
    if (!$out['final_qc']['options']) {
        $out['final_qc']['note'] = '這些製程還沒有線上檢驗紀錄，請到線上檢驗建立，或直接填日期並上傳附件佐證。';
    }
    usort($out['incoming_qc']['options'], static fn($a, $b) => strcmp($a['date'], $b['date']));
    if (!array_filter($out['incoming_qc']['options'], static fn($o) => strpos((string)($o['ref'] ?? ''), 'qc:') === 0)
        && !$out['incoming_qc']['options']) {
        $out['incoming_qc']['note'] = 'BOM 上找不到「客供料」製程、線上檢驗紀錄，或還沒有回廠日。';
    }

    foreach (prj_notices($db, $projectId) as $nt) {
        $out['cust_notice']['options'][] = ['date' => (string)$nt['notice_date'],
            'label' => (PRJ_NOTICE_METHODS[$nt['method']] ?? $nt['method'])
                     . ((string)$nt['customer_person'] !== '' ? '　' . $nt['customer_person'] : ''),
            'ref' => 'notice:' . (int)$nt['id']];
    }
    if (!$out['cust_notice']['options']) $out['cust_notice']['note'] = '還沒有客戶告知紀錄。';

    // 同一天同來源的重複項收掉（報工一天常有好幾筆）
    foreach ($out as $k => $v) {
        $seen = []; $keep = [];
        foreach ($v['options'] as $o) {
            $sig = $o['date'] . '|' . $o['label'];
            if (isset($seen[$sig])) continue;
            $seen[$sig] = 1; $keep[] = $o;
        }
        $out[$k]['options'] = $keep;
    }

    /* 偵測不到、但站上有那一頁可以建立的，附上「去建立」的網址（帶著料號開過去先篩好）。
       已經抓到資料的就不給——那會變成鼓勵重複建一份。 */
    $pk0 = $pks[0] ?? 0;
    $pn0 = '';
    if ($pk0) {
        try {
            $st = $db->prepare("SELECT D_Setting_Id FROM d_setting WHERE d_id=?");
            $st->execute([$pk0]);
            $pn0 = (string)$st->fetchColumn();
        } catch (Throwable $e) {}
    }
    foreach (PRJ_AUTO_CREATE as $k => $c) {
        if (!isset($out[$k]) || $out[$k]['options']) continue;
        $u = $c['url'] . (strpos($c['url'], '?') === false ? '?' : '&');
        if ($k === 'part_drawing') $u .= 'pk=' . (int)$pk0 . '&d_id=' . rawurlencode($pn0) . '&tab=attach';
        else                       $u .= 'kw=' . rawurlencode($pn0);
        $out[$k]['create'] = ['url' => $u, 'label' => $c['label']];
    }
    return $out;
}

/* ── 自動採用佐證：偵測得到的就直接填完，不必再叫人回報一次 ─────────────
   使用者 2026-09-23：「資料檢核顯示已綁定，但回報進度卻顯示沒有，應該綁定後自動認定已完成、
   進度 100%，不需另外填回報進度」、「架機與修砂／試作與首件檢驗 自動抓報工的架機人員」、
   「整批加工完成 自動抓加工數量最多的人」、「客供品料號核對／流程卡綁定 自動＝進料檢驗完成日」。

   三條界線（很重要，不然會把人填的東西蓋掉）：
   ① **只填空的**——已經有實際完成日、或有人按過「回報進度」（reported_at 有值）的一律不動。
   ② **要人判定的不自動完成**：首件檢驗（合格與否）與最終檢驗結案本來就沒有電子化，
      系統只幫它們補負責人，完成與否仍由品管自己填。
   ③ 一個步驟對到好幾種佐證時（例「整批加工完成與最終檢驗結案」），
      只要其中一種是「要人判定」的就不自動完成。 */

/** 哪幾種自動佐證可以直接判定「這一步完成了」（fai／final_qc 要人判定，刻意不在內） */
const PRJ_AUTO_DONE_KINDS = ['bom_create', 'part_drawing', 'doc_pfmea', 'doc_sop', 'doc_sip',
                             'incoming_qc', 'setup', 'mass_done'];

/**
 * 把偵測得到的佐證直接寫進任務（順路觸發，開專案時跑一次）。
 * 回傳實際異動的筆數；任何例外一律吞掉，絕不影響專案開得起來。
 */
function prj_auto_fill_tasks(PDO $db, int $projectId, ?array $prj = null): int
{
    $n = 0;
    try {
        $prj = $prj ?: prj_get($db, $projectId);
        if (!$prj || prj_is_retro($prj) || !prj_act_dates_open($prj)) return 0;   // 彙整專案一律人工填
        $ev    = prj_task_evidence($db, $projectId, $prj);
        $tasks = prj_tasks($db, $projectId);
        if (!$tasks) return 0;
        $today = (string)$db->query("SELECT CURDATE()")->fetchColumn();

        /* 同一種佐證的「兄弟步驟」：使用者要求「客供品料號核對／流程卡綁定 自動＝進料檢驗完成日，
           進度跟進料檢驗綁在一起」。兩者本來就對到同一種佐證（incoming_qc），所以規則寫成通則——
           系統偵測不到時，只要**同一種佐證**的另一個步驟已經完成，就沿用它那一天。 */
        $sibling = [];
        foreach ($tasks as $t0) {
            $ae0 = trim((string)($t0['act_end'] ?? ''));
            if ($ae0 === '') continue;
            foreach (prj_auto_kinds_of((string)$t0['task_name'], (string)($t0['task_kind'] ?? '')) as $k0) {
                if (!isset($sibling[$k0]) || $ae0 < $sibling[$k0]) $sibling[$k0] = $ae0;
            }
        }

        // 建議負責人要連部門一起帶（列印的負責人欄要印「部門 職稱／人名」）
        $wantUsers = [];
        foreach ($ev as $v) if (!empty($v['owner']['id'])) $wantUsers[(int)$v['owner']['id']] = 1;
        $deptOf = [];
        if ($wantUsers) {
            require_once __DIR__ . '/people_lib.php';
            foreach (eg_people_list($db, ['user_ids' => array_keys($wantUsers)]) as $u) {
                $deptOf[(int)$u['id']] = $u['dept_id'] !== null ? (int)$u['dept_id'] : null;
            }
        }

        foreach ($tasks as $t) {
            $kinds = prj_auto_kinds_of((string)$t['task_name'], (string)($t['task_kind'] ?? ''));
            if (!$kinds) continue;
            $set = []; $args = [];

            /* ── 負責人：沒指定人就用建議的（使用者要求「未指定人員的…自動抓取」） */
            if (!(int)($t['owner_id'] ?? 0)) {
                foreach ($kinds as $k) {
                    $o = $ev[$k]['owner'] ?? null;
                    if (!$o || empty($o['id'])) continue;
                    $set[] = 'owner_id=?';   $args[] = (int)$o['id'];
                    $set[] = 'owner_name=?'; $args[] = (string)$o['name'];
                    if (array_key_exists((int)$o['id'], $deptOf)) { $set[] = 'owner_dept_id=?'; $args[] = $deptOf[(int)$o['id']]; }
                    break;
                }
            }

            /* ── 完成日：所有佐證都齊了才算完成（人工判定的那幾種不在此列） */
            if (!trim((string)($t['act_end'] ?? '')) && empty($t['reported_at'])) {
                $ok = true; $dates = []; $used = [];
                foreach ($kinds as $k) {
                    if (!in_array($k, PRJ_AUTO_DONE_KINDS, true)) { $ok = false; break; }
                    $op = $ev[$k]['options'][0] ?? null;
                    if (!$op && !empty($sibling[$k])) {
                        // 偵測不到，但同一種佐證的另一個步驟已經完成＝沿用那一天
                        $op = ['date' => $sibling[$k],
                               'label' => '與「' . (PRJ_AUTO_KINDS[$k] ?? $k) . '」同一份佐證的步驟已完成',
                               'ref' => 'sib:' . $k];
                    }
                    if (!$op) { $ok = false; break; }
                    $dates[] = (string)$op['date'];
                    $used[]  = ['kind' => $k, 'date' => (string)$op['date'],
                                'label' => (string)($op['label'] ?? ''), 'ref' => (string)($op['ref'] ?? ''),
                                'auto' => 1];
                }
                if ($ok && $dates) {
                    sort($dates);
                    $ae = end($dates);                     // 全部佐證都到齊的那一天＝完成日
                    $as = trim((string)($t['act_start'] ?? '')) ?: $dates[0];
                    /* **夾在專案期間內**：SOP／SIP／圖面這種「沿用現有文件」的步驟，佐證日期常常是
                       文件本身好幾年前的發行日（實測抓到 2022-07-05），拿它當「這個專案完成這一步的日期」
                       會讓時間軸上出現一條從 2022 年拉過來的長條、管理卡也會印出不合理的日期。
                       這一步實際發生的是「在這個專案裡確認它可以沿用」，所以不早於專案起日；
                       也不可以晚於今天（文件上的日期可能填成未來）。 */
                    $ps0 = trim((string)($prj['start_date'] ?? ''));
                    if ($ps0 !== '' && $ae < $ps0) $ae = $ps0;
                    if ($ps0 !== '' && $as < $ps0) $as = $ps0;
                    if ($ae > $today) $ae = $today;
                    if ($as > $ae)    $as = $ae;
                    [$stc, $ae] = prj_task_status_sync('done', $ae, $today);
                    $set[] = 'act_start=?';  $args[] = $as;
                    $set[] = 'act_end=?';    $args[] = $ae;
                    $set[] = 'status_code=?'; $args[] = $stc;
                    if ((int)($t['progress_auto'] ?? 1)) { $set[] = 'progress=?'; $args[] = 100; }
                    $set[] = 'evidence_json=?'; $args[] = json_encode($used, JSON_UNESCAPED_UNICODE);
                }
            }

            if (!$set) continue;
            $args[] = (int)$t['task_id']; $args[] = $projectId;
            $db->prepare("UPDATE project_task SET " . implode(',', $set) . " WHERE task_id=? AND project_id=?")
               ->execute($args);
            $n++;
        }
    } catch (Throwable $e) {
        return $n;
    }
    return $n;
}

/* ── 預計日期自動排（使用者 2026-09-30 交辦的兩件事，同一支函式解決）─────────────
   使用者原話：「執行規劃表 內若是已存在之案例，無法自動帶入日期／另外不存在之案例應該也要
   可以自動計算後續日期（跨階段要接著算）」。

   兩種案子在這裡是**同一條規則的兩端**，所以刻意不分兩支函式（分兩支就會長出兩套排法）：
     ・**已存在之案例**（不是第一次下訂，料號的圖面／PFMEA／SOP／SIP／製令／報工／檢驗都已經有了）
       ── 那些日期系統本來就偵測得到（prj_task_evidence()），直接拿來當該步驟的預計開始日，
          不必叫人一列一列打。原本只有 prj_auto_fill_tasks() 會用它，而那一支卡在
          prj_act_dates_open()＝**只有核准之後才跑**，所以草稿階段（正是在編排規劃表的時候）
          一個日期都不會帶進來——這就是使用者說「無法自動帶入日期」的原因。
     ・**不存在之案例**（第一次下訂，系統裡什麼紀錄都還沒有）
       ── 沒有東西可以帶，就從專案起日往後依「範本設定的預設工作天數」一路排下去。

   三條界線：
   ① **只填空白**（$mode='empty'）是預設，順路觸發用；$mode='all' 才整份重排，那是使用者按鈕
      並確認過的動作。已經填好的日期不可以被順路觸發偷偷改掉。
   ② **佐證日期夾在專案起日之後**：沿用舊文件的步驟（SOP/SIP/圖面）佐證日常常是好幾年前
      （實測抓到 2022-07-05），拿它當本專案的預計開始會讓時間軸拉出一條莫名的長條。
   ③ **換階段要接著算**：$cursor 走完一個階段不歸零，所以階段 2 的第一步接階段 1 的最後一步。
      「同時」（dep_mode=par）那幾列共用同一個群組開始日，下一個「順序」步驟等整組做完。 */

/** 範本上「步驟名稱 → 預設工作天數」（給既有任務重排時查；範本沒設回 0＝算 1 天） */
function prj_seed_days_map(PDO $db): array
{
    $out = [];
    foreach (array_merge(prj_seed_template($db, 'short'), prj_seed_template($db)) as $g) {
        foreach ((array)($g['tasks'] ?? []) as $t) {
            $n = trim((string)($t['name'] ?? ''));
            if ($n !== '') $out[$n] = max(0, (int)($t['days'] ?? 0));
        }
    }
    return $out;
}

/**
 * 把預計開始／預計完成排好。
 * @param string $mode 'empty'＝只填空白的（順路觸發用）；'all'＝整份重排（覆蓋既有日期）
 * @param array|null $ev 已經算好的佐證清單（呼叫端同一個請求裡本來就要算一次，傳進來免得算兩遍）
 * @return array ['ev'=>由佐證帶入幾列, 'calc'=>由天數推算幾列, 'total'=>共異動幾列, 'note'=>算不出來的原因]
 */
function prj_plan_autofill(PDO $db, int $projectId, ?array $prj = null, string $mode = 'empty', ?array $ev = null): array
{
    $out = ['ev' => 0, 'calc' => 0, 'total' => 0, 'note' => ''];
    try {
        $prj = $prj ?: prj_get($db, $projectId);
        if (!$prj) { $out['note'] = '找不到這個專案'; return $out; }
        if (prj_is_retro($prj)) { $out['note'] = '出貨後彙整的專案不自動產生預計日期，只填實際日期'; return $out; }
        $projSt = trim((string)($prj['start_date'] ?? ''));
        if ($projSt === '') { $out['note'] = '這個專案還沒有填「專案起日」，排不出日程'; return $out; }

        $tasks = prj_tasks($db, $projectId);
        if (!$tasks) { $out['note'] = '這份規劃表還沒有任何步驟'; return $out; }

        $ev      = $ev ?: prj_task_evidence($db, $projectId, $prj);
        $daysMap = prj_seed_days_map($db);
        $upd     = $db->prepare("UPDATE project_task SET plan_start=?, plan_end=? WHERE task_id=? AND project_id=?");

        $cursor = ''; $groupStart = ''; $curGoal = null; $idxInGoal = 0;
        foreach ($tasks as $t) {
            $gid = (int)($t['goal_id'] ?? 0);
            if ($curGoal === null || $gid !== $curGoal) { $curGoal = $gid; $idxInGoal = 0; }
            $dep = ($idxInGoal > 0 && (string)($t['dep_mode'] ?? 'seq') === 'par') ? 'par' : 'seq';
            $idxInGoal++;

            $ps = trim((string)($t['plan_start'] ?? ''));
            $pe = trim((string)($t['plan_end'] ?? ''));

            // 這一步要算幾天：已經排過的用它自己的天數，沒排過的用範本設定，都沒有就 1 天
            $days = ($ps !== '' && $pe !== '') ? prj_plan_days($db, $ps, $pe) : 0;
            if ($days <= 0) $days = (int)($daysMap[trim((string)$t['task_name'])] ?? 0);
            if ($days <= 0) $days = 1;

            // 這一步有沒有現成的佐證日期（好幾種佐證時取最晚的那一天＝全部到齊才算做到）
            $evDate = '';
            foreach (prj_auto_kinds_of((string)$t['task_name'], (string)($t['task_kind'] ?? '')) as $k) {
                $d = (string)($ev[$k]['options'][0]['date'] ?? '');
                if ($d !== '' && $d > $evDate) $evDate = $d;
            }
            if ($evDate !== '' && $evDate < $projSt) $evDate = $projSt;   // ②

            // 照鏈排的話這一步該從哪天開始
            $want = ($dep === 'par' && $groupStart !== '')
                  ? $groupStart
                  : (($cursor === '') ? $projSt : prj_plan_next_workday($db, $cursor));

            $keep = ($mode !== 'all' && $ps !== '' && $pe !== '');       // ①
            if ($keep) {
                $start = $ps; $end = $pe;
            } else {
                $start = ($mode === 'all' || $ps === '') ? ($evDate !== '' ? $evDate : $want) : $ps;
                $end   = prj_plan_end_by_days($db, $start, $days);
                if ($start !== $ps || $end !== $pe) {
                    $upd->execute([$start, $end, (int)$t['task_id'], $projectId]);
                    $out['total']++;
                    if ($evDate !== '' && $start === $evDate) $out['ev']++; else $out['calc']++;
                }
            }
            if ($dep !== 'par' || $groupStart === '') $groupStart = $start;
            if ($end !== '' && $end > $cursor) $cursor = $end;           // ③
        }
    } catch (Throwable $e) {
        $out['note'] = '排程時發生錯誤：' . $e->getMessage();
    }
    return $out;
}

/* ══════════════════════════ 訂單轉專案：第一次下訂偵測與資料完整度 ══════════════════════════
   使用者 2026-09-22 交辦：
     「訂單轉專案 請自動篩選第一次下訂（無舊訂單、BOM、出貨、退貨…紀錄者）」
     「且先幫忙確認此料號是否有完善的訂單、BOM、出貨單、檢驗表(目前尚未電子化)、報工紀錄、料號附件」
     「自動建議所有資料完整優先，但不完整者一樣列出，越完整的列在越上面」

   兩個設計決定：
   ① 「第一次下訂」一律以**料號主檔 id（d_setting.d_id）**判定，不比料號文字
      ——同一個料號文字在 d_setting 常分屬好幾家客戶，比文字會把別家的歷史算進來
      （記憶 bom_client_name_cache／ship_stats_by_dsetting_id 同一條）。
      料號主檔 id 是空的舊訂單無從判定，一律回 null（顯示「無法判定」）而不是硬猜成「是」。
   ② 完整度只「排序與標示」，**不過濾**——使用者明講「不完整者一樣列出」。 */

/* [完整名稱, 小籤上的短名]——短名是因為一列要塞六項，用全名會折成三行、
   142 筆候選就要捲很久（實測列高 28px→68px）。全名放在 title 上，滑過去看得到。 */
const PRJ_READY_ITEMS = [
    'order'  => ['訂單',      '訂單'],
    'bom'    => ['BOM 製令',  'BOM'],
    'ship'   => ['出貨單',    '出貨'],
    'insp'   => ['檢驗表',    '檢驗'],
    'work'   => ['報工紀錄',  '報工'],
    'attach' => ['料號附件',  '附件'],
];

/**
 * 幫候選訂單標上「第一次下訂」與各項資料完整度。
 * 一律批次查（候選最多 500 筆，逐筆查會變成幾千次查詢）。
 */
function prj_order_readiness(PDO $db, array $rows): array
{
    if (!$rows) return $rows;
    $pks = [];
    foreach ($rows as $r) { $pk = (int)($r['ds_pk'] ?? 0); if ($pk > 0) $pks[$pk] = 1; }
    $pks = array_keys($pks);

    $ordFirst = $shipAny = $bomAny = $retAny = $attAny = $workAny = [];
    if ($pks) {
        $in = implode(',', $pks);
        // 每個料號最早的訂單（日期＋id，同一天時用 id 決定先後）
        try {
            foreach ($db->query("SELECT d_id_ID pk, MIN(CONCAT(COALESCE(Order_date,'9999-12-31'), '#', LPAD(Order_id,10,'0'))) k
                                 FROM order_track WHERE d_id_ID IN ($in) GROUP BY d_id_ID")->fetchAll(PDO::FETCH_ASSOC) as $x) {
                $ordFirst[(int)$x['pk']] = (string)$x['k'];
            }
        } catch (Throwable $e) {}
        /* 出貨／退貨／BOM：**最早**那筆用來判「這張訂單之前有沒有歷史」＝是不是第一次下訂；
           **最晚**那筆用來判「這張訂單之後有沒有資料」＝這張訂單自己做到哪裡了。
           只要最晚那筆不早於訂單日，就代表至少有一筆是這張訂單之後才產生的，不必把每一筆都撈回來。 */
        try {
            foreach ($db->query("SELECT d_setting_id pk, MIN(Order_date) d, MAX(Order_date) dmax, COUNT(*) c
                                 FROM is_list WHERE d_setting_id IN ($in) GROUP BY d_setting_id")->fetchAll(PDO::FETCH_ASSOC) as $x) {
                $shipAny[(int)$x['pk']] = ['first' => $x['d'], 'last' => $x['dmax'], 'cnt' => (int)$x['c']];
            }
        } catch (Throwable $e) {}
        try {
            /* 製令沒有可靠的日期欄位（Created_At 是 ERP 匯入時間，實測差好幾天），一律用製令編號回推。
               編號尾 10 碼＝民國年3＋MMDD＋流水3，固定寬度且補零，所以 MIN/MAX 取字串就等於取時間先後。 */
            foreach ($db->query("SELECT d_setting_id pk, MIN(RIGHT(bom,10)) b, MAX(RIGHT(bom,10)) bmax, COUNT(*) c
                                 FROM bom WHERE d_setting_id IN ($in) GROUP BY d_setting_id")->fetchAll(PDO::FETCH_ASSOC) as $x) {
                $bomAny[(int)$x['pk']] = ['first' => prj_bom_open_date((string)$x['b']),
                                          'last'  => prj_bom_open_date((string)$x['bmax']),
                                          'cnt'   => (int)$x['c']];
            }
        } catch (Throwable $e) {}
        try {
            foreach ($db->query("SELECT r.d_setting_id pk, MIN(r.IR_date) d, MAX(r.IR_date) dmax, COUNT(*) c
                                 FROM ir_track r WHERE r.d_setting_id IN ($in) GROUP BY r.d_setting_id")->fetchAll(PDO::FETCH_ASSOC) as $x) {
                $retAny[(int)$x['pk']] = ['first' => $x['d'], 'last' => $x['dmax'], 'cnt' => (int)$x['c']];
            }
        } catch (Throwable $e) { /* 退貨表結構不同時不擋，只是判不出退貨 */ }

        // 料號附件：只認管理員指定的標籤（沒設定＝任何附件都算）
        $catIds = [];
        foreach (explode(',', prj_setting_get($db, 'o2p_attach_cats', '')) as $v) { $v = (int)trim($v); if ($v > 0) $catIds[] = $v; }
        $sql = "SELECT d_id pk, COUNT(*) c FROM part_attachments WHERE d_id IN ($in) AND deleted_at IS NULL";
        if ($catIds) {
            $or = [];
            foreach ($catIds as $c) $or[] = "FIND_IN_SET($c, category_ids)";
            $sql .= ' AND (' . implode(' OR ', $or) . ')';
        }
        $sql .= ' GROUP BY d_id';
        try {
            foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $x) $attAny[(int)$x['pk']] = (int)$x['c'];
        } catch (Throwable $e) {}

        // 報工紀錄：該料號的 BOM 有沒有被報工過（同樣要拿最晚那一筆來判斷是不是這張訂單之後的）
        try {
            foreach ($db->query("SELECT b.d_setting_id pk, MAX(r.report_date) dmax, COUNT(*) c
                                 FROM pm_process_daily_report r
                                 JOIN bom_ing bi ON bi.bom_ing_fid = r.bom_ing_fid
                                 JOIN bom b ON b.bom = bi.bom
                                 WHERE b.d_setting_id IN ($in) GROUP BY b.d_setting_id")->fetchAll(PDO::FETCH_ASSOC) as $x) {
                $workAny[(int)$x['pk']] = ['last' => $x['dmax'], 'cnt' => (int)$x['c']];
            }
        } catch (Throwable $e) {}
    }

    foreach ($rows as &$r) {
        $pk   = (int)($r['ds_pk'] ?? 0);
        $date = (string)($r['Order_date'] ?? '');
        $key  = ($date !== '' ? $date : '9999-12-31') . '#' . str_pad((string)(int)$r['Order_id'], 10, '0', STR_PAD_LEFT);

        /* 第一次下訂：這張就是該料號最早的訂單，而且之前沒有出貨／退貨／製令的歷史 */
        if ($pk <= 0) {
            $r['is_first'] = null;                       // 訂單沒綁料號主檔 id，判不出來（不硬猜）
            $r['first_why'] = '這張訂單沒有綁定料號主檔，無法判定是不是第一次下訂';
        } else {
            $why = [];
            if (($ordFirst[$pk] ?? $key) < $key) $why[] = '有更早的訂單';
            foreach (['ship' => ['出貨', $shipAny], 'bom' => ['製令', $bomAny], 'ret' => ['退貨', $retAny]] as $kk => $pair) {
                $f = $pair[1][$pk]['first'] ?? null;
                if ($f && $date !== '' && $f < $date) $why[] = '訂單日之前就有' . $pair[0] . '紀錄';
            }
            $r['is_first']  = $why ? 0 : 1;
            $r['first_why'] = $why ? implode('、', $why) : '這個料號沒有更早的訂單／製令／出貨／退貨紀錄';
        }

        /* 資料完整度：**只認訂單日之後的資料**（使用者 2026-09-22 指正）。
           「其他資料在訂單日期之後，那必是這筆訂單才產生的資料」——所以製令／出貨／報工
           一律比對「最晚那一筆是不是不早於訂單日」，用全部筆數去算會把**前幾張訂單**做的
           製令與出貨算成這一張的成績，重複下單的料號就會每一列都 100%、完全分不出差別。
           料號附件是**料號本身的屬性**（客戶給的圖多半在報價階段就上傳了），不跟著訂單日篩，
           篩了會讓重複下單的料號一律顯示缺圖面。檢驗表沒有電子化，標 n/a 不列入分母。 */
        $after = static function ($info, $orderDate) {
            if (empty($info) || empty($info['cnt'])) return 0;
            if ($orderDate === '') return 1;                 // 訂單沒有接單日就不篩，有資料就算有
            $last = (string)($info['last'] ?? '');
            return ($last !== '' && $last >= $orderDate) ? 1 : 0;
        };
        $ready = [
            'order'  => ($r['Delivery_date'] && (int)$r['Qty'] > 0) ? 1 : 0,
            'bom'    => $after($bomAny[$pk]  ?? null, $date),
            'ship'   => $after($shipAny[$pk] ?? null, $date),
            'insp'   => null,                              // 檢驗表尚未電子化
            'work'   => $after($workAny[$pk] ?? null, $date),
            'attach' => !empty($attAny[$pk]) ? 1 : 0,
        ];
        $have = 0; $tot = 0;
        foreach ($ready as $v) { if ($v === null) continue; $tot++; if ($v) $have++; }
        $r['ready']       = $ready;
        $r['ready_have']  = $have;
        $r['ready_total'] = $tot;
        $r['ready_pct']   = $tot ? (int)round($have * 100 / $tot) : 0;
    }
    unset($r);
    return $rows;
}

/**
 * 自動送簽核准的「業務日期」可填範圍（2026-09-22 使用者指定）。
 *
 *   預設＝**專案起日**；可以往後改，但一定要**早於最早那張製令的開立日**。
 *   理由是流程本來的先後：先立案核准，才會去開製令——核准日排在製令之後，
 *   印出來的表單就會自相矛盾（製令都開了專案還沒核准）。
 *
 * 邊界處理（都不猜、不硬塞）：
 *   · 還沒有製令 → 沒有上界，最多到今天（未來日期一律不給）
 *   · 專案起日沒填 → 退回專案建檔日；再沒有就用今天
 *   · 算出來的上界比下界還早（專案起日當天就開了製令）→ 上下界都壓成專案起日，
 *     並在 note 講明原因，不要給一個空的區間讓人不知道要填什麼
 */
function prj_auto_sign_range(PDO $db, array $prj, string $today): array
{
    $min = (string)($prj['start_date'] ?? '');
    if ($min === '') $min = substr((string)($prj['created_at'] ?? ''), 0, 10);
    if ($min === '') $min = $today;

    // 最早的製令開立日（一律由製令編號回推，不可用 bom.Created_At＝ERP 匯入時間）
    $bomDate = null;
    try {
        $st = $db->prepare("SELECT bom FROM project_process WHERE project_id=? AND bom<>''");
        $st->execute([(int)$prj['project_id']]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $b) {
            $d = prj_bom_open_date((string)$b);
            if ($d && ($bomDate === null || $d < $bomDate)) $bomDate = $d;
        }
    } catch (Throwable $e) {}

    $note = '';
    if ($bomDate) {
        $max = date('Y-m-d', strtotime($bomDate . ' -1 day'));   // 要早於製令開立日
        $note = '最早的製令開立日是 ' . $bomDate . '，核准日必須早於它（先立案核准才開製令）。';
    } else {
        $max = $today;
        $note = '這個專案還沒有製令，所以只限制不可以填未來日期。';
    }
    if ($max < $min) {
        $max = $min;
        $note = '專案起日（' . $min . '）當天或之前就已經開了製令（' . $bomDate . '），'
              . '所以核准日只能填專案起日。';
    }
    return ['min' => $min, 'max' => $max, 'default' => $min, 'bom_date' => $bomDate, 'note' => $note];
}

/** 專案附件的實體資料夾（鐵律5：走共用 attach_lib，預設在 AS9100 根目錄底下的「專案管理」）。
 *  $ensure=false＝只算出路徑、不建資料夾（設定畫面要顯示「目前實際存放在哪」時用，
 *  光是打開設定跳窗不應該在 NAS 上建出資料夾）。 */
function prj_attach_dir(PDO $db, bool $ensure = true): string
{
    require_once __DIR__ . '/attach_lib.php';
    $dir = eg_attach_dir($db, 'project_attach_dir', '專案管理');
    if ($ensure) eg_attach_ensure_dir($dir);
    return $dir;
}

/** 某個步驟的佐證附件清單 */
function prj_task_attaches(PDO $db, int $taskId): array
{
    $st = $db->prepare("SELECT id, filename, orig_name, file_size, note, uploaded_by_name, uploaded_at
                        FROM project_task_attach WHERE task_id=? AND deleted_at IS NULL ORDER BY id");
    $st->execute([$taskId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** 一整個專案所有步驟的附件數（清單上標「有幾份佐證」用，避免逐列打 API） */
function prj_task_attach_counts(PDO $db, int $projectId): array
{
    $st = $db->prepare("SELECT task_id, COUNT(*) c FROM project_task_attach
                        WHERE project_id=? AND deleted_at IS NULL GROUP BY task_id");
    $st->execute([$projectId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['task_id']] = (int)$r['c'];
    return $out;
}

/* ══════════════════════════ 專案涵蓋的製程 ══════════════════════════
   使用者 2026-09-22 指定：「要可以綁定特定製程，或是不綁定就認定是整張 BOM 所有製程」。
   空值＝全部，所以既有專案不必回頭設定、行為完全不變。 */

/** 專案綁定的製程代號陣列（空陣列＝不限定＝整張 BOM 所有製程） */
function prj_scope_process_ids(?array $prj): array
{
    $raw = (string)($prj['scope_process_no'] ?? '');
    $out = [];
    foreach (explode(',', $raw) as $v) { $v = (int)trim($v); if ($v > 0) $out[] = $v; }
    return array_values(array_unique($out));
}

/** 這道製程算不算在專案範圍內（沒綁定一律算） */
function prj_in_scope(array $scope, $processNo): bool
{
    if (!$scope) return true;
    return in_array((int)$processNo, $scope, true);
}

/**
 * 可以綁的製程候選＝這個專案的 BOM 上實際有的製程（不是整份製程主檔）。
 * 綁一道「這張 BOM 根本沒有的製程」沒有意義，而且會永遠偵測不到進度也不報錯。
 */
function prj_scope_candidates(PDO $db, int $projectId): array
{
    $st = $db->prepare("SELECT pp.process_no,
                               COALESCE(MAX(pn.ProcessName), MAX(pp.process_name)) AS process_name,
                               COUNT(*) AS cnt, MIN(pp.bom_sn) AS first_sn
                        FROM project_process pp
                        LEFT JOIN process_no pn ON pn.ProcessNo = pp.process_no
                        WHERE pp.project_id=? AND pp.process_no IS NOT NULL
                        GROUP BY pp.process_no
                        ORDER BY first_sn, pp.process_no");
    $st->execute([$projectId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['process_no']   = (int)$r['process_no'];
        $r['cnt']          = (int)$r['cnt'];
        $r['process_name'] = (string)($r['process_name'] ?: ('製程' . $r['process_no']));
    }
    unset($r);
    return $rows;
}

/** 綁一張出貨單到專案（只寫 project_shipment，不動 is_list 任何欄位） */
function prj_ship_bind(PDO $db, int $projectId, int $isId, string $by): string
{
    $st = $db->prepare("SELECT IS_number, d_setting_id, Qty FROM is_list WHERE IS_id=?");
    $st->execute([$isId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new RuntimeException('找不到這筆出貨明細');
    $no = $row['IS_number'];
    $db->prepare("INSERT IGNORE INTO project_shipment (project_id, is_id, is_number, ds_pk, qty, added_by, added_at) VALUES (?,?,?,?,?,?,NOW())")
       ->execute([$projectId, $isId, $no, $row['d_setting_id'], $row['Qty'], $by]);
    return (string)$no;
}

function prj_ship_unbind(PDO $db, int $projectId, int $isId): void
{
    $db->prepare("DELETE FROM project_shipment WHERE project_id=? AND is_id=?")->execute([$projectId, $isId]);
}

/**
 * 出貨單搜尋（綁定用）：打出貨單號或料號即時找。
 * 只回「本專案料號以外」也找得到的結果，讓自動清單漏掉的（例如料號主檔 id 沒帶到的舊資料）也綁得進來。
 */
function prj_ship_search(PDO $db, int $projectId, string $kw): array
{
    $kw = trim($kw);
    if ($kw === '') return [];
    $like = '%' . $kw . '%';
    $st = $db->prepare("SELECT s.IS_id, s.IS_number, s.Order_date AS ship_date, s.Qty, s.Unit_price,
                               s.Client_name, s.Order_id, COALESCE(ds.D_Setting_Id, s.Product_id) AS part_no,
                               o.Order_oo, ps.id AS bind_id
                        FROM is_list s
                        LEFT JOIN d_setting ds ON ds.d_id = s.d_setting_id
                        LEFT JOIN order_track o ON o.Order_id = s.Order_id
                        LEFT JOIN project_shipment ps ON ps.is_id = s.IS_id AND ps.project_id = ?
                        WHERE s.IS_number LIKE ? OR ds.D_Setting_Id LIKE ? OR s.Product_id LIKE ?
                        ORDER BY s.Order_date DESC, s.IS_id DESC
                        LIMIT 50");
    $st->execute([$projectId, $like, $like, $like]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) { $r['is_bound'] = $r['bind_id'] !== null ? 1 : 0; }
    unset($r);
    return $rows;
}

/**
 * 把訂單帶出的料號同步進 project_part。
 * 手動掛的（source=manual）永遠不動；由訂單帶進來但訂單已被移出專案的才退場。
 */
function prj_sync_parts_from_orders(PDO $db, int $projectId, string $by): void
{
    $st = $db->prepare("SELECT DISTINCT o.d_id_ID AS ds_pk, o.d_id AS part_no
                        FROM project_order po JOIN order_track o ON o.Order_id=po.order_id
                        WHERE po.project_id=? AND o.d_id_ID IS NOT NULL AND o.d_id_ID>0");
    $st->execute([$projectId]);
    $want = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $want[(int)$r['ds_pk']] = (string)$r['part_no'];

    $ins = $db->prepare("INSERT INTO project_part (project_id, ds_pk, part_no, source, added_by, added_at)
                         VALUES (?,?,?,'order',?,NOW())
                         ON DUPLICATE KEY UPDATE part_no=VALUES(part_no)");
    foreach ($want as $dsPk => $partNo) $ins->execute([$projectId, $dsPk, $partNo, $by]);

    $del = $db->prepare("DELETE FROM project_part
                         WHERE project_id=? AND source='order'
                           AND ds_pk NOT IN (SELECT ds_pk FROM (
                                 SELECT DISTINCT o.d_id_ID AS ds_pk FROM project_order po
                                 JOIN order_track o ON o.Order_id=po.order_id
                                 WHERE po.project_id=? AND o.d_id_ID IS NOT NULL AND o.d_id_ID>0) t)");
    $del->execute([$projectId, $projectId]);
}

/** 這些訂單目前已被哪個專案綁走（轉專案時擋重複並說明在哪，回 [order_id => 專案]） */
function prj_orders_taken(PDO $db, array $orderIds): array
{
    $orderIds = array_values(array_filter(array_map('intval', $orderIds)));
    if (!$orderIds) return [];
    $in = implode(',', array_fill(0, count($orderIds), '?'));
    $st = $db->prepare("SELECT po.order_id, p.project_id, p.project_no, p.project_name
                        FROM project_order po JOIN project p ON p.project_id=po.project_id
                        WHERE po.order_id IN ($in) AND p.is_deleted=0");
    $st->execute($orderIds);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['order_id']] = $r;
    return $out;
}

/** 可轉專案的訂單候選（尚未被任何專案綁走者） */
function prj_order_candidates(PDO $db, array $q): array
{
    $w = ["NOT EXISTS(SELECT 1 FROM project_order po JOIN project p2 ON p2.project_id=po.project_id
                      WHERE po.order_id=o.Order_id AND p2.is_deleted=0)"];
    $p = [];
    // 客戶：模糊比對「客戶ID 或 客戶名稱」（使用者要求，不再提供下拉選單）。
    // 訂單上的 Client_name 是建單當下的文字，客戶主檔改過名的舊訂單只靠它會找不到，
    // 所以另外以 Client_name_ID 反查 customer_list 的簡稱與發票全名一起比對。
    // 多個關鍵字以空白分隔＝每個都要命中（可分散在不同欄位），比照全表搜尋鐵則。
    if (trim((string)($q['cust'] ?? '')) !== '') {
        foreach (preg_split('/\s+/', trim((string)$q['cust'])) as $ct) {
            if ($ct === '') continue;
            $w[] = "(o.Client_name_ID LIKE ? OR o.Client_name LIKE ?
                     OR EXISTS(SELECT 1 FROM customer_list cl WHERE cl.customer_id=o.Client_name_ID
                               AND (cl.customer LIKE ? OR cl.customer_full LIKE ?)))";
            $cl = '%' . $ct . '%';
            array_push($p, $cl, $cl, $cl, $cl);
        }
    }
    if (!empty($q['from'])) { $w[] = 'o.Order_date>=?';    $p[] = $q['from']; }
    if (!empty($q['to']))   { $w[] = 'o.Order_date<=?';    $p[] = $q['to']; }
    if (empty($q['include_closed'])) $w[] = '(o.Order_status IS NULL OR o.Order_status<>9)';
    if (!empty($q['kw'])) {
        foreach (preg_split('/\s+/', trim((string)$q['kw'])) as $t) {
            if ($t === '') continue;
            $w[] = "(o.Order_oo LIKE ? OR o.C_order LIKE ? OR o.d_id LIKE ? OR o.Client_name LIKE ?
                     OR o.Specification LIKE ? OR o.Order_ps LIKE ? OR o.Processing_items LIKE ?)";
            $like = '%' . $t . '%';
            array_push($p, $like, $like, $like, $like, $like, $like, $like);
        }
    }
    $sql = "SELECT o.Order_id, o.Order_oo, o.C_order, o.d_id AS part_no, o.d_id_ID AS ds_pk,
                   o.Client_name, o.Client_name_ID, o.Qty, o.Order_date, o.Delivery_date,
                   o.Processing_items, o.Order_status
            FROM order_track o
            WHERE " . implode(' AND ', $w) . "
            ORDER BY o.Order_date DESC, o.Order_id DESC
            LIMIT 500";
    $st = $db->prepare($sql);
    $st->execute($p);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/* ══════════════════════════ 目標與任務（2-GM-02-02） ══════════════════════════ */

function prj_goals(PDO $db, int $projectId): array
{
    $st = $db->prepare("SELECT * FROM project_goal WHERE project_id=? ORDER BY sort_order, goal_id");
    $st->execute([$projectId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function prj_tasks(PDO $db, int $projectId): array
{
    /* owner_dept_name：負責人是以「哪個部門的身分」被指派的（兼任者靠這欄決定顯示哪個職稱）。
       列印的負責人欄要印部門，所以在這裡一起帶出來，不要讓前端自己拿 id 去查（鐵律4）。 */
    $st = $db->prepare("SELECT t.*, g.goal_name, g.dept_name AS goal_dept_name,
                               d.name AS owner_dept_name
                        FROM project_task t
                        LEFT JOIN project_goal g ON g.goal_id=t.goal_id
                        LEFT JOIN department d ON d.id=t.owner_dept_id
                        WHERE t.project_id=?
                        ORDER BY g.sort_order, t.goal_id, t.sort_order, t.task_id");
    $st->execute([$projectId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * 管理卡「簽核」欄要印的名字（使用者 2026-09-23 要求：一律是承辦人或其單位主管，不可以是
 * 補資料時實際按下儲存的人）。有指派負責人就印負責人（見前端 cardSignerHtml()）；沒指派時
 * 這裡補上該任務所屬部門（owner_dept_id）的單位主管，走全站唯一實作 eg_unit_supervisor()
 * （ai-rules/24），不自己猜人。同一個部門在同一批任務裡只查一次，避免 N+1。
 */
function prj_tasks_attach_supervisor(PDO $db, array $tasks): array
{
    $need = [];
    foreach ($tasks as $t) {
        if (empty($t['owner_id']) && !empty($t['owner_dept_id'])) $need[(int)$t['owner_dept_id']] = true;
    }
    if (!$need) return $tasks;
    $sup = [];
    foreach (array_keys($need) as $deptId) {
        try {
            $r = eg_unit_supervisor($db, 0, $deptId);
            if (!empty($r['id'])) $sup[$deptId] = ['id' => (int)$r['id'], 'name' => (string)$r['name']];
        } catch (Throwable $e) {}
    }
    foreach ($tasks as &$t) {
        if (empty($t['owner_id']) && !empty($t['owner_dept_id']) && isset($sup[(int)$t['owner_dept_id']])) {
            $t['owner_dept_supervisor_id']   = $sup[(int)$t['owner_dept_id']]['id'];
            $t['owner_dept_supervisor_name'] = $sup[(int)$t['owner_dept_id']]['name'];
        }
    }
    unset($t);
    return $tasks;
}

/**
 * 單一任務相對於某個業務日期的狀態。
 * done=已完成／overdue=逾期未完成／doing=進行中／pending=未開始／noplan=沒排日程
 */
function prj_task_state(array $t, string $asof): string
{
    $pe = (string)($t['plan_end'] ?? '');
    $ps = (string)($t['plan_start'] ?? '');
    $ae = (string)($t['act_end'] ?? '');
    // 有填實際完成日時一律由日期決定：回推過去日期時不可拿「目前的進度％」當已完成
    // （progress 是現況欄位，補開/回看舊卡片會把當時還沒做完的任務算成已完成）
    if ($ae !== '') {
        if ($ae <= $asof) return 'done';
    } elseif ((int)($t['progress'] ?? 0) >= 100) {
        return 'done';                       // 做完了但沒填日期，只能採信進度
    }
    if ($pe === '' && $ps === '')            return 'noplan';
    if ($pe !== '' && $pe < $asof)           return 'overdue';
    if ($ps !== '' && $ps <= $asof)          return 'doing';
    return 'pending';
}

/**
 * 「目前應達成基準」自動判定（2-GM-02-03 該欄由甘特日程算，使用者只需填問題與辦法）。
 * 產出一句人看得懂的話，例：
 *   「至 2026.09.30 應完成 3/5 項；已完成 2 項，逾期 1 項（試作首件）；下一項『量產試跑』預計 2026.10.15」
 */
function prj_baseline_text(array $tasks, string $asof): string
{
    if (!$tasks) return '尚未建立主要任務';
    $due = 0; $done = 0; $over = []; $next = null;
    foreach ($tasks as $t) {
        $pe = (string)($t['plan_end'] ?? '');
        $st = prj_task_state($t, $asof);
        if ($pe !== '' && $pe <= $asof) $due++;
        if ($st === 'done') $done++;
        if ($st === 'overdue') $over[] = (string)$t['task_name'];
        if ($st !== 'done' && $pe !== '' && $pe > $asof) {
            if ($next === null || $pe < (string)$next['plan_end']) $next = $t;
        }
    }
    $parts = [];
    $parts[] = '至 ' . eg_fmt_date($asof) . ' 應完成 ' . $due . '/' . count($tasks) . ' 項';
    $parts[] = '已完成 ' . $done . ' 項';
    if ($over) {
        $show = array_slice($over, 0, 3);
        $parts[] = '逾期 ' . count($over) . ' 項（' . implode('、', $show) . (count($over) > 3 ? '…' : '') . '）';
    }
    if ($next) $parts[] = '下一項「' . $next['task_name'] . '」預計 ' . eg_fmt_date($next['plan_end']);
    return implode('；', $parts);
}

/** 甘特軸範圍：優先用專案起迄，沒填就由任務日期推（兩者都沒有時回 null，畫面顯示提示不硬畫） */
function prj_gantt_range(array $prj, array $tasks): ?array
{
    $min = (string)($prj['start_date'] ?? '');
    $max = (string)($prj['end_date'] ?? '');
    foreach ($tasks as $t) {
        foreach (['plan_start', 'plan_end', 'act_start', 'act_end'] as $k) {
            $v = (string)($t[$k] ?? '');
            if ($v === '' || $v === '0000-00-00') continue;
            if ($min === '' || $v < $min) $min = $v;
            if ($max === '' || $v > $max) $max = $v;
        }
    }
    if ($min === '' || $max === '') return null;
    return ['start' => $min, 'end' => $max];
}

/* ══════════════════════════ 製程（由 BOM 帶入） ══════════════════════════ */

/**
 * 專案訂單目前實際的 BOM 製程（唯讀查詢，不動 BOM 任何資料）。
 * bom.o_order_id 存的是 order_track.Order_id 的數字（資料字典寫「o-oo對應訂單編號」是舊註解，
 * 實測 2026-08-20：B-1150820007 的 o_order_id=9233 對應 Order_id=9233，非 Order_oo），
 * 故一律以 Order_id 比對，並排除非數字值（B=備庫、R=訂單重製）。
 */
function prj_bom_rows(PDO $db, int $projectId): array
{
    /* 訂單 → 製令(bom) 的對應有三種寫法，全站都是「三個都要看」（比照 part_cost_lib 的 ppc_bom_order()
       與 shipping_lib 的 A/B 兩路），只認其中一種一定會漏：
         ①bom_order_process_map.order_id ── 真正的對應表，優先
         ②bom.o_order_id ＝ order_track.Order_id（數字，BomTrack_API 的用法）
         ③bom.o_order_id ＝ order_track.Order_oo（訂單單號字串，shipping_lib 的用法）
       實測：全庫 11810 張製令裡有 10213 張（86%）的 o_order_id 是空的，只靠 ②就會「同步 BOM 抓不到任何資料」，
       使用者回報的正是這一種（製令已出貨結案、o_order_id 從頭到尾沒填，但 bom_order_process_map 有對應）。
       另：**刻意不濾 bom.closed_at／state** ── 已結案（出貨完）的製令，它的製程履歷仍然是這個專案的實績，
       要看得到；只濾掉 bi.is_consumed=1（被合併掉的製程列）。 */
    $sql = "SELECT bi.bom_ing_fid, bi.bom, bi.bom_sn, bi.process_no, bi.maker_id_no,
                   bi.sqty, bi.processing_state, bi.QC_check,
                   DATE(bi.outsource_date) AS outsource_date, DATE(bi.return_date) AS return_date,
                   b.d_setting_id AS ds_pk, b.d_id AS part_no, b.closed_at AS bom_closed_at,
                   pn.ProcessName AS process_name, m.maker_id AS maker_name
            FROM (
                    SELECT m1.bom AS bom
                      FROM bom_order_process_map m1
                      JOIN project_order po1 ON po1.order_id = m1.order_id AND po1.project_id = ?
                    UNION
                    SELECT b2.bom
                      FROM bom b2
                      JOIN project_order po2 ON po2.project_id = ?
                      JOIN order_track ot2 ON ot2.Order_id = po2.order_id
                     WHERE b2.o_order_id IS NOT NULL AND b2.o_order_id <> ''
                       AND (b2.o_order_id = CAST(po2.order_id AS CHAR) OR b2.o_order_id = ot2.Order_oo)
                 ) src
            JOIN bom b      ON b.bom  = src.bom
            JOIN bom_ing bi ON bi.bom = b.bom
            LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
            LEFT JOIN maker_list m  ON m.maker_id_no = bi.maker_id_no
            WHERE bi.is_consumed = 0
            ORDER BY b.bom, bi.bom_sn, bi.bom_ing_fid";
    $st = $db->prepare($sql);
    $st->execute([$projectId, $projectId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * 專案的報工紀錄（使用者要求顯示在「關聯資料」）。
 * 兩種來源，一起列出來才完整：
 *   ①廠內報工 pm_process_daily_report（每日製程報工：機台／上機人員／生產人員／產出數／是否完工）
 *   ②委外轉出入 bom_ing_transfer_log（委外製程沒有廠內報工，實績是轉出入紀錄：轉出入日、數量、損耗）
 * 製令的來源沿用 prj_bom_rows() 那三種訂單對應（不可只認 bom.o_order_id，86% 是空的）。
 * 一律唯讀，本頁不會寫回任何生產資料。
 */
function prj_work_reports(PDO $db, int $projectId): array
{
    $src = "SELECT m1.bom AS bom FROM bom_order_process_map m1
              JOIN project_order po1 ON po1.order_id = m1.order_id AND po1.project_id = ?
            UNION
            SELECT b2.bom FROM bom b2
              JOIN project_order po2 ON po2.project_id = ?
              JOIN order_track ot2 ON ot2.Order_id = po2.order_id
             WHERE b2.o_order_id IS NOT NULL AND b2.o_order_id <> ''
               AND (b2.o_order_id = CAST(po2.order_id AS CHAR) OR b2.o_order_id = ot2.Order_oo)";
    $out = [];

    // ① 廠內報工
    try {
        $sql = "SELECT 'in' AS kind, r.report_id AS id, bi.bom, bi.bom_sn, r.report_date AS rdate,
                       pn.ProcessName AS process_name, r.process_no,
                       /* 機台一律優先印**現場編號**（machine_list.field_no），那才是現場看得懂的那一種；
                          沒有現場編號才退回機台名稱（記憶 machine_field_no_display） */
                       COALESCE(NULLIF(ml.field_no,''), ml.machine) AS machine_name,
                       r.machine_id, ml.machine_type_id AS machine_proc_type_id, pn.process_type_id AS proc_type_id,
                       us.user_cname AS setup_user, up.user_cname AS prod_user,
                       r.setup_user_id, r.production_user_id,
                       r.produced_qty AS qty,
                       /* NG數與是否已歸入異常單（使用者 2026-09-24 要求：報工紀錄要看得出良品/NG，
                          且備註要能點出這筆報工歸入哪一張異常單，見 qab_pm_uncovered_reports()
                          同一張 pm_process_daily_ng 表，不另開一份查詢） */
                       COALESCE((SELECT SUM(ng.ng_qty) FROM pm_process_daily_ng ng
                                  WHERE ng.report_id = r.report_id), 0) AS ng_qty,
                       r.abnormal_order_id, qao.abnormal_order_no,
                       r.is_finished, r.remark AS note,
                       r.production_start_time AS t1, r.production_end_time AS t2,
                       r.setup_start_time AS su_t1, r.setup_end_time AS su_t2, r.bom_ing_fid
                  FROM pm_process_daily_report r
                  JOIN bom_ing bi ON bi.bom_ing_fid = r.bom_ing_fid
                  JOIN ($src) srcA ON srcA.bom = bi.bom
                  LEFT JOIN process_no  pn ON pn.ProcessNo = r.process_no
                  LEFT JOIN machine_list ml ON ml.machine_id = r.machine_id
                  LEFT JOIN `user` us ON us.id = r.setup_user_id
                  LEFT JOIN `user` up ON up.id = r.production_user_id
                  LEFT JOIN qa_abnormal_order qao ON qao.id = r.abnormal_order_id AND qao.deleted_at IS NULL
                 ORDER BY r.report_date DESC, r.report_id DESC";
        $st = $db->prepare($sql);
        $st->execute([$projectId, $projectId]);
        $rowsIn = $st->fetchAll(PDO::FETCH_ASSOC);
        /* 機台＋製程編號交叉驗證（使用者要求「請確實確認」）：機台在 machine_list 登記的
           製程種類(machine_type_id→process_type) 跟這筆報工的製程(process_no→process_type_id)
           對不起來，才標警示——不是「機台名稱看起來像不像」這種主觀判斷，兩邊都對得到
           process_type_id 才有依據；任一邊查無分類就不判定（沒登記不代表錯）。 */
        foreach ($rowsIn as &$rr) {
            $mt = $rr['machine_proc_type_id'] ?? null; $pt = $rr['proc_type_id'] ?? null;
            $rr['machine_mismatch'] = ($mt !== null && $pt !== null && (int)$mt !== (int)$pt) ? 1 : 0;
        }
        unset($rr);
        $out = array_merge($out, $rowsIn);
    } catch (Throwable $e) {}

    // ② 委外轉出入
    try {
        $sql = "SELECT 'out' AS kind, tl.transfer_id AS id, tl.bom, tl.bom_sn,
                       DATE(tl.transfer_date) AS rdate,
                       pn.ProcessName AS process_name, bi.process_no,
                       NULL AS machine_name, NULL AS setup_user, NULL AS prod_user,
                       tl.transfer_qty AS qty, NULL AS is_finished, tl.note,
                       mf.maker_id AS maker_from_name, mt.maker_id AS maker_to_name, tl.loss_qty
                  FROM bom_ing_transfer_log tl
                  JOIN ($src) srcB ON srcB.bom = tl.bom
                  LEFT JOIN bom_ing bi ON bi.bom = tl.bom AND bi.bom_sn = tl.bom_sn
                  LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
                  LEFT JOIN maker_list mf ON mf.maker_id_no = tl.maker_from
                  LEFT JOIN maker_list mt ON mt.maker_id_no = tl.maker_to
                 ORDER BY tl.transfer_date DESC, tl.transfer_id DESC";
        $st = $db->prepare($sql);
        $st->execute([$projectId, $projectId]);
        $out = array_merge($out, $st->fetchAll(PDO::FETCH_ASSOC));
    } catch (Throwable $e) {}

    // 依日期由新到舊排（兩種來源混在一起看時序才有意義）
    usort($out, static function ($a, $b) {
        $d = strcmp((string)($b['rdate'] ?? ''), (string)($a['rdate'] ?? ''));
        return $d !== 0 ? $d : ((int)($b['id'] ?? 0) <=> (int)($a['id'] ?? 0));
    });
    return $out;
}

/**
 * 這個專案實際報工用過哪些機台，依製程分組（給 SOP 覆蓋判定用，見 prj_doc_sopsip_map()）。
 * 只看廠內報工（委外沒有機台概念），沿用 prj_work_reports() 同一套三段訂單→製令對應。
 * 回傳 [process_no => [machine_id,…]]。
 */
function prj_process_machine_ids(PDO $db, int $projectId): array
{
    $out = [];
    try {
        $src = "SELECT m1.bom AS bom FROM bom_order_process_map m1
                  JOIN project_order po1 ON po1.order_id = m1.order_id AND po1.project_id = ?
                UNION
                SELECT b2.bom FROM bom b2
                  JOIN project_order po2 ON po2.project_id = ?
                  JOIN order_track ot2 ON ot2.Order_id = po2.order_id
                 WHERE b2.o_order_id IS NOT NULL AND b2.o_order_id <> ''
                   AND (b2.o_order_id = CAST(po2.order_id AS CHAR) OR b2.o_order_id = ot2.Order_oo)";
        $st = $db->prepare("SELECT DISTINCT r.process_no, r.machine_id
                            FROM pm_process_daily_report r
                            JOIN bom_ing bi ON bi.bom_ing_fid = r.bom_ing_fid
                            JOIN ($src) srcA ON srcA.bom = bi.bom
                            WHERE r.machine_id IS NOT NULL AND r.process_no IS NOT NULL");
        $st->execute([$projectId, $projectId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['process_no']][] = (int)$r['machine_id'];
        }
    } catch (Throwable $e) {}
    return $out;
}

/** 同步比對指紋：這些欄位任一變動就算 BOM 製程被改過，要提示專案管理人 */
function prj_bom_sig(array $r): string
{
    return md5(implode('|', [
        (string)($r['bom_sn'] ?? ''), (string)($r['process_no'] ?? ''),
        (string)($r['maker_id_no'] ?? ''), (string)($r['sqty'] ?? ''),
        (string)($r['outsource_date'] ?? ''), (string)($r['return_date'] ?? ''),
        (string)($r['QC_check'] ?? ''), (string)($r['processing_state'] ?? ''),
    ]));
}

/**
 * 把 BOM 製程同步進專案，並記錄變更提示。
 * $silent=true 用於「開啟頁面時的背景同步」（第一次帶入不當成變更，不洗出一堆提示）。
 * 專案端自己加的 note / is_milestone 不會被同步覆蓋。
 */
function prj_bom_sync(PDO $db, int $projectId, string $by, bool $silent = false): array
{
    $live = prj_bom_rows($db, $projectId);
    $st = $db->prepare("SELECT * FROM project_process WHERE project_id=?");
    $st->execute([$projectId]);
    $old = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $old[(string)$r['bom'] . '#' . (int)$r['bom_ing_fid']] = $r;
    $oldBoms = [];
    foreach ($old as $r) $oldBoms[(string)$r['bom']] = true;

    $added = 0; $changed = 0; $removed = 0; $newBoms = [];
    $chg = $db->prepare("INSERT INTO project_bom_change (project_id, bom, change_type, detail, detected_at)
                         VALUES (?,?,?,?,NOW())");
    $ins = $db->prepare("INSERT INTO project_process
            (project_id, ds_pk, bom, bom_ing_fid, bom_sn, process_no, process_name, maker_id_no, maker_name,
             sqty, outsource_date, return_date, qc_check, state, sig, synced_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())
            ON DUPLICATE KEY UPDATE bom_sn=VALUES(bom_sn), process_no=VALUES(process_no),
                process_name=VALUES(process_name), maker_id_no=VALUES(maker_id_no), maker_name=VALUES(maker_name),
                sqty=VALUES(sqty), outsource_date=VALUES(outsource_date), return_date=VALUES(return_date),
                qc_check=VALUES(qc_check), state=VALUES(state), ds_pk=VALUES(ds_pk),
                sig=VALUES(sig), synced_at=NOW()");

    $seen = [];
    foreach ($live as $r) {
        $key = (string)$r['bom'] . '#' . (int)$r['bom_ing_fid'];
        $seen[$key] = true;
        $sig = prj_bom_sig($r);
        $prev = $old[$key] ?? null;
        $ins->execute([
            $projectId, $r['ds_pk'] ?: null, $r['bom'], (int)$r['bom_ing_fid'], $r['bom_sn'],
            $r['process_no'], $r['process_name'], $r['maker_id_no'], $r['maker_name'],
            $r['sqty'], $r['outsource_date'] ?: null, $r['return_date'] ?: null,
            $r['QC_check'], $r['processing_state'], $sig,
        ]);
        if (!$prev) {
            $added++;
            if (!isset($oldBoms[(string)$r['bom']])) $newBoms[(string)$r['bom']] = true;
            if (!$silent && isset($oldBoms[(string)$r['bom']])) {
                $chg->execute([$projectId, $r['bom'], 'added',
                    '新增製程：' . ($r['process_name'] ?: ('製程' . $r['process_no'])) . '（序號 ' . $r['bom_sn'] . '）']);
            }
        } elseif ((string)$prev['sig'] !== $sig) {
            $changed++;
            if (!$silent) {
                $chg->execute([$projectId, $r['bom'], 'changed',
                    '製程異動：' . ($r['process_name'] ?: ('製程' . $r['process_no'])) . '（序號 ' . $r['bom_sn'] . '）'
                    . prj_bom_diff_text($prev, $r)]);
            }
        }
    }
    // 整張 BOM 第一次進來（含背景同步）一律提示：這是「BOM 開立後自動帶入」要讓專案管理人知道的事
    foreach (array_keys($newBoms) as $bomNo) {
        $chg->execute([$projectId, $bomNo, 'bom_added', '新的製令單 ' . $bomNo . ' 已開立並帶入製程']);
    }
    // 消失的製程（BOM 被刪列或整張退掉）
    foreach ($old as $key => $r) {
        if (isset($seen[$key])) continue;
        $removed++;
        $db->prepare("DELETE FROM project_process WHERE id=?")->execute([(int)$r['id']]);
        if (!$silent) {
            $chg->execute([$projectId, $r['bom'], 'removed',
                '製程已移除：' . ($r['process_name'] ?: ('製程' . $r['process_no'])) . '（序號 ' . $r['bom_sn'] . '）']);
        }
    }
    return ['added' => $added, 'changed' => $changed, 'removed' => $removed, 'total' => count($live)];
}

/** 變更提示的差異描述（只列真的變了的欄位，讓提示看得懂改了什麼） */
function prj_bom_diff_text(array $prev, array $now): string
{
    $map = [
        'bom_sn'      => '加工順序',
        'process_no'  => '製程',
        'maker_id_no' => '廠商',
        'sqty'        => '發包數',
        'outsource_date' => '發包日',
        'return_date' => '回廠日',
    ];
    $nowMap = $now + ['QC_check' => $now['QC_check'] ?? null];
    $diff = [];
    foreach ($map as $k => $label) {
        $a = (string)($prev[$k] ?? '');
        $b = (string)($nowMap[$k] ?? '');
        if ($a === $b) continue;
        if ($k === 'maker_id_no') { $a = (string)($prev['maker_name'] ?? $a); $b = (string)($now['maker_name'] ?? $b); }
        if ($k === 'process_no')  { $a = (string)($prev['process_name'] ?? $a); $b = (string)($now['process_name'] ?? $b); }
        if (in_array($k, ['outsource_date', 'return_date'], true)) {
            $a = $a !== '' ? eg_fmt_date($a) : '(空)';
            $b = $b !== '' ? eg_fmt_date($b) : '(空)';
        }
        $diff[] = $label . ' ' . ($a === '' ? '(空)' : $a) . '→' . ($b === '' ? '(空)' : $b);
    }
    return $diff ? '：' . implode('、', $diff) : '';
}

function prj_processes(PDO $db, int $projectId, ?array $prj = null): array
{
    // process_type_id/name 一併帶出：多製程專案要能依「製程大類」設定最終檢驗認列範圍
    // （使用者 2026-09-23 要求），不在前端另外現查一次。
    $st = $db->prepare("SELECT pp.*, COALESCE(ds.D_Setting_Id, '') AS part_no,
                               pn.process_type_id, pt.process_type AS process_type_name
                        FROM project_process pp
                        LEFT JOIN d_setting ds ON ds.d_id=pp.ds_pk
                        LEFT JOIN process_no pn ON pn.ProcessNo=pp.process_no
                        LEFT JOIN process_type pt ON pt.process_type_id=pn.process_type_id
                        WHERE pp.project_id=?
                        ORDER BY pp.bom, pp.bom_sn, pp.id");
    $st->execute([$projectId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    // 專案綁定製程時標出哪幾道在範圍內（刻意標示不刪除：BOM 的完整製程鏈本來就該看得到，
    // 只是進度判定與統計只認範圍內那幾道）
    $scope = prj_scope_process_ids($prj);
    foreach ($rows as &$r) { $r['in_scope'] = prj_in_scope($scope, $r['process_no']) ? 1 : 0; }
    unset($r);
    return $rows;
}

/**
 * 專案的「資料完整度」（使用者 2026-09-24 交辦：文件備齊總覽／文件檢核只管六份技術文件，
 * 還要能檢核 BOM 底下實際生產資料是否齊全——BOM／包裝檢驗／報工紀錄／出貨單）。
 * 使用者拍板：**以製令（BOM）為單位**逐項檢核（不是料號）——這幾項天生掛在訂單或製令上，
 * 不像 PFMEA/SOP 那樣一個料號一份；另外開一個區塊，不併進文件檢核那張表。
 *
 * 判定規則（使用者拍板，2026-09-24 對話）：
 *   ①BOM 製程鏈上每一道製程（排除 state='skip'、排除 source='manual' 尚未真正開立的預排列）
 *     都要有線上檢驗紀錄（qc_check_form，SUBMITTED／LOCKED 任一筆即算）。刻意**不**套用
 *     專案的「製程範圍」narrowing——使用者原話：「這邊選定只有納入齒研製程，但其實前面
 *     客供料跟最後包裝的檢驗全部都要有」，範圍只影響 SOP/SIP 覆蓋判定（prj_doc_sopsip_map），
 *     不影響這裡的完整度檢核。
 *   ②其中製程名稱含「包裝」的那一道不會有 qc_check_form（使用者原話：「包裝是不會有QC
 *     檢驗紀錄表，是另外在待包裝頁面有包裝檢驗紀錄表」），改查 qc_packing_inspection
 *     （bom_ing_fid 對得到才算精準；沒填 fid 的舊資料退回比對 bom 整張）。
 *   ③報工紀錄：這道製程有沒有被報工過，沿用既有 prj_work_reports()（廠內／委外轉出入
 *     兩種來源都算），不另寫一份查詢。
 *   ④首件檢驗（FAI）：這張製令底下任一道製程有 qc_check_form insp_kind='FIRST' 的
 *     SUBMITTED／LOCKED 紀錄即算——這是全站唯一線上首件檢驗來源（inspection_entry_v2.php），
 *     不分道別（首件本來就整批只驗一次）。
 *   ⑤出貨單：優先看 is_bom_map（出貨↔製令的精準分配表，trace_chain_lib 用的那張）；
 *     **這張表目前全站仍是 0 筆**（2026-09-03 才新增，舊資料還沒人綁過），只認它會讓每一張
 *     BOM 都顯示「缺出貨單」而失真，所以查無精準綁定時退回「這個料號在此製令完工日之後
 *     有沒有出貨」（is_list，比照 prj_order_readiness() 同一種「after」判斷法），並標明
 *     是推測還是精準綁定，讓人分得出可信度。
 *   ⑥異常單／矯正單：**只顯示不列入缺件**（使用者原話：「有資料才顯示，因為是異常紀錄
 *     所以平常不需要有」）。
 *   ⑦BOM總數／NG總數（2026-09-24 追加交辦）：BOM總數＝`bom.sqty`（欄位註解本來就寫「總數」，
 *     跟 bom_ing.sqty 每站固定投入量是兩件事）；NG總數＝逐站加總 pm_process_daily_ng
 *     （與 qab_pm_uncovered_reports() 同一張表，不分有沒有已歸入異常單，這裡要的是累積事實）。
 *     使用者拍板「只要有NG一定要有報廢單」——NG總數>0卻沒有任一張異常單配過報廢單號
 *     （qa_abnormal_order.scrap_no）就列為缺件，跟⑥不同：這條**要**算進 missing_cnt。
 *   ⑧製程報告（2026-09-30 交辦）：`views/pm/part_viewer.php`「設定標籤」讓管理員把 ERP/資材報告
 *     檔名標籤（例「-T」齒研）勾成「報告」並綁定「屬於哪個製程大類」（`is_report`／`process_type_id`，
 *     唯一來源仍是 `system_parameters('BOM_FILE_TAGS','tags_config')`，本函式不另存一份）。
 *     這裡逐製令、逐道製程比對它的**製程大類**有沒有被綁報告標籤——有綁才要求、沒綁的製程大類
 *     不強求（不是每個製程都要有外部報告）；同一張製令同一個大類出現好幾道製程時只查一次。
 *     **刻意限定只查這一張製令自己的檔**（`eg_bom_report_files_for_part()` 的 `$onlyBom`）——
 *     同一料號常有好幾張製令（重複下單、分批），不限定的話會拿別張製令的舊報告誤判成「已齊全」。
 *     缺件時算進 missing_cnt（與線上檢驗同等級，因為它跟②③一樣是「這道製程做完了沒有證明文件」）。
 * 已結案很久的製令一樣要檢核（不濾 bom.closed_at，同 prj_bom_rows()/prj_processes() 的既有決定）。
 *
 * 已知未涵蓋、需要使用者進一步定案的項目（2026-09-24 對話中一併提到，尚未有足夠依據判定）：
 *   ・「出貨報告」——站上目前查無這個名稱對應的既有模組，需要使用者指出是哪一份文件／頁面。
 *   ・「單一製程」旗標——使用者提到要在基本資料加一個「是否為單一製程」勾選讓負責人自己標，
 *     用來讓單一製程的專案不必要求出貨檢驗紀錄；本次尚未加這個欄位，也還沒把它套進這裡的判定。
 */
function prj_data_readiness(PDO $db, int $projectId): array
{
    $procs = prj_processes($db, $projectId);
    $boms = [];
    foreach ($procs as $r) {
        if ((string)($r['source'] ?? 'bom') === 'manual') continue;   // 手動預排的還不是真的製令
        $bom = (string)$r['bom'];
        if ($bom === '') continue;
        if ((string)($r['state'] ?? '') === 'skip') continue;
        $fid = (int)$r['bom_ing_fid'];
        if ($fid <= 0) continue;
        if (!isset($boms[$bom])) {
            $boms[$bom] = ['bom' => $bom, 'part_no' => (string)($r['part_no'] ?? ''),
                           'ds_pk' => (int)($r['ds_pk'] ?? 0), 'steps' => []];
        }
        $nm = (string)($r['process_name'] ?? '');
        $boms[$bom]['steps'][] = [
            'fid' => $fid, 'bom_sn' => (int)$r['bom_sn'], 'process_no' => (int)$r['process_no'],
            'process_name' => $nm, 'is_pack' => (mb_strpos($nm, '包裝') !== false),
            'return_date' => (string)($r['return_date'] ?? ''), 'outsource_date' => (string)($r['outsource_date'] ?? ''),
            // 製程大類：判斷這一道要不要對到「報告」用（part_viewer.php「設定標籤」勾選 is_report
            // 且綁定 process_type_id 的檔名標籤），見下方⑧
            'process_type_id' => (int)($r['process_type_id'] ?? 0) ?: null,
            'process_type_name' => (string)($r['process_type_name'] ?? ''),
        ];
    }
    if (!$boms) return [];

    $fids = [];
    foreach ($boms as $b) foreach ($b['steps'] as $s) $fids[] = $s['fid'];
    $fids = array_values(array_unique($fids));

    // 各製程線上檢驗（qc_check_form）：任一 SUBMITTED/LOCKED 紀錄即算；FIRST 另外標成首件佐證
    $inspOf = []; $faiOf = [];
    if ($fids) {
        $in = implode(',', array_map('intval', $fids));
        try {
            foreach ($db->query("SELECT bom_ing_fid, insp_kind FROM qc_check_form
                                  WHERE bom_ing_fid IN ($in) AND status IN ('SUBMITTED','LOCKED')")
                        ->fetchAll(PDO::FETCH_ASSOC) as $x) {
                $fid = (int)$x['bom_ing_fid'];
                $inspOf[$fid] = 1;
                if ((string)$x['insp_kind'] === 'FIRST') $faiOf[$fid] = 1;
            }
        } catch (Throwable $e) {}
    }

    // 包裝檢驗（qc_packing_inspection）：bom_ing_fid 對得到才算精準，否則退回比對整張 bom
    $packFidOf = []; $packBomOf = [];
    try {
        foreach ($db->query("SELECT bom_ing_fid, bom FROM qc_packing_inspection")->fetchAll(PDO::FETCH_ASSOC) as $x) {
            if ((int)$x['bom_ing_fid'] > 0) $packFidOf[(int)$x['bom_ing_fid']] = 1;
            if ((string)$x['bom'] !== '') $packBomOf[(string)$x['bom']] = 1;
        }
    } catch (Throwable $e) {}

    // 報工：沿用 prj_work_reports()，依 bom_ing_fid（廠內）與 bom#bom_sn（委外轉出入）分別索引
    $workFidOf = []; $workBomSnOf = [];
    foreach (prj_work_reports($db, $projectId) as $r) {
        if (($r['kind'] ?? '') === 'in' && (int)($r['bom_ing_fid'] ?? 0) > 0) $workFidOf[(int)$r['bom_ing_fid']] = 1;
        elseif (($r['kind'] ?? '') === 'out') $workBomSnOf[(string)$r['bom'] . '#' . (int)$r['bom_sn']] = 1;
    }

    $bomList = array_keys($boms);
    $ph = $bomList ? implode(',', array_fill(0, count($bomList), '?')) : '';

    // 這張製令是否已結案（決定「開啟哪一頁查」：BOM 總表只列未完工的製令，已完工的要連
    // 「已完工BOM查詢列印」，即使只帶 BOM 編號在 BOM 總表也是 0 列——同 data_audit.php 的既有作法）
    // bom.sqty 就是這張製令的「總數」（欄位註解寫的就是「總數」），與 bom_ing.sqty
    // 每一站的固定投入量是兩件事，這裡要的是使用者要看的 BOM 總數（2026-09-24 交辦）。
    $closedOf = []; $bomQtyOf = [];
    try {
        $st = $db->prepare("SELECT bom, closed_at, sqty FROM bom WHERE bom IN ($ph)");
        $st->execute($bomList);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) {
            $closedOf[(string)$x['bom']] = !empty($x['closed_at']);
            $bomQtyOf[(string)$x['bom']] = (int)($x['sqty'] ?? 0);
        }
    } catch (Throwable $e) {}

    // NG 總數：逐站加總 pm_process_daily_ng（與 qab_pm_uncovered_reports() 同一張表，
    // 這裡要的是這張製令目前為止全部報工累積出來的 NG，不分有沒有已歸入異常單）。
    $ngOfFid = [];
    if ($fids) {
        try {
            $inF = implode(',', array_map('intval', $fids));
            foreach ($db->query("SELECT pdr.bom_ing_fid, COALESCE(SUM(ng.ng_qty),0) AS ng_qty
                                  FROM pm_process_daily_report pdr
                                  LEFT JOIN pm_process_daily_ng ng ON ng.report_id = pdr.report_id
                                  WHERE pdr.bom_ing_fid IN ($inF)
                                  GROUP BY pdr.bom_ing_fid")->fetchAll(PDO::FETCH_ASSOC) as $x) {
                $ngOfFid[(int)$x['bom_ing_fid']] = (int)$x['ng_qty'];
            }
        } catch (Throwable $e) {}
    }

    // 有沒有報廢單：使用者拍板「只要有NG一定要有報廢單」——只認結案配號的（scrap_no 有值），
    // 判定寫入異常單／矯正單同一段之後，這裡先只要「有沒有」。
    $scrapOf = [];
    try {
        $st = $db->prepare("SELECT DISTINCT bom_no FROM qa_abnormal_order
                             WHERE bom_no IN ($ph) AND deleted_at IS NULL
                               AND scrap_no IS NOT NULL AND scrap_no <> ''");
        $st->execute($bomList);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $b) $scrapOf[(string)$b] = 1;
    } catch (Throwable $e) {}

    // 出貨單：精準綁定（is_bom_map）優先，查無精準綁定才退回料號在完工日之後有沒有出貨
    $shipExact = [];
    try {
        $st = $db->prepare("SELECT DISTINCT bom FROM is_bom_map WHERE bom IN ($ph)");
        $st->execute($bomList);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $b) $shipExact[(string)$b] = 1;
    } catch (Throwable $e) {}
    $shipByPart = [];   // ds_pk => 最晚出貨日
    $shipListOf = [];   // ds_pk => 訂單日之後的出貨單
    $pks = array_values(array_unique(array_filter(array_map(static fn($b) => (int)$b['ds_pk'], $boms))));
    if ($pks) {
        try {
            $inP = implode(',', array_map('intval', $pks));
            foreach ($db->query("SELECT d_setting_id pk, MAX(Order_date) dmax FROM is_list
                                  WHERE d_setting_id IN ($inP) GROUP BY d_setting_id")->fetchAll(PDO::FETCH_ASSOC) as $x) {
                $shipByPart[(int)$x['pk']] = (string)$x['dmax'];
            }
        } catch (Throwable $e) {}
    }

    try {
        $st = $db->prepare("SELECT s.d_setting_id pk, s.IS_number no, s.Order_date d, SUM(s.Qty) qty
                              FROM project_order po JOIN order_track o ON o.Order_id=po.order_id
                              JOIN is_list s ON s.d_setting_id=o.d_id_ID AND s.Order_date>=o.Order_date
                             WHERE po.project_id=? GROUP BY s.d_setting_id, s.IS_number, s.Order_date ORDER BY s.Order_date");
        $st->execute([$projectId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) $shipListOf[(int)$x['pk']][] = ['no' => $x['no'], 'date' => $x['d'], 'qty' => (int)$x['qty']];
    } catch (Throwable $e) {}
    $missOwner = prj_missing_owners($db);

    // 異常單／矯正單（只顯示，不算缺件）
    $abnOf = []; $carOf = [];
    try {
        $st = $db->prepare("SELECT bom_no, abnormal_order_no FROM qa_abnormal_order WHERE bom_no IN ($ph) AND deleted_at IS NULL");
        $st->execute($bomList);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) $abnOf[(string)$x['bom_no']][] = (string)$x['abnormal_order_no'];
    } catch (Throwable $e) {}
    try {
        $st = $db->prepare("SELECT bom_no, car_no FROM car_order WHERE status<>'stopped' AND bom_no IN ($ph)");
        $st->execute($bomList);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) $carOf[(string)$x['bom_no']][] = (string)$x['car_no'];
    } catch (Throwable $e) {}

    // 製程報告（⑧）：哪些製程大類被管理員綁了「報告」標籤，決定要不要對這一道製程要求報告
    // （唯一來源 eg_bom_file_tags_all()，part_viewer.php「設定標籤」維護，本函式不另存一份）
    $reportTypeIds = [];
    try {
        foreach (eg_bom_file_tags_all($db) as $t) {
            if (!empty($t['is_report']) && !empty($t['process_type_id'])) $reportTypeIds[(int)$t['process_type_id']] = true;
        }
    } catch (Throwable $e) {}

    $st = $db->prepare("SELECT 1 FROM project_order WHERE project_id=? LIMIT 1");
    $st->execute([$projectId]);
    $orderPks = (bool)$st->fetchColumn();

    $out = [];
    foreach ($boms as $bom => $b) {
        $steps = $b['steps'];
        usort($steps, static fn($a, $c) => $a['bom_sn'] <=> $c['bom_sn']);
        $missing = [];
        $stepRows = [];
        $hasFai = false; $hasWork = false;
        $finishDate = '';
        $ngTotal = 0;
        foreach ($steps as $s) {
            $fid = $s['fid'];
            $ngTotal += $ngOfFid[$fid] ?? 0;
            $d = $s['return_date'] ?: $s['outsource_date'];
            if ($d && $d > $finishDate) $finishDate = $d;
            if ($s['is_pack']) {
                $ok = !empty($packFidOf[$fid]) || !empty($packBomOf[$bom]);
                $stepRows[] = ['fid' => $fid, 'name' => $s['process_name'], 'kind' => 'pack', 'ok' => $ok ? 1 : 0];
                if (!$ok) $missing[] = $s['process_name'] . '（包裝檢驗）';
            } else {
                $ok = !empty($inspOf[$fid]);
                $stepRows[] = ['fid' => $fid, 'name' => $s['process_name'], 'kind' => 'insp', 'ok' => $ok ? 1 : 0];
                if (!$ok) $missing[] = $s['process_name'] . '（線上檢驗）';
            }
            if (!empty($faiOf[$fid])) $hasFai = true;
            if (!empty($workFidOf[$fid]) || !empty($workBomSnOf[$bom . '#' . $s['bom_sn']])) $hasWork = true;
        }
        if (!$hasFai) $missing[] = 'FAI 首件檢驗';
        if (!$hasWork) $missing[] = '報工紀錄';

        // ⑧製程報告：這張製令涵蓋的製程大類裡，哪幾個被管理員綁了「報告」標籤就要查（同一大類只查一次）
        $reportRows = []; $seenType = [];
        foreach ($steps as $s) {
            $tid = (int)($s['process_type_id'] ?? 0);
            if ($tid <= 0 || empty($reportTypeIds[$tid]) || isset($seenType[$tid])) continue;
            $seenType[$tid] = 1;
            $files = eg_bom_report_files_for_part($db, (int)$b['ds_pk'], $tid, $bom);
            $f = $files[0] ?? null;   // 一個大類理論上只會設一個標籤；真的設了好幾個就取第一份
            $reportRows[] = [
                'type_id' => $tid, 'type_name' => $s['process_type_name'] ?: $s['process_name'],
                'ok' => $f ? 1 : 0,
                'file_name' => $f['file_name'] ?? null, 'file_label' => $f['label'] ?? null, 'file_date' => $f['date'] ?? null,
            ];
            if (!$f) $missing[] = ($s['process_type_name'] ?: $s['process_name']) . '（報告）';
        }

        /* 出貨：訂單日之後的出貨就算（2026-12-30 修正）。原本要求出貨日不早於各製程最晚的回廠／發包日，
           包裝回廠晚一天登錄就整張被判成未出貨；日期矛盾改由 prj_date_warnings() 警示，不影響判定。
           手動預掛、沒有訂單的料號才退回舊規則。 */
        $shipList = $shipListOf[(int)$b['ds_pk']] ?? [];
        $shipMode = '';
        if (!empty($shipExact[$bom])) { $shipMode = 'exact'; }
        elseif ($shipList) { $shipMode = 'guess'; }
        elseif (!$orderPks) {
            $lastShip = $shipByPart[(int)$b['ds_pk']] ?? '';
            if ($lastShip !== '' && ($finishDate === '' || $lastShip >= $finishDate)) $shipMode = 'guess';
        }
        if ($shipMode === '') $missing[] = '出貨單';

        // 使用者拍板：只要這張製令累積出來的 NG 總數 > 0，就一定要有報廢單（scrap_no），
        // 沒有的話列為缺件，不是「異常單／矯正單」那種只顯示不列缺件的性質。
        $hasScrap = !empty($scrapOf[$bom]);
        if ($ngTotal > 0 && !$hasScrap) $missing[] = '報廢單（NG ' . $ngTotal . '）';

        $out[] = [
            'bom' => $bom, 'part_no' => $b['part_no'], 'ds_pk' => $b['ds_pk'],
            'closed' => !empty($closedOf[$bom]) ? 1 : 0,
            'bom_qty' => $bomQtyOf[$bom] ?? 0, 'ng_total' => $ngTotal, 'has_scrap' => $hasScrap ? 1 : 0,
            'steps' => $stepRows, 'fai' => $hasFai ? 1 : 0, 'work' => $hasWork ? 1 : 0,
            'ship' => $shipMode !== '' ? 1 : 0, 'ship_mode' => $shipMode,
            'reports' => $reportRows,
            'ship_list' => $shipList,
            'missing' => $missing, 'missing_cnt' => count($missing),
            'missing_owner' => array_map(static function ($m) use ($missOwner) {
                $k = 'report';
                if (strpos($m, '（包裝檢驗）') !== false) $k = 'pack';
                elseif (strpos($m, '（線上檢驗）') !== false) $k = 'insp';
                elseif (strpos($m, 'FAI') === 0) $k = 'fai';
                elseif ($m === '報工紀錄') $k = 'work';
                elseif ($m === '出貨單') $k = 'ship';
                elseif (strpos($m, '報廢單') === 0) $k = 'scrap';
                return $missOwner[$k] ?? '';
            }, $missing),
            'abnormal' => $abnOf[$bom] ?? [], 'car' => $carOf[$bom] ?? [],
        ];
    }
    usort($out, static fn($a, $c) => strcmp((string)$a['bom'], (string)$c['bom']));
    return $out;
}

/**
 * 管理員手動修改發包日／回廠日（使用者明確要求，含「不在本專案範圍」的製程列也要能改）。
 * 這是本模組唯一破例會寫回 bom_ing 的地方——別處一律唯讀（見 prj_bom_rows()/prj_work_reports()
 * 的說明），這裡刻意獨立成一支、限定管理員呼叫，方便日後追查誰動過原始生產資料。
 * 同時把 project_process 的鏡像欄位一起更新，不然「同步 BOM」或變更偵測下一次跑就會把
 * 剛改的值蓋掉，或誤判成「BOM 被外部改過」而跳提示。
 *
 * 2026-09-24：實際的驗證與寫入規則（移轉憑單日期硬擋／品管包裝檢驗日期提醒／狀態自動推導）
 * 已抽成 bom_process_date_lib.php 的 bomp_admin_set_dates()（唯一實作，與
 * views/pm/OreadyReply_completed_query.php 的管理員修正共用同一套，不在這裡另寫一份）；
 * 這裡只保留「這道製程屬不屬於本專案」的守門與 project_process 鏡射。
 * 回傳值改為透傳 bomp_admin_set_dates() 的結果（ok/blocked/warning/row），
 * 呼叫端（Project_API.php）要依此分辨「硬擋」與「只是提醒、可確認後重送」兩種情況。
 */
function prj_bom_dates_admin_update(PDO $db, int $projectId, int $bomIngFid, $outsourceDate, $returnDate, array $user, bool $ackWarning = false): array
{
    require_once __DIR__ . '/bom_process_date_lib.php';
    $st = $db->prepare("SELECT pp.id FROM project_process pp WHERE pp.project_id=? AND pp.bom_ing_fid=? LIMIT 1");
    $st->execute([$projectId, $bomIngFid]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new RuntimeException('這道製程不屬於本專案，或尚未同步 BOM');

    $r = bomp_admin_set_dates($db, $bomIngFid, $outsourceDate, $returnDate, $user, $ackWarning);
    if (!empty($r['ok'])) {
        // state 鏡射也要一併同步，不然改完日期後這裡顯示的還是舊狀態，要等下一次「同步BOM」才會更新
        $db->prepare("UPDATE project_process SET outsource_date=?, return_date=?, state=? WHERE id=?")
           ->execute([$r['row']['outsource_date'], $r['row']['return_date'], $r['row']['processing_state'], $row['id']]);
        $db->prepare("INSERT INTO audit_log (action_type, target_type, target_id, target_name, changes, user_id, operator, created_at)
                     VALUES ('update','project_bom_date',?,?,?,?,?,NOW())")
           ->execute([(string)$bomIngFid, '專案#' . $projectId . ' 製令列#' . $bomIngFid,
                      json_encode(['outsource_date' => $r['row']['outsource_date'], 'return_date' => $r['row']['return_date'],
                                   'processing_state' => [$r['row']['prev_state'], $r['row']['processing_state']]], JSON_UNESCAPED_UNICODE),
                      (int)($user['id'] ?? 0), (string)($user['user_cname'] ?? 'system')]);
    }
    return $r;
}

/**
 * 尚未開 BOM 的新專案，負責人先手動建立預計製程順序（使用者 2026-09-23 要求）。
 * 製程本身查 process_no 主檔（ss_proc_row，共用 sopsip_lib 的唯一實作，不另外寫一份），
 * 不存在的製程編號一律擋下。
 */
function prj_process_manual_add(PDO $db, int $projectId, int $processNo, string $by): array
{
    require_once __DIR__ . '/sopsip_lib.php';
    $row = ss_proc_row($db, $processNo);
    if (!$row) throw new RuntimeException('查無此製程編號');
    $st = $db->prepare("SELECT MIN(bom_ing_fid) FROM project_process WHERE project_id=? AND source='manual'");
    $st->execute([$projectId]);
    $next = (int)($st->fetchColumn() ?: 0);
    $next = ($next >= 0) ? -1 : ($next - 1);
    $sn = (int)$db->query("SELECT COALESCE(MAX(bom_sn),0)+10 FROM project_process WHERE project_id=" . (int)$projectId)->fetchColumn();
    $db->prepare("INSERT INTO project_process (project_id, bom, bom_ing_fid, bom_sn, process_no, process_name, source, synced_at)
                 VALUES (?, 'MANUAL', ?, ?, ?, ?, 'manual', NOW())")
       ->execute([$projectId, $next, $sn, $processNo, (string)($row['process_name'] ?? '')]);
    return ['id' => (int)$db->lastInsertId(), 'process_no' => $processNo, 'process_name' => $row['process_name']];
}

function prj_process_manual_remove(PDO $db, int $projectId, int $id): void
{
    $db->prepare("DELETE FROM project_process WHERE id=? AND project_id=? AND source='manual'")->execute([$id, $projectId]);
}

/**
 * 跨專案文件備齊總覽（使用者 2026-09-23 要求：比照 internal_audit.php 總覽的做法，
 * 一次看到所有專案的文件備齊狀況，不必逐專案點開「文件檢核」分頁才看得到）。
 * 直接重用單一專案本來就有的 prj_doc_check()（唯一判定邏輯，鐵律4——不能為了跨專案
 * 另外寫一套判定，那樣兩處遲早對不起來），逐專案呼叫後攤平成「專案×料號」一列，
 * 並附上專案代號/名稱方便畫面直接顯示與導向，不必前端再拿 id 去 LIST 裡找一次。
 */
function prj_doc_check_overview(PDO $db, bool $includeClosed = false): array
{
    $w = ['is_deleted=0'];
    if (!$includeClosed) $w[] = "status NOT IN ('closed','terminated','rejected')";
    $st = $db->query("SELECT project_id, project_no, project_name, customer_name, owner_name, status
                      FROM project WHERE " . implode(' AND ', $w) . " ORDER BY project_no DESC");
    $projects = $st->fetchAll(PDO::FETCH_ASSOC);

    $rows = [];
    $sum  = ['project_cnt' => 0, 'part_cnt' => 0, 'complete_cnt' => 0, 'missing_cnt' => 0,
             'missing_by_kind' => array_fill_keys(array_keys(PRJ_DOC_CHECKS), 0)];
    foreach ($projects as $p) {
        $pid = (int)$p['project_id'];
        $check = prj_doc_check($db, $pid);
        if (!$check) continue;      // 這個專案還沒有綁定任何料號，無從檢核
        $sum['project_cnt']++;
        foreach ($check as $r) {
            $sum['part_cnt']++;
            if ((int)$r['missing'] === 0) $sum['complete_cnt']++; else $sum['missing_cnt']++;
            foreach (array_keys(PRJ_DOC_CHECKS) as $k) {
                if (empty($r[$k])) $sum['missing_by_kind'][$k]++;
            }
            $rows[] = array_merge($r, [
                'project_id' => $pid, 'project_no' => $p['project_no'], 'project_name' => $p['project_name'],
                'project_status' => $p['status'], 'project_owner_name' => $p['owner_name'],
            ]);
        }
    }
    // 缺件數由多到少排，最需要處理的排最前面
    usort($rows, static fn($a, $b) => (int)$b['missing'] <=> (int)$a['missing']);
    return ['rows' => $rows, 'summary' => $sum];
}

/** 未知悉的 BOM 變更提示（專案清單的紅色徽章與詳情頁的提示條都用這支） */
function prj_bom_alerts(PDO $db, int $projectId, bool $unackedOnly = true): array
{
    $sql = "SELECT * FROM project_bom_change WHERE project_id=?";
    if ($unackedOnly) $sql .= " AND acked_at IS NULL";
    $sql .= " ORDER BY detected_at DESC, id DESC LIMIT 200";
    $st = $db->prepare($sql);
    $st->execute([$projectId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * BOM 開立後由外部呼叫的掛勾：找出這張 BOM 屬於哪個專案並同步。
 * 放在共用庫，開立 BOM 的頁面只要 require 本檔再呼叫一行即可（不在別處重寫一套判斷）。
 */
function prj_on_bom_created(PDO $db, string $bomNo, string $by = 'system'): void
{
    try {
        prj_ensure_schema($db);
        $st = $db->prepare("SELECT po.project_id FROM bom b
                            JOIN project_order po ON CAST(po.order_id AS CHAR) = b.o_order_id
                            JOIN project p ON p.project_id=po.project_id AND p.is_deleted=0
                            WHERE b.bom=? LIMIT 1");
        $st->execute([$bomNo]);
        $pid = (int)$st->fetchColumn();
        if ($pid) prj_bom_sync($db, $pid, $by, false);
    } catch (Throwable $e) {
        // 掛勾失敗絕不能影響 BOM 開立本身；專案端還有手動「同步 BOM」鈕可補
    }
}

/* ══════════════════════════ 文件檢核（四個頁面） ══════════════════════════ */

/**
 * 專案內每個料號的四項文件有無。
 * 判定基準比照各模組自己的既有寫法：
 *   dev_eval：td_dev_eval（part_d_id 為主，手打料號另比 part_no_text）
 *   pfmea   ：pfmea_doc（同上）
 *   type_id ：type_id_ctrl_doc 的項目列有引用到該料號
 *   ext_doc ：外來文件清單有列（料號附件或報價附件，勾選 is_external_doc 的類別）
 *   sop/sip ：SOP／SIP 模組（ss_doc）綁到該料號；SOP 另外接受「該料號的製程都有製程 SOP」，
 *             模組裡查不到才退回舊路的料號附件標籤（詳見 prj_doc_sopsip_map）
 */
function prj_doc_check(PDO $db, int $projectId): array
{
    $parts = prj_parts($db, $projectId);
    if (!$parts) return [];
    $ids = array_map(static fn($r) => (int)$r['ds_pk'], $parts);
    /* 專案有綁定製程時，製程 SOP／SIP 只看**範圍內**那幾道——使用者 2026-09-23 回報
       「專案涵蓋的製程只綁了其中一個，卻還是報缺客供料、包裝」。 */
    /* 專案自己綁定的 SOP／SIP：判定要吃它，畫面也要列得出「綁的是哪幾份」
       （含 ds_pk=0 的全專案綁定），所以只查一次兩邊共用。 */
    $bind = prj_ss_bind_map($db, $projectId, $ids);
    $have = prj_doc_have_map($db, $ids, prj_scope_process_ids(prj_get($db, $projectId)), $bind, $projectId);
    $passed = prj_fai_pass_date($db, $projectId) !== null;
    $out = [];
    foreach ($parts as $r) {
        $dsPk = (int)$r['ds_pk'];
        $row = ['ds_pk' => $dsPk, 'part_no' => $r['part_no'], 'source' => $r['source'],
                'customer_name' => $r['customer_name'], 'missing' => 0, 'missing_before' => 0,
                'ss_bind' => ['sop' => $bind['sop'][$dsPk] ?? [], 'sip' => $bind['sip'][$dsPk] ?? []]];
        foreach (array_keys(PRJ_DOC_CHECKS) as $k) {
            $v  = $have[$k][$dsPk] ?? null;
            $ok = !empty($v);
            $row[$k] = $ok ? 1 : 0;
            // 版次／編號：各表能給什麼就給什麼（使用者要的是版次管控，不分初版/定版）
            $row[$k . '_rev'] = is_array($v) ? (string)($v['rev'] ?? '') : '';
            // 缺件也要講得出「差在哪裡」（製程 SOP 只涵蓋一部分時），否則畫面上只有一個 ✗
            if (!$ok && !empty($have['_note'][$k][$dsPk])) $row[$k . '_rev'] = (string)$have['_note'][$k][$dsPk];
            if (!$ok) {
                // 型態識別在首件通過前本來就還不該建立，這時不算缺件（免得一直亮紅字）
                if ((PRJ_DOC_PHASE[$k] ?? 'any') === 'after' && !$passed) continue;
                $row['missing']++;
                if ((PRJ_DOC_PHASE[$k] ?? 'any') === 'before') $row['missing_before']++;
            }
        }
        $out[] = $row;
    }
    return $out;
}

/* ── 專案自己綁定的 SOP／SIP（使用者 2026-09-23：要能綁「通用」的，而且不限一份） ── */

/** ss_doc.kind → 檢核項目的 sop／sip（kind 有 process／equip／sip 三種，只有 sip 是 SIP） */
function prj_ss_kind(string $kind): string
{
    return ((string)$kind === 'sip') ? 'sip' : 'sop';
}

/**
 * 專案綁定的 SOP／SIP 文件清單（即時 JOIN 回 ss_doc／ss_ver，標題與版次永遠是現況）。
 * 回傳一維陣列，每列含 ds_pk（0＝全專案）、kind、doc_id、title、ver_no、status、scope。
 */
function prj_ss_binds(PDO $db, int $projectId): array
{
    try {
        if (!$db->query("SHOW TABLES LIKE 'ss_doc'")->fetchColumn()) return [];
        $st = $db->prepare("SELECT b.id, b.ds_pk, b.doc_id, b.kind, b.added_by, b.added_at,
                                   d.title, d.scope, d.proc_name, d.process_no, d.is_deleted,
                                   v.ver_no, v.status, v.form_date
                            FROM project_ss_bind b
                            LEFT JOIN ss_doc d ON d.doc_id = b.doc_id
                            LEFT JOIN ss_ver v ON v.ver_id = d.cur_ver_id
                            WHERE b.project_id = ?
                            ORDER BY b.kind, b.ds_pk, d.title");
        $st->execute([$projectId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            // 文件被刪掉之後這一列就不算數（不主動刪綁定，文件還原回來就自動恢復）
            if ($r['title'] === null || (int)$r['is_deleted'] === 1) continue;
            $out[] = $r;
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

/** 整理成 [kind => [ds_pk => [文件…]]] 給文件檢核用；ds_pk=0 的會套到每一個料號 */
function prj_ss_bind_map(PDO $db, int $projectId, array $dsPks = []): array
{
    $map = ['sop' => [], 'sip' => []];
    foreach (prj_ss_binds($db, $projectId) as $r) {
        $k    = prj_ss_kind((string)$r['kind']);
        $pks  = ((int)$r['ds_pk'] > 0) ? [(int)$r['ds_pk']] : $dsPks;
        foreach ($pks as $pk) $map[$k][(int)$pk][] = $r;
    }
    return $map;
}

/**
 * 可以綁的候選文件：通用的（scope='general'）、綁到這個料號的、以及這個料號用到的製程那幾份。
 * 使用者要的是「上下料一份、加工另一份」這種挑法，所以一律列得出來讓人逐份勾。
 */
function prj_ss_cands(PDO $db, int $projectId, string $kind, int $dsPk = 0, string $kw = ''): array
{
    $kind = ($kind === 'sip') ? 'sip' : 'sop';
    try {
        if (!$db->query("SHOW TABLES LIKE 'ss_doc'")->fetchColumn()) return [];
        $w = ["d.is_deleted=0", $kind === 'sip' ? "d.kind='sip'" : "d.kind<>'sip'"];
        $p = [];

        // 這個專案（或這個料號）涵蓋的製程，用來把製程說明書一起列出來
        $prj   = prj_get($db, $projectId);
        $scope = $prj ? prj_scope_process_ids($prj) : [];
        $procs = [];
        try {
            $sql = "SELECT DISTINCT process_no FROM project_process WHERE project_id=? AND process_no>0"
                 . ($dsPk > 0 ? " AND ds_pk=?" : "");
            $st = $db->prepare($sql);
            $st->execute($dsPk > 0 ? [$projectId, $dsPk] : [$projectId]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $n) {
                $n = (int)$n;
                if ($scope && !in_array($n, $scope, true)) continue;
                $procs[] = $n;
            }
        } catch (Throwable $e) {
        }

        $or = ["d.scope='general'"];
        if ($dsPk > 0) {
            $or[] = "d.part_d_id=?";
            $p[]  = $dsPk;
            $no   = (string)($db->query("SELECT D_Setting_Id FROM d_setting WHERE d_id=" . (int)$dsPk)->fetchColumn() ?: '');
            if ($no !== '') { $or[] = "(d.part_d_id IS NULL AND d.part_no_text=?)"; $p[] = $no; }
        }
        if ($procs) { require_once __DIR__ . '/sopsip_lib.php'; $or[] = ss_proc_match_sql($db, 'd.doc_id', $procs); }
        $w[] = '(' . implode(' OR ', $or) . ')';

        $kw = trim($kw);
        if ($kw !== '') {
            $w[] = "(d.title LIKE ? OR d.proc_name LIKE ? OR d.part_no_text LIKE ?)";
            array_push($p, "%$kw%", "%$kw%", "%$kw%");
        }
        $st = $db->prepare("SELECT d.doc_id, d.kind, d.scope, d.title, d.proc_name, d.process_no,
                                   d.part_d_id, d.part_no_text, v.ver_no, v.status
                            FROM ss_doc d LEFT JOIN ss_ver v ON v.ver_id=d.cur_ver_id
                            WHERE " . implode(' AND ', $w) . "
                            ORDER BY (d.scope='general') DESC, d.title LIMIT 300");
        $st->execute($p);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * 存綁定：整組取代（這個專案＋這個料號＋這一種）。
 * 後端一律重新確認每一份 doc_id 真的存在且種類相符（鐵律8：前端擋過，後端同規則再擋一次），
 * 不採信前端送來的 kind。
 */
function prj_ss_bind_save(PDO $db, int $projectId, int $dsPk, string $kind, array $docIds, string $by = ''): int
{
    $kind   = ($kind === 'sip') ? 'sip' : 'sop';
    $docIds = array_values(array_unique(array_filter(array_map('intval', $docIds))));
    $ok     = [];
    if ($docIds) {
        $in = implode(',', array_fill(0, count($docIds), '?'));
        $st = $db->prepare("SELECT doc_id, kind FROM ss_doc WHERE is_deleted=0 AND doc_id IN ($in)");
        $st->execute($docIds);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (prj_ss_kind((string)$r['kind']) === $kind) $ok[] = (int)$r['doc_id'];
        }
    }
    $db->prepare("DELETE FROM project_ss_bind WHERE project_id=? AND ds_pk=? AND kind=?")
       ->execute([$projectId, $dsPk, $kind]);
    if ($ok) {
        $ins = $db->prepare("INSERT IGNORE INTO project_ss_bind
                             (project_id, ds_pk, doc_id, kind, added_by, added_at)
                             VALUES (?,?,?,?,?,NOW())");
        foreach ($ok as $id) $ins->execute([$projectId, $dsPk, $id, $kind, $by]);
    }
    return count($ok);
}

/**
 * SOP／SIP 的判定來源①＝ SOP／SIP 模組（views/QA/sop_sip.php 的 ss_doc／ss_ver）。
 * 2026-09-21 使用者交辦「文件檢核的 SOP／SIP 要連動到新的 sop_sip.php」，故改以模組為主、
 * 原本的料號附件標籤為輔（舊資料是掃描檔掛標籤，不能因為改口徑就整批變成未建立＝鐵律4）。
 *
 * **SOP 與 SIP 的組織方式本來就不同，不可以套同一條規則**（實測現況）：
 *   SIP ── 一個料號一份，18 份全部 scope='part' 綁在料號主檔 id 上 → 有綁到這個料號就算有。
 *   SOP ── 製造製程說明書是**跟著製程走、跨料號共用**的（16 份全部 scope='general'），
 *          所以除了「綁到這個料號的 SOP」之外，也接受「這個料號用到的製程都有製程 SOP」
 *          ＝ project_process 的製程逐一比對 ss_doc.process_no；只涵蓋一部分仍算缺件，
 *          但會把「n/m、缺哪幾個製程」帶回畫面（note），否則使用者只看到 ✗ 不知道差在哪裡。
 * 料號比對一律**主鍵優先**（part_d_id），沒有主鍵的才退回料號文字——同一個料號文字在 d_setting
 * 常常有好幾筆、分屬不同客戶（記憶 bom_client_name_cache 同一條）。
 *
 * 回傳 ['sop'=>[ds_pk=>['rev'=>…]], 'sip'=>[…], 'note'=>['sop'=>[ds_pk=>'說明文字']]]
 *
 * 2026-09-23 使用者更正判定口徑（「已建立」原本只按製程比對，全公司任何一份都算，
 * 使用者反映「都還沒建立、沒綁定卻顯示已建立」）：**製程 SOP（kind='process'）要同時比對
 * 機台跟製程**——SOP 本來就是「這台機台這道製程怎麼做」，換一台機台做法通常不同；
 * 機台取這個專案報工紀錄實際用過的那幾台（prj_process_machine_ids()），跟 ss_doc 登記的
 * 機台（machine_id 或多台 ss_doc_machine）比對，交集才算覆蓋。**SIP 維持只比製程**（使用者
 * 明確區分：檢驗指導書不像 SOP 綁機台）。**這個緊縮只影響「已建立」的判定，候選清單
 * （prj_ss_cands，供人工挑選綁定）刻意不跟著收窄**——機台還沒對上的文件一樣要列出來讓人挑。
 */
function prj_doc_sopsip_map(PDO $db, array $dsPks, array $noOf, array $scopeProc = [], array $bound = [], int $projectId = 0): array
{
    $out = ['sop' => [], 'sip' => [], 'note' => ['sop' => [], 'sip' => []]];
    if (!$dsPks) return $out;
    try {
        // 模組尚未建表（還沒啟用）時直接回空，交給料號附件標籤那條舊路，絕不讓例外影響文件檢核
        if (!$db->query("SHOW TABLES LIKE 'ss_doc'")->fetchColumn()) return $out;
        require_once __DIR__ . '/sopsip_lib.php';
        $stLab = function_exists('ss_statuses') ? ss_statuses() : [];

        $in     = implode(',', array_fill(0, count($dsPks), '?'));
        $nos    = array_values(array_unique(array_filter($noOf)));
        $inNo   = $nos ? implode(',', array_fill(0, count($nos), '?')) : '';
        $pkOfNo = [];
        foreach ($noOf as $pk => $no) if ($no !== '') $pkOfNo[$no][] = (int)$pk;

        /* ① 綁到料號的文件（SOP／SIP 都算）；同一個料號可能有好幾份（不同製程各一份） */
        $sql = "SELECT d.kind, d.part_d_id, d.part_no_text, d.proc_name, v.ver_no, v.status
                FROM ss_doc d
                LEFT JOIN ss_ver v ON v.ver_id = d.cur_ver_id
                WHERE d.is_deleted=0 AND d.scope='part'
                  AND (d.part_d_id IN ($in)"
                    . ($inNo ? " OR (d.part_d_id IS NULL AND d.part_no_text IN ($inNo))" : '') . ")";
        $st = $db->prepare($sql);
        $st->execute($inNo ? array_merge($dsPks, $nos) : $dsPks);
        $bucket = ['sop' => [], 'sip' => []];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k    = ((string)$r['kind'] === 'sip') ? 'sip' : 'sop';
            $pks  = [];
            if (!empty($r['part_d_id'])) $pks[] = (int)$r['part_d_id'];
            else foreach ($pkOfNo[(string)($r['part_no_text'] ?? '')] ?? [] as $pk) $pks[] = $pk;
            foreach ($pks as $pk) $bucket[$k][$pk][] = $r;
        }
        foreach ($bucket as $k => $byPk) {
            foreach ($byPk as $pk => $docs) {
                $first = $docs[0];
                $ver   = trim((string)($first['ver_no'] ?? ''));
                $stat  = (string)($first['status'] ?? '');
                $rev   = count($docs) > 1
                    ? (count($docs) . ' 份')
                    : (($ver !== '' ? 'Ver.' . $ver : '')
                       . ($stat !== '' && $stat !== 'approved' ? '（' . ($stLab[$stat] ?? $stat) . '）' : ''));
                $out[$k][$pk] = ['rev' => $rev];
            }
        }

        /* ② 製程 SOP／SIP：這個料號用到的製程，是不是每一個都有一份說明書。
           ③ 通用 SOP／SIP（ss_doc.scope='general'）：管理員可以決定要不要認列。

           使用者 2026-09-22 指定兩件事：
             ·「各種都不限定綁訂一項」——上下料一份 SOP、加工另一份是常態，
               所以**綁料號的、製程的、通用的一起算**，不是抓到一種就不看其他的。
               原本只要綁到料號就 `continue`，製程 SOP 有沒有齊全根本不看，
               缺了上下料那一份也照樣顯示「有」。
             ·「一樣可以設定指定目前料號」——認列範圍由管理員逐項勾選（doc_sop_scopes／doc_sip_scopes），
               預設 part,process（維持原本行為），要認通用的再自己勾。 */
        $scopeOf = static function (PDO $db, string $k): array {
            $raw = trim(prj_setting_get($db, 'doc_' . $k . '_scopes', 'part,process'));
            $out = [];
            foreach (explode(',', $raw) as $v) { $v = trim($v); if ($v !== '') $out[$v] = true; }
            return $out ?: ['part' => true, 'process' => true];
        };
        $genCnt = ['sop' => 0, 'sip' => 0];
        foreach ($db->query("SELECT kind, COUNT(*) c FROM ss_doc
                             WHERE is_deleted=0 AND scope='general' GROUP BY kind")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = ((string)$r['kind'] === 'sip') ? 'sip' : 'sop';
            $genCnt[$k] += (int)$r['c'];
        }
        // 各製程各自有哪幾份製程說明書（一個製程可以有好幾份，數量要算得出來）
        // sip：只比製程，全公司任何一份都算（維持原口徑）。
        $covered = ['sop' => [], 'sip' => []];
        foreach ($db->query("SELECT dp.process_no, COUNT(*) c FROM ss_doc d
                             JOIN " . ss_proc_pairs_sql($db) . " dp ON dp.doc_id = d.doc_id
                             WHERE d.is_deleted=0 AND d.kind='sip'
                             GROUP BY dp.process_no")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $covered['sip'][(int)$r['process_no']] = (int)$r['c'];
        }
        // sop（kind='process'）：機台＋製程都要對得上，才算「這個專案已經有 SOP 可以用」。
        // 機台取這個專案報工紀錄實際用過的那幾台；一台都還沒報工過就無從比對，一律當未覆蓋
        // （寧可少算，也不要在還沒開工時就先告訴人家「已建立」）。
        $projMachines = $projectId > 0 ? prj_process_machine_ids($db, $projectId) : [];
        if ($projMachines) {
            $procNosSop = array_keys($projMachines);
            $inP = implode(',', array_fill(0, count($procNosSop), '?'));
            $st = $db->prepare("SELECT d.doc_id, dp.process_no, d.machine_id
                                FROM ss_doc d
                                JOIN " . ss_proc_pairs_sql($db) . " dp ON dp.doc_id = d.doc_id
                                WHERE d.is_deleted=0 AND d.kind='process'
                                  AND dp.process_no IN ($inP)");
            $st->execute($procNosSop);
            $sopDocs = $st->fetchAll(PDO::FETCH_ASSOC);
            // 這些候選文件各自綁了哪些機台：ss_doc.machine_id（單台，舊資料）與 ss_doc_machine（多台）都要看
            $docIds = array_column($sopDocs, 'doc_id');
            $docMachines = []; // doc_id => [machine_id,…]
            if ($docIds) {
                $inD = implode(',', array_fill(0, count($docIds), '?'));
                $st2 = $db->prepare("SELECT doc_id, machine_id FROM ss_doc_machine WHERE doc_id IN ($inD)");
                $st2->execute($docIds);
                foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $r) $docMachines[(int)$r['doc_id']][] = (int)$r['machine_id'];
            }
            foreach ($sopDocs as $r) {
                $did = (int)$r['doc_id']; $pno = (int)$r['process_no'];
                $ms = $docMachines[$did] ?? (((int)$r['machine_id']) > 0 ? [(int)$r['machine_id']] : []);
                if (!$ms) continue;                              // 這份 SOP 完全沒登記機台，比不出來就不算
                $used = $projMachines[$pno] ?? [];
                if (array_intersect($ms, $used)) $covered['sop'][$pno] = ($covered['sop'][$pno] ?? 0) + 1;
            }
        }
        /* 要看哪幾道製程：專案有綁定「涵蓋的製程」時**只看範圍內的**
           （使用者 2026-09-23 回報：只綁了其中一道，卻還是報缺客供料、包裝——
             那兩道根本不在這個專案的範圍裡，本來就不該要求它們有 SOP）。 */
        $need = [];
        $st = $db->prepare("SELECT DISTINCT ds_pk, process_no, process_name FROM project_process
                            WHERE ds_pk IN ($in) AND process_no IS NOT NULL AND process_no>0");
        $st->execute($dsPks);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($scopeProc && !in_array((int)$r['process_no'], $scopeProc, true)) continue;
            $need[(int)$r['ds_pk']][(int)$r['process_no']] = trim((string)($r['process_name'] ?? ''));
        }
        foreach (['sop', 'sip'] as $k) {
            $sc = $scopeOf($db, $k);
            foreach ($dsPks as $pk) {
                $bits = [];
                $partN = empty($sc['part']) ? 0 : count($bucket[$k][$pk] ?? []);
                if ($partN) $bits[] = '綁料號 ' . $partN . ' 份';
                $procOk = true;
                if (!empty($sc['process'])) {
                    $procs = $need[$pk] ?? [];
                    $m = count($procs); $n = 0; $lack = [];
                    foreach ($procs as $no => $nm) {
                        if (!empty($covered[$k][$no])) { $n += (int)$covered[$k][$no]; continue; }
                        $lack[] = $nm !== '' ? $nm : ('製程' . $no);
                    }
                    if ($m > 0) {
                        $bits[] = '製程 ' . ($m - count($lack)) . '/' . $m . ($n > ($m - count($lack)) ? '（共 ' . $n . ' 份）' : '');
                        if ($lack) {
                            $procOk = false;
                            $out['note'][$k][$pk] = '製程' . strtoupper($k) . ' 缺：'
                                . implode('、', array_slice($lack, 0, 3)) . (count($lack) > 3 ? ' 等' : '');
                        }
                    }
                }
                $genN = empty($sc['general']) ? 0 : $genCnt[$k];
                if ($genN) $bits[] = '通用 ' . $genN . ' 份';
                /* 專案自己綁的那幾份（使用者 2026-09-23 要的「綁定通用 SOP／SIP」）：
                   一律算數，而且不受模組設定的「要不要認列通用」影響——那是全站的預設值，
                   這裡是這個專案明確指定的，指定了就是要用它。 */
                $bindDocs = $bound[$k][$pk] ?? [];
                $bindN    = count($bindDocs);
                if ($bindN) {
                    $nm = [];
                    foreach (array_slice($bindDocs, 0, 2) as $b) $nm[] = (string)($b['title'] ?? '');
                    $bits[] = '本專案綁定 ' . $bindN . ' 份（'
                            . implode('、', $nm) . ($bindN > 2 ? ' 等' : '') . '）';
                }

                /* 判定「有」：綁料號的有、或製程全部涵蓋、或認列通用且真的有通用文件。
                   製程沒齊全時就算綁了料號也要把缺的講出來（上面已寫進 note），
                   但仍算「有」——那是使用者自己決定要不要補的事，不是缺件。 */
                if ($partN || $bindN || ($procOk && !empty($sc['process']) && !empty($need[$pk])) || $genN) {
                    $out[$k][$pk] = ['rev' => implode('／', $bits)];
                }
            }
        }
    } catch (Throwable $e) {
        // 判定不出來時一律當「模組裡沒有」，由料號附件標籤那條舊路接手
    }
    return $out;
}

/**
 * SOP／SIP 的判定來源②（輔）＝料號附件的標籤（比照外來文件清單的既有做法）：
 * 哪些標籤算 SOP／SIP 由 quotation_file_categories.is_sop / is_sip 逐標籤勾選，
 * **不在程式裡寫死標籤名稱**（鐵律4）。版次取該標籤下最新一份附件的版次欄位（沒有就給檔名日期）。
 */
function prj_doc_attach_flag_map(PDO $db, array $dsPks, string $flagCol): array
{
    $out = [];
    if (!$dsPks || !in_array($flagCol, ['is_sop', 'is_sip'], true)) return $out;
    try {
        $catIds = $db->query("SELECT id FROM quotation_file_categories WHERE $flagCol=1")->fetchAll(PDO::FETCH_COLUMN);
        $catIds = array_values(array_filter(array_map('intval', $catIds)));
        if (!$catIds) return $out;   // 一個標籤都沒勾＝這個模組尚未啟用，全部視為未建立
        $in = implode(',', array_fill(0, count($dsPks), '?'));
        $cond = [];
        foreach ($catIds as $cid) $cond[] = "FIND_IN_SET($cid, REPLACE(COALESCE(pa.category_ids,''),' ',''))";
        require_once __DIR__ . '/imgedit_visibility.php';
        $st = $db->prepare("SELECT pa.d_id, MAX(DATE(pa.uploaded_at)) AS rev
                            FROM part_attachments pa
                            WHERE pa.d_id IN ($in) AND pa.deleted_at IS NULL
                              AND " . imgedit_sql_not_draft('pa') . "
                              AND (" . implode(' OR ', $cond) . ")
                            GROUP BY pa.d_id");
        $st->execute($dsPks);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['d_id']] = ['rev' => (string)($r['rev'] ?? '')];
        }
    } catch (Throwable $e) {}
    return $out;
}

/** 一次查完所有文件的「哪些料號已有」，避免逐料號逐表 N+1 查詢 */
function prj_doc_have_map(PDO $db, array $dsPks, array $scopeProc = [], array $bound = [], int $projectId = 0): array
{
    $dsPks = array_values(array_unique(array_filter(array_map('intval', $dsPks))));
    $have = ['dev_eval' => [], 'type_id' => [], 'pfmea' => [], 'ext_doc' => [], 'sop' => [], 'sip' => []];
    if (!$dsPks) return $have;
    $in = implode(',', array_fill(0, count($dsPks), '?'));

    // 料號字串（手打料號的表要用字串比對）
    $st = $db->prepare("SELECT d_id, D_Setting_Id FROM d_setting WHERE d_id IN ($in)");
    $st->execute($dsPks);
    $noOf = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $noOf[(int)$r['d_id']] = (string)$r['D_Setting_Id'];
    $nos = array_values(array_filter($noOf));
    $inNo = $nos ? implode(',', array_fill(0, count($nos), '?')) : '';

    /* 第三個參數帶回「版次／編號」給畫面顯示（使用者要求文件做版次管控）；
       各表能提供的欄位不同，有什麼給什麼，抓不到就留空字串。 */
    $byNo = static function (array $rows, array $noOf, array &$bucket) {
        $rev = [];
        foreach ($noOf as $pk => $no) if ($no !== '') $rev[$no][] = $pk;
        foreach ($rows as $r) {
            $info = ['rev' => (string)($r['rev'] ?? '')];
            if (!empty($r['part_d_id'])) { $bucket[(int)$r['part_d_id']] = $info; continue; }
            $t = (string)($r['part_no_text'] ?? '');
            if ($t !== '' && isset($rev[$t])) foreach ($rev[$t] as $pk) $bucket[$pk] = $info;
        }
    };

    try {
        $sql = "SELECT part_d_id, part_no_text, doc_no AS rev FROM td_dev_eval WHERE is_deleted=0 AND (part_d_id IN ($in)"
             . ($inNo ? " OR part_no_text IN ($inNo)" : '') . ")";
        $st = $db->prepare($sql);
        $st->execute($inNo ? array_merge($dsPks, $nos) : $dsPks);
        $byNo($st->fetchAll(PDO::FETCH_ASSOC), $noOf, $have['dev_eval']);
    } catch (Throwable $e) {
    }

    try {
        $sql = "SELECT part_d_id, part_no_text, doc_no AS rev FROM pfmea_doc WHERE is_deleted=0 AND (part_d_id IN ($in)"
             . ($inNo ? " OR part_no_text IN ($inNo)" : '') . ")";
        $st = $db->prepare($sql);
        $st->execute($inNo ? array_merge($dsPks, $nos) : $dsPks);
        $byNo($st->fetchAll(PDO::FETCH_ASSOC), $noOf, $have['pfmea']);
    } catch (Throwable $e) {
    }

    // 型態識別文件管制表：該料號有被任何一張管制表的項目列引用（欄位是 ref_ds_pk，非 ds_pk）
    try {
        $st = $db->prepare("SELECT DISTINCT i.ref_ds_pk
                            FROM type_id_ctrl_item i
                            JOIN type_id_ctrl_doc d ON d.id=i.doc_id AND d.is_deleted=0
                            WHERE i.ref_ds_pk IN ($in) AND i.is_deleted=0 AND i.is_excluded=0");
        $st->execute($dsPks);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $pk) $have['type_id'][(int)$pk] = ['rev' => ''];
    } catch (Throwable $e) {
    }

    /* SOP／SIP：以 SOP／SIP 模組為主，模組裡查不到才退回料號附件標籤（舊資料是掃描檔掛標籤） */
    $ss = prj_doc_sopsip_map($db, $dsPks, $noOf, $scopeProc, $bound, $projectId);
    foreach (['sop' => 'is_sop', 'sip' => 'is_sip'] as $k => $flagCol) {
        $have[$k] = $ss[$k];
        foreach (prj_doc_attach_flag_map($db, $dsPks, $flagCol) as $pk => $v) {
            if (empty($have[$k][$pk])) $have[$k][$pk] = $v;
        }
    }
    // 缺件時的補充說明（例：製程 SOP 3/8，缺哪幾個製程）。key 以底線開頭＝不是檢核項目
    $have['_note'] = $ss['note'];

    // 外來文件：類別來源與外來文件清單同一處（quotation_file_categories.is_external_doc=1），
    // 附件的類別存成 CSV 欄位 category_ids，故用 FIND_IN_SET 比對（比照 type_id_ctrl_lib 既有寫法，
    // 不另外發明一套判定；料號附件與報價附件都算數＝外來文件清單的既有口徑）。
    try {
        $catIds = $db->query("SELECT id FROM quotation_file_categories WHERE is_external_doc=1")
                     ->fetchAll(PDO::FETCH_COLUMN);
        $catIds = array_values(array_filter(array_map('intval', $catIds)));
        if ($catIds) {
            $cond = [];
            foreach ($catIds as $cid) $cond[] = "FIND_IN_SET($cid, REPLACE(COALESCE(pa.category_ids,''),' ',''))";
            // 批圖暫存檔（工作檔與其輸出圖）不算外來文件，否則旗標亮著、外來文件清單卻查無此檔
            require_once __DIR__ . '/imgedit_visibility.php';
            $st = $db->prepare("SELECT DISTINCT pa.d_id FROM part_attachments pa
                                WHERE pa.d_id IN ($in) AND pa.deleted_at IS NULL
                                  AND " . imgedit_sql_not_draft('pa') . "
                                  AND (" . implode(' OR ', $cond) . ")");
            $st->execute($dsPks);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $pk) $have['ext_doc'][(int)$pk] = ['rev' => ''];

            // 報價附件：linked_parts 為 NULL＝該報價單的料號共用，否則只認 JSON 陣列裡點名的料號
            $qcond = [];
            foreach ($catIds as $cid) $qcond[] = "FIND_IN_SET($cid, REPLACE(COALESCE(a.category_ids,''),' ',''))";
            $qcond[] = 'a.category_id IN (' . implode(',', $catIds) . ')';
            foreach ($dsPks as $pk) {
                if (!empty($have['ext_doc'][$pk])) continue;
                // 尚待確認的匯入報價單（pending_review=1）還不是正式報價單，其附件不算外來文件
                $st = $db->prepare("SELECT 1 FROM quotation_attachments a
                                    JOIN quotation_item qi ON qi.quote_id=(SELECT quote_id FROM quotation_list WHERE quote_no=a.quote_no)
                                    WHERE a.status='active'
                                      AND EXISTS (SELECT 1 FROM quotation_list qlp WHERE qlp.quote_no=a.quote_no AND qlp.pending_review=0)
                                      AND (" . implode(' OR ', $qcond) . ")
                                      AND ((a.linked_parts IS NULL AND qi.d_setting_d_id=?)
                                           OR (a.linked_parts IS NOT NULL AND JSON_CONTAINS(a.linked_parts, JSON_QUOTE(?))))
                                    LIMIT 1");
                $st->execute([$pk, (string)($noOf[$pk] ?? '')]);
                if ($st->fetchColumn()) $have['ext_doc'][$pk] = true;
            }
        }
    } catch (Throwable $e) {
    }
    return $have;
}

/**
 * 給四個頁面的既有偵測鈕合併使用：「有專案、但這一頁還沒建立」的料號清單。
 * $target 為 PRJ_DOC_CHECKS 的 key；只算未刪除且未結案的專案（結案專案不該再催建文件）。
 */
function prj_missing_for(PDO $db, string $target, bool $includeClosed = false): array
{
    if (!isset(PRJ_DOC_CHECKS[$target])) return [];
    $w = ['p.is_deleted=0'];
    if (!$includeClosed) $w[] = "p.status NOT IN ('closed','terminated','rejected')";
    $st = $db->prepare("SELECT DISTINCT pp.ds_pk, COALESCE(ds.D_Setting_Id, pp.part_no) AS part_no,
                               p.project_id, p.project_no, p.project_name, p.customer_name,
                               ds.Customer_Id, ds.Is_Assembly
                        FROM project_part pp
                        JOIN project p ON p.project_id=pp.project_id
                        LEFT JOIN d_setting ds ON ds.d_id=pp.ds_pk
                        WHERE " . implode(' AND ', $w) . "
                        ORDER BY p.project_no DESC, part_no");
    $st->execute();
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];
    $have = prj_doc_have_map($db, array_map(static fn($r) => (int)$r['ds_pk'], $rows));

    /* SOP／SIP 若已由「專案自己綁定」認列，這裡也要算成有——不然文件檢核說齊全、
       SOP／SIP 那一頁的建議建立清單卻還在催同一個料號（同一件事兩個答案）。
       這支是跨專案掃描，所以逐專案把綁定併進來。 */
    if ($target === 'sop' || $target === 'sip') {
        $byPrj = [];
        foreach ($rows as $r) $byPrj[(int)$r['project_id']][] = (int)$r['ds_pk'];
        foreach ($byPrj as $prjId => $pks) {
            foreach (prj_ss_bind_map($db, $prjId, $pks)[$target] ?? [] as $pk => $docs) {
                if ($docs) $have[$target][(int)$pk] = ['rev' => '本專案綁定 ' . count($docs) . ' 份'];
            }
        }
    }

    // 已被標記「不列入」的不再出現
    $ig = [];
    try {
        $st = $db->prepare("SELECT ds_pk FROM project_doc_pending WHERE target=? AND status='ignored'");
        $st->execute([$target]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $pk) $ig[(int)$pk] = true;
    } catch (Throwable $e) {
    }

    $out = [];
    $seen = [];
    foreach ($rows as $r) {
        $pk = (int)$r['ds_pk'];
        if ($pk <= 0 || isset($seen[$pk]) || isset($ig[$pk])) continue;
        if (!empty($have[$target][$pk])) continue;
        $seen[$pk] = true;
        $out[] = $r;
    }
    return $out;
}

/** 四頁頁首提醒用的筆數（沒有專案資料時回 0，絕不讓例外影響原頁面） */
function prj_missing_count(PDO $db, string $target): int
{
    try {
        prj_ensure_schema($db);
        return count(prj_missing_for($db, $target));
    } catch (Throwable $e) {
        return 0;
    }
}

/* ══════════════════════════ 專案管理卡（2-GM-02-03） ══════════════════════════ */

function prj_cards(PDO $db, int $projectId): array
{
    $st = $db->prepare("SELECT c.*, (SELECT COUNT(*) FROM project_card_item i WHERE i.card_id=c.card_id) AS item_cnt
                        FROM project_card c
                        WHERE c.project_id=? AND c.is_deleted=0
                        ORDER BY c.review_date DESC, c.card_id DESC");
    $st->execute([$projectId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function prj_card_get(PDO $db, int $cardId): ?array
{
    $st = $db->prepare("SELECT * FROM project_card WHERE card_id=? AND is_deleted=0");
    $st->execute([$cardId]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) return null;
    $st = $db->prepare("SELECT * FROM project_card_item WHERE card_id=? ORDER BY sort_order, item_id");
    $st->execute([$cardId]);
    $c['items'] = $st->fetchAll(PDO::FETCH_ASSOC);
    return $c;
}

/** 管理卡編號＝專案代號-序號（同一專案內遞增，補開歷史卡時仍不重號） */
function prj_card_next_no(PDO $db, int $projectId, string $projectNo): string
{
    $st = $db->prepare("SELECT COUNT(*) FROM project_card WHERE project_id=?");
    $st->execute([$projectId]);
    return $projectNo . '-' . str_pad((string)((int)$st->fetchColumn() + 1), 2, '0', STR_PAD_LEFT);
}

/**
 * 建立管理卡：項次／目標名稱／主辦單位／承辦人自動帶入，「目前應達成基準」由甘特日程算出。
 * 使用者只需填「現階段問題」「後續辦理方法」，沒問題的列可一鍵標「依計畫進行」。
 * $goalIds 空＝納入全部目標；有值＝只納入勾選的目標。
 */
function prj_card_create(PDO $db, int $projectId, string $reviewDate, array $goalIds, array $who): int
{
    $prj = prj_get($db, $projectId);
    if (!$prj) throw new RuntimeException('專案不存在');
    $goals = prj_goals($db, $projectId);
    $tasks = prj_tasks($db, $projectId);
    if ($goalIds) {
        $want = array_flip(array_map('intval', $goalIds));
        $goals = array_values(array_filter($goals, static fn($g) => isset($want[(int)$g['goal_id']])));
    }
    $now = prj_db_now($db);

    /* 製表**固定套入專案負責人**（2026-09-22 使用者指定），不是按下建立的那個人——
       管理卡是專案負責人對外負責的文件，管理員代開一張不該把製表變成管理員。
       專案還沒指定負責人時才退回操作者，不要讓製表整格空白。 */
    $mkId   = (int)($prj['owner_id'] ?? 0) ?: (int)($who['uid'] ?? 0);
    $mkName = trim((string)($prj['owner_name'] ?? '')) !== ''
            ? (string)$prj['owner_name'] : (string)($who['uname'] ?? '');
    $st = $db->prepare("INSERT INTO project_card (project_id, card_no, review_date, status, created_by, created_by_name, created_at)
                        VALUES (?,?,?,'draft',?,?,?)");
    $st->execute([$projectId, prj_card_next_no($db, $projectId, (string)$prj['project_no']),
                  $reviewDate, $mkId, $mkName, $now['dt']]);
    $cardId = (int)$db->lastInsertId();

    $ins = $db->prepare("INSERT INTO project_card_item
        (card_id, goal_id, goal_name, dept_name, owner_name, baseline, baseline_auto, sort_order)
        VALUES (?,?,?,?,?,?,1,?)");
    $i = 0;
    foreach ($goals as $g) {
        $gid = (int)$g['goal_id'];
        $gTasks = array_values(array_filter($tasks, static fn($t) => (int)$t['goal_id'] === $gid));
        // 承辦人＝該目標底下任務的負責人（去重；一個都沒有就留白讓使用者填）
        $owners = [];
        foreach ($gTasks as $t) if (trim((string)$t['owner_name']) !== '') $owners[(string)$t['owner_name']] = true;
        $ins->execute([$cardId, $gid, (string)$g['goal_name'], (string)$g['dept_name'],
                       implode('、', array_keys($owners)),
                       prj_baseline_text($gTasks, $reviewDate), $i++]);
    }
    return $cardId;
}

/** 檢討日期被改動時，仍為自動的那些列要跟著重算（推導欄位鐵則：來源一改就重算） */
function prj_card_refresh_baseline(PDO $db, int $cardId): void
{
    $c = prj_card_get($db, $cardId);
    if (!$c) return;
    $tasks = prj_tasks($db, (int)$c['project_id']);
    $up = $db->prepare("UPDATE project_card_item SET baseline=? WHERE item_id=? AND baseline_auto=1");
    foreach ($c['items'] as $it) {
        if (!(int)$it['baseline_auto']) continue;
        $gid = (int)$it['goal_id'];
        $gTasks = array_values(array_filter($tasks, static fn($t) => (int)$t['goal_id'] === $gid));
        $up->execute([prj_baseline_text($gTasks, (string)$c['review_date']), (int)$it['item_id']]);
    }
}

/* ══════════════════════════ 會簽與核准 ══════════════════════════ */

function prj_cosigns(PDO $db, int $projectId): array
{
    $st = $db->prepare("SELECT * FROM project_cosign WHERE project_id=? ORDER BY sort_order, id");
    $st->execute([$projectId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * 立案核准人解析（ai-rules/19 三段式＋強制 SoD 迴避）：
 *   ①綁部門＝該部門(含子部門)內任一職級不低於送出者的主管 ②綁人員＝固定該人
 *   ③都沒設＝自動抓送出者的上一級主管，再退回全站 top_approver
 * 解析到的人剛好是送出者本人時視同該順位無結果，往下一順位試（球員不可兼裁判）。
 */
function prj_approver_pool(PDO $db, int $submitterId): array
{
    $pool = [];
    $push = static function ($uid) use (&$pool, $submitterId) {
        $uid = (int)$uid;
        if ($uid > 0 && $uid !== $submitterId && !in_array($uid, $pool, true)) $pool[] = $uid;
    };

    // ① / ② 模組設定的部門或人員綁定
    $bindUser = (int)prj_setting_get($db, 'approver_user_id', '0');
    $bindDept = (int)prj_setting_get($db, 'approver_dept_id', '0');
    if ($bindUser) $push($bindUser);
    if (!$pool && $bindDept) {
        // 部門是樹狀的，要含子部門一併認列（CLAUDE.md：不可用單一 id 去 = 比對）
        try {
            $ids = prj_dept_tree_ids($db, $bindDept);
            $in  = implode(',', array_fill(0, count($ids), '?'));
            // 「該部門任一職級不低於送出者的主管」＝有職級設定者；沒設職級的人不算主管（見 ai-rules/19）
            $lv = prj_user_top_level($db, $submitterId);
            $st = $db->prepare("SELECT DISTINCT m.user_id, MIN(pl.level) AS lv
                                FROM user_department_position_map m
                                JOIN position_level pl ON pl.position_id=m.position_id
                                JOIN user u ON u.id=m.user_id
                                WHERE m.department_id IN ($in) AND u.state=1
                                GROUP BY m.user_id
                                ORDER BY lv");
            $st->execute($ids);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                // level 數字越小職級越高；核准人職級不可低於送出者
                if ($lv !== null && (int)$r['lv'] > $lv) continue;
                $push($r['user_id']);
            }
        } catch (Throwable $e) {
        }
    }
    // ③ 自動：送出者的上一級主管 → 全站最高核准人員
    if (!$pool && $submitterId > 0) {
        try { $push(eg_resolve_supervisor($db, $submitterId)); } catch (Throwable $e) {}
    }
    if (!$pool) {
        try {
            $top = eg_org_user($db, 'top_approver');
            if ($top) $push($top['id'] ?? 0);
        } catch (Throwable $e) {
        }
    }
    return $pool;
}

/**
 * 管理卡三格簽章的預設人選（製表／審查／核准），card_get 顯示用、card_submit 沒被管理員覆寫時也用這套。
 * 製表＝按下送出的人、審查＝專案負責人、核准＝專案核准人池第一位——與 card_submit 原本的邏輯完全同一套，
 * 抽出來是因為「管理員可以一次選訂每欄蓋章人員」（2026-09-24 使用者要求）要先讓畫面看得到目前會蓋誰，
 * 兩處各寫一份規則遲早走鐘。
 */
function prj_card_sign_defaults(PDO $db, array $prj, int $submitterId, string $submitterName): array
{
    $nameOf = static function (PDO $db, int $id): string {
        if ($id <= 0) return '';
        $st = $db->prepare("SELECT user_cname FROM user WHERE id=?");
        $st->execute([$id]);
        return (string)$st->fetchColumn();
    };
    $ownerId = (int)($prj['owner_id'] ?? 0);
    $pool = prj_approver_pool($db, $ownerId ?: $submitterId);
    $apId = $pool[0] ?? 0;
    return [
        'maker'   => ['id' => $submitterId, 'name' => $submitterName],
        'review'  => ['id' => $ownerId, 'name' => (string)($prj['owner_name'] ?? '') ?: $nameOf($db, $ownerId)],
        'approve' => ['id' => $apId, 'name' => $nameOf($db, $apId)],
    ];
}

/**
 * 列印用的圖章模板（管理員在「列印設定」指定的那一份）。
 * 只回 is_active=1 的；沒指定或已停用一律回 null＝退回系統預設回墨印（ai-rules/18 鐵則6 的 91px）。
 * **讀取不卡管理員**（ai-rules/18 鐵則9）：卡了的話一般人列印永遠拿不到模板、只會拿到預設章，
 * 而且畫面上完全看不出是這個原因。
 */
function prj_stamp_tpl(PDO $db, int $tplId): ?array
{
    if ($tplId <= 0) return null;
    try {
        $st = $db->prepare("SELECT id, tpl_name, schema_json FROM stamp_template WHERE id=? AND is_active=1");
        $st->execute([$tplId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        return ['id' => (int)$r['id'], 'tpl_name' => (string)$r['tpl_name'],
                'schema' => json_decode((string)$r['schema_json'], true)];
    } catch (Throwable $e) {
        return null;
    }
}

/** 某部門及其所有子部門的 id（組織是樹狀，只比單一 id 會把子部門的人判成「不是該部門」） */
function prj_dept_tree_ids(PDO $db, int $rootId): array
{
    $all = $db->query("SELECT id, parent_id FROM department")->fetchAll(PDO::FETCH_ASSOC);
    $child = [];
    foreach ($all as $d) $child[(int)$d['parent_id']][] = (int)$d['id'];
    $out = [];
    $stack = [$rootId];
    while ($stack) {
        $cur = array_pop($stack);
        if (isset($out[$cur])) continue;
        $out[$cur] = true;
        foreach ($child[$cur] ?? [] as $c) $stack[] = $c;
    }
    return array_keys($out);
}

/** 某人目前最高職級（level 數字越小越高）；沒有職級設定回 null＝不是主管 */
function prj_user_top_level(PDO $db, int $uid): ?int
{
    if ($uid <= 0) return null;
    $st = $db->prepare("SELECT MIN(pl.level) FROM user_department_position_map m
                        JOIN position_level pl ON pl.position_id=m.position_id
                        WHERE m.user_id=?");
    $st->execute([$uid]);
    $v = $st->fetchColumn();
    return ($v === null || $v === false) ? null : (int)$v;
}

/** 這個人現在可不可以核准這筆專案 */
function prj_can_approve(PDO $db, array $prj, array $perms): bool
{
    if ((string)$prj['status'] !== 'submitted') return false;
    if (!empty($perms['isAdmin'])) return true;
    $pool = prj_approver_pool($db, (int)$prj['created_by']);
    return in_array((int)$perms['uid'], $pool, true);
}

/**
 * 自動簽核時間戳（ai-rules/21）：業務日期＝送出日，精確時間刻意錯開 5~30 分且不跨日。
 * 回傳 [業務日期, 時間戳]。
 */
function prj_auto_sign_stamp(string $bizDate, string $baseDateTime): array
{
    $base = strtotime($baseDateTime);
    if ($base === false) $base = strtotime($bizDate . ' 09:00:00');
    $ts = $base + random_int(5 * 60, 30 * 60);
    if (date('Y-m-d', $ts) !== date('Y-m-d', $base)) $ts = strtotime(date('Y-m-d', $base) . ' 23:50:00');
    return [$bizDate, date('Y-m-d H:i:s', $ts)];
}

/* ══════════════════════════ 列印中繼資料 ══════════════════════════ */

/**
 * 列印表頭/表尾資料（ai-rules/16）：
 *   大標題＝本公司全名（動態取，禁寫死）／表頭表單名稱＝綁定 AS 文件的 doc_name
 *   頁尾右下＝AS 文件編號，且版次依該單據的業務日期回推（第三之四節）
 * $module 為 PRJ_ASDOC_PLAN 或 PRJ_ASDOC_CARD；$bizDate 為該表單自己的業務日期。
 */
function prj_print_meta(PDO $db, string $module, ?string $bizDate): array
{
    $doc = eg_asdoc_get($db, $module);
    $docId = $doc ? (int)$doc['id'] : 0;
    return [
        'company'  => prj_company_name($db),
        'doc_name' => $doc ? (string)$doc['doc_name'] : '',
        'doc_no'   => $docId ? eg_asdoc_no_asof_id($db, $docId, $bizDate) : '',
        'bound'    => $docId > 0,
    ];
}

/**
 * 圖章要顯示的部門/職稱：一律依「該表單的業務日期」回推當時職務（ai-rules/22）。
 * 回推不到時**不退回現況**——寧可少一個章也不要把現在才上任的人蓋到舊文件上（該篇第一坑）；
 * 只有業務日期是今天或未來的單據才允許用現況。
 */
function prj_sign_post(PDO $db, int $userId, ?string $bizDate, string $today): array
{
    if ($userId <= 0) return ['dept' => '', 'post' => '', 'name' => ''];
    $st = $db->prepare("SELECT user_cname FROM user WHERE id=?");
    $st->execute([$userId]);
    $name = (string)$st->fetchColumn();
    $date = $bizDate ?: $today;
    try {
        // 回傳的是「該人所有職務」的清單（含兼任），不是單一筆
        $posts = ($date < $today)
            ? eg_position_snapshot_at($db, $userId, $date)
            : eg_position_snapshot_now($db, $userId);
        if (!$posts) return ['dept' => '', 'post' => '', 'name' => $name];
        // 兼任常才是簽核身分：取職級最高（level 數字最小）那筆，都沒職級才退回主職（ai-rules/22）
        $best = null; $bestLv = null;
        foreach ($posts as $p) {
            $lv = null;
            try {
                $st = $db->prepare("SELECT MIN(level) FROM position_level WHERE position_id=?");
                $st->execute([(int)$p['position_id']]);
                $v = $st->fetchColumn();
                $lv = ($v === null || $v === false) ? null : (int)$v;
            } catch (Throwable $e) {
            }
            if ($lv !== null && ($bestLv === null || $lv < $bestLv)) { $best = $p; $bestLv = $lv; }
        }
        if ($best === null) {
            foreach ($posts as $p) if ((int)($p['is_main'] ?? 0) === 1) { $best = $p; break; }
            if ($best === null) $best = $posts[0];
        }
        return ['dept' => (string)($best['department_name'] ?? ''),
                'post' => (string)($best['position_name'] ?? ''), 'name' => $name];
    } catch (Throwable $e) {
        return ['dept' => '', 'post' => '', 'name' => $name];
    }
}
