<?php
/**
 * qa_abnormal_lib.php — 品質異常處理單（2-QA-01-01）唯一實作
 * 建立：2026-09-18
 *
 * 【這一版在做什麼】
 * 舊版異常單是「開單跳窗 + 通知回覆」，現場反映不好用：
 *   ① 沒有一張跟紙本 2-QA-01-01 對得起來的表（列印出來不是那張表）
 *   ② 回覆部門要在開單當下一次勾完，實際上是「先問甲、看甲怎麼回、再決定問乙還是直接決策」
 *   ③ 異常原因分類寫死在 enum（人/機器/材料/方法/工具/環/其他），改一個字要改程式，
 *      也沒辦法做「方法 → 程式」這種下一層，後面的異常分析根本分不出來
 *   ④ 紙本左下角整塊「扣款確認」系統裡完全沒有
 * 這一版把①~④做完，並且**所有選項一律存 id 不存文字**（鐵律4：改名不會斷掉連動）。
 *
 * 【三張代碼表都可由管理員維護】
 *   qa_cause_cat   異常原因分類，自關聯最多三層（人 → 方法 → 程式）。刻意沒有「其他」，
 *                  因為這一欄要延伸到異常分析與報告，一個「其他」會把分析吃掉一大塊。
 *   qa_option      異常處置方式(kind=disp) 與 總經理裁示(kind=gm) 共用一張；
 *                  「是不是報廢」「是不是轉總經理」用 is_scrap / is_escalate 旗標判定，
 *                  **不可以比對名稱文字**——管理員把「報廢」改成「報廢(不可用)」就會全部失效。
 *   qa_decider_cfg 決策者的可選範圍（部門＋職稱），kind=decider 是主管決策者
 *                  （業務主管／品管主管），kind=top 是最高決策者（總經理）。
 *
 * 【最終處置怎麼認定】（2026-09-18 使用者定調）
 *   總經理裁示優先於主管的處置方式；有總經理裁示就以總經理的為最終決策。
 *   最終決策含「報廢」者，**結案當下**才配發報廢單號（F+民國年3碼+MMDD+流水3碼）並寫入 DB，
 *   因為後續還有別的單據要靠這個號碼追蹤，不能只是畫面上算出來的字串。
 *
 * 關聯資料表：qa_abnormal_order（主表，本檔案再擴充欄位）／qa_abnormal_cause／qa_abnormal_opt／
 *             qa_abnormal_resp／qa_abnormal_measure／qa_abnormal_deduct／qa_abnormal_order_flow（擴充）／
 *             qa_cause_cat／qa_option／qa_decider_cfg／qa_scrap_seq
 */
if (!function_exists('qab_ensure_schema')) {

define('QAB_PARAM_GROUP', 'QA_ABN');
define('QAB_ASDOC_MODULE', 'qa_abnormal');   // AS 綁定（2-QA-01-01），版次依業務日期回推
define('QAB_ADMIN_UNLOCK_TTL', 1800);        // 管理員代填代簽「解鎖」有效秒數（30分鐘，與 order_track 的客戶解鎖同一個時長慣例）

/* ─────────────────────────────────────────────────────────────
   Schema
   ───────────────────────────────────────────────────────────── */
function qab_ensure_schema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    $db->exec("CREATE TABLE IF NOT EXISTS qa_cause_cat (
        cat_id INT AUTO_INCREMENT PRIMARY KEY,
        parent_id INT NULL COMMENT '上層分類；NULL=第一層',
        lv TINYINT NOT NULL DEFAULT 1 COMMENT '1/2/3，由 parent 推導後存起來方便查',
        name VARCHAR(60) NOT NULL,
        sort_order INT NOT NULL DEFAULT 0,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL,
        KEY idx_parent (parent_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='異常原因分類（最多三層，管理員可維護）'");

    $db->exec("CREATE TABLE IF NOT EXISTS qa_option (
        opt_id INT AUTO_INCREMENT PRIMARY KEY,
        kind VARCHAR(10) NOT NULL COMMENT 'disp=異常處置方式 / gm=總經理裁示',
        name VARCHAR(40) NOT NULL,
        is_scrap TINYINT(1) NOT NULL DEFAULT 0 COMMENT '此選項代表報廢（報廢單號依旗標判定，不比對文字）',
        is_escalate TINYINT(1) NOT NULL DEFAULT 0 COMMENT '此選項代表轉總經理裁示',
        need_capa TINYINT(1) NOT NULL DEFAULT 0 COMMENT '此選項代表需開矯正單',
        sort_order INT NOT NULL DEFAULT 0,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        KEY idx_kind (kind, is_active)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='異常處置方式／總經理裁示 選項（管理員可維護）'");

    $db->exec("CREATE TABLE IF NOT EXISTS qa_decider_cfg (
        cfg_id INT AUTO_INCREMENT PRIMARY KEY,
        kind VARCHAR(10) NOT NULL COMMENT 'decider=主管決策者 / top=最高決策者',
        label VARCHAR(40) NULL COMMENT '顯示名稱（例：業務主管）；留空用「部門 職稱」',
        dept_id INT NOT NULL,
        position_id INT NULL COMMENT 'NULL=該部門不限職稱',
        include_sub TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=含下轄部門',
        sort_order INT NOT NULL DEFAULT 0,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        KEY idx_kind (kind, is_active)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='異常單決策者可選範圍（管理員設定部門＋職稱）'");

    $db->exec("CREATE TABLE IF NOT EXISTS qa_abnormal_cause (
        id INT AUTO_INCREMENT PRIMARY KEY,
        order_id INT NOT NULL,
        cat_id INT NOT NULL COMMENT '選到的那一層（最深的節點），上層由 qa_cause_cat 推導',
        UNIQUE KEY uk_oc (order_id, cat_id),
        KEY idx_o (order_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='異常單↔異常原因分類（可複選，存 id）'");

    $db->exec("CREATE TABLE IF NOT EXISTS qa_abnormal_opt (
        id INT AUTO_INCREMENT PRIMARY KEY,
        order_id INT NOT NULL,
        kind VARCHAR(10) NOT NULL COMMENT 'disp / gm',
        opt_id INT NOT NULL,
        UNIQUE KEY uk_ook (order_id, kind, opt_id),
        KEY idx_o (order_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='異常單↔處置方式／總經理裁示（存 id）'");

    $db->exec("CREATE TABLE IF NOT EXISTS qa_abnormal_resp (
        id INT AUTO_INCREMENT PRIMARY KEY,
        order_id INT NOT NULL,
        dept_id INT NOT NULL,
        user_id INT NULL COMMENT 'NULL=只指到部門',
        UNIQUE KEY uk_odu (order_id, dept_id, user_id),
        KEY idx_o (order_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='責任單位為廠內時的部門／人員（可複選、非必填）'");

    $db->exec("CREATE TABLE IF NOT EXISTS qa_abnormal_measure (
        id INT AUTO_INCREMENT PRIMARY KEY,
        order_id INT NOT NULL,
        seq TINYINT NOT NULL DEFAULT 1 COMMENT '第幾列（紙本三列）',
        dim_name VARCHAR(60) NULL COMMENT '量測尺寸',
        vals TEXT NULL COMMENT 'JSON 陣列，最多 12 個實測值',
        UNIQUE KEY uk_os (order_id, seq)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='異常單 量測尺寸與實測值（比照紙本 3 列 × 12 值）'");

    $db->exec("CREATE TABLE IF NOT EXISTS qa_abnormal_deduct (
        id INT AUTO_INCREMENT PRIMARY KEY,
        order_id INT NOT NULL,
        kind VARCHAR(10) NOT NULL DEFAULT 'process' COMMENT 'process=製程（自動帶入）/ other=其他（生管或業務自行填）',
        transfer_id INT NULL COMMENT '來源 bom_ing_transfer_log.transfer_id',
        bom_no VARCHAR(30) NULL COMMENT '這一列來自哪一張製令（一張單可綁多張）',
        bom_sn INT NULL,
        process_name VARCHAR(60) NULL,
        vendor_name VARCHAR(60) NULL,
        transfer_no VARCHAR(30) NULL,
        qty DECIMAL(14,3) NULL,
        amount_auto DECIMAL(14,2) NULL COMMENT '自動帶入的金額（保留原值，手動改價後仍看得到原本帶入多少）',
        amount DECIMAL(14,2) NULL COMMENT '實際採用金額（可手動修改）',
        note VARCHAR(255) NULL,
        included TINYINT(1) NOT NULL DEFAULT 1 COMMENT '0=不計入合計（仍列出，方便看到為什麼不算）',
        sort_order INT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        created_by INT NULL,
        KEY idx_o (order_id, kind)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='異常單 扣款確認明細'");

    $db->exec("CREATE TABLE IF NOT EXISTS qa_ask_dept_cfg (
        id INT AUTO_INCREMENT PRIMARY KEY,
        dept_id INT NOT NULL,
        position_id INT NOT NULL,
        paper_slot VARCHAR(12) NULL COMMENT '對應紙本「相關單位意見」的哪一格（qab_ask_slots()）；沒對到就不會印在紙本上',
        sort_order INT NOT NULL DEFAULT 0,
        UNIQUE KEY uk_dp (dept_id, position_id),
        KEY idx_d (dept_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='相關單位意見：各部門的預設回覆職稱（可多選，勾部門時自動帶入）'");
    $acols = $db->query("SHOW COLUMNS FROM qa_ask_dept_cfg")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('paper_slot', $acols, true)) {
        $db->exec("ALTER TABLE qa_ask_dept_cfg ADD COLUMN paper_slot VARCHAR(12) NULL COMMENT '對應紙本相關單位意見的哪一格' AFTER position_id");
    }

    $db->exec("CREATE TABLE IF NOT EXISTS qa_abnormal_bom (
        id INT AUTO_INCREMENT PRIMARY KEY,
        order_id INT NOT NULL,
        bom_no VARCHAR(30) NOT NULL,
        is_main TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=主製令（客戶、料號、責任製程以它為準）',
        part_no VARCHAR(60) NULL COMMENT '建立當下的料號，只供顯示',
        sort_order INT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uk_ob (order_id, bom_no),
        KEY idx_o (order_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='異常單↔製令（退貨的是組合件時會有好幾張，扣款金額一起加總）'");

    $db->exec("CREATE TABLE IF NOT EXISTS qa_abnormal_del_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        order_id INT NOT NULL,
        abnormal_order_no VARCHAR(20) NULL,
        act VARCHAR(10) NOT NULL DEFAULT 'delete' COMMENT 'delete=刪除 / restore=還原',
        reason VARCHAR(255) NULL,
        snapshot TEXT NULL COMMENT '刪除當下的主要欄位，單被還原或事後查核時對得起來',
        acted_by INT NULL,
        acted_name VARCHAR(40) NULL,
        acted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_o (order_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='異常單刪除／還原紀錄（軟刪除，資料留著可查）'");

    $db->exec("CREATE TABLE IF NOT EXISTS qa_scrap_seq (
        seq_date DATE NOT NULL PRIMARY KEY,
        last_no INT NOT NULL DEFAULT 0
    ) DEFAULT CHARSET=utf8mb4 COMMENT='報廢單號流水（F+民國年3碼+MMDD+3碼）'");

    // ── 主表擴充欄位 ────────────────────────────────────────
    $cols = $db->query("SHOW COLUMNS FROM qa_abnormal_order")->fetchAll(PDO::FETCH_COLUMN);
    $add = [];
    $need = [
        'fill_date'        => "ADD COLUMN fill_date DATE NULL COMMENT '填寫日期（紙本表頭；業務日期，版次依它回推）'",
        'ir_no'            => "ADD COLUMN ir_no VARCHAR(30) NULL COMMENT '客退單號 ir_track.IR_no'",
        'ir_id'            => "ADD COLUMN ir_id INT NULL COMMENT 'ir_track.IR_id'",
        'client_name'      => "ADD COLUMN client_name VARCHAR(60) NULL COMMENT '客戶（開單時由來源帶入，可改）'",
        'part_no'          => "ADD COLUMN part_no VARCHAR(60) NULL COMMENT '料號'",
        'batch_qty'        => "ADD COLUMN batch_qty INT NULL COMMENT '批量'",
        'insp_qty'         => "ADD COLUMN insp_qty INT NULL COMMENT '檢驗數'",
        'ng_qty'           => "ADD COLUMN ng_qty INT NULL COMMENT '不良數'",
        'resp_process_no'  => "ADD COLUMN resp_process_no INT NULL COMMENT '責任單位－製程 process_no.ProcessNo'",
        'resp_is_internal' => "ADD COLUMN resp_is_internal TINYINT(1) NOT NULL DEFAULT 0 COMMENT '責任廠商是否為廠內加工廠商(maker_list.internal=1)'",
        'decider_cfg_id'   => "ADD COLUMN decider_cfg_id INT NULL COMMENT '填表人選定的決策者設定列 qa_decider_cfg.cfg_id'",
        'decider_user_id'  => "ADD COLUMN decider_user_id INT NULL COMMENT '指定的決策者本人（可留空＝該範圍任一人皆可）'",
        'disp_decided_by'  => "ADD COLUMN disp_decided_by INT NULL COMMENT '實際做出處置判定的人'",
        'disp_decided_at'  => "ADD COLUMN disp_decided_at DATETIME NULL",
        'gm_deduct'        => "ADD COLUMN gm_deduct TINYINT(1) NOT NULL DEFAULT 0 COMMENT '總經理裁示：是否扣款（勾了就可填左下角扣款確認，與報廢與否無關）'",
        'surcharge_rate'   => "ADD COLUMN surcharge_rate DECIMAL(6,3) NULL COMMENT '製程金額加成，1.1＝×110%',",
        'deduct_qty'       => "ADD COLUMN deduct_qty DECIMAL(14,3) NULL COMMENT '扣款數量 PCS'",
        'deduct_unit_amt'  => "ADD COLUMN deduct_unit_amt DECIMAL(14,2) NULL COMMENT '核准扣款金額 元/PCS'",
        'deduct_exec'      => "ADD COLUMN deduct_exec VARCHAR(60) NULL COMMENT '執行'",
        'deduct_notify_no' => "ADD COLUMN deduct_notify_no VARCHAR(120) NULL COMMENT '通知扣款（移轉單號，可加註備註）'",
        'deduct_pm_by'     => "ADD COLUMN deduct_pm_by INT NULL COMMENT '(生管)簽章',",
        'deduct_pm_at'     => "ADD COLUMN deduct_pm_at DATETIME NULL",
        'deduct_qc_by'     => "ADD COLUMN deduct_qc_by INT NULL COMMENT '(品管)簽章'",
        'deduct_qc_at'     => "ADD COLUMN deduct_qc_at DATETIME NULL",
        'deduct_appr_by'   => "ADD COLUMN deduct_appr_by INT NULL COMMENT '核准（管理課 會計/主管）'",
        'deduct_appr_at'   => "ADD COLUMN deduct_appr_at DATETIME NULL",
        'scrap_no'         => "ADD COLUMN scrap_no VARCHAR(20) NULL COMMENT '報廢單號（結案當下配發，F+民國年3碼+MMDD+3碼）'",
        'scrap_no_at'      => "ADD COLUMN scrap_no_at DATETIME NULL",
        'owner_sign_by'    => "ADD COLUMN owner_sign_by INT NULL COMMENT '(業務/品管)承辦',",
        'owner_sign_at'    => "ADD COLUMN owner_sign_at DATETIME NULL",
        'closed_by'        => "ADD COLUMN closed_by INT NULL",
        'client_id'        => "ADD COLUMN client_id CHAR(11) NULL COMMENT '客戶主檔 customer_list.customer_id；綁了製令或客退單就由來源自動帶，不給手打'",
        'gm_by_deputy'     => "ADD COLUMN gm_by_deputy TINYINT(1) NOT NULL DEFAULT 0 COMMENT '總經理裁示是由代理人簽的（列印時圖章右下角加「代」字）'",
        'part_d_id'        => "ADD COLUMN part_d_id INT NULL COMMENT '料號主檔 d_setting.d_id；綁了製令或客退單就由來源自動帶（同一個料號文字常分屬多家客戶，只存文字會歪）'",
        'deleted_at'       => "ADD COLUMN deleted_at DATETIME NULL COMMENT '軟刪除：清單不再出現，資料留著可查可還原（刪除紀錄見 qa_abnormal_del_log）'",
        'deleted_by'       => "ADD COLUMN deleted_by INT NULL",
        'resp_vendor_manual'  => "ADD COLUMN resp_vendor_manual TINYINT(1) NOT NULL DEFAULT 0 COMMENT '責任廠商是人工改的（不是由製令製程自動帶），畫面與列印要標示'",
        'resp_process_manual' => "ADD COLUMN resp_process_manual TINYINT(1) NOT NULL DEFAULT 0 COMMENT '責任製程是人工改的（不是從製令製程挑的）'",
        'auto_opened'      => "ADD COLUMN auto_opened TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=系統自動開立（報工NG觸發），非人工手動建立'",
        'close_notify_extra' => "ADD COLUMN close_notify_extra VARCHAR(500) NULL COMMENT '結案時額外通知的人員（JSON user id 陣列，決策者在結案確認畫面加的）'",
        'qc_mark_attach_id'  => "ADD COLUMN qc_mark_attach_id INT NULL COMMENT '線上檢驗開單時品管在圖面上標註的圖（附件 id）'",
        'auto_open_note'   => "ADD COLUMN auto_open_note VARCHAR(255) NULL COMMENT '自動開立的現場主管解析軌跡（誰不在職、最後選到誰），供追溯'",
        'vendor_pending'   => "ADD COLUMN vendor_pending TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=線上檢驗NG自動開立時該製程站沒登記廠商（暫歸廠內製程類別，補廠商後依廠內/外包自動改類別；補之前不可自動核准結案）'",
        'disp_by_deputy'   => "ADD COLUMN disp_by_deputy TINYINT(1) NOT NULL DEFAULT 0 COMMENT '處置判定是由不在決策者範圍內的人（第一層／代理）簽的，列印圖章右下角加「代」字'",
        'quick_l1_by'      => "ADD COLUMN quick_l1_by INT NULL COMMENT '雙層快速決策：第一層動手的人（轉呈或直接裁決）；同一張單這個人不可再簽第二層'",
        'quick_l1_at'      => "ADD COLUMN quick_l1_at DATETIME NULL",
        'quick_l1_granted' => "ADD COLUMN quick_l1_granted TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=第二層把未開放製程大類的單轉回第一層裁決'",
        'quick_mode'       => "ADD COLUMN quick_mode TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=開單當下走雙層快速決策（略過品管確認閘門，由第一層裁決者決策）'",
        'pm_report_id'     => "ADD COLUMN pm_report_id INT NULL COMMENT '來源報工紀錄 pm_process_daily_report.report_id（報廢扣減下游數量要靠它回推是哪一站發現的）'",
    ];
    foreach ($need as $c => $sql) if (!in_array($c, $cols, true)) $add[] = rtrim($sql, ',');
    if ($add) $db->exec("ALTER TABLE qa_abnormal_order " . implode(', ', $add));
    // 開單來源多一種：BOM＝製程中直接綁製令開立（不是從某一張檢驗單來的）。
    // 原本只有 IR/QC，不放寬的話「製程中開立」只能假冒成 QC，之後分不出是誰開的。
    /* 2026-10-02 再多一種 CS＝客訴：只綁客戶、沒有客退單也沒有製令（分類「客訴」就是這種）。
       **不可以借用 IR**——那一格在畫面與分析圖上都會顯示成「客退」，而客訴根本沒有退貨回來。 */
    try {
        $t = $db->query("SHOW COLUMNS FROM qa_abnormal_order LIKE 'source_type'")->fetch(PDO::FETCH_ASSOC);
        if ($t && (stripos((string)$t['Type'], "'BOM'") === false || stripos((string)$t['Type'], "'CS'") === false)) {
            $db->exec("ALTER TABLE qa_abnormal_order MODIFY COLUMN source_type ENUM('IR','QC','BOM','CS') NOT NULL
                       COMMENT 'IR=客退來源 QC=檢驗單來源 BOM=製程中直接開立 CS=客訴（只綁客戶）'");
        }
        /* 發現單位同樣要多一種「客戶」——客訴是客戶直接反映的，既沒有貨退回來（客退）也不是廠內發現。
           原本是 enum('廠內','客退')，不放寬的話客訴類別的單會在 INSERT 當下丟 1265 Data truncated
           而開不出來（2026-10-02 實測踩到）。 */
        $t = $db->query("SHOW COLUMNS FROM qa_abnormal_order LIKE 'found_unit'")->fetch(PDO::FETCH_ASSOC);
        if ($t && stripos((string)$t['Type'], 'enum') !== false && stripos((string)$t['Type'], "'客戶'") === false) {
            $db->exec("ALTER TABLE qa_abnormal_order MODIFY COLUMN found_unit ENUM('廠內','客退','客戶') NULL
                       COMMENT '發現單位：廠內／客退（退貨回來）／客戶（客訴，客戶直接反映）'");
        }
    } catch (Throwable $e) {}
    if (!in_array('scrap_no', $cols, true)) {
        try { $db->exec("ALTER TABLE qa_abnormal_order ADD UNIQUE KEY uk_scrap_no (scrap_no)"); } catch (Throwable $e) {}
    }

    // 扣款明細要記得「這一列是哪一張製令來的」（一張單可綁多張製令）
    $dcols = $db->query("SHOW COLUMNS FROM qa_abnormal_deduct")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('bom_no', $dcols, true)) {
        $db->exec("ALTER TABLE qa_abnormal_deduct ADD COLUMN bom_no VARCHAR(30) NULL COMMENT '這一列來自哪一張製令' AFTER transfer_id");
    }

    // 量測尺寸的「編號」：由線上檢驗帶入時存「當下檢驗表上那個尺寸的編號」（A,B,C 或 1,2,3），不是另外編的
    $mcols = $db->query("SHOW COLUMNS FROM qa_abnormal_measure")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('dim_code', $mcols, true)) {
        $db->exec("ALTER TABLE qa_abnormal_measure ADD COLUMN dim_code VARCHAR(12) NULL COMMENT '尺寸編號（帶入當下檢驗表2.0上的 A,B,C 或 1,2,3；人工列為使用者自填）' AFTER seq");
    }
    // 2026-10-30：公差上下限（絕對值）供畫面把超出範圍的實測值標紅；量測尺寸名稱放寬到 160 字（含標準／公差／範圍）
    if (!in_array('spec', $mcols, true)) {
        $db->exec("ALTER TABLE qa_abnormal_measure ADD COLUMN spec TEXT NULL COMMENT '量測規格 JSON：mode(TOL/RANGE)、std、up、lo、min、max、type(NUM/OKNG)'");
    }
    if (!in_array('lim_lo', $mcols, true)) {
        $db->exec("ALTER TABLE qa_abnormal_measure ADD COLUMN lim_lo DECIMAL(14,5) NULL COMMENT '合格下限（絕對值，線上檢驗帶入）'");
        $db->exec("ALTER TABLE qa_abnormal_measure ADD COLUMN lim_hi DECIMAL(14,5) NULL COMMENT '合格上限（絕對值，線上檢驗帶入）'");
        $db->exec("ALTER TABLE qa_abnormal_measure MODIFY dim_name VARCHAR(160) NULL COMMENT '量測尺寸'");
    }

    // ── 相關單位意見（逐輪徵詢）：沿用既有 flow 表，補上輪次與指定職稱 ──
    $fcols = $db->query("SHOW COLUMNS FROM qa_abnormal_order_flow")->fetchAll(PDO::FETCH_COLUMN);
    $fadd = [];
    $fneed = [
        'round_no'    => "ADD COLUMN round_no INT NOT NULL DEFAULT 1 COMMENT '第幾輪徵詢（一次送一個，收到回覆才決定下一個）'",
        'position_id' => "ADD COLUMN position_id INT NULL COMMENT '指定職稱（未指定特定人員時用）'",
        'asked_by'    => "ADD COLUMN asked_by INT NULL COMMENT '誰送出這一輪'",
        'asked_at'    => "ADD COLUMN asked_at DATETIME NULL",
        'replied_by'  => "ADD COLUMN replied_by INT NULL COMMENT '實際回覆的人'",
        'event_id'    => "ADD COLUMN event_id INT NULL COMMENT '這一輪的通知 live_event.id'",
        'position_ids'=> "ADD COLUMN position_ids VARCHAR(120) NULL COMMENT '指定的職稱可以有好幾個（管理員為該部門設的預設回覆職稱），逗號分隔；多人只要有一人回覆即可'",
    ];
    foreach ($fneed as $c => $sql) if (!in_array($c, $fcols, true)) $fadd[] = $sql;
    if ($fadd) $db->exec("ALTER TABLE qa_abnormal_order_flow " . implode(', ', $fadd));
    // 2026-12-30：決策後撤銷未回覆的徵詢（status='Voided'，紀錄保留）
    if (!in_array('voided_at', $fcols, true)) {
        $db->exec("ALTER TABLE qa_abnormal_order_flow MODIFY status ENUM('Pending','Received','Returned','Voided') NOT NULL DEFAULT 'Pending'");
        $db->exec("ALTER TABLE qa_abnormal_order_flow ADD COLUMN voided_at DATETIME NULL COMMENT '撤銷時間', ADD COLUMN void_reason VARCHAR(60) NULL COMMENT '撤銷原因'");
    }

    // 報工NG自動開單：一筆報工最多對到一張異常單（累積開單時同一張單會蓋到好幾筆），靠這欄防止被重複歸入
    try {
        $pcols = $db->query("SHOW COLUMNS FROM pm_process_daily_report")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('abnormal_order_id', $pcols, true)) {
            $db->exec("ALTER TABLE pm_process_daily_report ADD COLUMN abnormal_order_id INT NULL COMMENT '報工NG自動/補開歸入的品質異常單 qa_abnormal_order.id；NULL=尚未歸入任何異常單'");
        }
    } catch (Throwable $e) {}

    // 持續性生產每兩週提醒一次是否要先開累積異常單，記「上一次提醒是哪一天」，避免每天報工都跳提醒
    $db->exec("CREATE TABLE IF NOT EXISTS qab_pm_suggest_state (
        bom_ing_fid INT NOT NULL PRIMARY KEY,
        last_suggested_at DATE NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) DEFAULT CHARSET=utf8mb4 COMMENT='報工NG累積兩週提醒：每個bom_ing_fid最後一次跳提醒的日期'");

    // 自動開立的單新增：異常現象的「不可移除底稿」＋品管確認關卡（2026-09-24 使用者交辦）
    $cols2 = $db->query("SHOW COLUMNS FROM qa_abnormal_order")->fetchAll(PDO::FETCH_COLUMN);
    $add2 = [];
    $need2 = [
        'auto_phenomenon_base' => "ADD COLUMN auto_phenomenon_base VARCHAR(255) NULL COMMENT '自動開立時寫入的異常現象底稿（如「報工發現不良」），save_head 只准在後面補充、不可移除這段文字'",
        'qc_review_by'         => "ADD COLUMN qc_review_by INT NULL COMMENT '品管部門完成確認說明的人（自動開立單才會用到；有值即代表已確認可送決策）'",
        'qc_review_at'         => "ADD COLUMN qc_review_at DATETIME NULL",
    ];
    foreach ($need2 as $c => $sql) if (!in_array($c, $cols2, true)) $add2[] = $sql;
    if ($add2) $db->exec("ALTER TABLE qa_abnormal_order " . implode(', ', $add2));

    /* 2026-09-24：同一批NG可能拆分成好幾種處置（特採x2、重工x5、報廐x3），使用者拍板不是把
       「轉總經理裁示」跟特採/重工/報廐混在同一份選項清單裡，改成獨立開關（escalate_gm）；
       且整批同進退（不支援一部分主管自決、一部分轉呈——要嘛整批主管自己拆，要嘛整批轉總經理拆）。
       parent_order_id：拆分出來的子單指向原始單；原始單本身不會有這欄。子單就是完整一列
       qa_abnormal_order（含自己的 ng_qty=分配到的數量），這樣既有的 qab_bom_scrap_rows() 等下游
       完全不必改——它們本來就是「逐列查 is_closed+scrap_no+ng_qty」，子單天生就是對的一列。 */
    $cols3 = $db->query("SHOW COLUMNS FROM qa_abnormal_order")->fetchAll(PDO::FETCH_COLUMN);
    $add3 = [];
    $need3 = [
        'parent_order_id' => "ADD COLUMN parent_order_id INT NULL COMMENT '這張是拆分出來的子單時，指向原始單 id；原始單本身為 NULL'",
        'escalate_gm'      => "ADD COLUMN escalate_gm TINYINT(1) NOT NULL DEFAULT 0 COMMENT '主管把整批NG轉呈總經理裁示（獨立開關，不是處置方式清單裡的一個選項；勾了disp區的處置就不生效，改由總經理裁示區決定）'",
    ];
    foreach ($need3 as $c => $sql) if (!in_array($c, $cols3, true)) $add3[] = $sql;
    if ($add3) $db->exec("ALTER TABLE qa_abnormal_order " . implode(', ', $add3));
    if (!in_array('parent_order_id', $cols3, true)) {
        try { $db->exec("ALTER TABLE qa_abnormal_order ADD KEY idx_parent (parent_order_id)"); } catch (Throwable $e) {}
    }
    // 舊資料相容：「轉總經理裁示」原本是 qa_option(kind='disp') 裡的一個選項，現在改用獨立開關，
    // 停用它讓處置清單不再出現這個選項（is_active=0，歷史單的選取紀錄與判定仍完整保留，見 qab_need_gm()）
    try { $db->exec("UPDATE qa_option SET is_active=0 WHERE kind='disp' AND is_escalate=1 AND is_active=1"); } catch (Throwable $e) {}

    // 管理員設定：自動開立異常單要通知哪幾位品管部門人員（全站共用一份，不是逐單各自設定）
    $db->exec("CREATE TABLE IF NOT EXISTS qab_auto_qc_notify_cfg (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        sort_order INT NOT NULL DEFAULT 0,
        UNIQUE KEY uk_user (user_id)
    ) DEFAULT CHARSET=utf8mb4 COMMENT='自動開立異常單要通知確認的品管部門人員名單（管理員維護）'");

    /* ── 2026-09-29 使用者交辦：異常單分類 ───────────────────────────────
       ①清單要依分類分開顯示 ②分類可以帶一個「異常單號後綴詞」（例 -IR）
       ③**分類是必填**，報工NG自動開立的單一律歸到 is_pm_auto=1 的那一類。
       **判定一律看旗標不比對名稱**（管理員把「製程中」改名就會失效）——
       與 qa_option 的 is_scrap／is_escalate 同一條規則，見檔頭與 CLAUDE.md 鐵律4。 */
    $db->exec("CREATE TABLE IF NOT EXISTS qa_abnormal_cat (
        cat_id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(40) NOT NULL,
        suffix VARCHAR(10) NULL COMMENT '異常單號後綴詞（例 -IR）；留空＝不加後綴',
        is_pm_auto TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=報工NG累積自動開立的單歸入這一類（全站只有一列會是1）',
        sort_order INT NOT NULL DEFAULT 0,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL
    ) DEFAULT CHARSET=utf8mb4 COMMENT='品質異常單分類（管理員維護；決定清單分組與單號後綴）'");

    /* ── 2026-10-02 使用者交辦：分類決定「這一類的單一定要綁什麼」 ──────────
       IQC／FQC／製程不良＝綁製令、客訴＝綁客戶、退貨＝綁客退單(IR)＋製令。
       做成**逐分類三個旗標**而不是比對名稱（鐵律4）：管理員把「IQC」改名成
       「進料檢驗」時綁定規則才不會整個失效，也才能自己新增分類並指定要綁什麼。
       三個都沒勾＝沿用舊規則（製令或客退單任一即可），既有舊單不受影響。 */
    $catCols = $db->query("SHOW COLUMNS FROM qa_abnormal_cat")->fetchAll(PDO::FETCH_COLUMN);
    $addCat = [];
    $needCat = [
        'need_bom'    => "ADD COLUMN need_bom TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=這一類的單一定要綁製令編號'",
        'need_ir'     => "ADD COLUMN need_ir TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=這一類的單一定要綁客退單(IR)'",
        'need_client' => "ADD COLUMN need_client TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=這一類的單一定要綁客戶（客戶主檔 customer_list.customer_id）'",
        /* 2026-10-07 使用者更正：「線上檢驗NG自動開立」不該讓品管自己選類別，要依業務規則**全自動**
           判定——出貨檢驗(insp_kind=SHIP)→FQC；其餘依該製程站登記的廠商是否為廠內(maker_list.internal)
           分流→廠內查無廠商或廠內=製程不良、廠外(外包)=IQC。改成三個獨立旗標，各自全站唯一（同一類
           可以同時身兼多種情境，例如沒有特別區分廠內廠外時三個都勾同一類）。取代昨天才加的 is_qc_auto
           （一天內還沒有人真正依賴它，直接演進不留相容殼子）。 */
        'qc_auto_ship'     => "ADD COLUMN qc_auto_ship TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=線上出貨檢驗(insp_kind=SHIP)判定NG自動開立的單歸入這一類（全站只有一列會是1）'",
        'qc_auto_internal' => "ADD COLUMN qc_auto_internal TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=非出貨檢驗、該製程站廠商為廠內(或未登記廠商)時判定NG自動開立的單歸入這一類（全站只有一列會是1）'",
        'qc_auto_external' => "ADD COLUMN qc_auto_external TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=非出貨檢驗、該製程站廠商為外包(非廠內)時判定NG自動開立的單歸入這一類（全站只有一列會是1）'",
    ];
    foreach ($needCat as $c => $sql) if (!in_array($c, $catCols, true)) $addCat[] = $sql;
    if ($addCat) $db->exec("ALTER TABLE qa_abnormal_cat " . implode(', ', $addCat));
    // 舊欄位 is_qc_auto（2026-10-06 當天上線、尚未有人依賴）已被上面三個更細的旗標取代，順手清掉
    if (in_array('is_qc_auto', $catCols, true)) {
        try { $db->exec("ALTER TABLE qa_abnormal_cat DROP COLUMN is_qc_auto"); } catch (Throwable $e) { /* 已經清過或正在被鎖，下次再試 */ }
    }

    $cols4 = $db->query("SHOW COLUMNS FROM qa_abnormal_order")->fetchAll(PDO::FETCH_COLUMN);
    $add4 = [];
    $need4 = [
        'cat_id'     => "ADD COLUMN cat_id INT NULL COMMENT '異常單分類 qa_abnormal_cat.cat_id（新單必填；2026-09-29 之前的舊單可能是 NULL）'",
        'cause_note' => "ADD COLUMN cause_note VARCHAR(255) NULL COMMENT '異常原因分類的簡易說明（備註），列印時印在原因分類欄底下'",
        // 2026-10-06：線上檢驗NG自動開立——回指來源檢驗紀錄＋目前勾選列入內容的量測項目
        // （不可挪用既有 source_type/source_id，那是 IR/BOM/CS 業務實體綁定的既有語意）
        'src_qc_form_id'  => "ADD COLUMN src_qc_form_id INT NULL COMMENT '由哪一筆線上檢驗紀錄(qc_check_form.qc_form_id)自動開立，非此來源則為NULL'",
        'src_qc_item_sel' => "ADD COLUMN src_qc_item_sel TEXT NULL COMMENT '目前列入異常現象內容的量測項目索引(JSON陣列)，品管確認前可重新勾選套用'",
        // 2026-10-07：外包廠商回廠回報報廢數量自動開立——回指來源加工單流水帳，同一批流水帳
        // 累加報廢好幾次也只開一張單（存在就更新數量，不重複開單，見 qab_auto_open_from_outsource_return()）
        'deduct_unit_manual' => "ADD COLUMN deduct_unit_manual TINYINT(1) NOT NULL DEFAULT 0 COMMENT '核准扣款單價是否人工填過（1＝不再自動帶入）'",
        'deduct_notified_sig' => "ADD COLUMN deduct_notified_sig VARCHAR(20) NULL COMMENT '上次通知扣款填寫時的決策簽名，決策有變才再通知'",
        'deduct_notified_at' => "ADD COLUMN deduct_notified_at DATETIME NULL COMMENT '決策報廢後已通知生管填扣款的時間（只通知一次）'",
        'abn_total_qty' => "ADD COLUMN abn_total_qty INT NULL COMMENT '品管填的異常總數(PCS)，≥檢驗NG數、≤本批送驗數；報廢決策後自動帶入扣款數量'",
        'rework_of_id' => "ADD COLUMN rework_of_id INT NULL COMMENT '重工後檢驗又NG自動開立：指回造成重工的那張原異常單，非此來源則為NULL'",
        'src_outsource_batch_id' => "ADD COLUMN src_outsource_batch_id INT NULL COMMENT '由哪一筆加工單流水帳(bom_ing_outsource_batch.batch_id)回廠報廐自動開立，非此來源則為NULL'",
    ];
    foreach ($need4 as $c => $sql) if (!in_array($c, $cols4, true)) $add4[] = $sql;
    if ($add4) $db->exec("ALTER TABLE qa_abnormal_order " . implode(', ', $add4));
    if (!in_array('cat_id', $cols4, true)) {
        try { $db->exec("ALTER TABLE qa_abnormal_order ADD KEY idx_cat (cat_id)"); } catch (Throwable $e) {}
    }
    /* 單號要放得下後綴：原本 varchar(20) 剛好只夠 Q+3+4+3=11 碼的本體，
       加上最長 10 碼的後綴會被 MySQL 截斷（而且截斷之後還可能撞 UNIQUE）。 */
    try {
        $t = $db->query("SHOW COLUMNS FROM qa_abnormal_order LIKE 'abnormal_order_no'")->fetch(PDO::FETCH_ASSOC);
        if ($t && stripos((string)$t['Type'], 'varchar(20)') !== false) {
            $db->exec("ALTER TABLE qa_abnormal_order MODIFY COLUMN abnormal_order_no VARCHAR(32) NOT NULL COMMENT '異常單號＝Q+民國年3碼+MMDD+流水3碼，後面可再接分類後綴詞'");
        }
        $t = $db->query("SHOW COLUMNS FROM qa_abnormal_del_log LIKE 'abnormal_order_no'")->fetch(PDO::FETCH_ASSOC);
        if ($t && stripos((string)$t['Type'], 'varchar(20)') !== false) {
            $db->exec("ALTER TABLE qa_abnormal_del_log MODIFY COLUMN abnormal_order_no VARCHAR(32) NULL");
        }
    } catch (Throwable $e) {}
    /* auto_phenomenon_base 原本只給報工路徑的固定短字串「報工發現不良」用，VARCHAR(255) 夠用；
       2026-10-06 線上檢驗NG自動開立這條路徑的底稿是品管勾選的量測項目摘要，項目不限筆數，
       很容易超過255字被硬截斷——截斷後 qab_phenomenon_apply_reselect() 的子字串比對/置換會對不
       起來（底稿變成一段不完整的文字）。改存 TEXT，報工路徑的短字串存起來完全不受影響。 */
    try {
        $t = $db->query("SHOW COLUMNS FROM qa_abnormal_order LIKE 'auto_phenomenon_base'")->fetch(PDO::FETCH_ASSOC);
        if ($t && stripos((string)$t['Type'], 'varchar') !== false) {
            $db->exec("ALTER TABLE qa_abnormal_order MODIFY COLUMN auto_phenomenon_base TEXT NULL COMMENT '自動開立時的異常現象底稿，save_head 之後只准補充不可整段移除；線上檢驗NG路徑的底稿會隨「重新套用」一起更新'");
        }
    } catch (Throwable $e) {}

    try { qab_rework_schema($db); } catch (Throwable $e) {}
    try { qab_remake_schema($db); } catch (Throwable $e) {}   // 報廢後業務回填補做／不補（2026-11-05）
    qab_seed_defaults($db);
}

/** 第一次建置時塞入預設代碼（只在表是空的時候做，之後管理員怎麼改都不會被蓋回去） */
function qab_seed_defaults(PDO $db): void
{
    if ((int)$db->query("SELECT COUNT(*) FROM qa_cause_cat")->fetchColumn() === 0) {
        // 第一層沿用現場既有的 4M1E 講法，刻意不放「其他」（見檔頭說明）
        $ins = $db->prepare("INSERT INTO qa_cause_cat (parent_id, lv, name, sort_order) VALUES (NULL,1,?,?)");
        foreach (['人', '機器', '材料', '方法', '工具', '環境'] as $i => $n) $ins->execute([$n, ($i + 1) * 10]);
    }
    if ((int)$db->query("SELECT COUNT(*) FROM qa_option")->fetchColumn() === 0) {
        $ins = $db->prepare("INSERT INTO qa_option (kind,name,is_scrap,is_escalate,need_capa,sort_order) VALUES (?,?,?,?,?,?)");
        // 紙本「異常處置方式」四個勾選框
        $ins->execute(['disp', '特採', 0, 0, 0, 10]);
        $ins->execute(['disp', '報廢', 1, 0, 0, 20]);
        $ins->execute(['disp', '重工', 0, 0, 0, 30]);
        $ins->execute(['disp', '轉總經理裁示', 0, 1, 0, 40]);
        // 紙本「總經理裁示」四個勾選框
        $ins->execute(['gm', '特採', 0, 0, 0, 10]);
        $ins->execute(['gm', '報廢', 1, 0, 0, 20]);
        $ins->execute(['gm', '重工', 0, 0, 0, 30]);
        $ins->execute(['gm', '需矯正', 0, 0, 1, 40]);
    }
    /* 異常單分類（2026-10-02 使用者指定的五個預設值，取代原本的 製程中／客訴／其他）——
       **後綴詞刻意留空**，使用者原話「後綴先不用預設」，要用再由管理員到設定頁逐一補。
       「製程不良」帶 is_pm_auto=1＝報工NG累積自動開立的單歸到這一類。
       need_bom／need_ir／need_client＝這一類的單一定要綁什麼（使用者指定的規則）。 */
    if ((int)$db->query("SELECT COUNT(*) FROM qa_abnormal_cat")->fetchColumn() === 0) {
        $ins = $db->prepare("INSERT INTO qa_abnormal_cat
            (name,suffix,is_pm_auto,sort_order,need_bom,need_ir,need_client) VALUES (?,?,?,?,?,?,?)");
        //                名稱        後綴  自動 排序  製令 客退 客戶
        $ins->execute(['IQC',     null, 0, 10, 1, 0, 0]);
        $ins->execute(['FQC',     null, 0, 20, 1, 0, 0]);
        $ins->execute(['製程不良', null, 1, 30, 1, 0, 0]);
        $ins->execute(['客訴',     null, 0, 40, 0, 0, 1]);
        $ins->execute(['退貨',     null, 0, 50, 1, 1, 0]);
    }
}

/* ─────────────────────────────────────────────────────────────
   設定值（system_parameters）
   ───────────────────────────────────────────────────────────── */
function qab_setting_get(PDO $db, string $key, $default = null)
{
    try {
        $st = $db->prepare("SELECT param_value FROM system_parameters WHERE param_group=? AND param_key=? LIMIT 1");
        $st->execute([QAB_PARAM_GROUP, $key]);
        $v = $st->fetchColumn();
        if ($v === false || $v === null || $v === '') return $default;
        $d = json_decode((string)$v, true);
        return $d === null ? $default : $d;
    } catch (Throwable $e) { return $default; }
}

function qab_setting_set(PDO $db, string $key, $val): void
{
    $st = $db->prepare("INSERT INTO system_parameters (param_group, param_key, param_value)
                        VALUES (?,?,?) ON DUPLICATE KEY UPDATE param_value=VALUES(param_value)");
    $st->execute([QAB_PARAM_GROUP, $key, json_encode($val, JSON_UNESCAPED_UNICODE)]);
}

/** 製程金額加成的預設值（管理員設定；1＝不加成） */
function qab_default_rate(PDO $db): float
{
    $v = (float)qab_setting_get($db, 'surcharge_rate', 1);
    return $v > 0 ? $v : 1.0;
}

/** 首頁列表按年月批次列印時的清單標題（管理員可設；這份列印不綁 AS 文件，標題不能跟著 AS 文件名稱走） */
function qab_list_print_title(PDO $db): string
{
    $v = trim((string)qab_setting_get($db, 'list_print_title', ''));
    return $v !== '' ? $v : '品質異常處理單彙總清單';
}

/** 幾天以前的單算「補資料」（使用者定調：今日往前 10 天以前；做成可設定，預設 10） */
function qab_backfill_days(PDO $db): int
{
    $v = (int)qab_setting_get($db, 'backfill_days', 10);
    return ($v >= 0 && $v <= 3650) ? $v : 10;
}

/**
 * 這張單是不是「補資料」。
 * 判定用**表單自己的業務日期（填寫日期）**，不是建檔時間——補登的人本來就是今天才建檔。
 */
function qab_is_backfill(PDO $db, array $o): bool
{
    $biz = substr(trim((string)($o['fill_date'] ?: $o['occurrence_date'] ?: ($o['created_at'] ?? ''))), 0, 10);
    if ($biz === '') return false;
    $cut = date('Y-m-d', strtotime('-' . qab_backfill_days($db) . ' day'));   // 這一天（含）之後算「當期」
    return $biz < $cut;
}

/**
 * 來源（製令／客退單）帶出來的內容＝客戶＋料號，唯一實作。
 * 使用者要求：綁定製令或退貨單就要自動綁客戶，料號也要綁定後自動鎖定。
 * @return array ['client'=>['id','name','src'], 'part_no'=>?string, 'part_d_id'=>?int, 'batch'=>?int, 'src'=>'ir'|'bom'|'']
 */
function qab_resolve_source(PDO $db, ?string $bomNo, ?int $irId): array
{
    $out = ['client' => ['id' => null, 'name' => null, 'src' => ''], 'part_no' => null, 'part_d_id' => null,
            'batch' => null, 'src' => ''];
    if ($irId) {
        $st = $db->prepare("SELECT i.Client_name, i.d_id, i.d_setting_id, i.Qty FROM ir_track i WHERE i.IR_id=?");
        $st->execute([$irId]);
        if ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $out['src'] = 'ir';
            $out['part_no']   = trim((string)$r['d_id']) !== '' ? mb_substr((string)$r['d_id'], 0, 60) : null;
            $out['part_d_id'] = $r['d_setting_id'] ? (int)$r['d_setting_id'] : null;
            $out['batch']     = $r['Qty'] !== null ? (int)$r['Qty'] : null;
        }
    }
    // 客退單查不到料號時退回製令（手建的客退單常常只有單號與數量）
    if ($out['part_no'] === null && $bomNo !== null && trim($bomNo) !== '') {
        $st = $db->prepare("SELECT b.d_id, b.d_setting_id, b.sqty FROM bom b WHERE b.bom=? LIMIT 1");
        $st->execute([trim($bomNo)]);
        if ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $out['src'] = 'bom';
            $out['part_no']   = trim((string)$r['d_id']) !== '' ? mb_substr((string)$r['d_id'], 0, 60) : null;
            $out['part_d_id'] = $r['d_setting_id'] ? (int)$r['d_setting_id'] : null;
            $out['batch']     = $r['sqty'] !== null ? (int)$r['sqty'] : null;
        }
    }
    $out['client'] = qab_resolve_client($db, $bomNo, $irId);
    return $out;
}

/**
 * 客戶一律由來源決定（使用者要求：綁定製令或退貨單都應該自動綁定客戶）。
 * 判定順序與 bom_client_lib 同一條：**先看料號主檔綁定的客戶**（同一個料號文字在 d_setting
 * 常有好幾筆、分屬不同客戶，用文字去猜一定會撿錯家），主檔查不到才退回來源單上的客戶文字。
 * @return array ['id'=>?string, 'name'=>?string, 'src'=>'ir'|'bom'|'']
 */
function qab_resolve_client(PDO $db, ?string $bomNo, ?int $irId): array
{
    $none = ['id' => null, 'name' => null, 'src' => ''];
    /* 來源單只留客戶文字時的歸戶：走會計模組的 acc_customer_by_name()（**含別名**）。
       ERP 寫「義高工業」「高鋒工業」而主檔是「義高」「高鋒」，只比對完全相同的字串會有一成多對不到，
       而別名對照表是全站唯一一份，這裡不要再刻第二套比對規則。 */
    $byText = function (?string $nm) use ($db) {
        $nm = trim((string)$nm);
        if ($nm === '') return [null, null];
        try {
            require_once __DIR__ . '/acc_lib.php';
            $map = acc_customer_by_name($db);
            if (isset($map[$nm])) return [(string)$map[$nm]['customer_id'], (string)$map[$nm]['customer']];
        } catch (Throwable $e) { /* 會計模組不在時退回下面的字串比對 */ }
        $st = $db->prepare("SELECT customer_id, customer FROM customer_list WHERE customer=? ORDER BY is_inactive, customer_id LIMIT 1");
        $st->execute([$nm]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? [(string)$r['customer_id'], (string)$r['customer']] : [null, $nm];
    };

    if ($irId) {
        $st = $db->prepare("SELECT i.Client_name, cl.customer_id, cl.customer
                            FROM ir_track i
                            LEFT JOIN d_setting ds ON ds.d_id = i.d_setting_id
                            LEFT JOIN customer_list cl ON cl.customer_id = ds.Customer_Id
                            WHERE i.IR_id=?");
        $st->execute([$irId]);
        if ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            if (trim((string)$r['customer']) !== '') return ['id' => (string)$r['customer_id'], 'name' => (string)$r['customer'], 'src' => 'ir'];
            [$id, $nm] = $byText($r['Client_name']);
            // 客退單自己查不到客戶時（沒綁料號主檔、Client_name 也是空的）**不要就此回報「沒有客戶」**，
            // 底下還有一段製令可以問——同一張單常常兩個都綁，只認客退單會讓畫面整欄空白又看不出原因。
            if (trim((string)$nm) !== '') return ['id' => $id, 'name' => $nm, 'src' => 'ir'];
        }
    }
    if ($bomNo !== null && trim($bomNo) !== '') {
        $st = $db->prepare("SELECT b.Client_Name, cl.customer_id, cl.customer
                            FROM bom b
                            LEFT JOIN d_setting ds ON ds.d_id = b.d_setting_id
                            LEFT JOIN customer_list cl ON cl.customer_id = ds.Customer_Id
                            WHERE b.bom=? LIMIT 1");
        $st->execute([trim($bomNo)]);
        if ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            if (trim((string)$r['customer']) !== '') return ['id' => (string)$r['customer_id'], 'name' => (string)$r['customer'], 'src' => 'bom'];
            // 製令沒綁料號主檔時走 bom_client_lib 的完整判定（訂單 → 料號文字唯一對應）
            require_once __DIR__ . '/bom_client_lib.php';
            $m = eg_bom_client_resolve($db, [trim($bomNo)]);
            $nm = $m[trim($bomNo)] ?? $r['Client_Name'];
            [$id, $nm2] = $byText($nm);
            return ['id' => $id, 'name' => $nm2, 'src' => 'bom'];
        }
    }
    return $none;
}

/**
 * 最終裁示者。**兩種模式**（2026-09-29 使用者交辦改的）：
 *
 *   ①（預設）管理員在設定頁指定一個**部門＋職級門檻**——那個部門（含下轄）裡
 *      職級不低於門檻的主管**任何一位都可以裁示與簽章**，畫面與紙本上的文字一律
 *      顯示成「○○主管」（例：技術課主管），不再寫死「總經理」。
 *   ②沒有設定部門時**維持原本的行為**＝全站統一的組織角色綁定「最高核准人員」
 *      （org_role_lib 的 top_approver，設定入口 views/admin/org_role_setting.php），
 *      顯示文字退回「總經理」。既有資料與流程完全不受影響。
 *
 * 兩種模式都再過一次 delegate_lib 的代理解析（ai-rules/11）：本人請假時由代理人簽，
 * 並標記成代簽（列印時圖章右下角會加「代」字）。
 *
 * @param array $ctx 傳 ['log'=>true] 才寫代理事件紀錄；純顯示用一律不要寫（每次開畫面都寫會洗版）
 * @return array ['id','name','base_id','base_name','is_delegated','bound','mode','label','pool']
 *               bound=false 表示兩種設定都還沒做好（畫面要提示去設定）
 */
function qab_gm_person(PDO $db, array $ctx = []): array
{
    $cfg = qab_gm_cfg($db);
    $out = ['id' => 0, 'name' => '', 'base_id' => 0, 'base_name' => '', 'is_delegated' => false,
            'bound' => false, 'mode' => $cfg['dept_id'] > 0 ? 'dept' : 'top',
            'label' => qab_gm_label($db), 'pool' => []];

    if ($cfg['dept_id'] > 0) {
        $pool = qab_gm_people($db);
        $out['pool'] = $pool;
        if (!$pool) return $out;                 // 設了部門卻一個合格主管都沒有＝畫面要講出來
        $out['bound'] = true;
        $out['base_id'] = (int)$pool[0]['id'];   // 代表人＝職級最高那一位（誰簽都算數，見 qab_gm_can()）
        $out['base_name'] = (string)$pool[0]['name'];
    } else {
        require_once __DIR__ . '/org_role_lib.php';
        $u = eg_org_user($db, 'top_approver');
        if (!$u) return $out;
        $out['bound'] = true;
        $out['base_id'] = (int)$u['id'];
        $out['base_name'] = (string)($u['user_cname'] ?: $u['user_uname']);
    }
    $out['id'] = $out['base_id'];
    $out['name'] = $out['base_name'];
    try {
        require_once __DIR__ . '/delegate_lib.php';
        $r = eg_resolve_signer($db, $out['base_id'], array_merge(['flow_key' => 'qa_abnormal_gm', 'log' => false], $ctx));
        $sid = (int)($r['signer_id'] ?? 0);
        if ($sid > 0 && $sid !== $out['base_id']) {
            $st = $db->prepare("SELECT user_cname, user_uname FROM `user` WHERE id=?");
            $st->execute([$sid]);
            $p = $st->fetch(PDO::FETCH_ASSOC);
            $out['id'] = $sid;
            $out['name'] = $p ? (string)($p['user_cname'] ?: $p['user_uname']) : '';
            $out['is_delegated'] = !empty($r['is_delegated']);
        }
    } catch (Throwable $e) { /* 代理模組不在就用本人 */ }
    return $out;
}

/**
 * 最終裁示的部門設定：dept_id ＝哪一個部門，pos_level ＝職級門檻
 * （`position_level.level`：0＝最高決策者、1/2/3＝一~三階主管、NULL＝非主管，
 *   **數字越小越高**，所以門檻是「level ≦ 這個數字的人都算主管」，預設 3＝三階主管以上）。
 * dept_id=0 ＝沒設定，退回全站「最高核准人員」（見 qab_gm_person()）。
 */
function qab_gm_cfg(PDO $db): array
{
    $lv = (int)qab_setting_get($db, 'gm_pos_level', 3);
    if ($lv < 0) $lv = 0;
    if ($lv > 3) $lv = 3;
    return ['dept_id' => (int)qab_setting_get($db, 'gm_dept_id', 0), 'pos_level' => $lv];
}

/**
 * 畫面與紙本上要印的文字：設了部門就是「○○主管」（部門名稱即時查，不存一份文字＝鐵律4，
 * 部門改名會自動跟著變），沒設定就退回原本的「總經理」。
 */
function qab_gm_label(PDO $db): string
{
    static $cache = null;
    if ($cache !== null) return $cache;
    return $cache = qab_gm_label_for($db, (int)qab_setting_get($db, 'gm_dept_id', 0));
}

/** 指定部門會顯示成什麼稱呼（設定畫面要即時預覽「改成別的部門長什麼樣子」，不能只看已存檔的值） */
function qab_gm_label_for(PDO $db, int $deptId): string
{
    if ($deptId <= 0) return '總經理';
    $st = $db->prepare("SELECT name FROM department WHERE id=?");
    $st->execute([$deptId]);
    $n = trim((string)$st->fetchColumn());
    return $n === '' ? '總經理' : $n . '主管';
}

/**
 * 職級階梯：level => [職稱…]（依 position.sort_order 排）。
 * 設定畫面上只寫「3 階主管以上」看不出到底是哪些職稱（使用者回報），
 * 這一支就是拿來把階梯列出來的；level 由 `position_level` 維護（員工管理 → 職級設定）。
 * $maxLevel 之外的（例如 99＝超級管理員這種不是真的職務的）一律不列，列了只會讓人以為他也能簽。
 */
function qab_pos_level_names(PDO $db, int $maxLevel = 3): array
{
    $st = $db->prepare("SELECT pl.level, p.id, p.name
                          FROM position_level pl JOIN position p ON p.id = pl.position_id
                         WHERE pl.level IS NOT NULL AND pl.level <= ?
                         ORDER BY pl.level, p.sort_order, p.id");
    $st->execute([$maxLevel]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['level']][] = ['id' => (int)$r['id'], 'name' => (string)$r['name']];
    }
    ksort($out);
    return $out;
}

/** position_id => level（NULL＝非主管）；一個 request 只查一次 */
function qab_pos_levels(PDO $db): array
{
    static $m = null;
    if ($m !== null) return $m;
    $m = [];
    foreach ($db->query("SELECT position_id, level FROM position_level")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $m[(int)$r['position_id']] = $r['level'] === null ? null : (int)$r['level'];
    }
    return $m;
}

/**
 * 設定的那個部門（**含下轄**，組織是樹狀的，只比單一 id 會把組別的主管判成不是該部門的人）
 * 裡面，職級不低於門檻的在職主管——**任何一位都可以裁示**（使用者拍板）。
 * 依職級高→低排序，第一位當「代表人」顯示用。
 */
function qab_gm_people(PDO $db, ?int $deptIdOv = null, ?int $lvOv = null): array
{
    // 帶參數＝設定畫面的「改了還沒存檔，先看看會是誰」預覽；不帶＝用目前存起來的設定
    $cfg = qab_gm_cfg($db);
    if ($deptIdOv !== null) $cfg['dept_id'] = $deptIdOv;
    if ($lvOv !== null) $cfg['pos_level'] = max(0, min(3, $lvOv));
    if ($cfg['dept_id'] <= 0) return [];
    require_once __DIR__ . '/people_lib.php';
    require_once __DIR__ . '/org_role_lib.php';
    $deptIds = array_map('intval', eg_dept_subtree_ids($db, $cfg['dept_id']));
    if (!$deptIds) $deptIds = [$cfg['dept_id']];
    $lvMap = qab_pos_levels($db);
    $out = [];
    foreach (eg_people_list($db, ['dept_ids' => $deptIds, 'all_posts' => true]) as $r) {
        if (!in_array((int)$r['dept_id'], $deptIds, true)) continue;
        $pid = (int)($r['position_id'] ?? 0);
        $lv = $pid > 0 && array_key_exists($pid, $lvMap) ? $lvMap[$pid] : null;
        if ($lv === null || $lv > $cfg['pos_level']) continue;      // 非主管、或職級低於門檻
        $out[] = ['id' => (int)$r['id'], 'name' => (string)$r['user_cname'],
                  'dept_name' => (string)$r['dept_name'], 'position_name' => (string)$r['position_name'],
                  'level' => $lv, 'pos_sort' => (int)($r['position_sort'] ?? 9999),
                  'leave_note' => (string)($r['leave_note'] ?? '')];
    }
    usort($out, function ($a, $b) {
        return [$a['level'], $a['pos_sort'], $a['id']] <=> [$b['level'], $b['pos_sort'], $b['id']];
    });
    // 同一個人可能同時掛好幾個合格職務，只留職級最高的那一筆
    $seen = []; $uniq = [];
    foreach ($out as $r) { if (isset($seen[$r['id']])) continue; $seen[$r['id']] = 1; $uniq[] = $r; }
    return $uniq;
}

/** 這個人是不是「可以做最終裁示」的人（含代理人） */
function qab_gm_can(PDO $db, int $uid): bool
{
    if ($uid <= 0) return false;
    $gm = qab_gm_person($db);
    if ($gm['base_id'] === $uid || $gm['id'] === $uid) return true;
    foreach ($gm['pool'] as $p) if ((int)$p['id'] === $uid) return true;
    return false;
}

/**
 * 簽章格登記表（唯一來源）：補登時要能逐格指定人員與日期，畫面、API、列印都讀這一份。
 * perm＝平常誰能簽；補資料模式下一律由「異常單管理員」代為補登。
 */
function qab_sign_slots(?PDO $db = null): array
{
    // 「總經理 裁示」那一格的文字現在是管理員可設定的（見 qab_gm_label()）——
    // 有傳 $db 就即時查，沒傳（舊呼叫端）維持原本的字，不會壞。
    $gmLabel = $db ? qab_gm_label($db) : '總經理';
    return [
        'qcreview' => ['label' => '(品管) 確認說明完成', 'by' => 'qc_review_by', 'at' => 'qc_review_at', 'perm' => 'canQcNotify', 'ord' => 0],
        'owner' => ['label' => '(業務/品管) 承辦', 'by' => 'owner_sign_by',  'at' => 'owner_sign_at',  'perm' => 'canCreate',        'ord' => 1],
        'disp'  => ['label' => '(業務/品管) 主管', 'by' => 'disp_decided_by', 'at' => 'disp_decided_at', 'perm' => 'canDecide',       'ord' => 2],
        'gm'    => ['label' => $gmLabel . ' 裁示',  'by' => 'gm_decided_by',   'at' => 'gm_decided_at',   'perm' => 'canGm',           'ord' => 3],
        'pm'    => ['label' => '(生管) 簽章',      'by' => 'deduct_pm_by',    'at' => 'deduct_pm_at',    'perm' => 'canDeductFill',   'ord' => 4],
        'qc'    => ['label' => '(品管) 簽章',      'by' => 'deduct_qc_by',    'at' => 'deduct_qc_at',    'perm' => 'canQcSign',       'ord' => 5],
        'appr'  => ['label' => '核准 (管理課 會計/主管)', 'by' => 'deduct_appr_by', 'at' => 'deduct_appr_at', 'perm' => 'canDeductApprove', 'ord' => 6],
    ];
}

/**
 * 補登簽章要用的時間戳：日期由補登者指定，時間則接在「同一天已經有的簽章之後」隨機錯開，
 * 不跨日（ai-rules/21 第3條：時間要串接、不可各自獨立亂數，也不可因偏移跨天）。
 */
function qab_backfill_time(PDO $db, array $order, string $date): string
{
    $base = strtotime($date . ' 09:00:00');
    foreach (qab_sign_slots($db) as $s) {
        $at = trim((string)($order[$s['at']] ?? ''));
        if ($at === '' || substr($at, 0, 10) !== $date) continue;
        $t = strtotime($at);
        if ($t > $base) $base = $t;
    }
    $ts = $base + random_int(5 * 60, 180 * 60);
    $end = strtotime($date . ' 23:59:00');
    return date('Y-m-d H:i:s', min($ts, $end));
}

/**
 * 這個人在「那一天」是不是在職（補登簽章的守門）。
 * 走 eg_people_list_asof()：帶 asof 時**當時在職、現在已離職的人也會在名單裡**，
 * 補歷史單據才挑得到當時的人（ai-rules/22 第5坑）；用現況清單會整批挑不到又不報錯。
 */
function qab_user_asof_ok(PDO $db, int $uid, string $date): bool
{
    if ($uid <= 0 || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $date)) return false;
    require_once __DIR__ . '/people_lib.php';
    static $cache = [];
    if (!isset($cache[$date])) {
        $ids = [];
        foreach (eg_people_list_asof($db, [], $date) as $r) $ids[(int)$r['id']] = 1;
        $cache[$date] = $ids;
    }
    return isset($cache[$date][$uid]);
}

/**
 * 每個簽章格「該由哪個部門的人簽」＝全站組織角色綁定（org_role_lib，禁止在這裡寫死部門 id）。
 * 回傳的是 role_key 清單，空陣列＝不限部門（總經理裁示走最高核准人員，不是某個部門的人）。
 */
function qab_slot_dept_keys(string $slot): array
{
    switch ($slot) {
        case 'qcreview': return ['qc_dept'];                   // (品管) 確認說明完成
        case 'owner': return ['sales_dept', 'qc_dept'];        // (業務/品管) 承辦
        case 'disp':  return ['sales_dept', 'qc_dept'];        // (業務/品管) 主管
        case 'gm':    return [];                               // 總經理裁示
        case 'pm':    return ['pm_dept'];                      // (生管) 簽章
        case 'qc':    return ['qc_dept'];                      // (品管) 簽章
        case 'appr':  return ['acc_dept', 'hr_dept'];          // 核准（管理課 會計/主管）
    }
    return [];
}

/**
 * 補登簽章的候選人：**那一天在職**（ai-rules/22，當時在職現已離職的人也要挑得到）
 * ＋**屬於這一格該簽的部門**（使用者回報：(生管)簽章卻列出全公司的人）
 * ＋**那一天沒有請整天假、也沒有整天外出**（章不可能蓋在人不在的那一天）。
 *
 * @param bool $all true＝不做部門篩選（補舊單偶爾會有例外，畫面上要留一個「顯示全部」的退路）
 * @return array [['id','name','dept_id','dept_name','position_name'], ...] 一人一列
 */
function qab_sign_candidates(PDO $db, string $slot, string $date, bool $all = false, ?int $deptId = null): array
{
    if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $date)) $date = date('Y-m-d');
    require_once __DIR__ . '/people_lib.php';

    $deptIds = [];
    if ($deptId > 0) {
        /* 指定部門（相關單位意見的補登：選了生管組，右邊就只能出現生管組的人）。
           含下轄，因為組織是樹狀的，挑到課別時底下的組也要算。 */
        require_once __DIR__ . '/org_role_lib.php';
        $deptIds[(int)$deptId] = 1;
        try {
            foreach (eg_dept_subtree_ids($db, (int)$deptId) as $d) $deptIds[(int)$d] = 1;
        } catch (Throwable $e) { /* 沒有這支共用庫時就只取本部門 */ }
    } elseif (!$all) {
        require_once __DIR__ . '/org_role_lib.php';
        foreach (qab_slot_dept_keys($slot) as $k) {
            foreach (eg_org_dept_ids($db, $k) as $d) $deptIds[(int)$d] = 1;   // 含下轄（品管部→品管組）
        }
    }

    $rows = eg_people_list_asof($db, ['all_posts' => true], $date);
    $pick = [];
    foreach ($rows as $r) {
        $uid = (int)$r['id'];
        if ($deptIds && !isset($deptIds[(int)$r['dept_id']])) continue;
        if (isset($pick[$uid])) continue;                       // 兼任者只留命中範圍的第一筆
        $pick[$uid] = ['id' => $uid, 'name' => (string)$r['user_cname'],
                       'dept_id' => (int)$r['dept_id'], 'dept_name' => (string)$r['dept_name'],
                       'position_name' => (string)$r['position_name']];
    }
    if (!$pick) return [];

    /* 那一天請整天假或整天外出的人不可以蓋章（使用者明確要求）。
       走全站共用的 person_schedule_lib，不在這裡自己查請假單與公出單。 */
    try {
        require_once __DIR__ . '/person_schedule_lib.php';
        $sch = eg_psched_for_users($db, array_keys($pick), $date);
        foreach ($sch as $uid => $items) {
            foreach ($items as $it) {
                if (empty($it['allday'])) continue;
                if (in_array((string)($it['source'] ?? ''), ['leave', 'trip'], true)) { unset($pick[(int)$uid]); break; }
            }
        }
    } catch (Throwable $e) { /* 行程模組不在時就只做部門與在職判定 */ }

    $out = array_values($pick);
    usort($out, function ($a, $b) {
        return [$a['dept_name'], $a['position_name'], $a['name']] <=> [$b['dept_name'], $b['position_name'], $b['name']];
    });
    return $out;
}

/**
 * 補登模式下，「這一格是誰簽的、蓋哪一天」要由補登者指定（使用者要求：補登簽章區直接補結果與內容）。
 * 回傳 [signer_id, 'Y-m-d H:i:s']；不是補登模式或沒指定就回 [0, '']，呼叫端照原本的「現在、我」處理。
 *
 * $uid 是呼叫者本人 id，用來檢查「自動開立、非真正補資料」單是否已經 qab_admin_unlock 解鎖——
 * 這裡原本只認 is_backfill，導致 2026-09-24 起開放的「自動開立單也能代填代簽」對 disp/gm 這兩格
 * 完全沒生效：代簽人選了品管主管，因為這裡不認帳直接回 [0,'']，呼叫端就退回「$uid（目前登入者）」，
 * 於是印出來的簽章永遠是操作當下登入的那個人（多半是管理員），不是實際指定的那位。
 * sign_set 那條路已經有正確的「未解鎖就明確擋下」邏輯，這裡補齊同一套規則，不可以再默默退回登入者。
 */
function qab_backfill_sign_args(PDO $db, array $order, array $perms, array $post, int $uid = 0): array
{
    if (empty($perms['canBackfill'])) return [0, ''];
    $genuineBackfill = !empty($order['is_backfill']);
    if (!$genuineBackfill) {
        if (empty($order['auto_opened'])) return [0, ''];   // 不是補資料也不是自動開立，不支援代簽
        if (!qab_admin_unlock_valid($uid, (int)$order['id'])) {
            // 已經送了指定的代簽人卻還沒解鎖：一律明確擋下，絕不可以默默改用目前登入者頂替
            if ((int)($post['sign_by'] ?? 0) > 0) throw new RuntimeException('請先輸入操作確認密碼解鎖後再代填代簽');
            return [0, ''];
        }
    }
    $date = trim((string)($post['sign_date'] ?? ''));
    if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $date)) return [0, ''];
    if ($date > date('Y-m-d')) throw new RuntimeException('印章日期不可以是未來');
    $by = (int)($post['sign_by'] ?? 0);
    if ($by <= 0) return [0, ''];
    if (!qab_user_asof_ok($db, $by, $date)) throw new RuntimeException('選擇的人員在該日期並不在職，請改選當時在職的人');
    return [$by, qab_backfill_time($db, $order, $date)];
}

/**
 * 列印圖章要用的模板（管理員在清單頁「設定 → 其他設定」選；沒選就用系統預設回墨印）。
 * 注意 ai-rules/18 第11條：有模板時前端一定要連 eg_stamp_tpl.js 一起載，只載 eg_stamp.js 會靜默退回預設章。
 */
function qab_stamp_tpl(PDO $db, string $use = ''): ?array
{
    /* $use='ask' ＝相關單位意見那五格（紙本格子矮，通常會另外指定長方章）；
       沒有另外指定時退回一般簽章的模板。 */
    $key = $use === 'ask' ? 'stamp_tpl_ask_id' : 'stamp_tpl_id';
    $id = (int)qab_setting_get($db, $key, 0);
    if ($id <= 0 && $use !== '') $id = (int)qab_setting_get($db, 'stamp_tpl_id', 0);
    if ($id <= 0) return null;
    try {
        $st = $db->prepare("SELECT id, tpl_name, schema_json FROM stamp_template WHERE id=? AND is_active=1");
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        return ['id' => (int)$r['id'], 'tpl_name' => (string)$r['tpl_name'],
                'schema' => json_decode((string)$r['schema_json'], true)];
    } catch (Throwable $e) { return null; }
}

/**
 * 某個人在某一天的部門與職稱（圖章模板的 {部門}{職稱} token 要用「當時」的，ai-rules/22）。
 * @return array ['dept'=>string,'position'=>string]
 */
function qab_person_asof(PDO $db, int $uid, string $date): array
{
    if ($uid <= 0) return ['dept' => '', 'position' => ''];
    if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $date)) $date = date('Y-m-d');
    require_once __DIR__ . '/people_lib.php';
    static $cache = [];
    if (!isset($cache[$date])) {
        $m = [];
        foreach (eg_people_list_asof($db, [], $date) as $r) {
            $m[(int)$r['id']] = ['dept' => (string)$r['dept_name'], 'position' => (string)$r['position_name']];
        }
        $cache[$date] = $m;
    }
    return $cache[$date][$uid] ?? ['dept' => '', 'position' => ''];
}

/**
 * 新增一張品質異常單——唯一寫入路徑（2026-09-24 從 QaAbnormal_API.php 的 case 'create' 抽出）。
 * 人工開單（`QaAbnormal_API.php`）與「報工NG自動開單／管理員批次補開」（`qab_auto_open_from_pm_ng()`）
 * 共用這一支，不要再各刻一份——`created_by` 一律由呼叫端明確傳入（不可在這裡讀 $_SESSION），
 * 因為自動開單時「開單人」是解析出來的現場主管，不是操作當下按存檔的那個人。
 *
 * **要綁什麼由分類決定**（2026-10-02 使用者交辦，唯一判定 qab_cat_binds()）：IQC／FQC／製程不良＝製令、
 * 客訴＝客戶、退貨＝客退單＋製令。$data['kind'] 只在分類三個旗標都沒勾時才有作用（舊規則的退路）。
 *
 * $data 可用鍵：kind('ir'|'bom')、cat_id（**必填**，異常單分類）、fill_date、ir_id、bom_no、client_id、client_name、part_no、batch_qty、
 *              insp_qty、ng_qty、abnormal_phenomenon、created_by（必填）、
 *              resp_process_no（責任製程，選填；自動開單會直接帶，人工開單留給之後在「責任單位」段填）、
 *              auto_opened、auto_open_note、pm_report_id（報工NG自動/補開才會有）。
 * 回傳 ['id'=>int, 'no'=>string]，失敗一律丟例外（呼叫端自行決定要不要 catch）。
 */
function qab_create_order(PDO $db, array $data): array
{
    $uid = (int)($data['created_by'] ?? 0);
    if ($uid <= 0) throw new Exception('qab_create_order 缺少 created_by');
    $kind = ($data['kind'] ?? '') === 'ir' ? 'ir' : 'bom';
    $fillDate = trim((string)($data['fill_date'] ?? '')) ?: date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fillDate)) throw new Exception('填寫日期格式不正確');
    /* 異常單分類：使用者指定為**必填**（決定清單分組與單號後綴詞）。
       自動開單由呼叫端帶 qab_cat_auto_pm()；人工開單由畫面上的下拉選。 */
    $catId = (int)($data['cat_id'] ?? 0);
    if ($catId <= 0) throw new Exception('請選擇異常單類別');
    $catMap = qab_cat_map($db);
    if (!isset($catMap[$catId])) throw new Exception('選到的異常單類別不存在，請重新整理頁面後再試');
    if (!$catMap[$catId]['is_active']) throw new Exception('這個異常單類別已停用，請改選其他類別');

    $strOrNull = function ($v, $max) {
        if ($v === null) return null;
        $v = trim((string)$v);
        return $v === '' ? null : mb_substr($v, 0, $max);
    };
    $intOrNull = function ($v) {
        if ($v === null || $v === '') return null;
        return (int)$v;
    };

    $irId = null; $irNo = null;
    $bomNo = $strOrNull($data['bom_no'] ?? null, 30);
    $client = $strOrNull($data['client_name'] ?? null, 60);
    $partNo = $strOrNull($data['part_no'] ?? null, 60);
    $batch = $intOrNull($data['batch_qty'] ?? null);

    /* 這一類一定要綁什麼（唯一判定 qab_cat_binds）。三個旗標都沒勾的分類
       退回 2026-10-02 之前的舊規則＝由 $kind 決定製令或客退單其中一個必填。 */
    $binds = qab_cat_binds($db, $catMap[$catId]);
    $catName = $catMap[$catId]['name'];
    $needBom = $binds['legacy'] ? ($kind !== 'ir') : $binds['bom'];
    $needIr  = $binds['legacy'] ? ($kind === 'ir') : $binds['ir'];
    $needCli = $binds['legacy'] ? false            : $binds['client'];

    $irId = (int)($data['ir_id'] ?? 0) ?: null;
    if ($needIr && !$irId) throw new Exception('分類「' . $catName . '」一定要綁客退單（IR），請從清單選一張');
    if ($irId) {
        $st = $db->prepare("SELECT IR_id, IR_no, Client_name, d_id, Qty FROM ir_track WHERE IR_id=?");
        $st->execute([$irId]);
        $ir = $st->fetch(PDO::FETCH_ASSOC);
        if (!$ir) throw new Exception('找不到這張客退單');
        $irNo = (string)$ir['IR_no'];
        if ($partNo === null) $partNo = $ir['d_id'] !== '' ? mb_substr((string)$ir['d_id'], 0, 60) : null;
        if ($batch === null)  $batch  = $ir['Qty'] !== null ? (int)$ir['Qty'] : null;
    }
    if ($needBom && $bomNo === null) throw new Exception('分類「' . $catName . '」一定要綁製令編號，請從清單選一張');
    if ($bomNo !== null) {
        $st = $db->prepare("SELECT bom, d_id, Client_Name, sqty FROM bom WHERE bom=?");
        $st->execute([$bomNo]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) throw new Exception('找不到這張製令（製令編號請從清單選）');
        if ($partNo === null) $partNo = $b['d_id'] !== '' ? mb_substr((string)$b['d_id'], 0, 60) : null;
        if ($batch === null)  $batch  = $b['sqty'] !== null ? (int)$b['sqty'] : null;
    }

    // 客戶與料號一律由來源綁定，不採信呼叫端傳來的文字（與人工開單同一規則）
    $srcInfo = qab_resolve_source($db, $bomNo, $irId);
    $cli = $srcInfo['client'];
    $partDid = null;
    if ($srcInfo['src'] !== '') {
        $client  = $cli['name'];
        $partNo  = $srcInfo['part_no'];
        $partDid = $srcInfo['part_d_id'];
        if ($batch === null) $batch = $srcInfo['batch'];
    } elseif ($needCli) {
        /* 分類「客訴」這種只綁客戶的單：沒有製令也沒有客退單可以回推客戶，
           改成直接綁**客戶主檔**的編號，而且**名稱一律由主檔回查**不採信前端送的文字
           （與「客戶一律由來源綁定」同一條規則，手打的名稱對不到主檔完全看不出來）。 */
        $picked = qab_client_by_id($db, (string)($data['client_id'] ?? ''));
        if (!$picked) throw new Exception('分類「' . $catName . '」一定要綁客戶，請從客戶主檔清單選一家');
        $cli = ['id' => $picked['id'], 'name' => $picked['name'], 'src' => 'client'];
        $client = $picked['name'];
    }

    $ngQty = $intOrNull($data['ng_qty'] ?? null);
    $inspQty = $intOrNull($data['insp_qty'] ?? null);
    if ($inspQty === null && $batch && function_exists('qc_suggest_sample_qty')) {
        $inspQty = qc_suggest_sample_qty($db, (int)$batch);
    }
    $respProcessNo = $intOrNull($data['resp_process_no'] ?? null);
    $autoOpened = !empty($data['auto_opened']) ? 1 : 0;
    $autoNote = $strOrNull($data['auto_open_note'] ?? null, 255);
    $pmReportId = $intOrNull($data['pm_report_id'] ?? null);
    $phenomenon = $strOrNull($data['abnormal_phenomenon'] ?? null, 2000);
    $deciderCfgId = $intOrNull($data['decider_cfg_id'] ?? null);
    // 自動開立時寫入的異常現象底稿——save_head 之後只准補充、不可移除（2026-09-24 使用者交辦）。
    // 上限與 abnormal_phenomenon 同為 2000（欄位本身已於 2026-10-06 改成 TEXT）：報工路徑的底稿
    // 固定是「報工發現不良」短字串完全不受影響，線上檢驗NG路徑的底稿是品管勾選的量測項目摘要、
    // 項目不限筆數，若沿用舊的 255 上限會被截斷，之後比對/置換就對不起來。
    $phenomenonBase = $autoOpened ? $strOrNull($data['auto_phenomenon_base'] ?? $phenomenon, 2000) : null;

    /* 責任單位（製程＋廠商）在建單當下就一併帶出——2026-09-24 使用者回報：自動開立已經選好製程，
       但廠商欄卻是空的，要現場再手動選一次。同一張製令、同一個製程站在 bom_ing 上本來就已經記著
       是哪個廠商加工（外包廠商或廠內加工廠商皆同一欄位），這裡直接查那一站即可，不必等使用者
       進表單再選一次；查不到（製程未指定/純廠內無登記廠商）時維持空白，交由使用者或管理員填。
       2026-10-07 使用者回報「BOM總覽有發包資料卻沒帶入」，查出同一個 bom+process_no（同
       bom_sn）**可能分批發給好幾家廠商**（實測一站 3 筆、分屬 3 個不同廠商＋1 筆空廠商），原本
       「ORDER BY bom_sn ASC LIMIT 1」在這種分批情境下撿到的不一定是這筆檢驗真正對應的那一列。
       有明確來源列（$data['resp_bom_ing_fid']，自動開立NG路徑帶的就是這筆檢驗所屬的那一列）時
       一律直接用那一列，查不到才退回舊的「同製程最早一筆」當保守後備（人工開單等情境沒有單一
       來源列可用）。 */
    $respVendorId = null; $respIsInternal = 0; $respUnit = null;
    if ($respProcessNo !== null && $bomNo !== null) {
        $respBomIngFid = $intOrNull($data['resp_bom_ing_fid'] ?? null);
        if ($respBomIngFid) {
            $stv = $db->prepare("SELECT i.maker_id_no, ml.maker_id AS vendor_name, ml.internal
                                  FROM bom_ing i LEFT JOIN maker_list ml ON ml.maker_id_no = i.maker_id_no
                                  WHERE i.bom_ing_fid = ?");
            $stv->execute([$respBomIngFid]);
        } else {
            $stv = $db->prepare("SELECT i.maker_id_no, ml.maker_id AS vendor_name, ml.internal
                                  FROM bom_ing i LEFT JOIN maker_list ml ON ml.maker_id_no = i.maker_id_no
                                  WHERE i.bom = ? AND i.process_no = ? ORDER BY i.bom_sn ASC LIMIT 1");
            $stv->execute([$bomNo, $respProcessNo]);
        }
        $vrow = $stv->fetch(PDO::FETCH_ASSOC);
        if ($vrow) {   // 實際發包廠商優先（bom_ing 上的是製令預設廠商，常與實際發包不同）
            $fidV = $respBomIngFid ?: (int)$db->query("SELECT bom_ing_fid FROM bom_ing WHERE bom=" . $db->quote($bomNo)
                       . " AND process_no=" . (int)$respProcessNo . " ORDER BY bom_sn ASC LIMIT 1")->fetchColumn();
            $actV = qab_actual_vendor_map($db, [$fidV]);
            if (isset($actV[$fidV])) { $vrow['maker_id_no'] = $actV[$fidV]['maker_id_no']; $vrow['vendor_name'] = $actV[$fidV]['maker_id']; $vrow['internal'] = $actV[$fidV]['internal']; }
        }
        $vendorNameForUnit = '';
        if ($vrow && $vrow['maker_id_no'] !== null && $vrow['maker_id_no'] !== '') {
            $respVendorId = mb_substr((string)$vrow['maker_id_no'], 0, 11);
            $respIsInternal = (int)($vrow['internal'] ?? 0) === 1 ? 1 : 0;
            $vendorNameForUnit = (string)$vrow['vendor_name'];
        }
        // 報工自動開立、該站生管沒移轉廠商 → 依主檔管理「廠內廠商對應的製程大類／小類」自動帶入廠內廠商
        if ($respVendorId === null && $pmReportId) {
            require_once __DIR__ . '/internal_maker_bind_lib.php';
            $ivm = imb_resolve($db, (int)$respProcessNo);
            if ($ivm) {
                $respVendorId = mb_substr((string)$ivm['maker_id_no'], 0, 11);
                $respIsInternal = 1;
                $vendorNameForUnit = (string)$ivm['maker_id'];
            }
        }
        $procName = (string)$db->query("SELECT ProcessName FROM process_no WHERE ProcessNo=" . (int)$respProcessNo)->fetchColumn();
        $respUnit = trim(implode(' / ', array_filter([$procName, $vendorNameForUnit])));
        $respUnit = $respUnit !== '' ? mb_substr($respUnit, 0, 50) : null;
        // 報工發現的不良：該製程站沒登記任何廠商＝廠內自己的機台加工（外包一定會登記廠商），
        // 責任單位視為「廠內」，可帶入報工人員與其部門（2026-11-03 使用者回報 Q1151008001-BO）
        if ($respVendorId === null && $pmReportId) $respIsInternal = 1;
    }

    /* 來源代碼與「發現單位」一律看**實際綁到什麼**，不要看 $kind——分類驅動之後
       同一個 kind 可能綁到不同的東西（例：退貨同時綁客退單與製令）。
       CS＝客訴（只綁客戶，既沒有客退單也沒有製令）。 */
    $srcType   = $irId ? 'IR' : ($bomNo !== null ? 'BOM' : 'CS');
    $foundUnit = $irId ? '客退' : ($bomNo !== null ? '廠內' : '客戶');

    $db->beginTransaction();
    try {
        $no = qab_next_order_no($db, $fillDate, (string)$catMap[$catId]['suffix']);
        $db->prepare("INSERT INTO qa_abnormal_order
            (cat_id, abnormal_order_no, source_type, source_id, occurrence_date, fill_date, found_unit,
             ir_id, ir_no, bom_no, client_id, client_name, part_no, part_d_id, batch_qty, insp_qty, ng_qty,
             abnormal_phenomenon, created_by, created_at, surcharge_rate,
             resp_process_no, responsible_vendor_id, resp_is_internal, responsible_unit,
             auto_opened, auto_open_note, pm_report_id, decider_cfg_id, auto_phenomenon_base)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),?,?,?,?,?,?,?,?,?,?)")
           ->execute([$catId, $no, $srcType, (int)($irId ?: 0), $fillDate, $fillDate,
                      $foundUnit, $irId, $irNo, $bomNo, $cli['id'], $client, $partNo, $partDid, $batch,
                      $inspQty, $ngQty, $phenomenon, $uid, qab_default_rate($db),
                      $respProcessNo, $respVendorId, $respIsInternal, $respUnit,
                      $autoOpened, $autoNote, $pmReportId, $deciderCfgId, $phenomenonBase]);
        $id = (int)$db->lastInsertId();
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    qab_sync_ir_flag($db, $irId);
    return ['id' => $id, 'no' => $no];
}

/**
 * 客退單上的「已開立異常單」旗標（`ir_track.has_ncr`）。
 * 退貨單追蹤頁是靠它決定要顯示「開立」還是單號，本模組開單後沒同步就會一直顯示「開立」（使用者回報）。
 * **清成 0 之前要確認舊模組（qa_ir_ncr）也沒有紀錄**——那張表也會把同一個旗標設成 1，
 * 直接歸零會把舊資料的狀態一起洗掉。
 */
function qab_sync_ir_flag(PDO $db, ?int $irId): void
{
    $irId = (int)$irId;
    if ($irId <= 0) return;
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM qa_abnormal_order
                            WHERE deleted_at IS NULL AND (ir_id=? OR (source_type='IR' AND source_id=?))");
        $st->execute([$irId, $irId]);
        $n = (int)$st->fetchColumn();
        if ($n === 0) {
            $st = $db->prepare("SELECT COUNT(*) FROM qa_ir_ncr WHERE IR_id=?");
            $st->execute([$irId]);
            $n = (int)$st->fetchColumn();
        }
        $db->prepare("UPDATE ir_track SET has_ncr=? WHERE IR_id=?")->execute([$n > 0 ? 1 : 0, $irId]);
    } catch (Throwable $e) { /* 舊模組的表不在時就只看本模組 */ }
}

/**
 * 這一站（bom_ing_fid）目前「尚未歸入任何異常單」的報工明細——2026-09-24 使用者交辦。
 * 唯一查詢入口，`qab_auto_open_from_bom_ing()` 與 `qab_pm_suggest_check()` 都靠它算加總，
 * 不要各自寫一份「找還沒開單的NG」SQL（鐵律4）。
 * 回傳依 report_date、report_id 由舊到新排序的列，每列含 report_id/report_date/produced_qty/
 * ng_qty/production_user_id/Created_By；沒有任何未歸入的 NG 時回傳空陣列。
 */
function qab_pm_uncovered_reports(PDO $db, int $bomIngFid): array
{
    $st = $db->prepare("SELECT pdr.report_id, pdr.report_date, pdr.produced_qty,
                                pdr.production_user_id, pdr.Created_By,
                                COALESCE((SELECT SUM(ng.ng_qty) FROM pm_process_daily_ng ng WHERE ng.report_id = pdr.report_id), 0) AS ng_qty
                         FROM pm_process_daily_report pdr
                         WHERE pdr.bom_ing_fid = ? AND pdr.abnormal_order_id IS NULL
                         ORDER BY pdr.report_date ASC, pdr.report_id ASC");
    $st->execute([$bomIngFid]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    return array_values(array_filter($rows, function ($r) { return (int)$r['ng_qty'] > 0; }));
}

/**
 * 報工NG自動開單的「異常現象」文字：第一行固定「報工發現不良」（auto_phenomenon_base 底稿，之後只准補充），
 * 後面逐行帶入報工填的NG原因、數量與備註（2026-10-30 使用者交辦）。同原因合併數量、備註去重；
 * 查詢失敗或沒有明細時退回只有底稿，絕不影響開單。
 */
function qab_pm_ng_phenomenon(PDO $db, array $reportIds): string
{
    $base = '報工發現不良';
    $reportIds = array_values(array_filter(array_map('intval', $reportIds)));
    if (!$reportIds) return $base;
    try {
        $ph = implode(',', array_fill(0, count($reportIds), '?'));
        $st = $db->prepare("SELECT d.ng_id, COALESCE(t.ng_txt, '') AS ng_txt, d.ng_qty, d.ng_remark
                            FROM pm_process_daily_ng d LEFT JOIN ng_txt t ON t.ng_id = d.ng_id
                            WHERE d.report_id IN ($ph) AND d.ng_qty > 0
                            ORDER BY d.report_id, d.daily_ng_id");
        $st->execute($reportIds);
        $by = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = (int)$r['ng_id'];
            if (!isset($by[$k])) $by[$k] = ['txt' => trim((string)$r['ng_txt']) ?: ('NG原因#' . $k), 'qty' => 0, 'rem' => []];
            $by[$k]['qty'] += (int)$r['ng_qty'];
            $rm = trim((string)$r['ng_remark']);
            if ($rm !== '' && !in_array($rm, $by[$k]['rem'], true)) $by[$k]['rem'][] = $rm;
        }
        $lines = [$base];
        foreach ($by as $g) {
            $lines[] = '・' . $g['txt'] . ' ' . $g['qty'] . ' 件' . ($g['rem'] ? '：' . implode('；', $g['rem']) : '');
        }
        return mb_substr(implode("\n", $lines), 0, 2000);
    } catch (Throwable $e) {
        return $base;
    }
}

/**
 * 補開品質異常單前的「預覽」——給 `process_report_query.php` 的單筆／批次補開跳窗用，讓管理員
 * 在真的送出前先看到：這幾個站各自累積了多少NG、期間到哪一天，以及這次可以選的開立日期範圍。
 * 2026-09-24 使用者交辦：開立日期不可早於（批次跨多站時，取各站中較晚的）最後一次NG報工日期。
 * 唯一實作，不要在 view 檔案裡再組一次同樣的邏輯（鐵律4）。
 * @param int[] $bomIngFids 要預覽的站別（呼叫端已從勾選的 report_id 反查出來）
 * @return array ['stations'=>[['bom_ing_fid'=>,'bom_no'=>,'period_from'=>,'period_to'=>,'qty'=>],...],
 *   'min_date'=>跨站取較晚的 period_to（開立日期下限，含當天）,'max_date'=>今天（開立日期上限）]；
 *   全部站目前都沒有未歸入NG時 stations 為空陣列、min_date/max_date 仍會回傳今天供畫面顯示。
 */
function qab_backfill_preview_stations(PDO $db, array $bomIngFids): array
{
    $stations = [];
    $minDate = '';
    foreach (array_unique(array_map('intval', $bomIngFids)) as $fid) {
        if ($fid <= 0) continue;
        $uncovered = qab_pm_uncovered_reports($db, $fid);
        if (!$uncovered) continue;
        $st = $db->prepare("SELECT bom FROM bom_ing WHERE bom_ing_fid=?");
        $st->execute([$fid]);
        $bomNo = (string)$st->fetchColumn();
        $totalNg = 0;
        foreach ($uncovered as $r) $totalNg += (int)$r['ng_qty'];
        $periodFrom = (string)$uncovered[0]['report_date'];
        $periodTo   = (string)end($uncovered)['report_date'];
        if ($periodTo > $minDate) $minDate = $periodTo;
        $stations[] = ['bom_ing_fid' => $fid, 'bom_no' => $bomNo,
            'period_from' => $periodFrom, 'period_to' => $periodTo, 'qty' => $totalNg];
    }
    $today = date('Y-m-d');
    return ['stations' => $stations, 'min_date' => $minDate !== '' ? $minDate : $today, 'max_date' => $today];
}

/**
 * 由「一站（bom_ing_fid）累積至今尚未歸入的所有NG」自動（或管理員補開）建立**一張**品質異常單
 * ——2026-09-24 使用者更正：不是每筆報工各開一張，是加總到完工當下一次開；持續性生產（一直不完工）
 * 則由 `qab_pm_suggest_check()` 每兩週提醒一次是否要先開一張累積單。
 *
 * 唯一呼叫時機：①`process_schedule.php`/`process_schedule_NOW.php` 存檔報工且 `is_finished=1`
 * （完工）時自動觸發；②同一批檔案的「先開立」按鈕（使用者在兩週提醒跳窗選擇先開）；
 * ③`process_report_query.php` 管理員對舊資料「補開」/「批次補開」時手動觸發。
 *
 * 開單人＝現場主管：以 $triggerReportId 指定的那筆報工（沒指定就用最新一筆未歸入報工）的
 * 報工人員（`production_user_id`，缺值退回 `Created_By`）所屬部門單位主管，若當天不在職/請假則
 * 逐層往上找、最後保底找到全站最高決策者（`eg_unit_supervisor_available()`）。
 * 這支**只負責找人與建單，不做任何權限檢查**——它本來就是系統代表「現場主管」這個角色自動執行的
 * 動作，不是某個登入者在操作。
 *
 * @param int $bomIngFid 要累積的那一站
 * @param ?int $triggerReportId 這次是被哪一筆報工觸發的（完工那一筆／使用者按「先開立」當下最新一筆）；
 *   缺省時取未歸入清單裡最新的一筆
 * @param ?string $fillDate 開立日期（業務日期），僅供「補開」（`process_report_query.php` 管理員手動觸發）
 *   指定；不給或傳空字串一律用今天（自動觸發／「先開立」按鈕維持原行為）。2026-09-24 使用者交辦：
 *   補開時允許選日期，但**不可早於這批NG裡最後一次報工日期（$periodTo）**、不可晚於今天、且必須是
 *   工作日，三者任一不符直接丟例外（訊息寫明原因，呼叫端 `qab_backfill_open` 逐站 try/catch 收集到
 *   failed[] 顯示給管理員，不會讓整批補開因一站日期不合法就全部失敗）。
 * @return array|null 成功回傳 ['id'=>,'no'=>,'opener'=>,'qty'=>,'period_from'=>,'period_to'=>,
 *   'report_ids'=>[...]]；這一站目前沒有任何未歸入的NG（不該被呼叫，防呆）回傳 null。
 * 呼叫端（尤其是報工存檔的路徑）務必自己包 try/catch——**這支失敗絕不可以讓報工存不進去**。
 */
function qab_auto_open_from_bom_ing(PDO $db, int $bomIngFid, ?int $triggerReportId = null, ?string $fillDate = null): ?array
{
    require_once __DIR__ . '/unit_supervisor_lib.php';
    require_once __DIR__ . '/leave_lib.php'; // 補開時驗證開立日期是不是工作日要用 eg_leave_is_workday()
    qab_ensure_schema($db);

    $uncovered = qab_pm_uncovered_reports($db, $bomIngFid);
    if (!$uncovered) return null;

    $st = $db->prepare("SELECT bom, process_no FROM bom_ing WHERE bom_ing_fid=?");
    $st->execute([$bomIngFid]);
    $bi = $st->fetch(PDO::FETCH_ASSOC);
    if (!$bi) return null;

    $trigger = null;
    if ($triggerReportId) {
        foreach ($uncovered as $r) { if ((int)$r['report_id'] === $triggerReportId) { $trigger = $r; break; } }
    }
    if (!$trigger) $trigger = end($uncovered); // 沒指定或指定的那筆已不在未歸入清單裡，退回最新一筆

    $totalNg = 0; $totalProduced = 0; $reportIds = [];
    foreach ($uncovered as $r) { $totalNg += (int)$r['ng_qty']; $totalProduced += (int)$r['produced_qty']; $reportIds[] = (int)$r['report_id']; }
    $periodFrom = (string)$uncovered[0]['report_date'];
    $periodTo   = (string)end($uncovered)['report_date'];

    // 開立日期：預設今天（自動觸發／先開立走這條，行為不變）；補開可指定，但一定要落在
    // 「這批最後一次NG報工日（含）～今天」的工作日區間（使用者拍板：不可早於NG日期）。
    $today = date('Y-m-d');
    $fillDate = trim((string)$fillDate);
    if ($fillDate !== '') {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fillDate)) throw new Exception('開立日期格式不正確');
        if ($fillDate < $periodTo) throw new Exception('開立日期（' . $fillDate . '）不可早於這批NG最後一次報工日期（' . $periodTo . '）');
        if ($fillDate > $today) throw new Exception('開立日期不可晚於今天（' . $today . '）');
        if (!eg_leave_is_workday($db, $fillDate)) throw new Exception('開立日期（' . $fillDate . '）不是工作日，請改選其他日期');
        $openDate = $fillDate;
    } else {
        $openDate = $today;
    }

    $triggerDate = (string)$trigger['report_date'];
    $prodUserId  = (int)($trigger['production_user_id'] ?: $trigger['Created_By']);
    $opener = eg_unit_supervisor_available($db, $prodUserId, null, $triggerDate);
    if (empty($opener['id'])) {
        // 連最高決策者都沒綁定——這是組織設定缺口，不是這支的錯，留下明確原因讓管理員去 process_report_query.php 補開
        throw new Exception('找不到可以自動開單的現場主管（含最高決策者皆未綁定），請至 org_role_setting 設定「最高核准人員」後再補開');
    }

    $noteParts = [];
    if ($opener['source'] === 'top_approver') $noteParts[] = '逐層往上皆無可用主管，改由全站最高決策者開立';
    if (!empty($opener['trail'])) $noteParts[] = '略過：' . implode('、', $opener['trail']);
    $noteParts[] = '累積期間：' . $periodFrom . ($periodFrom !== $periodTo ? '～' . $periodTo : '') . '（共 ' . count($uncovered) . ' 筆報工）';
    $noteParts[] = '觸發報工人員：' . $prodUserId . '；製程：' . (string)$bi['process_no'];
    $autoNote = mb_substr(implode('；', $noteParts), 0, 255);

    $data = [
        'kind' => 'bom',
        'bom_no' => (string)$bi['bom'],
        'fill_date' => $openDate,   // 開單的業務日期（預設今天，補開可指定）；累積的實際期間寫在 abnormal_phenomenon 與 auto_open_note
        'batch_qty' => $totalProduced + $totalNg,
        'insp_qty' => $totalProduced + $totalNg,   // 報工是逐件自檢，不是抽樣，檢驗數＝全數
        'ng_qty' => $totalNg,
        // 累積期間、筆數等細節已經寫在 $autoNote（auto_open_note，管理員可追溯），畫面上的異常現象
        // 只要一句話講清楚是怎麼發現的就好（2026-09-24 使用者交辦：拿掉一大串期間統計文字）
        'abnormal_phenomenon' => qab_pm_ng_phenomenon($db, $reportIds),
        'created_by' => (int)$opener['id'],
        'resp_process_no' => (int)$bi['process_no'],
        'resp_bom_ing_fid' => $bomIngFid,
        'auto_opened' => 1,
        'auto_open_note' => $autoNote,
        'pm_report_id' => (int)$trigger['report_id'],
        // 決策者自動＝品管主管（2026-09-24 使用者拍板）：沿用管理員在「設定→決策者」已經設好的
        // 品管部門那一列（qa_decider_cfg），換人由品管課職務調動自然反映，不必另外解析出特定人選。
        'decider_cfg_id' => qab_decider_cfg_id_for_dept($db, 'qc_dept'),
        /* 分類：一律歸到管理員勾了「報工NG自動開立」旗標的那一類（預設＝製程中）。
           **不可以比對名稱**——管理員把分類改名，自動開單就會整個開不出來（鐵律4）。 */
        'cat_id' => qab_cat_auto_pm($db),
    ];
    if (!$data['cat_id']) {
        throw new Exception('尚未設定「報工NG自動開立」要歸入哪一個異常單類別，請先到清單頁的「設定 → 異常單類別」勾選一個類別');
    }
    $created = qab_create_order($db, $data);
    // 2026-11-02：報工自動開立的單，異常總數＝報工NG累計數（報廢決策後自動帶入扣款數量；扣款數量欄品管可改）
    $db->prepare("UPDATE qa_abnormal_order SET abn_total_qty=ng_qty WHERE id=? AND abn_total_qty IS NULL")->execute([$created['id']]);
    $ph = implode(',', array_fill(0, count($reportIds), '?'));
    $db->prepare("UPDATE pm_process_daily_report SET abnormal_order_id=? WHERE report_id IN ($ph)")
       ->execute(array_merge([$created['id']], $reportIds));
    // 責任單位的部門／人員自動帶入「報工人員與其部門」（2026-11-03 使用者交辦）：只有責任廠商是廠內加工
    // 廠商時才有這兩欄（與 save_head 同一條規則）；部門依各筆報工的報工日回推當時所屬部門（ai-rules/22），
    // 多筆報工有多位人員就全帶入（qa_abnormal_resp 本來就可複選）。失敗只記 log，不影響開單。
    try {
        $isInt = (int)$db->query("SELECT COALESCE(resp_is_internal,0) FROM qa_abnormal_order WHERE id=" . (int)$created['id'])->fetchColumn();
        if ($isInt === 1) {
            require_once __DIR__ . '/unit_supervisor_lib.php';
            require_once __DIR__ . '/ng_reason_lib.php';
            $rp = $db->prepare("SELECT report_id, production_user_id, report_date FROM pm_process_daily_report WHERE report_id IN ($ph)");
            $rp->execute($reportIds);
            $insR = $db->prepare("INSERT IGNORE INTO qa_abnormal_resp (order_id, dept_id, user_id) VALUES (?,?,?)");
            foreach ($rp->fetchAll(PDO::FETCH_ASSOC) as $rr) {
                $ru = (int)$rr['production_user_id'];
                if ($ru <= 0) continue;
                // NG 原因設為「不帶入部門／人員」（例如來料不良、機台異常）的報工不帶（報工排程管理→NG原因設定）
                if (!ng_reason_report_needs_resp($db, (int)$rr['report_id'])) continue;
                $rd = (int)eg_unit_user_dept($db, $ru, (string)$rr['report_date']);
                if ($rd > 0) $insR->execute([(int)$created['id'], $rd, $ru]);
            }
        }
    } catch (Throwable $e) { error_log('qab auto resp fill: ' . $e->getMessage()); }
    // 這一站的累積已經清空，兩週提醒的計時器一併歸零，下一批NG從頭起算
    $db->prepare("DELETE FROM qab_pm_suggest_state WHERE bom_ing_fid=?")->execute([$bomIngFid]);
    // 通知管理員設定的品管部門人員來補充說明並確認——品管完整填寫後才送主管決策，不會自動送決策
    // （2026-09-24 使用者拍板）；沒設定名單時這一步就先略過，單子仍停在「待品管確認說明」等管理員處理。
    // 雙層快速決策已啟用：報工自動開立的單也走快速決策（略過品管確認、直接通知第一層／第二層）；
    // 沒啟用才維持原本的「品管確認說明」閘門
    $quickOn = false;
    try {
        $fresh = qab_order($db, $created['id']);
        $vendorMissing = $fresh && !qab_auto_close_allowed($fresh);
        $quickOn = qab_quick_after_auto_open($db, (int)$created['id'], (int)$opener['id'],
            '製令 ' . (string)$bi['bom'] . ' 報工累積發現 ' . $totalNg . ' 件NG', (string)$bi['bom'], (int)$bi['process_no'], $vendorMissing);
    } catch (Throwable $e) { $quickOn = false; }
    if (!$quickOn) {
        try { qab_notify_qc_review($db, $created['id'], (string)$bi['bom'], $totalNg); } catch (Throwable $e) {}
    }
    return ['id' => $created['id'], 'no' => $created['no'], 'opener' => $opener['name'], 'quick' => $quickOn ? 1 : 0,
            'qty' => $totalNg, 'period_from' => $periodFrom, 'period_to' => $periodTo, 'report_ids' => $reportIds];
}

/**
 * 通知管理員設定的品管部門人員：這張自動開立的異常單需要他們補充說明後才能送決策。
 * 一律走 `qa_notify.php` 既有的 `eg_qa_insert_event()`（唯一通知入口，站內＋Web Push＋Telegram
 * 一次到位，不另外自己組 live_event／live_event_target，鐵律4）；名單為空時安靜不發，不是錯誤。
 */
function qab_notify_qc_review(PDO $db, int $orderId, string $bomNo, int $ngQty, ?string $triggerDesc = null): void
{
    $people = qab_auto_qc_notify_list($db);
    if (!$people) return;
    require_once __DIR__ . '/qa_notify.php';
    $st = $db->prepare("SELECT abnormal_order_no FROM qa_abnormal_order WHERE id=?");
    $st->execute([$orderId]);
    $no = (string)$st->fetchColumn();
    $title = '品質異常單待品管確認：' . $no;
    // $triggerDesc：這張單是怎麼來的那半句話，預設沿用報工路徑原本的講法（既有呼叫端不受影響）；
    // 線上檢驗NG路徑（qab_auto_open_from_qc_ng）會帶自己的講法，不講「報工累積發現」才不會誤導。
    $triggerDesc = $triggerDesc ?? ('製令 ' . $bomNo . ' 報工累積發現 ' . $ngQty . ' 件NG');
    $content = $triggerDesc . '，系統已自動開立異常單 ' . $no
             . '，請補充異常現象說明後按「確認完成」送出主管決策。';
    $targets = array_map(function ($p) { return ['type' => 'user', 'id' => (int)$p['id'], 'mode' => 'read']; }, $people);
    eg_qa_insert_event($db, $orderId, $title, $content, $targets, null, 0, [
        'ref_type' => 'QA_QC_REVIEW',
        'url' => '/EGsystem/views/QA/qa_abnormal_form.php?id=' . $orderId,
    ]);
}

/**
 * 線上檢驗 NG 判定後，品管當場直接自動開立品質異常單草稿（2026-10-06 使用者要求，比照
 * qab_auto_open_from_bom_ing() 同一套「草稿＋品管確認」模式）。差異：
 *  ①開單人就是當下操作的品管人員本人（created_by 直接用登入者，不像報工路徑要解析現場主管——
 *    那條路徑是批次/系統觸發沒有真人在場，這裡人就在眼前按鈕）；
 *  ②異常現象只放一句固定的簡短說明（細節看量測表），**量測尺寸與實測值一律寫進既有的
 *    qa_abnormal_measure**（表單原本就有「量測尺寸與實測值」這張表，是真正結構化的量測資料，
 *    不是塞進一段文字描述裡——鐵律4：不要另外發明一套文字格式去表達本來就有欄位的東西）；
 *  ③分類**全自動判定，不讓品管自己選**（2026-10-07 使用者更正，取代昨天「候選不只一個時手動挑」
 *    的做法）：出貨檢驗(insp_kind=SHIP)→qc_auto_ship；其餘依該製程站登記的廠商是否為廠內
 *    (maker_list.internal=1，或完全沒登記廠商)→qc_auto_internal，外包→qc_auto_external
 *    （qab_cat_auto_qc_resolve()，與報工路徑的 is_pm_auto 分開，管理員三種情境可各自配置）；
 *  ④多記一筆 src_qc_form_id（回指來源檢驗紀錄）／src_qc_item_sel（目前勾選狀態，JSON陣列），
 *    供品管事後回到異常單用「由檢驗紀錄帶入」重新勾選時，picker 畫面知道上次勾了哪幾項。
 * $measures：量測列陣列，每列 ['dim_name'=>string, 'vals'=>string[]]（最多12個實測值，比照紙本）；
 * 不限筆數——qa_abnormal_measure 本來就是一張單對多列的表，不是紙本那種寫死三列的限制。
 * $selectedKeys：目前勾選的量測項目索引（對應 get_history_record 回傳 items 的順序）。
 */
function qab_auto_open_from_qc_ng(PDO $db, int $qcFormId, int $createdBy, array $measures, array $selectedKeys, ?string $qcNote = null, ?int $abnTotal = null, ?string $fillDate = null): array
{
    // $fillDate：開單日期（業務日期）。不給＝照舊（qab_create_order 預設今天）；
    // 「建議開立」補開時由呼叫端明確傳「補開當天」，不是檢驗日。
    qab_ensure_schema($db);
    if ($qcFormId <= 0) throw new Exception('缺少 qc_form_id');
    if ($createdBy <= 0) throw new Exception('缺少開單人');
    if (!$measures) throw new Exception('請至少勾選一個量測項目列入異常單內容');

    // 同一筆檢驗紀錄不可重複自動開立（前端已有「已開立異常單」的擋下，這裡是最後一道防線，
    // 例如重複點擊/網路延遲重送）——查到既有的直接回傳，不報錯也不新建第二張。
    $exist = $db->prepare("SELECT id, abnormal_order_no FROM qa_abnormal_order WHERE src_qc_form_id=? AND deleted_at IS NULL LIMIT 1");
    $exist->execute([$qcFormId]);
    if ($row = $exist->fetch(PDO::FETCH_ASSOC)) {
        return ['id' => (int)$row['id'], 'no' => (string)$row['abnormal_order_no'], 'existed' => true];
    }

    // 出貨檢驗(insp_kind=SHIP) 不掛 bom_ing_fid（使用者拍板「獨立為成品出貨，不需掛製程」，
    // 見 inspection_entry_v2.php 的 ship_source 說明），BOM 號碼要讀 f.ship_bom，不是 bi.bom。
    $st = $db->prepare("SELECT f.bom_ing_fid, f.insp_no, f.insp_kind, f.ng_qty, f.incoming_qty, f.sample_qty, f.ship_bom,
                                bi.bom, bi.process_no
                         FROM qc_check_form f
                         LEFT JOIN bom_ing bi ON bi.bom_ing_fid = f.bom_ing_fid
                         WHERE f.qc_form_id=?");
    $st->execute([$qcFormId]);
    $qc = $st->fetch(PDO::FETCH_ASSOC);
    if (!$qc) throw new Exception('找不到這筆檢驗紀錄');
    $isShip = (string)($qc['insp_kind'] ?? '') === 'SHIP';
    $vendorMissing = false;
    $bomNo = $isShip ? (string)($qc['ship_bom'] ?? '') : (string)($qc['bom'] ?? '');
    if ($bomNo === '') throw new Exception('這筆檢驗紀錄沒有連結到製令，無法自動開立異常單（請改用人工開單）');

    /* 分類判定（2026-10-07 使用者定案的業務規則，全自動不問人）：
       ①出貨檢驗(insp_kind=SHIP)→scope='ship'；
       ②其餘＝依這筆檢驗所屬的那一個製程站（bom_ing_fid，不是同製程同 bom 取最早一站——
         這裡要的是「這批到底是不是外包」，一定要用這筆檢驗實際對應的那一站）登記的廠商
         是否為廠內加工廠商（maker_list.internal=1）或完全沒登記廠商 → scope='internal'；
         登記了廠商且不是廠內（外包）→ scope='external'。
       **不可以比對名稱**——管理員把分類改名，自動開單就會整個開不出來（鐵律4，與報工路徑同一條規則）。 */
    if ($isShip) {
        $scope = 'ship';
    } else {
        $vrow = null;
        if (!empty($qc['bom_ing_fid'])) {
            $stv = $db->prepare("SELECT bi.maker_id_no, ml.internal
                                  FROM bom_ing bi LEFT JOIN maker_list ml ON ml.maker_id_no = bi.maker_id_no
                                  WHERE bi.bom_ing_fid=?");
            $stv->execute([(int)$qc['bom_ing_fid']]);
            $vrow = $stv->fetch(PDO::FETCH_ASSOC);
        }
        $hasVendor = $vrow && $vrow['maker_id_no'] !== null && $vrow['maker_id_no'] !== '';
        /* 2026-10-29 使用者定案：沒登記廠商仍照常自動開單，但先暫歸「廠內製程」類別（選項A），
           並標 vendor_pending、通知生管補廠商；補了廠商之後由 qab_vendor_pending_resolve() 依廠內/外包改類別。 */
        $vendorMissing = !$hasVendor;
        $isInternal = !$hasVendor || (int)($vrow['internal'] ?? 0) === 1;
        $scope = $isInternal ? 'internal' : 'external';
    }
    $scopeMap = qab_qc_auto_scope_map();
    $catId = qab_cat_auto_qc_resolve($db, $scope);
    if (!$catId) {
        throw new Exception('尚未設定「線上檢驗NG自動開立」的「' . $scopeMap[$scope]['label']
            . '」要歸入哪一個異常單類別，請先到清單頁的「設定 → 異常單類別」勾選');
    }

    $autoNote = mb_substr('品管於線上檢驗判定NG時自動開立（檢驗單號 ' . (string)$qc['insp_no'] . '）', 0, 255);
    $phenomenon = '線上檢驗判定不良（檢驗單號 ' . (string)$qc['insp_no'] . '），詳細量測數據見上方「量測尺寸與實測值」。';
    // 2026-11-02：這張檢驗單是「重工後檢驗」→ 異常現象開頭標明是重工後異常，並記下原異常單
    $reworkOf = 0;
    try {
        $rwq = $db->prepare("SELECT rework_of_order_id FROM qc_check_form WHERE qc_form_id=?");
        $rwq->execute([$qcFormId]);
        $reworkOf = (int)$rwq->fetchColumn();
    } catch (Throwable $e) {}
    if ($reworkOf > 0) {
        $rwNo = (string)$db->query("SELECT abnormal_order_no FROM qa_abnormal_order WHERE id=" . $reworkOf)->fetchColumn();
        $phenomenon = '【重工後異常】原異常單 ' . $rwNo . ' 決策重工，第' . ((int)(qab_rework_round_of($db, $reworkOf))) . '次重工回廠檢驗仍不良。' . $phenomenon;
    }

    // 2026-11-02：異常總數（品管填）≥ 本次檢驗NG數、≤ 本批送驗數；沒送（舊呼叫端）就不處理
    if ($abnTotal !== null) {
        if ($abnTotal < (int)$qc['ng_qty']) throw new Exception('異常總數不可小於本次檢驗的不良數（' . (int)$qc['ng_qty'] . '）');
        if ($abnTotal > (int)$qc['incoming_qty']) throw new Exception('異常總數不可大於本批送驗數（' . (int)$qc['incoming_qty'] . '）');
    }
    $data = [
        'kind' => 'bom',
        'bom_no' => $bomNo,
        'batch_qty' => (int)$qc['incoming_qty'],
        'insp_qty' => (int)$qc['sample_qty'],
        'ng_qty' => (int)$qc['ng_qty'],
        'abnormal_phenomenon' => $phenomenon,
        'created_by' => $createdBy,
        'resp_process_no' => $qc['process_no'] !== null ? (int)$qc['process_no'] : null,
        // 同一站可能分批發給好幾家廠商（鐵律4以外的既有資料事實），帶上這筆檢驗實際所屬的
        // bom_ing_fid，讓 qab_create_order() 的廠商自動帶入精準指到這一列，不是同站隨便撿一列。
        'resp_bom_ing_fid' => (!$isShip && !empty($qc['bom_ing_fid'])) ? (int)$qc['bom_ing_fid'] : null,
        'auto_opened' => 1,
        'auto_open_note' => $autoNote,
        // 決策者自動＝品管主管，沿用管理員在「設定→決策者」已設好的品管部門那一列，
        // 與報工路徑同一支解析，換人由品管課職務調動自然反映。
        'decider_cfg_id' => qab_decider_cfg_id_for_dept($db, 'qc_dept'),
        'auto_phenomenon_base' => $phenomenon,
        'cat_id' => $catId,
    ];
    if ($fillDate !== null && $fillDate !== '') $data['fill_date'] = $fillDate;
    $created = qab_create_order($db, $data);
    $id = $created['id'];

    $db->prepare("UPDATE qa_abnormal_order SET src_qc_form_id=?, src_qc_item_sel=? WHERE id=?")
       ->execute([$qcFormId, json_encode(array_values($selectedKeys), JSON_UNESCAPED_UNICODE), $id]);
    if ($reworkOf > 0) $db->prepare("UPDATE qa_abnormal_order SET rework_of_id=? WHERE id=?")->execute([$reworkOf, $id]);

    // 量測尺寸與實測值——寫法與 QaAbnormal_API.php 的 save_head 處理 measures 完全同一套
    // （先清空重建，seq 從 1 起算），不另外重寫一次 INSERT 邏輯。
    $insM = $db->prepare("INSERT INTO qa_abnormal_measure (order_id,seq,dim_code,dim_name,vals,lim_lo,lim_hi,spec) VALUES (?,?,?,?,?,?,?,?)");
    $seq = 1;
    foreach ($measures as $m) {
        $dimName = mb_substr(trim((string)($m['dim_name'] ?? '')), 0, 160);
        [$specJson, $limLo, $limHi] = qab_measure_spec($m);
        $dimCode = mb_substr(trim((string)($m['code'] ?? '')), 0, 12);
        $vals = array_values(array_map('strval', (array)($m['vals'] ?? [])));
        $insM->execute([$id, $seq++, $dimCode !== '' ? $dimCode : null, $dimName, json_encode($vals, JSON_UNESCAPED_UNICODE), $limLo, $limHi, $specJson]);
    }

    // 品管在 2.0 跳窗填的備註 → 異常單「品管備註」(qa_ps)
    $qcNote = trim((string)$qcNote);
    if ($abnTotal !== null) {
        // 異常總數記成欄位（決策報廢時自動帶入扣款數量），並寫在品管備註第一列，下一列起才是品管填的備註
        $db->prepare("UPDATE qa_abnormal_order SET abn_total_qty=? WHERE id=?")->execute([$abnTotal, $id]);
        $qcNote = '異常總數：' . $abnTotal . ' PCS' . ($qcNote !== '' ? "
" . $qcNote : '');
    }
    if ($qcNote !== '') {
        $db->prepare("UPDATE qa_abnormal_order SET qa_ps=? WHERE id=?")->execute([mb_substr($qcNote, 0, 2000), $id]);
    }
    if ($vendorMissing) {
        $db->prepare("UPDATE qa_abnormal_order SET vendor_pending=1 WHERE id=?")->execute([$id]);
    }

    $desc = '線上檢驗（檢驗單號 ' . (string)$qc['insp_no'] . '）判定製令 ' . (string)$qc['bom'] . ' 不良 ' . (int)$qc['ng_qty'] . ' 件';
    $quick = qab_quick_ready($db);
    if ($quick) {
        /* 雙層快速決策：略過「品管確認」閘門（品管備註已在開單當下填過），直接通知第一層裁決者。
           以開單人當作已確認人（qc_review_by），單的狀態直接進入待決策。 */
        $db->prepare("UPDATE qa_abnormal_order SET quick_mode=1, qc_review_by=?, qc_review_at=NOW() WHERE id=?")->execute([$createdBy, $id]);
        try {
            // 製程大類有開放給第一層 → 通知第一層；沒開放 → 通知第二層（可自己決策或轉回第一層）
            $fresh = qab_order($db, $id);
            $v = $fresh ? qab_quick_view($db, $fresh, 0) : ['open_for_l1' => 1];
            if (!empty($v['open_for_l1'])) {
                qab_notify_quick_l1($db, $id, $desc);
            } else {
                $pool = qab_quick_l2_pool($db);
                qab_quick_notify($db, $id, $pool['ids'], '品質異常單待決策（未開放第一層）：' . $created['no'],
                    $desc . '。此製程大類未開放第一層直接決策，請決策或轉回第一層。');
            }
        } catch (Throwable $e) {}
    } else {
        // 通知管理員設定的品管部門人員來補充說明並確認——品管完整填寫後才送主管決策，不會自動送決策，
        // 與報工路徑同一套「品管確認」閘門（qc_review_by／qc_review_at），只是這裡觸發來源不同。
        try { qab_notify_qc_review($db, $id, (string)$qc['bom'], (int)$qc['ng_qty'], $desc); } catch (Throwable $e) {}
    }
    if ($vendorMissing) {
        try {
            $pn = $qc['process_no'] !== null ? (string)$db->query("SELECT ProcessName FROM process_no WHERE ProcessNo=" . (int)$qc['process_no'])->fetchColumn() : null;
            qab_notify_vendor_missing($db, $id, (string)$qc['bom'], $pn);
        } catch (Throwable $e) {}
    }

    return ['id' => $id, 'no' => $created['no'], 'existed' => false, 'vendor_pending' => $vendorMissing ? 1 : 0, 'quick' => $quick ? 1 : 0];
}

/** BOM總覽自動開立異常單的開單人：員工編號 99991「生管公用」（使用者指定）；查不到該帳號回 0 */
function qab_bom_auto_opener_uid(PDO $db): int
{
    static $uid = null;
    if ($uid === null) {
        $st = $db->prepare("SELECT id FROM user WHERE id=?");
        $st->execute([99991]);
        $uid = (int)$st->fetchColumn();
    }
    return $uid;
}

/**
 * 外包廠商回廠時回報報廢數量，自動開立品質異常單草稿提醒品管填寫（2026-10-07 使用者交辦）。
 * 比照 qab_auto_open_from_qc_ng() 同一套「草稿＋品管確認」模式與分類判定規則（廠內/廠外看
 * maker_list.internal，刻意不另寫一套邏輯——與線上檢驗NG路徑判定同一個業務事實，只是這裡
 * 一定拿得到明確的廠商代號，不像那邊還要分 SHIP/未登記廠商兩種退路）。
 * **只接在 OreadyReply_ForPm_BaseOfTime.php 新加的回廠跳窗**，刻意不套用到 OreadyReply_ForPm_
 * BaseOfTime2.php 既有流程（使用者拍板：那頁僅供測試，之後會廢棄，不動它的既有行為）。
 * $batchId：bom_ing_outsource_batch.batch_id。同一批流水帳可能分好幾次累加報廢數量，
 * 已經開過單且尚未被品管確認/結案的，直接把數量更新成最新累積值而不重複開單；已確認或已
 * 結案的單不再覆蓋（人工已經介入過的內容，不可被系統自動改掉）。
 */
function qab_auto_open_from_outsource_return(PDO $db, int $batchId, int $createdBy): ?array
{
    qab_ensure_schema($db);
    if ($batchId <= 0) throw new Exception('缺少 batch_id');
    if ($createdBy <= 0) throw new Exception('缺少開單人');
    // BOM總覽（外包回廠／補登／管理員修正）自動開立的單，開單人一律記為「生管公用」帳號（2026-11-11 使用者指定），
    // 不記實際按存檔的人；帳號不存在時才退回操作者
    $pmUid = qab_bom_auto_opener_uid($db);
    if ($pmUid > 0) $createdBy = $pmUid;

    $st = $db->prepare("SELECT b.bom_ing_fid, b.maker_id_no, b.maker_id, b.scrap_qty AS total_scrap, b.badmat_qty AS total_badmat,
                                bi.bom, bi.process_no
                         FROM bom_ing_outsource_batch b
                         LEFT JOIN bom_ing bi ON bi.bom_ing_fid = b.bom_ing_fid
                         WHERE b.batch_id=?");
    $st->execute([$batchId]);
    $ob = $st->fetch(PDO::FETCH_ASSOC);
    if (!$ob) throw new Exception('找不到這筆加工單流水帳');
    $scrapTotal = (float)($ob['total_scrap'] ?? 0);
    if ($scrapTotal <= 0) return null;   // 這一批目前沒有報廢數量，不用開單
    if (empty($ob['bom'])) throw new Exception('這筆加工單流水帳沒有連結到製令，無法自動開立異常單');

    $scrapQty = (int)round($scrapTotal);
    $badmatQty = (int)round((float)($ob['total_badmat'] ?? 0));   // 其中發料不良的數量（含在報廢數內）
    // 異常現象依「實際通報的類型」寫（2026-11-11 使用者要求：通報發料不良就寫發料不良，不可寫成「報廢／發料不良」這種模糊字樣）
    $pureScrap = max(0, $scrapQty - $badmatQty);
    $kinds = [];
    if ($badmatQty > 0) $kinds[] = ['發料不良', $badmatQty];
    if ($pureScrap > 0) $kinds[] = ['報廢', $pureScrap];
    $kindTxt = $kinds ? '廠商提報' . implode('、', array_map(fn($k) => $k[0], $kinds)) : '';   // 例：廠商提報發料不良／廠商提報報廢／廠商提報發料不良、報廢
    $kindQtyTxt = implode('、', array_map(fn($k) => $k[0] . ' ' . $k[1] . ' 件', $kinds));

    // 同一批加工單流水帳不可重複自動開立——已經開過單的，若尚未被品管確認/結案，更新成最新
    // 累積報廢數量（分批累加時數字才不會停在第一次）；已確認或已結案一律不再覆蓋。
    $exist = $db->prepare("SELECT id, abnormal_order_no, qc_review_at, is_closed, quick_mode, abnormal_phenomenon, auto_phenomenon_base FROM qa_abnormal_order WHERE src_outsource_batch_id=? AND deleted_at IS NULL LIMIT 1");
    $exist->execute([$batchId]);
    if ($row = $exist->fetch(PDO::FETCH_ASSOC)) {
        if (empty($row['is_closed']) && (empty($row['qc_review_at']) || (int)$row['quick_mode'] === 1)) {   // 快速決策中（尚未決定）的單 qc_review_at 已被系統填上，仍要跟著更新數量
            $db->prepare("UPDATE qa_abnormal_order SET batch_qty=?, insp_qty=?, ng_qty=? WHERE id=?")
               ->execute([$scrapQty, $scrapQty, $scrapQty, (int)$row['id']]);
            // 通報類型變了（例如後來又補登發料不良）：異常現象沒被人改過（仍等於系統底稿）才跟著改
            if ((int)$row['quick_mode'] === 1 && $kindTxt !== '' && (string)$row['abnormal_phenomenon'] === (string)$row['auto_phenomenon_base'] && (string)$row['abnormal_phenomenon'] !== $kindTxt) {
                $db->prepare("UPDATE qa_abnormal_order SET abnormal_phenomenon=?, auto_phenomenon_base=? WHERE id=?")->execute([$kindTxt, $kindTxt, (int)$row['id']]);
            }
        } elseif (!empty($row['is_closed']) && (int)$row['quick_mode'] === 1) {
            // 系統自動核准結案的廠商報廢單：同一批之後又累加報廢，同步更新數量（一批只留一張單，報廢量才不會漏扣）
            $db->prepare("UPDATE qa_abnormal_order SET batch_qty=?, insp_qty=?, ng_qty=?, updated_at=NOW() WHERE id=?")
               ->execute([$scrapQty, $scrapQty, $scrapQty, (int)$row['id']]);
        }
        return ['id' => (int)$row['id'], 'no' => (string)$row['abnormal_order_no'], 'existed' => true];
    }

    /* 分類判定：外包回廠一定看這一站登記的廠商是否為廠內加工廠商（與線上檢驗NG路徑同一套
       判斷依據，鐵律4）；查不到廠商或廠商是廠內加工廠商都算 internal，其餘算 external。
       outsource 回廠不會是 'ship'（出貨檢驗沒有加工單流水帳）。 */
    $makerIdNo = trim((string)($ob['maker_id_no'] ?? ''));
    $isInternal = true;
    if ($makerIdNo !== '') {
        $stv = $db->prepare("SELECT internal FROM maker_list WHERE maker_id_no=?");
        $stv->execute([$makerIdNo]);
        $isInternal = ((int)$stv->fetchColumn() === 1);
    }
    $scope = $isInternal ? 'internal' : 'external';
    $scopeMap = qab_qc_auto_scope_map();
    $catId = qab_cat_auto_qc_resolve($db, $scope);
    if (!$catId) {
        throw new Exception('尚未設定「線上檢驗NG自動開立」的「' . $scopeMap[$scope]['label']
            . '」要歸入哪一個異常單類別，請先到「品質異常處理單」清單頁的「設定 → 異常單類別」勾選');
    }

    $vendorTxt = ($ob['maker_id'] !== null && $ob['maker_id'] !== '') ? (string)$ob['maker_id'] : '（未登記廠商）';
    $autoNote = mb_substr('外包廠商回廠回報報廢（' . $vendorTxt . '，累積報廢 ' . $scrapQty . ' 件' . ($badmatQty > 0 ? '，其中發料不良 ' . $badmatQty . ' 件' : '') . '）', 0, 255);
    $quick = qab_quick_ready($db);
    $phenomenon = $quick ? $kindTxt
        : ($vendorTxt . ' 回廠時回報' . $kindQtyTxt . '，請確認不良原因並填寫異常原因分類。');

    $data = [
        'kind' => 'bom',
        'bom_no' => (string)$ob['bom'],
        'batch_qty' => $scrapQty,
        'insp_qty' => $scrapQty,
        'ng_qty' => $scrapQty,
        'abnormal_phenomenon' => $phenomenon,
        'created_by' => $createdBy,
        'resp_process_no' => $ob['process_no'] !== null ? (int)$ob['process_no'] : null,
        'resp_bom_ing_fid' => (int)$ob['bom_ing_fid'],
        'auto_opened' => 1,
        'auto_open_note' => $autoNote,
        'decider_cfg_id' => qab_decider_cfg_id_for_dept($db, 'qc_dept'),
        'auto_phenomenon_base' => $phenomenon,
        'cat_id' => $catId,
    ];
    $created = qab_create_order($db, $data);
    $id = $created['id'];

    $db->prepare("UPDATE qa_abnormal_order SET src_outsource_batch_id=? WHERE id=?")->execute([$batchId, $id]);

    // 含發料不良：要由品管判定（可能報廢、也可能重工／特採），不可自動核准成報廢——改走雙層快速決策通知第一層
    if ($quick && $badmatQty > 0) {
        $desc = $vendorTxt . '（製令 ' . (string)$ob['bom'] . '）回廠回報發料不良 ' . $badmatQty . ' 件' . ($scrapQty > $badmatQty ? '、報廢 ' . ($scrapQty - $badmatQty) . ' 件' : '') . '，請判定';
        qab_quick_after_auto_open($db, $id, $createdBy, $desc, (string)$ob['bom'], (int)($ob['process_no'] ?? 0), $makerIdNo === '');
        return ['id' => $id, 'no' => $created['no'], 'existed' => false, 'auto_closed' => 0, 'badmat' => $badmatQty];
    }
    // 雙層快速決策已啟用：廠商提報報廢不必再走品管確認，由第一層（請假／整天外出則第二層）自動核准並結案
    if ($quick) {
        $res = qab_quick_auto_scrap($db, $id, $scrapQty, $createdBy, (string)$created['no'], $vendorTxt, (string)$ob['bom']);
        return ['id' => $id, 'no' => $created['no'], 'existed' => false] + $res;
    }

    try {
        $desc = $vendorTxt . '（製令 ' . (string)$ob['bom'] . '）回廠回報報廢 ' . $scrapQty . ' 件';
        qab_notify_qc_review($db, $id, (string)$ob['bom'], $scrapQty, $desc);
    } catch (Throwable $e) {}

    return ['id' => $id, 'no' => $created['no'], 'existed' => false];
}

/**
 * 持續性生產（一直不完工）每兩週提醒一次是否要先開一張累積異常單——2026-09-24 使用者交辦。
 * 唯一呼叫時機：`process_schedule.php`/`process_schedule_NOW.php` 存檔報工且**未完工**時，每次都問一次
 * 「該不該跳提醒」，不是每天都跳——用 `qab_pm_suggest_state.last_suggested_at` 記上一次提醒是哪一天，
 * 兩週週期**從「最早一筆尚未歸入的NG」那筆報工日期起算**（使用者拍板），之後每次提醒都以上一次
 * 提醒日期為準再加兩週，避免使用者選「暫不開立」之後每天存檔都被打斷。
 *
 * @return array|null 該顯示提醒時回傳 ['qty'=>,'period_from'=>,'period_to'=>]（並把這次當作已提醒，
 *   寫回 last_suggested_at＝$today）；還沒到兩週或沒有累積NG時回傳 null（不顯示）。
 */
function qab_pm_suggest_check(PDO $db, int $bomIngFid, string $today = ''): ?array
{
    qab_ensure_schema($db);
    $today = $today !== '' ? $today : date('Y-m-d');

    $uncovered = qab_pm_uncovered_reports($db, $bomIngFid);
    if (!$uncovered) {
        // 沒有累積中的NG了（可能剛被開單清空），計時器一併清掉，下次重新起算
        $db->prepare("DELETE FROM qab_pm_suggest_state WHERE bom_ing_fid=?")->execute([$bomIngFid]);
        return null;
    }
    $periodFrom = (string)$uncovered[0]['report_date'];
    $periodTo   = (string)end($uncovered)['report_date'];
    $totalNg = 0; foreach ($uncovered as $r) $totalNg += (int)$r['ng_qty'];

    $st = $db->prepare("SELECT last_suggested_at FROM qab_pm_suggest_state WHERE bom_ing_fid=?");
    $st->execute([$bomIngFid]);
    $lastAt = $st->fetchColumn();
    $baseDate = $lastAt !== false && $lastAt !== null ? (string)$lastAt : $periodFrom;
    $eligible = date('Y-m-d', strtotime($baseDate . ' +14 days'));
    if ($today < $eligible) return null; // 還沒到下一次提醒的時間

    $db->prepare("INSERT INTO qab_pm_suggest_state (bom_ing_fid, last_suggested_at) VALUES (?,?)
                  ON DUPLICATE KEY UPDATE last_suggested_at=VALUES(last_suggested_at)")
       ->execute([$bomIngFid, $today]);
    return ['qty' => $totalNg, 'period_from' => $periodFrom, 'period_to' => $periodTo];
}

/** 清單的年度下拉：只列「真的有資料」的年度（使用者要求，免得列出一堆空年度） */
function qab_years(PDO $db): array
{
    $sql = "SELECT DISTINCT YEAR(COALESCE(fill_date,occurrence_date,DATE(created_at))) y
            FROM qa_abnormal_order WHERE deleted_at IS NULL ORDER BY y DESC";
    $ys = [];
    foreach ($db->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $y) if ((int)$y > 0) $ys[] = (int)$y;
    return $ys;
}

/* ─────────────────────────────────────────────────────────────
   製令（可綁多張）、製令內的製程與廠商
   ───────────────────────────────────────────────────────────── */

/** 這張異常單綁了哪幾張製令（主製令排最前） */
function qab_boms(PDO $db, int $orderId): array
{
    $st = $db->prepare("SELECT b.bom_no, b.is_main, b.part_no, bm.Client_Name, bm.sqty, bm.processing_state
                        FROM qa_abnormal_bom b
                        LEFT JOIN bom bm ON bm.bom = b.bom_no
                        WHERE b.order_id=? ORDER BY b.is_main DESC, b.sort_order, b.id");
    $st->execute([$orderId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) $r['is_main'] = (int)$r['is_main'];
    return $rows;
}

/**
 * 建議可以綁的製令：同料號的，**外加組合件底下子件的**（使用者回報：退貨單退的是組合件料號，
 * 底下好幾張製令，只比同料號一張都找不到）。子件關係走既有的 `d_setting_bom`（parent→child）。
 *
 * @return array [['bom','d_id','Client_Name','sqty','processing_state','rel'=>'self|child|kw','rel_note'], ...]
 */
function qab_bom_candidates(PDO $db, ?int $partDId, ?string $partNo, string $kw = '', int $limit = 60): array
{
    $ids = [];  $texts = [];  $relOfId = [];  $relOfText = [];
    $partNo = trim((string)$partNo);
    if ($partDId > 0) { $ids[$partDId] = 1; $relOfId[$partDId] = ['self', '']; }
    if ($partNo !== '') { $texts[$partNo] = 1; $relOfText[$partNo] = ['self', '']; }

    if ($partDId > 0) {   // 組合件 → 子件（可能有好幾個子件，各自有自己的製令）
        $st = $db->prepare("SELECT c.d_id, c.D_Setting_Id FROM d_setting_bom sb
                            JOIN d_setting c ON c.d_id = sb.child_d_id
                            WHERE sb.parent_d_id=?");
        $st->execute([$partDId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cid = (int)$c['d_id'];  $ctx = trim((string)$c['D_Setting_Id']);
            if (!isset($ids[$cid]))            { $ids[$cid] = 1;   $relOfId[$cid] = ['child', $ctx]; }
            if ($ctx !== '' && !isset($texts[$ctx])) { $texts[$ctx] = 1; $relOfText[$ctx] = ['child', $ctx]; }
        }
    }

    $w = []; $p = [];
    if ($ids)   { $w[] = "b.d_setting_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")";   foreach (array_keys($ids) as $v) $p[] = $v; }
    if ($texts) { $w[] = "b.d_id IN ("         . implode(',', array_fill(0, count($texts), '?')) . ")"; foreach (array_keys($texts) as $v) $p[] = $v; }
    $kw = trim($kw);
    if ($kw !== '') { $w[] = "(b.bom LIKE ? OR b.d_id LIKE ? OR b.Client_Name LIKE ?)"; array_push($p, "%$kw%", "%$kw%", "%$kw%"); }
    if (!$w) return [];

    $sql = "SELECT b.bom, b.d_id, b.d_setting_id, b.Client_Name, b.sqty, b.processing_state
            FROM bom b WHERE (" . implode(' OR ', $w) . ") ORDER BY b.Created_At DESC, b.bom DESC LIMIT " . (int)$limit;
    $st = $db->prepare($sql);
    $st->execute($p);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rel = 'kw'; $note = '';
        $dsid = (int)$r['d_setting_id'];
        if ($dsid && isset($relOfId[$dsid]))            [$rel, $note] = $relOfId[$dsid];
        elseif (isset($relOfText[trim((string)$r['d_id'])])) [$rel, $note] = $relOfText[trim((string)$r['d_id'])];
        $r['rel'] = $rel;
        $r['rel_note'] = $rel === 'child' ? '組合件子件' : ($rel === 'self' ? '同料號' : '關鍵字');
        $out[] = $r;
    }
    // 同料號的排前面、子件次之、關鍵字最後
    usort($out, function ($a, $b) {
        $o = ['self' => 0, 'child' => 1, 'kw' => 2];
        return [$o[$a['rel']], $a['bom']] <=> [$o[$b['rel']], $b['bom']];
    });
    return $out;
}

/**
 * 這幾張製令裡有哪些製程（責任單位的製程下拉要從這裡挑），順便把**該製程的廠商**帶出來。
 * 製程先後一律用 bom_sn（processing_sequence 多數是 NULL，拿來排序會亂跳）。
 */
/**
 * 製程站「實際加工廠商」：bom_ing.maker_id_no 只是製令建立時預設的廠商，實際發包（含補登）記在
 * bom_ing_outsource_batch，兩者常不同（B-1150703001 粗滾：bom_ing 是健發、實際發包是超正滾齒）。
 * 有未撤回的發包批次就取最後一批的廠商，沒有才回 null（呼叫端退回 bom_ing 上的廠商）。
 * @return array [bom_ing_fid => ['maker_id_no','maker_id','internal']]
 */
function qab_actual_vendor_map(PDO $db, array $fids): array
{
    $fids = array_values(array_unique(array_filter(array_map('intval', $fids))));
    if (!$fids) return [];
    $out = [];
    try {
        $in = implode(',', $fids);
        $st = $db->query("SELECT b.bom_ing_fid, b.maker_id_no, ml.maker_id, ml.internal
                          FROM bom_ing_outsource_batch b
                          LEFT JOIN maker_list ml ON ml.maker_id_no = b.maker_id_no
                          WHERE b.bom_ing_fid IN ($in) AND b.maker_id_no IS NOT NULL AND b.maker_id_no <> ''
                            AND NOT (b.send_qty > 0 AND b.withdrawn_qty >= b.send_qty)
                          ORDER BY b.bom_ing_fid, b.send_date ASC, b.batch_id ASC");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {   // 後面的蓋前面的＝最後一批
            $out[(int)$r['bom_ing_fid']] = ['maker_id_no' => (string)$r['maker_id_no'],
                                            'maker_id' => (string)($r['maker_id'] ?? ''),
                                            'internal' => (int)($r['internal'] ?? 0)];
        }
    } catch (Throwable $e) {}
    return $out;
}

function qab_bom_processes(PDO $db, array $bomNos): array
{
    $bomNos = array_values(array_filter(array_map('trim', $bomNos)));
    if (!$bomNos) return [];
    $in = implode(',', array_fill(0, count($bomNos), '?'));
    $st = $db->prepare("SELECT i.bom_ing_fid, i.bom, i.bom_sn, i.process_no, i.maker_id_no, i.processing_state,
                               pn.ProcessName, ml.maker_id AS vendor_name, ml.internal AS vendor_internal
                        FROM bom_ing i
                        LEFT JOIN process_no pn ON pn.ProcessNo = i.process_no
                        LEFT JOIN maker_list ml ON ml.maker_id_no = i.maker_id_no
                        WHERE i.bom IN ($in) AND (i.is_consumed IS NULL OR i.is_consumed=0)
                        ORDER BY i.bom, i.bom_sn");
    $st->execute($bomNos);
    $out = [];
    $rowsAll = $st->fetchAll(PDO::FETCH_ASSOC);
    $act = qab_actual_vendor_map($db, array_column($rowsAll, 'bom_ing_fid'));
    foreach ($rowsAll as $r) {
        if (isset($act[(int)$r['bom_ing_fid']])) {   // 實際發包廠商優先
            $a = $act[(int)$r['bom_ing_fid']];
            $r['maker_id_no'] = $a['maker_id_no']; $r['vendor_name'] = $a['maker_id']; $r['vendor_internal'] = $a['internal'];
        }
        $out[] = ['bom' => $r['bom'], 'bom_sn' => (int)$r['bom_sn'],
                  'process_no' => $r['process_no'] === null ? null : (int)$r['process_no'],
                  'process_name' => (string)$r['ProcessName'],
                  'vendor_id' => $r['maker_id_no'] === null || $r['maker_id_no'] === '' ? null : (string)$r['maker_id_no'],   // 廠商代號是文字（5U004、T5009），不可轉整數
                  'vendor_name' => (string)$r['vendor_name'],
                  'vendor_internal' => (int)$r['vendor_internal'],
                  'state' => (string)$r['processing_state']];
    }
    return $out;
}

/* ─────────────────────────────────────────────────────────────
   相關單位意見：各部門的預設回覆職稱
   ───────────────────────────────────────────────────────────── */

/**
 * 紙本 2-QA-01-01 的「相關單位意見」是**固定五格**（發生單位／技術／生管·採購／品保／業務），
 * 不是想印幾個部門就印幾個——所以線上勾的部門要對應到這幾格才印得出來（使用者回報：印出董事長室是錯的）。
 * org＝沒有另外設定時，用全站組織角色綁定自動對應的部門。
 */
function qab_ask_slots(): array
{
    return [
        'occur'    => ['label' => '發生單位(僅廠內需填)', 'org' => ''],
        'tech'     => ['label' => '技術',   'org' => 'rd_dept'],
        'pm'       => ['label' => '生管',   'org' => 'pm_dept'],
        'purchase' => ['label' => '採購',   'org' => 'purchase_dept'],
        'qa'       => ['label' => '品保',   'org' => 'qc_dept'],
        'sales'    => ['label' => '業務',   'org' => 'sales_dept'],
    ];
}

/** dept_id => 紙本欄位代碼；先看管理員設定，沒設定才用組織角色綁定（含下轄）自動對應 */
function qab_dept_slot_map(PDO $db): array
{
    $map = [];
    require_once __DIR__ . '/org_role_lib.php';
    foreach (qab_ask_slots() as $k => $sl) {
        if ($sl['org'] === '') continue;
        foreach (eg_org_dept_ids($db, $sl['org']) as $d) if (!isset($map[(int)$d])) $map[(int)$d] = $k;
    }
    try {
        $rows = $db->query("SELECT DISTINCT dept_id, paper_slot FROM qa_ask_dept_cfg WHERE paper_slot IS NOT NULL AND paper_slot<>''")
                   ->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) $map[(int)$r['dept_id']] = (string)$r['paper_slot'];   // 管理員設定優先
    } catch (Throwable $e) {}
    return $map;
}

/** dept_id => [['position_id','position_name'], ...]（管理員設定，勾部門時自動帶入） */
function qab_ask_cfg(PDO $db): array
{
    $rows = $db->query("SELECT c.dept_id, c.position_id, c.paper_slot, p.name AS position_name, d.name AS dept_name
                        FROM qa_ask_dept_cfg c
                        LEFT JOIN position p ON p.id=c.position_id
                        LEFT JOIN department d ON d.id=c.dept_id
                        ORDER BY d.sort_order, c.dept_id, c.sort_order, p.sort_order")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $out[(int)$r['dept_id']][] = ['position_id' => (int)$r['position_id'],
                                      'position_name' => (string)$r['position_name'],
                                      'paper_slot' => (string)$r['paper_slot'],
                                      'dept_name' => (string)$r['dept_name']];
    }
    return $out;
}

/* ─────────────────────────────────────────────────────────────
   代碼表
   ───────────────────────────────────────────────────────────── */
/** 全部分類（含停用）：cat_id => [cat_id,parent_id,lv,name,sort_order,is_active,path] */
function qab_cause_map(PDO $db): array
{
    $rows = $db->query("SELECT cat_id,parent_id,lv,name,sort_order,is_active FROM qa_cause_cat")->fetchAll(PDO::FETCH_ASSOC);
    $map = [];
    foreach ($rows as $r) {
        $r['cat_id'] = (int)$r['cat_id'];
        $r['parent_id'] = $r['parent_id'] === null ? null : (int)$r['parent_id'];
        $r['lv'] = (int)$r['lv'];
        $r['is_active'] = (int)$r['is_active'];
        $map[$r['cat_id']] = $r;
    }
    foreach ($map as $id => $r) $map[$id]['path'] = qab_cause_path($map, $id);
    return $map;
}

/** 由 map 組出「人 → 方法 → 程式」的完整路徑字串 */
function qab_cause_path(array $map, int $catId): string
{
    $names = [];
    $cur = $catId;
    $guard = 0;
    while (isset($map[$cur]) && $guard++ < 10) {
        array_unshift($names, $map[$cur]['name']);
        $cur = $map[$cur]['parent_id'];
        if ($cur === null) break;
    }
    return implode(' → ', $names);
}

/** 樹狀（給設定頁與勾選介面用） */
function qab_cause_tree(PDO $db, bool $activeOnly = true): array
{
    $map = qab_cause_map($db);
    $byParent = [];
    foreach ($map as $r) {
        if ($activeOnly && !$r['is_active']) continue;
        $byParent[$r['parent_id'] === null ? 0 : $r['parent_id']][] = $r;
    }
    foreach ($byParent as &$list) {
        usort($list, function ($a, $b) {
            if ($a['sort_order'] === $b['sort_order']) return strcmp($a['name'], $b['name']);
            return $a['sort_order'] <=> $b['sort_order'];
        });
    }
    unset($list);
    $build = function ($pid) use (&$build, $byParent) {
        $out = [];
        foreach ($byParent[$pid] ?? [] as $n) {
            $n['children'] = $build($n['cat_id']);
            $out[] = $n;
        }
        return $out;
    };
    return $build(0);
}

/* ═══════════════════════════════════════════════════════════════════════════
   異常原因分類：使用中偵測與移轉（**全站唯一實作**）
   ---------------------------------------------------------------------------
   2026-09-23 使用者要求：設定頁改成逐層挑選之後，「修改／刪除都要偵測是否有已選定
   此項之異常單、矯正單」，刪除時還要能「詢問是否轉到別的選項，設定完直接自動全部移轉」。

   這份代碼表同時被三個地方選用，偵測與移轉一定要在同一支函式裡做完：
     ① qa_abnormal_cause      品質異常處理單（可複選）
     ② car_order_cause        異常矯正處理單（可複選，2026-09-23 之前是單選）
     ③ car_order.cause_cat_id 矯正單的「主要分類」快取欄位（舊資料可能只有這一欄）
   少算任何一個，畫面就會說「沒有人在用」，然後把別張單的分類刪成空白。

   刻意不 require car_lib.php：那支會反過來 require 本檔，而且這裡只要對兩張表下最
   單純的 SQL；矯正單模組還沒建過表時（乾淨安裝）一律當成 0 筆，不可以讓異常單的
   設定頁因此整個開不起來。
   ═══════════════════════════════════════════════════════════════════════════ */

/** 這張表在不在（矯正單模組可能還沒初始化過）；一個 request 只查一次 */
function qab_tbl_exists(PDO $db, string $tbl): bool
{
    static $cache = [];
    if (isset($cache[$tbl])) return $cache[$tbl];
    try {
        $st = $db->prepare("SHOW TABLES LIKE ?");
        $st->execute([$tbl]);
        return $cache[$tbl] = (bool)$st->fetchColumn();
    } catch (Throwable $e) { return $cache[$tbl] = false; }
}

/** 這個分類自己＋底下所有子孫的 cat_id（偵測與移轉都要含子孫，不然數字會少算） */
function qab_cause_subtree_ids(PDO $db, int $catId): array
{
    $map = qab_cause_map($db);
    $out = [];
    $walk = function ($id) use (&$walk, $map, &$out) {
        $out[] = (int)$id;
        foreach ($map as $r) if ((int)$r['parent_id'] === (int)$id) $walk((int)$r['cat_id']);
    };
    if (isset($map[$catId])) $walk($catId); else $out[] = $catId;
    return array_values(array_unique($out));
}

/**
 * 這個分類被哪些單據選用了（$withSub=true 連子孫一起算）。
 * 回傳 ['ab'=>['cnt'=>n,'docs'=>[單號…]], 'car'=>[...], 'total'=>n, 'ids'=>[算進去的cat_id]]
 * docs 最多列 20 筆（只是給人確認「是哪幾張」，不是報表）。
 */
function qab_cause_usage(PDO $db, int $catId, bool $withSub = true): array
{
    $ids = $withSub ? qab_cause_subtree_ids($db, $catId) : [$catId];
    $in  = implode(',', array_fill(0, count($ids), '?'));
    $out = ['ab' => ['cnt' => 0, 'docs' => []], 'car' => ['cnt' => 0, 'docs' => []], 'total' => 0, 'ids' => $ids];

    try {
        $st = $db->prepare("SELECT o.abnormal_order_no AS no
                              FROM qa_abnormal_cause c
                              JOIN qa_abnormal_order o ON o.id = c.order_id
                             WHERE c.cat_id IN ($in)
                             GROUP BY o.id ORDER BY o.id DESC");
        $st->execute($ids);
        $rows = array_values(array_filter($st->fetchAll(PDO::FETCH_COLUMN)));
        $out['ab'] = ['cnt' => count($rows), 'docs' => array_slice($rows, 0, 20)];
    } catch (Throwable $e) {}

    if (qab_tbl_exists($db, 'car_order')) {
        try {
            /* 矯正單兩個來源要一起看：新的多選子表，以及舊資料只寫了主要分類快取欄位的。
               UNION 之後再取單號，同一張單不會被算成兩筆。 */
            $sub = "SELECT id FROM car_order WHERE cause_cat_id IN ($in)";
            $par = $ids;
            if (qab_tbl_exists($db, 'car_order_cause')) {
                $sub .= " UNION SELECT car_id FROM car_order_cause WHERE cat_id IN ($in)";
                $par = array_merge($ids, $ids);
            }
            $st = $db->prepare("SELECT c.car_no FROM car_order c WHERE c.id IN ($sub) ORDER BY c.id DESC");
            $st->execute($par);
            $rows = array_values(array_filter($st->fetchAll(PDO::FETCH_COLUMN)));
            $out['car'] = ['cnt' => count($rows), 'docs' => array_slice($rows, 0, 20)];
        } catch (Throwable $e) {}
    }

    $out['total'] = $out['ab']['cnt'] + $out['car']['cnt'];
    return $out;
}

/**
 * 把「選用 $fromIds 這幾個分類」的單據全部改成選用 $toId。
 * **呼叫端要自己包 transaction**（刪除分類時「移轉＋刪除」要一起成立或一起不成立）。
 *
 * 異常單那張是 UNIQUE(order_id,cat_id) 的複選表，直接 UPDATE 會在「同一張單原本就
 * 同時選了來源與目標」時撞鍵（1062）——所以一律先插目標再刪來源，不用 UPDATE。
 */
function qab_cause_transfer(PDO $db, array $fromIds, int $toId): array
{
    $fromIds = array_values(array_unique(array_map('intval', $fromIds)));
    $fromIds = array_values(array_filter($fromIds, function ($v) use ($toId) { return $v > 0 && $v !== $toId; }));
    $res = ['ab' => 0, 'car' => 0, 'car_cache' => 0];
    if (!$fromIds || $toId <= 0) return $res;
    $in = implode(',', array_fill(0, count($fromIds), '?'));

    // ① 異常單（複選表）
    $st = $db->prepare("INSERT IGNORE INTO qa_abnormal_cause (order_id, cat_id)
                        SELECT DISTINCT order_id, ? FROM qa_abnormal_cause WHERE cat_id IN ($in)");
    $st->execute(array_merge([$toId], $fromIds));
    $st = $db->prepare("DELETE FROM qa_abnormal_cause WHERE cat_id IN ($in)");
    $st->execute($fromIds);
    $res['ab'] = $st->rowCount();

    // ② 矯正單（複選子表，可能還沒建）
    if (qab_tbl_exists($db, 'car_order_cause')) {
        $st = $db->prepare("INSERT IGNORE INTO car_order_cause (car_id, cat_id)
                            SELECT DISTINCT car_id, ? FROM car_order_cause WHERE cat_id IN ($in)");
        $st->execute(array_merge([$toId], $fromIds));
        $st = $db->prepare("DELETE FROM car_order_cause WHERE cat_id IN ($in)");
        $st->execute($fromIds);
        $res['car'] = $st->rowCount();
    }

    // ③ 矯正單的主要分類快取欄位（舊資料只有這一欄，不改的話畫面照樣印著被刪掉的分類）
    if (qab_tbl_exists($db, 'car_order')) {
        $st = $db->prepare("UPDATE car_order SET cause_cat_id=? WHERE cause_cat_id IN ($in)");
        $st->execute(array_merge([$toId], $fromIds));
        $res['car_cache'] = $st->rowCount();
    }
    return $res;
}

/** 處置方式／總經理裁示 選項 */
function qab_options(PDO $db, string $kind, bool $activeOnly = true): array
{
    $sql = "SELECT opt_id,kind,name,is_scrap,is_escalate,need_capa,sort_order,is_active FROM qa_option WHERE kind=?";
    if ($activeOnly) $sql .= " AND is_active=1";
    $sql .= " ORDER BY sort_order, opt_id";
    $st = $db->prepare($sql);
    $st->execute([$kind]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['opt_id'] = (int)$r['opt_id'];
        foreach (['is_scrap', 'is_escalate', 'need_capa', 'sort_order', 'is_active'] as $k) $r[$k] = (int)$r[$k];
    }
    return $rows;
}

/** opt_id => 該列（兩種 kind 一起） */
function qab_option_map(PDO $db): array
{
    $rows = $db->query("SELECT opt_id,kind,name,is_scrap,is_escalate,need_capa,is_active,is_rework FROM qa_option")->fetchAll(PDO::FETCH_ASSOC);
    $map = [];
    foreach ($rows as $r) {
        $r['opt_id'] = (int)$r['opt_id'];
        foreach (['is_scrap', 'is_escalate', 'need_capa', 'is_active'] as $k) $r[$k] = (int)$r[$k];
        $map[$r['opt_id']] = $r;
    }
    return $map;
}

/* ─────────────────────────────────────────────────────────────
   決策者設定
   ───────────────────────────────────────────────────────────── */
function qab_decider_cfgs(PDO $db, string $kind = '', bool $activeOnly = true): array
{
    $sql = "SELECT c.*, d.name AS dept_name, p.name AS position_name
            FROM qa_decider_cfg c
            LEFT JOIN department d ON d.id = c.dept_id
            LEFT JOIN position p ON p.id = c.position_id
            WHERE 1=1";
    $par = [];
    if ($kind !== '') { $sql .= " AND c.kind=?"; $par[] = $kind; }
    if ($activeOnly) $sql .= " AND c.is_active=1";
    $sql .= " ORDER BY c.kind, c.sort_order, c.cfg_id";
    $st = $db->prepare($sql);
    $st->execute($par);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['cfg_id'] = (int)$r['cfg_id'];
        $r['dept_id'] = (int)$r['dept_id'];
        $r['position_id'] = $r['position_id'] === null ? null : (int)$r['position_id'];
        $r['include_sub'] = (int)$r['include_sub'];
        $r['is_active'] = (int)$r['is_active'];
        /* 顯示名稱**一律即時由「部門＋職稱」組出來**，不存一份文字（鐵律4）：
           存下來的那份會在部門或職稱改名之後繼續顯示舊名稱，而且完全不報錯。 */
        $r['show_name'] = trim(((string)$r['dept_name']) . ' ' . ((string)($r['position_name'] ?: '不限職稱')));
    }
    return $rows;
}

/** 某一筆決策者設定實際涵蓋哪些在職人員（部門＋職稱；include_sub 時含下轄部門） */
function qab_decider_people(PDO $db, array $cfg): array
{
    require_once __DIR__ . '/people_lib.php';
    require_once __DIR__ . '/org_role_lib.php';
    $deptIds = $cfg['include_sub'] ? eg_dept_subtree_ids($db, (int)$cfg['dept_id']) : [(int)$cfg['dept_id']];
    $rows = eg_people_list($db, ['dept_ids' => $deptIds, 'all_posts' => true]);
    $out = [];
    foreach ($rows as $r) {
        if (!in_array((int)$r['dept_id'], $deptIds, true)) continue;
        if ($cfg['position_id'] !== null && (int)$r['position_id'] !== (int)$cfg['position_id']) continue;
        $out[] = $r;
    }
    return $out;
}

/**
 * 這張單目前設定的決策者，要顯示在「待決策」狀態旁的部門與姓名（畫面與通知共用同一份，鐵律4）。
 * ①指定了特定人（decider_user_id）：直接印他目前的部門職稱＋姓名。
 * ②只設了範圍（decider_cfg_id，任一人皆可）：把範圍內目前真的在職的人姓名都列出來——
 *   只印「部門／職稱」看不出實際是誰要處理，範圍內一個人都沒有時才退回純文字並註明。
 * ③兩個都沒設：回傳 null（畫面不加註、通知也不會發，那是還沒指定決策者的正常狀態）。
 */
function qab_decider_display(PDO $db, array $o): ?array
{
    $uid = (int)($o['decider_user_id'] ?? 0);
    if ($uid > 0) {
        $st = $db->prepare("SELECT user_cname FROM `user` WHERE id=?");
        $st->execute([$uid]);
        $name = trim((string)$st->fetchColumn());
        if ($name === '') return null;
        $pi = qab_person_asof($db, $uid, date('Y-m-d'));
        $dept = trim($pi['dept'] . ($pi['position'] !== '' ? ' ' . $pi['position'] : ''));
        return ['dept' => $dept, 'names' => [$name], 'label' => trim($dept . ' ' . $name)];
    }
    $cfgId = (int)($o['decider_cfg_id'] ?? 0);
    if ($cfgId <= 0) return null;
    $cfg = null;
    foreach (qab_decider_cfgs($db, 'decider', false) as $c) {
        if ((int)$c['cfg_id'] === $cfgId) { $cfg = $c; break; }
    }
    if (!$cfg) return null;
    $names = [];
    foreach (qab_decider_people($db, $cfg) as $p) {
        $n = trim((string)($p['user_cname'] ?? ''));
        if ($n !== '') $names[] = $n;
    }
    $dept = (string)$cfg['dept_name'];
    $label = $names ? ($dept . '　' . implode('、', $names)) : ((string)$cfg['show_name'] . '（目前查無在職人員）');
    return ['dept' => $dept, 'names' => $names, 'label' => $label];
}

/**
 * 通知這張單目前設定的決策者：可以送出決策了——2026-09-24 使用者回報：自動開立單品管確認完成
 * 送決策後，設定的決策主管完全沒收到通知，只能靠自己回來翻清單才會發現。一律走 `qa_notify.php`
 * 既有的 `eg_qa_insert_event()`（唯一通知入口，鐵律4），沒有指定決策者、或範圍內查無在職人員時
 * 安靜不發，不是錯誤——那種情況本來就要靠人工回來補指定決策者。
 */
function qab_notify_decider(PDO $db, int $orderId, array $o): void
{
    $dd = qab_decider_display($db, $o);
    if (!$dd || !$dd['names']) return;
    $uid = (int)($o['decider_user_id'] ?? 0);
    $targetIds = [];
    if ($uid > 0) {
        $targetIds = [$uid];
    } else {
        $cfgId = (int)($o['decider_cfg_id'] ?? 0);
        foreach (qab_decider_cfgs($db, 'decider', false) as $c) {
            if ((int)$c['cfg_id'] === $cfgId) {
                foreach (qab_decider_people($db, $c) as $p) $targetIds[] = (int)$p['id'];
                break;
            }
        }
    }
    $targetIds = array_values(array_unique(array_filter($targetIds)));
    if (!$targetIds) return;
    require_once __DIR__ . '/qa_notify.php';
    $no = (string)($o['abnormal_order_no'] ?? '');
    $title = '品質異常單待決策：' . $no;
    $content = ($o['client_name'] ? '客戶 ' . $o['client_name'] . '，' : '')
             . ($o['part_no'] ? '料號 ' . $o['part_no'] . '，' : '')
             . '異常單 ' . $no . ' 已可送出處置方式決策，請前往確認並填寫。';
    $targets = array_map(function ($id) { return ['type' => 'user', 'id' => $id, 'mode' => 'read']; }, $targetIds);
    eg_qa_insert_event($db, $orderId, $title, $content, $targets, null, 0, [
        'ref_type' => 'QA_DECIDE',
        'url' => '/EGsystem/views/QA/qa_abnormal_form.php?id=' . $orderId,
    ]);
}

/** 這個人是否落在某一類決策者範圍內（decider / top） */
function qab_user_in_decider(PDO $db, int $uid, string $kind): bool
{
    if ($uid <= 0) return false;
    foreach (qab_decider_cfgs($db, $kind) as $cfg) {
        foreach (qab_decider_people($db, $cfg) as $p) if ((int)$p['id'] === $uid) return true;
    }
    return false;
}

/**
 * 自動開立異常單時，決策者要自動設成「品管主管」——找出 `qa_decider_cfg`（kind=decider）裡
 * 部門落在 org_role_lib 的 $deptKey（例如 'qc_dept'）底下的那一列，直接沿用管理員已經設定好的
 * 範圍（不自己另外解析出一個特定人選）：換人由品管課的職務調動自然反映，不必回來改這裡。
 * 找不到符合的設定時回傳 null（自動開單就不預設決策者，維持「未指定」讓人工去補）。
 */
function qab_decider_cfg_id_for_dept(PDO $db, string $deptKey): ?int
{
    require_once __DIR__ . '/org_role_lib.php';
    $deptIds = array_map('intval', eg_org_dept_ids($db, $deptKey));
    if (!$deptIds) return null;
    foreach (qab_decider_cfgs($db, 'decider') as $cfg) {
        if (in_array((int)$cfg['dept_id'], $deptIds, true)) return (int)$cfg['cfg_id'];
    }
    return null;
}

/**
 * 管理員設定：自動開立異常單要通知哪幾位品管部門人員確認說明——2026-09-24 使用者交辦。
 * 全站共用一份（不是逐單各自設定），候選池＝目前在職的品管部門人員（org_role_lib 的 'qc_dept'）。
 * 唯一維護入口，設定頁與自動開單通知都讀這一份，不要另存一套名單（鐵律4）。
 */
function qab_auto_qc_notify_candidates(PDO $db): array
{
    require_once __DIR__ . '/org_role_lib.php';
    require_once __DIR__ . '/people_lib.php';
    $deptIds = array_map('intval', eg_org_dept_ids($db, 'qc_dept'));
    if (!$deptIds) return [];
    return eg_people_list($db, ['dept_ids' => $deptIds, 'all_posts' => true]);
}

/** 目前設定的通知名單（含姓名/部門/職稱，供設定頁與通知內容顯示） */
function qab_auto_qc_notify_list(PDO $db): array
{
    $st = $db->query("SELECT c.user_id, u.user_cname, u.state
                       FROM qab_auto_qc_notify_cfg c LEFT JOIN `user` u ON u.id=c.user_id
                       ORDER BY c.sort_order, c.id");
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        if ((int)($r['state'] ?? 0) !== 1) continue; // 已離職者不再通知，但設定列本身保留給管理員自己清
        $out[] = ['id' => (int)$r['user_id'], 'name' => (string)$r['user_cname']];
    }
    return $out;
}

/** 這個人是否在管理員設定的「自動開立異常單通知名單」內 */
function qab_in_auto_qc_notify(PDO $db, int $uid): bool
{
    if ($uid <= 0) return false;
    foreach (qab_auto_qc_notify_list($db) as $p) if ((int)$p['id'] === $uid) return true;
    return false;
}

/**
 * 「自動開立異常單的異常原因」額外可填對象（2026-12-23，只放行、不收回任何既有權限）。
 * 管理員在設定→品管通知名單分頁勾選人員，或把 RBAC 角色 qab_cause_edit 指派給人，
 * 這些人可對「未結案的自動開立單」選／改異常原因分類。判定唯一入口，API 與畫面共用。
 */
function qab_cause_extra_users(PDO $db): array
{
    return array_values(array_unique(array_map('intval', (array)qab_setting_get($db, 'cause_edit_users', []))));
}
function qab_can_edit_cause_extra(PDO $db, array $perms, array $order): bool
{
    if (empty($order['auto_opened']) || !empty($order['is_closed'])) return false;
    $uid = (int)($perms['uid'] ?? 0);
    if ($uid <= 0) return false;
    if (in_array($uid, qab_cause_extra_users($db), true)) return true;
    return in_array('qab_cause_edit', qab_user_role_codes($db, $uid), true);
}

/** 管理員儲存通知名單（整批覆蓋，人員必須是目前的品管部門在職成員） */
function qab_auto_qc_notify_save(PDO $db, array $userIds): array
{
    $valid = [];
    foreach (qab_auto_qc_notify_candidates($db) as $p) $valid[(int)$p['id']] = 1;
    $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), function ($v) use ($valid) {
        return $v > 0 && isset($valid[$v]);
    })));
    $db->beginTransaction();
    try {
        $db->exec("DELETE FROM qab_auto_qc_notify_cfg");
        if ($userIds) {
            $ins = $db->prepare("INSERT INTO qab_auto_qc_notify_cfg (user_id, sort_order) VALUES (?,?)");
            foreach ($userIds as $i => $uid) $ins->execute([$uid, $i]);
        }
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    return qab_auto_qc_notify_list($db);
}

/* ─────────────────────────────────────────────────────────────
   雙層快速決策設定（2026-10-29 使用者交辦；先只做設定與資料層，決策流程另期實作）
   整份存 system_parameters（qab_setting_*，鍵 quick_cfg），不新增資料表：
     enabled        0/1  總開關「品管檢驗NG儲存後自動開立異常單」（預設 0，使用者設定完才開）
     l1_users       [uid…] 第一層裁決者（只能是品管部門在職人員，沿用 qab_auto_qc_notify_candidates）
     l1_ptypes      [process_type_id…] 第二層開放讓第一層直接決策的製程大類（沒列＝第二層先收到通知）
     actions        [{key,name,is_scrap,active,notify_depts[],notify_users[]}] 第一層可裁決項目
     escalate_*     轉呈決策固定交給第二層（qa_decider_cfg 的決策者），不在 actions 內
   第二層決策者不另設名單（讀 qa_decider_cfg）；第二層的代理＝品管檢驗表 2.0「異常單處置決策設定」的次要決策者。
   ───────────────────────────────────────────────────────────── */
function qab_quick_default_actions(): array
{
    return [
        ['key' => 'accept', 'name' => '特採', 'is_scrap' => 0, 'active' => 1, 'notify_depts' => [], 'notify_users' => []],
        ['key' => 'scrap',  'name' => '報廢', 'is_scrap' => 1, 'active' => 1, 'notify_depts' => [], 'notify_users' => []],
        ['key' => 'rework', 'name' => '重工', 'is_scrap' => 0, 'active' => 1, 'notify_depts' => [], 'notify_users' => []],
    ];
}

/** 正規化後的快速決策設定（缺欄位補預設；舊資料／空設定一律安全） */
function qab_quick_cfg(PDO $db): array
{
    $raw = qab_setting_get($db, 'quick_cfg', []);
    if (!is_array($raw)) $raw = [];
    $ints = function ($a) { return array_values(array_unique(array_filter(array_map('intval', (array)$a), function ($v) { return $v > 0; }))); };
    $acts = [];
    foreach ((array)($raw['actions'] ?? qab_quick_default_actions()) as $a) {
        if (!is_array($a)) continue;
        $name = trim((string)($a['name'] ?? ''));
        if ($name === '') continue;
        $acts[] = [
            'key'          => preg_match('/^[a-z0-9_]{1,20}$/', (string)($a['key'] ?? '')) ? (string)$a['key'] : 'k' . substr(md5($name), 0, 8),
            'name'         => mb_substr($name, 0, 20),
            'is_scrap'     => !empty($a['is_scrap']) ? 1 : 0,
            'active'       => array_key_exists('active', $a) ? (!empty($a['active']) ? 1 : 0) : 1,
            'notify_depts' => $ints($a['notify_depts'] ?? []),
            'notify_users' => $ints($a['notify_users'] ?? []),
        ];
    }
    if (!$acts && !array_key_exists('actions', $raw)) $acts = qab_quick_default_actions();
    return [
        'enabled'   => !empty($raw['enabled']) ? 1 : 0,
        'l1_users'  => $ints($raw['l1_users'] ?? []),
        'l2_user'   => (int)($raw['l2_user'] ?? 0),
        'l1_ptypes' => $ints($raw['l1_ptypes'] ?? []),
        // 2026-10-30：第二層決策後是否也通知第一層裁決者（預設開）
        'l2_notify_l1' => array_key_exists('l2_notify_l1', $raw) ? (!empty($raw['l2_notify_l1']) ? 1 : 0) : 1,
        'actions'   => $acts,
    ];
}

/** 儲存設定；驗證不過丟 Exception（前端已即時擋一次，這裡是同規則的最後一道，鐵律8） */
function qab_quick_cfg_save(PDO $db, array $in): array
{
    $cur = qab_quick_cfg($db);
    $cand = [];
    foreach (qab_auto_qc_notify_candidates($db) as $p) $cand[(int)$p['id']] = 1;
    $l1 = [];
    foreach ((array)($in['l1_users'] ?? $cur['l1_users']) as $u) {
        $u = (int)$u;
        if ($u <= 0) continue;
        if (!isset($cand[$u])) throw new Exception('第一層裁決者只能從「品管部門」的在職人員挑選');
        $l1[$u] = $u;
    }
    // 第二層決策者：只能從「決策者」分頁已設定範圍內的在職人員挑一位，且不可同時是第一層
    $l2 = (int)($in['l2_user'] ?? $cur['l2_user']);
    if ($l2 > 0) {
        $okL2 = false;
        foreach (qab_quick_l2_people($db) as $p) if ((int)$p['id'] === $l2) { $okL2 = true; break; }
        if (!$okL2) throw new Exception('第二層決策者只能從「決策者」分頁已設定的人員中挑選');
        if (isset($l1[$l2])) throw new Exception('同一個人不能同時是第一層與第二層');
    } else { $l2 = 0; }
    $okDept = array_flip(array_map('intval', $db->query("SELECT id FROM department")->fetchAll(PDO::FETCH_COLUMN)));
    $okUser = array_flip(array_map('intval', $db->query("SELECT id FROM `user` WHERE state=1")->fetchAll(PDO::FETCH_COLUMN)));
    $okPt   = array_flip(array_map('intval', $db->query("SELECT process_type_id FROM process_type")->fetchAll(PDO::FETCH_COLUMN)));
    $pt = [];
    foreach ((array)($in['l1_ptypes'] ?? $cur['l1_ptypes']) as $v) { $v = (int)$v; if (isset($okPt[$v])) $pt[$v] = $v; }
    $acts = [];
    $names = [];
    foreach ((array)($in['actions'] ?? $cur['actions']) as $i => $a) {
        $name = trim((string)($a['name'] ?? ''));
        if ($name === '') throw new Exception('第 ' . ($i + 1) . ' 列的裁決項目名稱不可空白');
        if (mb_strlen($name) > 20) throw new Exception('裁決項目名稱最多 20 字：' . $name);
        if (isset($names[$name])) throw new Exception('裁決項目名稱重複：' . $name);
        $names[$name] = 1;
        $nd = []; foreach ((array)($a['notify_depts'] ?? []) as $d) { $d = (int)$d; if (isset($okDept[$d])) $nd[$d] = $d; }
        $nu = []; foreach ((array)($a['notify_users'] ?? []) as $u) { $u = (int)$u; if (isset($okUser[$u])) $nu[$u] = $u; }
        $acts[] = [
            'key'          => preg_match('/^[a-z0-9_]{1,20}$/', (string)($a['key'] ?? '')) ? (string)$a['key'] : 'k' . substr(md5($name . microtime(true)), 0, 8),
            'name'         => $name,
            'is_scrap'     => !empty($a['is_scrap']) ? 1 : 0,
            'active'       => !empty($a['active']) ? 1 : 0,
            'notify_depts' => array_values($nd),
            'notify_users' => array_values($nu),
        ];
    }
    $enabled = array_key_exists('enabled', $in) ? (!empty($in['enabled']) ? 1 : 0) : $cur['enabled'];
    if ($enabled) {
        if (!$l1) throw new Exception('尚未設定第一層裁決者，不能開啟「NG儲存後自動開立」');
        if ($l2 <= 0) throw new Exception('尚未選定第二層決策者，不能開啟「NG儲存後自動開立」');
        if (!array_filter($acts, function ($a) { return $a['active']; })) throw new Exception('至少要有一個啟用的裁決項目才能開啟自動開立');
    }
    $l2n = array_key_exists('l2_notify_l1', $in) ? (!empty($in['l2_notify_l1']) ? 1 : 0) : $cur['l2_notify_l1'];
    $new = ['enabled' => $enabled, 'l1_users' => array_values($l1), 'l2_user' => $l2, 'l1_ptypes' => array_values($pt), 'l2_notify_l1' => $l2n, 'actions' => $acts];
    qab_setting_set($db, 'quick_cfg', $new);
    return qab_quick_cfg($db);
}

/* ─────────────────────────────────────────────────────────────
   雙層快速決策：裁決流程（2026-10-29 第 3 期）
   - 第一層（品管部門裁決者）：特採／重工／報廢／轉呈決策；第二層＝決策者分頁選定的一位。
   - 開放的製程大類：第一層可直接決策；沒開放的，第二層先收到通知，可自己決策或「轉回第一層」。
   - 第二層請假／整天外出 → 品管檢驗 2.0「異常單處置決策設定」的次要決策者代理。
   - 同一張單同一個人不可以簽兩層（第一層動過手就不能再當第二層）。
   - 決策寫入一律走 qab_save_decision(disp)（與既有流程同一條路，報廢單號／扣款／結案全部沿用）；
     不在「決策者」範圍內的人（第一層）簽，disp_by_deputy=1，列印圖章右下角加「代」。
   ───────────────────────────────────────────────────────────── */
function qab_quick_ptype(PDO $db, array $o): int
{
    $pn = (int)($o['resp_process_no'] ?? 0);
    if ($pn <= 0) return 0;
    $st = $db->prepare("SELECT process_type_id FROM process_no WHERE ProcessNo=?");
    $st->execute([$pn]);
    return (int)$st->fetchColumn();
}

/** 今天整天請假或整天公出在外（沿用會議通知單同一套判定，半天不算不在） */
function qab_quick_absent(PDO $db, int $uid): bool
{
    try {
        require_once __DIR__ . '/people_lib.php';
        require_once __DIR__ . '/meeting_lib.php';
        return meeting_notice_absent_reason($db, $uid, date('Y-m-d')) !== '';
    } catch (Throwable $e) { return false; }   // 查不到就當有在，寧可讓人能簽也不要卡死
}

/** 第二層目前可簽的人：本人在就是本人；不在改次要決策者（當天有在的）；全部不在就全部列入以便通知 */
function qab_quick_l2_pool(PDO $db): array
{
    $c = qab_quick_cfg($db);
    $l2 = (int)$c['l2_user'];
    if ($l2 > 0 && !qab_quick_absent($db, $l2)) return ['ids' => [$l2], 'deputy' => false, 'none_present' => false];
    require_once __DIR__ . '/qa_notify.php';
    $sec = array_values(array_diff(array_map('intval', (array)(eg_qa_decision_setting($db)['secondary'] ?? [])), [$l2]));
    $present = array_values(array_filter($sec, function ($u) use ($db) { return !qab_quick_absent($db, $u); }));
    if ($present) return ['ids' => $present, 'deputy' => true, 'none_present' => false];
    return ['ids' => array_values(array_filter(array_merge([$l2], $sec))), 'deputy' => true, 'none_present' => true];
}

function qab_quick_names(PDO $db, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return [];
    $in = implode(',', $ids);
    $m = [];
    foreach ($db->query("SELECT id, user_cname FROM `user` WHERE id IN ($in)")->fetchAll(PDO::FETCH_ASSOC) as $r) $m[(int)$r['id']] = (string)$r['user_cname'];
    return $m;
}

/**
 * 已經做過處置決策（勾了處置方式或轉呈）之後，誰還能改：只有「當初做決策的人」、這張單指定的決策者、
 * 以及這兩位的單位主管（eg_unit_supervisor），加上異常單管理員。其他同樣在可決策名單內的人不可以改別人的決策。
 * 還沒做過決策、已結案（本來就不可改）都回 true／不在此管。畫面與 API 共用（鐵律8）。
 */
function qab_can_change_decision(PDO $db, array $o, int $uid, bool $isAdmin): bool
{
    require_once __DIR__ . '/unit_supervisor_lib.php';
    if ($isAdmin) return true;
    if (empty($o['disp_ids']) && empty($o['escalate_gm'])) return true;
    $by = (int)($o['disp_decided_by'] ?? 0);
    $designated = (int)($o['decider_user_id'] ?? 0);
    if ($uid > 0 && ($uid === $by || $uid === $designated)) return true;
    foreach (array_unique(array_filter([$by, $designated])) as $d) {
        try {
            $sup = eg_unit_supervisor($db, (int)$d, null, (string)($o['fill_date'] ?? ''));
            if (!empty($sup['id']) && (int)$sup['id'] === $uid) return true;
        } catch (Throwable $e) {}
    }
    return false;
}

/**
 * 這張單「現在誰可以做處置決策」（2026-11-18 使用者回報：不是決策者的人卻能勾決策與相關單位意見）。
 * 全站 canDecide 只代表「他在某個決策者範圍內／有決策角色」，不代表輪得到這一張。規則：
 *   ‧全站超級管理員一律可以（模組管理員不算）；雙層快速決策的單另有 qab_quick_view 判定，這裡沿用全站 canDecide 不另外收斂
 *   ‧這張單沒指定決策者（人員與範圍都空）→ 沿用全站 canDecide
 *   ‧有指定：指定的人本人、指定範圍內的人、其他在決策者設定內的人可以；
 *     指定人員的「代理人」只有在指定人員當天請假時才算（本人在就由本人決策，代理人不能搶）
 */
function qab_can_decide_order(PDO $db, array $perms, array $o): bool
{
    // 全站超級管理員才例外；模組管理員（qab_admin）不因為管理身分就能替指定的決策者決策
    // （2026-11-18 使用者回報：不是決策者、決策者在上班，卻仍能決策）。補資料模式另走 canBackfill，不受這裡影響
    if (!empty($perms['isAdmin'])) return true;
    $uid = (int)($perms['uid'] ?? 0);
    if ($uid <= 0) return false;
    $des = (int)($o['decider_user_id'] ?? 0);
    $cfg = (int)($o['decider_cfg_id'] ?? 0);
    if (!empty($o['quick_mode']) || ($des <= 0 && $cfg <= 0)) return !empty($perms['canDecide']);
    if ($des === $uid) return true;
    if ($des > 0) {
        try {
            require_once __DIR__ . '/delegate_lib.php';
            $r = eg_resolve_signer($db, $des, ['flow_key' => 'qa_abnormal_decide', 'log' => false]);
            if ((int)($r['signer_id'] ?? 0) === $uid) return true;
        } catch (Throwable $e) { /* 代理模組不在就只認本人 */ }
    }
    // 雙層快速決策設定裡的第一層／第二層，本來就是被指定的決策者（一般單也算）
    try {
        $qc = qab_quick_cfg($db);
        if (in_array($uid, $qc['l1_users'], true) || $uid === (int)$qc['l2_user']) return true;
    } catch (Throwable $e) {}
    return qab_user_in_decider($db, $uid, 'decider');
}

/** 這個人能不能對這張單送出／取消「相關單位意見」徵詢：能決策的人；沒指定決策者的單，維持原本「能改填寫區的人」 */
function qab_can_ask_order(PDO $db, array $perms, array $o): bool
{
    if (qab_can_decide_order($db, $perms, $o)) return true;
    $designated = (int)($o['decider_user_id'] ?? 0) > 0 || (int)($o['decider_cfg_id'] ?? 0) > 0;
    return !$designated && qab_can_edit_form($db, $perms, $o);
}

/**
 * 撤回處置決策（2026-11-18 使用者要求）：決策做錯或情況改變時，由當初決策的人（或指定決策者、其單位主管、管理員）
 * 撤回，單子回到「待決策」重新判定。已結案、已拆分、已有最終裁示（gm）的不可撤回。
 * 後續連動：
 *   ‧報廢單號暫時保留者釋回、尚未確認的扣款自動帶入資料撤回
 *   ‧因這次決策發出、還沒有人處理的通知（報廢裁決結果／請填扣款／報廢補做待回覆／轉呈裁示）直接收回
 *   ‧業務已回覆過補做／不補的，不動他的回覆，另發通知告知「此件已退回重新決策」
 *   ‧重新通知決策者
 * @return array ['order'=>更新後單據, 'recalled'=>收回通知數, 'informed'=>已通知人數]
 */
function qab_withdraw_decision(PDO $db, int $id, int $uid): array
{
    $o = qab_order($db, $id);
    if (!$o) throw new Exception('找不到這張異常單');
    if (!empty($o['is_closed'])) throw new Exception('已結案，不可撤回決策（請先取消結案）');
    if (!empty($o['split_children'])) throw new Exception('這張單已拆分成子單，不可撤回');
    if (!empty($o['gm_ids'])) throw new Exception('已有最終裁示，不可撤回處置決策（請由裁示者處理）');
    if (empty($o['disp_ids']) && empty($o['escalate_gm'])) throw new Exception('這張單目前沒有決策可以撤回，請重新整理頁面');
    $wasScrap = !empty($o['final']['is_scrap']);

    $db->beginTransaction();
    try {
        $db->prepare("DELETE FROM qa_abnormal_opt WHERE order_id=? AND kind='disp'")->execute([$id]);
        $db->prepare("UPDATE qa_abnormal_order SET escalate_gm=0, disp_decided_by=NULL, disp_decided_at=NULL, disp_by_deputy=0,
                        quick_l1_by=NULL, quick_l1_at=NULL, updated_by=?, updated_at=NOW() WHERE id=?")->execute([$uid, $id]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }

    qab_scrap_no_sync($db, $id);          // 不再是報廢：暫時保留的報廢單號釋回
    qab_deduct_withdraw($db, $id);        // 報廢時自動帶入、尚未確認的扣款資料撤回
    $recalled = count(qab_recall_scrap_notices($db, $id));
    qab_retire_pending_notices($db, $id, 'gm', 0);     // 轉呈總經理裁示那則待裁示通知
    $informed = 0;
    if ($wasScrap) {
        // 報廢補做待回覆：還沒回覆→作廢並收回通知（ensure 內處理）；已經回覆的→不動他的回覆，另發通知告知退回
        $remakeRow = null;
        try { qab_remake_schema($db); $remakeRow = qab_remake_row($db, $id); } catch (Throwable $e) {}
        qab_remake_ensure($db, $id, $uid);
        if ($remakeRow && in_array($remakeRow['status'], ['remake', 'skip'], true)) {
            $uids = json_decode((string)($remakeRow['notify_uids'] ?? ''), true);
            $uids = is_array($uids) ? array_map('intval', $uids) : [];
            if (!empty($remakeRow['answered_by'])) $uids[] = (int)$remakeRow['answered_by'];
            $no = (string)$o['abnormal_order_no'];
            qab_quick_notify($db, $id, $uids, '品質異常單退回重新決策：' . $no,
                '異常單 ' . $no . ' 先前判定報廢的決策已被撤回，將重新決策；您先前回覆的「補做／不補」請待新決策出來後再確認是否需要更正。', $uid);
            $informed = count(array_unique(array_filter($uids)));
        }
    }
    // 再次通知決策者重新決策
    try { qab_notify_decider($db, $id, qab_order($db, $id)); } catch (Throwable $e) {}
    return ['order' => qab_order($db, $id), 'recalled' => $recalled, 'informed' => $informed];
}

/** 決策送出後，基本資料（表頭）鎖定：沒有權限改決策的人一律不可再改（未決策前維持原本的開單人／有權責人員可改）。 */
function qab_head_locked(PDO $db, array $o, int $uid, bool $isAdmin): bool
{
    if (!empty($o['is_closed'])) return false;   // 結案後的規則另有（qab_can_edit_form）
    $decided = !empty($o['disp_ids']) || !empty($o['gm_ids']) || !empty($o['escalate_gm']);
    return $decided && !qab_can_change_decision($db, $o, $uid, $isAdmin);
}

/** 這張單的雙層快速決策狀態＋目前登入者能做什麼（畫面與 API 共用同一份判定，鐵律8） */
function qab_quick_view(PDO $db, array $o, int $uid): array
{
    $v = ['on' => 0];
    if (empty($o['quick_mode'])) return $v;
    $c = qab_quick_cfg($db);
    $v['on'] = 1;
    $decided = !empty($o['disp_ids']) || !empty($o['gm_ids']) || !empty($o['is_closed']) || !empty($o['escalate_gm']) || !empty($o['split_children']);
    $v['done'] = $decided ? 1 : 0;
    $ptype = qab_quick_ptype($db, $o);
    $granted = !empty($o['quick_l1_granted']);
    $escBy = (int)($o['quick_l1_by'] ?? 0);
    $open = $granted || ($ptype > 0 && in_array($ptype, $c['l1_ptypes'], true));
    $wait = ($open && !$escBy) ? 'l1' : 'l2';
    $pool = qab_quick_l2_pool($db);
    $names = qab_quick_names($db, array_merge($c['l1_users'], $pool['ids'], [$escBy]));
    $v['wait'] = $wait;
    // 廠內報工自動開立的單：異常原因分類要由決策者（第一層或第二層）填寫，填好才能裁決
    $v['cause_required'] = ((int)($o['pm_report_id'] ?? 0) > 0) ? 1 : 0;
    $v['has_cause'] = !empty($o['cause_ids']) ? 1 : 0;
    $v['open_for_l1'] = $open ? 1 : 0;
    $v['ptype'] = $ptype;
    $v['l1_names'] = array_values(array_map(function ($u) use ($names) { return $names[$u] ?? ''; }, $c['l1_users']));
    $v['l2_names'] = array_values(array_map(function ($u) use ($names) { return $names[$u] ?? ''; }, $pool['ids']));
    $v['l2_deputy'] = $pool['deputy'] ? 1 : 0;
    $v['escalated_by'] = ($escBy > 0 && !$decided) ? ($names[$escBy] ?? '') : '';   // 只有「轉呈後還沒裁決」才顯示
    // 品管檢驗2.0 的相關檢驗紀錄連結（第一層決策時要對照檢驗內容）
    $v['qc_url'] = '';
    if ((int)($o['src_qc_form_id'] ?? 0) > 0) {
        $qs = $db->prepare("SELECT bom_ing_fid FROM qc_check_form WHERE qc_form_id=?");
        $qs->execute([(int)$o['src_qc_form_id']]);
        $bf = (int)$qs->fetchColumn();
        if ($bf > 0) $v['qc_url'] = '../QC/inspection_entry_v2.php?popup=1&bom_ing_fid=' . $bf . '&view_form=' . (int)$o['src_qc_form_id'];
    }
    $v['actions'] = array_values(array_map(function ($a) { return ['key' => $a['key'], 'name' => $a['name']]; },
                        array_filter($c['actions'], function ($a) { return $a['active']; })));
    $v['can'] = ['decide' => 0, 'escalate' => 0, 'grant' => 0];
    $v['layer'] = ''; $v['why'] = '';
    if ($decided) return $v;
    $isL1 = in_array($uid, $c['l1_users'], true);
    $isL2 = in_array($uid, $pool['ids'], true) || $uid === (int)$c['l2_user'];
    if ($uid === $escBy && $uid > 0) { $v['why'] = '您已經做過第一層的轉呈，同一張單不可以再簽第二層'; return $v; }
    if ($wait === 'l1') {
        if ($isL1) { $v['layer'] = 'l1'; $v['can'] = ['decide' => 1, 'escalate' => 1, 'grant' => 0]; }
        elseif ($isL2) {   // 雙層同步：第二層本來就能直接決策（開單當下已一併通知），第一層或第二層任一人決策即完成
            $v['layer'] = 'l2'; $v['can'] = ['decide' => 1, 'escalate' => 0, 'grant' => 0];
        }
    } else {
        if ($isL2) {
            $v['layer'] = 'l2';
            $v['can'] = ['decide' => 1, 'escalate' => 0, 'grant' => ($open || $escBy) ? 0 : 1];
        } elseif ($isL1 && $pool['none_present']) {   // 第二層與次要決策者都不在，第一層代為決策
            $v['layer'] = 'l2'; $v['can'] = ['decide' => 1, 'escalate' => 0, 'grant' => 0];
        }
    }
    if (!$v['can']['decide'] && $v['why'] === '' && ($isL1 || $isL2)) {
        $v['why'] = $wait === 'l2' ? '這張單現在由第二層決策' : '';
    }
    return $v;
}

/** 裁決項目 → qa_option(disp) 的 opt_id；沒連結過就依名稱連結／建立一次並存回設定（只在這裡比對名稱，連結後一律用 id） */
function qab_quick_action_opt(PDO $db, string $key): int
{
    $raw = qab_setting_get($db, 'quick_cfg', []);
    $cfg = qab_quick_cfg($db);
    $act = null;
    foreach ($cfg['actions'] as $a) if ($a['key'] === $key) { $act = $a; break; }
    if (!$act) throw new Exception('找不到這個裁決項目');
    $optMap = qab_option_map($db);
    $stored = [];
    foreach ((array)($raw['actions'] ?? []) as $ra) if (($ra['key'] ?? '') === $key) $stored = $ra;
    $oid = (int)($stored['opt_id'] ?? 0);
    if ($oid > 0 && isset($optMap[$oid]) && $optMap[$oid]['kind'] === 'disp') return $oid;
    $st = $db->prepare("SELECT opt_id FROM qa_option WHERE kind='disp' AND name=? AND is_scrap=? ORDER BY is_active DESC, opt_id LIMIT 1");
    $st->execute([$act['name'], $act['is_scrap']]);
    $oid = (int)$st->fetchColumn();
    if ($oid <= 0) {
        $db->prepare("INSERT INTO qa_option (kind, name, is_scrap, is_escalate, need_capa, sort_order, is_active)
                      VALUES ('disp', ?, ?, 0, 0, 90, 1)")->execute([$act['name'], $act['is_scrap']]);
        $oid = (int)$db->lastInsertId();
    }
    $acts = [];
    foreach ($cfg['actions'] as $a) { if ($a['key'] === $key) $a['opt_id'] = $oid; else { foreach ((array)($raw['actions'] ?? []) as $ra) if (($ra['key'] ?? '') === $a['key']) $a['opt_id'] = (int)($ra['opt_id'] ?? 0); } $acts[] = $a; }
    $raw = $cfg; $raw['actions'] = $acts;
    qab_setting_set($db, 'quick_cfg', $raw);
    return $oid;
}

/** 通知：$userIds 用 QAB_L1 類型（點擊直接開異常單處理頁） */
function qab_quick_notify(PDO $db, int $orderId, array $userIds, string $title, string $content, int $exceptUid = 0): void
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), function ($u) use ($exceptUid) { return $u > 0 && $u !== $exceptUid; })));
    if (!$ids) return;
    require_once __DIR__ . '/qa_notify.php';
    $targets = array_map(function ($u) { return ['type' => 'user', 'id' => $u, 'mode' => 'read']; }, $ids);
    eg_qa_insert_event($db, $orderId, $title, $content, $targets, null, $exceptUid, [
        'ref_type' => 'QAB_L1', 'url' => '/EGsystem/views/QA/qa_abnormal_form.php?id=' . $orderId,
    ]);
}

/** 決策含「重工」才通知生管部門（2026-12-30 起裁決結果／已結案不再發知會通知） */
function qab_notify_rework(PDO $db, int $orderId, array $optIds, int $actorUid, string $whoText): void
{
    $optMap = qab_option_map($db);
    $names = [];
    foreach ($optIds as $oi) if (!empty($optMap[(int)$oi]['is_rework'])) $names[(int)$oi] = $optMap[(int)$oi]['name'];
    if (!$names) return;
    require_once __DIR__ . '/org_role_lib.php';
    require_once __DIR__ . '/people_lib.php';
    $deptIds = array_map('intval', eg_org_dept_ids($db, 'pm_dept'));
    if (!$deptIds) return;
    $ids = [];
    foreach (eg_people_list($db, ['dept_ids' => $deptIds]) as $p) $ids[] = (int)$p['id'];
    $o = qab_order($db, $orderId);
    if (!$o) return;
    $no = (string)$o['abnormal_order_no'];
    $nm = implode('、', array_unique($names));
    qab_quick_notify($db, $orderId, $ids, '品質異常單裁決：' . $no . '（' . $nm . '）',
        '異常單 ' . $no . ((string)($o['bom_no'] ?? '') !== '' ? '（製令 ' . $o['bom_no'] . '）' : '') . ' 已由' . $whoText . '裁決為「' . $nm . '」，請生管安排重工。', $actorUid);
}

/**
 * 已做出決策 → 還沒回覆的相關單位徵詢一律撤銷（紀錄保留、註記原因），
 * 收回原「請回覆」通知，改發「因已決策撤銷未回應之徵詢」給當初被通知的人。失敗不影響決策存檔。
 */
function qab_void_pending_rounds(PDO $db, int $orderId, int $actorUid): void
{
    try {
        $st = $db->prepare("SELECT f.flow_id, f.dept_id, f.user_id, f.event_id, f.asked_at, d.name AS dept_name
                              FROM qa_abnormal_order_flow f LEFT JOIN department d ON d.id=f.dept_id
                             WHERE f.abnormal_order_id=? AND f.status IN ('Pending','Received')");
        $st->execute([$orderId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return;
        require_once __DIR__ . '/qa_notify.php';
        $o = qab_order($db, $orderId);
        $no = (string)($o['abnormal_order_no'] ?? '');
        foreach ($rows as $f) {
            $up = $db->prepare("UPDATE qa_abnormal_order_flow SET status='Voided', voided_at=NOW(), void_reason='已決策'
                                 WHERE flow_id=? AND status IN ('Pending','Received')");
            $up->execute([(int)$f['flow_id']]);
            if ($up->rowCount() < 1) continue;
            $targets = [];
            if ((int)$f['event_id'] > 0) {
                $t = $db->prepare("SELECT target_type, target_id FROM live_event_target WHERE live_event_id=?");
                $t->execute([(int)$f['event_id']]);
                foreach ($t->fetchAll(PDO::FETCH_ASSOC) as $x) {
                    if ($x['target_type'] === 'user' && (int)$x['target_id'] === $actorUid) continue;
                    $targets[] = ['type' => $x['target_type'] === 'dept' ? 'dept' : 'user', 'id' => (int)$x['target_id'], 'mode' => 'read'];
                }
                eg_qa_retire_event($db, (int)$f['event_id'], 0);
            }
            $db->prepare("INSERT INTO qa_abnormal_edit_log (abnormal_order_id, action, reason, before_json, after_json, changed_by, changed_at)
                          VALUES (?,?,?,?,?,?,NOW())")
               ->execute([$orderId, 'round_void', '已決策，撤銷未回覆的徵詢', '', json_encode([(string)$f['dept_name']], JSON_UNESCAPED_UNICODE), $actorUid ?: null]);
            if ($targets) {
                eg_qa_insert_event($db, $orderId, '【品質異常單 ' . $no . '】因已決策，撤銷未回應之徵詢（' . $f['dept_name'] . '）',
                    "異常單號：{$no}\n{$f['dept_name']} 的相關單位意見徵詢（" . substr((string)$f['asked_at'], 0, 16) . "）尚未回覆，因本單已做出決策，該徵詢已撤銷，不需要再回覆。",
                    $targets, null, $actorUid, ['url' => '/EGsystem/views/QA/qa_abnormal_form.php?id=' . $orderId]);
            }
        }
    } catch (Throwable $e) { error_log('[qab] void pending rounds: ' . $e->getMessage()); }
}

/** 裁決後要通知誰：檢驗人員（開單人）＋這個裁決項目設定的部門與人員，扣掉按下的人自己 */
function qab_quick_result_targets(PDO $db, array $o, array $action): array
{
    require_once __DIR__ . '/people_lib.php';
    $ids = [(int)($o['created_by'] ?? 0)];
    foreach ($action['notify_users'] as $u) $ids[] = (int)$u;
    foreach ($action['notify_depts'] as $d) foreach (eg_people_list($db, ['dept_ids' => [(int)$d]]) as $p) $ids[] = (int)$p['id'];
    return array_values(array_unique(array_filter($ids)));
}

/**
 * 雙層快速決策的單，用「原本的決策選項」（異常處置方式／技術課主管裁示）做完決策後，照設定通知：
 * 檢驗人員（開單人）＋各裁決項目設定的部門與人員。選項與裁決項目的對應：先看設定裡已連結的 opt_id，
 * 沒連結就看名稱＋是否報廢（唯讀比對，不會新增選項）。對應不到任何裁決項目時，仍通知檢驗人員。
 */
function qab_quick_notify_decision(PDO $db, int $orderId, array $optIds, int $actorUid, string $whoText): void
{
    $o = qab_order($db, $orderId);
    if (!$o) return;
    if (!empty($o['quick_mode'])) qab_quick_retire_notices($db, $orderId);
    // 2026-12-30 使用者定案：裁決結果不再發知會（報廢另有扣款確認／補做通知），只有重工通知生管
    qab_notify_rework($db, $orderId, $optIds, $actorUid, $whoText);
}

/**
 * 第一層／第二層裁決的唯一入口。$act：裁決項目 key／'escalate'（轉呈決策）／'grant'（第二層把單轉回第一層）。
 * @return array 更新後的 qab_order()
 */
function qab_quick_decide(PDO $db, int $orderId, int $uid, string $act, string $note): array
{
    $o = qab_order($db, $orderId);
    if (!$o) throw new Exception('找不到這張異常單');
    $v = qab_quick_view($db, $o, $uid);
    if (!$v['on']) throw new Exception('這張單不是雙層快速決策的單');
    if ($v['done']) throw new Exception('這張單已經有決策了，請重新整理頁面');
    $no = (string)$o['abnormal_order_no'];
    $c = qab_quick_cfg($db);
    if ($act === 'escalate') {
        if (!$v['can']['escalate']) throw new Exception($v['why'] ?: '您目前不能轉呈決策');
        $db->prepare("UPDATE qa_abnormal_order SET quick_l1_by=?, quick_l1_at=NOW(), disposition_note=?, updated_by=?, updated_at=NOW() WHERE id=?")
           ->execute([$uid, trim($note) !== '' ? mb_substr($note, 0, 2000) : null, $uid, $orderId]);
        $pool = qab_quick_l2_pool($db);
        qab_quick_notify($db, $orderId, $pool['ids'], '品質異常單轉呈決策：' . $no,
            '第一層裁決者轉呈，請第二層決策。異常單 ' . $no . ($pool['deputy'] ? '（第二層不在，由代理決策者處理）' : '') . '。', $uid);
        return qab_order($db, $orderId);
    }
    if ($act === 'grant') {
        if (!$v['can']['grant']) throw new Exception($v['why'] ?: '您目前不能轉回第一層');
        $db->prepare("UPDATE qa_abnormal_order SET quick_l1_granted=1, updated_by=?, updated_at=NOW() WHERE id=?")->execute([$uid, $orderId]);
        qab_quick_notify($db, $orderId, $c['l1_users'], '品質異常單轉回第一層：' . $no,
            '第二層決定由第一層裁決，異常單 ' . $no . ' 請前往裁決。', $uid);
        return qab_order($db, $orderId);
    }
    if (!$v['can']['decide']) throw new Exception($v['why'] ?: '您目前不能裁決這張單');
    if (!empty($v['cause_required']) && empty($v['has_cause'])) throw new Exception('報工開立的單，請先由決策者在下方填寫「異常原因分類」，再做裁決');
    $action = null;
    foreach ($c['actions'] as $a) if ($a['key'] === $act && $a['active']) { $action = $a; break; }
    if (!$action) throw new Exception('這個裁決項目不存在或已停用，請重新整理頁面');
    $oid = qab_quick_action_opt($db, $act);
    qab_save_decision($db, $orderId, 'disp', [['opt_id' => $oid]], $note, 0, '', $uid);
    $deputy = qab_user_in_decider($db, $uid, 'decider') ? 0 : 1;   // 不在「決策者」範圍內的人簽＝代，列印圖章右下角加「代」
    $set = "disp_by_deputy=?"; $par = [$deputy];
    if ($v['layer'] === 'l1') { $set .= ", quick_l1_by=?, quick_l1_at=NOW()"; $par[] = $uid; }
    $par[] = $orderId;
    $db->prepare("UPDATE qa_abnormal_order SET $set WHERE id=?")->execute($par);
    qab_quick_retire_notices($db, $orderId);   // 任一層決策即完成：收掉另一層還掛著的待裁決通知
    $who = qab_quick_names($db, [$uid])[$uid] ?? '';
    qab_notify_rework($db, $orderId, [$oid], $uid, ($v['layer'] === 'l1' ? '第一層' : '第二層') . ($who !== '' ? '（' . $who . '）' : ''));
    return qab_order($db, $orderId);
}

/** 廠商提報報廢自動核准時的「異常原因分類」：人 → 技能與設定 → 參數/資料輸入錯誤（使用者指定；依階層名稱找，找不到回 0 不阻擋結案） */
function qab_quick_scrap_cause(PDO $db): int
{
    $path = ['人', '技能與設定', '參數/資料輸入錯誤'];
    $parent = null; $id = 0;
    foreach ($path as $name) {
        $st = $db->prepare("SELECT cat_id FROM qa_cause_cat WHERE name=? AND " . ($parent === null ? "parent_id IS NULL" : "parent_id=" . (int)$parent) . " ORDER BY is_active DESC, cat_id LIMIT 1");
        $st->execute([$name]);
        $id = (int)$st->fetchColumn();
        if ($id <= 0) return 0;
        $parent = $id;
    }
    return $id;
}

/**
 * 廠商提報報廢（BOM總覽回廠跳窗的本次報廢數量）建單後的自動核准結案（2026-10-29 使用者定案）：
 * 異常現象「廠商提報報廢」、原因分類固定、處置＝報廢、決策者＝第一層（請假／整天外出自動換第二層或其代理）、
 * 自動核准並結案；**責任廠商沒填的單不可自動核准結案**（qab_auto_close_allowed），只留單並通知補廠商。
 * 報廢單號在結案當下配發，BOM總覽／包裝／出貨的良品數於是自然扣掉這批報廢。
 */
function qab_quick_auto_scrap(PDO $db, int $id, int $scrapQty, int $createdBy, string $no, string $vendorTxt, string $bomNo): array
{
    $c = qab_quick_cfg($db);
    $actor = 0; $layer = 'l1';
    foreach ($c['l1_users'] as $u) if (!qab_quick_absent($db, (int)$u)) { $actor = (int)$u; break; }
    if (!$actor) { $pool = qab_quick_l2_pool($db); $actor = (int)($pool['ids'][0] ?? 0); $layer = 'l2'; }
    if (!$actor) { $actor = (int)($c['l1_users'][0] ?? 0); }
    $db->prepare("UPDATE qa_abnormal_order SET quick_mode=1, decider_user_id=?, qc_review_by=?, qc_review_at=NOW() WHERE id=?")
       ->execute([$actor ?: null, $createdBy, $id]);
    $o = qab_order($db, $id);
    if (!qab_auto_close_allowed($o)) {
        $db->prepare("UPDATE qa_abnormal_order SET vendor_pending=1 WHERE id=?")->execute([$id]);
        try {
            // 快速決策的兩層（第一層＋第二層）一併通知
            $both = $c['l1_users'];
            try { $both = array_merge($both, qab_quick_l2_pool($db)['ids']); } catch (Throwable $e2) {}
            qab_quick_notify($db, $id, $both, '廠商提報報廢（廠商未登記，未自動結案）：' . $no,
                '製令 ' . $bomNo . ' 回報報廢 ' . $scrapQty . ' 件，但這一站沒有登記加工廠商，系統不會自動核准結案。請補登廠商後再處理。', $createdBy);
        } catch (Throwable $e) {}
        return ['auto_closed' => 0, 'vendor_pending' => 1];
    }
    $cause = qab_quick_scrap_cause($db);
    if ($cause > 0) $db->prepare("INSERT IGNORE INTO qa_abnormal_cause (order_id, cat_id) VALUES (?,?)")->execute([$id, $cause]);
    // 處置選項：優先用設定裡「是報廢」的裁決項目，沒有就找任何啟用中的報廢處置
    $scrapAct = null;
    foreach ($c['actions'] as $a) if ($a['active'] && $a['is_scrap']) { $scrapAct = $a; break; }
    if ($scrapAct) $opt = qab_quick_action_opt($db, $scrapAct['key']);
    else $opt = (int)$db->query("SELECT opt_id FROM qa_option WHERE kind='disp' AND is_scrap=1 AND is_active=1 ORDER BY opt_id LIMIT 1")->fetchColumn();
    if ($opt <= 0) {
        return ['auto_closed' => 0, 'vendor_pending' => 0];   // 沒有任何報廢處置可用，留給人工處理
    }
    qab_save_decision($db, $id, 'disp', [['opt_id' => $opt]], '廠商提報報廢', 0, '', $actor);
    $dep = qab_user_in_decider($db, $actor, 'decider') ? 0 : 1;
    $set = "disp_by_deputy=?"; $par = [$dep];
    if ($layer === 'l1') { $set .= ", quick_l1_by=?, quick_l1_at=NOW()"; $par[] = $actor; }
    $par[] = $id;
    $db->prepare("UPDATE qa_abnormal_order SET $set WHERE id=?")->execute($par);
    $cl = qab_close_order($db, $id, $actor, true);
    return ['auto_closed' => 1, 'vendor_pending' => 0, 'scrap_no' => $cl['scrap_no']];
}

/**
 * 自動開立的異常單（報工NG累積）開單後套用雙層快速決策：標 quick_mode、略過品管確認、依製程大類是否
 * 開放給第一層決定通知誰（開放→第一層；沒開放→第二層，可自己決策或轉回第一層）；
 * 責任廠商沒登記則標 vendor_pending 並通知生管補登。雙層快速決策沒啟用時回傳 false（呼叫端走原流程）。
 */
function qab_quick_after_auto_open(PDO $db, int $id, int $createdBy, string $desc, string $bomNo, int $processNo, bool $vendorMissing): bool
{
    if (!qab_quick_ready($db)) return false;
    $db->prepare("UPDATE qa_abnormal_order SET quick_mode=1, qc_review_by=?, qc_review_at=NOW()" . ($vendorMissing ? ", vendor_pending=1" : "") . " WHERE id=?")
       ->execute([$createdBy, $id]);
    $fresh = qab_order($db, $id);
    $v = $fresh ? qab_quick_view($db, $fresh, 0) : ['open_for_l1' => 1];
    try {
        if (!empty($v['open_for_l1'])) {
            qab_notify_quick_l1($db, $id, $desc);
        } else {
            $pool = qab_quick_l2_pool($db);
            qab_quick_notify($db, $id, $pool['ids'], '品質異常單待決策（未開放第一層）：' . (string)($fresh['abnormal_order_no'] ?? ''),
                $desc . '。此製程大類未開放第一層直接決策，請決策或轉回第一層。');
        }
    } catch (Throwable $e) {}
    if ($vendorMissing) {
        try {
            $pn = $processNo > 0 ? (string)$db->query("SELECT ProcessName FROM process_no WHERE ProcessNo=" . (int)$processNo)->fetchColumn() : null;
            qab_notify_vendor_missing($db, $id, $bomNo, $pn);
        } catch (Throwable $e) {}
    }
    return true;
}

/** 雙層快速決策是否「現在就能用」：總開關開、有第一層、有第二層、至少一個啟用的裁決項目 */
function qab_quick_ready(PDO $db): bool
{
    $c = qab_quick_cfg($db);
    if (!$c['enabled'] || !$c['l1_users'] || (int)$c['l2_user'] <= 0) return false;
    foreach ($c['actions'] as $a) if ($a['active']) return true;
    return false;
}

/**
 * 自動核准／自動結案之前一定要過這一關（2026-10-29 使用者定案）：責任廠商沒填的單，
 * 不可以被系統自動核准或自動結案（要先請生管補廠商）。人工操作不受這條限制。
 * $o 可以是 qab_order() 的結果或 qa_abnormal_order 的一列。
 */
function qab_auto_close_allowed(array $o): bool
{
    return trim((string)($o['responsible_vendor_id'] ?? '')) !== '';
}

/**
 * 補了責任廠商之後，依該廠商是否為廠內加工廠商重新判定類別（使用者選 A，2026-10-29）：
 * 只處理 vendor_pending=1 的單；廠內→維持「廠內製程」類別，外包→改歸「外包廠商」類別，
 * 單號只換後綴（本體與流水號不動，已結案不改號——沿用 qab_order_no_sync_suffix）。
 * 回傳 null＝沒有動作；有動作回 ['cat_id'=>…,'no'=>新單號或null]。
 */
function qab_vendor_pending_resolve(PDO $db, int $orderId): ?array
{
    $st = $db->prepare("SELECT o.vendor_pending, o.responsible_vendor_id, o.cat_id, o.is_closed, ml.internal
                          FROM qa_abnormal_order o LEFT JOIN maker_list ml ON ml.maker_id_no = o.responsible_vendor_id
                         WHERE o.id=?");
    $st->execute([$orderId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r || !(int)$r['vendor_pending'] || trim((string)$r['responsible_vendor_id']) === '') return null;
    $scope = ((int)($r['internal'] ?? 0) === 1) ? 'internal' : 'external';
    $catId = qab_cat_auto_qc_resolve($db, $scope);
    $newNo = null;
    if ($catId && (int)$r['is_closed'] !== 1 && (int)$catId !== (int)$r['cat_id']) {
        $db->prepare("UPDATE qa_abnormal_order SET cat_id=? WHERE id=?")->execute([$catId, $orderId]);
        $newNo = qab_order_no_sync_suffix($db, $orderId, $catId);
    }
    $db->prepare("UPDATE qa_abnormal_order SET vendor_pending=0 WHERE id=?")->execute([$orderId]);
    return ['cat_id' => $catId, 'no' => $newNo];
}

/** 通知第一層裁決者：有一張新的 NG 異常單等待裁決（走唯一通知入口 eg_qa_insert_event） */
function qab_notify_quick_l1(PDO $db, int $orderId, string $desc): void
{
    $c = qab_quick_cfg($db);
    if (!$c['l1_users']) return;
    require_once __DIR__ . '/qa_notify.php';
    $st = $db->prepare("SELECT abnormal_order_no FROM qa_abnormal_order WHERE id=?");
    $st->execute([$orderId]);
    $no = (string)$st->fetchColumn();
    // 雙層同步通知：第二層本來就能直接決策，開單當下一起通知；第一層或第二層任一人決策即完成
    $notifyIds = $c['l1_users'];
    try { $notifyIds = array_merge($notifyIds, qab_quick_l2_pool($db)['ids']); } catch (Throwable $e) {}
    $notifyIds = array_values(array_unique(array_filter(array_map('intval', $notifyIds))));
    $targets = array_map(function ($id) { return ['type' => 'user', 'id' => (int)$id, 'mode' => 'read']; }, $notifyIds);
    eg_qa_insert_event($db, $orderId, '品質異常單待裁決：' . $no, $desc . '，異常單 ' . $no . ' 已自動開立，請前往裁決。', $targets, null, 0, [
        'ref_type' => 'QAB_L1',
        'url' => '/EGsystem/views/QA/qa_abnormal_form.php?id=' . $orderId,
    ]);
}

/* ─────────────────────────────────────────────────────────────
   雙層快速決策：待裁決通知的管理（列出／移除／追加／收回）
   只處理「待裁決類」通知（標題含 待裁決／待決策／轉呈決策／轉回第一層）；
   裁決結果通知與其他模組的通知一律不碰。收回＝刪掉該收件人的 live_event_target 列
   （對方鈴鐺／手機通知立即消失），已讀紀錄留著供稽核。
   ───────────────────────────────────────────────────────────── */
function qab_quick_pending_events(PDO $db, int $orderId): array
{
    $st = $db->prepare("SELECT id FROM live_event WHERE ref_type='QAB_L1' AND ref_id=?
                          AND title REGEXP '待裁決|待決策|轉呈決策|轉回第一層'
                          AND (enddate IS NULL OR enddate >= CURDATE())");
    $st->execute([$orderId]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

function qab_quick_notice_list(PDO $db, array $o): array
{
    $orderId = (int)$o['id'];
    $evs = qab_quick_pending_events($db, $orderId);
    $c = qab_quick_cfg($db);
    $l2 = [];
    try { $l2 = array_map('intval', qab_quick_l2_pool($db)['ids']); } catch (Throwable $e) {}
    $users = [];
    if ($evs) {
        $in = implode(',', $evs);
        foreach ($db->query("SELECT DISTINCT target_id FROM live_event_target WHERE live_event_id IN ($in) AND target_type='user'")->fetchAll(PDO::FETCH_COLUMN) as $u) {
            $users[(int)$u] = ['read' => 0];
        }
        if ($users) {
            $ui = implode(',', array_keys($users));
            foreach ($db->query("SELECT DISTINCT user_id FROM live_event_response WHERE live_event_id IN ($in) AND user_id IN ($ui) AND read_at IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $u) {
                $users[(int)$u]['read'] = 1;
            }
        }
    }
    $decidedBy = [];
    $isDone = !empty($o['disp_ids']) || !empty($o['gm_ids']) || !empty($o['is_closed']);
    if ($isDone) foreach (['disp_decided_by', 'gm_decided_by'] as $f) { $v = (int)($o[$f] ?? 0); if ($v > 0) $decidedBy[$v] = 1; }
    $names = qab_quick_names($db, array_unique(array_merge(array_keys($users), array_keys($decidedBy))));
    $out = [];
    foreach ($users as $u => $info) {
        $out[] = ['id' => $u, 'name' => $names[$u] ?? ('#' . $u), 'read' => $info['read'],
                  'layer' => in_array($u, $c['l1_users'], true) ? 'l1' : (in_array($u, $l2, true) ? 'l2' : ''),
                  'decided' => ($isDone && isset($decidedBy[$u])) ? 1 : 0];
    }
    // 已決策的人如果不在通知名單（例如被收回後仍代為決策），也要顯示出來
    if ($isDone) foreach (array_keys($decidedBy) as $u) {
        if (!isset($users[$u])) $out[] = ['id' => $u, 'name' => $names[$u] ?? ('#' . $u), 'read' => 1, 'layer' => '', 'decided' => 1, 'removed' => 1];
    }
    return ['users' => $out, 'events' => count($evs)];
}

/** 收回通知：$uids 為空＝全部收回（並把整則待裁決通知結束）。回傳被收回的人數 */
function qab_quick_notice_recall(PDO $db, int $orderId, array $uids = []): int
{
    $evs = qab_quick_pending_events($db, $orderId);
    if (!$evs) return 0;
    $in = implode(',', $evs);
    $uids = array_values(array_unique(array_filter(array_map('intval', $uids))));
    if ($uids) {
        $ui = implode(',', $uids);
        $st = $db->prepare("DELETE FROM live_event_target WHERE live_event_id IN ($in) AND target_type='user' AND target_id IN ($ui)");
        $st->execute();
        return $st->rowCount();
    }
    $n = (int)$db->query("SELECT COUNT(DISTINCT target_id) FROM live_event_target WHERE live_event_id IN ($in) AND target_type='user'")->fetchColumn();
    $db->exec("DELETE FROM live_event_target WHERE live_event_id IN ($in) AND target_type='user'");
    $db->exec("UPDATE live_event SET enddate = DATE_SUB(CURDATE(), INTERVAL 1 DAY) WHERE id IN ($in)");
    return $n;
}

/** 追加通知：對選定的人另發一則待裁決通知（已在名單內的略過）。回傳實際追加人數 */
function qab_quick_notice_add(PDO $db, array $o, array $uids, int $byUid): int
{
    $orderId = (int)$o['id'];
    $cur = array_column(qab_quick_notice_list($db, $o)['users'], 'id');
    $okUser = array_flip(array_map('intval', $db->query("SELECT id FROM `user` WHERE state=1")->fetchAll(PDO::FETCH_COLUMN)));
    $add = [];
    foreach ($uids as $u) { $u = (int)$u; if ($u > 0 && isset($okUser[$u]) && !in_array($u, $cur, true)) $add[$u] = $u; }
    if (!$add) return 0;
    $no = (string)$o['abnormal_order_no'];
    qab_quick_notify($db, $orderId, array_values($add), '品質異常單待裁決：' . $no,
        '異常單 ' . $no . ' 請前往查看並決策（由管理者追加通知）。');
    return count($add);
}

/** 決策完成後把還沒處理的待裁決通知收掉（避免另一層的人鈴鐺還掛著已完成的單）；失敗不影響決策 */
function qab_quick_retire_notices(PDO $db, int $orderId): void
{
    try { qab_quick_notice_recall($db, $orderId, []); } catch (Throwable $e) {}
}

/** 通知生管部門：這張自動開立的單，該製程站沒有登記廠商，請補登 */
function qab_notify_vendor_missing(PDO $db, int $orderId, string $bomNo, ?string $procName): void
{
    require_once __DIR__ . '/org_role_lib.php';
    require_once __DIR__ . '/people_lib.php';
    require_once __DIR__ . '/qa_notify.php';
    $deptIds = array_map('intval', eg_org_dept_ids($db, 'pm_dept'));
    if (!$deptIds) return;
    $ids = [];
    foreach (eg_people_list($db, ['dept_ids' => $deptIds]) as $p) $ids[(int)$p['id']] = 1;
    if (!$ids) return;
    $st = $db->prepare("SELECT abnormal_order_no FROM qa_abnormal_order WHERE id=?");
    $st->execute([$orderId]);
    $no = (string)$st->fetchColumn();
    $targets = array_map(function ($id) { return ['type' => 'user', 'id' => (int)$id, 'mode' => 'read']; }, array_keys($ids));
    eg_qa_insert_event($db, $orderId, '請補登加工廠商：' . $no,
        '製令 ' . $bomNo . ($procName ? '「' . $procName . '」' : '') . ' 品管檢驗判定不良，但這一站沒有登記加工廠商（異常單 ' . $no
        . '）。請到 BOM 補登該製程的廠商；補登前這張單不會被自動核准或結案。', $targets, null, 0, [
        'ref_type' => 'QAB_VENDOR',
        'url' => '/EGsystem/views/QA/qa_abnormal_form.php?id=' . $orderId,
    ]);
}

/** 「決策者」分頁已設定範圍內的在職人員（去重；第二層決策者只能從這裡挑） */
function qab_quick_l2_people(PDO $db): array
{
    $out = [];
    foreach (qab_decider_cfgs($db, 'decider') as $c) {
        foreach (qab_decider_people($db, $c) as $p) {
            $id = (int)$p['id'];
            if (!isset($out[$id])) $out[$id] = ['id' => $id, 'name' => $p['user_cname'], 'dept_name' => $p['dept_name'], 'position_name' => $p['position_name']];
        }
    }
    return array_values($out);
}

/** 設定頁用：候選人（品管部門）、第二層決策者（唯讀）、次要決策者（唯讀）、製程大類、部門、人員 */
function qab_quick_meta(PDO $db): array
{
    require_once __DIR__ . '/people_lib.php';
    $cand = array_map(function ($p) {
        return ['id' => (int)$p['id'], 'name' => $p['user_cname'], 'dept_name' => $p['dept_name'], 'position_name' => $p['position_name']];
    }, qab_auto_qc_notify_candidates($db));
    $l2 = [];
    foreach (qab_decider_cfgs($db, 'decider') as $c) {
        $names = array_map(function ($p) { return (string)$p['user_cname']; }, qab_decider_people($db, $c));
        $l2[] = ['show_name' => $c['show_name'], 'names' => array_values(array_unique($names))];
    }
    $pts = $db->query("SELECT process_type_id AS id, process_type AS name FROM process_type WHERE is_active=1 ORDER BY sort_order, process_type_id")->fetchAll(PDO::FETCH_ASSOC);
    $depts = $db->query("SELECT id, name FROM department ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
    $ppl = [];
    foreach (eg_people_list($db, ['all_posts' => true]) as $p) {
        $ppl[] = ['id' => (int)$p['id'], 'name' => $p['user_cname'], 'dept_id' => (int)$p['dept_id'], 'dept_name' => $p['dept_name'], 'position_name' => $p['position_name']];
    }
    return ['cfg' => qab_quick_cfg($db), 'candidates' => $cand, 'l2' => $l2, 'l2_people' => qab_quick_l2_people($db),
            'ptypes' => $pts, 'depts' => $depts, 'people' => $ppl];
}

/**
 * 異常現象文字的「不可移除底稿」規則（2026-09-24 使用者交辦）：自動開立時寫入的那句話
 * （如「報工發現不良」）只能在後面補充說明，不可以被整段換掉或刪掉。
 * @param string $newText 準備要存進去的新文字
 * @param ?string $base 該單的 auto_phenomenon_base；null／空字串＝沒有這個限制（人工開單或舊資料）
 * @throws Exception 新文字沒有包含底稿時
 */
function qab_phenomenon_check_base(string $newText, ?string $base): void
{
    $base = trim((string)$base);
    if ($base === '') return;
    if (mb_strpos($newText, $base) === false) {
        throw new Exception('自動產生的異常現象文字「' . $base . '」不可移除，請用新增文字的方式補充說明');
    }
}

/**
 * 管理員「代填代簽」解鎖——2026-09-24 使用者拍板：驗一次操作確認密碼之後，一段時間內
 * 可以連續代填/代簽這張單的多個項目，不必每個動作都再輸入一次密碼（與 order_track 的
 * 客戶欄解鎖 `ot_client_unlock_*` 同一套做法、同樣 30 分鐘）。逐張單各自解鎖，不是全站一次解鎖。
 */
function qab_admin_unlock_mark(int $uid, int $orderId): void
{
    if (!isset($_SESSION['qab_admin_unlock']) || !is_array($_SESSION['qab_admin_unlock'])) $_SESSION['qab_admin_unlock'] = [];
    $_SESSION['qab_admin_unlock'][$uid . ':' . $orderId] = time();
}
function qab_admin_unlock_valid(int $uid, int $orderId): bool
{
    $k = $uid . ':' . $orderId;
    $t = $_SESSION['qab_admin_unlock'][$k] ?? 0;
    if (!$t) return false;
    if (time() - (int)$t > QAB_ADMIN_UNLOCK_TTL) { unset($_SESSION['qab_admin_unlock'][$k]); return false; }
    return true;
}

/* ─────────────────────────────────────────────────────────────
   權限
   使用者拍板（2026-09-18）：扣款的填寫與核准＝「部門綁定＋角色並用」。
   部門綁定走 org_role_lib（生管部門／業務部門／會計部門），角色走本模組 role_code。
   ───────────────────────────────────────────────────────────── */
function qab_user_role_codes(PDO $db, int $uid): array
{
    static $cache = [];
    if (isset($cache[$uid])) return $cache[$uid];
    $codes = [];
    try {
        $st = $db->prepare("SELECT DISTINCT r.role_code FROM user_roles ur JOIN roles r ON r.role_id=ur.role_id WHERE ur.user_id=?");
        $st->execute([$uid]);
        $codes = array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
    } catch (Throwable $e) {}
    try {
        $st = $db->prepare("SELECT DISTINCT rf.feature_code FROM user_roles ur JOIN role_features rf ON rf.role_id=ur.role_id WHERE ur.user_id=?");
        $st->execute([$uid]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $f) $codes[] = (string)$f;
    } catch (Throwable $e) {}
    return $cache[$uid] = array_values(array_unique($codes));
}

function qab_user_dept_ids(PDO $db, int $uid): array
{
    static $cache = [];
    if (isset($cache[$uid])) return $cache[$uid];
    $out = [];
    try {
        $st = $db->prepare("SELECT department_id FROM user_department_position_map WHERE user_id=?");
        $st->execute([$uid]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $d) if ($d !== null) $out[] = (int)$d;
    } catch (Throwable $e) {}
    return $cache[$uid] = array_values(array_unique($out));
}

/** 這個人是不是屬於某個組織角色綁定的部門（含下轄） */
function qab_in_org_dept(PDO $db, int $uid, string $key): bool
{
    require_once __DIR__ . '/org_role_lib.php';
    $ids = eg_org_dept_ids($db, $key);
    if (!$ids) return false;
    foreach (qab_user_dept_ids($db, $uid) as $d) if (in_array($d, $ids, true)) return true;
    return false;
}

function qab_perms(PDO $db, int $uid): array
{
    $none = ['uid' => 0, 'name' => '', 'isAdmin' => false, 'canView' => false, 'canCreate' => false,
             'canAdmin' => false, 'canDecide' => false, 'canGm' => false,
             'canDeductFill' => false, 'canDeductApprove' => false, 'canQcSign' => false, 'canQcNotify' => false,
             'canBackfill' => false];
    if ($uid <= 0) return $none;
    $st = $db->prepare("SELECT id, user_cname, user_uname, state, user_status FROM `user` WHERE id=?");
    $st->execute([$uid]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u) return $none;
    if ((int)$u['state'] === 0 || (int)$u['user_status'] === 90) return $none;   // 離職／特殊帳號 fail-closed

    $codes = qab_user_role_codes($db, $uid);
    $has = function (array $c) use ($codes) { return (bool)array_intersect($c, $codes); };
    $isAdmin = $uid === 1 || $has(['admin', 'superadmin']);

    $canAdmin = $isAdmin || $has(['qab_admin']);
    // 品管的「管理檢驗設定」本來就是這張單的主辦，不必再多指派一個角色
    $canCreate = $canAdmin || $has(['qab_fill', 'qc_manage_settings', 'qc_fill_inspection'])
                 || qab_in_org_dept($db, $uid, 'qc_dept') || qab_in_org_dept($db, $uid, 'sales_dept');
    $canDecide = $canAdmin || $has(['qab_decide', 'qa_disposition_reply']) || qab_user_in_decider($db, $uid, 'decider');
    // 最高決策者：組織角色的最高核准人員，或管理員在設定裡登記的部門職稱
    // 最終決策者一律吃全站統一綁定（org_role_setting.php 的「最高核准人員」）＋其代理人；
    // qab_gm 角色只是給特殊情況補授權用，本模組**不再**自己設定一份最高決策者名單
    // 刻意**不含** canAdmin：異常單管理員不等於總經理，讓模組管理員也能蓋最終裁示，
    // 等於把「最高決策者由全站統一綁定」這件事整個架空。管理員要補的是歷史單，那條路走 canBackfill。
    // 2026-09-29：最終裁示改成「管理員指定的部門＋職級門檻，該範圍內的主管任何一位都可以簽」，
    // 沒設定部門時仍是原本的全站最高核准人員——兩種都由 qab_gm_can() 一處判定（鐵律4）。
    $canGm = $isAdmin || $has(['qab_gm']) || qab_gm_can($db, $uid);
    $canDeductFill = $canAdmin || $has(['qab_deduct_fill'])
                     || qab_in_org_dept($db, $uid, 'pm_dept') || qab_in_org_dept($db, $uid, 'sales_dept');
    $canDeductApprove = $canAdmin || $has(['qab_deduct_approve']) || qab_in_org_dept($db, $uid, 'acc_dept');
    $canQcSign = $canAdmin || $has(['qab_fill', 'qc_manage_settings', 'qc_fill_inspection']) || qab_in_org_dept($db, $uid, 'qc_dept');
    // 自動開立異常單的通知名單成員——這是管理員逐人指定的名單（不是整個品管部門），
    // 在原異常現象加註說明、標記「已確認」讓單子可以送決策，用的就是這個權限（與 canQcSign 是不同用途）
    $canQcNotify = $canAdmin || qab_in_auto_qc_notify($db, $uid);
    $canView = $canCreate || $canDecide || $canGm || $canDeductFill || $canDeductApprove || $canQcNotify
               || in_array($uid, qab_cause_extra_users($db), true) || $has(['qab_cause_edit'])
               || $has(['qab_view', 'qc_view_readonly', 'ncr_view', 'ncr_admin']);

    return ['uid' => $uid, 'name' => (string)($u['user_cname'] ?: $u['user_uname']),
            'isAdmin' => $isAdmin, 'canAdmin' => $canAdmin, 'canView' => $canView, 'canCreate' => $canCreate,
            'canDecide' => $canDecide, 'canGm' => $canGm,
            'canDeductFill' => $canDeductFill, 'canDeductApprove' => $canDeductApprove, 'canQcSign' => $canQcSign,
            'canQcNotify' => $canQcNotify,
            // 補資料（指定補章人員與印章日期）刻意只給「異常單管理員」——使用者定調：這個功能只有異常單有
            'canBackfill' => $canAdmin];
}

/**
 * 這個人看不看得到「這一張」單。
 * canView 是模組層的一般檢視權，但**被徵詢意見的人多半是完全沒有本模組角色的一般同仁**——
 * 只看 canView 的話，通知點進來會被擋在門外、整個徵詢流程就斷了。
 * 所以再放行「跟這張單有關的人」：開單人／共同編輯者／被徵詢的本人或該部門的人／追蹤人。
 */
function qab_can_view_order(PDO $db, array $perms, int $orderId): bool
{
    if (!empty($perms['canView'])) return true;
    $uid = (int)($perms['uid'] ?? 0);
    if ($uid <= 0 || $orderId <= 0) return false;

    $st = $db->prepare("SELECT created_by FROM qa_abnormal_order WHERE id=?");
    $st->execute([$orderId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return false;
    if ((int)$row['created_by'] === $uid) return true;

    if (function_exists('eg_qa_user_is_order_editor') && eg_qa_user_is_order_editor($db, $orderId, $uid)) return true;

    $myDepts = qab_user_dept_ids($db, $uid);
    $st = $db->prepare("SELECT dept_id, user_id FROM qa_abnormal_order_flow WHERE abnormal_order_id=?");
    $st->execute([$orderId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $f) {
        if ((int)$f['user_id'] === $uid) return true;
        if ((int)$f['user_id'] === 0 && in_array((int)$f['dept_id'], $myDepts, true)) return true;
    }
    try {
        $st = $db->prepare("SELECT 1 FROM qa_abnormal_follower WHERE abnormal_order_id=? AND user_id=? LIMIT 1");
        $st->execute([$orderId, $uid]);
        if ($st->fetchColumn()) return true;
    } catch (Throwable $e) {}
    // 被通知回填「報廢補做／不補」的業務人員（多半沒有本模組角色，不放行就點不進通知）
    try {
        $st = $db->prepare("SELECT notify_uids FROM qab_remake WHERE order_id=?");
        $st->execute([$orderId]);
        $u = json_decode((string)$st->fetchColumn(), true);
        if (is_array($u) && in_array($uid, array_map('intval', $u), true)) return true;
    } catch (Throwable $e) {}
    return false;
}

/** 這個人能不能改這張單的「填寫區」（表頭、現象、原因分類、量測值…） */
function qab_can_edit_form(PDO $db, array $perms, array $order): bool
{
    if (!empty($order['is_closed'])) return $perms['isAdmin'] || $perms['canAdmin'];
    if ($perms['canAdmin']) return true;
    if ((int)($order['created_by'] ?? 0) === (int)$perms['uid']) return true;
    if (function_exists('eg_qa_user_is_order_editor') && eg_qa_user_is_order_editor($db, (int)$order['id'], (int)$perms['uid'])) return true;
    return $perms['canCreate'] && $perms['canDecide'];   // 有決策權的主管也可以補正內容
}

/* ─────────────────────────────────────────────────────────────
   異常單類別（IQC／FQC／製程不良／客訴／退貨…；管理員維護）
   清單依類別分開顯示；類別還決定「這一類一定要綁什麼」（製令／客退單／客戶，見 qab_cat_binds）
   以及可選的「異常單號後綴詞」（例 -IR）。
   **不要用名稱判定任何行為**：報工NG自動開立歸哪一類看 is_pm_auto 旗標，
   管理員把分類改名時行為才不會整個失效（鐵律4，與 qa_option 同一條規則）。
   ───────────────────────────────────────────────────────────── */
/** 分類清單；$activeOnly=false 時連停用的一起回（設定頁與舊單顯示用） */
function qab_cats(PDO $db, bool $activeOnly = true): array
{
    $sql = "SELECT cat_id, name, suffix, is_pm_auto, qc_auto_ship, qc_auto_internal, qc_auto_external,
                   need_bom, need_ir, need_client, sort_order, is_active
            FROM qa_abnormal_cat";
    if ($activeOnly) $sql .= " WHERE is_active=1";
    $sql .= " ORDER BY sort_order, cat_id";
    $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['cat_id']      = (int)$r['cat_id'];
        $r['suffix']      = (string)($r['suffix'] ?? '');
        $r['is_pm_auto']  = (int)$r['is_pm_auto'];
        $r['qc_auto_ship']     = (int)$r['qc_auto_ship'];
        $r['qc_auto_internal'] = (int)$r['qc_auto_internal'];
        $r['qc_auto_external'] = (int)$r['qc_auto_external'];
        $r['need_bom']    = (int)$r['need_bom'];
        $r['need_ir']     = (int)$r['need_ir'];
        $r['need_client'] = (int)$r['need_client'];
        $r['sort_order']  = (int)$r['sort_order'];
        $r['is_active']   = (int)$r['is_active'];
        $r['bind_label']  = qab_cat_bind_label($r);
    }
    unset($r);
    return $rows;
}

/**
 * 這個分類的單一定要綁什麼——**全站唯一實作**（開單、表頭存檔、畫面提示都走這一支）。
 *
 * 2026-10-02 使用者交辦的規則：IQC／FQC／製程不良＝綁製令、客訴＝綁客戶、退貨＝綁客退單＋製令。
 * 但**判定一律看旗標不比對名稱**（鐵律4）：旗標是管理員在「設定 → 異常單分類」逐分類勾的，
 * 改名或自己新增分類都照樣有效。
 *
 * 三個旗標都沒勾時回 'legacy'=true＝**沿用 2026-10-02 之前的舊規則**（製令或客退單任一即可）。
 * 這條退路一定要留：2026-09-29 之前建立的單分類是 NULL，而管理員也可能自己新增一個
 * 「不想強制綁任何東西」的分類，硬要求反而會讓既有的單連改個日期都存不回去。
 *
 * @param array|int|null $cat 分類列（qab_cats 的一列）或 cat_id；null／查不到一律回 legacy
 * @return array ['bom'=>bool,'ir'=>bool,'client'=>bool,'legacy'=>bool,'name'=>string]
 */
function qab_cat_binds(PDO $db, $cat): array
{
    $row = null;
    if (is_array($cat)) {
        $row = $cat;
    } elseif ((int)$cat > 0) {
        $map = qab_cat_map($db);
        $row = $map[(int)$cat] ?? null;
    }
    if (!$row) return ['bom' => false, 'ir' => false, 'client' => false, 'legacy' => true, 'name' => ''];
    $b = !empty($row['need_bom']);
    $i = !empty($row['need_ir']);
    $c = !empty($row['need_client']);
    return ['bom' => $b, 'ir' => $i, 'client' => $c, 'legacy' => (!$b && !$i && !$c),
            'name' => (string)($row['name'] ?? '')];
}

/** 綁定規則的一句話說明（設定頁、開單跳窗、表頭提示共用同一份文字，不要各寫一次） */
function qab_cat_bind_label(array $catRow): string
{
    $n = [];
    if (!empty($catRow['need_bom']))    $n[] = '製令';
    if (!empty($catRow['need_ir']))     $n[] = '客退單';
    if (!empty($catRow['need_client'])) $n[] = '客戶';
    return $n ? ('一定要綁' . implode('＋', $n)) : '不強制綁定（製令或客退單任一即可）';
}

/**
 * 客戶主檔查一筆（分類為「客訴」這種只綁客戶的單要用）。
 * @return array|null ['id'=>string,'name'=>string]；查不到回 null
 */
function qab_client_by_id(PDO $db, ?string $clientId): ?array
{
    $clientId = trim((string)$clientId);
    if ($clientId === '') return null;
    // 客戶編號是 char(11) 文字（C2005、T2001…），**不可以 intval**（記憶 client_quarter_lib 同一條）
    $st = $db->prepare("SELECT customer_id, customer FROM customer_list WHERE customer_id=? LIMIT 1");
    $st->execute([$clientId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? ['id' => (string)$r['customer_id'], 'name' => (string)$r['customer']] : null;
}

/** cat_id => 該列（含停用；舊單指到已停用的分類時畫面才不會變空白） */
function qab_cat_map(PDO $db): array
{
    $out = [];
    foreach (qab_cats($db, false) as $r) $out[$r['cat_id']] = $r;
    return $out;
}

/** 報工NG累積自動開立的單要歸到哪一類（旗標判定，查不到回 null＝維持未分類） */
function qab_cat_auto_pm(PDO $db): ?int
{
    foreach (qab_cats($db, true) as $r) if ($r['is_pm_auto']) return $r['cat_id'];
    return null;
}

/** 線上檢驗NG自動開立的三種情境代碼 → 旗標欄名、人看得懂的說明文字（唯一對照表，開單判定與
 *  設定頁驗證訊息都查這裡，不要各自寫一份）。2026-10-07 使用者定案的業務規則：
 *    ship     － insp_kind='SHIP'（出貨檢驗）
 *    internal － 非出貨檢驗，該製程站登記的廠商是廠內加工廠商(maker_list.internal=1)，或完全沒登記廠商
 *    external － 非出貨檢驗，該製程站登記的廠商不是廠內（外包）
 */
function qab_qc_auto_scope_map(): array
{
    return [
        'ship'     => ['col' => 'qc_auto_ship',     'label' => '出貨檢驗（FQC）'],
        'internal' => ['col' => 'qc_auto_internal', 'label' => '廠內製程（無廠商或廠內加工）'],
        'external' => ['col' => 'qc_auto_external', 'label' => '外包廠商（IQC）'],
    ];
}

/** 這個情境代碼目前設定歸入哪一類（旗標判定，查不到回 null，呼叫端自行決定要不要擋下）。
 *  刻意不讓使用者在開單當下挑——2026-10-07 使用者更正：判定要全自動，不要讓品管自己選。 */
function qab_cat_auto_qc_resolve(PDO $db, string $scope): ?int
{
    $map = qab_qc_auto_scope_map();
    if (!isset($map[$scope])) return null;
    $col = $map[$scope]['col'];
    foreach (qab_cats($db, true) as $r) if (!empty($r[$col])) return (int)$r['cat_id'];
    return null;
}

/** 這個分類的單號後綴詞（沒有分類或沒設定後綴一律回空字串） */
function qab_cat_suffix(PDO $db, ?int $catId): string
{
    $catId = (int)$catId;
    if ($catId <= 0) return '';
    $map = qab_cat_map($db);
    return isset($map[$catId]) ? (string)$map[$catId]['suffix'] : '';
}

/**
 * 把單號的後綴切掉，只留本體 Q+民國年3碼+MMDD+流水3碼（11 碼）。
 * 換分類時要換後綴，**本體（含流水號）一律不變**——單號會被印在紙本上、
 * 也會被別的單據拿去對帳，重新配一個流水號等於換成另一張單。
 */
function qab_order_no_base(string $no): string
{
    return preg_match('/^(Q\d{3}\d{4}\d{3})/', $no, $m) ? $m[1] : $no;
}

/* ─────────────────────────────────────────────────────────────
   編號
   ───────────────────────────────────────────────────────────── */
/**
 * 配一個新的異常單號。流水號**全日共用一組**（不分分類），分類的後綴詞直接接在後面，
 * 所以同一天不會出現兩張本體相同的單，加不加後綴都分得出是哪一張。
 * 取流水號時**不可以用 substr(-3)**：有後綴之後最後三碼是後綴不是流水號。
 */
function qab_next_order_no(PDO $db, ?string $ymd = null, string $suffix = ''): string
{
    $ts = $ymd ? strtotime($ymd) : time();
    $roc = (int)date('Y', $ts) - 1911;
    $prefix = 'Q' . str_pad((string)$roc, 3, '0', STR_PAD_LEFT) . date('md', $ts);
    $pos = strlen($prefix) + 1;                 // 本體長度固定，直接取 prefix 後面那三碼
    $st = $db->prepare("SELECT MAX(CAST(SUBSTRING(abnormal_order_no, $pos, 3) AS UNSIGNED))
                          FROM qa_abnormal_order WHERE abnormal_order_no LIKE ?");
    $st->execute([$prefix . '%']);
    $seq = (int)$st->fetchColumn() + 1;
    return $prefix . str_pad((string)$seq, 3, '0', STR_PAD_LEFT) . $suffix;
}

/**
 * 分類改了之後同步單號的後綴詞（本體不動）。
 * **已結案的單不改**——那張紙已經印出去了，事後換號碼只會對不起來。
 * 回傳新的單號；沒有變動時回 null。
 */
function qab_order_no_sync_suffix(PDO $db, int $orderId, ?int $catId): ?string
{
    $st = $db->prepare("SELECT abnormal_order_no, is_closed FROM qa_abnormal_order WHERE id=?");
    $st->execute([$orderId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row || (int)$row['is_closed'] === 1) return null;
    $cur = (string)$row['abnormal_order_no'];
    $new = qab_order_no_base($cur) . qab_cat_suffix($db, $catId);
    if ($new === $cur) return null;
    // 理論上不會撞（本體是唯一的），真的撞到就維持原號不動，不要讓存檔整個失敗
    $c = $db->prepare("SELECT 1 FROM qa_abnormal_order WHERE abnormal_order_no=? AND id<>?");
    $c->execute([$new, $orderId]);
    if ($c->fetchColumn()) return null;
    $db->prepare("UPDATE qa_abnormal_order SET abnormal_order_no=? WHERE id=?")->execute([$new, $orderId]);
    return $new;
}

/**
 * 配發報廢單號：F + 民國年3碼 + MMDD + 流水3碼（例 F1150918001）。
 * 與 car_alloc_numbers 同一套做法：INSERT IGNORE 建當日列 + SELECT … FOR UPDATE 鎖住配號，杜絕並發撞號。
 */
function qab_scrap_alloc(PDO $db, ?string $ymd = null): string
{
    $ts = $ymd ? strtotime($ymd) : time();
    $dateSql = date('Y-m-d', $ts);
    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        $db->prepare("INSERT IGNORE INTO qa_scrap_seq (seq_date,last_no) VALUES (?,0)")->execute([$dateSql]);
        $sel = $db->prepare("SELECT last_no FROM qa_scrap_seq WHERE seq_date=? FOR UPDATE");
        $sel->execute([$dateSql]);
        $next = (int)$sel->fetchColumn() + 1;
        $db->prepare("UPDATE qa_scrap_seq SET last_no=? WHERE seq_date=?")->execute([$next, $dateSql]);
        if ($own) $db->commit();
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    $roc = (int)date('Y', $ts) - 1911;
    return 'F' . str_pad((string)$roc, 3, '0', STR_PAD_LEFT) . date('md', $ts) . str_pad((string)$next, 3, '0', STR_PAD_LEFT);
}

/**
 * 取消結案後修改決策，若最終決策不再是報廢，就正式收回「暫時保留」的報廢單號（2026-09-24 使用者拍板）。
 * 只有已經配過號（scrap_no 有值）且目前最終決策已經不含報廢才動作；還是報廢就不動——
 * 號碼一直保留是刻意的（配出去後可能已經被別的單據引用，改口徑又改回去不該讓號碼一直換）。
 * 只有 save_disposition／save_gm 這兩個會改變「最終決策」的動作才需要呼叫，其餘動作不影響最終決策。
 * @return string 被收回的單號；沒有動作則回傳空字串（方便呼叫端判斷要不要寫紀錄）
 */
/**
 * 決策不再是報廢（例如改成轉呈）、也沒有勾扣款時，撤回當初報廢自動帶入的扣款資料：
 * 製程金額列、扣款數量。只在「還沒人確認過」時才動（沒有手動「其他」列、沒填通知扣款單號、
 * 生管／會計都還沒簽），生管已經開始處理的單一律不碰。回傳撤回的列數，0＝沒動。
 */
function qab_deduct_withdraw(PDO $db, int $id): int
{
    try {
        $o = qab_order($db, $id);
        if (!$o || !empty($o['final']['is_scrap']) || !empty($o['gm_deduct'])) return 0;
        if (trim((string)($o['deduct_notify_no'] ?? '')) !== '' || !empty($o['deduct_pm_at']) || !empty($o['deduct_appr_at']) || !empty($o['deduct_exec'])) return 0;
        $oth = $db->prepare("SELECT COUNT(*) FROM qa_abnormal_deduct WHERE order_id=? AND kind<>'process'");
        $oth->execute([$id]);
        if ((int)$oth->fetchColumn() > 0) return 0;
        $del = $db->prepare("DELETE FROM qa_abnormal_deduct WHERE order_id=? AND kind='process'");
        $del->execute([$id]);
        $n = $del->rowCount();
        $db->prepare("UPDATE qa_abnormal_order SET deduct_qty=NULL, deduct_unit_amt=NULL WHERE id=?")->execute([$id]);
        if ($n > 0) {
            $db->prepare("INSERT INTO qa_abnormal_edit_log (abnormal_order_id, action, reason, before_json, after_json, changed_by, changed_at) VALUES (?,?,?,?,?,NULL,NOW())")
               ->execute([$id, 'deduct_withdraw', '決策不再是報廢，撤回自動帶入的扣款資料', $n . ' 列製程扣款', '']);
        }
        return $n;
    } catch (Throwable $e) { error_log('qab_deduct_withdraw: ' . $e->getMessage()); return 0; }
}

function qab_scrap_no_sync(PDO $db, int $id): string
{
    $o = qab_order($db, $id);
    if (!$o) return '';
    $scrapNo = (string)($o['scrap_no'] ?? '');
    // 2026-11-02：決策含報廢且扣款數量還沒填 → 自動帶入品管填的異常總數（已填過的不覆蓋）
    if (!empty($o['final']['is_scrap']) && ($o['deduct_qty'] === null || $o['deduct_qty'] === '') && (int)($o['abn_total_qty'] ?? 0) > 0) {
        $db->prepare("UPDATE qa_abnormal_order SET deduct_qty=? WHERE id=? AND deduct_qty IS NULL")->execute([(int)$o['abn_total_qty'], $id]);
    }
    if (!empty($o['final']['is_scrap'])) {
        // 2026-11-02：決策報廢時自動帶入製程扣款金額（已經有製程列的單不覆蓋，生管改過的勾選與金額不會被洗掉）
        try {
            $hasProc = (int)$db->query("SELECT COUNT(*) FROM qa_abnormal_deduct WHERE order_id=" . (int)$id . " AND kind='process'")->fetchColumn();
            if (!$hasProc && !empty($o['bom_list'])) qab_deduct_autofill_apply($db, $id, (int)($o['disp_decided_by'] ?: $o['gm_decided_by'] ?: 0));
        } catch (Throwable $e) { error_log('qab deduct autofill: ' . $e->getMessage()); }
        qab_notify_deduct_fill($db, $o);
    } else {
        qab_deduct_withdraw($db, $id);   // 不再是報廢：撤回自動帶入、還沒人確認的扣款資料
    }
    // 判定報廢 → 請業務回填補做／不補；改回非報廢 → 尚未回覆的作廢（冪等，失敗不影響決策存檔）
    qab_remake_ensure($db, $id, (int)($o['disp_decided_by'] ?: $o['gm_decided_by'] ?: 0));
    if ($scrapNo === '' || !empty($o['final']['is_scrap'])) return '';
    $db->prepare("UPDATE qa_abnormal_order SET scrap_no=NULL, scrap_no_at=NULL WHERE id=?")->execute([$id]);
    return $scrapNo;
}

/**
 * 結案的唯一寫入邏輯（原本只有 QaAbnormal_API.php 的 case 'close' 一份；2026-09-24 拆分決策
 * 需要在同一個交易脈絡裡把母單與每張子單各自結案一次，抽出來共用，不要再各刻一份，否則
 * 「結案當下才配發報廐單號」這條規則遲早在某條路徑走鐘）。
 * $skipChecks=true 專供拆分流程使用——母單/子單在拆分當下就已經確定齊全（原因分類與相關單位意見
 * 都是拆分之前就完成的），不必再跑一次一般結案才需要的前置檢查。
 * 已經結案的單直接回傳現況，不重複動作（拆分時母單與子單都可能各自被呼叫到，需要是幂等的）。
 * @return ['scrap_no'=>string] 失敗一律丟例外，呼叫端自行決定要不要 catch
 */
/** 量測規格正規化＋算出合格上下限（前端送來的 lim 一律不採信，以規格重算） @return [specJson|null, lo|null, hi|null] */
function qab_measure_spec(array $m): array
{
    $sp = $m['spec'] ?? null;
    if (is_string($sp)) $sp = json_decode($sp, true);
    if (!is_array($sp)) return [null, (isset($m['lim_lo']) && is_numeric($m['lim_lo'])) ? (float)$m['lim_lo'] : null, (isset($m['lim_hi']) && is_numeric($m['lim_hi'])) ? (float)$m['lim_hi'] : null];
    $n = function ($v) { $v = trim((string)$v); return $v !== '' && is_numeric($v) ? (float)$v : null; };
    $type = (($sp['type'] ?? '') === 'OKNG') ? 'OKNG' : 'NUM';
    $mode = (($sp['mode'] ?? '') === 'RANGE') ? 'RANGE' : 'TOL';
    $out = ['mode' => $mode, 'type' => $type,
            'std' => mb_substr(trim((string)($sp['std'] ?? '')), 0, 20), 'up' => mb_substr(trim((string)($sp['up'] ?? '')), 0, 20), 'lo' => mb_substr(trim((string)($sp['lo'] ?? '')), 0, 20),
            'min' => mb_substr(trim((string)($sp['min'] ?? '')), 0, 20), 'max' => mb_substr(trim((string)($sp['max'] ?? '')), 0, 20)];
    $lo = $hi = null;
    if ($type === 'NUM') {
        if ($mode === 'RANGE') { $lo = $n($out['min']); $hi = $n($out['max']); }
        else { $b = $n($out['std']); if ($b !== null) { $lo = $b + ($n($out['lo']) ?? 0); $hi = $b + ($n($out['up']) ?? 0); } }
        if ($lo === null || $hi === null) { $lo = $hi = null; }
    }
    return [json_encode($out, JSON_UNESCAPED_UNICODE), $lo, $hi];
}

/**
 * 結案後會通知誰（結案確認畫面與實際發送共用同一支，兩邊不會對不起來）：
 *  ①開單人——只限線上檢驗2.0 自動開立的單（開單人＝那張檢驗單的檢驗人員）
 *  ②雙層快速決策單：已選裁決項目設定的通知部門／人員
 *  ③決策者在結案確認畫面額外加的人員（close_notify_extra）
 * @return array [['id'=>int,'name'=>string,'why'=>string,'fixed'=>bool], ...]
 */
function qab_close_notify_list(PDO $db, array $o, int $exceptUid = 0): array
{
    require_once __DIR__ . '/people_lib.php';
    $out = [];
    $add = function ($uid, $why, $fixed) use (&$out) {
        $uid = (int)$uid;
        if ($uid <= 0) return;
        if (isset($out[$uid])) { if (strpos($out[$uid]['why'], $why) === false) $out[$uid]['why'] .= '、' . $why; if ($fixed) $out[$uid]['fixed'] = true; return; }
        $out[$uid] = ['id' => $uid, 'name' => '', 'why' => $why, 'fixed' => $fixed];
    };
    if (!empty($o['auto_opened']) && (int)($o['src_qc_form_id'] ?? 0) > 0) $add($o['created_by'], '開單人（檢驗人員）', true);
    if (!empty($o['quick_mode'])) {
        $c = qab_quick_cfg($db);
        $optMap = qab_option_map($db);
        $raw = qab_setting_get($db, 'quick_cfg', []);
        $stored = [];
        foreach ((array)($raw['actions'] ?? []) as $ra) $stored[(string)($ra['key'] ?? '')] = (int)($ra['opt_id'] ?? 0);
        $chosen = array_merge((array)($o['disp_ids'] ?? []), (array)($o['gm_ids'] ?? []));
        foreach ($c['actions'] as $a) {
            if (!$a['active']) continue;
            foreach ($chosen as $oi) {
                $oi = (int)$oi;
                if (!isset($optMap[$oi])) continue;
                if (($stored[$a['key']] ?? 0) === $oi || ($optMap[$oi]['name'] === $a['name'] && (int)$optMap[$oi]['is_scrap'] === (int)$a['is_scrap'])) {
                    foreach ($a['notify_users'] as $u) $add($u, '裁決「' . $a['name'] . '」通知對象', true);
                    foreach ($a['notify_depts'] as $d) foreach (eg_people_list($db, ['dept_ids' => [(int)$d]]) as $p) $add($p['id'], '裁決「' . $a['name'] . '」通知部門', true);
                    break;
                }
            }
        }
    }
    $extra = json_decode((string)($o['close_notify_extra'] ?? '[]'), true);
    foreach ((array)$extra as $u) $add($u, '決策者加入', false);
    if ($exceptUid > 0) unset($out[$exceptUid]);
    if ($out) {
        $in = implode(',', array_map('intval', array_keys($out)));
        foreach ($db->query("SELECT id, user_cname FROM `user` WHERE id IN ($in)")->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['id']]['name'] = (string)$r['user_cname'];
    }
    return array_values($out);
}

/** 結案後實際發送通知（失敗不影響結案）。2026-12-30 使用者定案：「已結案」知會不再發送。 */
function qab_close_notify_send(PDO $db, int $id, int $actorUid): void
{
    return;
    try {
        $o = qab_order($db, $id);
        if (!$o) return;
        $list = qab_close_notify_list($db, $o, $actorUid);
        if (!$list) return;
        $no = (string)$o['abnormal_order_no'];
        $fin = implode('、', (array)($o['final']['names'] ?? []));
        qab_quick_notify($db, $id, array_column($list, 'id'), '品質異常單已結案：' . $no,
            '異常單 ' . $no . ' 已結案' . ($fin !== '' ? '（最終處置：' . $fin . '）' : '') . '。', $actorUid);
    } catch (Throwable $e) { error_log('qab_close_notify_send: ' . $e->getMessage()); }
}

function qab_close_order(PDO $db, int $id, int $uid, bool $skipChecks = false): array
{
    $o = qab_order($db, $id);
    if (!$o) throw new Exception('找不到這張異常單');
    if (!empty($o['is_closed'])) return ['scrap_no' => (string)($o['scrap_no'] ?? '')];
    if (!$skipChecks) {
        if (!$o['cause_ids']) throw new Exception('結案前請先勾選「異常原因分類」');
        $gmL = qab_gm_label($db);
        if (!$o['disp_ids'] && !$o['gm_ids']) throw new Exception('結案前請先完成「異常處置方式」或「' . $gmL . '裁示」');
        if (!empty($o['need_gm'])) throw new Exception('已勾「整批轉呈' . $gmL . '裁示」，要等最終裁示完成才能結案');
        foreach ($o['rounds'] as $r) if (!in_array($r['status'] ?? '', ['Returned', 'Voided'], true)) throw new Exception('還有單位尚未回覆，請等回覆或先取消該輪徵詢');
    }
    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        $scrapNo = (string)($o['scrap_no'] ?? '');
        if ($o['final']['is_scrap'] && $scrapNo === '') {
            $scrapNo = qab_scrap_alloc($db, (string)($o['fill_date'] ?: date('Y-m-d')));
            $db->prepare("UPDATE qa_abnormal_order SET scrap_no=?, scrap_no_at=NOW() WHERE id=?")->execute([$scrapNo, $id]);
        }
        $db->prepare("UPDATE qa_abnormal_order SET is_closed=1, closed_at=NOW(), closed_by=?, updated_by=?, updated_at=NOW() WHERE id=?")
           ->execute([$uid, $uid, $id]);
        if ($own) $db->commit();
    } catch (Throwable $e) { if ($own && $db->inTransaction()) $db->rollBack(); throw $e; }
    qab_retire_pending_notices($db, $id, 'gm', $uid);   // 結案＝所有待決策／待裁示通知都已無意義
    qab_retire_pending_notices($db, $id, 'closed', $uid);   // 其餘舊通知（逾期未處理等）一併收回，只顯示最新的已結案狀態
    if ($scrapNo !== '') qab_remake_ensure($db, $id, $uid);   // 拆分出來的報廢子單在這裡才第一次被判定（冪等）
    return ['scrap_no' => $scrapNo];
}

/**
 * 依決策數量拆單時，子單的建立方式——複製母單的表頭／責任單位等欄位，唯一實作，不要再另外拼一次 INSERT。
 * ng_qty 直接填分配到的數量（不是母單整批的量），這也是子單能天生套用既有報廐數量統計
 * （qab_bom_scrap_rows() 等）而不必改任何下游程式的關鍵。
 */
function qab_clone_for_split(PDO $db, array $parent, string $childNo, int $qty): int
{
    $db->prepare("INSERT INTO qa_abnormal_order
        (abnormal_order_no, source_type, source_id, occurrence_date, fill_date, found_unit,
         ir_id, ir_no, bom_no, client_id, client_name, part_no, part_d_id, batch_qty, insp_qty, ng_qty,
         abnormal_phenomenon, defect_detail, qa_ps, created_by, created_at, surcharge_rate,
         resp_process_no, responsible_vendor_id, resp_is_internal, responsible_unit,
         resp_vendor_manual, resp_process_manual, pm_report_id, decider_cfg_id, cat_id, cause_note, parent_order_id)
        SELECT ?, source_type, source_id, occurrence_date, fill_date, found_unit,
               ir_id, ir_no, bom_no, client_id, client_name, part_no, part_d_id, batch_qty, insp_qty, ?,
               abnormal_phenomenon, defect_detail, qa_ps, created_by, NOW(), surcharge_rate,
               resp_process_no, responsible_vendor_id, resp_is_internal, responsible_unit,
               resp_vendor_manual, resp_process_manual, pm_report_id, decider_cfg_id, cat_id, cause_note, id
        FROM qa_abnormal_order WHERE id=?")
        ->execute([$childNo, $qty, (int)$parent['id']]);
    $cid = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO qa_abnormal_resp (order_id, dept_id, user_id)
                  SELECT ?, dept_id, user_id FROM qa_abnormal_resp WHERE order_id=?")
       ->execute([$cid, (int)$parent['id']]);
    return $cid;
}

/**
 * 決策存檔（主管處置或總經理裁示）的唯一寫入路徑——取代原本 save_disposition／save_gm 直接 UPDATE。
 * $items 只有一筆＝完全比照拆分之前的行為，就地更新這張單，不拆分（絕大多數單都走這條）。
 * $items 超過一筆＝依數量拆成好幾張子單（唯一觸發拆分的地方，2026-09-24 使用者交辦）：
 *   - 各項數量加總必須等於 ng_qty，否則不准存
 *   - 報廐（is_scrap）選項可以另外帶 deduct_qty（其中要扣款的數量，≤該項的數量），
 *     直接帶進子單「扣款確認」的數量欄，不必開子單再手動填一次
 *   - 拆分出來的子單建立當下直接自動結案（含報廐子單當場配發報廐單號）；母單同時清空自己的
 *     決策並跟著一起結案——母單不再自己背「最終決策」，改由子單各自承擔（qab_final() 對母單
 *     自然回傳 is_scrap=false，不會被 qab_bom_scrap_rows() 重複算進報廐量）
 *   - 「轉總經理裁示」是整批同進退（escalate_gm 開關），不支援部分轉呈——disp 與 gm 兩層
 *     只會有其中一層在做「這批NG最終怎麼處置」的拆分，另一層維持空白
 * $extra 只在 which='gm' 時用得到：gm_deduct（扣款勾選）、capa_order_no（矯正單號）、gm_by_deputy（代簽）
 * @return ['order'=>更新後的母單, 'children'=>[新建子單id...], 'released_scrap_no'=>string]
 */
function qab_save_decision(PDO $db, int $id, string $which, array $items, string $note, int $signBy, string $signAt,
                            int $actorUid, array $extra = []): array
{
    if (!in_array($which, ['disp', 'gm'], true)) throw new Exception('不支援的決策類型');
    $o = qab_order($db, $id);
    if (!$o) throw new Exception('找不到這張異常單');
    if (!empty($o['is_closed'])) throw new Exception('已結案，不可再修改');
    $optMap = qab_option_map($db);
    $items = array_values($items);
    if (!$items) throw new Exception('請至少勾選一項');
    $seen = [];
    foreach ($items as $it) {
        $oi = (int)($it['opt_id'] ?? 0);
        if (!isset($optMap[$oi]) || $optMap[$oi]['kind'] !== $which) throw new Exception('選到的選項不存在，請重新整理頁面');
        if (isset($seen[$oi])) throw new Exception('同一個選項不可以重複勾選');
        $seen[$oi] = 1;
    }
    $noteCol = $which === 'disp' ? 'disposition_note' : 'gm_note';
    $byCol   = $which === 'disp' ? 'disp_decided_by'  : 'gm_decided_by';
    $atCol   = $which === 'disp' ? 'disp_decided_at'  : 'gm_decided_at';
    $noteVal = trim($note) !== '' ? mb_substr($note, 0, 2000) : null;
    $byVal   = $signBy ?: $actorUid;
    $atVal   = $signAt !== '' ? $signAt : (string)$db->query('SELECT NOW()')->fetchColumn();   // 取資料庫時間（PHP 是 UTC，date() 會差 8 小時）

    // 只選一項＝不拆分，就地更新
    if (count($items) === 1) {
        $oi = (int)$items[0]['opt_id'];
        $db->beginTransaction();
        try {
            $db->prepare("DELETE FROM qa_abnormal_opt WHERE order_id=? AND kind=?")->execute([$id, $which]);
            $db->prepare("INSERT IGNORE INTO qa_abnormal_opt (order_id,kind,opt_id) VALUES (?,?,?)")->execute([$id, $which, $oi]);
            $sql = "UPDATE qa_abnormal_order SET $noteCol=?, $byCol=?, $atCol=?, updated_by=?, updated_at=NOW()";
            $params = [$noteVal, $byVal, $atVal, $actorUid];
            if ($which === 'gm') {
                $sql .= ", gm_deduct=?, capa_order_no=?, gm_by_deputy=?";
                $params[] = !empty($extra['gm_deduct']) ? 1 : 0;
                $params[] = trim((string)($extra['capa_order_no'] ?? '')) !== '' ? mb_substr((string)$extra['capa_order_no'], 0, 20) : null;
                $params[] = !empty($extra['gm_by_deputy']) ? 1 : 0;
            }
            $sql .= " WHERE id=?"; $params[] = $id;
            $db->prepare($sql)->execute($params);
            $db->commit();
        } catch (Throwable $e) { $db->rollBack(); throw $e; }
        $released = qab_scrap_no_sync($db, $id);
        qab_retire_pending_notices($db, $id, $which, $actorUid);
        qab_void_pending_rounds($db, $id, $actorUid);
        return ['order' => qab_order($db, $id), 'children' => [], 'released_scrap_no' => $released];
    }

    // 選了多項＝拆分：先驗證數量
    $ngQty = (int)($o['ng_qty'] ?? 0);
    if ($ngQty <= 0) throw new Exception('要拆分之前請先填好不良數');
    $sum = 0; $normItems = [];
    foreach ($items as $it) {
        $oi = (int)$it['opt_id'];
        $qty = (int)($it['qty'] ?? 0);
        if ($qty <= 0) throw new Exception('勾選超過一項時，每一項都要填數量');
        $ded = null;
        if (!empty($optMap[$oi]['is_scrap']) && isset($it['deduct_qty']) && $it['deduct_qty'] !== '' && $it['deduct_qty'] !== null) {
            $ded = (float)$it['deduct_qty'];
            if ($ded < 0 || $ded > $qty) throw new Exception('報廐項目的扣款數量不可以大於該項的數量');
        }
        $sum += $qty;
        $normItems[] = ['opt_id' => $oi, 'qty' => $qty, 'deduct_qty' => $ded];
    }
    if ($sum !== $ngQty) throw new Exception("各項數量加總（{$sum}）必須等於不良數（{$ngQty}）");
    if (!$o['cause_ids']) throw new Exception('拆分之前請先勾選「異常原因分類」');
    foreach ($o['rounds'] as $r) if (!in_array($r['status'] ?? '', ['Returned', 'Voided'], true)) throw new Exception('還有單位尚未回覆，請等回覆或先取消該輪徵詢');

    $children = [];
    $db->beginTransaction();
    try {
        $seq = 1;
        foreach ($normItems as $it) {
            $childNo = $o['abnormal_order_no'] . '-' . $seq;
            $cid = qab_clone_for_split($db, $o, $childNo, $it['qty']);
            $db->prepare("INSERT IGNORE INTO qa_abnormal_opt (order_id,kind,opt_id) VALUES (?,?,?)")->execute([$cid, $which, $it['opt_id']]);
            foreach ($o['cause_ids'] as $catId) {
                $db->prepare("INSERT IGNORE INTO qa_abnormal_cause (order_id,cat_id) VALUES (?,?)")->execute([$cid, $catId]);
            }
            $csql = "UPDATE qa_abnormal_order SET $noteCol=?, $byCol=?, $atCol=?, updated_by=?, updated_at=NOW()";
            $cparams = [$noteVal, $byVal, $atVal, $actorUid];
            if ($it['deduct_qty'] !== null) { $csql .= ", deduct_qty=?"; $cparams[] = $it['deduct_qty']; }
            if ($which === 'gm') {
                $csql .= ", gm_deduct=?, capa_order_no=?, gm_by_deputy=?";
                $cparams[] = !empty($extra['gm_deduct']) ? 1 : 0;
                $cparams[] = trim((string)($extra['capa_order_no'] ?? '')) !== '' ? mb_substr((string)$extra['capa_order_no'], 0, 20) : null;
                $cparams[] = !empty($extra['gm_by_deputy']) ? 1 : 0;
            }
            $csql .= " WHERE id=?"; $cparams[] = $cid;
            $db->prepare($csql)->execute($cparams);
            qab_close_order($db, $cid, $actorUid, true);   // 子單建立當下直接自動結案（含報廐配號）
            $children[] = $cid;
            $seq++;
        }
        // 母單清空自己的決策（改由子單各自承擔），但仍記下是誰、什麼時候做的這次拆分決策，供追溯
        $db->prepare("DELETE FROM qa_abnormal_opt WHERE order_id=? AND kind IN ('disp','gm')")->execute([$id]);
        $db->prepare("UPDATE qa_abnormal_order SET $noteCol=?, $byCol=?, $atCol=?, updated_by=?, updated_at=NOW() WHERE id=?")
           ->execute([$noteVal, $byVal, $atVal, $actorUid, $id]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    qab_close_order($db, $id, $actorUid, true);   // 母單也一起結案（自己已無決策可待，不會配到報廐單號）
    qab_retire_pending_notices($db, $id, $which, $actorUid);
    qab_void_pending_rounds($db, $id, $actorUid);
    return ['order' => qab_order($db, $id), 'children' => $children, 'released_scrap_no' => ''];
}

/**
 * 異常單被刪除：這張單所有仍有效的通知（待決策／待裁示／扣款確認／補登廠商／回覆結果…）一併收回，
 * 免得別人的鈴鐺上還掛著一張已經不存在的單。QA_EDIT_REQ 的 ref_id 是「修改請求 id」不是單號，不在此處理。
 * 只把有效期限設為昨天（不刪資料，通知紀錄與歷史仍保留）；失敗不影響刪除本身。
 */
function qab_retire_all_notices(PDO $db, int $orderId): void
{
    try {
        $db->prepare("UPDATE live_event SET enddate = DATE_SUB(CURDATE(), INTERVAL 1 DAY)
                      WHERE ref_id=? AND ref_type LIKE 'QA%' AND ref_type <> 'QA_EDIT_REQ'
                        AND (enddate IS NULL OR enddate >= CURDATE())")
           ->execute([$orderId]);
    } catch (Throwable $e) { error_log('[qab] retire all notices failed: ' . $e->getMessage()); }
}

/**
 * 任一人完成某階段決策（含管理員補簽／代簽）後，把該階段仍掛著的「待處理」通知全部收掉，
 * 避免同一件事其他收件人（另一位決策者、代理人、第二層…）鈴鐺／我的待辦還掛著已處理完的要求。
 * 只動「這張單、這個階段」的待處理類通知（enddate 設為昨天）並幫處理者補上已閱回簽；
 * 裁決結果、結案、徵詢等其他通知一律不碰。失敗不影響決策本身。
 */
function qab_retire_pending_notices(PDO $db, int $orderId, string $which, int $actorUid): void
{
    try {
        $conds = ["(ref_type IN ('QA_DECIDE','QA_QC_REVIEW'))",
                  "(ref_type='QAB_L1' AND title REGEXP '待裁決|待決策|轉呈決策|轉回第一層')"];
        if ($which === 'gm') {
            $conds[] = "(ref_type='QA_DECIDE_F')";
            $conds[] = "(ref_type='QA' AND title REGEXP '待.*裁示')";
        }
        if ($which === 'closed') {
            // 結案＝這張單的舊通知（逾期未處理、請處理、待裁決、回覆提醒…）全部作廢，只留最新的「已結案」；
            // 結案後仍要做的事（扣款確認、報廢補做）與結案通知本身不收回
            $conds[] = "(ref_type IN ('QA','QAB_L1','QAB_VENDOR','QA_DECIDE','QA_DECIDE_F','QA_QC_REVIEW') AND title NOT REGEXP '扣款|補做|已結案|撤銷')";
        }
        $st = $db->prepare("SELECT id FROM live_event WHERE ref_id=? AND (enddate IS NULL OR enddate >= CURDATE()) AND (" . implode(' OR ', $conds) . ")");
        $st->execute([$orderId]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $eid) {
            $eid = (int)$eid;
            $db->prepare("UPDATE live_event SET enddate = DATE_SUB(CURDATE(), INTERVAL 1 DAY) WHERE id=?")->execute([$eid]);
            if ($actorUid > 0) {
                $rs = $db->prepare("SELECT id FROM live_event_response WHERE live_event_id=? AND user_id=?");
                $rs->execute([$eid, $actorUid]);
                if ($rid = $rs->fetchColumn()) {
                    $db->prepare("UPDATE live_event_response SET read_at=COALESCE(read_at,NOW()), signed_at=COALESCE(signed_at,NOW()) WHERE id=?")->execute([$rid]);
                } else {
                    $db->prepare("INSERT INTO live_event_response (live_event_id, user_id, read_at, signed_at) VALUES (?,?,NOW(),NOW())")->execute([$eid, $actorUid]);
                }
            }
        }
    } catch (Throwable $e) { error_log('[qab] retire pending notices failed: ' . $e->getMessage()); }
}


/**
 * 決策改成「轉呈」（或不再是報廢）時，收回先前因報廢決策發出、現在已不成立的通知：
 * 裁決（報廢）結果、請填寫扣款確認、報廢補做待回覆。做法同其他收回（結束日改昨天，資料保留），
 * 回傳被收回的通知 [['id','title'],...]，由呼叫端寫進編輯記錄；清單的通知資訊會據此標「已收回」。
 */
function qab_recall_scrap_notices(PDO $db, int $orderId): array
{
    $out = [];
    try {
        $st = $db->prepare("SELECT id, title FROM live_event
                             WHERE ref_id=? AND ref_type='QAB_L1' AND (enddate IS NULL OR enddate >= CURDATE())
                               AND (title LIKE '品質異常單裁決：%（報廢）' OR title LIKE '%請填寫扣款確認：%' OR title LIKE '報廢補做待回覆：%')");
        $st->execute([$orderId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $db->prepare("UPDATE live_event SET enddate = DATE_SUB(CURDATE(), INTERVAL 1 DAY) WHERE id=?")->execute([(int)$r['id']]);
            $out[] = ['id' => (int)$r['id'], 'title' => (string)$r['title']];
        }
    } catch (Throwable $e) { error_log('[qab] recall scrap notices failed: ' . $e->getMessage()); }
    return $out;
}

/**
 * 這張 BOM 已經「結案配發報廐單號」的確認報廐數量——待包裝／BOM總覽／檢驗表的「良品數」、
 * 快速出貨的可出量，一律呼叫這支，不要各自寫一份加總（鐵律4）。
 *
 * 只算 is_closed=1 AND scrap_no IS NOT NULL（=使用者拍板「異常單結案配號時才正式扣」，
 * 沒有另外存一個「已確認」狀態，這兩個條件本身就是唯一真相）；同一張單的 ng_qty 整筆都算報廐
 * （本模組的處置決策是整張單一次裁決，沒有做「這張單一部分報廐一部分特採」的切分，與 qab_final() 同一個粒度）。
 *
 * $uptoBomSn：
 *   null（預設）＝整張 BOM 的總確認報廐量，不分站——給包裝、BOM 總覽這種「整批」畫面用。
 *   帶入數字＝只算「發現時所在站別 bom_sn ≤ 這個值」的報廐量——給某一站自己的檢驗表算「這一站的良品數」用
 *   （使用者拍板：報廐只影響「該站之後（含該站）」，該站之前已經發生的事實不動）。
 *
 * 找「哪一站發現的」：優先用 pm_report_id（報工NG自動/補開一定會填，直接回推 bom_ing_fid 最準）；
 * 沒有就退回 resp_process_no（人工開單填的責任製程，同一 bom 同 process_no 取最早一站，較保守）；
 * 兩者都沒有（人工開單、還沒填責任製程）就視為第 0 站＝不管 $uptoBomSn 是多少都照算，
 * 寧可讓還沒查清楚來源的報廐多扣一點，也不要在攔阻出貨的數字上漏算。
 */
/**
 * 批次版：一次抓「一批 BOM 各自的確認報廐明細」——OreadyReply_ForPm_BaseOfTime.php 這種一次列一整
 * 頁很多 BOM 的畫面要用這支，不要對每一列各呼叫一次 qab_bom_scrap_qty()（那會變成 N+1 查詢）。
 * 回傳 [bom_no => [ ['qty'=>int,'origin_sn'=>?int], ... ] ]，origin_sn=null 表示不知道是哪一站發現的
 * （視同第 0 站，呼叫端算「這一站以前」時一律要算進去，見 qab_bom_scrap_qty() 同一條規則）。
 */
function qab_bom_scrap_rows(PDO $db, array $bomNos): array
{
    $bomNos = array_values(array_unique(array_filter(array_map('trim', $bomNos), function ($v) { return $v !== ''; })));
    if (!$bomNos) return [];
    $in = implode(',', array_fill(0, count($bomNos), '?'));
    /* resp_bom_sn 不放在 SELECT 清單的相關子查詢：o.bom_no 與 bi2.bom 字元集不同，索引用不上，
       每列 70ms（整頁清單每次載入多花 1.5 秒）。改成只對真正需要的那幾列用常數查（走索引）。 */
    $st = $db->prepare("SELECT o.bom_no, o.ng_qty, o.pm_report_id, o.resp_process_no,
                                bi_pm.bom_sn AS pm_bom_sn
                         FROM qa_abnormal_order o
                         LEFT JOIN pm_process_daily_report pr ON pr.report_id=o.pm_report_id
                         LEFT JOIN bom_ing bi_pm ON bi_pm.bom_ing_fid=pr.bom_ing_fid
                         WHERE o.bom_no IN ($in) AND o.is_closed=1 AND o.scrap_no IS NOT NULL AND o.deleted_at IS NULL");
    $st->execute($bomNos);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $originSn = null;
        if ($r['pm_report_id']) $originSn = $r['pm_bom_sn'] !== null ? (int)$r['pm_bom_sn'] : null;
        if ($originSn === null && $r['resp_process_no']) {
            $rq = $db->prepare("SELECT MIN(bom_sn) FROM bom_ing WHERE bom = ? AND process_no = ?");
            $rq->execute([(string)$r['bom_no'], $r['resp_process_no']]);
            $v = $rq->fetchColumn();
            $originSn = ($v !== false && $v !== null) ? (int)$v : null;
        }
        $out[(string)$r['bom_no']][] = ['qty' => (int)($r['ng_qty'] ?? 0), 'origin_sn' => $originSn];
    }
    return $out;
}

/* ─────────────────────────────────────────────────────────────
   決策／報廢標籤（2026-10-29 第 6 期）：BOM總覽的 BOM/製程備註欄、QC待驗清單與完工紀錄的備註欄共用
   格式：[決策] M/D 製程 x數量（決策者）；不同決策底色不同（固定暖色盤，報廢一律紅）；
   製程越新（bom_sn 越大）排越上面，方便對照剩餘數量。廠商提報報廢另標淺紅「報廢 M/D 製程 x數量（廠商提報）」。
   ───────────────────────────────────────────────────────────── */
function qab_tag_palette(PDO $db): array
{
    $pal = [['#F0A24B', '#3b2203'], ['#B5651D', '#ffffff'], ['#D8B07A', '#3b2203'], ['#8C5A2B', '#ffffff']];
    $map = [];
    $i = 0;
    foreach (qab_option_map($db) as $oid => $o) {
        if ($o['kind'] !== 'disp') continue;
        if (!empty($o['is_scrap'])) { $map[(int)$oid] = ['#DD5138', '#ffffff']; continue; }
        $map[(int)$oid] = $pal[$i % count($pal)]; $i++;
    }
    return $map;
}

/**
 * 已決策的異常單 → 標籤。$by='bom'：以製令彙總（BOM總覽，只算類別為製程不良／報工NG／線上檢驗自動開立的單）；
 * $by='fid'：以製程站(bom_ing_fid)分（QC清單，同製令＋同製程號的單，不限類別）。
 * @return array [key => [tag,…]]；tag=['name','md','process','qty','who','bg','fg','no','sn','ts','kind'=>'decision']
 */
function qab_decision_tags(PDO $db, string $by, array $keys): array
{
    $keys = array_values(array_unique(array_filter(array_map('trim', array_map('strval', $keys)), function ($v) { return $v !== ''; })));
    if (!$keys) return [];
    $in = implode(',', array_fill(0, count($keys), '?'));
    if ($by === 'fid') {
        $sql = "SELECT bi.bom_ing_fid AS k, o.id, o.abnormal_order_no, o.ng_qty, o.disp_decided_at, o.disp_decided_by, bi.bom_sn,
                       pn.ProcessName, u.user_cname, o.disp_by_deputy
                  FROM bom_ing bi
                  JOIN qa_abnormal_order o ON o.bom_no = bi.bom AND o.resp_process_no = bi.process_no AND o.deleted_at IS NULL
                  LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
                  LEFT JOIN `user` u ON u.id = o.disp_decided_by
                 WHERE bi.bom_ing_fid IN ($in)
                   AND o.src_outsource_batch_id IS NULL";   // 廠商提報報廢單改由「報廢…(廠商提報)」標籤顯示，避免重複
    } else {
        $catIds = [];
        foreach (qab_cats($db, false) as $r) if (!empty($r['is_pm_auto']) || !empty($r['qc_auto_internal'])) $catIds[] = (int)$r['cat_id'];
        if (!$catIds) return [];
        $sql = "SELECT o.bom_no AS k, o.id, o.abnormal_order_no, o.ng_qty, o.disp_decided_at, o.disp_decided_by,
                       (SELECT MIN(b2.bom_sn) FROM bom_ing b2 WHERE b2.bom=o.bom_no AND b2.process_no=o.resp_process_no) AS bom_sn,
                       pn.ProcessName, u.user_cname, o.disp_by_deputy
                  FROM qa_abnormal_order o
                  LEFT JOIN process_no pn ON pn.ProcessNo = o.resp_process_no
                  LEFT JOIN `user` u ON u.id = o.disp_decided_by
                 WHERE o.bom_no IN ($in) AND o.deleted_at IS NULL AND o.cat_id IN (" . implode(',', $catIds) . ")";
    }
    $sql .= " AND EXISTS (SELECT 1 FROM qa_abnormal_opt p WHERE p.order_id=o.id AND p.kind='disp')";
    $st = $db->prepare($sql);
    $st->execute($keys);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];
    $oids = array_map(function ($r) { return (int)$r['id']; }, $rows);
    $optRows = $db->query("SELECT order_id, opt_id FROM qa_abnormal_opt WHERE kind='disp' AND order_id IN (" . implode(',', $oids) . ")")->fetchAll(PDO::FETCH_ASSOC);
    $byOrder = [];
    foreach ($optRows as $r) $byOrder[(int)$r['order_id']][] = (int)$r['opt_id'];
    $optMap = qab_option_map($db);
    $pal = qab_tag_palette($db);
    $out = [];
    foreach ($rows as $r) {
        $first = (int)(($byOrder[(int)$r['id']] ?? [0])[0]);
        $names = [];
        foreach ($byOrder[(int)$r['id']] ?? [] as $oi) if (isset($optMap[$oi])) $names[] = $optMap[$oi]['name'];
        $col = $pal[$first] ?? ['#8a6a45', '#ffffff'];
        $ts = (string)$r['disp_decided_at'];
        $out[(string)$r['k']][] = [
            'kind' => 'decision', 'name' => implode('、', $names), 'md' => $ts !== '' ? date('n/j', strtotime($ts)) : '',
            'process' => (string)($r['ProcessName'] ?? ''), 'qty' => (int)$r['ng_qty'],
            'who' => (string)($r['user_cname'] ?? '') . (!empty($r['disp_by_deputy']) ? '' : ''),
            'bg' => $col[0], 'fg' => $col[1], 'no' => (string)$r['abnormal_order_no'], 'id' => (int)$r['id'],
            'sn' => (int)($r['bom_sn'] ?? 0), 'ts' => $ts,
        ];
    }
    foreach ($out as &$list) usort($list, function ($a, $b) { return [$b['sn'], $b['ts']] <=> [$a['sn'], $a['ts']]; });
    unset($list);
    return $out;
}

/** 廠商回廠提報的標籤：報廢／發料不良／發單短少 分開顯示（發料不良含在報廢數內，但未必是報廢，可由異常單判定；發單短少不開異常單）。 */
function qab_vendor_report_tags(array $r, string $ts, string $abNo, int $abId, bool $skipAb): array
{
    $scrapAll = (float)($r['scrap_qty'] ?? 0); $bm = (float)($r['badmat_qty'] ?? 0); $sh = (float)($r['short_qty'] ?? 0);
    $base = ['kind' => 'vendor_scrap', 'md' => $ts !== '' ? date('n/j', strtotime($ts)) : '', 'process' => (string)($r['ProcessName'] ?? ''),
             'who' => '廠商提報', 'no' => $abNo, 'id' => $abId, 'sn' => (int)($r['bom_sn'] ?? 0), 'ts' => $ts];
    $out = [];
    if (!$skipAb) {
        if ($scrapAll - $bm > 1e-9) $out[] = ['name' => '報廢', 'qty' => (int)round($scrapAll - $bm), 'bg' => '#F8D7D0', 'fg' => '#8a2a16'] + $base;
        if ($bm > 1e-9) $out[] = ['name' => '發料不良', 'qty' => (int)round($bm), 'bg' => '#FFD9B8', 'fg' => '#8A3200'] + $base;
    }
    if ($sh > 1e-9) $out[] = ['name' => '發單短少', 'qty' => (int)round($sh), 'bg' => '#FFE9A8', 'fg' => '#7A4A00', 'no' => '', 'id' => 0] + $base;
    return $out;
}

/**
 * 外包批次回廠資料存檔後（回廠／修改／補登／管理員修正，全部路徑共用這一支）：依「該批次 DB 內」的
 * 報廢／發料不良數量決定要不要開立（或更新）品質異常單——不看這次 POST 的值（修改別的欄位、或分次
 * 補登時 POST 的發料不良是 0，舊版就因此漏開）。失敗不擋呼叫端，但原因一定回傳給前端顯示。
 * @return array ['ab'=>?array, 'err'=>string, 'msg'=>string(給回應訊息接在後面的文字)]
 */
function qab_outsource_batch_auto_open(PDO $db, int $batchId, int $uid): array
{
    $out = ['ab' => null, 'err' => '', 'msg' => ''];
    if ($batchId <= 0 || $uid <= 0) return $out;
    try {
        $st = $db->prepare("SELECT scrap_qty, badmat_qty FROM bom_ing_outsource_batch WHERE batch_id=?");
        $st->execute([$batchId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) return $out;
        if ((float)$b['scrap_qty'] <= 0 && (float)$b['badmat_qty'] <= 0) {
            // 報廢／發料不良被改回 0（例如管理員修正）：先前「廠商提報」自動開立的異常單已不成立，一併作廢
            $out['msg'] = qab_retire_outsource_auto_order($db, $batchId, $uid);
            return $out;
        }
        $ab = qab_auto_open_from_outsource_return($db, $batchId, $uid);
        $out['ab'] = $ab;
        if ($ab && !empty($ab['no'])) {
            $out['msg'] = '；' . ((float)$b['badmat_qty'] > 0 ? '發料不良' : '報廢') . '已' . (!empty($ab['existed']) ? '更新' : '開立') . '異常單 ' . $ab['no']
                . (!empty($ab['auto_closed']) ? '（已自動核准結案）' : '，品管會收到通知');
        }
    } catch (Throwable $e) {
        $out['err'] = $e->getMessage();
        $out['msg'] = '；⚠ 異常單未能自動開立：' . $e->getMessage();
        error_log('qab_outsource_batch_auto_open batch=' . $batchId . ': ' . $e->getMessage());
    }
    return $out;
}

/**
 * 這一批加工單流水帳的報廢／發料不良已歸零 → 作廢先前由它自動開立的異常單（軟刪除，可由異常單管理員還原）。
 * 只處理「系統自動開立且沒有人工處理過」的單（未結案且品管未確認，或系統快速決策自動結案者）；
 * 人工已判定／已結案的單不動，只回提醒文字請人工確認。回傳接在回應訊息後面的文字。
 */
function qab_retire_outsource_auto_order(PDO $db, int $batchId, int $uid): string
{
    $st = $db->prepare("SELECT * FROM qa_abnormal_order WHERE src_outsource_batch_id=? AND deleted_at IS NULL AND auto_opened=1 ORDER BY id");
    $st->execute([$batchId]);
    $msgs = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $id = (int)$o['id'];
        $quick = (int)($o['quick_mode'] ?? 0) === 1;
        $untouched = empty($o['is_closed']) && (empty($o['qc_review_at']) || $quick);
        $quickClosed = !empty($o['is_closed']) && $quick;
        if (!$untouched && !$quickClosed) {
            $msgs[] = '異常單 ' . $o['abnormal_order_no'] . ' 已由人工處理，未自動作廢，請自行確認';
            continue;
        }
        $reason = '外包回廠報廢／發料不良數量已改為 0，系統自動作廢';
        $snap = json_encode([
            'no' => $o['abnormal_order_no'], 'fill_date' => $o['fill_date'], 'client' => $o['client_name'],
            'part_no' => $o['part_no'], 'bom_no' => $o['bom_no'], 'ir_no' => $o['ir_no'],
            'phenomenon' => mb_substr((string)$o['abnormal_phenomenon'], 0, 500),
            'is_closed' => (int)$o['is_closed'], 'scrap_no' => $o['scrap_no'],
            'report_ids' => [], 'qc_form_id' => 0,
        ], JSON_UNESCAPED_UNICODE);
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            $db->prepare("UPDATE qa_abnormal_order SET deleted_at=NOW(), deleted_by=?, updated_by=?, updated_at=NOW() WHERE id=?")->execute([$uid, $uid, $id]);
            $nm = $db->prepare("SELECT user_cname FROM user WHERE id=?"); $nm->execute([$uid]);
            $db->prepare("INSERT INTO qa_abnormal_del_log (order_id,abnormal_order_no,act,reason,snapshot,acted_by,acted_name) VALUES (?,?,'delete',?,?,?,?)")
               ->execute([$id, $o['abnormal_order_no'], $reason, $snap, $uid, (string)$nm->fetchColumn()]);
            if ($own) $db->commit();
        } catch (Throwable $e) { if ($own && $db->inTransaction()) $db->rollBack(); throw $e; }
        if (function_exists('qab_retire_pending_notices')) { try { qab_retire_pending_notices($db, $id, 'gm', $uid); } catch (Throwable $e) {} }
        $msgs[] = '異常單 ' . $o['abnormal_order_no'] . ' 已自動作廢（報廢數量歸零）';
    }
    return $msgs ? '；' . implode('；', $msgs) : '';
}

/** 舊名稱相容：改為呼叫 qab_outsource_batch_auto_open()，只回異常單。 */
function qab_auto_open_for_badmat(PDO $db, int $batchId, int $uid): ?array
{
    return qab_outsource_batch_auto_open($db, $batchId, $uid)['ab'];
}

/** BOM總覽：每張製令的決策標籤 */
function qab_bom_decision_tags(PDO $db, array $bomNos): array
{
    $out = qab_decision_tags($db, 'bom', $bomNos);
    // 廠商回廠提報的報廢（bom_ing_outsource_batch.scrap_qty>0）也要在 BOM總覽顯示（QC待驗清單早就有，這裡補齊）；
    // 有對應自動開立的異常單就帶單號，滑過標籤可看到
    $bomNos = array_values(array_unique(array_filter(array_map('trim', array_map('strval', $bomNos)), function ($v) { return $v !== ''; })));
    if (!$bomNos) return $out;
    // 報廢後業務回填的「補做／不補／待回覆」標籤（2026-11-05）
    try {
        foreach (qab_remake_tags_for_boms($db, $bomNos) as $k => $list) {
            // 補件標籤（主行「報廢 x數量」＋子行「待業務確認補件／補做／不補 單號」）已經代表這張異常單，
            // 同一張單的「決策」標籤就不要再重複顯示一次（否則畫面出現兩筆一樣的報廢）
            $rid = [];
            foreach ($list as $t) if ((int)($t['id'] ?? 0) > 0) $rid[(int)$t['id']] = true;
            if ($rid && !empty($out[(string)$k])) {
                $out[(string)$k] = array_values(array_filter($out[(string)$k], function ($t) use ($rid) {
                    return !(($t['kind'] ?? '') === 'decision' && isset($rid[(int)($t['id'] ?? 0)]));
                }));
            }
            foreach ($list as $t) $out[(string)$k][] = $t;
        }
        // 補做改成不補後，已開出的重補 BOM 用紅字註記「報廢已改不補，此BOM應取消」
        foreach (qab_remake_cancel_tags_for_boms($db, $bomNos) as $k => $list) foreach ($list as $t) $out[(string)$k][] = $t;
    } catch (Throwable $e) {}
    try {
        $in = implode(',', array_fill(0, count($bomNos), '?'));
        $st = $db->prepare("SELECT bi.bom AS k, b.scrap_qty, b.badmat_qty, b.short_qty, b.updated_at, bi.bom_sn, pn.ProcessName,
                                   (SELECT o.abnormal_order_no FROM qa_abnormal_order o WHERE o.src_outsource_batch_id = b.batch_id AND o.deleted_at IS NULL ORDER BY o.id DESC LIMIT 1) AS ab_no,
                                   (SELECT o.id FROM qa_abnormal_order o WHERE o.src_outsource_batch_id = b.batch_id AND o.deleted_at IS NULL ORDER BY o.id DESC LIMIT 1) AS ab_id
                              FROM bom_ing_outsource_batch b
                              JOIN bom_ing bi ON bi.bom_ing_fid = b.bom_ing_fid
                              LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
                             WHERE bi.bom IN ($in) AND (b.scrap_qty > 0 OR b.short_qty > 0)");
        $st->execute($bomNos);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ts = (string)$r['updated_at'];
            // 該異常單已做出決策、決策標籤已顯示的就不再重複顯示廠商提報標籤
            $dup = false;
            if ((int)($r['ab_id'] ?? 0) > 0) foreach ($out[(string)$r['k']] ?? [] as $t) if ((int)($t['id'] ?? 0) === (int)$r['ab_id']) { $dup = true; break; }
            foreach (qab_vendor_report_tags($r, $ts, (string)($r['ab_no'] ?? ''), (int)($r['ab_id'] ?? 0), $dup) as $t) $out[(string)$r['k']][] = $t;
        }
        foreach ($out as &$list) usort($list, function ($a, $b) { return [$b['sn'], $b['ts']] <=> [$a['sn'], $a['ts']]; });
        unset($list);
    } catch (Throwable $e) {}
    // 異常單號可點開的權限標記：有權限才給 can_open（前端據此決定要不要變連結），無權限者點擊無效
    try {
        $perms = qab_perms($db, (int)($_SESSION['id'] ?? 0));
        $viewCache = [];
        foreach ($out as &$list2) foreach ($list2 as &$t) {
            $oid = (int)($t['id'] ?? 0);
            if ($oid <= 0) { $t['can_open'] = 0; continue; }
            if (!isset($viewCache[$oid])) $viewCache[$oid] = qab_can_view_order($db, $perms, $oid) ? 1 : 0;
            $t['can_open'] = $viewCache[$oid];
        }
        unset($list2, $t);
    } catch (Throwable $e) {}
    return $out;
}

/** QC待驗清單／完工紀錄：每個製程站(bom_ing_fid)的決策標籤＋廠商提報報廢標籤（新→舊） */
function qab_qc_row_tags(PDO $db, array $fids): array
{
    $fids = array_values(array_unique(array_filter(array_map('intval', $fids))));
    if (!$fids) return [];
    $out = qab_decision_tags($db, 'fid', $fids);
    $in = implode(',', $fids);
    $st = $db->query("SELECT b.bom_ing_fid AS k, b.scrap_qty, b.badmat_qty, b.short_qty, b.updated_at, bi.bom_sn, pn.ProcessName
                        FROM bom_ing_outsource_batch b
                        JOIN bom_ing bi ON bi.bom_ing_fid = b.bom_ing_fid
                        LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
                       WHERE b.bom_ing_fid IN ($in) AND (b.scrap_qty > 0 OR b.short_qty > 0)");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $ts = (string)$r['updated_at'];
        foreach (qab_vendor_report_tags($r, $ts, '', 0, false) as $t) $out[(string)$r['k']][] = $t;
    }
    // 2026-11-02：決策＝重工、貨已退回廠商重工，等重工回廠後做「重工檢驗」——在待驗清單標出來
    try {
        foreach ($fids as $fid) {
            $rw = qab_rework_open_for_fid($db, (int)$fid);
            if (!$rw) continue;
            array_unshift($out[(string)$fid], [
                'kind' => 'rework_back', 'name' => '第' . $rw['round'] . '次重工' . ($rw['stage'] === 'issue' ? '待發單' : ($rw['stage'] === 'out' ? '中(廠商加工中)' : '回廠(待檢驗)')), 'md' => $rw['md'], 'process' => $rw['process'], 'qty' => $rw['qty'],
                'who' => '', 'bg' => '#DD5138', 'fg' => '#ffffff', 'no' => $rw['no'], 'id' => $rw['id'], 'sn' => 9999, 'ts' => $rw['ts'],
            ]);
        }
    } catch (Throwable $e) {}
    foreach ($out as &$list) usort($list, function ($a, $b) { return [$b['sn'], $b['ts']] <=> [$a['sn'], $a['ts']]; });
    unset($list);
    return $out;
}

/** 依 qab_bom_scrap_rows() 抓回來的明細，算出單一 BOM（可指定 $uptoBomSn 站別上限）的確認報廐總量 */
function qab_bom_scrap_sum_rows(array $rows, ?int $uptoBomSn = null): int
{
    $sum = 0;
    foreach ($rows as $r) {
        if ($uptoBomSn !== null && $r['origin_sn'] !== null && $r['origin_sn'] > $uptoBomSn) continue;
        $sum += (int)$r['qty'];
    }
    return $sum;
}

function qab_bom_scrap_qty(PDO $db, string $bom, ?int $uptoBomSn = null): int
{
    $bom = trim($bom);
    if ($bom === '') return 0;
    $map = qab_bom_scrap_rows($db, [$bom]);
    return qab_bom_scrap_sum_rows($map[$bom] ?? [], $uptoBomSn);
}

/* ─────────────────────────────────────────────────────────────
   扣款：製程金額自動帶入
   來源＝製程移轉一覽表（views/pm/Transfer_Log_Analysis.php）讀的同一張 bom_ing_transfer_log。
   金額優先取 process_amount，為 0 才用 數量×單價 回推（與那一頁的防呆同一條規則）。
   ───────────────────────────────────────────────────────────── */
function qab_deduct_autofill(PDO $db, $bomNos): array
{
    $list = is_array($bomNos) ? $bomNos : [$bomNos];
    $list = array_values(array_unique(array_filter(array_map('trim', array_map('strval', $list)))));
    if (!$list) return [];
    $in  = implode(',', array_fill(0, count($list), '?'));
    $sql = "SELECT t.bom, t.transfer_id, t.transfer_no, t.bom_sn, t.transfer_qty, t.price, t.process_amount,
                   t.note, t.note2, t.transfer_date,
                   t.maker_from, m.maker_id AS vendor_name, pn.ProcessName
            FROM bom_ing_transfer_log t
            LEFT JOIN maker_list m ON m.maker_id_no = t.maker_from
            LEFT JOIN bom_ing bi ON bi.bom = t.bom AND bi.bom_sn = t.bom_sn
            LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
            WHERE t.bom IN ($in)
            ORDER BY t.bom, t.bom_sn, t.transfer_id";
    $st = $db->prepare($sql);
    $st->execute($list);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $qty = (float)$r['transfer_qty'];
        $amt = (float)$r['process_amount'];
        if ($amt == 0 && $qty > 0 && (float)$r['price'] > 0) $amt = $qty * (float)$r['price'];
        $out[] = [
            'bom_no'       => (string)$r['bom'],
            'transfer_id'  => (int)$r['transfer_id'],
            'transfer_no'  => (string)$r['transfer_no'],
            'bom_sn'       => (int)$r['bom_sn'],
            'process_name' => (string)($r['ProcessName'] ?? ''),
            'vendor_name'  => (string)($r['vendor_name'] ?? $r['maker_from']),
            'qty'          => $qty,
            'amount'       => round($amt, 2),
            // 移轉單上的備註一起帶（扣款明細「說明」欄可看到，也可再改）
            'remark'       => trim(trim((string)($r['note'] ?? '')) . ' ' . trim((string)($r['note2'] ?? ''))),
            'transfer_date'=> (string)($r['transfer_date'] ?? ''),
        ];
    }
    return $out;
}

/**
 * 重建這張異常單的「製程」扣款明細（手動加的「其他」列不動）。API 的「自動帶入製程金額」與
 * 「決策報廢時自動帶入」共用這一支；回傳帶入的站數。
 */
function qab_deduct_autofill_apply(PDO $db, int $id, int $uid): int
{
    $o = qab_order($db, $id);
    if (!$o || empty($o['bom_list'])) return 0;
    $rows = qab_deduct_autofill($db, $o['bom_list']);
    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        $db->prepare("DELETE FROM qa_abnormal_deduct WHERE order_id=? AND kind='process'")->execute([$id]);
        $ins = $db->prepare("INSERT INTO qa_abnormal_deduct
            (order_id,kind,transfer_id,bom_no,bom_sn,process_name,vendor_name,transfer_no,qty,amount_auto,amount,note,included,sort_order,created_by)
            VALUES (?,'process',?,?,?,?,?,?,?,?,?,?,1,?,?)");
        foreach ($rows as $i => $r) {
            $ins->execute([$id, $r['transfer_id'], $r['bom_no'], $r['bom_sn'], $r['process_name'], $r['vendor_name'],
                           $r['transfer_no'], $r['qty'], $r['amount'], $r['amount'],
                           null, $i, $uid]);   // 移轉單的備註不再複製進這一欄，改由說明欄即時顯示（tl_note）
        }
        qab_deduct_fill_missing($db, $id, $uid, true);   // 沒有移轉單的工序（廠內加工、尚未移轉）也列出來，供生管填單價與勾選
        if ($own) $db->commit();
    } catch (Throwable $e) { if ($own && $db->inTransaction()) $db->rollBack(); throw $e; }
    return count($rows);
}

/** 扣款合計：製程小計×加成 ＋ 其他小計 */
function qab_deduct_totals(array $rows, float $rate): array
{
    $proc = 0.0; $other = 0.0;
    foreach ($rows as $r) {
        if (!(int)($r['included'] ?? 1)) continue;
        $a = (float)($r['amount'] ?? 0);
        if (($r['kind'] ?? 'process') === 'other') $other += $a; else $proc += $a;
    }
    if ($rate <= 0) $rate = 1.0;
    $procRated = round($proc * $rate, 2);
    return ['process' => round($proc, 2), 'process_rated' => $procRated,
            'other' => round($other, 2), 'total' => round($procRated + $other, 2), 'rate' => $rate];
}

/**
 * 製程欄的說明文字：全部帶進來就寫「全部製程」，只挑了幾站就把站名列出來。
 * （使用者要求：說明自動顯示所有製程或是包含哪些製程）
 */
function qab_deduct_process_desc(array $rows): string
{
    $all = []; $inc = [];
    foreach ($rows as $r) {
        if (($r['kind'] ?? 'process') !== 'process') continue;
        $nm = trim((string)($r['process_name'] ?? '')) ?: ('第' . (int)($r['bom_sn'] ?? 0) . '站');
        $all[] = $nm;
        if ((int)($r['included'] ?? 1)) $inc[] = $nm;
    }
    if (!$all) return '';
    if (!$inc) return '（未計入任何製程）';
    if (count($inc) === count($all)) return '全部製程（' . implode('、', array_unique($inc)) . '）';
    return '含：' . implode('、', array_unique($inc));
}

/* ─────────────────────────────────────────────────────────────
   讀一張完整的單
   ───────────────────────────────────────────────────────────── */
function qab_order(PDO $db, int $id): ?array
{
    $st = $db->prepare("SELECT o.*, t.type_name,
                               cu.user_cname AS created_name, du.user_cname AS decided_name,
                               gu.user_cname AS gm_name, au.user_cname AS deduct_appr_name,
                               pu.user_cname AS deduct_pm_name, qu.user_cname AS deduct_qc_name,
                               ou.user_cname AS owner_sign_name,
                               pn.ProcessName AS resp_process_name,
                               ml.maker_id AS resp_vendor_name, ml.internal AS resp_vendor_internal
                        FROM qa_abnormal_order o
                        LEFT JOIN qa_abnormal_type t ON t.type_id = o.abnormal_type_id
                        LEFT JOIN `user` cu ON cu.id = o.created_by
                        LEFT JOIN `user` du ON du.id = o.disp_decided_by
                        LEFT JOIN `user` gu ON gu.id = o.gm_decided_by
                        LEFT JOIN `user` au ON au.id = o.deduct_appr_by
                        LEFT JOIN `user` pu ON pu.id = o.deduct_pm_by
                        LEFT JOIN `user` qu ON qu.id = o.deduct_qc_by
                        LEFT JOIN `user` ou ON ou.id = o.owner_sign_by
                        LEFT JOIN process_no pn ON pn.ProcessNo = o.resp_process_no
                        LEFT JOIN maker_list ml ON ml.maker_id_no = o.responsible_vendor_id
                        WHERE o.id=?");
    $st->execute([$id]);
    $o = $st->fetch(PDO::FETCH_ASSOC);
    if (!$o) return null;

    $causeMap = qab_cause_map($db);
    $optMap   = qab_option_map($db);

    $st = $db->prepare("SELECT cat_id FROM qa_abnormal_cause WHERE order_id=?");
    $st->execute([$id]);
    $o['cause_ids'] = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    $o['cause_paths'] = [];
    foreach ($o['cause_ids'] as $cid) $o['cause_paths'][] = ['cat_id' => $cid, 'path' => $causeMap[$cid]['path'] ?? '(已刪除)'];

    $st = $db->prepare("SELECT kind,opt_id FROM qa_abnormal_opt WHERE order_id=?");
    $st->execute([$id]);
    $o['disp_ids'] = []; $o['gm_ids'] = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($r['kind'] === 'gm') $o['gm_ids'][] = (int)$r['opt_id'];
        else $o['disp_ids'][] = (int)$r['opt_id'];
    }
    $nameOf = function (array $ids) use ($optMap) {
        $o = [];
        foreach ($ids as $i) if (isset($optMap[$i])) $o[] = $optMap[$i]['name'];
        return $o;
    };
    $o['disp_names'] = $nameOf($o['disp_ids']);
    $o['gm_names']   = $nameOf($o['gm_ids']);

    $st = $db->prepare("SELECT r.dept_id, r.user_id, d.name AS department_name, u.user_cname
                        FROM qa_abnormal_resp r
                        LEFT JOIN department d ON d.id=r.dept_id
                        LEFT JOIN `user` u ON u.id=r.user_id
                        WHERE r.order_id=? ORDER BY r.id");
    $st->execute([$id]);
    $o['resp_people'] = $st->fetchAll(PDO::FETCH_ASSOC);

    /* 綁定的製令（可多張）：主製令就是表頭那一欄，其餘是相關製令。
       扣款與責任製程都吃 bom_list，所以這裡一定要把主製令補進去（舊單只有 bom_no、沒有明細列）。 */
    $o['boms'] = qab_boms($db, $id);
    $o['bom_list'] = [];
    if (trim((string)$o['bom_no']) !== '') $o['bom_list'][] = trim((string)$o['bom_no']);
    foreach ($o['boms'] as $b) {
        $bn = trim((string)$b['bom_no']);
        if ($bn !== '' && !in_array($bn, $o['bom_list'], true)) $o['bom_list'][] = $bn;
    }
    $o['bom_processes'] = qab_bom_processes($db, $o['bom_list']);

    $st = $db->prepare("SELECT seq, dim_code, dim_name, vals, lim_lo, lim_hi, spec FROM qa_abnormal_measure WHERE order_id=? ORDER BY seq");
    $st->execute([$id]);
    $o['measures'] = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $o['measures'][] = ['seq' => (int)$m['seq'], 'dim_code' => (string)($m['dim_code'] ?? ''), 'dim_name' => (string)$m['dim_name'],
                            'lim_lo' => $m['lim_lo'] !== null ? (float)$m['lim_lo'] : null, 'lim_hi' => $m['lim_hi'] !== null ? (float)$m['lim_hi'] : null,
                            'spec' => $m['spec'] ? (json_decode((string)$m['spec'], true) ?: null) : null,
                            'vals' => json_decode((string)$m['vals'], true) ?: []];
    }

    // tl_note／tl_note2：該移轉單（製程移轉一覽表）目前的備註與備註二，即時讀取，在製程移轉一覽表改了這裡就跟著變
    $st = $db->prepare("SELECT d.*, u.user_cname AS created_name, tl.note AS tl_note, tl.note2 AS tl_note2, tl.price AS tl_price FROM qa_abnormal_deduct d
                        LEFT JOIN `user` u ON u.id=d.created_by
                        LEFT JOIN bom_ing_transfer_log tl ON tl.transfer_id=d.transfer_id
                        WHERE d.order_id=? ORDER BY d.kind DESC, d.sort_order, d.id");
    $st->execute([$id]);
    $o['deducts'] = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($o['deducts'] as &$d) {
        $d['id'] = (int)$d['id'];
        $d['included'] = (int)$d['included'];
        $d['amount'] = $d['amount'] === null ? null : (float)$d['amount'];
        $d['amount_auto'] = $d['amount_auto'] === null ? null : (float)$d['amount_auto'];
        $d['qty'] = $d['qty'] === null ? null : (float)$d['qty'];
    }
    unset($d);
    $o['deduct_totals'] = qab_deduct_totals($o['deducts'], (float)($o['surcharge_rate'] ?: qab_default_rate($db)));
    $o['deduct_desc']   = qab_deduct_process_desc($o['deducts']);

    $st = $db->prepare("SELECT f.*, d.name AS department_name, u.user_cname, p.name AS position_name, ru.user_cname AS replied_name,
                               ab.user_cname AS asked_name
                        FROM qa_abnormal_order_flow f
                        LEFT JOIN department d ON d.id=f.dept_id
                        LEFT JOIN `user` u ON u.id=f.user_id
                        LEFT JOIN `user` ru ON ru.id=f.replied_by
                        LEFT JOIN `user` ab ON ab.id=f.asked_by
                        LEFT JOIN position p ON p.id=f.position_id
                        WHERE f.abnormal_order_id=? ORDER BY f.round_no, f.flow_id");
    $st->execute([$id]);
    $o['rounds'] = $st->fetchAll(PDO::FETCH_ASSOC);
    // 指定職稱可以有好幾個（多人只要一人回覆），把名稱一起組好給畫面與列印用
    $posNameMap = [];
    foreach ($o['rounds'] as $r) {
        foreach (array_filter(array_map('intval', explode(',', (string)$r['position_ids']))) as $pid) $posNameMap[$pid] = '';
    }
    if ($posNameMap) {
        $in2 = implode(',', array_fill(0, count($posNameMap), '?'));
        $st2 = $db->prepare("SELECT id, name FROM position WHERE id IN ($in2)");
        $st2->execute(array_keys($posNameMap));
        foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $pr) $posNameMap[(int)$pr['id']] = (string)$pr['name'];
    }
    foreach ($o['rounds'] as &$r) {
        $pids = array_values(array_filter(array_map('intval', explode(',', (string)$r['position_ids']))));
        $r['position_id_list'] = $pids;
        $names = [];
        foreach ($pids as $pid) if (!empty($posNameMap[$pid])) $names[] = $posNameMap[$pid];
        if (!$names && trim((string)$r['position_name']) !== '') $names[] = (string)$r['position_name'];
        $r['position_names'] = $names;
    }
    unset($r);

    // 拆分子單／原始單互相連結（見 qab_save_decision()）——要放在 final/need_gm/status 之前，
    // 那幾個判斷要用「有沒有被拆分」短路掉母單自己的決策狀態
    $o['split_children'] = qab_split_children($db, $id);
    $o['split_parent'] = null;
    if (!empty($o['parent_order_id'])) {
        $stp = $db->prepare("SELECT id, abnormal_order_no FROM qa_abnormal_order WHERE id=?");
        $stp->execute([(int)$o['parent_order_id']]);
        $pr = $stp->fetch(PDO::FETCH_ASSOC);
        if ($pr) $o['split_parent'] = ['id' => (int)$pr['id'], 'no' => (string)$pr['abnormal_order_no']];
    }

    $o['final']   = qab_final($db, $o, $optMap);
    $o['need_gm'] = qab_need_gm($db, $o, $optMap);
    $o['status']  = qab_status($o);
    // 「待決策」時附上決策者部門與姓名——2026-09-24 使用者要求：不然畫面上只看得到一句「待決策」，
    // 不知道要去催誰。沒指定決策者（或範圍內查無在職人員）時維持原樣不加註。
    // 刻意不併進 status.label 一起印——清單頁那個狀態欄是固定寬度的 table-layout:fixed 儲存格，
    // 徽章又是 white-space:nowrap，併成一長串會直接把「操作」欄擠爆（使用者實測回報過），
    // 交給前端另起一行印小字。
    if (($o['status']['code'] ?? '') === 'decide') {
        $dd = qab_decider_display($db, $o);
        if ($dd) $o['status']['decider'] = $dd;
    }

    // 最終決策者（畫面與通知都讀這一份；來源是全站統一綁定）
    $o['gm_person'] = qab_gm_person($db);
    // 最終裁示的顯示文字（「總經理」或管理員設定的「○○主管」）——畫面、狀態與列印共用同一份
    $o['gm_label'] = qab_gm_label($db);
    // 異常單分類（含停用的也要查得到，否則舊單會顯示空白看起來像資料不見了）
    $o['cat_id'] = $o['cat_id'] === null ? null : (int)$o['cat_id'];
    $catMap = qab_cat_map($db);
    $catRow = ($o['cat_id'] && isset($catMap[$o['cat_id']])) ? $catMap[$o['cat_id']] : null;
    $o['cat_name']   = $catRow ? $catRow['name'] : '';
    $o['cat_suffix'] = $catRow ? $catRow['suffix'] : '';
    $o['cat_off']    = $catRow ? ($catRow['is_active'] ? 0 : 1) : 0;
    /* 這一類一定要綁什麼（唯一判定 qab_cat_binds）——表頭要據此標必填、擋清空，
       「客訴」這種只綁客戶的還要把客戶欄位換成主檔挑選器。 */
    $cb = qab_cat_binds($db, $catRow);
    $o['cat_need_bom']    = $cb['bom'] ? 1 : 0;
    $o['cat_need_ir']     = $cb['ir'] ? 1 : 0;
    $o['cat_need_client'] = $cb['client'] ? 1 : 0;
    $o['cat_bind_label']  = $catRow ? qab_cat_bind_label($catRow) : '';
    /* 客戶／料號是不是「真的由來源帶得出來」——畫面要據此決定鎖不鎖。
       只看「有沒有綁來源」是不夠的：手建的客退單常常沒綁料號主檔、Client_name 也是空的，
       那時鎖起來就變成「欄位空白又不給填」，使用者只看得到一片空白（實際踩過）。 */
    $srcNow = qab_resolve_source($db, $o['bom_no'], $o['ir_id'] ? (int)$o['ir_id'] : null);
    /* 自動補回來源帶得出來、但欄位還空著的值——舊單是在解析規則修好之前建立的，
       不補的話清單那一欄會一直空白（使用者回報「綁定退貨單建立的都沒有自動帶出客戶」）。
       只補空的，已經有值的一律不動。 */
    $fix = [];
    if (trim((string)$o['client_name']) === '' && trim((string)($srcNow['client']['name'] ?? '')) !== '') {
        $o['client_name'] = $srcNow['client']['name'];
        $o['client_id']   = $srcNow['client']['id'];
        $fix['client_name'] = $o['client_name'];
        $fix['client_id']   = $o['client_id'];
    }
    if (trim((string)$o['part_no']) === '' && trim((string)($srcNow['part_no'] ?? '')) !== '') {
        $o['part_no'] = $srcNow['part_no'];
        $fix['part_no'] = $o['part_no'];
    }
    if (!$o['part_d_id'] && !empty($srcNow['part_d_id'])) {
        $o['part_d_id'] = (int)$srcNow['part_d_id'];
        $fix['part_d_id'] = $o['part_d_id'];
    }
    if ($fix) {
        $set = implode(',', array_map(fn($c) => "$c=?", array_keys($fix)));
        $st2 = $db->prepare("UPDATE qa_abnormal_order SET $set WHERE id=?");
        $st2->execute(array_merge(array_values($fix), [$id]));
    }
    $o['client_bound'] = trim((string)($srcNow['client']['name'] ?? '')) !== '' ? 1 : 0;
    $o['part_bound']   = trim((string)($srcNow['part_no'] ?? '')) !== '' ? 1 : 0;
    $o['src_client_from'] = (string)($srcNow['client']['src'] ?? '');
    /* 客戶要用「主檔挑選器」而不是自由輸入：分類要求綁客戶、而且沒有製令／客退單
       可以回推客戶的時候（＝分類「客訴」）。這一格一樣不給手打——打出來的名稱對不到
       客戶主檔時，統計與對帳全部會漏掉這一張，而且畫面上完全看不出來。 */
    $o['client_pick'] = (!empty($o['cat_need_client']) && (string)($srcNow['client']['src'] ?? '') === '') ? 1 : 0;
    /* 綁到的客退單已經不在了（ERP 重新匯入會換一組 IR_id）——畫面要講出來，
       不然只會看到客戶與料號突然帶不出來，完全看不出原因。 */
    $o['ir_missing'] = 0;
    if ((int)$o['ir_id'] > 0) {
        $c = $db->prepare("SELECT 1 FROM ir_track WHERE IR_id=?");
        $c->execute([(int)$o['ir_id']]);
        if (!$c->fetchColumn()) $o['ir_missing'] = 1;
    }
    $o['src_part_from']   = (string)($srcNow['src'] ?? '');
    // 補資料模式（今日往前 N 天以前的業務日期）
    $o['is_backfill']    = qab_is_backfill($db, $o) ? 1 : 0;
    $o['backfill_days']  = qab_backfill_days($db);
    // 各簽章格目前是誰、哪一天（補登介面與列印共用同一份登記表）
    $o['signs'] = [];
    foreach (qab_sign_slots($db) as $k => $sl) {
        $o['signs'][$k] = ['label' => $sl['label'], 'perm' => $sl['perm'],
                           'user_id' => $o[$sl['by']] === null ? null : (int)$o[$sl['by']],
                           'at' => (string)($o[$sl['at']] ?? ''),
                           'name' => ''];
    }
    $ids = array_values(array_filter(array_column($o['signs'], 'user_id')));
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $db->prepare("SELECT id, user_cname FROM `user` WHERE id IN ($in)");
        $st->execute($ids);
        $nm = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $nm[(int)$r['id']] = (string)$r['user_cname'];
        foreach ($o['signs'] as $k => $v) if ($v['user_id']) $o['signs'][$k]['name'] = $nm[$v['user_id']] ?? '';
    }
    // 圖章模板可能有 {部門}{職稱}，要用「簽章當天」的職務（ai-rules/22）
    foreach ($o['signs'] as $k => $v) {
        $d = trim((string)$v['at']) !== '' ? substr((string)$v['at'], 0, 10) : (string)$o['fill_date'];
        $pi = $v['user_id'] ? qab_person_asof($db, (int)$v['user_id'], (string)$d) : ['dept' => '', 'position' => ''];
        $o['signs'][$k]['dept'] = $pi['dept'];
        $o['signs'][$k]['position'] = $pi['position'];
    }
    return $o;
}

/**
 * 這張單被拆成了哪幾張子單（原始單專用；子單本身回空陣列）。
 * @return array [['id','no','ng_qty','name'（決策名稱）,'is_scrap','scrap_no','deduct_qty'], ...]
 */
function qab_split_children(PDO $db, int $id): array
{
    $optMap = qab_option_map($db);
    $st = $db->prepare("SELECT c.id, c.abnormal_order_no, c.ng_qty, c.scrap_no, c.deduct_qty,
                                (SELECT opt_id FROM qa_abnormal_opt WHERE order_id=c.id LIMIT 1) AS opt_id
                         FROM qa_abnormal_order c WHERE c.parent_order_id=? ORDER BY c.id");
    $st->execute([$id]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $optId = (int)$r['opt_id'];
        $out[] = ['id' => (int)$r['id'], 'no' => (string)$r['abnormal_order_no'], 'ng_qty' => (int)$r['ng_qty'],
                  'name' => $optMap[$optId]['name'] ?? '', 'is_scrap' => !empty($optMap[$optId]['is_scrap']),
                  'scrap_no' => $r['scrap_no'], 'deduct_qty' => $r['deduct_qty'] === null ? null : (float)$r['deduct_qty']];
    }
    return $out;
}

/**
 * 最終處置：總經理裁示優先（使用者定調）；沒有裁示才看主管的處置方式。
 * 回傳 ['from'=>'gm|disp|none','ids'=>[],'names'=>[],'is_scrap'=>bool,'need_capa'=>bool]
 */
function qab_final(PDO $db, array $o, ?array $optMap = null): array
{
    if ($optMap === null) $optMap = qab_option_map($db);
    $ids = []; $from = 'none';
    if (!empty($o['gm_ids'])) { $ids = $o['gm_ids']; $from = 'gm'; }
    elseif (!empty($o['disp_ids'])) { $ids = $o['disp_ids']; $from = 'disp'; }
    $names = []; $scrap = false; $capa = false; $items = [];
    foreach ($ids as $i) {
        if (!isset($optMap[$i])) continue;
        $names[] = $optMap[$i]['name'];
        // 清單依處置結果上色用：旗標判定（不比對名稱，管理員改名也不會失效）
        $items[] = ['name' => $optMap[$i]['name'], 'kind' => !empty($optMap[$i]['is_scrap']) ? 'scrap' : (!empty($optMap[$i]['is_rework']) ? 'rework' : 'other')];
        if ($optMap[$i]['is_scrap']) $scrap = true;
        if ($optMap[$i]['need_capa']) $capa = true;
    }
    return ['from' => $from, 'ids' => $ids, 'names' => $names, 'items' => $items, 'is_scrap' => $scrap, 'need_capa' => $capa];
}

/** 這張單現在卡在哪一關（由資料推導，不另存狀態欄，避免兩份狀態對不起來） */
function qab_status(array $o): array
{
    // 已拆分成好幾張子單的原始單——本身不再需要決策，優先顯示（比「已結案」更講得清楚這張單的狀態）
    if (!empty($o['split_children'])) return ['code' => 'split', 'label' => '已拆分為 ' . count($o['split_children']) . ' 張'];
    if (!empty($o['is_closed'])) return ['code' => 'closed', 'label' => '已結案'];
    // 自動開立的單，品管部門還沒確認說明前不算「待決策」——2026-09-24 使用者拍板：
    // 品管填寫完整後才送主管決策，不可以自動送決策。
    if (!empty($o['auto_opened']) && empty($o['qc_review_by'])) return ['code' => 'qcreview', 'label' => '待品管確認說明'];
    foreach ($o['rounds'] ?? [] as $r) {
        if (!in_array($r['status'] ?? '', ['Returned', 'Voided'], true)) {
            // 雙層快速決策的單：相關單位意見決策前後都能填，所以「還沒決策」時徵詢不擋決策（繼續往下判斷）；
            // 決策完成後還有單位沒回覆，才顯示等待回覆（結案前要回完）
            if (!empty($o['quick_mode']) && empty($o['disp_ids']) && empty($o['gm_ids']) && empty($o['need_gm']) && empty($o['escalate_gm'])) break;
            $who = trim((string)($r['user_cname'] ?: $r['department_name']));
            return ['code' => 'reply', 'label' => '等待回覆' . ($who !== '' ? '（' . $who . '）' : '')];
        }
    }
    // 「轉總經理裁示」現在是獨立開關，勾了之後 disp_ids／gm_ids 兩邊都是空的（不像舊資料那樣
    // 靠 disp_ids 裡塞一個 is_escalate 選項），所以這條要排在「兩邊都空＝待決策」判斷之前，
    // 不然畫面會錯誤顯示「待決策」而不是「待總經理裁示」。
    if (!empty($o['need_gm']) && empty($o['gm_ids'])) return ['code' => 'gm', 'label' => '待' . ((string)($o['gm_label'] ?? '總經理')) . '裁示'];
    if (empty($o['disp_ids']) && empty($o['gm_ids'])) return ['code' => 'decide', 'label' => '待決策'];
    // 雙層快速決策的單：報廢不必走扣款確認，只有技術課主管勾了「扣款」才要（2026-10-29 使用者要求）
    if (!empty($o['gm_deduct']) || !empty($o['final']['is_scrap'])) {
        if (empty($o['deduct_appr_at'])) return ['code' => 'deduct', 'label' => '扣款確認中'];
    }
    return ['code' => 'ready', 'label' => '可結案'];
}

/**
 * 這張單是不是還在等總經理裁示。2026-09-24 起「轉總經理裁示」改成獨立開關 escalate_gm（新資料一律
 * 看這個），舊資料則仍相容看 disp_ids 裡有沒有那個已停用的 is_escalate 選項（qab_option_map() 沒有
 * is_active 過濾，所以舊選取紀錄照樣查得到）——兩條規則同時存在，新單完全不會再命中第二條。
 */
function qab_need_gm(PDO $db, array $o, ?array $optMap = null): bool
{
    // 已拆分的原始單自己不會有 gm_ids（決策已經分散到各子單），escalate_gm 不能再拿來判斷，
    // 不然母單會永遠卡在「待總經理裁示」——用 split_children 短路掉
    if (!empty($o['split_children'])) return false;
    if (!empty($o['escalate_gm'])) return empty($o['gm_ids']);
    if ($optMap === null) $optMap = qab_option_map($db);
    foreach ($o['disp_ids'] ?? [] as $i) if (!empty($optMap[$i]['is_escalate'])) return empty($o['gm_ids']);
    return false;
}

/* ─────────────────────────────────────────────────────────────
   清單
   ───────────────────────────────────────────────────────────── */
/* ─────────────────────────────────────────────────────────────
   異常單附件（2026-10-29）：實體檔放全站統一附件根目錄底下的「品質異常處理單」資料夾（eg_attach_dir，
   管理員要搬家改 system_settings 的 qab_attach_dir 或全站根目錄即可）；DB 的 file_path 只存「單號/檔名」
   相對路徑，讀取當下才組完整路徑（鐵律5）。舊附件（file_path 是 Z: 開頭的完整路徑）仍照原路徑讀取。
   ───────────────────────────────────────────────────────────── */
function qab_att_root(PDO $db): string
{
    require_once __DIR__ . '/attach_lib.php';
    return eg_attach_dir($db, 'qab_attach_dir', '品質異常處理單');
}
/** 附件實體路徑：絕對路徑（舊資料）原樣用；相對路徑接在統一根目錄後面。擋路徑跳脫。 */
/** 已刪除超過 7 天的異常單，其附件（實體檔＋資料列）才真正刪除；刪單後 7 天內還原，附件完整保留。順路觸發。 */
function qab_att_purge_expired(PDO $db, int $days = 7): int
{
    static $done = false;
    if ($done) return 0;
    $done = true;
    $n = 0;
    try {
        $st = $db->prepare("SELECT DISTINCT a.abnormal_order_id FROM qa_abnormal_attachments a
                            JOIN qa_abnormal_order o ON o.id=a.abnormal_order_id
                            WHERE o.deleted_at IS NOT NULL AND o.deleted_at < DATE_SUB(NOW(), INTERVAL ? DAY)");
        $st->execute([$days]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $oid) $n += qab_att_purge($db, (int)$oid);
    } catch (Throwable $e) { error_log('qab_att_purge_expired: ' . $e->getMessage()); }
    return $n;
}

/** 刪除一張異常單的全部附件（實體檔＋資料列）；回傳刪掉幾個。 */
function qab_att_purge(PDO $db, int $orderId): int
{
    $st = $db->prepare("SELECT id, file_path, preview_path FROM qa_abnormal_attachments WHERE abnormal_order_id=?");
    $st->execute([$orderId]);
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
        foreach (['file_path', 'preview_path'] as $k) {
            if (!empty($a[$k])) { $abs = qab_att_abs($db, (string)$a[$k]); if (is_file($abs)) @unlink($abs); }
        }
        $n++;
    }
    $db->prepare("DELETE FROM qa_abnormal_attachments WHERE abnormal_order_id=?")->execute([$orderId]);
    return $n;
}

function qab_att_abs(PDO $db, string $path): string
{
    if (preg_match('#^([A-Za-z]:[\\/]|\\\\)#', $path)) return $path;
    $path = str_replace(['..', "\0"], '', $path);
    return qab_att_root($db) . str_replace('/', DIRECTORY_SEPARATOR, ltrim($path, '/\\'));
}

/**
 * AS 認證（稽核）製程：以「訂單追蹤 → 設定」裡的稽核製程為準（唯一判定 ot_astag_audit_process_nos()），
 * 異常單的責任製程（報工／檢驗的那一站）落在這些製程就標 AS。回傳 [process_no => 稽核製程名稱,…]；查不到回空陣列。
 */
function qab_as_process_nos(PDO $db): array
{
    static $cache = null;
    if ($cache !== null) return $cache;
    $out = [];
    try {
        require_once __DIR__ . '/order_as_tag_lib.php';
        foreach (ot_astag_audit_process_nos($db) as $no => $info) {
            $out[(int)$no] = implode('、', array_values((array)($info['tags'] ?? [])));
        }
    } catch (Throwable $e) { $out = []; }
    return $cache = $out;
}

function qab_list(PDO $db, array $f = []): array
{
    // 軟刪除的單一律不出現在清單（要看已刪除的請用 deleted=1，只有異常單管理員叫得動）
    $w = [empty($f['deleted']) ? 'o.deleted_at IS NULL' : 'o.deleted_at IS NOT NULL'];
    $p = [];
    if (!empty($f['year']))   { $w[] = "YEAR(COALESCE(o.fill_date,o.occurrence_date,DATE(o.created_at)))=?"; $p[] = (int)$f['year']; }
    if (!empty($f['month']))  { $w[] = "MONTH(COALESCE(o.fill_date,o.occurrence_date,DATE(o.created_at)))=?"; $p[] = (int)$f['month']; }
    if (isset($f['closed']) && $f['closed'] !== '') { $w[] = "o.is_closed=?"; $p[] = (int)$f['closed']; }
    if (!empty($f['source'])) { $w[] = "o.source_type=?"; $p[] = $f['source']; }
    // 快速篩選：只看 AS 認證製程的單
    if (!empty($f['as'])) {
        $asNos = array_keys(qab_as_process_nos($db));
        $w[] = $asNos ? ("o.resp_process_no IN (" . implode(',', array_map('intval', $asNos)) . ")") : "1=0";
    }
    // 分類篩選：cat=數字＝該分類；cat='none'＝還沒指定分類的舊單（清單上獨立一區）
    if (isset($f['cat']) && $f['cat'] !== '') {
        if ($f['cat'] === 'none') { $w[] = "o.cat_id IS NULL"; }
        else { $w[] = "o.cat_id=?"; $p[] = (int)$f['cat']; }
    }
    if (!empty($f['kw'])) {
        $kw = '%' . $f['kw'] . '%';
        $w[] = "(o.abnormal_order_no LIKE ? OR o.bom_no LIKE ? OR o.ir_no LIKE ? OR o.part_no LIKE ?
                 OR o.client_name LIKE ? OR o.abnormal_phenomenon LIKE ? OR o.responsible_unit LIKE ? OR o.scrap_no LIKE ?
                 OR cu.user_cname LIKE ?)";
        array_push($p, $kw, $kw, $kw, $kw, $kw, $kw, $kw, $kw, $kw);
    }
    $sql = "SELECT o.id, o.abnormal_order_no, o.source_type, o.fill_date, o.occurrence_date, o.client_name,
                   o.part_no, o.bom_no, o.ir_no, o.responsible_unit, o.ng_qty, o.sqty, o.is_closed, o.closed_at,
                   o.scrap_no, o.gm_deduct, o.abnormal_phenomenon, o.part_d_id, o.created_by, cu.user_cname AS created_name,
                   o.deleted_at, o.deleted_by, dl.user_cname AS deleted_name, o.auto_opened, o.qc_review_by,
                   cl.user_cname AS closed_name,
                   o.decider_cfg_id, o.decider_user_id, o.escalate_gm, o.parent_order_id, o.insp_qty,
                   o.cat_id, ct.name AS cat_name, ct.is_active AS cat_active,
                   pn.ProcessName AS resp_process_name, ml.maker_id AS resp_vendor_name,
                   o.src_qc_form_id, o.quick_mode, o.vendor_pending, o.resp_process_no, qf.bom_ing_fid AS qc_bom_ing_fid
            FROM qa_abnormal_order o
            LEFT JOIN qc_check_form qf ON qf.qc_form_id=o.src_qc_form_id
            LEFT JOIN qa_abnormal_cat ct ON ct.cat_id=o.cat_id
            LEFT JOIN `user` cu ON cu.id=o.created_by
            LEFT JOIN `user` dl ON dl.id=o.deleted_by
            LEFT JOIN `user` cl ON cl.id=COALESCE(o.closed_by, IF(o.is_closed=1, o.updated_by, NULL))
            LEFT JOIN process_no pn ON pn.ProcessNo=o.resp_process_no
            LEFT JOIN maker_list ml ON ml.maker_id_no=o.responsible_vendor_id
            WHERE " . implode(' AND ', $w) . "
            ORDER BY COALESCE(o.fill_date,o.occurrence_date,DATE(o.created_at)) DESC, o.id DESC";
    $st = $db->prepare($sql);
    $st->execute($p);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $asMap = qab_as_process_nos($db);
    foreach ($rows as &$rAs) { $rn = (int)($rAs['resp_process_no'] ?? 0); $rAs['is_as'] = ($rn > 0 && isset($asMap[$rn])) ? 1 : 0; $rAs['as_name'] = $rAs['is_as'] ? $asMap[$rn] : ''; }
    unset($rAs);
    if (!$rows) return [];

    // 狀態要看「有沒有還沒回覆的輪次／有沒有處置／有沒有裁示／有沒有被拆分」，一次撈完再組（避免逐筆查）
    $ids = array_column($rows, 'id');
    $in  = implode(',', array_fill(0, count($ids), '?'));
    $pend = [];
    $st = $db->prepare("SELECT abnormal_order_id, COUNT(*) c FROM qa_abnormal_order_flow
                        WHERE abnormal_order_id IN ($in) AND status NOT IN ('Returned','Voided') GROUP BY abnormal_order_id");
    $st->execute($ids);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $pend[(int)$r['abnormal_order_id']] = (int)$r['c'];
    $opts = [];
    $st = $db->prepare("SELECT order_id, kind, opt_id FROM qa_abnormal_opt WHERE order_id IN ($in)");
    $st->execute($ids);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $opts[(int)$r['order_id']][$r['kind']][] = (int)$r['opt_id'];
    $childCnt = [];
    $st = $db->prepare("SELECT parent_order_id, COUNT(*) c FROM qa_abnormal_order WHERE parent_order_id IN ($in) GROUP BY parent_order_id");
    $st->execute($ids);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $childCnt[(int)$r['parent_order_id']] = (int)$r['c'];
    $optMap = qab_option_map($db);
    $gmLabel = qab_gm_label($db);

    foreach ($rows as &$r) {
        $id = (int)$r['id'];
        $r['cat_id']   = $r['cat_id'] === null ? null : (int)$r['cat_id'];
        $r['cat_name'] = (string)($r['cat_name'] ?? '');
        $r['gm_label'] = $gmLabel;
        $r['disp_ids'] = $opts[$id]['disp'] ?? [];
        $r['gm_ids']   = $opts[$id]['gm'] ?? [];
        $r['rounds']   = [];
        $r['pending']  = $pend[$id] ?? 0;
        $r['split_children_count'] = $childCnt[$id] ?? 0;
        $r['final']    = qab_final($db, $r, $optMap);
        $r['need_gm']  = qab_need_gm($db, $r, $optMap);
        if ($r['split_children_count'] > 0) $r['status'] = ['code' => 'split', 'label' => '已拆分為 ' . $r['split_children_count'] . ' 張'];
        elseif (!empty($r['is_closed']))  $r['status'] = ['code' => 'closed', 'label' => '已結案'];
        elseif (!empty($r['auto_opened']) && empty($r['qc_review_by'])) $r['status'] = ['code' => 'qcreview', 'label' => '待品管確認說明'];
        elseif ($r['pending'] > 0 && !(!empty($r['quick_mode']) && !$r['disp_ids'] && !$r['gm_ids'] && empty($r['need_gm']) && empty($r['escalate_gm']))) $r['status'] = ['code' => 'reply', 'label' => '等待單位回覆'];
        elseif (!empty($r['need_gm']) && !$r['gm_ids']) $r['status'] = ['code' => 'gm', 'label' => '待' . $gmLabel . '裁示'];
        elseif (!$r['disp_ids'] && !$r['gm_ids']) $r['status'] = ['code' => 'decide', 'label' => '待決策'];
        elseif (($r['gm_deduct'] || $r['final']['is_scrap'])) $r['status'] = ['code' => 'deduct', 'label' => '扣款確認中'];
        else                              $r['status'] = ['code' => 'ready', 'label' => '可結案'];
        // 「待決策」在清單上也附上決策者部門與姓名（不併進 label，理由同 qab_order()）
        if ($r['status']['code'] === 'decide') {
            $dd = qab_decider_display($db, $r);
            if ($dd) $r['status']['decider'] = $dd;
        }
        $r['final_label'] = implode('、', $r['final']['names']);
    }
    unset($r);
    return $rows;
}

/** 給不合格品管制記錄表用：一次取回多張單的狀態與最終處置（唯讀顯示） */
function qab_status_map(PDO $db, array $orderIds): array
{
    $orderIds = array_values(array_unique(array_map('intval', array_filter($orderIds))));
    if (!$orderIds) return [];
    $in = implode(',', array_fill(0, count($orderIds), '?'));
    $out = [];
    $st = $db->prepare("SELECT id, is_closed, gm_deduct, scrap_no, capa_order_no, auto_opened, qc_review_by, escalate_gm FROM qa_abnormal_order WHERE id IN ($in)");
    $st->execute($orderIds);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['id']] = ['is_closed' => (int)$r['is_closed'], 'gm_deduct' => (int)$r['gm_deduct'],
                               'scrap_no' => (string)($r['scrap_no'] ?? ''), 'capa_order_no' => (string)($r['capa_order_no'] ?? ''),
                               'auto_opened' => (int)$r['auto_opened'], 'qc_review_by' => $r['qc_review_by'],
                               'escalate_gm' => (int)$r['escalate_gm'],
                               'disp_ids' => [], 'gm_ids' => [], 'pending' => 0];
    }
    $st = $db->prepare("SELECT order_id, kind, opt_id FROM qa_abnormal_opt WHERE order_id IN ($in)");
    $st->execute($orderIds);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = $r['kind'] === 'gm' ? 'gm_ids' : 'disp_ids';
        if (isset($out[(int)$r['order_id']])) $out[(int)$r['order_id']][$k][] = (int)$r['opt_id'];
    }
    $st = $db->prepare("SELECT abnormal_order_id, COUNT(*) c FROM qa_abnormal_order_flow
                        WHERE abnormal_order_id IN ($in) AND status NOT IN ('Returned','Voided') GROUP BY abnormal_order_id");
    $st->execute($orderIds);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset($out[(int)$r['abnormal_order_id']])) $out[(int)$r['abnormal_order_id']]['pending'] = (int)$r['c'];

    $optMap = qab_option_map($db);
    $causeMap = qab_cause_map($db);
    $st = $db->prepare("SELECT order_id, cat_id FROM qa_abnormal_cause WHERE order_id IN ($in)");
    $st->execute($orderIds);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (isset($out[(int)$r['order_id']])) $out[(int)$r['order_id']]['causes'][] = $causeMap[(int)$r['cat_id']]['path'] ?? '';
    }
    foreach ($out as $id => &$v) {
        $v['final'] = qab_final($db, $v, $optMap);
        $v['need_gm'] = qab_need_gm($db, $v, $optMap);
        if ($v['is_closed'])            $v['status'] = '已結案';
        elseif ($v['auto_opened'] && !$v['qc_review_by']) $v['status'] = '待品管確認說明';
        elseif ($v['pending'] > 0)      $v['status'] = '等待單位回覆';
        elseif ($v['need_gm'])          $v['status'] = '待' . qab_gm_label($db) . '裁示';
        elseif (!$v['disp_ids'] && !$v['gm_ids']) $v['status'] = '待決策';
        elseif ($v['gm_deduct'] || $v['final']['is_scrap']) $v['status'] = '扣款確認中';
        else                            $v['status'] = '可結案';
        $v['final_label'] = implode('、', $v['final']['names']);
        $v['cause_label'] = implode('；', array_filter($v['causes'] ?? []));
    }
    unset($v);
    return $out;
}

}

/**
 * 最終處置含「需矯正」(need_capa) 且還沒有矯正單號時，自動開立異常矯正處理單並把單號連回這張異常單。
 * 2026-11-02 使用者交辦。已有 capa_order_no 的一律不重開；失敗只回空字串，不影響裁示存檔。
 * 開單走 CAR 模組自己的配號／簽章／紀錄／通知函式，不另寫一份。
 */
function qab_car_auto_create(PDO $db, int $orderId, int $uid, string $uname): string
{
    try {
        $o = qab_order($db, $orderId);
        if (!$o || trim((string)($o['capa_order_no'] ?? '')) !== '' || empty($o['final']['need_capa'])) return '';
        require_once __DIR__ . '/car_lib.php';
        require_once __DIR__ . '/car_notify.php';
        $biz = (string)$db->query("SELECT CURDATE()")->fetchColumn();
        $no0 = (string)($o['abnormal_order_no'] ?? '');
        $desc = '【品質異常處理單 ' . $no0 . '】需矯正（' . implode('、', $o['final']['names']) . "）
"
              . ((string)($o['part_no'] ?? '') !== '' ? '料號：' . $o['part_no'] . "
" : '')
              . ((string)($o['bom_no'] ?? '') !== '' ? '製令：' . $o['bom_no'] . "
" : '')
              . '異常現象：' . trim((string)($o['abnormal_phenomenon'] ?? ''));
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            $no = car_alloc_numbers($db, 1, date('Ymd', strtotime($biz)))[0];
            $db->prepare("INSERT INTO car_order (car_no, group_no, source_type, source_ref_id, source_no, source_desc, fill_date, found_date,
                     created_by, created_by_name, abnormal_desc, status, stage_since, created_at, updated_at)
                 VALUES (?,?, 'QA', ?,?,?, ?,?, ?,?, ?, 'open', NOW(), NOW(), NOW())")
               ->execute([$no, $no, $orderId, mb_substr($no0, 0, 50), mb_substr(trim((string)($o['abnormal_phenomenon'] ?? '')), 0, 255),
                          $biz, $biz, $uid, $uname, $desc]);
            $carId = (int)$db->lastInsertId();
            $db->prepare("INSERT INTO car_signature (car_id, section, signed_by, signed_name, signed_at, signed_date_label) VALUES (?, 'desc', ?, ?, NOW(), ?)")
               ->execute([$carId, $uid, $uname, eg_fmt_date($biz)]);
            car_log($db, $carId, 'create', $uid, $uname, '由品質異常處理單 ' . $no0 . ' 裁示「需矯正」自動開立');
            $db->prepare("UPDATE qa_abnormal_order SET capa_order_no=? WHERE id=? AND (capa_order_no IS NULL OR capa_order_no='')")->execute([$no, $orderId]);
            if ($own) $db->commit();
        } catch (Throwable $e) { if ($own && $db->inTransaction()) $db->rollBack(); throw $e; }
        try {
            $ro = $db->prepare("SELECT * FROM car_order WHERE id=?"); $ro->execute([$carId]);
            $co = $ro->fetch(PDO::FETCH_ASSOC) ?: [];
            if ($co) car_notify($db, $carId, car_notify_title('🔧', $co, '待指派回覆人'),
                car_notify_body($db, $co, '由品質異常處理單 ' . $no0 . ' 裁示「需矯正」自動開立，請指派回覆人說明原因並提出矯正措施。'),
                car_pm_supervisors($db) ?: car_final_deciders($db), $uid);
        } catch (Throwable $e) {}
        return $no;
    } catch (Throwable $e) { error_log('qab_car_auto_create: ' . $e->getMessage()); return ''; }
}

/* ─────────────────────────────────────────────────────────────
   重工流程（2026-11-02 使用者交辦）：決策＝重工 → 貨退廠商重工 → 回廠後在線上檢驗做「重工檢驗」；
   重工檢驗又 NG 自動開的異常單標「重工後異常」。
   只新增欄位與判斷：沒有重工決策的製程站，一切行為與改版前完全相同。
   ───────────────────────────────────────────────────────────── */
function qab_rework_schema(PDO $db): void
{
    $has = function ($t, $c) use ($db) { return (bool)$db->query("SHOW COLUMNS FROM `$t` LIKE '$c'")->fetch(); };
    if (!$has('qa_option', 'is_rework')) {
        $db->exec("ALTER TABLE qa_option ADD COLUMN is_rework TINYINT(1) NOT NULL DEFAULT 0 COMMENT '此選項代表重工（重工流程依旗標判定，不比對文字）'");
        $db->exec("UPDATE qa_option SET is_rework=1 WHERE name='重工'");   // 只在欄位第一次建立時依現有「重工」選項預設一次
    }
    if ($db->query("SHOW TABLES LIKE 'qc_check_form'")->fetch() && !$has('qc_check_form', 'rework_of_order_id')) {
        $db->exec("ALTER TABLE qc_check_form ADD COLUMN rework_of_order_id INT NULL COMMENT '重工檢驗：對應造成重工的異常單id，一般檢驗為NULL'");
    }
    if (qab_setting_get($db, 'rework_flow_since', null) === null) qab_setting_set($db, 'rework_flow_since', date('Y-m-d'));   // 只認上線日之後做的重工決策，舊單不受影響
}

/** 重工進度（唯一實作）：某張異常單在某製程站的重工批次已發／已回／已檢驗各多少。
 *  重工批次＝bom_ing_outsource_batch.rework_order_id 指向這張異常單；那幾件本來就算在原發單量內，所以其他「已發量／良品量」加總都排除它們。 */
function qab_rework_progress(PDO $db, int $orderId, int $fid, int $qty): array
{
    $issued = $returned = $scrap = $outside = 0.0;
    try {
        $st = $db->prepare("SELECT COALESCE(SUM(send_qty - withdrawn_qty),0) iss, COALESCE(SUM(return_qty),0) ret, COALESCE(SUM(scrap_qty),0) scr,
                                   COALESCE(SUM(GREATEST(0, send_qty - return_qty - scrap_qty - withdrawn_qty)),0) outs
                              FROM bom_ing_outsource_batch WHERE bom_ing_fid=? AND rework_order_id=?");
        $st->execute([$fid, $orderId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if ($r) { $issued = (float)$r['iss']; $returned = (float)$r['ret']; $scrap = (float)$r['scr']; $outside = (float)$r['outs']; }
    } catch (Throwable $e) {}
    $inspected = 0;
    try {
        $iq = $db->prepare("SELECT COALESCE(SUM(incoming_qty),0) FROM qc_check_form WHERE rework_of_order_id=? AND status<>'DRAFT'");
        $iq->execute([$orderId]);
        $inspected = (int)$iq->fetchColumn();
    } catch (Throwable $e) {}
    $leftIssue = max(0, $qty - (int)round($issued));
    $target = max(0, $qty - (int)round($scrap));            // 重工過程又報廢的不用再驗
    $ready = max(0, (int)round($returned) - $inspected);    // 已回廠、還沒做重工檢驗的量（重工檢驗送驗數上限）
    $stage = $issued <= 0 && $leftIssue > 0 ? 'issue' : ($ready > 0 ? 'back' : ($outside > 1e-9 ? 'out' : ($leftIssue > 0 ? 'issue' : 'done')));   // 已有部分回廠就可先驗（back）；全在廠商＝out；還有沒發的＝issue
    return ['issued' => (int)round($issued), 'returned' => (int)round($returned), 'scrap' => (int)round($scrap), 'outside' => (int)round($outside),
            'inspected' => $inspected, 'left_issue' => $leftIssue, 'target' => $target, 'ready' => $ready, 'stage' => $stage];
}

/** 這個製程站(bom_ing_fid)目前有沒有「決策重工、重工檢驗尚未做完」的異常單；沒有回 null。
 *  重工檢驗做完＝已檢驗數量 ≥ 重工數量（扣掉重工中報廢的）。階段：issue＝待生管重工發單／out＝重工中（在廠商）／back＝已回廠待檢驗 */
function qab_rework_open_for_fid(PDO $db, int $fid, int $prefer = 0): ?array
{
    if ($fid <= 0) return null;
    try { if (!$db->query("SHOW COLUMNS FROM qa_option LIKE 'is_rework'")->fetch()) return null; } catch (Throwable $e) { return null; }
    $since = (string)qab_setting_get($db, 'rework_flow_since', date('Y-m-d'));
    $st = $db->prepare("SELECT o.id, o.abnormal_order_no, o.ng_qty, COALESCE(o.gm_decided_at, o.disp_decided_at) AS ts, pn.ProcessName
        FROM bom_ing bi
        JOIN qa_abnormal_order o ON o.bom_no=bi.bom AND o.resp_process_no=bi.process_no AND o.deleted_at IS NULL
        LEFT JOIN process_no pn ON pn.ProcessNo=bi.process_no
        WHERE bi.bom_ing_fid=? AND COALESCE(o.gm_decided_at, o.disp_decided_at) >= ?
          AND ( EXISTS (SELECT 1 FROM qa_abnormal_opt p JOIN qa_option q ON q.opt_id=p.opt_id WHERE p.order_id=o.id AND p.kind='gm' AND q.is_rework=1)
                OR (NOT EXISTS (SELECT 1 FROM qa_abnormal_opt p WHERE p.order_id=o.id AND p.kind='gm')
                    AND EXISTS (SELECT 1 FROM qa_abnormal_opt p JOIN qa_option q ON q.opt_id=p.opt_id WHERE p.order_id=o.id AND p.kind='disp' AND q.is_rework=1)) )
        ORDER BY o.id DESC");
    $st->execute([$fid, $since]);
    $cands = $st->fetchAll(PDO::FETCH_ASSOC);
    if ($prefer > 0) usort($cands, function ($x, $y) use ($prefer) { return ((int)$y['id'] === $prefer) <=> ((int)$x['id'] === $prefer); });   // 指定的異常單（從BOM總覽重工紀錄點進來）排最前
    foreach ($cands as $r) {
        $qty = (int)$r['ng_qty'];
        $pg = qab_rework_progress($db, (int)$r['id'], $fid, $qty);
        if ($pg['inspected'] >= $pg['target']) continue;   // 這張的重工檢驗已做完
        $ts = (string)$r['ts'];
        $round = qab_rework_round_of($db, (int)$r['id']);
        return array_merge(['id' => (int)$r['id'], 'round' => $round, 'no' => (string)$r['abnormal_order_no'], 'qty' => $qty, 'ts' => $ts,
                'md' => $ts !== '' ? date('n/j', strtotime($ts)) : '', 'process' => (string)($r['ProcessName'] ?? '')], $pg);
    }
    return null;
}

/** 這張異常單造成的是第幾次重工（沿 rework_of_id 往回數，第一次＝1） */
function qab_rework_round_of(PDO $db, int $orderId): int
{
    $round = 1; $cur = $orderId;
    for ($i = 0; $i < 20; $i++) {
        $prev = (int)$db->query("SELECT COALESCE(rework_of_id,0) FROM qa_abnormal_order WHERE id=" . $cur)->fetchColumn();
        if ($prev <= 0) break;
        $round++; $cur = $prev;
    }
    return $round;
}

/** 扣款填寫通知的候選人：生管部門＋業務部門在職人員（與可填扣款的部門綁定一致） */
function qab_deduct_notify_candidates(PDO $db): array
{
    require_once __DIR__ . '/org_role_lib.php';
    require_once __DIR__ . '/people_lib.php';
    $d = array_merge(array_map('intval', eg_org_dept_ids($db, 'pm_dept')), array_map('intval', eg_org_dept_ids($db, 'sales_dept')));
    if (!$d) return [];
    return eg_people_list($db, ['dept_ids' => array_values(array_unique($d)), 'all_posts' => true]);
}

/** 管理員指定的扣款通知人員(id)；沒指定（或指定的人都已不在候選）時退回整個生管部門 */
function qab_deduct_notify_ids(PDO $db): array
{
    require_once __DIR__ . '/org_role_lib.php';
    require_once __DIR__ . '/people_lib.php';
    $cand = [];
    foreach (qab_deduct_notify_candidates($db) as $p) $cand[(int)$p['id']] = 1;
    $sel = array_values(array_filter(array_map('intval', (array)qab_setting_get($db, 'deduct_notify_users', [])), function ($u) use ($cand) { return isset($cand[$u]); }));
    if ($sel) return $sel;
    $ids = [];
    $pm = array_map('intval', eg_org_dept_ids($db, 'pm_dept'));
    if ($pm) foreach (eg_people_list($db, ['dept_ids' => $pm]) as $p) $ids[(int)$p['id']] = 1;
    return array_keys($ids);
}

/**
 * 決策含報廢 → 立刻通知去填扣款確認；決策內容每次有變（簽名不同）就再通知一次，同一個決策重存不重複發。
 * 失敗不影響決策存檔。2026-11-02 使用者交辦。
 */
function qab_notify_deduct_fill(PDO $db, array $o, bool $force = false): void
{
    try {
        $id = (int)$o['id'];
        if (!empty($o['is_closed'])) return;
        $sig = substr(md5(implode(',', array_map('intval', (array)($o['final']['ids'] ?? []))) . '|' . (string)($o['final']['from'] ?? '')), 0, 20);
        $prev = (string)($o['deduct_notified_sig'] ?? '');
        if (!$force && $prev === $sig) return;
        $claim = $db->prepare("UPDATE qa_abnormal_order SET deduct_notified_at=NOW(), deduct_notified_sig=? WHERE id=? AND (deduct_notified_sig IS NULL OR deduct_notified_sig<>?)");
        $claim->execute([$sig, $id, $sig]);
        if ($claim->rowCount() < 1) return;
        require_once __DIR__ . '/qa_notify.php';
        $ids = qab_deduct_notify_ids($db);
        if (!$ids) { $db->prepare("UPDATE qa_abnormal_order SET deduct_notified_sig=? WHERE id=?")->execute([$prev !== '' ? $prev : null, $id]); return; }
        $no = (string)($o['abnormal_order_no'] ?? '');
        $targets = array_map(function ($u) { return ['type' => 'user', 'id' => (int)$u, 'mode' => 'sign']; }, $ids);   // 要填扣款＝要處理的待辦（回簽），鈴鐺才會歸在「只看待辦」
        eg_qa_insert_event($db, $id, ($prev !== '' ? '決策已更新，請填寫扣款確認：' : '請填寫扣款確認：') . $no,
            ((string)($o['bom_no'] ?? '') !== '' ? $o['bom_no'] : '（未綁定）') . '　料號 ' . ((string)($o['part_no'] ?? '') !== '' ? $o['part_no'] : '—')
            . '　NG×' . (($o['ng_qty'] ?? '') !== '' && $o['ng_qty'] !== null ? (float)$o['ng_qty'] + 0 : '—')
            . '　異常單 ' . $no . ' 已決策報廢，請到異常單的「扣款確認」填寫扣款金額與通知扣款單號' . ((int)($o['abn_total_qty'] ?? 0) > 0 ? '（異常總數 ' . (int)$o['abn_total_qty'] . ' PCS 已帶入數量）' : '') . '。',
            $targets, null, 0, ['ref_type' => 'QAB_L1', 'url' => '/EGsystem/views/QA/qa_abnormal_form.php?id=' . $id]);
    } catch (Throwable $e) { error_log('qab_notify_deduct_fill: ' . $e->getMessage()); }
}

/** 扣款核准人員（管理課 會計／主管）：會計部門在職人員＋被指派「扣款核准」角色的在職人員 */
function qab_deduct_approver_ids(PDO $db): array
{
    require_once __DIR__ . '/org_role_lib.php';
    require_once __DIR__ . '/people_lib.php';
    $ids = [];
    $d = array_map('intval', eg_org_dept_ids($db, 'acc_dept'));
    if ($d) foreach (eg_people_list($db, ['dept_ids' => $d]) as $p) $ids[(int)$p['id']] = 1;
    try {
        $st = $db->query("SELECT DISTINCT ur.user_id FROM user_roles ur
                          JOIN role_features rf ON rf.role_id = ur.role_id AND rf.feature_code = 'qab_deduct_approve'
                          JOIN `user` u ON u.id = ur.user_id AND u.state = 1");
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $u) $ids[(int)$u] = 1;
    } catch (Throwable $e) {}
    return array_keys($ids);
}

/**
 * 把「這張單製令的每一道工序(SN)」都列進扣款明細：廠內加工、還沒開移轉單的工序沒有單價，
 * 以前不會出現，生管就沒辦法填價格與勾選。只補「明細裡還沒有這個 SN」的工序，已有的列（含生管改過的）完全不動。
 * 補進來的列預設不計入、金額空白；數量＝扣款數量（沒有才用異常總數、不良數），讓畫面以「單價」輸入。
 * @return int 新增列數
 */
function qab_deduct_fill_missing(PDO $db, int $id, int $uid, bool $inTx = false): int
{
    $o = qab_order($db, $id);
    if (!$o || empty($o['bom_list'])) return 0;
    $defQty = (float)($o['deduct_qty'] ?? 0);
    if ($defQty <= 0) $defQty = (float)($o['abn_total_qty'] ?? 0);
    if ($defQty <= 0) $defQty = (float)($o['ng_qty'] ?? 0);
    $have = [];
    foreach ($db->query("SELECT bom_no, bom_sn FROM qa_abnormal_deduct WHERE order_id=" . (int)$id . " AND kind='process'")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $have[trim((string)$r['bom_no']) . '|' . (int)$r['bom_sn']] = 1;
    }
    $boms = array_values(array_unique(array_filter(array_map('trim', array_map('strval', $o['bom_list'])))));
    if (!$boms) return 0;
    $in = implode(',', array_fill(0, count($boms), '?'));
    $st = $db->prepare("SELECT bi.bom, bi.bom_sn, MIN(bi.bom_ing_fid) AS fid, pn.ProcessName, ml.maker_id AS mk, ml.internal
                        FROM bom_ing bi
                        LEFT JOIN process_no pn ON pn.ProcessNo = bi.process_no
                        LEFT JOIN maker_list ml ON ml.maker_id_no = bi.maker_id_no
                        WHERE bi.bom IN ($in) AND bi.bom_sn IS NOT NULL
                        GROUP BY bi.bom, bi.bom_sn, pn.ProcessName, ml.maker_id, ml.internal
                        ORDER BY bi.bom, bi.bom_sn");
    $st->execute($boms);
    $ins = $db->prepare("INSERT INTO qa_abnormal_deduct
        (order_id,kind,transfer_id,bom_no,bom_sn,process_name,vendor_name,transfer_no,qty,amount_auto,amount,note,included,sort_order,created_by)
        VALUES (?,'process',NULL,?,?,?,?,NULL,?,NULL,NULL,NULL,0,?,?)");
    $n = 0;
    $fillRows = $st->fetchAll(PDO::FETCH_ASSOC);
    $act = qab_actual_vendor_map($db, array_column($fillRows, 'fid'));
    foreach ($fillRows as $r) {
        $k = trim((string)$r['bom']) . '|' . (int)$r['bom_sn'];
        if (isset($have[$k])) continue;
        $have[$k] = 1;
        if (isset($act[(int)$r['fid']])) { $r['mk'] = $act[(int)$r['fid']]['maker_id']; $r['internal'] = $act[(int)$r['fid']]['internal']; }
        $vn = trim((string)($r['mk'] ?? ''));
        if ($vn !== '' && (int)($r['internal'] ?? 0) === 1) $vn .= '（廠內）';
        $ins->execute([$id, $r['bom'], (int)$r['bom_sn'], (string)($r['ProcessName'] ?? ''), $vn, $defQty > 0 ? $defQty : null, (int)$r['bom_sn'], $uid]);
        $n++;
    }
    return $n;
}

/** 開啟異常單時確保扣款明細有完整工序（只在需要扣款、未結案、未核准時；冪等） */
function qab_deduct_ensure_rows(PDO $db, int $id, int $uid): void
{
    $o = qab_order($db, $id);
    if (!$o || !empty($o['deduct_appr_at']) || empty($o['bom_list'])) return;   // 已結案的報廢單仍要能填扣款（會計核准後才鎖）
    if (empty($o['final']['is_scrap']) && empty($o['gm_deduct'])) return;
    $has = (int)$db->query("SELECT COUNT(*) FROM qa_abnormal_deduct WHERE order_id=" . (int)$id . " AND kind='process'")->fetchColumn();
    if ($has === 0) qab_deduct_autofill_apply($db, $id, $uid); else qab_deduct_fill_missing($db, $id, $uid);
}

/* 報廢後業務回填補做／不補（2026-11-05）：與本檔互相呼叫，放在檔尾載入 */
/**
 * 清單「顯示通知資訊」用：每張異常單已發出的通知——誰、哪天、已通知／已讀／已回覆／已決策。
 * 唯讀彙整（只讀 live_event／live_event_target／live_event_response／live_event_for_user），不寫任何資料。
 *
 * 「只要其中一人處理就好」的通知（相關單位意見＝回覆模式、待決策／待裁決／待裁示類）：
 *   已經有人處理（回覆／決策）→ 只列處理的那位，同一則通知的其他人不再列出；
 *   還沒人處理 → 列出所有被通知的人（都是已通知／已讀）。
 * 其他通知（結果通知、請補登、請填寫…）逐人列出已讀狀態。
 * 同一個「標籤＋人」重複的通知（例如決策通知發了兩則）只留狀態最進展的一筆。
 * @return array [orderId => [['label','name','date'(m/d),'status','state'(notified|read|acted)], ...]]
 */
function qab_notify_info(PDO $db, array $orderIds): array
{
    $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
    $out = [];
    if (!$orderIds) return $out;
    require_once __DIR__ . '/../push/push_send.php';
    $in = implode(',', $orderIds);
    $evs = $db->query("SELECT id, ref_type, ref_id, title, created_at FROM live_event
                        WHERE ref_id IN ($in) AND ref_type IN ('QA','QAB_L1','QAB_VENDOR','QA_DECIDE','QA_DECIDE_F','QA_QC_REVIEW')
                        ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    if (!$evs) return qab_notify_info_legacy($db, $orderIds, []);
    $eids = array_map('intval', array_column($evs, 'id'));
    $ein = implode(',', $eids);
    $modes = [];
    foreach ($db->query("SELECT live_event_id, mode FROM live_event_target WHERE live_event_id IN ($ein)")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $modes[(int)$r['live_event_id']][(string)$r['mode']] = 1;
    }
    $resp = [];
    foreach ($db->query("SELECT live_event_id, user_id, read_at, signed_at, replied_at FROM live_event_response WHERE live_event_id IN ($ein)")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $resp[(int)$r['live_event_id']][(int)$r['user_id']] = $r;
    }
    foreach ($db->query("SELECT live_event_id, user_id, read_at FROM live_event_for_user WHERE live_event_id IN ($ein)")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $e = (int)$r['live_event_id']; $u = (int)$r['user_id'];
        if (!isset($resp[$e][$u])) $resp[$e][$u] = ['read_at' => $r['read_at'], 'signed_at' => null, 'replied_at' => null];
        elseif (empty($resp[$e][$u]['read_at'])) $resp[$e][$u]['read_at'] = $r['read_at'];
    }
    $recips = []; $allUsers = [];
    foreach ($evs as $e) {
        $eid = (int)$e['id'];
        try { $recips[$eid] = array_map('intval', eg_push_event_recipients($db, $eid)); } catch (Throwable $ex) { $recips[$eid] = []; }
        foreach ($recips[$eid] as $u) $allUsers[$u] = 1;
        foreach (($resp[$eid] ?? []) as $u => $_) $allUsers[(int)$u] = 1;
    }
    $names = [];
    if ($allUsers) {
        foreach ($db->query("SELECT id, user_cname FROM `user` WHERE id IN (" . implode(',', array_keys($allUsers)) . ")")->fetchAll(PDO::FETCH_ASSOC) as $r) $names[(int)$r['id']] = (string)$r['user_cname'];
    }
    $md = function ($dt) { $t = strtotime((string)$dt); return $t ? date('n/j H:i', $t) : ''; };
    /* 「已決策」後面接上實際決策內容（例：已決策-報廢／已決策-轉呈技術課主管裁示）。
       只取目前單上的決策結果；決策者改過決策（例如報廢後改轉呈）時顯示的是最新結果。 */
    $decTxt = [];
    try {
        $optMap = qab_option_map($db);
        $gmL = qab_gm_label($db);
        $ost = $db->query("SELECT id, escalate_gm, disp_decided_by, gm_decided_by FROM qa_abnormal_order WHERE id IN ($in)")->fetchAll(PDO::FETCH_ASSOC);
        $oo = $db->query("SELECT order_id, kind, opt_id FROM qa_abnormal_opt WHERE order_id IN ($in) AND kind IN ('disp','gm')")->fetchAll(PDO::FETCH_ASSOC);
        $on = [];
        foreach ($oo as $r) { $n = (string)($optMap[(int)$r['opt_id']]['name'] ?? ''); if ($n !== '') $on[(int)$r['order_id']][$r['kind']][] = $n; }
        foreach ($ost as $r) {
            $oid = (int)$r['id'];
            if ((int)$r['disp_decided_by'] > 0) $decTxt[$oid][(int)$r['disp_decided_by']] = !empty($r['escalate_gm']) ? '轉呈' . $gmL . '裁示' : implode('、', $on[$oid]['disp'] ?? []);
            if ((int)$r['gm_decided_by'] > 0 && !empty($on[$oid]['gm'])) $decTxt[$oid][(int)$r['gm_decided_by']] = implode('、', $on[$oid]['gm']);
        }
    } catch (Throwable $ex) { $decTxt = []; }
    $recalled = [];   // 決策改變時被收回的通知（編輯記錄 notice_recall 留的 event id）
    try {
        foreach ($db->query("SELECT after_json FROM qa_abnormal_edit_log WHERE abnormal_order_id IN ($in) AND action='notice_recall'")->fetchAll(PDO::FETCH_COLUMN) as $nv) {
            foreach ((array)json_decode((string)$nv, true) as $x) if (!empty($x['id'])) $recalled[(int)$x['id']] = 1;
        }
    } catch (Throwable $ex) {}
    $best = [];   // orderId => key(label|uid) => row
    foreach ($evs as $e) {
        $eid = (int)$e['id']; $oid = (int)$e['ref_id'];
        $title = (string)$e['title'];
        // 通知標題欄位被資料庫從中間截斷時，結尾會留下半個中文字（非法 UTF-8），整包 JSON 會編碼失敗 → 先去掉殘字
        $t2 = @iconv('UTF-8', 'UTF-8//IGNORE', $title); if ($t2 !== false) $title = $t2;
        $isDecide = ($e['ref_type'] === 'QA_DECIDE' || $e['ref_type'] === 'QA_DECIDE_F' || $e['ref_type'] === 'QA_QC_REVIEW'
                     || ($e['ref_type'] === 'QAB_L1' && preg_match('/待裁決|待決策|轉呈決策|轉回第一層/u', $title))
                     || ($e['ref_type'] === 'QA' && preg_match('/待.*裁示/u', $title)));
        $isReply = (!empty($modes[$eid]['reply']) || !empty($modes[$eid]['sign'])) && !preg_match('/請填寫扣款確認/u', $title);   // 扣款確認通知維持原標籤，不歸成「單位意見」
        if ($isReply) $label = '單位意見';
        elseif ($isDecide) $label = '待決策';
        elseif (preg_match('/^品質異常單裁決：.*（(.+)）$/u', $title, $m)) $label = '決策' . $m[1];
        else {
            $label = trim(preg_replace('/[\x{1F000}-\x{1FFFF}\x{2600}-\x{27BF}]|Q\d{9,}-[A-Z]+|【[^】]*】|異常單|品質異常單/u', '', $title));
            $label = preg_replace('/[（(][^）)]*[）)]?/u', '', $label);   // 結尾的（人名）等括號說明不放進標籤
            $label = trim(preg_replace('/\s+/u', ' ', $label), " ：:（）()");
            if (preg_match('/處置已判定/u', $title)) $label = '處置判定';
            elseif (preg_match('/已回覆/u', $title)) $label = '回覆通知';
            elseif (preg_match('/已結案/u', $title)) $label = '結案通知';
            elseif (preg_match('/^廠商提報報廢已/u', $title)) $label = '廠商提報報廢結案';
            if ($label === '') $label = '通知';
            $label = str_replace(['自動核准', '自動核可', '自動'], ['核准', '核准', ''], $label);   // 畫面不顯示「自動」字樣
            if (mb_strlen($label, 'UTF-8') > 16) $label = mb_substr($label, 0, 16, 'UTF-8') . '…';
        }
        $rows = [];
        foreach ($recips[$eid] as $u) {
            $r = $resp[$eid][$u] ?? null;
            $acted = false; $state = 'notified'; $dt = $e['created_at'];
            if ($r) {
                if ($isReply && !empty($r['replied_at'])) { $acted = true; $state = 'acted'; $dt = $r['replied_at']; }
                // 通知上按了「回簽／已處理」不等於做了決策（2026-11-18 使用者回報：還沒決策卻顯示已決策）——
                // 待決策類通知要單據上真的有決策紀錄才算「已決策」，否則只算已讀
                elseif ($isDecide && !empty($r['signed_at']) && ($e['ref_type'] === 'QA_QC_REVIEW' || !empty($decTxt[$oid]))) { $acted = true; $state = 'acted'; $dt = $r['signed_at']; }
                elseif (!empty($r['read_at']) || (!$isReply && !$isDecide && !empty($r['signed_at']))) { $state = 'read'; $dt = $r['read_at'] ?: $r['signed_at']; }
            }
            $status = $state === 'acted' ? ($isReply ? '已回覆' : '已決策') : ($state === 'read' ? '已讀' : '已通知');
            if ($state === 'acted' && !$isReply && $isDecide && ($decTxt[$oid][$u] ?? '') !== '') $status .= '-' . $decTxt[$oid][$u];
            if (isset($recalled[$eid]) && !$acted) { $status = '已收回'; $state = 'recalled'; }
            $rows[] = ['u' => $u, 'label' => $label, 'name' => $names[$u] ?? ('#' . $u), 'date' => $md($dt), 'status' => $status, 'state' => $state, 'acted' => $acted];
        }
        if (($isReply || $isDecide) && array_filter($rows, function ($x) { return $x['acted']; })) {
            $rows = array_values(array_filter($rows, function ($x) { return $x['acted']; }));   // 一人處理即可：只留處理的人
        }
        $rank = ['notified' => 0, 'read' => 1, 'recalled' => 1, 'acted' => 2];
        foreach ($rows as $x) {
            $k = $x['label'] . '|' . $x['u'];
            if (!isset($best[$oid][$k]) || $rank[$x['state']] >= $rank[$best[$oid][$k]['state']]) $best[$oid][$k] = $x;
        }
    }
    foreach ($best as $oid => $list) {
        $res = [];
        // 標籤是由通知標題推導的，標題若含非法 UTF-8 殘字或變體選擇符（U+FE0F），整包 JSON 編碼會失敗、API 回空內容
        $clean = function ($s) { $s = (string)$s; $t = @iconv('UTF-8', 'UTF-8//IGNORE', $s); $s = $t === false ? '' : $t; $s = preg_replace('/[\x{FE0F}\x{200D}]/u', '', $s) ?? $s; return trim($s); };
        foreach ($list as $x) $res[] = ['label' => $clean($x['label']) ?: '通知', 'name' => $clean($x['name']), 'date' => $x['date'], 'status' => $clean($x['status']), 'state' => $x['state']];
        $out[$oid] = array_slice($res, 0, 40);
    }
    return qab_notify_info_legacy($db, $orderIds, $out);
}

/**
 * 舊單／補資料的單沒有 live_event 通知（當時還沒有通知機制，或是補登的紙本）——
 * 用單據本身留下的紀錄補齊「通知資訊」：相關單位意見輪次（沒有對應通知的）、處置決策、總經理裁示。
 * 只補「畫面上還沒有同標籤同人」的項目，已有真通知的單不會重複。
 */
function qab_notify_info_legacy(PDO $db, array $orderIds, array $out): array
{
    try {
        $in = implode(',', array_map('intval', $orderIds));
        $md = function ($dt) { $t = strtotime((string)$dt); return $t ? date('n/j H:i', $t) : ''; };
        $nm = [];
        $uname = function ($u) use ($db, &$nm) {
            $u = (int)$u; if ($u <= 0) return '';
            if (!isset($nm[$u])) { $st = $db->prepare("SELECT user_cname FROM `user` WHERE id=?"); $st->execute([$u]); $nm[$u] = (string)$st->fetchColumn(); }
            return $nm[$u];
        };
        $has = function ($oid, $label, $name) use (&$out) {
            foreach (($out[$oid] ?? []) as $x) if ($x['label'] === $label && $x['name'] === $name) return true;
            return false;
        };
        $hasActed = function ($oid, $name) use (&$out) {
            foreach (($out[$oid] ?? []) as $x) if ($x['state'] === 'acted' && $x['name'] === $name) return true;
            return false;
        };
        // 單位意見輪次：沒有對應 live_event 通知的
        $fl = $db->query("SELECT f.abnormal_order_id oid, f.dept_id, f.user_id, f.status, f.receive_date, f.return_date, f.replied_by, f.event_id, d.name dept_name
                            FROM qa_abnormal_order_flow f LEFT JOIN department d ON d.id=f.dept_id
                           WHERE f.abnormal_order_id IN ($in) AND (f.event_id IS NULL OR f.event_id NOT IN (SELECT id FROM live_event))
                           ORDER BY f.round_no")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($fl as $f) {
            $oid = (int)$f['oid'];
            $who = $uname($f['replied_by'] ?: $f['user_id']) ?: (string)($f['dept_name'] ?? '');
            if ($who === '' || $has($oid, '單位意見', $who)) continue;
            if ($f['status'] === 'Voided') continue;
            $done = ($f['status'] === 'Returned');
            $out[$oid][] = ['label' => '單位意見', 'name' => $who, 'date' => $md($done ? $f['return_date'] : $f['receive_date']),
                            'status' => $done ? '已回覆' : '已通知', 'state' => $done ? 'acted' : 'notified'];
        }
        // 處置決策／總經理裁示
        $os = $db->query("SELECT id, disp_decided_by, disp_decided_at, gm_decided_by, gm_decided_at FROM qa_abnormal_order WHERE id IN ($in)")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($os as $o) {
            $oid = (int)$o['id'];
            foreach ([['處置決策', 'disp_decided_by', 'disp_decided_at'], ['總經理裁示', 'gm_decided_by', 'gm_decided_at']] as $k) {
                $who = $uname($o[$k[1]]);
                if ($who === '' || empty($o[$k[2]]) || $hasActed($oid, $who)) continue;
                $out[$oid][] = ['label' => $k[0], 'name' => $who, 'date' => $md($o[$k[2]]), 'status' => '已決策', 'state' => 'acted'];
            }
        }
    } catch (Throwable $e) { error_log('qab_notify_info_legacy: ' . $e->getMessage()); }
    return $out;
}

require_once __DIR__ . '/qa_abnormal_remake_lib.php';
